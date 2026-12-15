"""MRS 서버와 이야기하는 부분 (표준 라이브러리만 씀: exe 에 따로 넣을 것 없음).

MRS API: <MRS 주소>/api/index.php?p=<길>.  상태를 바꾸는 요청은 머리글 X-MRS: 1 이 있어야 하고(CSRF 막기),
화면처럼 본문을 "b64:" + base64(JSON) 로 보낸다 (웹방화벽이 명령어 글자를 막지 않게).

로그인 순서 (처음 한 번):
  auth/login(아이디·비밀번호) → 메일 인증 코드가 필요하면 auth/otp(코드) → collect/token(이 PC 이름)
  → 받은 수집기 열쇠를 프로그램 비밀번호로 암호화해 customers.json 에 보관 → auth/logout.
이후에는 X-MRS-Collector: <열쇠> 머리글로 collect/ 길만 씀 (catalog, sync, me, tokens).
"""
import base64
import http.cookiejar
import json
import mimetypes
import os
import platform
import socket
import urllib.error
import urllib.parse
import urllib.request
import uuid

TIMEOUT = 30


class MrsError(Exception):
    def __init__(self, msg, status=0):
        super().__init__(msg)
        self.status = status


class Offline(MrsError):
    """인터넷·MRS 에 닿지 않음 (나중에 다시 시도)."""


def device_name():
    try:
        return (platform.node() or socket.gethostname() or "PC")[:100]
    except Exception:
        return "PC"


class Client:
    def __init__(self, base_url, token=""):
        self.base = (base_url or "").strip().rstrip("/")
        if self.base.endswith("/api/index.php"):
            self.base = self.base[: -len("/api/index.php")]
        self.token = token or ""
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    # ------------------------------------------------------------- 기본
    def _url(self, path, query=None):
        q = {"p": path}
        q.update(query or {})
        return f"{self.base}/api/index.php?{urllib.parse.urlencode(q)}"

    def _send(self, method, path, body=None, raw=None, ctype=None, query=None, timeout=TIMEOUT):
        if not self.base.startswith(("http://", "https://")):
            raise MrsError("MRS 주소가 올바르지 않습니다. 설정에서 https://.../mrs 처럼 넣어 주세요.")
        headers = {"Accept": "application/json", "User-Agent": "MRS-Collector"}
        data = None
        if method != "GET":
            headers["X-MRS"] = "1"
            if method != "POST":
                headers["X-HTTP-Method-Override"] = method
        if raw is not None:
            data, headers["Content-Type"] = raw, ctype
        elif body is not None:
            data = b"b64:" + base64.b64encode(json.dumps(body, ensure_ascii=False).encode("utf-8"))
            headers["Content-Type"] = "text/plain"
        if self.token:
            headers["X-MRS-Collector"] = self.token
        req = urllib.request.Request(self._url(path, query), data=data, headers=headers,
                                     method="GET" if method == "GET" else "POST")
        try:
            with self.opener.open(req, timeout=timeout) as r:
                txt = r.read()
                if r.headers.get("Content-Encoding") == "gzip":
                    import gzip
                    txt = gzip.decompress(txt)
                return json.loads(txt.decode("utf-8") or "null")
        except urllib.error.HTTPError as e:
            try:
                txt = e.read()
                if e.headers.get("Content-Encoding") == "gzip":
                    import gzip
                    txt = gzip.decompress(txt)
                msg = json.loads(txt.decode("utf-8")).get("detail") or str(e)
            except Exception:
                msg = f"MRS 응답 오류 ({e.code})"
            if e.code in (502, 503, 504):
                raise Offline(msg, e.code) from None
            raise MrsError(msg, e.code) from None
        except (urllib.error.URLError, socket.timeout, ConnectionError, TimeoutError) as e:
            raise Offline(f"MRS 에 연결할 수 없습니다 ({getattr(e, 'reason', e)})") from None
        except ValueError:
            raise MrsError("MRS 주소가 맞는지 확인해 주세요 (MRS 응답이 아닙니다).") from None

    # ------------------------------------------------------------- 로그인
    def login(self, username, password):
        """돌려주는 값: ('otp', 메일 주소 가림) 또는 ('ok', 사용자)."""
        r = self._send("POST", "auth/login", {"username": username, "password": password})
        if r and r.get("otp_required"):
            return "otp", r.get("email", "")
        return "ok", r

    def otp(self, code):
        return self._send("POST", "auth/otp", {"code": code})

    def issue_token(self):
        """세션으로 로그인한 상태에서 수집기 열쇠를 받고 세션은 끝냄."""
        r = self._send("POST", "collect/token", {"device": device_name()})
        try:
            self._send("POST", "auth/logout", {})
        except MrsError:
            pass
        self.token = r["token"]
        return r

    # ------------------------------------------------------------- 열쇠로
    def me(self):
        return self._send("GET", "collect/me", timeout=10)

    def catalog(self):
        return self._send("GET", "collect/catalog", query={"scope": "all"})

    def revoke_self(self):
        me = self.me()
        if me.get("collector"):
            self._send("DELETE", f"collect/tokens/{int(me['collector'])}")

    def sync(self, path, meta):
        """로그 한 개 올리기 (필요하면 MRS 가 고객·장비를 자동 등록)."""
        fields = {
            "customer_id": meta.get("customer_mrs_id") or "",
            "customer_name": meta.get("customer", ""),
            "customer_address": meta.get("customer_address", ""),
            "equipment_id": meta.get("device_mrs_id") or "",
            "equipment_name": meta.get("device", ""),
            "mode": meta.get("mode", ""),
            "model": meta.get("model", ""),
            "serial": meta.get("serial", ""),
            "nodes": json.dumps(meta.get("nodes") or [], ensure_ascii=False),
            "collected_at": meta.get("collected_at", ""),
            "kind": meta.get("kind_label", ""),
        }
        boundary = "----MRSCollector" + uuid.uuid4().hex
        parts = []
        for k, v in fields.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode("utf-8"))
        name = os.path.basename(path)
        ct = mimetypes.guess_type(name)[0] or "text/plain"
        with open(path, "rb") as f:
            content = f.read()
        fname = name.replace('"', "'").replace("\r", "").replace("\n", "")   # 브라우저처럼 UTF-8 이름 그대로 (PHP 가 그대로 받음)
        parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{fname}"\r\n'
                      f"Content-Type: {ct}\r\n\r\n").encode("utf-8") + content + b"\r\n")
        parts.append(f"--{boundary}--\r\n".encode("utf-8"))
        return self._send("POST", "collect/sync", raw=b"".join(parts),
                          ctype=f"multipart/form-data; boundary={boundary}", timeout=300)
