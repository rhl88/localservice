// internal/task/runas_test.go
package task

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"testing"

	"cmspro-local-service/internal/config"
)

var errUserNotFound = errors.New("user: unknown user")

// userStub 仅用于替换 runAsLookup 的返回类型
type userStub = user.User

// resetRunAs 重置 resolveRunAs 的缓存（测试隔离用），并在测试结束后恢复
func resetRunAs(t *testing.T) {
	t.Helper()
	origOnce, origCached := runAsOnce, runAsCached
	origLookPath, origLookup, origGeteuid, origGOOS := runAsLookPath, runAsLookup, runAsGeteuid, runAsGOOS
	origChown := runAsChown
	t.Cleanup(func() {
		runAsOnce, runAsCached = origOnce, origCached
		runAsLookPath, runAsLookup, runAsGeteuid, runAsGOOS = origLookPath, origLookup, origGeteuid, origGOOS
		runAsChown = origChown
	})
	runAsOnce = &sync.Once{}
	runAsCached = runAsDecision{}
}

// enableRunAsForTest 注入「Linux root + www 用户存在 + runuser 可用」的降权环境
func enableRunAsForTest(t *testing.T, uid, gid string) {
	t.Helper()
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) {
		if name == "www" {
			return &userStub{Uid: uid, Gid: gid}, nil
		}
		return nil, errUserNotFound
	}
	runAsLookPath = func(name string) (string, error) {
		if name == "runuser" {
			return "/usr/sbin/runuser", nil
		}
		return "", exec.ErrNotFound
	}
	withRunAsConfig(t, "www")
}

// asLinuxRoot 注入 Linux + root 环境，使降权逻辑在任意平台可测
func asLinuxRoot() {
	runAsGOOS = "linux"
	runAsGeteuid = func() int { return 0 }
}

// withRunAsConfig 将 run_as_user 配置注入 config 包（经 Save 写临时文件设置 current）
func withRunAsConfig(t *testing.T, runAsUser string) {
	t.Helper()
	dir := t.TempDir()
	path := filepath.Join(dir, "config.json")
	c := config.Default()
	c.RunAsUser = runAsUser
	if err := config.Save(path, c); err != nil {
		t.Fatalf("写入测试配置失败: %v", err)
	}
}

func TestResolveRunAsDisabledOnWindowsOrNonRoot(t *testing.T) {
	resetRunAs(t)
	withRunAsConfig(t, "www")
	if runtime.GOOS == "windows" {
		if d := resolveRunAs(); d.enabled {
			t.Fatalf("Windows 下不应启用降权: %+v", d)
		}
		return
	}
	if os.Geteuid() != 0 {
		if d := resolveRunAs(); d.enabled {
			t.Fatalf("非 root 运行时不应启用降权: %+v", d)
		}
	}
}

func TestResolveRunAsExplicitDisable(t *testing.T) {
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) { return &userStub{}, nil }

	withRunAsConfig(t, "root")
	if d := resolveRunAs(); d.enabled {
		t.Fatalf("run_as_user=root 应关闭降权: %+v", d)
	}

	resetRunAs(t)
	withRunAsConfig(t, "-")
	if d := resolveRunAs(); d.enabled {
		t.Fatalf("run_as_user=- 应关闭降权: %+v", d)
	}
}

func TestResolveRunAsCandidates(t *testing.T) {
	resetRunAs(t)
	asLinuxRoot()

	// 显式指定不存在的用户 → 关闭降权
	runAsLookup = func(name string) (*userStub, error) { return nil, errUserNotFound }
	withRunAsConfig(t, "no-such-user")
	if d := resolveRunAs(); d.enabled {
		t.Fatalf("指定用户不存在时应关闭降权: %+v", d)
	}

	// 未配置且候选用户不存在 → 关闭降权
	resetRunAs(t)
	withRunAsConfig(t, "")
	if d := resolveRunAs(); d.enabled {
		t.Fatalf("候选用户均不存在时应关闭降权: %+v", d)
	}

	// 未配置且第一个候选用户存在 + runuser 可用 → 启用并选中 www
	resetRunAs(t)
	runAsLookup = func(name string) (*userStub, error) {
		if name == "www" {
			return &userStub{}, nil
		}
		return nil, errUserNotFound
	}
	runAsLookPath = func(name string) (string, error) {
		if name == "runuser" {
			return "/usr/sbin/runuser", nil
		}
		return "", exec.ErrNotFound
	}
	withRunAsConfig(t, "")
	d := resolveRunAs()
	if !d.enabled || d.user != "www" || d.tool != "runuser" {
		t.Fatalf("应启用降权并选中 www/runuser: %+v", d)
	}

	// runuser 不可用 → 兜底 su
	resetRunAs(t)
	runAsLookPath = func(name string) (string, error) {
		if name == "su" {
			return "/bin/su", nil
		}
		return "", exec.ErrNotFound
	}
	d = resolveRunAs()
	if !d.enabled || d.tool != "su" {
		t.Fatalf("runuser 不可用时应兜底 su: %+v", d)
	}
}

func TestBuildShellCmdPlainWhenDisabled(t *testing.T) {
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) { return nil, errUserNotFound }
	withRunAsConfig(t, "")

	cmd := BuildShellCmd(context.Background(), "echo hi")
	joined := strings.Join(cmd.Args, " ")
	if strings.Contains(joined, "runuser") || strings.Contains(joined, "su ") {
		t.Fatalf("未启用降权时不应包装 runuser/su: %v", cmd.Args)
	}
	if !strings.Contains(joined, "echo hi") {
		t.Fatalf("命令参数应包含原始命令: %v", cmd.Args)
	}
}

func TestBuildUserCmdRunuserWrap(t *testing.T) {
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) {
		if name == "www" {
			return &userStub{}, nil
		}
		return nil, errUserNotFound
	}
	runAsLookPath = func(name string) (string, error) {
		if name == "runuser" {
			return "/usr/sbin/runuser", nil
		}
		return "", exec.ErrNotFound
	}
	withRunAsConfig(t, "www")

	cmd := BuildUserCmd(context.Background(), "python3", "/tmp/x.py")
	got := strings.Join(cmd.Args, " ")
	want := "runuser -u www -- python3 /tmp/x.py"
	if got != want {
		t.Fatalf("包装参数不符:\n got: %s\nwant: %s", got, want)
	}
}

func TestBuildUserCmdSuFallback(t *testing.T) {
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) {
		if name == "www" {
			return &userStub{}, nil
		}
		return nil, errUserNotFound
	}
	runAsLookPath = func(name string) (string, error) {
		if name == "su" {
			return "/bin/su", nil
		}
		return "", exec.ErrNotFound
	}
	withRunAsConfig(t, "www")

	cmd := BuildUserCmd(context.Background(), "python3", "/tmp/my script.py")
	if len(cmd.Args) != 6 {
		t.Fatalf("su 兜底参数数量不符: %v", cmd.Args)
	}
	if got, want := strings.Join(cmd.Args[:5], " "), "su -s /bin/sh www -c"; got != want {
		t.Fatalf("su 兜底前缀不符:\n got: %s\nwant: %s", got, want)
	}
	// 最后一个参数为整段 sh 脚本：命令名保持原样，含空格的参数单引号转义
	if got, want := cmd.Args[5], `python3 '/tmp/my script.py'`; got != want {
		t.Fatalf("su 兜底脚本不符:\n got: %s\nwant: %s", got, want)
	}
}

func TestShellQuoteEscapesSingleQuote(t *testing.T) {
	if got := shellQuote("it's"); got != `'it'\''s'` {
		t.Fatalf("单引号转义不符: %s", got)
	}
	if got := shellQuote("plain"); got != "'plain'" {
		t.Fatalf("普通引号包装不符: %s", got)
	}
}

// chownCall 记录一次 ChownToWebUser 触发的 chown 调用
type chownCall struct {
	path string
	uid  int
	gid  int
}

func TestResolveRunAsCapturesUIDGID(t *testing.T) {
	enableRunAsForTest(t, "1000", "1001")
	d := resolveRunAs()
	if !d.enabled || d.uid != 1000 || d.gid != 1001 {
		t.Fatalf("应启用降权并解析 uid/gid: %+v", d)
	}

	// uid/gid 解析失败（如 userStub 空值）时降权仍生效，但 uid/gid 标记为 -1
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) {
		if name == "www" {
			return &userStub{}, nil
		}
		return nil, errUserNotFound
	}
	runAsLookPath = func(name string) (string, error) {
		if name == "runuser" {
			return "/usr/sbin/runuser", nil
		}
		return "", exec.ErrNotFound
	}
	withRunAsConfig(t, "www")
	d = resolveRunAs()
	if !d.enabled || d.uid != -1 || d.gid != -1 {
		t.Fatalf("uid/gid 解析失败时降权应仍生效且 uid/gid 为 -1: %+v", d)
	}
}

func TestChownToWebUser(t *testing.T) {
	// 未启用降权 → 不触发 chown
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) { return nil, errUserNotFound }
	withRunAsConfig(t, "")
	var calls []chownCall
	runAsChown = func(path string, uid, gid int) error {
		calls = append(calls, chownCall{path, uid, gid})
		return nil
	}
	ChownToWebUser("/tmp/a", "/tmp/b")
	if len(calls) != 0 {
		t.Fatalf("未启用降权时不应触发 chown: %+v", calls)
	}

	// 启用降权且 uid/gid 有效 → 按目标用户属主修复每个路径
	resetRunAs(t)
	enableRunAsForTest(t, "1000", "1001")
	calls = nil
	runAsChown = func(path string, uid, gid int) error {
		calls = append(calls, chownCall{path, uid, gid})
		return nil
	}
	ChownToWebUser("/tmp/a", "/tmp/b")
	if len(calls) != 2 {
		t.Fatalf("启用降权时应触发 2 次 chown: %+v", calls)
	}
	for i, want := range []string{"/tmp/a", "/tmp/b"} {
		if calls[i].path != want || calls[i].uid != 1000 || calls[i].gid != 1001 {
			t.Fatalf("chown 调用 #%d 不符: %+v", i, calls[i])
		}
	}

	// 启用降权但 uid/gid 解析失败 → 跳过 chown
	resetRunAs(t)
	enableRunAsForTest(t, "", "")
	calls = nil
	runAsChown = func(path string, uid, gid int) error {
		calls = append(calls, chownCall{path, uid, gid})
		return nil
	}
	ChownToWebUser("/tmp/a")
	if len(calls) != 0 {
		t.Fatalf("uid/gid 无效时不应触发 chown: %+v", calls)
	}
}

func TestBuildDetachedUserCmdRunuserWrap(t *testing.T) {
	enableRunAsForTest(t, "1000", "1001")

	cmd := BuildDetachedUserCmd("php", "artisan", "queue:work")
	got := strings.Join(cmd.Args, " ")
	want := "runuser -u www -- php artisan queue:work"
	if got != want {
		t.Fatalf("脱离 ctx 的降权包装不符:\n got: %s\nwant: %s", got, want)
	}
}

func TestBuildDetachedUserCmdPlainWhenDisabled(t *testing.T) {
	resetRunAs(t)
	asLinuxRoot()
	runAsLookup = func(name string) (*userStub, error) { return nil, errUserNotFound }
	withRunAsConfig(t, "")

	cmd := BuildDetachedUserCmd("php", "-v")
	joined := strings.Join(cmd.Args, " ")
	if strings.Contains(joined, "runuser") || strings.Contains(joined, "su") {
		t.Fatalf("未启用降权时不应包装 runuser/su: %v", cmd.Args)
	}
	if joined != "php -v" {
		t.Fatalf("命令参数应保持原样: %v", cmd.Args)
	}
}

// TestFileHandlersChownCreatedPaths 验证 file.write / file.mkdir / file.copy
// 在 root 运行（降权启用）时对新建路径触发属主修复，且不改动既有目录属主
func TestFileHandlersChownCreatedPaths(t *testing.T) {
	enableRunAsForTest(t, "1000", "1001")
	var calls []chownCall
	runAsChown = func(path string, uid, gid int) error {
		calls = append(calls, chownCall{path, uid, gid})
		return nil
	}

	ctx := context.Background()

	// file.write：写入即触发 chown
	writePath := filepath.Join(t.TempDir(), "laravel.log")
	if _, err := (&FileWriteHandler{}).Execute(ctx, map[string]interface{}{
		"path": writePath, "content": "hello",
	}); err != nil {
		t.Fatalf("file.write 失败: %v", err)
	}
	if len(calls) != 1 || calls[0].path != writePath || calls[0].uid != 1000 || calls[0].gid != 1001 {
		t.Fatalf("file.write 属主修复不符: %+v", calls)
	}

	// file.copy：目标文件触发 chown
	calls = nil
	copyDst := filepath.Join(t.TempDir(), "copied.log")
	if _, err := (&FileCopyHandler{}).Execute(ctx, map[string]interface{}{
		"src": writePath, "dst": copyDst,
	}); err != nil {
		t.Fatalf("file.copy 失败: %v", err)
	}
	if len(calls) != 1 || calls[0].path != copyDst {
		t.Fatalf("file.copy 属主修复不符: %+v", calls)
	}

	// file.mkdir：仅对新创建的目录链触发 chown，已存在的父目录不改动
	calls = nil
	base := t.TempDir()
	nested := filepath.Join(base, "new1", "new2")
	if _, err := (&FileMkdirHandler{}).Execute(ctx, map[string]interface{}{"path": nested}); err != nil {
		t.Fatalf("file.mkdir 失败: %v", err)
	}
	if len(calls) != 2 {
		t.Fatalf("file.mkdir 应仅对新目录触发 chown: %+v", calls)
	}
	// 修复顺序为自浅至深（先父后子）；父目录 base 不应在列
	if calls[0].path != filepath.Join(base, "new1") || calls[1].path != nested {
		t.Fatalf("file.mkdir 属主修复路径/顺序不符: %+v", calls)
	}
	for _, c := range calls {
		if c.path == base {
			t.Fatalf("不应改动已存在的父目录属主: %+v", calls)
		}
	}
}
