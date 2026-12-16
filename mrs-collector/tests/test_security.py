"""보안 점검 시험 (2026-12-15 사용자 지시: "보안 검색기, 해킹툴 검색기 등을 돌렸을 경우 문제가 안되도록 검사 및 수정").
    python tests/test_security.py
"""
import io
import os
import re
import sys
import tarfile
import tempfile
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ROOT)
from inspector import files  # noqa: E402
from inspector.mrs import Client, MrsError, secure_url  # noqa: E402

d = tempfile.mkdtemp()
# 1) 고객 PC 에서 받은 압축이 폴더 밖(../, 절대 경로)에 파일을 쓰지 못함 (zip slip)
z = os.path.join(d, "evil.zip")
with zipfile.ZipFile(z, "w") as zz:
    zz.writestr("../../evil.txt", "x")
t = os.path.join(d, "evil.tgz")
with tarfile.open(t, "w:gz") as tt:
    ti = tarfile.TarInfo("/tmp/evil_abs")
    ti.size = 1
    tt.addfile(ti, io.BytesIO(b"x"))
for p in (z, t):
    out = tempfile.mkdtemp()
    try:
        files._extract(p, out)
        raise SystemExit(f"[FAIL] 폴더 밖 경로를 풀었음: {p}")
    except files.FileError:
        pass
assert not os.path.exists(os.path.join(d, "..", "evil.txt"))
print("[OK] 압축 안 '../'·절대 경로 파일은 풀지 않음")

# 2) MRS 주소는 https 만 (이 PC 안 시험 서버만 http)
assert secure_url("https://www.datanex.io.kr/mrs") and secure_url("http://127.0.0.1:8080/mrs/")
assert not secure_url("http://www.datanex.io.kr/mrs") and not secure_url("ftp://x") and not secure_url("")
try:
    Client("http://example.com/mrs", "t" * 64).me()
    raise SystemExit("[FAIL] http 로 열쇠를 보냄")
except MrsError as e:
    assert "https" in str(e)
print("[OK] 수집기 열쇠·로그는 https 로만 보냄")

# 3) 소스에 의심받는 동작이 없음: 자동 실행 등록·키보드 훅·셸 실행·eval·인증서 확인 끄기·난독화
src = ""
for dp, _, ns in os.walk(os.path.join(ROOT, "inspector")):
    for n in ns:
        if n.endswith(".py"):
            src += open(os.path.join(dp, n), encoding="utf-8").read()
src += open(os.path.join(ROOT, "main.py"), encoding="utf-8").read()
bad = {"자동 실행 등록": r"CurrentVersion\\\\Run|winreg|Startup", "키보드·마우스 훅(키로거로 보임)": r"SetWindowsHookEx|GetAsyncKeyState|GetKeyboardState",
       "셸 실행": r"shell=True|os\.system\(", "eval/exec": r"\beval\(|\bexec\(", "인증서 확인 끄기": r"CERT_NONE|_create_unverified_context|verify=False",
       "난독화·숨김": r"marshal\.loads|zlib\.decompress\(base64|b64decode\([^)]*exec", "다른 프로그램 메모리 접근": r"WriteProcessMemory|VirtualAllocEx|CreateRemoteThread|OpenProcess"}
for what, pat in bad.items():
    m = re.search(pat, src)
    assert not m, f"{what}: {m.group(0) if m else ''}"
print("[OK] 자동 실행 등록·키보드 훅·셸 실행·eval·인증서 확인 끄기·다른 프로그램 메모리 접근 없음")

# 4) 키 입력(SendInput)은 MobaXterm 창에만: 보내기 전마다 맨 앞 창 확인
tm = open(os.path.join(ROOT, "inspector", "transport_moba.py"), encoding="utf-8").read()
# 2026-12-16: MobaXterm 은 프로그램(MobaXterm*.exe 또는 제목)으로 찾고, 글자마다 맨 앞 창이 그 프로그램인지 확인
assert '"mobaxterm" in cls.value.lower()' in tm and tm.count("if not self._is_front():") >= 3 \
    and "_pid_of(fg) == _pid_of(self.hwnd)" in tm, "MobaXterm 창 확인"
print("[OK] 키 입력은 MobaXterm 프로그램 창에만, 글자마다 맨 앞 창 확인")

# 5) 빌드: UPX 압축 안 씀(백신 오탐 원인), 버전 정보(회사·제품) 넣음, 설치는 사용자 권한
wf = open(os.path.join(ROOT, "..", ".github", "workflows", "mrs-collector.yml"), encoding="utf-8").read()
iss = open(os.path.join(ROOT, "installer", "MRS_Collector.iss"), encoding="utf-8-sig").read()
assert "--noupx" in wf and "--version-file" in wf and "--onefile" not in wf
assert "PrivilegesRequired=lowest" in iss and "VersionInfoCompany=DATANEX" in iss and "[Registry]" not in iss
print("[OK] UPX 안 씀·폴더형·버전 정보·사용자 권한 설치·레지스트리 자동 실행 없음")
print("모든 보안 점검 시험 통과")
