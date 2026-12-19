<?php
/* 화면 회귀 시험(ui_tests.js)이 쓰는 시험 사이트: 임시 폴더에 MRS 를 새로 깔고 기본 자료를 넣은 뒤 주소를 한 줄(JSON)로 알려 줍니다.
   표준 입력이 닫히면(=ui_tests.js 가 끝나면) 서버를 끄고 임시 폴더를 지웁니다. 운영 서버·운영 DB 는 건드리지 않습니다. */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/e2e_lib.php';
e2e_start(); login('admin');
$c = (int)post('customers', ['name' => '화면고객', 'address' => '서울 화면로 1', 'site' => '본사', 'inspect_cycle' => 3])[1]['id'];
post("customers/$c/contacts", ['name' => '운영담당', 'email' => 'ops@example.com', 'is_primary' => true, 'receive_reports' => true, 'sign_role' => 'ops']);
$e = (int)post("customers/$c/equipment", ['name' => 'UIA', 'vendor' => 'NetApp', 'model' => 'FAS2720'])[1]['id'];
upload("customers/$c/logs", ['equipment_id' => $e], 'UIA.txt', fx_log(['name' => 'UIA', 'date' => '', 'putty' => date('Y.m.d', time() - 86400) . ' 09:30:00', 'used' => 91]));
post("customers/$c/assign", ['kind' => 'main']);
$e2 = (int)post("customers/$c/equipment", ['name' => 'UIB', 'vendor' => 'NetApp', 'model' => 'AFF-A250'])[1]['id']; // 장비 여러 대 고르기 시험용 (로그 없음)
$w = post('worklog', ['customer_id' => $c, 'kind' => 'fault', 'body' => '디스크 장애 접수 (화면 시험)', 'work_at' => date('Y-m-d H:i', time() - 3600), 'equipment_id' => $e])[1];
$o = post('worklog', ['customer_id' => $c, 'kind' => 'work', 'body' => '화면 시험 미해결 건', 'work_at' => date('Y-m-d H:i', time() - 40 * 86400), 'equipment_id' => $e])[1]; // 40일 전에 접수해 아직 진행 중인 건
post('users', ['username' => 'eng1', 'full_name' => '김엔지', 'password' => E2E_PW, 'role' => 'engineer', 'email' => '', 'is_active' => true]); login('eng1');
post('incidents/' . (int)$o['incident_id'] . '/notes', ['body' => '엔지니어가 먼저 단 의견'], 'eng1')[0] === 200 or fwrite(STDERR, "의견 넣기 실패\n"); // 화면 시험은 admin 으로 보므로 admin 에게는 읽지 않은 의견
$ff = (int)(upload('forms', ['name' => '화면 원본 양식', 'customer_id' => $c, 'report_type' => 'regular'], 'form.pptx', fx_form_pptx(), 'admin', 'file')[1]['id'] ?? 0); // 원본 그대로 채우기 화면 시험용 (2026-12-11)
$fp = (int)(upload('forms', ['name' => '화면 PDF 양식', 'report_type' => 'special'], 'form.pdf', fx_form_pdf(), 'admin', 'file')[1]['id'] ?? 0); // PDF 양식 화면 시험용 (2026-12-11). 공용 양식으로 올림: 고객 전용이면 양식의 지난 이력이 그 고객 대장에 들어가 다른 화면 시험(이력 없는 고객)이 달라짐
// 로그 값으로 고객 양식 채우기 화면 시험용 (2026-12-11): 따로 고객을 두어 다른 화면 시험이 달라지지 않게 함
$cl = (int)post('customers', ['name' => '화면로그값고객', 'address' => '서울 로그로 2'])[1]['id']; $el = (int)post("customers/$cl/equipment", ['name' => 'UIL', 'vendor' => 'NetApp', 'model' => 'FAS2720'])[1]['id'];
upload("customers/$cl/logs", ['equipment_id' => $el], 'UIL.txt', fx_log(['name' => 'UIL', 'date' => '']) . fx_lv_log('UIL'));
$fl = (int)(upload('forms', ['name' => '화면 로그값 양식', 'customer_id' => $cl, 'report_type' => 'regular'], 'lv.pdf', fx_form_pdf_lv(), 'admin', 'file')[1]['id'] ?? 0); post("customers/$cl/forms", ['report_type' => 'regular', 'form_id' => $fl]);
$rl = (int)(post('reports', ['customer_id' => $cl, 'report_type' => 'regular', 'equipment_ids' => [$el]], 'admin')[1]['id'] ?? 0);
// ② 스캔·사진 양식 화면 시험용 (2026-12-11): 가짜 Claude 가 읽은 사진 양식. 다른 화면 시험이 달라지지 않게 키는 바로 지움
ai_on(); ai_reply(fx_vision_json()); $fv = (int)(upload('forms', ['name' => '화면 사진 양식', 'report_type' => 'special'], 'photo.png', fx_scan_png(), 'admin', 'file')[1]['id'] ?? 0); ai_off(); ai_none();
// 진단 항목 실제 내용 화면 시험용 (2026-12-15): 이벤트·헬스 알림이 든 로그를 가진 따로 고객
$cv = (int)post('customers', ['name' => '화면이벤트고객', 'address' => '서울 이벤트로 3'])[1]['id']; $ev = (int)post("customers/$cv/equipment", ['name' => 'UIE', 'vendor' => 'NetApp', 'model' => 'FAS2720'])[1]['id'];
$evl = "UIE::*> event log show\nTime                Node             Severity      Event\n------------------- ---------------- ------------- ---------------------------\n";
for ($i = 0; $i < 4; $i++) $evl .= "12/1$i/2026 09:00:00 UIE-0" . ($i % 2 + 1) . "           ERROR         wafl.vol.full: Insufficient space on volume data01@vserver:abc to perform operation.\n";
$evl .= "12/09/2026 01:00:00 UIE-01           ERROR         secd.dns.srv.lookup.failed: DNS SRV lookup failed\n12/14/2026 10:00:00 UIE-01           EMERGENCY     callhome.battery.low: Call home for BATTERY LOW.\n\n"
    . "UIE::*> system health alert show -instance\n                  Node: UIE-01\n               Monitor: node-connect\n              Alert ID: DualPathToDiskShelf_Alert\n     Alerting Resource: 50:05:0c:c1:02:00:aa:bb\n    Perceived Severity: Major\n        Probable Cause: Connection_establishment_error\n           Description: Disk shelf 2 does not have two paths to controller UIE-01.\n    Corrective Actions: 1. Connect disk shelf 2 via two paths.\n\n";
upload("customers/$cv/logs", ['equipment_id' => $ev], 'UIE.txt', fx_log(['name' => 'UIE', 'date' => '', 'used' => 91]) . str_replace("\n", "\r\n", $evl));
$rv = (int)(post('reports', ['customer_id' => $cv, 'report_type' => 'regular', 'equipment_ids' => [$ev]], 'admin')[1]['id'] ?? 0);
// 잘리거나 뒤섞인 로그 보정 화면 시험용 (2026-12-15): 따로 고객을 두어 다른 화면 시험이 달라지지 않게 함
require_once __DIR__ . '/fx_repair.php';
$cr = (int)post('customers', ['name' => '화면보정고객', 'address' => '서울 보정로 3'])[1]['id']; $er = (int)post("customers/$cr/equipment", ['name' => 'cl1', 'vendor' => 'NetApp', 'model' => 'AFF-A250'])[1]['id'];
$rl0 = upload("customers/$cr/logs", ['equipment_id' => $er], 'cl1_mixed.txt', str_replace("3 entries were displayed.\n\ncl1::> df -h", "cl1::> df -h", str_replace("aggr2_data   10.00TB   9.00TB   10% online       3 cl1-02           raid_dp,\n                                                                   normal\n", "aggr2_data   10.00TB   9.0", fx_repair_logs()['swap'])));
$rlog = (int)(get("customers/$cr/logs?equipment_id=$er")[1][0]['id'] ?? 0);
// QR 화면 시험용 (2026-12-19 "핸드폰 카메라로 qr을 찍으면 파일을 보거나 다운로드… 스캔을 해서 올리면 해당 고객 점검 했던 해당일시를 인지"): 서명 확인 고객의 확정 보고서 하나와
// 그 PDF 로 만든 '스캔' 파일들 — 그림(PNG, pdftoppm 으로 쪽을 그림처럼), 스캐너식 PDF(JPEG 한 장), Flate 회색 그림 PDF, MRS 가 만든 PDF 그대로
// 다른 화면 시험이 고객 목록 순서로 달라지지 않게, 시험 맨 끝에 ui_tests.js 가 'qr' 한 줄을 보내면 그때 만듭니다
function qr_fixture() {
    global $E2E;
    put('settings', ['values' => ['site_url' => $E2E['base']]]);
    $cq = (int)post('customers', ['name' => '화면QR고객', 'address' => '서울 큐알로 7', 'report_mode' => 'sign', 'sign_types' => []])[1]['id'];
    post("customers/$cq/contacts", ['name' => 'QR운영', 'email' => 'q-ops@example.com', 'sign_role' => 'ops', 'receive_reports' => true]); post("customers/$cq/assign", ['kind' => 'main']);
    $eq = (int)post("customers/$cq/equipment", ['name' => 'UIQ', 'vendor' => 'NetApp', 'model' => 'FAS2720'])[1]['id'];
    upload("customers/$cq/logs", ['equipment_id' => $eq], 'UIQ.txt', fx_log(['name' => 'UIQ', 'serials' => ['Q0000000011', 'Q0000000012'], 'date' => 'Mon Nov 23 10:00:00 2026']));
    $rq = (int)post('reports', ['customer_id' => $cq, 'report_type' => 'regular', 'equipment_ids' => [$eq], 'sign_required' => true])[1]['id'];
    post("reports/$rq/ai-advice", []); $xq = get("reports/$rq")[1]; put("reports/$rq/diagnosis", ['diagnosis' => $xq['ai_advice'] ?? '점검 결과 이상 없음', 'reviewed' => true]); post("reports/$rq/generate", []);
    $vq = []; foreach (['hdd', 'psu', 'controller', 'syslog', 'sfp', 'logical', 'battery', 'volume', 'cache', 'partner_fw', 'fan', 'cable'] as $k) $vq[$eq][$k] = '정상';
    put("reports/$rq/finalize", ['visual_inspection' => $vq, 'final_comment' => '화면 QR 시험']);
    $xq = get("reports/$rq")[1]; $qf = []; $qd = $E2E['dir'] . '/qrfx'; @mkdir($qd);
    $pq = array_values(array_filter($xq['files'] ?? [], function ($f) { return $f['format'] === 'pdf'; }))[0] ?? null;
    if ($pq) {
        $pdfb = (string)call('GET', "reports/$rq/files/{$pq['id']}")[1]; file_put_contents($qf['digital'] = "$qd/MRS보고서.pdf", $pdfb);
        exec('pdftoppm -r 110 -png ' . escapeshellarg($qf['digital']) . ' ' . escapeshellarg("$qd/pg") . ' 2>&1'); $pngs = glob("$qd/pg*.png"); sort($pngs);
        if ($pngs && function_exists('imagecreatefrompng')) {
            copy(end($pngs), $qf['png'] = "$qd/서명본사진.png"); // 서명란 QR 은 마지막 쪽
            $im = imagecreatefrompng($qf['png']); $qw = imagesx($im); $qh = imagesy($im); ob_start(); imagejpeg($im, null, 85); $jpg = ob_get_clean();
            $gray = ''; for ($qy = 0; $qy < $qh; $qy++) for ($qx = 0; $qx < $qw; $qx++) { $qc = imagecolorat($im, $qx, $qy); $gray .= chr((int)((($qc >> 16) & 255) * 0.3 + (($qc >> 8) & 255) * 0.59 + ($qc & 255) * 0.11)); }
            $mk = function ($img) use ($qw, $qh) { // 쪽 하나에 그림 한 장인 스캐너식 PDF (글자·MRS 표시 없음)
                $o = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>", "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Im1 4 0 R >> >> /Contents 5 0 R >>",
                    $img, "<< /Length 30 >>\nstream\nq 595 0 0 842 0 0 cm /Im1 Do Q\nendstream"]; $b = "%PDF-1.4\n"; $x = [];
                foreach ($o as $i => $v) { $x[] = strlen($b); $b .= ($i + 1) . " 0 obj\n$v\nendobj\n"; }
                $xr = strlen($b); $b .= "xref\n0 6\n0000000000 65535 f \n"; foreach ($x as $v) $b .= sprintf("%010d 00000 n \n", $v); return $b . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xr\n%%EOF\n"; };
            file_put_contents($qf['jpgpdf'] = "$qd/스캐너_JPEG.pdf", $mk("<< /Type /XObject /Subtype /Image /Width $qw /Height $qh /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpg) . " >>\nstream\n$jpg\nendstream"));
            $z = gzcompress($gray, 6); file_put_contents($qf['flatepdf'] = "$qd/스캐너_흑백Flate.pdf", $mk("<< /Type /XObject /Subtype /Image /Width $qw /Height $qh /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length " . strlen($z) . " >>\nstream\n$z\nendstream"));
        }
    }
    file_put_contents($qf['blank'] = "$qd/QR없는사진.png", fx_png(300, 200));
    return ['customer' => $cq, 'report' => $rq, 'no' => $xq['report_no'] ?? '', 'date' => $xq['inspection_date'] ?? '', 'files' => $qf];
}
echo json_encode(['base' => $E2E['base'], 'repaircust' => $cr, 'repairlog' => $rlog, 'evreport' => $rv, 'visionform' => $fv, 'lvreport' => $rl, 'customer' => $c, 'equipment' => $e, 'equipment2' => $e2, 'incident' => (int)$w['incident_id'], 'overdue' => (int)$o['incident_id'], 'fillform' => $ff, 'pdfform' => $fp, 'pw' => E2E_PW]) . "\n"; flush();
while (!feof(STDIN)) { $l = fgets(STDIN); if ($l === false) { usleep(200000); continue; } if (trim($l) === 'qr') echo json_encode(qr_fixture(), JSON_UNESCAPED_UNICODE) . "\n"; }
