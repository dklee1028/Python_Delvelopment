<?php
/* MRS - API 진입점.  호출: api/index.php?p=리소스/경로&쿼리...
   일부 웹호스팅은 PUT/DELETE/PATCH 를 막으므로 화면은 항상 POST + X-HTTP-Method-Override 헤더로 보냅니다. */
// 올린 파일이 빠졌거나 호스팅 PHP 에서 읽지 못하는 파일이 있으면, 빈 500 대신 어떤 파일인지 화면에 알려 줌 (2026-12-11 업데이트 뒤 로그인 500)
register_shutdown_function(function () {
    $e = error_get_last(); if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR], true)) return;
    while (ob_get_level()) @ob_end_clean();
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
    echo json_encode(['detail' => '서버 PHP 오류: ' . basename((string)$e['file']) . ' ' . (int)$e['line'] . '번째 줄 - ' . mb_substr(preg_replace('/\s+/', ' ', (string)$e['message']), 0, 200, 'UTF-8') . ' (PHP ' . PHP_VERSION . ')'], JSON_UNESCAPED_UNICODE);
});
$MRS_INC = ['lib.php', 'routes'];
foreach ($MRS_INC as $__f) if (!file_exists(__DIR__ . "/$__f")) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['detail' => "서버에 파일이 빠져 있습니다: api/$__f. 전체 묶음 zip 을 다시 올려 주세요."], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
require __DIR__ . '/lib.php';
$__miss = []; foreach (['catalog', 'parser', 'analyzer', 'ai', 'mailer', 'pptx_kit', 'pptx_report', 'pdf', 'pdf_report', 'xlsx', 'custom_template', 'report_service', 'perf', 'cdot_checks', 'mode7_checks', 'util', 'backup', 'inspect', 'approval', 'retention', 'os_risk', 'firmware', 'form_builder', 'form_fill', 'pdf_read', 'layout_form', 'log_values', 'vision_form', 'scan_read', 'kb_guide', 'parts', 'qr', 'qr_stamp', 'sign', 'sign_page', 'include', 'diag_doc', 'done_report', 'worklog', 'incident', 'wlextra', 'usage'] as $f) if (is_file(__DIR__ . "/inc/$f.php")) require __DIR__ . "/inc/$f.php"; else $__miss[] = "api/inc/$f.php";
if ($__miss) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['detail' => '서버에 파일이 빠져 있습니다: ' . implode(', ', $__miss) . '. 전체 묶음 zip 을 다시 올려 주세요.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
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
if (!$public && !(!empty($_SERVER['HTTP_X_MRS_COLLECTOR']) && empty($_COOKIE['MRSSESS']))) session_start(); // MRS 수집기 열쇠로 온 요청은 세션 파일을 만들지 않음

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
if ($path !== 'health' && (backup_monthly_due() || inspect_remind_due() || approval_remind_due() || retention_remind_due() || case_remind_due() || usage_archive_due())) register_shutdown_function(function () {
    while (ob_get_level()) @ob_end_flush(); @flush(); if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    @ignore_user_abort(true); @set_time_limit(600);
    try { inspect_remind_run(); } catch (Throwable $e) { error_log('MRS 점검 알림 실패: ' . $e->getMessage()); }
    try { approval_remind_run(); } catch (Throwable $e) { error_log('MRS 승인 알림 실패: ' . $e->getMessage()); }
    try { retention_remind_run(); } catch (Throwable $e) { error_log('MRS 자료 정리 알림 실패: ' . $e->getMessage()); }
    try { case_remind_run(); } catch (Throwable $e) { error_log('MRS 멈춘 케이스 알림 실패: ' . $e->getMessage()); }
    try { usage_archive_run(); } catch (Throwable $e) { error_log('MRS 사용 기록 보관 실패: ' . $e->getMessage()); } // 2.2.0: 지난달 클릭 기록 파일을 DB 에 보관, 오래된 원본 줄 정리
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
        } elseif (($tk = (string)($_SERVER['HTTP_X_MRS_COLLECTOR'] ?? '')) !== '' && strpos((string)($GLOBALS['path'] ?? ''), 'collect/') === 0) {
            $u = collector_user($tk); // MRS 수집기(윈도우 프로그램): 수집기 열쇠로 collect/ 길만 (2026-12-15)
            if ($u) $u['perms'] = effective_perms($u);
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

/* 길(route)은 기능별 파일에 있습니다. 위에서부터 차례로 등록하고, 먼저 등록한 길이 먼저 맞습니다.
   새 기능은 routes/ 에 파일을 하나 더 만들고 아래 목록에 이름만 넣으면 됩니다. */
foreach (['auth_users', 'customers', 'logs', 'forms', 'collect', 'pms_sync', 'site_split', 'report_core', 'report_parts', 'reports', 'sign_sheet', 'settings', 'usage', 'qr'] as $rf) require __DIR__ . "/routes/$rf.php";
worklog_routes($in); incident_routes($in); wlextra_routes($in); // 작업 일지 (v31) · 장애 건과 벤더 케이스 (v32)

/* ---------- 실행 ---------- */
foreach ($R as [$m, $re, $fn]) {
    if ($m === $method && preg_match($re, $path, $mm)) { array_shift($mm); $fn(...$mm); }
}
fail('요청한 기능을 찾을 수 없습니다.', 404);
