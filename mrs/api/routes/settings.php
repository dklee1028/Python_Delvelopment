<?php
/* MRS API 길(route): 시스템 설정, 메일 시험, 상태 확인
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 시스템 설정 ===== */
function mask($v, $tail = true) { return $v === '' ? '' : ($tail && mb_strlen($v) > 12 ? str_repeat('•', 8) . mb_substr($v, -4) : str_repeat('•', 8)); }
/* 백업 내려받기 (관리자): DB + 파일 전체 zip */
route('GET', 'backup', function () {
    need('settings.manage'); @set_time_limit(600);
    $p = backup_build(true); audit('backup.download', basename($p));
    send_file($p, basename($p), 'application/zip');
});
route('GET', 'settings', function () {
    need('settings.manage'); $items = [];
    foreach (SETTING_FIELDS as $k => [$label, $kind, $secret, $def]) {
        $raw = one("SELECT v FROM mrs_setting WHERE k=?", [$k]); $v = conf($k);
        $items[] = ['key' => $k, 'label' => $label, 'kind' => $kind, 'secret' => $secret, 'value' => $secret ? '' : $v, 'masked' => $secret ? mask($v, $k === 'anthropic_key') : '', 'is_set' => $secret ? $v !== '' : null, 'options' => SETTING_OPTIONS[$k] ?? null,
            'source' => ($raw && $raw['v'] !== '') ? 'db' : 'default'];
    }
    out(['items' => $items, 'backup' => ['last_at' => get_setting('backup_last_at', ''), 'mail' => get_setting('backup_mail_status', ''), 'next' => backup_monthly_due() ? '다음 접속 때' : date('Y-m-05', strtotime('first day of next month'))],
        'legacy_ok' => (bool)legacy_table(), 'zip' => class_exists('ZipArchive'), 'curl' => function_exists('curl_init'), 'openssl' => function_exists('openssl_encrypt'),
        'upload_max' => ini_get('upload_max_filesize'), 'post_max' => ini_get('post_max_size'), 'php' => PHP_VERSION]);
});
route('PUT', 'settings', function () use ($in) {
    $me = need('settings.manage'); $changed = [];
    foreach ((array)($in['values'] ?? []) as $k => $v) {
        if (!isset(SETTING_FIELDS[$k])) fail("알 수 없는 설정: $k");
        [$label, $kind, $secret] = SETTING_FIELDS[$k];
        if ($secret && ($v === null || (string)$v === '')) continue; // 비밀값은 비워 두면 기존 값 유지
        if ($kind === 'number') { if (!is_numeric($v)) fail("{$label}은(는) 숫자여야 합니다."); $v = (string)(int)$v; }
        elseif ($kind === 'select' && !isset(SETTING_OPTIONS[$k][$v])) fail("{$label} 값이 올바르지 않습니다.");
        else $v = trim((string)$v);
        if ($k === 'legacy_table' && $v !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $v)) fail('테이블 이름 형식이 올바르지 않습니다.');
        if (in_array($k, ['m365_tenant', 'm365_client_id'], true) && $v !== '' && !preg_match('/^[A-Za-z0-9.\-]{3,100}$/', $v)) fail("{$label} 형식이 올바르지 않습니다. Azure 화면의 값을 그대로 복사해 주세요.");
        if ($k === 'mail_from' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) fail('보내는 사람 주소 형식이 올바르지 않습니다.');
        if ($k === 'site_url' && $v !== '' && !preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $v)) fail('MRS 접속 주소는 https://www.datanex.io.kr/mrs/ 처럼 http(s):// 로 시작하는 전체 주소로 넣어 주세요.');
        if ($k === 'sign_days' && ((int)$v < 1 || (int)$v > 60)) fail('서명 링크 유효 기간은 1~60일로 정해 주세요.');
        if ($k === 'wl_stale_days' && ((int)$v < 1 || (int)$v > 90)) fail('멈춘 벤더 케이스 기준은 1~90일로 정해 주세요.');
        if ($k === 'anthropic_key') { $v = preg_replace('/[\s"\'`]+/', '', $v); if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $v)) fail('Anthropic API 키 형식이 아닙니다. Claude Console(platform.claude.com) › API Keys 에서 만든 sk-ant- 로 시작하는 키 전체를 붙여 넣으세요.'); }
        set_setting($k, $v, $secret, $me['id']); $changed[] = $k;
    }
    foreach ((array)($in['clear'] ?? []) as $k) if (isset(SETTING_FIELDS[$k])) { del_setting($k); $changed[] = $k; }
    audit('settings.update', '', implode(', ', $changed)); // 값 자체는 기록하지 않음
    out(['changed' => $changed]);
});
/* AI 키 확인: 토큰을 쓰지 않는 모델 목록 조회로 키가 살아 있는지만 봅니다 */
route('POST', 'settings/test-ai', function () {
    need('settings.manage'); $key = ai_key(); if (!$key) fail('Anthropic API 키가 저장되어 있지 않습니다.');
    if (!function_exists('curl_init')) fail('PHP cURL 확장이 없습니다.', 500);
    $ch = curl_init('https://api.anthropic.com/v1/models?limit=20');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01']]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($raw === false) fail("Anthropic 서버에 연결하지 못했습니다: $err (호스팅이 외부 접속을 막는지 확인)", 502);
    $res = json_decode($raw, true); if ($code >= 400) fail(ai_http_error($code, is_array($res) ? $res : [], $raw), 400);
    $ids = array_column($res['data'] ?? [], 'id'); $model = conf('ai_model') ?: 'claude-opus-5-5';
    out(['ok' => true, 'key_tail' => substr($key, -4), 'model' => $model, 'model_listed' => !$ids || in_array($model, $ids, true)]);
});
route('POST', 'settings/test-mail', function () use ($in) {
    need('settings.manage'); $to = trim((string)($in['to'] ?? '')); if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('받는 주소를 확인하세요.');
    try { $how = ['m365' => 'Microsoft 365', 'php' => '호스팅 서버 메일'][conf('mail_method')] ?? 'SMTP'; mail_send([$to], [], "[MRS] 메일 설정 확인 ($how)", "MRS 메일 설정($how)이 정상입니다.", "<p>MRS 메일 설정(<b>$how</b>)이 정상입니다.</p>", []); } catch (Throwable $e) { fail('발송 실패: ' . $e->getMessage(), 502); }
    out(['ok' => true]);
});
/* 단계별 발송 테스트: 무엇을 붙이면 안 가는지 서버에서 직접 확인합니다. 각 메일 제목에 [n/5] 번호를 붙여, 받은 편지함에서 몇 번이 왔는지 보면 됩니다 */
route('POST', 'settings/test-mail-steps', function () use ($in) {
    $me = need('settings.manage'); $to = trim((string)($in['to'] ?? '')); if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('받는 주소를 확인하세요.');
    @set_time_limit(600);
    $method = conf('mail_method') ?: 'smtp'; $how = ['m365' => 'Microsoft 365', 'php' => '호스팅 서버 메일'][$method] ?? 'SMTP';
    $company = conf('company_name'); $stamp = date('H:i:s');
    $pdf = data_dir() . '/mail_test_' . bin2hex(random_bytes(4)) . '.pdf';
    file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 100]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    $rf = one("SELECT f.filename, f.stored_path, f.size_bytes FROM mrs_report_file f JOIN mrs_report r ON r.id=f.report_id WHERE f.file_format='pdf' ORDER BY f.id DESC LIMIT 1");
    $real = $rf && is_file(data_dir() . '/' . $rf['stored_path']) ? [$rf['filename'], data_dir() . '/' . $rf['stored_path']] : null;
    $html = function ($t) use ($company) { return "<div style=\"font-family:'Malgun Gothic',sans-serif;font-size:14px\"><div style='background:#0B2E4F;color:#fff;padding:16px 20px;font-size:18px;font-weight:700'>MRS 발송 테스트</div><div style='padding:20px'>" . nl2br(htmlspecialchars($t, ENT_QUOTES, 'UTF-8')) . "</div><div style='padding:12px 20px;color:#6b7785;font-size:12px'>" . htmlspecialchars($company, ENT_QUOTES, 'UTF-8') . '</div></div>'; };
    $steps = [
        [1, '단문 (글자만, 첨부·회신주소 없음)', 'short'],
        [2, '보고서와 같은 형식 (HTML·회신주소), 첨부 없음', 'report'],
        [3, '보고서와 같은 형식 + 작은 PDF 첨부 (1KB)', 'small'],
        [4, '보고서와 같은 형식 + 실제 보고서 PDF 첨부' . ($real ? ' (' . round($rf['size_bytes'] / 1024) . 'KB)' : ''), 'real'],
        [5, '3번과 같고 줄바꿈만 PMS 방식(\\r\\n)', 'crlf'],
    ];
    $res = [];
    foreach ($steps as [$n, $label, $kind]) {
        $r = ['no' => $n, 'label' => $label, 'ok' => false, 'error' => '', 'skipped' => false];
        if ($kind === 'real' && !$real) { $r['skipped'] = true; $r['error'] = '완료된 보고서 PDF가 없어 건너뜀'; $res[] = $r; continue; }
        if ($kind === 'crlf' && $method !== 'php') { $r['skipped'] = true; $r['error'] = '호스팅 서버 메일 방식일 때만 해당'; $res[] = $r; continue; }
        $subject = "[MRS 발송테스트 $n/5] $label ($stamp)";
        $text = "MRS 단계별 발송 테스트 $n/5\n$label\n발송 방식: $how\n보낸 시각: " . date('Y-m-d H:i:s');
        mail_reply_to($kind === 'short' ? '' : ($me['email'] ?? ''));
        mail_php_nl($kind === 'crlf' ? "\r\n" : '');
        $att = $kind === 'small' || $kind === 'crlf' ? [['MRS_발송테스트.pdf', $pdf]] : ($kind === 'real' ? [$real] : []);
        $t0 = microtime(true);
        try { mail_send([$to], [], $subject, $text, $kind === 'short' ? nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) : $html($text), $att); $r['ok'] = true; }
        catch (Throwable $e) { $r['error'] = $e->getMessage(); }
        $r['sec'] = round(microtime(true) - $t0, 1);
        $res[] = $r;
    }
    mail_php_nl(''); mail_reply_to('');
    @unlink($pdf);
    audit('settings.mail_steps', $to, $how . ': ' . implode(' ', array_map(function ($r) { return $r['no'] . ($r['skipped'] ? '-' : ($r['ok'] ? 'O' : 'X')); }, $res)));
    out(['method' => $how, 'to' => $to, 'steps' => $res]);
});
route('GET', 'health', function () use ($https, $base, $sdir) {
    // 로그인 문제 진단용 (비밀 정보 없음)
    $r = ['ok' => true, 'version' => MRS_VERSION, 'php' => PHP_VERSION, 'https' => $https, 'cookie_path' => $base,
        'session_dir_ok' => is_dir($sdir) && is_writable($sdir), 'session_path' => is_dir($sdir) && is_writable($sdir) ? 'data/sess' : 'server default',
        'session_works' => isset($_SESSION['probe']) ? 'yes' : 'reload to check', 'admins' => (int)val("SELECT COUNT(*) FROM mrs_user WHERE role='admin' AND is_active=1")];
    $_SESSION['probe'] = 1;
    out($r);
});
