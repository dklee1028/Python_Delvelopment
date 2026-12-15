"""점검 실행 엔진.

핵심 원리
  1) 명령어를 하나 보낸다.
  2) 스토리지가 그 명령어를 화면에 되돌려 보여주는 것(에코)을 확인한다.
  3) 출력이 끝나고 프롬프트(cDOT 'xxx::>' / 7-Mode 'xxx>')가 다시 나올 때까지 기다린다.
  4) 그 사이 출력만 잘라서 로그 파일에 '명령어별 구역'으로 저장한 뒤 다음 명령어로 간다.
  → 한 번에 붙여넣기 할 때처럼 출력이 섞이거나 순서가 뒤바뀌지 않는다.
"""
import datetime as _dt
import os
import re
import threading
import time

from .commands import LEVELS, MODES

ANSI_RE = re.compile(r"\x1b\[[0-?]*[ -/]*[@-~]|\x1b[@-Z\\-_]|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]")
LEAD_TS_RE = re.compile(r"^\[?\d{4}[-/.]\d{2}[-/.]\d{2}[ T]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?\]?\s?")
HOST_RE = re.compile(r"^([A-Za-z0-9_.\-]+)")
LOGIN_RE = re.compile(r"(login|username|user name)\s*:\s*$", re.I)
PASS_RE = re.compile(r"password\s*:\s*$", re.I)
LOGIN_FAIL_RE = re.compile(r"login incorrect|access denied|authentication failed", re.I)


def clean_text(text, strip_timestamps=False):
    """줄바꿈 통일, 화면제어문자 제거."""
    text = text.replace("\r\n", "\n")
    # 단독 \r 은 같은 줄 덮어쓰기 → 줄바꿈으로 취급하지 않고 버린다
    text = text.replace("\r", "")
    text = ANSI_RE.sub("", text.replace("\t", "    "))
    if strip_timestamps:
        text = "\n".join(LEAD_TS_RE.sub("", ln) for ln in text.split("\n"))
    return text


def safe_name(text):
    """파일 이름에 쓸 수 없는 글자를 _ 로 바꾼다."""
    return re.sub(r'[\\/:*?"<>|\s]+', "_", text).strip("_")


class Cancelled(Exception):
    pass


class LoginError(Exception):
    pass


class Runner:
    """점검 한 번을 실행한다. 별도 스레드에서 run() 을 호출한다.

    transport 는 다음 기능을 가진 객체:
        send_line(text), send_ctrl_c(), read() -> str (새로 들어온 글자, 없으면 '')
        needs_probe (bool): 프롬프트가 로그 파일에 늦게 기록되는 방식(MobaXterm)이면 True
        strip_timestamps (bool)
    """

    def __init__(self, transport, mode, level, items, out_dir, settings, on_event,
                 username="", password="", label="", controller=None):
        self.t = transport
        self.mode = mode
        self.level = level
        self.items = list(items)
        self.out_dir = out_dir
        self.s = settings
        self.on_event = on_event            # on_event(kind, data) → GUI 로 전달
        self.prompt_re = re.compile(settings["prompt_cdot"] if mode == "cdot"
                                    else settings["prompt_7mode"])
        self.idle_timeout = float(settings.get("idle_timeout", 120))
        self._cancel = threading.Event()
        self.log_path = None
        self.hostname = "storage"
        self.username = username
        self.password = password
        self.label = label                  # 고객사_시스템_노드 (로그 파일 이름 앞부분)
        self.controller = controller or {}  # {"node":..., "ip":...}
        self.prompt = ""                    # 장비 프롬프트 그대로 (예: cluster1::>  filer1>)
        self.started = None

    # ------------------------------------------------------------------ 공용
    def cancel(self):
        self._cancel.set()

    def _check_cancel(self):
        if self._cancel.is_set():
            raise Cancelled()

    def _sleep(self, sec):
        end = time.monotonic() + sec
        while time.monotonic() < end:
            self._check_cancel()
            time.sleep(min(0.1, max(0.0, end - time.monotonic())))

    def _emit(self, kind, data=None):
        try:
            self.on_event(kind, data)
        except Exception:
            pass

    def _read(self):
        data = self.t.read()
        if data:
            self._emit("raw", data)
        return data

    def _last_line_is_prompt(self, text):
        lines = text.rstrip().split("\n")
        return bool(lines) and bool(self.prompt_re.match(lines[-1].strip()))

    # ------------------------------------------------------------ 프롬프트
    def _sync_prompt(self, timeout=15.0):
        """Enter 를 보내 프롬프트가 나오는지 확인. 프롬프트 문자열을 돌려준다.

        로그인 화면(login: / Password:)이 나오면 등록된 ID/비밀번호로 자동 로그인한다.
        """
        self._drain(0.5)
        buf = ""
        tries = 0
        logins = 0
        deadline = time.monotonic() + timeout
        next_enter = 0.0
        user_sent_at = None                 # ID 를 보낸 시각 (비밀번호 질문 대기 중)
        while time.monotonic() < deadline:
            self._check_cancel()
            now = time.monotonic()
            # MobaXterm 로그는 'Password:' 처럼 줄바꿈 없는 질문을 늦게 기록할 수 있다.
            # ID 를 보낸 뒤 3초 안에 질문이 안 보이면 비밀번호 질문으로 보고 진행한다.
            if user_sent_at and self.t.needs_probe and now - user_sent_at >= 3.0:
                buf = ""
                user_sent_at = None
                self._send_password()
                deadline = time.monotonic() + timeout
                tries = 3
                next_enter = time.monotonic() + 8
                continue
            if now >= next_enter and tries < 4:
                self.t.send_line("")
                tries += 1
                next_enter = now + max(2.0, timeout / 4)
            chunk = self._read()
            if not chunk:
                time.sleep(0.05)
                continue
            buf += clean_text(chunk, self.t.strip_timestamps)
            last = buf.rstrip().split("\n")[-1].strip() if buf.strip() else ""
            if self._last_line_is_prompt(buf):
                self._drain(0.7)
                self.prompt = last
                return last
            if LOGIN_FAIL_RE.search(buf[-200:]) and logins >= 1:
                raise LoginError("로그인 실패: ID 또는 비밀번호를 확인해 주세요.")
            if LOGIN_RE.search(last):
                if not self.username and self.mode == "7mode":
                    # 7-Mode 콘솔은 root 만 있으면 'Password:' 만 묻고, 다른 관리자 계정이 있으면 'login:' 을 먼저 묻는다
                    # (NetApp 7-Mode 관리 안내서 '콘솔 접속'). ID 를 비워 둔 7-Mode 는 root 로 로그인.
                    self.username = "root"
                if not self.username:
                    raise LoginError("스토리지가 로그인을 요구하지만 등록된 ID가 없습니다.\n"
                                     "장비 관리에서 ID/비밀번호를 등록하거나 직접 로그인해 주세요.")
                if logins >= 2:
                    raise LoginError("로그인 실패: ID 또는 비밀번호를 확인해 주세요.")
                self._emit("status", f"자동 로그인 중... (ID: {self.username})")
                time.sleep(0.3)
                buf = ""
                self.t.send_line(self.username)
                user_sent_at = time.monotonic()
                logins += 1
                deadline = time.monotonic() + timeout
                tries = 4
            elif PASS_RE.search(last):
                time.sleep(0.3)
                buf = ""
                user_sent_at = None
                self._send_password()
                deadline = time.monotonic() + timeout
                tries = 3                            # 로그인 후 프롬프트가 안 오면 Enter 한 번 더
                next_enter = time.monotonic() + 8
        return None

    def _send_password(self):
        if not self.password:
            raise LoginError("스토리지가 비밀번호를 요구하지만 등록된 비밀번호가 없습니다.")
        self.t.send_line(self.password)

    def _node_mismatch(self):
        """7-Mode 는 프롬프트에 노드(호스트) 이름이 나오므로, 선택한 컨트롤러와 다르면 알려준다.
        (cDOT 프롬프트는 클러스터 이름이라 비교하지 않는다)"""
        node = (self.controller or {}).get("node", "")
        if self.mode == "7mode" and node and self.hostname.lower() != node.lower():
            return (f"선택한 컨트롤러({node})와 콘솔의 장비 이름({self.hostname})이 다릅니다. "
                    "케이블이 다른 컨트롤러에 연결되었을 수 있습니다.")
        return ""

    def login(self):
        """점검 없이 접속(자동 로그인)만 한다. 성공하면 프롬프트 문자열."""
        try:
            prompt = self._sync_prompt(timeout=20)
        except Cancelled:
            return None
        except (LoginError, IOError) as e:
            self._emit("error", str(e))
            return None
        if not prompt:
            self._emit("error", f"{MODES[self.mode]} 프롬프트를 찾지 못했습니다. 연결 상태와 "
                       "cDOT / 7-Mode 선택을 확인해 주세요.")
            return None
        m = HOST_RE.match(prompt)
        if m:
            self.hostname = m.group(1)
        warn = self._node_mismatch()
        if warn:
            self._emit("error", warn)
        return prompt

    def _drain(self, quiet=0.5):
        """남아 있는 출력을 버린다 (quiet 초 동안 조용해질 때까지)."""
        last = time.monotonic()
        stop = last + 10
        while time.monotonic() - last < quiet and time.monotonic() < stop:
            if self._read():
                last = time.monotonic()
            else:
                time.sleep(0.05)

    def _run_command(self, cmd):
        """명령어 하나 실행. (출력, 상태) 반환. 상태: ok / timeout"""
        self.t.send_line(cmd)
        buf = ""
        self._partial = ""
        echo_key = cmd.strip()[:20]
        echo_pos = -1
        sent_at = last_data = time.monotonic()
        probed_at = 0.0
        while True:
            self._check_cancel()
            chunk = self._read()
            now = time.monotonic()
            if chunk:
                buf += clean_text(chunk, self.t.strip_timestamps)
                last_data = now
                self._partial = buf
            if echo_pos < 0:
                echo_pos = buf.find(echo_key)
                if echo_pos < 0 and now - sent_at > 10 and buf.strip():
                    echo_pos = 0           # 에코가 보이지 않는 장비 → 그냥 진행
            if echo_pos >= 0:
                body = buf[echo_pos:]
                nl = body.find("\n")
                after_echo = body[nl + 1:] if nl >= 0 else ""
                if nl >= 0 and self._last_line_is_prompt(after_echo) and now - last_data >= 0.3:
                    return self._strip_section(after_echo), "ok"
                # MobaXterm 로그는 마지막 프롬프트 줄을 늦게 기록할 수 있어 Enter 로 밀어낸다
                if (self.t.needs_probe and nl >= 0 and now - last_data >= 3.0
                        and now - probed_at >= 6.0):
                    self.t.send_line("")
                    probed_at = now
            if now - last_data >= self.idle_timeout:
                self.t.send_ctrl_c()
                self._sync_prompt(timeout=10)
                body = buf[echo_pos:] if echo_pos >= 0 else buf
                nl = body.find("\n")
                return self._strip_section(body[nl + 1:] if nl >= 0 else body), "timeout"
            if not chunk:
                time.sleep(0.05)

    def _strip_section(self, text):
        lines = text.rstrip().split("\n")
        while lines and self.prompt_re.match(lines[-1].strip()):
            lines.pop()                    # 끝의 프롬프트 줄(들) 제거
        while lines and not lines[0].strip():
            lines.pop(0)
        return "\n".join(ln.rstrip() for ln in lines)

    # ----------------------------------------------------------------- 실행
    def run(self):
        started = self.started = _dt.datetime.now()
        status = "완료"
        done = 0
        timeouts = []
        f = None
        cmds = [v for k, v in self.items if k == "cmd"]
        if self.mode == "cdot" and self.s.get("cdot_set_rows", True) \
                and not any(c.startswith("set -rows") for c in cmds):
            self.items.insert(0, ("cmd", "set -rows 0"))
        total = sum(1 for k, _ in self.items if k == "cmd")
        try:
            self._emit("status", "스토리지 프롬프트 확인 중...")
            try:
                prompt = self._sync_prompt(timeout=20)
            except LoginError as e:
                self._emit("error", str(e))
                status = "시작 실패"
                return None
            if not prompt:
                self._emit("error",
                           f"{MODES[self.mode]} 프롬프트를 찾지 못했습니다.\n\n"
                           "· 스토리지에 로그인되어 있는지\n"
                           "· cDOT / 7-Mode 선택이 맞는지\n"
                           "· 연결(포트/창) 설정이 맞는지 확인해 주세요.")
                status = "시작 실패"
                return None
            m = HOST_RE.match(prompt)
            if m:
                self.hostname = m.group(1)
            stamp = started.strftime("%Y%m%d_%H%M%S")
            prefix = safe_name(self.label) + "_" if self.label else ""
            name = f"{prefix}{self.hostname}_{MODES[self.mode]}_{LEVELS[self.level]}_{stamp}.log"
            os.makedirs(self.out_dir, exist_ok=True)
            self.log_path = os.path.join(self.out_dir, name)
            f = open(self.log_path, "w", encoding="utf-8-sig")
            f.write("=" * 78 + "\n")
            f.write(f" NetApp 점검 로그 : {MODES[self.mode]} {LEVELS[self.level]} 점검\n")
            if self.label:
                f.write(f" 고객/장비    : {self.label}\n")
            if self.controller:
                f.write(f" 컨트롤러     : {self.controller.get('node', '')}"
                        f"  (IP {self.controller.get('ip') or '-'})\n")
            f.write(f" 프롬프트 이름: {self.hostname}\n")
            warn = self._node_mismatch()
            if warn:
                f.write(f" ※ 확인 필요  : {warn}\n")
                self._emit("status", warn)
            f.write(f" 시작 시각    : {started:%Y-%m-%d %H:%M:%S}\n")
            f.write(f" 명령어 수    : {total}\n")
            f.write("=" * 78 + "\n\n")
            f.flush()

            n = 0
            for kind, value in self.items:
                self._check_cancel()
                if kind == "wait":
                    self._emit("status", f"{int(value)}초 대기 중 (수집 구간)...")
                    f.write(f"[대기 {int(value)}초]\n\n")
                    self._sleep(value)
                    continue
                n += 1
                self._emit("progress", (n, total, value))
                t0 = time.monotonic()
                ts = _dt.datetime.now()
                f.write("#" * 78 + "\n")
                f.write(f"# [{n:02d}/{total:02d}] {value}\n")
                f.write(f"# 실행 시각: {ts:%Y-%m-%d %H:%M:%S}\n")
                f.write("#" * 78 + "\n")
                # MRS 파서가 명령어 구역·date 출력(수집 일시)을 알아보도록 장비 프롬프트를 그대로 붙인 명령 줄 (2026-12-15)
                f.write(f"{self.prompt or self.hostname + ('::>' if self.mode == 'cdot' else '>')} {value}\n")
                f.flush()
                try:
                    out, st = self._run_command(value)
                except Cancelled:
                    part = getattr(self, "_partial", "")
                    nl = part.find("\n")
                    if nl >= 0:
                        f.write(self._strip_section(part[nl + 1:]) + "\n")
                    f.write("\n*** 사용자 취소로 이 명령어 출력이 중간에 끊겼습니다 ***\n\n")
                    raise
                f.write(out + "\n")
                if st == "timeout":
                    timeouts.append(value)
                    f.write(f"\n*** {int(self.idle_timeout)}초 동안 응답이 없어 Ctrl+C 로 "
                            "중지하고 다음 명령어로 넘어갔습니다 ***\n")
                f.write(f"# (소요 {time.monotonic() - t0:.1f}초)\n\n")
                f.flush()
                done += 1
        except Cancelled:
            status = "중단 (사용자 취소)"
            try:
                self.t.send_ctrl_c()
            except Exception:
                pass
        except Exception as e:           # 연결 끊김 등
            status = f"중단 (오류: {e})"
            self._emit("error", f"점검 중 오류가 발생했습니다.\n{e}")
        finally:
            if f:
                if timeouts and status == "완료":
                    status = f"완료 (응답 없음 {len(timeouts)}건)"
                ended = _dt.datetime.now()
                f.write("=" * 78 + "\n")
                f.write(f" 결과 : {status}\n")
                f.write(f" 실행 : {done} / {total} 명령어\n")
                if timeouts:
                    f.write(" 응답 없음 : " + ", ".join(timeouts) + "\n")
                f.write(f" 종료 시각 : {ended:%Y-%m-%d %H:%M:%S}"
                        f"  (총 {int((ended - started).total_seconds())}초)\n")
                f.write("=" * 78 + "\n")
                f.close()
                if status.startswith("중단") and self.log_path:
                    base, ext = os.path.splitext(self.log_path)
                    new = base + "_중단" + ext
                    try:
                        os.replace(self.log_path, new)
                        self.log_path = new
                    except OSError:
                        pass
            self._emit("finished", (status, self.log_path, started))
        return self.log_path
