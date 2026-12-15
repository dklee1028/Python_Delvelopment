"""설치 파일 시험 (윈도우, 2026-12-15 사용자 지시 "설치 후 PC에 앱이 안보인다").

MRS_Collector_Setup.exe 를 조용히 설치 → 시작 메뉴·바탕화면 바로가기, [앱 및 기능] 제거 항목,
설치된 MRS_Collector.exe 가 실제로 창(처음 실행: 프로그램 비밀번호 설정)을 띄우는지 확인하고 화면 그림을 남긴다.

    python tests/win_install_check.py <MRS_Collector_Setup.exe>
"""
import base64
import ctypes
import os
import subprocess
import sys
import time
import winreg
from ctypes import wintypes

from PIL import ImageGrab

setup = os.path.abspath(sys.argv[1])
SHOTS = os.environ.get("MRS_SHOT") or os.path.join(os.path.dirname(setup), "shots")
os.makedirs(SHOTS, exist_ok=True)
user32 = ctypes.WinDLL("user32", use_last_error=True)
fails, shots = [], []


def check(name, cond, info=""):
    print(("ok   " if cond else "FAIL ") + name + ("" if cond else f"  {info}"), flush=True)
    if not cond:
        fails.append(name)


def shot(name):
    p = os.path.join(SHOTS, f"install_{len(shots) + 1}_{name}.png")
    img = ImageGrab.grab(all_screens=True)
    if img.width > 1400:
        img = img.resize((1400, int(img.height * 1400 / img.width)))
    img.save(p, optimize=True)
    shots.append(p)


def windows_of(pid):
    out = []
    Proc = ctypes.WINFUNCTYPE(wintypes.BOOL, wintypes.HWND, wintypes.LPARAM)

    def cb(h, _):
        p = wintypes.DWORD()
        user32.GetWindowThreadProcessId(h, ctypes.byref(p))
        if user32.IsWindowVisible(h):
            n = user32.GetWindowTextLengthW(h)
            b = ctypes.create_unicode_buffer(n + 1)
            user32.GetWindowTextW(h, b, n + 1)
            if b.value and (pid is None or p.value == pid):
                out.append((h, b.value, p.value))
        return True
    user32.EnumWindows(Proc(cb), 0)
    return out


log = os.path.join(os.path.dirname(setup), "install.log")
r = subprocess.run([setup, "/VERYSILENT", "/SUPPRESSMSGBOXES", "/CURRENTUSER", "/TASKS=desktopicon", f"/LOG={log}"], timeout=300)
check("설치 파일 조용히 설치 끝", r.returncode == 0, r.returncode)
app_dir = os.path.join(os.environ["LOCALAPPDATA"], "Programs", "MRS Collector")
exe = os.path.join(app_dir, "MRS_Collector.exe")
check("프로그램 설치 폴더에 MRS_Collector.exe", os.path.isfile(exe), app_dir)
start_lnk = os.path.join(os.environ["APPDATA"], r"Microsoft\Windows\Start Menu\Programs", "MRS 수집기.lnk")
desk = subprocess.run(["powershell", "-NoProfile", "-Command", "[Environment]::GetFolderPath('Desktop')"],
                      capture_output=True, text=True).stdout.strip()
check("시작 메뉴에 'MRS 수집기' 바로가기", os.path.isfile(start_lnk), start_lnk)
check("바탕화면에 'MRS 수집기' 바로가기", os.path.isfile(os.path.join(desk, "MRS 수집기.lnk")), desk)
try:
    k = winreg.OpenKey(winreg.HKEY_CURRENT_USER,
                       r"Software\Microsoft\Windows\CurrentVersion\Uninstall\{6B0E2F3A-8C1D-4E5B-9A72-4D1C3E8F2B10}_is1")
    name = winreg.QueryValueEx(k, "DisplayName")[0]
except OSError as e:
    name = str(e)
check("[앱 및 기능]에 'MRS 수집기' (제거 가능)", name.startswith("MRS 수집기"), name)

# 바로가기를 누른 것처럼 시작 메뉴 바로가기로 실행
if os.path.isfile(start_lnk):
    os.startfile(start_lnk)
    win = None
    for _ in range(60):
        win = [w for w in windows_of(None) if "MRS 수집기" in w[1]]
        if win:
            break
        time.sleep(0.5)
    time.sleep(2)
    shot("first_run")
    check("바로가기로 실행 → 'MRS 수집기' 창이 뜸 (처음: 프로그램 비밀번호 설정)", bool(win), windows_of(None)[:15])
    subprocess.run(["taskkill", "/F", "/IM", "MRS_Collector.exe"], capture_output=True)
err = os.path.join(os.environ["APPDATA"], "MRSCollector", "error.log")
check("실행 오류 기록 없음", not os.path.exists(err), open(err, encoding="utf-8", errors="replace").read()[-2000:] if os.path.exists(err) else "")
print(f"\n설치 시험: {'모두 통과' if not fails else str(len(fails)) + '개 실패'}")
if os.environ.get("MRS_SHOT_PRINT"):
    for p in shots:
        print(f"=====SHOT {os.path.basename(p)}=====")
        b = base64.b64encode(open(p, "rb").read()).decode()
        for i in range(0, len(b), 3000):
            print(b[i:i + 3000])
        print("=====END=====")
sys.exit(1 if fails else 0)
