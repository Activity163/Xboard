<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use App\Utils\CacheKey;
use App\Utils\Helper;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * App\Models\Server
 *
 * @property int $id
 * @property string $name 节点名称
 * @property string $type 服务类型
 * @property string $host 主机地址
 * @property string|int $port 端口
 * @property int|null $server_port 服务器端口
 * @property array|null $group_ids 分组IDs
 * @property array|null $route_ids 路由IDs
 * @property array|null $tags 标签
 * @property boolean $show 是否显示
 * @property string|null $allow_insecure 是否允许不安全
 * @property string|null $network 网络类型
 * @property int|null $parent_id 父节点ID
 * @property float|null $rate 倍率
 * @property boolean $rate_time_enable 是否启用时间范围功能
 * @property array|null $rate_time_ranges 倍率时间范围
 * @property int|null $sort 排序
 * @property array|null $protocol_settings 协议设置
 * @property int $created_at
 * @property int $updated_at
 * 
 * @property-read Server|null $parent 父节点
 * 
 * @property-read int|null $last_check_at 最后检查时间（Unix时间戳）
 * @property-read int|null $last_push_at 最后推送时间（Unix时间戳）
 * @property-read int $online 在线用户数
 * @property-read int $online_conn 在线连接数
 * @property-read array|null $metrics 节点指标指标
 * @property-read int $is_online 是否在线（1在线 0离线）
 * @property-read string $available_status 可用状态描述
 * @property-read string $cache_key 缓存键
 * @property string|null $ports 端口范围
 * @property string|null $password 密码
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $total 总流量
 * @property-read array|null $load_status 负载状态（包含CPU、内存、交换区、磁盘信息）
 * 
 * @property int $transfer_enable 流量上限，0或者null表示不限制
 * @property int $u 当前上传流量
 * @property int $d 当前下载流量
 */
class Server extends Model
{
    public const TYPE_HYSTERIA = 'hysteria';
    public const TYPE_VLESS = 'vless';
    public const TYPE_TROJAN = 'trojan';
    public const TYPE_VMESS = 'vmess';
    public const TYPE_TUIC = 'tuic';
    public const TYPE_SHADOWSOCKS = 'shadowsocks';
    public const TYPE_ANYTLS = 'anytls';
    public const TYPE_SOCKS = 'socks';
    public const TYPE_NAIVE = 'naive';
    public const TYPE_HTTP = 'http';
    public const TYPE_MIERU = 'mieru';
    public const STATUS_OFFLINE = 0;
    public const STATUS_ONLINE_NO_PUSH = 1;
    public const STATUS_ONLINE = 2;
    public const STATUS_EXTERNAL = 3;

    public const SOURCE_LOCAL = 'local';
    public const SOURCE_EXTERNAL = 'external';

    public const CHECK_INTERVAL = 300; // 5 minutes in seconds

    private const CIPHER_CONFIGURATIONS = [
        '2022-blake3-aes-128-gcm' => [
            'serverKeySize' => 16,
            'userKeySize' => 16,
        ],
        '2022-blake3-aes-256-gcm' => [
            'serverKeySize' => 32,
            'userKeySize' => 32,
        ],
    ];

    public const TYPE_ALIASES = [
        'v2ray' => self::TYPE_VMESS,
        'hysteria2' => self::TYPE_HYSTERIA,
    ];

    public const VALID_TYPES = [
        self::TYPE_VMESS,
        self::TYPE_VLESS,
        self::TYPE_SHADOWSOCKS,
    ];

    protected $table = 'v2_server';

    protected $guarded = ['id'];
    protected $casts = [
        'group_ids' => 'array',
        'route_ids' => 'array',
        'tags' => 'array',
        'protocol_settings' => 'array',
        'custom_outbounds' => 'array',
        'custom_routes' => 'array',
        'cert_config' => 'array',
        'last_check_at' => 'integer',
        'last_push_at' => 'integer',
        'show' => 'boolean',
        'enabled' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'rate_time_ranges' => 'array',
        'rate_time_enable' => 'boolean',
        'transfer_enable' => 'integer',
        'u' => 'integer',
        'd' => 'integer',
        'machine_id' => 'integer',
    ];

    /**
     * group_ids 始终以字符串 ID 存储（例如 ["1"]）。
     * SQLite 的 json_each 比较区分整数/字符串，后台若提交 [1] 会导致
     * whereJsonContains('group_ids', '1') 永远匹配不到，订阅拿不到任何节点。
     */
    public function setGroupIdsAttribute($value): void
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        $ids = [];
        foreach ((array) $value as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[] = (string) $id;
            }
        }
        $this->attributes['group_ids'] = json_encode(array_values(array_unique($ids)));
    }

    private const MULTIPLEX_CONFIGURATION = [
        'multiplex' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'protocol' => ['type' => 'string', 'default' => 'yamux'],
                'max_connections' => ['type' => 'integer', 'default' => null],
                // 'min_streams' => ['type' => 'integer', 'default' => null],
                // 'max_streams' => ['type' => 'integer', 'default' => null],
                'padding' => ['type' => 'boolean', 'default' => false],
                'brutal' => [
                    'type' => 'object',
                    'fields' => [
                        'enabled' => ['type' => 'boolean', 'default' => false],
                        'up_mbps' => ['type' => 'integer', 'default' => null],
                        'down_mbps' => ['type' => 'integer', 'default' => null],
                    ]
                ]
            ]
        ]
    ];

    private const REALITY_CONFIGURATION = [
        'reality_settings' => [
            'type' => 'object',
            'fields' => [
                'server_name' => ['type' => 'string', 'default' => null],
                'server_port' => ['type' => 'string', 'default' => null],
                'public_key' => ['type' => 'string', 'default' => null],
                'private_key' => ['type' => 'string', 'default' => null],
                'short_id' => ['type' => 'string', 'default' => null],
                'allow_insecure' => ['type' => 'boolean', 'default' => false],
                // 仅服务端使用（订阅不下发）：REALITY 回落目标与 PROXY protocol 版本。
                // dest 留空时节点后端回落到 server_name:server_port。
                'dest' => ['type' => 'string', 'default' => null],
                'xver' => ['type' => 'integer', 'default' => 0],
            ]
        ]
    ];

    private const UTLS_CONFIGURATION = [
        'utls' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'fingerprint' => ['type' => 'string', 'default' => 'chrome'],
            ]
        ]
    ];

    private const ECH_CONFIGURATION = [
        'ech' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'config' => ['type' => 'string', 'default' => null],
                'query_server_name' => ['type' => 'string', 'default' => null],
                // 动态 ECH 的 DoH 查询地址（对应分享链接 ech=<域名>+<DoH> 中的后半段）
                'doh_url' => ['type' => 'string', 'default' => null],
                'key' => ['type' => 'string', 'default' => null],
                'key_path' => ['type' => 'string', 'default' => null],
                'config_path' => ['type' => 'string', 'default' => null],
            ]
        ]
    ];

    private const TLS_SETTINGS_CONFIGURATION = [
        'type' => 'object',
        'fields' => [
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ...self::ECH_CONFIGURATION,
        ]
    ];

    private const TLS_CONFIGURATION = [
        'type' => 'object',
        'fields' => [
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ...self::ECH_CONFIGURATION,
        ]
    ];

    private const PROTOCOL_CONFIGURATIONS = [
        self::TYPE_VMESS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'network' => ['type' => 'string', 'default' => null],
            // 'rules' 已移除：无任何消费方（节点后端与订阅都不读），下次保存时从 protocol_settings 中清掉
            'network_settings' => ['type' => 'array', 'default' => null],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_VLESS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            'flow' => ['type' => 'string', 'default' => null],
            'encryption' => [
                'type' => 'object',
                'default' => null,
                'fields' => [
                    'enabled' => ['type' => 'boolean', 'default' => false],
                    'encryption' => ['type' => 'string', 'default' => null],  // 客户端公钥
                    'decryption' => ['type' => 'string', 'default' => null],   // 服务端私钥
                ]
            ],
            'network' => ['type' => 'string', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            ...self::REALITY_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_SHADOWSOCKS => [
            'cipher' => ['type' => 'string', 'default' => null],
            'obfs' => ['type' => 'string', 'default' => null],
            'obfs_settings' => ['type' => 'array', 'default' => null],
            'plugin' => ['type' => 'string', 'default' => null],
            'plugin_opts' => ['type' => 'string', 'default' => null]
        ],
    ];

    private function castValueWithConfig($value, array $config)
    {
        if ($value === null && $config['type'] !== 'object') {
            return $config['default'] ?? null;
        }

        return match ($config['type']) {
            'integer' => (int) $value,
            'boolean' => (bool) $value,
            'string' => (string) $value,
            'array' => (array) $value,
            'object' => is_array($value) ?
            $this->castSettingsWithConfig($value, $config['fields']) :
            $config['default'] ?? null,
            default => $value
        };
    }

    private function castSettingsWithConfig(array $settings, array $configs): array
    {
        $result = [];
        foreach ($configs as $key => $config) {
            $value = $settings[$key] ?? null;
            $result[$key] = $this->castValueWithConfig($value, $config);
        }
        return $result;
    }

    public function getProtocolSettingsAttribute($value)
    {
        $settings = json_decode($value, true) ?? [];
        $configs = self::PROTOCOL_CONFIGURATIONS[$this->type] ?? [];
        return $this->castSettingsWithConfig($settings, $configs);
    }

    public function setProtocolSettingsAttribute($value)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $configs = self::PROTOCOL_CONFIGURATIONS[$this->type] ?? [];
        $castedSettings = $this->castSettingsWithConfig($value ?? [], $configs);

        $this->attributes['protocol_settings'] = json_encode($castedSettings);
    }

    public function generateServerPassword(User $user): string
    {
        if ($this->type !== self::TYPE_SHADOWSOCKS) {
            return $user->uuid;
        }


        $cipher = data_get($this, 'protocol_settings.cipher');
        if (!$cipher || !isset(self::CIPHER_CONFIGURATIONS[$cipher])) {
            return $user->uuid;
        }

        $config = self::CIPHER_CONFIGURATIONS[$cipher];
        // Use parent's created_at if this is a child node
        $serverCreatedAt = $this->parent_id ? $this->parent->created_at : $this->created_at;
        $serverKey = Helper::getServerKey($serverCreatedAt, $config['serverKeySize']);
        $userKey = Helper::uuidToBase64($user->uuid, $config['userKeySize']);
        return "{$serverKey}:{$userKey}";
    }

    public static function normalizeType(?string $type): string | null
    {
        return $type ? strtolower(self::TYPE_ALIASES[$type] ?? $type) : null;
    }
    
    public static function isValidType(?string $type): bool
    {
        return $type ? in_array(self::normalizeType($type), self::VALID_TYPES, true) : true;
    }

    /**
     * 是否为外部导入节点（只随订阅下发固定凭据，不交由本面板 XrayR 托管）。
     */
    public function isExternal(): bool
    {
        return ($this->getAttribute('node_source') ?? self::SOURCE_LOCAL) === self::SOURCE_EXTERNAL;
    }

    public function getAvailableStatusAttribute(): int
    {
        if ($this->isExternal()) {
            return self::STATUS_EXTERNAL;
        }
        return self::computeAvailableStatus(
            time(),
            $this->last_check_at !== null ? (int) $this->last_check_at : null,
            $this->load_status,
            $this->metrics
        );
    }

    /**
     * 计算本地托管节点的可用状态（0 离线、1 同步异常或上报中断、2 在线）。
     * 在线判定看用户拉取心跳（last_check_at）与后端 /status 状态上报的新鲜度及内核同步状态，
     * 不再依赖「最近是否推送过非空流量」——空闲期无人跑流量不代表节点异常。
     */
    public static function computeAvailableStatus(int $now, ?int $lastCheckAt, ?array $loadStatus, ?array $metrics): int
    {
        if ($lastCheckAt === null || ($now - $lastCheckAt) >= self::CHECK_INTERVAL) {
            return self::STATUS_OFFLINE;
        }

        $statusUpdatedAt = isset($loadStatus['updated_at']) ? (int) $loadStatus['updated_at'] : 0;
        if ($statusUpdatedAt <= 0 || ($now - $statusUpdatedAt) >= self::CHECK_INTERVAL) {
            return self::STATUS_ONLINE_NO_PUSH;
        }

        if ($metrics !== null) {
            $error = data_get($metrics, 'sync_error');
            if ((is_string($error) && trim($error) !== '') || ($error !== null && !is_string($error))) {
                return self::STATUS_ONLINE_NO_PUSH;
            }
            if (data_get($metrics, 'kernel_status') === false) {
                return self::STATUS_ONLINE_NO_PUSH;
            }
        }

        return self::STATUS_ONLINE;
    }

    /**
     * 节点流量额度是否已用尽。NULL / 0 表示不限量。
     */
    public function isQuotaExhausted(): bool
    {
        if ($this->transfer_enable === null || (int) $this->transfer_enable === 0) {
            return false;
        }
        return ((int) $this->u + (int) $this->d) >= (int) $this->transfer_enable;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'id');
    }

    public function groups()
    {
        return ServerGroup::whereIn('id', $this->group_ids ?? [])->get();
    }

    public function routes()
    {
        return ServerRoute::whereIn('id', $this->route_ids)->get();
    }

    /**
     * 最后检查时间访问器
     */
    protected function lastCheckAt(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_LAST_CHECK_AT", $serverId));
            }
        );
    }

    /**
     * 最后推送时间访问器
     */
    protected function lastPushAt(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_LAST_PUSH_AT", $serverId));
            }
        );
    }

    /**
     * 在线人数（节点 alive 上报；老版本后端退回为最近一轮有流量的用户数）
     */
    protected function online(): Attribute
    {
        return Attribute::make(
            get: fn () => (int) Cache::get(CacheKey::get('SERVER_' . strtoupper($this->type) . '_ONLINE_USER', $this->id), 0)
        );
    }

    /**
     * 负载状态：{cpu, mem{total,used}, swap{total,used}, disk{total,used}, updated_at}
     */
    protected function loadStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => Cache::get(CacheKey::get('SERVER_' . strtoupper($this->type) . '_LOAD_STATUS', $this->id))
        );
    }

    /**
     * 运行指标：uptime、用户数、内核（同步）状态、最近一次同步错误等
     */
    protected function metrics(): Attribute
    {
        return Attribute::make(
            get: function () {
                $metrics = Cache::get(CacheKey::get('SERVER_' . strtoupper($this->type) . '_METRICS', $this->id));
                if (!is_array($metrics)) {
                    return null;
                }
                $metrics['active_users'] = $this->online;
                return $metrics;
            }
        )->shouldCache();
    }

    /**
     * 是否在线访问器
     */
    protected function isOnline(): Attribute
    {
        return Attribute::make(
            get: function () {
                if ($this->isExternal()) {
                    return 1;
                }
                return (time() - 300 > $this->last_check_at) ? 0 : 1;
            }
        );
    }

    /**
     * 缓存键访问器
     */
    protected function cacheKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                return "{$this->type}-{$this->id}-{$this->updated_at}-{$this->is_online}";
            }
        );
    }

    /**
     * 服务器密钥访问器
     */
    protected function serverKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                if ($this->type === self::TYPE_SHADOWSOCKS) {
                    return Helper::getServerKey($this->created_at, 16);
                }
                return null;
            }
        );
    }

    public function getCurrentRate(): float
    {
        if (!$this->rate_time_enable) {
            return (float) $this->rate;
        }

        $now = now()->format('H:i');
        $ranges = $this->rate_time_ranges ?? [];
        $matchedRange = collect($ranges)
            ->first(fn($range) => $now >= $range['start'] && $now <= $range['end']);
        
        return $matchedRange ? (float) $matchedRange['rate'] : (float) $this->rate;
    }
}
