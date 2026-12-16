"""윈도우 시험용 가짜 MobaXterm 창 (2026-12-15).

진짜 MobaXterm 처럼: 제목에 'MobaXterm' 이 들어간 창이 키보드 입력(수집기가 SendInput 으로 치는 글자)을 받고,
가상 NetApp 콘솔(로그인 → 프롬프트 → 명령어 출력)의 화면 내용을 세션 로그 파일에 줄 앞 시각과 함께 기록한다.
수집기의 MobaTransport(창 찾기·앞으로 가져오기·글자 입력·Ctrl+C·로그 파일 읽기)를 그대로 시험한다.

python tests/fake_moba_win.py <로그 폴더> [호스트 이름] [cdot|7mode] [ssh,dir,tabtitle]
  ssh: SSH 처럼 'login as: ' → "admin@10.9.9.11's password: " (2026-12-16 사용자 화면)
  tabtitle: 창 제목은 탭 이름, 'MobaXterm' 제목은 작은 보조 창에만 (사용자 화면에서 '앞으로 못 가져옴' 났던 모양)
  dir: 로그인하면 cDOT 명령 디렉토리 안(호스트::storage aggregate>)에서 시작 → 수집기가 top 으로 돌아와야 함
"""
import datetime
import os
import random
import sys
import tkinter as tk

log_dir = sys.argv[1]
host = sys.argv[2] if len(sys.argv) > 2 else "fas-e2e"
mode = sys.argv[3] if len(sys.argv) > 3 else "cdot"
FLAGS = set(filter(None, (sys.argv[4] if len(sys.argv) > 4 else "").split(",")))
USER, PASSWORD = "admin", "netapp1!"
os.makedirs(log_dir, exist_ok=True)
log = open(os.path.join(log_dir, f"{datetime.datetime.now():%Y%m%d_%H%M%S}_{host}_COM3.log"), "a", encoding="utf-8")
at_line_start = True

root = tk.Tk()
if "tabtitle" in FLAGS:
    # 2026-12-16 사용자 화면처럼: 실제 화면 창 제목은 탭 이름(MobaXterm 글자 없음), 제목이 'MobaXterm' 인 작은 보조 창이 따로 있음
    root.title("6. 10.9.9.11")
    helper = tk.Toplevel(root)
    helper.title("MobaXterm")
    helper.geometry("120x30+0+0")
    helper.overrideredirect(True)
    helper.lower()
else:
    root.title(f"COM3 ({host}) - MobaXterm Personal Edition")
root.geometry("640x420+380+40")
txt = tk.Text(root, bg="black", fg="#d0d0d0", font=("Consolas", 9))
txt.pack(fill="both", expand=True)
st = {"state": "login", "buf": "", "priv": "", "dir": ""}


def out(text):
    global at_line_start
    txt.insert("end", text)
    txt.see("end")
    for ch in text.replace("\r", ""):
        if at_line_start:
            log.write(datetime.datetime.now().strftime("[%Y-%m-%d %H:%M:%S] "))
            at_line_start = False
        log.write(ch)
        if ch == "\n":
            at_line_start = True
    log.flush()


def prompt():
    if st["state"] == "login":
        out("login as: " if "ssh" in FLAGS else "login: ")
    elif st["state"] == "password":
        out(f"{st.get('user')}@10.9.9.11's password: " if "ssh" in FLAGS else "Password:")
    else:
        out(f"{host}::{st['dir']}{st['priv']}> " if mode == "cdot" else f"{host}{st['priv']}> ")


def run(line):
    if line in ("cluster date show", "date"):
        out("Node      Date                      Time zone\n"
            f"{host}-01 {datetime.datetime.now():%m/%d/%Y %H:%M:%S} +09:00 Asia/Seoul\n" if mode == "cdot"
            else f"{datetime.datetime.now():%a %b %d %H:%M:%S} KST {datetime.datetime.now():%Y}\n")
    elif line == "version":
        out("NetApp Release 9.13.1P5: Tue Nov 07 2023\n")
    elif line.startswith("system node show") or line.startswith("sysconfig"):
        out(f"Node: {host}-01\nSystem Serial Number: 721299900123\nSystem Model: FAS2750\n")
    for i in range(random.randint(2, 12)):
        out(f"{line} output line {i + 1:03d}\n")


def enter():
    line = st["buf"].strip()
    st["buf"] = ""
    out("\n")
    if st["state"] == "login":
        if line:
            st["user"] = line
            st["state"] = "password"
    elif st["state"] == "password":
        if st.get("user") == USER and line == PASSWORD:
            st["state"] = "shell"
            st["dir"] = "storage aggregate" if "dir" in FLAGS else ""
            out("\nLast login time: now\n")
        else:
            out("Access denied\n" if "ssh" in FLAGS else "Login incorrect\n")
            st["state"] = "login"
    elif line == "top":
        st["dir"] = ""
    elif line in ("exit", "logout"):
        st["state"] = "login"
    elif line:
        if "privilege advanced" in line or line.startswith("priv set adv"):
            st["priv"] = "*"
        elif "privilege admin" in line or line.startswith("priv set admin"):
            st["priv"] = ""
        run(line)
    prompt()


def key(e):
    if e.keysym in ("Return", "KP_Enter"):
        enter()
    elif (e.state & 0x4) and e.keysym.lower() == "c":
        st["buf"] = ""
        out("^C\n")
        prompt()
    elif e.keysym == "BackSpace":
        st["buf"] = st["buf"][:-1]
    elif e.char and e.char.isprintable():
        st["buf"] += e.char
        if st["state"] != "password":
            out(e.char)
    return "break"


txt.bind("<Key>", key)
root.after(300, lambda: (txt.focus_force(), prompt()))
root.mainloop()
