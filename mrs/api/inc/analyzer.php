<?php
/* 파싱된 로그 → 컨설턴트 관점의 진단(Findings)·건강점수·판정 */

const SEV_ORDER = ['critical' => 0, 'warning' => 1, 'info' => 2];
const STATUS_LONG = ['normal' => '정상 (Normal)', 'warning' => '요주의 (Warning)', 'critical' => '위험 (Critical)'];

function vol_remark($pct) { return $pct >= 90 ? 'Check Req.' : ($pct >= 80 ? 'Monitoring' : 'Normal'); }
function is_root_aggr($n) { return (bool)preg_match('/^aggr0|root/i', $n); }
function old_ontap($v) {
    if (!$v) return false;
    if (stripos($v, '7-mode') !== false) return true;
    return preg_match('/(\d+)\.(\d+)/', $v, $m) && [(int)$m[1], (int)$m[2]] < [9, 8];
}

/* 진단 항목의 고유 키: 구분|제목 (숫자는 #으로 바꿔 사용률·건수가 달라져도 같은 항목으로 봄) */
function finding_key($f) { return mb_substr(($f['category'] ?? '') . '|' . preg_replace('/\d+(\.\d+)?/', '#', (string)($f['title'] ?? '')), 0, 300); }
/* 장비에 적용할 무시 규칙: 이 장비 전용 + 모든 장비 공통 */
function ignore_rules_for($eid) {
    if (!has_table('mrs_ignore_rule')) return [];
    return all("SELECT id, equipment_id, rule_key, title, reason FROM mrs_ignore_rule WHERE equipment_id IS NULL" . ($eid ? " OR equipment_id=?" : ''), $eid ? [(int)$eid] : []);
}
function analyze($eq, $p, $extra = []) {
    $f = array_values((array)$extra); // 성능 아카이브 판정 등 외부 진단
    $add = function ($sev, $cat, $title, $detail, $rec) use (&$f) { $f[] = ['severity' => $sev, 'category' => $cat, 'title' => $title, 'detail' => $detail, 'recommendation' => $rec]; };
    foreach ($p['aggregates'] ?? [] as $a) {
        if (is_root_aggr($a['name'])) {
            if ($a['pct'] >= 98) $add('info', '용량', "Root Aggregate {$a['name']} 사용률 {$a['pct']}%", 'Root Aggregate는 구조상 사용률이 높게 표시될 수 있습니다.',
                'Root 볼륨 여유 공간(vol0) 및 로그/코어 파일 누적 여부를 확인하십시오.');
            continue;
        }
        if ($a['pct'] >= 95) $add('critical', '용량', "Aggregate {$a['name']} 사용률 {$a['pct']}%", sprintf('여유 공간 %.1f GB로 쓰기 중단 및 서비스 장애 위험이 매우 높습니다.', $a['avail_gb']),
            '불필요 데이터·스냅샷 정리 또는 디스크 증설을 즉시 진행하십시오.');
        elseif ($a['pct'] >= 85) $add('warning', '용량', "Aggregate {$a['name']} 사용률 {$a['pct']}%", '권장 기준(80%)을 초과하여 성능 저하 및 용량 부족이 우려됩니다.',
            '용량 추이 모니터링 및 증설 계획 수립을 권장합니다.');
    }
    $vols = $p['volumes'] ?? [];
    $hot = array_values(array_filter($vols, function ($v) { return $v['pct'] >= 90; }));
    if ($hot) $add('warning', '용량', '고사용률 볼륨 ' . count($hot) . '개 (90% 이상)', implode(', ', array_map(function ($v) { return "{$v['name']}({$v['pct']}%)"; }, array_slice($hot, 0, 6))),
        '볼륨 자동 증가(Autosize) 설정 확인 및 스냅샷 보존 정책 검토를 권장합니다.');
    $ino = array_values(array_filter($vols, function ($v) { return ($v['inode_pct'] ?? 0) >= 85; }));
    if ($ino) $add('warning', '용량', 'Inode 사용률 높은 볼륨 ' . count($ino) . '개', implode(', ', array_map(function ($v) { return "{$v['name']}({$v['inode_pct']}%)"; }, array_slice($ino, 0, 6))),
        'maxfiles 상향 또는 파일 정리를 검토하십시오.');
    $failed = $p['disks']['failed'] ?? [];
    if ($failed) $add('critical', '디스크', 'Failed/Broken 디스크 ' . count($failed) . 'EA', implode(', ', array_column(array_slice($failed, 0, 8), 'disk')),
        'RAID 재구성 상태 확인 후 즉시 디스크 교체(RMA)를 진행하십시오.');
    if (!empty($p['aggregates']) && (int)($p['disks']['spare'] ?? 0) === 0) $add('warning', '디스크', 'Spare 디스크 미확인', '로그에서 Spare 디스크가 확인되지 않았습니다.',
        '노드별 최소 1~2EA Spare 디스크 확보를 권장합니다.');
    $ha = (array)($p['ha'] ?? []);
    if (array_key_exists('takeover_possible', $ha) && $ha['takeover_possible'] === false) $add('critical', 'HA', 'Takeover 불가 상태',
        'HA 파트너 간 Takeover가 불가하여 컨트롤러 장애 시 서비스 중단 위험이 있습니다.', 'Interconnect 및 Failover 설정을 점검하고 원인을 해소하십시오.');
    $ports = $p['ports_down'] ?? [];
    if ($ports) $add('warning', '네트워크', 'Down 포트 ' . count($ports) . '개', implode(', ', array_slice($ports, 0, 10)) . ' 포트가 Down 상태로 Single Path 운영 가능성이 있습니다.',
        '사용 포트 여부 확인 후 케이블/SFP 점검 및 이중화 구성을 권장합니다.');
    $ev = $p['events'] ?? [];
    $names = function ($sevs) use ($ev) { return mb_substr(implode(', ', array_column(array_filter($ev['top'] ?? [], function ($e) use ($sevs) { return in_array($e['severity'], $sevs, true); }), 'event')), 0, 200); };
    if (!empty($ev['panic'])) $add('critical', '시스템 로그', "Panic 흔적 {$ev['panic']}건", '시스템 Panic 관련 로그가 발견되었습니다.', '코어 덤프 수집 및 벤더 기술지원 케이스 오픈을 권장합니다.');
    if (!empty($ev['emergency']) || !empty($ev['alert'])) $add('critical', '시스템 로그', 'EMERGENCY/ALERT 이벤트 ' . (($ev['emergency'] ?? 0) + ($ev['alert'] ?? 0)) . '건',
        $names(['emergency', 'alert']), '해당 이벤트의 원인 분석 및 조치가 필요합니다.');
    if (!empty($ev['error'])) $add('warning', '시스템 로그', "ERROR 이벤트 {$ev['error']}건", $names(['error']), '반복 발생 이벤트를 중심으로 원인을 확인하십시오.');
    $sys = (array)($p['system'] ?? []);
    $ver = (string)($sys['os_version'] ?? ''); // 로그의 NetApp Release 값만. 없으면 버전 판단을 하지 않음
    // OS 버전 위험 목록(지원 종료일·알려진 위험)과 대조. 목록에 없는 버전이면 예전 기준(9.8 미만·7-Mode)으로만 봄
    $os = os_risk_match($ver, (string)($p['os_mode'] ?? ''));
    foreach ($os['findings'] as $x) $f[] = $x;
    $fwr = fw_risk_match($p['fw'] ?? []); foreach ($fwr['findings'] as $x) $f[] = $x; // SP·디스크·인터페이스 펌웨어
    if (!$os['known'] && old_ontap($ver)) $add('warning', '펌웨어/OS', "OS 버전 $ver", '제조사 지원 종료(EOS) 또는 노후 버전으로 보안·호환성 패치 수급이 제한될 수 있습니다.',
        '권장 버전으로의 업그레이드(또는 장비 교체) 계획 수립을 권장합니다.');
    if (array_key_exists('autosupport', $p) && $p['autosupport'] === false) $add('warning', '시스템', 'AutoSupport 비활성화',
        '장애 발생 시 벤더 사전 감지 및 부품 자동 발송이 불가합니다.', 'AutoSupport 활성화를 권장합니다.');

    $f = kb_attach($f, (string)($p['os_mode'] ?? '')); // 진단마다 NetApp KB·공식 문서 기준 조치 방법 (간단 = 단계, 복잡 = 문서 URL)
    // 미리 설정한 '무시' 항목은 판정·점수에서 빼고 따로 보관 (보고서에는 '무시 설정 항목'으로만 표시)
    $rules = []; foreach ((array)($eq['ignore'] ?? []) as $r) $rules[$r['rule_key']] = $r;
    $ign = []; $keep = [];
    foreach ($f as $x) { $x['key'] = finding_key($x); if (isset($rules[$x['key']]) && $x['severity'] !== 'info') { $x['ignored'] = ['id' => (int)$rules[$x['key']]['id'], 'reason' => $rules[$x['key']]['reason'] ?? '', 'all' => $rules[$x['key']]['equipment_id'] === null]; $ign[] = $x; } else $keep[] = $x; }
    $f = $keep;
    usort($f, function ($a, $b) { return SEV_ORDER[$a['severity']] <=> SEV_ORDER[$b['severity']]; });
    $cnt = ['critical' => 0, 'warning' => 0, 'info' => 0];
    foreach ($f as $x) $cnt[$x['severity']]++;
    // 점검 항목이 많아져도 점수가 0으로 몰리지 않도록 감점에 상한을 둡니다 (위험 최대 70, 주의 최대 30)
    $score = max(0, 100 - ($cnt['critical'] ? min(70, 30 + 10 * ($cnt['critical'] - 1)) : 0) - min(30, $cnt['warning'] * 6));
    $status = $cnt['critical'] ? 'critical' : ($cnt['warning'] ? 'warning' : 'normal');
    $total = 0; $used = 0;
    foreach ($p['aggregates'] ?? [] as $a) if (!is_root_aggr($a['name'])) { $total += $a['total_gb']; $used += $a['used_gb']; }
    return ['os_risk' => ['version' => $os['version'] ?? $ver, 'family' => $os['family'] ?? '', 'facts' => $os['facts'], 'firmware_rules' => $fwr['facts'], 'firmware_inventory' => $fwr['inventory'], 'list_updated' => substr(get_setting('os_risk_updated', ''), 0, 10)], 'findings' => $f, 'ignored' => $ign, 'score' => $score, 'status' => $status, 'status_label' => STATUS_LONG[$status],
        'capacity' => ['total_gb' => $total, 'used_gb' => $used, 'pct' => $total ? (int)round($used / $total * 100) : 0], 'counts' => $cnt];
}
/* 로그에서 찾은 이상 중 육안으로도 보이는 것 → 육안 점검 항목 자동 '비정상' 제안 (엔지니어가 최종 확인) */
function visual_hints($p, $an, $perf = null) {
    // 제안마다 근거가 된 진단 항목(키)을 붙이고, 근거가 모두 '무시' 설정이면 그 육안 점검 제안은 빼고 정상으로 둡니다
    $h = []; $ig = array_column((array)($an['ignored'] ?? []), 'key');
    $all = array_merge((array)($an['findings'] ?? []), (array)($an['ignored'] ?? []));
    $have = array_column($all, 'key');
    $add = function ($k, $why, $src = []) use (&$h, $ig, $have) { $src = array_intersect($src, $have); if ($src && !array_diff($src, $ig)) return; if (!isset($h[$k])) $h[$k] = mb_substr($why, 0, 120); };
    $fk = function ($cat, $title) { return finding_key(['category' => $cat, 'title' => $title]); };
    $keys = function ($test) use ($all) { $o = []; foreach ($all as $x) if (!empty($x['key']) && $test($x)) $o[] = $x['key']; return $o; };
    $kFail = $fk('디스크', 'Failed/Broken 디스크 1EA'); $kHa = $fk('HA', 'Takeover 불가 상태'); $kHot = $fk('용량', '고사용률 볼륨 1개 (90% 이상)');
    $kSys = $keys(function ($x) { return $x['category'] === '시스템 로그'; });
    $ck = (array)($p['cdot'] ?? []); $CK = checks_for_mode(($p['os_mode'] ?? '') === '7mode' ? '7mode' : 'cdot'); $byId = array_column($CK, null, 'id');
    $csrc = function ($id) use ($ck, $fk, $keys, $byId, $kFail, $kHa, $kHot, $kSys) { // 점검 명령어 결과 → 그것으로 만든 진단 항목 키
        if ($id === 'broken' || $id === 'failed') return [$kFail]; if ($id === 'failover' || $id === 'cf') return [$kHa]; if ($id === 'df') return [$kHot]; if ($id === 'event' || $id === 'messages') return $kSys;
        if ($id === 'aggr') return $keys(function ($x) { return $x['category'] === '용량' && strpos($x['title'], 'Aggregate ') === 0; });
        $c = $byId[$id] ?? null; return $c && isset($ck[$id]) ? [$fk($c['group'], $c['point'] . ' – ' . mb_substr($ck[$id]['summary'], 0, 60))] : [];
    };
    $f = $p['disks']['failed'] ?? [];
    if ($f) $add('hdd', 'Failed/Broken 디스크 ' . count($f) . 'EA (' . implode(', ', array_slice(array_column($f, 'disk'), 0, 3)) . ')', [$kFail]);
    $bad = function ($id) use ($ck) { return isset($ck[$id]) && in_array($ck[$id]['status'], ['warning', 'critical'], true) ? $ck[$id]['summary'] : null; };
    foreach ($CK as $c) if (!empty($c['visual']) && ($w = $bad($c['id']))) {
        $s = $csrc($c['id']);
        if ($c['id'] === 'spare' || $c['id'] === 'unassigned') { $add('hdd', $w, $s); continue; }
        if (in_array($c['id'], ['volstate', 'df'], true)) { $add('volume', $w, $s); continue; }
        if (in_array($c['id'], ['lif', 'port', 'ifgrp'], true)) continue; // Down 포트는 미사용 포트일 수 있어 자동 체크하지 않음
        $add($c['visual'], $w, $s);
    }
    $hw = array_merge($csrc('alert'), $csrc('sensor'), $csrc('health')); // 로그의 부품 고장 문구 ↔ 헬스 알림·센서 진단
    foreach ((array)($p['hw_hits'] ?? []) as $k => $lines) $add($k, '로그: ' . $lines[0], $hw);
    // 센서·알림 문구로 세부 부품 구분
    foreach (['alert', 'sensor', 'health'] as $id) if (($w = $bad($id)) && isset($ck[$id])) {
        $t = implode(' ', $ck[$id]['excerpt']); $s = $csrc($id);
        if (preg_match('/psu|power supply/i', $t)) $add('psu', $w, $s);
        if (preg_match('/\bfan\b/i', $t)) $add('fan', $w, $s);
        if (preg_match('/battery|bbu/i', $t)) $add('battery', $w, $s);
        if (preg_match('/temp/i', $t) && preg_match('/(crit|warn)-(hi|lo)|failed/i', $t)) $add('fan', $w, $s);
    }
    $ev = $p['events'] ?? [];
    if (!empty($ev['panic']) || !empty($ev['emergency']) || !empty($ev['alert'])) $add('syslog', 'EMERGENCY/ALERT/Panic 이벤트', $kSys);
    elseif (!empty($ev['error'])) $add('syslog', "ERROR 이벤트 {$ev['error']}건", $kSys);
    foreach ($ev['top'] ?? [] as $e) {
        $n = strtolower($e['event']);
        foreach (['psu' => '/psu|power/', 'fan' => '/fan|temp|cooling/', 'battery' => '/batt|nvram/', 'sfp' => '/sfp|transceiver/', 'cable' => '/shelf|sas|cable|path/', 'hdd' => '/disk|raid/'] as $k => $re)
            if (preg_match($re, $n)) $add($k, "이벤트 {$e['event']}", $kSys);
    }
    $ha = (array)($p['ha'] ?? []);
    if (array_key_exists('takeover_possible', $ha) && $ha['takeover_possible'] === false) $add('controller', 'HA Takeover 불가', [$kHa]);
    foreach ($p['volumes'] ?? [] as $v) if ($v['pct'] >= 95 || !in_array($v['state'] ?? '', ['', 'online'], true)) { $off = !in_array($v['state'] ?? '', ['', 'online'], true); $add('volume', "볼륨 {$v['name']} " . ($off ? $v['state'] : "{$v['pct']}%"), $off ? $csrc('volstate') : [$kHot]); break; }
    foreach ($perf['findings'] ?? [] as $x) if (preg_match('/Spare|디스크/u', $x['title'])) $add('hdd', '성능 아카이브: ' . $x['title'], [finding_key($x)]);
    return $h;
}
function overall_status($per) {
    $st = array_column($per, 'status');
    return in_array('critical', $st, true) ? 'critical' : (in_array('warning', $st, true) ? 'warning' : 'normal');
}

/* INSPECTION_MATRIX 항목별 자동 판정: ✔ 정상 / ! 주의 / ✖ 이상 / - 데이터 없음 */
function auto_checks($p, $an, $eqOs) {
    $has = ($p['lines'] ?? 0) > 1; $f = $an['findings'] ?? [];
    $by = function ($cat) use ($f) { $s = array_column(array_filter($f, function ($x) use ($cat) { return $x['category'] === $cat; }), 'severity');
        return in_array('critical', $s, true) ? '✖' : (in_array('warning', $s, true) ? '!' : '✔'); };
    $mx = null;
    foreach ($p['aggregates'] ?? [] as $a) if (!is_root_aggr($a['name'])) $mx = max($mx ?? 0, $a['pct']);
    $ha = (array)($p['ha'] ?? []); $to = array_key_exists('takeover_possible', $ha) ? $ha['takeover_possible'] : null;
    $ev = $p['events'] ?? []; $asup = $p['autosupport'] ?? null;
    return [
        'Controller Health' => !empty($ev['panic']) ? '✖' : ($has ? '✔' : '-'),
        'PSU Status' => '-', 'Fan/Temperature' => '-',
        'Failed Disks' => $has ? (!empty($p['disks']['failed']) ? '✖' : '✔') : '-',
        'Aggregate Usage' => $mx === null ? '-' : ($mx >= 95 ? '✖' : ($mx >= 85 ? '!' : '✔')),
        'Network Ports Status' => $has ? (!empty($p['ports_down']) ? '!' : '✔') : '-',
        'Takeover Possible' => $to === null ? '-' : ($to ? '✔' : '✖'),
        'AutoSupport' => $asup === null ? '-' : ($asup ? '✔' : '!'),
        'System Logs' => $has ? $by('시스템 로그') : '-',
        'Firmware/ONTAP Ver.' => ($has || $eqOs) ? $by('펌웨어/OS') : '-',
    ];
}
