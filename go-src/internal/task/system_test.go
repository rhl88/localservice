// internal/task/system_test.go
package task

import (
	"context"
	"strings"
	"testing"
)

func TestIsRootAllowedCommand(t *testing.T) {
	allowed := []string{
		"systemctl stop 'CmsProLocalService'",
		"systemctl restart 'CmsProLocalService'",
		"systemd-run --on-active=10 --timer-property=AccuracySec=1s --collect systemctl start CmsProLocalService",
		"SC stop \"CmsProLocalService\"",                   // 大小写不敏感
		"  systemctl status CmsProLocalService --no-pager", // 前导空白
		"net start \"CmsProLocalService\"",
	}
	for _, c := range allowed {
		if !isRootAllowedCommand(c) {
			t.Fatalf("白名单命令应放行: %s", c)
		}
	}

	rejected := []string{
		"",
		"   ",
		"php artisan test",
		"rm -rf /",
		"sudo systemctl stop CmsProLocalService", // 经 sudo 绕过首词校验，拒绝
		"sh -c systemctl stop",
		"cat /etc/shadow",
	}
	for _, c := range rejected {
		if isRootAllowedCommand(c) {
			t.Fatalf("非白名单命令应拒绝: %s", c)
		}
	}
}

func TestSystemExecRootHandlerRejectsNonAllowlisted(t *testing.T) {
	h := &SystemExecRootHandler{}
	_, err := h.Execute(context.Background(), map[string]interface{}{
		"command": "php -r 'echo 1;'",
	})
	if err == nil {
		t.Fatalf("非白名单命令应被拒绝")
	}
	if !strings.Contains(err.Error(), "system.exec_root 仅允许") {
		t.Fatalf("错误信息应说明白名单约束: %v", err)
	}

	if _, err := h.Execute(context.Background(), map[string]interface{}{}); err == nil {
		t.Fatalf("缺少 command 参数应报错")
	}
}

// TestBuildRootShellCmdNotRunAsWrapped 验证特权通道不降权：
// 即使降权已启用（Linux root + www 存在 + runuser 可用），
// system.exec_root 的命令也必须保持服务身份（root）执行，不得包装 runuser/su
func TestBuildRootShellCmdNotRunAsWrapped(t *testing.T) {
	enableRunAsForTest(t, "1000", "1001")

	cmd, err := buildRootShellCmd(context.Background(), "systemctl restart 'CmsProLocalService'")
	if err != nil {
		t.Fatalf("白名单命令应放行: %v", err)
	}
	joined := strings.Join(cmd.Args, " ")
	if strings.Contains(joined, "runuser") || strings.Contains(joined, "su ") {
		t.Fatalf("特权命令不应降权包装: %v", cmd.Args)
	}
	if !strings.Contains(joined, "systemctl restart") {
		t.Fatalf("命令参数应保持原样: %v", cmd.Args)
	}
}
