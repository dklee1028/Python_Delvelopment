<?php
/* 보고서·현장 점검표 '포함 항목' 고르기 + 점검 이력.
   - 포함 항목: 점검표와 보고서가 같은 목록을 씁니다. 점검 정보·점검 대상 장비·진단 의견·최종 Comment·서명은 항상 들어가고(해제 불가),
     나머지는 표지·점검 이력·종합 판정·장비별 현황·점검 명령어별 결과를 골라 넣습니다.
     로그에 결과가 있는 항목만 고를 수 있습니다 (없는 항목은 '로그 없음', 보고서에 넣지 않음 — 사실만 기록).
     고른 내용은 고객별·보고서 종류별 기본 구성으로 저장하고(mrs_customer.include_sel), 보고서마다 따로 바꿀 수 있습니다(mrs_report.include_sel).
     고객 점검양식(mrs_form)·고객 양식 파일에는 적용하지 않습니다 (양식이 구성을 정함).
   - 점검 이력: mrs_inspect_history. 보고서를 최종 확정하면 그 점검이 한 줄 자동으로 쌓이고(src=auto), MRS 이전 이력은 고객 화면에서 직접 넣고 고칩니다(src=manual).
     보고서·점검표의 '점검 이력' 쪽에는 점검일 기준 최근 3년까지만 보여 줍니다. */

const INC_TYPES = ['regular' => '정기점검 보고서', 'special' => '특별점검 보고서', 'workplan' => '작업계획서', 'custom' => '고객 양식 보고서', 'sheet' => '현장 점검표'];
const INC_HISTORY_YEARS = 3;
const INC_G_BASE = '기본 (항상 포함)'; const INC_G_DOC = '문서 구성'; const INC_G_SUM = '종합'; const INC_G_EQ = '장비별 현황 (로그)';
/* [key, 이름, 설명, 쓰는 종류] — 쓰는 종류: r = 정기·특별·고객양식 종류 보고서, w = 작업계획서, s = 현장 점검표 */
const INC_BASE = [
    ['info', '점검 정보', '고객·점검일·보고서 번호', 'rws'], ['target', '점검 대상 정보', '장비 목록 (모델·S/N·OS·디스크)', 'rws'],
    ['opinion', '엔지니어 진단 의견', 'AI 조언 검토 후 확정한 의견', 'rw'], ['final', '최종 Comment · 서명란', '엔지니어 최종 의견과 확인 서명', 'rw'], ['sign', '확인 및 서명란', '점검자·고객 서명', 's'],
];
/* 공용(표준) 점검보고서(정기·특별·고객양식 종류)의 기본 구성 — 사용자 지시 2026-12-11. 이 순서로 들어감:
   표지(서명) → 점검 이력 → 고객 정보 → 현재 장비 운영 건전성 평가 → 장비 현황 → 디스크 → AGGR → 볼륨 → inode → 네트워크 → (판정 기준·범위·육안·진단 의견) → 장비별 → 최종 Comment·서명.
   엔지니어 진단 의견(opinion)과 장비별 로그 분석 진단(findings)도 기본. 기본 항목은 포함 항목 고르기에서 뺄 수 없고(필수), 나머지(판정 기준·범위·육안·장비별 내용·명령어 결과)는 지금처럼 골라 넣습니다 */
const INC_G_STD = '기본 현황 (전체 장비)';
const INC_STD_CAND = ['cover', 'history', 'health', 'sum_disk', 'sum_aggr', 'sum_vol', 'sum_inode', 'sum_net', 'sum_cmd', 'findings']; // sum_cmd = 명령어별 상태 조견표 (사용자 2026-12-11), findings = 장비별 쪽의 로그 분석 진단 (사용자 2026-12-11 "로그 진단의견도 넣어주고")
function std_base_keys() { return INC_STD_CAND; }
const INC_ITEMS = [
    ['cover', '표지', '맨 앞 한 쪽: 제목·고객명·점검일·제출 회사', INC_G_DOC, 'rws'],
    ['history', '점검 이력', '전용 쪽: 최근 3년 점검 이력 (자동 누적 + 직접 입력)', INC_G_DOC, 'rws'],
    ['eng_sign', '엔지니어 등록 서명', '점검자 서명란에 미리 등록한 서명 이미지를 넣음', INC_G_DOC, 'rws'],
    ['health', '종합 판정 · 장비 헬스', '종합 판정 카드와 장비 × 영역 신호등 표', INC_G_SUM, 'r'],
    ['criteria', '판정 기준', '영역별 정상·주의·위험 기준 표', INC_G_SUM, 'r'],
    ['scope', '점검 범위', '점검 범위 표', INC_G_SUM, 'r'],
    ['visual', '육안 점검', '육안 점검 항목 (점검표에서는 체크 칸)', INC_G_SUM, 'rws'],
    ['memo', '특이사항 · 조치 내용', '손으로 적는 빈 칸', INC_G_SUM, 's'],
    ['kpi', '장비 요약 지표', '건강 점수·용량 사용률·진단 건수·영역별 신호등', INC_G_EQ, 'r'],
    ['hw', '하드웨어 사양', 'CPU·Memory·NVRAM (sysconfig -a), HA·라이선스', INC_G_EQ, 'r'],
    ['disks', '디스크 구성', '로그 RAID 구성 기준 디스크 구성표', INC_G_EQ, 'rs'],
    ['aggr', 'Aggregate 현황', 'Aggregate 용량·사용률', INC_G_EQ, 'rs'],
    ['vol', '볼륨 현황', '볼륨 사용률 (상위)', INC_G_EQ, 'rs'],
    ['lun', 'LUN 현황', 'LUN 경로·용량·상태·매핑 (lun show · lun mapped show)', INC_G_EQ, 'r'],
    ['findings', '로그 분석 진단', '로그에서 확인한 이상과 권고 조치', INC_G_EQ, 'rs'],
    ['util', '시스템 사용률', 'CPU·디스크·네트워크 사용률', INC_G_EQ, 'r'],
    ['sum_disk', '디스크 현황', '모든 장비의 디스크 구성 (전체·OS·데이터·Spare·고장)', INC_G_STD, 'r'], ['sum_aggr', 'AGGR 현황', '모든 장비의 Aggregate 용량·사용률', INC_G_STD, 'r'],
    ['sum_vol', '볼륨 현황', '모든 장비의 볼륨 용량·사용률', INC_G_STD, 'r'], ['sum_inode', 'inode 현황', '모든 장비의 볼륨 inode 사용률', INC_G_STD, 'r'],
    ['sum_net', '네트워크 현황', '모든 장비의 포트·IP·LIF·상태와 FC 포트', INC_G_STD, 'r'],
    ['sum_cmd', '로그 명령어별 상태 조견표', '점검 명령어마다 장비별 정상·주의·위험·로그 없음을 한눈에', INC_G_STD, 'r'],
];
const INC_FIXED = ['cover', 'history', 'eng_sign', 'health', 'sum_disk', 'sum_aggr', 'sum_vol', 'sum_inode', 'sum_net', 'sum_cmd']; // 자리가 정해진 항목: 맨 앞(표지·점검 이력), 본문 맨 앞(종합 판정)
const INC_HEALTH_KEYS = ['health', 'findings']; // 빼면 종합 판정 근거가 보고서에 안 보이는 항목 (명령어 항목은 결과가 주의·위험일 때)

function inc_kind($type) { return $type === 'sheet' ? 's' : ($type === 'workplan' ? 'w' : 'r'); }
function inc_sel_clean($v) {
    $v = is_string($v) ? jd($v, []) : (array)$v; $o = [];
    foreach (['on', 'off'] as $k) $o[$k] = array_values(array_unique(array_filter(array_map(function ($x) { return is_string($x) && preg_match('/^[a-z_]+(:[A-Za-z0-9_]+)?$/', $x) ? $x : ''; }, (array)($v[$k] ?? [])), 'strlen')));
    $o['off'] = array_values(array_diff($o['off'], $o['on']));
    return $o;
}
/* 고객 기본 구성 (종류별) */
function inc_customer_sel($cust, $type) { $all = jd($cust['include_sel'] ?? '', []); return isset($all[$type]) ? inc_sel_clean($all[$type]) : null; }
/* 점검 명령어 항목: 장비 로그의 OS 모드(cDOT·7-Mode)에 맞는 목록. 로그가 없으면 cDOT 목록 */
function inc_cmd_items($type, $modes) {
    $kind = inc_kind($type); if ($kind === 'w') return [];
    $want = $type === 'regular' ? 'regular' : 'special'; // 정기 = 평시, 특별·점검표 = 평시 + 상세
    $out = [];
    foreach ($modes ?: ['cdot'] as $mode) foreach (cdot_items_for($want, $mode) as $c) {
        $k = 'cmd:' . $c['id'];
        if (isset($out[$k])) { if (strpos($out[$k]['sub'], $c['cmd']) === false) $out[$k]['sub'] .= '  /  ' . $c['cmd']; continue; }
        $out[$k] = ['key' => $k, 'label' => $c['point'], 'sub' => $c['cmd'], 'group' => '점검 명령어 결과' . ($c['kind'] === 'detail' ? ' · 상세 점검' : ' · 평시 점검'), 'tag' => $c['group'], 'locked' => false, 'cmd' => true];
    }
    $base = []; $det = []; foreach ($out as $x) { if (strpos($x['group'], '상세') !== false) $det[] = $x; else $base[] = $x; } // 평시 → 상세 (묶음 안은 목록 순서 그대로)
    return array_merge($base, $det);
}
function inc_catalog($type, $modes = []) {
    $k = inc_kind($type); $out = [];
    $rl = ['info' => '고객 정보', 'target' => '장비 현황', 'health' => '현재 장비 운영 건전성 평가'];
    $B = $k === 'r' ? std_base_keys() : [];
    foreach (INC_ITEMS as [$key, $label, $sub, $group, $use]) if ($k === 'r' && in_array($key, $B, true)) $out[] = ['key' => $key, 'label' => $rl[$key] ?? $label, 'sub' => $sub, 'group' => INC_G_BASE, 'locked' => true, 'cmd' => false];
    foreach (INC_BASE as [$key, $label, $sub, $use]) if (strpos($use, $k) !== false) $out[] = ['key' => $key, 'label' => $type === 'workplan' && $key === 'info' ? '작업 개요' : ($k === 'r' ? ($rl[$key] ?? $label) : $label), 'sub' => $sub, 'group' => INC_G_BASE, 'locked' => true, 'cmd' => false];
    foreach (INC_ITEMS as [$key, $label, $sub, $group, $use]) if (strpos($use, $k) !== false && !in_array($key, $B, true)) $out[] = ['key' => $key, 'label' => $type === 'workplan' && $key === 'visual' ? '사전 점검 (육안)' : $label, 'sub' => $sub, 'group' => $group, 'locked' => false, 'cmd' => false];
    return array_merge($out, inc_cmd_items($type, $modes));
}
/* 아무것도 고르지 않았을 때의 기본값 — 지금까지의 보고서 구성(서비스 코드별 구역)을 그대로 따릅니다 */
function inc_default($key, $type, $codes, $neq) {
    if ($key === 'cover' || $key === 'eng_sign') return true;
    if ($key === 'history') return $type !== 'workplan';
    if ($type === 'sheet') return in_array($key, ['visual', 'memo'], true); // 점검표: 로그 내용은 골라야 들어감
    if ($type === 'workplan') return $key === 'visual';
    $S = service_sections($codes);
    if (in_array($key, ['health', 'criteria', 'scope'], true)) return true;
    if ($key === 'visual') return !empty($S['visual']);
    if ($key === 'util') return !empty($S['util']);
    if ($key === 'vol') return false;
    if (in_array($key, ['disks', 'aggr'], true)) return false; // 장비별 쪽의 디스크·AGGR·볼륨은 기본 현황(전체 장비 표)과 겹치므로 기본은 끔 (2026-12-11)
    if (in_array($key, ['kpi', 'findings', 'hw', 'lun'], true)) return !empty($S['system']);
    if (strpos($key, 'cmd:') === 0) return !empty($S['checks']);
    return false;
}
/* 장비 내용(build_context 의 equipments)에서 '로그에 있는 항목'을 찾음: [key => 근거 건수(주의·위험)] — 키가 없으면 로그 없음 */
function inc_avail($eqs, $engSign = false) {
    $a = [];
    foreach ($eqs as $e) {
        $has = !empty($e['has_log']); $pa = (array)($e['parsed'] ?? []);
        if ($has) { $a['health'] = $a['health'] ?? 0; $a['criteria'] = 0; $a['kpi'] = 0;
            $bad = count(array_filter((array)($e['analysis']['findings'] ?? []), function ($f) { return in_array($f['severity'] ?? '', ['critical', 'warning'], true); }));
            $a['findings'] = ($a['findings'] ?? 0) + $bad; }
        if (!empty($e['disk_layout']) && disk_report_rows($e)['layout']) $a['disks'] = 0;
        if (!empty($pa['aggregates'])) $a['aggr'] = 0;
        if (!empty($pa['volumes'])) $a['vol'] = 0;
        if (lv_hw_table($e)) $a['hw'] = 0;
        [$lt, , $loff] = lv_lun_table($e, 1); if ($lt) $a['lun'] = ($a['lun'] ?? 0) + $loff; // 오프라인 LUN 은 주의 건수로
        if (!empty($e['util'])) { [$un, $ui] = util_tables($e['util'], 1); if ($un || $ui) $a['util'] = 0; }
        foreach ((array)($e['cmd_checks'] ?? []) as $c) { $k = 'cmd:' . $c['id']; $a[$k] = ($a[$k] ?? 0) + (in_array($c['status'], ['critical', 'warning'], true) ? 1 : 0); }
    }
    foreach (['cover', 'history', 'scope', 'visual', 'memo'] as $k) $a[$k] = 0;
    if ($engSign) $a['eng_sign'] = 0;
    return $a;
}
/* 항목별 최종 상태. $avail = null 이면 로그와 무관하게 모두 고를 수 있음(고객 기본 구성 화면) */
function inc_resolve($type, $codes, $neq, $custSel, $repSel, $avail, $modes = []) {
    $out = [];
    foreach (inc_catalog($type, $modes) as $it) {
        $k = $it['key']; $src = 'default';
        if ($it['locked']) { $on = true; $src = 'locked'; }
        elseif ($repSel && in_array($k, $repSel['on'], true)) { $on = true; $src = 'report'; }
        elseif ($repSel && in_array($k, $repSel['off'], true)) { $on = false; $src = 'report'; }
        elseif ($custSel && in_array($k, $custSel['on'], true)) { $on = true; $src = 'customer'; }
        elseif ($custSel && in_array($k, $custSel['off'], true)) { $on = false; $src = 'customer'; }
        else $on = inc_default($k, $type, $codes, $neq);
        $av = $it['locked'] || $avail === null || array_key_exists($k, $avail);
        $basis = $avail !== null ? (int)($avail[$k] ?? 0) : 0;
        $out[] = $it + ['on' => $on, 'avail' => $av, 'basis' => $basis, 'src' => $src,
            'verdict' => in_array($k, INC_HEALTH_KEYS, true) || ($it['cmd'] && $basis > 0)]; // 빼면 종합 판정 근거가 안 보임
    }
    // 순서 번호: 체크한 순서(저장된 on 목록의 순서)대로 구역 안에서 1, 2, 3 … 저장된 순서가 없으면 목록 순서
    $sel = $repSel ?: $custSel; $pos = $sel ? array_flip(array_values($sel['on'])) : []; $by = [];
    foreach ($out as $i => $it) { $z = inc_zone($it); $out[$i]['zone'] = $z; $out[$i]['no'] = 0; if ($z !== '' && $it['on'] && $it['avail']) $by[$z][] = [$pos[$it['key']] ?? 100000 + $i, $i]; }
    foreach ($by as $l) { sort($l); foreach ($l as $n => [, $i]) $out[$i]['no'] = $n + 1; }
    return $out;
}
/* 순서를 정할 수 있는 구역: a = 종합(판정 기준·점검 범위·육안 점검 등), b = 장비별 현황, c = 점검 명령어 결과 표의 줄. 표지·점검 이력·종합 판정·기본 항목은 자리가 정해져 있어 번호가 없습니다 */
function inc_zone($it) {
    if (!empty($it['locked']) || in_array($it['key'], INC_FIXED, true)) return '';
    if (!empty($it['cmd'])) return 'c';
    return $it['group'] === INC_G_SUM ? 'a' : ($it['group'] === INC_G_EQ ? 'b' : '');
}
/* 출력 순서표 [key => 번호]. 번호가 목록 순서와 똑같으면 null (그때는 파일 종류별 지금까지의 배치 그대로) */
function inc_order($items) {
    $o = []; $custom = false; $last = [];
    foreach ($items as $it) { if (empty($it['no'])) continue; $o[$it['key']] = $it['no']; if ($it['no'] < ($last[$it['zone']] ?? 0)) $custom = true; $last[$it['zone']] = $it['no']; }
    return $custom ? $o : null;
}
/* 고른 순서대로 늘어놓기 (순서를 따로 정하지 않았으면 준 순서 그대로) */
function inc_seq($ctx, $keys) {
    $o = $ctx['inc_order'] ?? null; if (!$o) return $keys;
    $l = []; foreach (array_values($keys) as $i => $k) $l[] = [$o[$k] ?? 9999, $i, $k]; sort($l);
    return array_column($l, 2);
}
function inc_sort_cmds($list, $o) {
    if (!$o) return $list; $l = []; foreach (array_values($list) as $i => $c) $l[] = [$o['cmd:' . $c['id']] ?? 9999, $i]; sort($l); $list = array_values($list);
    return array_map(function ($x) use ($list) { return $list[$x[1]]; }, $l);
}
function inc_map($items) { $m = []; foreach ($items as $it) $m[$it['key']] = $it['on'] && $it['avail']; return $m; }
function inc_on($ctx, $key) { return !isset($ctx['inc']) || !array_key_exists($key, $ctx['inc']) || !empty($ctx['inc'][$key]); }
function inc_modes($eqs) { $m = []; foreach ($eqs as $e) { $x = $e['parsed']['os_mode'] ?? ''; if (in_array($x, ['cdot', '7mode'], true) && !in_array($x, $m, true)) $m[] = $x; } return $m; }
/* 보고서 한 건의 항목 상태 */
function inc_report_items($r, $ctx) {
    $cust = one("SELECT include_sel FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    return inc_resolve($r['report_type'], jd($r['service_codes'], []), count($ctx['equipments']), inc_customer_sel($cust ?: [], $r['report_type']),
        ($r['include_sel'] ?? '') !== '' && $r['include_sel'] !== null ? inc_sel_clean($r['include_sel']) : null, inc_avail($ctx['equipments'], !empty($ctx['engineer']['sign'])), inc_modes($ctx['equipments']));
}
/* 표준 보고서(PPT·엑셀·PDF)에 포함 항목을 적용한 컨텍스트: 뺀 명령어는 표에서 빠지고, 구역(sections)은 고른 항목으로 다시 계산 */
function inc_apply($ctx, $r) {
    $items = inc_report_items($r, $ctx); $m = inc_map($items); $ctx['inc'] = $m;
    $ctx['inc_off'] = array_values(array_map(function ($i) { return $i['key']; }, array_filter($items, function ($i) { return !$i['on'] && in_array($i['src'], ['report', 'customer'], true); }))); // 직접 끈 항목
    $ord = inc_order($items); $ctx['inc_order'] = $ord;
    foreach ($ctx['equipments'] as &$e) $e['cmd_all'] = (array)($e['cmd_checks'] ?? []); unset($e); // 명령어별 상태 조견표(기본)는 고른 명령어와 상관없이 전부
    foreach ($ctx['equipments'] as &$e) $e['cmd_checks'] = inc_sort_cmds(array_values(array_filter((array)$e['cmd_checks'], function ($c) use ($m) { return !empty($m['cmd:' . $c['id']]); })), $ord);
    unset($e);
    $anyCmd = false; foreach ($m as $k => $v) if ($v && strpos($k, 'cmd:') === 0) { $anyCmd = true; break; }
    $ctx['report']['sections'] = ['system' => !empty($m['kpi']) || !empty($m['disks']) || !empty($m['aggr']) || !empty($m['vol']) || !empty($m['findings']) || !empty($m['hw']) || !empty($m['lun']),
        'util' => !empty($m['util']), 'checks' => $anyCmd, 'visual' => !empty($m['visual'])];
    // 엔지니어 서명 일시 = 이 보고서를 최종 확정한 시각 (검토본에는 없음)
    $ctx['engineer']['signed_at'] = in_array($r['status'] ?? '', ['completed', 'sent'], true) && !empty($r['completed_at']) ? substr((string)$r['completed_at'], 0, 16) : '';
    if (empty($m['eng_sign']) || $ctx['engineer']['signed_at'] === '') $ctx['engineer']['sign'] = null; // 등록 서명은 최종 확정본에만 (검토본에 서명이 먼저 찍히지 않게)
    $ctx['cover'] = !empty($m['cover']) ? report_cover($ctx) : null;
    $ctx['history'] = !empty($m['history']) ? history_for_report($r, $ctx) : null;
    return $ctx;
}
/* 표지 내용: 제목 · [고객명] · 덧붙일 줄 · 제출 회사 */
function report_cover($ctx) {
    $r = $ctx['report']; $wp = $r['type'] === 'workplan'; $lines = [];
    if ((string)$r['date'] !== '') $lines[] = ($wp ? '작성일  ' : '점검일  ') . $r['date'];
    if ((string)($r['no'] ?? '') !== '') $lines[] = '문서 번호  ' . $r['no'];
    return ['title' => $wp ? $ctx['plan_title'] : $r['type_label'], 'customer' => $ctx['customer']['name'], 'lines' => $lines, 'company' => $ctx['company']['name'] ?: 'DATANEX',
        // 표지의 확인란: 담당 엔지니어 확인(등록 서명) · 고객 확인(서명 확인 보고서면 서명할 운영담당자 이름)
        'en' => !empty($ctx['report']['done']) ? 'Completion Report' : ($ctx['report']['type'] === 'workplan' ? 'Work Plan' : ($ctx['report']['type'] === 'special' ? 'Special Inspection Report' : 'Storage Inspection Report')),
        'confirm' => ['eng_org' => $ctx['company']['name'] ?: 'DATANEX', 'eng_name' => trim(($ctx['engineer']['name'] ?? '') . ' ' . ($ctx['engineer']['title'] ?? '')), 'eng_sign' => $ctx['engineer']['sign'] ?? null, 'cust_name' => customer_signer($ctx)]];
}

/* ---------- 빈 양식 (현장에서 손으로 적는 점검표) ----------
   표마다 [제목, 기본 칸 이름, 기본 빈 줄 수]. cmd 는 점검 명령어 표의 뒤쪽 칸(구분·항목·명령어 뒤에 붙는 손으로 적는 칸) */
const BLANK_TABLES = [
    'disks' => ['디스크 구성 (Disk Configuration)', ['노드', '전체 디스크', 'OS', '데이터', 'Hot Spare', '고장', '파트넘버', '용량'], 2],
    'aggr' => ['Aggregate 현황', ['Node', 'Aggr Name', 'Total', 'Used', 'Used (%)', 'Available'], 4],
    'vol' => ['볼륨 현황', ['SVM / Node', 'Volume', 'Total', 'Used', 'Used (%)', 'Inode (%)', 'Remarks'], 6],
    'findings' => ['진단 · 조치 내용', ['등급', '구분', '진단 내용', '권고 조치'], 4],
    'cmd' => ['점검 항목 결과 · 현장 확인', ['결과', '확인 내용', '현장 확인'], 0],
];
const BLANK_MAX_COLS = 10; const BLANK_MAX_ROWS = 40; const BLANK_MAX_EXTRA = 8;
function blank_cols($v, $max = BLANK_MAX_COLS) {
    $o = []; foreach ((array)$v as $c) { $c = s(is_scalar($c) ? $c : '', 30); if ($c !== '') $o[] = $c; if (count($o) >= $max) break; }
    return $o;
}
/* 화면에서 받은 빈 양식 구성을 정리: 모르는 표·빈 칸 이름은 버리고 기본값으로 채웁니다 */
function blank_spec_clean($v) {
    $v = is_string($v) ? jd($v, []) : (array)$v; $o = ['tables' => [], 'extra' => []];
    foreach (BLANK_TABLES as $k => [, $cols, $rows]) {
        $t = (array)(((array)($v['tables'] ?? []))[$k] ?? []); $c = blank_cols($t['cols'] ?? [], $k === 'cmd' ? 5 : BLANK_MAX_COLS);
        $o['tables'][$k] = ['cols' => $c ?: $cols, 'rows' => $k === 'cmd' ? 0 : max(1, min(BLANK_MAX_ROWS, (int)($t['rows'] ?? $rows) ?: $rows))];
    }
    foreach (array_slice(array_values((array)($v['extra'] ?? [])), 0, BLANK_MAX_EXTRA) as $x) {
        $x = (array)$x; $c = blank_cols($x['cols'] ?? []); $t = s($x['title'] ?? '', 60);
        if ($t === '' || !$c) continue;
        $o['extra'][] = ['title' => $t, 'cols' => $c, 'rows' => max(1, min(BLANK_MAX_ROWS, (int)($x['rows'] ?? 3) ?: 3)), 'each' => !empty($x['each'])];
    }
    return $o;
}
/* 저장하는 구성: 빈 양식 구성 + 고른 항목(체크한 순서) + 점검 구분 */
function sheet_preset_clean($v) {
    $v = (array)$v; $o = blank_spec_clean($v);
    $sel = inc_sel_clean(['on' => (array)($v['inc'] ?? []), 'off' => (array)($v['off'] ?? [])]);
    $o['inc'] = $sel['on']; $o['off'] = $sel['off']; // off = 저장할 때 끈 항목 (없으면 예전에 현장용 출력 창에서 저장한 양식)
    $o['type'] = in_array($v['type'] ?? '', ['regular', 'special', 'workplan'], true) ? $v['type'] : 'regular';
    return $o;
}
function sheet_preset_out($p) { return ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'shared' => $p['customer_id'] === null || $p['customer_id'] === '', 'spec' => sheet_preset_clean(jd($p['spec'], [])), 'updated_at' => (string)$p['updated_at']]; }
/* 고객 표준 양식(저장한 양식) → 포함 항목 선택(on/off). 점검 건에 고르면 이 선택이 그 점검 건의 포함 항목이 되어 현장용 출력과 최종 보고서가 같은 구성을 씁니다.
   끈 항목 목록이 없는 예전 양식은 현장용 항목 가운데 켜지 않은 것을 끈 것으로 보고, 보고서에만 있는 항목(종합 판정·요약 지표 등)은 표준 양식을 따릅니다 */
function std_form_sel($spec) {
    $on = (array)($spec['inc'] ?? []); $off = (array)($spec['off'] ?? []);
    if (!$off) foreach (inc_catalog('sheet', ['cdot', '7mode']) as $it) if (!$it['locked'] && !in_array($it['key'], $on, true)) $off[] = $it['key'];
    return inc_sel_clean(['on' => $on, 'off' => $off]);
}
function std_form_get($cid, $pid) {
    $p = one("SELECT * FROM mrs_sheet_preset WHERE id=? AND (customer_id=? OR customer_id IS NULL)", [(int)$pid, (int)$cid]); if (!$p) fail('고객 표준 양식을 찾을 수 없습니다.', 404);
    return sheet_preset_out($p);
}
/* 현장용 출력의 포함 항목 바탕 = 그 점검 건(보고서)의 포함 항목. 켠 순서도 그대로 (현장용에만 있는 항목은 현장용 기본값) */
function sheet_sel_from_report($items) {
    $on = []; $off = [];
    foreach ($items as $i => $it) { if ($it['locked']) continue; if ($it['on']) $on[] = [$it['no'] ?: 0, $i, $it['key']]; else $off[] = $it['key']; }
    sort($on); return ['on' => array_map(function ($x) { return $x[2]; }, $on), 'off' => $off];
}
/* 이 고객에서 쓸 수 있는 저장 구성: 이 고객 것 먼저, 그다음 공용 */
function sheet_presets($cid) {
    return array_map('sheet_preset_out', all("SELECT * FROM mrs_sheet_preset WHERE customer_id=? OR customer_id IS NULL ORDER BY CASE WHEN customer_id IS NULL THEN 1 ELSE 0 END, name, id", [(int)$cid]));
}

/* ---------- 사이트 = 점검 이력 대장 (v30) ----------
   고객마다 사이트를 만들면 그 사이트의 점검 이력 대장이 하나 생깁니다 (보통 1개, 지역별로 나뉘면 2개 이상).
   장비는 사이트에 속하고(mrs_equipment.site_id), 점검 건은 대장 하나를 골라 씁니다(mrs_report.site_id). 이력 줄은 대장에 속합니다(mrs_inspect_history.site_id). */
function site_out($s) { return ['id' => (int)$s['id'], 'customer_id' => (int)$s['customer_id'], 'name' => (string)$s['name'], 'note' => (string)$s['note']]; }
function site_get($sid, $cid = 0) { $s = $sid ? one("SELECT * FROM mrs_site WHERE id=?" . ($cid ? " AND customer_id=" . (int)$cid : ''), [(int)$sid]) : null; return $s ? site_out($s) : null; }
/* 고객의 사이트 목록: 줄 수(rows), 마지막 점검일(last), 속한 장비 수(eq), 이 대장을 쓰는 점검 건 수(reports) */
function site_list($cid) {
    $out = [];
    foreach (all("SELECT * FROM mrs_site WHERE customer_id=? ORDER BY id", [(int)$cid]) as $s) {
        $d = site_out($s);
        $d['rows'] = (int)val("SELECT COUNT(*) FROM mrs_inspect_history WHERE site_id=? AND src<>'wait'", [$d['id']]);
        $d['last'] = (string)val("SELECT MAX(inspect_date) FROM mrs_inspect_history WHERE site_id=? AND src<>'wait'", [$d['id']]);
        $d['eq'] = (int)val("SELECT COUNT(*) FROM mrs_equipment WHERE site_id=? AND disposed_at IS NULL", [$d['id']]);
        $d['reports'] = (int)val("SELECT COUNT(*) FROM mrs_report WHERE site_id=?", [$d['id']]);
        $out[] = $d;
    }
    return $out;
}
/* 고객의 첫 사이트. 하나도 없으면 '기본' 사이트를 만듭니다 ($create 가 거짓이면 만들지 않고 null) */
function site_default($cid, $create = true) {
    $s = one("SELECT * FROM mrs_site WHERE customer_id=? ORDER BY id LIMIT 1", [(int)$cid]); if ($s) return site_out($s); if (!$create) return null;
    $id = ins('mrs_site', ['customer_id' => (int)$cid, 'name' => '기본', 'note' => '', 'created_by' => me()['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
    return site_get($id);
}
/* 장비들이 속한 사이트: 모두 같은 사이트면 그 사이트, 아니면(섞였거나 정하지 않았으면) 고객의 첫 사이트 */
function site_for_eqs($cid, $eids, $create = true) {
    $eids = array_values(array_filter(array_map('intval', (array)$eids)));
    $ids = $eids ? array_values(array_unique(array_map('intval', array_column(all("SELECT DISTINCT e.site_id FROM mrs_equipment e JOIN mrs_site s ON s.id=e.site_id AND s.customer_id=e.customer_id WHERE e.customer_id=? AND e.id IN (" . implode(',', $eids) . ")", [(int)$cid]), 'site_id')))) : [];
    return count($ids) === 1 ? site_get($ids[0]) : site_default($cid, $create);
}
/* 이 점검 건이 쓰는 대장: 고른 대장(mrs_report.site_id), 없으면 장비의 사이트로 정해 적어 둡니다 */
function report_site($r, $create = true) {
    $s = site_get((int)($r['site_id'] ?? 0), (int)$r['customer_id']); if ($s) return $s;
    $s = site_for_eqs((int)$r['customer_id'], array_column(report_eq_links($r['id']), 'id'), $create);
    if ($s && $create) q("UPDATE mrs_report SET site_id=?, updated_at=updated_at WHERE id=?", [$s['id'], (int)$r['id']]);
    return $s;
}
/* 점검 건의 대장을 바꿈: 이 점검 건이 넣은 줄(확정 전 메모·자동 줄)도 새 대장으로 옮깁니다 */
function report_site_set($r, $sid) {
    $s = site_get((int)$sid, (int)$r['customer_id']); if (!$s) fail('이 고객의 점검 이력 대장이 아닙니다.');
    q("UPDATE mrs_report SET site_id=?, updated_at=? WHERE id=?", [$s['id'], now(), (int)$r['id']]);
    q("UPDATE mrs_inspect_history SET site_id=? WHERE report_id=?", [$s['id'], (int)$r['id']]);
    return $s;
}

/* ---------- 점검 이력 ---------- */
const HISTORY_RESULT = ['normal' => '정상', 'warning' => '주의', 'critical' => '위험', '' => ''];
const HISTORY_HEAD = ['No.', '점검일', '구분', '점검자', '결과', '주요 내용'];
function history_out($h) {
    return ['id' => (int)$h['id'], 'date' => (string)$h['inspect_date'], 'kind' => (string)$h['kind'], 'target' => (string)$h['target'], 'engineer' => (string)$h['engineer'],
        'result' => (string)$h['result'], 'result_label' => HISTORY_RESULT[$h['result']] ?? '', 'summary' => (string)$h['summary'], 'note' => (string)$h['note'],
        'auto' => $h['src'] === 'auto', 'report_id' => $h['report_id'] ? (int)$h['report_id'] : null, 'report_no' => (string)($h['report_no'] ?? '')];
}
/* 대장(사이트)의 이력 (점검일 순). $from 이후만 */
function history_list($sid, $from = '') {
    return array_map('history_out', all("SELECT h.*, r.report_no FROM mrs_inspect_history h LEFT JOIN mrs_report r ON r.id=h.report_id WHERE h.site_id=? AND h.src<>'wait'" . ($from !== '' ? " AND (h.inspect_date>=? OR h.inspect_date='')" : '')
        . " ORDER BY CASE WHEN h.inspect_date='' THEN substr(h.created_at,1,10) ELSE h.inspect_date END, h.id", $from !== '' ? [(int)$sid, $from] : [(int)$sid]));
}
function history_from($until = '') { $d = DateTime::createFromFormat('!Y-m-d', substr((string)$until, 0, 10)) ?: new DateTime('today'); return $d->modify('-' . INC_HISTORY_YEARS . ' year')->format('Y-m-d'); }
function history_kind($r) { return ['regular' => '정기점검', 'special' => '특별점검', 'custom' => '점검'][$r['report_type']] ?? ''; }
/* 보고서에서 읽은 이력 한 줄 (판정·건수는 로그 분석 결과가 있을 때만) */
function history_from_report($r) {
    $an = (array)jd($r['analysis'] ?? '', []); $c = 0; $w = 0; $judged = 0; $names = [];
    foreach (report_eq_links($r['id']) as $e) {
        $names[] = $e['name']; $a = $an[(string)$e['id']]['analysis'] ?? null; if (!$a) continue;
        if (!empty($a['health']['judged']) || (!isset($a['health']) && !empty($an[(string)$e['id']]['log_ids']))) $judged++;
        $c += (int)($a['counts']['critical'] ?? 0); $w += (int)($a['counts']['warning'] ?? 0);
    }
    $st = $judged ? ($r['overall_status'] ?: 'normal') : '';
    $sum = !$judged ? '' : ($c || $w ? implode(' · ', array_filter([$c ? "위험 {$c}건" : '', $w ? "주의 {$w}건" : ''])) : '이상 없음');
    return ['inspect_date' => substr((string)$r['inspection_date'], 0, 10), 'kind' => history_kind($r), 'target' => mb_substr(implode(', ', $names), 0, 300),
        'engineer' => mb_substr(user_name_of($r['engineer_id'] ?? null), 0, 100), 'result' => isset(HISTORY_RESULT[$st]) ? $st : '', 'summary' => $sum];
}
function user_name_of($id) { return $id ? (string)val("SELECT COALESCE(NULLIF(full_name,''), username) FROM mrs_user WHERE id=?", [(int)$id]) : ''; }
/* 최종 확정한 점검 보고서 → 이력 한 줄 (이미 있으면 보고서 내용으로 갱신. 직접 적은 '주요 내용'(note)은 그대로) */
function history_sync_report($r) {
    if (history_kind($r) === '') return;
    $d = history_from_report($r); $old = one("SELECT id FROM mrs_inspect_history WHERE report_id=?", [(int)$r['id']]); $site = report_site($r); // 이 점검 건이 고른 대장에 쌓음
    if ($old) upd('mrs_inspect_history', $d + ['src' => 'auto', 'site_id' => $site['id'], 'updated_at' => now()], $old['id']); // 확정 전에 적어 둔 주요 내용 줄(src=wait)도 여기서 정식 이력이 됨
    else ins('mrs_inspect_history', $d + ['customer_id' => (int)$r['customer_id'], 'site_id' => $site['id'], 'note' => '', 'src' => 'auto', 'report_id' => (int)$r['id'], 'created_by' => $r['engineer_id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
}
function history_backfill() { foreach (all("SELECT * FROM mrs_report r WHERE r.status IN ('completed','sent') AND r.report_type IN ('regular','special','custom') AND NOT EXISTS (SELECT 1 FROM mrs_inspect_history h WHERE h.report_id=r.id)") as $r) history_sync_report($r); }
/* 문서에 넣는 이력 표: 최근 3년 + (점검 보고서면) 이번 점검 줄을 맨 아래에. 돌려주는 값: ['rows' => [[No, 점검일, 구분, 대상, 점검자, 결과, 주요 내용], ...], 'cur' => 이번 점검 줄 번호|null, 'from' => 시작일] */
function history_table($sid, $until, $cur = null, $skipReport = 0) {
    $from = history_from($until); $rows = []; $ci = null; $raw = [];
    foreach ($sid ? history_list($sid, $from) : [] as $h) {
        if ($skipReport && $h['report_id'] === (int)$skipReport) continue;
        if ((string)$until !== '' && $h['date'] !== '' && $h['date'] > substr((string)$until, 0, 10)) continue; // 이 문서의 점검일 뒤 이력은 넣지 않음
        $raw[] = $h;
        $rows[] = [$h['date'], $h['kind'], $h['engineer'], $h['result_label'], $h['note'] !== '' ? $h['note'] : $h['summary']];
    }
    if ($cur) $raw[] = ['date' => (string)$cur['inspect_date'], 'kind' => (string)$cur['kind'], 'target' => (string)($cur['target'] ?? ''), 'engineer' => (string)$cur['engineer'], 'result_label' => HISTORY_RESULT[$cur['result']] ?? '', 'summary' => (string)$cur['summary'], 'note' => (string)($cur['note'] ?? ''), 'cur' => true];
    if ($cur) { $rows[] = [$cur['inspect_date'], $cur['kind'], $cur['engineer'], HISTORY_RESULT[$cur['result']] ?? '', $cur['note'] ?? $cur['summary']]; $ci = count($rows) - 1; }
    foreach ($rows as $i => &$x) array_unshift($x, (string)($i + 1)); unset($x);
    return ['rows' => $rows, 'cur' => $ci, 'from' => $from, 'head' => HISTORY_HEAD, 'raw' => $raw]; // raw = 고객 양식의 점검 이력 표가 쓰는 줄 (열을 양식에 맞춰 고름)
}
/* 확정 전 보고서의 '이번 점검' 줄 주요 내용: 이력 표에 src=wait 줄로 적어 두고(목록에는 안 보임), 최종 확정 때 정식 이력(auto)이 됩니다 */
function history_note_set($r, $note) {
    if (history_kind($r) === '') fail('작업계획서는 점검 이력에 쌓이지 않습니다.');
    $old = one("SELECT id FROM mrs_inspect_history WHERE report_id=?", [(int)$r['id']]);
    if ($old) upd('mrs_inspect_history', ['note' => $note, 'updated_at' => now()], $old['id']);
    else ins('mrs_inspect_history', history_from_report($r) + ['customer_id' => (int)$r['customer_id'], 'site_id' => report_site($r)['id'], 'note' => $note, 'src' => 'wait', 'report_id' => (int)$r['id'], 'created_by' => me()['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
}
/* 점검 건 화면의 이력 카드: 이 문서에 들어갈 과거 줄(수정할 수 있게 id 포함)과 이번 점검 줄 */
function history_report_view($r) {
    $until = substr((string)($r['inspection_date'] ?: today()), 0, 10); $from = history_from($until); $rows = []; $site = report_site($r);
    foreach (history_list($site['id'], $from) as $h) {
        if ($h['report_id'] === (int)$r['id']) continue;
        if ($h['date'] !== '' && $h['date'] > $until) continue;
        $rows[] = $h;
    }
    $cur = null;
    if (history_kind($r) !== '') {
        $c = history_from_report($r); $own = one("SELECT note FROM mrs_inspect_history WHERE report_id=?", [(int)$r['id']]);
        $cur = ['date' => $c['inspect_date'], 'kind' => $c['kind'], 'engineer' => $c['engineer'], 'result' => $c['result'], 'result_label' => HISTORY_RESULT[$c['result']] ?? '', 'summary' => $c['summary'], 'note' => $own ? (string)$own['note'] : ''];
    }
    return ['rows' => $rows, 'cur' => $cur, 'from' => $from, 'until' => $until, 'years' => INC_HISTORY_YEARS, 'site' => $site, 'sites' => site_list((int)$r['customer_id']),
        'older' => (int)val("SELECT COUNT(*) FROM mrs_inspect_history WHERE site_id=? AND src<>'wait' AND inspect_date<>'' AND inspect_date<?", [$site['id'], $from])];
}
function history_for_report($r, $ctx) {
    $cur = null;
    if (history_kind($r) !== '') {
        $cur = history_from_report($r); $cur['engineer'] = $ctx['engineer']['name'] ?: $cur['engineer'];
        $own = one("SELECT note FROM mrs_inspect_history WHERE report_id=?", [(int)$r['id']]); if ($own && $own['note'] !== '') $cur['note'] = $own['note'];
    }
    return history_table(report_site($r)['id'], $ctx['report']['date'] ?: today(), $cur, (int)$r['id']);
}
/* 출력 창에서 고른 로그: "장비ID:로그ID.로그ID;장비ID:" (로그 ID 가 없으면 그 장비는 로그 없이 = 빈칸으로) → [장비ID => [로그ID…]] */
function sheet_pick_parse($s) {
    $out = [];
    foreach (explode(';', (string)$s) as $part) { if (!preg_match('/^(\d+):([\d.]*)$/', trim($part), $m)) continue; $out[(int)$m[1]] = array_values(array_unique(array_filter(array_map('intval', explode('.', $m[2]))))); }
    return $out;
}

/* ---------- 공용(표준) 점검보고서 기본 현황: 모든 장비를 한 표로 (2026-12-11) ----------
   값은 로그에서 읽은 것만 (사실만). 표가 비면 [] — 화면·파일에서는 '로그에 해당 출력 없음' 한 줄.
   돌려주는 값: [표(머리줄 포함) | [], 전체 줄 수] */
const STD_NO_LOG = '로그에 해당 출력 없음 (확인 못 함)';
function std_eq_label($e) { return '#' . $e['seq'] . ' ' . $e['name']; }
function std_disk_table($eqs) {
    $rows = [['장비', '노드', '전체 디스크', 'OS', '데이터', 'Hot Spare', '고장', '파트넘버', '용량']];
    foreach ($eqs as $e) { $d = disk_report_rows($e); if (!$d['layout']) continue;
        foreach (array_slice($d['layout'], 1) as $i => $r) $rows[] = array_merge([$i === 0 ? std_eq_label($e) : ''], $r); }
    return count($rows) > 1 ? [$rows, count($rows) - 1] : [[], 0];
}
function std_aggr_table($eqs, $lim = 0) {
    $all = [];
    foreach ($eqs as $e) foreach ((array)($e['parsed']['aggregates'] ?? []) as $a) $all[] = [$e, $a];
    if (!$all) return [[], 0];
    $rows = [['장비', 'Node', 'Aggr Name', 'Total', 'Used', 'Used (%)', 'Available']]; // 판정 칸은 두지 않음 (루트 Aggregate 는 판정 기준이 달라 숫자만)
    foreach ($lim ? array_slice($all, 0, $lim) : $all as [$e, $a]) {
        $pct = $a['pct'] ?? null;
        $rows[] = $a['total_gb'] === null ? [std_eq_label($e), (string)($a['node'] ?? ''), $a['name'] . (($a['state'] ?? '') !== '' ? ' (' . $a['state'] . ')' : ''), '', '', '', '']
            : [std_eq_label($e), (string)($a['node'] ?? ''), (string)$a['name'], human_gb($a['total_gb']), human_gb($a['used_gb']), $pct . '%', human_gb($a['avail_gb'])];
    }
    return [$rows, count($all)];
}
/* 볼륨: 사용률 높은 순 ($lim 개까지, 0 = 전체) */
function std_vol_table($eqs, $lim = 0) {
    $all = [];
    foreach ($eqs as $e) foreach ((array)($e['parsed']['volumes'] ?? []) as $v) $all[] = [$e, $v];
    if (!$all) return [[], 0];
    usort($all, function ($x, $y) { return [(int)($y[1]['pct'] ?? 0), $x[0]['seq']] <=> [(int)($x[1]['pct'] ?? 0), $y[0]['seq']]; });
    $rows = [['장비', 'SVM / Node', 'Volume', 'Total', 'Used', 'Used (%)', 'Remarks']];
    foreach ($lim ? array_slice($all, 0, $lim) : $all as [$e, $v]) $rows[] = [std_eq_label($e), (string)($v['node'] ?? ''), (string)$v['name'], human_gb($v['total_gb']), human_gb($v['used_gb']), $v['pct'] . '%', vol_remark($v['pct'])];
    return [$rows, count($all)];
}
/* inode: 로그(df -i)에 inode 사용률이 있는 볼륨만, 높은 순. 85% 이상 = 주의 (판정 기준 '용량'과 같음) */
function std_inode_table($eqs, $lim = 0) {
    $all = [];
    foreach ($eqs as $e) foreach ((array)($e['parsed']['volumes'] ?? []) as $v) if (isset($v['inode_pct']) && $v['inode_pct'] !== null && $v['inode_pct'] !== '') $all[] = [$e, $v];
    if (!$all) return [[], 0];
    usort($all, function ($x, $y) { return [(int)$y[1]['inode_pct'], $x[0]['seq']] <=> [(int)$x[1]['inode_pct'], $y[0]['seq']]; });
    $rows = [['장비', 'SVM / Node', 'Volume', 'Inode 사용률', '판정']];
    foreach ($lim ? array_slice($all, 0, $lim) : $all as [$e, $v]) $rows[] = [std_eq_label($e), (string)($v['node'] ?? ''), (string)$v['name'], (int)$v['inode_pct'] . '%', (int)$v['inode_pct'] >= 85 ? 'Warning' : 'Normal'];
    return [$rows, count($all)];
}
/* 네트워크: 이더넷 포트(IP·LIF, 클러스터 내부망 뺌)와 FC 포트 */
function std_net_table($eqs, $lim = 0) {
    $rows = [['장비', '구분', 'Port', 'IP / WWPN', 'LIF · SVM', '상태']]; $n = 0;
    foreach ($eqs as $e) { $p = (array)($e['parsed'] ?? []); $first = true;
        foreach (lv_net_rows($p) as $x) { $n++; if ($lim && $n > $lim) continue;
            $lif = trim($x['lif'] . ($x['vs'] !== '' ? ' (' . str_replace("\n", ', ', $x['vs']) . ')' : ''));
            $rows[] = [$first ? std_eq_label($e) : '', 'Ethernet', $x['port'], $x['ip'], $lif, std_net_state($x['state'], $x['home'])]; $first = false; }
        foreach (lv_fc_rows($p) as $x) { $n++; if ($lim && $n > $lim) continue;
            $rows[] = [$first ? std_eq_label($e) : '', 'FC', $x['port'], $x['wwpn'], '', $x['link']]; $first = false; }
    }
    return $n ? [$rows, $n] : [[], 0];
}
/* 로그 명령어별 상태 조견표: 명령어(줄) × 장비(칸). 고른 명령어와 상관없이 로그로 확인한 명령어 전부 */
const STD_CK = ['normal' => '정상', 'warning' => '주의', 'critical' => '위험', 'info' => '참고', 'missing' => '로그 없음'];
function std_cmd_table($eqs, $lim = 0) {
    $E = array_map(function ($e) { $e['cmd_checks'] = $e['cmd_all'] ?? ($e['cmd_checks'] ?? []); return $e; }, $eqs);
    $base = array_values(array_filter(cmd_check_base($E), function ($c) use ($E) { // 로그에 출력이 있는 명령어만 (사용자 2026-12-11 "로그에 있는 명령어만 나오게")
        foreach ($E as $e) foreach ($e['cmd_checks'] as $cc) if ($cc['id'] === $c['id'] && ($cc['status'] ?? '') !== '' && $cc['status'] !== 'missing') return true; return false; }));
    if (!$base) return [[], 0];
    $rows = [array_merge(['구분', '점검 항목', '명령어'], array_map(function ($e) { return '#' . $e['seq'] . ' ' . $e['name']; }, $E))]; $last = '';
    foreach ($lim ? array_slice($base, 0, $lim) : $base as $c) {
        $r = [$c['group'] !== $last ? $c['group'] : '', $c['point'], $c['cmd']]; $last = $c['group'];
        foreach ($E as $e) { $x = 'missing'; foreach ($e['cmd_checks'] as $cc) if ($cc['id'] === $c['id']) { $x = $cc['status'] ?: 'missing'; break; } $r[] = STD_CK[$x] ?? $x; }
        $rows[] = $r;
    }
    return [$rows, count($base)];
}
function std_ck_tint($v) { return ['정상' => 'normal', '주의' => 'warning', '위험' => 'critical'][$v] ?? null; }
function std_net_state($st, $home) {
    $s = implode(', ', array_unique(array_filter(explode("\n", (string)$st), 'strlen')));
    if ($s === '') return '';
    return (strpos($s, 'down') !== false ? 'DOWN (' . $s . ')' : 'UP') . (strpos((string)$home, 'false') !== false ? ' · Home 아님' : '');
}
/* 기본 현황 다섯 표: [key, 제목, [표, 전체], 표시 줄 수 한도] — 파일 종류마다 한도만 다름 */
/* 장비 1대 공용 보고서 (2026-12-12 "1대일 경우 시스템1로 따로 장을 만들 필요는 없는 것 같다"): 장비별 쪽 없이 기본 구성 안에 한 흐름으로.
   겹치는 표는 한 번만 — 명령어 조견표 대신 [점검 항목 결과], 장비별 디스크·AGGR·볼륨은 앞의 현황 표로 */
function std_is($ctx) { return in_array($ctx['report']['type'] ?? '', ['regular', 'special', 'custom'], true) && empty($ctx['report']['done']); }
function std_one($ctx) { return std_is($ctx) && count((array)($ctx['equipments'] ?? [])) === 1; }
function std_sections($ctx, $lim) {
    $eqs = $ctx['equipments']; $o = [];
    if (!std_is($ctx)) return $o; // 작업계획서·완료 보고서에는 넣지 않음
    foreach ([['sum_disk', '디스크 현황 (Disk Status)', 'std_disk_table'], ['sum_aggr', 'AGGR 현황 (Aggregate Status)', 'std_aggr_table'], ['sum_vol', '볼륨 현황 (Volume Status)', 'std_vol_table'],
        ['sum_inode', 'inode 현황 (Inode Status)', 'std_inode_table'], ['sum_net', '네트워크 현황 (Network Status)', 'std_net_table'], ['sum_cmd', '로그 명령어별 상태 조견표 (Check Status by Command)', 'std_cmd_table']] as [$k, $t, $fn]) {
        if (!inc_on($ctx, $k) || ($k === 'sum_cmd' && count($eqs) === 1)) continue; // 1대: 조견표 대신 점검 항목 결과
        [$rows, $all] = $fn === 'std_disk_table' ? $fn($eqs) : $fn($eqs, $k === 'sum_cmd' ? 0 : $lim);
        $note = '';
        if ($rows && $k === 'sum_vol' && $all > count($rows) - 1) $note = "전체 {$all}개 가운데 사용률 상위 " . (count($rows) - 1) . '개입니다. 나머지는 엑셀 파일에 모두 있습니다.';
        elseif ($rows && $k === 'sum_inode' && $all > count($rows) - 1) $note = "전체 {$all}개 가운데 inode 사용률 상위 " . (count($rows) - 1) . '개입니다.';
        elseif ($rows && $all > count($rows) - 1) $note = "전체 {$all}줄 가운데 " . (count($rows) - 1) . '줄입니다. 나머지는 엑셀 파일에 모두 있습니다.';
        if ($rows && $k === 'sum_cmd') $note = '로그 없음 = 그 명령어 출력이 로그에 없어 판정하지 않음. 명령어별 확인 내용은 장비별 쪽의 [점검 항목 결과]에 있습니다.';
        if ($rows && $k === 'sum_inode') $note = trim($note . ' 판정: inode 사용률 85% 이상 Warning.');
        $o[] = ['key' => $k, 'title' => $t, 'rows' => $rows, 'note' => $rows ? $note : STD_NO_LOG];
    }
    return $o;
}
