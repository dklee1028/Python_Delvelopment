<?php
/* NetApp 부품 기준 자료 (Hardware Universe 엑셀에서 옮긴 디스크·어댑터·셸프) — DB 의 mrs_part_* 표.
   기준 파일 parts_seed.json 이 바뀌면(버전이 다르면) 처음 쓸 때 표를 새 자료로 바꿉니다.
   조회 원칙: 로그에 나온 값과 기준 자료에 있는 값만 보여 줍니다. 맞는 자료가 없으면 빈칸('부품 DB에 없음'). */

function parts_seed_path() { return __DIR__ . '/parts_seed.json'; }
function parts_ready() {
    static $done = false; if ($done) return true;
    if (!has_table('mrs_part_disk')) return false;
    $f = parts_seed_path(); if (!is_file($f)) return $done = true;
    $raw = file_get_contents($f); if (!preg_match('/"version"\s*:\s*"([0-9a-f]+)"/', substr($raw, 0, 200), $m)) return $done = true;
    if (db()->inTransaction()) return true; // 다른 작업(보고서 저장 등) 도중에는 넣지 않고 다음 요청 때
    if (get_setting('parts_seed_v', '') !== $m[1] || !val("SELECT COUNT(*) FROM mrs_part_disk")) {
        try { parts_sync(json_decode($raw, true) ?: []); }
        catch (Throwable $e) { error_log('MRS 부품 기준 자료 넣기 실패: ' . $e->getMessage()); set_setting('parts_seed_error', mb_substr($e->getMessage(), 0, 300)); } // 부품 자료가 없어도 나머지 기능은 그대로
    }
    return $done = true;
}
/* 기준 자료를 표에 넣기 (전부 지우고 새로). 한 트랜잭션 */
function parts_sync($seed) {
    if (empty($seed['version'])) return;
    $pdo = db(); $own = !$pdo->inTransaction(); if ($own) $pdo->beginTransaction(); // 이미 다른 작업의 트랜잭션 안이면 그 안에서
    try {
        foreach (['mrs_part_disk', 'mrs_part_disk_model', 'mrs_part_adapter', 'mrs_part_shelf'] as $t) $pdo->exec("DELETE FROM $t");
        // 칸 길이는 표 정의(lib.php)와 같게 잘라 넣음 — MariaDB 엄격 모드는 긴 값을 넣으면 오류(Data too long)로 멈춤
        $W = ['pn' => 100, 'type' => 60, 'capacity' => 40, 'physical' => 40, 'right_sized' => 40, 'encrypted' => 20, 'rpm' => 20, 'checksum' => 20, 'iface' => 40, 'eoa' => 20, 'eos' => 20,
            'standards' => 100, 'model' => 60, 'prefix' => 30, 'firmware' => 300, 'vendor_eos' => 40, 'family' => 40, 'mfg_pn' => 40, 'descr' => 200, 'category' => 200, 'bus' => 40,
            'plug' => 40, 'optical' => 10, 'protocols' => 300];
        $put = function ($t, $cols, $rows) use ($pdo, $W) {
            $st = $pdo->prepare("INSERT INTO $t (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
            foreach ($rows as $r) if (mb_strlen((string)($r['pn'] ?? $r['model'] ?? '')) <= 60 && mb_strlen((string)($r['mfg_pn'] ?? '')) <= 40) $st->execute( // 원본 엑셀의 각주·안내 문장 줄은 부품이 아니므로 뺌
                array_map(function ($c) use ($r, $W) { return mb_substr((string)($r[$c] ?? ''), 0, $W[$c] ?? 15000); }, $cols));
        };
        $put('mrs_part_disk', ['pn', 'type', 'capacity', 'physical', 'right_sized', 'encrypted', 'rpm', 'checksum', 'iface', 'eoa', 'eos', 'standards', 'platforms', 'shelves'], $seed['disks'] ?? []);
        $put('mrs_part_disk_model', ['model', 'prefix', 'pn', 'firmware', 'vendor_eos'], $seed['disk_models'] ?? []);
        $put('mrs_part_adapter', ['pn', 'family', 'mfg_pn', 'descr', 'category', 'bus', 'plug', 'optical', 'protocols', 'min_os', 'eoa', 'eos'], $seed['adapters'] ?? []);
        $put('mrs_part_shelf', ['model', 'specs'], array_map(function ($s) { return ['model' => $s['model'], 'specs' => je($s['specs'])]; }, $seed['shelves'] ?? []));
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    set_setting('parts_seed_v', $seed['version']); set_setting('parts_seed_at', now()); set_setting('parts_seed_error', '');
}

/* 디스크 모델 (로그의 disk show / sysconfig -a 'Model', 예: X336_TTCRE04TA07)
   1) 기준 자료의 'Sysconfig strings' 와 글자 그대로 같은 모델 → 그 파트넘버와 펌웨어 목록
   2) 없으면 첫 '_' 앞(X336)이 같은 모델들의 파트넘버 */
function parts_disk($model) {
    $model = trim((string)$model); $pre = strpos($model, '_') !== false ? substr($model, 0, strpos($model, '_')) : '';
    $o = ['model' => $model, 'prefix' => $pre, 'match' => '', 'pn' => '', 'db_firmware' => '', 'vendor_eos' => '', 'spec' => []];
    if ($model === '' || !parts_ready()) return $o;
    $rows = all("SELECT pn, firmware, vendor_eos FROM mrs_part_disk_model WHERE model=?", [$model]);
    if ($rows) $o['match'] = 'exact';
    elseif ($pre !== '' && ($rows = all("SELECT DISTINCT pn, '' firmware, '' vendor_eos FROM mrs_part_disk_model WHERE prefix=?", [$pre]))) $o['match'] = 'prefix';
    if (!$rows) return $o;
    $pns = array_values(array_unique(array_column($rows, 'pn'))); sort($pns);
    $o['pn'] = implode(', ', $pns);
    if ($o['match'] === 'exact') { $o['db_firmware'] = implode(' / ', array_unique(array_filter(array_column($rows, 'firmware')))); $o['vendor_eos'] = implode(' / ', array_unique(array_filter(array_column($rows, 'vendor_eos')))); }
    $in = implode(',', array_fill(0, count($pns), '?'));
    $specs = all("SELECT * FROM mrs_part_disk WHERE pn IN ($in)", $pns);
    // 파트넘버가 여럿이면 값이 같은 칸만 하나로, 다르면 ' / ' 로 모두 (지어내지 않음)
    foreach (['type', 'capacity', 'physical', 'right_sized', 'rpm', 'iface', 'encrypted', 'checksum', 'eoa', 'eos'] as $k) {
        $v = array_values(array_unique(array_filter(array_map(function ($r) use ($k) { return trim((string)$r[$k]); }, $specs), 'strlen')));
        $o['spec'][$k] = implode(' / ', $v);
    }
    return $o;
}
/* 어댑터: 로그의 Part number(예: 111-02396+B0 → 111-02396) 또는 Model Name(예: X9170A) */
function parts_adapter($mfg, $mk) {
    if (!parts_ready()) return null;
    $mfg = preg_replace('/\+.*$/', '', trim((string)$mfg)); $mk = trim((string)$mk); $rows = [];
    if ($mfg !== '') $rows = all("SELECT * FROM mrs_part_adapter WHERE mfg_pn=?", [$mfg]);
    if (!$rows && $mk !== '') $rows = all("SELECT * FROM mrs_part_adapter WHERE pn=? OR pn=?", [$mk, $mk . '-R6']);
    if (!$rows) return null;
    $f = function ($k) use ($rows) { return implode(' / ', array_values(array_unique(array_filter(array_map(function ($r) use ($k) { return trim((string)$r[$k]); }, $rows), 'strlen')))); };
    return ['pn' => $f('pn'), 'mfg_pn' => $f('mfg_pn'), 'descr' => $f('descr'), 'category' => $f('category'), 'bus' => $f('bus'), 'plug' => $f('plug'), 'protocols' => $f('protocols'), 'eoa' => $f('eoa'), 'eos' => $f('eos')];
}
/* 셸프: 로그의 셸프 모델(예: DS224-12). 사양표 이름과 같으면 그대로, 'DSxxx-12'(IOM12)는 사양표의 'DSxxxC' 로 찾고 그 사실을 함께 적음 */
function parts_shelf($model) {
    if (!parts_ready() || ($model = trim((string)$model)) === '') return null;
    $r = one("SELECT model, specs FROM mrs_part_shelf WHERE model=?", [$model]); $via = '';
    if (!$r && preg_match('/^(DS\d{3})-12$/i', $model, $m)) { $r = one("SELECT model, specs FROM mrs_part_shelf WHERE model=?", [strtoupper($m[1]) . 'C']); $via = $r ? $r['model'] : ''; }
    if (!$r) return null;
    $sp = []; foreach ((array)jd($r['specs'], []) as $x) $sp[$x[1]] = $x[2];
    return ['model' => $r['model'], 'via' => $via, 'drive_count' => $sp['Drive Count'] ?? '', 'rack_units' => $sp['Rack Units'] ?? '', 'eoa' => $sp['EOA'] ?? '', 'eos' => $sp['EOS'] ?? '', 'specs' => $sp];
}
/* 분석 결과에 붙일 부품 정보: 로그에 나온 디스크 모델만 (셸프·어댑터는 보고서에 넣지 않고 '부품 조회'에서 찾아봄) */
function parts_enrich($p) {
    $o = ['disks' => [], 'db' => parts_ready() && has_table('mrs_part_disk') ? (int)val("SELECT COUNT(*) FROM mrs_part_disk") > 0 : false];
    foreach ((array)($p['fw']['disks'] ?? []) as $model => $fws) $o['disks'][] = parts_disk($model);
    return $o;
}
/* 진단(장애·이상)마다 관련 부품을 내부 부품 DB 에서 조회해 findings[].parts 로 붙임 → AI 진단·규칙 초안이 [조치 방법]에 씀.
   로그에 나온 장치만 조회하고, 로그에 없는 것은 짐작하지 않음 (예: 고장 디스크 줄에 모델이 없으면 '이 장비의 디스크 모델'로 밝혀 적음) */
function parts_for_findings($f, $p, $disks) {
    if (!parts_ready()) return $f;
    // 디스크: 파트넘버별로 묶어 한 줄 (로그의 모델 이름들을 함께)
    $g = []; foreach ((array)$disks as $d) if ($d['match'] !== '') { $sp = (array)$d['spec'];
        $k = "P/N {$d['pn']}" . (($x = implode(', ', array_filter([$sp['type'] ?? '', $sp['capacity'] ?? '', ($sp['rpm'] ?? '') ? $sp['rpm'] . ' RPM' : '', $sp['iface'] ?? '']))) ? " ($x)" : '');
        $g[$k][] = $d['model']; }
    $dl = []; foreach ($g as $k => $ms) $dl[] = "디스크 $k – 로그 모델 " . implode(', ', array_slice($ms, 0, 4)) . (count($ms) > 4 ? ' 외 ' . (count($ms) - 4) . '개' : '');
    $sl = null;
    $shelves = function () use ($p) { $o = []; $c = array_count_values((array)($p['inv']['shelves'] ?? []));
        foreach ($c as $m => $n) { $x = parts_shelf($m); $o[] = "셸프 $m {$n}대" . ($x ? " → 사양 {$x['model']}" . ($x['via'] ? ' (IOM12 = C 모델 사양표)' : '') . ($x['eos'] ? ", EOS {$x['eos']}" : '') : ' (부품 DB에 없음)'); }
        return array_slice($o, 0, 6); };
    // 어댑터: 진단 내용에 나온 포트(예: e3a, 3a, 9c)의 슬롯 번호와 같은 슬롯의 카드만. 0번(온보드)·포트가 안 나오면 붙이지 않음
    $adapters = function ($text) use ($p) { $o = []; $slots = [];
        if (preg_match_all('/(?<![\w.])e?([1-9]\d?)([a-z])(?![\w.])/i', $text, $mm, PREG_SET_ORDER)) foreach ($mm as $m) $slots['slot ' . (int)$m[1]] = 1;
        if (!$slots) return [];
        foreach ((array)($p['inv']['adapters'] ?? []) as $a) { if (!isset($slots[$a['slot']])) continue; $x = parts_adapter($a['pn'] ?? '', $a['model'] ?? '');
            $o[$a['slot']] = "{$a['slot']} 카드 → " . ($x ? "P/N {$x['pn']}" . ($x['mfg_pn'] ? " ({$x['mfg_pn']})" : '') . ($x['descr'] ? ", {$x['descr']}" : '') : '부품 DB에 없음'); }
        return array_values($o); };
    foreach ($f as &$x) {
        if (($x['severity'] ?? '') === 'info') continue;
        $t = ($x['category'] ?? '') . ' ' . ($x['title'] ?? '');
        if (preg_match('/펌웨어|firmware|OS 버전/iu', $t)) continue; // 펌웨어·OS 는 교체 부품이 아님
        $parts = []; $note = '';
        if (preg_match('/디스크|disk|broken|failed|spare/iu', $t) && $dl) {
            $parts = $dl;
            if (preg_match('/failed|broken|고장/iu', $t)) $note = '고장 디스크 자체의 모델은 로그 줄에 없어 이 장비에서 확인된 디스크 모델을 적었습니다. 교체 전 고장 디스크 모델을 확인하세요.';
        } elseif (preg_match('/셸프|쉘프|shelf|IOM|ACP|PSU|전원/iu', $t)) $parts = $sl ?? ($sl = $shelves());
        elseif (preg_match('/어댑터|adapter|HBA|SFP|FC|SAN|포트|port/iu', $t)) $parts = $adapters(($x['title'] ?? '') . ' ' . ($x['detail'] ?? ''));
        if ($parts) $x['parts'] = ['source' => '내부 부품 DB (NetApp Hardware Universe 기준)', 'items' => $parts] + ($note ? ['note' => $note] : []);
    }
    unset($x);
    return $f;
}
/* 디스크 구성 한 줄 (보고서 장비 표의 'Disk' 칸). 로그에서 센 값만 */
function disk_layout_text($L) {
    if (!$L || empty($L['total'])) return '';
    $one = function ($r) { $b = []; if ($r['os'] !== null && $r['os']) $b[] = "OS {$r['os']}"; $b[] = "데이터 {$r['data']}"; $b[] = "Hot Spare {$r['spare']}"; if (!empty($r['broken'])) $b[] = "고장 {$r['broken']}"; return "{$r['total']}개 (" . implode(' · ', $b) . ')'; };
    $rows = $L['rows'] ?? [$L + ['node' => $L['node'] ?? '']];
    $out = [];
    foreach ($rows as $r) $out[] = (count($rows) > 1 ? ($r['node'] !== '' ? $r['node'] : (!empty($r['missing']) ? 'HA 상대 노드' : '이 노드')) . ' ' : '전체 ') . (!empty($r['missing']) ? "{$r['total']}개 (파트너 디스크, 구분은 이 노드 로그 필요)" : $one($r));
    return implode(' / ', $out) . (!empty($L['adp']) ? ' · ADP' : '');
}
/* 장비 정보 표의 'Disk' 칸 재료: 노드마다(노드 이름 순, 로그가 없는 상대 노드는 뒤) 줄 묶음.
   한 줄 = 디스크 종류 하나: 'X336A-R6(4000GB) 107개 : 3(OS)+101(D)+3(H)'. 종류가 여럿이면 줄을 더함.
   종류는 디스크 자리(셸프.베이)의 모델 → 부품 DB 파트넘버·용량. 모델을 모르면 RAID 표의 종류·물리 크기로만 적음 */
function disk_cell_nodes($L, $map = []) {
    if (!$L || empty($L['total'])) return [];
    $rows = $L['rows'] ?? [$L];
    $own = array_values(array_filter($rows, function ($r) { return empty($r['missing']); }));
    usort($own, function ($a, $b) { return strnatcasecmp((string)($a['node'] ?? ''), (string)($b['node'] ?? '')); });
    $rows = array_merge($own, array_values(array_filter($rows, function ($r) { return !empty($r['missing']); })));
    $map = (array)$map; $lab = [];
    $label = function ($key, $dt) use ($map, &$lab) {
        $m = (string)($map[$key] ?? '');
        if ($m !== '') {
            if (!isset($lab[$m])) { $d = parts_disk($m); $cap = str_replace(' ', '', (string)($d['spec']['capacity'] ?? ''));
                $lab[$m] = $d['pn'] !== '' ? str_replace(', ', '/', $d['pn']) . ($cap !== '' ? "($cap)" : '') : $m; }
            return $lab[$m];
        }
        $t = explode('|', (string)($dt[$key] ?? ''));
        return trim(($t[0] ?? '') . (!empty($t[1]) ? '(' . round($t[1] / 1048576, 2) . 'TB)' : '')) ?: '디스크';
    };
    $out = [];
    foreach ($rows as $r) {
        if (!empty($r['missing'])) { $out[] = ['node' => $r['node'] ?? '', 'missing' => true, 'lines' => ["{$r['total']}개 : 구분은 파트너 노드 로그 필요"]]; continue; }
        $g = []; $tag = [];
        if (!empty($r['dk'])) {
            foreach (['o', 'd', 'h', 'b'] as $role) foreach ((array)$r['dk'][$role] as $key) { $x = $label($key, (array)($r['dt'] ?? [])); $g[$x] = $g[$x] ?? ['o' => 0, 'd' => 0, 'h' => 0, 'b' => 0]; $g[$x][$role]++; }
            // 파티션으로 나눈 디스크가 있는 종류 줄에 표시: ADP(루트·데이터 파티션) / 스토리지 풀(Flash Pool SSD 파티션, HA 두 노드가 나눠 씀)
            foreach (['p' => 'ADP', 'sp' => '스토리지 풀'] as $pk => $t) foreach ((array)($r['dk'][$pk] ?? []) as $key) $tag[$label($key, (array)($r['dt'] ?? []))][$t] = 1;
        } else $g['디스크'] = ['o' => (int)$r['os'], 'd' => (int)$r['data'], 'h' => (int)$r['spare'], 'b' => (int)$r['broken']];
        if (!empty($r['pt']) || !empty($r['wc'])) { $out[] = ['node' => $r['node'] ?? '', 'lines' => disk_part_lines($r, $label, $tag)]; continue; } // PARSE_V 13 이후: 파티션별·패리티 구분
        if (!empty($r['adp']) && !$tag) foreach (array_keys($g) as $x) $tag[$x]['ADP'] = 1; // 예전 분석 결과(파티션 자리 정보 없음)
        uasort($g, function ($a, $b) { return array_sum($b) <=> array_sum($a); });
        $ln = [];
        foreach ($g as $x => $c) {
            // OS 0개면 (OS) 항목은 아예 적지 않음 (예: 20개 : 18(D)+2(H))
            $p = []; if ($r['os'] !== null && $c['o']) $p[] = "{$c['o']}(OS)"; $p[] = "{$c['d']}(D)"; $p[] = "{$c['h']}(H)"; if ($c['b']) $p[] = "{$c['b']}(고장)";
            $ln[] = ($x === '디스크' ? '' : "$x ") . array_sum($c) . '개 : ' . implode('+', $p) . (!empty($tag[$x]) ? ' [' . implode('·', array_keys($tag[$x])) . ']' : '');
        }
        $out[] = ['node' => $r['node'] ?? '', 'lines' => $ln];
    }
    return $out;
}
/* 한 노드의 Disk 칸 줄 (2026-12-15 사용자 지시): 디스크 종류마다
   - 파티션 없는 종류: 'X336A-R6(4000GB) 107개 : 3(OS)+98(D)+3(P)+3(H)' — D·P·H 는 늘, OS·고장은 있을 때만
   - 파티션(ADP P1~P4·스토리지 풀) 있는 종류: 머리줄 'X357A(3.84TB) 24개 [ADP]' 다음에 파티션마다 한 줄 'P1⇥20(D)⇥2(P)⇥1(H)'
     (⇥ = 탭: PDF·PPT·엑셀이 세로줄을 맞춰 그림), 파티션 없는 같은 종류 디스크는 '비파티션' 줄.
   값은 로그 RAID 구성표의 역할 칸(data/parity/dparity/tparity/spare/failed)과 애그리거트 이름(aggr0·root = OS)에서만 */
const DISK_CAT = ['o' => 'OS', 'd' => 'D', 'p' => 'P', 'h' => 'H', 'b' => '고장'];
function disk_part_lines($r, $label, $tag) {
    $dt = (array)($r['dt'] ?? []); $g = [];
    $z = function () { return ['o' => 0, 'd' => 0, 'p' => 0, 'h' => 0, 'b' => 0]; };
    foreach ((array)($r['wc'] ?? []) as $key => $c) { $x = $label($key, $dt); $g[$x] = $g[$x] ?? ['n' => 0, 'w' => null, 'p' => []]; $g[$x]['n']++; $g[$x]['w'] = $g[$x]['w'] ?? $z(); $g[$x]['w'][$c]++; }
    foreach ((array)($r['pt'] ?? []) as $key => $ps) { $x = $label($key, $dt); $g[$x] = $g[$x] ?? ['n' => 0, 'w' => null, 'p' => []]; $g[$x]['n']++;
        foreach ((array)$ps as $n => $c) { $g[$x]['p'][$n] = $g[$x]['p'][$n] ?? $z(); $g[$x]['p'][$n][$c]++; } }
    uasort($g, function ($a, $b) { return $b['n'] <=> $a['n']; });
    $ln = [];
    foreach ($g as $x => $c) {
        $name = ($x === '디스크' ? '' : "$x ") . $c['n'] . '개';
        $tg = !empty($tag[$x]) ? ' [' . implode('·', array_keys($tag[$x])) . ']' : '';
        if (!$c['p']) { $w = $c['w']; $p = [];
            foreach (DISK_CAT as $k => $t) if (in_array($k, ['d', 'p', 'h'], true) || $w[$k]) $p[] = $w[$k] . "($t)";
            $ln[] = "$name : " . implode('+', $p) . $tg; continue; }
        ksort($c['p']); $rows = []; foreach ($c['p'] as $n => $v) $rows['P' . $n] = $v; if ($c['w']) $rows['비파티션'] = $c['w'];
        $cols = []; foreach (DISK_CAT as $k => $t) foreach ($rows as $v) if (in_array($k, ['d', 'p', 'h'], true) || $v[$k]) { $cols[$k] = $t; break; }
        $ln[] = $name . ($tg ?: ' [파티션]');
        foreach ($rows as $lab => $v) $ln[] = $lab . "\t" . implode("\t", array_map(function ($k, $t) use ($v) { return in_array($k, ['d', 'p', 'h'], true) || $v[$k] ? $v[$k] . "($t)" : ''; }, array_keys($cols), $cols));
    }
    return $ln;
}
/* 탭으로 나눈 줄(Disk 칸의 파티션 줄)의 칸 시작 위치. $w(글자) = 폭, $gap = 칸 사이. 반환 [두 번째 칸 시작, 세 번째 칸 시작, …] */
function tab_stops($lines, $w, $gap) {
    $mx = [];
    foreach ($lines as $l) { if (strpos((string)$l, "\t") === false) continue; $sg = explode("\t", (string)$l); array_pop($sg); foreach ($sg as $i => $t) $mx[$i] = max($mx[$i] ?? 0, $w($t)); }
    $o = []; $x = 0; foreach ($mx as $i => $v) { $x += $v + $gap; $o[] = $x; }
    return $o;
}
/* 탭 줄을 그렸을 때의 폭 */
function tab_width($l, $stops, $w) { $l = (string)$l; if (strpos($l, "\t") === false) return $w($l); $sg = explode("\t", $l); $n = count($sg) - 1; return ($stops[$n - 1] ?? 0) + $w($sg[$n]); }
/* 표의 한 열에서 탭 줄 모두 */
function tab_lines($rows, $col) { $o = []; foreach ($rows as $r) foreach (explode("\n", cell_v($r[$col] ?? '')) as $l) if (strpos($l, "\t") !== false) $o[] = $l; return $o; }
/* 장비 정보 표의 S/N·OS·Disk 칸을 컨트롤러마다 한 줄(표의 행)로: [['sn','os','disk','span'], …].
   디스크 종류가 여럿인 노드는 그만큼 줄을 더하고, 그 노드의 S/N·OS 칸은 그 줄들을 합친 한 칸(span). span 0 = 위 칸에 합쳐짐 */
function equip_cells($parsed, $serial, $os, $diskInfo) {
    $nodes = disk_cell_nodes($parsed['disk_layout'] ?? null, $parsed['disk_models_at'] ?? []);
    $sn = array_values(array_filter(array_map('trim', explode('/', (string)$serial)), 'strlen'));
    $ov = array_values(array_filter(array_map('trim', explode('/', (string)$os)), 'strlen'));
    $byNode = (array)($parsed['serial_nodes'] ?? []);
    if (!$nodes) {
        if (count($sn) < 2) return [['sn' => (string)$serial, 'os' => (string)$os, 'disk' => (string)$diskInfo, 'span' => 1]];
        $o = []; foreach ($sn as $i => $v) $o[] = ['sn' => 'C#' . ($i + 1) . ': ' . $v, 'os' => count($ov) === 1 ? $ov[0] : ($ov[$i] ?? ''), 'disk' => $i === 0 ? (string)$diskInfo : '', 'span' => 1];
        return $o;
    }
    $multi = count($nodes) > 1 || count($sn) > 1; $o = [];
    foreach ($nodes as $i => $n) {
        $s = $byNode[$n['node']] ?? ($sn[$i] ?? '');
        $ln = $n['lines'] ?: [''];
        foreach ($ln as $k => $d) $o[] = ['sn' => $k ? '' : ($multi ? 'C#' . ($i + 1) . ': ' : '') . $s, 'os' => $k ? '' : (count($ov) > 1 ? ($ov[$i] ?? '') : (empty($n['missing']) ? ($ov[0] ?? '') : '')), 'disk' => $d, 'span' => $k ? 0 : count($ln)];
    }
    return $o;
}
/* 보고서 '점검 장비 정보' 표의 행 (PDF·PPT·엑셀 공통). 장비 하나 = 컨트롤러 줄 수만큼의 행.
   No·System·Model·판정 칸은 그 행들을 합친 한 칸 (['v', 'rs' => 행 수]), 합쳐진 아래 칸은 ['cont' => true, 'last' => 그 칸의 마지막 행] */
function equip_rows($eqs, $score = false) {
    $rows = [];
    foreach ($eqs as $e) {
        $sub = $e['cells']; $n = count($sub);
        $one = [$e['seq'], $e['name'], $e['model']]; $tail = [eq_status_text($e)]; if ($score) $tail[] = $e['analysis']['score'];
        $merge = function ($v, $i, $span, $end) { return $span > 0 ? ['v' => (string)$v, 'rs' => $span] : ['v' => '', 'cont' => true, 'last' => $end]; };
        foreach ($sub as $i => $c) {
            // 이 줄이 속한 노드 칸의 마지막 줄인가
            $end = !isset($sub[$i + 1]) || $sub[$i + 1]['span'] > 0;
            $r = [];
            foreach ($one as $v) $r[] = $merge($v, $i, $i === 0 ? $n : 0, $i === $n - 1);
            $r[] = $merge($c['sn'], $i, $c['span'], $end); $r[] = $merge($c['os'], $i, $c['span'], $end); $r[] = (string)$c['disk'];
            foreach ($tail as $v) $r[] = $merge($v, $i, $i === 0 ? $n : 0, $i === $n - 1);
            $rows[] = $r;
        }
    }
    return $rows;
}
function cell_v($c) { return is_array($c) ? (string)($c['v'] ?? '') : (string)$c; }
/* 보고서 표 재료 (PDF·엑셀·PPT 공통): 디스크 구성 한 표 — 노드마다 한 줄 (개수) + 파트넘버·용량(종류마다 한 줄씩 같은 칸). 값이 없으면 빈칸 */
function disk_report_rows($e) {
    $L = $e['disk_layout'] ?? null; $P = (array)($e['parts'] ?? []); $o = ['layout' => null, 'aggrs' => '', 'note' => ''];
    if (!$L || empty($L['total'])) return $o;
    $pn = [];
    foreach ((array)($P['disks'] ?? []) as $d) if ($d['match'] !== '') foreach (explode(', ', $d['pn']) as $x) $pn[$x] = $pn[$x] ?? (string)($d['spec']['capacity'] ?? '');
    ksort($pn);
    $rows = $L['rows'] ?? [$L + ['node' => $L['node'] ?? '']];
    $n = function ($v) { return $v === null ? '' : (string)$v; };
    $o['layout'] = [['노드', '전체 디스크', 'OS', '데이터', 'Hot Spare', '고장', '파트넘버', '용량']];
    foreach ($rows as $i => $r) $o['layout'][] = [($r['node'] ?: (!empty($r['missing']) ? 'HA 상대 노드' : '이 노드')) . (!empty($r['missing']) && $r['node'] ? ' (파트너)' : ''), (string)$r['total'], $n($r['os']), $n($r['data']), $n($r['spare']), $n($r['broken']),
        $i === 0 ? implode("\n", array_keys($pn)) : '', $i === 0 ? implode("\n", array_values($pn)) : ''];
    $o['aggrs'] = implode(', ', array_map(function ($k, $v) use ($L) { return $k . ' ' . $v . '개' . (in_array($k, (array)($L['os_aggrs'] ?? []), true) ? '(OS)' : ''); }, array_keys((array)$L['aggrs']), (array)$L['aggrs']));
    $adp = $L['adp'] ?? '';
    $src = $L['source'] === 'disk show' ? 'storage disk show' : 'RAID 구성표(vol status -r / sysconfig -r)';
    $rule = !$adp ? 'ADP 아님: aggr0·root_aggr 디스크 = OS, 나머지 RAID 그룹 디스크 = 데이터, spare = Hot Spare'
        : ($adp === 'rdd' ? 'ADP(P1·P2·P3, SSD·NVMe): 파티션 표시 디스크 = 데이터, spare = Hot Spare. OS 는 데이터 디스크 파티션에 함께 있음'
            : 'ADP(P1·P2, SAS·NL-SAS): 파티션 표시 디스크 = 데이터, spare = Hot Spare. OS 는 데이터 디스크 파티션에 함께 있음');
    $miss = array_values(array_filter($rows, function ($r) { return !empty($r['missing']); }));
    $o['note'] = "근거: 로그의 $src · $rule"
        . ($miss ? ' · ' . implode(', ', array_map(function ($r) { return ($r['node'] ?: 'HA 상대 노드') . " 디스크 {$r['total']}개는 이 로그에 'partner' 로만 나와 OS·데이터·Hot Spare 구분은 그 노드 로그를 올리면 표시"; }, $miss)) : '')
        . ($pn ? ' · 파트넘버·용량: 내부 부품 DB' : '')
        . ' · 장비 현황 Disk 칸: (D) 데이터 · (P) 패리티 · (H) Hot Spare' . ($adp ? ', ADP 디스크는 파티션(P1~P4)마다 한 줄' : '');
    return $o;
}
