<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Server as ServerModel;
use App\Services\ServerService;
use Closure;
use Illuminate\Http\Request;

class Server
{
    /**
     * 节点被禁用时返回给后端的信号：HTTP 410 + 该响应头。
     * XrayR 只在两者同时出现时下线节点，其他错误（网络、5xx、节点不存在）
     * 仍按"面板暂不可用"处理并保留现有服务，避免误下线。
     */
    public const NODE_STATE_HEADER = 'X-Node-State';
    public const NODE_STATE_DISABLED = 'disabled';

    public function handle(Request $request, Closure $next, ?string $nodeType = null)
    {
        $request->validate([
            'token' => [
                'string', 'required',
                function ($attribute, $value, $fail) {
                    if ($value !== admin_setting('server_token')) {
                        $fail("Invalid {$attribute}");
                    }
                },
            ],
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
            throw new ApiException('Server does not exist');
        }
        // 禁用的节点不再下发配置与用户，但仍接受 push，
        // 以便后端把下线前最后一段流量上报回来。
        // 只有显式 false 才算禁用：存量库里的 NULL（迁移 2026_04_18
        // 之前没有这一列，之后也没回填）等价于旧行为的启用。
        if ($serverInfo->enabled === false && !$this->allowsDisabledNode($request)) {
            return response()
                ->json([
                    'status' => 'fail',
                    'message' => 'Server is disabled',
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
