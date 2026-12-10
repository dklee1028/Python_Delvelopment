<?php
/* 완료 보고서 (v40, 사용자 지시 2026-12-10 "작업일지와 점검.보고서를 물 흐르듯 연계") — 장애 처리·작업을 끝낸 뒤 고객에게 내는 문서.
   작업계획서와 같은 '작업 문서' 틀(report_type = workplan)을 쓰고 mrs_report.doc_mode = 'done' 으로 구분합니다.
   그래서 번호·잠금·서명·메일·포함 항목·PPT/엑셀/PDF 세 가지 출력은 작업계획서와 똑같이 움직이고, 내용만 다릅니다:
     개요 / 작업 대상 / 원인 / 작업 내용 상세(일시·내용·작업자) / 교체·납품 부품 / 결과·조치 후 상태 / 향후 계획·권고 / 작업 후 점검(육안) / 진단 의견 / 담당자 / 최종 Comment
   값은 엔지니어가 넣은 것만 씁니다. 지원 건의 작업 일지 기록은 엔지니어가 골라 가져온 것만 들어갑니다 (자동으로 넣지 않음). 비어 있는 칸은 '-' */

function report_is_done($r) { return ($r['report_type'] ?? '') === 'workplan' && ($r['doc_mode'] ?? '') === 'done'; }
function done_title($sub) { return $sub === 'incident' ? '장애처리 보고서' : ($sub === 'etc' || !isset(WORK_SUBTYPES[$sub]) ? '작업 완료 보고서' : WORK_SUBTYPES[$sub] . ' 완료 보고서'); }
/* 작업 문서의 이름: '디스크 교체 작업계획서' / '디스크 교체 완료 보고서' / '장애처리 보고서' */
function work_doc_label($r) { return report_is_done($r) ? done_title((string)$r['work_subtype']) : trim((WORK_SUBTYPES[$r['work_subtype']] ?? '') . ' 작업계획서'); }
/* 완료 보고서의 작업 내용 줄: 적은 순서 그대로 1, 2, 3 … (작업계획서처럼 단계 이름으로 번호를 다시 매기지 않음. phase 칸은 '일시'로 씀) */
function done_steps($steps) {
    $out = []; foreach (array_values((array)$steps) as $i => $st) { $st = (array)$st; $st['no'] = (string)($i + 1); $st['phase'] = trim((string)($st['phase'] ?? '')); $out[] = $st; }
    return $out;
}
function done_dash($v) { $v = trim((string)$v); return $v === '' ? '-' : $v; }
function done_parts($pl) {
    $out = []; foreach ((array)($pl['parts'] ?? []) as $p) { $p = (array)$p; $row = [trim((string)($p['name'] ?? '')), trim((string)($p['pn'] ?? '')), trim((string)($p['sn'] ?? '')), trim((string)($p['qty'] ?? '')), trim((string)($p['note'] ?? ''))];
        if (implode('', $row) !== '') $out[] = $row; }
    return $out;
}
function done_is_fault($ctx) { return ($ctx['report']['subtype'] ?? '') === 'incident'; }
function done_overview($ctx) {
    $pl = $ctx['plan']; $c = $ctx['customer']; $eng = $ctx['engineer'];
    return [['고객사', $c['name'], '작업 일시', done_dash($pl['schedule'] ?? '')],
        ['작업 장소', done_dash(($pl['location'] ?? '') ?: ($c['site'] ?: $c['address'])), '구분', $ctx['report']['subtype_label'] ?: '-'],
        ['담당 엔지니어', done_dash(trim(($eng['name'] ?? '') . ' ' . ($eng['title'] ?? ''))), '고객 담당', done_dash(trim($c['contact_name'] . ' ' . $c['contact_position']))],
        [done_is_fault($ctx) ? '장애 내용' : '작업 내용', ['v' => done_dash($pl['purpose'] ?? ''), 'span' => 3]]];
}
function done_step_rows($ctx) {
    $rows = [['No', '일시', '작업 내용', '세부 사항', '작업자', '비고']];
    foreach ($ctx['plan']['steps'] ?? [] as $s) $rows[] = [$s['no'] ?? '', $s['phase'] ?? '', $s['activity'] ?? '', $s['detail'] ?? '', $s['who'] ?? '', $s['impact'] ?? ''];
    return $rows;
}

/* ---------- PDF ---------- */
function build_pdf_done($ctx, $path) {
    $F = new PdfFlow($ctx); pdf_front($F); $pl = $ctx['plan']; $fault = done_is_fault($ctx);
    $F->section('개요');
    $ov = done_overview($ctx); $last = array_pop($ov);
    $F->table(array_merge($ov, [[$last[0], ['v' => $last[1]['v']]]]), ['col_w' => [1.2, 3.0, 1.2, 2.6], 'header' => false, 'label_cols' => [0, 2], 'size' => 8.5]);
    pdf_equipment_list($F);
    if ($fault || trim((string)($pl['cause'] ?? '')) !== '') { $F->section('원인'); $F->para(done_dash($pl['cause'] ?? ''), 8.5, C_INK, ['fill' => C_PALE]); }
    $F->section($fault ? '조치 경과' : '작업 내용 상세');
    $rows = done_step_rows($ctx); if (count($rows) === 1) $rows[] = ['-', '-', '적은 내용이 없습니다.', '', '', ''];
    $F->table($rows, ['col_w' => [0.5, 1.4, 2.3, 3.0, 1.0, 1.0], 'size' => 7.5, 'align' => ['c', 'l', 'l', 'l', 'l', 'l']]);
    $parts = done_parts($pl);
    if ($parts) { $F->section('교체 · 납품 부품'); $F->table(array_merge([['부품명', 'Part No.', 'S/N', '수량', '비고']], $parts), ['col_w' => [2.4, 1.6, 2.4, 0.6, 1.6], 'size' => 8, 'align' => ['l', 'l', 'l', 'c', 'l']]); }
    $F->section($fault ? '조치 후 상태' : '결과'); $F->para(done_dash($pl['result'] ?? ''), 8.5, C_INK, ['fill' => C_PALE]);
    if (trim((string)($pl['followup'] ?? '')) !== '') { $F->section('향후 계획 · 권고'); $F->para(trim((string)$pl['followup']), 8.5, C_INK, ['fill' => C_PALE]); }
    foreach ($ctx['report']['service'] as $sv) { $F->section('서비스 작업 내역 – ' . $sv['title']); $F->table($sv['rows'], ['col_w' => [1.3, 6.7], 'header' => false, 'label_cols' => [0], 'size' => 8]); }
    $eqs = $ctx['equipments'];
    if ($eqs && inc_on($ctx, 'visual')) { $F->section('작업 후 점검 (육안)'); $rows = [array_merge(['점검 항목'], array_map(function ($e) { return '#' . $e['seq'] . ' ' . $e['name']; }, $eqs))];
        foreach (VISUAL_ITEMS as [$k, $label]) { $rw = [$label]; foreach ($eqs as $e) $rw[] = vis_mark($e['visual'][$k] ?? ''); $rows[] = $rw; }
        $F->table($rows, ['col_w' => array_merge([3.0], array_fill(0, count($eqs), 1.4)), 'size' => 8, 'label_cols' => [0], 'align' => array_merge(['l'], array_fill(0, count($eqs), 'c')), 'tint' => 'pdf_vis_tint', 'keep' => true]); }
    if (trim($ctx['diagnosis']) !== '') { $F->section('진단 · 의견'); pdf_diag($F, $ctx['diagnosis']); }
    $ws = array_values(array_filter((array)($pl['workers'] ?? []), function ($w) { return trim(implode('', array_map('strval', (array)$w))) !== ''; }));
    if ($ws) { $F->section('담당자 정보'); $rows = [['회사', '이름', '역할', '연락처']]; foreach ($ws as $w) $rows[] = [$w['company'] ?? '', $w['name'] ?? '', $w['role'] ?? '', $w['phone'] ?? ''];
        $F->table($rows, ['col_w' => [2.2, 1.6, 1.8, 2.4], 'size' => 8]); }
    $F->section('엔지니어 최종 Comment'); $F->para($ctx['final_comment'], 9, C_INK, ['fill' => C_LIGHT]);
    $F->need(150); $F->section('확인 및 서명'); $F->sign(); $F->footers();
    file_put_contents($path, $F->pdf->output());
}

/* ---------- PPT (16:9): 개요·담당자·대상 장비 / 작업 내용 상세 / 원인·결과·부품·진단 / 작업 후 점검·최종 의견 ---------- */
function build_done_pptx($ctx, $path) {
    $prs = new Pptx(WIDE_W, WIDE_H); $sw = WIDE_W; $sh = WIDE_H; $plan = $ctx['plan']; $L = cm(1.3); $W = $sw - 2 * $L; $pages = [];
    $eng = $ctx['engineer']; $fault = done_is_fault($ctx); $bottom = $sh - cm(1.1); $gap = cm(0.6); $hw = (int)(($W - $gap) / 2);
    $box = function ($s, $x, $y, $w, $h, $text, $size = 9) { k_rect($s, $x, $y, $w, $h, C_PALE, C_LINE); k_text($s, $x + cm(0.25), $y + cm(0.1), $w - cm(0.5), $h - cm(0.2), fit_lines($text, max(1, (int)(($h - cm(0.2)) / cm(0.45))), max(10, (int)($w / cm(0.3)))), $size, false, C_INK, 'l', 't', 1.15); };

    if (!empty($ctx['cover'])) p_cover($prs, $ctx['cover'], C_BLUE, null, $ctx);
    // 1. 제목 + 개요 + 담당자 + 대상 장비
    $s = $prs->slide(); $pages[] = $s;
    k_rect($s, 0, 0, $sw, cm(4.4), C_LIGHT); k_rect($s, 0, cm(4.4), $sw, cm(0.06), C_SKY); k_rect($s, $L, cm(0.9), cm(1.6), cm(0.12), C_BLUE);
    k_text($s, $L, cm(1.15), $W - cm(8), cm(0.7), $ctx['customer']['name'], 12, false, C_GREY);
    k_text($s, $L, cm(1.85), $W - cm(8), cm(1.3), $ctx['plan_title'], 24, true, C_NAVY);
    k_text($s, $L, cm(3.25), $W - cm(8), cm(0.6), "{$ctx['report']['subtype_label']} · 작성일 {$ctx['report']['date']} · No. {$ctx['report']['no']}", 9.5, false, C_GREY);
    k_logo($s, $sw - $L - cm(5.0), cm(1.5), cm(5.0));
    k_text($s, $sw - $L - cm(7), cm(2.3), cm(7), cm(1.3), "작성: {$ctx['company']['name']}\n" . trim($eng['name'] . ' ' . $eng['title']), 9.5, false, C_INK, 'r');
    $y = cm(4.9); $lw = (int)($W * 0.6); $rw = $W - $lw - $gap; $rx = $L + $lw + $gap;
    $ly = wide_sub($s, $L, $y, $lw, '개요');
    $lb = k_table($s, $L, $ly, $lw, done_overview($ctx), ['col_w' => [1.2, 3.0, 1.2, 2.6], 'header' => false, 'label_cols' => [0, 2], 'size' => 9, 'row_h' => cm(0.78), 'align' => ['c', 'l', 'c', 'l']]);
    $ry = wide_sub($s, $rx, $y, $rw, '담당자 / 연락처');
    $rows = [['회사', '이름', '역할', '연락처']];
    foreach (array_slice((array)($plan['workers'] ?? []), 0, 5) as $w) $rows[] = [$w['company'] ?? '', $w['name'] ?? '', $w['role'] ?? '', $w['phone'] ?? ''];
    if (count($rows) === 1) $rows[] = [$ctx['company']['name'], $eng['name'], '작업 책임', $eng['phone']];
    $rb = k_table($s, $rx, $ry, $rw, $rows, ['col_w' => [1.5, 1.1, 1.1, 1.7], 'size' => 8.5, 'row_h' => cm(0.6)]);
    $y = max($lb, $rb) + cm(0.4);
    $y = wide_sub($s, $L, $y, $W, '작업 대상');
    $rows = [['No', 'System', 'Model', 'S/N', 'OS', 'HA', '상태']];
    foreach ($ctx['equipments'] as $e) $rows[] = [$e['seq'], $e['name'], $e['model'], clip($e['serial'], 34), $e['os_version'], $e['ha_type'], eq_status_text($e)];
    $rh = max(cm(0.5), min(cm(0.7), (int)(($bottom - $y) / (count($rows) + 0.5))));
    k_table($s, $L, $y, $W, array_slice($rows, 0, max(2, (int)(($bottom - $y) / $rh))), ['col_w' => [0.5, 1.8, 1.8, 3.2, 1.5, 1.0, 1.0], 'size' => 8.5, 'row_h' => $rh, 'status_col' => 6]);

    // 2. 작업 내용 상세 (넘치면 이어서)
    $all = array_slice(done_step_rows($ctx), 1); $head = ['No', '일시', '작업 내용', '세부 사항', '작업자', '비고'];
    if (!$all) $all[] = ['-', '-', '적은 내용이 없습니다.', '', '', ''];
    $i = 0; $n = count($all);
    do {
        $s = $prs->slide(); $pages[] = $s; $y = wide_title($s, $ctx, $fault ? '조치 경과' : '작업 내용 상세', '1'); $avail = $bottom - $y - cm(0.2);
        $o = ['col_w' => [0.5, 1.7, 2.6, 4.6, 1.0, 1.2], 'size' => 9, 'row_h' => cm(0.6), 'align' => ['c', 'l', 'l', 'l', 'c', 'l']];
        $rows = [$head];
        while ($i < $n) {
            $try = array_merge($rows, [$all[$i]]);
            if (count($rows) > 1 && measure_h($sw, $sh, function ($ts, $yy) use ($L, $W, $try, $o) { return k_table($ts, $L, $yy, $W, $try, $o); }) > $avail - cm(0.3)) break;
            $rows = $try; $i++;
        }
        $h0 = measure_h($sw, $sh, function ($ts, $yy) use ($L, $W, $rows, $o) { return k_table($ts, $L, $yy, $W, $rows, $o); });
        $o['row_h'] = min(cm(0.9), cm(0.6) + (int)(max(0, $avail - $h0) / count($rows))); // 남는 높이를 행에 나눔 (너무 벌어지지 않게 0.9cm 까지)
        k_table($s, $L, $y, $W, $rows, $o);
    } while ($i < $n);

    // 3. 원인 · 결과 · 향후 계획 (왼쪽) / 교체·납품 부품 · 진단 의견 (오른쪽)
    $s = $prs->slide(); $pages[] = $s; $y = wide_title($s, $ctx, $fault ? '원인 · 조치 후 상태' : '결과 · 향후 계획', '2');
    $parts = done_parts($plan); $follow = trim((string)($plan['followup'] ?? '')); $cause = trim((string)($plan['cause'] ?? ''));
    $secs = []; if ($fault || $cause !== '') $secs[] = ['원인', done_dash($cause)]; $secs[] = [$fault ? '조치 후 상태' : '결과', done_dash($plan['result'] ?? '')]; if ($follow !== '') $secs[] = ['향후 계획 · 권고', $follow];
    $bh = (int)(($bottom - $y - count($secs) * cm(0.65) - (count($secs) - 1) * cm(0.25)) / count($secs)); $ly = $y;
    foreach ($secs as [$t, $v]) { $ly = wide_sub($s, $L, $ly, $hw, $t); $box($s, $L, $ly, $hw, $bh, $v); $ly += $bh + cm(0.25); }
    $rx = $L + $hw + $gap; $ry = $y;
    if ($parts) { $ry = wide_sub($s, $rx, $ry, $hw, '교체 · 납품 부품');
        $ry = k_table($s, $rx, $ry, $hw, array_merge([['부품명', 'Part No.', 'S/N', '수량', '비고']], array_slice($parts, 0, 8)), ['col_w' => [2.0, 1.4, 2.0, 0.6, 1.2], 'size' => 8, 'row_h' => cm(0.55), 'align' => ['l', 'l', 'l', 'c', 'l']]) + cm(0.3); }
    $ry = wide_sub($s, $rx, $ry, $hw, '진단 · 의견 (엔지니어 검토)'); $bxh = max(cm(1.5), $bottom - $ry);
    k_rect($s, $rx, $ry, $hw, $bxh, C_PALE, C_LINE); k_rect($s, $rx, $ry, cm(0.12), $bxh, p_ov_color($ctx));
    k_text($s, $rx + cm(0.35), $ry + cm(0.15), $hw - cm(0.5), $bxh - cm(0.3), fit_lines($ctx['diagnosis'], (int)(($bxh - cm(0.4)) / cm(0.45)), (int)($hw / cm(0.3))), 9.5, false, C_INK, 'l', 't', 1.15);

    // 4. 작업 후 점검(육안) + 최종 의견·서명
    $s = $prs->slide(); $pages[] = $s; $y = wide_title($s, $ctx, '작업 후 점검 · 최종 의견', '3'); $eqs = $ctx['equipments']; $vis = inc_on($ctx, 'visual');
    $cw = $vis ? $hw : $W;
    $ly = wide_sub($s, $L, $y, $cw, '엔지니어 최종 Comment'); $ch = max(cm(1.6), $bottom - $ly - cm(2.3));
    $box($s, $L, $ly, $cw, $ch, $ctx['final_comment']);
    k_table($s, $L, $ly + $ch + cm(0.25), $cw, [['작성자', trim($eng['name'] . ' ' . $eng['title']), '연락처', $eng['phone']], ['이메일', $eng['email'], '고객 확인', sign_cell(customer_signer($ctx))]],
        ['col_w' => [0.9, 2.1, 0.9, 2.1], 'header' => false, 'label_cols' => [0, 2], 'size' => 8.5, 'row_h' => cm(0.62), 'align' => ['c', 'l', 'c', 'l']]);
    if (!empty($eng['sign']) && is_file($eng['sign'])) k_image_fit($s, $eng['sign'], $L + (int)($cw * 3 / 6) - cm(2.4), $ly + $ch + cm(0.27), cm(2.0), cm(0.56));
    if ($vis) { $rx = $L + $hw + $gap; $ry = wide_sub($s, $rx, $y, $hw, '작업 후 점검 (육안) 결과');
        $rows = [array_merge(['점검 항목'], array_map(function ($e) { return '#' . $e['seq']; }, $eqs))];
        foreach (VISUAL_ITEMS as [$k, $label]) { $r = [$label]; foreach ($eqs as $e) $r[] = vis_mark($e['visual'][$k] ?? ''); $rows[] = $r; }
        $rh = min(cm(0.85), (int)(($bottom - $ry) / (count(VISUAL_ITEMS) + 1.3)));
        k_table($s, $rx, $ry, $hw, $rows, ['col_w' => array_merge([2.4], array_fill(0, count($eqs), 1)), 'size' => 8, 'row_h' => $rh, 'label_cols' => [0], 'align' => array_merge(['l'], array_fill(0, count($eqs), 'c')), 'tint' => 'vis_tint']); }
    if (!empty($ctx['history'])) { $hn = count($ctx['history']['rows']);
        for ($i = 0; $i < max(1, $hn); $i += 16) { $s = $prs->slide(); $pages[] = $s; $y = wide_title($s, $ctx, '점검 이력', ''); p_history($s, $ctx, $y, $sw, $i, 16, $L); } }
    foreach ($pages as $i => $p) wide_footer($p, $ctx, $i + 1);
    $prs->save($path);
}

/* ---------- 엑셀 ---------- */
function x_done($x, $ctx) {
    $ws = $x->sheet('완료보고', 1); $ws->landscape = true; $plan = $ctx['plan']; $fault = done_is_fault($ctx);
    $r = x_title($x, $ws, $ctx['plan_title'], "{$ctx['customer']['name']} · {$ctx['report']['subtype_label']} · " . ($plan['schedule'] ?? ''), 7);
    $ws->widths = [1 => 6, 22, 30, 56, 16, 18, 12];
    $ov = done_overview($ctx);
    $r = x_table($x, $ws, $r, [
        [$ov[0][0], $ov[0][1], '', $ov[0][2], $ov[0][3], '', ''], [$ov[1][0], $ov[1][1], '', $ov[1][2], $ov[1][3], '', ''], [$ov[2][0], $ov[2][1], '', $ov[2][2], $ov[2][3], '', ''],
        ['작업 대상', implode(', ', array_map(function ($e) { return "{$e['model']}({$e['name']})" . ($e['serial'] ? " S/N {$e['serial']}" : ''); }, $ctx['equipments'])), '', $ov[3][0], $ov[3][1]['v'], '', ''],
    ], ['header' => false, 'label_cols' => [0, 3]]);
    $r = x_section($x, $ws, $r, $fault ? '조치 경과' : '작업 내용 상세');
    $rows = [['No', '일시', '작업 내용', '세부 사항', '작업자', '비고', '']];
    foreach ($plan['steps'] ?? [] as $i => $s) $rows[] = [$s['no'] ?? $i + 1, $s['phase'] ?? '', $s['activity'] ?? '', $s['detail'] ?? '', $s['who'] ?? '', $s['impact'] ?? '', ''];
    if (count($rows) === 1) $rows[] = ['-', '-', '적은 내용이 없습니다.', '', '', '', ''];
    $r = x_table($x, $ws, $r, $rows);
    $parts = done_parts($plan);
    if ($parts) { $r = x_section($x, $ws, $r, '교체 · 납품 부품'); $rows = [['No', '부품명', 'Part No.', 'S/N', '수량', '비고', '']]; foreach ($parts as $i => $p) $rows[] = [$i + 1, $p[0], $p[1], $p[2], $p[3], $p[4], '']; $r = x_table($x, $ws, $r, $rows); }
    $r = x_section($x, $ws, $r, $fault ? '원인 · 조치 후 상태' : '결과 · 향후 계획');
    $rows = []; if ($fault || trim((string)($plan['cause'] ?? '')) !== '') $rows[] = ['원인', done_dash($plan['cause'] ?? '')];
    $rows[] = [$fault ? '조치 후 상태' : '결과', done_dash($plan['result'] ?? '')]; if (trim((string)($plan['followup'] ?? '')) !== '') $rows[] = ['향후 계획 · 권고', trim((string)$plan['followup'])];
    x_table($x, $ws, $r, $rows, ['header' => false, 'label_cols' => [0]]);
    for ($k = 0; $k < count($rows); $k++) { $ws->merges[] = 'B' . ($r + $k) . ':G' . ($r + $k); $ws->heights[$r + $k] = 48; }
}
