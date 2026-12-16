"""MRS 자동 올리기 한 바퀴 (화면 없이도 돌도록 따로 둠 → 시험에서 그대로 씀).

순서: MRS 확인(collect/me) → 필요하면 고객·장비·명령어 목록 받기 → 보관함 '올릴 것'을 오래된 것부터 한 개씩 올림.
  · 인터넷·MRS 에 닿지 않으면(Offline) 바로 멈추고 다음 바퀴에 다시 (파일은 그대로 pending)
  · 열쇠가 끊겼으면(401) 멈춤 → 화면이 'MRS 로그인 필요' 표시
  · MRS 에서 지운 고객·장비(410)면 그 로그만 '보류'로 두고 다음 로그로 (새로 만들지 않음, 2026-12-16)
  · 그 밖의 거절은 그 로그만 '올리지 못함'으로 두고 다음 로그로
  · 예전에 올린 것이 MRS 에서 지워졌는지 목록 받을 때 확인 → '올렸으나 MRS 에서 지워짐'으로 표시만 하고 다시 올리지 않음 (2026-12-16)
  · 자동으로 올리는 것은 처음 올리는 파일만 (이미 올린 것과 내용이 같은 파일은 '이미 올린 파일'로 두고 골라서 [올리기])
  · 올리기 직전에 그 로그를 '올리는 중'으로 적어 둠 → 화면 목록에 진행 상태가 보임. 끊기면 다시 '대기'
put(kind, data) 로 알림: online, catalog, server_check, uploading, sent, item_error, offline, auth, error, done, end
"""
from . import box
from .mrs import MrsError, Offline


def run(cli, put, want_catalog=True, only=None, manual=False, known=None, uploads=True):
    try:
        put("online", cli.me())
        if want_catalog:
            cat = cli.catalog(*known) if known else cli.catalog()
            if cat.get("gone"):              # 화면이 목록을 맞추기 전에 올리지 않도록 여기서 먼저 보류
                g = cat["gone"]
                box.hold_gone({str(k): v for k, v in (g.get("customers") or {}).items()},
                              {str(k): v for k, v in (g.get("equipment") or {}).items()})
            put("catalog", cat)
            check_server(cli, put)
        for jp, meta in (box.items("pending") if uploads else []):   # uploads=False: [고객사 동기화] (목록만)
            if only and jp != only:
                continue
            if meta.get("state") in box.AUTO_SKIP and jp != only:   # 보류·이미 올린 파일: 골라서 [올리기]만
                continue
            box.mark_uploading(jp, meta)
            put("uploading", meta)
            try:
                if meta.get("upload") == "perf":       # 성능 아카이브: 원본 나눠 올리기 + PC 에서 만든 요약
                    res = cli.sync_perf(box.log_path(jp), meta, meta.get("perf_summary"))
                else:
                    res = cli.sync(box.log_path(jp), meta)
            except Offline as e:
                box.mark_waiting(jp, meta, f"인터넷이 끊겨 멈춤: {e}")
                raise
            except MrsError as e:
                if e.status == 401:
                    box.mark_waiting(jp, meta, "MRS 로그인이 필요합니다.")
                    raise
                if e.status == 410:
                    box.mark_hold(jp, meta, str(e))
                    put("item_error", (meta, str(e)))
                    continue
                box.mark_error(jp, meta, e)
                put("item_error", (meta, str(e)))
                continue
            except Exception as e:
                box.mark_error(jp, meta, f"{type(e).__name__}: {e}")
                raise
            box.mark_sent(jp, meta, res)
            put("sent", (meta, res))
        put("done", manual)
    except Offline as e:
        put("offline", str(e))
    except MrsError as e:
        put("auth" if e.status in (401, 403) else "error", str(e))
    except Exception as e:          # 예상 못 한 오류도 자동 올리기를 멈추지 않게
        put("error", f"{type(e).__name__}: {e}")
    finally:
        put("end", None)


def check_server(cli, put):
    """올린 로그·성능 아카이브가 MRS 에 아직 있는지 확인 (지워진 것은 표시만, 다시 올리지 않음). 예전 MRS 면 건너뜀."""
    logs, perf = box.sent_ids()
    if not logs and not perf:
        return
    logs, perf = logs[-3000:], perf[-3000:]
    try:
        have = cli.exists(logs, perf)
    except (Offline, MrsError):
        raise
    except Exception as e:                   # 확인이 안 돼도 올리기는 계속
        put("server_check", {"error": f"{type(e).__name__}: {e}"})
        return
    if have is None:
        put("server_check", {"unsupported": True})
        return
    n = box.mark_server(have, logs, perf)
    put("server_check", {"new_removed": n, "removed": box.counts()["removed"]})
