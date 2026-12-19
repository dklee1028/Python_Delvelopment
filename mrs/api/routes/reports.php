<?php
/* MRS API 길(route): 대시보드, 보고서 만들기·고치기·분석·AI 진단·확정·정정본·메일
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* 보고서 범위: 담당 엔지니어 기준 mine(내 것) / team(팀) / all(전체, 기본) */
function report_scope_sql($me, $scope, $alias = '') {
    $col = $alias . 'engineer_id';
    if ($scope === 'mine') return " AND $col=" . (int)$me['id'];
    if ($scope === 'team') { $ids = visible_user_ids($me); return $ids === null ? '' : " AND $col IN (" . implode(',', $ids) . ")"; }
    return '';
}
/* 담당자 현황: 관리자는 전체 사용자, 팀장은 본인과 같은 부서 */
function team_status($me) {
    $ids = visible_user_ids($me); if ($ids !== null && count($ids) <= 1 && !is_leader_u($me)) return [];
    $users = all("SELECT * FROM mrs_user WHERE is_active=1" . ($ids === null ? '' : ' AND id IN (' . implode(',', $ids) . ')') . " ORDER BY role='admin' DESC, role='manager' DESC, full_name");
    // 사람마다 따로 세지 않고, 표마다 한 번씩 묶어서 셉니다 (사용자·로그가 많아도 빠르게)
    $depts = array_column(all("SELECT id, name FROM mrs_dept"), 'name', 'id');
    $main = array_column(all("SELECT user_id, COUNT(*) n FROM mrs_customer_assign WHERE kind='main' GROUP BY user_id"), 'n', 'user_id');
    $total = (int)val("SELECT COUNT(*) FROM mrs_customer");
    $rep = []; foreach (all("SELECT engineer_id, SUM(CASE WHEN status IN ('draft','review') THEN 1 ELSE 0 END) prog,
            SUM(CASE WHEN status IN ('completed','sent') AND inspection_date LIKE ? THEN 1 ELSE 0 END) done, SUM(CASE WHEN overall_status='critical' AND status<>'sent' THEN 1 ELSE 0 END) crit
            FROM mrs_report WHERE engineer_id IS NOT NULL GROUP BY engineer_id", [date('Y-m') . '%']) as $x) $rep[$x['engineer_id']] = $x;
    $owner = array_column(all("SELECT customer_id, user_id FROM mrs_customer_assign WHERE kind='main'"), 'user_id', 'customer_id'); $cc = [];
    foreach (latest_logs() as $l) if ($l['status'] === 'critical' && isset($owner[$l['customer_id']])) $cc[$owner[$l['customer_id']]][$l['customer_id']] = 1; // 위험 고객 수 (중복 없이)
    $cc = array_map('count', $cc);
    return array_map(function ($u) use ($depts, $main, $total, $rep, $cc) {
        $id = (int)$u['id']; $r = $rep[$id] ?? [];
        return ['id' => $id, 'name' => $u['full_name'] ?: $u['username'], 'title' => $u['title'] ?: '', 'role_label' => ROLE_LABELS[$u['role']] ?? $u['role'], 'dept' => (string)($depts[(int)($u['dept_id'] ?? 0)] ?? ''),
            'main' => (int)($main[$id] ?? 0), 'sub' => $total - (int)($main[$id] ?? 0),
            'in_progress' => (int)($r['prog'] ?? 0), 'done_month' => (int)($r['done'] ?? 0), 'critical' => (int)($r['crit'] ?? 0), 'crit_customers' => (int)($cc[$id] ?? 0),
            'last_login' => $u['last_login_at'] ? substr($u['last_login_at'], 0, 16) : ''];
    }, $users);
}
/* 대시보드 장비 현황: 사용 중 장비마다 최신 로그 판정 + 고객 정 담당자(부서) */
/* 장비별 최신 로그 한 줄 (요청 안에서 한 번만 읽음 — 대시보드의 장비 현황·담당자 현황이 같이 씀) */
function latest_logs() {
    static $last = null;
    if ($last === null) { $last = []; foreach (all("SELECT l.equipment_id, l.customer_id, l.status, l.n_crit, l.n_warn, l.collected_at FROM mrs_log_file l JOIN (SELECT equipment_id, MAX(id) m FROM mrs_log_file WHERE equipment_id IS NOT NULL AND kind IS NULL GROUP BY equipment_id) x ON x.m=l.id") as $l) $last[(int)$l['equipment_id']] = $l; }
    return $last;
}
function eq_status_rows($me, $scope) {
    log_stat_fill();
    $ids = null;
    if ($scope === 'mine') $ids = [(int)$me['id']]; elseif ($scope === 'team') $ids = visible_user_ids($me);
    $rows = all("SELECT e.id, e.name, e.model, e.serial, e.customer_id, c.name cname, a.user_id, u.full_name, u.username, u.dept_id, d.name dname
        FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id
        LEFT JOIN mrs_customer_assign a ON a.customer_id=e.customer_id AND a.kind='main' LEFT JOIN mrs_user u ON u.id=a.user_id LEFT JOIN mrs_dept d ON d.id=u.dept_id
        WHERE e.is_active=1 AND e.disposed_at IS NULL AND (c.contract_ended_at IS NULL OR c.contract_ended_at='')" . ($ids !== null ? ' AND a.user_id IN (' . (implode(',', array_map('intval', $ids)) ?: '0') . ')' : '') . " ORDER BY c.name, e.name");
    $last = latest_logs();
    return array_map(function ($r) use ($last) {
        $l = $last[(int)$r['id']] ?? null;
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'model' => $r['model'] ?: '', 'serial' => $r['serial'] ?: '', 'customer_id' => (int)$r['customer_id'], 'customer' => $r['cname'],
            'engineer_id' => $r['user_id'] ? (int)$r['user_id'] : null, 'engineer' => $r['user_id'] ? ($r['full_name'] ?: $r['username']) : '', 'dept' => $r['dname'] ?: '',
            'status' => $l ? ($l['status'] ?: 'normal') : 'nolog', 'crit' => $l ? (int)$l['n_crit'] : 0, 'warn' => $l ? (int)$l['n_warn'] : 0, 'at' => $l ? substr($l['collected_at'], 0, 10) : ''];
    }, $rows);
}
route('GET', 'dashboard', function () {
    $me = need('report.view');
    if (function_exists('pms_eq_auto')) pms_eq_auto(); // 첫 화면을 열 때도 CMS 장비 자동 동기화 (한 시간에 한 번, 로그인한 사람만, 2026-12-16 PMS 로 시작 → 2.1.0 CMS)
    $scope = g('scope', 'all'); $kf = keep_from();
    $sc = report_scope_sql($me, $scope) . " AND (inspection_date>='$kf' OR status NOT IN ('completed','sent'))"; // 최근 3개월 + 진행 중
    $rsc = report_scope_sql($me, $scope, 'r.') . " AND (r.inspection_date>='$kf' OR r.status NOT IN ('completed','sent'))";
    $bs = []; foreach (all("SELECT status, COUNT(*) n FROM mrs_report WHERE 1=1$sc GROUP BY status") as $x) $bs[$x['status']] = (int)$x['n'];
    $bt = []; foreach (all("SELECT report_type, COUNT(*) n FROM mrs_report WHERE 1=1$sc GROUP BY report_type") as $x) $bt[$x['report_type']] = (int)$x['n'];
    out(['customers' => (int)val("SELECT COUNT(*) FROM mrs_customer WHERE contract_ended_at IS NULL OR contract_ended_at=''"), 'equipment' => (int)val("SELECT COUNT(*) FROM mrs_equipment WHERE is_active=1 AND disposed_at IS NULL"), 'logs' => (int)val("SELECT COUNT(*) FROM mrs_log_file WHERE collected_at>=?", [$kf]), 'keep_months' => KEEP_MONTHS, 'keep_from' => $kf,
        'reports' => array_sum($bs), 'this_month' => (int)val("SELECT COUNT(*) FROM mrs_report WHERE inspection_date LIKE ?$sc", [date('Y-m') . '%']), 'by_status' => (object)$bs, 'by_type' => (object)$bt,
        'recent' => report_list("1=1$rsc", [], "ORDER BY r.updated_at DESC, r.id DESC LIMIT 8"),
        'attention' => report_list("r.overall_status='critical'$rsc", [], "ORDER BY r.updated_at DESC LIMIT 8"),
        'scope' => $scope, 'can_team' => is_admin_u($me) || is_leader_u($me),
        'unassigned' => is_admin_u($me) || is_leader_u($me) ? (int)val("SELECT COUNT(*) FROM mrs_customer c WHERE (c.contract_ended_at IS NULL OR c.contract_ended_at='') AND NOT EXISTS (SELECT 1 FROM mrs_customer_assign a WHERE a.customer_id=c.id AND a.kind='main')") : 0, /* 정 담당 미지정 고객 수 */ 'inspect' => inspect_board($me, $scope), 'approvals' => ($ap = approval_pending_for($me)) ? report_list('r.id IN (' . implode(',', array_map('intval', array_column(array_slice($ap, 0, 20), 'id'))) . ')', [], 'ORDER BY r.completed_at') : [], 'approvals_total' => count($ap), /* 화면에는 오래된 20건만 */ 'sign_wait' => report_list("r.sign_required=1 AND r.sign_status='wait' AND r.status IN ('completed','sent')" . report_scope_sql($me, $scope, 'r.'), [], 'ORDER BY r.completed_at LIMIT 20'), 'sign_wait_total' => (int)val("SELECT COUNT(*) FROM mrs_report WHERE sign_required=1 AND sign_status='wait' AND status IN ('completed','sent')" . report_scope_sql($me, $scope)), /* 고객 서명 대기 */ 'purge_candidates' => is_admin_u($me) ? count(retention_candidates()) : 0, 'team' => team_status($me), 'eq_status' => eq_status_rows($me, $scope), 'worklog' => wl_dash($me)]);
});
route('GET', 'reports', function () {
    $me = need('report.view'); $sql = "1=1" . report_scope_sql($me, g('scope', 'all'), 'r.'); $p = [];
    if ($v = (int)g('engineer_id', 0)) { $sql .= " AND r.engineer_id=?"; $p[] = $v; }
    if (($kw = trim((string)g('q'))) !== '') { $sql .= " AND (r.title LIKE ? OR r.report_no LIKE ? OR c.name LIKE ?)"; array_push($p, "%$kw%", "%$kw%", "%$kw%"); }
    if ($v = g('status')) { $sql .= " AND r.status=?"; $p[] = $v; }
    if ($v = g('report_type')) { $sql .= " AND r.report_type=?"; $p[] = $v; }
    if ($v = (int)g('customer_id', 0)) { $sql .= " AND r.customer_id=?"; $p[] = $v; }
    // 화면은 기본으로 전체 기간(period=all)을 보냅니다: 만든 보고서는 모두 목록에 남습니다. 기간 없이 부르면 최근 3개월(점검일 기준) + 아직 끝나지 않은 보고서
    $pp = []; $w = period_where('r.inspection_date', $pp);
    if ($w) { $w = substr($w, 5); $sql .= period_is_default() ? " AND (($w) OR r.status NOT IN ('completed','sent'))" : " AND $w"; $p = array_merge($p, $pp); }
    $rows = report_list($sql, $p, "ORDER BY r.updated_at DESC, r.id DESC LIMIT 5000");
    // 묶어 보기(고객 > 사이트 > 장비)용: 보고서마다 들어간 장비와 사이트. 사이트 = 장비의 설치 위치, 없으면 고객의 사이트
    $eq = []; $site = [];
    foreach (array_chunk(array_column($rows, 'id'), 500) as $ids) foreach (all("SELECT x.report_id, e.id, e.name, e.model, e.location, s.name site_name FROM mrs_report_equipment x JOIN mrs_equipment e ON e.id=x.equipment_id LEFT JOIN mrs_site s ON s.id=e.site_id WHERE x.report_id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY x.report_id, e.name") as $e)
        $eq[(int)$e['report_id']][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'model' => (string)$e['model'], 'site' => trim((string)($e['site_name'] ?? '')) ?: trim((string)$e['location'])]; // 사이트 = 장비의 소속 사이트, 정하지 않았으면 설치 위치 글자
    foreach (array_chunk(array_values(array_unique(array_column($rows, 'customer_id'))), 500) as $ids) foreach (all("SELECT id, site FROM mrs_customer WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")") as $c) $site[(int)$c['id']] = trim((string)$c['site']);
    foreach ($rows as &$r) { $r['equipments'] = $eq[$r['id']] ?? []; $r['customer_site'] = $site[$r['customer_id']] ?? ''; } unset($r);
    out($rows);
});
function report_apply($rid, $in, $isNew) {
    $type = $in['report_type'] ?? ''; if (!isset(REPORT_TYPES[$type])) fail('알 수 없는 보고서 종류입니다.');
    $eids = array_values(array_unique(array_map('intval', (array)($in['equipment_ids'] ?? [])))); if (!$eids) fail('장비를 1대 이상 선택하세요.');
    $cust = one("SELECT * FROM mrs_customer WHERE id=?", [(int)($in['customer_id'] ?? 0)]); if (!$cust) fail('고객을 찾을 수 없습니다.', 404);
    $ok = all('SELECT id FROM mrs_equipment WHERE customer_id=? AND id IN (' . implode(',', $eids) . ')', [$cust['id']]);
    if (count($ok) !== count($eids)) fail('선택한 장비가 고객 소속이 아닙니다.');
    $had = $rid ? array_map('intval', array_column(report_eq_links($rid), 'id')) : []; // 이미 이 보고서에 들어 있던 장비는 다시 만들기 허용
    $exc = all("SELECT name FROM mrs_equipment WHERE maint_off_at IS NOT NULL AND id IN (" . implode(',', array_diff($eids, $had) ?: [0]) . ")");
    if ($exc) fail('유지보수가 중단된 장비는 보고서를 만들 수 없습니다: ' . implode(', ', array_column($exc, 'name')) . ' (유지보수를 재개하거나 선택에서 빼세요)');
    $lids = array_values(array_unique(array_map('intval', (array)($in['log_ids'] ?? []))));
    $lids = $lids ? array_map('intval', array_column(all('SELECT id FROM mrs_log_file WHERE customer_id=? AND kind IS NULL AND id IN (' . implode(',', $lids) . ')', [$cust['id']]), 'id')) : [];
    $tid = (int)($in['template_id'] ?? 0) ?: null;
    if ($type === 'custom' && !$tid) fail('고객 양식 보고서는 양식을 선택해야 합니다.');
    if ($tid && !one("SELECT id FROM mrs_report_template WHERE id=?", [$tid])) fail('양식을 찾을 수 없습니다.');
    $sub = s($in['work_subtype'] ?? '', 30); $plan = (array)($in['plan'] ?? []);
    // v40 완료 보고서: 만들 때 정하고 그 뒤에는 바꾸지 않음 (작업계획서와 완료 보고서는 다른 문서)
    $mode = $isNew ? ($type === 'workplan' && ($in['doc_mode'] ?? '') === 'done' ? 'done' : '') : ($type === 'workplan' ? (string)val("SELECT doc_mode FROM mrs_report WHERE id=?", [(int)$rid]) : '');
    if ($type === 'workplan') {
        $sub = isset(WORK_SUBTYPES[$sub]) ? $sub : 'etc'; $ds = default_steps(); // 모르는 종류는 기타 작업으로
        if ($mode === 'done') { $plan['doc'] = 'done'; $plan['steps'] = array_values((array)($plan['steps'] ?? [])); unset($plan['rollback']); } // 한 일만 적는 문서: 기본 절차·롤백을 미리 채우지 않음
        else { if (empty($plan['steps'])) $plan['steps'] = $ds[$sub] ?? $ds['etc'];
            if (!isset($plan['rollback'])) $plan['rollback'] = DEFAULT_ROLLBACK[$sub] ?? ''; }
        if (!isset($plan['location'])) $plan['location'] = $cust['site'] ?: $cust['address'];
    }
    $label = $type === 'workplan' ? ($mode === 'done' ? done_title($sub) : (WORK_SUBTYPES[$sub] ?? '') . ' 작업계획서') : REPORT_TYPES[$type];
    // 점검일: 정기·특별점검은 엔지니어가 넣지 않으면 로그 수집일자로 (run_analysis 뒤 report_date_from_logs). 작업계획서는 작성일
    $idate = s($in['inspection_date'] ?? '', 20); $iauto = $type !== 'workplan' && (b($in['inspection_auto'] ?? false) || $idate === '');
    $d = ['customer_id' => (int)$cust['id'], 'report_type' => $type, 'work_subtype' => $sub, 'template_id' => $tid, 'inspection_date' => $iauto ? '' : ($idate ?: today()), 'inspection_src' => $iauto ? '' : 'input',
        'service_codes' => je(array_values(array_intersect((array)($in['service_codes'] ?? []), SERVICE_CODES))), 'plan' => je((object)$plan), 'variant' => variant_for(count($eids)),
        'title' => s($in['title'] ?? '', 300) ?: "{$cust['name']} $label", 'include_perf' => b($in['include_perf'] ?? true) ? 1 : 0, 'doc_mode' => $mode, 'updated_at' => now()];
    if (!empty($in['engineer_id']) && one("SELECT id FROM mrs_user WHERE id=? AND is_active=1", [(int)$in['engineer_id']])) $d['engineer_id'] = (int)$in['engineer_id'];
    if ($isNew && !empty($in['std_form_id'])) { $sf = std_form_get($cust['id'], (int)$in['std_form_id']); // 고객 표준 양식: 고른 때의 구성을 이 점검 건에 복사 (뒤에 양식을 고쳐도 이 점검 건은 그대로)
        $d['include_sel'] = je(std_form_sel($sf['spec'])); $d['std_form_id'] = $sf['id']; $d['std_form_name'] = $sf['name']; }
    if ($isNew) { $sel = $mode === 'done' ? null : fb_current($cust['id'], $type); if ($sel) $d['form_id'] = (int)$sel['form_id']; // 완료 보고서에는 작업계획서용으로 지정한 고객 양식을 붙이지 않음
        // 같은 고객·같은 양식의 지난 보고서에 넣은 입력 칸·표 줄(점검 이력, IP, LUN 등)을 이어받음. 엔지니어가 이번 값으로 고칩니다
        if (!empty($d['form_id']) && ($pv = one("SELECT * FROM mrs_report WHERE customer_id=? AND form_id=? ORDER BY id DESC LIMIT 1", [$cust['id'], $d['form_id']]))) {
            $px = jd($pv['form_extra'] ?? '', []); unset($px['_from']); $psp = report_form_spec($pv);
            // 점검 이력 표: 지난 보고서의 '이번 점검' 줄(자동으로 붙던 줄)을 과거 줄로 남김
            if ($psp && (string)$pv['inspection_date'] !== '') foreach ($psp['sections'] as $si => $sec) if ($sec['type'] === 'table' && !empty($sec['history'])) {
                $rows = fb_history_merge($sec['columns'], fb_extra_rows($px, (string)$si, $sec), $pv['inspection_date'], engineer_of($pv)['name'], fb_history_what($pv['inspection_date'], REPORT_TYPES[$pv['report_type']] ?? ''));
                if ($rows) $px[(string)$si] = ['title' => (string)($sec['title'] ?? ''), 'rows' => array_slice($rows, -100)];
            }
            if ($px) { $px['_from'] = $pv['report_no']; $d['form_extra'] = je((object)lv_seed_marks($px)); } } // 이어받은 값 표시: 로그 값이 있으면 로그 값이 앞섬
        // 지난 보고서가 없는 첫 보고서: 양식 견본에 적혀 있던 값(같은 시리얼 장비)을 [작성 시 입력]의 첫 값으로. 엔지니어가 이번 값으로 고칩니다
        if (!empty($d['form_id']) && empty($d['form_extra']) && $eids && ($fm0 = one("SELECT * FROM mrs_form WHERE id=?", [$d['form_id']])) && ($sx = lf_seed_extra(ff_clean(jd($fm0['fill_map'] ?? '', [])), fb_clean(jd($fm0['spec'], [])), all("SELECT id, serial FROM mrs_equipment WHERE id IN (" . implode(',', array_map('intval', $eids)) . ")")))) { $sx['_from'] = '양식 견본'; $d['form_extra'] = je((object)lv_seed_marks($sx)); }
    }
    // 고객 서명 확인: 새 보고서는 고객 '보고 방식' 기본값, 화면에서 이번 한 건만 켜고 끌 수 있음 (서명이 끝난 보고서는 바꿀 수 없음)
    if (array_key_exists('sign_required', $in)) $d['sign_required'] = b($in['sign_required']) ? 1 : 0; elseif ($isNew) $d['sign_required'] = sign_needed_for($cust, $type) ? 1 : 0; // 고객이 고른 양식 (고른 뒤 새로 만드는 보고서부터)
    if ($isNew) { $u = me(); $rid = ins('mrs_report', $d + ['report_no' => next_report_no(), 'status' => 'draft', 'created_by' => $u['id'], 'engineer_id' => $d['engineer_id'] ?? $u['id'], 'created_at' => now(), 'analysis' => '{}', 'visual_inspection' => '{}']); }
    else upd('mrs_report', $d, $rid);
    q("DELETE FROM mrs_report_equipment WHERE report_id=?", [$rid]);
    foreach ($eids as $i => $e) ins('mrs_report_equipment', ['report_id' => $rid, 'equipment_id' => $e, 'seq' => $i + 1]);
    q("DELETE FROM mrs_report_log WHERE report_id=?", [$rid]);
    foreach ($lids as $l) ins('mrs_report_log', ['report_id' => $rid, 'log_id' => $l]);
    // 점검 이력 대장: 화면에서 고른 대장, 없으면(새 점검 건) 장비의 소속 사이트 대장. 작업계획서는 이력에 쌓이지 않으므로 정하지 않음
    if ($type !== 'workplan') { if (!empty($in['site_id'])) report_site_set(['id' => $rid, 'customer_id' => $cust['id']], (int)$in['site_id']); elseif ($isNew) report_site(['id' => $rid, 'customer_id' => $cust['id'], 'site_id' => null]); }
    return $rid;
}
route('POST', 'reports', function () use ($in) {
    $me = need('report.create'); db()->beginTransaction(); $rid = report_apply(null, $in, true);
    // 점검 시작에서 점검 회사를 골랐거나 직접 적었으면 그 회사 이름으로 (안 보냈으면 고객 기본을 따름)
    if (array_key_exists('vendor_id', $in) || trim((string)($in['vendor_name'] ?? '')) !== '') upd('mrs_report', ['vendor_id' => vendor_pick($in, $me)], $rid);
    run_analysis(report_get($rid), true, b($in['field_first'] ?? false)); // 로그 없이 현장 먼저: 남아 있던 이번 점검 로그를 자동으로 쓰지 않음
    inc_link_new_report(report_get($rid), $in, $me); // 지원 건과 잇기 (v37): 건 화면에서 왔으면 그 건에, 정기·특별점검이면 건을 함께 만듦
    // v39: 이미 있던 지원 건에서 만든 문서는 그 건의 기록에 붙여 넣은 로그를 자동으로 씀 (건과 이은 뒤에 한 번 더 분석)
    if (!empty($in['incident_id']) && ($r1 = report_get($rid)) && (int)$r1['incident_id'] && val("SELECT COUNT(*) FROM mrs_log_file WHERE src='worklog' AND kind IS NULL AND incident_id=?", [(int)$r1['incident_id']])) run_analysis($r1, false);
    db()->commit();
    $r = report_get($rid); audit('report.create', $r['report_no'], $r['title']); out(report_detail($rid));
});
route('GET', 'reports/(\d+)', function ($id) { need('report.view'); out(report_detail($id)); });
route('PUT', 'reports/(\d+)', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    if (isset($in['customer_id']) && (int)$in['customer_id'] !== (int)$r['customer_id']) fail('만든 보고서의 고객은 바꿀 수 없습니다. 새 보고서로 만들어 주세요.');
    db()->beginTransaction(); report_apply((int)$id, $in, false); run_analysis(report_get($id), false); inc_sync_report(report_get($id), $r);
    db()->commit(); audit('report.update', $r['report_no']); out(report_detail($id));
});
/* 현장에서 돌아와 로그를 넣은 뒤: 이 점검 건의 장비 로그를 다시 골라 분석합니다. 직접 고른 로그가 있으면 그 로그로, 없으면 장비마다 아직 다른 점검 건에 쓰지 않은 가장 최근 로그로.
   log_ids 를 주면(현장용 출력 창에서 넣은 로그) 그 로그를 이 점검 건의 로그로 정합니다 */
route('POST', 'reports/(\d+)/relog', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
        db()->beginTransaction();
    if (isset($in['log_ids'])) {
        $eids = array_map('intval', array_column(report_eq_links($id), 'id')); $lids = array_values(array_unique(array_filter(array_map('intval', (array)$in['log_ids']))));
        $ok = $lids && $eids ? array_map('intval', array_column(all("SELECT id FROM mrs_log_file WHERE customer_id=? AND kind IS NULL AND equipment_id IN (" . implode(',', $eids) . ") AND id IN (" . implode(',', $lids) . ")", [(int)$r['customer_id']]), 'id')) : [];
        q("DELETE FROM mrs_report_log WHERE report_id=?", [(int)$id]); foreach ($ok as $l) ins('mrs_report_log', ['report_id' => (int)$id, 'log_id' => $l]);
    }
    if ($r['report_type'] !== 'workplan' && ($r['inspection_src'] ?? '') !== 'input') upd('mrs_report', ['inspection_date' => ''], $id); // 점검일은 새로 고른 로그의 수집일로 다시 정함 (전에 정해진 날짜보다 늦게 수집한 로그도 고르게)
    $out = run_analysis(report_get($id), false); db()->commit();
    $n = 0; foreach ($out as $x) $n += count((array)($x['log_ids'] ?? []));
    audit('report.relog', $r['report_no'], "로그 {$n}건"); out(report_detail($id) + ['relog_count' => $n]);
});
/* 진단 의견을 AI 와 대화로 다듬기 (질문·수정 지시). 수정안은 화면에서 엔지니어가 [③에 넣기]로 골라 넣고 검토·확정합니다 */
route('POST', 'reports/(\d+)/ai-chat', function ($id) use ($in) {
    $u = need('report.edit'); $r = report_get($id); report_lock_check($r); $q = s($in['message'] ?? '', 3000); if ($q === '') fail('AI 에게 할 말을 적어 주세요.');
    if (!ai_key()) fail('AI 키가 설정되지 않아 대화를 쓸 수 없습니다. [시스템 설정 › Claude AI]에서 키를 넣어 주세요.');
    if ((int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [$r['customer_id']])) fail('이 고객은 "AI 사용 안 함"으로 설정되어 있어 AI 와 대화할 수 없습니다.');
    $ctx = build_context($r); $svc = [];
    foreach ($ctx['report']['service_codes'] ?: ['PM'] as $c) if (isset(SERVICE_PROFILE[$c])) $svc[] = "[$c · " . SERVICE_PROFILE[$c]['label'] . '] 중점: ' . SERVICE_PROFILE[$c]['focus'];
    $chat = jd($r['ai_chat'] ?? '', []); $fsp = report_form_spec($r); $tables = $fsp ? fb_extra_tables($fsp, jd($r['form_extra'] ?? '', []), report_form_eqs($id)) : [];
    try { $t = ai_chat_turn($r, $ctx, "서비스 코드\n" . implode("\n", $svc), $q, $chat, $tables); } catch (Throwable $e) { fail('AI 대화 실패: ' . $e->getMessage()); }
    $chat[] = ['at' => substr(now(), 0, 16), 'by' => $u['full_name'] ?: $u['username'], 'q' => $q, 'reply' => $t['reply'], 'diagnosis' => $t['diagnosis'], 'form_rows' => $t['form_rows'], 'model' => $t['model']];
    $chat = array_slice($chat, -30); while (count($chat) > 1 && strlen(je($chat)) > 60000) array_shift($chat); // 칸 크기(64KB)를 넘지 않게 오래된 대화부터 뺌
    upd('mrs_report', ['ai_chat' => je($chat)], $id);
    audit('report.ai_chat', $r['report_no'], $t['model'] . ' · Claude 전송 (가린 이름 ' . $t['masked'] . '개)');
    out(['chat' => array_slice($chat, -30)]);
});
function report_form_eqs($rid) { return array_map(function ($e) { return ['id' => (int)$e['id'], 'label' => 'System ' . $e['seq'] . ' ' . ($e['name'] ?: $e['model'])]; }, report_eq_links($rid)); }
function report_form_spec($r) { if (empty($r['form_id'])) return null; $f = one("SELECT spec FROM mrs_form WHERE id=?", [$r['form_id']]); return $f ? fb_clean(jd($f['spec'], [])) : null; }
/* 고객 점검양식 표에 이 보고서만 넣을 줄 (점검 이력: 날짜·담당자 등). 다시 [보고서 생성]하면 파일에 들어갑니다 */
route('PUT', 'reports/(\d+)/form-extra', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r); $sp = report_form_spec($r); if (!$sp) fail('이 보고서는 고객 점검양식을 쓰지 않습니다.');
    $eqs = report_form_eqs($id); $x = fb_extra_clean((array)($in['extra'] ?? []), $sp, array_column($eqs, 'id'));
    $lvq = lv_report_eqs($r); $x = lv_save_clean($x, jd($r['form_extra'] ?? '', []), lv_effective($sp, [], $lvq), $sp); // 로그 값과 같은 칸·표는 저장하지 않음 (로그를 따라감)
    if (strlen(je((object)$x)) > 60000) fail('양식에 넣은 내용이 너무 깁니다. 표의 줄 수를 줄여 주세요.');
    upd('mrs_report', ['form_extra' => je((object)$x), 'updated_at' => now()], $id);
    audit('report.form_extra', $r['report_no'], array_sum(array_map(function ($v) { return isset($v['rows']) ? count($v['rows']) : 0; }, array_filter($x, 'is_array'))) . '줄');
    $xe = lv_effective($sp, $x, $lvq); out(['form_tables' => fb_extra_tables($sp, $xe, $eqs), 'form_inputs' => fb_inputs_out($sp, $xe, $eqs)]);
});
route('POST', 'reports/(\d+)/ai-advice', function ($id) use ($in) {
    $t0 = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true); @set_time_limit(90);
    need('report.edit'); $r = report_get($id); report_lock_check($r); run_analysis($r); $ctx = build_context($r);
    // 서비스 코드별 중점과 엔지니어가 적은 작업 내역을 AI 에 함께 전달
    $svc = [];
    foreach ($ctx['report']['service_codes'] ?: ['PM'] as $c) if (isset(SERVICE_PROFILE[$c])) $svc[] = "[$c · " . SERVICE_PROFILE[$c]['label'] . '] 중점: ' . SERVICE_PROFILE[$c]['focus'];
    foreach ($ctx['report']['service'] as $sv) foreach ($sv['rows'] as [$k, $v]) if ($v !== '(미입력)') $svc[] = "{$sv['code']} {$k}: $v";
    if ((int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [$r['customer_id']])) // 고객 계약상 외부 AI 사용 금지
        $res = ['text' => ai_rule_based($ctx['equipments'], $r['report_type']), 'model' => 'rule-based', 'fallback' => true, 'note' => '이 고객은 "AI 사용 안 함"으로 설정되어 있어 외부로 보내지 않고 규칙 기반 초안을 만들었습니다.'];
    else { $dn = report_is_done($r); // 완료 보고서는 작업 전 리스크가 아니라 조치 결과·재발 방지 중심으로 조언을 받음
        $res = ai_generate($dn ? 'special' : $r['report_type'], $r['work_subtype'], $ctx['customer']['name'], $ctx['equipments'], trim(($dn ? "이 문서는 작업·장애 처리를 끝낸 뒤 고객에게 내는 완료 보고서입니다. 작업 전 리스크가 아니라 조치 결과의 타당성과 재발 방지 권고를 중심으로 적어 주세요.\n" : '') . "서비스 코드\n" . implode("\n", $svc) . "\n\n" . s($in['notes'] ?? '', 4000)), $t0); }
    $d = ['ai_advice' => $res['text'], 'ai_model' => mb_substr($res['model'], 0, 60), 'ai_generated_at' => now(), 'diagnosis_reviewed' => 0, 'updated_at' => now(), 'ai_chat' => '[]']; // 새 조언이면 대화도 새로
    if (b($in['replace_diagnosis'] ?? true) || !$r['diagnosis']) $d['diagnosis'] = $res['text'];
    $secs = round(microtime(true) - $t0, 1); $m = $res['meta'] ?? null; // 걸린 시간을 감사 로그에 남겨 실제 속도를 확인할 수 있게
    upd('mrs_report', $d, $id); audit('report.ai', $r['report_no'], ($res['fallback'] ? $res['model'] . (!empty($res['timeout']) ? ' (제한 시간 초과 → 규칙 기반)' : ' (외부 전송 없음)') : $res['model'] . ' · Claude 전송 (가린 이름 ' . ($res['masked'] ?? 0) . '개)')
        . " · 전체 {$secs}초" . ($m ? " (Claude {$m['secs']}초 · {$m['speed']} · 입력 {$m['in']}/출력 {$m['out']} 토큰)" : ''));
    $o = report_detail($id); $o['ai_note'] = $res['note']; $o['ai_fallback'] = $res['fallback']; $o['ai_seconds'] = $secs; out($o);
});
route('PUT', 'reports/(\d+)/diagnosis', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r); $txt = (string)($in['diagnosis'] ?? ''); $rev = b($in['reviewed'] ?? false);
    if ($rev && trim($txt) === '') fail('진단 의견을 입력하세요.');
    if ($rev && !$r['ai_advice']) fail('AI 진단 조언을 먼저 받아야 합니다. (필수)');
    upd('mrs_report', ['diagnosis' => $txt, 'diagnosis_reviewed' => $rev ? 1 : 0, 'updated_at' => now()], $id);
    audit('report.diagnosis', $r['report_no'], $rev ? '검토 확정' : '임시 저장'); out(report_detail($id));
});
route('PUT', 'reports/(\d+)/plan', function ($id) use ($in) { need('report.edit'); report_lock_check(report_get($id)); upd('mrs_report', ['plan' => je((object)($in['plan'] ?? [])), 'updated_at' => now()], $id); out(report_detail($id)); });
route('POST', 'reports/(\d+)/generate', function ($id) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    if (!$r['ai_advice']) fail('AI 진단 조언을 먼저 받아야 합니다. (필수)');
    if (!(int)$r['diagnosis_reviewed'] || trim($r['diagnosis']) === '') fail('엔지니어가 진단 의견을 검토·확정해야 보고서를 생성할 수 있습니다.');
    if (!class_exists('ZipArchive')) fail('서버에 PHP zip 확장이 없어 PPT/엑셀을 만들 수 없습니다. 호스팅 관리 화면에서 zip 확장을 켜 주세요.', 500);
    run_analysis($r); $warn = generate_files(report_get($id), false);
    if ($r['status'] === 'draft') upd('mrs_report', ['status' => 'review'], $id);
    audit('report.generate', $r['report_no']); out(report_detail($id) + ['warnings' => $warn]);
});
function can_log_reset($me, $r) { return $me && in_array('log.upload', $me['perms'], true) && ((int)$me['id'] === (int)($r['engineer_id'] ?? 0) || can_approve($me, $r)); }
/* 로그 초기화 (다음 점검 준비): 사용자가 버튼을 눌렀을 때만. undo=1 이면 이 보고서에 쓴 로그를 다시 이번 점검용으로 */
/* 이전 단계로: 입력한 값은 지우지 않고 진행 단계만 한 단계 앞으로 돌립니다.
   검토본을 만든 뒤(review) → 보고서 생성 전(draft, 진단 의견 확정은 유지) / 진단 의견을 확정한 뒤 → 확정 체크만 풂.
   최종 확정·발송·서명한 보고서는 되돌릴 수 없고 정정본으로만 엽니다 */
route('POST', 'reports/(\d+)/step-back', function ($id) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    // 2026-12-16: 보고서 생성이 최종 확정으로 옮겨져 '보고서 생성 전으로' 단계는 없음. 확정 체크를 풀고 (검토본을 미리 만들었으면) 초안 상태로
    if ((int)$r['diagnosis_reviewed'] || $r['status'] === 'review') { upd('mrs_report', ['diagnosis_reviewed' => 0, 'status' => 'draft', 'updated_at' => now()], $id); $to = 'diagnosis'; }
    else fail('더 돌아갈 단계가 없습니다. 로그와 기본 정보는 [정보 수정]과 [로그 넣기]로 고칠 수 있습니다.');
    audit('report.step_back', $r['report_no'], '진단 의견 검토로');
    out(report_detail($id) + ['stepped' => $to]);
});
route('POST', 'reports/(\d+)/log-reset', function ($id) use ($in) {
    $me = need('log.upload'); $r = report_get($id);
    if (!can_log_reset($me, $r)) fail('로그 초기화는 이 보고서 담당 엔지니어, 그 팀장, 관리자만 할 수 있습니다.', 403);
    if (b($in['undo'] ?? false)) { q("UPDATE mrs_log_file SET used_report_id=NULL, used_at=NULL WHERE used_report_id=?", [$id]); q("UPDATE mrs_perf_archive SET used_report_id=NULL WHERE used_report_id=?", [$id]); audit('report.log_reset_undo', $r['report_no']); }
    else {
        if (!in_array($r['status'], ['completed', 'sent'], true)) fail('최종 확정한 보고서에서만 로그를 초기화할 수 있습니다.');
        if (val("SELECT COUNT(*) FROM mrs_log_file WHERE used_report_id=?", [$id])) fail('이미 초기화했습니다. 다시 하려면 먼저 [되돌리기]를 누르세요.');
        consume_logs($r); audit('report.log_reset', $r['report_no']);
    }
    out(report_detail($id));
});
/* 육안 점검·엔지니어 의견 임시 저장 (최종 확정 전, 파일은 만들지 않음) — 2026-12-16 */
route('PUT', 'reports/(\d+)/final-draft', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    $vis = []; foreach ((array)($in['visual_inspection'] ?? []) as $eid => $items) foreach ((array)$items as $k => $v) if (in_array($v, VISUAL_CHOICES, true)) $vis[(string)$eid][$k] = $v;
    upd('mrs_report', ['visual_inspection' => je((object)$vis), 'final_comment' => trim((string)($in['final_comment'] ?? '')), 'updated_at' => now()], $id);
    audit('report.final_draft', $r['report_no'], '육안 점검·엔지니어 의견 임시 저장'); out(report_detail($id));
});
route('PUT', 'reports/(\d+)/finalize', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    /* 2026-12-16 사용자 요청: AI 조언 뒤에는 [저장]만, 육안 점검·엔지니어 의견을 넣고 [최종 확정]을 누를 때 보고서 파일을 만듦.
       그래서 검토본을 먼저 만들지 않아도(draft) 바로 최종 확정할 수 있습니다 */
    if (!$r['ai_advice']) fail('AI 진단 조언을 먼저 받아야 합니다. (필수)');
    $vis = []; foreach ((array)($in['visual_inspection'] ?? []) as $eid => $items) foreach ((array)$items as $k => $v) if (in_array($v, VISUAL_CHOICES, true)) $vis[(string)$eid][$k] = $v;
    upd('mrs_report', ['visual_inspection' => je((object)$vis), 'final_comment' => trim((string)($in['final_comment'] ?? '')), 'updated_at' => now()], $id); // 입력값은 임시 저장
    $miss = missing_for_completion(report_get($id));
    if ($miss) fail('필수 항목 누락: ' . implode(' / ', $miss));
    if (!class_exists('ZipArchive')) fail('서버에 PHP zip 확장이 없어 PPT/엑셀을 만들 수 없습니다. 호스팅 관리 화면에서 zip 확장을 켜 주세요.', 500);
    run_analysis(report_get($id)); $warn = generate_files(report_get($id), true);
    upd('mrs_report', ['status' => 'completed', 'completed_at' => now()], $id); history_sync_report(report_get($id));
    inc_close_by_report(report_get($id), me()); // 점검 분류 지원 건은 최종 확정으로 자동 완료 (v37)
    // 점검 이력에 이번 점검 한 줄 (자동)
    // 서명 확인 보고서: 최종본이 바뀌었으므로 이전 서명 링크는 닫고 '서명 대기'로
    $rr = report_get($id); sign_revoke_open((int)$id, '최종본 다시 만듦'); upd('mrs_report', ['sign_status' => (int)$rr['sign_required'] ? 'wait' : null], $id);
    audit('report.complete', $r['report_no']); out(report_detail($id) + ['warnings' => $warn]);
});
route('POST', 'reports/(\d+)/approve', function ($id) {
    $me = need('report.view'); $r = report_get($id);
    if (!in_array($r['status'], ['completed', 'sent'], true)) fail('최종 확정된 보고서만 승인할 수 있습니다.');
    if (!can_approve($me, $r)) fail('승인은 관리자 또는 담당 엔지니어의 팀장만 할 수 있습니다.', 403);
    if (!approval_needed($r)) fail('승인이 필요 없거나 이미 승인된 보고서입니다.');
    approval_set($r, $me); out(report_detail($id));
});
/* 정정본: 최종 확정·발송된 보고서를 관리자 또는 담당 엔지니어의 팀장이 다시 엽니다.
   지금 파일은 revisions/R{n} 폴더로 옮겨 보관하고, 번호에 -R{n} 을 붙이며, 사유를 남깁니다. */
route('POST', 'reports/(\d+)/reopen', function ($id) use ($in) {
    $me = need('report.edit'); $r = report_get($id);
    if (!in_array($r['status'], ['completed', 'sent'], true)) fail('최종 확정된 보고서만 정정본으로 다시 열 수 있습니다.');
    if (!is_admin_u($me) && !(is_leader_u($me) && $r['engineer_id'] && can_manage_user($me, (int)$r['engineer_id']))) fail('정정본은 관리자 또는 담당 엔지니어의 팀장만 만들 수 있습니다.', 403);
    $why = trim(s($in['reason'] ?? '', 1000)); if (mb_strlen($why) < 5) fail('정정 사유를 5자 이상 적어 주세요. 고객 메일에도 함께 표시됩니다.');
    $rev = (int)$r['revision'] + 1;
    $dir = report_dir($r['report_no']); $keep = "$dir/revisions/R" . ($rev - 1); if (!is_dir($keep)) @mkdir($keep, 0775, true);
    $kept = [];
    foreach (all("SELECT * FROM mrs_report_file WHERE report_id=? AND kind<>'sheet'", [$id]) as $f) { // 현장 점검표 스캔은 점검 기록이라 새 판에도 그대로
        $src = data_dir() . '/' . $f['stored_path']; if (!is_file($src)) continue;
        $dst = "$keep/" . basename($f['stored_path']);
        if (@rename($src, $dst) || (@copy($src, $dst) && @unlink($src))) $kept[] = ['format' => $f['file_format'], 'filename' => $f['filename'], 'path' => substr($dst, strlen(data_dir()) + 1), 'size' => (int)$f['size_bytes']];
    }
    q("DELETE FROM mrs_report_file WHERE report_id=? AND kind<>'sheet'", [$id]); sign_reset($r, '정정본');
    ins('mrs_report_revision', ['report_id' => (int)$id, 'revision' => $rev - 1, 'reason' => $why, 'files' => je($kept), 'created_by' => $me['id'], 'created_at' => now()]);
    upd('mrs_report', ['revision' => $rev, 'revision_note' => $why, 'status' => 'review', 'completed_at' => null, 'approved_by' => null, 'approved_at' => null, 'approval_reminded_at' => null, 'updated_at' => now()], $id); // 정정본은 승인을 다시 받습니다
    audit('report.reopen', $r['report_no'] . '-R' . $rev, $why);
    out(report_detail($id));
});
route('GET', 'reports/(\d+)/revisions/(\d+)/(\d+)', function ($rid, $rowId, $idx) {
    need('report.view'); report_get($rid);
    $v = one("SELECT * FROM mrs_report_revision WHERE id=? AND report_id=?", [$rowId, $rid]); if (!$v) fail('이전 판을 찾을 수 없습니다.', 404);
    $f = jd($v['files'], [])[(int)$idx] ?? null; if (!$f) fail('파일이 없습니다.', 404);
    send_file(data_dir() . '/' . $f['path'], $f['filename'], ['pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'][$f['format']] ?? 'application/octet-stream');
});
route('GET', 'reports/(\d+)/files/(\d+)', function ($rid, $fid) {
    need('report.view'); $f = one("SELECT * FROM mrs_report_file WHERE id=? AND report_id=?", [$fid, $rid]); if (!$f) fail('파일이 없습니다.', 404);
    send_file(data_dir() . '/' . $f['stored_path'], $f['filename'], ['pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][$f['file_format']] ?? 'application/octet-stream', in_array($f['file_format'], ['pdf', 'jpg', 'jpeg', 'png'], true) && g('view'));
});
route('POST', 'reports/(\d+)/send', function ($id) use ($in) {
    $me = need('report.send'); $r = report_get($id);
    if (!in_array($r['status'], ['completed', 'sent'], true)) fail('최종 완료된 보고서만 발송할 수 있습니다.');
    if ((int)$r['sign_required'] && ($r['sign_status'] ?? '') !== 'done' && !b($in['skip_sign'] ?? false)) fail('고객 서명을 받아야 하는 보고서입니다. [서명 요청]으로 서명을 받으면 서명본이 자동으로 발송됩니다. 서명 없이 보내려면 [서명 없이 보내기]를 고르세요.', 409);
    if (approval_needed($r)) { // 위험 판정: 팀장·관리자 승인 뒤에만. 승인할 수 있는 사람이 보내면 그 자리에서 승인으로 기록
        if (!can_approve($me, $r)) fail('위험 판정 보고서는 팀장 승인 뒤에 보낼 수 있습니다. 팀장에게 승인을 요청하세요.', 409);
        approval_set($r, $me);
    }
    $to = array_values(array_filter(array_map('trim', (array)($in['to'] ?? [])))); $cc = array_values(array_filter(array_map('trim', (array)($in['cc'] ?? []))));
    if (!$to) fail('받는 사람을 입력하세요.');
    $fids = array_map('intval', (array)($in['file_ids'] ?? []));
    // 첨부: 고른 파일만. 고르지 않으면 PDF 한 개(없으면 전체)
    $all = all("SELECT * FROM mrs_report_file WHERE report_id=?", [$id]);
    if ($fids) { $files = array_values(array_filter($all, function ($f) use ($fids) { return in_array((int)$f['id'], $fids, true); })); if ($all && !$files) fail('첨부할 파일을 다시 골라 주세요.'); }
    else { $files = array_values(array_filter($all, function ($f) { return $f['file_format'] === 'pdf'; })) ?: $all; }
    $vd = report_vendor($r); $co = company_for($vd); $company = $co['name']; // 다른 회사 이름으로 낸 보고서는 메일 인사말·서명도 그 회사 이름으로
    $rev = (int)($r['revision'] ?? 0); $tag = $rev ? "[정정본 R{$rev}] " : '';
    $subject = s($in['subject'] ?? '', 300) ?: "[$company] {$tag}{$r['title']} ({$r['inspection_date']})";
    if ($rev && mb_strpos($subject, '정정') === false) $subject = $tag . $subject; // 제목을 직접 써도 정정본 표시는 꼭 붙입니다
    $msg = trim((string)($in['message'] ?? '')) ?: "안녕하세요, {$company}입니다.\n\n{$r['title']}를 첨부와 같이 송부드립니다.\n검토 부탁드립니다.\n\n감사합니다.";
    if ($rev) $msg = "※ 이 보고서는 앞서 보내 드린 보고서의 정정본(R{$rev})입니다. 이전 보고서 대신 이 보고서를 사용해 주세요.\n정정 사유: " . ($r['revision_note'] ?: '-') . "\n\n" . $msg;
    $eng0 = engineer_of($r); $eng = eng_for_vendor($eng0, $vd);
    $sig = implode(' | ', array_filter([trim($eng['name'] . ' ' . $eng['title']), $eng['phone'], $eng['email']]));
    $h = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
    $html = "<div style=\"font-family:'Malgun Gothic',sans-serif;font-size:14px;color:#1f2937\"><div style='background:#0B2E4F;color:#fff;padding:16px 20px;font-size:18px;font-weight:700'>" . $h($r['title'])
        . "</div><div style='height:4px;background:#1969A5'></div><div style='padding:20px;line-height:1.7'>" . nl2br($h($msg)) . "</div>"
        . "<div style='padding:12px 20px;color:#6b7785;font-size:12px;border-top:1px solid #d5dee8'>" . ($sig ? $h($sig) . '<br>' : '') . $h(implode(' · ', array_filter([$company, $co['address']])))
        . '<br>첨부: ' . $h(implode(', ', array_column($files, 'filename'))) . '</div></div>';
    $text = $msg . ($sig ? "\n\n-- \n$sig\n$company" : '');
    $status = 'sent'; $err = '';
    mail_reply_to($eng0['email'] ?: ($me['email'] ?? '')); // 고객이 회신하면 담당 엔지니어에게
    try { mail_send($to, $cc, $subject, $text, $html, array_map(function ($f) { return [$f['filename'], data_dir() . '/' . $f['stored_path']]; }, $files)); upd('mrs_report', ['status' => 'sent', 'sent_at' => now()], $id); }
    catch (Throwable $e) { $status = 'failed'; $err = $e->getMessage(); }
    ins('mrs_mail_log', ['report_id' => (int)$id, 'recipients' => je($to), 'cc' => je($cc), 'subject' => mb_substr($subject, 0, 300), 'status' => $status, 'error' => $err, 'sent_by' => $me['id'], 'created_at' => now()]);
    audit('report.send', $r['report_no'], "$status: " . implode(', ', $to));
    if ($status === 'failed') fail("메일 발송 실패: $err", 502);
    out(report_detail($id));
});
