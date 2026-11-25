<?php

namespace App\Apps\CmsproLocalservice\Tests\Feature;

use App\Apps\CmsproLocalservice\Services\TerminalService;
use App\Apps\CmsproLocalservice\Tests\LocalserviceTestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * 命令终端接口（GET/POST /api/admin/cmspro/localservice/terminal/{info,exec}）
 *
 * 执行链路：PHP → 本地 Go 服务 system.exec 任务；服务不可用（503）时降级 PHP exec/shell_exec。
 * cd 为内置命令，由 TerminalService 直接解析目录并回传新 cwd，不投递给 shell。
 */
class TerminalApiTest extends LocalserviceTestCase
{
    public function test_info_requires_admin_login(): void
    {
        $this->getJson('/api/admin/cmspro/localservice/terminal/info')->assertStatus(401);
    }

    public function test_exec_requires_admin_login(): void
    {
        $this->postJson('/api/admin/cmspro/localservice/terminal/exec', ['command' => 'echo hi'])
            ->assertStatus(401);
    }

    public function test_info_returns_environment_contract_when_service_online(): void
    {
        $this->actingAdmin();

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/api/status')) {
                return Http::response(['code' => 0, 'data' => ['version' => '1.0.0']]);
            }
            // 初始 cwd 探测：system.exec 执行 echo %CD%（Windows）/ pwd（Linux）
            return Http::response([
                'code' => 0,
                'data' => ['stdout' => PHP_OS_FAMILY === 'Windows' ? "C:\\wwwroot\n" : "/var/www\n", 'exit_code' => 0],
            ]);
        });

        $response = $this->getJson('/api/admin/cmspro/localservice/terminal/info')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service_online', true)
            ->assertJsonPath('data.max_timeout', TerminalService::MAX_TIMEOUT);

        $data = $response->json('data');
        $expectedPlatform = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'linux';
        $this->assertSame($expectedPlatform, $data['platform']);
        $this->assertSame(PHP_OS_FAMILY === 'Windows' ? 'cmd.exe' : 'sh', $data['shell']);
        $this->assertNotEmpty($data['hostname']);
        $this->assertNotEmpty($data['cwd']);
    }

    public function test_info_marks_offline_service_and_falls_back_cwd(): void
    {
        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        $response = $this->getJson('/api/admin/cmspro/localservice/terminal/info')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.service_online', false);

        $this->assertNotEmpty($response->json('data.cwd'));
    }

    public function test_exec_via_service_returns_stdout_and_exit_code(): void
    {
        $this->actingAdmin();

        Http::fake(function ($request) {
            $payload = json_decode($request->body(), true) ?: [];
            // Windows 走 system.script（bat 规避 cmd /C 引号转义问题），Linux 走 system.exec
            $expectedType = PHP_OS_FAMILY === 'Windows' ? 'system.script' : 'system.exec';
            $this->assertSame($expectedType, $payload['type'] ?? null);

            return Http::response([
                'code' => 0,
                'data' => ['stdout' => "hi\n", 'exit_code' => 0],
            ]);
        });

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'echo hi',
            'cwd' => '',
            'timeout' => 30,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.stdout', "hi\n")
            ->assertJsonPath('data.exit_code', 0)
            ->assertJsonPath('data.via', 'service');

        $this->assertSame('', $response->json('data.cwd'));
    }

    public function test_exec_wraps_cwd_prefix_for_regular_command(): void
    {
        $this->actingAdmin();

        $capturedParams = null;
        Http::fake(function ($request) use (&$capturedParams) {
            $payload = json_decode($request->body(), true) ?: [];
            $capturedParams = $payload ?? [];

            return Http::response(['code' => 0, 'data' => ['stdout' => 'ok', 'exit_code' => 0]]);
        });

        $isWindows = PHP_OS_FAMILY === 'Windows';
        // 必须是真实存在的目录：normalizeCwd 会将不存在的会话目录回退为空
        $cwd = rtrim(realpath(sys_get_temp_dir()), '/\\');

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'ls -la',
            'cwd' => $cwd,
        ])->assertOk()->assertJsonPath('code', 0);

        // Windows：整段写临时 bat（@echo off + cd /d + 命令）；Linux：command 包装 cd 前缀
        if ($isWindows) {
            $this->assertSame('system.script', $capturedParams['type'] ?? null);
            $this->assertSame('bat', $capturedParams['params']['type'] ?? null);
            $this->assertStringContainsString('@echo off', $capturedParams['params']['script'] ?? '');
            $this->assertStringContainsString('cd /d "' . $cwd . '"', $capturedParams['params']['script'] ?? '');
            $this->assertStringContainsString('ls -la', $capturedParams['params']['script'] ?? '');
        } else {
            $this->assertSame('system.exec', $capturedParams['type'] ?? null);
            $this->assertSame("cd '" . $cwd . "' && ls -la", $capturedParams['params']['command'] ?? null);
        }
        // cwd 原样回传，维持会话目录
        $this->assertSame($cwd, $response->json('data.cwd'));
    }

    public function test_exec_transfers_service_business_error(): void
    {
        $this->actingAdmin();

        Http::fake(function () {
            return Http::response(['code' => 500, 'message' => '命令执行失败: exit status 2']);
        });

        $this->postJson('/api/admin/cmspro/localservice/terminal/exec', ['command' => 'bad-cmd'])
            ->assertOk()
            ->assertJsonPath('code', 500)
            ->assertJsonPath('message', '命令执行失败: exit status 2');
    }

    public function test_exec_falls_back_to_php_when_service_offline(): void
    {
        if (!function_exists('exec') && !function_exists('shell_exec')) {
            $this->markTestSkipped('PHP 环境禁用 exec/shell_exec，无法验证降级执行');
        }

        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'echo terminal-fallback-ok',
        ])->assertOk()->assertJsonPath('code', 0);

        $this->assertSame('php', $response->json('data.via'));
        $this->assertStringContainsString('terminal-fallback-ok', (string) $response->json('data.stdout'));
    }

    public function test_builtin_cd_switches_session_cwd(): void
    {
        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        $target = realpath(sys_get_temp_dir());

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'cd ' . $target,
            'cwd' => '',
        ])->assertOk()->assertJsonPath('code', 0);

        $data = $response->json('data');
        $this->assertSame(0, $data['exit_code']);
        $this->assertSame('builtin', $data['via']);
        $this->assertSame($target, $data['cwd']);
    }

    public function test_builtin_cd_nonexistent_path_keeps_cwd_and_reports_error(): void
    {
        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        $badPath = PHP_OS_FAMILY === 'Windows' ? 'C:\\__no_such_dir__\\x' : '/__no_such_dir__/x';

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'cd ' . $badPath,
            'cwd' => '',
        ])->assertOk()->assertJsonPath('code', 0);

        $data = $response->json('data');
        $this->assertSame(1, $data['exit_code']);
        $this->assertSame('', $data['cwd']);
        $this->assertNotSame('', $data['stdout']);
    }

    public function test_builtin_cd_parent_directory_switches_up(): void
    {
        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        // cd .. 必须切到上一级（回归：此前 ltrim($arg, './') 会把 '..' 的点剥光解析回原目录）
        $parent = rtrim(realpath(sys_get_temp_dir()), '/\\');
        $expected = rtrim(realpath(dirname($parent)), '/\\');

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'cd ..',
            'cwd' => $parent,
        ])->assertOk()->assertJsonPath('code', 0);

        $data = $response->json('data');
        $this->assertSame(0, $data['exit_code']);
        $this->assertSame($expected, $data['cwd']);
    }

    public function test_builtin_cd_windows_drive_letter_switches_drive(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('盘符切换仅适用于 Windows');
        }

        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        // 裸盘符 D: / 带路径盘符 / cd /d 开关均应切换会话目录
        foreach (['C:', 'cd /d C:\\', 'C:\\Windows'] as $index => $cmd) {
            $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
                'command' => $cmd,
                'cwd' => '',
            ])->assertOk()->assertJsonPath('code', 0);

            $data = $response->json('data');
            $this->assertSame(0, $data['exit_code'], "命令 [{$cmd}] 应回成功");
            $this->assertSame('builtin', $data['via']);
            $this->assertStringStartsWith('C:', $data['cwd'], "命令 [{$cmd}] 应切换到 C 盘");
        }
    }

    public function test_exec_validates_params(): void
    {
        $this->actingAdmin();

        // 空命令
        $this->postJson('/api/admin/cmspro/localservice/terminal/exec', ['command' => ''])
            ->assertOk()
            ->assertJsonPath('code', 422);

        // 超时越界
        $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'echo hi',
            'timeout' => 999,
        ])->assertOk()->assertJsonPath('code', 422);
    }

    public function test_exec_timeout_above_limit_is_rejected(): void
    {
        $this->actingAdmin();

        // 接口层直接拒绝越界超时（前端下拉最大 300 秒）
        $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'echo hi',
            'timeout' => 5000,
        ])->assertOk()->assertJsonPath('code', 422);
    }

    /**
     * fixGbkOutput 启发式：GBK 直通（Go utf8.Valid 门控缺陷）还原、正常 UTF-8 与 ASCII 零误伤。
     */
    public function test_gbk_output_fix_handles_passthrough_and_utf8(): void
    {
        $service = app(TerminalService::class);
        $method = new \ReflectionMethod($service, 'fixGbkOutput');
        $method->setAccessible(true);
        $fix = fn (string $s) => $method->invoke($service, $s);

        // GBK 原始字节（非法 UTF-8）→ 常规 GBK 转码
        $gbkBytes = iconv('UTF-8', 'GBK', '系统找不到指定的路径。');
        $this->assertStringContainsString('系统找不到指定的路径。', $fix($gbkBytes));

        // 正确的 UTF-8 中文输出 → 原样保留
        $correct = "正在 Ping www.baidu.com\n来自 183.240.99.224 的回复: 字节=32 时间=24ms";
        $this->assertSame($correct, $fix($correct));

        // 纯 ASCII → 原样保留
        $ascii = "Microsoft Windows [Version 10.0.19045]\r\nC:\\Windows\\system32>";
        $this->assertSame($ascii, $fix($ascii));
    }

    public function test_stream_requires_admin_login(): void
    {
        $this->postJson('/api/admin/cmspro/localservice/terminal/stream', ['command' => 'echo hi'])
            ->assertStatus(401);
    }

    public function test_stream_validates_params(): void
    {
        $this->actingAdmin();

        // 空命令
        $this->postJson('/api/admin/cmspro/localservice/terminal/stream', ['command' => ''])
            ->assertOk()
            ->assertJsonPath('code', 422);

        // 超时越界
        $this->postJson('/api/admin/cmspro/localservice/terminal/stream', [
            'command' => 'echo hi',
            'timeout' => 999,
        ])->assertOk()->assertJsonPath('code', 422);
    }

    public function test_stream_builtin_cd_returns_sse_done(): void
    {
        $this->actingAdmin();

        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        $target = realpath(sys_get_temp_dir());

        $response = $this->post('/api/admin/cmspro/localservice/terminal/stream', [
            'command' => 'cd ' . $target,
            'cwd' => '',
        ]);

        // SSE 响应头（回调会清空输出缓冲层，响应体经浏览器流式读取，此处验证头与响应类型）
        $response->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response->baseResponse);

        // cd 解析逻辑（done 事件携带新 cwd）由内置 cd 用例覆盖，此处直接验证服务层结果
        $result = app(TerminalService::class)->exec('cd ' . $target, '');
        $this->assertSame(0, $result['data']['exit_code']);
        $this->assertSame($target, $result['data']['cwd']);
    }

    public function test_stream_falls_back_to_php_proc_open_when_service_offline(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('PHP 环境禁用 proc_open，无法验证流式降级');
        }

        // 本地服务离线（Go 不可达）→ 降级 PHP proc_open 流式执行。
        // 直接驱动 phpStream 事件流验证（HTTP 层的响应缓冲清空会破坏测试框架的响应捕获）
        Http::fake(function () {
            throw new ConnectionException('connection refused');
        });

        $controller = app(\App\Apps\CmsproLocalservice\Controllers\Admin\Api\TerminalApiController::class);
        $service = app(TerminalService::class);
        $task = $service->prepareStreamTask('echo stream-fallback-ok', '', 10);

        $this->assertFalse($service->isServiceOnline());

        $events = [];
        $method = new \ReflectionMethod($controller, 'phpStream');
        $method->setAccessible(true);
        $method->invoke($controller, $task, 10, function (array $payload) use (&$events) {
            $events[] = $payload;
        });

        $lines = array_filter($events, fn ($e) => $e['type'] === 'line');
        $allText = implode("\n", array_column($lines, 'text'));
        $this->assertStringContainsString('stream-fallback-ok', $allText);

        $done = array_values(array_filter($events, fn ($e) => $e['type'] === 'done'));
        $this->assertCount(1, $done);
        $this->assertSame(0, $done[0]['exit_code']);
    }
}
