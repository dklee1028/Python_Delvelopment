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

from . import prompts
from .commands import LEVELS, MODES

# OSC(터미널 제목 바꾸기 등: ESC ] ... BEL/ESC \) 를 통째로 먼저 지운다 → '0;title' 같은 글자가 프롬프트 앞에 남지 않게
OSC_RE = re.compile(r"\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)?")
ANSI_RE = re.compile(r"\x1b\[[0-?]*[ -/]*[@-~]|\x1b[@-Z\\-_]|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]")
# MobaXterm 줄 앞 시각 표시: 2026-12-16 10:00:00 / [16/12/2026 10:00:00] / [10:00:00] / [10:00:00.123]
# (괄호 없는 12/15/2026 10:20:30 은 장비 이벤트 시각일 수 있어 지우지 않는다)
LEAD_TS_RE = re.compile(r"^(?:\[?\d{4}[-/.]\d{2}[-/.]\d{2}[ T]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?\]?"
                        r"|\[(?:\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4}[ T])?\d{1,2}:\d{2}:\d{2}(?:[.,]\d+)?\])\s?")
HOST_RE = re.compile(r"^([A-Za-z0-9_.\-]+)")
LOGIN_RE = prompts.LOGIN_RE
PASS_RE = prompts.PASS_RE
LOGIN_FAIL_RE = prompts.LOGIN_FAIL_RE


def clean_text(text, strip_timestamps=False):
    """줄바꿈 통일, 화면제어문자 제거."""
    text = text.replace("\r\n", "\n")
    # 단독 \r 은 같은 줄 덮어쓰기 → 줄바꿈으로 취급하지 않고 버린다
    text = text.replace("\r", "")
    text = ANSI_RE.sub("", OSC_RE.sub("", text.replace("\t", "    ")))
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


LOGIN_FIRST = ("스토리지가 로그인 화면입니다.\n"
               "MobaXterm 에서 직접 로그인해서 프롬프트(예: cluster1::>  filer1>)가 보이게 한 뒤 다시 [점검]을 눌러 주세요.\n"
               "(수집기는 장비 ID·비밀번호를 저장하지 않습니다)")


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
        # 설정 화면의 '추가 프롬프트 패턴'(정규식). 기본 모양은 prompts.py 가 줄 끝으로 알아본다.
        try:
            self.extra_re = re.compile(settings.get("prompt_cdot" if mode == "cdot" else "prompt_7mode") or "(?!)")
        except re.error:
            self.extra_re = re.compile("(?!)")
        self.host_key = ""                  # 배운 프롬프트의 장비 이름 (점검 중에는 이 이름의 프롬프트만 인정)
        self._seen = ""                     # 프롬프트를 찾는 동안 본 화면 (못 찾으면 끝 몇 줄을 알려 줌)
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

    def _prompt_of(self, line):
        """줄 끝이 프롬프트 모양이면 prompts.Prompt (앞에 무엇이 붙든)."""
        p = prompts.find(line)
        if p is None:
            m = self.extra_re.search(line.strip())
            if m:
                p = prompts.find(m.group(0)) or prompts.custom(m.group(0))
        return p

    def _last_line_is_prompt(self, text):
        p = self._prompt_of(prompts.last_line(text))
        if p is None:
            return False
        # 점검 중에는 배운 장비 이름의 프롬프트만 (출력 속 우연히 '>' 로 끝나는 줄 무시)
        return not self.host_key or p.name.lower() == self.host_key.lower()

    def screen_tail(self, n=8):
        """프롬프트·로그인 화면을 못 찾았을 때 알려 줄, 수집기가 마지막으로 본 화면 몇 줄."""
        lines = [ln.rstrip() for ln in self._seen.rstrip().split("\n") if ln.strip()][-n:]
        text = "\n".join(lines)
        if self.password:
            text = text.replace(self.password, "********")
        return text or "(아무 글자도 들어오지 않았습니다. MobaXterm 창 선택과 '세션 로그 저장' 설정을 확인해 주세요)"

    def _with_tail(self, msg):
        return f"{msg}\n\n수집기가 마지막으로 본 화면:\n{self.screen_tail()}"

    # ------------------------------------------------------------ 프롬프트
    def _sync_prompt(self, timeout=15.0):
        """Enter 를 보내 프롬프트를 찾고, 그 자리에서 배운다. 프롬프트 문자열을 돌려준다.

        · 줄 앞에 무엇이 붙든 줄 끝 모양으로 판단 (prompts.py)
        · 같은 프롬프트 줄이 Enter 사이로 두 번 나오면 그 줄을 이 장비의 프롬프트로 배운다
        · 명령 디렉토리·노드쉘·systemshell·SP 에 있으면 top / exit / system console 로 돌아온다
          (사용자 2026-12-16 "프롬프트 상태일 때 어느 때건 명령을 실행하라고 하면 실행이 되게")
        · 로그인 화면(login: / login as: / Username: / ...password:)이면: 계정을 받은 경우(시험)만 자동 로그인,
          수집기 화면에서는 계정을 넘기지 않으므로 "MobaXterm 에서 직접 로그인" 안내 (2026-12-16)
        """
        self._drain(0.5)
        self._seen = ""
        buf = ""
        enters = 0
        logins = 0
        pw_tries = 0                        # 비밀번호를 보낸 횟수
        pagers = 0
        fixes = {}
        cand, seen = None, 0
        ctrl_c_sent = False
        deadline = time.monotonic() + timeout
        next_enter = 0.0
        gap = max(2.0, timeout / 5)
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
                pw_tries += 1
                deadline = time.monotonic() + timeout
                enters = 3
                next_enter = time.monotonic() + 8
                continue
            if now >= next_enter and enters < 7:
                if enters == 3 and cand is None and not ctrl_c_sent:
                    # Enter 를 세 번 보내도 모르는 화면 → 명령이 돌고 있거나 치다 만 글자가 있을 수 있어 Ctrl+C 한 번
                    self.t.send_ctrl_c()
                    ctrl_c_sent = True
                else:
                    self.t.send_line("")
                enters += 1
                next_enter = now + gap
            chunk = self._read()
            if not chunk:
                time.sleep(0.05)
                continue
            text = clean_text(chunk, self.t.strip_timestamps)
            buf += text
            self._seen = (self._seen + text)[-3000:]
            last = prompts.last_line(buf)
            p = self._prompt_of(last)
            if p is not None:
                st = p.state(self.mode)
                if st == prompts.READY:
                    if p.text == cand:
                        seen += 1
                    else:
                        cand, seen = p.text, 1
                    if seen >= 2:
                        self._drain(0.7)
                        self.prompt = p.text
                        self.host_key = p.name
                        self.hostname = p.host
                        return p.text
                    # 한 번 더 Enter → 같은 줄이 또 나오면 이 장비의 프롬프트로 배운다
                    buf = ""
                    self._drain(0.3)
                    self.t.send_line("")
                    next_enter = time.monotonic() + gap
                    continue
                if st == prompts.WRONG_MODE:
                    raise LoginError(f"화면에 cDOT 프롬프트({p.text})가 보입니다.\n"
                                     "장비 관리에서 이 장비의 모드를 cDOT 로 바꿔 주세요.")
                n = fixes.get(st, 0)
                if n >= (1 if st == prompts.NODESHELL else 2):
                    if st == prompts.NODESHELL:
                        raise LoginError(f"cDOT 프롬프트(이름::>)가 나오지 않고 '{p.text}' 가 보입니다.\n"
                                         "7-Mode 장비라면 장비 관리에서 모드를 7-Mode 로 바꿔 주세요.")
                    raise LoginError(f"'{p.text}' 에서 명령 프롬프트로 돌아오지 못했습니다.\n"
                                     "MobaXterm 에서 직접 프롬프트로 돌아온 뒤 다시 실행해 주세요.")
                fixes[st] = n + 1
                self._emit("status", f"{prompts.FIX_LABEL[st]} ({p.text})")
                buf, cand, seen = "", None, 0
                self._drain(0.3)
                self.t.send_line(prompts.FIX[st])
                deadline = time.monotonic() + timeout
                next_enter = time.monotonic() + gap
                continue
            if prompts.PAGER_RE.search(last) and pagers < 3:
                # 앞 명령 출력이 페이지에서 멈춰 있음 → q 로 끝내기
                pagers += 1
                buf = ""
                self.t.send_line("q")
                next_enter = time.monotonic() + gap
                continue
            if LOGIN_FAIL_RE.search(buf[-200:]) and (logins or pw_tries):
                raise LoginError("로그인 실패: ID 또는 비밀번호를 확인해 주세요.")
            if (prompts.is_password(last) or prompts.is_login(last)) and not self.password:
                # 2026-12-16 사용자: "깔끔하게 로그인 된 상태에서 할 수 있도록" → 수집기는 로그인하지 않는다
                raise LoginError(LOGIN_FIRST)
            if prompts.is_password(last):
                if pw_tries >= 2:
                    raise LoginError("로그인 실패: 비밀번호를 다시 묻습니다. ID 또는 비밀번호를 확인해 주세요.")
                time.sleep(0.3)
                buf = ""
                cand = None
                user_sent_at = None
                self._send_password()
                pw_tries += 1
                deadline = time.monotonic() + timeout
                enters = 3                           # 로그인 후 프롬프트가 안 오면 Enter 한 번 더
                ctrl_c_sent = True                   # 로그인 직후에는 Ctrl+C 보내지 않음
                next_enter = time.monotonic() + 8
            elif prompts.is_login(last):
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
                cand = None
                self.t.send_line(self.username)
                user_sent_at = time.monotonic()
                logins += 1
                deadline = time.monotonic() + timeout
                enters = 4
                ctrl_c_sent = True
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
            self._emit("error", self._with_tail(str(e)))
            return None
        if not prompt:
            self._emit("error", self._with_tail(f"{MODES[self.mode]} 프롬프트를 찾지 못했습니다. 연결 상태와 "
                                                "cDOT / 7-Mode 선택을 확인해 주세요."))
            return None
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
        while lines and lines[-1].strip() and self._last_line_is_prompt(lines[-1]):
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
                self._emit("error", self._with_tail(str(e)))
                status = "시작 실패"
                return None
            if not prompt:
                self._emit("error", self._with_tail(
                           f"{MODES[self.mode]} 프롬프트를 찾지 못했습니다.\n\n"
                           "· 스토리지에 로그인되어 있는지\n"
                           "· cDOT / 7-Mode 선택이 맞는지\n"
                           "· 연결(포트/창) 설정이 맞는지 확인해 주세요."))
                status = "시작 실패"
                return None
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
