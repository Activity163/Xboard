<?php

namespace App\Http\Middleware;

use App\Models\Server as ServerModel;
use App\Services\ServerService;
use App\Support\NodeToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class Server
{
    /**
     * 节点被禁用时返回给后端的信号：HTTP 410 + 该响应头。
     * XrayR 只在"状态码 + 响应头"同时出现时下线节点；网络错误、5xx、没有该
     * 响应头的 404（反代或路由问题）仍按"面板暂不可用"处理并保留现有服务，
     * 避免误下线。
     */
    public const NODE_STATE_HEADER = 'X-Node-State';
    public const NODE_STATE_DISABLED = 'disabled';
    /**
     * 节点已从面板删除、而节点端仍指向它时返回的信号：HTTP 404 + 该响应头。
     * 与 disabled 同构：节点端下线并删除本地快照，避免出现"面板里没有、节点
     * 还在服务"的幽灵节点。单独的 404 不算信号（反代、路由错误也会 404）。
     */
    public const NODE_STATE_ABSENT = 'absent';

    public function handle(Request $request, Closure $next, ?string $nodeType = null)
    {
        // 通讯密钥优先读请求头：放在 URL 里会进入访问日志、反向代理与 CDN 记录。
        // 常量时间比较，未配置密钥（安装未完成）时一律拒绝。
        $presented = NodeToken::fromRequest($request->header(NodeToken::HEADER), $request->input('token'));
        if (!NodeToken::matches($presented, admin_setting('server_token'))) {
            throw ValidationException::withMessages(['token' => 'Invalid token']);
        }

        $request->validate([
            'node_id' => 'required',
            'node_type' => [
                'nullable',
                function ($attribute, $value, $fail) use ($request) {
                    if ($value === 'v2node') {
                        $value = null;
                    }
                    if (!ServerModel::isValidType($value)) {
                        $fail('Invalid node type specified');
                        return;
                    }
                    $request->merge([$attribute => ServerModel::normalizeType($value)]);
                },
            ]
        ]);

        $nodeType = $request->input('node_type', $nodeType);
        $normalizedNodeType = ServerModel::normalizeType($nodeType);
        $serverInfo = ServerService::getServer(
            $request->input('node_id'),
            $normalizedNodeType
        );
        if (!$serverInfo) {
            // 节点已被删除（本机配置仍指向它）。用 404 + X-Node-State: absent
            // 明确表达原因：XrayR 据此下线并删除快照，而不是继续用旧快照做
            // 幽灵节点。旧版 XrayR 只把它当作普通 404，行为与改动前一致。
            return response()
                ->json([
                    'status' => 'fail',
                    'message' => 'Server does not exist',
                    'data' => null,
                    'error' => null,
                ], 404)
                ->header(self::NODE_STATE_HEADER, self::NODE_STATE_ABSENT);
        }
        // 外部节点（导入的分享链接）只随订阅下发，不由本面板的 XrayR 托管。
        // 若外部节点 ID 被误配到 XrayR，返回 404 + absent 让其后端主动下线，
        // 防止把外部节点的地址/端口当作本地入站启动。
        if ($serverInfo->isExternal()) {
            return response()
                ->json([
                    'status' => 'fail',
                    'message' => 'External subscription-only node is not managed by XrayR',
                    'data' => null,
                    'error' => null,
                ], 404)
                ->header(self::NODE_STATE_HEADER, self::NODE_STATE_ABSENT);
        }
        // 禁用的节点不再下发配置与用户，但仍接受 push，
        // 以便后端把下线前最后一段流量上报回来。
        // 只有显式 false 才算禁用：存量库里的 NULL（迁移 2026_04_18
        // 之前没有这一列，之后也没回填）等价于旧行为的启用。
        $quotaExhausted = $serverInfo->isQuotaExhausted();
        if (($serverInfo->enabled === false || $quotaExhausted) && !$this->allowsDisabledNode($request)) {
            return response()
                ->json([
                    'status' => 'fail',
                    'message' => $quotaExhausted ? 'Server quota exhausted' : 'Server is disabled',
                    'data' => null,
                    'error' => null,
                ], 410)
                ->header(self::NODE_STATE_HEADER, self::NODE_STATE_DISABLED);
        }

        $request->attributes->set('node_info', $serverInfo);

        return $next($request);
    }

    /**
     * 节点禁用后仍放行的接口：仅流量上报。
     */
    private function allowsDisabledNode(Request $request): bool
    {
        return $request->isMethod('POST')
            && $request->route()?->getActionMethod() === 'push';
    }
}
