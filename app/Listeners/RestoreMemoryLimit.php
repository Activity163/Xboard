<?php

namespace App\Listeners;

use Illuminate\Support\Facades\Log;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\WorkerStarting;

/**
 * Octane 常驻 worker 中 ini_set 不会在请求结束后自动复位。
 * UniProxy 拉取用户列表时会临时取消内存上限，这里记录 worker 启动时的
 * memory_limit，并在每个请求结束后恢复，避免该 worker 从此不再受内存上限约束。
 */
class RestoreMemoryLimit
{
    private static ?string $baseline = null;

    public function handle(object $event): void
    {
        if ($event instanceof WorkerStarting) {
            self::$baseline = (string) ini_get('memory_limit');
            return;
        }
        if ($event instanceof RequestTerminated) {
            self::restore();
        }
    }

    /**
     * 恢复为 worker 启动时的 memory_limit。请求结束后大对象已释放，
     * 先回收循环引用再恢复；当前占用仍高于原上限时 PHP 会拒绝设置，此时记日志并保留现状。
     */
    public static function restore(): void
    {
        if (self::$baseline === null || ini_get('memory_limit') === self::$baseline) {
            return;
        }
        gc_collect_cycles();
        if (@ini_set('memory_limit', self::$baseline) === false) {
            Log::warning('Failed to restore memory_limit after request', [
                'baseline' => self::$baseline,
                'usage' => memory_get_usage(true),
            ]);
        }
    }
}
