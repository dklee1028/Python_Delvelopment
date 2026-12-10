<?php
/* 지원 건 · 벤더 케이스 (v32, v34 에서 분류를 넓힘) — 작업 일지의 2·3단계
   사용자 결정(이동구 2026-12-09): 건은 엔지니어가 직접 닫음 / 벤더는 NetApp만 / 멈춘 케이스 기준 7일
   사용자 결정(이동구 2026-12-10): 장애지원뿐 아니라 작업지원·원격지원·부품교체·메일대응 기록도 건으로 처리. 기타만 한 줄 기록으로 끝남
   기타가 아닌 기록을 저장하면 지원 건이 '진행 중'으로 생기고, 조치·연락·벤더 케이스 진행을 같은 건에 덧붙여 '완료'로 닫습니다.
   건의 분류(mrs_incident.kind)는 건을 시작한 기록의 분류입니다. v33 까지 만든 건은 모두 장애지원(fault)입니다.
   보고서(mrs_report)·점검 이력 대장은 건드리지 않습니다. */
const INC_STATUS = ['open' => '진행 중', 'done' => '완료'];
const INC_KINDS = ['fault', 'work', 'remote', 'part', 'mail']; // 건으로 처리하는 분류. 기타(etc)는 저장하면 끝나는 한 줄 기록
function inc_tracked($kind) { return in_array((string)$kind, INC_KINDS, true); }
function inc_kindv($v) { return inc_tracked($v) ? (string)$v : 'fault'; }
const CASE_STATUS = ['open' => '열림', 'vendor' => '벤더 대기', 'customer' => '고객 대기', 'part' => '부품 대기', 'solved' => '해결', 'closed' => '종료'];
const CASE_WAIT = ['open', 'vendor', 'customer', 'part']; // 멈췄는지 보는 상태
const CASE_PRIO = ['P1', 'P2', 'P3', 'P4'];
const CASE_VENDOR = 'NetApp';
const CASE_STALE_DAYS = 7;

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

const INC_FROM = " FROM mrs_incident i JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_site s ON s.id=i.site_id LEFT JOIN mrs_equipment e ON e.id=i.equipment_id";
const INC_COLS = "i.*, c.name customer_name, s.name site_name, e.name equipment_name, e.model equipment_model, e.serial equipment_serial, e.os_version equipment_os, e.installed_at equipment_installed";
function case_out($c) {
    $st = case_stale($c, null, stale_days());
    return ['id' => (int)$c['id'], 'incident_id' => (int)$c['incident_id'], 'vendor' => $c['vendor'], 'case_no' => $c['case_no'], 'priority' => (string)$c['priority'], 'status' => $c['status'], 'status_label' => CASE_STATUS[$c['status']] ?? $c['status'],
        'opened_at' => (string)$c['opened_at'], 'closed_at' => substr((string)($c['closed_at'] ?? ''), 0, 16), 'status_at' => substr((string)($c['status_at'] ?? ''), 0, 16), 'next_check' => (string)($c['next_check'] ?? ''),
        'rma_no' => (string)($c['rma_no'] ?? ''), 'tracking_no' => (string)($c['tracking_no'] ?? ''), 'cause' => (string)($c['cause'] ?? ''), 'action' => (string)($c['action'] ?? ''), 'parts' => (string)($c['parts'] ?? ''),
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
        'owner_id' => (int)$i['owner_id'], 'owner_name' => (string)$i['owner_name'], 'cause' => (string)($i['cause'] ?? ''), 'action' => (string)($i['action'] ?? '')];
    if ($cases !== null) $o['cases'] = array_map('case_out', $cases);
    return $o;
}
function inc_get($id) { $r = one("SELECT " . INC_COLS . INC_FROM . " WHERE i.id=?", [(int)$id]); if (!$r) fail('지원 건을 찾을 수 없습니다.', 404); return $r; }
function case_get($id) { $r = one("SELECT * FROM mrs_vendor_case WHERE id=?", [(int)$id]); if (!$r) fail('벤더 케이스를 찾을 수 없습니다.', 404); return $r; }
function inc_cases($id) { return all("SELECT * FROM mrs_vendor_case WHERE incident_id=? ORDER BY id", [(int)$id]); }
/* 여러 지원 건의 케이스를 한 번에 (목록용) */
function inc_cases_map($ids) {
    $m = []; if (!$ids) return $m;
    foreach (all("SELECT * FROM mrs_vendor_case WHERE incident_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY id") as $c) $m[(int)$c['incident_id']][] = $c;
    return $m;
}
/* 기타가 아닌 기록을 저장할 때: 붙일 지원 건이 없으면 새로 만듦. 건의 분류 = 이 기록의 분류 */
function inc_create_from($d, $me) {
    return (int)ins('mrs_incident', ['customer_id' => $d['customer_id'], 'site_id' => $d['site_id'], 'equipment_id' => $d['equipment_id'], 'title' => inc_title_from($d['body']), 'kind' => inc_kindv($d['kind']), 'status' => 'open', 'opened_at' => $d['work_at'],
        'owner_id' => $me['id'], 'owner_name' => s($me['full_name'] ?: $me['username'], 100), 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
}
/* 기록의 지원 건·케이스 연결 확인: 같은 고객의 것이어야 함. [incident_id, case_id] */
function inc_link_input($in, $cid) {
    $iid = (int)($in['incident_id'] ?? 0) ?: null; $kid = (int)($in['case_id'] ?? 0) ?: null;
    if ($kid) { $k = one("SELECT incident_id FROM mrs_vendor_case WHERE id=?", [$kid]); if (!$k) fail('벤더 케이스를 찾을 수 없습니다.'); $iid = (int)$k['incident_id']; }
    if ($iid && !one("SELECT id FROM mrs_incident WHERE id=? AND customer_id=?", [$iid, (int)$cid])) fail('이 고객의 지원 건이 아닙니다.');
    return [$iid, $kid];
}
/* 대시보드: 진행 중 장애(오래된 순)와 멈춘 벤더 케이스 */
function inc_dash() {
    if (!has_table('mrs_incident')) return null;
    $rows = all("SELECT " . INC_COLS . INC_FROM . " WHERE i.status='open' ORDER BY i.opened_at, i.id LIMIT 20");
    $cm = inc_cases_map(array_column($rows, 'id'));
    $open = array_map(function ($i) use ($cm) { return inc_out($i, $cm[(int)$i['id']] ?? []); }, $rows);
    $stale = [];
    foreach (all("SELECT k.*, i.title, i.kind inc_kind, c.name customer_name, e.name equipment_name FROM mrs_vendor_case k JOIN mrs_incident i ON i.id=k.incident_id JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_equipment e ON e.id=i.equipment_id WHERE k.status IN ('open','vendor','customer','part') ORDER BY k.status_at, k.id") as $k) {
        $o = case_out($k); if (!$o['stale']) continue;
        $stale[] = $o + ['title' => $k['title'], 'kind' => inc_kindv($k['inc_kind'] ?? ''), 'customer_name' => $k['customer_name'], 'equipment_name' => (string)($k['equipment_name'] ?? '')];
    }
    return ['open_n' => (int)val("SELECT COUNT(*) FROM mrs_incident WHERE status='open'"), 'open' => $open, 'stale' => array_slice($stale, 0, 20), 'stale_n' => count($stale), 'stale_days' => stale_days()];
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
    foreach (all("SELECT k.*, i.title, i.kind inc_kind, c.name customer_name, e.name equipment_name FROM mrs_vendor_case k JOIN mrs_incident i ON i.id=k.incident_id JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_equipment e ON e.id=i.equipment_id$w ORDER BY k.opened_at DESC, k.id DESC LIMIT 2000", $p) as $k) {
        $e['case_list'][] = case_out($k) + ['title' => (string)$k['title'], 'kind_label' => WL_KINDS[inc_kindv($k['inc_kind'] ?? '')], 'customer_name' => (string)$k['customer_name'], 'equipment_name' => (string)($k['equipment_name'] ?? '')];
        $e['cases']++; if ($k['status'] === 'closed') $e['cases_closed']++;
    }
    return $e;
}

function incident_routes($in) {
    /* 목록: status = open(기본) / done / all, 분류(kind)·고객·장비로 거르기. by_kind = 고른 상태 안에서 분류별 건수 */
    route('GET', 'incidents', function () {
        need('customer.view'); $w = []; $p = []; $st = (string)g('status', 'open');
        if (isset(INC_STATUS[$st])) { $w[] = 'i.status=?'; $p[] = $st; }
        $fw = []; $fp = []; // 고객·장비로 거른 조건 (탭의 건수도 같은 조건으로 셈)
        foreach (['customer_id' => 'i.customer_id', 'equipment_id' => 'i.equipment_id'] as $k => $col) if ((int)g($k, 0) > 0) { $w[] = "$col=?"; $p[] = (int)g($k); $fw[] = "$col=?"; $fp[] = (int)g($k); }
        $cnt = function ($st) use ($fw, $fp) { return (int)val("SELECT COUNT(*) FROM mrs_incident i WHERE " . implode(' AND ', array_merge(['i.status=?'], $fw)), array_merge([$st], $fp)); };
        $bk = array_fill_keys(INC_KINDS, 0); foreach (all("SELECT i.kind, COUNT(*) n FROM mrs_incident i" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " GROUP BY i.kind", $p) as $r) $bk[inc_kindv($r['kind'])] += (int)$r['n'];
        $kd = (string)g('kind', ''); if (inc_tracked($kd)) { $w[] = 'i.kind=?'; $p[] = $kd; }
        $ws = $w ? ' WHERE ' . implode(' AND ', $w) : '';
        $rows = all("SELECT " . INC_COLS . INC_FROM . $ws . " ORDER BY " . ($st === 'open' ? 'i.opened_at, i.id' : 'i.opened_at DESC, i.id DESC') . " LIMIT 300", $p);
        $cm = inc_cases_map(array_column($rows, 'id'));
        out(['counts' => ['open' => $cnt('open'), 'done' => $cnt('done')], 'stale_days' => stale_days(), 'by_kind' => $bk, 'kinds' => array_intersect_key(WL_KINDS, array_flip(INC_KINDS)),
            'rows' => array_map(function ($i) use ($cm) { return inc_out($i, $cm[(int)$i['id']] ?? []); }, $rows)]);
    });
    route('GET', 'incidents/(\d+)', function ($id) {
        $me = need('customer.view'); $i = inc_get($id);
        $logs = all("SELECT " . WL_COLS . WL_FROM . " WHERE w.incident_id=? ORDER BY w.work_at DESC, w.id DESC LIMIT 500", [(int)$id]);
        out(inc_out($i, inc_cases($id)) + ['logs' => wl_outs($logs), 'can_write' => in_array('worklog.write', $me['perms'], true), 'prios' => CASE_PRIO, 'case_status' => CASE_STATUS, 'vendor' => CASE_VENDOR, 'stale_days' => stale_days()]);
    });
    route('PUT', 'incidents/(\d+)', function ($id) use ($in) {
        need('worklog.write'); $i = inc_get($id); $t = s($in['title'] ?? '', 200); if ($t === '') fail('제목을 적어 주세요.');
        $d = ['title' => $t, 'updated_at' => now()];
        if (array_key_exists('kind', $in)) { if (!inc_tracked($in['kind'])) fail('분류는 장애지원, 작업지원, 원격지원, 부품교체, 메일대응 중에서 골라 주세요.'); $d['kind'] = (string)$in['kind']; }
        if (array_key_exists('cause', $in)) $d['cause'] = s($in['cause'], 1000); if (array_key_exists('action', $in)) $d['action'] = s($in['action'], 1000);
        upd('mrs_incident', $d, $id); audit('incident.edit', $i['customer_name'], '#' . (int)$id . ' ' . $t); out(inc_out(inc_get($id), inc_cases($id)));
    });
    /* 완료 처리: 엔지니어가 직접 닫음. 닫지 않은 벤더 케이스가 있으면 먼저 종료하라고 알림 */
    route('POST', 'incidents/(\d+)/close', function ($id) use ($in) {
        need('worklog.write'); $i = inc_get($id); if ($i['status'] !== 'open') fail('이미 완료한 지원 건입니다.');
        $n = (int)val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=? AND status<>'closed'", [(int)$id]);
        if ($n) fail("종료하지 않은 벤더 케이스가 {$n}건 있습니다. 케이스를 먼저 종료해 주세요.", 409);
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
        q("UPDATE mrs_worklog SET incident_id=NULL WHERE incident_id=?", [(int)$id]); q("DELETE FROM mrs_incident WHERE id=?", [(int)$id]);
        audit('incident.delete', $i['customer_name'], '#' . (int)$id . ' ' . $i['title'] . ' · 접수 ' . substr((string)$i['opened_at'], 0, 16)); out(['ok' => true]);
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
