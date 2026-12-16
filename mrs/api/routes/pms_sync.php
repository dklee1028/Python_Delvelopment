<?php
/* MRS API 길(route): PMS 유지보수 대상장비 → MRS 장비 동기화 (2026-12-16, MRS 1.0.149)
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다.

   사용자 지시 2026-12-16: "동기화해서 가져오게 만들어 주고 수집기(웹버전,윈도우 별도 버전)과의 충돌이 없도록 잘 조율하고
   동기화해서 가져 오고 나서도 수정삭제추가 등이 가능 하도록 해줘.... 그래도 기준은 pms데이타가 주 데이타로 관리 되게 해줘...
   대상장비 이외는 임의로 추가나 잠시 지원 해주거나 퍼콜 지원등을 하는 것이니"

   규칙 (내가 정함, 사용자 확인 대기):
   - PMS 표는 읽기만 합니다 (PMS 표는 바꾸지 않음). MRS 쪽은 mrs_equipment 에 pms_ 칸을 더하고 mrs_pms_eq_skip 표를 새로 씀.
   - PMS 장비 표·칸 이름은 [설정 › PMS 장비 동기화]에서 고름 (칸 이름을 보고 자동으로 짝을 맞춤). 설정값 pms_eq_map (JSON).
   - 맞추는 순서: ① 이미 이어진 장비(pms_eq_id) ② 같은 고객의 같은 시리얼 ③ 시리얼이 한쪽에 없으면 같은 이름 ④ 없으면 새로 등록(유지보수 대상장비).
     같은 시리얼이 다른 고객에 있으면 새로 만들지 않고 '확인 필요'로 알림 (중복 방지).
   - PMS 가 주: 이름·시리얼·모델·제조사·설치 위치·설치일은 PMS 값이 바뀌었을 때만 MRS 에 덮어씀. PMS 가 그대로면 MRS 에서 고친 값은 그대로 둠.
     PMS 칸이 비어 있으면 MRS 값을 지우지 않음. OS 버전은 로그(사실)가 기준이라 MRS 가 비어 있을 때만 채움.
   - PMS 대상장비는 구분이 '유지보수 대상장비'로 고정. PMS 에 없는 장비(자체 지원·퍼콜·기타 장비)는 MRS 에서 직접 추가 (구분을 안 고르면 자체 지원).
   - MRS 에서 지운 PMS 장비는 다시 가져오지 않음(mrs_pms_eq_skip) → 동기화 창에서 [다시 가져오기].
   - PMS 대상에서 빠지면 지우지 않고 '유지보수 중단'(사유: PMS 유지보수 대상에서 빠짐). 다시 대상이 되면 그 중단만 자동으로 풀림. */
if (!function_exists('route')) { http_response_code(404); exit; }

const PMS_EQ_FIELDS = [ // 키 => [이름, 필수, 자동 짝 후보 (앞에 있을수록 먼저)]. PMS v2.0 의 pms_equip 표에 맞춤 (2026-12-16 사용자가 pms_v2.0.2 소스를 줌)
    'id' => ['PMS 장비 번호', true, ['id', 'equip_id', 'equipment_id', 'eq_id', 'eqp_id', 'sys_id', 'system_id', 'seq', 'idx']],
    'customer' => ['고객 번호 (PMS 고객 표의 번호)', false, ['customer_id', 'cust_id', 'pms_customer_id', 'customer_no', 'client_id', 'cid', 'customer_code', 'cust_code']],
    'customer_name' => ['고객명 (고객 번호가 비었을 때)', false, ['customer_name', 'cust_name', 'client_name', 'company', 'customer']],
    'name' => ['시스템명 (없으면 모델로 이름을 지음)', false, ['system_name', 'sys_name', 'hostname', 'host_name', 'equip_name', 'equipment_name', 'eq_name', 'eqp_name', 'device_name', 'name']],
    'serial' => ['시리얼', false, ['serial_no', 'serial', 'serial_number', 'serialno', 'sn', 's_n', 'sys_serial', 'system_serial', 'equip_serial']],
    'model' => ['모델', false, ['equip_model', 'model', 'model_name', 'model_no', 'product', 'product_name']],
    'vendor' => ['제조사', false, ['vendor', 'maker', 'manufacturer', 'brand', 'mfr']],
    'os' => ['OS 버전 (MRS 가 비었을 때만)', false, ['os_version', 'ontap_version', 'os_ver', 'firmware']],
    'location' => ['설치 위치', false, ['site_name', 'location', 'install_location', 'install_site', 'site', 'install_addr', 'rack', 'idc']],
    'installed' => ['설치일', false, ['installed_at', 'install_date', 'installed', 'setup_date', 'install_dt', 'delivery_date']],
    'start' => ['유지보수 시작일', false, ['maint_start', 'ma_start', 'contract_start', 'start_date']],
    'end' => ['유지보수 종료일 (지나면 대상 아님)', false, ['maint_end', 'maint_end_date', 'ma_end', 'ma_end_date', 'contract_end', 'contract_end_date', 'end_date', 'expire_date', 'warranty_end']],
    'active' => ['상태 칸 (운영·사용·Y·1 = 대상, 철수·해지 = 아님)', false, ['status', 'is_maint', 'maint_yn', 'is_target', 'target_yn', 'is_active', 'active', 'use_yn']],
    // 2026-12-16 (1.0.151) 사용자 "한사이트에 지역별로 센터가 있을 수 있다. 전체유지보수 대상장비를 센터별(사이트)로 배분": PMS 사이트 이름 → MRS 센터(사이트)
    'site' => ['센터·사이트 (MRS 사이트로 배분)', false, ['site_name', 'site', 'install_site', 'site_nm', 'center', 'idc']],
    'src' => ['출처 칸 (mrs = MRS 에서 PMS 로 가져간 줄)', false, ['src', 'source', 'origin']],
    'src_key' => ['출처 번호 (MRS 장비 번호)', false, ['src_key', 'source_key', 'origin_key']],
];
const PMS_EQ_OWNED = ['name' => 100, 'serial' => 200, 'model' => 100, 'vendor' => 50, 'location' => 200, 'installed' => 10]; // PMS 가 주인 칸 (MRS 칸 크기)
const PMS_EQ_COL = ['name' => 'name', 'serial' => 'serial', 'model' => 'model', 'vendor' => 'vendor', 'location' => 'location', 'installed' => 'installed_at'];
const PMS_GONE_REASON = 'PMS 유지보수 대상에서 빠짐';
const PMS_EQ_SHARED = ['site']; // 다른 칸과 같은 PMS 칸을 써도 되는 키. 1.0.150 에서 저장한 설정에는 없으므로 칸 이름으로 자동 짝 (설정 v2 부터는 저장한 값)

function pms_ident($c) { return is_string($c) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $c); }
function pms_q($c) { return driver() === 'sqlite' ? "\"$c\"" : "`$c`"; }
function pms_eq_map() {
    $m = jd((string)get_setting('pms_eq_map', ''), []); if (!is_array($m)) $m = [];
    $m += ['table' => '', 'cols' => [], 'auto' => 1];
    return $m;
}
/* 설정이 끝나 실제로 읽을 수 있으면 [표, 칸 짝] 을 돌려줌. 아니면 null */
function pms_eq_ready($m = null) {
    $m = $m ?: pms_eq_map(); $t = (string)$m['table'];
    if (!pms_ident($t) || strpos($t, 'mrs_') === 0 || !has_table($t)) return null;
    $have = table_columns($t); $cols = [];
    foreach (PMS_EQ_FIELDS as $k => $f) { $c = (string)($m['cols'][$k] ?? ''); if ($c !== '' && in_array($c, $have, true)) $cols[$k] = $c; elseif ($f[1]) return null; }
    if (empty($m['v'])) { $g = pms_eq_guess($have); foreach (PMS_EQ_SHARED as $k) if (!isset($cols[$k]) && isset($g[$k])) $cols[$k] = $g[$k]; }
    if (!isset($cols['customer']) && !isset($cols['customer_name'])) return null;
    if (!isset($cols['name']) && !isset($cols['model']) && !isset($cols['serial'])) return null;
    return [$t, $cols];
}
/* 칸 이름으로 자동 짝 맞추기 */
function pms_eq_guess($have) {
    $low = []; foreach ($have as $c) $low[strtolower($c)] = $c; $o = []; $used = [];
    foreach (PMS_EQ_FIELDS as $k => $f) foreach ($f[2] as $cand) { $share = in_array($k, PMS_EQ_SHARED, true); // 사이트 칸은 '설치 위치'와 같은 칸이어도 됨
        if (isset($low[$cand]) && ($share || !in_array($low[$cand], $used, true))) { $o[$k] = $low[$cand]; if (!$share) $used[] = $low[$cand]; break; } }
    return $o;
}
/* PMS 쪽 표 목록 (mrs_ 표 빼고). 장비 표일 것 같은 표를 먼저 */
function pms_tables() {
    try { $rows = driver() === 'sqlite' ? array_column(all("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name"), 'name')
        : array_column(all("SELECT table_name AS name FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY table_name"), 'name');
    } catch (Throwable $e) { return []; }
    $o = [];
    foreach ($rows as $t) { if (!pms_ident($t) || strpos($t, 'mrs_') === 0 || strpos($t, 'sqlite_') === 0) continue;
        $cols = table_columns($t); $g = pms_eq_guess($cols); $score = count(array_intersect_key($g, ['id' => 1, 'customer' => 1, 'customer_name' => 1, 'serial' => 1, 'model' => 1])) * 10 + (isset($g['serial']) ? 5 : 0) + (preg_match('/equip|eqp|system|asset|device|maint|장비/i', $t) ? 3 : 0);
        $o[] = ['name' => $t, 'columns' => $cols, 'guess' => $g, 'score' => $score]; }
    usort($o, function ($a, $b) { return $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']); });
    return $o;
}
/* 대상 여부: 대상 칸이 있으면 그 값이 '사용' 쪽일 때, 종료일 칸이 있으면 오늘 이후(또는 빈칸)일 때 */
function pms_truthy($v) { $v = mb_strtolower(trim((string)$v)); if ($v === '') return false; return !in_array($v, ['0', 'n', 'no', 'false', 'off', 'x', '미사용', '해지', '종료', '중단', '만료', 'inactive', 'disabled', 'end', 'ended', 'expired', 'closed', 'n/a', '철수', '폐기', '미운영', '해지됨'], true); }
function pms_date($v) { $v = trim((string)$v); if ($v === '') return ''; if (preg_match('/^(\d{4})[-.\/]?(\d{1,2})[-.\/]?(\d{1,2})/', $v, $m)) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]); return ''; }
function pms_serial_parts($s) { return array_values(array_filter(array_map(function ($x) { return strtoupper(trim($x)); }, preg_split('/[\s,;\/|]+/', (string)$s)), function ($x) { return strlen($x) >= 4; })); }
function pms_serial_match($a, $b) { $pa = pms_serial_parts($a); $pb = pms_serial_parts($b); return $pa && $pb && array_intersect($pa, $pb); }
/* PMS 장비 줄 읽기 → 표준 모양 [pid, pcust, name, serial, model, vendor, os, location, installed, target] */
function pms_eq_rows($rd) {
    [$t, $cols] = $rd; $f = []; foreach ($cols as $k => $c) $f[] = pms_q($c) . ' AS ' . pms_q('x_' . $k);
    $o = []; $today = today();
    foreach (all('SELECT ' . implode(', ', $f) . ' FROM ' . pms_q($t)) as $r) {
        $pid = trim((string)($r['x_id'] ?? '')); if ($pid === '') continue;
        $d = ['pid' => mb_substr($pid, 0, 64), 'pcust' => trim((string)($r['x_customer'] ?? '')), 'pcust_name' => trim((string)($r['x_customer_name'] ?? '')),
            'echo' => mb_strtolower(trim((string)($r['x_src'] ?? ''))) === 'mrs', 'src_key' => trim((string)($r['x_src_key'] ?? ''))];
        foreach (['name', 'serial', 'model', 'vendor', 'os', 'location'] as $k) $d[$k] = trim((string)($r['x_' . $k] ?? ''));
        $d['serial'] = implode(', ', pms_serial_parts($d['serial'])) ?: $d['serial']; // "SN1,SN2 / SN3" → "SN1, SN2, SN3"
        $d['installed'] = pms_date($r['x_installed'] ?? ''); $d['start'] = pms_date($r['x_start'] ?? ''); $end = pms_date($r['x_end'] ?? '');
        $d['target'] = (!isset($cols['active']) || pms_truthy($r['x_active'] ?? '')) && ($end === '' || $end >= $today);
        $d['end'] = $end; $d['site'] = mb_substr(trim((string)($r['x_site'] ?? '')), 0, 100);
        $o[$d['pid']] = $d;
    }
    return $o;
}
/* PMS 고객 → MRS 고객 (이어진 고객 / 이름이 같은 고객을 잇기 / 새로 만들기). 기존 고객 DB 표(legacy_table)를 씀 */
function pms_cust_index() {
    $t = legacy_table(); $by = ['id' => [], 'name' => []]; if (!$t) return $by;
    [$sql, $ext, , ] = legacy_select($t);
    foreach (all($sql) as $r) { $row = legacy_row($r, $ext); $by['id'][$row['id']] = $row; $by['name'][collector_key($row['name'])][] = $row; if (!empty($row['code'])) $by['code'][(string)$row['code']] = $row; }
    return $by;
}
function pms_cust_src($p, $by) { // 고객 번호 → (없으면) 코드 → 고객명이 꼭 하나 같은 고객
    $id = $p['pcust']; if ($id !== '' && ($x = $by['id'][$id] ?? ($by['code'][$id] ?? null))) return $x;
    foreach ([$p['pcust_name'], $id] as $nm) { if ($nm === '') continue; $h = $by['name'][collector_key($nm)] ?? []; if (count($h) === 1) return $h[0]; }
    return null;
}
/* PMS 고객을 MRS 고객으로 이어 만들기 (legacy/customers/{id}/link 와 같은 규칙: 이름·주소, 담당자1·2 를 전산담당자 초기값으로) */
function legacy_link_create($src, $note = '') {
    $cid = ins('mrs_customer', ['legacy_customer_id' => $src['id'], 'name' => mb_substr($src['name'], 0, 200), 'address' => mb_substr($src['address'], 0, 500), 'site' => '', 'memo' => $note, 'created_at' => now(), 'updated_at' => now()]);
    $k = 0;
    foreach (['contact1', 'contact2'] as $c) {
        $nm = trim($src[$c] ?? ''); if ($nm === '') continue; $em = $src[$c . '_email'] ?? '';
        ins('mrs_customer_contact', ['customer_id' => $cid, 'name' => mb_substr($nm, 0, 100), 'phone' => mb_substr($src[$c . '_phone'] ?? '', 0, 50), 'email' => mb_substr($em, 0, 200), 'department' => '', 'position' => '',
            'receive_reports' => $em ? 1 : 0, 'is_primary' => $k++ === 0 ? 1 : 0, 'created_at' => now(), 'updated_at' => now()]);
    }
    return (int)$cid;
}
function pms_mrs_customer($src, $dry, &$plan) {
    $c = one("SELECT id, name FROM mrs_customer WHERE legacy_customer_id=?", [$src['id']]); if ($c) return (int)$c['id'];
    $k = collector_key($src['name']); // 수집기·직접 등록으로 먼저 만들어진 같은 이름 고객이 있으면 그 고객을 PMS 고객과 이음 (중복 고객을 만들지 않음)
    foreach (all("SELECT id, name FROM mrs_customer WHERE legacy_customer_id IS NULL OR legacy_customer_id=''") as $x) if (collector_key($x['name']) === $k) {
        $plan['cust_link'][] = ['id' => (int)$x['id'], 'name' => $x['name']];
        if (!$dry) { upd('mrs_customer', ['legacy_customer_id' => $src['id'], 'updated_at' => now()], $x['id']); audit('customer.link', $x['name'], 'PMS 장비 동기화: 같은 이름의 PMS 고객과 이음'); }
        return (int)$x['id']; }
    $plan['cust_new'][] = ['name' => $src['name']];
    if ($dry) return -1 - count($plan['cust_new']); // 미리 보기: 아직 없는 고객 (음수 번호)
    $cid = legacy_link_create($src, 'PMS 장비 동기화로 등록 (' . substr(now(), 0, 16) . ')'); audit('customer.create', $src['name'], 'PMS 장비 동기화로 등록 · 기존 고객 DB와 이음');
    return $cid;
}
function pms_base($e) { $b = jd((string)($e['pms_base'] ?? ''), []); return is_array($b) ? $b : []; }
/* 동기화 본체. $only_cid 를 주면 그 고객(이 PMS 고객과 이어져 있을 때)만. $dry = 미리 보기 (아무것도 바꾸지 않음) */
function pms_eq_sync($dry = false, $only_cid = 0, $who = '') {
    $m = pms_eq_map(); $rd = pms_eq_ready($m); if (!$rd) fail('PMS 장비 동기화 설정이 끝나지 않았습니다. [설정 › PMS 장비 동기화]에서 PMS 장비 표와 칸을 골라 주세요.');
    if (!legacy_table()) fail('기존 고객 DB(PMS 고객 표)를 읽을 수 없습니다. [설정 › 기존 고객 DB 연동]을 확인해 주세요.');
    $rows = pms_eq_rows($rd); $by = pms_cust_index(); $has_name = isset($rd[1]['name']);
    $plan = ['new' => [], 'link' => [], 'update' => [], 'gone' => [], 'back' => [], 'conflict' => [], 'skipped' => [], 'echo' => [], 'same' => 0, 'not_target' => 0, 'cust_new' => [], 'cust_link' => [], 'no_customer' => [], 'site_new' => []];
    $only_legacy = null;
    if ($only_cid) { $only_legacy = (string)val("SELECT legacy_customer_id FROM mrs_customer WHERE id=?", [$only_cid]); if ($only_legacy === '') return $plan; }
    $skip = []; foreach (all("SELECT pms_eq_id FROM mrs_pms_eq_skip") as $s) $skip[(string)$s['pms_eq_id']] = 1;
    $linked = []; foreach (all("SELECT * FROM mrs_equipment WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>''") as $e) $linked[(string)$e['pms_eq_id']] = $e;
    $seen = [];
    foreach ($rows as $pid => $p) {
        $pid = (string)$pid; // 배열 키가 숫자면 PHP 가 정수로 바꿈 → 번호는 늘 글자로
        $src = pms_cust_src($p, $by);
        if ($only_legacy !== null && (!$src || (string)$src['id'] !== $only_legacy)) continue;
        $label = $p['name'] !== '' ? $p['name'] : (trim($p['model'] . ($p['serial'] !== '' ? ' (' . $p['serial'] . ')' : '')) ?: "PMS #$pid");
        // PMS [MRS 연동]이 MRS 에서 가져간 줄 (src='mrs'): 원래 MRS 장비와 잇기만 하고 새로 만들거나 덮어쓰지 않음 (서로 주고받으며 장비가 늘거나 값이 되돌아가지 않게)
        if ($p['echo']) { $seen[$pid] = 1; if (isset($linked[$pid])) { $plan['same']++; continue; }
            $e = ctype_digit($p['src_key']) ? one("SELECT * FROM mrs_equipment WHERE id=? AND (pms_eq_id IS NULL OR pms_eq_id='')", [(int)$p['src_key']]) : null;
            if (!$e && $p['serial'] !== '') foreach (all("SELECT * FROM mrs_equipment WHERE (pms_eq_id IS NULL OR pms_eq_id='') AND serial<>''") as $x) if (pms_serial_match($x['serial'], $p['serial'])) { $e = $x; break; }
            $plan['echo'][] = ['pid' => $pid, 'name' => $e ? $e['name'] : $label, 'id' => $e ? (int)$e['id'] : null];
            if ($e && !$dry) { upd('mrs_equipment', ['pms_eq_id' => $pid, 'pms_echo' => 1, 'pms_synced_at' => now()], $e['id']); $linked[$pid] = $e; }
            continue; }
        if (!$p['target']) { $plan['not_target']++; continue; }
        $seen[$pid] = 1;
        if (isset($skip[$pid]) && !isset($linked[$pid])) { $plan['skipped'][] = ['pid' => $pid, 'name' => $label]; continue; }
        if (!$src) { $plan['no_customer'][] = ['pid' => $pid, 'name' => $label, 'customer' => $p['pcust']]; continue; }
        $e = $linked[$pid] ?? null; $how_link = '';
        if (!$e) {
            $cid = pms_mrs_customer($src, $dry, $plan);
            $cands = $cid > 0 ? all("SELECT * FROM mrs_equipment WHERE customer_id=? AND (pms_eq_id IS NULL OR pms_eq_id='') AND disposed_at IS NULL ORDER BY id", [$cid]) : [];
            if ($p['serial'] !== '') foreach ($cands as $x) if (pms_serial_match($x['serial'], $p['serial'])) { $e = $x; $how_link = '시리얼'; break; }
            if (!$e && $has_name) foreach ($cands as $x) if (($p['serial'] === '' || trim((string)$x['serial']) === '') && $p['name'] !== '' && collector_key($x['name']) === collector_key($p['name'])) { $e = $x; $how_link = '이름'; break; }
            if (!$e && $p['serial'] !== '') { // 같은 시리얼이 다른 고객에 있으면 새로 만들지 않음 (수집기가 다른 고객 이름으로 올렸을 수 있음)
                foreach (all("SELECT e.id, e.name, e.serial, e.pms_eq_id, c.name cname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id WHERE e.customer_id<>? AND e.disposed_at IS NULL AND e.serial<>''", [$cid]) as $x)
                    if (pms_serial_match($x['serial'], $p['serial'])) { $plan['conflict'][] = ['pid' => $pid, 'name' => $label, 'why' => "같은 시리얼(" . $p['serial'] . ")이 다른 고객 '{$x['cname']}'의 '{$x['name']}' 장비에 있습니다. MRS 에서 고객을 바로잡은 뒤 다시 동기화하세요.", 'equipment_id' => (int)$x['id']]; continue 2; }
            }
            if (!$e) { // 새로 등록
                $d = ['customer_id' => $cid, 'name' => pms_new_name($p, $cid), 'vendor' => mb_substr($p['vendor'], 0, 50), 'model' => mb_substr($p['model'], 0, 100), 'serial' => mb_substr($p['serial'], 0, 200),
                    'os_version' => mb_substr($p['os'], 0, 100), 'location' => mb_substr($p['location'], 0, 200), 'installed_at' => $p['installed'] !== '' && $p['installed'] <= today() ? $p['installed'] : null,
                    'memo' => 'PMS 유지보수 대상장비에서 가져옴', 'is_active' => 1, 'equip_class' => 'maint', 'pms_eq_id' => $pid, 'pms_base' => je(pms_base_of($p)), 'pms_synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    'site_id' => $p['site'] !== '' ? pms_site_id($cid, $src['name'], $p['site'], $dry, $plan) : null];
                $plan['new'][] = ['pid' => $pid, 'name' => $d['name'], 'customer' => $src['name'], 'serial' => $p['serial']];
                if (!$dry) { $id = ins('mrs_equipment', $d); audit_eq('equipment.create', $id, $d['name'], 'PMS 동기화' . ($who ? " ($who)" : '')); }
                continue;
            }
            $plan['link'][] = ['pid' => $pid, 'id' => (int)$e['id'], 'name' => $e['name'], 'by' => $how_link, 'customer' => $src['name']];
            $e['pms_base'] = ''; // 처음 잇는 장비: PMS 값이 모두 '바뀐 것'으로 보고 PMS 값을 씀 (PMS 가 주)
        }
        // 값 맞추기: PMS 값이 지난번과 달라졌을 때만 덮어씀
        $base = pms_base($e); $new = pms_base_of($p); $d = []; $chg = [];
        foreach (PMS_EQ_OWNED as $k => $n) {
            if ($k === 'name' && !$has_name) continue; // PMS 에 시스템명 칸이 없으면 이름은 MRS 것 (수집기·엔지니어가 넣은 클러스터 이름 유지)
            $pv = $new[$k]; if ($pv === '' || (array_key_exists($k, $base) && $base[$k] === $pv)) continue;
            $col = PMS_EQ_COL[$k]; $cur = (string)($e[$col] ?? '');
            if ($k === 'installed' && $pv > today()) continue;
            if ($cur !== $pv) { $d[$col] = $pv; $chg[] = ['field' => $k, 'from' => $cur, 'to' => $pv, 'edited' => array_key_exists($k, $base) && $cur !== $base[$k]]; }
        }
        if (trim((string)$e['os_version']) === '' && $p['os'] !== '') $d['os_version'] = mb_substr($p['os'], 0, 100);
        // 사이트: PMS 사이트가 바뀌었을 때(또는 MRS 에 사이트가 없을 때)만 옮김. 엔지니어가 MRS 에서 고른 사이트(대장)는 PMS 가 그대로면 그대로
        if ($p['site'] !== '' && (array_key_exists('site', $base) ? $base['site'] !== $p['site'] : empty($e['site_id']))) {
            $sid = pms_site_id((int)$e['customer_id'], $src['name'], $p['site'], $dry, $plan);
            if ((string)$sid !== (string)($e['site_id'] ?? '') && ($sid || $dry)) { $d['site_id'] = $sid; $chg[] = ['field' => 'site', 'from' => (string)val("SELECT name FROM mrs_site WHERE id=?", [(int)$e['site_id']]), 'to' => $p['site'], 'edited' => false]; }
        }
        if ($e['equip_class'] !== 'maint' && empty($e['pms_gone_at'])) { $d['equip_class'] = 'maint'; $chg[] = ['field' => 'class', 'from' => EQ_CLASSES[eq_class($e['equip_class'])], 'to' => EQ_CLASSES['maint'], 'edited' => false]; }
        $back = !empty($e['pms_gone_at']);
        if ($back) { $d['pms_gone_at'] = null; $d['equip_class'] = 'maint'; if (strpos((string)$e['maint_off_reason'], PMS_GONE_REASON) === 0) { $d['maint_off_at'] = null; $d['maint_off_reason'] = null; } $plan['back'][] = ['id' => (int)$e['id'], 'name' => $e['name']]; }
        if ((string)$e['customer_id'] !== (string)($src_cid = (int)val("SELECT id FROM mrs_customer WHERE legacy_customer_id=?", [$src['id']])) && $src_cid)
            $plan['conflict'][] = ['pid' => $pid, 'name' => $e['name'], 'why' => "PMS 에서는 고객이 '{$src['name']}' 입니다. MRS 에서 장비 고객을 확인해 주세요 (보고서 이력이 있어 자동으로 옮기지 않음).", 'equipment_id' => (int)$e['id']];
        if ($dry) unset($d['site_id']); // 미리 보기: 아직 없는 사이트 번호를 적지 않음
        if ($chg) $plan['update'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'changes' => $chg];
        if (!$chg && !$back && !$how_link) $plan['same']++;
        if (!$dry) {
            upd('mrs_equipment', $d + ['pms_eq_id' => $pid, 'pms_base' => je($new), 'pms_synced_at' => now(), 'updated_at' => $d ? now() : ($e['updated_at'] ?: now())], $e['id']);
            if ($how_link) audit_eq('equipment.pms_link', $e['id'], $e['name'], "PMS 장비 #$pid 와 이음 ($how_link)");
            if ($chg) audit_eq('equipment.update', $e['id'], $d['name'] ?? $e['name'], 'PMS 동기화: ' . implode(', ', array_map(function ($c) { return "{$c['field']} {$c['from']} → {$c['to']}"; }, $chg)));
            if ($back) audit_eq('equipment.maint_on', $e['id'], $e['name'], 'PMS 유지보수 대상으로 돌아옴');
        }
    }
    // PMS 대상에서 빠진 장비: 지우지 않고 유지보수 중단 (한 번만. 그 뒤 엔지니어가 바꾼 것은 그대로 둠)
    foreach ($linked as $pid => $e) {
        $pid = (string)$pid;
        if (isset($seen[$pid]) || !empty($e['pms_gone_at']) || $e['disposed_at'] || !empty($e['pms_echo'])) continue;
        if ($only_legacy !== null && (string)val("SELECT legacy_customer_id FROM mrs_customer WHERE id=?", [$e['customer_id']]) !== $only_legacy) continue;
        $why = PMS_GONE_REASON . ' (' . today() . ' 동기화' . (isset($rows[$pid]) ? ($rows[$pid]['end'] !== '' && $rows[$pid]['end'] < today() ? ', 종료일 ' . $rows[$pid]['end'] : ', 대상 아님') : ', PMS 에 없음') . ')';
        $plan['gone'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'why' => $why];
        if (!$dry) { $d = ['pms_gone_at' => now(), 'updated_at' => now()]; if (!$e['maint_off_at']) $d += ['maint_off_at' => now(), 'maint_off_reason' => mb_substr($why, 0, 500)];
            upd('mrs_equipment', $d, $e['id']); audit_eq('equipment.maint_off', $e['id'], $e['name'], $why); }
    }
    unset($plan['_site']); $plan['total'] = count($rows); $plan['dry'] = $dry; $plan['at'] = now();
    if (!$dry && !$only_cid) {
        set_setting('pms_eq_last', je(['at' => now(), 'by' => $who, 'new' => count($plan['new']), 'link' => count($plan['link']), 'update' => count($plan['update']), 'gone' => count($plan['gone']), 'back' => count($plan['back']), 'conflict' => count($plan['conflict']), 'total' => $plan['total']]));
        audit('equipment.pms_sync', '', sprintf('새로 %d · 이음 %d · 바뀜 %d · 대상 빠짐 %d · 돌아옴 %d · 확인 필요 %d', count($plan['new']), count($plan['link']), count($plan['update']), count($plan['gone']), count($plan['back']), count($plan['conflict'])));
    }
    return $plan;
}
function pms_base_of($p) { $o = []; foreach (PMS_EQ_OWNED as $k => $n) $o[$k] = mb_substr((string)$p[$k], 0, $n); $o['start'] = $p['start']; $o['end'] = $p['end']; $o['site'] = $p['site']; return $o; }
/* PMS 사이트 이름 → 그 고객의 MRS 사이트(점검 이력 대장). 없으면 만듦 (미리 보기에서는 만들 목록에만 적음) */
function pms_site_id($cid, $cname, $name, $dry, &$plan) {
    $name = mb_substr(trim($name), 0, 100); if ($name === '') return null;
    $k = $cid . '|' . $name;
    if ($cid > 0 && ($id = val("SELECT id FROM mrs_site WHERE customer_id=? AND (pms_name=? OR name=?) ORDER BY CASE WHEN pms_name=? THEN 0 ELSE 1 END, id LIMIT 1", [$cid, $name, $name, $name]))) {
        if (!$dry && !val("SELECT pms_name FROM mrs_site WHERE id=?", [$id])) upd('mrs_site', ['pms_name' => $name], $id);
        return (int)$id; }
    if (!isset($plan['_site'][$k])) { $plan['_site'][$k] = 1; $plan['site_new'][] = ['customer' => $cname, 'name' => $name]; }
    if ($dry || $cid <= 0) return null;
    $id = ins('mrs_site', ['customer_id' => $cid, 'name' => $name, 'note' => 'PMS 사이트에서 가져옴', 'pms_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    audit('site.add', $cname, $name . ' (PMS 장비 동기화)');
    return (int)$id;
}
/* PMS 에 시스템명이 없을 때 새 장비 이름: 모델 (같은 고객에 같은 이름이 있으면 시리얼을 붙임) */
function pms_new_name($p, $cid) {
    if ($p['name'] !== '') $nm = $p['name']; else $nm = $p['model'] !== '' ? $p['model'] : ($p['serial'] !== '' ? $p['serial'] : 'PMS 장비 #' . $p['pid']);
    $nm = mb_substr($nm, 0, 100); $sn = pms_serial_parts($p['serial'])[0] ?? '';
    if ($cid > 0 && $sn !== '' && val("SELECT COUNT(*) FROM mrs_equipment WHERE customer_id=? AND name=?", [$cid, $nm])) $nm = mb_substr($nm, 0, 100 - mb_strlen($sn) - 3) . " ($sn)";
    return $nm;
}
/* 자동 동기화: 고객 목록·수집기 목록을 열 때 한 시간에 한 번 (조용히, 실패해도 화면은 그대로) */
function pms_eq_auto() {
    static $done = false; if ($done) return; $done = true;
    try { $m = pms_eq_map(); if (empty($m['auto']) || !pms_eq_ready($m) || !legacy_table()) return;
        $last = jd((string)get_setting('pms_eq_last', ''), []); if (!empty($last['at']) && strtotime($last['at']) > time() - 3600) return;
        set_setting('pms_eq_last', je(['at' => now()] + (array)$last)); // 동시에 여러 번 돌지 않게 먼저 적음
        pms_eq_sync(false, 0, '자동');
    } catch (Throwable $e) { error_log('MRS PMS 장비 자동 동기화: ' . $e->getMessage()); }
}
/* 한 고객만 (수집기 자동 등록·장비 직접 추가 전에): 그 고객의 PMS 장비를 먼저 가져와 같은 시리얼이면 그 장비를 쓰게 함 */
function pms_eq_sync_customer($cid) {
    try { if (!pms_eq_ready() || !legacy_table()) return false; pms_eq_sync(false, (int)$cid, '고객별'); return true; }
    catch (Throwable $e) { error_log('MRS PMS 장비 동기화(고객): ' . $e->getMessage()); return false; }
}
/* MRS 에서 PMS 장비를 지우면 다시 가져오지 않게 적어 둠 */
function pms_eq_skip_add($e, $why) {
    if (empty($e['pms_eq_id'])) return;
    if (!one("SELECT id FROM mrs_pms_eq_skip WHERE pms_eq_id=?", [$e['pms_eq_id']]))
        ins('mrs_pms_eq_skip', ['pms_eq_id' => $e['pms_eq_id'], 'customer_id' => (int)$e['customer_id'], 'name' => mb_substr((string)$e['name'], 0, 100), 'serial' => mb_substr((string)$e['serial'], 0, 200), 'reason' => mb_substr($why, 0, 200), 'by_user' => (int)(me()['id'] ?? 0), 'created_at' => now()]);
}

route('GET', 'pms-eq/setup', function () {
    need('settings.manage'); $m = pms_eq_map(); $tables = pms_tables(); $sel = null;
    if (empty($m['v']) && ($rd = pms_eq_ready($m))) $m['cols'] += $rd[1]; // 1.0.150 에서 저장한 설정: 자동으로 짝지은 센터(사이트) 칸도 화면에 보이게
    foreach ($tables as $t) if ($t['name'] === $m['table']) $sel = $t;
    out(['map' => $m, 'ready' => (bool)pms_eq_ready($m), 'legacy_ok' => (bool)legacy_table(), 'fields' => array_map(function ($f) { return ['label' => $f[0], 'required' => $f[1]]; }, PMS_EQ_FIELDS),
        'tables' => array_map(function ($t) { return ['name' => $t['name'], 'columns' => $t['columns'], 'guess' => $t['guess'], 'score' => $t['score']]; }, array_slice($tables, 0, 200)),
        'selected' => $sel, 'last' => jd((string)get_setting('pms_eq_last', ''), null)]);
});
route('PUT', 'pms-eq/setup', function () use ($in) {
    $me = need('settings.manage'); $t = trim((string)($in['table'] ?? ''));
    if ($t !== '' && (!pms_ident($t) || strpos($t, 'mrs_') === 0)) fail('PMS 장비 표 이름이 올바르지 않습니다.');
    if ($t !== '' && !has_table($t)) fail("DB 에 '$t' 표가 없습니다.");
    $have = $t !== '' ? table_columns($t) : []; $cols = [];
    foreach (PMS_EQ_FIELDS as $k => $f) { $c = trim((string)($in['cols'][$k] ?? '')); if ($c === '') { if ($f[1] && $t !== '') fail("'{$f[0]}' 칸을 골라 주세요."); continue; }
        if (!in_array($c, $have, true)) fail("'$t' 표에 '$c' 칸이 없습니다."); $cols[$k] = $c; }
    if ($t !== '' && !isset($cols['customer']) && !isset($cols['customer_name'])) fail('고객 번호나 고객명 칸 중 하나는 골라 주세요.');
    if ($t !== '' && !isset($cols['name']) && !isset($cols['model']) && !isset($cols['serial'])) fail('시스템명·모델·시리얼 중 하나는 골라 주세요.');
    $m = ['table' => $t, 'cols' => $cols, 'auto' => !empty($in['auto']) ? 1 : 0, 'v' => 2]; // v2: 센터(사이트) 칸도 고른 그대로 (비우면 안 씀)
    set_setting('pms_eq_map', je($m), false, $me['id']); audit('settings.update', '', 'PMS 장비 동기화 설정: ' . ($t ?: '끔'));
    out(['ok' => true, 'map' => $m, 'ready' => (bool)pms_eq_ready($m)]);
});
// 미리 보기(dry=1) / 실행. 장비 수정 권한이면 누구나 (설정은 관리자만)
route('POST', 'pms-eq/sync', function () use ($in) {
    $me = need('equipment.edit'); $dry = !empty($in['dry']); $cid = (int)($in['customer_id'] ?? 0);
    if ($cid) customer_out($cid);
    $p = pms_eq_sync($dry, $cid, $me['full_name'] ?: $me['username']);
    out($p);
});
route('GET', 'pms-eq/status', function () {
    need('customer.view'); $m = pms_eq_map();
    out(['ready' => (bool)pms_eq_ready($m), 'table' => $m['table'], 'auto' => (bool)$m['auto'], 'last' => jd((string)get_setting('pms_eq_last', ''), null),
        'linked' => (int)val("SELECT COUNT(*) FROM mrs_equipment WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>''"),
        'skipped' => array_map(function ($s) { return ['id' => (int)$s['id'], 'pms_eq_id' => $s['pms_eq_id'], 'customer_id' => (int)$s['customer_id'], 'name' => $s['name'], 'serial' => $s['serial'], 'reason' => $s['reason'], 'at' => substr((string)$s['created_at'], 0, 16)]; },
            all("SELECT * FROM mrs_pms_eq_skip ORDER BY id DESC LIMIT 200"))]);
});
// MRS 에서 지운 PMS 장비를 다시 가져오게 (지운 기록을 없앰 → 다음 동기화 때 새로 등록)
route('DELETE', 'pms-eq/skip/(\d+)', function ($id) {
    need('equipment.edit'); $s = one("SELECT * FROM mrs_pms_eq_skip WHERE id=?", [$id]); if (!$s) fail('기록을 찾을 수 없습니다.', 404);
    q("DELETE FROM mrs_pms_eq_skip WHERE id=?", [$id]); audit('equipment.pms_unskip', $s['name'], 'PMS 장비 #' . $s['pms_eq_id'] . ' 다시 가져오기');
    out(['ok' => true]);
});
