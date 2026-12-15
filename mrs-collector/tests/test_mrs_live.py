"""MRS 수집기 ↔ MRS 실제 API 시험 (MRS 전 과정 시험 tests/mrs/e2e_tests.php 가 임시 MRS 사이트를 띄운 뒤 부름).

python tests/test_mrs_live.py <MRS 주소> <아이디> <비밀번호>
확인: 로그인 → 수집기 열쇠 → 목록 받기(고객·장비·명령어) → 수집기에서 새로 넣은 고객·장비의 로그를 보관함에서 올림
      → MRS 자동 등록·번호 기록 → 같은 로그 다시 올리면 '이미 MRS 에 있음' → 인터넷 끊김이면 보관함에 그대로.
마지막 줄에 JSON 결과를 찍음 (PHP 시험이 읽음).
"""
import json
import os
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
os.environ["MRS_COLLECTOR_HOME"] = tempfile.mkdtemp()

from inspector import box, commands, syncer  # noqa: E402
from inspector.mrs import Client  # noqa: E402
from inspector.paths import box_dir  # noqa: E402
from inspector.registry import Registry  # noqa: E402

base, user, pw = sys.argv[1:4]
out = {}
cli = Client(base)
kind, _ = cli.login(user, pw)
out["login"] = kind
tok = cli.issue_token()
out["token_len"] = len(tok["token"])
reg = Registry()
reg.set_master("1234")
reg.set_mrs_token(tok["token"], user)
out["token_saved"] = reg.mrs_token() == tok["token"]
raw = open(reg.path, encoding="utf-8").read()
out["token_plain_in_file"] = tok["token"] in raw

cli = Client(base, reg.mrs_token())
events = []


def put(k, d):
    events.append((k, d))
    if k == "catalog":
        out["catalog"] = reg.merge_catalog(d)
        out["scripts"] = commands.save_mrs_scripts(d.get("cmd_scripts"), d.get("at"))


# 수집기에서 새로 넣은 고객·장비 (MRS 에 없음)
reg.add_customer("파이썬수집고객")
reg.save_device("파이썬수집고객", "py-cl1", "cdot", "admin", "x", controllers=[{"node": "py-cl1-01", "ip": "10.9.9.1"}])
log = os.path.join(box_dir("pending"), "py_cl1_cDOT_평시_20261214_100000.log")
with open(log, "w", encoding="utf-8-sig") as f:
    f.write(open(sys.argv[4], encoding="utf-8").read())
dev = reg.device("파이썬수집고객", "py-cl1")
box.add(log, {"customer": "파이썬수집고객", "device": "py-cl1", "mode": "cdot", "level": "regular",
              "nodes": dev["controllers"], "collected_at": "2026-12-14 10:00:00", "kind_label": "cDOT 평시 (정기점검)"})
out["pending_before"] = box.pending_count()
syncer.run(cli, put, want_catalog=True)
sent = [d for k, d in events if k == "sent"]
out["sent"] = len(sent)
if sent:
    meta, res = sent[0]
    out["created"] = [res["customer"]["created"], res["equipment"]["created"]]
    out["dup"] = res["duplicate"]
    reg.set_mrs_ids(meta["customer"], res["customer"]["id"], meta["device"], res["equipment"]["id"])
    out["ids"] = [reg.customer("파이썬수집고객").get("mrs_id"), reg.device("파이썬수집고객", "py-cl1").get("mrs_id")]
    out["res_ids"] = [res["customer"]["id"], res["equipment"]["id"]]
out["pending_after"] = box.pending_count()
out["sent_box"] = [m["state"] for _, m in box.items("sent")]
# 올림 상태: 보내기 전에 '올리는 중' 알림 → 올림 완료, 수집 확인 요약 유지 (2026-12-15)
kinds = [k for k, _ in events]
out["uploading_before_sent"] = "uploading" in kinds and kinds.index("uploading") < kinds.index("sent") if "sent" in kinds else False
out["sent_label"] = [box.STATES[m["state"]] for _, m in box.items("sent")]
out["sent_check"] = [bool(m.get("check")) for _, m in box.items("sent")]
out["mrs_cmd_file"] = os.path.exists(commands.mrs_path("cdot", "regular"))
out["mrs_cmd_has_df"] = any(v == "df -h" for k, v in commands.load("cdot", "regular"))

# 같은 로그를 다시 넣으면 → 이미 MRS 에 있음 (새로 저장 안 함)
log2 = os.path.join(box_dir("pending"), "py_cl1_again.log")
with open(log2, "w", encoding="utf-8-sig") as f:
    f.write(open(sys.argv[4], encoding="utf-8").read())
box.add(log2, {"customer": "파이썬수집고객", "customer_mrs_id": out.get("res_ids", [0])[0], "device": "py-cl1",
               "device_mrs_id": out.get("res_ids", [0, 0])[1], "mode": "cdot", "level": "regular", "collected_at": "2026-12-14 10:00:00"})
events.clear()
syncer.run(cli, put, want_catalog=False)
again = [d for k, d in events if k == "sent"]
out["again_dup"] = again[0][1]["duplicate"] if again else None
out["again_state"] = [m["state"] for _, m in box.items("sent")]

# 인터넷이 안 되면 → 보관함에 그대로 (오류로 바꾸지 않음)
log3 = os.path.join(box_dir("pending"), "py_cl1_offline.log")
with open(log3, "w", encoding="utf-8") as f:
    f.write("x")
box.add(log3, {"customer": "파이썬수집고객", "device": "py-cl1", "mode": "cdot", "level": "regular"})
events.clear()
syncer.run(Client("http://127.0.0.1:9", reg.mrs_token()), put, want_catalog=False)
out["offline_event"] = [k for k, _ in events][0]
out["offline_state"] = [m["state"] for _, m in box.items("pending")]
# 보류(중간에 끊긴 로그)는 자동으로 올리지 않음
box.delete(box.items("pending")[0][0])
log4 = os.path.join(box_dir("pending"), "py_cl1_cut_중단.log")
with open(log4, "w", encoding="utf-8") as f:
    f.write("cut")
box.add(log4, {"customer": "파이썬수집고객", "device": "py-cl1", "mode": "cdot", "level": "regular"}, hold=True)
events.clear()
syncer.run(cli, put, want_catalog=False)
out["hold_kept"] = [m["state"] for _, m in box.items("pending")] == ["hold"] and not [1 for k, _ in events if k == "sent"]
# 연결 끊기 → 열쇠가 더 이상 안 됨
cli.revoke_self()
events.clear()
syncer.run(cli, put, want_catalog=False)
out["after_revoke"] = [k for k, _ in events][0]
print(json.dumps(out, ensure_ascii=False))
