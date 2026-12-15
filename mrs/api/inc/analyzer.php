<?php
/* 파싱된 로그 → 컨설턴트 관점의 진단(Findings)·건강점수·판정 */

const SEV_ORDER = ['critical' => 0, 'warning' => 1, 'info' => 2];
const STATUS_LONG = ['normal' => '정상 (Normal)', 'warning' => '요주의 (Warning)', 'critical' => '위험 (Critical)'];

/* 진단이 한 줄도 없을 때 표에 넣는 줄: 로그로 판정한 장비만 Normal, 로그가 없거나 판정하지 못했으면 '확인 못 함' */
function no_finding_row($e) {
    $ok = !empty($e['has_log']) && (!isset($e['analysis']['health']) || !empty($e['analysis']['health']['judged']));
    return $ok ? ['Normal', '-', '주요 이상 징후가 발견되지 않았습니다.', '정기 모니터링 유지'] : [NA_TEXT, '-', '로그가 없어 확인하지 못했습니다.', '로그 수집 후 다시 점검'];
}
/* 장비 목록 표의 판정 칸: 로그로 판정한 장비만 Normal·Warning·Critical, 아니면 '확인 못 함' */
function eq_status_text($e) { $a = (array)($e['analysis'] ?? []); return (isset($a['health']) && empty($a['health']['judged'])) || !isset($a['status']) ? NA_TEXT : (STATUS_TEXT[$a['status']] ?? NA_TEXT); }
function vol_remark($pct) { return $pct >= 90 ? 'Check Req.' : ($pct >= 80 ? 'Monitoring' : 'Normal'); }
/* 보고서 숫자 칸의 Failed Disk · Spare: [값, 스페어 글]. 디스크 출력이 로그에 없으면 0 이 아니라 '확인 못 함' */
function disk_kpi($p, $layout = null) {
    $p = (array)$p; if (!disk_seen($p + ['disk_layout' => $layout])) return ['-', NA_TEXT, false];
    return [(string)count($p['disks']['failed'] ?? []), (string)(int)($layout ? ($layout['spare'] ?? 0) : ($p['disks']['spare'] ?? 0)), true];
}
function is_root_aggr($n) { return is_os_aggr_name($n); } // 루트(OS) 애그리거트 판정은 parser.php 한 곳에서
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
/* 로그 자체에서 나오는 추가 진단 (사용률·점검 명령어). 화면(로그 요약)과 보고서가 같은 입력으로 판정하도록 한 곳에서 만듭니다 */
function log_extra_findings($p, $type = 'regular') {
    return array_merge(util_findings($p['util'] ?? null), in_array($p['os_mode'] ?? '', ['cdot', '7mode'], true) ? cdot_findings((array)($p['cdot'] ?? []), $type, $p['os_mode']) : []);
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
    if ($hot) { $add('warning', '용량', '고사용률 볼륨 ' . count($hot) . '개 (90% 이상)', implode(', ', array_map(function ($v) { return "{$v['name']}({$v['pct']}%)"; }, array_slice($hot, 0, 6))),
        '볼륨 자동 증가(Autosize) 설정 확인 및 스냅샷 보존 정책 검토를 권장합니다.'); $f[count($f) - 1]['evidence'] = ev_evidence_volumes($hot); }
    $ino = array_values(array_filter($vols, function ($v) { return ($v['inode_pct'] ?? 0) >= 85; }));
    if ($ino) $add('warning', '용량', 'Inode 사용률 높은 볼륨 ' . count($ino) . '개', implode(', ', array_map(function ($v) { return "{$v['name']}({$v['inode_pct']}%)"; }, array_slice($ino, 0, 6))),
        'maxfiles 상향 또는 파일 정리를 검토하십시오.');
    $failed = $p['disks']['failed'] ?? [];
    if ($failed) $add('critical', '디스크', 'Failed/Broken 디스크 ' . count($failed) . 'EA', implode(', ', array_column(array_slice($failed, 0, 8), 'disk')),
        'RAID 재구성 상태 확인 후 즉시 디스크 교체(RMA)를 진행하십시오.');
    $spare = (int)(((array)($p['disk_layout'] ?? []))['spare'] ?? ($p['disks']['spare'] ?? 0)); // 디스크 구성을 읽었을 때만 스페어 수를 말함 (출력이 없으면 경고도 하지 않음)
    if (!empty($p['aggregates']) && disk_seen($p) && $spare === 0) $add('warning', '디스크', 'Spare 디스크 없음', '로그의 디스크 구성에 Spare 디스크가 없습니다.',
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
    // 이벤트는 이름별로 묶어 한글 뜻·건수·시각·노드·메시지를 근거(evidence)로 붙임. 제목은 그대로 (무시 키 finding_key 가 바뀌지 않게)
    $evAdd = function ($sev, $title, $sevs, $rec) use (&$f, $add, $ev, $names) {
        $v = ev_evidence_events($ev, $sevs); $add($sev, '시스템 로그', $title, $v ? $v['line'] : $names($sevs), $rec); if ($v) $f[count($f) - 1]['evidence'] = $v; };
    if (!empty($ev['emergency']) || !empty($ev['alert'])) $evAdd('critical', 'EMERGENCY/ALERT 이벤트 ' . (($ev['emergency'] ?? 0) + ($ev['alert'] ?? 0)) . '건', ['emergency', 'alert'], '해당 이벤트의 원인 분석 및 조치가 필요합니다.');
    if (!empty($ev['error'])) $evAdd('warning', "ERROR 이벤트 {$ev['error']}건", ['error'], '반복 발생 이벤트를 중심으로 원인을 확인하십시오.');
    $sys = (array)($p['system'] ?? []);
    $ver = (string)($sys['os_version'] ?? ''); // 로그의 NetApp Release 값만. 없으면 버전 판단을 하지 않음
    // OS 버전 위험 목록(지원 종료일·알려진 위험)과 대조. 목록에 없는 버전이면 예전 기준(9.8 미만·7-Mode)으로만 봄
    // HA 두 노드의 버전이 다르면 로그에 "9.8P5 / 9.13.1" 처럼 둘 다 들어 있음: 두 버전을 모두 대조하고, 서로 다르면 위험으로 둘 다 적음 (사용자 지시 2026-12-10)
    $vers = array_values(array_unique(array_filter(array_map('trim', explode(' / ', $ver)), 'strlen'))); $os = null; $seenT = [];
    foreach ($vers ?: [''] as $one) {
        $o = os_risk_match($one, (string)($p['os_mode'] ?? ''));
        foreach ($o['findings'] as $x) { if (isset($seenT[$x['title']])) continue; $seenT[$x['title']] = 1; $f[] = $x; }
        if ($os === null) $os = $o; else { $os['facts'] = array_merge($os['facts'], $o['facts']); $os['known'] = $os['known'] && $o['known']; }
        if (!$o['known'] && old_ontap($one)) $add('warning', '펌웨어/OS', "OS 버전 $one", '제조사 지원 종료(EOS) 또는 노후 버전으로 보안·호환성 패치 수급이 제한될 수 있습니다.',
            '권장 버전으로의 업그레이드(또는 장비 교체) 계획 수립을 권장합니다.');
    }
    if (count($vers) > 1) $add('critical', '펌웨어/OS', 'HA 노드 OS 버전 불일치: ' . implode(' / ', $vers), '같은 HA 의 두 노드가 서로 다른 OS 버전으로 동작하고 있습니다. 로그에서 확인한 버전: ' . implode(', ', $vers),
        '업그레이드가 한쪽 노드에서 멈춘 상태인지 확인하고, 두 노드를 같은 버전으로 맞추십시오.');
    $fwr = fw_risk_match($p['fw'] ?? []); foreach ($fwr['findings'] as $x) $f[] = $x; // SP·디스크·인터페이스 펌웨어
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
    // 판정·점수는 영역별 신호등(health_eval)으로 계산합니다. 로그에서 확인한 영역만 평가하고, 확인하지 못한 영역은 판정에서 뺍니다
    $health = health_eval($p, $f);
    $score = $health['score']; $status = $health['status'];
    $total = 0; $used = 0;
    foreach ($p['aggregates'] ?? [] as $a) if (!is_root_aggr($a['name'])) { $total += $a['total_gb']; $used += $a['used_gb']; }
    return ['os_risk' => ['version' => $os['version'] ?? $ver, 'family' => $os['family'] ?? '', 'facts' => $os['facts'], 'firmware_rules' => $fwr['facts'], 'firmware_inventory' => $fwr['inventory'], 'list_updated' => substr(get_setting('os_risk_updated', ''), 0, 10)], 'findings' => $f, 'ignored' => $ign, 'score' => $score, 'status' => $status, 'status_label' => $health['judged'] ? STATUS_LONG[$status] : NA_TEXT . ' (로그 없음)', 'health' => $health,
        'capacity' => ['total_gb' => $total, 'used_gb' => $used, 'pct' => $total ? (int)round($used / $total * 100) : 0], 'counts' => $cnt];
}
/* 점검 명령어 결과(id) → 그 결과로 만든 진단 항목 키들. 육안 점검 제안·명령어 조견표가 '무시' 설정을 똑같이 따르도록 한 곳에서 */
function check_src_keys($id, $p, $an) {
    $all = array_merge((array)($an['findings'] ?? []), (array)($an['ignored'] ?? []));
    $fk = function ($cat, $title) { return finding_key(['category' => $cat, 'title' => $title]); };
    $keys = function ($test) use ($all) { $o = []; foreach ($all as $x) if (!empty($x['key']) && $test($x)) $o[] = $x['key']; return $o; };
    $ck = (array)($p['cdot'] ?? []);
    if ($id === 'broken' || $id === 'failed') return [$fk('디스크', 'Failed/Broken 디스크 1EA')];
    if ($id === 'failover' || $id === 'cf') return [$fk('HA', 'Takeover 불가 상태')];
    if ($id === 'df') return [$fk('용량', '고사용률 볼륨 1개 (90% 이상)')];
    if ($id === 'event' || $id === 'messages') return $keys(function ($x) { return $x['category'] === '시스템 로그'; });
    if ($id === 'aggr') return $keys(function ($x) { return $x['category'] === '용량' && strpos($x['title'], 'Aggregate ') === 0; });
    if ($id === 'port') return [$fk('네트워크', 'Down 포트 1개')];
    if ($id === 'asup') return [$fk('시스템', 'AutoSupport 비활성화')];
    $byId = array_column(checks_for_mode(($p['os_mode'] ?? '') === '7mode' ? '7mode' : 'cdot'), null, 'id');
    $c = $byId[$id] ?? null; return $c && isset($ck[$id]) ? [$fk($c['group'], $c['point'] . ' – ' . mb_substr($ck[$id]['summary'], 0, 60))] : [];
}
/* 명령어 조견표·점검 항목 결과: 그 결과로 만든 진단이 모두 '무시' 설정이면 '참고'로 낮추고 사유를 적음 (판정과 같은 결과가 나오도록, 사용자 지시 2026-12-12) */
function cmd_checks_ignored($rows, $p, $an) {
    $ign = []; foreach ((array)($an['ignored'] ?? []) as $x) if (!empty($x['key'])) $ign[$x['key']] = $x;
    if (!$ign) return $rows;
    $have = array_column(array_merge((array)($an['findings'] ?? []), (array)($an['ignored'] ?? [])), 'key');
    foreach ($rows as &$r) {
        if (!in_array($r['status'] ?? '', ['warning', 'critical'], true)) continue;
        $src = array_values(array_intersect(check_src_keys($r['id'], $p, $an), $have));
        if (!$src || array_diff($src, array_keys($ign))) continue;
        $why = implode(', ', array_unique(array_filter(array_map(function ($k) use ($ign) { return (string)($ign[$k]['ignored']['reason'] ?? ''); }, $src))));
        $r['ignored_from'] = $r['status']; $r['status'] = 'info';
        $r['summary'] = '무시 설정' . ($why !== '' ? " ($why)" : '') . ' · 원래 결과: ' . $r['summary'];
    }
    unset($r); return $rows;
}
/* 엑셀 '주요 이벤트' 표: 무시 설정한 시스템 로그 유형(Panic / EMERGENCY·ALERT / ERROR)의 이벤트는 뺌 */
function events_top_ignored($top, $an) {
    $sev = []; foreach ((array)($an['ignored'] ?? []) as $x) { if (($x['category'] ?? '') !== '시스템 로그') continue; $t = (string)$x['title'];
        if (strpos($t, 'EMERGENCY/ALERT') === 0) { $sev[] = 'emergency'; $sev[] = 'alert'; } elseif (strpos($t, 'ERROR') === 0) $sev[] = 'error'; }
    if (!$sev) return $top;
    return array_values(array_filter((array)$top, function ($e) use ($sev) { return !in_array(strtolower((string)($e['severity'] ?? '')), $sev, true); }));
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
    $csrc = function ($id) use ($p, $an) { return check_src_keys($id, $p, $an); }; // 점검 명령어 결과 → 그것으로 만든 진단 항목 키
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
/* ===== 장비 헬스: 영역별 신호등 + 판정 기준 =====
   - 영역마다 로그에 그 영역의 점검 결과(명령어 출력·용량 표 등)가 있을 때만 평가합니다. 없으면 '미확인'으로 두고 판정·점수에서 뺍니다 (추정하지 않음).
   - 영역 판정 = 그 영역 진단 중 가장 높은 등급 (위험 > 주의 > 정상). '참고'와 '무시' 설정 항목은 판정에 넣지 않습니다.
   - 장비 판정 = 평가한 영역 중 가장 나쁜 영역. 보고서 종합 판정 = 판정한 장비 중 가장 나쁜 장비.
   - 건강 점수 = 평가한 영역 중 정상 1점, 주의 0.5점, 위험 0점의 평균 × 100 (영역 수가 달라도 비교 가능) */
const HEALTH_DOMAINS = [
    'ha' => ['컨트롤러·HA', ['HA 상태', 'HA 상세', 'HA(클러스터) 상태', '노드 상태', '클러스터 연결', 'HA'], '노드 Health·Takeover 가능', 'Takeover 경고·파트너 연결 지연', '노드 Health 이상·Takeover 불가'],
    'hw' => ['하드웨어', ['하드웨어 상태', '쉘프·경로', '코어 덤프', '하드웨어'], '센서·헬스 알림·SP 정상, 경로 이중화', '센서 경고·SP 이상·단일 경로', '부품 고장(전원·팬·배터리 등)·패닉 덤프'],
    'disk' => ['디스크·RAID', ['디스크', '디스크 상세', '디스크·RAID', '디스크 오류 상세', 'RAID·스크럽'], '고장 디스크 0, 스페어 확보', '스페어 없음·오류 누적', '고장(Failed/Broken) 디스크 1개 이상'],
    'cap' => ['용량', ['Aggregate·볼륨', '사용량', '스냅샷', '용량'], 'Aggregate 85% 미만, 볼륨 90% 미만', 'Aggregate 85~94%, 볼륨 90% 이상, Inode 85% 이상', 'Aggregate 95% 이상·오프라인 볼륨'],
    'net' => ['네트워크·SAN', ['네트워크', '네트워크 오류', 'SVM', 'FC/SAN', 'FC/iSCSI SAN', '프로토콜'], '사용 포트·LIF Up, 오류 없음', 'Down 포트·Home 아닌 LIF·오류 증가', '서비스 LIF·SAN 경로 중단'],
    'dp' => ['데이터 보호', ['복제'], '복제 정상·지연 없음', '복제 지연(Lag)·비정상 관계', '복제 중단'],
    'log' => ['이벤트 로그', ['이벤트 로그', '시스템 로그'], 'EMERGENCY/ALERT/ERROR 없음', 'ERROR 이벤트', 'EMERGENCY·ALERT 이벤트, Panic'],
    'os' => ['OS·펌웨어', ['버전·클러스터', '버전·시스템 정보', 'AutoSupport', '시간·라이선스', '구성 점검', '펌웨어/OS', 'OS 버전', 'SP 펌웨어', '디스크 펌웨어', '인터페이스 펌웨어', '시스템'], '지원 기간 내 OS·펌웨어, AutoSupport 켜짐', '정식 지원 종료·권장 미만 펌웨어·AutoSupport 꺼짐', '모든 지원 종료·알려진 위험 버전'],
    'perf' => ['성능', ['성능'], 'CPU·디스크·네트워크 사용률 60% 미만', '60~79%', '80% 이상'],
];
const HEALTH_CHECK_DOMAIN = ['cluster' => 'ha', 'ping' => 'ha', 'ring' => 'ha', 'sp' => 'hw', 'coredump' => 'hw', 'asupdoit' => '', 'asupinvoke' => '']; // 그룹 이름만으로는 영역이 어긋나는 점검 명령어 ('' = 판정 영역 없음)
function health_domain_of($cat, $check = '') {
    if ($check !== '' && array_key_exists($check, HEALTH_CHECK_DOMAIN)) return HEALTH_CHECK_DOMAIN[$check] ?: null;
    if ($cat === '전체 덤프') return null;
    foreach (HEALTH_DOMAINS as $k => $d) if (in_array($cat, $d[1], true)) return $k;
    return 'os'; // 알 수 없는 구분은 구성(OS·펌웨어)으로
}
const NA_TEXT = '확인 못 함'; // 로그에 근거가 없어 확인하지 못한 값에 쓰는 말 (사용자 지시 2026-12-10: 정상·0 으로 적지 않음)
/* 로그에서 그 영역을 확인했는지 (근거). [영역 키 => true] */
function health_evidence($p, $findings = []) {
    $ev = [];
    $CK = checks_for_mode(($p['os_mode'] ?? '') === '7mode' ? '7mode' : 'cdot'); $grp = array_column($CK, 'group', 'id');
    foreach ((array)($p['cdot'] ?? []) as $id => $r) if (($r['status'] ?? 'missing') !== 'missing' && isset($grp[$id]) && ($k = health_domain_of($grp[$id], $id))) $ev[$k] = true;
    if (!empty($p['aggregates']) || !empty($p['volumes'])) $ev['cap'] = true;
    if ((int)(($p['disk_layout'] ?? [])['total'] ?? 0) > 0 || !empty($p['disks']['failed'])) $ev['disk'] = true;
    if (array_key_exists('takeover_possible', (array)($p['ha'] ?? []))) $ev['ha'] = true;
    $e = (array)($p['events'] ?? []); if (!empty($e['top']) || (int)($e['emergency'] ?? 0) + (int)($e['alert'] ?? 0) + (int)($e['error'] ?? 0) + (int)($e['panic'] ?? 0) > 0) $ev['log'] = true;
    if ((string)(((array)($p['system'] ?? []))['os_version'] ?? '') !== '' || ($p['autosupport'] ?? null) !== null) $ev['os'] = true;
    if (!empty($p['ports_down'])) $ev['net'] = true;
    if (!empty($p['util'])) $ev['perf'] = true;
    foreach ($findings as $x) if (in_array($x['severity'] ?? '', ['warning', 'critical'], true)) $ev[health_domain_of($x['category'] ?? '', (string)($x['check'] ?? '')) ?: 'os'] = true;
    return $ev;
}
/* 디스크·스페어 출력을 로그에서 읽었는지 */
function disk_seen($p) { return (int)(((array)($p['disk_layout'] ?? []))['total'] ?? 0) > 0 || !empty($p['disks']['failed']) || (int)($p['disks']['spare'] ?? 0) > 0; }
function health_eval($p, $findings) {
    $ev = health_evidence($p, $findings);
    $st = []; $why = [];
    foreach ($findings as $x) {
        if (!in_array($x['severity'] ?? '', ['warning', 'critical'], true)) continue;
        $k = health_domain_of($x['category'] ?? '', (string)($x['check'] ?? '')) ?: 'os';
        if (($st[$k] ?? '') !== 'critical') { if (($st[$k] ?? '') !== $x['severity']) $why[$k] = $x['title']; $st[$k] = $x['severity']; }
    }
    $dom = []; $n = 0; $pt = 0.0; $worst = 'normal';
    foreach (HEALTH_DOMAINS as $k => $d) {
        if (empty($ev[$k])) { $dom[] = ['key' => $k, 'label' => $d[0], 'status' => 'na', 'note' => '로그에 없음']; continue; }
        $s = $st[$k] ?? 'normal'; $n++; $pt += $s === 'normal' ? 1 : ($s === 'warning' ? 0.5 : 0);
        if ($s === 'critical' || ($s === 'warning' && $worst === 'normal')) $worst = $s;
        $dom[] = ['key' => $k, 'label' => $d[0], 'status' => $s, 'note' => $s === 'normal' ? '이상 없음' : mb_substr((string)($why[$k] ?? ''), 0, 60)];
    }
    return ['domains' => $dom, 'evaluated' => $n, 'judged' => $n > 0, 'score' => $n ? (int)round($pt / $n * 100) : null, 'status' => $worst];
}
/* 보고서에 싣는 판정 기준표: [영역, 정상, 주의, 위험] */
function health_criteria_rows() {
    $r = [['점검 영역', '정상', '주의', '위험']];
    foreach (HEALTH_DOMAINS as $d) $r[] = [$d[0], $d[2], $d[3], $d[4]];
    return $r;
}
const HEALTH_RULE_TEXT = '판정 방법: 로그에서 확인한 영역만 평가(로그에 없는 영역은 "–" 확인 못 함, 판정 제외) · 장비 판정 = 가장 나쁜 영역 · 종합 판정 = 가장 나쁜 장비 · 건강 점수 = 평가 영역 평균(정상 100, 주의 50, 위험 0)';
/* 보고서 첫 장 '종합 판정 및 장비 헬스'에 쓰는 값 (PPT·PDF·엑셀 공통) */
function health_board($ctx) {
    $eqs = $ctx['equipments']; $rows = []; $cnt = ['critical' => 0, 'warning' => 0, 'normal' => 0, 'na' => 0]; $notes = [];
    foreach ($eqs as $e) {
        $a = $e['analysis']; $h = $a['health'] ?? health_eval($e['parsed'] ?? [], $a['findings'] ?? []);
        $st = $h['judged'] ? $a['status'] : 'na'; $cnt[$st]++;
        $rows[] = ['seq' => $e['seq'], 'name' => $e['name'], 'model' => $e['model'], 'status' => $st, 'score' => $h['score'], 'domains' => array_column($h['domains'], 'status', 'key')];
        foreach ($h['domains'] as $d) if (in_array($d['status'], ['critical', 'warning'], true)) $notes[] = [$d['status'], $d['label'], $e['seq'], $d['note']];
    }
    usort($notes, function ($a, $b) { return [$a[0] !== 'critical', $a[2]] <=> [$b[0] !== 'critical', $b[2]]; });
    $r = $ctx['report']; $judged = $r['judged'] ?? true;
    return ['status' => $judged ? ($r['overall_status'] ?: 'normal') : 'na', 'word' => $judged ? (['normal' => '정상', 'warning' => '요주의', 'critical' => '위험'][$r['overall_status'] ?: 'normal']) : NA_TEXT,
        'counts' => $cnt, 'rows' => $rows, 'labels' => array_column(HEALTH_DOMAINS, 0), 'keys' => array_keys(HEALTH_DOMAINS), 'notes' => $notes,
        'summary' => '장비 ' . count($eqs) . '대 · 위험 ' . $cnt['critical'] . ' · 주의 ' . $cnt['warning'] . ' · 정상 ' . $cnt['normal'] . ($cnt['na'] ? ' · ' . NA_TEXT . ' ' . $cnt['na'] : '')];
}
const HEALTH_MARK = ['normal' => '●', 'warning' => '▲', 'critical' => '■', 'na' => '–'];
const HEALTH_WORD = ['normal' => '정상', 'warning' => '주의', 'critical' => '위험', 'na' => NA_TEXT];

function overall_status($per) {
    $per = array_values(array_filter($per, function ($a) { return !isset($a['health']) || !empty($a['health']['judged']); })); // 로그가 없어 판정 못 한 장비는 빼고
    $st = array_column($per, 'status');
    if (!$per) return ''; // 판정한 장비가 하나도 없으면 정상이 아니라 빈 값 (화면·보고서에서 '확인 못 함')
    return in_array('critical', $st, true) ? 'critical' : (in_array('warning', $st, true) ? 'warning' : 'normal');
}

/* INSPECTION_MATRIX 항목별 자동 판정: ✔ 정상 / ! 주의 / ✖ 이상 / 확인 못 함(로그에 그 영역의 출력이 없음). 파일을 올렸다는 것만으로 ✔ 를 주지 않음 */
function auto_checks($p, $an, $eqOs) {
    $f = $an['findings'] ?? []; $E = health_evidence($p, $f); $NA = NA_TEXT;
    $by = function ($cat) use ($f) { $s = array_column(array_filter($f, function ($x) use ($cat) { return $x['category'] === $cat; }), 'severity');
        return in_array('critical', $s, true) ? '✖' : (in_array('warning', $s, true) ? '!' : '✔'); };
    $mx = null;
    foreach ($p['aggregates'] ?? [] as $a) if (!is_root_aggr($a['name'])) $mx = max($mx ?? 0, $a['pct']);
    $ha = (array)($p['ha'] ?? []); $to = array_key_exists('takeover_possible', $ha) ? $ha['takeover_possible'] : null;
    $ev = $p['events'] ?? []; $asup = $p['autosupport'] ?? null;
    return [
        'Controller Health' => !empty($ev['panic']) ? '✖' : (!empty($E['ha']) || !empty($E['log']) ? '✔' : $NA),
        'PSU Status' => $NA, 'Fan/Temperature' => $NA, // 자동으로 읽지 않는 항목 (육안 점검에서 적음)
        'Failed Disks' => !empty($p['disks']['failed']) ? '✖' : (!empty($E['disk']) ? '✔' : $NA),
        'Aggregate Usage' => $mx === null ? $NA : ($mx >= 95 ? '✖' : ($mx >= 85 ? '!' : '✔')),
        'Network Ports Status' => !empty($p['ports_down']) ? '!' : (!empty($E['net']) ? '✔' : $NA),
        'Takeover Possible' => $to === null ? $NA : ($to ? '✔' : '✖'),
        'AutoSupport' => $asup === null ? $NA : ($asup ? '✔' : '!'),
        'System Logs' => !empty($E['log']) ? $by('시스템 로그') : $NA,
        'Firmware/ONTAP Ver.' => (!empty($E['os']) || $eqOs) ? $by('펌웨어/OS') : $NA,
    ];
}
