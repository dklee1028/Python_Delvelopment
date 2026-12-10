<?php
/* 작업 일지 더하기 (v33): 사진 붙이기, 멈춘 벤더 케이스 알림 메일, 붙여 넣은 글에서 케이스 값 찾기, 오프라인에서 쓸 고객·장비 목록.
   내부용입니다. 고객 보고서와 점검 이력 대장은 건드리지 않습니다. */

const WL_PHOTO_MAX = 10;        // 기록 하나에 붙일 수 있는 사진·파일 수
/* 사진 말고 붙일 수 있는 관련 파일 (로그·문서·압축). 확장자 → 브라우저에서 바로 볼 때의 종류. 빈 값은 내려받기만 */
const WL_FILE_EXT = ['txt' => 'text/plain; charset=utf-8', 'log' => 'text/plain; charset=utf-8', 'out' => 'text/plain; charset=utf-8', 'cfg' => 'text/plain; charset=utf-8', 'conf' => 'text/plain; charset=utf-8', 'csv' => 'text/plain; charset=utf-8',
    'json' => 'text/plain; charset=utf-8', 'xml' => 'text/plain; charset=utf-8', 'pdf' => 'application/pdf', 'doc' => '', 'docx' => '', 'xls' => '', 'xlsx' => '', 'ppt' => '', 'pptx' => '', 'hwp' => '', 'hwpx' => '',
    'zip' => '', '7z' => '', 'gz' => '', 'tgz' => '', 'tar' => '', 'eml' => '', 'msg' => ''];
const WL_PHOTO_EDGE = 1920;     // 긴 변을 이 크기로 줄여 보관
/* 파일 크기는 프로그램에서 막지 않습니다 (사용자 지시 2026-12-10). 남는 한도는 서버 PHP 설정(upload_max_filesize·post_max_size)뿐이고, 그 값을 화면에 알려 줍니다. 0 = 한도 없음 */
function wl_upload_max() { $v = array_filter([ini_bytes(ini_get('upload_max_filesize')), ini_bytes(ini_get('post_max_size'))]); return $v ? (int)min($v) : 0; }
const CASE_REMAIL_DAYS = 7;     // 같은 케이스 알림은 이 날수가 지나야 다시 보냄

/* ---------- 사진 ---------- */
function wl_file_out($f) {
    $ext = strtolower(pathinfo((string)$f['stored_path'], PATHINFO_EXTENSION)); $photo = in_array($ext, ['jpg', 'png'], true); $mime = WL_FILE_EXT[$ext] ?? '';
    return ['id' => (int)$f['id'], 'worklog_id' => (int)$f['worklog_id'], 'name' => (string)$f['original_name'], 'size' => (int)$f['size_bytes'], 'w' => (int)$f['width'], 'h' => (int)$f['height'],
        'kind' => $photo ? 'photo' : (strpos($mime, 'text/') === 0 ? 'text' : ($ext === 'pdf' ? 'pdf' : 'file')), 'ext' => $ext, // photo=사진, text=글로 바로 보기, pdf=새 창에서 보기, file=내려받기만
        'by' => (string)$f['uploaded_name'], 'at' => substr((string)$f['created_at'], 0, 16)];
}
/* 기록 여러 줄의 사진을 한 번에: [기록 id => [사진…]] */
function wl_files_map($ids) {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids)))); $m = [];
    if (!$ids || !has_table('mrs_worklog_file')) return $m;
    foreach (all("SELECT * FROM mrs_worklog_file WHERE worklog_id IN (" . implode(',', $ids) . ") ORDER BY id") as $f) $m[(int)$f['worklog_id']][] = wl_file_out($f);
    return $m;
}
/* 기록 줄을 화면용으로 바꾸고 사진 목록을 붙임 */
function wl_outs($rows) {
    $fm = wl_files_map(array_column($rows, 'id'));
    $em = wl_eq_map('mrs_worklog_equipment', 'worklog_id', array_column($rows, 'id'));
    return array_map(function ($r) use ($fm, $em) { $o = wl_out($r); return $o + wl_eq_fields($em[(int)$r['id']] ?? [], $o) + ['files' => $fm[(int)$r['id']] ?? []]; }, $rows);
}
function wl_out1($r) { return wl_outs([$r])[0]; }
/* 줄였을 때의 크기: 긴 변이 $edge 를 넘으면 비율을 지켜 줄이고, 작으면 그대로 */
function wl_photo_fit($w, $h, $edge = WL_PHOTO_EDGE) {
    $w = max(1, (int)$w); $h = max(1, (int)$h); $k = min(1, $edge / max($w, $h));
    return [max(1, (int)round($w * $k)), max(1, (int)round($h * $k))];
}
/* 올린 사진 하나를 확인하고 줄여서 JPG 로 보관. [data 아래 상대 경로, 너비, 높이, 바이트] */
/* 올린 사진 하나가 받을 수 있는 것인지 확인 (저장 전에 모든 파일을 먼저 확인해, 중간에 실패해 일부만 붙는 일이 없게). [getimagesize 결과, 종류 표] */
const WL_PHOTO_PIXELS = 40000000; // 4천만 화소를 넘는 그림은 줄이다가 서버 메모리가 모자랄 수 있어 받지 않음
function wl_photo_check($f) {
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail($f ? upload_err($f['error']) : '사진 파일을 골라 주세요.');
    $sz = @getimagesize($f['tmp_name']); $ok = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    if (!$sz || !isset($ok[$sz[2]])) fail('사진(JPG·PNG·GIF·WEBP) 파일만 올릴 수 있습니다: ' . s($f['name'], 80));
    if ($sz[0] * $sz[1] > WL_PHOTO_PIXELS) fail('사진이 너무 큽니다 (가로 ' . (int)$sz[0] . ' × 세로 ' . (int)$sz[1] . '). 4천만 화소 이하로 줄여서 올려 주세요: ' . s($f['name'], 80));
    return [$sz, $ok];
}
/* 올린 것이 사진인지 관련 파일인지. 사진이 아니면 받을 수 있는 확장자·크기인지 확인하고 확장자를 돌려줌 ('' = 사진) */
function wl_attach_ext($f) {
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail($f ? upload_err($f['error']) : '파일을 골라 주세요.');
    $sz = @getimagesize($f['tmp_name']); if ($sz && in_array($sz[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) { wl_photo_check($f); return ''; }
    $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
    if (!isset(WL_FILE_EXT[$ext])) fail('붙일 수 없는 파일 종류입니다: ' . s($f['name'], 80) . ' (사진, 또는 ' . implode('·', array_keys(WL_FILE_EXT)) . ' 파일만 붙일 수 있습니다)');
    if ($f['size'] <= 0) fail('빈 파일입니다: ' . s($f['name'], 80));
    return $ext;
}
/* 관련 파일(사진 아님)을 그대로 보관. [data 아래 상대 경로, 0, 0, 바이트] */
function wl_file_store($f, $wid, $ext) {
    $sub = 'worklog/' . date('Ym'); $dir = data_dir() . "/$sub"; protect_dir(data_dir() . '/worklog'); protect_dir($dir);
    $name = 'w' . (int)$wid . '_' . date('dHis') . '_' . bin2hex(random_bytes(4));
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name.$ext") && !rename($f['tmp_name'], "$dir/$name.$ext")) fail('파일을 저장할 수 없습니다.', 500);
    return ["$sub/$name.$ext", 0, 0, (int)filesize("$dir/$name.$ext")];
}
function wl_photo_store($f, $wid) {
    [$sz, $ok] = wl_photo_check($f);
    $sub = 'worklog/' . date('Ym'); $dir = data_dir() . "/$sub"; protect_dir(data_dir() . '/worklog'); protect_dir($dir);
    $name = 'w' . (int)$wid . '_' . date('dHis') . '_' . bin2hex(random_bytes(4));
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring((string)file_get_contents($f['tmp_name'])))) {
        // 휴대폰 사진의 돌려 찍은 방향 (EXIF) 을 바로잡음
        if ($sz[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $o = (int)(@exif_read_data($f['tmp_name'])['Orientation'] ?? 1); $deg = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($deg && ($r = imagerotate($im, $deg, 0))) { imagedestroy($im); $im = $r; }
        }
        $w = imagesx($im); $h = imagesy($im); [$nw, $nh] = wl_photo_fit($w, $h);
        $out = imagecreatetruecolor($nw, $nh); imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // 투명한 곳은 흰 바탕
        imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $okw = imagejpeg($out, "$dir/$name.jpg", 82); imagedestroy($im); imagedestroy($out);
        if (!$okw) fail('사진을 저장할 수 없습니다.', 500);
        return ["$sub/$name.jpg", $nw, $nh, (int)filesize("$dir/$name.jpg")];
    }
    if (!in_array($sz[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) fail('이 서버에서는 JPG·PNG 사진만 올릴 수 있습니다.');
    $ext = $ok[$sz[2]]; if (!move_uploaded_file($f['tmp_name'], "$dir/$name.$ext") && !rename($f['tmp_name'], "$dir/$name.$ext")) fail('사진을 저장할 수 없습니다.', 500);
    return ["$sub/$name.$ext", (int)$sz[0], (int)$sz[1], (int)filesize("$dir/$name.$ext")];
}
function wl_file_path($f) { return preg_match('#^worklog/\d{6}/[\w\-]+\.([a-z0-9]{2,4})$#', (string)$f['stored_path'], $m) && ($m[1] === 'jpg' || $m[1] === 'png' || isset(WL_FILE_EXT[$m[1]])) ? data_dir() . '/' . $f['stored_path'] : null; }
/* 기록을 지울 때 붙은 사진도 함께 지움. 지운 수를 돌려줌 */
function wl_files_purge($wid) {
    if (!has_table('mrs_worklog_file')) return 0; $n = 0;
    foreach (all("SELECT * FROM mrs_worklog_file WHERE worklog_id=?", [(int)$wid]) as $f) { if (($p = wl_file_path($f)) && is_file($p)) @unlink($p); $n++; }
    q("DELETE FROM mrs_worklog_file WHERE worklog_id=?", [(int)$wid]);
    return $n;
}

/* ---------- 멈춘 벤더 케이스 알림 메일 ---------- */
function case_remind_on() { return get_setting('wl_stale_mail', 'on') !== 'off'; }
function case_remind_due() { return has_table('mrs_vendor_case') && get_setting('case_remind_day', '') !== date('Y-m-d'); }
/* 알릴 케이스 고르기: 멈춘 케이스이고, 알린 적이 없거나 마지막 알림에서 7일이 지난 것. 각 줄에 stale_why 를 붙여 돌려줌 */
function case_remind_pick($cases, $today, $days = CASE_STALE_DAYS, $again = CASE_REMAIL_DAYS) {
    $out = [];
    foreach ($cases as $k) {
        $why = case_stale($k, $today, $days); if ($why === '') continue;
        $m = wl_date(substr((string)($k['stale_mailed_at'] ?? ''), 0, 10));
        if ($m !== '' && (int)floor((strtotime($today) - strtotime($m)) / 86400) < $again) continue;
        $out[] = $k + ['stale_why' => $why];
    }
    return $out;
}
/* 받는 사람: 지원 건 담당자와 케이스를 연 사람. 둘 다 메일 주소가 없으면 관리자 */
function case_remind_to($k) {
    $ids = array_values(array_unique(array_filter([(int)($k['owner_id'] ?? 0), (int)($k['created_by'] ?? 0)])));
    $us = $ids ? all("SELECT id, username, full_name, email FROM mrs_user WHERE is_active=1 AND id IN (" . implode(',', $ids) . ")") : [];
    $us = array_values(array_filter($us, function ($u) { return filter_var($u['email'], FILTER_VALIDATE_EMAIL); }));
    return $us ?: array_values(array_filter(all("SELECT id, username, full_name, email FROM mrs_user WHERE is_active=1 AND role='admin'"), function ($u) { return filter_var($u['email'], FILTER_VALIDATE_EMAIL); }));
}
function case_remind_line($k) {
    return '- ' . $k['customer_name'] . (($k['equipment_name'] ?? '') !== '' ? ' · ' . $k['equipment_name'] : '') . ' · ' . trim($k['vendor'] . ' ' . $k['case_no']) . ' · ' . (CASE_STATUS[$k['status']] ?? $k['status'])
        . ' · ' . $k['stale_why'] . "\n  지원 건: " . $k['title'] . (($u = rtrim((string)conf('site_url'), '/')) !== '' ? "\n  $u/#/incident/" . (int)$k['incident_id'] : '');
}
/* 하루 한 번 (그날 첫 요청 뒤). 돌려주는 값 = 보낸 메일 수. $force = 시험용: 오늘 이미 돌았어도 다시 */
function case_remind_run($force = false) {
    if (!$force && !case_remind_due()) return 0;
    set_setting('case_remind_day', date('Y-m-d'));
    if (!case_remind_on() || !mail_ready()) return 0;
    $rows = all("SELECT k.*, i.title, i.owner_id, c.name customer_name, e.name equipment_name FROM mrs_vendor_case k JOIN mrs_incident i ON i.id=k.incident_id JOIN mrs_customer c ON c.id=i.customer_id LEFT JOIN mrs_equipment e ON e.id=COALESCE(k.equipment_id, i.equipment_id) WHERE k.status IN ('open','vendor','customer','part') ORDER BY k.status_at, k.id");
    $box = []; $days = stale_days();
    foreach (case_remind_pick($rows, today(), $days) as $k) {
        $line = case_remind_line($k); $to = case_remind_to($k);
        foreach ($to as $u) { $box[$u['email']][0] = $u['full_name'] ?: $u['username']; $box[$u['email']][1][] = $line; $box[$u['email']][2][] = (int)$k['id']; }
    }
    $company = conf('company_name') ?: 'MRS'; $sent = 0; $done = [];
    foreach ($box as $to => [$name, $lines, $ids]) {
        $text = "{$name}님, 벤더 케이스 " . count($lines) . "건이 멈춰 있습니다. ({$days}일 넘게 상태가 그대로이거나 다음 확인일이 지난 케이스)\n\n" . implode("\n", $lines)
            . "\n\nMRS [작업 일지] › [지원 건 · 벤더 케이스]에서 상태를 바꾸거나 다음 확인일을 고치면 알림이 멈춥니다. 그대로 두면 " . CASE_REMAIL_DAYS . "일 뒤에 다시 알립니다.\n이 메일은 내부 알림이며 고객에게는 가지 않습니다.";
        try {
            mail_send([$to], [], "[$company] 멈춘 벤더 케이스 " . count($lines) . '건', $text, mail_html_frame('멈춘 벤더 케이스 ' . count($lines) . '건', nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), htmlspecialchars($company, ENT_QUOTES, 'UTF-8') . ' MRS 내부 알림'), []);
            $sent++; foreach ($ids as $id) $done[$id] = true;
        } catch (Throwable $e) { error_log('MRS 멈춘 케이스 알림 실패 (' . $to . '): ' . $e->getMessage()); }
    }
    foreach (array_keys($done) as $id) upd('mrs_vendor_case', ['stale_mailed_at' => now()], $id); // 보낸 케이스만 표시 (못 보낸 것은 다음 날 다시)
    return $sent;
}

/* ---------- 붙여 넣은 글에서 케이스 값 찾기 ---------- */
/* 규칙으로 찾기: 앞에 이름표(Case, RMA, Priority, Tracking, 운송장 …)가 붙은 값만. 없으면 빈칸 (추정하지 않음) */
function wl_paste_rule($text) {
    $t = (string)$text; $o = ['case_no' => '', 'priority' => '', 'rma_no' => '', 'tracking_no' => ''];
    if (preg_match('/(?:\bcase|케이스|사례|\bSR)\s*(?:number|num|no\.?|번호|id)?\s*[:#]?\s*#?\s*(\d{10})(?!\d)/iu', $t, $m)) $o['case_no'] = $m[1];
    if (preg_match('/(?:priority|severity|우선\s*순위|심각도)\s*(?:level|등급)?\s*[:\-]?\s*[PS]?\s*([1-4])(?!\d)/iu', $t, $m)) $o['priority'] = 'P' . $m[1];
    elseif (preg_match('/(?<![A-Za-z0-9])P([1-4])(?![A-Za-z0-9])/', $t, $m)) $o['priority'] = 'P' . $m[1];
    if (preg_match('/\bRMA\s*(?:number|num|no\.?|번호|id)?\s*[:#]?\s*#?\s*([A-Z0-9][A-Z0-9\-]{5,19})(?![A-Za-z0-9])/iu', $t, $m) && preg_match('/\d{4}/', $m[1])) $o['rma_no'] = $m[1];
    if (preg_match('/(?:tracking|waybill|\bAWB|운송장|송장)\s*(?:number|num|no\.?|번호|id)?\s*[:#]?\s*#?\s*([A-Z0-9][A-Z0-9\-]{7,29})(?![A-Za-z0-9])/iu', $t, $m) && preg_match_all('/\d/', $m[1]) >= 6) $o['tracking_no'] = $m[1];
    return $o;
}
/* AI 가 준 값은 글에 그대로 적혀 있을 때만 받아들임 (우선순위는 P1~P4 꼴이고 그 숫자가 이름표 옆에 있을 때만) */
function wl_paste_verify($ai, $text) {
    $o = ['case_no' => '', 'priority' => '', 'rma_no' => '', 'tracking_no' => '']; $t = (string)$text;
    foreach (['case_no' => '/^\d{10}$/', 'rma_no' => '/^[A-Z0-9][A-Z0-9\-]{5,19}$/i', 'tracking_no' => '/^[A-Z0-9][A-Z0-9\-]{7,29}$/i'] as $k => $re) {
        $v = trim((string)($ai[$k] ?? '')); if ($v !== '' && preg_match($re, $v) && preg_match('/(?<![A-Za-z0-9])' . preg_quote($v, '/') . '(?![A-Za-z0-9])/i', $t)) $o[$k] = $v;
    }
    return $o; // 우선순위는 규칙으로만 (AI 값은 쓰지 않음)
}
function wl_paste_ai($text) {
    $sys = "당신은 스토리지 유지보수 엔지니어의 벤더(NetApp) 메일 정리를 돕습니다. 주어진 글에 실제로 적힌 것만 씁니다. 글에 없는 값은 빈 문자열로 둡니다. 추정하지 않습니다.\n"
        . "JSON 한 개만 출력합니다: {\"case_no\":\"\",\"rma_no\":\"\",\"tracking_no\":\"\",\"summary\":\"\"}\n"
        . "summary 는 한국어 1~3줄로, 벤더가 한 말과 요청한 일, 다음에 할 일만 적습니다. 글에 없는 내용은 넣지 않습니다.";
    [$txt] = claude_quick($sys, mb_substr((string)$text, 0, 12000), ['max_tokens' => 1200, 'deadline' => microtime(true) + 25]);
    if (!preg_match('/\{.*\}/s', (string)$txt, $m)) throw new Exception('AI 답을 읽을 수 없습니다.');
    $j = json_decode($m[0], true); if (!is_array($j)) throw new Exception('AI 답을 읽을 수 없습니다.');
    return $j;
}
function wl_paste($text, $cid = 0, $useAi = true) {
    $text = mb_substr(trim((string)$text), 0, 20000); if ($text === '') fail('붙여 넣은 글이 없습니다.');
    $f = wl_paste_rule($text); $src = []; foreach ($f as $k => $v) if ($v !== '') $src[$k] = 'rule';
    $res = ['fields' => $f, 'source' => $src, 'summary' => '', 'ai' => 'off', 'ai_note' => ''];
    if (!$useAi) return $res;
    if (!ai_key()) { $res['ai_note'] = 'AI 키가 없어 이름표가 붙은 값만 찾았습니다.'; return $res; }
    if ($cid && (int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [(int)$cid])) { $res['ai'] = 'blocked'; $res['ai_note'] = '이 고객은 "AI 사용 안 함"이라 글을 AI 로 보내지 않았습니다. 이름표가 붙은 값만 찾았습니다.'; return $res; }
    try {
        $j = wl_paste_ai($text); $v = wl_paste_verify($j, $text);
        foreach ($v as $k => $x) if ($x !== '' && $res['fields'][$k] === '') { $res['fields'][$k] = $x; $res['source'][$k] = 'ai'; }
        $res['summary'] = s($j['summary'] ?? '', 600); $res['ai'] = 'used';
    } catch (Throwable $e) { $res['ai'] = 'failed'; $res['ai_note'] = 'AI 요약을 받지 못했습니다. 이름표가 붙은 값만 찾았습니다.'; error_log('MRS 붙여 넣기 AI 실패: ' . $e->getMessage()); }
    return $res;
}

function wlextra_routes($in) {
    /* 사진 올리기 (여러 장). 기록 하나에 10장까지 */
    route('POST', 'worklog/(\d+)/files', function ($id) {
        $me = need('worklog.write'); $w = wl_get($id);
        $files = upload_list('files'); if (!$files) fail('올릴 사진이나 파일이 없습니다. (서버 post_max_size 한도를 넘었을 수 있습니다)');
        $have = (int)val("SELECT COUNT(*) FROM mrs_worklog_file WHERE worklog_id=?", [(int)$id]);
        if ($have + count($files) > WL_PHOTO_MAX) fail('기록 하나에 사진과 파일은 모두 ' . WL_PHOTO_MAX . '개까지 붙일 수 있습니다. (지금 ' . $have . '개)');
        $exts = array_map('wl_attach_ext', $files); // 모두 확인한 뒤에 저장
        foreach ($files as $i => $f) {
            [$rel, $pw, $ph, $bytes] = $exts[$i] === '' ? wl_photo_store($f, $id) : wl_file_store($f, $id, $exts[$i]);
            $nm = s($f['name'], 190); if ($exts[$i] === '' && substr($rel, -4) === '.jpg' && !preg_match('/\.jpe?g$/i', $nm)) $nm = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $nm) . '.jpg'; // JPG 로 바꿔 보관한 사진은 이름도 .jpg
            ins('mrs_worklog_file', ['worklog_id' => (int)$id, 'stored_path' => $rel, 'original_name' => $nm, 'size_bytes' => $bytes, 'width' => $pw, 'height' => $ph,
                'uploaded_by' => $me['id'], 'uploaded_name' => s($me['full_name'] ?: $me['username'], 100), 'created_at' => now()]);
        }
        audit('worklog.photo', $w['customer_name'], '#' . (int)$id . ' 사진·파일 ' . count($files) . '개'); out(wl_out1(wl_get($id)));
    });
    route('GET', 'worklog/files/(\d+)', function ($fid) {
        need('customer.view'); $f = one("SELECT * FROM mrs_worklog_file WHERE id=?", [(int)$fid]); $p = $f ? wl_file_path($f) : null;
        if (!$p) fail('파일을 찾을 수 없습니다.', 404);
        $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION)); $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png'][$ext] ?? (WL_FILE_EXT[$ext] ?? '');
        header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff');
        send_file($p, $f['original_name'] ?: "file.$ext", $mime ?: 'application/octet-stream', $mime !== '' && !g('dl')); // 사진·글·PDF 는 바로 보기, 나머지와 dl=1 은 내려받기
    });
    route('DELETE', 'worklog/files/(\d+)', function ($fid) {
        need('worklog.write'); $f = one("SELECT * FROM mrs_worklog_file WHERE id=?", [(int)$fid]); if (!$f) fail('파일을 찾을 수 없습니다.', 404);
        $w = wl_get($f['worklog_id']); if (($p = wl_file_path($f)) && is_file($p)) @unlink($p);
        q("DELETE FROM mrs_worklog_file WHERE id=?", [(int)$fid]);
        audit('worklog.photo_delete', $w['customer_name'], '#' . (int)$f['worklog_id'] . ' ' . $f['original_name'] . ' · 올린 사람 ' . $f['uploaded_name']); out(wl_out1(wl_get($f['worklog_id'])));
    });
    /* 붙여 넣은 벤더 메일 글에서 케이스 번호·우선순위·RMA·운송장 찾기. 저장하지 않고 찾은 값만 돌려줌 */
    route('POST', 'worklog/paste', function () use ($in) { need('worklog.write'); $cid = (int)($in['customer_id'] ?? 0);
        out(wl_paste($in['text'] ?? '', $cid, $cid && (!isset($in['ai']) || !empty($in['ai'])))); }); // 고객을 모르면 'AI 사용 안 함' 고객인지 확인할 수 없으므로 AI 로 보내지 않음
    /* 오프라인에서 [기록 추가]를 열 때 쓸 고객·사이트·장비 목록 (온라인일 때 받아 이 기기에 둠) */
    route('GET', 'worklog/offcat', function () {
        $me = need('worklog.write'); $cs = [];
        $main = []; foreach (all("SELECT customer_id FROM mrs_customer_assign WHERE kind='main' AND user_id=?", [(int)$me['id']]) as $a) $main[(int)$a['customer_id']] = true;
        foreach (all("SELECT id, name, contract_ended_at FROM mrs_customer ORDER BY CASE WHEN contract_ended_at IS NULL OR contract_ended_at='' THEN 0 ELSE 1 END, name") as $c)
            $cs[(int)$c['id']] = ['id' => (int)$c['id'], 'name' => $c['name'], 'ended' => !empty($c['contract_ended_at']), 'main' => isset($main[(int)$c['id']]), 'sites' => [], 'equipment' => []];
        foreach (all("SELECT id, customer_id, name FROM mrs_site ORDER BY id") as $s) if (isset($cs[(int)$s['customer_id']])) $cs[(int)$s['customer_id']]['sites'][] = ['id' => (int)$s['id'], 'name' => $s['name']];
        foreach (all("SELECT id, customer_id, name, model, site_id, maint_off_at FROM mrs_equipment WHERE disposed_at IS NULL OR disposed_at='' ORDER BY name") as $e) if (isset($cs[(int)$e['customer_id']]))
            $cs[(int)$e['customer_id']]['equipment'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'model' => (string)$e['model'], 'site_id' => $e['site_id'] ? (int)$e['site_id'] : null, 'maint_off' => !empty($e['maint_off_at'])];
        out(['at' => now(), 'customers' => array_values($cs)]);
    });
    /* 멈춘 케이스 알림을 지금 한 번 보내 보기 (관리자). 보낸 메일 수를 돌려줌 */
    route('POST', 'worklog/stale-mail', function () {
        need('settings.manage'); if (!mail_ready()) fail('메일 발송이 설정되지 않았습니다. [시스템 설정]에서 메일을 먼저 설정하세요.');
        if (!case_remind_on()) fail('멈춘 케이스 알림 메일이 꺼져 있습니다.');
        $n = case_remind_run(true); audit('worklog.stale_mail', '', "보낸 메일 {$n}통"); out(['sent' => $n]);
    });
}
