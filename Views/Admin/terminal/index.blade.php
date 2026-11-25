<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>命令终端 - 本地服务</title>
    <link rel="stylesheet" href="{{ asset('CmsProUi/component/pear/css/pear.css') }}">
    <link rel="stylesheet" href="{{ asset('CmsProUi/font-awesome/4.7.0/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/admin.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/variables.css') }}">
    <link rel="stylesheet" href="{{ asset('Admin/css/reset.css') }}">
    <style>
        html, body { height: 100%; }
        .terminal-wrap { height: calc(100vh - 40px); padding: 10px; box-sizing: border-box; }
        .terminal-card { height: 100%; display: flex; flex-direction: column; background: #1e1e1e; border-radius: 6px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,.35); }
        .terminal-toolbar { display: flex; align-items: center; gap: 8px; padding: 8px 12px; background: #252526; border-bottom: 1px solid #333; flex-shrink: 0; }
        .terminal-toolbar .t-title { color: #d4d4d4; font-size: 13px; margin-right: auto; }
        .terminal-toolbar .t-title i { margin-right: 6px; color: #4ec9b0; }
        .terminal-toolbar .layui-badge { font-family: Consolas, monospace; }
        .terminal-toolbar select { height: 26px; background: #2d2d2d; color: #d4d4d4; border: 1px solid #444; border-radius: 3px; font-size: 12px; padding: 0 6px; outline: none; cursor: pointer; }
        .terminal-toolbar .t-btn { background: transparent; border: 1px solid #555; color: #d4d4d4; height: 26px; line-height: 24px; padding: 0 10px; font-size: 12px; border-radius: 3px; cursor: pointer; }
        .terminal-toolbar .t-btn:hover { border-color: #4ec9b0; color: #4ec9b0; }
        .terminal-output { flex: 1; overflow-y: auto; padding: 10px 14px; font-family: 'Cascadia Code', 'Consolas', 'Courier New', monospace; font-size: 13px; line-height: 1.65; color: #d4d4d4; white-space: pre-wrap; word-break: break-all; }
        .terminal-output .t-cmd { color: #ffffff; font-weight: bold; }
        .terminal-output .t-prompt { color: #4ec9b0; font-weight: bold; }
        .terminal-output .t-stdout { color: #d4d4d4; }
        .terminal-output .t-stderr-note { color: #f44747; }
        .terminal-output .t-info { color: #569cd6; }
        .terminal-output .t-warn { color: #dcdcaa; }
        .terminal-output .t-muted { color: #808080; }
        .terminal-output .t-exit-ok { color: #4ec9b0; }
        .terminal-output .t-exit-fail { color: #f44747; }
        .terminal-inputline { display: flex; align-items: center; padding: 8px 14px; border-top: 1px solid #333; flex-shrink: 0; font-family: 'Cascadia Code', 'Consolas', 'Courier New', monospace; font-size: 13px; }
        .terminal-inputline .t-prompt-input { color: #4ec9b0; font-weight: bold; white-space: nowrap; margin-right: 8px; user-select: none; }
        .terminal-inputline input { flex: 1; background: transparent; border: none; outline: none; color: #ffffff; font-family: inherit; font-size: inherit; caret-color: #4ec9b0; }
        .terminal-inputline input:disabled { color: #808080; }
        .terminal-offline-tip { display: none; padding: 6px 12px; background: #3a3320; color: #dcdcaa; font-size: 12px; border-bottom: 1px solid #444; flex-shrink: 0; }
        .terminal-offline-tip i { margin-right: 5px; }
        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-thumb { background: #4a4a4a; border-radius: 4px; }
        ::-webkit-scrollbar-track { background: transparent; }
    </style>
</head>
<body>
<div class="terminal-wrap">
    <div class="terminal-card">
        <div class="terminal-toolbar">
            <div class="t-title"><i class="fa fa-terminal"></i>命令终端 <span id="tHost" class="t-muted"></span></div>
            <span id="tPlatform" class="layui-badge layui-bg-gray"></span>
            <select id="tTimeout" title="单次执行超时时间">
                <option value="30">超时 30 秒</option>
                <option value="60">超时 60 秒</option>
                <option value="120">超时 120 秒</option>
                <option value="300">超时 300 秒</option>
            </select>
            <button type="button" class="t-btn" id="btnClear" title="清屏（Ctrl+L）"><i class="fa fa-eraser"></i> 清屏</button>
            <button type="button" class="t-btn" id="btnReconnect" title="重新连接本地服务"><i class="fa fa-refresh"></i> 重连</button>
        </div>
        <div class="terminal-offline-tip" id="offlineTip"><i class="fa fa-warning"></i>本地服务未运行：命令将尝试经 PHP 直接执行（该环境禁用 exec/shell_exec 时将无法执行）。可先到「仪表盘」启动服务。</div>
        <div class="terminal-output" id="tOutput"></div>
        <div class="terminal-inputline">
            <span class="t-prompt-input" id="tPromptInput">...</span>
            <input type="text" id="tInput" autocomplete="off" spellcheck="false" disabled placeholder="本地服务连接中...">
        </div>
    </div>
</div>

<script src="{{ asset('CmsProUi/component/layui/layui.js') }}"></script>
<script src="{{ asset('CmsProUi/component/pear/pear.js') }}"></script>
<script>
layui.use(['layer', 'jquery'], function(){
    var layer = layui.layer, $ = layui.jquery;
    var API = '/api/admin/cmspro/localservice/terminal';
    var CSRF = '{{ csrf_token() }}';

    var state = {
        cwd: '',
        platform: '',          // windows | linux
        platformLabel: '',
        hostname: '',
        promptName: '',
        history: [],
        historyIndex: -1,
        running: false,
        controller: null,      // 流式执行的 AbortController（Ctrl+C 中断）
        welcomePrinted: false
    };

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

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    var $output = $('#tOutput');

    function appendLine(html) {
        $output.append('<div>' + html + '</div>');
        $output.scrollTop($output[0].scrollHeight);
    }

    function appendBlock(html) {
        $output.append(html);
        $output.scrollTop($output[0].scrollHeight);
    }

    // 提示符文本：Windows 显示盘符路径 >，Linux 显示 host:cwd $
    function promptText(cwd) {
        if (state.platform === 'windows') {
            return (cwd || 'C:\\') + '>';
        }
        var shortCwd = cwd || '~';
        if (state.home && cwd && cwd.indexOf(state.home) === 0) {
            shortCwd = '~' + cwd.substring(state.home.length);
        }
        return (state.promptName || 'terminal') + ':' + shortCwd + '$';
    }

    function renderPrompts() {
        var p = promptText(state.cwd);
        $('#tPromptInput').text(p);
        $('#tHost').text(state.hostname ? '@ ' + state.hostname : '');
        var badge = $('#tPlatform');
        if (state.platform === 'windows') {
            badge.text('Windows · cmd').removeClass('layui-bg-green layui-bg-gray').addClass('layui-bg-blue');
        } else {
            badge.text('Linux · sh').removeClass('layui-bg-blue layui-bg-gray').addClass('layui-bg-green');
        }
    }

    function echoCommand(cmd) {
        appendLine('<span class="t-prompt">' + escapeHtml(promptText(state.cwd)) + '</span> <span class="t-cmd">' + escapeHtml(cmd) + '</span>');
    }

    function printResult(data) {
        var stdout = (data.stdout || '').replace(/\r\n/g, '\n').replace(/\s+$/, '');
        if (stdout !== '') {
            appendLine('<span class="t-stdout">' + escapeHtml(stdout) + '</span>');
        }
        if (parseInt(data.exit_code, 10) !== 0) {
            var note = '退出码: ' + data.exit_code;
            if (data.via === 'php' && data.exit_code === -1) {
                note = '退出码未知（PHP shell_exec 兜底执行）';
            }
            appendLine('<span class="t-exit-fail">[' + note + ' · ' + (data.duration_ms || 0) + 'ms]</span>');
        } else {
            appendLine('<span class="t-muted">[完成 · ' + (data.duration_ms || 0) + 'ms]</span>');
        }
    }

    function updateCwd(newCwd) {
        if (newCwd !== undefined && newCwd !== null && newCwd !== '') {
            state.cwd = newCwd;
        }
        renderPrompts();
    }

    var HIST_KEY = 'localservice_terminal_history';

    function loadHistory() {
        try {
            var saved = JSON.parse(localStorage.getItem(HIST_KEY) || '[]');
            if (Array.isArray(saved)) state.history = saved.slice(-200);
        } catch (e) { state.history = []; }
    }

    function pushHistory(cmd) {
        if (!cmd) return;
        // 相邻去重
        if (state.history.length && state.history[state.history.length - 1] === cmd) return;
        state.history.push(cmd);
        if (state.history.length > 200) state.history.shift();
        state.historyIndex = state.history.length;
        try { localStorage.setItem(HIST_KEY, JSON.stringify(state.history)); } catch (e) {}
    }

    function historyMove(step) {
        if (!state.history.length) return;
        state.historyIndex += step;
        if (state.historyIndex < 0) state.historyIndex = 0;
        if (state.historyIndex > state.history.length) state.historyIndex = state.history.length;
        var val = state.historyIndex === state.history.length ? '' : state.history[state.historyIndex];
        $('#tInput').val(val);
    }

    function printWelcome(info) {
        if (state.welcomePrinted) return;
        state.welcomePrinted = true;
        var lines = [
            '<span class="t-info">CmsPro 命令终端 —— 在「' + escapeHtml(info.hostname || '本地服务') + '」（' + escapeHtml(info.platform_label) + '）上执行命令</span>',
            '<span class="t-muted">Shell: ' + escapeHtml(info.shell) + '  |  连接方式: ' + (info.service_online ? '本地服务 (Go)' : 'PHP 降级执行') + '</span>',
            '<span class="t-warn">注意: 命令以本地服务运行身份直接作用于服务器，请谨慎操作删除/格式化等高危命令</span>',
            '<span class="t-muted">说明: cd 为内置命令（支持相对路径' + (info.platform === 'linux' ? '与 ~' : '') + '）；每次执行为独立进程，交互式程序（vim/top 等）不可用；超时时间可在右上角调整</span>',
            '<span class="t-muted">快捷键: ↑/↓ 历史命令  |  Ctrl+L 清屏  |  Ctrl+C 中断执行/放弃输入</span>',
            '<span class="t-muted">输入 help 查看内置说明，clear 清屏</span>'
        ];
        lines.forEach(function (l) { appendLine(l); });
        appendLine('<span>&nbsp;</span>');
    }

    function loadInfo(silent) {
        $.ajax({
            url: API + '/info',
            type: 'GET',
            dataType: 'json',
            success: function(res) {
                if (res.code !== 0) {
                    if (!silent) layer.msg(res.message || '获取终端信息失败', {icon: 2});
                    enableInput();
                    return;
                }
                var info = res.data || {};
                state.platform = info.platform || 'linux';
                state.platformLabel = info.platform_label || '';
                state.hostname = info.hostname || '';
                state.home = info.home || '';
                state.cwd = info.cwd || '';
                state.promptName = state.platform === 'windows' ? '' : ((info.hostname || 'user').split('.')[0] + '@shell');
                if (state.platform === 'windows' && !state.cwd) {
                    state.cwd = info.home || 'C:\\';
                }
                $('#offlineTip').toggle(!info.service_online);
                renderPrompts();
                printWelcome(info);
                enableInput();
            },
            error: function() {
                if (!silent) layer.msg('请求失败', {icon: 2});
                enableInput();
            }
        });
    }

    function enableInput() {
        $('#tInput').removeAttr('disabled').removeAttr('placeholder').trigger('focus');
    }

    function disableInput(placeholder) {
        $('#tInput').attr('disabled', true).attr('placeholder', placeholder || '');
    }

    function submitCommand() {
        var cmd = $('#tInput').val();
        if (!cmd || !cmd.trim()) return;
        if (state.running) return;

        var trimmed = cmd.trim();

        // 内置 clear 清屏
        if (trimmed === 'clear' || trimmed === 'cls') {
            echoCommand(cmd);
            $output.empty();
            $('#tInput').val('');
            return;
        }
        // 内置 help
        if (trimmed === 'help') {
            echoCommand(cmd);
            var helpLines = [
                '<span class="t-info">内置命令:</span>',
                '<span class="t-stdout">  clear / cls    清屏（快捷键 Ctrl+L）</span>',
                '<span class="t-stdout">  help           显示本帮助</span>',
                '<span class="t-stdout">  cd &lt;目录&gt;      切换会话工作目录（内置处理，支持相对路径）</span>',
                '<span class="t-info">其余命令经本地服务在服务器 shell（' + escapeHtml(state.platform === 'windows' ? 'cmd.exe' : 'sh') + '）中实时执行，输出逐行推送</span>'
            ];
            helpLines.forEach(function (l) { appendLine(l); });
            appendLine('<span>&nbsp;</span>');
            $('#tInput').val('');
            return;
        }

        echoCommand(cmd);
        pushHistory(trimmed);
        $('#tInput').val('');
        state.historyIndex = state.history.length;

        state.running = true;
        disableInput('执行中 (Ctrl+C 可中断)...');

        runStream(trimmed);
    }

    function finishRun() {
        state.running = false;
        state.controller = null;
        appendLine('<span>&nbsp;</span>');
        enableInput();
    }

    // 流式执行：优先走 SSE 实时通道，不可用时降级同步接口
    function runStream(cmd) {
        state.controller = new AbortController();
        fetch(API + '/stream', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF },
            body: JSON.stringify({
                command: cmd,
                cwd: state.cwd,
                timeout: parseInt($('#tTimeout').val(), 10) || 30
            }),
            signal: state.controller.signal
        }).then(function (res) {
            var ct = res.headers.get('Content-Type') || '';
            if (!res.ok || ct.indexOf('text/event-stream') === -1) {
                return res.json().catch(function () { return { message: '流式执行失败' }; }).then(function (j) {
                    throw { fallback: true, message: (j && j.message) || '' };
                });
            }
            return readSSE(res, function (ev) {
                if (ev.type === 'line') {
                    appendLine('<span class="t-stdout">' + escapeHtml(ev.text || '') + '</span>');
                } else if (ev.type === 'error') {
                    appendLine('<span class="t-stderr-note">' + escapeHtml(ev.text || '执行异常') + '</span>');
                } else if (ev.type === 'done') {
                    if (ev.cwd) updateCwd(ev.cwd);
                    printExit(ev.exit_code);
                }
            });
        }).then(function () {
            finishRun();
        }).catch(function (e) {
            if (e && e.name === 'AbortError') {
                appendLine('<span class="t-muted">^C 已中断</span>');
                finishRun();
                return;
            }
            if (e && e.fallback) {
                runSync(cmd, e.message);
                return;
            }
            appendLine('<span class="t-stderr-note">' + escapeHtml((e && e.message) || '请求失败') + '</span>');
            finishRun();
        });
    }

    // 解析 SSE 流（按空行分割事件，data: 行承载 JSON）
    function readSSE(res, onEvent) {
        var reader = res.body.getReader();
        var decoder = new TextDecoder('utf-8');
        var buf = '';
        function step() {
            return reader.read().then(function (r) {
                if (r.done) return;
                buf += decoder.decode(r.value, { stream: true });
                var parts = buf.split('\n\n');
                buf = parts.pop();
                parts.forEach(function (raw) {
                    var data = '';
                    raw.split('\n').forEach(function (ln) {
                        if (ln.indexOf('data: ') === 0) data += ln.substring(6);
                    });
                    if (!data) return;
                    try { onEvent(JSON.parse(data)); } catch (err) {}
                });
                return step();
            });
        }
        return step();
    }

    function printExit(code) {
        if (parseInt(code, 10) !== 0) {
            appendLine('<span class="t-exit-fail">[退出码: ' + code + ']</span>');
        } else {
            appendLine('<span class="t-muted">[完成]</span>');
        }
    }

    // 同步执行（流式通道不可用时的降级路径）
    function runSync(cmd, notice) {
        if (notice) appendLine('<span class="t-warn">' + escapeHtml(notice) + '</span>');
        $.ajax({
            url: API + '/exec',
            type: 'POST',
            dataType: 'json',
            contentType: 'application/json',
            data: JSON.stringify({
                command: cmd,
                cwd: state.cwd,
                timeout: parseInt($('#tTimeout').val(), 10) || 30
            }),
            success: function(res) {
                if (res.code === 0) {
                    var data = res.data || {};
                    updateCwd(data.cwd);
                    printResult(data);
                } else {
                    appendLine('<span class="t-stderr-note">' + escapeHtml(res.message || '执行失败') + '</span>');
                }
            },
            error: function(xhr) {
                var msg = '请求失败';
                if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                }
                appendLine('<span class="t-stderr-note">' + escapeHtml(msg) + '</span>');
            },
            complete: function() { finishRun(); }
        });
    }

    // 输入框事件
    $('#tInput').on('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            submitCommand();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            historyMove(-1);
        } else if (e.key === 'ArrowDown') {
            e.preventDefault();
            historyMove(1);
        } else if (e.ctrlKey && (e.key === 'l' || e.key === 'L')) {
            e.preventDefault();
            $output.empty();
        } else if (e.ctrlKey && (e.key === 'c' || e.key === 'C')) {
            e.preventDefault();
            // 执行中：中断当前命令；空闲：放弃当前输入
            if (state.running && state.controller) {
                state.controller.abort();
                return;
            }
            var cur = $('#tInput').val();
            echoCommand(cur + '^C');
            $('#tInput').val('');
            appendLine('<span>&nbsp;</span>');
        }
    });

    // 点击输出区聚焦输入框（保留选中文本复制能力）
    $output.on('click', function(e) {
        if (!window.getSelection().toString()) {
            $('#tInput').trigger('focus');
        }
    });

    $('#btnClear').on('click', function() { $output.empty(); $('#tInput').trigger('focus'); });
    $('#btnReconnect').on('click', function() {
        state.welcomePrinted = false;
        appendLine('<span class="t-muted">正在重新连接本地服务...</span>');
        loadInfo(true);
    });

    loadHistory();
    loadInfo(false);
});
</script>
</body>
</html>
