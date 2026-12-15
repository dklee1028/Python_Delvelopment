"""테스트용 가상 NetApp 시리얼 콘솔.

socat 으로 가상 시리얼 쌍을 만든 뒤 한쪽에서 실행:
    socat -d -d pty,raw,echo=0,link=/tmp/ttyA pty,raw,echo=0,link=/tmp/ttyB &
    python tests/fake_netapp.py /tmp/ttyB cdot      (프로그램은 /tmp/ttyA 에 연결)
"""
import random
import sys
import time

import serial


def main(port, mode="cdot", user="admin", password="netapp1!", pwonly=""):
    """pwonly=1: 7-Mode 에서 root 만 있을 때처럼 'login:' 없이 'Password:' 만 묻는다."""
    ser = serial.Serial(port, 9600, timeout=0.05)
    first = "password" if pwonly else "login"
    login_user = user if pwonly else None
    host = "cluster1" if mode == "cdot" else "filer1"
    priv = ""
    state = first
    buf = b""

    def w(text):
        ser.write(text.encode())

    def prompt():
        if state == "login":
            w("login: ")
        elif state == "password":
            w("Password:")
        else:
            w(f"{host}::{priv}> " if mode == "cdot" else f"{host}{priv}> ")

    while True:
        ch = ser.read(1)
        if not ch:
            continue
        if ch == b"\x03":
            w("^C\r\n")
            buf = b""
            prompt()
            continue
        if ch not in (b"\r", b"\n"):
            buf += ch
            if state != "password":
                ser.write(ch)            # 에코
            continue
        line = buf.decode(errors="replace").strip()
        buf = b""
        w("\r\n")
        if state == "login":
            login_user = line
            if not line:
                prompt()
                continue
            state = "password"
            prompt()
            continue
        if state == "password":
            if login_user == user and line == password:
                state = "shell"
                w("\r\nLast login time: now\r\n")
            else:
                w("Login incorrect\r\n")
                state = first
            prompt()
            continue
        if not line:
            prompt()
            continue
        if line == "exit" or line == "logout":
            state = first
            prompt()
            continue
        if line.startswith("priv set advanced") or line.startswith("set -privilege advanced"):
            priv = "*"
        elif line.startswith("priv set admin") or line.startswith("set -privilege admin"):
            priv = ""
        # 출력: 여러 줄을 나눠서, 중간중간 쉬면서 보낸다 (실제 장비 흉내)
        n = random.randint(2, 30)
        if "messages" in line:
            n = 300
        # 보고서에 쓰는 값 (미리보기 시험용): 수집 일시·OS·시리얼·모델
        if line in ("cluster date show", "date"):
            w("Mon Dec 15 10:20:30 KST 2026\r\n" if mode == "7mode" else
              "Node      Date                      Time zone\r\ncluster1-01 12/15/2026 10:20:30 +09:00 Asia/Seoul\r\n")
        elif line == "version":
            w("NetApp Release 9.13.1P5: Tue Nov 07 2023\r\n")
        elif line.startswith("sysconfig") or line.startswith("system node show"):
            w("System Serial Number: 721234000111\r\nSystem Model: FAS8200\r\n")
        for i in range(n):
            w(f"{line} output line {i + 1:03d}  " + "x" * random.randint(0, 40) + "\r\n")
            if random.random() < 0.1:
                time.sleep(random.uniform(0.05, 0.6))
        if line.startswith("sysstat"):
            time.sleep(1.5)
        prompt()


if __name__ == "__main__":
    main(*sys.argv[1:])
