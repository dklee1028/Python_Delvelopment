"""미리보기 요약·올림 상태 시험: python tests/test_preview.py"""
import os
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
os.environ["MRS_COLLECTOR_HOME"] = tempfile.mkdtemp()

from inspector import box, preview, syncer  # noqa: E402
from inspector.mrs import MrsError, Offline  # noqa: E402
from inspector.paths import box_dir  # noqa: E402
import sample_logs as S  # noqa: E402


def write(name, text):
    p = os.path.join(box_dir("pending"), name)
    with open(p, "w", encoding="utf-8-sig") as f:
        f.write(text)
    return p


# 1) 정상 로그 → 정상 수집, 보고서에 쓰는 값이 그대로 보임
p = write("good.log", S.make(S.GOOD))
s = preview.summarize(p)
assert s["ok"] and s["verdict"] == "정상 수집", s["problems"]
assert s["done"] == s["total"] == 4 and s["count"]["ok"] == 4
assert s["facts"]["시리얼"] == "721234000111" and s["facts"]["모델"] == "FAS2750" and s["facts"]["OS"] == "9.13.1P5"
assert "12/15/2026" in s["facts"]["수집 일시(date)"] and s["facts"]["장비 이름"] == "cluster1"
assert [c["cmd"] for c in s["cmds"]] == [c for c, _ in S.GOOD]
lines = open(p, encoding="utf-8-sig").read().split("\n")
assert lines[s["cmds"][1]["start"] + 1].startswith("# [02/04] system node show"), "명령어 위치(원문 줄)가 맞아야 함"
print("[OK] 정상 로그: 정상 수집 · 명령어 4/4 · 시리얼·모델·OS·수집 일시")

# 2) 문제 있는 로그 → 확인 필요 + 이유 (응답 없음·출력 없음·장비 오류·시리얼 없음)
p2 = write("bad.log", S.make(S.BAD, result="완료 (응답 없음 1건)"))
s2 = preview.summarize(p2)
st = {c["cmd"]: c["state"] for c in s2["cmds"]}
assert st == {"version": "ok", "system node show -instance": "timeout", "storage aggregate show": "empty",
              "event log show": "error", "cluster date show": "ok"}, st
assert not s2["ok"] and s2["verdict"] == "확인 필요"
joined = " / ".join(s2["problems"])
for w in ("응답 없음 1건", "출력 없음 1건", "장비 오류 1건", "시리얼 값을 로그에서 찾지 못했습니다"):
    assert w in joined, (w, joined)
assert "확인 필요" in preview.short(s2) and "응답 없음 1" in preview.short(s2)
print("[OK] 문제 로그: 확인 필요 · 응답 없음/출력 없음/장비 오류/시리얼 없음 표시")

# 3) 끝이 없는(끊긴) 로그
p3 = write("cut.log", S.make(S.GOOD[:2], result=""))
s3 = preview.summarize(p3)
assert not s3["ok"] and any("결과 줄" in x for x in s3["problems"])
print("[OK] 끝이 없는 로그: 끊겼을 수 있음 표시")

# 4) 보관함에 넣을 때 요약이 목록용으로 같이 저장됨
for f in (p2, p3):
    os.remove(f)
jp = box.add(p, {"customer": "현장고객", "device": "fas2750"})
m = dict(box.items("pending")[0][1])
assert m["check_ok"] is True and m["check"].startswith("정상 수집 · 명령어 4/4"), m["check"]
print("[OK] 보관함 정보에 수집 확인 요약 저장")


# 5) 올림 상태: 대기 → 올리는 중 → 올림 완료 / 끊기면 다시 대기 / 거절되면 실패
class Cli:
    def __init__(self, fail=None):
        self.fail, self.seen = fail, []

    def me(self):
        return {"user": {"username": "eng1"}}

    def catalog(self):
        return {}

    def sync(self, path, meta):
        # 올리는 도중에 파일 정보가 '올리는 중'이어야 함
        cur = dict(box.items("pending")[0][1])
        self.seen.append(cur["state"])
        if self.fail == "offline":
            raise Offline("no net")
        if self.fail == "refuse":
            raise MrsError("장비가 파기되었습니다", 400)
        if self.fail == "gone":
            raise MrsError("MRS 에서 삭제된 장비입니다(번호 2).", 410)
        return {"customer": {"id": 1, "name": "현장고객"}, "equipment": {"id": 2, "name": "fas2750"},
                "duplicate": False, "log": {"id": 3}}


ev = []
put = lambda k, d: ev.append(k)  # noqa: E731
assert box.counts()["pending"] == 1
c = Cli("offline")
syncer.run(c, put, want_catalog=False)
assert c.seen == ["uploading"] and "uploading" in ev and "offline" in ev, (c.seen, ev)
assert box.items("pending")[0][1]["state"] == "pending" and "끊겨" in box.items("pending")[0][1]["error"]
print("[OK] 올리는 중 → 인터넷 끊김 → 다시 대기")

c = Cli("refuse")
syncer.run(c, put, want_catalog=False)
assert box.items("pending")[0][1]["state"] == "error" and box.counts()["error"] == 1
print("[OK] 올리는 중 → MRS 거절 → 실패 (올리지 못함)")

# 2026-12-16: MRS 에서 지운 고객·장비 → 새로 만들지 않고(410) 보류, [올릴 곳 바꾸기]로 다른 장비를 고르면 다시 대기
jp, m = box.items("pending")[0]
box.release(jp, m)
syncer.run(Cli("gone"), put, want_catalog=False)
jp, m = box.items("pending")[0]
assert m["state"] == "hold" and "삭제된 장비" in m["error"], m
box.retarget(jp, m, "현장고객", 1, "fas2750", 2)
m = box.items("pending")[0][1]
assert m["state"] == "pending" and m["device"] == "fas2750" and m["device_mrs_id"] == 2 and m["tries"] == 0, m
assert box.hold_gone({}, {"2": "MRS 에서 삭제됨"}) == 1 and box.items("pending")[0][1]["state"] == "hold", "목록에서 삭제를 알게 되면 올리기 전에 보류"
jp, m = box.items("pending")[0]
box.release(jp, m)
print("[OK] MRS 에서 지운 장비로 가던 로그 → 보류 → 올릴 곳 바꾸기 → 대기")

# 수집기가 올리던 중에 꺼진 경우
jp, m = box.items("pending")[0]
box.mark_uploading(jp, m)
assert box.counts()["uploading"] == 1
box.reset_uploading()
assert box.counts()["uploading"] == 0 and box.counts()["pending"] == 1
print("[OK] 올리다 꺼진 로그는 다시 시작할 때 대기로")

ev.clear()
c = Cli()
syncer.run(c, put, want_catalog=False)
assert c.seen == ["uploading"] and ev.index("uploading") < ev.index("sent"), ev
cn = box.counts()
assert cn["sent"] == 1 and cn["pending"] == cn["uploading"] == cn["error"] == 0, cn
sm = box.items("sent")[0][1]
assert sm["state"] == "sent" and box.STATES[sm["state"]] == "올림 완료" and sm["check_ok"]
print("[OK] 대기 → 올리는 중 → 올림 완료 (보낸 뒤에도 수집 확인 요약 유지)")
for k, v in {"pending": "대기", "uploading": "올리는 중", "hold": "보류", "error": "실패", "sent": "올림 완료"}.items():
    assert box.STATES[k].startswith(v), (k, box.STATES[k])
print("모든 미리보기·올림 상태 시험 통과")
