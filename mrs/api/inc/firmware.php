<?php
/* 로그에서 SP(서비스 프로세서) 버전, 디스크 펌웨어, 인터페이스(어댑터) 펌웨어 읽기
   읽는 출력: system service-processor show -instance, sp status / rlm status (7-Mode),
             storage disk show -instance / -fields model,firmware-revision, sysconfig -a (어댑터 slot·디스크 목록), network fcp adapter show -instance */

function fw_empty() { return ['sp' => [], 'disks' => [], 'adapters' => []]; }
function fw_parse($txt) {
    $fw = fw_empty(); $host = ''; $ctx = ''; $node = ''; $spType = ''; $model = ''; $slot = null; $fcp = ''; $hdr = null;
    foreach (preg_split("/\r\n|\n|\r/", $txt) as $l) {
        if (preg_match('/^\s*([\w.\-]+)(?:::\*?)?>\s*(.*)$/', $l, $m)) { $host = $m[1]; $ctx = ''; $slot = null; $hdr = null; $spType = ''; $model = ''; continue; } // 새 명령어
        $t = trim($l);
        if ($t === '') { if ($ctx === 'disk') $model = ''; continue; }
        if (preg_match('/^X-Netapp-asup-hostname:\s*(\S+)/i', $t, $m)) { $host = $m[1]; continue; } // AutoSupport 묶음: 장비 이름
        if (strpos($t, '===== ASUP FILE:') === 0) { $ctx = ''; $slot = null; $hdr = null; $spType = ''; $model = ''; $node = ''; continue; }
        // storage disk show -fields ...firmware-revision... 표
        if (preg_match('/^disk\s+.*firmware-revision/i', $t)) { $hdr = preg_split('/\s+/', strtolower($t)); continue; }
        if ($hdr) {
            if (preg_match('/^-+(\s+-+)*$/', $t)) continue;
            $c = preg_split('/\s+/', $t); $mi = array_search('model', $hdr, true); $fi = array_search('firmware-revision', $hdr, true);
            if (count($c) === count($hdr) && $mi !== false && $fi !== false) { fw_disk($fw, $c[$mi], $c[$fi]); continue; }
            if (preg_match('/entries were displayed|^\d+ entr/i', $t)) $hdr = null;
            continue;
        }
        if (preg_match('/^Node:\s*(\S+)/i', $t, $m)) { $node = $m[1]; continue; }
        if (preg_match('/^Type of Device:\s*(\S+)/i', $t, $m)) { $ctx = 'sp'; $spType = strtoupper($m[1]); continue; }
        if (preg_match('/^(Service Processor|Remote LAN Module|Baseboard Management Controller)\s+Status/i', $t, $m)) { $ctx = 'sp'; $spType = stripos($m[1], 'Remote') === 0 ? 'RLM' : (stripos($m[1], 'Baseboard') === 0 ? 'BMC' : 'SP'); continue; }
        if (preg_match('/^Disk:\s*(\S+)/i', $t)) { $ctx = 'disk'; $model = ''; continue; }
        if (preg_match('/^Adapter:\s*(\S+)/i', $t, $m)) { $ctx = 'fcp'; $fcp = $m[1]; continue; }
        if (preg_match('/^slot\s+(\d+):\s*(.+)$/i', $t, $m)) { $ctx = 'slot'; $slot = ['name' => 'slot ' . $m[1], 'desc' => mb_substr($m[2], 0, 120)]; continue; }
        // sysconfig -a 디스크 목록: "0a.00.0 : NETAPP   X306_HJUPI02TSSM NA02 1847.7GB ..."
        if (preg_match('/^\S+\s*:\s*NETAPP\s+(\S+)\s+(\S+)\s+[\d.]+\s*[GTM]B/i', $t, $m)) { fw_disk($fw, $m[1], $m[2]); continue; }
        if ($ctx === 'disk' && preg_match('/^Model:\s*(\S+)/i', $t, $m)) { $model = $m[1]; continue; }
        if (!preg_match('/^(?:Running\s+)?Firmware\s*(?:rev(?:ision)?|version)?\s*:\s*(\S.*)$/i', $t, $m)) continue;
        $v = mb_substr(trim($m[1]), 0, 40);
        if ($ctx === 'sp') { $n = $node ?: $host; $fw['sp'][$n] = ['node' => $n, 'type' => $spType ?: 'SP', 'version' => $v]; }
        elseif ($ctx === 'disk' && $model) fw_disk($fw, $model, $v);
        elseif ($ctx === 'fcp') $fw['adapters'][($node ?: $host) . '|fc ' . $fcp] = ['node' => $node ?: $host, 'name' => 'FC ' . $fcp, 'desc' => 'FC adapter ' . $fcp, 'fw' => $v];
        elseif ($ctx === 'slot' && $slot) $fw['adapters'][$host . '|' . $slot['name'] . '|' . $slot['desc']] = ['node' => $host, 'name' => $slot['name'], 'desc' => $slot['desc'], 'fw' => $v];
    }
    $fw['adapters'] = array_slice($fw['adapters'], 0, 60, true);
    return $fw;
}
function fw_disk(&$fw, $model, $v) { if (preg_match('/^[\w\-.]+$/', $model) && preg_match('/^\w[\w.\-]*$/', $v)) $fw['disks'][$model][$v] = ($fw['disks'][$model][$v] ?? 0) + 1; }
function fw_merge($a, $b) {
    $a = $a ?: fw_empty();
    foreach ((array)($b['sp'] ?? []) as $k => $v) $a['sp'][$k] = $v;
    foreach ((array)($b['adapters'] ?? []) as $k => $v) $a['adapters'][$k] = $v;
    foreach ((array)($b['disks'] ?? []) as $m => $vs) foreach ($vs as $v => $n) $a['disks'][$m][$v] = max($a['disks'][$m][$v] ?? 0, $n); // 같은 출력이 여러 파일에 있어도 두 번 세지 않음
    return $a;
}
/* 펌웨어 버전 비교: 숫자 조각은 숫자로, 글자 조각은 글자로 (NA02 < NA51, 5.9 < 5.10, 01.11.06.00 < 1.12) */
function fw_cmp($a, $b) {
    preg_match_all('/\d+|[A-Za-z]+/', (string)$a, $x); preg_match_all('/\d+|[A-Za-z]+/', (string)$b, $y); $x = $x[0]; $y = $y[0];
    for ($i = 0; $i < max(count($x), count($y)); $i++) {
        if (!isset($x[$i])) return -1; if (!isset($y[$i])) return 1;
        $c = ctype_digit($x[$i]) && ctype_digit($y[$i]) ? ((int)$x[$i] <=> (int)$y[$i]) : strcasecmp($x[$i], $y[$i]);
        if ($c) return $c < 0 ? -1 : 1;
    }
    return 0;
}
