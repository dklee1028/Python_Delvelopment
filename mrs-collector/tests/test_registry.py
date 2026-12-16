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

# 4) MRS 목록 맞추기 (2026-12-16 사용자: "MRS연결하면 내가 담당하는 고객사와 장비가 업데이트 되나 또 MRS 고객이 수정되거나 삭제되면 반영되나?",
#    "정담당만 받아야 하는데")
def eqm(i, name, nodes):
    return {"id": i, "name": name, "model": "AFF-A250", "serial": f"S{i}", "os_version": "9.13.1",
            "access": {"node_mgmt": nodes}}


cat1 = {"at": "t1", "scope": "main", "gone": {"customers": {}, "equipment": {}}, "customers": [
    {"id": 11, "name": "정담당고객", "my_role": "main", "equipment": [eqm(101, "cl1", {"cl1-01": "10.1.1.1"}), eqm(102, "cl2", {})]},
    {"id": 12, "name": "지울고객", "my_role": "main", "equipment": [eqm(201, "x1", {})]},
    {"id": 13, "name": "넘길고객", "my_role": "main", "equipment": []}]}
assert r2.merge_catalog(cat1) == (3, 3, 0)
r2.save_device("정담당고객", "cl1", "cdot", old_name="cl1", controllers=[{"node": "cl1-01", "ip": "10.1.1.1"}, {"node": "cl1-02", "ip": "10.1.1.2"}])
assert [sorted(x) for x in r2.known_mrs_ids()] == [[11, 12, 13], [101, 102, 201]], r2.known_mrs_ids()
cat2 = {"at": "t2", "scope": "main", "gone": {"customers": {"12": "MRS 에서 삭제됨"}, "equipment": {"102": "MRS 에서 파기됨", "201": "MRS 에서 삭제됨"}},
        "customers": [{"id": 11, "name": "정담당고객(주)", "my_role": "main",
                       "equipment": [eqm(101, "cl1-renamed", {"cl1-01": "10.9.9.1", "cl1-03": "10.9.9.3"})]}]}
nc, nd, ng = r2.merge_catalog(cat2)
assert (nc, nd) == (0, 0) and ng == 3, (nc, nd, ng)
assert "정담당고객(주)" in r2.customers() and "정담당고객" not in r2.customers(), "MRS 에서 바꾼 고객 이름"
d = r2.device("정담당고객(주)", "cl1-renamed")
assert d, "MRS 에서 바꾼 장비 이름"
assert d["controllers"] == [{"node": "cl1-01", "ip": "10.9.9.1"}, {"node": "cl1-02", "ip": "10.1.1.2"}, {"node": "cl1-03", "ip": "10.9.9.3"}], d["controllers"]
print("[OK] MRS 에서 바꾼 고객·장비 이름·관리 IP 를 맞춤 (이 PC 에서만 넣은 노드는 그대로)")
assert r2.usable_customers() == ["고객A", "정담당고객(주)"], r2.usable_customers()
assert [x["name"] for x in r2.usable_devices("정담당고객(주)")] == ["cl1-renamed"], "파기된 장비는 점검 목록에서 뺌"
assert r2.customer("지울고객")["gone"] == "MRS 에서 삭제됨" and r2.customer("넘길고객").get("not_mine")
assert "삭제" in r2.gone_reason("지울고객") and "파기" in r2.gone_reason("정담당고객(주)", "cl2") and not r2.gone_reason("정담당고객(주)", "cl1-renamed")
print("[OK] 정 담당만: 지운 고객·파기 장비는 '삭제됨'으로 막고, 담당이 바뀐 고객은 점검 목록에서 숨김, 이 PC 에서 넣은 고객은 그대로")
assert r2.merge_catalog(cat2)[2] == 0, "같은 삭제는 두 번 세지 않음"
cat3 = {"at": "t3", "scope": "main", "gone": {}, "customers": cat2["customers"] + [{"id": 13, "name": "넘길고객", "my_role": "main", "equipment": []}]}
r2.merge_catalog(cat3)
assert "넘길고객" in r2.usable_customers(), "다시 정 담당이 되면 다시 보임"
old_cat = {"at": "t4", "customers": [{"id": 11, "name": "정담당고객(주)", "equipment": []}]}
r2.merge_catalog(old_cat)
assert "넘길고객" in r2.usable_customers(), "scope 없는(예전 서버) 목록으로는 숨기지 않음"
print("[OK] 담당이 돌아오면 다시 보이고, 예전 서버 목록으로는 숨기지 않음")

# 5) 정·부 담당 두 칸 (2026-12-16 사용자 "정 담당 고객사와 부 담당 고객사를 두칸(위/아래)으로… 부로 되어 있는 것도 데이타 동시 업데이트")
cat5 = {"at": "t5", "scope": "mine", "gone": {}, "customers": [
    {"id": 11, "name": "정담당고객(주)", "my_role": "main", "equipment": [eqm(101, "cl1-renamed", {})]},
    {"id": 13, "name": "넘길고객", "my_role": "sub", "equipment": [eqm(301, "sub-cl", {"sub-cl-01": "10.3.3.1"})]},
    {"id": 14, "name": "부담당고객", "my_role": "sub", "equipment": []}]}
r2.merge_catalog(cat5)
assert r2.role_customers("main") == ["고객A", "정담당고객(주)", "지울고객"], r2.role_customers("main")  # 지울고객 = 삭제됨(회색)
assert r2.role_customers("sub") == ["넘길고객", "부담당고객"], r2.role_customers("sub")
assert r2.usable_customers() == ["고객A", "정담당고객(주)", "넘길고객", "부담당고객"], r2.usable_customers()
assert r2.device("넘길고객", "sub-cl")["controllers"] == [{"node": "sub-cl-01", "ip": "10.3.3.1"}], "부 담당 장비·관리 IP 도 받음"
cat6 = dict(cat5, customers=[dict(cat5["customers"][1], name="넘길고객2", equipment=[eqm(301, "sub-cl", {"sub-cl-01": "10.3.3.9"})])] + [cat5["customers"][0], cat5["customers"][2]])
r2.merge_catalog(cat6)
assert "넘길고객2" in r2.role_customers("sub") and r2.device("넘길고객2", "sub-cl")["controllers"][0]["ip"] == "10.3.3.9", "부 담당도 이름·IP 바뀐 것 반영"
print("[OK] 정 담당(위)·부 담당(아래) 두 칸, 부 담당도 장비·이름·관리 IP 를 함께 맞춤, 점검 목록은 정 담당 먼저")
print("모든 저장 방식 시험 통과")
