<?php

namespace App\Apps\CmsproLocalservice\Controllers\Admin\Api;

use App\Apps\CmsproLocalservice\Services\TerminalService;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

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

    /**
     * 流式执行一条命令（SSE），输出逐行实时推送。
     *
     * 事件契约（data: {...}）：
     *   {"type":"line","text":"..."}              每行输出
     *   {"type":"done","exit_code":N,"cwd":".."}  结束（cwd 仅内置 cd 时变更）
     *   {"type":"error","text":"..."}             执行异常
     *
     * 执行链路：Go 在线时代理其 /api/exec/stream（SSE 直通）；
     * Go 离线降级 PHP proc_open 流式执行；proc_open 被禁时返回 JSON 503（前端降级同步接口）。
     */
    public function stream(Request $request)
    {
        try {
            return $this->doStream($request);
        } catch (\Throwable $e) {
            // 未知异常不裸奔 500：记录完整上下文，返回可读消息供前端展示与定位
            Log::error('命令终端流式执行异常', [
                'command' => (string) $request->input('command'),
                'cwd' => (string) $request->input('cwd', ''),
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            return ApiResponse::error(500, '命令终端执行异常: ' . $e->getMessage());
        }
    }

    /**
     * 流式执行一条命令（SSE），输出逐行实时推送。
     *
     * 事件契约（data: {...}）：
     *   {"type":"line","text":"..."}              每行输出
     *   {"type":"done","exit_code":N,"cwd":".."}  结束（cwd 仅内置 cd 时变更）
     *   {"type":"error","text":"..."}             执行异常
     *
     * 执行链路：Go 在线时代理其 /api/exec/stream（SSE 直通）；
     * Go 离线降级 PHP proc_open 流式执行；proc_open 被禁时返回 JSON 503（前端降级同步接口）。
     */
    protected function doStream(Request $request)
    {
        $validator = validator($request->all(), [
            'command' => 'required|string|max:2000',
            'cwd' => 'nullable|string|max:1000',
            'timeout' => 'nullable|integer|min:1|max:300',
        ]);
        if ($validator->fails()) {
            return ApiResponse::error(422, '参数验证失败', $validator->errors()->toArray());
        }

        $command = trim((string) $request->input('command'));
        $cwd = (string) $request->input('cwd', '');
        $timeout = min(max((int) $request->input('timeout', 30), 1), 300);

        // cd 为内置命令：同步解析目录，直接推 done 事件
        if ($this->service->isBuiltinCd($command)) {
            $result = $this->service->exec($command, $cwd, 5);
            if ($result['code'] !== 0) {
                return ApiResponse::error($result['code'], $result['message']);
            }
            $cwdNew = $result['data']['cwd'];
            return $this->sseResponse(function () use ($cwdNew) {
                $this->ssePush(['type' => 'done', 'exit_code' => 0, 'cwd' => $cwdNew]);
            });
        }

        $online = $this->service->isServiceOnline();

        // 本地服务离线且 PHP 无法自行执行 → 返回 JSON，由前端降级同步接口给出提示
        if (!$online && !function_exists('proc_open')) {
            return ApiResponse::error(503, '本地服务未运行且 PHP proc_open 被禁用，无法执行命令；请先在仪表盘启动本地服务');
        }

        $task = $this->service->prepareStreamTask($command, $cwd, $timeout);

        Log::info('命令终端流式执行命令', [
            'command' => $command,
            'cwd' => $task['script'] !== null ? $cwd : '', // Windows bat 内已含 cd，日志记会话目录
            'timeout' => $timeout,
            'via' => $online ? 'stream-service' : 'stream-php',
            'admin_id' => auth('admin')->id(),
        ]);

        return $this->sseResponse(function () use ($task, $online, $timeout) {
            $push = fn (array $payload) => $this->ssePush($payload);
            try {
                $streamed = false;

                // 优先经本地 Go 服务流式执行
                if ($online) {
                    $streamed = $this->proxyGoStream($task, $timeout, $push);
                }

                // Go 不可达时降级 PHP proc_open 流式执行
                if (!$streamed) {
                    $this->phpStream($task, $timeout, $push);
                }
            } catch (\Throwable $e) {
                // SSE 已开始，状态码不可变更：以 error 事件告知前端
                Log::error('命令终端流式执行中断', ['error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
                $push(['type' => 'error', 'text' => '执行中断: ' . $e->getMessage()]);
            }
        });
    }

    /**
     * SSE 响应（回调前清空输出缓冲层，逐块 flush，禁用服务器缓冲）。
     */
    protected function sseResponse(\Closure $callback)
    {
        return response()->stream(function () use ($callback) {
            // 清空全部输出缓冲层并关闭压缩，保证 SSE 逐块实时到达浏览器
            @ini_set('zlib.output_compression', '0');
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            $callback();
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * 推送一条 SSE 事件。
     */
    protected function ssePush(array $payload): void
    {
        echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
    }

    /**
     * 经本地 Go 服务流式代理执行。
     * 客户端断开（connection_aborted）时中止转发，Go 端检测连接断开自动终止进程。
     *
     * @return bool 是否成功走完流式链路（false = Go 不可达，调用方降级）
     */
    protected function proxyGoStream(array $task, int $timeout, \Closure $push): bool
    {
        $payload = array_merge($task, ['app_id' => 'cmspro.localservice']);
        $ch = curl_init($this->service->goBaseUrl() . '/api/exec/stream');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->service->goAuthToken(),
                'Content-Type: application/json',
                'Accept: text/event-stream',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($push) {
                if (connection_aborted()) {
                    return -1; // 中止传输（Go 端随之终止进程）
                }
                // 逐块原样转发（SSE 格式由 Go 端保证）
                echo $chunk;
                $this->sseFlush();
                return strlen($chunk);
            },
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $timeout + 15,
        ]);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $errmsg = curl_error($ch);
        curl_close($ch);

        // 连接失败（服务不可达/被断开）→ 降级；其余（超时中止等）视为已流式完成
        if ($errno === CURLE_COULDNT_CONNECT || $errno === CURLE_COULDNT_RESOLVE_HOST) {
            return false;
        }
        if ($errno !== 0 && $errno !== CURLE_OPERATION_TIMEDOUT && $errno !== CURLE_WRITE_ERROR && $errno !== CURLE_ABORTED_BY_CALLBACK) {
            $push(['type' => 'error', 'text' => '本地服务流式连接中断: ' . $errmsg]);
        }
        return true;
    }

    /**
     * PHP proc_open 流式执行降级（本地服务离线时）。
     */
    protected function phpStream(array $task, int $timeout, \Closure $push): void
    {
        if (!function_exists('proc_open')) {
            $push(['type' => 'error', 'text' => '本地服务未运行且 PHP proc_open 被禁用，无法执行命令；请先在仪表盘启动本地服务']);
            return;
        }

        $isWindows = $task['script'] !== null;
        $batPath = null;
        if ($isWindows) {
            $batPath = tempnam(sys_get_temp_dir(), 'cmspro_term_') . '.bat';
            file_put_contents($batPath, $task['script']);
            $cmd = 'cmd /c "' . $batPath . '"';
        } else {
            $cmd = $task['command'];
        }

        $pipes = [];
        $proc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            $push(['type' => 'error', 'text' => 'PHP proc_open 启动进程失败']);
            return;
        }
        fclose($pipes[0]);
        fclose($pipes[2]);
        stream_set_blocking($pipes[1], false);

        $deadline = microtime(true) + $timeout;
        $exitCode = 0;
        while (true) {
            if (connection_aborted()) {
                proc_terminate($proc);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc);
                $exitCode = -1;
                break;
            }
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 200000) > 0) {
                $line = fgets($pipes[1], 65536);
                if ($line === false || $line === '') {
                    break; // 进程输出结束
                }
                $text = $isWindows ? $this->service->fixOutputLine($line) : rtrim($line, "\r\n");
                $push(['type' => 'line', 'text' => $text]);
            }
        }

        // 收尾：先关管道再 proc_close（proc_close 会关闭剩余管道，顺序不能颠倒）
        $status = proc_get_status($proc);
        if (!empty($status['running'])) {
            proc_terminate($proc);
            $exitCode = -1;
        } else {
            $exitCode = (int) ($status['code'] ?? 0);
        }
        fclose($pipes[1]); // stderr 已在开头关闭
        proc_close($proc);
        if ($batPath !== null) {
            @unlink($batPath);
        }

        $push(['type' => 'done', 'exit_code' => $exitCode]);
    }

    /**
     * 冲刷全部输出缓冲层（SSE 实时推送必需）。
     */
    protected function sseFlush(): void
    {
        while (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
