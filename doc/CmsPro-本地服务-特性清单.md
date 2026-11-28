# CmsPro-本地服务-特性清单

> 版本：1.4.3 | 更新日期：2026-11-25
> 应用版本：1.4.3 | 应用 ID：cmspro.localservice

---

## 一、应用体系架构

| 特性 | 说明 | 实现位置 |
|------|------|----------|
| 目录隔离 | 应用文件全部位于 `app/Apps/CmsproLocalservice/` | `app/Apps/CmsproLocalservice/` |
| 命名空间隔离 | 使用 `App\Apps\CmsproLocalservice\` 命名空间 | 各 PHP 文件顶部 |
| 数据库隔离 | 应用表使用 `app_cmspro_localservice_` 前缀 | `Migrations/` |
| 配置隔离 | 配置键 `apps.cmspro.localservice`，数据库 code 前缀 `app_cmspro_localservice_` | `Config/localservice.php`、`manifest.json` |
| 视图隔离 | 视图命名空间 `cmspro.localservice` | `ServiceProvider::loadViews()` |
| 服务单例 | `LocalServiceClient`、`ServiceManager`、`ScriptService` 注册为单例 | `ServiceProvider::register()` |
| 安装卸载 | `Install.php` 处理安装/卸载/升级 | `Install.php` |
| 三终端 | 后台（admin） | `ServiceProvider::registerRoutes()` |
| Go 服务 | 独立常驻 Go 服务（Windows 服务/Linux daemon）承担实际执行 | `Bin/`、`go-src/` |
| AI 透传扩展 | 通用 LLM 流式透传处理器：Go 承接 SSE 双向转发（goroutine 不占 php-cgi worker），PHP 保留决策/日志/账号维护；通用路由 `/open/llm/{app}/{prefix}/*path`，任意应用按契约接入；决策契约支持 `local_response` 本地短路、`body_override` 请求体改写（决策请求随 `body` 上送原始请求体，改写权在应用侧）；连接层失败（连接失败/超时/流中断）在未输出实质数据前自动换号重试，换号前逐次同步回调即时归因（429 冷却/401 禁用/出口计数），429 重试前喘息 1s、错误消息语义化注解，心跳不掩蔽空闲超时 | `go-src/internal/llmrelay/`、`doc/CmsPro-本地服务-AI透传扩展指南.md` |
| MCP 服务 | 把本机能力（系统/文件/进程/服务/浏览器共 32 个工具）通过 MCP 协议（2025-03-26，Streamable HTTP）开放给外部 AI 工具：工具按低/中/高三级风险分级（12/11/9），低风险默认授权、中高风险 opt-in；「凭据 × 工具」权限矩阵，每凭据独立授权且互不影响；IP 白名单（`*`/单IP/CIDR/区间）+ 滑动窗口限流（默认 300次/60秒）+ 随机路由前缀（`/mcp-{12位}`）+ 调用审计；高风险工具调用需二次确认（确认键含凭据+工具+完整参数哈希，TTL 600s，一次性消费防重放/双执行）。Go 侧同进程实现并复用既有任务处理器（与 `/api/task` 同链路） | `go-src/internal/mcp/`、`Services/McpService.php`、`Models/McpKey.php`、`Views/Admin/mcp/`、`doc/CmsPro-本地服务-MCP服务指南.md` |
| 桌面小工具 | 向 WebOS 桌面提供「本地服务状态」小工具（1x1）：`manifest.json` 声明 `widgets`（`id=service-status`、`refresh=60` 秒），只读数据接口 `GET /api/admin/cmspro/localservice/widget/status` 返回 `{title,status,value,unit,items,updated_at}`——在线 `running`、离线但二进制存在 `stopped`、二进制缺失 `warning`；`items` 为端口/累计任务/成功率（无任务时成功率 `—`）；`updated_at` 为 `Y-m-d H:i:s` | `manifest.json`、`Routes/admin_api.php`、`Controllers/Admin/Api/ServiceApiController.php` |

---

## 二、三终端全覆盖

| 终端 | 路由前缀 | 中间件 | 说明 |
|------|----------|--------|------|
| 后台管理 | `/admin/cmspro/localservice` | `web`, `auth:admin` | 仪表盘、命令终端、任务、日志、拓展、指令、配置、MCP 服务 |
| 后台 API | `/api/admin/cmspro/localservice` | `web`, `auth:admin` | 后台管理接口（含 `/mcp/*` MCP 管理端点） |

**实现位置**：`ServiceProvider::registerRoutes()`

> 本应用无用户端（`/user/`）与前台（`/`）页面，但 `LocalServiceClient` 注册为全局单例，可被其他应用通过依赖注入引用。

---

## 三、路由系统

| 路由文件 | 说明 |
|----------|------|
| `Routes/admin.php` | 后台页面路由 |
| `Routes/admin_api.php` | 后台 API 路由 |

**实现位置**：`Routes/` 目录

---

## 四、数据层

| 表名 | 说明 |
|------|------|
| `app_cmspro_localservice_custom_scripts` | 指令库表（CustomScript） |
| `app_cmspro_localservice_mcp_keys` | MCP 访问凭据表（McpKey，含授权集 tool_ids 与禁用集 disabled） |

**模型**：`Models/CustomScript.php`、`Models/McpKey.php`

**实现位置**：`Migrations/`、`Models/`

> Go 端使用 SQLite（`storage/local_service.db`）存储任务、日志、拓展数据，由 Go 服务自动创建与初始化。
> MCP 凭据与访问控制配置真源在 PHP（数据库），经 `local_service_config.json` 的 `mcp` 段下发给 Go 服务；Go 侧只读使用，不本地持久化。
> 配置下发后自动触发热重载（Go 1.2.0 `/api/mcp/reload`）：凭据与配置变更免重启即时生效；热重载失败（旧版 Go 服务）静默降级为重启生效。

---

## 五、钩子系统

本应用未注册钩子（manifest.json 未声明 `hooks` 字段，无 `Hooks.php`）。

---

## 六、配置系统

配置组 `service_settings`（manifest.json `config_groups`），数据库 code 前缀 `app_cmspro_localservice_`：

| 配置项 | 类型 | 默认值 | 说明 |
|--------|------|--------|------|
| `port` | number | 9501 | 本地服务监听端口 |
| `auth_token` | password | 自动生成 | 认证 Token（内部 API 使用） |
| `log_level` | select | info | 日志级别（debug/info/warn/error） |
| `log_retention_days` | number | 30 | 日志保留天数 |
| `mcp_enabled` | switch | 0 | MCP 服务开关（1=启用） |
| `mcp_path_prefix` | text | 首次读取自动生成 | MCP 随机路由前缀（`/mcp-{12位}`） |
| `mcp_ip_allowlist` | text | * | MCP IP 白名单（逗号分隔，支持 `*`/IP/CIDR/区间） |
| `mcp_rate_limit_max` | number | 300 | MCP 限流上限（每窗口请求数） |
| `mcp_rate_limit_window` | number | 60 | MCP 限流窗口（秒） |

**实现位置**：`manifest.json`、`Config/localservice.php`、`Controllers/Admin/SettingController.php`、`Services/McpService.php`（MCP 配置项）

---

## 七、权限系统

| 权限码 | 名称 |
|--------|------|
| `cmspro.localservice.manage` | 本地服务管理 |

**实现位置**：`manifest.json` `permissions`

---

## 八、安装卸载升级

| 操作 | 行为 |
|------|------|
| 安装 | 执行迁移（创建 custom_scripts 表）、自动生成 32 位随机 Token、注册菜单/配置/权限 |
| 卸载 | 回滚迁移、清理菜单/配置/权限 |
| 升级 | 执行增量迁移 |

**实现位置**：`Install.php`

---

## 九、视图规范

| 视图 | 路径 | 说明 |
|------|------|------|
| 仪表盘 | `Views/Admin/dashboard/index.blade.php` | 独立完整 HTML 页面 |
| 任务记录 | `Views/Admin/tasks/index.blade.php` | 独立完整 HTML 页面 |
| 日志查看 | `Views/Admin/logs/index.blade.php` | 独立完整 HTML 页面 |
| 拓展管理 | `Views/Admin/extensions/index.blade.php` | 独立完整 HTML 页面 |
| 指令管理 | `Views/Admin/scripts/index.blade.php` | 独立完整 HTML 页面 |
| 基本配置 | `Views/Admin/settings/index.blade.php` | 独立完整 HTML 页面 |
| 命令终端 | `Views/Admin/terminal/index.blade.php` | 独立完整 HTML 页面（终端风格 UI） |

**实现位置**：`Views/` 目录

---

## 十、菜单系统

| 终端 | 菜单 | 路径 |
|------|------|------|
| 后台 | 本地服务（父） | - |
| 后台 | ├ 仪表盘 | `/admin/cmspro/localservice/dashboard` |
| 后台 | ├ 命令终端 | `/admin/cmspro/localservice/terminal` |
| 后台 | ├ 任务记录 | `/admin/cmspro/localservice/tasks` |
| 后台 | ├ 日志查看 | `/admin/cmspro/localservice/logs` |
| 后台 | ├ 拓展管理 | `/admin/cmspro/localservice/extensions` |
| 后台 | ├ 指令管理 | `/admin/cmspro/localservice/scripts` |
| 后台 | ├ 基本配置 | `/admin/cmspro/localservice/settings` |
| 后台 | └ MCP 服务 | `/admin/cmspro/localservice/mcp` |

**实现位置**：`manifest.json` `menus`

---

## 十一、版本历史

| 版本 | 日期 | 说明 |
|------|------|------|
| 1.0.0 | 2026-08-13 | 初始版本，基于应用 v1.0.1 编写 |
| 1.1.0 | 2026-09-18 | 新增 AI 透传扩展（llmrelay）：通用 LLM SSE 透传端点 `/open/llm/*`、决策/日志回调契约、`cmspro_base_url` 配置项；基于应用 v1.1.0 |
| 1.1.1 | 2026-09-18 | 透传契约新增 `body_override` 请求体改写与 `local_response` 本地短路能力 |
| 1.1.2 | 2026-09-18 | Go 故障无感切换增强：连接层失败与心跳后失败可换号重试；心跳不掩蔽空闲超时（修复半开连接永不判定）；基于应用 v1.1.2 |
| 1.1.3 | 2026-09-18 | PHP 侧 disable_functions 兼容修复：架构检测改用 php_uname()、shell 调用统一安全封装（ServiceManager::safeShellExec）；基于应用 v1.1.3 |
| 1.1.4 | 2026-09-18 | Linux 安装/卸载脚本兼容 systemd 目录 immutable 加固（宝塔系统加固场景）：自动检测并临时解除 `/etc/systemd/system` 及既有 unit 文件的 `chattr +i`，操作完成后恢复；基于应用 v1.1.4 |
| 1.1.6 | 2026-09-20 | 透传超时语义修正：retry_policy 契约新增 `header_timeout_ms`（等响应头预算，0=回退 first_byte_timeout_ms 兜底）；`first_byte_timeout_ms` 回归真实语义（响应头后首数据空读上限，与 read_timeout_ms 取较小值），修复大上下文 prefill 期间「http2: timeout awaiting response headers」误判；基于应用 v1.1.6 |
| 1.1.7 | 2026-09-20 | 透传兼容性补齐：① 零输出判定——上游 200 后未产出实质内容 chunk（content/reasoning/tool_calls/finish_reason 均无）即关闭判 `failed` 可换号重试，首个实质 chunk 前数据行仅缓冲不输出；② SSE 非标准字段过滤——剔除顶层 `provider`/`native_finish_reason`/`service_tier` 与 choices 内 `native_finish_reason`（对齐 PHP 通道 sanitizeChunk），干净行原始字节透传；③ 错误 chunk 兼容格式——错误 data 行同时携带 `choices`（空 delta + finish_reason stop，对齐 PHP formatSseError）；④ 决策请求 `body` 以原始字节上送、应用侧对象模式解码保真嵌套空对象（契约说明补充）；基于应用 v1.1.7 |
| 1.1.8 | 2026-09-20 | 429 无感切换对齐 PHP 通道：① 换号重试前每次失败尝试同步回调 `log-callback`，应用侧即时归因（429 冷却/401 禁用/402 池级冷却/出口失败计数），后续请求不再撞刚失败的账号/出口；② 429 重试前固定喘息 1s（分钟级限流窗口内立即重试必然再撞）；③ 429 错误消息语义化注解（TPM/RPM 归类 + Key 冷却恢复预期 + 扩充 Key 池/分流建议，对齐 PHP annotateRateLimitMessage）；基于应用 v1.1.8 |
| 1.4.0 | 2026-10-29 | 桌面小工具接入（配合 WebOS 2.1.106 一期）：① `manifest.json` 新增 `widgets` 声明「本地服务状态」小工具（`id=service-status`、`icon=fa fa-server`、`entry=/api/admin/cmspro/localservice/widget/status`、`refresh=60` 秒）；② `Routes/admin_api.php` 新增只读路由 `GET /widget/status`（紧随 `/service/restart` 之后，沿用后台 API 认证组）；③ `ServiceApiController::widgetStatus()` 输出小工具数据契约——`status` 按在线/离线但二进制存在/二进制缺失映射 `running/stopped/warning`，`value` 为服务版本，`items` 为端口、累计任务、成功率（成功率无任务时为 `—`），`updated_at` 固定 `Y-m-d H:i:s`；④ 新增 `Tests/Feature/WidgetStatusTest` 3 用例 14 断言（三态映射、指标与时间格式、鉴权） |
| 1.4.1 | 2026-11-25 | 新增「命令终端」：① `manifest.json` 菜单组新增「命令终端」子菜单（`/admin/cmspro/localservice/terminal`，紧跟仪表盘）；② 新增 `TerminalService`——Windows 命令整段写入临时 bat 经 Go 服务 `system.script` 执行（规避 `cmd /C` 参数引号转义导致的「文件名、目录名或卷标语法不正确」），Linux 经 `system.exec`（`sh -c`），均不受 PHP disable_functions 限制，Go 离线自动降级 PHP `exec/shell_exec`（均被禁用时返回明确提示）；Windows 输出编码两级修复——GBK 常规转码 + Go `utf8.Valid` 门控直通（GBK 中文字节恰为合法 UTF-8）的启发式补偿还原；`cd` 为内置命令（子 shell 内 cd 无法持久），直接解析目录并回传会话 cwd，其余命令自动进入会话目录执行；每次执行写入 Laravel 审计日志（命令/目录/退出码/执行通道/管理员）；③ 新增接口 `GET /terminal/info`（平台、shell、主机名、初始目录、服务在线状态、超时上限）与 `POST /terminal/exec`（超时 1-300 秒可调，接口层拒绝越界）；④ 新增终端视图（黑底等宽终端 UI：命令回显、输出与退出码、↑/↓ 历史命令、Ctrl+L 清屏、Ctrl+C 放弃输入、clear/cls/help 内置命令、超时切换、服务离线提示、高危操作警示）；⑤ 新增 `Tests/Feature/TerminalApiTest` 13 用例 55 断言（鉴权、info 契约、bat/system.exec 投递、Go 执行与错误透传、cwd 处理、PHP 降级、内置 cd、参数校验、GBK 输出修复） |
| 1.4.2 | 2026-11-25 | 命令终端实时流式输出（SSE）与目录导航修复：① Go 服务新增 `POST /api/exec/stream` 流式执行端点（版本 1.2.1）——Windows 写临时 bat 经 cmd 执行、Linux `sh -c`，stdout/stderr 合并逐行 GBK→UTF-8 后以 SSE 事件推送（`line`/`done`/`error`），客户端断开或超时自动终止进程，三平台二进制重新编译；② PHP 新增 `POST /terminal/stream` SSE 代理——Go 在线时 curl 流式转发（`connection_aborted` 中止联动 Go 终止进程），离线降级 PHP `proc_open` 流式执行（stream_select 轮询 + 超时/中断终止），`proc_open` 被禁返回 JSON 503；③ 前端改造——fetch ReadableStream 逐行实时渲染，Ctrl+C 实时中断执行中的命令（AbortController 前后端联动），流式通道不可用自动降级同步接口；④ 修复 `cd ..` 解析回原目录（相对路径剥前缀误用 ltrim 字符集把 `..` 的点剥光）；修复 Windows 裸盘符切换（`D:` / `D:/dir` / `cd /d`）被当普通命令丢弃的问题，现并入内置 cd 直接更新会话目录；⑤ `TerminalApiTest` 增至 19 用例 88 断言；端到端实测 ping 逐行实时返回（1 秒间隔实时到达） |
| 1.4.3 | 2026-11-25 | 任务命令降权执行（修复 root 属主文件）：① Go 服务任务降权（版本 1.3.0）——新增 `internal/task/runas.go`，Linux 且 Go 以 root（euid=0）运行时，`system.exec` / `system.script` / 流式终端命令自动降权到 Web 用户执行：优先 `runuser -u <user> --`（argv 直接传递无 shell 二次解析），兜底 `su -s /bin/sh <user> -c`（参数单引号转义），目标用户经 `os/user.Lookup` 探测存在才启用；新增 `run_as_user` 配置（空 = 按序探测 www/www-data/nginx/apache，`root`/`-` 关闭降权），`config.go` 对应新增字段；② PHP 配置贯通——`syncConfig()` 下发 `run_as_user`（未配置时空串下发，由 Go 端探测），`Config/localservice.php` 新增默认值，`manifest.json` config_groups 新增「任务执行用户」配置项，设置页新增输入框（JS 读写联动），`SettingApiController` 白名单/校验（字母数字下划线连字符）扩展，配置写入改 upsert（行不存在时按框架 registerConfigGroups 同款规则补建），并新增 `ServiceManager::forgetConfigCache()` 修复写库后单例缓存不刷新导致同请求内 syncConfig 读旧值的问题；③ Linux 安装脚本存量修复——`ServiceManager::webUserRepairSnippet()` 生成 WEB_USER 探测（www/www-data/nginx/apache）+ `chown -R` 修复 `storage/logs` 与 `storage/framework` 片段，检测不到用户或 chown 失败时跳过不阻断安装；④ 测试——新增 `Tests/Feature/RunAsUserConfigTest` 5 用例 20 断言（syncConfig 下发、设置读写回路含旧库补建、非法输入 422、安装脚本修复片段、Go 契约防回归）与 Go `runas_test.go` 7 用例（平台/关闭开关/用户缺失/候选探测/runuser·su 包装/单引号转义）；三平台二进制重新编译（v1.3.0） |
| 1.4.4 | 2026-11-28 | 降权覆盖范围补齐与临时脚本属主修复（Go 服务版本 1.3.1）：① `runas.go` 扩展——`runAsDecision` 新增 `uid`/`gid`（解析自目标用户，失败为 -1），新增 `ChownToWebUser()`（root 创建的路径属主修复为 Web 用户，best-effort，未启用降权或 uid/gid 无效时静默跳过）与 `BuildDetachedUserCmd()`（脱离任务 context 的降权包装——任务 ctx 在任务返回时即取消，绑定会终止刚启动的常驻进程）；② `process.start` 改经 `BuildDetachedUserCmd` 降权执行（runuser/su 包装，argv 直传）；③ `file.write` / `file.copy` 写入后、`file.mkdir` 对新建目录链（预记录缺失祖先、创建后仅修新建路径，不改动既有目录属主）调用 `ChownToWebUser`；④ 修复 1.3.0 `system.script` 隐患——临时脚本以 root 属主 0700 写入 /tmp，降权后 Web 用户解释器无权读取，现写入后立即修复属主；⑤ Go `runas_test.go` 增至 12 用例（uid/gid 解析、ChownToWebUser 触发与跳过、脱离 ctx 包装、file 三任务属主修复含既有父目录保护）；三平台二进制重新编译（v1.3.1），升级后重启服务生效 |
| 1.4.5 | 2026-11-28 | 修复降权弄挂服务更新/重启流程（Go 服务版本 1.3.2）：根因——更新流程经 Go 执行的 `systemd-run`（延迟启动）与 `systemctl stop/restart` 属 root 特权命令，`system.exec` 自 1.3.0 起在 Linux root 下降权到 Web 用户执行，systemd 报 `Access denied`（transient timer 创建被拒），更新中止且旧版流程无法自愈；① Go 端 `system.go` 新增 `system.exec_root` 特权任务——`buildRootShellCmd()` 保持服务身份不降权，`isRootAllowedCommand()` 以命令首词校验白名单（systemctl/systemd-run/sc/net，大小写不敏感），非白名单拒绝并说明约束；提取 `runShellCmd()` 共享执行尾段（GBK 转码 + 退出码），`system.exec` 同步复用；② PHP 端 `ServiceManager` 三处特权命令改走 `system.exec_root`——`stopViaGo()` 延迟启动布置与停止命令、`restartViaGo()` 重启降级（仪表盘「重启」按钮降级路径同步修复）；③ 测试——Go 新增 `system_test.go` 3 用例（白名单校验含 sudo 绕过拒绝、非白名单拒绝、特权命令不包装 runuser/su），PHP `ServiceManagerStopViaGoTest` fakeGoService 捕获任务类型并断言两次 task 均为 `system.exec_root`，`RunAsUserConfigTest` 新增特权命令通道契约测试（ServiceManager 三处调用必须使用 exec_root + Go 白名单防回归），应用级 86 用例 370 断言全绿；三平台二进制重编译（v1.3.2） |
| 1.4.6 | 2026-11-28 | 设置页「生成安装脚本」分段状态机改造（进度可视化对齐仪表盘更新）：① `ServiceManager` 新增安装脚本分段状态机——`installScriptStart()`（幂等恢复进行中任务：60 秒心跳内重复点击返回现有 run_id；判定与 `ensureBinaryUpToDate` 一致——本地二进制已最新或版本服务器不可达但有本地文件时本次调用内直接生成并 finished，本地落后时创建下载任务）、`installScriptStep()`（download 单步：15 秒时间片 + Range 断点续传 + 错误响应头识别 / 大小 / SHA256 校验，落盘 rename + chmod 0755 + `writeBinaryVersion` 版本标记 → generate；generate 单步：调既有 `installScript()` 秒级生成 → finished 携带脚本结果；终态幂等返回）、状态文件 `storage/app/localservice/install_state.json`；新增接口 `POST /service/install-script/start`、`GET /service/install-script/step`（原同步 `/service/install-script` 保留兼容）；下载保存路径判定抽取为 `binarySavePath()` 供原 `downloadBinary()` 复用；② 设置页前端改造——进度弹窗（步骤条「下载 → 生成脚本 → 完成」+ 渐变进度条 + 已下载字节/总量 + 流式动画 + 失败错误框），轮询 600ms 推进，无需下载时直接展示脚本路径提示；③ 新增 `ServiceManagerInstallScriptTest` 7 用例 33 断言（临时目录替身隔离真实 Bin/版本标记/配置），应用级 93 用例 403 断言全绿；纯 PHP/前端改动，Go 二进制无需重编译 |
| 1.4.7 | 2026-11-28 | 更新失败「安装脚本兜底升级」引导（修复 PHP 先于 Go 升级的版本错位死局）：① `ServiceManager` 新增 `isExecRootUnsupported()`（检测 Go 响应含「不支持的任务类型」）与 `execRootUnsupportedResponse()`（统一 50020 错误响应，消息含设置页链接与「生成安装脚本 → root 执行 → 重试」兜底指引），`runServiceCommandViaGo()` 延迟启动布置与停止命令两阶段、`restartViaGo()` 重启降级共三处接入（停止阶段检测置于 `waitServiceOffline()` 之前——服务未被停止时不再空等下线）；② 仪表盘更新弹窗 `renderUpdateUI()` failed 分支按 `error_code === 50020` 渲染兜底引导块（「前往设置页生成安装脚本」按钮 + root 执行脚本升级后重试的说明），其余失败保持原提示；③ 新增 `ServiceManagerStopViaGoTest` 2 用例（布置阶段、停止阶段分别断言 50020 与指引内容），应用级 95 用例 409 断言全绿；纯 PHP/前端改动，Go 二进制无需重编译 |
| 1.4.8 | 2026-11-28 | 修复重装/原地升级后运行进程仍为旧版本：安装脚本此前对已运行服务执行 `systemctl start`（systemd 对已运行服务 start 为空操作）——磁盘二进制已替换为最新版但运行进程仍为旧版本，仪表盘版本不更新、重启按钮报 Go 版本过旧（`system.exec_root` 死循环）；① Linux 安装脚本 `systemctl start "$SERVICE_NAME"` 改为 `systemctl restart "$SERVICE_NAME"`；② Windows 安装脚本 `sc start` 前增加 `sc stop >nul 2>&1` + `timeout /t 3 /nobreak`；③ 测试——`ServiceManagerInstallScriptTest` 新增 restart 断言用例（`TempDirInstallManager` 强制 Linux 分支使脚本内容跨平台一致），`RunAsUserConfigTest` 特权命令契约测试收紧为以任务参数行为锚点断言附近出现 `system.exec_root`（排除安装脚本 shell 文本中 systemctl restart 的误伤），应用级 96 用例 412 断言全绿；纯 PHP/前端改动，Go 二进制无需重编译 |
