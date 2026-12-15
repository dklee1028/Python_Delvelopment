"""MobaXterm 로그 방식 흉내 테스트 (Linux/Mac 에서도 실행 가능).

MobaXterm 로그 파일처럼 '줄이 끝나야 기록'되고 줄 앞에 시각이 붙는 상황을 만든다.
→ 프롬프트 줄이 늦게 기록되어도 Enter(probe) 로 밀어내 정상 진행되는지 확인.
"""
import datetime
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import test_engine  # noqa: E402
from inspector.transport_serial import SerialTransport  # noqa: E402


class LineBufferedTransport(SerialTransport):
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
        ts = datetime.datetime.now().strftime("[%Y-%m-%d %H:%M:%S] ")
        return "".join(ts + ln for ln in data[:cut].splitlines(True))


test_engine.SerialTransport = LineBufferedTransport
path, ev, items, tmp = test_engine.run_case("cdot", "regular")
heads, cmds = test_engine.check(path, items, "결과 : 완료")
assert [h[2] for h in heads] == ["set -rows 0"] + cmds
import re
assert not re.search(r"^\[20\d\d-", open(path, encoding="utf-8-sig").read(), re.M), "시각 표시가 남음"
print(f"[OK] MobaXterm 방식(줄 단위 기록 + 시각표시): {len(heads)}개 명령어 정상")
