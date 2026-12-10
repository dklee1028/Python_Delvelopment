<?php
/* 지원 건 · 벤더 케이스 (v32, v34 에서 분류를 넓힘) — 작업 일지의 2·3단계
   사용자 결정(이동구 2026-12-09): 건은 엔지니어가 직접 닫음 / 벤더는 NetApp만 / 멈춘 케이스 기준 7일
   사용자 결정(이동구 2026-12-10): 장애지원뿐 아니라 작업지원·원격지원·부품교체·메일대응 기록도 건으로 처리. 기타만 한 줄 기록으로 끝남
   기타가 아닌 기록을 저장하면 지원 건이 '진행 중'으로 생기고, 조치·연락·벤더 케이스 진행을 같은 건에 덧붙여 '완료'로 닫습니다.
   건의 분류(mrs_incident.kind)는 건을 시작한 기록의 분류입니다. v33 까지 만든 건은 모두 장애지원(fault)입니다.
   보고서(mrs_report)·점검 이력 대장은 건드리지 않습니다. */
const INC_STATUS = ['open' => '진행 중', 'done' => '완료'];
const INC_KINDS = ['fault', 'work', 'remote', 'part', 'mail', 'regular', 'special']; // 건으로 처리하는 분류. 기타(etc)는 저장하면 끝나는 한 줄 기록
/* 점검 분류 (v37, 사용자 지시 2026-12-10 "작업일지와 점검·보고서를 물 흐르듯 연계"): 정기점검·특별점검 건은 [점검 시작]에서 점검 건(보고서)과 함께 생기고,
   보고서를 최종 확정하면 자동으로 완료됩니다. '미해결 장애 및 작업'에는 넣지 않습니다(점검이 밀린 것은 대시보드의 점검 예정에서 봄). */
const INC_INSPECT = ['regular', 'special'];
function inc_is_inspect($kind) { return in_array((string)$kind, INC_INSPECT, true); }
const INC_NOT_INSPECT = "i.kind NOT IN ('regular','special')";
function inc_tracked($kind) { return in_array((string)$kind, INC_KINDS, true); }
function inc_kindv($v) { return inc_tracked($v) ? (string)$v : 'fault'; }
const CASE_STATUS = ['open' => '열림', 'vendor' => '벤더 대기', 'customer' => '고객 대기', 'part' => '부품 대기', 'solved' => '해결', 'closed' => '종료'];
const CASE_WAIT = ['open', 'vendor', 'customer', 'part']; // 멈췄는지 보는 상태
const CASE_PRIO = ['P1', 'P2', 'P3', 'P4'];
const CASE_VENDOR = 'NetApp';
const CASE_STALE_DAYS = 7;
/* 미해결 장애 및 작업 (사용자 지시 2026-12-10): 접수한 지 1개월이 지나도 완료하지 않은 지원 건. 기타는 건이 아니라 대상이 아님
   진행 없음 = 사람이 적은 진행 기록이 INC_IDLE_DAYS 일 넘게 없는 건 (14일은 내가 정한 값) */
const INC_OVERDUE = '-1 month';
const INC_IDLE_DAYS = 14;
function inc_overdue_cut($now = null) { return date('Y-m-d H:i:s', strtotime(INC_OVERDUE, $now ? strtotime($now) : time())); }
function inc_is_overdue($i, $now = null) { return ($i['status'] ?? '') === 'open' && !inc_is_inspect($i['kind'] ?? '') && (string)($i['opened_at'] ?? '') !== '' && (string)$i['opened_at'] <= inc_overdue_cut($now); }
/* 의견 (v35, 사용자 지시 2026-12-10 "해당건에 대한 의견을 달 수 있도록"): 진행 기록(한 일)과 따로, 건을 어떻게 풀지에 대한 말. 누가 언제 썼는지 남음. 통계·기간 보고의 기록 수에는 들어가지 않음 */
function inc_note_out($n) { return ['id' => (int)$n['id'], 'incident_id' => (int)$n['incident_id'], 'body' => (string)$n['body'], 'created_by' => (int)$n['created_by'], 'created_name' => (string)$n['created_name'], 'created_at' => substr((string)$n['created_at'], 0, 16)]; }
/* 읽지 않은 의견 (v36, 사용자 지시 2026-12-10 "읽지 않은 의견이 있음 표시"): 사람마다 건별로 어디까지 읽었는지(마지막으로 본 의견 번호)를 기억.
   새 의견 = 그 번호보다 뒤에 달렸고 내가 쓰지 않은 의견. 의견 칸을 펼치거나 내가 의견을 달면 읽은 것으로 침 */
function inc_seen_map($ids, $uid) {
    $m = []; if (!$ids || !$uid || !has_table('mrs_incident_seen')) return $m;
    foreach (all("SELECT incident_id, last_note_id FROM mrs_incident_seen WHERE user_id=? AND incident_id IN (" . implode(',', array_map('intval', $ids)) . ")", [(int)$uid]) as $r) $m[(int)$r['incident_id']] = max($m[(int)$r['incident_id']] ?? 0, (int)$r['last_note_id']);
    return $m;
}
function inc_note_is_new($n, $uid, $last) { return $uid > 0 && (int)$n['created_by'] !== (int)$uid && (int)$n['id'] > (int)$last; }
function inc_seen_set($id, $uid) {
    if (!$uid || !has_table('mrs_incident_seen')) return 0;
    $mx = (int)val("SELECT MAX(id) FROM mrs_incident_note WHERE incident_id=?", [(int)$id]);
    $r = one("SELECT id FROM mrs_incident_seen WHERE incident_id=? AND user_id=?", [(int)$id, (int)$uid]);
    if ($r) q("UPDATE mrs_incident_seen SET last_note_id=?, seen_at=? WHERE incident_id=? AND user_id=?", [$mx, now(), (int)$id, (int)$uid]);
    else ins('mrs_incident_seen', ['incident_id' => (int)$id, 'user_id' => (int)$uid, 'last_note_id' => $mx, 'seen_at' => now()]);
    return $mx;
}
function inc_notes($id, $uid = 0) {
    if (!has_table('mrs_incident_note')) return [];
    $last = inc_seen_map([(int)$id], $uid)[(int)$id] ?? 0;
    return array_map(function ($n) use ($uid, $last) { return inc_note_out($n) + ['is_new' => inc_note_is_new($n, $uid, $last)]; }, all("SELECT * FROM mrs_incident_note WHERE incident_id=? ORDER BY created_at DESC, id DESC LIMIT 200", [(int)$id]));
}
function inc_notes_map($ids, $uid = 0) {
    $m = []; if (!$ids || !has_table('mrs_incident_note')) return $m; $seen = inc_seen_map($ids, $uid);
    foreach (all("SELECT * FROM mrs_incident_note WHERE incident_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY created_at DESC, id DESC") as $n) $m[(int)$n['incident_id']][] = inc_note_out($n) + ['is_new' => inc_note_is_new($n, $uid, $seen[(int)$n['incident_id']] ?? 0)];
    return $m;
}
/* 건마다 의견 수와 새 의견 수: [건 번호 => ['n' => 전체, 'new' => 새 의견]] */
function inc_note_counts($ids, $uid) {
    $m = []; if (!$ids || !has_table('mrs_incident_note')) return $m; $seen = inc_seen_map($ids, $uid);
    foreach (all("SELECT id, incident_id, created_by FROM mrs_incident_note WHERE incident_id IN (" . implode(',', array_map('intval', $ids)) . ")") as $n) {
        $k = (int)$n['incident_id']; $m[$k] = $m[$k] ?? ['n' => 0, 'new' => 0]; $m[$k]['n']++; if (inc_note_is_new($n, $uid, $seen[$k] ?? 0)) $m[$k]['new']++;
    }
    return $m;
}
/* 내가 읽지 않은 의견이 있는 건 번호와 그 수 (진행 중·완료 모두): [건 번호 => 새 의견 수] */
function inc_unread_map($uid) {
    $m = []; if (!$uid || !has_table('mrs_incident_note')) return $m;
    $j = has_table('mrs_incident_seen') ? " LEFT JOIN mrs_incident_seen s ON s.incident_id=n.incident_id AND s.user_id=" . (int)$uid : '';
    foreach (all("SELECT n.incident_id, COUNT(*) c FROM mrs_incident_note n JOIN mrs_incident i ON i.id=n.incident_id$j WHERE n.created_by<>?" . ($j ? " AND (s.last_note_id IS NULL OR n.id>s.last_note_id)" : '') . " GROUP BY n.incident_id", [(int)$uid]) as $r) $m[(int)$r['incident_id']] = (int)$r['c'];
    return $m;
}
function inc_days($from, $now = null) { $a = strtotime((string)$from); $b = $now ? strtotime($now) : time(); return $a && $b >= $a ? intdiv($b - $a, 86400) : null; }

/* 걸린 시간 글자: 초 → '2일 3시간' / '4시간 10분' / '35분'. 음수·모름은 빈칸 */
function inc_span_text($sec) {
    if ($sec === null || $sec < 0) return '';
    $d = intdiv($sec, 86400); $h = intdiv($sec % 86400, 3600); $m = intdiv($sec % 3600, 60);
    if ($d) return $h ? "{$d}일 {$h}시간" : "{$d}일";
    if ($h) return $m ? "{$h}시간 {$m}분" : "{$h}시간";
    return "{$m}분";
}
function inc_span($from, $to) { $a = strtotime((string)$from); $b = strtotime((string)$to); return $a && $b && $b >= $a ? $b - $a : null; }
/* 멈춘 케이스인가: 대기 상태가 기준 일수(기본 7일) 넘게 그대로이거나, 다음 확인일이 지났을 때. 이유 글자를 돌려주고 아니면 빈칸 */
function case_stale($c, $today = null, $days = CASE_STALE_DAYS) {
    if (!in_array($c['status'] ?? '', CASE_WAIT, true)) return '';
    $today = $today ?: date('Y-m-d');
    $nc = wl_date($c['next_check'] ?? '');
    if ($nc !== '' && $nc < $today) return "확인일 지남 ($nc)";
    $sa = substr((string)($c['status_at'] ?? ''), 0, 10);
    if (wl_date($sa) !== '') { $n = (int)floor((strtotime($today) - strtotime($sa)) / 86400); if ($n > $days) return "{$n}일째 그대로"; }
    return '';
}
/* 지원 건 제목: 내용의 첫 줄, 100자까지 */
function inc_title_from($body) { $l = trim((string)strtok(str_replace("\r", '', (string)$body), "\n")); return mb_substr($l, 0, 100); }
function stale_days() { $n = (int)get_setting('wl_stale_days', CASE_STALE_DAYS); return $n >= 1 && $n <= 90 ? $n : CASE_STALE_DAYS; }

/* 거르기: 그 사이트의 지원 건. 값은 같은 사이트 번호 세 번 (기록의 wl_site_where 와 같은 뜻) */
function inc_site_where($alias = 'i') {
    return "($alias.site_id=? OR EXISTS (SELECT 1 FROM mrs_equipment q1 WHERE q1.id=$alias.equipment_id AND q1.site_id=?) OR " . (wl_eq_has('mrs_incident_equipment') ? "EXISTS (SELECT 1 FROM mrs_incident_equipment x1 JOIN mrs_equipment q2 ON q2.id=x1.equipment_id WHERE x1.incident_id=$alias.id AND q2.site_id=?)" : "0=?") . ")";
}
const INC_FROM = " FROM mrs_incident i JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_site s ON s.id=i.site_id LEFT JOIN mrs_equipment e ON e.id=i.equipment_id";
const INC_COLS = "i.*, c.name customer_name, s.name site_name, e.name equipment_name, e.model equipment_model, e.serial equipment_serial, e.os_version equipment_os, e.installed_at equipment_installed";
function case_out($c) {
    $st = case_stale($c, null, stale_days());
    return ['id' => (int)$c['id'], 'incident_id' => (int)$c['incident_id'], 'vendor' => $c['vendor'], 'case_no' => $c['case_no'], 'priority' => (string)$c['priority'], 'status' => $c['status'], 'status_label' => CASE_STATUS[$c['status']] ?? $c['status'],
        'opened_at' => (string)$c['opened_at'], 'closed_at' => substr((string)($c['closed_at'] ?? ''), 0, 16), 'status_at' => substr((string)($c['status_at'] ?? ''), 0, 16), 'next_check' => (string)($c['next_check'] ?? ''),
        'rma_no' => (string)($c['rma_no'] ?? ''), 'tracking_no' => (string)($c['tracking_no'] ?? ''), 'cause' => (string)($c['cause'] ?? ''), 'action' => (string)($c['action'] ?? ''), 'parts' => (string)($c['parts'] ?? ''),
        'equipment_id' => !empty($c['equipment_id']) ? (int)$c['equipment_id'] : null,
        'stale' => $st !== '', 'stale_why' => $st, 'days' => ($sp = inc_span($c['opened_at'] . ' 00:00:00', ($c['closed_at'] ?? '') ?: now())) === null ? null : intdiv($sp, 86400)];
}
function inc_out($i, $cases = null) {
    $open = $i['status'] === 'open'; $sp = inc_span($i['opened_at'], $open ? now() : $i['closed_at']);
    $kd = inc_kindv($i['kind'] ?? 'fault');
    $o = ['id' => (int)$i['id'], 'title' => (string)$i['title'], 'kind' => $kd, 'kind_label' => WL_KINDS[$kd], 'status' => $i['status'], 'status_label' => INC_STATUS[$i['status']] ?? $i['status'],
        'customer_id' => (int)$i['customer_id'], 'customer_name' => (string)$i['customer_name'], 'site_id' => $i['site_id'] ? (int)$i['site_id'] : null, 'site_name' => (string)($i['site_name'] ?? ''),
        'equipment_id' => $i['equipment_id'] ? (int)$i['equipment_id'] : null, 'equipment_name' => (string)($i['equipment_name'] ?? ''), 'equipment_model' => (string)($i['equipment_model'] ?? ''),
        'equipment_serial' => (string)($i['equipment_serial'] ?? ''), 'equipment_os' => (string)($i['equipment_os'] ?? ''), 'equipment_installed' => (string)($i['equipment_installed'] ?? ''),
        'opened_at' => substr((string)$i['opened_at'], 0, 16), 'closed_at' => substr((string)($i['closed_at'] ?? ''), 0, 16), 'span_sec' => $sp, 'span' => inc_span_text($sp),
        'owner_id' => (int)$i['owner_id'], 'owner_name' => (string)$i['owner_name'], 'cause' => (string)($i['cause'] ?? ''), 'action' => (string)($i['action'] ?? ''),
        'overdue' => inc_is_overdue($i), 'days' => $open ? inc_days($i['opened_at']) : null];
    if ($cases !== null) $o['cases'] = array_map('case_out', $cases);
    return $o + wl_eq_fields(inc_eq_of((int)$i['id']), $o);
}
/* 건의 장비 (v38: 여러 대). 목록을 그릴 때는 inc_eq_prime 으로 한 번에 읽어 둠 */
function inc_eq_cache($set = null, $drop = null) { static $c = []; if ($set !== null) $c = $set + $c; if ($drop !== null) unset($c[$drop]); return $c; }
function inc_eq_prime($ids) { $ids = array_values(array_unique(array_map('intval', $ids))); if (!$ids) return; inc_eq_cache(wl_eq_map('mrs_incident_equipment', 'incident_id', $ids) + array_fill_keys($ids, [])); }
function inc_eq_of($iid) { $c = inc_eq_cache(); if (!array_key_exists($iid, $c)) { inc_eq_prime([$iid]); $c = inc_eq_cache(); } return $c[$iid] ?? []; }
/* 건의 장비를 통째로 정함. 대표 장비(equipment_id)는 첫 장비, 사이트는 모두 같은 사이트일 때만 따라감 */
function inc_eq_put($iid, $ids, $touchSite = false) {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    wl_eq_set('mrs_incident_equipment', 'incident_id', $iid, $ids); inc_eq_cache(null, (int)$iid);
    $d = ['equipment_id' => $ids ? $ids[0] : null, 'updated_at' => now()];
    if ($touchSite && $ids) { $st = array_values(array_unique(array_map('intval', array_column(all("SELECT site_id FROM mrs_equipment WHERE id IN (" . implode(',', $ids) . ")"), 'site_id')))); if (count($st) === 1 && $st[0]) $d['site_id'] = $st[0]; }
    upd('mrs_incident', $d, $iid);
}
/* 덧붙인 기록이 건에 없던 장비를 골랐으면 건의 장비에 더함 (빼지는 않음) */
function inc_eq_add($iid, $ids) {
    if (!$ids || !wl_eq_has('mrs_incident_equipment')) return;
    $i = one("SELECT id, equipment_id FROM mrs_incident WHERE id=?", [(int)$iid]); if (!$i) return;
    $have = array_column(inc_eq_of((int)$iid), 'id'); if (!$have && $i['equipment_id']) $have = [(int)$i['equipment_id']];
    $new = array_values(array_diff(array_map('intval', $ids), $have)); if (!$new) return;
    inc_eq_put($iid, array_merge($have, $new));
}
function inc_get($id) { $r = one("SELECT " . INC_COLS . INC_FROM . " WHERE i.id=?", [(int)$id]); if (!$r) fail('지원 건을 찾을 수 없습니다.', 404); return $r; }
function case_get($id) { $r = one("SELECT * FROM mrs_vendor_case WHERE id=?", [(int)$id]); if (!$r) fail('벤더 케이스를 찾을 수 없습니다.', 404); return $r; }
function inc_cases($id) { return all("SELECT * FROM mrs_vendor_case WHERE incident_id=? ORDER BY id", [(int)$id]); }
/* 여러 지원 건의 케이스를 한 번에 (목록용) */
function inc_cases_map($ids) {
    $m = []; if (!$ids) return $m;
    inc_eq_prime($ids); // 목록을 그릴 때 건의 장비도 한 번에 읽어 둠 (v38)
    foreach (all("SELECT * FROM mrs_vendor_case WHERE incident_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY id") as $c) $m[(int)$c['incident_id']][] = $c;
    return $m;
}
/* 기타가 아닌 기록을 저장할 때: 붙일 지원 건이 없으면 새로 만듦. 건의 분류 = 이 기록의 분류 */
function inc_create_from($d, $me, $eids = null) {
    $iid = (int)ins('mrs_incident', ['customer_id' => $d['customer_id'], 'site_id' => $d['site_id'], 'equipment_id' => $d['equipment_id'], 'title' => inc_title_from($d['body']), 'kind' => inc_kindv($d['kind']), 'status' => 'open', 'opened_at' => $d['work_at'],
        'owner_id' => $me['id'], 'owner_name' => s($me['full_name'] ?: $me['username'], 100), 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
    wl_eq_set('mrs_incident_equipment', 'incident_id', $iid, $eids ?? ($d['equipment_id'] ? [(int)$d['equipment_id']] : []));
    return $iid;
}
/* 기록의 지원 건·케이스 연결 확인: 같은 고객의 것이어야 함. [incident_id, case_id] */
function inc_link_input($in, $cid) {
    $iid = (int)($in['incident_id'] ?? 0) ?: null; $kid = (int)($in['case_id'] ?? 0) ?: null;
    if ($kid) { $k = one("SELECT incident_id FROM mrs_vendor_case WHERE id=?", [$kid]); if (!$k) fail('벤더 케이스를 찾을 수 없습니다.'); $iid = (int)$k['incident_id']; }
    if ($iid && !one("SELECT id FROM mrs_incident WHERE id=? AND customer_id=?", [$iid, (int)$cid])) fail('이 고객의 지원 건이 아닙니다.');
    return [$iid, $kid];
}
/* ---------- 지원 건과 문서(점검 건·보고서) 잇기 (v37, 사용자 지시 2026-12-10) ----------
   mrs_report.incident_id = 이 문서가 붙은 지원 건. 건 하나에 문서 여러 개(작업계획서, 점검 보고서 …)가 붙을 수 있습니다.
   건에서 문서의 내용을 바꾸는 길은 없습니다. 잠긴(최종 확정·발송·서명) 보고서는 여기서 읽기만 합니다. */
const INC_DOC_SUBTYPE = ['part' => 'disk', 'fault' => 'incident']; // 건 분류 → [작업계획서 만들기]의 작업 종류 기본값 (그 밖은 엔지니어가 고름)
function inc_doc_out($r) {
    $wp = $r['report_type'] === 'workplan';
    return ['id' => (int)$r['id'], 'report_no' => report_no_disp($r), 'title' => (string)$r['title'], 'report_type' => (string)$r['report_type'],
        'type_label' => $wp ? work_doc_label($r) : (REPORT_TYPES[$r['report_type']] ?? (string)$r['report_type']), 'doc_mode' => (string)($r['doc_mode'] ?? ''),
        'status' => (string)$r['status'], 'status_label' => STATUS_KO[$r['status']] ?? (string)$r['status'], 'locked' => in_array($r['status'], ['completed', 'sent'], true) || ($r['sign_status'] ?? '') === 'done',
        'created_at' => substr((string)$r['created_at'], 0, 16), 'equipment_count' => (int)val("SELECT COUNT(*) FROM mrs_report_equipment WHERE report_id=?", [(int)$r['id']])];
}
function inc_has_doc_col() { static $h = null; return $h ??= has_table('mrs_report') && in_array('incident_id', table_columns('mrs_report'), true); }
function inc_docs($iid) { return inc_has_doc_col() ? array_map('inc_doc_out', all("SELECT * FROM mrs_report WHERE incident_id=? ORDER BY id", [(int)$iid])) : []; }
function inc_doc_count($iid) { return inc_has_doc_col() ? (int)val("SELECT COUNT(*) FROM mrs_report WHERE incident_id=?", [(int)$iid]) : 0; }
/* 보고서 화면에 보일 '연결된 지원 건' (없으면 null) */
function inc_for_report($r) {
    $iid = (int)($r['incident_id'] ?? 0); if (!$iid || !has_table('mrs_incident')) return null;
    $i = one("SELECT " . INC_COLS . INC_FROM . " WHERE i.id=?", [$iid]); if (!$i) return null;
    $o = inc_out($i);
    return ['id' => $o['id'], 'title' => $o['title'], 'kind' => $o['kind'], 'kind_label' => $o['kind_label'], 'status' => $o['status'], 'status_label' => $o['status_label'], 'opened_at' => $o['opened_at'], 'owner_name' => $o['owner_name'],
        'log_n' => (int)val("SELECT COUNT(*) FROM mrs_worklog WHERE incident_id=? AND is_auto=0", [$iid])];
}
/* 건에 시스템 줄 남기기 (조회·통계 건수에는 안 들어감). 일시는 분 단위로 맞춤: 화면에서 적는 기록이 분 단위라, 같은 분에 이어 적은 줄이 이 줄 위로 오게 */
function inc_auto_line($i, $kind, $body, $me) {
    ins('mrs_worklog', ['customer_id' => (int)$i['customer_id'], 'site_id' => $i['site_id'] ?: null, 'equipment_id' => $i['equipment_id'] ?: null, 'kind' => inc_kindv($kind), 'body' => s($body, 5000), 'work_at' => date('Y-m-d H:i:00'), 'incident_id' => (int)$i['id'], 'is_auto' => 1,
        'created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
}
/* 점검 건(문서)을 새로 만들었을 때: 건 화면에서 왔으면 그 건에 붙이고, [점검 시작]에서 바로 만든 정기·특별점검이면 지원 건을 함께 만듭니다.
   작업계획서를 건 없이 만들면 지금처럼 건 없이 남습니다. 돌려주는 값 = 붙은 지원 건 번호 (없으면 null) */
function inc_link_new_report($r, $in, $me) {
    if (!has_table('mrs_incident') || !inc_has_doc_col()) return null;
    $eq = report_eq_links($r['id']); $names = implode(', ', array_column($eq, 'name')); $no = report_no_disp($r);
    $label = $r['report_type'] === 'workplan' ? work_doc_label($r) : (REPORT_TYPES[$r['report_type']] ?? '문서');
    $iid = (int)($in['incident_id'] ?? 0);
    if ($iid) {
        $i = one("SELECT * FROM mrs_incident WHERE id=? AND customer_id=?", [$iid, (int)$r['customer_id']]); if (!$i) fail('이 고객의 지원 건이 아닙니다.');
        upd('mrs_report', ['incident_id' => $iid], $r['id']);
        inc_eq_add($iid, array_map('intval', array_column($eq, 'id'))); // 문서에 넣은 장비가 건에 없었으면 건의 장비에도 더함
        inc_auto_line($i, $i['kind'], "문서를 만들었습니다: $label $no" . ($names !== '' ? " · $names" : ''), $me);
        return $iid;
    }
    if (!in_array($r['report_type'], ['regular', 'special', 'custom'], true)) return null;
    $kind = $r['report_type'] === 'special' ? 'special' : 'regular';
    if ($r['report_type'] === 'custom' && $r['template_id'] && (string)val("SELECT report_type FROM mrs_report_template WHERE id=?", [(int)$r['template_id']]) === 'special') $kind = 'special';
    $e0 = $eq[0] ?? null; $site = $e0 ? (int)val("SELECT site_id FROM mrs_equipment WHERE id=?", [(int)$e0['id']]) : 0;
    $own = !empty($r['engineer_id']) ? one("SELECT id, username, full_name FROM mrs_user WHERE id=?", [(int)$r['engineer_id']]) : null; $own = $own ?: $me;
    $d = ['customer_id' => (int)$r['customer_id'], 'site_id' => $site ?: null, 'equipment_id' => $e0 ? (int)$e0['id'] : null];
    $iid = (int)ins('mrs_incident', $d + ['title' => mb_substr((string)$r['title'], 0, 200), 'kind' => $kind, 'status' => 'open', 'opened_at' => now(),
        'owner_id' => $own['id'], 'owner_name' => s($own['full_name'] ?: $own['username'], 100), 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
    upd('mrs_report', ['incident_id' => $iid], $r['id']);
    $rq = array_map('intval', array_column($eq, 'id')); wl_eq_set('mrs_incident_equipment', 'incident_id', $iid, $rq);
    // 점검을 시작한 사실은 사람이 한 일이므로 작업 일지 기록 한 줄로 남깁니다 (조회·통계에 정기점검·특별점검으로 잡힘)
    $wid = ins('mrs_worklog', $d + ['kind' => $kind, 'body' => WL_KINDS[$kind] . " 시작 · 점검 건 $no" . ($names !== '' ? "\n대상 장비: $names" : ''), 'work_at' => date('Y-m-d H:i:00'), 'incident_id' => $iid, 'is_auto' => 0,
        'created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
    wl_eq_set('mrs_worklog_equipment', 'worklog_id', $wid, $rq);
    return $iid;
}
/* 보고서를 최종 확정했을 때: 점검 분류 건이면 자동으로 완료. 열린 벤더 케이스가 있거나 이 건에 아직 끝나지 않은 다른 점검 문서가 있으면 그대로 둡니다 */
function inc_close_by_report($r, $me) {
    $iid = (int)($r['incident_id'] ?? 0); if (!$iid || !has_table('mrs_incident')) return false;
    $i = one("SELECT * FROM mrs_incident WHERE id=?", [$iid]); if (!$i || $i['status'] !== 'open' || !inc_is_inspect($i['kind'])) return false;
    if ((int)val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=? AND status<>'closed'", [$iid])) return false;
    if ((int)val("SELECT COUNT(*) FROM mrs_report WHERE incident_id=? AND id<>? AND report_type<>'workplan' AND status IN ('draft','review')", [$iid, (int)$r['id']])) return false;
    $no = report_no_disp($r);
    upd('mrs_incident', ['status' => 'done', 'closed_at' => now(), 'action' => s(trim((string)($i['action'] ?? '') . "\n점검 건 $no 최종 확정"), 1000), 'updated_at' => now()], $iid);
    inc_auto_line($i, $i['kind'], "점검 건 $no 을 최종 확정해 이 건을 완료했습니다.", $me);
    audit('incident.close', (string)val("SELECT name FROM mrs_customer WHERE id=?", [(int)$i['customer_id']]), '#' . $iid . ' ' . $i['title'] . " · 점검 건 $no 최종 확정");
    return true;
}
/* 점검 건(문서)을 지웠을 때: 그 문서와 함께 생긴 점검 분류 건이 주인 없이 '진행 중'으로 남지 않게 정리합니다.
   사람이 더 적은 것이 없으면(시작 줄 하나뿐, 붙임·의견·케이스·다른 문서 없음) 건도 함께 지우고, 있으면 기록은 남기고 건만 닫습니다. 다른 분류의 건은 건드리지 않습니다 */
function inc_on_report_delete($r, $me) {
    $iid = (int)($r['incident_id'] ?? 0); if (!$iid || !has_table('mrs_incident')) return;
    $i = one("SELECT * FROM mrs_incident WHERE id=?", [$iid]); if (!$i) return;
    $no = report_no_disp($r);
    if (!inc_is_inspect($i['kind']) || $i['status'] !== 'open' || inc_doc_count($iid)) { inc_auto_line($i, $i['kind'], "문서를 지웠습니다: $no", $me); return; }
    $man = all("SELECT id FROM mrs_worklog WHERE incident_id=? AND is_auto=0", [$iid]); $ids = array_map('intval', array_column($man, 'id'));
    $files = $ids && has_table('mrs_worklog_file') ? (int)val("SELECT COUNT(*) FROM mrs_worklog_file WHERE worklog_id IN (" . implode(',', $ids) . ")") : 0;
    $pristine = count($man) <= 1 && !$files && !(int)val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=?", [$iid]) && !(has_table('mrs_incident_note') && (int)val("SELECT COUNT(*) FROM mrs_incident_note WHERE incident_id=?", [$iid]));
    if ($pristine) { q("DELETE FROM mrs_worklog WHERE incident_id=?", [$iid]); if (has_table('mrs_incident_seen')) q("DELETE FROM mrs_incident_seen WHERE incident_id=?", [$iid]); wl_eq_set('mrs_incident_equipment', 'incident_id', $iid, []); q("DELETE FROM mrs_worklog_equipment WHERE worklog_id NOT IN (SELECT id FROM mrs_worklog)"); q("DELETE FROM mrs_incident WHERE id=?", [$iid]); audit('incident.delete', '', '#' . $iid . " 점검 건 $no 을 지워 함께 지움"); return; }
    upd('mrs_incident', ['status' => 'done', 'closed_at' => now(), 'action' => s(trim((string)($i['action'] ?? '') . "\n점검 건 $no 을 지워 닫음"), 1000), 'updated_at' => now()], $iid);
    inc_auto_line($i, $i['kind'], "점검 건 $no 을 지워 이 건을 닫았습니다. 적어 둔 기록은 그대로 남습니다.", $me);
}
/* 점검 분류 건의 담당 = 그 점검 건(보고서)의 담당 엔지니어. 보고서 담당을 바꾸면 따라 바꿉니다 (다른 분류의 건은 접수한 사람이 담당이라 그대로 둠) */
function inc_sync_owner($r) {
    $iid = (int)($r['incident_id'] ?? 0); if (!$iid || empty($r['engineer_id']) || !has_table('mrs_incident')) return;
    $i = one("SELECT id, kind, owner_id FROM mrs_incident WHERE id=?", [$iid]); if (!$i || !inc_is_inspect($i['kind']) || (int)$i['owner_id'] === (int)$r['engineer_id']) return;
    $u = one("SELECT id, username, full_name FROM mrs_user WHERE id=?", [(int)$r['engineer_id']]); if (!$u) return;
    upd('mrs_incident', ['owner_id' => (int)$u['id'], 'owner_name' => s($u['full_name'] ?: $u['username'], 100), 'updated_at' => now()], $iid);
}
/* [정보 수정]으로 점검 건(문서)의 종류·장비·제목·담당을 바꿨을 때: 함께 만들어진 점검 분류 건도 같이 맞춥니다.
   정기 ↔ 특별로 바꾸면 건의 분류도 바뀌고, 장비를 바꾸면 건의 장비(첫 장비)도 바뀝니다. 건 제목은 엔지니어가 따로 고치지 않았을 때(문서의 예전 제목과 같을 때)만 따라갑니다.
   다른 분류의 건(장애·작업 등)은 문서를 고쳐도 건드리지 않습니다 */
function inc_sync_report($r, $old = null) {
    inc_sync_owner($r);
    $iid = (int)($r['incident_id'] ?? 0); if (!$iid || !has_table('mrs_incident')) return;
    $i = one("SELECT * FROM mrs_incident WHERE id=?", [$iid]); if (!$i || !inc_is_inspect($i['kind']) || $i['status'] !== 'open') return;
    $d = [];
    if (in_array($r['report_type'], INC_INSPECT, true) && $r['report_type'] !== $i['kind']) $d['kind'] = $r['report_type'];
    $eq = report_eq_links($r['id']); $ids = array_map('intval', array_column($eq, 'id'));
    if ($ids && $ids !== array_column(inc_eq_of($iid), 'id')) inc_eq_put($iid, $ids, true); // 점검 건의 장비 = 문서의 장비 (여러 대 모두)
    if ($old && (string)$old['title'] !== (string)$r['title'] && (string)$i['title'] === mb_substr((string)$old['title'], 0, 200)) $d['title'] = mb_substr((string)$r['title'], 0, 200);
    if ($d) upd('mrs_incident', $d + ['updated_at' => now()], $iid);
}
/* 인수인계로 보고서 담당이 한꺼번에 바뀐 뒤: 확정 전 점검 문서에 딸린 점검 건의 담당도 같이 맞춥니다 */
function inc_sync_owner_all() {
    if (!has_table('mrs_incident') || !inc_has_doc_col()) return;
    foreach (all("SELECT r.* FROM mrs_report r JOIN mrs_incident i ON i.id=r.incident_id WHERE r.status NOT IN ('completed','sent') AND r.engineer_id IS NOT NULL AND i.status='open' AND i.kind IN ('regular','special') AND (i.owner_id IS NULL OR i.owner_id<>r.engineer_id)") as $r) inc_sync_owner($r);
}
/* 대시보드: 진행 중 장애(오래된 순)와 멈춘 벤더 케이스 */
function inc_dash() {
    if (!has_table('mrs_incident')) return null;
    $rows = all("SELECT " . INC_COLS . INC_FROM . " WHERE i.status='open' ORDER BY i.opened_at, i.id LIMIT 20");
    $cm = inc_cases_map(array_column($rows, 'id'));
    $me = me(); $um = inc_unread_map($me ? (int)$me['id'] : 0);
    $open = array_map(function ($i) use ($cm, $um) { return inc_out($i, $cm[(int)$i['id']] ?? []) + ['note_new' => $um[(int)$i['id']] ?? 0]; }, $rows);
    $stale = [];
    foreach (all("SELECT k.*, i.title, i.kind inc_kind, c.name customer_name, e.name equipment_name FROM mrs_vendor_case k JOIN mrs_incident i ON i.id=k.incident_id JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_equipment e ON e.id=COALESCE(k.equipment_id, i.equipment_id) WHERE k.status IN ('open','vendor','customer','part') ORDER BY k.status_at, k.id") as $k) {
        $o = case_out($k); if (!$o['stale']) continue;
        $stale[] = $o + ['title' => $k['title'], 'kind' => inc_kindv($k['inc_kind'] ?? ''), 'customer_name' => $k['customer_name'], 'equipment_name' => (string)($k['equipment_name'] ?? '')];
    }
    return ['note_new_n' => array_sum($um), 'note_new_inc' => count($um), 'overdue_n' => (int)val("SELECT COUNT(*) FROM mrs_incident i WHERE i.status='open' AND " . INC_NOT_INSPECT . " AND i.opened_at<=?", [inc_overdue_cut()]), 'open_n' => (int)val("SELECT COUNT(*) FROM mrs_incident WHERE status='open'"), 'open' => $open, 'stale' => array_slice($stale, 0, 20), 'stale_n' => count($stale), 'stale_days' => stale_days()];
}

/* 기간 통계: 이 기간에 접수한 지원 건과 연 벤더 케이스. 걸린 시간 평균은 완료한 건만 */
function inc_avg_span($spans) { $v = array_values(array_filter($spans, function ($x) { return $x !== null; })); return $v ? inc_span_text(intdiv(array_sum($v), count($v))) : ''; }
function inc_stats($from, $to, $cid = 0, $uid = 0) {
    $e = ['opened' => 0, 'done' => 0, 'open' => 0, 'by_kind' => array_fill_keys(INC_KINDS, 0), 'avg_span' => '', 'cases' => 0, 'cases_closed' => 0, 'list' => [], 'case_list' => []];
    if (!has_table('mrs_incident')) return $e;
    $w = " WHERE i.opened_at>=? AND i.opened_at<=?"; $p = ["$from 00:00:00", "$to 23:59:59"]; if ($cid > 0) { $w .= ' AND i.customer_id=?'; $p[] = (int)$cid; } if ($uid > 0) { $w .= ' AND i.owner_id=?'; $p[] = (int)$uid; }
    $rows = all("SELECT " . INC_COLS . INC_FROM . $w . " ORDER BY i.opened_at DESC, i.id DESC LIMIT 2000", $p);
    $cm = inc_cases_map(array_column($rows, 'id')); $spans = [];
    foreach ($rows as $i) { $o = inc_out($i, $cm[(int)$i['id']] ?? []); $e['list'][] = $o; $e['opened']++; $e['by_kind'][$o['kind']]++; if ($o['status'] === 'done') { $e['done']++; $spans[] = $o['span_sec']; } else $e['open']++; }
    $e['avg_span'] = inc_avg_span($spans);
    $w = " WHERE k.opened_at>=? AND k.opened_at<=?"; $p = [$from, $to]; if ($cid > 0) { $w .= ' AND i.customer_id=?'; $p[] = (int)$cid; } if ($uid > 0) { $w .= ' AND i.owner_id=?'; $p[] = (int)$uid; }
    foreach (all("SELECT k.*, i.title, i.kind inc_kind, c.name customer_name, e.name equipment_name FROM mrs_vendor_case k JOIN mrs_incident i ON i.id=k.incident_id JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_equipment e ON e.id=COALESCE(k.equipment_id, i.equipment_id)$w ORDER BY k.opened_at DESC, k.id DESC LIMIT 2000", $p) as $k) {
        $e['case_list'][] = case_out($k) + ['title' => (string)$k['title'], 'kind_label' => WL_KINDS[inc_kindv($k['inc_kind'] ?? '')], 'customer_name' => (string)$k['customer_name'], 'equipment_name' => (string)($k['equipment_name'] ?? '')];
        $e['cases']++; if ($k['status'] === 'closed') $e['cases_closed']++;
    }
    return $e;
}

/* 미해결 장애 및 작업 목록: 접수 1개월이 지난 진행 중 건을 오래된 순으로. 건마다 마지막 진행 기록·진행 기록 수·진행 없는 날 수·최근 3줄·벤더 케이스를 붙임
   거르기 g: kind 분류, customer_id 고객, owner_id 담당, idle=1 진행 없는 건만. 요약(전체·분류별·진행 없음)은 거르기 전 전체 기준 */
function inc_overdue_list($g = []) {
    $rows = all("SELECT " . INC_COLS . INC_FROM . " WHERE i.status='open' AND " . INC_NOT_INSPECT . " AND i.opened_at<=? ORDER BY i.opened_at, i.id LIMIT 500", [inc_overdue_cut()]);
    $ids = array_map('intval', array_column($rows, 'id')); $me = me(); $uid = $me ? (int)$me['id'] : 0; $cm = inc_cases_map($ids); $nm = inc_notes_map($ids, $uid); $lg = [];
    if ($ids) foreach (all("SELECT id, incident_id, kind, body, work_at, created_name, is_auto, case_id FROM mrs_worklog WHERE incident_id IN (" . implode(',', $ids) . ") ORDER BY work_at DESC, id DESC") as $l) $lg[(int)$l['incident_id']][] = $l;
    $line = function ($l) { return ['id' => (int)$l['id'], 'kind' => (string)$l['kind'], 'body' => mb_substr((string)$l['body'], 0, 300), 'work_at' => substr((string)$l['work_at'], 0, 16), 'created_name' => (string)$l['created_name'], 'is_auto' => !empty($l['is_auto'])]; };
    $out = []; $bk = array_fill_keys(array_values(array_diff(INC_KINDS, INC_INSPECT)), 0); $idleN = 0; $owners = []; $custs = []; $newN = 0;
    foreach ($rows as $i) {
        $o = inc_out($i, $cm[(int)$i['id']] ?? []); $ls = $lg[(int)$i['id']] ?? [];
        $man = array_values(array_filter($ls, function ($l) { return empty($l['is_auto']); })); // 사람이 적은 줄 (케이스 열림·상태 바꿈 자동 줄은 뺌)
        $last = $man[0] ?? null; $lastAt = $last ? (string)$last['work_at'] : (string)$i['opened_at'];
        $o += ['log_n' => count($man), 'last_log' => $last ? $line($last) : null, 'idle_days' => inc_days($lastAt), 'recent' => array_map($line, array_slice($ls, 0, 3)),
            'case_open' => count(array_filter($o['cases'], function ($k) { return $k['status'] !== 'closed'; })), 'case_stale' => count(array_filter($o['cases'], function ($k) { return $k['stale']; }))];
        $o['idle'] = $o['idle_days'] !== null && $o['idle_days'] > INC_IDLE_DAYS;
        $ns = $nm[(int)$i['id']] ?? []; $o['note_n'] = count($ns); $o['notes'] = array_slice($ns, 0, 3); // 최근 의견 3개
        $o['note_new'] = count(array_filter($ns, function ($n) { return $n['is_new']; })); $newN += $o['note_new'];
        $bk[$o['kind']]++; if ($o['idle']) $idleN++; $owners[$o['owner_id']] = $o['owner_name']; $custs[$o['customer_id']] = $o['customer_name'];
        if (inc_tracked($g['kind'] ?? '') && $o['kind'] !== $g['kind']) continue;
        if ((int)($g['customer_id'] ?? 0) > 0 && $o['customer_id'] !== (int)$g['customer_id']) continue;
        if ((int)($g['owner_id'] ?? 0) > 0 && $o['owner_id'] !== (int)$g['owner_id']) continue;
        if (!empty($g['idle']) && !$o['idle']) continue;
        if (!empty($g['unread']) && !$o['note_new']) continue;
        $out[] = $o;
    }
    asort($owners); asort($custs); $pairs = function ($m) { $r = []; foreach ($m as $id => $n) $r[] = ['id' => (int)$id, 'name' => (string)$n]; return $r; };
    return ['note_new_n' => $newN, 'can_write' => $me && in_array('worklog.write', $me['perms'], true), 'me_id' => $me ? (int)$me['id'] : 0, 'can_manage' => $me && in_array('settings.manage', $me['perms'], true), 'total' => count($rows), 'by_kind' => $bk, 'idle_n' => $idleN, 'idle_days' => INC_IDLE_DAYS, 'oldest_days' => $rows ? inc_days($rows[0]['opened_at']) : null, 'cut' => substr(inc_overdue_cut(), 0, 10),
        'kinds' => array_intersect_key(WL_KINDS, array_flip(array_diff(INC_KINDS, INC_INSPECT))), 'owners' => $pairs($owners), 'customers' => $pairs($custs), 'stale_days' => stale_days(), 'rows' => $out];
}

function incident_routes($in) {
    /* 미해결 장애 및 작업: 조회 권한으로 보고 자료를 바꾸지 않음 */
    route('GET', 'incidents/overdue', function () { need('customer.view'); out(inc_overdue_list($_GET)); });
    route('GET', 'incidents/overdue/export', function () {
        $me = need('customer.view'); $D = inc_overdue_list($_GET); $x = new Xlsx();
        $ws = $x->sheet('미해결 장애 및 작업'); $ws->widths = [1 => 11, 2 => 17, 3 => 10, 4 => 22, 5 => 18, 6 => 36, 7 => 12, 8 => 10, 9 => 17, 10 => 50, 11 => 12, 12 => 12, 13 => 30];
        $r = x_title($x, $ws, '미해결 장애 및 작업', '내부용 · 접수한 지 1개월이 지나도 완료하지 않은 지원 건 (' . $D['cut'] . ' 이전 접수) · ' . count($D['rows']) . '건 · 내려받은 때 ' . now() . ' · ' . ($me['full_name'] ?: $me['username']), 13);
        $tb = [['분류', '접수', '지난 날', '고객', '장비', '제목', '담당', '진행 기록 수', '마지막 진행 기록', '마지막 진행 내용', '적은 사람', '진행 없는 날', '벤더 케이스', '최근 의견']];
        foreach ($D['rows'] as $i) $tb[] = [$i['kind_label'], $i['opened_at'], $i['days'], $i['customer_name'], $i['equipment_name'], ['v' => $i['title'], 'align' => 'l'], $i['owner_name'], $i['log_n'],
            $i['last_log'] ? $i['last_log']['work_at'] : '', ['v' => $i['last_log'] ? $i['last_log']['body'] : '', 'align' => 'l'], $i['last_log'] ? $i['last_log']['created_name'] : '', $i['idle_days'],
            ['v' => implode(', ', array_map(function ($k) { return trim($k['vendor'] . ' ' . $k['case_no'] . ' ' . $k['status_label'] . ($k['stale'] ? ' (' . $k['stale_why'] . ')' : '')); }, $i['cases'])), 'align' => 'l'],
            ['v' => implode("\n", array_map(function ($n) { return $n['created_at'] . ' ' . $n['created_name'] . ': ' . $n['body']; }, $i['notes'])), 'align' => 'l']];
        $ws->widths[14] = 50; x_table($x, $ws, $r, $tb);
        $tmp = tempnam(sys_get_temp_dir(), 'od'); $x->save($tmp); register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
        audit('incident.overdue_export', '', count($D['rows']) . '건'); send_file($tmp, '미해결_장애_및_작업_' . date('Ymd') . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    });
    /* 목록: status = open(기본) / done / all, 분류(kind)·고객·장비로 거르기. by_kind = 고른 상태 안에서 분류별 건수 */
    route('GET', 'incidents', function () {
        $me = need('customer.view'); $w = []; $p = []; $st = (string)g('status', 'open');
        if (isset(INC_STATUS[$st])) { $w[] = 'i.status=?'; $p[] = $st; }
        $um = inc_unread_map((int)$me['id']); // 내가 읽지 않은 의견이 있는 건
        if ((int)g('unread', 0)) $w[] = 'i.id IN (' . ($um ? implode(',', array_keys($um)) : '0') . ')';
        $fw = []; $fp = []; // 고객·장비로 거른 조건 (탭의 건수도 같은 조건으로 셈)
        foreach (['customer_id' => 'i.customer_id'] as $k => $col) if ((int)g($k, 0) > 0) { $w[] = "$col=?"; $p[] = (int)g($k); $fw[] = "$col=?"; $fp[] = (int)g($k); }
        // 사이트로 찾기 (사용자 지시 2026-12-10 "사이트로 찾는 칸을 넣어줘"): 건에 적힌 사이트이거나, 건의 장비(대표 장비 포함) 가운데 그 사이트의 장비가 있는 건. 두 사이트에 걸친 건은 두 사이트 모두에서 나옴
        if (($qs = (int)g('site_id', 0)) > 0) { $x = inc_site_where('i'); $w[] = $x; $fw[] = $x; array_push($p, $qs, $qs, $qs); array_push($fp, $qs, $qs, $qs); }
        if (($qe = (int)g('equipment_id', 0)) > 0) { $x = wl_eq_where('mrs_incident_equipment', 'incident_id', 'i'); $w[] = $x; $fw[] = $x; array_push($p, $qe, $qe); array_push($fp, $qe, $qe); } // 장비를 여러 대 고른 건도 그 장비로 찾음 (v38)
        $cnt = function ($st) use ($fw, $fp) { return (int)val("SELECT COUNT(*) FROM mrs_incident i WHERE " . implode(' AND ', array_merge(['i.status=?'], $fw)), array_merge([$st], $fp)); };
        $bk = array_fill_keys(INC_KINDS, 0); foreach (all("SELECT i.kind, COUNT(*) n FROM mrs_incident i" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " GROUP BY i.kind", $p) as $r) $bk[inc_kindv($r['kind'])] += (int)$r['n'];
        $kd = (string)g('kind', ''); if (inc_tracked($kd)) { $w[] = 'i.kind=?'; $p[] = $kd; }
        $ws = $w ? ' WHERE ' . implode(' AND ', $w) : '';
        $rows = all("SELECT " . INC_COLS . INC_FROM . $ws . " ORDER BY " . ($st === 'open' ? 'i.opened_at, i.id' : 'i.opened_at DESC, i.id DESC') . " LIMIT 300", $p);
        $cm = inc_cases_map(array_column($rows, 'id')); $nc = inc_note_counts(array_column($rows, 'id'), (int)$me['id']);
        out(['counts' => ['open' => $cnt('open'), 'done' => $cnt('done')], 'stale_days' => stale_days(), 'by_kind' => $bk, 'kinds' => array_intersect_key(WL_KINDS, array_flip(INC_KINDS)), 'note_new_n' => array_sum($um), 'note_new_inc' => count($um),
            'rows' => array_map(function ($i) use ($cm, $nc) { $c = $nc[(int)$i['id']] ?? ['n' => 0, 'new' => 0]; return inc_out($i, $cm[(int)$i['id']] ?? []) + ['note_n' => $c['n'], 'note_new' => $c['new']]; }, $rows)]);
    });
    route('GET', 'incidents/(\d+)', function ($id) {
        $me = need('customer.view'); $i = inc_get($id);
        $logs = all("SELECT " . WL_COLS . WL_FROM . " WHERE w.incident_id=? ORDER BY w.work_at DESC, w.id DESC LIMIT 500", [(int)$id]);
        $ns = inc_notes($id, (int)$me['id']);
        out(inc_out($i, inc_cases($id)) + ['notes' => $ns, 'note_n' => count($ns), 'note_new' => count(array_filter($ns, function ($n) { return $n['is_new']; })), 'me_id' => (int)$me['id'], 'can_manage' => in_array('settings.manage', $me['perms'], true), 'logs' => wl_outs($logs), 'can_write' => in_array('worklog.write', $me['perms'], true), 'prios' => CASE_PRIO, 'case_status' => CASE_STATUS, 'vendor' => CASE_VENDOR, 'stale_days' => stale_days(),
            'docs' => inc_docs($id), 'can_doc' => in_array('report.create', $me['perms'], true), 'doc_subtype' => INC_DOC_SUBTYPE[$i['kind']] ?? '', 'is_inspect' => inc_is_inspect($i['kind']),
            'equipment_off' => count(array_filter(inc_eq_of((int)$id) ?: ($i['equipment_id'] ? [['maint_off' => !empty(val("SELECT maint_off_at FROM mrs_equipment WHERE id=?", [(int)$i['equipment_id']]))]] : []), function ($q) { return $q['maint_off']; }))]);
    });
    route('PUT', 'incidents/(\d+)', function ($id) use ($in) {
        need('worklog.write'); $i = inc_get($id); $t = s($in['title'] ?? '', 200); if ($t === '') fail('제목을 적어 주세요.');
        $d = ['title' => $t, 'updated_at' => now()];
        if (array_key_exists('kind', $in)) { if (!inc_tracked($in['kind'])) fail('분류는 장애지원, 작업지원, 원격지원, 부품교체, 메일대응 중에서 골라 주세요.');
            if (inc_is_inspect($in['kind']) !== inc_is_inspect($i['kind'])) fail(inc_is_inspect($i['kind']) ? '점검 건의 분류는 정기점검과 특별점검 사이에서만 바꿀 수 있습니다.' : '정기점검·특별점검 건은 [점검 시작]에서 만듭니다. 여기서는 바꿀 수 없습니다.');
            $d['kind'] = (string)$in['kind']; }
        if (array_key_exists('cause', $in)) $d['cause'] = s($in['cause'], 1000); if (array_key_exists('action', $in)) $d['action'] = s($in['action'], 1000);
        upd('mrs_incident', $d, $id); audit('incident.edit', $i['customer_name'], '#' . (int)$id . ' ' . $t); out(inc_out(inc_get($id), inc_cases($id)));
    });
    /* 완료 처리: 엔지니어가 직접 닫음. 닫지 않은 벤더 케이스가 있으면 먼저 종료하라고 알림 */
    route('POST', 'incidents/(\d+)/close', function ($id) use ($in) {
        need('worklog.write'); $i = inc_get($id); if ($i['status'] !== 'open') fail('이미 완료한 지원 건입니다.');
        $n = (int)val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=? AND status<>'closed'", [(int)$id]);
        if ($n) fail("종료하지 않은 벤더 케이스가 {$n}건 있습니다. 케이스를 먼저 종료해 주세요.", 409);
        // 점검 분류 건: 보고서 없이 현장 점검만으로 마감하지 않습니다 (사용자 결정 2026-12-09). 끝나지 않은 점검 문서가 있으면 최종 확정으로 자동 완료될 때까지 기다림
        if (inc_is_inspect($i['kind']) && inc_has_doc_col() && ($wd = one("SELECT * FROM mrs_report WHERE incident_id=? AND report_type<>'workplan' AND status IN ('draft','review') ORDER BY id LIMIT 1", [(int)$id]))) fail('점검 건 ' . report_no_disp($wd) . ' 이 아직 최종 확정 전입니다. 보고서를 최종 확정하면 이 건은 자동으로 완료됩니다.', 409);
        $at = wl_datetime($in['closed_at'] ?? '') ?: now(); if ($at < $i['opened_at']) fail('완료 일시가 접수 일시보다 앞입니다.'); if ($at > date('Y-m-d H:i:s', time() + 600)) fail('완료 일시는 지금보다 뒤일 수 없습니다.');
        upd('mrs_incident', ['status' => 'done', 'closed_at' => $at, 'cause' => s($in['cause'] ?? '', 1000), 'action' => s($in['action'] ?? '', 1000), 'updated_at' => now()], $id);
        audit('incident.close', $i['customer_name'], '#' . (int)$id . ' ' . $i['title'] . ' · ' . inc_span_text(inc_span($i['opened_at'], $at))); out(inc_out(inc_get($id), inc_cases($id)));
    });
    route('POST', 'incidents/(\d+)/reopen', function ($id) {
        need('worklog.write'); $i = inc_get($id); if ($i['status'] === 'open') fail('진행 중인 지원 건입니다.');
        upd('mrs_incident', ['status' => 'open', 'closed_at' => null, 'updated_at' => now()], $id); audit('incident.reopen', $i['customer_name'], '#' . (int)$id . ' ' . $i['title']); out(inc_out(inc_get($id), inc_cases($id)));
    });
    /* 지원 건 지우기: 벤더 케이스가 붙어 있으면 지울 수 없음. 덧붙인 기록은 지우지 않고 지원 건 연결만 풉니다 */
    route('DELETE', 'incidents/(\d+)', function ($id) {
        need('worklog.write'); $i = inc_get($id);
        if ((int)val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=?", [(int)$id])) fail('벤더 케이스가 붙어 있어 지울 수 없습니다. 케이스를 먼저 지워 주세요.');
        if (($nd = inc_doc_count($id))) fail("이 건에 문서(점검 건·보고서)가 {$nd}개 붙어 있어 지울 수 없습니다. 문서를 먼저 지우거나, 건은 완료 처리로 닫아 주세요.", 409);
        q("UPDATE mrs_worklog SET incident_id=NULL WHERE incident_id=?", [(int)$id]); q("DELETE FROM mrs_incident_note WHERE incident_id=?", [(int)$id]); if (has_table('mrs_incident_seen')) q("DELETE FROM mrs_incident_seen WHERE incident_id=?", [(int)$id]); wl_eq_set('mrs_incident_equipment', 'incident_id', $id, []); q("DELETE FROM mrs_incident WHERE id=?", [(int)$id]);
        audit('incident.delete', $i['customer_name'], '#' . (int)$id . ' ' . $i['title'] . ' · 접수 ' . substr((string)$i['opened_at'], 0, 16)); out(['ok' => true]);
    });

    /* 건의 장비 고치기 (v38: 여러 대). 점검 분류 건의 장비는 점검 건(보고서)의 [정보 수정]에서 바꿉니다 */
    route('PUT', 'incidents/(\d+)/equipment', function ($id) use ($in) {
        need('worklog.write'); $i = inc_get($id);
        if (inc_is_inspect($i['kind']) && inc_doc_count($id)) fail('점검 건의 장비는 점검 건(보고서) 화면의 [정보 수정]에서 바꿉니다. 바꾸면 이 건의 장비도 따라 바뀝니다.');
        [$eids] = wl_eq_input(['equipment_ids' => (array)($in['equipment_ids'] ?? [])], (int)$i['customer_id']);
        $old = implode(', ', array_column(inc_eq_of((int)$id), 'name')); inc_eq_put((int)$id, $eids, true);
        audit('incident.edit', $i['customer_name'], '#' . (int)$id . ' 장비: ' . ($old ?: '없음') . ' → ' . (implode(', ', array_column(inc_eq_of((int)$id), 'name')) ?: '없음')); out(inc_out(inc_get($id), inc_cases($id)));
    });
    /* 이미 만든 문서를 이 건에 붙이기 / 떼기 (문서 내용은 바꾸지 않고 연결만). 잠긴 문서는 연결도 바꾸지 않습니다 */
    route('PUT', 'reports/(\d+)/incident', function ($rid) use ($in) {
        $me = need('report.edit'); $r = report_get($rid); report_lock_check($r); if (!inc_has_doc_col()) fail('DB 를 최신으로 올린 뒤 쓸 수 있습니다.', 500);
        $iid = (int)($in['incident_id'] ?? 0); $old = (int)($r['incident_id'] ?? 0); if ($iid === $old) out(report_detail($rid));
        if ($old && ($oi = one("SELECT * FROM mrs_incident WHERE id=?", [$old]))) { if (inc_is_inspect($oi['kind'])) fail('점검 건과 함께 만들어진 점검 분류 지원 건은 뗄 수 없습니다.'); inc_auto_line($oi, $oi['kind'], '문서를 이 건에서 뗐습니다: ' . report_no_disp($r), $me); }
        if ($iid) { $i = one("SELECT * FROM mrs_incident WHERE id=? AND customer_id=?", [$iid, (int)$r['customer_id']]); if (!$i) fail('이 고객의 지원 건이 아닙니다.'); if (inc_is_inspect($i['kind'])) fail('점검 분류 지원 건에는 다른 문서를 붙일 수 없습니다.');
            inc_auto_line($i, $i['kind'], '문서를 이 건에 붙였습니다: ' . report_no_disp($r), $me); }
        upd('mrs_report', ['incident_id' => $iid ?: null], $rid); audit('report.incident', $r['report_no'], $iid ? '#' . $iid . ' 에 붙임' : '#' . $old . ' 에서 뗌'); out(report_detail($rid));
    });
    /* 문서를 붙일 수 있는 이 고객의 지원 건 (진행 중 + 최근 완료 10건, 점검 분류 제외) */
    route('GET', 'customers/(\d+)/incidents-pick', function ($cid) {
        need('report.view');
        $rows = array_merge(all("SELECT " . INC_COLS . INC_FROM . " WHERE i.customer_id=? AND i.status='open' AND " . INC_NOT_INSPECT . " ORDER BY i.opened_at DESC, i.id DESC LIMIT 50", [(int)$cid]),
            all("SELECT " . INC_COLS . INC_FROM . " WHERE i.customer_id=? AND i.status='done' AND " . INC_NOT_INSPECT . " ORDER BY i.closed_at DESC, i.id DESC LIMIT 10", [(int)$cid]));
        out(array_map('inc_out', $rows));
    });
    /* 의견 달기: 작업 일지 권한이 있으면 누구나 (엔지니어·팀장·관리자). 완료한 건에도 달 수 있음. 지우기는 쓴 사람과 관리자만 */
    route('POST', 'incidents/(\d+)/notes', function ($id) use ($in) {
        $me = need('worklog.write'); $i = inc_get($id); $b = trim(s($in['body'] ?? '', 2000)); if ($b === '') fail('의견을 적어 주세요.');
        $nid = ins('mrs_incident_note', ['incident_id' => (int)$id, 'body' => $b, 'created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now()]);
        inc_seen_set($id, (int)$me['id']); // 의견을 단 사람은 그때까지의 의견을 읽은 것으로 침
        audit('incident.note', $i['customer_name'], '#' . (int)$id . ' ' . mb_substr($b, 0, 80)); out(inc_note_out(one("SELECT * FROM mrs_incident_note WHERE id=?", [(int)$nid])) + ['notes' => inc_notes($id, (int)$me['id'])]);
    });
    /* 의견 읽음 표시: 의견 칸을 펼치면 부름. 조회만 하는 사람도 자기 읽음은 남길 수 있음 (건·의견은 바뀌지 않고 감사 기록도 남기지 않음) */
    route('POST', 'incidents/(\d+)/notes/seen', function ($id) {
        $me = need('customer.view'); inc_get($id); out(['ok' => true, 'last_note_id' => inc_seen_set($id, (int)$me['id'])]);
    });
    route('DELETE', 'incident-notes/(\d+)', function ($nid) {
        $me = need('worklog.write'); $n = one("SELECT * FROM mrs_incident_note WHERE id=?", [(int)$nid]); if (!$n) fail('의견을 찾을 수 없습니다.', 404);
        if ((int)$n['created_by'] !== (int)$me['id'] && !in_array('settings.manage', $me['perms'], true)) fail('의견은 쓴 사람과 관리자만 지울 수 있습니다.', 403);
        $i = inc_get($n['incident_id']); q("DELETE FROM mrs_incident_note WHERE id=?", [(int)$nid]);
        audit('incident.note_delete', $i['customer_name'], '#' . (int)$n['incident_id'] . ' ' . $n['created_name'] . ' ' . substr((string)$n['created_at'], 0, 16) . ' · ' . mb_substr((string)$n['body'], 0, 200)); out(['ok' => true, 'notes' => inc_notes($n['incident_id'], (int)$me['id'])]);
    });

    /* ── 벤더 케이스 ── */
    $caseIn = function ($in, $old = null) {
        $no = s($in['case_no'] ?? ($old['case_no'] ?? ''), 50); if ($no === '') fail('케이스 번호를 넣어 주세요.');
        $pr = strtoupper(s($in['priority'] ?? ($old['priority'] ?? ''), 4)); if ($pr !== '' && !in_array($pr, CASE_PRIO, true)) fail('우선순위는 P1 ~ P4 중에서 골라 주세요.');
        $op = array_key_exists('opened_at', $in) ? wl_date($in['opened_at']) : ($old['opened_at'] ?? today()); if ($op === '') fail('연 날짜를 YYYY-MM-DD 로 넣어 주세요.'); if ($op > today()) fail('연 날짜는 오늘보다 뒤일 수 없습니다.');
        $nc = array_key_exists('next_check', $in) ? trim((string)$in['next_check']) : (string)($old['next_check'] ?? ''); if ($nc !== '' && wl_date($nc) === '') fail('다음 확인일을 YYYY-MM-DD 로 넣어 주세요.');
        return ['case_no' => $no, 'priority' => $pr, 'opened_at' => $op, 'next_check' => $nc === '' ? null : $nc,
            'rma_no' => s($in['rma_no'] ?? ($old['rma_no'] ?? ''), 100), 'tracking_no' => s($in['tracking_no'] ?? ($old['tracking_no'] ?? ''), 100)];
    };
    route('POST', 'incidents/(\d+)/cases', function ($id) use ($in, $caseIn) {
        $me = need('worklog.write'); $i = inc_get($id); $d = $caseIn($in);
        // v38: 건에 장비가 여러 대면 케이스가 어느 장비의 것인지 고를 수 있음 (건의 장비 중에서만). 고르지 않으면 건의 대표 장비
        if (($ke = (int)($in['equipment_id'] ?? 0))) { if (!in_array($ke, array_column(inc_eq_of((int)$id), 'id'), true) && $ke !== (int)$i['equipment_id']) fail('이 지원 건의 장비 중에서 골라 주세요.'); $d['equipment_id'] = $ke; }
        if ($i['status'] !== 'open') fail('완료한 지원 건에는 벤더 케이스를 붙일 수 없습니다. 지원 건을 먼저 [다시 열기] 해 주세요.');
        if (one("SELECT id FROM mrs_vendor_case WHERE incident_id=? AND case_no=?", [(int)$id, $d['case_no']])) fail('이 지원 건에 같은 번호의 케이스가 이미 있습니다.');
        $kid = ins('mrs_vendor_case', $d + ['incident_id' => (int)$id, 'vendor' => CASE_VENDOR, 'status' => 'open', 'status_at' => now(), 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
        ins('mrs_worklog', ['customer_id' => (int)$i['customer_id'], 'site_id' => $i['site_id'], 'equipment_id' => $i['equipment_id'], 'kind' => inc_kindv($i['kind'] ?? ''), 'body' => '벤더 케이스 열림: ' . CASE_VENDOR . ' ' . $d['case_no'] . ($d['priority'] ? ' (' . $d['priority'] . ')' : ''),
            'work_at' => now(), 'incident_id' => (int)$id, 'case_id' => (int)$kid, 'is_auto' => 1, 'created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
        audit('case.add', $i['customer_name'], CASE_VENDOR . ' ' . $d['case_no']); out(case_out(case_get($kid)));
    });
    /* 케이스 고치기: 번호·우선순위·날짜·RMA·운송장·상태. 상태가 바뀌면 바뀐 시각을 남기고 진행 기록에 한 줄 남깁니다 */
    route('PUT', 'cases/(\d+)', function ($id) use ($in, $caseIn) {
        $me = need('worklog.write'); $k = case_get($id); $i = inc_get($k['incident_id']); $d = $caseIn($in, $k);
        $st = array_key_exists('status', $in) ? (string)$in['status'] : $k['status']; if (!isset(CASE_STATUS[$st])) fail('알 수 없는 상태입니다.');
        if ($st === 'closed' && $k['status'] !== 'closed') fail('종료는 [케이스 종료]에서 원인과 조치를 적고 닫아 주세요.');
        if ($k['status'] === 'closed' && $st !== 'closed' && $i['status'] !== 'open') fail('완료한 지원 건의 케이스는 다시 열 수 없습니다. 지원 건을 먼저 [다시 열기] 해 주세요.');
        $chg = $st !== $k['status']; $d['status'] = $st; if ($chg) { $d['status_at'] = now(); if ($k['status'] === 'closed') $d['closed_at'] = null; }
        upd('mrs_vendor_case', $d + ['updated_at' => now()], $id);
        $note = s($in['note'] ?? '', 5000); $line = trim(($chg ? '상태: ' . CASE_STATUS[$k['status']] . ' → ' . CASE_STATUS[$st] . ($note !== '' ? "\n" : '') : '') . $note);
        if ($line !== '') ins('mrs_worklog', ['customer_id' => (int)$i['customer_id'], 'site_id' => $i['site_id'], 'equipment_id' => $i['equipment_id'], 'kind' => inc_kindv($i['kind'] ?? ''), 'body' => $line, 'work_at' => now(),
            'incident_id' => (int)$k['incident_id'], 'case_id' => (int)$id, 'is_auto' => $note === '' ? 1 : 0, 'created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
        audit('case.edit', $i['customer_name'], CASE_VENDOR . ' ' . $d['case_no'] . ($chg ? ' · ' . CASE_STATUS[$k['status']] . ' → ' . CASE_STATUS[$st] : '')); out(case_out(case_get($id)));
    });
    /* 케이스 종료: 원인·조치·교체 부품을 적고 닫음. 적은 내용은 진행 기록에도 남습니다 */
    route('POST', 'cases/(\d+)/close', function ($id) use ($in) {
        $me = need('worklog.write'); $k = case_get($id); $i = inc_get($k['incident_id']); if ($k['status'] === 'closed') fail('이미 종료한 케이스입니다.');
        $cause = s($in['cause'] ?? '', 1000); $action = s($in['action'] ?? '', 1000); $parts = s($in['parts'] ?? '', 1000);
        if ($cause === '' || $action === '') fail('원인과 조치를 적어 주세요.');
        upd('mrs_vendor_case', ['status' => 'closed', 'status_at' => now(), 'closed_at' => now(), 'cause' => $cause, 'action' => $action, 'parts' => $parts, 'updated_at' => now()], $id);
        ins('mrs_worklog', ['customer_id' => (int)$i['customer_id'], 'site_id' => $i['site_id'], 'equipment_id' => $i['equipment_id'], 'kind' => $parts !== '' ? 'part' : inc_kindv($i['kind'] ?? ''),
            'body' => '벤더 케이스 종료: ' . CASE_VENDOR . ' ' . $k['case_no'] . "\n원인: $cause\n조치: $action" . ($parts !== '' ? "\n교체 부품: $parts" : ''), 'work_at' => now(), 'incident_id' => (int)$k['incident_id'], 'case_id' => (int)$id,
            'created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
        audit('case.close', $i['customer_name'], CASE_VENDOR . ' ' . $k['case_no']); out(case_out(case_get($id)));
    });
    route('DELETE', 'cases/(\d+)', function ($id) {
        need('worklog.write'); $k = case_get($id); $i = inc_get($k['incident_id']);
        q("UPDATE mrs_worklog SET case_id=NULL WHERE case_id=?", [(int)$id]); q("DELETE FROM mrs_vendor_case WHERE id=?", [(int)$id]);
        audit('case.delete', $i['customer_name'], CASE_VENDOR . ' ' . $k['case_no'] . ' · ' . (CASE_STATUS[$k['status']] ?? $k['status'])); out(['ok' => true]);
    });
}
