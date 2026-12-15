"""PC 폴더의 NetApp 자료 파일 등록 (2026-12-15 사용자 요청: "로컬 디렉토리에서 로컬MRS수집기에 넷앱스토리지에서 나오는
perf_status나 아카이브 자료, 오토서포트자료 들을 등록").

MRS 화면(브라우저)이 파일을 받을 때와 같은 규칙으로 나눈다:
  · AutoSupport (body.7z 등 압축 또는 푼 폴더 안에 X-HEADER-DATA.TXT 가 있음)
      → 점검에 쓰는 파일(헤더·SYSCONFIG·*.txt·EMS 의 EMERGENCY/ALERT/ERROR)만 한 개의 텍스트로 묶어 그 장비의 '로그'로 올림
        (MRS 의 assets/asup_worker.js 와 같은 묶음 'MRS-ASUP-BUNDLE 1'. 수집 일시 = AutoSupport 생성 시각)
  · 성능 아카이브 (perf_archive.7z 처럼 AutoSupport 가 아닌 압축)
      → 원본은 MRS 성능 아카이브로 나눠 올리고(90일 보관), PC 에서 풀어 만든 성능 요약(평균·95%·최대)을 함께 보냄
        (MRS 의 assets/perf_worker.js 와 같은 요약)
  · 그 밖의 텍스트 (perfstat / perf_status 출력, 저장해 둔 명령어 출력 등) → 그대로 '로그'로 올림
    (MRS 가 로그로 읽지 못하는 파일은 MRS 규칙대로 '기타 파일'로 보관)
서버(PHP 호스팅)는 7z 를 풀 수 없어서 푸는 일은 수집기가 한다.
"""
import datetime as _dt
import gzip
import json
import math
import os
import random
import re
import shutil
import tarfile
import tempfile
import zipfile

ARCH_RE = re.compile(r"\.(7z|zip|gz|tgz|tar|bz2|xz|tbz2|txz)$", re.I)
TEXT_EXT = re.compile(r"\.(txt|log|out|csv|tsv|json|xml|cfg|conf)$", re.I)
KINDS = {"asup": "AutoSupport", "perf": "성능 아카이브", "text": "로그·perfstat 텍스트"}
PER_FILE, TOTAL = 400 * 1024, 4 * 1024 * 1024


class FileError(Exception):
    pass


# ------------------------------------------------------------------ 압축 풀기
MAX_UNPACK = 16 * 1024 ** 3        # 한 압축에서 풀 수 있는 최대 크기 (압축 폭탄 막기)
MAX_MEMBERS = 200000


def _safe_names(names, dest, sizes=None):
    """압축 안 파일 이름이 dest 밖(../, 절대 경로, 드라이브)을 가리키면 거절 — 'zip slip' 막기 (2026-12-15 보안 점검)."""
    root = os.path.realpath(dest)
    if len(names) > MAX_MEMBERS:
        raise FileError(f"압축 안 파일이 너무 많습니다 ({len(names)}개).")
    for n in names:
        t = os.path.realpath(os.path.join(root, n))
        if os.path.isabs(n) or re.match(r"^[A-Za-z]:", n) or os.path.commonpath([root, t]) != root:
            raise FileError(f"압축 안에 폴더 밖을 가리키는 파일 이름이 있어 풀지 않았습니다: {n}")
    if sizes is not None and sum(sizes) > MAX_UNPACK:
        raise FileError("압축을 풀면 너무 큽니다 (16GB 넘음).")


def _extract(path, dest):
    """압축 한 겹을 dest 에 푼다. 손상된 일부가 있어도 되는 데까지.
    고객 PC 에서 받은 파일이므로 이름(폴더 밖으로 나가는 경로)·크기를 먼저 확인하고, 링크 파일은 풀지 않는다."""
    low = path.lower()
    if low.endswith(".7z"):
        import py7zr
        with py7zr.SevenZipFile(path, "r") as z:
            infos = [i for i in z.list() if not i.is_directory]
            _safe_names([i.filename for i in infos], dest, [i.uncompressed or 0 for i in infos])
            if any(getattr(i, "is_symlink", False) for i in infos):
                raise FileError("압축 안에 링크 파일이 있어 풀지 않았습니다.")
            z.extractall(dest)  # nosec B202 - 위 _safe_names 로 이름·크기 확인함
    elif low.endswith(".zip"):
        with zipfile.ZipFile(path) as z:
            infos = z.infolist()
            _safe_names([i.filename for i in infos], dest, [i.file_size for i in infos])
            z.extractall(dest)  # nosec B202 - 위 _safe_names 로 이름·크기 확인함
    elif re.search(r"\.(tar|tgz|tbz2|txz)$|\.tar\.(gz|bz2|xz)$", low):
        with tarfile.open(path) as t:
            ms = t.getmembers()
            _safe_names([m.name for m in ms], dest, [m.size for m in ms])
            t.extractall(dest, filter="data")      # 파이썬 3.12: 링크·장치 파일·권한 위험 항목 거절
    elif low.endswith(".gz"):
        with gzip.open(path, "rb") as g, open(os.path.join(dest, os.path.basename(path)[:-3] or "data"), "wb") as o:
            shutil.copyfileobj(g, o)
    elif low.endswith((".bz2", ".xz")):
        import bz2
        import lzma
        op = bz2.open if low.endswith(".bz2") else lzma.open
        with op(path, "rb") as g, open(os.path.join(dest, os.path.basename(path).rsplit(".", 1)[0] or "data"), "wb") as o:
            shutil.copyfileobj(g, o)
    else:
        raise FileError(f"풀 수 없는 압축 형식입니다: {os.path.basename(path)}")


def _walk(root):
    out = []
    for d, _dirs, names in os.walk(root):
        for n in names:
            p = os.path.join(d, n)
            out.append((p, os.path.relpath(p, root).replace("\\", "/"), os.path.getsize(p)))
    return out


def _names_in(path):
    """압축 안 파일 이름 목록 (풀지 않고). 모르면 None."""
    low = path.lower()
    try:
        if low.endswith(".7z"):
            import py7zr
            with py7zr.SevenZipFile(path, "r") as z:
                return z.getnames()
        if low.endswith(".zip"):
            with zipfile.ZipFile(path) as z:
                return z.namelist()
        if re.search(r"\.(tar|tgz|tbz2|txz)$|\.tar\.(gz|bz2|xz)$", low):
            with tarfile.open(path) as t:
                return t.getnames()
    except Exception:
        return None
    return None


def _has_header(names):
    return any(re.search(r"(^|/)X-HEADER-DATA\.TXT$", n, re.I) for n in names or [])


def _is_text(path):
    try:
        with open(path, "rb") as f:
            head = f.read(8192)
    except OSError:
        return False
    return b"\x00" not in head


def classify(path):
    """'asup' | 'perf' | 'text' 와 사람이 읽는 이유."""
    if os.path.isdir(path):
        names = [r for _p, r, _s in _walk(path)]
        if _has_header(names):
            return "asup", "푼 AutoSupport 폴더 (X-HEADER-DATA.TXT 있음)"
        raise FileError(f"{os.path.basename(path)}: 폴더는 푼 AutoSupport 폴더(X-HEADER-DATA.TXT 가 있는 폴더)만 등록합니다. "
                        "다른 파일은 파일로 골라 주세요.")
    name = os.path.basename(path)
    if ARCH_RE.search(name):
        names = _names_in(path)
        if _has_header(names):
            return "asup", "AutoSupport 압축 (X-HEADER-DATA.TXT 있음)"
        return "perf", "성능 아카이브 (AutoSupport 가 아닌 압축)"
    if TEXT_EXT.search(name) or _is_text(path):
        return "text", ("perfstat / perf_status 출력" if re.search(r"perf", name, re.I) else "텍스트 로그")
    raise FileError(f"{name}: 텍스트도 압축도 아닌 파일이라 등록하지 않습니다.")


# ------------------------------------------------------------------ AutoSupport
def asup_header(text):
    h = {}
    for ln in text.splitlines():
        m = re.match(r"^X-Netapp-asup-([\w-]+):\s*(.*)$", ln, re.I)
        if m:
            h[m.group(1).lower()] = m.group(2).strip()
    return {"hostname": h.get("hostname", ""), "serial": h.get("serial-num", ""), "model": h.get("model-name", ""),
            "os": h.get("os-version", ""), "generated": h.get("generated-on", ""), "subject": h.get("subject", ""),
            "cluster": h.get("cluster-name", ""), "partner": h.get("partner-hostname", ""), "type": h.get("payload-type", "")}


def asup_time(g):
    """'Sun Nov 29 00:26:54 +0900 2026' → '2026-11-29 00:26:54' (AutoSupport 에 적힌 시각, 이 PC 시간대로)."""
    m = re.match(r"^\w+\s+(\w+)\s+(\d+)\s+([\d:]+)\s+([+-]\d{4})\s+(\d{4})$", (g or "").strip())
    if not m:
        return ""
    try:
        d = _dt.datetime.strptime(f"{m.group(1)} {m.group(2)} {m.group(5)} {m.group(3)} {m.group(4)}", "%b %d %Y %H:%M:%S %z")
    except ValueError:
        return ""
    return d.astimezone().strftime("%Y-%m-%d %H:%M:%S")


EMS_SEV = {"0": "EMERGENCY", "1": "ALERT", "2": "ERROR", "3": "ERROR"}


def ems_lines(xml):
    out = []
    for m in re.finditer(r"<LR\s([^>]*)>\s*<([\w.\-]+)([\s\S]*?)</LR>", xml):
        a = m.group(1)
        p = (re.search(r'\bp="(\d)"', a) or [None, "9"])[1]
        if p not in EMS_SEV:
            continue
        d = (re.search(r'\bd="([^"]*)"', a) or [None, ""])[1]
        n = (re.search(r'\bn="([^"]*)"', a) or [None, ""])[1]
        ev = re.sub(r"_\d+$", "", m.group(2))
        attrs = re.sub(r"\s+", " ", re.sub(r"/?>\s*$", "", m.group(3))).strip()[:200]
        out.append(f"{d} [{n}] {EMS_SEV[p]} {ev}: {attrs}")
        if len(out) >= 3000:
            break
    return out


def _read_text(path, cap=PER_FILE):
    size = os.path.getsize(path)
    with open(path, "rb") as f:
        if size > cap:
            f.seek(size - cap)
        b = f.read()
    return b.decode("utf-8", errors="replace")


def asup_bundle(path):
    """AutoSupport(압축 또는 폴더) → (묶은 텍스트, 헤더, 넣은 파일 목록). MRS asup_worker.js 와 같은 모양."""
    tmp = None
    try:
        if os.path.isdir(path):
            root = path
        else:
            tmp = tempfile.mkdtemp(prefix="mrs_asup_")
            try:
                _extract(path, tmp)
            except FileError:
                raise
            except Exception as e:           # 일부 손상돼도 푼 데까지
                if not os.listdir(tmp):
                    raise FileError(f"{os.path.basename(path)}: AutoSupport 압축을 풀지 못했습니다. {e}") from None
            root = tmp
        lst = _walk(root)
        hf = next((x for x in lst if re.match(r"^X-HEADER-DATA\.TXT$", os.path.basename(x[0]), re.I)), None)
        if not hf:
            raise FileError(f"{os.path.basename(path)}: AutoSupport 헤더(X-HEADER-DATA.TXT)가 없습니다.")
        head = _read_text(hf[0])
        H = asup_header(head)
        src_name = os.path.basename(path.rstrip("/\\"))
        parts = [f"MRS-ASUP-BUNDLE 1 ({src_name})", head.strip()]
        used, total = [], 0

        def add(name, text):
            nonlocal total
            if not text.strip() or total > TOTAL:
                return
            t = text[-PER_FILE:] if len(text) > PER_FILE else text
            total += len(t)
            used.append(name)
            parts.extend([f"===== ASUP FILE: {name} =====", t.rstrip()])

        def pri(n):
            u = n.upper()
            return 0 if u.startswith("SYSCONFIG-A") else 1 if u.startswith("SYSCONFIG-R") else 2 if u.startswith("SYSTEM-SERIAL") else 5
        txt = [x for x in lst if x[0].lower().endswith(".txt") and not re.match(r"^X-HEADER-DATA", os.path.basename(x[0]), re.I)
               and not os.path.basename(x[0]).lower().startswith("sp-")]
        txt.sort(key=lambda x: (pri(os.path.basename(x[0])), x[2]))
        for p, _rel, _sz in txt:
            add(os.path.basename(p), _read_text(p))
        ems = next((x for x in lst if re.match(r"^EMS-LOG-FILE(\.gz)?$", os.path.basename(x[0]), re.I)), None)
        if ems:
            if ems[0].lower().endswith(".gz"):
                with gzip.open(ems[0], "rb") as g:
                    xml = g.read().decode("utf-8", errors="replace")
            else:
                xml = _read_text(ems[0], 8 * 1024 * 1024)
            add("EMS-LOG-FILE (EMERGENCY·ALERT·ERROR)", "\n".join(ems_lines(xml)) or "(EMERGENCY/ALERT/ERROR 이벤트 없음)")
        return "\n".join(parts) + "\n", H, used
    finally:
        if tmp:
            shutil.rmtree(tmp, ignore_errors=True)


# ------------------------------------------------------------------ 성능 아카이브 요약
MAX_TEXT, MAX_SAMPLES = 64 * 1024 * 1024, 20000
TS = re.compile(r"\b(20\d\d)[-/](\d\d)[-/](\d\d)[ T](\d\d):(\d\d)(?::(\d\d))?")
COLON = re.compile(r"^\s*([A-Za-z_][\w\-]*):([^:\n]*):([A-Za-z_][\w\-.]*):\s*(-?[\d.,]+)\s*([a-z%/]*)", re.I)
OBJ = re.compile(r"^\s*Object:\s*(\S+)", re.I)
INST = re.compile(r"^\s*Instance:\s*(.+?)\s*$", re.I)
CV = re.compile(r"^\s+([a-z_][\w\-]*)\s+(-?[\d.,]+)\s*([a-z%/]*)\s*$", re.I)


def _num(s):
    if s is None:
        return None
    t = str(s).strip().replace(",", "")
    if t == "":
        return None
    try:
        v = float(t)
    except ValueError:
        return None
    return v if v == v and abs(v) != float("inf") else None


def _epoch_str(n):
    ms = n if n > 1e12 else n * 1000
    try:
        return (_dt.datetime.utcfromtimestamp(ms / 1000) + _dt.timedelta(hours=9)).strftime("%Y-%m-%d %H:%M:%S")
    except (OverflowError, OSError, ValueError):
        return ""


class PerfSummary:
    """MRS perf_worker.js 를 그대로 옮긴 요약기."""

    def __init__(self):
        self.M = {}
        self.files, self.text_files, self.bytes_total = [], 0, 0
        self.formats, self.nodes = set(), []
        self.p_from = self.p_to = ""
        self.samples = ""
        self.A = {"history": {}, "recent_failures": [], "spare": None, "failed_disks": [], "orphaned": 0, "raid_bad": [], "presets": 0}
        self.asup_seen, self.asup_period = False, None

    def add(self, obj, counter, inst, v, unit):
        if v is None:
            return
        key = f"{obj or ''}|{counter}|{unit or ''}"
        m = self.M.get(key)
        if not m:
            m = self.M[key] = {"object": obj or "", "counter": counter, "unit": unit or "", "vals": [], "n": 0, "sum": 0.0,
                               "max": float("-inf"), "min": float("inf"), "inst": {}}
        m["n"] += 1
        m["sum"] += v
        m["max"] = max(m["max"], v)
        m["min"] = min(m["min"], v)
        if len(m["vals"]) < MAX_SAMPLES:
            m["vals"].append(v)
        else:
            j = random.randrange(m["n"])  # nosec B311 - 표본 뽑기용 (보안과 무관)
            if j < MAX_SAMPLES:
                m["vals"][j] = v
        if inst:
            s = m["inst"].get(inst)
            if not s:
                if len(m["inst"]) > 2000:
                    return
                s = m["inst"][inst] = {"n": 0, "sum": 0.0, "max": float("-inf")}
            s["n"] += 1
            s["sum"] += v
            s["max"] = max(s["max"], v)

    def see_time(self, t):
        if not t:
            return
        if not self.p_from or t < self.p_from:
            self.p_from = t
        if not self.p_to or t > self.p_to:
            self.p_to = t

    def add_node(self, n):
        if n and n not in self.nodes and len(self.nodes) < 8:
            self.nodes.append(n)

    def scan_times(self, txt):
        parts = [txt[:2000000]] + ([txt[-2000000:]] if len(txt) > 2000000 else [])
        for part in parts:
            for k, m in enumerate(TS.finditer(part)):
                if k >= 50000:
                    break
                self.see_time(f"{m.group(1)}-{m.group(2)}-{m.group(3)} {m.group(4)}:{m.group(5)}:{m.group(6) or '00'}")

    def parse_csv(self, txt, name):
        lines = re.split(r"\r?\n", txt)
        if len(lines) < 3:
            return 0
        d = sorted([",", "\t", ";"], key=lambda x: -len(lines[0].split(x)))[0]
        hdr = [h.strip().strip('"') for h in lines[0].split(d)]
        if len(hdr) < 2:
            return 0
        tcol = next((i for i, h in enumerate(hdr) if re.match(r"^(time|timestamp|date|datetime|ts|epoch)$", h, re.I)), -1)
        icol = next((i for i, h in enumerate(hdr) if re.match(r"^(instance|instance_name|name|node|volume|lun|aggr|aggregate|disk|port)$", h, re.I)), -1)
        obj = re.sub(r"\.(csv|tsv|txt)$", "", name.rsplit("/", 1)[-1], flags=re.I)
        c = 0
        for ln in lines[1:]:
            r = ln.split(d)
            if len(r) != len(hdr):
                continue
            if tcol >= 0:
                t = r[tcol].strip('"')
                n = _num(t)
                self.see_time(_epoch_str(n) if n is not None and n > 1e9 else t[:19].replace("T", " "))
            inst = r[icol].strip('"') if icol >= 0 else ""
            for j, h in enumerate(hdr):
                if j in (tcol, icol):
                    continue
                cell = r[j].strip('"')
                v = _num(cell.rstrip("%"))
                if v is not None:
                    self.add(obj, h, inst, v, "%" if "%" in cell else "")
                    c += 1
        return c

    def parse_text(self, txt, name):
        c, obj, inst = 0, "", ""
        for ln in re.split(r"\r?\n", txt):
            m = COLON.match(ln)
            if m:
                v = _num(m.group(4))
                if v is not None:
                    self.add(m.group(1), m.group(3), m.group(2), v, m.group(5))
                    c += 1
                continue
            m = OBJ.match(ln)
            if m:
                obj = m.group(1)
                continue
            m = INST.match(ln)
            if m:
                inst = m.group(1)
                continue
            if obj:
                m = CV.match(ln)
                if m:
                    v = _num(m.group(2))
                    if v is not None:
                        self.add(obj, m.group(1), inst, v, m.group(3))
                        c += 1
            nm = re.match(r"^\s*Node:\s*(\S+)", ln, re.I)
            if nm:
                self.add_node(nm.group(1))
        return c

    def parse_json(self, txt, name):
        try:
            j = json.loads(txt)
        except ValueError:
            return 0
        obj0 = re.sub(r"\.json$", "", name.rsplit("/", 1)[-1], flags=re.I)
        cnt = [0]

        def visit(o, path, inst, depth):
            if depth > 12 or o is None:
                return
            if isinstance(o, list):
                for x in o[:200000]:
                    visit(x, path, inst, depth + 1)
                return
            if not isinstance(o, dict):
                return
            if isinstance(o.get("name"), str) and isinstance(o.get("value"), (int, float, str)) and _num(o.get("value")) is not None:
                self.add(path or obj0, o["name"], inst, _num(o["value"]), o.get("unit") or "")
                cnt[0] += 1
                return
            ni = o["instance_name"] if isinstance(o.get("instance_name"), str) else o["name"] if isinstance(o.get("name"), str) else inst
            for k, v in o.items():
                if re.match(r"^(timestamp|time|ts)$", k, re.I):
                    n = _num(v)
                    self.see_time(_epoch_str(n) if n is not None and n > 1e9 else str(v)[:19].replace("T", " "))
                    continue
                if isinstance(v, (int, float)) and not isinstance(v, bool):
                    self.add(path or obj0, k, ni, float(v), "")
                    cnt[0] += 1
                elif isinstance(v, (dict, list)):
                    visit(v, path if re.match(r"^(counters|records|data|values)$", k, re.I) else k, ni, depth + 1)
        visit(j, "", "", 0)
        return cnt[0]

    def parse_xml(self, txt, name):
        obj = re.sub(r"\.xml$", "", name.rsplit("/", 1)[-1], flags=re.I)
        c = 0
        rx = re.compile(r"<(?:counter|name)[^>]*>\s*([A-Za-z_][\w\-.]*)\s*</(?:counter|name)>\s*<value[^>]*>\s*(-?[\d.]+)\s*</value>"
                        r"|name=\"([A-Za-z_][\w\-.]*)\"[^>]*value=\"(-?[\d.]+)\"")
        for k, m in enumerate(rx.finditer(txt)):
            if k >= 2000000:
                break
            v = _num(m.group(2) or m.group(4))
            if v is not None:
                self.add(obj, m.group(1) or m.group(3), "", v, "")
                c += 1
        return c

    def asup_file(self, base, txt):
        A = self.A
        if re.match(r"^X-HEADER-DATA\.TXT$", base, re.I):
            self.asup_seen = True
            h = asup_header(txt)
            A.update({k: h[k] for k in ("hostname", "model", "serial", "os", "cluster", "partner", "subject")})
            m = re.search(r"(\d\d/\d\d/\d{4} \d\d:\d\d:\d\d)\s+to\s+(\d\d/\d\d/\d{4} \d\d:\d\d:\d\d)", h["subject"])

            def us2iso(s):
                mm = re.match(r"(\d\d)/(\d\d)/(\d{4}) (\d\d:\d\d:\d\d)", s or "")
                return f"{mm.group(3)}-{mm.group(1)}-{mm.group(2)} {mm.group(4)}" if mm else ""
            if m:
                self.asup_period = {"from": us2iso(m.group(1)), "to": us2iso(m.group(2))}
            self.add_node(A.get("hostname"))
            return "asup-header"
        if re.match(r"^autosupport_history\.xml$", base, re.I):
            self.asup_seen = True
            for row in txt.split("<asup:ROW")[1:]:
                def g(t):
                    mm = re.search(f"<{t}>([^<]*)</{t}>", row)
                    return mm.group(1) if mm else ""
                st = g("status")
                if not st:
                    continue
                A["history"][st] = A["history"].get(st, 0) + 1
                if "failed" in st and len(A["recent_failures"]) < 5:
                    A["recent_failures"].append({"at": g("last-update"), "status": st, "dest": g("destination"), "subject": g("subject")})
            return "asup-history"
        if re.match(r"^SYSCONFIG-R\.txt$", base, re.I):
            self.asup_seen = True
            sp = 0
            for ln in re.split(r"\r?\n", txt):
                if re.match(r"^\s*spare\s", ln, re.I):
                    sp += 1
                f = re.match(r"^\s*(failed|broken)\s+(\S+)", ln, re.I)
                if f:
                    A["failed_disks"].append(f.group(2))
                if re.match(r"^\s*orphaned\s", ln, re.I):
                    A["orphaned"] += 1
                ag = re.match(r"^Aggregate (\S+) \(([^)]*)\)", ln, re.I)
                if ag and re.search(r"failed|offline|degraded|reconstruct|partial", ag.group(2), re.I):
                    A["raid_bad"].append(f"Aggregate {ag.group(1)} ("
                                         + re.sub(r",\s*(raid_dp|raid4|raid_tec|fast zeroed|block checksums?)", "", ag.group(2), flags=re.I) + ")")
                r = re.search(r"RAID group (\S+) \((?!normal)([^,)]+)", ln, re.I)
                if r:
                    A["raid_bad"].append(f"RAID group {r.group(1)} ({r.group(2)})")
                ms = re.search(r"Raid group is missing (\d+) disks?", ln, re.I)
                if ms:
                    A["raid_bad"].append(f"디스크 {ms.group(1)}EA 누락")
            A["spare"] = (A["spare"] or 0) + sp
            return "sysconfig-r"
        if re.match(r"^cm-asup-preset-detail\.xml$", base, re.I):
            A["presets"] += txt.count("<asup:ROW")
            return "perf-preset(카운터 정의)"
        return None

    def handle_text(self, name, data):
        txt = data[:MAX_TEXT].decode("utf-8", errors="replace")
        self.text_files += 1
        special = self.asup_file(name.rsplit("/", 1)[-1], txt)
        if special:
            return special
        self.scan_times(txt)
        c, kind = 0, "text"
        head = txt[:200].strip()
        if name.lower().endswith(".json") or head[:1] in ("[", "{"):
            c, kind = self.parse_json(txt, name), "json"
        elif name.lower().endswith(".xml") or head.startswith("<"):
            c, kind = self.parse_xml(txt, name), "xml"
        elif re.search(r"\.(csv|tsv)$", name, re.I):
            c, kind = self.parse_csv(txt, name), "csv"
        if not c:
            c2 = self.parse_text(txt, name)
            if c2:
                c, kind = c2, "counters"
        if not c and kind == "text":
            c3 = self.parse_csv(txt, name)
            if c3:
                c, kind = c3, "csv"
        if c:
            self.formats.add(kind)
        elif len(self.samples) < 20000:
            self.samples += f"\n### {name}\n" + "\n".join(x[:200] for x in re.split(r"\r?\n", txt)[:40])[:1500]
        return kind + ("" if c else "(지표 없음)")

    @staticmethod
    def group_of(m):
        c = (m["object"] + ":" + m["counter"]).lower()
        if "latency" in c:
            return "latency"
        if re.search(r"cpu|processor", c) and re.search(r"busy|util|cpu$|_cpu|cpu_", c):
            return "cpu"
        if re.search(r"disk.*(busy|util)|(busy|util).*disk", c):
            return "disk"
        if re.search(r"(^|[_:])(total_|read_|write_|other_|nfs_|cifs_|fcp_|iscsi_)?ops$|iops|_ops$", c):
            return "ops"
        if re.search(r"data|throughput|bytes|_kb|_mb|kbps|mbps", c):
            return "throughput"
        if re.search(r"net|nic|packet|recv|sent|link", c):
            return "net"
        return "other"

    def finish(self, archive):
        def pct(s, p):
            if not s:
                return None
            return s[min(len(s) - 1, max(0, math.ceil(p * len(s)) - 1))]
        out = []
        for m in self.M.values():
            if m["n"] < 1:
                continue
            g = self.group_of(m)
            s = sorted(m["vals"])
            unit = m["unit"]
            med = pct(s, 0.5)
            if not unit:
                unit = ("%" if m["max"] <= 100.5 else "") if g in ("cpu", "disk") else ("us" if (med or 0) >= 100 else "ms") \
                    if g == "latency" else "/s" if g == "ops" else ""
            tops = sorted(({"name": k, "avg": x["sum"] / x["n"], "max": x["max"]} for k, x in m["inst"].items()),
                          key=lambda t: -t["avg"])[:5]
            out.append({"group": g, "object": m["object"], "counter": m["counter"], "unit": unit, "n": m["n"],
                        "avg": m["sum"] / m["n"], "p95": pct(s, 0.95), "max": m["max"], "min": m["min"],
                        "instances": len(m["inst"]), "top": tops})
        pri = {"cpu": 0, "latency": 1, "ops": 2, "throughput": 3, "disk": 4, "net": 5, "other": 6}
        out.sort(key=lambda x: (pri[x["group"]], -x["n"]))
        cnt, metrics = {}, []
        for x in out:
            cnt[x["group"]] = cnt.get(x["group"], 0) + 1
            if cnt[x["group"]] <= (25 if x["group"] == "other" else 30):
                metrics.append(x)
        metrics = metrics[:150]
        asup = dict(self.A, counter_data=bool(metrics)) if self.asup_seen else None
        note = "" if metrics else (f"성능 카운터 값은 없고 카운터 정의({self.A['presets']}개)와 시스템 정보만 들어 있습니다. 시스템 상태 위주로 분석합니다."
                                   if asup else "압축 안의 파일에서 텍스트/CSV/JSON/XML 형식의 성능 카운터를 찾지 못했습니다. (NetApp 전용 바이너리 형식일 수 있습니다)")
        return {"archive": archive, "files_total": len(self.files), "text_files": self.text_files, "bytes_total": self.bytes_total,
                "formats": sorted(self.formats), "period": self.asup_period or {"from": self.p_from, "to": self.p_to},
                "nodes": self.nodes, "metrics": metrics, "files": self.files[:60], "samples": "" if metrics else self.samples,
                "asup": asup, "note": note}


def perf_summary(path, progress=None):
    """성능 아카이브를 PC 에서 풀어 요약 (중첩 압축 3겹까지). progress(단계, %)."""
    S = PerfSummary()
    root = tempfile.mkdtemp(prefix="mrs_perf_")
    try:
        queue, n = [(path, 0, False)], 0
        while queue:
            p, depth, own = queue.pop(0)
            out = os.path.join(root, f"x{n}")
            n += 1
            os.makedirs(out)
            if progress:
                progress("압축 푸는 중 " + os.path.basename(p), min(40, 8 + n * 2))
            try:
                _extract(p, out)
            except Exception:
                pass                         # 일부 손상돼도 계속
            if own:
                try:
                    os.remove(p)
                except OSError:
                    pass
            for fp, rel, size in _walk(out):
                if ARCH_RE.search(fp) and depth < 3:
                    queue.append((fp, depth + 1, True))
                    continue
                rec = {"path": rel, "size": size, "kind": ""}
                S.files.append(rec)
                S.bytes_total += size
                try:
                    with open(fp, "rb") as f:
                        data = f.read(MAX_TEXT)
                    rec["kind"] = "binary" if b"\x00" in data[:8192] else S.handle_text(rel, data)
                    os.remove(fp)
                except OSError:
                    rec["kind"] = "error"
                if progress and len(S.files) % 20 == 0:
                    progress(f"파일 분석 중 ({len(S.files)}개)", min(95, 40 + len(S.files)))
        return S.finish(os.path.basename(path))
    finally:
        shutil.rmtree(root, ignore_errors=True)


def prepare(path, dest_dir, progress=None):
    """보관함에 넣을 파일을 만든다. 돌려주는 값: (보관함 파일 경로, 정보 dict)
    정보: upload('log'|'perf'), kind('asup'|'perf'|'text'), kind_label, file_name, collected_at, asup 헤더 / perf 요약."""
    kind, why = classify(path)
    base = os.path.basename(path.rstrip("/\\"))
    stamp = _dt.datetime.now().strftime("%Y%m%d_%H%M%S")
    info = {"kind": kind, "kind_label": KINDS[kind], "why": why, "source": os.path.abspath(path), "file_name": base}
    if kind == "asup":
        if progress:
            progress("AutoSupport 푸는 중", 10)
        text, H, used = asup_bundle(path)
        at = asup_time(H.get("generated")) or ""
        host = re.sub(r"[^\w.-]", "_", H.get("hostname") or "node")
        name = f"ASUP_{host}_{(at or _dt.datetime.now().strftime('%Y-%m-%d %H:%M:%S')).replace('-', '').replace(':', '').replace(' ', '')[:12]}.txt"
        dst = os.path.join(dest_dir, f"{stamp}_{name}")
        with open(dst, "w", encoding="utf-8") as f:
            f.write(text)
        info.update({"upload": "log", "file_name": name, "collected_at": at, "asup": H, "asup_files": used,
                     "serial": H.get("serial", ""), "model": H.get("model", "")})
        return dst, info
    if kind == "perf":
        dst = os.path.join(dest_dir, f"{stamp}_{base}")
        shutil.copyfile(path, dst)
        summary = perf_summary(dst, progress)
        summary["archive"] = base
        info.update({"upload": "perf", "perf_summary": summary,
                     "collected_at": (summary.get("period") or {}).get("to", "")})
        return dst, info
    dst = os.path.join(dest_dir, f"{stamp}_{base}")
    shutil.copyfile(path, dst)
    mtime = _dt.datetime.fromtimestamp(os.path.getmtime(path)).strftime("%Y-%m-%d %H:%M:%S")
    info.update({"upload": "log", "file_mtime": mtime, "collected_at": ""})
    return dst, info
