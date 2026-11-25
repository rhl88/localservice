<?php

namespace App\Apps\CmsproLocalservice\Controllers\Admin\Api;

use App\Apps\CmsproLocalservice\Services\ServiceManager;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SettingApiController
{
    /** 可编辑的配置项白名单 */
    private const ITEMS = ['port', 'auth_token', 'log_level', 'log_retention_days', 'open_api_enabled', 'open_api_key', 'timezone', 'run_as_user'];

    /**
     * 读取当前设置。
     */
    public function index()
    {
        $data = [];
        foreach (self::ITEMS as $name) {
            $data[$name] = $this->read($name);
        }
        return ApiResponse::success($data);
    }

    /**
     * 保存设置。auth_token 不可通过 save 修改（请用 regenerateToken）。
     */
    public function save(Request $request)
    {
        $payload = $request->validate([
            'port' => 'required|integer|min:1|max:65535',
            'log_level' => 'required|in:debug,info,warn,error',
            'log_retention_days' => 'required|integer|min:1|max:3650',
            'open_api_enabled' => 'sometimes|integer|in:0,1',
            'open_api_key' => 'sometimes|nullable|string|max:64',
            'timezone' => 'sometimes|string|max:64',
            // Linux 任务降权用户：空 = 自动探测，"root"/"-" 关闭降权
            'run_as_user' => 'sometimes|nullable|string|max:64|regex:/^[a-zA-Z0-9_\\-]*$/',
        ]);

        foreach ($payload as $name => $value) {
            $this->write($name, (string) $value);
        }

        // 写库后重置 ServiceManager 配置缓存，确保本次 syncConfig 读到最新值
        $manager = app(ServiceManager::class);
        $manager->forgetConfigCache();

        // 同步写入 Go 服务配置文件，重启 Go 服务后生效
        $manager->syncConfig();

        return ApiResponse::success(['saved' => true]);
    }

    /**
     * 重新生成认证 Token。
     */
    public function regenerateToken()
    {
        $token = Str::random(32);
        $this->write('auth_token', $token);
        // Token 变更后同步配置文件，否则运行中的 Go 服务仍持旧 Token 导致认证失败（服务显示离线）
        app(ServiceManager::class)->syncConfig();
        return ApiResponse::success(['auth_token' => $token]);
    }

    /**
     * 重新生成开放 API 密钥。
     */
    public function regenerateOpenApiKey()
    {
        $key = Str::random(32);
        $this->write('open_api_key', $key);
        app(ServiceManager::class)->syncConfig();
        return ApiResponse::success(['open_api_key' => $key]);
    }

    /**
     * 读取配置项（后缀 LIKE 匹配 code：app_cmspro_localservice_{name}）。
     */
    private function read(string $name): ?string
    {
        return DB::table('config_items')
            ->where('code', 'like', '%localservice_' . $name)
            ->value('value');
    }

    /**
     * 写入配置项（upsert：新配置项行不存在时自动创建，
     * 兼容旧版本安装未播种 run_as_user 等新增项的场景；
     * group 关联与 code 拼接规则与框架 registerConfigGroups 保持一致）。
     */
    private function write(string $name, string $value): void
    {
        $query = DB::table('config_items')
            ->where('code', 'like', '%localservice_' . $name);
        if ($query->exists()) {
            $query->update(['value' => $value, 'update_time' => now()]);
            return;
        }

        // 行不存在：挂到本应用服务设置组下创建（组缺失则放弃，由应用升级流程播种）
        $group = DB::table('config_groups')
            ->where('code', 'app_cmspro_localservice_service_settings')
            ->first();
        if (!$group) {
            return;
        }
        DB::table('config_items')->insert([
            'group_id' => $group->id,
            'name' => $name,
            'code' => 'app_cmspro_localservice_' . $name,
            'value' => $value,
            'type' => 'text',
            'sort' => 0,
            'status' => 1,
            'create_time' => now(),
            'update_time' => now(),
        ]);
    }
}
