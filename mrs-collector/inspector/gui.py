"""화면 (Tkinter: Windows / Mac 공통, 별도 설치 필요 없음).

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
from .paths import IS_MAC, IS_WINDOWS, box_dir, commands_dir, open_in_editor
from .registry import MAX_CONTROLLERS, Registry, WrongPassword, controller_label
from .transport_moba import MobaTransport, list_moba_windows
from .transport_serial import SerialTransport, list_serial_ports

NO_DEVICE = "(선택 안 함)"
BAUDS = ["9600", "19200", "38400", "57600", "115200"]
FONT = ("Malgun Gothic", 10) if IS_WINDOWS else (("Apple SD Gothic Neo", 13) if IS_MAC else ("TkDefaultFont", 10))
MONO = ("Consolas", 10) if IS_WINDOWS else (("Menlo", 12) if IS_MAC else ("Monospace", 10))
CONSOLE_MAX_LINES = 3000


class App:
    def __init__(self, root, reg):
        self.root = root
        self.s = settings_mod.load()
        self.reg = reg
        self.events = queue.Queue()
        self.serial = None              # 직접 연결 중인 SerialTransport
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
        root.minsize(760, 540)
        root.option_add("*Font", FONT)
        style = ttk.Style(root)
        if IS_WINDOWS:
            style.theme_use("vista")
        style.configure("Run.TButton", padding=(10, 6))
        style.configure("Cancel.TButton", padding=(10, 6), foreground="#b00020")

        self._build()
        self._refresh_customers()
        self._on_connection_change()
        self._refresh_ports()
        self._refresh_moba()
        root.protocol("WM_DELETE_WINDOW", self._on_close)
        root.after(100, self._poll_events)
        self._health_ok = None
        self._alert = None
        root.after(800, self._monitor)
        root.after(1500, self._sync_tick)

    # =============================================================== 화면 구성
    def _build(self):
        pad = {"padx": 6, "pady": 3}
        top = ttk.Frame(self.root, padding=(8, 6, 8, 0))
        top.pack(fill="x")

        # ---- 고객사 / 장비
        f1 = ttk.LabelFrame(top, text=" 고객사 / 시스템 / 컨트롤러 ")
        f1.pack(fill="x")
        ttk.Label(f1, text="고객사").grid(row=0, column=0, padx=(6, 2), pady=3)
        self.cb_customer = ttk.Combobox(f1, state="readonly", width=13)
        self.cb_customer.grid(row=0, column=1, pady=3)
        self.cb_customer.bind("<<ComboboxSelected>>", lambda e: self._refresh_devices())
        ttk.Label(f1, text="시스템").grid(row=0, column=2, padx=(8, 2), pady=3)
        self.cb_device = ttk.Combobox(f1, state="readonly", width=14)
        self.cb_device.grid(row=0, column=3, pady=3)
        self.cb_device.bind("<<ComboboxSelected>>", lambda e: self._refresh_controllers())
        ttk.Label(f1, text="컨트롤러").grid(row=0, column=4, padx=(8, 2), pady=3)
        self.cb_ctrl = ttk.Combobox(f1, state="readonly", width=26)
        self.cb_ctrl.grid(row=0, column=5, pady=3)
        self.cb_ctrl.bind("<<ComboboxSelected>>", lambda e: self._on_device_change())
        ttk.Button(f1, text="관리", width=5, command=self._open_registry).grid(row=0, column=6, padx=6)
        self.lbl_device = ttk.Label(f1, text="", foreground="#555")
        self.lbl_device.grid(row=1, column=0, columnspan=7, sticky="w", padx=6, pady=(0, 3))

        # ---- 연결
        f2 = ttk.LabelFrame(top, text=" 연결 ")
        f2.pack(fill="x", pady=(6, 0))
        self.var_conn = tk.StringVar(value=self.s["connection"])
        r = ttk.Frame(f2)
        r.pack(fill="x")
        ttk.Radiobutton(r, text="직접 시리얼 연결", value="serial", variable=self.var_conn,
                        command=self._on_connection_change).pack(side="left", **pad)
        rb = ttk.Radiobutton(r, text="MobaXterm 연동 (Windows)", value="moba",
                             variable=self.var_conn, command=self._on_connection_change)
        rb.pack(side="left", **pad)
        # 상태 표시: MobaXterm 실행 여부 / 시리얼 연결 상태 (3초마다 확인)
        self.lbl_health = tk.Label(r, text="", font=(FONT[0], FONT[1] + 1, "bold"), padx=10)
        self.lbl_health.pack(side="right", padx=6, pady=2)
        if not IS_WINDOWS:
            rb.state(["disabled"])
            self.var_conn.set("serial")

        self.fr_serial = ttk.Frame(f2)
        ttk.Label(self.fr_serial, text="포트").pack(side="left", **pad)
        self.cb_port = ttk.Combobox(self.fr_serial, width=26)
        self.cb_port.pack(side="left")
        ttk.Button(self.fr_serial, text="↻", width=3, command=self._refresh_ports).pack(side="left", padx=2)
        ttk.Label(self.fr_serial, text="속도").pack(side="left", **pad)
        self.cb_baud = ttk.Combobox(self.fr_serial, values=BAUDS, width=8)
        self.cb_baud.set(str(self.s["baudrate"]))
        self.cb_baud.pack(side="left")
        self.btn_connect = ttk.Button(self.fr_serial, text="연결", command=self._toggle_serial)
        self.btn_connect.pack(side="left", **pad)

        self.fr_moba = ttk.Frame(f2)
        ttk.Label(self.fr_moba, text="창").pack(side="left", **pad)
        self.cb_moba = ttk.Combobox(self.fr_moba, state="readonly", width=30)
        self.cb_moba.pack(side="left")
        ttk.Button(self.fr_moba, text="↻", width=3, command=self._refresh_moba).pack(side="left", padx=2)
        ttk.Label(self.fr_moba, text="로그 폴더").pack(side="left", **pad)
        self.var_mobalog = tk.StringVar(value=self.s["moba_log_dir"])
        ttk.Entry(self.fr_moba, textvariable=self.var_mobalog, width=22).pack(side="left")
        ttk.Button(self.fr_moba, text="찾기", command=self._pick_moba_dir).pack(side="left", padx=2)

        # ---- 점검 버튼
        f3 = ttk.LabelFrame(top, text=" 점검 ")
        f3.pack(fill="x", pady=(6, 0))
        self.btn_login = ttk.Button(f3, text="접속\n(자동 로그인)", style="Run.TButton",
                                    command=self._start_login)
        self.btn_login.grid(row=0, column=0, rowspan=2, sticky="ns", **pad)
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

        fi = ttk.Frame(self.root, padding=(8, 2, 8, 0))
        fi.pack(fill="x")
        ttk.Label(fi, text="수동 입력").pack(side="left")
        self.var_input = tk.StringVar()
        self.ent_input = ttk.Entry(fi, textvariable=self.var_input)
        self.ent_input.pack(side="left", fill="x", expand=True, padx=4)
        self.ent_input.bind("<Return>", self._send_manual)
        self.btn_ctrlc = ttk.Button(fi, text="Ctrl+C", width=7, command=self._send_ctrl_c)
        self.btn_ctrlc.pack(side="left")

        # ---- MRS 연결 · 수집기 보관함 (저장 위치를 묻지 않음: 수집기 안에 보관 → 인터넷이 되면 MRS 에 자동 등록)
        fb = ttk.Frame(self.root, padding=(8, 4, 8, 8))
        fb.pack(fill="x")
        self.lbl_mrs = tk.Label(fb, text="", font=(FONT[0], FONT[1], "bold"), padx=8)
        self.lbl_mrs.pack(side="left")
        self.lbl_box = ttk.Label(fb, text="", foreground="#1a4fa0")
        self.lbl_box.pack(side="left", padx=6)
        ttk.Button(fb, text="수집한 로그", command=self._open_box).pack(side="right")
        self.btn_sync = ttk.Button(fb, text="지금 올리기", command=lambda: self._sync_now(manual=True))
        self.btn_sync.pack(side="right", padx=4)
        ttk.Button(fb, text="MRS 연결", command=self._open_mrs).pack(side="right")
        self._show_mrs()

    # ============================================================ 고객/장비
    def _refresh_customers(self, select=None):
        names = self.reg.customers()
        self.cb_customer["values"] = [NO_DEVICE] + names
        want = select or self.s.get("last_customer", "")
        self.cb_customer.set(want if want in names else NO_DEVICE)
        self._refresh_devices(self.s.get("last_device", ""))

    def _refresh_devices(self, select=None):
        cust = self.cb_customer.get()
        names = [d["name"] for d in self.reg.devices(cust)] if cust != NO_DEVICE else []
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
            acct = "계정 등록됨 (암호화)" if self.reg.has_credentials(self.cb_customer.get(), dev["name"]) \
                else "계정 미등록"
            n = len(dev.get("controllers", []))
            where = f"  ·  연결할 컨트롤러: {controller_label(ctrl)}" if ctrl else ""
            c = self.reg.customer(self.cb_customer.get()) or {}
            mrs = "MRS 등록 장비" if dev.get("mrs_id") and c.get("mrs_id") else "MRS 미등록 → 올릴 때 자동 등록"
            self.lbl_device.config(text=f"{mode}  ·  컨트롤러 {n}대  ·  {acct}  ·  {mrs}{where}")
        else:
            self.lbl_device.config(text="시스템을 선택하면 해당 모드(cDOT / 7-Mode) 버튼만 켜집니다.")
        self._update_buttons()

    def _open_registry(self):
        RegistryDialog(self.root, self.reg, on_close=lambda: self._refresh_customers(self.cb_customer.get()))

    # ================================================================= 연결
    def _on_connection_change(self):
        if self.var_conn.get() == "moba":
            self.fr_serial.pack_forget()
            self.fr_moba.pack(fill="x", pady=(0, 4))
            if self.serial:
                self._toggle_serial()
        else:
            self.fr_moba.pack_forget()
            self.fr_serial.pack(fill="x", pady=(0, 4))
        self._update_buttons()
        if hasattr(self, "_health_ok"):
            self._health_ok = None
            self._monitor_tick()

    def _refresh_ports(self):
        ports = list_serial_ports()
        self._port_map = {f"{dev}  {desc}".strip(): dev for dev, desc in ports}
        self.cb_port["values"] = list(self._port_map)
        saved = self.s.get("serial_port", "")
        match = next((k for k, v in self._port_map.items() if v == saved), None)
        if match:
            self.cb_port.set(match)
        elif self._port_map and not self.cb_port.get():
            self.cb_port.set(next(iter(self._port_map)))

    def _port_value(self):
        text = self.cb_port.get().strip()
        return self._port_map.get(text, text.split()[0] if text else "")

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
        if self.var_conn.get() == "moba":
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
                if self._health_ok is not False:
                    self._show_alert(
                        "MobaXterm 이 실행되어 있지 않습니다.",
                        "점검은 MobaXterm 시리얼 창을 통해 진행됩니다.\n"
                        "MobaXterm 을 실행하고 스토리지 시리얼 세션을 연결해 주세요.",
                        launch=True)
                self._health_ok = False
            elif not log_ok:
                self._set_health(False, "● 로그 폴더 확인 필요")
                self._health_ok = None
            else:
                self._set_health(True, "● MobaXterm 정상")
                self._health_ok = True
                self._close_alert()
        else:
            t = self.serial
            if t is None:
                self._set_health(None, "● 시리얼 연결 안 됨")
                self._health_ok = None
                return
            ports = [d for d, _ in list_serial_ports()]
            alive = t.is_open and t.error is None and (t.port in ports or not ports)
            if alive:
                self._set_health(True, f"● 정상 ({os.path.basename(t.port)})")
                self._health_ok = True
                self._close_alert()
            else:
                self._set_health(False, "● 시리얼 연결 끊김")
                if self._health_ok is not False:
                    self._show_alert("시리얼 연결이 끊어졌습니다.",
                                     "USB-시리얼 케이블을 확인한 뒤 [해제] → [연결] 을 눌러 주세요.")
                self._health_ok = False

    def _show_alert(self, title, body, launch=False):
        self._close_alert()
        self.root.bell()
        w = tk.Toplevel(self.root)
        w.title("알림")
        w.transient(self.root)
        w.resizable(False, False)
        w.attributes("-topmost", True)
        tk.Label(w, text="⚠ " + title, font=(FONT[0], FONT[1] + 3, "bold"), fg="#c62828").pack(
            padx=16, pady=(14, 4), anchor="w")
        ttk.Label(w, text=body, justify="left").pack(padx=16, anchor="w")
        bf = ttk.Frame(w)
        bf.pack(pady=12)
        if launch:
            ttk.Button(bf, text="MobaXterm 실행", command=self._launch_moba).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self._close_alert).pack(side="left", padx=4)
        self._alert = w

    def _close_alert(self):
        if self._alert is not None:
            try:
                self._alert.destroy()
            except tk.TclError:
                pass
            self._alert = None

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
            self._close_alert()

    def _pick_moba_dir(self):
        d = filedialog.askdirectory(title="MobaXterm 로그 폴더 선택",
                                    initialdir=self.var_mobalog.get() or os.path.expanduser("~"))
        if d:
            self.var_mobalog.set(d)

    def _toggle_serial(self):
        if self.serial:
            self.serial.close()
            self.serial = None
            self.btn_connect.config(text="연결")
            self._monitor_tick()
            self._update_buttons()
            return
        port = self._port_value()
        if not port:
            messagebox.showwarning(APP_TITLE, "시리얼 포트를 선택해 주세요.\n"
                                   "(USB-시리얼 케이블을 꽂은 뒤 ↻ 를 누르세요)")
            return
        t = SerialTransport(port, self.cb_baud.get() or 9600)
        try:
            t.open()
        except Exception as e:
            messagebox.showerror(APP_TITLE, f"포트를 열 수 없습니다: {port}\n\n{e}\n\n"
                                 "다른 프로그램(MobaXterm, screen 등)이 이 포트를 쓰고 있으면 "
                                 "먼저 닫아 주세요.")
            return
        t.listeners.append(lambda text: self.events.put(("console", text)))
        self.serial = t
        self.s["serial_port"] = port
        self.s["baudrate"] = int(self.cb_baud.get() or 9600)
        self.btn_connect.config(text="해제")
        self._monitor_tick()
        self._update_buttons()

    def _make_transport(self):
        """점검/접속에 쓸 연결 객체. 실패하면 None."""
        if self.var_conn.get() == "serial":
            if not self.serial:
                self._toggle_serial()
            return self.serial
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
        is_moba = self.var_conn.get() == "moba"

        def on_event(kind, data):
            if kind == "raw" and not is_moba:
                return                  # 직접 연결은 콘솔에 이미 표시됨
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
            moba = self.var_conn.get() == "moba"
            text = ("접속 중" if login_only else "점검 중") + \
                   (" - 키보드·마우스 사용 금지 (MobaXterm 입력 중)" if moba else " - 입력 금지")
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
        for w in (self.btn_login, self.btn_edit, self.cb_customer, self.cb_device, self.cb_ctrl,
                  self.btn_connect):
            w.state(["disabled"] if self.busy else ["!disabled"])
        manual = not self.busy and self.serial is not None and self.var_conn.get() == "serial"
        self.ent_input.state(["!disabled"] if manual else ["disabled"])
        self.btn_ctrlc.state(["!disabled"] if manual else ["disabled"])
        for w in (self.cb_customer, self.cb_device, self.cb_ctrl):
            if not self.busy:
                w.state(["readonly"])

    def _send_manual(self, _e=None):
        if self.serial and not self.busy:
            try:
                self.serial.send_line(self.var_input.get())
            except Exception as e:
                messagebox.showerror(APP_TITLE, str(e))
            self.var_input.set("")

    def _send_ctrl_c(self):
        if self.serial and not self.busy:
            self.serial.send_ctrl_c()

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
            messagebox.showerror(APP_TITLE, data)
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
            PreviewDialog(self.root, self, path, note=f"점검 {status} · {info.get('customer', '')} / {info.get('device', '')} "
                          "로그를 수집기 보관함에 저장했습니다. " + ("" if status.startswith("중단") else where))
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
            text, fg, bg = f"● MRS 연결됨 ({self.s.get('mrs_user') or '-'})", "#1b7f1b", "#e3f4e3"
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

        def work():
            syncer.run(Client(url, token), lambda k, d: q.put(("mrs", (k, d))), want_cat, only, manual)

        threading.Thread(target=work, daemon=True).start()

    def _mrs_event(self, kind, data):
        if kind == "online":
            self.mrs_state, self.mrs_msg = True, ""
            u = (data or {}).get("user") or {}
            name = u.get("full_name") or u.get("username")
            if name and name != self.s.get("mrs_user"):
                self.s["mrs_user"] = name
                self._save_settings()
        elif kind == "catalog":
            self.catalog_at = time.monotonic()
            try:
                nc, nd = self.reg.merge_catalog(data)
                commands.save_mrs_scripts(data.get("cmd_scripts"), data.get("at", ""))
            except Exception as e:
                self.mrs_msg = f"MRS 목록 반영 실패: {e}"
            else:
                if nc or nd:
                    self.lbl_status.config(text=f"MRS 목록을 받았습니다: 새 고객 {nc} · 새 장비 {nd}")
                if not self.busy:
                    self._refresh_customers(self.cb_customer.get())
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
        elif kind == "end":
            self.sync_running = False
            self.uploading = None
        self._show_mrs()

    def _open_mrs(self):
        MrsDialog(self.root, self)

    def _open_box(self):
        BoxDialog(self.root, self)

    # ================================================================ 설정
    def _open_settings(self):
        SettingsDialog(self.root, self.s, on_save=self._save_settings, reg=self.reg)

    def _save_settings(self):
        self.s["connection"] = self.var_conn.get()
        if self.var_conn.get() == "serial":
            p = self._port_value()
            if p:
                self.s["serial_port"] = p
            try:
                self.s["baudrate"] = int(self.cb_baud.get())
            except ValueError:
                pass
        else:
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
        if self.serial:
            self.serial.close()
        self.root.destroy()


# =============================================================== 고객/장비 관리
MASK = "●●●●●●●●"


class RegistryDialog(tk.Toplevel):
    """고객사·장비 등록/삭제. ID·비밀번호는 평소 가려져 있고,
    보기·수정·삭제 할 때 프로그램 비밀번호를 다시 입력해야 한다."""

    def __init__(self, master, reg, on_close):
        super().__init__(master)
        self.reg = reg
        self.on_close_cb = on_close
        self.title("고객사 / 시스템 / 컨트롤러 관리 (MRS 목록 + 이 PC 에서 추가)")
        self.geometry("980x600")
        self.transient(master)
        self.grab_set()
        self.protocol("WM_DELETE_WINDOW", self._close)

        left = ttk.LabelFrame(self, text=" 고객사 ", padding=6)
        left.pack(side="left", fill="y", padx=(8, 4), pady=8)
        self.lb_cust = tk.Listbox(left, width=20, exportselection=False)
        self.lb_cust.pack(fill="y", expand=True)
        self.lb_cust.bind("<<ListboxSelect>>", lambda e: self._load_devices())
        bf = ttk.Frame(left)
        bf.pack(fill="x", pady=(6, 0))
        ttk.Button(bf, text="추가", command=self._add_customer).pack(side="left", expand=True, fill="x")
        ttk.Button(bf, text="삭제", command=self._del_customer).pack(side="left", expand=True, fill="x")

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
        ttk.Label(right, text="ID").grid(row=r, column=0, sticky="w", pady=3)
        self.e_user = ttk.Entry(right, textvariable=self.v_user)
        self.e_user.grid(row=r, column=1, columnspan=2, sticky="ew", pady=3)
        r += 1
        ttk.Label(right, text="비밀번호").grid(row=r, column=0, sticky="w", pady=3)
        self.e_pw = ttk.Entry(right, textvariable=self.v_pw, show="●")
        self.e_pw.grid(row=r, column=1, sticky="ew", pady=3)
        self.cb_show = ttk.Checkbutton(right, text="표시", variable=self.v_showpw,
                                       command=self._toggle_pw_visible)
        self.cb_show.grid(row=r, column=2, sticky="w", padx=4)
        r += 1
        ttk.Label(right, text="메모").grid(row=r, column=0, sticky="w", pady=3)
        self.e_memo = ttk.Entry(right, textvariable=self.v_memo)
        self.e_memo.grid(row=r, column=1, columnspan=2, sticky="ew", pady=3)
        r += 1
        # ---- 컨트롤러 목록 (노드명 + IP)
        cf = ttk.LabelFrame(right, text=" 컨트롤러 (노드명 / IP) ", padding=4)
        cf.grid(row=r, column=0, columnspan=3, sticky="nsew", pady=(6, 2))
        right.rowconfigure(r, weight=1)
        self.tv = ttk.Treeview(cf, columns=("no", "node", "ip"), show="headings", height=6,
                               selectmode="browse")
        for col, text, w in (("no", "#", 36), ("node", "노드명", 170), ("ip", "IP", 150)):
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
        ttk.Label(cf, text="IP").grid(row=1, column=2, sticky="w", padx=(6, 0), pady=(4, 0))
        self.e_cip = ttk.Entry(cf, textvariable=self.v_cip, width=15)
        self.e_cip.grid(row=1, column=3, sticky="ew", pady=(4, 0))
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
        self.v_mode.trace_add("write", lambda *_: self._ctrl_refresh())
        r += 1
        self.lbl_state = ttk.Label(right, text="", foreground="#666", wraplength=300)
        self.lbl_state.grid(row=r, column=0, columnspan=3, sticky="w", pady=(4, 8))
        r += 1
        bf3 = ttk.Frame(right)
        bf3.grid(row=r, column=0, columnspan=3, sticky="e")
        self.btn_unlock = ttk.Button(bf3, text="보기 / 수정 (비밀번호 확인)", command=self._unlock_device)
        self.btn_unlock.pack(side="left", padx=4)
        self.btn_save = ttk.Button(bf3, text="저장", command=self._save_device)
        self.btn_save.pack(side="left")
        right.columnconfigure(1, weight=1)
        ttk.Label(right, text="ID·비밀번호는 AES-256 으로 암호화 저장되며, 보기·수정·삭제할 때 "
                              "프로그램 비밀번호를 다시 묻습니다. (같은 시스템의 컨트롤러는 같은 계정 사용)",
                  foreground="#1a4fa0", wraplength=420).grid(row=r + 1, column=0, columnspan=3,
                                                              sticky="w", pady=(8, 0))
        self.editing = None       # 수정 중인 기존 장비 이름 (None = 새 장비)
        self.unlocked = False     # 이 장비에 대해 비밀번호 확인을 마쳤는지
        self._load_customers()

    # ------------------------------------------------------------ 공용
    def _confirm(self, why):
        pw = PasswordPrompt.ask(self, "프로그램 비밀번호 확인", f"{why}\n프로그램 비밀번호를 입력하세요.")
        if pw is None:
            return False
        if not self.reg.verify(pw):
            messagebox.showerror("비밀번호 확인", "비밀번호가 맞지 않습니다.", parent=self)
            return False
        return True

    def _sel(self, lb):
        s = lb.curselection()
        return lb.get(s[0]) if s else None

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
            self.tv.insert("", "end", iid=str(i - 1), values=(i, c["node"], c.get("ip", "")))
        mode = self.v_mode.get()
        hi = MAX_CONTROLLERS.get(mode, 24)
        need = "2개 필수" if mode == "7mode" else f"최대 {hi}개"
        self.lbl_ccount.config(text=f"{len(self.ctrls)} / {hi}  ({'7-Mode' if mode == '7mode' else 'cDOT'}: {need})")

    def _ctrl_selected(self):
        sel = self.tv.selection()
        if sel:
            c = self.ctrls[int(sel[0])]
            self.v_cnode.set(c["node"])
            self.v_cip.set(c.get("ip", ""))

    def _ctrl_input(self):
        node, ip = self.v_cnode.get().strip(), self.v_cip.get().strip()
        if not node or not ip:
            messagebox.showwarning("컨트롤러", "노드명과 IP 를 모두 입력해 주세요.", parent=self)
            return None
        try:
            import ipaddress
            ip = str(ipaddress.ip_address(ip))
        except ValueError:
            messagebox.showwarning("컨트롤러", f"IP 주소 형식이 맞지 않습니다: {ip}", parent=self)
            return None
        return {"node": node, "ip": ip}

    def _ctrl_add(self):
        if not getattr(self, "ctrl_editable", False):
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
        c = self._ctrl_input()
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
        self.lb_cust.delete(0, "end")
        for i, n in enumerate(self.reg.customers()):
            self.lb_cust.insert("end", n)
            if n == select:
                self.lb_cust.selection_set(i)
        if select is None and self.lb_cust.size():
            self.lb_cust.selection_set(0)
        self._load_devices()

    def _load_devices(self, select=None):
        self.lb_dev.delete(0, "end")
        cust = self._sel(self.lb_cust)
        for i, d in enumerate(self.reg.devices(cust) if cust else []):
            self.lb_dev.insert("end", d["name"])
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
            self._set_fields(editable=False, secret_visible=False)
            self.btn_unlock.state(["!disabled"])
            c = self.reg.customer(cust) or {}
            mrs = (f"MRS 장비 #{d['mrs_id']}" if d.get("mrs_id") and c.get("mrs_id") else
                   "MRS 미등록 (이 장비 로그를 올릴 때 MRS 에 자동 등록)")
            self.lbl_state.config(text=("계정 등록됨 (암호화되어 가려져 있음)" if has else "계정 미등록")
                                  + " - 보거나 고치려면 [보기 / 수정]\n" + mrs)
        else:
            for v in (self.v_name, self.v_user, self.v_pw, self.v_memo):
                v.set("")
            self.ctrls = []
            self.v_mode.set("cdot")
            self._set_fields(editable=bool(cust), secret_visible=bool(cust))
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
        cust = self._sel(self.lb_cust)
        if not cust:
            return
        is_edit = self.editing is not None
        if is_edit and not self.unlocked:
            return
        if not self._confirm("장비 정보를 저장합니다." if not is_edit else
                             f"'{self.editing}' 장비 정보를 수정합니다."):
            return
        try:
            self.reg.save_device(cust, self.v_name.get(), self.v_mode.get(),
                                 username=self.v_user.get(), password=self.v_pw.get(),
                                 memo=self.v_memo.get(), old_name=self.editing,
                                 controllers=self.ctrls)
        except Exception as e:
            messagebox.showwarning("장비 저장", str(e), parent=self)
            return
        self._load_devices(self.v_name.get().strip())

    def _close(self):
        for v in (self.v_user, self.v_pw):
            v.set("")
        self.grab_release()
        self.destroy()
        self.on_close_cb()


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
        self.grab_set()

    def _ok(self):
        self.value = self.v.get().strip()
        self.destroy()


# ========================================================= 비밀번호 관련 창
class PasswordPrompt(tk.Toplevel):
    """비밀번호 한 칸 입력. 취소하면 None."""

    @classmethod
    def ask(cls, master, title, message):
        d = cls(master, title, message)
        master.wait_window(d)
        return d.value

    def __init__(self, master, title, message):
        super().__init__(master)
        self.value = None
        self.title(title)
        self.transient(master)
        self.resizable(False, False)
        ttk.Label(self, text=message, justify="left").pack(padx=14, pady=(14, 6), anchor="w")
        self.v = tk.StringVar()
        e = ttk.Entry(self, textvariable=self.v, show="●", width=28)
        e.pack(padx=14)
        e.bind("<Return>", lambda _e: self._ok())
        bf = ttk.Frame(self)
        bf.pack(pady=12)
        ttk.Button(bf, text="확인", command=self._ok).pack(side="left", padx=4)
        ttk.Button(bf, text="취소", command=self.destroy).pack(side="left", padx=4)
        self.grab_set()
        e.focus_set()

    def _ok(self):
        self.value = self.v.get()
        self.destroy()


class MasterLoginDialog(tk.Toplevel):
    """프로그램 시작 시 비밀번호 입력 (처음이면 비밀번호 설정)."""

    @classmethod
    def run(cls, root, reg):
        d = cls(root, reg)
        root.wait_window(d)
        return d.ok

    def __init__(self, root, reg):
        super().__init__(root)
        self.reg = reg
        self.ok = False
        self.fails = 0
        self.title(APP_TITLE)
        self.resizable(False, False)
        self.protocol("WM_DELETE_WINDOW", self.destroy)
        self.body = ttk.Frame(self, padding=18)
        self.body.pack(fill="both")
        self._build()
        self.update_idletasks()
        w, h = self.winfo_reqwidth(), self.winfo_reqheight()
        self.geometry(f"+{(self.winfo_screenwidth() - w) // 2}+{(self.winfo_screenheight() - h) // 3}")
        self.lift()
        self.focus_force()

    def _build(self):
        for w in self.body.winfo_children():
            w.destroy()
        b = self.body
        ttk.Label(b, text=APP_TITLE, font=(FONT[0], FONT[1] + 4, "bold")).pack(anchor="w")
        self.v1, self.v2 = tk.StringVar(), tk.StringVar()
        if self.reg.has_master():
            ttk.Label(b, text="프로그램 비밀번호를 입력하세요.").pack(anchor="w", pady=(10, 4))
            e1 = ttk.Entry(b, textvariable=self.v1, show="●", width=30)
            e1.pack(anchor="w")
            e1.bind("<Return>", lambda _e: self._login())
            self.msg = ttk.Label(b, text="", foreground="#b00020")
            self.msg.pack(anchor="w", pady=(4, 0))
            bf = ttk.Frame(b)
            bf.pack(fill="x", pady=(10, 0))
            ttk.Button(bf, text="비밀번호를 잊었어요", command=self._forgot).pack(side="left")
            ttk.Button(bf, text="종료", command=self.destroy).pack(side="right")
            ttk.Button(bf, text="로그인", command=self._login).pack(side="right", padx=4)
        else:
            ttk.Label(b, text="처음 사용합니다. 프로그램 비밀번호를 정해 주세요.\n"
                              "고객 장비의 ID·비밀번호를 암호화하는 데 쓰입니다.\n"
                              "※ 잊어버리면 저장된 계정 정보를 되살릴 수 없습니다.",
                      justify="left").pack(anchor="w", pady=(10, 6))
            ttk.Label(b, text="새 비밀번호 (4자 이상)").pack(anchor="w")
            e1 = ttk.Entry(b, textvariable=self.v1, show="●", width=30)
            e1.pack(anchor="w")
            ttk.Label(b, text="비밀번호 확인").pack(anchor="w", pady=(6, 0))
            e2 = ttk.Entry(b, textvariable=self.v2, show="●", width=30)
            e2.pack(anchor="w")
            e2.bind("<Return>", lambda _e: self._do_setup())
            self.msg = ttk.Label(b, text="", foreground="#b00020")
            self.msg.pack(anchor="w", pady=(4, 0))
            bf = ttk.Frame(b)
            bf.pack(fill="x", pady=(10, 0))
            ttk.Button(bf, text="종료", command=self.destroy).pack(side="right")
            ttk.Button(bf, text="설정", command=self._do_setup).pack(side="right", padx=4)
        e1.focus_set()

    def _login(self):
        self.msg.config(text="확인 중...")
        self.update_idletasks()
        try:
            self.reg.unlock(self.v1.get())
        except WrongPassword:
            self.fails += 1
            self.v1.set("")
            self.msg.config(text=f"비밀번호가 맞지 않습니다. ({self.fails}회)")
            if self.fails >= 5:
                self.after(3000, lambda: None)
            return
        self.ok = True
        self.destroy()

    def _do_setup(self):
        p1, p2 = self.v1.get(), self.v2.get()
        if p1 != p2:
            self.msg.config(text="두 비밀번호가 다릅니다.")
            return
        try:
            self.reg.set_master(p1)
        except ValueError as e:
            self.msg.config(text=str(e))
            return
        self.ok = True
        self.destroy()

    def _forgot(self):
        if messagebox.askyesno(
                "비밀번호 초기화",
                "프로그램 비밀번호를 새로 정합니다.\n\n"
                "보안을 위해 저장된 모든 장비의 ID·비밀번호가 삭제됩니다.\n"
                "(고객사·장비 목록은 남습니다)\n\n계속할까요?", parent=self):
            self.reg.reset_all_secrets()
            self._build()


class ChangeMasterDialog(tk.Toplevel):
    def __init__(self, master, reg):
        super().__init__(master)
        self.reg = reg
        self.title("프로그램 비밀번호 변경")
        self.transient(master)
        self.resizable(False, False)
        f = ttk.Frame(self, padding=14)
        f.pack()
        self.vs = [tk.StringVar() for _ in range(3)]
        for i, label in enumerate(("현재 비밀번호", "새 비밀번호", "새 비밀번호 확인")):
            ttk.Label(f, text=label).grid(row=i, column=0, sticky="w", pady=3)
            ttk.Entry(f, textvariable=self.vs[i], show="●", width=24).grid(row=i, column=1, pady=3)
        bf = ttk.Frame(f)
        bf.grid(row=9, column=0, columnspan=2, pady=(10, 0), sticky="e")
        ttk.Button(bf, text="변경", command=self._ok).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="left")
        self.grab_set()

    def _ok(self):
        old, new, new2 = (v.get() for v in self.vs)
        if new != new2:
            messagebox.showwarning("비밀번호 변경", "새 비밀번호가 서로 다릅니다.", parent=self)
            return
        try:
            self.reg.change_master(old, new)
        except WrongPassword:
            messagebox.showerror("비밀번호 변경", "현재 비밀번호가 맞지 않습니다.", parent=self)
            return
        except ValueError as e:
            messagebox.showwarning("비밀번호 변경", str(e), parent=self)
            return
        messagebox.showinfo("비밀번호 변경", "변경했습니다. 저장된 계정 정보도 새 비밀번호로 "
                            "다시 암호화했습니다.", parent=self)
        self.destroy()


# =============================================================== MRS 연결 창
class MrsDialog(tk.Toplevel):
    """MRS 주소 + MRS 아이디·비밀번호(+메일 인증 코드)로 한 번 로그인 → 수집기 열쇠를 받아 암호화 보관."""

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
        ttk.Label(f, text=("현재 연결: " + (app.s.get("mrs_user") or "-")) if on else "아직 MRS 에 연결하지 않았습니다.",
                  font=(FONT[0], FONT[1], "bold")).grid(row=0, column=0, columnspan=2, sticky="w")
        ttk.Label(f, text="MRS 주소").grid(row=1, column=0, sticky="w", pady=(10, 3))
        ttk.Entry(f, textvariable=self.v_url, width=38).grid(row=1, column=1, sticky="w", pady=(10, 3))
        ttk.Label(f, text="MRS 아이디").grid(row=2, column=0, sticky="w", pady=3)
        e = ttk.Entry(f, textvariable=self.v_id, width=24)
        e.grid(row=2, column=1, sticky="w", pady=3)
        ttk.Label(f, text="MRS 비밀번호").grid(row=3, column=0, sticky="w", pady=3)
        pw = ttk.Entry(f, textvariable=self.v_pw, show="●", width=24)
        pw.grid(row=3, column=1, sticky="w", pady=3)
        pw.bind("<Return>", lambda _e: self._connect())
        ttk.Label(f, text="처음 한 번만 로그인합니다. MRS 가 메일로 인증 코드를 보내면 그 코드를 넣습니다.\n"
                          "MRS 비밀번호는 저장하지 않고, MRS 가 준 수집기 열쇠만 프로그램 비밀번호로 암호화해 둡니다.\n"
                          "MRS [오프라인 수집함] 화면에서 이 PC 연결을 끊을 수 있습니다.",
                  foreground="#1a4fa0", justify="left").grid(row=4, column=0, columnspan=2, sticky="w", pady=(8, 0))
        self.msg = ttk.Label(f, text="", foreground="#b00020", wraplength=420)
        self.msg.grid(row=5, column=0, columnspan=2, sticky="w", pady=(6, 0))
        bf = ttk.Frame(f)
        bf.grid(row=9, column=0, columnspan=2, sticky="e", pady=(10, 0))
        if on:
            ttk.Button(bf, text="연결 끊기", command=self._disconnect).pack(side="left", padx=4)
        ttk.Button(bf, text="연결" if not on else "다시 연결", command=self._connect).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="left")
        self.grab_set()
        e.focus_set()

    def _say(self, text):
        self.msg.config(text=text)
        self.update_idletasks()

    def _connect(self):
        url, uid, pw = self.v_url.get().strip(), self.v_id.get().strip(), self.v_pw.get()
        if not (url and uid and pw):
            self._say("MRS 주소, 아이디, 비밀번호를 모두 넣어 주세요.")
            return
        self._say("MRS 에 연결하는 중...")
        cli = Client(url)
        try:
            kind, data = cli.login(uid, pw)
            if kind == "otp":
                for _ in range(5):
                    code = SimpleInput.ask(self, "메일 인증 코드", f"{data} 로 보낸 6자리 인증 코드")
                    if not code:
                        self._say("인증 코드를 넣지 않아 연결을 멈췄습니다.")
                        return
                    try:
                        cli.otp(code)
                        break
                    except MrsError as e:
                        if e.status == 401:
                            raise
                        self._say(str(e))
                else:
                    return
            r = cli.issue_token()
        except MrsError as e:
            self._say(str(e))
            return
        self.v_pw.set("")
        u = r.get("user") or {}
        self.app.s["mrs_url"] = url
        self.app.s["mrs_user"] = u.get("full_name") or u.get("username") or uid
        self.app._save_settings()
        self.app.reg.set_mrs_token(r["token"], self.app.s["mrs_user"])
        self.app.mrs_state, self.app.catalog_at = None, 0
        self.app._sync_now()
        messagebox.showinfo("MRS 연결", f"{self.app.s['mrs_user']} 님으로 연결했습니다.\n\n"
                            "MRS 의 고객·장비·명령어 목록을 받아 오고, 보관함의 로그를 올립니다.\n"
                            "앞으로는 인터넷이 연결될 때마다 자동으로 올립니다.", parent=self)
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
        ttk.Button(bf, text="삭제", command=self._delete).pack(side="left")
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
                                   + ("      (지금 MRS 와 맞추는 중...)" if busy else ""))
        for kind in ("pending", "sent"):
            its = box.items(kind)
            if kind == "sent":
                its = its[-300:][::-1]
            for jp, m in its:
                st = m.get("state", "pending")
                res = m.get("result") or {}
                if st in ("sent", "dup"):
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
                               values=(("⟳ " if st == "uploading" else "✔ " if st in ("sent", "dup") else "") + label,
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
        p = [(jp, m) for jp, k, m in self._picked() if k == "pending"]
        if not p:
            messagebox.showinfo("수집한 로그", "아직 안 올린 로그(대기·보류·실패)를 골라 주세요.", parent=self)
            return
        for jp, m in p:
            if m.get("state") in ("hold", "error"):
                box.release(jp, m)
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
        if unsent and not self.app.reg.verify(PasswordPrompt.ask(self, "프로그램 비밀번호 확인",
                                                                 "올리지 않은 로그를 지웁니다.\n프로그램 비밀번호를 입력하세요.") or ""):
            return
        for jp, _k, _m in p:
            box.delete(jp)
        self.app._show_mrs()
        self._load()


class PreviewDialog(tk.Toplevel):
    """로그 미리보기: 수집이 제대로 됐는지 요약(판정·명령어별 상태·보고서에 쓰는 값) + 원문.
    2026-12-15 사용자 지시: "제대로 수집이 됐는지 눈으로 확인할 수 있도록 미리보기 제공"."""

    def __init__(self, master, app, path, note=""):
        super().__init__(master)
        self.app, self.path = app, path
        self.title(f"로그 미리보기 - {os.path.basename(path)}")
        self.geometry("1060x640")
        try:
            self.sm = preview.summarize(path)
            self.text = open(path, encoding="utf-8-sig", errors="replace").read()
        except OSError as e:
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
        tk.Label(band, bg=band["bg"], text=f"   명령어 {sm['done']} / {sm['total']} 실행 · 정상 {cnt['ok']} · 출력 없음 {cnt['empty']}"
                 f" · 응답 없음 {cnt['timeout']} · 장비 오류 {cnt['error']} · 끊김 {cnt['cut']}   |   결과: {sm['result'] or '없음'}"
                 ).pack(side="left")
        self.lbl_state = tk.Label(band, bg=band["bg"], font=(FONT[0], FONT[1], "bold"))
        self.lbl_state.pack(side="right")
        # ---- 보고서에 쓰는 값 + 확인할 점
        info = ttk.Frame(self, padding=(10, 6, 10, 0))
        info.pack(fill="x")
        h = sm["head"]
        facts = [("고객/장비", h.get("고객/장비", "")), ("점검", h.get("NetApp 점검 로그", "")),
                 ("컨트롤러", h.get("컨트롤러", ""))] + list(sm["facts"].items())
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
        for key, text, w in (("n", "#", 36), ("cmd", "명령어", 220), ("lines", "출력 줄", 60), ("st", "상태", 80)):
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
            ("cDOT 프롬프트 패턴", ttk.Entry(f, textvariable=self.vars["prompt_cdot"], width=34),
             "예) cluster1::>  cluster1::*>"),
            ("7-Mode 프롬프트 패턴", ttk.Entry(f, textvariable=self.vars["prompt_7mode"], width=34),
             "예) filer1>  filer1*>"),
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
        if self.reg:
            ttk.Button(bf, text="프로그램 비밀번호 변경", command=self._change_master).pack(side="left", padx=4)
        ttk.Button(bf, text="기본값", command=self._defaults).pack(side="left", padx=4)
        ttk.Button(bf, text="저장", command=self._save).pack(side="left", padx=4)
        ttk.Button(bf, text="닫기", command=self.destroy).pack(side="left")
        self.grab_set()

    def _change_master(self):
        ChangeMasterDialog(self, self.reg)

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
    root.withdraw()
    root.option_add("*Font", FONT)
    _set_icon(root)
    commands_dir()                      # 처음 실행 시 기본 명령어 파일 복사
    reg = Registry()
    if not MasterLoginDialog.run(root, reg):
        root.destroy()
        return
    root.deiconify()
    App(root, reg)
    root.mainloop()
