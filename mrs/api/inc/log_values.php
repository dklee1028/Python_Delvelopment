<?php
/* 로그 값 (2026-12-11 "값은 로그나 성능로그등의 자료에서 감지하여 채울수 있도록"):
   고객 양식의 칸·표에 넣을 값을 로그 명령 출력에서 읽습니다. 로그에 없으면 빈칸 (추정하지 않음).
   - lv_parse    : 로그 글에서 네트워크 구성(LIF·IP), FC 포트, 장비 사양(CPU·Memory·NVRAM), LUN, 라이선스, HA 를 읽음 (parse_text 가 부름)
   - lv_eq       : 장비 한 대의 칸 값 [키 => 글] (사용률·성능·사양)
   - lv_rows     : 표 머리글(열 이름)을 보고 그 표에 맞는 로그 줄들을 만듦 (Network 구성 · FC 구성 · LUN · 사용률)
   - lv_effective: 보고서의 [작성 시 입력] 값에 로그 값을 기본값으로 넣음. 엔지니어가 고친 값 > 로그 값 > 지난 보고서·양식 견본 값
   읽는 명령: network interface show · ifconfig -a · (network) fcp adapter show · fcp show adapter · fcp config · sysconfig -a ·
             lun show · lun mapped show · lun show -m · (system) license show · license · cf status · cluster ha show · storage failover show */

const LV_V = 2; // 2: AGGR 실 사용 용량(aggr show -instance)·볼륨 스냅샷 용량(df)·용도(LUN·junction)·스냅미러 관계(snapmirror show·status)·작업 스케줄(job schedule show) (2026-12-17)

/* ───────── 로그 읽기 ───────── */
function lv_mask_bits($m) { $m = strtolower(trim($m)); if (preg_match('/^0x([0-9a-f]{8})$/', $m, $x)) $n = hexdec($x[1]); elseif (preg_match('/^(\d+)\.(\d+)\.(\d+)\.(\d+)$/', $m, $x)) $n = ((int)$x[1] << 24) | ((int)$x[2] << 16) | ((int)$x[3] << 8) | (int)$x[4]; else return null; $b = 0; for ($i = 31; $i >= 0; $i--) { if ($n & (1 << $i)) $b++; else break; } return $b; }
function lv_size_txt($s) { // 7-Mode 의 700g · 1t 는 700GB · 1TB 로 (숫자는 그대로)
    $s = trim((string)$s); if (preg_match('/^([\d.]+)\s*([kmgtp])b?$/i', $s, $m)) return $m[1] . strtoupper($m[2]) . 'B'; return $s; }
function lv_parse($txt) {
    $o = ['v' => LV_V, 'lifs' => [], 'fc' => [], 'hw' => [], 'luns' => [], 'lic' => [], 'ha' => '', 'ag' => [], 'snap' => [], 'mnt' => [], 'sm' => [], 'jobs' => []];
    $agCur = ''; $smCur = null; $smLast = null; $dfPend = '';
    $flushSm = function () use (&$smCur, &$o) { if ($smCur && $smCur['src'] !== '' && $smCur['dst'] !== '') { $k = $smCur['src'] . '|' . $smCur['dst']; $o['sm'][$k] = array_merge($o['sm'][$k] ?? [], array_filter($smCur, 'strlen')); } $smCur = null; };
    $lines = preg_split('/\r\n|\n|\r/', (string)$txt); $n = count($lines);
    $sec = ''; $vs = ''; $node = ''; $slot = ''; $fcBlk = null; $ifc = null; $licOwner = ''; $hdr = null; $mapped = [];
    $flushFc = function () use (&$fcBlk, &$o) { if ($fcBlk && $fcBlk['port'] !== '') $o['fc'][$fcBlk['node'] . '|' . $fcBlk['port']] = $fcBlk; $fcBlk = null; };
    for ($i = 0; $i < $n; $i++) {
        $l = rtrim($lines[$i]);
        if (preg_match('/^\s*([\w.\-]+)(::?\*?>|\*?>)\s*(.*)$/', $l, $pm)) { $flushFc(); $flushSm(); $ifc = null; $hdr = null; $vs = ''; $slot = ''; $agCur = ''; $smLast = null; $dfPend = '';
            $sec = strtolower(trim(preg_replace('/\s+/', ' ', $pm[3]))); $sec = preg_replace('/^((set\s+(-priv(ilege)?\s+)?\w+|priv\s+set\s+(-q\s+)?\w+)\s*;\s*)/', '', $sec);
            if (strpos($pm[2], '::') === false) $node = $pm[1]; // 7-Mode 프롬프트 = 컨트롤러 이름
            if (preg_match('/-node\s+(\S+)/', $sec, $x) && $x[1] !== '*') $node = $x[1];
            continue; }
        if (preg_match('/^\s*(?:Node|노드)\s*:\s*(\S+)\s*$/i', $l, $x)) { $node = $x[1]; }
        if (lv_parse_more($sec, $l, $node, $o, $agCur, $smCur, $smLast, $dfPend, $flushSm)) continue;
        // 장비 사양 (sysconfig -a): 'System Serial Number: … (노드)' · 'slot 0: System Board 1.7 GHz' · 'Processor type:' · 'Memory Size:' · NVRAM/NVMEM 칸
        if (preg_match('/^\s*System\s+(?:Serial\s+Number|ID)\s*:\s*\S+.*?\(([\w.\-]+)\)/i', $l, $x)) $node = $x[1];
        if (preg_match('/^\s*slot\s+\d+\s*:\s*(.+)$/i', $l, $x)) { $slot = $x[1];
            if (preg_match('/System\s+Board\b.*?(\d+(?:\.\d+)?)\s*GHz/i', $slot, $g)) $o['hw'][$node]['cpu'] = (float)$g[1] . ' GHz'; }
        if (preg_match('/^\s*Processor\s+type\s*:\s*(.+?)\s*$/i', $l, $x)) { $o['hw'][$node]['cpu_type'] = mb_substr($x[1], 0, 80);
            if (!isset($o['hw'][$node]['cpu']) && preg_match('/@\s*(\d+(?:\.\d+)?)\s*GHz/i', $x[1], $g)) $o['hw'][$node]['cpu'] = (float)$g[1] . ' GHz'; }
        if (preg_match('/^\s*Processors\s*:\s*(\d+)\s*$/i', $l, $x)) $o['hw'][$node]['cpus'] = (int)$x[1];
        if (preg_match('/^\s*(NVRAM|NVMEM)\s+Size\s*:\s*(\d+)\s*([KMGT]B)/i', $l, $x)) $o['hw'][$node]['nvram'] = $x[2] . ' ' . strtoupper($x[3]);
        elseif (preg_match('/^\s*Memory\s+Size\s*:\s*(\d+)\s*([KMGT]B)/i', $l, $x)) {
            if (preg_match('/\bNV(RAM|MEM)\b/i', $slot)) $o['hw'][$node]['nvram'] = $o['hw'][$node]['nvram'] ?? $x[1] . ' ' . strtoupper($x[2]);
            elseif (preg_match('/System\s+Board/i', $slot) || $slot === '') $o['hw'][$node]['mem'] = $o['hw'][$node]['mem'] ?? $x[1] . ' ' . strtoupper($x[2]); }
        // HA: 7-Mode cf status 'Cluster enabled' / cDOT cluster ha show 'High Availability Configured: true' / storage failover show -fields enabled
        if (preg_match('/^\s*(?:\S+\s*:\s*)?Cluster\s+(enabled|disabled)\b/i', $l, $x)) $o['ha'] = ucfirst(strtolower($x[1]));
        if (preg_match('/^\s*High\s+Availability\s+Configured\s*:\s*(true|false)/i', $l, $x)) $o['ha'] = strtolower($x[1]) === 'true' ? 'Enabled' : 'Disabled';
        // 네트워크 구성: cDOT network interface show (기본 표)
        if (preg_match('/^net(work)?\s+int(erface)?\s+show\s*$/', $sec)) {
            if (preg_match('/^(\S+)\s*$/', $l, $x) && !preg_match('/^-+$/', $x[1])) { $vs = $x[1]; continue; }
            if (preg_match('/^\s*(?:(\S+)\s+)??(\S+)\s+(up|down)\/(up|down)\s+(\d+\.\d+\.\d+\.\d+\/\d+)\s+(\S+)\s+(\S+)(?:\s+(true|false))?\s*$/i', $l, $x)) {
                if ($x[1] !== '') $vs = $x[1];
                $o['lifs'][] = ['vs' => $vs, 'lif' => $x[2], 'st' => strtolower($x[3] . '/' . $x[4]), 'ip' => $x[5], 'node' => $x[6], 'port' => $x[7], 'home' => strtolower($x[8] ?? '')];
            }
            continue;
        }
        // 7-Mode ifconfig -a: 'e0M: flags=…' 다음 줄 'inet 172.16.1.81 netmask 0xffffff00'
        if (preg_match('/^ifconfig\b/', $sec)) {
            if (preg_match('/^([\w\-]+):\s+flags=\S*<([^>]*)>/', $l, $x)) { $ifc = ['if' => $x[1], 'up' => (bool)preg_match('/\bUP\b/', $x[2])]; continue; }
            if ($ifc && preg_match('/^\s+inet\s+(\d+\.\d+\.\d+\.\d+)\s+netmask\s+(\S+)/', $l, $x) && !preg_match('/^\s+partner\b/', $l)) { $b = lv_mask_bits($x[2]);
                if ($x[1] !== '127.0.0.1') $o['lifs'][] = ['vs' => '', 'lif' => '', 'st' => $ifc['up'] ? 'up/up' : 'down/down', 'ip' => $x[1] . ($b !== null ? '/' . $b : ''), 'node' => $node, 'port' => $ifc['if'], 'home' => '']; }
            continue;
        }
        // FC 포트: 7-Mode fcp show adapter (Slot · Status · Link Data Rate) 블록
        if (preg_match('/^fcp\s+show\s+adapter/', $sec) || preg_match('/fcp\s+adapter\s+show.*-instance/', $sec)) {
            if (preg_match('/^\s*(?:Slot|Adapter)\s*:\s*(\S+)/i', $l, $x)) { $flushFc(); $fcBlk = ['node' => $node, 'port' => $x[1], 'st' => '', 'speed' => '', 'wwpn' => '']; continue; }
            if (preg_match('/^\s*Node\s*:\s*(\S+)/i', $l, $x) && $fcBlk) { $fcBlk['node'] = $x[1]; continue; }
            if ($fcBlk && preg_match('/^\s*(?:Status|Operational\s+Status|Status\s+Oper)\s*:\s*(\S+)/i', $l, $x)) $fcBlk['st'] = $x[1];
            if ($fcBlk && preg_match('/^\s*(?:Link\s+Data\s+Rate|Data\s+Link\s+Rate(?:\s*\(Gbit\))?|Speed)\s*:\s*(\d+)/i', $l, $x)) $fcBlk['speed'] = $x[1];
            if ($fcBlk && preg_match('/^\s*(?:FC\s+)?(?:WWPN|Port\s*Name|Fibre\s+Channel\s+Target\s+Port\s+Name)\s*:\s*([0-9a-f:]{16,23})/i', $l, $x)) $fcBlk['wwpn'] = $x[1];
            continue;
        }
        // 7-Mode fcp config: '0c: ONLINE <ADAPTER UP> PTP Fabric' … 'speed 8 Gb' 또는 'mediatype auto speed auto'
        if (preg_match('/^fcp\s+config/', $sec)) {
            if (preg_match('/^\s*(\d+[a-z]):\s+(ONLINE|OFFLINE)\b/i', $l, $x)) { $flushFc(); $fcBlk = ['node' => $node, 'port' => $x[1], 'st' => $x[2], 'speed' => '', 'wwpn' => '']; continue; }
            if ($fcBlk && preg_match('/portname\s+([0-9a-f:]{16,23})/i', $l, $x)) $fcBlk['wwpn'] = $x[1];
            if ($fcBlk && preg_match('/\bspeed\s+(\d+)\s*Gb/i', $l, $x)) $fcBlk['speed'] = $x[1];
            continue;
        }
        // cDOT (network) fcp adapter show -fields … : 머리줄로 열을 찾음
        if (preg_match('/^(network\s+)?fcp\s+adapter\s+show\b/', $sec) && strpos($sec, '-instance') === false) {
            if ($hdr === null) { if (preg_match('/^\s*node\s+adapter\b/i', $l)) $hdr = preg_split('/\s+/', strtolower(trim($l))); continue; }
            if (preg_match('/^\s*-{3,}/', $l) || trim($l) === '' || preg_match('/entries were displayed/', $l)) continue;
            $t = preg_split('/\s+/', trim($l)); if (count($t) < 2) continue; $r = array_combine(array_slice($hdr, 0, count($t)), array_slice($t, 0, count($hdr)));
            $st = $r['status-oper'] ?? $r['status'] ?? $r['state'] ?? ''; $sp = $r['data-link-rate'] ?? $r['speed'] ?? '';
            $o['fc'][$r['node'] . '|' . $r['adapter']] = ['node' => $r['node'], 'port' => $r['adapter'], 'st' => $st, 'speed' => preg_match('/^\d+$/', $sp) ? $sp : '', 'wwpn' => $r['fc-wwpn'] ?? $r['wwpn'] ?? ''];
            continue;
        }
        // LUN: cDOT lun show (Vserver Path State Mapped Type Size) / 7-Mode lun show ('/vol/a/b  700g (…)  (r/w, online, mapped)')
        if (preg_match('/^lun\s+show\s*(-v)?\s*$/', $sec) || preg_match('/^lun\s+show\s+-fields\b/', $sec)) {
            if (preg_match('#^\s*(?:(\S+)\s+)?(/vol/\S+)\s+(online|offline|nvfail|space-error|foreign-lun-error)\s+(mapped|unmapped)\s+(\S+)\s+([\d.]+\s*[KMGTP]?B)\s*$#i', $l, $x))
                $o['luns'][$x[2]] = ['vs' => $x[1], 'path' => $x[2], 'size' => str_replace(' ', '', $x[6]), 'st' => strtolower($x[3]), 'map' => strtolower($x[4]), 'os' => $x[5]];
            elseif (preg_match('#^\s*(/vol/\S+)\s+([\d.]+[kmgtp]?)\s*(?:\(\d+\))?\s+\(([^)]*)\)#i', $l, $x)) { $f = array_map('trim', explode(',', strtolower($x[3])));
                $o['luns'][$x[1]] = ['vs' => '', 'path' => $x[1], 'size' => lv_size_txt($x[2]), 'st' => in_array('online', $f, true) ? 'online' : (in_array('offline', $f, true) ? 'offline' : ''), 'map' => in_array('mapped', $f, true) ? 'mapped' : (in_array('unmapped', $f, true) || in_array('not mapped', $f, true) ? 'unmapped' : ''), 'os' => '']; }
            continue;
        }
        // LUN 매핑: cDOT lun mapped show (Vserver Path Igroup LUN-ID Protocol) / 7-Mode lun show -m (Path Mapped-to ID Protocol)
        if (preg_match('/^lun\s+(mapped\s+show|show\s+-m)\b/', $sec)) {
            if (preg_match('#^\s*(?:\S+\s+)?(/vol/\S+)\s+(\S+)\s+(\d+)\s+(\w+)\s*$#', $l, $x)) $mapped[$x[1]][$x[2]] = 1;
            elseif (preg_match('#^\s+(\S+)\s+(\d+)\s+(\w+)\s*$#', $l, $x) && $mapped) { end($mapped); $mapped[key($mapped)][$x[1]] = 1; } // 7-Mode: 같은 LUN 의 두 번째 igroup 줄은 경로가 비어 있음
            continue;
        }
        // 라이선스: cDOT (system) license show (Package Type Description Expiration) / 7-Mode license ('nfs  ABCDEFG' 또는 'nfs not licensed')
        if (preg_match('/^(system\s+)?license\s+show\s*$/', $sec)) {
            if (preg_match('/^\s*Owner\s*:\s*(\S+)/i', $l, $x)) $licOwner = $x[1];
            if (preg_match('/^\s*([A-Za-z][\w\-]+)\s+(license|site|demo|capacity)\s+\S/i', $l, $x) && !preg_match('/^package$/i', $x[1])) $o['lic'][strtoupper($x[1])] = 1;
            continue;
        }
        if (preg_match('/^license\s*$/', $sec)) {
            if (preg_match('/^\s*([a-z][\w_]+)\s+(?!not\b)(?:site\s+)?[A-Z0-9]{7,}\b/', $l, $x)) $o['lic'][strtoupper($x[1])] = 1;
            continue;
        }
    }
    $flushFc(); $flushSm();
    foreach ($mapped as $p => $g) if (isset($o['luns'][$p])) { $o['luns'][$p]['ig'] = array_keys($g); if ($o['luns'][$p]['map'] === '') $o['luns'][$p]['map'] = 'mapped'; }
    $o['fc'] = array_values($o['fc']); $o['luns'] = array_values($o['luns']); $o['lic'] = array_keys($o['lic']);
    $o['hw'] = array_filter($o['hw']); $o['sm'] = array_values($o['sm']);
    return $o;
}
/* ───── 2026-12-17 (사용자: "aggr은 로그에 aggr show와 aggr show -instance을보고 snapmirror는 관련 명령어 보고 snapshot과 vol status를 참조") ─────
   한 줄을 읽어 맞는 명령의 줄이면 $o 에 넣고 true. 크기는 GB 로 (로그에 적힌 단위 그대로 환산, 추정 없음) */
function lv_gb($s, $unit = 'GB') {
    $s = trim((string)$s); if (!preg_match('/^(\d+(?:\.\d+)?)\s*([KMGTP]?)B?$/i', $s, $m)) return null;
    $u = strtoupper($m[2] !== '' ? $m[2] . 'B' : $unit); $f = ['B' => 1 / 1073741824, 'KB' => 1 / 1048576, 'MB' => 1 / 1024, 'GB' => 1.0, 'TB' => 1024.0, 'PB' => 1048576.0];
    return isset($f[$u]) ? (float)$m[1] * $f[$u] : null;
}
function lv_parse_more($sec, $l, $node, &$o, &$agCur, &$smCur, &$smLast, &$dfPend, $flushSm) {
    // AGGR (cDOT aggr show -instance · storage aggregate show -instance): 크기 · 할당 사용 · 실제(물리) 사용
    if (preg_match('/^(storage\s+)?aggr(egate)?\s+show\b.*\s-instance\b/', $sec)) {
        if (preg_match('/^\s*Aggregate\s*:\s*(\S+)\s*$/', $l, $x)) { $agCur = $x[1]; $o['ag'][$agCur] = ['node' => '', 'size' => null, 'used' => null, 'phys' => null]; return true; }
        if ($agCur === '' || !isset($o['ag'][$agCur])) return true; $A = &$o['ag'][$agCur];
        if (preg_match('/^\s*(?:Node|Owner Name)\s*:\s*(\S+)\s*$/', $l, $x)) { if ($A['node'] === '') $A['node'] = $x[1]; }
        elseif (preg_match('/^\s*Size\s*:\s*(\S+)\s*$/', $l, $x)) $A['size'] = lv_gb($x[1]);
        elseif (preg_match('/^\s*Used Size\s*:\s*(\S+)\s*$/', $l, $x)) $A['used'] = lv_gb($x[1]);
        elseif (preg_match('/^\s*Total Physical Used Size\s*:\s*(\S+)\s*$/', $l, $x)) $A['phys'] = lv_gb($x[1]);
        return true;
    }
    // df (-g · -m · -h · 기본 KB): /vol/이름/.snapshot 줄 = 스냅샷 예약 전체·사용, 볼륨 줄의 Mounted on = junction (cDOT)
    if (preg_match('/^df(\s|$)/', $sec) && !preg_match('/\s-(i|s|ig|A|Ag)\b/', $sec)) {
        $unit = preg_match('/\s-g\b/', $sec) ? 'GB' : (preg_match('/\s-m\b/', $sec) ? 'MB' : (preg_match('/\s-t\b/', $sec) ? 'TB' : 'KB'));
        if (preg_match('#^\s*(/vol/\S+)\s*$#', $l, $x)) { $dfPend = $x[1]; return true; } // 이름이 길어 다음 줄로 넘어간 꼴
        $N = '(\d+(?:\.\d+)?[KMGTP]?B?)';
        if (preg_match('#^\s*(/vol/\S+)?\s+' . $N . '\s+' . $N . '\s+' . $N . '\s+(\d+)%\s*(\S+)?(?:\s+(\S+))?\s*$#i', $l, $x)) {
            $path = $x[1] !== '' ? $x[1] : $dfPend; $dfPend = ''; if (!preg_match('#^/vol/([^/]+)/(\.snapshot)?#', $path, $pm)) return true;
            $cdot = isset($x[7]) && $x[7] !== ''; $vs = $cdot ? $x[7] : $node; $k = $vs . '|' . $pm[1];
            if (!empty($pm[2])) $o['snap'][$k] = ['vs' => $vs, 'vol' => $pm[1], 'total' => lv_gb($x[2], $unit), 'used' => lv_gb($x[3], $unit)];
            elseif ($cdot) $o['mnt'][$k] = (string)($x[6] ?? '');
        }
        return true;
    }
    // SnapMirror 관계 (cDOT snapmirror show -instance)
    if (preg_match('/^snapmirror\s+show\b.*\s-instance\b/', $sec)) {
        if (preg_match('/^\s*Source Path\s*:\s*(\S+)\s*$/', $l, $x)) { $flushSm(); $smCur = ['src' => $x[1], 'dst' => '', 'type' => '', 'state' => '', 'status' => '', 'sched' => '', 'healthy' => '', 'lag' => '', 'last' => '']; return true; }
        if (!$smCur) return true;
        foreach (['dst' => 'Destination Path', 'type' => 'Relationship Type', 'state' => 'Mirror State', 'status' => 'Relationship Status', 'sched' => '(?:SnapMirror\s+)?Schedule(?:\s+Name)?', 'healthy' => 'Healthy', 'lag' => 'Lag Time', 'last' => '(?:Last Transfer End Timestamp|Newest Snapshot Timestamp)'] as $f => $re)
            if (preg_match('/^\s*' . $re . '\s*:\s*(.+?)\s*$/', $l, $x)) { $v = $x[1] === '-' ? '' : $x[1]; if ($f !== 'last' || $smCur['last'] === '') $smCur[$f] = $v; break; }
        return true;
    }
    // SnapMirror 관계 (cDOT snapmirror show 기본 표: 원본 · 종류 · 대상 · 상태, 다음 줄에 진행 상태·Healthy)
    if (preg_match('/^snapmirror\s+show(\s+-(vserver|destination-path|source-path|type)\s+\S+)*\s*$/', $sec)) {
        if (preg_match('/^\s*(\S+:\S*)\s+(XDP|DP|LS|TDP|RST|LV|EXT)\s+(\S+:\S*)\s*(\S+)?(?:\s+(\S+))?(?:\s+\S+)?(?:\s+(true|false))?/i', $l, $x)) {
            $k = $x[1] . '|' . $x[3]; $o['sm'][$k] = ($o['sm'][$k] ?? []) + array_filter(['src' => $x[1], 'dst' => $x[3], 'type' => strtoupper($x[2]), 'state' => $x[4] ?? '', 'status' => $x[5] ?? '', 'healthy' => $x[6] ?? ''], 'strlen'); $smLast = $k; return true; }
        if ($smLast && preg_match('/^\s+(Snapmirrored|Uninitialized|Broken-off)\s*$/i', $l, $x)) { if (empty($o['sm'][$smLast]['state'])) $o['sm'][$smLast]['state'] = $x[1]; return true; } // 대상 이름이 길어 상태가 다음 줄로 넘어간 꼴
        if ($smLast && preg_match('/^\s+(Idle|Transferring|Quiescing|Quiesced|Queued|Preparing|Finalizing|Aborting|Breaking|Checking|Waiting)\b(?:\s+\S+)?(?:\s+(true|false))?/', $l, $x)) {
            $o['sm'][$smLast]['status'] = $o['sm'][$smLast]['status'] ?? $x[1]; if (!empty($x[2]) && empty($o['sm'][$smLast]['healthy'])) $o['sm'][$smLast]['healthy'] = $x[2]; }
        return true;
    }
    // SnapMirror 관계 (7-Mode snapmirror status): 원본 · 대상 · 상태 · Lag · Status
    if (preg_match('/^snapmirror\s+status\b/', $sec)) {
        if (preg_match('/^\s*(\S+:\S+)\s+(\S+:\S+)\s+(Source|Snapmirrored|Uninitialized|Broken-off|Quiesced|Unknown)\s+(\S+)\s+(\S.*?)\s*$/i', $l, $x)) {
            $k = $x[1] . '|' . $x[2]; $o['sm'][$k] = array_merge($o['sm'][$k] ?? [], ['src' => $x[1], 'dst' => $x[2], 'state' => $x[3], 'lag' => $x[4] === '-' ? '' : $x[4], 'status' => $x[5]]); }
        return true;
    }
    // SnapMirror 스케줄 (7-Mode rdfile /etc/snapmirror.conf: 원본 대상 옵션 분 시 일 요일)
    if (preg_match('#^rdfile\s+/etc/snapmirror\.conf#', $sec)) {
        if (!preg_match('/^\s*#/', $l) && preg_match('/^\s*(\S+:\S+)\s+(\S+:\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s*$/', $l, $x)) {
            $k = $x[1] . '|' . $x[2]; $o['sm'][$k] = array_merge($o['sm'][$k] ?? ['src' => $x[1], 'dst' => $x[2]], ['cron7' => "$x[4] $x[5] $x[6] $x[7]"]); }
        return true;
    }
    // 작업 스케줄 (cDOT job schedule show): 이름 → 설명(@0:10 꼴)
    if (preg_match('/^job\s+schedule\s+show\s*$/', $sec)) {
        if (preg_match('/^\s*(\S+)\s+cron\s+(\S.*?)\s*$/', $l, $x)) $o['jobs'][$x[1]] = $x[2]; // ONTAP 9 는 이름 앞에 Cluster 칸(들여쓰기), 예전 버전은 줄 맨 앞
        return true;
    }
    return false;
}
/* 스케줄 설명을 우리말로: cDOT job schedule 설명(@0:10 · @:05 · Sun@5:00 · 1@0:20 · @0:15,12:15) 또는 7-Mode "분 시 일 요일". 모르는 꼴은 '' */
const LV_DOW = ['sun' => '일', 'mon' => '월', 'tue' => '화', 'wed' => '수', 'thu' => '목', 'fri' => '금', 'sat' => '토', '0' => '일', '1' => '월', '2' => '화', '3' => '수', '4' => '목', '5' => '금', '6' => '토', '7' => '일'];
function lv_sched_times($hours, $mins) {
    $t = []; foreach ($hours as $h) foreach ($mins as $m) $t[] = sprintf('%02d:%02d', $h, $m); return implode(', ', $t);
}
function lv_sched_ko($d) {
    $d = trim((string)$d);
    if (preg_match('/^(\S+)\s+(\S+)\s+(\S+)\s+(\S+)$/', $d, $x)) { // 7-Mode 분 시 일 요일
        $num = function ($v) { $o = []; foreach (explode(',', $v) as $p) { if (!preg_match('/^\d+$/', $p)) return null; $o[] = (int)$p; } return $o; };
        $mi = $num($x[1]); if ($mi === null) return '';
        if ($x[2] === '*') { if ($x[3] !== '*' || $x[4] !== '*') return ''; return '매시간 ' . implode('·', array_map(function ($m) { return sprintf('%02d', $m); }, $mi)) . '분'; }
        $hr = $num($x[2]); if ($hr === null) return ''; $tm = lv_sched_times($hr, $mi);
        if ($x[3] === '*' && $x[4] === '*') return "매일 $tm";
        if ($x[3] === '*' && ($dw = $num($x[4])) !== null) return '매주 ' . implode('·', array_map(function ($w) { return LV_DOW[(string)$w] ?? '?'; }, $dw)) . "요일 $tm";
        if ($x[4] === '*' && ($dm = $num($x[3])) !== null) return '매월 ' . implode('·', $dm) . "일 $tm";
        return '';
    }
    if (!preg_match('/^([^@]*)@(.+)$/', $d, $x)) return '';
    $pre = trim($x[1]); $hours = []; $mins = []; $onlyMin = true; $times = [];
    foreach (explode(',', $x[2]) as $p) { $p = trim($p);
        if (preg_match('/^:(\d{1,2})$/', $p, $m)) $mins[] = (int)$m[1];
        elseif (preg_match('/^(\d{1,2}):(\d{2})$/', $p, $m)) { $onlyMin = false; $times[] = sprintf('%02d:%02d', $m[1], $m[2]); }
        else return ''; }
    if ($onlyMin && $times) return ''; if (!$onlyMin && $mins) return '';
    if ($onlyMin) { sort($mins); $n = count($mins); $step = $n > 1 ? $mins[1] - $mins[0] : 0; $even = $n > 2 && $step > 0 && 60 % $step === 0 && $n === 60 / $step;
        foreach ($mins as $i => $m) if ($i && $m - $mins[$i - 1] !== $step) $even = false;
        $what = $even ? "{$step}분마다" : '매시간 ' . implode('·', array_map(function ($m) { return sprintf('%02d', $m); }, $mins)) . '분';
        return $pre === '' ? $what : ''; }
    $tm = implode(', ', $times);
    if ($pre === '') return "매일 $tm";
    $ws = []; foreach (preg_split('/\s*,\s*/', strtolower($pre)) as $w) { if (preg_match('/^(sun|mon|tue|wed|thu|fri|sat)-(sun|mon|tue|wed|thu|fri|sat)$/', $w, $r)) { $ws[] = LV_DOW[$r[1]] . '~' . LV_DOW[$r[2]]; continue; } if (!isset(LV_DOW[$w]) || ctype_digit($w)) { $ws = null; break; } $ws[] = LV_DOW[$w]; }
    if ($ws) return '매주 ' . implode('·', $ws) . "요일 $tm";
    if (preg_match('/^\d+(,\d+)*$/', $pre)) return '매월 ' . str_replace(',', '·', $pre) . "일 $tm";
    return '';
}
/* AGGR 실 사용 용량: 이 장비의 AGGR 전부 (전체 = 크기 합, 실 사용 = Total Physical Used Size 합, 실 가용 = 전체 − 실 사용). 하나라도 값이 없으면 그 칸은 빈칸 */
function lv_aggrphys_rows($p) {
    $lv = (array)($p['lv'] ?? []); $A = lv_only(array_map(function ($n, $x) { return (array)$x + ['name' => $n]; }, array_keys((array)($lv['ag'] ?? [])), array_values((array)($lv['ag'] ?? []))), $p);
    if (!$A) return []; $sum = function ($f) use ($A) { $t = 0.0; foreach ($A as $a) { if (!is_numeric($a[$f] ?? null)) return null; $t += (float)$a[$f]; } return $t; };
    $tot = $sum('size'); $used = $sum('used'); $phys = $sum('phys');
    return [['total' => $tot, 'used' => $used, 'phys' => $phys, 'avail' => $tot !== null && $phys !== null ? $tot - $phys : null, 'n' => count($A)]];
}
/* 볼륨의 스냅샷 용량(사용/전체 GB, df 의 .snapshot 줄)과 용도(SAN = 그 볼륨에 LUN 이 있음, NAS = junction 경로가 있음 · cDOT) */
function lv_vol_extra($p, $vs, $name) {
    $lv = (array)($p['lv'] ?? []); $k = $vs . '|' . $name; $pick = function ($m) use ($k, $name) { if (isset($m[$k])) return $m[$k]; $f = array_values(array_filter($m, function ($x, $kk) use ($name) { return substr($kk, strrpos($kk, '|') + 1) === $name; }, ARRAY_FILTER_USE_BOTH)); return count($f) === 1 ? $f[0] : null; };
    $sn = $pick((array)($lv['snap'] ?? [])); $snap = $sn && is_numeric($sn['used'] ?? null) && is_numeric($sn['total'] ?? null) ? round($sn['used']) . '/' . round($sn['total']) : '';
    $same = count(array_filter((array)($p['volumes'] ?? []), function ($v) use ($name) { return (string)($v['name'] ?? '') === $name; })) <= 1; // 같은 이름 볼륨이 하나뿐이면 SVM 이름이 달리 적혀 있어도(df 는 노드 이름) 그 볼륨
    $san = false; foreach ((array)($lv['luns'] ?? []) as $u) if (preg_match('#^/vol/' . preg_quote($name, '#') . '/#', (string)$u['path']) && ($vs === '' || (string)($u['vs'] ?? '') === '' || strcasecmp((string)$u['vs'], $vs) === 0 || $same)) $san = true;
    $mnt = $pick((array)($lv['mnt'] ?? [])); $nas = is_string($mnt) && $mnt !== '' && $mnt !== '---' && $mnt !== '-' && $mnt !== '/';
    return ['snap' => $snap, 'use' => implode(' · ', array_filter([$san ? 'SAN' : '', $nas ? 'NAS' : '']))];
}
/* 스냅미러 관계 줄: 원본 · 대상 · 종류 · 상태 · 진행 · 스케줄(우리말 풀이) · Lag · Healthy · 마지막 전송 */
function lv_sm_rows($p) {
    $lv = (array)($p['lv'] ?? []); $jobs = (array)($lv['jobs'] ?? []); $o = [];
    foreach ((array)($lv['sm'] ?? []) as $x) { $nm = (string)($x['sched'] ?? ''); $ko = '';
        if ($nm !== '' && isset($jobs[$nm])) $ko = lv_sched_ko($jobs[$nm]); elseif (!empty($x['cron7'])) { $ko = lv_sched_ko($x['cron7']); $nm = $nm !== '' ? $nm : $x['cron7']; }
        $o[] = ['src' => (string)($x['src'] ?? ''), 'dst' => (string)($x['dst'] ?? ''), 'type' => (string)($x['type'] ?? ''), 'state' => (string)($x['state'] ?? ''), 'status' => (string)($x['status'] ?? ''),
            'sched' => $nm . ($ko !== '' ? " ($ko 업데이트)" : ''), 'lag' => (string)($x['lag'] ?? ''), 'healthy' => (string)($x['healthy'] ?? ''), 'last' => (string)($x['last'] ?? '')]; }
    return $o;
}
/* 로그 여러 개를 합침 (같은 노드·포트·LUN 은 뒤의 것) */
function lv_merge($a, $b) {
    if (!$a) return $b; if (!$b) return $a; $k = function ($list, $f) { $o = []; foreach ($list as $x) $o[$f($x)] = $x; return $o; };
    return ['v' => LV_V, 'lifs' => array_values($k(array_merge($a['lifs'], $b['lifs']), function ($x) { return $x['node'] . '|' . $x['port'] . '|' . $x['ip']; })),
        'fc' => array_values($k(array_merge($a['fc'], $b['fc']), function ($x) { return $x['node'] . '|' . $x['port']; })),
        'luns' => array_values($k(array_merge($a['luns'], $b['luns']), function ($x) { return $x['vs'] . '|' . $x['path']; })),
        'hw' => array_replace_recursive((array)$a['hw'], (array)$b['hw']), 'lic' => array_values(array_unique(array_merge($a['lic'], $b['lic']))), 'ha' => $b['ha'] ?: $a['ha'],
        'ag' => array_replace((array)($a['ag'] ?? []), (array)($b['ag'] ?? [])), 'snap' => array_replace((array)($a['snap'] ?? []), (array)($b['snap'] ?? [])), 'mnt' => array_replace((array)($a['mnt'] ?? []), (array)($b['mnt'] ?? [])),
        'sm' => array_values($k(array_merge((array)($a['sm'] ?? []), (array)($b['sm'] ?? [])), function ($x) { return $x['src'] . '|' . $x['dst']; })), 'jobs' => array_replace((array)($a['jobs'] ?? []), (array)($b['jobs'] ?? []))];
}

/* ───────── 장비 한 대의 값 ───────── */
/* 이 장비가 컨트롤러 하나만 맡는지: 로그의 시리얼 노드가 하나이고 그 노드가 표에 있으면 그 노드만 */
function lv_nodes_of($p) { $sn = array_keys((array)($p['serial_nodes'] ?? [])); return count($sn) === 1 ? [strtolower((string)$sn[0])] : []; }
function lv_only($list, $p, $key = 'node') {
    $only = lv_nodes_of($p); if (!$only) return $list;
    $f = array_values(array_filter($list, function ($x) use ($only, $key) { return in_array(strtolower((string)($x[$key] ?? '')), $only, true); }));
    return $f ?: $list;
}
function lv_join($vals) { $v = array_values(array_unique(array_filter(array_map('strval', $vals), function ($s) { return $s !== ''; }))); return implode(' / ', $v); }
function lv_pct($v) { return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 1, '.', ''), '0'), '.') . '%'; }
/* 성능 아카이브 지표 하나의 평균 (같은 묶음의 첫 지표). 단위 그대로 */
function lv_perf_metric($pf, $grp) { foreach ((array)($pf['metrics'] ?? []) as $m) if (($m['group'] ?? '') === $grp && ($m['avg'] ?? null) !== null) return $m; return null; }
function lv_num($v) { $v = (float)$v; return $v >= 100 ? number_format($v, 0) : rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.'); }
function lv_eq($e) {
    $p = (array)($e['parsed'] ?? []); $lv = (array)($p['lv'] ?? []); $u = $e['util'] ?? ($p['util'] ?? null); $pf = $e['perf'] ?? ($e['perf_lv'] ?? null); $o = [];
    // 사양 (sysconfig -a)
    $hw = lv_only(array_map(function ($n, $x) { return $x + ['node' => $n]; }, array_keys((array)($lv['hw'] ?? [])), array_values((array)($lv['hw'] ?? []))), $p);
    $o['cpu'] = lv_join(array_column($hw, 'cpu')); $o['cpu_type'] = lv_join(array_column($hw, 'cpu_type')); $o['cpus'] = lv_join(array_column($hw, 'cpus'));
    $o['mem'] = lv_join(array_column($hw, 'mem')); $o['nvram'] = lv_join(array_column($hw, 'nvram'));
    $o['license'] = implode(', ', (array)($lv['lic'] ?? [])); $o['ha'] = (string)($lv['ha'] ?? '');
    // 사용률 (sysstat -x · statistics show-periodic · ifstat) → 없으면 성능 아카이브
    $nodes = $u ? lv_only((array)($u['nodes'] ?? []), $p) : [];
    $o['cpu_util'] = $nodes ? lv_join(array_map(function ($x) { return lv_pct($x['cpu_avg']) . ($x['cpu_max'] !== null ? ' (최대 ' . lv_pct($x['cpu_max']) . ')' : ''); }, $nodes))
        : (!empty($u['cluster']) ? lv_pct($u['cluster']['cpu_avg']) . ' (최대 ' . lv_pct($u['cluster']['cpu_max']) . ')' : (($m = lv_perf_metric($pf, 'cpu')) ? lv_pct($m['avg']) . ($m['max'] !== null ? ' (최대 ' . lv_pct($m['max']) . ')' : '') : ''));
    $o['disk_util'] = $nodes && array_filter(array_column($nodes, 'disk_avg'), 'is_numeric') ? lv_join(array_map(function ($x) { return $x['disk_avg'] === null ? '' : lv_pct($x['disk_avg']) . ($x['disk_max'] !== null ? ' (최대 ' . lv_pct($x['disk_max']) . ')' : ''); }, $nodes))
        : (($m = lv_perf_metric($pf, 'disk')) && $m['unit'] === '%' ? lv_pct($m['avg']) . ($m['max'] !== null ? ' (최대 ' . lv_pct($m['max']) . ')' : '') : '');
    $if = $u ? lv_only((array)($u['ifaces'] ?? []), $p) : []; $iu = array_values(array_filter($if, function ($x) { return $x['util'] !== null; }));
    $o['net_util'] = $iu ? lv_pct(max(array_column($iu, 'util'))) . ' (' . $iu[0]['if'] . ')' : '';
    $o['net_traffic'] = $nodes && array_filter(array_column($nodes, 'net_in_mbps'), 'is_numeric') ? lv_join(array_map(function ($x) { return $x['net_in_mbps'] === null ? '' : '수신 ' . $x['net_in_mbps'] . ' / 송신 ' . $x['net_out_mbps'] . ' Mb/s'; }, $nodes)) : '';
    $o['latency'] = ($m = lv_perf_metric($pf, 'latency')) ? lv_num(perf_ms($m, $m['avg'])) . ' ms' : '';
    $o['iops'] = ($m = lv_perf_metric($pf, 'ops')) ? lv_num($m['avg']) . ($m['unit'] && $m['unit'] !== '/s' ? ' ' . $m['unit'] : '') : '';
    $o['throughput'] = ($m = lv_perf_metric($pf, 'throughput')) ? lv_num($m['avg']) . ($m['unit'] ? ' ' . $m['unit'] : '') : '';
    return array_map('strval', $o);
}
/* 칸 이름 → 로그 값 키 (없으면 null). 이름만 보고 정함: CPU = 사양(클럭), 'CPU 사용률' = 사용률 */
const LV_LABELS = [
    'cpu_util' => '/^(cpu|프로세서)\s*(사용률|사용량|util(ization)?|usage|load|부하|%)|^(사용률|util)\s*cpu$/iu',
    'disk_util' => '/^(disk|디스크)\s*(사용률|util(ization)?|busy|부하)$/iu',
    'net_util' => '/^(network|네트워크|nic|interface|인터페이스)\s*(사용률|util(ization)?|usage)$/iu',
    'net_traffic' => '/^(network|네트워크)\s*(traffic|트래픽|처리량|throughput)$/iu',
    'latency' => '/^(latency|지연(\s*시간)?|응답\s*시간|response\s*time)(\s*\(?ms\)?)?$/iu',
    'iops' => '/^(iops|ops|초당\s*i\/?o)$/iu',
    'throughput' => '/^(throughput|처리량|대역폭)$/iu',
    'cpu' => '/^(cpu|processor|프로세서)(\s*(clock|speed|사양|클럭|속도))?$/iu',
    'cpu_type' => '/^(cpu|processor|프로세서)\s*(type|model|종류|모델)$/iu',
    'cpus' => '/^(cpu|processor|프로세서|core|코어)\s*(수|개수|count|cores?)$/iu',
    'mem' => '/^(system\s*)?(memory|메모리|mem|ram)(\s*(size|용량|크기))?$/iu',
    'nvram' => '/^(nvram|nvmem)(\s*(size|용량|크기))?$/iu',
    'license' => '/^(licen[cs]es?|라이선스|라이센스)$/iu',
    'ha' => '/^(ha|ha\s*(구성|config(uration)?|mode|모드)|이중화(\s*구성)?)$/iu',
];
function lv_key($label) { $n = ff_norm($label); if ($n === '' || mb_strlen($n) > 24) return null; foreach (LV_LABELS as $k => $re) if (preg_match($re, $n)) return $k; return null; }

/* ───────── 표 ───────── */
/* 표 머리글 하나 → [종류, 열] (종류: net · fc · lun · util). 모르는 열은 [null, null] */
function lv_col($h) {
    $h = ff_norm($h); $l = mb_strtolower($h);
    if (preg_match('/wwpn|wwn|port\s*name/u', $l)) return ['fc', 'wwpn'];
    if (preg_match('/link|링크|speed|속도|data\s*rate/u', $l)) return ['fc', 'link'];
    if (preg_match('/^(ip|ip\s*(주소|address)|address|주소|network\s*address|ip\/mask)$/u', $l)) return ['net', 'ip'];
    if (preg_match('/^lif|^(logical\s*)?interface\s*(name)?$|인터페이스\s*명/u', $l)) return ['net', 'lif'];
    if (preg_match('/vserver|svm/u', $l)) return [null, 'vs'];
    if (preg_match('/^(port|포트|physical\s*port|home\s*port|current\s*port|adapter|어댑터|slot)(\s*(명|name|번호))?$/u', $l)) return [null, 'port'];
    if (preg_match('/^(node|노드|controller|컨트롤러|current\s*node|host)(\s*(명|name))?$/u', $l)) return [null, 'node'];
    if (preg_match('/mapping|mapped|매핑|igroup|initiator|호스트\s*그룹/u', $l)) return ['lun', 'map'];
    if (preg_match('/lun\s*id/u', $l)) return ['lun', 'id'];
    if (preg_match('/^(lun|lun\s*(명|name|path|경로)|path|경로)$/u', $l)) return ['lun', 'path'];
    if (preg_match('/^lun\s*(상태|state|status)$/u', $l)) return ['lun', 'state'];
    if (preg_match('/^(os\s*type|type|유형)$/u', $l)) return ['lun', 'os'];
    if (preg_match('/용량|size|크기|capacity/u', $l)) return ['lun', 'size'];
    if (preg_match('/^cpu/u', $l)) return ['util', 'cpu'];
    if (preg_match('/^(disk|디스크)/u', $l)) return ['util', 'disk'];
    if (preg_match('/^(network|네트워크|net)\b|traffic|트래픽/u', $l)) return ['util', 'net'];
    if (preg_match('/^(상태|state|status|admin\/oper|oper)$/u', $l)) return [null, 'state'];
    if (preg_match('/^(is\s*)?home$/u', $l)) return ['net', 'home'];
    return [null, null];
}
/* 표의 종류: 제목·머리글로 정함. 'Network 구성 · FC 구성' 처럼 한 표에 두 종류가 나란하면 열을 나눠 각각 채움 */
function lv_table_kind($title, $cols) {
    $kinds = []; foreach ($cols as $c) { [$k] = lv_col($c); if ($k) $kinds[$k] = ($kinds[$k] ?? 0) + 1; }
    $t = mb_strtolower((string)$title); $all = $t . ' ' . mb_strtolower(implode(' ', array_map('strval', $cols)));
    if (preg_match('/스냅\s*미러|snap\s*mirror/u', $all) || preg_grep('/^(source|원본|소스)/iu', $cols) && preg_grep('/^(destination|대상|목적지)/iu', $cols)) return 'sm'; // 2026-12-17
    if (preg_match('/실\s*사용|physical/u', $all) && preg_match('/aggr|애그리|전체|total|가용|avail/u', $all)) return 'aggrphys'; // 2026-12-17
    if (isset($kinds['lun']) && (preg_match('/lun/u', $t) || preg_grep('/lun|mapp|매핑/iu', $cols))) return 'lun';
    if (preg_match('/lun/u', $t)) return 'lun';
    if (isset($kinds['net']) && (isset($kinds['fc']) || preg_match('/fc|fcp/u', $t))) return 'netfc';
    if (isset($kinds['net'])) return 'net';
    if (isset($kinds['fc']) || preg_match('/\bfc\b|fcp|fibre/u', $t)) return 'fc';
    if (count($kinds) === 1 && isset($kinds['util']) && $kinds['util'] >= 2 || preg_match('/사용률|utiliz|성능|performance/u', $t) && isset($kinds['util'])) return 'util';
    return null;
}
function lv_net_rows($p) {
    $L = lv_only(array_values(array_filter((array)(((array)($p['lv'] ?? []))['lifs'] ?? []), function ($x) { return strtolower((string)$x['vs']) !== 'cluster' && !preg_match('/^169\.254\./', $x['ip']); })), $p); // 클러스터 내부망(Cluster SVM · 169.254)은 뺌
    $nodes = array_unique(array_column($L, 'node')); $g = [];
    foreach ($L as $x) { $k = $x['node'] . '|' . $x['port']; $g[$k] = $g[$k] ?? ['node' => $x['node'], 'port' => $x['port'] . (count($nodes) > 1 && $x['node'] !== '' ? ' (' . $x['node'] . ')' : ''), 'ip' => [], 'lif' => [], 'vs' => [], 'state' => [], 'home' => []];
        $g[$k]['ip'][] = $x['ip']; $g[$k]['lif'][] = $x['lif']; $g[$k]['vs'][] = $x['vs']; $g[$k]['state'][] = $x['st']; $g[$k]['home'][] = $x['home']; }
    return array_values(array_map(function ($r) { foreach (['ip', 'lif', 'vs', 'state', 'home'] as $f) $r[$f] = implode("\n", array_values(array_unique(array_filter($r[$f], 'strlen')))); return $r; }, $g));
}
function lv_fc_rows($p) {
    $F = lv_only((array)(((array)($p['lv'] ?? []))['fc'] ?? []), $p); $nodes = array_unique(array_column($F, 'node'));
    return array_map(function ($x) use ($nodes) { $st = strtolower($x['st']); $up = in_array($st, ['online', 'up'], true) ? 'UP' : (in_array($st, ['offline', 'down', 'link-not-connected'], true) ? 'DOWN' : strtoupper($x['st']));
        return ['node' => $x['node'], 'port' => $x['port'] . (count($nodes) > 1 && $x['node'] !== '' ? ' (' . $x['node'] . ')' : ''), 'state' => $up, 'link' => $up . ($x['speed'] !== '' && $x['speed'] !== '0' ? '(' . $x['speed'] . 'Gb)' : ''), 'wwpn' => $x['wwpn']]; }, $F);
}
function lv_lun_rows($p) {
    return array_map(function ($x) { $ig = (array)($x['ig'] ?? []);
        return ['vs' => $x['vs'], 'path' => $x['path'], 'size' => $x['size'], 'state' => $x['st'] === '' ? '' : ucfirst($x['st']), 'os' => $x['os'],
            'map' => $x['map'] === 'mapped' ? 'Mapped' . ($ig ? ' (' . implode(', ', $ig) . ')' : '') : ($x['map'] === 'unmapped' ? 'Unmapped' : ''), 'id' => '']; }, (array)(((array)($p['lv'] ?? []))['luns'] ?? []));
}
function lv_util_rows($p, $u) {
    $N = $u ? lv_only((array)($u['nodes'] ?? []), $p) : []; $nm = []; // 명령 줄에서 읽은 노드 이름은 소문자로 바뀌어 있음: 로그의 노드 이름 그대로 표시
    foreach (array_merge(array_keys((array)($p['serial_nodes'] ?? [])), (array)(((array)($p['system'] ?? []))['nodes'] ?? []), array_column((array)(((array)($p['lv'] ?? []))['lifs'] ?? []), 'node')) as $x) $nm[strtolower((string)$x)] = (string)$x;
    return array_map(function ($x) use ($nm) { return ['node' => $nm[strtolower((string)$x['node'])] ?? $x['node'], 'cpu' => lv_pct($x['cpu_avg']) . ($x['cpu_max'] !== null ? ' / ' . lv_pct($x['cpu_max']) : ''), 'disk' => $x['disk_avg'] === null ? '' : lv_pct($x['disk_avg']) . ($x['disk_max'] !== null ? ' / ' . lv_pct($x['disk_max']) : ''),
        'net' => $x['net_in_mbps'] === null ? '' : $x['net_in_mbps'] . ' / ' . $x['net_out_mbps'] . ' Mb/s', 'state' => util_ko(max($x['cpu_avg'] ?? 0, $x['disk_avg'] ?? 0))]; }, $N);
}
/* 표 머리글에 맞춘 로그 줄들 ([[칸, …], …]). 알 수 없는 표·로그에 없는 표는 [] */
function lv_rows($e, $title, $cols) {
    $p = (array)($e['parsed'] ?? []); $kind = lv_table_kind($title, $cols); if (!$kind) return [];
    $cols = array_values($cols); $spec = array_map('lv_col', $cols);
    if ($kind === 'netfc') { // 열을 나눔: 처음 나온 종류(net 또는 fc)가 바뀌는 곳에서. 'Port' 가 두 번 나오면 두 번째 Port 부터 다음 묶음
        $seg = []; $cur = null; $seenPort = false; $kOf = function ($i) use ($spec) { return $spec[$i][0]; };
        foreach ($cols as $i => $c) { $k = $kOf($i); $f = $spec[$i][1];
            if ($f === 'port' && $seenPort) $cur = $cur === 'net' ? 'fc' : 'net'; if ($f === 'port') $seenPort = true;
            if ($k === 'net' || $k === 'fc') { if ($cur === null) $cur = $k; elseif ($k !== $cur && $f !== 'port') $cur = $k; }
            $seg[$i] = $cur ?? 'net'; }
        $sets = ['net' => lv_net_rows($p), 'fc' => lv_fc_rows($p)]; $n = max(count($sets['net']), count($sets['fc'])); $out = [];
        for ($r = 0; $r < $n; $r++) { $row = []; foreach ($cols as $i => $c) { $src = $sets[$seg[$i]][$r] ?? []; $row[] = (string)($src[$spec[$i][1] ?? ''] ?? ''); } $out[] = $row; }
        return $out;
    }
    if ($kind === 'sm' || $kind === 'aggrphys') { $out = [];
        foreach ($kind === 'sm' ? lv_sm_rows($p) : lv_aggrphys_rows($p) as $r) { $row = [];
            foreach ($cols as $c) { $h = mb_strtolower(ff_norm($c)); $raw = mb_strtolower((string)$c); // 단위는 괄호 안에 있으므로 원래 머리글로 봄
                if ($kind === 'sm') { $f = preg_match('/^(source|원본|소스)/u', $h) ? 'src' : (preg_match('/^(destination|대상|목적)/u', $h) ? 'dst' : (preg_match('/스케줄|schedule|주기/u', $h) ? 'sched' : (preg_match('/lag|지연/u', $h) ? 'lag' : (preg_match('/healthy|정상\s*여부/u', $h) ? 'healthy' : (preg_match('/last|마지막|최근/u', $h) ? 'last' : (preg_match('/type|종류|유형/u', $h) ? 'type' : (preg_match('/mirror\s*state|미러\s*상태|^state$|^상태$/u', $h) ? 'state' : (preg_match('/status|진행/u', $h) ? 'status' : ''))))))));
                    $row[] = $f === '' ? '' : (string)$r[$f]; continue; }
                $f = preg_match('/가용|avail|free/u', $h) ? 'avail' : (preg_match('/실\s*사용|physical/u', $h) ? 'phys' : (preg_match('/할당|used|사용/u', $h) ? 'used' : (preg_match('/전체|total|size|용량|크기/u', $h) ? 'total' : '')));
                $v = $f === '' ? null : $r[$f]; $row[] = $v === null ? '' : (preg_match('/gb/u', $raw) ? (string)round($v) : number_format(round($v)) . 'GB'); }
            if (implode('', $row) !== '') $out[] = $row; }
        return $out; }
    $src = $kind === 'net' ? lv_net_rows($p) : ($kind === 'fc' ? lv_fc_rows($p) : ($kind === 'lun' ? lv_lun_rows($p) : lv_util_rows($p, $e['util'] ?? ($p['util'] ?? null))));
    if ($kind === 'fc') foreach ($src as $i => $r) $src[$i]['ip'] = '';
    $out = []; foreach ($src as $r) { $row = []; foreach ($spec as $i => [$k, $f]) $row[] = (string)($f !== null ? ($r[$f] ?? '') : ''); if (implode('', $row) !== '') $out[] = $row; }
    return $out;
}

/* ───────── 보고서의 [작성 시 입력]에 로그 값을 기본값으로 ───────── */
/* $X = 보고서 form_extra, $eqs = [장비ID => 장비(ctx 장비 또는 ['parsed'=>…,'util'=>…,'perf'=>…])].
   엔지니어가 넣은 값(지난 보고서·양식 견본에서 이어받은 값이 아닌 것)은 그대로, 그 밖의 칸·표는 로그 값이 있으면 로그 값. 결과의 '_auto' 에 로그로 채운 칸 표시 */
function lv_effective($spec, $X, $eqs) {
    $X = json_decode(json_encode($X), true) ?: []; if (!$spec || !$eqs) return $X; $seed = (array)($X['_seeded'] ?? []); $sEq = (array)($seed['eq'] ?? []); $sT = array_flip((array)($seed['t'] ?? [])); $auto = ['eq' => [], 't' => []];
    $lv = []; foreach ($eqs as $id => $e) $lv[(string)$id] = lv_eq($e);
    $ei = (array)($X['_eq'] ?? []);
    foreach (fb_inputs($spec) as $d) { if (($d['scope'] ?? '') !== 'eq') continue; $k = lv_key($d['label'] ?? '') ?? lv_key($d['key']); if (!$k) continue;
        foreach ($lv as $id => $vals) { $v = (string)($vals[$k] ?? ''); if ($v === '') continue; $cur = (array)($ei[$id] ?? []);
            if (array_key_exists($d['key'], $cur) && !in_array($d['key'], (array)($sEq[$id] ?? []), true)) continue; // 엔지니어가 적은 값
            $cur[$d['key']] = $v; $ei[$id] = $cur; $auto['eq'][$id][] = $d['key']; } }
    if ($ei) $X['_eq'] = $ei;
    $grp = fb_eq_groups($spec); $hd = '';
    foreach ($spec['sections'] as $i => $s) { if (($s['type'] ?? '') === 'heading') $hd = (string)$s['text']; if (($s['type'] ?? '') !== 'table' || empty($s['columns']) || !empty($s['history'])) continue;
        $title = (string)($s['title'] ?? '') ?: $hd;
        foreach (isset($grp[$i]) ? array_keys($eqs) : [null] as $id) { $key = $id === null ? (string)$i : "$i@$id";
            $rows = []; foreach ($id === null ? $eqs : [$id => $eqs[$id]] as $e) $rows = array_merge($rows, lv_rows($e, $title, $s['columns']));
            $rows = array_values(array_map('json_decode', array_unique(array_map('json_encode', $rows)))); // 같은 클러스터 로그를 두 장비에 올렸을 때 같은 줄이 두 번 나오지 않게 (2026-12-17)
            if (!$rows) continue; if (isset($X[$key]) && !isset($sT[$key])) continue; // 엔지니어가 적은 줄
            $X[$key] = ['title' => (string)($s['title'] ?? ''), 'rows' => array_slice($rows, 0, 100)]; $auto['t'][] = $key; } }
    $X['_auto'] = $auto; return $X;
}
/* 보고서를 새로 만들 때 이어받은 값(지난 보고서·양식 견본)에 표시: 로그 값이 있으면 로그 값이 앞섬 */
function lv_seed_marks($X) {
    $X = (array)$X; $m = ['eq' => [], 't' => []];
    foreach ((array)($X['_eq'] ?? []) as $id => $vals) $m['eq'][(string)$id] = array_keys((array)$vals);
    foreach ($X as $k => $v) if (preg_match('/^\d+(@\d+)?$/', (string)$k)) $m['t'][] = (string)$k;
    $X['_seeded'] = $m; return $X;
}
/* [입력 저장]: 로그 값과 같은 칸·표는 저장하지 않음 (로그가 바뀌면 따라감), 이어받은 값을 그대로 둔 칸은 이어받은 값 표시를 유지 */
function lv_save_clean($x, $old, $eff, $spec = null) {
    $lk = []; foreach ($spec ? fb_inputs($spec) : [] as $d) if (($d['scope'] ?? '') === 'eq' && (lv_key($d['label'] ?? '') ?? lv_key($d['key']))) $lk[$d['key']] = 1; // 로그에서 읽을 수 있는 칸
    $x = json_decode(json_encode($x), true) ?: []; $old = json_decode(json_encode($old), true) ?: []; $eff = json_decode(json_encode($eff), true) ?: []; // stdClass 섞임을 배열로
    $auto = (array)($eff['_auto'] ?? []); $seed = (array)($old['_seeded'] ?? []); $keep = ['eq' => [], 't' => []];
    foreach ((array)($x['_eq'] ?? []) as $id => $vals) { $vals = (array)$vals;
        foreach ($vals as $k => $v) {
            if ((string)$v === '' && isset($lk[$k]) && !in_array($k, (array)(($auto['eq'] ?? [])[$id] ?? []), true) && !array_key_exists($k, (array)((((array)($old['_eq'] ?? []))[$id]) ?? []))) { unset($vals[$k]); continue; } // 로그에도 없고 적지도 않은 칸: 나중에 로그(성능 파일 등)가 들어오면 채워지게 비워 둠
            if (in_array($k, (array)(($auto['eq'] ?? [])[$id] ?? []), true) && (string)$v === (string)((((array)($eff['_eq'] ?? []))[$id] ?? [])[$k] ?? null)) { $wasSeed = in_array($k, (array)((($seed['eq'] ?? [])[$id]) ?? []), true);
                if ($wasSeed) { $vals[$k] = (((array)($old['_eq'] ?? []))[$id] ?? [])[$k] ?? ''; $keep['eq'][$id][] = $k; } else unset($vals[$k]); continue; }
            if (in_array($k, (array)((($seed['eq'] ?? [])[$id]) ?? []), true) && (string)$v === (string)((((array)($old['_eq'] ?? []))[$id] ?? [])[$k] ?? null)) $keep['eq'][$id][] = $k; }
        if ($vals) $x['_eq'][$id] = $vals; else unset($x['_eq'][$id]); }
    if (isset($x['_eq']) && !$x['_eq']) unset($x['_eq']);
    foreach ($x as $k => $v) { if (!preg_match('/^\d+(@\d+)?$/', (string)$k)) continue;
        if (in_array((string)$k, (array)($auto['t'] ?? []), true) && json_encode(array_values((array)($v['rows'] ?? []))) === json_encode(array_values((array)(($eff[$k] ?? [])['rows'] ?? [])))) {
            if (in_array((string)$k, (array)($seed['t'] ?? []), true) && isset($old[$k])) { $x[$k] = $old[$k]; $keep['t'][] = (string)$k; } else unset($x[$k]); continue; }
        if (in_array((string)$k, (array)($seed['t'] ?? []), true) && isset($old[$k]) && json_encode(array_values((array)($v['rows'] ?? []))) === json_encode(array_values((array)($old[$k]['rows'] ?? [])))) $keep['t'][] = (string)$k; }
    if ($keep['eq'] || $keep['t']) $x['_seeded'] = $keep;
    if (isset($x['_eq'])) $x['_eq'] = (object)$x['_eq'];
    return $x;
}
/* 보고서의 장비별 로그 자료 (화면용): [장비ID => ['parsed'=>…,'util'=>…,'perf'=>…]] */
function lv_report_eqs($r) {
    $a = jd($r['analysis'] ?? '', []); $o = [];
    foreach (report_eq_links($r['id']) as $e) { $d = $a[(string)$e['id']] ?? null; if (!$d) continue; $p = (array)($d['parsed'] ?? []);
        $o[(string)$e['id']] = ['parsed' => $p, 'util' => $p['util'] ?? null, 'perf' => $d['perf'] ?? null, 'perf_lv' => $d['perf_lv'] ?? null]; }
    return $o;
}
/* 보고서 문맥(ctx)의 장비들 → [장비ID => 장비] */
function lv_ctx_eqs($ctx) { $o = []; foreach ((array)($ctx['equipments'] ?? []) as $e) if (!empty($e['id'])) $o[(string)$e['id']] = $e; return $o; }
/* ───── ③ 표준 보고서(PDF·PPT·엑셀): 하드웨어 사양 · LUN 현황 (2026-12-11 "Memory·LUN 을 표준 보고서와 고객 양식 모두에") ─────
   로그(sysconfig -a · lun show · lun mapped show · license · cluster ha show)에 있는 것만, 없으면 표를 넣지 않음 (사실만) */
function lv_hw_table($e) {
    $p = (array)($e['parsed'] ?? []); $lv = (array)($p['lv'] ?? []);
    $hw = lv_only(array_map(function ($n, $x) { return (array)$x + ['node' => $n]; }, array_keys((array)($lv['hw'] ?? [])), array_values((array)($lv['hw'] ?? []))), $p);
    $rows = [];
    foreach ($hw as $x) if (($x['cpu'] ?? '') . ($x['mem'] ?? '') . ($x['nvram'] ?? '') . ($x['cpu_type'] ?? '') !== '')
        $rows[] = [(string)$x['node'], (string)($x['cpu'] ?? ''), (string)($x['cpus'] ?? ''), (string)($x['mem'] ?? ''), (string)($x['nvram'] ?? ''), (string)($x['cpu_type'] ?? '')];
    return $rows ? array_merge([['노드', 'CPU 클럭', '프로세서 수', 'Memory', 'NVRAM', '프로세서 종류']], $rows) : [];
}
/* 사양 표 아래 한 줄: HA · 라이선스 (로그에 있는 것만) */
function lv_hw_note($e) {
    $lv = (array)(((array)($e['parsed'] ?? []))['lv'] ?? []); $o = [];
    if (($lv['ha'] ?? '') !== '') $o[] = 'HA ' . $lv['ha'];
    if (!empty($lv['lic'])) $o[] = '라이선스 ' . implode(', ', (array)$lv['lic']);
    return implode(' · ', $o);
}
/* LUN 현황: [표, 전체 개수, 오프라인 개수]. $max 줄까지 */
function lv_lun_table($e, $max = 30) {
    $L = lv_lun_rows((array)($e['parsed'] ?? [])); if (!$L) return [[], 0, 0];
    $off = count(array_filter($L, function ($x) { return $x['state'] !== '' && strtolower($x['state']) !== 'online'; }));
    $rows = [['SVM', 'LUN 경로', '용량', '상태', 'Mapping (igroup)', 'OS']];
    foreach (array_slice($L, 0, $max) as $x) $rows[] = [$x['vs'], $x['path'], $x['size'], $x['state'], $x['map'], $x['os']];
    return [$rows, count($L), $off];
}
