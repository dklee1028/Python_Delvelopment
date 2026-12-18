"""윈도우에서 MRS 수집기를 사람처럼 써 보는 실제 시험 (2026-12-15).

사용자 지시: "파일이 정말 올라가는지 로컬 수집기 테스트를 해라 장비등록도 포함해서",
             "MRS수집기를 설치 하고 장비 등록하려고 하니 먹통에러가 난다".

진짜 마우스 누름·키보드 입력(SendInput)으로:
  프로그램 비밀번호 설정 → MRS 연결(엔지니어 로그인) → [관리]에서 고객·장비·컨트롤러 등록(비밀번호 확인 창 포함)
  → MobaXterm(시험용 가짜 창)으로 cDOT 평시 점검 → 미리보기 → MRS 자동 올림
  → [파일 등록]으로 AutoSupport·성능 아카이브·perfstat 담기 → MRS 자동 올림 → [수집한 로그] 목록
그리고 임시 MRS(tests/mrs/collector_site.php, SQLite)의 표를 열어 고객·장비 자동 등록과 로그·성능 자료가
정말 들어갔는지 확인한다. 창이 뜰 때마다 그 창이 맨 앞(입력 가능)인지 확인한다 — 뒤에 숨은 창 = '먹통'.
운영 서버는 건드리지 않는다.

    python tests/win_e2e.py            (윈도우 전용, php·pillow 필요)
화면 그림은 MRS_SHOT 폴더(없으면 임시 폴더)에 남기고, MRS_SHOT_PRINT=1 이면 base64 로 출력(CI 기록에서 꺼냄).
"""
import base64
import ctypes
import json
import os
import queue
import subprocess
import sys
import tempfile
import threading
import time
import traceback
from ctypes import wintypes

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
REPO = os.path.dirname(ROOT)
sys.path.insert(0, ROOT)
sys.path.insert(0, HERE)
assert sys.platform.startswith("win"), "윈도우 전용 시험입니다"
try:
    ctypes.windll.shcore.SetProcessDpiAwareness(1)
except Exception:
    pass

WORK = tempfile.mkdtemp(prefix="mrs_win_e2e_")
os.environ["MRS_COLLECTOR_HOME"] = os.path.join(WORK, "home")
SHOTS = os.environ.get("MRS_SHOT") or os.path.join(WORK, "shots")
os.makedirs(SHOTS, exist_ok=True)
CUST, DEV, NODE, IP = "윈도우시험고객", "fas-e2e", "fas-e2e-01", "10.9.9.11"
NODE2, IP2 = "fas-e2e-02", "10.9.9.12"

from PIL import ImageGrab  # noqa: E402
import tkinter as tk  # noqa: E402
from tkinter import font as tkfont  # noqa: E402

user32 = ctypes.WinDLL("user32", use_last_error=True)
RESULTS, FAILS, SHOT_LIST = [], [], []
T0 = time.time()


def log(msg):
    print(f"[{time.time() - T0:6.1f}s] {msg}", flush=True)


def check(name, cond, info=""):
    RESULTS.append((name, bool(cond)))
    if cond:
        log(f"ok   {name}")
    else:
        FAILS.append(name)
        log(f"FAIL {name}  {info}")
        shot("FAIL_" + str(len(FAILS)))
    return cond


def shot(name):
    p = os.path.join(SHOTS, f"{len(SHOT_LIST) + 1:02d}_{name}.png")
    try:
        img = ImageGrab.grab(all_screens=True)
        if img.width > 1400:
            img = img.resize((1400, int(img.height * 1400 / img.width)))
        img.save(p, optimize=True)
        SHOT_LIST.append(p)
    except Exception as e:
        log(f"그림 실패 {e}")


# ------------------------------------------------------------------ 윈도우 입력 (SendInput)
class MOUSEINPUT(ctypes.Structure):
    _fields_ = [("dx", wintypes.LONG), ("dy", wintypes.LONG), ("mouseData", wintypes.DWORD),
                ("dwFlags", wintypes.DWORD), ("time", wintypes.DWORD), ("dwExtraInfo", ctypes.c_size_t)]


class KEYBDINPUT(ctypes.Structure):
    _fields_ = [("wVk", wintypes.WORD), ("wScan", wintypes.WORD), ("dwFlags", wintypes.DWORD),
                ("time", wintypes.DWORD), ("dwExtraInfo", ctypes.c_size_t)]


class _U(ctypes.Union):
    _fields_ = [("mi", MOUSEINPUT), ("ki", KEYBDINPUT), ("pad", ctypes.c_byte * 32)]


class INPUT(ctypes.Structure):
    _fields_ = [("type", wintypes.DWORD), ("u", _U)]


def _send(*inputs):
    arr = (INPUT * len(inputs))(*inputs)
    user32.SendInput(len(inputs), arr, ctypes.sizeof(INPUT))


def _mouse(flags):
    i = INPUT()
    i.type = 0
    i.u.mi = MOUSEINPUT(0, 0, 0, flags, 0, 0)
    return i


def _key(vk=0, scan=0, flags=0):
    i = INPUT()
    i.type = 1
    i.u.ki = KEYBDINPUT(vk, scan, flags, 0, 0)
    return i


def click_xy(x, y):
    user32.SetCursorPos(int(x), int(y))
    time.sleep(0.08)
    _send(_mouse(0x0002))
    time.sleep(0.04)
    _send(_mouse(0x0004))
    time.sleep(0.25)


def type_text(s):
    for ch in s:
        _send(_key(0, ord(ch), 0x0004), _key(0, ord(ch), 0x0004 | 0x0002))
        time.sleep(0.015)
    time.sleep(0.2)


def press(vk):
    _send(_key(vk), _key(vk, 0, 0x0002))
    time.sleep(0.25)


def select_all():
    _send(_key(0x11), _key(0x41), _key(0x41, 0, 2), _key(0x11, 0, 2))
    time.sleep(0.1)


def window_text(h):
    n = user32.GetWindowTextLengthW(h)
    b = ctypes.create_unicode_buffer(n + 1)
    user32.GetWindowTextW(h, b, n + 1)
    return b.value


def fg():
    h = user32.GetForegroundWindow()
    return h, window_text(h)


def my_windows():
    """이 프로그램(시험 프로세스)의 보이는 창 [(hwnd, 제목, 클래스)]"""
    out, pid = [], os.getpid()
    Proc = ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)

    def cb(h, _):
        p = wintypes.DWORD()
        user32.GetWindowThreadProcessId(h, ctypes.byref(p))
        if p.value == pid and user32.IsWindowVisible(h):
            c = ctypes.create_unicode_buffer(64)
            user32.GetClassNameW(h, c, 64)
            out.append((h, window_text(h), c.value))
        return True
    user32.EnumWindows(Proc(cb), 0)
    return out


# ------------------------------------------------------------------ 화면 안을 들여다보기 (Tk 쪽에서 돎)
ACTIONS = queue.Queue()
STATE = {"app": None, "root": None}


def _probe(root):
    try:
        while True:
            fn, ev, out = ACTIONS.get_nowait()
            try:
                out.append(fn())
            except Exception as e:      # 시험 쪽 실수도 결과로 돌려줌
                out.append(e)
            ev.set()
    except queue.Empty:
        pass
    root.after(100, _probe, root)


class ProbeTk(tk.Tk):
    def __init__(self, *a, **k):
        super().__init__(*a, **k)
        STATE["root"] = self
        self.after(100, _probe, self)


def tk_do(fn, timeout=15):
    """Tk 쪽에서 fn() 실행. 정해진 시간 안에 안 돌면 화면이 멈춘 것(먹통)."""
    ev, out = threading.Event(), []
    ACTIONS.put((fn, ev, out))
    if not ev.wait(timeout):
        raise TimeoutError("화면이 응답하지 않음 (먹통)")
    if isinstance(out[0], Exception):
        raise out[0]
    return out[0]


def toplevels():
    def f():                    # 창 안에서 연 창(관리 창의 고객사 추가·비밀번호 확인 등)까지
        out, stack = [], [STATE["root"]]
        while stack:
            w = stack.pop()
            for c in w.winfo_children():
                if isinstance(c, tk.Toplevel) and c.winfo_exists():
                    out.append(c)
                stack.append(c)
        return out
    return tk_do(f)


def wait_top(cls_name, timeout=30):
    end = time.time() + timeout
    while time.time() < end:
        for w in toplevels():
            if type(w).__name__ == cls_name and tk_do(lambda w=w: w.winfo_viewable()):
                time.sleep(0.5)
                return w
        time.sleep(0.2)
    return None


def wait_gone(w, timeout=20):
    end = time.time() + timeout
    while time.time() < end:
        if not tk_do(lambda: bool(w.winfo_exists())):
            return True
        time.sleep(0.2)
    return False


def click(widget_fn):
    """위젯 가운데를 진짜 마우스로 누름"""
    x, y, w, h = tk_do(lambda: (lambda wd: (wd.winfo_rootx(), wd.winfo_rooty(), wd.winfo_width(), wd.winfo_height()))(widget_fn()))
    click_xy(x + w // 2, y + h // 2)


def click_text(parent, text, cls=("TButton", "Button")):
    def find():
        stack = [parent]
        while stack:
            w = stack.pop(0)
            try:
                if w.winfo_class() in cls and str(w.cget("text")) == text and w.winfo_ismapped():
                    return w
            except tk.TclError:
                pass
            stack.extend(w.winfo_children())
        raise LookupError(f"'{text}' 버튼 없음")
    click(find)


def entries(parent):
    def f():
        out, stack = [], [parent]
        while stack:
            w = stack.pop(0)
            if w.winfo_class() == "TEntry" and w.winfo_ismapped():
                out.append(w)
            stack.extend(w.winfo_children())
        return out
    return tk_do(f)


def type_into(widget, text):
    click(lambda: widget)
    select_all()
    type_text(text)


def front_is(w, what):
    """창이 맨 앞에 떠서 바로 입력할 수 있는지 (뒤에 숨으면 '먹통'처럼 보임)"""
    if w is None:
        return check(f"{what}: 창이 맨 앞에 떠서 바로 입력 가능", False, "창이 없음")
    time.sleep(0.6)
    title = tk_do(lambda: w.title())
    h, t = fg()
    return check(f"{what}: 창이 맨 앞에 떠서 바로 입력 가능", t == title, f"맨 앞 창='{t}', 기대='{title}'")


def wait_native(title_part="", timeout=20):
    end = time.time() + timeout
    while time.time() < end:
        for h, t, c in my_windows():
            if c == "#32770" and title_part in t:
                return h, t
        time.sleep(0.2)
    return None, None


def wait_until(fn, timeout, what):
    end = time.time() + timeout
    v = None
    while time.time() < end:
        try:
            v = fn()
            if v:
                return v
        except Exception as e:
            v = e
        time.sleep(0.5)
    log(f"기다림 시간 초과: {what} ({v})")
    return v


class LOGFONTW(ctypes.Structure):
    _fields_ = [("lfHeight", wintypes.LONG), ("lfWidth", wintypes.LONG), ("lfEscapement", wintypes.LONG),
                ("lfOrientation", wintypes.LONG), ("lfWeight", wintypes.LONG), ("lfItalic", wintypes.BYTE),
                ("lfUnderline", wintypes.BYTE), ("lfStrikeOut", wintypes.BYTE), ("lfCharSet", wintypes.BYTE),
                ("lfOutPrecision", wintypes.BYTE), ("lfClipPrecision", wintypes.BYTE), ("lfQuality", wintypes.BYTE),
                ("lfPitchAndFamily", wintypes.BYTE), ("lfFaceName", wintypes.WCHAR * 32)]


def ime_face():
    """지금 입력 칸의 한글 입력기 조합 글꼴 이름 (Tk 쪽 스레드에서 불러야 함)"""
    imm = ctypes.WinDLL("imm32")
    imm.ImmGetContext.restype = wintypes.HANDLE
    imm.ImmGetContext.argtypes = [wintypes.HWND]
    imm.ImmGetCompositionFontW.argtypes = [wintypes.HANDLE, ctypes.POINTER(LOGFONTW)]
    imm.ImmReleaseContext.argtypes = [wintypes.HWND, wintypes.HANDLE]
    user32.GetFocus.restype = wintypes.HWND
    h = user32.GetFocus()
    himc = imm.ImmGetContext(h)
    if not himc:
        return f"입력기 없음(hwnd={h})"
    lf = LOGFONTW()
    ok = imm.ImmGetCompositionFontW(himc, ctypes.byref(lf))
    imm.ImmReleaseContext(h, himc)
    return lf.lfFaceName if ok else "조합 글꼴 없음"


def lbl(widget_name):
    return tk_do(lambda: str(getattr(STATE["app"], widget_name).cget("text")))


# ------------------------------------------------------------------ 시험 순서 (별도 스레드)
def scenario(site, moba_dir, files):
    try:
        # 1) 처음 실행: 시작 비밀번호 없이 바로 메인 화면 (2026-12-16 사용자: "아이디와 패스워드 관리는 없는 것이 나을 듯")
        app = wait_until(lambda: STATE["app"], 40, "메인 화면")
        check("처음 실행: 비밀번호 묻지 않고 바로 메인 화면", app is not None and not any(
            w.__class__.__name__ in ("MasterLoginDialog", "PasswordPrompt") for w in toplevels()))
        time.sleep(1.5)
        shot("main_first")

        # 2) MRS 연결 (엔지니어 아이디로 한 번 로그인 → 수집기 열쇠)
        root = STATE["root"]
        x, y, w, h = tk_do(lambda: (root.winfo_rootx(), root.winfo_rooty(), root.winfo_width(), root.winfo_height()))
        check("메인 창 아래쪽 단추가 화면 안(작업 표시줄에 안 가림)", y + h <= user32.GetSystemMetrics(1) - 40, (x, y, w, h))
        click_text(root, "MRS 연결")
        m = wait_top("MrsDialog")
        check("[MRS 연결] 창 열림", m is not None)
        front_is(m, "MRS 연결")
        es = entries(m)
        type_into(es[0], site["base"])
        type_into(es[1], site["user"])
        type_into(es[2], site["pw"])
        shot("mrs_connect")
        click_text(m, "연결")
        h, t = wait_native("MRS 연결", 40)
        check("MRS 로그인 성공 안내", h is not None)
        shot("mrs_connected")
        if h:
            check("MRS 연결 안내 창이 맨 앞", fg()[0] == h, fg()[1])
            user32.SetForegroundWindow(h)
            press(0x0D)
        wait_gone(m)
        ok = wait_until(lambda: "MRS 연결됨" in lbl("lbl_mrs") and "MRS등록고객" in tk_do(lambda: list(app.cb_customer["values"])), 60,
                        "MRS 목록")
        check("MRS 연결됨 + MRS 고객 목록 받아 옴", ok is True, lbl("lbl_mrs"))
        # 2026-12-16: 정 담당 + 부 담당 함께 (정 담당 먼저), 아이디·비밀번호만으로 연결, 연결 중에는 칸 잠김, [고객사 동기화]
        vals = tk_do(lambda: list(app.cb_customer["values"]))
        check("메인 화면: 정 담당(위) 칸에 MRS등록고객, 부 담당(아래) 칸에 남의고객",
              tk_do(lambda: "MRS등록고객" in app.cb_customer.main["values"] and "남의고객" in app.cb_customer.sub["values"]))
        check("MRS 목록: 정 담당(MRS등록고객)과 부 담당(남의고객) 함께, 정 담당 먼저",
              "남의고객" in vals and "MRS등록고객" in vals and vals.index("MRS등록고객") < vals.index("남의고객"), vals)
        check("메인 화면에 연결된 MRS 버전 표시 (주.부.수, 2026-12-18 MRS 2.0.0 부터)", __import__("re").search(r"MRS v\d+\.\d+\.\d+", lbl("lbl_mrs")) is not None, lbl("lbl_mrs"))
        click_text(root, "MRS 연결")
        m = wait_top("MrsDialog")
        check("연결된 뒤 [MRS 연결] 창: 주소·아이디·비밀번호 칸 잠김", m is not None and tk_do(lambda: all(e.instate(["disabled"]) for e in (m.e_url, m.e_id, m.e_pw))))
        shot("mrs_connected_locked")
        click_text(m, "고객사 동기화")
        check("[고객사 동기화] → 정·부 담당 곳 수 안내", wait_until(lambda: "동기화 완료" in tk_do(lambda: str(m.msg.cget("text"))), 40, "동기화"),
              tk_do(lambda: str(m.msg.cget("text"))))
        shot("mrs_synced")
        click_text(m, "닫기")
        wait_gone(m)

        # 3) [관리] 에서 고객·장비·컨트롤러 등록 (멈춤이 났던 곳)
        click_text(root, "관리")
        r = wait_top("RegistryDialog")
        check("[관리] 창 열림", r is not None)
        front_is(r, "관리")
        click_text(r, "추가")            # 왼쪽 고객사 칸의 [추가] (컨트롤러 [추가]보다 얕은 곳에 있어 먼저 찾힘)
        si = wait_top("SimpleInput")
        check("고객사 추가 창 열림", si is not None)
        front_is(si, "고객사 추가")
        type_into(entries(si)[0], CUST)
        shot("customer_add")
        click_text(si, "확인")
        check("고객사 추가 창 닫힘", wait_gone(si))
        check("고객사가 목록에 생기고 골라짐", wait_until(lambda: tk_do(lambda: r._sel(r.lb_cust)) == CUST, 10, "고객 선택"))
        type_into(r.e_name, DEV)
        face = tk_do(ime_face)
        check("한글 입력 중(조합 중) 글자도 맑은 고딕 (입력기 조합 글꼴)", face == "Malgun Gothic", face)
        check("입력 칸 글꼴 = 맑은 고딕", tk_do(lambda: tkfont.Font(font=r.e_name.cget("font") or "TkTextFont").actual("family")) == "Malgun Gothic")
        check("장비 창에 ID·비밀번호 칸 없음", not tk_do(lambda: r.e_user.winfo_ismapped() or r.e_pw.winfo_ismapped()))
        check("장비 창에 IP 칸 없음, [저장] 옆 [화면 닫기]", not tk_do(lambda: r.e_cip.winfo_ismapped()) and tk_do(lambda: r.btn_close.winfo_ismapped()))
        type_into(r.e_cnode, NODE)
        click(lambda: r.btn_cadd)
        check("컨트롤러 추가됨", tk_do(lambda: len(r.ctrls)) == 1)
        shot("device_form")
        click(lambda: r.btn_save)
        check("새 장비 등록: 비밀번호를 묻지 않음", wait_top("PasswordPrompt", 3) is None)
        check("장비 저장됨 (목록에 보임)", wait_until(lambda: DEV in tk_do(lambda: list(r.lb_dev.get(0, "end"))), 15, "장비 목록"))
        # 등록한 장비에 노드 계속 추가 ([추가] 없이 바로 [저장]), 비밀번호 없이
        type_into(r.e_cnode, NODE2)
        click(lambda: r.btn_save)
        check("등록된 장비에 노드 추가: 비밀번호를 묻지 않음", wait_top("PasswordPrompt", 3) is None)
        check("노드 2개가 됨", wait_until(lambda: len((app.reg.device(CUST, DEV) or {}).get("controllers", [])) == 2, 10, "노드 추가"))
        shot("node_added")
        # 내용 수정: 비밀번호 확인 없이 바로 고치고 저장
        type_into(r.e_memo, "현장 메모")
        click(lambda: r.btn_save)
        check("내용 수정 저장: 비밀번호를 묻지 않음", wait_top("PasswordPrompt", 3) is None)
        check("메모 저장됨", wait_until(lambda: (app.reg.device(CUST, DEV) or {}).get("memo") == "현장 메모", 10, "메모"))
        check("관리 창이 다시 입력 가능 (멈춤 없음)", tk_do(lambda: str(r.grab_current()) == str(r)) and fg()[1] == tk_do(lambda: r.title()),
              f"grab={tk_do(lambda: str(r.grab_current()))} fg={fg()[1]}")
        shot("device_saved")
        click(lambda: r.btn_close)                     # [저장] 옆 [화면 닫기] (2026-12-16)
        check("관리 창 [화면 닫기]로 닫힘", wait_gone(r))
        reg = app.reg
        dv = reg.device(CUST, DEV) or {}
        check("이 PC 목록에 장비·컨트롤러 2개 (장비 계정은 저장 안 함)", dv.get("controllers") == [{"node": NODE, "ip": ""}, {"node": NODE2, "ip": ""}]
              and "secret" not in dv and reg.credentials(CUST, DEV) == ("", ""), dv)

        # 4) MobaXterm(시험용) 으로 cDOT 평시 점검
        def pick():
            app.cb_customer.set(CUST)
            app._refresh_devices(DEV)
            app._refresh_moba()
            app.var_mobalog.set(moba_dir)
            return app.cb_moba.get()
        moba_title = tk_do(pick)
        check("MobaXterm 창을 찾음 (이름 'MobaXterm')", moba_title == "MobaXterm", moba_title)
        from inspector.transport_moba import list_moba_windows
        mw = list_moba_windows()
        check("제목이 탭 이름인 실제 MobaXterm 창을 고름 ('MobaXterm' 제목의 작은 보조 창이 아님)",
              len(mw) == 1 and window_text(mw[0][0]) == "6. 10.9.9.11", [(h, window_text(h)) for h, _ in mw])
        moba_hwnd = mw[0][0] if mw else None
        check("MobaXterm 상태 표시 정상", wait_until(lambda: "MobaXterm 정상" in tk_do(lambda: str(app.lbl_health.cget("text"))), 10, "상태"))
        shot("ready_to_run")
        # 4-1) 아직 로그인 안 된 화면에서 [평시 점검] → 아무것도 치지 않고 'MobaXterm 에서 직접 로그인' 안내
        click(lambda: app.run_buttons[("cdot", "regular")])
        h, t = wait_native("MRS 수집기", 90)
        check("로그인 화면이면 'MobaXterm 에서 직접 로그인' 안내 창 (맨 앞)", h is not None and fg()[0] == h, fg()[1])
        shot("login_first")
        if h:
            user32.SetForegroundWindow(h)
            press(0x0D)
        mlog0 = "".join(open(os.path.join(moba_dir, n), encoding="utf-8", errors="replace").read() for n in os.listdir(moba_dir))
        check("수집기가 아이디·비밀번호를 치지 않음", "login as: admin" not in mlog0 and "netapp1!" not in mlog0, mlog0[-300:])
        wait_until(lambda: not app.busy, 30, "점검 끝")
        # 4-2) 사람이 MobaXterm 에서 직접 로그인 (SSH login as: → 비밀번호)
        #     (사람처럼 MobaXterm 창을 마우스로 눌러 앞으로 → 앞에 왔는지 확인하고 침. 안 오면 몇 번 다시)
        class _R(ctypes.Structure):
            _fields_ = [("l", ctypes.c_long), ("t", ctypes.c_long), ("r", ctypes.c_long), ("b", ctypes.c_long)]
        for _try in range(5):
            rc = _R()
            user32.GetWindowRect(moba_hwnd, ctypes.byref(rc))
            click_xy((rc.l + rc.r) // 2, (rc.t + rc.b) // 2)
            user32.SetForegroundWindow(moba_hwnd)
            time.sleep(0.8)
            if fg()[0] == moba_hwnd:
                break
        check("사람이 MobaXterm 창을 눌러 앞으로 가져옴", fg()[0] == moba_hwnd, fg()[1])
        type_text("admin")
        press(0x0D)
        time.sleep(0.8)
        type_text("netapp1!")
        press(0x0D)
        time.sleep(1.5)
        # 4-3) 수집기 창을 앞으로 가져온 뒤 [평시 점검] → 수집기가 MobaXterm 을 앞으로 가져와 점검
        #     (MobaXterm 창이 수집기 단추를 가리고 있으면 마우스가 MobaXterm 을 누르게 되므로 먼저 앞으로)
        root_h = int(tk_do(lambda: root.wm_frame()), 16)
        for _try in range(5):
            tk_do(lambda: (root.deiconify(), root.lift(), root.focus_force()))
            user32.SetForegroundWindow(root_h)
            time.sleep(0.6)
            if fg()[0] == root_h:
                break
        check("수집기 창을 앞으로 가져옴 (점검 단추가 보임)", fg()[0] == root_h, fg()[1])
        click(lambda: app.run_buttons[("cdot", "regular")])
        check("[평시 점검] 눌림 → 점검 시작", wait_until(lambda: app.busy or wait_top("PreviewDialog", 0.1) is not None, 20, "점검 시작"), lbl("lbl_status"))
        pv = wait_top("PreviewDialog", 600)
        check("점검 끝 → 미리보기 창이 뜸", pv is not None, lbl("lbl_status"))
        if pv:
            front_is(pv, "미리보기")
            verdict = tk_do(lambda: pv.sm.get("verdict"))
            check("미리보기: 수집 판정", verdict in ("정상 수집", "확인 필요"), verdict)
            shot("preview_after_run")
            user32.PostMessageW(int(tk_do(lambda: pv.wm_frame()), 16), 0x0010, 0, 0)
            wait_gone(pv)
        check("점검 로그 MRS 자동 올림", wait_until(lambda: "올림 완료 1건" in lbl("lbl_box"), 180, "올림"), lbl("lbl_box"))
        check("MRS 자동 등록 안내", "자동 등록" in lbl("lbl_status") or reg.device(CUST, DEV).get("mrs_id"), lbl("lbl_status"))
        shot("main_after_upload")

        # 5) PC 폴더의 NetApp 자료 파일 등록
        click_text(root, "파일 등록")
        fd = wait_top("FileAddDialog")
        check("[파일 등록] 창 열림", fd is not None)
        front_is(fd, "파일 등록")
        tk_do(lambda: fd.add_paths([files["asup"], files["perf"], files["text"]]))
        kinds = tk_do(lambda: [fd.tv.set(i, "kind") for i in fd.tv.get_children()])
        check("파일 종류 자동 판단 (AutoSupport·성능 아카이브·perfstat)", len(kinds) == 3 and kinds[0].startswith("AutoSupport")
              and kinds[1].startswith("성능 아카이브") and kinds[2].startswith("로그"), kinds)
        click(lambda: fd.btn_go)
        check("보관함에 담기 끝", wait_until(lambda: not tk_do(lambda: fd.busy) and "담았" in tk_do(lambda: str(fd.lbl.cget("text"))), 120, "담기"),
              tk_do(lambda: str(fd.lbl.cget("text"))))
        shot("file_add_done")
        click_text(fd, "닫기")
        wait_gone(fd)
        check("파일 3개도 MRS 자동 올림", wait_until(lambda: "올림 완료 4건" in lbl("lbl_box"), 240, "파일 올림"), lbl("lbl_box"))

        # 6) 수집한 로그 목록
        click_text(root, "수집한 로그")
        b = wait_top("BoxDialog")
        check("[수집한 로그] 목록 4건 모두 올림 완료", b is not None and wait_until(
            lambda: [str(b.tv.item(i)["values"][0]) for i in tk_do(lambda: b.tv.get_children())], 5, "목록") and
            all("올림 완료" in str(v) for v in tk_do(lambda: [b.tv.item(i)["values"][0] for i in b.tv.get_children()])) and
            tk_do(lambda: len(b.tv.get_children())) == 4)
        shot("box_list")
        user32.PostMessageW(int(tk_do(lambda: b.wm_frame()), 16), 0x0010, 0, 0)
        wait_gone(b)
        shot("main_end")
    except Exception:
        FAILS.append("시험 중 예외")
        log(traceback.format_exc())
        shot("exception")
    finally:
        try:
            tk_do(lambda: STATE["root"].destroy(), 10)
        except Exception:
            log("메인 창을 닫지 못함 (먹통?)")
            os._exit(3)


def main():
    import sample_files as SF
    site_dir, moba_dir = os.path.join(WORK, "site"), os.path.join(WORK, "moba_logs")
    os.makedirs(moba_dir)
    php = subprocess.Popen(["php", os.path.join(REPO, "tests", "mrs", "collector_site.php"), site_dir],
                           stdout=open(os.path.join(WORK, "site.out"), "w"), stderr=subprocess.STDOUT)
    for _ in range(240):
        if os.path.exists(os.path.join(site_dir, "site.json")):
            break
        time.sleep(0.5)
    else:
        print(open(os.path.join(WORK, "site.out"), encoding="utf-8", errors="replace").read())
        raise SystemExit("임시 MRS 를 띄우지 못함")
    site = json.load(open(os.path.join(site_dir, "site.json"), encoding="utf-8"))
    log(f"임시 MRS: {site['base']}")
    moba = subprocess.Popen([sys.executable, os.path.join(HERE, "fake_moba_win.py"), moba_dir, DEV, "cdot", "ssh,dir,tabtitle"])
    files = SF.make_all(os.path.join(WORK, "files"))
    # 실제 현장처럼 MobaXterm 이 먼저 떠 있는 상태에서 수집기를 켠다 (가짜 창이 늦게 떠서 비밀번호 창을 가리는 경쟁 막기)
    for _ in range(60):
        if user32.FindWindowW(None, "6. 10.9.9.11"):
            break
        time.sleep(0.5)
    time.sleep(1.0)

    from inspector import gui, settings as settings_mod
    s = settings_mod.load()
    s["mrs_url"] = site["base"]          # 운영 MRS 로 나가지 않게 처음부터 임시 MRS
    s["sync_seconds"] = 15
    settings_mod.save(s)
    tk.Tk = ProbeTk
    gui.tk.Tk = ProbeTk
    orig_init = gui.App.__init__

    def app_init(self, *a, **k):
        orig_init(self, *a, **k)
        STATE["app"] = self
    gui.App.__init__ = app_init
    th = threading.Thread(target=scenario, args=(site, moba_dir, files), daemon=True)
    th.start()
    gui.main()                          # 실제 프로그램 시작과 같은 함수
    th.join(30)

    open(os.path.join(site_dir, "stop"), "w").close()
    php.wait(60)
    moba.kill()
    dump = json.load(open(os.path.join(site_dir, "dump.json"), encoding="utf-8"))
    cust = [c for c in dump["customers"] if c["name"] == CUST]
    check("MRS: 고객 자동 등록", len(cust) == 1, dump["customers"])
    eq = [e for e in dump["equipment"] if cust and e["customer_id"] == cust[0]["id"] and e["name"] == DEV]
    check("MRS: 장비 자동 등록 (한 대)", len(eq) == 1, dump["equipment"])
    logs = [lg for lg in dump["logs"] if eq and lg["equipment_id"] == eq[0]["id"]]
    check("MRS: 점검 로그 + AutoSupport + perfstat 텍스트 = 로그 3건, 파일 모두 있음",
          len(logs) == 3 and all(lg["exists"] and lg["size"] > 0 for lg in logs), [(lg["original_name"], lg["size"]) for lg in logs])
    check("MRS: 점검 로그 원문에 장비 출력이 들어 있음", any("NetApp Release" in (lg["head"] or "") or "MRS" in (lg["head"] or "") for lg in logs),
          [lg["head"][:120] for lg in logs])
    perf = [p for p in dump["perf"] if eq and p["equipment_id"] == eq[0]["id"]]
    check("MRS: 성능 아카이브 1건 받고 분석 끝", len(perf) == 1 and perf[0]["status"] == "done" and perf[0]["received_bytes"] == perf[0]["size_bytes"],
          [(p["original_name"], p["status"], p["received_bytes"], p["size_bytes"]) for p in dump["perf"]])
    # 2026-12-16: SSH 'login as:' 로그인 + 명령 디렉토리 안에서 시작 → top 으로 돌아와 점검
    mlog = "".join(open(os.path.join(moba_dir, n), encoding="utf-8", errors="replace").read() for n in os.listdir(moba_dir))
    check("MobaXterm: 사람이 SSH 'login as:' 로 로그인한 뒤 점검", "login as: admin" in mlog and "'s password:" in mlog, mlog[:400])
    check("MobaXterm: 명령 디렉토리(::storage aggregate>) → top 후 점검", "storage aggregate> top" in mlog
          and f"{DEV}::> " in mlog, mlog[:600])
    err = os.path.join(os.environ["MRS_COLLECTOR_HOME"], "MRSCollector")
    for n in ("error.log", "hang.log"):
        if os.path.exists(os.path.join(err, n)):
            log(f"{n}:\n" + open(os.path.join(err, n), encoding="utf-8", errors="replace").read()[-3000:])
    el = open(os.path.join(err, "error.log"), encoding="utf-8", errors="replace").read() if os.path.exists(os.path.join(err, "error.log")) else ""
    check("error.log 에는 '직접 로그인' 안내만 (프로그램 오류 없음), hang.log 없음",
          "직접 로그인" in el and "Traceback" not in el and not os.path.exists(os.path.join(err, "hang.log")), el[-800:])

    print(f"\n{len(RESULTS) - len(FAILS)} / {len(RESULTS)} 통과")
    for f in FAILS:
        print("  실패:", f)
    if os.environ.get("MRS_SHOT_PRINT"):
        for p in SHOT_LIST:
            print(f"=====SHOT {os.path.basename(p)}=====")
            b = base64.b64encode(open(p, "rb").read()).decode()
            for i in range(0, len(b), 3000):
                print(b[i:i + 3000])
            print("=====END=====")
    sys.exit(1 if FAILS else 0)


if __name__ == "__main__":
    main()
