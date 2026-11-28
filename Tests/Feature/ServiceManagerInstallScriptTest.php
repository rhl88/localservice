<?php

namespace App\Apps\CmsproLocalservice\Tests\Feature;

use App\Apps\CmsproLocalservice\Services\ServiceManager;
use App\Apps\CmsproLocalservice\Tests\LocalserviceTestCase;
use Illuminate\Support\Facades\Http;

/**
 * 测试替身：将二进制保存路径 / 状态文件 / 版本标记 / 脚本输出重定向到临时目录，
 * 避免测试污染真实应用 Bin 目录、版本标记与运行配置
 */
class TempDirInstallManager extends ServiceManager
{
    public string $tmpDir;
    public ?string $fakeLocalVersion = null;

    public function __construct()
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cmspro_install_test_' . uniqid();
        @mkdir($this->tmpDir . DIRECTORY_SEPARATOR . 'Bin', 0755, true);
    }

    protected function binarySavePath(): string
    {
        return $this->tmpDir . DIRECTORY_SEPARATOR . 'Bin' . DIRECTORY_SEPARATOR . 'cmspro-local-service';
    }

    public function currentBinaryPath(): string
    {
        return $this->binarySavePath();
    }

    protected function installStatePath(): string
    {
        return $this->tmpDir . DIRECTORY_SEPARATOR . 'install_state.json';
    }

    protected function localBinaryVersion(): ?string
    {
        return $this->fakeLocalVersion;
    }

    public function writeBinaryVersion(string $version): void
    {
        if ($version !== '') {
            $this->fakeLocalVersion = $version;
        }
    }

    protected function scriptDir(): string
    {
        return $this->tmpDir;
    }

    public function syncConfig(): string
    {
        return '';
    }

    /**
     * 强制 Linux 分支，使安装脚本内容断言在各平台测试机上一致
     */
    public function isWindows(): bool
    {
        return false;
    }
}

/**
 * ServiceManager · 生成安装脚本分段状态机测试
 *
 * 背景：生成安装脚本前需确保二进制为版本服务器最新版，本地落后时同步下载几十 MB。
 * 原单请求同步下载无进度且可能被网关超时中断，现改为分段状态机
 * （start → 轮询 step：download 分片断点续传 → generate 生成脚本 → finished/failed），
 * 前端交互对齐仪表盘更新流程。
 */
class ServiceManagerInstallScriptTest extends LocalserviceTestCase
{
    /** @var array 版本服务器 latest 接口下发的版本信息 */
    protected array $latest = [
        'version' => '1.3.2',
        'download_url' => '/files/local-service/1.3.2/windows/cmspro-local-service.exe',
        'file_size' => 0,
        'checksum' => '',
        'changelog' => '测试版本',
    ];

    /** @var string 模拟的二进制文件内容 */
    protected string $binaryContent = 'FAKE-BINARY-CONTENT';

    protected function tearDown(): void
    {
        \Mockery::close();
        if (isset($this->manager) && is_dir($this->manager->tmpDir)) {
            foreach (glob($this->manager->tmpDir . '/*') ?: [] as $f) {
                @is_dir($f) ? @rmdir($f) : @unlink($f);
            }
            foreach (glob($this->manager->tmpDir . '/Bin/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->manager->tmpDir . '/Bin');
            @rmdir($this->manager->tmpDir);
        }
        parent::tearDown();
    }

    protected function newManager(): TempDirInstallManager
    {
        $this->latest['file_size'] = strlen($this->binaryContent);
        $this->latest['checksum'] = hash('sha256', $this->binaryContent);
        return $this->manager = new TempDirInstallManager();
    }

    /**
     * 按地址分发 fake：latest 接口返回版本信息，下载地址返回二进制内容。
     * 版本信息在闭包内惰性读取（保证 file_size/checksum 已就绪）。
     * $downloadContent 用于模拟下载内容损坏（与登记的校验值不符）。
     */
    protected function fakeVersionServer(?array $latestOverride = null, ?int $status = null, ?string $downloadContent = null): void
    {
        $override = $latestOverride;
        $statusVal = $status;
        $content = $downloadContent ?? $this->binaryContent;
        Http::fake(function ($request) use ($override, $statusVal, $content) {
            $url = $request->url();
            if (str_contains($url, '/api/versionsvr/local-service/latest')) {
                if ($statusVal !== null) {
                    return Http::response(['code' => $statusVal, 'message' => '版本服务器不可用'], 500);
                }
                return Http::response(['code' => 0, 'data' => array_merge($this->latest, $override ?? [])]);
            }
            return Http::response($content);
        });
    }

    /**
     * 经反射读写状态文件（状态方法为 protected，仅测试内使用）
     */
    protected function callStateMethod(string $method, array $args = []): mixed
    {
        $ref = new \ReflectionMethod($this->manager, $method);
        $ref->setAccessible(true);
        return $ref->invoke($this->manager, ...$args);
    }

    protected function readState(): ?array
    {
        return $this->callStateMethod('readInstallState');
    }

    public function test_本地已是最新版本时直接生成脚本返回finished(): void
    {
        $this->fakeVersionServer();
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), $this->binaryContent);
        $manager->fakeLocalVersion = $this->latest['version'];

        $res = $manager->installScriptStart();

        $this->assertEquals(0, $res['code'], $res['message'] ?? '');
        $this->assertSame('finished', $res['data']['step']);
        $this->assertNotEmpty($res['data']['result']['script_path']);
        // 结果已持久化到状态文件（幂等轮询可读）
        $state = $this->readState();
        $this->assertSame('finished', $state['step']);
        $this->assertSame($res['data']['result']['script_path'], $state['result']['script_path']);
    }

    public function test_本地落后时创建分段下载任务(): void
    {
        $this->fakeVersionServer();
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), 'OLD');
        $manager->fakeLocalVersion = '1.0.0';

        $res = $manager->installScriptStart();

        $this->assertEquals(0, $res['code'], $res['message'] ?? '');
        $this->assertSame('download', $res['data']['step']);
        $this->assertNotSame('', $res['data']['run_id']);
        $this->assertSame($this->latest['file_size'], $res['data']['expected_size']);
    }

    public function test_版本服务器不可达但本地有二进制时降级直接生成(): void
    {
        $this->fakeVersionServer(null, 500);
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), 'OLD');
        $manager->fakeLocalVersion = '1.0.0';

        $res = $manager->installScriptStart();

        $this->assertEquals(0, $res['code'], $res['message'] ?? '');
        $this->assertSame('finished', $res['data']['step']);
        $this->assertStringContainsString('本地已有二进制', $res['data']['message']);
        $this->assertNotEmpty($res['data']['result']['script_path']);
    }

    public function test_版本服务器不可达且无本地二进制时返回失败(): void
    {
        $this->fakeVersionServer(null, 500);
        $manager = $this->newManager();

        $res = $manager->installScriptStart();

        $this->assertNotEquals(0, $res['code']);
        $this->assertStringContainsString('版本服务器', $res['message']);
    }

    public function test_下载完成后校验落盘并转入生成步骤直至finished(): void
    {
        $this->fakeVersionServer();
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), 'OLD');
        $manager->fakeLocalVersion = '1.0.0';

        $res = $manager->installScriptStart();
        $this->assertSame('download', $res['data']['step']);
        $runId = $res['data']['run_id'];

        // 第一步：download 分片合并、校验落盘 → generate（fake 下载完整返回，单轮完成）
        $res = $manager->installScriptStep($runId);
        $this->assertEquals(0, $res['code'], $res['message'] ?? '');
        $this->assertSame('generate', $res['data']['step']);
        // 二进制已落盘且版本标记已更新
        $this->assertFileExists($manager->currentBinaryPath());
        $this->assertSame($this->binaryContent, file_get_contents($manager->currentBinaryPath()));
        $this->assertSame($this->latest['version'], $manager->fakeLocalVersion);

        // 第二步：generate 生成脚本 → finished
        $res = $manager->installScriptStep($runId);
        $this->assertEquals(0, $res['code'], $res['message'] ?? '');
        $this->assertSame('finished', $res['data']['step']);
        $this->assertNotEmpty($res['data']['result']['script_path']);

        // 终态幂等：重复轮询不报错
        $res = $manager->installScriptStep($runId);
        $this->assertEquals(0, $res['code']);
        $this->assertSame('finished', $res['data']['step']);
    }

    public function test_下载内容与登记校验值不符时任务失败且不落盘(): void
    {
        // 版本服务器登记大小为完整内容，但下载地址返回损坏内容 → 校验拦截
        $this->fakeVersionServer(null, null, 'CORRUPTED');
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), 'OLD');
        $manager->fakeLocalVersion = '1.0.0';

        $res = $manager->installScriptStart();
        $runId = $res['data']['run_id'];

        $res = $manager->installScriptStep($runId);

        $this->assertNotEquals(0, $res['code']);
        $this->assertSame('failed', $res['data']['step']);
        $this->assertStringContainsString('校验失败', $res['data']['message']);
        // 原二进制未被破坏，版本标记未变
        $this->assertSame('OLD', file_get_contents($manager->currentBinaryPath()));
        $this->assertSame('1.0.0', $manager->fakeLocalVersion);
    }

    public function test_run_id不匹配时返回失效错误(): void
    {
        $this->fakeVersionServer();
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), 'OLD');
        $manager->fakeLocalVersion = '1.0.0';

        $manager->installScriptStart();

        $res = $manager->installScriptStep('no-such-run-id');

        $this->assertEquals(50015, $res['code']);
        $this->assertStringContainsString('不存在或已失效', $res['message']);
    }

    public function test_安装脚本对已运行服务使用restart而非start(): void
    {
        // 背景：systemd 对已运行服务执行 start 是空操作——重装/原地升级场景下
        // 运行进程仍是旧二进制（仪表盘版本不更新、重启按钮报 Go 版本过旧）。
        // 安装脚本必须用 restart 保证运行进程与落盘二进制一致
        $this->fakeVersionServer();
        $manager = $this->newManager();
        @file_put_contents($manager->currentBinaryPath(), $this->binaryContent);
        $manager->fakeLocalVersion = $this->latest['version'];

        $res = $manager->installScriptStart();

        $this->assertEquals(0, $res['code'], $res['message'] ?? '');
        $script = (string) file_get_contents($res['data']['result']['script_path']);
        $this->assertStringContainsString('systemctl restart "$SERVICE_NAME"', $script);
        $this->assertStringNotContainsString('systemctl start "$SERVICE_NAME"', $script);
    }
}
