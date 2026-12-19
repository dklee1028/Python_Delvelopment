<?php
/* MRS API 길(route): QR 로 점검 건 찾기 (MRS 2.3.0)
   - GET  qr/{코드}       : 휴대폰 카메라로 QR 을 찍으면 열리는 화면(#/qr/{코드})이 부릅니다. 로그인·권한(보고서 보기)을 거친 사람에게만 파일 목록을 줍니다.
   - POST scan/identify   : 스캔(PDF·사진)을 올리기 전에 QR·PDF 안 표시·파일 이름으로 고객·점검 건·점검일을 찾아 확인 창에 보여 줍니다.
     QR 그림은 브라우저가 읽고(jsQR, 윈도우·휴대폰 모두) 읽은 글만 보냅니다. 서버는 그 코드가 실제 있는 점검 건인지와 권한·잠금 상태만 확인합니다.
     브라우저가 못 읽은 PDF 는 파일을 함께 보내면 서버가 MRS 가 넣어 둔 문서 정보(MRS-QR)를 찾아 봅니다.
   등록은 여기서 하지 않습니다. 확인 창에서 고른 뒤 원래 있던 길(종이 서명본 sign-paper · 현장 점검표 sheet-scan · 고객 스캔 scans)로 올려서
   잠긴 보고서 규칙(report_lock_check)·서명 규칙(sign_paper)·팀장 승인 규칙을 그대로 지킵니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

const QR_FILE_KIND = ['signed' => '고객 서명본', 'scan' => '고객 서명본 (종이 스캔)', 'sheet' => '현장 점검표 스캔', 'form' => '고객 전용 양식', 'custom' => '고객 전용 양식'];
function qr_perm($p) { $u = me(); return $u && in_array($p, $u['perms'], true); }
function qr_report_by_no($no) { $base = preg_replace('/-R\d+$/', '', strtoupper((string)$no)); return one("SELECT * FROM mrs_report WHERE report_no=?", [$base]); }
function qr_files($r) {
    return array_map(function ($f) { return ['id' => (int)$f['id'], 'kind' => (string)$f['kind'], 'kind_label' => QR_FILE_KIND[$f['kind']] ?? '보고서', 'format' => (string)$f['file_format'],
        'filename' => (string)$f['filename'], 'size' => (int)$f['size_bytes'], 'at' => (string)$f['created_at'], 'viewable' => in_array($f['file_format'], ['pdf', 'jpg', 'jpeg', 'png'], true)]; },
        all("SELECT id, kind, file_format, filename, size_bytes, created_at FROM mrs_report_file WHERE report_id=? ORDER BY id", [(int)$r['id']]));
}
/* 스캔을 이 점검 건에 어떻게 올릴 수 있는가: sign = 종이 서명본, sheet = 현장 점검표 스캔, cust = 고객 스캔 파일로만 보관.
   기본값은 종이 서명본(사용자 2026-12-19 "서명본"), 지금 상태에서 안 되면 되는 것 중 첫째 */
function qr_scan_options($r) {
    $o = [];
    $signOk = qr_perm('report.send') && in_array($r['status'], ['completed', 'sent'], true) && !sign_locked($r);
    $o[] = ['key' => 'sign', 'label' => '종이 서명본', 'ok' => $signOk, 'why' => $signOk ? (approval_needed($r) && !can_approve(me(), $r) ? '위험 판정 보고서라 팀장 승인 뒤에 올릴 수 있습니다.' : '')
        : (!qr_perm('report.send') ? '보고서 발송 권한이 없습니다.' : (sign_locked($r) ? '이미 고객 서명을 받은 보고서입니다.' : '아직 최종 확정 전입니다. 서명본은 최종 확정한 뒤에 올립니다.'))];
    $sheetOk = qr_perm('report.edit') && !report_locked($r);
    $o[] = ['key' => 'sheet', 'label' => '현장 점검표 스캔', 'ok' => $sheetOk, 'why' => $sheetOk ? '' : (!qr_perm('report.edit') ? '보고서 작성 권한이 없습니다.' : '최종 확정한 보고서에는 붙일 수 없습니다 (정정본으로만).')];
    $o[] = ['key' => 'cust', 'label' => '고객 스캔 파일로만 보관', 'ok' => qr_perm('report.edit'), 'why' => qr_perm('report.edit') ? '' : '보고서 작성 권한이 없습니다.'];
    if ($o[0]['ok'] && $o[0]['why'] !== '') $o[0]['ok'] = false;
    $def = ''; foreach ($o as $x) if ($x['ok']) { $def = $x['key']; break; }
    return ['options' => $o, 'default' => $def];
}
function qr_report_out($r) {
    $b = report_brief($r);
    return ['id' => $b['id'], 'report_no' => $b['report_no'], 'title' => $b['title'], 'customer_id' => $b['customer_id'], 'customer_name' => $b['customer_name'], 'type_label' => $b['report_type_label'],
        'inspection_date' => $b['inspection_date'], 'status' => $b['status'], 'status_label' => $b['status_label'], 'sign_status' => (string)($r['sign_status'] ?? ''), 'sign_required' => (bool)(int)($r['sign_required'] ?? 0),
        'equipment_count' => $b['equipment_count']];
}
/* 코드 → 점검 건. 보고서 번호면 그 보고서, 고객 점검표면 그 고객의 같은 날 점검 건(없으면 가까운 날 5건까지 후보) */
function qr_err($soft, $m) { if ($soft) return ['error' => $m]; fail($m, 404); }
function qr_resolve($code, $soft = false) {
    $p = qr_code_parse($code); if (!$p) return qr_err($soft, 'MRS 가 만든 QR 이 아닙니다.');
    if ($p['kind'] === 'report') {
        $r = qr_report_by_no($p['no']); if (!$r) return qr_err($soft, "보고서 번호 {$p['no']} 를 찾을 수 없습니다.");
        $c = one("SELECT id, name, address FROM mrs_customer WHERE id=?", [$r['customer_id']]);
        return ['kind' => 'report', 'code' => $p['code'], 'customer' => ['id' => (int)$r['customer_id'], 'name' => $c['name'] ?? '', 'address' => $c['address'] ?? ''], 'date' => (string)$r['inspection_date'], 'report' => qr_report_out($r), 'reports' => [], 'row' => $r];
    }
    $c = one("SELECT id, name, address FROM mrs_customer WHERE id=?", [$p['cid']]); if (!$c) return qr_err($soft, 'QR 의 고객을 찾을 수 없습니다. (지워졌거나 다른 MRS 에서 만든 점검표)');
    $same = all("SELECT * FROM mrs_report WHERE customer_id=? AND inspection_date=? ORDER BY id DESC", [$c['id'], $p['date']]);
    $near = $same ? [] : array_slice(array_values(array_filter(all("SELECT * FROM mrs_report WHERE customer_id=? AND inspection_date IS NOT NULL AND inspection_date<>'' ORDER BY id DESC LIMIT 200", [$c['id']]),
        function ($r) use ($p) { return abs(strtotime((string)$r['inspection_date']) - strtotime($p['date'])) <= 31 * 86400; })), 0, 5);
    usort($near, function ($a, $b) use ($p) { return abs(strtotime($a['inspection_date']) - strtotime($p['date'])) <=> abs(strtotime($b['inspection_date']) - strtotime($p['date'])); });
    $one = count($same) === 1 ? $same[0] : null;
    return ['kind' => 'sheet', 'code' => $p['code'], 'customer' => ['id' => (int)$c['id'], 'name' => $c['name'], 'address' => $c['address'] ?: ''], 'date' => $p['date'],
        'report' => $one ? qr_report_out($one) : null, 'reports' => array_map('qr_report_out', $one ? [] : ($same ?: $near)), 'same_day' => (bool)$same, 'row' => $one];
}
/* 휴대폰 화면: 로그인한 사람(보고서 보기 권한)만 */
route('GET', 'qr/([A-Za-z0-9\-]{6,40})', function ($code) {
    need('report.view'); $x = qr_resolve($code); $r = $x['row']; unset($x['row']);
    if ($r) $x['files'] = qr_files($r);
    audit('qr.open', $x['report']['report_no'] ?? $x['code'], $x['customer']['name']);
    out($x);
});
/* 스캔 올리기 전 확인: qr = 브라우저가 읽은 QR 글, name = 파일 이름, file = (선택) 브라우저가 못 읽은 PDF */
route('POST', 'scan/identify', function () use ($in) {
    need('report.view'); $code = ''; $src = '';
    $qr = s($_POST['qr'] ?? ($in['qr'] ?? ''), 400); if ($qr !== '' && qr_code_parse($qr)) { $code = $qr; $src = 'qr'; }
    if ($code === '' && ($f = upload_list('file')[0] ?? null) && ($f['error'] ?? 1) === UPLOAD_ERR_OK && $f['size'] <= 30 * 1048576) {
        $raw = (string)file_get_contents($f['tmp_name']); if (strncmp($raw, '%PDF', 4) === 0 && ($m = qr_from_pdf_bytes($raw)) !== '' && qr_code_parse($m)) { $code = $m; $src = 'pdf'; }
    }
    $nm = s($_POST['name'] ?? ($in['name'] ?? ''), 300); if ($code === '' && qr_code_parse($nm)) { $code = $nm; $src = 'name'; }
    if ($code === '') out(['found' => false]);
    $x = qr_resolve(qr_code_parse($code)['code'], true); if (isset($x['error'])) out(['found' => false, 'code' => qr_code_parse($code)['code'], 'source' => $src, 'error' => $x['error']]);
    $r = $x['row']; unset($x['row']);
    if ($r) $x += qr_scan_options($r);
    else $x += ['options' => [['key' => 'cust', 'label' => '고객 스캔 파일로만 보관', 'ok' => qr_perm('report.edit'), 'why' => qr_perm('report.edit') ? '' : '보고서 작성 권한이 없습니다.']], 'default' => qr_perm('report.edit') ? 'cust' : ''];
    $x['report_opts'] = []; foreach ($x['reports'] as $c) { $rr = report_get($c['id']); $x['report_opts'][(string)$c['id']] = qr_scan_options($rr); }
    out(['found' => true, 'source' => $src] + $x);
});
