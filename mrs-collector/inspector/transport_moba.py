"""MobaXterm 연동 방식 (Windows 전용).

MobaXterm 이 시리얼 포트를 그대로 잡고 있고, 이 프로그램은 '리모컨' 역할만 한다.
  · 보내기 : 선택한 MobaXterm 창을 앞으로 가져와 명령어를 키보드 입력처럼 쳐 준다.
  · 읽기   : MobaXterm 이 기록하는 세션 로그 파일(실시간)의 새 내용을 읽는다.
"""
import os
import sys
import time

IS_WINDOWS = sys.platform.startswith("win")

if IS_WINDOWS:
    import ctypes
    from ctypes import wintypes

    user32 = ctypes.WinDLL("user32", use_last_error=True)

    INPUT_KEYBOARD = 1
    KEYEVENTF_KEYUP = 0x0002
    KEYEVENTF_UNICODE = 0x0004
    VK_RETURN = 0x0D
    VK_CONTROL = 0x11
    VK_MENU = 0x12
    VK_C = 0x43
    SW_RESTORE = 9

    class MOUSEINPUT(ctypes.Structure):
        _fields_ = [("dx", wintypes.LONG), ("dy", wintypes.LONG),
                    ("mouseData", wintypes.DWORD), ("dwFlags", wintypes.DWORD),
                    ("time", wintypes.DWORD), ("dwExtraInfo", ctypes.c_size_t)]

    class KEYBDINPUT(ctypes.Structure):
        _fields_ = [("wVk", wintypes.WORD), ("wScan", wintypes.WORD),
                    ("dwFlags", wintypes.DWORD), ("time", wintypes.DWORD),
                    ("dwExtraInfo", ctypes.c_size_t)]

    class HARDWAREINPUT(ctypes.Structure):
        _fields_ = [("uMsg", wintypes.DWORD), ("wParamL", wintypes.WORD),
                    ("wParamH", wintypes.WORD)]

    class _INPUTUNION(ctypes.Union):
        _fields_ = [("mi", MOUSEINPUT), ("ki", KEYBDINPUT), ("hi", HARDWAREINPUT)]

    class INPUT(ctypes.Structure):
        _fields_ = [("type", wintypes.DWORD), ("u", _INPUTUNION)]

    user32.SendInput.argtypes = (wintypes.UINT, ctypes.POINTER(INPUT), ctypes.c_int)
    user32.SendInput.restype = wintypes.UINT

    def _key(vk=0, scan=0, flags=0):
        inp = INPUT()
        inp.type = INPUT_KEYBOARD
        inp.u.ki = KEYBDINPUT(vk, scan, flags, 0, 0)
        return inp

    def _send(*inputs):
        arr = (INPUT * len(inputs))(*inputs)
        user32.SendInput(len(inputs), arr, ctypes.sizeof(INPUT))


def list_moba_windows():
    """[(hwnd, 창 제목)] - 제목에 MobaXterm 이 들어간 보이는 창."""
    if not IS_WINDOWS:
        return []
    found = []
    EnumProc = ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)

    def cb(hwnd, _):
        if user32.IsWindowVisible(hwnd):
            n = user32.GetWindowTextLengthW(hwnd)
            if n:
                buf = ctypes.create_unicode_buffer(n + 1)
                user32.GetWindowTextW(hwnd, buf, n + 1)
                if "mobaxterm" in buf.value.lower():
                    found.append((hwnd, buf.value))
        return True

    user32.EnumWindows(EnumProc(cb), 0)
    return found


class MobaTransport:
    needs_probe = True          # 로그 파일에 프롬프트 줄이 늦게 기록될 수 있음
    strip_timestamps = True

    def __init__(self, window_title, log_dir, type_delay_ms=4, on_warning=None):
        if not IS_WINDOWS:
            raise RuntimeError("MobaXterm 연동은 Windows 에서만 사용할 수 있습니다.")
        self.window_title = window_title
        self.log_dir = log_dir
        self.delay = max(0, type_delay_ms) / 1000.0
        self.on_warning = on_warning
        self.hwnd = None
        self.log_file = None
        self._pos = 0
        self._pending = b""

    # ------------------------------------------------------------ 창 / 입력
    def _find_window(self):
        wins = list_moba_windows()
        for hwnd, title in wins:
            if title == self.window_title:
                return hwnd
        if len(wins) == 1:
            return wins[0][0]
        for hwnd, title in wins:                  # 제목 일부가 바뀐 경우
            if self.window_title and self.window_title.split(" - ")[0] in title:
                return hwnd
        return None

    def _focus(self):
        if not self.hwnd or not user32.IsWindow(self.hwnd):
            self.hwnd = self._find_window()
            if not self.hwnd:
                raise IOError("MobaXterm 창을 찾을 수 없습니다.")
        for attempt in range(40):
            if user32.GetForegroundWindow() == self.hwnd:
                return
            if user32.IsIconic(self.hwnd):
                user32.ShowWindow(self.hwnd, SW_RESTORE)
            # Alt 키를 한 번 눌러 주면 Windows 가 창 전환을 허용한다
            _send(_key(VK_MENU), _key(VK_MENU, flags=KEYEVENTF_KEYUP))
            user32.SetForegroundWindow(self.hwnd)
            time.sleep(0.15)
            if attempt == 5 and self.on_warning:
                self.on_warning("MobaXterm 창을 앞으로 가져오는 중... (다른 창을 클릭하지 마세요)")
        if user32.GetForegroundWindow() != self.hwnd:
            raise IOError("MobaXterm 창을 앞으로 가져오지 못했습니다. (다른 창에 글자가 들어가지 않도록 멈췄습니다)")

    def _type(self, text):
        """글자를 하나씩 보냄. 보내기 전마다 맨 앞 창이 고른 MobaXterm 창인지 확인 — 그사이 사용자가 다른 창을
        눌렀으면 다른 프로그램에 글자가 들어가지 않도록 MobaXterm 창을 다시 앞으로 가져오고, 안 되면 멈춘다.
        (2026-12-15 보안 점검: 키 입력은 MobaXterm 창에만)"""
        for ch in text:
            if user32.GetForegroundWindow() != self.hwnd:
                self._focus()
            code = ord(ch)
            _send(_key(scan=code, flags=KEYEVENTF_UNICODE),
                  _key(scan=code, flags=KEYEVENTF_UNICODE | KEYEVENTF_KEYUP))
            if self.delay:
                time.sleep(self.delay)

    def send_line(self, text):
        self._focus()
        self._type(text)
        if user32.GetForegroundWindow() != self.hwnd:
            self._focus()
        _send(_key(VK_RETURN), _key(VK_RETURN, flags=KEYEVENTF_KEYUP))

    def send_ctrl_c(self):
        self._focus()
        _send(_key(VK_CONTROL), _key(VK_C), _key(VK_C, flags=KEYEVENTF_KEYUP),
              _key(VK_CONTROL, flags=KEYEVENTF_KEYUP))

    # -------------------------------------------------------------- 로그 읽기
    def _snapshot(self):
        sizes = {}
        try:
            for name in os.listdir(self.log_dir):
                p = os.path.join(self.log_dir, name)
                if os.path.isfile(p):
                    sizes[p] = os.path.getsize(p)
        except OSError:
            pass
        return sizes

    def open(self):
        """창을 찾고, Enter 를 보내 지금 커지는 로그 파일을 찾아낸다."""
        if not self.log_dir or not os.path.isdir(self.log_dir):
            raise IOError("MobaXterm 로그 폴더가 지정되지 않았거나 없습니다.")
        self.hwnd = self._find_window()
        if not self.hwnd:
            raise IOError("MobaXterm 창을 찾을 수 없습니다. MobaXterm 을 실행하고 "
                          "[새로고침] 후 창을 선택해 주세요.")
        before = self._snapshot()
        for _ in range(3):
            self.send_line("")
            deadline = time.time() + 4
            while time.time() < deadline:
                time.sleep(0.3)
                after = self._snapshot()
                grown = [p for p, sz in after.items() if sz > before.get(p, -1)]
                if grown:
                    self.log_file = max(grown, key=os.path.getmtime)
                    self._pos = after[self.log_file]
                    return
        raise IOError("MobaXterm 로그 파일이 기록되지 않습니다.\n"
                      "MobaXterm 에서 '터미널 출력 로그 저장' 기능을 켜고, 그 폴더를 "
                      "이 프로그램의 'Moba 로그 폴더'로 지정해 주세요.\n"
                      "(시리얼 탭이 선택되어 있는지도 확인해 주세요)")

    def close(self):
        pass

    def read(self):
        if not self.log_file:
            return ""
        try:
            size = os.path.getsize(self.log_file)
            if size < self._pos:          # 로그가 새로 만들어짐
                self._pos = 0
            if size == self._pos:
                return ""
            with open(self.log_file, "rb") as f:
                f.seek(self._pos)
                data = f.read(size - self._pos)
            self._pos = size
        except OSError:
            return ""
        data = self._pending + data
        # UTF-8 글자가 중간에서 잘린 경우 다음 번으로 넘긴다
        cut = len(data)
        for i in range(1, 4):
            if len(data) >= i and (data[-i] & 0xC0) == 0xC0:
                if (data[-i] & 0xE0 == 0xC0 and i < 2) or (data[-i] & 0xF0 == 0xE0 and i < 3) \
                        or (data[-i] & 0xF8 == 0xF0 and i < 4):
                    cut = len(data) - i
                break
        self._pending = data[cut:]
        return data[:cut].decode("utf-8", errors="replace")
