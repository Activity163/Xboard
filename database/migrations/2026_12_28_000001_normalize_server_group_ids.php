<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * v2_server.group_ids 统一存成字符串 ID 数组。
     *
     * SQLite 的 json_each 对整数和字符串比较是严格类型：旧接口提交 [1]
     * 后，订阅查询 whereJsonContains('group_ids', '1') 匹配不到任何节点。
     * 新写入已由 Server 模型规范化，这里回填存量数据。
     */
    public function up(): void
    {
        if (!Schema::hasTable('v2_server') || !Schema::hasColumn('v2_server', 'group_ids')) {
            return;
        }

        DB::table('v2_server')
            ->whereNotNull('group_ids')
            ->orderBy('id')
            ->chunkById(500, function ($servers) {
                foreach ($servers as $server) {
                    $raw = $server->group_ids;
                    $groups = is_string($raw) ? json_decode($raw, true) : $raw;
                    if (!is_array($groups)) {
                        continue;
                    }
                    $normalized = [];
                    foreach ($groups as $group) {
                        if (is_int($group) || (is_string($group) && ctype_digit($group))) {
                            $normalized[] = (string) $group;
                        }
                    }
                    $encoded = json_encode(array_values(array_unique($normalized)));
                    if ($encoded !== $raw) {
                        DB::table('v2_server')->where('id', $server->id)->update(['group_ids' => $encoded]);
                    }
                }
            });
    }

    public function down(): void
    {
        // 数据规范化不可逆；旧版查询也能处理字符串数组，无需回退。
    }
};
