<?php
/* MRS API 길(route): 고객 서명, 종이 서명본, 현장 점검표·스캔 판독, 현장용 출력, 서명 페이지(로그인 없음), 보고서 삭제
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 고객 서명 확인 ===== */
/* 이번 보고서만 서명 받기 켜기/끄기 (서명이 끝난 보고서는 바꿀 수 없음) */
route('PUT', 'reports/(\d+)/sign-required', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); sign_lock_check($r); $on = b($in['on'] ?? false);
    if (!$on) sign_revoke_open((int)$id, '서명 받기 끔');
    upd('mrs_report', ['sign_required' => $on ? 1 : 0, 'sign_status' => $on && in_array($r['status'], ['completed', 'sent'], true) ? 'wait' : null, 'updated_at' => now()], $id);
    audit('report.sign_required', $r['report_no'], $on ? '서명 받기 켬' : '서명 받기 끔'); out(report_detail($id));
});
/* 서명 요청: method=web → 운영담당자에게 서명 링크 메일 / onsite → 이 기기에서 바로 서명 (링크를 돌려줌, 하루 유효) */
route('POST', 'reports/(\d+)/sign-request', function ($id) use ($in) {
    $me = need('report.send'); $r = report_get($id); $method = ($in['method'] ?? '') === 'onsite' ? 'onsite' : 'web';
    if (approval_needed($r)) { if (!can_approve($me, $r)) fail('위험 판정 보고서는 팀장 승인 뒤에 고객에게 서명을 요청할 수 있습니다.', 409); approval_set($r, $me); $r = report_get($id); }
    if ($method === 'web' && !mail_ready()) fail('메일 발송 설정이 없어 서명 링크를 보낼 수 없습니다. [시스템 설정 › 메일 발송]을 먼저 설정하거나 [현장에서 바로 서명]을 쓰세요.');
    $cid = (int)($in['contact_id'] ?? 0); $ct = $cid ? one("SELECT * FROM mrs_customer_contact WHERE id=? AND customer_id=?", [$cid, $r['customer_id']]) : null;
    $signer = ['name' => $in['name'] ?? ($ct['name'] ?? ''), 'email' => $in['email'] ?? ($ct['email'] ?? ''), 'contact_id' => $ct ? (int)$ct['id'] : null];
    [$req, $token, $doc] = sign_request_create($r, $signer, $method, $me);
    $o = ['method' => $method];
    if ($method === 'web') {
        [$st, $err] = sign_request_mail(report_get($id), $req, $token, $doc, $me, (string)($in['message'] ?? ''));
        audit('report.sign_request', $r['report_no'], "$st: {$req['signer_name']} <{$req['signer_email']}>");
        if ($st === 'failed') { sign_revoke_open((int)$id, '메일 발송 실패'); upd('mrs_report', ['sign_status' => 'wait'], $id); fail("서명 요청 메일 발송 실패: $err", 502); }
    } else { $o['link'] = sign_link($token); audit('report.sign_request', $r['report_no'], "현장 서명: {$req['signer_name']}"); }
    out(report_detail($id) + ['sign_result' => $o]);
});
route('POST', 'reports/(\d+)/sign-cancel', function ($id) {
    need('report.send'); $r = report_get($id); sign_revoke_open((int)$id, '엔지니어가 취소'); audit('report.sign_cancel', $r['report_no']); out(report_detail($id));
});
/* 종이 서명본(스캔·사진) 올리기 → 서명 완료 + (기본) 서명본 자동 발송 */
route('POST', 'reports/(\d+)/sign-paper', function ($id) {
    $me = need('report.send'); $r = report_get($id); $f = upload_list('file')[0] ?? null;
    if (approval_needed($r)) { if (!can_approve($me, $r)) fail('위험 판정 보고서는 팀장 승인 뒤에 등록할 수 있습니다.', 409); approval_set($r, $me); $r = report_get($id); }
    [$q, $file, $mail] = sign_paper($r, $f, $_POST, $me);
    out(report_detail($id) + ['mail' => ['status' => $mail[0], 'error' => $mail[1]]]);
});
/* 서명본 다시 보내기 (자동 발송이 실패했거나 받는 사람을 고친 뒤) */
route('POST', 'reports/(\d+)/sign-deliver', function ($id) {
    $me = need('report.send'); $r = report_get($id); if (!sign_locked($r)) fail('아직 서명을 받지 않은 보고서입니다.');
    $q = one("SELECT * FROM mrs_sign_request WHERE report_id=? AND status='signed' ORDER BY id DESC", [$id]); if (!$q) fail('서명 기록을 찾을 수 없습니다.', 404);
    $file = $q['signed_file_id'] ? one("SELECT * FROM mrs_report_file WHERE id=? AND report_id=?", [$q['signed_file_id'], $id]) : null;
    if (!$file && $q['method'] !== 'paper') { $file = sign_build_pdf($r, $q); upd('mrs_sign_request', ['signed_file_id' => (int)$file['id']], $q['id']); }
    if (!$file) fail('서명본 파일이 없습니다.', 404);
    [$st, $err] = sign_deliver($r, $file, $q, $me); audit('report.sign_deliver', $r['report_no'], $st);
    if ($st === 'failed') fail("서명본 발송 실패: $err", 502);
    out(report_detail($id));
});
/* 현장 점검표 스캔 올리기 / 지우기 */
route('POST', 'reports/(\d+)/sheet-scan', function ($id) {
    need('report.edit'); $r = report_get($id); report_lock_check($r); $f = report_scan_store($r, upload_list('file')[0] ?? null, 'sheet', '현장점검표');
    audit('report.sheet_scan', $r['report_no'], $f['filename']); out(report_detail($id));
});
route('DELETE', 'reports/(\d+)/files/(\d+)', function ($rid, $fid) {
    need('report.edit'); $r = report_get($rid); report_lock_check($r); $f = one("SELECT * FROM mrs_report_file WHERE id=? AND report_id=?", [$fid, $rid]); if (!$f) fail('파일이 없습니다.', 404);
    if ($f['kind'] !== 'sheet') fail('현장 점검표 스캔만 지울 수 있습니다. 보고서 파일은 다시 만들면 바뀌고, 서명본은 정정본으로만 바꿀 수 있습니다.');
    @unlink(data_dir() . '/' . $f['stored_path']); q("DELETE FROM mrs_report_file WHERE id=?", [$fid]); audit('report.sheet_scan_delete', $r['report_no'], $f['filename']); out(report_detail($rid));
});
/* 스캔 자동 판독: 현장에서 손으로 체크한 스캔을 AI 로 읽어 육안 점검 결과를 제안합니다. 제안은 파일에 적어 두고(ai_read), 엔지니어가 확인해 [확인 후 반영]을 눌러야 점검 건에 들어갑니다 */
function scan_file_get($rid, $fid) {
    $f = one("SELECT * FROM mrs_report_file WHERE id=? AND report_id=?", [$fid, $rid]); if (!$f) fail('파일이 없습니다.', 404);
    if (!in_array($f['kind'], ['sheet', 'scan'], true)) fail('현장에서 받아 온 스캔 파일만 읽을 수 있습니다.');
    return $f;
}
function scan_read_eqs($rid) { return array_map(function ($e) { return ['id' => (int)$e['id'], 'seq' => (int)$e['seq'], 'name' => $e['name'], 'model' => $e['model'] ?: '-']; }, report_eq_links($rid)); }
route('POST', 'reports/(\d+)/files/(\d+)/read', function ($rid, $fid) {
    $me = need('report.edit'); $r = report_get($rid); report_lock_check($r); $f = scan_file_get($rid, $fid);
    if ((int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [$r['customer_id']])) fail('이 고객은 "AI 사용 안 함"으로 설정되어 있어 스캔을 AI 로 보낼 수 없습니다. 스캔을 보면서 ④ 육안 점검에 직접 넣어 주세요.');
    if (!conf('anthropic_key')) fail('AI 설정(API 키)이 없어 스캔을 읽을 수 없습니다. [시스템 설정]에서 넣거나, 스캔을 보면서 ④ 육안 점검에 직접 넣어 주세요.');
    @set_time_limit(150);
    try { $p = scan_read_ai(data_dir() . '/' . $f['stored_path'], $f['file_format'], scan_read_eqs($rid)); }
    catch (Exception $e) { audit('report.scan_read_fail', $r['report_no'], $f['filename'] . ' · ' . mb_substr($e->getMessage(), 0, 150)); fail('스캔을 읽지 못했습니다: ' . $e->getMessage() . ' 스캔을 보면서 직접 넣어 주세요.', 502); }
    $p['by'] = $me['full_name'] ?: $me['username'];
    upd('mrs_report_file', ['ai_read' => je($p)], $fid);
    audit('report.scan_read', $r['report_no'], $f['filename'] . ' · ' . $p['model'] . ' · 읽은 칸 ' . $p['read'] . '개 (스캔 그림 Claude 전송)');
    out(['proposal' => $p, 'equipments' => scan_read_eqs($rid), 'current' => jd($r['visual_inspection'], [])]);
});
route('GET', 'reports/(\d+)/files/(\d+)/read', function ($rid, $fid) {
    need('report.view'); $r = report_get($rid); $f = scan_file_get($rid, $fid); $p = jd($f['ai_read'] ?? '', null); if (!$p) fail('아직 읽은 내용이 없습니다.', 404);
    out(['proposal' => $p, 'equipments' => scan_read_eqs($rid), 'current' => jd($r['visual_inspection'], [])]);
});
/* 확인 후 반영: 엔지니어가 스캔과 대조해 확인한 값만 육안 점검에 넣습니다 (값이 있는 칸만 덮어씀). 메모는 고르면 최종 Comment 끝에 붙입니다 */
route('PUT', 'reports/(\d+)/files/(\d+)/read', function ($rid, $fid) use ($in) {
    $me = need('report.edit'); $r = report_get($rid); report_lock_check($r); $f = scan_file_get($rid, $fid);
    if (!b($in['confirmed'] ?? false)) fail('스캔과 대조해 확인했다는 체크가 필요합니다.');
    [$vis, $n] = scan_read_merge((array)jd($r['visual_inspection'], []), (array)($in['values'] ?? []), array_map('intval', array_column(report_eq_links($rid), 'id')));
    $d = ['visual_inspection' => je((object)$vis), 'updated_at' => now()];
    $memo = trim(s($in['memo'] ?? '', 2000)); if ($memo !== '' && b($in['memo_to_comment'] ?? false)) $d['final_comment'] = trim(trim((string)$r['final_comment']) . "\n" . $memo);
    upd('mrs_report', $d, $rid);
    $p = (array)jd($f['ai_read'] ?? '', []); $p['applied_at'] = now(); $p['applied_by'] = $me['full_name'] ?: $me['username']; $p['applied_n'] = $n; upd('mrs_report_file', ['ai_read' => je($p)], $fid);
    audit('report.scan_read_apply', $r['report_no'], $f['filename'] . " · 육안 점검 {$n}칸 반영" . (isset($d['final_comment']) ? ' · 메모를 최종 Comment 에 붙임' : ''));
    out(report_detail($rid) + ['applied' => $n]);
});
/* 보고서 번호로 찾기 (스캔본 QR·파일 이름) */
route('GET', 'reports/by-no/([A-Za-z0-9\-]+)', function ($no) {
    need('report.view'); $base = preg_replace('/-R\d+$/', '', $no); $r = one("SELECT id FROM mrs_report WHERE report_no=?", [$base]);
    if (!$r) fail("보고서 번호 $no 를 찾을 수 없습니다.", 404); out(report_brief(report_get($r['id'])));
});
/* 점검표에 넣을 장비별 로그 내용 (보고서가 없을 때): 장비마다 아직 보고서에 안 쓴 '이번 점검' 로그 중 가장 최근 것(같은 때 올린 상대 컨트롤러 로그 포함)을 분석. 로그가 없으면 내용 없음 */
/* 점검표에 쓸 장비별 로그. $pick[장비] = 출력 창에서 고른 로그(빈 배열 = 로그 없이), $def[장비] = 기본 로그(보고서에서 열면 그 보고서에 쓴 로그).
   둘 다 없으면 그 장비의 '이번 점검' 로그 중 수집일이 가장 최근인 것(같은 시각에 수집한 파일은 함께) */
function sheet_eq_ctx($eqs, $pick = [], $def = []) {
    $out = [];
    foreach (array_values($eqs) as $i => $eq) {
        $eid = (int)$eq['id'];
        if (isset($pick[$eid]) || isset($def[$eid])) {
            $ids = array_map('intval', $pick[$eid] ?? $def[$eid]); // 그 장비의 분석용 로그만 (다른 장비 로그·기타 파일은 빠짐)
            $mine = $ids ? all("SELECT id, equipment_id, collected_at, collected_src, parsed FROM mrs_log_file WHERE equipment_id=? AND kind IS NULL AND id IN (" . implode(',', $ids) . ") ORDER BY collected_at, id", [$eid]) : [];
            $lg = null;
        } else {
        $lg = one("SELECT id, equipment_id, collected_at, collected_src, parsed FROM mrs_log_file WHERE equipment_id=? AND kind IS NULL AND used_report_id IS NULL ORDER BY collected_at DESC, id DESC LIMIT 1", [$eq['id']]);
        $mine = $lg ? array_merge([$lg], all("SELECT id, equipment_id, collected_at, collected_src, parsed FROM mrs_log_file WHERE equipment_id=? AND collected_at=? AND id<>? AND kind IS NULL AND used_report_id IS NULL ORDER BY id", [$eq['id'], $lg['collected_at'], $lg['id']])) : [];
        }
        $known = array_map(function ($l) { return substr((string)$l['collected_at'], 0, 10); }, array_filter($mine, function ($l) { return ($l['collected_src'] ?? '') !== ''; })); // 수집일을 아는 로그만 (모르면 빈칸)
        $parsed = filter_volumes(merge_parsed(array_map('log_parsed', $mine)), (string)($eq['exclude_vols'] ?? ''));
        $a = analyze(['model' => $eq['model'], 'ignore' => ignore_rules_for($eq['id'])], $parsed, log_extra_findings($parsed, 'special'));
        $a['parts'] = parts_enrich($parsed); $a['findings'] = parts_for_findings($a['findings'], $parsed, $a['parts']['disks']);
        $out[] = ['id' => (int)$eq['id'], 'seq' => $i + 1, 'name' => $eq['name'], 'vendor' => $eq['vendor'] ?: '', 'model' => $eq['model'] ?: '-', 'serial' => (((array)($parsed['system'] ?? []))['serial'] ?? '') ?: ($eq['serial'] ?: '-'),
            'os_version' => log_os($parsed), 'disk_layout' => $parsed['disk_layout'] ?? null, 'parts' => $a['parts'], 'has_log' => (bool)$mine, 'parsed' => $parsed, 'analysis' => $a,
            'log_at' => $known ? max($known) : '', 'log_ids' => array_map(function ($l) { return (int)$l['id']; }, $mine), 'cmd_checks' => cmd_checks_ignored(cmd_check_rows($parsed, 'special'), $parsed, $a), 'util' => $parsed['util'] ?? null];
    }
    return $out;
}
/* 현장 점검표 (인쇄용 PDF): 보고서 장비 기준 / 고객 장비 기준.
   포함 항목: inc=켠 항목(쉼표) 를 주면 그대로, 없으면 고객의 점검표 기본 구성. save=1 이면 고른 구성을 고객 기본으로 저장 */
/* 현장용 출력에 진단 의견을 넣어도 되는가: 출력 창에서 켰고(diag=1), 빈 양식이 아니고, 엔지니어가 진단 의견을 검토·확정했을 때만.
   검토 전의 AI 조언 원문은 어떤 경우에도 현장용 종이에 넣지 않습니다 */
function sheet_diag_ok($r, $blank) { return (bool)g('diag') && !$blank && (int)($r['diagnosis_reviewed'] ?? 0) === 1 && trim((string)($r['diagnosis'] ?? '')) !== ''; }
function sheet_send($cust, $eqs, $no, $qr, $qrKind, $typeLabel, $engId, $date = '', $ctxEqs = null, $hist = null, $rep = null, $baseSel = null) {
    $vd = vendor_resolve($cust, $rep); brand_set($vd); $co = company_for($vd); // 제출 회사: 보고서에서 고른 회사 > 고객 기본 > 자사
    $eng = eng_for_vendor(engineer_of(['engineer_id' => $engId]), $vd); $sc = sign_contacts($cust['id']); $ops = $sc['ops'][0] ?? null;
    if (!$ops) foreach (all("SELECT name, position FROM mrs_customer_contact WHERE customer_id=? ORDER BY is_primary DESC, id LIMIT 1", [$cust['id']]) as $c) $ops = $c;
    if (!$eqs) fail('점검표에 넣을 장비가 없습니다.');
    $ce = $ctxEqs ?? sheet_eq_ctx($eqs, sheet_pick_parse(g('logs')));
    $blank = (bool)g('blank'); // 빈 양식: 로그 값 없이 손으로 적는 칸만. 로그가 없어도 모든 항목을 고를 수 있음
    $avail = $blank ? null : inc_avail($ce, (bool)$eng['sign']); $modes = inc_modes($ce); if ($blank && !$modes) $modes = ['cdot', '7mode'];
    $items = inc_resolve('sheet', ['PM'], count($eqs), $baseSel ?? inc_customer_sel($cust, 'sheet'), null, $avail, $modes); // 점검 건에서 열면 그 점검 건의 포함 항목(양식)이 바탕
    if (isset($_GET['inc'])) { // 출력 창에서 고른 항목
        $sel = inc_sel_from_input(['on' => array_filter(explode(',', (string)g('inc')), 'strlen')], $items);
        if (!$blank && g('save') && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'cross-site' && array_intersect(['report.edit', 'customer.edit'], me()['perms'])) inc_customer_save((int)$cust['id'], 'sheet', $sel);
        $items = inc_resolve('sheet', ['PM'], count($eqs), null, $sel, $avail, $modes);
    }
    if ($blank && !$eng['sign']) foreach ($items as &$it) { if ($it['key'] === 'eng_sign') $it['on'] = false; } unset($it);
    $m = inc_map($items); if (empty($m['eng_sign'])) $eng['sign'] = null;
    $ord = inc_order($items);
    foreach ($ce as &$e) $e['cmd_checks'] = inc_sort_cmds(array_values(array_filter((array)$e['cmd_checks'], function ($c) use ($m) { return !empty($m['cmd:' . $c['id']]); })), $ord); unset($e);
    $d = ['company' => $co['name'], 'customer' => ['name' => $cust['name'], 'address' => $cust['address'] ?: '', 'site' => $cust['site'] ?: ''], 'engineer' => $eng,
        'signer' => ['name' => $ops['name'] ?? '', 'position' => $ops['position'] ?? ''], 'no' => $no, 'qr' => $qr, 'qr_kind' => $qrKind, 'type_label' => $typeLabel, 'date' => $date,
        'equipments' => array_map(function ($e) { return ['name' => $e['name'], 'model' => $e['model'] ?: '', 'serial' => $e['serial'] ?: '', 'os' => $e['os_version'] ?: '', 'location' => $e['location'] ?: '']; }, $eqs),
        'inc' => $m, 'inc_order' => $ord, 'eq_ctx' => $ce, 'blank' => $blank, 'history' => !empty($m['history']) ? ($hist ?? history_table(($s0 = site_for_eqs((int)$cust['id'], array_column($eqs, 'id'), false)) ? $s0['id'] : 0, $date ?: today())) : null];
    if ($rep && sheet_diag_ok($rep, $blank)) $d['diagnosis'] = trim((string)$rep['diagnosis']); // 출력 창에서 [진단 의견 넣기]를 켰고, 엔지니어가 검토·확정한 의견일 때만
    { // 고른 명령어(순서대로): 빈 양식, 그리고 로그 포함일 때 로그를 고르지 않은 장비의 빈칸 표에 씁니다
        $cm = array_values(array_filter($items, function ($it) { return $it['cmd'] && $it['on']; })); $l = [];
        foreach ($cm as $i => $it) $l[] = [$it['no'] ?: 9999, $i]; sort($l);
        $d['cmd_items'] = array_map(function ($x) use ($cm) { $it = $cm[$x[1]]; return ['group' => $it['tag'], 'point' => $it['label'], 'cmd' => $it['sub']]; }, $l);
    }
    if ($blank) $d['spec'] = blank_spec_clean(base64_decode(strtr((string)g('spec'), '-_', '+/')) ?: ''); // 빈 양식: 표별 칸 구성
    $tmp = tempnam(sys_get_temp_dir(), 'mrs'); build_pdf_sheet($d, $tmp);
    $name = safe_stem($cust['name'] . ($blank ? '_현장점검표_빈양식_' : '_현장점검표_') . date('Ymd')) . '.pdf';
    register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
    send_file($tmp, $name, 'application/pdf', (bool)g('view'));
}
route('GET', 'reports/(\d+)/sheet', function ($id) {
    need('report.view'); $r = report_get($id); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    $type = ['regular' => '정기점검', 'special' => '특별점검', 'workplan' => '작업'][$r['report_type']] ?? '';
    $ctx = build_context($r);
    // 현장용 출력 기록: 이 점검 건을 현장용으로 뽑은 때·방식·횟수 (점검 건 화면과 목록에 '현장 출력함'으로 보임)
    if (!report_locked($r)) { // 최종 확정·서명한 보고서는 열람용 출력만: 기록도 상태도 바꾸지 않음
        q("UPDATE mrs_report SET field_out_at=?, field_out_mode=?, field_out_n=COALESCE(field_out_n,0)+1, updated_at=updated_at WHERE id=?", [now(), g('blank') ? 'blank' : 'log', (int)$id]);
        audit('report.field_out', $r['report_no'], g('blank') ? '빈 양식' : '로그 값 포함');
    }
    sheet_send($c, report_eq_links($id), report_no_disp($r), qr_link(report_no_disp($r)), 'report', $type, $r['engineer_id'] ?: me()['id'], $r['inspection_date'] ?? '', report_sheet_ctx($r), history_for_report($r, $ctx), $r, sheet_sel_from_report(inc_report_items($r, $ctx)));
});
/* 보고서에서 여는 점검표의 장비별 로그: 기본은 그 보고서에 쓴 로그, 출력 창에서 고르면(logs=) 고른 로그. 보고서 자체는 바뀌지 않습니다 */
function report_sheet_ctx($r) {
    $def = []; $an = jd($r['analysis'], []);
    foreach (report_eq_links($r['id']) as $e) $def[(int)$e['id']] = array_map('intval', (array)($an[(string)$e['id']]['log_ids'] ?? []));
    return sheet_eq_ctx(report_eq_links($r['id']), sheet_pick_parse(g('logs')), $def);
}
function sheet_logs_out($ce) { return array_map(function ($e) { return ['id' => $e['id'], 'name' => $e['name'], 'log_at' => $e['log_at'], 'log_ids' => $e['log_ids'], 'has_log' => $e['has_log']]; }, $ce); }
/* 보고서 기준 점검표의 고를 수 있는 항목 (출력 창) */
route('GET', 'reports/(\d+)/sheet-include', function ($id) {
    need('report.view'); $r = report_get($id); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    $ce = report_sheet_ctx($r); $sign = (bool)engineer_of($r)['sign'];
    $bl = (bool)g('blank'); $modes = inc_modes($ce); if ($bl && !$modes) $modes = ['cdot', '7mode'];
    $base = sheet_sel_from_report(inc_report_items($r, build_context($r))); // 이 점검 건의 포함 항목(표준·고객 표준 양식)이 현장용 출력의 바탕
    out(['type' => 'sheet', 'items' => inc_resolve('sheet', ['PM'], count($ce), $base, null, $bl ? null : inc_avail($ce, $sign), $modes),
        'customer_default' => false, 'logs' => sheet_logs_out($ce), 'std_form' => !empty($r['std_form_id']) ? ['id' => (int)$r['std_form_id'], 'name' => (string)$r['std_form_name']] : null]);
});
/* 고객 전용 양식으로 현장용 출력 (PDF): 로그 값 포함 = 이 점검 건의 로그 분석 값이 들어간 양식, 빈 양식 = 고객·장비 등록 정보만 넣고 로그에서 온 값·진단·육안 점검은 빈칸.
   진단 의견·최종 Comment·서명은 현장용에서 비워 둡니다 */
route('GET', 'reports/(\d+)/form-sheet', function ($id) {
    need('report.view'); $r = report_get($id); $spec = report_form_spec($r); if (!$spec) fail('이 점검 건에는 고객 전용 양식이 없습니다.');
    $blank = (bool)g('blank'); $ctx = build_context($r); $keepDiag = sheet_diag_ok($r, $blank); // 검토·확정한 진단 의견만, 켰을 때만 남김
    foreach (['diagnosis', 'final_comment', 'ai_advice'] as $k) if (isset($ctx[$k]) && !($keepDiag && $k === 'diagnosis')) $ctx[$k] = '';
    if (isset($ctx['report'])) foreach (['diagnosis', 'final_comment'] as $k) if (isset($ctx['report'][$k]) && !($keepDiag && $k === 'diagnosis')) $ctx['report'][$k] = '';
    if ($blank) { $ctx['report']['overall_status'] = ''; $ctx['report']['overall_label'] = ''; } // 빈 양식: 판정도 비움
    $ctx['field_out'] = true; $ctx['field_blank'] = $blank;
    foreach ($ctx['equipments'] as &$e) {
        $e['visual'] = [];
        if ($blank) { $p0 = merge_parsed([]); $e['parsed'] = $p0; $e['analysis'] = ['status' => '', 'status_label' => '', 'score' => '', 'findings' => []] + analyze(['model' => $e['model'], 'ignore' => []], $p0, []);
            $e['analysis']['status_label'] = ''; $e['analysis']['score'] = ''; $e['analysis']['findings'] = []; $e['os_version'] = ''; $e['disk_info'] = ''; $e['disk_layout'] = null; $e['cmd_checks'] = []; $e['util'] = null; $e['has_log'] = false; }
    } unset($e);
    $tmp = tempnam(sys_get_temp_dir(), 'mrs'); fb_build_pdf($spec, $ctx, $tmp);
    if (!report_locked($r)) {
        q("UPDATE mrs_report SET field_out_at=?, field_out_mode=?, field_out_n=COALESCE(field_out_n,0)+1, updated_at=updated_at WHERE id=?", [now(), $blank ? 'blank' : 'log', (int)$id]);
        audit('report.field_out', $r['report_no'], '고객 전용 양식 · ' . ($blank ? '빈 양식' : '로그 값 포함'));
    }
    register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
    send_file($tmp, safe_stem(val("SELECT name FROM mrs_customer WHERE id=?", [$r['customer_id']]) . '_현장용_' . ($blank ? '빈양식_' : '') . mb_substr(safe_stem($spec['title'] ?? '고객양식'), 0, 24) . '_' . date('Ymd')) . '.pdf', 'application/pdf', (bool)g('view'));
});
/* 빈 양식 구성 저장·불러오기: 이 고객용 또는 공용(모든 고객). 같은 이름으로 저장하면 덮어씁니다 */
route('GET', 'customers/(\d+)/sheet-presets', function ($cid) {
    need('customer.view'); if (!one("SELECT id FROM mrs_customer WHERE id=?", [$cid])) fail('고객을 찾을 수 없습니다.', 404);
    $dt = []; foreach (BLANK_TABLES as $k => [$t, $cols, $rows]) $dt[$k] = ['title' => $t, 'cols' => $cols, 'rows' => $rows];
    out(['presets' => sheet_presets($cid), 'defaults' => $dt, 'limits' => ['cols' => BLANK_MAX_COLS, 'rows' => BLANK_MAX_ROWS, 'extra' => BLANK_MAX_EXTRA]]);
});
route('POST', 'customers/(\d+)/sheet-presets', function ($cid) use ($in) {
    $me = need('report.edit'); $c = one("SELECT name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $name = s($in['name'] ?? '', 100); if ($name === '') fail('저장할 이름을 넣어 주세요.');
    $shared = b($in['shared'] ?? false); $spec = json_encode(sheet_preset_clean($in['spec'] ?? []), JSON_UNESCAPED_UNICODE);
    $old = $shared ? one("SELECT id FROM mrs_sheet_preset WHERE customer_id IS NULL AND name=?", [$name]) : one("SELECT id FROM mrs_sheet_preset WHERE customer_id=? AND name=?", [(int)$cid, $name]);
    if ($old) { q("UPDATE mrs_sheet_preset SET spec=?, updated_by=?, updated_at=? WHERE id=?", [$spec, $me['id'], now(), $old['id']]); $id = (int)$old['id']; }
    else $id = (int)ins('mrs_sheet_preset', ['customer_id' => $shared ? null : (int)$cid, 'name' => $name, 'spec' => $spec, 'created_by' => $me['id'], 'created_at' => now(), 'updated_by' => $me['id'], 'updated_at' => now()]);
    audit('sheet.preset_save', $shared ? '공용' : $c['name'], $name . ($old ? ' (덮어씀)' : ''));
    out(['id' => $id, 'replaced' => (bool)$old, 'presets' => sheet_presets($cid)]);
});
route('DELETE', 'customers/(\d+)/sheet-presets/(\d+)', function ($cid, $pid) {
    need('report.edit'); $p = one("SELECT * FROM mrs_sheet_preset WHERE id=? AND (customer_id=? OR customer_id IS NULL)", [$pid, (int)$cid]); if (!$p) fail('저장한 구성을 찾을 수 없습니다.', 404);
    q("DELETE FROM mrs_sheet_preset WHERE id=?", [$pid]); audit('sheet.preset_delete', $p['customer_id'] === null ? '공용' : (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid]), $p['name']);
    out(['presets' => sheet_presets($cid)]);
});
route('GET', 'customers/(\d+)/sheet', function ($cid) {
    $me = need('customer.view'); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $ids = array_filter(array_map('intval', explode(',', (string)g('eq'))));
    $eqs = all("SELECT * FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL AND maint_off_at IS NULL" . ($ids ? ' AND id IN (' . implode(',', $ids) . ')' : '') . " ORDER BY id", [$cid]);
    $type = ['regular' => '정기점검', 'special' => '특별점검', 'workplan' => '작업'][g('type')] ?? '정기점검';
    $code = 'MRS-SHEET-C' . (int)$cid . '-' . date('Ymd');
    $main = cust_assign($cid)[0];
    sheet_send($c, $eqs, $code, qr_link($code), 'customer', $type, $main['id'] ?? $me['id']);
});

/* ----- 고객 서명 페이지 (로그인 없음, sign.php → public/...) ----- */
function public_sign_load() {
    [$q, $err] = sign_find((string)($_GET['t'] ?? '')); if (!$q) { usleep(300000); return [null, null, $err]; }
    $r = one("SELECT * FROM mrs_report WHERE id=?", [$q['report_id']]); if (!$r) return [null, null, '보고서를 찾을 수 없습니다.'];
    return [$q, $r, ''];
}
route('GET', 'public/sign', function () {
    [$q, $r, $err] = public_sign_load();
    if ($q && !$q['opened_at'] && sign_req_state($q) === 'open') { upd('mrs_sign_request', ['opened_at' => now()], $q['id']); $q['opened_at'] = now(); }
    sign_page($q, $r, $err, (string)($_GET['t'] ?? ''));
});
route('GET', 'public/sign/file', function () {
    [$q, $r, $err] = public_sign_load(); if (!$q) fail($err, 404);
    $st = sign_req_state($q); $kind = g('kind') === 'signed' ? 'signed' : 'doc';
    if ($kind === 'signed') { // 서명본: 서명 뒤 30일까지 내려받기
        if ($st !== 'signed' || strtotime($q['signed_at']) < time() - 30 * 86400) fail('서명본 내려받기 기간이 지났습니다. 담당 엔지니어에게 요청해 주세요.', 410);
        $f = $q['signed_file_id'] ? one("SELECT * FROM mrs_report_file WHERE id=?", [$q['signed_file_id']]) : null;
    } else {
        if ($st !== 'open' && $st !== 'signed') fail('이 링크로는 더 이상 보고서를 볼 수 없습니다.', 410);
        $f = $q['doc_file_id'] ? one("SELECT * FROM mrs_report_file WHERE id=?", [$q['doc_file_id']]) : null;
    }
    if (!$f) fail('파일이 없습니다.', 404);
    send_file(data_dir() . '/' . $f['stored_path'], $f['filename'], 'application/pdf', !g('dl'));
});
route('POST', 'public/sign', function () use ($in) {
    [$q, $r, $err] = public_sign_load(); if (!$q) fail($err, 404);
    [$q2, $file, $mail] = sign_complete($q, $in);
    out(['ok' => true, 'signed_at' => substr($q2['signed_at'], 0, 16), 'name' => $q2['signed_name'], 'file' => (bool)$file, 'mail' => $mail[0]]);
});

route('DELETE', 'reports/(\d+)', function ($id) {
    $me = need('report.delete'); $r = report_get($id);
    if (report_locked($r) && !is_admin_u($me)) fail('최종 확정·발송·서명한 보고서는 관리자만 삭제할 수 있습니다.', 403);
    foreach (all("SELECT * FROM mrs_report_file WHERE report_id=? AND kind='sheet'", [$id]) as $sf) rscan_detach($sf, $r); // 현장 점검표 스캔은 점검 기록이라 고객에 남깁니다 (종이 서명본은 보고서와 함께 지움)
    rrmdir(data_dir() . '/reports/' . preg_replace('/[^A-Za-z0-9\-]/', '', $r['report_no']));
    foreach (all("SELECT sign_image FROM mrs_sign_request WHERE report_id=? AND sign_image IS NOT NULL", [$id]) as $x) if (preg_match('#^signs/c_[\w.\-]+$#', $x['sign_image'])) @unlink(data_dir() . '/' . $x['sign_image']);
    foreach (['mrs_report_file', 'mrs_report_equipment', 'mrs_report_log', 'mrs_report_log_used', 'mrs_mail_log', 'mrs_sign_request', 'mrs_report_revision'] as $t) q("DELETE FROM $t WHERE report_id=?", [$id]);
    foreach (['mrs_log_file', 'mrs_perf_archive'] as $t) q("UPDATE $t SET used_report_id=0 WHERE used_report_id=?", [$id]); // 이 보고서로 초기화한 로그는 지난 점검으로 남김
    q("DELETE FROM mrs_inspect_history WHERE report_id=? AND src='wait'", [$id]); // 확정 전에 적어 둔 '이번 점검' 메모는 보고서와 함께 지움
    q("UPDATE mrs_inspect_history SET report_id=NULL, src='manual' WHERE report_id=?", [$id]); // 점검 이력은 남김 (직접 입력 줄로 바뀌어 고치거나 지울 수 있음)
    q("DELETE FROM mrs_report WHERE id=?", [$id]); if (function_exists('inc_on_report_delete')) inc_on_report_delete($r, $me); // 함께 생긴 점검 분류 지원 건 정리 (v37)
    audit('report.delete', $r['report_no'], $r['title']); out(['ok' => true]);
});
