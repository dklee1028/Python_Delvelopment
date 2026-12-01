<?php
/* OS(ONTAP) 버전별 위험 목록 — 장비의 OS 버전을 보고 지원 종료·알려진 문제를 진단 항목으로 자동 생성하고, AI 조언에서 검증하게 합니다.
   - 'life' 줄: 릴리스별 지원 단계 종료일 (정식 지원 = 패치(P/Service Update) 제공, 제한 지원, 셀프 서비스). 오늘 날짜와 비교해 판정합니다.
   - 'issue' 줄: 버전 범위에 해당하는 알려진 위험 (관리자가 추가). 근거를 확인하지 못한 줄은 '근거 확인 필요'로 표시하고 단정하지 않습니다.
   - 계열: cdot = ONTAP 9 · Clustered Data ONTAP 8.x, 7mode = Data ONTAP 7G · 8.x 7-Mode
   - 관리자는 [시스템 설정 › OS 버전 위험 목록]에서 추가·수정·삭제, JSON 내보내기/가져오기, 기본 목록 다시 불러오기를 할 수 있습니다. */

const OS_RISK_SRC = 'NetApp KB: What are the ONTAP Software Version Support dates (kb.netapp.com, 2026-10-21 기준)';
const OS_RISK_FAMILIES = ['cdot' => 'ONTAP (cDOT)', '7mode' => '7-Mode'];
const FW_COMPONENTS = ['os' => 'OS (ONTAP·7-Mode)', 'sp' => 'SP/BMC 펌웨어', 'disk_fw' => '디스크 펌웨어', 'if_fw' => '인터페이스(어댑터) 펌웨어'];
const FW_CAT = ['sp' => 'SP 펌웨어', 'disk_fw' => '디스크 펌웨어', 'if_fw' => '인터페이스 펌웨어'];

/* 기본 목록: NetApp 공식 KB 의 지원 종료일 (2026-11-29 확인). 7-Mode 8.2 날짜는 FAS8000/FAS2500 판매 종료 뒤 3년 연장분이 반영된 값입니다. */
function os_risk_seed() {
    $life = [ // 계열, 릴리스(시작), 릴리스(끝), 정식 지원 종료, 제한 지원 종료, 셀프 서비스 종료
        ['cdot', '9.19.1', '9.19.1', '2029-07-31', '2031-07-31', '2034-07-31'], ['cdot', '9.18.1', '9.18.1', '2029-01-31', '2031-01-31', '2034-01-31'],
        ['cdot', '9.17.1', '9.17.1', '2028-09-30', '2030-09-30', '2033-09-30'], ['cdot', '9.16.1', '9.16.1', '2028-02-26', '2030-01-31', '2033-01-31'],
        ['cdot', '9.15.1', '9.15.1', '2027-07-31', '2029-07-31', '2032-07-31'], ['cdot', '9.14.1', '9.14.1', '2027-01-31', '2029-01-31', '2032-01-31'],
        ['cdot', '9.13.1', '9.13.1', '2026-06-30', '2028-06-30', '2031-06-30'], ['cdot', '9.12.1', '9.12.1', '2026-02-28', '2028-02-28', '2031-02-28'],
        ['cdot', '9.11.1', '9.11.1', '2025-07-31', '2027-07-31', '2030-07-31'], ['cdot', '9.10.1', '9.10.1', '2025-01-31', '2027-01-31', '2030-01-31'],
        ['cdot', '9.9.1', '9.9.1', '2024-06-30', '2026-06-30', '2029-06-30'], ['cdot', '9.8', '9.8', '2023-12-31', '2025-12-31', '2028-12-31'],
        ['cdot', '9.7', '9.7', '2023-07-31', '2025-07-31', '2028-07-31'], ['cdot', '9.6', '9.6', '2022-06-30', '2024-06-30', '2027-06-30'],
        ['cdot', '9.5', '9.5', '2022-01-31', '2024-01-31', '2027-01-31'], ['cdot', '9.4', '9.4', '2019-06-30', '2021-06-30', '2024-06-30'],
        ['cdot', '9.3', '9.3', '2021-01-31', '2023-01-31', '2026-01-31'], ['cdot', '9.2', '9.2', '2018-07-31', '2020-07-31', '2023-07-31'],
        ['cdot', '9.1', '9.1', '2020-01-31', '2022-01-31', '2025-01-31'], ['cdot', '9.0', '9.0', '2017-12-31', '2019-12-31', '2022-12-31'],
        ['cdot', '8.3', '8.3', '2017-10-31', '2019-04-30', '2022-04-30'], ['cdot', '8.2', '8.2', '2017-07-31', '2019-01-31', '2022-01-31'],
        ['cdot', '8.1', '8.1', '2015-08-30', '2017-02-28', '2020-02-28'], ['cdot', '8.0', '8.0', '2014-06-30', '2015-12-31', '2018-12-31'],
        ['7mode', '8.2', '8.2', '2020-12-31', '2022-12-31', '2025-12-31'], ['7mode', '8.1', '8.1', '2015-08-30', '2017-02-28', '2020-02-28'],
        ['7mode', '8.0', '8.0', '2014-06-30', '2015-12-31', '2018-12-31'], ['7mode', '0', '7.3', '2014-06-30', '2015-12-31', '2018-12-31'],
    ];
    $out = [];
    foreach ($life as [$fam, $from, $to, $full, $lim, $self]) $out[] = ['seed_key' => "life:$fam:$from", 'kind' => 'life', 'family' => $fam, 'ver_from' => $from, 'ver_to' => $to,
        'component' => 'os', 'match_pat' => '', 'full_end' => $full, 'limited_end' => $lim, 'self_end' => $self, 'severity' => '', 'title' => '', 'detail' => '', 'recommendation' => '', 'source' => OS_RISK_SRC, 'verified' => 1];
    $out[] = ['seed_key' => 'issue:7mode:eol', 'component' => 'os', 'match_pat' => '', 'kind' => 'issue', 'family' => '7mode', 'ver_from' => '0', 'ver_to' => '8.2', 'full_end' => '', 'limited_end' => '', 'self_end' => '',
        'severity' => 'warning', 'title' => '7-Mode 운영 (신규 기능·버전 없음)', 'detail' => 'Data ONTAP 7-Mode 는 8.2.x 가 마지막 릴리스이며 이후 버전은 ONTAP(cDOT)로만 나옵니다.',
        'recommendation' => 'ONTAP(cDOT) 장비로의 전환(마이그레이션) 계획 수립을 권장합니다.', 'source' => OS_RISK_SRC . ' – 7-Mode 행은 8.2 까지만 있음', 'verified' => 1];
    return $out;
}
const OS_RISK_COLS = ['component', 'match_pat', 'kind', 'family', 'ver_from', 'ver_to', 'full_end', 'limited_end', 'self_end', 'severity', 'title', 'detail', 'recommendation', 'source', 'verified'];

/* 기본 목록 넣기: 없는 줄은 추가, 관리자가 고치지 않은 기본 줄은 새 값으로 갱신 (고친 줄·직접 추가한 줄은 그대로) */
function os_risk_seed_sync() {
    if (!has_table('mrs_os_risk')) return 0; $n = 0;
    foreach (os_risk_seed() as $s) {
        $ex = one("SELECT id, edited FROM mrs_os_risk WHERE seed_key=?", [$s['seed_key']]);
        if (!$ex) { ins('mrs_os_risk', $s + ['is_active' => 1, 'edited' => 0, 'updated_at' => now()]); $n++; }
        elseif (!(int)$ex['edited']) upd('mrs_os_risk', $s, (int)$ex['id']);
    }
    set_setting('os_risk_updated', now());
    return $n;
}

/* 버전 문자열 → [주, 부, 마이크로, P] (예: "NetApp Release 9.8P5" → [9,8,0,5], "9.13.1P3" → [9,13,1,3]) */
function os_ver_parts($v) {
    if (!preg_match('/(\d+)\.(\d+)(?:\.(\d+))?(?:\s*P(\d+))?/i', (string)$v, $m)) return null;
    return [(int)$m[1], (int)$m[2], (int)($m[3] ?? 0), (int)($m[4] ?? 0)];
}
/* 범위 경계는 적힌 자리까지만 비교 (경계 "9.8" 은 9.8, 9.8P5 를 모두 포함) */
function os_bound($b) {
    $b = trim((string)$b); if ($b === '' || $b === '0') return [0];
    if (!preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?(?:P(\d+))?$/i', $b, $m)) return null;
    $o = [(int)$m[1]]; if (isset($m[2]) && $m[2] !== '') $o[] = (int)$m[2];
    if (isset($m[3]) && $m[3] !== '') $o[] = (int)$m[3]; if (isset($m[4]) && $m[4] !== '') { while (count($o) < 3) $o[] = 0; $o[] = (int)$m[4]; }
    return $o;
}
function os_in_range($p, $from, $to) {
    $f = os_bound($from); $t = os_bound($to); if (!$p || $f === null || $t === null) return false;
    return array_slice($p, 0, count($f)) >= $f && array_slice($p, 0, count($t)) <= $t;
}
/* 계열: 로그가 7-Mode 이거나 버전 문구에 7-Mode, 또는 7.x 이면 7mode */
function os_family($ver, $mode = '') {
    if ($mode === '7mode' || stripos((string)$ver, '7-mode') !== false) return '7mode';
    $p = os_ver_parts($ver); return $p && $p[0] < 8 ? '7mode' : 'cdot';
}
function os_risk_rows() {
    static $rows = null;
    if ($rows === null) {
        // 새로 설치한 경우 install.php 에는 이 파일이 없어 기본 목록이 안 들어감 → 처음 쓸 때 한 번 넣음 (관리자가 지운 뒤에는 다시 넣지 않음)
        if (has_table('mrs_os_risk') && !get_setting('os_risk_seeded') && !val("SELECT COUNT(*) FROM mrs_os_risk")) { os_risk_seed_sync(); set_setting('os_risk_seeded', '1'); }
        $rows = has_table('mrs_os_risk') ? all("SELECT * FROM mrs_os_risk WHERE is_active=1 ORDER BY component, kind, family, id") : [];
    }
    return $rows;
}
/* 장비 버전에 해당하는 위험 → 진단 항목 목록 + AI 에 넘길 근거 */
function os_risk_match($ver, $mode = '', $today = null) {
    $p = os_ver_parts($ver); if (!$p) return ['findings' => [], 'facts' => [], 'known' => false];
    $fam = os_family($ver, $mode); $today = $today ?: today(); $name = $fam === '7mode' ? 'Data ONTAP 7-Mode' : 'ONTAP';
    $vs = $p[0] . '.' . $p[1] . ($p[2] ? '.' . $p[2] : '') . ($p[3] ? 'P' . $p[3] : '');
    $f = []; $facts = []; $known = false;
    foreach (os_risk_rows() as $r) {
        if (($r['component'] ?: 'os') !== 'os' || $r['family'] !== $fam || !os_in_range($p, $r['ver_from'], $r['ver_to'])) continue;
        $need = (int)$r['verified'] ? '' : ' (근거 확인 필요)'; $src = $r['source'] ? ' · 출처: ' . $r['source'] : '';
        if ($r['kind'] === 'life') {
            $known = true; $rel = $r['ver_from'] === '0' ? $r['ver_to'] . ' 이하' : $r['ver_from'];
            $facts[] = ['type' => 'lifecycle', 'release' => "$name $rel", 'full_support_end' => $r['full_end'], 'limited_support_end' => $r['limited_end'], 'self_service_end' => $r['self_end'], 'verified' => (bool)(int)$r['verified'], 'source' => $r['source']];
            $d = "정식 지원(패치 제공) 종료 {$r['full_end']}, 제한 지원 종료 {$r['limited_end']}, 셀프 서비스 종료 {$r['self_end']}$src";
            if ($r['self_end'] && $today > $r['self_end']) $f[] = ['critical', "$name $vs 모든 지원 종료$need", "NetApp 지원이 모두 끝난 버전입니다. $d", '지원되는 ONTAP 버전으로 업그레이드하거나 장비 교체를 계획하십시오.'];
            elseif ($r['limited_end'] && $today > $r['limited_end']) $f[] = ['warning', "$name $vs 기술 지원 종료 (셀프 서비스만 남음)$need", "제조사 기술 지원과 패치가 제공되지 않습니다. $d", '지원되는 ONTAP 버전으로의 업그레이드 계획을 바로 세우십시오.'];
            elseif ($r['full_end'] && $today > $r['full_end']) $f[] = ['warning', "$name $vs 정식 지원 종료 (패치 제공 끝남)$need", "새 패치(P 릴리스) 없이 제한 지원만 받는 버전입니다. $d", '보안·버그 수정을 받으려면 정식 지원 중인 버전으로 업그레이드를 권장합니다.'];
            elseif ($r['full_end'] && $today > date('Y-m-d', strtotime($r['full_end'] . ' -180 days'))) $f[] = ['info', "$name $vs 정식 지원 종료 예정 {$r['full_end']}$need", $d, '다음 정기 점검 전까지 업그레이드 일정을 검토하십시오.'];
        } else {
            $facts[] = ['type' => 'known_issue', 'severity' => $r['severity'], 'title' => $r['title'], 'detail' => $r['detail'], 'affected' => $r['ver_from'] . ' ~ ' . $r['ver_to'], 'verified' => (bool)(int)$r['verified'], 'source' => $r['source']];
            $f[] = [in_array($r['severity'], ['critical', 'warning', 'info'], true) ? $r['severity'] : 'warning', "$name $vs: {$r['title']}$need", trim($r['detail'] . $src), $r['recommendation'] ?: '해당 내용을 확인하고 필요하면 업그레이드를 검토하십시오.'];
        }
    }
    if (!$known) $f[] = ['info', "$name $vs 지원 기간 정보 없음", '버전 위험 목록에 이 릴리스의 지원 종료일이 없습니다.', '관리자가 [시스템 설정 › OS 버전 위험 목록]에 이 릴리스를 추가하거나 목록을 업데이트하십시오.'];
    return ['findings' => array_map(function ($x) { return ['severity' => $x[0], 'category' => 'OS 버전', 'title' => $x[1], 'detail' => $x[2], 'recommendation' => $x[3]]; }, $f),
        'facts' => $facts, 'known' => $known, 'family' => $fam, 'version' => $vs];
}

function os_risk_clean($in) {
    $o = []; $o['component'] = isset(FW_COMPONENTS[$in['component'] ?? '']) ? $in['component'] : 'os'; $os = $o['component'] === 'os';
    $o['kind'] = $os ? (($in['kind'] ?? '') === 'life' ? 'life' : 'issue') : (($in['kind'] ?? '') === 'issue' ? 'issue' : 'min');
    $o['family'] = $os ? (isset(OS_RISK_FAMILIES[$in['family'] ?? '']) ? $in['family'] : 'cdot') : '';
    $o['match_pat'] = $os ? '' : mb_substr(trim((string)($in['match_pat'] ?? '')), 0, 200);
    if ($o['match_pat'] !== '' && $o['match_pat'][0] === '/' && @preg_match($o['match_pat'], '') === false) fail('대상 모델 정규식이 올바르지 않습니다.');
    foreach (['ver_from', 'ver_to'] as $k) {
        $v = mb_substr(trim((string)($in[$k] ?? '')), 0, 30);
        if ($os && ($v === '' || os_bound($v) === null)) fail('OS 버전은 9.8, 9.13.1, 9.8P5 처럼 적어 주세요. (처음부터면 0)');
        $o[$k] = $v;
    }
    if (!$os && $o['ver_to'] === '') fail($o['kind'] === 'min' ? '권장 최소 버전을 적어 주세요.' : '해당 버전 범위(끝)를 적어 주세요.');
    foreach (['full_end', 'limited_end', 'self_end'] as $k) { $v = $o['kind'] === 'life' ? trim((string)($in[$k] ?? '')) : ''; if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) fail('날짜는 2027-01-31 처럼 적어 주세요.'); $o[$k] = $v; }
    if ($o['kind'] === 'life' && ($o['full_end'] === '' || $o['limited_end'] === '' || $o['self_end'] === '')) fail('지원 기간 줄은 세 종료일을 모두 적어 주세요.');
    $o['severity'] = in_array($in['severity'] ?? '', ['critical', 'warning', 'info'], true) ? $in['severity'] : ($o['kind'] === 'life' ? '' : 'warning');
    foreach (['title' => 300, 'detail' => 2000, 'recommendation' => 1000, 'source' => 500] as $k => $n) $o[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, $n);
    if ($o['kind'] !== 'life' && $o['title'] === '') fail('위험 내용 제목을 적어 주세요.');
    $o['verified'] = empty($in['verified']) ? 0 : 1;
    return $o;
}
function os_risk_out($r) {
    $o = ['id' => (int)$r['id'], 'seed' => (bool)$r['seed_key'], 'edited' => (bool)(int)$r['edited'], 'updated_at' => $r['updated_at']];
    foreach (OS_RISK_COLS as $k) $o[$k] = $k === 'verified' ? (bool)(int)$r[$k] : (string)($r[$k] ?? '');
    return $o;
}

/* SP·디스크·인터페이스 펌웨어: 기준 목록 대조 + 로그 자체로 확인되는 이상(같은 모델 디스크 펌웨어 혼재, 노드 간 SP 버전 다름) */
function fw_match_pat($pat, $label) { return $pat === '' || ($pat[0] === '/' ? (bool)@preg_match($pat, $label) : stripos($label, $pat) !== false); }
function fw_risk_match($fw) {
    $fw = (array)$fw; $f = []; $facts = [];
    $items = [];
    foreach ((array)($fw['sp'] ?? []) as $x) $items[] = ['sp', "{$x['type']} ({$x['node']})", $x['type'], $x['version']];
    foreach ((array)($fw['disks'] ?? []) as $m => $vs) foreach ($vs as $v => $n) $items[] = ['disk_fw', "디스크 $m ({$n}EA)", $m, (string)$v];
    foreach ((array)($fw['adapters'] ?? []) as $x) $items[] = ['if_fw', trim("{$x['node']} {$x['name']}") . " – {$x['desc']}", $x['name'] . ' ' . $x['desc'], $x['fw']];
    foreach (os_risk_rows() as $r) {
        $c = $r['component'] ?: 'os'; if ($c === 'os') continue;
        $hit = [];
        foreach ($items as [$ic, $label, $key, $v]) {
            if ($ic !== $c || !fw_match_pat((string)$r['match_pat'], $key)) continue;
            $in = $r['kind'] === 'min' ? fw_cmp($v, $r['ver_to']) < 0 : (($r['ver_from'] === '' || fw_cmp($v, $r['ver_from']) >= 0) && fw_cmp($v, $r['ver_to']) <= 0);
            if ($in) $hit[] = "$label: $v";
        }
        $need = (int)$r['verified'] ? '' : ' (근거 확인 필요)'; $src = $r['source'] ? ' · 출처: ' . $r['source'] : '';
        $facts[] = ['component' => FW_COMPONENTS[$c], 'target' => $r['match_pat'] ?: '전체', 'rule' => $r['kind'] === 'min' ? "권장 최소 {$r['ver_to']}" : "해당 {$r['ver_from']} ~ {$r['ver_to']}", 'title' => $r['title'], 'verified' => (bool)(int)$r['verified'], 'source' => $r['source'], 'matched' => $hit];
        if (!$hit) continue;
        $f[] = ['severity' => $r['severity'] ?: 'warning', 'category' => FW_CAT[$c], 'title' => ($r['title'] ?: ($r['kind'] === 'min' ? "권장 버전({$r['ver_to']}) 미만" : '알려진 위험 버전')) . $need,
            'detail' => mb_substr(implode(', ', array_slice($hit, 0, 6)) . (count($hit) > 6 ? ' 외 ' . (count($hit) - 6) . '건' : '') . ($r['detail'] ? ' – ' . $r['detail'] : '') . $src, 0, 1500),
            'recommendation' => $r['recommendation'] ?: ($r['kind'] === 'min' ? "권장 버전 {$r['ver_to']} 이상으로 업데이트를 검토하십시오." : '해당 펌웨어 업데이트를 검토하십시오.')];
    }
    foreach ((array)($fw['disks'] ?? []) as $m => $vs) if (count($vs) > 1) {
        $ks = array_keys($vs); usort($ks, 'fw_cmp');
        $f[] = ['severity' => 'info', 'category' => '디스크 펌웨어', 'title' => "같은 모델 디스크 펌웨어 혼재 ($m)", 'detail' => implode(', ', array_map(function ($v) use ($vs) { return "$v {$vs[$v]}EA"; }, $ks)),
            'recommendation' => '디스크 펌웨어를 최신(' . end($ks) . ') 또는 DQP 권장 버전으로 맞추는 것을 권장합니다.'];
    }
    $spv = array_unique(array_column((array)($fw['sp'] ?? []), 'version'));
    if (count($spv) > 1) $f[] = ['severity' => 'info', 'category' => 'SP 펌웨어', 'title' => '노드 간 SP 펌웨어 버전 다름', 'detail' => implode(', ', array_map(function ($x) { return "{$x['node']} {$x['version']}"; }, (array)$fw['sp'])),
        'recommendation' => 'HA 노드의 SP 펌웨어 버전을 같게 맞추는 것을 권장합니다.'];
    return ['findings' => $f, 'facts' => $facts, 'inventory' => ['sp' => array_values((array)($fw['sp'] ?? [])), 'disks' => (array)($fw['disks'] ?? []), 'adapters' => array_values((array)($fw['adapters'] ?? []))]];
}
