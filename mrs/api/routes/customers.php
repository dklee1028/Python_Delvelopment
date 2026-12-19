<?php
/* MRS API 길(route): 기존 고객 DB(PMS) 읽기, 고객·전산담당자·장비
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 기존 고객 DB (PMS pms_customers, 읽기 전용) ===== */
function legacy_table() { $t = conf('legacy_table'); return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $t) && has_table($t) ? $t : null; }
function legacy_select($t) {
    $cols = table_columns($t); $q = function ($c) { return driver() === 'sqlite' ? "\"$c\"" : "`$c`"; };
    $f = ["{$q('id')} AS id", "{$q('name')} AS name", (in_array('address', $cols, true) ? $q('address') : "''") . ' AS address'];
    $ext = array_values(array_intersect(['code', 'phone', 'contact1', 'contact1_phone', 'contact1_email', 'contact2', 'contact2_phone'], $cols));
    foreach ($ext as $c) $f[] = $q($c) . " AS x_$c";
    return ['SELECT ' . implode(', ', $f) . ' FROM ' . $q($t), $ext, in_array('is_active', $cols, true) ? $q('is_active') . '=1' : '1=1', $q];
}
function legacy_row($r, $ext) { $d = ['id' => (string)$r['id'], 'name' => $r['name'] ?: '', 'address' => $r['address'] ?: '']; foreach ($ext as $c) $d[$c] = $r["x_$c"] ?: ''; return $d; }
function legacy_get($id) { $t = legacy_table(); if (!$t) return null; [$sql, $ext, , $q] = legacy_select($t); $r = one("$sql WHERE {$q('id')}=?", [$id]); return $r ? legacy_row($r, $ext) : null; }
route('GET', 'legacy/customers', function () {
    need('customer.view'); $t = legacy_table();
    if (!$t) out(['enabled' => false, 'items' => []]);
    [$sql, $ext, $where, $q] = legacy_select($t); $p = []; $sql .= " WHERE $where"; $kw = trim((string)g('q'));
    if ($kw !== '') { $sql .= " AND ({$q('name')} LIKE ? OR " . (in_array('code', $ext, true) ? "{$q('code')} LIKE ? OR " : '') . (in_array('address', table_columns($t), true) ? "{$q('address')} LIKE ?" : '1=0') . ")";
        $p = array_fill(0, 1 + (in_array('code', $ext, true) ? 1 : 0) + (in_array('address', table_columns($t), true) ? 1 : 0), "%$kw%"); }
    $rows = array_map(function ($r) use ($ext) { return legacy_row($r, $ext); }, all($sql . " ORDER BY {$q('name')}", $p));
    $linked = []; foreach (all("SELECT id, legacy_customer_id FROM mrs_customer WHERE legacy_customer_id IS NOT NULL") as $c) $linked[$c['legacy_customer_id']] = (int)$c['id'];
    $mains = assign_names('main');
    foreach ($rows as &$r) { $r['mrs_customer_id'] = $linked[$r['id']] ?? null; $r['main_name'] = $r['mrs_customer_id'] ? ($mains[$r['mrs_customer_id']] ?? '') : ''; }
    out(['enabled' => true, 'table' => $t, 'total' => count($rows), 'items' => $rows]);
});
route('POST', 'legacy/customers/([^/]+)/link', function ($lid) {
    need('customer.edit'); $src = legacy_get($lid); if (!$src) fail('기존 고객 DB에서 찾을 수 없습니다.', 404);
    $ex = one("SELECT id FROM mrs_customer WHERE legacy_customer_id=?", [$lid]); $kind = assign_kind($GLOBALS['in']['kind'] ?? '');
    if ($ex) { upd('mrs_customer', ['name' => $src['name'], 'address' => $src['address'], 'updated_at' => now()], $ex['id']); if ($kind) assign_self((int)$ex['id'], false); out(customer_out($ex['id'])); }
    $cid = ins('mrs_customer', ['legacy_customer_id' => $lid, 'name' => $src['name'], 'address' => $src['address'], 'site' => '', 'memo' => '', 'created_at' => now(), 'updated_at' => now()]);
    // PMS 고객에 등록된 담당자1·2를 전산담당자 초기값으로 가져옵니다(이후 MRS 에서 따로 관리).
    $k = 0;
    foreach (['contact1', 'contact2'] as $c) {
        $nm = trim($src[$c] ?? ''); if ($nm === '') continue;
        $em = $src[$c . '_email'] ?? '';
        ins('mrs_customer_contact', ['customer_id' => $cid, 'name' => $nm, 'phone' => $src[$c . '_phone'] ?? '', 'email' => $em, 'department' => '', 'position' => '',
            'receive_reports' => $em ? 1 : 0, 'is_primary' => $k++ === 0 ? 1 : 0, 'created_at' => now(), 'updated_at' => now()]);
    }
    if ($kind) assign_self((int)$cid, false);
    audit('customer.link', $src['name']);
    out(customer_out($cid));
});
route('POST', 'legacy/sync', function () {
    need('customer.edit'); $n = 0;
    foreach (all("SELECT * FROM mrs_customer WHERE legacy_customer_id IS NOT NULL") as $c) {
        $src = legacy_get($c['legacy_customer_id']);
        if ($src && ($src['name'] !== $c['name'] || $src['address'] !== $c['address'])) { upd('mrs_customer', ['name' => $src['name'], 'address' => $src['address'], 'updated_at' => now()], $c['id']); $n++; }
    }
    audit('customer.sync', '', "{$n}건 갱신");
    out(['updated' => $n]);
});

/* ===== 고객 · 전산담당자 · 장비 ===== */
function contact_out($c) { return ['id' => (int)$c['id'], 'name' => $c['name'], 'department' => $c['department'] ?: '', 'position' => $c['position'] ?: '', 'email' => $c['email'] ?: '', 'phone' => $c['phone'] ?: '', 'receive_reports' => (bool)(int)$c['receive_reports'], 'is_primary' => (bool)(int)$c['is_primary'], 'sign_role' => sign_role($c['sign_role'] ?? ''), 'sign_role_label' => ($c['sign_role'] ?? '') ? SIGN_ROLES[sign_role($c['sign_role'])] : '']; }
function eq_log_counts($cid) {
    static $memo = []; $cid = (int)$cid;
    if (!isset($memo[$cid])) { $memo[$cid] = []; foreach (all("SELECT equipment_id, COUNT(*) n, SUM(CASE WHEN used_report_id IS NULL THEN 1 ELSE 0 END) cur FROM mrs_log_file WHERE customer_id=? AND equipment_id IS NOT NULL AND kind IS NULL GROUP BY equipment_id", [$cid]) as $r) $memo[$cid][(int)$r['equipment_id']] = [(int)$r['n'], (int)$r['cur']]; }
    return $memo[$cid];
}
function eq_out($e) {
    $d = []; foreach (['id', 'customer_id', 'name', 'vendor', 'model', 'serial', 'os_version', 'ha_type', 'disk_info', 'location', 'contract_type', 'memo', 'exclude_vols'] as $k) $d[$k] = in_array($k, ['id', 'customer_id'], true) ? (int)$e[$k] : ($e[$k] ?? '');
    $d['installed_at'] = (string)($e['installed_at'] ?? ''); $d['installed_age'] = wl_age_text($d['installed_at']); // 설치일 (오래된 장비 판단 기준). 모르면 빈칸
    $d['equip_class'] = eq_class($e['equip_class'] ?? ''); $d['equip_class_label'] = EQ_CLASSES[$d['equip_class']];
    $st0 = !empty($e['site_id']) ? site_get((int)$e['site_id'], (int)$e['customer_id']) : null; $d['site_id'] = $st0 ? $st0['id'] : null; $d['site_name'] = $st0 ? $st0['name'] : ''; // 소속 사이트 (점검 이력 대장)
    $d['maint_off'] = !empty($e['maint_off_at']); $d['maint_off_at'] = $d['maint_off'] ? substr($e['maint_off_at'], 0, 10) : null; $d['maint_off_reason'] = (string)($e['maint_off_reason'] ?? '');
    $d['is_active'] = (bool)(int)$e['is_active']; $d['disposed'] = !empty($e['disposed_at']); $d['disposed_at'] = $e['disposed_at'] ? substr($e['disposed_at'], 0, 10) : null; $d['dispose_note'] = $e['dispose_note'] ?? '';
    $st = one("SELECT status, n_crit, n_warn, collected_at FROM mrs_log_file WHERE equipment_id=? AND kind IS NULL ORDER BY collected_at DESC, id DESC LIMIT 1", [$e['id']]);
    $pa = one("SELECT id, status, created_at FROM mrs_perf_archive WHERE equipment_id=? AND status<>'uploading' ORDER BY id DESC LIMIT 1", [$e['id']]);
    $d['last_perf'] = $pa ? ['id' => (int)$pa['id'], 'at' => substr($pa['created_at'], 0, 10), 'status' => $pa['status']] : null;
    $d['last_log'] = $st ? ['at' => substr($st['collected_at'], 0, 10), 'status' => $st['status'] ?: 'normal', 'crit' => (int)$st['n_crit'], 'warn' => (int)$st['n_warn']] : null;
    $n = eq_log_counts($e['customer_id'])[$e['id']] ?? [0, 0];
    $d['n_logs'] = $n[0]; $d['n_cur_logs'] = $n[1]; // 보관 로그 수, 이번 점검(초기화 전) 로그 수
    $d['mgmt_host'] = $e['mgmt_host'] ?? ''; $d['access'] = jd($e['access_info'] ?? '', null) ?: null;
    // PMS 유지보수 대상장비와 이어진 장비 (v44): pms = 이어짐, pms_lock = 구분이 '유지보수 대상장비'로 고정, pms_base = 마지막으로 받은 PMS 값 (MRS 에서 고친 칸은 화면에서 표시)
    $pb = !empty($e['pms_eq_id']) ? (jd((string)($e['pms_base'] ?? ''), []) ?: []) : [];
    $d['pms'] = !empty($e['pms_eq_id']); $d['pms_eq_id'] = (string)($e['pms_eq_id'] ?? ''); $d['pms_echo'] = !empty($e['pms_echo']); $d['pms_gone'] = !empty($e['pms_gone_at']);
    $d['pms_maint'] = !empty($e['pms_maint']); $d['pms_lock'] = $d['pms'] && !$d['pms_echo'] && !$d['pms_gone'] && $d['pms_maint']; $d['pms_synced_at'] = substr((string)($e['pms_synced_at'] ?? ''), 0, 16);
    $d['pms_base'] = $d['pms_echo'] ? null : ($pb ?: null);
    $d['pms_src'] = function_exists('pms_src_label') ? pms_src_label() : 'PMS';
    // 워런티·백계약 (2.1.0): 구분과 상관없이 항상 표시. 종료일이 지나면 표시하지 않음
    $we = (string)($e['warranty_end'] ?? ''); $d['warranty_end'] = $we; $d['warranty'] = !empty($e['warranty_on']) && ($we === '' || $we >= today());
    $bi = jd((string)($e['bc_info'] ?? ''), []) ?: []; $d['bc_info'] = $bi ?: null; $d['bc'] = !empty($e['bc_on']) && (($bi['end'] ?? '') === '' || $bi['end'] >= today());
    return $d;
}
/* 로그에서 찾은 관리 IP 를 장비에 저장 (관리 IP 칸이 비어 있으면 클러스터 관리 IP 로 채움) */
function eq_access_fill($eid, $acc) {
    if (!$eid || !$acc) return;
    $e = one("SELECT mgmt_host, access_info FROM mrs_equipment WHERE id=?", [$eid]); if (!$e) return;
    $old = jd($e['access_info'] ?? '', []) ?: [];
    $new = ['cluster_mgmt' => ($acc['cluster_mgmt'] ?? '') ?: ($old['cluster_mgmt'] ?? ''), 'node_mgmt' => ($acc['node_mgmt'] ?? []) + ($old['node_mgmt'] ?? []), 'sp' => ($acc['sp'] ?? []) + ($old['sp'] ?? []), 'at' => now()];
    $d = ['access_info' => je($new)];
    if (trim((string)$e['mgmt_host']) === '') $d['mgmt_host'] = $new['cluster_mgmt'] ?: (string)(array_values($new['node_mgmt'])[0] ?? '');
    upd('mrs_equipment', $d, $eid);
}
/* ----- 담당 배정 (정/부) ----- */
/* 정 담당은 고객당 1명만 저장합니다. 정이 아닌 사람에게 그 고객은 자동으로 '부'라서 부는 따로 저장하지 않습니다. */
function assign_kind($k) { return $k === 'main' ? 'main' : ''; }
function assign_set($cid, $uid) {
    q("DELETE FROM mrs_customer_assign WHERE customer_id=?", [$cid]); // 이전 정(과 예전 방식의 부 기록)을 지우고
    ins('mrs_customer_assign', ['customer_id' => $cid, 'user_id' => $uid, 'kind' => 'main', 'created_at' => now()]);
}
// 다른 사람이 정인 고객을 가져오거나 남을 정으로 지정할 수 있는 사람: 관리자, 또는 같은 부서의 팀장
function assign_self($cid, $strict = true) {
    $u = me(); $cur = (int)val("SELECT user_id FROM mrs_customer_assign WHERE customer_id=? AND kind='main'", [$cid]);
    if ($cur && $cur !== (int)$u['id'] && !can_manage_user($u, $cur)) {
        if (!$strict) return false;
        fail('이미 ' . user_name($cur) . ' 님이 정 담당입니다. 정 담당 변경은 관리자 또는 같은 부서 팀장이 할 수 있습니다.', 409);
    }
    assign_set($cid, (int)$u['id']); return true;
}
function assign_names($kind) { $m = []; foreach (all("SELECT a.customer_id, u.full_name, u.username FROM mrs_customer_assign a JOIN mrs_user u ON u.id=a.user_id WHERE a.kind=? ORDER BY a.id", [$kind]) as $r) $m[$r['customer_id']] = ($m[$r['customer_id']] ?? '') ? $m[$r['customer_id']] . ', ' . ($r['full_name'] ?: $r['username']) : ($r['full_name'] ?: $r['username']); return $m; }
function cust_assign($cid) {
    $rows = all("SELECT a.user_id, a.kind, u.full_name, u.username FROM mrs_customer_assign a JOIN mrs_user u ON u.id=a.user_id WHERE a.customer_id=? ORDER BY a.kind, a.id", [$cid]);
    $main = null; $subs = [];
    foreach ($rows as $r) if ($r['kind'] === 'main') $main = ['id' => (int)$r['user_id'], 'name' => $r['full_name'] ?: $r['username']];
    return [$main, $subs];
}
/* 점검 명령어 (정기·특별 × cDOT·7-Mode). 키: regular, special, regular_7mode, special_7mode */
function cmd_scripts_all() { $o = []; foreach (['regular', 'special'] as $t) { $o[$t] = cdot_command_script($t); $o[$t . '_7mode'] = cdot_command_script($t, '7mode'); } return $o; }
/* 로그 상태 요약을 저장해 두고 고객 현황표에서 빠르게 씁니다. */
function log_stat_fill($where = '1=1', $p = []) {
    static $rules = [];
    foreach (all("SELECT id, equipment_id, parsed FROM mrs_log_file WHERE status IS NULL AND kind IS NULL AND $where LIMIT 300", $p) as $l) {
        $e = (int)$l['equipment_id']; if (!isset($rules[$e])) $rules[$e] = ignore_rules_for($e);
        $pa = jd($l['parsed'], []); $a = $pa ? analyze(['ignore' => $rules[$e]], $pa, log_extra_findings($pa)) : ['status' => 'normal', 'findings' => []]; $c = ['critical' => 0, 'warning' => 0];
        foreach ($a['findings'] as $f) if (isset($c[$f['severity']])) $c[$f['severity']]++;
        upd('mrs_log_file', ['status' => $a['status'], 'n_crit' => $c['critical'], 'n_warn' => $c['warning']], $l['id']);
    }
}
/* 보관함에서 보고서 없이 로그를 '지난 점검'으로 넘길 수 있는 사람: 관리자, 그 고객의 정 담당자, 정 담당자의 팀장 */
function can_archive_logs($me, $cid) {
    if (!$me || !in_array('log.upload', $me['perms'], true)) return false; if (is_admin_u($me)) return true;
    $main = cust_assign($cid)[0]; return $main && ((int)$main['id'] === (int)$me['id'] || (is_leader_u($me) && can_manage_user($me, (int)$main['id'])));
}
function customer_out($cid, $detail = false) {
    $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    [$main, $subs] = cust_assign($cid); $uid = (int)(me()['id'] ?? 0);
    $d = ['id' => (int)$c['id'], 'legacy_customer_id' => $c['legacy_customer_id'], 'name' => $c['name'], 'address' => $c['address'] ?: '', 'site' => $c['site'] ?: '', 'memo' => $c['memo'] ?: '', 'ai_off' => (bool)(int)($c['ai_off'] ?? 0), 'report_mode' => report_mode($c['report_mode'] ?? ''), 'sign_types' => sign_types_clean($c['sign_types'] ?? ''), 'inspect_cycle' => inspect_cycle($c['inspect_cycle'] ?? 0), 'inspect' => inspect_due_map([(int)$c['id']])[(int)$c['id']] ?? null, 'ended' => retention_info($c),
        'main' => $main, 'subs' => $subs, 'my_role' => $main && $main['id'] === $uid ? 'main' : 'sub', // 정이 아니면 모두 부
        'can_archive_logs' => can_archive_logs(me(), $cid), 'vendor_id' => (int)($c['vendor_id'] ?? 0) ?: null, 'vendor_name' => ($vv = vendor_resolve($c)) ? $vv['name'] : '',
        'disposed_count' => (int)val("SELECT COUNT(*) FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NOT NULL", [$cid]),
        'pms_eq_on' => function_exists('pms_eq_ready') && (bool)pms_eq_ready(), // PMS 장비 동기화가 켜져 있으면 장비 추가 기본 구분 = 자체 지원
        'pms_eq_src' => function_exists('pms_src_label') ? pms_src_label() : 'PMS', // 2.1.0 원본 이름 (CMS·PMS)
        'linked' => (bool)$c['legacy_customer_id'], 'equipment_count' => (int)val("SELECT COUNT(*) FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL", [$cid]),
        'contact_count' => (int)val("SELECT COUNT(*) FROM mrs_customer_contact WHERE customer_id=?", [$cid]), 'scan_count' => (int)val("SELECT COUNT(*) FROM mrs_customer_scan WHERE customer_id=?", [$cid]) + (int)val("SELECT COUNT(*) FROM mrs_report_file f JOIN mrs_report r ON r.id=f.report_id WHERE r.customer_id=? AND f.kind IN ('sheet','scan')", [$cid]), 'report_count' => (int)val("SELECT COUNT(*) FROM mrs_report WHERE customer_id=?", [$cid])];
    if ($detail) {
        $d['contacts'] = array_map('contact_out', all("SELECT * FROM mrs_customer_contact WHERE customer_id=? ORDER BY id", [$cid]));
        $d['sites'] = site_list($cid); // 사이트 = 점검 이력 대장
        log_stat_fill('customer_id=?', [$cid]);
        $d['equipment'] = array_map('eq_out', all("SELECT * FROM mrs_equipment WHERE customer_id=?" . (g('disposed') ? '' : ' AND disposed_at IS NULL') . " ORDER BY disposed_at IS NOT NULL, id", [$cid]));
    }
    return $d;
}
/* 고객 현황표: scope=mine(내 정·부 고객, 기본) / all(전체).  한 줄에 담당자·장비 수·현재 문제·최근 로그/보고서를 보여 줍니다. */
route('GET', 'customers', function () {
    $u = need('customer.view');
    if (function_exists('pms_eq_auto')) pms_eq_auto(); // PMS 유지보수 대상장비 자동 동기화 (한 시간에 한 번, 로그인한 사람만)
    $uid = (int)$u['id']; $kw = trim((string)g('q')); $scope = g('scope', 'mine'); $p = []; $w = [];
    if ($kw !== '') { $w[] = "(c.name LIKE ? OR c.address LIKE ? OR c.site LIKE ?)"; array_push($p, "%$kw%", "%$kw%", "%$kw%"); }
    // 정: 내가 정(주) 담당인 사이트 / 부: 내가 정이 아닌 모든 사이트
    if ($scope === 'main' || $scope === 'mine') { $w[] = "c.id IN (SELECT customer_id FROM mrs_customer_assign WHERE user_id=? AND kind='main')"; $p[] = $uid; }
    elseif ($scope === 'sub') { $w[] = "c.id NOT IN (SELECT customer_id FROM mrs_customer_assign WHERE user_id=? AND kind='main')"; $p[] = $uid; }
    elseif ($scope === 'team') { $ids = visible_user_ids($u); if ($ids !== null) { $w[] = "c.id IN (SELECT customer_id FROM mrs_customer_assign WHERE kind='main' AND user_id IN (" . implode(',', $ids) . "))"; } }
    elseif ($scope === 'unassigned') $w[] = "c.id NOT IN (SELECT customer_id FROM mrs_customer_assign WHERE kind='main')"; // 정 담당이 아무도 없는 사이트 (관리자·팀장이 지정용으로 봅니다)
    elseif (preg_match('/^user:(\d+)$/', $scope, $m)) { $w[] = "c.id IN (SELECT customer_id FROM mrs_customer_assign WHERE kind='main' AND user_id=?)"; $p[] = (int)$m[1]; }
    $w[] = $scope === 'ended' ? "c.contract_ended_at IS NOT NULL AND c.contract_ended_at<>''" : "(c.contract_ended_at IS NULL OR c.contract_ended_at='')"; // 계약 종료 고객은 [계약 종료] 탭에서만
    $rows = all("SELECT c.* FROM mrs_customer c" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY c.name", $p);
    log_stat_fill();
    // 고객이 적게 보일 때(정·부·담당자별 등)는 그 고객만 집계하고, 많을 때는 한 번에 모두 집계하는 편이 빠릅니다
    $in = count($rows) > 150 ? '' : (implode(',', array_map('intval', array_column($rows, 'id'))) ?: '0');
    $cf = function ($col) use ($in) { return $in === '' ? '1=1' : "$col IN ($in)"; };
    $as = []; foreach (all("SELECT a.customer_id, a.user_id, a.kind, u.full_name, u.username FROM mrs_customer_assign a JOIN mrs_user u ON u.id=a.user_id WHERE {$cf('a.customer_id')} ORDER BY a.id") as $a) $as[$a['customer_id']][] = $a;
    $eq = []; foreach (all("SELECT customer_id, SUM(CASE WHEN disposed_at IS NULL THEN 1 ELSE 0 END) act, SUM(CASE WHEN disposed_at IS NULL THEN 0 ELSE 1 END) disp, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NULL AND equip_class='percall' THEN 1 ELSE 0 END) pc, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NULL AND equip_class='adhoc' THEN 1 ELSE 0 END) ah, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NULL AND equip_class='self' THEN 1 ELSE 0 END) sf, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NOT NULL THEN 1 ELSE 0 END) mo FROM mrs_equipment WHERE {$cf('customer_id')} GROUP BY customer_id") as $e) $eq[$e['customer_id']] = $e;
    $st = []; // 사용 중 장비별 최신 로그 기준 현재 상태
    foreach (all("SELECT l.customer_id, l.status, l.n_crit, l.n_warn, l.collected_at FROM mrs_log_file l JOIN mrs_equipment e ON e.id=l.equipment_id AND e.disposed_at IS NULL
        JOIN (SELECT equipment_id, MAX(collected_at) m FROM mrs_log_file WHERE equipment_id IS NOT NULL AND kind IS NULL AND {$cf('customer_id')} GROUP BY equipment_id) x ON x.equipment_id=l.equipment_id AND l.kind IS NULL AND x.m=l.collected_at") as $l) {
        $s = &$st[$l['customer_id']]; $s = $s ?? ['crit' => 0, 'warn' => 0, 'worst' => 'normal', 'last' => '', 'checked' => 0];
        $s['crit'] += (int)$l['n_crit']; $s['warn'] += (int)$l['n_warn']; $s['checked']++; if ($l['collected_at'] > $s['last']) $s['last'] = $l['collected_at'];
        if (($l['status'] === 'critical') || ($l['status'] === 'warning' && $s['worst'] === 'normal')) $s['worst'] = $l['status']; unset($s);
    }
    $rp = []; foreach (all("SELECT r.customer_id, r.report_no, r.inspection_date, r.status, r.report_type FROM mrs_report r JOIN (SELECT customer_id, MAX(id) m FROM mrs_report WHERE {$cf('customer_id')} GROUP BY customer_id) x ON x.m=r.id") as $r) $rp[$r['customer_id']] = $r;
    $rc = []; foreach (all("SELECT customer_id, COUNT(*) n FROM mrs_report WHERE {$cf('customer_id')} GROUP BY customer_id") as $r) $rc[$r['customer_id']] = (int)$r['n'];
    $cc = []; foreach (all("SELECT customer_id, COUNT(*) n FROM mrs_customer_contact WHERE {$cf('customer_id')} GROUP BY customer_id") as $r) $cc[$r['customer_id']] = (int)$r['n'];
    $due = inspect_due_map(array_map('intval', array_column($rows, 'id')));
    out(array_map(function ($c) use ($as, $eq, $st, $rp, $rc, $cc, $uid, $due) {
        $main = null; $subs = []; $my = null;
        foreach ($as[$c['id']] ?? [] as $a) { if ($a['kind'] !== 'main') continue; $main = ['id' => (int)$a['user_id'], 'name' => $a['full_name'] ?: $a['username']]; if ((int)$a['user_id'] === $uid) $my = 'main'; }
        $s = $st[$c['id']] ?? null; $r = $rp[$c['id']] ?? null;
        return ['id' => (int)$c['id'], 'name' => $c['name'], 'address' => $c['address'] ?: '', 'site' => $c['site'] ?: '', 'linked' => (bool)$c['legacy_customer_id'], 'legacy_customer_id' => $c['legacy_customer_id'],
            'main' => $main, 'subs' => $subs, 'my_role' => $my === 'main' ? 'main' : 'sub', 'my_assigned' => $my, // 내가 정이 아니면 모두 '부'
            'equipment_count' => (int)($eq[$c['id']]['act'] ?? 0), 'percall_count' => (int)($eq[$c['id']]['pc'] ?? 0), 'adhoc_count' => (int)($eq[$c['id']]['ah'] ?? 0), 'self_count' => (int)($eq[$c['id']]['sf'] ?? 0), 'maint_off_count' => (int)($eq[$c['id']]['mo'] ?? 0), 'disposed_count' => (int)($eq[$c['id']]['disp'] ?? 0), 'contact_count' => $cc[$c['id']] ?? 0, 'report_count' => $rc[$c['id']] ?? 0,
            'health' => $s ? ['status' => $s['worst'], 'crit' => $s['crit'], 'warn' => $s['warn'], 'checked' => $s['checked'], 'last_log' => substr($s['last'], 0, 10)] : null,
            'last_report' => $r ? ['no' => $r['report_no'], 'date' => $r['inspection_date'], 'status' => $r['status'], 'type' => REPORT_TYPES[$r['report_type']] ?? $r['report_type']] : null,
            'inspect' => $due[(int)$c['id']] ?? null, 'ended' => retention_info($c), 'report_mode' => report_mode($c['report_mode'] ?? '')];
    }, $rows));
});
route('POST', 'customers/(\d+)/assign', function ($cid) use ($in) {
    // 조회자(읽기 전용)는 담당을 바꿀 수 없습니다
    $u = need('customer.edit'); customer_out($cid); $kind = $in['kind'] ?? ''; $target = (int)($in['user_id'] ?? 0) ?: (int)$u['id'];
    if ($target !== (int)$u['id']) { if (!can_manage_user($u, $target)) fail('다른 사람을 정 담당으로 지정하는 일은 관리자, 또는 같은 부서 팀장만 할 수 있습니다.', 403);
        $cur = (int)val("SELECT user_id FROM mrs_customer_assign WHERE customer_id=? AND kind='main'", [$cid]);
        if ($kind === 'main' && $cur && $cur !== $target && !can_manage_user($u, $cur)) fail('다른 부서 사람이 정 담당인 고객입니다. 관리자에게 요청하세요.', 403); if (!one("SELECT id FROM mrs_user WHERE id=? AND is_active=1", [$target])) fail('사용자를 찾을 수 없습니다.', 404); }
    if ($kind === 'none') q("DELETE FROM mrs_customer_assign WHERE customer_id=? AND user_id=?", [$cid, $target]);
    elseif (!assign_kind($kind)) fail('정 담당 지정 또는 해제만 할 수 있습니다. 정이 아닌 고객은 자동으로 부입니다.');
    elseif ($target === (int)$u['id']) assign_self((int)$cid);
    else assign_set((int)$cid, $target);
    audit('assign.' . $kind, (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid]), (string)val("SELECT username FROM mrs_user WHERE id=?", [$target]));
    out(customer_out($cid));
});
route('GET', 'customers/(\d+)', function ($id) { need('customer.view'); out(customer_out($id, true)); });
function cust_data($in) { $d = ['name' => s($in['name'] ?? '', 200), 'address' => s($in['address'] ?? '', 500), 'site' => s($in['site'] ?? '', 200), 'memo' => s($in['memo'] ?? '', 5000), 'ai_off' => b($in['ai_off'] ?? false) ? 1 : 0, 'inspect_cycle' => inspect_cycle($in['inspect_cycle'] ?? 0)]; if ($d['name'] === '') fail('고객명을 입력하세요.');
    if (array_key_exists('vendor_id', $in)) { $vid = (int)$in['vendor_id']; if ($vid > 0 && !one("SELECT id FROM mrs_vendor WHERE id=?", [$vid])) fail('제출 회사를 찾을 수 없습니다.'); $d['vendor_id'] = $vid > 0 ? $vid : null; }
    if (array_key_exists('report_mode', $in)) { $d['report_mode'] = report_mode($in['report_mode']); $t = sign_types_clean($in['sign_types'] ?? []); $d['sign_types'] = $t && count($t) < count(REPORT_TYPES) ? je($t) : null; }
    return $d; }
route('POST', 'customers', function () use ($in) {
    need('customer.edit'); $d = cust_data($in); $lid = s($in['legacy_customer_id'] ?? '', 64) ?: null;
    if ($lid && ($src = legacy_get($lid))) { $d['name'] = $src['name']; $d['address'] = $src['address']; }
    $id = ins('mrs_customer', $d + ['legacy_customer_id' => $lid, 'created_at' => now(), 'updated_at' => now()]);
    audit('customer.create', $d['name']); out(customer_out($id, true));
});
route('PUT', 'customers/(\d+)', function ($id) use ($in) { need('customer.edit'); customer_out($id); $d = cust_data($in); upd('mrs_customer', $d + ['updated_at' => now()], $id); audit('customer.update', $d['name']); out(customer_out($id, true)); });
/* 계약 종료 표시 / 되돌리기 */
route('POST', 'customers/(\d+)/contract', function ($id) use ($in) {
    need('customer.edit'); $c = customer_out($id); $end = b($in['ended'] ?? false);
    upd('mrs_customer', $end ? ['contract_ended_at' => (s($in['date'] ?? '', 10) ?: today()) . ' 00:00:00', 'contract_end_note' => s($in['note'] ?? '', 500), 'updated_at' => now()]
        : ['contract_ended_at' => null, 'contract_end_note' => null, 'updated_at' => now()], $id);
    audit($end ? 'customer.contract_end' : 'customer.contract_resume', $c['name'], $end ? s($in['note'] ?? '', 500) : ''); out(customer_out($id));
});
/* 종료 3년 지난 고객의 로그·성능 원본 정리 (관리자, 보고서는 남김) */
route('POST', 'customers/(\d+)/purge-raw', function ($id) {
    $me = need('customer.edit'); if (!is_admin_u($me)) fail('원본 정리는 관리자만 할 수 있습니다.', 403);
    $c = one("SELECT * FROM mrs_customer WHERE id=?", [$id]); $info = $c ? retention_info($c) : null;
    if (!$info) fail('계약 종료로 표시된 고객만 정리할 수 있습니다.');
    if (!$info['purge_due']) fail("계약 종료 후 " . RETAIN_YEARS . "년이 지난 {$info['purge_from']}부터 정리할 수 있습니다." . ($info['purged_at'] ? ' (이미 정리됨)' : ''));
    $r = retention_purge((int)$id); audit('customer.purge_raw', $c['name'], "{$r['files']}개 · {$r['mb']}MB"); out($r + ['customer' => customer_out($id)]);
});
route('DELETE', 'customers/(\d+)', function ($id) {
    need('customer.edit'); $c = customer_out($id);
    // PMS 에서 불러온 고객도 MRS 쪽 연결·자료만 지움 (pms_ 테이블은 읽기 전용, 다시 불러올 수 있음)
    if ($c['report_count']) fail("보고서가 {$c['report_count']}건 있는 고객은 삭제할 수 없습니다. [보고서 관리]에서 보고서를 먼저 삭제하거나, 고객 화면의 [계약 종료]로 목록에서 빼세요.");
    // 작업 일지·지원 건은 고객이 없어지면 볼 길이 없어지므로, 기록이 있는 고객은 지우지 않음 (계약 종료·유지보수 제외 고객의 기록도 남긴다는 결정)
    $nw = (int)val("SELECT COUNT(*) FROM mrs_worklog WHERE customer_id=?", [$id]) + (int)val("SELECT COUNT(*) FROM mrs_incident WHERE customer_id=?", [$id]);
    if ($nw) fail("작업 일지 기록·지원 건이 {$nw}건 있는 고객은 삭제할 수 없습니다. 고객 화면의 [계약 종료]로 목록에서 빼세요. 기록은 그대로 남습니다.");
    foreach (array_merge(all("SELECT stored_path FROM mrs_log_file WHERE customer_id=?", [$id]), all("SELECT stored_path FROM mrs_perf_archive WHERE customer_id=?", [$id])) as $l) if ($l['stored_path']) @unlink(data_dir() . '/' . $l['stored_path']);
    q("DELETE FROM mrs_ignore_rule WHERE equipment_id IN (SELECT id FROM mrs_equipment WHERE customer_id=?)", [$id]);
    q("DELETE FROM mrs_perf_archive WHERE customer_id=?", [$id]); q("DELETE FROM mrs_customer_form WHERE customer_id=?", [$id]);
    foreach (all("SELECT * FROM mrs_equipment WHERE customer_id=? AND pms_eq_id IS NOT NULL AND pms_eq_id<>''", [$id]) as $pe) pms_eq_skip_add($pe, 'MRS 에서 고객 삭제'); // PMS 동기화가 고객·장비를 되살리지 않게
    q("DELETE FROM mrs_log_file WHERE customer_id=?", [$id]); q("DELETE FROM mrs_equipment WHERE customer_id=?", [$id]); q("DELETE FROM mrs_customer_contact WHERE customer_id=?", [$id]);
    q("DELETE FROM mrs_customer_assign WHERE customer_id=?", [$id]); q("DELETE FROM mrs_inspect_history WHERE customer_id=?", [$id]); q("DELETE FROM mrs_site WHERE customer_id=?", [$id]);
    rrmdir(data_dir() . '/scans/c' . (int)$id); q("DELETE FROM mrs_customer_scan WHERE customer_id=?", [$id]);
    q("DELETE FROM mrs_customer WHERE id=?", [$id]); audit('customer.delete', $c['name']); out(['ok' => true]);
});
function contact_data($in) {
    $d = ['name' => s($in['name'] ?? '', 100), 'department' => s($in['department'] ?? '', 100), 'position' => s($in['position'] ?? '', 100), 'email' => s($in['email'] ?? '', 200),
        'phone' => s($in['phone'] ?? '', 50), 'receive_reports' => b($in['receive_reports'] ?? true) ? 1 : 0, 'is_primary' => b($in['is_primary'] ?? false) ? 1 : 0, 'sign_role' => sign_role($in['sign_role'] ?? '')];
    if ($d['sign_role'] && !$d['email']) fail('운영담당자·유지보수 담당자는 서명 링크나 서명본을 메일로 받으므로 이메일이 필요합니다.');
    if ($d['name'] === '') fail('담당자 이름을 입력하세요.');
    if ($d['email'] && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) fail('이메일 형식이 올바르지 않습니다.');
    return $d;
}
route('POST', 'customers/(\d+)/contacts', function ($cid) use ($in) {
    need('customer.edit'); $c = customer_out($cid); $d = contact_data($in);
    if ($d['is_primary']) q("UPDATE mrs_customer_contact SET is_primary=0 WHERE customer_id=?", [$cid]);
    $id = ins('mrs_customer_contact', $d + ['customer_id' => (int)$cid, 'created_at' => now(), 'updated_at' => now()]);
    audit('contact.create', "{$c['name']}/{$d['name']}"); out(contact_out(one("SELECT * FROM mrs_customer_contact WHERE id=?", [$id])));
});
route('PUT', 'contacts/(\d+)', function ($id) use ($in) {
    need('customer.edit'); $ct = one("SELECT * FROM mrs_customer_contact WHERE id=?", [$id]); if (!$ct) fail('담당자를 찾을 수 없습니다.', 404);
    $d = contact_data($in); if ($d['is_primary']) q("UPDATE mrs_customer_contact SET is_primary=0 WHERE customer_id=?", [$ct['customer_id']]);
    upd('mrs_customer_contact', $d + ['updated_at' => now()], $id); audit('contact.update', $d['name']); out(contact_out(one("SELECT * FROM mrs_customer_contact WHERE id=?", [$id])));
});
route('DELETE', 'contacts/(\d+)', function ($id) {
    need('customer.edit'); $ct = one("SELECT * FROM mrs_customer_contact WHERE id=?", [$id]); if (!$ct) fail('담당자를 찾을 수 없습니다.', 404);
    q("DELETE FROM mrs_customer_contact WHERE id=?", [$id]); audit('contact.delete', $ct['name']); out(['ok' => true]);
});
// 장비 구분: 유지보수 대상장비(기본, PMS 대상장비) / 자체 지원 / 퍼콜(per-call) 대상장비 / 기타 장비
// 2026-12-16 사용자 지시: "대상 밖은 임의 장비라기보다 자체 지원일 경우가 대부분이고 임의 장비는 극소수이니 등록시 구분 가능하도록", "임의 장비 보다 기타 장비로 해줘"
//   → self(자체 지원) 추가, adhoc 이름은 '기타 장비' (저장 값 adhoc 은 그대로라 예전 장비도 그대로 기타 장비)
// 2026-12-19 (2.1.0) 사용자 "워런티는 무조건 대상이 아니라 선택가능하게": warranty = 워런티 장비 (CMS 에서 워런티로만 들어온 장비의 기본 구분, 유지보수 대상장비로 바꿀 수 있음)
const EQ_CLASSES = ['maint' => '유지보수 대상장비', 'self' => '자체 지원', 'percall' => '퍼콜 대상장비', 'adhoc' => '기타 장비', 'warranty' => '워런티 장비'];
// 유지보수 중단(maint_off_at) 장비는 새 보고서에 넣을 수 없음 (화면에서 고를 수 없고 서버에서도 막음)
function eq_class($v) { $v = (string)$v; return isset(EQ_CLASSES[$v]) ? $v : 'maint'; }
function eq_data($in) {
    $d = ['name' => s($in['name'] ?? '', 100)]; foreach (['vendor' => 50, 'model' => 100, 'serial' => 200, 'os_version' => 100, 'ha_type' => 50, 'disk_info' => 200, 'location' => 200, 'contract_type' => 100, 'memo' => 5000, 'exclude_vols' => 500] as $k => $n) $d[$k] = s($in[$k] ?? '', $n);
    if (array_key_exists('mgmt_host', $in)) $d['mgmt_host'] = s($in['mgmt_host'], 200);
    if (array_key_exists('installed_at', $in)) { $ia = trim((string)$in['installed_at']); if ($ia !== '' && wl_date($ia) === '') fail('설치일을 YYYY-MM-DD 로 넣어 주세요.'); if ($ia > today()) fail('설치일은 오늘보다 뒤일 수 없습니다.'); $d['installed_at'] = $ia === '' ? null : $ia; }
    if (array_key_exists('equip_class', $in)) $d['equip_class'] = eq_class($in['equip_class']);
    if (array_key_exists('site_id', $in)) $d['site_id'] = (int)$in['site_id'] ?: null; // 소속 사이트 (고객 소속인지는 저장하는 곳에서 확인)
    $d['is_active'] = b($in['is_active'] ?? true) ? 1 : 0; if ($d['name'] === '') fail('시스템명을 입력하세요.'); return $d;
}
route('POST', 'customers/(\d+)/equipment', function ($cid) use ($in) { need('equipment.edit'); customer_out($cid); $d = eq_data($in); eq_site_check($d, $cid);
    // PMS 동기화가 켜져 있으면 이 고객의 PMS 장비를 먼저 가져오고, 같은 시리얼의 PMS 대상장비가 이미 있으면 새로 만들지 않음 (중복 방지)
    if ($d['serial'] !== '' && function_exists('pms_eq_sync_customer') && pms_eq_sync_customer($cid))
        foreach (all("SELECT id, name, serial FROM mrs_equipment WHERE customer_id=? AND pms_eq_id IS NOT NULL AND pms_eq_id<>'' AND disposed_at IS NULL", [$cid]) as $x)
            if (pms_serial_match($x['serial'], $d['serial'])) fail("같은 시리얼의 PMS 유지보수 대상장비 '{$x['name']}' 가 이미 있습니다. 그 장비를 고쳐 쓰세요.", 409);
    $d['equip_class'] = $d['equip_class'] ?? (function_exists('pms_eq_ready') && pms_eq_ready() ? 'self' : 'maint'); $id = ins('mrs_equipment', $d + ['customer_id' => (int)$cid, 'created_at' => now(), 'updated_at' => now()]); audit_eq('equipment.create', $id, $d['name'], EQ_CLASSES[$d['equip_class']]); out(eq_out(one("SELECT * FROM mrs_equipment WHERE id=?", [$id]))); });
// PMS 유지보수 대상장비는 구분이 '유지보수 대상장비'로 고정 (PMS 가 주). PMS 대상에서 빠졌거나 PMS 가 MRS 에서 가져간 줄과 이어진 것은 자유
function eq_pms_locked($id) { $e = one("SELECT pms_eq_id, pms_echo, pms_gone_at, pms_maint FROM mrs_equipment WHERE id=?", [$id]); return $e && !empty($e['pms_eq_id']) && empty($e['pms_echo']) && empty($e['pms_gone_at']) && !empty($e['pms_maint']); } // 워런티로만 들어온 장비는 구분을 고를 수 있음
function eq_site_check($d, $cid) { if (!empty($d['site_id']) && !site_get($d['site_id'], (int)$cid)) fail('이 고객의 사이트가 아닙니다.'); }
route('PUT', 'equipment/(\d+)', function ($id) use ($in) { need('equipment.edit'); if (!($e0 = one("SELECT id, customer_id FROM mrs_equipment WHERE id=?", [$id]))) fail('장비를 찾을 수 없습니다.', 404); $d = eq_data($in); eq_site_check($d, $e0['customer_id']); if (eq_pms_locked($id)) $d['equip_class'] = 'maint'; upd('mrs_equipment', $d + ['updated_at' => now()], $id); audit_eq('equipment.update', $id, $d['name'], isset($d['equip_class']) ? '구분: ' . EQ_CLASSES[$d['equip_class']] : ''); out(eq_out(one("SELECT * FROM mrs_equipment WHERE id=?", [$id]))); });
// 장비 이력: 등록 정보, 이 장비가 들어간 보고서, 등록·수정·구분 변경·파기 등 기록 (로그 보관함에서 장비를 펼칠 때)
route('GET', 'equipment/(\d+)/history', function ($id) {
    need('customer.view'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    $reps = all("SELECT r.id, r.report_no, r.report_type, r.status, r.sign_status, r.inspection_date, r.updated_at, (SELECT COUNT(*) FROM mrs_report_equipment y WHERE y.report_id=r.id) eq_count FROM mrs_report r JOIN mrs_report_equipment x ON x.report_id=r.id WHERE x.equipment_id=? ORDER BY r.inspection_date DESC, r.id DESC LIMIT 200", [$id]);
    // 감사 기록은 장비 이름(target, 인덱스)으로 좁힌 뒤, [#id] 가 붙은 기록은 이 장비 것만 남김 (같은 이름의 다른 장비 기록 제외)
    $tag = '[#' . (int)$id . ']';
    $acts = array_slice(array_values(array_filter(all("SELECT at, user_name, action, detail FROM mrs_audit_log WHERE target=? AND action LIKE 'equipment.%' ORDER BY id DESC LIMIT 300", [$e['name']]),
        function ($a) use ($tag) { $d = (string)$a['detail']; return strpos($d, '[#') !== 0 || strpos($d, $tag) === 0; })), 0, 50);
    $AL = ['equipment.create' => '등록', 'equipment.update' => '정보 수정', 'equipment.class' => '구분 변경', 'equipment.dispose' => '파기', 'equipment.restore' => '복원', 'equipment.delete' => '삭제', 'equipment.serial' => 'S/N 변경', 'equipment.maint_off' => '유지보수 중단', 'equipment.maint_on' => '유지보수 재개'];
    $lg = one("SELECT COUNT(*) n, SUM(CASE WHEN used_report_id IS NULL THEN 1 ELSE 0 END) cur, MIN(collected_at) first_at, MAX(collected_at) last_at FROM mrs_log_file WHERE equipment_id=? AND kind IS NULL", [$id]);
    $c = eq_class($e['equip_class'] ?? '');
    out(['id' => (int)$e['id'], 'customer_id' => (int)$e['customer_id'], 'site_id' => $e['site_id'] ? (int)$e['site_id'] : null, 'name' => $e['name'], 'equip_class' => $c, 'equip_class_label' => EQ_CLASSES[$c], 'created_at' => substr((string)$e['created_at'], 0, 10), 'updated_at' => substr((string)$e['updated_at'], 0, 10),
        'disposed_at' => $e['disposed_at'] ? substr($e['disposed_at'], 0, 10) : null, 'installed_at' => (string)($e['installed_at'] ?? ''), 'installed_age' => wl_age_text($e['installed_at'] ?? ''), 'worklog' => wl_for_equipment($id), // 작업 일지 (v31)
        'maint_off' => !empty($e['maint_off_at']), 'maint_off_at' => $e['maint_off_at'] ? substr($e['maint_off_at'], 0, 10) : null, 'maint_off_reason' => (string)($e['maint_off_reason'] ?? ''),
        'logs' => ['total' => (int)$lg['n'], 'cur' => (int)$lg['cur'], 'first' => $lg['first_at'] ? substr($lg['first_at'], 0, 10) : null, 'last' => $lg['last_at'] ? substr($lg['last_at'], 0, 10) : null],
        'reports' => array_map(function ($r) { return ['id' => (int)$r['id'], 'no' => $r['report_no'], 'type' => REPORT_TYPES[$r['report_type']] ?? $r['report_type'], 'status' => $r['status'], 'date' => $r['inspection_date'] ?: substr((string)$r['updated_at'], 0, 10), 'locked' => report_locked($r), 'eq_count' => (int)$r['eq_count']]; }, $reps), // locked = 최종 확정·발송·서명 (관리자만 삭제)
        'events' => array_map(function ($a) use ($AL) { return ['at' => substr($a['at'], 0, 16), 'user' => $a['user_name'], 'action' => $AL[$a['action']] ?? $a['action'], 'detail' => trim(preg_replace('/^\[#\d+\]\s*/', '', (string)$a['detail']))]; }, $acts)]);
});
// 유지보수 중단 / 재개: 기한 만료·중도 해지 등으로 유지보수 대상이 아니게 된 장비 (사유 필수). 중단 장비는 새 보고서에 넣을 수 없음
route('POST', 'equipment/(\d+)/maint', function ($id) use ($in) {
    need('equipment.edit'); $e = one("SELECT id, name, maint_off_at FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    if (b($in['off'] ?? false)) {
        $why = trim(s($in['reason'] ?? '', 500)); if ($why === '') fail('유지보수 중단 사유를 입력하세요.');
        upd('mrs_equipment', ['maint_off_at' => now(), 'maint_off_reason' => $why, 'updated_at' => now()], $id); audit_eq('equipment.maint_off', $id, $e['name'], $why);
    } else {
        if (!$e['maint_off_at']) fail('이미 유지보수 대상 장비입니다.');
        upd('mrs_equipment', ['maint_off_at' => null, 'maint_off_reason' => null, 'updated_at' => now()], $id); audit_eq('equipment.maint_on', $id, $e['name'], trim(s($in['reason'] ?? '', 500)));
    }
    out(eq_out(one("SELECT * FROM mrs_equipment WHERE id=?", [$id])));
});
route('POST', 'equipment/(\d+)/dispose', function ($id) use ($in) {
    need('equipment.edit'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    upd('mrs_equipment', ['is_active' => 0, 'disposed_at' => now(), 'dispose_note' => s($in['note'] ?? '', 500), 'updated_at' => now()], $id);
    audit_eq('equipment.dispose', $id, $e['name'], s($in['note'] ?? '', 500)); out(['ok' => true]);
});
route('POST', 'equipment/(\d+)/restore', function ($id) {
    need('equipment.edit'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    upd('mrs_equipment', ['is_active' => 1, 'disposed_at' => null, 'dispose_note' => '', 'updated_at' => now()], $id); audit_eq('equipment.restore', $id, $e['name']); out(['ok' => true]);
});
/* 완전 삭제(2026-12-10, 사용자 지시 "파기 외에 완전 삭제도 할 수 있도록"): 장비 등록 현황에서만 씁니다.
   - 보고서에 들어간 장비(또는 그 로그가 보고서에 쓰인 장비)는 완전 삭제하지 않습니다. 이미 만든 보고서가 깨지지 않게 파기로만 처리합니다.
   - 그 밖에는 보관한 로그·성능 아카이브(파일 포함)와 장비 전용 무시 규칙을 함께 지웁니다. 로그가 있으면 로그 삭제 권한도 있어야 합니다.
   - 작업 일지·지원 건 기록은 지우지 않고 이 장비 연결만 뗍니다(기록에 사이트가 비어 있으면 장비의 사이트를 먼저 적어 둠). */
function eq_usage($id) {
    $n = function ($sql) use ($id) { return (int)val($sql, [$id]); };
    return ['logs' => $n("SELECT COUNT(*) FROM mrs_log_file WHERE equipment_id=?"), 'perf' => $n("SELECT COUNT(*) FROM mrs_perf_archive WHERE equipment_id=?"),
        'reports' => $n("SELECT COUNT(*) FROM mrs_report_equipment WHERE equipment_id=?"),
        'report_logs' => $n("SELECT COUNT(DISTINCT rl.report_id) FROM mrs_report_log rl JOIN mrs_log_file l ON l.id=rl.log_id WHERE l.equipment_id=?"),
        'worklogs' => (int)val("SELECT COUNT(*) FROM mrs_worklog w WHERE w.equipment_id=? OR EXISTS (SELECT 1 FROM mrs_worklog_equipment x WHERE x.worklog_id=w.id AND x.equipment_id=?)", [$id, $id]),
        'incidents' => (int)val("SELECT COUNT(*) FROM mrs_incident i WHERE i.equipment_id=? OR EXISTS (SELECT 1 FROM mrs_incident_equipment x WHERE x.incident_id=i.id AND x.equipment_id=?)", [$id, $id])];
}
function eq_purge_block($u) { return $u['reports'] || $u['report_logs'] ? '보고서 ' . max($u['reports'], $u['report_logs']) . '건에 들어 있는 장비는 완전히 삭제할 수 없습니다. 보고서가 깨지지 않도록 "파기"로 처리해 주세요.' : ''; }
route('GET', 'equipment/(\d+)/usage', function ($id) {
    $me = need('equipment.edit'); $e = one("SELECT id, name FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    $u = eq_usage($id); $need_log = $u['logs'] || $u['perf'];
    out($u + ['name' => $e['name'], 'blocked' => eq_purge_block($u), 'need_log_delete' => (bool)$need_log, 'can' => eq_purge_block($u) === '' && (!$need_log || in_array('log.delete', $me['perms'], true))]);
});
route('POST', 'equipment/(\d+)/purge', function ($id) use ($in) {
    $me = need('equipment.edit'); $id = (int)$id; $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    $u = eq_usage($id); if ($m = eq_purge_block($u)) fail($m);
    if (($u['logs'] || $u['perf']) && !in_array('log.delete', $me['perms'], true)) fail('보관한 로그가 있는 장비를 완전히 삭제하려면 로그 삭제 권한이 있어야 합니다.', 403);
    if (trim((string)($in['confirm'] ?? '')) !== trim((string)$e['name'])) fail('확인을 위해 장비 이름을 똑같이 적어 주세요.');
    $files = array_merge(all("SELECT stored_path FROM mrs_log_file WHERE equipment_id=?", [$id]), all("SELECT stored_path FROM mrs_perf_archive WHERE equipment_id=?", [$id]));
    $pdo = db(); $pdo->beginTransaction();
    try {
        if ($e['site_id']) { // 기록의 사이트가 장비에서만 따라오던 것이면, 연결을 떼기 전에 사이트를 적어 둠
            q("UPDATE mrs_worklog SET site_id=? WHERE site_id IS NULL AND (equipment_id=? OR id IN (SELECT worklog_id FROM mrs_worklog_equipment WHERE equipment_id=?))", [$e['site_id'], $id, $id]);
            q("UPDATE mrs_incident SET site_id=? WHERE site_id IS NULL AND (equipment_id=? OR id IN (SELECT incident_id FROM mrs_incident_equipment WHERE equipment_id=?))", [$e['site_id'], $id, $id]);
        }
        q("DELETE FROM mrs_worklog_equipment WHERE equipment_id=?", [$id]); q("DELETE FROM mrs_incident_equipment WHERE equipment_id=?", [$id]);
        q("UPDATE mrs_worklog SET equipment_id=(SELECT MIN(x.equipment_id) FROM mrs_worklog_equipment x WHERE x.worklog_id=mrs_worklog.id) WHERE equipment_id=?", [$id]);
        q("UPDATE mrs_incident SET equipment_id=(SELECT MIN(x.equipment_id) FROM mrs_incident_equipment x WHERE x.incident_id=mrs_incident.id) WHERE equipment_id=?", [$id]);
        q("UPDATE mrs_vendor_case SET equipment_id=NULL WHERE equipment_id=?", [$id]);
        q("UPDATE mrs_worklog_file SET log_id=NULL WHERE log_id IN (SELECT id FROM mrs_log_file WHERE equipment_id=?)", [$id]);
        q("UPDATE mrs_worklog_file SET equipment_id=NULL WHERE equipment_id=?", [$id]);
        q("DELETE FROM mrs_report_log_used WHERE log_id IN (SELECT id FROM mrs_log_file WHERE equipment_id=?)", [$id]);
        q("DELETE FROM mrs_log_file WHERE equipment_id=?", [$id]); q("DELETE FROM mrs_perf_archive WHERE equipment_id=?", [$id]);
        q("DELETE FROM mrs_ignore_rule WHERE equipment_id=?", [$id]); pms_eq_skip_add($e, 'MRS 에서 완전 삭제'); q("DELETE FROM mrs_equipment WHERE id=?", [$id]);
        $pdo->commit();
    } catch (Throwable $x) { $pdo->rollBack(); throw $x; }
    foreach ($files as $f) if ($f['stored_path']) @unlink(data_dir() . '/' . $f['stored_path']);
    audit_eq('equipment.purge', $id, $e['name'], "로그 {$u['logs']}건 · 성능 {$u['perf']}건 삭제, 작업 일지 {$u['worklogs']}건 · 지원 건 {$u['incidents']}건에서 연결 해제");
    out(['ok' => true, 'deleted' => true] + $u);
});
// or_dispose: 로그·보고서 이력이 있으면 지우지 않고 파기로 처리 (보고서 생성·보관함의 [삭제] 버튼)
route('DELETE', 'equipment/(\d+)', function ($id) use ($in) {
    need('equipment.edit'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    if (val("SELECT COUNT(*) FROM mrs_log_file WHERE equipment_id=?", [$id]) || val("SELECT COUNT(*) FROM mrs_report_equipment WHERE equipment_id=?", [$id])
        || val("SELECT COUNT(*) FROM mrs_perf_archive WHERE equipment_id=?", [$id])) {
        if (b($in['or_dispose'] ?? false)) {
            if (!$e['disposed_at']) { $note = s($in['note'] ?? '', 500); upd('mrs_equipment', ['is_active' => 0, 'disposed_at' => now(), 'dispose_note' => $note, 'updated_at' => now()], $id); audit_eq('equipment.dispose', $id, $e['name'], $note); }
            out(['ok' => true, 'disposed' => true]);
        }
        fail('로그나 보고서 이력이 있는 장비는 삭제하지 않고 "파기"로 처리합니다. 파기하면 현황에서는 빠지고, "파기장비 포함"을 켜면 로그와 함께 다시 볼 수 있습니다.');
    }
    pms_eq_skip_add($e, 'MRS 에서 삭제'); // PMS 장비면 다음 동기화 때 다시 가져오지 않게 (동기화 창에서 [다시 가져오기])
    q("DELETE FROM mrs_ignore_rule WHERE equipment_id=?", [$id]); // 이 장비 전용 무시 규칙도 함께 (전체 규칙은 그대로)
    q("DELETE FROM mrs_equipment WHERE id=?", [$id]); audit_eq('equipment.delete', $id, $e['name']); out(['ok' => true, 'deleted' => true]);
});
