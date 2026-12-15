"""exe 에 넣을 버전 정보(회사·제품·설명·버전) 파일을 만든다 → pyinstaller --version-file build/version_info.txt
2026-12-15 보안 점검: 버전 정보가 없는 exe 는 백신이 의심하기 쉬워, 누가 만든 무슨 프로그램인지 적어 둔다."""
import os
import re
import sys

here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ver = re.search(r'VERSION = "([\d.]+)"', open(os.path.join(here, "inspector", "__init__.py"), encoding="utf-8").read()).group(1)
n = [int(x) for x in ver.split(".")] + [0] * 4
t = tuple(n[:4])
out = sys.argv[1] if len(sys.argv) > 1 else os.path.join(here, "build", "version_info.txt")
os.makedirs(os.path.dirname(out), exist_ok=True)
S = lambda k, v: f"StringStruct('{k}', '{v}')"  # noqa: E731
open(out, "w", encoding="utf-8").write(f"""VSVersionInfo(
  ffi=FixedFileInfo(filevers={t}, prodvers={t}, mask=0x3f, flags=0x0, OS=0x40004, fileType=0x1, subtype=0x0, date=(0, 0)),
  kids=[
    StringFileInfo([StringTable('041204B0', [
      {S('CompanyName', 'DATANEX')},
      {S('FileDescription', 'MRS 수집기 - NetApp 점검 로그 수집 (Maintenance Report System)')},
      {S('FileVersion', ver)},
      {S('InternalName', 'MRS_Collector')},
      {S('LegalCopyright', 'Copyright (C) DATANEX')},
      {S('OriginalFilename', 'MRS_Collector.exe')},
      {S('ProductName', 'MRS 수집기')},
      {S('ProductVersion', ver)}])]),
    VarFileInfo([VarStruct('Translation', [0x0412, 1200])])
  ]
)
""")
print(out, ver)
