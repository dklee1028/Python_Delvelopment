"""수집한 로그 미리보기 (2026-12-15, 사용자 지시: "제대로 수집이 됐는지 눈으로 확인할 수 있도록 미리보기").

로그 파일을 읽어 명령어별로 나누고, 수집이 제대로 됐는지 한눈에 볼 수 있는 요약을 만든다.
  · 명령어별: 출력 줄 수, 상태(정상 / 출력 없음 / 응답 없음 / 장비 오류 / 취소로 끊김)
  · MRS 가 보고서에 쓰는 값이 로그에 있는지: 수집 일시(date), 장비 이름, 시리얼, 모델, OS(NetApp Release)
  · 판정: '정상 수집' 또는 '확인 필요' + 이유
값은 로그에 적힌 그대로만 보여 주고, 없으면 '없음'으로 둔다 (MRS 사실만 기록 원칙과 같음).
"""
import os
import re

HEAD_RE = re.compile(r"^# \[(\d+)/(\d+)\] (.*)$")
SEP = "#" * 78
DEV_ERR_RE = re.compile(r"(^Error:|is not a recognized command|command not found|^Invalid |not found\.?$|Insufficient privileges)",
                        re.I | re.M)
TIMEOUT_MARK = "Ctrl+C 로 중지하고"
CANCEL_MARK = "사용자 취소로 이 명령어 출력이 중간에 끊겼습니다"

CMD_STATES = {"ok": "정상", "empty": "출력 없음", "timeout": "응답 없음", "error": "장비 오류", "cut": "취소로 끊김"}

# 보고서에 쓰는 값: (이름, 정규식) — 로그에 그대로 적힌 값을 첫 번째 것만
FACTS = (
    ("시리얼", re.compile(r"(?:System Serial Number|Serial Number)\s*[:=]\s*(\S+)", re.I)),
    ("모델", re.compile(r"(?:System Model|^\s*Model)\s*[:=]\s*(\S+)", re.I | re.M)),
    ("OS", re.compile(r"NetApp Release\s+([^\s:]+)")),
)
DATE_CMDS = ("cluster date show", "date")
DATE_RE = re.compile(r"(\d{1,2}/\d{1,2}/\d{4}|\d{4}-\d{2}-\d{2}|\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b.*\d{4})")


def _read(path):
    with open(path, encoding="utf-8-sig", errors="replace") as f:
        return f.read()


def parse(text):
    """{'head': {...}, 'tail': {...}, 'cmds': [{n, total, cmd, start, end, out, lines, state}]}  (start/end = 줄 번호, 0부터)"""
    lines = text.split("\n")
    head, tail, cmds = {}, {}, []
    i, n = 0, len(lines)
    # 머리글 (= 줄 두 개 사이)
    if n and lines[0].startswith("=" * 10):
        i = 1
        while i < n and not lines[i].startswith("=" * 10):
            k, _, v = lines[i].partition(":")
            if v:
                head[k.strip()] = v.strip()
            i += 1
    cur = None
    for j in range(i, n):
        ln = lines[j]
        m = HEAD_RE.match(ln)
        if m and j > 0 and lines[j - 1] == SEP:
            if cur:
                cur["end"] = j - 1
            cur = {"n": int(m.group(1)), "total": int(m.group(2)), "cmd": m.group(3), "start": j - 1}
            cmds.append(cur)
            continue
        if ln.startswith("=" * 10) and j + 1 < n and lines[j + 1].startswith(" 결과 :"):
            if cur:
                cur["end"] = j
                cur = None
            k = j + 1
            while k < n and not lines[k].startswith("=" * 10):
                key, _, v = lines[k].partition(":")
                if v:
                    tail[key.strip()] = v.strip()
                k += 1
            break
    if cur:
        cur["end"] = n
    for c in cmds:
        body = lines[c["start"]:c["end"]]
        # 구역 머리(### / # [..] / # 실행 시각 / ###) 와 명령 줄, 끝의 '# (소요 ..초)' 를 뺀 실제 출력
        out = body[4:]
        if out and out[0].rstrip().endswith(c["cmd"]):
            out = out[1:]
        out = [x for x in out if not x.startswith("# (소요 ")]
        text_out = "\n".join(out).strip("\n")
        c["out"] = text_out
        c["lines"] = len([x for x in out if x.strip() and not x.startswith("***")])
        if CANCEL_MARK in text_out:
            c["state"] = "cut"
        elif TIMEOUT_MARK in text_out:
            c["state"] = "timeout"
        elif c["lines"] == 0:
            c["state"] = "empty"
        elif DEV_ERR_RE.search(text_out) and c["lines"] <= 3:
            c["state"] = "error"
        else:
            c["state"] = "ok"
    return {"head": head, "tail": tail, "cmds": cmds, "lines": lines}


def summarize(path):
    """미리보기 요약. 돌려주는 값: dict (화면·시험에서 그대로 씀)."""
    p = parse(_read(path))
    cmds, head, tail = p["cmds"], p["head"], p["tail"]
    total = cmds[0]["total"] if cmds else int(re.sub(r"\D", "", head.get("명령어 수", "0")) or 0)
    count = {k: 0 for k in CMD_STATES}
    for c in cmds:
        count[c["state"]] += 1
    all_out = "\n".join(c["out"] for c in cmds)
    facts = {}
    for name, rx in FACTS:
        m = rx.search(all_out)
        facts[name] = m.group(1) if m else ""
    date = ""
    for c in cmds:
        if c["cmd"].strip() in DATE_CMDS and c["state"] == "ok":
            m = DATE_RE.search(c["out"])
            if m:
                date = next((x.strip() for x in c["out"].split("\n") if m.group(0) in x), m.group(0))[:80]
                break
    facts["수집 일시(date)"] = date
    facts["장비 이름"] = head.get("프롬프트 이름", "")
    result = tail.get("결과", "")
    problems = []
    if not tail:
        problems.append("로그 끝(결과 줄)이 없습니다 — 점검이 끝나기 전에 끊겼을 수 있습니다.")
    elif not result.startswith("완료"):
        problems.append(f"결과: {result}")
    if total and len(cmds) < total:
        problems.append(f"명령어 {total}개 중 {len(cmds)}개만 실행했습니다.")
    for k in ("timeout", "error", "empty", "cut"):
        if count[k]:
            problems.append(f"{CMD_STATES[k]} {count[k]}건")
    if head.get("※ 확인 필요"):
        problems.append(head["※ 확인 필요"])
    for k in ("수집 일시(date)", "시리얼"):
        if not facts.get(k):
            problems.append(f"{k} 값을 로그에서 찾지 못했습니다.")
    return {
        "ok": not problems,
        "verdict": "정상 수집" if not problems else "확인 필요",
        "problems": problems,
        "result": result,
        "run": tail.get("실행", f"{len(cmds)} / {total}"),
        "total": total,
        "done": len(cmds),
        "count": count,
        "facts": facts,
        "head": head,
        "cmds": [{k: c[k] for k in ("n", "cmd", "lines", "state", "start", "end")} for c in cmds],
        "text_lines": len(p["lines"]),
    }


def short(s):
    """목록 칸에 넣을 한 줄 요약."""
    if not s:
        return ""
    bad = ", ".join(f"{CMD_STATES[k]} {v}" for k, v in s["count"].items() if k != "ok" and v)
    return f"{s['verdict']} · 명령어 {s['count']['ok']}/{s['total']} 정상" + (f" · {bad}" if bad else "")


# ---------------------------------------------------------------- PC 폴더에서 등록한 파일 (2026-12-15)
def _blank(total, ok=0):
    return {k: 0 for k in CMD_STATES} | {"ok": ok}


def perf_text(s):
    """성능 아카이브 요약을 사람이 읽는 글로 (미리보기 오른쪽 칸)."""
    p = s.get("period") or {}
    out = [f"성능 아카이브: {s.get('archive', '')}",
           f"압축 안 파일 {s.get('files_total', 0)}개 (텍스트 {s.get('text_files', 0)}개, {s.get('bytes_total', 0):,} 바이트)",
           f"형식: {', '.join(s.get('formats') or []) or '-'}   기간: {p.get('from') or '-'} ~ {p.get('to') or '-'}   노드: {', '.join(s.get('nodes') or []) or '-'}",
           ""]
    if s.get("note"):
        out += ["※ " + s["note"], ""]
    if s.get("metrics"):
        out.append(f"{'그룹':<10} {'대상':<16} {'지표':<26} {'평균':>12} {'95%':>12} {'최대':>12} 단위")
        for m in s["metrics"]:
            f = (lambda v: "" if v is None else f"{v:,.2f}")
            out.append(f"{m['group']:<10} {m['object'][:16]:<16} {m['counter'][:26]:<26} {f(m['avg']):>12} {f(m['p95']):>12} {f(m['max']):>12} {m['unit']}")
    a = s.get("asup")
    if a:
        out += ["", f"AutoSupport 정보: {a.get('hostname', '')} · {a.get('model', '')} · 시리얼 {a.get('serial', '')} · 스페어 {a.get('spare')}"
                f" · 고장 디스크 {len(a.get('failed_disks') or [])}"]
    out += ["", "압축 안 파일 (앞 60개):"] + [f"  {f['path']}  ({f['size']:,} B, {f['kind']})" for f in s.get("files") or []]
    return "\n".join(out) + "\n"


def summarize_item(path, meta=None):
    """수집 로그면 summarize(), PC 에서 등록한 파일이면 종류별 요약 (같은 모양의 dict)."""
    meta = meta or {}
    kind = meta.get("kind")
    if kind not in ("asup", "perf", "text"):
        return summarize(path)
    problems, facts, cmds, text_lines = [], {}, [], 0
    if kind == "asup":
        H = meta.get("asup") or {}
        facts = {"장비 이름": H.get("hostname", ""), "시리얼": H.get("serial", ""), "모델": H.get("model", ""),
                 "OS": H.get("os", ""), "수집 일시(date)": meta.get("collected_at", ""), "제목": H.get("subject", "")}
        lines = _read(path).split("\n")
        text_lines = len(lines)
        for i, ln in enumerate(lines):
            m = re.match(r"^===== ASUP FILE: (.*) =====$", ln)
            if m:
                if cmds:
                    cmds[-1]["end"] = i
                cmds.append({"n": len(cmds) + 1, "cmd": m.group(1), "lines": 0, "state": "ok", "start": i, "end": len(lines)})
        for c in cmds:
            c["lines"] = max(0, c["end"] - c["start"] - 1)
        for k in ("시리얼", "장비 이름"):
            if not facts[k]:
                problems.append(f"AutoSupport 헤더에 {k}이(가) 없습니다.")
        if not facts["수집 일시(date)"]:
            problems.append("AutoSupport 생성 시각을 읽지 못했습니다.")
        result = f"묶은 파일 {len(cmds)}개"
    elif kind == "perf":
        s = meta.get("perf_summary") or {}
        p = s.get("period") or {}
        facts = {"기간": f"{p.get('from') or '-'} ~ {p.get('to') or '-'}", "노드": ", ".join(s.get("nodes") or []),
                 "압축 안 파일": f"{s.get('files_total', 0)}개", "성능 지표": f"{len(s.get('metrics') or [])}개",
                 "형식": ", ".join(s.get("formats") or [])}
        for i, m in enumerate(s.get("metrics") or [], 1):
            cmds.append({"n": i, "cmd": f"{m['object']}:{m['counter']}", "lines": m["n"], "state": "ok", "start": 0, "end": 0})
        if not s.get("metrics") and not s.get("asup"):
            problems.append(s.get("note") or "성능 지표를 찾지 못했습니다.")
        result = f"성능 지표 {len(s.get('metrics') or [])}개"
    else:
        txt = _read(path)
        lines = txt.split("\n")
        text_lines = len(lines)
        nonblank = sum(1 for x in lines if x.strip())
        facts = {"줄 수": f"{nonblank:,}", "크기": f"{os.path.getsize(path):,} B", "파일 시각": meta.get("file_mtime", "")}
        if not nonblank:
            problems.append("내용이 비어 있습니다.")
        m = re.search(r"NetApp Release\s+([^\s:]+)", txt)
        if m:
            facts["OS"] = m.group(1)
        result = "텍스트"
    n = len(cmds)
    return {"ok": not problems, "verdict": "정상 등록" if not problems else "확인 필요", "problems": problems,
            "result": result, "run": f"{n} / {n}", "total": n, "done": n, "count": _blank(n, n), "facts": facts,
            "head": {"고객/장비": f"{meta.get('customer', '')} / {meta.get('device', '')}", "NetApp 점검 로그": meta.get("kind_label", ""),
                     "컨트롤러": meta.get("file_name", "")},
            "cmds": cmds, "text_lines": text_lines, "kind": kind}


def short_item(s):
    if not s:
        return ""
    if s.get("kind") in ("perf", "asup"):
        return f"{s['verdict']} · {s['result']}"
    if s.get("kind") == "text":
        return f"{s['verdict']} · 텍스트 {s['facts'].get('줄 수', '')}줄"
    return short(s)
