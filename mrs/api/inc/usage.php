<?php
/* 사용 기록(화면 클릭) — 관리자 전용 모니터링 (MRS 2.2.0, 2026-12-19)
   사용자 지시(이동구 2026-12-19): "클릭위치마다 로그를남겨 데이타를 누적한다... 이것은 관리자만 볼수 있도록 화면을 제공하고 시스템 개선에 사용할 수 있도록 한다...
   일/주/월/년간을 모니터링 할 수 있도록 한다. 파일을 db에 보관하고 다운로드 가능하게 한다."
   - 화면(assets/js/usage.js)이 클릭마다 화면 이름·누른 곳 이름·영역·좌표를 모아 몇 초마다 track/clicks 로 보냅니다. 입력한 값(글자·비밀번호)은 보내지 않습니다.
   - mrs_click_log = 원본 한 줄씩, mrs_click_day = 날짜·화면·누른 곳·사용자별 합계(오래 둠, 일·주·월·년 모니터링이 이것을 읽음).
   - mrs_click_file = DB 안에 보관하는 기록 파일(엑셀). 서버 폴더가 아니라 DB 에 base64 글자로 넣습니다(사용자 지시 "파일을 db에 보관").
     매달 첫 요청 때 지난달 기록 파일을 저절로 만들고(cron 없음), 관리자가 기간을 골라 언제든 만들 수 있습니다.
   - 원본 줄은 보관 기간(기본 24개월, 0 = 무기한)이 지나고 그 달 기록 파일이 DB 에 있을 때만 지웁니다. 합계와 기록 파일은 지우지 않습니다. */

const USAGE_AREAS = ['top', 'nav', 'subnav', 'view', 'modal', 'other'];
const USAGE_FLAGS = ['', 'rage', 'err'];
const USAGE_XLSX_RAW = 20000;   // 엑셀 '원본' 시트에 넣는 최대 줄 수 (넘는 줄은 CSV 파일로 나눠 함께 보관). 엑셀은 메모리에서 만들어 공유 호스팅 메모리 한도를 넘지 않게
const USAGE_CSV_PART = 150000;  // CSV 한 파일의 최대 줄 수 (DB 한 칸이 너무 커지지 않게)

function usage_on() { return get_setting('click_track_on', '1') === '1'; }
function usage_keep_months() { return max(0, (int)get_setting('click_keep_months', '24')); }
function need_admin() { $u = need_login(); if (($u['role'] ?? '') !== 'admin') fail('관리자만 볼 수 있습니다.', 403); return $u; }

/* 기간: day / week(월~일) / month / year. 기준일과 앞 기간도 함께 */
function usage_range($period, $date) {
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date) && strtotime($date) ? $date : today();
    $t = strtotime($d);
    switch ($period) {
        case 'day': $f = $d; $to = $d; $pf = date('Y-m-d', strtotime('-1 day', $t)); $pt = $pf; break;
        case 'month': $f = date('Y-m-01', $t); $to = date('Y-m-t', $t); $pm = strtotime('-1 month', strtotime($f)); $pf = date('Y-m-01', $pm); $pt = date('Y-m-t', $pm); break;
        case 'year': $f = date('Y-01-01', $t); $to = date('Y-12-31', $t); $y = (int)date('Y', $t) - 1; $pf = "$y-01-01"; $pt = "$y-12-31"; break;
        default: $period = 'week'; $f = date('Y-m-d', strtotime('-' . ((int)date('N', $t) - 1) . ' days', $t)); $to = date('Y-m-d', strtotime('+6 days', strtotime($f)));
            $pf = date('Y-m-d', strtotime('-7 days', strtotime($f))); $pt = date('Y-m-d', strtotime('-7 days', strtotime($to)));
    }
    return ['period' => $period, 'date' => $d, 'from' => $f, 'to' => $to, 'prev_from' => $pf, 'prev_to' => $pt];
}
/* 사용자·화면 거르기 조건 (표 별칭 없이) */
function usage_where($from, $to, $user = 0, $page = '') {
    $w = " WHERE day>=? AND day<=?"; $p = [$from, $to];
    if ($user) { $w .= " AND user_id=?"; $p[] = (int)$user; }
    if ($page !== '') { $w .= " AND page=?"; $p[] = $page; }
    return [$w, $p];
}
function usage_clean_page($v) { return substr(preg_replace('/[^a-z0-9_-]/i', '', (string)$v), 0, 60); }
function usage_clean_text($v, $n) { return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v)), 0, $n); }

/* 화면이 보낸 클릭 묶음을 저장 */
function usage_record($u, $ev, $sess) {
    $now = time(); $n = 0; $agg = [];
    db()->beginTransaction();
    try {
        foreach (array_slice(is_array($ev) ? $ev : [], 0, 300) as $e) {
            if (!is_array($e)) continue;
            $page = usage_clean_page($e['page'] ?? ''); $target = usage_clean_text($e['t'] ?? '', 200);
            if ($page === '' && $target === '') continue;
            $ts = $now - (int)floor(max(0, min(21600000, (int)($e['dt'] ?? 0))) / 1000); // 화면이 모아 둔 동안 지난 시간(최대 6시간)만큼 앞으로
            $at = date('Y-m-d H:i:s', $ts); $day = substr($at, 0, 10);
            $area = (string)($e['area'] ?? ''); if (!in_array($area, USAGE_AREAS, true)) $area = 'other';
            $flag = (string)($e['flag'] ?? ''); if (!in_array($flag, USAGE_FLAGS, true)) $flag = '';
            $ci = function ($k) use ($e) { return max(0, min(100000, (int)($e[$k] ?? 0))); };
            ins('mrs_click_log', ['at' => $at, 'day' => $day, 'user_id' => (int)$u['id'], 'user_name' => mb_substr($u['full_name'] ?: $u['username'], 0, 110), 'role' => substr((string)$u['role'], 0, 20),
                'page' => $page, 'page_title' => usage_clean_text($e['title'] ?? '', 100), 'target' => $target, 'tag' => substr(preg_replace('/[^a-z0-9-]/', '', strtolower((string)($e['tag'] ?? ''))), 0, 20),
                'area' => $area, 'x' => $ci('x'), 'y' => $ci('y'), 'vw' => $ci('vw'), 'vh' => $ci('vh'), 'flag' => $flag, 'sess' => substr(preg_replace('/[^a-z0-9]/i', '', (string)$sess), 0, 20)]);
            $k = "$day\x1f$page\x1f$target";
            $agg[$k] = $agg[$k] ?? [$day, $page, $target, 0, 0, 0];
            $agg[$k][3]++; if ($flag === 'rage') $agg[$k][4]++; if ($flag === 'err') $agg[$k][5]++;
            $n++;
        }
        foreach ($agg as [$day, $page, $target, $c, $r, $x]) {
            $s = q("UPDATE mrs_click_day SET n=n+?, n_rage=n_rage+?, n_err=n_err+? WHERE day=? AND page=? AND target=? AND user_id=?", [$c, $r, $x, $day, $page, $target, (int)$u['id']]);
            if (!$s->rowCount()) ins('mrs_click_day', ['day' => $day, 'page' => $page, 'target' => $target, 'user_id' => (int)$u['id'], 'n' => $c, 'n_rage' => $r, 'n_err' => $x]);
        }
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    return $n;
}

/* 모니터링 한 화면에 필요한 값 전부 */
function usage_summary($g) {
    $R = usage_range($g['period'] ?? 'week', $g['date'] ?? '');
    $user = (int)($g['user'] ?? 0); $page = usage_clean_page($g['page'] ?? '');
    [$w, $p] = usage_where($R['from'], $R['to'], $user, $page);
    [$pw, $pp] = usage_where($R['prev_from'], $R['prev_to'], $user, $page);
    $tot = one("SELECT COALESCE(SUM(n),0) n, COUNT(DISTINCT user_id) u, COUNT(DISTINCT page) pg, COALESCE(SUM(n_rage),0) r, COALESCE(SUM(n_err),0) e FROM mrs_click_day$w", $p);
    $prev = one("SELECT COALESCE(SUM(n),0) n, COUNT(DISTINCT user_id) u, COUNT(DISTINCT page) pg, COALESCE(SUM(n_rage),0) r, COALESCE(SUM(n_err),0) e FROM mrs_click_day$pw", $pp);
    $rawMin = (string)val("SELECT MIN(day) FROM mrs_click_log"); $rawOk = $rawMin !== '' && $rawMin <= $R['from'];
    // 막대: 일 = 시간별(원본), 주·월 = 날짜별, 년 = 달별
    $series = [];
    if ($R['period'] === 'day') {
        $cur = []; foreach (all("SELECT SUBSTR(at,12,2) h, COUNT(*) n, COUNT(DISTINCT user_id) u FROM mrs_click_log$w GROUP BY SUBSTR(at,12,2)", $p) as $r) $cur[(int)$r['h']] = $r;
        $pv = []; foreach (all("SELECT SUBSTR(at,12,2) h, COUNT(*) n FROM mrs_click_log$pw GROUP BY SUBSTR(at,12,2)", $pp) as $r) $pv[(int)$r['h']] = (int)$r['n'];
        for ($h = 0; $h < 24; $h++) $series[] = ['k' => sprintf('%02d', $h), 'label' => $h . '시', 'n' => (int)($cur[$h]['n'] ?? 0), 'u' => (int)($cur[$h]['u'] ?? 0), 'prev' => $pv[$h] ?? 0];
    } elseif ($R['period'] === 'year') {
        $cur = []; foreach (all("SELECT SUBSTR(day,6,2) m, SUM(n) n, COUNT(DISTINCT user_id) u FROM mrs_click_day$w GROUP BY SUBSTR(day,6,2)", $p) as $r) $cur[(int)$r['m']] = $r;
        $pv = []; foreach (all("SELECT SUBSTR(day,6,2) m, SUM(n) n FROM mrs_click_day$pw GROUP BY SUBSTR(day,6,2)", $pp) as $r) $pv[(int)$r['m']] = (int)$r['n'];
        for ($m = 1; $m <= 12; $m++) $series[] = ['k' => sprintf('%02d', $m), 'label' => $m . '월', 'n' => (int)($cur[$m]['n'] ?? 0), 'u' => (int)($cur[$m]['u'] ?? 0), 'prev' => $pv[$m] ?? 0];
    } else {
        $cur = []; foreach (all("SELECT day, SUM(n) n, COUNT(DISTINCT user_id) u FROM mrs_click_day$w GROUP BY day", $p) as $r) $cur[$r['day']] = $r;
        $pv = []; foreach (all("SELECT day, SUM(n) n FROM mrs_click_day$pw GROUP BY day", $pp) as $r) $pv[$r['day']] = (int)$r['n'];
        $dn = ['', '월', '화', '수', '목', '금', '토', '일'];
        for ($t = strtotime($R['from']), $i = 0; $t <= strtotime($R['to']); $t = strtotime('+1 day', $t), $i++) {
            $d = date('Y-m-d', $t); $pd = date('Y-m-d', strtotime(($R['period'] === 'week' ? '-7 days' : '-1 month'), $t));
            $series[] = ['k' => $d, 'label' => $R['period'] === 'week' ? $dn[(int)date('N', $t)] . ' ' . date('n/j', $t) : date('j', $t) . '일', 'n' => (int)($cur[$d]['n'] ?? 0), 'u' => (int)($cur[$d]['u'] ?? 0), 'prev' => $pv[$pd] ?? 0];
        }
    }
    $pages = all("SELECT page, SUM(n) n, COUNT(DISTINCT user_id) u, SUM(n_rage) r, SUM(n_err) e FROM mrs_click_day$w GROUP BY page ORDER BY SUM(n) DESC", $p);
    $targets = all("SELECT page, target, SUM(n) n, COUNT(DISTINCT user_id) u, SUM(n_rage) r, SUM(n_err) e FROM mrs_click_day$w GROUP BY page, target ORDER BY SUM(n) DESC LIMIT 30", $p);
    $flags = all("SELECT page, target, SUM(n) n, SUM(n_rage) r, SUM(n_err) e FROM mrs_click_day$w GROUP BY page, target HAVING SUM(n_rage)+SUM(n_err)>0 ORDER BY SUM(n_err)+SUM(n_rage) DESC LIMIT 15", $p);
    $names = []; foreach (all("SELECT id, username, full_name, role FROM mrs_user") as $x) $names[(int)$x['id']] = ['name' => $x['full_name'] ?: $x['username'], 'role' => ROLE_LABELS[$x['role']] ?? $x['role']];
    $users = [];
    foreach (all("SELECT user_id, SUM(n) n, COUNT(DISTINCT day) days, COUNT(DISTINCT page) pg FROM mrs_click_day$w GROUP BY user_id ORDER BY SUM(n) DESC", $p) as $x) {
        $uid = (int)$x['user_id'];
        $top = one("SELECT page, SUM(n) n FROM mrs_click_day WHERE day>=? AND day<=? AND user_id=?" . ($page !== '' ? " AND page=?" : '') . " GROUP BY page ORDER BY SUM(n) DESC LIMIT 1", array_merge([$R['from'], $R['to'], $uid], $page !== '' ? [$page] : []));
        $users[] = ['user_id' => $uid, 'name' => $names[$uid]['name'] ?? ('#' . $uid . ' (지운 사용자)'), 'role' => $names[$uid]['role'] ?? '', 'n' => (int)$x['n'], 'days' => (int)$x['days'], 'pages' => (int)$x['pg'],
            'top_page' => $top['page'] ?? '', 'last_at' => (string)val("SELECT MAX(at) FROM mrs_click_log WHERE user_id=? AND day>=? AND day<=?", [$uid, $R['from'], $R['to']])];
    }
    // 요일 × 시간 (원본에서)
    $heat = array_fill(0, 7, array_fill(0, 24, 0));
    foreach (all("SELECT day, SUBSTR(at,12,2) h, COUNT(*) n FROM mrs_click_log$w GROUP BY day, SUBSTR(at,12,2)", $p) as $r) $heat[(int)date('N', strtotime($r['day'])) - 1][(int)$r['h']] += (int)$r['n'];
    $areas = []; foreach (all("SELECT area, COUNT(*) n FROM mrs_click_log$w GROUP BY area", $p) as $r) $areas[$r['area'] ?: 'other'] = (int)$r['n'];
    $mob = one("SELECT COUNT(*) n, SUM(CASE WHEN vw>0 AND vw<900 THEN 1 ELSE 0 END) m FROM mrs_click_log$w", $p);
    $live = one("SELECT COUNT(*) n, COUNT(DISTINCT user_id) u FROM mrs_click_log WHERE at>=?", [date('Y-m-d H:i:s', time() - 300)]);
    $i = function ($r) { return array_map(function ($v) { return is_numeric($v) ? (int)$v : $v; }, $r); };
    return $R + ['user' => $user, 'page' => $page,
        'total' => $i($tot), 'prev' => $i($prev), 'series' => $series,
        'pages' => array_map($i, $pages), 'targets' => array_map($i, $targets), 'flags' => array_map($i, $flags), 'users' => $users,
        'heat' => $heat, 'areas' => $areas, 'mobile' => ['n' => (int)($mob['n'] ?? 0), 'm' => (int)($mob['m'] ?? 0)],
        'live' => ['n' => (int)$live['n'], 'u' => (int)$live['u']], 'raw_from' => $rawMin, 'raw_ok' => $rawOk,
        'first_day' => (string)val("SELECT MIN(day) FROM mrs_click_day"), 'on' => usage_on(), 'keep_months' => usage_keep_months(),
        'user_list' => array_values(array_map(function ($k, $v) { return ['id' => $k, 'name' => $v['name']]; }, array_keys($names), $names))];
}

/* ---------- DB 안에 보관하는 기록 파일 ---------- */
/* 기간 기록을 엑셀(요약·화면별·누른 곳·사용자별·날짜별·원본)로 만들고, 원본이 많으면 나머지를 CSV 로 나눔. [[이름, 형식, 줄 수, 경로], ...] */
function usage_build_files($from, $to, $label) {
    [$w, $p] = usage_where($from, $to);
    @ini_set('memory_limit', '512M'); @set_time_limit(600);
    $x = new Xlsx(); $x->title = 'MRS 사용 기록';
    $total = (int)val("SELECT COALESCE(SUM(n),0) FROM mrs_click_day$w", $p);
    $nraw = (int)val("SELECT COUNT(*) FROM mrs_click_log$w", $p);
    $ws = $x->sheet('요약'); $ws->widths = [1 => 26, 2 => 34, 3 => 12, 4 => 12, 5 => 12, 6 => 12];
    $r = x_title($x, $ws, 'MRS 사용 기록 (화면 클릭)', "관리자 전용 · $from ~ $to · 클릭 $total 회 · 만든 때 " . now(), 6);
    $t = one("SELECT COUNT(DISTINCT user_id) u, COUNT(DISTINCT page) pg, COALESCE(SUM(n_rage),0) r, COALESCE(SUM(n_err),0) e, COUNT(DISTINCT day) d FROM mrs_click_day$w", $p);
    $r = x_section($x, $ws, $r, '한눈에');
    $r = x_table($x, $ws, $r, [['클릭 수', '사용한 사람', '사용한 화면', '기록 있는 날', '반복 클릭', '클릭 뒤 오류'], [$total, (int)$t['u'], (int)$t['pg'], (int)$t['d'], (int)$t['r'], (int)$t['e']]]);
    $r = x_section($x, $ws, $r, '화면별 사용');
    $tb = [['화면', '', '클릭 수', '사람 수', '반복 클릭', '오류']];
    foreach (all("SELECT page, SUM(n) n, COUNT(DISTINCT user_id) u, SUM(n_rage) r, SUM(n_err) e FROM mrs_click_day$w GROUP BY page ORDER BY SUM(n) DESC", $p) as $a) $tb[] = [$a['page'] ?: '-', '', (int)$a['n'], (int)$a['u'], (int)$a['r'], (int)$a['e']];
    $r = x_table($x, $ws, $r, $tb);
    $ws2 = $x->sheet('많이 누른 곳'); $ws2->widths = [1 => 18, 2 => 60, 3 => 12, 4 => 12, 5 => 12, 6 => 12];
    $r2 = x_title($x, $ws2, '많이 누른 곳 (상위 300)', "$from ~ $to", 6);
    $tb = [['화면', '누른 곳', '클릭 수', '사람 수', '반복 클릭', '오류']];
    foreach (all("SELECT page, target, SUM(n) n, COUNT(DISTINCT user_id) u, SUM(n_rage) r, SUM(n_err) e FROM mrs_click_day$w GROUP BY page, target ORDER BY SUM(n) DESC LIMIT 300", $p) as $a) $tb[] = [$a['page'], ['v' => $a['target'], 'align' => 'l'], (int)$a['n'], (int)$a['u'], (int)$a['r'], (int)$a['e']];
    x_table($x, $ws2, $r2, $tb);
    $ws3 = $x->sheet('사용자별'); $ws3->widths = [1 => 22, 2 => 12, 3 => 12, 4 => 12];
    $r3 = x_title($x, $ws3, '사용자별', "$from ~ $to", 4);
    $names = []; foreach (all("SELECT id, username, full_name FROM mrs_user") as $u) $names[(int)$u['id']] = $u['full_name'] ?: $u['username'];
    $tb = [['사용자', '클릭 수', '사용한 날', '사용한 화면']];
    foreach (all("SELECT user_id, SUM(n) n, COUNT(DISTINCT day) d, COUNT(DISTINCT page) pg FROM mrs_click_day$w GROUP BY user_id ORDER BY SUM(n) DESC", $p) as $a) $tb[] = [$names[(int)$a['user_id']] ?? ('#' . $a['user_id']), (int)$a['n'], (int)$a['d'], (int)$a['pg']];
    x_table($x, $ws3, $r3, $tb);
    $ws4 = $x->sheet('날짜별'); $ws4->widths = [1 => 14, 2 => 12, 3 => 12];
    $r4 = x_title($x, $ws4, '날짜별', "$from ~ $to", 3);
    $tb = [['날짜', '클릭 수', '사람 수']];
    foreach (all("SELECT day, SUM(n) n, COUNT(DISTINCT user_id) u FROM mrs_click_day$w GROUP BY day ORDER BY day", $p) as $a) $tb[] = [$a['day'], (int)$a['n'], (int)$a['u']];
    x_table($x, $ws4, $r4, $tb);
    // 원본 (빠르게: 글자 칸 꾸밈 없이)
    $ws5 = $x->sheet('원본'); $ws5->widths = [1 => 19, 2 => 14, 3 => 16, 4 => 24, 5 => 50, 6 => 9, 7 => 9, 8 => 7, 9 => 7, 10 => 7, 11 => 7, 12 => 7];
    $H = ['시각', '사용자', '화면', '화면 이름', '누른 곳', '요소', '영역', 'x', 'y', '화면 폭', '화면 높이', '표시'];
    $hs = $x->st->get(['bold' => true, 'fill' => C_HEAD, 'color' => C_NAVY, 'border' => true, 'h' => 'center']);
    foreach ($H as $j => $h) $ws5->set(1, $j + 1, $h, $hs);
    $row = 2; $files = []; $csv = null; $part = 0; $inCsv = 0; $tmpd = sys_get_temp_dir();
    $FL = ['rage' => '반복 클릭', 'err' => '클릭 뒤 오류']; $last = 0;
    // 줄이 많아도 메모리를 적게 쓰게 5,000줄씩 나눠 읽음 (id 순 = 받은 순서)
    while ($chunk = all("SELECT id, at, user_name, page, page_title, target, tag, area, x, y, vw, vh, flag FROM mrs_click_log$w AND id>? ORDER BY id LIMIT 5000", array_merge($p, [$last]))) foreach ($chunk as $l) {
        $last = (int)$l['id'];
        $vals = [$l['at'], (string)$l['user_name'], $l['page'], $l['page_title'], $l['target'], $l['tag'], $l['area'], (int)$l['x'], (int)$l['y'], (int)$l['vw'], (int)$l['vh'], $FL[$l['flag']] ?? ''];
        if ($row - 2 < USAGE_XLSX_RAW) { foreach ($vals as $j => $v) $ws5->set($row, $j + 1, $v); $row++; continue; }
        if (!$csv || $inCsv >= USAGE_CSV_PART) {
            if ($csv) { fclose($csv[0]); $files[] = $csv[1]; }
            $part++; $path = tempnam($tmpd, 'clk'); $fh = fopen($path, 'w'); fwrite($fh, "\xEF\xBB\xBF"); fputcsv($fh, $H, ',', '"', '\\');
            $csv = [$fh, ["MRS사용기록_{$label}_원본" . ($part + 1) . '.csv', 'csv', 0, $path]]; $inCsv = 0;
        }
        fputcsv($csv[0], $vals, ',', '"', '\\'); $csv[1][2]++; $inCsv++;
    }
    if ($csv) { fclose($csv[0]); $files[] = $csv[1]; }
    if ($nraw > USAGE_XLSX_RAW) $ws5->set($row + 1, 1, '※ 원본이 ' . number_format($nraw) . '줄이라 여기에는 앞 ' . number_format(USAGE_XLSX_RAW) . '줄만 넣었습니다. 나머지는 같은 때 만든 CSV 파일(원본2~)에 있습니다.');
    if (!$nraw) $ws5->set(2, 1, (string)val("SELECT MIN(day) FROM mrs_click_log") > $from ? '이 기간의 원본 줄은 보관 기간이 지나 지워졌습니다(합계는 남아 있음).' : '이 기간에는 클릭 기록이 없습니다.');
    $xp = tempnam($tmpd, 'clk'); $x->save($xp);
    array_unshift($files, ["MRS사용기록_$label.xlsx", 'xlsx', $nraw, $xp]);
    return $files;
}
/* 만든 파일을 DB 에 넣음. 넣은 줄 번호 목록 */
function usage_store_files($from, $to, $kind, $note, $u = null) {
    $label = $from === $to ? str_replace('-', '', $from) : str_replace('-', '', $from) . '-' . str_replace('-', '', $to);
    $ids = [];
    foreach (usage_build_files($from, $to, $label) as [$name, $fmt, $n, $path]) {
        $bin = (string)file_get_contents($path); @unlink($path);
        $ids[] = ins('mrs_click_file', ['name' => mb_substr($name, 0, 200), 'd_from' => $from, 'd_to' => $to, 'kind' => $kind, 'fmt' => $fmt === 'csv' ? 'csvgz' : $fmt, 'n_rows' => (int)$n, 'size_bytes' => strlen($bin),
            'content' => base64_encode($fmt === 'csv' ? gzencode($bin, 6) : $bin), 'note' => mb_substr((string)$note, 0, 300),
            'created_by' => $u ? (int)$u['id'] : null, 'created_name' => $u ? mb_substr($u['full_name'] ?: $u['username'], 0, 110) : '자동(매월)', 'created_at' => now()]);
    }
    return $ids;
}
function usage_file_bytes($f) { $b = (string)base64_decode((string)$f['content']); return $f['fmt'] === 'csvgz' ? (string)gzdecode($b) : $b; }

/* 매달 첫 요청: 지난달까지 기록 파일이 없는 달을 만들고, 보관 기간이 지난 원본 줄을 정리 (cron 없이) */
function usage_archive_due() { return get_setting('click_archive_month', '') !== date('Y-m'); }
function usage_archive_run() {
    if (!usage_archive_due() || !has_table('mrs_click_log')) return;
    set_setting('click_archive_month', date('Y-m')); // 먼저 표시해 두어 동시에 두 번 만들지 않게
    $cut = date('Y-m-01'); $made = 0;
    foreach (array_column(all("SELECT DISTINCT SUBSTR(day,1,7) m FROM mrs_click_log WHERE day<? ORDER BY m", [$cut]), 'm') as $m) {
        $f = "$m-01"; if (val("SELECT id FROM mrs_click_file WHERE kind='auto' AND d_from=?", [$f])) continue;
        if ($made >= 3) break; // 한 번에 석 달까지 (나머지는 다음 달 첫 요청 또는 관리자 화면에서)
        try { usage_store_files($f, date('Y-m-t', strtotime($f)), 'auto', '매달 자동 보관'); $made++; } catch (Throwable $e) { error_log('MRS 사용 기록 보관 실패: ' . $e->getMessage()); }
    }
    usage_purge();
}
/* 보관 기간이 지난 원본 줄 지우기: 그 달 자동 기록 파일이 DB 에 있을 때만 */
function usage_purge() {
    $k = usage_keep_months(); if (!$k) return 0;
    $cut = date('Y-m-01', strtotime("-$k months", strtotime(date('Y-m-01')))); $n = 0;
    foreach (array_column(all("SELECT DISTINCT SUBSTR(day,1,7) m FROM mrs_click_log WHERE day<?", [$cut]), 'm') as $m)
        if (val("SELECT id FROM mrs_click_file WHERE kind='auto' AND d_from=?", ["$m-01"])) $n += q("DELETE FROM mrs_click_log WHERE day>=? AND day<=?", ["$m-01", "$m-31"])->rowCount();
    return $n;
}
