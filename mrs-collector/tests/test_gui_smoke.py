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

SHOT = os.environ.get("MRS_SHOT")


def shot(win, name):
    if not SHOT:
        return
    win.update()
    os.makedirs(SHOT, exist_ok=True)
    os.system(f"import -window {win.winfo_id()} {os.path.join(SHOT, name)} 2>/dev/null")


root = tk.Tk()
reg = Registry()
reg.set_master("1234")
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
open(p, "w").write("x")
app.sync_running = True                 # 실제 MRS 로 보내지 않게
app._handle("finished", ("완료", p, None))
assert box.pending_count() == 1
assert "올릴 것 1건" in app.lbl_box.cget("text"), app.lbl_box.cget("text")
shot(root, "1_main.png")

# 올림 결과가 온 것처럼
jp, meta = box.items("pending")[0]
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
assert len(b.tv.get_children()) == 1
shot(b, "2_box.png")
b.destroy()
m = gui.MrsDialog(root, app)
root.update()
shot(m, "3_mrs.png")
m.destroy()
r = gui.RegistryDialog(root, reg, on_close=lambda: None)
root.update()
r.destroy()
s = gui.SettingsDialog(root, app.s, on_save=lambda: None)
root.update()
s.destroy()
root.destroy()
print("[OK] 화면: MRS 목록 합치기·보관함 저장·올림 결과 반영·보관함/MRS 연결/관리/설정 창")
