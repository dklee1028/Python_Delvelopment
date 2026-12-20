<?php
/* MRS 회귀 테스트 — 사용자가 정한 "사실만 기록" 규칙과 점검 판정이 다시 틀어지지 않게 지킵니다.
   실행: php tests/mrs/run_tests.php   (DB 없이 파서·점검 규칙만 확인. 서버에 올리지 않는 폴더입니다)
   규칙 출처: 이동구 지시 2026-12-01 — OS 는 'NetApp Release' 옆 값만, 시리얼은 System Serial Number, 디스크 구성은 vol status -r 기준, 모르면 빈칸 */
$api = dirname(__DIR__, 2) . '/mrs/api';
require $api . '/lib.php';
foreach (['catalog', 'parser', 'log_values', 'analyzer', 'util', 'perf', 'cdot_checks', 'mode7_checks', 'os_risk', 'firmware', 'kb_guide', 'parts', 'ai', 'pptx_kit', 'include', 'report_service', 'done_report', 'xlsx'] as $f) require_once "$api/inc/$f.php";
if (!function_exists('has_table')) { function has_table($t) { return false; } }
/* 서버 길은 api/index.php + api/routes/*.php, 화면은 assets/js/*.js 로 나뉘어 있어 글자 확인은 모두 이어 붙인 것으로 합니다 */
function api_route_files($api) { return preg_match('/foreach \(\[([^\]]+)\] as \$rf\)/', file_get_contents("$api/index.php"), $m) ? array_map(function ($x) { return trim($x, " '"); }, explode(',', $m[1])) : []; }
function api_src($api) { $s = file_get_contents("$api/index.php"); foreach (api_route_files($api) as $r) $s .= "\n" . file_get_contents("$api/routes/$r.php"); return $s; }
function js_files($api) { return preg_match('/\$JS = \[([^\]]+)\];/', file_get_contents(dirname($api) . '/index.php'), $m) ? array_map(function ($x) { return trim($x, " '"); }, explode(',', $m[1])) : []; }
function js_src($api) { $s = ''; foreach (js_files($api) as $j) $s .= file_get_contents(dirname($api) . "/assets/js/$j.js") . "\n"; return $s; }

$fail = 0; $n = 0;
function t($name, $got, $want) {
    global $fail, $n; $n++;
    if ($got === $want) { echo "  ok   $name\n"; return; }
    $fail++; echo "  FAIL $name\n       기대: " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n       실제: " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n";
}
function raid_row($role, $dev, $shelf, $bay) { return "      $role \t$dev \t0b    $shelf   $bay   SA:B   0  FSAS  7200 3807816/7798408704 3815447/7814037168 "; }
function raid_hdr() { return "      RAID Disk\tDevice  \tHA  SHELF BAY CHAN Pool Type  RPM  Used (MB/blks)    Phys (MB/blks)\n      ---------\t------  \t------------- ---- ---- ---- ----- --------------    --------------"; }

echo "[1] OS 버전: 줄 맨 앞 'NetApp Release' 값만\n";
t('sysconfig -av 의 NetApp Release', log_os_version("Node: n1\n\tNetApp Release 9.10.1P12: Wed Apr 12 20:30:59 EDT 2023\n"), '9.10.1P12');
t('NFS 필드 안의 NetApp Release 는 무시', log_os_version("      NFSv4.1 Implementation ID Name: NetApp Release 9.7P17\n"), '');
t('이벤트 문장 속 버전은 무시', log_os_version("Wed Dec 1 [n1:kern.uptime]: upgraded from 9.8P3 to 9.10.1\n"), '');
t('로그에 없으면 빈칸', log_os_version("cluster show\nNode Health\n"), '');
t('아주 오래된 7-Mode: Data ONTAP Release', log_os_version("        Data ONTAP Release 7.3.7P2: Thu Nov 10 2011\n"), '7.3.7P2');

echo "[2] 시리얼: sysconfig -a 의 System Serial Number\n";
$sn = "Node: A-01\n\tSystem Serial Number: 952038000301 (A-01)\nShelf 1: IOM12  Firmware rev. IOM12 A: 0240\n\tSerial Number: SHFFG1234567\nNode: A-02\n\tSystem Serial Number: 952038000239 (A-02)\n";
t('두 노드 시리얼, 셸프 시리얼은 제외', log_serial($sn), '952038000301 / 952038000239');
t('어댑터 시리얼만 있으면 빈칸', log_serial("slot 0: SAS Host Adapter 0a\n\tSerial Number: 7XZ12345\n"), '');

echo "[3] 디스크 구성: 비ADP = aggr0 디스크 OS, RAID 그룹 = 데이터, spare = Hot Spare\n";
$vs = "Node: A-01\nAggregate aggr0_A_01 (online, raid_dp) (block checksums)\n  Plex /aggr0_A_01/plex0 (online, normal, active, pool0)\n    RAID group /aggr0_A_01/plex0/rg0 (normal, block checksums)\n\n" . raid_hdr() . "\n"
    . raid_row('dparity', '0b.00.0', 0, 0) . "\n" . raid_row('parity ', '0b.00.1', 0, 1) . "\n" . raid_row('data   ', '0b.00.2', 0, 2) . "\n\n"
    . "Aggregate aggr1 (online, raid_dp) (block checksums)\n  Plex /aggr1/plex0 (online, normal, active, pool0)\n    RAID group /aggr1/plex0/rg0 (normal, block checksums)\n\n" . raid_hdr() . "\n";
for ($b = 3; $b < 11; $b++) $vs .= raid_row($b < 5 ? 'parity ' : 'data   ', "0b.00.$b", 0, $b) . "\n";
$vs .= "\nPool0 spare disks\n\nRAID Disk\tDevice  \tHA  SHELF BAY CHAN Pool Type  RPM  Used (MB/blks)    Phys (MB/blks)\n---------\t------  \t------------- ---- ---- ---- ----- --------------    --------------\nSpare disks for block checksum\n"
    . "spare   \t0b.00.11\t0b    0   11  SA:B   0  FSAS  7200 3807816/7798408704 3815447/7814037168 \n";
$L = disk_layout_one($vs);
t('전체 12', $L['total'] ?? null, 12);
t('OS 3 (aggr0)', $L['os'] ?? null, 3);
t('데이터 8', $L['data'] ?? null, 8);
t('Hot Spare 1', $L['spare'] ?? null, 1);

t('root_aggr 도 OS 애그리거트 (사용자 확인 2026-12-01)', is_os_aggr_name('root_aggr'), true);
t('aggr0_노드 는 OS', is_os_aggr_name('aggr0_FAS2720_Main_01'), true);
t('aggr1 은 데이터', is_os_aggr_name('aggr1'), false);
t('aggr01 은 데이터 (aggr0 뒤 숫자 — FAS2720 37(OS) 오류)', is_os_aggr_name('aggr01'), false);
t('aggr0 은 OS', is_os_aggr_name('aggr0'), true);
$aggr = function ($name, $rows, $st = 'online, raid_dp') { $o = "Aggregate $name ($st) (block checksums)\n  Plex /$name/plex0 (online, normal, active, pool0)\n    RAID group /$name/plex0/rg0 (normal, block checksums)\n\n" . raid_hdr() . "\n"; foreach ($rows as $r) $o .= raid_row($r[0], $r[1], $r[2], $r[3]) . "\n"; return $o . "\n"; };
$spr = function ($devs) { $o = "Pool0 spare disks\n\n" . raid_hdr() . "\nSpare disks for block checksum\n"; foreach ($devs as $d) $o .= raid_row('spare  ', $d[0], $d[1], $d[2]) . "\n"; return $o; };
// aggr01(데이터 34) + aggr0_x(OS 3) + spare 1 → 38개 : 3(OS)+34(D)+1(H)
$rows = []; for ($b = 0; $b < 34; $b++) $rows[] = [$b < 2 ? 'parity ' : 'data   ', '0a.01.' . $b, 1, $b];
$L = disk_layout_one("Node: A-01\n" . $aggr('aggr01', $rows) . $aggr('aggr0_A_01', [['dparity', '0b.00.1', 0, 1], ['parity ', '0b.00.3', 0, 3], ['data   ', '0b.00.5', 0, 5]]) . $spr([['0a.02.11', 2, 11]]));
t('aggr01 34개는 데이터, aggr0 3개 OS', [$L['total'], $L['os'], $L['data'], $L['spare']], [38, 3, 34, 1]);

echo "[3b] ADP: 루트·데이터 애그리거트가 파티션 → 데이터로 합산, OS 칸 없음, [ADP] 표시. Flash Pool SSD 파티션은 ADP 아님\n";
$rows = []; for ($b = 0; $b < 10; $b++) $rows[] = [$b < 2 ? 'parity ' : 'data   ', '0a.00.' . $b . 'P1', 0, $b];
$L = disk_layout_one($aggr('aggr0_A_01', [['dparity', '0a.00.0P2', 0, 0], ['parity ', '0a.00.2P2', 0, 2], ['data   ', '0a.00.4P2', 0, 4]]) . $aggr('aggr1', $rows) . $spr([['0a.00.11', 0, 11]]));
t('ADP 판별 (P1·P2 = root-data)', $L['adp'], 'rd');
t('ADP: OS 는 빈칸, 파티션 디스크 10개 = 데이터, 스페어 1', [$L['os'], $L['data'], $L['spare'], $L['total']], [null, 10, 1, 11]);
$c = disk_cell_nodes(disk_layout_combine([$L]));
t('ADP 표시: 머리줄 + 파티션마다 한 줄(탭으로 세로줄) + 비파티션 줄 (2026-12-15)', $c[0]['lines'] ?? [], ['FSAS(3.64TB) 11개 [ADP]', "P1\t\t8(D)\t2(P)\t0(H)", "P2\t3(OS)\t0(D)\t0(P)\t0(H)", "비파티션\t\t0(D)\t0(P)\t1(H)"]);

echo "[3c] ADP 파티션별 구분 (사용자 지시 2026-12-15): P1~P4 존재하는 만큼, 스페어 파티션, 상대 노드 소유 파티션 제외, 파티션 없는 디스크는 D·P·H\n";
// root-data-data (SSD): P1·P2 데이터, P3 루트. 디스크 0~5 는 P1·P2 가 aggr1, P3 가 aggr0. 디스크 6 은 세 파티션 모두 스페어, 디스크 7 은 P3 만 스페어
$p1 = []; $p2 = []; $p3 = []; for ($b = 0; $b < 6; $b++) { $p1[] = [$b === 0 ? 'dparity' : ($b === 1 ? 'parity ' : 'data   '), "0a.00.{$b}P1", 0, $b]; $p2[] = [$b === 0 ? 'dparity' : ($b === 1 ? 'parity ' : 'data   '), "0a.00.{$b}P2", 0, $b]; $p3[] = [$b === 0 ? 'dparity' : ($b === 1 ? 'parity ' : 'data   '), "0a.00.{$b}P3", 0, $b]; }
$txt = $aggr('aggr0_A_01', $p3) . $aggr('aggr1', array_merge($p1, $p2)) . $spr([['0a.00.6P1', 0, 6], ['0a.00.6P2', 0, 6], ['0a.00.6P3', 0, 6], ['0a.00.7P3', 0, 7]])
    . "Partner disks\n\n" . raid_hdr() . "\n" . raid_row('partner', '0a.00.7P1', 0, 7) . "\n" . raid_row('partner', '0a.00.7P2', 0, 7) . "\n";
$L = disk_layout_one($txt);
t('root-data-data 판별 (P3 까지)', $L['adp'], 'rdd');
t('파티션별 쓰임: 디스크 0 = P1 패리티·P2 패리티·P3 OS', $L['pt']['0.0'] ?? null, [1 => 'p', 2 => 'p', 3 => 'o']);
t('스페어 파티션만 있는 디스크 6 = 세 파티션 모두 H', $L['pt']['0.6'] ?? null, [1 => 'h', 2 => 'h', 3 => 'h']);
t('상대 노드 소유 파티션(P1·P2)은 빼고 이 노드 것(P3 스페어)만', $L['pt']['0.7'] ?? null, [3 => 'h']);
$c = disk_cell_nodes(disk_layout_combine([$L]));
t('rdd 표기: P1·P2·P3 세 줄, 루트 파티션은 OS', $c[0]['lines'] ?? [], ['FSAS(3.64TB) 8개 [ADP]', "P1\t\t4(D)\t2(P)\t1(H)", "P2\t\t4(D)\t2(P)\t1(H)", "P3\t6(OS)\t0(D)\t0(P)\t2(H)"]);
// P4 까지 있는 경우 (스토리지 풀 SSD 4 할당 단위): 파티션 번호가 있는 만큼 줄
$rows = []; for ($b = 0; $b < 4; $b++) foreach ([1, 2, 3, 4] as $pn) $rows[] = [$b ? 'data   ' : 'parity ', "0b.01.{$b}P$pn", 1, $b];
$L = disk_layout_one($aggr('aggr0', [['dparity', '0a.00.0', 0, 0], ['parity ', '0a.00.1', 0, 1], ['data   ', '0a.00.2', 0, 2]]) . $aggr('aggr_fp', $rows, 'online, mixed_raid_type, hybrid'));
$c = disk_cell_nodes(disk_layout_combine([$L]));
t('스토리지 풀 P1~P4 네 줄 + [스토리지 풀] 표시, 같은 종류의 파티션 없는 aggr0 디스크는 비파티션 줄에 OS', $c[0]['lines'] ?? [], ['FSAS(3.64TB) 7개 [스토리지 풀]', "P1\t\t3(D)\t1(P)\t0(H)", "P2\t\t3(D)\t1(P)\t0(H)", "P3\t\t3(D)\t1(P)\t0(H)", "P4\t\t3(D)\t1(P)\t0(H)", "비파티션\t3(OS)\t0(D)\t0(P)\t0(H)"]);
// 파티션 없는 일반 구성: 패리티를 데이터와 나눔
$rows = []; for ($b = 0; $b < 10; $b++) $rows[] = [$b < 2 ? 'parity ' : 'data   ', '0a.01.' . $b, 1, $b];
$L = disk_layout_one($aggr('aggr0_A', [['dparity', '0b.00.1', 0, 1], ['parity ', '0b.00.3', 0, 3], ['data   ', '0b.00.5', 0, 5]]) . $aggr('aggr1', $rows) . $spr([['0a.02.11', 2, 11]]));
t('비ADP: 3(OS)+8(D)+2(P)+1(H) (예전 합계 OS·데이터·스페어 수는 그대로)', [disk_cell_nodes(disk_layout_combine([$L]))[0]['lines'][0] ?? '', $L['os'], $L['data'], $L['spare']], ['FSAS(3.64TB) 14개 : 3(OS)+8(D)+2(P)+1(H)', 3, 10, 1]);
t('예전 분석 결과(파티션 정보 없음)는 예전 표기 그대로', disk_cell_nodes(['total' => 5, 'rows' => [['node' => '', 'total' => 5, 'os' => 1, 'data' => 3, 'spare' => 1, 'broken' => 0]]])[0]['lines'], ['5개 : 1(OS)+3(D)+1(H)']);
t('세로줄 위치: 칸마다 가장 긴 글자 + 사이', tab_stops(["P1\t20(D)\t2(P)", "P2\t3(D)\t10(P)"], 'strlen', 2), [4, 11]);
t('탭 줄 폭', tab_width("P1\t20(D)\t2(P)", [4, 11], 'strlen'), 15);
$xr = x_tab_cells([['h', 'Disk'], ['a', 'FSAS 4개 [ADP]'], ['b', "P1\t\t20(D)\t2(P)"], ['c', "P2\t3(OS)\t0(D)\t0(P)"]], 1);
t('엑셀: 고정폭 글꼴 + 빈칸 채움으로 세로줄', [$xr[2][1]['v'], $xr[3][1]['v'], $xr[2][1]['font'], $xr[1][1]['align']], ['P1         20(D)  2(P)', 'P2  3(OS)  0(D)   0(P)', 'Consolas', 'l']);
t('PPT: 탭 줄 단락에 탭 위치(a:tabLst)', strpos(para_xml("P1\t3(D)", 7, false, '000000', 'l', 1.0, [12700, 25400]), '<a:tab pos="12700" algn="l"/>') !== false, true);
t('PPT: 탭 없는 단락에는 탭 위치 없음', strpos(para_xml('X 4개', 7, false, '000000', 'l', 1.0, [12700]), 'tabLst'), false);
$L = disk_layout_one($aggr('aggr0_A_01', [['dparity', '0a.00.0', 0, 0], ['parity ', '0a.00.1', 0, 1], ['data   ', '0a.00.2', 0, 2]])
    . $aggr('aggr1', [['parity ', '0a.00.3', 0, 3], ['data   ', '0a.00.4', 0, 4], ['dparity', '0b.01.0P1', 1, 0], ['parity ', '0b.01.1P1', 1, 1]], 'online, mixed_raid_type, hybrid'));
t('hybrid SSD 파티션(스토리지 풀)은 ADP 아님 → aggr0 3개 OS', [$L['adp'], $L['os'], $L['data'], $L['pool']], ['', 3, 4, 2]);
t('깨진 화면 줄(edia:)은 디스크 모델로 안 씀', disk_model_map("slot 0: SAS Host Adapter 0a\n\t\t02.51: NETAPP  edia: Ethernet autoselect\n"), []);
t('정상 모델 줄', disk_model_map("\t\t02.51: NETAPP   X376_STATE08TA07 NA00 7486.1GB\n"), ['2.51' => 'X376_STATE08TA07']);

echo "[4] 점검 판정: 표 열·-instance 필드 기준 (무관한 false/unknown 은 이상 아님)\n";
$p = "c::*> cluster show\nNode                 Health  Eligibility   Epsilon\n-------------------- ------- ------------  ------------\nc-01      true    true          false\nc-02      true    true          false\n2 entries were displayed.\n\n";
$r = cdot_eval($p); t('Epsilon=false 는 정상', $r['cluster']['status'] ?? null, 'normal');
$r = cdot_eval("c::*> cluster show\nNode                 Health  Eligibility   Epsilon\n-------------------- ------- ------------  ------------\nc-01      false   true          false\n\n"); t('Health=false 는 위험', $r['cluster']['status'] ?? null, 'critical');
$sp = "c::*> sp show -instance\n\n                               Node: c-01\n                     Type of Device: BMC\n                             Status: online\n              Is Network Configured: true\n                        Part Number: unknown\n                      Serial Number: unknown\n";
$r = cdot_eval($sp); t('SP Part Number unknown 은 정상', $r['sp']['status'] ?? null, 'normal');
$r = cdot_eval(str_replace('Status: online', 'Status: offline', $sp)); t('SP Status offline 은 요주의', $r['sp']['status'] ?? null, 'warning');
$lif = "c::*> net in show -instance\n\n                                    Vserver Name: c\n                          Logical Interface Name: mgmt1\n                                 Is VIP LIF: false\n                         Operational Status: up\n                                    Is Home: true\n                      Administrative Status: up\n";
$r = cdot_eval($lif); t('Is VIP LIF false 는 정상', $r['lif']['status'] ?? null, 'normal');
$r = cdot_eval(str_replace('Is Home: true', 'Is Home: false', $lif)); t('Is Home false 는 요주의', $r['lif']['status'] ?? null, 'warning');
$fo = "c::*> storage failover show -instance\n\n                                            Node: c-01\n                               Takeover Possible: true\n                               State Description: Connected to c-02\n                           Auto Giveback Enabled: false\n";
$r = cdot_eval($fo); t('Takeover 가능 + Connected = 정상', $r['failover']['status'] ?? null, 'normal');
$r = cdot_eval(str_replace('Takeover Possible: true', 'Takeover Possible: false', $fo)); t('Takeover Possible false = 위험', $r['failover']['status'] ?? null, 'critical');

echo "[5] 볼륨: vol show 와 df 에 같은 볼륨이 있어도 한 번만\n";
$v = "c::*> vol show\nVserver   Volume       Aggregate    State      Type       Size  Available Used%\n--------- ------------ ------------ ---------- ---- ---------- ---------- -----\nsvm01     mdata01      aggr1        online     RW         40TB     2.40TB   94%\n\nc::*> df -g\nFilesystem               total       used      avail capacity  Mounted on                 Vserver\n/vol/mdata01/          40960GB    38500GB     2460GB      94%  /mdata01                   svm01\n";
$P = parse_text($v); t('mdata01 한 번', count(array_filter($P['volumes'], function ($x) { return $x['name'] === 'mdata01'; })), 1);

echo "[6] 보고서 포함 항목: 기본은 항상 포함, 고른 순서는 보고서 > 고객 기본 > 처음 기본\n";
$av = ['cover' => 0, 'history' => 0, 'visual' => 0, 'health' => 0, 'aggr' => 0, 'criteria' => 0, 'scope' => 0, 'cmd:df' => 2];
$pick = function ($items, $k) { foreach ($items as $i) if ($i['key'] === $k) return $i; return null; };
// 2026-12-11 사용자 지시로 공용 점검보고서의 표지·점검 이력·운영 건전성 평가·로그 분석 진단은 기본(뺄 수 없음)이 됨 → 고르기 규칙은 판정 기준·점검 범위로 확인
$it = inc_resolve('regular', ['PM'], 2, ['on' => [], 'off' => ['aggr', 'scope']], ['on' => ['scope'], 'off' => ['info', 'criteria', 'cover']], $av, ['cdot']);
t('점검 정보는 빼도 항상 포함', $pick($it, 'info')['on'], true);
t('보고서에서 뺀 판정 기준', [$pick($it, 'criteria')['on'], $pick($it, 'criteria')['src']], [false, 'report']);
t('보고서 선택이 고객 기본보다 먼저', [$pick($it, 'scope')['on'], $pick($it, 'scope')['src']], [true, 'report']);
t('공용 점검보고서: 표지는 보고서에서 빼도 기본으로 들어감 (2026-12-11)', [$pick($it, 'cover')['on'], $pick($it, 'cover')['src']], [true, 'locked']);
t('고객 기본으로 뺀 항목', [$pick($it, 'aggr')['on'], $pick($it, 'aggr')['src']], [false, 'customer']);
t('로그에 없는 명령어는 고를 수 없음', $pick($it, 'cmd:lif')['avail'], false);
t('이상이 있는 명령어는 판정 근거로 표시', [$pick($it, 'cmd:df')['basis'], $pick($it, 'cmd:df')['verdict']], [2, true]);
t('로그에 없으면 켜져 있어도 출력 안 함', inc_map($it)['cmd:lif'], false);
t('선택값 정리: 이상한 키 버림, on 이 off 보다 먼저', inc_sel_clean(['on' => ['cover', '<x>', 'cmd:df'], 'off' => ['cover', 'aggr']]), ['on' => ['cover', 'cmd:df'], 'off' => ['aggr']]);
t('점검 이력은 3년 전부터', history_from('2026-12-09'), '2023-12-09');
t('서명 일시: 실제 시각만', sign_when('2026-12-09 11:03'), '서명 일시 2026-12-09 11:03');
t('서명 일시: 없으면 날짜 빈칸', strpos(sign_when(''), '20') === false, true);

echo "[7] 포함 항목 순서: 체크한 순서대로 번호, 그 순서대로 출력\n";
$av2 = ['criteria' => 0, 'scope' => 0, 'visual' => 0, 'kpi' => 0, 'disks' => 0, 'aggr' => 0, 'vol' => 0, 'findings' => 0, 'cmd:df' => 0, 'cmd:aggr' => 0, 'health' => 0, 'cover' => 0];
$it = inc_resolve('regular', ['PM'], 2, null, ['on' => ['cover', 'health', 'kpi', 'aggr', 'visual', 'disks', 'cmd:df', 'cmd:aggr', 'scope'], 'off' => ['vol', 'criteria']], $av2, ['cdot']);
t('장비별 현황 번호 = 체크한 순서', [$pick($it, 'kpi')['no'], $pick($it, 'aggr')['no'], $pick($it, 'disks')['no']], [1, 2, 3]);
t('종합 구역은 따로 번호', [$pick($it, 'visual')['no'], $pick($it, 'scope')['no']], [1, 2]);
t('표지·종합 판정·필수 항목은 번호 없음', [$pick($it, 'cover')['no'], $pick($it, 'health')['no'], $pick($it, 'info')['no']], [0, 0, 0]);
t('끈 항목은 번호 없음', $pick($it, 'vol')['no'], 0);
$o = inc_order($it);
t('고른 순서대로 늘어놓기', inc_seq(['inc_order' => $o], ['disks', 'aggr', 'kpi', 'vol', 'findings']), ['kpi', 'aggr', 'disks', 'vol', 'findings']);
t('명령어 줄도 고른 순서', array_column(inc_sort_cmds([['id' => 'aggr'], ['id' => 'df']], $o), 'id'), ['df', 'aggr']);
$it = inc_resolve('regular', ['PM'], 2, null, ['on' => ['cover', 'health', 'visual', 'disks', 'aggr', 'findings'], 'off' => ['criteria', 'scope', 'kpi', 'vol', 'cmd:df', 'cmd:aggr']], $av2, ['cdot']);
t('목록 순서 그대로면 순서표 없음(기존 배치 유지)', inc_order($it), null);
t('점검 이력 표에 대상 장비 열 없음', HISTORY_HEAD, ['No.', '점검일', '구분', '점검자', '결과', '주요 내용']);

echo "[8] 현장 점검표 빈 양식: 칸 구성 정리, 저장 구성\n";
$bs = blank_spec_clean(['tables' => ['aggr' => ['cols' => ['Node', ' ', '사용률', ['x']], 'rows' => 999], 'vol' => ['cols' => [], 'rows' => 0], 'zzz' => ['cols' => ['a']]], 'extra' => [['title' => '교체 부품', 'cols' => ['부품명', '수량'], 'rows' => 2, 'each' => 1], ['title' => '', 'cols' => ['a']], ['title' => '칸 없음', 'cols' => []]]]);
t('칸 이름: 빈 이름은 버림', $bs['tables']['aggr']['cols'], ['Node', '사용률']);
t('빈 줄 수는 한도까지', $bs['tables']['aggr']['rows'], BLANK_MAX_ROWS);
t('칸을 안 주면 기본 칸', [$bs['tables']['vol']['cols'], $bs['tables']['vol']['rows']], [BLANK_TABLES['vol'][1], BLANK_TABLES['vol'][2]]);
t('모르는 표는 버림', isset($bs['tables']['zzz']), false);
t('추가 표: 제목·칸이 다 있는 것만', $bs['extra'], [['title' => '교체 부품', 'cols' => ['부품명', '수량'], 'rows' => 2, 'each' => true]]);
t('칸 수 한도', count(blank_cols(range(1, 30))), BLANK_MAX_COLS);
$ps = sheet_preset_clean(['inc' => ['aggr', 'disks', '<b>', 'cmd:df'], 'type' => 'xx']);
t('저장 구성: 고른 순서 유지, 이상한 키 버림', [$ps['inc'], $ps['type']], [['aggr', 'disks', 'cmd:df'], 'regular']);
$it = inc_resolve('sheet', ['PM'], 2, null, ['on' => ['aggr', 'disks'], 'off' => []], null, ['cdot']);
t('빈 양식: 로그가 없어도 고를 수 있고 고른 순서대로', [$pick($it, 'aggr')['avail'], $pick($it, 'aggr')['no'], $pick($it, 'disks')['no']], [true, 1, 2]);

echo "[9] 제출 회사: 다른 회사 이름으로 내는 문서\n";
$vd = ['id' => 3, 'name' => '(주)시험파트너', 'address' => '서울', 'tel' => '02-1', 'email' => 'svc@partner.example', 'logo' => null, 'is_active' => 1];
t('제출 회사 이름·주소', [company_for($vd)['name'], company_for($vd)['address'], company_for($vd)['other']], ['(주)시험파트너', '서울', true]);
t('다른 회사일 때 엔지니어 메일은 제출 회사 메일로', eng_for_vendor(['name' => '홍', 'phone' => '010', 'email' => 'a@datanex.kr'], $vd)['email'], 'svc@partner.example');
t('제출 회사 메일이 없으면 빈칸', eng_for_vendor(['name' => '홍', 'phone' => '010', 'email' => 'a@datanex.kr'], ['email' => '', 'tel' => ''] + $vd)['email'], '');
t('자사면 엔지니어 메일 그대로', eng_for_vendor(['name' => '홍', 'phone' => '010', 'email' => 'a@datanex.kr'], null)['email'], 'a@datanex.kr');
brand_set($vd); t('제출 회사 로고가 없으면 로고 파일 없음(이름 글자로)', [brand_now()['name'], logo_file()], ['(주)시험파트너', null]);
brand_set(null); t('자사면 DATANEX 로고 파일', substr((string)logo_file(), -14), 'logo_color.png');
t('로고 경로는 vendors 폴더 안만', vendor_logo_path(['logo' => '../x.png']), null);

echo "[10] 스캔 파일 관리\n";
if (!function_exists('scan_pages')) require_once "$api/inc/sign.php";
$tmp = sys_get_temp_dir() . '/mrs_scan_' . getmypid();
file_put_contents("$tmp.pdf", "%PDF-1.4\n1 0 obj<</Type/Pages/Count 3/Kids[2 0 R 3 0 R 4 0 R]>>endobj\n2 0 obj<</Type/Page/Parent 1 0 R>>endobj\n3 0 obj<</Type /Page /Parent 1 0 R>>endobj\n4 0 obj<</Type/Page>>endobj\n");
t('PDF 쪽수: 쪽 개체만 셉니다(Pages 는 빼고)', scan_pages("$tmp.pdf", 'pdf'), 3);
t('그림은 1쪽', scan_pages("$tmp.pdf", 'png'), 1);
file_put_contents("$tmp.x", 'not a pdf'); t('쪽을 세지 못하면 0(모름)', scan_pages("$tmp.x", 'pdf'), 0);
@unlink("$tmp.pdf"); @unlink("$tmp.x");
t('스캔 종류 이름', [SCAN_KINDS['sheet'], SCAN_KINDS['scan']], ['현장 점검표 스캔', '고객 서명본 (종이 스캔)']);

echo "[11] 현장 점검표: 장비별로 고른 로그\n";
t('고른 로그 풀기', sheet_pick_parse('12:5.6;13:;14:7'), [12 => [5, 6], 13 => [], 14 => [7]]);
t('고르지 않으면 빈 목록(기본 로그를 씀)', sheet_pick_parse(''), []);
t('숫자가 아닌 값은 버림', sheet_pick_parse("1:2 OR 1=1;x:3;4:9.9.0"), [4 => [9]]);

echo "[12] 서명받은 문서 → 고객 양식\n";
if (!function_exists('fb_spec_from_report')) foreach (['pdf', 'pdf_report', 'form_builder'] as $f) require_once "$api/inc/$f.php";
$it = function ($k, $on, $no = 0, $cmd = false) { return ['key' => $k, 'label' => $k, 'on' => $on, 'no' => $no, 'cmd' => $cmd]; };
[$sp, $skip] = fb_spec_from_report('regular', '정기점검 보고서', [$it('cover', true), $it('history', false), $it('eng_sign', true), $it('health', true), $it('criteria', true, 1), $it('scope', true, 2), $it('visual', true, 3),
    $it('vol', true, 1), $it('disks', true, 2), $it('aggr', false), $it('findings', true, 3), $it('kpi', true), $it('cmd:a1', true, 0, true), $it('cmd:a2', false, 0, true)]);
$ty = array_column($sp['sections'], 'type');
t('켠 항목만 섹션으로, 장비별 표는 고른 순서대로', $ty, ['cover', 'heading', 'kv', 'table', 'heading', 'health', 'visual', 'eq_start', 'volumes', 'disks', 'eq_end', 'findings', 'text', 'text', 'signature']);
t('값은 치환자로만 (고객 값이 굳지 않음)', [$sp['sections'][2]['rows'][0][1], $sp['sections'][12]['text']], ['{{customer_name}}', '{{diagnosis}}']);
t('엔지니어 서명은 설정만 옮김(이미지 없음)', end($sp['sections'])['engineer_sign'], true);
t('옮기지 못한 항목을 알려 줌', $skip, ['scope', 'kpi', '점검 명령어별 결과 1개']);
[$sp2] = fb_spec_from_report('regular', '정기점검 보고서', [$it('history', true)]);
t('점검 이력은 자동 누적 표로', [$sp2['sections'][0]['type'], !empty($sp2['sections'][0]['history'])], ['table', true]);

echo "[13] 워크플로 통합: 고객 표준 양식(여러 개)과 현장용 출력의 바탕\n";
$sp = sheet_preset_clean(['inc' => ['cover', 'vol', 'disks', 'bad key!'], 'off' => ['health', 'vol', 'kpi'], 'type' => 'special']);
t('저장한 양식: 켠 항목과 끈 항목(켠 것과 겹치면 뺌)', [$sp['inc'], $sp['off'], $sp['type']], [['cover', 'vol', 'disks'], ['health', 'kpi'], 'special']);
t('끈 항목이 있는 양식은 그대로 선택으로', std_form_sel($sp), ['on' => ['cover', 'vol', 'disks'], 'off' => ['health', 'kpi']]);
$old = std_form_sel(['inc' => ['cover', 'visual']]);
t('예전 양식(끈 목록 없음): 현장용 항목 중 안 켠 것만 끔, 보고서 전용 항목은 표준을 따름', [in_array('disks', $old['off'], true), in_array('memo', $old['off'], true), in_array('health', $old['off'], true), in_array('kpi', $old['off'], true)], [true, true, false, false]);
$ri = [['key' => 'info', 'locked' => true, 'on' => true, 'no' => 0], ['key' => 'cover', 'locked' => false, 'on' => true, 'no' => 0], ['key' => 'vol', 'locked' => false, 'on' => true, 'no' => 2], ['key' => 'disks', 'locked' => false, 'on' => true, 'no' => 1], ['key' => 'aggr', 'locked' => false, 'on' => false, 'no' => 0]];
t('현장용 출력의 바탕 = 점검 건의 포함 항목과 순서', sheet_sel_from_report($ri), ['on' => ['cover', 'disks', 'vol'], 'off' => ['aggr']]);
$si = inc_resolve('sheet', ['PM'], 1, sheet_sel_from_report($ri), null, null, ['cdot']); $sm = []; foreach ($si as $x) $sm[$x['key']] = [$x['on'], $x['no']];
t('점검 건 양식대로 현장용 항목이 켜지고 순서도 같음, 현장용 전용 항목은 기본값', [$sm['disks'], $sm['vol'], $sm['aggr'][0], $sm['memo'][0]], [[true, 1], [true, 2], false, true]);

echo "[14] 워크플로 통합: 스캔 자동 판독 (AI 제안 정리와 확인 후 반영)\n";
if (!function_exists('scan_read_clean')) require_once "$api/inc/scan_read.php";
$k1 = VISUAL_ITEMS[0][0]; $k2 = VISUAL_ITEMS[1][0]; $k3 = VISUAL_ITEMS[2][0];
$seqs = [['id' => 11, 'seq' => 1, 'model' => 'FAS8200', 'name' => 'SECRET-NAS-01', 'serial' => '999000111'], ['id' => 12, 'seq' => 2, 'model' => 'AFF-A300', 'name' => 'SECRET-NAS-02', 'serial' => '999000222']];
$ut = scan_read_user($seqs);
t('AI 에 보내는 글에는 장비 이름·일련번호가 없고 System 번호와 모델만 있음', [strpos($ut, 'SECRET') === false, strpos($ut, '999000') === false, strpos($ut, 'System 2 (모델 AFF-A300)') !== false], [true, true, true]);
$raw = "읽은 결과입니다.\n" . json_encode(['systems' => [['seq' => 1, 'items' => [$k1 => '정상', $k2 => '양호', 'bogus_key' => '정상', $k3 => ' 비정상 ']], ['seq' => 2, 'items' => [$k1 => 'N/A', $k2 => '']], ['seq' => 9, 'items' => [$k1 => '정상']]], 'memo' => ' 디스크 교체 예정 ', 'unread' => ['System 1 Fan', '', 7], 'no_table' => false], JSON_UNESCAPED_UNICODE) . "\n이상입니다.";
$cl = scan_read_clean($raw, $seqs);
t('보기에 없는 값은 빈칸, 모르는 항목·모르는 장비는 버림', [$cl['eq']['11'], $cl['eq']['12'], isset($cl['eq']['0']), count($cl['eq'])], [[$k1 => '정상', $k2 => '', $k3 => '비정상'], [$k1 => 'N/A', $k2 => ''], false, 2]);
t('읽은 칸 수·메모·못 읽은 칸 목록', [$cl['read'], $cl['memo'], $cl['unread'], $cl['no_table']], [3, '디스크 교체 예정', ['System 1 Fan'], false]);
$bad = false; try { scan_read_clean('표를 찾지 못했습니다', $seqs); } catch (Exception $e) { $bad = true; }
t('형식이 아닌 응답은 오류로 처리 (값을 지어내지 않음)', $bad, true);
list($mv, $mn) = scan_read_merge(['11' => [$k1 => '비정상', $k2 => '정상']], ['11' => [$k1 => '정상', $k2 => '', $k3 => '엉터리'], '12' => [$k1 => 'N/A'], '77' => [$k1 => '정상']], [11, 12]);
t('반영: 빈칸·틀린 값은 지금 값을 그대로 두고, 이 점검 건의 장비만 반영', [$mv, $mn], [['11' => [$k1 => '정상', $k2 => '정상'], '12' => [$k1 => 'N/A']], 2]);

echo "[15] 잠금: 최종 확정·발송·서명한 보고서는 읽기 전용\n";
if (!function_exists('report_locked')) require_once "$api/inc/sign.php";
t('작성 중·검토 중은 열려 있음', [report_locked(['status' => 'draft']), report_locked(['status' => 'review', 'sign_status' => 'wait'])], [false, false]);
t('최종 확정·발송은 잠김', [report_locked(['status' => 'completed']), report_locked(['status' => 'sent', 'sign_status' => null])], [true, true]);
t('고객 서명 완료는 상태와 상관없이 잠김', report_locked(['status' => 'review', 'sign_status' => 'done']), true);
$src = api_src($api); preg_match_all('/sign_lock_check\(/', $src, $mm);
t('바꾸는 경로는 모두 잠금 검사를 거침 (서명 받기 켜기 한 곳만 서명 잠금 검사)', [count($mm[0]), substr_count($src, 'report_lock_check(') >= 18, strpos($src, "'status' => 'review'], \$id); sign_reset") === false], [1, true, true]);

echo "[16] 진단 의견 문서 구조 (제목·번호·글머리·들여쓰기·표)\n";
if (!function_exists('diag_blocks')) require_once "$api/inc/diag_doc.php";
$dx = "[종합 판정]\n위험입니다.\n\n# 진단\n1. 첫째\n2) 둘째\n  - **단기**: 하위\n■ 조치\n**소제목**\n| A | B |\n|---|---|\n| 1 | 2 |\n끝";
$bl = diag_blocks($dx);
t('줄 종류를 제목·본문·번호·글머리·소제목·표로 읽음', array_column($bl, 't'), ['h1', 'p', 'gap', 'h1', 'ol', 'ol', 'ul', 'h2', 'h2', 'table', 'p']);
t('번호와 들여쓰기 단계, 표의 칸 (구분선 줄은 뺌)', [$bl[5]['n'], $bl[6]['lv'], $bl[9]['rows']], [2, 1, [['A', 'B'], ['1', '2']]]);
$pl = diag_plain($dx);
t('기호 없는 글: **, #, [ ], | 구분선이 남지 않음', [strpos($pl, '**'), strpos($pl, '#'), strpos($pl, '[종합'), strpos($pl, '---'), strpos($pl, '■ 종합 판정') === 0, strpos($pl, '   - 단기: 하위') !== false], [false, false, false, false, true, true]);
t('앞부분 강조 나누기', diag_lead('**단기(1개월)**: 정리합니다'), ['단기(1개월):', '단기(1개월): 정리합니다']);
t('빈 글은 빈 목록, 서식 없는 글은 본문 한 줄', [diag_blocks(''), diag_blocks('정상입니다.')], [[], [['t' => 'p', 'lv' => 0, 'text' => '정상입니다.']]]);
$js = js_src($api);
t('② AI 조언은 원문 그대로, ③ 진단 의견은 문서형 편집기', [strpos($js, 'aiReport('), strpos($js, '<div class="ai-box">${esc(R.ai_advice)}</div>') !== false, strpos($js, 'dxMount($("#diag")') !== false], [false, true, true]);

echo "[17] 보고서 목록은 전체 기간이 기본, 묶음 목록, 장비 화면은 로그 중심\n";
$src = api_src($api);
t('목록 화면 기본 기간은 전체, 장비 화면에는 보고서 삭제 버튼이 없고 [이 장비 보고서 보기]만 있음', [strpos($js, 'id === "rep" ? "all" : "3"') !== false, strpos($js, 'data-hrd'), strpos($js, 'data-eqrep="${h.id}"') !== false], [true, false, true]);
t('보고서 목록 응답에 장비와 사이트가 들어감 (사이트 = 장비의 소속 사이트, 정하지 않았으면 설치 위치, 없으면 고객 사이트)', [strpos($src, "\$r['equipments'] = \$eq[\$r['id']] ?? []; \$r['customer_site']") !== false, strpos($js, '(e && e.site) || r.customer_site || "사이트 미지정"') !== false], [true, true]);
t('묶는 기준 네 가지와 같은 묶음 안의 이전·다음', [strpos($js, '[["eq", "장비별"], ["ym", "시점별"], ["cust", "고객별"], ["flat", "묶지 않음"]]') !== false, strpos($js, 'id="pv-prev"') !== false, strpos($js, 'function eqLogMonths(ls)') !== false], [true, true, true]);
t('잠긴 보고서 삭제는 관리자만 (삭제 경로의 잠금 검사 유지)', strpos($src, "if (report_locked(\$r) && !is_admin_u(\$me)) fail('최종 확정·발송·서명한 보고서는 관리자만 삭제할 수 있습니다.', 403);") !== false, true);

echo "[18] 점검 이력 넣는 과정\n";
$src = api_src($api); $inc = file_get_contents("$api/inc/include.php"); $js = js_src($api);
t('확정 전 이번 점검 메모 줄(wait)은 이력 목록·건수에 안 나오고, 최종 확정 때 자동 줄이 됨', [strpos($inc, "WHERE h.site_id=? AND h.src<>'wait'") !== false, strpos($inc, "\$d + ['src' => 'auto', 'site_id' => \$site['id'], 'updated_at' => now()]") !== false, strpos($src, "DELETE FROM mrs_inspect_history WHERE report_id=? AND src='wait'") !== false], [true, true, true]);
t('이번 점검 주요 내용 저장은 잠금 검사를 거치고, 점검 건 이력 경로가 있음. 여러 줄 넣기(일괄)는 없음', [(bool)preg_match("#reports/\\(\\\\d\\+\\)/history-note'.{0,120}report_lock_check#s", $src), strpos($src, "history/bulk"), strpos($src, "'reports/(\\d+)/history'") !== false], [true, false, true]);
t('점검 건 화면에 이력 카드, 여러 줄 붙여 넣기 화면은 없음', [strpos($js, '${histCard(R)}') !== false, strpos($js, 'historyBulk'), strpos($js, 'hxParse'), strpos($js, 'id="hx-cur-note"') !== false], [true, false, false, true]);

echo "[19] 사이트별 점검 이력 대장\n";
$lib = file_get_contents("$api/lib.php");
t('사이트 표와 장비·이력 줄·점검 건의 site_id, 기존 이력은 기본 대장으로 옮김', [strpos($lib, 'CREATE TABLE IF NOT EXISTS mrs_site') !== false, strpos($lib, "\$add['mrs_equipment']['site_id'] = 'INT'; \$add['mrs_report']['site_id'] = 'INT'; \$add['mrs_inspect_history'] = ['site_id' => 'INT'];") !== false,
    strpos($lib, 'UPDATE mrs_inspect_history SET site_id=? WHERE customer_id=? AND site_id IS NULL') !== false, strpos($lib, 'DELETE FROM mrs_inspect_history')], [true, true, true, false]);
t('사이트 경로: 목록·만들기·고치기·지우기, 대장 줄 보기·넣기', array_map(function ($x) use ($src) { return strpos($src, $x) !== false; }, ["route('GET', 'customers/(\\d+)/sites'", "route('POST', 'customers/(\\d+)/sites'", "route('PUT', 'sites/(\\d+)'", "route('DELETE', 'sites/(\\d+)'", "route('GET', 'sites/(\\d+)/history'", "route('POST', 'sites/(\\d+)/history'"]), [true, true, true, true, true, true]);
t('이력 줄이나 점검 건이 있는 사이트는 지울 수 없음', [strpos($src, '줄이 있어 지울 수 없습니다') !== false, strpos($src, '이 대장을 쓰는 점검 건이') !== false], [true, true]);
t('점검 건의 대장 바꾸기는 잠금 검사를 거치고, 그 점검 건의 줄도 같이 옮김', [(bool)preg_match("#reports/\\(\\\\d\\+\\)/site'.{0,120}report_lock_check#s", $src), strpos($inc, 'UPDATE mrs_inspect_history SET site_id=? WHERE report_id=?') !== false], [true, true]);
t('대장은 장비의 소속 사이트로 자동 선택, 섞였거나 없으면 첫 대장, 하나도 없으면 기본 대장을 만듦', [strpos($inc, 'return count($ids) === 1 ? site_get($ids[0]) : site_default($cid, $create);') !== false, strpos($inc, "'name' => '기본'") !== false], [true, true]);
t('화면: 점검 시작 4단계 대장 칸과 과거 이력 먼저 넣기 물음, 장비 창의 소속 사이트, 점검 건 카드의 대장 고르기', [strpos($js, 'id="wz-site-sel"') !== false, strpos($js, '과거 점검 이력을 먼저 넣을까요?') !== false, strpos($js, '["site_id", sites.length ? "소속 사이트 (점검 이력 대장)"') !== false, strpos($js, 'id="hx-site"') !== false], [true, true, true, true]);

require_once "$api/inc/worklog.php"; require_once "$api/inc/incident.php";
echo "[작업 일지 v31] 분류 여섯 가지, 날짜 확인, 설치일 나이, 달별 표 (사용자 결정 2026-12-09)\n";
// v37 (사용자 지시 2026-12-10 "정기점검,특별점검을 별도 분류로"): 여섯 가지에 정기점검·특별점검을 더해 여덟 가지. 처음 여섯 가지와 순서는 그대로
t('분류는 장애지원·작업지원·원격지원·부품교체·메일대응·기타 여섯 가지에 정기점검·특별점검을 더함 (v37)', [array_values(array_diff_key(WL_KINDS, ['regular' => 1, 'special' => 1])), array_values(WL_KINDS)], [['장애지원', '작업지원', '원격지원', '부품교체', '메일대응', '기타'], ['장애지원', '작업지원', '원격지원', '부품교체', '메일대응', '정기점검', '특별점검', '기타']]);
t('모르는 분류는 빈칸', [wl_kind('fault'), wl_kind('전화'), wl_kind('')], ['fault', '', '']);
t('날짜: YYYY-MM-DD 만', [wl_date('2026-12-09'), wl_date('2026-13-01'), wl_date('2026-02-30'), wl_date('12/09/2026'), wl_date('')], ['2026-12-09', '', '', '', '']);
t('일시: 화면의 T 형식과 초 없는 값', [wl_datetime('2026-12-09T14:30'), wl_datetime('2026-12-09 14:30:05'), wl_datetime('2026-12-09 24:00'), wl_datetime('어제')], ['2026-12-09 14:30:00', '2026-12-09 14:30:05', '', '']);
t('설치일 나이: 7년 9개월 미만은 달을 내림', [wl_age_text('2019-03-11', '2026-12-09'), wl_age_text('2019-03-11', '2026-12-11'), wl_age_text('2026-12-01', '2026-12-09'), wl_age_text('2024-12-09', '2026-12-09')], ['7년 8개월', '7년 9개월', '0개월', '2년']);
t('설치일을 모르거나 오늘보다 뒤면 빈칸 (추정하지 않음)', [wl_age_text('', '2026-12-09'), wl_age_text(null, '2026-12-09'), wl_age_text('2027-01-01', '2026-12-09')], ['', '', '']);
t('기간의 달 목록', wl_months('2026-11-15', '2027-02-01'), ['2026-11', '2026-12', '2027-01', '2027-02']);
$mt = wl_month_table([['mo' => '2026-11', 'kind' => 'fault', 'n' => 2], ['mo' => '2026-11', 'kind' => 'mail', 'n' => 1], ['mo' => '2027-01', 'kind' => 'etc', 'n' => 4], ['mo' => '2025-01', 'kind' => 'work', 'n' => 9], ['mo' => '2026-12', 'kind' => 'zzz', 'n' => 9]], '2026-11-01', '2027-01-31');
t('달별 표: 기록 없는 달도 0 으로 나오고, 기간 밖과 모르는 분류는 세지 않음', array_map(function ($m) { return [$m['month'], $m['fault'], $m['mail'], $m['etc'], $m['total']]; }, $mt), [['2026-11', 2, 1, 0, 3], ['2026-12', 0, 0, 0, 0], ['2027-01', 0, 0, 4, 4]]);
[$w, $pp] = wl_where(['from' => '2026-01-01', 'to' => '잘못', 'customer_id' => '3', 'kind' => 'part', 'q' => '디스크', 'user_id' => '0']);
t('조회 조건: 틀린 값은 빼고, 값은 모두 자리표로 넘김', [$w, $pp], [' WHERE w.is_auto=0 AND w.work_at>=? AND w.customer_id=? AND w.kind=? AND (w.body LIKE ? ESCAPE \'!\' OR c.name LIKE ? ESCAPE \'!\' OR e.name LIKE ? ESCAPE \'!\')', ['2026-01-01 00:00:00', 3, 'part', '%디스크%', '%디스크%', '%디스크%']]);
$wsrc = file_get_contents("$api/inc/worklog.php"); $lib = file_get_contents("$api/lib.php"); $js = js_src($api);
t('쓰기·수정·삭제는 작업 일지 권한, 조회·통계는 고객 조회 권한', [substr_count($wsrc, "need('worklog.write')"), strpos($wsrc, "route('GET', 'worklog', function () {\n        need('customer.view')") !== false], [3, true]);
t('엔지니어·팀장·관리자는 작업 일지 권한이 있고 조회자는 없음', [in_array('worklog.write', role_defaults()['engineer'], true), in_array('worklog.write', role_defaults()['manager'], true), in_array('worklog.write', role_defaults()['admin'], true), in_array('worklog.write', role_defaults()['viewer'], true)], [true, true, true, false]);
t('지우거나 고치면 감사 기록에 예전 내용이 남음', [strpos($wsrc, "audit('worklog.delete'") !== false, strpos($wsrc, "예전 내용: ") !== false], [true, true]);
t('작업 일지는 보고서 표를 건드리지 않음 (잠긴 보고서를 바꾸는 길 없음)', (bool)preg_match('/(UPDATE|DELETE FROM|INSERT INTO)\s+mrs_report|upd\(\'mrs_report|ins\(\'mrs_report/', $wsrc), false);
t('스키마 v31: 작업 일지 표와 장비 설치일, 새로 설치할 때도 빠진 열을 채움', [SCHEMA_V >= 31, strpos($lib, 'CREATE TABLE IF NOT EXISTS mrs_worklog') !== false, strpos($lib, "\$add['mrs_equipment']['installed_at']") !== false, substr_count($lib, '$addCols();')], [true, true, true, 2]);
t('화면: 작업 일지 대분류 메뉴(기록 추가·기록 조회·통계)와 장비 설치일 칸', [strpos($js, '["작업 일지", I.tool, ["wlnew", "incidents", "overdue", "worklog", "wlstats"]]') !== false, strpos($js, '["installed_at", "설치일') !== false], [true, true]);

echo "[장애 건 · 벤더 케이스 v32] 진행 중·완료, NetApp 케이스 상태, 7일 넘게 멈춘 케이스 (사용자 결정 2026-12-09)\n";
t('케이스 상태 여섯 가지, 벤더는 NetApp 하나, 멈춘 기준 7일', [array_values(CASE_STATUS), CASE_VENDOR, CASE_STALE_DAYS, array_values(INC_STATUS)], [['열림', '벤더 대기', '고객 대기', '부품 대기', '해결', '종료'], 'NetApp', 7, ['진행 중', '완료']]);
t('걸린 시간 글자', [inc_span_text(0), inc_span_text(59), inc_span_text(3600), inc_span_text(5400), inc_span_text(86400), inc_span_text(90000 + 86400), inc_span_text(null), inc_span_text(-5)], ['0분', '0분', '1시간', '1시간 30분', '1일', '2일 1시간', '', '']);
t('걸린 시간: 끝이 시작보다 앞이거나 값이 틀리면 모름', [inc_span('2026-12-01 10:00:00', '2026-12-01 12:30:00'), inc_span('2026-12-02 10:00:00', '2026-12-01 10:00:00'), inc_span('', '2026-12-01 10:00:00')], [9000, null, null]);
t('멈춘 케이스: 7일까지는 아니고 8일째부터', [case_stale(['status' => 'vendor', 'status_at' => '2026-12-02 09:00:00'], '2026-12-09'), case_stale(['status' => 'vendor', 'status_at' => '2026-12-01 09:00:00'], '2026-12-09')], ['', '8일째 그대로']);
t('멈춘 케이스: 다음 확인일이 지나면 바로, 오늘이 확인일이면 아님', [case_stale(['status' => 'part', 'status_at' => '2026-12-08 09:00:00', 'next_check' => '2026-12-08'], '2026-12-09'), case_stale(['status' => 'part', 'status_at' => '2026-12-08 09:00:00', 'next_check' => '2026-12-09'], '2026-12-09')], ['확인일 지남 (2026-12-08)', '']);
t('해결·종료한 케이스는 멈춘 케이스로 세지 않음', [case_stale(['status' => 'solved', 'status_at' => '2026-01-01 09:00:00'], '2026-12-09'), case_stale(['status' => 'closed', 'status_at' => '2026-01-01 09:00:00', 'next_check' => '2026-01-02'], '2026-12-09')], ['', '']);
t('멈춘 기준 일수를 바꾸면 그 일수로 판단', [case_stale(['status' => 'open', 'status_at' => '2026-12-05 09:00:00'], '2026-12-09', 3), case_stale(['status' => 'open', 'status_at' => '2026-12-05 09:00:00'], '2026-12-09', 7)], ['4일째 그대로', '']);
t('장애 건 제목은 내용의 첫 줄, 100자까지', [inc_title_from("디스크 2개 장애\r\n고객 전화로 접수"), mb_strlen(inc_title_from(str_repeat('가', 150))), inc_title_from('')], ['디스크 2개 장애', 100, '']);
$isrc = file_get_contents("$api/inc/incident.php"); $db = file_get_contents(dirname($api) . '/database.sql');
t('장애 건·케이스를 만들고 고치고 닫고 지우는 길은 모두 작업 일지 권한', [substr_count($isrc, "route('P") + substr_count($isrc, "route('DELETE'"), substr_count($isrc, "need('worklog.write')")], [13, 11]); // v37: 문서를 건에 붙이고 떼는 길 하나(보고서 수정 권한 + 잠금 확인)가 늘어 길은 12. v38: 건의 장비 고치기 길 하나(작업 일지 권한)가 늘어 13, 11 // v35: 의견 달기·지우기 두 길이 늘어 10. v36: 의견 읽음 표시 길 하나는 조회 권한(자기 읽음만 남기고 건·의견은 안 바뀜)이라 길은 11, 작업 일지 권한은 10
// v37: 지원 건이 보고서 표에 쓰는 것은 '어느 건에 붙었는지'(incident_id) 한 칸뿐. 내용·상태는 건드리지 않고, 이미 만든 문서의 연결을 바꾸는 길은 잠금 확인을 거침
preg_match_all('/(?:UPDATE|DELETE FROM|INSERT INTO)\s+mrs_report\b|upd\(\'mrs_report\'[^;]*;|ins\(\'mrs_report\'[^;]*;/', $isrc, $mw);
t('장애 건·케이스는 보고서 표에서 연결 칸(incident_id)만 쓰고 내용은 건드리지 않음 (잠긴 보고서를 바꾸는 길 없음)', [count($mw[0]) > 0, array_values(array_filter($mw[0], function ($x) { return !preg_match('/^upd\(\'mrs_report\', \[\'incident_id\' => [^,\]]+\], \$(rid|r\[\'id\'\])\);$/', $x); })), (bool)preg_match('/route\(\'PUT\', \'reports\/\(\\\\d\+\)\/incident\'.{0,120}report_lock_check\(\$r\)/s', $isrc)], [true, [], true]);
t('열린 케이스가 있으면 장애 건을 완료하지 못하고, 케이스 종료에는 원인·조치가 필요', [strpos($isrc, '409') !== false, (bool)preg_match('/cause.{0,200}action/s', $isrc)], [true, true]);
t('자동으로 남는 줄(케이스 열림·상태 바뀜)은 조회·통계에서 세지 않음', [strpos($wsrc, 'w.is_auto=0') !== false, strpos($isrc, "'is_auto' => 1") !== false], [true, true]);
t('스키마 v32: 장애 건·벤더 케이스 표와 자동 줄 표시', [SCHEMA_V >= 32, strpos($lib, 'CREATE TABLE IF NOT EXISTS mrs_incident') !== false, strpos($lib, 'CREATE TABLE IF NOT EXISTS mrs_vendor_case') !== false, strpos($db, 'mrs_incident') !== false, strpos($db, 'mrs_vendor_case') !== false, strpos($db, 'is_auto') !== false], [true, true, true, true, true, true]);

echo "[오래된 장비 · 기간 보고] 설치일 기준, 모르면 판단하지 않음 (사용자 결정 2026-12-09)\n";
t('오래된 장비: 설치일에서 꽉 찬 햇수가 기준 이상', [wl_is_old('2021-12-09', 5, '2026-12-09'), wl_is_old('2021-12-10', 5, '2026-12-09'), wl_is_old('2018-01-01', 7, '2026-12-09'), wl_is_old('2024-01-01', 0, '2026-12-09')], [true, false, true, true]);
t('설치일을 모르거나 틀리면 오래된 장비로 세지 않음 (추정하지 않음)', [wl_is_old('', 0, '2026-12-09'), wl_is_old(null, 5, '2026-12-09'), wl_is_old('2019', 5, '2026-12-09'), wl_is_old('2027-01-01', 0, '2026-12-09')], [false, false, false, false]);
t('평균 걸린 시간: 완료한 건만, 없으면 빈칸', [inc_avg_span([3600, 7200]), inc_avg_span([null, 86400]), inc_avg_span([]), inc_avg_span([null])], ['1시간 30분', '1일', '', '']);
t('오래된 장비·통계·기간 보고는 조회 권한으로 보고, 자료를 바꾸지 않음', [strpos($wsrc, "route('GET', 'worklog/old', function () { need('customer.view')") !== false, strpos($wsrc, "route('GET', 'worklog/report', function () {\n        \$me = need('customer.view')") !== false, substr_count($wsrc, "need('worklog.write')")], [true, true, 3]);
t('기간 보고는 내부용 표시와 감사 기록을 남김', [strpos($wsrc, "'작업 일지 기간 보고'") !== false, strpos($wsrc, "audit('worklog.report'") !== false, substr_count($wsrc, "'내부용 · '") >= 2], [true, true, true]);
t('화면: 통계에 기간 보고 엑셀', [strpos($js, 'worklog/report?') !== false], [true]);

echo "[작업 일지 v33] 사진 붙이기, 멈춘 케이스 알림 메일, 붙여 넣기 자동 채움, 오프라인 임시 저장 (사용자 지시 2026-12-10)\n";
require_once "$api/inc/wlextra.php";
t('사진: 긴 변이 1920 을 넘으면 비율을 지켜 줄이고 작으면 그대로', [wl_photo_fit(4000, 3000), wl_photo_fit(3000, 4000), wl_photo_fit(800, 600), wl_photo_fit(1920, 1080), wl_photo_fit(0, 0)], [[1920, 1440], [1440, 1920], [800, 600], [1920, 1080], [1, 1]]);
t('사진: 보관 경로는 worklog/년월/ 아래 jpg·png 만 (다른 경로는 열지 않음)', [wl_file_path(['stored_path' => 'worklog/202612/w1_10084300_ab12cd34.jpg']) !== null, wl_file_path(['stored_path' => '../config.php']), wl_file_path(['stored_path' => 'worklog/202612/../../config.php']), wl_file_path(['stored_path' => 'worklog/202612/a.php'])], [true, null, null, null]);
$ck = [['id' => 1, 'status' => 'vendor', 'status_at' => '2026-12-01 09:00:00', 'stale_mailed_at' => null], ['id' => 2, 'status' => 'vendor', 'status_at' => '2026-12-05 09:00:00', 'stale_mailed_at' => null],
    ['id' => 3, 'status' => 'part', 'status_at' => '2026-11-01 09:00:00', 'stale_mailed_at' => '2026-12-05 08:00:00'], ['id' => 4, 'status' => 'part', 'status_at' => '2026-11-01 09:00:00', 'stale_mailed_at' => '2026-12-03 08:00:00'],
    ['id' => 5, 'status' => 'solved', 'status_at' => '2026-01-01 09:00:00', 'stale_mailed_at' => null], ['id' => 6, 'status' => 'open', 'status_at' => '2026-12-09 09:00:00', 'next_check' => '2026-12-09', 'stale_mailed_at' => null]];
$pk = case_remind_pick($ck, '2026-12-10');
t('알림: 멈춘 케이스만, 알린 지 7일이 안 된 것은 빼고, 해결한 것은 빼고', array_column($pk, 'id'), [1, 4, 6]);
t('알림: 왜 멈췄는지 함께', array_column($pk, 'stale_why'), ['9일째 그대로', '39일째 그대로', '확인일 지남 (2026-12-09)']);
$wx = file_get_contents("$api/inc/wlextra.php"); $idx = api_src($api);
t('알림: 받는 사람은 내부 사용자(담당자·케이스를 연 사람, 없으면 관리자)뿐이고 고객 담당자 표는 읽지 않음', [strpos($wx, 'FROM mrs_user') !== false, strpos($wx, 'mrs_customer_contact') === false, strpos($wx, '고객에게는 가지 않습니다') !== false], [true, true, true]);
t('알림: 하루 첫 요청 뒤에 돌고, 설정으로 끌 수 있음', [strpos($idx, 'case_remind_due()') !== false, strpos($idx, 'case_remind_run()') !== false, isset(SETTING_FIELDS['wl_stale_mail']), isset(SETTING_FIELDS['wl_stale_days']), array_keys(SETTING_OPTIONS['wl_stale_mail'])], [true, true, true, true, ['on', 'off']]);
$mail = "NetApp Technical Support Case Number: 2009912345 has been updated.\nPriority: P2\nRMA Number: 8001234999\nCarrier: DHL  Tracking Number: 1234567890\nSerial 721912000123";
t('붙여 넣기: 이름표가 붙은 값을 찾음', wl_paste_rule($mail), ['case_no' => '2009912345', 'priority' => 'P2', 'rma_no' => '8001234999', 'tracking_no' => '1234567890']);
t('붙여 넣기: 이름표 없는 숫자(시리얼·전화)는 채우지 않음', wl_paste_rule("시리얼 721912000123, 전화 0212345678, 2009912345 참고"), ['case_no' => '', 'priority' => '', 'rma_no' => '', 'tracking_no' => '']);
t('붙여 넣기: 한글 이름표와 여러 꼴', [wl_paste_rule('케이스 번호: 2009900001')['case_no'], wl_paste_rule('Case #2009900002 opened')['case_no'], wl_paste_rule('우선순위 3')['priority'], wl_paste_rule('Severity: S1')['priority'], wl_paste_rule('운송장 번호: 6012-3456-7890')['tracking_no'], wl_paste_rule('case 12345')['case_no'], wl_paste_rule('SP1 업데이트')['priority']], ['2009900001', '2009900002', 'P3', 'P1', '6012-3456-7890', '', '']);
t('붙여 넣기: AI 가 준 값은 글에 그대로 있을 때만 받아들임', wl_paste_verify(['case_no' => '2009955555', 'rma_no' => '9999999999', 'tracking_no' => 'JD014600006281', 'priority' => 'P1'], 'Case 2009955555 shipped, tracking JD014600006281.'), ['case_no' => '2009955555', 'priority' => '', 'rma_no' => '', 'tracking_no' => 'JD014600006281']);
t('붙여 넣기: 긴 숫자의 일부만 맞는 값은 버림', wl_paste_verify(['case_no' => '2009955555'], 'ref 12009955555999')['case_no'], '');
t('붙여 넣기: "AI 사용 안 함" 고객의 글은 AI 로 보내지 않고, 찾은 값을 저장하지는 않음', [strpos($wx, "SELECT ai_off FROM mrs_customer") !== false, (bool)preg_match("/route\('POST', 'worklog\/paste'[^\n]*(ins\(|upd\()/", $wx)], [true, false]);
t('사진·붙여 넣기·알림 시험은 쓰기 권한(알림 시험은 설정 권한), 사진 보기와 오프라인 목록은 로그인한 사람만', [substr_count($wx, "need('worklog.write')"), substr_count($wx, "need('settings.manage')"), substr_count($wx, "need('customer.view')"), substr_count($wx, "route(")], [5, 1, 1, 7]); // v39: 붙임의 장비 정하기·바꾸기 길 하나가 늘어남 (쓰기 권한 + 로그 업로드 권한)
t('두 번 올리기 막기: 같은 표(client_key)로 다시 오면 먼저 올린 기록을 돌려줌', [strpos($wsrc, "SELECT id FROM mrs_worklog WHERE client_key=?") !== false, strpos($wsrc, "'duplicate' => true") !== false], [true, true]);
t('기록을 지우면 붙은 사진도 지우고, 보고서 표는 건드리지 않음', [strpos($wsrc, 'wl_files_purge($id)') !== false, (bool)preg_match('/(UPDATE|DELETE FROM|INSERT INTO)\s+mrs_report|upd\(\'mrs_report|ins\(\'mrs_report/', $wx)], [true, false]);
t('스키마 v33: 사진 표, 두 번 올리기 막는 칸, 알림 보낸 때 칸', [SCHEMA_V >= 33, strpos($lib, 'CREATE TABLE IF NOT EXISTS mrs_worklog_file') !== false, strpos($lib, "\$add['mrs_worklog']['client_key']") !== false, strpos($lib, "'stale_mailed_at' => 'VARCHAR(19)'") !== false, strpos($db, 'mrs_worklog_file') !== false, strpos($db, 'client_key') !== false, strpos($db, 'stale_mailed_at') !== false], [true, true, true, true, true, true, true]);
t('화면: 사진 붙이기, 임시 저장함, 붙여 넣기, 오프라인에서도 기록 추가, 오래된 장비 조회 처음 값 5년', [strpos($js, 'id="wl-ph"') !== false, strpos($js, 'const WLQ = {') !== false, strpos($js, 'id="in-paste"') !== false, strpos($js, 'r[0] === "wlnew" && !S.standalone') !== false, strpos($wsrc, "isset(\$_GET['years']) ? (int)\$_GET['years'] : 5") !== false], [true, true, true, true, true]);

echo "[작업 일지 화면 고침] 고객 찾기, 분류 한 줄, 장비 목록, 메뉴 순서 (사용자 지시 2026-12-10)\n";
$css = file_get_contents(dirname($api) . '/assets/app.css'); $xsrc = file_get_contents("$api/inc/wlextra.php");
t('메뉴: 기록 추가 · 지원 건 · 기록 조회 · 통계 순서이고 오래된 장비 메뉴는 없음', [strpos($js, '["작업 일지", I.tool, ["wlnew", "incidents", "overdue", "worklog", "wlstats"]]') !== false, strpos($js, 'wlold') === false, strpos($js, 'async function pageWlOld') === false, strpos($js, '["wlnew", "기록 추가"') < strpos($js, '["incidents", "지원 건') && strpos($js, '["incidents", "지원 건') < strpos($js, '["worklog", "기록 조회"') && strpos($js, '["worklog", "기록 조회"') < strpos($js, '["wlstats", "통계 · 기간 보고"')], [true, true, true, true]);
t('오래된 장비: 메뉴만 없애고 설치일 칸과 조회 길은 남김', [strpos($wsrc, "route('GET', 'worklog/old'") !== false, strpos($js, '["installed_at", "설치일') !== false, strpos($lib, "\$add['mrs_equipment']['installed_at']") !== false], [true, true, true]);
t('고객 고르기: 검색 칸이 먼저, 아래에 정 담당·부 담당·전체', [strpos($js, 'id="wl-cq"') !== false, strpos($js, 'id="wl-cq"') < strpos($js, 'data-ct="${k}"'), strpos($js, '["main", `정 담당 ${nMain}`], ["sub", `부 담당 ${O.customers.length - nMain}`], ["all", `전체 ${O.customers.length}`]') !== false, strpos($js, 'id="wl-c"') === false], [true, true, true, true]);
t('정 담당은 담당 배정 표의 내 줄(kind=main)로만 가림, 나머지는 부', [strpos($wsrc, "SELECT customer_id FROM mrs_customer_assign WHERE kind='main' AND user_id=?") !== false, strpos($wsrc, "'main' => isset(\$main[(int)\$c['id']])") !== false, strpos($xsrc, "'main'") !== false], [true, true, true]);
t('장비 4대 이상은 목록, 3대까지는 단추', [strpos($js, 'eqs.length >= 4') !== false, strpos($js, 'wl-eqlist') !== false, strpos($css, '.wl-eqlist') !== false], [true, true, true]);
t('분류 6개는 한 줄, 내용 칸은 넓게', [(bool)preg_match('/\.wl-kinds\s*\{[^}]*grid-template-columns:\s*repeat\(6,/', $css), (bool)preg_match('/#wl-body\s*\{[^}]*min-height:\s*190px/', $css)], [true, true]);

echo "[장비 동기화] CMS·PMS 표는 읽기만 (2026-12-16 사용자 지시 \"기준은 pms데이타가 주 데이타\" → 2026-12-19 CMS 고객장비운용현황, 운영 DB 는 표를 더하기만)\n";
$all = api_src($api) . file_get_contents("$api/lib.php"); foreach (glob("$api/inc/*.php") as $f) $all .= file_get_contents($f);
t('MRS 코드 어디에도 pms_ 표를 쓰거나 바꾸는 SQL 이 없음 (INSERT·UPDATE·DELETE·ALTER·DROP)', preg_match_all('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM|ALTER\s+TABLE|DROP\s+TABLE)\s+[`"]?pms_/i', $all), 0);
$ps = file_get_contents("$api/routes/pms_sync.php");
t('장비 동기화 원본은 CMS 고객장비운용현황 하나 (예전 PMS 장비 표 고르기·칸 짝 맞추기·[MRS 연동] 줄 잇기·PMS 사이트 이름으로 센터 만들기 코드가 남지 않음(2.1.2 부터 센터는 CMS 설치 사이트), 사용자 2026-12-19 "기존쓰레기가 남는 것이없도로 없애주기 바란다")',
    [strpos($ps, 'if ($t !== \'\' && $t !== CMS_SRC) fail(') !== false, (bool)preg_match('/pms_tables|PMS_EQ_FIELDS|pms_ident|pms_eq_guess|pms_site_id|pms_echo|\'echo\'/', $ps)], [true, false]);
$cj = file_get_contents("$api/../assets/js/customers.js") . file_get_contents("$api/../assets/js/sitesplit.js");
t('화면에도 예전 PMS 장비 연동 찌꺼기가 없음 (PMS 표 고르기·[MRS 연동] 표시·PMS 사이트 이름 칸)', (bool)preg_match('/pms_echo|d\.tables|d\.fields|pms_name|pms_site|CMS·PMS/', $cj), false);
$lb = file_get_contents("$api/lib.php");
t('2.1.1 정리(v47): 안 쓰는 열 pms_echo·mrs_site.pms_name 을 지우고 다시 만들지 않음, 예전 번호 장비 정리는 사람이 [동기화 실행] 때만(clean)', [strpos($lb, 'DROP COLUMN pms_echo') !== false, strpos($lb, 'DROP COLUMN pms_name') !== false, (bool)preg_match("/'pms_echo' =>|'pms_name' =>/", $lb), strpos($ps, "!\$cid && !empty(\$in['clean'])") !== false, strpos($ps, "if (\$dry || !\$clean) continue;") !== false], [true, true, false, true, true]);
preg_match_all('/^(.*)\n.*pms_eq_auto\(\);/m', api_src($api), $pa);
t('자동 동기화는 로그인·권한 확인(need) 다음 줄에서만 (고객 현황·대시보드·수집기 목록·센터별 장비 배분 4곳)', [count($pa[1]), count(array_filter($pa[1], function ($l) { return strpos($l, 'need(') !== false; }))], [4, 4]);
$sp = file_get_contents("$api/routes/site_split.php");
t('센터(사이트)별 장비 배분 길이 index.php 목록에 있고, 새 표 없이 기존 사이트(mrs_site)와 장비 소속(site_id)만 씀', [in_array('site_split', api_route_files($api), true), (bool)preg_match('/pms_|CREATE TABLE/i', preg_replace('/pms_eq_(auto|ready)|pms_eq_id|pms_gone_at|pms_sync\.php/', '', $sp)), strpos($sp, 'mrs_site') !== false], [true, false, true]);
t('센터별 장비 배분 화면이 메뉴·화면 목록·sw.js·index.php 에 있고, 엔지니어 배치 화면은 없음 (사용자 2026-12-17 "엔지니어에게 배치보다…")', [strpos(file_get_contents("$api/../assets/js/nav.js"), 'sitesplit: pageSiteSplit') !== false, strpos(file_get_contents("$api/../sw.js"), '"sitesplit"') !== false, strpos(file_get_contents("$api/../index.php"), "'sitesplit'") !== false, is_file("$api/routes/site_assign.php") || is_file("$api/../assets/js/assign.js")], [true, true, true, false]);
t('2.1.3: CMS 거래처 표에 없는 설치 사이트는 사이트 이름 자체를 고객으로 (cms_site_key, v49) — 장비가 "고객을 잇지 못한 장비"로 빠지지 않음 (사용자 2026-12-19 "2.1.1하고 전혀 차이가 없다")', [strpos($ps, "\$id = 's:' . \$k; cms_virtual(") !== false, strpos($lb, "'cms_site_key' => 'VARCHAR(200)'") !== false, strpos($ps, "'cust_skip'") !== false, strpos($cj, '"cust_skip"') !== false], [true, true, true, true]);
t('PMS 장비 동기화 길이 index.php 목록에 있음', in_array('pms_sync', api_route_files($api), true), true);

echo "[코드 구조] 기능별 파일로 나눔 (사용자 지시 2026-12-10: 모듈화, 쓰레기 코드 정리)\n";
$rf = api_route_files($api); $onDisk = array_map(function ($p) { return basename($p, '.php'); }, glob("$api/routes/*.php")); sort($onDisk); $rs = $rf; sort($rs);
t('서버 길 파일: index.php 의 목록과 routes/ 폴더의 파일이 같음', [$rs, count($rf) >= 10], [$onDisk, true]);
t('서버 길 파일은 직접 열 수 없게 막음 (.htaccess, 파일 머리의 확인)', [is_file("$api/routes/.htaccess"), count(array_filter($rf, function ($r) use ($api) { return strpos(file_get_contents("$api/routes/$r.php"), "if (!function_exists('route'))") === false; }))], [true, 0]);
preg_match_all("/route\('([A-Z]+)', '([^']*)'/", api_src($api) . file_get_contents("$api/inc/worklog.php") . file_get_contents("$api/inc/incident.php") . file_get_contents("$api/inc/wlextra.php"), $rm, PREG_SET_ORDER);
$seen = []; $dup = []; foreach ($rm as $x) { $k = "$x[1] $x[2]"; if (isset($seen[$k])) $dup[] = $k; $seen[$k] = 1; }
t('같은 길을 두 번 등록한 곳이 없음', $dup, []);
$jf = js_files($api); $jd = array_map(function ($p) { return basename($p, '.js'); }, glob(dirname($api) . '/assets/js/*.js')); sort($jd); $js2 = $jf; sort($js2);
$sw = file_get_contents(dirname($api) . '/sw.js'); preg_match('/const JS = \[([^\]]+)\];/', $sw, $sm); $swl = array_map(function ($x) { return trim($x, ' "'); }, explode(',', $sm[1] ?? ''));
t('화면 파일: index.php 목록 = assets/js 폴더 = sw.js 목록, core 가 맨 앞이고 boot 가 맨 뒤', [$js2, $swl, $jf[0], end($jf), is_file(dirname($api) . '/assets/app.js')], [$jd, $jf, 'core', 'boot', false]);
$all = js_src($api); preg_match_all('/^(?:async )?function (\w+)/m', $all, $fm); $fc = array_count_values($fm[1]);
t('화면 파일끼리 같은 이름의 함수를 두 번 만들지 않음', array_keys(array_filter($fc, function ($c) { return $c > 1; })), []);
t('오프라인에서는 마지막에 받은 판을 먼저 쓰고, 없을 때만 설치 때 받아 둔 것', strpos($sw, 'caches.match(e.request).then((hit) => hit || caches.match(e.request, { ignoreSearch: true }))') !== false, true);

echo "[리뷰에서 고친 것] 2026-12-10 전체 코드 리뷰\n";
t('루트 애그리거트 판정은 한 곳 (aggr01 은 데이터)', [is_root_aggr('aggr01'), is_root_aggr('aggr0'), is_root_aggr('aggr0_node1'), is_root_aggr('data_root_x')], [false, true, true, false]);
t('IP 주소를 디스크 이름으로 읽지 않음', [preg_match('/(' . P_DISK . ')/', 'ip 10.1.2.3 failed'), preg_match('/(' . P_DISK . ')/', '1.0.11 broken'), preg_match('/(' . P_DISK . ')/', '0a.00.5 failed')], [0, 1, 1]);
t('PPT·엑셀에 못 넣는 제어 문자는 뺌', xe("a\x01b\x0Bc\td"), "abc\td");
t('경로·CRC 점검: 읽은 줄이 없으면 정상이라 하지 않음', [ck_diskpath([])[0], ck_ifstat(['no counters here'])[0]], ['info', 'info']);
$as = api_src($api);
t('확정한 보고서는 로그 수집 일시를 고쳐도 점검일이 바뀌지 않음', (bool)preg_match("/inspection_src,''\)<>'input' AND r\.status NOT IN \('completed','sent'\) AND COALESCE\(r\.sign_status,''\)<>'done'/", $as), true);
t('만든 보고서의 고객은 못 바꾸고, 보고서를 지우면 정정 기록 줄도 지움', [strpos($as, '만든 보고서의 고객은 바꿀 수 없습니다') !== false, strpos($as, "'mrs_sign_request', 'mrs_report_revision'] as \$t) q(\"DELETE FROM") !== false], [true, true]);
t('작업 일지·장애 건이 있는 고객은 지울 수 없음', (bool)preg_match('/mrs_worklog WHERE customer_id=\?.{0,400}계약 종료/s', $as), true);
t('AI 대화 기록은 칸 크기를 넘지 않게 오래된 것부터 뺌', strpos($as, 'strlen(je($chat)) > 60000') !== false, true);

echo "[작업 일지] 사진 · 관련 파일, 내용 칸 안내 글, 장애 조치별 파일 보기 (사용자 지시 2026-12-10)\n";
t('관련 파일 보관 경로: 받는 확장자만, 실행 파일·다른 폴더는 열지 않음', [wl_file_path(['stored_path' => 'worklog/202612/w1_10084300_ab12cd34.log']) !== null, wl_file_path(['stored_path' => 'worklog/202612/w1_10084300_ab12cd34.pdf']) !== null, wl_file_path(['stored_path' => 'worklog/202612/w1_10084300_ab12cd34.php']), wl_file_path(['stored_path' => 'worklog/202612/../../config.php']), isset(WL_FILE_EXT['php']), isset(WL_FILE_EXT['html']), isset(WL_FILE_EXT['exe'])], [true, true, null, null, false, false, false]);
$fo = function ($p) { return wl_file_out(['id' => 1, 'worklog_id' => 1, 'stored_path' => $p, 'original_name' => 'x', 'size_bytes' => 1, 'width' => 0, 'height' => 0, 'uploaded_name' => '', 'created_at' => '2026-12-10 09:00:00'])['kind']; };
t('붙은 것의 종류: 사진 / 글로 바로 보기 / PDF / 내려받기만', [$fo('worklog/202612/a.jpg'), $fo('worklog/202612/a.log'), $fo('worklog/202612/a.pdf'), $fo('worklog/202612/a.zip')], ['photo', 'text', 'pdf', 'file']);
t('화면: 내용 칸 안내 글, [사진 · 파일 붙이기], 장애 건 진행 기록마다 붙은 것 보기', [strpos($all, 'placeholder="작업내용을 자세히 기록해 주세요"') !== false, strpos($all, '사진 · 파일 붙이기') !== false, strpos($all, 'accept="image/*" multiple') === false, strpos($all, '사진·파일 붙이기</a>` : ""}${wlThumbs(l)}') !== false, strpos($all, 'wl-pv-txt') !== false], [true, true, true, true, true]);

echo "[확인 못 함] 근거 없는 값은 정상·0 으로 적지 않음, HA 두 노드 버전, 인수인계, 크기 한도 (사용자 지시 2026-12-10)\n";
$ac = auto_checks(['lines' => 500], ['findings' => []], false);
t('자동 점검: 파일만 올렸고 해당 출력이 없으면 모두 "확인 못 함"', array_values(array_unique(array_values($ac))), ['확인 못 함']);
$ac = auto_checks(['lines' => 500, 'disk_layout' => ['total' => 12, 'spare' => 1], 'ha' => ['takeover_possible' => true], 'events' => ['error' => 2]], ['findings' => []], false);
t('자동 점검: 읽은 영역만 ✔, 나머지는 "확인 못 함"', [$ac['Failed Disks'], $ac['Takeover Possible'], $ac['Controller Health'], $ac['Network Ports Status'], $ac['Aggregate Usage'], $ac['PSU Status']], ['✔', '✔', '✔', '확인 못 함', '확인 못 함', '확인 못 함']);
t('Failed Disk · Spare: 디스크 출력이 없으면 0 이 아니라 "확인 못 함"', [disk_kpi(['disks' => ['failed' => [], 'spare' => 0]]), disk_kpi(['disks' => ['failed' => [], 'spare' => 0]], ['total' => 24, 'spare' => 2]), disk_kpi(['disks' => ['failed' => [['disk' => '0a.00.5']], 'spare' => 0]])], [['-', '확인 못 함', false], ['0', '2', true], ['1', '0', true]]);
t('진단이 없을 때: 로그로 판정한 장비만 Normal, 로그가 없으면 "확인 못 함"', [no_finding_row(['has_log' => true, 'analysis' => ['health' => ['judged' => true]]])[0], no_finding_row(['has_log' => false, 'analysis' => []])[0], no_finding_row(['has_log' => true, 'analysis' => ['health' => ['judged' => false]]])[0]], ['Normal', '확인 못 함', '확인 못 함']);
t('판정한 장비가 없으면 종합 판정은 정상이 아니라 빈 값', [overall_status([['status' => 'normal', 'health' => ['judged' => false]]]), overall_status([['status' => 'normal', 'health' => ['judged' => true]]]), HEALTH_WORD['na']], ['', 'normal', '확인 못 함']);
$an = file_get_contents("$api/inc/analyzer.php"); $ai = file_get_contents("$api/inc/ai.php"); $fbs = file_get_contents("$api/inc/form_builder.php");
t('규칙 기반 진단·고객 양식: 로그 없는 장비를 정상·이상 없음으로 쓰지 않음', [strpos($ai, '로그가 없어 확인하지 못했습니다') !== false, strpos($fbs, "no_finding_row(\$e)[0] === 'Normal' ? '이상 없음' : NA_TEXT") !== false], [true, true]);
t('HA 두 노드 OS 버전: 둘 다 대조하고, 다르면 위험으로 둘 다 적음', [strpos($an, "explode(' / ', \$ver)") !== false, strpos($an, "\$add('critical', '펌웨어/OS', 'HA 노드 OS 버전 불일치: ' . implode(' / ', \$vers)") !== false], [true, true]);
$as = api_src($api); $all = js_src($api); $xs = file_get_contents("$api/inc/wlextra.php");
t('사용자 삭제·비활성: 진행 중인 보고서가 있어도 인수인계할 사람을 꼭 고름', [strpos($as, 'if (!$cnt && !$open) return 0;') !== false, strpos($as, "'open_reports' => open_reports_of(\$u['id'])") !== false, strpos($all, '!u.assigned.main && !u.assigned.open_reports') !== false], [true, true, true]);
t('작업 일지 파일: 프로그램의 크기 한도 없음, 서버 한도는 알려 줌', [strpos($xs, 'WL_FILE_BYTES') === false, strpos($xs, 'WL_PHOTO_BYTES') === false, strpos($xs, 'function wl_upload_max()') !== false, strpos($all, 'wlTooBig') !== false], [true, true, true, true]);
t('벤더 케이스 칸은 접어 두고 [펼쳐 보기]로 엶', [strpos($all, 'id="in-fold"') !== false, strpos($all, '<div id="in-cases" ${KO ? "" : "hidden"}>') !== false, strpos($all, 'const KO = !!S.incFold[id]') !== false], [true, true, true]);

echo "[지원 건 분류 넓히기 v34] 기타만 빼고 모두 건으로 처리, 엔지니어별·장비별 통계 (사용자 지시 2026-12-10)\n";
t('건으로 처리하는 분류는 기타를 뺀 다섯 가지', [inc_tracked('fault'), inc_tracked('work'), inc_tracked('remote'), inc_tracked('part'), inc_tracked('mail'), inc_tracked('etc'), inc_tracked('')], [true, true, true, true, true, false, false]);
t('건의 분류를 모르면 장애지원 (v33 까지 만든 건)', [inc_kindv('work'), inc_kindv(''), inc_kindv('etc'), inc_kindv(null)], ['work', 'fault', 'fault', 'fault']);
$wsrc2 = file_get_contents("$api/inc/worklog.php"); $isrc2 = file_get_contents("$api/inc/incident.php"); $lib2 = file_get_contents("$api/lib.php"); $js2 = js_src($api);
t('새 기록은 기타가 아니면 건을 만들고, 고칠 때는 분류를 바꿨거나 새 건을 고른 경우에만 만듦', [strpos($wsrc2, "if (inc_tracked(\$d['kind']) && !\$d['incident_id']) \$d['incident_id'] = inc_create_from(\$d, \$me, \$eids);") !== false, strpos($wsrc2, "(\$d['kind'] === 'fault' || \$d['kind'] !== \$old['kind'] || !empty(\$in['new_incident']))") !== false], [true, true]);
t('스키마 v34: 지원 건 분류 칸, 이미 있던 건은 장애지원', [SCHEMA_V >= 34, strpos($lib2, "\$add['mrs_incident'] = ['kind' => \"VARCHAR(10) NOT NULL DEFAULT 'fault'\"]") !== false, substr_count(file_get_contents(dirname($api) . '/database.sql'), "kind VARCHAR(10) NOT NULL DEFAULT 'fault', status") === 1], [true, true, true]);
t('시스템이 남기는 케이스 줄은 건의 분류를 따름 (장애지원으로 고정하지 않음)', strpos($isrc2, "'kind' => 'fault'"), false);
t('건 목록은 분류로 거르고, 통계는 엔지니어 한 사람·장비별 장애 현황을 냄', [strpos($isrc2, "g('kind', '')") !== false, strpos($wsrc2, "'equip_faults' => \$ef") !== false, strpos($wsrc2, "\$x->sheet('엔지니어별')") !== false, strpos($wsrc2, "\$x->sheet('장비별 장애')") !== false, strpos($isrc2, 'i.owner_id=?') !== false], [true, true, true, true, true]);
t('화면: 분류 표시·분류 거르기·기타 안내·엔지니어 고르기·장비별 장애 현황', [strpos($js2, 'data-ik=') !== false, strpos($js2, '기타는 저장하면 끝나는 한 줄 기록입니다') !== false, strpos($js2, 'id="ws-u"') !== false, strpos($js2, '장비별 장애 현황') !== false, strpos($js2, '${incChip(i)}${wlChip(i.kind)}') !== false, strpos($js2, '["incidents", "지원 건 · 벤더 케이스"') !== false], [true, true, true, true, true, true]);

t('건 화면 안에서 이어 적기: [기록 추가] 화면으로 넘어가지 않고, 분류는 건의 분류가 기본', [strpos($js2, 'id="in-addbox"') !== false, strpos($js2, 'if (!AF.kind) AF.kind = D.kind;') !== false, strpos($js2, 'incident_id: D.id, client_key:') !== false, (bool)preg_match('/#in-add", v\\)\\.onclick = \\(\\) => \\{[^\n]*location\\.hash/', $js2)], [true, true, true, false]);

echo "[미해결 장애 및 작업 · 의견 v35] 접수 1개월이 지나도 완료하지 않은 지원 건 (사용자 지시 2026-12-10)\n";
$N0 = '2026-12-10 12:00:00';
t('미해결 기준일: 지금부터 한 달 전', inc_overdue_cut($N0), '2026-11-10 12:00:00');
t('접수 1개월이 지난 진행 중 건만 미해결 (완료한 건·한 달이 안 된 건은 아님)', [inc_is_overdue(['status' => 'open', 'opened_at' => '2026-11-10 12:00:00'], $N0), inc_is_overdue(['status' => 'open', 'opened_at' => '2026-11-10 12:00:01'], $N0), inc_is_overdue(['status' => 'done', 'opened_at' => '2026-01-01 00:00:00'], $N0), inc_is_overdue(['status' => 'open', 'opened_at' => ''], $N0)], [true, false, false, false]);
t('지난 날 수: 꽉 찬 날만 세고, 모르면 빈칸', [inc_days('2026-12-09 12:00:00', $N0), inc_days('2026-12-09 12:00:01', $N0), inc_days('2026-11-10 12:00:00', $N0), inc_days('', $N0), inc_days('2026-12-11 00:00:00', $N0)], [1, 0, 30, null, null]);
$isrc3 = file_get_contents("$api/inc/incident.php"); $lib3 = file_get_contents("$api/lib.php"); $js3 = js_src($api);
t('미해결 목록·엑셀은 조회 권한으로 보고, 의견 달기·지우기는 작업 일지 권한', [strpos($isrc3, "route('GET', 'incidents/overdue', function () { need('customer.view')") !== false, (bool)preg_match("/route\('POST', 'incidents\/\(\\\\d\+\)\/notes'.{0,80}need\('worklog.write'\)/s", $isrc3), (bool)preg_match("/route\('DELETE', 'incident-notes\/\(\\\\d\+\)'.{0,80}need\('worklog.write'\)/s", $isrc3)], [true, true, true]);
t('의견은 쓴 사람과 관리자만 지움', strpos($isrc3, "(int)\$n['created_by'] !== (int)\$me['id'] && !in_array('settings.manage', \$me['perms'], true)") !== false, true);
t('스키마 v35: 의견 표', [SCHEMA_V >= 35, strpos($lib3, 'CREATE TABLE IF NOT EXISTS mrs_incident_note') !== false, strpos(file_get_contents(dirname($api) . '/database.sql'), 'CREATE TABLE IF NOT EXISTS mrs_incident_note') !== false], [true, true, true]);
// 의견 접어 두기 · 읽지 않은 의견 (v36, 사용자 지시 2026-12-10 "의견도 평상시에는 접어 있게 하고 읽지 않은 의견이 있음 표시")
t('새 의견: 마지막으로 본 뒤에 달렸고 내가 쓰지 않은 의견만', [inc_note_is_new(['id' => 5, 'created_by' => 2], 1, 4), inc_note_is_new(['id' => 5, 'created_by' => 2], 1, 5), inc_note_is_new(['id' => 5, 'created_by' => 1], 1, 0), inc_note_is_new(['id' => 5, 'created_by' => 2], 1, 0), inc_note_is_new(['id' => 5, 'created_by' => 2], 0, 0)], [true, false, false, true, false]);
t('의견 읽음 표시는 조회 권한으로 남기고, 의견을 달면 단 사람은 읽은 것으로 침', [strpos(substr($isrc3, (int)strpos($isrc3, "/notes/seen'"), 90), "need('customer.view')") !== false, substr_count($isrc3, 'inc_seen_set($id, (int)$me[\'id\'])') >= 2], [true, true]);
t('스키마 v36: 의견 읽음 표', [SCHEMA_V >= 36, strpos($lib3, 'CREATE TABLE IF NOT EXISTS mrs_incident_seen') !== false, strpos(file_get_contents(dirname($api) . '/database.sql'), 'CREATE TABLE IF NOT EXISTS mrs_incident_seen') !== false], [true, true, true]);
t('화면: 의견 칸은 접어 두고(미해결 목록·건 화면), 접힌 머리에 새 의견 수, 목록·대시보드에 새 의견 표시', [substr_count($js3, 'incNotesFold(') >= 3, strpos($js3, '새 의견 ${nNew}') !== false, strpos($js3, 'op ? `<div class="inc-nf-b">${inner}</div>` : ""') !== false, strpos($js3, '/notes/seen') !== false, strpos($js3, '읽지 않은 의견 ${d.note_new_n}') !== false, strpos($js3, 'i.note_new ? `<span class="chip note-new">새 의견') !== false], [true, true, true, true, true, true]);
t('화면: [미해결 장애 및 작업] 메뉴가 지원 건 다음, 대시보드에 미해결 건수, 건 화면에 의견 칸', [strpos($js3, '["overdue", "미해결 장애 및 작업"') > strpos($js3, '["incidents", "지원 건') && strpos($js3, '["overdue", "미해결 장애 및 작업"') < strpos($js3, '["worklog", "기록 조회"'), strpos($js3, 'async function pageOverdue') !== false, strpos($js3, 'href="#/overdue">1개월 넘은 미해결') !== false, strpos($js3, 'id="in-notes"') !== false], [true, true, true, true]);

echo "[작업 일지 ↔ 점검·보고서 잇기 v37] 정기점검·특별점검 분류, 문서를 지원 건에 붙임 (사용자 지시 2026-12-10)\n";
t('점검 분류는 정기점검·특별점검 둘, 건으로 처리하고 미해결 장애 및 작업에서는 뺌', [INC_INSPECT, inc_is_inspect('regular'), inc_is_inspect('special'), inc_is_inspect('fault'), inc_tracked('regular'), inc_is_overdue(['status' => 'open', 'kind' => 'regular', 'opened_at' => '2026-01-01 09:00:00'], '2026-12-10 09:00:00'), inc_is_overdue(['status' => 'open', 'kind' => 'fault', 'opened_at' => '2026-01-01 09:00:00'], '2026-12-10 09:00:00')], [['regular', 'special'], true, true, false, true, false, true]);
t('건에서 문서를 만들 때 작업 종류 기본값: 부품교체 → 디스크 교체, 장애지원 → 장애 처리', INC_DOC_SUBTYPE, ['part' => 'disk', 'fault' => 'incident']);
$isrc7 = file_get_contents("$api/inc/incident.php"); $wsrc7 = file_get_contents("$api/inc/worklog.php"); $lib7 = file_get_contents("$api/lib.php");
t('스키마 v37: 보고서 표에 지원 건 번호 칸', [SCHEMA_V >= 37, strpos($lib7, "\$add['mrs_report']['incident_id'] = 'INT';") !== false, strpos(file_get_contents(dirname($api) . '/database.sql'), 'mrs_report.incident_id') !== false], [true, true, true]);
t('정기점검·특별점검 기록은 건 없이 못 만들고 점검으로 시작한 건에만 적음 (만들 때·고칠 때 모두)', [substr_count($wsrc7, "inc_is_inspect(\$d['kind']) && !\$d['incident_id']"), substr_count($wsrc7, '점검으로 시작한 지원 건에만')], [2, 2]);
t('문서가 붙은 건은 지우지 못하고, 기록을 다 지워도 남음', [strpos($isrc7, '붙어 있어 지울 수 없습니다. 문서를 먼저') !== false, strpos($wsrc7, '!inc_doc_count($r[\'incident_id\'])') !== false], [true, true]);
t('보고서를 만들 때·최종 확정할 때·지울 때·고칠 때·인수인계할 때 지원 건을 함께 맞춤', [strpos(file_get_contents("$api/routes/reports.php"), 'inc_link_new_report(') !== false, strpos(file_get_contents("$api/routes/reports.php"), 'inc_close_by_report(') !== false, strpos(file_get_contents("$api/routes/reports.php"), 'inc_sync_report(') !== false, strpos(file_get_contents("$api/routes/sign_sheet.php"), 'inc_on_report_delete(') !== false, substr_count(file_get_contents("$api/routes/auth_users.php"), 'inc_sync_owner_all()')], [true, true, true, true, 2]);

echo "[장비 여러 대 v38] 기록·지원 건에 장비 여러 대 (사용자 지시 2026-12-10)\n";
$wsrc8 = file_get_contents("$api/inc/worklog.php"); $isrc8 = file_get_contents("$api/inc/incident.php"); $lib8 = file_get_contents("$api/lib.php"); $db8 = file_get_contents(dirname($api) . '/database.sql');
t('화면용 장비 칸: 표에 담긴 장비가 있으면 그것 모두, 없으면 대표 장비 한 대, 그것도 없으면 빈칸', [wl_eq_fields([['id' => 2, 'name' => 'B'], ['id' => 1, 'name' => 'A']], ['equipment_id' => 2, 'equipment_name' => 'B'])['equipment_names'], wl_eq_fields([], ['equipment_id' => 7, 'equipment_name' => 'OLD', 'equipment_model' => 'M'])['equipment_ids'], wl_eq_fields([], ['equipment_id' => null, 'equipment_name' => ''])], ['B, A', [7], ['equipments' => [], 'equipment_ids' => [], 'equipment_names' => '', 'sites' => [], 'site_names' => '']]);
t('스키마 v38: 장비 여러 대 표 둘과 케이스의 장비 칸, 올릴 때 예전 장비 한 대를 옮겨 담음', [SCHEMA_V >= 38, strpos($lib8, 'CREATE TABLE IF NOT EXISTS mrs_worklog_equipment') !== false, strpos($lib8, 'CREATE TABLE IF NOT EXISTS mrs_incident_equipment') !== false, strpos($lib8, "\$add['mrs_vendor_case']['equipment_id'] = 'INT';") !== false, strpos($lib8, 'INSERT INTO mrs_worklog_equipment (worklog_id, equipment_id) SELECT') !== false, strpos($db8, 'mrs_worklog_equipment') !== false && strpos($db8, 'mrs_incident_equipment') !== false], [true, true, true, true, true, true]);
t('장비로 찾기는 장비 표와 대표 장비 칸을 함께 봄 (기록·지원 건·장비 화면)', [substr_count($wsrc8, "wl_eq_where('mrs_worklog_equipment', 'worklog_id', 'w')") >= 3, strpos($isrc8, "wl_eq_where('mrs_incident_equipment', 'incident_id', 'i')") !== false], [true, true]);
t('기록을 만들고 고치고 지울 때 장비 표를 함께 맞추고, 건에 없던 장비는 건에 더함', [substr_count($wsrc8, "wl_eq_set('mrs_worklog_equipment', 'worklog_id', \$id, \$eids)"), substr_count($wsrc8, 'inc_eq_add((int)$d[\'incident_id\'], $eids)'), strpos($wsrc8, "wl_eq_set('mrs_worklog_equipment', 'worklog_id', \$id, []);") !== false], [2, 2, true]);

echo "[붙임을 장비별로 보관함에 v39] 작업 일지에 붙인 파일·자료를 장비별로 (사용자 지시 2026-12-10)\n";
$wx9 = file_get_contents("$api/inc/wlextra.php"); $lg9 = file_get_contents("$api/routes/logs.php"); $rs9 = file_get_contents("$api/inc/report_service.php"); $lib9 = file_get_contents("$api/lib.php");
$f9 = ['id' => 1, 'worklog_id' => 2, 'original_name' => 'a.txt', 'size_bytes' => 10, 'width' => 0, 'height' => 0, 'uploaded_name' => '김', 'created_at' => '2026-12-10 10:00:00'];
$o9a = wl_file_out($f9 + ['stored_path' => 'worklog/202612/w2_x.txt']);
$o9b = wl_file_out($f9 + ['stored_path' => '', 'equipment_id' => 5, 'log_id' => 9, 'l_id' => 9, 'l_path' => 'logs/c1/e7/20261210_100000/a.txt', 'l_eq' => 7, 'l_kind' => null, 'e_name' => 'EQ7']);
$o9c = wl_file_out($f9 + ['stored_path' => '', 'equipment_id' => 5, 'log_id' => 9, 'l_id' => null, 'l_path' => null, 'l_eq' => null, 'l_kind' => null, 'e_name' => 'EQ5']);
$o9d = wl_file_out(['original_name' => '랙.jpg', 'width' => 1920, 'height' => 960] + $f9 + ['stored_path' => '', 'log_id' => 9, 'l_id' => 9, 'l_path' => 'logs/c1/e7/20261210_100000/랙.jpg', 'l_eq' => 7, 'l_kind' => 'etc', 'e_name' => 'EQ7']);
t('붙임 한 줄: 기록에만 붙은 것 / 보관함에 들어간 것(장비는 보관함의 장비를 따름) / 보관함에서 지운 것(원본 없음) / 보관함의 사진',
    [[$o9a['in_store'], $o9a['equipment_id'], $o9a['gone'], $o9a['kind']], [$o9b['in_store'], $o9b['equipment_id'], $o9b['equipment_name'], $o9b['gone'], $o9b['kind'], $o9b['log_parsed']], [$o9c['in_store'], $o9c['gone'], $o9c['equipment_id']], [$o9d['kind'], $o9d['log_parsed']]],
    [[false, null, false, 'text'], [true, 7, 'EQ7', false, 'text', true], [false, true, 5], ['photo', false]]);
t('붙임의 원본 경로: 일지 폴더의 것은 그대로, 보관함의 것은 logs/c·/e·/ 아래만, 그 밖은 열지 않음',
    [wl_file_path(['stored_path' => 'worklog/202612/w2_x.txt']) === data_dir() . '/worklog/202612/w2_x.txt', wl_file_path(['stored_path' => '', 'l_path' => 'logs/c1/e7/20261210_100000/a.txt']) === data_dir() . '/logs/c1/e7/20261210_100000/a.txt', wl_file_path(['stored_path' => '', 'l_path' => 'logs/c1/e7/../../../config.php']), wl_file_path(['stored_path' => '', 'l_path' => 'reports/x.pdf']), wl_file_own_path(['stored_path' => ''])],
    [true, true, null, null, null]);
t('스키마 v39: 붙임의 장비·보관함 파일 칸, 보관함 파일이 온 곳 칸', [SCHEMA_V >= 39, strpos($lib9, "\$add['mrs_worklog_file'] = ['equipment_id' => 'INT', 'log_id' => 'INT'];") !== false, strpos($lib9, "\$add['mrs_log_file']['src'] = 'VARCHAR(10)'") !== false, strpos(file_get_contents(dirname($api) . '/database.sql'), 'v39 에서 올릴 때') !== false], [true, true, true, true]);
t('보관함에 넣는 길은 하나 (로그 올리기와 작업 일지 붙임이 같은 함수), 장비 보관함에 넣으려면 로그 업로드 권한', [substr_count($lg9, 'log_store_one('), substr_count($wx9, 'log_store_one('), substr_count($wx9, "in_array('log.upload', \$me['perms'], true)")], [2, 2, 2]);
t('기록·붙임을 지울 때 보관함의 원본은 지우지 않음 (일지 폴더의 것만)', [substr_count($wx9, 'wl_file_own_path($f)) && is_file($p)) @unlink($p)'), strpos($wx9, "if ((\$p = wl_file_path(\$f)) && is_file(\$p)) @unlink") === false], [2, true]);
t('자동 선택: 작업 일지에서 넣은 지난 자료는 같은 지원 건의 문서만 자동으로 씀', [substr_count($rs9, "(src='worklog' AND incident_id=?)"), strpos($wx9, "'past' => !inc_is_inspect(\$kind)") !== false, strpos($lg9, "if (!empty(\$o['past'])) \$row['used_report_id'] = 0;") !== false], [2, true, true]);
t('장비 로그로 볼 값이 하나도 없으면 로그가 아님 (작업 일지에 붙인 메모), 하나라도 있으면 로그', [log_looks_real(['system' => []]), log_looks_real(['system' => ['model' => '', 'serial' => null], 'aggregates' => [], 'volumes' => []]), log_looks_real(['system' => ['os_version' => '9.13.1P10']]), log_looks_real(['system' => [], 'log_time' => ['at' => '2026-12-09 10:00:00', 'src' => 'date']])], [false, false, true, true]);
t('[지난 점검 로그 전부 삭제]에서 작업 일지 자료는 빠짐', strpos($lg9, "COALESCE(l.src,'')<>'worklog'") !== false, true);

echo "[완료 보고서 v40] 장애처리 보고서 · 작업 완료 보고서 (사용자 지시 2026-12-10)\n";
$lib10 = file_get_contents("$api/lib.php"); $rp10 = file_get_contents("$api/routes/reports.php"); $rc10 = file_get_contents("$api/routes/report_core.php");
t('문서 이름: 장애처리는 장애처리 보고서, 기타·모르는 유형은 작업 완료 보고서, 그 밖은 {유형} 완료 보고서',
    [done_title('incident'), done_title('etc'), done_title(''), done_title('없는유형'), done_title('disk')],
    ['장애처리 보고서', '작업 완료 보고서', '작업 완료 보고서', '작업 완료 보고서', WORK_SUBTYPES['disk'] . ' 완료 보고서']);
t('완료 보고서는 작업 문서(workplan) 가운데 doc_mode 가 done 인 것만', [report_is_done(['report_type' => 'workplan', 'doc_mode' => 'done']), report_is_done(['report_type' => 'workplan', 'doc_mode' => '']), report_is_done(['report_type' => 'workplan']), report_is_done(['report_type' => 'regular', 'doc_mode' => 'done'])], [true, false, false, false]);
t('작업 문서 이름표: 작업계획서는 그대로, 완료 보고서는 완료 이름',
    [work_doc_label(['report_type' => 'workplan', 'doc_mode' => '', 'work_subtype' => 'disk']), work_doc_label(['report_type' => 'workplan', 'doc_mode' => 'done', 'work_subtype' => 'disk']), work_doc_label(['report_type' => 'workplan', 'doc_mode' => 'done', 'work_subtype' => 'incident'])],
    [WORK_SUBTYPES['disk'] . ' 작업계획서', WORK_SUBTYPES['disk'] . ' 완료 보고서', '장애처리 보고서']);
$st10 = done_steps([['phase' => ' 12-10 14:00 ', 'activity' => '디스크 교체'], ['phase' => '사전 준비', 'activity' => '확인'], ['activity' => '끝']]);
t('작업 내용 줄: 적은 순서대로 1, 2, 3 (단계 이름으로 번호를 다시 매기지 않음), 일시는 적은 그대로', [array_column($st10, 'no'), array_column($st10, 'phase'), $st10[0]['activity']], [['1', '2', '3'], ['12-10 14:00', '사전 준비', ''], '디스크 교체']);
t('교체·납품 부품: 다 빈 줄은 빼고, 적은 값만 (없는 값은 빈칸)', done_parts(['parts' => [['name' => ' 디스크 ', 'pn' => 'X336A-R6', 'sn' => 'S1', 'qty' => '1'], ['name' => '', 'pn' => ' '], ['sn' => 'S2']]]), [['디스크', 'X336A-R6', 'S1', '1', ''], ['', '', 'S2', '', '']]);
t('빈 값은 - 로 (지어내지 않음)', [done_dash(''), done_dash('  '), done_dash(null), done_dash(' 값 ')], ['-', '-', '-', '값']);
t('스키마 v40: 보고서의 문서 구분 칸', [SCHEMA_V >= 40, strpos($lib10, "\$add['mrs_report']['doc_mode'] = 'VARCHAR(10)'") !== false, strpos(file_get_contents(dirname($api) . "/database.sql"), 'doc_mode') !== false], [true, true, true]);
t('문서 구분은 새로 만들 때만 정하고, 고칠 때는 저장된 값을 따름', [strpos($rp10, "'doc_mode' => \$mode") !== false, strpos($rc10, 'r.doc_mode') !== false], [true, true]);
t('세 가지 출력 모두 완료 보고서 틀로 나감 (PDF·PPT·엑셀)', [strpos(file_get_contents("$api/inc/pdf_report.php"), 'build_pdf_done(') !== false, strpos(file_get_contents("$api/inc/pptx_report.php"), 'build_done_pptx(') !== false, strpos(file_get_contents("$api/inc/xlsx.php"), 'x_done(') !== false], [true, true, true]);

echo "[사이트별 이력] 기록의 사이트 = 고른 장비의 사이트 전부 (사용자 지시 2026-12-10)\n";
$wk11 = file_get_contents("$api/inc/worklog.php");
t('기록의 사이트: 적힌 사이트와 고른 장비의 사이트를 겹침 없이 모두 (적힌 것 먼저, 그다음 고른 순서)',
    [wl_sites_of([['id' => 1, 'site_id' => 5, 'site_name' => '서울'], ['id' => 2, 'site_id' => 6, 'site_name' => '부산'], ['id' => 3, 'site_id' => 5, 'site_name' => '서울']], ['site_id' => null, 'site_name' => '']),
     wl_sites_of([['id' => 1, 'site_id' => 6, 'site_name' => '부산']], ['site_id' => 5, 'site_name' => '서울'])['site_names'],
     wl_sites_of([['id' => 1, 'site_id' => null, 'site_name' => '']], ['site_id' => null, 'site_name' => '']),
     wl_sites_of([], ['site_id' => 5, 'site_name' => '서울'])['sites']],
    [['sites' => [['id' => 5, 'name' => '서울'], ['id' => 6, 'name' => '부산']], 'site_names' => '서울, 부산'], '서울, 부산', ['sites' => [], 'site_names' => ''], [['id' => 5, 'name' => '서울']]]);
t('사이트로 찾기는 적힌 사이트·대표 장비·고른 장비를 모두 봄 (값 세 개)', [substr_count(substr($wk11, strpos($wk11, 'function wl_site_where'), 520), 'site_id=?'), strpos($wk11, '"($alias.site_id=? OR EXISTS') !== false, strpos($wk11, "\$w[] = wl_site_where('w'); array_push(\$p, \$sid, \$sid, \$sid);") !== false, strpos($wk11, "'site_id' => 'w.site_id'") === false], [3, true, true, true]);
t('사이트의 지원 이력 길과 통계의 사이트별 줄', [strpos($wk11, "route('GET', 'sites/(\\d+)/worklog'") !== false, strpos($wk11, "'sites' => \$pack(\$byS") !== false, strpos($wk11, "'no_site' => \$pack(\$noS") !== false], [true, true, true]);

// --- 2026-12-10 요청 8가지: 완전 삭제 규칙 · 점검 회사 직접 적기 · 스키마는 그대로
$cu12 = file_get_contents("$api/routes/customers.php"); $rp12 = file_get_contents("$api/routes/report_parts.php");
eval('?>' . '<?php ' . substr($cu12, $p12 = strpos($cu12, 'function eq_purge_block'), strpos($cu12, "\n", $p12) - $p12));
t('보고서에 들어간 장비(또는 그 로그가 보고서에 쓰인 장비)는 완전 삭제를 막고, 그 밖에는 막지 않음',
    [eq_purge_block(['reports' => 2, 'report_logs' => 0]) !== '', mb_strpos(eq_purge_block(['reports' => 2, 'report_logs' => 0]), '보고서 2건') !== false, eq_purge_block(['reports' => 0, 'report_logs' => 1]) !== '', eq_purge_block(['reports' => 0, 'report_logs' => 0])], [true, true, true, '']);
t('완전 삭제는 이름 확인·로그 삭제 권한을 보고, 작업 일지·지원 건 기록은 지우지 않음 (연결만 뗌)',
    [strpos($cu12, "route('POST', 'equipment/(\\d+)/purge'") !== false, strpos($cu12, "!== trim((string)\$e['name'])) fail(") !== false, strpos($cu12, "in_array('log.delete', \$me['perms'], true)") !== false,
     strpos($cu12, 'DELETE FROM mrs_worklog WHERE') === false, strpos($cu12, 'DELETE FROM mrs_incident WHERE') === false, strpos($cu12, 'DELETE FROM mrs_worklog_equipment WHERE equipment_id=?') !== false], [true, true, true, true, true, true]);
t('점검 회사 직접 적기: 같은 이름이 있으면 그 회사를 쓰고 없으면 새로 올림, 자사 이름이면 자사', [strpos($rp12, 'function vendor_pick') !== false, strpos($rp12, 'WHERE LOWER(name)=?') !== false, strpos($rp12, "'점검 화면에서 직접 적음'") !== false, strpos(file_get_contents("$api/routes/reports.php"), "vendor_pick(\$in, \$me)") !== false], [true, true, true, true]);
t('2026-12-10 요청 8가지는 저장 칸을 늘리지 않음 (그때 스키마 v40. v41 은 2026-12-11 원본 그대로 채우기의 두 칸뿐)', [(int)SCHEMA_V >= 40, (int)SCHEMA_V === 41 ? strpos(file_get_contents("$api/lib.php"), "\$add['mrs_form'] += ['fill_mode'") !== false : true], [true, true]);

echo "\n[프로그램 버전 (2026-12-11 \"버전정보를 수정할때마다 갱신\")]\n";
require_once __DIR__ . '/version_lock.php';
[$vok, $vwhy] = mrs_version_check(dirname(__DIR__, 2));
t('mrs/ 파일을 고치면 버전 번호(sw.js 의 mrs-shell-v)를 올리고 기록(version_lock.json)을 남김' . ($vok ? '' : ' → ' . $vwhy), $vok, true);
$ix = file_get_contents(dirname($api) . '/index.php');
t('첫 화면이 버전(주.부.수, 2026-12-18 2.0.0 부터)과 갱신 일시(한국 시각)를 머리에 적어 줌, 화면은 그것을 읽어 왼쪽 아래와 로그인 칸에 보여 줌', [strpos($ix, 'name="mrs-version"') !== false, strpos($ix, "mrs-shell-v") !== false, strpos($ix, 'Asia/Seoul') !== false, strpos($js, 'const MRS_VER') !== false, strpos($js, 'MRS v${esc(MRS_VER.v)}') !== false, strpos($js, 'MRS v1.0 ·') === false], [true, true, true, true, true, true]);

echo "\n[이름: Maintenance Report System (2026-12-11 \"유지보수 리포트 시스템 이라면 달라야\", \"바꿔줘\")]\n";
$nm = ''; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname($api), FilesystemIterator::SKIP_DOTS)) as $nf) { $np = str_replace('\\', '/', (string)$nf); if (strpos($np, '/vendor/') !== false || strpos($np, '/data/') !== false || !preg_match('/\.(php|js|css|md|sql|webmanifest|html|json)$/', $np)) continue; if (stripos((string)file_get_contents($np), 'Management Report') !== false) $nm .= basename($np) . ' '; }
t('프로그램 어디에도 예전 이름(Management Report System)이 남아 있지 않음', trim($nm), '');
$mfn = json_decode(file_get_contents(dirname($api) . '/manifest.webmanifest'), true);
t('앱 이름·창 제목·왼쪽 위·로그인·설치 화면이 모두 Maintenance Report System, 짧은 이름은 MRS 그대로', [$mfn['name'], $mfn['short_name'], strpos($ix, '<title>MRS · Maintenance Report System</title>') !== false, strpos($js, '<span>Maintenance Report System</span>') !== false, strpos($js, '<h1>Maintenance Report System</h1>') !== false, strpos(file_get_contents(dirname($api) . '/install.php'), 'Maintenance Report System · DATANEX') !== false], ['MRS - Maintenance Report System', 'MRS', true, true, true, true]);

echo "\n[고객 전용 양식을 원본 모양 그대로 채우기 (2026-12-11 \"양식대로 그대로 만들어\")]\n";
if (!function_exists('ff_fill')) require_once "$api/inc/form_fill.php";
$ffs = file_get_contents("$api/inc/form_fill.php"); $frs = file_get_contents("$api/routes/forms.php"); $rss = file_get_contents("$api/inc/report_service.php"); $fjs = file_get_contents(dirname($api) . '/assets/js/forms.js');
t('스키마 v41: 양식 표에 채우는 방식·채울 칸 칸 (새 설치·올리기·database.sql 모두)', [(int)SCHEMA_V >= 41, strpos(file_get_contents("$api/lib.php"), 'fill_mode VARCHAR(10), fill_map') !== false, strpos(file_get_contents(dirname($api) . '/database.sql'), 'fill_mode VARCHAR(10), fill_map MEDIUMTEXT') !== false], [true, true, true]);
t('원본 파일(PPT·엑셀·워드)이 있고 다시 그리기로 바꾸지 않았으면 원본 그대로 채움 (예전에 올린 양식도 파일이 남아 있으면 자동으로)', [ff_mode(['source_path' => '', 'fill_mode' => 'original']), FF_EXT, strpos($ffs, "(\$f['fill_mode'] ?? '') !== 'rebuild' ? 'original' : 'rebuild'") !== false], ['rebuild', ['pptx', 'xlsx', 'docx'], true]);
t('보고서 생성: 원본 그대로 양식이면 올린 파일에 값을 넣고, 실패하면 알리고 MRS 모양으로 대신 만듦 (생성이 멈추지 않음)', [strpos($rss, "ff_mode(\$fm) === 'original'") !== false, strpos($rss, '올린 양식 파일에 값을 넣지 못해 MRS 모양으로 만들었습니다') !== false, strpos($rss, 'fb_build_all') !== false], [true, true, true]);
t('등록: PPT·엑셀·워드는 기본이 원본 그대로 (AI 호출 없음), 화면에서 방법을 고를 수 있음', [strpos($frs, "(\$_POST['fill'] ?? 'original') !== 'rebuild'") !== false, strpos($frs, '$useAi = !$fillOrig &&') !== false, strpos($fjs, '올린 양식 파일 그대로 쓰기') !== false, strpos($fjs, 'fd.append("fill", orig() ? "original" : "rebuild")') !== false], [true, true, true, true]);
t('채울 칸 고치기는 양식 관리 권한, 보기는 보고서 보기 권한', [(bool)preg_match("#route\\('PUT', 'forms/\\(\\\\d\\+\\)/fill'.{0,200}need\\('template\\.manage'\\)#s", $frs), (bool)preg_match("#route\\('POST', 'forms/\\(\\\\d\\+\\)/fill/guess'.{0,200}need\\('template\\.manage'\\)#s", $frs)], [true, true]);
$P = '<a:p><a:pPr algn="ctr"/><a:r><a:rPr lang="ko-KR" sz="900" b="1"><a:solidFill><a:srgbClr val="FF0000"/></a:solidFill></a:rPr><a:t>견본</a:t></a:r></a:p>';
t('글을 바꿔도 그 칸의 글자 모양(크기·굵기·색·정렬)을 물려받음', ff_p_set($P, 'a', '실제 <값> & 기호'), '<a:p><a:pPr algn="ctr"/><a:r><a:rPr lang="ko-KR" sz="900" b="1"><a:solidFill><a:srgbClr val="FF0000"/></a:solidFill></a:rPr><a:t>실제 &lt;값&gt; &amp; 기호</a:t></a:r></a:p>');
t('칸을 비워도 글자 크기를 남김 (빈 줄이 기본 크기로 커져 표 줄이 늘어나지 않게)', strpos(ff_p_make($P, 'a', ''), '<a:endParaRPr lang="ko-KR" sz="900" b="1"/>') !== false, true);
t('이름표 뜻 찾기: 고객·날짜·모델·시리얼·OS, 값 줄(aggr1 52.3 TB)은 머리줄로 보지 않음', [ff_label('Customer'), ff_label('고객사'), ff_label('System S/N'), ff_label('ONTAP Ver'), ff_label('모델명')], ['customer', 'customer', 'serial', 'os', 'model']);
$ck = ff_chk([['visual' => ['hdd' => '정상', 'psu' => '비정상']]]); $ck0 = ff_chk([['visual' => []]]);
t('체크 칸 값: 정상이면 ■, 고르지 않았으면 □ (추정 금지)', [$ck['chk.hdd.ok'], $ck['chk.psu.ok'], $ck['chk.psu.bad'], $ck0['chk.hdd.ok'], $ck0['chk.hdd.bad']], ['■', '□', '■', '□', '□']);
t('채울 칸 표는 정해진 꼴만 받음 (엉뚱한 자리 이름·목록 종류는 버림)', [array_keys(ff_clean(['cells' => ['s1.p3' => 'a', '../x' => 'b', 'x2.B7' => false, 'd.t0.r1.c2' => '']])['cells']), count(ff_clean(['rows' => [['tbl' => 's1.t0', 'row' => 1, 'end' => 2, 'list' => 'aggr', 'cells' => ['0' => '{{row.name}}']], ['tbl' => 's1.t0', 'row' => 1, 'list' => '없는것'], ['tbl' => '/etc', 'row' => 1, 'list' => 'vol']]])['rows'])], [['s1.p3', 'x2.B7', 'd.t0.r1.c2'], 1]);
t('깨진 XML 이 되면 그 부분은 원본 그대로 둠 (파일이 안 열리는 일 방지)', [ff_xml_ok('<a><b/></a>'), ff_xml_ok('<a><b></a>'), strpos($ffs, '값을 넣지 못해 원본 그대로 두었습니다') !== false], [true, false, true]);

echo "\n[PDF 등 어떤 양식이든 구조를 읽어 PPT·엑셀·PDF 로 다시 만드는 엔진 (2026-12-11 \"어떠한 형태의 고객양식을 넣어도 그대로 생성\", \"원본그림으로 하면 안되고\", \"엔진화\")]\n";
foreach (['pdf', 'xlsx', 'pdf_read', 'layout_form', 'log_values', 'vision_form', 'custom_template'] as $f) require_once "$api/inc/$f.php";
$lfs = file_get_contents("$api/inc/layout_form.php"); $prs = file_get_contents("$api/inc/pdf_read.php"); $ffs = file_get_contents("$api/inc/form_fill.php"); $frs = file_get_contents("$api/routes/forms.php"); $rss = file_get_contents("$api/inc/report_service.php"); $fjs = file_get_contents(dirname($api) . '/assets/js/forms.js');
t('엔진 파일 두 개가 서버에 들어 있음 (PDF 읽기 · 배치 양식)', [(bool)preg_match("/'form_fill',\s*'pdf_read',\s*'layout_form'/", file_get_contents("$api/index.php")), function_exists('lf_from_pdf') && function_exists('lf_fill') && function_exists('lf_pdf') && function_exists('lf_pptx') && function_exists('lf_xlsx')], [true, true]);
t('순수 PHP 로만 동작 (운영 호스팅에 LibreOffice·poppler·python 없음: 외부 프로그램을 부르지 않음)', (bool)preg_match('/\b(exec|shell_exec|proc_open|passthru|system|popen)\s*\(/', $lfs . $prs), false);
$cell = function ($r, $c, $t, $bg = '', $b = 0) { return ['r' => $r, 'c' => $c, 'rs' => 1, 'cs' => 1, 'tx' => $t, 'bd' => [1, 1, 1, 1], 'sz' => 9, 'b' => $b, 'co' => '000000', 'al' => 'c', 'va' => 'm', 'lh' => 0, 'pad' => 5, 'bg' => $bg]; };
$L0 = ['v' => LF_V, 'lh' => 1.5, 'imgs' => [], 'pages' => [['w' => 595.32, 'h' => 841.92, 'items' => [['t' => 'txt', 'x' => 60, 'y' => 60, 'w' => 200, 'h' => 15, 'tx' => '견본 양식 제목', 'sz' => 12, 'b' => 1, 'co' => '1F4E79', 'al' => 'l'],
    ['t' => 'tbl', 'x' => [60, 200, 400], 'y' => [100, 118, 136], 'bc' => '000000', 'bw' => 0.5, 'cells' => [$cell(0, 0, '모델명', 'F2F2F2', 1), $cell(0, 1, 'FAS9999'), $cell(1, 0, '시리얼 넘버', 'F2F2F2', 1), $cell(1, 1, 'SN12345')]]]]]];
$tmp = sys_get_temp_dir() . '/mrs_lf_' . bin2hex(random_bytes(4)); @mkdir($tmp); lf_pdf($L0, "$tmp/a.pdf"); $pb = (string)file_get_contents("$tmp/a.pdf"); $L1 = lf_from_pdf($pb, $tmp); $tb = null; $tx = [];
foreach ($L1['pages'][0]['items'] as $it) { if ($it['t'] === 'tbl') $tb = $it; if ($it['t'] === 'txt') $tx[] = $it['tx']; }
t('PDF 를 읽어 글과 표(칸·줄)를 그대로 되찾음: 선으로 그린 2×2 표, 칸 글, 이름표 칸의 바탕색·굵기', [count($L1['pages']), $tx, $tb ? count($tb['x']) . 'x' . count($tb['y']) : null, $tb ? array_column($tb['cells'], 'tx') : null, $tb ? $tb['cells'][0]['bg'] : null, $tb ? [$tb['cells'][0]['b'], $tb['cells'][1]['b']] : null], [1, ['견본 양식 제목'], '3x3', ['모델명', 'FAS9999', '시리얼 넘버', 'SN12345'], 'F2F2F2', [1, 0]]);
t('읽은 표의 자리(pt)가 원본과 1pt 안에서 같음', $tb ? [abs($tb['x'][0] - 60) < 1, abs($tb['x'][1] - 200) < 1, abs($tb['x'][2] - 400) < 1, abs($tb['y'][0] - 100) < 1, abs($tb['y'][2] - 136) < 1] : null, [true, true, true, true, true]);
t('"원본그림으로 하면 안되고": 만든 PDF 에 그림 개체가 없고 글자는 진짜 글자', [strpos($pb, '/Subtype /Image') !== false || strpos($pb, '/Subtype/Image') !== false, strncmp($pb, '%PDF', 4) === 0], [false, true]);
lf_pptx($L1, "$tmp/a.pptx", 't'); lf_xlsx($L1, "$tmp/a.xlsx", 't'); $zr = function ($f, $n) { $z = new ZipArchive(); $x = ''; if ($z->open($f) === true) { $x = (string)$z->getFromName($n); $z->close(); } return $x; };
$sl = $zr("$tmp/a.pptx", 'ppt/slides/slide1.xml'); $sh = $zr("$tmp/a.xlsx", 'xl/worksheets/sheet1.xml') . $zr("$tmp/a.xlsx", 'xl/sharedStrings.xml');
t('PPT 는 진짜 표(a:tbl, 2줄 2칸)와 글 상자로, 그림 없이', [substr_count($sl, '<a:tbl>'), substr_count($sl, '<a:tr '), substr_count($sl, '<a:gridCol '), strpos($sl, '<p:pic>') !== false, strpos($sl, 'FAS9999') !== false, strpos($sl, 'F2F2F2') !== false], [1, 2, 2, false, true, true]);
t('엑셀은 칸에 값이 들어간 시트로 (쪽마다 시트 하나)', [strpos($sh, 'FAS9999') !== false, strpos($sh, '시리얼 넘버') !== false, strpos($sh, '<drawing') !== false], [true, true, false]);
$bl = lf_blocks($L1); $ids = []; foreach ($bl as $b) if ($b['kind'] !== 'p') foreach ($b['rows'] as $row) foreach ($row['cells'] as $c) $ids[$c['text']] = $c['id'];
$gm = lf_guess($L1, '', 'regular');
t('칸 이름은 g쪽.t표.r줄.c칸, 이름표 옆 값 칸을 규칙으로 찾음 (모델명 → 모델, 시리얼 넘버 → 시리얼)', [$ids['FAS9999'] ?? null, $gm['cells'][$ids['FAS9999'] ?? ''] ?? null, $gm['cells'][$ids['SN12345'] ?? ''] ?? null], ['g1.t0.r0.c1', '{{eq1_model}}', '{{eq1_serial}}']);
$er = error_reporting(E_ALL & ~E_WARNING); [$L2] = lf_fill($L1, ff_clean($gm), fb_sample_ctx(), null); error_reporting($er); /* 이 시험은 DB 없이 돌아서 설정 값을 읽는 곳의 경고는 끔 */ $t2 = []; foreach ($L2['pages'][0]['items'] as $it) if ($it['t'] === 'tbl') $t2 = array_column($it['cells'], 'tx');
t('채우면 견본 값 자리에만 실제 값이 들어가고 이름표·고정 글은 그대로', [$t2[0] ?? null, $t2[2] ?? null, in_array('FAS9999', $t2, true), in_array('SN12345', $t2, true), ($t2[1] ?? '') !== ''], ['모델명', '시리얼 넘버', false, false, true]);
array_map('unlink', glob("$tmp/*")); @rmdir($tmp);
t('채울 칸 표: PDF 양식의 칸 이름(g1.t0.r1.c2)도 받고, 엉뚱한 이름은 버림', array_keys(ff_clean(['cells' => ['g1.t0.r1.c2' => 'a', 'g2.p3' => 'b', 'g1/../x' => 'c', 'gx.t0' => 'd']])['cells']), ['g1.t0.r1.c2', 'g2.p3']);
t('쪽 묶음·견본 값은 정해진 꼴만 저장 (시리얼은 영문·숫자만, 키는 영문 소문자)', [lf_serial(' sn-70 00/01 '), lf_clean(['pg' => ['s' => 3, 'n' => 2, 'drop' => [5, 5, 6]], 'seed' => ['sn-1' => ['in' => ['cpu' => '1.7 GHz', 'BAD KEY' => 'x'], 'x' => ['LUN 현황' => [['a', 'b']]]], '' => ['in' => []]], 'junk' => 1])], ['SN700001', ['pg' => ['s' => 3, 'n' => 2, 'drop' => [5, 6]], 'seed' => ['SN1' => ['in' => ['cpu' => '1.7 GHz'], 'x' => ['LUN 현황' => [['a', 'b']]]]]]]);
t('목록 종류에 점검 이력·작성 시 입력 표가 있음', [isset(FF_LISTS['history']), isset(FF_LISTS['extra']), isset(FF_ROW_KEYS['history']['row.date']), isset(FF_ROW_KEYS['extra']['row.c1'])], [true, true, true, true]);
$hd = ['analysis' => ['health' => ['domains' => [['key' => 'hw', 'status' => 'warning'], ['key' => 'disk', 'status' => 'normal']]]]];
t('점검 사항 칸: 육안 점검에서 고른 값이 먼저, 없으면 로그 판정, 둘 다 없으면 빈칸 (추정 금지)', [ff_state($hd + ['visual' => ['psu' => '비정상']], 'psu', 'hw', '정상'), ff_state($hd + ['visual' => ['psu' => '정상']], 'psu', 'hw', '정상'), ff_state($hd, 'psu', 'hw', '정상'), ff_state($hd, 'hdd', 'disk', '정상'), ff_state(['analysis' => []], 'psu', 'hw', '정상'), ff_state($hd, '', 'ha', '정상')], ['비정상', '정상', '주의', '정상', '', '']);
t('용량 꼴: 양식이 숫자만(3174) 또는 붙여서(700GB) 쓰면 그 꼴로, 모르면 빈칸', [ff_size('t', 3173.6)['t_gbi'], ff_size('t', 700)['t_gbc'], ff_size('t', '')['t_gbi'], ff_size('t', null)['t_gbc']], ['3174', '700GB', '', '']);
t('등록: 글자 정보가 있는 PDF 는 기본이 원본 그대로, 양식의 지난 점검 이력을 대장에 넣음 (같은 날짜는 건너뜀), 스캔 PDF 는 예전 방식으로', [strpos($frs, "in_array(\$ext, LF_EXT, true) && lf_can(") !== false, strpos($frs, 'lf_history_import($cid, lf_history_rows(') !== false, strpos($lfs, "inspect_date=? AND src<>'wait'") !== false, strpos($frs, '글자 정보가 없는 PDF(스캔)') !== false], [true, true, true, true]);
t('보고서 생성: PDF 양식은 양식 모양의 PPT·엑셀·PDF 세 파일, 실패하면 알리고 MRS 모양으로 대신 만듦', [strpos($rss, 'lf_build(') !== false, strpos($lfs, "['pptx' => 'lf_pptx', 'xlsx' => 'lf_xlsx', 'pdf' => 'lf_pdf']") !== false, strpos($rss, '올린 양식 파일에 값을 넣지 못해 MRS 모양으로 만들었습니다') !== false], [true, true, true]);
t('화면에서 채울 칸을 저장해도 쪽 묶음·견본 값은 저장된 것을 그대로 둠', strpos($frs, "\$in['map']['lf'] = (array)((jd(\$f['fill_map'] ?? '', []))['lf'] ?? [])") !== false, true);
t('화면: PDF 도 [올린 양식 파일 그대로] 대상, PDF 양식은 PPT·엑셀 미리보기 단추, 등록 알림에 이력·입력 칸 수', [strpos($fjs, '/\\.(pptx|xlsx|docx|pdf)$/i; // 사진은') !== false && strpos($fjs, '(!file || OK.test(file.name)) && !!file') !== false, strpos($fjs, 'id="ff-pv-pptx"') !== false && strpos($fjs, 'id="ff-pv-xlsx"') !== false, strpos($fjs, '줄을 점검 이력 대장에 넣었습니다') !== false, strpos($fjs, '그림으로 깔지 않음') !== false], [true, true, true, true]);

echo "\n[① 로그 값으로 고객 양식 채우기: CPU·Network·성능 (2026-12-11 \"값은 로그나 성능로그등의 자료에서 감지하여 채울수 있도록\", \"진행해줘\")]\n";
t('칸 이름 → 로그 값: CPU 는 사양(클럭), CPU 사용률·디스크 사용률·Latency(ms)·IOPS·처리량은 사용률·성능, 모르는 이름은 없음', [lv_key('CPU'), lv_key('CPU 사용률'), lv_key('Disk Util'), lv_key('Latency(ms)'), lv_key('IOPS'), lv_key('처리량'), lv_key('Network 사용률'), lv_key('고객 확인')], ['cpu', 'cpu_util', 'disk_util', 'latency', 'iops', 'throughput', 'net_util', null]);
$m7 = "fas1> ifconfig -a\ne0a: flags=0x2f4c867<UP,BROADCAST,RUNNING,MULTICAST,TCPCKSUM> mtu 1500\n\tinet 192.168.10.5 netmask 0xffffff00 broadcast 192.168.10.255\n\tpartner inet 192.168.10.6 (not in use)\ne0b: flags=0x2f4c866<BROADCAST,RUNNING> mtu 1500\nlo: flags=0x1948049<UP,LOOPBACK,RUNNING,MULTICAST,TCPCKSUM> mtu 8160\n\tinet 127.0.0.1 netmask 0xff000000 broadcast 127.0.0.1\nfas1> fcp show adapter\nSlot:                    0c\nDescription:             Fibre Channel Target Adapter 0c\nStatus:                  ONLINE\nLink Data Rate:          4 Gbit\n";
$lv7 = lv_parse($m7);
t('7-Mode ifconfig -a: 포트·IP/마스크(0xffffff00 → /24), partner·loopback 은 뺌 / fcp show adapter: 포트·상태·속도', [array_column($lv7['lifs'], 'ip'), $lv7['lifs'][0]['port'] ?? null, $lv7['lifs'][0]['node'] ?? null, $lv7['fc'][0]['port'] ?? null, $lv7['fc'][0]['st'] ?? null, $lv7['fc'][0]['speed'] ?? null], [['192.168.10.5/24'], 'e0a', 'fas1', '0c', 'ONLINE', '4']);
$e7 = ['parsed' => ['lv' => $lv7]]; t('Network 구성·FC 구성이 한 표에 나란한 양식: 두 번째 Port 부터 FC 줄로 (UP(4Gb))', lv_rows($e7, 'Network 구성 · FC 구성', ['Port', 'IP', 'Port', 'Link상태']), [['e0a', '192.168.10.5/24', '0c', 'UP(4Gb)']]);
t('표 종류를 머리글로 정함: Port·IP = 네트워크, Port·Link = FC, LUN 명·용량 = LUN, 노드·CPU·Disk = 사용률, 그 밖은 없음', [lv_table_kind('', ['Port', 'IP']), lv_table_kind('', ['Port', 'Link상태']), lv_table_kind('', ['LUN 명', '용량']), lv_table_kind('', ['노드', 'CPU', 'Disk']), lv_table_kind('', ['일자', '작업자'])], ['net', 'fc', 'lun', 'util', null]);
$pf = ['metrics' => [['group' => 'latency', 'counter' => 'avg_latency', 'object' => 'volume', 'unit' => 'us', 'avg' => 1250, 'p95' => 3000, 'max' => 5000], ['group' => 'ops', 'counter' => 'total_ops', 'object' => 'system', 'unit' => '/s', 'avg' => 15320.4, 'p95' => 1, 'max' => 2], ['group' => 'cpu', 'counter' => 'cpu_busy', 'object' => 'system', 'unit' => '%', 'avg' => 41.5, 'p95' => 60, 'max' => 77]]];
$ev = lv_eq(['parsed' => [], 'perf_lv' => $pf]);
t('성능 파일(성능 아카이브)에서: 지연시간(µs → ms)·IOPS·CPU 사용률, sysstat 이 없을 때', [$ev['latency'], $ev['iops'], $ev['cpu_util'], $ev['throughput']], ['1.25 ms', '15,320', '41.5% (최대 77%)', '']);
t('로그도 성능 파일도 없으면 모두 빈칸 (추정 금지)', array_filter(lv_eq(['parsed' => []])), []);
$m3 = "c1::> system node run -node c1-01 -command sysconfig -a\n\tSystem Serial Number: 952200000111 (c1-01)\n\tslot 0: System Board 2.4 GHz (System Board XXXVIII F3)\n\t\tProcessors:         16\n\t\tProcessor type:     Intel(R) Xeon(R) CPU D-1587 @ 2.40GHz\n\t\tMemory Size:        131072 MB\n\tslot 0: NVMEM\n\t\tMemory Size:        8190 MB\n\nc1::> lun show\nVserver   Path                            State   Mapped   Type        Size\n--------- ------------------------------- ------- -------- -------- --------\nsvm1      /vol/d/lunA                     online  mapped   linux       700GB\nsvm1      /vol/d/lunB                     offline unmapped linux        10GB\n2 entries were displayed.\n\nc1::> lun mapped show\nVserver    Path                                      Igroup   LUN ID  Protocol\n---------- ----------------------------------------  -------  ------  --------\nsvm1       /vol/d/lunA                               APPGRP        0  fcp\n\n";
$e3 = ['parsed' => ['lv' => lv_parse($m3)]]; $h3 = lv_hw_table($e3); [$u3, $un3, $uo3] = lv_lun_table($e3, 1);
echo "\n[③ Memory·LUN 목록을 표준 보고서에도 (2026-12-11 \"진행해줘\")]\n";
t('하드웨어 사양 표: sysconfig -a 의 클럭·프로세서 수·Memory·NVRAM 을 노드별로', [$h3[0] ?? null, array_slice($h3[1] ?? [], 1, 4)], [['노드', 'CPU 클럭', '프로세서 수', 'Memory', 'NVRAM', '프로세서 종류'], ['2.4 GHz', '16', '131072 MB', '8190 MB']]);
t('LUN 현황 표: 경로·용량·상태·매핑, 줄 수 제한과 전체·오프라인 개수', [count($u3), $un3, $uo3, $u3[1][1] ?? null, $u3[1][4] ?? null], [2, 2, 1, '/vol/d/lunA', 'Mapped (APPGRP)']);
t('로그에 없으면 표도 없음 (추정 금지)', [lv_hw_table(['parsed' => []]), lv_lun_table(['parsed' => []])[0], lv_hw_note(['parsed' => []])], [[], [], '']);
t('포함 항목에 하드웨어 사양(kpi 뒤)·LUN 현황(vol 뒤), PDF·PPT·엑셀 모두 그리기', [array_search('hw', array_column(INC_ITEMS, 0)) - array_search('kpi', array_column(INC_ITEMS, 0)), array_search('lun', array_column(INC_ITEMS, 0)) - array_search('vol', array_column(INC_ITEMS, 0)), strpos((string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/pdf_report.php'), "lv_lun_table(\$e, 30)") !== false, strpos((string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/pptx_report.php'), 'function p_lun(') !== false, strpos((string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/xlsx.php'), "\$parts['hw']") !== false], [1, 1, true, true, true]);
$gl = ['v' => LF_V, 'lh' => 1.5, 'imgs' => [], 'pages' => [['w' => 595, 'h' => 842, 'items' => [['t' => 'tbl', 'id' => 't0', 'x' => [40, 140, 240, 340, 440], 'y' => [60, 76], 'bc' => '000000', 'bw' => 0.5, 'cells' => [
    $cell(0, 0, '모델명', 'F2F2F2', 1), $cell(0, 1, 'FASX'), $cell(0, 2, 'CPU 사용률', 'F2F2F2', 1), $cell(0, 3, '50%')]], ['t' => 'tbl', 'id' => 't1', 'x' => [40, 140, 240, 340, 440], 'y' => [100, 116, 132, 148], 'bc' => '000000', 'bw' => 0.5, 'cells' => [$cell(0, 0, 'Port', 'D9D9D9', 1), $cell(0, 1, 'IP', 'D9D9D9', 1), $cell(0, 2, 'Port', 'D9D9D9', 1), $cell(0, 3, 'Link상태', 'D9D9D9', 1),
    $cell(1, 0, 'e0z'), $cell(1, 1, '1.1.1.1/24'), $cell(1, 2, '9z'), $cell(1, 3, 'UP(1Gb)'), $cell(2, 0, 'e0y'), $cell(2, 1, '1.1.1.2/24'), $cell(2, 2, ''), $cell(2, 3, '')]]]]]];
$gg = ff_guess(lf_blocks($gl), '', 'regular'); $lt = array_values(array_filter($gg['rows'], function ($r) { return $r['list'] === 'logtbl'; }));
t('원본 그대로 채우기(PPT·엑셀·워드)에서도: CPU 사용률 칸은 로그 값 자리, Port·IP·Link 표는 로그에서 읽는 표', [in_array('{{eq1_lv.cpu_util}}', $gg['cells'], true), count($lt), $lt[0]['cols'] ?? null, count(array_filter(ff_clean($gg)['rows'], function ($r) { return !empty($r['cols']); }))], [true, 1, ['Port', 'IP', 'Port', 'Link상태'], 1]);
$ctxL = ['equipments' => [['seq' => 1, 'id' => 5, 'parsed' => ['lv' => $lv7]]]];
t('로그에서 읽는 표의 줄: 머리글 순서대로 (견본 줄은 버림)', array_map('array_values', ff_list_rows($lt[0] ?? ['list' => 'logtbl', 'cols' => []], $ctxL)), [['e0a', '192.168.10.5/24', '0c', 'UP(4Gb)', '1']]);
$spL = ['inputs' => [['key' => 'cpu_util', 'label' => 'CPU 사용률', 'scope' => 'eq'], ['key' => 'memo', 'label' => '비고', 'scope' => 'eq']], 'sections' => [['type' => 'eq_start'], ['type' => 'table', 'title' => 'Network 구성', 'columns' => ['Port', 'IP'], 'rows' => []], ['type' => 'eq_end']]];
$eqL = ['5' => ['parsed' => ['lv' => $lv7, 'util' => ['nodes' => [['node' => 'fas1', 'cpu_avg' => 20, 'cpu_max' => 30, 'disk_avg' => null, 'disk_max' => null, 'net_in_mbps' => null, 'net_out_mbps' => null]], 'ifaces' => [], 'cluster' => null]]]];
$a1 = lv_effective($spL, [], $eqL); $a2 = lv_effective($spL, lv_seed_marks(['_eq' => ['5' => ['cpu_util' => '지난달 10%', 'memo' => '지난 비고']], '1@5' => ['title' => 'Network 구성', 'rows' => [['e9', '9.9.9.9']]]]), $eqL);
$a3 = lv_effective($spL, ['_eq' => ['5' => ['cpu_util' => '엔지니어 25%']], '1@5' => ['title' => 'Network 구성', 'rows' => [['e8', '8.8.8.8']]]], $eqL);
t('[작성 시 입력]의 값: 로그 값이 기본값, 지난 보고서·양식 견본에서 이어받은 값보다 로그가 앞섬, 엔지니어가 고친 값이 가장 앞섬, 로그와 상관없는 칸(비고)은 이어받은 값 그대로',
    [$a1['_eq']['5']['cpu_util'], $a1['1@5']['rows'], $a2['_eq']['5']['cpu_util'], $a2['_eq']['5']['memo'], $a2['1@5']['rows'], $a3['_eq']['5']['cpu_util'], $a3['1@5']['rows'], $a1['_auto']['eq']['5']], ['20% (최대 30%)', [['e0a', '192.168.10.5/24']], '20% (최대 30%)', '지난 비고', [['e0a', '192.168.10.5/24']], '엔지니어 25%', [['e8', '8.8.8.8']], ['cpu_util']]);
$sv = lv_save_clean(['_eq' => (object)['5' => ['cpu_util' => '20% (최대 30%)', 'memo' => '새 비고']], '1@5' => ['rows' => [['e0a', '192.168.10.5/24']]]], [], lv_effective($spL, [], $eqL), $spL);
t('[입력 저장]: 로그 값과 같은 칸·표는 저장하지 않아 다음에 로그가 바뀌면 따라감, 적은 칸(비고)은 저장', [array_keys((array)$sv['_eq']->{'5'}), isset($sv['1@5'])], [['memo'], false]);
t('파서 판(PARSE_V)을 올려 예전에 올린 로그도 다시 읽음 (로그 값 lv)', [PARSE_V >= 11, isset(parse_text("x::> version\nNetApp Release 9.1\n")['lv'])], [true, true]);

echo "\n[② 스캔·사진 양식을 AI 로 읽어 원본 모양 배치로]\n";
$vp = vf_page(['items' => [
    ['t' => 'txt', 'x' => 100, 'y' => 50, 'w' => 500, 'h' => 30, 'tx' => '점검 보고서', 'sz' => 34, 'b' => true, 'co' => '#1f4e79', 'al' => 'c'],
    ['t' => 'txt', 'x' => 'x', 'y' => 10, 'tx' => '자리 없음'], ['t' => 'txt', 'x' => 10, 'y' => 10, 'tx' => ''],
    ['t' => 'tbl', 'x' => [100, 500, 900, 500.5], 'y' => [200, 250, 300], 'cells' => [['r' => 0, 'c' => 0, 'cs' => 9, 'tx' => '머리', 'bg' => 'zz'], ['r' => 0, 'c' => 1, 'tx' => '겹침'], ['r' => 5, 'c' => 0, 'tx' => '밖'], ['r' => 1, 'c' => 1, 'tx' => '값']]],
    ['t' => 'line', 'x0' => 0, 'y0' => 500, 'x1' => 1200, 'y1' => 500, 'w' => 9], ['t' => 'rect', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50, 'fill' => 'FFFFFF'],
    ['t' => 'logo', 'x' => 0, 'y' => 0, 'w' => 1000, 'h' => 900], ['t' => 'logo', 'x' => 800, 'y' => 10, 'w' => 100, 'h' => 50, 'sig' => true], ['t' => 'logo', 'x' => 800, 'y' => 10, 'w' => 100, 'h' => 50], ['t' => 'chart']]], 595.28, 841.89, function ($x, $y, $w, $h) { return "L$x"; });
$vt = array_values(array_filter($vp['items'], function ($i) { return $i['t'] === 'tbl'; }))[0] ?? null; $vx = array_values(array_filter($vp['items'], function ($i) { return $i['t'] === 'txt'; }));
t('AI 가 읽은 자리(0~1000)를 pt 로: 글 x·y·크기, 색 코드 정리, 자리나 글이 없는 글은 버림', [count($vx), round($vx[0]['x'], 1), round($vx[0]['y'], 1), $vx[0]['sz'], $vx[0]['co'], $vx[0]['b'], $vx[0]['al']], [1, 59.5, 42.1, 20.24, '1F4E79', 1, 'c']);
t('표: 선 자리는 정렬·붙은 선 합침, 넘치는 병합은 표 안으로, 겹치는 칸·표 밖 칸은 버리고 빈 자리는 빈 칸으로 채움', [count($vt['x']), $vt['cells'][0]['cs'], $vt['cells'][0]['tx'], $vt['cells'][0]['bg'], count($vt['cells']), implode(',', array_column($vt['cells'], 'tx'))], [3, 2, '머리', '', 3, '머리,,값']);
t('선 굵기는 3pt 까지, 흰 네모는 버림, 쪽 대부분을 덮는 그림(원본을 통째로 까는 것)과 서명은 버리고 로고만 잘라 넣음', [array_column(array_filter($vp['items'], function ($i) { return $i['t'] === 'line'; }), 'w'), count(array_filter($vp['items'], function ($i) { return $i['t'] === 'rect'; })), array_column(array_values(array_filter($vp['items'], function ($i) { return $i['t'] === 'img'; })), 'src')], [[3.0], 0, ['L800']]);
$vL = vf_build([['w' => 595.28, 'h' => 841.89, 'img' => null]], [['items' => [['t' => 'tbl', 'x' => [100, 500, 900], 'y' => [100, 150], 'cells' => [['r' => 0, 'c' => 0, 'tx' => '고객사'], ['r' => 0, 'c' => 1, 'tx' => '견본']]]]], '_unread' => ['2쪽 메모', '', 3]], sys_get_temp_dir());
t('배치로 정리(lf_tidy): 표 번호가 붙고, 읽지 못한 곳은 글만 남김, AI 로 읽었다는 표시', [$vL['pages'][0]['items'][0]['id'] ?? null, $vL['unread'], $vL['vision'], lf_blocks($vL)[0]['id'] ?? null], ['t0', ['2쪽 메모'], 1, 'g1.t0']);
t('AI 가 표·글을 하나도 못 찾으면 오류로 알림 (빈 양식을 만들지 않음)', (function () { try { vf_build([['w' => 595, 'h' => 842, 'img' => null]], [['items' => []]], sys_get_temp_dir()); return 'no'; } catch (Exception $e) { return $e->getMessage(); } })(), 'AI 가 양식에서 표·글을 찾지 못했습니다.');
t('AI 답에서 JSON 만 꺼냄 (앞뒤 설명은 무시), 형식이 틀리면 오류', [count(vf_json("읽었습니다:\n{\"pages\":[{\"items\":[]}]}\n끝")['pages']), (function () { try { vf_json('{"pages":'); return 'no'; } catch (Exception $e) { return 'err'; } })()], [1, 'err']);
$vd = sys_get_temp_dir() . '/vf_' . bin2hex(random_bytes(3)); @mkdir($vd); $im = imagecreatetruecolor(1000, 2000); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255)); imagefilledrectangle($im, 800, 20, 950, 120, imagecolorallocate($im, 255, 0, 0)); imagepng($im, "$vd/f.png"); imagedestroy($im);
$vg = vf_pages("$vd/f.png", 'png'); $vi = []; $vc = vf_cropper($vg[0]['img'], "$vd/f.png.lf", 0, $vi); $key = $vc(800, 10, 150, 50); $ci = $key ? imagecreatefrompng("$vd/f.png.lf/" . $vi[$key]['f']) : null;
t('사진 쪽 크기: 세로 사진은 A4 세로 너비(595pt)에 비율대로, 로고 자리는 원본 사진에서 잘라 PNG 로 (빨간 로고)', [$vg[0]['w'], $vg[0]['h'], $vi[$key]['w'] ?? 0, $vi[$key]['h'] ?? 0, $ci ? imagecolorat($ci, 10, 30) : null], [595.28, 1190.56, 150, 100, 0xFF0000]);
$vb = vf_img_block('png', str_repeat('x', 10)); t('AI 로 보내는 그림 블록 형식 (작은 그림은 그대로)', [$vb['type'], $vb['source']['media_type']], ['image', 'image/png']);
file_put_contents("$vd/f.png.lf/vision.json", json_encode($vL)); t('AI 로 읽어 둔 배치가 있으면 사진도 배치 양식(lf_can), 없으면 아님', [lf_can("$vd/f.png"), vf_can_read("$vd/f.png", 'png'), lf_layout("$vd/f.png")['vision'] ?? 0, (function () use ($vd) { @copy("$vd/f.png", "$vd/g.png"); return lf_can("$vd/g.png"); })()], [true, true, 1, false]);
t('배치 양식 형식 목록에 사진이 들어감 (보고서·미리보기·채울 칸 찾기가 같은 길로)', [LF_EXT, in_array('png', VF_EXT, true)], [['pdf', 'png', 'jpg', 'jpeg'], true]);

echo "\n[MRS 기존 디자인 변형본 (2026-12-11)]\n";
$lib42 = file_get_contents("$api/lib.php"); $fr42 = file_get_contents("$api/routes/forms.php");
t('스키마 v42: 양식에 변형본 표시(variant_of)와 AI 의견(ai_note) 칸, 설치 SQL 에도', [SCHEMA_V >= 42, strpos($lib42, "'variant_of' => 'INT'") !== false, strpos(file_get_contents(dirname($api) . '/database.sql'), 'variant_of INT, ai_note MEDIUMTEXT') !== false], [true, true, true]);
t('변형본은 원본 그대로 채우지 않음(늘 MRS 디자인), 원본 파일은 마지막 양식을 지울 때만 지움', [ff_src(['source_path' => 'forms/x.pptx', 'variant_of' => 3]), strpos($fr42, "SELECT COUNT(*) FROM mrs_form WHERE source_path=? AND id<>?") !== false, strpos($fr42, 'FORM_VARIANT_HINT') !== false], [null, true, true]);
echo "\n[업데이트 뒤 로그인 500 (2026-12-11 \"zip파일을 업데이트 했는데 이런에러난다\")]\n";
$ix = (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/index.php');
t('API 는 빠진 파일·PHP 오류를 빈 500 대신 JSON 으로 알려 줌 (어떤 파일인지, PHP 버전)', [strpos($ix, '서버에 파일이 빠져 있습니다') !== false, strpos($ix, "register_shutdown_function(function () {\n    \$e = error_get_last()") !== false, strpos($ix, 'PHP_VERSION') !== false], [true, true, true]);
echo "\n[공용 점검보고서 기본 구성 (2026-12-11 \"표지(서명),이력,고객정보,현재장비 운영건전성평가,장비현황,디스크현황,AGGR현황,볼륨현황,inode현황,네트웍현황,장비별,서명 이것을 기본으로\" · \"로그 진단의견도 … 엔지니어 의견도\" · \"로그 명령어별 상태 조견표\" · \"로그에 있는 명령어만\")]\n";
$cat = array_column(inc_catalog('regular', ['cdot']), null, 'key');
$must = ['cover', 'history', 'info', 'health', 'target', 'sum_disk', 'sum_aggr', 'sum_vol', 'sum_inode', 'sum_net', 'sum_cmd', 'findings', 'opinion', 'final'];
t('정기점검: 기본 항목은 모두 필수(뺄 수 없음)', array_values(array_filter($must, function ($k) use ($cat) { return empty($cat[$k]['locked']); })), []);
t('기본 항목 이름: 고객 정보 · 현재 장비 운영 건전성 평가 · 장비 현황', [$cat['info']['label'], $cat['health']['label'], $cat['target']['label']], ['고객 정보', '현재 장비 운영 건전성 평가', '장비 현황']);
t('추가 항목(하드웨어 사양·LUN·사용률·판정 기준·범위·육안)은 그대로 고를 수 있음', array_map(function ($k) use ($cat) { return !empty($cat[$k]['locked']); }, ['hw', 'lun', 'util', 'criteria', 'scope', 'visual']), [false, false, false, false, false, false]);
t('장비별 쪽 디스크·AGGR·볼륨은 기본 현황과 겹쳐 처음 기본값은 끔', [inc_default('disks', 'regular', ['PM'], 2), inc_default('aggr', 'regular', ['PM'], 2), inc_default('vol', 'special', ['PM'], 2)], [false, false, false]);
t('현장 점검표·작업계획서는 예전 그대로 (표지 뺄 수 있음, 기본 현황 없음)', [empty(array_column(inc_catalog('sheet', ['cdot']), null, 'key')['cover']['locked']), isset(array_column(inc_catalog('workplan'), null, 'key')['sum_disk'])], [true, false]);
$e1 = ['seq' => 1, 'name' => 'A', 'cmd_all' => [['id' => 'df', 'group' => '사용량', 'point' => 'inode', 'cmd' => 'df -i', 'status' => 'warning', 'kind' => 'base', 'ord' => 1]], 'parsed' => ['volumes' => [['node' => 's', 'name' => 'v1', 'total_gb' => 10, 'used_gb' => 5, 'pct' => 50, 'inode_pct' => 90], ['node' => 's', 'name' => 'v2', 'total_gb' => 10, 'used_gb' => 9, 'pct' => 95, 'inode_pct' => null]], 'aggregates' => []]];
$e2 = ['seq' => 2, 'name' => 'B', 'cmd_all' => [], 'parsed' => ['volumes' => [], 'aggregates' => []]];
[$ct] = std_cmd_table([$e1, $e2]);
t('명령어별 상태 조견표: 로그에 있는 명령어만, 장비별 상태 (없는 장비는 로그 없음)', array_slice($ct, 1), [['사용량', 'inode', 'df -i', '주의', '로그 없음']]);
t('명령어가 하나도 없으면 표 없음', std_cmd_table([$e2])[0], []);
t('inode 현황: inode 값이 있는 볼륨만, 85% 이상 Warning', array_slice(std_inode_table([$e1])[0], 1), [['#1 A', 's', 'v1', '90%', 'Warning']]);
t('볼륨 현황: 사용률 높은 순, 모든 장비 한 표', array_column(array_slice(std_vol_table([$e1, $e2])[0], 1), 2), ['v2', 'v1']);
t('AGGR·디스크·네트워크: 로그에 없으면 빈 표 (추정 금지)', [std_aggr_table([$e2])[0], std_net_table([$e2])[0]], [[], []]);
t('작업계획서·완료 보고서에는 기본 현황을 넣지 않음', [std_sections(['report' => ['type' => 'workplan'], 'equipments' => [$e1]], 30), count(std_sections(['report' => ['type' => 'regular'], 'equipments' => [$e1, $e2]], 30))], [[], 6]); // 2대 기준 6개 (1대는 2026-12-12 부터 조견표 대신 점검 항목 결과라 5개)
echo "\n[장비 1대 공용 보고서 한 흐름 (2026-12-12 \"1대일 경우에는 … 시스템1로 해서 따로 장을 별도로 만들 필요는 없는 것 같다\")]\n";
t('1대 공용 보고서 판정: 정기·특별·고객 양식 종류의 장비 1대만 (2대·작업계획서·완료 보고서는 아님)', [std_one(['report' => ['type' => 'regular'], 'equipments' => [$e1]]), std_one(['report' => ['type' => 'special'], 'equipments' => [$e1]]), std_one(['report' => ['type' => 'regular'], 'equipments' => [$e1, $e2]]), std_one(['report' => ['type' => 'workplan'], 'equipments' => [$e1]]), std_one(['report' => ['type' => 'regular', 'done' => ['k' => 1]], 'equipments' => [$e1]])], [true, true, false, false, false]);
t('1대는 명령어 조견표 대신 점검 항목 결과 (2대 이상은 조견표 그대로)', [in_array('sum_cmd', array_column(std_sections(['report' => ['type' => 'regular'], 'equipments' => [$e1]], 30), 'key'), true), in_array('sum_cmd', array_column(std_sections(['report' => ['type' => 'regular'], 'equipments' => [$e1, $e1 + ['seq' => 2]]], 30), 'key'), true)], [false, true]);
$P = parse_text("C::*> vol show\nVserver   Volume       Aggregate    State      Type       Size  Available Used%\n--------- ------------ ------------ ---------- ---- ---------- ---------- -----\nsvm01     data01       aggr1        online     RW         30TB    10.33TB   63%\n1 entries were displayed.\n\nC::*> df -i\nFilesystem               iused      ifree  %iused  Mounted on\n/vol/data01/           900000     100000     90%  /vol/data01/\n");
t('df -i 의 inode 사용률이 vol show 볼륨에도 들어감', array_column($P['volumes'], 'inode_pct', 'name')['data01'] ?? null, 90);
echo "\n[원본 모양 미리보기·남는 쪽 (2026-12-11 \"그대로 만든거냐\", \"미리보기에는 원본 데이타가 없는 빈칸으로\")]\n";
$lfs2 = (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/layout_form.php'); $ffs2 = (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/form_fill.php');
t('장비 묶음보다 긴 묶음의 남는 쪽(스냅미러 상태 등)은 버리지 않고, 그 쪽 표는 견본 줄 대신 장비 공통 [작성 시 입력] 표로', [strpos($lfs2, "array_slice(\$pages, 0, count(\$groups[1]))") !== false, strpos($lfs2, "'list' => 'extra', 'eq' => 0") !== false, strpos($ffs2, "foreach ((\$n > 0 ? \$eqs : []) ?: [null] as \$e)") !== false], [true, true, true]);
$er = error_reporting(E_ALL & ~E_WARNING); $bc = fb_blank_ctx(); error_reporting($er); t('빈 양식 미리보기 값: 고객·장비·진단 값은 모두 빈칸', [$bc['customer']['name'], $bc['equipments'][0]['model'], $bc['diagnosis'], count($bc['equipments']), fb_in_val(['key' => 'cpu', 'label' => 'CPU'], [], $bc)], ['', '', '', 1, '']);
echo "\n[보고서 화면·고객 양식 요청 5가지 (2026-12-11 23:33 \"엔지니어 의견\", \"전체 양식을 검토\", \"과거이력 넣을시 저장 안되고\", \"AI조언 빈칸 동일한 높이\", \"체크 박스와 저장 버튼은 일렬\")]\n";
$raw = [['date' => '2025-03-01', 'engineer' => '대장작업자', 'kind' => '정기점검', 'target' => '스토리지', 'result_label' => '', 'note' => '대장에 넣은 과거 줄', 'summary' => ''],
    ['date' => '2025-09-09', 'engineer' => '대장작업자', 'kind' => '정기점검', 'target' => '', 'result_label' => '', 'note' => '양식 칸과 같은 날짜', 'summary' => ''],
    ['date' => '2026-12-01', 'engineer' => '이번작업자', 'kind' => '정기점검', 'target' => 'K1', 'result_label' => '정상', 'note' => '', 'summary' => '', 'cur' => true]];
t('MRS 모양 고객 양식의 점검 이력 표: 대장의 과거 줄 + 양식 칸에 적은 줄(같은 날짜는 적은 대로), 날짜 순, 이번 점검 줄은 맨 아래', fb_history_ledger(['No.', '제품', '일자', '작업자', '작업내용'], $raw, [['', '스토리지', '2024-01-02', '양식칸', '양식에 적은 줄'], ['', 'X', '2025-09-09', '직접', '직접 고친 줄']]),
    [['1', '스토리지', '2024-01-02', '양식칸', '양식에 적은 줄'], ['2', '스토리지', '2025-03-01', '대장작업자', '대장에 넣은 과거 줄'], ['3', 'X', '2025-09-09', '직접', '직접 고친 줄'], ['4', 'K1', '2026-12-01', '이번작업자', '12월 정기점검']]);
t('점검 이력 표 열 이름 읽기 (일자·작업자·작업내용·구분·결과·No.·제품)', array_map('fb_history_col', ['점검일자', '담당 엔지니어', '작업내용', '구분', '판정', 'No.', '제품', '비고']), ['date', 'engineer', 'work', 'kind', 'result', 'seq', 'target', 'work']);
$rsv = (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/report_service.php');
t('MRS 모양 양식을 만들 때 점검 이력 표가 있으면 이력 대장을 읽음 (포함 항목을 꺼 두었어도)', strpos($rsv, "!empty(\$x['history']); })) \$full['history'] = history_for_report(\$r, \$full);") !== false, true);
t('필수 항목 이름: 엔지니어 최종 Comment → 엔지니어 의견', [strpos($rsv, "\$miss[] = '엔지니어 의견';") !== false, strpos($rsv, "\$miss[] = '엔지니어 최종 Comment';")], [true, false]);
$js5 = js_src($api); $css5 = (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/assets/app.css');
t('보고서 화면: ⑤ 엔지니어 의견(필수) 제목 (2026-12-16 번호 ⑥→⑤), 서명·발송은 ⑦, 화면에 "엔지니어 최종 Comment" 글이 남지 않음', [strpos($js5, '⑤ 엔지니어 의견 <span class="chip critical">필수</span>') !== false, strpos($js5, '<h3>⑦ ${SG.required') !== false, mb_substr_count($js5, '엔지니어 최종 Comment')], [true, true, 0]);
t('높이: 진단 의견 칸 420→272(서식 줄 포함 30% 낮게), 엔지니어 의견 칸 90→108(20% 높게), AI 조언 칸은 진단 의견 칸 높이를 따라감', [strpos($css5, '.pair .dx-ed, .pair .dx #diag.dx-raw { height: 272px;') !== false, strpos($css5, '#sec-5 #final { height: 108px;') !== false, strpos($js5, 'sec.style.setProperty("--pair-box-h"') !== false], [true, true, true]);
t('2026-12-16 ③ 은 확정 체크+[저장]만 (AI 조언 받기와 같은 버튼 줄), [④ 보고서 생성] 버튼 없음, 보고서는 ⑥ [최종 확정 · 보고서 생성] 때', [strpos($js5, '<div class="foot"><div class="small muted diag-next">') !== false, strpos($js5, '<div class="row diag-okrow">') !== false, strpos($js5, '④ 보고서 생성'), strpos($js5, 'id="fin-btn">${I.ok} 최종 확정 · 보고서 생성</button>') !== false, strpos($css5, '.pair > .card > .foot { margin-top: auto;') !== false], [true, true, false, true, true]);
t('2026-12-16 단계 번호: ④ 육안 점검 · ⑤ 엔지니어 의견 · ⑥ 최종 확정·보고서 생성 · ⑦ 발송', [strpos($js5, '④ 육안 점검 최종 선택') !== false, strpos($js5, '"엔지니어 검토·저장", "육안 점검", "엔지니어 의견", "최종 확정·보고서 생성"') !== false, strpos($js5, '⑥ 엔지니어 의견')], [true, true, false]);
t('2026-12-16 서버: 최종 확정은 검토본 없이도 됨(AI 조언 필수), 확정 때 분석 후 파일 생성, 임시 저장 길 final-draft', [strpos($api5 = api_src($api), "먼저 보고서(검토본)를 생성하세요"), strpos($api5, "route('PUT', 'reports/(\\d+)/final-draft'") !== false, strpos($api5, 'run_analysis(report_get($id)); $warn = generate_files(report_get($id), true);') !== false], [false, true, true]);
t('MRS 모양 양식 크게 보기 = 양식 전체(모든 쪽) PDF 미리보기', [strpos($js5, 'id="fpv-pdf"') !== false, strpos($js5, 'apiUrl("forms/preview"), { method: "POST"') !== false], [true, true]);
echo "\n[진단 항목 실제 내용 (2026-12-15 \"로그 에러 내용이 뭔지 잘 모르겠다.. 설명이 있어야 구분 가능\")]\n";
$EVL = "C::*> event log show\nTime                Node             Severity      Event\n------------------- ---------------- ------------- ---------------------------\n"
    . "12/14/2026 10:00:00 C-01             EMERGENCY     callhome.battery.low: Call home for BATTERY LOW.\n"
    . "12/10/2026 09:00:00 C-02             ERROR         wafl.vol.full: Insufficient space on volume v1@vserver:abc to perform operation.\n"
    . "12/12/2026 09:00:00 C-01             ERROR         wafl.vol.full: Insufficient space on volume v2@vserver:abc to perform operation.\n"
    . "12/11/2026 08:00:00 C-02             ERROR         wafl.vol.full: Insufficient space on volume v1@vserver:abc to perform operation.\n"
    . "12/09/2026 01:00:00 C-01             ERROR         secd.dns.srv.lookup.failed: DNS SRV lookup failed\n\n"
    . "Mon Dec 14 10:23:45 KST [fas01:raid.disk.missing:error]: Disk 0a.00.1 is missing\n";
$EP = merge_parsed([parse_text($EVL)]); $G = array_column($EP['events']['groups'] ?? [], null, 'event');
t('이벤트를 이름별로 묶어 건수·처음·마지막 시각·노드·대표 메시지(원문)를 모음', [$G['wafl.vol.full']['count'] ?? 0, $G['wafl.vol.full']['first'] ?? '', $G['wafl.vol.full']['last'] ?? '', $G['wafl.vol.full']['nodes'] ?? [], mb_substr($G['wafl.vol.full']['msg'] ?? '', 0, 28)],
    [3, '2026-12-10 09:00:00', '2026-12-12 09:00:00', ['C-02', 'C-01'], 'Insufficient space on volume']);
t('7-Mode 메시지: 연도가 없으면 연도 없이(지어내지 않음), 노드는 [노드:이벤트:등급] 의 노드', [$G['raid.disk.missing']['first'] ?? '', $G['raid.disk.missing']['nodes'] ?? []], ['12-14 10:23:45', ['fas01']]);
t('EMERGENCY·ALERT 는 건수가 적어도 앞에, ERROR 는 많은 순서', array_column($EP['events']['groups'], 'event'), ['callhome.battery.low', 'wafl.vol.full', 'raid.disk.missing', 'secd.dns.srv.lookup.failed']);
$X = ems_explain('wafl.vol.full', 'error');
t('이벤트 설명: 한글 뜻 + NetApp EMS 설명서 원문(설명·조치) + 설명서 주소', [$X['ko'], strpos($X['desc'], 'This message occurs') === 0, $X['action'] !== '', $X['url']], ['볼륨이 가득 차 쓰기 요청을 처리하지 못함', true, true, 'https://docs.netapp.com/us-en/ontap-ems/wafl-vol-events.html']);
t('목록에 없는 이벤트는 앞부분(그룹)으로 한글 뜻, 원문이 없으면 빈칸', [ems_explain('raid.disk.missing', 'error')['ko'], ems_explain('raid.disk.missing', 'error')['desc'], ems_explain('zz.unknown.thing')['ko']], ['RAID 그룹 안 디스크 상태 이상', '', '']);
t('공식 설명서에서 뽑은 이벤트 목록이 들어 있음 (EMERGENCY·ALERT·ERROR 3천 종 이상)', count(ems_catalog()['e']) > 3000, true);
$anz = function ($p, $x = []) { $er = error_reporting(E_ALL & ~E_WARNING); $a = analyze([], $p, $x); error_reporting($er); return $a; }; // 시험에는 DB 설정이 없어 생기는 경고만 숨김
$EA = $anz($EP); $EF = array_column($EA['findings'], null, 'title');
t('진단 제목은 그대로 (무시 키가 바뀌지 않음): EMERGENCY/ALERT 이벤트 N건, ERROR 이벤트 N건', [isset($EF['EMERGENCY/ALERT 이벤트 1건']), isset($EF['ERROR 이벤트 5건']), finding_key($EF['ERROR 이벤트 5건'] ?? [])], [true, true, '시스템 로그|ERROR 이벤트 #건']);
$EV = $EF['ERROR 이벤트 5건']['evidence'] ?? [];
t('ERROR 진단 근거: 이름별 3종, 많은 순서, 한 줄 요약에 이름·뜻·건수', [$EV['kind'] ?? '', $EV['kinds'] ?? 0, array_column($EV['rows'] ?? [], 'event'), mb_strpos($EF['ERROR 이벤트 5건']['detail'] ?? '', 'wafl.vol.full 3건: 볼륨이 가득 차 쓰기 요청을 처리하지 못함 / ') === 0],
    ['events', 3, ['wafl.vol.full', 'raid.disk.missing', 'secd.dns.srv.lookup.failed'], true]);
$HA = "C::*> system health alert show -instance\n                  Node: C-01\n               Monitor: node-connect\n              Alert ID: DualPathToDiskShelf_Alert\n     Alerting Resource: 50:05:0c:c1:02:00:aa:bb\n    Perceived Severity: Major\n        Probable Cause: Connection_establishment_error\n           Description: Disk shelf 2 does not have two paths to controller C-01.\n    Corrective Actions: 1. Halt controller C-01.\n                        2. Connect disk shelf 2 via two paths.\n\n";
$HP = parse_text($HA); $HF = $anz($HP, log_extra_findings($HP))['findings']; $HE = null; foreach ($HF as $x) if (($x['evidence']['kind'] ?? '') === 'alerts') $HE = $x['evidence']['rows'][0];
t('헬스 알림 진단 근거: 알림 ID·대상·노드·원인·설명·조치 (여러 줄 조치도 이어 붙임)', [$HE['id'] ?? '', $HE['resource'] ?? '', $HE['node'] ?? '', $HE['cause'] ?? '', $HE['action'] ?? ''],
    ['DualPathToDiskShelf_Alert', '50:05:0c:c1:02:00:aa:bb', 'C-01', 'Connection_establishment_error', '1. Halt controller C-01. 2. Connect disk shelf 2 via two paths.']);
$VP = parse_text("C::*> vol show\nVserver   Volume       Aggregate    State      Type       Size  Available Used%\n--------- ------------ ------------ ---------- ---- ---------- ---------- -----\nsvm01     data01       aggr1        online     RW         10TB    0.5TB   95%\n1 entries were displayed.\n");
$VE = (array_column($anz($VP)['findings'], null, 'title')['고사용률 볼륨 1개 (90% 이상)']['evidence'] ?? []);
t('고사용률 볼륨 진단 근거: 볼륨·사용률·SVM·애그리거트·사용/전체', $VE['rows'][0] ?? null, ['name' => 'data01', 'svm' => 'svm01', 'aggr' => 'aggr1', 'pct' => 95, 'size' => '9728 / 10240 GB (남은 512 GB)']);
t('보고서 표(PDF·PPT 4칸, 엑셀 9칸 원문 포함)와 AI 입력(15줄로 줄임)', [count(ev_evidence_table($EV)[0]), count(ev_evidence_table($EV, 60, true)[0]), count(ai_slim_evidence(['rows' => array_fill(0, 40, ['event' => 'x', 'desc' => str_repeat('a', 500)])])['rows']), mb_strlen(ai_slim_evidence(['rows' => [['desc' => str_repeat('a', 500)]]])['rows'][0]['desc'])], [4, 9, 15, 240]);
$jsE = js_src($api);
t('화면: 한 줄 요약은 늘 보이고, [로그 근거 보기]는 접혀 있음 (보고서·장비·로그 화면 모두)', [substr_count($jsE, '${evLine(f)}'), substr_count($jsE, '${evidenceHtml(f.evidence)}'), strpos($jsE, '<details class="kb-guide ev-box"><summary') !== false, strpos($jsE, '<details class="kb-guide ev-box" open') === false], [3, 3, true, true]);
t('고칠 수 있는 예전 보고서는 열 때 한 번 다시 분석 (확정·서명 끝난 보고서는 그대로)', strpos(api_src($api), "if (\$old && !report_locked(\$r) && !sign_locked(\$r)) { run_analysis(\$r);") !== false, true);

echo "\n[잘리거나 뒤섞인 로그 보정 (2026-12-15 \"로그가 중간에 잘리거나 명령어 출력이 뒤섞이거나 … 보정하여 파서하고, 구별 불가능하고 논리적으로 이해가 안 되는 경우에는 무시\")]\n";
require_once __DIR__ . '/fx_repair.php';
$rp = function ($t) { $p = parse_text($t); return ['aggr' => array_column($p['aggregates'], 'pct', 'name'), 'vol' => array_column($p['volumes'], 'pct', 'name'), 'ck' => array_map(function ($c) { return $c['status']; }, $p['cdot'] ?? []), 'notes' => $p['repair'] ?? []]; };
$kinds = function ($n) { return array_column($n, 'k'); };
$C0 = $rp(fx_repair_clean()); $FX = fx_repair_logs();
t('온전한 로그는 고치지 않음 (원문 그대로, 보정 기록 없음)', [log_repair(fx_repair_clean())['changed'], $C0['notes']], [false, []]);
$x = $rp($FX['swap']);
t('① 뒤 명령 출력이 앞 명령 자리에: 머리줄로 알아보고 서로 제자리로 옮김 → 온전한 로그와 같은 값', [$x['aggr'], $x['vol'], $x['ck']['aggr'] ?? '', $kinds($x['notes'])], [$C0['aggr'], $C0['vol'], 'normal', ['move', 'move']]);
$x = $rp($FX['glued']);
t('② 출력 줄 중간에 붙은 프롬프트는 줄을 나누고, 잘린 앞 조각(aggr2_data)은 빼서 빈칸 (예전: 0% 와 엉뚱한 aggregate "svm1"·"---------" 이 생김)', [array_keys($x['aggr']), isset($x['vol']['vol_a']), $kinds($x['notes'])], [['aggr0_n1', 'aggr1_data'], true, ['split', 'drop']]);
$x = $rp($FX['trunc']);
t('③ 로그 끝이 표 중간에서 잘림: 남은 온전한 줄까지만, 잘린 줄은 버림', [$x['vol']['vol_a'] ?? null, isset($x['vol']['vol_b']) && $x['vol']['vol_b'] !== 12, $x['notes'][0]['msg'] ?? ''], [80, false, '중간에 잘린 줄이라 빼고 읽음 (값은 빈칸)']);
$x = $rp($FX['sum']);
t('④ Used% 가 크기·여유와 맞지 않는 줄(20TB 중 5TB 여유인데 15%)은 버림 → 그 aggregate 는 빈칸 (추정 안 함)', [isset($x['aggr']['aggr1_data']), $x['aggr']['aggr2_data'] ?? null, $kinds($x['notes'])], [false, 10, ['drop']]);
$x = $rp($FX['dup']);
t('⑤ 한 표 안에 같은 볼륨이 다른 값으로 두 번: 둘 다 버림 (다른 명령 df 의 값만 남음)', [$x['vol']['vol_a'] ?? null, mb_strpos($x['notes'][0]['msg'] ?? '', "'vol_a'") !== false], [80, true]);
$x = $rp($FX['inter']);
t('⑥ aggregate 표에 섞인 볼륨 줄: 칸 모양으로 volume show 표로 옮김 (예전: aggregate "svm1" 이 생김)', [isset($x['aggr']['svm1']), $x['vol']['vol_c'] ?? null, $x['aggr'], $kinds($x['notes'])], [false, 50, $C0['aggr'], ['move']]);
$x = $rp($FX['prompt']);
t('⑦ 프롬프트 다음 줄의 명령어·두 번 붙은 프롬프트·명령어 뒤에 붙은 머리줄을 바로잡아 volume show·df 점검이 다시 읽힘', [$x['ck']['volstate'] ?? '', $x['ck']['df'] ?? '', $x['vol'], $kinds($x['notes'])], ['normal', 'normal', $C0['vol'], ['split', 'split']]);
$x = $rp($FX['early']);
t('⑧ 명령 줄보다 먼저 나온 출력(명령 줄 아래는 빈칸): 그 명령어 자리로 옮김', [$x['ck']['aggr'] ?? '', $x['aggr'], $kinds($x['notes'])], ['normal', $C0['aggr'], ['move']]);
$x = $rp($FX['nocmd']);
t('⑨ 명령 줄이 없는 출력이 다른 명령 출력 뒤에 섞임: 머리줄로 알아보고 명령 줄을 붙여 따로 읽음 (df -i 점검을 망치지 않음)', [$x['ck']['aggr'] ?? '', $x['ck']['dfi'] ?? '', $x['aggr']], ['normal', $C0['ck']['dfi'], $C0['aggr']]);
$m7 = "fas1> df -g\nFilesystem               total       used      avail capacity  Mounted on\n/vol/vol0/               160GB        5GB      155GB       3%  /vol/vol0/\n\nfas1> df -Ag\nAggregate                total       used      avail capacity\naggr0                   1200GB      600GB      600GB      50%\n";
$sw = strtr($m7, ["fas1> df -g\n" => "fas1> df -Ag\n", "fas1> df -Ag\n" => "fas1> df -g\n"]); $x = $rp($sw); $y = $rp($m7); ksort($x['ck']); ksort($y['ck']);
t('7-Mode: df -g 와 df -Ag 출력이 서로 바뀐 로그도 제자리로 (온전한 로그와 같은 결과)', [$x['ck'], $x['aggr'], $x['vol'], $kinds($x['notes'])], [$y['ck'], $y['aggr'], $y['vol'], ['move', 'move']]);
t('cDOT df 의 노드별 /vol/vol0/ (Vserver 칸이 다름)는 같은 이름 겹침으로 보지 않음', $C0['vol']['vol0'] ?? null, 1);
t('씬 프로비저닝 볼륨(사용+여유 < 전체)과 스냅샷 예약 초과(100% 넘음)는 정상 줄로 둠', [lr_row_ok('df', ['/vol/thin/', '10TB', '2TB', '1TB', '20%']), lr_row_ok('df', ['/vol/a/.snapshot', '100GB', '150GB', '0GB', '150%'])], [true, true]);
t('df 사용률 반올림 폭 안이면 정상 (5618GB 중 53GB = 0%)', lr_row_ok('df', ['/vol/vol0/', '5618GB', '53GB', '5565GB', '0%']), true);
t('오류로 끝난 명령(df evnet …)·df -s 자리에는 df 출력을 옮기지 않음', [lr_sig_of_cmd(lr_cmd('df  evnet log show')), lr_sig_of_cmd(lr_cmd('df -s')), lr_sig_of_cmd(lr_cmd('df -ig')), lr_sig_of_cmd(lr_cmd('system node run -node * df -A'))], [[], [], ['dfi'], ['dfa']]);
t('보고서 참고란 한 줄', log_repair_line($rp($FX['glued'])['notes']), '로그 보정: 엉뚱한 곳에 붙은 프롬프트·명령어 1곳을 바로잡음 · 잘렸거나 앞뒤가 맞지 않는 조각 1개는 빼고 읽음(해당 값은 빈칸) — storage aggregate show');
t('여러 로그를 합치면 파일별 보정 기록이 모임 → 장비 한 줄', eq_repair_line(['parsed' => merge_parsed([['repair' => $rp($FX['swap'])['notes'], 'file' => 'a.txt'] + empty_parsed(), ['repair' => $rp($FX['sum'])['notes'], 'file' => 'b.txt'] + empty_parsed()])]), '로그 보정: 뒤섞인 출력 2곳을 제 명령어로 옮겨 읽음 · 잘렸거나 앞뒤가 맞지 않는 조각 1개는 빼고 읽음(해당 값은 빈칸) — volume show, storage aggregate show');
t('PARSE_V 15 이상 (예전에 올린 로그는 보고서를 만들거나 로그를 열 때 다시 읽힘)', PARSE_V >= 15, true);
$rsrc = api_src($api) . file_get_contents("$api/inc/pdf_report.php") . file_get_contents("$api/inc/pptx_report.php") . file_get_contents("$api/inc/xlsx.php"); $jsr = js_src($api);
t('보정 기록은 화면(로그 상세·보고서 장비 카드·올릴 때 알림)에만 나오고 고객에게 나가는 PDF·PPT·엑셀에는 없음 (사용자 답 2026-12-15 "보이게 하면 안된다")', [strpos($jsr, 'repairBox(p.repair, l.repair_line)') !== false, strpos($jsr, 'e.repair_line ?') !== false, strpos($rsrc, "\$warn[] = \"{\$f['name']}: {\$rl}\"") !== false, strpos($rsrc, 'pdf_repair_note') !== false, strpos($rsrc, 'p_repair(') !== false, strpos($rsrc, 'eq_repair_line') !== false], [true, true, true, false, false, true]);
$osrc = file_get_contents("$api/inc/pdf_report.php") . file_get_contents("$api/inc/pptx_report.php") . file_get_contents("$api/inc/xlsx.php"); t('PDF·PPT·엑셀 만드는 코드는 로그 보정 줄을 쓰지 않음', [strpos($osrc, 'eq_repair_line') !== false, strpos($osrc, 'repair') !== false], [false, false]);

/* 2026-12-17 사용자 "aggr은 aggr show와 aggr show -instance, snapmirror는 관련 명령어, snapshot과 vol status를 참조": AGGR 실 사용 · 스냅미러 관계·스케줄 · 볼륨 스냅샷 용량·용도를 로그에서 */
$sm = "c1::*> aggr show -instance\n\n                                         Aggregate: aggr1\n                                         Owner Name: c1-01\n                                              Size: 9.56TB\n                                         Used Size: 8.21TB\n                           Total Physical Used Size: 5.37TB\n\n                                         Aggregate: aggr0\n                                         Owner Name: c1-01\n                                              Size: 753GB\n                                         Used Size: 700GB\n                           Total Physical Used Size: 600GB\n\n"
    . "c1::*> df -g\nFilesystem               total       used      avail capacity  Mounted on                 Vserver\n/vol/nasv/               500GB      300GB      200GB      60%  /nasv                      svm1\n/vol/nasv/.snapshot       26GB       17GB        9GB      65%  /nasv/.snapshot            svm1\n/vol/sanv/               800GB      710GB       90GB      89%  ---                        svm1\n/vol/sanv/.snapshot       40GB        2GB       38GB       5%  ---                        svm1\n/vol/a_very_long_volume_name_x/\n                         100GB       10GB       90GB      10%  /long                      svm1\n\n"
    . "c1::*> lun show\nVserver   Path                            State   Mapped   Type        Size\n--------- ------------------------------- ------- -------- -------- --------\nsvm1      /vol/sanv/lun1                  online  mapped   linux       700GB\n\n"
    . "c1::*> snapmirror show -instance\n\n                                  Source Path: svm1:nasv\n                             Destination Path: dr:nasv_dst\n                            Relationship Type: XDP\n                       SnapMirror Schedule: daily\n                                 Mirror State: Snapmirrored\n                          Relationship Status: Idle\n                                      Healthy: true\n\n"
    . "c1::*> snapmirror show\nSource            Destination Mirror  Relationship   Total             Last\nPath        Type  Path        State   Status         Progress  Healthy Updated\n----------- ---- ------------ ------- -------------- --------- ------- --------\nsvm1:sanv   XDP  dr:sanv_dst  Snapmirrored Idle      -         true    -\n\n"
    . "c1::*> job schedule show\nCluster       Name         Type     Description\n------------- ----------- --------- -------------------------------------------\nc1\n              daily       cron      @0:10\n              hourly      cron      @:05\n\n";
$SM = lv_parse($sm); $SP = ['lv' => $SM, 'volumes' => [['node' => 'svm1', 'name' => 'nasv'], ['node' => 'svm1', 'name' => 'sanv']]];
t('aggr show -instance: Size · Used Size · Total Physical Used Size (GB)', [$SM['ag']['aggr1'] ?? null, $SM['ag']['aggr0']['phys'] ?? null], [['node' => 'c1-01', 'size' => 9789.44, 'used' => 8407.04, 'phys' => 5498.88], 600.0]);
t('AGGR 실 사용 줄 = 모든 Aggregate 합 (전체=Size, 실 사용=Total Physical Used, 실 가용=전체-실 사용)', array_map(function ($x) { return (string)round($x, 2); }, lv_aggrphys_rows($SP)[0]), ['total' => '10542.44', 'used' => '9107.04', 'phys' => '6098.88', 'avail' => '4443.56', 'n' => '2']);
t('Aggregate 하나라도 실 사용 값이 없으면 실 사용·실 가용은 빈칸, 전체만 (추정 금지)', array_map(function ($r) { return [$r['phys'], $r['avail'], round($r['total'], 2)]; }, lv_aggrphys_rows(['lv' => lv_parse(str_replace("                           Total Physical Used Size: 600GB\n", '', $sm))])), [[null, null, 10542.44]]);
t('df .snapshot 줄 → 볼륨 스냅샷 용량 사용/전체 GB, Mounted on(junction) → NAS, LUN 있는 볼륨 → SAN', [lv_vol_extra($SP, 'svm1', 'nasv'), lv_vol_extra($SP, 'svm1', 'sanv')], [['snap' => '17/26', 'use' => 'NAS'], ['snap' => '2/40', 'use' => 'SAN']]);
t('df 에서 이름이 길어 다음 줄로 넘어간 볼륨도 읽음 · 로그에 없는 볼륨은 빈칸', [$SM['mnt']['svm1|a_very_long_volume_name_x'] ?? null, lv_vol_extra($SP, 'svm1', 'none')], ['/long', ['snap' => '', 'use' => '']]);
t('snapmirror show -instance · 기본 표 둘 다 관계로 읽고 스케줄 이름은 job schedule show 로 풀이', array_map(function ($r) { return [$r['src'], $r['dst'], $r['state'], $r['status'], $r['healthy'], $r['sched']]; }, lv_sm_rows($SP)), [['svm1:nasv', 'dr:nasv_dst', 'Snapmirrored', 'Idle', 'true', 'daily (매일 00:10 업데이트)'], ['svm1:sanv', 'dr:sanv_dst', 'Snapmirrored', 'Idle', 'true', '']]);
t('스케줄 풀이: cDOT @0:10 · @:05 · @:00,:10,… · Sun@5:00 · 1@0:20, 7-Mode "0 1 * *" · "0 23 * 6", 모르는 꼴은 빈칸', array_map('lv_sched_ko', ['@0:10', '@:05', '@:00,:10,:20,:30,:40,:50', 'Sun@5:00', '1@0:20', '0 1 * *', '0 23 * 6', 'weird']), ['매일 00:10', '매시간 05분', '10분마다', '매주 일요일 05:00', '매월 1일 00:20', '매일 01:00', '매주 토요일 23:00', '']);
$S7 = lv_parse("fas1> snapmirror status\nSnapmirror is on.\nSource                    Destination               State          Lag        Status\nfas1:vol_src              fas2:vol_dst              Source         01:10:22   Idle\n\nfas1> rdfile /etc/snapmirror.conf\n# 주석\nfas1:vol_src fas2:vol_dst - 0 1 * *\n");
t('7-Mode snapmirror status + /etc/snapmirror.conf 스케줄', array_map(function ($r) { return [$r['src'], $r['dst'], $r['state'], $r['lag'], $r['sched']]; }, lv_sm_rows(['lv' => $S7])), [['fas1:vol_src', 'fas2:vol_dst', 'Source', '01:10:22', '0 1 * * (매일 01:00 업데이트)']]);
t('관계가 없는 로그(This table is currently empty)는 스냅미러 줄 없음', lv_sm_rows(['lv' => lv_parse("c1::*> snapmirror show\nThis table is currently empty.\n")]), []);
t('표 종류: 스냅미러 상태 · AGGR 실 사용 용량 현황', [lv_table_kind('스냅미러 상태', ['source', 'destination', '변경 전 업데이트 스케줄']), lv_table_kind('', ['source', 'destination']), lv_table_kind('AGGR 실 사용 용량 현황', ['전체용량(GB)', '실 사용량(GB)', '스냅샷 공간 포함 실 가용량(GB)'])], ['sm', 'sm', 'aggrphys']);
t('PARSE_V 16 이상 (예전에 올린 로그도 AGGR 실 사용·스냅미러·스냅샷 값을 다시 읽음)', PARSE_V >= 16, true);
echo "\n[사용 기록(화면 클릭)·관리자 전용 모니터링 (2026-12-19 \"클릭위치마다 로그를남겨 데이타를 누적… 관리자만 볼수 있도록… 일/주/월/년간… 파일을 db에 보관하고 다운로드\")]\n";
$uj = file_get_contents(dirname($api) . '/assets/js/usage.js'); $un = file_get_contents(dirname($api) . '/assets/js/nav.js'); $ui = file_get_contents("$api/inc/usage.php"); $ur = file_get_contents("$api/routes/usage.php"); $udb = file_get_contents(dirname($api) . '/database.sql');
t('스키마 v50: 클릭 원본·날짜별 합계·DB 보관 파일 표 (새 설치·올리기·database.sql 모두)', [(int)SCHEMA_V >= 50, substr_count(file_get_contents("$api/lib.php"), 'CREATE TABLE IF NOT EXISTS mrs_click_'), substr_count($udb, 'CREATE TABLE IF NOT EXISTS mrs_click_')], [true, 3, 3]);
t('사용 기록 길·함수 파일이 index.php 목록에 있음, 매달 자동 보관을 cron 없이 첫 요청 뒤에', [in_array('usage', api_route_files($api), true), strpos(file_get_contents("$api/index.php"), "'wlextra', 'usage']") !== false, strpos(file_get_contents("$api/index.php"), 'usage_archive_due()') !== false && strpos(file_get_contents("$api/index.php"), 'usage_archive_run()') !== false], [true, true, true]);
t('모니터링·원본·보관 파일·설정 길은 모두 관리자(역할)만: need_admin 이 역할 admin 을 봄', [substr_count($ur, 'need_admin()') >= 8, strpos($ui, "(\$u['role'] ?? '') !== 'admin'") !== false, (bool)preg_match("/route\('GET', 'usage\/[^']+', function \([^)]*\) \{\s*need\(/", $ur)], [true, true, false]);
t('화면 메뉴: 관리 묶음에 [사용 기록 모니터링], 관리자 역할만 보임(@admin), 화면 목록·sw.js·index.php 에 usage', [strpos($un, '["usage", "사용 기록 모니터링", I.dash, "@admin"]') !== false, strpos($un, '"settings", "usage"]]') !== false, strpos($un, 'usage: pageUsage') !== false, strpos(file_get_contents(dirname($api) . '/assets/js/core.js'), 'p === "@admin" ? S.me.role === "admin"') !== false, strpos(file_get_contents(dirname($api) . '/sw.js'), '"usage", "qrscan", "boot"') !== false, strpos(file_get_contents(dirname($api) . '/index.php'), "'usage', 'qrscan', 'boot'") !== false], [true, true, true, true, true, true]);
t('화면은 입력칸에 적은 값을 보내지 않고 칸 이름만 (비밀번호 등), 오프라인 수집함에서는 모으지 않음', [strpos($uj, 'el.value') === false, strpos($uj, '// 적은 값은 보내지 않음') !== false, strpos($uj, 'S.offline || S.standalone') !== false], [true, true, true]);
t('일·주·월·년 4가지 기간, 막대 + 앞 기간 선, 요일×시간, 클릭 위치 지도, 개선 참고(반복 클릭·클릭 뒤 오류·안 쓴 메뉴)', [strpos($uj, '[["day", "일"], ["week", "주"], ["month", "월"], ["year", "년"]]') !== false, strpos($uj, 'us-prev') !== false, strpos($uj, 'us-heat') !== false, strpos($uj, 'us-map') !== false, strpos($uj, '아무도 쓰지 않은 메뉴') !== false], [true, true, true, true, true]);
t('기록 파일은 DB 칸(base64)에 보관 — data 폴더에 파일을 남기지 않음, 원본은 그 달 파일이 DB 에 있을 때만 지움', [strpos($ui, "'content' => base64_encode(") !== false, strpos($ui, '@unlink($path)') !== false, (bool)preg_match('/kind=.auto. AND d_from=\?", \["\$m-01"\]\)\) \$n \+= q\("DELETE FROM mrs_click_log/', $ui)], [true, true, true]);
t('큰 칸(표·카드)을 누르면 안의 글 전체가 아니라 누른 자리의 짧은 글, 없으면 \'빈 곳 (영역)\' 으로 남김 (2026-12-19 화면 확인 중 고침)', [strpos($uj, 'if (t.length > 60 && !/^(a|button|tr)$/i.test(el.tagName))') !== false, strpos($uj, '"빈 곳 ("') !== false, strpos($uj, '[tabindex]:not([tabindex="-1"])') !== false], [true, true, true]);
t('백업: 클릭 원본이 20만 줄을 넘으면 백업에서 빼고 표시 (나머지 표는 그대로)', strpos(file_get_contents("$api/inc/backup.php"), "\$t === 'mrs_click_log' && (\$cn = (int)val(\"SELECT COUNT(*) FROM mrs_click_log\")) > 200000") !== false, true);
echo "\n[QR 로 점검 건 보기 · 스캔 QR 자동 인식 (2026-12-19 \"핸드폰 카메라로 qr을 찍으면 파일을 보거나 다운로드… 스캔을 해서 올리면 해당 고객 점검 했던 해당일시를 인지\" · 답 \"휴대폰 로그인 필수,서명본 그리고 무료판독기\")]\n";
require_once "$api/inc/qr.php";
t('QR 글에서 코드 찾기: 주소·예전 번호만·정정본·고객 점검표·틀린 날짜·남의 글', [qr_code_parse('https://www.datanex.io.kr/mrs/#/qr/MRS-20261208-001'), qr_code_parse('mrs-20261208-001-r2'), qr_code_parse('MRS-SHEET-C12-20261219'), qr_code_parse('MRS-SHEET-C12-20261332'), qr_code_parse('https://example.com')],
    [['kind' => 'report', 'code' => 'MRS-20261208-001', 'no' => 'MRS-20261208-001'], ['kind' => 'report', 'code' => 'MRS-20261208-001-R2', 'no' => 'MRS-20261208-001-R2'], ['kind' => 'sheet', 'code' => 'MRS-SHEET-C12-20261219', 'cid' => 12, 'date' => '2026-12-19'], null, null]);
t('MRS 가 만든 PDF 의 문서 정보(MRS-QR)에서 QR 글 꺼내기', [qr_from_pdf_bytes("%PDF-1.5\n<< /Producer (MRS) /Keywords (MRS-QR https://x.kr/mrs/#/qr/MRS-20261208-001) >>"), qr_from_pdf_bytes('%PDF-1.5 no')], ['https://x.kr/mrs/#/qr/MRS-20261208-001', '']);
$qa = file_get_contents("$api/routes/qr.php"); $qj = file_get_contents(dirname($api) . '/assets/js/qrscan.js');
t('휴대폰 화면 길(qr/코드)·스캔 확인 길 모두 로그인+보고서 보기 권한 (공개 주소 없음), 길 파일이 index.php 목록에', [substr_count($qa, "need('report.view')") >= 2, in_array('qr', api_route_files($api), true), strpos($qa, 'public/') === false], [true, true, true]);
t('등록은 원래 길로(서명본 sign-paper · 점검표 sheet-scan · 고객 scans) → 잠금·서명·승인 규칙 그대로, 기본은 종이 서명본', [strpos($qj, 'S.pendingScan = { id: +rep.id, file }') !== false, strpos($qj, '`reports/${rep.id}/sheet-scan`') !== false, strpos($qj, '`customers/${cust.id}/scans`') !== false, strpos($qa, "\$o[] = ['key' => 'sign'") < strpos($qa, "\$o[] = ['key' => 'sheet'"), strpos($qa, '!report_locked($r)') !== false], [true, true, true, true, true]);
t('무료 판독기 jsQR(Apache-2.0)은 필요할 때만 불러옴(첫 화면 무겁지 않게), 사진·PDF 그림(JPEG·Flate) 읽기, 못 읽으면 직접 고르기', [strpos($qj, 'assets/vendor/jsqr/jsQR.js') !== false, strpos(file_get_contents(dirname($api) . '/index.php'), 'jsQR') === false, strpos($qj, '/DCTDecode') !== false && strpos($qj, 'DecompressionStream') !== false, strpos($qj, 'scanPick(file') !== false, strpos(file_get_contents(dirname($api) . '/assets/vendor/jsqr/LICENSE.txt'), 'Apache License') !== false], [true, true, true, true, true]);
t('QR 주소가 너무 길면(버전 10 넘음) 번호만 넣어 보고서 만들기가 멈추지 않음', [strpos(file_get_contents("$api/inc/qr.php"), 'return strlen($u) <= 200 ? $u : $code;') !== false, count(qr_matrix(str_repeat('a', 200))) === 57], [true, true]);
echo "\n[모든 보고서에 휴대폰용 QR (2026-12-20 \"모든보고서에는 qr을 넣토록한다\")]\n";
require_once "$api/inc/qr_stamp.php";
$png = qr_png('https://x.kr/mrs/#/qr/MRS-20261220-001'); $im = function_exists('imagecreatefromstring') ? @imagecreatefromstring($png) : true;
t('QR 그림(PNG)은 PHP 만으로 만들고 그림 파일로 읽힘', [substr($png, 0, 8) === "\x89PNG\r\n\x1a\n", $im !== false], [true, true]);
t('엑셀 QR 자리: 마지막 열이 넓고 위가 비면 그 열 안 오른쪽, 위에 글이 있으면 옆 칸, 열이 좁으면 옆 칸', [qr_xl_place('<cols><col min="1" max="8" width="13"/></cols><sheetData><row r="2"><c r="H2" s="4"/></row></sheetData>'), qr_xl_place('<sheetData><row r="3"><c r="D3" t="inlineStr"><is><t>x</t></is></c></row></sheetData>'), qr_xl_place('<cols><col min="1" max="4" width="20"/></cols><sheetData><row r="1"><c r="D1"><v>1</v></c></row></sheetData>')], [[7, 228600], [4, 91440], [4, 91440]]);
$ps = file_get_contents("$api/inc/report_service.php"); $sg = file_get_contents("$api/inc/sign.php");
t('보고서 파일을 만들 때(표준·고객 양식·다시 그린 양식·완료 보고서·서명본) 모두 QR 을 넣는 한 곳을 지남', [strpos($ps, 'Pdf::$docQr = qr_link(') !== false, strpos($ps, 'qr_stamp_made(') !== false, strpos($sg, 'Pdf::$docQr') !== false, strpos(file_get_contents("$api/index.php"), "'qr_stamp'") !== false], [true, true, true, true]);
echo "\n[계절 · 명절 테마 (2026-12-20 \"1월~12월, 구정(전7일부터), 추석(전7일부터), 크리스마스(전7일부터), 창립기념일 11월2일(1일전)… 자동으로 바뀌도록\")]\n";
$sj = file_get_contents(dirname($api) . '/assets/js/season.js');
preg_match_all('/^  (\d{4}): \["([\d-]+)", "([\d-]+)"\],$/m', $sj, $sm, PREG_SET_ORDER);
$lun = []; foreach ($sm as $r) $lun[(int)$r[1]] = [$r[2], $r[3]];
/* 2.6.0 (2026-12-20 "PMS 에서 … 만든것 처럼 똑같이"): 2025~2050, 한국천문연구원 음력 자료 기준 설(음력 1/1)·추석(음력 8/15) 양력 날짜 */
t('설·추석 양력 날짜표 2025~2050 (26해, 경계 해 값)', [count($lun), min(array_keys($lun)), max(array_keys($lun)), $lun[2025], $lun[2026], $lun[2027], $lun[2033], $lun[2050]],
  [26, 2025, 2050, ['2025-01-29', '2025-10-06'], ['2026-02-17', '2026-09-25'], ['2027-02-07', '2027-09-15'], ['2033-01-31', '2033-09-08'], ['2050-01-23', '2050-09-30']]);
t('기간 규칙: 설·추석 7일 전 ~ 다음 날, 크리스마스 12/18~12/25, 창립기념일 11/1~11/2, 명절·기념일이 월 테마보다 먼저', [strpos($sj, 'const SEASON_PRE_DAYS = 7, SEASON_POST_DAYS = 1;') !== false, strpos($sj, 'md >= "12-18" && md <= "12-25"') !== false, strpos($sj, 'md >= "11-01" && md <= "11-02"') !== false, strpos($sj, 'return "m" + (+ymd.slice(5, 7));') > strpos($sj, 'if (d) return d[0];')], [true, true, true, true]);
t('한국 시각(UTC+9) 기준, 10분마다·창을 다시 볼 때 저절로 바뀜', [strpos($sj, 'Date.now() : +now) + 9 * 3600e3') !== false, strpos($sj, 'setInterval(seasonTick, 10 * 60e3)') !== false, strpos($sj, '"visibilitychange"') !== false], [true, true, true]);
$keys = []; preg_match_all('/^  (m\d+|seol|chuseok|xmas|found): \{ tag:/m', $sj, $km); $ak = []; preg_match_all('/^    (m\d+|seol|chuseok|xmas|found): `/m', $sj, $am);
t('테마 16가지(1~12월·설·추석·크리스마스·창립기념일) 모두 글과 그림이 있음', [count($km[1]), count($am[1])], [16, 16]);
t('바깥 그림·CDN 없음 (SVG·CSS 만, 운영은 순수 PHP 호스팅)', preg_match('#https?://|url\((?!\#)|<image|\.png|\.jpg#i', $sj), 0);
t('season.js 가 화면 목록과 sw.js 목록에 core 바로 뒤로 들어감', [js_files($api)[1] ?? '', strpos(file_get_contents(dirname($api) . '/sw.js'), '"core", "season", "nav"') !== false], ['season', true]);
$jsx = js_src($api); $cssx = file_get_contents(dirname($api) . '/assets/app.css');
t('PMS 와 같은 문구·장식: 창립 "DATANEX 창립을 축하합니다"·꽃가루, 크리스마스 "Merry Christmas."·전구 줄, 설 "새해 복 많이 받으세요."·색동 띠, 추석 "풍성하고 넉넉한 한가위 되세요.", 월 12가지 주제', [strpos($sj, 'title: "DATANEX 창립을 축하합니다"') !== false && strpos($sj, 'fx: "confetti"') !== false, strpos($sj, 'title: "Merry Christmas."') !== false && strpos($sj, 'deco: "lights"') !== false, strpos($sj, 'title: "새해 복 많이 받으세요."') !== false && strpos($sj, 'deco: "band"') !== false, strpos($sj, 'title: "풍성하고 넉넉한 한가위 되세요."') !== false, preg_match_all('/tag: "(\d+)월 · (일출|매화|새싹|벚꽃|가정의 달|장맛비|바다|불꽃놀이|가을 하늘|단풍|은행잎|첫눈)"/u', $sj)], [true, true, true, true, 12]);
t('월별 업무 안내 12줄(MRS 유지보수 점검용), 큰 월 숫자(04 APRIL), D-day', [preg_match('/const SEASON_TODO = \[("[^"]+",?\s*){12}\];/u', $sj), strpos($sj, 'SEASON_MONTH_EN') !== false, strpos($sj, '`${nm} D-${n}`') !== false && strpos($sj, '`내일은 ${nm}입니다`') !== false && strpos($sj, '`오늘은 ${nm}입니다`') !== false], [1, true, true]);
t('대시보드 맨 위 띠·로그인 화면에 쓰고, 끄기는 PC 마다 저장, 움직임 줄이기 설정이면 떨어지는 것 숨김', [strpos($jsx, 'v.innerHTML = `${seasonBannerHtml()}') !== false, strpos($jsx, 'const ssn = seasonLoginHtml();') !== false, strpos($sj, '"mrs-season-off"') !== false, strpos($cssx, '@media (prefers-reduced-motion: reduce) { .ssn-fx { display: none; } }') !== false], [true, true, true, true]);
echo "\n$n 개 중 " . ($n - $fail) . " 개 통과" . ($fail ? ", $fail 개 실패\n" : "\n");
exit($fail ? 1 : 0);
