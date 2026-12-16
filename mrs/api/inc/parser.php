<?php
/* 스토리지(NetApp ONTAP 7-Mode / Cluster-Mode 중심) CLI 로그 파서.
   콘솔 출력(.txt/.log/.out) 또는 이를 묶은 .zip/.tar/.tgz/.gz 를 받아 모델·시리얼·버전, Aggregate·Volume 사용률,
   디스크·HA·포트 상태, 이벤트 로그를 추출합니다. 알 수 없는 형식이라도 오류 키워드 스캔은 항상 수행합니다. */

require_once __DIR__ . '/log_repair.php'; // 잘리거나 뒤섞인 로그 보정 (2026-12-15)
const P_SIZE = '\d+(?:\.\d+)?\s?[KMGTP]?B';
const P_DISK = '(?:(?<![\d.])\d+\.\d+\.\d+(?!\.?\d)|\d+[a-z]\.\d+(?:\.\d+)?|[\w-]+:\d+[a-z]\.\d+)';

function to_gb($s) {
    if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s?([KMGTP]?B)\s*$/i', $s, $m)) return 0.0;
    $u = ['B' => 1 / 1073741824, 'KB' => 1 / 1048576, 'MB' => 1 / 1024, 'GB' => 1.0, 'TB' => 1024.0, 'PB' => 1048576.0];
    return (float)$m[1] * $u[strtoupper($m[2])];
}
function human_gb($gb) {
    if ($gb >= 1024) return number_format($gb / 1024, 1) . ' TB';
    return $gb >= 10 ? number_format($gb, 0) . ' GB' : number_format($gb, 1) . ' GB';
}

/* ---------- 파일 → 텍스트 ---------- */
function tar_entries($data) {
    $out = []; $pos = 0; $len = strlen($data);
    while ($pos + 512 <= $len && count($out) < 500) {
        $h = substr($data, $pos, 512);
        if (trim($h, "\0") === '') break;
        $name = rtrim(substr($h, 0, 100), "\0");
        $prefix = rtrim(substr($h, 345, 155), "\0");
        if ($prefix !== '' && substr($h, 257, 5) === 'ustar') $name = $prefix . '/' . $name;
        $size = octdec(trim(substr($h, 124, 12), "\0 "));
        $type = $h[156];
        $pos += 512;
        if (($type === '0' || $type === "\0") && $size < 50 * 1048576) $out[] = [$name, substr($data, $pos, $size)];
        $pos += (int)ceil($size / 512) * 512;
    }
    return $out;
}
function extract_text($name, $data, $depth = 0) {
    $l = strtolower($name);
    if ($depth > 2) return '';
    if (substr($l, -4) === '.zip') {
        if (!class_exists('ZipArchive')) return '[zip 확장이 없어 압축을 풀 수 없습니다]';
        $tmp = tempnam(sys_get_temp_dir(), 'mrz'); file_put_contents($tmp, $data);
        $z = new ZipArchive(); $out = [];
        if ($z->open($tmp) === true) {
            for ($i = 0; $i < min($z->numFiles, 500); $i++) {
                $st = $z->statIndex($i);
                if (substr($st['name'], -1) === '/' || $st['size'] > 50 * 1048576) continue;
                $out[] = "\n### FILE {$st['name']}\n" . extract_text($st['name'], (string)$z->getFromIndex($i), $depth + 1);
            }
            $z->close();
        } else $out[] = '[압축 해제 실패]';
        @unlink($tmp);
        return implode("\n", $out);
    }
    if (preg_match('/\.(tar\.gz|tgz|tar)$/', $l)) {
        $raw = preg_match('/\.(tar\.gz|tgz)$/', $l) ? @gzdecode($data) : $data;
        if ($raw === false) return '[압축 해제 실패]';
        $out = [];
        foreach (tar_entries($raw) as [$n, $d]) $out[] = "\n### FILE $n\n" . extract_text($n, $d, $depth + 1);
        return implode("\n", $out);
    }
    if (substr($l, -3) === '.gz') { $d = @gzdecode($data); return $d === false ? '[압축 해제 실패]' : extract_text(substr($name, 0, -3), $d, $depth + 1); }
    $textExt = preg_match('/\.(txt|log|out|cfg|conf|csv|xml|json)$/', $l) || strpos(basename($l), '.') === false;
    if (!$textExt && strpos(substr($data, 0, 4096), "\0") !== false) return '';
    if (substr($data, 0, 3) === "\xEF\xBB\xBF") $data = substr($data, 3);
    // UTF-16 (Windows PowerShell '>' 저장, 메모장 '유니코드' 저장 등): 글자 사이에 NUL 이 끼어 아무 값도 못 읽으므로 UTF-8 로 바꿈
    $b2 = substr($data, 0, 2);
    if ($b2 === "\xFF\xFE" || $b2 === "\xFE\xFF") $data = (string)@mb_convert_encoding(substr($data, 2), 'UTF-8', $b2 === "\xFF\xFE" ? 'UTF-16LE' : 'UTF-16BE');
    elseif (strlen($data) > 64 && substr_count(substr($data, 0, 4096), "\0") > min(4096, strlen($data)) / 4) $data = (string)@mb_convert_encoding($data, 'UTF-8', $data[0] === "\0" ? 'UTF-16BE' : 'UTF-16LE');
    if (mb_check_encoding($data, 'UTF-8')) return $data;
    $c = @mb_convert_encoding($data, 'UTF-8', 'CP949');
    return $c !== false && $c !== '' ? $c : mb_convert_encoding($data, 'UTF-8', 'ISO-8859-1');
}

/* ---------- 파서 ---------- */
function empty_parsed() {
    return ['system' => new stdClass(), 'aggregates' => [], 'volumes' => [], 'disks' => ['failed' => [], 'spare' => 0], 'ha' => new stdClass(),
        'ports_down' => [], 'events' => ['emergency' => 0, 'alert' => 0, 'error' => 0, 'panic' => 0, 'top' => []], 'autosupport' => null, 'lines' => 0];
}
/* 표 머리글(----- 줄 위의 제목 줄)을 보고 열 위치를 알아내 Aggregate·Volume 표를 읽습니다.
   'storage aggregate show', 'aggr show -fields ...', 'volume show -fields ...', 'df -A' 처럼 열 순서가 달라도 읽을 수 있습니다.
   이름이 길어 다음 줄로 넘어간 행도 이어 붙입니다. */
function hdr_key($h) {
    $h = strtolower(trim($h));
    $map = ['aggregate' => 'aggr', 'aggr' => 'aggr', 'aggregate-name' => 'aggr', 'volume' => 'vol', 'vol' => 'vol', 'vserver' => 'svm', 'svm' => 'svm', 'node' => 'node', 'nodes' => 'node',
        'size' => 'total', 'total' => 'total', 'kbytes' => 'total', 'available' => 'avail', 'availsize' => 'avail', 'avail' => 'avail', 'used' => 'used', 'usedsize' => 'used',
        'used%' => 'pct', 'percent-used' => 'pct', 'capacity' => 'pct', 'use%' => 'pct', 'state' => 'state', 'type' => 'type', 'filesystem' => 'fs'];
    return $map[$h] ?? null;
}
function parse_header_tables($lines, &$res, &$aggrSeen, &$volSeen) {
    $S = '/^\d+(?:\.\d+)?\s?[KMGTP]?B$/i';
    $n = count($lines);
    for ($i = 1; $i < $n; $i++) {
        if (!preg_match('/^\s*-{3,}(\s+-{2,})+\s*$/', $lines[$i])) continue;
        $hdr = preg_split('/\s+/', trim($lines[$i - 1])); $keys = array_map('hdr_key', $hdr);
        $isA = in_array('aggr', $keys, true) && !in_array('vol', $keys, true); $isV = in_array('vol', $keys, true);
        if ((!$isA && !$isV) || !in_array('pct', $keys, true) && !(in_array('total', $keys, true) && (in_array('avail', $keys, true) || in_array('used', $keys, true)))) continue;
        $cols = count($hdr); $buf = [];
        for ($j = $i + 1; $j < $n; $j++) {
            $ln = $lines[$j];
            if (trim($ln) === '' || preg_match('/^\s*\d+ entries were displayed|^\s*[\w.\-]+::?\*?>|^### FILE/', $ln)) break;
            if (!$buf && preg_match('/^\s/', $ln)) continue; // 앞 행의 마지막 열(예: RAID Status)이 줄바꿈된 것
            $tok = preg_split('/\s+/', trim($ln));
            // 이름이 길어 줄바꿈된 행: 토큰이 모자라면 다음 줄과 합칩니다
            $buf = array_merge($buf, $tok);
            if (count($buf) < $cols - 1) continue;
            $row = $buf; $buf = [];
            if (count($row) > $cols) $row = array_slice($row, 0, $cols); // RAID 상태 등 뒤쪽 여분 무시
            $v = []; foreach ($keys as $k => $key) if ($key && isset($row[$k])) $v[$key] = $row[$k];
            $t = isset($v['total']) ? (preg_match($S, $v['total']) ? to_gb($v['total']) : (ctype_digit($v['total']) ? (int)$v['total'] / 1048576 : 0)) : 0;
            $a = isset($v['avail']) ? (preg_match($S, $v['avail']) ? to_gb($v['avail']) : (ctype_digit($v['avail']) ? (int)$v['avail'] / 1048576 : 0)) : 0;
            $u = isset($v['used']) ? (preg_match($S, $v['used']) ? to_gb($v['used']) : (ctype_digit($v['used']) ? (int)$v['used'] / 1048576 : 0)) : max($t - $a, 0);
            if (!$a && $t && $u) $a = max($t - $u, 0);
            $pct = isset($v['pct']) ? (int)rtrim($v['pct'], '%') : ($t ? (int)round($u / $t * 100) : 0);
            if (!$t && !isset($v['pct'])) continue;
            if ($isA) {
                $name = $v['aggr']; if (strpos($name, '/.snapshot') !== false || strpos($name, '/') !== false) continue;
                if (isset($aggrSeen[$name])) continue; $aggrSeen[$name] = 1;
                $res['aggregates'][] = ['node' => $v['node'] ?? '', 'name' => $name, 'total_gb' => $t, 'used_gb' => $u, 'avail_gb' => $a, 'pct' => $pct, 'state' => $v['state'] ?? ''];
            } else {
                $svm = $v['svm'] ?? ($v['node'] ?? ''); $name = $v['vol']; $key = $svm . '/' . $name;
                if (isset($volSeen[$key]) || isset($volSeen[$name])) continue; $volSeen[$key] = 1; $volSeen['#' . $name] = 1; // '#이름': df 출력(/vol/이름)과 같은 볼륨이 두 번 들어가지 않게
                $res['volumes'][] = ['node' => $svm, 'name' => $name, 'aggr' => $v['aggr'] ?? '', 'state' => $v['state'] ?? '', 'type' => strtoupper($v['type'] ?? ''), 'total_gb' => $t, 'used_gb' => $u, 'avail_gb' => $a,
                    'pct' => $pct, 'inode_pct' => null, 'protocol' => ''];
            }
        }
    }
}
/* OS 버전: 로그의 sysconfig -a(-v) 또는 version 출력에서 줄 맨 앞 'NetApp Release <버전>' 옆의 값만 씁니다.
   (아주 오래된 7-Mode 는 같은 자리에 'Data ONTAP Release <버전>'으로 나옵니다.) 추정하지 않으며, 없으면 빈칸.
   HA 두 노드의 버전이 다르면 둘 다 적습니다. */
function log_os_version($txt) {
    if (!preg_match_all('/^[ \t]*(?:NetApp|Data\s+ONTAP)\s+Release\s+([0-9][\w.]*)(\s+7-Mode)?\s*:/mi', $txt, $mm, PREG_SET_ORDER)) return '';
    $v = []; foreach ($mm as $m) { $x = $m[1] . (!empty($m[2]) ? ' 7-Mode' : ''); $v[$x] = 1; }
    return implode(' / ', array_slice(array_keys($v), 0, 2));
}
/* 시스템 시리얼: 정해진 자리에서만 읽습니다. HA 두 노드면 ' / ' 로 둘 다 (최대 2개). 없으면 빈칸.
   1) sysconfig -a: 'System Serial Number: 941426000232 (fas2240a)'
      줄 앞에 시각·프롬프트·--More-- 찌꺼기가 붙어 있어도 읽습니다 (터미널 기록 방식에 따라 붙음)
   2) system node show -instance: 'Node:' 와 'Model:' 이 있는 블록 안의 'Serial Number:' (셸프 DS…·디스크 X… 블록 제외)
   3) system node show -fields serialnumber 표 */
const SYS_SN_RX = '/(?:^|[^\w-])System[ \t]+Serial[ \t]+Number[ \t]*[:=][ \t]*([A-Za-z0-9][\w-]*)(?:[ \t]*\(([^)\s]+)\))?/mi';
function log_clean($txt) { // 터미널 제어 문자(백스페이스·ESC 색 코드 등)는 지우고 읽음
    return preg_replace(['/\x1B\[[0-9;?]*[A-Za-z]/', '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'], '', $txt);
}
function log_serial($txt) {
    $out = []; $txt = log_clean($txt);
    if (preg_match_all(SYS_SN_RX, $txt, $mm)) foreach ($mm[1] as $v) $out[$v] = 1;
    if (!$out) {
        $L = preg_split('/\r\n|\n|\r/', $txt); $node = null; $model = null;
        foreach ($L as $i => $l) {
            if (preg_match('/^\s*Node\s*:\s*(\S+)/i', $l)) { $node = $i; $model = null; continue; }
            if ($node !== null && $i - $node > 25) $node = null;
            if (preg_match('/^\s*(?:Shelf|Disk|Adapter|Module|FRU|Slot|Port|Component)\b/i', $l)) $node = null;
            if ($node !== null && preg_match('/^\s*Model\s*:\s*(\S+)/i', $l, $m)) $model = preg_match('/^(DS\d|X\d)/i', $m[1]) ? null : $m[1];
            if ($node !== null && $model && preg_match('/^\s*Serial\s+Number\s*:\s*([A-Za-z0-9][\w-]*)/i', $l, $m)) { $out[$m[1]] = 1; $node = null; }
        }
    }
    if (!$out && preg_match('/^\s*node\s+serialnumber\s*$/mi', $txt, $h, PREG_OFFSET_CAPTURE)) {
        foreach (array_slice(preg_split('/\r\n|\n|\r/', substr($txt, $h[0][1])), 1, 40) as $l) {
            if (preg_match('/^\s*-{3,}/', $l)) continue;
            if (!preg_match('/^\s*(\S+)\s+([A-Za-z0-9][\w-]*)\s*$/', $l, $m) || preg_match('/entries were displayed|::>/i', $l)) break;
            $out[$m[2]] = 1;
        }
    }
    return implode(' / ', array_slice(array_keys($out), 0, 2));
}
/* 분석 형식 버전: 올라와 있는 예전 로그는 원본이 남아 있으면 보고서를 만들 때 다시 읽습니다 (OS·시리얼·디스크 구성 규칙이 바뀐 경우) */
const PARSE_V = 16; // 16: 로그 값에 aggr show -instance 실 사용(Total Physical Used)·df .snapshot·볼륨 junction·snapmirror 관계·job schedule (AGGR 실 사용·스냅미러 상태·볼륨 스냅샷·용도 칸, 2026-12-17) / 15: 잘리거나 뒤섞인 로그 보정(log_repair: 출력 조각 제자리로·잘린 줄과 앞뒤가 맞지 않는 줄은 빼고 읽음, 2026-12-15) / 14: 시스템 로그 이벤트를 이름별로 묶어 건수·처음·마지막 시각·노드·대표 메시지 (진단 항목 설명, 2026-12-15) / 13: ADP 파티션별(P1~P4) 쓰임과 파티션 없는 디스크의 데이터·패리티·스페어 구분 (보고서 장비 현황 Disk 칸, 2026-12-15) / 12: df -i inode 사용률을 vol show 표 볼륨에도 (공용 보고서 inode 현황, 2026-12-11) / 11: 로그 값(lv: LIF·FC·사양·LUN·라이선스·HA) 읽기 (2026-12-11) / 10: 10: aggr01 을 OS 로 세던 문제, ADP·스토리지 풀 구분, 깨진 모델 줄 (2026-12-02)
/* OS(루트) 애그리거트 이름: aggr0*, root_aggr*, *_root 계열. 사용자 확인 2026-12-01: root_aggr 은 OS */
// aggr0, aggr0_노드 = OS. aggr01·aggr02 처럼 aggr0 뒤에 숫자가 붙은 이름은 데이터 애그리거트 (FAS2720 'aggr01' 이 OS 로 세지던 문제)
function is_os_aggr_name($a) { return (bool)preg_match('/^(aggr0(?!\d)|root_?aggr|root\b)|_root$|_root_aggr/i', (string)$a); }
const DISK_DEV = '(?:[0-9][0-9a-z]*\.[0-9a-z]+(?:\.[0-9]+)?(?:L\d+)?(?:P\d)?|[a-z0-9]+:[\w.\-]+)'; // 끝의 P1·P2·P3 = ADP 파티션
/* 디스크 구성 (사용자 기준, 2026-12-01). vol status -r / sysconfig -r / aggr status -r 의 RAID 구성표로 셉니다.
   - ADP 아님 (Device 에 P1·P2·P3 표시 없음): aggr0·root_aggr(루트 애그리거트) 에 할당된 디스크 = OS (root_aggr 은 OS — 이동구 2026-12-01), 나머지 애그리거트 RAID 그룹 디스크 = 데이터, spare 로 표시된 디스크 = Hot Spare
   - ADP (SAS·NL-SAS, P1·P2): P1·P2 로 표시된 디스크 = 데이터 (물리 디스크 단위로 셈), spare 로 표시된 디스크 = Hot Spare
   - ADP (SSD·NVMe, P1·P2·P3): P1·P2·P3 로 표시된 디스크 = 데이터, spare = Hot Spare
   ADP 는 OS 가 데이터 디스크의 파티션에 함께 있어 OS 디스크 개수를 따로 두지 않습니다(null). HA 상대 노드(partner) 디스크는 셈하지 않습니다. */
/* 디스크 자리 열쇠: 셸프.베이 (RAID 표의 SHELF·BAY 칸, 또는 장치 이름 0b.06.0 / 1.6.0 의 뒤 두 자리). 모델 표와 RAID 표를 잇는 데 씀 */
function disk_loc($dev, $shelf = null, $bay = null) {
    // FC 루프 디스크 (DS14 ATA·FC 셸프, 예: 0b.16 = 어댑터.루프ID): 장치 이름 그대로 (sysconfig -a 의 어댑터별 '16: NETAPP X268_…' 줄과 이어 붙임)
    if (preg_match('/^\d+[a-z]\.\d+$/i', preg_replace('/(?:L\d+)?(?:P\d)?$/', '', (string)$dev))) return strtolower(preg_replace('/(?:L\d+)?(?:P\d)?$/', '', (string)$dev));
    if ($shelf !== null && $bay !== null && ctype_digit((string)$shelf) && ctype_digit((string)$bay)) return (int)$shelf . '.' . (int)$bay;
    $p = explode('.', preg_replace('/(?:L\d+)?(?:P\d)?$/', '', (string)$dev));
    if (count($p) === 3 && ctype_digit($p[1]) && ctype_digit($p[2])) return (int)$p[1] . '.' . (int)$p[2];
    if (count($p) === 2 && ctype_digit($p[0]) && ctype_digit($p[1])) return (int)$p[0] . '.' . (int)$p[1]; // sysconfig -a 어댑터 아래 '00.1 : NETAPP …'
    return (string)$dev;
}
/* 디스크마다 모델 (셸프.베이 => 모델): disk show -instance 의 Disk:/Model:, disk show 모델 표, 7-Mode sysconfig -a 의 '0a.00.1 : NETAPP X…' */
function disk_model_map($txt) {
    $D = DISK_DEV; $o = []; $cur = null; $n = 0; $ad = null;
    foreach (preg_split('/\r\n|\n|\r/', $txt) as $l) {
        // 7-Mode sysconfig -a 의 FC 어댑터 아래 루프 디스크: 'slot 0: FC Host Adapter 0b' 다음 '16: NETAPP X268_HVIPB500F15 …' → 0b.16
        if (preg_match('/^\s*slot\s+\d+:.*\bAdapter\s+(\d+[a-z])\b/i', $l, $m)) $ad = strtolower($m[1]);
        elseif (preg_match('/^\s*slot\s+\d+:|::\*?>|^\s*[\w.\-]+\*?>\s/', $l)) $ad = null;
        if ($ad !== null && preg_match('/^\s*(\d{1,3})\s*:\s*\S+\s+(X\d{3,}[A-Z]?_\S+)/', $l, $m)) { $o[$ad . '.' . (int)$m[1]] = $m[2]; continue; }
        if (preg_match("/^\s*Disk:\s*($D)\s*$/", $l, $m)) { $cur = $m[1]; $n = 0; continue; }
        if ($cur !== null && ++$n > 20) $cur = null;
        if ($cur !== null && preg_match('/^\s*Model:\s*(\S+)/', $l, $m)) { $o[disk_loc($cur)] = $m[1]; $cur = null; continue; }
        // 모델 값은 디스크 모델 모양일 때만 (화면 출력이 섞여 '02.51: NETAPP  edia: Ethernet…' 처럼 깨진 줄은 버림)
        if ((preg_match("/^\s*($D)\s*:\s*NETAPP\s+(\S+)/", $l, $m) || preg_match("/^\s*($D)\s*:\s*\S+\s+(X\d{3,}[A-Z]?_\S+)/", $l, $m) || preg_match("/^\s*($D)\s+(X\d{3,}[A-Z]?_\S+)/", $l, $m))
            && disk_model_ok($m[2])) $o[disk_loc($m[1])] = $m[2];
    }
    return $o;
}
function disk_model_ok($m) { return (bool)preg_match('/^(?=[\w\-.]*\d)[A-Z0-9][\w\-.]{4,39}$/i', (string)$m); }
/* 노드 이름 => 시스템 시리얼 (system node show -instance 블록, system node show 표). 없으면 빈 배열 */
function log_serial_nodes($txt) {
    $o = []; $node = null; $i0 = 0; $txt = log_clean($txt);
    // sysconfig -a: 'System Serial Number: 시리얼 (노드 이름)'
    if (preg_match_all(SYS_SN_RX, $txt, $mm, PREG_SET_ORDER)) foreach ($mm as $m) if (!empty($m[2])) $o[$m[2]] = $o[$m[2]] ?? $m[1];
    foreach (preg_split('/\r\n|\n|\r/', $txt) as $i => $l) {
        if (preg_match('/^\s*Node\s*:\s*(\S+)\s*$/i', $l, $m)) { $node = $m[1]; $i0 = $i; continue; }
        if ($node !== null && ($i - $i0 > 25 || preg_match('/^\s*(?:Shelf|Disk|Adapter|Module|FRU|Slot|Port|Component)\b/i', $l))) $node = null;
        if ($node !== null && preg_match('/^\s*Serial\s+Number\s*:\s*(\d{9,})\s*$/i', $l, $m)) { $o[$node] = $o[$node] ?? $m[1]; $node = null; }
        if (preg_match('/^(\S+)\s+\d+\s+(\d{9,})\s+\S+\s+(?:ok|false|true)\b/i', $l, $m)) $o[$m[1]] = $o[$m[1]] ?? $m[2];
    }
    return $o;
}
function disk_layout_one($txt) {
    $D = DISK_DEV; $agg = []; $spare = []; $broken = []; $partner = []; $types = []; $maxP = 0; $hyb = []; $pAdp = []; $pPool = []; $ptc = []; $whc = []; $pSp = [];
    $cur = null; $sect = ''; $ds = []; $dsHdr = false; $unas = []; $info = []; $loc = []; $dty = [];
    $phys = function ($d) { return preg_replace('/P\d$/', '', $d); };
    foreach (preg_split('/\r\n|\n|\r/', $txt) as $l) {
        if (preg_match('/::\*?>|^\s*[\w.\-]+>\s/', $l)) { $sect = ''; $cur = null; $dsHdr = false; }
        if (preg_match('/show-spare-disks/i', $l)) { $sect = 'cspare'; continue; }
        if (preg_match('/^\s*Aggregate:?\s+(\S+)\s+\(((?:online|offline|restricted|failed|creating|mounting|unmounted|quiesc\w*|reverted|relocating|destroying|inconsistent|partial|unknown)\b[^)]*)\)/i', $l, $m)) {
            $cur = $m[1]; $sect = 'aggr'; $st = array_map('trim', explode(',', $m[2])); $info[$cur] = ['state' => $st[0], 'raid' => $st[1] ?? ''];
            $hyb[$cur] = (bool)preg_match('/\bhybrid\b/i', $m[2]); continue; } // hybrid = Flash Pool (SSD 스토리지 풀 파티션은 ADP 가 아님)
        if (preg_match('/^\s*(?:Pool\d+\s+)?Spare disks\b/i', $l)) { $sect = 'spare'; $cur = null; continue; }
        if (preg_match('/^\s*Broken disks\b/i', $l)) { $sect = 'broken'; $cur = null; continue; }
        if (preg_match('/^\s*Partner disks\b/i', $l)) { $sect = 'partner'; $cur = null; continue; }
        // RAID 표의 줄: 역할  Device  HA SHELF BAY CHAN Pool Type RPM ...
        if (preg_match("/^\s*(dparity|parity|tparity|data|shared|spare|partner|failed|broken|admin removed|admin failed|bypassed|not responding)\s+($D)\s+(.*)$/i", $l, $m)) {
            $role = strtolower($m[1]); $dev = $m[2];
            // 파티션(P1~P4): 일반 애그리거트(루트·데이터)에 쓰이면 ADP, hybrid(Flash Pool) 애그리거트의 SSD 파티션이면 스토리지 풀
            if (preg_match('/P(\d)$/', $dev, $pm) && !in_array($role, ['partner'], true) && $sect !== 'partner') {
                if ($cur !== null && !empty($hyb[$cur])) $pPool[$phys($dev)] = 1;
                elseif ($cur !== null) { $maxP = max($maxP, (int)$pm[1]); $pAdp[$phys($dev)] = 1; }
            }
            if (preg_match('/\b(SSD(?:-NVM|-CAP)?|NVMe|SAS|BSAS|FSAS|MSATA|SATA|ATA|FCAL)\b/i', $m[3], $tm)) $types[strtoupper($tm[1])] = 1;
            $q = preg_match('/^\s*\S+\s+(\d+)\s+(\d+)\s/', $m[3], $q) ? $q : [null, null, null];
            $loc[$phys($dev)] = disk_loc($phys($dev), $q[1], $q[2]);
            $dty[$phys($dev)] = trim(strtoupper($tm[1] ?? '') . '|' . (preg_match('/(\d+)\/\d+\s*$/', $m[3], $sz) ? $sz[1] : ''), '|');
            // 디스크·파티션마다 쓰임 (보고서 Disk 칸: 파티션별 줄 / 파티션 없는 디스크는 OS·D·P·H). 루트(OS) 애그리거트에 든 것은 역할과 관계없이 OS
            $cat = ($role === 'partner' || $sect === 'partner') ? '' : ($role === 'spare' ? 'h' : (in_array($role, ['failed', 'broken', 'admin removed', 'admin failed', 'bypassed', 'not responding'], true) || $sect === 'broken' ? 'b'
                : ($cur === null ? '' : (is_os_aggr_name($cur) ? 'o' : (in_array($role, ['parity', 'dparity', 'tparity'], true) ? 'p' : 'd')))));
            if ($cat !== '') { if (preg_match('/P(\d)$/', $dev, $pm2)) { $ptc[$phys($dev)][(int)$pm2[1]] = $cat; if ($cur === null && $cat === 'h' && empty($pPool[$phys($dev)])) $pSp[$phys($dev)] = 1; } else $whc[$phys($dev)] = $whc[$phys($dev)] ?? $cat; }
            if ($role === 'partner' || $sect === 'partner') $partner[$phys($dev)] = 1;
            elseif ($role === 'spare') $spare[$phys($dev)] = 1;
            elseif (in_array($role, ['failed', 'broken', 'admin removed', 'admin failed', 'bypassed', 'not responding'], true) || $sect === 'broken') $broken[$phys($dev)] = 1;
            elseif ($cur !== null) $agg[$cur][$phys($dev)] = 1;
            continue;
        }
        // cDOT show-spare-disks 표
        if ($sect === 'cspare' && preg_match("/^\s*($D)\s+(SAS|BSAS|FSAS|MSATA|SATA|ATA|SSD|SSD-NVM|SSD-CAP|FCAL|LUN|VMDISK)\b/i", $l, $m)) { $spare[$phys($m[1])] = 1; $types[strtoupper($m[2])] = 1; $whc[$phys($m[1])] = $whc[$phys($m[1])] ?? 'h'; continue; }
        // RAID 표가 없을 때만 쓰는 storage disk show 표 (Container Type 칸)
        if (preg_match('/Container\s+Container/i', $l) || preg_match('/^\s*Disk\s+Size\s+Shelf\s+Bay\s+Type\s+Type\s+Name/i', $l)) { $dsHdr = true; continue; }
        if ($dsHdr && preg_match("/^\s*($D)\s+\S+\s+(?:\d+|-)\s+(?:\d+|-)\s+(\S+)\s+(aggregate|spare|shared|broken|unassigned|remote|maintenance|unknown|labelmaint|foreign|unsupported)\b\s*(\S+)?/i", $l, $m)) $ds[$m[1]] = [strtolower($m[3]), $m[4] ?? '', strtoupper($m[2])];
    }
    $src = 'raid';
    if (!$agg && !$spare && !$broken && $ds) {
        $src = 'disk show';
        foreach ($ds as $dev => [$t, $n, $ty]) {
            $types[$ty] = 1;
            if ($t === 'aggregate') $agg[$n ?: '?'][$dev] = 1; elseif ($t === 'spare') $spare[$dev] = 1; elseif ($t === 'broken') $broken[$dev] = 1;
            elseif ($t === 'unassigned') $unas[$dev] = 1; elseif ($t === 'remote') $partner[$dev] = 1;
            elseif ($t === 'shared') { $maxP = max($maxP, 2); $agg['(shared)'][$dev] = 1; }
        }
    }
    if (!$agg && !$spare && !$broken) return null;
    // ADP = 루트·데이터 애그리거트 디스크가 파티션(P1·P2, P1·P2·P3)으로 나뉨. 가장 큰 파티션 번호 3 이상 = root-data-data
    $adp = $maxP >= 1 ? ($maxP >= 3 ? 'rdd' : 'rd') : '';
    $inAgg = []; foreach ($agg as $ds2) $inAgg += $ds2;
    $spare = array_diff_key($spare, $inAgg); // ADP 에서 파티션 일부만 spare 인 디스크는 데이터 디스크로 이미 셈
    $aggN = []; foreach ($agg as $a => $ds2) $aggN[$a] = count($ds2);
    $osAggrs = []; $os = null; $data = count($inAgg);
    if (!$adp) {
        $os = 0; $osDisks = [];
        foreach ($agg as $a => $ds2) if (is_os_aggr_name($a)) { $osAggrs[] = $a; $osDisks += $ds2; }
        $os = count($osDisks); $data = count(array_diff_key($inAgg, $osDisks));
    }
    $own = $inAgg + $spare + $broken + $unas;
    // 디스크별 자리(셸프.베이)와 RAID 표의 종류|물리 MB: 보고서에서 파트넘버별로 OS·데이터·스페어를 나눠 셈
    $osSet = (!$adp && isset($osDisks)) ? $osDisks : [];
    $k = function ($set) use ($loc) { $o = []; foreach (array_keys($set) as $d) $o[] = $loc[$d] ?? disk_loc($d); return $o; };
    $dk = ['o' => $k($osSet), 'd' => $k(array_diff_key($inAgg, $osSet)), 'h' => $k($spare), 'b' => $k($broken),
        'p' => $k(array_intersect_key($pAdp + ($adp ? $pSp : []), $own)), 'sp' => $k(array_diff_key(array_intersect_key($pPool, $own), $pAdp))]; // 파티션 디스크 자리: ADP(스페어 파티션만 있는 디스크 포함) / SSD 스토리지 풀
    $dt = []; foreach ($dty as $d => $t) $dt[$loc[$d] ?? disk_loc($d)] = $t;
    // 디스크 자리 => 파티션 번호 => 쓰임 (o OS · d 데이터 · p 패리티 · h 스페어 · b 고장) / 파티션 없는 디스크 자리 => 쓰임. 이 노드가 가진 것만 (상대 노드 소유 파티션은 빠짐)
    $pt = []; foreach ($ptc as $d => $ps) if (isset($own[$d])) { ksort($ps); $pt[$loc[$d] ?? disk_loc($d)] = $ps; }
    $wc = []; foreach ($whc as $d => $c) if (isset($own[$d]) && !isset($ptc[$d])) $wc[$loc[$d] ?? disk_loc($d)] = $c;
    foreach ($aggN as $a => $n) $info[$a] = ($info[$a] ?? ['state' => '', 'raid' => '']) + ['disks' => $n];
    // 이 노드와 HA 상대 노드 이름 (sysconfig -a 'System ID: … (이름); partner ID: … (이름)' 또는 AutoSupport 머리글)
    $node = preg_match('/System ID:\s*\S+\s*\(([^)]+)\)/i', $txt, $m) ? $m[1] : (preg_match('/^X-Netapp-asup-hostname:\s*(\S+)/im', $txt, $m) ? $m[1] : '');
    $pnode = preg_match('/partner ID:\s*\S+\s*\(([^)]+)\)/i', $txt, $m) ? $m[1] : (preg_match('/^X-Netapp-asup-partner-hostname:\s*(\S+)/im', $txt, $m) ? $m[1] : '');
    return ['source' => $src, 'node' => $node, 'partner_node' => $pnode, 'aggr_info' => $info, 'adp' => $adp, 'types' => array_keys($types), 'total' => count($own), 'aggrs' => $aggN, 'os_aggrs' => $osAggrs,
        'os' => $os, 'data' => $data, 'spare' => count($spare), 'broken' => count($broken), 'unassigned' => count($unas), 'partner' => count($partner), 'pool' => count($dk['sp']), 'dk' => $dk, 'dt' => $dt, 'pt' => $pt, 'wc' => $wc];
}
/* 부품 조회용 목록: 어댑터(slot 줄 + Part number / Model Name), 셸프(셸프 번호별 모델) */
function parts_inventory($txt) {
    $ad = []; $sh = []; $cur = null; $shName = null;
    foreach (preg_split('/\r\n|\n|\r/', $txt) as $l) {
        if (preg_match('/^\s*slot\s+(\d+):\s*(.+?)\s*$/i', $l, $m)) { $cur = 'slot ' . $m[1] . '|' . mb_substr($m[2], 0, 100); $ad[$cur] = $ad[$cur] ?? ['slot' => 'slot ' . $m[1], 'desc' => mb_substr($m[2], 0, 100), 'pn' => '', 'model' => '']; continue; }
        if (preg_match('/::\*?>|^\s*[\w.\-]+>\s/', $l)) $cur = null;
        if ($cur && preg_match('/^\s*Part number:\s*(\d{3}-\d{5})/i', $l, $m) && !$ad[$cur]['pn']) $ad[$cur]['pn'] = $m[1];
        if ($cur && preg_match('/^\s*Model Name:\s*(X[\w\-]+)/i', $l, $m) && !$ad[$cur]['model']) $ad[$cur]['model'] = $m[1];
        if (preg_match('/^\s*Shelf\s+(\d+):\s+((?:DS|DE|NS|NX)[\w\-]+)/', $l, $m)) $sh[$m[1]] = $m[2]; // sysconfig -a
        if (preg_match('/^\s*Shelf Name:\s*(\S+)/i', $l, $m)) $shName = $m[1];
        if ($shName && preg_match('/^\s*Model:\s*((?:DS|DE|NS|NX)[\w\-]+)/i', $l, $m)) { $sh[$shName] = $m[1]; $shName = null; }
        if (preg_match('/^\s*(\d+\.\d+)\s+\d+\s+\S+\s+((?:DS|DE|NS|NX)[\w\-]+)\s+(?:IOM|NSM)\S*/', $l, $m)) $sh[$m[1]] = $m[2]; // storage shelf show 표
    }
    return ['adapters' => array_values(array_filter($ad, function ($a) { return $a['pn'] !== '' || $a['model'] !== ''; })), 'shelves' => $sh];
}
function parse_text($txt) {
    $res = empty_parsed(); $sys = []; $ha = [];
    // 잘리거나 뒤섞인 로그: 출력 조각을 제 명령어로 다시 나누고, 잘린 줄·앞뒤가 맞지 않는 줄은 뺀 글로 읽음 (값을 채우지는 않음, 2026-12-15)
    $rep = log_repair($txt); if ($rep['changed']) $txt = $rep['text']; if ($rep['notes']) $res['repair'] = $rep['notes'];
    $res['lines'] = substr_count($txt, "\n") + 1;
    $S = P_SIZE; $D = P_DISK;
    $osv = log_os_version($txt); if ($osv !== '') $sys['os_version'] = $osv;
    // 모델: 'Model Name:'(sysconfig) > 'System Model:' > 'Model:'(system node show). 셸프(DS…)·디스크 모델은 쓰지 않음
    foreach (['/^\s*Model\s+Name\s*[:=]\s*(\S+)/im', '/^\s*System\s+Model\s*[:=]\s*(\S+)/im', '/^\s*Model\s*[:=]\s*((?!DS\d|X\d)\S+)/im'] as $rx)
        if (preg_match($rx, $txt, $m)) { $sys['model'] = $m[1]; break; }
    $sn = log_serial($txt); if ($sn !== '') $sys['serial'] = $sn;
    if (preg_match('/^\s*(?:Hostname|Node(?:\s+Name)?)\s*[:=]\s*(\S+)/im', $txt, $m)) $sys['hostname'] = $m[1];
    if (preg_match('/^\s*autosupport\.enable\s*[:=]?\s*(enable|on|disable|off)/im', $txt, $m) || preg_match('/autosupport[^\n]*show[^\n]*\n(?:[^\n]*\n){0,12}?\s*State\s*[:=]\s*(enable|on|disable|off)/i', $txt, $m)) $res['autosupport'] = in_array(strtolower($m[1]), ['enable', 'on'], true);

    $inode = [];
    if (preg_match_all('#^(/vol/[^/\s]+/?)\s+\d+\s+\d+\s+(\d+)%#m', $txt, $mm, PREG_SET_ORDER))
        foreach ($mm as $x) { $p = explode('/', trim($x[1], '/')); $inode[end($p)] = (int)$x[2]; }

    $section = ''; $nodes = []; $aggrSeen = []; $volSeen = []; $failedSeen = []; $ev = []; $evi = [];
    $allLines = preg_split('/\r\n|\n|\r/', $txt);
    parse_header_tables($allLines, $res, $aggrSeen, $volSeen);
    foreach ($allLines as $raw) {
        $line = rtrim($raw);
        if (trim($line) === '') continue;
        if (preg_match('/^\s*([\w.\-]+)(?:::?\*?>|\*?>)\s*(.+)$/', $line, $pm)) {
            $section = strtolower(trim($pm[2]));
            if (strpos(explode('>', $line)[0], '::') === false && !isset($sys['hostname'])) $sys['hostname'] = $pm[1];
            continue;
        }
        if (strpos($line, '### FILE') === 0) { $section = strtolower($line); continue; }
        if (preg_match('/^(\S+)\s+(true|false)\s+(true|false)\s+.*?\s((?:FAS|AFF|ASA)[-\w]*\d\w*|[AC]\d{3}\w*)\b/i', $line, $m)) {
            $nodes[] = $m[1]; if (!isset($sys['model'])) $sys['model'] = $m[4]; continue;
        }
        if (preg_match("/^(\S+)\s+($S)\s+($S)\s+(\d+)%\s+(\S+)\s+(\d+)\s+(\S+)/i", $line, $m)) {
            if (!isset($aggrSeen[$m[1]]) && strtolower($m[1]) !== 'aggregate') {
                $aggrSeen[$m[1]] = 1; $t = to_gb($m[2]); $a = to_gb($m[3]);
                $res['aggregates'][] = ['node' => $m[7], 'name' => $m[1], 'total_gb' => $t, 'used_gb' => max($t - $a, 0), 'avail_gb' => $a, 'pct' => (int)$m[4], 'state' => $m[5]];
            }
            continue;
        }
        if (preg_match("/^(\S+)\s+(\S+)\s+(\S+)\s+(online|offline|restricted)\s+(RW|DP|LS|TMP)\s+($S)\s+($S)\s+(\d+)%/i", $line, $m)) {
            $key = $m[1] . '/' . $m[2];
            if (!isset($volSeen[$key])) {
                $volSeen[$key] = 1; $volSeen['#' . $m[2]] = 1; $t = to_gb($m[6]); $a = to_gb($m[7]);
                $res['volumes'][] = ['node' => $m[1], 'name' => $m[2], 'aggr' => $m[3], 'state' => $m[4], 'total_gb' => $t, 'used_gb' => max($t - $a, 0), 'avail_gb' => $a,
                    'pct' => (int)$m[8], 'inode_pct' => $inode[$m[2]] ?? null, 'protocol' => ''];
            }
            continue;
        }
        $kb = false; $m7 = null;
        if (preg_match("/^(\S+)\s+($S)\s+($S)\s+($S)\s+(\d+)%/i", $line, $m)) $m7 = $m;
        elseif (preg_match('/^(\S+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)%/', $line, $m)) { $m7 = $m; $kb = true; }
        if ($m7) {
            $name = $m7[1];
            if (strpos($name, '.snapshot') !== false || in_array(strtolower($name), ['filesystem', 'aggregate'], true)) continue;
            $conv = $kb ? function ($s) { return (int)$s / 1048576; } : 'to_gb';
            $t = $conv($m7[2]); $u = $conv($m7[3]); $a = $conv($m7[4]); $pct = (int)$m7[5];
            if (strpos($name, '/vol/') === 0) {
                $p = explode('/', trim($name, '/')); $vn = end($p);
                if (!isset($volSeen[$vn]) && !isset($volSeen['#' . $vn])) {
                    $volSeen[$vn] = 1;
                    $res['volumes'][] = ['node' => $sys['hostname'] ?? '', 'name' => $vn, 'aggr' => '', 'state' => '', 'total_gb' => $t, 'used_gb' => $u, 'avail_gb' => $a,
                        'pct' => $pct, 'inode_pct' => $inode[$vn] ?? null, 'protocol' => ''];
                }
            } elseif ((strpos($section, '-a') !== false || strpos($section, 'aggr') !== false || strpos($name, 'aggr') === 0) && !isset($aggrSeen[$name])) {
                $aggrSeen[$name] = 1;
                $res['aggregates'][] = ['node' => $sys['hostname'] ?? '', 'name' => $name, 'total_gb' => $t, 'used_gb' => $u, 'avail_gb' => $a, 'pct' => $pct, 'state' => ''];
            }
            continue;
        }
        $low = strtolower($line);
        if ((strpos($section, 'broken') !== false || strpos($section, '-f') !== false || strpos($low, 'failed') !== false || strpos($low, 'broken') !== false)
            && preg_match("/($D).*\b(broken|failed|fail|prefailed)\b/i", $line, $m)) {
            if (!isset($failedSeen[$m[1]])) { $failedSeen[$m[1]] = 1; $res['disks']['failed'][] = ['disk' => $m[1], 'line' => mb_substr(trim($line), 0, 160)]; }
            continue;
        }
        if (preg_match("/^\s*spare\s+($D)|^\s*($D)\s+.*\bspare\b/i", $line)) { $res['disks']['spare']++; continue; }
        if (strpos($section, 'failover') !== false && preg_match('/^(\S+)\s+(\S+)\s+(true|false)\s+(.+)$/i', $line, $m) && strtolower($m[1]) !== 'node') {
            $ha['nodes'][] = ['node' => $m[1], 'partner' => $m[2], 'takeover_possible' => strtolower($m[3]) === 'true', 'state' => mb_substr(trim($m[4]), 0, 120)];
            continue;
        }
        if (strpos($low, 'cluster enabled') !== false || (strpos($low, 'takeover') !== false && strpos($low, 'disabled') !== false)) {
            $ha['cf_status'] = mb_substr(trim($line), 0, 160);
            if (strpos($low, 'disabled') !== false) $ha['takeover_disabled'] = true;
        }
        if (preg_match('/^\s*(?:\S+\s+)?((?:e|a)\d+[a-z](?:-\d+)?)\s+\S+\s+\S+\s+down\b/i', $line, $m)
            && (strpos($section, 'port') !== false || strpos($section, 'ifgrp') !== false || strpos($section, 'network') !== false)) {
            if (!in_array($m[1], $res['ports_down'], true)) $res['ports_down'][] = $m[1];
            continue;
        }
        if (preg_match('/[Ll]ink (?:is )?down on (?:port )?((?:e|a)\d+[a-z](?:-\d+)?)/', $line, $m) && !in_array($m[1], $res['ports_down'], true)) $res['ports_down'][] = $m[1];
        if (preg_match('/\b(EMERGENCY|ALERT|ERROR)\s+([\w.]+)\s*:?\s*(.*)$/', $line, $m)) {
            $sev = strtolower($m[1]); $res['events'][$sev]++; $k = "$sev|{$m[2]}"; $ev[$k] = ($ev[$k] ?? 0) + 1;
            ev_note($evi, $k, $line, preg_match('/\d{1,2}:\d{2}:\d{2}\s+(\S+)\s+(?:EMERGENCY|ALERT|ERROR)\b/', $line, $nm) ? $nm[1] : '', $m[3]); continue;
        }
        if (preg_match('/\[([\w-]+):([\w.]+):(emergency|alert|critical|error)\]:?\s*(.*)$/i', $line, $m)) {
            $sev = strtolower($m[3]); if ($sev === 'critical') $sev = 'alert';
            $res['events'][$sev]++; $k = "$sev|{$m[2]}"; $ev[$k] = ($ev[$k] ?? 0) + 1; ev_note($evi, $k, $line, $m[1], $m[4]); continue;
        }
        if (preg_match('/\b(PANIC|panic string|Kernel panic)\b/', $line)) $res['events']['panic']++;
    }
    if ($nodes) { $sys['nodes'] = $nodes; if (!isset($sys['hostname'])) $sys['hostname'] = $nodes[0]; }
    if (!empty($ha['nodes'])) $ha['takeover_possible'] = !in_array(false, array_column($ha['nodes'], 'takeover_possible'), true);
    elseif (!empty($ha['takeover_disabled'])) $ha['takeover_possible'] = false;
    arsort($ev);
    $top = [];
    foreach (array_slice($ev, 0, 12, true) as $k => $c) { [$s, $e] = explode('|', $k, 2); $top[] = ['severity' => $s, 'event' => $e, 'count' => $c]; }
    $res['events']['top'] = $top; $res['events']['groups'] = ev_groups($ev, $evi);
    $res['system'] = $sys ?: new stdClass();
    $res['ha'] = $ha ?: new stdClass();
    // cDOT 점검 명령어별 결과 (정기=평시 / 특별=평시+상세)
    if (preg_match('/^\s*[\w.\-]+::\*?>/m', $txt)) { $res['cdot'] = cdot_eval($txt); $res['os_mode'] = 'cdot'; $res['util'] = util_parse($txt); $res['access'] = access_parse($txt); }
    elseif (preg_match('/^\s*[\w.\-]+\*?>\s/m', $txt)) { $res['cdot'] = cdot_eval($txt, '7mode'); $res['os_mode'] = '7mode'; $res['util'] = util_parse($txt, '7mode'); }
    $res['hw_hits'] = hw_scan($allLines);
    $res['fw'] = fw_parse($txt); // SP·디스크·어댑터 펌웨어
    $res['disk_nodes'] = disk_layout_nodes($txt); $res['disk_layout'] = disk_layout_combine($res['disk_nodes']); $res['inv'] = parts_inventory($txt); $res['pv'] = PARSE_V;
    $res['disk_models_at'] = disk_model_map($txt); $res['serial_nodes'] = log_serial_nodes($txt);
    // 컨트롤러 하나만 담긴 로그(7-Mode 처럼 컨트롤러마다 따로 받은 로그): 디스크 구성 줄에 sysconfig 의 노드 이름을 붙여 두 로그를 합칠 때 컨트롤러별로 나뉘게 함
    if (count($res['serial_nodes']) === 1 && count((array)$res['disk_nodes']) === 1 && (string)($res['disk_nodes'][0]['node'] ?? '') === '') {
        $res['disk_nodes'][0]['node'] = (string)array_keys($res['serial_nodes'])[0]; $res['disk_layout'] = disk_layout_combine($res['disk_nodes']); }
    if (strpos($txt, 'X-Netapp-asup-') !== false) asup_apply($res, $txt);
    foreach ($res['volumes'] as &$v) if (($v['inode_pct'] ?? null) === null && isset($inode[$v['name']])) $v['inode_pct'] = $inode[$v['name']]; // df -i 의 inode 사용률을 볼륨 표(vol show 머리줄 표)에도 (2026-12-11 inode 현황)
    unset($v);
    $res['lv'] = lv_parse($txt); // 고객 양식 칸·표에 넣을 로그 값 (네트워크 구성·FC·사양·LUN 등)
    $res['log_time'] = log_time_detect($txt); // 수집 일시 (파일 안 PuTTY 헤더·date 출력·AutoSupport 생성 시각)
    return $res;
}
/* 로그 내용에서 수집 일시 찾기. 순서: ① PuTTY 로그 헤더 ② date 명령 출력(7-Mode date, cDOT date / cluster date show / system date show)
   ③ AutoSupport 생성 시각(X-Netapp-asup-generated-on). version 출력의 빌드 날짜 같은 다른 날짜는 쓰지 않습니다.
   PC·장비가 적은 시각을 그대로 기록합니다 (시간대 변환을 하지 않아 날짜가 하루 밀리지 않음). 못 찾으면 null (추정하지 않음) */
function log_time_detect($txt) {
    $mk = function ($y, $mo, $d, $h, $i, $s) {
        $y = (int)$y; $mo = (int)$mo; $d = (int)$d; $h = (int)$h; $i = (int)$i; $s = (int)$s;
        if ($y < 2000 || $y > 2100 || !checkdate($mo, $d, $y) || $h > 23 || $i > 59 || $s > 59) return null;
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $i, $s);
    };
    $mon = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    // 날짜 문구 하나를 읽음: "Tue Nov  3 10:00:12 KST 2026" / "11/3/2026 10:00:12 +09:00" / "2026-11-03 10:00:12"
    $one = function ($l) use ($mk, $mon) {
        if (preg_match('/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\w*,?\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\w*\s+(\d{1,2}),?\s+(\d{1,2}):(\d{2}):(\d{2})(?:\s+[A-Z][A-Za-z0-9+:\-]{1,9})?\s+(\d{4})\b/i', $l, $m))
            return $mk($m[6], $mon[strtolower(substr($m[1], 0, 3))], $m[2], $m[3], $m[4], $m[5]);
        if (preg_match('/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\w*,?\s+(\d{1,2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\w*\s+(\d{4})\s+(\d{1,2}):(\d{2}):(\d{2})/i', $l, $m))
            return $mk($m[3], $mon[strtolower(substr($m[2], 0, 3))], $m[1], $m[4], $m[5], $m[6]);
        if (preg_match('/\b(\d{1,2})\/(\d{1,2})\/(\d{4})\s+(\d{1,2}):(\d{2}):(\d{2})/', $l, $m)) return $mk($m[3], $m[1], $m[2], $m[4], $m[5], $m[6]);
        if (preg_match('/\b(\d{4})[-.\/](\d{2})[-.\/](\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $l, $m)) return $mk($m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
        return null;
    };
    // ① PuTTY: "=~=~=~=~=~=~=~=~=~=~=~= PuTTY log 2026.11.03 10:00:12 =~=~=~=~=~=~=~=~=~=~=~=" (여러 번 이어 붙인 로그는 마지막 것)
    if (preg_match_all('/PuTTY log (\d{4})\.(\d{2})\.(\d{2}) (\d{2}):(\d{2}):(\d{2})/', $txt, $m, PREG_SET_ORDER)) {
        $x = end($m); $at = $mk($x[1], $x[2], $x[3], $x[4], $x[5], $x[6]); if ($at) return ['at' => $at, 'src' => 'putty'];
    }
    // ② date 명령: 프롬프트 줄 바로 아래 (다음 프롬프트 전까지) 에서 날짜를 찾음
    $lines = preg_split('/\r?\n/', $txt); $n = count($lines);
    $prompt = '/^\s*(?:[\w.\-]+::\*?>|[\w.\-]+\*?>)\s*(.*)$/';
    for ($i = 0; $i < $n; $i++) {
        if (!preg_match($prompt, $lines[$i], $pm)) continue;
        if (!preg_match('/^(?:run\s+(?:-node\s+)?\S+\s+)?(?:date|cluster\s+date\s+show|system\s+date\s+show|system\s+node\s+date\s+show)\b/i', trim($pm[1]))) continue;
        for ($j = $i + 1; $j < min($n, $i + 12); $j++) {
            if (preg_match($prompt, $lines[$j])) break;
            $at = $one($lines[$j]); if ($at) return ['at' => $at, 'src' => 'date'];
        }
    }
    // ③ AutoSupport 생성 시각
    if (preg_match('/^X-Netapp-asup-generated-on:\s*(.+)$/mi', $txt, $m) && ($at = $one($m[1]))) return ['at' => $at, 'src' => 'asup'];
    return null;
}
/* AutoSupport 묶음(브라우저에서 body.7z 를 풀어 만든 텍스트): 헤더의 장비 정보를 우선 사용 */
function asup_header($txt) {
    $h = []; if (preg_match_all('/^X-Netapp-asup-([\w-]+):\s*(.*)$/mi', $txt, $m, PREG_SET_ORDER)) foreach ($m as $x) $h[strtolower($x[1])] = trim($x[2]);
    return $h;
}
function asup_apply(&$res, $txt) {
    $h = asup_header($txt); if (!$h) return;
    $sys = (array)$res['system'];
    if (!empty($h['serial-num'])) $sys['serial'] = $h['serial-num']; // HA 상대 시리얼이 섞이지 않게 이 장비 시리얼만
    if (!empty($h['hostname'])) $sys['hostname'] = $h['hostname'];
    if (!empty($h['model-name'])) $sys['model'] = $h['model-name'];
    if (!empty($h['os-version']) && preg_match('/^\s*(?:NetApp|Data\s+ONTAP)\s+Release\s+([0-9][\w.]*)(\s+7-Mode)?/i', $h['os-version'], $v)) $sys['os_version'] = $v[1] . (!empty($v[2]) ? ' 7-Mode' : '');
    $res['system'] = $sys;
    if (isset($h['clustered'])) $res['os_mode'] = strtolower($h['clustered']) === 'true' ? 'cdot' : '7mode';
    $res['autosupport'] = true;
    $res['asup'] = ['hostname' => $h['hostname'] ?? '', 'serial' => $h['serial-num'] ?? '', 'model' => $h['model-name'] ?? '', 'os' => $h['os-version'] ?? '', 'generated' => $h['generated-on'] ?? '',
        'subject' => $h['subject'] ?? '', 'cluster' => $h['cluster-name'] ?? '', 'partner' => $h['partner-hostname'] ?? '', 'type' => $h['payload-type'] ?? ''];
}
/* 육안 점검과 연결되는 하드웨어 이상 문구 찾기 (PSU·팬·배터리·SFP·케이블·캐시·컨트롤러) */
const HW_PATTERNS = [
    'psu' => '/\b(psu|power supply|power_supply|pwr)\b.*\b(fail|fault|degrad|missing|bad|critical|not present|off\b)/i',
    'fan' => '/\bfan\w*\b.*\b(fail|fault|degrad|stopped|critical|bad|slow|not present)/i',
    'battery' => '/\b(battery|bbu|nvram\.battery|nvmem\.battery)\b.*\b(fail|fault|low|degrad|expir|critical|bad|discharg)/i',
    'sfp' => '/\b(sfp|qsfp|transceiver|gbic)\b.*\b(fail|fault|unsupported|error|missing|bad|not qualified)/i',
    'cable' => '/\b(cable|cabling|single[- ]path|mpha|multipath|link down|lost connectivity)\b.*\b(fail|fault|degrad|miss|error|down|lost)|\b(single[- ]path)\b/i',
    'cache' => '/\b(flash ?cache|fcache|\becc\b|dimm|memory)\b.*\b(fail|fault|error|degrad|offline)/i',
    'controller' => '/\b(controller|motherboard|nvram|service processor|bmc|iom\d*|io module)\b.*\b(fail|fault|offline|degrad|critical)/i',
];
function hw_scan($lines) {
    $out = [];
    foreach ($lines as $l) {
        if (strlen($l) > 400 || preg_match('/^\s*(options|[\w.]+\s+(on|off)\s*$)/i', $l)) continue;
        foreach (HW_PATTERNS as $k => $re) if ((!isset($out[$k]) || count($out[$k]) < 2) && preg_match($re, $l) && !preg_match('/\b(ok|normal|no fault|none|0 errors?)\b\s*$/i', $l)) $out[$k][] = mb_substr(trim($l), 0, 160);
    }
    return $out;
}
function parse_file($name, $data) { $p = parse_text(extract_text($name, $data)); $p['file'] = $name; return $p; }

/* 같은 장비의 여러 로그 파일을 하나로 합칩니다 (뒤에 온 값이 우선) */
/* 노드별 디스크 구성 목록. 'node run -node * vol status -r' 처럼 'Node: 이름' 머리줄로 노드가 나뉘어 있으면 노드마다 따로 셈 */
function disk_layout_nodes($txt) {
    $chunks = []; $cur = null;
    foreach (preg_split('/\r\n|\n|\r/', $txt) as $l) {
        if (preg_match('/^Node:\s*(\S+)\s*$/', $l, $m)) { $cur = $m[1]; $chunks[$cur] = $chunks[$cur] ?? ''; continue; }
        if (preg_match('/::\*?>|^\s*[\w.\-]+\*?>\s/', $l)) $cur = null;
        if ($cur !== null) $chunks[$cur] .= $l . "\n";
    }
    $Ls = [];
    foreach ($chunks as $n => $c) { $L = disk_layout_one($c); if ($L && $L['source'] === 'raid') $Ls[$n] = ['node' => $n] + $L; }
    if ($Ls) {
        $names = array_keys($Ls);
        foreach ($Ls as $n => &$L) { $o = array_values(array_diff($names, [$n])); $L['partner_node'] = count($o) === 1 ? $o[0] : ''; } unset($L);
        return array_values($Ls);
    }
    $L = disk_layout_one($txt); return $L ? [$L] : [];
}
/* 노드별 디스크 구성을 한 장비(HA 쌍) 표로: 노드마다 한 줄. 상대 노드 로그가 없으면 그 노드 줄은 디스크 수만 (구분은 그 노드 로그 필요) */
function disk_layout_combine($Ls) {
    $Ls = array_values(array_filter($Ls)); if (!$Ls) return null;
    $rows = []; $known = []; $sum = ['total' => 0, 'os' => 0, 'data' => 0, 'spare' => 0, 'broken' => 0]; $osNull = false;
    $out = ['source' => $Ls[0]['source'], 'adp' => '', 'types' => [], 'aggrs' => [], 'os_aggrs' => [], 'aggr_info' => [], 'unassigned' => 0, 'partner' => 0];
    foreach ($Ls as $L) {
        $known[strtolower($L['node'] ?? '')] = 1;
        $rows[] = ['node' => $L['node'] ?? '', 'total' => $L['total'], 'os' => $L['os'], 'data' => $L['data'], 'spare' => $L['spare'], 'broken' => $L['broken'], 'adp' => $L['adp'] ?? '', 'dk' => $L['dk'] ?? null, 'dt' => $L['dt'] ?? null, 'pt' => $L['pt'] ?? null, 'wc' => $L['wc'] ?? null];
        foreach (['total', 'data', 'spare', 'broken'] as $k) $sum[$k] += (int)$L[$k];
        if ($L['os'] === null) $osNull = true; else $sum['os'] += $L['os'];
        if (!empty($L['adp'])) $out['adp'] = $L['adp'] === 'rdd' || $out['adp'] === 'rdd' ? 'rdd' : 'rd';
        $out['types'] = array_values(array_unique(array_merge($out['types'], (array)($L['types'] ?? []))));
        foreach ((array)$L['aggrs'] as $a => $n) $out['aggrs'][$a] = $n;
        foreach ((array)($L['aggr_info'] ?? []) as $a => $x) $out['aggr_info'][$a] = $x + ['node' => $L['node'] ?? ''];
        $out['os_aggrs'] = array_merge($out['os_aggrs'], (array)($L['os_aggrs'] ?? []));
        $out['unassigned'] += (int)($L['unassigned'] ?? 0);
    }
    $seen = [];
    foreach ($Ls as $L) {
        $pn = (string)($L['partner_node'] ?? ''); $k = strtolower($pn);
        if (empty($L['partner']) || ($pn !== '' && isset($known[$k])) || isset($seen[$k])) continue;
        if ($pn === '' && count($Ls) >= 2) continue; // 두 컨트롤러 로그가 다 있으면 상대 노드 줄을 따로 만들지 않음
        $seen[$k] = 1; $out['partner'] += (int)$L['partner'];
        $rows[] = ['node' => $pn, 'total' => (int)$L['partner'], 'os' => null, 'data' => null, 'spare' => null, 'broken' => null, 'adp' => '', 'missing' => true];
    }
    return $out + ['rows' => $rows, 'node' => count($Ls) === 1 ? ($Ls[0]['node'] ?? '') : '', 'total' => $sum['total'], 'os' => $osNull ? null : $sum['os'], 'data' => $sum['data'], 'spare' => $sum['spare'], 'broken' => $sum['broken']];
}
function merge_parsed($list) {
    $out = empty_parsed(); $sys = []; $ha = []; $acc = []; $aggr = []; $vols = []; $failed = []; $top = []; $grp = []; $files = []; $layouts = [];
    foreach ($list as $p) {
        foreach ((array)($p['system'] ?? []) as $k => $v) if ($v) $sys[$k] = $v;
        // 시리얼·OS 버전은 덮어쓰지 않고 모음 (컨트롤러마다 따로 받은 로그·AutoSupport 두 개를 한 장비에 쓰는 경우 C#1·C#2 둘 다)
        foreach (['serial', 'os_version'] as $k) foreach (explode(' / ', (string)(((array)($p['system'] ?? []))[$k] ?? '')) as $v) if (trim($v) !== '') $acc[$k][trim($v)] = 1;
        foreach ($p['aggregates'] ?? [] as $a) $aggr[($a['node'] ?? '') . '|' . $a['name']] = $a;
        foreach ($p['volumes'] ?? [] as $v) $vols[($v['node'] ?? '') . '|' . $v['name']] = $v;
        foreach ($p['disks']['failed'] ?? [] as $d) $failed[$d['disk']] = $d;
        $out['disks']['spare'] = max($out['disks']['spare'], (int)($p['disks']['spare'] ?? 0));
        foreach ((array)($p['ha'] ?? []) as $k => $v) $ha[$k] = $v;
        foreach ($p['ports_down'] ?? [] as $x) if (!in_array($x, $out['ports_down'], true)) $out['ports_down'][] = $x;
        foreach (['emergency', 'alert', 'error', 'panic'] as $k) $out['events'][$k] += (int)($p['events'][$k] ?? 0);
        foreach ($p['events']['top'] ?? [] as $e) $top[] = $e;
        foreach ($p['events']['groups'] ?? [] as $g) $grp[] = $g;
        if (array_key_exists('autosupport', $p) && $p['autosupport'] !== null) $out['autosupport'] = $p['autosupport'];
        $out['lines'] += (int)($p['lines'] ?? 0);
        if (!empty($p['file'])) $files[] = $p['file'];
        if (!empty($p['repair'])) $out['repair'][] = ['file' => (string)($p['file'] ?? ''), 'notes' => $p['repair']]; // 로그 보정 기록 (파일별)
        foreach ((array)($p['cdot'] ?? []) as $k => $v) $out['cdot'][$k] = $v;
        foreach ((array)($p['hw_hits'] ?? []) as $k => $v) $out['hw_hits'][$k] = array_slice(array_merge($out['hw_hits'][$k] ?? [], $v), 0, 3);
        if (!empty($p['os_mode'])) $out['os_mode'] = $p['os_mode'];
        if (!empty($p['util'])) $out['util'] = util_merge($out['util'] ?? null, $p['util']);
        if (!empty($p['asup'])) $out['asup'] = $p['asup'];
        if (!empty($p['fw'])) $out['fw'] = fw_merge($out['fw'] ?? null, (array)$p['fw']);
        if (!empty($p['lv'])) $out['lv'] = lv_merge($out['lv'] ?? null, (array)$p['lv']);
        if (!empty($p['access'])) $out['access'] = array_merge($out['access'] ?? [], array_filter($p['access']));
        // 디스크 구성: 노드마다 디스크를 가장 많이 센 로그 하나 (같은 디스크를 두 번 세지 않게), 노드끼리는 줄을 나눠 합침
        foreach ((array)($p['disk_nodes'] ?? []) as $L) { $nk = strtolower((string)($L['node'] ?? '')) ?: '#'; if ((int)$L['total'] >= (int)($layouts[$nk]['total'] ?? -1)) $layouts[$nk] = $L; }
        foreach (['disk_models_at', 'serial_nodes'] as $k) foreach ((array)($p[$k] ?? []) as $a => $v) $out[$k][$a] = $out[$k][$a] ?? $v;
        if (!empty($p['inv'])) { $out['inv']['adapters'] = array_values(array_merge($out['inv']['adapters'] ?? [], (array)($p['inv']['adapters'] ?? [])));
            foreach ((array)($p['inv']['shelves'] ?? []) as $k => $v) $out['inv']['shelves'][$k] = $v; }
    }
    $out['disk_nodes'] = array_values($layouts); $out['disk_layout'] = disk_layout_combine($out['disk_nodes']);
    // 용량 명령(df -A, storage aggregate show 등)이 로그에 없으면 RAID 구성표의 aggr 이름·상태·디스크 수만 (용량 칸은 빈칸)
    if (!$aggr && !empty($out['disk_layout']['aggr_info'])) foreach ($out['disk_layout']['aggr_info'] as $n => $x)
        $aggr['raid|' . $n] = ['node' => $x['node'] ?? '', 'name' => $n, 'total_gb' => null, 'used_gb' => null, 'avail_gb' => null, 'pct' => null, 'state' => trim(($x['state'] ?? '') . ($x['raid'] ? ', ' . $x['raid'] : '')) . ' · 디스크 ' . ($x['disks'] ?? 0) . '개', 'from_raid' => true];
    if (!empty($out['inv']['adapters'])) { $u = []; foreach ($out['inv']['adapters'] as $a) $u[$a['slot'] . '|' . $a['desc']] = $a; $out['inv']['adapters'] = array_values($u); }
    $aggr = array_values($aggr); usort($aggr, function ($a, $b) { return [$b['pct'], $a['name']] <=> [$a['pct'], $b['name']]; });
    $vols = array_values($vols); usort($vols, function ($a, $b) { return $b['pct'] <=> $a['pct']; });
    usort($top, function ($a, $b) { return $b['count'] <=> $a['count']; });
    foreach ($acc as $k => $v) $sys[$k] = implode(' / ', array_slice(array_keys($v), 0, 2));
    $out['system'] = $sys ?: new stdClass(); $out['ha'] = $ha ?: new stdClass();
    $out['aggregates'] = $aggr; $out['volumes'] = $vols; $out['disks']['failed'] = array_values($failed);
    $out['events']['top'] = array_slice($top, 0, 12); $out['events']['groups'] = ev_groups_merge($grp); $out['files'] = $files;
    return $out;
}

/* ── 시스템 로그 이벤트: 이름별 실제 내용 (사용자 지시 2026-12-15 "에러 내용을 조금 설명이 있어야 구분 가능") ──
   로그에 적힌 값만 모읍니다: 시각(로그에 연도가 없으면 연도 없이), 노드, 메시지 원문. 없으면 빈칸 */
function ev_time($line) {
    if (preg_match('~\b(\d{1,2})/(\d{1,2})/(\d{4})\s+(\d{1,2}):(\d{2}):(\d{2})~', $line, $m)) return sprintf('%04d-%02d-%02d %02d:%s:%s', $m[3], $m[1], $m[2], $m[4], $m[5], $m[6]);
    if (preg_match('/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+(\d{1,2})\s+(\d{2}):(\d{2}):(\d{2})(?:\s+[A-Z]{2,5})?(?:\s+(\d{4}))?/', $line, $m)) {
        $mo = array_search($m[1], ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'], true);
        return (!empty($m[6]) ? $m[6] . '-' : '') . sprintf('%02d-%02d %s:%s:%s', $mo, $m[2], $m[3], $m[4], $m[5]);
    }
    if (preg_match('/\b(\d{4})[-.](\d{2})[-.](\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $line, $m)) return "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]";
    return '';
}
function ev_note(&$evi, $k, $line, $node, $msg) {
    $t = ev_time($line); $i = $evi[$k] ?? ['first' => '', 'last' => '', 'nodes' => [], 'msg' => ''];
    if ($t !== '') { if ($i['first'] === '' || strcmp($t, $i['first']) < 0) $i['first'] = $t; if (strcmp($t, $i['last']) > 0) $i['last'] = $t; }
    $node = trim((string)$node); if ($node !== '' && count($i['nodes']) < 4 && !in_array($node, $i['nodes'], true)) $i['nodes'][] = $node;
    $msg = trim(preg_replace('/\s+/', ' ', (string)$msg)); if ($i['msg'] === '' && $msg !== '') $i['msg'] = mb_substr($msg, 0, 200);
    $evi[$k] = $i;
}
/* 이름별 묶음: 많은 순서, EMERGENCY·ALERT 는 건수가 적어도 앞에 (최대 60종) */
function ev_groups($ev, $evi) {
    $o = []; foreach ($ev as $k => $c) { [$s, $e] = explode('|', $k, 2); $o[] = ['severity' => $s, 'event' => $e, 'count' => $c] + ($evi[$k] ?? ['first' => '', 'last' => '', 'nodes' => [], 'msg' => '']); }
    usort($o, function ($a, $b) { return [$a['severity'] === 'error', $b['count'], $a['event']] <=> [$b['severity'] === 'error', $a['count'], $b['event']]; });
    return array_slice($o, 0, 60);
}
function ev_groups_merge($list) {
    $ev = []; $evi = [];
    foreach ($list as $g) {
        $k = ($g['severity'] ?? '') . '|' . ($g['event'] ?? ''); $ev[$k] = ($ev[$k] ?? 0) + (int)($g['count'] ?? 0);
        $i = $evi[$k] ?? ['first' => '', 'last' => '', 'nodes' => [], 'msg' => ''];
        foreach (['first' => -1, 'last' => 1] as $f => $dir) { $v = (string)($g[$f] ?? ''); if ($v !== '' && ($i[$f] === '' || strcmp($v, $i[$f]) * $dir > 0)) $i[$f] = $v; }
        foreach ((array)($g['nodes'] ?? []) as $n) if (count($i['nodes']) < 4 && !in_array($n, $i['nodes'], true)) $i['nodes'][] = $n;
        if ($i['msg'] === '' && !empty($g['msg'])) $i['msg'] = $g['msg'];
        $evi[$k] = $i;
    }
    return ev_groups($ev, $evi);
}

