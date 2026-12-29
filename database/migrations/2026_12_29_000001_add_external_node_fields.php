<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * 外部单节点（如导入的 vless:// 分享链接）只随订阅下发，不交给本地 XrayR 托管。
     * node_source 区分本地托管节点（local，默认）与外部节点（external）；
     * external_password 保存外部节点固定的 UUID / 密码，订阅时不按面板用户 UUID 派生。
     */
    public function up(): void
    {
        if (!Schema::hasTable('v2_server')) {
            return;
        }

        $hasNodeSource = Schema::hasColumn('v2_server', 'node_source');
        $hasExternalPassword = Schema::hasColumn('v2_server', 'external_password');

        if (!$hasNodeSource || !$hasExternalPassword) {
            Schema::table('v2_server', function (Blueprint $table) use ($hasNodeSource, $hasExternalPassword) {
                if (!$hasNodeSource) {
                    $table->string('node_source', 16)->default('local');
                }
                if (!$hasExternalPassword) {
                    $table->string('external_password', 512)->nullable();
                }
            });
        }

        DB::table('v2_server')->whereNull('node_source')->update(['node_source' => 'local']);
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_server')) {
            return;
        }
        $columns = [];
        if (Schema::hasColumn('v2_server', 'node_source')) {
            $columns[] = 'node_source';
        }
        if (Schema::hasColumn('v2_server', 'external_password')) {
            $columns[] = 'external_password';
        }
        if ($columns) {
            Schema::table('v2_server', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
