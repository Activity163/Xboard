<?php

namespace Tests\Unit\Models;

use App\Models\User;
use PHPUnit\Framework\TestCase;

class UserAvailabilityTest extends TestCase
{
    private function user(array $attributes): User
    {
        return (new User())->forceFill($attributes);
    }

    public function test_zero_or_null_traffic_limit_is_unlimited_and_available(): void
    {
        foreach ([0, null] as $limit) {
            $user = $this->user(['transfer_enable' => $limit, 'u' => 10 ** 12, 'd' => 10 ** 12, 'banned' => false, 'expired_at' => null]);
            $this->assertTrue($user->hasUnlimitedTraffic());
            $this->assertTrue($user->isAvailable());
            $this->assertSame(PHP_INT_MAX, $user->getRemainingTraffic());
        }
    }

    public function test_legacy_zero_expiry_is_permanent_and_available(): void
    {
        $user = $this->user(['transfer_enable' => 100, 'u' => 99, 'd' => 1, 'banned' => false, 'expired_at' => 0]);
        $this->assertTrue($user->isActive());
        $this->assertFalse($user->isAvailable());

        $user->transfer_enable = 101;
        $this->assertTrue($user->isAvailable());
    }

    public function test_expired_banned_or_exhausted_user_is_unavailable(): void
    {
        $this->assertFalse($this->user(['transfer_enable' => 100, 'u' => 0, 'd' => 0, 'banned' => true, 'expired_at' => null])->isAvailable());
        $this->assertFalse($this->user(['transfer_enable' => 100, 'u' => 0, 'd' => 0, 'banned' => false, 'expired_at' => time() - 1])->isAvailable());
        $this->assertFalse($this->user(['transfer_enable' => 100, 'u' => 100, 'd' => 0, 'banned' => false, 'expired_at' => null])->isAvailable());
        $this->assertFalse($this->user(['transfer_enable' => 100, 'u' => 0, 'd' => 101, 'banned' => false, 'expired_at' => null])->isAvailable());
    }
}
