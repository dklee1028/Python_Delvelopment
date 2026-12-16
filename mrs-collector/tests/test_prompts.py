"""프롬프트·로그인 화면 인지 시험 (2026-12-16 사용자: "앞에 어떤 디렉토리이던간에 인지", "로그인도 인지 못한다",
"시리얼·텔넷·SSH 다 대비", "프롬프트 상태일 때 어느 때건 명령을 실행").

python tests/test_prompts.py   (socat 필요)
"""
import datetime
import os
import shutil
import sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import test_engine  # noqa: E402
from inspector import prompts as P  # noqa: E402
from inspector.engine import clean_text  # noqa: E402
from transport_serial import SerialTransport  # noqa: E402

# ---------------------------------------------------------------- 1) 줄 끝 모양 표
TABLE = [
    ("cluster1::>", "cdot", P.READY), ("cluster1::*>", "cdot", P.READY),
    ("[10:00:00] cluster1::storage aggregate>", "cdot", P.DIR), ("cluster1::vserver*>", "cdot", P.DIR),
    ("cluster1-01>", "cdot", P.NODESHELL), ("cluster1-01*>", "cdot", P.NODESHELL),
    ("cluster1-01%", "cdot", P.SHELL), ("SP cluster1-01>", "cdot", P.SP),
    ("filer1>", "7mode", P.READY), ("filer1*>", "7mode", P.READY), ("vfiler1@filer1>", "7mode", P.READY),
    ("cluster1::>", "7mode", P.WRONG_MODE), ("[16/12/2026 10:00:01] filer1>", "7mode", P.READY),
]
for line, mode, exp in TABLE:
    p = P.find(line)
    assert p is not None and p.state(mode) == exp, (line, p and p.state(mode))
for line in ("aggr1   1TB   85%", "<br>", "Press <space> to page down", "login as:", "Last login: Mon Dec 15"):
    assert P.find(line) is None, line
for line in ("login as: ", "cluster1 login: ", "login:", "Username:", "User Name:"):
    assert P.is_login(line) and not P.is_password(line), line
for line in ("Password:", "admin@192.168.0.130's password: ", "Password for admin:", "Enter password:"):
    assert P.is_password(line), line
assert not P.is_login("Last login: Mon Dec 15 10:00:00 2026")
assert clean_text("\x1b]0;cluster1\x07cluster1::> ", False) == "cluster1::> "
assert clean_text("[10:00:00.123] a\n12/15/2026 10:20:30 ev", True) == "a\n12/15/2026 10:20:30 ev"
print(f"[OK] 줄 끝 모양 표 {len(TABLE)}개 · 아닌 줄 5개 · 로그인 질문 5개 · 비밀번호 질문 4개 · 제어 글자/시각 지우기")


# ---------------------------------------------------------------- 2) 가짜 장비로 실제 점검
def case(title, mode, flags, user="admin", expect="결과 : 완료", prompt_has=None):
    path, ev, items, tmp = test_engine.run_case(mode, "regular", username=user,
                                                fake_args=(user or "root", "netapp1!", "", flags))
    errs = [d for k, d in ev if k == "error"]
    assert path, f"{title}: {errs[-1:] or ev[-3:]}"
    text = open(path, encoding="utf-8-sig").read()
    heads, cmds = test_engine.check(path, items, expect)
    if prompt_has:
        assert f"\n{prompt_has} " in text, f"{title}: 명령 줄에 프롬프트 {prompt_has} 없음"
    shutil.rmtree(tmp, ignore_errors=True)
    print(f"[OK] {title}: 명령어 {len(heads)}개")


case("SSH 'login as:' → \"admin@..'s password:\" 로그인", "cdot", "ssh", prompt_has="cluster1::>")
case("cDOT 명령 디렉토리 안(cluster1::storage aggregate>) → top 후 실행", "cdot", "dir", prompt_has="cluster1::>")
case("노드쉘(cluster1-01>) → exit 후 실행", "cdot", "node", prompt_has="cluster1::>")
case("systemshell(cluster1-01%) → exit 후 실행", "cdot", "sys", prompt_has="cluster1::>")
case("서비스 프로세서(SP) → system console → 로그인 후 실행", "cdot", "sp,ssh", prompt_has="cluster1::>")
case("페이지에서 멈춘 화면 → q 후 실행", "cdot", "pager", prompt_has="cluster1::>")
case("프롬프트 앞 터미널 제목 제어 글자", "cdot", "osc,shell", prompt_has="cluster1::>")
case("7-Mode vfiler 프롬프트(vfiler1@filer1>)", "7mode", "vfiler", prompt_has="vfiler1@filer1>")
case("7-Mode SSH(login as:)", "7mode", "ssh", user="root", prompt_has="filer1>")

# 모드가 다름 → 화면 끝 몇 줄과 함께 알림
path, ev, items, tmp = test_engine.run_case("7mode", "regular", fake_args=("admin", "netapp1!", "", "shell"),
                                            mode_override="cdot")
errs = [d for k, d in ev if k == "error"]
assert path is None and errs and "cDOT 로 바꿔" in errs[0] and "마지막으로 본 화면" in errs[0], errs
print("[OK] 7-Mode 로 등록했는데 cDOT 화면 → 모드 바꾸라는 안내 + 마지막 화면")

# 잘못된 비밀번호(SSH) → 실패 안내
path, ev, items, tmp = test_engine.run_case("cdot", "regular", password="wrong", fake_args=("admin", "netapp1!", "", "ssh"))
errs = [d for k, d in ev if k == "error"]
assert path is None and errs and "로그인 실패" in errs[0], ev[-3:]
assert "wrong" not in errs[0], "비밀번호가 안내에 보임"
print("[OK] SSH 잘못된 비밀번호: 로그인 실패 안내 (비밀번호는 가림)")


# 2026-12-16 사용자: 로그인은 MobaXterm 에서 직접 → 수집기는 로그인 화면이면 아무것도 치지 않고 안내
for flags, title in (("ssh", "SSH login as:"), ("", "콘솔 login:")):
    path, ev, items, tmp = test_engine.run_case("cdot", "regular", username="", password="",
                                                fake_args=("admin", "netapp1!", "", flags))
    errs = [d for k, d in ev if k == "error"]
    assert path is None and errs and "직접 로그인" in errs[0], (title, errs)
    print(f"[OK] 로그인 안 된 화면({title}) → 'MobaXterm 에서 직접 로그인' 안내, 아이디·비밀번호 안 침")
path, ev, items, tmp = test_engine.run_case("cdot", "regular", username="", password="",
                                            fake_args=("admin", "netapp1!", "", "shell"))
assert path and "결과 : 완료" in open(path, encoding="utf-8-sig").read(), ev[-3:]
print("[OK] 이미 로그인된 프롬프트 → 계정 없이 바로 점검")


# ---------------------------------------------------------------- 3) MobaXterm 처럼 줄 단위 기록 + 다른 시각 모양
class MobaLike(SerialTransport):
    needs_probe = True
    strip_timestamps = True

    def __init__(self, *a, **k):
        super().__init__(*a, **k)
        self._hold = ""

    def read(self):
        data = self._hold + super().read()
        if "\n" not in data:
            self._hold = data
            return ""
        cut = data.rfind("\n") + 1
        self._hold = data[cut:]
        ts = datetime.datetime.now().strftime("[%d/%m/%Y %H:%M:%S] ")
        return "".join(ts + ln for ln in data[:cut].splitlines(True))


test_engine.SerialTransport = MobaLike
case("MobaXterm 방식 + [16/12/2026 ..] 시각 + SSH 로그인", "cdot", "ssh", prompt_has="cluster1::>")
case("MobaXterm 방식 + 명령 디렉토리 안", "cdot", "dir,shell", prompt_has="cluster1::>")
case("MobaXterm 방식 + 7-Mode SSH", "7mode", "ssh", user="root", prompt_has="filer1>")
print("모든 프롬프트·로그인 시험 통과")
