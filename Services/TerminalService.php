<?php

namespace App\Apps\CmsproLocalservice\Services;

use Illuminate\Support\Facades\Log;

/**
 * 命令终端：在本地服务所在系统上执行命令。
 *
 * 执行链路优先走本地 Go 服务的 system.exec 任务（Go 端 Windows 用 cmd /C、
 * Linux 用 sh -c 执行并完成 GBK→UTF-8 转码，不受 PHP disable_functions 限制）；
 * Go 服务离线时降级为 PHP exec/shell_exec 直接执行（该环境被禁用函数时返回明确提示）。
 *
 * 会话工作目录（cwd）由调用方传入并回传维护：cd 为内置命令（子 shell 内 cd 无法
 * 持久化），由本服务直接解析目录并返回新 cwd，不投递给 shell；其余命令在进入
 * shell 前包装 cd 前缀，保证命令在会话目录下执行。
 */
class TerminalService
{
    /** 单次执行超时上限（秒） */
    public const MAX_TIMEOUT = 300;

    public function __construct(
        private LocalServiceClient $client
    ) {}

    /**
     * 终端环境信息（平台、shell、主机名、初始目录、服务在线状态）。
     */
    public function info(): array
    {
        $isWindows = $this->isWindows();
        $home = $isWindows
            ? (getenv('USERPROFILE') ?: '')
            : (getenv('HOME') ?: '/');

        $online = $this->client->isOnline(2);

        // 初始目录取 Go 服务进程真实 cwd（cmd 内置 %CD% / pwd），
        // 离线或解析失败时回退 PHP 进程 cwd，再回退用户主目录
        $cwd = '';
        if ($online) {
            $res = $this->client->exec('cmspro.localservice', 'system.exec', [
                'command' => $isWindows ? 'echo %CD%' : 'pwd',
                'timeout' => 10,
            ], 15);
            if (($res['code'] ?? -1) === 0) {
                $cwd = trim((string) ($res['data']['stdout'] ?? ''));
            }
        }
        if ($cwd === '') {
            $cwd = getcwd() ?: $home;
        }

        return [
            'platform' => $isWindows ? 'windows' : 'linux',
            'platform_label' => $isWindows ? 'Windows' : 'Linux',
            'shell' => $isWindows ? 'cmd.exe' : 'sh',
            'hostname' => gethostname() ?: '',
            'home' => $home,
            'cwd' => $cwd,
            'service_online' => $online,
            'max_timeout' => self::MAX_TIMEOUT,
        ];
    }

    /**
     * 执行一条命令。
     *
     * @param string $command 用户输入的命令行
     * @param string $cwd     会话当前工作目录（空串表示 shell 默认目录）
     * @param int    $timeout 超时秒数（1-300）
     * @return array{code:int, message:string, data?:array{
     *     stdout:string, exit_code:int, cwd:string, duration_ms:int, via:string
     * }}
     */
    public function exec(string $command, string $cwd = '', int $timeout = 30): array
    {
        try {
            return $this->doExec($command, $cwd, $timeout);
        } catch (\Throwable $e) {
            // 未知异常不裸奔：记录上下文，返回可读消息
            Log::error('命令终端执行异常', [
                'command' => $command,
                'cwd' => $cwd,
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            return ['code' => 500, 'message' => '命令执行异常: ' . $e->getMessage()];
        }
    }

    /**
     * 执行实现（exec 的异常防护包装体）。
     */
    protected function doExec(string $command, string $cwd = '', int $timeout = 30): array
    {
        $command = trim($command);
        if ($command === '') {
            return ['code' => 422, 'message' => '命令不能为空'];
        }

        $timeout = min(max($timeout, 1), self::MAX_TIMEOUT);
        $cwd = $this->normalizeCwd($cwd);
        $isWindows = $this->isWindows();

        // cd 为终端内置命令（含 Windows 裸盘符切换）：直接解析目录并更新会话 cwd，不投递给 shell
        if ($this->isBuiltinCd($command)) {
            $arg = preg_match('/^cd(\s+(.*))?$/is', $command, $m) ? ($m[2] ?? '') : $command;
            return $this->execBuiltinCd($arg, $cwd, $isWindows);
        }

        // 组装任务（Windows bat / Linux command）
        $task = $this->prepareTask($command, $cwd, $timeout);

        $startedAt = microtime(true);

        $result = $this->execViaService($task['go_type'], $task['go_params'], $timeout);

        // Go 端业务错误（如任务执行失败）直接透传，不降级
        if ($result !== null && isset($result['error'])) {
            return ['code' => 500, 'message' => $result['error']];
        }

        $via = 'service';

        // Go 服务不可用时降级 PHP 直接执行（best-effort，无超时控制）
        if ($result === null) {
            $result = $this->execViaPhp($task['command'], $task['is_windows']);
            $via = 'php';
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($result === null) {
            return [
                'code' => 503,
                'message' => '本地服务未运行且 PHP 端 exec/shell_exec 被禁用，无法执行命令；请先在仪表盘启动本地服务',
            ];
        }

        // Windows GBK 输出修复（含 Go utf8.Valid 门控直通补偿）
        $result['stdout'] = $this->fixGbkOutput($result['stdout']);

        Log::info('命令终端执行命令', [
            'command' => $command,
            'cwd' => $cwd,
            'timeout' => $timeout,
            'exit_code' => $result['exit_code'],
            'via' => $via,
            'admin_id' => auth('admin')->id(),
        ]);

        return [
            'code' => 0,
            'message' => 'success',
            'data' => [
                'stdout' => $result['stdout'],
                'exit_code' => $result['exit_code'],
                'cwd' => $cwd,
                'duration_ms' => $durationMs,
                'via' => $via,
            ],
        ];
    }

    /**
     * 组装投递给 Go 服务的任务参数（同步 system.exec/script 与流式 /api/exec/stream 共用）。
     *
     * Windows 经临时 bat 脚本执行：Go 的 cmd /C 参数转义会把命令内引号变为 \"，
     * cmd 解析错乱后报「文件名、目录名或卷标语法不正确」（cd 路径引号场景必现），
     * 故投递 system.script（bat 文件）规避参数转义；Linux 无此问题，保持 system.exec。
     *
     * @return array{is_windows:bool, script:?string, command:string, cwd:string, go_type:string, go_params:array}
     */
    public function prepareTask(string $command, string $cwd, int $timeout): array
    {
        $cwd = $this->normalizeCwd($cwd);
        $isWindows = $this->isWindows();

        // 其余命令包装 cd 前缀，保证在会话目录下执行
        $wrapped = $this->wrapCwd($command, $cwd, $isWindows);

        if ($isWindows) {
            $script = "@echo off\r\n";
            if ($cwd !== '') {
                $script .= 'cd /d "' . $cwd . '"' . "\r\n";
            }
            $script .= $command . "\r\n";
            return [
                'is_windows' => true,
                'script' => $script,
                'command' => $wrapped,
                'cwd' => $cwd,
                'go_type' => 'system.script',
                'go_params' => ['script' => $script, 'type' => 'bat', 'timeout' => $timeout],
            ];
        }

        return [
            'is_windows' => false,
            'script' => null,
            'command' => $wrapped,
            'cwd' => $cwd,
            'go_type' => 'system.exec',
            'go_params' => ['command' => $wrapped, 'timeout' => $timeout],
        ];
    }

    /**
     * 组装流式端点（/api/exec/stream）请求参数。
     *
     * @return array{script:?string, command:string, timeout:int}
     */
    public function prepareStreamTask(string $command, string $cwd, int $timeout): array
    {
        $task = $this->prepareTask($command, $cwd, $timeout);
        return [
            'script' => $task['script'],
            'command' => $task['command'],
            'timeout' => $timeout,
        ];
    }

    /**
     * 本地服务是否在线（短超时探测）。
     */
    public function isServiceOnline(): bool
    {
        return $this->client->isOnline(2);
    }

    /**
     * 单行输出编码修复（流式降级通道逐行调用）。
     */
    public function fixOutputLine(string $line): string
    {
        return $this->fixGbkOutput(rtrim($line, "\r\n"));
    }

    /**
     * 判断是否终端内置 cd 命令（含 Windows 裸盘符 D: / D:\dir 切换）。
     */
    public function isBuiltinCd(string $command): bool
    {
        $command = trim($command);
        if (preg_match('/^cd(\s+(.*))?$/is', $command)) {
            return true;
        }
        // Windows: D: 或 D:\dir（注意排除 dir 命令等以盘符开头的普通单词）
        if ($this->isWindows() && preg_match('/^[a-zA-Z]:(\\\\|\\/|$)/', $command)) {
            return true;
        }
        return false;
    }

    /**
     * Go 服务基础地址（流式代理用）。
     */
    public function goBaseUrl(): string
    {
        return $this->client->baseUrl();
    }

    /**
     * Go 服务认证 Token（流式代理用）。
     */
    public function goAuthToken(): string
    {
        return $this->client->authToken();
    }

    /**
     * 经本地 Go 服务执行任务（Windows 为 system.script/bat，Linux 为 system.exec）。
     * 服务不可用返回 null（调用方降级 PHP）；任务执行失败返回 error 结构（透传给用户）。
     *
     * @return array{stdout:string, exit_code:int}|array{error:string}|null
     */
    protected function execViaService(string $taskType, array $taskParams, int $timeout): ?array
    {
        try {
            $res = $this->client->exec('cmspro.localservice', $taskType, $taskParams, $timeout + 10);
        } catch (\Throwable $e) {
            return null;
        }

        $code = (int) ($res['code'] ?? -1);

        // 503 = 本地服务不可用（LocalServiceClient 统一转换），交由调用方降级
        if ($code === 503) {
            return null;
        }

        if ($code !== 0) {
            return ['error' => (string) ($res['message'] ?? '命令执行失败')];
        }

        return [
            'stdout' => (string) ($res['data']['stdout'] ?? ''),
            'exit_code' => (int) ($res['data']['exit_code'] ?? 0),
        ];
    }

    /**
     * PHP 降级执行（Go 服务离线时）：exec 优先（退出码可靠），shell_exec 兜底。
     * 两个函数均被禁用时返回 null。Windows 输出为 GBK，需转 UTF-8。
     *
     * @return array{stdout:string, exit_code:int}|null
     */
    protected function execViaPhp(string $wrapped, bool $isWindows): ?array
    {
        $stdout = '';
        $exitCode = -1;

        if (function_exists('exec')) {
            $lines = [];
            @exec($wrapped, $lines, $exitCode);
            $stdout = implode("\n", $lines);
        } elseif (function_exists('shell_exec')) {
            $stdout = (string) (@shell_exec($wrapped) ?? '');
            $exitCode = -1;
        } else {
            return null;
        }

        if ($isWindows) {
            $stdout = $this->fixGbkOutput($stdout);
        }

        return ['stdout' => $stdout, 'exit_code' => (int) $exitCode];
    }

    /**
     * 内置 cd 命令：解析目标目录并返回新会话 cwd。
     * Windows 下额外支持：
     *   - cd /d <目录>（剥除 /d 开关，PHP 侧切目录无盘符限制）
     *   - 裸盘符 D: 与带路径盘符 D:\dir（等价切换目录，cmd 中 D: 只在子进程内生效）
     *
     * @return array{code:int, message:string, data:array{
     *     stdout:string, exit_code:int, cwd:string, duration_ms:int, via:string
     * }}
     */
    protected function execBuiltinCd(string $arg, string $cwd, bool $isWindows): array
    {
        $arg = trim($arg);
        $arg = trim($arg, "\"'");

        $startedAt = microtime(true);

        // cd /d <路径> → 剥除 /d 开关
        if ($isWindows && preg_match('/^\/d\s+(.+)$/is', $arg, $m)) {
            $arg = trim($m[1]);
        }

        if ($arg === '' || $arg === '~') {
            // cd 无参数 / cd ~ → 回主目录
            $home = $this->homeDir();
            return $this->cdResult($home !== '' && is_dir($home) ? $home : $cwd, '', $startedAt);
        }

        // Windows: 裸盘符 D: 或带路径盘符 D:\dir → 切换盘符目录
        if ($isWindows && preg_match('/^([a-zA-Z]):(\\\\.*|\\/.*|)$/i', $arg, $m)) {
            $drive = strtoupper($m[1]) . ':';
            $rest = trim($m[2]);
            $arg = $rest === '' ? $drive . '\\' : $drive . $rest;
        }

        // Linux 支持 ~ 展开
        if (!$isWindows && $arg[0] === '~') {
            $arg = $this->homeDir() . substr($arg, 1);
        }

        // 相对路径基于会话 cwd 解析
        // 注意：仅剥离显式 './' / '.\' 前缀，不能剥 '..'（上一级引用，此前用 ltrim($arg, './')
        // 会把 '..' 的点剥光导致 cd .. 解析回原目录）
        if (!$this->isAbsolutePath($arg, $isWindows) && $cwd !== '') {
            if (str_starts_with($arg, './') || str_starts_with($arg, '.\\')) {
                $arg = substr($arg, 2);
            }
            $arg = rtrim($cwd, '/\\') . DIRECTORY_SEPARATOR . $arg;
        }

        $resolved = realpath($arg);
        if ($resolved === false || !is_dir($resolved)) {
            return [
                'code' => 0,
                'message' => 'success',
                'data' => [
                    'stdout' => ($isWindows ? '系统找不到指定的路径。' : 'cd: ' . $arg . ': No such file or directory'),
                    'exit_code' => 1,
                    'cwd' => $cwd,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'via' => 'builtin',
                ],
            ];
        }

        return $this->cdResult($resolved, '', $startedAt);
    }

    /**
     * cd 结果统一结构。
     */
    protected function cdResult(string $cwd, string $stdout, float $startedAt): array
    {
        return [
            'code' => 0,
            'message' => 'success',
            'data' => [
                'stdout' => $stdout,
                'exit_code' => 0,
                'cwd' => $cwd,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'via' => 'builtin',
            ],
        ];
    }

    /**
     * 为命令包装 cd 前缀（会话目录非空时）。
     */
    protected function wrapCwd(string $command, string $cwd, bool $isWindows): string
    {
        if ($cwd === '') {
            return $command;
        }
        if ($isWindows) {
            return 'cd /d "' . $cwd . '" && ' . $command;
        }
        return 'cd \'' . str_replace("'", "'\\''", $cwd) . '\' && ' . $command;
    }

    /**
     * 规范化会话 cwd：目录不存在时回退空串（用 shell 默认目录）。
     */
    protected function normalizeCwd(string $cwd): string
    {
        $cwd = trim($cwd);
        if ($cwd === '') {
            return '';
        }
        return is_dir($cwd) ? rtrim($cwd, '/\\') : '';
    }

    protected function isAbsolutePath(string $path, bool $isWindows): bool
    {
        if ($isWindows) {
            return (bool) preg_match('/^[A-Za-z]:[\\\\\/]/', $path) || $path[0] === '\\' || $path[0] === '/';
        }
        return $path[0] === '/';
    }

    protected function homeDir(): string
    {
        return $this->isWindows()
            ? (getenv('USERPROFILE') ?: '')
            : (getenv('HOME') ?: '');
    }

    protected function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /**
     * Windows 命令输出编码修复。
     *
     * 背景：Go 端（system.exec / system.script）以 utf8.Valid 判定是否需要 GBK→UTF-8 转码，
     * 但 GBK 中文输出的字节序列极易恰好构成合法 UTF-8（如「正在」的 GBK 编码 D5FD D4DA
     * 每个字节都落在合法 UTF-8 双字节范围内），此时 Go 跳过转码把 GBK 字节当 UTF-8 直通，
     * 产生「生僻字符」形态的乱码。该缺陷在 Go 二进制内，PHP 端做补偿性修复。
     *
     * 判定特征：直通文本是合法 UTF-8，且非 ASCII 字符集中在 U+0080-U+07FF
     * （GBK 双字节序列被解码为拉丁扩展/希腊/西里尔等生僻区），把字节按 GBK 重解码后
     * 常用汉字（U+4E00-U+9FFF）数量显著增加 —— 满足则判定为直通并采用重解码结果。
     * 正确的 UTF-8 中文全部落在 U+4E00 以上，suspect 占比为 0，不会被误伤。
     */
    protected function fixGbkOutput(string $text): string
    {
        if ($text === '' || !mb_check_encoding($text, 'UTF-8')) {
            // 非法 UTF-8：按 Windows GBK 输出常规转码
            return $this->toUtf8($text);
        }

        // 统计非 ASCII 字符分布
        $nonAscii = 0;
        $suspect = 0;
        foreach (mb_str_split($text) as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp > 0x7F) {
                $nonAscii++;
                if ($cp <= 0x7FF) {
                    $suspect++;
                }
            }
        }
        if ($nonAscii === 0 || $suspect / $nonAscii < 0.6) {
            return $text;
        }

        // 按 GBK 重解码，常用汉字显著增加才判定为直通
        $redecoded = @mb_convert_encoding($text, 'UTF-8', 'GBK');
        if ($redecoded === false || $redecoded === '' || !mb_check_encoding($redecoded, 'UTF-8')) {
            return $text;
        }

        $hanCount = preg_match_all('/[\x{4E00}-\x{9FFF}]/u', $text) ?: 0;
        $hanRe = preg_match_all('/[\x{4E00}-\x{9FFF}]/u', $redecoded) ?: 0;
        if ($hanRe > $hanCount && $hanRe >= 4) {
            return $redecoded;
        }
        return $text;
    }

    /**
     * 输出编码转 UTF-8（Windows 命令行输出为 GBK/GB2312）。
     */
    protected function toUtf8(string $output): string
    {
        $encoding = mb_detect_encoding($output, ['UTF-8', 'GBK', 'GB2312', 'CP936'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $converted = @mb_convert_encoding($output, 'UTF-8', $encoding);
            if ($converted !== false) {
                return $converted;
            }
        }
        return $output;
    }
}
