<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * v2_server.enabled 改为可空时（2026_04_18_000001）只给了默认值，
     * 没有回填存量行，结果全部存量节点停在 NULL。
     * 节点接口把 NULL 当禁用（!$server->enabled 为真），新镜像一上线
     * 就会把所有存量节点下线。这里统一补成启用，并给中间件留了
     * 「仅显式 false 才算禁用」的防御（见 Server middleware）。
     */
    public function up(): void
    {
        if (!Schema::hasColumn('v2_server', 'enabled')) {
            return;
        }

        DB::table('v2_server')
            ->whereNull('enabled')
            ->update(['enabled' => true]);
    }

    public function down(): void
    {
        // 回填不可逆：无法区分「被回填的 NULL」和「原本就写的 1」。
    }
};
