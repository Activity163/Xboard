<?php

namespace Tests\Unit\Models;

use App\Models\Server;
use PHPUnit\Framework\TestCase;

class ServerAvailabilityStatusTest extends TestCase
{
    public function test_idle_node_without_recent_traffic_stays_online(): void
    {
        $now = 1700001000;
        // 注意：computeAvailableStatus 根本不接收 last_push_at —— 空闲数小时也不影响在线判定
        $this->assertSame(
            Server::STATUS_ONLINE,
            Server::computeAvailableStatus(
                $now,
                $now - 45,
                ['updated_at' => $now - 30],
                ['kernel_status' => true, 'sync_error' => null]
            )
        );
    }

    public function test_stale_user_pull_heartbeat_is_offline(): void
    {
        $now = 1700001000;
        $this->assertSame(Server::STATUS_OFFLINE, Server::computeAvailableStatus($now, null, ['updated_at' => $now], ['kernel_status' => true]));
        $this->assertSame(Server::STATUS_OFFLINE, Server::computeAvailableStatus($now, $now - Server::CHECK_INTERVAL, ['updated_at' => $now], ['kernel_status' => true]));
    }

    public function test_fresh_heartbeat_with_stalled_status_reports_is_yellow(): void
    {
        $now = 1700001000;
        $this->assertSame(Server::STATUS_ONLINE_NO_PUSH, Server::computeAvailableStatus($now, $now - 20, null, ['kernel_status' => true]));
        $this->assertSame(
            Server::STATUS_ONLINE_NO_PUSH,
            Server::computeAvailableStatus($now, $now - 20, ['updated_at' => $now - 400], ['kernel_status' => true])
        );
    }

    public function test_kernel_sync_error_turns_yellow(): void
    {
        $now = 1700001000;
        $this->assertSame(
            Server::STATUS_ONLINE_NO_PUSH,
            Server::computeAvailableStatus($now, $now - 20, ['updated_at' => $now - 10], ['kernel_status' => false, 'sync_error' => 'unsupported plugin'])
        );
        $this->assertSame(
            Server::STATUS_ONLINE_NO_PUSH,
            Server::computeAvailableStatus($now, $now - 20, ['updated_at' => $now - 10], ['kernel_status' => true, 'sync_error' => 'partial error'])
        );
    }
}
