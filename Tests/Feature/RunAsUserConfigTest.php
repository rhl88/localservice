<?php

namespace App\Apps\CmsproLocalservice\Tests\Feature;

use App\Apps\CmsproLocalservice\Services\ServiceManager;
use App\Apps\CmsproLocalservice\Tests\LocalserviceTestCase;
use App\Models\ConfigGroup;
use App\Models\ConfigItem;
use Illuminate\Support\Facades\DB;

/**
 * 任务降权用户（run_as_user）配置贯通与安装脚本存量修复测试
 *
 * 背景：Linux 下 Go 服务以 root（systemd）运行，任务命令直接以 root 执行时，
 * 产生的日志/缓存文件属主为 root，Web 进程（www）读写失败。
 * 修复链路：
 * 1. syncConfig 将 run_as_user 下发到 Go 配置文件（空 = 自动探测候选用户）
 * 2. 设置页可编辑该配置项
 * 3. Linux 安装脚本内置存量文件属主修复（storage/logs + storage/framework）
 */
class RunAsUserConfigTest extends LocalserviceTestCase
{
    /** 生成测试用管理员（复用基类），返回后自动登录 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAdmin();
        $this->seedManifestConfigGroups();
    }

    /**
     * 模拟应用安装/升级时按 manifest 注册配置组与配置项。
     * 真实环境由框架 AppManagerService::registerConfigGroups 完成；
     * 此处刻意跳过 run_as_user（模拟旧版本存量数据库未播种新配置项的场景），
     * 用于验证设置接口 upsert 补建逻辑。
     */
    protected function seedManifestConfigGroups(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(app_path('Apps/CmsproLocalservice/manifest.json')),
            true
        );

        foreach ($manifest['config_groups'] ?? [] as $groupData) {
            $group = ConfigGroup::updateOrCreate(
                ['code' => 'app_cmspro_localservice_' . $groupData['name']],
                [
                    'name' => $groupData['title'],
                    'app_id' => 'cmspro.localservice',
                    'sort' => 0,
                    'status' => 1,
                ]
            );

            foreach ($groupData['items'] ?? [] as $index => $itemData) {
                if ($itemData['name'] === 'run_as_user') {
                    continue;
                }
                ConfigItem::updateOrCreate(
                    ['code' => 'app_cmspro_localservice_' . $itemData['name']],
                    [
                        'group_id' => $group->id,
                        'name' => $itemData['title'],
                        'value' => $itemData['value'] ?? '',
                        'type' => $itemData['type'] ?? 'text',
                        'sort' => $index,
                        'status' => 1,
                    ]
                );
            }
        }
    }

    public function test_sync_config_writes_run_as_user_field(): void
    {
        $path = app(ServiceManager::class)->syncConfig();

        $this->assertFileExists($path);
        $config = json_decode(file_get_contents($path), true);
        $this->assertArrayHasKey('run_as_user', $config);
        // 未配置时为空串（Go 端自动探测 www/www-data/nginx/apache）
        $this->assertSame('', $config['run_as_user']);
    }

    public function test_settings_api_roundtrip_run_as_user(): void
    {
        $this->postJson('/api/admin/cmspro/localservice/settings', [
            'port' => 9501,
            'log_level' => 'info',
            'log_retention_days' => 30,
            'run_as_user' => 'www',
        ])->assertStatus(200)->assertJson(['code' => 0]);

        // 配置项已持久化
        $value = DB::table('config_items')
            ->where('code', 'like', '%localservice_run_as_user')
            ->value('value');
        $this->assertSame('www', $value);

        // 配置文件同步下发
        $config = json_decode(file_get_contents(storage_path('local_service_config.json')), true);
        $this->assertSame('www', $config['run_as_user']);

        // 读取接口返回
        $this->getJson('/api/admin/cmspro/localservice/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.run_as_user', 'www');

        // 清空 = 恢复自动探测
        $this->postJson('/api/admin/cmspro/localservice/settings', [
            'port' => 9501,
            'log_level' => 'info',
            'log_retention_days' => 30,
            'run_as_user' => '',
        ])->assertStatus(200);

        $config = json_decode(file_get_contents(storage_path('local_service_config.json')), true);
        $this->assertSame('', $config['run_as_user']);
    }

    public function test_settings_api_rejects_invalid_run_as_user(): void
    {
        // 允许字符：字母数字下划线连字符；其余（如空格、特殊字符）应被拒绝
        $this->postJson('/api/admin/cmspro/localservice/settings', [
            'port' => 9501,
            'log_level' => 'info',
            'log_retention_days' => 30,
            'run_as_user' => 'www; rm -rf /',
        ])->assertStatus(422);
    }

    public function test_web_user_repair_snippet_contains_chown(): void
    {
        $manager = app(ServiceManager::class);
        $method = new \ReflectionMethod(ServiceManager::class, 'webUserRepairSnippet');
        $method->setAccessible(true);
        $snippet = $method->invoke($manager);

        // 探测候选用户顺序
        $this->assertStringContainsString('for u in www www-data nginx apache; do', $snippet);
        // 递归修复范围仅限日志与框架缓存目录
        $this->assertStringContainsString('chown -R "$WEB_USER:$WEB_USER"', $snippet);
        $this->assertStringContainsString('/storage/logs', $snippet);
        $this->assertStringContainsString('/storage/framework', $snippet);
        // 检测不到 Web 用户时跳过而非中断（不使用 set -e 中断语义）
        $this->assertStringContainsString('跳过文件属主修复', $snippet);
        // 防御性：chown 失败不影响安装（|| true）
        $this->assertStringContainsString('|| true', $snippet);
    }

    public function test_go_config_schema_has_run_as_user(): void
    {
        // Go 端 config.go 的 RunAsUser 字段与 syncConfig 键名约定一致（防回归契约）
        $goSource = file_get_contents(
            app_path('Apps/CmsproLocalservice/go-src/internal/config/config.go')
        );
        $this->assertNotFalse($goSource, 'Go 源码应存在');
        $this->assertStringContainsString('json:"run_as_user"', $goSource);
    }

    public function test_privileged_commands_use_exec_root_channel(): void
    {
        // 特权命令（systemd-run 延迟启动 / systemctl stop / systemctl restart）
        // 必须走 system.exec_root：system.exec 自 v1.3.0 起 Linux root 下降权，
        // systemd 拒绝非特权用户管理服务（Access denied），会弄挂更新/重启流程
        $managerSource = file_get_contents(app_path('Apps/CmsproLocalservice/Services/ServiceManager.php'));
        $this->assertNotFalse($managerSource, 'ServiceManager.php 应存在');
        // 白名单限定：Go 端仅放行服务管理类命令前缀，不开放任意 root 命令
        $this->assertStringContainsString('systemctl', $this->goSystemSource());
        $this->assertStringContainsString('systemd-run', $this->goSystemSource());
        // PHP 调用点断言：以任务参数行为锚点，其附近必须出现 system.exec_root
        // （不能全文搜索 systemctl restart——安装脚本内容里也有该 shell 文本，与任务通道无关）
        foreach ([
            "'command' => 'systemctl restart ' . escapeshellarg(\$this->serviceName()),",
            "'command' => 'systemctl stop ' . escapeshellarg(\$this->serviceName()),",
            "'systemd-run --on-active=10 --timer-property=AccuracySec=1s --collect systemctl start '",
        ] as $needle) {
            $offset = strpos($managerSource, $needle);
            $this->assertNotFalse($offset, "ServiceManager 应包含 {$needle}");
            $nearby = substr($managerSource, max(0, $offset - 300), 600);
            $this->assertStringContainsString(
                'system.exec_root',
                $nearby,
                "{$needle} 所在调用必须使用 system.exec_root"
            );
        }
    }

    private function goSystemSource(): string
    {
        static $source = null;
        if ($source === null) {
            $source = file_get_contents(app_path('Apps/CmsproLocalservice/go-src/internal/task/system.go'));
            $this->assertNotFalse($source, 'Go system.go 应存在');
        }
        return $source;
    }
}
