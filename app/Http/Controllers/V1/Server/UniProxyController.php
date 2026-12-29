<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Services\NodeReportService;
use App\Services\ServerService;
use Illuminate\Http\Request;

class UniProxyController extends Controller
{
    private function getNodeInfo(Request $request)
    {
        return $request->attributes->get('node_info');
    }

    public function user(Request $request)
    {
        // 大用户量节点的列表序列化需要较多内存，临时取消上限；
        // Octane 下由 RestoreMemoryLimit 在请求结束后恢复（F-13）。
        ini_set('memory_limit', '-1');
        $node = $this->getNodeInfo($request);

        ServerService::touchNode($node);

        $response['users'] = ServerService::getAvailableUsers($node);

        $eTag = sha1(json_encode($response));
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }

        return response($response)->header('ETag', "\"{$eTag}\"");
    }

    public function push(Request $request)
    {
        $res = json_decode(request()->getContent(), true);
        if (!is_array($res)) {
            return $this->fail([422, 'Invalid data format']);
        }

        $traffic = ServerService::normalizeTrafficReport($res);
        if ($traffic === null) {
            return $this->fail([422, 'Invalid traffic payload']);
        }

        $node = $this->getNodeInfo($request);

        ServerService::processTraffic($node, $traffic);

        return $this->success(true);
    }

    /**
     * 在线用户上报：{"uid": ["ip", ...]}，空对象表示当前无人在线。
     */
    public function alive(Request $request)
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->fail([422, 'Invalid data format']);
        }
        NodeReportService::recordOnlineUsers($this->getNodeInfo($request), $data);
        return $this->success(true);
    }

    /**
     * 负载与同步状态上报（F-07 / F-14）。
     */
    public function status(Request $request)
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->fail([422, 'Invalid data format']);
        }
        NodeReportService::recordStatus($this->getNodeInfo($request), $data);
        return $this->success(true);
    }

    public function config(Request $request)
    {
        $node = $this->getNodeInfo($request);
        $response = ServerService::buildNodeConfig($node);

        $response['base_config'] = [
            'push_interval' => (int) admin_setting('server_push_interval', 60),
            'pull_interval' => (int) admin_setting('server_pull_interval', 60)
        ];

        $eTag = sha1(json_encode($response));
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }
        return response($response)->header('ETag', "\"{$eTag}\"");
    }
}
