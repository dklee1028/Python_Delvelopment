"""수집한 로그 미리보기 (2026-12-15, 사용자 지시: "제대로 수집이 됐는지 눈으로 확인할 수 있도록 미리보기").

로그 파일을 읽어 명령어별로 나누고, 수집이 제대로 됐는지 한눈에 볼 수 있는 요약을 만든다.
  · 명령어별: 출력 줄 수, 상태(정상 / 출력 없음 / 응답 없음 / 장비 오류 / 취소로 끊김)
  · MRS 가 보고서에 쓰는 값이 로그에 있는지: 수집 일시(date), 장비 이름, 시리얼, 모델, OS(NetApp Release)
  · 판정: '정상 수집' 또는 '확인 필요' + 이유
값은 로그에 적힌 그대로만 보여 주고, 없으면 '없음'으로 둔다 (MRS 사실만 기록 원칙과 같음).
"""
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
