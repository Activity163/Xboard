<?php

namespace Tests\Unit\Services;

use App\Services\NodeReportService;
use PHPUnit\Framework\TestCase;

class NodeReportServiceTest extends TestCase
{
    public function test_online_report_counts_distinct_devices_per_user(): void
    {
        $online = NodeReportService::normalizeOnline([
            '1' => ['1.1.1.1', '2.2.2.2', '1.1.1.1'],
            '7' => ['3.3.3.3'],
        ]);

        $this->assertSame([1 => 2, 7 => 1], $online);
    }

    public function test_online_report_drops_invalid_entries(): void
    {
        $online = NodeReportService::normalizeOnline([
            'abc' => ['1.1.1.1'],
            '0' => ['1.1.1.1'],
            '5' => 'not-a-list',
            '6' => [123, '', str_repeat('x', 65)],
            '8' => ['8.8.8.8'],
        ]);

        $this->assertSame([8 => 1], $online);
    }

    public function test_device_count_is_capped(): void
    {
        $ips = array_map(static fn($i) => "10.0.0.{$i}", range(1, 100));
        $online = NodeReportService::normalizeOnline(['3' => $ips]);

        $this->assertSame(NodeReportService::MAX_DEVICES_PER_USER, $online[3]);
    }

    public function test_status_maps_to_the_frontend_structure(): void
    {
        $status = NodeReportService::normalizeStatus([
            'cpu' => 12.344,
            'mem' => ['total' => 2048, 'used' => 1024],
            'disk' => ['total' => 100, 'used' => 40],
            'uptime' => 3600,
            'users' => 5,
            'sync' => ['ok' => false, 'error' => '  unsupported shadowsocks plugin  ', 'last_sync_at' => 1700000000],
        ]);

        $this->assertSame(12.34, $status['load_status']['cpu']);
        $this->assertSame(['total' => 2048, 'used' => 1024], $status['load_status']['mem']);
        $this->assertSame(['total' => 0, 'used' => 0], $status['load_status']['swap']);
        $this->assertSame(5, $status['metrics']['total_users']);
        $this->assertFalse($status['metrics']['kernel_status']);
        $this->assertSame('unsupported shadowsocks plugin', $status['metrics']['sync_error']);
        $this->assertSame(1700000000, $status['metrics']['last_sync_at']);
    }

    public function test_healthy_status_has_no_error(): void
    {
        $status = NodeReportService::normalizeStatus(['sync' => ['ok' => true, 'error' => null]]);

        $this->assertTrue($status['metrics']['kernel_status']);
        $this->assertNull($status['metrics']['sync_error']);
        $this->assertNull($status['metrics']['last_sync_at']);
    }

    public function test_status_values_are_clamped(): void
    {
        $status = NodeReportService::normalizeStatus([
            'cpu' => 250,
            'mem' => ['total' => -1, 'used' => 'x'],
            'sync' => ['error' => str_repeat('e', 2000)],
        ]);

        $this->assertSame(100.0, (float) $status['load_status']['cpu']);
        $this->assertSame(['total' => 0, 'used' => 0], $status['load_status']['mem']);
        $this->assertSame(NodeReportService::MAX_ERROR_LENGTH, mb_strlen($status['metrics']['sync_error']));
    }

    public function test_explicit_not_ok_is_unhealthy_even_without_error_text(): void
    {
        $status = NodeReportService::normalizeStatus([
            'sync' => ['ok' => false, 'error' => null, 'last_sync_at' => 1700000000],
        ]);

        $this->assertFalse($status['metrics']['kernel_status']);
        $this->assertNull($status['metrics']['sync_error']);
    }

    public function test_missing_sync_information_is_not_reported_as_healthy(): void
    {
        $status = NodeReportService::normalizeStatus(['cpu' => 1]);

        $this->assertFalse($status['metrics']['kernel_status']);
    }

    public function test_xrayr_status_without_ok_field_is_healthy_when_no_error(): void
    {
        $status = NodeReportService::normalizeStatus([
            'sync' => ['error' => '', 'last_sync_at' => 1700000000],
        ]);

        $this->assertTrue($status['metrics']['kernel_status']);
        $this->assertSame(1700000000, $status['metrics']['last_sync_at']);
    }

    public function test_resource_used_is_clamped_to_total(): void
    {
        $status = NodeReportService::normalizeStatus([
            'mem' => ['total' => 100, 'used' => 150],
            'swap' => ['total' => 0, 'used' => 20],
            'disk' => ['total' => 50, 'used' => -5],
            'sync' => ['ok' => true, 'error' => null],
        ]);

        $this->assertSame(['total' => 100, 'used' => 100], $status['load_status']['mem']);
        $this->assertSame(['total' => 0, 'used' => 0], $status['load_status']['swap']);
        $this->assertSame(['total' => 50, 'used' => 0], $status['load_status']['disk']);
    }
}
