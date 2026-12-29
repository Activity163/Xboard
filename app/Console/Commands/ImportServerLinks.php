<?php

namespace App\Console\Commands;

use App\Services\ExternalNodeImportService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ImportServerLinks extends Command
{
    protected $signature = 'server:import
        {links* : 一个或多个分享链接（支持 vless://、vmess://、ss://，也可换行分隔）}
        {--name-prefix= : 为导入节点名称添加前缀}
        {--group-ids= : 权限组 ID，逗号分隔；默认全部权限组}';

    protected $description = '导入外部节点分享链接，导入后随订阅下发（不交由本地 XrayR 托管）';

    public function handle(ExternalNodeImportService $service): int
    {
        $options = [];
        if ($this->option('name-prefix') !== null) {
            $options['name_prefix'] = $this->option('name-prefix');
        }
        if ($this->option('group-ids') !== null) {
            $options['group_ids'] = array_values(array_filter(array_map('trim', explode(',', $this->option('group-ids')))));
        }

        try {
            $result = $service->import($this->argument('links'), $options);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        foreach ($result['nodes'] as $node) {
            $this->info("[OK] #{$node['id']} {$node['name']} ({$node['type']} {$node['host']}:{$node['port']})");
        }
        foreach ($result['failed'] as $fail) {
            $this->warn("[FAIL] {$fail['link']} => {$fail['message']}");
        }
        $this->line(sprintf('完成：成功 %d 条，失败 %d 条。', $result['created'], count($result['failed'])));

        return $result['created'] === 0 && !empty($result['failed']) ? self::FAILURE : self::SUCCESS;
    }
}
