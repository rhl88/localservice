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
            // 校验投递给 Go 的是 system.exec 任务
            $this->assertSame('system.exec', $payload['type'] ?? null);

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

        $capturedCommand = null;
        Http::fake(function ($request) use (&$capturedCommand) {
            $payload = json_decode($request->body(), true) ?: [];
            $capturedCommand = $payload['params']['command'] ?? null;

            return Http::response(['code' => 0, 'data' => ['stdout' => 'ok', 'exit_code' => 0]]);
        });

        $isWindows = PHP_OS_FAMILY === 'Windows';
        // 必须是真实存在的目录：normalizeCwd 会将不存在的会话目录回退为空
        $cwd = rtrim(realpath(sys_get_temp_dir()), '/\\');

        $response = $this->postJson('/api/admin/cmspro/localservice/terminal/exec', [
            'command' => 'ls -la',
            'cwd' => $cwd,
        ])->assertOk()->assertJsonPath('code', 0);

        // 命令包装 cd 前缀
        if ($isWindows) {
            $this->assertSame('cd /d "' . $cwd . '" && ls -la', $capturedCommand);
        } else {
            $this->assertSame("cd '" . $cwd . "' && ls -la", $capturedCommand);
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
}
