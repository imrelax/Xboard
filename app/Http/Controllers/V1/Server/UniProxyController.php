<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Services\DeviceStateService;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\JsonResponse;

class UniProxyController extends Controller
{
    public function __construct(
        private readonly DeviceStateService $deviceStateService
    ) {
    }

    private function getNodeInfo(Request $request)
    {
        return $request->attributes->get('node_info');
    }

    public function user(Request $request)
    {
        ini_set('memory_limit', -1);
        $node = $this->getNodeInfo($request);

        ServerService::touchNode($node);

        // 版本戳短路：如果客户端上次拿到的就是当前版本，直接 304，
        // 完全不查 6k 行、不序列化。相比原来「json_encode 整份列表再算 sha1」，
        // 304 命中成本从 ~160ms 压到亚毫秒级（仅一个 MAX(updated_at) 查询）。
        $version = ServerService::getAvailableUsersVersion($node);
        $etag = "\"v{$version}\"";
        if ($request->header('If-None-Match') === $etag) {
            return response(null, 304)->header('ETag', $etag);
        }

        $users = ServerService::getAvailableUsers($node);
        $response['users'] = $users instanceof \Illuminate\Support\Collection
            ? $users->values()->all()
            : array_values((array) $users);

        // 响应体一次序列化；ETag 用版本戳（而非内容哈希），
        // 保证下次请求能命中上面的版本戳短路分支（零计算 304）。
        $json = json_encode($response);

        return response($json, 200)
            ->header('Content-Type', 'application/json')
            ->header('ETag', $etag);
    }

    public function push(Request $request)
    {
        $res = json_decode(request()->getContent(), true);
        if (!is_array($res)) {
            return $this->fail([422, 'Invalid data format']);
        }

        $node = $this->getNodeInfo($request);

        ServerService::processTraffic($node, $res);

        return $this->success(true);
    }

    public function config(Request $request)
    {
        $node = $this->getNodeInfo($request);

        // 版本戳短路（同 user()）：v2_server.updated_at 在协议配置变更时更新。
        $version = ServerService::buildNodeConfigVersion($node);
        $etag = "\"v{$version}\"";
        if ($request->header('If-None-Match') === $etag) {
            return response(null, 304)->header('ETag', $etag);
        }

        $response = ServerService::buildNodeConfig($node);

        $response['base_config'] = [
            'push_interval' => (int) admin_setting('server_push_interval', 60),
            'pull_interval' => (int) admin_setting('server_pull_interval', 60)
        ];

        // 响应体一次序列化；ETag 用版本戳，保证下次请求命中版本戳短路。
        $json = json_encode($response);

        return response($json, 200)
            ->header('Content-Type', 'application/json')
            ->header('ETag', $etag);
    }

    public function alivelist(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);
        $deviceLimitUsers = ServerService::getAvailableUsers($node)
            ->where('device_limit', '>', 0);

        $alive = $this->deviceStateService->getAliveList(collect($deviceLimitUsers));

        return response()->json(['alive' => (object) $alive]);
    }

    public function alive(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);
        $data = json_decode(request()->getContent(), true);
        if ($data === null) {
            return response()->json(['error' => 'Invalid online data'], 400);
        }

        ServerService::processAlive($node->id, $data);

        return response()->json(['data' => true]);
    }

    public function status(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);

        $data = $request->validate([
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'required|integer|min:0',
            'swap.used' => 'required|integer|min:0',
            'disk.total' => 'required|integer|min:0',
            'disk.used' => 'required|integer|min:0',
        ]);

        ServerService::processStatus($node, $data);

        return response()->json(['data' => true, 'code' => 0, 'message' => 'success']);
    }
}
