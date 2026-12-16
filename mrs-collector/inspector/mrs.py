"""MRS 서버와 이야기하는 부분 (표준 라이브러리만 씀: exe 에 따로 넣을 것 없음).

MRS API: <MRS 주소>/api/index.php?p=<길>.  상태를 바꾸는 요청은 머리글 X-MRS: 1 이 있어야 하고(CSRF 막기),
화면처럼 본문을 "b64:" + base64(JSON) 로 보낸다 (웹방화벽이 명령어 글자를 막지 않게).

로그인 순서 (처음 한 번):
  collect/login(아이디·비밀번호·이 PC 이름, 메일 인증 코드 없음 — 2026-12-16 사용자 지시)
  → 받은 수집기 열쇠를 암호화해(키는 윈도우 사용자 보호) customers.json 에 보관. 비밀번호는 저장하지 않음.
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


def secure_url(url):
    """https 만 허용 (2026-12-15 보안 점검). 이 PC 안(127.0.0.1·localhost)의 시험 서버만 http 허용."""
    u = urllib.parse.urlparse(url or "")
    return u.scheme == "https" and bool(u.hostname) or (u.scheme == "http" and u.hostname in ("127.0.0.1", "localhost", "::1"))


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
        if not secure_url(self.base):
            raise MrsError("MRS 주소는 https:// 로 시작해야 합니다 (예: https://www.datanex.io.kr/mrs).\n"
                           "수집기 열쇠와 로그를 암호화되지 않은 연결로 보내지 않습니다.")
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
    def connect(self, username, password):
        """MRS 아이디·비밀번호만으로 수집기 열쇠를 받음 (메일 인증 코드 없음, 사용자 지시 2026-12-16).
        돌려주는 값: {token, id, device, user}. 비밀번호는 보내기만 하고 어디에도 저장하지 않음."""
        try:
            r = self._send("POST", "collect/login", {"username": username, "password": password, "device": device_name()})
        except MrsError as e:
            if e.status == 404:
                raise MrsError("이 MRS 는 수집기 아이디·비밀번호 연결을 모릅니다. MRS 를 1.0.146 이상으로 올려 주세요.", 404) from None
            raise
        self.token = r["token"]
        return r

    # ------------------------------------------------------------- 열쇠로
    def me(self):
        return self._send("GET", "collect/me", timeout=10)

    def catalog(self, known_c=(), known_e=()):
        """내가 정 담당·부 담당인 고객·장비 (2026-12-16 사용자 "정 담당 고객사와 부 담당 고객사를 두칸으로… 부로 되어 있는 것도 데이타 동시 업데이트"). known_*: 이 PC 가 아는 MRS 번호 → 지운 것을 gone 으로 받음."""
        q = {"scope": "mine"}
        if known_c:
            q["known_c"] = ",".join(str(int(x)) for x in known_c)
        if known_e:
            q["known_e"] = ",".join(str(int(x)) for x in known_e)
        return self._send("GET", "collect/catalog", query=q)

    def exists(self, log_ids=(), perf_ids=()):
        """예전에 올린 로그·성능 아카이브 번호 중 MRS 에 아직 남아 있는 번호 {"logs": [...], "perf": [...]} (2026-12-16, MRS 1.0.148).
        MRS 에서 지운 것을 '올렸으나 서버에서 지워짐'으로 보이려고 씀. 예전 MRS(이 기능 없음)면 None."""
        try:
            r = self._send("POST", "collect/exists", body={"logs": ",".join(str(int(x)) for x in log_ids),
                                                           "perf": ",".join(str(int(x)) for x in perf_ids)})
        except MrsError as e:
            if e.status == 404:
                return None
            raise
        return {"logs": {int(x) for x in r.get("logs") or []}, "perf": {int(x) for x in r.get("perf") or []}}

    def revoke_self(self):
        me = self.me()
        if me.get("collector"):
            self._send("DELETE", f"collect/tokens/{int(me['collector'])}")

    @staticmethod
    def _ident(meta):
        """고객·장비를 MRS 가 찾거나 자동 등록할 때 쓰는 값."""
        return {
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

    def sync(self, path, meta):
        """로그 한 개 올리기 (필요하면 MRS 가 고객·장비를 자동 등록). AutoSupport 는 풀어 묶은 텍스트, perfstat 은 그대로."""
        fields = self._ident(meta)
        boundary = "----MRSCollector" + uuid.uuid4().hex
        parts = []
        for k, v in fields.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode("utf-8"))
        name = meta.get("file_name") or os.path.basename(path)    # PC 폴더에서 등록한 파일은 원래 이름(AutoSupport 는 ASUP_호스트_시각.txt)
        ct = mimetypes.guess_type(name)[0] or "text/plain"
        with open(path, "rb") as f:
            content = f.read()
        fname = name.replace('"', "'").replace("\r", "").replace("\n", "")   # 브라우저처럼 UTF-8 이름 그대로 (PHP 가 그대로 받음)
        parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{fname}"\r\n'
                      f"Content-Type: {ct}\r\n\r\n").encode("utf-8") + content + b"\r\n")
        parts.append(f"--{boundary}--\r\n".encode("utf-8"))
        return self._send("POST", "collect/sync", raw=b"".join(parts),
                          ctype=f"multipart/form-data; boundary={boundary}", timeout=300)

    def _multipart(self, path, query, field, name, content, timeout=300):
        boundary = "----MRSCollector" + uuid.uuid4().hex
        body = (f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{name}"\r\n'
                f"Content-Type: application/octet-stream\r\n\r\n").encode("utf-8") + content + \
            f"\r\n--{boundary}--\r\n".encode("utf-8")
        return self._send("POST", path, raw=body, ctype=f"multipart/form-data; boundary={boundary}",
                          query=query, timeout=timeout)

    def sync_perf(self, path, meta, summary, progress=None, chunk_max=8 * 1048576):
        """성능 아카이브 올리기: 시작(고객·장비 자동 등록·중복 확인) → 원본을 조각으로 → PC 에서 만든 요약.
        같은 장비에 이름·크기가 같은 것이 이미 있으면 올리지 않고 duplicate=True (MRS 화면과 같은 규칙)."""
        name = meta.get("file_name") or os.path.basename(path)
        size = os.path.getsize(path)
        body = self._ident(meta)
        body.update({"name": name, "size": size, "upload": True})
        r = self._send("POST", "collect/perf", body)
        p = r.get("perf") or {}
        out = {"customer": r.get("customer"), "equipment": r.get("equipment"), "duplicate": False, "perf": p,
               "warnings": []}
        if p.get("duplicate"):
            out["duplicate"] = True
            out["perf"] = p["duplicate"]
            return out
        pid = int(p["id"])
        cs = max(65536, min(int(p.get("chunk_size") or chunk_max), chunk_max))
        with open(path, "rb") as f:
            off = 0
            while off < size:
                f.seek(off)
                data = f.read(cs)
                for t in range(4):
                    try:
                        self._multipart(f"collect/perf/{pid}/chunk", {"offset": str(off)}, "chunk", "chunk.bin", data)
                        break
                    except Offline:
                        raise
                    except MrsError:
                        if t == 3:
                            raise
                off += len(data)
                if progress:
                    progress(min(100, int(off * 100 / size)))
        out["perf"] = self._send("POST", f"collect/perf/{pid}/summary", {"summary": summary or {}}, timeout=300)
        return out
