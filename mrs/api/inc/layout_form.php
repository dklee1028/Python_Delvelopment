<?php
/* 배치 양식 엔진 (2026-12-11 "어떠한 형태의 고객양식을 넣어도 그대로 생성", "PPT,엑셀,PDF 속성을 반영하여 생성", "MRS양식 파일로 만들라")
   고객이 올린 양식(PDF)의 구조를 읽어 MRS 양식으로 저장하고, 보고서마다 그 모양대로 PPT·엑셀·PDF 를 새로 그립니다.
   원본을 그림으로 깔지 않습니다. 표는 진짜 표, 글은 고칠 수 있는 글로 만듭니다.
   - lf_from_pdf : PDF → 배치(layout). 쪽마다 표(줄·칸·병합·바탕색·테두리·정렬), 글, 선, 네모, 그림
   - lf_blocks   : 배치 → ff_guess 가 읽는 글 목록 (id: g쪽.p번호 · g쪽.t표.r줄.c칸)
   - lf_fill     : 채울 칸 표(map)와 보고서 값으로 배치를 채움 (목록 표 줄 늘리기, 장비마다 쪽 되풀이, 넘치면 다음 쪽)
   - lf_pdf / lf_pptx / lf_xlsx : 채운 배치를 세 형식으로 그림
   단위는 pt, 원점은 쪽 왼쪽 위.
   표: ['t' => 'tbl', 'x' => [세로선 자리…], 'y' => [가로선 자리…], 'cells' => [['r','c','rs','cs','tx','sz','b','co','bg','al','va','lh','bd' => [왼,위,오,아래]]], 'bc' => 선 색, 'bw' => 선 굵기]
   글: ['t' => 'txt', 'x','y','w','h','tx','sz','b','co','al'] · 선: ['t' => 'line','x0','y0','x1','y1','co','w'] · 네모: ['t' => 'rect','x','y','w','h','fill','stroke','w'] · 그림: ['t' => 'img','x','y','w','h','src']
   'fix' => 1 은 쪽마다 되풀이되는 머리말·바닥글·테두리 (내용이 밀려도 제자리) */

const LF_V = 3;
const LF_EXT = ['pdf', 'png', 'jpg', 'jpeg']; // 배치 엔진으로 그리는 양식 (PDF, 그리고 AI 로 읽은 스캔·사진)

function lf_cluster($vals, $tol) { sort($vals); $out = []; $g = []; foreach ($vals as $v) { if ($g && $v - end($g) > $tol) { $out[] = array_sum($g) / count($g); $g = []; } $g[] = $v; } if ($g) $out[] = array_sum($g) / count($g); return $out; }
function lf_near($v, $list, $tol) { $b = -1; $bd = $tol; foreach ($list as $i => $x) { $d = abs($x - $v); if ($d <= $bd) { $bd = $d; $b = $i; } } return $b; }
function lf_mode($a, $def = null) { if (!$a) return $def; $c = array_count_values(array_map('strval', $a)); arsort($c); return key($c); }
/* 같은 줄 위의 선 조각을 이어 붙임. $segs = [[자리, 시작, 끝, 색, 굵기]] */
function lf_join($segs) {
    $pos = lf_cluster(array_column($segs, 0), 1.2); $by = [];
    foreach ($segs as $s) { $i = lf_near($s[0], $pos, 1.3); if ($i < 0) continue; $by[$i][] = $s; }
    $out = [];
    foreach ($by as $i => $list) { usort($list, function ($a, $b) { return $a[1] <=> $b[1]; }); $cur = null;
        foreach ($list as $s) { if ($cur && $s[1] <= $cur[2] + 2) { $cur[2] = max($cur[2], $s[2]); continue; } if ($cur) $out[] = $cur; $cur = [$pos[$i], $s[1], $s[2], $s[3], $s[4]]; }
        if ($cur) $out[] = $cur; }
    return array_values(array_filter($out, function ($s) { return $s[2] - $s[1] >= 3; }));
}
/* 글자들 → 줄 목록 [['y' => 밑선, 'g' => [글자…]]] (위에서 아래로) */
function lf_lines($gl) {
    usort($gl, function ($a, $b) { return $a[2] <=> $b[2] ?: $a[0] <=> $b[0]; }); $lines = [];
    foreach ($gl as $g) { $n = count($lines); if ($n && abs($lines[$n - 1]['y'] - $g[2]) <= max(1.5, $g[3] * 0.3)) $lines[$n - 1]['g'][] = $g; else $lines[] = ['y' => $g[2], 'g' => [$g]]; }
    foreach ($lines as $i => $l) { usort($l['g'], function ($a, $b) { return $a[0] <=> $b[0]; }); $lines[$i] = $l; }
    return $lines;
}
function lf_str($gs) { $s = ''; $px = null; foreach ($gs as $g) { if ($px !== null && $g[0] - $px > $g[3] * 0.2 && substr($s, -1) !== ' ' && $g[4] !== ' ') $s .= ' '; $s .= $g[4]; $px = $g[1]; } return trim(preg_replace('/[ \x{00A0}]+/u', ' ', $s)); }
function lf_style($gs) { $v = array_values(array_filter($gs, function ($g) { return trim($g[4]) !== ''; })) ?: $gs; return ['sz' => round((float)lf_mode(array_map(function ($g) { return round($g[3] * 2) / 2; }, $v), 10), 1), 'b' => 2 * count(array_filter($v, function ($g) { return $g[6]; })) > count($v) ? 1 : 0, 'co' => (string)lf_mode(array_column($v, 5), '000000')]; }

/* 쪽 하나: 읽은 것($r, 좌표는 이미 왼쪽 위 기준) → 항목 목록 */
function lf_page_items($r, $W, $H, &$imgs, $doc) {
    $items = []; $hs = []; $vs = [];
    foreach ($r['lines'] as $l) { if (abs($l[1] - $l[3]) < 0.8) $hs[] = [($l[1] + $l[3]) / 2, min($l[0], $l[2]), max($l[0], $l[2]), $l[4], $l[5]]; elseif (abs($l[0] - $l[2]) < 0.8) $vs[] = [($l[0] + $l[2]) / 2, min($l[1], $l[3]), max($l[1], $l[3]), $l[4], $l[5]]; }
    $hs = lf_join($hs); $vs = lf_join($vs); $nh = count($hs); $nv = count($vs);
    // 서로 닿는 선끼리 한 덩어리
    $par = range(0, max(0, $nh + $nv - 1)); $find = function ($a) use (&$par) { while ($par[$a] !== $a) { $par[$a] = $par[$par[$a]]; $a = $par[$a]; } return $a; };
    foreach ($hs as $i => $h) foreach ($vs as $j => $v) if ($v[0] >= $h[1] - 2 && $v[0] <= $h[2] + 2 && $h[0] >= $v[1] - 2 && $h[0] <= $v[2] + 2) { $a = $find($i); $b = $find($nh + $j); if ($a !== $b) $par[$a] = $b; }
    $comp = []; foreach ($hs as $i => $h) $comp[$find($i)]['h'][] = $h; foreach ($vs as $j => $v) $comp[$find($nh + $j)]['v'][] = $v;
    $tables = [];
    foreach ($comp as $c) {
        $ch = $c['h'] ?? []; $cv = $c['v'] ?? [];
        if (count($ch) < 2 || count($cv) < 1) { foreach ($ch as $h) $items[] = ['t' => 'line', 'x0' => $h[1], 'y0' => $h[0], 'x1' => $h[2], 'y1' => $h[0], 'co' => $h[3], 'w' => max(0.3, min(3, $h[4]))]; foreach ($cv as $v) $items[] = ['t' => 'line', 'x0' => $v[0], 'y0' => $v[1], 'x1' => $v[0], 'y1' => $v[2], 'co' => $v[3], 'w' => max(0.3, min(3, $v[4]))]; continue; }
        $xs = lf_cluster(array_merge(array_column($cv, 0), [min(array_column($ch, 1)), max(array_column($ch, 2))]), 1.6); $ys = lf_cluster(array_merge(array_column($ch, 0), [min(array_column($cv, 1)), max(array_column($cv, 2))]), 1.6);
        $nc = count($xs) - 1; $nr = count($ys) - 1; if ($nc < 1 || $nr < 1) continue;
        $bc = (string)lf_mode(array_merge(array_column($ch, 3), array_column($cv, 3)), '000000'); $bw = (float)lf_mode(array_map(function ($l) { return round(max(0.3, min(3, $l[4])) * 4) / 4; }, array_merge($ch, $cv)), 0.5);
        if ($nc === 1 && $nr === 1 && $xs[1] - $xs[0] > 0.75 * $W && $ys[1] - $ys[0] > 0.75 * $H) { $items[] = ['t' => 'rect', 'x' => $xs[0], 'y' => $ys[0], 'w' => $xs[1] - $xs[0], 'h' => $ys[1] - $ys[0], 'fill' => '', 'stroke' => $bc, 'lw' => $bw, 'fix' => 1]; continue; } // 쪽 테두리
        $ev = []; $eh = []; // 세로 금 ev[x번호][줄], 가로 금 eh[y번호][칸]
        for ($i = 0; $i <= $nc; $i++) for ($j = 0; $j < $nr; $j++) { $len = 0; foreach ($cv as $v) if (abs($v[0] - $xs[$i]) < 1.7) $len += max(0, min($v[2], $ys[$j + 1]) - max($v[1], $ys[$j])); $ev[$i][$j] = $len >= 0.6 * ($ys[$j + 1] - $ys[$j]); }
        for ($j = 0; $j <= $nr; $j++) for ($i = 0; $i < $nc; $i++) { $len = 0; foreach ($ch as $h) if (abs($h[0] - $ys[$j]) < 1.7) $len += max(0, min($h[2], $xs[$i + 1]) - max($h[1], $xs[$i])); $eh[$j][$i] = $len >= 0.6 * ($xs[$i + 1] - $xs[$i]); }
        $gp = range(0, $nr * $nc - 1); $gf = function ($a) use (&$gp) { while ($gp[$a] !== $a) { $gp[$a] = $gp[$gp[$a]]; $a = $gp[$a]; } return $a; };
        for ($j = 0; $j < $nr; $j++) for ($i = 0; $i < $nc; $i++) { if ($i + 1 < $nc && !$ev[$i + 1][$j]) { $a = $gf($j * $nc + $i); $b = $gf($j * $nc + $i + 1); if ($a !== $b) $gp[$b] = $a; } if ($j + 1 < $nr && !$eh[$j + 1][$i]) { $a = $gf($j * $nc + $i); $b = $gf(($j + 1) * $nc + $i); if ($a !== $b) $gp[$b] = $a; } }
        $box = []; for ($j = 0; $j < $nr; $j++) for ($i = 0; $i < $nc; $i++) { $k = $gf($j * $nc + $i); if (!isset($box[$k])) $box[$k] = [$j, $i, $j, $i]; else $box[$k] = [min($box[$k][0], $j), min($box[$k][1], $i), max($box[$k][2], $j), max($box[$k][3], $i)]; }
        $cells = []; $own = array_fill(0, $nr, array_fill(0, $nc, -1));
        foreach ($box as $b) { [$r0, $c0, $r1, $c1] = $b; $side = function ($list) { return $list && 2 * count(array_filter($list)) >= count($list) ? 1 : 0; };
            $L = []; $R = []; for ($j = $r0; $j <= $r1; $j++) { $L[] = $ev[$c0][$j]; $R[] = $ev[$c1 + 1][$j]; } $T = []; $B = []; for ($i = $c0; $i <= $c1; $i++) { $T[] = $eh[$r0][$i]; $B[] = $eh[$r1 + 1][$i]; }
            $ci = count($cells); $cells[] = ['r' => $r0, 'c' => $c0, 'rs' => $r1 - $r0 + 1, 'cs' => $c1 - $c0 + 1, 'tx' => '', 'bd' => [$side($L), $side($T), $side($R), $side($B)], 'gl' => []];
            for ($j = $r0; $j <= $r1; $j++) for ($i = $c0; $i <= $c1; $i++) if ($own[$j][$i] < 0) $own[$j][$i] = $ci; }
        $tables[] = ['t' => 'tbl', 'x' => $xs, 'y' => $ys, 'cells' => $cells, 'own' => $own, 'bc' => $bc, 'bw' => $bw];
    }
    // 글자를 표 칸에 나눠 담음
    $free = [];
    foreach ($r['glyphs'] as $g) { $cx = ($g[0] + $g[1]) / 2; $cy = $g[2] - $g[3] * 0.3; $hit = false;
        foreach ($tables as $ti => $T) { if ($cx < $T['x'][0] - 1 || $cx > end($T['x']) + 1 || $cy < $T['y'][0] - 1 || $cy > end($T['y']) + 1) continue;
            $i = 0; $nc = count($T['x']) - 1; while ($i < $nc - 1 && $cx > $T['x'][$i + 1]) $i++; $j = 0; $nr = count($T['y']) - 1; while ($j < $nr - 1 && $cy > $T['y'][$j + 1]) $j++;
            $tables[$ti]['cells'][$T['own'][$j][$i]]['gl'][] = $g; $hit = true; break; }
        if (!$hit) $free[] = $g; }
    // 표 밖의 글: 줄 → 조각 (간격이 크거나 글자 모양이 바뀌면 나눔)
    $flines = [];
    foreach (lf_lines($free) as $l) { $segs = []; $cur = [];
        foreach ($l['g'] as $g) { if (trim($g[4]) === '') continue; // 빈칸 글자는 간격으로만 셈
            if ($cur) { $p = end($cur); if ($g[0] - $p[1] > max($g[3], $p[3]) * 1.0 || $g[5] !== $p[5] || abs($g[3] - $p[3]) > 0.6) { $segs[] = $cur; $cur = []; } } $cur[] = $g; }
        if ($cur) $segs[] = $cur; $o = [];
        foreach ($segs as $s) { $tx = lf_str($s); if ($tx === '') continue; $vis = array_values(array_filter($s, function ($g) { return trim($g[4]) !== ''; })); $o[] = ['x0' => $vis[0][0], 'x1' => end($vis)[1], 'tx' => $tx] + lf_style($s); }
        if ($o) $flines[] = ['y' => $l['y'], 's' => $o]; }
    // 선 없는 표: 같은 수의 조각이 세로로 맞춰 3줄 이상 이어지면 표로 봄 (점검 이력처럼 선 없이 줄만 맞춘 표)
    $n = count($flines); $used = [];
    for ($a = 0; $a < $n; $a++) { $k = count($flines[$a]['s']); if ($k < 2 || isset($used[$a])) continue; $b = $a;
        while ($b + 1 < $n && count($flines[$b + 1]['s']) === $k) { $ok = true; $pitch = $flines[$b + 1]['y'] - $flines[$b]['y']; if ($pitch > 3.2 * $flines[$b]['s'][0]['sz'] + 6) break;
            for ($q = 0; $q < $k; $q++) { $p0 = $flines[$a]['s'][$q]; $p1 = $flines[$b + 1]['s'][$q]; if (abs(($p0['x0'] + $p0['x1']) / 2 - ($p1['x0'] + $p1['x1']) / 2) > 30 && abs($p0['x0'] - $p1['x0']) > 6 && abs($p0['x1'] - $p1['x1']) > 6) $ok = false; if ($q + 1 < $k && $p1['x1'] > $flines[$a]['s'][$q + 1]['x0'] + 30) $ok = false; }
            if (!$ok) break; $b++; }
        if ($b - $a + 1 < 3) continue;
        $colL = []; $colR = []; for ($q = 0; $q < $k; $q++) { $colL[$q] = INF; $colR[$q] = -INF; for ($i = $a; $i <= $b; $i++) { $colL[$q] = min($colL[$q], $flines[$i]['s'][$q]['x0']); $colR[$q] = max($colR[$q], $flines[$i]['s'][$q]['x1']); } }
        $xs = [$colL[0] - 6]; for ($q = 0; $q + 1 < $k; $q++) $xs[] = ($colR[$q] + $colL[$q + 1]) / 2; $xs[] = $colR[$k - 1] + 6;
        // 머리줄 바탕색 네모가 열을 알려 주면 그 금을 씀
        $sz0 = $flines[$a]['s'][0]['sz']; $hy = $flines[$a]['y']; $fx = [];
        foreach ($r['fills'] as $f) if ($f[4] !== 'FFFFFF' && $f[1] <= $hy - $sz0 * 0.3 && $f[3] >= $hy - $sz0 * 0.3 && $f[3] - $f[1] < 4 * $sz0) { $fx[] = $f[0]; $fx[] = $f[2]; }
        if ($fx) { $fxs = lf_cluster($fx, 7); if (count($fxs) === $k + 1) { $good = true; for ($q = 0; $q < $k; $q++) if ($colL[$q] < $fxs[$q] - 2 || $colR[$q] > $fxs[$q + 1] + 2) $good = false; if ($good) $xs = $fxs; } }
        $ys = []; for ($i = $a; $i <= $b; $i++) { $top = $flines[$i]['y'] - 0.85 * $flines[$i]['s'][0]['sz']; $ys[] = $i === $a ? $top - 3 : ($flines[$i - 1]['y'] + 0.25 * $flines[$i - 1]['s'][0]['sz'] + $top) / 2; } $ys[] = $flines[$b]['y'] + 0.25 * $flines[$b]['s'][0]['sz'] + 3;
        $cells = []; $own = []; for ($i = $a; $i <= $b; $i++) { for ($q = 0; $q < $k; $q++) { $s = $flines[$i]['s'][$q]; $own[$i - $a][$q] = count($cells); $cells[] = ['r' => $i - $a, 'c' => $q, 'rs' => 1, 'cs' => 1, 'tx' => $s['tx'], 'bd' => [0, 0, 0, 0], 'pre' => $s + ['y' => $flines[$i]['y']]]; } $used[$i] = 1; }
        $tables[] = ['t' => 'tbl', 'x' => $xs, 'y' => $ys, 'cells' => $cells, 'own' => $own, 'bc' => 'FFFFFF', 'bw' => 0, 'open' => 1]; $a = $b;
    }
    foreach ($flines as $i => $l) { if (isset($used[$i])) continue; foreach ($l['s'] as $s) { $c = ($s['x0'] + $s['x1']) / 2; $items[] = ['t' => 'txt', 'x' => $s['x0'], 'y' => $l['y'] - 0.82 * $s['sz'], 'w' => $s['x1'] - $s['x0'], 'h' => $s['sz'] * 1.25, 'tx' => $s['tx'], 'sz' => $s['sz'], 'b' => $s['b'], 'co' => $s['co'], 'al' => abs($c - $W / 2) < 4 && $s['x0'] > $W * 0.12 ? 'c' : 'l']; } }
    // 칸의 글·모양
    $ratios = [];
    foreach ($tables as $ti => $T) { foreach ($T['cells'] as $ci => $c) {
        $x0 = $T['x'][$c['c']]; $x1 = $T['x'][$c['c'] + $c['cs']]; $y0 = $T['y'][$c['r']]; $y1 = $T['y'][$c['r'] + $c['rs']];
        if (isset($c['pre'])) { $p = $c['pre']; $L = $p['x0'] - $x0; $R = $x1 - $p['x1']; $c += ['sz' => $p['sz'], 'b' => $p['b'], 'co' => $p['co'], 'al' => abs($L - $R) <= max(3, 0.12 * ($x1 - $x0)) ? 'c' : ($R < $L ? 'r' : 'l'), 'va' => 'm', 'lh' => 0, 'pad' => max(1, min($L, $R))]; unset($c['pre']); }
        else { $gl = $c['gl']; unset($c['gl']);
            if (!$gl) $c += ['sz' => 0, 'b' => 0, 'co' => '000000', 'al' => 'l', 'va' => 'm', 'lh' => 0, 'pad' => 5];
            else { $ls = lf_lines($gl); $tx = []; $L = INF; $R = INF; $cen = true; $ws = [];
                foreach ($ls as $l) { $t = lf_str($l['g']); if ($t === '') continue; $tx[] = $t; $vis = array_values(array_filter($l['g'], function ($g) { return trim($g[4]) !== ''; })); $a = $vis[0][0] - $x0; $b = $x1 - end($vis)[1]; $L = min($L, $a); $R = min($R, $b); $ws[] = end($vis)[1] - $vis[0][0]; if (abs($a - $b) > max(2.5, 0.06 * ($x1 - $x0))) $cen = false; }
                $st = lf_style($gl); $nl = count($tx); $lh = $nl > 1 ? (end($ls)['y'] - $ls[0]['y']) / (count($ls) - 1) : 0; if ($lh > 0 && $st['sz'] > 0) $ratios[] = round($lh / $st['sz'], 2);
                $top = $ls[0]['y'] - 0.85 * $st['sz'] - $y0; $bot = $y1 - (end($ls)['y'] + 0.25 * $st['sz']);
                $c['tx'] = implode("\n", $tx); $c += $st + ['al' => $cen && $tx ? 'c' : ($R < $L - 1 ? 'r' : 'l'), 'va' => abs($top - $bot) <= max(3, 0.15 * ($y1 - $y0)) ? 'm' : ($top < $bot ? 't' : 'b'), 'lh' => round($lh, 2), 'pad' => round(max(1, min(12, is_finite($L) ? min($L, $R) : 5)), 1)]; } }
        $c['bg'] = ''; $tables[$ti]['cells'][$ci] = $c; } }
    // 칠한 네모: 표 칸의 바탕색이거나 따로 있는 네모
    $rects = [];
    foreach ($r['fills'] as $f) { if ($f[2] - $f[0] < 2 || $f[3] - $f[1] < 2) continue; $cx = ($f[0] + $f[2]) / 2; $cy = ($f[1] + $f[3]) / 2; $hit = false;
        foreach ($tables as $ti => $T) { if ($cx < $T['x'][0] || $cx > end($T['x']) || $cy < $T['y'][0] || $cy > end($T['y'])) continue;
            $i = 0; $nc = count($T['x']) - 1; while ($i < $nc - 1 && $cx > $T['x'][$i + 1]) $i++; $j = 0; $nr = count($T['y']) - 1; while ($j < $nr - 1 && $cy > $T['y'][$j + 1]) $j++; $ci = $T['own'][$j][$i]; $c = $T['cells'][$ci];
            $cw = $T['x'][$c['c'] + $c['cs']] - $T['x'][$c['c']]; $chh = $T['y'][$c['r'] + $c['rs']] - $T['y'][$c['r']];
            if (($f[2] - $f[0]) >= 0.55 * $cw && ($f[3] - $f[1]) >= 0.45 * min($chh, 40)) $tables[$ti]['cells'][$ci]['bg'] = $f[4] === 'FFFFFF' ? '' : $f[4]; $hit = true; break; }
        if ($hit || $f[4] === 'FFFFFF') continue; $in = false;
        foreach ($rects as $q) if ($q['fill'] === $f[4] && $f[0] >= $q['x'] - 1 && $f[2] <= $q['x'] + $q['w'] + 1 && $f[1] >= $q['y'] - 1 && $f[3] <= $q['y'] + $q['h'] + 1) $in = true;
        if (!$in) $rects[] = ['t' => 'rect', 'x' => $f[0], 'y' => $f[1], 'w' => $f[2] - $f[0], 'h' => $f[3] - $f[1], 'fill' => $f[4], 'stroke' => '', 'lw' => 0]; }
    // 빈 껍데기 칸(표 바깥 여백)은 버림, 표 정리
    foreach ($tables as $T) { unset($T['own']); $T['cells'] = array_values(array_filter($T['cells'], function ($c) { return $c['tx'] !== '' || $c['bg'] !== '' || array_sum($c['bd']) >= 2; })); if ($T['cells']) $items[] = $T; }
    foreach ($rects as $q) $items[] = $q;
    // 그림
    foreach ($r['images'] as $im) { if (!$im[4] || $im[2] - $im[0] < 3 || $im[3] - $im[1] < 3) continue; if (!isset($imgs[$im[4]])) $imgs[$im[4]] = pr_image($doc, $im[4]) ?: false; if ($imgs[$im[4]]) $items[] = ['t' => 'img', 'x' => $im[0], 'y' => $im[1], 'w' => $im[2] - $im[0], 'h' => $im[3] - $im[1], 'src' => $im[4]]; }
    return [$items, $ratios];
}

/* PDF → 배치. $imgDir 에 그림 파일을 씀 (없으면 그림은 뺌) */
function lf_from_pdf($bytes, $imgDir = null) {
    $doc = new PrDoc($bytes); if ($doc->encrypted) throw new Exception('암호가 걸린 PDF 는 읽을 수 없습니다. 암호를 풀어 다시 저장한 파일을 올려 주세요.');
    $pages = []; $imgs = []; $ratios = []; $chars = 0;
    foreach ($doc->pages() as $pn => $pg) {
        if ($pn >= 60) break; $r = pr_page($doc, $pg); [$bx0, $by0, $bx1, $by1] = $pg['box']; $W = $bx1 - $bx0; $H = $by1 - $by0; if ($W < 50 || $H < 50) continue;
        if ($r === null) { $pages[] = ['w' => $W, 'h' => $H, 'items' => []]; continue; }
        foreach ($r['glyphs'] as $i => $g) { $r['glyphs'][$i][0] = $g[0] - $bx0; $r['glyphs'][$i][1] = $g[1] - $bx0; $r['glyphs'][$i][2] = $by1 - $g[2]; if (trim($g[4]) !== '') $chars++; }
        foreach ($r['lines'] as $i => $l) $r['lines'][$i] = [$l[0] - $bx0, $by1 - $l[3], $l[2] - $bx0, $by1 - $l[1], $l[4], $l[5]];
        foreach ($r['fills'] as $i => $f) $r['fills'][$i] = [$f[0] - $bx0, $by1 - $f[3], $f[2] - $bx0, $by1 - $f[1], $f[4]];
        foreach ($r['images'] as $i => $m) $r['images'][$i] = [$m[0] - $bx0, $by1 - $m[3], $m[2] - $bx0, $by1 - $m[1], $m[4]];
        [$items, $rt] = lf_page_items($r, $W, $H, $imgs, $doc); $ratios = array_merge($ratios, $rt);
        $pages[] = ['w' => round($W, 2), 'h' => round($H, 2), 'items' => $items];
    }
    if (!$pages) throw new Exception('PDF 에서 쪽을 찾지 못했습니다.');
    if ($chars < 5) throw new Exception('이 PDF 에는 글 정보가 없습니다 (스캔·사진으로 만든 PDF).');
    $L = ['v' => LF_V, 'lh' => $ratios ? (float)lf_mode($ratios, 1.35) : 1.35, 'pages' => $pages, 'imgs' => []];
    foreach ($imgs as $num => $im) { if (!$im || !$imgDir) continue; if (!is_dir($imgDir)) @mkdir($imgDir, 0755, true); $name = "img$num." . $im[0]; if (@file_put_contents("$imgDir/$name", $im[1]) !== false) $L['imgs'][(string)$num] = ['f' => $name, 'w' => $im[2], 'h' => $im[3]]; }
    return lf_tidy($L);
}
/* 정리: 읽는 순서로 놓고, 번호를 붙이고, 머리말·바닥글·쪽 번호·서명 그림을 가려냄 */
function lf_tidy($L) {
    $np = count($L['pages']);
    foreach ($L['pages'] as $pi => $P) {
        $items = $P['items']; $H = $P['h'];
        $top = function ($it) { return $it['t'] === 'tbl' ? $it['y'][0] : ($it['t'] === 'line' ? min($it['y0'], $it['y1']) : $it['y']); }; $left = function ($it) { return $it['t'] === 'tbl' ? $it['x'][0] : ($it['t'] === 'line' ? min($it['x0'], $it['x1']) : $it['x']); };
        usort($items, function ($a, $b) use ($top, $left) { $d = $top($a) - $top($b); return abs($d) > 2 ? ($d < 0 ? -1 : 1) : ($left($a) <=> $left($b)); });
        $tn = 0; $pn = 0;
        foreach ($items as $i => $it) {
            $y = $top($it); $bot = $it['t'] === 'tbl' ? end($it['y']) : ($it['t'] === 'line' ? max($it['y0'], $it['y1']) : $it['y'] + $it['h']);
            if ($it['t'] !== 'tbl' && empty($it['fix']) && ($bot < $H * 0.085 || $y > $H * 0.915)) $items[$i]['fix'] = 1;
            if ($it['t'] === 'tbl') { $items[$i]['id'] = 't' . $tn++; foreach ($it['cells'] as $ci => $c) foreach (['sz', 'lh', 'pad'] as $k) $items[$i]['cells'][$ci][$k] = round($c[$k], 2); foreach (['x', 'y'] as $k) $items[$i][$k] = array_map(function ($v) { return round($v, 2); }, $it[$k]); }
            elseif ($it['t'] === 'txt') { $items[$i]['id'] = 'p' . $pn++;
                if (!empty($items[$i]['fix']) && $np > 1 && preg_match('/^(.*?)(\d{1,3})(\s*(?:쪽|page|\/\s*\d+)?\s*)$/iu', $it['tx'], $m) && (int)$m[2] === $pi + 1 && !preg_match('/\d$/', $m[1])) $items[$i]['tx'] = $m[1] . '{{page}}' . $m[3]; }
            if ($it['t'] !== 'tbl') foreach ($items[$i] as $k => $v) if (is_float($v)) $items[$i][$k] = round($v, 2);
        }
        // 서명란의 그림(견본에 찍힌 서명)은 새 보고서에 옮기지 않음
        foreach ($items as $i => $it) { if ($it['t'] !== 'img') continue; foreach ($items as $T) { if ($T['t'] !== 'tbl' || $it['x'] + $it['w'] / 2 < $T['x'][0] || $it['x'] + $it['w'] / 2 > end($T['x']) || $it['y'] + $it['h'] / 2 < $T['y'][0] || $it['y'] + $it['h'] / 2 > end($T['y'])) continue;
            foreach ($T['cells'] as $c) if (preg_match('/확\s*인|서\s*명|sign|승\s*인|작업자|점검자|담당/iu', $c['tx'])) { $items[$i]['sig'] = 1; break; } } }
        $L['pages'][$pi]['items'] = array_values($items);
    }
    return $L;
}

/* ───────── 그리기 공통 ───────── */
/* 칸 안의 글을 줄로 나눔: [줄들, 글자 크기, 줄 높이]. $mw = 글자 폭 재는 함수(글, 크기, 굵게) */
function lf_cell_lines($tx, $w, $h, $sz, $b, $lh, $mw) {
    $tx = (string)$tx; if ($tx === '' || $sz <= 0) return [[], $sz, $lh];
    $wrap = function ($size) use ($tx, $w, $b, $mw) { $out = [];
        foreach (explode("\n", $tx) as $para) { if ($para === '') { $out[] = ''; continue; } $line = ''; 
            foreach (preg_split('/(\s+)/u', $para, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $tok) {
                if ($mw($line . $tok, $size, $b) <= $w || $line === '') { if ($mw($tok, $size, $b) > $w && $line === '') { foreach (preg_split('//u', $tok, -1, PREG_SPLIT_NO_EMPTY) as $ch) { if ($line !== '' && $mw($line . $ch, $size, $b) > $w) { $out[] = $line; $line = ''; } $line .= $ch; } } else $line .= $tok; }
                else { $out[] = rtrim($line); $line = ltrim($tok); if ($mw($line, $size, $b) > $w) { $t = $line; $line = ''; foreach (preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) as $ch) { if ($line !== '' && $mw($line . $ch, $size, $b) > $w) { $out[] = $line; $line = ''; } $line .= $ch; } } } }
            $out[] = rtrim($line); }
        return $out; };
    $lines = $wrap($sz); $exp = substr_count($tx, "\n") + 1;
    if (count($lines) > $exp) { $mx = 0; foreach (explode("\n", $tx) as $p) $mx = max($mx, $mw($p, $sz, $b)); if ($mx > 0 && $w / $mx >= 0.78) { $sz = floor($sz * $w / $mx * 20) / 20; $lines = $wrap($sz); } } // 조금 넘치면 글자를 살짝 줄여 한 줄에
    $n = count($lines); if ($h > 0 && $n * $lh > $h && $n > 0) $lh = max($sz * 1.12, $h / $n);
    return [$lines, $sz, $lh];
}
function lf_img_path($L, $src) { $m = $L['imgs'][(string)$src] ?? null; if (!$m || empty($L['dir'])) return null; $p = $L['dir'] . '/' . $m['f']; return is_file($p) ? $p : null; }

/* ───────── 화면용 그림(SVG): 양식 목록·고르기·편집 화면의 썸네일을 원본 모양 그대로 (2026-12-11 "그대로 만든거냐") ─────────
   글자 폭은 어림셈(전각 1, 반각 0.55)이라 실제 PDF 와 줄바꿈이 조금 다를 수 있음. 그림은 data: 로 넣음(<img> 안의 SVG 는 밖의 파일을 못 읽음) */
function lf_svg($L, $pi = 0) {
    $P = $L['pages'][$pi] ?? null; if (!$P) return '';
    $e = function ($t) { return htmlspecialchars((string)$t, ENT_QUOTES | ENT_XML1, 'UTF-8'); };
    $mw = function ($t, $sz) { $w = 0; foreach (preg_split('//u', (string)$t, -1, PREG_SPLIT_NO_EMPTY) as $ch) $w += strlen($ch) > 1 ? 1.0 : 0.55; return $w * $sz; };
    $col = function ($c, $d = '000000') { $c = preg_replace('/[^0-9A-Fa-f]/', '', (string)$c); return '#' . (strlen($c) === 6 ? $c : $d); };
    $txt = function ($x, $y, $t, $sz, $b, $co, $al = 'l', $w = 0) use ($e, $col) {
        $a = $al === 'c' ? ' text-anchor="middle"' : ($al === 'r' ? ' text-anchor="end"' : ''); $xx = $al === 'c' ? $x + $w / 2 : ($al === 'r' ? $x + $w : $x);
        return '<text x="' . round($xx, 1) . '" y="' . round($y + $sz * 0.88, 1) . '" font-size="' . round($sz, 1) . '"' . ($b ? ' font-weight="700"' : '') . ' fill="' . $col($co) . '"' . $a . '>' . $e($t) . '</text>'; };
    $o = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . round($P['w'], 1) . ' ' . round($P['h'], 1) . '" font-family="Pretendard, \'Malgun Gothic\', sans-serif"><rect width="100%" height="100%" fill="#fff"/>';
    foreach ($P['items'] as $it) if ($it['t'] === 'rect') $o .= '<rect x="' . round($it['x'], 1) . '" y="' . round($it['y'], 1) . '" width="' . round($it['w'], 1) . '" height="' . round($it['h'], 1) . '" fill="' . ($it['fill'] !== '' ? $col($it['fill']) : 'none') . '"' . ($it['stroke'] !== '' ? ' stroke="' . $col($it['stroke']) . '" stroke-width="' . max(0.3, (float)$it['lw']) . '"' : '') . '/>';
    foreach ($P['items'] as $it) { if ($it['t'] !== 'tbl') continue; $X = $it['x']; $Y = $it['y'];
        foreach ($it['cells'] as $c) { $x0 = $X[$c['c']]; $x1 = $X[$c['c'] + $c['cs']]; $y0 = $Y[$c['r']]; $y1 = $Y[$c['r'] + $c['rs']];
            if ($c['bg'] !== '') $o .= '<rect x="' . round($x0, 1) . '" y="' . round($y0, 1) . '" width="' . round($x1 - $x0, 1) . '" height="' . round($y1 - $y0, 1) . '" fill="' . $col($c['bg']) . '"/>';
            if ($c['tx'] !== '' && $c['sz'] > 0) { $pad = min(max(2, $c['pad']), 8);
                [$lines, $sz, $lh] = lf_cell_lines($c['tx'], max(4, $x1 - $x0 - 2 * $pad), $y1 - $y0, $c['sz'], $c['b'], $c['lh'] ?: $c['sz'] * $L['lh'], function ($t, $z) use ($mw) { return $mw($t, $z); });
                $bh = count($lines) * $lh; $ty = $c['va'] === 't' ? $y0 + 1.5 : ($c['va'] === 'b' ? $y1 - $bh - 1.5 : $y0 + ($y1 - $y0 - $bh) / 2);
                foreach ($lines as $i => $ln) $o .= $txt($c['al'] === 'l' ? $x0 + $pad : $x0, $ty + $i * $lh + ($lh - $sz) / 2, $ln, $sz, $c['b'], $c['co'], $c['al'], $c['al'] === 'r' ? $x1 - $x0 - $pad : $x1 - $x0); } }
        if ($it['bw'] > 0) foreach ($it['cells'] as $c) { $x0 = $X[$c['c']]; $x1 = $X[$c['c'] + $c['cs']]; $y0 = $Y[$c['r']]; $y1 = $Y[$c['r'] + $c['rs']]; $st = ' stroke="' . $col($it['bc']) . '" stroke-width="' . max(0.3, $it['bw']) . '"/>';
            foreach ([[0, $x0, $y0, $x0, $y1], [2, $x1, $y0, $x1, $y1], [1, $x0, $y0, $x1, $y0], [3, $x0, $y1, $x1, $y1]] as [$k, $a, $b2, $c2, $d]) if ($c['bd'][$k]) $o .= '<line x1="' . round($a, 1) . '" y1="' . round($b2, 1) . '" x2="' . round($c2, 1) . '" y2="' . round($d, 1) . '"' . $st; }
    }
    foreach ($P['items'] as $it) if ($it['t'] === 'line') $o .= '<line x1="' . round($it['x0'], 1) . '" y1="' . round($it['y0'], 1) . '" x2="' . round($it['x1'], 1) . '" y2="' . round($it['y1'], 1) . '" stroke="' . $col($it['co']) . '" stroke-width="' . max(0.3, (float)$it['w']) . '"/>';
    foreach ($P['items'] as $it) if ($it['t'] === 'img' && empty($it['sig']) && ($ip = lf_img_path($L, $it['src'])) && filesize($ip) < 600000) {
        $mt = strtolower(pathinfo($ip, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg';
        $o .= '<image x="' . round($it['x'], 1) . '" y="' . round($it['y'], 1) . '" width="' . round($it['w'], 1) . '" height="' . round($it['h'], 1) . '" preserveAspectRatio="none" href="data:' . $mt . ';base64,' . base64_encode((string)file_get_contents($ip)) . '"/>'; }
    foreach ($P['items'] as $it) { if ($it['t'] !== 'txt' || $it['tx'] === '') continue; $lh = $it['sz'] * $L['lh'];
        foreach (explode("\n", $it['tx']) as $i => $ln) $o .= $txt($it['x'], $it['y'] + $i * $lh, $ln, $it['sz'], $it['b'], $it['co'], $it['al'], $it['w']); }
    return $o . '</svg>';
}

/* ───────── PDF ───────── */
function lf_pdf($L, $path, $title = '') {
    $pdf = new Pdf(); $pdf->W = $L['pages'][0]['w']; $pdf->H = $L['pages'][0]['h']; $mw = function ($s, $size, $b) use ($pdf) { return $pdf->width($s, $size, (bool)$b); };
    foreach ($L['pages'] as $P) {
        $pdf->addPage();
        foreach ($P['items'] as $it) if ($it['t'] === 'rect') $pdf->rect($it['x'], $it['y'], $it['w'], $it['h'], $it['fill'] ?: null, $it['stroke'] ?: null, max(0.3, (float)$it['lw']));
        foreach ($P['items'] as $it) { if ($it['t'] !== 'tbl') continue; $X = $it['x']; $Y = $it['y'];
            foreach ($it['cells'] as $c) if ($c['bg'] !== '') $pdf->rect($X[$c['c']], $Y[$c['r']], $X[$c['c'] + $c['cs']] - $X[$c['c']], $Y[$c['r'] + $c['rs']] - $Y[$c['r']], $c['bg']);
            foreach ($it['cells'] as $c) { $x0 = $X[$c['c']]; $x1 = $X[$c['c'] + $c['cs']]; $y0 = $Y[$c['r']]; $y1 = $Y[$c['r'] + $c['rs']];
                if ($c['tx'] !== '' && $c['sz'] > 0) { $pad = min(max(2, $c['pad']), 8); if ($mw($c['tx'], $c['sz'], $c['b']) > $x1 - $x0 - 2 * $pad) $pad = min($pad, 3); [$lines, $sz, $lh] = lf_cell_lines($c['tx'], $x1 - $x0 - 2 * $pad, $y1 - $y0, $c['sz'], $c['b'], $c['lh'] ?: $c['sz'] * $L['lh'], $mw);
                    $n = count($lines); $bh = $n * $lh; $ty = $c['va'] === 't' ? $y0 + 1.5 : ($c['va'] === 'b' ? $y1 - $bh - 1.5 : $y0 + ($y1 - $y0 - $bh) / 2);
                    foreach ($lines as $i => $ln) { $yy = $ty + $i * $lh + ($lh - $sz) / 2 - $sz * 0.04; if ($c['al'] === 'c') $pdf->text($x0, $yy, $ln, $sz, (bool)$c['b'], $c['co'], 'c', $x1 - $x0); elseif ($c['al'] === 'r') $pdf->text($x0, $yy, $ln, $sz, (bool)$c['b'], $c['co'], 'r', $x1 - $x0 - $pad); else $pdf->text($x0 + $pad, $yy, $ln, $sz, (bool)$c['b'], $c['co']); } }
            }
            if ($it['bw'] > 0) foreach ($it['cells'] as $c) { $x0 = $X[$c['c']]; $x1 = $X[$c['c'] + $c['cs']]; $y0 = $Y[$c['r']]; $y1 = $Y[$c['r'] + $c['rs']]; $bw = max(0.3, $it['bw']);
                if ($c['bd'][0]) $pdf->line($x0, $y0, $x0, $y1, $it['bc'], $bw); if ($c['bd'][2]) $pdf->line($x1, $y0, $x1, $y1, $it['bc'], $bw); if ($c['bd'][1]) $pdf->line($x0, $y0, $x1, $y0, $it['bc'], $bw); if ($c['bd'][3]) $pdf->line($x0, $y1, $x1, $y1, $it['bc'], $bw); }
        }
        foreach ($P['items'] as $it) if ($it['t'] === 'line') $pdf->line($it['x0'], $it['y0'], $it['x1'], $it['y1'], $it['co'], max(0.3, (float)$it['w']));
        foreach ($P['items'] as $it) if ($it['t'] === 'img' && empty($it['sig']) && ($ip = lf_img_path($L, $it['src']))) $pdf->image($ip, $it['x'], $it['y'], $it['w'], $it['h']);
        foreach ($P['items'] as $it) { if ($it['t'] !== 'txt' || $it['tx'] === '') continue; $lh = $it['sz'] * $L['lh'];
            foreach (explode("\n", $it['tx']) as $i => $ln) { if ($it['al'] === 'c') $pdf->text($it['x'], $it['y'] + $i * $lh, $ln, $it['sz'], (bool)$it['b'], $it['co'], 'c', $it['w']); elseif ($it['al'] === 'r') $pdf->text($it['x'], $it['y'] + $i * $lh, $ln, $it['sz'], (bool)$it['b'], $it['co'], 'r', $it['w']); else $pdf->text($it['x'], $it['y'] + $i * $lh, $ln, $it['sz'], (bool)$it['b'], $it['co']); } }
    }
    if (@file_put_contents($path, $pdf->output()) === false) throw new Exception('PDF 파일을 쓸 수 없습니다.');
}

/* ───────── PPT (쪽마다 슬라이드 한 장, 표는 진짜 표) ───────── */
function lf_pptx($L, $path, $title = '') {
    $E = 12700; $P0 = $L['pages'][0]; $pp = new Pptx((int)round($P0['w'] * $E), (int)round($P0['h'] * $E));
    $paras = function ($tx, $sz, $b, $co, $al) { $o = ''; foreach (explode("\n", (string)$tx) as $ln) $o .= para_xml($ln, $sz, (bool)$b, $co, $al, 1.0); return $o; };
    $ln = function ($tag, $on, $co, $w) use ($E) { return $on && $w > 0 ? "<a:$tag w=\"" . (int)round(max(0.25, $w) * $E) . '" cap="flat" cmpd="sng" algn="ctr"><a:solidFill><a:srgbClr val="' . $co . '"/></a:solidFill><a:prstDash val="solid"/></a:' . $tag . '>' : "<a:$tag w=\"0\"><a:noFill/></a:$tag>"; };
    foreach ($L['pages'] as $P) {
        $s = $pp->slide();
        foreach ($P['items'] as $it) { if ($it['t'] !== 'rect') continue; $id = $s->nid();
            $s->add('<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="Shape ' . $id . '"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr><p:spPr>' . xfrm($it['x'] * $E, $it['y'] * $E, $it['w'] * $E, $it['h'] * $E) . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
                . ($it['fill'] !== '' ? '<a:solidFill><a:srgbClr val="' . $it['fill'] . '"/></a:solidFill>' : '<a:noFill/>') . ($it['stroke'] !== '' ? '<a:ln w="' . (int)round(max(0.25, (float)$it['lw']) * $E) . '"><a:solidFill><a:srgbClr val="' . $it['stroke'] . '"/></a:solidFill></a:ln>' : '<a:ln><a:noFill/></a:ln>')
                . '</p:spPr><p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:endParaRPr lang="ko-KR" sz="100"/></a:p></p:txBody></p:sp>'); }
        foreach ($P['items'] as $it) { if ($it['t'] !== 'tbl') continue; $X = $it['x']; $Y = $it['y']; $nc = count($X) - 1; $nr = count($Y) - 1; $own = [];
            foreach ($it['cells'] as $ci => $c) for ($j = $c['r']; $j < $c['r'] + $c['rs']; $j++) for ($i = $c['c']; $i < $c['c'] + $c['cs']; $i++) $own[$j][$i] = $ci;
            $grid = ''; $wsum = 0; for ($i = 0; $i < $nc; $i++) { $w = (int)round(($X[$i + 1] - $X[$i]) * $E); $wsum += $w; $grid .= '<a:gridCol w="' . $w . '"/>'; }
            $trs = ''; $hsum = 0; $empty = '<a:txBody><a:bodyPr/><a:lstStyle/><a:p><a:endParaRPr lang="ko-KR" sz="100"/></a:p></a:txBody>'; $none = '<a:tcPr marL="0" marR="0" marT="0" marB="0">' . $ln('lnL', 0, '', 0) . $ln('lnR', 0, '', 0) . $ln('lnT', 0, '', 0) . $ln('lnB', 0, '', 0) . '<a:noFill/></a:tcPr>';
            for ($j = 0; $j < $nr; $j++) { $h = (int)round(($Y[$j + 1] - $Y[$j]) * $E); $hsum += $h; $tcs = '';
                for ($i = 0; $i < $nc; $i++) {
                    if (!isset($own[$j][$i])) { $tcs .= '<a:tc>' . $empty . $none . '</a:tc>'; continue; }
                    $c = $it['cells'][$own[$j][$i]]; $first = $c['r'] === $j && $c['c'] === $i;
                    $pad = (int)round(min(max(1, $c['pad'] ?? 3), 4) * $E); $pr = '<a:tcPr marL="' . $pad . '" marR="' . $pad . '" marT="0" marB="0" anchor="' . anchor_of($c['va'] ?? 'm') . '">' . $ln('lnL', $c['bd'][0], $it['bc'], $it['bw']) . $ln('lnR', $c['bd'][2], $it['bc'], $it['bw']) . $ln('lnT', $c['bd'][1], $it['bc'], $it['bw']) . $ln('lnB', $c['bd'][3], $it['bc'], $it['bw'])
                        . ($c['bg'] !== '' ? '<a:solidFill><a:srgbClr val="' . $c['bg'] . '"/></a:solidFill>' : '<a:noFill/>') . '</a:tcPr>';
                    if ($first) $tcs .= '<a:tc' . ($c['cs'] > 1 ? ' gridSpan="' . $c['cs'] . '"' : '') . ($c['rs'] > 1 ? ' rowSpan="' . $c['rs'] . '"' : '') . '><a:txBody><a:bodyPr/><a:lstStyle/>' . ($c['tx'] !== '' && $c['sz'] > 0 ? $paras($c['tx'], $c['sz'], $c['b'], $c['co'], $c['al']) : '<a:p><a:endParaRPr lang="ko-KR" sz="' . (int)(max(1, $c['sz'] ?: 1) * 100) . '"/></a:p>') . '</a:txBody>' . $pr . '</a:tc>';
                    else $tcs .= '<a:tc' . ($c['c'] === $i && $c['cs'] > 1 ? ' gridSpan="' . $c['cs'] . '"' : '') . ($c['c'] !== $i ? ' hMerge="1"' : '') . ($c['r'] !== $j ? ' vMerge="1"' : '') . '>' . $empty . $pr . '</a:tc>';
                }
                $trs .= '<a:tr h="' . $h . '">' . $tcs . '</a:tr>'; }
            $id = $s->nid();
            $s->add('<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="' . $id . '" name="Table ' . $id . '"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>'
                . '<p:xfrm><a:off x="' . (int)round($X[0] * $E) . '" y="' . (int)round($Y[0] * $E) . '"/><a:ext cx="' . $wsum . '" cy="' . $hsum . '"/></p:xfrm><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table">'
                . '<a:tbl><a:tblPr/><a:tblGrid>' . $grid . '</a:tblGrid>' . $trs . '</a:tbl></a:graphicData></a:graphic></p:graphicFrame>'); }
        foreach ($P['items'] as $it) if ($it['t'] === 'line') k_line($s, $it['x0'] * $E, $it['y0'] * $E, $it['x1'] * $E, $it['y1'] * $E, $it['co'], max(0.25, (float)$it['w']));
        foreach ($P['items'] as $it) { if ($it['t'] !== 'img' || !empty($it['sig']) || !($ip = lf_img_path($L, $it['src']))) continue; $name = $pp->media($ip); $rid = 'rId' . (count($s->rels) + 2); $s->rels[$rid] = "../media/$name"; $id = $s->nid();
            $s->add('<p:pic><p:nvPicPr><p:cNvPr id="' . $id . '" name="Picture ' . $id . '"/><p:cNvPicPr/><p:nvPr/></p:nvPicPr><p:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></p:blipFill><p:spPr>' . xfrm($it['x'] * $E, $it['y'] * $E, $it['w'] * $E, $it['h'] * $E) . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>'); }
        foreach ($P['items'] as $it) { if ($it['t'] !== 'txt' || $it['tx'] === '') continue; $id = $s->nid(); $n = substr_count($it['tx'], "\n") + 1;
            $s->add('<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="Text ' . $id . '"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr><p:spPr>' . xfrm($it['x'] * $E, ($it['y'] - 0.22 * $it['sz']) * $E, max(4, $it['w']) * $E, $it['sz'] * 1.4 * $n * $E)
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/></p:spPr><p:txBody><a:bodyPr wrap="none" lIns="0" tIns="0" rIns="0" bIns="0" anchor="t"><a:noAutofit/></a:bodyPr><a:lstStyle/>' . $paras($it['tx'], $it['sz'], $it['b'], $it['co'], $it['al']) . '</p:txBody></p:sp>'); }
    }
    if (property_exists($pp, 'title')) $pp->title = $title;
    $pp->save($path);
}

/* ───────── 엑셀 (쪽마다 시트 한 장, 표의 칸·병합·바탕색·테두리 그대로) ───────── */
function lf_xstyle($st, $o) {
    $f = $st->font($o['sz'] ?: 10, !empty($o['b']), $o['co'] ?: '000000'); $add = function (&$arr, $x) { $k = array_search($x, $arr, true); if ($k === false) { $arr[] = $x; $k = count($arr) - 1; } return $k; };
    $fi = !empty($o['bg']) ? $add($st->fills, '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $o['bg'] . '"/><bgColor indexed="64"/></patternFill></fill>') : 0;
    $bd = $o['bd'] ?? [0, 0, 0, 0]; $bx = ''; foreach (['left' => 0, 'right' => 2, 'top' => 1, 'bottom' => 3] as $e => $i) $bx .= $bd[$i] ? "<$e style=\"" . (($o['bw'] ?? 0.5) >= 1.2 ? 'medium' : 'thin') . "\"><color rgb=\"FF" . ($o['bc'] ?? '000000') . "\"/></$e>" : "<$e/>";
    $b = array_sum($bd) ? $add($st->borders, '<border>' . $bx . '<diagonal/></border>') : 0;
    $al = '<alignment horizontal="' . (['l' => 'left', 'c' => 'center', 'r' => 'right'][$o['al'] ?? 'l']) . '" vertical="' . (['t' => 'top', 'm' => 'center', 'b' => 'bottom'][$o['va'] ?? 'm']) . '"' . (!empty($o['wrap']) ? ' wrapText="1"' : '') . '/>';
    return $add($st->xfs, '<xf numFmtId="0" fontId="' . $f . '" fillId="' . $fi . '" borderId="' . $b . '" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">' . $al . '</xf>');
}
function lf_xlsx($L, $path, $title = '') {
    $x = new Xlsx(); $x->title = $title; $np = count($L['pages']);
    foreach ($L['pages'] as $pi => $P) {
        $ws = $x->sheet(($pi + 1) . '쪽'); $xs = [0, $P['w']]; $ys = [0, $P['h']];
        foreach ($P['items'] as $it) {
            if ($it['t'] === 'tbl') { $xs = array_merge($xs, $it['x']); $ys = array_merge($ys, $it['y']); }
            elseif ($it['t'] === 'txt') { if ($it['tx'] === '') continue; $ys[] = $it['y'] - 1; $ys[] = $it['y'] + $it['sz'] * 1.35 * (substr_count($it['tx'], "\n") + 1); if ($it['al'] !== 'c') $xs[] = $it['x']; }
            elseif ($it['t'] === 'rect' && $it['fill'] !== '') { $xs[] = $it['x']; $xs[] = $it['x'] + $it['w']; $ys[] = $it['y']; $ys[] = $it['y'] + $it['h']; }
            elseif ($it['t'] === 'line' && abs($it['y0'] - $it['y1']) < 1) { $ys[] = $it['y0']; $xs[] = $it['x0']; $xs[] = $it['x1']; }
            elseif ($it['t'] === 'img' && empty($it['sig'])) { $xs[] = $it['x']; $ys[] = $it['y']; }
        }
        $xs = lf_cluster(array_filter($xs, function ($v) use ($P) { return $v >= 0 && $v <= $P['w']; }), 3.5); $ys = lf_cluster(array_filter($ys, function ($v) use ($P) { return $v >= 0 && $v <= $P['h']; }), 3);
        $nc = count($xs) - 1; $nr = count($ys) - 1; $col = function ($v) use ($xs, $nc) { $i = lf_near($v, $xs, 3.6); if ($i >= 0) return min($nc, $i + 1); for ($i = 0; $i < $nc; $i++) if ($v < $xs[$i + 1]) return $i + 1; return $nc; }; $row = function ($v) use ($ys, $nr) { $i = lf_near($v, $ys, 3.1); if ($i >= 0) return min($nr, $i + 1); for ($i = 0; $i < $nr; $i++) if ($v < $ys[$i + 1]) return $i + 1; return $nr; };
        for ($i = 0; $i < $nc; $i++) $ws->widths[$i + 1] = round(max(0.3, ($xs[$i + 1] - $xs[$i]) / 5.4), 2); for ($j = 0; $j < $nr; $j++) $ws->heights[$j + 1] = round(max(1, min(409, $ys[$j + 1] - $ys[$j])), 2);
        $G = []; $V = []; $put = function ($r, $c, $o) use (&$G) { $G[$r][$c] = $o + ($G[$r][$c] ?? []); };
        foreach ($P['items'] as $it) { if ($it['t'] !== 'rect' || $it['fill'] === '') continue; for ($r = $row($it['y']); $r < max($row($it['y']) + 1, $row($it['y'] + $it['h'])); $r++) for ($c = $col($it['x']); $c < max($col($it['x']) + 1, $col($it['x'] + $it['w'])); $c++) $put($r, $c, ['bg' => $it['fill']]); }
        foreach ($P['items'] as $it) { if ($it['t'] !== 'line' || abs($it['y0'] - $it['y1']) >= 1) continue; $r = $row($it['y0']); for ($c = $col(min($it['x0'], $it['x1'])); $c < $col(max($it['x0'], $it['x1'])); $c++) { $o = $G[$r][$c] ?? []; $bd = $o['bd'] ?? [0, 0, 0, 0]; $bd[1] = 1; $G[$r][$c] = ['bd' => $bd, 'bc' => $it['co'], 'bw' => $it['w']] + $o; } }
        foreach ($P['items'] as $it) { if ($it['t'] !== 'tbl') continue;
            foreach ($it['cells'] as $c) { $r0 = $row($it['y'][$c['r']]); $r1 = max($r0, $row($it['y'][$c['r'] + $c['rs']]) - 1); $c0 = $col($it['x'][$c['c']]); $c1 = max($c0, $col($it['x'][$c['c'] + $c['cs']]) - 1);
                for ($r = $r0; $r <= $r1; $r++) for ($k = $c0; $k <= $c1; $k++) $G[$r][$k] = ['sz' => $c['sz'] ?: 9, 'b' => $c['b'], 'co' => $c['co'], 'bg' => $c['bg'], 'al' => $c['al'], 'va' => $c['va'], 'wrap' => 1, 'bc' => $it['bc'], 'bw' => $it['bw'], 'bd' => [$k === $c0 ? $c['bd'][0] : 0, $r === $r0 ? $c['bd'][1] : 0, $k === $c1 ? $c['bd'][2] : 0, $r === $r1 ? $c['bd'][3] : 0]];
                if ($c['tx'] !== '') $V[$r0][$c0] = $c['tx']; if ($r1 > $r0 || $c1 > $c0) $ws->merges[] = col_letter($c0) . $r0 . ':' . col_letter($c1) . $r1; } }
        foreach ($P['items'] as $it) { if ($it['t'] !== 'txt' || $it['tx'] === '') continue; $r = $row($it['y'] - 1); $c = $it['al'] === 'c' ? 1 : $col($it['x']); if (isset($V[$r][$c])) { $V[$r][$c] .= ' ' . $it['tx']; continue; }
            $V[$r][$c] = $it['tx']; $G[$r][$c] = ['sz' => $it['sz'], 'b' => $it['b'], 'co' => $it['co'], 'al' => $it['al'], 'va' => 'm'] + ($G[$r][$c] ?? []);
            if ($it['al'] === 'c' && $nc > 1) { $free = true; for ($k = 2; $k <= $nc; $k++) if (isset($V[$r][$k])) $free = false; if ($free) { $ws->merges[] = 'A' . $r . ':' . col_letter($nc) . $r; for ($k = 2; $k <= $nc; $k++) $G[$r][$k] = $G[$r][1]; } } }
        foreach ($G as $r => $cs) foreach ($cs as $c => $o) { $v = $V[$r][$c] ?? null; if ($v !== null && preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $v) && !preg_match('/^0\d/', $v) && ($o['al'] ?? '') === 'r') $v = strpos($v, '.') === false ? (int)$v : (float)$v; // 오른쪽 정렬 숫자는 셈할 수 있는 숫자로
            $ws->set($r, $c, $v, lf_xstyle($x->st, $o + ['sz' => 9, 'b' => 0, 'co' => '000000'])); }
        foreach ($P['items'] as $it) if ($it['t'] === 'img' && empty($it['sig']) && ($ip = lf_img_path($L, $it['src']))) $ws->images[] = [$ip, $col($it['x']), $row($it['y']), (int)round($it['h'] * 96 / 72), 0, 0];
    }
    $x->save($path);
}

/* ───────── 배치 → 글 목록 (ff_guess 가 읽는 꼴) ─────────
   표는 '제목 줄'(표 폭 전체를 차지하는 굵은 한 칸)마다 나눠 따로 읽음. 칸의 lab = 이름표처럼 보이는 칸(굵거나 바탕색) */
function lf_blocks($L) {
    $B = [];
    foreach ($L['pages'] as $pi => $P) { $n = $pi + 1; $loc = "{$n}쪽";
        foreach ($P['items'] as $it) {
            if ($it['t'] === 'txt') { $B[] = ['kind' => 'p', 'id' => "g$n.{$it['id']}", 'loc' => $loc, 'text' => $it['tx'], 'grp' => 0, 'fix' => !empty($it['fix'])]; continue; }
            if ($it['t'] !== 'tbl') continue; $tid = "g$n.{$it['id']}"; $nc = count($it['x']) - 1; $rows = [];
            foreach ($it['cells'] as $c) $rows[$c['r']][] = ['id' => "$tid.r{$c['r']}.c{$c['c']}", 'k' => $c['c'], 'text' => $c['tx'], 'skip' => false, 'lab' => $c['tx'] !== '' && ($c['b'] || $c['bg'] !== ''), 'bg' => $c['bg'] !== '', 'rs' => $c['rs'], 'cs' => $c['cs']];
            ksort($rows); $cur = null; $sub = 0;
            foreach ($rows as $r => $cells) { usort($cells, function ($a, $b) { return $a['k'] <=> $b['k']; });
                $title = count($cells) === 1 && $cells[0]['cs'] >= $nc && $nc > 1 && $cells[0]['lab'] && strpos($cells[0]['text'], "\n") === false && mb_strlen($cells[0]['text']) <= 60;
                if ($title || $cur === null) { if ($cur) $B[] = $cur; $cur = ['kind' => 'tbl', 'id' => $tid, 'loc' => $loc, 'grid' => false, 'rows' => [], 'sub' => $sub++, 'title' => $title ? $cells[0]['text'] : '']; }
                $cur['rows'][] = ['r' => $r, 'cells' => $cells]; }
            if ($cur) $B[] = $cur;
        } }
    return $B;
}
function lf_slug($label, &$used) {
    $a = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string)$label), '_')); $k = $a !== '' && preg_match('/^[a-z]/', $a) && !preg_match('/[^\x00-\x7F]/', (string)$label) ? substr($a, 0, 24) : (function_exists('lv_key') && ($lk = lv_key($label)) ? $lk : 'f' . substr(md5((string)$label), 0, 7)); // 한글 이름표라도 로그 값 칸이면 알아보기 쉬운 키 (cpu_util 등)
    $base = $k; $i = 2; while (isset($used[$k])) $k = $base . '_' . $i++; $used[$k] = 1; return $k;
}
function lf_serial($s) { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$s)); }
function lf_clean($lf) {
    $o = [];
    if (isset($lf['pg']) && is_array($lf['pg'])) $o['pg'] = ['s' => max(1, (int)($lf['pg']['s'] ?? 1)), 'n' => max(1, min(40, (int)($lf['pg']['n'] ?? 1))), 'drop' => array_values(array_unique(array_map('intval', array_slice((array)($lf['pg']['drop'] ?? []), 0, 200))))];
    if (isset($lf['tail']) && is_array($lf['tail']) && preg_match('/^t\d+$/', (string)($lf['tail']['t'] ?? ''))) $o['tail'] = ['p' => max(1, (int)($lf['tail']['p'] ?? 1)), 't' => (string)$lf['tail']['t'], 'r' => max(0, (int)($lf['tail']['r'] ?? 0))];
    $seed = [];
    foreach (array_slice((array)($lf['seed'] ?? []), 0, 40, true) as $sn => $d) { $sn = lf_serial($sn); if ($sn === '' || !is_array($d)) continue; $in = []; $x = [];
        foreach (array_slice((array)($d['in'] ?? []), 0, 40, true) as $k => $v) if (preg_match('/^[a-z][a-z0-9_]{0,29}$/', (string)$k)) $in[(string)$k] = mb_substr(is_scalar($v) ? (string)$v : '', 0, 2000);
        foreach (array_slice((array)($d['x'] ?? []), 0, 20, true) as $t => $rows) { $rr = []; foreach (array_slice((array)$rows, 0, 100) as $r) $rr[] = array_map(function ($c) { return mb_substr(is_scalar($c) ? (string)$c : '', 0, 500); }, array_slice(array_values((array)$r), 0, 8)); $x[mb_substr((string)$t, 0, 120)] = $rr; }
        $seed[$sn] = ['in' => $in, 'x' => $x]; }
    if ($seed) $o['seed'] = $seed;
    return $o;
}

/* ───────── 채울 칸 찾기 (규칙, AI 없음) ───────── */
function lf_guess($L, $cust = '', $type = '') {
    $B = lf_blocks($L); $map = ff_guess($B, $cust, $type); $np = count($L['pages']); $pageOf = function ($id) { return (int)substr(strtok((string)$id, '.'), 1); };
    // 이름표 바로 아래 칸에 이름이 있는 서명란 (작업자 | 이원재)
    $inRule = []; foreach ($map['rows'] as $rule) for ($r = $rule['head']; $r <= $rule['end']; $r++) $inRule[$rule['tbl'] . '.' . $r] = 1;
    foreach ($B as $b) { if ($b['kind'] !== 'tbl') continue; foreach ($b['rows'] as $ri => $row) foreach ($row['cells'] as $c) { if (ff_label($c['text']) !== 'engineer' || isset($inRule[$b['id'] . '.' . $row['r']])) continue;
        foreach ($b['rows'][$ri + 1]['cells'] ?? [] as $d) if ($d['k'] === $c['k'] && !$d['lab'] && $d['text'] !== '' && !isset($map['cells'][$d['id']]) && mb_strlen($d['text']) <= 20) $map['cells'][$d['id']] = '{{engineer_name}}'; } }
    // 점검 이력 표: 모든 줄에 같은 글이 적힌 열(제품 = 스토리지)은 그 글 그대로
    foreach ($map['rows'] as $i => $rule) { if ($rule['list'] !== 'history') continue; foreach ($B as $b) { if ($b['kind'] !== 'tbl' || $b['id'] !== $rule['tbl']) continue; $col = [];
        foreach ($b['rows'] as $row) if ($row['r'] >= $rule['row'] && $row['r'] <= $rule['end']) foreach ($row['cells'] as $c) $col[(string)$c['k']][] = $c['text'];
        foreach ($col as $k => $vs) if (in_array($rule['cells'][$k] ?? '', ['', '{{row.target}}'], true) && count($vs) >= 2 && count(array_unique($vs)) === 1 && $vs[0] !== '') $map['rows'][$i]['cells'][$k] = $vs[0]; } }
    // 장비별 쪽 묶음: 장비 칸(eqN_)이 쪽을 바꿔 가며 같은 간격으로 되풀이되면 첫 묶음만 본으로 쓰고 장비마다 되풀이함
    $start = []; $serialCell = [];
    foreach ($map['cells'] as $id => $t) if (is_string($t) && preg_match_all('/\{\{eq(\d+)_(\w+)/', $t, $m, PREG_SET_ORDER)) foreach ($m as $x) { $n = (int)$x[1]; $p = $pageOf($id); $start[$n] = min($start[$n] ?? 999, $p); if ($x[2] === 'serial') $serialCell[$n] = $id; }
    ksort($start); $Bn = $start ? max(array_keys($start)) : 0; $lf = []; $groups = [];
    if ($Bn >= 2 && count($start) === $Bn) { $ok = true; for ($n = 2; $n <= $Bn; $n++) if ($start[$n] <= $start[$n - 1]) $ok = false; // 묶음마다 쪽 수가 달라도 됨 (표가 길어 한 쪽 더 쓴 장비)
        if ($ok) for ($n = 1; $n <= $Bn; $n++) $groups[$n] = range($start[$n], $n < $Bn ? $start[$n + 1] - 1 : min($np, max($start[$n], $start[$n] + ($start[2] - $start[1]) - 1, $np))); }
    elseif ($Bn === 1 && ($start[1] > 1 || $np === 1)) $groups[1] = range($start[1], $np); // 한 쪽짜리 양식(사진 한 장 등)도 그 쪽이 장비 한 대분: 장비마다 되풀이, 못 채운 칸·표는 작성 시 입력
    $text = []; foreach ($B as $b) if ($b['kind'] === 'tbl') foreach ($b['rows'] as $row) foreach ($row['cells'] as $c) $text[$c['id']] = $c['text'];
    if ($groups) {
        // 로그 값 칸(CPU·Memory 등)은 장비별 작성 시 입력 칸으로 둠: 로그 값이 기본값이 되고 엔지니어가 고칠 수 있음 (lv_effective)
        $map['rows'] = array_values(array_filter($map['rows'], function ($r) { return $r['list'] !== 'logtbl'; })); // 로그 표(Network·FC·LUN)도 작성 시 입력 표로: 로그 줄이 기본값
        foreach ($map['cells'] as $id => $t) if (is_string($t) && preg_match('/^\{\{eq\d+_lv\.\w+\}\}$/', $t) && in_array($pageOf($id), array_merge(...array_values($groups)), true)) unset($map['cells'][$id]);
        $lf['pg'] = ['s' => $groups[1][0], 'n' => count($groups[1]), 'drop' => []]; $seed = []; $inputs = []; $usedKeys = []; $secs = []; $csecs = [];
        foreach ($groups as $n => $pages) {
            $sn = isset($serialCell[$n]) ? lf_serial($text[$serialCell[$n]] ?? '') : ''; $sd = ['in' => [], 'x' => []]; $keys = []; $ruled = [];
            foreach ($map['rows'] as $rule) for ($r = $rule['head']; $r <= $rule['end']; $r++) $ruled[$rule['tbl'] . '.' . $r] = 1;
            foreach ($B as $b) { if ($b['kind'] !== 'tbl' || !in_array($pageOf($b['id']), $pages, true)) continue; $R = $b['rows']; $nr = count($R); $done = [];
                for ($ri = 0; $ri < $nr; $ri++) { if (isset($ruled[$b['id'] . '.' . $R[$ri]['r']])) continue; $C = $R[$ri]['cells']; $withText = array_values(array_filter($C, function ($c) { return $c['text'] !== ''; }));
                    // 머리줄(이름표만 있는 줄) 아래로 값 줄이 이어지는 표 → 작성 시 입력하는 표
                    $hd = array_values(array_filter($withText, function ($c) { return $c['rs'] === 1; })); $isHead = count($hd) >= 2 && count($withText) === count(array_filter($withText, function ($c) { return $c['lab']; })) && !($ri === 0 && $b['title'] !== '');
                    if ($isHead && $ri + 1 < $nr) { $hk = array_column($hd, 'k'); $end = $ri;
                        for ($j = $ri + 1; $j < $nr; $j++) { if (isset($ruled[$b['id'] . '.' . $R[$j]['r']])) break; $bad = false; $plain = 0; foreach ($R[$j]['cells'] as $c) { if ($c['bg'] || ($c['text'] !== '' && !in_array($c['k'], $hk, true)) || isset($map['cells'][$c['id']])) $bad = true; if (!$c['lab']) $plain++; } if ($bad || !$plain) break; $end = $j; }
                        if ($end > $ri) { $side = array_column(array_filter($withText, function ($c) { return $c['rs'] > 1; }), 'text'); $title = trim(preg_replace('/^\s*\d+[.)]\s*/u', '', $side ? implode(' · ', array_map(function ($t) { return str_replace("\n", '', $t); }, $side)) : ($b['title'] !== '' ? $b['title'] : '표')));
                            $rows = []; for ($j = $ri + 1; $j <= $end; $j++) { $byK = array_column($R[$j]['cells'], 'text', 'k'); $rows[] = array_map(function ($k) use ($byK) { return (string)($byK[$k] ?? ''); }, $hk); }
                            $sd['x'][$title] = array_values(array_filter($rows, function ($r) { return implode('', $r) !== ''; }));
                            if ($n === 1) { $cells = []; foreach ($hk as $i => $k) $cells[(string)$k] = '{{row.c' . ($i + 1) . '}}'; $map['rows'][] = ['tbl' => $b['id'], 'head' => $R[$ri]['r'], 'row' => $R[$ri + 1]['r'], 'end' => $R[$end]['r'], 'list' => 'extra', 'eq' => 1, 'max' => 0, 'cells' => $cells, 'x' => $title];
                                $secs[] = ['type' => 'table', 'title' => $title, 'columns' => array_map(function ($c) { return str_replace("\n", ' ', $c['text']); }, $hd), 'rows' => []]; }
                            for ($j = $ri; $j <= $end; $j++) $done[$j] = 1; $ri = $end; continue; } }
                    // 이름표 옆의 값 칸 중 규칙으로 못 채운 칸 → 장비별 작성 시 입력 칸
                    $lab = null;
                    foreach ($C as $c) { if ($c['lab']) { $lab = $c; continue; } if ($lab === null || isset($map['cells'][$c['id']]) || $c['rs'] > 1 && $c['text'] === '') continue;
                        if (ff_label($lab['text']) === 'x' || mb_strlen($lab['text']) > 24 || strpos($lab['text'], "\n") !== false) { $lab = null; continue; }
                        $key = lf_slug($lab['text'], $keys); $sd['in'][$key] = $c['text'];
                        if ($n === 1) { $map['cells'][$c['id']] = '{{eq.in.' . $key . '}}'; $map['inputs'][$key] = ff_norm($lab['text']); }
                        $lab = null; }
                } }
            if ($sn !== '') $seed[$sn] = $sd;
            if ($n > 1) $lf['pg']['drop'] = array_merge($lf['pg']['drop'], array_slice($pages, 0, count($groups[1]))); // 본 묶음보다 긴 묶음의 남는 쪽(스냅미러 상태 같은 장비 한 쌍 뒤의 쪽)은 버리지 않고 장비 쪽들 뒤에 한 번 (2026-12-11 "원본 11쪽 그대로")
        }
        // 묶음 사이에 남긴 쪽(스냅미러 상태 등)의 목록 표: 견본 줄(다른 때의 값)은 버리고 [작성 시 입력] 표(장비 공통)로. 지난 보고서에 적은 줄이 다음 보고서의 기본값
        $keep = []; foreach ($groups as $n => $pages) if ($n > 1) foreach (array_slice($pages, count($groups[1])) as $kp) $keep[$kp] = 1;
        $ctitles = []; foreach ($B as $bi => $b) { if ($b['kind'] !== 'tbl' || !isset($keep[$pageOf($b['id'])])) continue; $R = $b['rows']; if (count($R) < 2) continue;
            $hd = array_values(array_filter($R[0]['cells'], function ($c) { return $c['text'] !== ''; })); if (count($hd) < 2 || count(array_filter($hd, function ($c) { return $c['lab']; })) !== count($hd)) continue;
            $end = 0; for ($j = 1; $j < count($R); $j++) { $lab = false; foreach ($R[$j]['cells'] as $c) if ($c['lab'] || $c['bg']) $lab = true; if ($lab) break; $end = $j; } if (!$end) continue;
            $title = $b['title'] !== '' ? $b['title'] : ''; for ($k = $bi - 1; $k >= 0 && $title === ''; $k--) { $q = $B[$k]; if ($pageOf($q['id']) !== $pageOf($b['id'])) break; $tx = trim((string)($q['text'] ?? '')); if ($q['kind'] === 'p' && $tx !== '' && mb_strlen($tx) <= 30 && $k >= 1) $title = $tx; }
            $title = trim(preg_replace('/^\s*\d+[.)]\s*/u', '', $title !== '' ? $title : '표')); while (isset($ctitles[$title])) $title .= ' ';
            $ctitles[$title] = 1; $hk = array_column($hd, 'k'); $cells = []; foreach ($hk as $i => $k) $cells[(string)$k] = '{{row.c' . ($i + 1) . '}}';
            $map['rows'] = array_values(array_filter($map['rows'], function ($r) use ($b) { return $r['tbl'] !== $b['id']; }));
            $map['rows'][] = ['tbl' => $b['id'], 'head' => $R[0]['r'], 'row' => $R[1]['r'], 'end' => $R[$end]['r'], 'list' => 'extra', 'eq' => 0, 'max' => 0, 'cells' => $cells, 'x' => $title];
            $csecs[] = ['type' => 'table', 'title' => $title, 'columns' => array_map(function ($c) { return str_replace("\n", ' ', $c['text']); }, $hd), 'rows' => []]; }
        // 본으로 쓰지 않는 묶음의 칸·표 규칙은 지움
        $drop = array_flip($lf['pg']['drop']);
        foreach ($map['cells'] as $id => $t) if (isset($drop[$pageOf($id)])) unset($map['cells'][$id]);
        $map['rows'] = array_values(array_filter($map['rows'], function ($r) use ($drop, $pageOf) { return !isset($drop[$pageOf($r['tbl'])]); }));
        if ($seed) $lf['seed'] = $seed; $map['secs'] = $secs; $map['csecs'] = $csecs;
        // 장비 쪽 안의 의견 칸은 그 장비의 진단 결과로, 종합 진단·최종 Comment 는 맨 뒤 '종합 의견' 쪽으로
        foreach ($map['cells'] as $id => $t) { if (!is_string($t) || strpos($t, '{{diagnosis}}') === false || !in_array($pageOf($id), $groups[1], true)) continue; $map['cells'][$id] = '{{eq.findings}}';
            if (preg_match('/^g(\d+)\.(t\d+)\.r(\d+)\./', $id, $m)) foreach ($B as $b) if ($b['kind'] === 'tbl' && $b['id'] === "g{$m[1]}.{$m[2]}" && in_array((int)$m[3], array_column($b['rows'], 'r'), true)) $lf['tail'] = ['p' => (int)$m[1], 't' => $m[2], 'r' => $b['rows'][0]['r']];
            break; }
    }
    $secs = $map['secs'] ?? []; $csecs = $map['csecs'] ?? []; unset($map['secs'], $map['csecs']); if ($lf) $map['lf'] = $lf;
    $map = ff_clean($map); $map['secs'] = $secs; $map['csecs'] = $csecs; return $map;
}
/* 양식 설계(spec): 보고서 화면의 [작성 시 입력]에 장비별 입력 칸·입력 표가 보이게 함 */
function lf_spec($name, $map) {
    $secs = $map['secs'] ?? []; $s = ['title' => $name ?: '점검 보고서', 'sections' => $secs ? array_merge([['type' => 'eq_start']], $secs, [['type' => 'eq_end']]) : [['type' => 'text', 'text' => '']]];
    if (!empty($map['csecs'])) $s['sections'] = array_merge($s['sections'], $map['csecs']); // 장비 공통 입력 표 (반복 밖)
    return fb_clean(ff_spec_inputs($s, $map));
}
/* 이미 있는 설계에 입력 표·입력 칸을 더함 (같은 제목의 표가 있으면 그대로 둠) */
function lf_spec_merge($spec, $map) {
    $secs = $map['secs'] ?? []; $have = []; foreach ($spec['sections'] as $s) if ($s['type'] === 'table') $have[(string)($s['title'] ?? '')] = 1;
    $add = array_values(array_filter($secs, function ($s) use ($have) { return !isset($have[$s['title']]); }));
    if ($add) $spec['sections'] = array_merge($spec['sections'], [['type' => 'eq_start']], $add, [['type' => 'eq_end']]);
    $cadd = array_values(array_filter((array)($map['csecs'] ?? []), function ($s) use ($have) { return !isset($have[$s['title']]); })); if ($cadd) $spec['sections'] = array_merge($spec['sections'], $cadd);
    return fb_clean(ff_spec_inputs($spec, $map));
}
/* 이 PDF 를 배치 엔진이 읽을 수 있는지 (스캔본처럼 못 읽는 파일은 표시해 두고 다시 시도하지 않음) */
function lf_can($src) {
    if (vf_has($src)) return true;
    if (in_array(strtolower(pathinfo($src, PATHINFO_EXTENSION)), VF_EXT, true)) return false;
    $no = $src . '.lf/none'; if (is_file($no) && filemtime($no) >= filemtime($src) && trim((string)@file_get_contents($no)) === (string)LF_V) return false;
    try { lf_layout($src); return true; } catch (Throwable $e) { if (!is_dir($src . '.lf')) @mkdir($src . '.lf', 0755, true); @file_put_contents($no, (string)LF_V); return false; }
}
/* 양식에 적혀 있던 점검 이력 줄: [['date','engineer','work','target']] */
function lf_history_rows($L, $map) {
    $out = [];
    foreach ($map['rows'] as $rule) { if ($rule['list'] !== 'history' || !preg_match('/^g(\d+)\.(t\d+)$/', $rule['tbl'], $m)) continue;
        foreach ($L['pages'][(int)$m[1] - 1]['items'] ?? [] as $it) { if ($it['t'] !== 'tbl' || $it['id'] !== $m[2]) continue; $rows = [];
            foreach ($it['cells'] as $c) if ($c['r'] >= $rule['row'] && $c['r'] <= $rule['end']) $rows[$c['r']][(string)$c['c']] = $c['tx'];
            foreach ($rows as $r) { $e = ['date' => '', 'engineer' => '', 'work' => '', 'target' => ''];
                foreach ($rule['cells'] as $k => $t) { $v = trim((string)($r[$k] ?? '')); if ($t === '{{row.date}}') $e['date'] = $v; elseif ($t === '{{row.engineer}}') $e['engineer'] = $v; elseif ($t === '{{row.work}}') $e['work'] = $v; elseif ($t !== '' && strpos($t, '{{') === false || $t === '{{row.target}}') $e['target'] = $v; }
                if (preg_match('#^(\d{4})\s*[-./년]\s*(\d{1,2})\s*[-./월]\s*(\d{1,2})#u', $e['date'], $d) && checkdate((int)$d[2], (int)$d[3], (int)$d[1])) { $e['date'] = sprintf('%04d-%02d-%02d', $d[1], $d[2], $d[3]); $out[] = $e; } } } }
    return $out;
}
/* 이력 대장(mrs_inspect_history)에 넣음. 같은 대장에 같은 날짜 줄이 이미 있으면 건너뜀. 넣은 줄 수 */
function lf_history_import($cid, $rows) {
    if (!$cid || !$rows) return 0; $site = site_default((int)$cid); $n = 0;
    foreach ($rows as $e) { if (val("SELECT COUNT(*) FROM mrs_inspect_history WHERE site_id=? AND inspect_date=? AND src<>'wait'", [$site['id'], $e['date']])) continue;
        ins('mrs_inspect_history', ['customer_id' => (int)$cid, 'site_id' => $site['id'], 'inspect_date' => $e['date'], 'kind' => preg_match('/특별/u', $e['work']) ? '특별점검' : (preg_match('/정기/u', $e['work']) ? '정기점검' : '점검'), 'target' => mb_substr($e['target'], 0, 300), 'engineer' => mb_substr($e['engineer'], 0, 100),
            'result' => '', 'summary' => '', 'note' => mb_substr($e['work'], 0, 500), 'src' => 'manual', 'created_by' => me()['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]); $n++; }
    return $n;
}
/* 새 보고서의 [작성 시 입력] 첫 값: 양식 견본에 적혀 있던 값 (시리얼이 같은 장비만). 엔지니어가 이번 값으로 고칩니다 */
function lf_seed_extra($map, $spec, $eqs) {
    $seed = (array)(($map['lf'] ?? [])['seed'] ?? []); if (!$seed) return []; $o = []; $eq = [];
    foreach ($eqs as $e) { $d = $seed[lf_serial($e['serial'] ?? '')] ?? null; if (!$d) continue; if ($d['in']) $eq[(string)$e['id']] = $d['in'];
        foreach ((array)($spec['sections'] ?? []) as $si => $sec) if (($sec['type'] ?? '') === 'table' && isset($d['x'][(string)($sec['title'] ?? '')]) && $d['x'][$sec['title']]) $o["$si@{$e['id']}"] = ['title' => $sec['title'], 'rows' => $d['x'][$sec['title']]]; }
    if ($eq) $o['_eq'] = $eq; return $o;
}


/* ───────── 채우기 ───────── */
function lf_mw() { static $pdf = null; if (!$pdf) $pdf = new Pdf(); return function ($s, $size, $b) use ($pdf) { return $pdf->width($s, $size, (bool)$b); }; }
function lf_top($it) { return $it['t'] === 'tbl' ? $it['y'][0] : ($it['t'] === 'line' ? min($it['y0'], $it['y1']) : $it['y']); }
function lf_bottom($it) { return $it['t'] === 'tbl' ? end($it['y']) : ($it['t'] === 'line' ? max($it['y0'], $it['y1']) : $it['y'] + $it['h']); }
function lf_shift($it, $dy) { if ($it['t'] === 'tbl') $it['y'] = array_map(function ($v) use ($dy) { return $v + $dy; }, $it['y']); elseif ($it['t'] === 'line') { $it['y0'] += $dy; $it['y1'] += $dy; } else $it['y'] += $dy; return $it; }
/* 표의 줄 $a..$b(견본 줄)를 $a 줄을 본뜬 $n 줄로 바꿈. 새 줄의 칸에는 ri(몇 번째 줄인지)를 적어 둠 */
function lf_tbl_rows($T, $a, $b, $n) {
    $h = $T['y'][$a + 1] - $T['y'][$a]; $delta = $n - ($b - $a + 1); $tpl = []; $cells = [];
    foreach ($T['cells'] as $c) { $r0 = $c['r']; $r1 = $c['r'] + $c['rs'] - 1;
        if ($r0 === $a && $c['rs'] === 1) $tpl[] = $c;
        if ($r0 >= $a && $r1 <= $b) continue;
        if ($r0 > $b) $c['r'] += $delta; elseif ($r1 >= $a) $c['rs'] = max(1, $c['rs'] + $delta);
        $cells[] = $c; }
    for ($i = 0; $i < $n; $i++) foreach ($tpl as $c) { $c['r'] = $a + $i; $c['ri'] = $i; $cells[] = $c; }
    $y = array_slice($T['y'], 0, $a + 1); for ($i = 1; $i <= $n; $i++) $y[] = $T['y'][$a] + $h * $i; $dy = $n * $h - ($T['y'][$b + 1] - $T['y'][$a]);
    for ($k = $b + 2; $k < count($T['y']); $k++) $y[] = $T['y'][$k] + $dy;
    $T['cells'] = $cells; $T['y'] = $y; if (isset($T['hd'])) foreach ($T['hd'] as $i => $v) if ($v > $b) $T['hd'][$i] = $v + $delta;
    return $T;
}
/* 쪽 하나를 채움. $n = 원본 쪽 번호, $scope = 이 쪽이 맡은 장비 순번(0 = 전체) */
function lf_fill_page($P, $n, $map, $vals, $ctx, $scope, $L) {
    $mw = lf_mw(); $vals['page'] = '{{page}}'; $moves = []; $items = [];
    foreach ($P['items'] as $it) {
        if ($it['t'] === 'txt') { $t = ff_tpl($map, "g$n.{$it['id']}", $it['tx']); if ($t === false) continue; if ($t !== null) $it['tx'] = fb_sub($t, $vals); $items[] = $it; continue; }
        if ($it['t'] !== 'tbl') { $items[] = $it; continue; }
        $tid = "g$n.{$it['id']}"; $oldBottom = end($it['y']); $it['hd'] = [];
        foreach ($it['cells'] as $ci => $c) { $t = ff_tpl($map, "$tid.r{$c['r']}.c{$c['c']}", $c['tx']); if ($t === null || $t === false) continue; $new = fb_sub($t, $vals); if ($new !== $c['tx']) { $it['cells'][$ci]['tx'] = $new; $it['cells'][$ci]['ch'] = 1; if ($c['sz'] <= 0) $it['cells'][$ci]['sz'] = 9; } }
        $rules = array_values(array_filter($map['rows'], function ($r) use ($tid) { return $r['tbl'] === $tid; })); usort($rules, function ($a, $b) { return $b['row'] <=> $a['row']; });
        foreach ($rules as $rule) { $nr = count($it['y']) - 1; if ($rule['row'] >= $nr) continue; $end = min($rule['end'], $nr - 1);
            $r2 = $rule; if ($scope && in_array($rule['list'], ['aggr', 'vol', 'findings', 'extra', 'logtbl'], true)) $r2['eq'] = 0;
            $list = ff_list_rows($r2, $ctx, $scope) ?: [[]]; $it = lf_tbl_rows($it, $rule['row'], $end, count($list)); $it['hd'][] = $rule['head'];
            foreach ($it['cells'] as $ci => $c) { if (!isset($c['ri'])) continue; $it['cells'][$ci]['tx'] = fb_sub((string)($rule['cells'][(string)$c['c']] ?? ''), $list[$c['ri']] + $vals); $it['cells'][$ci]['ch'] = 1; unset($it['cells'][$ci]['ri']); if ($c['sz'] <= 0) $it['cells'][$ci]['sz'] = 9; } }
        // 글이 길어진 칸은 줄 높이를 늘림
        $nr = count($it['y']) - 1; $hgt = []; for ($j = 0; $j < $nr; $j++) $hgt[$j] = $it['y'][$j + 1] - $it['y'][$j];
        foreach ($it['cells'] as $ci => $c) { if (empty($c['ch'])) continue; unset($it['cells'][$ci]['ch']); if ($c['tx'] === '') continue; $c = $it['cells'][$ci];
            $w = $it['x'][$c['c'] + $c['cs']] - $it['x'][$c['c']]; $lh = $c['lh'] ?: $c['sz'] * $L['lh']; [$lines] = lf_cell_lines($c['tx'], $w - 2 * min(max(2, $c['pad']), 3), 0, $c['sz'], $c['b'], $lh, $mw);
            $need = count($lines) * (count($lines) > 1 ? max($lh, $c['sz'] * 1.3) : $c['sz'] * 1.25) + 3; $have = 0; for ($j = $c['r']; $j < $c['r'] + $c['rs']; $j++) $have += $hgt[$j]; if ($need > $have) $hgt[$c['r'] + $c['rs'] - 1] += $need - $have; }
        $y = [$it['y'][0]]; foreach ($hgt as $h) $y[] = end($y) + $h; $it['y'] = $y;
        if (abs(end($y) - $oldBottom) > 0.01) { $moves[] = 1; $it['ob'] = $oldBottom; } $items[] = $it;
    }
    // 표가 늘거나 줄면 그 아래 것들이 따라 움직임: 바로 위 것과 가까이(40pt 안) 붙어 있던 것은 그 간격을 지키고, 멀리 떨어져 있던 것(쪽 아래 서명란 등)은 겹칠 때만 밀림. 머리말·바닥글은 제자리
    if ($moves) { $ord = []; foreach ($items as $i => $it) if (empty($it['fix'])) $ord[] = $i; $old = [];
        foreach ($ord as $i) { $it = $items[$i]; $old[$i] = [$it['t'] === 'tbl' ? $it['y'][0] : lf_top($it), $it['t'] === 'tbl' ? ($it['ob'] ?? end($it['y'])) : lf_bottom($it)]; }
        usort($ord, function ($a, $b) use ($old) { return $old[$a][0] <=> $old[$b][0]; }); $done = [];
        foreach ($ord as $i) { $it = $items[$i]; $top = $old[$i][0]; $prev = null;
            foreach ($done as $j) if ($old[$j][1] <= $top + 1 && ($prev === null || $old[$j][1] > $old[$prev][1])) $prev = $j;
            if ($prev !== null) { $gap = $top - $old[$prev][1]; $nb = lf_bottom($items[$prev]); $nt = $gap <= 40 ? $nb + $gap : max($top, $nb + 14); if (abs($nt - $top) > 0.01) $items[$i] = lf_shift($it, $nt - $top); }
            $done[] = $i; }
        foreach ($items as $i => $it) unset($items[$i]['ob']); }
    $P['items'] = $items; return $P;
}
/* 쪽의 내용 자리: [위 시작, 아래 한도] */
function lf_area($P) {
    $H = $P['h']; $top = 0; $limit = $H - 30;
    foreach ($P['items'] as $it) { if (empty($it['fix']) || ($it['t'] === 'rect' && $it['h'] > 0.5 * $H)) continue; $a = lf_top($it); $b = lf_bottom($it); if ($b < 0.4 * $H) $top = max($top, $b); if ($a > 0.6 * $H) $limit = min($limit, $a - 6); }
    return [$top > 0 ? $top + 12 : 36, $limit];
}
/* 아래로 넘친 내용을 다음 쪽으로 넘김 (표는 줄 사이에서 나눔, 머리말·바닥글은 새 쪽에도 그림) */
function lf_paginate($P) {
    $out = []; $guard = 0;
    while ($guard++ < 40) {
        [$top0, $limit] = lf_area($P); $fix = array_values(array_filter($P['items'], function ($it) { return !empty($it['fix']); })); $body = array_values(array_filter($P['items'], function ($it) { return empty($it['fix']); }));
        usort($body, function ($a, $b) { return lf_top($a) <=> lf_top($b); }); $cut = -1;
        foreach ($body as $i => $it) if (lf_bottom($it) > $limit + 0.5) { $cut = $i; break; }
        if ($cut < 0) { $out[] = $P; break; }
        $it = $body[$cut]; $keep = array_slice($body, 0, $cut); $move = array_slice($body, $cut + 1); $first = null;
        if ($it['t'] === 'tbl') { $j = 0; $nr = count($it['y']) - 1; $span = [];
            foreach ($it['cells'] as $c) for ($r = $c['r'] + 1; $r < $c['r'] + $c['rs']; $r++) $span[$r] = 1;
            $hd = $it['hd'] ?? []; for ($r = 1; $r < $nr; $r++) if ($it['y'][$r] <= $limit && !isset($span[$r]) && !in_array($r - 1, $hd, true)) $j = $r;
            if ($j > 0) { $A = $it; $A['y'] = array_slice($it['y'], 0, $j + 1); $A['cells'] = array_values(array_filter($it['cells'], function ($c) use ($j) { return $c['r'] < $j; })); $A['hd'] = array_values(array_filter($hd, function ($h) use ($j) { return $h < $j; }));
                $rep = -1; foreach ($hd as $h) if ($h < $j) $rep = max($rep, $h); $hc = []; $hh = 0; // 목록 표가 쪽을 넘어가면 머리줄을 다시 그림
                if ($rep >= 0) { $hh = $it['y'][$rep + 1] - $it['y'][$rep]; foreach ($it['cells'] as $c) if ($c['r'] === $rep && $c['rs'] === 1) { $c['r'] = 0; $hc[] = $c; } if (!$hc) $hh = 0; }
                $Bt = $it; $off = $hc ? 1 : 0; $y0 = $it['y'][$j]; $Bt['y'] = $hc ? [$y0 - $hh] : []; foreach (array_slice($it['y'], $j) as $v) $Bt['y'][] = $v;
                $Bt['cells'] = $hc; foreach ($it['cells'] as $c) if ($c['r'] >= $j) { $c['r'] = $c['r'] - $j + $off; $Bt['cells'][] = $c; } $Bt['hd'] = $hc ? [0] : []; foreach ($hd as $h) if ($h >= $j) $Bt['hd'][] = $h - $j + $off;
                $keep[] = $A; $first = $Bt; } }
        if ($first === null) { if ($cut === 0 || lf_top($it) <= $top0 + 2) { $out[] = $P; break; } $first = $it; } // 혼자서도 한 쪽을 넘는 것은 그대로 둠
        array_unshift($move, $first); $dy = $top0 - lf_top($first);
        $P1 = $P; $P1['items'] = array_merge($fix, $keep); $out[] = $P1;
        $P = ['w' => $P['w'], 'h' => $P['h'], 'items' => array_merge($fix, array_map(function ($m) use ($dy) { return lf_shift($m, $dy); }, $move))];
    }
    return $out;
}
/* 양식(배치) + 채울 칸 표 + 보고서 값 → 채운 배치 */
function lf_fill($L, $map, $ctx, $spec = null) {
    $map = ff_clean($map); $ctx['form_spec'] = $spec; $vals = ff_values($ctx, $spec); $lf = $map['lf'] ?? []; $pg = $lf['pg'] ?? null; $pages = []; $np = count($L['pages']); $warn = [];
    $one = function ($n, $v, $scope) use ($L, $map, $ctx) { return lf_paginate(lf_fill_page($L['pages'][$n - 1], $n, $map, $v, $ctx, $scope, $L)); };
    $grp = $pg ? range($pg['s'], min($np, $pg['s'] + $pg['n'] - 1)) : []; $drop = $pg ? array_flip($pg['drop']) : []; $doneGrp = false;
    for ($n = 1; $n <= $np; $n++) {
        if (isset($drop[$n])) continue;
        if (in_array($n, $grp, true)) { if ($doneGrp) continue; $doneGrp = true;
            foreach ($ctx['equipments'] as $e) { $v = ff_scope_vals($vals, (int)$e['seq']) + fb_eq_values($e, $spec, $ctx); $v = fb_eq_values($e, $spec, $ctx) + $v; foreach ($grp as $g) foreach ($one($g, $v, (int)$e['seq']) as $p) $pages[] = $p; }
            continue; }
        foreach ($one($n, $vals, 0) as $p) $pages[] = $p;
    }
    // 종합 진단·최종 Comment 쪽 (장비별 의견 칸만 있는 양식)
    if (!empty($lf['tail']) && isset($L['pages'][$lf['tail']['p'] - 1])) { $src = $L['pages'][$lf['tail']['p'] - 1]; $T = null; foreach ($src['items'] as $it) if ($it['t'] === 'tbl' && $it['id'] === $lf['tail']['t']) $T = $it;
        $r = $lf['tail']['r']; if ($T && $r + 1 < count($T['y'])) { $mw = lf_mw(); $fix = array_values(array_filter($src['items'], function ($it) { return !empty($it['fix']); })); $P = ['w' => $src['w'], 'h' => $src['h'], 'items' => $fix]; [$top0, $limit] = lf_area($P);
            $hc = null; $bc = null; foreach ($T['cells'] as $c) { if ($c['r'] === $r && $hc === null) $hc = $c; if ($c['r'] === $r + 1 && $bc === null) $bc = $c; }
            if ($hc && $bc) { $th = $T['y'][$r + 1] - $T['y'][$r]; $w = end($T['x']) - $T['x'][0]; $sz = $bc['sz'] ?: 9; $lh = max($sz * 1.45, $bc['lh'] ?: 0);
                $body = trim((string)($vals['diagnosis'] ?? '')); $fc = trim((string)($vals['final_comment'] ?? '')); if ($fc !== '') $body .= ($body !== '' ? "\n\n" : '') . "[엔지니어 최종 Comment]\n" . $fc;
                [$lines] = lf_cell_lines($body === '' ? ' ' : preg_replace('/[\x01\x02]/', '', $body), $w - 12, 0, $sz, 0, $lh, $mw); $per = max(5, (int)floor(($limit - $top0 - $th - 10) / $lh)); $chunks = array_chunk($lines, $per);
                foreach ($chunks as $i => $ch) { $bh = max(count($ch) * $lh + 10, $T['y'][$r + 2] - $T['y'][$r + 1]); $t = ['t' => 'tbl', 'id' => 'tail', 'x' => [$T['x'][0], end($T['x'])], 'y' => [$top0, $top0 + $th, $top0 + $th + $bh], 'bc' => $T['bc'], 'bw' => $T['bw'], 'cells' => []];
                    $t['cells'][] = ['r' => 0, 'c' => 0, 'rs' => 1, 'cs' => 1, 'tx' => '종합 의견 (엔지니어 진단 및 최종 Comment)' . ($i ? ' - 이어짐' : '')] + $hc; $t['cells'][] = ['r' => 1, 'c' => 0, 'rs' => 1, 'cs' => 1, 'tx' => implode("\n", $ch), 'va' => 't', 'al' => 'l', 'lh' => $lh, 'sz' => $sz, 'b' => 0, 'pad' => 6] + $bc;
                    $pages[] = ['w' => $src['w'], 'h' => $src['h'], 'items' => array_merge($fix, [$t])]; } } } }
    foreach ($pages as $i => $P) foreach ($P['items'] as $k => $it) { if ($it['t'] === 'txt' && strpos($it['tx'], '{{page}}') !== false) $pages[$i]['items'][$k]['tx'] = str_replace('{{page}}', (string)($i + 1), $it['tx']); if ($it['t'] === 'tbl') unset($pages[$i]['items'][$k]['hd']); }
    $L['pages'] = $pages; return [$L, $warn];
}
/* 양식 원본(PDF)의 배치. 한 번 읽으면 옆 폴더(원본이름.lf)에 적어 두고 다시 씀 */
function lf_layout($src) {
    $dir = $src . '.lf'; $jf = "$dir/layout.json";
    if (is_file("$dir/vision.json")) { $L = json_decode((string)file_get_contents("$dir/vision.json"), true); if (is_array($L) && !empty($L['pages'])) { $L['dir'] = $dir; return $L; } } // 스캔·사진 양식: AI 가 읽어 둔 배치 (vision_form.php)
    if (in_array(strtolower(pathinfo($src, PATHINFO_EXTENSION)), VF_EXT, true)) throw new Exception('사진 양식은 AI 로 읽어야 원본 모양으로 쓸 수 있습니다.');
    if (is_file($jf) && filemtime($jf) >= filemtime($src)) { $L = json_decode((string)file_get_contents($jf), true); if (is_array($L) && ($L['v'] ?? 0) === LF_V) { $L['dir'] = $dir; return $L; } }
    if (!is_dir($dir)) @mkdir($dir, 0755, true); $L = lf_from_pdf((string)file_get_contents($src), $dir);
    @file_put_contents($jf, json_encode($L, JSON_UNESCAPED_UNICODE)); $L['dir'] = $dir; return $L;
}
/* 보고서 파일 세 개(PPT·엑셀·PDF)를 만듦: [[형식, 파일 이름]…], 경고 */
function lf_build($src, $map, $ctx, $dir, $stem, $spec = null, $only = null) {
    [$L, $warn] = lf_fill(lf_layout($src), $map, $ctx, $spec); $made = []; $title = (string)($ctx['report']['title'] ?? '');
    foreach (['pptx' => 'lf_pptx', 'xlsx' => 'lf_xlsx', 'pdf' => 'lf_pdf'] as $fmt => $fn) { if ($only && $fmt !== $only) continue;
        try { $fn($L, "$dir/$stem.$fmt", $title); $made[] = [$fmt, "$stem.$fmt"]; } catch (Throwable $e) { error_log("MRS 배치 양식 $fmt: " . $e->getMessage()); @unlink("$dir/$stem.$fmt"); $warn[] = '고객 양식의 ' . strtoupper($fmt) . ' 파일을 만들지 못했습니다.'; } }
    if (!$made) throw new Exception('양식 파일을 만들지 못했습니다.');
    return [$made, $warn];
}
