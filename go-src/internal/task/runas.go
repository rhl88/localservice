// internal/task/runas.go
package task

import (
	"context"
	"os"
	"os/exec"
	"os/user"
	"runtime"
	"strconv"
	"strings"
	"sync"

	"cmspro-local-service/internal/config"
)

// 任务降权执行：Linux 下 Go 服务常以 root（systemd）运行，
// 若任务命令（system.exec / system.script / 流式终端 / process.start）直接以 root 执行，
// 产生的文件（Laravel 日志、缓存、任务输出等）属主为 root，
// 导致 Web 进程（www）读写失败。此处将任务命令降权到 Web 用户执行；
// root 直接创建的文件/目录（file.write / file.mkdir / file.copy、临时脚本等）
// 则通过 ChownToWebUser 将属主修复为 Web 用户。

// runAsCandidates 未显式配置 run_as_user 时依次探测的 Web 用户候选
var runAsCandidates = []string{"www", "www-data", "nginx", "apache"}

type runAsDecision struct {
	enabled bool
	user    string
	tool    string // "runuser"（优先）或 "su"（兜底）
	uid     int    // 目标用户 uid，解析失败为 -1（chown 类修复跳过）
	gid     int    // 目标用户 gid，解析失败为 -1
}

var (
	runAsOnce     = &sync.Once{}
	runAsCached   runAsDecision
	runAsLookPath = func(name string) (string, error) { return exec.LookPath(name) }
	runAsLookup   = func(name string) (*user.User, error) { return user.Lookup(name) }
	runAsGeteuid  = os.Geteuid
	runAsGOOS     = runtime.GOOS // 测试可注入
	runAsChown    = os.Chown     // 测试可注入
)

// resolveRunAs 计算降权决策（进程内缓存一次）：
//   - 仅 Linux 且 Go 进程以 root（euid=0）运行时可能启用
//   - 配置 run_as_user：空 = 自动探测候选用户；"root" 或 "-" = 关闭降权
//   - 目标用户不存在或 runuser/su 均不可用时关闭降权（保持原行为）
//   - 目标用户 uid/gid 解析失败时降权执行仍生效，但属主修复（ChownToWebUser）跳过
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
			u, err := runAsLookup(name)
			if err != nil {
				continue
			}
			uid, gid := -1, -1
			if v, err := strconv.Atoi(u.Uid); err == nil {
				uid = v
			}
			if v, err := strconv.Atoi(u.Gid); err == nil {
				gid = v
			}
			if _, err := runAsLookPath("runuser"); err == nil {
				d.enabled, d.user, d.tool, d.uid, d.gid = true, name, "runuser", uid, gid
			} else if _, err := runAsLookPath("su"); err == nil {
				d.enabled, d.user, d.tool, d.uid, d.gid = true, name, "su", uid, gid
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

// BuildDetachedUserCmd 与 BuildUserCmd 等价的降权包装，但不绑定 context。
// 用于 process.start 等启动常驻进程的场景：任务 ctx 在任务返回时即被取消，
// 若绑定 ctx 会导致刚启动的进程被立刻终止，故此处必须脱离 ctx。
func BuildDetachedUserCmd(name string, args ...string) *exec.Cmd {
	if d := resolveRunAs(); d.enabled {
		return runAsCmd(nil, d, name, args)
	}
	return exec.Command(name, args...)
}

// ChownToWebUser 将路径属主修复为降权目标 Web 用户（best-effort）。
// 用于 root 直接创建的文件/目录（file.write / file.mkdir / file.copy、临时脚本等），
// 保证 Web 进程可读写。未启用降权、uid/gid 未解析成功或 chown 失败时静默跳过。
func ChownToWebUser(paths ...string) {
	d := resolveRunAs()
	if !d.enabled || d.uid < 0 || d.gid < 0 {
		return
	}
	for _, p := range paths {
		_ = runAsChown(p, d.uid, d.gid)
	}
}

// runAsCmd 以指定工具包装目标命令：
//   - runuser：runuser -u <user> -- <name> <args...>（参数经 exec 直接传递，无 shell 二次解析）
//   - su：su -s /bin/sh <user> -c '<name> <args...>'（su 无法透传任意 argv，包一层 sh）
//
// ctx 为 nil 时构建脱离 context 的命令（不随任务取消而终止），供常驻进程使用。
func runAsCmd(ctx context.Context, d runAsDecision, name string, args []string) *exec.Cmd {
	newCmd := exec.Command
	if ctx != nil {
		newCmd = func(n string, a ...string) *exec.Cmd { return exec.CommandContext(ctx, n, a...) }
	}
	if d.tool == "runuser" {
		full := make([]string, 0, len(args)+3)
		full = append(full, "-u", d.user, "--", name)
		full = append(full, args...)
		return newCmd("runuser", full...)
	}
	// su 兜底：把目标命令拼成单行脚本，参数统一单引号转义
	parts := make([]string, 0, len(args)+1)
	parts = append(parts, name)
	for _, a := range args {
		parts = append(parts, shellQuote(a))
	}
	return newCmd("su", "-s", "/bin/sh", d.user, "-c", strings.Join(parts, " "))
}

// shellQuote 单引号转义，保证拼入 sh -c 的参数按字面量传递
func shellQuote(s string) string {
	return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'"
}
