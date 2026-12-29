<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * 把单条节点分享链接（vless:// / vmess:// / ss://）解析为 Xboard Server 可用的字段。
 * 产出的是「外部节点」配置：固定凭据 external_password，不依赖面板用户 UUID 派生。
 */
class NodeShareLinkParser
{
    private const SUPPORTED_NETWORKS = ['tcp', 'ws', 'grpc', 'httpupgrade', 'xhttp'];

    /**
     * 把用户粘贴的文本拆成候选链接列表。
     * 支持换行分隔；也兼容多行被压成一行（空格后紧跟 vless:// 等 scheme）的情况。
     */
    public static function splitLinks(string|array $input): array
    {
        $items = is_array($input) ? $input : [$input];
        $result = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            foreach (preg_split('/[\r\n]+/', (string) $item) as $line) {
                foreach (preg_split('/\s+(?=(?:vless|vmess|ss):\/\/)/i', trim($line)) as $piece) {
                    $piece = trim($piece);
                    if ($piece !== '') {
                        $result[] = $piece;
                    }
                }
            }
        }
        return $result;
    }

    /**
     * @return array{type:string,name:string,host:string,port:int,server_port:int,external_password:string,protocol_settings:array}
     */
    public function parse(string $uri): array
    {
        $uri = trim($uri);
        if ($uri === '' || !preg_match('/^([a-z0-9]+):\/\//i', $uri, $m)) {
            throw new InvalidArgumentException('不是有效的分享链接（缺少协议头，如 vless://）');
        }
        $scheme = strtolower($m[1]);

        return match ($scheme) {
            'vless' => $this->parseVless($uri),
            'vmess' => $this->parseVmess($uri),
            'ss' => $this->parseShadowsocks($uri),
            default => throw new InvalidArgumentException("暂不支持导入 {$scheme}:// 协议，目前支持 vless、vmess、ss"),
        };
    }

    private function parseVless(string $uri): array
    {
        $parts = $this->splitAuthority($uri, 'vless');
        $userinfo = $parts['userinfo'];
        $uuid = rawurldecode(explode(':', $userinfo, 2)[0]);
        if ($uuid === '') {
            throw new InvalidArgumentException('VLESS 链接缺少 UUID');
        }

        $q = $this->parseQuery($parts['query']);
        $security = strtolower(trim($q['security'] ?? 'none'));
        $tls = match ($security) {
            'tls' => 1,
            'reality' => 2,
            default => 0,
        };

        $network = strtolower(trim($q['type'] ?? 'tcp'));
        if (!in_array($network, self::SUPPORTED_NETWORKS, true)) {
            throw new InvalidArgumentException("VLESS 传输类型 type={$network} 暂不支持，支持 tcp/ws/grpc/httpupgrade/xhttp");
        }

        $wsHost = $q['host'] ?? null;
        $sni = trim((string) ($q['sni'] ?? ''));
        $path = (string) ($q['path'] ?? '');
        $fp = trim((string) ($q['fp'] ?? ''));

        $networkSettings = $this->buildNetworkSettings($network, $q, $path, $wsHost);

        $tlsSettings = [
            'server_name' => $sni !== '' ? $sni : null,
            'allow_insecure' => $this->boolQuery($q, ['allowInsecure', 'insecure']),
            'ech' => $this->parseEch($q['ech'] ?? null, $sni),
        ];

        $protocolSettings = [
            'network' => $network,
            'network_settings' => $networkSettings,
            'tls' => $tls,
            'tls_settings' => $tlsSettings,
            'flow' => isset($q['flow']) && $q['flow'] !== '' && $q['flow'] !== 'none' ? $q['flow'] : null,
            'encryption' => $this->parseVlessEncryption($q['encryption'] ?? 'none'),
            'utls' => [
                'enabled' => $fp !== '',
                'fingerprint' => $fp !== '' ? $fp : 'chrome',
            ],
        ];

        if ($tls === 2) {
            $protocolSettings['reality_settings'] = [
                'public_key' => $q['pbk'] ?? null,
                'short_id' => $q['sid'] ?? null,
                'server_name' => $sni !== '' ? $sni : null,
                'allow_insecure' => $this->boolQuery($q, ['allowInsecure', 'insecure']),
            ];
        }

        return [
            'type' => 'vless',
            'name' => $parts['name'] !== '' ? $parts['name'] : 'VLESS-' . $parts['host'],
            'host' => $parts['host'],
            'port' => $parts['port'],
            'server_port' => $parts['port'],
            'external_password' => $uuid,
            'protocol_settings' => $protocolSettings,
        ];
    }

    private function parseVmess(string $uri): array
    {
        $rest = substr($uri, strlen('vmess://'));
        $fragment = '';
        if (($hashPos = strpos($rest, '#')) !== false) {
            $fragment = rawurldecode(substr($rest, $hashPos + 1));
            $rest = substr($rest, 0, $hashPos);
        }
        $decoded = $this->base64Decode(trim($rest));
        $json = json_decode($decoded, true);
        if (!is_array($json)) {
            throw new InvalidArgumentException('VMess 链接 base64 解码后不是有效 JSON');
        }

        $host = trim((string) ($json['add'] ?? ''));
        $port = (int) ($json['port'] ?? 0);
        $uuid = trim((string) ($json['id'] ?? ''));
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('VMess 链接缺少有效的地址（add）或端口（port）');
        }
        if ($uuid === '') {
            throw new InvalidArgumentException('VMess 链接缺少 id');
        }

        $network = strtolower(trim((string) ($json['net'] ?? 'tcp')));
        if (!in_array($network, self::SUPPORTED_NETWORKS, true)) {
            throw new InvalidArgumentException("VMess 传输类型 net={$network} 暂不支持，支持 tcp/ws/grpc/httpupgrade/xhttp");
        }
        $tlsRaw = strtolower(trim((string) ($json['tls'] ?? '')));
        $tls = in_array($tlsRaw, ['tls', '1'], true) ? 1 : 0;

        $wsHost = isset($json['host']) ? (string) $json['host'] : null;
        $path = isset($json['path']) ? (string) $json['path'] : '';
        $sni = trim((string) ($json['sni'] ?? ''));
        $fp = trim((string) ($json['fp'] ?? ''));

        $networkSettings = $this->buildNetworkSettings(
            $network,
            [
                'type' => $network,
                'headerType' => $json['type'] ?? 'none',
                'serviceName' => $network === 'grpc' ? $path : ($json['path'] ?? null),
                'path' => $path,
                'host' => $wsHost,
            ],
            $path,
            $wsHost
        );

        $name = $fragment !== '' ? $fragment : trim((string) ($json['ps'] ?? ''));
        return [
            'type' => 'vmess',
            'name' => $name !== '' ? $name : 'VMess-' . $host,
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'external_password' => $uuid,
            'protocol_settings' => [
                'network' => $network,
                'network_settings' => $networkSettings,
                'tls' => $tls,
                'tls_settings' => [
                    'server_name' => $sni !== '' ? $sni : ($wsHost ?: null),
                    'allow_insecure' => false,
                ],
                'utls' => [
                    'enabled' => $fp !== '',
                    'fingerprint' => $fp !== '' ? $fp : 'chrome',
                ],
            ],
        ];
    }

    private function parseShadowsocks(string $uri): array
    {
        $rest = substr($uri, strlen('ss://'));
        $fragment = '';
        if (($hashPos = strpos($rest, '#')) !== false) {
            $fragment = rawurldecode(substr($rest, $hashPos + 1));
            $rest = substr($rest, 0, $hashPos);
        }
        $queryString = '';
        if (($qPos = strpos($rest, '?')) !== false) {
            $queryString = substr($rest, $qPos + 1);
            $rest = substr($rest, 0, $qPos);
        }
        $rest = rtrim($rest, '/');
        $q = $this->parseQuery($queryString);

        if (str_contains($rest, '@')) {
            [$userinfo, $hostPort] = explode('@', $rest, 2);
            $decodedUserinfo = str_contains($userinfo, ':') ? rawurldecode($userinfo) : $this->base64Decode($userinfo);
        } else {
            $decodedAll = $this->base64Decode($rest);
            if (!str_contains($decodedAll, '@')) {
                throw new InvalidArgumentException('SS 链接格式不正确，缺少 @ 分隔符');
            }
            [$decodedUserinfo, $hostPort] = explode('@', $decodedAll, 2);
        }

        if (!str_contains($decodedUserinfo, ':')) {
            throw new InvalidArgumentException('SS 链接缺少 cipher:password');
        }
        [$cipher, $password] = explode(':', $decodedUserinfo, 2);
        $cipher = trim($cipher);
        if ($cipher === '') {
            throw new InvalidArgumentException('SS 链接缺少加密方式 cipher');
        }

        [$host, $port] = $this->parseHostPort($hostPort);
        $plugin = null;
        $pluginOpts = null;
        if (isset($q['plugin']) && trim((string) $q['plugin']) !== '') {
            $pluginRaw = (string) $q['plugin'];
            $pieces = explode(';', $pluginRaw, 2);
            $plugin = trim($pieces[0]);
            $pluginOpts = isset($pieces[1]) ? trim($pieces[1]) : '';
            if ($pluginOpts === '') {
                $pluginOpts = null;
            }
        }

        return [
            'type' => 'shadowsocks',
            'name' => $fragment !== '' ? $fragment : 'SS-' . $host . ':' . $port,
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'external_password' => $password,
            'protocol_settings' => [
                'cipher' => $cipher,
                'plugin' => $plugin,
                'plugin_opts' => $pluginOpts,
                'obfs' => 'none',
                'obfs_settings' => null,
            ],
        ];
    }

    /**
     * 解析 scheme://userinfo@host:port?query#fragment
     */
    private function splitAuthority(string $uri, string $expectedScheme): array
    {
        $rest = substr($uri, strlen($expectedScheme) + 3);
        $name = '';
        if (($hashPos = strpos($rest, '#')) !== false) {
            $name = rawurldecode(substr($rest, $hashPos + 1));
            $rest = substr($rest, 0, $hashPos);
        }
        $query = '';
        if (($qPos = strpos($rest, '?')) !== false) {
            $query = substr($rest, $qPos + 1);
            $rest = substr($rest, 0, $qPos);
        }
        if (!str_contains($rest, '@')) {
            throw new InvalidArgumentException('链接缺少 userinfo@ 部分（UUID@地址:端口）');
        }
        [$userinfo, $hostPort] = explode('@', $rest, 2);
        [$host, $port] = $this->parseHostPort($hostPort);

        return [
            'userinfo' => $userinfo,
            'host' => $host,
            'port' => $port,
            'query' => $query,
            'name' => $name,
        ];
    }

    private function parseHostPort(string $hostPort): array
    {
        $hostPort = rtrim(trim($hostPort), '/');
        if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $hostPort, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        } elseif (substr_count($hostPort, ':') === 1) {
            [$host, $portStr] = explode(':', $hostPort, 2);
            $port = ctype_digit($portStr) ? (int) $portStr : 0;
            $host = rawurldecode($host);
        } else {
            throw new InvalidArgumentException('地址端口格式不正确（IPv6 请使用 [addr]:port 格式）：' . $hostPort);
        }
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('地址或端口无效：' . $hostPort);
        }
        return [$host, $port];
    }

    /**
     * 不使用 parse_str（避免把键里的 . 或空格替换为下划线），直接按 RFC3986 解码键值。
     */
    private function parseQuery(string $query): array
    {
        $result = [];
        if ($query === '') {
            return $result;
        }
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $key = rawurldecode($k);
            if ($key === '') {
                continue;
            }
            $result[$key] = rawurldecode($v);
        }
        return $result;
    }

    private function buildNetworkSettings(string $network, array $q, string $path, ?string $host): array
    {
        return match ($network) {
            'ws' => [
                'path' => $path !== '' ? $path : '/',
                'headers' => $host !== null && $host !== '' ? ['Host' => $host] : [],
            ],
            'grpc' => [
                'serviceName' => (string) ($q['serviceName'] ?? ($path !== '' ? $path : '')),
            ],
            'httpupgrade', 'xhttp' => [
                'path' => $path !== '' ? $path : '/',
                'host' => ($host !== null && $host !== '') ? $host : null,
                ...($network === 'xhttp' ? ['mode' => !empty($q['mode']) ? $q['mode'] : 'auto'] : []),
            ],
            'tcp' => [
                'header' => [
                    'type' => !empty($q['headerType']) && $q['headerType'] !== 'none' ? 'http' : 'none',
                    'request' => [
                        'path' => [$path !== '' ? $path : '/'],
                        'headers' => ['Host' => [$host !== null && $host !== '' ? $host : '']],
                    ],
                ],
            ],
            default => [],
        };
    }

    private function parseEch(?string $raw, string $sni): array
    {
        $ech = trim((string) $raw);
        if ($ech === '') {
            return ['enabled' => false];
        }

        // Xray 动态 ECH 格式：<query_server_name>+<doh_url>
        if (preg_match('/^([^+]+)\+(https?:\/\/.+)$/', $ech, $m)) {
            return [
                'enabled' => true,
                'query_server_name' => trim($m[1]),
                'doh_url' => trim($m[2]),
                'config' => null,
            ];
        }

        // 内联 ECHConfigList（base64）：含 +、/、= 或长度明显大于域名，且符合 base64 字符集
        if ((str_contains($ech, '+') || str_contains($ech, '/') || str_contains($ech, '=') || strlen($ech) > 30)
            && preg_match('/^[A-Za-z0-9+\/_-]+=*$/', $ech)) {
            return [
                'enabled' => true,
                'config' => $ech,
                'query_server_name' => $sni !== '' ? $sni : null,
            ];
        }
        return [
            'enabled' => true,
            'query_server_name' => $ech,
        ];
    }

    private function parseVlessEncryption(string $enc): array
    {
        $enc = trim($enc);
        if ($enc !== '' && $enc !== 'none') {
            return ['enabled' => true, 'encryption' => $enc, 'decryption' => null];
        }
        return ['enabled' => false, 'encryption' => 'none', 'decryption' => null];
    }

    private function boolQuery(array $q, array $keys): bool
    {
        foreach ($keys as $key) {
            if (!isset($q[$key])) {
                continue;
            }
            $val = strtolower(trim((string) $q[$key]));
            if (in_array($val, ['1', 'true', 'yes'], true)) {
                return true;
            }
        }
        return false;
    }

    private function base64Decode(string $value): string
    {
        $value = strtr($value, '-_', '+/');
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('链接包含非法的 base64 编码');
        }
        return $decoded;
    }
}
