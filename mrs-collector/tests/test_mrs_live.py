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
tok = cli.connect(user, pw)          # 2026-12-16: 아이디·비밀번호만 (메일 인증 코드 없음)
out["login"] = "ok" if tok.get("token") else "fail"
try:
    Client(base).connect(user, pw + "x")
    out["bad_pw"] = "accepted"
except Exception as e:  # noqa: BLE001
    out["bad_pw"] = getattr(e, "status", 0)
out["token_len"] = len(tok["token"])
reg = Registry()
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
        out["catalog_scope"] = d.get("scope")
        out["roles"] = sorted({c.get("my_role") for c in d.get("customers") or []})
        out["role_lists"] = [len(reg.role_customers("main")), len(reg.role_customers("sub"))]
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
# 2026-12-16: 이미 올린 것과 내용이 같으면 자동으로 안 올림 ('이미 올린 파일') → 사용자가 골라 [올리기] 하면 올림
out["again_auto"] = [m["state"] for _, m in box.items("pending")]
events.clear()
syncer.run(cli, lambda k, d: events.append((k, d)), want_catalog=True)   # 목록 반영(put)은 건너뜀
out["again_auto_sent"] = len([1 for k, _ in events if k == "sent"])
out["server_check"] = [d for k, d in events if k == "server_check"]
for jp, m in box.items("pending"):
    box.release(jp, m)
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
# PC 폴더의 NetApp 자료 파일 등록 (2026-12-15): AutoSupport · 성능 아카이브 · perfstat → 보관함 → MRS (고객·장비 자동 등록)
box.delete(box.items("pending")[0][0])
import tempfile as _tf  # noqa: E402
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sample_files as SF  # noqa: E402
from inspector import files as F  # noqa: E402
fs = SF.make_all(_tf.mkdtemp())
base = {"customer": "파일등록고객", "device": SF.HOST, "mode": "cdot", "nodes": [{"node": SF.HOST, "ip": "10.7.7.1"}]}
for k in ("asup", "perf", "text"):
    dst, info = F.prepare(fs[k], box_dir("pending"))
    m = dict(base)
    m.update(info)
    box.add(dst, m)
events.clear()
syncer.run(cli, put, want_catalog=False)
fsent = [d for k, d in events if k == "sent"]
out["files_sent"] = sorted(m.get("kind") for m, _ in fsent)
out["files_errors"] = [d[1] for k, d in events if k == "item_error"]
fr = {m.get("kind"): r for m, r in fsent}
out["files_ids"] = {"customer": (fr.get("asup") or {}).get("customer", {}).get("id"), "equipment": (fr.get("asup") or {}).get("equipment", {}).get("id"),
                    "asup_log": ((fr.get("asup") or {}).get("log") or {}).get("id"), "text_log": ((fr.get("text") or {}).get("log") or {}).get("id"),
                    "perf": ((fr.get("perf") or {}).get("perf") or {}).get("id")}
out["files_same_equipment"] = len({(r.get("equipment") or {}).get("id") for _, r in fsent}) == 1
out["files_created"] = [(fr.get("asup") or fr.get("perf") or {}).get("customer", {}).get("created"), (fr.get("asup") or fr.get("perf") or {}).get("equipment", {}).get("created")]
out["perf_status"] = ((fr.get("perf") or {}).get("perf") or {}).get("status")
out["files_box_state"] = sorted(m["state"] for _, m in box.items("sent") if m.get("kind"))
# 같은 성능 아카이브를 다시 등록하면 MRS 규칙대로 '이미 있음'
dst, info = F.prepare(fs["perf"], box_dir("pending"))
m = dict(base)
m.update(info)
m["customer_mrs_id"], m["device_mrs_id"] = out["files_ids"]["customer"], out["files_ids"]["equipment"]
box.add(dst, m)
out["perf_again_auto"] = [m["state"] for _, m in box.items("pending")]
for jp, m in box.items("pending"):
    box.release(jp, m)
events.clear()
syncer.run(cli, put, want_catalog=False)
out["perf_again_dup"] = [r.get("duplicate") for k, (mm, r) in [(k, d) for k, d in events if k == "sent"]]

cli.revoke_self()
events.clear()
syncer.run(cli, put, want_catalog=False)
out["after_revoke"] = [k for k, _ in events][0]
print(json.dumps(out, ensure_ascii=False))
