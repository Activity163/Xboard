<?php


namespace App\Http\Requests\Admin;

use App\Models\Server;
use App\Models\ServerRoute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ServerSave extends FormRequest
{
    private const UTLS_RULES = [
        'utls.enabled' => 'nullable|boolean',
        'utls.fingerprint' => 'nullable|string',
    ];

    private const MULTIPLEX_RULES = [
        'multiplex.enabled' => 'nullable|boolean',
        'multiplex.protocol' => 'nullable|string',
        'multiplex.max_connections' => 'nullable|integer',
        'multiplex.min_streams' => 'nullable|integer',
        'multiplex.max_streams' => 'nullable|integer',
        'multiplex.padding' => 'nullable|boolean',
        'multiplex.brutal.enabled' => 'nullable|boolean',
        'multiplex.brutal.up_mbps' => 'nullable|integer',
        'multiplex.brutal.down_mbps' => 'nullable|integer',
    ];

    private const ECH_RULES = [
        'enabled' => 'nullable|boolean',
        'config' => 'nullable|string',
        'query_server_name' => 'nullable|string',
        'doh_url' => 'nullable|string|max:255',
        'key' => 'nullable|string',
    ];

    private const REALITY_RULES = [
        'reality_settings.allow_insecure' => 'nullable|boolean',
        'reality_settings.server_name' => 'nullable|string',
        'reality_settings.server_port' => 'nullable|integer',
        'reality_settings.public_key' => 'nullable|string',
        'reality_settings.private_key' => 'nullable|string',
        'reality_settings.short_id' => 'nullable|string',
        // 回落目标：host、host:port、[IPv6]:port、本机端口号，或 unix socket（/path、@abstract）
        'reality_settings.dest' => ['nullable', 'string', 'max:255', 'regex:/^(\/|@)\S+$|^\d{1,5}$|^\[[0-9A-Fa-f:.]+\](:\d{1,5})?$|^[A-Za-z0-9.\-]+(:\d{1,5})?$/'],
        'reality_settings.xver' => 'nullable|integer|in:0,1,2',
    ];

    private const PROTOCOL_RULES = [
        // 以下白名单对应节点后端 XrayR（xray-core）实际能启动的取值，
        // 面板可选但后端不支持的值（h2/kcp/quic、aes-192-gcm、2022 chacha20、
        // 已废弃的 xtls flow、v2ray-plugin 等）在保存时拦截，避免节点静默起不来。
        'shadowsocks' => [
            'cipher' => 'required|string|in:aes-128-gcm,aes-256-gcm,chacha20-ietf-poly1305,2022-blake3-aes-128-gcm,2022-blake3-aes-256-gcm',
            'obfs' => 'nullable|string|in:none,http',
            'obfs_settings.path' => 'nullable|string',
            'obfs_settings.host' => 'nullable|string',
            'plugin' => 'nullable|string|in:obfs,obfs-local',
            'plugin_opts' => 'nullable|string',
        ],
        'vmess' => [
            'tls' => 'required|integer|in:0,1',
            'network' => 'required|string|in:tcp,ws,grpc,httpupgrade,xhttp',
            'network_settings' => 'nullable|array',
        ],
        'vless' => [
            'tls' => 'required|integer|in:0,1,2',
            'network' => 'required|string|in:tcp,ws,grpc,httpupgrade,xhttp',
            'network_settings' => 'nullable|array',
            'flow' => 'nullable|string|in:none,xtls-rprx-vision',
            'encryption' => 'nullable|array',
            'encryption.enabled' => 'nullable|boolean',
            'encryption.encryption' => 'nullable|string',
            'encryption.decryption' => 'nullable|string',
        ],
    ];

    private function getBaseRules(): array
    {
        return [
            'type' => 'required|in:' . implode(',', Server::VALID_TYPES),
            'spectific_key' => 'nullable|string',
            'code' => 'nullable|string',
            'show' => '',
            'name' => 'required|string',
            'group_ids' => 'nullable|array',
            'route_ids' => 'nullable|array',
            'parent_id' => 'nullable|integer',
            'machine_id' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
            'host' => 'required',
            'port' => 'required',
            'server_port' => 'required',
            'tags' => 'nullable|array',
            'excludes' => 'nullable|array',
            'ips' => 'nullable|array',
            'rate' => 'required|numeric',
            'rate_time_enable' => 'nullable|boolean',
            'rate_time_ranges' => 'nullable|array',
            'custom_outbounds' => 'nullable|array',
            'custom_routes' => 'nullable|array',
            'cert_config' => 'nullable|array',
            'rate_time_ranges.*.start' => 'required_with:rate_time_ranges|string|date_format:H:i',
            'rate_time_ranges.*.end' => 'required_with:rate_time_ranges|string|date_format:H:i',
            'rate_time_ranges.*.rate' => 'required_with:rate_time_ranges|numeric|min:0',
            'protocol_settings' => 'array',
            'transfer_enable' => 'nullable|integer|min:0',
            'external_password' => 'nullable|string|max:512',
        ];
    }

    private function getProtocolRules(string $type): array
    {
        $rules = self::PROTOCOL_RULES[$type] ?? [];

        return match ($type) {
            'vmess' => array_merge(
                $rules,
                $this->buildTlsSettingsRules(),
                self::MULTIPLEX_RULES,
                self::UTLS_RULES,
            ),
            'trojan' => array_merge(
                $rules,
                $this->buildTlsSettingsRules(includeRoot: true),
                self::REALITY_RULES,
                self::MULTIPLEX_RULES,
                self::UTLS_RULES,
            ),
            'hysteria' => array_merge(
                $rules,
                $this->buildTlsObjectRules(),
            ),
            'tuic' => array_merge(
                $rules,
                $this->buildTlsObjectRules(),
            ),
            'mieru' => array_merge(
                $rules,
                self::MULTIPLEX_RULES,
            ),
            'vless' => array_merge(
                $rules,
                $this->buildTlsSettingsRules(),
                self::REALITY_RULES,
                self::MULTIPLEX_RULES,
                self::UTLS_RULES,
            ),
            'socks', 'naive', 'http' => array_merge(
                $rules,
                $this->buildTlsSettingsRules(includeRoot: $type !== 'socks'),
            ),
            'anytls' => array_merge(
                $rules,
                $this->buildTlsObjectRules(includeRoot: true),
            ),
            default => $rules,
        };
    }

    private function buildTlsSettingsRules(bool $includeRoot = false): array
    {
        return array_merge(
            $includeRoot ? ['tls_settings' => 'nullable|array'] : [],
            [
                'tls_settings.server_name' => 'nullable|string',
                'tls_settings.allow_insecure' => 'nullable|boolean',
                'tls_settings.ech' => 'nullable|array',
            ],
            $this->prefixRules('tls_settings.ech.', self::ECH_RULES),
        );
    }

    private function buildTlsObjectRules(bool $includeRoot = false): array
    {
        return array_merge(
            $includeRoot ? ['tls' => 'nullable|array'] : [],
            [
                'tls.server_name' => 'nullable|string',
                'tls.allow_insecure' => 'nullable|boolean',
                'tls.ech' => 'nullable|array',
            ],
            $this->prefixRules('tls.ech.', self::ECH_RULES),
        );
    }

    private function prefixRules(string $prefix, array $rules): array
    {
        $result = [];
        foreach ($rules as $field => $rule) {
            $result[$prefix . $field] = $rule;
        }
        return $result;
    }

    public function rules(): array
    {
        // 外部导入节点的后端不是本地 XrayR，后台编辑时只校验基础字段，
        // 不套用针对 XrayR 的 cipher/network/flow/plugin 白名单。
        if ($this->isEditingExternalNode()) {
            return $this->getBaseRules();
        }

        $type = $this->input('type');
        $rules = $this->getBaseRules();
        $protocolRules = $this->getProtocolRules($type);

        foreach ($protocolRules as $field => $rule) {
            $rules['protocol_settings.' . $field] = $rule;
        }

        return $rules;
    }

    private ?bool $editingExternalNodeCache = null;

    private function isEditingExternalNode(): bool
    {
        if ($this->editingExternalNodeCache !== null) {
            return $this->editingExternalNodeCache;
        }
        $id = $this->input('id');
        if (!$id || !is_numeric($id)) {
            return $this->editingExternalNodeCache = false;
        }
        return $this->editingExternalNodeCache = Server::query()
            ->where('id', (int) $id)
            ->where('node_source', Server::SOURCE_EXTERNAL)
            ->exists();
    }

    /**
     * 字段组合校验：单字段合法、但组合起来节点后端无法启动或客户端连不上的配置。
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->isEditingExternalNode()) {
                return;
            }
            $settings = (array) $this->input('protocol_settings', []);
            $errors = match ($this->input('type')) {
                Server::TYPE_VLESS => [...$this->vlessCombinationErrors($settings), ...$this->xhttpErrors($settings)],
                Server::TYPE_VMESS => $this->xhttpErrors($settings),
                Server::TYPE_SHADOWSOCKS => $this->shadowsocksPluginErrors($settings),
                default => [],
            };
            $errors = [...$errors, ...$this->unsupportedFeatureErrors($settings)];
            if ($routeError = $this->unsupportedRouteError()) {
                $errors['route_ids'] = $routeError;
            }
            foreach ($errors as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        });
    }

    /**
     * 面板表单里有、但节点后端 XrayR 用不了的功能（F-16）。
     * multiplex / ECH 会随订阅下发给客户端，后端不支持时客户端直接连不上；
     * custom_outbounds / custom_routes 下发后被后端忽略。数据库字段保留。
     */
    private function unsupportedFeatureErrors(array $settings): array
    {
        $errors = [];
        if (in_array($this->input('type'), [Server::TYPE_VMESS, Server::TYPE_VLESS], true)) {
            if (filter_var(data_get($settings, 'multiplex.enabled'), FILTER_VALIDATE_BOOLEAN)) {
                $errors['protocol_settings.multiplex.enabled'] = '节点后端（xray-core）不支持 sing-box 多路复用（smux / yamux / h2mux），开启后 Clash Meta、sing-box 客户端会连不上，请关闭';
            }
            if (filter_var(data_get($settings, 'tls_settings.ech.enabled'), FILTER_VALIDATE_BOOLEAN)) {
                $errors['protocol_settings.tls_settings.ech.enabled'] = '节点后端未接入 ECH，开启后订阅会让客户端使用 ECH 握手而连不上，请关闭';
            }
        }
        foreach (['custom_outbounds' => '自定义出站', 'custom_routes' => '自定义路由'] as $field => $label) {
            if (!empty($this->input($field))) {
                $errors[$field] = "节点后端不支持{$label}，配置不会生效，请清空后再保存";
            }
        }
        return $errors;
    }

    /**
     * XHTTP 的 mode / extra 会原样下发给节点后端，非法取值会让节点构建失败。
     */
    private function xhttpErrors(array $settings): array
    {
        if (data_get($settings, 'network') !== 'xhttp') {
            return [];
        }
        $errors = [];
        $mode = data_get($settings, 'network_settings.mode');
        if ($mode !== null && $mode !== '' && !in_array($mode, ['auto', 'packet-up', 'stream-up', 'stream-one'], true)) {
            $errors['protocol_settings.network_settings.mode'] = 'XHTTP 模式仅支持 auto、packet-up、stream-up、stream-one';
        }
        $extra = data_get($settings, 'network_settings.extra');
        if ($extra !== null && !is_array($extra)) {
            $errors['protocol_settings.network_settings.extra'] = 'XHTTP extra 必须是 JSON 对象';
        } elseif ($mode === 'stream-one' && !empty(data_get($extra, 'downloadSettings.address'))) {
            $errors['protocol_settings.network_settings.extra'] = 'stream-one 模式不能配置 downloadSettings';
        }
        return $errors;
    }

    private function vlessCombinationErrors(array $settings): array
    {
        $errors = [];
        $network = data_get($settings, 'network');
        $tls = (int) data_get($settings, 'tls', 0);
        $flow = data_get($settings, 'flow');

        if ($tls === 2 && in_array($network, ['ws', 'httpupgrade'], true)) {
            $errors['protocol_settings.network'] = 'REALITY 仅支持 tcp、grpc、xhttp 传输，不支持 ws / httpupgrade';
        }
        if ($flow === 'xtls-rprx-vision') {
            if ($network !== 'tcp') {
                $errors['protocol_settings.flow'] = 'xtls-rprx-vision 流控仅支持 tcp 传输';
            } elseif ($tls === 0) {
                $errors['protocol_settings.flow'] = 'xtls-rprx-vision 流控需要开启 TLS 或 REALITY';
            }
        }
        return $errors;
    }

    private function shadowsocksPluginErrors(array $settings): array
    {
        $plugin = data_get($settings, 'plugin');
        if (!$plugin) {
            return [];
        }
        $opts = trim((string) data_get($settings, 'plugin_opts', ''));
        if ($opts === '') {
            // 订阅只在 plugin 与 plugin_opts 同时存在时才下发插件，空参数等于未启用。
            return ['protocol_settings.plugin_opts' => '启用插件时插件参数不能为空，例如 obfs=http;obfs-host=www.bing.com'];
        }
        $parsed = [];
        foreach (array_filter(array_map('trim', explode(';', $opts))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, 'true');
            $parsed[strtolower(trim($key))] = trim($value);
        }
        $mode = strtolower($parsed['obfs'] ?? ($parsed['mode'] ?? 'http'));
        if ($mode !== 'http') {
            return ['protocol_settings.plugin_opts' => "节点后端仅支持 obfs=http 混淆，不支持 obfs={$mode}"];
        }
        return [];
    }

    /**
     * 节点后端只执行 block 路由，其余动作会被忽略，保存时直接提示。
     */
    private function unsupportedRouteError(): ?string
    {
        $routeIds = array_filter((array) $this->input('route_ids', []));
        if (empty($routeIds)) {
            return null;
        }
        $actions = ServerRoute::query()
            ->whereIn('id', $routeIds)
            ->where('action', '!=', 'block')
            ->pluck('action')
            ->unique()
            ->values()
            ->all();
        if (empty($actions)) {
            return null;
        }
        return '节点后端仅支持阻断（block）路由，所选路由中的 ' . implode(' / ', $actions) . ' 规则不会生效，请移除后再保存';
    }

    public function attributes(): array
    {
        return [
            'protocol_settings.cipher' => '加密方式',
            'protocol_settings.obfs' => '混淆类型',
            'protocol_settings.network' => '传输协议',
            'protocol_settings.reality_settings.dest' => 'REALITY 回落目标',
            'protocol_settings.reality_settings.xver' => 'PROXY protocol 版本',
            'protocol_settings.tls' => 'TLS',
            'protocol_settings.flow' => '流控',
            'protocol_settings.plugin' => '插件',
            'protocol_settings.plugin_opts' => '插件参数',
            'protocol_settings.port_range' => '端口范围',
            'protocol_settings.traffic_pattern' => 'Traffic Pattern',
            'protocol_settings.transport' => '传输方式',
            'protocol_settings.version' => '协议版本',
            'protocol_settings.password' => '密码',
            'protocol_settings.handshake.server' => '握手服务器',
            'protocol_settings.handshake.server_port' => '握手端口',
            'protocol_settings.multiplex.enabled' => '多路复用',
            'protocol_settings.multiplex.protocol' => '复用协议',
            'protocol_settings.multiplex.max_connections' => '最大连接数',
            'protocol_settings.multiplex.min_streams' => '最小流数',
            'protocol_settings.multiplex.max_streams' => '最大流数',
            'protocol_settings.multiplex.padding' => '复用填充',
            'protocol_settings.multiplex.brutal.enabled' => 'Brutal加速',
            'protocol_settings.multiplex.brutal.up_mbps' => 'Brutal上行速率',
            'protocol_settings.multiplex.brutal.down_mbps' => 'Brutal下行速率',
            'protocol_settings.utls.enabled' => 'uTLS',
            'protocol_settings.utls.fingerprint' => 'uTLS指纹',
            'protocol_settings.tls_settings.ech.enabled' => 'ECH',
            'protocol_settings.tls_settings.ech.config' => 'ECH配置',
            'protocol_settings.tls_settings.ech.query_server_name' => 'ECH查询域名',
            'protocol_settings.tls_settings.ech.doh_url' => 'ECH DoH地址',
            'protocol_settings.tls_settings.ech.key' => 'ECH密钥',
            'protocol_settings.tls.ech.enabled' => 'ECH',
            'protocol_settings.tls.ech.config' => 'ECH配置',
            'protocol_settings.tls.ech.query_server_name' => 'ECH查询域名',
            'protocol_settings.tls.ech.key' => 'ECH密钥',
        ];
    }

    public function messages()
    {
        return [
            'name.required' => '节点名称不能为空',
            'group_ids.required' => '权限组不能为空',
            'group_ids.array' => '权限组格式不正确',
            'route_ids.array' => '路由组格式不正确',
            'parent_id.integer' => '父ID格式不正确',
            'host.required' => '节点地址不能为空',
            'port.required' => '连接端口不能为空',
            'server_port.required' => '后端服务端口不能为空',
            'tls.required' => 'TLS不能为空',
            'tags.array' => '标签格式不正确',
            'rate.required' => '倍率不能为空',
            'rate.numeric' => '倍率格式不正确',
            'network.required' => '传输协议不能为空',
            'network.in' => '传输协议格式不正确',
            'networkSettings.array' => '传输协议配置有误',
            'ruleSettings.array' => '规则配置有误',
            'tlsSettings.array' => 'tls配置有误',
            'dnsSettings.array' => 'dns配置有误',
            'protocol_settings.*.required' => ':attribute 不能为空',
            'protocol_settings.*.required_if' => ':attribute 不能为空',
            'protocol_settings.*.string' => ':attribute 必须是字符串',
            'protocol_settings.*.integer' => ':attribute 必须是整数',
            'protocol_settings.*.in' => ':attribute 的值不合法',
            'protocol_settings.network.in' => '传输协议仅支持 tcp、ws、grpc、httpupgrade、xhttp（h2、kcp、quic 节点后端不支持）',
            'protocol_settings.cipher.in' => '加密方式不受节点后端支持，可选：aes-128-gcm、aes-256-gcm、chacha20-ietf-poly1305、2022-blake3-aes-128-gcm、2022-blake3-aes-256-gcm',
            'protocol_settings.flow.in' => '流控仅支持留空或 xtls-rprx-vision（xtls-rprx-direct / splice 已废弃）',
            'protocol_settings.plugin.in' => '节点后端仅支持 simple-obfs 插件（obfs，http 模式）',
            'protocol_settings.obfs.in' => '混淆仅支持 http',
            'protocol_settings.tls.in' => 'TLS 选项不合法（VMess 不支持 REALITY）',
            'protocol_settings.reality_settings.dest.regex' => 'REALITY 回落目标格式不正确，示例：www.example.com、www.example.com:8443、[::1]:443、8443、/dev/shm/h1.sock',
            'protocol_settings.reality_settings.xver.in' => 'PROXY protocol 版本只能是 0（关闭）、1 或 2',
            'transfer_enable.integer' => '流量上限必须是整数',
            'transfer_enable.min' => '流量上限不能小于0',
        ];
    }
}
