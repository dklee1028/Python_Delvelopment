<?php
/* MRS API 길(route): 사용 기록(화면 클릭) 모으기와 관리자 전용 모니터링 (MRS 2.2.0, 2026-12-19)
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. 함수는 api/inc/usage.php.
   - track/clicks: 로그인한 모든 사용자의 화면이 보냄 (기록만, 읽기 없음)
   - usage/...: 관리자(역할 admin)만. 팀장·엔지니어·조회자는 권한을 켜도 볼 수 없음 (사용자 지시 "관리자만 볼수 있도록") */
if (!function_exists('route')) { http_response_code(404); exit; }

route('POST', 'track/clicks', function () use ($in) {
    $u = need_login();
    if (!usage_on()) out(['ok' => true, 'on' => false, 'n' => 0]);
    out(['ok' => true, 'on' => true, 'n' => usage_record($u, $in['ev'] ?? [], (string)($in['sess'] ?? ''))]);
});

route('GET', 'usage/summary', function () { need_admin(); out(usage_summary($_GET)); });

// 클릭 위치 지도: 한 화면의 좌표 (최근 5,000개)
route('GET', 'usage/points', function () {
    need_admin(); $R = usage_range(g('period', 'week'), g('date'));
    $page = usage_clean_page(g('page')); if ($page === '') fail('화면을 고르세요.');
    [$w, $p] = usage_where($R['from'], $R['to'], (int)g('user', 0), $page);
    $pts = all("SELECT x, y, vw, vh, area, target, flag FROM mrs_click_log$w AND vw>0 ORDER BY id DESC LIMIT 5000", $p);
    out(['page' => $page, 'from' => $R['from'], 'to' => $R['to'], 'points' => array_map(function ($r) { return [(int)$r['x'], (int)$r['y'], (int)$r['vw'], (int)$r['vh'], $r['area'], $r['target'], $r['flag']]; }, $pts)]);
});

// 클릭 원본 목록 (100줄씩)
route('GET', 'usage/raw', function () {
    need_admin();
    $f = preg_match('/^\d{4}-\d{2}-\d{2}$/', g('from')) ? g('from') : date('Y-m-d', strtotime('-6 days')); $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', g('to')) ? g('to') : today();
    [$w, $p] = usage_where($f, $t, (int)g('user', 0), usage_clean_page(g('page')));
    if (($qq = trim((string)g('q'))) !== '') { $w .= " AND (target LIKE ? OR page_title LIKE ? OR user_name LIKE ?)"; $like = '%' . $qq . '%'; array_push($p, $like, $like, $like); }
    if (in_array(g('flag'), ['rage', 'err'], true)) { $w .= " AND flag=?"; $p[] = g('flag'); }
    $off = max(0, (int)g('off', 0));
    out(['from' => $f, 'to' => $t, 'total' => (int)val("SELECT COUNT(*) FROM mrs_click_log$w", $p), 'off' => $off,
        'rows' => all("SELECT id, at, user_id, user_name, page, page_title, target, tag, area, x, y, vw, vh, flag FROM mrs_click_log$w ORDER BY at DESC, id DESC LIMIT 100 OFFSET $off", $p)]);
});

// DB 에 보관한 기록 파일
route('GET', 'usage/files', function () {
    need_admin();
    out(['files' => array_map(function ($f) { return ['id' => (int)$f['id'], 'name' => $f['name'], 'from' => $f['d_from'], 'to' => $f['d_to'], 'kind' => $f['kind'], 'fmt' => $f['fmt'], 'rows' => (int)$f['n_rows'], 'size' => (int)$f['size_bytes'], 'note' => $f['note'], 'by' => $f['created_name'], 'at' => $f['created_at']]; },
        all("SELECT id, name, d_from, d_to, kind, fmt, n_rows, size_bytes, note, created_name, created_at FROM mrs_click_file ORDER BY created_at DESC, id DESC")),
        'on' => usage_on(), 'keep_months' => usage_keep_months(), 'raw_from' => (string)val("SELECT MIN(day) FROM mrs_click_log"), 'raw_rows' => (int)val("SELECT COUNT(*) FROM mrs_click_log"),
        'archive_month' => get_setting('click_archive_month', '')]);
});
route('POST', 'usage/files', function () use ($in) {
    $me = need_admin();
    $f = (string)($in['from'] ?? ''); $t = (string)($in['to'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) || $f > $t) fail('기간을 바르게 고르세요 (시작일 ≤ 끝일).');
    if (strtotime($t) - strtotime($f) > 366 * 86400) fail('한 번에 1년(366일)까지만 만들 수 있습니다.');
    $ids = usage_store_files($f, $t, 'manual', s($in['note'] ?? '', 300), $me);
    audit('usage.file', "$f ~ $t", count($ids) . '개 파일');
    out(['ok' => true, 'ids' => $ids]);
});
route('GET', 'usage/files/(\d+)/download', function ($id) {
    need_admin(); $f = one("SELECT * FROM mrs_click_file WHERE id=?", [$id]); if (!$f) fail('파일이 없습니다.', 404);
    $tmp = tempnam(sys_get_temp_dir(), 'clk'); file_put_contents($tmp, usage_file_bytes($f)); register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
    audit('usage.download', $f['name']);
    send_file($tmp, $f['name'], $f['fmt'] === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=utf-8');
});
route('DELETE', 'usage/files/(\d+)', function ($id) {
    need_admin(); $f = one("SELECT id, name FROM mrs_click_file WHERE id=?", [$id]); if (!$f) fail('파일이 없습니다.', 404);
    q("DELETE FROM mrs_click_file WHERE id=?", [$id]); audit('usage.file_delete', $f['name']); out(['ok' => true]);
});

// 모으기 켜고 끄기, 원본 보관 기간
route('PUT', 'usage/settings', function () use ($in) {
    need_admin();
    if (array_key_exists('on', $in)) set_setting('click_track_on', b($in['on']) ? '1' : '0');
    if (array_key_exists('keep_months', $in)) set_setting('click_keep_months', (string)max(0, min(120, (int)$in['keep_months'])));
    audit('usage.settings', '', 'on=' . (usage_on() ? 1 : 0) . ' keep=' . usage_keep_months());
    out(['ok' => true, 'on' => usage_on(), 'keep_months' => usage_keep_months()]);
});
// 지난달까지 기록 파일을 지금 바로 만들기 (매달 자동으로 하는 일을 관리자가 앞당김)
route('POST', 'usage/archive', function () {
    need_admin(); set_setting('click_archive_month', ''); usage_archive_run(); audit('usage.archive');
    out(['ok' => true]);
});
