"""장비 계정·시작 비밀번호 없앤 뒤의 저장 방식 시험 (2026-12-16 사용자: "수집기에 아이디와 패스워드 관리는 없는 것이 나을 듯").

python tests/test_registry.py
"""
import json
import os
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
from inspector.registry import Registry  # noqa: E402

tmp = tempfile.mkdtemp()
p = os.path.join(tmp, "customers.json")

# 1) 예전(2.2.1) 파일: 프로그램 비밀번호 금고 + 장비 계정(암호문) + MRS 열쇠(암호문)
old = {"vault": {"kdf": "pbkdf2-sha256", "iterations": 600000, "salt": "AAAA", "check": "BBBB"},
       "customers": [{"name": "고객A", "devices": [{"name": "fas1", "mode": "cdot", "memo": "m",
                                                   "controllers": [{"node": "fas1-01", "ip": "10.0.0.1"}],
                                                   "secret": "CCCC"}]}],
       "mrs": {"token": "DDDD", "user": "김엔지"}}
json.dump(old, open(p, "w", encoding="utf-8"), ensure_ascii=False)
r = Registry(p)
assert r.unlocked, "시작 비밀번호 없이 바로 열림"
d = r.device("고객A", "fas1")
assert d and d["controllers"] == [{"node": "fas1-01", "ip": "10.0.0.1"}] and d["memo"] == "m", "고객·장비·컨트롤러 목록은 그대로"
raw = json.load(open(p, encoding="utf-8"))
assert "secret" not in json.dumps(raw) and not raw.get("vault") and "token" not in raw["mrs"], raw
assert r.notice and "MRS 연결" in r.notice, "예전 계정·MRS 열쇠를 지웠다는 안내"
assert r.credentials("고객A", "fas1") == ("", "") and not r.has_credentials("고객A", "fas1")
print("[OK] 예전 파일: 장비 계정·금고·MRS 열쇠 정리, 고객·장비·컨트롤러 목록 유지, 안내 한 번")

# 2) MRS 열쇠: 암호화해 두고 다음 실행에서도 그대로 풀림 (MRS 계정으로 받은 열쇠)
r.set_mrs_token("a" * 64, "김엔지")
assert "a" * 64 not in open(p, encoding="utf-8").read(), "열쇠가 그대로 보이면 안 됨"
r2 = Registry(p)
assert r2.mrs_token() == "a" * 64 and not r2.notice, "다시 켜도 열쇠 그대로, 안내 없음"
print("[OK] MRS 열쇠: 파일에는 암호문만, 다시 켜도 그대로")

# 3) 장비 저장: 계정을 넘겨도 저장하지 않음
r2.save_device("고객A", "fas2", "7mode", "root", "pw", controllers=[{"node": "filer1", "ip": "10.0.0.9"}])
assert "secret" not in open(p, encoding="utf-8").read() and "pw" not in json.dumps(r2.device("고객A", "fas2"))
print("[OK] 장비 저장: ID·비밀번호는 저장하지 않음")
print("모든 저장 방식 시험 통과")
