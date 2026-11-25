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
        $command = trim($command);
        if ($command === '') {
            return ['code' => 422, 'message' => '命令不能为空'];
        }

        $timeout = min(max($timeout, 1), self::MAX_TIMEOUT);
        $cwd = $this->normalizeCwd($cwd);
        $isWindows = $this->isWindows();

        // cd 为终端内置命令：直接解析目录并更新会话 cwd，不投递给 shell
        if (preg_match('/^cd(\s+(.*))?$/is', $command, $m)) {
            return $this->execBuiltinCd($m[2] ?? '', $cwd, $isWindows);
        }

        // 其余命令包装 cd 前缀，保证在会话目录下执行
        $wrapped = $this->wrapCwd($command, $cwd, $isWindows);

        $startedAt = microtime(true);
        $result = $this->execViaService($wrapped, $timeout);

        // Go 端业务错误（如任务执行失败）直接透传，不降级
        if ($result !== null && isset($result['error'])) {
            return ['code' => 500, 'message' => $result['error']];
        }

        $via = 'service';

        // Go 服务不可用时降级 PHP 直接执行（best-effort，无超时控制）
        if ($result === null) {
            $result = $this->execViaPhp($wrapped, $isWindows);
            $via = 'php';
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($result === null) {
            return [
                'code' => 503,
                'message' => '本地服务未运行且 PHP 端 exec/shell_exec 被禁用，无法执行命令；请先在仪表盘启动本地服务',
            ];
        }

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
     * 经本地 Go 服务 system.exec 任务执行。
     * 服务不可用返回 null（调用方降级 PHP）；任务执行失败返回 error 结构（透传给用户）。
     *
     * @return array{stdout:string, exit_code:int}|array{error:string}|null
     */
    protected function execViaService(string $wrapped, int $timeout): ?array
    {
        try {
            $res = $this->client->exec('cmspro.localservice', 'system.exec', [
                'command' => $wrapped,
                'timeout' => $timeout,
            ], $timeout + 10);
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
            $stdout = $this->toUtf8($stdout);
        }

        return ['stdout' => $stdout, 'exit_code' => (int) $exitCode];
    }

    /**
     * 内置 cd 命令：解析目标目录并返回新会话 cwd。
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

        if ($arg === '' || $arg === '~') {
            // cd 无参数 / cd ~ → 回主目录
            $home = $this->homeDir();
            return $this->cdResult($home !== '' && is_dir($home) ? $home : $cwd, '', $startedAt);
        }

        // Linux 支持 ~ 展开
        if (!$isWindows && $arg[0] === '~') {
            $arg = $this->homeDir() . substr($arg, 1);
        }

        // 相对路径基于会话 cwd 解析
        if (!$this->isAbsolutePath($arg, $isWindows) && $cwd !== '') {
            $arg = rtrim($cwd, '/\\') . DIRECTORY_SEPARATOR . ltrim($arg, './');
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
