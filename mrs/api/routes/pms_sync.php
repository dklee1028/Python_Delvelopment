<?php
/* MRS API 길(route): CMS 고객장비운용현황 → MRS 장비 동기화 (2026-12-16 PMS 로 시작, 2026-12-19 MRS 2.1.0 에서 CMS 로 바꿈)
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다.

   사용자 지시 2026-12-19: "PMS랑 연동하던 유지보수 대상장비와 백계약현황은 CMS의 고객장비운용현황이랑 연동하여 워런티 장비+유지보수대상장비 및 배계약현황등의
   데이타를 연동", "무조건 대상이 아니라 선택가능하게 해주고 우런티 일경우 항시 표시 해주고 백계약 대상장비이면 이것도 백계약중인 장비 임을 표시",
   "기존쓰레기가 남는 것이없도로 없애주기 바란다" → 예전 PMS 장비 표 연동(표·칸 고르기, PMS [MRS 연동] 줄 잇기, PMS 사이트로 센터 만들기)은 모두 뺌.
   2026-12-16 지시(그대로 유지): 수집기와 충돌 없이, 가져온 뒤에도 수정·삭제·추가 가능, 원본이 주 데이터, 대상 밖은 자체 지원·퍼콜·기타 장비.

   규칙:
   - CMS 표는 읽기만 합니다. MRS 쪽은 mrs_equipment 의 pms_ 칸(이름은 예전 그대로: pms_eq_id = CMS 장비 번호)과 mrs_pms_eq_skip 표를 씀.
   - 맞추는 순서: ① 이미 이어진 장비 ② 같은 고객의 같은 S/N ③ 원본 번호가 바뀐 장비(예전 PMS 번호·CMS 계약 갱신): 같은 고객·같은 S/N, MRS S/N 이 비었으면 같은 모델이 꼭 하나 ④ 새로 등록.
     같은 S/N 이 다른 고객에 있으면 새로 만들지 않고 '확인 필요'.
   - CMS 가 주: S/N·모델·제조사·설치 위치·설치일은 CMS 값이 바뀌었을 때만 덮어씀. 시스템명은 MRS 것(수집기·엔지니어). OS 는 MRS 가 비었을 때만.
   - 유지보수 대상장비는 구분 고정. 워런티로만 들어온 장비는 '워런티 장비'(점검 대상 아님, 엔지니어가 바꿀 수 있음). 워런티·백계약 중 표시는 늘 CMS 값.
   - MRS 에서 지운 CMS 장비는 다시 가져오지 않음(mrs_pms_eq_skip) → 동기화 창에서 [다시 가져오기].
   - CMS 대상에서 빠지면 지우지 않고 '유지보수 중단'. 다시 대상이 되면 그 중단만 자동으로 풀림.
   - 예전 PMS 연동 찌꺼기: CMS 와 이어지지 않은 예전 PMS 번호 장비는 [동기화 실행](사람이 누를 때만, 자동 동기화는 안 함) 때 정리:
     로그·보고서·작업 기록이 하나도 없으면 지움, 있으면 남기고 PMS 연결만 떼고 유지보수 중단. 미리 보기에 먼저 보여 줌. */
if (!function_exists('route')) { http_response_code(404); exit; }

const PMS_EQ_OWNED = ['serial' => 200, 'model' => 100, 'vendor' => 50, 'location' => 200, 'installed' => 10]; // CMS 가 주인 칸 (MRS 칸 크기). 시스템명은 MRS 것
const PMS_EQ_COL = ['serial' => 'serial', 'model' => 'model', 'vendor' => 'vendor', 'location' => 'location', 'installed' => 'installed_at'];
const PMS_GONE_TAIL = '유지보수 대상에서 빠짐'; // 'CMS 유지보수 대상에서 빠짐 (…)'. 예전 'PMS 유지보수 대상에서 빠짐' 도 이 말이 들어 있어 되살릴 때 같이 풂
const PMS_OLD_REASON = 'CMS 에 없는 예전 PMS 연동 장비';
/* ===== CMS 고객장비운용현황 (2.1.0) =====
   CMS(DATANEX 계약관리시스템 1.26.x, 같은 DB) 의 [유지보수 › 고객 장비 운용 현황] = 워런티 장비(cms_warranty) + 유지보수 대상 장비(cms_mnt_equip) 를 그대로 읽음 (CMS 표는 바꾸지 않음).
   - 유지보수 대상: cms_mnt_equip + 계약(cms_mnt_contracts). 해지·종료일 지난 계약은 대상 아님, 시작 전 계약은 대상 (갱신 계약). 갱신되어 다음 계약이 있는 예전 계약 줄은 뺌 (CMS 화면과 같음). 기타 매출(category=other) 계약은 뺌.
   - 워런티 장비: 유지보수로 넘어가지 않은 cms_warranty (state=active, 만료일이 오늘 이후). 유지보수 장비라도 워런티 만료일(장비 w_end → 워런티 줄)이 오늘 이후면 워런티 표시.
   - 백계약: 장비에 연결된 CMS 백계약(cms_backs, 종료일 오늘 이후). 없고 진행 형태가 '자체'가 아니면 PMS 백계약(pms_bcontract, 시리얼 같음·사용·종료일 오늘 이후) — CMS 화면의 'PMS 백계약 있음'과 같은 규칙.
   - 고객 = CMS 거래처 (2.1.2, 사용자 2026-12-19 "CMS동기화 기준값은 고객을 중심으로 관리 되어야 한다 장비기준이 아니다", 카드 답 "거래처 = 고객, 사이트 = 센터"):
     계약의 사이트 거래처(site_partner_id, 없으면 사이트 이름과 같은 거래처), 워런티는 사이트 이름과 같은 거래처. 장비가 없어도 계약·워런티가 살아 있으면 MRS 고객으로.
     MRS 고객과는 mrs_customer.cms_partner_id 로 이어 둠 (처음 한 번만 PMS 고객 번호 → 같은 이름 → 새로 만들기). 거래처를 못 찾은 줄만 예전처럼 PMS 고객 번호·이름으로.
   - 센터 = 계약의 설치 사이트 이름(site_name)이 거래처 이름과 다를 때 그 이름의 MRS 센터(mrs_site, cms_site 칸으로 이어 둠). 같으면 고객 자체라 센터 미지정.
   - 장비 번호: 워런티에서 넘어온 장비는 'w워런티번호'(워런티 → 유지보수로 넘어가도 같은 장비), 나머지는 'm장비줄번호'.
   - CMS 장비명은 새 장비 이름으로만 씀 (수집기·엔지니어가 넣은 시스템명을 덮어쓰지 않음). */
const CMS_SRC = '@cms';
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
    $base = function ($pid, $r) { return ['pid' => $pid, 'name' => trim((string)$r['equip_name']), 'serial' => implode(', ', pms_serial_parts($r['serial_no'] ?? '')) ?: trim((string)$r['serial_no']),
        'model' => trim((string)$r['model']), 'vendor' => trim((string)$r['maker']), 'os' => '', 'location' => trim((string)$r['location']), 'kind' => '', 'cpid' => 0, 'site' => '']; };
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
        $d['cpid'] = cms_site_partner($r['spid'] ?? null, $r['site_name']); $d['site'] = cms_center_name($d['cpid'], $r['site_name']);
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
            $d['cpid'] = cms_site_partner(null, $r['site_name']); $d['site'] = ''; // 워런티는 사이트 이름 = 고객 (같은 이름 거래처, 없으면 사이트 이름 자체)
            $d['start'] = ''; $d['end'] = ''; $d['installed'] = pms_date($r['delivery_date'] ?? '');
            $d['w_start'] = pms_date($r['w_start'] ?? ''); $d['w_end'] = pms_date($r['w_end'] ?? '');
            $d['maint'] = false; $d['warranty'] = (string)($r['state'] ?? 'active') === 'active' && $d['w_end'] !== '' && $d['w_end'] >= $today;
            $d['bc'] = null; $d['kind'] = mb_substr((string)($r['w_no'] ?? ''), 0, 40); $d['target'] = $d['warranty'];
            $o[$pid] = $d;
        }
    }
    return $o;
}
function pms_src_label() { return 'CMS'; } // 화면·메모 문구의 원본 이름
const CMS_END_NOTE = 'CMS 계약·워런티가 모두 끝남';
/* CMS 거래처 (지운 것 빼고): [번호 => 줄], [이름 열쇠 => [번호…]] (같은 이름이 여럿이면 CMS 와 같이 사용 중 먼저·번호 작은 것 먼저) */
function cms_partner_index() {
    static $x = null; if ($x !== null) return $x;
    $PT = []; $by = [];
    if (has_table('cms_partners')) { $pc = table_columns('cms_partners'); foreach (all('SELECT * FROM cms_partners' . (in_array('deleted_at', $pc, true) ? ' WHERE deleted_at IS NULL' : '') . ' ORDER BY ' . (in_array('is_active', $pc, true) ? 'is_active DESC, ' : '') . 'id') as $r) { $r['pms_customer_id'] = (string)($r['pms_customer_id'] ?? ''); $PT[(int)$r['id']] = $r; $by[collector_key($r['company_name'])][] = (int)$r['id']; } }
    return $x = [$PT, $by];
}
/* 거래처가 없는 CMS 사이트 (2.1.3): CMS 고객장비운용현황은 사이트 이름으로 고객을 묶으므로, 거래처 표에 없는 사이트(PMS 에 없는 고객)는 사이트 이름 자체를 고객으로 봄. 번호 = 's:' + 이름 열쇠 */
function cms_virtual($k, $name = null) { static $v = []; if ($name !== null && !isset($v[$k])) $v[$k] = ['id' => $k, 'company_name' => mb_substr(trim($name), 0, 200), 'pms_customer_id' => '', 'address' => '', 'contact_name' => '', 'virtual' => true]; return $v[$k] ?? null; }
function cms_pt($cpid) { if (!$cpid) return null; if (is_string($cpid) && strpos($cpid, 's:') === 0) return cms_virtual($cpid); return cms_partner_index()[0][(int)$cpid] ?? null; }
/* 계약의 사이트 고객: site_partner_id → 사이트 이름과 같은 거래처 (CMS mnt_partner_id 와 같은 규칙: 공백 무시, 여럿이면 사용 중·번호 작은 것) → 없으면 사이트 이름 자체 */
function cms_site_partner($spid, $site) {
    [$PT, $by] = cms_partner_index(); if ($spid && isset($PT[(int)$spid])) return (int)$spid;
    $site = trim((string)$site); if ($site === '') return 0; $k = collector_key($site);
    if (!empty($by[$k])) return $by[$k][0];
    $id = 's:' . $k; cms_virtual($id, $site); return $id;
}
/* 센터 이름: 설치 사이트 이름이 거래처 이름과 다를 때만 (같으면 고객 자체) */
function cms_center_name($cpid, $site) { $site = mb_substr(trim((string)$site), 0, 100); $p = cms_pt($cpid); return $p && $site !== '' && collector_key($site) !== collector_key($p['company_name']) ? $site : ''; }
/* 이 CMS 고객과 이어진 MRS 고객 번호 (거래처 = cms_partner_id, 거래처 없는 사이트 = cms_site_key) */
function cms_linked_customer($cpid) { $p = cms_pt($cpid); if (!$p) return 0; return (int)(!empty($p['virtual']) ? val("SELECT id FROM mrs_customer WHERE cms_site_key=? ORDER BY id LIMIT 1", [$cpid]) : val("SELECT id FROM mrs_customer WHERE cms_partner_id=? ORDER BY id LIMIT 1", [(int)$cpid])); }
/* CMS 고객(거래처)별 살아 있는지·센터 목록: 갱신된 옛 계약·기타 매출·지운 계약은 뺌. 장비 줄이 없어도 계약·워런티가 살아 있으면 고객 */
function cms_customers($rows) {
    $today = today(); $o = [];
    $add = function ($cpid, $live, $center) use (&$o) { if (!$cpid || !($p = cms_pt($cpid))) return; $o[$cpid] = $o[$cpid] ?? ['p' => $p, 'live' => false, 'sites' => [], 'end' => '']; $o[$cpid]['live'] = $o[$cpid]['live'] || $live; if ($center !== '') $o[$cpid]['sites'][$center] = ($o[$cpid]['sites'][$center] ?? false) || $live; };
    $mc = table_columns('cms_mnt_contracts'); $renew = in_array('renewed_to', $mc, true);
    $q = 'SELECT m.site_name, m.state, m.end_date' . (in_array('site_partner_id', $mc, true) ? ', m.site_partner_id' : ', NULL AS site_partner_id') . (in_array('category', $mc, true) ? ', m.category' : ", '' AS category")
        . ' FROM cms_mnt_contracts m' . ($renew ? ' LEFT JOIN cms_mnt_contracts nx ON nx.id=m.renewed_to AND nx.deleted_at IS NULL' : '') . ' WHERE m.deleted_at IS NULL' . ($renew ? ' AND nx.id IS NULL' : '');
    foreach (all($q) as $r) { if ((string)$r['category'] === 'other') continue; $cp = cms_site_partner($r['site_partner_id'], $r['site_name']); $end = pms_date($r['end_date']);
        $add($cp, (string)$r['state'] !== 'terminated' && ($end === '' || $end >= $today), cms_center_name($cp, $r['site_name']));
        if ($cp && $end > $o[$cp]['end']) $o[$cp]['end'] = $end; }
    foreach ($rows as $p) { if ($p['target']) $add($p['cpid'], true, $p['site']); elseif ($p['cpid']) { $add($p['cpid'], false, ''); $e = max($p['end'] ?? '', $p['w_end'] ?? ''); if ($e > $o[$p['cpid']]['end']) $o[$p['cpid']]['end'] = $e; } } // 워런티 장비 (유지보수 계약 없이)
    return $o;
}
/* CMS 고객 → MRS 고객
   거래처: 이어 둔 고객(cms_partner_id) → PMS 고객 번호로 이어진 고객 → 같은 이름 고객 → 새로 만들기 (PMS 고객이면 PMS 담당자도 가져옴)
   거래처가 없는 사이트(2.1.3): 이어 둔 고객(cms_site_key) → 같은 이름 PMS 고객과 이어진 고객 → 같은 이름 고객 → 새로 만들기 */
function cms_mrs_customer($cp, $by, $dry, &$plan) {
    $id = $cp['id']; $nm = trim((string)$cp['company_name']); $virt = !empty($cp['virtual']);
    if ($x = cms_linked_customer($id)) return $x;
    $col = $virt ? 'cms_site_key' : 'cms_partner_id'; $kind = $virt ? 'CMS 사이트' : 'CMS 거래처';
    $link = function ($c, $how) use ($id, $nm, $dry, &$plan, $col, $kind, $virt) { $plan['cust_link'][] = ['id' => (int)$c['id'], 'name' => $c['name'], 'cms' => $nm, 'by' => $how . ($virt ? ' · CMS 거래처 표에 없는 사이트' : '')];
        if (!$dry) { upd('mrs_customer', [$col => $id, 'updated_at' => now()] + ($virt ? [] : ['cms_site_key' => null]), $c['id']); audit('customer.link', $c['name'], "CMS 동기화: $kind '$nm' 와 이음 ($how)"); } return (int)$c['id']; };
    $free = "(cms_partner_id IS NULL OR cms_partner_id=0)" . ($virt ? " AND (cms_site_key IS NULL OR cms_site_key='')" : '');
    $pms = $cp['pms_customer_id'];
    if ($virt && $pms === '') { $h = $by['name'][collector_key($nm)] ?? []; if (count($h) === 1) $pms = (string)$h[0]['id']; } // 거래처가 없어도 PMS 에 같은 이름 고객이 꼭 하나 있으면 그 고객
    if ($pms !== '' && ($c = one("SELECT id, name FROM mrs_customer WHERE legacy_customer_id=? AND $free", [$pms]))) return $link($c, 'PMS 고객 번호');
    $k = collector_key($nm); $h = array_values(array_filter(all("SELECT id, name FROM mrs_customer WHERE $free"), function ($x) use ($k) { return collector_key($x['name']) === $k; }));
    if (count($h) === 1) return $link($h[0], '같은 이름');
    $plan['cust_new'][] = ['name' => $nm, 'pms' => $pms, 'from' => $virt ? 'CMS 사이트 이름 (거래처 표에 없음)' : 'CMS 거래처'];
    if ($dry) return -1 - count($plan['cust_new']);
    $src = $pms !== '' ? ($by['id'][$pms] ?? null) : null;
    if ($src && !one("SELECT id FROM mrs_customer WHERE legacy_customer_id=?", [$src['id']])) $cid = legacy_link_create($src, 'CMS 고객 동기화로 등록 (' . substr(now(), 0, 16) . ')');
    else { $src = null; $cid = (int)ins('mrs_customer', ['name' => mb_substr($nm, 0, 200), 'address' => mb_substr((string)($cp['address'] ?? ''), 0, 500), 'site' => '', 'memo' => 'CMS 고객 동기화로 등록 (' . substr(now(), 0, 16) . ')' . ($virt ? ' · CMS 거래처 표에 없는 사이트 이름으로' : ''), 'created_at' => now(), 'updated_at' => now()]);
        if (trim((string)($cp['contact_name'] ?? '')) !== '') ins('mrs_customer_contact', ['customer_id' => $cid, 'name' => mb_substr($cp['contact_name'], 0, 100), 'phone' => mb_substr((string)($cp['contact_phone'] ?? ''), 0, 50), 'email' => mb_substr((string)($cp['contact_email'] ?? ''), 0, 200), 'department' => '', 'position' => '', 'receive_reports' => !empty($cp['contact_email']) ? 1 : 0, 'is_primary' => 1, 'created_at' => now(), 'updated_at' => now()]); }
    upd('mrs_customer', [$col => $id], $cid); audit('customer.create', $nm, 'CMS 고객 동기화로 등록' . ($src ? ' · PMS 고객과 이음' : '') . ($virt ? ' (CMS 거래처 표에 없는 사이트)' : ''));
    return (int)$cid;
}
/* CMS 설치 사이트 → 그 고객의 MRS 센터(mrs_site). 이어 둔 센터(cms_site) → 같은 이름 센터 → 새로 만들기 */
function cms_center($cid, $cname, $name, $dry, &$plan) {
    if ($name === '') return null;
    if ($cid > 0 && ($id = val("SELECT id FROM mrs_site WHERE customer_id=? AND (cms_site=? OR name=?) ORDER BY CASE WHEN cms_site=? THEN 0 ELSE 1 END, id LIMIT 1", [$cid, $name, $name, $name]))) {
        if (!$dry && !val("SELECT cms_site FROM mrs_site WHERE id=?", [$id])) upd('mrs_site', ['cms_site' => $name], $id);
        return (int)$id; }
    $k = $cid . '|' . $name; if (!isset($plan['_site'][$k])) { $plan['_site'][$k] = 1; $plan['site_new'][] = ['customer' => $cname, 'name' => $name]; }
    if ($dry || $cid <= 0) return null;
    $id = ins('mrs_site', ['customer_id' => $cid, 'name' => $name, 'note' => 'CMS 설치 사이트에서 가져옴', 'cms_site' => $name, 'created_at' => now(), 'updated_at' => now()]);
    audit('site.add', $cname, $name . ' (CMS 고객 동기화)');
    return (int)$id;
}
function pms_eq_map() {
    $m = jd((string)get_setting('pms_eq_map', ''), []); if (!is_array($m)) $m = [];
    $m += ['table' => '', 'auto' => 1];
    if ($m['table'] !== CMS_SRC) $m['table'] = ''; // 예전 PMS 장비 표 설정은 쓰지 않음 (v47 에서 CMS 로 옮김)
    return $m;
}
/* 설정이 켜져 있고 CMS 표가 있으면 true */
function pms_eq_ready($m = null) { $m = $m ?: pms_eq_map(); return $m['table'] === CMS_SRC && cms_eq_ok(); }
function pms_date($v) { $v = trim((string)$v); if ($v === '') return ''; if (preg_match('/^(\d{4})[-.\/]?(\d{1,2})[-.\/]?(\d{1,2})/', $v, $m)) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]); return ''; }
function pms_serial_parts($s) { return array_values(array_filter(array_map(function ($x) { return strtoupper(trim($x)); }, preg_split('/[\s,;\/|]+/', (string)$s)), function ($x) { return strlen($x) >= 4; })); }
function pms_serial_match($a, $b) { $pa = pms_serial_parts($a); $pb = pms_serial_parts($b); return $pa && $pb && array_intersect($pa, $pb); }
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
        if (!$dry) { upd('mrs_customer', ['legacy_customer_id' => $src['id'], 'updated_at' => now()], $x['id']); audit('customer.link', $x['name'], 'CMS 장비 동기화: 같은 이름의 PMS 고객과 이음'); }
        return (int)$x['id']; }
    $plan['cust_new'][] = ['name' => $src['name']];
    if ($dry) return -1 - count($plan['cust_new']); // 미리 보기: 아직 없는 고객 (음수 번호)
    $cid = legacy_link_create($src, 'CMS 장비 동기화로 등록 (' . substr(now(), 0, 16) . ')'); audit('customer.create', $src['name'], 'CMS 장비 동기화로 등록 · 기존 고객 DB와 이음');
    return $cid;
}
function pms_base($e) { $b = jd((string)($e['pms_base'] ?? ''), []); return is_array($b) ? $b : []; }
/* 동기화 본체. $only_cid 를 주면 그 고객(이 PMS 고객 번호와 이어져 있을 때)만. $dry = 미리 보기 (아무것도 바꾸지 않음).
   $clean = 예전 PMS 연동 찌꺼기 정리 (사람이 [동기화 실행]을 눌렀을 때만. 미리 보기에는 늘 목록을 보여 줌) */
function pms_old_key($k) { return !preg_match('/^[wm]\d+$/', (string)$k); } // CMS 번호(w12·m34)가 아니면 예전 PMS 장비 번호
function pms_eq_sync($dry = false, $only_cid = 0, $who = '', $clean = false) {
    $m = pms_eq_map(); if (!pms_eq_ready($m)) fail('장비 동기화 설정이 끝나지 않았습니다. [설정 › 장비 동기화 (CMS 고객장비운용현황)]에서 켜 주세요. 이 DB 에 CMS 표(cms_mnt_equip · cms_mnt_contracts)가 있어야 합니다.');
    $rows = cms_eq_rows(); $by = pms_cust_index(); // 기존 고객 DB(PMS 고객 표)는 거래처를 못 찾은 줄·PMS 담당자 가져오기에만 씀
    $plan = ['new' => [], 'link' => [], 'update' => [], 'gone' => [], 'back' => [], 'conflict' => [], 'skipped' => [], 'cleanup' => [], 'same' => 0, 'not_target' => 0, 'cust_new' => [], 'cust_link' => [], 'cust_end' => [], 'cust_back' => [], 'site_new' => [], 'no_customer' => [], 'cust_skip' => []];
    $cdry = $dry || $only_cid; // 고객 한 곳만 동기화할 때는 다른 고객·센터를 만들지 않음
    // ① 고객(CMS 거래처) → MRS 고객, 설치 사이트 → 센터. 장비가 없어도 계약·워런티가 살아 있으면
    $cps = cms_customers($rows); $cmap = [];
    foreach ($cps as $cpid => $c) {
        $x = cms_linked_customer($cpid);
        if (!$c['live'] && !$x) { if (!$only_cid) $plan['cust_skip'][] = ['name' => $c['p']['company_name'], 'why' => 'CMS 계약·워런티가 모두 끝남' . ($c['end'] ? ' (마지막 종료일 ' . $c['end'] . ')' : '') . ' → MRS 고객으로 만들지 않음', 'virtual' => !empty($c['p']['virtual'])]; continue; } // 끝난 고객을 새로 만들지 않음 (미리 보기에 이유를 보여 줌)
        if ($only_cid) { // 고객 한 곳만: 그 고객과 이어지는 거래처만 (다른 고객은 만들거나 잇지 않음)
            $id = $x; if (!$x) { $t = []; $id = cms_mrs_customer($c['p'], $by, true, $t); if ($id === (int)$only_cid) cms_mrs_customer($c['p'], $by, $dry, $plan); }
            $cmap[$cpid] = $id; if ($id !== (int)$only_cid) continue; }
        else $cmap[$cpid] = $x ?: cms_mrs_customer($c['p'], $by, $dry, $plan);
        if ($c['live']) foreach ($c['sites'] as $sn => $lv) if ($lv) cms_center($cmap[$cpid], $c['p']['company_name'], $sn, $dry, $plan);
    }
    $skip = []; foreach (all("SELECT pms_eq_id FROM mrs_pms_eq_skip") as $s) $skip[(string)$s['pms_eq_id']] = 1;
    $linked = []; foreach (all("SELECT * FROM mrs_equipment WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>''") as $e) $linked[(string)$e['pms_eq_id']] = $e;
    // 원본 번호가 바뀐 장비 (예전 PMS 번호 → CMS 번호, CMS 계약 갱신으로 장비 줄이 새로 생김): 지금 CMS 에 없는 번호로 이어진 장비는 같은 고객의 같은 장비면 새 번호로 다시 이음
    $present = []; foreach ($rows as $k => $x) if ($x['target']) $present[(string)$k] = 1;
    $stale = []; foreach ($linked as $k => $e) if (!isset($present[(string)$k]) && !$e['disposed_at']) $stale[(int)$e['customer_id']][] = (string)$k;
    $SRC = pms_src_label();
    $seen = [];
    foreach ($rows as $pid => $p) {
        $pid = (string)$pid; // 배열 키가 숫자면 PHP 가 정수로 바꿈 → 번호는 늘 글자로
        if ($p['cpid']) { $cid = $cmap[$p['cpid']] ?? 0; $cname = $cps[$p['cpid']]['p']['company_name'] ?? ''; }
        else { $src = pms_cust_src($p, $by); $cid = $src ? pms_mrs_customer($src, $cdry, $plan) : 0; $cname = $src ? $src['name'] : ''; } // 거래처를 못 찾은 줄: 예전처럼 PMS 고객 번호·이름으로
        if ($only_cid && $cid !== (int)$only_cid) continue;
        $label = $p['name'] !== '' ? $p['name'] : (trim($p['model'] . ($p['serial'] !== '' ? ' (' . $p['serial'] . ')' : '')) ?: "$SRC #$pid");
        if (!$p['target']) { $plan['not_target']++; continue; }
        $seen[$pid] = 1;
        if (isset($skip[$pid]) && !isset($linked[$pid])) { $plan['skipped'][] = ['pid' => $pid, 'name' => $label]; continue; }
        if (!$cid) { $plan['no_customer'][] = ['pid' => $pid, 'name' => $label, 'customer' => $p['pcust'] !== '' ? $p['pcust'] : $p['pcust_name'], 'why' => $p['pcust_name'] === '' ? 'CMS 계약·워런티에 설치 사이트 이름이 비어 있음' : ($only_cid ? '이 고객이 아님' : 'MRS 고객을 찾거나 만들지 못함')]; continue; }
        $e = $linked[$pid] ?? null; $how_link = '';
        if (!$e) {
            $cands = $cid > 0 ? all("SELECT * FROM mrs_equipment WHERE customer_id=? AND (pms_eq_id IS NULL OR pms_eq_id='') AND disposed_at IS NULL ORDER BY id", [$cid]) : [];
            if ($p['serial'] !== '') foreach ($cands as $x) if (pms_serial_match($x['serial'], $p['serial'])) { $e = $x; $how_link = '시리얼'; break; }
            if (!$e && $cid > 0) { // 번호만 바뀐 장비: 같은 시리얼, 또는 MRS 시리얼이 비었으면 같은 모델이 꼭 하나
                $old = null;
                if ($p['serial'] !== '') foreach ($stale[$cid] ?? [] as $o) if (isset($linked[$o]) && pms_serial_match($linked[$o]['serial'], $p['serial'])) { $old = $o; break; }
                if ($old === null && $p['model'] !== '') { $h = array_values(array_filter($stale[$cid] ?? [], function ($o) use ($linked, $p) { return isset($linked[$o]) && trim((string)$linked[$o]['serial']) === '' && collector_key($linked[$o]['model']) === collector_key($p['model']); })); if (count($h) === 1) $old = $h[0]; }
                if ($old !== null) { $e = $linked[$old]; $how_link = ($p['serial'] !== '' && pms_serial_match($e['serial'], $p['serial']) ? '시리얼' : '모델') . " (원본 번호 $old → $pid)"; $stale[$cid] = array_values(array_diff($stale[$cid], [$old])); unset($linked[$old]); $e['_keep_base'] = 1; $e['_old'] = $old; }
            }
            if (!$e && $p['serial'] !== '') { // 같은 시리얼이 다른 고객에 있으면 새로 만들지 않음 (수집기가 다른 고객 이름으로 올렸을 수 있음)
                foreach (all("SELECT e.id, e.name, e.serial, e.pms_eq_id, c.name cname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id WHERE e.customer_id<>? AND e.disposed_at IS NULL AND e.serial<>''", [$cid]) as $x)
                    if (pms_serial_match($x['serial'], $p['serial'])) { $plan['conflict'][] = ['pid' => $pid, 'name' => $label, 'why' => "같은 시리얼(" . $p['serial'] . ")이 다른 고객 '{$x['cname']}'의 '{$x['name']}' 장비에 있습니다. MRS 에서 고객을 바로잡은 뒤 다시 동기화하세요.", 'equipment_id' => (int)$x['id']]; continue 2; }
            }
            if (!$e) { // 새로 등록
                $d = ['customer_id' => $cid, 'name' => pms_new_name($p, $cid), 'vendor' => mb_substr($p['vendor'], 0, 50), 'model' => mb_substr($p['model'], 0, 100), 'serial' => mb_substr($p['serial'], 0, 200),
                    'os_version' => mb_substr($p['os'], 0, 100), 'location' => mb_substr($p['location'], 0, 200), 'installed_at' => $p['installed'] !== '' && $p['installed'] <= today() ? $p['installed'] : null,
                    'memo' => $SRC . ($p['maint'] ? ' 유지보수 대상장비' : ' 워런티 장비') . '에서 가져옴', 'is_active' => 1, 'equip_class' => $p['maint'] ? 'maint' : 'warranty', 'pms_eq_id' => $pid,
                    'pms_maint' => $p['maint'] ? 1 : 0, 'warranty_on' => $p['warranty'] ? 1 : 0, 'warranty_end' => $p['w_end'] ?: null, 'bc_on' => $p['bc'] ? 1 : 0, 'bc_info' => $p['bc'] ? je($p['bc']) : null, 'pms_base' => je(pms_base_of($p)), 'pms_synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    'site_id' => $p['site'] !== '' ? cms_center($cid, $cname, $p['site'], $dry, $plan) : null];
                $plan['new'][] = ['pid' => $pid, 'name' => $d['name'], 'customer' => $cname, 'site' => $p['site'], 'serial' => $p['serial'], 'maint' => $p['maint'], 'warranty' => $p['warranty'], 'w_end' => $p['w_end'], 'bc' => (bool)$p['bc']];
                if (!$dry) { $id = ins('mrs_equipment', $d); audit_eq('equipment.create', $id, $d['name'], "$SRC 동기화" . ($who ? " ($who)" : '')); }
                continue;
            }
            $plan['link'][] = ['pid' => $pid, 'id' => (int)$e['id'], 'name' => $e['name'], 'by' => $how_link, 'customer' => $cname];
            if (empty($e['_keep_base'])) $e['pms_base'] = ''; // 처음 잇는 장비: CMS 값이 모두 '바뀐 것'으로 보고 CMS 값을 씀 (CMS 가 주). 번호만 바뀐 장비는 지난 값 그대로 (MRS 에서 고친 값 유지)
        }
        // 값 맞추기: CMS 값이 지난번과 달라졌을 때만 덮어씀. 시스템명은 MRS 것 (수집기·엔지니어가 넣은 클러스터 이름 유지)
        $base = pms_base($e); $new = pms_base_of($p); $d = []; $chg = [];
        foreach (PMS_EQ_OWNED as $k => $n) {
            $pv = $new[$k]; if ($pv === '' || (array_key_exists($k, $base) && $base[$k] === $pv)) continue;
            $col = PMS_EQ_COL[$k]; $cur = (string)($e[$col] ?? '');
            if ($k === 'installed' && $pv > today()) continue;
            if ($cur !== $pv) { $d[$col] = $pv; $chg[] = ['field' => $k, 'from' => $cur, 'to' => $pv, 'edited' => array_key_exists($k, $base) && $cur !== $base[$k]]; }
        }
        if (trim((string)$e['os_version']) === '' && $p['os'] !== '') $d['os_version'] = mb_substr($p['os'], 0, 100);
        if (isset($e['_old']) && pms_old_key($e['_old']) && strpos((string)$e['memo'], 'PMS 유지보수 대상장비에서 가져옴') !== false) $d['memo'] = str_replace('PMS 유지보수 대상장비에서 가져옴', 'CMS 유지보수 대상장비 (예전 PMS 연동에서 옮김)', $e['memo']);
        // 센터: CMS 설치 사이트가 바뀌었을 때(또는 MRS 에 센터가 없을 때)만 옮김. 엔지니어가 [센터별 장비 배분]에서 옮긴 것은 CMS 가 그대로면 그대로
        if ($p['site'] !== '' && $cid > 0 && (array_key_exists('site', $base) ? $base['site'] !== $p['site'] : empty($e['site_id']))) {
            $sid = cms_center((int)$e['customer_id'], $cname, $p['site'], $dry, $plan);
            if ((string)$sid !== (string)($e['site_id'] ?? '') && ($sid || $dry)) { $d['site_id'] = $sid; $chg[] = ['field' => 'site', 'from' => (string)val("SELECT name FROM mrs_site WHERE id=?", [(int)$e['site_id']]), 'to' => $p['site'], 'edited' => false]; }
        }
        // 워런티·백계약 표시 (원본 값 그대로). 유지보수 대상이면 구분 고정, 워런티로만 들어온 장비는 엔지니어가 고른 구분 그대로
        $wo = $p['warranty'] ? 1 : 0; $bo = $p['bc'] ? 1 : 0; $bj = $p['bc'] ? je($p['bc']) : null; $po = $p['maint'] ? 1 : 0;
        if ((int)($e['warranty_on'] ?? 0) !== $wo || (string)($e['warranty_end'] ?? '') !== (string)$p['w_end']) { $d['warranty_on'] = $wo; $d['warranty_end'] = $p['w_end'] ?: null; $chg[] = ['field' => 'warranty', 'from' => !empty($e['warranty_on']) ? '워런티 ' . ($e['warranty_end'] ?? '') : '아님', 'to' => $wo ? '워런티 ~' . $p['w_end'] : '아님', 'edited' => false]; }
        if ((int)($e['bc_on'] ?? 0) !== $bo || (string)($e['bc_info'] ?? '') !== (string)$bj) { $d['bc_on'] = $bo; $d['bc_info'] = $bj; $chg[] = ['field' => 'bc', 'from' => !empty($e['bc_on']) ? '백계약 중' : '없음', 'to' => $bo ? '백계약 중' . ($p['bc']['end'] ? ' ~' . $p['bc']['end'] : '') : '없음', 'edited' => false]; }
        if ((int)($e['pms_maint'] ?? 0) !== $po) $d['pms_maint'] = $po;
        if ($po && $e['equip_class'] !== 'maint' && empty($e['pms_gone_at'])) { $d['equip_class'] = 'maint'; $chg[] = ['field' => 'class', 'from' => EQ_CLASSES[eq_class($e['equip_class'])], 'to' => EQ_CLASSES['maint'], 'edited' => false]; }
        $back = !empty($e['pms_gone_at']);
        if ($back) { $d['pms_gone_at'] = null; if ($po) $d['equip_class'] = 'maint'; if (strpos((string)$e['maint_off_reason'], PMS_GONE_TAIL) !== false || strpos((string)$e['maint_off_reason'], PMS_OLD_REASON) !== false) { $d['maint_off_at'] = null; $d['maint_off_reason'] = null; } $plan['back'][] = ['id' => (int)$e['id'], 'name' => $e['name']]; }
        if ($cid > 0 && (int)$e['customer_id'] !== $cid)
            $plan['conflict'][] = ['pid' => $pid, 'name' => $e['name'], 'why' => "$SRC 에서는 고객이 '$cname' 입니다. MRS 에서 장비 고객을 확인해 주세요 (보고서 이력이 있어 자동으로 옮기지 않음).", 'equipment_id' => (int)$e['id']];
        if ($dry) unset($d['site_id']); // 미리 보기: 아직 없는 센터 번호를 적지 않음
        if ($chg) $plan['update'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'changes' => $chg];
        if (!$chg && !$back && !$how_link) $plan['same']++;
        if (!$dry) {
            upd('mrs_equipment', $d + ['pms_eq_id' => $pid, 'pms_base' => je($new), 'pms_synced_at' => now(), 'updated_at' => $d ? now() : ($e['updated_at'] ?: now())], $e['id']);
            if ($how_link) audit_eq('equipment.pms_link', $e['id'], $e['name'], "$SRC 장비 #$pid 와 이음 ($how_link)");
            if ($chg) audit_eq('equipment.update', $e['id'], $d['name'] ?? $e['name'], "$SRC 동기화: " . implode(', ', array_map(function ($c) { return "{$c['field']} {$c['from']} → {$c['to']}"; }, $chg)));
            if ($back) audit_eq('equipment.maint_on', $e['id'], $e['name'], "$SRC 유지보수 대상으로 돌아옴");
        }
    }
    foreach ($linked as $pid => $e) {
        $pid = (string)$pid;
        if (isset($seen[$pid]) || $e['disposed_at']) continue;
        if ($only_cid && (int)$e['customer_id'] !== (int)$only_cid) continue;
        // 예전 PMS 장비 번호로 이어진 채 CMS 와 이어지지 않은 장비 = 예전 연동 찌꺼기
        if (pms_old_key($pid)) {
            if ($only_cid) continue; // 고객별·수집기 동기화에서는 건드리지 않음
            $u = eq_usage((int)$e['id']); $used = array_sum($u) > 0; $made = strpos((string)$e['memo'], 'PMS') !== false && strpos((string)$e['memo'], '가져옴') !== false;
            $act = !$used && $made ? 'delete' : 'unlink';
            $why = $act === 'delete' ? '예전 PMS 연동으로 만들어졌고 로그·보고서·작업 기록이 없음 → 지움'
                : ($used ? '로그 ' . ($u['logs'] + $u['perf']) . ' · 보고서 ' . max($u['reports'], $u['report_logs']) . ' · 작업 기록 ' . ($u['worklogs'] + $u['incidents']) . '건이 있어 남김 → PMS 연결만 떼고 유지보수 중단' : 'MRS 에서 먼저 등록한 장비라 남김 → PMS 연결만 뗌');
            $plan['cleanup'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'serial' => (string)$e['serial'], 'customer' => (string)val("SELECT name FROM mrs_customer WHERE id=?", [$e['customer_id']]), 'old' => $pid, 'act' => $act, 'why' => $why];
            if ($dry || !$clean) continue;
            if ($act === 'delete') {
                q("UPDATE mrs_vendor_case SET equipment_id=NULL WHERE equipment_id=?", [$e['id']]); q("UPDATE mrs_worklog_file SET equipment_id=NULL WHERE equipment_id=?", [$e['id']]);
                q("DELETE FROM mrs_ignore_rule WHERE equipment_id=?", [$e['id']]); q("DELETE FROM mrs_equipment WHERE id=?", [$e['id']]);
                audit_eq('equipment.purge', $e['id'], $e['name'], '예전 PMS 연동 정리: CMS 에 없고 로그·보고서·작업 기록이 없어 지움 (PMS 번호 ' . $pid . ')');
            } else {
                $d = ['pms_eq_id' => null, 'pms_base' => null, 'pms_synced_at' => null, 'pms_gone_at' => null, 'pms_maint' => 0, 'warranty_on' => 0, 'bc_on' => 0, 'bc_info' => null, 'updated_at' => now()];
                if ($used && !$e['maint_off_at']) $d += ['maint_off_at' => now(), 'maint_off_reason' => PMS_OLD_REASON . ' (' . today() . ' 정리)'];
                upd('mrs_equipment', $d, $e['id']); audit_eq('equipment.pms_unlink', $e['id'], $e['name'], '예전 PMS 연동 정리: PMS 번호 ' . $pid . ' 연결 뗌 (' . $why . ')');
            }
            continue;
        }
        // CMS 대상에서 빠진 장비: 지우지 않고 유지보수 중단 (한 번만. 그 뒤 엔지니어가 바꾼 것은 그대로 둠)
        if (!empty($e['pms_gone_at'])) continue;
        $rp = $rows[$pid] ?? null;
        $why = "$SRC " . PMS_GONE_TAIL . ' (' . today() . ' 동기화' . ($rp ? ($rp['end'] !== '' && $rp['end'] < today() ? ', 종료일 ' . $rp['end'] : (($rp['w_end'] ?? '') !== '' && $rp['w_end'] < today() ? ', 워런티 종료 ' . $rp['w_end'] : ', 대상 아님')) : ", $SRC 에 없음") . ')';
        $plan['gone'][] = ['id' => (int)$e['id'], 'name' => $e['name'], 'why' => $why];
        if (!$dry) { $d = ['pms_gone_at' => now(), 'updated_at' => now(), 'pms_maint' => 0, 'warranty_on' => 0, 'bc_on' => 0]; if (!$e['maint_off_at']) $d += ['maint_off_at' => now(), 'maint_off_reason' => mb_substr($why, 0, 500)];
            upd('mrs_equipment', $d, $e['id']); audit_eq('equipment.maint_off', $e['id'], $e['name'], $why); }
    }
    // ③ 계약·워런티가 모두 끝난 CMS 고객: 지우지 않고 '계약 종료' 표시 (사람이 누른 전체 [동기화 실행] 때만). 다시 살아나면 CMS 가 붙인 종료 표시만 풂
    if (!$only_cid) { $lk = []; foreach ($cps as $k => $c) $lk[(string)$k] = $c['live'];
      foreach (all("SELECT id, name, cms_partner_id, cms_site_key, contract_ended_at, contract_end_note FROM mrs_customer WHERE (cms_partner_id IS NOT NULL AND cms_partner_id<>0) OR (cms_site_key IS NOT NULL AND cms_site_key<>'')") as $c) {
        $key = !empty($c['cms_partner_id']) ? (string)(int)$c['cms_partner_id'] : (string)$c['cms_site_key'];
        $live = !empty($lk[$key]); $ended = !empty($c['contract_ended_at']);
        if (!$live && !$ended) { $plan['cust_end'][] = ['id' => (int)$c['id'], 'name' => $c['name']]; if (!$dry && $clean) { upd('mrs_customer', ['contract_ended_at' => now(), 'contract_end_note' => CMS_END_NOTE . ' (' . today() . ' 동기화)', 'updated_at' => now()], $c['id']); audit('customer.contract_end', $c['name'], CMS_END_NOTE); } }
        elseif ($live && $ended && strpos((string)$c['contract_end_note'], CMS_END_NOTE) === 0) { $plan['cust_back'][] = ['id' => (int)$c['id'], 'name' => $c['name']]; if (!$dry && $clean) { upd('mrs_customer', ['contract_ended_at' => null, 'contract_end_note' => null, 'updated_at' => now()], $c['id']); audit('customer.contract_resume', $c['name'], 'CMS 계약·워런티가 다시 살아남'); } }
      } }
    unset($plan['_site']); $plan['customers'] = count(array_filter($cps, function ($c) { return $c['live']; }));
    $plan['total'] = count($rows); $plan['dry'] = $dry; $plan['at'] = now(); $plan['cleaned'] = !$dry && $clean ? count($plan['cleanup']) + count($plan['cust_end']) + count($plan['cust_back']) : 0;
    if (!$dry && !$only_cid) {
        set_setting('pms_eq_last', je(['at' => now(), 'by' => $who, 'new' => count($plan['new']), 'link' => count($plan['link']), 'update' => count($plan['update']), 'gone' => count($plan['gone']), 'back' => count($plan['back']), 'conflict' => count($plan['conflict']), 'cleanup' => $plan['cleaned'], 'total' => $plan['total'], 'customers' => $plan['customers'], 'cust_new' => count($plan['cust_new']), 'site_new' => count($plan['site_new'])]));
        audit('equipment.pms_sync', '', sprintf('%s 고객 새로 %d · 센터 새로 %d · 장비 새로 %d · 이음 %d · 바뀜 %d · 대상 빠짐 %d · 돌아옴 %d · 확인 필요 %d · 예전 PMS 정리 %d', $SRC, count($plan['cust_new']), count($plan['site_new']), count($plan['new']), count($plan['link']), count($plan['update']), count($plan['gone']), count($plan['back']), count($plan['conflict']), $plan['cleaned']));
    }
    return $plan;
}
function pms_base_of($p) { $o = []; foreach (PMS_EQ_OWNED as $k => $n) $o[$k] = mb_substr((string)$p[$k], 0, $n); $o['start'] = $p['start']; $o['end'] = $p['end']; $o['site'] = $p['site']; return $o; }
/* 새 장비 이름: CMS 장비명 → 모델 → 시리얼 (같은 고객에 같은 이름이 있으면 시리얼을 붙임) */
function pms_new_name($p, $cid) {
    $nm = $p['name'] !== '' ? $p['name'] : ($p['model'] !== '' ? $p['model'] : ($p['serial'] !== '' ? $p['serial'] : 'CMS 장비 #' . $p['pid']));
    $nm = mb_substr($nm, 0, 100); $sn = pms_serial_parts($p['serial'])[0] ?? '';
    if ($cid > 0 && $sn !== '' && val("SELECT COUNT(*) FROM mrs_equipment WHERE customer_id=? AND name=?", [$cid, $nm])) $nm = mb_substr($nm, 0, 100 - mb_strlen($sn) - 3) . " ($sn)";
    return $nm;
}
/* 자동 동기화: 고객 목록·수집기 목록을 열 때 한 시간에 한 번 (조용히, 실패해도 화면은 그대로) */
function pms_eq_auto() {
    static $done = false; if ($done) return; $done = true;
    try { $m = pms_eq_map(); if (empty($m['auto']) || !pms_eq_ready($m)) return;
        $last = jd((string)get_setting('pms_eq_last', ''), []); if (!empty($last['at']) && strtotime($last['at']) > time() - 3600) return;
        set_setting('pms_eq_last', je(['at' => now()] + (array)$last)); // 동시에 여러 번 돌지 않게 먼저 적음
        pms_eq_sync(false, 0, '자동');
    } catch (Throwable $e) { error_log('MRS CMS 장비 자동 동기화: ' . $e->getMessage()); }
}
/* 한 고객만 (수집기 자동 등록·장비 직접 추가 전에): 그 고객의 CMS 장비를 먼저 가져와 같은 시리얼이면 그 장비를 쓰게 함 */
function pms_eq_sync_customer($cid) {
    try { if (!pms_eq_ready()) return false; pms_eq_sync(false, (int)$cid, '고객별'); return true; }
    catch (Throwable $e) { error_log('MRS CMS 장비 동기화(고객): ' . $e->getMessage()); return false; }
}
/* MRS 에서 CMS 장비를 지우면 다시 가져오지 않게 적어 둠 */
function pms_eq_skip_add($e, $why) {
    if (empty($e['pms_eq_id'])) return;
    if (!one("SELECT id FROM mrs_pms_eq_skip WHERE pms_eq_id=?", [$e['pms_eq_id']]))
        ins('mrs_pms_eq_skip', ['pms_eq_id' => $e['pms_eq_id'], 'customer_id' => (int)$e['customer_id'], 'name' => mb_substr((string)$e['name'], 0, 100), 'serial' => mb_substr((string)$e['serial'], 0, 200), 'reason' => mb_substr($why, 0, 200), 'by_user' => (int)(me()['id'] ?? 0), 'created_at' => now()]);
}

route('GET', 'pms-eq/setup', function () {
    need('settings.manage'); $m = pms_eq_map();
    out(['map' => $m, 'ready' => (bool)pms_eq_ready($m), 'legacy_ok' => (bool)legacy_table(), 'last' => jd((string)get_setting('pms_eq_last', ''), null), 'src' => pms_src_label(),
        'cms' => ['ok' => cms_eq_ok(), 'value' => CMS_SRC, 'warranty' => has_table('cms_warranty'), 'backs' => has_table('cms_backs'), 'pms_bc' => has_table('pms_bcontract')],
        'old_links' => count(array_filter(array_column(all("SELECT pms_eq_id FROM mrs_equipment WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>''"), 'pms_eq_id'), 'pms_old_key'))]);
});
// 켜기(table='@cms') · 끄기(table=''). 원본은 CMS 고객장비운용현황 하나 (예전 PMS 장비 표 고르기는 2.1.1 에서 뺌)
route('PUT', 'pms-eq/setup', function () use ($in) {
    $me = need('settings.manage'); $t = trim((string)($in['table'] ?? ''));
    if ($t !== '' && $t !== CMS_SRC) fail('장비 동기화 원본은 CMS 고객장비운용현황만 고를 수 있습니다.');
    if ($t === CMS_SRC && !cms_eq_ok()) fail('이 DB 에 CMS 유지보수 장비 표(cms_mnt_equip · cms_mnt_contracts)가 없습니다. CMS 가 같은 DB 를 쓰는지 확인해 주세요.');
    $m = ['table' => $t, 'auto' => !empty($in['auto']) ? 1 : 0, 'v' => 3];
    set_setting('pms_eq_map', je($m), false, $me['id']); audit('settings.update', '', '장비 동기화: ' . ($t ? 'CMS 고객장비운용현황' : '끔'));
    out(['ok' => true, 'map' => $m, 'ready' => (bool)pms_eq_ready($m)]);
});
// 미리 보기(dry=1) / 실행. 장비 수정 권한이면 누구나 (설정은 관리자만). 예전 PMS 연동 정리는 실행 때 clean=1 일 때만 (화면은 미리 보기에서 보여 준 뒤 보냄)
route('POST', 'pms-eq/sync', function () use ($in) {
    $me = need('equipment.edit'); $dry = !empty($in['dry']); $cid = (int)($in['customer_id'] ?? 0);
    if ($cid) customer_out($cid);
    $p = pms_eq_sync($dry, $cid, $me['full_name'] ?: $me['username'], !$cid && !empty($in['clean']));
    out($p);
});
route('GET', 'pms-eq/status', function () {
    need('customer.view'); $m = pms_eq_map();
    out(['ready' => (bool)pms_eq_ready($m), 'table' => $m['table'], 'src' => pms_src_label(), 'auto' => (bool)$m['auto'], 'last' => jd((string)get_setting('pms_eq_last', ''), null),
        'linked' => (int)val("SELECT COUNT(*) FROM mrs_equipment WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>''"),
        'skipped' => array_map(function ($s) { return ['id' => (int)$s['id'], 'pms_eq_id' => $s['pms_eq_id'], 'customer_id' => (int)$s['customer_id'], 'name' => $s['name'], 'serial' => $s['serial'], 'reason' => $s['reason'], 'at' => substr((string)$s['created_at'], 0, 16)]; },
            all("SELECT * FROM mrs_pms_eq_skip ORDER BY id DESC LIMIT 200"))]);
});
// MRS 에서 지운 CMS 장비를 다시 가져오게 (지운 기록을 없앰 → 다음 동기화 때 새로 등록)
route('DELETE', 'pms-eq/skip/(\d+)', function ($id) {
    need('equipment.edit'); $s = one("SELECT * FROM mrs_pms_eq_skip WHERE id=?", [$id]); if (!$s) fail('기록을 찾을 수 없습니다.', 404);
    q("DELETE FROM mrs_pms_eq_skip WHERE id=?", [$id]); audit('equipment.pms_unskip', $s['name'], 'CMS 장비 #' . $s['pms_eq_id'] . ' 다시 가져오기');
    out(['ok' => true]);
});
