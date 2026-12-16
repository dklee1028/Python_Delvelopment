"""화면 연기 시험 (창을 실제로 열어 오류 없이 도는지): python tests/test_gui_smoke.py
화면이 없는 서버에서는 xvfb-run 으로 실행.  MRS_SHOT=폴더 를 주면 창 그림을 남김 (import 명령 필요).
"""
import os
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
os.environ["MRS_COLLECTOR_HOME"] = tempfile.mkdtemp()

import tkinter as tk  # noqa: E402

from inspector import box, gui  # noqa: E402
from inspector.paths import box_dir  # noqa: E402
from inspector.registry import Registry  # noqa: E402
import sample_logs as S  # noqa: E402

SHOT = os.environ.get("MRS_SHOT")


def shot(win, name):
    if not SHOT:
        return
    win.update()
    os.makedirs(SHOT, exist_ok=True)
    os.system(f"import -window {win.winfo_id()} {os.path.join(SHOT, name)} 2>/dev/null")


root = tk.Tk()
gui.setup_fonts(root)
from tkinter import font as _tkf  # noqa: E402
assert _tkf.nametofont("TkTextFont").actual("family") == _tkf.Font(font=gui.FONT).actual("family"), "입력 칸 글꼴 통일"
reg = Registry()                       # 2026-12-16: 시작 비밀번호 없음
assert reg.unlocked
reg.add_customer("현장고객(수집기 입력)")
reg.save_device("현장고객(수집기 입력)", "fas2750", "cdot", "admin", "pw",
                controllers=[{"node": "fas2750-01", "ip": "10.1.1.11"}, {"node": "fas2750-02", "ip": "10.1.1.12"}])
app = gui.App(root, reg)
app.s["mrs_url"] = "http://127.0.0.1:9"     # 실제 MRS 로 나가지 않게
reg.set_mrs_token("a" * 64, "김엔지")
root.update()

# MRS 목록이 들어온 것처럼
app._mrs_event("online", {"user": {"full_name": "김엔지"}})
app._mrs_event("catalog", {"at": "2026-12-15 12:00:00", "customers": [
    {"id": 7, "name": "MRS고객A", "my_role": "main", "equipment": [
        {"id": 70, "name": "aff-a250", "os_version": "9.13.1P5", "model": "AFF-A250", "serial": "9520",
         "access": {"node_mgmt": {"aff-a250-01": "10.2.2.1", "aff-a250-02": "10.2.2.2"}}}]}],
    "cmd_scripts": {"regular": "# [버전]\nversion\ncluster date show\n", "special": "version\n",
                    "regular_7mode": "version\ndate\n", "special_7mode": "version\n"}})
assert "MRS고객A" in app.cb_customer["values"], app.cb_customer["values"]
app.cb_customer.set("현장고객(수집기 입력)")
app._refresh_devices("fas2750")
assert "MRS 미등록" in app.lbl_device.cget("text"), app.lbl_device.cget("text")

# 점검이 끝난 것처럼 → 보관함에 저장 (바탕화면·경로를 묻지 않음)
gui.messagebox.askyesno = lambda *a, **k: False
gui.messagebox.showinfo = lambda *a, **k: None
gui.messagebox.showwarning = lambda *a, **k: None
app.run_info = {"customer": "현장고객(수집기 입력)", "device": "fas2750", "mode": "cdot", "level": "regular",
                "nodes": [], "kind_label": "cDOT 평시 (정기점검)"}
p = os.path.join(box_dir("pending"), "t.log")
open(p, "w", encoding="utf-8-sig").write(S.make(S.GOOD))
app.sync_running = True                 # 실제 MRS 로 보내지 않게
app._handle("finished", ("완료", p, None))
assert box.pending_count() == 1
assert "대기 1건" in app.lbl_box.cget("text") and "올림 완료 0건" in app.lbl_box.cget("text"), app.lbl_box.cget("text")
shot(root, "1_main.png")
# 점검이 끝나면 미리보기 창이 바로 뜸 (수집이 제대로 됐는지 확인)
pv = [w for w in root.winfo_children() if isinstance(w, gui.PreviewDialog)]
assert len(pv) == 1, root.winfo_children()
pv = pv[0]
root.update()
assert pv.sm["verdict"] == "정상 수집" and len(pv.tv.get_children()) == 4
assert "대기" in pv.state_text, pv.state_text
pv.tv.selection_set("3")
root.update()
assert pv.txt.tag_ranges("cmd"), "명령어를 고르면 원문 위치를 표시"
shot(pv, "4_preview.png")
pv.destroy()

# 올리는 중 표시 (목록·아래 줄)
jp, meta = box.items("pending")[0]
box.mark_uploading(jp, meta)
app._mrs_event("uploading", meta)
assert "올리는 중 1건" in app.lbl_box.cget("text"), app.lbl_box.cget("text")
b = gui.BoxDialog(root, app)
root.update()
row = b.tv.item(b.tv.get_children()[0])
assert "올리는 중" in row["values"][0] and "uploading" in row["tags"], row
assert str(row["values"][5]).startswith("정상 수집"), row
assert "올리는 중 1건" in b.lbl_count.cget("text")
shot(b, "5_list_uploading.png")
b.destroy()
pv = gui.PreviewDialog(root, app, p)
root.update()
assert "올리는 중" in pv.state_text, pv.state_text
pv.destroy()

# 문제 있는 로그도 하나 (확인 필요)
p2 = os.path.join(box_dir("pending"), "t2.log")
open(p2, "w", encoding="utf-8-sig").write(S.make(S.BAD, result="완료 (응답 없음 1건)"))
box.add(p2, {"customer": "MRS고객A", "device": "aff-a250", "kind_label": "cDOT 평시 (정기점검)"})
pv2 = gui.PreviewDialog(root, app, p2)
root.update()
assert pv2.sm["verdict"] == "확인 필요"
shot(pv2, "6_preview_bad.png")
pv2.destroy()

# 올림 결과가 온 것처럼
jp, meta = [x for x in box.items("pending") if x[1].get("device") == "fas2750"][0]
res = {"customer": {"id": 9, "name": "현장고객(수집기 입력)", "created": True},
       "equipment": {"id": 90, "name": "fas2750", "created": True}, "duplicate": False, "log": {"id": 1}}
box.mark_sent(jp, meta, res)
app._mrs_event("sent", (meta, res))
assert reg.customer("현장고객(수집기 입력)")["mrs_id"] == 9 and reg.device("현장고객(수집기 입력)", "fas2750")["mrs_id"] == 90
assert "자동 등록" in app.lbl_status.cget("text"), app.lbl_status.cget("text")
app._on_device_change()
assert "MRS 등록 장비" in app.lbl_device.cget("text")
app.sync_running = False
app._mrs_event("offline", "x")
assert "오프라인" in app.lbl_mrs.cget("text")

b = gui.BoxDialog(root, app)
root.update()
rows = [b.tv.item(i) for i in b.tv.get_children()]
assert len(rows) == 2, rows
st = sorted(str(r["values"][0]) for r in rows)
assert any("대기" in x for x in st) and any("올림 완료" in x for x in st), st
assert "올림 완료 1건" in b.lbl_count.cget("text") and "대기 1건" in b.lbl_count.cget("text"), b.lbl_count.cget("text")
pv = gui.PreviewDialog(root, app, os.path.join(box_dir("sent"), "t.log"))
root.update()
assert "올림 완료" in pv.state_text, pv.state_text
pv.destroy()
shot(b, "2_box.png")
b.destroy()
# PC 폴더의 NetApp 자료 파일 등록 (AutoSupport · 성능 아카이브 · perfstat) → 보관함 → 미리보기
import sample_files as SF  # noqa: E402
import time  # noqa: E402
fs = SF.make_all(tempfile.mkdtemp())
app.cb_customer.set("현장고객(수집기 입력)")
app._refresh_devices("fas2750")
fd = gui.FileAddDialog(root, app)
fd.add_paths([fs["asup"], fs["perf"], fs["text"]])
kinds = [fd.tv.set(i, "kind") for i in fd.tv.get_children()]
assert kinds[0].startswith("AutoSupport") and kinds[1].startswith("성능 아카이브") and kinds[2].startswith("로그·perfstat"), kinds
assert fd.cb_c.get() == "현장고객(수집기 입력)" and fd.cb_d.get() == "fas2750"
before = len(box.items("pending"))
app.sync_running = True
fd.start()
t0 = time.time()
while fd.busy and time.time() - t0 < 60:
    root.update()
    time.sleep(0.05)
root.update()
assert not fd.busy and len(box.items("pending")) == before + 3, (fd.lbl.cget("text"), [fd.tv.set(i, "st") for i in fd.tv.get_children()])
shot(fd, "7_file_add.png")
fd.destroy()
app.sync_running = False
items = {m.get("kind"): (jp, m) for jp, m in box.items("pending") if m.get("kind")}
assert items["asup"][1]["collected_at"] and items["asup"][1]["file_name"].startswith("ASUP_fas-asup-01_"), items["asup"][1]
assert items["perf"][1]["upload"] == "perf" and items["perf"][1]["perf_summary"]["metrics"], items["perf"][1]
for k in ("asup", "perf"):
    pv = gui.PreviewDialog(root, app, box.log_path(items[k][0]))
    root.update()
    assert pv.sm["verdict"] == "정상 등록", (k, pv.sm["problems"])
    assert len(pv.tv.get_children()) >= 3, k
    shot(pv, f"8_preview_{k}.png")
    pv.destroy()
b = gui.BoxDialog(root, app)
root.update()
vals = [b.tv.item(i)["values"] for i in b.tv.get_children()]
assert any(str(v[3]) == "성능 아카이브" for v in vals) and any(str(v[3]) == "AutoSupport" for v in vals), vals
shot(b, "9_list_files.png")
b.destroy()

# 2026-12-16 "정담당만 받아야" + MRS 에서 지운 장비 → 점검 목록에서 빼고, 그 장비로 가던 로그는 보류 → [올릴 곳 바꾸기]
jpA = [jp for jp, mm in box.items("pending") if mm.get("device") == "aff-a250"][0]
mA = box.items("pending")[[jp for jp, _ in box.items("pending")].index(jpA)][1]
mA.update({"customer_mrs_id": 7, "device_mrs_id": 70}); box._write_json(jpA, mA)
box.hold_gone({}, {"70": "MRS 에서 파기됨"})
app._mrs_event("catalog", {"at": "2026-12-16 12:00:00", "scope": "main", "gone": {"customers": {}, "equipment": {"70": "MRS 에서 파기됨"}},
                           "customers": [{"id": 7, "name": "MRS고객A", "my_role": "main", "equipment": []},
                                         {"id": 9, "name": "현장고객(수집기 입력)", "my_role": "main",
                                          "equipment": [{"id": 90, "name": "fas2750", "access": {}}]}],
                           "cmd_scripts": {"regular": "version\n", "special": "version\n", "regular_7mode": "version\n", "special_7mode": "version\n"}})
app.cb_customer.set("MRS고객A"); app._refresh_devices()
assert "aff-a250" not in app.cb_device["values"] and "삭제된 것 1" in app.lbl_status.cget("text"), (app.cb_device["values"], app.lbl_status.cget("text"))
assert [mm for jp, mm in box.items("pending") if jp == jpA][0]["state"] == "hold"
gui.RetargetDialog.ask = classmethod(lambda cls, master, reg_, meta: ("현장고객(수집기 입력)", "fas2750"))
b = gui.BoxDialog(root, app)
root.update()
app.sync_running = True
b.tv.selection_set(jpA); b._retarget()
mA = [mm for jp, mm in box.items("pending") if jp == jpA][0]
assert mA["state"] == "pending" and mA["device"] == "fas2750" and mA["device_mrs_id"] == 90 and mA["customer_mrs_id"] == 9, mA
b.destroy()
app.sync_running = False
# 2026-12-16 사용자: 올린 로그가 MRS 에서 지워졌으면 '올렸으나 MRS 에서 지워짐'으로 보이고, 골라서 다시 올릴 수 있음 (자동으로는 안 올림)
box.mark_sent(jpA, mA, {"customer": {"id": 9}, "equipment": {"id": 90}, "log": {"id": 777}})
assert box.mark_server({"logs": set(), "perf": set()}, [777], []) == 1
sjA = [jp for jp, mm in box.items("sent") if (mm.get("result") or {}).get("log_id") == 777][0]
b = gui.BoxDialog(root, app)
root.update()
assert str(b.tv.item(sjA)["values"][0]) == "✖ 올렸으나 MRS 에서 지워짐" and "자동으로 다시 올리지 않음" in str(b.tv.item(sjA)["values"][6])
assert "그중 MRS 에서 지워짐 1건" in b.lbl_count.cget("text"), b.lbl_count.cget("text")
shot(b, "11_removed.png")
_calls, _sync = [], app._sync_now
app._sync_now = lambda manual=False, only=None: _calls.append(manual)
gui.messagebox.askyesno = lambda *a, **k: True
b.tv.selection_set(sjA); b._upload()
gui.messagebox.askyesno = lambda *a, **k: False
assert _calls == [True] and not [1 for jp, _ in box.items("sent") if jp == sjA], "골라서 다시 올리기 → 대기로"
assert [mm for _jp, mm in box.items("pending") if (mm.get("reupload_of") or {}).get("state") == "removed"][0]["state"] == "pending"
app._sync_now = _sync
b.destroy()
rd = gui.RetargetDialog(root, reg, mA)
root.update()
assert "MRS고객A" in rd.cb_c["values"] and "현장고객(수집기 입력)" in rd.cb_c["values"]
rd.cb_c.set("현장고객(수집기 입력)"); rd._devs()
assert rd.cb_d.get() == "fas2750", rd.cb_d["values"]
shot(rd, "10_retarget.png")
rd._ok()
assert rd.value == ("현장고객(수집기 입력)", "fas2750")
m = gui.MrsDialog(root, app)
root.update()
# 2026-12-16: 연결된 상태에서는 주소·아이디·비밀번호 칸이 잠기고 [고객사 동기화]가 있음, 수집기 버전 표시
assert all(e.instate(["disabled"]) for e in (m.e_url, m.e_id, m.e_pw)), "연결 중에는 입력 칸 잠김"
assert m.btn_sync.winfo_exists()
assert any(f"v{gui.VERSION}" in str(w.cget("text")) for w in m.winfo_children()[0].winfo_children() if isinstance(w, gui.ttk.Label))
shot(m, "3_mrs.png")
m.destroy()
reg.clear_mrs_token()
m = gui.MrsDialog(root, app)
root.update()
assert not any(e.instate(["disabled"]) for e in (m.e_url, m.e_id, m.e_pw)), "연결 전에는 입력 칸 열림"
m.destroy()
reg.set_mrs_token("a" * 64, "김엔지")
# [고객사 동기화]: 로그는 올리지 않고 목록만, 끝나면 정·부 담당 곳 수 안내
got = []
app.sync_running = False
gui.syncer.run = lambda cli, put, *a, **k: (got.append(k.get("uploads")), put("catalog", {"at": "t", "scope": "mine", "gone": {}, "customers": [
    {"id": 7, "name": "MRS고객A", "my_role": "main", "equipment": []},
    {"id": 9, "name": "현장고객(수집기 입력)", "my_role": "main", "equipment": [{"id": 90, "name": "fas2750", "access": {}}]},
    {"id": 21, "name": "부담당고객B", "my_role": "sub", "equipment": [{"id": 210, "name": "sub-fas", "access": {}}]}],
    "cmd_scripts": {}}), put("end", None))
msgs = []
app.sync_customers(msgs.append)
t0 = time.time()
while not msgs and time.time() - t0 < 10:
    root.update()
    time.sleep(0.05)
assert got == [False] and msgs and msgs[0].startswith("동기화 완료") and "정 담당 2곳 · 부 담당 1곳" in msgs[0], (got, msgs)
assert "부담당고객B" in app.cb_customer["values"], "부 담당 고객도 점검 목록에"
# 메인 화면: 정 담당(위)·부 담당(아래) 두 칸, 한 번에 한 곳만 (2026-12-16)
assert "부담당고객B" in app.cb_customer.sub["values"] and "부담당고객B" not in app.cb_customer.main["values"]
assert "MRS고객A" in app.cb_customer.main["values"]
app.cb_customer.main.set("MRS고객A"); app.cb_customer._picked(app.cb_customer.main, app.cb_customer.sub)
app.cb_customer.sub.set("부담당고객B"); app.cb_customer._picked(app.cb_customer.sub, app.cb_customer.main)
assert app.cb_customer.main.get() == "" and app.cb_customer.get() == "부담당고객B", "다른 칸은 비워짐 → 고객 한 곳"
assert list(app.cb_device["values"])[1:] == ["sub-fas"] and app.cb_device.get() == "sub-fas", "그 고객의 시스템 하나"
assert app.btn_csync.cget("text") == "동기화" and int(app.btn_csync.grid_info()["column"]) > 6, "[관리] 오른쪽 [동기화]"
assert app.cb_ctrl["values"] == () or all("(" not in str(v) for v in app.cb_ctrl["values"]), "컨트롤러 칸에 IP 표시 없음"
shot(root, "12_main_two_lists.png")
r = gui.RegistryDialog(root, reg, on_close=lambda: None, app=app)
root.update()
assert "부담당고객B" in r.lb_sub.get(0, "end") and "부담당고객B" not in r.lb_cust.get(0, "end"), "부 담당은 아래 칸"
assert "MRS고객A" in r.lb_cust.get(0, "end")
r.lb_cust.selection_clear(0, "end")
r.lb_sub.selection_set(list(r.lb_sub.get(0, "end")).index("부담당고객B"))
r._pick_list(r.lb_sub)
assert r._sel(r.lb_cust) == "부담당고객B" and "sub-fas" in r.lb_dev.get(0, "end")
shot(r, "11_registry_two_lists.png")
r.destroy()
shot(root, "0_main_end.png")
# 장비 등록: ID·비밀번호 칸 없음, 비밀번호 확인 없이 등록·추가·수정 (2026-12-16 사용자: "아이디와 패스워드 관리는 없는 것이 나을 듯")
r = gui.RegistryDialog(root, reg, on_close=lambda: None, app=app)
root.update()
assert not r.e_user.winfo_ismapped() and not r.e_pw.winfo_ismapped() and not r.btn_unlock.winfo_ismapped(), "ID·비밀번호 칸 없음"
reg.add_customer("등록규칙고객")
r._load_customers("등록규칙고객")
r.v_mode.set("7mode")
r.v_name.set("filer-a")
assert not r.e_cip.winfo_ismapped(), "IP 칸 없음 (2026-12-16)"
assert r.btn_close.winfo_ismapped() and r.btn_close.cget("text") == "화면 닫기", "[저장] 옆 [화면 닫기]"
r.v_cnode.set("filer-a")       # [추가] 없이 바로 저장해도 컨트롤러가 들어감 (노드명만)
r._save_device()
d = reg.device("등록규칙고객", "filer-a")
assert d and d["controllers"] == [{"node": "filer-a", "ip": ""}] and "secret" not in d, d
r.v_cnode.set("filer-b")
r._ctrl_add(); r._save_device()
r.v_memo.set("메모 바꿈"); r._save_device()                # 수정도 바로
d = reg.device("등록규칙고객", "filer-a")
assert len(d["controllers"]) == 2 and d["memo"] == "메모 바꿈", d
assert reg.credentials("등록규칙고객", "filer-a") == ("", "")
assert "secret" not in open(reg.path, encoding="utf-8").read(), "장비 계정이 파일에 없음"
r.destroy()
s = gui.SettingsDialog(root, app.s, on_save=lambda: None)
root.update()
s.destroy()
root.destroy()
print("[OK] 장비 등록: ID·비밀번호 칸 없음, 등록·컨트롤러 추가·수정 모두 바로 (계정은 파일에 저장 안 함)")
print("[OK] 화면: MRS 목록 합치기·보관함 저장·미리보기(정상/확인 필요)·올림 상태(대기/올리는 중/올림 완료)·"
      "수집한 로그 목록/MRS 연결/관리/설정 창")
