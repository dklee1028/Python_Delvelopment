<?php
/* 엔지니어 진단 의견을 문서 구조로 읽기 (화면 편집기 assets/js/report.js 의 dxParse 와 같은 규칙)
 *   # 제목 / [제목]            큰 제목
 *   ## 소제목 / ■ · ▶ 소제목 / **소제목** (한 줄 전체)
 *   1. 항목 / 1) 항목           번호 항목        (앞 공백 2칸마다 한 단계 들여쓰기)
 *   - 항목 / * • · 항목         글머리 항목
 *   | 칸 | 칸 |                 표 (첫 줄이 머리줄, |---| 줄은 구분선)
 *   그 밖의 줄                  본문
 *   **굵게**                    글 안 강조
 * 예전에 저장한 글(AI 초안 형식)도 같은 규칙으로 읽으므로 기호가 보고서에 그대로 찍히지 않습니다. */
function diag_level($sp) { $n = 0; foreach (str_split((string)$sp) as $ch) $n += $ch === "\t" ? 2 : 1; return min(3, intdiv($n, 2)); }
function diag_blocks($text) {
    $out = []; $tbl = null;
    $flush = function () use (&$out, &$tbl) { if ($tbl) { $out[] = ['t' => 'table', 'rows' => $tbl]; $tbl = null; } };
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", (string)$text)) as $raw) {
        $ln = rtrim($raw); $tr = trim($ln);
        if ($tr !== '' && $tr[0] === '|' && substr($tr, -1) === '|' && strlen($tr) > 1) {
            $cells = array_map('trim', explode('|', substr($tr, 1, -1)));
            $sep = preg_match('/^[\s:\-|]+$/', substr($tr, 1, -1)) && strpos($tr, '-') !== false; // |---|---| 구분선
            if ($tbl === null) $tbl = [];
            if (!$sep) $tbl[] = array_map('diag_strip', $cells);
            continue;
        }
        $flush();
        if ($tr === '') { if ($out && end($out)['t'] !== 'gap') $out[] = ['t' => 'gap']; continue; }
        if (preg_match('/^(#{1,6})\s+(.+)$/u', $tr, $m)) { $out[] = ['t' => strlen($m[1]) === 1 ? 'h1' : 'h2', 'text' => diag_strip($m[2])]; continue; }
        if (preg_match('/^\[([^\[\]]{1,60})\]$/u', $tr, $m)) { $out[] = ['t' => 'h1', 'text' => trim($m[1])]; continue; }
        if (preg_match('/^[■▶◆]\s*(.+)$/u', $tr, $m)) { $out[] = ['t' => 'h2', 'text' => diag_strip($m[1])]; continue; }
        if (preg_match('/^\*\*([^*]+)\*\*\s*:?$/u', $tr, $m)) { $out[] = ['t' => 'h2', 'text' => trim($m[1])]; continue; }
        if (preg_match('/^([ \t]*)(\d{1,3})[.)]\s+(.+)$/u', $ln, $m)) { $out[] = ['t' => 'ol', 'lv' => diag_level($m[1]), 'n' => (int)$m[2], 'text' => trim($m[3])]; continue; }
        if (preg_match('/^([ \t]*)(?:[-•·∙▪◦]|\*(?!\*))\s+(.+)$/u', $ln, $m)) { $out[] = ['t' => 'ul', 'lv' => diag_level($m[1]), 'text' => trim($m[2])]; continue; }
        preg_match('/^([ \t]*)/', $ln, $m); $out[] = ['t' => 'p', 'lv' => diag_level($m[1]), 'text' => $tr];
    }
    $flush();
    while ($out && end($out)['t'] === 'gap') array_pop($out);
    return $out;
}
/* 글 안 강조 기호를 뺀 글 */
function diag_strip($s) { return trim(preg_replace(['/\*\*(.+?)\*\*/u', '/`([^`]+)`/u'], '$1', (string)$s)); }
/* 줄 맨 앞 강조 (**단기(1개월)**: 내용) → [굵게 쓸 앞부분, 전체 글] */
function diag_lead($s) { if (preg_match('/^\*\*(.+?)\*\*(\s*[:：]?)/u', (string)$s, $m)) return [$m[1] . $m[2], diag_strip($s)]; return ['', diag_strip($s)]; }
/* 기호 없이 읽기 좋은 글 (고객 양식의 {{diagnosis}}, PPT 글 상자). $mark = true 면 제목 줄 앞에 \x01(큰 제목)·\x02(소제목) 표시 → k_text 가 굵게 */
function diag_plain($text, $mark = false) {
    $o = [];
    foreach (diag_blocks($text) as $b) {
        $in = str_repeat('   ', (int)($b['lv'] ?? 0));
        if ($b['t'] === 'gap') $o[] = '';
        elseif ($b['t'] === 'h1') $o[] = ($mark ? "\x01" : '') . '■ ' . $b['text'];
        elseif ($b['t'] === 'h2') $o[] = ($mark ? "\x02" : '') . '▶ ' . $b['text'];
        elseif ($b['t'] === 'ol') $o[] = $in . $b['n'] . '. ' . diag_strip($b['text']);
        elseif ($b['t'] === 'ul') $o[] = $in . ($b['lv'] ? '- ' : '• ') . diag_strip($b['text']);
        elseif ($b['t'] === 'p') $o[] = $in . diag_strip($b['text']);
        elseif ($b['t'] === 'table') foreach ($b['rows'] as $i => $r) $o[] = ($mark && $i === 0 ? "\x02" : '') . '  ' . implode('  |  ', $r);
    }
    return implode("\n", $o);
}

/* PDF: 문서 구조대로 (제목·소제목·번호·글머리·들여쓰기·표). $F = PdfFlow */
function pdf_diag($F, $text, $bar = C_BLUE) {
    $bl = diag_blocks($text); $p = $F->pdf;
    if (!$bl) { $F->para('-', 9, C_INK); return; }
    $sz = 9; $lh = $sz * 1.6;
    $item = function ($x, $w, $s, $mk = '', $mkW = 0, $mkBold = false, $mkColor = C_INK) use ($F, $p, $sz, $lh) {
        [$lead, $plain] = diag_lead($s);
        $lines = $p->wrap($plain, $w - $mkW - ($lead !== '' ? 3 : 0), $sz);
        foreach ($lines as $k => $ln) {
            $F->need($lh);
            if ($k === 0 && $mk === '•') $p->rect($x + 1, $F->y + $lh / 2 - 1.2, 2.6, 2.6, $mkColor); // 글머리표 (글꼴에 • 가 없어 네모로)
            elseif ($k === 0 && $mk !== '') $p->text($x, $F->y + ($lh - $sz) / 2, $mk, $sz, $mkBold, $mkColor);
            $tx = $x + $mkW;
            if ($k === 0 && $lead !== '' && strncmp($ln, $lead, strlen($lead)) === 0) { // 앞부분 굵게
                $p->text($tx, $F->y + ($lh - $sz) / 2, $lead, $sz, true, C_INK); $tx += $p->width($lead, $sz, true); $ln = substr($ln, strlen($lead));
            }
            $p->text($tx, $F->y + ($lh - $sz) / 2, $ln, $sz, false, C_INK); $F->y += $lh;
        }
    };
    $prev = '';
    foreach ($bl as $b) {
        $t = $b['t']; $ind = 14 * (int)($b['lv'] ?? 0);
        if ($t === 'gap') { $F->y += 5; }
        elseif ($t === 'h1') {
            $F->need(46); if ($prev !== '') $F->y += 6;
            $p->rect($F->m, $F->y, $F->W, 17, C_PALE); $p->rect($F->m, $F->y, 3, 17, $bar);
            $p->text($F->m + 9, $F->y + 3.4, $p->fit($b['text'], $F->W - 16, 10, true, 8)[0], 10, true, C_NAVY); $F->y += 22;
        } elseif ($t === 'h2') {
            $F->need(34); if ($prev !== '' && $prev !== 'h1') $F->y += 4;
            foreach ($p->wrap($b['text'], $F->W - 6, 9.5, true) as $ln) { $F->need(15); $p->text($F->m + 2, $F->y + 2, $ln, 9.5, true, C_BLUE); $F->y += 15; }
            $F->y += 1;
        } elseif ($t === 'ol') { $mk = $b['n'] . '.'; $item($F->m + 6 + $ind, $F->W - 8 - $ind, $b['text'], $mk, max(15, $p->width($mk, $sz, true) + 5), true, C_NAVY); $F->y += 1.5; }
        elseif ($t === 'ul') { $item($F->m + 8 + $ind, $F->W - 10 - $ind, $b['text'], $b['lv'] ? '–' : '•', 10, false, C_BLUE); $F->y += 1; }
        elseif ($t === 'p') { $item($F->m + 2 + $ind, $F->W - 4 - $ind, $b['text']); $F->y += 2; }
        elseif ($t === 'table' && $b['rows']) {
            $n = max(array_map('count', $b['rows'])); $rows = array_map(function ($r) use ($n) { return array_pad($r, $n, ''); }, $b['rows']);
            $F->y += 3; $F->table($rows, ['size' => 8, 'header' => count($rows) > 1, 'col_w' => diag_col_w($rows)]); $F->y += 6;
        }
        $prev = $t;
    }
    $F->y += 8;
}
/* 표 열 너비: 칸에 든 글 길이에 맞춰 (가장 좁은 칸도 전체의 12% 이상) */
function diag_col_w($rows) {
    $n = max(array_map('count', $rows)); $w = array_fill(0, $n, 4);
    foreach ($rows as $r) foreach ($r as $i => $c) $w[$i] = max($w[$i], min(40, mb_strwidth((string)$c)));
    $tot = array_sum($w); return array_map(function ($v) use ($tot) { return max($v, $tot * 0.12); }, $w);
}

/* 엑셀: 블록마다 한 행 (제목은 굵게·바탕, 항목은 들여쓰기), 표는 표로. 돌려주는 값 = 다음 행 */
function x_diag($x, $ws, $r, $text, $wc = 8) {
    $bl = diag_blocks($text);
    if (!$bl) return x_note($x, $ws, $r, '-', null, $wc);
    $put = function ($v, $st, $per = 92) use ($x, $ws, &$r, $wc) {
        $ws->merges[] = "A$r:" . col_letter($wc) . $r; $id = $x->st->get($st + ['wrap' => true, 'v' => 'top']);
        for ($c = 1; $c <= $wc; $c++) $ws->set($r, $c, $c === 1 ? $v : null, $id);
        $ws->heights[$r] = min(409, max(18, 15.5 * max(1, (int)ceil(text_pt($v, 1) / $per)) + 3)); $r++;
    };
    foreach ($bl as $b) {
        $t = $b['t']; $lv = (int)($b['lv'] ?? 0);
        if ($t === 'gap') { $ws->heights[$r] = 6; $r++; }
        elseif ($t === 'h1') $put($b['text'], ['size' => 11, 'bold' => true, 'color' => C_NAVY, 'fill' => C_PALE, 'indent' => 1]);
        elseif ($t === 'h2') $put($b['text'], ['size' => 10, 'bold' => true, 'color' => C_BLUE]);
        elseif ($t === 'ol') $put($b['n'] . '. ' . diag_strip($b['text']), ['size' => 10, 'indent' => 1 + 2 * $lv], 88 - 6 * $lv);
        elseif ($t === 'ul') $put(($lv ? '– ' : '• ') . diag_strip($b['text']), ['size' => 10, 'indent' => 1 + 2 * $lv], 88 - 6 * $lv);
        elseif ($t === 'p') $put(diag_strip($b['text']), ['size' => 10, 'indent' => 2 * $lv], 92 - 6 * $lv);
        elseif ($t === 'table' && $b['rows']) {
            $n = max(array_map('count', $b['rows'])); $rows = array_map(function ($row) use ($n) { return array_pad($row, $n, ''); }, $b['rows']);
            $r = x_table($x, $ws, $r, $rows, ['header' => count($rows) > 1]);
        }
    }
    return $r + 1;
}
