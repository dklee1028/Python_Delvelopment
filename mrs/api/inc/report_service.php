<?php
/* 보고서 파이프라인: 로그 분석 → 컨텍스트 → PPT/엑셀(+고객양식) 생성 */

function variant_for($n) { return $n <= 1 ? 'single' : ($n <= 3 ? 'multi' : 'fleet'); }
function next_report_no() {
    $prefix = 'MRS-' . date('Ymd') . '-';
    $last = val("SELECT report_no FROM mrs_report WHERE report_no LIKE ? ORDER BY report_no DESC LIMIT 1", [$prefix . '%']);
    $n = $last ? (int)substr($last, strrpos($last, '-') + 1) + 1 : 1;
    return $prefix . sprintf('%03d', $n);
}
function report_get($rid) { $r = one("SELECT * FROM mrs_report WHERE id=?", [(int)$rid]); if (!$r) fail('보고서를 찾을 수 없습니다.', 404); return $r; }
function report_eq_links($rid) {
    return all("SELECT re.seq, e.* FROM mrs_report_equipment re JOIN mrs_equipment e ON e.id=re.equipment_id WHERE re.report_id=? ORDER BY re.seq", [$rid]);
}
function report_log_ids($rid) { return array_map('intval', array_column(all("SELECT log_id FROM mrs_report_log WHERE report_id=?", [$rid]), 'log_id')); }

/* [로그 초기화]: 그 고객의 모든 장비에서 아직 '이번 점검'인 로그·성능 파일을 '지난 점검'으로 넘깁니다 (이 보고서 번호를 붙여 되돌릴 수 있게).
   다음 보고서는 새로 넣은 로그만 자동으로 고르므로 다음 달에는 빈 상태에서 시작합니다. 로그는 보관함에 그대로 남고,
   새 보고서 3단계에서 지난 점검 로그를 직접 골라 쓸 수도 있습니다 */
function consume_logs($r) {
    // 같은 고객의 진행 중(작성·검토) 다른 보고서가 쓰는 로그·성능 파일은 그 보고서를 위해 남깁니다
    $keepL = [0]; $keepP = [0];
    foreach (all("SELECT id, analysis FROM mrs_report WHERE customer_id=? AND id<>? AND status IN ('draft','review')", [(int)$r['customer_id'], (int)$r['id']]) as $o) {
        $keepL = array_merge($keepL, report_log_ids($o['id']));
        foreach ((array)jd($o['analysis'] ?? '', []) as $x) { $keepL = array_merge($keepL, (array)($x['log_ids'] ?? [])); if (!empty($x['perf']['id'])) $keepP[] = $x['perf']['id']; }
    }
    $kl = implode(',', array_map('intval', $keepL)); $kp = implode(',', array_map('intval', $keepP));
    q("UPDATE mrs_log_file SET used_report_id=?, used_at=? WHERE used_report_id IS NULL AND customer_id=? AND id NOT IN ($kl)", [(int)$r['id'], now(), (int)$r['customer_id']]);
    q("UPDATE mrs_perf_archive SET used_report_id=? WHERE used_report_id IS NULL AND customer_id=? AND id NOT IN ($kp)", [(int)$r['id'], (int)$r['customer_id']]);
}
/* 연결된 로그를 장비별로 병합·분석하여 analysis 에 저장 */
/* 점검일 = 이 보고서에 실제로 쓴 로그의 수집 일자 (파일 내용이나 엔지니어가 넣은 수집 일시, 여러 개면 가장 늦은 날).
   수집 일자를 확인한 로그가 없으면 비워 둡니다 (업로드 날짜·오늘 날짜로 채우지 않음) */
function report_date_from_logs($rid) {
    $d = (string)val("SELECT MAX(l.collected_at) FROM mrs_report_log_used u JOIN mrs_log_file l ON l.id=u.log_id WHERE u.report_id=? AND l.collected_src IS NOT NULL AND l.collected_src<>''", [$rid]);
    upd('mrs_report', ['inspection_date' => $d !== '' ? substr($d, 0, 10) : '', 'inspection_src' => $d !== '' ? 'log' : ''], $rid);
}
function run_analysis($r, $keepAuto = true, $fieldFirst = false) {
    $links = report_eq_links($r['id']); $lids = report_log_ids($r['id']);
    $old = (array)jd($r['analysis'] ?? '', []); // 로그 없이 현장 먼저 만든 점검 건(2026-12-20): 그 뒤에 올린 로그만 자동으로 씀 (전 점검 때 남은 로그를 집지 않게)
    $logs = $lids ? all('SELECT id, equipment_id, collected_at, parsed FROM mrs_log_file WHERE id IN (' . implode(',', $lids) . ') ORDER BY collected_at') : [];
    $out = []; $per = []; $prev = $keepAuto ? (array)jd($r['analysis'] ?? '', []) : [];
    foreach ($links as $eq) {
        $mine = array_values(array_filter($logs, function ($lg) use ($eq, $links) { return (int)$lg['equipment_id'] === (int)$eq['id'] || ($lg['equipment_id'] === null && count($links) === 1); }));
        $auto = false;
        // 다시 분석할 때(무시 설정 등)는 처음에 자동으로 고른 로그를 그대로 씁니다. 새 로그가 올라왔다고 보고서 내용이 바뀌면 안 됩니다
        $was = $prev[(string)$eq['id']] ?? null;
        if (!$mine && $was && !empty($was['auto_logs']) && !empty($was['log_ids'])) {
            $mine = all('SELECT id, equipment_id, collected_at, parsed FROM mrs_log_file WHERE equipment_id=? AND collected_at<=? AND id IN (' . implode(',', array_map('intval', $was['log_ids'])) . ') ORDER BY collected_at',
                [$eq['id'], ($r['inspection_date'] ?: today()) . ' 23:59:59']);
            if ($mine) $auto = true;
        }
        $ff = $fieldFirst || !empty(($old[(string)$eq['id']] ?? [])['field_first']);
        if (!$mine) { // 이 장비 로그를 고르지 않았으면 아직 다른 보고서에 안 쓴 로그 중 점검일 기준 가장 최근 것을 자동으로 씁니다
            // 작업 일지 기록에 붙여 넣은 로그는 '지난 자료'로 보관되어 다른 보고서가 자동으로 집지 않습니다. 다만 이 보고서가 붙은 지원 건의 기록에 붙인 로그는 이 보고서가 씁니다
            $inc = (int)($r['incident_id'] ?? 0) ?: -1;
            $cw = " AND (used_report_id IS NULL OR used_report_id=? OR (src='worklog' AND incident_id=?))"; $ord = ' ORDER BY COALESCE(used_report_id=?, 0) DESC, collected_at DESC, id DESC LIMIT 1'; $rp = [(int)$r['id'], $inc, (int)$r['id']];
            $cw .= ' AND kind IS NULL';
            if ($ff) { $cw .= ' AND created_at>=?'; $rp = [(int)$r['id'], $inc, (string)$r['created_at'], (int)$r['id']]; }
            $lg = one("SELECT id, equipment_id, collected_at, parsed FROM mrs_log_file WHERE equipment_id=? AND collected_at<=?$cw$ord", array_merge([$eq['id'], ($r['inspection_date'] ?: today()) . ' 23:59:59'], $rp))
                ?: one("SELECT id, equipment_id, collected_at, parsed FROM mrs_log_file WHERE equipment_id=?$cw$ord", array_merge([$eq['id']], $rp));
            if ($lg) { $mine = [$lg]; $auto = true;
                // 같은 때 함께 올린 상대 컨트롤러 로그(7-Mode 처럼 컨트롤러마다 따로 받은 로그)도 같이 씀 → C#1·C#2 시리얼 둘 다
                foreach (all("SELECT id, equipment_id, collected_at, parsed FROM mrs_log_file WHERE equipment_id=? AND collected_at=? AND id<>? AND kind IS NULL AND (used_report_id IS NULL OR used_report_id=? OR (src='worklog' AND incident_id=?)) ORDER BY id", [$eq['id'], $lg['collected_at'], $lg['id'], (int)$r['id'], $inc]) as $o) $mine[] = $o; }
        }
        $parsed = merge_parsed(array_map('log_parsed', $mine));
        $parsed = filter_volumes($parsed, (string)($eq['exclude_vols'] ?? ''));
        // 성능 아카이브 세부 분석은 특별점검 보고서에만 넣습니다
        $perf = (int)($r['include_perf'] ?? 1) && $r['report_type'] === 'special' ? perf_for_equipment($eq['id'], $r['inspection_date'], $r['id']) : null;
        $sys = (array)$parsed['system']; $fill = [];
        foreach (['model' => 'model', 'serial' => 'serial'] as $col => $k) if (!$eq[$col] && !empty($sys[$k])) { $fill[$col] = mb_substr($sys[$k], 0, 100); $eq[$col] = $sys[$k]; }
        $osv = mb_substr((string)($sys['os_version'] ?? ''), 0, 100); // OS 버전은 로그(NetApp Release) 값이 있으면 그 값으로 갱신
        if ($osv !== '' && $osv !== (string)$eq['os_version']) { $fill['os_version'] = $osv; $eq['os_version'] = $osv; }
        if ($fill) upd('mrs_equipment', $fill + ['updated_at' => now()], $eq['id']);
        $extra = array_merge($perf['findings'] ?? [], log_extra_findings($parsed, $r['report_type']));
        $a = analyze(['model' => $eq['model'], 'ignore' => ignore_rules_for($eq['id'])], $parsed, $extra);
        $a['visual_hints'] = visual_hints($parsed, $a, $perf); $a['ev_v'] = EV_V; // 진단 근거 형식 번호
        $a['parts'] = parts_enrich($parsed); // 로그에 나온 디스크 모델을 부품 기준 자료(DB)에서 조회 (보고서 디스크 정보)
        $a['findings'] = parts_for_findings($a['findings'], $parsed, $a['parts']['disks']); // 장애·이상 진단에 관련 부품 P/N (AI 진단이 조치 방법에 씀)
        // 고객 양식의 성능 칸(CPU·지연·IOPS 등)에 쓸 성능 아카이브: 특별점검이 아니어도 고객 양식을 쓰면 읽음 (표준 보고서 내용은 그대로)
        $perfLv = !$perf && !empty($r['form_id']) && (int)($r['include_perf'] ?? 1) ? perf_for_equipment($eq['id'], $r['inspection_date'], $r['id']) : null;
        $out[(string)$eq['id']] = ['parsed' => $parsed, 'analysis' => $a, 'log_ids' => array_map(function ($l) { return (int)$l['id']; }, $mine), 'auto_logs' => $auto, 'perf' => $perf, 'perf_lv' => $perfLv] + ($ff ? ['field_first' => true] : []);
        $per[] = $a;
    }
    $st = $per ? overall_status($per) : '';
    upd('mrs_report', ['analysis' => je($out), 'overall_status' => $st, 'updated_at' => now()], $r['id']);
    report_used_logs_sync((int)$r['id'], $out); // 보관함 '보고서 사용' 칸: 이 보고서에 실제로 쓴 로그
    if ($r['report_type'] !== 'workplan' && ($r['inspection_src'] ?? '') !== 'input') report_date_from_logs((int)$r['id']);
    return $out;
}

/* 보고서 볼륨 표에서 빼는 것: 루트 볼륨(vol0, *_root, MDV_*)과 장비에 적어 둔 제외 대상(SVM 이름·볼륨 이름·SVM:볼륨, * 사용 가능) */
function is_root_vol($v) { return (bool)preg_match('/^(vol0|root|rootvol|vsroot|svm_?root)$|_root$|^root_|^MDV_|^vol0_/i', $v['name']); }
function vol_excluded($v, $pats) {
    foreach ($pats as $pt) {
        $pt = strtolower($pt); $svm = strtolower((string)($v['node'] ?? '')); $n = strtolower($v['name']);
        if (fnmatch($pt, $n) || ($svm !== '' && (fnmatch($pt, $svm) || fnmatch($pt, "$svm:$n")))) return true;
    }
    return false;
}
function filter_volumes($p, $excl) {
    $pats = array_values(array_filter(array_map('trim', preg_split('/[,;\n]+/', $excl))));
    $keep = []; $hidden = 0;
    foreach ($p['volumes'] ?? [] as $v) { if (is_root_vol($v) || vol_excluded($v, $pats)) { $hidden++; continue; } $keep[] = $v; }
    $p['volumes'] = $keep; $p['volumes_hidden'] = $hidden;
    return $p;
}
/* 보고서에 넣을 점검 명령어 결과 (cDOT·7-Mode 로그일 때). 정기 = 평시, 특별 = 평시 + 상세 */
function cmd_check_rows($p, $type) {
    $mode = $p['os_mode'] ?? ''; if (!in_array($mode, ['cdot', '7mode'], true)) return [];
    $ck = (array)($p['cdot'] ?? []); $rows = [];
    // 로그에 결과가 있는 명령어만 (전체 명령어 목록을 그대로 싣지 않음)
    foreach (cdot_items_for($type === 'special' ? 'special' : 'regular', $mode) as $i => $c) {
        $r = $ck[$c['id']] ?? null; if (!$r || ($r['status'] ?? '') === 'missing') continue;
        $rows[] = ['id' => $c['id'], 'ord' => $i, 'kind' => $c['kind'], 'group' => $c['group'], 'cmd' => $c['cmd'], 'point' => $c['point'],
            'status' => $r['status'], 'summary' => $r['summary'], 'excerpt' => $r['excerpt'] ?? []];
    }
    return $rows;
}
/* 여러 장비 표의 행 목록: 어느 한 장비라도 로그에 결과가 있는 명령어 (점검 목록 순서, 평시 다음 상세) */
function cmd_check_base($eqs, $order = null) {
    $all = []; foreach ($eqs as $e) foreach ((array)($e['cmd_checks'] ?? []) as $c) if (!isset($all[$c['id']])) $all[$c['id']] = $c;
    $all = array_values($all);
    usort($all, function ($a, $b) { return [$a['kind'] === 'detail', $a['ord'] ?? 0] <=> [$b['kind'] === 'detail', $b['ord'] ?? 0]; });
    return $order ? inc_sort_cmds($all, $order) : $all; // 포함 항목에서 순서를 정했으면 그 순서
}
/* 등록된 서명 이미지 파일 경로 (없으면 null) */
function user_sign_path($u) {
    $f = (string)($u['sign_file'] ?? ''); if (!preg_match('#^signs/[\w.\-]+\.(png|jpg)$#', $f)) return null;
    $p = data_dir() . '/' . $f; return is_file($p) ? $p : null;
}
/* 올린 그림을 확인하고 (가능하면 GD 로) 크기를 줄여 PNG 로 저장합니다. 돌려주는 값: data 아래 상대 경로 */
function store_image($f, $sub, $stem, $maxW = 800, $maxH = 400) {
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail($f ? upload_err($f['error']) : '그림 파일을 골라 주세요.');
    if ($f['size'] > 5 * 1024 * 1024) fail('그림 파일은 5MB 까지 올릴 수 있습니다.');
    $sz = @getimagesize($f['tmp_name']); $ok = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    if (!$sz || !isset($ok[$sz[2]])) fail('PNG·JPG 그림 파일만 올릴 수 있습니다.');
    $dir = data_dir() . "/$sub"; protect_dir($dir); $name = $stem . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(3));
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring(file_get_contents($f['tmp_name'])))) {
        $w = imagesx($im); $h = imagesy($im); $k = min(1, $maxW / $w, $maxH / $h); $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
        $out = imagecreatetruecolor($nw, $nh); imagealphablending($out, false); imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h); imagepng($out, "$dir/$name.png", 6); imagedestroy($im); imagedestroy($out);
        return "$sub/$name.png";
    }
    if (!in_array($sz[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) fail('이 서버에서는 PNG·JPG 그림만 올릴 수 있습니다.');
    $ext = $ok[$sz[2]]; if (!move_uploaded_file($f['tmp_name'], "$dir/$name.$ext") && !rename($f['tmp_name'], "$dir/$name.$ext")) fail('그림을 저장할 수 없습니다.', 500);
    return "$sub/$name.$ext";
}
/* ---------- 제출 회사: 점검은 우리 직원이 하지만 문서는 다른 회사 이름으로 낼 때 ----------
   고르는 순서: 이 보고서에서 고른 회사(mrs_report.vendor_id, 0 = 자사) > 고객 기본 제출 회사(mrs_customer.vendor_id) > 자사(시스템 설정의 회사명) */
function vendor_logo_path($v) {
    $f = (string)($v['logo'] ?? ''); if (!preg_match('#^vendors/[\w.\-]+\.(png|jpg)$#', $f)) return null;
    $p = data_dir() . '/' . $f; return is_file($p) ? $p : null;
}
function vendor_out($v) { return ['id' => (int)$v['id'], 'name' => (string)$v['name'], 'address' => (string)$v['address'], 'tel' => (string)$v['tel'], 'email' => (string)$v['email'], 'has_logo' => (bool)vendor_logo_path($v), 'active' => (bool)(int)$v['is_active']]; }
function vendor_resolve($cust, $r = null) {
    $rv = $r['vendor_id'] ?? null; $id = $rv !== null && $rv !== '' ? (int)$rv : (int)($cust['vendor_id'] ?? 0);
    return $id > 0 ? (one("SELECT * FROM mrs_vendor WHERE id=?", [$id]) ?: null) : null;
}
function report_vendor($r) { return vendor_resolve(one("SELECT vendor_id FROM mrs_customer WHERE id=?", [$r['customer_id']]) ?: [], $r); }
/* 문서·메일에 적는 회사: 제출 회사가 있으면 그 회사, 없으면 자사 */
function company_for($v) {
    return $v ? ['name' => (string)$v['name'], 'address' => (string)$v['address'], 'other' => true] : ['name' => conf('company_name') ?: 'DATANEX', 'address' => (string)conf('company_address'), 'other' => false];
}
/* 다른 회사 이름으로 낼 때 엔지니어 메일 주소(자사 도메인)는 문서에 적지 않고 제출 회사 메일(없으면 빈칸)을 적습니다 */
function eng_for_vendor($eng, $v) { if ($v) { $eng['email'] = (string)$v['email']; if ((string)$v['tel'] !== '' && (string)$eng['phone'] === '') $eng['phone'] = (string)$v['tel']; } return $eng; }
/* 지금 만드는 문서의 제출 회사 표시(로고) — 문서 만드는 곳 어디서나 같은 값을 쓰도록 한 군데에 둡니다. null = 자사 */
function brand_set($v) { $GLOBALS['MRS_BRAND'] = $v ? ['name' => (string)$v['name'], 'logo' => vendor_logo_path($v)] : null; }
function brand_now() { return $GLOBALS['MRS_BRAND'] ?? null; }
/* 문서에 넣을 로고 파일: 자사 = DATANEX 로고, 제출 회사 = 그 회사 로고(없으면 null → 회사 이름 글자로) */
function logo_file() { $b = brand_now(); return $b ? $b['logo'] : dirname(__DIR__, 2) . '/assets/img/logo_color.png'; }
function engineer_of($r) {
    $u = $r['engineer_id'] ? one("SELECT full_name, title, phone, email, sign_file FROM mrs_user WHERE id=?", [$r['engineer_id']]) : null;
    return ['name' => $u['full_name'] ?? '', 'title' => $u['title'] ?? '', 'phone' => $u['phone'] ?? '', 'email' => $u['email'] ?? '', 'sign' => user_sign_path($u)];
}
function build_context($r) {
    $r = one("SELECT * FROM mrs_report WHERE id=?", [$r['id']]);
    $cust = one("SELECT * FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    $contacts = all("SELECT * FROM mrs_customer_contact WHERE customer_id=? ORDER BY is_primary DESC, id", [$cust['id']]);
    $contact = $contacts[0] ?? null;
    $vd = vendor_resolve($cust, $r); brand_set($vd); $co = company_for($vd);
    $eng = eng_for_vendor(engineer_of($r), $vd);
    $analysis = jd($r['analysis'], []); $vis = jd($r['visual_inspection'], []);
    $eqs = [];
    foreach (report_eq_links($r['id']) as $i => $e) {
        $data = $analysis[(string)$e['id']] ?? null;
        if (!$data) { $p = merge_parsed([]); $data = ['parsed' => $p, 'analysis' => analyze([], $p)]; }
        $seq = $i + 1;
        $eqs[] = ['id' => (int)$e['id'], 'seq' => $seq, 'label' => "System $seq (" . ($e['model'] ?: $e['name']) . ')', 'name' => $e['name'], 'vendor' => $e['vendor'] ?: '',
            'model' => $e['model'] ?: '-', 'serial' => (((array)($data['parsed']['system'] ?? []))['serial'] ?? '') ?: ($e['serial'] ?: '-'), 'os_version' => log_os($data['parsed']), 'disk_info' => disk_layout_text($data['parsed']['disk_layout'] ?? null) ?: ($e['disk_info'] ?: '-'),
            'disk_layout' => $data['parsed']['disk_layout'] ?? null, 'parts' => $data['analysis']['parts'] ?? null,
            'cells' => equip_cells((array)($data['parsed'] ?? []), (((array)($data['parsed']['system'] ?? []))['serial'] ?? '') ?: ($e['serial'] ?: '-'), log_os($data['parsed']), $e['disk_info'] ?: '-'),
            'ha_type' => $e['ha_type'] ?: '', 'location' => $e['location'] ?: '', 'has_log' => !empty($data['log_ids']), 'parsed' => ['events' => ['top' => events_top_ignored($data['parsed']['events']['top'] ?? [], $data['analysis'])] + (array)($data['parsed']['events'] ?? [])] + $data['parsed'], 'analysis' => $data['analysis'],
            'visual' => $vis[(string)$e['id']] ?? [], 'perf' => $data['perf'] ?? null, 'perf_lv' => $data['perf_lv'] ?? null, 'cmd_checks' => cmd_checks_ignored(cmd_check_rows($data['parsed'], $r['report_type']), $data['parsed'], $data['analysis']), 'util' => $data['parsed']['util'] ?? null, 'checks' => auto_checks($data['parsed'], $data['analysis'], log_os($data['parsed']))];
    }
    $st = $r['overall_status'] ?: 'normal'; $plan = jd($r['plan'], []);
    $judged = count(array_filter($eqs, function ($e) { return !empty($e['analysis']['health']['judged']) || !isset($e['analysis']['health']); }));
    if ($eqs && !$judged) $st = 'normal';
    $done = report_is_done($r); if ($done) $plan['doc'] = 'done';
    if (!empty($plan['steps'])) $plan['steps'] = $done ? done_steps($plan['steps']) : number_steps($plan['steps']);
    return [
        'report' => ['id' => (int)$r['id'], 'no' => report_no_disp($r), 'type' => $r['report_type'], 'type_label' => $done ? '완료 보고서' : (REPORT_TYPES[$r['report_type']] ?? $r['report_type']), 'done' => $done, 'subtype' => (string)$r['work_subtype'],
            'subtype_label' => WORK_SUBTYPES[$r['work_subtype']] ?? '', 'title' => $r['title'], 'date' => $r['report_type'] === 'workplan' ? ($r['inspection_date'] ?: today()) : (string)$r['inspection_date'],
            'made' => substr((string)($r['created_at'] ?: now()), 0, 10), // 보고서 생성일 (점검일과 따로)
            'variant' => $r['variant'], 'variant_label' => '', // 1대용·2~3대용·4대 이상용 같은 구분은 보고서에 표시하지 않음
            'overall_status' => $st, 'overall_label' => $judged ? (STATUS_LONG[$st] ?? '') : NA_TEXT . ' (로그 없음)', 'judged' => $judged,
            'service_codes' => jd($r['service_codes'], []), 'sections' => service_sections(jd($r['service_codes'], [])),
            'service' => service_rows(jd($r['service_codes'], []), (array)(jd($r['plan'], [])['service'] ?? []))],
        // 연락처는 회사 대표번호가 아니라 보고서 담당 엔지니어(사용자 등록 정보)의 연락처를 사용합니다.
        'company' => ['name' => $co['name'], 'address' => $co['address'], 'tel' => $eng['phone'], 'email' => $eng['email']],
        'customer' => ['name' => $cust['name'], 'address' => $cust['address'] ?: '', 'site' => $cust['site'] ?: '', 'contact_name' => $contact['name'] ?? '', 'contact_position' => $contact['position'] ?? '',
            'contact_phone' => $contact['phone'] ?? '', 'contact_email' => $contact['email'] ?? ''],
        'engineer' => $eng, 'equipments' => $eqs,
        'scope' => INSPECTION_SCOPE[$r['report_type']] ?? INSPECTION_SCOPE['regular'],
        'diagnosis' => $r['diagnosis'] ?: '', 'final_comment' => $r['final_comment'] ?: '(최종 Comment 미입력)',
        'sign_signer' => (int)($r['sign_required'] ?? 0) ? (function ($cs) { foreach ($cs as $x) if (($x['sign_role'] ?? '') === 'ops') return trim($x['name'] . ' ' . ($x['position'] ?: '')); return ''; })($contacts) : '', 'sign_qr' => (int)($r['sign_required'] ?? 0) ? qr_link(report_no_disp($r)) : '', // 서명 확인 보고서: 종이 서명 시 보고서를 찾는 QR (2.3.0: MRS 주소 — 휴대폰으로 찍으면 로그인 뒤 그 점검 건 파일)
        'plan' => $plan, 'plan_title' => ($plan['title'] ?? '') ?: ($done ? done_title((string)$r['work_subtype']) : (WORK_SUBTYPES[$r['work_subtype']] ?? '작업') . ' 작업계획서'),
    ];
}
function safe_stem($s) { return mb_substr(trim(preg_replace('#[\\\\/:*?"<>|\s]+#u', '_', $s), '_'), 0, 60); }
function report_dir($no) { $d = data_dir() . '/reports/' . preg_replace('/[^A-Za-z0-9\-]/', '', $no); if (!is_dir($d)) mkdir($d, 0755, true); protect_dir(data_dir() . '/reports'); return $d; }
/* 화면·문서에 쓰는 보고서 번호: 정정본이면 MRS-20261128-001-R1 */
function report_no_disp($r) { $v = (int)($r['revision'] ?? 0); return $r['report_no'] . ($v ? '-R' . $v : ''); }

function generate_files($r, $final) {
    $full = build_context($r); if ($final) { $r['status'] = 'completed'; $r['completed_at'] = now(); } $ctx = inc_apply($full, $r); // 최종본: 지금이 엔지니어 확정(서명) 시각
    // 표준 보고서에는 고른 포함 항목을 적용. 고객 양식(아래)은 양식이 구성을 정하므로 전체 내용($full)으로
    $dir = report_dir($r['report_no']);
    // 다시 만드는 파일만 지움 (서명본·종이 서명 스캔·현장 점검표 스캔은 그대로)
    foreach (all("SELECT * FROM mrs_report_file WHERE report_id=? AND kind IN ('standard','custom','form')", [$r['id']]) as $f) @unlink(data_dir() . '/' . $f['stored_path']);
    q("DELETE FROM mrs_report_file WHERE report_id=? AND kind IN ('standard','custom','form')", [$r['id']]);
    $date = str_replace('-', '', $ctx['report']['date'] ?: $ctx['report']['made']); // 점검일을 확인 못 했으면 파일 이름은 생성일로
    $wp = $r['report_type'] === 'workplan';
    $rev = (int)($r['revision'] ?? 0);
    $stem = safe_stem("{$date}_{$ctx['customer']['name']}_" . ($wp ? $ctx['plan_title'] : $ctx['report']['type_label'])) . ($rev ? "_정정{$rev}" : '') . ($final ? '' : '_검토본');
    $made = []; $warn = []; Pdf::$docQr = qr_link(report_no_disp($r)); // 2.4.0: 모든 보고서 파일에 휴대폰용 QR (PDF 는 그리는 동안, PPT·엑셀·워드는 아래에서)
    try {
    build_pptx($ctx, "$dir/$stem.pptx"); $made[] = ['pptx', 'standard', "$stem.pptx"];
    build_xlsx($ctx, "$dir/$stem.xlsx"); $made[] = ['xlsx', 'standard', "$stem.xlsx"];
    try { build_pdf($ctx, "$dir/$stem.pdf"); $made[] = ['pdf', 'standard', "$stem.pdf"]; } // PDF 는 실패해도 PPT·엑셀은 그대로
    catch (Throwable $e) { error_log('MRS PDF: ' . $e->getMessage()); @unlink("$dir/$stem.pdf"); $warn[] = 'PDF 파일을 만들지 못했습니다. PPT·엑셀은 정상입니다. (관리자: 서버 오류 로그 확인)'; }
    if ($r['template_id']) {
        $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$r['template_id']]);
        if ($t && is_file(data_dir() . '/' . $t['stored_path'])) {
            $name = "{$stem}_고객양식.{$t['file_format']}";
            tpl_fill(data_dir() . '/' . $t['stored_path'], $t['file_format'], $full, "$dir/$name");
            $made[] = [$t['file_format'], 'custom', $name];
        }
    }
    if (!empty($r['form_id']) && ($fm = one("SELECT * FROM mrs_form WHERE id=?", [$r['form_id']]))) { // 고객이 고른 점검양식으로 PPT·엑셀·PDF
        $full['form_extra'] = jd($r['form_extra'] ?? '', []); $fspec = fb_clean(jd($fm['spec'], [])); $fstem = $stem . '_' . (mb_substr(safe_stem($fm['name']), 0, 24) ?: '고객양식'); $orig = false;
        if (ff_mode($fm) === 'original') { // 원본 그대로 채우기: 올린 양식 파일을 복사해 값만 넣음 (파일 형식은 원본과 같음)
            [$src, $ext] = ff_src($fm);
            try { $fmap = ff_map($fm); if (in_array($ext, LF_EXT, true)) $fspec = fb_clean(jd((string)val("SELECT spec FROM mrs_form WHERE id=?", [$fm['id']]), []));
                $full['form_extra'] = lv_effective($fspec, jd($r['form_extra'] ?? '', []), lv_ctx_eqs($full)); // 작성 시 입력 칸·표: 엔지니어가 고친 값 > 로그 값 > 이어받은 값
                if (empty($full['history']) && array_filter($fmap['rows'], function ($x) { return $x['list'] === 'history'; })) $full['history'] = history_for_report($r, $full); // 양식의 점검 이력 표: 포함 항목을 꺼 두었어도 이력 대장에서 가져옴
                if (in_array($ext, LF_EXT, true)) { [$fmade, $fwarn] = lf_build($src, $fmap, $full, $dir, $fstem, $fspec); foreach ($fmade as [$fmt, $name]) $made[] = [$fmt, 'form', $name]; $warn = array_merge($warn, $fwarn); } // PDF 양식: 읽어 둔 구조대로 PPT·엑셀·PDF 를 새로 그림
                else { $warn = array_merge($warn, ff_fill($src, $ext, $fmap, $full, "$dir/$fstem.$ext", $fspec)); $made[] = [$ext, 'form', "$fstem.$ext"]; }
                $orig = true; }
            catch (Throwable $e) { error_log('MRS 원본 양식 채우기: ' . $e->getMessage()); @unlink("$dir/$fstem.$ext"); $made = array_values(array_filter($made, function ($x) { return $x[1] !== 'form'; })); $warn[] = '올린 양식 파일에 값을 넣지 못해 MRS 모양으로 만들었습니다: ' . $e->getMessage(); }
        }
        if (!$orig) { $full['form_extra'] = lv_effective($fspec, jd($r['form_extra'] ?? '', []), lv_ctx_eqs($full));
            if (empty($full['history']) && array_filter((array)($fspec['sections'] ?? []), function ($x) { return ($x['type'] ?? '') === 'table' && !empty($x['history']); })) $full['history'] = history_for_report($r, $full); // 양식의 점검 이력 표도 이력 대장에서 (포함 항목을 꺼 두었어도)
            [$fmade, $fwarn] = fb_build_all($fspec, $full, $dir, $fstem); foreach ($fmade as [$fmt, $name]) $made[] = [$fmt, 'form', $name]; $warn = array_merge($warn, $fwarn); }
    }
    } finally { Pdf::$docQr = ''; }
    qr_stamp_made($dir, $made, qr_link(report_no_disp($r)));
    $rel = 'reports/' . basename($dir);
    foreach ($made as [$fmt, $kind, $name]) ins('mrs_report_file', ['report_id' => $r['id'], 'file_format' => $fmt, 'kind' => $kind, 'filename' => $name,
        'stored_path' => "$rel/$name", 'size_bytes' => filesize("$dir/$name"), 'created_at' => now()]);
    return $warn; // 화면에 알릴 경고 (없으면 빈 배열)
}
function missing_for_completion($r) {
    $miss = [];
    if (trim($r['diagnosis'] ?? '') === '') $miss[] = '장애 및 진단 의견(AI 조언 검토 후 확정)';
    if (!(int)$r['diagnosis_reviewed']) $miss[] = '진단 의견 엔지니어 검토 확인';
    $vis = jd($r['visual_inspection'], []);
    foreach (report_eq_links($r['id']) as $e) {
        $sel = $vis[(string)$e['id']] ?? []; $lack = 0;
        foreach (VISUAL_ITEMS as [$k]) if (!in_array($sel[$k] ?? '', VISUAL_CHOICES, true)) $lack++;
        if ($lack) $miss[] = "{$e['name']} 육안점검 {$lack}개 항목 미선택";
    }
    if (trim($r['final_comment'] ?? '') === '') $miss[] = '엔지니어 의견';
    return $miss;
}

/* 서비스 작업 내역: 고른 코드 중 입력 칸이 있는 코드마다 [제목, [[이름, 내용], ...]] */
function service_rows($codes, $svc) {
    $out = [];
    foreach (array_values(array_intersect((array)$codes, SERVICE_CODES)) as $c) {
        $pf = SERVICE_PROFILE[$c]; if (!$pf['fields']) continue;
        $v = (array)($svc[$c] ?? []); $rows = [];
        // 고객에게 나가는 보고서이므로 비어 있는 칸은 넣지 않습니다. 하나도 안 적었으면 그 코드의 표는 생략
        foreach ($pf['fields'] as [$k, $label]) if (($t = trim((string)($v[$k] ?? ''))) !== '') $rows[] = [$label, $t];
        if (!$rows) continue;
        $out[] = ['code' => $c, 'title' => "$c · {$pf['label']}", 'rows' => $rows];
    }
    return $out;
}

/* 보고서에 적는 OS 버전: 이 보고서에 쓴 로그의 'NetApp Release' 값만. 로그에 없으면 빈칸 (등록 정보·추정으로 채우지 않음) */
function log_os($parsed) { return (string)(((array)($parsed['system'] ?? []))['os_version'] ?? ''); }

/* 저장된 로그 분석 결과. 예전 형식(PARSE_V 이전)이고 원본이 남아 있으면 다시 읽어 저장 (OS·시리얼·디스크 구성 규칙 반영) */
function log_parsed($lg) {
    $p = jd($lg['parsed'] ?? '', []);
    if ((int)($p['pv'] ?? 0) >= PARSE_V || empty($lg['id'])) return $p;
    $row = one("SELECT stored_path, original_name, kind FROM mrs_log_file WHERE id=?", [(int)$lg['id']]);
    if (!$row || ($row['kind'] ?? '') === 'etc' || ($row['stored_path'] ?? '') === '') return $p;
    $f = data_dir() . '/' . $row['stored_path']; if (!is_file($f)) return $p;
    try { $np = parse_file($row['original_name'] ?: basename($f), (string)file_get_contents($f)); } catch (Throwable $e) { return $p; }
    q("UPDATE mrs_log_file SET parsed=? WHERE id=?", [je($np), (int)$lg['id']]);
    return $np;
}
