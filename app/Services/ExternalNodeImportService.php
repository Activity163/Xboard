<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerGroup;
use InvalidArgumentException;

/**
 * 批量导入外部分享链接节点：落库为 node_source = external 的 Server 记录，
 * 只跟随面板订阅下发，不参与本地 XrayR 托管。
 */
class ExternalNodeImportService
{
    public function __construct(private readonly NodeShareLinkParser $parser = new NodeShareLinkParser())
    {
    }

    /**
     * @param string|array $linksInput 换行分隔的链接文本或链接数组
     * @param array $options group_ids / name_prefix / rate / show
     * @return array{created:int,nodes:array<int,array>,failed:array<int,array>}
     */
    public function import(string|array $linksInput, array $options = []): array
    {
        $links = NodeShareLinkParser::splitLinks($linksInput);
        if (empty($links)) {
            throw new InvalidArgumentException('没有可导入的有效链接（支持 vless://、vmess://、ss://）');
        }
        if (count($links) > 200) {
            throw new InvalidArgumentException('单次最多导入 200 条链接');
        }

        $groupIds = $this->resolveGroupIds($options['group_ids'] ?? null);
        $namePrefix = trim((string) ($options['name_prefix'] ?? ''));
        $rate = isset($options['rate']) ? (float) $options['rate'] : 0.0;
        $show = !array_key_exists('show', $options) || (bool) $options['show'];

        $nextSort = (int) Server::max('sort');
        $createdNodes = [];
        $failed = [];

        foreach ($links as $link) {
            try {
                $parsed = $this->parser->parse($link);
                $nextSort++;
                $attrs = [
                    'type' => $parsed['type'],
                    'name' => $namePrefix . $parsed['name'],
                    'host' => $parsed['host'],
                    'port' => $parsed['port'],
                    'server_port' => $parsed['server_port'],
                    'node_source' => Server::SOURCE_EXTERNAL,
                    'external_password' => $parsed['external_password'],
                    'protocol_settings' => $parsed['protocol_settings'],
                    'group_ids' => $groupIds,
                    'show' => $show,
                    'enabled' => true,
                    'rate' => $rate,
                    'sort' => $nextSort,
                    // 外部节点流量不经过本面板，不设流量上限（0/NULL 均表示不限量）
                    'transfer_enable' => 0,
                ];
                $server = Server::create($attrs);
                $createdNodes[] = [
                    'id' => $server->id,
                    'name' => $server->name,
                    'type' => $server->type,
                    'host' => $server->host,
                    'port' => (int) $server->port,
                ];
            } catch (\Throwable $e) {
                $failed[] = [
                    'link' => mb_strlen($link) > 80 ? mb_substr($link, 0, 80) . '...' : $link,
                    'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : '保存失败：' . $e->getMessage(),
                ];
            }
        }

        return [
            'created' => count($createdNodes),
            'nodes' => $createdNodes,
            'failed' => $failed,
        ];
    }

    /**
     * 默认加入全部权限组，与后台新建节点逻辑保持一致；显式传入则校验存在性。
     */
    private function resolveGroupIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = array_filter(array_map('trim', explode(',', $raw)));
        }
        $allGroupIds = ServerGroup::query()->pluck('id')->map(static fn ($id) => (string) $id)->all();
        if (empty($raw) || !is_array($raw)) {
            return $allGroupIds;
        }
        $valid = [];
        foreach ($raw as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && in_array((string) $id, $allGroupIds, true)) {
                $valid[] = (string) $id;
            }
        }
        return array_values(array_unique($valid)) ?: $allGroupIds;
    }
}
