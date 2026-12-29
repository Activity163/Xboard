<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 节点后端（XrayR）的运行状态上报：在线用户（UniProxy/alive）与负载、同步状态（UniProxy/status）。
 * 数据只放缓存，节点停止上报后按 REPORT_TTL 自然过期。
 */
class NodeReportService
{
    /** 上报有效期，与节点离线判定（Server::CHECK_INTERVAL）一致 */
    public const REPORT_TTL = Server::CHECK_INTERVAL;

    /** 单个用户最多计入的设备数，防止异常上报撑大数据 */
    public const MAX_DEVICES_PER_USER = 64;

    public const MAX_ERROR_LENGTH = 500;

    /**
     * 规范化 alive 上报：{"uid": ["ip", ...]} → [uid => 设备数]，丢弃非法项。
     */
    public static function normalizeOnline(array $data): array
    {
        $result = [];
        foreach ($data as $uid => $ips) {
            if (!is_numeric($uid) || (int) $uid <= 0 || !is_array($ips)) {
                continue;
            }
            $valid = array_unique(array_filter(
                $ips,
                static fn($ip) => is_string($ip) && $ip !== '' && strlen($ip) <= 64
            ));
            if (!empty($valid)) {
                $result[(int) $uid] = min(count($valid), self::MAX_DEVICES_PER_USER);
            }
        }
        return $result;
    }

    /**
     * 规范化 status 上报，输出前端节点列表直接使用的 load_status / metrics 结构。
     */
    public static function normalizeStatus(array $data): array
    {
        $pair = static function ($value) {
            $total = max(0, (int) data_get($value, 'total', 0));
            $used = min($total, max(0, (int) data_get($value, 'used', 0)));
            return ['total' => $total, 'used' => $used];
        };
        $sync = data_get($data, 'sync');
        $hasSync = is_array($sync);
        $error = $hasSync ? ($sync['error'] ?? null) : null;
        $error = is_string($error) && trim($error) !== ''
            ? mb_substr(trim($error), 0, self::MAX_ERROR_LENGTH)
            : null;
        $lastSyncAt = $hasSync ? (int) ($sync['last_sync_at'] ?? 0) : 0;
        $ok = true;
        if ($hasSync && array_key_exists('ok', $sync)) {
            // 同时兼容布尔值以及 "true"/"false"/0/1；非法值按不健康处理。
            $ok = filter_var($sync['ok'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
        }
        // 新节点显式上报 sync.error / sync.ok；老版本缺 sync 字段时不能默认健康。
        $healthy = $hasSync && $error === null && $ok;

        return [
            'load_status' => [
                'cpu' => round(min(100, max(0, (float) data_get($data, 'cpu', 0))), 2),
                'mem' => $pair(data_get($data, 'mem')),
                'swap' => $pair(data_get($data, 'swap')),
                'disk' => $pair(data_get($data, 'disk')),
                'updated_at' => time(),
            ],
            'metrics' => [
                'uptime' => max(0, (int) data_get($data, 'uptime', 0)),
                'total_users' => max(0, (int) data_get($data, 'users', 0)),
                'goroutines' => max(0, (int) data_get($data, 'goroutines', 0)),
                // 前端「内核状态」：最近一次同步成功为 ON；失败为 OFF（节点仍用上一份有效配置运行）
                'kernel_status' => $healthy,
                'sync_error' => $error,
                'last_sync_at' => $lastSyncAt > 0 ? $lastSyncAt : null,
            ],
        ];
    }

    public static function recordOnlineUsers(Server $node, array $data): void
    {
        $online = self::normalizeOnline($data);
        $type = strtoupper($node->type);

        Cache::put(CacheKey::get("SERVER_{$type}_ONLINE_USER", $node->id), count($online), self::REPORT_TTL);
        Cache::put(CacheKey::get("SERVER_{$type}_ALIVE_AT", $node->id), time(), self::REPORT_TTL);

        self::syncUserOnlineCount($node, $online);
    }

    public static function recordStatus(Server $node, array $data): void
    {
        $status = self::normalizeStatus($data);
        $type = strtoupper($node->type);
        $metricsKey = CacheKey::get("SERVER_{$type}_METRICS", $node->id);

        $previousError = data_get(Cache::get($metricsKey), 'sync_error');
        $error = $status['metrics']['sync_error'];
        if ($error !== $previousError) {
            // 只在状态变化时记一次，避免每个上报周期刷屏
            $error === null
                ? Log::info('Node synchronization recovered', ['node_id' => $node->id, 'type' => $node->type])
                : Log::warning('Node rejected its configuration', ['node_id' => $node->id, 'type' => $node->type, 'error' => $error]);
        }

        Cache::put(CacheKey::get("SERVER_{$type}_LOAD_STATUS", $node->id), $status['load_status'], self::REPORT_TTL);
        Cache::put($metricsKey, $status['metrics'], self::REPORT_TTL);
        Cache::put(CacheKey::get("SERVER_{$type}_LAST_LOAD_AT", $node->id), time(), self::REPORT_TTL);
    }

    /**
     * 用户在线设备数 = 各节点最近一次上报中该用户设备数之和。
     * 只重算本次上报涉及（本轮或上一轮在该节点在线）的用户。
     */
    private static function syncUserOnlineCount(Server $node, array $online): void
    {
        $mapKey = self::onlineMapKey($node->type, $node->id);
        $previous = Cache::get($mapKey, []);
        Cache::put($mapKey, $online, self::REPORT_TTL);

        $affected = array_values(array_unique(array_merge(array_keys((array) $previous), array_keys($online))));
        if (empty($affected)) {
            return;
        }

        $totals = array_fill_keys($affected, 0);
        foreach (Server::query()->get(['id', 'type']) as $server) {
            $map = ((int) $server->id === (int) $node->id && $server->type === $node->type)
                ? $online
                : (array) Cache::get(self::onlineMapKey($server->type, $server->id), []);
            foreach ($affected as $uid) {
                $totals[$uid] += $map[$uid] ?? 0;
            }
        }

        $byCount = [];
        foreach ($totals as $uid => $count) {
            $byCount[$count][] = $uid;
        }
        foreach ($byCount as $count => $uids) {
            $update = ['online_count' => $count];
            if ($count > 0) {
                $update['last_online_at'] = now();
            }
            // 走查询构造器，不触碰 updated_at
            User::query()->toBase()->whereIn('id', $uids)->update($update);
        }
    }

    private static function onlineMapKey(string $type, int|string $id): string
    {
        return CacheKey::get('USER_ONLINE_CONN_' . strtoupper($type) . '_' . $id);
    }
}
