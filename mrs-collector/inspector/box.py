"""수집기 보관함 (2026-12-15, 사용자 지시: 바탕화면·경로 선택 대신 수집기 안에 보관, 인터넷이 되면 자동 등록).

  box/pending/<파일>.log + <파일>.log.json   MRS 에 아직 안 올린 로그와 그 정보
  box/sent/...                               MRS 에 올린 로그 (지우지 않고 남김. [보관함]에서 열어 볼 수 있음)

정보(json): 고객·장비 이름과 MRS 번호(있으면), 모드·점검 종류, 수집 시각, 상태·마지막 오류, 올린 결과.
점검이 끝나 로그 파일이 닫힌 뒤에만 pending 에 정보 파일을 만든다 → 점검 중인 파일을 올리는 일이 없음.
"""
import datetime as _dt
import hashlib
import json
import os
import shutil

from .paths import box_dir

# MRS 올림 상태 (2026-12-15, 사용자 지시: "업로드 되었는지 안되었는지 진행중인지도 표시")
STATES = {"pending": "대기 (아직 안 올림)", "uploading": "올리는 중", "hold": "보류 (자동으로 안 올림)",
          "error": "실패 (올리지 못함)", "sent": "올림 완료", "dup": "올림 완료 (이미 MRS 에 있음)",
          "removed": "올렸으나 MRS 에서 지워짐", "same": "이미 올린 파일 (자동으로 안 올림)"}
STATE_COLORS = {"pending": "#8a5a00", "uploading": "#1a4fa0", "hold": "#666666", "error": "#b00020",
                "sent": "#1b7f1b", "dup": "#1b7f1b", "removed": "#a04000", "same": "#666666"}


def _now():
    return _dt.datetime.now().strftime("%Y-%m-%d %H:%M:%S")


def _write_json(path, data):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=2)
    os.replace(tmp, path)


def sha256(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def same_as(digest, skip=None):
    """내용(sha256)이 같은 파일이 보관함에 이미 있으면 (종류, 정보) — 올린 것(sent)이 먼저. 없으면 None."""
    for kind in ("sent", "pending"):
        for jp, m in items(kind):
            if jp != skip and m.get("sha256") == digest:
                return kind, m
    return None


def add(log_path, info, hold=False):
    """점검이 끝난 로그를 보관함에 등록. info: customer, customer_mrs_id, device, device_mrs_id, mode, level,
    collected_at, model, serial, nodes, controller.  돌려주는 값: 정보 파일 경로.
    2026-12-16 사용자 요청 "새로 올릴때는 처음 올리는 파일만 올리는 대상으로": 내용이 같은 파일을 이미 올렸거나 담아 두었으면
    자동으로 올리지 않음('이미 올린 파일'). 꼭 다시 올리려면 [보관함]에서 골라 [올리기]."""
    meta = dict(info)
    digest = sha256(log_path)
    twin = None if hold else same_as(digest)
    state = "hold" if hold else "same" if twin else "pending"
    err = "중간에 끊긴 로그라 자동으로 올리지 않습니다. 필요하면 [보관함]에서 [올리기]." if hold else ""
    if twin:
        k, m = twin
        err = (f"{m.get('sent_at', '')} 에 이미 올린 파일과 내용이 같아 자동으로 올리지 않습니다." if k == "sent" else
               "보관함에 같은 내용의 파일이 이미 있어 자동으로 올리지 않습니다.") + " 그래도 올리려면 골라서 [올리기]."
    meta.update({"file": os.path.basename(log_path), "size": os.path.getsize(log_path), "sha256": digest,
                 "saved_at": _now(), "state": state, "tries": 0, "result": None, "error": err})
    try:                                     # 미리보기 한 줄 요약 (목록에 표시)
        from . import preview
        sm = preview.summarize_item(log_path, meta)
        meta["check"], meta["check_ok"] = preview.short_item(sm), sm["ok"]
    except Exception as e:                   # 요약을 못 만들어도 보관은 함
        meta["check"], meta["check_ok"] = f"요약 못 함: {e}", False
    jp = log_path + ".json"
    _write_json(jp, meta)
    return jp


def items(kind="pending"):
    """[(정보 파일 경로, 정보)] 오래된 것부터."""
    d = box_dir(kind)
    out = []
    for name in sorted(os.listdir(d)):
        if not name.endswith(".json") or name.endswith(".tmp"):
            continue
        jp = os.path.join(d, name)
        try:
            with open(jp, encoding="utf-8") as f:
                meta = json.load(f)
        except (OSError, ValueError):
            continue
        if os.path.exists(jp[:-5]):
            out.append((jp, meta))
    out.sort(key=lambda x: x[1].get("saved_at", ""))
    return out


AUTO_SKIP = ("hold", "same")     # 자동으로 올리지 않는 상태 (골라서 [올리기]를 눌러야 올림)


def pending_count():
    """자동으로 올릴 것 (보류·이미 올린 파일 제외)."""
    return sum(1 for _, m in items("pending") if m.get("state") not in AUTO_SKIP)


def hold_count():
    return sum(1 for _, m in items("pending") if m.get("state") in AUTO_SKIP)


def counts():
    """상태별 건수 {'pending', 'uploading', 'hold'(이미 올린 파일 포함), 'error', 'sent'(올린 것 전체), 'removed'(그중 MRS 에서 지워진 것)}."""
    c = {k: 0 for k in ("pending", "uploading", "hold", "error", "sent", "removed")}
    for _, m in items("pending"):
        st = m.get("state", "pending")
        st = "hold" if st == "same" else st
        c[st if st in c else "pending"] += 1
    sent = items("sent")
    c["sent"] = len(sent)
    c["removed"] = sum(1 for _, m in sent if m.get("state") == "removed")
    return c


def mark_uploading(jp, meta):
    meta["state"] = "uploading"
    meta["error"] = ""
    meta["last_try"] = _now()
    _write_json(jp, meta)


def mark_waiting(jp, meta, msg=""):
    """올리다 인터넷이 끊기는 등으로 멈춤 → 다시 대기 (다음 바퀴에 또 올림)."""
    meta["state"] = "pending"
    meta["error"] = str(msg)[:500]
    _write_json(jp, meta)


def reset_uploading():
    """수집기를 끄는 중에 올리다 멈춘 것 → 대기로 (수집기 시작할 때)."""
    for jp, m in items("pending"):
        if m.get("state") == "uploading":
            mark_waiting(jp, m, "지난번에 올리다 멈춤 → 다시 올립니다.")


def release(jp, meta):
    """보류한 로그(이미 올린 파일 포함)를 올릴 것으로 — 사용자가 골라서 [올리기]."""
    meta["state"] = "pending"
    meta["error"] = ""
    _write_json(jp, meta)


def delete(jp):
    for p in (log_path(jp), jp):
        if os.path.exists(p):
            os.remove(p)


def log_path(jp):
    return jp[:-5]


def mark_error(jp, meta, msg):
    meta["state"] = "error"
    meta["error"] = str(msg)[:500]
    meta["tries"] = int(meta.get("tries", 0)) + 1
    meta["last_try"] = _now()
    _write_json(jp, meta)


def mark_sent(jp, meta, result):
    """올림 끝 → sent 폴더로 옮김 (같은 이름이 있으면 뒤에 번호)."""
    meta["state"] = "dup" if result.get("duplicate") else "sent"
    meta["error"] = ""
    meta["sent_at"] = _now()
    meta["result"] = {"customer": result.get("customer"), "equipment": result.get("equipment"),
                      "log_id": (result.get("log") or {}).get("id"), "duplicate": bool(result.get("duplicate")),
                      "perf_id": (result.get("perf") or {}).get("id"),
                      "perf_status": (result.get("perf") or {}).get("status_label") or (result.get("perf") or {}).get("status"),
                      "warnings": result.get("warnings") or []}
    src = log_path(jp)
    dst_dir = box_dir("sent")
    base = os.path.basename(src)
    dst = os.path.join(dst_dir, base)
    k = 1
    while os.path.exists(dst):
        k += 1
        stem, ext = os.path.splitext(base)
        dst = os.path.join(dst_dir, f"{stem}_{k}{ext}")
    shutil.move(src, dst)
    _write_json(dst + ".json", meta)
    os.remove(jp)
    return dst


def remap(old_customer, new_customer=None, customer_mrs_id=None, device=None, device_mrs_id=None):
    """고객·장비가 MRS 에 등록되어 번호가 생기면, 아직 안 올린 같은 고객·장비 로그에도 그 번호를 적어 둠."""
    for jp, meta in items("pending"):
        if meta.get("customer") != old_customer:
            continue
        if customer_mrs_id:
            meta["customer_mrs_id"] = customer_mrs_id
        if new_customer:
            meta["customer"] = new_customer
        if device and device_mrs_id and meta.get("device") == device:
            meta["device_mrs_id"] = device_mrs_id
        _write_json(jp, meta)


def mark_hold(jp, meta, msg):
    """자동으로 올리지 않고 보류 (중간에 끊긴 로그, MRS 에서 지운 고객·장비 등). [올리기]를 누르면 다시 올림."""
    meta["state"] = "hold"
    meta["error"] = str(msg)[:500]
    meta["last_try"] = _now()
    _write_json(jp, meta)


def sent_ids():
    """올린 것들의 MRS 번호 (로그 번호들, 성능 아카이브 번호들) — MRS 에 아직 있는지 확인할 때."""
    logs, perf = set(), set()
    for _, m in items("sent"):
        r = m.get("result") or {}
        if r.get("perf_id"):
            perf.add(int(r["perf_id"]))
        elif r.get("log_id"):
            logs.add(int(r["log_id"]))
    return sorted(logs), sorted(perf)


def mark_server(present, checked_logs, checked_perf):
    """MRS 확인 결과 반영 (2026-12-16 사용자 요청: "로그파일 올린것은 추가로 없다고 또 올리지 말고 MRS에서 지웠을수도 있으니 확인하여
    서버에 없으면 올렸으나 서버에는 지워짐을 알아 볼수있게"). 지워졌으면 상태만 '올렸으나 MRS 에서 지워짐'으로 바꾸고 다시 올리지 않음.
    present: {"logs": {번호}, "perf": {번호}}.  돌려주는 값: 이번에 새로 지워짐으로 바뀐 건수."""
    cl, cp = set(checked_logs), set(checked_perf)
    n = 0
    for jp, m in items("sent"):
        r = m.get("result") or {}
        pid, lid = r.get("perf_id"), r.get("log_id")
        if pid:
            if int(pid) not in cp:
                continue
            here = int(pid) in present["perf"]
        elif lid:
            if int(lid) not in cl:
                continue
            here = int(lid) in present["logs"]
        else:
            continue
        m["server_checked_at"] = _now()
        if not here and m.get("state") != "removed":
            m["state_before"] = m.get("state")
            m["state"] = "removed"
            m["removed_seen_at"] = _now()
            n += 1
        elif here and m.get("state") == "removed":       # (예: MRS 에서 되살림) → 원래 상태로
            m["state"] = m.pop("state_before", None) or "sent"
            m.pop("removed_seen_at", None)
        _write_json(jp, m)
    return n


def reupload(jp, meta):
    """올린 로그를 사용자가 골라 다시 올림 (MRS 에서 지워진 것 등) → 보관함 '대기'로 되돌림. 돌려주는 값: 새 정보 파일 경로."""
    src = log_path(jp)
    dst = os.path.join(box_dir("pending"), os.path.basename(src))
    k = 1
    while os.path.exists(dst) or os.path.exists(dst + ".json"):
        k += 1
        stem, ext = os.path.splitext(os.path.basename(src))
        dst = os.path.join(box_dir("pending"), f"{stem}_{k}{ext}")
    prev = {"sent_at": meta.get("sent_at"), "state": meta.get("state"), "result": meta.get("result")}
    meta = dict(meta)
    for key in ("sent_at", "result", "state_before", "removed_seen_at", "server_checked_at"):
        meta.pop(key, None)
    meta.update({"state": "pending", "error": "", "tries": 0, "reupload_of": prev, "reupload_at": _now()})
    shutil.move(src, dst)
    _write_json(dst + ".json", meta)
    os.remove(jp)
    return dst + ".json"


def hold_gone(gone_c, gone_e):
    """MRS 에서 지운(파기·사용 안 함 포함) 고객·장비로 갈 로그를 보류로 돌림 (2026-12-16). 돌려주는 값: 보류로 돌린 건수.
    gone_c, gone_e: {MRS 번호(문자열): 까닭}."""
    n = 0
    for jp, meta in items("pending"):
        if meta.get("state") in ("uploading", "hold", "same"):
            continue
        why = gone_c.get(str(meta.get("customer_mrs_id") or "")) or gone_e.get(str(meta.get("device_mrs_id") or ""))
        if why:
            mark_hold(jp, meta, f"{why} → [올릴 곳 바꾸기]로 다른 고객·장비를 골라 주세요.")
            n += 1
    return n


def retarget(jp, meta, customer, customer_mrs_id, device, device_mrs_id, extra=None):
    """아직 안 올린 로그를 올릴 고객·장비를 바꿈 (MRS 에서 지운 장비로 가던 로그 등). 바꾼 뒤 '대기'로."""
    meta.update({"customer": customer, "customer_mrs_id": customer_mrs_id or None,
                 "device": device, "device_mrs_id": device_mrs_id if customer_mrs_id else None})
    meta.update(extra or {})
    meta["state"] = "pending"
    meta["error"] = ""
    meta["tries"] = 0
    _write_json(jp, meta)
