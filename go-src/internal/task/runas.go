// internal/task/runas.go
package task

import (
	"context"
	"os"
	"os/exec"
	"os/user"
	"runtime"
	"strings"
	"sync"

	"cmspro-local-service/internal/config"
)

// 任务降权执行：Linux 下 Go 服务常以 root（systemd）运行，
// 若任务命令（system.exec / system.script / 流式终端）直接以 root 执行，
// 产生的文件（Laravel 日志、缓存、任务输出等）属主为 root，
// 导致 Web 进程（www）读写失败。此处将任务命令降权到 Web 用户执行。

// runAsCandidates 未显式配置 run_as_user 时依次探测的 Web 用户候选
var runAsCandidates = []string{"www", "www-data", "nginx", "apache"}

type runAsDecision struct {
	enabled bool
	user    string
	tool    string // "runuser"（优先）或 "su"（兜底）
}

var (
	runAsOnce     = &sync.Once{}
	runAsCached   runAsDecision
	runAsLookPath = func(name string) (string, error) { return exec.LookPath(name) }
	runAsLookup   = func(name string) (*user.User, error) { return user.Lookup(name) }
	runAsGeteuid  = os.Geteuid
	runAsGOOS     = runtime.GOOS // 测试可注入
)

// resolveRunAs 计算降权决策（进程内缓存一次）：
//   - 仅 Linux 且 Go 进程以 root（euid=0）运行时可能启用
//   - 配置 run_as_user：空 = 自动探测候选用户；"root" 或 "-" = 关闭降权
//   - 目标用户不存在或 runuser/su 均不可用时关闭降权（保持原行为）
func resolveRunAs() runAsDecision {
	runAsOnce.Do(func() {
		var d runAsDecision
		if runAsGOOS != "linux" || runAsGeteuid() != 0 {
			runAsCached = d
			return
		}
		configured := strings.TrimSpace(config.Get().RunAsUser)
		if configured == "root" || configured == "-" {
			runAsCached = d
			return
		}

		candidates := runAsCandidates
		if configured != "" {
			candidates = []string{configured}
		}
		for _, name := range candidates {
			if _, err := runAsLookup(name); err != nil {
				continue
			}
			if _, err := runAsLookPath("runuser"); err == nil {
				d.enabled, d.user, d.tool = true, name, "runuser"
			} else if _, err := runAsLookPath("su"); err == nil {
				d.enabled, d.user, d.tool = true, name, "su"
			} else {
				// 目标用户存在但两个切换工具都不可用，不再继续探测
				break
			}
			break
		}
		runAsCached = d
	})
	return runAsCached
}

// BuildShellCmd 构建 "sh -c <command>" 的 exec.Cmd，Linux 且以 root 运行时
// 自动降权到 Web 用户（run_as_user，默认自动探测 www 等）执行，
// 使任务产生的文件属主为 Web 用户而非 root。Windows / 非 root 保持原行为。
func BuildShellCmd(ctx context.Context, command string) *exec.Cmd {
	if d := resolveRunAs(); d.enabled {
		return runAsCmd(ctx, d, "sh", []string{"-c", command})
	}
	return exec.CommandContext(ctx, "sh", "-c", command)
}

// BuildUserCmd 对任意解释器（如 sh / python3 / pwsh 及其参数）应用降权包装，
// 用于 system.script 的 Linux 分支。非降权场景等价于 exec.CommandContext(ctx, name, args...)。
func BuildUserCmd(ctx context.Context, name string, args ...string) *exec.Cmd {
	if d := resolveRunAs(); d.enabled {
		return runAsCmd(ctx, d, name, args)
	}
	return exec.CommandContext(ctx, name, args...)
}

// runAsCmd 以指定工具包装目标命令：
//   - runuser：runuser -u <user> -- <name> <args...>（参数经 exec 直接传递，无 shell 二次解析）
//   - su：su -s /bin/sh <user> -c '<name> <args...>'（su 无法透传任意 argv，包一层 sh）
func runAsCmd(ctx context.Context, d runAsDecision, name string, args []string) *exec.Cmd {
	if d.tool == "runuser" {
		full := make([]string, 0, len(args)+3)
		full = append(full, "-u", d.user, "--", name)
		full = append(full, args...)
		return exec.CommandContext(ctx, "runuser", full...)
	}
	// su 兜底：把目标命令拼成单行脚本，参数统一单引号转义
	parts := make([]string, 0, len(args)+1)
	parts = append(parts, name)
	for _, a := range args {
		parts = append(parts, shellQuote(a))
	}
	return exec.CommandContext(ctx, "su", "-s", "/bin/sh", d.user, "-c", strings.Join(parts, " "))
}

// shellQuote 单引号转义，保证拼入 sh -c 的参数按字面量传递
func shellQuote(s string) string {
	return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'"
}
