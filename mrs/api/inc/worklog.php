<?php
/* 작업 일지 (v31) — 사이트별 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록
   사용자 결정(이동구 2026-12-09): 분류 여섯 가지 / 엔지니어 누구나 쓰고 고치고 지움 / 내부용(고객 보고서에는 넣지 않음)
   / 유지보수 제외·중단 장비와 계약이 끝난 고객도 기록 가능 / 오래된 장비는 장비 설치일(mrs_equipment.installed_at) 기준
   보고서(mrs_report)·점검 이력 대장(mrs_inspect_history)은 건드리지 않습니다. 잠긴 보고서를 바꾸는 길이 없습니다. */
const WL_KINDS = ['fault' => '장애지원', 'work' => '작업지원', 'remote' => '원격지원', 'part' => '부품교체', 'mail' => '메일대응', 'etc' => '기타'];
const WL_PAGE = 50;

function wl_kind($v) { $v = (string)$v; return isset(WL_KINDS[$v]) ? $v : ''; }
/* 날짜 글자 확인: YYYY-MM-DD 만 받음. 틀리면 빈칸 */
function wl_date($v) { $v = trim((string)$v); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) ? $v : ''; }
/* 일시: 'YYYY-MM-DD HH:MM' 또는 'YYYY-MM-DDTHH:MM' (초는 있어도 없어도 됨) → 'YYYY-MM-DD HH:MM:SS'. 틀리면 빈칸 */
function wl_datetime($v) {
    $v = str_replace('T', ' ', trim((string)$v));
    if (!preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m) || wl_date($m[1]) === '') return '';
    if ((int)$m[2] > 23 || (int)$m[3] > 59 || (int)($m[4] ?? 0) > 59) return '';
    return sprintf('%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00');
}
/* 설치일부터 오늘까지: [년, 개월]. 설치일이 없거나 오늘보다 뒤면 null (모르면 빈칸) */
function wl_age($installed, $today = null) {
    $d = wl_date($installed); $t = wl_date($today ?? date('Y-m-d')); if ($d === '' || $t === '' || $d > $t) return null;
    $m = ((int)substr($t, 0, 4) - (int)substr($d, 0, 4)) * 12 + (int)substr($t, 5, 2) - (int)substr($d, 5, 2);
    if ((int)substr($t, 8, 2) < (int)substr($d, 8, 2)) $m--;
    return [intdiv($m, 12), $m % 12];
}
function wl_age_text($installed, $today = null) {
    $a = wl_age($installed, $today); if ($a === null) return '';
    return $a[0] ? ($a[1] ? "{$a[0]}년 {$a[1]}개월" : "{$a[0]}년") : "{$a[1]}개월";
}
/* 기간의 달 목록: ['2026-01', …, '2026-12'] (최대 36달) */
function wl_months($from, $to) {
    $o = []; $y = (int)substr($from, 0, 4); $m = (int)substr($from, 5, 2); $end = substr($to, 0, 7);
    while (count($o) < 36) { $k = sprintf('%04d-%02d', $y, $m); if ($k > $end) break; $o[] = $k; if (++$m > 12) { $m = 1; $y++; } }
    return $o;
}
/* 통계 틀 만들기: 줄(분류·달·건수)을 달 × 분류 표로. 기록이 없는 달도 0 으로 넣어 빠진 달이 보이게 함 */
function wl_month_table($rows, $from, $to) {
    $t = []; foreach (wl_months($from, $to) as $mo) $t[$mo] = array_fill_keys(array_keys(WL_KINDS), 0) + ['total' => 0];
    foreach ($rows as $r) { $mo = (string)$r['mo']; $k = wl_kind($r['kind']); if (!isset($t[$mo]) || $k === '') continue; $t[$mo][$k] += (int)$r['n']; $t[$mo]['total'] += (int)$r['n']; }
    $o = []; foreach ($t as $mo => $v) $o[] = ['month' => $mo] + $v; return $o;
}
/* 조회 조건 → [WHERE 조각, 값]. 통계와 조회, 내려받기가 같은 조건을 씁니다 */
function wl_where($g) {
    $w = ['w.is_auto=0']; $p = []; // 시스템이 남긴 줄(케이스 열림·상태 바꿈)은 조회·통계에서 뺌
    $f = wl_date($g['from'] ?? ''); $t = wl_date($g['to'] ?? '');
    if ($f !== '') { $w[] = 'w.work_at>=?'; $p[] = "$f 00:00:00"; }
    if ($t !== '') { $w[] = 'w.work_at<=?'; $p[] = "$t 23:59:59"; }
    foreach (['customer_id' => 'w.customer_id', 'site_id' => 'w.site_id', 'equipment_id' => 'w.equipment_id', 'user_id' => 'w.created_by'] as $k => $col) if ((int)($g[$k] ?? 0) > 0) { $w[] = "$col=?"; $p[] = (int)$g[$k]; }
    if (($k = wl_kind($g['kind'] ?? '')) !== '') { $w[] = 'w.kind=?'; $p[] = $k; }
    $kw = mb_substr(trim((string)($g['q'] ?? '')), 0, 100);
    if ($kw !== '') { $w[] = '(w.body LIKE ? OR c.name LIKE ? OR e.name LIKE ?)'; array_push($p, "%$kw%", "%$kw%", "%$kw%"); }
    return [' WHERE ' . implode(' AND ', $w), $p];
}
const WL_FROM = " FROM mrs_worklog w JOIN mrs_customer c ON c.id=w.customer_id LEFT JOIN mrs_site s ON s.id=w.site_id LEFT JOIN mrs_equipment e ON e.id=w.equipment_id";
const WL_COLS = "w.*, c.name customer_name, c.contract_ended_at, s.name site_name, e.name equipment_name, e.model equipment_model";
function wl_out($r) {
    return ['id' => (int)$r['id'], 'customer_id' => (int)$r['customer_id'], 'customer_name' => (string)$r['customer_name'], 'customer_ended' => !empty($r['contract_ended_at']),
        'site_id' => $r['site_id'] ? (int)$r['site_id'] : null, 'site_name' => (string)($r['site_name'] ?? ''),
        'equipment_id' => $r['equipment_id'] ? (int)$r['equipment_id'] : null, 'equipment_name' => (string)($r['equipment_name'] ?? ''), 'equipment_model' => (string)($r['equipment_model'] ?? ''),
        'is_auto' => !empty($r['is_auto']), 'incident_id' => !empty($r['incident_id']) ? (int)$r['incident_id'] : null, 'case_id' => !empty($r['case_id']) ? (int)$r['case_id'] : null,
        'kind' => $r['kind'], 'kind_label' => WL_KINDS[$r['kind']] ?? $r['kind'], 'body' => (string)$r['body'], 'work_at' => substr((string)$r['work_at'], 0, 16),
        'created_by' => (int)$r['created_by'], 'created_name' => (string)$r['created_name'], 'created_at' => substr((string)$r['created_at'], 0, 16),
        'edited' => !empty($r['updated_at']) && $r['updated_at'] !== $r['created_at'], 'updated_at' => substr((string)($r['updated_at'] ?? ''), 0, 16)];
}
function wl_get($id) { $r = one("SELECT " . WL_COLS . WL_FROM . " WHERE w.id=?", [(int)$id]); if (!$r) fail('기록을 찾을 수 없습니다.', 404); return $r; }
/* 입력 확인. 고객은 필수, 사이트·장비는 그 고객의 것이어야 함. 장비만 골랐으면 장비의 소속 사이트를 따라감 */
function wl_input($in) {
    $cid = (int)($in['customer_id'] ?? 0); $c = $cid ? one("SELECT id, name FROM mrs_customer WHERE id=?", [$cid]) : null; if (!$c) fail('고객을 골라 주세요.');
    $kind = wl_kind($in['kind'] ?? ''); if ($kind === '') fail('분류를 골라 주세요. (장애지원, 작업지원, 원격지원, 부품교체, 메일대응, 기타)');
    $body = s($in['body'] ?? '', 5000); if ($body === '') fail('내용을 적어 주세요.');
    $at = wl_datetime($in['work_at'] ?? ''); if ($at === '') fail('일시를 확인해 주세요. (예: 2026-12-09 14:30)');
    if ($at > date('Y-m-d H:i:s', time() + 600)) fail('일시는 지금보다 뒤일 수 없습니다.');
    $eid = (int)($in['equipment_id'] ?? 0) ?: null; $sid = (int)($in['site_id'] ?? 0) ?: null;
    if ($eid) { $e = one("SELECT id, site_id FROM mrs_equipment WHERE id=? AND customer_id=?", [$eid, $cid]); if (!$e) fail('이 고객의 장비가 아닙니다.'); if (!$sid && $e['site_id']) $sid = (int)$e['site_id']; }
    if ($sid && !one("SELECT id FROM mrs_site WHERE id=? AND customer_id=?", [$sid, $cid])) fail('이 고객의 사이트가 아닙니다.');
    [$iid, $kid] = inc_link_input($in, $cid); // 장애 건·벤더 케이스에 덧붙이는 줄 (v32)
    return [['customer_id' => $cid, 'site_id' => $sid, 'equipment_id' => $eid, 'kind' => $kind, 'body' => $body, 'work_at' => $at, 'incident_id' => $iid, 'case_id' => $kid], $c];
}
/* 장비 한 대의 작업 일지 (장비 이력 화면용, 최근 것이 위) */
function wl_for_equipment($eid, $limit = 50) {
    if (!has_table('mrs_worklog')) return ['total' => 0, 'rows' => [], 'by_kind' => (object)[]];
    $rows = all("SELECT " . WL_COLS . WL_FROM . " WHERE w.equipment_id=? AND w.is_auto=0 ORDER BY w.work_at DESC, w.id DESC LIMIT " . (int)$limit, [(int)$eid]);
    $bk = []; foreach (all("SELECT kind, COUNT(*) n FROM mrs_worklog WHERE equipment_id=? AND is_auto=0 GROUP BY kind", [(int)$eid]) as $r) $bk[$r['kind']] = (int)$r['n'];
    return ['total' => array_sum($bk), 'rows' => array_map('wl_out', $rows), 'by_kind' => (object)$bk];
}
/* 대시보드: 오늘 내가 적은 기록(최근 5줄)과 이번 달 전체 건수 */
function wl_dash($me) {
    if (!has_table('mrs_worklog')) return null;
    $rows = all("SELECT " . WL_COLS . WL_FROM . " WHERE w.created_by=? AND w.work_at>=? AND w.is_auto=0 ORDER BY w.work_at DESC, w.id DESC LIMIT 5", [$me['id'], today() . ' 00:00:00']);
    return ['incidents' => inc_dash(), 'can_write' => in_array('worklog.write', $me['perms'], true), 'today_mine' => array_map('wl_out', $rows),
        'today_mine_n' => (int)val("SELECT COUNT(*) FROM mrs_worklog WHERE created_by=? AND work_at>=? AND is_auto=0", [$me['id'], today() . ' 00:00:00']),
        'month_n' => (int)val("SELECT COUNT(*) FROM mrs_worklog WHERE work_at>=? AND is_auto=0", [date('Y-m') . '-01 00:00:00'])];
}

function worklog_routes($in) {
    /* 입력 화면에 필요한 것: 분류, 고객 목록(계약 끝난 고객 포함), 내가 최근에 적은 곳 */
    route('GET', 'worklog/options', function () {
        $me = need('customer.view');
        $cs = all("SELECT c.id, c.name, c.contract_ended_at FROM mrs_customer c ORDER BY CASE WHEN c.contract_ended_at IS NULL OR c.contract_ended_at='' THEN 0 ELSE 1 END, c.name");
        $rec = []; $seen = [];
        foreach (all("SELECT w.customer_id, w.site_id, c.name customer_name, s.name site_name FROM mrs_worklog w JOIN mrs_customer c ON c.id=w.customer_id LEFT JOIN mrs_site s ON s.id=w.site_id WHERE w.created_by=? AND w.is_auto=0 ORDER BY w.id DESC LIMIT 60", [$me['id']]) as $r) {
            $k = $r['customer_id'] . ':' . (int)$r['site_id']; if (isset($seen[$k])) continue; $seen[$k] = 1;
            $rec[] = ['customer_id' => (int)$r['customer_id'], 'site_id' => $r['site_id'] ? (int)$r['site_id'] : null, 'customer_name' => $r['customer_name'], 'site_name' => (string)($r['site_name'] ?? '')];
            if (count($rec) >= 5) break;
        }
        out(['kinds' => WL_KINDS, 'can_write' => in_array('worklog.write', $me['perms'], true),
            'customers' => array_map(function ($c) { return ['id' => (int)$c['id'], 'name' => $c['name'], 'ended' => !empty($c['contract_ended_at'])]; }, $cs), 'recent' => $rec,
            'users' => array_map(function ($u) { return ['id' => (int)$u['id'], 'name' => $u['full_name'] ?: $u['username']]; }, all("SELECT id, username, full_name FROM mrs_user WHERE id IN (SELECT DISTINCT created_by FROM mrs_worklog) ORDER BY full_name, username"))]);
    });
    /* 고른 고객의 사이트와 장비 (파기한 장비는 빼고, 유지보수 제외·중단 장비는 넣음) */
    route('GET', 'worklog/options/(\d+)', function ($cid) {
        need('customer.view'); if (!one("SELECT id FROM mrs_customer WHERE id=?", [$cid])) fail('고객을 찾을 수 없습니다.', 404);
        $eq = all("SELECT id, name, model, site_id, maint_off_at, installed_at FROM mrs_equipment WHERE customer_id=? AND (disposed_at IS NULL OR disposed_at='') ORDER BY name", [$cid]);
        $inc = all("SELECT " . INC_COLS . INC_FROM . " WHERE i.customer_id=? AND i.status='open' ORDER BY i.opened_at DESC, i.id DESC LIMIT 30", [$cid]);
        out(['incidents' => array_map('inc_out', $inc), 'sites' => array_map(function ($s) { return ['id' => (int)$s['id'], 'name' => $s['name']]; }, all("SELECT id, name FROM mrs_site WHERE customer_id=? ORDER BY id", [$cid])),
            'equipment' => array_map(function ($e) { return ['id' => (int)$e['id'], 'name' => $e['name'], 'model' => (string)$e['model'], 'site_id' => $e['site_id'] ? (int)$e['site_id'] : null, 'maint_off' => !empty($e['maint_off_at'])]; }, $eq)]);
    });
    /* 조회: 기간·고객·사이트·장비·분류·작성자·찾는 말. 한 번에 50줄 */
    route('GET', 'worklog', function () {
        need('customer.view'); [$w, $p] = wl_where($_GET); $page = max(1, (int)g('page', 1));
        $total = (int)val("SELECT COUNT(*)" . WL_FROM . $w, $p);
        $rows = all("SELECT " . WL_COLS . WL_FROM . $w . " ORDER BY w.work_at DESC, w.id DESC LIMIT " . WL_PAGE . " OFFSET " . (($page - 1) * WL_PAGE), $p);
        $bk = array_fill_keys(array_keys(WL_KINDS), 0); foreach (all("SELECT w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY w.kind", $p) as $r) if (isset($bk[$r['kind']])) $bk[$r['kind']] = (int)$r['n'];
        out(['total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / WL_PAGE)), 'by_kind' => $bk, 'rows' => array_map('wl_out', $rows)]);
    });
    route('GET', 'worklog/(\d+)', function ($id) { need('customer.view'); out(wl_out(wl_get($id))); });
    route('POST', 'worklog', function () use ($in) {
        $me = need('worklog.write'); [$d, $c] = wl_input($in);
        if ($d['kind'] === 'fault' && !$d['incident_id']) $d['incident_id'] = inc_create_from($d, $me); // 장애지원 기록 = 장애 건 '진행 중' 시작
        $id = ins('mrs_worklog', $d + ['created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
        audit('worklog.add', $c['name'], WL_KINDS[$d['kind']] . ' · ' . mb_substr($d['body'], 0, 80)); out(wl_out(wl_get($id)));
    });
    route('PUT', 'worklog/(\d+)', function ($id) use ($in) {
        $me = need('worklog.write'); $old = wl_get($id); [$d, $c] = wl_input($in);
        if (!array_key_exists('incident_id', $in) && !array_key_exists('case_id', $in) && (int)$old['customer_id'] === $d['customer_id']) { $d['incident_id'] = $old['incident_id'] ?: null; $d['case_id'] = $old['case_id'] ?: null; } // 화면이 연결을 안 보내면 그대로 둠
        if ($d['kind'] === 'fault' && !$d['incident_id']) $d['incident_id'] = inc_create_from($d, $me);
        upd('mrs_worklog', $d + ['updated_by' => $me['id'], 'updated_at' => now()], $id);
        audit('worklog.edit', $c['name'], '#' . (int)$id . ' ' . WL_KINDS[$d['kind']] . ($old['body'] !== $d['body'] ? ' · 예전 내용: ' . mb_substr((string)$old['body'], 0, 200) : '')); out(wl_out(wl_get($id)));
    });
    /* 지우기: 엔지니어 누구나 가능. 지운 내용은 감사 기록에 남깁니다 */
    route('DELETE', 'worklog/(\d+)', function ($id) {
        need('worklog.write'); $r = wl_get($id); q("DELETE FROM mrs_worklog WHERE id=?", [(int)$id]);
        // 장애 건을 시작한 기록을 잘못 적어 지운 경우: 남은 기록도 벤더 케이스도 없으면 빈 장애 건도 함께 지움
        if (!empty($r['incident_id']) && !val("SELECT COUNT(*) FROM mrs_worklog WHERE incident_id=?", [(int)$r['incident_id']]) && !val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=?", [(int)$r['incident_id']])) {
            q("DELETE FROM mrs_incident WHERE id=?", [(int)$r['incident_id']]); audit('incident.delete', $r['customer_name'], '#' . (int)$r['incident_id'] . ' 기록이 모두 지워져 함께 지움');
        }
        audit('worklog.delete', $r['customer_name'], '#' . (int)$id . ' ' . (WL_KINDS[$r['kind']] ?? $r['kind']) . ' ' . substr((string)$r['work_at'], 0, 16) . ' · ' . mb_substr((string)$r['body'], 0, 300) . ' · 작성 ' . $r['created_name']);
        out(['ok' => true]);
    });
    /* 통계: 기간 안의 분류별 건수, 달 × 분류, 고객별·장비별·작성자별 순위. 기간을 안 주면 올해 1월 1일부터 오늘 */
    route('GET', 'worklog/stats', function () {
        need('customer.view'); $g = $_GET;
        $g['from'] = wl_date($g['from'] ?? '') ?: date('Y') . '-01-01'; $g['to'] = wl_date($g['to'] ?? '') ?: today();
        if ($g['from'] > $g['to']) fail('기간의 시작이 끝보다 뒤입니다.');
        [$w, $p] = wl_where($g);
        $bk = array_fill_keys(array_keys(WL_KINDS), 0); foreach (all("SELECT w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY w.kind", $p) as $r) if (isset($bk[$r['kind']])) $bk[$r['kind']] = (int)$r['n'];
        $months = wl_month_table(all("SELECT SUBSTR(w.work_at,1,7) mo, w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY SUBSTR(w.work_at,1,7), w.kind", $p), $g['from'], $g['to']);
        $kcols = implode(', ', array_map(function ($k) { return "SUM(CASE WHEN w.kind='$k' THEN 1 ELSE 0 END) k_$k"; }, array_keys(WL_KINDS)));
        $pack = function ($rows, $extra) { return array_map(function ($r) use ($extra) { $o = $extra($r) + ['total' => (int)$r['n']]; foreach (array_keys(WL_KINDS) as $k) $o[$k] = (int)$r["k_$k"]; return $o; }, $rows); };
        $byC = all("SELECT w.customer_id id, c.name, COUNT(*) n, $kcols" . WL_FROM . $w . " GROUP BY w.customer_id, c.name ORDER BY n DESC, c.name LIMIT 30", $p);
        $byE = all("SELECT w.equipment_id id, e.name, e.model, e.installed_at, c.name cname, COUNT(*) n, $kcols" . WL_FROM . $w . " AND w.equipment_id IS NOT NULL GROUP BY w.equipment_id, e.name, e.model, e.installed_at, c.name ORDER BY k_fault DESC, n DESC, e.name LIMIT 30", $p);
        $byU = all("SELECT w.created_by id, w.created_name name, COUNT(*) n, $kcols" . WL_FROM . $w . " GROUP BY w.created_by, w.created_name ORDER BY n DESC, w.created_name LIMIT 50", $p);
        out(['from' => $g['from'], 'to' => $g['to'], 'total' => array_sum($bk), 'kinds' => WL_KINDS, 'by_kind' => $bk, 'months' => $months,
            'customers' => $pack($byC, function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name']]; }),
            'equipment' => $pack($byE, function ($r) { return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'model' => (string)$r['model'], 'customer_name' => $r['cname'], 'installed_at' => (string)($r['installed_at'] ?? ''), 'age' => wl_age_text($r['installed_at'] ?? '')]; }),
            'users' => $pack($byU, function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name']]; })]);
    });
    /* 조회 결과를 엑셀로 (내부용). 조건은 조회와 같고 최대 5,000줄 */
    route('GET', 'worklog/export', function () {
        $me = need('customer.view'); [$w, $p] = wl_where($_GET);
        $rows = all("SELECT " . WL_COLS . WL_FROM . $w . " ORDER BY w.work_at DESC, w.id DESC LIMIT 5000", $p);
        $x = new Xlsx(); $ws = $x->sheet('작업 일지'); $ws->widths = [1 => 17, 2 => 11, 3 => 22, 4 => 16, 5 => 20, 6 => 60, 7 => 12];
        $f = wl_date(g('from')); $t = wl_date(g('to'));
        $r = x_title($x, $ws, '작업 일지', '내부용 · ' . ($f || $t ? ($f ?: '처음') . ' ~ ' . ($t ?: '오늘') : '전체 기간') . ' · ' . count($rows) . '건 · 내려받은 때 ' . now() . ' · ' . ($me['full_name'] ?: $me['username']), 7);
        $tb = [['일시', '분류', '고객', '사이트', '장비', '내용', '작성자']];
        foreach ($rows as $l) $tb[] = [substr((string)$l['work_at'], 0, 16), WL_KINDS[$l['kind']] ?? $l['kind'], (string)$l['customer_name'], (string)($l['site_name'] ?? ''), (string)($l['equipment_name'] ?? ''), ['v' => (string)$l['body'], 'align' => 'l'], (string)$l['created_name']];
        x_table($x, $ws, $r, $tb);
        $tmp = tempnam(sys_get_temp_dir(), 'wl'); $x->save($tmp); register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
        audit('worklog.export', '', count($rows) . '건');
        send_file($tmp, '작업일지_' . date('Ymd') . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    });
}
