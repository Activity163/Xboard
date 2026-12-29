<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerRoute;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;

class ServerService
{

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        $query = Server::orderBy('sort', 'ASC');

        return $query->get()->append([
            'last_check_at',
            'last_push_at',
            'is_online',
            'available_status',
            'cache_key',
            // 后台节点列表的「在线人数」列与状态悬浮框（负载、运行指标）
            'online',
            'load_status',
            'metrics',
        ]);
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        $groupId = (int) $user->group_id;
        $servers = Server::where(function ($query) use ($groupId) {
                // 正常写入均为字符串；同时兼容旧库/旧客户端写入的数字元素。
                $query->whereJsonContains('group_ids', (string) $groupId)
                    ->orWhereJsonContains('group_ids', $groupId);
            })
            ->where('show', true)
            ->where(function ($query) {
                // 只有显式 false 才是禁用；旧库里的 NULL 等价于启用。
                $query->whereNull('enabled')->orWhere('enabled', true);
            })
            ->where(function ($query) {
                $query->whereNull('transfer_enable')
                    ->orWhere('transfer_enable', 0)
                    ->orWhereRaw('u + d < transfer_enable');
            })
            ->orderBy('sort', 'ASC')
            ->get()
            ->append(['last_check_at', 'last_push_at', 'is_online', 'available_status', 'cache_key', 'server_key']);

        $servers = collect($servers)->map(function ($server) use ($user) {
            return self::formatSubscriptionServer($server, $user);
        })->toArray();

        return array_map([self::class, 'stripUnsupportedClientFeatures'], $servers);
    }

    /**
     * 将 Server 模型转换为订阅生成器使用的数组（含端口处理与凭据计算）。
     * 外部节点使用链接自带的固定凭据 external_password；本地节点按用户 UUID 派生。
     */
    public static function formatSubscriptionServer(Server $server, User $user): array
    {
        // 判断动态端口
        if (str_contains((string) $server->port, '-')) {
            $port = $server->port;
            $server->port = (int) Helper::randomPort($port);
            $server->ports = $port;
        } else {
            $server->port = (int) $server->port;
        }
        if ($server->isExternal()) {
            $server->password = (string) ($server->external_password ?? '');
        } else {
            $server->password = $server->generateServerPassword($user);
        }
        $server->rate = $server->getCurrentRate();
        return $server->toArray();
    }

    /**
     * 节点后端 XrayR（xray-core）不支持 sing-box 多路复用（smux / yamux / h2mux），也未接入 ECH。
     * 存量节点即使在库里开着这两项，也不再写进订阅，否则客户端按订阅握手会连不上（F-16）。
     * 保存节点时已由 ServerSave 拦截；这里兜底尚未重新保存的旧节点。只改下发内容，不写库。
     */
    public static function stripUnsupportedClientFeatures(array $server): array
    {
        // 外部节点后端不是本面板的 XrayR，不应套用 XrayR 的 ECH / multiplex 限制。
        if (($server['node_source'] ?? null) === Server::SOURCE_EXTERNAL) {
            return $server;
        }
        if (!in_array($server['type'] ?? null, [Server::TYPE_VMESS, Server::TYPE_VLESS], true)) {
            return $server;
        }
        foreach (['protocol_settings.multiplex.enabled', 'protocol_settings.tls_settings.ech.enabled'] as $path) {
            if (data_get($server, $path)) {
                data_set($server, $path, false);
            }
        }
        return $server;
    }

    /**
     * 根据权限组获取可用的用户列表
     * @param array $groupIds
     * @return Collection
     */
    public static function getAvailableUsers(Server $node)
    {
        $groupIds = $node->group_ids ?? [];
        if (empty($groupIds)) {
            return collect();
        }
        $users = User::query()
            ->serviceAvailable()
            ->whereIn('group_id', $groupIds)
            ->select([
                'id',
                'uuid',
                'speed_limit',
                'device_limit'
            ])
            ->toBase()
            ->get();
        return HookManager::filter('server.users.get', $users, $node);
    }

    // 获取路由规则
    public static function getRoutes(array $routeIds)
    {
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])->whereIn('id', $routeIds)->get();
        return $routes;
    }

    /**
     * 处理节点流量数据汇报
     */
    public static function processTraffic(Server $node, array $traffic): void
    {
        $data = self::normalizeTrafficReport($traffic);

        if ($data === null || empty($data)) {
            return;
        }

        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        // 在线人数以节点的 alive 上报为准；不上报的老版本后端，退回用本轮有流量的用户数近似
        if (!Cache::has(CacheKey::get("SERVER_{$nodeType}_ALIVE_AT", $nodeId))) {
            Cache::put(CacheKey::get("SERVER_{$nodeType}_ONLINE_USER", $nodeId), count($data), NodeReportService::REPORT_TTL);
        }
        Cache::put(CacheKey::get("SERVER_{$nodeType}_LAST_PUSH_AT", $nodeId), time(), 3600);

        (new UserService())->trafficFetch($node, $node->type, $data);
    }

    /**
     * 严格规范化 XrayR 的 {uid: [upload, download]} 上报。
     *
     * 任何一项不合法就整批拒绝并返回 null，避免静默丢弃部分数据后仍回复成功，
     * 让节点误以为账目已结清。只接受正整数 UID、非负整数流量；负数、浮点数、
     * 布尔值、科学计数法字符串均不接受。
     */
    public static function normalizeTrafficReport(array $traffic): ?array
    {
        $normalized = [];
        foreach ($traffic as $uid => $item) {
            $uidString = (string) $uid;
            if (preg_match('/^[1-9][0-9]*$/', $uidString) !== 1) {
                return null;
            }
            $uidInt = filter_var($uidString, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($uidInt === false || !is_array($item) || count($item) !== 2) {
                return null;
            }
            $upload = self::normalizeTrafficBytes($item[0] ?? null);
            $download = self::normalizeTrafficBytes($item[1] ?? null);
            if ($upload === null || $download === null) {
                return null;
            }
            $normalized[$uidInt] = [$upload, $download];
        }
        return $normalized;
    }

    private static function normalizeTrafficBytes(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]*)$/', $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $parsed === false ? null : $parsed;
    }

    /**
     * 标记节点心跳
     */
    public static function touchNode(Server $node): void
    {
        Cache::put(
            CacheKey::get('SERVER_' . strtoupper($node->type) . '_LAST_CHECK_AT', $node->id),
            time(),
            3600
        );
    }

    public static function buildNodeConfig(Server $node): array
    {
        $nodeType = $node->type;
        $protocolSettings = $node->protocol_settings;
        $serverPort = $node->server_port;
        $host = $node->host;

        $baseConfig = [
            'protocol' => $nodeType,
            'listen_ip' => '0.0.0.0',
            'server_port' => (int) $serverPort,
            'network' => data_get($protocolSettings, 'network'),
            'networkSettings' => data_get($protocolSettings, 'network_settings') ?: null,
        ];

        $response = match ($nodeType) {
            'shadowsocks' => [
                ...$baseConfig,
                'cipher' => $protocolSettings['cipher'],
                // XrayR 只支持 simple-obfs 的 http 模式：优先读 plugin/plugin_opts
                // （与订阅一致），obfs/obfs_settings 为旧字段，一并下发以兼容。
                'plugin' => data_get($protocolSettings, 'plugin'),
                'plugin_opts' => data_get($protocolSettings, 'plugin_opts'),
                'obfs' => data_get($protocolSettings, 'obfs'),
                'obfs_settings' => data_get($protocolSettings, 'obfs_settings'),
                'server_key' => match ($protocolSettings['cipher']) {
                        '2022-blake3-aes-128-gcm' => Helper::getServerKey($node->created_at, 16),
                        '2022-blake3-aes-256-gcm' => Helper::getServerKey($node->created_at, 32),
                        default => null,
                    },
            ],
            'vmess' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'vless' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'flow' => $protocolSettings['flow'],
                'decryption' => match (data_get($protocolSettings, 'encryption.enabled')) {
                    true => data_get($protocolSettings, 'encryption.decryption'),
                    default => null,
                },
                'tls_settings' => match ((int) $protocolSettings['tls']) {
                        2 => $protocolSettings['reality_settings'],
                        default => $protocolSettings['tls_settings'],
                    },
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            default => [],
        };

        if (!empty($node['route_ids'])) {
            $response['routes'] = self::getRoutes($node['route_ids']);
        }

        if (!empty($node['custom_outbounds'])) {
            $response['custom_outbounds'] = $node['custom_outbounds'];
        }

        if (!empty($node['custom_routes'])) {
            $response['custom_routes'] = $node['custom_routes'];
        }

        if (!empty($node['cert_config'])) {
            $certConfig = $node['cert_config'];
            // Normalize: accept both "mode" and "cert_mode" from the database
            if (isset($certConfig['mode']) && !isset($certConfig['cert_mode'])) {
                $certConfig['cert_mode'] = $certConfig['mode'];
                unset($certConfig['mode']);
            }
            if (data_get($certConfig, 'cert_mode') !== 'none') {
                $response['cert_config'] = $certConfig;
            }
        }

        return $response;
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType = null): Server | null
    {
        return Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            })
            ->where(function ($query) use ($serverId) {
                $query->where('code', $serverId)
                    ->orWhere('id', $serverId);
            })
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$serverId])
            ->first();
    }
}
