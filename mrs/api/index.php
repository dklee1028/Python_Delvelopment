<?php
/* MRS - API 진입점.  호출: api/index.php?p=리소스/경로&쿼리...
   일부 웹호스팅은 PUT/DELETE/PATCH 를 막으므로 화면은 항상 POST + X-HTTP-Method-Override 헤더로 보냅니다. */
require __DIR__ . '/lib.php';
foreach (['catalog', 'parser', 'analyzer', 'ai', 'mailer', 'pptx_kit', 'pptx_report', 'pdf', 'pdf_report', 'xlsx', 'custom_template', 'report_service', 'perf', 'cdot_checks', 'mode7_checks', 'util', 'backup', 'inspect', 'approval', 'retention', 'os_risk', 'firmware', 'form_builder', 'scan_read', 'kb_guide', 'parts', 'qr', 'sign', 'sign_page', 'include', 'diag_doc', 'worklog', 'incident', 'wlextra'] as $f) require __DIR__ . "/inc/$f.php";
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
@set_time_limit(300);
error_reporting(E_ALL);
ob_start();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

function out($d, $code = 200) {
    if (ob_get_level()) ob_clean(); http_response_code($code); header('Content-Type: application/json; charset=utf-8');
    $j = (string)json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    // 큰 응답(대시보드·목록)은 gzip 으로 줄여 보냄 (호스팅이 이미 압축하면 그대로)
    if (strlen($j) > 2048 && function_exists('gzencode') && !ini_get('zlib.output_compression') && !headers_sent() && stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
        header('Content-Encoding: gzip'); header('Vary: Accept-Encoding'); $j = gzencode($j, 5);
    }
    echo $j; exit;
}
function fail($m, $code = 400) { out(['detail' => $m], $code); }
function send_file($path, $name, $type = 'application/octet-stream', $inline = false) {
    if (!is_file($path)) fail('파일이 없습니다.', 404);
    if (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header("Content-Disposition: " . ($inline ? 'inline' : 'attachment') . "; filename=\"" . rawurlencode($name) . "\"; filename*=UTF-8''" . rawurlencode($name));
    readfile($path); exit;
}

if (!cfg()) fail('설치가 필요합니다. install.php 를 먼저 실행하세요.', 503);
// 오류의 자세한 내용(SQL·경로 등)은 서버 오류 로그에만 남기고, 화면에는 짧은 안내와 기록 시각만 보냅니다
set_exception_handler(function ($e) { error_log('MRS: ' . $e); fail('서버 오류가 났습니다. 관리자는 서버 오류 로그(' . date('Y-m-d H:i:s') . ')를 확인하세요.', 500); });
try { ensure_schema(); } catch (Throwable $e) { error_log('MRS DB: ' . $e->getMessage()); fail('DB에 접속하지 못했습니다. config.php 의 DB 정보와 DB 서버 상태를 확인하세요.', 500); }

/* ---------- 세션 (PMS 와 같은 방식: 설치 경로에만 쿠키, 전용 세션 폴더) ---------- */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$base = rtrim(str_replace('\\', '/', defined('MRS_PUBLIC_ENTRY') ? dirname($_SERVER['SCRIPT_NAME'] ?? '/sign.php') : dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'))), '/') . '/';
define('MRS_BASE', $base);
$public = defined('MRS_PUBLIC_ENTRY'); // 고객 서명 페이지(sign.php): 로그인·세션 없이 토큰으로만
$sdir = data_dir() . '/sess';
if (!is_dir($sdir)) { protect_dir(data_dir()); @mkdir($sdir, 0700, true); @file_put_contents("$sdir/index.html", ''); }
if (is_dir($sdir) && is_writable($sdir)) { session_save_path($sdir); @ini_set('session.gc_probability', '1'); @ini_set('session.gc_divisor', '100'); }
@ini_set('session.gc_maxlifetime', '28800');
@ini_set('session.use_strict_mode', '1');
session_name('MRSSESS');
session_set_cookie_params(['lifetime' => 0, 'path' => $base, 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
if (!$public) session_start();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'POST' && !empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) $method = strtoupper($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
// 다른 사이트에서 몰래 보내는 요청(CSRF) 차단: 상태를 바꾸는 요청은 화면이 붙이는 헤더가 있어야 함
if ($method !== 'GET' && ($_SERVER['HTTP_X_MRS'] ?? '') !== '1') fail('잘못된 요청입니다.', 403);
$raw = (string)file_get_contents('php://input');
if (strncmp($raw, 'b64:', 4) === 0) $raw = (string)base64_decode(substr($raw, 4));
$in = json_decode($raw, true) ?: [];
$path = trim((string)($_GET['p'] ?? ''), '/');
if ($public && strpos($path, 'public/') !== 0) fail('잘못된 요청입니다.', 404); // sign.php 로는 서명 기능만
if ($path !== 'health') perf_cleanup(); // 보관 기한 지난 성능 아카이브 원본 자동 삭제 (6시간에 한 번)
// 매달 5일 이후 첫 요청: 응답을 먼저 보낸 뒤 월간 백업을 만들어 관리자 메일로 보냅니다 (cron 없이)
// 하루 첫 요청: 정기점검 예정 7일 전·기한 초과 알림, 하루 넘은 승인 대기 알림 메일
if ($path !== 'health' && (backup_monthly_due() || inspect_remind_due() || approval_remind_due() || retention_remind_due() || case_remind_due())) register_shutdown_function(function () {
    while (ob_get_level()) @ob_end_flush(); @flush(); if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    @ignore_user_abort(true); @set_time_limit(600);
    try { inspect_remind_run(); } catch (Throwable $e) { error_log('MRS 점검 알림 실패: ' . $e->getMessage()); }
    try { approval_remind_run(); } catch (Throwable $e) { error_log('MRS 승인 알림 실패: ' . $e->getMessage()); }
    try { retention_remind_run(); } catch (Throwable $e) { error_log('MRS 자료 정리 알림 실패: ' . $e->getMessage()); }
    try { case_remind_run(); } catch (Throwable $e) { error_log('MRS 멈춘 케이스 알림 실패: ' . $e->getMessage()); }
    backup_monthly_run();
});

function me() {
    static $u = false;
    if ($u === false) {
        $u = null;
        if (!empty($_SESSION['uid'])) {
            if (time() - ($_SESSION['seen'] ?? 0) > 28800) $_SESSION = [];
            else {
                $_SESSION['seen'] = time();
                $u = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [$_SESSION['uid']]);
                if ($u) $u['perms'] = effective_perms($u);
            }
        }
    }
    return $u;
}
function need_login() { $u = me(); if (!$u) fail('로그인이 필요합니다.', 401); return $u; }
/* 고객 표준 양식(기본·이름 붙인 것) 저장: 보고서를 작성·수정하는 사람이면 할 수 있습니다 (보고서 수정 또는 고객 수정 권한) */
function need_form_save() { $u = need_login(); if (!array_intersect(['report.edit', 'customer.edit'], $u['perms'])) fail('권한이 없습니다: ' . PERMISSIONS['report.edit'], 403); return $u; }
function need($p) { $u = need_login(); if (!in_array($p, $u['perms'], true)) fail('권한이 없습니다: ' . (PERMISSIONS[$p] ?? $p), 403); return $u; }
// 장비 감사 기록: 상세 앞에 [#장비id] 를 붙여 같은 이름 장비와 섞이지 않게 (장비 이력 화면에서 씀)
function audit_eq($action, $id, $name, $detail = '') { audit($action, $name, '[#' . (int)$id . ']' . ($detail !== '' ? ' ' . $detail : '')); }
function audit($action, $target = '', $detail = '') {
    $u = me();
    ins('mrs_audit_log', ['at' => now(), 'user_id' => $u['id'] ?? null, 'user_name' => $u ? mb_substr(($u['full_name'] ?: $u['username']), 0, 110) : '-',
        'action' => $action, 'target' => mb_substr((string)$target, 0, 150), 'detail' => mb_substr((string)$detail, 0, 2000), 'ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
}
function b($v) { return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on'; }
function g($k, $def = '') { return $_GET[$k] ?? $def; }

/* ---------- 라우터 ---------- */
$R = [];
function route($m, $pat, $fn) { global $R; $R[] = [$m, '#^' . $pat . '$#', $fn]; }

/* ===== 인증 · 사용자 ===== */
function user_out($u) {
    return ['id' => (int)$u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'] ?: '', 'email' => $u['email'] ?: '', 'phone' => $u['phone'] ?: '', 'title' => $u['title'] ?: '',
        'role' => $u['role'], 'role_label' => ROLE_LABELS[$u['role']] ?? $u['role'], 'permissions' => effective_perms($u), 'overrides' => (object)jd($u['permissions'], []),
        'is_active' => (bool)(int)$u['is_active'], 'must_change_pw' => (bool)(int)$u['must_change_pw'], 'last_login_at' => $u['last_login_at'],
        'has_sign' => (bool)user_sign_path($u), 'sign_v' => user_sign_path($u) ? substr(md5((string)$u['sign_file']), 0, 8) : '',
        'dept_id' => empty($u['dept_id']) ? null : (int)$u['dept_id'], 'dept_name' => empty($u['dept_id']) ? '' : (string)val("SELECT name FROM mrs_dept WHERE id=?", [$u['dept_id']]),

        'assigned' => ['main' => (int)val("SELECT COUNT(*) FROM mrs_customer_assign WHERE user_id=? AND kind='main'", [$u['id']]),
            'sub_all' => (int)val("SELECT COUNT(*) FROM mrs_customer WHERE id NOT IN (SELECT customer_id FROM mrs_customer_assign WHERE user_id=? AND kind='main')", [$u['id']])]]; // 정이 아닌 사이트는 모두 부
}
route('POST', 'auth/login', function () use ($in) {
    $u = one("SELECT * FROM mrs_user WHERE username=?", [s($in['username'] ?? '', 64)]);
    $okpw = password_verify((string)($in['password'] ?? ''), $u ? $u['password_hash'] : '$2y$10$abcdefghijklmnopqrstuuJ8m4mCkG7F1nA8V8l9m6S5x0zZQyY1C'); // 없는 아이디도 같은 시간이 걸리게 (아이디 추측 방지)
    if ($u && $u['locked_until'] && $u['locked_until'] > now()) fail('아이디 또는 비밀번호가 올바르지 않거나, 여러 번 틀려 잠시 잠겼습니다. 10분 뒤 다시 시도하세요.', 401); // 잠김도 같은 응답 (아이디 추측 방지)
    if (!$u || !(int)$u['is_active'] || !$okpw) {
        if ($u) { $fc = (int)$u['fail_count'] + 1; upd('mrs_user', ['fail_count' => $fc >= 5 ? 0 : $fc, 'locked_until' => $fc >= 5 ? date('Y-m-d H:i:s', time() + 600) : null], $u['id']); }
        fail('아이디 또는 비밀번호가 올바르지 않거나, 여러 번 틀려 잠시 잠겼습니다. 10분 뒤 다시 시도하세요.', 401);
    }
    upd('mrs_user', ['fail_count' => 0, 'locked_until' => null], $u['id']);
    // 2단계 인증: 메일 발송이 설정되어 있고 이메일이 있는 계정은 로그인할 때마다 메일로 6자리 코드를 확인합니다.
    // 메일 설정이 없거나 이메일이 없는 계정은 잠기지 않도록 비밀번호만으로 들어오고 화면에 경고를 띄웁니다.
    $otpOff = !mail_ready() ? 'mail' : (!filter_var($u['email'], FILTER_VALIDATE_EMAIL) ? 'email' : '');
    if (!$otpOff) {
        try { otp_send($u); session_regenerate_id(true); out(['otp_required' => true, 'email' => otp_mask_email($u['email'])]); }
        catch (Throwable $e) { error_log('MRS 로그인 코드 메일 실패: ' . $e->getMessage()); $otpOff = 'send'; audit('login.otp_mail_failed', $u['username']); }
    }
    login_finish($u, $otpOff);
});
function otp_mask_email($e) { [$a, $d] = explode('@', $e, 2) + ['', '']; return mb_substr($a, 0, 2) . str_repeat('*', max(1, mb_strlen($a) - 2)) . '@' . $d; }
function otp_send($u) {
    $code = (string)random_int(100000, 999999);
    $_SESSION['otp'] = ['uid' => (int)$u['id'], 'hash' => hash('sha256', $code . session_id_salt()), 'exp' => time() + 300, 'tries' => 0, 'sent' => time()];
    $company = conf('company_name') ?: 'MRS';
    $text = "MRS 로그인 인증 코드: $code\n\n5분 안에 로그인 화면에 입력하세요. 직접 로그인하지 않았다면 비밀번호가 새었을 수 있으니 바로 비밀번호를 바꾸고 관리자에게 알려 주세요.";
    mail_send([$u['email']], [], "[$company] MRS 로그인 인증 코드 $code", $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), []);
}
function session_id_salt() { if (empty($_SESSION['otp_salt'])) $_SESSION['otp_salt'] = bin2hex(random_bytes(16)); return $_SESSION['otp_salt']; }
function login_finish($u, $otpOff = '') {
    unset($_SESSION['otp']); session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id']; $_SESSION['seen'] = time();
    upd('mrs_user', ['last_login_at' => now(), 'fail_count' => 0, 'locked_until' => null], $u['id']);
    audit('login', '', $otpOff ? '2단계 인증 없음 (' . $otpOff . ')' : '메일 인증 코드 확인');
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$u['id']])) + ['otp_off' => $otpOff]);
}
route('POST', 'auth/otp', function () use ($in) {
    $o = $_SESSION['otp'] ?? null; if (!$o) fail('로그인을 처음부터 다시 해 주세요.', 401);
    if (time() > $o['exp']) { unset($_SESSION['otp']); fail('인증 코드가 만료되었습니다. 다시 로그인하세요.', 401); }
    $code = preg_replace('/\D/', '', (string)($in['code'] ?? ''));
    if (!hash_equals($o['hash'], hash('sha256', $code . session_id_salt()))) {
        $_SESSION['otp']['tries']++;
        if ($_SESSION['otp']['tries'] >= 5) { unset($_SESSION['otp']); audit('login.otp_fail', (string)$o['uid']); fail('인증 코드를 5번 틀렸습니다. 다시 로그인하세요.', 401); }
        fail('인증 코드가 맞지 않습니다. (' . (5 - $_SESSION['otp']['tries']) . '번 남음)', 400);
    }
    $u = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [$o['uid']]); if (!$u) fail('로그인을 처음부터 다시 해 주세요.', 401);
    login_finish($u);
});
route('POST', 'auth/otp-resend', function () {
    $o = $_SESSION['otp'] ?? null; if (!$o) fail('로그인을 처음부터 다시 해 주세요.', 401);
    if (time() - $o['sent'] < 60) fail('1분 뒤에 다시 보낼 수 있습니다.', 429);
    $u = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [$o['uid']]); if (!$u) fail('로그인을 처음부터 다시 해 주세요.', 401);
    try { otp_send($u); } catch (Throwable $e) { fail('인증 코드 메일을 보내지 못했습니다. 잠시 뒤 다시 로그인하세요.', 503); }
    out(['ok' => true]);
});
route('POST', 'auth/logout', function () { $_SESSION = []; session_destroy(); out(['ok' => true]); });
// 정기 비밀번호 변경(3개월)은 없앴습니다. 로그인마다 메일 인증 코드로 확인합니다. (mrs_user.pw_due_at 열은 쓰지 않고 남겨 둠)
route('GET', 'auth/me', function () { out(user_out(need_login())); });
route('POST', 'auth/password', function () use ($in) {
    $u = need_login();
    if (!password_verify((string)($in['current'] ?? ''), $u['password_hash'])) fail('현재 비밀번호가 올바르지 않습니다.');
    if ($e = pw_check((string)($in['new'] ?? ''))) fail($e);
    upd('mrs_user', ['password_hash' => password_hash($in['new'], PASSWORD_DEFAULT), 'must_change_pw' => 0, 'updated_at' => now()], $u['id']);
    audit('password.change', $u['username']);
    out(['ok' => true]);
});
route('GET', 'permissions', function () { need_login(); out(['permissions' => PERMISSIONS, 'roles' => ROLE_LABELS, 'role_defaults' => role_defaults()]); });
route('GET', 'users', function () { need_login(); out(array_map('user_out', all("SELECT * FROM mrs_user ORDER BY is_active DESC, id"))); });
function user_save($id, $in) {
    $me = need('user.manage');
    $role = $in['role'] ?? 'engineer';
    if (!isset(ROLE_LABELS[$role])) fail('알 수 없는 역할입니다.');
    $ov = []; foreach ((array)($in['overrides'] ?? []) as $k => $v) if (isset(PERMISSIONS[$k])) $ov[$k] = (bool)$v;
    $d = ['full_name' => s($in['full_name'] ?? '', 100), 'email' => s($in['email'] ?? '', 200), 'phone' => s($in['phone'] ?? '', 50), 'title' => s($in['title'] ?? '', 50),
        'role' => $role, 'permissions' => je((object)$ov), 'is_active' => b($in['is_active'] ?? true) ? 1 : 0, 'updated_at' => now()];
    if (array_key_exists('dept_id', $in)) { $dp = (int)$in['dept_id'] ?: null; if ($dp && !one("SELECT id FROM mrs_dept WHERE id=?", [$dp])) fail('부서를 찾을 수 없습니다.'); $d['dept_id'] = $dp; }
    if ($d['email'] && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) fail('이메일 형식이 올바르지 않습니다.');
    $pw = (string)($in['password'] ?? '');
    if ($id === null) {
        $un = s($in['username'] ?? '', 64);
        if (!preg_match('/^[A-Za-z0-9_.\-]{3,64}$/', $un)) fail('아이디는 영문/숫자 3자 이상이어야 합니다.');
        if (one("SELECT id FROM mrs_user WHERE username=?", [$un])) fail('이미 존재하는 아이디입니다.');
        if ($e = pw_check($pw)) fail('초기 ' . $e);
        $id = ins('mrs_user', $d + ['username' => $un, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_pw' => 1, 'created_at' => now()]);
        audit('user.create', $un);
    } else {
        $u = one("SELECT * FROM mrs_user WHERE id=?", [$id]); if (!$u) fail('사용자를 찾을 수 없습니다.', 404);
        if ((int)$u['id'] === (int)$me['id'] && ($role !== 'admin' || !$d['is_active'])) fail('본인의 관리자 권한/활성 상태는 변경할 수 없습니다.');
        if ((int)$u['is_active'] && !$d['is_active']) handover_main($u, (int)($in['to_user_id'] ?? 0)); // 비활성으로 바꿀 때도 정 고객을 넘김
        if ($pw !== '') { if ($e = pw_check($pw)) fail($e); $d['password_hash'] = password_hash($pw, PASSWORD_DEFAULT); $d['must_change_pw'] = 1; }
        upd('mrs_user', $d, $id);
        audit('user.update', $u['username']);
    }
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$id])));
}
/* ----- 부서 ----- */
function dept_list() { return array_map(function ($d) { return ['id' => (int)$d['id'], 'name' => $d['name'], 'sort_no' => (int)$d['sort_no'], 'users' => (int)val("SELECT COUNT(*) FROM mrs_user WHERE dept_id=? AND is_active=1", [$d['id']])]; }, all("SELECT * FROM mrs_dept ORDER BY sort_no, name")); }
route('GET', 'depts', function () { need_login(); out(dept_list()); });
// 부서 한 칸만 바꾸는 API (화면은 [수정] 창의 PUT users/{id} 를 쓰지만, 일괄 처리·자동화용으로 남겨 둡니다)
route('POST', 'users/(\d+)/dept', function ($id) use ($in) {
    need('user.manage'); if (!one("SELECT id FROM mrs_user WHERE id=?", [$id])) fail('사용자를 찾을 수 없습니다.', 404);
    $dp = (int)($in['dept_id'] ?? 0) ?: null; if ($dp && !one("SELECT id FROM mrs_dept WHERE id=?", [$dp])) fail('부서를 찾을 수 없습니다.');
    q("UPDATE mrs_user SET dept_id=? WHERE id=?", [$dp, $id]); audit('user.dept', "#$id", $dp ? (string)val("SELECT name FROM mrs_dept WHERE id=?", [$dp]) : '(없음)'); out(['ok' => true]);
});
route('POST', 'depts', function () use ($in) {
    need('user.manage'); $n = s($in['name'] ?? '', 100); if ($n === '') fail('부서 이름을 입력하세요.');
    if (one("SELECT id FROM mrs_dept WHERE name=?", [$n])) fail('이미 있는 부서입니다.');
    ins('mrs_dept', ['name' => $n, 'sort_no' => (int)($in['sort_no'] ?? 0), 'created_at' => now()]); audit('dept.create', $n); out(dept_list());
});
route('PUT', 'depts/(\d+)', function ($id) use ($in) {
    need('user.manage'); if (!one("SELECT id FROM mrs_dept WHERE id=?", [$id])) fail('부서를 찾을 수 없습니다.', 404);
    $n = s($in['name'] ?? '', 100); if ($n === '') fail('부서 이름을 입력하세요.');
    upd('mrs_dept', ['name' => $n, 'sort_no' => (int)($in['sort_no'] ?? 0)], $id); audit('dept.update', $n); out(dept_list());
});
route('DELETE', 'depts/(\d+)', function ($id) {
    need('user.manage'); $d = one("SELECT * FROM mrs_dept WHERE id=?", [$id]); if (!$d) fail('부서를 찾을 수 없습니다.', 404);
    q("UPDATE mrs_user SET dept_id=NULL WHERE dept_id=?", [$id]); q("DELETE FROM mrs_dept WHERE id=?", [$id]); audit('dept.delete', $d['name']); out(dept_list());
});
/* ----- 무시 규칙: 판정에서 뺄 진단 항목. 이 장비 전용(과거·이후 보고서 모두) 또는 모든 장비 ----- */
function ignore_out($r) {
    $e = $r['equipment_id'] ? one("SELECT e.name, c.name cname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id WHERE e.id=?", [$r['equipment_id']]) : null;
    return ['id' => (int)$r['id'], 'equipment_id' => $r['equipment_id'] ? (int)$r['equipment_id'] : null, 'equipment_name' => $e['name'] ?? '', 'customer_name' => $e['cname'] ?? '',
        'key' => $r['rule_key'], 'category' => $r['category'] ?: '', 'title' => $r['title'] ?: '', 'reason' => $r['reason'] ?: '', 'created_by' => user_name($r['created_by']), 'created_at' => substr((string)$r['created_at'], 0, 16)];
}
function ignore_changed($eid, $rid) {
    // 장비 현황(대시보드) 판정을 다시 계산하고, 보고서에서 눌렀으면 그 보고서를 다시 분석
    q("UPDATE mrs_log_file SET status=NULL" . ($eid ? " WHERE equipment_id=?" : ''), $eid ? [$eid] : []);
    if (!$rid || !($r = one("SELECT * FROM mrs_report WHERE id=?", [$rid])) || report_locked($r)) return; // 최종 확정·서명한 보고서는 그대로 둠
    // 무시 설정으로 사라진 육안 점검 제안은 '비정상' → '정상', 해제로 다시 생긴 제안은 '정상' → '비정상'
    $hints = function ($r) { $o = []; foreach ((array)jd($r['analysis'] ?? '', []) as $e => $a) $o[$e] = (array)($a['analysis']['visual_hints'] ?? []); return $o; };
    $before = $hints($r); run_analysis($r); $r = one("SELECT * FROM mrs_report WHERE id=?", [$rid]); $after = $hints($r);
    $vis = (array)jd($r['visual_inspection'], []); $n = 0;
    foreach ($before + $after as $e => $_) {
        foreach (array_diff_key($before[$e] ?? [], $after[$e] ?? []) as $k => $_) if (($vis[$e][$k] ?? '') === '비정상') { $vis[$e][$k] = '정상'; $n++; }
        foreach (array_diff_key($after[$e] ?? [], $before[$e] ?? []) as $k => $_) if (($vis[$e][$k] ?? '') === '정상') { $vis[$e][$k] = '비정상'; $n++; }
    }
    if ($n) upd('mrs_report', ['visual_inspection' => je((object)$vis)], $rid);
}
/* ----- 버전·펌웨어 기준 목록 (OS·SP·디스크·인터페이스). 모두 조회 가능, 바꾸기·업데이트는 관리자만 (자동으로 돌지 않음) ----- */
function fw_rules_changed($me, $what) {
    set_setting('os_risk_updated', now()); set_setting('os_risk_updated_by', $me['full_name'] ?: $me['username']);
    q("UPDATE mrs_log_file SET status=NULL"); audit('fwrule.' . $what, $what); // 대시보드 장비 판정 다시 계산
}
route('GET', 'fw-rules', function () {
    $me = need('report.view'); $at = get_setting('os_risk_updated', '');
    out(['rows' => array_map('os_risk_out', all("SELECT * FROM mrs_os_risk ORDER BY component, kind DESC, family, id")), 'updated_at' => $at, 'updated_by' => get_setting('os_risk_updated_by', ''),
        'stale' => !$at || $at < date('Y-m-d H:i:s', time() - 180 * 86400), 'can_edit' => is_admin_u($me), 'components' => FW_COMPONENTS, 'families' => OS_RISK_FAMILIES, 'seed_count' => count(os_risk_seed())]);
});
route('POST', 'fw-rules', function () use ($in) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 바꿀 수 있습니다.', 403);
    $id = ins('mrs_os_risk', os_risk_clean($in) + ['is_active' => 1, 'edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']]);
    fw_rules_changed($me, 'create'); out(os_risk_out(one("SELECT * FROM mrs_os_risk WHERE id=?", [$id])));
});
route('PUT', 'fw-rules/(\d+)', function ($id) use ($in) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 바꿀 수 있습니다.', 403);
    if (!one("SELECT id FROM mrs_os_risk WHERE id=?", [$id])) fail('항목을 찾을 수 없습니다.', 404);
    upd('mrs_os_risk', os_risk_clean($in) + ['is_active' => empty($in['inactive']) ? 1 : 0, 'edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']], (int)$id);
    fw_rules_changed($me, 'update'); out(os_risk_out(one("SELECT * FROM mrs_os_risk WHERE id=?", [$id])));
});
route('DELETE', 'fw-rules/(\d+)', function ($id) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 바꿀 수 있습니다.', 403);
    q("DELETE FROM mrs_os_risk WHERE id=?", [$id]); fw_rules_changed($me, 'delete'); out(['ok' => true]);
});
/* [기준 목록 업데이트] ① 프로그램에 든 기본 목록 적용 ② 파일(JSON) 가져오기 — 같은 줄(구성요소·계열·대상·버전·제목)은 고치고 없는 줄은 추가 */
route('POST', 'fw-rules/update', function () use ($in) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 업데이트할 수 있습니다.', 403);
    if (($in['mode'] ?? '') === 'seed') { $n = os_risk_seed_sync(); fw_rules_changed($me, 'seed'); out(['added' => $n, 'updated' => count(os_risk_seed()) - $n]); }
    $rows = $in['rows'] ?? null; if (!is_array($rows) || !$rows) fail('가져올 항목이 없습니다. MRS 에서 내보낸 JSON 파일인지 확인하세요.');
    if (count($rows) > 2000) fail('한 번에 2000줄까지 가져올 수 있습니다.');
    $clean = array_map(function ($r) { return os_risk_clean((array)$r); }, array_values($rows)); // 한 줄이라도 틀리면 아무것도 바꾸지 않음
    $add = 0; $chg = 0;
    if (!empty($in['replace'])) q("DELETE FROM mrs_os_risk");
    foreach ($clean as $c) {
        $ex = one("SELECT id FROM mrs_os_risk WHERE component=? AND kind=? AND family=? AND COALESCE(match_pat,'')=? AND COALESCE(ver_from,'')=? AND COALESCE(ver_to,'')=? AND COALESCE(title,'')=?",
            [$c['component'], $c['kind'], $c['family'], $c['match_pat'], $c['ver_from'], $c['ver_to'], $c['title']]);
        if ($ex) { upd('mrs_os_risk', $c + ['edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']], (int)$ex['id']); $chg++; }
        else { ins('mrs_os_risk', $c + ['is_active' => 1, 'edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']]); $add++; }
    }
    fw_rules_changed($me, 'import'); out(['added' => $add, 'updated' => $chg]);
});
/* 장비들의 최신 로그에서 읽은 버전 현황 (기준을 정할 때 참고, 관리자) */
route('GET', 'fw-rules/inventory', function () {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 볼 수 있습니다.', 403);
    $os = []; $sp = []; $dk = []; $ad = [];
    foreach (all("SELECT l.parsed FROM mrs_log_file l JOIN (SELECT MAX(id) m FROM mrs_log_file WHERE equipment_id IS NOT NULL AND kind IS NULL GROUP BY equipment_id) x ON x.m=l.id") as $l) {
        $p = jd($l['parsed'], []); $v = (string)($p['system']['os_version'] ?? ''); if ($v !== '') $os[$v] = ($os[$v] ?? 0) + 1;
        $fw = (array)($p['fw'] ?? []);
        foreach ((array)($fw['sp'] ?? []) as $x) { $k = $x['type'] . ' ' . $x['version']; $sp[$k] = ($sp[$k] ?? 0) + 1; }
        foreach ((array)($fw['disks'] ?? []) as $m => $vs) foreach ($vs as $fv => $n) $dk["$m $fv"] = ($dk["$m $fv"] ?? 0) + $n;
        foreach ((array)($fw['adapters'] ?? []) as $x) { $k = $x['desc'] . ' | ' . $x['fw']; $ad[$k] = ($ad[$k] ?? 0) + 1; }
    }
    foreach ([&$os, &$sp, &$dk, &$ad] as &$a) arsort($a);
    out(['os' => $os, 'sp' => $sp, 'disks' => $dk, 'adapters' => array_slice($ad, 0, 100, true)]);
});
route('GET', 'ignore-rules', function () {
    need('report.view'); $eid = (int)g('equipment_id', 0);
    out(array_map('ignore_out', all("SELECT * FROM mrs_ignore_rule" . ($eid ? " WHERE equipment_id=? OR equipment_id IS NULL" : '') . " ORDER BY id DESC", $eid ? [$eid] : [])));
});
route('POST', 'ignore-rules', function () use ($in) {
    $me = need('report.edit'); $eid = (int)($in['equipment_id'] ?? 0) ?: null;
    if ($eid && !one("SELECT id FROM mrs_equipment WHERE id=?", [$eid])) fail('장비를 찾을 수 없습니다.', 404);
    if (!$eid && !is_admin_u($me)) fail('모든 장비에 적용하는 무시 규칙은 관리자만 만들 수 있습니다.', 403);
    $key = s($in['key'] ?? '', 300); if ($key === '') $key = finding_key(['category' => $in['category'] ?? '', 'title' => $in['title'] ?? '']);
    if ($key === '|') fail('무시할 항목을 고르세요.');
    $ex = one("SELECT id FROM mrs_ignore_rule WHERE rule_key=? AND " . ($eid ? "equipment_id=?" : "equipment_id IS NULL"), $eid ? [$key, $eid] : [$key]);
    if (!$ex) ins('mrs_ignore_rule', ['equipment_id' => $eid, 'rule_key' => $key, 'category' => s($in['category'] ?? '', 50), 'title' => s($in['title'] ?? '', 300),
        'reason' => s($in['reason'] ?? '', 500), 'created_by' => $me['id'], 'created_at' => now()]);
    audit('ignore.create', s($in['title'] ?? $key, 150), $eid ? "equipment $eid" : '모든 장비');
    ignore_changed($eid, (int)($in['report_id'] ?? 0)); out(['ok' => true]);
});
route('DELETE', 'ignore-rules/(\d+)', function ($id) {
    $me = need('report.edit'); $r = one("SELECT * FROM mrs_ignore_rule WHERE id=?", [$id]); if (!$r) fail('규칙을 찾을 수 없습니다.', 404);
    if (!$r['equipment_id'] && !is_admin_u($me)) fail('모든 장비에 적용된 무시 규칙은 관리자만 해제할 수 있습니다.', 403);
    q("DELETE FROM mrs_ignore_rule WHERE id=?", [$id]); audit('ignore.delete', $r['title'] ?: $r['rule_key']);
    ignore_changed($r['equipment_id'] ? (int)$r['equipment_id'] : null, (int)g('report_id', 0)); out(['ok' => true]);
});
/* ----- 팀 = 같은 부서. 관리자는 전체, 팀장(역할)은 본인 부서 사람들을 관리합니다 ----- */
function is_admin_u($u) { return $u['role'] === 'admin' || in_array('user.manage', $u['perms'], true); }
function is_leader_u($u) { return $u['role'] === 'manager'; }
function team_ids($uid) { $d = (int)val("SELECT dept_id FROM mrs_user WHERE id=?", [(int)$uid]); return $d ? array_map('intval', array_column(all("SELECT id FROM mrs_user WHERE dept_id=? AND id<>?", [$d, (int)$uid]), 'id')) : []; }
function can_manage_user($me, $tid) {
    if (!$tid) return false;
    if (is_admin_u($me) || (int)$tid === (int)$me['id']) return true;
    return is_leader_u($me) && in_array((int)$tid, team_ids($me['id']), true);
}
/* 현황을 볼 수 있는 사용자: 관리자 = 전체(null), 팀장 = 본인+같은 부서, 그 외 = 본인 */
function visible_user_ids($me) { if (is_admin_u($me)) return null; return is_leader_u($me) ? array_merge([(int)$me['id']], team_ids($me['id'])) : [(int)$me['id']]; }
route('POST', 'users', function () use ($in) { user_save(null, $in); });
/* 엔지니어 서명 이미지: 관리자(사용자 관리 권한) 또는 본인이 올리고 지웁니다. 양식의 서명 칸에서 '서명 이미지 넣기'를 켜면 보고서에 들어갑니다 */
function sign_target($id) {
    $me = need_login(); $u = one("SELECT * FROM mrs_user WHERE id=?", [$id]); if (!$u) fail('사용자를 찾을 수 없습니다.', 404);
    if ((int)$me['id'] !== (int)$id && !in_array('user.manage', effective_perms($me), true)) fail('본인 서명만 바꿀 수 있습니다.', 403);
    return $u;
}
route('POST', 'users/(\d+)/sign', function ($id) {
    $u = sign_target($id); $rel = store_image(upload_list('file')[0] ?? null, 'signs', 'u' . (int)$id, 600, 240);
    if ($old = user_sign_path($u)) @unlink($old);
    upd('mrs_user', ['sign_file' => $rel, 'updated_at' => now()], $id); audit('user.sign', $u['username'], '서명 이미지 등록');
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$id])));
});
route('DELETE', 'users/(\d+)/sign', function ($id) {
    $u = sign_target($id); if ($old = user_sign_path($u)) @unlink($old);
    upd('mrs_user', ['sign_file' => null, 'updated_at' => now()], $id); audit('user.sign', $u['username'], '서명 이미지 삭제');
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$id])));
});
route('GET', 'users/(\d+)/sign', function ($id) {
    need_login(); $p = user_sign_path(one("SELECT sign_file FROM mrs_user WHERE id=?", [$id])); if (!$p) fail('등록된 서명이 없습니다.', 404);
    send_file($p, 'sign.' . pathinfo($p, PATHINFO_EXTENSION), substr($p, -4) === '.jpg' ? 'image/jpeg' : 'image/png', true);
});
route('PUT', 'users/(\d+)', function ($id) use ($in) { user_save((int)$id, $in); });
route('DELETE', 'users/(\d+)', function ($id) use ($in) {
    $me = need('user.manage');
    $u = one("SELECT * FROM mrs_user WHERE id=?", [$id]); if (!$u) fail('사용자를 찾을 수 없습니다.', 404);
    if ((int)$u['id'] === (int)$me['id']) fail('본인 계정은 삭제할 수 없습니다.');
    if ($u['role'] === 'admin' && !val("SELECT COUNT(*) FROM mrs_user WHERE role='admin' AND is_active=1 AND id<>?", [$id])) fail('마지막 관리자는 삭제할 수 없습니다.');
    handover_main($u, (int)($in['to_user_id'] ?? 0));
    // 진행 중이 아닌 보고서의 담당 엔지니어 기록은 비우고 계정만 삭제
    q("UPDATE mrs_report SET engineer_id=NULL WHERE engineer_id=?", [$id]);
    q("DELETE FROM mrs_customer_assign WHERE user_id=?", [$id]);
    q("DELETE FROM mrs_user WHERE id=?", [$id]);
    audit('user.delete', $u['username']);
    out(['ok' => true]);
});
function transfer_main($from, $to, $only = [], $reports = false) {
    $n = 0;
    foreach (all("SELECT * FROM mrs_customer_assign WHERE user_id=? AND kind='main'", [$from['id']]) as $a) {
        if ($only && !in_array((int)$a['customer_id'], $only, true)) continue;
        assign_set((int)$a['customer_id'], (int)$to['id']); $n++;
    }
    if ($reports) q("UPDATE mrs_report SET engineer_id=? WHERE engineer_id=? AND status NOT IN ('completed','sent')", [$to['id'], $from['id']]);
    audit('assign.transfer', $from['username'] . ' → ' . $to['username'], "{$n}개 고객");
    return $n;
}
/* 퇴사·비활성: 정 고객이 있으면 받을 사람을 꼭 정해야 합니다 (빠뜨려 방치되는 고객이 없게) */
function handover_main($u, $toId) {
    $cnt = (int)val("SELECT COUNT(*) FROM mrs_customer_assign WHERE user_id=? AND kind='main'", [$u['id']]);
    if (!$cnt) return 0;
    $to = $toId ? one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [(int)$toId]) : null;
    if (!$to || (int)$to['id'] === (int)$u['id']) fail("이 사용자는 정 담당 고객이 {$cnt}곳 있습니다. 고객을 넘겨받을 사용자를 고르세요.", 409);
    return transfer_main($u, $to, [], true);
}
/* 담당 고객 이관: 한 사용자의 정/부 배정을 다른 사용자에게 옮깁니다. 보고서·로그·장비는 고객에 붙어 있어 그대로 유지됩니다. */
route('POST', 'users/(\d+)/transfer', function ($id) use ($in) {
    $me = need_login(); $from = one("SELECT * FROM mrs_user WHERE id=?", [$id]); $to = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [(int)($in['to_user_id'] ?? 0)]);
    if (!$from || !$to) fail('사용자를 찾을 수 없습니다.', 404);
    if (!can_manage_user($me, $from['id']) || !can_manage_user($me, $to['id'])) fail('담당 이관은 관리자, 또는 같은 부서 안에서 팀장만 할 수 있습니다.', 403);
    if ((int)$from['id'] === (int)$to['id']) fail('같은 사용자입니다.');
    out(['moved' => transfer_main($from, $to, array_map('intval', (array)($in['customer_ids'] ?? [])), b($in['reports'] ?? false))]);
});
route('GET', 'audit', function () {
    need('user.manage');
    $p = []; $w = period_where('at', $p);
    $rows = all("SELECT * FROM mrs_audit_log WHERE 1=1$w ORDER BY id DESC LIMIT " . min(500, max(1, (int)g('limit', 100))), $p);
    out(array_map(function ($r) { return ['at' => str_replace(' ', 'T', $r['at']), 'user' => $r['user_name'] ?: '-', 'action' => $r['action'], 'target' => $r['target'] ?: '', 'detail' => $r['detail'] ?: '']; }, $rows));
});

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
    $u = need('customer.view'); $uid = (int)$u['id']; $kw = trim((string)g('q')); $scope = g('scope', 'mine'); $p = []; $w = [];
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
    $eq = []; foreach (all("SELECT customer_id, SUM(CASE WHEN disposed_at IS NULL THEN 1 ELSE 0 END) act, SUM(CASE WHEN disposed_at IS NULL THEN 0 ELSE 1 END) disp, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NULL AND equip_class='percall' THEN 1 ELSE 0 END) pc, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NULL AND equip_class='adhoc' THEN 1 ELSE 0 END) ah, SUM(CASE WHEN disposed_at IS NULL AND maint_off_at IS NOT NULL THEN 1 ELSE 0 END) mo FROM mrs_equipment WHERE {$cf('customer_id')} GROUP BY customer_id") as $e) $eq[$e['customer_id']] = $e;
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
            'equipment_count' => (int)($eq[$c['id']]['act'] ?? 0), 'percall_count' => (int)($eq[$c['id']]['pc'] ?? 0), 'adhoc_count' => (int)($eq[$c['id']]['ah'] ?? 0), 'maint_off_count' => (int)($eq[$c['id']]['mo'] ?? 0), 'disposed_count' => (int)($eq[$c['id']]['disp'] ?? 0), 'contact_count' => $cc[$c['id']] ?? 0, 'report_count' => $rc[$c['id']] ?? 0,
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
    foreach (array_merge(all("SELECT stored_path FROM mrs_log_file WHERE customer_id=?", [$id]), all("SELECT stored_path FROM mrs_perf_archive WHERE customer_id=?", [$id])) as $l) if ($l['stored_path']) @unlink(data_dir() . '/' . $l['stored_path']);
    q("DELETE FROM mrs_ignore_rule WHERE equipment_id IN (SELECT id FROM mrs_equipment WHERE customer_id=?)", [$id]);
    q("DELETE FROM mrs_perf_archive WHERE customer_id=?", [$id]); q("DELETE FROM mrs_customer_form WHERE customer_id=?", [$id]);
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
// 장비 구분: 유지보수 대상장비(기본) / 퍼콜(per-call) 대상장비 / 임의 장비
const EQ_CLASSES = ['maint' => '유지보수 대상장비', 'percall' => '퍼콜 대상장비', 'adhoc' => '임의 장비'];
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
route('POST', 'customers/(\d+)/equipment', function ($cid) use ($in) { need('equipment.edit'); customer_out($cid); $d = eq_data($in); eq_site_check($d, $cid); $d['equip_class'] = $d['equip_class'] ?? 'maint'; $id = ins('mrs_equipment', $d + ['customer_id' => (int)$cid, 'created_at' => now(), 'updated_at' => now()]); audit_eq('equipment.create', $id, $d['name'], EQ_CLASSES[$d['equip_class']]); out(eq_out(one("SELECT * FROM mrs_equipment WHERE id=?", [$id]))); });
function eq_site_check($d, $cid) { if (!empty($d['site_id']) && !site_get($d['site_id'], (int)$cid)) fail('이 고객의 사이트가 아닙니다.'); }
route('PUT', 'equipment/(\d+)', function ($id) use ($in) { need('equipment.edit'); if (!($e0 = one("SELECT id, customer_id FROM mrs_equipment WHERE id=?", [$id]))) fail('장비를 찾을 수 없습니다.', 404); $d = eq_data($in); eq_site_check($d, $e0['customer_id']); upd('mrs_equipment', $d + ['updated_at' => now()], $id); audit_eq('equipment.update', $id, $d['name'], isset($d['equip_class']) ? '구분: ' . EQ_CLASSES[$d['equip_class']] : ''); out(eq_out(one("SELECT * FROM mrs_equipment WHERE id=?", [$id]))); });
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
    q("DELETE FROM mrs_ignore_rule WHERE equipment_id=?", [$id]); // 이 장비 전용 무시 규칙도 함께 (전체 규칙은 그대로)
    q("DELETE FROM mrs_equipment WHERE id=?", [$id]); audit_eq('equipment.delete', $id, $e['name']); out(['ok' => true, 'deleted' => true]);
});

/* ===== 로그 (드래그&드롭 업로드 · 장비별/시점별 보관) ===== */
function log_out($lg, $names = []) {
    $p = jd($lg['parsed'], []); $a = $p ? analyze([], $p, log_extra_findings($p)) : null; $sys = (array)($p['system'] ?? []);
    return ['id' => (int)$lg['id'], 'customer_id' => (int)$lg['customer_id'], 'equipment_id' => $lg['equipment_id'] === null ? null : (int)$lg['equipment_id'],
        'equipment_name' => $names[$lg['equipment_id']] ?? '', 'collected_at' => substr($lg['collected_at'], 0, 16), 'collected_src' => (string)($lg['collected_src'] ?? ''), 'collected_known' => (string)($lg['collected_src'] ?? '') !== '', 'uploaded_at' => substr($lg['created_at'], 0, 16),
        'past' => isset($lg['used_report_id']) && $lg['used_report_id'] !== null, 'raw_purge_at' => !empty($lg['used_at']) && ($lg['stored_path'] ?? '') !== '' ? date('Y-m-d', strtotime($lg['used_at'] . ' +1 year')) : null, 'raw_gone' => ($lg['stored_path'] ?? '') === '',
        'used_report' => !empty($lg['used_report_id']) ? ['id' => (int)$lg['used_report_id'], 'no' => $lg['used_report_no'] ?? ''] : null,
        'original_name' => $lg['original_name'], 'size_bytes' => (int)$lg['size_bytes'], 'note' => $lg['note'] ?: '', 'etc' => ($lg['kind'] ?? '') === 'etc',
        'summary' => ['model' => $sys['model'] ?? null, 'os_version' => $sys['os_version'] ?? null, 'aggregates' => count($p['aggregates'] ?? []), 'volumes' => count($p['volumes'] ?? []),
            'failed_disks' => count($p['disks']['failed'] ?? []), 'events' => ['emergency' => $p['events']['emergency'] ?? 0, 'alert' => $p['events']['alert'] ?? 0, 'error' => $p['events']['error'] ?? 0],
            'status' => $a['status'] ?? 'normal', 'score' => $a['score'] ?? null]];
}
function eq_names($cid) { $n = []; foreach (all("SELECT id, name, disposed_at FROM mrs_equipment WHERE customer_id=?", [$cid]) as $e) $n[$e['id']] = $e['name'] . ($e['disposed_at'] ? ' (파기)' : ''); return $n; }
function upload_list($key) {
    $f = $_FILES[$key] ?? null; if (!$f) return [];
    if (!is_array($f['name'])) return [$f];
    $out = []; foreach ($f['name'] as $i => $n) $out[] = ['name' => $n, 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    return $out;
}
function upload_err($e) { return [UPLOAD_ERR_INI_SIZE => '서버 업로드 한도(upload_max_filesize)를 넘었습니다.', UPLOAD_ERR_FORM_SIZE => '파일이 너무 큽니다.', UPLOAD_ERR_PARTIAL => '업로드가 중간에 끊겼습니다.', UPLOAD_ERR_NO_FILE => '파일이 없습니다.'][$e] ?? "업로드 오류($e)"; }
route('POST', 'customers/(\d+)/logs', function ($cid) {
    need('log.upload'); $cust = customer_out($cid);
    $files = upload_list('files'); if (!$files) fail('업로드할 파일이 없습니다. (서버 post_max_size 한도를 넘었을 수 있습니다)');
    // 여러 장비 로그를 한꺼번에 넣으면 구분할 수 없으므로, 로그는 항상 장비를 정해서 올립니다.
    $eid = (int)($_POST['equipment_id'] ?? 0) ?: null;
    if (!$eid) fail('로그를 넣을 장비를 먼저 선택하세요. (장비별로 따로 올려야 정확히 분석됩니다)');
    $eqRow = one("SELECT * FROM mrs_equipment WHERE id=? AND customer_id=?", [$eid, $cid]);
    if (!$eqRow) fail('해당 고객의 장비가 아닙니다.');
    if ($eqRow['disposed_at']) fail('파기된 장비에는 로그를 올릴 수 없습니다.');
    // 수집 일시: 파일 내용(PuTTY 헤더·date 출력·AutoSupport)이 우선. 없으면 엔지니어가 넣은 값, 그것도 없으면 '확인 안 됨'(빈 근거)으로 둠
    $inAt = trim((string)($_POST['collected_at'] ?? '')); $inTs = $inAt !== '' ? strtotime($inAt) : false; $ts = time();
    $note = s($_POST['note'] ?? '', 500); $ids = []; $warn = []; $chk = []; $dup = []; $force = b($_POST['force_dup'] ?? false);
    protect_dir(data_dir() . '/logs');
    foreach ($files as $f) {
        if ($f['error'] !== UPLOAD_ERR_OK) fail($f['name'] . ': ' . upload_err($f['error']));
        if ($f['size'] > 200 * 1048576) fail($f['name'] . ': 200MB 를 초과합니다.', 413);
        $data = (string)file_get_contents($f['tmp_name']);
        // 같은 장비에 내용이 똑같은 로그가 이미 있으면 새로 보관하지 않고 그 로그를 돌려줌
        // (사용자가 '그래도 새로 보관'을 고르면 force_dup=1 로 다시 올림)
        $same = $force ? null : one("SELECT id FROM mrs_log_file WHERE equipment_id=? AND sha256=? ORDER BY id DESC LIMIT 1", [$eid, hash('sha256', $data)]);
        if ($same) { $ids[] = (int)$same['id']; $dup[(int)$same['id']] = $f['name']; continue; }
        // 사진·문서 등 로그가 아닌 파일은 '기타 파일'로 보관만 (분석·보고서 자동 선택에서 빠짐)
        $etc = !is_log_name($f['name']);
        $parsed = $etc ? ['system' => []] : parse_file($f['name'], $data); $sys = (array)$parsed['system'];
        $target = $eid;
        // 로그 시리얼이 고른 장비와 다르면: 같은 시리얼을 가진 다른 장비(다른 고객 포함)를 찾아 옮기기를 권하고, 없으면 시리얼 갱신을 권합니다
        $ser = explode(' / ', $sys['serial'] ?? '')[0]; $sc = $etc ? null : serial_check($ser, $eqRow);
        if (!$eqRow['serial'] && $ser) { upd('mrs_equipment', ['serial' => mb_substr($sys['serial'], 0, 200), 'updated_at' => now()], $eid); $eqRow['serial'] = $sys['serial']; } // 비어 있으면 로그 값으로 채움
        $lt = $etc ? null : ($parsed['log_time'] ?? null);
        if ($lt) { $when = $lt['at']; $src = $lt['src']; } elseif ($inTs) { $when = date('Y-m-d H:i:s', $inTs); $src = 'input'; } else { $when = now(); $src = ''; }
        if (!$lt && !$etc) $warn[] = "{$f['name']}: 파일 내용에서 수집 일자(PuTTY 헤더·date 출력·AutoSupport 시각)를 찾지 못했습니다." . ($src ? ' 입력한 수집 일시로 기록했습니다.' : ' 보관함에서 수집 일자를 직접 넣어 주세요.');
        $rel = "logs/c$cid/" . ($target ? "e$target" : 'unassigned') . '/' . date('Ymd_His', $ts);
        $dir = data_dir() . '/' . $rel; if (!is_dir($dir)) mkdir($dir, 0755, true);
        $name = safe_name($f['name']); $k = 1; $base = $name;
        while (is_file("$dir/$name")) $name = pathinfo($base, PATHINFO_FILENAME) . '_' . (++$k) . (pathinfo($base, PATHINFO_EXTENSION) ? '.' . pathinfo($base, PATHINFO_EXTENSION) : '');
        if (!move_uploaded_file($f['tmp_name'], "$dir/$name") && !rename($f['tmp_name'], "$dir/$name")) fail('파일을 저장할 수 없습니다. data 폴더 쓰기 권한을 확인하세요.', 500);
        $ids[] = ins('mrs_log_file', ['customer_id' => (int)$cid, 'equipment_id' => $target, 'collected_at' => $when, 'collected_src' => $src, 'original_name' => mb_substr($f['name'], 0, 300), 'stored_path' => "$rel/$name",
            'size_bytes' => strlen($data), 'sha256' => hash('sha256', $data), 'parsed' => $etc ? '' : je($parsed), 'kind' => $etc ? 'etc' : null, 'status' => $etc ? 'etc' : null, 'note' => $note, 'uploaded_by' => me()['id'], 'created_at' => now(), 'updated_at' => now()]);
        if (!$etc) log_stat_fill('id=?', [end($ids)]);
        if ($sc) { $chk[end($ids)] = $sc + ['file' => $f['name']]; $warn[] = "{$f['name']}: 로그 시리얼($ser)이 고른 장비 '{$eqRow['name']}'의 시리얼과 다릅니다."; }
        if (!empty($parsed['access'])) eq_access_fill($target, $parsed['access']);
    }
    audit('log.upload', $cust['name'], implode(', ', array_column($files, 'name')));
    $names = eq_names($cid);
    $res = array_map(function ($id) use ($names, $chk, $dup) { return log_out(one("SELECT l.*, r.report_no used_report_no FROM mrs_log_file l LEFT JOIN mrs_report r ON r.id=l.used_report_id WHERE l.id=?", [$id]), $names) + (isset($chk[$id]) ? ['serial_check' => $chk[$id]] : []) + (isset($dup[$id]) ? ['duplicate' => $dup[$id]] : []); }, $ids);
    if ($warn && $res) $res[0]['warnings'] = $warn;
    out($res);
});
/* 로그로 분석할 파일인지 (확장자 기준). 아니면 기타 파일 */
function is_log_name($n) { return !preg_match('/\.[A-Za-z0-9]{1,5}$/', $n) || preg_match('/\.(txt|log|out|text|zip|gz|tgz|tar|asup|cfg|conf)$/i', $n); }
function serial_check($ser, $eq) {
    if (!$ser || !$eq['serial'] || strpos((string)$eq['serial'], $ser) !== false) return null;
    $like = '%' . str_replace(['%', '_', '\\'], '', $ser) . '%'; // 시리얼은 영문·숫자라 LIKE 특수문자는 뺍니다
    $m = one("SELECT e.id, e.name, e.serial, e.customer_id, c.name cname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id WHERE e.id<>? AND e.disposed_at IS NULL AND e.serial LIKE ? ORDER BY e.customer_id=? DESC LIMIT 1", [$eq['id'], $like, $eq['customer_id']]);
    return ['log_serial' => $ser, 'equipment_id' => (int)$eq['id'], 'equipment' => $eq['name'], 'equipment_serial' => $eq['serial'],
        'match' => $m ? ['equipment_id' => (int)$m['id'], 'equipment' => $m['name'], 'serial' => $m['serial'], 'customer_id' => (int)$m['customer_id'], 'customer' => $m['cname'], 'other_customer' => (int)$m['customer_id'] !== (int)$eq['customer_id']] : null];
}
/* 고객 로그 목록 (past: [로그 초기화]로 지난 점검이 된 로그, used_report: 초기화한 보고서, used_in: 이 로그를 실제로 분석에 쓴 보고서) */
route('GET', 'customers/(\d+)/logs', function ($cid) {
    need('customer.view'); $sql = "SELECT l.*, r.report_no used_report_no FROM mrs_log_file l LEFT JOIN mrs_report r ON r.id=l.used_report_id WHERE l.customer_id=?"; $p = [$cid];
    if (!g('disposed')) $sql .= " AND (l.equipment_id IS NULL OR l.equipment_id NOT IN (SELECT id FROM mrs_equipment WHERE disposed_at IS NOT NULL))";
    if ($e = (int)g('equipment_id', 0)) { $sql .= " AND l.equipment_id=?"; $p[] = $e; }
    if (g('state') === 'cur') $sql .= ' AND l.used_report_id IS NULL'; elseif (g('state') === 'past') $sql .= ' AND l.used_report_id IS NOT NULL';
    $sql .= log_period_where($p);
    $names = eq_names($cid);
    // per_eq=N: 장비마다 최근 N건씩 한 번에 (보고서 생성 3단계의 '지난 점검 로그'를 장비 수만큼 따로 부르지 않게)
    $per = max(0, min(200, (int)g('per_eq', 0)));
    $rows = all("$sql ORDER BY l.collected_at DESC, l.id DESC LIMIT " . ($per ? 5000 : 500), $p);
    if ($per) { $cnt = []; $rows = array_values(array_filter($rows, function ($l) use (&$cnt, $per) { $k = (int)$l['equipment_id']; $cnt[$k] = ($cnt[$k] ?? 0) + 1; return $cnt[$k] <= $per; })); }
    $used = log_used_in(array_column($rows, 'id'));
    out(array_map(function ($l) use ($names, $used) { return log_out($l, $names) + ['used_in' => $used[(int)$l['id']] ?? []]; }, $rows));
});
/* 전체 고객의 최근 로그 (대시보드 '보관 로그' 카드) */
route('GET', 'logs-recent', function () {
    need('customer.view'); log_stat_fill();
    $lim = max(1, min(1000, (int)g('limit', 300))); $p = []; $w = log_period_where($p);
    out(array_map(function ($l) { return ['id' => (int)$l['id'], 'customer_id' => (int)$l['customer_id'], 'customer_name' => $l['customer_name'] ?? '', 'equipment_name' => $l['equipment_name'] ?? '',
        'original_name' => $l['original_name'], 'collected_at' => substr($l['collected_at'], 0, 16), 'status' => $l['status'] ?: 'normal']; },
        all("SELECT l.id, l.customer_id, l.original_name, l.collected_at, l.status, c.name customer_name, e.name equipment_name FROM mrs_log_file l
            LEFT JOIN mrs_customer c ON c.id=l.customer_id LEFT JOIN mrs_equipment e ON e.id=l.equipment_id WHERE 1=1$w ORDER BY l.collected_at DESC, l.id DESC LIMIT $lim", $p)));
});
/* 목록 기간: 기본은 최근 3개월(KEEP_MONTHS). period=all 이면 전체, date_from·date_to 로 지난 자료 조회.
   날짜만('YYYY-MM-DD') 넣은 열과 시각까지 넣은 열 모두 맞도록 '>= 시작일' AND '< 끝날 다음날' 로 비교합니다. */
const KEEP_MONTHS = 3;
function keep_from() { return date('Y-m-d', strtotime('-' . KEEP_MONTHS . ' months')); }
function is_ymd($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($d, 0, 10)); }
function period_where($col, &$p) {
    if (g('period') === 'all') return '';
    $f = (string)g('date_from', ''); $t = (string)g('date_to', ''); $w = '';
    if (!is_ymd($f) && !is_ymd($t) && g('period') !== 'custom') $f = keep_from();
    if (is_ymd($f)) { $w .= " AND $col>=?"; $p[] = substr($f, 0, 10); }
    if (is_ymd($t)) { $w .= " AND $col<?"; $p[] = date('Y-m-d', strtotime(substr($t, 0, 10) . ' +1 day')); }
    return $w;
}
/* 로그 목록 기간: 수집 일자(파일 안 날짜) 또는 올린 날짜가 기간 안이면 보여 줌. 기본 보기(최근 3개월)에서는 아직 초기화 안 한 '이번 점검' 로그를 날짜와 상관없이 항상 보여 줌.
   (수집 일자가 오래된 로그 — 예: 2024년에 받아 둔 로그를 이번에 올림 — 가 보관함에서 안 보이던 문제) */
function log_period_where(&$p) {
    $pa = []; $wa = period_where('l.collected_at', $pa); if ($wa === '') return '';
    $pb = []; $wb = period_where('l.created_at', $pb);
    $or = '(' . substr($wa, 5) . ') OR (' . substr($wb, 5) . ')' . (period_is_default() ? ' OR l.used_report_id IS NULL' : '');
    array_push($p, ...$pa, ...$pb); return " AND ($or)";
}
/* 기본(최근 N개월) 보기인지: 진행 중 보고서는 날짜와 상관없이 보여 주려고 씀 */
function period_is_default() { return g('period') !== 'all' && g('period') !== 'custom' && !is_ymd((string)g('date_from', '')) && !is_ymd((string)g('date_to', '')); }
function log_get($id) { $l = one("SELECT * FROM mrs_log_file WHERE id=?", [$id]); if (!$l) fail('로그를 찾을 수 없습니다.', 404); return $l; }
route('GET', 'logs/(\d+)', function ($id) { need('customer.view'); $l = log_get($id); $d = log_out($l, eq_names($l['customer_id'])); $p = log_parsed($l); $d['parsed'] = $p; $d['analysis'] = analyze([], $p, log_extra_findings($p));
    out($d); });
route('PATCH', 'logs/(\d+)', function ($id) {
    need('log.upload'); $l = log_get($id); $eid = (int)g('equipment_id', 0) ?: null;
    if ($eid && !one("SELECT id FROM mrs_equipment WHERE id=? AND customer_id=?", [$eid, $l['customer_id']])) fail('해당 고객의 장비가 아닙니다.');
    upd('mrs_log_file', ['equipment_id' => $eid, 'updated_at' => now()], $id); out(log_out(log_get($id), eq_names($l['customer_id'])));
});
/* 로그 수집 일시를 엔지니어가 직접 넣음 (파일 안에 날짜가 없을 때). 이 로그를 쓴 보고서의 점검일도 다시 맞춤 */
route('POST', 'logs/(\d+)/collected', function ($id) use ($in) {
    need('log.upload'); $l = log_get($id); $at = trim(s($in['collected_at'] ?? '', 30)); $ts = $at !== '' ? strtotime($at) : false;
    if (!$ts) fail('수집 일시를 넣어 주세요.');
    q("UPDATE mrs_log_file SET collected_at=?, collected_src='input', updated_at=? WHERE id=?", [date('Y-m-d H:i:s', $ts), now(), $id]);
    foreach (all("SELECT r.id FROM mrs_report_log_used u JOIN mrs_report r ON r.id=u.report_id WHERE u.log_id=? AND r.report_type<>'workplan' AND COALESCE(r.inspection_src,'')<>'input'", [$id]) as $r) report_date_from_logs((int)$r['id']);
    audit('log.collected', $l['original_name'], date('Y-m-d H:i', $ts)); out(['ok' => true]);
});
/* 지난 점검 로그를 다시 이번 점검 로그로 (같은 파일을 다시 넣었을 때) */
route('POST', 'logs/(\d+)/reuse', function ($id) {
    need('log.upload'); $l = log_get($id); q("UPDATE mrs_log_file SET used_report_id=NULL, used_at=NULL WHERE id=?", [$id]); audit('log.reuse', $l['original_name']); out(['ok' => true]);
});
/* 시리얼이 다른 장비의 로그를 맞는 장비로 옮깁니다 (다른 고객의 장비여도 됨) */
route('POST', 'logs/(\d+)/move', function ($id) use ($in) {
    need('log.upload'); $l = log_get($id); $e = one("SELECT * FROM mrs_equipment WHERE id=? AND disposed_at IS NULL", [(int)($in['equipment_id'] ?? 0)]);
    if (!$e) fail('옮길 장비를 찾을 수 없습니다.', 404);
    upd('mrs_log_file', ['customer_id' => (int)$e['customer_id'], 'equipment_id' => (int)$e['id'], 'updated_at' => now()], $id);
    audit('log.move', $l['original_name'], (string)val("SELECT name FROM mrs_customer WHERE id=?", [$e['customer_id']]) . ' · ' . $e['name']);
    out(log_out(log_get($id), eq_names($e['customer_id'])));
});
/* 컨트롤러 교체 등으로 바뀐 시리얼을 로그 값으로 갱신 */
route('POST', 'equipment/(\d+)/serial', function ($id) use ($in) {
    need('equipment.edit'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$id]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    $ser = trim(s($in['serial'] ?? '', 200)); if ($ser === '') fail('시리얼을 입력하세요.');
    upd('mrs_equipment', ['serial' => $ser, 'updated_at' => now()], $id); audit_eq('equipment.serial', $e['id'], $e['name'], ($e['serial'] ?: '(없음)') . ' → ' . $ser);
    out(['ok' => true, 'serial' => $ser]);
});
route('GET', 'logs/(\d+)/download', function ($id) { need('customer.view'); $l = log_get($id); if ($l['stored_path'] === '') fail('보관 기간(지난 점검 1년)이 지났거나 계약 종료로 원본 파일을 정리한 로그입니다. 분석 결과만 남아 있습니다.', 410); send_file(data_dir() . '/' . $l['stored_path'], $l['original_name']); });
/* 고객 로그 한꺼번에 삭제: ids(고른 로그) 또는 scope=past(보고서에 쓴 지난 점검 로그 전부)·all(이 고객 로그 전부). 이미 만든 보고서 파일은 그대로 남습니다 */
route('POST', 'customers/(\d+)/logs/delete', function ($cid) use ($in) {
    need('log.delete'); $c = one("SELECT name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $scope = (string)($in['scope'] ?? ''); $p = [$cid];
    if ($scope === 'all') $w = '';
    elseif ($scope === 'past') $w = ' AND l.used_report_id IS NOT NULL';
    else { $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? [])))); if (!$ids) fail('삭제할 로그를 고르세요.'); $w = ' AND l.id IN (' . implode(',', array_slice($ids, 0, 1000)) . ')'; }
    $rows = all("SELECT l.id, l.stored_path FROM mrs_log_file l WHERE l.customer_id=?$w", $p);
    foreach ($rows as $l) { if ($l['stored_path'] !== '') @unlink(data_dir() . '/' . $l['stored_path']); q("DELETE FROM mrs_report_log WHERE log_id=?", [$l['id']]); q("DELETE FROM mrs_report_log_used WHERE log_id=?", [$l['id']]); q("DELETE FROM mrs_log_file WHERE id=?", [$l['id']]); }
    audit('log.delete_bulk', $c['name'], ($scope ?: 'selected') . ' ' . count($rows) . '건');
    out(['deleted' => count($rows)]);
});
/* 고른 이번 점검 로그를 보고서 없이 '지난 점검'으로 (지우지 않음). undo=1 이면 고른 지난 점검 로그를 이번 점검으로 */
route('POST', 'customers/(\d+)/logs/archive', function ($cid) use ($in) {
    $me = need('log.upload'); $c = one("SELECT name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    if (!can_archive_logs($me, $cid)) fail('이 고객의 정 담당자, 그 팀장, 관리자만 할 수 있습니다.', 403);
    $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? [])))); if (!$ids) fail('로그를 고르세요.');
    $w = 'customer_id=? AND id IN (' . implode(',', array_slice($ids, 0, 1000)) . ')';
    $n = b($in['undo'] ?? false) ? q("UPDATE mrs_log_file SET used_report_id=NULL, used_at=NULL WHERE $w AND used_report_id IS NOT NULL", [$cid])->rowCount()
        : q("UPDATE mrs_log_file SET used_report_id=0, used_at=? WHERE $w AND used_report_id IS NULL", [now(), $cid])->rowCount();
    audit(b($in['undo'] ?? false) ? 'log.unarchive' : 'log.archive', $c['name'], "$n 건"); out(['changed' => $n]);
});
route('DELETE', 'logs/(\d+)', function ($id) {
    need('log.delete'); $l = log_get($id); @unlink(data_dir() . '/' . $l['stored_path']);
    q("DELETE FROM mrs_report_log WHERE log_id=?", [$id]); q("DELETE FROM mrs_report_log_used WHERE log_id=?", [$id]); q("DELETE FROM mrs_log_file WHERE id=?", [$id]); audit('log.delete', $l['original_name']); out(['ok' => true]);
});

/* ===== 성능 아카이브 (perf_archive.7z) ===== */
route('GET', 'perf/config', function () { need_login(); out(['chunk_size' => perf_chunk_size(), 'keep_days' => PERF_KEEP_DAYS, 'max_bytes' => PERF_MAX_BYTES, 'ai_enabled' => (bool)conf('anthropic_key')]); });
route('POST', 'equipment/(\d+)/perf', function ($eid) use ($in) {
    $me = need('log.upload'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$eid]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    if ($e['disposed_at']) fail('파기된 장비입니다.');
    $name = s($in['name'] ?? '', 300); $size = (int)($in['size'] ?? 0); $upload = b($in['upload'] ?? true);
    if (!preg_match('/\.(7z|zip|tgz|gz|tar)$/i', $name)) fail('perf_archive.7z 같은 압축 파일만 올릴 수 있습니다.');
    if ($size <= 0 || $size > PERF_MAX_BYTES) fail('파일 크기가 올바르지 않거나 4GB 를 넘습니다.');
    // 같은 장비에 이름·크기가 같은 성능 아카이브가 이미 있으면 만들지 않고 알림 (force_dup 이면 새로 보관)
    if (!b($in['force_dup'] ?? false) && ($same = one("SELECT * FROM mrs_perf_archive WHERE equipment_id=? AND original_name=? AND size_bytes=? AND status<>'uploading' ORDER BY id DESC LIMIT 1", [$eid, $name, $size]))) out(['duplicate' => perf_out($same)]);
    $rel = "perf/c{$e['customer_id']}/e$eid/" . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_' . safe_name($name);
    protect_dir(data_dir() . '/perf'); $dir = dirname(data_dir() . '/' . $rel); if (!is_dir($dir)) mkdir($dir, 0755, true);
    $id = ins('mrs_perf_archive', ['customer_id' => (int)$e['customer_id'], 'equipment_id' => (int)$eid, 'original_name' => $name, 'stored_path' => $upload ? $rel : '', 'size_bytes' => $upload ? $size : 0,
        'received_bytes' => 0, 'status' => $upload ? 'uploading' : 'uploaded', 'expires_at' => date('Y-m-d H:i:s', time() + PERF_KEEP_DAYS * 86400), 'keep_forever' => 0,
        'file_deleted_at' => $upload ? null : now(), 'uploaded_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
    audit('perf.start', $e['name'], $name);
    out(perf_out(perf_get($id)) + ['chunk_size' => perf_chunk_size()]);
});
route('POST', 'perf/(\d+)/chunk', function ($id) {
    need('log.upload'); $r = perf_get($id);
    if ($r['status'] !== 'uploading') fail('이미 올리기가 끝난 파일입니다.');
    $off = (int)g('offset', -1); $f = $_FILES['chunk'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('조각 업로드 실패: ' . upload_err($f['error'] ?? UPLOAD_ERR_NO_FILE));
    $have = (int)$r['received_bytes'];
    if ($off < $have) out(perf_out($r)); // 재시도로 같은 조각이 다시 온 경우
    if ($off !== $have) fail("조각 순서가 맞지 않습니다. ($off / $have)", 409);
    $path = data_dir() . '/' . $r['stored_path'];
    $in_ = fopen($f['tmp_name'], 'rb'); $outf = fopen($path, 'ab'); if (!$in_ || !$outf) fail('저장할 수 없습니다. data 폴더 쓰기 권한을 확인하세요.', 500);
    $n = stream_copy_to_stream($in_, $outf); fclose($in_); fclose($outf);
    $have += (int)$n;
    $d = ['received_bytes' => $have, 'updated_at' => now()];
    if ($have >= (int)$r['size_bytes']) $d['status'] = jd($r['summary'], []) ? 'uploaded' : 'uploaded';
    upd('mrs_perf_archive', $d, $id);
    out(perf_out(perf_get($id)));
});
route('POST', 'perf/(\d+)/summary', function ($id) use ($in) {
    need('log.upload'); $r = perf_get($id); $sum = perf_clean_summary($in['summary'] ?? []);
    $pf = $sum['period']['from'] ?: null; $pt = $sum['period']['to'] ?: null;
    upd('mrs_perf_archive', ['summary' => je($sum), 'period_from' => $pf, 'period_to' => $pt, 'updated_at' => now()], $id);
    if ($r['status'] === 'uploading' && (int)$r['received_bytes'] < (int)$r['size_bytes']) out(perf_out(perf_get($id), true)); // 원본이 다 올라오면 분석
    out(perf_out(perf_analyze($id, b($in['ai'] ?? true)), true));
});
route('POST', 'perf/(\d+)/analyze', function ($id) use ($in) { need('log.upload'); perf_get($id); out(perf_out(perf_analyze($id, b($in['ai'] ?? true)), true)); });
route('GET', 'perf/(\d+)', function ($id) { need('customer.view'); out(perf_out(perf_get($id), true)); });
route('PUT', 'perf/(\d+)', function ($id) use ($in) {
    need('log.upload'); $r = perf_get($id); $d = ['updated_at' => now()];
    if (array_key_exists('keep_forever', $in)) $d['keep_forever'] = b($in['keep_forever']) ? 1 : 0;
    if (!empty($in['extend_days'])) $d['expires_at'] = date('Y-m-d H:i:s', max(time(), strtotime($r['expires_at'] ?: now())) + min(365, max(1, (int)$in['extend_days'])) * 86400);
    upd('mrs_perf_archive', $d, $id); out(perf_out(perf_get($id)));
});
route('GET', 'perf/(\d+)/download', function ($id) {
    need('customer.view'); $r = perf_get($id);
    if ($r['file_deleted_at'] || !$r['stored_path']) fail('보관 기한이 지나 원본이 삭제되었습니다. (분석 결과는 남아 있습니다)', 410);
    send_file(data_dir() . '/' . $r['stored_path'], $r['original_name']);
});
route('DELETE', 'perf/(\d+)', function ($id) {
    need('log.delete'); $r = perf_get($id); if ($r['stored_path']) @unlink(data_dir() . '/' . $r['stored_path']);
    q("DELETE FROM mrs_perf_archive WHERE id=?", [$id]); audit('perf.delete', $r['original_name']); out(['ok' => true]);
});
route('GET', 'customers/(\d+)/perf', function ($cid) {
    need('customer.view'); $sql = "SELECT * FROM mrs_perf_archive WHERE customer_id=?"; $p = [$cid];
    if ($e = (int)g('equipment_id', 0)) { $sql .= " AND equipment_id=?"; $p[] = $e; }
    if (!g('disposed')) $sql .= " AND equipment_id NOT IN (SELECT id FROM mrs_equipment WHERE disposed_at IS NOT NULL)";
    $sql .= period_where('created_at', $p);
    out(array_map('perf_out', all("$sql ORDER BY created_at DESC LIMIT 200", $p)));
});

/* ===== 고객 양식 ===== */
function tpl_out($t) {
    return ['id' => (int)$t['id'], 'name' => $t['name'], 'report_type' => $t['report_type'], 'customer_id' => $t['customer_id'] === null ? null : (int)$t['customer_id'], 'file_format' => $t['file_format'],
        'original_name' => $t['original_name'] ?: '', 'description' => $t['description'] ?: '', 'placeholders' => jd($t['placeholders'], []), 'is_active' => (bool)(int)$t['is_active'], 'updated_at' => substr($t['updated_at'], 0, 16)];
}
route('GET', 'templates/placeholders', function () { need_login(); out(placeholder_help()); });
route('GET', 'templates', function () {
    need('report.view'); $c = (int)g('customer_id', 0);
    $rows = $c ? all("SELECT * FROM mrs_report_template WHERE customer_id=? OR customer_id IS NULL ORDER BY name", [$c]) : all("SELECT * FROM mrs_report_template ORDER BY name");
    out(array_map('tpl_out', $rows));
});
function tpl_store() {
    $f = upload_list('file')[0] ?? null; if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) fail(upload_err($f['error']));
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)); if (!in_array($ext, ['pptx', 'xlsx'], true)) fail('pptx 또는 xlsx 양식만 등록할 수 있습니다.');
    protect_dir(data_dir() . '/templates'); $rel = 'templates/' . bin2hex(random_bytes(12)) . ".$ext";
    if (!move_uploaded_file($f['tmp_name'], data_dir() . "/$rel") && !rename($f['tmp_name'], data_dir() . "/$rel")) fail('양식을 저장할 수 없습니다.', 500);
    try { $ph = tpl_scan(data_dir() . "/$rel", $ext); } catch (Throwable $e) { @unlink(data_dir() . "/$rel"); fail('양식 파일을 읽을 수 없습니다.'); }
    return ['stored_path' => $rel, 'file_format' => $ext, 'original_name' => mb_substr($f['name'], 0, 300), 'placeholders' => je($ph)];
}
function tpl_form() {
    $d = ['name' => s($_POST['name'] ?? '', 200), 'report_type' => s($_POST['report_type'] ?? 'regular', 30), 'customer_id' => (int)($_POST['customer_id'] ?? 0) ?: null,
        'description' => s($_POST['description'] ?? '', 5000), 'is_active' => b($_POST['is_active'] ?? true) ? 1 : 0, 'updated_at' => now()];
    if ($d['name'] === '') fail('양식 이름을 입력하세요.'); return $d;
}
route('POST', 'templates', function () { need('template.manage'); $d = tpl_form(); $f = tpl_store(); if (!$f) fail('양식 파일을 선택하세요.'); $id = ins('mrs_report_template', $d + $f + ['created_at' => now()]); audit('template.create', $d['name']); out(tpl_out(one("SELECT * FROM mrs_report_template WHERE id=?", [$id]))); });
route('PUT', 'templates/(\d+)', function ($id) {
    need('template.manage'); $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$id]); if (!$t) fail('양식을 찾을 수 없습니다.', 404);
    $d = tpl_form(); $f = tpl_store(); if ($f) { @unlink(data_dir() . '/' . $t['stored_path']); $d += $f; }
    upd('mrs_report_template', $d, $id); audit('template.update', $d['name']); out(tpl_out(one("SELECT * FROM mrs_report_template WHERE id=?", [$id])));
});
route('GET', 'templates/(\d+)/download', function ($id) { need('report.view'); $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$id]); if (!$t) fail('양식을 찾을 수 없습니다.', 404); send_file(data_dir() . '/' . $t['stored_path'], $t['original_name'] ?: "template.{$t['file_format']}"); });
route('DELETE', 'templates/(\d+)', function ($id) {
    need('template.manage'); $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$id]); if (!$t) fail('양식을 찾을 수 없습니다.', 404);
    @unlink(data_dir() . '/' . $t['stored_path']); q("UPDATE mrs_report SET template_id=NULL WHERE template_id=?", [$id]); q("DELETE FROM mrs_report_template WHERE id=?", [$id]); audit('template.delete', $t['name']); out(['ok' => true]);
});

/* ===== 고객 점검양식 (AI 재현) ===== */
function form_get($id) { $f = one("SELECT * FROM mrs_form WHERE id=? AND status<>'deleted'", [(int)$id]); if (!$f) fail('양식을 찾을 수 없습니다.', 404); return $f; }
function form_out($f, $full = false) {
    $uses = (int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=?", [$f['id']]);
    $cust = $f['customer_id'] ? val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) : '';
    $sel = all("SELECT customer_id, report_type, form_id FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form GROUP BY customer_id, report_type)");
    $d = ['id' => (int)$f['id'], 'name' => $f['name'], 'customer_id' => $f['customer_id'] === null ? null : (int)$f['customer_id'], 'customer_name' => $cust ?: '', 'report_type' => $f['report_type'] ?: '',
        'source_name' => $f['source_name'] ?: '', 'has_source' => (bool)$f['source_path'], 'ai_model' => $f['ai_model'] ?: '', 'updated_at' => substr((string)$f['updated_at'], 0, 16),
        'updated_by' => (string)val("SELECT full_name FROM mrs_user WHERE id=?", [(int)$f['updated_by']]), 'reports' => $uses,
        'selected_by' => count(array_filter($sel, function ($s) use ($f) { return (int)$s['form_id'] === (int)$f['id']; })), 'spec' => fb_clean(jd($f['spec'], []))];
    if ($full) { $d['history'] = array_map(function ($h) { return ['at' => $h['at'] ?? '', 'by' => $h['by'] ?? '', 'note' => $h['note'] ?? '']; }, array_reverse(jd($f['history'], [])));
        $d['chat'] = form_chat($f); $d['outline'] = fb_outline($d['spec']); $d['deep'] = jd($f['ai_analysis'] ?? '', null); $d['inputs'] = fb_inputs($d['spec']); $d['src_labels'] = FB_SRC; $d['form_model'] = fb_ai_model(); }
    return $d;
}
/* 설계를 바꿀 때마다 이전 설계를 history 에 쌓아 되돌릴 수 있게 합니다 */
function form_save_spec($f, $spec, $note, $model = null, $ai = null) {
    $h = jd($f['history'], []); $h[] = ['at' => substr(now(), 0, 16), 'by' => me()['full_name'] ?? '', 'note' => $note, 'spec' => jd($f['spec'], [])] + ($ai ? ['ai' => $ai] : []); $h = array_slice($h, -20);
    $d = ['spec' => je(fb_clean($spec)), 'history' => je($h), 'updated_by' => me()['id'], 'updated_at' => now()]; if ($model) $d['ai_model'] = $model;
    upd('mrs_form', $d, $f['id']);
}
/* AI 와 나눈 수정 대화 (적용한 것만, 오래된 순) */
function form_chat($f) { $o = []; foreach (jd($f['history'], []) as $h) if (!empty($h['ai'])) $o[] = $h['ai'] + ['at' => $h['at'] ?? '']; return array_slice($o, -10); }
function form_ai_allowed($cid) { return conf('anthropic_key') && !($cid && (int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [$cid])); }
route('GET', 'forms', function () { need('report.view'); out(array_map('form_out', all("SELECT * FROM mrs_form WHERE status<>'deleted' ORDER BY updated_at DESC, id DESC"))); });
route('GET', 'forms/help', function () {
    need_login(); $eq = []; foreach (FB_EQ_KEYS as $k => $d) $eq["eq.$k"] = $d; foreach (VISUAL_ITEMS as [$k, $l]) $eq["eq.vi_$k"] = "육안 점검 $l";
    out(['placeholders' => placeholder_help(), 'eq' => $eq, 'types' => FB_TYPES, 'accent' => FB_ACCENT, 'visual' => array_column(VISUAL_ITEMS, 1, 0), 'ai' => (bool)conf('anthropic_key')]);
});
route('GET', 'forms/(\d+)', function ($id) { need('report.view'); out(form_out(form_get($id), true)); });
/* 새 양식: 받은 파일을 읽어 AI(키가 없으면 규칙)로 설계를 만들거나, 파일 없이 기본 설계로 시작 */
route('POST', 'forms', function () {
    $u = need('template.manage'); $name = s($_POST['name'] ?? '', 200); $cid = (int)($_POST['customer_id'] ?? 0) ?: null; $type = s($_POST['report_type'] ?? '', 30);
    if ($type !== '' && !isset(REPORT_TYPES[$type])) $type = '';
    if ($cid && !one("SELECT id FROM mrs_customer WHERE id=?", [$cid])) fail('고객을 찾을 수 없습니다.', 404);
    $f = upload_list('file')[0] ?? null; $rel = null; $text = ''; $src = ''; $warn = ''; $model = null;
    if ($f && $f['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($f['error'] !== UPLOAD_ERR_OK) fail(upload_err($f['error']));
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)); if (!in_array($ext, FB_EXT, true)) fail('PPT(.pptx), 엑셀(.xlsx), 워드(.docx), PDF, 사진(PNG·JPG) 양식만 읽을 수 있습니다.');
        if ($f['size'] > 15 * 1024 * 1024) fail('양식 파일은 15MB 이하로 올려 주세요.');
        protect_dir(data_dir() . '/forms'); $rel = 'forms/' . bin2hex(random_bytes(12)) . ".$ext";
        if (!move_uploaded_file($f['tmp_name'], data_dir() . "/$rel") && !rename($f['tmp_name'], data_dir() . "/$rel")) fail('양식을 저장할 수 없습니다.', 500);
        $src = mb_substr($f['name'], 0, 300);
        try { $text = fb_extract(data_dir() . "/$rel", $ext); } catch (Throwable $e) { @unlink(data_dir() . "/$rel"); fail('양식 파일을 읽을 수 없습니다. 파일이 손상되지 않았는지 확인하세요.'); }
        if ($cid && ($cn = (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid])) !== '') $text = str_replace($cn, '{{customer_name}}', $text); // 고객사 이름은 AI 로 보내지 않고 치환자로
        $useAi = b($_POST['use_ai'] ?? true) && form_ai_allowed($cid); $first = null; $deep = $useAi && b($_POST['deep'] ?? false);
        if ($deep) $spec = fb_default_spec($name ?: '점검 보고서'); // 깊은 분석: 여기서는 파일만 받고, 화면이 forms/{id}/ai-deep 을 단계별로 부릅니다
        elseif ($useAi) {
            try { [$spec, $model, $first] = fb_ai_from_source($text, data_dir() . "/$rel", $ext, s($_POST['hint'] ?? '', 500)); }
            catch (Throwable $e) { $warn = 'AI 로 만들지 못해 규칙으로 만들었습니다: ' . $e->getMessage(); $spec = fb_guess($text); }
        } else {
            if (in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true)) $warn = 'PDF·사진 양식은 AI 로만 읽을 수 있어 기본 설계로 시작했습니다. 아래에서 고치거나 AI 명령으로 바꾸세요.';
            elseif (!conf('anthropic_key')) $warn = 'AI 키가 없어 규칙으로 만들었습니다. 원본과 다른 곳은 직접 고치세요.';
            else $warn = 'AI 사용이 꺼진 고객이라 규칙으로 만들었습니다.';
            $spec = $text !== '' ? fb_guess($text) : fb_default_spec($name ?: '점검 보고서');
        }
    } else $spec = fb_default_spec($name ?: '점검 보고서');
    $spec = fb_clean($spec); if ($name === '') $name = $spec['title'];
    $id = ins('mrs_form', ['name' => $name, 'customer_id' => $cid, 'report_type' => $type, 'source_name' => $src, 'source_path' => $rel, 'source_text' => $text, 'spec' => je($spec), 'history' => '[]',
        'ai_model' => $model, 'status' => 'active', 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    audit('form.create', $name, $src ? "원본 $src" . ($model ? ' (AI)' : '') : '기본 설계');
    out(form_out(form_get($id), true) + ['warning' => $warn, 'deep_pending' => !empty($deep), 'ai_notes' => $first ? ['changes' => $first['changes'], 'not_done' => $first['not_done']] : null]);
});
/* 깊은 AI 분석 (양식 등록 창·편집 화면): step = analyze(원본 구조 분석) → build(설계 만들기) → verify(원본과 대조해 보완). 단계마다 한 번씩 부릅니다 */
route('POST', 'forms/(\d+)/ai-deep', function ($id) use ($in) {
    need('template.manage'); @set_time_limit(320); $f = form_get($id); $step = (string)($in['step'] ?? '');
    if (!$f['source_path'] || !is_file($src = data_dir() . '/' . $f['source_path'])) fail('원본 양식 파일이 없어 분석할 수 없습니다. 샘플 파일을 올려 새로 만드세요.');
    if (!conf('anthropic_key')) fail('AI 키가 설정되지 않았습니다. [시스템 설정 › Claude AI]에서 키를 넣어 주세요.');
    if (!form_ai_allowed($f['customer_id'])) fail('이 고객은 외부 AI 사용이 꺼져 있습니다.');
    $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION)); $text = (string)$f['source_text']; $hint = s($in['hint'] ?? '', 500);
    $D = jd($f['ai_analysis'] ?? '', []); if (!is_array($D)) $D = [];
    $log = function ($model, $r = null) use (&$D, $step) { $D['steps'][$step] = ['at' => substr(now(), 0, 16), 'model' => $model, 'changes' => $r['changes'] ?? [], 'not_done' => $r['not_done'] ?? []]; };
    try {
        if ($step === 'analyze') {
            [$an, $model] = fb_ai_analyze($text, $src, $ext, $hint); $D = ['analysis' => $an, 'hint' => $hint, 'steps' => []]; $log($model);
            upd('mrs_form', ['ai_analysis' => je($D), 'updated_at' => now()], $id);
        } elseif ($step === 'build' || $step === 'verify') {
            if (empty($D['analysis'])) fail('먼저 원본 구조 분석을 해야 합니다.');
            if ($step === 'build') [$r, $model] = fb_ai_build($D['analysis'], $text, $src, $ext, $hint ?: ($D['hint'] ?? ''));
            else [$r, $model] = fb_ai_verify($D['analysis'], fb_clean(jd($f['spec'], [])), $text, $src, $ext);
            $spec = fb_inputs_from_analysis($r['spec'], $D['analysis']); $log($model, $r);
            form_save_spec($f, $spec, $step === 'build' ? 'AI 깊은 분석: 설계 만들기' : 'AI 깊은 분석: 원본 대조 보완', $model);
            $d = ['ai_analysis' => je($D)];
            if ($step === 'build' && (int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=?", [$id]) === 0) { // 아직 안 쓴 양식이면 제목·종류도 분석 결과로
                if ($f['report_type'] === '' && $D['analysis']['report_type'] !== '') $d['report_type'] = $D['analysis']['report_type'];
                if (preg_match('/^(점검 보고서|정기점검 보고서)?$/u', (string)$f['name']) || $f['name'] === pathinfo((string)$f['source_name'], PATHINFO_FILENAME)) $d['name'] = mb_substr(trim(($f['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) . ' ' : '') . $spec['title']), 0, 200);
            }
            upd('mrs_form', $d, $id);
        } else fail('알 수 없는 단계입니다.');
    } catch (Throwable $e) { fail('AI 분석 실패 (' . ['analyze' => '구조 분석', 'build' => '설계 만들기', 'verify' => '원본 대조'][$step] . '): ' . $e->getMessage()); }
    audit('form.ai_deep', $f['name'], $step . ' · ' . ($D['steps'][$step]['model'] ?? ''));
    out(form_out(form_get($id), true));
});
route('PUT', 'forms/(\d+)', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $d = ['updated_at' => now()];
    if (isset($in['name'])) { $d['name'] = s($in['name'], 200); if ($d['name'] === '') fail('양식 이름을 입력하세요.'); }
    if (array_key_exists('customer_id', $in)) $d['customer_id'] = (int)$in['customer_id'] ?: null;
    if (isset($in['report_type'])) $d['report_type'] = isset(REPORT_TYPES[$in['report_type']]) ? $in['report_type'] : '';
    upd('mrs_form', $d, $id);
    if (isset($in['spec'])) {
        if (!is_array($in['spec'])) fail('양식 설계 형식이 올바르지 않습니다.');
        $ai = null; if (!empty($in['ai']['cmd'])) { $L = function ($v) { return array_map(function ($x) { return mb_substr((string)$x, 0, 300); }, array_slice((array)$v, 0, 12)); };
            $ai = ['cmd' => s($in['ai']['cmd'], 2000), 'changes' => $L($in['ai']['changes'] ?? []), 'not_done' => $L($in['ai']['not_done'] ?? [])]; }
        form_save_spec(form_get($id), $in['spec'], s($in['note'] ?? '', 200) ?: ($ai ? 'AI: ' . mb_substr($ai['cmd'], 0, 120) : '직접 수정'), $ai ? s($in['ai']['model'] ?? '', 60) : null, $ai);
    }
    audit('form.update', $d['name'] ?? $f['name']); out(form_out(form_get($id), true));
});
route('POST', 'forms/(\d+)/ai-edit', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $cmd = s($in['instruction'] ?? '', 2000); if ($cmd === '') fail('AI 에게 시킬 수정 내용을 적어 주세요.');
    if (!ai_key()) fail('AI 키가 설정되지 않아 AI 명령을 쓸 수 없습니다. 설정 → AI 에서 키를 넣거나, 설계를 직접 고치세요.');
    if (!form_ai_allowed($f['customer_id'])) fail('이 고객은 외부 AI 사용이 꺼져 있습니다.');
    // 바로 저장하지 않고 제안만 돌려줍니다. 화면에서 전/후를 비교하고 [적용]하면 PUT 으로 저장 (대화 기록에 남음)
    $base = is_array($in['spec'] ?? null) ? fb_clean($in['spec']) : fb_clean(jd($f['spec'], []));
    try { [$r, $model] = fb_ai_edit($base, $cmd, (string)$f['source_text'], $f['source_path'] ? data_dir() . '/' . $f['source_path'] : '', form_chat($f)); } catch (Throwable $e) { fail('AI 수정 실패: ' . $e->getMessage()); }
    unset($r['spec']['company']); if (isset($base['company'])) $r['spec']['company'] = $base['company']; // 제출 회사·로고는 AI 가 바꾸지 않습니다
    audit('form.ai_edit', $f['name'], mb_substr($cmd, 0, 200));
    out($r + ['model' => $model, 'outline' => fb_outline($r['spec'])]);
});
route('POST', 'forms/(\d+)/restore', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $h = array_reverse(jd($f['history'], [])); $i = (int)($in['index'] ?? -1);
    if (!isset($h[$i]['spec'])) fail('되돌릴 기록이 없습니다.');
    form_save_spec($f, $h[$i]['spec'], '되돌리기: ' . ($h[$i]['at'] ?? '')); audit('form.restore', $f['name'], $h[$i]['at'] ?? ''); out(form_out(form_get($id), true));
});
route('POST', 'forms/(\d+)/copy', function ($id) use ($in) {
    $u = need('template.manage'); $f = form_get($id); $to = (int)($in['customer_id'] ?? 0); // customer_id 를 주면 그 고객 양식으로 복사 (공용 양식 가져오기)
    if ($to) { if (!one("SELECT id FROM mrs_customer WHERE id=?", [$to])) fail('고객을 찾을 수 없습니다.', 404); if ($f['customer_id'] && (int)$f['customer_id'] !== $to) fail('다른 고객 전용 양식은 가져올 수 없습니다.'); $f['customer_id'] = $to; }
    $nid = ins('mrs_form', ['name' => mb_substr($f['name'] . ' (복사)', 0, 200), 'customer_id' => $f['customer_id'], 'report_type' => $f['report_type'], 'source_name' => $f['source_name'], 'source_path' => null, 'source_text' => $f['source_text'],
        'spec' => $f['spec'], 'history' => '[]', 'ai_model' => $f['ai_model'], 'status' => 'active', 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    audit('form.copy', $f['name']); out(form_out(form_get($nid), true));
});
/* 삭제: 이미 이 양식으로 만든 보고서가 있으면 기록은 남기고(다시 생성 가능) 목록에서만 숨깁니다. 고객 선택은 표준 양식으로 되돌립니다 */
route('DELETE', 'forms/(\d+)', function ($id) {
    $u = need('template.manage'); $f = form_get($id);
    foreach (all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form GROUP BY customer_id, report_type)") as $s)
        if ((int)$s['form_id'] === (int)$id) ins('mrs_customer_form', ['customer_id' => $s['customer_id'], 'report_type' => $s['report_type'], 'form_id' => null, 'note' => '양식 삭제: ' . mb_substr($f['name'], 0, 200), 'selected_by' => $u['id'], 'selected_at' => now()]);
    if ((int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=?", [$id])) upd('mrs_form', ['status' => 'deleted', 'updated_at' => now()], $id);
    else { if ($f['source_path']) @unlink(data_dir() . '/' . $f['source_path']); q("DELETE FROM mrs_form WHERE id=?", [$id]); }
    audit('form.delete', $f['name']); out(['ok' => true]);
});
/* 제출 회사 로고: 올리면 파일 이름을 돌려주고, 화면이 설계(spec.company.logo)에 넣어 저장합니다 */
route('POST', 'forms/logo', function () {
    need('template.manage'); $rel = store_image(upload_list('file')[0] ?? null, 'forms/logos', 'logo', 900, 300);
    audit('form.logo', basename($rel)); out(['logo' => basename($rel)]);
});
route('GET', 'forms/logo/([\w\-]+\.(?:png|jpg))', function ($name) {
    need_login(); $p = fb_logo_path($name); if (!$p) fail('로고 파일이 없습니다.', 404);
    send_file($p, $name, substr($p, -4) === '.jpg' ? 'image/jpeg' : 'image/png', true);
});
route('GET', 'forms/(\d+)/source', function ($id) { need('report.view'); $f = form_get($id); if (!$f['source_path']) fail('원본 파일이 없습니다.', 404); send_file(data_dir() . '/' . $f['source_path'], $f['source_name'] ?: 'form'); });
/* 미리보기: 예시 보고서 내용으로 PPT·엑셀·PDF 를 만들어 바로 내려받기 (저장 전 설계는 POST 로 보내 미리 볼 수 있음) */
function form_preview($spec, $fmt, $name) {
    if (!in_array($fmt, ['pptx', 'xlsx', 'pdf'], true)) fail('형식은 pptx, xlsx, pdf 중 하나입니다.');
    $spec = fb_clean($spec); $dir = data_dir() . '/tmp'; if (!is_dir($dir)) mkdir($dir, 0755, true); protect_dir($dir);
    foreach (glob("$dir/fp_*") ?: [] as $old) if (filemtime($old) < time() - 3600) @unlink($old);
    $p = "$dir/fp_" . bin2hex(random_bytes(8)) . ".$fmt"; $ctx = fb_sample_ctx();
    if ($fmt === 'pptx') fb_build_pptx($spec, $ctx, $p); elseif ($fmt === 'xlsx') fb_build_xlsx($spec, $ctx, $p); else fb_build_pdf($spec, $ctx, $p);
    register_shutdown_function(function () use ($p) { @unlink($p); });
    send_file($p, safe_stem($name ?: $spec['title']) . "_미리보기.$fmt", $fmt === 'pdf' ? 'application/pdf' : 'application/octet-stream', $fmt === 'pdf');
}
route('GET', 'forms/(\d+)/preview', function ($id) { need('report.view'); $f = form_get($id); form_preview(jd($f['spec'], []), g('fmt', 'pdf'), $f['name']); });
route('POST', 'forms/preview', function () use ($in) { need('report.view'); form_preview((array)($in['spec'] ?? []), (string)($in['fmt'] ?? 'pdf'), s($in['name'] ?? '', 100)); });

/* 고객별 양식 선택: 고른 시점 이후 새로 만드는 보고서부터 그 양식으로 작성 (이미 만든 보고서는 그대로) */
function form_sel_out($s) {
    return ['customer_id' => (int)$s['customer_id'], 'report_type' => $s['report_type'] ?: '', 'form_id' => $s['form_id'] === null ? null : (int)$s['form_id'],
        'form_name' => $s['form_id'] ? (string)val("SELECT name FROM mrs_form WHERE id=?", [$s['form_id']]) : '', 'form_deleted' => $s['form_id'] && val("SELECT status FROM mrs_form WHERE id=?", [$s['form_id']]) === 'deleted',
        'note' => $s['note'] ?: '', 'selected_at' => substr((string)$s['selected_at'], 0, 16), 'selected_by' => (string)val("SELECT full_name FROM mrs_user WHERE id=?", [(int)$s['selected_by']]),
        'reports_since' => $s['form_id'] ? (int)val("SELECT COUNT(*) FROM mrs_report WHERE customer_id=? AND form_id=? AND created_at>=?", [$s['customer_id'], $s['form_id'], $s['selected_at']]) : 0];
}
route('GET', 'form-selections', function () {
    need('report.view');
    $cur = all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form GROUP BY customer_id, report_type) ORDER BY selected_at DESC");
    $names = []; foreach (all("SELECT id, name FROM mrs_customer") as $c) $names[$c['id']] = $c['name'];
    $rows = []; foreach ($cur as $s) if (isset($names[$s['customer_id']])) $rows[] = form_sel_out($s) + ['customer_name' => $names[$s['customer_id']]];
    out(['current' => $rows, 'customers' => count($names), 'with_form' => count(array_unique(array_column(array_filter($rows, function ($r) { return $r['form_id']; }), 'customer_id')))]);
});
route('GET', 'customers/(\d+)/forms', function ($cid) {
    need('report.view'); customer_out($cid);
    out(['current' => array_map('form_sel_out', all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form WHERE customer_id=? GROUP BY report_type)", [$cid])),
        'history' => array_map('form_sel_out', all("SELECT * FROM mrs_customer_form WHERE customer_id=? ORDER BY id DESC LIMIT 50", [$cid]))]);
});
route('POST', 'customers/(\d+)/forms', function ($cid) use ($in) {
    $u = need('customer.edit'); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $type = s($in['report_type'] ?? '', 30); if ($type !== '' && !isset(REPORT_TYPES[$type])) fail('알 수 없는 보고서 종류입니다.');
    $fid = (int)($in['form_id'] ?? 0) ?: null; if ($fid) { $f = form_get($fid); if ($f['customer_id'] && (int)$f['customer_id'] !== (int)$cid) fail('다른 고객 전용 양식입니다.'); }
    ins('mrs_customer_form', ['customer_id' => (int)$cid, 'report_type' => $type, 'form_id' => $fid, 'note' => s($in['note'] ?? '', 300), 'selected_by' => $u['id'], 'selected_at' => now()]);
    audit('form.select', $c['name'], ($fid ? $f['name'] : '표준 양식') . ' · ' . ($type ? REPORT_TYPES[$type] : '모든 보고서'));
    out(['ok' => true]);
});

/* ===== 서명받은 문서를 고객 양식으로 등록 =====
   서명이 끝난 보고서의 서명본(PDF) 또는 종이 서명 스캔을 원본 파일로 붙여 그 고객의 양식(mrs_form)을 만듭니다.
   MRS 가 만든 문서이므로 구성은 파일을 다시 읽지 않고 보고서의 구성 정보에서 그대로 가져옵니다:
   고객 양식으로 만든 보고서면 그 양식 설계를 복사하고, 표준 보고서면 포함 항목(켠 것·순서)을 양식 섹션으로 옮깁니다.
   값·서명 이미지·서명 일시는 양식에 넣지 않습니다(치환자·자동 표만). 만든 뒤 양식 편집 화면에서 칸·항목·순서를 고칠 수 있습니다 */
function report_sign_files($rid) { return all("SELECT * FROM mrs_report_file WHERE report_id=? AND kind IN ('signed','scan') ORDER BY kind='signed' DESC, id DESC", [$rid]); }
route('POST', 'reports/(\d+)/as-form', function ($id) use ($in) {
    $u = need('template.manage'); $r = report_get($id); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    $files = report_sign_files($id); if (!$files) fail('고객 서명을 받은 문서(서명본 또는 종이 서명 스캔)가 있는 보고서만 양식으로 등록할 수 있습니다.');
    $fid = (int)($in['file_id'] ?? 0); $sf = $files[0]; if ($fid) { $sf = null; foreach ($files as $x) if ((int)$x['id'] === $fid) $sf = $x; if (!$sf) fail('서명 문서를 찾을 수 없습니다.', 404); }
    $src = data_dir() . '/' . $sf['stored_path']; if (!is_file($src)) fail('서명 문서 파일이 서버에 없습니다.', 404);
    $ext = strtolower($sf['file_format']); protect_dir(data_dir() . '/forms'); $rel = 'forms/' . bin2hex(random_bytes(12)) . ".$ext";
    if (!@copy($src, data_dir() . "/$rel")) fail('양식 원본을 저장할 수 없습니다.', 500);
    $text = ''; try { $text = fb_extract(data_dir() . "/$rel", $ext); } catch (Throwable $e) { $text = ''; }
    if ($c['name'] !== '') $text = str_replace($c['name'], '{{customer_name}}', $text);
    $skip = []; $base = null; $tl = REPORT_TYPES[$r['report_type']] ?? '점검 보고서';
    // base=standard: 고객 양식으로 만든 보고서라도 표준 보고서 구성에서 만듦 (서명받은 문서가 표준 보고서일 때)
    if (($in['base'] ?? '') !== 'standard' && $r['form_id'] && ($base = one("SELECT * FROM mrs_form WHERE id=?", [$r['form_id']]))) { $spec = fb_clean(jd($base['spec'], [])); $how = "고객 양식 '{$base['name']}' 설계 복사"; }
    else { $ctx = build_context($r); [$spec, $skip] = fb_spec_from_report($r['report_type'], $tl, inc_report_items($r, $ctx)); $how = '표준 보고서 구성(포함 항목·순서)에서 만듦'; }
    $name = s($in['name'] ?? '', 200); if ($name === '') $name = mb_substr($c['name'] . ' ' . $tl . ' (서명본 ' . report_no_disp($r) . ')', 0, 200);
    $nid = ins('mrs_form', ['name' => $name, 'customer_id' => (int)$c['id'], 'report_type' => $r['report_type'], 'source_name' => mb_substr('서명본 · ' . $sf['filename'], 0, 300), 'source_path' => $rel, 'source_text' => $text,
        'spec' => je($spec), 'history' => je([['at' => substr(now(), 0, 16), 'by' => $u['full_name'] ?? '', 'note' => '서명받은 문서에서 등록: ' . report_no_disp($r) . " · $how", 'spec' => $spec]]),
        'ai_model' => $base['ai_model'] ?? null, 'status' => 'active', 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    $applied = false;
    if (b($in['apply'] ?? false) && in_array('customer.edit', $u['perms'], true)) { // 이후 만드는 이 종류 보고서부터 이 양식으로 (기존 양식 지정 기록에 한 줄)
        ins('mrs_customer_form', ['customer_id' => (int)$c['id'], 'report_type' => $r['report_type'], 'form_id' => $nid, 'note' => mb_substr('서명본 ' . report_no_disp($r) . ' 에서 등록', 0, 300), 'selected_by' => $u['id'], 'selected_at' => now()]); $applied = true;
    }
    audit('form.from_signed', $name, report_no_disp($r) . ' · ' . $sf['filename']);
    out(['form' => form_out(form_get($nid)), 'how' => $how, 'not_carried' => $skip, 'applied' => $applied]);
});
/* ===== 고객 양식 보관함: 이 고객의 양식을 한곳에서 =====
   새 저장소를 만들지 않고 이미 있는 세 곳을 모아 보여 줍니다:
   forms = 고객 점검양식(mrs_form, 이 고객 것 + 공용), includes = 보고서·점검표 기본 구성(mrs_customer.include_sel), presets = 저장한 현장 점검표·빈 양식 구성(mrs_sheet_preset) */
route('GET', 'customers/(\d+)/form-box', function ($cid) {
    need('report.view'); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $cur = all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form WHERE customer_id=? GROUP BY report_type)", [$cid]);
    $forms = [];
    foreach (all("SELECT * FROM mrs_form WHERE status<>'deleted' AND (customer_id=? OR customer_id IS NULL) ORDER BY customer_id IS NULL, updated_at DESC, id DESC", [$cid]) as $f) {
        $ap = []; foreach ($cur as $s) if ((int)$s['form_id'] === (int)$f['id']) $ap[] = $s['report_type'] === '' ? '모든 보고서' : (REPORT_TYPES[$s['report_type']] ?? $s['report_type']);
        $forms[] = ['id' => (int)$f['id'], 'name' => $f['name'], 'shared' => $f['customer_id'] === null, 'report_type' => $f['report_type'] ?: '', 'type_label' => $f['report_type'] ? (REPORT_TYPES[$f['report_type']] ?? '') : '모든 보고서',
            'source_name' => $f['source_name'] ?: '', 'from_signed' => strncmp((string)$f['source_name'], '서명본 · ', strlen('서명본 · ')) === 0, 'ai' => (bool)$f['ai_model'],
            'created_at' => substr((string)$f['created_at'], 0, 10), 'updated_at' => substr((string)$f['updated_at'], 0, 16),
            'reports' => (int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=? AND customer_id=?", [$f['id'], $cid]), 'last_used' => substr((string)val("SELECT MAX(created_at) FROM mrs_report WHERE form_id=? AND customer_id=?", [$f['id'], $cid]), 0, 10),
            'applied' => $ap, 'sections' => count((array)(jd($f['spec'], [])['sections'] ?? []))];
    }
    $inc = []; $all = jd($c['include_sel'] ?? '', []);
    foreach (INC_TYPES as $t => $label) { if (!isset($all[$t])) continue; $sel = inc_sel_clean($all[$t]); $inc[] = ['type' => $t, 'label' => $label, 'on' => count($sel['on']), 'off' => count($sel['off'])]; }
    out(['forms' => $forms, 'includes' => $inc, 'presets' => sheet_presets($cid), 'customer' => ['id' => (int)$c['id'], 'name' => $c['name']]]);
});

/* ===== 오프라인 수집함: 담당 고객의 장비·관리 IP·명령어를 한 번에 받아 PC 에 보관 ===== */
route('GET', 'collect/catalog', function () {
    $u = need('log.upload'); $uid = (int)$u['id'];
    $rows = all("SELECT c.id, c.name, a.kind FROM mrs_customer c JOIN mrs_customer_assign a ON a.customer_id=c.id AND a.user_id=? AND a.kind='main' ORDER BY c.name", [$uid]);
    if (g('scope') === 'all' || !$rows) { $seen = array_column($rows, 'id'); foreach (all("SELECT id, name, '' kind FROM mrs_customer ORDER BY name") as $c) if (!in_array($c['id'], $seen)) $rows[] = $c; }
    $cs = [];
    foreach (array_slice($rows, 0, 300) as $c) {
        $eqs = array_map(function ($e) { $d = eq_out($e); return array_intersect_key($d, array_flip(['id', 'name', 'vendor', 'model', 'serial', 'os_version', 'mgmt_host', 'access', 'last_log'])); },
            all("SELECT * FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL AND is_active=1 ORDER BY name", [$c['id']]));
        $cs[] = ['id' => (int)$c['id'], 'name' => $c['name'], 'my_role' => $c['kind'] ?: '', 'equipment' => $eqs];
    }
    out(['at' => now(), 'customers' => $cs, 'cmd_scripts' => cmd_scripts_all()]);
});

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
const REPORT_LIST_COLS = "r.id, r.report_no, r.revision, r.revision_note, r.title, r.customer_id, r.report_type, r.work_subtype, r.variant, r.status, r.overall_status, r.inspection_date, r.inspection_src, r.created_at, r.field_out_at, r.field_out_mode, r.field_out_n,
    r.engineer_id, r.created_by, r.updated_at, r.completed_at, r.sent_at, r.approved_at, r.sign_required, r.sign_status, r.signed_at, c.name customer_name, (SELECT COUNT(*) FROM mrs_report_equipment re WHERE re.report_id=r.id) eq_count, (SELECT COUNT(*) FROM mrs_report_file sf WHERE sf.report_id=r.id AND sf.kind IN ('sheet','scan')) scan_count";
function report_list($where, $p = [], $tail = '') { return array_map('report_brief', all("SELECT " . REPORT_LIST_COLS . " FROM mrs_report r JOIN mrs_customer c ON c.id=r.customer_id WHERE $where $tail", $p)); }
function report_brief($r) {
    $cn = array_key_exists('customer_name', $r) ? $r['customer_name'] : val("SELECT name FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    return ['id' => (int)$r['id'], 'report_no' => report_no_disp($r), 'revision' => (int)($r['revision'] ?? 0), 'revision_note' => $r['revision_note'] ?? '', 'approval_pending' => approval_needed($r), 'title' => $r['title'], 'customer_id' => (int)$r['customer_id'], 'customer_name' => $cn ?: '',
        'report_type' => $r['report_type'], 'report_type_label' => REPORT_TYPES[$r['report_type']] ?? $r['report_type'], 'work_subtype' => $r['work_subtype'] ?: '',
        'work_subtype_label' => WORK_SUBTYPES[$r['work_subtype']] ?? '', 'variant' => $r['variant'], 'variant_label' => VARIANT_LABEL[$r['variant']] ?? '',
        'status' => $r['status'], 'status_label' => STATUS_KO[$r['status']] ?? $r['status'], 'overall_status' => $r['overall_status'] ?: '', 'overall_label' => STATUS_LONG[$r['overall_status'] ?: 'normal'] ?? '',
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
    $r = report_get($rid); $d = report_brief($r); $an = jd($r['analysis'], []); $eqs = [];
    foreach (report_eq_links($rid) as $i => $e) {
        $a = $an[(string)$e['id']] ?? []; $p = $a['parsed'] ?? [];
        $eqs[] = ['id' => (int)$e['id'], 'seq' => $i + 1, 'name' => $e['name'], 'model' => $e['model'], 'serial' => $e['serial'], 'os_version' => log_os($p), 'analysis' => $a['analysis'] ?? null,
            'log_ids' => $a['log_ids'] ?? [], 'aggregates' => array_slice($p['aggregates'] ?? [], 0, 12), 'volumes' => array_slice($p['volumes'] ?? [], 0, 12), 'events' => $p['events'] ?? null,
            'ha' => $p['ha'] ?? null, 'ports_down' => $p['ports_down'] ?? [], 'failed_disks' => $p['disks']['failed'] ?? [], 'spare' => $p['disks']['spare'] ?? 0,
            'visual_hints' => (object)($a['analysis']['visual_hints'] ?? []), 'os_mode' => $p['os_mode'] ?? '',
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
        'missing' => missing_for_completion($r),
        'recipients' => array_map(function ($c) { return ['name' => $c['name'], 'email' => $c['email'], 'default' => (bool)(int)$c['receive_reports']]; },
            all("SELECT * FROM mrs_customer_contact WHERE customer_id=? AND email<>'' ORDER BY is_primary DESC, id", [$r['customer_id']]))];
    $fm = !empty($r['form_id']) ? one("SELECT id, name, status FROM mrs_form WHERE id=?", [$r['form_id']]) : null;
    $d['form'] = $fm ? ['id' => (int)$fm['id'], 'name' => $fm['name'], 'deleted' => $fm['status'] === 'deleted'] : null;
    $d['can_log_reset'] = can_log_reset(me(), $r);
    $d['log_reset'] = (int)val("SELECT COUNT(*) FROM mrs_log_file WHERE used_report_id=?", [$rid]); // 초기화로 넘긴 로그 수
    $fsp = $fm ? report_form_spec($r) : null; $fx = jd($r['form_extra'] ?? '', []); $feq = $fsp ? report_form_eqs($rid) : [];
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
/* 포함 항목 (보고서): 항목별 켬/끔·로그 유무·근거 건수 + 고객 기본 구성이 있는지 */
function report_include_out($r) {
    $ctx = build_context($r); $items = inc_report_items($r, $ctx);
    $cust = one("SELECT include_sel FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    return ['type' => $r['report_type'], 'items' => $items, 'custom' => ($r['include_sel'] ?? '') !== '' && $r['include_sel'] !== null, 'customer_default' => inc_customer_sel($cust ?: [], $r['report_type']) !== null,
        'has_form' => !empty($r['form_id']) || !empty($r['template_id'])];
}
/* 화면에서 받은 켠 항목 목록 → 저장 형식(on/off). 목록에 없는 항목·고정 항목은 버립니다 */
function inc_sel_from_input($in, $items) {
    $by = []; foreach ($items as $it) $by[$it['key']] = $it;
    $sel = ['on' => [], 'off' => []];
    foreach (array_unique(array_map('strval', (array)($in['on'] ?? []))) as $k) if (isset($by[$k]) && !$by[$k]['locked'] && $by[$k]['avail']) $sel['on'][] = $k; // 받은 순서 = 체크한 순서 = 보고서에 나오는 순서
    $on = array_flip($sel['on']);
    foreach ($items as $it) { if ($it['locked'] || isset($on[$it['key']])) continue;
        if (!$it['avail']) { if ($it['src'] !== 'default') $sel[$it['on'] ? 'on' : 'off'][] = $it['key']; continue; } // 로그가 없어 못 고른 항목은 지금 설정 그대로
        $sel['off'][] = $it['key']; }
    return $sel;
}
function inc_customer_save($cid, $type, $sel) {
    $all = jd((string)val("SELECT include_sel FROM mrs_customer WHERE id=?", [$cid]), []); if ($sel === null) unset($all[$type]); else $all[$type] = $sel;
    upd('mrs_customer', ['include_sel' => $all ? je((object)$all) : null, 'updated_at' => now()], $cid);
}
/* ----- 스캔 파일 관리: 고객의 스캔 전체 목록, 보고서 없이 올리기, 보고서에 연결·떼기, 교체 ----- */
function cscan_get($cid, $sid) { $s = one("SELECT * FROM mrs_customer_scan WHERE id=? AND customer_id=?", [$sid, $cid]); if (!$s) fail('스캔 파일을 찾을 수 없습니다.', 404); return $s; }
function scans_out($cid) {
    return ['scans' => customer_scans($cid, s(g('from'), 10), s(g('to'), 10)), 'total' => count(customer_scans($cid)),
        'reports' => array_map(function ($r) { return ['id' => (int)$r['id'], 'no' => report_no_disp($r), 'title' => $r['title'], 'date' => (string)$r['inspection_date']]; }, all("SELECT id, report_no, revision, title, inspection_date FROM mrs_report WHERE customer_id=? ORDER BY id DESC LIMIT 60", [(int)$cid]))];
}
const SCAN_MIME = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
route('GET', 'customers/(\d+)/scans', function ($cid) { need('customer.view'); customer_out($cid); out(scans_out($cid)); });
route('POST', 'customers/(\d+)/scans', function ($cid) {
    $me = need('report.edit'); $c = customer_out($cid); $n = 0;
    foreach (upload_list('file') as $f) { cscan_store($cid, $f, $_POST['note'] ?? '', $me['id']); $n++; }
    if (!$n) fail('파일을 골라 주세요.'); audit('scan.upload', $c['name'], $n . '개'); out(scans_out($cid));
});
route('GET', 'customers/(\d+)/scans/(\d+)/file', function ($cid, $sid) { need('customer.view'); $s = cscan_get($cid, $sid); send_file(data_dir() . '/' . $s['stored_path'], $s['filename'], SCAN_MIME[$s['file_format']] ?? 'application/octet-stream', (bool)g('view')); });
route('PUT', 'customers/(\d+)/scans/(\d+)', function ($cid, $sid) use ($in) { need('report.edit'); cscan_get($cid, $sid); upd('mrs_customer_scan', ['note' => s($in['note'] ?? '', 300)], $sid); out(scans_out($cid)); });
route('DELETE', 'customers/(\d+)/scans/(\d+)', function ($cid, $sid) {
    need('report.edit'); $s = cscan_get($cid, $sid); @unlink(data_dir() . '/' . $s['stored_path']); q("DELETE FROM mrs_customer_scan WHERE id=?", [$sid]);
    audit('scan.delete', (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid]), $s['filename']); out(scans_out($cid));
});
route('POST', 'customers/(\d+)/scans/(\d+)/replace', function ($cid, $sid) {
    $me = need('report.edit'); $s = cscan_get($cid, $sid); $f = upload_list('file')[0] ?? null; $ext = scan_check($f);
    $dir = cscan_dir($cid); $name = pathinfo($s['filename'], PATHINFO_FILENAME) . ".$ext";
    if (!scan_move($f, "$dir/$name.new")) fail('파일을 저장할 수 없습니다.', 500); // 새 파일을 먼저 받아 두고 나서 옛 파일을 바꿉니다
    @unlink(data_dir() . '/' . $s['stored_path']); rename("$dir/$name.new", "$dir/$name");
    upd('mrs_customer_scan', ['filename' => $name, 'stored_path' => 'scans/c' . (int)$cid . "/$name", 'file_format' => $ext, 'size_bytes' => filesize("$dir/$name"), 'pages' => scan_pages("$dir/$name", $ext), 'uploaded_by' => $me['id'], 'created_at' => now()], $sid);
    audit('scan.replace', (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid]), $name); out(scans_out($cid));
});
/* 고객에 붙여 둔 스캔을 보고서에 연결 (같은 고객의 보고서만) */
route('POST', 'customers/(\d+)/scans/(\d+)/attach', function ($cid, $sid) use ($in) {
    need('report.edit'); $s = cscan_get($cid, $sid); $r = report_get((int)($in['report_id'] ?? 0));
    if ((int)$r['customer_id'] !== (int)$cid) fail('이 고객의 보고서에만 연결할 수 있습니다.'); report_lock_check($r);
    cscan_attach($s, $r); audit('scan.attach', $r['report_no'], $s['filename']); out(scans_out($cid) + ['report_id' => (int)$r['id']]);
});
/* 보고서의 현장 점검표 스캔: 보고서에서 떼어 고객에 남기기 / 다른 파일로 교체 (종이 서명본은 서명 기록이라 정정본으로만 바꿉니다) */
route('POST', 'reports/(\d+)/files/(\d+)/detach', function ($rid, $fid) {
    need('report.edit'); $r = report_get($rid); report_lock_check($r); $f = one("SELECT * FROM mrs_report_file WHERE id=? AND report_id=? AND kind='sheet'", [$fid, $rid]); if (!$f) fail('현장 점검표 스캔만 보고서에서 뗄 수 있습니다.', 404);
    if (!rscan_detach($f, $r)) fail('파일을 옮길 수 없습니다.', 500); audit('scan.detach', $r['report_no'], $f['filename']); out(report_detail($rid));
});
route('POST', 'reports/(\d+)/files/(\d+)/replace', function ($rid, $fid) {
    $me = need('report.edit'); $r = report_get($rid); report_lock_check($r); $old = one("SELECT * FROM mrs_report_file WHERE id=? AND report_id=? AND kind='sheet'", [$fid, $rid]);
    if (!$old) fail('현장 점검표 스캔만 교체할 수 있습니다. 종이 서명본은 서명 기록이라 정정본으로만 바꿀 수 있습니다.');
    $f = upload_list('file')[0] ?? null; $ext = scan_check($f); $dir = report_dir($r['report_no']); $name = pathinfo($old['filename'], PATHINFO_FILENAME) . ".$ext";
    if (!scan_move($f, "$dir/$name.new")) fail('파일을 저장할 수 없습니다.', 500);
    @unlink(data_dir() . '/' . $old['stored_path']); rename("$dir/$name.new", "$dir/$name");
    upd('mrs_report_file', ['file_format' => $ext, 'filename' => $name, 'stored_path' => 'reports/' . basename($dir) . "/$name", 'size_bytes' => filesize("$dir/$name"), 'pages' => scan_pages("$dir/$name", $ext), 'uploaded_by' => $me['id'], 'created_at' => now()], $fid);
    audit('scan.replace', $r['report_no'], $name); out(report_detail($rid));
});
/* ----- 제출 회사 (다른 회사 이름으로 내는 보고서) ----- */
function vendor_input($in) {
    $d = ['name' => s($in['name'] ?? '', 100), 'address' => s($in['address'] ?? '', 300), 'tel' => s($in['tel'] ?? '', 50), 'email' => s($in['email'] ?? '', 200)];
    if ($d['name'] === '') fail('회사명을 넣어 주세요.');
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) fail('메일 주소 형식을 확인해 주세요.');
    return $d;
}
function vendor_get($id) { $v = one("SELECT * FROM mrs_vendor WHERE id=?", [$id]); if (!$v) fail('제출 회사를 찾을 수 없습니다.', 404); return $v; }
function vendor_list() {
    return ['own' => conf('company_name') ?: 'DATANEX', 'vendors' => array_map(function ($v) { return vendor_out($v) + ['customers' => (int)val("SELECT COUNT(*) FROM mrs_customer WHERE vendor_id=?", [$v['id']]), 'reports' => (int)val("SELECT COUNT(*) FROM mrs_report WHERE vendor_id=?", [$v['id']])]; }, all("SELECT * FROM mrs_vendor ORDER BY is_active DESC, name, id"))];
}
route('GET', 'vendors', function () { need_login(); out(vendor_list()); });
route('POST', 'vendors', function () use ($in) {
    $me = need('settings.manage'); $d = vendor_input($in); if (one("SELECT id FROM mrs_vendor WHERE name=?", [$d['name']])) fail('같은 이름의 제출 회사가 이미 있습니다.');
    $id = ins('mrs_vendor', $d + ['is_active' => 1, 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]); audit('vendor.create', $d['name']); out(vendor_list() + ['id' => $id]);
});
route('PUT', 'vendors/(\d+)', function ($id) use ($in) {
    need('settings.manage'); vendor_get($id); $d = vendor_input($in); if (one("SELECT id FROM mrs_vendor WHERE name=? AND id<>?", [$d['name'], $id])) fail('같은 이름의 제출 회사가 이미 있습니다.');
    if (array_key_exists('active', $in)) $d['is_active'] = b($in['active']) ? 1 : 0;
    upd('mrs_vendor', $d + ['updated_at' => now()], $id); audit('vendor.update', $d['name']); out(vendor_list());
});
route('DELETE', 'vendors/(\d+)', function ($id) {
    need('settings.manage'); $v = vendor_get($id);
    $nc = (int)val("SELECT COUNT(*) FROM mrs_customer WHERE vendor_id=?", [$id]); $nr = (int)val("SELECT COUNT(*) FROM mrs_report WHERE vendor_id=?", [$id]);
    if ($nc || $nr) fail("이 회사를 쓰는 고객 {$nc}곳, 보고서 {$nr}건이 있어 지울 수 없습니다. [사용 중지]로 바꾸면 새로 고를 수 없게 됩니다.");
    if ($p = vendor_logo_path($v)) @unlink($p);
    q("DELETE FROM mrs_vendor WHERE id=?", [$id]); audit('vendor.delete', $v['name']); out(vendor_list());
});
route('POST', 'vendors/(\d+)/logo', function ($id) {
    need('settings.manage'); $v = vendor_get($id); $f = store_image(upload_list('file')[0] ?? null, 'vendors', 'v' . (int)$id, 1200, 400);
    if ($p = vendor_logo_path($v)) @unlink($p);
    upd('mrs_vendor', ['logo' => $f, 'updated_at' => now()], $id); audit('vendor.logo', $v['name']); out(vendor_list());
});
route('DELETE', 'vendors/(\d+)/logo', function ($id) {
    need('settings.manage'); $v = vendor_get($id); if ($p = vendor_logo_path($v)) @unlink($p);
    upd('mrs_vendor', ['logo' => null, 'updated_at' => now()], $id); audit('vendor.logo_delete', $v['name']); out(vendor_list());
});
route('GET', 'vendors/(\d+)/logo', function ($id) { need_login(); $p = vendor_logo_path(vendor_get($id)); if (!$p) fail('로고가 없습니다.', 404); send_file($p, basename($p), substr($p, -3) === 'jpg' ? 'image/jpeg' : 'image/png', true); });
/* 이 보고서의 제출 회사: vendor_id = null(고객 기본을 따름) · 0(자사) · 회사 id. 문서가 바뀌므로 최종 확정본이면 검토 단계로 되돌립니다 */
route('PUT', 'reports/(\d+)/vendor', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    $raw = $in['vendor_id'] ?? null; $vid = $raw === null || $raw === '' ? null : max(0, (int)$raw);
    if ($vid) { $v = vendor_get($vid); if (!(int)$v['is_active'] && (int)($r['vendor_id'] ?? 0) !== $vid) fail('사용 중지된 제출 회사입니다.'); }
    upd('mrs_report', ['vendor_id' => $vid, 'updated_at' => now()], $id);
    audit('report.vendor', $r['report_no'], $vid === null ? '고객 기본을 따름' : ($vid === 0 ? '자사' : $v['name'])); out(report_detail($id));
});
route('PUT', 'reports/(\d+)/include', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    $sf = null; $saved = '';
    if (b($in['reset'] ?? false)) $sel = null; // 고객 기본 구성(없으면 MRS 기본)으로 되돌림
    elseif (!empty($in['std_form_id'])) { $sf = std_form_get($r['customer_id'], (int)$in['std_form_id']); $sel = std_form_sel($sf['spec']); } // 고객 표준 양식 불러오기
    else $sel = inc_sel_from_input($in, inc_report_items($r, build_context($r)));
    if ($sel !== null && !$sf && ($nm = s($in['save_as'] ?? '', 100)) !== '') { // 이름을 정해 고객 표준 양식으로 저장 (같은 이름이면 덮어씀. 현장용 빈 양식의 표 칸 구성은 그대로 둠)
        $me = me(); $sh = b($in['save_shared'] ?? false);
        $old = $sh ? one("SELECT * FROM mrs_sheet_preset WHERE customer_id IS NULL AND name=?", [$nm]) : one("SELECT * FROM mrs_sheet_preset WHERE customer_id=? AND name=?", [(int)$r['customer_id'], $nm]);
        $sp = sheet_preset_clean(['inc' => $sel['on'], 'off' => $sel['off'], 'type' => $r['report_type'] === 'custom' ? 'regular' : $r['report_type']] + ($old ? array_intersect_key(sheet_preset_clean(jd($old['spec'], [])), ['tables' => 1, 'extra' => 1]) : []));
        $js = json_encode($sp, JSON_UNESCAPED_UNICODE);
        if ($old) { q("UPDATE mrs_sheet_preset SET spec=?, updated_by=?, updated_at=? WHERE id=?", [$js, $me['id'], now(), $old['id']]); $pid = (int)$old['id']; }
        else $pid = (int)ins('mrs_sheet_preset', ['customer_id' => $sh ? null : (int)$r['customer_id'], 'name' => $nm, 'spec' => $js, 'created_by' => $me['id'], 'created_at' => now(), 'updated_by' => $me['id'], 'updated_at' => now()]);
        $sf = ['id' => $pid, 'name' => $nm]; $saved = " · 고객 표준 양식 '$nm' 저장";
    }
    upd('mrs_report', ['include_sel' => $sel === null ? null : je($sel), 'std_form_id' => $sf ? $sf['id'] : null, 'std_form_name' => $sf ? $sf['name'] : null, 'updated_at' => now()], $id);
    if ($sel !== null && b($in['save_default'] ?? false)) { need_form_save(); inc_customer_save((int)$r['customer_id'], $r['report_type'], $sel); }
    audit('report.include', $r['report_no'], $sel === null ? '기본 구성으로' : '포함 ' . count($sel['on']) . ' · 제외 ' . count($sel['off']) . (b($in['save_default'] ?? false) ? ' · 고객 기본으로 저장' : '') . $saved);
    out(report_detail($id));
});
/* 고객 기본 구성: type = regular·special·workplan·custom·sheet. sheet 는 장비(eq)의 이번 점검 로그 기준으로 고를 수 있는 항목을 표시 */
route('GET', 'customers/(\d+)/include', function ($cid) {
    need('customer.view'); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $type = (string)g('type', 'regular'); if (!isset(INC_TYPES[$type])) fail('알 수 없는 종류입니다.');
    $avail = null; $modes = ['cdot', '7mode']; $neq = 2; $logs = [];
    if ($type === 'sheet') {
        $ids = array_filter(array_map('intval', explode(',', (string)g('eq'))));
        $eqs = all("SELECT * FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL" . ($ids ? ' AND id IN (' . implode(',', $ids) . ')' : '') . " ORDER BY id", [$cid]);
        $ce = sheet_eq_ctx($eqs, sheet_pick_parse(g('logs'))); $avail = inc_avail($ce, (bool)user_sign_path(me())); $modes = inc_modes($ce); $neq = count($eqs);
        if (g('blank')) { $avail = null; $modes = $modes ?: ['cdot', '7mode']; } // 빈 양식: 로그가 없어도 모든 항목을 고를 수 있음
        $logs = sheet_logs_out($ce);
    }
    out(['type' => $type, 'items' => inc_resolve($type, ['PM'], $neq, inc_customer_sel($c, $type), null, $avail, $modes), 'customer_default' => inc_customer_sel($c, $type) !== null, 'logs' => $logs]);
});
route('PUT', 'customers/(\d+)/include', function ($cid) use ($in) {
    need_form_save(); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $type = (string)($in['type'] ?? ''); if (!isset(INC_TYPES[$type])) fail('알 수 없는 종류입니다.');
    $sel = b($in['reset'] ?? false) ? null : inc_sel_from_input($in, inc_resolve($type, ['PM'], 2, inc_customer_sel($c, $type), null, null, ['cdot', '7mode']));
    inc_customer_save((int)$cid, $type, $sel); audit('customer.include', $c['name'], INC_TYPES[$type] . ($sel === null ? ' 기본 구성 지움' : ' 기본 구성 저장'));
    out(['ok' => true]);
});
/* 점검 이력: 자동 줄(보고서 확정)은 '주요 내용'만 고칠 수 있고, 직접 넣은 줄은 모두 고치고 지울 수 있습니다 */
function history_input($in) {
    $d = s($in['date'] ?? '', 10); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d)) fail('점검일을 YYYY-MM-DD 로 넣어 주세요.');
    if ($d > today()) fail('점검일은 오늘보다 뒤일 수 없습니다.');
    $res = (string)($in['result'] ?? ''); if (!isset(HISTORY_RESULT[$res])) $res = '';
    return ['inspect_date' => $d, 'kind' => s($in['kind'] ?? '', 40) ?: '정기점검', 'target' => s($in['target'] ?? '', 300), 'engineer' => s($in['engineer'] ?? '', 100), 'result' => $res, 'note' => s($in['note'] ?? '', 500)];
}
/* 사이트 = 점검 이력 대장. 고객마다 보통 1개, 지역별로 나뉘면 2개 이상 */
route('GET', 'customers/(\d+)/sites', function ($cid) { need('customer.view'); if (!one("SELECT id FROM mrs_customer WHERE id=?", [$cid])) fail('고객을 찾을 수 없습니다.', 404); out(site_list($cid)); });
function site_input($in, $cid, $skip = 0) {
    $n = s($in['name'] ?? '', 100); if ($n === '') fail('사이트 이름을 넣어 주세요. (예: 본사, 대전센터)');
    if (one("SELECT id FROM mrs_site WHERE customer_id=? AND name=? AND id<>?", [(int)$cid, $n, (int)$skip])) fail("같은 이름의 사이트가 이미 있습니다: $n");
    return ['name' => $n, 'note' => s($in['note'] ?? '', 300)];
}
route('POST', 'customers/(\d+)/sites', function ($cid) use ($in) {
    $me = need_form_save(); $c = one("SELECT name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $d = site_input($in, $cid); $id = ins('mrs_site', $d + ['customer_id' => (int)$cid, 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
    audit('site.add', $c['name'], $d['name']); out(['id' => (int)$id, 'sites' => site_list($cid)]);
});
route('PUT', 'sites/(\d+)', function ($id) use ($in) {
    need_form_save(); $s = one("SELECT s.*, c.name cname FROM mrs_site s JOIN mrs_customer c ON c.id=s.customer_id WHERE s.id=?", [$id]); if (!$s) fail('사이트를 찾을 수 없습니다.', 404);
    $d = site_input($in, $s['customer_id'], $id); upd('mrs_site', $d + ['updated_at' => now()], $id);
    audit('site.edit', $s['cname'], $s['name'] . ($s['name'] !== $d['name'] ? ' → ' . $d['name'] : '')); out(['sites' => site_list($s['customer_id'])]);
});
/* 사이트 지우기: 이력 줄이 있거나 이 대장을 쓰는 점검 건이 있으면 지울 수 없습니다 (이력을 잃지 않게). 속한 장비는 '사이트 정하지 않음'이 됩니다 */
route('DELETE', 'sites/(\d+)', function ($id) {
    need_form_save(); $s = one("SELECT s.*, c.name cname FROM mrs_site s JOIN mrs_customer c ON c.id=s.customer_id WHERE s.id=?", [$id]); if (!$s) fail('사이트를 찾을 수 없습니다.', 404);
    $n = (int)val("SELECT COUNT(*) FROM mrs_report WHERE site_id=?", [$id]); if ($n) fail("이 대장을 쓰는 점검 건이 {$n}건 있어 지울 수 없습니다. 그 점검 건에서 대장을 먼저 바꿔 주세요.");
    $n = (int)val("SELECT COUNT(*) FROM mrs_inspect_history WHERE site_id=? AND src<>'wait'", [$id]); if ($n) fail("이 사이트의 점검 이력 대장에 {$n}줄이 있어 지울 수 없습니다. 줄을 먼저 지우거나 다른 대장으로 옮겨 주세요.");
    q("UPDATE mrs_equipment SET site_id=NULL WHERE site_id=?", [$id]); q("DELETE FROM mrs_site WHERE id=?", [$id]);
    audit('site.delete', $s['cname'], $s['name']); out(['sites' => site_list($s['customer_id'])]);
});
/* 대장의 이력 줄 (최근 3년, all=1 이면 전체) */
route('GET', 'sites/(\d+)/history', function ($id) {
    need('customer.view'); $s = site_get($id); if (!$s) fail('사이트를 찾을 수 없습니다.', 404);
    $rows = history_list($id, g('all') ? '' : history_from());
    out(['site' => $s, 'rows' => array_reverse($rows), 'from' => history_from(), 'years' => INC_HISTORY_YEARS, 'older' => (int)val("SELECT COUNT(*) FROM mrs_inspect_history WHERE site_id=? AND src<>'wait' AND inspect_date<>'' AND inspect_date<?", [$id, history_from()])]);
});
/* 과거 이력 한 줄 직접 입력 */
route('POST', 'sites/(\d+)/history', function ($id) use ($in) {
    $me = need_form_save(); $s = one("SELECT s.*, c.name cname FROM mrs_site s JOIN mrs_customer c ON c.id=s.customer_id WHERE s.id=?", [$id]); if (!$s) fail('사이트를 찾을 수 없습니다.', 404);
    $d = history_input($in); ins('mrs_inspect_history', $d + ['customer_id' => (int)$s['customer_id'], 'site_id' => (int)$id, 'summary' => '', 'src' => 'manual', 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
    audit('history.add', $s['cname'], $s['name'] . ' · ' . $d['inspect_date'] . ' ' . $d['kind']); out(['ok' => true]);
});
/* 점검 건 화면의 이력 카드 */
route('GET', 'reports/(\d+)/history', function ($id) { need('report.view'); out(history_report_view(report_get($id))); });
route('PUT', 'reports/(\d+)/history-note', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    history_note_set($r, s($in['note'] ?? '', 500)); audit('history.note', $r['report_no'], '이번 점검 줄 주요 내용'); out(history_report_view($r));
});
/* 이 점검 건이 쓸 대장 고르기 (확정 전까지). 이 점검 건의 줄도 고른 대장으로 옮깁니다 */
route('PUT', 'reports/(\d+)/site', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    $s = report_site_set($r, (int)($in['site_id'] ?? 0)); audit('report.site', $r['report_no'], '점검 이력 대장: ' . $s['name']); out(history_report_view(report_get($id)));
});
route('PUT', 'history/(\d+)', function ($id) use ($in) {
    need_form_save(); $h = one("SELECT h.*, c.name cname FROM mrs_inspect_history h JOIN mrs_customer c ON c.id=h.customer_id WHERE h.id=?", [$id]); if (!$h) fail('이력을 찾을 수 없습니다.', 404);
    if ($h['src'] === 'wait') fail('이력을 찾을 수 없습니다.', 404);
    $mv = []; if (!empty($in['site_id']) && (int)$in['site_id'] !== (int)$h['site_id']) { if (!site_get((int)$in['site_id'], (int)$h['customer_id'])) fail('이 고객의 점검 이력 대장이 아닙니다.'); $mv = ['site_id' => (int)$in['site_id']]; } // 다른 대장으로 옮기기
    if ($h['src'] === 'auto') upd('mrs_inspect_history', ['note' => s($in['note'] ?? '', 500), 'updated_at' => now()] + $mv, $id); // 보고서에서 온 줄: 날짜·판정은 보고서를 따름 (보고서 원본은 바뀌지 않음)
    else upd('mrs_inspect_history', history_input($in) + ['updated_at' => now()] + $mv, $id);
    audit('history.edit', $h['cname'], $h['inspect_date'] . ' ' . $h['kind']); out(['ok' => true]);
});
route('DELETE', 'history/(\d+)', function ($id) {
    need_form_save(); $h = one("SELECT h.*, c.name cname FROM mrs_inspect_history h JOIN mrs_customer c ON c.id=h.customer_id WHERE h.id=?", [$id]); if (!$h) fail('이력을 찾을 수 없습니다.', 404);
    if ($h['src'] === 'wait') fail('이력을 찾을 수 없습니다.', 404); // 자동 줄도 지울 수 있음 (이력 표에서만 지워지고 보고서는 그대로)
    q("DELETE FROM mrs_inspect_history WHERE id=?", [$id]); audit('history.delete', $h['cname'], $h['inspect_date'] . ' ' . $h['kind']); out(['ok' => true]);
});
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
    $me = need('report.view'); $scope = g('scope', 'all'); $kf = keep_from();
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
    if ($type === 'workplan') {
        $sub = isset(WORK_SUBTYPES[$sub]) ? $sub : 'etc'; $ds = default_steps(); // 모르는 종류는 기타 작업으로
        if (empty($plan['steps'])) $plan['steps'] = $ds[$sub] ?? $ds['etc'];
        if (!isset($plan['rollback'])) $plan['rollback'] = DEFAULT_ROLLBACK[$sub] ?? '';
        if (!isset($plan['location'])) $plan['location'] = $cust['site'] ?: $cust['address'];
    }
    $label = $type === 'workplan' ? (WORK_SUBTYPES[$sub] ?? '') . ' 작업계획서' : REPORT_TYPES[$type];
    // 점검일: 정기·특별점검은 엔지니어가 넣지 않으면 로그 수집일자로 (run_analysis 뒤 report_date_from_logs). 작업계획서는 작성일
    $idate = s($in['inspection_date'] ?? '', 20); $iauto = $type !== 'workplan' && (b($in['inspection_auto'] ?? false) || $idate === '');
    $d = ['customer_id' => (int)$cust['id'], 'report_type' => $type, 'work_subtype' => $sub, 'template_id' => $tid, 'inspection_date' => $iauto ? '' : ($idate ?: today()), 'inspection_src' => $iauto ? '' : 'input',
        'service_codes' => je(array_values(array_intersect((array)($in['service_codes'] ?? []), SERVICE_CODES))), 'plan' => je((object)$plan), 'variant' => variant_for(count($eids)),
        'title' => s($in['title'] ?? '', 300) ?: "{$cust['name']} $label", 'include_perf' => b($in['include_perf'] ?? true) ? 1 : 0, 'updated_at' => now()];
    if (!empty($in['engineer_id']) && one("SELECT id FROM mrs_user WHERE id=? AND is_active=1", [(int)$in['engineer_id']])) $d['engineer_id'] = (int)$in['engineer_id'];
    if ($isNew && !empty($in['std_form_id'])) { $sf = std_form_get($cust['id'], (int)$in['std_form_id']); // 고객 표준 양식: 고른 때의 구성을 이 점검 건에 복사 (뒤에 양식을 고쳐도 이 점검 건은 그대로)
        $d['include_sel'] = je(std_form_sel($sf['spec'])); $d['std_form_id'] = $sf['id']; $d['std_form_name'] = $sf['name']; }
    if ($isNew) { $sel = fb_current($cust['id'], $type); if ($sel) $d['form_id'] = (int)$sel['form_id'];
        // 같은 고객·같은 양식의 지난 보고서에 넣은 입력 칸·표 줄(점검 이력, IP, LUN 등)을 이어받음. 엔지니어가 이번 값으로 고칩니다
        if (!empty($d['form_id']) && ($pv = one("SELECT * FROM mrs_report WHERE customer_id=? AND form_id=? ORDER BY id DESC LIMIT 1", [$cust['id'], $d['form_id']]))) {
            $px = jd($pv['form_extra'] ?? '', []); unset($px['_from']); $psp = report_form_spec($pv);
            // 점검 이력 표: 지난 보고서의 '이번 점검' 줄(자동으로 붙던 줄)을 과거 줄로 남김
            if ($psp && (string)$pv['inspection_date'] !== '') foreach ($psp['sections'] as $si => $sec) if ($sec['type'] === 'table' && !empty($sec['history'])) {
                $rows = fb_history_merge($sec['columns'], fb_extra_rows($px, (string)$si, $sec), $pv['inspection_date'], engineer_of($pv)['name'], fb_history_what($pv['inspection_date'], REPORT_TYPES[$pv['report_type']] ?? ''));
                if ($rows) $px[(string)$si] = ['title' => (string)($sec['title'] ?? ''), 'rows' => array_slice($rows, -100)];
            }
            if ($px) { $px['_from'] = $pv['report_no']; $d['form_extra'] = je((object)$px); } }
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
    need('report.create'); db()->beginTransaction(); $rid = report_apply(null, $in, true); run_analysis(report_get($rid)); db()->commit();
    $r = report_get($rid); audit('report.create', $r['report_no'], $r['title']); out(report_detail($rid));
});
route('GET', 'reports/(\d+)', function ($id) { need('report.view'); out(report_detail($id)); });
route('PUT', 'reports/(\d+)', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r); db()->beginTransaction(); report_apply((int)$id, $in, false); run_analysis(report_get($id), false);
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
    upd('mrs_report', ['ai_chat' => je(array_slice($chat, -30))], $id);
    audit('report.ai_chat', $r['report_no'], $t['model'] . ' · Claude 전송 (가린 이름 ' . $t['masked'] . '개)');
    out(['chat' => array_slice($chat, -30)]);
});
function report_form_eqs($rid) { return array_map(function ($e) { return ['id' => (int)$e['id'], 'label' => 'System ' . $e['seq'] . ' ' . ($e['name'] ?: $e['model'])]; }, report_eq_links($rid)); }
function report_form_spec($r) { if (empty($r['form_id'])) return null; $f = one("SELECT spec FROM mrs_form WHERE id=?", [$r['form_id']]); return $f ? fb_clean(jd($f['spec'], [])) : null; }
/* 고객 점검양식 표에 이 보고서만 넣을 줄 (점검 이력: 날짜·담당자 등). 다시 [보고서 생성]하면 파일에 들어갑니다 */
route('PUT', 'reports/(\d+)/form-extra', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r); $sp = report_form_spec($r); if (!$sp) fail('이 보고서는 고객 점검양식을 쓰지 않습니다.');
    $eqs = report_form_eqs($id); $x = fb_extra_clean((array)($in['extra'] ?? []), $sp, array_column($eqs, 'id'));
    if (strlen(je((object)$x)) > 60000) fail('양식에 넣은 내용이 너무 깁니다. 표의 줄 수를 줄여 주세요.');
    upd('mrs_report', ['form_extra' => je((object)$x), 'updated_at' => now()], $id);
    audit('report.form_extra', $r['report_no'], array_sum(array_map(function ($v) { return isset($v['rows']) ? count($v['rows']) : 0; }, array_filter($x, 'is_array'))) . '줄');
    out(['form_tables' => fb_extra_tables($sp, $x, $eqs), 'form_inputs' => fb_inputs_out($sp, $x, $eqs)]);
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
    else $res = ai_generate($r['report_type'], $r['work_subtype'], $ctx['customer']['name'], $ctx['equipments'], trim("서비스 코드\n" . implode("\n", $svc) . "\n\n" . s($in['notes'] ?? '', 4000)), $t0);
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
    if ($r['status'] === 'review') { upd('mrs_report', ['status' => 'draft', 'updated_at' => now()], $id); $to = 'generate'; }
    elseif ((int)$r['diagnosis_reviewed']) { upd('mrs_report', ['diagnosis_reviewed' => 0, 'updated_at' => now()], $id); $to = 'diagnosis'; }
    else fail('더 돌아갈 단계가 없습니다. 로그와 기본 정보는 [정보 수정]과 [로그 넣기]로 고칠 수 있습니다.');
    audit('report.step_back', $r['report_no'], $to === 'generate' ? '보고서 생성 전으로' : '진단 의견 검토로');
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
route('PUT', 'reports/(\d+)/finalize', function ($id) use ($in) {
    need('report.edit'); $r = report_get($id); report_lock_check($r);
    if ($r['status'] === 'draft') fail('먼저 보고서(검토본)를 생성하세요.');
    $vis = []; foreach ((array)($in['visual_inspection'] ?? []) as $eid => $items) foreach ((array)$items as $k => $v) if (in_array($v, VISUAL_CHOICES, true)) $vis[(string)$eid][$k] = $v;
    upd('mrs_report', ['visual_inspection' => je((object)$vis), 'final_comment' => trim((string)($in['final_comment'] ?? '')), 'updated_at' => now()], $id); // 입력값은 임시 저장
    $miss = missing_for_completion(report_get($id));
    if ($miss) fail('필수 항목 누락: ' . implode(' / ', $miss));
    $warn = generate_files(report_get($id), true);
    upd('mrs_report', ['status' => 'completed', 'completed_at' => now()], $id); history_sync_report(report_get($id)); // 점검 이력에 이번 점검 한 줄 (자동)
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
    ins('mrs_mail_log', ['report_id' => (int)$id, 'recipients' => je($to), 'cc' => je($cc), 'subject' => $subject, 'status' => $status, 'error' => $err, 'sent_by' => $me['id'], 'created_at' => now()]);
    audit('report.send', $r['report_no'], "$status: " . implode(', ', $to));
    if ($status === 'failed') fail("메일 발송 실패: $err", 502);
    out(report_detail($id));
});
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
    if ((int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [$r['customer_id']])) fail('이 고객은 "AI 사용 안 함"으로 설정되어 있어 스캔을 AI 로 보낼 수 없습니다. 스캔을 보면서 ⑤ 육안 점검에 직접 넣어 주세요.');
    if (!conf('anthropic_key')) fail('AI 설정(API 키)이 없어 스캔을 읽을 수 없습니다. [시스템 설정]에서 넣거나, 스캔을 보면서 ⑤ 육안 점검에 직접 넣어 주세요.');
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
            'log_at' => $known ? max($known) : '', 'log_ids' => array_map(function ($l) { return (int)$l['id']; }, $mine), 'cmd_checks' => cmd_check_rows($parsed, 'special'), 'util' => $parsed['util'] ?? null];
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
        if (!$blank && g('save') && array_intersect(['report.edit', 'customer.edit'], me()['perms'])) inc_customer_save((int)$cust['id'], 'sheet', $sel);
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
    sheet_send($c, report_eq_links($id), report_no_disp($r), report_no_disp($r), 'report', $type, $r['engineer_id'] ?: me()['id'], $r['inspection_date'] ?? '', report_sheet_ctx($r), history_for_report($r, $ctx), $r, sheet_sel_from_report(inc_report_items($r, $ctx)));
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
    sheet_send($c, $eqs, $code, $code, 'customer', $type, $main['id'] ?? $me['id']);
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
    foreach (['mrs_report_file', 'mrs_report_equipment', 'mrs_report_log', 'mrs_report_log_used', 'mrs_mail_log', 'mrs_sign_request'] as $t) q("DELETE FROM $t WHERE report_id=?", [$id]);
    foreach (['mrs_log_file', 'mrs_perf_archive'] as $t) q("UPDATE $t SET used_report_id=0 WHERE used_report_id=?", [$id]); // 이 보고서로 초기화한 로그는 지난 점검으로 남김
    q("DELETE FROM mrs_inspect_history WHERE report_id=? AND src='wait'", [$id]); // 확정 전에 적어 둔 '이번 점검' 메모는 보고서와 함께 지움
    q("UPDATE mrs_inspect_history SET report_id=NULL, src='manual' WHERE report_id=?", [$id]); // 점검 이력은 남김 (직접 입력 줄로 바뀌어 고치거나 지울 수 있음)
    q("DELETE FROM mrs_report WHERE id=?", [$id]); audit('report.delete', $r['report_no'], $r['title']); out(['ok' => true]);
});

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

worklog_routes($in); incident_routes($in); wlextra_routes($in); // 작업 일지 (v31) · 장애 건과 벤더 케이스 (v32)

/* ---------- 실행 ---------- */
foreach ($R as [$m, $re, $fn]) {
    if ($m === $method && preg_match($re, $path, $mm)) { array_shift($mm); $fn(...$mm); }
}
fail('요청한 기능을 찾을 수 없습니다.', 404);
