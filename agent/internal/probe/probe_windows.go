//go:build windows

package probe

import (
	"fmt"
	"strings"
	"syscall"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
)

var (
	user32   = windows.NewLazySystemDLL("user32.dll")
	kernel32 = windows.NewLazySystemDLL("kernel32.dll")
	shell32  = windows.NewLazySystemDLL("shell32.dll")
	ole32    = windows.NewLazySystemDLL("ole32.dll")
	wtsapi32 = windows.NewLazySystemDLL("wtsapi32.dll")

	procGetLastInputInfo            = user32.NewProc("GetLastInputInfo")
	procGetWindowTextW              = user32.NewProc("GetWindowTextW")
	procEnumChildWindows            = user32.NewProc("EnumChildWindows")
	procGetSystemMetrics            = user32.NewProc("GetSystemMetrics")
	procGetTickCount                = kernel32.NewProc("GetTickCount")
	procSHGetPropertyStoreForWindow = shell32.NewProc("SHGetPropertyStoreForWindow")
	procPropVariantClear            = ole32.NewProc("PropVariantClear")
	procWTSQuerySessionInformationW = wtsapi32.NewProc("WTSQuerySessionInformationW")
	procWTSFreeMemory               = wtsapi32.NewProc("WTSFreeMemory")
	iidIPropertyStore               = windows.GUID{Data1: 0x886d8eeb, Data2: 0x8cf2, Data3: 0x4446, Data4: [8]byte{0x8d, 0x02, 0xcd, 0xba, 0x1d, 0xbd, 0xcf, 0x99}}
	pkeyAppUserModelID              = propertyKey{fmtid: windows.GUID{Data1: 0x9f4c2855, Data2: 0x9f79, Data3: 0x4b39, Data4: [8]byte{0xa8, 0xd0, 0xe1, 0xd4, 0x2d, 0xe1, 0xd5, 0xf3}}, pid: 5}
	enumChildCallback               = windows.NewCallback(enumChild)
)

const (
	smRemoteSession   = 0x1000
	wtsCurrentSession = 0xFFFFFFFF
	wtsSessionInfoEx  = 25
	wtsFlagUnlock     = 1
	wtsFlagLock       = 0
	vtLPWSTR          = 31
	idxGetValue       = 5
	idxRelease        = 2
)

type lastInputInfo struct {
	size uint32
	time uint32
}

type propertyKey struct {
	fmtid windows.GUID
	pid   uint32
}

// propVariant matches PROPVARIANT on 64-bit Windows for string values.
type propVariant struct {
	vt       uint16
	_        [3]uint16
	val      *uint16
	reserved uintptr
}

type comObject struct {
	vtbl *[8]uintptr
}

// wtsInfoEx is the head of WTSINFOEXW, level 1: its union is 8-byte aligned.
type wtsInfoEx struct {
	level        uint32
	_            uint32
	sessionID    uint32
	sessionState uint32
	sessionFlags int32
}

type windowsProbe struct {
	profileNames []string
}

// New initialises COM for the process. Call it once, from a locked OS thread.
func New(opts Options) (Probe, error) {
	if err := windows.CoInitializeEx(0, windows.COINIT_MULTITHREADED); err != nil {
		if errno, ok := err.(syscall.Errno); !ok || errno != 1 { // S_FALSE: already initialised
			return nil, fmt.Errorf("CoInitializeEx: %w", err)
		}
	}
	return &windowsProbe{profileNames: opts.ProfileNames}, nil
}

func (p *windowsProbe) Read() (Sample, error) {
	s := Sample{At: time.Now()}

	info := lastInputInfo{size: uint32(unsafe.Sizeof(lastInputInfo{}))}
	if ok, _, err := procGetLastInputInfo.Call(uintptr(unsafe.Pointer(&info))); ok == 0 {
		return s, fmt.Errorf("GetLastInputInfo: %w", err)
	}
	tick, _, _ := procGetTickCount.Call()
	s.InputTick = info.time
	s.InputAge = time.Duration(uint32(tick)-info.time) * time.Millisecond

	remote, _, _ := procGetSystemMetrics.Call(smRemoteSession)
	s.Remote = remote != 0

	state, locked, err := sessionState()
	if err != nil {
		s.ProbeWarnings = append(s.ProbeWarnings, err.Error())
	}
	s.SessionState, s.Locked = state, locked

	hwnd := windows.GetForegroundWindow()
	if hwnd == 0 {
		return s, nil
	}
	app, err := foregroundApp(hwnd)
	if err != nil {
		s.ProbeWarnings = append(s.ProbeWarnings, err.Error())
	}
	s.App = app

	aumid, err := windowAUMID(hwnd)
	if err != nil {
		s.ProbeWarnings = append(s.ProbeWarnings, err.Error())
	}
	s.AUMID = aumid
	s.TitleProfile = titleProfile(hwnd, p.profileNames)
	return s, nil
}

func sessionState() (string, bool, error) {
	var buf *wtsInfoEx
	var size uint32
	ok, _, err := procWTSQuerySessionInformationW.Call(0, wtsCurrentSession, wtsSessionInfoEx,
		uintptr(unsafe.Pointer(&buf)), uintptr(unsafe.Pointer(&size)))
	if ok == 0 {
		return "", false, fmt.Errorf("WTSQuerySessionInformation: %w", err)
	}
	defer procWTSFreeMemory.Call(uintptr(unsafe.Pointer(buf)))
	if buf.level != 1 {
		return "", false, fmt.Errorf("WTSINFOEX level %d", buf.level)
	}
	return connectState(buf.sessionState), buf.sessionFlags == wtsFlagLock, nil
}

func connectState(v uint32) string {
	names := []string{"active", "connected", "connect_query", "shadow", "disconnected", "idle", "listen", "reset", "down", "init"}
	if int(v) < len(names) {
		return names[v]
	}
	return fmt.Sprintf("state_%d", v)
}

func processName(pid uint32) (string, error) {
	h, err := windows.OpenProcess(windows.PROCESS_QUERY_LIMITED_INFORMATION, false, pid)
	if err != nil {
		return "", fmt.Errorf("OpenProcess: %w", err)
	}
	defer windows.CloseHandle(h)
	buf := make([]uint16, windows.MAX_LONG_PATH)
	size := uint32(len(buf))
	if err := windows.QueryFullProcessImageName(h, 0, &buf[0], &size); err != nil {
		return "", fmt.Errorf("QueryFullProcessImageName: %w", err)
	}
	path := windows.UTF16ToString(buf[:size])
	return strings.ToLower(path[strings.LastIndexByte(path, '\\')+1:]), nil
}

func foregroundApp(hwnd windows.HWND) (string, error) {
	var pid uint32
	if _, err := windows.GetWindowThreadProcessId(hwnd, &pid); err != nil {
		return "", fmt.Errorf("GetWindowThreadProcessId: %w", err)
	}
	name, err := processName(pid)
	if err != nil || name != "applicationframehost.exe" {
		return name, err
	}
	// UWP apps sit in a child window owned by their real process.
	search := childSearch{hostPID: pid}
	procEnumChildWindows.Call(uintptr(hwnd), enumChildCallback, uintptr(unsafe.Pointer(&search)))
	if search.childPID == 0 {
		return name, nil
	}
	return processName(search.childPID)
}

type childSearch struct {
	hostPID  uint32
	childPID uint32
}

func enumChild(hwnd windows.HWND, search *childSearch) uintptr {
	var pid uint32
	if _, err := windows.GetWindowThreadProcessId(hwnd, &pid); err == nil && pid != search.hostPID {
		search.childPID = pid
		return 0
	}
	return 1
}

func windowAUMID(hwnd windows.HWND) (string, error) {
	var store *comObject
	hr, _, _ := procSHGetPropertyStoreForWindow.Call(uintptr(hwnd),
		uintptr(unsafe.Pointer(&iidIPropertyStore)), uintptr(unsafe.Pointer(&store)))
	if int32(hr) < 0 {
		return "", fmt.Errorf("SHGetPropertyStoreForWindow: 0x%08x", uint32(hr))
	}
	defer syscall.SyscallN(store.vtbl[idxRelease], uintptr(unsafe.Pointer(store)))

	var value propVariant
	r, _, _ := syscall.SyscallN(store.vtbl[idxGetValue], uintptr(unsafe.Pointer(store)),
		uintptr(unsafe.Pointer(&pkeyAppUserModelID)), uintptr(unsafe.Pointer(&value)))
	if int32(r) < 0 {
		return "", fmt.Errorf("IPropertyStore.GetValue: 0x%08x", uint32(r))
	}
	defer procPropVariantClear.Call(uintptr(unsafe.Pointer(&value)))
	if value.vt != vtLPWSTR || value.val == nil {
		return "", nil
	}
	return windows.UTF16PtrToString(value.val), nil
}

// titleProfile reads the title only to compare its suffix, and never returns it.
func titleProfile(hwnd windows.HWND, names []string) string {
	if len(names) == 0 {
		return ""
	}
	buf := make([]uint16, 512)
	n, _, _ := procGetWindowTextW.Call(uintptr(hwnd), uintptr(unsafe.Pointer(&buf[0])), uintptr(len(buf)))
	title := windows.UTF16ToString(buf[:n])
	for _, name := range names {
		if strings.HasSuffix(title, " - "+name) {
			return name
		}
	}
	return ""
}
