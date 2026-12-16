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

# 2026-12-16 사용자 요청: 올린 로그는 서버에 없다고 다시 올리지 않음 · MRS 에서 지워졌으면 '올렸으나 MRS 에서 지워짐' ·
# 골라서 다시 올리기 · 자동으로 올리는 것은 처음 올리는 파일만
import shutil  # noqa: E402


class Cli2:
    def __init__(self, have=None, old=False):
        self.have, self.old, self.synced, self.asked = have if have is not None else {"logs": set(), "perf": set()}, old, [], []

    def me(self):
        return {"user": {"username": "eng1"}}

    def catalog(self, *known):
        return {}

    def exists(self, logs, perf):
        self.asked.append((list(logs), list(perf)))
        return None if self.old else self.have

    def sync(self, path, meta):
        self.synced.append(os.path.basename(path))
        return {"customer": {"id": 1, "name": "현장고객"}, "equipment": {"id": 2, "name": "fas2750"},
                "duplicate": False, "log": {"id": 30 + len(self.synced)}}


assert box.sent_ids() == ([3], [])
ev2 = []
c = Cli2(have={"logs": {3}, "perf": set()})
syncer.run(c, lambda k, d: ev2.append((k, d)))
assert c.asked == [([3], [])] and box.items("sent")[0][1]["state"] == "sent" and box.counts()["removed"] == 0
print("[OK] MRS 에 아직 있는 로그 → 올림 완료 그대로")
c = Cli2(old=True)
ev2.clear()
syncer.run(c, lambda k, d: ev2.append((k, d)))
assert ("server_check", {"unsupported": True}) in ev2 and box.items("sent")[0][1]["state"] == "sent"
print("[OK] 예전 MRS(확인 기능 없음) → 건너뜀")
c = Cli2()
ev2.clear()
syncer.run(c, lambda k, d: ev2.append((k, d)))
sj, sm = box.items("sent")[0]
assert sm["state"] == "removed" and box.STATES["removed"] == "올렸으나 MRS 에서 지워짐" and sm.get("removed_seen_at"), sm
assert c.synced == [] and box.counts()["pending"] == 0 and box.counts()["removed"] == 1, "지워졌다고 자동으로 다시 올리지 않음"
assert ("server_check", {"new_removed": 1, "removed": 1}) in ev2, ev2
syncer.run(c, lambda k, d: None)
assert c.synced == [] and box.items("sent")[0][1]["state"] == "removed", "다음 바퀴에도 다시 올리지 않음"
print("[OK] MRS 에서 지운 로그 → '올렸으나 MRS 에서 지워짐' 표시만, 다시 올리지 않음")

# 같은 내용의 파일을 또 담으면(파일 등록 등) → '이미 올린 파일', 자동으로 안 올림
twin = os.path.join(box_dir("pending"), "again.log")
shutil.copy(box.log_path(sj), twin)
tj = box.add(twin, {"customer": "현장고객", "device": "fas2750"})
tm = box.items("pending")[0][1]
assert tm["state"] == "same" and "이미 올린 파일" in tm["error"] and box.pending_count() == 0, tm
fresh = write("fresh.log", S.make(S.GOOD) + "\n# 다른 내용")
box.add(fresh, {"customer": "현장고객", "device": "fas2750"})
assert {m["file"]: m["state"] for _j, m in box.items("pending")} == {"again.log": "same", "fresh.log": "pending"}
c = Cli2(have={"logs": set(), "perf": set()})
syncer.run(c, lambda k, d: None)
assert c.synced == ["fresh.log"], c.synced
print("[OK] 자동으로 올리는 것은 처음 올리는 파일만 (같은 내용은 '이미 올린 파일')")

# 사용자가 골라서 다시 올리기: 지워진 로그 → 대기 → 올림 / '이미 올린 파일'도 [올리기]로 올림
sj = [j for j, m in box.items("sent") if m["state"] == "removed"][0]
nj = box.reupload(sj, box.items("sent")[[j for j, _m in box.items("sent")].index(sj)][1])
nm = [m for j, m in box.items("pending") if j == nj][0]
assert nm["state"] == "pending" and nm["reupload_of"]["state"] == "removed" and "result" not in nm, nm
tj, tm = [(j, m) for j, m in box.items("pending") if m["state"] == "same"][0]
box.release(tj, tm)
c = Cli2(have={"logs": {31}, "perf": set()})
syncer.run(c, lambda k, d: None)
assert sorted(c.synced) == ["again.log", "good.log"], c.synced
assert box.counts()["pending"] == 0 and box.counts()["removed"] == 0, box.counts()
print("[OK] 골라서 다시 올리기 (지워진 로그·이미 올린 파일)")
for k, v in {"pending": "대기", "uploading": "올리는 중", "hold": "보류", "error": "실패", "sent": "올림 완료"}.items():
    assert box.STATES[k].startswith(v), (k, box.STATES[k])
print("모든 미리보기·올림 상태 시험 통과")
