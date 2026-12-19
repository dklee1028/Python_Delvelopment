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
    // 2026-12-19 (MRS 2.1.0) 사용자 "PMS랑 연동하던 유지보수 대상장비와 백계약현황은 CMS의 고객장비운용현황이랑 연동하여 워런티 장비+유지보수대상장비 및 백계약현황등의 데이타를 연동"
    //   워런티: 구분 칸 값에 워런티·Warranty·무상이 있거나 워런티 종료일이 오늘 이후면 워런티 장비. 워런티로만 들어온 장비는 점검 대상이 아님(구분 '워런티 장비', 엔지니어가 유지보수 대상으로 바꿀 수 있음)
    //   백계약: 백계약 칸(Y·1·진행)이나 백계약 번호·종료일이 있으면 '백계약 중'. 백계약이 따로 표에 있으면 [백계약 표]에서 시리얼로 맞춤
    'kind' => ['구분 칸 (워런티·무상 = 워런티, 유지보수·유상 = 유지보수)', false, ['op_type', 'oper_type', 'support_type', 'service_type', 'svc_type', 'contract_kind', 'contract_type', 'cms_type', 'equip_status', 'maint_kind', 'kind', 'maint_type']],
    'w_start' => ['워런티 시작일', false, ['warranty_start', 'warranty_start_date', 'wty_start', 'wrt_start', 'free_start', 'free_start_date', 'w_start']],
    'w_end' => ['워런티 종료일', false, ['warranty_end', 'warranty_end_date', 'wty_end', 'wrt_end', 'free_end', 'free_end_date', 'w_end', 'warranty_expire']],
    'bc' => ['백계약 여부 칸 (Y·1·진행 = 백계약 중)', false, ['bc_yn', 'is_bc', 'bc_flag', 'back_contract', 'back_contract_yn', 'bcontract_yn', 'bc_use', 'bc']],
    'bc_no' => ['백계약 번호', false, ['bc_no', 'bc_contract_no', 'back_contract_no', 'bcontract_no', 'bc_contract']],
    'bc_vendor' => ['백계약 업체(벤더)', false, ['bc_vendor', 'back_vendor', 'bc_company', 'bc_partner', 'bcontract_vendor']],
    'bc_sla' => ['백계약 SLA', false, ['bc_sla', 'back_sla', 'sla']],
    'bc_start' => ['백계약 시작일', false, ['bc_start', 'bc_start_date', 'back_start', 'bcontract_start']],
    'bc_end' => ['백계약 종료일', false, ['bc_end', 'bc_end_date', 'back_end', 'bcontract_end']],
    'src' => ['출처 칸 (mrs = MRS 에서 PMS 로 가져간 줄)', false, ['src', 'source', 'origin']],
    'src_key' => ['출처 번호 (MRS 장비 번호)', false, ['src_key', 'source_key', 'origin_key']],
];
const PMS_EQ_OWNED = ['name' => 100, 'serial' => 200, 'model' => 100, 'vendor' => 50, 'location' => 200, 'installed' => 10]; // PMS 가 주인 칸 (MRS 칸 크기)
const PMS_EQ_COL = ['name' => 'name', 'serial' => 'serial', 'model' => 'model', 'vendor' => 'vendor', 'location' => 'location', 'installed' => 'installed_at'];
const PMS_GONE_REASON = 'PMS 유지보수 대상에서 빠짐'; // 예전 기록 (1.0.150~2.0.1)
const PMS_GONE_TAIL = '유지보수 대상에서 빠짐';      // 2.1.0: 앞에 원본 이름(CMS·PMS)을 붙임. 되살릴 때는 이 말이 들어 있으면 풂
const PMS_EQ_SHARED = ['site', 'bc_sla'];
/* 따로 있는 백계약 표 (예: PMS pms_bcontract). 장비 시리얼로 맞춤 (장비 번호 칸이 있으면 그것 먼저) */
const PMS_BC_FIELDS = [
    'serial' => ['시리얼', true, ['serial_no', 'serial', 'serial_number', 'sn', 'sys_serial', 'equip_serial']],
    'equip' => ['원본 장비 번호 (장비 표의 번호)', false, ['equip_id', 'equipment_id', 'eq_id', 'cms_equip_id', 'asset_id']],
    'no' => ['백계약 번호', false, ['contract_no', 'bc_no', 'contract_num', 'bc_contract_no']],
    'vendor' => ['백계약 업체(벤더)', false, ['vendor', 'bc_vendor', 'partner', 'company']],
    'sla' => ['SLA', false, ['sla', 'bc_sla', 'service_level']],
    'start' => ['시작일', false, ['start_date', 'bc_start', 'contract_start', 'start']],
    'end' => ['종료일 (지나면 백계약 아님)', false, ['end_date', 'bc_end', 'contract_end', 'end', 'expire_date']],
    'active' => ['사용 칸 (해지·0 = 아님)', false, ['is_active', 'active', 'status', 'use_yn']],
];
const PMS_WARRANTY_RX = '/워런티|warranty|wty|무상|하자/iu';
const PMS_MAINT_RX = '/유지\s*보수|유상|maint|ma\b|정기/iu';
/* ===== CMS 고객장비운용현황 (2.1.0) =====
   CMS(DATANEX 계약관리시스템 1.26.x, 같은 DB) 의 [유지보수 › 고객 장비 운용 현황] = 워런티 장비(cms_warranty) + 유지보수 대상 장비(cms_mnt_equip) 를 그대로 읽음 (CMS 표는 바꾸지 않음).
   - 유지보수 대상: cms_mnt_equip + 계약(cms_mnt_contracts). 해지·종료일 지난 계약은 대상 아님, 시작 전 계약은 대상 (갱신 계약). 갱신되어 다음 계약이 있는 예전 계약 줄은 뺌 (CMS 화면과 같음). 기타 매출(category=other) 계약은 뺌.
   - 워런티 장비: 유지보수로 넘어가지 않은 cms_warranty (state=active, 만료일이 오늘 이후). 유지보수 장비라도 워런티 만료일(장비 w_end → 워런티 줄)이 오늘 이후면 워런티 표시.
   - 백계약: 장비에 연결된 CMS 백계약(cms_backs, 종료일 오늘 이후). 없고 진행 형태가 '자체'가 아니면 PMS 백계약(pms_bcontract, 시리얼 같음·사용·종료일 오늘 이후) — CMS 화면의 'PMS 백계약 있음'과 같은 규칙.
   - 고객: 계약 사이트의 공유 거래처(cms_partners.pms_customer_id = PMS 고객 번호 = MRS 기존 고객 DB 번호) → 없으면 사이트 이름이 꼭 하나 같은 고객.
   - 장비 번호: 워런티에서 넘어온 장비는 'w워런티번호'(워런티 → 유지보수로 넘어가도 같은 장비), 나머지는 'm장비줄번호'.
   - CMS 장비명은 새 장비 이름으로만 씀 (수집기·엔지니어가 넣은 시스템명을 덮어쓰지 않음). CMS 사이트는 MRS 고객이라 센터를 만들지 않음. */
const CMS_SRC = '@cms';
const CMS_EQ_COLS = ['id' => 'id', 'customer' => 'site_partner_id', 'customer_name' => 'site_name', 'serial' => 'serial_no', 'model' => 'model', 'vendor' => 'maker', 'location' => 'location', 'installed' => 'delivery_date', 'start' => 'start_date', 'end' => 'end_date'];
function cms_eq_ok() { return has_table('cms_mnt_equip') && has_table('cms_mnt_contracts'); }
function cms_col($t, $c, $expr, $as) { static $cache = []; if (!isset($cache[$t])) $cache[$t] = has_table($t) ? table_columns($t) : []; return (in_array($c, $cache[$t], true) ? $expr : 'NULL') . " AS $as"; }
function cms_eq_rows() {
    $today = today(); $o = [];
    $hasW = has_table('cms_warranty'); $hasB = has_table('cms_backs'); $hasP = has_table('cms_partners');
    // PMS 백계약 (CMS 와 같은 규칙: 사용 중·종료일 오늘 이후, 시리얼 같음)
    $pmsbc = [];
    if (has_table('pms_bcontract')) foreach (all("SELECT * FROM pms_bcontract") as $b) {
        if (isset($b['is_active']) && !(int)$b['is_active']) continue; $end = pms_date($b['end_date'] ?? ''); if ($end !== '' && $end < $today) continue;
        $c = ['no' => mb_substr((string)($b['contract_no'] ?? ''), 0, 80), 'vendor' => mb_substr((string)($b['vendor'] ?? ''), 0, 80), 'sla' => mb_substr((string)($b['sla'] ?? ''), 0, 40), 'start' => pms_date($b['start_date'] ?? ''), 'end' => $end, 'from' => 'PMS 백계약'];
        foreach (pms_serial_parts($b['serial_no'] ?? '') as $sn) $pmsbc[$sn] = $c; }
    $base = function ($pid, $r) { return ['pid' => $pid, 'echo' => false, 'src_key' => '', 'name' => trim((string)$r['equip_name']), 'serial' => implode(', ', pms_serial_parts($r['serial_no'] ?? '')) ?: trim((string)$r['serial_no']),
        'model' => trim((string)$r['model']), 'vendor' => trim((string)$r['maker']), 'os' => '', 'location' => trim((string)$r['location']), 'site' => '', 'kind' => '']; };
    // ① 유지보수 대상 장비
    $sel = ['e.id AS eid', cms_col('cms_mnt_equip', 'warranty_id', 'e.warranty_id', 'wid'), 'e.maker', 'e.equip_name', 'e.model', 'e.serial_no', 'e.location', cms_col('cms_mnt_equip', 'back_mode', 'e.back_mode', 'back_mode'),
        cms_col('cms_mnt_equip', 'w_start', 'e.w_start', 'ew_start'), cms_col('cms_mnt_equip', 'w_end', 'e.w_end', 'ew_end'),
        'm.id AS mid', 'm.mnt_no', 'm.site_name', cms_col('cms_mnt_contracts', 'category', 'm.category', 'category'), 'm.start_date', 'm.end_date', 'm.state', cms_col('cms_mnt_contracts', 'site_partner_id', 'm.site_partner_id', 'spid')];
    $join = '';
    $renew = in_array('renewed_to', table_columns('cms_mnt_contracts'), true);
    if ($renew) $join .= ' LEFT JOIN cms_mnt_contracts nx ON nx.id=m.renewed_to AND nx.deleted_at IS NULL';
    if ($hasP && in_array('pms_customer_id', table_columns('cms_partners'), true) && in_array('site_partner_id', table_columns('cms_mnt_contracts'), true)) { $sel[] = 'sp.pms_customer_id AS sp_pms'; $join .= ' LEFT JOIN cms_partners sp ON sp.id=m.site_partner_id'; } else $sel[] = 'NULL AS sp_pms';
    if ($hasB && in_array('back_id', table_columns('cms_mnt_equip'), true)) { array_push($sel, 'b.b_no', 'b.vendor_name AS b_vendor', 'b.contract_no AS b_cno', 'b.sla AS b_sla', 'b.start_date AS b_start', 'b.end_date AS b_end'); $join .= ' LEFT JOIN cms_backs b ON b.id=e.back_id AND b.deleted_at IS NULL'; }
    else array_push($sel, 'NULL AS b_no', 'NULL AS b_vendor', 'NULL AS b_cno', 'NULL AS b_sla', 'NULL AS b_start', 'NULL AS b_end');
    if ($hasW && in_array('warranty_id', table_columns('cms_mnt_equip'), true)) { array_push($sel, 'w.w_start AS ww_start', 'w.w_end AS ww_end', 'w.delivery_date AS w_deliv'); $join .= ' LEFT JOIN cms_warranty w ON w.id=e.warranty_id AND w.deleted_at IS NULL'; }
    else array_push($sel, 'NULL AS ww_start', 'NULL AS ww_end', 'NULL AS w_deliv');
    $sql = 'SELECT ' . implode(', ', $sel) . ' FROM cms_mnt_equip e JOIN cms_mnt_contracts m ON m.id=e.mnt_id AND m.deleted_at IS NULL' . $join . ($renew ? ' WHERE nx.id IS NULL' : '') . ' ORDER BY m.id, e.id';
    foreach (all($sql) as $r) {
        if ((string)$r['category'] === 'other') continue; // 기타 매출 계약은 장비 유지보수가 아님
        $pid = !empty($r['wid']) ? 'w' . (int)$r['wid'] : 'm' . (int)$r['eid'];
        $d = $base($pid, $r); $d['pcust'] = trim((string)($r['sp_pms'] ?? '')); $d['pcust_name'] = trim((string)$r['site_name']);
        $d['start'] = pms_date($r['start_date']); $d['end'] = pms_date($r['end_date']); $d['installed'] = pms_date($r['w_deliv'] ?? '');
        $d['maint'] = (string)$r['state'] !== 'terminated' && ($d['end'] === '' || $d['end'] >= $today);
        $d['w_start'] = pms_date(($r['ew_start'] ?? '') ?: ($r['ww_start'] ?? '')); $d['w_end'] = pms_date(($r['ew_end'] ?? '') ?: ($r['ww_end'] ?? ''));
        $d['warranty'] = $d['w_end'] !== '' && $d['w_end'] >= $today;
        $bend = pms_date($r['b_end'] ?? '');
        if (!empty($r['b_no']) && ($bend === '' || $bend >= $today)) $d['bc'] = ['no' => mb_substr((string)$r['b_no'], 0, 80), 'vendor' => mb_substr((string)$r['b_vendor'], 0, 80), 'contract_no' => mb_substr((string)$r['b_cno'], 0, 80), 'sla' => mb_substr((string)$r['b_sla'], 0, 40), 'start' => pms_date($r['b_start']), 'end' => $bend, 'from' => 'CMS 백계약'];
        else { $d['bc'] = null; if ((string)$r['back_mode'] !== 'self') foreach (pms_serial_parts($r['serial_no'] ?? '') as $sn) if (isset($pmsbc[$sn])) { $d['bc'] = $pmsbc[$sn]; break; } }
        $d['kind'] = mb_substr((string)$r['mnt_no'], 0, 40);
        $d['target'] = $d['maint'] || $d['warranty'];
        if (isset($o[$pid]) && $o[$pid]['target'] && !$d['target']) continue; // 같은 장비가 두 계약에 있으면 살아 있는 쪽
        $o[$pid] = $d;
    }
    // ② 유지보수로 넘어가지 않은 워런티 장비
    if ($hasW) {
        $wc = table_columns('cms_warranty');
        $q = 'SELECT w.*' . ($hasP && in_array('pms_customer_id', table_columns('cms_partners'), true) ? ', p.pms_customer_id AS p_pms, p.company_name AS p_name' : ', NULL AS p_pms, NULL AS p_name') . ' FROM cms_warranty w'
            . ($hasP ? ' LEFT JOIN cms_partners p ON p.id=w.partner_id' : '') . ' WHERE w.deleted_at IS NULL' . (in_array('mnt_id', $wc, true) ? ' AND w.mnt_id IS NULL' : '');
        foreach (all($q) as $r) {
            $pid = 'w' . (int)$r['id']; if (isset($o[$pid])) continue;
            $d = $base($pid, $r);
            // 매출처가 사이트(최종 고객)와 같은 이름일 때만 그 거래처의 PMS 고객 번호를 씀 (리셀러 이름으로 잘못 붙지 않게)
            $d['pcust'] = $r['p_pms'] && collector_key((string)$r['p_name']) === collector_key((string)$r['site_name']) ? trim((string)$r['p_pms']) : ''; $d['pcust_name'] = trim((string)$r['site_name']);
            $d['start'] = ''; $d['end'] = ''; $d['installed'] = pms_date($r['delivery_date'] ?? '');
            $d['w_start'] = pms_date($r['w_start'] ?? ''); $d['w_end'] = pms_date($r['w_end'] ?? '');
            $d['maint'] = false; $d['warranty'] = (string)($r['state'] ?? 'active') === 'active' && $d['w_end'] !== '' && $d['w_end'] >= $today;
            $d['bc'] = null; $d['kind'] = mb_substr((string)($r['w_no'] ?? ''), 0, 40); $d['target'] = $d['warranty'];
            $o[$pid] = $d;
        }
    }
    return $o;
}
/* 원본 이름: 표 이름에 cms 가 있으면 CMS, 아니면 PMS (화면·메모 문구) */
function pms_src_label($m = null) { $m = $m ?: pms_eq_map(); return preg_match('/cms/i', (string)$m['table']) ? 'CMS' : 'PMS'; } // '@cms' 도 CMS
function pms_bc_ready($m) {
    $t = (string)($m['bc_table'] ?? ''); if (!pms_ident($t) || strpos($t, 'mrs_') === 0 || !has_table($t)) return null;
    $have = table_columns($t); $cols = [];
    foreach (PMS_BC_FIELDS as $k => $f) { $c = (string)($m['bc_cols'][$k] ?? ''); if ($c !== '' && in_array($c, $have, true)) $cols[$k] = $c; elseif ($f[1]) return null; }
    return [$t, $cols];
}
function pms_bc_guess($have) { $low = []; foreach ($have as $c) $low[strtolower($c)] = $c; $o = []; $used = [];
    foreach (PMS_BC_FIELDS as $k => $f) foreach ($f[2] as $cand) if (isset($low[$cand]) && !in_array($low[$cand], $used, true)) { $o[$k] = $low[$cand]; $used[] = $low[$cand]; break; }
    return $o; }
/* 백계약 표 읽기 → [시리얼 조각 => 계약, 'eq:번호' => 계약]. 종료일이 지났거나 해지된 줄은 뺌 */
function pms_bc_rows($m) {
    $rd = pms_bc_ready($m); if (!$rd) return [];
    [$t, $cols] = $rd; $f = []; foreach ($cols as $k => $c) $f[] = pms_q($c) . ' AS ' . pms_q('x_' . $k);
    $o = []; $today = today();
    foreach (all('SELECT ' . implode(', ', $f) . ' FROM ' . pms_q($t)) as $r) {
        $end = pms_date($r['x_end'] ?? ''); if ($end !== '' && $end < $today) continue;
        if (isset($cols['active']) && !pms_truthy($r['x_active'] ?? '')) continue;
        $c = ['no' => mb_substr(trim((string)($r['x_no'] ?? '')), 0, 80), 'vendor' => mb_substr(trim((string)($r['x_vendor'] ?? '')), 0, 80), 'sla' => mb_substr(trim((string)($r['x_sla'] ?? '')), 0, 40),
            'start' => pms_date($r['x_start'] ?? ''), 'end' => $end, 'from' => $t];
        $eq = trim((string)($r['x_equip'] ?? '')); if ($eq !== '') $o['eq:' . $eq] = $c;
        foreach (pms_serial_parts($r['x_serial'] ?? '') as $sn) $o[$sn] = $c;
    }
    return $o;
} // 다른 칸과 같은 PMS 칸을 써도 되는 키. 1.0.150 에서 저장한 설정에는 없으므로 칸 이름으로 자동 짝 (설정 v2 부터는 저장한 값)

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
    if ($t === CMS_SRC) return cms_eq_ok() ? [CMS_SRC, CMS_EQ_COLS] : null; // CMS 고객장비운용현황 (칸은 MRS 가 알아서 읽음)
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
    if ($rd[0] === CMS_SRC) return cms_eq_rows();
    [$t, $cols] = $rd; $f = []; foreach ($cols as $k => $c) $f[] = pms_q($c) . ' AS ' . pms_q('x_' . $k);
    $o = []; $today = today();
    foreach (all('SELECT ' . implode(', ', $f) . ' FROM ' . pms_q($t)) as $r) {
        $pid = trim((string)($r['x_id'] ?? '')); if ($pid === '') continue;
        $d = ['pid' => mb_substr($pid, 0, 64), 'pcust' => trim((string)($r['x_customer'] ?? '')), 'pcust_name' => trim((string)($r['x_customer_name'] ?? '')),
            'echo' => mb_strtolower(trim((string)($r['x_src'] ?? ''))) === 'mrs', 'src_key' => trim((string)($r['x_src_key'] ?? ''))];
        foreach (['name', 'serial', 'model', 'vendor', 'os', 'location'] as $k) $d[$k] = trim((string)($r['x_' . $k] ?? ''));
        $d['serial'] = implode(', ', pms_serial_parts($d['serial'])) ?: $d['serial']; // "SN1,SN2 / SN3" → "SN1, SN2, SN3"
        $d['installed'] = pms_date($r['x_installed'] ?? ''); $d['start'] = pms_date($r['x_start'] ?? ''); $end = pms_date($r['x_end'] ?? '');
        $active = !isset($cols['active']) || pms_truthy($r['x_active'] ?? '');
        // 워런티 / 유지보수 나누기: 구분 칸 값 → 워런티 종료일. 구분 칸이 워런티면 유지보수 대상 아님 (유지보수도 함께 적혀 있으면 둘 다)
        $kind = trim((string)($r['x_kind'] ?? '')); $kw = $kind !== '' && preg_match(PMS_WARRANTY_RX, $kind); $km = $kind !== '' && preg_match(PMS_MAINT_RX, $kind);
        $wend = pms_date($r['x_w_end'] ?? ''); $d['w_start'] = pms_date($r['x_w_start'] ?? ''); $d['w_end'] = $wend;
        $d['warranty'] = $active && ($kw || ($wend !== '' && $wend >= $today)) && ($wend === '' || $wend >= $today);
        // 구분 칸이 있으면 그 값대로. 없으면 워런티 중이면서 유지보수 기간(시작·종료일)이 비어 있는 장비는 워런티만
        $d['maint'] = $active && ($end === '' || $end >= $today) && ($kind !== '' ? ($km || !$kw) : !($d['warranty'] && $end === '' && $d['start'] === ''));
        $d['target'] = $d['maint'] || $d['warranty'];
        $d['kind'] = mb_substr($kind, 0, 40);
        // 백계약 (같은 표의 칸)
        $bend = pms_date($r['x_bc_end'] ?? ''); $bno = trim((string)($r['x_bc_no'] ?? ''));
        $bon = isset($cols['bc']) ? pms_truthy($r['x_bc'] ?? '') : ($bno !== '' || $bend !== '');
        $d['bc'] = $bon && ($bend === '' || $bend >= $today) ? ['no' => mb_substr($bno, 0, 80), 'vendor' => mb_substr(trim((string)($r['x_bc_vendor'] ?? '')), 0, 80), 'sla' => mb_substr(trim((string)($r['x_bc_sla'] ?? '')), 0, 40), 'start' => pms_date($r['x_bc_start'] ?? ''), 'end' => $bend, 'from' => $t] : null;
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
    $m = pms_eq_map(); $rd = pms_eq_ready($m); if (!$rd) fail('장비 동기화 설정이 끝나지 않았습니다. [설정 › 장비 동기화 (CMS·PMS)]에서 원본(CMS 고객장비운용현황 또는 PMS 장비 표)을 골라 주세요.');
    if (!legacy_table()) fail('기존 고객 DB(PMS 고객 표)를 읽을 수 없습니다. [설정 › 기존 고객 DB 연동]을 확인해 주세요.');
    $rows = pms_eq_rows($rd); $by = pms_cust_index(); $has_name = isset($rd[1]['name']);
    $plan = ['new' => [], 'link' => [], 'update' => [], 'gone' => [], 'back' => [], 'conflict' => [], 'skipped' => [], 'echo' => [], 'same' => 0, 'not_target' => 0, 'cust_new' => [], 'cust_link' => [], 'no_customer' => [], 'site_new' => []];
    $only_legacy = null;
    if ($only_cid) { $only_legacy = (string)val("SELECT legacy_customer_id FROM mrs_customer WHERE id=?", [$only_cid]); if ($only_legacy === '') return $plan; }
    $skip = []; foreach (all("SELECT pms_eq_id FROM mrs_pms_eq_skip") as $s) $skip[(string)$s['pms_eq_id']] = 1;
    $linked = []; foreach (all("SELECT * FROM mrs_equipment WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>''") as $e) $linked[(string)$e['pms_eq_id']] = $e;
    // 원본 번호가 바뀐 장비 (원본을 PMS → CMS 로 바꿈, CMS 계약 갱신으로 장비 줄이 새로 생김): 지금 원본에 없는 번호로 이어진 장비는 같은 고객·같은 시리얼이면 새 번호로 다시 이음
    $present = []; foreach ($rows as $k => $x) if ($x['target'] || $x['echo']) $present[(string)$k] = 1;
    $stale = []; foreach ($linked as $k => $e) if (!isset($present[(string)$k]) && empty($e['pms_echo']) && !$e['disposed_at']) $stale[(int)$e['customer_id']][] = (string)$k;
    $SRC = pms_src_label($m);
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
            if (!$e && $p['serial'] !== '' && $cid > 0) foreach ($stale[$cid] ?? [] as $j => $old) if (isset($linked[$old]) && pms_serial_match($linked[$old]['serial'], $p['serial'])) {
                $e = $linked[$old]; $how_link = "시리얼 (원본 번호 $old → $pid)"; unset($stale[$cid][$j], $linked[$old]); $e['_keep_base'] = 1; break; }
            if (!$e && $has_name) foreach ($cands as $x) if (($p['serial'] === '' || trim((string)$x['serial']) === '') && $p['name'] !== '' && collector_key($x['name']) === collector_key($p['name'])) { $e = $x; $how_link = '이름'; break; }
            if (!$e && $p['serial'] !== '') { // 같은 시리얼이 다른 고객에 있으면 새로 만들지 않음 (수집기가 다른 고객 이름으로 올렸을 수 있음)
                foreach (all("SELECT e.id, e.name, e.serial, e.pms_eq_id, c.name cname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id WHERE e.customer_id<>? AND e.disposed_at IS NULL AND e.serial<>''", [$cid]) as $x)
                    if (pms_serial_match($x['serial'], $p['serial'])) { $plan['conflict'][] = ['pid' => $pid, 'name' => $label, 'why' => "같은 시리얼(" . $p['serial'] . ")이 다른 고객 '{$x['cname']}'의 '{$x['name']}' 장비에 있습니다. MRS 에서 고객을 바로잡은 뒤 다시 동기화하세요.", 'equipment_id' => (int)$x['id']]; continue 2; }
            }
            if (!$e) { // 새로 등록
                $d = ['customer_id' => $cid, 'name' => pms_new_name($p, $cid), 'vendor' => mb_substr($p['vendor'], 0, 50), 'model' => mb_substr($p['model'], 0, 100), 'serial' => mb_substr($p['serial'], 0, 200),
                    'os_version' => mb_substr($p['os'], 0, 100), 'location' => mb_substr($p['location'], 0, 200), 'installed_at' => $p['installed'] !== '' && $p['installed'] <= today() ? $p['installed'] : null,
                    'memo' => $SRC . ($p['maint'] ? ' 유지보수 대상장비' : ' 워런티 장비') . '에서 가져옴', 'is_active' => 1, 'equip_class' => $p['maint'] ? 'maint' : 'warranty', 'pms_eq_id' => $pid,
                    'pms_maint' => $p['maint'] ? 1 : 0, 'warranty_on' => $p['warranty'] ? 1 : 0, 'warranty_end' => $p['w_end'] ?: null, 'bc_on' => $p['bc'] ? 1 : 0, 'bc_info' => $p['bc'] ? je($p['bc']) : null, 'pms_base' => je(pms_base_of($p)), 'pms_synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    'site_id' => $p['site'] !== '' ? pms_site_id($cid, $src['name'], $p['site'], $dry, $plan) : null];
                $plan['new'][] = ['pid' => $pid, 'name' => $d['name'], 'customer' => $src['name'], 'serial' => $p['serial'], 'maint' => $p['maint'], 'warranty' => $p['warranty'], 'w_end' => $p['w_end'], 'bc' => (bool)$p['bc']];
                if (!$dry) { $id = ins('mrs_equipment', $d); audit_eq('equipment.create', $id, $d['name'], 'PMS 동기화' . ($who ? " ($who)" : '')); }
                continue;
            }
            $plan['link'][] = ['pid' => $pid, 'id' => (int)$e['id'], 'name' => $e['name'], 'by' => $how_link, 'customer' => $src['name']];
            if (empty($e['_keep_base'])) $e['pms_base'] = ''; // 처음 잇는 장비: PMS 값이 모두 '바뀐 것'으로 보고 PMS 값을 씀 (PMS 가 주). 번호만 바뀐 장비는 지난 값 그대로 (MRS 에서 고친 값 유지)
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
        // 워런티·백계약 표시 (원본 값 그대로). 유지보수 대상이면 구분 고정, 워런티로만 들어온 장비는 엔지니어가 고른 구분 그대로
        $wo = $p['warranty'] ? 1 : 0; $bo = $p['bc'] ? 1 : 0; $bj = $p['bc'] ? je($p['bc']) : null; $po = $p['maint'] ? 1 : 0;
        if ((int)($e['warranty_on'] ?? 0) !== $wo || (string)($e['warranty_end'] ?? '') !== (string)$p['w_end']) { $d['warranty_on'] = $wo; $d['warranty_end'] = $p['w_end'] ?: null; $chg[] = ['field' => 'warranty', 'from' => !empty($e['warranty_on']) ? '워런티 ' . ($e['warranty_end'] ?? '') : '아님', 'to' => $wo ? '워런티 ~' . $p['w_end'] : '아님', 'edited' => false]; }
        if ((int)($e['bc_on'] ?? 0) !== $bo || (string)($e['bc_info'] ?? '') !== (string)$bj) { $d['bc_on'] = $bo; $d['bc_info'] = $bj; $chg[] = ['field' => 'bc', 'from' => !empty($e['bc_on']) ? '백계약 중' : '없음', 'to' => $bo ? '백계약 중' . ($p['bc']['end'] ? ' ~' . $p['bc']['end'] : '') : '없음', 'edited' => false]; }
        if ((int)($e['pms_maint'] ?? 0) !== $po) $d['pms_maint'] = $po;
        if ($po && $e['equip_class'] !== 'maint' && empty($e['pms_gone_at'])) { $d['equip_class'] = 'maint'; $chg[] = ['field' => 'class', 'from' => EQ_CLASSES[eq_class($e['equip_class'])], 'to' => EQ_CLASSES['maint'], 'edited' => false]; }
        $back = !empty($e['pms_gone_at']);
        if ($back) { $d['pms_gone_at'] = null; if ($po) $d['equip_class'] = 'maint'; if (strpos((string)$e['maint_off_reason'], PMS_GONE_TAIL) !== false) { $d['maint_off_at'] = null; $d['maint_off_reason'] = null; } $plan['back'][] = ['id' => (int)$e['id'], 'name' => $e['name']]; }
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
        $rp = $rows[$pid] ?? null;
        $why = "$SRC " . PMS_GONE_TAIL . ' (' . today() . ' 동기화' . ($rp ? ($rp['end'] !== '' && $rp['end'] < today() ? ', 종료일 ' . $rp['end'] : (($rp['w_end'] ?? '') !== '' && $rp['w_end'] < today() ? ', 워런티 종료 ' . $rp['w_end'] : ', 대상 아님')) : ", $SRC 에 없음") . ')';
        $plan['gone'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'why' => $why];
        if (!$dry) { $d = ['pms_gone_at' => now(), 'updated_at' => now(), 'pms_maint' => 0, 'warranty_on' => 0, 'bc_on' => 0]; if (!$e['maint_off_at']) $d += ['maint_off_at' => now(), 'maint_off_reason' => mb_substr($why, 0, 500)];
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
        'selected' => $sel, 'last' => jd((string)get_setting('pms_eq_last', ''), null),
        'cms' => ['ok' => cms_eq_ok(), 'value' => CMS_SRC, 'warranty' => has_table('cms_warranty'), 'backs' => has_table('cms_backs'), 'pms_bc' => has_table('pms_bcontract')], 'src' => pms_src_label($m)]);
});
route('PUT', 'pms-eq/setup', function () use ($in) {
    $me = need('settings.manage'); $t = trim((string)($in['table'] ?? ''));
    if ($t === CMS_SRC) { // CMS 고객장비운용현황: 칸은 MRS 가 알아서 읽음
        if (!cms_eq_ok()) fail('이 DB 에 CMS 유지보수 장비 표(cms_mnt_equip · cms_mnt_contracts)가 없습니다. CMS 가 같은 DB 를 쓰는지 확인해 주세요.');
        $m = ['table' => CMS_SRC, 'cols' => [], 'auto' => !empty($in['auto']) ? 1 : 0, 'v' => 3];
        set_setting('pms_eq_map', je($m), false, $me['id']); audit('settings.update', '', '장비 동기화 원본: CMS 고객장비운용현황');
        out(['ok' => true, 'map' => $m, 'ready' => (bool)pms_eq_ready($m)]); }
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
    out(['ready' => (bool)pms_eq_ready($m), 'table' => $m['table'], 'src' => pms_src_label($m), 'auto' => (bool)$m['auto'], 'last' => jd((string)get_setting('pms_eq_last', ''), null),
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
