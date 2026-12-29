<?php

namespace Tests\Unit\Models;

use App\Models\Server;
use PHPUnit\Framework\TestCase;

class ServerQuotaTest extends TestCase
{
    private function server(array $attributes): Server
    {
        return (new Server())->forceFill($attributes);
    }

    public function test_null_or_zero_node_quota_is_unlimited(): void
    {
        $this->assertFalse($this->server(['transfer_enable' => null, 'u' => 1000, 'd' => 1000])->isQuotaExhausted());
        $this->assertFalse($this->server(['transfer_enable' => 0, 'u' => 1000, 'd' => 1000])->isQuotaExhausted());
    }

    public function test_finite_node_quota_is_exhausted_at_the_limit(): void
    {
        $this->assertFalse($this->server(['transfer_enable' => 1000, 'u' => 499, 'd' => 500])->isQuotaExhausted());
        $this->assertTrue($this->server(['transfer_enable' => 1000, 'u' => 500, 'd' => 500])->isQuotaExhausted());
        $this->assertTrue($this->server(['transfer_enable' => 1000, 'u' => 700, 'd' => 500])->isQuotaExhausted());
    }
}
