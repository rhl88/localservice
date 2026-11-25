<?php

namespace App\Apps\CmsproLocalservice\Controllers\Admin\Api;

use App\Apps\CmsproLocalservice\Services\TerminalService;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;

class TerminalApiController
{
    public function __construct(private TerminalService $service) {}

    /**
     * 终端环境信息（平台、shell、主机名、初始目录、服务在线状态）。
     */
    public function info()
    {
        return ApiResponse::success($this->service->info());
    }

    /**
     * 执行一条命令。
     */
    public function exec(Request $request)
    {
        $validator = validator($request->all(), [
            'command' => 'required|string|max:2000',
            'cwd' => 'nullable|string|max:1000',
            'timeout' => 'nullable|integer|min:1|max:300',
        ]);
        if ($validator->fails()) {
            return ApiResponse::error(422, '参数验证失败', $validator->errors()->toArray());
        }

        $result = $this->service->exec(
            (string) $request->input('command'),
            (string) $request->input('cwd', ''),
            (int) $request->input('timeout', 30)
        );

        if ($result['code'] !== 0) {
            return ApiResponse::error($result['code'], $result['message'], $result['data'] ?? null);
        }
        return ApiResponse::success($result['data']);
    }
}
