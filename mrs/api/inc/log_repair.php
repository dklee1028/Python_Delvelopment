<?php
/* 잘리거나 뒤섞인 로그 보정 (사용자 지시 2026-12-15 "로그가 중간에 잘리거나 명령어 출력이 뒤섞이거나 … 추론하고 보정하여 파서하고,
   구별 불가능하고 논리적으로 이해가 안 되는 경우에는 해당 로그는 무시").

   보정 = 출력 조각을 다시 나누고 제 명령어에 다시 배정하는 것뿐입니다. 값을 추정해서 채우지 않습니다(사실만 기록 규칙).
   ① 프롬프트가 줄 중간에 붙은 것('…raid_dp,cl1::> volume show')은 줄을 나눔. 프롬프트 앞 조각은 잘린 줄로 보고 표 줄이면 검사
   ② 같은 프롬프트가 두 번 붙은 것('cl1::> cl1::> df')은 하나로, 명령어 없는 프롬프트 다음 줄에 명령어만 있으면 한 줄로
   ③ 명령어 뒤에 표 머리줄이 붙은 것('cl1::> df -hFilesystem total …')은 줄을 나눔
   ④ 각 명령 출력의 고유한 머리줄(표 제목 줄 + ---- 줄)을 보고, 다른 명령어 자리에 들어간 출력 조각(뒤 명령 출력이 먼저 나온 것 등)을
      그 출력을 내는 명령어 자리로 옮김. 그 명령어가 로그에 없으면 그 출력의 명령 줄을 붙여 따로 읽음
   ⑤ 용량 표(storage aggregate show·volume show·df·df -A·df -i)의 줄 검사:
      - 칸이 모자란 줄(중간에 잘린 줄)은 버림
      - 칸 모양이 다른 표의 줄과 맞으면 그 표로 옮기고, 아무 표와도 안 맞으면 버림
      - 사용률·크기·여유가 서로 맞지 않는 줄(예: Used% 가 (크기-여유)/크기 와 다름)은 버림
      - 한 표 안에 같은 이름이 값이 다르게 두 번 나오면 둘 다 버림 (어느 쪽이 맞는지 알 수 없음)
   버린 값은 빈칸으로 남고(추정 금지), 무엇을 옮기고 버렸는지는 notes 에 짧게 남겨 화면·보고서 참고란에 보입니다.
   고칠 것이 없으면 원문을 그대로 돌려줍니다. */

const LR_DASH = '/^\s*-{3,}(\s+-{2,})*\s*$/';
// 고유 머리줄: hdr = ---- 바로 위 제목 줄, own = 이 출력을 내는 명령어(정규화한 명령어에 맞춤), cmd = 명령 줄을 새로 붙일 때 쓰는 명령어
const LR_SIGS = [
    'aggr' => ['hdr' => '/^\s*Aggregate\s+Size\s+Available\s+Used%\s+State\b/i', 'own' => '/^(sto(rage)?\s+)?aggr(egate)?\s+show\b(?!-)/', 'cmd' => 'storage aggregate show', 'min' => 7],
    'vol' => ['hdr' => '/^\s*Vserver\s+Volume\s+Aggregate\s+State\s+Type\s+Size\s+Available\s+Used%/i', 'own' => '/^vol(ume)?\s+show\b(?!-)/', 'cmd' => 'volume show', 'min' => 8],
    'df' => ['hdr' => '/^\s*Filesystem\s+(total|kbytes|[KMGT]?bytes)\s+used\s+avail\s+capacity\b/i', 'own' => '/^df(\s+-[hgmkt]+)*(\s+-x)?(\s+\/\S*)?\s*$/', 'cmd' => 'df -h', 'min' => 5, 'nodash' => true],
    'dfa' => ['hdr' => '/^\s*Aggregate\s+(total|kbytes|[KMGT]?bytes)\s+used\s+avail\s+capacity\b/i', 'own' => '/^df(\s+-[hgmkt]+)*\s+-[hgmkt]*a[hgmkt]*(\s+-[hgmkt]+)*(\s+\S+)?\s*$/', 'cmd' => 'df -A -h', 'min' => 5, 'nodash' => true],
    'dfi' => ['hdr' => '/^\s*Filesystem\s+iused\s+ifree\s+%iused\b/i', 'own' => '/^df(\s+-[hgmkt]+)*\s+-[hgmkt]*i[hgmkt]*(\s+-[hgmkt]+)*(\s+\S+)?\s*$/', 'cmd' => 'df -i', 'min' => 4, 'nodash' => true],
    'node' => ['hdr' => '/^\s*Node\s+Health\s+Eligibility\s+Uptime\s+Model\b/i', 'own' => '/^sys(tem)?\s+node\s+show\b(?!-)/', 'cmd' => 'system node show'],
    'cluster' => ['hdr' => '/^\s*Node\s+Health\s+Eligibility(\s+Epsilon)?\s*$/i', 'own' => '/^cl(uster)?\s+show\b/', 'cmd' => 'cluster show'],
    'failover' => ['hdr' => '/^\s*Node\s+Partner\s+Possible\s+State\s+Description\b/i', 'own' => '/^sto(rage)?\s+fa(ilover)?\s+show\b(?!-)/', 'cmd' => 'storage failover show'],
    'lif' => ['hdr' => '/^\s*Vserver\s+Interface\s+Admin\/Oper\s+Address\/Mask\b/i', 'own' => '/^net(work)?\s+in(t(erface)?)?\s+show\b/', 'cmd' => 'network interface show'],
    'port' => ['hdr' => '/^\s*Port\s+IPspace\s+Broadcast\s+Domain\s+Link\s+MTU\b/i', 'own' => '/^net(work)?\s+port\s+show\b(?!-)/', 'cmd' => 'network port show'],
    'event' => ['hdr' => '/^\s*Time\s+Node\s+Severity\s+Event\s*$/i', 'own' => '/^event\s+log\s+show\b/', 'cmd' => 'event log show'],
    'vserver' => ['hdr' => '/^\s*Vserver\s+Type\s+Subtype\s+State\s+State\s+Volume\b/i', 'own' => '/^vserver\s+show\b(?!-)/', 'cmd' => 'vserver show'],
    'snapmirror' => ['hdr' => '/^\s*Path\s+Type\s+Path\s+State\s+Status\s+Progress\s+Healthy\b/i', 'own' => '/^snapmirror\s+show\b(?!-)/', 'cmd' => 'snapmirror show'],
    'lun' => ['hdr' => '/^\s*Vserver\s+Path\s+State\s+Mapped\s+Type\s+Size\b/i', 'own' => '/^lun\s+show\b/', 'cmd' => 'lun show'],
    'sp' => ['hdr' => '/^\s*Node\s+Type\s+Status\s+Configured\s+Version\s+IP\s+Address\b/i', 'own' => '/(service-processor|^sp)\s+show\b/', 'cmd' => 'system service-processor show'],
    'snapshot' => ['hdr' => '/^\s*Vserver\s+Volume\s+Snapshot\s+Size\s+Total%\s+Used%/i', 'own' => '/^(vol(ume)?\s+)?snap(shot)?\s+show\b/', 'cmd' => 'volume snapshot show'],
];
const LR_ROWCHECK = ['aggr', 'vol', 'df', 'dfa', 'dfi']; // 줄마다 칸 모양·합계를 검사하는 표
const LR_MAX_NOTES = 40;

/* 프롬프트 뒤 명령어를 점검 목록과 같은 방식으로 정규화 (cdot_sections 와 같게) + 'system node run -node X' 앞부분은 떼고 봄 */
function lr_cmd($s) {
    $c = strtolower(preg_replace('/\s+/', ' ', trim((string)$s)));
    $c = preg_replace('/^((set\s+(-priv(ilege)?\s+)?\w+|priv\s+set\s+(-q\s+)?\w+)\s*;\s*)/', '', $c);
    return preg_replace('/^(sys(tem)?\s+)?(node\s+)?run\s+(-node\s+)?\S+\s+(-command\s+)?/', '', $c);
}
function lr_sig_of_cmd($cmd) { $out = []; foreach (LR_SIGS as $k => $s) if (preg_match($s['own'], $cmd)) $out[] = $k; return $out; }
function lr_note(&$notes, $k, $cmd, $msg, $line = '') {
    if (count($notes) >= LR_MAX_NOTES) { $notes[LR_MAX_NOTES - 1]['more'] = ($notes[LR_MAX_NOTES - 1]['more'] ?? 0) + 1; return; }
    $notes[] = ['k' => $k, 'cmd' => (string)$cmd, 'msg' => $msg, 'line' => mb_substr(trim(preg_replace('/\s+/', ' ', (string)$line)), 0, 120)];
}

function log_repair($txt) {
    $txt = (string)$txt; $notes = [];
    if ($txt === '' || strlen($txt) > 60 * 1048576) return ['text' => $txt, 'notes' => [], 'changed' => false];
    $lines = preg_split('/\r\n|\n|\r/', $txt);
    $cdot = (bool)preg_match('/^\s*[\w.\-]+::\*?>/m', $txt);
    $mode7 = !$cdot && (bool)preg_match('/^\s*[\w.\-]+\*?>\s/m', $txt);
    $pre = $cdot ? '/^\s*([\w.\-]+)::\*?>\s*(.*?)\s*$/' : '/^\s*([\w.\-]+)\*?>\s*(.*?)\s*$/';
    $changed = false; $cut = []; // $cut[줄 번호] = 프롬프트가 뒤에 붙어 잘린 조각
    if ($cdot || $mode7) [$lines, $cut, $changed] = lr_fix_prompts($lines, $cdot, $pre, $notes);
    // 파일 묶음(### FILE)마다 따로: 다른 파일로는 옮기지 않음
    $segs = []; $cur = [];
    foreach ($lines as $i => $l) { if (strpos($l, '### FILE') === 0 && $cur) { $segs[] = $cur; $cur = []; } $cur[] = [$l, isset($cut[$i])]; }
    if ($cur) $segs[] = $cur;
    $out = [];
    foreach ($segs as $seg) { [$L, $ch] = lr_segment($seg, ($cdot || $mode7) ? $pre : null, $cdot, $notes); if ($ch) $changed = true; foreach ($L as $x) $out[] = $x; }
    if (!$changed) return ['text' => $txt, 'notes' => $notes, 'changed' => false];
    return ['text' => implode("\n", $out), 'notes' => $notes, 'changed' => true];
}

/* ①②③ 프롬프트가 엉뚱한 곳에 붙은 줄 바로잡기 */
function lr_fix_prompts($lines, $cdot, $pre, &$notes) {
    $hosts = [];
    foreach ($lines as $l) if (preg_match($pre, $l, $m) && strlen($m[1]) >= 2) $hosts[$m[1]] = 1;
    $hosts = array_keys($hosts); usort($hosts, function ($a, $b) { return strlen($b) - strlen($a); });
    $out = []; $cut = []; $ch = false;
    foreach ($lines as $l) {
        // 같은 프롬프트가 두 번 붙음: 'cl1::> cl1::> df' → 'cl1::> df'
        while (preg_match('/^(\s*([\w.\-]+)(::\*?>|\*?>)\s*)\2\3\s*/', $l, $m)) { $l = $m[1] . substr($l, strlen($m[0])); $ch = true; }
        // 줄 중간에 붙은 프롬프트 → 줄 나눔 (알려진 장비 이름의 프롬프트만)
        $split = true;
        while ($split) {
            $split = false;
            foreach ($hosts as $h) {
                $rx = $cdot ? '/(?<=\S)' . preg_quote($h, '/') . '::\*?>/' : '/(?<=\S)' . preg_quote($h, '/') . '\*?>(?=\s|$)/';
                if (!preg_match($rx, $l, $m, PREG_OFFSET_CAPTURE)) continue;
                $pos = $m[0][1]; $head = substr($l, 0, $pos);
                if (trim($head) === '') continue;
                $out[] = $head; $cut[count($out) - 1] = 1; $l = substr($l, $pos); $split = true; $ch = true;
                lr_note($notes, 'split', '', '프롬프트가 출력 줄 중간에 붙어 있어 줄을 나눠 읽음 (앞 조각은 잘린 줄로 보고 검사)', $head);
                break;
            }
        }
        // 명령어 뒤에 표 머리줄이 붙음: 'cl1::> df -hFilesystem  total …' → 두 줄
        if (preg_match($pre, $l, $pm) && $pm[2] !== '') {
            foreach (LR_SIGS as $s) {
                $rx = '/' . substr(substr($s['hdr'], 0, strrpos($s['hdr'], '/')), strlen('/^\s*')) . '/i';
                if (preg_match($rx, $pm[2], $hm, PREG_OFFSET_CAPTURE) && $hm[0][1] > 0) {
                    $cmdPart = rtrim(substr($pm[2], 0, $hm[0][1])); $hdr = substr($pm[2], $hm[0][1]);
                    $p0 = strpos($l, $pm[2]); $out[] = substr($l, 0, $p0) . $cmdPart; $l = $hdr; $ch = true;
                    lr_note($notes, 'split', lr_cmd($cmdPart), '명령어 뒤에 표 머리줄이 붙어 있어 나눠 읽음', $cmdPart);
                    break;
                }
            }
        }
        $out[] = $l;
    }
    // 명령어 없는 프롬프트 바로 다음 줄에 명령어만 있음 → 한 줄로
    $n = count($out); $all = lr_cmd_matches();
    for ($i = 0; $i < $n - 1; $i++) {
        if (!preg_match($pre, $out[$i], $pm) || $pm[2] !== '') continue;
        $nx = trim($out[$i + 1]);
        if ($nx === '' || strlen($nx) > 120 || preg_match($pre, $out[$i + 1]) || preg_match('/\s{3,}/', $nx)) continue;
        $c = lr_cmd($nx); $hit = false; foreach ($all as $rx) if (preg_match($rx, $c)) { $hit = true; break; }
        if (!$hit) continue;
        $out[$i] = rtrim($out[$i]) . ' ' . $nx; array_splice($out, $i + 1, 1); $n--; $ch = true;
        $nc = []; foreach ($cut as $k => $v) $nc[$k > $i ? $k - 1 : $k] = $v; $cut = $nc;
        lr_note($notes, 'split', $c, '명령어가 프롬프트 다음 줄에 따로 있어 한 줄로 이어 읽음', $nx);
    }
    return [$out, $cut, $ch];
}
/* 점검 목록(cDOT·7-Mode)의 명령어 알아보기 정규식 + 머리줄 명령어 */
function lr_cmd_matches() {
    static $r = null; if ($r !== null) return $r; $r = [];
    foreach ([defined('CDOT_CHECKS') ? CDOT_CHECKS : [], defined('SEVEN_CHECKS') ? SEVEN_CHECKS : []] as $L) foreach ($L as $c) $r[] = $c['match'];
    foreach (LR_SIGS as $s) $r[] = $s['own'];
    return $r;
}

/* 한 파일 안: 명령어 구역 나누기 → 표 조각 찾기 → 제자리로 옮기기 → 용량 표 줄 검사 */
function lr_segment($seg, $pre, $cdot, &$notes) {
    $L = array_column($seg, 0); $cutAt = array_column($seg, 1); $ch = false;
    // 구역: [prompt 줄 번호(-1 = 첫 프롬프트 앞), cmd, host, [본문 줄 번호…]]
    $secs = [['p' => -1, 'cmd' => '', 'host' => '', 'body' => []]];
    foreach ($L as $i => $l) {
        if ($pre && preg_match($pre, $l, $m)) { $secs[] = ['p' => $i, 'cmd' => lr_cmd($m[2]), 'host' => $m[1], 'body' => []]; continue; }
        $secs[count($secs) - 1]['body'][] = $i;
    }
    // 구역마다 표 조각(블록): 머리줄 + ---- 줄로 시작, 다음 조각 앞까지
    foreach ($secs as $si => &$s) {
        $b = $s['body']; $starts = [];
        foreach ($b as $k => $i) {
            $sig = null;
            if ($k > 0 && preg_match(LR_DASH, $L[$i])) { $h = $b[$k - 1]; foreach (LR_SIGS as $sk => $sd) if (preg_match($sd['hdr'], $L[$h])) { $sig = $sk; break; } }
            elseif (isset($b[$k + 1]) && !preg_match(LR_DASH, $L[$b[$k + 1]])) { foreach (LR_SIGS as $sk => $sd) if (!empty($sd['nodash']) && preg_match($sd['hdr'], $L[$i])) { $sig = $sk; break; } if ($sig) $k++; } // df 류: ---- 줄 없이 머리줄 바로 아래 값
            if (!$sig) continue;
            $st = $k - 1; // 위쪽 머리줄 이어짐(들여쓴 제목 줄)·'Node: x' 줄도 조각에 포함
            for ($u = 1; $u <= 3 && $st - 1 >= 0; $u++) { $lu = $L[$b[$st - 1]]; if (trim($lu) !== '' && (preg_match('/^\s{2,}\S/', $lu) && !preg_match('/\d/', $lu) || preg_match('/^\s*(Node|Vserver)\s*:\s*\S+\s*$/i', $lu))) $st--; else break; }
            if ($starts && $st <= end($starts)[0]) continue;
            $starts[] = [$st, $sig];
        }
        $blocks = []; $pos = 0; $pre0 = [];
        foreach ($starts as $q => [$st, $sig]) {
            if ($q === 0) $pre0 = array_slice($b, 0, $st);
            $end = isset($starts[$q + 1]) ? $starts[$q + 1][0] : count($b);
            $blocks[] = ['sig' => $sig, 'lines' => array_slice($b, $st, $end - $st)];
        }
        $s['head'] = $starts ? $pre0 : $b; $s['blocks'] = $blocks;
        $s['own'] = $s['p'] >= 0 ? lr_sig_of_cmd($s['cmd']) : [];
    }
    unset($s);
    // ④ 다른 명령어 자리에 들어간 표 조각 옮기기
    $nS = count($secs); $orphans = [];
    for ($si = 0; $si < $nS; $si++) {
        $s = $secs[$si];
        $known = $s['p'] < 0 || $s['own'] || preg_match('/^\s*$/', $s['cmd']);
        if (!$known) continue; // 알 수 없는 명령어(점검 목록 밖) 자리는 건드리지 않음
        $keep = [];
        foreach ($s['blocks'] as $bk) {
            if ($s['p'] >= 0 && in_array($bk['sig'], $s['own'], true)) { $keep[] = $bk; continue; }
            if ($s['p'] < 0 && !$pre) { $keep[] = $bk; continue; } // 프롬프트 없는 로그(파일 하나 = 명령 하나)
            // 이 출력을 내는 명령어 자리 중 아직 그 출력이 없는 곳: 뒤쪽 먼저(뒤 명령 출력이 먼저 나온 경우), 없으면 앞쪽
            $tgt = null;
            foreach (array_merge(range($si + 1, $nS - 1 >= $si + 1 ? $nS - 1 : $si), $si > 0 ? range($si - 1, 0) : []) as $ti) {
                if ($ti === $si || $ti < 0 || $ti >= $nS || $secs[$ti]['p'] < 0) continue;
                if (!in_array($bk['sig'], $secs[$ti]['own'], true)) continue;
                if (preg_grep('/^\s*Error:/i', array_map(function ($i) use ($L) { return $L[$i]; }, $secs[$ti]['head']))) continue; // 오류로 끝난 명령(오타 등)에는 옮기지 않음
                if (array_filter($secs[$ti]['blocks'], function ($x) use ($bk) { return $x['sig'] === $bk['sig']; })) continue;
                $tgt = $ti; break;
            }
            $sigd = LR_SIGS[$bk['sig']]; $from = $s['p'] < 0 ? '첫 명령어 앞' : "'{$s['cmd']}' 출력 자리";
            if ($tgt !== null) {
                $secs[$tgt]['blocks'][] = $bk; $ch = true;
                lr_note($notes, 'move', $secs[$tgt]['cmd'], "{$from}에 있던 '{$sigd['cmd']}' 출력을 제 명령어 '{$secs[$tgt]['cmd']}' 출력으로 옮겨 읽음", $L[$bk['lines'][0]] ?? '');
                continue;
            }
            $has = false; foreach ($secs as $x) foreach ($x['blocks'] as $y) if ($y !== $bk && $y['sig'] === $bk['sig'] && $x['p'] >= 0 && in_array($bk['sig'], $x['own'], true)) $has = true;
            if ($has) { // 같은 명령 출력이 제자리에 이미 있음 → 어느 것이 맞는지 알 수 없는 겹친 조각이라 버림
                $ch = true; lr_note($notes, 'drop', $sigd['cmd'], "{$from}에 '{$sigd['cmd']}' 출력이 한 번 더 섞여 있어 빼고 읽음 (제자리 출력은 그대로)", $L[$bk['lines'][0]] ?? '');
                continue;
            }
            // 이 출력을 내는 명령 줄이 로그에 없음 → 출력의 고유한 머리줄로 명령어를 알아보고 명령 줄을 붙여 따로 읽음
            $orphans[$si][] = $bk; $ch = true;
            lr_note($notes, 'move', $sigd['cmd'], "{$from}에 섞여 있던 출력을 머리줄로 알아보고 '{$sigd['cmd']}' 출력으로 따로 읽음 (명령 줄이 로그에 없음)", $L[$bk['lines'][0]] ?? '');
        }
        $secs[$si]['blocks'] = $keep;
    }
    // ⑤ 용량 표 줄 검사 (모든 조각)
    $drop = []; $extra = [];
    foreach ($secs as $si => $s) foreach (array_merge($s['blocks'], $orphans[$si] ?? []) as $bk) if (in_array($bk['sig'], LR_ROWCHECK, true)) {
        [$dr, $mv] = lr_check_rows($L, $cutAt, $bk, $notes);
        foreach ($dr as $i) $drop[$i] = 1; foreach ($mv as [$sig, $rowLines]) $extra[$sig][] = $rowLines;
    }
    if ($drop) $ch = true;
    // 다른 표로 옮길 줄: 그 표 조각 끝(구분 줄·'entries' 줄 앞)에 붙임. 그 표가 없으면 버림
    $append = [];
    foreach ($extra as $sig => $rows) {
        $dest = null;
        foreach ($secs as $si => $s) { foreach (array_merge($s['blocks'], $orphans[$si] ?? []) as $bk) if ($bk['sig'] === $sig) { $dest = $bk; break 2; } }
        foreach ($rows as $rl) {
            foreach ($rl as $i) $drop[$i] = 1; $ch = true;
            if ($dest) { $last = lr_last_row($L, $dest, $drop); $append[$last][] = $rl; lr_note($notes, 'move', LR_SIGS[$sig]['cmd'], "다른 표에 섞여 있던 줄을 칸 모양을 보고 '" . LR_SIGS[$sig]['cmd'] . "' 표로 옮겨 읽음", $L[$rl[0]]); }
            else lr_note($notes, 'drop', LR_SIGS[$sig]['cmd'], "다른 표에 섞여 있던 줄이 '" . LR_SIGS[$sig]['cmd'] . "' 줄 모양이지만 그 표가 로그에 없어 빼고 읽음", $L[$rl[0]]);
        }
    }
    if (!$ch) return [$L, false];
    // 다시 이어 붙이기
    $emit = function ($idxs) use (&$L, &$drop, &$append) { $o = []; foreach ($idxs as $i) { if (!isset($drop[$i])) $o[] = $L[$i]; foreach ($append[$i] ?? [] as $rl) foreach ($rl as $j) $o[] = $L[$j]; } return $o; };
    $out = [];
    foreach ($secs as $si => $s) {
        if ($s['p'] >= 0) $out[] = $L[$s['p']];
        foreach ($emit($s['head']) as $x) $out[] = $x;
        foreach ($s['blocks'] as $bk) foreach ($emit($bk['lines']) as $x) $out[] = $x;
        foreach ($orphans[$si] ?? [] as $bk) {
            $host = $s['host'] ?: ($secs[1]['host'] ?? 'log');
            $out[] = ''; $out[] = $host . ($cdot ? '::> ' : '> ') . LR_SIGS[$bk['sig']]['cmd'];
            foreach ($emit($bk['lines']) as $x) $out[] = $x;
        }
    }
    return [$out, true];
}
/* 표 조각의 마지막 데이터 줄 (옮겨 온 줄을 그 뒤에 붙임) */
function lr_last_row($L, $bk, $drop) {
    $last = null; $dash = false; $idxs = $bk['lines']; $nd = !empty(LR_SIGS[$bk['sig']]['nodash']);
    foreach ($idxs as $i) {
        if (!$dash && (preg_match(LR_DASH, $L[$i]) || $nd && preg_match(LR_SIGS[$bk['sig']]['hdr'], $L[$i]) && !preg_match(LR_DASH, $L[$i + 1] ?? ''))) { $dash = true; $last = $i; continue; }
        if (!$dash) { $last = $i; continue; }
        if (trim($L[$i]) === '' || preg_match('/entries were displayed/i', $L[$i])) break;
        if (!isset($drop[$i])) $last = $i;
    }
    return $last ?? end($idxs);
}
/* ⑤ 한 표 조각의 데이터 줄 검사. 돌려주는 값 [버릴 줄 번호들, [[옮길 표, 줄 번호들]…]] */
function lr_check_rows($L, $cutAt, $bk, &$notes) {
    $sig = $bk['sig']; $sd = LR_SIGS[$sig]; $cmd = $sd['cmd'];
    $rows = []; $dash = false; $buf = null; $entries = null; $inTable = false;
    foreach ($bk['lines'] as $i) {
        $l = $L[$i];
        if (!$dash) { if (preg_match(LR_DASH, $l) || !empty($sd['nodash']) && preg_match($sd['hdr'], $l) && !preg_match(LR_DASH, $L[$i + 1] ?? '')) { $dash = true; $inTable = true; } continue; }
        if (preg_match('/^\s*(\d+)\s+entries\s+were\s+displayed/i', $l, $m)) { $entries = (int)$m[1]; $inTable = false; continue; }
        if (trim($l) === '') { if ($buf) { $rows[] = $buf; $buf = null; } $inTable = false; continue; }
        if (!$inTable) continue;
        if (preg_match('/^\s*(Warning|Info|Error|Note)\s*:/i', $l)) continue;
        $tok = preg_split('/\s+/', trim($l));
        if (preg_match('/^\s/', $l) && $buf && count($buf['tok']) >= $sd['min']) { $buf['lines'][] = $i; continue; } // 앞 줄 마지막 칸(RAID Status 등)의 줄바꿈
        if (preg_match('/^\s/', $l) && $buf) { $buf['tok'] = array_merge($buf['tok'], $tok); $buf['lines'][] = $i; $buf['cut'] = $buf['cut'] || !empty($cutAt[$i]); continue; } // 긴 이름 다음 줄로 이어짐
        if ($buf) $rows[] = $buf;
        $buf = ['tok' => $tok, 'lines' => [$i], 'cut' => !empty($cutAt[$i])];
    }
    if ($buf) $rows[] = $buf;
    $drop = []; $move = []; $seen = [];
    foreach ($rows as $r) {
        $tok = $r['tok']; $why = null;
        if (count($tok) < $sd['min']) $why = lr_row_ok($sig, $tok) === 'shape' && count($tok) >= 5 ? 'shape' : 'cut'; // 칸이 모자람 = 줄 중간에서 잘림
        else { $ok = lr_row_ok($sig, $tok); if ($ok !== true) $why = $ok; }
        if ($why === 'shape') { // 다른 표의 줄 모양이면 그 표로
            $to = []; foreach (LR_ROWCHECK as $o) if ($o !== $sig && count($tok) >= LR_SIGS[$o]['min'] && lr_row_ok($o, $tok) === true) $to[] = $o;
            if (count($to) === 1) { $move[] = [$to[0], $r['lines']]; continue; }
        }
        if ($why) {
            foreach ($r['lines'] as $i) $drop[] = $i;
            $msg = ['cut' => '중간에 잘린 줄이라 빼고 읽음 (값은 빈칸)', 'shape' => '칸 모양이 이 표와 맞지 않고 어느 명령 출력인지 구별할 수 없어 빼고 읽음', 'sum' => '크기·사용량·여유·사용률이 서로 맞지 않아 빼고 읽음 (값은 빈칸)'][$why];
            lr_note($notes, 'drop', $cmd, $msg, $L[$r['lines'][0]]);
            continue;
        }
        // 같은 줄인지 보는 열쇠: 이름 + 값 뒤의 칸(df 의 Mounted on·Vserver = 노드마다 있는 /vol/vol0/ 구분)
        $key = $sig === 'vol' ? $tok[0] . '/' . $tok[1] : $tok[0] . ($sig === 'aggr' ? '' : ' ' . implode(' ', array_slice($tok, $sig === 'dfi' ? 4 : 5)));
        $val = implode(' ', array_slice($tok, $sig === 'vol' ? 5 : 1, 4));
        if (isset($seen[$key])) {
            if ($seen[$key]['val'] !== $val) { // 한 표 안에 같은 이름, 다른 값 → 둘 다 버림
                foreach (array_merge($seen[$key]['lines'], $r['lines']) as $i) $drop[] = $i;
                lr_note($notes, 'drop', $cmd, "한 표 안에 '" . ($sig === 'vol' ? $tok[1] : $tok[0]) . "' 가 서로 다른 값으로 두 번 나와 어느 쪽이 맞는지 알 수 없어 둘 다 빼고 읽음", $L[$r['lines'][0]]);
            } else foreach ($r['lines'] as $i) $drop[] = $i; // 똑같은 줄이 두 번: 하나만
            continue;
        }
        $seen[$key] = ['val' => $val, 'lines' => $r['lines']];
    }
    if ($entries !== null && $entries > count($rows)) lr_note($notes, 'info', $cmd, "표가 {$entries}줄 중 " . count($rows) . '줄만 로그에 남아 있음 (나머지는 잘림·빈칸)');
    return [$drop, $move];
}
/* 값 하나: 크기 '1.62TB'·'950GB'·kbytes 정수 → [GB, 반올림 폭(GB)] */
function lr_size($s) {
    if (preg_match('/^(\d+)(?:\.(\d+))?([KMGTP]?B)$/i', $s, $m)) {
        $u = ['B' => 1 / 1073741824, 'KB' => 1 / 1048576, 'MB' => 1 / 1024, 'GB' => 1.0, 'TB' => 1024.0, 'PB' => 1048576.0][strtoupper($m[3])];
        $d = isset($m[2]) && $m[2] !== '' ? strlen($m[2]) : 0;
        return [(float)($m[1] . ($d ? '.' . $m[2] : '')) * $u, 0.5 * pow(10, -$d) * $u];
    }
    if (ctype_digit($s)) return [(int)$s / 1048576, 0.5 / 1048576];
    return null;
}
/* 줄 하나가 표 모양·합계에 맞는지: true / 'shape' / 'sum' */
function lr_row_ok($sig, $t) {
    $pct = function ($s) { return preg_match('/^(\d{1,3})%$/', $s, $m) ? (int)$m[1] : null; };
    $range = function ($u, $t) { // u/t 의 반올림 범위(%)
        [$uv, $ud] = $u; [$tv, $td] = $t; if ($tv - $td <= 0) return null;
        return [max(0, ($uv - $ud) / ($tv + $td) * 100), ($uv + $ud) / ($tv - $td) * 100];
    };
    if ($sig === 'aggr') {
        if (count($t) < 5 || preg_match('/^\d/', $t[0]) || !($s = lr_size($t[1])) || !($a = lr_size($t[2])) || ($p = $pct($t[3])) === null || !preg_match('/^[a-z][\w\-]*$/i', $t[4]) || is_numeric($t[4])) return 'shape';
        if ($a[0] - $a[1] > $s[0] + $s[1]) return 'sum';
        $r = $range([$s[0] - $a[0], $s[1] + $a[1]], $s); if ($r && ($p < floor($r[0]) - 2 || $p > ceil($r[1]) + 2)) return 'sum';
        return true;
    }
    if ($sig === 'vol') {
        if (count($t) < 8 || !preg_match('/^(online|offline|restricted|mixed|-)$/i', $t[3]) || !preg_match('/^(RW|DP|LS|TMP|LCD|-)$/i', $t[4])) return 'shape';
        if ($t[5] === '-' || $t[6] === '-') return true;
        if (!($s = lr_size($t[5])) || !($a = lr_size($t[6])) || ($t[7] !== '-' && $pct($t[7]) === null)) return 'shape';
        if ($a[0] - $a[1] > ($s[0] + $s[1]) * 1.02) return 'sum';
        return true;
    }
    if ($sig === 'df' || $sig === 'dfa') {
        if (count($t) < 5 || !($tt = lr_size($t[1])) || !($u = lr_size($t[2])) || !($a = lr_size($t[3])) || ($p = $pct($t[4])) === null) return 'shape';
        $isPath = $t[0][0] === '/'; if ($sig === 'df' && !$isPath || $sig === 'dfa' && $isPath) return 'shape';
        if (strpos($t[0], '.snapshot') !== false || $p > 100 || $tt[0] <= 0) return true; // 스냅샷 예약 초과는 정상적으로 100% 넘음
        if (($u[0] - $u[1]) + ($a[0] - $a[1]) > ($tt[0] + $tt[1]) * 1.03 + 0.001) return 'sum'; // 씬 프로비저닝이면 합이 작을 수는 있음
        $r = $range($u, $tt); if ($r && ($p < floor($r[0]) - 2 || $p > ceil($r[1]) + 2)) return 'sum';
        return true;
    }
    if ($sig === 'dfi') {
        if (count($t) < 4 || !ctype_digit($t[1]) || !ctype_digit($t[2]) || ($p = $pct($t[3])) === null) return 'shape';
        $all = (int)$t[1] + (int)$t[2]; if ($all > 0 && abs($p - (int)$t[1] / $all * 100) > 2) return 'sum';
        return true;
    }
    return true;
}
/* 화면·보고서 참고란에 쓰는 짧은 한 줄 (없으면 '') */
function log_repair_line($notes) {
    $n = ['move' => 0, 'split' => 0, 'drop' => 0, 'info' => 0]; $cmds = [];
    foreach ((array)$notes as $x) { $k = $x['k'] ?? ''; if (!isset($n[$k])) continue; $n[$k] += 1 + (int)($x['more'] ?? 0); if ($k !== 'split' && !empty($x['cmd'])) $cmds[$x['cmd']] = 1; }
    $p = [];
    if ($n['move']) $p[] = "뒤섞인 출력 {$n['move']}곳을 제 명령어로 옮겨 읽음";
    if ($n['split']) $p[] = "엉뚱한 곳에 붙은 프롬프트·명령어 {$n['split']}곳을 바로잡음";
    if ($n['drop']) $p[] = "잘렸거나 앞뒤가 맞지 않는 조각 {$n['drop']}개는 빼고 읽음(해당 값은 빈칸)";
    if ($n['info']) $p[] = "잘린 표 {$n['info']}개는 남은 줄까지만 읽음";
    if (!$p) return '';
    return '로그 보정: ' . implode(' · ', $p) . ($cmds ? ' — ' . implode(', ', array_slice(array_keys($cmds), 0, 5)) : '');
}
/* 보고서 장비 하나의 로그 보정 한 줄 (여러 로그를 합친 parsed['repair'] = [[file, notes]…]) */
function eq_repair_line($e) {
    $all = []; foreach ((array)(((array)($e['parsed'] ?? []))['repair'] ?? []) as $r) foreach ((array)($r['notes'] ?? []) as $n) $all[] = $n;
    return log_repair_line($all);
}
