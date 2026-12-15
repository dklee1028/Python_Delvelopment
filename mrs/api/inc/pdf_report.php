<?php
/* 보고서 PDF — PPT 와 같은 내용을 A4 세로 문서로 이어서 씁니다 (페이지가 넘치면 자동으로 다음 장).
   점검보고서: 표지 머리 · 고객/장비 정보 · 종합 판정 · 장비별 용량/진단 · 점검 항목 결과 · 사용률 · 육안 점검 · 서비스 내역 · 의견 · 서명
   작업계획서: 개요 · 대상 장비 · 상세 절차 · 영향/롤백 · 사전 점검 · 의견 · 서명 */

/* PDF 는 흰 종이에 읽는 글자라 글자용 진한 색(pptx_kit.php 의 *_T)을 씁니다 */

class PdfFlow {
    public $pdf, $y, $ctx, $m = 40, $top = 70, $bottom = 800; public $W; public $sec = null; public $cover = false; // cover = 맨 앞이 표지 (바닥글 없음, 쪽 번호는 다음 쪽부터)
    function __construct($ctx) { $this->pdf = new Pdf(); $this->ctx = $ctx; $this->W = $this->pdf->W - 2 * $this->m; }
    function page($cover = false) {
        $p = $this->pdf; $p->addPage(); $c = $this->ctx; $m = $this->m;
        if ($cover) {
            $p->rect(0, 0, $p->W, 96, C_LIGHT); $p->rect(0, 96, $p->W, 1.5, C_SKY); $p->rect($m, 22, 3.5, 44, C_BLUE);
            $title = $c['report']['type'] === 'workplan' ? $c['plan_title'] : $c['report']['type_label'];
            [$tt, $ts] = $p->fit($title, $this->W - 150, 19, true, 13); $p->text($m + 12, 22 + (19 - $ts) / 2, $tt, $ts, true, C_NAVY); // 긴 제목은 글자를 줄이고, 그래도 길면 … 로 자릅니다
            $p->text($m + 12, 50, implode('  ·  ', array_filter([$c['report']['en'] ?? (!empty($c['report']['done']) ? 'Completion Report' : ($c['report']['type'] === 'workplan' ? 'Work Plan' : 'Inspection Report')), $c['customer']['name'], $c['report']['date']], 'strlen')), 9, false, C_GREY_T);
            if (!$p->imageFit(logo_file(), $m + $this->W - 110, 26, 110, 17, 'r')) $p->text($m, 30, $c['company']['name'] ?: 'DATANEX', 11, true, C_BLUE, 'r', $this->W); // 회사 로고 (없으면 회사명)
            $p->text($m, 50, 'No. ' . $c['report']['no'], 8, false, C_GREY_T, 'r', $this->W);
            $this->y = 116;
        } else {
            $p->rect($m, 28, 3, 16, C_BLUE);
            $right = $p->fit($c['customer']['name'] . ' · ' . $c['report']['date'], $this->W * 0.38, 8, false, 8)[0];
            $ht = $c['report']['type'] === 'workplan' ? $c['plan_title'] : $c['report']['type_label'] . ($c['report']['variant_label'] ? ' · ' . $c['report']['variant_label'] : '');
            $p->text($m + 9, 29, $p->fit($ht, $this->W - 9 - $p->width($right, 8) - 16, 11, true, 11)[0], 11, true, C_NAVY);
            $p->text($m, 31, $right, 8, false, C_GREY_T, 'r', $this->W);
            $p->line($m, 52, $m + $this->W, 52, C_LINE, 0.6);
            $this->y = $this->top;
        }
    }
    function need($h) { if ($this->y + $h > $this->bottom) $this->page(); }
    function gap($h = 10) { $this->y += $h; }
    function section($t) {
        $this->need(90); $p = $this->pdf; // 제목만 페이지 끝에 남지 않도록
        $this->sec = [$p->p, strlen($p->pages[$p->p]), $t, $this->y, 0];
        $this->y += 2; $p->rect($this->m, $this->y + 0.5, 3, 12, C_BLUE);
        $p->text($this->m + 9, $this->y, $t, 11, true, C_NAVY); $this->y += 20; $this->sec[4] = $this->y;
    }
    function para($s, $size = 9, $color = C_INK, $box = null) {
        $p = $this->pdf; $pad = $box ? 9 : 0; $lh = $size * 1.55;
        $lines = $p->wrap($s, $this->W - 2 * $pad - ($box ? 4 : 0), $size);
        $i = 0;
        while ($i < count($lines)) {
            $room = (int)floor(($this->bottom - $this->y - 2 * $pad) / $lh);
            if ($room < 2) { $this->page(); continue; }
            $chunk = array_slice($lines, $i, $room); $h = count($chunk) * $lh + 2 * $pad;
            if ($box) { $p->rect($this->m, $this->y, $this->W, $h, $box['fill'] ?? C_PALE, C_LINE); if (!empty($box['bar'])) $p->rect($this->m, $this->y, 3, $h, $box['bar']); }
            foreach ($chunk as $k => $ln) $p->text($this->m + $pad + ($box ? 4 : 0), $this->y + $pad + $k * $lh + ($lh - $size) / 2, $ln, $size, false, $color);
            $this->y += $h; $i += count($chunk);
        }
        $this->y += 8;
    }
    /* 표. $rows[0] 이 머리줄(header=true). 칸 내용은 자동 줄바꿈, 페이지가 넘으면 머리줄을 다시 그립니다 */
    function table($rows, $o = []) {
        $o += ['col_w' => null, 'header' => true, 'size' => 8, 'align' => [], 'label_cols' => [], 'status_col' => null, 'tint' => null, 'zebra' => true];
        $p = $this->pdf; $n = 0; foreach ($rows as $r) $n = max($n, count($r));
        $cw = $o['col_w'] ?: array_fill(0, $n, 1); $tot = array_sum($cw); $ws = array_map(function ($v) use ($tot) { return $this->W * $v / $tot; }, $cw);
        $sz = max($o['min_size'] ?? 7.5, $o['size']); $lh = $sz * 1.45; $pad = $o['pad'] ?? ($sz < 7.5 ? 4 : 4.5); // 인쇄 기준: 표 글자는 7.5pt 아래로 내리지 않고, 칸 안 여백을 넉넉히
        $head = $o['header'] ? array_shift($rows) : null;
        $lay = function ($r, $isHead) use ($p, $ws, $sz, $pad, $o) { // 칸별 줄 나누기
            $nc = count($r); if ($nc < count($ws)) { $ws = array_slice($ws, 0, $nc - 1) + [$nc - 1 => array_sum(array_slice($ws, $nc - 1))]; } // 칸이 모자라면 마지막 칸을 끝까지 합칩니다
            $cells = [];
            foreach ($ws as $i => $w) {
                $v = $r[$i] ?? ''; $al = is_array($v) ? ($v['align'] ?? null) : null; $mg = is_array($v) ? ['rs' => (int)($v['rs'] ?? 1), 'cont' => !empty($v['cont']), 'last' => !empty($v['last'])] : null; $v = is_array($v) ? ($v['v'] ?? '') : $v;
                $bold = $isHead || in_array($i, $o['label_cols'], true);
                $cf = is_array($r[$i] ?? '') ? [$r[$i]['fill'] ?? null, $r[$i]['color'] ?? null] : [null, null];
                if (is_array($r[$i] ?? '') && !empty($r[$i]['bold'])) $bold = true;
                $tabbed = isset($o['tabs'][$i]) && strpos((string)$v, "\t") !== false; // 세로줄 맞춘 칸(Disk 칸의 파티션 줄)은 줄바꿈하지 않음 (칸 폭을 미리 맞춤)
                $cells[] = [$tabbed ? explode("\n", (string)$v) : $p->wrap((string)$v, $w - 2 * $pad, $sz, $bold), $bold, (string)$v, $w, $al, $mg, $cf];
            }
            return $cells;
        };
        /* 한 행의 [$from, $from+$cnt) 줄만 그립니다 — 한 페이지보다 긴 행은 나눠서 이어 그립니다 */
        $paint = function ($cells, $isHead, $zebra, $from, $cnt, $spanH = []) use ($p, $sz, $lh, $pad, $o) {
            $h = $cnt * $lh + 2 * $pad - 1; $x = $this->m;
            foreach ($cells as $i => [$ls, $bold, $raw, $w, $cal]) {
                $mg = $cells[$i][5] ?? null;
                $fill = $isHead ? C_HEAD : (in_array($i, $o['label_cols'], true) ? C_LIGHT : ($zebra ? C_ZEBRA : null));
                if ($mg && ($mg['cont'] || $mg['rs'] > 1)) { // 여러 행을 합친 칸: 합친 안쪽 가로선은 그리지 않음
                    if ($fill) $p->rect($x, $this->y, $w, $h, $fill);
                    $y0 = $this->y; $y1 = $this->y + $h;
                    $p->line($x, $y0, $x, $y1, C_LINE); $p->line($x + $w, $y0, $x + $w, $y1, C_LINE);
                    if (!$mg['cont']) $p->line($x, $y0, $x + $w, $y0, C_LINE);
                    if ($mg['cont'] && $mg['last']) $p->line($x, $y1, $x + $w, $y1, C_LINE);
                    if ($mg['cont']) { $x += $w; continue; }
                    $al = $cal ?: ($o['align'][$i] ?? 'l'); $off = max(0, (($spanH[$i] ?? $h) - count($ls) * $lh - 2 * $pad) / 2); // 합친 높이의 가운데
                    $color = C_INK;
                    if ($o['status_col'] === $i) { $k = array_search($raw, STATUS_TEXT, true); if ($k && isset(STATUS_TEXT_COLOR[$k])) { $color = STATUS_TEXT_COLOR[$k]; $bold = true; } }
                    foreach ($ls as $k => $ln) $p->text($x + $pad, $this->y + $pad + $off + $k * $lh + ($lh - $sz) / 2, $ln, $sz, $bold, $color, $al, $w - 2 * $pad);
                    $x += $w; continue;
                }
                $cf = $cells[$i][6] ?? [null, null]; if (!$isHead && $cf[0]) $fill = $cf[0]; // 칸마다 지정한 바탕·글자색 (헬스 신호등)
                $p->rect($x, $this->y, $w, $h, $fill, C_LINE, 0.5);
                $color = !$isHead && $cf[1] ? $cf[1] : C_INK;
                if (!$isHead && $o['status_col'] === $i) { $k = array_search($raw, STATUS_TEXT, true); if ($k && isset(STATUS_TEXT_COLOR[$k])) { $color = STATUS_TEXT_COLOR[$k]; $bold = true; } }
                if (!$isHead && $o['tint']) { $t = call_user_func($o['tint'], 0, $i, $raw); if ($t) { $color = $t; $bold = true; } }
                $al = $isHead ? 'c' : ($cal ?: ($o['align'][$i] ?? 'l'));
                foreach (array_slice($ls, $from, $cnt) as $k => $ln) {
                    $ty = $this->y + $pad + $k * $lh + ($lh - $sz) / 2;
                    if (!$isHead && isset($o['tabs'][$i]) && strpos($ln, "\t") !== false) { foreach (explode("\t", $ln) as $j => $sg) $p->text($x + $pad + ($j ? ($o['tabs'][$i][$j - 1] ?? 0) : 0), $ty, $sg, $sz, $bold, $color); continue; } // 탭 칸 = 세로줄 맞춤
                    $p->text($x + $pad, $ty, $ln, $sz, $bold, $isHead ? C_NAVY : $color, $al, $w - 2 * $pad);
                }
                $x += $w;
            }
            $this->y += $h;
        };
        $hc = $head ? $lay($head, true) : null;
        $lines = function ($cells) { return max(1, max(array_map(function ($c) { return count($c[0]); }, $cells))); }; // 행에서 가장 긴 칸의 줄 수
        $headLines = $hc ? $lines($hc) : 0;
        $drawHead = function () use (&$hc, $headLines, $paint) { if ($hc) $paint($hc, true, false, 0, max(1, $headLines)); };
        $room = function () use ($lh, $pad) { return (int)floor(($this->bottom - $this->y - 2 * $pad + 1) / $lh); };
        $fresh = $this->bottom - $this->top - ($hc ? max(1, $headLines) * $lh + 2 * $pad : 0); // 새 페이지에서 쓸 수 있는 높이
        $all = array_values($rows);
        // 짧은 표(쪽의 30% 이하)는 쪽 사이에서 잘리지 않게 통째로 다음 쪽으로. 바로 위에 구역 제목이 있으면 제목도 함께 옮깁니다
        $tot = $hc ? max(1, $headLines) * $lh + 2 * $pad : 0; foreach ($all as $r0) $tot += $lines($lay($r0, false)) * $lh + 2 * $pad - 1;
        if ($tot > $this->bottom - $this->y && $tot <= ($this->bottom - $this->top) * (!empty($o['keep']) ? 0.95 : 0.3) && $this->y > $this->top + 40) {
            $sc = $this->sec;
            if ($sc && $sc[0] === $p->p && abs($sc[4] - $this->y) < 0.5) { $p->pages[$p->p] = substr($p->pages[$p->p], 0, $sc[1]); $this->page(); $this->section($sc[2]); }
            else $this->page();
        }
        $this->need(($hc ? max(1, $headLines) * $lh + 2 * $pad : 0) + $lh + 2 * $pad + 4);
        $drawHead();
        foreach ($rows as $k => $r) {
            $cells = $lay($r, false); $n = $lines($cells);
            // 합친 칸: 합쳐지는 행들의 높이 합 (글자를 가운데에)
            $spanH = []; foreach ($cells as $ci => $c) if (($c[5]['rs'] ?? 1) > 1) { $t = 0; for ($j = $k; $j < $k + $c[5]['rs'] && isset($all[$j]); $j++) $t += $lines($lay($all[$j], false)) * $lh + 2 * $pad - 1; $spanH[$ci] = $t; }
            $from = 0;
            if ($n > $room() && $n * $lh + 2 * $pad <= $fresh) { $this->page(); $drawHead(); } // 다음 장에 통째로 들어가면 넘김
            elseif ($k > 0 && $from === 0 && count($all) - $k === 3 && count($all) > 3) { // 표 끝의 한두 줄만 다음 장에 떨어지지 않게: 마지막 3줄이 다 안 들어가면 3줄을 함께 넘김
                $rest = 0; for ($j = $k; $j < count($all); $j++) $rest += $lines($lay($all[$j], false)) * $lh + 2 * $pad - 1;
                if ($rest > $this->bottom - $this->y && $rest <= $fresh) { $this->page(); $drawHead(); }
            }
            while ($from < $n) {
                $cnt = min($n - $from, $room());
                if ($cnt < 1) { $this->page(); $drawHead(); if ($room() < 1) { $hc = null; $this->page(); } continue; } // 머리줄만으로 한 장이 차면 머리줄 반복을 멈춤
                $paint($cells, false, $o['zebra'] && $k % 2 === 1, $from, $cnt, $spanH); $from += $cnt;
                if ($from < $n) { $this->page(); $drawHead(); }
            }
        }
        $this->y += 10;
    }
    function kpis($items) { // [값, 이름, 색]
        $this->need(52); $p = $this->pdf; $n = count($items); $g = 8; $w = ($this->W - $g * ($n - 1)) / $n;
        foreach ($items as $i => [$v, $l, $c]) {
            $x = $this->m + $i * ($w + $g);
            $p->rect($x, $this->y, $w, 44, C_WHITE, C_LINE); $p->rect($x, $this->y, $w, 2.5, $c);
            $p->text($x, $this->y + 9, $v, 15, true, $c, 'c', $w); $p->text($x, $this->y + 29, $l, 7.5, false, C_GREY_T, 'c', $w);
        }
        $this->y += 54;
    }
    /* 확인 및 서명: [점검자] [고객 확인] 두 칸 + (서명 확인 보고서면) 보고서번호 QR.
       서명본이면 고객 서명 그림과 전자 서명 기록(서명자·일시·IP·원본 PDF 해시)을 함께 넣습니다 */
    function sign() {
        $c = $this->ctx; $e = $c['engineer']; $p = $this->pdf; $cs = $c['customer_sign'] ?? null; $qr = $cs ? '' : (string)($c['sign_qr'] ?? '');
        $bh = 98; $this->need($bh + ($cs ? 40 : 14)); $y = $this->y; $g = 10; $qw = $qr ? 78 : 0;
        $bw = ($this->W - $qw - ($qr ? $g : 0) - $g) / 2;
        $cn = $cs ? trim($cs['name'] . ' ' . $cs['title']) : customer_signer($c);
        $boxes = [['점검자', $c['company']['name'], trim($e['name'] . ' ' . ($e['title'] ?? '')), trim(($e['phone'] ?: ($c['company']['tel'] ?? '')) . ($e['email'] ? '  ' . $e['email'] : '')), $e['sign'] ?? null, '', $e['signed_at'] ?? ''],
            ['고객 확인', $c['customer']['name'], $cn, $cs ? (string)($cs['email'] ?? '') : '', $cs['image'] ?? null, $cs ? ($cs['method'] ?? '') : '', $cs['at'] ?? '']];
        // 서명 아래에 서명한 일시: 실제로 확정·서명한 시각만 (아직이면 손으로 적을 빈 칸)
        foreach ($boxes as $i => [$label, $org, $name, $sub, $img, $tag, $at]) {
            $x = $this->m + $i * ($bw + $g);
            $p->rect($x, $y, $bw, $bh, C_WHITE, C_LINE, 0.6); $p->rect($x, $y, $bw, 19, C_HEAD);
            $p->text($x + 9, $y + 5.5, $label, 8.5, true, C_NAVY);
            [$ot, $os] = $p->fit($org, $bw * 0.55, 7.5, false, 6); $p->text($x + 9, $y + 6, $ot, $os, false, C_GREY_T, 'r', $bw - 18);
            [$nt, $ns] = $p->fit($name !== '' ? $name : ' ', $bw - 18, 10, true, 8); $p->text($x + 9, $y + 27, $nt, $ns, true, C_INK);
            [$st, $ss] = $p->fit($sub, $bw - 18, 7.5, false, 6); $p->text($x + 9, $y + 42, $st, $ss, false, C_GREY_T);
            $p->line($x + 9, $y + $bh - 15, $x + $bw - 9, $y + $bh - 15, C_SKY, 0.6);
            $p->text($x + 9, $y + $bh - 12, sign_when($at), 7, false, $at !== '' ? C_INK : C_GREY_T); if ($tag) $p->text($x + 9, $y + $bh - 12, $tag, 7, false, C_BLUE, 'r', $bw - 18);
            if (!$img || !$p->imageFit($img, $x + $bw * 0.36, $y + 52, $bw * 0.6, 30, 'r')) $p->text($x + 9, $y + $bh - 30, '(인)', 9, false, C_SKY, 'r', $bw - 18);
        }
        if ($qr) {
            $qx = $this->m + $this->W - $qw; pdf_qr($p, $qr, $qx + 6, $y, $qw - 12);
            $p->text($qx, $y + $qw - 9, $c['report']['no'], 6.5, true, C_INK, 'c', $qw);
            $p->text($qx, $y + $qw + 0.5, '종이 서명 시 스캔용', 6, false, C_GREY_T, 'c', $qw);
        }
        $this->y += $bh + 6;
        if ($cs) { // 전자 서명 기록
            $t = '전자 서명 기록 · 서명자 ' . trim($cs['name'] . ' ' . $cs['title']) . ($cs['email'] ? " ({$cs['email']})" : '') . ' · ' . $cs['at'] . ' · ' . ($cs['method'] ?: '전자서명')
                . ($cs['ip'] ? ' · 접속 IP ' . $cs['ip'] : '') . ($cs['doc_sha'] ? ' · 원본 PDF SHA-256 ' . $cs['doc_sha'] . '…' : '') . ' · 보고서 번호 ' . $c['report']['no'];
            $this->para($t, 7, C_GREY_T, ['fill' => C_PALE, 'bar' => C_GREEN]);
        }
    }
    function footers() {
        $p = $this->pdf; $skip = $this->cover ? 1 : 0; $n = count($p->pages) - $skip;
        foreach ($p->pages as $i => $_) { if ($i < $skip) continue; $p->p = $i;
            $p->line($this->m, 816, $this->m + $this->W, 816, C_LINE, 0.5);
            $p->text($this->m, 821, ($this->ctx['company']['name'] ?: 'DATANEX') . '  ·  ' . $this->ctx['report']['no'], 7.5, false, C_GREY_T);
            $p->text($this->m, 821, ($i + 1 - $skip) . ' / ' . $n, 7.5, true, C_GREY_T, 'r', $this->W);
        }
    }
}

/* 표지 한 쪽: 큰 제목 · [고객명] · 덧붙일 줄 · 제출 회사(로고가 있으면 로고). 고객 양식과 표준 보고서·현장 점검표가 함께 씁니다 */
function pdf_cover($F, $cv, $acc = C_BLUE, $logo = null) {
    // 표지: 왼쪽 정렬 한 축(로고 → 문서 종류 → 제목 → 고객명 → 문서 정보 표 → 확인란 → 제출 회사). 인쇄를 생각해 면 색은 얇은 띠 하나만 씁니다
    $p = $F->pdf; $p->addPage(); $m = 56; $W = $p->W - 2 * $m;
    $p->rect(0, 0, $p->W, 7, $acc);
    $std = logo_file();
    if (!$p->imageFit($logo ?: $std, $m, 52, 150, 24, 'l')) $p->text($m, 56, $cv['company'] ?? 'DATANEX', 15, true, C_BLACK);
    $en = (string)($cv['en'] ?? ($F->ctx['report']['en'] ?? ''));
    if ($en !== '') $p->text($m, 232, mb_strtoupper($en), 9.5, true, $acc);
    [$tt, $ts] = $p->fit($cv['title'], $W, 36, true, 20); $p->text($m, 252, $tt, $ts, true, C_BLACK);
    $p->rect($m, 304, 54, 3, $acc);
    [$ct, $cs] = $p->fit($cv['customer'], $W, 20, true, 12); $p->text($m, 326, $ct, $cs, true, C_NAVY);
    // 문서 정보: '이름  값' 줄은 표로, 그 밖의 줄은 한 줄 글로
    $y = 392; $p->line($m, $y, $m + $W, $y, C_NAVY, 0.9);
    foreach ($cv['lines'] as $ln) {
        $kv = preg_split('/\s{2,}/u', trim((string)$ln), 2);
        if (count($kv) === 2) { $p->text($m + 4, $y + 9, $kv[0], 9, true, C_GREY_T); $p->text($m + 96, $y + 9, $p->fit($kv[1], $W - 100, 10.5, false, 8)[0], 10.5, false, C_INK); }
        else $p->text($m + 4, $y + 9, $p->fit($kv[0], $W - 8, 10.5, false, 8)[0], 10.5, false, C_INK);
        $y += 27; $p->line($m, $y, $m + $W, $y, C_LINE, 0.6);
    }
    $p->line($m, 772, $m + $W, 772, C_LINE, 0.6);
    $p->text($m, 780, $cv['company'] ?? 'DATANEX', 9, true, C_INK);
    $no = (string)($F->ctx['report']['no'] ?? ''); if ($no !== '') $p->text($m, 780, $no, 8.5, false, C_GREY_T, 'r', $W);
    if (!empty($cv['confirm'])) { // 담당 엔지니어 확인 · 고객 확인 (등록한 엔지니어 서명, 고객 서명본이면 고객 서명 그림)
        $cs = $F->ctx['customer_sign'] ?? null; $g = 16; $bw = ($W - $g) / 2; $x0 = $m; $y = 600; $bh = 104;
        $boxes = [['담당 엔지니어 확인', $cv['confirm']['eng_org'], $cv['confirm']['eng_name'], $cv['confirm']['eng_sign'] ?? null, sign_when($F->ctx['engineer']['signed_at'] ?? '')],
            ['고객 확인', $cv['customer'], $cs ? trim($cs['name'] . ' ' . $cs['title']) : $cv['confirm']['cust_name'], $cs['image'] ?? null, sign_when($cs['at'] ?? '')]];
        foreach ($boxes as $i => [$t, $org, $name, $img, $sub]) { $x = $x0 + $i * ($bw + $g);
            $p->rect($x, $y, $bw, $bh, C_WHITE, C_LINE, 0.8); $p->rect($x, $y, $bw, 22, C_HEAD); $p->text($x + 10, $y + 6.5, $t, 9.5, true, C_NAVY);
            $p->text($x + 10, $y + 31, $p->fit($org, $bw - 20, 8.5, false, 7)[0], 8.5, false, C_GREY_T);
            $p->text($x + 10, $y + 48, $p->fit($name !== '' ? $name : ' ', $bw * 0.55, 12, true, 8)[0], 12, true, C_INK);
            $p->line($x + 10, $y + $bh - 18, $x + $bw - 10, $y + $bh - 18, C_LINE, 0.6);
            $p->text($x + 10, $y + $bh - 13.5, $sub, 7.5, false, C_GREY_T);
            if (!$img || !$p->imageFit($img, $x + $bw * 0.5, $y + 30, $bw * 0.45, 50, 'r')) $p->text($x + 10, $y + 56, '(인)', 9, false, C_GREY, 'r', $bw - 20);
        }
    }
    $F->cover = true;
}
/* 점검 이력 전용 쪽 (최근 3년, 이번 점검 줄은 굵게) */
function pdf_history($F, $H, $blank = 0) {
    $F->page(); $F->section('점검 이력 (Inspection History)');
    $rows = [$H['head']];
    foreach ($H['rows'] as $i => $r) $rows[] = $i === $H['cur'] ? array_map(function ($v) { return ['v' => $v, 'bold' => true]; }, $r) : $r;
    for ($i = 0; $i < $blank; $i++) $rows[] = [(string)(count($H['rows']) + $i + 1), ' ', '', '', '', ''];
    if (count($rows) === 1) $rows[] = ['-', '', '', '', '', '기록된 점검 이력이 없습니다.'];
    $F->table($rows, ['col_w' => [0.5, 1.2, 1.2, 1.1, 0.8, 4.2], 'size' => 7.5, 'align' => ['c', 'c', 'c', 'c', 'c', 'l'], 'status_col' => null]);
    $F->y -= 4; $F->para('점검일 기준 최근 ' . INC_HISTORY_YEARS . '년(' . $H['from'] . ' 이후) 이력입니다.' . ($H['cur'] !== null ? ' 굵은 줄이 이번 점검입니다.' : ''), 7, C_GREY_T);
}
function pdf_front($F) { // 표지 → 점검 이력 → 본문 첫 쪽
    $c = $F->ctx; if (!empty($c['cover'])) pdf_cover($F, $c['cover']);
    if (!empty($c['history'])) pdf_history($F, $c['history']);
    $F->page(true);
}
function pdf_vis_tint($r, $c, $v) { return vis_tint($r, $c, $v, C_RED_T, C_GREEN_T); }
function pdf_find_rows($e) { // PPT 와 달리 잘라 내지 않고 전체 문장
    $rows = [['등급', '구분', '진단 내용', '권고 조치']];
    foreach ($e['analysis']['findings'] as $f) $rows[] = [STATUS_TEXT[$f['severity']] ?? $f['severity'], $f['category'], $f['title'] . ($f['detail'] ? ' - ' . $f['detail'] : ''), $f['recommendation']];
    if (count($rows) === 1) $rows[] = no_finding_row($e);
    return $rows;
}
function pdf_customer($F) {
    $c = $F->ctx['customer']; $r = $F->ctx['report'];
    $F->section('고객 정보 (Customer Info)');
    $rows = [['고객명', $c['name'], '점검일', $r['date']], ['위치', $c['site'] ?: $c['address'] ?: '-', '보고서 생성일', $r['made']], ['고객 담당', implode(' / ', array_filter([$c['contact_name'], $c['contact_phone']])) ?: '-', '보고서 번호', $r['no']]];
    if ($r['service_codes']) $rows[] = ['서비스', implode('  ', array_map(function ($x) use ($r) { return (in_array($x, $r['service_codes'], true) ? '■ ' : '□ ') . $x; }, SERVICE_CODES)), '', ''];
    $F->table($rows, ['col_w' => [1.2, 3.2, 1.2, 2.4], 'header' => false, 'label_cols' => [0, 2], 'size' => 8.5]);
}
function pdf_equipment_list($F) {
    $F->section('장비 현황 (Equipment Status)');
    $rows = array_merge([['No.', 'System', 'Model', 'S/N', 'OS', 'Disk', '판정']], equip_rows($F->ctx['equipments']));
    $p = $F->pdf;
    // 모든 칸이 가장 긴 줄 그대로 한 줄에 들어가는 폭. 표 너비를 넘으면 글자를 조금씩 줄이고, 남는 폭은 Disk 칸에
    // Disk 칸의 ADP 파티션 줄(P1~P4)은 탭으로 나뉘어 있어 같은 위치에 세로줄을 맞춰 그림
    $tl = tab_lines($rows, 5);
    for ($sz = 7.5; $sz > 5.4; $sz -= 0.5) {
        $dz = max(7.5, $sz); $mw = function ($t) use ($p, $dz) { return $p->width($t, $dz); }; $stops = tab_stops($tl, $mw, $dz * 0.9); // 표는 7.5pt 아래로 그리지 않으므로 그리는 크기로
        $cw = []; for ($c = 0; $c < 7; $c++) { $w = 0; foreach ($rows as $i => $r) foreach (explode("\n", cell_v($r[$c])) as $ln) $w = max($w, $c === 5 && $i > 0 ? tab_width($ln, $stops, $mw) : $p->width($ln, $sz, $i === 0)); $cw[$c] = $w + 2 * 4 + 2; }
        if (array_sum($cw) <= $F->W) break;
    }
    $cw[5] += max(0, $F->W - array_sum($cw));
    $F->table($rows, ['col_w' => array_values($cw), 'size' => $sz, 'status_col' => 6, 'zebra' => false, 'align' => ['c', 'l', 'l', 'l', 'l', 'l', 'c'], 'tabs' => $tl ? [5 => $stops] : []]);
}
/* 디스크 구성·부품 (로그 + 부품 DB) */
function pdf_disks($F, $e) {
    $d = disk_report_rows($e);
    if ($d['layout']) {
        $F->section('디스크 구성 (Disk Configuration)');
        $F->table($d['layout'], ['col_w' => [1.5, 0.9, 0.6, 0.7, 0.8, 0.6, 1.4, 1.0], 'size' => 8, 'align' => array_fill(0, 8, 'c')]);
        if ($d['aggrs']) $F->table([['애그리거트별', $d['aggrs']]], ['col_w' => [1.2, 6.8], 'header' => false, 'label_cols' => [0], 'size' => 7.5]);
        $F->para($d['note'], 7, C_GREY_T);
    }
}
/* 종합 판정 및 장비 헬스: 판정 카드 + 확인이 필요한 영역 + 장비 × 영역 신호등 표 */
const PDF_SOFT = ['critical' => 'F6E4E1', 'warning' => 'F6EEDC', 'normal' => 'E2F0E8', 'na' => 'FFFFFF'];
function pdf_hcolor($st) { return $st === 'na' ? C_GREY_T : (STATUS_TEXT_COLOR[$st] ?? C_INK); }
function pdf_health($F) {
    $B = health_board($F->ctx); $st = $B['status']; $p = $F->pdf;
    $F->section('현재 장비 운영 건전성 평가 (Health Overview)'); $F->need(80);
    $cw = 130; $h = 74; $y = $F->y; $m = $F->m;
    $p->rect($m, $y, $cw, $h, $st === 'na' ? C_PALE : PDF_SOFT[$st]); $p->rect($m, $y + 6, 3, $h - 12, pdf_hcolor($st));
    $p->text($m + 12, $y + 8, '종합 판정', 8, true, C_GREY_T);
    $p->text($m + 12, $y + 22, $B['word'], 22, true, pdf_hcolor($st));
    $p->text($m + 12, $y + 52, $p->fit($B['summary'], $cw - 18, 7, false, 6)[0], $p->fit($B['summary'], $cw - 18, 7, false, 6)[1], false, C_INK);
    $nx = $m + $cw + 8; $nw = $F->W - $cw - 8; $multi = count($F->ctx['equipments']) > 1;
    $p->rect($nx, $y, $nw, $h, C_PALE, C_LINE); $p->text($nx + 9, $y + 7, '확인이 필요한 영역', 8, true, C_NAVY);
    $L = [];
    foreach (array_slice($B['notes'], 0, 5) as [$sv, $lab, $seq, $note]) $L[] = [$sv, HEALTH_MARK[$sv] . ' ' . HEALTH_WORD[$sv] . ' · ' . $lab . ($multi ? " (#$seq)" : '') . ($note !== '' ? ' — ' . $note : '')];
    if (count($B['notes']) > 5) $L[] = ['na', '… 외 ' . (count($B['notes']) - 5) . '건 (장비별 페이지 참조)'];
    if (!$L) $L[] = ['normal', $st === 'na' ? '판정할 로그가 없습니다. 장비 로그를 넣으면 판정합니다.' : '로그로 확인한 모든 영역이 정상입니다.'];
    foreach ($L as $i => [$sv, $ln]) $p->text($nx + 9, $y + 20 + $i * 10, $p->fit($ln, $nw - 18, 7.5)[0], 7.5, false, $sv === 'na' ? C_GREY_T : ($sv === 'normal' ? C_INK : pdf_hcolor($sv)));
    $F->y += $h + 8;
    $rows = [array_merge(['장비', '판정', '점수'], array_map(function ($l) { return str_replace('·', "·\n", $l); }, $B['labels']))]; // 영역 이름은 가운뎃점에서 줄을 바꿉니다 (낱말 중간에서 끊기지 않게)
    foreach ($B['rows'] as $r) {
        $c = ['#' . $r['seq'] . ' ' . $r['name'], ['v' => HEALTH_WORD[$r['status']], 'color' => pdf_hcolor($r['status']), 'bold' => true], $r['score'] === null ? '-' : (string)$r['score']];
        foreach ($B['keys'] as $k) { $v = $r['domains'][$k] ?? 'na'; $c[] = ['v' => HEALTH_MARK[$v] . ' ' . HEALTH_WORD[$v], 'color' => pdf_hcolor($v), 'fill' => PDF_SOFT[$v], 'bold' => !in_array($v, ['na', 'normal'], true)]; }
        $rows[] = $c;
    }
    $F->table($rows, ['col_w' => array_merge([1.9, 0.8, 0.7], array_fill(0, count($B['keys']), 1.12)), 'size' => 7, 'min_size' => 7, 'zebra' => false, 'align' => array_merge(['l'], array_fill(0, count($B['keys']) + 2, 'c'))]);
    $F->y -= 6; $F->para("● 정상  ▲ 주의  ■ 위험  – 확인 못 함(로그에 해당 출력 없음, 판정 제외)\n" . HEALTH_RULE_TEXT, 7, C_GREY_T);
}
function pdf_health_criteria($F) {
    $F->section('판정 기준 (Health Criteria)');
    $rows = health_criteria_rows();
    $rows[0] = ['점검 영역', ['v' => '● 정상', 'color' => C_GREEN_T], ['v' => '▲ 주의', 'color' => C_AMBER_T], ['v' => '■ 위험', 'color' => C_RED_T]];
    $F->table($rows, ['col_w' => [1.3, 2.6, 2.6, 2.6], 'size' => 7.5, 'label_cols' => [0], 'align' => ['c', 'l', 'l', 'l']]);
}
/* 장비 페이지: 영역별 신호등 한 줄 */
function pdf_domain_chips($F, $e) {
    $h = $e['analysis']['health'] ?? null; if (!$h) return; $p = $F->pdf; $F->need(34);
    $n = count($h['domains']); $g = 4; $w = ($F->W - $g * ($n - 1)) / $n;
    foreach ($h['domains'] as $i => $d) {
        $st = $d['status']; $x = $F->m + $i * ($w + $g);
        $p->rect($x, $F->y, $w, 26, PDF_SOFT[$st] === 'FFFFFF' ? C_PALE : PDF_SOFT[$st], $st === 'na' ? C_LINE : null);
        $p->text($x, $F->y + 4, $p->fit($d['label'], $w - 4, 6.5, true, 5)[0], 6.5, true, $st === 'na' ? C_GREY_T : C_NAVY, 'c', $w);
        $p->text($x, $F->y + 14, HEALTH_MARK[$st] . ' ' . HEALTH_WORD[$st], 7, true, pdf_hcolor($st), 'c', $w);
    }
    $F->y += 34;
}
/* 구성: 1) 종합(판정·고객·장비·범위·육안·서비스·진단 의견) 2) 장비마다 새 페이지에서 그 장비 내용만 3) 마지막 페이지에 최종 Comment·점검자 서명 */
/* 장비 한 대의 로그 내용: 디스크 구성 · Aggregate · 볼륨 · 로그 분석 진단 (고른 것만). 보고서와 현장 점검표가 함께 씁니다 */
function pdf_eq_part($F, $e, $ctx, $k) {
    if (!inc_on($ctx, $k)) return;
    if ($k === 'disks') pdf_disks($F, $e);
    elseif ($k === 'aggr') { $F->section('Aggregate 현황'); $F->table(p_aggr_rows($e, 12), ['col_w' => [1.3, 1.8, 1.0, 1.0, 0.8, 1.0], 'size' => 7.5, 'align' => ['l', 'l', 'r', 'r', 'r', 'r']]); }
    elseif ($k === 'vol') { $F->section('볼륨 현황 (사용률 상위)'); $F->table(p_vol_rows($e, 10), ['col_w' => [1.2, 1.8, 1.0, 1.0, 0.8, 0.8, 1.0], 'size' => 7.5, 'status_col' => 6, 'align' => ['l', 'l', 'r', 'r', 'r', 'r', 'c']]); }
    elseif ($k === 'findings') { $F->section('로그 분석 진단 (Diagnostic Findings)'); $F->table(pdf_find_rows($e), ['col_w' => [0.8, 0.9, 4.2, 2.8], 'size' => 7.5, 'status_col' => 0, 'align' => ['c', 'c', 'l', 'l']]); pdf_evidence($F, $e); }
}
/* 진단 근거: 진단마다 로그에서 확인한 실제 내용 (이벤트 이름별 건수·시각·노드·메시지, 볼륨, 헬스 알림). 2026-12-15 */
function pdf_evidence($F, $e) {
    $fs = ev_findings($e); if (!$fs) return;
    $F->gap(2); $F->para('진단 근거 (로그에서 확인한 내용)', 9, C_NAVY);
    $W = ['events' => [[2.6, 0.6, 1.7, 3.8], ['l', 'c', 'l', 'l']], 'volumes' => [[2.2, 0.8, 1.5, 1.5, 2.2], ['l', 'r', 'l', 'l', 'l']], 'alerts' => [[2.2, 1.6, 4.9], ['l', 'l', 'l']], 'lines' => [[1], ['l']]];
    foreach ($fs as $f) {
        $v = $f['evidence']; $rows = ev_evidence_table($v, 10); if (!$rows) continue;
        $F->para('■ ' . $f['title'], 8, C_INK);
        [$cw, $al] = $W[$v['kind']] ?? $W['lines'];
        $F->table($rows, ['col_w' => $cw, 'size' => 7.5, 'align' => $al]);
        $more = count($v['rows']) - 10; $note = trim(($more > 0 ? "외 {$more}" . ($v['kind'] === 'events' ? '종' : '줄') . '은 엑셀 보고서에 있습니다. ' : '') . ($v['note'] ?? ''));
        if ($note !== '') $F->para($note, 7, C_GREY_T);
    }
}
function pdf_eq_data($F, $e, $ctx) { foreach (inc_seq($ctx, ['disks', 'aggr', 'vol', 'findings']) as $k) pdf_eq_part($F, $e, $ctx, $k); } // 고른 순서대로
/* 기본 현황 표 (모든 장비): 첫 칸 = 장비, 판정 칸은 색 */
const PDF_STD_W = ['sum_disk' => [1.5, 1.4, 0.8, 0.5, 0.6, 0.7, 0.5, 1.2, 0.9], 'sum_aggr' => [1.5, 1.4, 1.9, 1.0, 1.0, 0.8, 1.0], 'sum_vol' => [1.5, 1.2, 1.9, 0.9, 0.9, 0.7, 0.9],
    'sum_inode' => [1.6, 1.6, 2.6, 1.0, 1.0], 'sum_net' => [1.4, 0.7, 1.1, 1.9, 2.0, 1.1]];
const PDF_STD_A = ['sum_disk' => ['l', 'l', 'c', 'c', 'c', 'c', 'c', 'c', 'c'], 'sum_aggr' => ['l', 'l', 'l', 'r', 'r', 'r', 'r'], 'sum_vol' => ['l', 'l', 'l', 'r', 'r', 'r', 'c'], 'sum_inode' => ['l', 'l', 'l', 'r', 'c'], 'sum_net' => ['l', 'c', 'l', 'l', 'l', 'l']];
const PDF_STD_ST = ['sum_vol' => 6, 'sum_inode' => 4];
function pdf_ck_tint($r, $c, $v) { $k = std_ck_tint($v); return $c >= 3 && $k ? STATUS_TEXT_COLOR[$k] : null; }
function pdf_std_sections($F, $ctx) {
    foreach (std_sections($ctx, 30) as $x) {
        $F->section($x['title']);
        if (!$x['rows']) { $F->para($x['note'], 8, C_GREY_T); continue; }
        if ($x['key'] === 'sum_cmd') { $n = count($x['rows'][0]) - 3;
            $F->table($x['rows'], ['col_w' => array_merge([1.2, 2.0, 2.4], array_fill(0, $n, max(0.6, min(1.2, 3.6 / max(1, $n))))), 'size' => $n > 4 ? 6.5 : 7.2, 'label_cols' => [0], 'align' => array_merge(['l', 'l', 'l'], array_fill(0, $n, 'c')), 'tint' => 'pdf_ck_tint']);
            $F->y -= 4; $F->para($x['note'], 7, C_GREY_T); continue; }
        $F->table($x['rows'], ['col_w' => PDF_STD_W[$x['key']], 'size' => 7.2, 'align' => PDF_STD_A[$x['key']]] + (isset(PDF_STD_ST[$x['key']]) ? ['status_col' => PDF_STD_ST[$x['key']]] : []));
        if ($x['note'] !== '') { $F->y -= 4; $F->para($x['note'], 7, C_GREY_T); }
    }
}
/* 장비 한 대의 조각 하나 (kpi·hw·lun·util·disks·aggr·vol·findings). 장비별 쪽과 1대 보고서의 한 흐름이 함께 씀 */
function pdf_eq_piece($F, $e, $ctx, $k) {
    $S = $ctx['report']['sections']; $a = $e['analysis']; $pa = $e['parsed']; $cap = $a['capacity'] ?? ['total_gb' => 0, 'pct' => 0, 'used_gb' => 0];

            if ($k === 'kpi' && !empty($S['system'])) {
                $L = $e['disk_layout'] ?? null; [$fd, $sp, $dseen] = disk_kpi($pa, $L); $failed = (int)$fd;
                if (inc_on($ctx, 'kpi')) { $F->kpis([[($a['score'] ?? '-') . '', '건강 점수', !empty($a['health']['judged']) ? (STATUS_TEXT_COLOR[$a['status']] ?? C_BLUE) : C_GREY_T],
                    [$cap['total_gb'] ? $cap['pct'] . '%' : '-', '데이터 용량 사용률', ($cap['pct'] ?? 0) >= 95 ? C_RED_T : (($cap['pct'] ?? 0) >= 85 ? C_AMBER_T : C_BLUE)],
                    [(string)$a['counts']['critical'], 'Critical 진단', $a['counts']['critical'] ? C_RED_T : C_GREEN_T],
                    [(string)$a['counts']['warning'], 'Warning 진단', $a['counts']['warning'] ? C_AMBER_T : C_GREEN_T],
                    [$fd, 'Failed Disk · Spare ' . $sp, !$dseen ? C_GREY_T : ($failed ? C_RED_T : C_GREEN_T)]]);
                pdf_domain_chips($F, $e); }
            } elseif ($k === 'hw') {
                if (inc_on($ctx, 'hw') && ($ht = lv_hw_table($e))) { $F->section('하드웨어 사양 (sysconfig -a)'); $F->table($ht, ['size' => 7.5, 'col_w' => [1.3, 0.9, 0.8, 1.0, 0.9, 3.1]]); if (($hn = lv_hw_note($e)) !== '') $F->para($hn, 7.5, C_GREY_T); }
            } elseif ($k === 'lun') {
                if (inc_on($ctx, 'lun')) { [$lt, $ln] = lv_lun_table($e, 30); if ($lt) { $F->section('LUN 현황' . ($ln > 30 ? " (30/{$ln}개)" : " ({$ln}개)")); $F->table($lt, ['size' => 7, 'col_w' => [1.0, 3.0, 0.8, 0.8, 1.7, 0.7], 'align' => ['l', 'l', 'r', 'c', 'l', 'c']]); } }
            } elseif ($k === 'util') {
                if (!empty($S['util']) && !empty($e['util'])) { [$un, $ui] = util_tables($e['util'], 12); if ($un || $ui) { $F->section('시스템 사용률 (CPU · 디스크 · 네트워크)'); if ($un) $F->table($un, ['size' => 7.5, 'col_w' => [1.2, 1.4, 1.4, 1.8, 0.8]]); if ($ui) $F->table($ui, ['size' => 7.5, 'col_w' => [1.2, 1.4, 0.8, 1.0, 1.0, 0.8, 0.8]]); } }
            } elseif (!empty($S['system'])) pdf_eq_part($F, $e, $ctx, $k);
}
/* 장비 한 대의 점검 항목 결과 (명령어별 결과·확인 내용) */
function pdf_eq_checks($F, $e, $ctx) {
    if (empty($ctx['report']['sections']['checks']) || empty($e['cmd_checks'])) return;
    $F->section('점검 항목 결과' . (std_one($ctx) ? ' (Check Results by Command)' : ''));
    $rows = [['구분', '항목', '명령어', '결과', '확인 내용']]; $last = '';
    foreach ($e['cmd_checks'] as $c) { $rows[] = [($c['group'] !== $last ? $c['group'] : ''), $c['point'], $c['cmd'], STATUS_TEXT[$c['status']] ?? '', $c['summary']]; $last = $c['group']; }
    $F->table($rows, ['col_w' => [1.1, 2.0, 2.4, 0.8, 3.2], 'size' => 6.8, 'status_col' => 3, 'align' => ['l', 'l', 'l', 'c', 'l']]);
}
/* 로그 보정 참고 (2026-12-15): 잘리거나 뒤섞인 로그를 바로잡아 읽었거나 뺀 조각이 있으면 장비 내용 끝에 한 줄 */
function pdf_repair_note($F, $e) { $t = eq_repair_line($e); if ($t !== '') { $F->y -= 2; $F->para($t, 7, C_GREY_T); } }
function build_pdf_inspection($ctx, $path) {
    $F = new PdfFlow($ctx); pdf_front($F); $r = $ctx['report']; $st = $r['overall_status'] ?: 'normal';
    // 공용 기본 구성 (2026-12-11): 고객 정보 → 운영 건전성 평가 → 장비 현황 → 디스크·AGGR·볼륨·inode·네트워크 현황 (모든 장비 한 표)
    pdf_customer($F);
    if (inc_on($ctx, 'health')) pdf_health($F);
    pdf_equipment_list($F);
    $one = std_one($ctx); $e1 = $one ? $ctx['equipments'][0] : null; // 1대: 장비별 쪽 없이 한 흐름
    if ($one) foreach (['kpi', 'hw'] as $k) pdf_eq_piece($F, $e1, $ctx, $k);
    pdf_std_sections($F, $ctx);
    if ($one) { foreach (['lun', 'util'] as $k) pdf_eq_piece($F, $e1, $ctx, $k); pdf_eq_checks($F, $e1, $ctx); pdf_eq_piece($F, $e1, $ctx, 'findings'); pdf_repair_note($F, $e1); }
    $S = $r['sections']; $eqs = $ctx['equipments'];
    foreach (inc_seq($ctx, ['criteria', 'scope', 'visual']) as $k) { // 종합 구역: 고른 순서대로
        if ($k === 'criteria' && inc_on($ctx, 'criteria')) pdf_health_criteria($F);
        if ($k === 'scope' && inc_on($ctx, 'scope')) { $F->section('점검 범위 (Scope)'); $F->table($ctx['scope'], ['col_w' => [1.4, 6.6], 'header' => false, 'label_cols' => [0], 'size' => 8.5]); }
        if ($k === 'visual' && $eqs && !empty($S['visual'])) {
            $F->section('육안 점검 (Visual Inspection)');
            $rows = [array_merge(['점검 항목'], array_map(function ($e) { return '#' . $e['seq'] . ' ' . $e['name']; }, $eqs))];
            foreach (VISUAL_ITEMS as [$vk, $label]) { $rw = [$label]; foreach ($eqs as $e) $rw[] = vis_mark($e['visual'][$vk] ?? ''); $rows[] = $rw; }
            $F->table($rows, ['col_w' => array_merge([3.0], array_fill(0, count($eqs), 1.4)), 'size' => 8, 'label_cols' => [0], 'align' => array_merge(['l'], array_fill(0, count($eqs), 'c')), 'tint' => 'pdf_vis_tint', 'keep' => true]);
        }
    }
    foreach ($r['service'] as $sv) { $F->section('서비스 작업 내역 – ' . $sv['title']); $F->table($sv['rows'], ['col_w' => [1.3, 6.7], 'header' => false, 'label_cols' => [0], 'size' => 8]); }
    $F->section("엔지니어 진단 의견 (Engineer's Opinion)"); pdf_diag($F, $ctx['diagnosis'], STATUS_TEXT_COLOR[$st] ?? C_BLUE); // 제목·번호·표 구조대로
    // 장비별: 장비마다 새 페이지
    foreach ($one ? [] : $eqs as $e) {
        if (empty($S['system']) && empty($S['checks']) && empty($S['util'])) break;
        $F->page();
        $a = $e['analysis']; $pa = $e['parsed']; $cap = $a['capacity'] ?? ['total_gb' => 0, 'pct' => 0, 'used_gb' => 0];
        $p = $F->pdf;
        $p->rect($F->m, $F->y, $F->W, 24, C_LIGHT);
        [$bt, $bs] = $p->fit("System {$e['seq']}  |  " . trim("{$e['vendor']} {$e['model']}") . "  (S/N: {$e['serial']})", $F->W - 130, 10, true, 8);
        $p->text($F->m + 10, $F->y + 7 + (10 - $bs) / 2, $bt, $bs, true, C_NAVY);
        $p->text($F->m, $F->y + 7, !empty($a['health']['judged']) ? (STATUS_TEXT[$a['status']] ?? '') . ' · ' . $a['score'] . '점' : NA_TEXT . ' (로그 없음)', 9, true, !empty($a['health']['judged']) ? (STATUS_TEXT_COLOR[$a['status']] ?? C_NAVY) : C_GREY_T, 'r', $F->W - 10);
        $F->y += 30;
        $F->table([['시스템명', $e['name'], 'OS 버전 (로그)', $e['os_version'] !== '' ? $e['os_version'] : '']], ['col_w' => [1.0, 3.0, 1.2, 2.8], 'header' => false, 'label_cols' => [0, 2], 'size' => 8]);
        $part = function ($k) use ($F, $e, $ctx) { pdf_eq_piece($F, $e, $ctx, $k); };
        $ordered = !empty($ctx['inc_order']); // 순서를 정했으면 그 순서대로(사용률 포함), 아니면 지금까지처럼 사용률은 점검 항목 결과 뒤
        foreach (inc_seq($ctx, $ordered ? ['kpi', 'hw', 'disks', 'aggr', 'vol', 'lun', 'findings', 'util'] : ['kpi', 'hw', 'disks', 'aggr', 'vol', 'lun', 'findings']) as $k) $part($k);
        pdf_eq_checks($F, $e, $ctx);
        if (!$ordered) $part('util');
        pdf_repair_note($F, $e);
    }
    // 마지막 장비 내용 바로 아래에 최종 Comment + 점검자·고객 서명 (자리가 모자라면 다음 페이지로)
    $F->gap(6); $F->need(200);
    $F->section('엔지니어 최종 Comment'); $F->para($ctx['final_comment'], 9, C_INK, ['fill' => C_LIGHT]);
    $F->need(150); $F->section('점검자 확인 및 서명'); $F->sign(); $F->footers();
    file_put_contents($path, $F->pdf->output());
}
function build_pdf_workplan($ctx, $path) {
    $F = new PdfFlow($ctx); pdf_front($F); $pl = $ctx['plan']; $c = $ctx['customer'];
    $F->section('작업 개요');
    $rows = [['고객사', $c['name'], '작업 일정', $pl['schedule'] ?? $ctx['report']['date']], ['작업 장소', $pl['location'] ?? ($c['site'] ?: $c['address']), '작업 종류', $ctx['report']['subtype_label'] ?: '-'],
        ['작업 목적', ['v' => $pl['purpose'] ?? '-']], ['작업 대상', ['v' => $pl['target'] ?? '-']], ['작업자', $pl['workers'] ?? ($ctx['engineer']['name'] ?? ''), '의사 결정자', $pl['decision_maker'] ?? '-'],
        ['서비스 중단', ['v' => $pl['downtime'] ?? '-']]];
    $F->table($rows, ['col_w' => [1.2, 3.0, 1.2, 2.6], 'header' => false, 'label_cols' => [0, 2], 'size' => 8.5]);
    pdf_equipment_list($F);
    $F->section('상세 작업 절차');
    $rows = [['No.', '단계', '작업 내용', '세부 사항', '영향', '소요(분)']];
    foreach ($pl['steps'] ?? [] as $s) $rows[] = [$s['no'] ?? '', $s['phase'] ?? '', $s['activity'] ?? '', $s['detail'] ?? '', $s['impact'] ?? '', $s['minutes'] ?? ''];
    if (count($rows) === 1) $rows[] = ['-', '-', '등록된 절차가 없습니다.', '', '', ''];
    $F->table($rows, ['col_w' => [0.6, 1.0, 2.4, 3.0, 1.0, 0.7], 'size' => 7.5, 'align' => ['c', 'l', 'l', 'l', 'l', 'c']]);
    $F->section('롤백 계획'); $F->para(trim(($pl['rollback'] ?? '') . (!empty($pl['rollback_criteria']) ? "\n\n롤백 기준: " . $pl['rollback_criteria'] : '')) ?: '-', 8.5, C_INK, ['fill' => C_PALE]);
    foreach ($ctx['report']['service'] as $sv) { $F->section('서비스 작업 내역 – ' . $sv['title']); $F->table($sv['rows'], ['col_w' => [1.3, 6.7], 'header' => false, 'label_cols' => [0], 'size' => 8]); }
    $eqs = $ctx['equipments'];
    if ($eqs && inc_on($ctx, 'visual')) { $F->section('사전 점검 (육안)'); $rows = [array_merge(['점검 항목'], array_map(function ($e) { return '#' . $e['seq'] . ' ' . $e['name']; }, $eqs))];
        foreach (VISUAL_ITEMS as [$k, $label]) { $rw = [$label]; foreach ($eqs as $e) $rw[] = vis_mark($e['visual'][$k] ?? ''); $rows[] = $rw; }
        $F->table($rows, ['col_w' => array_merge([3.0], array_fill(0, count($eqs), 1.4)), 'size' => 8, 'label_cols' => [0], 'align' => array_merge(['l'], array_fill(0, count($eqs), 'c')), 'tint' => 'pdf_vis_tint', 'keep' => true]); }
    if (trim($ctx['diagnosis']) !== '') { $F->section('작업 리스크 진단 · 의견'); pdf_diag($F, $ctx['diagnosis']); }
    $F->section('엔지니어 최종 Comment'); $F->para($ctx['final_comment'], 9, C_INK, ['fill' => C_LIGHT]);
    $F->need(150); $F->section('확인 및 서명'); $F->sign(); $F->footers();
    file_put_contents($path, $F->pdf->output());
}
function build_pdf($ctx, $path) { !empty($ctx['report']['done']) ? build_pdf_done($ctx, $path) : ($ctx['report']['type'] === 'workplan' ? build_pdf_workplan($ctx, $path) : build_pdf_inspection($ctx, $path)); }

/* 현장 점검표 (인쇄용): 고객에 등록된 장비 기준 점검표. 현장에서 체크·서명한 뒤 스캔해 보고서에 붙입니다.
   $d: company, customer{name,address,site}, equipments[{name,model,serial,os,location}], engineer, signer, qr, no, type_label,
       inc[항목 => 켬] (없으면 예전처럼 육안 점검·특이사항만), eq_ctx[장비별 로그 내용], history[점검 이력 표]
   점검 정보·점검 대상 장비·서명란은 항상 들어가고, 표지·점검 이력·육안 점검·특이사항과 로그 내용(디스크·Aggregate·볼륨·진단·명령어별 결과)은 고른 것만 들어갑니다 */
/* 빈 양식: 장비마다 고른 표를 빈 줄로 (값은 현장에서 손으로 적음). 칸 이름·줄 수·추가 표는 출력 창에서 정한 구성(spec)대로 */
function pdf_blank_table($F, $title, $cols, $rows, $lead = []) {
    $F->section($title); $n = count($cols); $t = [$cols];
    if ($lead) foreach ($lead as $r) $t[] = array_pad($r, $n, ' '); else for ($i = 0; $i < $rows; $i++) $t[] = array_fill(0, $n, ' ');
    $F->table($t, ['size' => 8, 'pad' => 6.5, 'zebra' => false, 'keep' => count($t) <= 14, 'col_w' => array_map(function ($c, $i) use ($lead) { // 칸 너비: 이름 길이에 맞추고, 길게 적는 칸(내용·조치·비고)은 넓게
            if ($lead && $i < 3) return [1.1, 1.9, 2.2][$i];
            $w = (strlen($c) + mb_strlen($c)) / 4 * 0.42; // 한글 1, 영문·숫자 0.5 로 센 길이
            return preg_match('/내용|조치|비고|의견|사유|Remarks|Note/iu', $c) ? max(2.4, $w) : max(0.9, min(3.2, $w));
        }, $cols, array_keys($cols))]);
}
function pdf_sheet_blank($F, $d, $on) {
    $sp = $d['spec']; $p = $F->pdf; $cmds = $d['cmd_items'] ?? [];
    $keys = array_values(array_filter(inc_seq($F->ctx, ['disks', 'aggr', 'vol', 'findings']), $on));
    $each = array_values(array_filter($sp['extra'], function ($x) { return $x['each']; })); $once = array_values(array_filter($sp['extra'], function ($x) { return !$x['each']; }));
    if ($keys || $cmds || $each) foreach ($d['equipments'] as $i => $e) {
        $F->need(130); $p->rect($F->m, $F->y, $F->W, 22, C_LIGHT);
        [$bt, $bs] = $p->fit('#' . ($i + 1) . "  {$e['name']}" . ($e['model'] !== '' ? "  |  {$e['model']}" : ''), $F->W - 150, 9.5, true, 7.5); $p->text($F->m + 10, $F->y + 6 + (9.5 - $bs) / 2, $bt, $bs, true, C_NAVY);
        $p->text($F->m, $F->y + 7, '현장 작성', 8, false, C_GREY_T, 'r', $F->W - 10); $F->y += 28;
        foreach ($keys as $k) pdf_blank_table($F, BLANK_TABLES[$k][0], $sp['tables'][$k]['cols'], $sp['tables'][$k]['rows']);
        if ($cmds) { $last = ''; $lead = [];
            foreach ($cmds as $c) { $lead[] = [$c['group'] !== $last ? $c['group'] : ' ', $c['point'], $c['cmd']]; $last = $c['group']; }
            pdf_blank_table($F, BLANK_TABLES['cmd'][0], array_merge(['구분', '항목', '명령어'], $sp['tables']['cmd']['cols']), 0, $lead);
        }
        foreach ($each as $x) pdf_blank_table($F, $x['title'], $x['cols'], $x['rows']);
    }
    foreach ($once as $x) pdf_blank_table($F, $x['title'], $x['cols'], $x['rows']);
}
/* 로그 포함 점검표에서 로그를 고르지 않은 장비: 다른 장비와 같은 표(고른 항목)를 빈 줄로 넣어 현장에서 손으로 적게 합니다. 값은 넣지 않습니다 */
function pdf_sheet_nolog($F, $d, $on, $e) {
    $keys = array_values(array_filter(inc_seq($F->ctx, ['disks', 'aggr', 'vol', 'findings']), $on)); $cmds = $d['cmd_items'] ?? [];
    if (!$keys && !$cmds) return; $p = $F->pdf;
    $F->need(130); $p->rect($F->m, $F->y, $F->W, 22, C_LIGHT);
    [$bt, $bs] = $p->fit("#{$e['seq']}  {$e['name']}  |  " . trim(($e['vendor'] ?? '') . ' ' . $e['model']), $F->W - 190, 9.5, true, 7.5); $p->text($F->m + 10, $F->y + 6 + (9.5 - $bs) / 2, $bt, $bs, true, C_NAVY);
    $p->text($F->m, $F->y + 7, '로그 없음 · 현장 작성', 8, false, C_GREY_T, 'r', $F->W - 10); $F->y += 28;
    foreach ($keys as $k) pdf_blank_table($F, BLANK_TABLES[$k][0], BLANK_TABLES[$k][1], BLANK_TABLES[$k][2]);
    if ($cmds) { $last = ''; $lead = [];
        foreach ($cmds as $c) { $lead[] = [$c['group'] !== $last ? $c['group'] : ' ', $c['point'], $c['cmd']]; $last = $c['group']; }
        pdf_blank_table($F, BLANK_TABLES['cmd'][0], array_merge(['구분', '항목', '명령어'], BLANK_TABLES['cmd'][1]), 0, $lead);
    }
}
function build_pdf_sheet($d, $path) {
    $eng = $d['engineer']; $eqs = $d['equipments']; $inc = $d['inc'] ?? ['visual' => true, 'memo' => true];
    $on = function ($k) use ($inc) { return !empty($inc[$k]); };
    $ctx = ['report' => ['type' => 'sheet', 'type_label' => '현장 점검표', 'en' => 'Field Inspection Checklist', 'no' => $d['no'], 'date' => $d['date'] ?: '', 'variant_label' => ''],
        'customer' => ['name' => $d['customer']['name'], 'contact_name' => $d['signer']['name'] ?? '', 'contact_position' => $d['signer']['position'] ?? ''],
        'company' => ['name' => $d['company'], 'tel' => $eng['phone'] ?? ''], 'engineer' => $eng, 'sign_qr' => $d['qr'], 'inc' => $inc, 'inc_order' => $d['inc_order'] ?? null];
    $F = new PdfFlow($ctx); $p = $F->pdf; $box = '□';
    if ($on('cover')) pdf_cover($F, ['en' => 'Field Inspection Checklist', 'title' => '현장 점검표', 'customer' => $d['customer']['name'], 'lines' => array_values(array_filter([$d['type_label'] . (!empty($d['blank']) ? ' · 현장 작성용 빈 양식' : ''), $d['date'] ? '점검일  ' . $d['date'] : '', '문서 번호  ' . $d['no']], 'strlen')), 'company' => $d['company'],
        'confirm' => ['eng_org' => $d['company'], 'eng_name' => trim(($eng['name'] ?? '') . ' ' . ($eng['title'] ?? '')), 'eng_sign' => $eng['sign'] ?? null, 'cust_name' => trim(($d['signer']['name'] ?? '') . ' ' . ($d['signer']['position'] ?? ''))]]);
    if ($on('history') && !empty($d['history'])) pdf_history($F, $d['history'], $d['history']['cur'] === null ? 1 : 0); // 이번 점검을 손으로 적을 빈 줄
    $F->page(true);
    $F->section('점검 정보');
    $F->table([['고객사', $d['customer']['name'], '점검 일시', '20     .      .      .        :'],
        ['설치 위치', $d['customer']['site'] ?: ($d['customer']['address'] ?: '-'), '점검 구분', implode('   ', array_map(function ($t) use ($d, $box) { return ($t === $d['type_label'] ? '■' : $box) . ' ' . $t; }, ['정기점검', '특별점검', '작업']))],
        ['점검자', trim(($eng['name'] ?? '') . ' ' . ($eng['title'] ?? '')) ?: ' ', '고객 담당', trim(($d['signer']['name'] ?? '') . ' ' . ($d['signer']['position'] ?? '')) ?: ' ']],
        ['col_w' => [1.1, 3.1, 1.1, 2.7], 'header' => false, 'label_cols' => [0, 2], 'size' => 8.5]);
    $F->section('점검 대상 장비 (' . count($eqs) . '대)');
    $rows = [['No.', '시스템명', '모델', 'S/N', 'OS 버전', '설치 위치', '로그 수집']];
    $lc = empty($d['blank']) ? array_values($d['eq_ctx'] ?? []) : []; // 로그 포함: 이 점검표에 쓴 로그의 수집일(로그에서 확인된 날짜만). 로그가 없으면 현장에서 체크
    foreach (array_values($eqs) as $i => $e) $rows[] = ['#' . ($i + 1), $e['name'], $e['model'] ?: '-', $e['serial'] ?: '-', $e['os'] ?: '', $e['location'] ?: '', !empty($lc[$i]['has_log']) ? (($lc[$i]['log_at'] ?? '') !== '' ? $lc[$i]['log_at'] : '수집일 미확인') : $box . ' 완료'];
    $F->table($rows, ['col_w' => [0.5, 1.6, 1.2, 1.4, 1.0, 1.2, 0.9], 'size' => 7.5, 'align' => ['c', 'l', 'l', 'l', 'l', 'l', 'c']]);
    if (!empty($d['blank'])) pdf_sheet_blank($F, $d, $on);
    // 로그 내용 (고른 것만, 로그가 있는 장비만): 장비마다 디스크·Aggregate·볼륨·진단 + 명령어별 결과와 현장 확인 칸
    $anyLog = (bool)array_filter($d['eq_ctx'] ?? [], function ($e) { return !empty($e['has_log']); });
    foreach (!empty($d['blank']) ? [] : ($d['eq_ctx'] ?? []) as $e) {
        if (empty($e['has_log'])) { if ($anyLog) pdf_sheet_nolog($F, $d, $on, $e); continue; } // 로그를 고르지 않은 장비: 같은 표를 빈칸으로 (현장에서 적음)
        $pa = (array)$e['parsed']; $c2 = $ctx; $c2['inc'] = ['disks' => $on('disks') && disk_report_rows($e)['layout'], 'aggr' => $on('aggr') && !empty($pa['aggregates']), 'vol' => $on('vol') && !empty($pa['volumes']), 'findings' => $on('findings')];
        if (!array_filter($c2['inc']) && empty($e['cmd_checks'])) continue;
        $F->need(120); $p->rect($F->m, $F->y, $F->W, 22, C_LIGHT);
        [$bt, $bs] = $p->fit("#{$e['seq']}  {$e['name']}  |  " . trim(($e['vendor'] ?? '') . ' ' . $e['model']), $F->W - 190, 9.5, true, 7.5); $p->text($F->m + 10, $F->y + 6 + (9.5 - $bs) / 2, $bt, $bs, true, C_NAVY);
        $p->text($F->m, $F->y + 7, '로그 기준 · 수집 ' . (($e['log_at'] ?? '') !== '' ? $e['log_at'] : '일자 미확인'), 8, false, C_GREY_T, 'r', $F->W - 10); $F->y += 28;
        pdf_eq_data($F, $e, $c2);
        if (!empty($e['cmd_checks'])) {
            $F->section('점검 항목 결과 (로그) · 현장 확인');
            $rows = [['구분', '항목', '명령어', '결과', '확인 내용', '현장 확인']]; $last = '';
            foreach ($e['cmd_checks'] as $c) { $rows[] = [($c['group'] !== $last ? $c['group'] : ''), $c['point'], $c['cmd'], STATUS_TEXT[$c['status']] ?? '', $c['summary'], $box . ' 확인']; $last = $c['group']; }
            $F->table($rows, ['col_w' => [1.1, 1.9, 2.2, 0.8, 2.7, 0.8], 'size' => 6.8, 'status_col' => 3, 'align' => ['l', 'l', 'l', 'c', 'l', 'c']]);
        }
    }
    if (trim((string)($d['diagnosis'] ?? '')) !== '') { // 엔지니어가 검토·확정한 진단 의견 (출력 창에서 켠 경우만)
        $F->section('엔지니어 진단 의견 (AI 조언 검토 · 확정)'); pdf_diag($F, $d['diagnosis']);
    }
    // 육안 점검: 한 표에 장비 3대씩 (칸마다 정상/비정상/N/A 체크)
    foreach (inc_seq($ctx, ['visual', 'memo']) as $zk) { // 고른 순서대로
    if ($zk === 'visual' && $on('visual')) foreach (array_chunk($eqs, 3, true) as $ci => $chunk) {
        $F->section('육안 점검 (Visual Inspection)' . (count($eqs) > 3 ? ' · ' . ($ci + 1) . '/' . ceil(count($eqs) / 3) : ''));
        $rows = [array_merge(['점검 항목'], array_map(function ($i) use ($eqs) { return '#' . ($i + 1) . ' ' . $eqs[$i]['name']; }, array_keys($chunk)))];
        foreach (VISUAL_ITEMS as [, $label]) { $rw = [$label]; foreach ($chunk as $_) $rw[] = "$box 정상   $box 비정상   $box N/A"; $rows[] = $rw; }
        $F->table($rows, ['keep' => true, 'col_w' => array_merge([2.2], array_fill(0, count($chunk), 2.0)), 'size' => 7.5, 'label_cols' => [0], 'align' => array_merge(['l'], array_fill(0, count($chunk), 'c'))]);
    }
    if ($zk === 'memo' && $on('memo')) {
        $F->section('특이사항 · 조치 내용');
        $nl = count($eqs) <= 3 ? 3 : 5; $bh = $nl * 20 + 8; $F->need($bh + 6); $y = $F->y; $p->rect($F->m, $y, $F->W, $bh, C_WHITE, C_LINE, 0.6);
        for ($i = 1; $i <= $nl; $i++) $p->line($F->m + 10, $y + $i * 20, $F->m + $F->W - 10, $y + $i * 20, C_TRACK, 0.5);
        $F->y += $bh + 8;
    }
    }
    $F->need(150); $F->section('확인 및 서명'); $F->sign();
    $F->para('이 점검표는 현장 점검 기록용입니다. 점검 후 서명받은 점검표를 사진이나 스캔으로 MRS 보고서 화면의 [현장 점검표 스캔 올리기]에 올려 주세요. 오른쪽 QR 로 ' . ($d['qr_kind'] === 'report' ? '보고서를' : '고객·점검일을') . ' 확인할 수 있습니다.', 7, C_GREY_T);
    $F->footers();
    file_put_contents($path, $p->output());
}
