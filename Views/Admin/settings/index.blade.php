<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>设置 - 本地服务</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        .settings-section { margin-bottom: 20px; }
        .settings-section .section-title { font-size: 16px; font-weight: 600; padding: 10px 0; border-bottom: 2px solid #1e9fff; margin-bottom: 15px; }
        .settings-item { margin-bottom: 15px; }
        .settings-item .item-label { display: inline-block; width: 140px; text-align: right; padding-right: 10px; color: #333; font-weight: 500; }
        .settings-item .item-tips { color: #999; font-size: 12px; margin-top: 4px; padding-left: 150px; }
        .settings-item .layui-input { width: 200px; }
        .settings-item .token-input { width: 400px; }
        .btn-area { padding: 20px 0 20px 150px; }
        .restart-tip { margin-top: 15px; padding: 10px 15px; background: #fff7e6; border: 1px solid #ffd591; border-radius: 4px; color: #d46b08; font-size: 13px; }
        .restart-tip i { margin-right: 6px; }
        .path-tip { margin-top: 10px; padding: 8px 12px; background: #fff7e6; border: 1px solid #ffd591; border-radius: 4px; font-size: 12px; color: #d46b08; line-height: 1.6; display: none; }
        /* 服务命令 Tab */
        .env-card { padding: 10px 15px; background: #f8f9fb; border: 1px solid #ebeef5; border-radius: 4px; font-size: 13px; line-height: 2.1; color: #555; margin-bottom: 15px; }
        .env-tag { display: inline-block; padding: 0 8px; border-radius: 3px; font-size: 12px; }
        .env-tag.ok { background: #f0f9eb; color: #67c23a; border: 1px solid #e1f3d8; }
        .env-tag.bad { background: #fef0f0; color: #f56c6c; border: 1px solid #fde2e2; }
        .cmd-group { margin-bottom: 18px; }
        .cmd-group .cmd-group-title { font-size: 14px; font-weight: 600; color: #333; padding: 6px 0; border-bottom: 1px dashed #ebeef5; margin-bottom: 10px; }
        .cmd-item { display: flex; align-items: center; margin-bottom: 10px; }
        .cmd-item .cmd-label { flex: 0 0 130px; text-align: right; padding-right: 10px; color: #666; font-size: 13px; }
        .cmd-item .cmd-code { flex: 1; background: #f5f6f8; border: 1px solid #e8eaee; border-radius: 4px; padding: 7px 10px; font-family: Consolas, Monaco, 'Courier New', monospace; font-size: 12px; color: #333; word-break: break-all; }
        .cmd-item .layui-btn { margin: 0 0 0 8px; white-space: nowrap; }
    </style>
</head>
<body>
<div class="pear-container" style="padding:15px;">
    <div class="layui-card">
        <div class="layui-card-body" style="padding:20px;">
            <form class="layui-form" lay-filter="settingsForm">
                <div class="layui-tab layui-tab-brief" lay-filter="settingsTab" style="margin-bottom:0;">
                    <ul class="layui-tab-title">
                        <li class="layui-this">基本配置</li>
                        <li>开放 API</li>
                        <li>服务命令</li>
                    </ul>
                    <div class="layui-tab-content" style="padding:15px 0 0;">

                        {{-- Tab 1：基本配置 --}}
                        <div class="layui-tab-item layui-show">
                            <div class="settings-section">
                                <div class="section-title">基本配置</div>

                                <div class="settings-item">
                                    <label class="item-label">监听端口</label>
                                    <input type="number" name="port" class="layui-input" style="display:inline-block;" min="1" max="65535" placeholder="9501">
                                    <div class="item-tips">本地 Go 服务 HTTP 监听端口，默认 9501</div>
                                </div>

                                <div class="settings-item" style="white-space:nowrap;">
                                    <label class="item-label" style="white-space:normal;">认证 Token</label>
                                    <input type="text" name="auth_token" class="layui-input token-input" readonly placeholder="加载中..." style="background:#f5f5f5;cursor:not-allowed;width:400px;display:inline-block;vertical-align:top;">
                                    <button type="button" class="layui-btn layui-btn-sm layui-btn-warm" id="btnRegenToken" style="margin-left:8px;display:inline-block;vertical-align:top;"><i class="fa fa-refresh"></i> 重新生成</button>
                                    <div class="item-tips" style="white-space:normal;">本地服务 API 认证凭证，修改后需重启服务生效</div>
                                </div>

                                <div class="settings-item">
                                    <label class="item-label">日志级别</label>
                                    <div class="layui-input-inline" style="width:200px;">
                                        <select name="log_level">
                                            <option value="debug">DEBUG（调试）</option>
                                            <option value="info">INFO（信息）</option>
                                            <option value="warn">WARN（警告）</option>
                                            <option value="error">ERROR（错误）</option>
                                        </select>
                                    </div>
                                    <div class="item-tips">日志记录详细程度，生产环境建议 INFO</div>
                                </div>

                                <div class="settings-item">
                                    <label class="item-label">日志保留天数</label>
                                    <input type="number" name="log_retention_days" class="layui-input" style="display:inline-block;" min="1" max="3650" placeholder="30">
                                    <div class="item-tips">超过保留天数的日志将被自动清理，默认 30 天</div>
                                </div>

                                <div class="settings-item">
                                    <label class="item-label">时区</label>
                                    <div class="layui-input-inline" style="width:200px;">
                                        <select name="timezone">
                                            <option value="Asia/Shanghai">Asia/Shanghai（北京时间，UTC+8）</option>
                                            <option value="Asia/Urumqi">Asia/Urumqi（乌鲁木齐时间，UTC+6）</option>
                                            <option value="Asia/Hong_Kong">Asia/Hong_Kong（香港时间，UTC+8）</option>
                                            <option value="Asia/Taipei">Asia/Taipei（台北时间，UTC+8）</option>
                                            <option value="Asia/Tokyo">Asia/Tokyo（东京时间，UTC+9）</option>
                                            <option value="Asia/Seoul">Asia/Seoul（首尔时间，UTC+9）</option>
                                            <option value="Asia/Singapore">Asia/Singapore（新加坡时间，UTC+8）</option>
                                            <option value="America/New_York">America/New_York（纽约时间，UTC-5）</option>
                                            <option value="America/Los_Angeles">America/Los_Angeles（洛杉矶时间，UTC-8）</option>
                                            <option value="Europe/London">Europe/London（伦敦时间，UTC+0）</option>
                                            <option value="Europe/Berlin">Europe/Berlin（柏林时间，UTC+1）</option>
                                            <option value="Australia/Sydney">Australia/Sydney（悉尼时间，UTC+10）</option>
                                            <option value="UTC">UTC（协调世界时）</option>
                                        </select>
                                    </div>
                                    <div class="item-tips">本地服务使用的时区，影响任务和日志的时间显示；修改后需重启服务生效</div>
                                </div>

                                <div class="settings-item">
                                    <label class="item-label">任务执行用户</label>
                                    <input type="text" name="run_as_user" class="layui-input" style="display:inline-block;width:200px;" placeholder="留空自动探测">
                                    <div class="item-tips">仅 Linux 生效：以 root 运行的任务命令（含命令终端）将降权到该用户执行，避免产生的日志/缓存文件属主为 root 导致 Web 读写失败。留空自动探测 www/www-data/nginx/apache；填 <code>root</code> 或 <code>-</code> 关闭降权；修改后需重启服务生效</div>
                                </div>
                            </div>

                            <div class="btn-area">
                                <button class="layui-btn" lay-submit lay-filter="saveSettings"><i class="layui-icon layui-icon-ok"></i> 保存设置</button>
                                <button type="button" class="layui-btn layui-btn-normal" id="btnInstall"><i class="fa fa-download"></i> 生成安装脚本</button>
                                <button type="button" class="layui-btn layui-btn-warm" id="btnUninstall"><i class="fa fa-trash-o"></i> 生成卸载脚本</button>
                            </div>

                            <div class="path-tip" id="pathTip"></div>

                            <div class="restart-tip">
                                <i class="fa fa-info-circle"></i> 修改端口或认证 Token 后，需<strong>重启本地服务</strong>方可生效。
                            </div>
                        </div>

                        {{-- Tab 2：开放 API --}}
                        <div class="layui-tab-item">
                            <div class="settings-section">
                                <div class="section-title">开放 API</div>

                                <div class="settings-item">
                                    <label class="item-label">启用开关</label>
                                    <div class="layui-input-inline" style="width:200px;">
                                        <select name="open_api_enabled">
                                            <option value="0">关闭</option>
                                            <option value="1">开启</option>
                                        </select>
                                    </div>
                                    <div class="item-tips">开启后，第三方可通过 <code>X-API-Key</code> 请求头调用本服务的开放 API</div>
                                </div>

                                <div class="settings-item" style="white-space:nowrap;">
                                    <label class="item-label" style="white-space:normal;">API 密钥</label>
                                    <input type="text" name="open_api_key" class="layui-input token-input" readonly placeholder="请先开启开放 API" style="background:#f5f5f5;cursor:not-allowed;width:400px;display:inline-block;vertical-align:top;">
                                    <button type="button" class="layui-btn layui-btn-sm layui-btn-warm" id="btnRegenOpenApiKey" style="margin-left:8px;display:inline-block;vertical-align:top;"><i class="fa fa-refresh"></i> 重新生成</button>
                                    <div class="item-tips" style="white-space:normal;">第三方调用时将此密钥放在 <code>X-API-Key</code> 请求头中</div>
                                </div>

                                <div style="margin-top:10px;padding:10px 15px;background:#fffbe6;border:1px solid #ffe58f;border-radius:4px;font-size:13px;line-height:1.8;">
                                    <strong style="color:#d46b08;"><i class="fa fa-info-circle"></i> 开放 API 说明</strong>
                                    <br>
                                    开放 API 允许第三方跨服务器调用本服务的任务执行能力，适用于多服务器协同管理场景。
                                    <br>
                                    调用方式：
                                    <code style="background:#f5f5f5;padding:1px 6px;border-radius:3px;">curl -H "X-API-Key: your-key" http://your-server:9501/api/open/task</code>
                                    <br>
                                    可用端点：
                                    <ul style="margin:4px 0 0 20px;">
                                        <li><code>POST /api/open/task</code> — 创建并执行任务</li>
                                        <li><code>GET /api/open/tasks</code> — 任务列表</li>
                                        <li><code>GET /api/open/task/{id}</code> — 任务详情</li>
                                        <li><code>POST /api/open/task/{id}/cancel</code> — 取消任务</li>
                                        <li><code>GET /api/open/status</code> — 服务状态</li>
                                    </ul>
                                </div>
                            </div>

                            <div class="btn-area" style="padding-top:10px;">
                                <button class="layui-btn" lay-submit lay-filter="saveSettings"><i class="layui-icon layui-icon-ok"></i> 保存设置</button>
                            </div>
                        </div>

                        {{-- Tab 3：服务命令 --}}
                        <div class="layui-tab-item">
                            <div class="restart-tip" style="margin-bottom:15px;">
                                <i class="fa fa-info-circle"></i> 当 PHP 环境禁用 <code>exec/shell_exec</code>（宝塔等面板常见）或运行用户权限不足时，后台启停按钮无法直接执行，可在服务器上手动执行以下命令管理服务。
                            </div>

                            <div id="svcCmdLoading" style="color:#999;padding:20px 0;text-align:center;"><i class="fa fa-spinner fa-spin"></i> 加载中...</div>
                            <div id="svcCmdContent" style="display:none;">
                                <div class="env-card" id="svcEnvCard"></div>
                                <div id="svcCmdGroups"></div>
                            </div>
                        </div>

                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['form', 'layer', 'jquery', 'element'], function(){
    var form = layui.form, layer = layui.layer, $ = layui.jquery;
    var API = '/api/admin/cmspro/localservice';

    $.ajaxSetup({
        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        statusCode: {
            401: function() {
                layer.msg('登录已过期，请重新登录', {icon: 2, time: 1500}, function() {
                    window.location.href = '/admin/login?redirect=' + encodeURIComponent(window.location.pathname);
                });
            }
        }
    });

    // 加载当前设置
    function loadSettings() {
        $.ajax({
            url: API + '/settings',
            type: 'GET',
            dataType: 'json',
            success: function(res) {
                if (res.code !== 0) {
                    layer.msg(res.message || '加载设置失败', {icon: 2, time: 2000});
                    return;
                }
                var d = res.data;
                if (d.port) $('input[name="port"]').val(d.port);
                if (d.auth_token) $('input[name="auth_token"]').val(d.auth_token);
                if (d.log_level) $('select[name="log_level"]').val(d.log_level);
                if (d.log_retention_days) $('input[name="log_retention_days"]').val(d.log_retention_days);
                if (d.open_api_enabled !== null) $('select[name="open_api_enabled"]').val(String(d.open_api_enabled));
                if (d.open_api_key) $('input[name="open_api_key"]').val(d.open_api_key);
                if (d.timezone) $('select[name="timezone"]').val(d.timezone);
                if (d.run_as_user !== null && d.run_as_user !== undefined) $('input[name="run_as_user"]').val(d.run_as_user);
                form.render();
            },
            error: function() {
                layer.msg('请求失败', {icon: 2, time: 2000});
            }
        });
    }

    // 保存设置
    form.on('submit(saveSettings)', function(data) {
        var field = data.field;
        var loading = layer.load(1);

        $.ajax({
            url: API + '/settings',
            type: 'POST',
            dataType: 'json',
            contentType: 'application/json',
            data: JSON.stringify({
                port: parseInt(field.port),
                log_level: field.log_level,
                log_retention_days: parseInt(field.log_retention_days),
                open_api_enabled: parseInt(field.open_api_enabled || 0),
                open_api_key: field.open_api_key || '',
                timezone: field.timezone || 'Asia/Shanghai',
                run_as_user: field.run_as_user || ''
            }),
            success: function(res) {
                layer.close(loading);
                if (res.code === 0) {
                    layer.msg('保存成功', {icon: 1, time: 1500});
                    loadSettings();
                    // 时区变更需要重启服务才能生效
                    layer.open({
                        type: 0,
                        title: '提示',
                        content: '时区修改已保存，需重启本地服务方可生效。',
                        icon: 0,
                        time: 4000,
                        shadeClose: true
                    });
                } else {
                    layer.msg(res.message || '保存失败', {icon: 2, time: 2000});
                }
            },
            error: function() {
                layer.close(loading);
                layer.msg('请求失败', {icon: 2, time: 2000});
            }
        });
        return false;
    });

    // 重新生成 Token
    $('#btnRegenToken').click(function() {
        layer.confirm('确认重新生成认证 Token？\n修改后需重启本地服务方可生效。', {
            icon: 3,
            title: '确认操作'
        }, function(index) {
            var loading = layer.load(1);
            $.ajax({
                url: API + '/settings/regenerate-token',
                type: 'POST',
                dataType: 'json',
                success: function(res) {
                    layer.close(loading);
                    if (res.code === 0) {
                        var token = res.data.auth_token;
                        $('input[name="auth_token"]').val(token);
                        layer.msg('Token 已重新生成', {icon: 1, time: 2000});
                    } else {
                        layer.msg(res.message || '生成失败', {icon: 2, time: 2000});
                    }
                },
                error: function() {
                    layer.close(loading);
                    layer.msg('请求失败', {icon: 2, time: 2000});
                }
            });
            layer.close(index);
        });
    });

    // 重新生成开放 API 密钥
    $('#btnRegenOpenApiKey').click(function() {
        layer.confirm('确认重新生成开放 API 密钥？\n生成后需保存设置方可生效。', {
            icon: 3,
            title: '确认操作'
        }, function(index) {
            var loading = layer.load(1);
            $.ajax({
                url: API + '/settings/regenerate-open-api-key',
                type: 'POST',
                dataType: 'json',
                success: function(res) {
                    layer.close(loading);
                    if (res.code === 0) {
                        var key = res.data.open_api_key;
                        $('input[name="open_api_key"]').val(key);
                        layer.msg('API 密钥已重新生成', {icon: 1, time: 2000});
                    } else {
                        layer.msg(res.message || '生成失败', {icon: 2, time: 2000});
                    }
                },
                error: function() {
                    layer.close(loading);
                    layer.msg('请求失败', {icon: 2, time: 2000});
                }
            });
            layer.close(index);
        });
    });

    loadSettings();

    // ==================== 服务命令 Tab ====================

    // HTML 转义，防止命令内容破坏页面结构
    function escapeHtml(s) {
        return $('<div/>').text(s === undefined || s === null ? '' : String(s)).html();
    }

    // 复制文本到剪贴板（clipboard API 优先，降级 execCommand）
    function copyText(text) {
        var done = function() { layer.msg('已复制到剪贴板', {icon: 1, time: 1500}); };
        var fail = function() {
            var $tmp = $('<textarea>').val(text).css({position: 'fixed', opacity: 0}).appendTo('body');
            $tmp[0].select();
            try {
                if (document.execCommand('copy')) {
                    done();
                } else {
                    layer.msg('复制失败，请手动选中复制', {icon: 2, time: 2000});
                }
            } catch (e) {
                layer.msg('复制失败，请手动选中复制', {icon: 2, time: 2000});
            }
            $tmp.remove();
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, fail);
        } else {
            fail();
        }
    }

    // 渲染服务命令
    function renderServiceCommands(d) {
        var platformText = d.platform === 'windows' ? 'Windows' : 'Linux';
        var execHtml = d.exec_disabled
            ? '<span class="env-tag bad">exec / shell_exec 已禁用</span>'
            : '<span class="env-tag ok">exec / shell_exec 可用</span>';

        $('#svcEnvCard').html(
            '<div><b>运行平台</b>：' + platformText
            + '　<b>服务名</b>：' + escapeHtml(d.service_name)
            + '　<b>PHP 运行用户</b>：' + escapeHtml(d.php_user || '-') + '</div>'
            + '<div><b>命令执行能力</b>：' + execHtml
            + '　<b>脚本目录</b>：<code>' + escapeHtml(d.script_dir) + '</code></div>'
        );

        var html = '';
        $.each(d.groups || [], function(i, g) {
            html += '<div class="cmd-group"><div class="cmd-group-title">' + escapeHtml(g.title) + '</div>';
            $.each(g.items || [], function(j, item) {
                var codeId = 'cmdCode' + i + '_' + j;
                html += '<div class="cmd-item">'
                    + '<span class="cmd-label">' + escapeHtml(item.label) + '</span>'
                    + '<code class="cmd-code" id="' + codeId + '">' + escapeHtml(item.command) + '</code>'
                    + '<button type="button" class="layui-btn layui-btn-sm layui-btn-primary" data-cmd-id="' + codeId + '"><i class="fa fa-copy"></i> 复制</button>'
                    + '</div>';
            });
            html += '</div>';
        });
        $('#svcCmdGroups').html(html);

        $('#svcCmdLoading').hide();
        $('#svcCmdContent').show();
    }

    // 加载服务命令
    function loadServiceCommands() {
        $.ajax({
            url: API + '/service/commands',
            type: 'GET',
            dataType: 'json',
            success: function(res) {
                if (res.code === 0 && res.data) {
                    renderServiceCommands(res.data);
                } else {
                    $('#svcCmdLoading').html('<span style="color:#f56c6c;">' + escapeHtml(res.message || '加载失败') + '</span>');
                }
            },
            error: function() {
                $('#svcCmdLoading').html('<span style="color:#f56c6c;">请求失败，请刷新页面重试</span>');
            }
        });
    }

    // 命令复制按钮（事件委托，命令列表为动态渲染）
    $('#svcCmdGroups').on('click', 'button[data-cmd-id]', function() {
        copyText($('#' + $(this).data('cmdId')).text());
    });

    loadServiceCommands();

    // ============ 生成安装脚本（分段状态机：start → 轮询 step → 终态） ============
    // 交互与仪表盘「更新本地服务」一致：步骤条 + 进度条 + 实时状态，
    // 二进制需从版本服务器下载时逐片推进（断点续传），不再是无进度的单请求长等待。

    var installRunning = false;
    var insLayerIdx = null;

    function closeInstallDialog() {
        if (insLayerIdx !== null) {
            layer.close(insLayerIdx);
            insLayerIdx = null;
        }
    }

    function insStepNode(id, text, seq) {
        return '<div class="ins-step" id="' + id + '">'
            + '<div class="ins-step-dot">' + seq + '</div>'
            + '<div class="ins-step-text">' + text + '</div></div>';
    }

    function openInstallDialog() {
        var html = '<style>'
            + '@keyframes insSlide{0%{left:-40%}100%{left:100%}}'
            + '.ins-steps{display:flex;align-items:center;margin-bottom:20px;}'
            + '.ins-step{display:flex;flex-direction:column;align-items:center;gap:5px;min-width:46px;}'
            + '.ins-step-dot{width:22px;height:22px;border-radius:50%;background:#eef1f6;color:#bbb;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:600;transition:all .3s;}'
            + '.ins-step.active .ins-step-dot{background:#1e9fff;color:#fff;box-shadow:0 0 0 4px rgba(30,159,255,.15);}'
            + '.ins-step.done .ins-step-dot{background:#52c41a;color:#fff;}'
            + '.ins-step-text{font-size:12px;color:#999;white-space:nowrap;}'
            + '.ins-step.active .ins-step-text{color:#1e9fff;font-weight:600;}'
            + '.ins-step.done .ins-step-text{color:#52c41a;}'
            + '.ins-step-line{flex:1;height:2px;background:#eef1f6;margin:0 8px 18px;transition:background .3s;}'
            + '.ins-step-line.done{background:#52c41a;}'
            + '</style>'
            + '<div style="padding:20px 24px 18px;">'
            + '<div class="ins-steps">'
            + insStepNode('insStepDownload', '下载', '1')
            + '<div class="ins-step-line"></div>'
            + insStepNode('insStepGenerate', '生成脚本', '2')
            + '<div class="ins-step-line"></div>'
            + insStepNode('insStepDone', '完成', '<i class="fa fa-check"></i>')
            + '</div>'
            + '<div style="background:#eef1f6;border-radius:5px;height:10px;overflow:hidden;position:relative;">'
            + '<div id="insBar" style="width:0%;height:100%;background:linear-gradient(90deg,#1e9fff,#4da8ff);border-radius:5px;transition:width .4s ease;"></div>'
            + '<div id="insBarAnim" style="display:none;position:absolute;top:0;left:-40%;width:40%;height:100%;background:linear-gradient(90deg,transparent,rgba(30,159,255,.35),transparent);animation:insSlide 1.2s infinite linear;"></div>'
            + '</div>'
            + '<div style="display:flex;justify-content:space-between;align-items:center;margin-top:10px;font-size:13px;color:#666;">'
            + '<span id="insStatus"><i class="fa fa-spinner fa-spin" style="color:#1e9fff;"></i> 准备下载...</span>'
            + '<span id="insPercent" style="font-weight:600;color:#1e9fff;"></span>'
            + '</div>'
            + '<div id="insDetail" style="margin-top:4px;font-size:12px;color:#aaa;text-align:right;"></div>'
            + '<div id="insError" style="display:none;margin-top:12px;padding:10px 12px;background:#fff2f0;border:1px solid #ffccc7;border-radius:4px;color:#ff4d4f;font-size:12px;line-height:1.7;"></div>'
            + '</div>';
        insLayerIdx = layer.open({
            type: 1,
            title: '<i class="fa fa-download" style="color:#1e9fff;"></i> 生成安装脚本',
            area: '440px',
            content: html,
            shade: [0.3, '#000'],
            closeBtn: 2
        });
    }

    function fmtInsBytes(n) {
        n = parseInt(n, 10);
        if (isNaN(n) || n < 0) return '-';
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
        return (n / 1024 / 1024).toFixed(2) + ' MB';
    }

    // 按步骤状态渲染弹窗（对已关闭弹窗操作为 jQuery 空集，无害）
    function renderInstallUI(d) {
        var $bar = $('#insBar'), $anim = $('#insBarAnim'), $pct = $('#insPercent');
        var $status = $('#insStatus'), $detail = $('#insDetail'), $err = $('#insError');
        var $dl = $('#insStepDownload'), $gen = $('#insStepGenerate'), $done = $('#insStepDone');
        var lines = $('.ins-step-line');

        $dl.removeClass('active done');
        $gen.removeClass('active done');
        $done.removeClass('active done');
        lines.removeClass('done');

        if (d.step === 'download') {
            $dl.addClass('active');
            var p = d.progress;
            $bar.css('background', 'linear-gradient(90deg,#1e9fff,#4da8ff)').css('width', (p !== null ? p : 0) + '%');
            $anim.show();
            $pct.text(p !== null ? p + '%' : '');
            $status.html('<i class="fa fa-spinner fa-spin" style="color:#1e9fff;"></i> 正在下载服务文件 v' + (d.version || '') + '...');
            $detail.text(fmtInsBytes(d.downloaded_bytes) + ' / ' + (d.expected_size > 0 ? fmtInsBytes(d.expected_size) : '未知大小'));
        } else if (d.step === 'generate') {
            $dl.addClass('done').find('.ins-step-dot').html('<i class="fa fa-check"></i>');
            lines.eq(0).addClass('done');
            $gen.addClass('active');
            $bar.css('background', 'linear-gradient(90deg,#faad14,#ffc53d)').css('width', '100%');
            $anim.show();
            $pct.text('');
            $status.html('<i class="fa fa-refresh fa-spin" style="color:#faad14;"></i> 正在生成安装脚本...');
            $detail.text('');
        } else if (d.step === 'finished') {
            $dl.addClass('done').find('.ins-step-dot').html('<i class="fa fa-check"></i>');
            $gen.addClass('done').find('.ins-step-dot').html('<i class="fa fa-check"></i>');
            lines.addClass('done');
            $done.addClass('done');
            $bar.css('background', '#52c41a').css('width', '100%');
            $anim.hide();
            $pct.text('100%').css('color', '#52c41a');
            $status.html('<i class="fa fa-check-circle" style="color:#52c41a;"></i> ' + (d.message || '安装脚本已生成'));
            $detail.text('');
        } else if (d.step === 'failed') {
            $bar.css('background', '#ff4d4f').css('width', '100%');
            $anim.hide();
            $pct.text('失败').css('color', '#ff4d4f');
            $status.html('<i class="fa fa-times-circle" style="color:#ff4d4f;"></i> 生成失败');
            $detail.text('');
            $err.show().html((d.message || '未知错误') + '<br><span style="color:#999;">可关闭此窗口，稍后重新点击「生成安装脚本」。</span>');
        }
    }

    // 脚本生成结果提示（复用页面既有 tip 区展示）
    function showInstallResult(result) {
        if (!result || !result.script_path) return;
        var tip = $('#pathTip');
        @if(PHP_OS_FAMILY === 'Windows')
        tip.show().html(
            '<i class="fa fa-info-circle"></i> 脚本已生成：<strong>' + result.script_path + '</strong><br>'
            + '二进制文件：<strong>' + result.binary_path + '</strong><br>'
            + '请<strong style="color:#c00;">右键</strong>以<strong>管理员身份运行</strong>该脚本安装服务。'
        );
        @else
        tip.show().html(
            '<i class="fa fa-info-circle"></i> 脚本已生成：<strong>' + result.script_path + '</strong><br>'
            + '二进制文件：<strong>' + result.binary_path + '</strong><br>'
            + '请以 <strong style="color:#c00;">root 权限</strong>执行：<code>sudo bash ' + result.script_path + '</code>'
        );
        @endif
    }

    // 循环推进安装脚本任务直至终态
    function runInstallSteps(runId) {
        openInstallDialog();
        var nextStep = function() {
            $.ajax({
                url: API + '/service/install-script/step',
                type: 'GET',
                dataType: 'json',
                data: { run_id: runId },
                timeout: 60000,
                success: function(res) {
                    var d = res.data;
                    // 无状态数据的异常响应：直接终止
                    if (!d || !d.step) {
                        installRunning = false;
                        closeInstallDialog();
                        layer.msg(res.message || '生成失败', {icon: 2, time: 8000});
                        return;
                    }
                    renderInstallUI(d);
                    if (d.step === 'finished') {
                        installRunning = false;
                        if (d.result) showInstallResult(d.result);
                        // 弹窗展示完成态 2 秒后自动关闭
                        setTimeout(function() {
                            closeInstallDialog();
                            layer.msg(d.message || '安装脚本已生成', {icon: 1, time: 2500});
                        }, 2000);
                        return;
                    }
                    if (d.step === 'failed') {
                        installRunning = false;
                        return;
                    }
                    // 未到终态：继续推进
                    setTimeout(nextStep, 600);
                },
                error: function(xhr) {
                    installRunning = false;
                    closeInstallDialog();
                    var msg = '请求失败';
                    try { msg = JSON.parse(xhr.responseText).message || msg; } catch(e) {}
                    layer.msg(msg, {icon: 2, time: 8000});
                }
            });
        };
        nextStep();
    }

    // 生成安装脚本
    $('#btnInstall').click(function() {
        if (installRunning) return;
        var loadIdx = layer.load(1, { content: '正在发起...' });
        $.ajax({
            url: API + '/service/install-script/start',
            type: 'POST',
            dataType: 'json',
            timeout: 60000,
            success: function(res) {
                layer.close(loadIdx);
                if (res.code !== 0 || !res.data || !res.data.step) {
                    layer.msg(res.message || '发起失败', {icon: 2, time: 5000});
                    return;
                }
                var d = res.data;
                if (d.step === 'finished') {
                    // 无需下载（本地二进制已是最新或版本服务器不可达降级），直接展示结果
                    if (d.result) showInstallResult(d.result);
                    layer.msg(d.message || '安装脚本已生成', {icon: 1, time: 2000});
                    return;
                }
                installRunning = true;
                runInstallSteps(d.run_id);
            },
            error: function(xhr) {
                layer.close(loadIdx);
                var msg = '发起失败';
                try { msg = JSON.parse(xhr.responseText).message || msg; } catch(e) {}
                layer.msg(msg, {icon: 2, time: 8000});
            }
        });
    });

    // 生成卸载脚本
    $('#btnUninstall').click(function() {
        var idx = layer.load(1, { content: '正在生成卸载脚本（如需下载二进制文件请稍候）...', shade: [0.3, '#000'] });
        $.ajax({
            url: API + '/service/uninstall-script',
            type: 'POST',
            dataType: 'json',
            success: function(res) {
                layer.close(idx);
                if (res.code === 0) {
                    var d = res.data;
                    var tip = $('#pathTip');
                    @if(PHP_OS_FAMILY === 'Windows')
                    tip.show().html(
                        '<i class="fa fa-info-circle"></i> 卸载脚本已生成：<strong>' + d.script_path + '</strong><br>'
                        + '请<strong style="color:#c00;">右键</strong>以<strong>管理员身份运行</strong>该脚本卸载服务。'
                    );
                    @else
                    tip.show().html(
                        '<i class="fa fa-info-circle"></i> 卸载脚本已生成：<strong>' + d.script_path + '</strong><br>'
                        + '请以 <strong style="color:#c00;">root 权限</strong>执行：<code>sudo bash ' + d.script_path + '</code>'
                    );
                    @endif
                    layer.msg('卸载脚本已生成', {icon: 1, time: 2000});
                } else {
                    layer.msg(res.message || '生成失败', {icon: 2, time: 2000});
                }
            },
            error: function() {
                layer.close(idx);
                layer.msg('请求失败', {icon: 2, time: 2000});
            }
        });
    });
});
</script>
</body>
</html>
