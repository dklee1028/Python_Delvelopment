"""화면 (Tkinter, 윈도우 전용 프로그램).

2026-12-15 MRS 수집기: 로그 저장 위치(바탕화면·경로 선택)를 없애고 수집기 보관함에 저장,
인터넷이 되면 MRS 에 자동 등록·올리기 (아래 MRS 줄, [보관함] 창, [MRS 연결] 창)."""
import os
import queue
import threading
import tkinter as tk
from tkinter import filedialog, messagebox, ttk

import datetime as _dt
import time

from . import APP_TITLE, VERSION, box, commands, preview, settings as settings_mod, syncer
from .engine import Runner
from .mrs import Client, MrsError
from .paths import IS_WINDOWS, box_dir, commands_dir, config_dir, open_in_editor
from .registry import MAX_CONTROLLERS, Registry, controller_label
from .transport_moba import MobaTransport, list_moba_windows

NO_DEVICE = "(선택 안 함)"
FONT = ("Malgun Gothic", 10) if IS_WINDOWS else ("TkDefaultFont", 10)
MONO = ("Consolas", 10) if IS_WINDOWS else ("Monospace", 10)
CONSOLE_MAX_LINES = 3000


def setup_fonts(root):
    """글꼴 통일 (2026-12-15 사용자: "입력시 윈도우에서 서체가 맨끝이 입력 중간에 달라보인다").
    ① Tk 기본 글꼴(TkDefaultFont·TkTextFont 등)을 모두 맑은 고딕으로 — ttk 칸마다 글꼴이 섞이지 않게.
    ② 한글 입력 중(조합 중) 글자는 윈도우 입력기(IME)가 따로 그리는데, Tk 는 그 글꼴을 알려 주지 않아 굴림 같은
       시스템 글꼴로 보였다 → 입력 칸에 들어갈 때마다 입력기 조합 글꼴을 맑은 고딕(같은 크기)으로 정해 줌."""
    from tkinter import font as tkfont
    fam, size = FONT
    for n in ("TkDefaultFont", "TkTextFont", "TkMenuFont", "TkHeadingFont", "TkCaptionFont",
              "TkSmallCaptionFont", "TkIconFont", "TkTooltipFont"):
        try:
            tkfont.nametofont(n).configure(family=fam, size=size)
        except tk.TclError:
            pass
    if not IS_WINDOWS:
        return
    import ctypes
    from ctypes import wintypes

    class LOGFONTW(ctypes.Structure):
        _fields_ = [("lfHeight", wintypes.LONG), ("lfWidth", wintypes.LONG), ("lfEscapement", wintypes.LONG),
                    ("lfOrientation", wintypes.LONG), ("lfWeight", wintypes.LONG), ("lfItalic", wintypes.BYTE),
                    ("lfUnderline", wintypes.BYTE), ("lfStrikeOut", wintypes.BYTE), ("lfCharSet", wintypes.BYTE),
                    ("lfOutPrecision", wintypes.BYTE), ("lfClipPrecision", wintypes.BYTE), ("lfQuality", wintypes.BYTE),
                    ("lfPitchAndFamily", wintypes.BYTE), ("lfFaceName", wintypes.WCHAR * 32)]
    try:
        imm = ctypes.WinDLL("imm32")
        user32 = ctypes.WinDLL("user32")
        imm.ImmGetContext.restype = wintypes.HANDLE
        imm.ImmGetContext.argtypes = [wintypes.HWND]
        imm.ImmSetCompositionFontW.argtypes = [wintypes.HANDLE, ctypes.POINTER(LOGFONTW)]
        imm.ImmReleaseContext.argtypes = [wintypes.HWND, wintypes.HANDLE]
        user32.GetFocus.restype = wintypes.HWND
    except (OSError, AttributeError):
        return

    def on_focus(e):
        w = e.widget
        try:
            if not isinstance(w, tk.Misc) or w.winfo_class() not in ("TEntry", "Entry", "Text", "TCombobox", "Spinbox", "TSpinbox"):
                return
            f = tkfont.Font(root=root, font=w.cget("font") or "TkTextFont")
            pt = int(f.actual("size"))                 # 양수 = 포인트, 음수 = 화면점
            px = pt if pt < 0 else -round(pt * root.winfo_fpixels("1i") / 72)
            lf = LOGFONTW()
            lf.lfHeight, lf.lfWeight, lf.lfCharSet, lf.lfQuality = px, 400, 129, 5     # 129 = 한글, 5 = ClearType
            lf.lfFaceName = f.actual("family")[:31]
            for hwnd in {user32.GetFocus(), w.winfo_id()}:
                if not hwnd:
                    continue
                himc = imm.ImmGetContext(hwnd)
                if himc:
                    imm.ImmSetCompositionFontW(himc, ctypes.byref(lf))
                    imm.ImmReleaseContext(hwnd, himc)
        except (tk.TclError, ValueError, OSError):
            pass
    root.bind_all("<FocusIn>", on_focus, add="+")


def _center(win, master):
    """작은 입력 창을 부른 창 한가운데에 (화면 구석에 떠서 못 찾는 일이 없게)."""
    try:
        win.update_idletasks()
        w, h = win.winfo_reqwidth(), win.winfo_reqheight()
        x = master.winfo_rootx() + (master.winfo_width() - w) // 2
        y = master.winfo_rooty() + (master.winfo_height() - h) // 3
        win.geometry(f"+{max(0, x)}+{max(0, y)}")
    except tk.TclError:
        pass


def _bring_front(win):
    """창을 맨 앞으로 (다른 프로그램 창이 맨 앞일 때도). 윈도우는 Alt 키를 한 번 눌러 주어야 창 전환을 허용한다
    (MobaXterm 창을 앞으로 가져올 때와 같은 방법, 키 입력은 Alt 하나뿐)."""
    try:
        win.update_idletasks()
        win.deiconify()
        win.lift()
        win.attributes("-topmost", True)
        win.after(400, lambda: win.winfo_exists() and win.attributes("-topmost", False))
        if IS_WINDOWS:
            from .transport_moba import VK_MENU, KEYEVENTF_KEYUP, _key, _send, user32
            hwnd = int(win.wm_frame(), 16)
            if user32.GetForegroundWindow() != hwnd:
                _send(_key(VK_MENU), _key(VK_MENU, flags=KEYEVENTF_KEYUP))
                user32.SetForegroundWindow(hwnd)
        win.focus_force()
    except tk.TclError:
        pass


def _modal(win):
    """대화 창을 맨 앞에 보이게 한 뒤 다른 창 입력을 막음 (2026-12-15 장비 등록 멈춤 고침).
    윈도우에서는 창이 그려지기 전에 입력을 막으면 창이 뒤에 숨어, 아무것도 누를 수 없는 '먹통'처럼 보였다.
    → 창을 먼저 그리고 앞으로 가져와 초점을 준 뒤 막고, 닫히면 앞서 막고 있던 창(예: 관리 창)에 되돌려 줌."""
    prev = win.grab_current()
    try:
        win.update_idletasks()
        win.deiconify()
        win.lift()
        win.wait_visibility()
    except tk.TclError:
        pass
    try:
        win.attributes("-topmost", True)
        win.after(300, lambda: win.winfo_exists() and win.attributes("-topmost", False))
    except tk.TclError:
        pass
    win.focus_force()
    try:
        win.grab_set()
    except tk.TclError:          # 다른 프로그램이 막고 있으면 막지 않고 그냥 씀
        pass

    def restore(e):
        if e.widget is win and prev is not None and prev is not win:
            try:
                if prev.winfo_exists():
                    prev.grab_set()
                    prev.focus_force()
            except tk.TclError:
                pass
    win.bind("<Destroy>", restore, add="+")


def _log_path(name):
    try:
        return os.path.join(config_dir(), name)
    except OSError:
        return os.path.join(os.path.expanduser("~"), name)


def write_error(where, exc_type, exc, tb):
    """화면 없이 도는 exe 에서도 오류를 볼 수 있게 %APPDATA%\\MRSCollector\\error.log 에 남김."""
    import traceback
    text = "".join(traceback.format_exception(exc_type, exc, tb))
    try:
        with open(_log_path("error.log"), "a", encoding="utf-8") as f:
            f.write(f"===== {_dt.datetime.now():%Y-%m-%d %H:%M:%S} {where} (v{VERSION})\n{text}\n")
    except OSError:
        pass
    return text


def write_note(where, text):
    """점검 중 안내(오류)를 error.log 에 남김 (비밀번호는 엔진에서 이미 가림)."""
    try:
        with open(_log_path("error.log"), "a", encoding="utf-8") as f:
            f.write(f"===== {_dt.datetime.now():%Y-%m-%d %H:%M:%S} {where} (v{VERSION})\n{text}\n\n")
    except OSError:
        pass


def install_error_handlers(root):
    import sys
    import faulthandler

    def on_tk(exc_type, exc, tb):
        write_error("화면", exc_type, exc, tb)
        try:
            messagebox.showerror(APP_TITLE, f"오류가 발생했습니다.\n{exc}\n\n"
                                 f"자세한 내용: {_log_path('error.log')}", parent=root)
        except tk.TclError:
            pass
    root.report_callback_exception = on_tk
    sys.excepthook = lambda t, e, tb: write_error("프로그램", t, e, tb)
    threading.excepthook = lambda a: write_error(f"작업({a.thread.name if a.thread else '-'})",
                                                  a.exc_type, a.exc_value, a.exc_traceback)
    # 화면이 15초 넘게 응답하지 않으면 그때 어디서 멈췄는지를 hang.log 에 남김 (원인 찾기용)
    state = {"t": time.monotonic(), "dumped": False, "closed": False}
    root.bind("<Destroy>", lambda e: e.widget is root and state.update(closed=True), add="+")   # 프로그램을 닫은 뒤에는 안 봄

    def beat():
        state["t"] = time.monotonic()
        state["dumped"] = False
        root.after(1000, beat)

    def watch():
        while not state["closed"]:
            time.sleep(3)
            if not state["closed"] and not state["dumped"] and time.monotonic() - state["t"] > 15:
                state["dumped"] = True
                try:
                    with open(_log_path("hang.log"), "a", encoding="utf-8") as f:
                        f.write(f"===== {_dt.datetime.now():%Y-%m-%d %H:%M:%S} 화면 응답 없음 (v{VERSION})\n")
                        f.flush()
                        faulthandler.dump_traceback(file=f, all_threads=True)
                except OSError:
                    pass
    root.after(1000, beat)
    threading.Thread(target=watch, name="hang-watch", daemon=True).start()


class CustomerPicker:
    """메인 화면 고객사 고르기: 위 = 정 담당(+이 PC 에서 넣은 고객), 아래 = 부 담당. 한 번에 한 곳만 골라짐.
    (사용자 지시 2026-12-16 "정,부 나누는 것도 메인 화면에서도 위아래 선택하게 해주고 한번에 1개의 고객의 1개시스템만 선택")
    예전 콤보 하나(cb_customer)처럼 get()/set()/["values"]/state()/bind() 로 쓴다."""

    def __init__(self, parent, reg, on_pick):
        self.reg, self.on_pick = reg, on_pick
        self.main = ttk.Combobox(parent, state="readonly", width=16)
        self.sub = ttk.Combobox(parent, state="readonly", width=16)
        self.main.bind("<<ComboboxSelected>>", lambda e: self._picked(self.main, self.sub))
        self.sub.bind("<<ComboboxSelected>>", lambda e: self._picked(self.sub, self.main))
        self._all = []

    def _picked(self, cb, other):
        if cb.get() in ("", NO_DEVICE):
            cb.set("")
        else:
            other.set("")                  # 다른 칸은 비움 → 고객은 늘 한 곳
        self.on_pick()

    def get(self):
        for cb in (self.main, self.sub):
            v = cb.get()
            if v and v != NO_DEVICE:
                return v
        return NO_DEVICE

    def set(self, name):
        if name and name in tuple(self.main["values"] or ()):
            self.main.set(name)
            self.sub.set("")
        elif name and name in tuple(self.sub["values"] or ()):
            self.sub.set(name)
            self.main.set("")
        else:
            self.main.set("")
            self.sub.set("")

    def __getitem__(self, key):
        return tuple([NO_DEVICE] + self._all) if key == "values" else self.main[key]

    def __setitem__(self, key, names):
        names = [n for n in names if n != NO_DEVICE]
        self._all = list(names)
        subs = set(self.reg.role_customers("sub"))
        self.main["values"] = [""] + [n for n in names if n not in subs]
        self.sub["values"] = [""] + [n for n in names if n in subs]

    def state(self, st):
        for cb in (self.main, self.sub):
            cb.state(st)


class App:
    def __init__(self, root, reg):
        self.root = root
        self.s = settings_mod.load()
        self.reg = reg
        self.events = queue.Queue()
        self.runner = None
        self.busy = False
        self._moba_hwnds = {}
        self.sync_running = False          # MRS 자동 올리기 스레드가 도는 중
        self.mrs_state = None              # True 연결됨 / False 오프라인 / None 연결 안 함
        self.mrs_msg = ""
        self.last_sent = ""
        self.catalog_at = 0.0              # 마지막으로 MRS 목록을 받은 시각 (monotonic)
        self.run_info = None               # 점검 시작할 때의 고객·장비 (끝났을 때 보관함 정보로 씀)
        self.uploading = None              # 지금 MRS 에 올리는 로그 정보 (올리는 중 표시)
        box.reset_uploading()              # 지난번에 올리다 멈춘 것은 다시 대기로

        root.title(f"{APP_TITLE}  v{VERSION}")
        # A4 가로 용지의 반 크기 (210 x 148 mm ≒ 820 x 580 화면점)
        root.geometry(self.s.get("geometry") or "820x580")
        self._fit_screen()
        root.minsize(760, 540)
        root.option_add("*Font", FONT)
        style = ttk.Style(root)
        if IS_WINDOWS:
            style.theme_use("vista")
        style.configure("Run.TButton", padding=(10, 6))
        style.configure("Cancel.TButton", padding=(10, 6), foreground="#b00020")

        self._build()
        self._refresh_customers()
        self._refresh_moba()
        root.protocol("WM_DELETE_WINDOW", self._on_close)
        root.after(100, self._poll_events)
        self._health_ok = None
        root.after(800, self._monitor)
        root.after(1500, self._sync_tick)
        if getattr(reg, "notice", ""):
            root.after(600, lambda: messagebox.showinfo(APP_TITLE, reg.notice, parent=root))

    def _fit_screen(self):
        """창 아래쪽 단추([MRS 연결]·[파일 등록]·[수집한 로그])가 작업 표시줄에 가리지 않게 화면 안으로 (2026-12-15,
        1366x768 같은 작은 화면에서 윈도우가 창을 아래쪽에 놓아 단추가 가려졌음)."""
        r = self.root
        try:
            r.update_idletasks()
            w, h = r.winfo_width(), r.winfo_height()
            g = r.geometry()                                    # 820x580+X+Y
            x, y = (int(v) for v in g.replace("-", "+-").split("+")[1:3])
            sw, sh = r.winfo_screenwidth(), r.winfo_screenheight() - 48
            if IS_WINDOWS:                                      # 작업 표시줄을 뺀 화면 영역
                import ctypes
                rc = (ctypes.c_long * 4)()
                if ctypes.windll.user32.SystemParametersInfoW(0x0030, 0, rc, 0):
                    sw, sh = rc[2], rc[3]
            frame = 40                                          # 제목 줄·테두리
            h = min(h, sh - frame)
            nx, ny = min(max(0, x), max(0, sw - w - 16)), min(max(0, y), max(0, sh - h - frame))
            if (nx, ny, h) != (x, y, r.winfo_height()):
                r.geometry(f"{w}x{h}+{nx}+{ny}")
        except (tk.TclError, ValueError):
            pass

    # =============================================================== 화면 구성
    def _build(self):
        pad = {"padx": 6, "pady": 3}
        top = ttk.Frame(self.root, padding=(8, 6, 8, 0))
        top.pack(fill="x")

        # ---- 고객사 / 장비
        f1 = ttk.LabelFrame(top, text=" 고객사 / 시스템 / 컨트롤러 ")
        f1.pack(fill="x")
        self.cb_customer = CustomerPicker(f1, self.reg, lambda: self._refresh_devices())
        ttk.Label(f1, text="정 담당").grid(row=0, column=0, padx=(6, 2), pady=3, sticky="w")
        self.cb_customer.main.grid(row=0, column=1, pady=3)
        ttk.Label(f1, text="부 담당").grid(row=1, column=0, padx=(6, 2), pady=3, sticky="w")
        self.cb_customer.sub.grid(row=1, column=1, pady=3)
        ttk.Label(f1, text="시스템").grid(row=0, column=2, padx=(8, 2), pady=3)
        self.cb_device = ttk.Combobox(f1, state="readonly", width=14)
        self.cb_device.grid(row=0, column=3, pady=3)
        self.cb_device.bind("<<ComboboxSelected>>", lambda e: self._refresh_controllers())
        ttk.Label(f1, text="컨트롤러").grid(row=0, column=4, padx=(8, 2), pady=3)
        self.cb_ctrl = ttk.Combobox(f1, state="readonly", width=18)
        self.cb_ctrl.grid(row=0, column=5, pady=3)
        self.cb_ctrl.bind("<<ComboboxSelected>>", lambda e: self._on_device_change())
        ttk.Button(f1, text="관리", width=5, command=self._open_registry).grid(row=0, column=6, padx=(6, 2))
        # [관리] 오른쪽 [동기화] (사용자 지시 2026-12-16): MRS 정·부 담당 고객·장비를 지금 받아 맞춤
        self.btn_csync = ttk.Button(f1, text="동기화", width=6, command=self._sync_click)
        self.btn_csync.grid(row=0, column=7, padx=(2, 6))
        self.lbl_device = ttk.Label(f1, text="", foreground="#555")
        self.lbl_device.grid(row=1, column=2, columnspan=6, sticky="w", padx=6, pady=(0, 3))

        # ---- 연결
        f2 = ttk.LabelFrame(top, text=" 연결 ")
        f2.pack(fill="x", pady=(6, 0))
        # 2026-12-15 사용자 지시: 직접 시리얼 연결은 없앰 → MobaXterm 연동만 (윈도우 전용)
        self.fr_moba = ttk.Frame(f2)
        self.fr_moba.pack(fill="x", pady=(0, 4))
        ttk.Label(self.fr_moba, text="MobaXterm 창").pack(side="left", **pad)
        self.cb_moba = ttk.Combobox(self.fr_moba, state="readonly", width=30)
        self.cb_moba.pack(side="left")
        ttk.Button(self.fr_moba, text="↻", width=3, command=self._refresh_moba).pack(side="left", padx=2)
        ttk.Label(self.fr_moba, text="로그 폴더").pack(side="left", **pad)
        self.var_mobalog = tk.StringVar(value=self.s["moba_log_dir"])
        ttk.Entry(self.fr_moba, textvariable=self.var_mobalog, width=22).pack(side="left")
        ttk.Button(self.fr_moba, text="찾기", command=self._pick_moba_dir).pack(side="left", padx=2)
        # 상태 표시: MobaXterm 실행 여부 (3초마다). 알림 창을 띄우지 않음 → 다른 창을 가리거나 막지 않음
        r = ttk.Frame(f2)
        r.pack(fill="x")
        self.lbl_health = tk.Label(r, text="", font=(FONT[0], FONT[1], "bold"), padx=10)
        self.lbl_health.pack(side="left", padx=6, pady=2)
        self.btn_launch = ttk.Button(r, text="MobaXterm 실행", command=self._launch_moba)
        self.lbl_health_hint = ttk.Label(r, text="", foreground="#8a5a00")
        self.lbl_health_hint.pack(side="left", padx=4)

        # ---- 점검 버튼
        f3 = ttk.LabelFrame(top, text=" 점검 ")
        f3.pack(fill="x", pady=(6, 0))
        # 2026-12-16: [접속(자동 로그인)] 없앰 → MobaXterm 에서 직접 로그인한 뒤 점검만
        self.btn_login = ttk.Button(f3, text="접속", command=self._start_login)   # 화면에 두지 않음
        ttk.Label(f3, text="MobaXterm 에서\n먼저 로그인", foreground="#8a5a00", justify="center").grid(
            row=0, column=0, rowspan=2, sticky="ns", **pad)
        ttk.Separator(f3, orient="vertical").grid(row=0, column=1, rowspan=2, sticky="ns", padx=4)
        self.run_buttons = {}
        for row, mode in enumerate(("cdot", "7mode")):
            ttk.Label(f3, text=commands.MODES[mode], width=7, anchor="e").grid(row=row, column=2, **pad)
            for col, level in enumerate(("regular", "special")):
                b = ttk.Button(f3, text=f"{commands.LEVELS[level]} 점검", style="Run.TButton",
                               command=lambda m=mode, l=level: self._start_run(m, l))
                b.grid(row=row, column=3 + col, sticky="ew", padx=3, pady=2)
                self.run_buttons[(mode, level)] = b
        self.btn_cancel = ttk.Button(f3, text="■ 취소", style="Cancel.TButton",
                                     command=self._cancel, state="disabled")
        self.btn_cancel.grid(row=0, column=5, rowspan=2, sticky="ns", **pad)
        side = ttk.Frame(f3)
        side.grid(row=0, column=6, rowspan=2, sticky="ne", padx=6)
        self.btn_edit = ttk.Menubutton(side, text="명령어 편집")
        m = tk.Menu(self.btn_edit, tearoff=False)
        for mode in ("cdot", "7mode"):
            for level in ("regular", "special"):
                m.add_command(label=f"{commands.MODES[mode]} {commands.LEVELS[level]} ({commands.LEVEL_MRS[level]})",
                              command=lambda a=mode, b=level: open_in_editor(commands.file_path(a, b)))
        m.add_separator()
        m.add_command(label="명령어 폴더 열기", command=lambda: open_in_editor(commands_dir()))
        self.btn_edit["menu"] = m
        self.btn_edit.pack(fill="x", pady=2)
        ttk.Button(side, text="설정", command=self._open_settings).pack(fill="x", pady=2)
        f3.columnconfigure(6, weight=1)

        # ---- 상태 표시
        self.banner = tk.Label(self.root, text="대기 중", font=(FONT[0], FONT[1] + 6, "bold"),
                               bg="#e8f0e8", fg="#2e6b2e", pady=6)
        self.banner.pack(fill="x", padx=8, pady=(6, 0))
        self.progress = ttk.Progressbar(self.root, mode="determinate")
        self.progress.pack(fill="x", padx=8)
        self.lbl_status = ttk.Label(self.root, text="", foreground="#333")
        self.lbl_status.pack(fill="x", padx=10)

        # ---- 콘솔
        fc = ttk.Frame(self.root, padding=(8, 2, 8, 0))
        fc.pack(fill="both", expand=True)
        self.console = tk.Text(fc, height=8, bg="#111", fg="#d8d8d8", insertbackground="#fff",
                               font=MONO, wrap="char", state="disabled")
        sb = ttk.Scrollbar(fc, command=self.console.yview)
        self.console["yscrollcommand"] = sb.set
        sb.pack(side="right", fill="y")
        self.console.pack(side="left", fill="both", expand=True)

        # ---- MRS 연결 · 수집기 보관함 (저장 위치를 묻지 않음: 수집기 안에 보관 → 인터넷이 되면 MRS 에 자동 등록)
        # 버튼을 먼저 붙여 창이 좁아도 버튼이 가려지지 않게, 상태 글은 아래 줄에
        fb = ttk.Frame(self.root, padding=(8, 4, 8, 0))
        fb.pack(fill="x")
        ttk.Button(fb, text="수집한 로그", command=self._open_box).pack(side="right")
        ttk.Button(fb, text="파일 등록", command=self._open_files).pack(side="right", padx=4)
        self.btn_sync = ttk.Button(fb, text="지금 올리기", command=lambda: self._sync_now(manual=True))
        self.btn_sync.pack(side="right")
        ttk.Button(fb, text="MRS 연결", command=self._open_mrs).pack(side="right", padx=4)
        self.lbl_mrs = tk.Label(fb, text="", font=(FONT[0], FONT[1], "bold"), padx=8)
        self.lbl_mrs.pack(side="left")
        self.lbl_box = ttk.Label(self.root, text="", foreground="#1a4fa0", padding=(10, 2, 10, 8))
        self.lbl_box.pack(fill="x")
        self._show_mrs()

    # ============================================================ 고객/장비
    def _refresh_customers(self, select=None):
        names = self.reg.usable_customers()      # 정 담당(MRS) + 이 PC 에서 넣은 것 (정 담당 아님·MRS 에서 삭제됨은 뺌)
        self.cb_customer["values"] = [NO_DEVICE] + names
        want = select or self.s.get("last_customer", "")
        self.cb_customer.set(want if want in names else NO_DEVICE)
        self._refresh_devices(self.s.get("last_device", ""))

    def _sync_click(self):
        self.btn_csync.state(["disabled"])
        self.lbl_status.config(text="MRS 에서 정·부 담당 고객사 목록을 받는 중...")

        def done(msg):
            self.btn_csync.state(["!disabled"])
            self.lbl_status.config(text=msg)
            if not self.busy:
                self._refresh_customers(self.cb_customer.get())

        self.sync_customers(done)

    def _refresh_devices(self, select=None):
        cust = self.cb_customer.get()
        names = [d["name"] for d in self.reg.usable_devices(cust)] if cust != NO_DEVICE else []
        self.cb_device["values"] = [NO_DEVICE] + names
        self.cb_device.set(select if select in names else (names[0] if len(names) == 1 else NO_DEVICE))
        self._refresh_controllers(self.s.get("last_controller", ""))

    def _refresh_controllers(self, select=None):
        cust, dev = self._current_device()
        ctrls = dev.get("controllers", []) if dev else []
        self._ctrl_map = {controller_label(c): c for c in ctrls}
        labels = list(self._ctrl_map)
        self.cb_ctrl["values"] = labels
        match = next((k for k, c in self._ctrl_map.items() if c["node"] == select), None)
        self.cb_ctrl.set(match or (labels[0] if labels else ""))
        self._on_device_change()

    def _current_controller(self):
        return getattr(self, "_ctrl_map", {}).get(self.cb_ctrl.get())

    def _current_device(self):
        cust, dev = self.cb_customer.get(), self.cb_device.get()
        if cust == NO_DEVICE or dev == NO_DEVICE:
            return None, None
        return cust, self.reg.device(cust, dev)

    def _on_device_change(self):
        cust, dev = self._current_device()
        self.s["last_customer"] = self.cb_customer.get()
        self.s["last_device"] = self.cb_device.get()
        ctrl = self._current_controller()
        self.s["last_controller"] = ctrl["node"] if ctrl else ""
        if dev:
            mode = commands.MODES[dev["mode"]]
            acct = "로그인은 MobaXterm 에서"
            n = len(dev.get("controllers", []))
            where = f"  ·  연결할 컨트롤러: {controller_label(ctrl)}" if ctrl else ""
            c = self.reg.customer(self.cb_customer.get()) or {}
            mrs = "MRS 등록 장비" if dev.get("mrs_id") and c.get("mrs_id") else "MRS 미등록 → 올릴 때 자동 등록"
            self.lbl_device.config(text=f"{mode}  ·  컨트롤러 {n}대  ·  {acct}  ·  {mrs}{where}")
        else:
            self.lbl_device.config(text="시스템을 선택하면 해당 모드(cDOT / 7-Mode) 버튼만 켜집니다.")
        self._update_buttons()

    def _open_registry(self):
        RegistryDialog(self.root, self.reg, on_close=lambda: self._refresh_customers(self.cb_customer.get()), app=self)

    # ================================================================= 연결
    def _refresh_moba(self):
        wins = list_moba_windows()
        self._moba_hwnds = {t: h for h, t in wins}
        self.cb_moba["values"] = list(self._moba_hwnds)
        saved = self.s.get("moba_window", "")
        if saved in self._moba_hwnds:
            self.cb_moba.set(saved)
        elif wins:
            self.cb_moba.set(wins[0][1])
        else:
            self.cb_moba.set("")

    # ------------------------------------------------------- 상태 모니터링
    def _monitor(self):
        try:
            self._monitor_tick()
        finally:
            self.root.after(3000, self._monitor)

    def _set_health(self, ok, text):
        colors = {True: ("#1b7f1b", "#e3f4e3"), False: ("white", "#c62828"), None: ("#666", "#eee")}
        fg, bg = colors[ok]
        self.lbl_health.config(text=text, fg=fg, bg=bg)

    def _monitor_tick(self):
        """MobaXterm 상태를 연결 칸 아래 한 줄에만 표시 (2026-12-15: 맨 위 알림 창을 없앰 —
        알림 창이 장비 등록 창·비밀번호 창을 가려 프로그램이 멈춘 것처럼 보였음)."""
        wins = list_moba_windows()
        titles = [t for _, t in wins]
        if list(self.cb_moba["values"]) != titles:
            cur = self.cb_moba.get()
            self._moba_hwnds = {t: h for h, t in wins}
            self.cb_moba["values"] = titles
            if cur not in titles:
                self.cb_moba.set(titles[0] if titles else "")
        log_ok = bool(self.var_mobalog.get()) and os.path.isdir(self.var_mobalog.get())
        if not wins:
            self._set_health(False, "● MobaXterm 실행 안 됨")
            self.lbl_health_hint.config(text="MobaXterm 을 실행하고 스토리지 시리얼 세션을 연결해 주세요.")
            if not self.btn_launch.winfo_ismapped():
                self.btn_launch.pack(side="left", padx=4, before=self.lbl_health_hint)
            self._health_ok = False
        else:
            if self.btn_launch.winfo_ismapped():
                self.btn_launch.pack_forget()
            if not log_ok:
                self._set_health(False, "● 로그 폴더 확인 필요")
                self.lbl_health_hint.config(text="MobaXterm 이 세션 로그를 쓰는 폴더를 '로그 폴더'에 지정해 주세요.")
                self._health_ok = None
            else:
                self._set_health(True, "● MobaXterm 정상")
                self.lbl_health_hint.config(text="")
                self._health_ok = True

    def _launch_moba(self):
        import subprocess
        cands = [self.s.get("moba_exe", "")]
        for base in (os.environ.get("ProgramFiles(x86)", r"C:\Program Files (x86)"),
                     os.environ.get("ProgramFiles", r"C:\Program Files")):
            cands += [os.path.join(base, "Mobatek", "MobaXterm", "MobaXterm.exe"),
                      os.path.join(base, "Mobatek", "MobaXterm Personal Edition", "MobaXterm.exe")]
        exe = next((c for c in cands if c and os.path.isfile(c)), None)
        if not exe:
            exe = filedialog.askopenfilename(title="MobaXterm 실행 파일 선택",
                                             filetypes=[("MobaXterm", "*.exe")])
        if exe:
            self.s["moba_exe"] = exe
            settings_mod.save(self.s)
            subprocess.Popen([exe])

    def _pick_moba_dir(self):
        d = filedialog.askdirectory(title="MobaXterm 로그 폴더 선택",
                                    initialdir=self.var_mobalog.get() or os.path.expanduser("~"))
        if d:
            self.var_mobalog.set(d)

    def _make_transport(self):
        """점검/접속에 쓸 연결 객체 (MobaXterm). 실패하면 None."""
        title = self.cb_moba.get()
        if not title:
            messagebox.showwarning(APP_TITLE, "MobaXterm 창을 선택해 주세요.\n"
                                   "(MobaXterm 실행 후 ↻ 를 누르세요)")
            return None
        if not self.var_mobalog.get():
            messagebox.showwarning(APP_TITLE, "MobaXterm 로그 폴더를 지정해 주세요.\n"
                                   "(사용 설명서의 'MobaXterm 로그 설정' 참고)")
            return None
        self.s["moba_window"] = title
        self.s["moba_log_dir"] = self.var_mobalog.get()
        return MobaTransport(title, self.var_mobalog.get(), self.s.get("type_delay_ms", 4),
                             on_warning=lambda m: self.events.put(("status", m)))

    # ================================================================= 실행
    def _credentials(self):
        cust, dev = self._current_device()
        if not dev:
            return "", "", ""
        user, pw = self.reg.credentials(cust, dev["name"])
        ctrl = self._current_controller()
        label = f"{cust}_{dev['name']}" + (f"_{ctrl['node']}" if ctrl else "")
        return user, pw, label

    def _mode_for_login(self):
        _, dev = self._current_device()
        if dev:
            return dev["mode"]
        ans = messagebox.askyesnocancel(APP_TITLE, "장비가 선택되지 않았습니다.\n\n"
                                        "cDOT 장비입니까?\n[예] cDOT   [아니오] 7-Mode")
        if ans is None:
            return None
        return "cdot" if ans else "7mode"

    def _start_login(self):
        mode = self._mode_for_login()
        if not mode:
            return
        self._launch(mode, None, None)

    def _start_run(self, mode, level):
        try:
            items = commands.load(mode, level)
        except OSError as e:
            messagebox.showerror(APP_TITLE, f"명령어 파일을 읽을 수 없습니다.\n{e}")
            return
        if not any(k == "cmd" for k, _ in items):
            messagebox.showwarning(APP_TITLE, "명령어 목록이 비어 있습니다. [명령어 편집]에서 추가해 주세요.")
            return
        cust, dev = self._current_device()
        if not dev:
            messagebox.showwarning(APP_TITLE, "고객사와 시스템을 먼저 골라 주세요.\n\n"
                                   "목록에 없으면 [관리]에서 추가하면 됩니다. 수집한 로그를 MRS 에 올릴 때\n"
                                   "그 고객·장비도 MRS 에 자동으로 등록됩니다.")
            return
        why = self.reg.gone_reason(cust, dev["name"])
        if why:
            messagebox.showwarning(APP_TITLE, why + "\n\nMRS 에서 지웠거나 파기한 고객·장비는 점검할 수 없습니다. "
                                   "다시 쓰려면 MRS 에서 확인한 뒤 [관리]에서 새로 등록해 주세요.", parent=self.root)
            self._refresh_customers()
            return
        c = self.reg.customer(cust) or {}
        ctrl = self._current_controller()
        self.run_info = {"customer": cust, "customer_mrs_id": c.get("mrs_id"), "customer_address": c.get("address", ""),
                         "device": dev["name"], "device_mrs_id": dev.get("mrs_id") if c.get("mrs_id") else None,
                         "mode": mode, "level": level, "model": dev.get("model", ""), "serial": dev.get("serial", ""),
                         "nodes": dev.get("controllers", []), "controller": ctrl or {},
                         "kind_label": f"{commands.MODES[mode]} {commands.LEVELS[level]} ({commands.LEVEL_MRS[level]})",
                         "commands": commands.source(mode, level)}
        self._launch(mode, level, items, box_dir("pending"))

    def _launch(self, mode, level, items, out_dir=None):
        self._save_settings()
        transport = self._make_transport()
        if transport is None:
            return
        user, pw, label = self._credentials()
        ctrl = self._current_controller()
        self._set_busy(True, login_only=level is None)
        self.progress["value"] = 0
        is_moba = True

        def on_event(kind, data):
            self.events.put((kind, data))

        def work():
            try:
                if is_moba:
                    self.events.put(("status", "MobaXterm 창과 로그 파일 확인 중..."))
                    transport.open()
                if hasattr(transport, "start_capture"):
                    transport.start_capture()
                self.runner = Runner(transport, mode, level or "regular", items or [], out_dir,
                                     self.s, on_event, user, pw, label, controller=ctrl)
                if level is None:
                    prompt = self.runner.login()
                    self.events.put(("login_done", prompt))
                else:
                    self.runner.run()
            except Exception as e:
                self.events.put(("error", str(e)))
                self.events.put(("finished", ("시작 실패", None)) if level else ("login_done", None))
            finally:
                if hasattr(transport, "stop_capture"):
                    transport.stop_capture()
                if is_moba:
                    transport.close()

        threading.Thread(target=work, daemon=True).start()

    def _cancel(self):
        if self.runner:
            self.runner.cancel()
            self.lbl_status.config(text="취소하는 중... (Ctrl+C 전송)")

    def _set_busy(self, busy, login_only=False):
        self.busy = busy
        if busy:
            text = ("접속 중" if login_only else "점검 중") + " - 키보드·마우스 사용 금지 (MobaXterm 입력 중)"
            self.banner.config(text=text, bg="#c62828", fg="white")
            self.btn_cancel.state(["!disabled"])
        else:
            self.banner.config(text="대기 중", bg="#e8f0e8", fg="#2e6b2e")
            self.btn_cancel.state(["disabled"])
            self.runner = None
        self._update_buttons()

    def _update_buttons(self):
        _, dev = self._current_device()
        for (mode, _level), b in self.run_buttons.items():
            ok = not self.busy and (dev is None or dev["mode"] == mode)
            b.state(["!disabled"] if ok else ["disabled"])
        for w in (self.btn_login, self.btn_edit, self.cb_customer, self.cb_device, self.cb_ctrl, self.btn_csync):
            w.state(["disabled"] if self.busy else ["!disabled"])
        for w in (self.cb_customer, self.cb_device, self.cb_ctrl):
            if not self.busy:
                w.state(["readonly"])

    # ============================================================ 이벤트 처리
    def _poll_events(self):
        try:
            for _ in range(200):
                kind, data = self.events.get_nowait()
                self._handle(kind, data)
        except queue.Empty:
            pass
        self.root.after(80, self._poll_events)

    def _console_write(self, text):
        text = text.replace("\r\n", "\n").replace("\r", "")
        self.console.config(state="normal")
        self.console.insert("end", text)
        lines = int(self.console.index("end-1c").split(".")[0])
        if lines > CONSOLE_MAX_LINES:
            self.console.delete("1.0", f"{lines - CONSOLE_MAX_LINES}.0")
        self.console.see("end")
        self.console.config(state="disabled")

    def _handle(self, kind, data):
        if kind in ("console", "raw"):
            self._console_write(data)
        elif kind == "status":
            self.lbl_status.config(text=data)
        elif kind == "progress":
            n, total, cmd = data
            self.progress["maximum"] = total
            self.progress["value"] = n - 1
            self.lbl_status.config(text=f"[{n}/{total}]  {cmd}")
        elif kind == "error":
            write_note("점검", data)          # 프롬프트·로그인 못 찾음 등: 마지막 화면 줄과 함께 error.log 에도
            _bring_front(self.root)           # 점검 중 MobaXterm 이 맨 앞이라 안내 창이 그 뒤에 숨지 않게
            messagebox.showerror(APP_TITLE, data, parent=self.root)
        elif kind == "login_done":
            self._set_busy(False)
            self.lbl_status.config(text=f"접속 완료: {data}" if data else "접속 실패")
        elif kind == "finished":
            status, path, started = data if len(data) == 3 else (*data, None)
            self.progress["value"] = self.progress["maximum"] if status.startswith("완료") else self.progress["value"]
            self._set_busy(False)
            info = self.run_info or {}
            self.run_info = None
            if not path:
                self.lbl_status.config(text=f"{status}  →  저장된 파일 없음")
                return
            info["collected_at"] = (started or _dt.datetime.now()).strftime("%Y-%m-%d %H:%M:%S")
            info["run_status"] = status
            # 중간에 끊긴 로그는 자동으로 올리지 않음 (보관함에서 [올리기]를 누르면 올림)
            box.add(path, info, hold=status.startswith("중단"))
            self._show_mrs()
            where = ("인터넷이 연결되어 있으면 곧 MRS 에 자동으로 올립니다." if self.mrs_state else
                     "인터넷이 연결되면 MRS 에 자동으로 올립니다." if self.reg.mrs_token() else
                     "아래 [MRS 연결]에서 한 번 로그인해 두면, 인터넷이 될 때 MRS 에 자동으로 올립니다.")
            self.lbl_status.config(text=f"{status}  →  수집기 보관함에 저장")
            # 수집이 제대로 됐는지 바로 눈으로 확인하도록 미리보기 창을 띄움 (2026-12-15 사용자 지시)
            pv = PreviewDialog(self.root, self, path, note=f"점검 {status} · {info.get('customer', '')} / {info.get('device', '')} "
                               "로그를 수집기 보관함에 저장했습니다. " + ("" if status.startswith("중단") else where))
            # 점검 동안 MobaXterm 창이 맨 앞이었으므로, 미리보기를 MobaXterm 뒤가 아니라 맨 앞으로 가져옴
            if pv.winfo_exists():
                _bring_front(pv)
            if not status.startswith("중단"):
                self._sync_now()
        elif kind == "mrs":
            self._mrs_event(*data)

    # ============================================================ MRS 연결 · 자동 올리기
    def _show_mrs(self):
        h = box.hold_count()
        if not self.reg.mrs_token():
            text, fg, bg = "MRS 연결 안 함", "#666", "#eee"
        elif self.mrs_state:
            mv = self.s.get("mrs_version") or ""
            text, fg, bg = (f"● MRS 연결됨 ({self.s.get('mrs_user') or '-'}" + (f" · MRS v{mv}" if mv else "") + ")",
                            "#1b7f1b", "#e3f4e3")
        elif self.mrs_state is False:
            text, fg, bg = "● 오프라인 (인터넷 연결되면 자동으로 올림)", "#8a5a00", "#fff3d6"
        else:
            text, fg, bg = "MRS 확인 중...", "#666", "#eee"
        self.lbl_mrs.config(text=text, fg=fg, bg=bg)
        c = box.counts()
        parts = [f"수집한 로그: 대기 {c['pending']}건"]
        if c["uploading"] or self.uploading:
            u = self.uploading or {}
            parts.append(f"올리는 중 {max(1, c['uploading'])}건" + (f" ({u.get('device', '')})" if u else ""))
        if h:
            parts.append(f"보류 {h}건")
        if c["error"]:
            parts.append(f"실패 {c['error']}건")
        parts.append(f"올림 완료 {c['sent']}건")
        if c["removed"]:
            parts.append(f"그중 MRS 에서 지워짐 {c['removed']}건")
        if self.last_sent:
            parts.append(f"최근 올림 {self.last_sent}")
        if self.mrs_msg:
            parts.append(self.mrs_msg)
        self.lbl_box.config(text="  ·  ".join(parts))

    def _sync_tick(self):
        try:
            self._sync_now()
        finally:
            sec = max(15, int(self.s.get("sync_seconds") or 60))
            self.root.after(sec * 1000, self._sync_tick)

    def sync_customers(self, done):
        """[고객사 동기화]: 로그는 올리지 않고 MRS 정·부 담당 고객·장비·명령어 목록만 받아 맞춤. 끝나면 done(안내 글)."""
        token = self.reg.mrs_token()
        if not token:
            done("먼저 MRS 에 연결해 주세요.")
            return
        if self.sync_running:
            done("지금 MRS 와 맞추는 중입니다. 잠시 뒤 다시 눌러 주세요.")
            return
        self.sync_running = True
        self._cat_done = done
        url, q, known = self.s.get("mrs_url", ""), self.events, self.reg.known_mrs_ids()

        def work():
            syncer.run(Client(url, token), lambda k, d: q.put(("mrs", (k, d))), True, None, True, known, uploads=False)

        threading.Thread(target=work, daemon=True).start()

    def _sync_now(self, manual=False, only=None):
        """MRS 확인 → (10분에 한 번) 고객·장비·명령어 목록 받기 → 올릴 것을 차례로 올림. 다른 스레드에서 돎."""
        if self.sync_running:
            return
        token = self.reg.mrs_token()
        if not token:
            if manual:
                messagebox.showinfo(APP_TITLE, "먼저 [MRS 연결]에서 MRS 아이디로 한 번 로그인해 주세요.\n"
                                    "그다음부터는 인터넷이 연결될 때마다 자동으로 올립니다.")
            self._show_mrs()
            return
        want_cat = manual or time.monotonic() - self.catalog_at > 600 or not self.catalog_at
        self.sync_running = True
        url = self.s.get("mrs_url", "")
        q = self.events
        known = self.reg.known_mrs_ids() if want_cat else None   # MRS 에 '지운 것 있나' 물어볼 번호

        def work():
            syncer.run(Client(url, token), lambda k, d: q.put(("mrs", (k, d))), want_cat, only, manual, known)

        threading.Thread(target=work, daemon=True).start()

    def _mrs_event(self, kind, data):
        if kind == "online":
            self.mrs_state, self.mrs_msg = True, ""
            u = (data or {}).get("user") or {}
            name = u.get("full_name") or u.get("username")
            mv = (data or {}).get("mrs_version") or ""
            if (name and name != self.s.get("mrs_user")) or mv != self.s.get("mrs_version", ""):
                self.s["mrs_user"] = name or self.s.get("mrs_user", "")
                self.s["mrs_version"] = mv
                self._save_settings()
        elif kind == "catalog":
            self.catalog_at = time.monotonic()
            try:
                nc, nd, ng = self.reg.merge_catalog(data)
                commands.save_mrs_scripts(data.get("cmd_scripts"), data.get("at", ""))
            except Exception as e:
                self.mrs_msg = f"MRS 목록 반영 실패: {e}"
                self._cat_finish(f"동기화 실패: {e}")
            else:
                cs = data.get("customers") or []
                nm = sum(1 for c in cs if c.get("my_role") == "main")
                self._cat_finish(f"동기화 완료 ({_dt.datetime.now():%H:%M}): 정 담당 {nm}곳 · 부 담당 {len(cs) - nm}곳"
                                 + (f" · 새 고객 {nc} · 새 장비 {nd}" if nc or nd else "")
                                 + (f" · MRS 에서 삭제된 것 {ng}" if ng else ""))
                if nc or nd or ng:
                    self.lbl_status.config(text=f"MRS 목록을 받았습니다: 새 고객 {nc} · 새 장비 {nd}"
                                                + (f" · MRS 에서 삭제된 것 {ng} (점검 목록에서 뺌)" if ng else ""))
                if not self.busy:
                    self._refresh_customers(self.cb_customer.get())
        elif kind == "server_check":
            if data.get("new_removed"):
                self.lbl_status.config(text=f"예전에 올린 로그 {data['new_removed']}건이 MRS 에서 지워져 있습니다. 다시 올리지 않습니다 "
                                            "(필요하면 [수집한 로그]에서 골라 [올리기]).")
        elif kind == "uploading":
            self.uploading = data
            self.lbl_status.config(text=f"MRS 에 올리는 중: {data.get('customer', '')} / {data.get('device', '')}")
        elif kind == "sent":
            meta, res = data
            self.uploading = None
            c, e = res.get("customer") or {}, res.get("equipment") or {}
            # MRS 번호를 이 PC 목록과 아직 안 올린 같은 고객·장비 로그에 적어 둠
            self.reg.set_mrs_ids(meta.get("customer"), c.get("id"), meta.get("device"), e.get("id"))
            box.remap(meta.get("customer"), customer_mrs_id=c.get("id"), device=meta.get("device"), device_mrs_id=e.get("id"))
            self.last_sent = _dt.datetime.now().strftime("%H:%M")
            made = [x for x, y in (("고객", c), ("장비", e)) if y.get("created")]
            self.lbl_status.config(text=(f"MRS 에 올림: {c.get('name')} / {e.get('name')}"
                                         + (f" ({'·'.join(made)} 자동 등록)" if made else "")
                                         + (" · 같은 로그가 이미 있어 새로 저장 안 함" if res.get("duplicate") else "")))
            if made and not self.busy:
                self._on_device_change()
        elif kind == "item_error":
            meta, msg = data
            self.uploading = None
            self.mrs_msg = f"올리지 못함: {meta.get('device', '')} - {msg}"
        elif kind == "offline":
            self.mrs_state = False
        elif kind == "auth":
            self.mrs_state, self.mrs_msg = False, f"MRS 로그인 필요: {data}"
        elif kind == "error":
            self.mrs_msg = f"MRS 오류: {data}"
        elif kind == "done":
            if data:
                self.lbl_status.config(text="MRS 와 맞추기 끝")
        if kind in ("offline", "auth", "error"):
            self._cat_finish(f"동기화 실패: {data}" if kind != "offline" else "동기화 실패: MRS 에 연결할 수 없습니다 (인터넷 확인).")
        if kind == "end":
            self.sync_running = False
            self.uploading = None
            self._cat_finish("동기화하지 못했습니다. 잠시 뒤 다시 눌러 주세요.")
        self._show_mrs()

    def _cat_finish(self, msg):
        """[고객사 동기화]를 누른 창에 결과를 한 번만 알림."""
        cb, self._cat_done = getattr(self, "_cat_done", None), None
        if cb:
            self.lbl_status.config(text=msg)
            try:
                cb(msg)
            except tk.TclError:
                pass

    def _open_mrs(self):
        MrsDialog(self.root, self)

    def _open_files(self):
        FileAddDialog(self.root, self)

    def _open_box(self):
        BoxDialog(self.root, self)

    # ================================================================ 설정
    def _open_settings(self):
        SettingsDialog(self.root, self.s, on_save=self._save_settings, reg=self.reg)

    def _save_settings(self):
        self.s["moba_window"] = self.cb_moba.get() or self.s["moba_window"]
        self.s["moba_log_dir"] = self.var_mobalog.get()
        try:
            settings_mod.save(self.s)
        except OSError:
            pass

    def _on_close(self):
        if self.busy and not messagebox.askyesno(APP_TITLE, "점검이 진행 중입니다. 취소하고 종료할까요?"):
            return
        if self.runner:
            self.runner.cancel()
        self.s["geometry"] = self.root.geometry()
        self._save_settings()
        self.root.destroy()


# =============================================================== 고객/장비 관리
MASK = "●●●●●●●●"


class RegistryDialog(tk.Toplevel):
    """고객사·장비(시스템)·컨트롤러 등록/수정/삭제. 장비 ID·비밀번호는 다루지 않는다 (2026-12-16)."""

    def __init__(self, master, reg, on_close, app=None):
        super().__init__(master)
        self.reg = reg
        self.app = app
        self.on_close_cb = on_close
        self.title("고객사 / 시스템 / 컨트롤러 관리 (MRS 목록 + 이 PC 에서 추가)")
        self.geometry("980x600")
        self.transient(master)
        _modal(self)
        self.protocol("WM_DELETE_WINDOW", self._close)

        # 고객사: 위 = 정 담당(+이 PC 에서 넣은 것), 아래 = 부 담당 (사용자 지시 2026-12-16 "정 담당 고객사와 부 담당 고객사를 두칸(위/아래)으로")
        left = ttk.Frame(self)
        left.pack(side="left", fill="y", padx=(8, 4), pady=8)
        lf1 = ttk.LabelFrame(left, text=" 정 담당 고객사 ", padding=6)
        lf1.pack(fill="both", expand=True)
        self.lb_cust = tk.Listbox(lf1, width=22, height=10, exportselection=False)
        self.lb_cust.pack(fill="both", expand=True)
        lf2 = ttk.LabelFrame(left, text=" 부 담당 고객사 ", padding=6)
        lf2.pack(fill="both", expand=True, pady=(6, 0))
        self.lb_sub = tk.Listbox(lf2, width=22, height=10, exportselection=False)
        self.lb_sub.pack(fill="both", expand=True)
        self.lb_cust.bind("<<ListboxSelect>>", lambda e: self._pick_list(self.lb_cust))
        self.lb_sub.bind("<<ListboxSelect>>", lambda e: self._pick_list(self.lb_sub))
        bf = ttk.Frame(left)
        bf.pack(fill="x", pady=(6, 0))
        ttk.Button(bf, text="추가", command=self._add_customer).pack(side="left", expand=True, fill="x")
        ttk.Button(bf, text="삭제", command=self._del_customer).pack(side="left", expand=True, fill="x")
        self.btn_sync = ttk.Button(left, text="고객사 동기화 (MRS)", command=self._sync)
        self.btn_sync.pack(fill="x", pady=(4, 0))
        self.lbl_sync = ttk.Label(left, text="", foreground="#555", wraplength=190)
        self.lbl_sync.pack(fill="x")
        if not (app and app.reg.mrs_token()):
            self.btn_sync.state(["disabled"])
            self.lbl_sync.config(text="MRS 에 연결하면 동기화할 수 있습니다.")

        mid = ttk.LabelFrame(self, text=" 시스템(장비) ", padding=6)
        mid.pack(side="left", fill="y", padx=4, pady=8)
        self.lb_dev = tk.Listbox(mid, width=20, exportselection=False)
        self.lb_dev.pack(fill="y", expand=True)
        self.lb_dev.bind("<<ListboxSelect>>", lambda e: self._show_device())
        bf2 = ttk.Frame(mid)
        bf2.pack(fill="x", pady=(6, 0))
        ttk.Button(bf2, text="새 시스템", command=self._new_device).pack(side="left", expand=True, fill="x")
        ttk.Button(bf2, text="삭제", command=self._del_device).pack(side="left", expand=True, fill="x")

        right = ttk.LabelFrame(self, text=" 시스템 정보 ", padding=8)
        right.pack(side="left", fill="both", expand=True, padx=(4, 8), pady=8)
        self.v_name, self.v_mode = tk.StringVar(), tk.StringVar(value="cdot")
        self.v_user, self.v_pw, self.v_memo = tk.StringVar(), tk.StringVar(), tk.StringVar()
        self.v_showpw = tk.BooleanVar(value=False)
        r = 0
        ttk.Label(right, text="시스템 이름").grid(row=r, column=0, sticky="w", pady=3)
        self.e_name = ttk.Entry(right, textvariable=self.v_name)
        self.e_name.grid(row=r, column=1, columnspan=2, sticky="ew", pady=3)
        r += 1
        ttk.Label(right, text="모드").grid(row=r, column=0, sticky="w", pady=3)
        mf = ttk.Frame(right)
        mf.grid(row=r, column=1, columnspan=2, sticky="w")
        self.rb_modes = [ttk.Radiobutton(mf, text="cDOT", value="cdot", variable=self.v_mode),
                         ttk.Radiobutton(mf, text="7-Mode", value="7mode", variable=self.v_mode)]
        for rb in self.rb_modes:
            rb.pack(side="left", padx=(0, 8))
        r += 1
        # 2026-12-16 사용자: "수집기에 아이디와 패스워드 관리는 없는 것이 나을 듯" → 로그인은 MobaXterm 에서 직접.
        # (아래 칸은 만들기만 하고 화면에 두지 않음 → 예전 코드와 맞물리는 곳만 남김)
        self.e_user = ttk.Entry(right, textvariable=self.v_user)
        self.e_pw = ttk.Entry(right, textvariable=self.v_pw, show="●")
        self.cb_show = ttk.Checkbutton(right, text="표시", variable=self.v_showpw, command=self._toggle_pw_visible)
        self.lbl_login_hint = ttk.Label(right, text="", foreground="#666", wraplength=420)
        ttk.Label(right, text="메모").grid(row=r, column=0, sticky="w", pady=3)
        self.e_memo = ttk.Entry(right, textvariable=self.v_memo)
        self.e_memo.grid(row=r, column=1, columnspan=2, sticky="ew", pady=3)
        r += 1
        # ---- 컨트롤러 목록 (노드명만. 2026-12-16 사용자 "IP를 넣는것을 제거해주고" — 로그인은 MobaXterm 에서 직접 하므로 IP 는 안 씀)
        cf = ttk.LabelFrame(right, text=" 컨트롤러 (노드명) ", padding=4)
        cf.grid(row=r, column=0, columnspan=3, sticky="nsew", pady=(6, 2))
        right.rowconfigure(r, weight=1)
        self.tv = ttk.Treeview(cf, columns=("no", "node"), show="headings", height=6,
                               selectmode="browse")
        for col, text, w in (("no", "#", 36), ("node", "노드명", 300)):
            self.tv.heading(col, text=text)
            self.tv.column(col, width=w, anchor="w", stretch=(col != "no"))
        tsb = ttk.Scrollbar(cf, command=self.tv.yview)
        self.tv["yscrollcommand"] = tsb.set
        self.tv.grid(row=0, column=0, columnspan=6, sticky="nsew")
        tsb.grid(row=0, column=6, sticky="ns")
        self.tv.bind("<<TreeviewSelect>>", lambda e: self._ctrl_selected())
        self.v_cnode, self.v_cip = tk.StringVar(), tk.StringVar()
        ttk.Label(cf, text="노드명").grid(row=1, column=0, sticky="w", pady=(4, 0))
        self.e_cnode = ttk.Entry(cf, textvariable=self.v_cnode, width=16)
        self.e_cnode.grid(row=1, column=1, sticky="ew", pady=(4, 0))
        self.e_cip = ttk.Entry(cf, textvariable=self.v_cip, width=15)        # 화면에 두지 않음 (IP 입력 없앰)
        self.e_cnode.bind("<Return>", lambda _e: self._ctrl_add())
        cbf = ttk.Frame(cf)
        cbf.grid(row=2, column=0, columnspan=7, sticky="w", pady=(4, 0))
        self.btn_cadd = ttk.Button(cbf, text="추가", width=6, command=self._ctrl_add)
        self.btn_cmod = ttk.Button(cbf, text="변경", width=6, command=self._ctrl_mod)
        self.btn_cdel = ttk.Button(cbf, text="삭제", width=6, command=self._ctrl_del)
        for b in (self.btn_cadd, self.btn_cmod, self.btn_cdel):
            b.pack(side="left", padx=(0, 4))
        self.lbl_ccount = ttk.Label(cbf, text="", foreground="#555")
        self.lbl_ccount.pack(side="left", padx=8)
        cf.columnconfigure(1, weight=1)
        cf.columnconfigure(3, weight=1)
        cf.rowconfigure(0, weight=1)
        self.ctrls = []
        self.v_mode.trace_add("write", lambda *_: (self._ctrl_refresh(), self._login_hint()))
        r += 1
        self.lbl_state = ttk.Label(right, text="", foreground="#666", wraplength=300)
        self.lbl_state.grid(row=r, column=0, columnspan=3, sticky="w", pady=(4, 8))
        r += 1
        bf3 = ttk.Frame(right)
        bf3.grid(row=r, column=0, columnspan=3, sticky="e")
        self.btn_unlock = ttk.Button(bf3, text="보기 / 수정", command=self._unlock_device)   # 화면에 두지 않음
        self.btn_save = ttk.Button(bf3, text="저장", command=self._save_device)
        self.btn_save.pack(side="left")
        # [저장] 옆 [화면 닫기] (사용자 지시 2026-12-16)
        self.btn_close = ttk.Button(bf3, text="화면 닫기", command=self._close)
        self.btn_close.pack(side="left", padx=(6, 0))
        right.columnconfigure(1, weight=1)
        ttk.Label(right, text="장비 ID·비밀번호는 수집기에 저장하지 않습니다. MobaXterm 에서 직접 로그인한 뒤 "
                              "수집기에서 [평시/상세 점검]을 누르세요.",
                  foreground="#1a4fa0", wraplength=420).grid(row=r + 1, column=0, columnspan=3,
                                                              sticky="w", pady=(8, 0))
        self.editing = None       # 수정 중인 기존 장비 이름 (None = 새 장비)
        self.unlocked = False     # 이 장비에 대해 비밀번호 확인을 마쳤는지
        self.add_only = False     # 등록된 장비: 비밀번호 없이 컨트롤러 추가만 가능
        self._login_hint()
        self._load_customers()

    # ------------------------------------------------------------ 공용
    def _confirm(self, why):
        return True                 # 2026-12-16: 프로그램 비밀번호 없앰 (삭제는 바로 앞의 '삭제할까요?' 확인으로 충분)

    def _login_hint(self):
        if not hasattr(self, "lbl_login_hint"):
            return
        return
        self.lbl_login_hint.config(text=(
            "7-Mode 콘솔: root 만 있으면 비밀번호만 묻습니다 → ID 는 비워 두어도 됩니다(물으면 root 로 로그인). "
            "다른 관리자 계정으로 들어가려면 ID 를 넣으세요." if self.v_mode.get() == "7mode" else
            "cDOT 콘솔: login: 과 Password: 를 모두 묻습니다 → ID(보통 admin)와 비밀번호를 넣으세요."))

    def _sel(self, lb):
        if lb is self.lb_cust:                 # 고객사는 위·아래 두 칸 중 고른 쪽
            return self._cust()
        s = lb.curselection()
        return lb.get(s[0]) if s else None

    def _cust(self):
        for lb in (self.lb_cust, self.lb_sub):
            s = lb.curselection()
            if s:
                return lb.get(s[0])
        return None

    def _pick_list(self, lb):
        other = self.lb_sub if lb is self.lb_cust else self.lb_cust
        if lb.curselection():
            other.selection_clear(0, "end")
        self._load_devices()

    def _sync(self):
        """[고객사 동기화]: MRS 의 정·부 담당 고객·장비를 지금 받아 맞춤 (로그 올리기는 하지 않음)."""
        if not (self.app and self.app.reg.mrs_token()):
            return
        self.btn_sync.state(["disabled"])
        self.lbl_sync.config(text="MRS 에서 고객사 목록을 받는 중...")
        keep = self._cust()

        def done(msg):
            if not self.winfo_exists():
                return
            self.btn_sync.state(["!disabled"])
            self.lbl_sync.config(text=msg)
            self._load_customers(keep)

        self.app.sync_customers(done)

    def _set_fields(self, editable, secret_visible):
        st = ["!disabled"] if editable else ["disabled"]
        for w in (self.e_name, self.e_memo, *self.rb_modes, self.e_cnode, self.e_cip,
                  self.btn_cadd, self.btn_cmod, self.btn_cdel):
            w.state(st)
        self.ctrl_editable = editable
        sst = ["!disabled"] if secret_visible else ["disabled"]
        for w in (self.e_user, self.e_pw, self.cb_show):
            w.state(sst)
        self.btn_save.state(["!disabled"] if editable else ["disabled"])

    # ------------------------------------------------------------ 컨트롤러
    def _ctrl_refresh(self):
        if not hasattr(self, "tv"):
            return
        self.tv.delete(*self.tv.get_children())
        for i, c in enumerate(self.ctrls, 1):
            self.tv.insert("", "end", iid=str(i - 1), values=(i, c["node"]))
        mode = self.v_mode.get()
        hi = MAX_CONTROLLERS.get(mode, 24)
        need = "2개 필수" if mode == "7mode" else f"최대 {hi}개"
        self.lbl_ccount.config(text=f"{len(self.ctrls)} / {hi}  ({'7-Mode' if mode == '7mode' else 'cDOT'}: {need})")

    def _ctrl_selected(self):
        sel = self.tv.selection()
        if sel:
            c = self.ctrls[int(sel[0])]
            self.v_cnode.set(c["node"])

    def _ctrl_input(self, keep_ip=""):
        """노드명만 받음. IP 는 입력하지 않음 (MRS 에서 받은 관리 IP 가 있으면 그대로 둠, 화면에는 안 보임)."""
        node = self.v_cnode.get().strip()
        if not node:
            messagebox.showwarning("컨트롤러", "노드명을 입력해 주세요.", parent=self)
            return None
        return {"node": node, "ip": keep_ip}

    def _ctrl_add(self):
        if not (getattr(self, "ctrl_editable", False) or self.add_only):
            return
        hi = MAX_CONTROLLERS.get(self.v_mode.get(), 24)
        if len(self.ctrls) >= hi:
            messagebox.showwarning("컨트롤러", f"이 모드는 컨트롤러를 최대 {hi}개까지 등록합니다.", parent=self)
            return
        c = self._ctrl_input()
        if not c:
            return
        if any(x["node"].lower() == c["node"].lower() for x in self.ctrls):
            messagebox.showwarning("컨트롤러", "같은 노드명이 이미 있습니다.", parent=self)
            return
        self.ctrls.append(c)
        self.v_cnode.set("")
        self.v_cip.set("")
        self._ctrl_refresh()

    def _ctrl_mod(self):
        sel = self.tv.selection()
        if not sel or not getattr(self, "ctrl_editable", False):
            return
        c = self._ctrl_input(self.ctrls[int(sel[0])].get("ip", ""))
        if c:
            self.ctrls[int(sel[0])] = c
            self._ctrl_refresh()

    def _ctrl_del(self):
        sel = self.tv.selection()
        if sel and getattr(self, "ctrl_editable", False):
            del self.ctrls[int(sel[0])]
            self._ctrl_refresh()

    def _toggle_pw_visible(self):
        self.e_pw.config(show="" if self.v_showpw.get() else "●")

    # ------------------------------------------------------------ 목록
    def _load_customers(self, select=None):
        picked = False
        for lb, role in ((self.lb_cust, "main"), (self.lb_sub, "sub")):
            lb.delete(0, "end")
            for i, n in enumerate(self.reg.role_customers(role)):
                lb.insert("end", n)
                c = self.reg.customer(n) or {}
                if c.get("gone") or c.get("not_mine"):      # MRS 에서 삭제됨 / 받은 목록에 없음 → 회색 (점검 화면에는 안 보임)
                    lb.itemconfig(i, fg="#999999")
                if n == select and not picked:
                    lb.selection_set(i)
                    lb.see(i)
                    picked = True
        if not picked and select is None:
            for lb in (self.lb_cust, self.lb_sub):
                if lb.size():
                    lb.selection_set(0)
                    break
        self._load_devices()

    def _load_devices(self, select=None):
        self.lb_dev.delete(0, "end")
        cust = self._sel(self.lb_cust)
        for i, d in enumerate(self.reg.devices(cust) if cust else []):
            self.lb_dev.insert("end", d["name"])
            if d.get("gone"):
                self.lb_dev.itemconfig(i, fg="#999999")
            if d["name"] == select:
                self.lb_dev.selection_set(i)
        self._show_device()

    def _show_device(self):
        self._show_device_inner()
        self.v_cnode.set("")
        self.v_cip.set("")
        self._ctrl_refresh()

    def _show_device_inner(self):
        """선택한 장비를 '가려진 상태'로 보여준다."""
        cust, name = self._sel(self.lb_cust), self._sel(self.lb_dev)
        d = self.reg.device(cust, name) if cust and name else None
        self.editing = name if d else None
        self.unlocked = False
        self.v_showpw.set(False)
        self._toggle_pw_visible()
        if d:
            has = self.reg.has_credentials(cust, name)
            self.v_name.set(d["name"])
            self.v_mode.set(d["mode"])
            self.v_memo.set(d.get("memo", ""))
            self.v_user.set(MASK if has else "")
            self.v_pw.set(MASK if has else "")
            self.ctrls = [dict(c) for c in d.get("controllers", [])]
            self._set_fields(editable=True, secret_visible=False)
            self.unlocked = True        # 2026-12-16: 비밀번호 없이 바로 고침
            self.add_only = False
            c = self.reg.customer(cust) or {}
            mrs = (f"MRS 장비 #{d['mrs_id']}" if d.get("mrs_id") and c.get("mrs_id") else
                   "MRS 미등록 (이 장비 로그를 올릴 때 MRS 에 자동 등록)")
            if c.get("gone") or d.get("gone"):
                mrs += f"  ·  {c.get('gone') or d.get('gone')} → 점검 화면에서 뺐습니다. 필요 없으면 [삭제]."
            elif c.get("not_mine"):
                mrs += "  ·  내가 정 담당인 고객이 아니어서 점검 화면에서 뺐습니다."
            self.lbl_state.config(text="고친 뒤 [저장]. 컨트롤러(노드)는 계속 추가할 수 있습니다.\n" + mrs)
        else:
            self.add_only = False
            for v in (self.v_name, self.v_user, self.v_pw, self.v_memo):
                v.set("")
            self.ctrls = []
            self.v_mode.set("cdot")
            self._set_fields(editable=bool(cust), secret_visible=False)
            self.btn_unlock.state(["disabled"])
            self.lbl_state.config(text="새 시스템 정보와 컨트롤러를 입력하고 [저장]" if cust else
                                  "왼쪽에서 고객사를 먼저 추가/선택하세요.")

    # ------------------------------------------------------------ 동작
    def _unlock_device(self):
        cust, name = self._sel(self.lb_cust), self.editing
        if not (cust and name) or not self._confirm(f"'{name}' 장비의 계정 정보를 보거나 수정합니다."):
            return
        user, pw = self.reg.credentials(cust, name)
        self.v_user.set(user)
        self.v_pw.set(pw)
        self.unlocked = True
        self.add_only = False
        self._set_fields(editable=True, secret_visible=True)
        self._ctrl_refresh()
        self.lbl_state.config(text="확인됨: 수정 후 [저장] 하세요. (창을 닫거나 다른 장비를 고르면 다시 가려집니다)")

    def _add_customer(self):
        name = SimpleInput.ask(self, "고객사 추가", "고객사 이름")
        if name:
            try:
                self.reg.add_customer(name)
            except ValueError as e:
                messagebox.showwarning("고객사 추가", str(e), parent=self)
                return
            self._load_customers(name.strip())

    def _del_customer(self):
        cust = self._sel(self.lb_cust)
        if not cust:
            return
        if not messagebox.askyesno("고객사 삭제", f"'{cust}' 고객사와 등록된 장비·계정을 모두 "
                                   "삭제할까요?", parent=self):
            return
        if self._confirm(f"'{cust}' 고객사를 삭제합니다."):
            self.reg.delete_customer(cust)
            self._load_customers()

    def _new_device(self):
        self.lb_dev.selection_clear(0, "end")
        self._show_device()

    def _del_device(self):
        cust, name = self._sel(self.lb_cust), self._sel(self.lb_dev)
        if not (cust and name):
            return
        if not messagebox.askyesno("장비 삭제", f"'{name}' 장비와 계정 정보를 삭제할까요?", parent=self):
            return
        if self._confirm(f"'{name}' 장비를 삭제합니다."):
            self.reg.delete_device(cust, name)
            self._load_devices()

    def _save_device(self):
        """새 장비 등록·컨트롤러 추가는 비밀번호를 묻지 않음. 내용 수정은 [보기 / 수정]에서 비밀번호 확인을 한 번 거친 뒤에만.
        (2026-12-15 사용자 지시: "등록시에는 패스워드 입력 없게 / 아이디 또는 패스워드 변경시와 내용 수정시에는 패스워드 입력")"""
        cust = self._sel(self.lb_cust)
        if not cust:
            return
        # 노드명을 넣고 [추가] 없이 바로 [저장]을 눌러도 그 컨트롤러를 넣어 줌
        if self.v_cnode.get().strip():
            n = len(self.ctrls)
            self._ctrl_add()
            if len(self.ctrls) == n:
                return
        is_edit = self.editing is not None
        if is_edit and not self.unlocked:
            if not self.add_only:
                return
            d = self.reg.device(cust, self.editing) or {}
            old = d.get("controllers", [])
            if self.ctrls[:len(old)] != old:          # 추가가 아닌 변경은 [보기 / 수정] 필요
                messagebox.showinfo("장비 저장", "컨트롤러를 바꾸거나 지우려면 [보기 / 수정]을 눌러 주세요.", parent=self)
                return
            if self.ctrls == old:
                self.lbl_state.config(text="바뀐 것이 없습니다. 노드명과 IP 를 넣고 [추가] 또는 [저장]을 누르세요.")
                return
            try:
                self.reg.save_device(cust, d["name"], d["mode"], memo=d.get("memo", ""), old_name=self.editing,
                                     controllers=self.ctrls)              # ID·비밀번호는 그대로 (None)
            except Exception as e:
                messagebox.showwarning("장비 저장", str(e), parent=self)
                return
            self._load_devices(d["name"])
            self.lbl_state.config(text=f"컨트롤러를 추가했습니다 ({len(self.ctrls)}개). 계속 추가할 수 있습니다.")
            return
        try:
            self.reg.save_device(cust, self.v_name.get(), self.v_mode.get(),
                                 memo=self.v_memo.get(), old_name=self.editing,
                                 controllers=self.ctrls)
        except Exception as e:
            messagebox.showwarning("장비 저장", str(e), parent=self)
            return
        name = self.v_name.get().strip()
        self._load_devices(name)
        self.lbl_state.config(text=("저장했습니다. " if is_edit else "등록했습니다. ") +
                              "컨트롤러(노드)는 계속 추가할 수 있습니다.")

    def _close(self):
        for v in (self.v_user, self.v_pw):
            v.set("")
        self.grab_release()
        self.destroy()
        self.on_close_cb()


class RetargetDialog(tk.Toplevel):
    """올릴 곳(고객·장비) 고르기. 점검 화면과 같은 목록(정 담당 + 이 PC 에서 넣은 것, 삭제된 것 빼고)."""
    @classmethod
    def ask(cls, master, reg, meta):
        d = cls(master, reg, meta)
        master.wait_window(d)
        return d.value

    def __init__(self, master, reg, meta):
        super().__init__(master)
        self.reg, self.value = reg, None
        self.title("올릴 곳 바꾸기")
        self.transient(master)
        self.resizable(False, False)
        f = ttk.Frame(self, padding=12)
        f.pack()
        ttk.Label(f, text=f"지금: {meta.get('customer', '')} / {meta.get('device', '')}\n"
                          f"{meta.get('error', '')}", foreground="#666", wraplength=380).grid(row=0, column=0, columnspan=2, sticky="w")
        ttk.Label(f, text="고객사").grid(row=1, column=0, sticky="w", pady=(8, 2))
        self.cb_c = ttk.Combobox(f, state="readonly", width=34, values=reg.usable_customers())
        self.cb_c.grid(row=1, column=1, pady=(8, 2))
        ttk.Label(f, text="시스템").grid(row=2, column=0, sticky="w", pady=2)
        self.cb_d = ttk.Combobox(f, state="readonly", width=34)
        self.cb_d.grid(row=2, column=1, pady=2)
        self.cb_c.bind("<<ComboboxSelected>>", lambda e: self._devs())
        bf = ttk.Frame(f)
        bf.grid(row=3, column=0, columnspan=2, pady=(10, 0))
        ttk.Button(bf, text="바꾸고 올리기", command=self._ok).pack(side="left", padx=4)
        ttk.Button(bf, text="취소", command=self.destroy).pack(side="left", padx=4)
        _center(self, master)
        _modal(self)

    def _devs(self):
        names = [d["name"] for d in self.reg.usable_devices(self.cb_c.get())]
        self.cb_d["values"] = names
        self.cb_d.set(names[0] if len(names) == 1 else "")

    def _ok(self):
        c, d = self.cb_c.get(), self.cb_d.get()
        if not (c and d):
            messagebox.showinfo("올릴 곳 바꾸기", "고객사와 시스템을 골라 주세요.", parent=self)
            return
        self.value = (c, d)
        self.destroy()


class SimpleInput(tk.Toplevel):
    @classmethod
    def ask(cls, master, title, label):
        d = cls(master, title, label)
        master.wait_window(d)
        return d.value

    def __init__(self, master, title, label):
        super().__init__(master)
        self.value = None
        self.title(title)
        self.transient(master)
        self.resizable(False, False)
        ttk.Label(self, text=label).pack(padx=12, pady=(12, 4), anchor="w")
        self.v = tk.StringVar()
        e = ttk.Entry(self, textvariable=self.v, width=30)
        e.pack(padx=12)
        e.focus_set()
        e.bind("<Return>", lambda _e: self._ok())
        bf = ttk.Frame(self)
        bf.pack(pady=10)
        ttk.Button(bf, text="확인", command=self._ok).pack(side="left", padx=4)
        ttk.Button(bf, text="취소", command=self.destroy).pack(side="left", padx=4)
        _center(self, master)
        _modal(self)

    def _ok(self):
        self.value = self.v.get().strip()
        self.destroy()


class MrsDialog(tk.Toplevel):
    """MRS 주소 + MRS 아이디·비밀번호로 연결 → 수집기 열쇠를 받아 암호화 보관.
    2026-12-16 사용자: "수집기에서는 아이디 패스워드로 연결되게 해주고 연결되어 있는 상태일때는 아이디 패스워드 입력칸은 디저블…
    MRS연결이 되면 고객사 싱크를 맞추도록 버튼을 제공" → 메일 인증 코드 없음, 연결 중에는 칸을 잠그고 [고객사 동기화]."""

    def __init__(self, master, app):
        super().__init__(master)
        self.app = app
        self.title("MRS 연결")
        self.transient(master)
        self.resizable(False, False)
        f = ttk.Frame(self, padding=14)
        f.pack(fill="both")
        self.v_url = tk.StringVar(value=app.s.get("mrs_url", ""))
        self.v_id, self.v_pw = tk.StringVar(), tk.StringVar()
        on = bool(app.reg.mrs_token())
        self.on = on
        mv = app.s.get("mrs_version") or ""
        ttk.Label(f, text=(f"연결됨: {app.s.get('mrs_user') or '-'}" + (f"   (MRS v{mv})" if mv else "")) if on
                  else "아직 MRS 에 연결하지 않았습니다.", font=(FONT[0], FONT[1], "bold")).grid(row=0, column=0, columnspan=2, sticky="w")
        ttk.Label(f, text=f"수집기 v{VERSION}", foreground="#666").grid(row=0, column=1, sticky="e")
        ttk.Label(f, text="MRS 주소").grid(row=1, column=0, sticky="w", pady=(10, 3))
        self.e_url = ttk.Entry(f, textvariable=self.v_url, width=38)
        self.e_url.grid(row=1, column=1, sticky="w", pady=(10, 3))
        ttk.Label(f, text="MRS 아이디").grid(row=2, column=0, sticky="w", pady=3)
        self.e_id = ttk.Entry(f, textvariable=self.v_id, width=24)
        self.e_id.grid(row=2, column=1, sticky="w", pady=3)
        ttk.Label(f, text="MRS 비밀번호").grid(row=3, column=0, sticky="w", pady=3)
        self.e_pw = ttk.Entry(f, textvariable=self.v_pw, show="●", width=24)
        self.e_pw.grid(row=3, column=1, sticky="w", pady=3)
        self.e_pw.bind("<Return>", lambda _e: self._connect())
        ttk.Label(f, text="MRS 아이디·비밀번호로 연결합니다 (메일 인증 코드 없음). 연결하면 MRS 가 계정 메일로 알림을 보냅니다.\n"
                          "비밀번호는 저장하지 않고, MRS 가 준 수집기 열쇠만 이 PC 의 윈도우 사용자 보호로 암호화해 둡니다.\n"
                          "다른 계정으로 바꾸려면 [연결 끊기] 뒤 다시 연결하세요. MRS [오프라인 수집함]에서도 끊을 수 있습니다.",
                  foreground="#1a4fa0", justify="left").grid(row=4, column=0, columnspan=2, sticky="w", pady=(8, 0))
        self.msg = ttk.Label(f, text="", foreground="#b00020", wraplength=440)
        self.msg.grid(row=5, column=0, columnspan=2, sticky="w", pady=(6, 0))
        bf = ttk.Frame(f)
        bf.grid(row=9, column=0, columnspan=2, sticky="e", pady=(10, 0))
        if on:
            self.v_id.set(app.s.get("mrs_login") or app.s.get("mrs_user") or "")
            self.v_pw.set("●●●●●●")
            for e in (self.e_url, self.e_id, self.e_pw):
                e.state(["disabled"])              # 연결 중에는 주소·아이디·비밀번호를 바꿀 수 없음
            self.btn_sync = ttk.Button(bf, text="고객사 동기화", command=self._sync)
            self.btn_sync.pack(side="left", padx=4)
            ttk.Button(bf, text="연결 끊기", command=self._disconnect).pack(side="left", padx=4)
        else:
            ttk.Button(bf, text="연결", command=self._connect).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="left")
        _modal(self)
        (self.e_id if not on else self.btn_sync).focus_set()

    def _say(self, text, color="#b00020"):
        self.msg.config(text=text, foreground=color)
        self.update_idletasks()

    def _sync(self):
        self.btn_sync.state(["disabled"])
        self._say("MRS 에서 정·부 담당 고객사 목록을 받는 중...", "#1a4fa0")

        def done(msg):
            if self.winfo_exists():
                self.btn_sync.state(["!disabled"])
                self._say(msg, "#1b7f1b" if msg.startswith("동기화 완료") else "#b00020")

        self.app.sync_customers(done)

    def _connect(self):
        url, uid, pw = self.v_url.get().strip(), self.v_id.get().strip(), self.v_pw.get()
        if not (url and uid and pw):
            self._say("MRS 주소, 아이디, 비밀번호를 모두 넣어 주세요.")
            return
        self._say("MRS 에 연결하는 중...", "#1a4fa0")
        try:
            r = Client(url).connect(uid, pw)
        except MrsError as e:
            self.v_pw.set("")
            self._say(str(e))
            return
        self.v_pw.set("")
        u = r.get("user") or {}
        self.app.s["mrs_url"] = url
        self.app.s["mrs_login"] = uid
        self.app.s["mrs_user"] = u.get("full_name") or u.get("username") or uid
        self.app._save_settings()
        self.app.reg.set_mrs_token(r["token"], self.app.s["mrs_user"])
        self.app.mrs_state, self.app.catalog_at = None, 0
        self.app._sync_now()
        messagebox.showinfo("MRS 연결", f"{self.app.s['mrs_user']} 님으로 연결했습니다.\n\n"
                            "MRS 의 정·부 담당 고객·장비와 명령어 목록을 받아 오고, 보관함의 로그를 올립니다.\n"
                            "앞으로는 인터넷이 연결될 때마다 자동으로 올립니다. 목록은 [고객사 동기화]로 언제든 다시 받습니다.", parent=self)
        self.destroy()

    def _disconnect(self):
        if not messagebox.askyesno("MRS 연결 끊기", "이 PC 의 MRS 연결을 끊을까요?\n"
                                   "보관함의 로그는 남고, 다시 연결하면 그때 올립니다.", parent=self):
            return
        tok = self.app.reg.mrs_token()
        try:
            Client(self.app.s.get("mrs_url", ""), tok).revoke_self()
        except MrsError:
            pass                       # 오프라인이면 MRS 화면에서 끊을 수 있음
        self.app.reg.clear_mrs_token()
        self.app.s["mrs_user"] = ""
        self.app.s["mrs_version"] = ""
        self.app._save_settings()
        self.app.mrs_state = None
        self.app._show_mrs()
        self.destroy()


# =============================================================== 수집기 보관함 창
class BoxDialog(tk.Toplevel):
    """수집한 로그 목록 (수집기 보관함): 로그마다 MRS 올림 상태와 수집 확인 요약. 더블클릭 = 미리보기.
    2026-12-15 사용자 지시: "수집된 로그 리스트도 볼수 있게", "업로드 되었는지 안되었는지 진행중인지도 표시"."""

    COLS = (("state", "MRS 올림 상태", 150), ("cust", "고객", 120), ("dev", "장비", 110), ("kind", "점검", 120),
            ("at", "수집 시각", 130), ("check", "수집 확인", 230), ("note", "결과 / 오류", 260))

    def __init__(self, master, app):
        super().__init__(master)
        self.app = app
        self.title("수집한 로그")
        self.geometry("1120x500")
        self.transient(master)
        top = ttk.Frame(self, padding=(8, 8, 8, 0))
        top.pack(fill="x")
        ttk.Label(top, text="점검 로그는 이 PC 의 수집기 안에 보관됩니다. 인터넷이 연결되면 '대기' 로그를 MRS 에 자동으로 올립니다. "
                            "줄을 두 번 누르면 미리보기로 수집 내용을 확인할 수 있습니다.", foreground="#1a4fa0").pack(anchor="w")
        self.lbl_count = tk.Label(top, text="", anchor="w", font=(FONT[0], FONT[1], "bold"))
        self.lbl_count.pack(anchor="w", pady=(4, 0))
        f = ttk.Frame(self, padding=8)
        f.pack(fill="both", expand=True)
        self.tv = ttk.Treeview(f, columns=[c[0] for c in self.COLS], show="headings", selectmode="extended")
        for key, text, w in self.COLS:
            self.tv.heading(key, text=text)
            self.tv.column(key, width=w, anchor="w")
        for st, color in box.STATE_COLORS.items():
            self.tv.tag_configure(st, foreground=color)
        self.tv.tag_configure("uploading", foreground=box.STATE_COLORS["uploading"], background="#e8f0ff")
        sb = ttk.Scrollbar(f, command=self.tv.yview)
        self.tv["yscrollcommand"] = sb.set
        sb.pack(side="right", fill="y")
        self.tv.pack(fill="both", expand=True)
        self.tv.bind("<Double-1>", lambda e: self._preview())
        bf = ttk.Frame(self, padding=(8, 0, 8, 8))
        bf.pack(fill="x")
        ttk.Button(bf, text="미리보기", command=self._preview).pack(side="left")
        ttk.Button(bf, text="로그 열기", command=self._open_file).pack(side="left", padx=4)
        ttk.Button(bf, text="폴더 열기", command=lambda: open_in_editor(os.path.dirname(box_dir("pending")))).pack(side="left")
        ttk.Button(bf, text="올리기", command=self._upload).pack(side="left", padx=4)
        ttk.Button(bf, text="올릴 곳 바꾸기", command=self._retarget).pack(side="left")
        ttk.Button(bf, text="삭제", command=self._delete).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="right")
        ttk.Button(bf, text="새로 고침", command=self._load).pack(side="right", padx=4)
        self.rows = {}
        self._load()
        self.after(2000, self._auto)

    def _auto(self):
        if self.winfo_exists():
            self._load()
            self.after(2000, self._auto)

    def _load(self):
        sel = set(self.tv.selection())
        self.tv.delete(*self.tv.get_children())
        self.rows = {}
        c = box.counts()
        busy = self.app.sync_running
        self.lbl_count.config(text=f"대기 {c['pending']}건   ·   올리는 중 {c['uploading']}건   ·   보류 {c['hold']}건   ·   "
                                   f"실패 {c['error']}건   ·   올림 완료 {c['sent']}건"
                                   + (f" (그중 MRS 에서 지워짐 {c['removed']}건)" if c["removed"] else "")
                                   + ("      (지금 MRS 와 맞추는 중...)" if busy else ""))
        for kind in ("pending", "sent"):
            its = box.items(kind)
            if kind == "sent":
                its = its[-300:][::-1]
            for jp, m in its:
                st = m.get("state", "pending")
                res = m.get("result") or {}
                if st == "removed":
                    note = (f"{m.get('sent_at', '')} 올림 · {m.get('removed_seen_at', '')} 확인: MRS 에서 지워짐 "
                            "(자동으로 다시 올리지 않음, 필요하면 골라서 [올리기])")
                elif st in ("sent", "dup"):
                    cu, e = res.get("customer") or {}, res.get("equipment") or {}
                    made = [x for x, y in (("고객", cu), ("장비", e)) if y.get("created")]
                    note = f"{m.get('sent_at', '')} 올림" + (f" · {'·'.join(made)} 자동 등록" if made else "") + \
                           ("" if not res.get("warnings") else " · " + " / ".join(res["warnings"])[:200])
                elif st == "uploading":
                    note = f"{m.get('last_try', '')} 부터 올리는 중"
                else:
                    note = m.get("error", "")
                label = box.STATES.get(st, st)
                if st == "pending" and m.get("tries"):
                    label += f" · {m['tries']}번 시도"
                self.tv.insert("", "end", iid=jp, tags=(st,),
                               values=(("⟳ " if st == "uploading" else "✔ " if st in ("sent", "dup") else
                                        "✖ " if st == "removed" else "") + label,
                                       m.get("customer", ""), m.get("device", ""), m.get("kind_label", ""),
                                       m.get("collected_at", ""), m.get("check", ""), note))
                self.rows[jp] = (kind, m)
        for i in sel & set(self.rows):
            self.tv.selection_add(i)

    def _picked(self):
        return [(jp, *self.rows[jp]) for jp in self.tv.selection() if jp in self.rows]

    def _preview(self):
        for jp, _k, _m in self._picked()[:1]:
            PreviewDialog(self, self.app, box.log_path(jp))
            return
        messagebox.showinfo("수집한 로그", "미리 볼 로그를 골라 주세요.", parent=self)

    def _open_file(self):
        for jp, _k, _m in self._picked()[:1]:
            open_in_editor(box.log_path(jp))

    def _upload(self):
        """고른 로그를 MRS 에 올림. 이미 올린 로그(MRS 에서 지워진 것 등)도 골라서 다시 올릴 수 있음 (2026-12-16 사용자 요청
        "추가로 올리고 싶으면 재선텍하여 올릴수 있게"). 자동으로는 다시 올리지 않음."""
        picked = self._picked()
        p = [(jp, m) for jp, k, m in picked if k == "pending" and m.get("state") != "uploading"]
        again = [(jp, m) for jp, k, m in picked if k == "sent"]
        if not p and not again:
            messagebox.showinfo("수집한 로그", "올릴 로그를 골라 주세요.", parent=self)
            return
        if again:
            gone = sum(1 for _jp, m in again if m.get("state") == "removed")
            msg = (f"이미 올린 로그 {len(again)}건을 다시 올릴까요?"
                   + (f"\n\n그중 {gone}건은 MRS 에서 지워진 로그라 새로 저장됩니다." if gone else "")
                   + ("\n\nMRS 에 아직 있는 로그는 같은 파일로 보고 새로 저장하지 않습니다." if gone < len(again) else ""))
            if not messagebox.askyesno("다시 올리기", msg, parent=self):
                again = []
        for jp, m in p:
            if m.get("state") in ("hold", "error", "same"):
                box.release(jp, m)
        for jp, m in again:
            box.reupload(jp, m)
        if p or again:
            self.app._sync_now(manual=True)
        self._load()

    def _retarget(self):
        """아직 안 올린 로그를 다른 고객·장비로 (MRS 에서 지운 장비로 가던 로그 등, 2026-12-16)."""
        p = [(jp, m) for jp, k, m in self._picked() if k == "pending" and m.get("state") != "uploading"]
        if not p:
            messagebox.showinfo("수집한 로그", "아직 안 올린 로그(대기·보류·실패)를 골라 주세요.", parent=self)
            return
        reg = self.app.reg
        got = RetargetDialog.ask(self, reg, p[0][1])
        if not got:
            return
        cust, dev = got
        c, d = reg.customer(cust) or {}, reg.device(cust, dev) or {}
        for jp, m in p:
            box.retarget(jp, m, cust, c.get("mrs_id"), dev, d.get("mrs_id"),
                         {"mode": d.get("mode", m.get("mode")), "nodes": d.get("controllers", []),
                          "model": d.get("model", ""), "serial": d.get("serial", "")})
        self.app._sync_now(manual=True)
        self._load()

    def _delete(self):
        p = self._picked()
        if not p:
            return
        if any(m.get("state") == "uploading" for _jp, _k, m in p):
            messagebox.showinfo("수집한 로그", "지금 MRS 에 올리는 중인 로그는 지울 수 없습니다.", parent=self)
            return
        unsent = [1 for _jp, k, _m in p if k == "pending"]
        msg = f"고른 {len(p)}건을 이 PC 에서 지울까요?" + ("\n\nMRS 에 아직 올리지 않은 로그가 있습니다. 지우면 되살릴 수 없습니다." if unsent else "")
        if not messagebox.askyesno("수집한 로그 삭제", msg, parent=self):
            return
        if unsent and not messagebox.askyesno("수집한 로그 삭제", "정말 지울까요? MRS 에 올리지 않은 로그는 되살릴 수 없습니다.",
                                              icon="warning", default="no", parent=self):
            return
        for jp, _k, _m in p:
            box.delete(jp)
        self.app._show_mrs()
        self._load()


class FileAddDialog(tk.Toplevel):
    """PC 폴더의 NetApp 자료(AutoSupport · 성능 아카이브 · perfstat/perf_status 텍스트)를 골라 보관함에 담음 → 인터넷이 되면 MRS 에 자동으로.
    2026-12-15 사용자 요청: "로컬 디렉토리에서 로컬MRS수집기에 넷앱스토리지에서 나오는 perf_status나 아카이브 자료, 오토서포트자료 들을 등록"."""

    COLS = (("file", "파일 / 폴더", 300), ("kind", "종류 (자동 판단)", 230), ("size", "크기", 90), ("st", "상태", 260))

    def __init__(self, master, app):
        super().__init__(master)
        self.app = app
        self.title("NetApp 자료 파일 등록")
        self.geometry("940x460")
        self.transient(master)
        self.paths, self.busy, self.q = [], False, queue.Queue()
        top = ttk.Frame(self, padding=(10, 10, 10, 0))
        top.pack(fill="x")
        ttk.Label(top, text="AutoSupport(body.7z 또는 푼 폴더) · 성능 아카이브(perf_archive.7z 등) · perfstat / perf_status 텍스트를 "
                            "골라 아래 고객·시스템의 자료로 수집기 보관함에 담습니다. 인터넷이 연결되면 MRS 에 자동으로 올립니다.",
                  foreground="#1a4fa0", wraplength=900, justify="left").pack(anchor="w")
        f1 = ttk.Frame(top)
        f1.pack(fill="x", pady=(8, 0))
        ttk.Label(f1, text="고객사").pack(side="left")
        self.cb_c = ttk.Combobox(f1, state="readonly", width=22, values=app.reg.customers())
        self.cb_c.pack(side="left", padx=4)
        self.cb_c.bind("<<ComboboxSelected>>", lambda e: self._devs())
        ttk.Label(f1, text="시스템").pack(side="left", padx=(10, 0))
        self.cb_d = ttk.Combobox(f1, state="readonly", width=22)
        self.cb_d.pack(side="left", padx=4)
        cust, dev = app._current_device()
        if cust:
            self.cb_c.set(cust)
            self._devs(dev["name"] if dev else None)
        ttk.Label(f1, text="(목록에 없으면 메인 화면 [관리]에서 추가)", foreground="#666").pack(side="left", padx=8)
        f = ttk.Frame(self, padding=10)
        f.pack(fill="both", expand=True)
        self.tv = ttk.Treeview(f, columns=[c[0] for c in self.COLS], show="headings", selectmode="extended")
        for key, text, w in self.COLS:
            self.tv.heading(key, text=text)
            self.tv.column(key, width=w, anchor="e" if key == "size" else "w")
        self.tv.tag_configure("err", foreground="#b00020")
        self.tv.tag_configure("done", foreground="#1b7f1b")
        self.tv.pack(fill="both", expand=True)
        bf = ttk.Frame(self, padding=(10, 0, 10, 10))
        bf.pack(fill="x")
        self.btn_files = ttk.Button(bf, text="파일 고르기", command=self._pick_files)
        self.btn_files.pack(side="left")
        self.btn_dir = ttk.Button(bf, text="AutoSupport 폴더 고르기", command=self._pick_dir)
        self.btn_dir.pack(side="left", padx=4)
        ttk.Button(bf, text="빼기", command=self._remove).pack(side="left")
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="right")
        self.btn_go = ttk.Button(bf, text="보관함에 담기", command=self.start)
        self.btn_go.pack(side="right", padx=4)
        self.lbl = ttk.Label(bf, text="", foreground="#555")
        self.lbl.pack(side="left", padx=10)
        _modal(self)

    def _devs(self, select=None):
        names = [d["name"] for d in self.app.reg.devices(self.cb_c.get())]
        self.cb_d["values"] = names
        self.cb_d.set(select if select in names else (names[0] if len(names) == 1 else ""))

    def _pick_files(self):
        ps = filedialog.askopenfilenames(parent=self, title="NetApp 자료 파일 고르기",
                                         filetypes=[("NetApp 자료", "*.7z *.zip *.tgz *.gz *.tar *.txt *.log *.out *.csv"), ("모든 파일", "*.*")])
        self.add_paths(ps)

    def _pick_dir(self):
        d = filedialog.askdirectory(parent=self, title="푼 AutoSupport 폴더 고르기 (X-HEADER-DATA.TXT 가 있는 폴더)")
        if d:
            self.add_paths([d])

    def add_paths(self, ps):
        from . import files
        for p in ps or []:
            p = os.path.normpath(p)
            if p in self.paths:
                continue
            try:
                kind, why = files.classify(p)
                label, tag = f"{files.KINDS[kind]} · {why}", ""
            except Exception as e:
                label, tag = f"등록 안 함: {e}", "err"
            size = "폴더" if os.path.isdir(p) else f"{os.path.getsize(p):,}"
            self.paths.append(p)
            self.tv.insert("", "end", iid=p, values=(os.path.basename(p), label, size, "대기" if not tag else "-"), tags=(tag,))

    def _remove(self):
        if self.busy:
            return
        for i in self.tv.selection():
            self.tv.delete(i)
            self.paths.remove(i)

    def start(self):
        if self.busy:
            return
        cust, devname = self.cb_c.get(), self.cb_d.get()
        dev = self.app.reg.device(cust, devname) if cust and devname else None
        if not dev:
            messagebox.showwarning("파일 등록", "고객사와 시스템을 골라 주세요.", parent=self)
            return
        todo = [p for p in self.paths if self.tv.set(p, "st") == "대기"]
        if not todo:
            messagebox.showinfo("파일 등록", "담을 파일을 먼저 골라 주세요.", parent=self)
            return
        c = self.app.reg.customer(cust) or {}
        base = {"customer": cust, "customer_mrs_id": c.get("mrs_id"), "customer_address": c.get("address", ""),
                "device": dev["name"], "device_mrs_id": dev.get("mrs_id") if c.get("mrs_id") else None, "mode": dev["mode"],
                "model": dev.get("model", ""), "serial": dev.get("serial", ""), "nodes": dev.get("controllers", []),
                "controller": {}, "run_status": "파일 등록"}
        self.busy = True
        for w in (self.btn_go, self.btn_files, self.btn_dir):
            w.state(["disabled"])
        threading.Thread(target=self._work, args=(todo, base), daemon=True).start()
        self.after(150, self._poll)

    def _work(self, todo, base):
        from . import files
        n_ok = 0
        for p in todo:
            self.q.put((p, "준비 중...", ""))
            try:
                dst, info = files.prepare(p, box_dir("pending"),
                                          progress=lambda st, pc=None, p=p: self.q.put((p, f"{st}" + (f" {pc}%" if pc else ""), "")))
                meta = dict(base)
                meta.update(info)
                if not meta.get("serial") and info.get("serial"):
                    meta["serial"] = info["serial"]
                if not meta.get("model") and info.get("model"):
                    meta["model"] = info["model"]
                box.add(dst, meta)
                n_ok += 1
                self.q.put((p, "보관함에 담음 (인터넷이 되면 MRS 에 올림)", "done"))
            except Exception as e:
                write_error("파일 등록", type(e), e, e.__traceback__)
                self.q.put((p, f"실패: {e}", "err"))
        self.q.put((None, n_ok, "end"))

    def _poll(self):
        try:
            while True:
                p, msg, tag = self.q.get_nowait()
                if p is None:
                    self.busy = False
                    for w in (self.btn_go, self.btn_files, self.btn_dir):
                        w.state(["!disabled"])
                    self.lbl.config(text=f"{msg}건을 보관함에 담았습니다.")
                    self.app._show_mrs()
                    if msg:
                        self.app._sync_now()
                    return
                if self.tv.exists(p):
                    self.tv.set(p, "st", msg)
                    if tag:
                        self.tv.item(p, tags=(tag,))
        except queue.Empty:
            pass
        if self.winfo_exists():
            self.after(150, self._poll)


class PreviewDialog(tk.Toplevel):
    """로그 미리보기: 수집이 제대로 됐는지 요약(판정·명령어별 상태·보고서에 쓰는 값) + 원문.
    2026-12-15 사용자 지시: "제대로 수집이 됐는지 눈으로 확인할 수 있도록 미리보기 제공"."""

    def __init__(self, master, app, path, note=""):
        super().__init__(master)
        self.app, self.path = app, path
        self.title(f"로그 미리보기 - {os.path.basename(path)}")
        self.geometry("1060x640")
        try:
            self.meta = {}
            if os.path.exists(path + ".json"):
                import json
                with open(path + ".json", encoding="utf-8") as f:
                    self.meta = json.load(f)
            self.sm = preview.summarize_item(path, self.meta)
            if self.meta.get("kind") == "perf":         # 성능 아카이브는 압축 원본 대신 PC 에서 만든 요약을 보여 줌
                self.text = preview.perf_text(self.meta.get("perf_summary") or {})
            else:
                self.text = open(path, encoding="utf-8-sig", errors="replace").read()
        except (OSError, ValueError) as e:
            messagebox.showerror("미리보기", f"로그를 읽지 못했습니다.\n{e}", parent=master)
            self.destroy()
            return
        self.sha = box.sha256(path)
        sm = self.sm
        if note:
            ttk.Label(self, text=note, foreground="#1a4fa0", padding=(10, 8, 10, 0), wraplength=1000).pack(anchor="w")
        # ---- 판정 띠
        ok = sm["ok"]
        band = tk.Frame(self, bg="#e3f4e3" if ok else "#fff3d6", padx=10, pady=6)
        band.pack(fill="x", padx=10, pady=(8, 0))
        tk.Label(band, text=("✔ " if ok else "⚠ ") + sm["verdict"], bg=band["bg"], fg="#1b7f1b" if ok else "#8a5a00",
                 font=(FONT[0], FONT[1] + 3, "bold")).pack(side="left")
        cnt = sm["count"]
        item = sm.get("kind") in ("asup", "perf", "text")
        tk.Label(band, bg=band["bg"], text=(f"   {self.meta.get('kind_label', '')} · {sm['result']}" if item else
                 f"   명령어 {sm['done']} / {sm['total']} 실행 · 정상 {cnt['ok']} · 출력 없음 {cnt['empty']}"
                 f" · 응답 없음 {cnt['timeout']} · 장비 오류 {cnt['error']} · 끊김 {cnt['cut']}   |   결과: {sm['result'] or '없음'}")
                 ).pack(side="left")
        self.lbl_state = tk.Label(band, bg=band["bg"], font=(FONT[0], FONT[1], "bold"))
        self.lbl_state.pack(side="right")
        # ---- 보고서에 쓰는 값 + 확인할 점
        info = ttk.Frame(self, padding=(10, 6, 10, 0))
        info.pack(fill="x")
        h = sm["head"]
        facts = [("고객/장비", h.get("고객/장비", "")), ("종류" if item else "점검", h.get("NetApp 점검 로그", "")),
                 ("원래 파일" if item else "컨트롤러", h.get("컨트롤러", ""))] + list(sm["facts"].items())
        for i, (k, v) in enumerate(facts):
            ttk.Label(info, text=k, foreground="#555").grid(row=i // 4, column=(i % 4) * 2, sticky="w", padx=(0, 4))
            ttk.Label(info, text=v or "없음", foreground="#000" if v else "#b00020").grid(
                row=i // 4, column=(i % 4) * 2 + 1, sticky="w", padx=(0, 18))
        if sm["problems"]:
            ttk.Label(self, text="확인할 점: " + "  /  ".join(sm["problems"]), foreground="#8a5a00",
                      padding=(10, 4, 10, 0), wraplength=1020).pack(anchor="w")
        # ---- 명령어 목록 | 원문
        pw = ttk.PanedWindow(self, orient="horizontal")
        pw.pack(fill="both", expand=True, padx=10, pady=8)
        lf = ttk.Frame(pw)
        self.tv = ttk.Treeview(lf, columns=("n", "cmd", "lines", "st"), show="headings", selectmode="browse")
        heads = {"asup": ("묶은 파일", "줄 수"), "perf": ("성능 지표", "값 수"), "text": ("-", "-")}.get(sm.get("kind"), ("명령어", "출력 줄"))
        for key, text, w in (("n", "#", 36), ("cmd", heads[0], 220), ("lines", heads[1], 60), ("st", "상태", 80)):
            self.tv.heading(key, text=text)
            self.tv.column(key, width=w, anchor="e" if key in ("n", "lines") else "w")
        colors = {"ok": "#1b7f1b", "empty": "#8a5a00", "timeout": "#b00020", "error": "#b00020", "cut": "#b00020"}
        for k, c in colors.items():
            self.tv.tag_configure(k, foreground=c)
        for c in sm["cmds"]:
            self.tv.insert("", "end", iid=str(c["n"]), tags=(c["state"],),
                           values=(c["n"], c["cmd"], c["lines"], preview.CMD_STATES[c["state"]]))
        sb1 = ttk.Scrollbar(lf, command=self.tv.yview)
        self.tv["yscrollcommand"] = sb1.set
        sb1.pack(side="right", fill="y")
        self.tv.pack(fill="both", expand=True)
        self.tv.bind("<<TreeviewSelect>>", self._jump)
        pw.add(lf, weight=1)
        rf = ttk.Frame(pw)
        self.txt = tk.Text(rf, font=MONO, wrap="none", bg="#fbfbfb")
        sy = ttk.Scrollbar(rf, command=self.txt.yview)
        sx = ttk.Scrollbar(rf, orient="horizontal", command=self.txt.xview)
        self.txt.configure(yscrollcommand=sy.set, xscrollcommand=sx.set)
        sy.pack(side="right", fill="y")
        sx.pack(side="bottom", fill="x")
        self.txt.pack(fill="both", expand=True)
        self.txt.insert("1.0", self.text)
        self.txt.tag_configure("cmd", background="#fff1b8")
        self.txt.tag_configure("warn", foreground="#b00020")
        for i, ln in enumerate(self.text.split("\n"), 1):
            if ln.startswith("***"):
                self.txt.tag_add("warn", f"{i}.0", f"{i}.end")
        self.txt.configure(state="disabled")
        pw.add(rf, weight=3)
        bf = ttk.Frame(self, padding=(10, 0, 10, 10))
        bf.pack(fill="x")
        ttk.Button(bf, text="로그 파일 열기", command=lambda: open_in_editor(self.path)).pack(side="left")
        ttk.Button(bf, text="수집한 로그 목록", command=lambda: BoxDialog(self.app.root, self.app)).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="right")
        self._state()

    def _jump(self, _e=None):
        sel = self.tv.selection()
        if not sel:
            return
        c = next(x for x in self.sm["cmds"] if str(x["n"]) == sel[0])
        self.txt.tag_remove("cmd", "1.0", "end")
        self.txt.tag_add("cmd", f"{c['start'] + 1}.0", f"{c['start'] + 6}.0")
        self.txt.see(f"{min(c['end'], c['start'] + 40) + 1}.0")
        self.txt.see(f"{c['start'] + 1}.0")

    def _state(self):
        """이 로그의 MRS 올림 상태 (2초마다 다시 읽음: 대기 → 올리는 중 → 올림 완료)."""
        if not self.winfo_exists():
            return
        st, m = "none", None
        for kind in ("pending", "sent"):
            for _jp, meta in box.items(kind):
                if meta.get("sha256") == self.sha:
                    st, m = meta.get("state", "pending"), meta
        if m is None:
            text, fg = "MRS 올림 상태: 보관함에 없음", "#666"
        else:
            text, fg = "MRS 올림 상태: " + box.STATES.get(st, st), box.STATE_COLORS.get(st, "#000")
            if st in ("sent", "dup") and m.get("sent_at"):
                text += f" ({m['sent_at']})"
        self.lbl_state.config(text=text, fg=fg)
        self.state_text = text
        self.after(2000, self._state)


# =================================================================== 설정 창
class SettingsDialog(tk.Toplevel):
    def __init__(self, master, s, on_save, reg=None):
        super().__init__(master)
        self.s, self.on_save, self.reg = s, on_save, reg
        self.title("설정")
        self.transient(master)
        self.resizable(False, False)
        f = ttk.Frame(self, padding=12)
        f.pack(fill="both")
        self.vars = {
            "idle_timeout": tk.StringVar(value=str(s["idle_timeout"])),
            "cdot_set_rows": tk.BooleanVar(value=bool(s["cdot_set_rows"])),
            "prompt_cdot": tk.StringVar(value=s["prompt_cdot"]),
            "prompt_7mode": tk.StringVar(value=s["prompt_7mode"]),
            "type_delay_ms": tk.StringVar(value=str(s["type_delay_ms"])),
            "mrs_url": tk.StringVar(value=s.get("mrs_url", "")),
            "sync_seconds": tk.StringVar(value=str(s.get("sync_seconds", 60))),
        }
        rows = [
            ("응답 없음 판단 시간(초)", ttk.Entry(f, textvariable=self.vars["idle_timeout"], width=8),
             "출력이 이 시간 동안 없으면 Ctrl+C 후 다음 명령어로 넘어갑니다."),
            ("cDOT 페이지 멈춤 방지", ttk.Checkbutton(f, text="점검 시작 시 'set -rows 0' 전송",
                                                variable=self.vars["cdot_set_rows"]), ""),
            ("cDOT 추가 프롬프트 패턴", ttk.Entry(f, textvariable=self.vars["prompt_cdot"], width=34),
             "보통은 그대로 두세요. 프롬프트는 줄 끝 모양으로 자동 인지합니다."),
            ("7-Mode 추가 프롬프트 패턴", ttk.Entry(f, textvariable=self.vars["prompt_7mode"], width=34),
             "보통은 그대로 두세요 (특이한 프롬프트만 정규식으로)."),
            ("MobaXterm 입력 간격(ms)", ttk.Entry(f, textvariable=self.vars["type_delay_ms"], width=8),
             "글자가 빠지면 값을 늘려 주세요 (Windows 전용)."),
            ("MRS 주소", ttk.Entry(f, textvariable=self.vars["mrs_url"], width=34),
             "예) https://www.datanex.io.kr/mrs"),
            ("자동 올리기 확인 간격(초)", ttk.Entry(f, textvariable=self.vars["sync_seconds"], width=8),
             "인터넷 연결을 이 간격으로 확인해 보관함 로그를 MRS 에 올립니다 (15초 이상)."),
        ]
        for i, (label, w, hint) in enumerate(rows):
            ttk.Label(f, text=label).grid(row=i * 2, column=0, sticky="w", pady=(6, 0))
            w.grid(row=i * 2, column=1, sticky="w", pady=(6, 0))
            if hint:
                ttk.Label(f, text=hint, foreground="#666").grid(row=i * 2 + 1, column=1, sticky="w")
        bf = ttk.Frame(f)
        bf.grid(row=99, column=0, columnspan=2, pady=(12, 0), sticky="e")
        ttk.Button(bf, text="기본값", command=self._defaults).pack(side="left", padx=4)
        ttk.Button(bf, text="저장", command=self._save).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="left")
        _modal(self)

    def _defaults(self):
        d = settings_mod.DEFAULTS
        for k, v in self.vars.items():
            v.set(d[k] if isinstance(v, tk.BooleanVar) else str(d[k]))

    def _save(self):
        import re
        try:
            idle = float(self.vars["idle_timeout"].get())
            delay = int(self.vars["type_delay_ms"].get())
            sync = max(15, int(self.vars["sync_seconds"].get()))
            re.compile(self.vars["prompt_cdot"].get())
            re.compile(self.vars["prompt_7mode"].get())
        except (ValueError, re.error) as e:
            messagebox.showwarning("설정", f"입력값을 확인해 주세요.\n{e}", parent=self)
            return
        self.s.update({"idle_timeout": idle, "type_delay_ms": delay,
                       "cdot_set_rows": self.vars["cdot_set_rows"].get(),
                       "prompt_cdot": self.vars["prompt_cdot"].get(),
                       "prompt_7mode": self.vars["prompt_7mode"].get(),
                       "mrs_url": self.vars["mrs_url"].get().strip(), "sync_seconds": sync})
        self.on_save()
        self.destroy()


def _set_icon(root):
    from .paths import resource_dir
    try:
        png = os.path.join(resource_dir(), "assets", "icon_256.png")
        if os.path.exists(png):
            root._icon_img = tk.PhotoImage(file=png)
            root.iconphoto(True, root._icon_img)
    except tk.TclError:
        pass


def main():
    root = tk.Tk()
    install_error_handlers(root)
    root.withdraw()
    root.option_add("*Font", FONT)
    setup_fonts(root)
    _set_icon(root)
    commands_dir()                      # 처음 실행 시 기본 명령어 파일 복사
    reg = Registry()                    # 2026-12-16: 시작 비밀번호 없음 (MRS 연결 열쇠는 윈도우 사용자 보호로 저장)
    root.deiconify()
    App(root, reg)
    root.mainloop()
