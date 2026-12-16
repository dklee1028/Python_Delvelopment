"""콘솔 화면의 마지막 줄이 무엇인지 알아본다 (2026-12-16).

사용자 요청: "앞에 어떤 디렉토리이던간에 인지하도록", "로그인도 인지 못한다",
"시리얼·텔넷·SSH 다 대비", "프롬프트 상태일 때 어느 때건 명령을 실행".

· 줄 앞에 무엇이 붙든(MobaXterm 시각 표시, 터미널 제어 글자, cDOT 명령 디렉토리) 줄 **끝** 모양으로 판단한다.
· 로그인 질문: login: / login as: (SSH) / Username: / User Name:, 비밀번호 질문: Password: / admin@x's password: /
  Password for admin: 처럼 'password' 가 들어 있고 ':' 로 끝나는 줄.
· 프롬프트를 찾으면 그 상태를 나눈다: 바로 명령 가능(ready) / cDOT 명령 디렉토리 안(dir → top) /
  노드쉘(nodeshell → exit) / systemshell(shell → exit) / 서비스 프로세서(sp → system console) /
  모드가 다름(wrong_mode).
"""
import re

_NAME = r"(?=[A-Za-z0-9_.\-]*[A-Za-z])[A-Za-z0-9_.\-]+"          # 글자가 하나는 있어야 (85% 같은 숫자 제외)
PROMPT_TAIL = re.compile(
    r"(?:^|(?<=[\s\]\)]))"                                     # 줄 처음이거나, 앞이 공백·] · )
    r"(?P<p>(?P<sp>SP\s+)?(?P<name>" + _NAME + r"(?:@" + _NAME + r")?)"
    r"(?:(?P<cd>::)(?P<dir>[A-Za-z0-9_ .\-]{0,80}?))?"
    r"(?P<star>\*)?(?P<end>[>#%]))\s*$")

LOGIN_RE = re.compile(r"(?:\blogin(?:\s+as)?|\buser(?:\s*name)?)\s*:\s*$", re.I)
PASS_RE = re.compile(r"\bpass(?:word|code|phrase)\b[^\n]{0,80}?:\s*$", re.I)
LOGIN_FAIL_RE = re.compile(r"login incorrect|access denied|authentication failed|permission denied", re.I)
PAGER_RE = re.compile(r"--\s*more\s*--|press <space> to page down|\(q\)uit", re.I)

READY, DIR, NODESHELL, SHELL, SP, WRONG_MODE = "ready", "dir", "nodeshell", "shell", "sp", "wrong_mode"
# 상태별로 보낼 말 (프롬프트로 돌아가기)
FIX = {DIR: "top", NODESHELL: "exit", SHELL: "exit", SP: "system console"}
FIX_LABEL = {DIR: "cDOT 명령 디렉토리 안 → top 으로 처음 단계로",
             NODESHELL: "노드쉘 안 → exit 로 클러스터 셸로",
             SHELL: "systemshell 안 → exit 로 나가기",
             SP: "서비스 프로세서(SP) → system console 로 콘솔 들어가기"}


class Prompt:
    def __init__(self, m):
        self.text = m.group("p")                    # 프롬프트 그대로 (예: cluster1::>  vfiler1@filer1>)
        self.name = m.group("name")                 # 장비 이름 부분
        self.host = self.name.split("@")[-1]        # vfiler1@filer1 → filer1
        self.cdot = bool(m.group("cd"))
        self.dir = (m.group("dir") or "").strip()
        self.star = bool(m.group("star"))
        self.end = m.group("end")
        self.sp = bool(m.group("sp"))

    def state(self, mode):
        if self.sp:
            return SP
        if self.end in "%#":
            return SHELL
        if self.cdot:
            if mode == "7mode":
                return WRONG_MODE
            return DIR if self.dir else READY
        return NODESHELL if mode == "cdot" else READY

    def __repr__(self):
        return f"Prompt({self.text!r})"


def find(line):
    """줄 끝이 프롬프트 모양이면 Prompt, 아니면 None."""
    m = PROMPT_TAIL.search(line.rstrip())
    return Prompt(m) if m else None


def last_line(text):
    s = text.rstrip()
    return s.split("\n")[-1].strip() if s else ""


def is_login(line):
    return bool(LOGIN_RE.search(line))


def is_password(line):
    return bool(PASS_RE.search(line))


class _Custom:
    """설정 화면의 추가 패턴으로만 맞은 프롬프트 (그대로 명령 가능으로 본다)."""
    def __init__(self, text):
        self.text = text.strip()
        m = re.match(r"[A-Za-z0-9_.\-]+", self.text)
        self.name = m.group(0) if m else self.text
        self.host = self.name
        self.cdot, self.dir, self.star, self.sp = "::" in self.text, "", "*" in self.text, False
        self.end = self.text[-1:] if self.text else ">"

    def state(self, mode):
        return READY


def custom(text):
    return _Custom(text)
