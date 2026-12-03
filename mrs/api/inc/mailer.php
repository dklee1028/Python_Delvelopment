<?php
/* SMTP 메일 발송 (보고서 PPT/엑셀 첨부). 외부 라이브러리 없이 소켓으로 직접 통신합니다.
   보안 연결: ssl(보통 465) / starttls(보통 587) / none */

class MailError extends Exception {}

function smtp_send($to, $cc, $subject, $text, $html, $attachments) {
    $host = trim((string)conf('smtp_host')); $port = (int)conf('smtp_port') ?: 587; $sec = conf('smtp_security') ?: 'starttls';
    $user = trim((string)conf('smtp_user')); $pass = (string)conf('smtp_password');
    $from = conf('mail_from') ?: $user; $fromName = conf('mail_from_name') ?: conf('company_name');
    if (!$host) throw new MailError('SMTP 설정이 없어 메일을 보낼 수 없습니다. [시스템 설정]에서 SMTP 계정을 등록해 주세요.');
    if (!$from) throw new MailError('보내는 사람 주소가 없습니다.');
    foreach (array_merge($to, $cc) as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new MailError("메일 주소 형식이 올바르지 않습니다: $a");
    $msg = mime_build($from, $fromName, $to, $cc, $subject, $text, $html, $attachments);
    try { smtp_session($host, $port, $sec, $user, $pass, $from, array_merge($to, $cc), $msg); }
    catch (MailError $e) {
        // STARTTLS 를 지원하지 않는 서버(예: '502 unimplemented')는 SSL(465)로 한 번 더 시도합니다. 비밀번호를 암호화 없이 보내지는 않습니다.
        if ($e->getCode() !== 1 || $port === 465) throw $e;
        try { smtp_session($host, 465, 'ssl', $user, $pass, $from, array_merge($to, $cc), $msg); }
        catch (MailError $e2) { throw new MailError($e->getMessage() . ' SSL(465)로 다시 시도했지만 실패했습니다: ' . $e2->getMessage()); }
    }
}
/* SMTP 대화 한 번. 실패하면 어느 단계에서 왜 실패했는지 알려 줍니다 (code 1 = STARTTLS 미지원) */
function smtp_session($host, $port, $sec, $user, $pass, $from, $rcpts, $msg) {
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new MailError("SMTP 서버($host:$port" . ($sec === 'ssl' ? ', SSL' : '') . ")에 연결할 수 없습니다: " . ($errstr ?: '응답 없음') . " ($errno). 서버 주소·포트·보안 연결 방식을 확인하세요.");
    stream_set_timeout($fp, 30);
    $read = function () use ($fp) { $out = ''; while (($l = fgets($fp, 1024)) !== false) { $out .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $out; };
    $cmd = function ($c, $expect, $step) use ($fp, $read) {
        if ($c !== null) fwrite($fp, $c . "\r\n");
        $r = $read(); $code = (int)substr($r, 0, 3);
        if (!in_array($code, (array)$expect, true)) throw new MailError("SMTP 오류 ($step 단계): " . trim($r ?: '응답 없음'));
        return $r;
    };
    $has = function ($ehlo, $word) { return (bool)preg_match('/^250[ -]' . $word . '\b/mi', $ehlo); };
    try {
        $cmd(null, 220, '접속');
        $me = gethostname() ?: 'localhost';
        $ehlo = $cmd("EHLO $me", 250, 'EHLO');
        if ($sec === 'starttls') {
            if (!$has($ehlo, 'STARTTLS')) throw new MailError("이 서버($host:$port)는 STARTTLS 를 지원하지 않습니다. [보안 연결]을 'SSL/TLS', 포트를 465 로 바꿔 보세요.", 1);
            $r = fwrite($fp, "STARTTLS\r\n") ? $read() : '';
            if ((int)substr($r, 0, 3) !== 220) throw new MailError("이 서버($host:$port)는 STARTTLS 를 받지 않습니다 (" . trim($r ?: '응답 없음') . "). [보안 연결]을 'SSL/TLS', 포트를 465 로 바꿔 보세요.", 1);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new MailError('STARTTLS 암호화 연결에 실패했습니다. 서버 인증서를 확인하거나 SSL(465)을 써 보세요.');
            $ehlo = $cmd("EHLO $me", 250, 'EHLO');
        }
        if ($user !== '') {
            if (!$has($ehlo, 'AUTH')) throw new MailError("이 서버($host:$port)는 로그인(AUTH)을 받지 않습니다. 보내는 메일 서버의 로그인용 포트(보통 465 SSL 또는 587)를 쓰세요.");
            try {
                if (preg_match('/^250[ -]AUTH\b[^\r\n]*\bPLAIN\b/mi', $ehlo)) $cmd('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), 235, '로그인');
                else { $cmd('AUTH LOGIN', 334, '로그인'); $cmd(base64_encode($user), 334, '로그인'); $cmd(base64_encode($pass), 235, '로그인'); }
            } catch (MailError $e) { throw new MailError($e->getMessage() . ' — SMTP 계정(전체 메일 주소)과 비밀번호를 확인하세요.'); }
        }
        $cmd("MAIL FROM:<$from>", 250, '보내는 사람');
        foreach ($rcpts as $a) $cmd("RCPT TO:<$a>", [250, 251], '받는 사람');
        $cmd('DATA', 354, '본문');
        fwrite($fp, preg_replace('/^\./m', '..', $msg) . "\r\n.\r\n"); // dot-stuffing
        $cmd(null, 250, '본문');
        @fwrite($fp, "QUIT\r\n");
    } finally { @fclose($fp); }
}
function enc_hdr($s) { return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }
/* 회신 주소: 공용 주소(support@)로 보내도 고객이 [회신]하면 담당 엔지니어에게 가도록 */
function mail_reply_to($set = null) { static $v = ''; if ($set !== null) $v = filter_var($set, FILTER_VALIDATE_EMAIL) ? $set : ''; return $v; }
function mime_build($from, $fromName, $to, $cc, $subject, $text, $html, $attachments) {
    $b1 = 'mrs_m_' . bin2hex(random_bytes(8)); $b2 = 'mrs_a_' . bin2hex(random_bytes(8));
    $h = ['Date: ' . date('r'), 'From: ' . enc_hdr($fromName) . " <$from>", 'To: ' . implode(', ', $to)];
    if ($cc) $h[] = 'Cc: ' . implode(', ', $cc);
    if (($rt = mail_reply_to()) && strcasecmp($rt, $from) !== 0) $h[] = "Reply-To: $rt";
    $h[] = 'Subject: ' . enc_hdr($subject);
    $h[] = 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . (substr(strrchr($from, '@'), 1) ?: 'mrs') . '>';
    $h[] = 'MIME-Version: 1.0';
    $h[] = "Content-Type: multipart/mixed; boundary=\"$b1\"";
    $body = "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n"
        . "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
        . "--$b2\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n--$b2--\r\n";
    $types = ['pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'];
    foreach ($attachments as [$name, $path]) {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)); $ct = $types[$ext] ?? 'application/octet-stream';
        $en = "UTF-8''" . rawurlencode($name);
        $body .= "--$b1\r\nContent-Type: $ct; name=\"" . enc_hdr($name) . "\"\r\nContent-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"" . enc_hdr($name) . "\"; filename*=$en\r\n\r\n" . chunk_split(base64_encode((string)file_get_contents($path))) . "\r\n";
    }
    $body .= "--$b1--";
    return implode("\r\n", $h) . "\r\n\r\n" . $body;
}

/* ───────── 발송 방식 선택 ─────────
   mail_method = smtp  : 위의 smtp_send (아이디·비밀번호)
   mail_method = m365  : Microsoft 365 OAuth (Graph API sendMail, 클라이언트 자격 증명)
   회사 M365에 "보안 기본값"이 켜져 SMTP 로그인이 막혀도(535 5.7.139) 보안 정책을 바꾸지 않고 보낼 수 있습니다. */
/* 호스팅 서버 메일(PHP mail): 카페24 등 웹호스팅이 외부 SMTP 포트를 막을 때. 서버의 sendmail(qmail)이 직접 보냅니다. 첨부파일 포함 */
function php_mail_send($to, $cc, $subject, $text, $html, $attachments) {
    if (!function_exists('mail')) throw new MailError('이 호스팅은 PHP mail() 기능을 막아 두었습니다. 다른 발송 방식을 쓰세요.');
    $from = trim((string)conf('mail_from')); $fromName = conf('mail_from_name') ?: conf('company_name');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) throw new MailError('보내는 사람 주소를 입력하세요. (이 홈페이지 도메인의 메일 주소를 권장합니다)');
    foreach (array_merge($to, $cc) as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new MailError("메일 주소 형식이 올바르지 않습니다: $a");
    $raw = mime_build($from, $fromName, $to, $cc, $subject, $text, $html, $attachments);
    [$head, $body] = explode("\r\n\r\n", $raw, 2);
    // mail() 이 To·Subject 를 직접 넣으므로 머리글에서는 뺍니다. 리눅스 sendmail/qmail 은 줄바꿈을 \n 으로 받아야 빈 줄이 생기지 않습니다
    $hs = array_values(array_filter(explode("\r\n", $head), function ($l) { return !preg_match('/^(To|Subject):/i', $l); }));
    $nl = mail_php_nl() ?: (DIRECTORY_SEPARATOR === '/' ? "\n" : "\r\n");
    $ok = @mail(implode(', ', $to), enc_hdr($subject), str_replace("\r\n", $nl, $body), implode($nl, $hs), '-f' . $from);
    if (!$ok && !@mail(implode(', ', $to), enc_hdr($subject), str_replace("\r\n", $nl, $body), implode($nl, $hs))) {
        $e = error_get_last(); throw new MailError('호스팅 서버가 메일을 받지 않았습니다' . ($e ? ': ' . $e['message'] : '.') . ' 호스팅의 메일 발송 설정(발송 한도·차단)을 확인하세요.');
    }
}
/* 호스팅 서버 메일의 줄바꿈을 잠시 바꿔 보내기 (단계별 발송 테스트에서 PMS 와 같은 \r\n 을 비교할 때만 씁니다) */
function mail_php_nl($set = null) { static $v = ''; if ($set !== null) $v = (string)$set; return $v; }
function mail_ready() {
    if (conf('mail_method') === 'php') return function_exists('mail') && conf('mail_from') !== '';
    if (conf('mail_method') === 'm365') return conf('m365_tenant') !== '' && conf('m365_client_id') !== '' && conf('m365_client_secret') !== '' && conf('mail_from') !== '';
    return (bool)conf('smtp_host');
}
function mail_send($to, $cc, $subject, $text, $html, $attachments) {
    if (conf('mail_method') === 'm365') return graph_send($to, $cc, $subject, $text, $html, $attachments);
    if (conf('mail_method') === 'php') return php_mail_send($to, $cc, $subject, $text, $html, $attachments);
    return smtp_send($to, $cc, $subject, $text, $html, $attachments);
}

function m365_base($kind) {
    // 테스트용 주소 바꾸기(환경변수). 운영에서는 항상 Microsoft 공식 주소를 씁니다.
    $t = getenv('MRS_M365_TEST_BASE');
    if ($t) return rtrim($t, '/') . '/' . $kind;
    return $kind === 'login' ? 'https://login.microsoftonline.com' : 'https://graph.microsoft.com';
}
function m365_http($url, $body, $headers) {
    if (!function_exists('curl_init')) throw new MailError('서버에 PHP cURL 확장이 없어 Microsoft 365로 보낼 수 없습니다. 호스팅 업체에 cURL 활성화를 요청해 주세요.');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 90, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new MailError("Microsoft 서버에 연결할 수 없습니다: $err");
    return [$code, (string)$res];
}
function m365_token() {
    $tenant = conf('m365_tenant'); $cid = conf('m365_client_id'); $sec = conf('m365_client_secret');
    if ($tenant === '' || $cid === '' || $sec === '') throw new MailError('Microsoft 365 설정(테넌트 ID·클라이언트 ID·클라이언트 암호)을 [시스템 설정]에서 모두 입력해 주세요.');
    [$code, $res] = m365_http(m365_base('login') . '/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
        http_build_query(['grant_type' => 'client_credentials', 'client_id' => $cid, 'client_secret' => $sec, 'scope' => 'https://graph.microsoft.com/.default']),
        ['Content-Type: application/x-www-form-urlencoded']);
    $j = json_decode($res, true);
    if ($code === 200 && !empty($j['access_token'])) return $j['access_token'];
    $d = (string)($j['error_description'] ?? $res);
    $hint = '';
    if (strpos($d, 'AADSTS7000215') !== false) $hint = '클라이언트 암호가 틀립니다. Azure에서 만든 암호의 "값"(비밀 ID 아님)을 다시 입력해 주세요.';
    elseif (strpos($d, 'AADSTS7000222') !== false) $hint = '클라이언트 암호가 만료되었습니다. Azure에서 새 암호를 만들어 다시 입력해 주세요.';
    elseif (strpos($d, 'AADSTS700016') !== false) $hint = '애플리케이션(클라이언트) ID를 찾을 수 없습니다. 값과 테넌트가 맞는지 확인해 주세요.';
    elseif (strpos($d, 'AADSTS90002') !== false || strpos($d, 'AADSTS900023') !== false) $hint = '디렉터리(테넌트) ID가 올바르지 않습니다.';
    throw new MailError('Microsoft 365 인증 실패' . ($hint ? ": $hint" : '') . ' [' . mb_substr(strtok($d, "\r\n"), 0, 200) . ']');
}
function graph_send($to, $cc, $subject, $text, $html, $attachments) {
    $from = conf('mail_from');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) throw new MailError('Microsoft 365 방식은 "보내는 사람 주소"에 실제 회사 메일함 주소(예: report@회사도메인)를 넣어야 합니다.');
    foreach (array_merge($to, $cc) as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new MailError("메일 주소 형식이 올바르지 않습니다: $a");
    $types = ['pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'];
    $att = []; $total = 0;
    foreach ($attachments as [$name, $path]) {
        $bin = (string)@file_get_contents($path); $total += strlen($bin);
        $att[] = ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => $name, 'contentType' => $types[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream', 'contentBytes' => base64_encode($bin)];
    }
    if ($total > 2.8 * 1024 * 1024) throw new MailError('첨부 파일 합계가 약 2.8MB를 넘어 Microsoft 365 간편 발송 한도를 초과합니다. 보고서를 내려받아 직접 보내 주세요.');
    $rcpt = function ($list) { return array_map(function ($a) { return ['emailAddress' => ['address' => $a]]; }, array_values($list)); };
    $msg = ['subject' => $subject, 'body' => ['contentType' => 'HTML', 'content' => $html !== '' ? $html : nl2br(htmlspecialchars($text))], 'toRecipients' => $rcpt($to)];
    if ($cc) $msg['ccRecipients'] = $rcpt($cc);
    if (($rt = mail_reply_to()) && strcasecmp($rt, $from) !== 0) $msg['replyTo'] = $rcpt([$rt]);
    if ($att) $msg['attachments'] = $att;
    $token = m365_token();
    [$code, $res] = m365_http(m365_base('graph') . '/v1.0/users/' . rawurlencode($from) . '/sendMail',
        json_encode(['message' => $msg, 'saveToSentItems' => true], JSON_UNESCAPED_UNICODE),
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
    if ($code === 202) return true;
    $j = json_decode($res, true); $ec = (string)($j['error']['code'] ?? ''); $em = (string)($j['error']['message'] ?? $res);
    $hint = '';
    if ($code === 403 || $ec === 'ErrorAccessDenied') $hint = 'Azure 앱에 Mail.Send "애플리케이션" 권한과 "관리자 동의"가 되어 있는지 확인해 주세요. (접근 제한 정책을 걸었다면 보내는 주소가 허용 목록에 있어야 합니다.)';
    elseif ($code === 404 || $ec === 'ErrorInvalidUser' || $ec === 'ResourceNotFound') $hint = '보내는 사람 주소의 메일함을 찾을 수 없습니다. Exchange 라이선스가 있는 실제 메일함 주소인지 확인해 주세요.';
    elseif ($code === 401) $hint = '토큰이 거부되었습니다. 테넌트 ID와 클라이언트 ID가 같은 회사(테넌트)의 값인지 확인해 주세요.';
    elseif ($code === 413) $hint = '첨부 파일이 너무 큽니다.';
    throw new MailError("Microsoft 365 발송 실패 ($code" . ($ec ? " $ec" : '') . ')' . ($hint ? ": $hint" : '') . ' [' . mb_substr($em, 0, 200) . ']');
}
