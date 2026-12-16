"""가상 장비로 엔진 자동 테스트: python tests/test_engine.py"""
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
os.environ.setdefault("MRS_COLLECTOR_HOME", tempfile.mkdtemp())   # 이 PC 설정을 건드리지 않게

from inspector import commands, settings  # noqa: E402
from inspector.engine import Runner  # noqa: E402
from transport_serial import SerialTransport  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))


def run_case(mode, level, password="netapp1!", cancel_after=None, controller=None, username="admin", fake_args=(), mode_override=None):
    tmp = tempfile.mkdtemp()
    a, b = os.path.join(tmp, "ttyA"), os.path.join(tmp, "ttyB")
    socat = subprocess.Popen(["socat", f"pty,raw,echo=0,link={a}", f"pty,raw,echo=0,link={b}"],
                             stderr=subprocess.DEVNULL)
    for _ in range(50):
        if os.path.exists(a) and os.path.exists(b):
            break
        time.sleep(0.1)
    fake = subprocess.Popen([sys.executable, os.path.join(HERE, "fake_netapp.py"), b, mode_override or mode, *fake_args])
    time.sleep(0.5)
    t = SerialTransport(a, 9600)
    t.open()
    t.start_capture()
    s = dict(settings.DEFAULTS)
    events = []
    items = commands.load(mode, level)
    r = Runner(t, mode, level, items, tmp, s, lambda k, d: events.append((k, d)),
               username=username, password=password, label="테스트고객_장비1",
               controller=controller)
    if cancel_after:
        import threading
        threading.Timer(cancel_after, r.cancel).start()
    path = r.run()
    t.close()
    fake.kill()
    socat.kill()
    return path, events, items, tmp


def check(path, items, expect_status):
    text = open(path, encoding="utf-8-sig").read()
    cmds = [v for k, v in items if k == "cmd"]
    heads = re.findall(r"^# \[(\d+)/(\d+)\] (.*)$", text, re.M)
    sections = re.split(r"^#{78}\n# \[\d+/\d+\].*\n# 실행 시각.*\n#{78}\n", text, flags=re.M)[1:]
    for (n, total, cmd), body in zip(heads, sections):
        out_lines = [ln for ln in body.split("\n") if " output line " in ln]
        bad = [ln for ln in out_lines if not ln.startswith(cmd + " output line")]
        assert not bad, f"섞인 출력 발견: {cmd}: {bad[:2]}"
        nums = [int(ln.split(" output line ")[1][:3]) for ln in out_lines]
        assert nums == list(range(1, len(nums) + 1)), f"순서 이상: {cmd}"
    assert "netapp1!" not in text, "비밀번호가 로그에 남음!"
    assert expect_status in text, text[-500:]
    return heads, cmds


if __name__ == "__main__":
    ok = True
    for mode in ("cdot", "7mode"):
        path, ev, items, tmp = run_case(mode, "regular")
        heads, cmds = check(path, items, "결과 : 완료")
        exp = (["set -rows 0"] if mode == "cdot" else []) + cmds
        assert [h[2] for h in heads] == exp, "명령어 순서 다름"
        print(f"[OK] {mode} 평시(정기): {len(heads)}개 명령어, 순서·구역 정상 → {os.path.basename(path)}")
        shutil.rmtree(tmp, ignore_errors=True)
    path, ev, items, tmp = run_case("7mode", "special", cancel_after=6)
    assert path.endswith("_중단.log"), path
    check(path, items, "중단 (사용자 취소)")
    print(f"[OK] 취소: 부분 로그 저장 → {os.path.basename(path)}")
    path, ev, items, tmp = run_case("cdot", "regular", password="wrong")
    errs = [d for k, d in ev if k == "error"]
    assert path is None and errs and "로그인 실패" in errs[0], ev[-3:]
    print("[OK] 잘못된 비밀번호: 로그인 실패 안내")
    path, ev, items, tmp = run_case("7mode", "regular", controller={"node": "filer2", "ip": "10.0.0.2"})
    text = open(path, encoding="utf-8-sig").read()
    assert "컨트롤러     : filer2\n" in text and "(IP" not in text and "확인 필요" in text   # 2026-12-16 IP 표시 없앰
    print("[OK] 7-Mode 컨트롤러 이름 불일치 경고 기록")
    # 7-Mode 콘솔 로그인 방식 (2026-12-15 사용자: "7모드시에는 패스워드만 입력하게 되어 있지 않나?")
    path, ev, items, tmp = run_case("7mode", "regular", username="", fake_args=("root", "netapp1!", "1"))
    assert path and "결과 : 완료" in open(path, encoding="utf-8-sig").read(), ev[-3:]
    print("[OK] 7-Mode root 만 있는 콘솔(Password: 만 물음): ID 없이 비밀번호로 로그인")
    path, ev, items, tmp = run_case("7mode", "regular", username="", fake_args=("root", "netapp1!"))
    assert path and "결과 : 완료" in open(path, encoding="utf-8-sig").read(), ev[-3:]
    print("[OK] 7-Mode login: 을 묻는 콘솔 + ID 비움 → root 로 로그인")
    print("모든 테스트 통과")
