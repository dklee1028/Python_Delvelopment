<?php
/* 고객 서명 확인 (v23)
   - 고객 '보고 방식': mail(일반, 바로 메일) / sign(서명 확인 필요). sign 고객도 sign_types 에 고른 보고서 종류만 (비면 모든 종류)
   - 담당자 역할: ops = 운영담당자(서명하는 사람), maint = 유지보수 담당자(서명본을 최종으로 받는 사람)
   - 흐름: 최종 확정 → 서명대기(wait) → 운영담당자에게 1회용 서명 링크(+PDF) 메일 또는 현장 기기에서 바로 서명 → 서명본 PDF 생성·기록(시각·IP·이름·원본 해시)
           → 유지보수 담당자·운영담당자·담당 엔지니어에게 서명본 자동 발송 → 서명완료(done). 서명 후에는 수정 잠금 (정정본으로만)
   - 종이 서명 예비: PDF 서명란 옆 보고서번호 QR, 스캔본을 올리면 그 보고서의 서명본으로 보관 */

const SIGN_ROLES = ['' => '일반 담당자', 'ops' => '운영담당자 (서명)', 'maint' => '유지보수 담당자 (최종 보고 수신)'];
const SIGN_STATUS_KO = ['wait' => '서명 대기', 'done' => '서명 완료'];
const SIGN_METHOD_KO = ['web' => '메일 링크 전자서명', 'onsite' => '현장 전자서명', 'paper' => '종이 서명 (스캔본)'];

function sign_role($v) { $v = (string)$v; return isset(SIGN_ROLES[$v]) ? $v : ''; }
function report_mode($v) { return $v === 'sign' ? 'sign' : 'mail'; }
function sign_types_clean($v) { return array_values(array_intersect(is_array($v) ? $v : (array)jd((string)$v, []), array_keys(REPORT_TYPES))); }
/* 이 고객·보고서 종류가 서명을 받아야 하는지 (새 보고서의 기본값) */
function sign_needed_for($cust, $type) {
    if (report_mode($cust['report_mode'] ?? '') !== 'sign') return false;
    $t = sign_types_clean($cust['sign_types'] ?? ''); return !$t || in_array($type, $t, true);
}
function sign_days() { $d = (int)conf('sign_days'); return $d >= 1 && $d <= 60 ? $d : 7; }
/* 서명 링크에 쓰는 MRS 주소: 설정값이 있으면 그것, 없으면 지금 접속한 주소 */
function site_url() {
    $u = trim((string)conf('site_url'));
    if ($u !== '' && preg_match('#^https?://#i', $u)) return rtrim($u, '/') . '/';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return ($https ? 'https' : 'http') . '://' . $host . (defined('MRS_BASE') ? MRS_BASE : '/');
}
function sign_link($token) { return site_url() . 'sign.php?t=' . $token; }
function sign_contacts($cid) {
    $o = ['ops' => [], 'maint' => [], 'all' => []];
    foreach (all("SELECT * FROM mrs_customer_contact WHERE customer_id=? ORDER BY is_primary DESC, id", [$cid]) as $c) {
        $x = ['id' => (int)$c['id'], 'name' => $c['name'], 'position' => $c['position'] ?: '', 'email' => $c['email'] ?: '', 'role' => sign_role($c['sign_role'] ?? ''), 'receive' => (bool)(int)$c['receive_reports']];
        $o['all'][] = $x; if ($x['role'] && $x['email']) $o[$x['role']][] = $x;
    }
    return $o;
}
/* 서명본을 받을 사람: 유지보수 담당자 → 없으면 '보고서 수신' 담당자. 참조: 운영담당자(서명자, 고객 보관용) + 담당 엔지니어 */
function sign_recipients($r, $signerEmail = '') {
    $sc = sign_contacts($r['customer_id']); $to = array_column($sc['maint'], 'email');
    if (!$to) $to = array_values(array_filter(array_map(function ($c) { return $c['receive'] ? $c['email'] : ''; }, $sc['all'])));
    $cc = []; if ($signerEmail) $cc[] = $signerEmail;
    $eng = engineer_of($r); if ($eng['email']) $cc[] = $eng['email'];
    $to = array_values(array_unique(array_filter($to, function ($e) { return filter_var($e, FILTER_VALIDATE_EMAIL); })));
    $cc = array_values(array_diff(array_unique(array_filter($cc, function ($e) { return filter_var($e, FILTER_VALIDATE_EMAIL); })), $to));
    if (!$to && $cc) $to = [array_shift($cc)]; // 받는 사람이 아무도 없으면 서명자(또는 엔지니어)에게라도
    return [$to, $cc];
}
function sign_audit($action, $target, $detail, $who = '') {
    $u = function_exists('me') ? me() : null;
    ins('mrs_audit_log', ['at' => now(), 'user_id' => $u['id'] ?? null, 'user_name' => mb_substr($u ? ($u['full_name'] ?: $u['username']) : ($who !== '' ? '고객: ' . $who : '-'), 0, 110),
        'action' => $action, 'target' => mb_substr((string)$target, 0, 150), 'detail' => mb_substr((string)$detail, 0, 2000), 'ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
}
/* 지금 보고서의 표준 PDF (서명 요청에 붙이고, 해시로 원본을 기록) */
function sign_doc_file($rid) { return one("SELECT * FROM mrs_report_file WHERE report_id=? AND kind='standard' AND file_format='pdf' ORDER BY id DESC", [$rid]); }
/* 열려 있는 서명 요청을 닫음 (보고서 내용이 바뀌었거나 새 요청을 보낼 때) */
function sign_revoke_open($rid, $why) {
    q("UPDATE mrs_sign_request SET status='revoked', revoked_at=?, revoke_reason=? WHERE report_id=? AND status='open'", [now(), mb_substr($why, 0, 200), $rid]);
}
/* 서명 상태를 처음으로 (정정본·보고서 수정): 대기 중 요청은 닫고, 서명 필요 여부는 그대로 */
function sign_reset($r, $why) {
    sign_revoke_open((int)$r['id'], $why);
    upd('mrs_report', ['sign_status' => null, 'signed_at' => null, 'signed_name' => null, 'sign_method' => null], $r['id']);
}
function sign_locked($r) { return ($r['sign_status'] ?? '') === 'done'; }
/* 잠금: 최종 확정(completed)·발송(sent)·고객 서명 완료된 보고서는 읽기 전용입니다. 내용·양식·로그·스캔을 바꾸려면 정정본(사유, -R{n})으로만 엽니다.
   서명 받기·승인·메일 발송·로그 초기화처럼 확정 뒤에 하는 절차는 잠금과 상관없이 됩니다 */
function report_locked($r) { return in_array($r['status'] ?? '', ['completed', 'sent'], true) || sign_locked($r); }
function report_lock_check($r) {
    sign_lock_check($r);
    if (report_locked($r)) fail('최종 확정한 보고서는 고칠 수 없습니다. 고쳐야 하면 [정정본 만들기]로 사유를 적고 새 판을 여세요. (관리자·팀장)', 423);
}
function sign_lock_check($r) { if (sign_locked($r)) fail('고객 서명이 끝난 보고서는 고칠 수 없습니다. 고쳐야 하면 [정정본 만들기]로 새 판을 여세요. (관리자·팀장)', 423); }

/* 서명 요청 만들기: 1회용 토큰(돌려준 값은 한 번만 보임, DB 에는 해시만) */
function sign_request_create($r, $signer, $method, $me) {
    if (!in_array($r['status'], ['completed', 'sent'], true)) fail('최종 확정한 보고서만 서명을 받을 수 있습니다.');
    if (sign_locked($r)) fail('이미 서명을 받은 보고서입니다.');
    $doc = sign_doc_file($r['id']); if (!$doc || !is_file(data_dir() . '/' . $doc['stored_path'])) fail('서명받을 PDF 가 없습니다. 최종 확정을 다시 눌러 PDF 를 만든 뒤 시도하세요.');
    $name = s($signer['name'] ?? '', 100); $email = s($signer['email'] ?? '', 200);
    if ($name === '') fail('서명할 사람(운영담당자) 이름을 입력하세요.');
    if ($method === 'web' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('서명 링크를 받을 메일 주소가 올바르지 않습니다.');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('메일 주소 형식이 올바르지 않습니다.');
    sign_revoke_open((int)$r['id'], '새 서명 요청');
    $token = bin2hex(random_bytes(24)); $days = $method === 'onsite' ? 1 : sign_days();
    $id = ins('mrs_sign_request', ['report_id' => (int)$r['id'], 'revision' => (int)$r['revision'], 'token_hash' => hash('sha256', $token), 'method' => $method, 'status' => 'open',
        'signer_name' => $name, 'signer_email' => $email, 'signer_contact_id' => (int)($signer['contact_id'] ?? 0) ?: null, 'expires_at' => date('Y-m-d H:i:s', time() + $days * 86400),
        'doc_file_id' => (int)$doc['id'], 'doc_sha256' => hash_file('sha256', data_dir() . '/' . $doc['stored_path']), 'created_by' => $me['id'] ?? null, 'created_at' => now()]);
    upd('mrs_report', ['sign_required' => 1, 'sign_status' => 'wait'], $r['id']);
    return [one("SELECT * FROM mrs_sign_request WHERE id=?", [$id]), $token, $doc];
}
function mail_html_frame($title, $bodyHtml, $foot) {
    return "<div style=\"font-family:'Malgun Gothic','Apple SD Gothic Neo',sans-serif;font-size:14px;color:#1f2937;max-width:640px\"><div style='background:#0B2E4F;color:#fff;padding:16px 20px;font-size:18px;font-weight:700'>"
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "</div><div style='height:4px;background:#1969A5'></div><div style='padding:20px;line-height:1.7'>$bodyHtml</div>"
        . "<div style='padding:12px 20px;color:#6b7785;font-size:12px;border-top:1px solid #d5dee8'>$foot</div></div>";
}
/* 운영담당자에게 서명 요청 메일 (링크 + 지금 PDF 첨부) */
function sign_request_mail($r, $req, $token, $doc, $me, $message = '') {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $vd = report_vendor($r); $co = company_for($vd); $company = $co['name']; $link = sign_link($token); $eng0 = engineer_of($r); $eng = eng_for_vendor($eng0, $vd); $no = report_no_disp($r);
    $exp = substr($req['expires_at'], 0, 16); $subject = "[$company] 보고서 확인 및 서명 요청 - {$r['title']}";
    $msg = trim($message) !== '' ? trim($message) : "안녕하세요, {$req['signer_name']} 님.\n\n{$r['title']}를 첨부와 같이 보내 드립니다.\n아래 [보고서 확인 및 서명하기]를 눌러 내용을 확인하신 뒤 서명해 주시면, 서명이 들어간 최종 보고서가 담당자분들께 자동으로 발송됩니다.";
    $text = "$msg\n\n보고서 확인 및 서명하기: $link\n(링크 유효 기간: $exp 까지 · 한 번만 서명할 수 있습니다)\n\n보고서 번호: $no";
    $sig = implode(' | ', array_filter([trim($eng['name'] . ' ' . $eng['title']), $eng['phone'], $eng['email']]));
    $html = mail_html_frame($r['title'], nl2br($h($msg))
        . "<div style='margin:22px 0'><a href=\"" . $h($link) . "\" style='display:inline-block;background:#1969A5;color:#fff;text-decoration:none;font-weight:700;padding:13px 26px;border-radius:8px'>보고서 확인 및 서명하기</a></div>"
        . "<div style='font-size:12px;color:#6b7785'>링크 유효 기간: " . $h($exp) . " 까지 · 한 번만 서명할 수 있습니다.<br>버튼이 열리지 않으면 이 주소를 복사해 브라우저에 붙여 넣으세요:<br><span style='word-break:break-all'>" . $h($link) . "</span></div>",
        ($sig ? $h($sig) . '<br>' : '') . $h(implode(' · ', array_filter([$company, $co['address']]))) . '<br>보고서 번호: ' . $h($no) . ' · 첨부: ' . $h($doc['filename']));
    mail_reply_to($eng0['email'] ?: ($me['email'] ?? ''));
    $st = 'sent'; $err = '';
    try { mail_send([$req['signer_email']], [], $subject, $text, $html, [[$doc['filename'], data_dir() . '/' . $doc['stored_path']]]); }
    catch (Throwable $e) { $st = 'failed'; $err = $e->getMessage(); }
    mail_reply_to('');
    upd('mrs_sign_request', ['mail_status' => $st, 'mail_error' => $err ?: null], $req['id']);
    ins('mrs_mail_log', ['report_id' => (int)$r['id'], 'recipients' => je([$req['signer_email']]), 'cc' => '[]', 'subject' => mb_substr($subject, 0, 300), 'status' => $st, 'error' => $err, 'sent_by' => $me['id'] ?? null, 'created_at' => now()]);
    return [$st, $err];
}
/* 토큰으로 서명 요청 찾기 (없거나 닫혔으면 이유와 함께) */
function sign_find($token) {
    $token = (string)$token; if (!preg_match('/^[a-f0-9]{48}$/', $token)) return [null, '서명 링크 주소가 올바르지 않습니다. 메일의 링크를 다시 눌러 주세요.'];
    $q = one("SELECT * FROM mrs_sign_request WHERE token_hash=?", [hash('sha256', $token)]);
    if (!$q) return [null, '서명 링크를 찾을 수 없습니다. 메일의 링크를 다시 눌러 주세요.'];
    return [$q, ''];
}
function sign_req_state($q) {
    if ($q['status'] === 'signed') return 'signed';
    if ($q['status'] === 'revoked') return 'revoked';
    if ($q['expires_at'] < now()) return 'expired';
    return 'open';
}
/* 서명 이미지: data:image/png|jpeg;base64,... → 흰 바탕 JPG/PNG 로 저장 (PDF 에 넣기 쉬운 형식) */
function sign_store_image($dataUrl, $stem) {
    if (!preg_match('#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$#', (string)$dataUrl, $m)) fail('서명을 그려 주세요.');
    $bin = base64_decode($m[2], true); if ($bin === false || strlen($bin) < 200) fail('서명을 그려 주세요.');
    if (strlen($bin) > 2 * 1048576) fail('서명 이미지가 너무 큽니다.');
    $sz = @getimagesizefromstring($bin); if (!$sz || !in_array($sz[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true) || $sz[0] > 3000 || $sz[1] > 2000) fail('서명 이미지를 읽을 수 없습니다.');
    $dir = data_dir() . '/signs'; protect_dir($dir);
    $name = 'c_' . preg_replace('/[^A-Za-z0-9\-]/', '', $stem) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin))) { // 투명 부분은 흰색으로
        $bg = imagecreatetruecolor($sz[0], $sz[1]); imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255)); imagecopy($bg, $im, 0, 0, 0, 0, $sz[0], $sz[1]);
        imagejpeg($bg, "$dir/$name.jpg", 90); imagedestroy($im); imagedestroy($bg); return "signs/$name.jpg";
    }
    if ($sz[2] !== IMAGETYPE_JPEG) fail('이 서버에서는 서명을 JPG 로만 받을 수 있습니다.');
    file_put_contents("$dir/$name.jpg", $bin); return "signs/$name.jpg";
}
/* 서명본 PDF: 표준 보고서 PDF 에 고객 서명 그림 + 전자 서명 기록을 넣어 다시 만듭니다 */
function sign_build_pdf($r, $req) {
    $ctx = inc_apply(build_context($r), $r); $ctx['sign_qr'] = '';
    $ctx['customer_sign'] = ['name' => $req['signed_name'], 'title' => $req['signed_title'] ?: '', 'at' => substr($req['signed_at'], 0, 16), 'ip' => $req['sign_ip'], 'email' => $req['signer_email'] ?: '',
        'image' => $req['sign_image'] ? data_dir() . '/' . $req['sign_image'] : null, 'method' => SIGN_METHOD_KO[$req['method']] ?? '', 'doc_sha' => substr((string)$req['doc_sha256'], 0, 16)];
    $dir = report_dir($r['report_no']); $doc = $req['doc_file_id'] ? one("SELECT filename FROM mrs_report_file WHERE id=?", [$req['doc_file_id']]) : null;
    $stem = $doc ? preg_replace('/\.pdf$/i', '', $doc['filename']) : safe_stem(report_no_disp($r));
    $name = mb_substr($stem, 0, 120) . '_서명본.pdf';
    Pdf::$docQr = qr_link(report_no_disp($r)); try { build_pdf($ctx, "$dir/$name"); } finally { Pdf::$docQr = ''; } // 2.4.0: 서명본에도 휴대폰용 QR
    foreach (all("SELECT * FROM mrs_report_file WHERE report_id=? AND kind='signed'", [$r['id']]) as $f) { @unlink(data_dir() . '/' . $f['stored_path']); q("DELETE FROM mrs_report_file WHERE id=?", [$f['id']]); }
    $fid = ins('mrs_report_file', ['report_id' => (int)$r['id'], 'file_format' => 'pdf', 'kind' => 'signed', 'filename' => $name, 'stored_path' => 'reports/' . basename($dir) . "/$name", 'size_bytes' => filesize("$dir/$name"), 'created_at' => now()]);
    return one("SELECT * FROM mrs_report_file WHERE id=?", [$fid]);
}
/* 고객이 서명 페이지에서 [서명 완료]를 눌렀을 때 */
function sign_complete($q, $in) {
    $st = sign_req_state($q); if ($st !== 'open') fail($st === 'signed' ? '이미 서명한 보고서입니다.' : ($st === 'expired' ? '서명 링크 유효 기간이 지났습니다. 담당 엔지니어에게 다시 요청해 주세요.' : '이 서명 링크는 더 이상 쓸 수 없습니다. 담당 엔지니어에게 새 링크를 요청해 주세요.'), 410);
    $r = one("SELECT * FROM mrs_report WHERE id=?", [$q['report_id']]); if (!$r) fail('보고서를 찾을 수 없습니다.', 404);
    if (!in_array($r['status'], ['completed', 'sent'], true) || (int)$r['revision'] !== (int)$q['revision']) fail('보고서가 수정되어 이 링크는 더 이상 쓸 수 없습니다. 담당 엔지니어에게 새 링크를 요청해 주세요.', 410);
    if (!b($in['agree'] ?? false)) fail('보고서 내용을 확인했다는 항목에 체크해 주세요.');
    $name = s($in['name'] ?? '', 100); if (mb_strlen($name) < 2) fail('서명하시는 분의 이름을 입력해 주세요.');
    $img = sign_store_image($in['image'] ?? '', $r['report_no']);
    $ok = q("UPDATE mrs_sign_request SET status='signed', signed_at=?, signed_name=?, signed_title=?, sign_ip=?, sign_ua=?, sign_image=? WHERE id=? AND status='open'",
        [now(), $name, s($in['title'] ?? '', 100), mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300), $img, $q['id']])->rowCount();
    if (!$ok) fail('이미 서명한 보고서입니다.', 409); // 두 번 눌러도 한 번만
    $q = one("SELECT * FROM mrs_sign_request WHERE id=?", [$q['id']]);
    try { $file = sign_build_pdf($r, $q); }
    catch (Throwable $e) { error_log('MRS 서명본 PDF: ' . $e->getMessage()); $file = null; }
    if ($file) upd('mrs_sign_request', ['signed_file_id' => (int)$file['id'], 'signed_sha256' => hash_file('sha256', data_dir() . '/' . $file['stored_path'])], $q['id']);
    upd('mrs_report', ['sign_status' => 'done', 'signed_at' => $q['signed_at'], 'signed_name' => $name, 'sign_method' => $q['method'], 'updated_at' => now()], $r['id']);
    sign_audit('report.signed', report_no_disp($r), SIGN_METHOD_KO[$q['method']] . " · $name" . ($file ? '' : ' (서명본 PDF 생성 실패)'), $name);
    $mail = $file ? sign_deliver(one("SELECT * FROM mrs_report WHERE id=?", [$r['id']]), $file, $q, null) : ['failed', '서명본 PDF 를 만들지 못했습니다.'];
    return [one("SELECT * FROM mrs_sign_request WHERE id=?", [$q['id']]), $file, $mail];
}
/* 서명본 자동 발송: 유지보수 담당자(없으면 보고서 수신 담당자) + 참조 운영담당자·엔지니어 */
function sign_deliver($r, $file, $q, $me) {
    [$to, $cc] = sign_recipients($r, $q['signer_email'] ?? '');
    $vd = report_vendor($r); $co = company_for($vd); $company = $co['name']; $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $subject = "[$company] [서명 완료] {$r['title']}" . ($r['inspection_date'] ? " ({$r['inspection_date']})" : '');
    if (!$to) { $err = '서명본을 받을 메일 주소가 없습니다. 고객 정보에 유지보수 담당자 메일을 등록한 뒤 [서명본 보내기]를 누르세요.';
        ins('mrs_mail_log', ['report_id' => (int)$r['id'], 'recipients' => '[]', 'cc' => '[]', 'subject' => mb_substr($subject, 0, 300), 'status' => 'failed', 'error' => $err, 'sent_by' => $me['id'] ?? null, 'created_at' => now()]);
        upd('mrs_sign_request', ['mail_status' => 'failed', 'mail_error' => $err], $q['id']); return ['failed', $err]; }
    $eng0 = engineer_of($r); $eng = eng_for_vendor($eng0, $vd); $who = trim(($q['signed_name'] ?? '') . ' ' . ($q['signed_title'] ?? ''));
    $msg = "안녕하세요, {$company}입니다.\n\n{$r['title']}에 고객 확인 서명이 완료되어 서명본을 첨부와 같이 송부드립니다.\n\n서명자: $who\n서명 일시: " . substr((string)$q['signed_at'], 0, 16) . "\n서명 방식: " . (SIGN_METHOD_KO[$q['method']] ?? '') . "\n보고서 번호: " . report_no_disp($r) . "\n\n감사합니다.";
    $sig = implode(' | ', array_filter([trim($eng['name'] . ' ' . $eng['title']), $eng['phone'], $eng['email']]));
    $html = mail_html_frame($r['title'], nl2br($h($msg)), ($sig ? $h($sig) . '<br>' : '') . $h(implode(' · ', array_filter([$company, $co['address']]))) . '<br>첨부: ' . $h($file['filename']));
    mail_reply_to($eng0['email']); $st = 'sent'; $err = '';
    try { mail_send($to, $cc, $subject, $msg . ($sig ? "\n\n-- \n$sig" : ''), $html, [[$file['filename'], data_dir() . '/' . $file['stored_path']]]); upd('mrs_report', ['status' => 'sent', 'sent_at' => now()], $r['id']); }
    catch (Throwable $e) { $st = 'failed'; $err = $e->getMessage(); }
    mail_reply_to('');
    ins('mrs_mail_log', ['report_id' => (int)$r['id'], 'recipients' => je($to), 'cc' => je($cc), 'subject' => mb_substr($subject, 0, 300), 'status' => $st, 'error' => $err, 'sent_by' => $me['id'] ?? null, 'created_at' => now()]);
    upd('mrs_sign_request', ['mail_status' => $st, 'mail_error' => $err ?: null], $q['id']);
    return [$st, $err];
}
/* 종이 서명본(스캔·사진) 올리기 → 서명 완료로 기록 */
function sign_paper($r, $f, $in, $me) {
    if (!in_array($r['status'], ['completed', 'sent'], true)) fail('최종 확정한 보고서에만 서명본을 올릴 수 있습니다.');
    if (sign_locked($r)) fail('이미 서명을 받은 보고서입니다. 바꾸려면 정정본을 만드세요.');
    $name = s($in['signed_name'] ?? '', 100); if ($name === '') fail('종이에 서명한 분의 이름을 입력하세요.');
    $file = report_scan_store($r, $f, 'scan', '서명본(스캔)');
    $at = s($in['signed_date'] ?? '', 10); $at = preg_match('/^\d{4}-\d{2}-\d{2}$/', $at) ? "$at 00:00:00" : now();
    sign_revoke_open((int)$r['id'], '종이 서명본 등록');
    $doc = sign_doc_file($r['id']);
    $id = ins('mrs_sign_request', ['report_id' => (int)$r['id'], 'revision' => (int)$r['revision'], 'method' => 'paper', 'status' => 'signed', 'signer_name' => $name, 'signer_email' => s($in['signer_email'] ?? '', 200),
        'doc_file_id' => $doc ? (int)$doc['id'] : null, 'doc_sha256' => $doc && is_file(data_dir() . '/' . $doc['stored_path']) ? hash_file('sha256', data_dir() . '/' . $doc['stored_path']) : null,
        'created_by' => $me['id'], 'created_at' => now(), 'signed_at' => $at, 'signed_name' => $name, 'signed_title' => s($in['signed_title'] ?? '', 100),
        'signed_file_id' => (int)$file['id'], 'signed_sha256' => hash_file('sha256', data_dir() . '/' . $file['stored_path']), 'note' => '엔지니어가 스캔본 등록', 'sign_ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
    upd('mrs_report', ['sign_required' => 1, 'sign_status' => 'done', 'signed_at' => $at, 'signed_name' => $name, 'sign_method' => 'paper', 'updated_at' => now()], $r['id']);
    $q = one("SELECT * FROM mrs_sign_request WHERE id=?", [$id]);
    sign_audit('report.signed', report_no_disp($r), '종이 서명 스캔본 · ' . $name);
    $mail = b($in['send'] ?? true) ? sign_deliver(one("SELECT * FROM mrs_report WHERE id=?", [$r['id']]), $file, $q, $me) : ['skip', ''];
    return [$q, $file, $mail];
}
/* 스캔·사진 파일을 보고서 폴더에 보관 (kind: scan = 서명본, sheet = 현장 점검표) */
/* 올린 스캔 확인: PDF·JPG·PNG 만, 30MB 까지. 돌려주는 값: 확장자 */
function scan_check($f) {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) fail($f ? upload_err($f['error']) : '파일을 골라 주세요.');
    if ($f['size'] > 30 * 1048576) fail('스캔 파일은 30MB 까지 올릴 수 있습니다.');
    $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 8);
    $ext = strncmp($head, '%PDF', 4) === 0 ? 'pdf' : (strncmp($head, "\x89PNG", 4) === 0 ? 'png' : (strncmp($head, "\xFF\xD8", 2) === 0 ? 'jpg' : ''));
    if (!$ext) fail('PDF · JPG · PNG 파일만 올릴 수 있습니다.');
    return $ext;
}
/* 쪽수: 그림은 1쪽, PDF 는 쪽 개체를 셉니다(세지 못하면 0 = 모름) */
function scan_pages($path, $ext) {
    if ($ext !== 'pdf') return 1;
    $s = (string)@file_get_contents($path, false, null, 0, 40 * 1048576);
    return (int)preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $s);
}
function scan_move($f, $to) { return move_uploaded_file($f['tmp_name'], $to) || @rename($f['tmp_name'], $to) || @copy($f['tmp_name'], $to); }
/* ----- 고객에 붙여 둔 스캔 (보고서가 아직 없을 때) ----- */
function cscan_dir($cid) { $d = data_dir() . '/scans/c' . (int)$cid; if (!is_dir($d)) mkdir($d, 0755, true); protect_dir(data_dir() . '/scans'); return $d; }
function cscan_store($cid, $f, $note, $uid) {
    $ext = scan_check($f); $dir = cscan_dir($cid); $name = '현장점검표_스캔_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2)) . ".$ext";
    if (!scan_move($f, "$dir/$name")) fail('파일을 저장할 수 없습니다.', 500);
    return ins('mrs_customer_scan', ['customer_id' => (int)$cid, 'filename' => $name, 'stored_path' => 'scans/c' . (int)$cid . "/$name", 'file_format' => $ext, 'size_bytes' => filesize("$dir/$name"),
        'pages' => scan_pages("$dir/$name", $ext), 'note' => s($note, 300), 'uploaded_by' => $uid, 'created_at' => now()]);
}
/* 고객 스캔 → 보고서에 연결 (현장 점검표 스캔으로) */
function cscan_attach($sc, $r) {
    $dir = report_dir($r['report_no']); $n = (int)val("SELECT COUNT(*) FROM mrs_report_file WHERE report_id=? AND kind='sheet'", [$r['id']]) + 1;
    $name = safe_stem(report_no_disp($r) . '_현장점검표') . ($n > 1 ? "_$n" : '') . '.' . $sc['file_format']; while (is_file("$dir/$name")) $name = safe_stem(report_no_disp($r) . '_현장점검표') . '_' . (++$n) . '.' . $sc['file_format'];
    if (!@rename(data_dir() . '/' . $sc['stored_path'], "$dir/$name")) fail('파일을 옮길 수 없습니다.', 500);
    $fid = ins('mrs_report_file', ['report_id' => (int)$r['id'], 'file_format' => $sc['file_format'], 'kind' => 'sheet', 'filename' => $name, 'stored_path' => 'reports/' . basename($dir) . "/$name", 'size_bytes' => (int)$sc['size_bytes'],
        'created_at' => $sc['created_at'], 'uploaded_by' => $sc['uploaded_by'], 'pages' => (int)$sc['pages'], 'note' => (string)$sc['note']]);
    q("DELETE FROM mrs_customer_scan WHERE id=?", [$sc['id']]); return $fid;
}
/* 보고서의 현장 점검표 스캔 → 고객에 붙여 둠 (보고서에서 떼거나 보고서를 지울 때. 점검 기록이라 없애지 않습니다) */
function rscan_detach($f, $r) {
    $dir = cscan_dir($r['customer_id']); $name = $f['filename']; if (is_file("$dir/$name")) $name = pathinfo($name, PATHINFO_FILENAME) . '_' . bin2hex(random_bytes(2)) . '.' . $f['file_format'];
    if (!@rename(data_dir() . '/' . $f['stored_path'], "$dir/$name")) return null;
    $id = ins('mrs_customer_scan', ['customer_id' => (int)$r['customer_id'], 'filename' => $name, 'stored_path' => 'scans/c' . (int)$r['customer_id'] . "/$name", 'file_format' => $f['file_format'], 'size_bytes' => (int)$f['size_bytes'],
        'pages' => (int)($f['pages'] ?? 0), 'note' => (string)($f['note'] ?? ''), 'from_report' => report_no_disp($r), 'uploaded_by' => $f['uploaded_by'] ?? null, 'created_at' => $f['created_at']]);
    q("DELETE FROM mrs_report_file WHERE id=?", [$f['id']]); return $id;
}
const SCAN_KINDS = ['sheet' => '현장 점검표 스캔', 'scan' => '고객 서명본 (종이 스캔)'];
/* 고객의 스캔 전체: 보고서에 붙은 것(현장 점검표 스캔·종이 서명본) + 고객에 붙여 둔 것. 올린 시각 최신순 */
function customer_scans($cid, $from = '', $to = '') {
    $out = [];
    foreach (all("SELECT f.*, r.report_no, r.revision, r.title, r.inspection_date, r.report_type FROM mrs_report_file f JOIN mrs_report r ON r.id=f.report_id WHERE r.customer_id=? AND f.kind IN ('sheet','scan')", [(int)$cid]) as $f)
        $out[] = ['key' => 'r' . $f['id'], 'id' => (int)$f['id'], 'src' => 'report', 'kind' => $f['kind'], 'kind_label' => SCAN_KINDS[$f['kind']], 'filename' => $f['filename'], 'format' => $f['file_format'], 'size' => (int)$f['size_bytes'], 'pages' => (int)($f['pages'] ?? 0),
            'note' => (string)($f['note'] ?? ''), 'by' => user_name($f['uploaded_by'] ?? null), 'at' => substr((string)$f['created_at'], 0, 16), 'from_report' => '',
            'report' => ['id' => (int)$f['report_id'], 'no' => report_no_disp($f), 'title' => $f['title'], 'date' => (string)$f['inspection_date'], 'type_label' => REPORT_TYPES[$f['report_type']] ?? '']];
    foreach (all("SELECT * FROM mrs_customer_scan WHERE customer_id=?", [(int)$cid]) as $f)
        $out[] = ['key' => 'c' . $f['id'], 'id' => (int)$f['id'], 'src' => 'customer', 'kind' => 'sheet', 'kind_label' => SCAN_KINDS['sheet'], 'filename' => $f['filename'], 'format' => $f['file_format'], 'size' => (int)$f['size_bytes'], 'pages' => (int)$f['pages'],
            'note' => (string)$f['note'], 'by' => user_name($f['uploaded_by']), 'at' => substr((string)$f['created_at'], 0, 16), 'from_report' => (string)$f['from_report'], 'report' => null];
    if ($from !== '' || $to !== '') $out = array_values(array_filter($out, function ($x) use ($from, $to) { $d = substr($x['at'], 0, 10); return ($from === '' || $d >= $from) && ($to === '' || $d <= $to); }));
    usort($out, function ($a, $b) { return strcmp($b['at'] . $b['key'], $a['at'] . $a['key']); });
    return $out;
}
function report_scan_store($r, $f, $kind, $label) {
    $ext = scan_check($f);
    $dir = report_dir($r['report_no']); $n = (int)val("SELECT COUNT(*) FROM mrs_report_file WHERE report_id=? AND kind=?", [$r['id'], $kind]) + 1;
    $name = safe_stem(report_no_disp($r) . "_{$label}") . ($n > 1 ? "_$n" : '') . ".$ext";
    while (is_file("$dir/$name")) $name = safe_stem(report_no_disp($r) . "_{$label}") . '_' . (++$n) . ".$ext";
    if (!scan_move($f, "$dir/$name")) fail('파일을 저장할 수 없습니다.', 500);
    $fid = ins('mrs_report_file', ['report_id' => (int)$r['id'], 'file_format' => $ext, 'kind' => $kind, 'filename' => $name, 'stored_path' => 'reports/' . basename($dir) . "/$name", 'size_bytes' => filesize("$dir/$name"), 'created_at' => now(),
        'uploaded_by' => function_exists('me') && me() ? me()['id'] : null, 'pages' => scan_pages("$dir/$name", $ext)]);
    return one("SELECT * FROM mrs_report_file WHERE id=?", [$fid]);
}
/* 보고서 화면용 서명 정보 */
function sign_info($r) {
    $reqs = all("SELECT * FROM mrs_sign_request WHERE report_id=? ORDER BY id DESC LIMIT 12", [$r['id']]);
    $sc = sign_contacts($r['customer_id']); [$to, $cc] = sign_recipients($r, $sc['ops'][0]['email'] ?? '');
    $cust = one("SELECT report_mode, sign_types FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    return ['required' => (bool)(int)($r['sign_required'] ?? 0), 'status' => (string)($r['sign_status'] ?? ''), 'status_label' => SIGN_STATUS_KO[$r['sign_status'] ?? ''] ?? '',
        'signed_at' => $r['signed_at'] ? substr($r['signed_at'], 0, 16) : null, 'signed_name' => (string)($r['signed_name'] ?? ''), 'method' => (string)($r['sign_method'] ?? ''), 'method_label' => SIGN_METHOD_KO[$r['sign_method'] ?? ''] ?? '',
        'customer_mode' => report_mode($cust['report_mode'] ?? ''), 'customer_default' => $cust ? sign_needed_for($cust, $r['report_type']) : false,
        'signers' => $sc['ops'], 'contacts' => array_values(array_filter($sc['all'], function ($c) { return $c['email'] !== ''; })), 'deliver_to' => $to, 'deliver_cc' => $cc, 'days' => sign_days(),
        'requests' => array_map(function ($q) { $st = sign_req_state($q); return ['id' => (int)$q['id'], 'method' => $q['method'], 'method_label' => SIGN_METHOD_KO[$q['method']] ?? $q['method'], 'state' => $st,
            'state_label' => ['open' => '서명 대기', 'signed' => '서명 완료', 'revoked' => '취소됨', 'expired' => '기한 지남'][$st], 'signer' => $q['signer_name'], 'email' => $q['signer_email'] ?: '',
            'created_at' => substr($q['created_at'], 0, 16), 'expires_at' => substr((string)$q['expires_at'], 0, 16), 'opened_at' => $q['opened_at'] ? substr($q['opened_at'], 0, 16) : null,
            'signed_at' => $q['signed_at'] ? substr($q['signed_at'], 0, 16) : null, 'signed_name' => (string)$q['signed_name'], 'signed_title' => (string)$q['signed_title'], 'ip' => (string)$q['sign_ip'],
            'doc_sha' => substr((string)$q['doc_sha256'], 0, 16), 'revoke_reason' => (string)$q['revoke_reason'], 'mail_status' => (string)$q['mail_status'], 'mail_error' => (string)$q['mail_error'], 'revision' => (int)$q['revision']]; }, $reqs)];
}
