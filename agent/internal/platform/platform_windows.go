//go:build windows

// Package platform holds what only exists on Windows: the console of a GUI
// process, the single-instance mutex and the start at logon.
package platform

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"strings"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

const (
	mutexName    = `Local\ChronikAgent`
	runKey       = `Software\Microsoft\Windows\CurrentVersion\Run`
	runValue     = "Chronik"
	imageName    = "chronik-agent.exe"
	attachParent = ^uintptr(0) // ATTACH_PARENT_PROCESS
	stopWaitMS   = 5000
)

var procAttachConsole = windows.NewLazySystemDLL("kernel32.dll").NewProc("AttachConsole")

// AttachConsole gives this GUI-subsystem process the console of the .bat that
// started it. The agent itself runs without any window.
func AttachConsole() {
	if ok, _, _ := procAttachConsole.Call(attachParent); ok == 0 {
		return
	}
	name, err := windows.UTF16PtrFromString("CONOUT$")
	if err != nil {
		return
	}
	handle, err := windows.CreateFile(name, windows.GENERIC_READ|windows.GENERIC_WRITE,
		windows.FILE_SHARE_READ|windows.FILE_SHARE_WRITE, nil, windows.OPEN_EXISTING, 0, 0)
	if err != nil {
		return
	}
	out := os.NewFile(uintptr(handle), "CONOUT$")
	os.Stdout, os.Stderr = out, out
}

// SingleInstance reports whether this process is the only running agent. The
// mutex is held until the process exits.
func SingleInstance() (bool, error) {
	name, err := windows.UTF16PtrFromString(mutexName)
	if err != nil {
		return false, err
	}
	if _, err := windows.CreateMutex(nil, false, name); err != nil {
		if errors.Is(err, windows.ERROR_ALREADY_EXISTS) {
			return false, nil
		}
		return false, fmt.Errorf("CreateMutex: %w", err)
	}
	return true, nil
}

// EnableAutostart starts exe at logon, for this Windows user only.
func EnableAutostart(exe string) error {
	key, _, err := registry.CreateKey(registry.CURRENT_USER, runKey, registry.SET_VALUE)
	if err != nil {
		return fmt.Errorf("autostart: %w", err)
	}
	defer key.Close()
	if err := key.SetStringValue(runValue, `"`+exe+`" run`); err != nil {
		return fmt.Errorf("autostart: %w", err)
	}
	return nil
}

// DisableAutostart removes the logon entry. A missing entry is fine.
func DisableAutostart() error {
	key, err := registry.OpenKey(registry.CURRENT_USER, runKey, registry.SET_VALUE)
	if err != nil {
		return fmt.Errorf("autostart: %w", err)
	}
	defer key.Close()
	if err := key.DeleteValue(runValue); err != nil && !errors.Is(err, registry.ErrNotExist) {
		return fmt.Errorf("autostart: %w", err)
	}
	return nil
}

// StopOthers ends every other agent of this user and waits for them. Only the
// span still open is lost, at most one minute of activity.
func StopOthers() error {
	snapshot, err := windows.CreateToolhelp32Snapshot(windows.TH32CS_SNAPPROCESS, 0)
	if err != nil {
		return fmt.Errorf("stop: %w", err)
	}
	defer windows.CloseHandle(snapshot)
	self := uint32(os.Getpid())
	entry := windows.ProcessEntry32{Size: uint32(unsafe.Sizeof(windows.ProcessEntry32{}))}
	for err = windows.Process32First(snapshot, &entry); err == nil; err = windows.Process32Next(snapshot, &entry) {
		if entry.ProcessID != self && strings.EqualFold(windows.UTF16ToString(entry.ExeFile[:]), imageName) {
			if err := terminate(entry.ProcessID); err != nil {
				return err
			}
		}
	}
	if !errors.Is(err, windows.ERROR_NO_MORE_FILES) {
		return fmt.Errorf("stop: %w", err)
	}
	return nil
}

func terminate(pid uint32) error {
	process, err := windows.OpenProcess(windows.PROCESS_TERMINATE|windows.SYNCHRONIZE, false, pid)
	if err != nil {
		return fmt.Errorf("stop: %w", err)
	}
	defer windows.CloseHandle(process)
	if err := windows.TerminateProcess(process, 1); err != nil {
		return fmt.Errorf("stop: %w", err)
	}
	_, err = windows.WaitForSingleObject(process, stopWaitMS)
	return err
}

// StartDetached launches a process that outlives this one, without a window.
func StartDetached(exe string, args ...string) error {
	cmd := exec.Command(exe, args...)
	cmd.SysProcAttr = &syscall.SysProcAttr{
		CreationFlags: windows.DETACHED_PROCESS | windows.CREATE_NEW_PROCESS_GROUP,
	}
	if err := cmd.Start(); err != nil {
		return fmt.Errorf("start: %w", err)
	}
	return cmd.Process.Release()
}
