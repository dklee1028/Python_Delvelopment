<?php
/* MRS API 길(route): 보고서 읽기·목록·상세 (다른 보고서 파일이 함께 쓰는 함수)
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 보고서 ===== */
route('GET', 'catalog', function () {
    need('report.view');
    out(['report_types' => REPORT_TYPES, 'work_subtypes' => WORK_SUBTYPES, 'service_codes' => SERVICE_CODES, 'service_profile' => SERVICE_PROFILE, 'visual_items' => VISUAL_ITEMS, 'visual_choices' => VISUAL_CHOICES,
        'default_steps' => default_steps(), 'default_rollback' => DEFAULT_ROLLBACK, 'status' => STATUS_KO, 'variants' => VARIANT_LABEL,
        'ai_enabled' => (bool)conf('anthropic_key'), 'mail_enabled' => mail_ready(),
        'cmd_scripts' => cmd_scripts_all(),
        'engineers' => array_map(function ($u) { return ['id' => (int)$u['id'], 'name' => trim(($u['full_name'] ?: $u['username']) . ' ' . $u['title'])]; }, all("SELECT id, username, full_name, title FROM mrs_user WHERE is_active=1 ORDER BY full_name"))]);
});
function user_name($id) { static $c = []; if (!$id) return ''; if (!isset($c[$id])) $c[$id] = (string)val("SELECT COALESCE(NULLIF(full_name,''), username) FROM mrs_user WHERE id=?", [$id]); return $c[$id]; }
/* 목록용 열: 큰 열(analysis·plan 등)은 빼고, 고객명과 장비 수는 같은 쿼리에서 함께 가져옵니다 */
const REPORT_LIST_COLS = "r.id, r.report_no, r.revision, r.revision_note, r.title, r.customer_id, r.report_type, r.doc_mode, r.work_subtype, r.variant, r.status, r.overall_status, r.inspection_date, r.inspection_src, r.created_at, r.field_out_at, r.field_out_mode, r.field_out_n,
    r.engineer_id, r.created_by, r.updated_at, r.completed_at, r.sent_at, r.approved_at, r.sign_required, r.sign_status, r.signed_at, c.name customer_name, (SELECT COUNT(*) FROM mrs_report_equipment re WHERE re.report_id=r.id) eq_count, (SELECT COUNT(*) FROM mrs_report_file sf WHERE sf.report_id=r.id AND sf.kind IN ('sheet','scan')) scan_count";
function report_list($where, $p = [], $tail = '') { return array_map('report_brief', all("SELECT " . REPORT_LIST_COLS . " FROM mrs_report r JOIN mrs_customer c ON c.id=r.customer_id WHERE $where $tail", $p)); }
function report_brief($r) {
    $cn = array_key_exists('customer_name', $r) ? $r['customer_name'] : val("SELECT name FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    return ['id' => (int)$r['id'], 'report_no' => report_no_disp($r), 'revision' => (int)($r['revision'] ?? 0), 'revision_note' => $r['revision_note'] ?? '', 'approval_pending' => approval_needed($r), 'title' => $r['title'], 'customer_id' => (int)$r['customer_id'], 'customer_name' => $cn ?: '',
        'report_type' => $r['report_type'], 'report_type_label' => report_is_done($r) ? '완료 보고서' : (REPORT_TYPES[$r['report_type']] ?? $r['report_type']), 'doc_mode' => (string)($r['doc_mode'] ?? ''), 'doc_label' => $r['report_type'] === 'workplan' ? work_doc_label($r) : '', 'work_subtype' => $r['work_subtype'] ?: '',
        'work_subtype_label' => WORK_SUBTYPES[$r['work_subtype']] ?? '', 'variant' => $r['variant'], 'variant_label' => VARIANT_LABEL[$r['variant']] ?? '',
        'status' => $r['status'], 'status_label' => STATUS_KO[$r['status']] ?? $r['status'], 'overall_status' => $r['overall_status'] ?: '', 'overall_label' => $r['overall_status'] ? (STATUS_LONG[$r['overall_status']] ?? '') : NA_TEXT,
        'inspection_date' => (string)$r['inspection_date'], 'inspection_src' => (string)($r['inspection_src'] ?? ''), 'created_date' => substr((string)($r['created_at'] ?? ''), 0, 10), 'equipment_count' => (int)(array_key_exists('eq_count', $r) ? $r['eq_count'] : val("SELECT COUNT(*) FROM mrs_report_equipment WHERE report_id=?", [$r['id']])),
        'engineer_id' => $r['engineer_id'] ? (int)$r['engineer_id'] : null, 'engineer_name' => user_name($r['engineer_id']), 'created_by_name' => user_name($r['created_by']),
        'updated_at' => substr($r['updated_at'], 0, 16), 'completed_at' => $r['completed_at'] ? substr($r['completed_at'], 0, 16) : null, 'sent_at' => $r['sent_at'] ? substr($r['sent_at'], 0, 16) : null,
        'sign_required' => (bool)(int)($r['sign_required'] ?? 0), 'sign_status' => (string)($r['sign_status'] ?? ''), 'sign_label' => SIGN_STATUS_KO[$r['sign_status'] ?? ''] ?? '',
        'field_out' => !empty($r['field_out_at']) ? ['at' => substr($r['field_out_at'], 0, 16), 'mode' => (string)($r['field_out_mode'] ?? ''), 'n' => (int)($r['field_out_n'] ?? 0)] : null,
        'scan_count' => (int)(array_key_exists('scan_count', $r) ? $r['scan_count'] : val("SELECT COUNT(*) FROM mrs_report_file WHERE report_id=? AND kind IN ('sheet','scan')", [$r['id']]))];
}
function report_revisions($rid) {
    return array_map(function ($v) { return ['id' => (int)$v['id'], 'revision' => (int)$v['revision'], 'reason' => $v['reason'], 'by' => user_name($v['created_by']), 'at' => substr($v['created_at'], 0, 16),
        'files' => array_map(function ($f, $i) { return ['idx' => $i, 'format' => $f['format'], 'filename' => $f['filename'], 'size' => $f['size']]; }, $fs = jd($v['files'], []), array_keys($fs))]; },
        all("SELECT * FROM mrs_report_revision WHERE report_id=? ORDER BY revision DESC", [$rid]));
}
function report_detail($rid) {
    $r = report_get($rid); $an = jd($r['analysis'], []); $eqs = [];
    // 진단 항목 근거(이벤트 이름별 내용 등, 2026-12-15) 이전에 분석한 보고서: 아직 고칠 수 있는 보고서만 한 번 다시 분석 (확정·서명 끝난 보고서는 그대로)
    $old = false; foreach ($an as $x) if (is_array($x) && isset($x['analysis']) && (int)($x['analysis']['ev_v'] ?? 0) < EV_V) $old = true;
    if ($old && !report_locked($r) && !sign_locked($r)) { run_analysis($r); $r = report_get($rid); $an = jd($r['analysis'], []); }
    $d = report_brief($r);
    foreach (report_eq_links($rid) as $i => $e) {
        $a = $an[(string)$e['id']] ?? []; $p = $a['parsed'] ?? [];
        $eqs[] = ['id' => (int)$e['id'], 'seq' => $i + 1, 'name' => $e['name'], 'model' => $e['model'], 'serial' => $e['serial'], 'os_version' => log_os($p), 'analysis' => $a['analysis'] ?? null,
            'log_ids' => $a['log_ids'] ?? [], 'aggregates' => array_slice($p['aggregates'] ?? [], 0, 12), 'volumes' => array_slice($p['volumes'] ?? [], 0, 12), 'events' => $p['events'] ?? null,
            'ha' => $p['ha'] ?? null, 'ports_down' => $p['ports_down'] ?? [], 'failed_disks' => $p['disks']['failed'] ?? [], 'spare' => $p['disks']['spare'] ?? 0,
            'visual_hints' => (object)($a['analysis']['visual_hints'] ?? []), 'os_mode' => $p['os_mode'] ?? '', 'repair_line' => eq_repair_line(['parsed' => $p]), // 로그 보정 한 줄 (2026-12-15)
            'cmd_summary' => array_count_values(array_map(function ($c) { return $c['status']; }, cmd_check_rows($p, $r['report_type']))),
            'volumes_hidden' => $p['volumes_hidden'] ?? 0, 'auto_logs' => $a['auto_logs'] ?? false, 'util' => $p['util'] ?? null, 'perf' => isset($a['perf']) ? ['id' => $a['perf']['id'], 'file' => $a['perf']['file'], 'uploaded' => $a['perf']['uploaded'], 'status' => $a['perf']['status'], 'findings' => count($a['perf']['findings'])] : null];
    }
    $eng = $r['engineer_id'] ? one("SELECT full_name, username FROM mrs_user WHERE id=?", [$r['engineer_id']]) : null;
    $d += ['template_id' => $r['template_id'] === null ? null : (int)$r['template_id'], 'service_codes' => jd($r['service_codes'], []), 'plan' => (object)jd($r['plan'], []),
        'equipment_ids' => array_map('intval', array_column(report_eq_links($rid), 'id')), 'log_ids' => report_log_ids($rid), 'equipments' => $eqs,
        'ai_advice' => $r['ai_advice'] ?: '', 'ai_chat' => jd($r['ai_chat'] ?? '', []), 'ai_model' => $r['ai_model'] ?: '', 'ai_generated_at' => $r['ai_generated_at'] ? substr($r['ai_generated_at'], 0, 16) : null,
        'include_perf' => (bool)(int)($r['include_perf'] ?? 1), 'diagnosis' => $r['diagnosis'] ?: '', 'diagnosis_reviewed' => (bool)(int)$r['diagnosis_reviewed'], 'visual_inspection' => (object)jd($r['visual_inspection'], []),
        'final_comment' => $r['final_comment'] ?: '', 'engineer_id' => $r['engineer_id'] === null ? null : (int)$r['engineer_id'], 'engineer_name' => $eng ? ($eng['full_name'] ?: $eng['username']) : '',
        'files' => array_map(function ($f) { return ['id' => (int)$f['id'], 'format' => $f['file_format'], 'kind' => $f['kind'], 'filename' => $f['filename'], 'size' => (int)$f['size_bytes'], 'created_at' => substr($f['created_at'], 0, 16), 'by' => user_name($f['uploaded_by'] ?? null), 'pages' => (int)($f['pages'] ?? 0), 'note' => (string)($f['note'] ?? ''), 'ai_read' => ($ar = jd($f['ai_read'] ?? '', null)) ? ['at' => substr((string)($ar['at'] ?? ''), 0, 16), 'read' => (int)($ar['read'] ?? 0), 'applied_at' => substr((string)($ar['applied_at'] ?? ''), 0, 16), 'applied_by' => (string)($ar['applied_by'] ?? '')] : null]; },
            all("SELECT * FROM mrs_report_file WHERE report_id=? ORDER BY id", [$rid])),
        'mails' => array_map(function ($m) { return ['at' => substr($m['created_at'], 0, 16), 'to' => jd($m['recipients'], []), 'cc' => jd($m['cc'], []), 'status' => $m['status'], 'error' => $m['error'] ?: '', 'subject' => $m['subject']]; },
            all("SELECT * FROM mrs_mail_log WHERE report_id=? ORDER BY id DESC", [$rid])),
        'missing' => missing_for_completion($r), 'incident' => function_exists('inc_for_report') ? inc_for_report($r) : null,
        'recipients' => array_map(function ($c) { return ['name' => $c['name'], 'email' => $c['email'], 'default' => (bool)(int)$c['receive_reports']]; },
            all("SELECT * FROM mrs_customer_contact WHERE customer_id=? AND email<>'' ORDER BY is_primary DESC, id", [$r['customer_id']]))];
    $fm = !empty($r['form_id']) ? one("SELECT id, name, status FROM mrs_form WHERE id=?", [$r['form_id']]) : null;
    $d['form'] = $fm ? ['id' => (int)$fm['id'], 'name' => $fm['name'], 'deleted' => $fm['status'] === 'deleted'] : null;
    $d['can_log_reset'] = can_log_reset(me(), $r);
    $d['log_reset'] = (int)val("SELECT COUNT(*) FROM mrs_log_file WHERE used_report_id=?", [$rid]); // 초기화로 넘긴 로그 수
    $fsp = $fm ? report_form_spec($r) : null; $fx = jd($r['form_extra'] ?? '', []); $feq = $fsp ? report_form_eqs($rid) : [];
    if ($fsp) $fx = lv_effective($fsp, $fx, lv_report_eqs($r)); // 로그 값을 기본값으로 (화면에 '로그' 표시)
    $d['form_tables'] = $fsp ? fb_extra_tables($fsp, $fx, $feq) : []; $d['form_inputs'] = $fsp ? fb_inputs_out($fsp, $fx, $feq) : ['report' => [], 'eq' => []];
    $d['form_carried'] = $fsp ? (string)(((array)$fx)['_from'] ?? '') : '';
    $d['revisions'] = report_revisions($rid); $d['approval'] = approval_info($r, me()); $d['sign'] = sign_info($r);
    $d['include'] = report_include_out($r);
    $d['std_form'] = !empty($r['std_form_id']) ? ['id' => (int)$r['std_form_id'], 'name' => (string)$r['std_form_name']] : null;
    $d['form_name'] = $r['form_id'] ? (string)val("SELECT name FROM mrs_form WHERE id=?", [$r['form_id']]) : '';
    $d['sign_files'] = array_map(function ($f) { return ['id' => (int)$f['id'], 'kind' => $f['kind'], 'filename' => $f['filename']]; }, report_sign_files($rid));
    $d['loose_scans'] = (int)val("SELECT COUNT(*) FROM mrs_customer_scan WHERE customer_id=?", [$r['customer_id']]); // 이 고객에 붙여 둔(보고서에 아직 연결하지 않은) 스캔 수
    $rv = $r['vendor_id'] ?? null; $vv = report_vendor($r); $cv = vendor_resolve(one("SELECT vendor_id FROM mrs_customer WHERE id=?", [$r['customer_id']]) ?: []);
    $d['vendor'] = ['sel' => $rv === null || $rv === '' ? null : (int)$rv, 'name' => company_for($vv)['name'], 'other' => (bool)$vv, 'customer_default' => $cv ? $cv['name'] : '', 'own' => conf('company_name') ?: 'DATANEX'];
    $d['locked'] = report_locked($r); $d['lock_kind'] = sign_locked($r) ? 'signed' : ($r['status'] === 'sent' ? 'sent' : ($r['status'] === 'completed' ? 'completed' : ''));
    $me = me(); $d['can_reopen'] = $me && in_array($r['status'], ['completed', 'sent'], true) && in_array('report.edit', $me['perms'], true)
        && (is_admin_u($me) || (is_leader_u($me) && $r['engineer_id'] && can_manage_user($me, (int)$r['engineer_id'])));
    return $d;
}
