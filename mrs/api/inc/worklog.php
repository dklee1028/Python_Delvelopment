<?php
/* 작업 일지 (v31) — 사이트별 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록
   사용자 결정(이동구 2026-12-09): 분류 여섯 가지 / 엔지니어 누구나 쓰고 고치고 지움 / 내부용(고객 보고서에는 넣지 않음)
   / 유지보수 제외·중단 장비와 계약이 끝난 고객도 기록 가능 / 오래된 장비는 장비 설치일(mrs_equipment.installed_at) 기준
   보고서(mrs_report)·점검 이력 대장(mrs_inspect_history)은 건드리지 않습니다. 잠긴 보고서를 바꾸는 길이 없습니다. */
const WL_KINDS = ['fault' => '장애지원', 'work' => '작업지원', 'remote' => '원격지원', 'part' => '부품교체', 'mail' => '메일대응', 'regular' => '정기점검', 'special' => '특별점검', 'etc' => '기타'];
const WL_PAGE = 50;

/* ---------- 장비 여러 대 (v38) ----------
   기록·지원 건이 고른 장비를 모두 담는 표: mrs_worklog_equipment(worklog_id) · mrs_incident_equipment(incident_id). 순서는 고른 순서(id 순).
   equipment_id 칸에는 첫 장비를 그대로 둬 예전 화면·엑셀이 그대로 돕니다. 시스템이 남긴 자동 줄은 장비 표에 넣지 않습니다. */
const WL_EQ_MAX = 60;
/* 입력에서 장비 번호들을 읽음: equipment_ids(여러 대) 가 있으면 그것, 없으면 예전처럼 equipment_id 한 대. 모두 그 고객의 장비여야 함 */
function wl_eq_input($in, $cid) {
    $raw = array_key_exists('equipment_ids', $in) && is_array($in['equipment_ids']) ? $in['equipment_ids'] : [($in['equipment_id'] ?? 0)];
    $ids = array_values(array_unique(array_filter(array_map('intval', $raw)))); if (count($ids) > WL_EQ_MAX) fail('장비는 한 번에 ' . WL_EQ_MAX . '대까지 고를 수 있습니다.');
    if (!$ids) return [[], null];
    $rows = []; foreach (all("SELECT id, site_id FROM mrs_equipment WHERE customer_id=? AND id IN (" . implode(',', $ids) . ")", [(int)$cid]) as $e) $rows[(int)$e['id']] = $e;
    if (count($rows) !== count($ids)) fail('이 고객의 장비가 아닙니다.');
    $sites = array_values(array_unique(array_map(function ($id) use ($rows) { return (int)$rows[$id]['site_id']; }, $ids)));
    return [$ids, count($sites) === 1 && $sites[0] ? $sites[0] : null]; // 고른 장비가 모두 같은 사이트일 때만 그 사이트를 따라감
}
function wl_eq_has($t) { static $h = []; return $h[$t] ??= has_table($t); }
function wl_eq_set($table, $col, $id, $ids) {
    if (!wl_eq_has($table)) return;
    q("DELETE FROM $table WHERE $col=?", [(int)$id]); foreach ($ids as $e) ins($table, [$col => (int)$id, 'equipment_id' => (int)$e]);
}
/* 여러 줄(건)의 장비를 한 번에: [번호 => [{id,name,model,maint_off}]] */
function wl_eq_map($table, $col, $ids) {
    $m = []; $ids = array_values(array_unique(array_filter(array_map('intval', $ids)))); if (!$ids || !wl_eq_has($table)) return $m;
    foreach (all("SELECT x.$col pid, e.id, e.name, e.model, e.maint_off_at, e.serial, e.os_version, e.site_id, st.name site_name FROM $table x JOIN mrs_equipment e ON e.id=x.equipment_id LEFT JOIN mrs_site st ON st.id=e.site_id WHERE x.$col IN (" . implode(',', $ids) . ") ORDER BY x.id") as $r)
        $m[(int)$r['pid']][] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'model' => (string)$r['model'], 'maint_off' => !empty($r['maint_off_at']), 'serial' => (string)($r['serial'] ?? ''), 'os' => (string)($r['os_version'] ?? ''), 'site_id' => !empty($r['site_id']) ? (int)$r['site_id'] : null, 'site_name' => (string)($r['site_name'] ?? '')];
    return $m;
}
/* 화면용 장비 칸: 표에 담긴 것이 있으면 그것, 없으면(예전 자료·자동 줄) 대표 장비 한 대 */
function wl_eq_fields($list, $o) {
    if (!$list && !empty($o['equipment_id']) && (string)($o['equipment_name'] ?? '') !== '') $list = [['id' => (int)$o['equipment_id'], 'name' => (string)$o['equipment_name'], 'model' => (string)($o['equipment_model'] ?? ''), 'maint_off' => false]];
    return ['equipments' => $list, 'equipment_ids' => array_column($list, 'id'), 'equipment_names' => implode(', ', array_column($list, 'name'))] + wl_sites_of($list, $o);
}
/* 기록(건)의 사이트 (사용자 지시 2026-12-10 "사이트별로도 이력이 남아야"): 따로 저장하지 않고, 고른 장비가 있는 사이트 전부 + 기록에 적힌 사이트.
   장비를 두 사이트에서 골랐으면 두 사이트의 이력에 모두 나옵니다. 장비 없이 적은 기록은 고른 사이트 한 곳 */
function wl_sites_of($list, $o) {
    $s = []; if (!empty($o['site_id']) && (string)($o['site_name'] ?? '') !== '') $s[(int)$o['site_id']] = (string)$o['site_name'];
    foreach ($list as $e) if (!empty($e['site_id']) && (string)($e['site_name'] ?? '') !== '') $s[(int)$e['site_id']] ??= (string)$e['site_name'];
    $out = []; foreach ($s as $id => $n) $out[] = ['id' => $id, 'name' => $n];
    return ['sites' => $out, 'site_names' => implode(', ', array_values($s))];
}
/* 거르기: 그 사이트의 기록 = 기록에 적힌 사이트이거나, 고른 장비(대표 장비 포함) 가운데 그 사이트의 장비가 있는 것. 값은 같은 사이트 번호 세 번 */
function wl_site_where($alias = 'w') {
    return "($alias.site_id=? OR EXISTS (SELECT 1 FROM mrs_equipment q1 WHERE q1.id=$alias.equipment_id AND q1.site_id=?) OR " . (wl_eq_has('mrs_worklog_equipment') ? "EXISTS (SELECT 1 FROM mrs_worklog_equipment x1 JOIN mrs_equipment q2 ON q2.id=x1.equipment_id WHERE x1.worklog_id=$alias.id AND q2.site_id=?)" : "0=?") . ")";
}
/* 기록 ↔ 사이트 짝 (겹침 없이). 통계의 사이트별 집계가 씀 */
const WL_SITE_PAIRS = "(SELECT x1.worklog_id, q2.site_id FROM mrs_worklog_equipment x1 JOIN mrs_equipment q2 ON q2.id=x1.equipment_id WHERE q2.site_id IS NOT NULL UNION SELECT w1.id, w1.site_id FROM mrs_worklog w1 WHERE w1.site_id IS NOT NULL UNION SELECT w2.id, q1.site_id FROM mrs_worklog w2 JOIN mrs_equipment q1 ON q1.id=w2.equipment_id WHERE q1.site_id IS NOT NULL)";
/* 거르기: 그 장비가 들어간 기록(건). 장비 표와 대표 장비 칸을 함께 봄 */
function wl_eq_where($table, $col, $alias) { return wl_eq_has($table) ? "($alias.equipment_id=? OR EXISTS (SELECT 1 FROM $table x WHERE x.$col=$alias.id AND x.equipment_id=?))" : "($alias.equipment_id=? OR 0=?)"; }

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
/* 기간의 달 목록: ['2026-01', …, '2026-12'] (최대 120달 = 10년) */
function wl_months($from, $to) {
    $o = []; $y = (int)substr($from, 0, 4); $m = (int)substr($from, 5, 2); $end = substr($to, 0, 7);
    while (count($o) < 120) { $k = sprintf('%04d-%02d', $y, $m); if ($k > $end) break; $o[] = $k; if (++$m > 12) { $m = 1; $y++; } }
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
    foreach (['customer_id' => 'w.customer_id', 'user_id' => 'w.created_by'] as $k => $col) if ((int)($g[$k] ?? 0) > 0) { $w[] = "$col=?"; $p[] = (int)$g[$k]; }
    if (($sid = (int)($g['site_id'] ?? 0)) > 0) { $w[] = wl_site_where('w'); array_push($p, $sid, $sid, $sid); } // 사이트가 섞인 기록도 그 사이트로 찾음
    if ((int)($g['equipment_id'] ?? 0) > 0) { $w[] = wl_eq_where('mrs_worklog_equipment', 'worklog_id', 'w'); $p[] = (int)$g['equipment_id']; $p[] = (int)$g['equipment_id']; } // 여러 대를 고른 기록도 그 장비로 찾음 (v38)
    if (($k = wl_kind($g['kind'] ?? '')) !== '') { $w[] = 'w.kind=?'; $p[] = $k; }
    $kw = mb_substr(trim((string)($g['q'] ?? '')), 0, 100);
    if ($kw !== '') { $lk = '%' . strtr($kw, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; // 찾는 말 속의 % 와 _ 는 글자 그대로 찾음
        $w[] = "(w.body LIKE ? ESCAPE '!' OR c.name LIKE ? ESCAPE '!' OR e.name LIKE ? ESCAPE '!')"; array_push($p, $lk, $lk, $lk); }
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
    $kind = wl_kind($in['kind'] ?? ''); if ($kind === '') fail('분류를 골라 주세요. (장애지원, 작업지원, 원격지원, 부품교체, 메일대응, 기타 · 정기점검과 특별점검은 [점검 시작]에서)');
    $body = s($in['body'] ?? '', 5000); if ($body === '') fail('내용을 적어 주세요.');
    $at = wl_datetime($in['work_at'] ?? ''); if ($at === '') fail('일시를 확인해 주세요. (예: 2026-12-09 14:30)');
    if ($at > date('Y-m-d H:i:s', time() + 600)) fail('일시는 지금보다 뒤일 수 없습니다.');
    $sid = (int)($in['site_id'] ?? 0) ?: null;
    [$eids, $esite] = wl_eq_input($in, $cid); $eid = $eids ? $eids[0] : null; if (!$sid && $esite) $sid = $esite;
    if ($sid && !one("SELECT id FROM mrs_site WHERE id=? AND customer_id=?", [$sid, $cid])) fail('이 고객의 사이트가 아닙니다.');
    [$iid, $kid] = inc_link_input($in, $cid); // 지원 건·벤더 케이스에 덧붙이는 줄 (v32)
    return [['customer_id' => $cid, 'site_id' => $sid, 'equipment_id' => $eid, 'kind' => $kind, 'body' => $body, 'work_at' => $at, 'incident_id' => $iid, 'case_id' => $kid], $c, $eids];
}
/* 장비 한 대의 작업 일지 (장비 이력 화면용, 최근 것이 위) */
function wl_for_equipment($eid, $limit = 50) {
    if (!has_table('mrs_worklog')) return ['total' => 0, 'rows' => [], 'by_kind' => (object)[]];
    $rows = all("SELECT " . WL_COLS . WL_FROM . " WHERE " . wl_eq_where('mrs_worklog_equipment', 'worklog_id', 'w') . " AND w.is_auto=0 ORDER BY w.work_at DESC, w.id DESC LIMIT " . (int)$limit, [(int)$eid, (int)$eid]);
    $bk = []; foreach (all("SELECT w.kind, COUNT(*) n FROM mrs_worklog w WHERE " . wl_eq_where('mrs_worklog_equipment', 'worklog_id', 'w') . " AND w.is_auto=0 GROUP BY w.kind", [(int)$eid, (int)$eid]) as $r) $bk[$r['kind']] = (int)$r['n'];
    return ['total' => array_sum($bk), 'rows' => wl_outs($rows), 'by_kind' => (object)$bk];
}
/* 대시보드: 오늘 내가 적은 기록(최근 5줄)과 이번 달 전체 건수 */
function wl_dash($me) {
    if (!has_table('mrs_worklog')) return null;
    $rows = all("SELECT " . WL_COLS . WL_FROM . " WHERE w.created_by=? AND w.work_at>=? AND w.is_auto=0 ORDER BY w.work_at DESC, w.id DESC LIMIT 5", [$me['id'], today() . ' 00:00:00']);
    return ['incidents' => inc_dash(), 'can_write' => in_array('worklog.write', $me['perms'], true), 'today_mine' => wl_outs($rows),
        'today_mine_n' => (int)val("SELECT COUNT(*) FROM mrs_worklog WHERE created_by=? AND work_at>=? AND is_auto=0", [$me['id'], today() . ' 00:00:00']),
        'month_n' => (int)val("SELECT COUNT(*) FROM mrs_worklog WHERE work_at>=? AND is_auto=0", [date('Y-m') . '-01 00:00:00'])];
}

/* 고객 고르기 목록: 내가 정 담당인 고객은 main = true (정이 아닌 고객은 자동으로 부), 사이트 이름으로도 찾을 수 있게 사이트를 붙임 */
function wl_customers($cs, $me) {
    $main = []; if (has_table('mrs_customer_assign')) foreach (all("SELECT customer_id FROM mrs_customer_assign WHERE kind='main' AND user_id=?", [(int)$me['id']]) as $a) $main[(int)$a['customer_id']] = true;
    $sites = []; foreach (all("SELECT id, customer_id, name FROM mrs_site ORDER BY id") as $s) $sites[(int)$s['customer_id']][] = ['id' => (int)$s['id'], 'name' => $s['name']];
    return array_map(function ($c) use ($main, $sites) { return ['id' => (int)$c['id'], 'name' => $c['name'], 'ended' => !empty($c['contract_ended_at']), 'main' => isset($main[(int)$c['id']]), 'sites' => $sites[(int)$c['id']] ?? []]; }, $cs);
}
/* 통계 (화면과 기간 보고가 같이 씀). 기록된 것만 셈 */
function wl_stats($g) {
    $g['from'] = wl_date($g['from'] ?? '') ?: date('Y') . '-01-01'; $g['to'] = wl_date($g['to'] ?? '') ?: today();
    if ($g['from'] > $g['to']) fail('기간의 시작이 끝보다 뒤입니다.');
    $g = ['from' => $g['from'], 'to' => $g['to'], 'customer_id' => (int)($g['customer_id'] ?? 0), 'user_id' => (int)($g['user_id'] ?? 0)]; // user_id = 엔지니어 한 사람만 (기록은 작성자, 지원 건은 담당자 기준)
    [$w, $p] = wl_where($g);
    $bk = array_fill_keys(array_keys(WL_KINDS), 0); foreach (all("SELECT w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY w.kind", $p) as $r) if (isset($bk[$r['kind']])) $bk[$r['kind']] = (int)$r['n'];
    $months = wl_month_table(all("SELECT SUBSTR(w.work_at,1,7) mo, w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY SUBSTR(w.work_at,1,7), w.kind", $p), $g['from'], $g['to']);
    $kcols = implode(', ', array_map(function ($k) { return "SUM(CASE WHEN w.kind='$k' THEN 1 ELSE 0 END) k_$k"; }, array_keys(WL_KINDS)));
    $pack = function ($rows, $extra) { return array_map(function ($r) use ($extra) { $o = $extra($r) + ['total' => (int)$r['n']]; foreach (array_keys(WL_KINDS) as $k) $o[$k] = (int)$r["k_$k"]; return $o; }, $rows); };
    $byC = all("SELECT w.customer_id id, c.name, COUNT(*) n, $kcols" . WL_FROM . $w . " GROUP BY w.customer_id, c.name ORDER BY n DESC, c.name LIMIT 200", $p);
    // 장비별: 그 장비가 들어간 기록 수. 한 기록에 장비를 여러 대 골랐으면 장비마다 한 번씩 세므로 장비별 합은 전체 기록 수보다 클 수 있음 (v38)
    $WE = " FROM mrs_worklog w JOIN mrs_customer c ON c.id=w.customer_id JOIN (SELECT worklog_id, equipment_id FROM mrs_worklog_equipment UNION SELECT id, equipment_id FROM mrs_worklog WHERE equipment_id IS NOT NULL AND is_auto=0) x ON x.worklog_id=w.id JOIN mrs_equipment e ON e.id=x.equipment_id";
    $byE = all("SELECT x.equipment_id id, e.name, e.model, e.installed_at, e.site_id, w.customer_id, c.name cname, COUNT(*) n, $kcols" . $WE . $w . " GROUP BY x.equipment_id, e.name, e.model, e.installed_at, e.site_id, w.customer_id, c.name ORDER BY k_fault DESC, n DESC, e.name LIMIT 200", $p);
    // 사이트별: 그 사이트의 기록 수 (고른 장비의 사이트 전부 + 기록에 적힌 사이트). 두 사이트에 걸친 기록은 사이트마다 한 번씩 세므로 사이트별 합은 고객 합계보다 클 수 있음
    $WS = " FROM mrs_worklog w JOIN mrs_customer c ON c.id=w.customer_id JOIN " . WL_SITE_PAIRS . " x ON x.worklog_id=w.id JOIN mrs_site s ON s.id=x.site_id LEFT JOIN mrs_equipment e ON e.id=w.equipment_id";
    $byS = wl_eq_has('mrs_worklog_equipment') ? all("SELECT x.site_id id, s.name, w.customer_id, c.name cname, COUNT(*) n, $kcols" . $WS . $w . " GROUP BY x.site_id, s.name, w.customer_id, c.name ORDER BY c.name, s.name LIMIT 500", $p) : [];
    $noS = wl_eq_has('mrs_worklog_equipment') ? all("SELECT w.customer_id id, COUNT(*) n, $kcols" . WL_FROM . $w . " AND NOT EXISTS (SELECT 1 FROM " . WL_SITE_PAIRS . " x WHERE x.worklog_id=w.id) GROUP BY w.customer_id", $p) : [];
    $byU = all("SELECT w.created_by id, w.created_name name, COUNT(*) n, COUNT(DISTINCT w.customer_id) nc, MAX(w.work_at) last_at, $kcols" . WL_FROM . $w . " GROUP BY w.created_by, w.created_name ORDER BY n DESC, w.created_name LIMIT 100", $p);
    $inc = inc_stats($g['from'], $g['to'], $g['customer_id'], $g['user_id']);
    /* 엔지니어별 지원 현황: 기록 수(작성자)에 맡은 지원 건(담당자)의 접수·완료·진행 중·평균 걸린 시간을 붙임. 기록 없이 건만 맡은 사람도 줄에 넣음 */
    $users = $pack($byU, function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'customers' => (int)$r['nc'], 'last_at' => substr((string)$r['last_at'], 0, 10)]; });
    $ui = []; foreach ($inc['list'] as $i) { $u = &$ui[$i['owner_id']]; if (!$u) $u = ['name' => $i['owner_name'], 'opened' => 0, 'done' => 0, 'open' => 0, 'spans' => []]; $u['opened']++; if ($i['status'] === 'done') { $u['done']++; $u['spans'][] = $i['span_sec']; } else $u['open']++; unset($u); }
    foreach ($users as &$u) { $x = $ui[$u['id']] ?? null; unset($ui[$u['id']]); $u += ['inc_opened' => $x ? $x['opened'] : 0, 'inc_done' => $x ? $x['done'] : 0, 'inc_open' => $x ? $x['open'] : 0, 'inc_avg' => $x ? inc_avg_span($x['spans']) : '']; } unset($u);
    foreach ($ui as $id => $x) $users[] = ['id' => (int)$id, 'name' => $x['name'], 'customers' => 0, 'last_at' => '', 'total' => 0] + array_fill_keys(array_keys(WL_KINDS), 0) + ['inc_opened' => $x['opened'], 'inc_done' => $x['done'], 'inc_open' => $x['open'], 'inc_avg' => inc_avg_span($x['spans'])];
    /* 장비별 장애 현황: 이 기간에 접수한 장애지원 건을 장비별로. 벤더 케이스는 그 건에 붙은 것, 부품교체는 그 장비의 부품교체 기록 수 */
    $ef = []; $noEq = 0; $partN = []; foreach ($byE as $r) $partN[(int)$r['id']] = (int)$r['k_part'];
    $eqInfo = []; // 건의 둘째 장비부터는 설치일을 따로 읽음
    foreach ($inc['list'] as $i) { if ($i['kind'] !== 'fault') continue; if (!$i['equipment_ids']) { $noEq++; continue; }
        foreach ($i['equipments'] as $q) { // 장비를 여러 대 고른 장애 건은 장비마다 한 건씩 셈 (그 장비가 들어간 건 수)
            if ($q['id'] === $i['equipment_id']) $inst = $i['equipment_installed']; else { $eqInfo[$q['id']] ??= (string)val("SELECT installed_at FROM mrs_equipment WHERE id=?", [$q['id']]); $inst = $eqInfo[$q['id']]; }
            $u = &$ef[$q['id']]; if (!$u) $u = ['id' => $q['id'], 'name' => $q['name'], 'model' => $q['model'], 'customer_name' => $i['customer_name'], 'installed_at' => $inst, 'age' => wl_age_text($inst), 'n' => 0, 'open' => 0, 'done' => 0, 'cases' => 0, 'last_at' => '', 'spans' => []];
            $u['n']++; $u['cases'] += count(array_filter($i['cases'] ?? [], function ($k) use ($q, $i) { return ($k['equipment_id'] ?? null) ? $k['equipment_id'] === $q['id'] : $q['id'] === $i['equipment_id'] || count($i['equipment_ids']) === 1; }));
            if ($i['status'] === 'done') { $u['done']++; $u['spans'][] = $i['span_sec']; } else $u['open']++; $u['last_at'] = max($u['last_at'], substr($i['opened_at'], 0, 10)); unset($u); } }
    $ef = array_values(array_map(function ($u) use ($partN) { $u['avg_span'] = inc_avg_span($u['spans']); unset($u['spans']); $u['parts'] = $partN[$u['id']] ?? 0; return $u; }, $ef));
    usort($ef, function ($a, $b) { return [$b['n'], $b['open'], $a['name']] <=> [$a['n'], $a['open'], $b['name']]; });
    $uname = $g['user_id'] ? (string)(one("SELECT full_name, username FROM mrs_user WHERE id=?", [$g['user_id']])['full_name'] ?? '') : '';
    if ($g['user_id'] && $uname === '') $uname = (string)val("SELECT username FROM mrs_user WHERE id=?", [$g['user_id']]);
    return ['from' => $g['from'], 'to' => $g['to'], 'customer_id' => $g['customer_id'], 'user_id' => $g['user_id'], 'user_name' => $uname, 'total' => array_sum($bk), 'kinds' => WL_KINDS, 'by_kind' => $bk, 'months' => $months,
        'customers' => $pack($byC, function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name']]; }),
        'sites' => $pack($byS, function ($r) { return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'customer_id' => (int)$r['customer_id'], 'customer_name' => (string)$r['cname']]; }),
        'no_site' => $pack($noS, function ($r) { return ['customer_id' => (int)$r['id']]; }),
        'equipment' => $pack($byE, function ($r) { return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'model' => (string)$r['model'], 'customer_id' => (int)$r['customer_id'], 'site_id' => !empty($r['site_id']) ? (int)$r['site_id'] : null, 'customer_name' => $r['cname'], 'installed_at' => (string)($r['installed_at'] ?? ''), 'age' => wl_age_text($r['installed_at'] ?? '')]; }),
        'users' => $users, 'equip_faults' => $ef, 'fault_no_eq' => $noEq, 'incidents' => $inc];
}
/* 오래된 장비인가: 설치일에서 오늘까지 꽉 찬 햇수가 기준 이상. 설치일을 모르면 판단하지 않음(false) */
function wl_is_old($installed, $years, $today = null) { $a = wl_age($installed, $today); return $a !== null && $a[0] >= (int)$years; }
/* 오래된 장비 목록: 파기하지 않은 장비 가운데 설치일이 적힌 것을 오래된 순으로. 장애지원 건·부품교체 수는 기록된 것만 */
function wl_old($years, $cid = 0, $today = null) {
    $today = wl_date($today ?? '') ?: today(); $years = max(0, min(30, (int)$years));
    $w = "(e.disposed_at IS NULL OR e.disposed_at='')"; $p = [];
    if ($cid > 0) { $w .= ' AND e.customer_id=?'; $p[] = (int)$cid; }
    $eq = all("SELECT e.id, e.name, e.model, e.serial, e.installed_at, e.maint_off_at, e.customer_id, c.name cname, c.contract_ended_at, s.name sname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id LEFT JOIN mrs_site s ON s.id=e.site_id WHERE $w ORDER BY e.installed_at, c.name, e.name", $p);
    $y1 = date('Y-m-d', strtotime("$today -1 year")) . ' 00:00:00';
    $inc = []; foreach (all("SELECT equipment_id id, COUNT(*) n, SUM(CASE WHEN opened_at>=? THEN 1 ELSE 0 END) n1, SUM(CASE WHEN status='open' THEN 1 ELSE 0 END) nopen, MAX(opened_at) last FROM (SELECT i.id, i.opened_at, i.status, x.equipment_id FROM mrs_incident i JOIN (SELECT incident_id, equipment_id FROM mrs_incident_equipment UNION SELECT id, equipment_id FROM mrs_incident WHERE equipment_id IS NOT NULL) x ON x.incident_id=i.id WHERE i.kind='fault') z GROUP BY equipment_id", [$y1]) as $r) $inc[(int)$r['id']] = $r;
    $part = []; foreach (all("SELECT x.equipment_id id, COUNT(*) n FROM mrs_worklog w JOIN (SELECT worklog_id, equipment_id FROM mrs_worklog_equipment UNION SELECT id, equipment_id FROM mrs_worklog WHERE equipment_id IS NOT NULL AND is_auto=0) x ON x.worklog_id=w.id WHERE w.kind='part' AND w.is_auto=0 GROUP BY x.equipment_id") as $r) $part[(int)$r['id']] = (int)$r['n'];
    $rows = []; $unknown = 0;
    foreach ($eq as $e) {
        if (wl_date($e['installed_at'] ?? '') === '') { $unknown++; continue; }
        if (!wl_is_old($e['installed_at'], $years, $today)) continue;
        $i = $inc[(int)$e['id']] ?? null;
        $rows[] = ['id' => (int)$e['id'], 'name' => (string)$e['name'], 'model' => (string)$e['model'], 'serial' => (string)$e['serial'], 'customer_id' => (int)$e['customer_id'], 'customer_name' => (string)$e['cname'],
            'customer_ended' => !empty($e['contract_ended_at']), 'site_name' => (string)($e['sname'] ?? ''), 'maint_off' => !empty($e['maint_off_at']), 'installed_at' => (string)$e['installed_at'], 'age' => wl_age_text($e['installed_at'], $today),
            'inc_n' => $i ? (int)$i['n'] : 0, 'inc_1y' => $i ? (int)$i['n1'] : 0, 'inc_open' => $i ? (int)$i['nopen'] : 0, 'inc_last' => $i ? substr((string)$i['last'], 0, 10) : '', 'part_n' => $part[(int)$e['id']] ?? 0];
    }
    return ['years' => $years, 'today' => $today, 'rows' => $rows, 'unknown_n' => $unknown, 'equipment_n' => count($eq)];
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
        out(['kinds' => WL_KINDS, 'can_write' => in_array('worklog.write', $me['perms'], true), 'upload_max' => function_exists('wl_upload_max') ? wl_upload_max() : 0,
            'customers' => wl_customers($cs, $me), 'recent' => $rec,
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
        $per = min(200, max(WL_PAGE, (int)g('per', WL_PAGE))); // 묶어 보기는 한 쪽에 200줄까지
        $rows = all("SELECT " . WL_COLS . WL_FROM . $w . " ORDER BY w.work_at DESC, w.id DESC LIMIT " . $per . " OFFSET " . (($page - 1) * $per), $p);
        $bk = array_fill_keys(array_keys(WL_KINDS), 0); foreach (all("SELECT w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY w.kind", $p) as $r) if (isset($bk[$r['kind']])) $bk[$r['kind']] = (int)$r['n'];
        out(['total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per)), 'per' => $per, 'by_kind' => $bk, 'rows' => wl_outs($rows)]);
    });
    /* 사이트의 지원 이력 (사이트 화면): 그 사이트의 작업 일지 기록. 점검 이력 대장과는 따로 보임 (대장은 고객에게 나가는 문서, 작업 일지는 내부용) */
    route('GET', 'sites/(\d+)/worklog', function ($id) {
        need('customer.view'); $s = one("SELECT id, customer_id, name FROM mrs_site WHERE id=?", [(int)$id]); if (!$s) fail('사이트를 찾을 수 없습니다.', 404);
        [$w, $p] = wl_where(['site_id' => (int)$id, 'customer_id' => (int)$s['customer_id']]);
        $bk = array_fill_keys(array_keys(WL_KINDS), 0); $total = 0; foreach (all("SELECT w.kind, COUNT(*) n" . WL_FROM . $w . " GROUP BY w.kind", $p) as $r) { if (isset($bk[$r['kind']])) $bk[$r['kind']] = (int)$r['n']; $total += (int)$r['n']; }
        $rows = all("SELECT " . WL_COLS . WL_FROM . $w . " ORDER BY w.work_at DESC, w.id DESC LIMIT 30", $p);
        out(['site' => ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'customer_id' => (int)$s['customer_id']], 'total' => $total, 'by_kind' => $bk, 'rows' => wl_outs($rows)]);
    });
    route('GET', 'worklog/(\d+)', function ($id) { need('customer.view'); $r = wl_get($id);
        out(wl_out1($r) + ['incident_kind' => !empty($r['incident_id']) ? (string)val("SELECT kind FROM mrs_incident WHERE id=?", [(int)$r['incident_id']]) : '']); });
    route('POST', 'worklog', function () use ($in) {
        $me = need('worklog.write'); [$d, $c, $eids] = wl_input($in);
        // 오프라인에서 적어 둔 기록: 올리다 끊겨 다시 올려도 한 번만 들어가게 함
        $ck = preg_match('/^[A-Za-z0-9\-]{8,40}$/', (string)($in['client_key'] ?? '')) ? (string)$in['client_key'] : null;
        if ($ck && ($dup = one("SELECT id FROM mrs_worklog WHERE client_key=?", [$ck]))) out(wl_out1(wl_get($dup['id'])) + ['duplicate' => true]);
        $d['client_key'] = $ck;
        if (inc_is_inspect($d['kind']) && !$d['incident_id']) fail('정기점검·특별점검은 [점검 시작]에서 시작합니다. 점검 건과 지원 건이 함께 만들어집니다. (이미 시작한 점검에 덧붙이려면 그 지원 건을 골라 주세요)');
        if (inc_is_inspect($d['kind']) && !inc_is_inspect((string)val("SELECT kind FROM mrs_incident WHERE id=?", [(int)$d['incident_id']]))) fail('정기점검·특별점검 분류는 점검으로 시작한 지원 건에만 적을 수 있습니다.');
        if (inc_tracked($d['kind']) && !$d['incident_id']) $d['incident_id'] = inc_create_from($d, $me, $eids); // 기타가 아닌 기록 = 지원 건 '진행 중' 시작 (v34: 장애지원에서 다섯 분류로 넓힘)
        elseif ($d['incident_id']) inc_eq_add((int)$d['incident_id'], $eids); // 건에 없던 장비를 골라 덧붙이면 건의 장비에도 더함 (v38)
        $id = ins('mrs_worklog', $d + ['created_by' => $me['id'], 'created_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now(), 'updated_at' => now()]);
        wl_eq_set('mrs_worklog_equipment', 'worklog_id', $id, $eids);
        audit('worklog.add', $c['name'], WL_KINDS[$d['kind']] . ' · ' . mb_substr($d['body'], 0, 80)); out(wl_out1(wl_get($id)));
    });
    route('PUT', 'worklog/(\d+)', function ($id) use ($in) {
        $me = need('worklog.write'); $old = wl_get($id);
        if (!array_key_exists('equipment_ids', $in) && (int)($in['equipment_id'] ?? 0) === (int)$old['equipment_id'] && (int)($in['customer_id'] ?? 0) === (int)$old['customer_id']) $in['equipment_ids'] = array_column(wl_eq_map('mrs_worklog_equipment', 'worklog_id', [(int)$id])[(int)$id] ?? [], 'id') ?: [(int)$old['equipment_id']]; // 예전 화면(오프라인에 남은 것)이 장비 한 대만 보내면 고른 여러 대는 그대로 둠
        [$d, $c, $eids] = wl_input($in);
        if (!array_key_exists('incident_id', $in) && !array_key_exists('case_id', $in) && (int)$old['customer_id'] === $d['customer_id']) { $d['incident_id'] = $old['incident_id'] ?: null; $d['case_id'] = $old['case_id'] ?: null; } // 화면이 연결을 안 보내면 그대로 둠
        // 고칠 때는 분류를 바꾼 경우에만 새 건을 만듦. v33 까지 한 줄로 끝난 작업지원·원격지원·부품교체·메일대응 기록은 내용만 고쳐도 건이 생기지 않게 그대로 둠 (장애지원은 예전 그대로)
        if (inc_is_inspect($d['kind']) && !$d['incident_id']) fail('정기점검·특별점검은 [점검 시작]에서 시작합니다. 이 기록의 분류로는 고를 수 없습니다.');
        if (inc_is_inspect($d['kind']) && !inc_is_inspect((string)val("SELECT kind FROM mrs_incident WHERE id=?", [(int)$d['incident_id']]))) fail('정기점검·특별점검 분류는 점검으로 시작한 지원 건에만 적을 수 있습니다.');
        if (inc_tracked($d['kind']) && !$d['incident_id'] && ($d['kind'] === 'fault' || $d['kind'] !== $old['kind'] || !empty($in['new_incident']))) $d['incident_id'] = inc_create_from($d, $me, $eids);
        elseif ($d['incident_id']) inc_eq_add((int)$d['incident_id'], $eids);
        upd('mrs_worklog', $d + ['updated_by' => $me['id'], 'updated_at' => now()], $id); wl_eq_set('mrs_worklog_equipment', 'worklog_id', $id, $eids);
        audit('worklog.edit', $c['name'], '#' . (int)$id . ' ' . WL_KINDS[$d['kind']] . ($old['body'] !== $d['body'] ? ' · 예전 내용: ' . mb_substr((string)$old['body'], 0, 200) : '')); out(wl_out1(wl_get($id)));
    });
    /* 지우기: 엔지니어 누구나 가능. 지운 내용은 감사 기록에 남깁니다 */
    route('DELETE', 'worklog/(\d+)', function ($id) {
        need('worklog.write'); $r = wl_get($id); $np = wl_files_purge($id); q("DELETE FROM mrs_worklog WHERE id=?", [(int)$id]); wl_eq_set('mrs_worklog_equipment', 'worklog_id', $id, []);
        // 지원 건을 시작한 기록을 잘못 적어 지운 경우: 남은 기록도 벤더 케이스도 없으면 빈 지원 건도 함께 지움
        if (!empty($r['incident_id']) && !val("SELECT COUNT(*) FROM mrs_worklog WHERE incident_id=?", [(int)$r['incident_id']]) && !val("SELECT COUNT(*) FROM mrs_vendor_case WHERE incident_id=?", [(int)$r['incident_id']]) && !val("SELECT COUNT(*) FROM mrs_incident_note WHERE incident_id=?", [(int)$r['incident_id']]) && !inc_doc_count($r['incident_id'])) { // 문서가 붙은 건은 기록을 다 지워도 남김 (v37)
            q("DELETE FROM mrs_incident WHERE id=?", [(int)$r['incident_id']]); wl_eq_set('mrs_incident_equipment', 'incident_id', $r['incident_id'], []); audit('incident.delete', $r['customer_name'], '#' . (int)$r['incident_id'] . ' 기록이 모두 지워져 함께 지움');
        }
        audit('worklog.delete', $r['customer_name'], '#' . (int)$id . ' ' . (WL_KINDS[$r['kind']] ?? $r['kind']) . ' ' . substr((string)$r['work_at'], 0, 16) . ' · ' . mb_substr((string)$r['body'], 0, 300) . ' · 작성 ' . $r['created_name'] . ($np ? " · 사진 {$np}장도 지움" : ''));
        out(['ok' => true]);
    });
    /* 통계: 기간 안의 분류별 건수, 달 × 분류, 고객별·장비별·작성자별 순위. 기간을 안 주면 올해 1월 1일부터 오늘 */
    route('GET', 'worklog/stats', function () { need('customer.view'); $D = wl_stats($_GET); unset($D['incidents']['list'], $D['incidents']['case_list']); out($D); });
    /* 오래된 장비 (설치일 기준). years = 설치 뒤 꽉 찬 햇수, 기본 5 */
    route('GET', 'worklog/old', function () { need('customer.view'); out(wl_old(isset($_GET['years']) ? (int)$_GET['years'] : 5, (int)($_GET['customer_id'] ?? 0))); });
    /* 기간 보고 (내부용 엑셀): 요약 · 달별 · 고객별 · 엔지니어별 · 장비별 · 지원 건 · 벤더 케이스 · 기록 */
    route('GET', 'worklog/report', function () {
        $me = need('customer.view'); $D = wl_stats($_GET); $K = array_keys(WL_KINDS); $KL = array_values(WL_KINDS); $I = $D['incidents'];
        $cname = $D['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$D['customer_id']]) : '';
        $sub = '내부용 · ' . $D['from'] . ' ~ ' . $D['to'] . ' · ' . ($cname !== '' ? $cname : '전체 고객') . ' · ' . ($D['user_id'] ? '엔지니어 ' . $D['user_name'] : '엔지니어 전체') . ' · 내려받은 때 ' . now() . ' · ' . ($me['full_name'] ?: $me['username']);
        $x = new Xlsx(); $kc = function ($r) use ($K) { return array_map(function ($k) use ($r) { return (int)$r[$k]; }, $K); };
        $ws = $x->sheet('요약'); $ws->widths = [1 => 30, 2 => 16, 3 => 50]; $r = x_title($x, $ws, '작업 일지 기간 보고', $sub, 3);
        $r = x_section($x, $ws, $r, '기록 수'); $tb = [['분류', '건수', '']]; foreach ($K as $k) $tb[] = [WL_KINDS[$k], $D['by_kind'][$k], '']; $tb[] = [['v' => '합계', 'bold' => true], ['v' => $D['total'], 'bold' => true], ''];
        $r = x_table($x, $ws, $r, $tb) + 1;
        $r = x_section($x, $ws, $r, '지원 건 · 벤더 케이스');
        $r = x_table($x, $ws, $r, [['항목', '값', '기준'], ['접수한 지원 건', $I['opened'], '이 기간에 접수 · ' . implode(', ', array_map(function ($k) use ($I) { return WL_KINDS[$k] . ' ' . $I['by_kind'][$k]; }, INC_KINDS))], ['그중 완료', $I['done'], ''], ['그중 진행 중', $I['open'], '내려받은 때 기준'],
            ['완료 건 평균 걸린 시간', $I['avg_span'], '접수부터 완료까지, 완료한 건만'], ['연 벤더 케이스', $I['cases'], '연 날짜가 이 기간'], ['그중 종료', $I['cases_closed'], '']]) + 1;
        $ws->set($r, 1, '기록된 것만 셉니다. 적지 않은 일은 들어 있지 않습니다.', $x->st->get(['size' => 9, 'color' => C_GREY]));
        $ws = $x->sheet('달별'); $ws->widths = [1 => 12]; $r = x_title($x, $ws, '달별 기록 수', $sub, 8);
        $tb = [array_merge(['달'], $KL, ['합계'])]; foreach ($D['months'] as $m) $tb[] = array_merge([$m['month']], $kc($m), [$m['total']]); x_table($x, $ws, $r, $tb);
        $ws = $x->sheet('고객별'); $ws->widths = [1 => 28]; $r = x_title($x, $ws, '고객별 기록 수', $sub, 8);
        $tb = [array_merge(['고객'], $KL, ['합계'])]; foreach ($D['customers'] as $c) $tb[] = array_merge([$c['name']], $kc($c), [$c['total']]); x_table($x, $ws, $r, $tb);
        $ws = $x->sheet('엔지니어별'); $ws->widths = [1 => 16, 14 => 16]; $r = x_title($x, $ws, '엔지니어별 지원 현황', $sub . ' · 기록은 작성자, 지원 건은 담당자 기준', 14);
        $tb = [array_merge(['엔지니어'], $KL, ['기록 합계', '고객 수', '맡은 지원 건', '완료', '진행 중', '완료 건 평균 걸린 시간', '마지막 기록일'])];
        foreach ($D['users'] as $u) $tb[] = array_merge([$u['name']], $kc($u), [$u['total'], $u['customers'], $u['inc_opened'], $u['inc_done'], $u['inc_open'], $u['inc_avg'], $u['last_at']]); x_table($x, $ws, $r, $tb);
        $ws = $x->sheet('장비별 장애'); $ws->widths = [1 => 22, 2 => 16, 3 => 24, 4 => 12, 5 => 12, 9 => 16, 12 => 14]; $r = x_title($x, $ws, '장비별 장애 현황', $sub . ' · 이 기간에 접수한 장애지원 건, 장비를 고른 건만' . ($D['fault_no_eq'] ? ' (장비를 고르지 않은 건 ' . $D['fault_no_eq'] . '건은 빠짐)' : ''), 12);
        $tb = [['장비', '모델', '고객', '설치일', '지난 기간', '장애 건', '진행 중', '완료', '완료 건 평균 걸린 시간', '벤더 케이스', '부품교체 기록', '마지막 장애 접수']];
        foreach ($D['equip_faults'] as $e) $tb[] = [$e['name'], $e['model'], $e['customer_name'], $e['installed_at'], $e['age'], $e['n'], $e['open'], $e['done'], $e['avg_span'], $e['cases'], $e['parts'], $e['last_at']]; x_table($x, $ws, $r, $tb);
        $ws = $x->sheet('장비별'); $ws->widths = [1 => 22, 2 => 16, 3 => 24, 4 => 12, 5 => 12]; $r = x_title($x, $ws, '장비별 기록 수', $sub . ' · 설치일은 장비에 적힌 값, 모르면 빈칸', 12);
        $tb = [array_merge(['장비', '모델', '고객', '설치일', '지난 기간'], $KL, ['합계'])]; foreach ($D['equipment'] as $e) $tb[] = array_merge([$e['name'], $e['model'], $e['customer_name'], $e['installed_at'], $e['age']], $kc($e), [$e['total']]); x_table($x, $ws, $r, $tb);
        $ws = $x->sheet('지원 건'); $ws->widths = [1 => 17, 2 => 11, 3 => 9, 4 => 22, 5 => 18, 6 => 36, 7 => 17, 8 => 14, 9 => 12, 10 => 30, 11 => 30, 12 => 22]; $r = x_title($x, $ws, '지원 건', $sub . ' · 이 기간에 접수한 건 (기타를 뺀 다섯 분류)', 12);
        $tb = [['접수', '분류', '상태', '고객', '장비', '제목', '완료', '걸린 시간', '담당', '원인', '조치', '벤더 케이스']];
        foreach ($I['list'] as $i) $tb[] = [$i['opened_at'], $i['kind_label'], $i['status_label'], $i['customer_name'], $i['equipment_name'], ['v' => $i['title'], 'align' => 'l'], $i['closed_at'], $i['status'] === 'done' ? $i['span'] : '', $i['owner_name'], ['v' => $i['cause'], 'align' => 'l'], ['v' => $i['action'], 'align' => 'l'],
            implode(', ', array_map(function ($k) { return trim($k['vendor'] . ' ' . $k['case_no']); }, $i['cases']))];
        x_table($x, $ws, $r, $tb);
        $ws = $x->sheet('벤더 케이스'); $ws->widths = [1 => 12, 2 => 10, 3 => 16, 4 => 8, 5 => 11, 6 => 22, 7 => 18, 8 => 30, 9 => 17, 10 => 14, 11 => 14, 12 => 30, 13 => 30, 14 => 24, 15 => 11]; $r = x_title($x, $ws, '벤더 케이스', $sub . ' · 연 날짜가 이 기간인 케이스', 15);
        $tb = [['연 날짜', '벤더', '케이스 번호', '우선', '상태', '고객', '장비', '지원 건', '종료', 'RMA', '운송장', '원인', '조치', '교체 부품', '건 분류']];
        foreach ($I['case_list'] as $k) $tb[] = [$k['opened_at'], $k['vendor'], $k['case_no'], $k['priority'], $k['status_label'], $k['customer_name'], $k['equipment_name'], ['v' => $k['title'], 'align' => 'l'], $k['closed_at'], $k['rma_no'], $k['tracking_no'], ['v' => $k['cause'], 'align' => 'l'], ['v' => $k['action'], 'align' => 'l'], ['v' => $k['parts'], 'align' => 'l'], $k['kind_label']];
        x_table($x, $ws, $r, $tb);
        [$w, $p] = wl_where(['from' => $D['from'], 'to' => $D['to'], 'customer_id' => $D['customer_id'], 'user_id' => $D['user_id']]);
        $rows = all("SELECT " . WL_COLS . WL_FROM . $w . " ORDER BY w.work_at DESC, w.id DESC LIMIT 5000", $p);
        $XM = wl_eq_map('mrs_worklog_equipment', 'worklog_id', array_column($rows, 'id')); $XE = array_map(function ($l) { return implode(', ', array_column($l, 'name')); }, $XM); // 장비를 여러 대 고른 기록은 모두 적음
        $XS = function ($l) use ($XM) { return wl_sites_of($XM[(int)$l['id']] ?? [], $l)['site_names']; }; // 사이트도 고른 장비의 사이트 전부
        $ws = $x->sheet('기록'); $ws->widths = [1 => 17, 2 => 11, 3 => 22, 4 => 16, 5 => 20, 6 => 60, 7 => 12]; $r = x_title($x, $ws, '기록', $sub . ' · ' . count($rows) . '줄' . ($D['total'] > count($rows) ? ' (최근 5,000줄까지)' : ''), 7);
        $tb = [['일시', '분류', '고객', '사이트', '장비', '내용', '작성자']];
        foreach ($rows as $l) $tb[] = [substr((string)$l['work_at'], 0, 16), WL_KINDS[$l['kind']] ?? $l['kind'], (string)$l['customer_name'], $XS($l), (string)($XE[(int)$l['id']] ?? ($l['equipment_name'] ?? '')), ['v' => (string)$l['body'], 'align' => 'l'], (string)$l['created_name']];
        x_table($x, $ws, $r, $tb);
        $tmp = tempnam(sys_get_temp_dir(), 'wl'); $x->save($tmp); register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
        audit('worklog.report', '', $D['from'] . '~' . $D['to'] . ($cname !== '' ? " $cname" : ''));
        send_file($tmp, '작업일지_기간보고_' . str_replace('-', '', $D['from']) . '_' . str_replace('-', '', $D['to']) . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    });
    /* 조회 결과를 엑셀로 (내부용). 조건은 조회와 같고 최대 5,000줄 */
    route('GET', 'worklog/export', function () {
        $me = need('customer.view'); [$w, $p] = wl_where($_GET);
        $rows = all("SELECT " . WL_COLS . WL_FROM . $w . " ORDER BY w.work_at DESC, w.id DESC LIMIT 5000", $p);
        $XM = wl_eq_map('mrs_worklog_equipment', 'worklog_id', array_column($rows, 'id')); $XE = array_map(function ($l) { return implode(', ', array_column($l, 'name')); }, $XM); // 장비를 여러 대 고른 기록은 모두 적음
        $XS = function ($l) use ($XM) { return wl_sites_of($XM[(int)$l['id']] ?? [], $l)['site_names']; }; // 사이트도 고른 장비의 사이트 전부
        $x = new Xlsx(); $ws = $x->sheet('작업 일지'); $ws->widths = [1 => 17, 2 => 11, 3 => 22, 4 => 16, 5 => 20, 6 => 60, 7 => 12];
        $f = wl_date(g('from')); $t = wl_date(g('to'));
        $r = x_title($x, $ws, '작업 일지', '내부용 · ' . ($f || $t ? ($f ?: '처음') . ' ~ ' . ($t ?: '오늘') : '전체 기간') . ' · ' . count($rows) . '건 · 내려받은 때 ' . now() . ' · ' . ($me['full_name'] ?: $me['username']), 7);
        $tb = [['일시', '분류', '고객', '사이트', '장비', '내용', '작성자']];
        foreach ($rows as $l) $tb[] = [substr((string)$l['work_at'], 0, 16), WL_KINDS[$l['kind']] ?? $l['kind'], (string)$l['customer_name'], $XS($l), (string)($XE[(int)$l['id']] ?? ($l['equipment_name'] ?? '')), ['v' => (string)$l['body'], 'align' => 'l'], (string)$l['created_name']];
        x_table($x, $ws, $r, $tb);
        $tmp = tempnam(sys_get_temp_dir(), 'wl'); $x->save($tmp); register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
        audit('worklog.export', '', count($rows) . '건');
        send_file($tmp, '작업일지_' . date('Ymd') . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    });
}
