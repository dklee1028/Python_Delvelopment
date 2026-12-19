<?php
/* QR 코드 만들기 (외부 라이브러리 없음). 바이트 모드 · 오류 정정 M · 버전 1~10.
   qr_matrix('MRS-20261208-001') → 0/1 2차원 배열 (1 = 검은 칸). 종이 보고서·점검표의 보고서번호 표시용 */

const QR_ECC_M = [ // 버전별 [블록당 오류정정 코드 수, 블록 수 (그룹1), 블록당 데이터 수(그룹1), 블록 수(그룹2), 블록당 데이터 수(그룹2)]
    1 => [10, 1, 16, 0, 0], 2 => [16, 1, 28, 0, 0], 3 => [26, 1, 44, 0, 0], 4 => [18, 2, 32, 0, 0], 5 => [24, 2, 43, 0, 0],
    6 => [16, 4, 27, 0, 0], 7 => [18, 4, 31, 0, 0], 8 => [22, 2, 38, 2, 39], 9 => [22, 3, 36, 2, 37], 10 => [26, 4, 43, 1, 44],
];
const QR_ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

function qr_gf_tables() {
    static $t = null; if ($t) return $t;
    $exp = array_fill(0, 512, 0); $log = array_fill(0, 256, 0); $x = 1;
    for ($i = 0; $i < 255; $i++) { $exp[$i] = $x; $log[$x] = $i; $x <<= 1; if ($x & 0x100) $x ^= 0x11d; }
    for ($i = 255; $i < 512; $i++) $exp[$i] = $exp[$i - 255];
    return $t = [$exp, $log];
}
function qr_gf_mul($a, $b) { if (!$a || !$b) return 0; [$e, $l] = qr_gf_tables(); return $e[$l[$a] + $l[$b]]; }
function qr_rs($data, $n) { // 리드-솔로몬 오류정정 코드 $n 개
    $gen = [1];
    for ($i = 0; $i < $n; $i++) { // (x - a^i) 를 차례로 곱함
        [$e] = qr_gf_tables(); $ng = array_fill(0, count($gen) + 1, 0);
        foreach ($gen as $j => $g) { $ng[$j] ^= $g; $ng[$j + 1] ^= qr_gf_mul($g, $e[$i]); }
        $gen = $ng;
    }
    $res = array_fill(0, $n, 0);
    foreach ($data as $b) {
        $f = $b ^ $res[0]; array_shift($res); $res[] = 0;
        if ($f) for ($j = 0; $j < $n; $j++) $res[$j] ^= qr_gf_mul($gen[$j + 1], $f);
    }
    return $res;
}
function qr_matrix($text) {
    $bytes = array_values(unpack('C*', (string)$text) ?: []); $len = count($bytes);
    $ver = 0;
    foreach (QR_ECC_M as $v => [$ec, $b1, $d1, $b2, $d2]) { $cap = $b1 * $d1 + $b2 * $d2; if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= 8 * $cap) { $ver = $v; break; } }
    if (!$ver) throw new Exception('QR 에 넣을 글자가 너무 깁니다.');
    [$ec, $b1, $d1, $b2, $d2] = QR_ECC_M[$ver]; $cap = $b1 * $d1 + $b2 * $d2;
    // 데이터 비트: 모드(0100) + 길이 + 바이트 + 종료 + 채움
    $bits = '0100' . str_pad(decbin($len), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    foreach ($bytes as $b) $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
    $bits .= str_repeat('0', min(4, 8 * $cap - strlen($bits)));
    if (strlen($bits) % 8) $bits .= str_repeat('0', 8 - strlen($bits) % 8);
    $cw = array_map('bindec', str_split($bits, 8));
    for ($i = 0; count($cw) < $cap; $i++) $cw[] = $i % 2 ? 0x11 : 0xEC;
    // 블록 나누기 + 오류정정 + 섞어 쓰기
    $blocks = []; $p = 0;
    foreach ([[$b1, $d1], [$b2, $d2]] as [$nb, $nd]) for ($i = 0; $i < $nb; $i++) { $d = array_slice($cw, $p, $nd); $p += $nd; $blocks[] = [$d, qr_rs($d, $ec)]; }
    $final = []; $maxd = max($d1, $d2);
    for ($i = 0; $i < $maxd; $i++) foreach ($blocks as [$d]) if (isset($d[$i])) $final[] = $d[$i];
    for ($i = 0; $i < $ec; $i++) foreach ($blocks as [, $e]) $final[] = $e[$i];
    $stream = ''; foreach ($final as $b) $stream .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
    $stream .= str_repeat('0', [0, 0, 7, 7, 7, 7, 7, 0, 0, 0, 0][$ver]); // 나머지 비트

    $n = 17 + 4 * $ver; $m = array_fill(0, $n, array_fill(0, $n, 0)); $fn = array_fill(0, $n, array_fill(0, $n, false));
    $set = function ($r, $c, $v) use (&$m, &$fn) { $m[$r][$c] = $v ? 1 : 0; $fn[$r][$c] = true; };
    foreach ([[0, 0], [0, $n - 7], [$n - 7, 0]] as [$r0, $c0]) // 위치 찾기 무늬 + 흰 테두리
        for ($r = -1; $r <= 7; $r++) for ($c = -1; $c <= 7; $c++) {
            $rr = $r0 + $r; $cc = $c0 + $c; if ($rr < 0 || $cc < 0 || $rr >= $n || $cc >= $n) continue;
            $in = $r >= 0 && $r <= 6 && $c >= 0 && $c <= 6;
            $set($rr, $cc, $in && ($r === 0 || $r === 6 || $c === 0 || $c === 6 || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4)));
        }
    for ($i = 8; $i < $n - 8; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); } // 타이밍
    $al = QR_ALIGN[$ver];
    foreach ($al as $r) foreach ($al as $c) {
        if (($r === 6 && $c === 6) || ($r === 6 && $c === $n - 7) || ($r === $n - 7 && $c === 6)) continue;
        for ($dr = -2; $dr <= 2; $dr++) for ($dc = -2; $dc <= 2; $dc++) $set($r + $dr, $c + $dc, max(abs($dr), abs($dc)) !== 1);
    }
    $set($n - 8, 8, 1); // 검은 점
    for ($i = 0; $i < 9; $i++) { if (!$fn[8][$i]) $set(8, $i, 0); if (!$fn[$i][8]) $set($i, 8, 0); } // 형식 정보 자리 예약
    for ($i = 0; $i < 8; $i++) { $set(8, $n - 1 - $i, 0); if (!$fn[$n - 1 - $i][8]) $set($n - 1 - $i, 8, 0); }
    if ($ver >= 7) { // 버전 정보
        $rem = $ver; for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25); $vb = ($ver << 12) | $rem;
        for ($i = 0; $i < 18; $i++) { $bit = ($vb >> $i) & 1; $a = $n - 11 + $i % 3; $b = intdiv($i, 3); $set($a, $b, $bit); $set($b, $a, $bit); }
    }
    // 데이터 채우기 (오른쪽 아래에서 두 열씩 지그재그)
    $k = 0; $L = strlen($stream);
    for ($right = $n - 1; $right >= 1; $right -= 2) {
        if ($right === 6) $right = 5;
        for ($vert = 0; $vert < $n; $vert++) for ($j = 0; $j < 2; $j++) {
            $c = $right - $j; $up = (($right + 1) & 2) === 0; $r = $up ? $n - 1 - $vert : $vert;
            if (!$fn[$r][$c]) { $m[$r][$c] = $k < $L ? (int)$stream[$k] : 0; $k++; }
        }
    }
    // 마스크 8가지 중 벌점이 가장 낮은 것
    $best = null; $bestPen = PHP_INT_MAX;
    for ($mask = 0; $mask < 8; $mask++) {
        $t = qr_apply_mask($m, $fn, $mask, $n); qr_format($t, $mask, $n);
        $pen = qr_penalty($t, $n); if ($pen < $bestPen) { $bestPen = $pen; $best = $t; }
    }
    return $best;
}
function qr_apply_mask($m, $fn, $mask, $n) {
    for ($r = 0; $r < $n; $r++) for ($c = 0; $c < $n; $c++) {
        if ($fn[$r][$c]) continue;
        switch ($mask) {
            case 0: $x = ($r + $c) % 2 === 0; break; case 1: $x = $r % 2 === 0; break; case 2: $x = $c % 3 === 0; break; case 3: $x = ($r + $c) % 3 === 0; break;
            case 4: $x = (intdiv($r, 2) + intdiv($c, 3)) % 2 === 0; break; case 5: $x = ($r * $c) % 2 + ($r * $c) % 3 === 0; break;
            case 6: $x = (($r * $c) % 2 + ($r * $c) % 3) % 2 === 0; break; default: $x = (($r + $c) % 2 + ($r * $c) % 3) % 2 === 0;
        }
        if ($x) $m[$r][$c] ^= 1;
    }
    return $m;
}
function qr_format(&$m, $mask, $n) {
    $data = (0 << 3) | $mask; // 오류 정정 M = 00
    $rem = $data; for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
    $bits = (($data << 10) | $rem) ^ 0x5412;
    for ($i = 0; $i <= 5; $i++) $m[$i][8] = ($bits >> $i) & 1;
    $m[7][8] = ($bits >> 6) & 1; $m[8][8] = ($bits >> 7) & 1; $m[8][7] = ($bits >> 8) & 1;
    for ($i = 9; $i < 15; $i++) $m[8][14 - $i] = ($bits >> $i) & 1;
    for ($i = 0; $i < 8; $i++) $m[8][$n - 1 - $i] = ($bits >> $i) & 1;
    for ($i = 8; $i < 15; $i++) $m[$n - 15 + $i][8] = ($bits >> $i) & 1;
    $m[$n - 8][8] = 1;
}
function qr_penalty($m, $n) {
    $p = 0; $dark = 0;
    for ($pass = 0; $pass < 2; $pass++) for ($a = 0; $a < $n; $a++) {
        $run = 0; $prev = -1; $line = '';
        for ($b = 0; $b < $n; $b++) {
            $v = $pass ? $m[$b][$a] : $m[$a][$b]; $line .= $v;
            if ($v === $prev) { $run++; if ($run === 5) $p += 3; elseif ($run > 5) $p++; } else { $run = 1; $prev = $v; }
        }
        $p += 40 * (substr_count($line, '10111010000') + substr_count($line, '00001011101'));
    }
    for ($r = 0; $r < $n; $r++) for ($c = 0; $c < $n; $c++) {
        $dark += $m[$r][$c];
        if ($r < $n - 1 && $c < $n - 1) { $s = $m[$r][$c] + $m[$r + 1][$c] + $m[$r][$c + 1] + $m[$r + 1][$c + 1]; if ($s === 0 || $s === 4) $p += 3; }
    }
    $p += 10 * intdiv(abs($dark * 20 - $n * $n * 10), $n * $n);
    return $p;
}
/* PDF 에 QR 그리기 (x, y = 왼쪽 위, size = 한 변, 흰 여백 포함) */
function pdf_qr($pdf, $text, $x, $y, $size) {
    $m = qr_matrix($text); $n = count($m); $q = $size / ($n + 4); if (property_exists($pdf, 'qrMeta')) $pdf->qrMeta = (string)$text;
    $pdf->rect($x, $y, $size, $size, 'FFFFFF');
    for ($r = 0; $r < $n; $r++) { $c = 0;
        while ($c < $n) { if (!$m[$r][$c]) { $c++; continue; } $s = $c; while ($c < $n && $m[$r][$c]) $c++;
            $pdf->rect($x + (2 + $s) * $q, $y + (2 + $r) * $q, ($c - $s) * $q + 0.05, $q + 0.05, '111111'); }
    }
}

/* ───── 휴대폰으로 찍는 QR (MRS 2.3.0, 사용자 2026-12-19 "핸드폰 카메라로 qr을 찍으면 파일을 보거나 다운로드… 스캔을 해서 올리면 해당 고객 점검 했던 해당일시를 인지") ─────
   QR 안에는 MRS 주소 + 코드가 들어갑니다: https://www.datanex.io.kr/mrs/#/qr/MRS-20261208-001
   - 휴대폰 카메라로 찍으면 MRS 가 열리고, 로그인한 사람만(권한 확인) 그 점검 건의 파일을 보고 내려받습니다. 로그인 없이 열리는 공개 주소는 만들지 않습니다.
   - 코드 종류: 보고서 번호(MRS-YYYYMMDD-NNN, 정정본은 -Rn) / 고객 기준 현장 점검표(MRS-SHEET-C{고객}-{YYYYMMDD})
   - 2.2.0 이전에 인쇄한 종이의 QR 은 코드만 들어 있습니다. 스캔해서 올리면 똑같이 읽히고, 휴대폰으로 찍으면 글자만 보입니다. */
const QR_PATH = '#/qr/';
function qr_link($code) { $u = site_url() . QR_PATH . $code; return strlen($u) <= 200 ? $u : $code; } // 아주 긴 주소는 QR(버전 10까지)에 안 들어가 번호만
/* 글(QR 내용·PDF 안 표시·파일 이름)에서 MRS 코드 찾기 → ['kind' => 'report', 'code', 'no'] | ['kind' => 'sheet', 'code', 'cid', 'date'] | null */
function qr_code_parse($text) {
    $t = (string)$text;
    if (preg_match('/MRS-SHEET-C(\d+)-(\d{4})(\d{2})(\d{2})/i', $t, $m) && checkdate((int)$m[3], (int)$m[4], (int)$m[2]))
        return ['kind' => 'sheet', 'code' => strtoupper($m[0]), 'cid' => (int)$m[1], 'date' => "$m[2]-$m[3]-$m[4]"];
    if (preg_match('/MRS-\d{8}-\d{3,}(?:-R\d+)?/i', $t, $m)) return ['kind' => 'report', 'code' => strtoupper($m[0]), 'no' => strtoupper($m[0])];
    return null;
}
/* MRS 가 만든 PDF 에는 QR 내용을 문서 정보(Keywords)에도 넣어 둡니다 → 그림을 읽지 않고도 서버가 바로 찾음 (종이로 스캔한 PDF 에는 없음) */
function qr_from_pdf_bytes($bytes) {
    if (preg_match('#/Keywords \(MRS-QR ([^)\s]{1,300})\)#', (string)$bytes, $m)) return $m[1];
    return '';
}
