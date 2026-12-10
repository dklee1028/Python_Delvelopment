<?php
/* MRS API 길(route): 포함 항목, 스캔 파일 관리, 제출 회사, 고객 기본 구성, 점검 이력·사이트 대장
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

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
/* 점검 회사(제출 회사) 고르기·직접 적기 (2026-12-10, 사용자 지시 "점검회사를 선택하거나 기입할 수 있게").
   vendor_name 을 적으면 같은 이름의 회사를 찾아 쓰고, 없으면 제출 회사 목록에 새로 올립니다(주소·로고는 시스템 설정에서 나중에 채움). 자사 이름을 적으면 자사.
   돌려주는 값: null = 고객 기본을 따름, 0 = 자사, 그 밖 = 회사 번호 */
function vendor_pick($in, $me, $cur = 0) {
    $name = s($in['vendor_name'] ?? '', 100);
    if ($name !== '') {
        if (mb_strtolower($name) === mb_strtolower((string)(conf('company_name') ?: 'DATANEX'))) return 0;
        $v = one("SELECT * FROM mrs_vendor WHERE LOWER(name)=?", [mb_strtolower($name)]);
        if ($v) { if (!(int)$v['is_active'] && (int)$v['id'] !== (int)$cur) fail('사용 중지된 제출 회사입니다.'); return (int)$v['id']; }
        $id = ins('mrs_vendor', ['name' => $name, 'address' => '', 'tel' => '', 'email' => '', 'is_active' => 1, 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
        audit('vendor.create', $name, '점검 화면에서 직접 적음'); return (int)$id;
    }
    $raw = $in['vendor_id'] ?? null; $vid = $raw === null || $raw === '' ? null : max(0, (int)$raw);
    if ($vid) { $v = vendor_get($vid); if (!(int)$v['is_active'] && (int)$cur !== $vid) fail('사용 중지된 제출 회사입니다.'); }
    return $vid;
}
function vendor_label($vid) { return $vid === null ? '고객 기본을 따름' : ($vid === 0 ? '자사' : (string)val("SELECT name FROM mrs_vendor WHERE id=?", [$vid])); }
route('PUT', 'reports/(\d+)/vendor', function ($id) use ($in) {
    $me = need('report.edit'); $r = report_get($id); report_lock_check($r);
    $vid = vendor_pick($in, $me, (int)($r['vendor_id'] ?? 0));
    upd('mrs_report', ['vendor_id' => $vid, 'updated_at' => now()], $id);
    audit('report.vendor', $r['report_no'], vendor_label($vid)); out(report_detail($id));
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
