<?php
/* MRS API 길(route): 로그 올리기·보관·초기화, 성능 아카이브
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 로그 (드래그&드롭 업로드 · 장비별/시점별 보관) ===== */
function log_out($lg, $names = []) {
    $p = jd($lg['parsed'], []); $a = $p ? analyze([], $p, log_extra_findings($p)) : null; $sys = (array)($p['system'] ?? []);
    return ['id' => (int)$lg['id'], 'customer_id' => (int)$lg['customer_id'], 'equipment_id' => $lg['equipment_id'] === null ? null : (int)$lg['equipment_id'],
        'equipment_name' => $names[$lg['equipment_id']] ?? '', 'collected_at' => substr($lg['collected_at'], 0, 16), 'collected_src' => (string)($lg['collected_src'] ?? ''), 'collected_known' => (string)($lg['collected_src'] ?? '') !== '', 'uploaded_at' => substr($lg['created_at'], 0, 16),
        'past' => isset($lg['used_report_id']) && $lg['used_report_id'] !== null, 'raw_purge_at' => !empty($lg['used_at']) && ($lg['stored_path'] ?? '') !== '' ? date('Y-m-d', strtotime($lg['used_at'] . ' +1 year')) : null, 'raw_gone' => ($lg['stored_path'] ?? '') === '',
        'used_report' => !empty($lg['used_report_id']) ? ['id' => (int)$lg['used_report_id'], 'no' => $lg['used_report_no'] ?? ''] : null,
        'original_name' => $lg['original_name'], 'size_bytes' => (int)$lg['size_bytes'], 'note' => $lg['note'] ?: '', 'etc' => ($lg['kind'] ?? '') === 'etc',
        'from_worklog' => ($lg['src'] ?? '') === 'worklog', 'worklog_id' => (int)($lg['worklog_id'] ?? 0) ?: null, 'incident_id' => (int)($lg['incident_id'] ?? 0) ?: null, // 작업 일지 기록에 붙여서 들어온 파일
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
    foreach ($files as $f) {
        if ($f['error'] !== UPLOAD_ERR_OK) fail($f['name'] . ': ' . upload_err($f['error']));
        if ($f['size'] > 200 * 1048576) fail($f['name'] . ': 200MB 를 초과합니다.', 413);
        $one = log_store_one($cid, $eqRow, $f, ['force' => $force, 'in_ts' => $inTs, 'note' => $note, 'ts' => $ts]);
        $ids[] = $one['id']; if ($one['dup']) { $dup[$one['id']] = $f['name']; continue; }
        if ($one['chk']) $chk[$one['id']] = $one['chk']; foreach ($one['warn'] as $x) $warn[] = $x;
    }
    audit('log.upload', $cust['name'], implode(', ', array_column($files, 'name')));
    $names = eq_names($cid);
    $res = array_map(function ($id) use ($names, $chk, $dup) { return log_out(one("SELECT l.*, r.report_no used_report_no FROM mrs_log_file l LEFT JOIN mrs_report r ON r.id=l.used_report_id WHERE l.id=?", [$id]), $names) + (isset($chk[$id]) ? ['serial_check' => $chk[$id]] : []) + (isset($dup[$id]) ? ['duplicate' => $dup[$id]] : []); }, $ids);
    if ($warn && $res) $res[0]['warnings'] = $warn;
    out($res);
});
/* 올린 파일 하나를 장비의 보관함에 넣음 (로그 올리기와 작업 일지 붙임이 함께 씀).
   $f = [name, tmp_name]. $o: force(같은 파일이 있어도 새로), in_ts(엔지니어가 넣은 수집 일시), note, ts, size_only(너무 커서 분석하지 않고 보관만),
   src·worklog_id·incident_id(작업 일지에서 넣은 것), past(이번 점검 로그로 두지 않고 지난 자료로 보관. 원본 자동 삭제 대상도 아님)
   돌려주는 값 [id, dup(같은 파일이 이미 있어 그 파일을 돌려줌), chk(시리얼이 다를 때), warn[], etc] */
function log_store_one($cid, &$eqRow, $f, $o = []) {
    $eid = (int)$eqRow['id']; $big = !empty($o['size_only']); $ts = $o['ts'] ?? time(); $warn = [];
    $data = $big ? '' : (string)file_get_contents($f['tmp_name']); $sha = $big ? hash_file('sha256', $f['tmp_name']) : hash('sha256', $data); $bytes = $big ? (int)filesize($f['tmp_name']) : strlen($data);
    // 같은 장비에 내용이 똑같은 로그가 이미 있으면 새로 보관하지 않고 그 로그를 돌려줌
    // (사용자가 '그래도 새로 보관'을 고르면 force_dup=1 로 다시 올림)
    $same = !empty($o['force']) ? null : one("SELECT id FROM mrs_log_file WHERE equipment_id=? AND sha256=? ORDER BY id DESC LIMIT 1", [$eid, $sha]);
    if ($same) return ['id' => (int)$same['id'], 'dup' => true, 'chk' => null, 'warn' => [], 'etc' => false];
    // 사진·문서 등 로그가 아닌 파일은 '기타 파일'로 보관만 (분석·보고서 자동 선택에서 빠짐)
    $etc = $big || !is_log_name($f['name']);
    $parsed = $etc ? ['system' => []] : parse_file($f['name'], $data);
    // 작업 일지에 붙인 글 파일(메모·작업 결과 등)이 장비 로그로 읽히지 않으면 로그로 치지 않고 기타 파일로 보관 (장비의 '최근 로그' 상태가 메모 때문에 바뀌지 않게)
    if (!$etc && !empty($o['etc_if_unknown']) && !log_looks_real($parsed)) { $etc = true; $parsed = ['system' => []]; }
    $sys = (array)$parsed['system'];
    // 로그 시리얼이 고른 장비와 다르면: 같은 시리얼을 가진 다른 장비(다른 고객 포함)를 찾아 옮기기를 권하고, 없으면 시리얼 갱신을 권합니다
    $ser = explode(' / ', $sys['serial'] ?? '')[0]; $sc = $etc ? null : serial_check($ser, $eqRow);
    if (!$eqRow['serial'] && $ser) {
        // 비어 있으면 로그 값으로 채움. 다만 그 시리얼을 이미 다른 장비가 쓰고 있으면 (장비를 잘못 고른 것일 수 있으므로) 채우지 않고 알림 (v39)
        $sc = serial_check($ser, ['serial' => "\x01"] + $eqRow); if ($sc && !$sc['match']) $sc = null; if ($sc) $sc['equipment_serial'] = '';
        if (!$sc) { upd('mrs_equipment', ['serial' => mb_substr($sys['serial'], 0, 200), 'updated_at' => now()], $eid); $eqRow['serial'] = $sys['serial']; }
    }
    $lt = $etc ? null : ($parsed['log_time'] ?? null); $inTs = $o['in_ts'] ?? false;
    if ($lt) { $when = $lt['at']; $src = $lt['src']; } elseif ($inTs) { $when = date('Y-m-d H:i:s', $inTs); $src = 'input'; } else { $when = now(); $src = ''; }
    if (!$etc && !empty($parsed['repair']) && ($rl = log_repair_line($parsed['repair'])) !== '') $warn[] = "{$f['name']}: {$rl}"; // 잘리거나 뒤섞인 로그를 보정해 읽음 (2026-12-15)
    if (!$lt && !$etc) $warn[] = "{$f['name']}: 파일 내용에서 수집 일자(PuTTY 헤더·date 출력·AutoSupport 시각)를 찾지 못했습니다." . ($src ? ' 입력한 수집 일시로 기록했습니다.' : ' 보관함에서 수집 일자를 직접 넣어 주세요.');
    protect_dir(data_dir() . '/logs');
    $rel = "logs/c$cid/e$eid/" . date('Ymd_His', $ts);
    $dir = data_dir() . '/' . $rel; if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = safe_name($f['name']); $k = 1; $base = $name;
    while (is_file("$dir/$name")) $name = pathinfo($base, PATHINFO_FILENAME) . '_' . (++$k) . (pathinfo($base, PATHINFO_EXTENSION) ? '.' . pathinfo($base, PATHINFO_EXTENSION) : '');
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name") && !rename($f['tmp_name'], "$dir/$name")) fail('파일을 저장할 수 없습니다. data 폴더 쓰기 권한을 확인하세요.', 500);
    $row = ['customer_id' => (int)$cid, 'equipment_id' => $eid, 'collected_at' => $when, 'collected_src' => $src, 'original_name' => mb_substr($f['name'], 0, 300), 'stored_path' => "$rel/$name",
        'size_bytes' => $bytes, 'sha256' => $sha, 'parsed' => $etc ? '' : je($parsed), 'kind' => $etc ? 'etc' : null, 'status' => $etc ? 'etc' : null, 'note' => (string)($o['note'] ?? ''), 'uploaded_by' => me()['id'], 'created_at' => now(), 'updated_at' => now()];
    if (!empty($o['src'])) $row += ['src' => (string)$o['src'], 'worklog_id' => (int)($o['worklog_id'] ?? 0) ?: null, 'incident_id' => (int)($o['incident_id'] ?? 0) ?: null];
    if (!empty($o['past'])) $row['used_report_id'] = 0; // used_at 은 비워 둠 = 1년 뒤 원본 자동 삭제 대상이 아님
    $id = ins('mrs_log_file', $row);
    if (!$etc) log_stat_fill('id=?', [$id]);
    if ($sc) { $sc += ['file' => $f['name']]; $warn[] = $sc['equipment_serial'] === '' ? "{$f['name']}: 로그 시리얼($ser)은 다른 장비 '{$sc['match']['equipment']}'의 시리얼입니다. 고른 장비 '{$eqRow['name']}'의 시리얼은 채우지 않았습니다." : "{$f['name']}: 로그 시리얼($ser)이 고른 장비 '{$eqRow['name']}'의 시리얼과 다릅니다."; }
    if (!empty($parsed['access'])) eq_access_fill($eid, $parsed['access']);
    return ['id' => (int)$id, 'dup' => false, 'chk' => $sc, 'warn' => $warn, 'etc' => $etc];
}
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
    $d['repair_line'] = log_repair_line($p['repair'] ?? []); // 잘리거나 뒤섞인 로그를 보정해 읽었으면 한 줄 요약 (2026-12-15)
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
    foreach (all("SELECT r.id FROM mrs_report_log_used u JOIN mrs_report r ON r.id=u.report_id WHERE u.log_id=? AND r.report_type<>'workplan' AND COALESCE(r.inspection_src,'')<>'input' AND r.status NOT IN ('completed','sent') AND COALESCE(r.sign_status,'')<>'done'", [$id]) as $r) report_date_from_logs((int)$r['id']);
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
    elseif ($scope === 'past') $w = " AND l.used_report_id IS NOT NULL AND COALESCE(l.src,'')<>'worklog'"; // 작업 일지 기록에 붙여 넣은 자료는 '지난 점검 로그'가 아니므로 남김 (하나씩 고르면 지울 수 있음)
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
// 성능 아카이브 받기 시작 (화면·MRS 수집기 공용, 2026-12-15 수집기에서도 씀)
function perf_start_one($me, $e, $in) {
    if ($e['disposed_at']) fail('파기된 장비입니다.');
    $eid = (int)$e['id'];
    $name = s($in['name'] ?? '', 300); $size = (int)($in['size'] ?? 0); $upload = b($in['upload'] ?? true);
    if (!preg_match('/\.(7z|zip|tgz|gz|tar)$/i', $name)) fail('perf_archive.7z 같은 압축 파일만 올릴 수 있습니다.');
    if ($size <= 0 || $size > PERF_MAX_BYTES) fail('파일 크기가 올바르지 않거나 4GB 를 넘습니다.');
    // 같은 장비에 이름·크기가 같은 성능 아카이브가 이미 있으면 만들지 않고 알림 (force_dup 이면 새로 보관)
    if (!b($in['force_dup'] ?? false) && ($same = one("SELECT * FROM mrs_perf_archive WHERE equipment_id=? AND original_name=? AND size_bytes=? AND status<>'uploading' ORDER BY id DESC LIMIT 1", [$eid, $name, $size]))) return ['duplicate' => perf_out($same)];
    $rel = "perf/c{$e['customer_id']}/e$eid/" . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_' . safe_name($name);
    protect_dir(data_dir() . '/perf'); $dir = dirname(data_dir() . '/' . $rel); if (!is_dir($dir)) mkdir($dir, 0755, true);
    $id = ins('mrs_perf_archive', ['customer_id' => (int)$e['customer_id'], 'equipment_id' => $eid, 'original_name' => $name, 'stored_path' => $upload ? $rel : '', 'size_bytes' => $upload ? $size : 0,
        'received_bytes' => 0, 'status' => $upload ? 'uploading' : 'uploaded', 'expires_at' => date('Y-m-d H:i:s', time() + PERF_KEEP_DAYS * 86400), 'keep_forever' => 0,
        'file_deleted_at' => $upload ? null : now(), 'uploaded_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
    audit('perf.start', $e['name'], $name);
    return perf_out(perf_get($id)) + ['chunk_size' => perf_chunk_size()];
}
route('POST', 'equipment/(\d+)/perf', function ($eid) use ($in) {
    $me = need('log.upload'); $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$eid]); if (!$e) fail('장비를 찾을 수 없습니다.', 404);
    out(perf_start_one($me, $e, $in));
});
function perf_chunk_one($id) {
    $r = perf_get($id);
    if ($r['status'] !== 'uploading') fail('이미 올리기가 끝난 파일입니다.');
    $off = (int)g('offset', -1); $f = $_FILES['chunk'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('조각 업로드 실패: ' . upload_err($f['error'] ?? UPLOAD_ERR_NO_FILE));
    $have = (int)$r['received_bytes'];
    if ($off < $have) return perf_out($r); // 재시도로 같은 조각이 다시 온 경우
    if ($off !== $have) fail("조각 순서가 맞지 않습니다. ($off / $have)", 409);
    $path = data_dir() . '/' . $r['stored_path'];
    $in_ = fopen($f['tmp_name'], 'rb'); $outf = fopen($path, 'ab'); if (!$in_ || !$outf) fail('저장할 수 없습니다. data 폴더 쓰기 권한을 확인하세요.', 500);
    $n = stream_copy_to_stream($in_, $outf); fclose($in_); fclose($outf);
    $have += (int)$n;
    $d = ['received_bytes' => $have, 'updated_at' => now()];
    if ($have >= (int)$r['size_bytes']) $d['status'] = 'uploaded';
    upd('mrs_perf_archive', $d, $id);
    return perf_out(perf_get($id));
}
route('POST', 'perf/(\d+)/chunk', function ($id) { need('log.upload'); out(perf_chunk_one($id)); });
function perf_summary_one($id, $in) {
    $r = perf_get($id); $sum = perf_clean_summary($in['summary'] ?? []);
    $pf = $sum['period']['from'] ?: null; $pt = $sum['period']['to'] ?: null;
    upd('mrs_perf_archive', ['summary' => je($sum), 'period_from' => $pf, 'period_to' => $pt, 'updated_at' => now()], $id);
    if ($r['status'] === 'uploading' && (int)$r['received_bytes'] < (int)$r['size_bytes']) return perf_out(perf_get($id), true); // 원본이 다 올라오면 분석
    return perf_out(perf_analyze($id, b($in['ai'] ?? true)), true);
}
route('POST', 'perf/(\d+)/summary', function ($id) use ($in) { need('log.upload'); out(perf_summary_one($id, $in)); });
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
