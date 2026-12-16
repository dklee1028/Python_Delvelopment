"""고객사 / 장비 목록 관리.

2026-12-16 사용자: "수집기에 아이디와 패스워드 관리는 없는 것이 나을 듯" →
  · 장비 ID·비밀번호는 저장하지 않는다 (로그인은 MobaXterm 에서 직접). 예전에 저장된 것은 처음 실행 때 지운다.
  · 프로그램 시작 비밀번호도 없앤다. MRS 연결 열쇠(수집기 토큰)만 무작위 256비트 키로 AES-256-GCM 암호화하고,
    그 키는 윈도우 사용자 보호(DPAPI, CryptProtectData)로 감싸 둔다 → 이 PC 의 이 윈도우 사용자만 풀 수 있다.
  · 예전 방식(프로그램 비밀번호로 만든 키)으로 암호화된 MRS 열쇠는 풀 수 없어 지운다 → [MRS 연결]을 한 번 다시.

예전 보안 방식 (2.2.1 까지)
  · 프로그램 비밀번호(마스터 비밀번호)는 어디에도 저장하지 않는다.
    PBKDF2-HMAC-SHA256 (60만 회 반복, 무작위 salt) 로 256비트 키를 만든다.
  · 각 장비의 ID·비밀번호는 그 키로 AES-256-GCM 암호화하여 customers.json 에 저장한다.
    (파일을 열어 봐도 암호문만 보이고, 위·변조되면 복호화가 실패한다)
  · 고객사 이름·장비 이름·모드·메모는 목록 표시용이라 암호화하지 않는다.
  · 키는 프로그램이 켜져 있는 동안 메모리에만 있다.
"""
import base64
import ipaddress
import json
import os

from cryptography.exceptions import InvalidTag
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

from .paths import config_dir

MAX_CONTROLLERS = {"cdot": 24, "7mode": 2}    # cDOT 최대 24개, 7-Mode 는 1대(단일) 또는 2대(HA 쌍)
MIN_CONTROLLERS = {"cdot": 1, "7mode": 1}     # 2026-12-15: 7-Mode 단일 컨트롤러 장비도 있어 1개부터, 나중에 더 추가 가능


def _b64e(b):
    return base64.b64encode(b).decode("ascii")


def _b64d(s):
    return base64.b64decode(s.encode("ascii"))


def _encrypt(key, plain: bytes):
    nonce = os.urandom(12)
    return _b64e(nonce + AESGCM(key).encrypt(nonce, plain, None))


def _decrypt(key, token: str) -> bytes:
    raw = _b64d(token)
    return AESGCM(key).decrypt(raw[:12], raw[12:], None)


class WrongPassword(Exception):
    pass


def _dpapi(data: bytes, protect: bool) -> bytes:
    """윈도우 사용자 보호(DPAPI). 윈도우가 아니면(개발·시험용 리눅스) 그대로 돌려준다."""
    import sys
    if not sys.platform.startswith("win"):
        return data
    import ctypes
    from ctypes import wintypes

    class BLOB(ctypes.Structure):
        _fields_ = [("cbData", wintypes.DWORD), ("pbData", ctypes.POINTER(ctypes.c_char))]

    crypt32, kernel32 = ctypes.windll.crypt32, ctypes.windll.kernel32
    buf = ctypes.create_string_buffer(data, len(data))
    src = BLOB(len(data), ctypes.cast(buf, ctypes.POINTER(ctypes.c_char)))
    out = BLOB()
    if protect:
        ok = crypt32.CryptProtectData(ctypes.byref(src), ctypes.c_wchar_p("MRS Collector"), None, None, None,
                                      0x1, ctypes.byref(out))          # 0x1 = 화면 묻지 않음
    else:
        ok = crypt32.CryptUnprotectData(ctypes.byref(src), None, None, None, None, 0x1, ctypes.byref(out))
    if not ok:
        raise ValueError("윈도우 사용자 보호(DPAPI) 실패")
    try:
        return ctypes.string_at(out.pbData, out.cbData)
    finally:
        kernel32.LocalFree(out.pbData)


class Registry:
    def __init__(self, path=None):
        self.path = path or os.path.join(config_dir(), "customers.json")
        self.data = {"vault": None, "customers": [], "mrs": {}}
        self._key = None
        self.notice = ""            # 처음 실행 때 사용자에게 알릴 것 (예전 계정·MRS 열쇠 정리)
        self.load()
        self._open_key()

    def _open_key(self):
        """윈도우 사용자 보호로 감싼 키를 연다. 없으면 만들고, 예전 데이터(비밀번호 방식)는 정리한다."""
        wk = self.data.get("wkey")
        if wk:
            try:
                self._key = _dpapi(_b64d(wk), False)
                return
            except (ValueError, OSError):
                pass                # 다른 윈도우 사용자·다른 PC 로 옮긴 파일 → 새 키
        had_old = bool(self.data.get("vault")) or bool(self.data.get("mrs", {}).get("token"))
        had_secret = any(d.pop("secret", None) for c in self.data["customers"] for d in c.get("devices", []))
        self.data["vault"] = None
        if self.data.get("mrs", {}).get("token"):
            self.data["mrs"].pop("token", None)
        self._key = os.urandom(32)
        self.data["wkey"] = _b64e(_dpapi(self._key, True))
        if had_old or had_secret:
            self.notice = ("새 버전부터는 프로그램 비밀번호와 장비 ID·비밀번호를 쓰지 않습니다.\n"
                           "저장돼 있던 장비 계정은 지웠고, 고객사·장비·컨트롤러 목록은 그대로입니다.\n"
                           "MRS 연결은 [MRS 연결]에서 한 번 다시 해 주세요.")
        try:
            self.save()
        except OSError:
            pass

    # ---------------------------------------------------------------- 파일
    def load(self):
        try:
            with open(self.path, encoding="utf-8") as f:
                d = json.load(f)
            if isinstance(d, dict) and isinstance(d.get("customers"), list):
                self.data = {"vault": d.get("vault"), "customers": d["customers"], "mrs": d.get("mrs") or {}}
                if d.get("wkey"):
                    self.data["wkey"] = d["wkey"]
        except (OSError, ValueError):
            pass

    def save(self):
        tmp = self.path + ".tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump(self.data, f, ensure_ascii=False, indent=2)
        os.replace(tmp, self.path)

    @property
    def unlocked(self):
        return self._key is not None

    # -------------------------------------------------------------- 고객사
    def customers(self):
        return [c["name"] for c in self.data["customers"]]

    def customer(self, name):
        return self._customer(name)

    def _customer(self, name):
        return next((c for c in self.data["customers"] if c["name"] == name), None)

    def add_customer(self, name, memo="", address=""):
        name = name.strip()
        if not name:
            raise ValueError("고객사 이름을 입력해 주세요.")
        if self._customer(name):
            raise ValueError(f"'{name}' 고객사가 이미 있습니다.")
        self.data["customers"].append({"name": name, "memo": memo, "address": address.strip(), "devices": []})
        self.data["customers"].sort(key=lambda c: c["name"])
        self.save()

    def delete_customer(self, name):
        c = self._customer(name)
        if c:
            self.data["customers"].remove(c)
            self.save()

    # ---------------------------------------------------------------- 장비
    def devices(self, customer):
        c = self._customer(customer)
        return list(c["devices"]) if c else []

    def device(self, customer, device):
        return next((d for d in self.devices(customer) if d["name"] == device), None)

    @staticmethod
    def check_controllers(mode, controllers):
        """컨트롤러 목록 검사 후 정리된 목록을 돌려준다. [{"node":..., "ip":...}]"""
        out, seen = [], set()
        for c in controllers:
            node, ip = c.get("node", "").strip(), c.get("ip", "").strip()
            if not node and not ip:
                continue
            if not node:
                raise ValueError("컨트롤러의 노드명을 입력해 주세요.")
            if ip:
                try:
                    ip = str(ipaddress.ip_address(ip))
                except ValueError:
                    raise ValueError(f"IP 주소 형식이 맞지 않습니다: {ip}") from None
            if node.lower() in seen:
                raise ValueError(f"노드명이 중복됩니다: {node}")
            seen.add(node.lower())
            out.append({"node": node, "ip": ip})
        lo, hi = MIN_CONTROLLERS[mode], MAX_CONTROLLERS[mode]
        label = "cDOT" if mode == "cdot" else "7-Mode"
        if len(out) > hi:
            raise ValueError(f"{label} 시스템은 컨트롤러를 최대 {hi}개까지 등록할 수 있습니다.")
        if len(out) < lo:
            raise ValueError(f"{label} 시스템은 컨트롤러를 " +
                             "1개 이상 등록해야 합니다.")
        return out

    def save_device(self, customer, name, mode, username=None, password=None, memo="",
                    old_name=None, controllers=None):
        """시스템(장비) 추가/수정. username/password/controllers 가 None 이면 기존 값 유지."""
        if not self.unlocked:
            raise WrongPassword("프로그램 비밀번호 확인이 필요합니다.")
        c = self._customer(customer)
        if not c:
            raise ValueError("고객사를 먼저 선택해 주세요.")
        name = name.strip()
        if not name:
            raise ValueError("장비 이름을 입력해 주세요.")
        if mode not in ("cdot", "7mode"):
            raise ValueError("모드(cDOT / 7-Mode)를 선택해 주세요.")
        target = next((d for d in c["devices"] if d["name"] == old_name), None) if old_name else None
        if any(d["name"] == name and d is not target for d in c["devices"]):
            raise ValueError(f"'{name}' 장비가 이미 있습니다.")
        ctrls = self.check_controllers(
            mode, (target or {}).get("controllers", []) if controllers is None else controllers)
        if target is None:
            target = {}
            c["devices"].append(target)
        target.update({"name": name, "mode": mode, "memo": memo, "controllers": ctrls})
        target.pop("secret", None)          # 2026-12-16: 장비 ID·비밀번호는 저장하지 않음
        c["devices"].sort(key=lambda d: d["name"])
        self.save()

    def controllers(self, customer, device):
        d = self.device(customer, device)
        return list(d.get("controllers", [])) if d else []

    def delete_device(self, customer, device):
        c = self._customer(customer)
        if c:
            c["devices"] = [d for d in c["devices"] if d["name"] != device]
            self.save()

    def has_credentials(self, customer, device):
        return False                        # 2026-12-16: 장비 계정은 저장하지 않음

    def credentials(self, customer, device):
        return "", ""


def controller_label(c):
    """화면 표시용: '노드명 (IP)'"""
    return f"{c['node']}  ({c['ip']})" if c.get("ip") else c["node"]


# ===================================================================== MRS 연결 (2026-12-15)
def _key(s):
    return "".join(str(s or "").split()).lower()


def mrs_mode(e):
    """MRS 장비 → cdot / 7mode (MRS 화면 eqMode 와 같은 규칙)."""
    v = str(e.get("os_version") or "")
    import re
    return "7mode" if (e.get("os_mode") == "7mode" or re.search(r"7-mode", v, re.I) or re.match(r"^[1-7]\.", v)) else "cdot"


def mrs_controllers(e, mode):
    acc = e.get("access") or {}
    out = []
    for node, ip in (acc.get("node_mgmt") or {}).items():
        try:
            ip = str(ipaddress.ip_address(str(ip).strip()))
        except ValueError:
            ip = ""
        if node and all(c["node"].lower() != node.lower() for c in out):
            out.append({"node": str(node)[:60], "ip": ip})
    return out[:MAX_CONTROLLERS[mode]]


def _reg_mrs(self):
    return self.data.setdefault("mrs", {})


def set_mrs_token(self, token, user):
    if not self.unlocked:
        raise WrongPassword("프로그램 비밀번호 확인이 필요합니다.")
    m = _reg_mrs(self)
    m["token"] = _encrypt(self._key, token.encode("utf-8"))
    m["user"] = user
    self.save()


def mrs_token(self):
    t = _reg_mrs(self).get("token")
    if not t or not self.unlocked:
        return ""
    try:
        return _decrypt(self._key, t).decode("utf-8")
    except (InvalidTag, ValueError):
        return ""


def clear_mrs_token(self):
    _reg_mrs(self).pop("token", None)
    _reg_mrs(self).pop("user", None)
    self.save()


def merge_catalog(self, cat):
    """MRS 고객·장비 목록을 이 PC 목록에 합침. 이 PC 에서 넣은 계정·컨트롤러는 그대로 둠.
    같은 MRS 번호 → 같은 것, 번호가 없으면 이름(빈칸·대소문자 무시)이 같은 것과 이음. 돌려주는 값: (새 고객 수, 새 장비 수)."""
    nc = nd = 0
    for mc in cat.get("customers") or []:
        cid = int(mc["id"])
        c = next((x for x in self.data["customers"] if x.get("mrs_id") == cid), None) or \
            next((x for x in self.data["customers"] if not x.get("mrs_id") and _key(x["name"]) == _key(mc["name"])), None)
        if c is None:
            name = mc["name"]
            if self._customer(name):
                name = f"{name} (#{cid})"
            c = {"name": name, "memo": "", "devices": []}
            self.data["customers"].append(c)
            nc += 1
        c["mrs_id"] = cid
        c["my_role"] = mc.get("my_role", "")
        for me in mc.get("equipment") or []:
            eid = int(me["id"])
            d = next((x for x in c["devices"] if x.get("mrs_id") == eid), None) or \
                next((x for x in c["devices"] if not x.get("mrs_id") and _key(x["name"]) == _key(me["name"])), None)
            mode = mrs_mode(me)
            if d is None:
                name = me["name"]
                if any(x["name"] == name for x in c["devices"]):
                    name = f"{name} (#{eid})"
                d = {"name": name, "mode": mode, "memo": "", "controllers": mrs_controllers(me, mode)}
                c["devices"].append(d)
                nd += 1
            elif not d.get("controllers"):
                d["controllers"] = mrs_controllers(me, d.get("mode", mode))
            d["mrs_id"] = eid
            for k in ("model", "serial", "os_version"):
                if me.get(k):
                    d[k] = me[k]
        c["devices"].sort(key=lambda x: x["name"])
    self.data["customers"].sort(key=lambda x: x["name"])
    _reg_mrs(self)["catalog_at"] = cat.get("at", "")
    self.save()
    return nc, nd


def set_mrs_ids(self, customer, cid=None, device=None, eid=None, new_customer_name=None):
    """MRS 에 올린 뒤 받은 번호를 적어 둠 (다음부터는 번호로 바로 찾음)."""
    c = self._customer(customer)
    if not c:
        return
    if cid:
        c["mrs_id"] = int(cid)
    if device and eid:
        d = next((x for x in c["devices"] if x["name"] == device), None)
        if d:
            d["mrs_id"] = int(eid)
    self.save()


Registry.set_mrs_token = set_mrs_token
Registry.mrs_token = mrs_token
Registry.clear_mrs_token = clear_mrs_token
Registry.merge_catalog = merge_catalog
Registry.set_mrs_ids = set_mrs_ids
Registry.mrs_info = lambda self: dict(_reg_mrs(self))
