// internal/api/exec_stream.go
package api

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/google/uuid"
	"golang.org/x/text/encoding/simplifiedchinese"
	"golang.org/x/text/transform"

	"cmspro-local-service/internal/task"
)

// ExecStream 命令流式执行（SSE），供后台命令终端实时回显。
// POST /api/exec/stream  body: {app_id, shell, script, command, timeout}
//   - Windows: script 为完整 bat 内容（PHP 端已组装 cd /d 前缀），写入临时 bat 经 cmd 执行
//   - Linux:   command 经 sh -c 执行
//
// 输出（stdout+stderr 合并）逐行 GBK→UTF-8（Windows）后以 SSE data 事件推送：
//
//	data: {"type":"line","text":"..."}      每行输出
//	data: {"type":"done","exit_code":N}     进程结束
//	data: {"type":"error","text":"..."}     执行异常
//
// 客户端断开或超时自动终止进程。
func (h *Handlers) ExecStream(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeError(w, 405, "仅支持 POST 请求")
		return
	}
	flusher, ok := w.(http.Flusher)
	if !ok {
		writeError(w, 500, "当前连接不支持流式响应")
		return
	}

	var req struct {
		AppID   string `json:"app_id"`
		Shell   string `json:"shell"`
		Script  string `json:"script"`
		Command string `json:"command"`
		Timeout int    `json:"timeout"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		writeError(w, 400, "请求参数解析失败: "+err.Error())
		return
	}
	if runtime.GOOS == "windows" && req.Script == "" {
		writeError(w, 422, "缺少 script 参数")
		return
	}
	if runtime.GOOS != "windows" && req.Command == "" {
		writeError(w, 422, "缺少 command 参数")
		return
	}
	timeoutSec := 30
	if req.Timeout > 0 {
		timeoutSec = req.Timeout
	}

	// SSE 响应头（必须在首次写响应前设置）
	w.Header().Set("Content-Type", "text/event-stream")
	w.Header().Set("Cache-Control", "no-cache")
	w.Header().Set("Connection", "keep-alive")

	ctx, cancel := context.WithTimeout(r.Context(), time.Duration(timeoutSec)*time.Second)
	defer cancel()

	var cmd *exec.Cmd
	if runtime.GOOS == "windows" {
		batPath, err := writeStreamBat(req.Script)
		if err != nil {
			writeSSE(w, flusher, map[string]interface{}{"type": "error", "text": "写入临时脚本失败: " + err.Error()})
			return
		}
		defer os.Remove(batPath)
		cmd = exec.CommandContext(ctx, "cmd", "/C", batPath)
	} else {
		// Linux 以 root 运行时降权到 Web 用户执行，避免终端产物属主为 root
		cmd = task.BuildShellCmd(ctx, req.Command)
	}

	// stdout/stderr 合并到同一管道，逐行读取（io.Pipe 返回读端、写端）
	pr, pw := io.Pipe()
	cmd.Stdout = pw
	cmd.Stderr = pw

	if err := cmd.Start(); err != nil {
		writeSSE(w, flusher, map[string]interface{}{"type": "error", "text": "命令启动失败: " + err.Error()})
		return
	}

	// 客户端断开（PHP 代理中断）→ 终止进程；超时 kill 由 CommandContext 处理
	clientCtx := r.Context()
	go func() {
		<-clientCtx.Done()
		_ = cmd.Process.Kill()
	}()

	isWindows := runtime.GOOS == "windows"
	scanDone := make(chan int, 1)
	go func() {
		scanner := bufio.NewScanner(pr)
		scanner.Buffer(make([]byte, 0, 64*1024), 1024*1024)
		for scanner.Scan() {
			writeSSE(w, flusher, map[string]interface{}{
				"type": "line",
				"text": decodeOutputLine(isWindows, scanner.Bytes()),
			})
		}
		scanDone <- 0
	}()

	waitErr := cmd.Wait()
	pw.Close() // 关闭写端，读 goroutine 收到 EOF 退出
	<-scanDone

	exitCode := 0
	if waitErr != nil {
		var exitErr *exec.ExitError
		if errors.As(waitErr, &exitErr) {
			exitCode = exitErr.ExitCode()
		} else {
			// 超时或客户端断开被 kill，无法取退出码
			exitCode = -1
		}
	}
	writeSSE(w, flusher, map[string]interface{}{"type": "done", "exit_code": exitCode})
}

// writeSSE 写一条 SSE data 事件并立即推送
func writeSSE(w http.ResponseWriter, flusher http.Flusher, payload map[string]interface{}) {
	data, _ := json.Marshal(payload)
	fmt.Fprintf(w, "data: %s\n\n", data)
	flusher.Flush()
}

// writeStreamBat 写临时 bat：复用 system.script 的内容清理规则
// （移除 chcp 65001 行避免与 GBK 转码冲突、统一 CRLF、逐字符转 GBK）
func writeStreamBat(script string) (string, error) {
	cleaned := regexp.MustCompile(`(?im)^chcp\s+65001[^\n]*\n?`).ReplaceAllString(script, "")
	cleaned = strings.ReplaceAll(cleaned, "\r\n", "\n")
	cleaned = strings.ReplaceAll(cleaned, "\n", "\r\n")
	batPath := filepath.Join(os.TempDir(), "cmspro_stream_"+uuid.New().String()+".bat")
	if err := os.WriteFile(batPath, gbkEncodeBytes(cleaned), 0o700); err != nil {
		return "", err
	}
	return batPath, nil
}

// decodeOutputLine 单行编码转换：Windows 输出为 GBK，转 UTF-8；转换失败原样返回
func decodeOutputLine(isWindows bool, line []byte) string {
	if !isWindows || utf8.Valid(line) {
		return string(line)
	}
	decoded, err := io.ReadAll(transform.NewReader(bytes.NewReader(line), simplifiedchinese.GBK.NewDecoder()))
	if err != nil {
		return string(line)
	}
	return string(decoded)
}

// gbkEncodeBytes 逐字符 UTF-8 转 GBK 字节，无法转换的字符替换为 '?'
func gbkEncodeBytes(src string) []byte {
	encoder := simplifiedchinese.GBK.NewEncoder()
	var result bytes.Buffer
	for _, r := range src {
		b, err := encoder.Bytes([]byte(string(r)))
		if err != nil || len(b) == 0 {
			result.WriteByte('?')
		} else {
			result.Write(b)
		}
	}
	return result.Bytes()
}
