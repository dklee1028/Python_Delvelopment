<?php
/* PDF 읽기 (PHP 만으로) — 고객 양식 PDF 를 원본 그대로 채우기 위해 PDF 안의 글 위치·표 선·그림 위치를 알아냄 (2026-12-11)
   글 정보가 있는 PDF(워드·PPT·엑셀에서 저장한 것)만 됩니다. 스캔·사진으로 만든 PDF 는 글이 없어 빈 결과가 나옵니다.
   값의 꼴: 숫자는 int/float, 이름 ['n', 이름], 글 ['s', 바이트], 배열 ['a', [...]], 사전 ['d', [이름 => 값]], 가리킴 ['r', 번호] */

function pr_ws($s, &$p) { $n = strlen($s); while ($p < $n) { $c = $s[$p]; if ($c === '%') { while ($p < $n && $s[$p] !== "\n" && $s[$p] !== "\r") $p++; } elseif ($c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\0" || $c === "\f") $p++; else break; } }
/* 값 하나 읽기. 읽을 수 없으면 null 을 주고 $p 는 한 글자 넘어감 */
function pr_val($s, &$p, $refs = true) {
    pr_ws($s, $p); $n = strlen($s); if ($p >= $n) return null; $c = $s[$p];
    if ($c === '/') { $q = $p + 1; $l = strcspn($s, " \n\r\t\0\f()<>[]{}/%", $q); $p = $q + $l; $nm = substr($s, $q, $l); if (strpos($nm, '#') !== false) $nm = preg_replace_callback('/#([0-9A-Fa-f]{2})/', function ($m) { return chr(hexdec($m[1])); }, $nm); return ['n', $nm]; }
    if ($c === '(') { $p++; $d = 1; $o = '';
        while ($p < $n) { $ch = $s[$p++];
            if ($ch === '\\') { $e = $s[$p++] ?? ''; if ($e === 'n') $o .= "\n"; elseif ($e === 'r') $o .= "\r"; elseif ($e === 't') $o .= "\t"; elseif ($e === 'b') $o .= "\x08"; elseif ($e === 'f') $o .= "\f"; elseif ($e >= '0' && $e <= '7') { $oc = $e; for ($i = 0; $i < 2 && $p < $n && $s[$p] >= '0' && $s[$p] <= '7'; $i++) $oc .= $s[$p++]; $o .= chr(octdec($oc) & 255); } elseif ($e === "\r") { if (($s[$p] ?? '') === "\n") $p++; } elseif ($e === "\n") { } else $o .= $e; continue; }
            if ($ch === '(') $d++; elseif ($ch === ')') { if (--$d === 0) break; } $o .= $ch; }
        return ['s', $o]; }
    if ($c === '<') {
        if (($s[$p + 1] ?? '') === '<') { $p += 2; $d = [];
            while (true) { pr_ws($s, $p); if ($p >= $n) break; if ($s[$p] === '>' && ($s[$p + 1] ?? '') === '>') { $p += 2; break; } $k = pr_val($s, $p, $refs); if (!is_array($k) || $k[0] !== 'n') { if ($k === null) $p++; continue; } $d[$k[1]] = pr_val($s, $p, $refs); }
            return ['d', $d]; }
        $e = strpos($s, '>', $p); if ($e === false) { $p = $n; return null; } $h = preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $p + 1, $e - $p - 1)); if (strlen($h) % 2) $h .= '0'; $p = $e + 1; return ['s', (string)hex2bin($h)]; }
    if ($c === '[') { $p++; $a = []; while (true) { pr_ws($s, $p); if ($p >= $n) break; if ($s[$p] === ']') { $p++; break; } $q = $p; $v = pr_val($s, $p, $refs); if ($p === $q) $p++; else $a[] = $v; } return ['a', $a]; }
    if (($c >= '0' && $c <= '9') || $c === '-' || $c === '+' || $c === '.') {
        $l = strspn($s, '0123456789+-.', $p); $t = substr($s, $p, $l); $p += $l;
        if ($refs && ctype_digit($t) && preg_match('/\G\s+(\d+)\s+R(?![A-Za-z0-9])/', $s, $m, 0, $p)) { $p += strlen($m[0]); return ['r', (int)$t]; }
        return strpos($t, '.') === false ? (int)$t : (float)$t; }
    $l = strcspn($s, " \n\r\t\0\f()<>[]{}/%", $p); if ($l === 0) { $p++; return null; } $w = substr($s, $p, $l); $p += $l;
    return $w === 'true' ? true : ($w === 'false' ? false : ($w === 'null' ? null : ['op', $w]));
}
/* 값을 PDF 글로 되돌림 */
function pr_ser($v) {
    if ($v === null) return 'null'; if ($v === true) return 'true'; if ($v === false) return 'false';
    if (is_int($v)) return (string)$v; if (is_float($v)) return rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
    switch ($v[0]) {
        case 'n': return '/' . preg_replace_callback('/[^A-Za-z0-9_.+\-]/', function ($m) { return sprintf('#%02X', ord($m[0])); }, $v[1]);
        case 's': return '<' . bin2hex($v[1]) . '>';
        case 'r': return $v[1] . ' 0 R';
        case 'a': return '[' . implode(' ', array_map('pr_ser', $v[1])) . ']';
        case 'd': $o = '<<'; foreach ($v[1] as $k => $x) $o .= ' ' . pr_ser(['n', (string)$k]) . ' ' . pr_ser($x); return $o . ' >>';
    }
    return 'null';
}
function pr_inflate($z) { $o = @gzuncompress($z); if ($o === false) $o = @gzinflate(substr($z, 2)); if ($o === false) $o = @gzinflate($z); return $o === false ? null : $o; }

class PrDoc {
    public $d; public $obj = []; public $root = null; public $encrypted = false; private $fonts = [];
    function __construct($bytes) {
        $this->d = $bytes; $n = strlen($bytes); $p = 0;
        if (strncmp($bytes, '%PDF', 4) !== 0) throw new Exception('PDF 파일이 아닙니다.');
        // 파일을 처음부터 훑어 객체를 모음 (뒤에 나온 것이 새 판). 참조표에 기대지 않아 고쳐 저장한 파일도 읽음
        while (preg_match('/(\d+)[ \t\r\n]+(\d+)[ \t\r\n]+obj(?![A-Za-z])/', $bytes, $m, PREG_OFFSET_CAPTURE, $p)) {
            $num = (int)$m[1][0]; $q = $m[0][1] + strlen($m[0][0]); $start = $q; $v = pr_val($bytes, $q); $st = null; pr_ws($bytes, $q);
            if (substr($bytes, $q, 6) === 'stream') { $q += 6; if (($bytes[$q] ?? '') === "\r") $q++; if (($bytes[$q] ?? '') === "\n") $q++;
                $len = is_array($v) && $v[0] === 'd' && is_int($v[1]['Length'] ?? null) ? $v[1]['Length'] : -1;
                if ($len >= 0 && preg_match('/\G\s*endstream/', $bytes, $mm, 0, $q + $len)) $e = $q + $len; else { $e = strpos($bytes, 'endstream', $q); if ($e === false) $e = $n; }
                $st = [$q, $e - $q]; $q = $e + 9; }
            $end = strpos($bytes, 'endobj', $q); $rawEnd = $end === false ? $q : $end;
            $this->obj[$num] = ['v' => $v, 's' => $st, 'raw' => [$start, $rawEnd - $start]]; $p = $rawEnd;
        }
        // 묶음 객체(ObjStm) 안의 객체
        foreach (array_keys($this->obj) as $num) { $o = $this->obj[$num]; if (!$o['s'] || !is_array($o['v']) || ($o['v'][1]['Type'][1] ?? '') !== 'ObjStm') continue;
            $data = $this->stream($num); if ($data === null) continue; $cnt = (int)$this->val($o['v'][1]['N'] ?? 0); $first = (int)$this->val($o['v'][1]['First'] ?? 0); $hp = 0; $pairs = [];
            for ($i = 0; $i < $cnt; $i++) { $a = pr_val($data, $hp, false); $b = pr_val($data, $hp, false); if (!is_int($a) || !is_int($b)) break; $pairs[] = [$a, $b]; }
            foreach ($pairs as $i => [$on, $off]) { if (isset($this->obj[$on]) && $this->obj[$on]['raw'][0] > $o['raw'][0] && !isset($this->obj[$on]['in'])) continue; // 뒤에서 고쳐 쓴 판이 있으면 그것을 씀
                $q = $first + $off; $e = isset($pairs[$i + 1]) ? $first + $pairs[$i + 1][1] : strlen($data); $v = pr_val($data, $q);
                $this->obj[$on] = ['v' => $v, 's' => null, 'raw' => null, 'in' => $num, 'txt' => substr($data, $first + $off, $e - $first - $off)]; }
        }
        foreach ($this->obj as $num => $o) { $t = is_array($o['v']) && $o['v'][0] === 'd' ? $o['v'][1] : []; if (($t['Type'][1] ?? '') === 'Catalog') $this->root = $num; if (isset($t['Encrypt']) && (($t['Type'][1] ?? '') === 'XRef')) $this->encrypted = true; }
        if (preg_match_all('/trailer\s*<<.*?>>/s', $bytes, $tm)) foreach ($tm[0] as $t) if (strpos($t, '/Encrypt') !== false) $this->encrypted = true;
        if ($this->root === null) throw new Exception('PDF 구조를 읽을 수 없습니다.');
    }
    function val($v) { $g = 0; while (is_array($v) && $v[0] === 'r' && $g++ < 20) $v = $this->obj[$v[1]]['v'] ?? null; return $v; }
    function dict($v) { $v = $this->val($v); return is_array($v) && $v[0] === 'd' ? $v[1] : []; }
    function arr($v) { $v = $this->val($v); return is_array($v) && $v[0] === 'a' ? $v[1] : []; }
    function name($v) { $v = $this->val($v); return is_array($v) && $v[0] === 'n' ? $v[1] : ''; }
    function num($v, $def = 0) { $v = $this->val($v); return is_int($v) || is_float($v) ? $v : $def; }
    /* 객체의 스트림을 풀어서 줌 (FlateDecode 만). 못 풀면 null */
    function stream($num) {
        $o = $this->obj[$num] ?? null; if (!$o || !$o['s']) return null; $data = substr($this->d, $o['s'][0], $o['s'][1]); $dv = $o['v'][1];
        $f = $this->val($dv['Filter'] ?? null); $fs = is_array($f) ? ($f[0] === 'n' ? [$f[1]] : array_map(function ($x) { return $this->name($x); }, $f[1])) : [];
        foreach ($fs as $fn) { if ($fn === 'FlateDecode' || $fn === 'Fl') { $data = pr_inflate($data); if ($data === null) return null; } else return null; }
        return $data;
    }
    /* 쪽 목록: [['num' => 객체 번호, 'box' => [x0, y0, x1, y1], 'res' => 자원 값, 'rot' => 회전, 'contents' => [객체 번호…]]] */
    function pages() {
        $out = []; $walk = function ($ref, $inh, $depth) use (&$walk, &$out) {
            $d = $this->dict($ref); if (!$d || $depth > 30) return; foreach (['Resources', 'MediaBox', 'Rotate', 'CropBox'] as $k) if (isset($d[$k])) $inh[$k] = $d[$k];
            if (($d['Type'][1] ?? '') === 'Pages' || isset($d['Kids'])) { foreach ($this->arr($d['Kids']) as $k) $walk($k, $inh, $depth + 1); return; }
            $box = array_map(function ($x) { return (float)$this->num($x); }, $this->arr($inh['MediaBox'] ?? null)); if (count($box) !== 4) $box = [0, 0, 595, 842];
            $c = $d['Contents'] ?? null; $cs = []; if (is_array($c) && $c[0] === 'r') { $cv = $this->val($c); if (is_array($cv) && $cv[0] === 'a') { foreach ($cv[1] as $x) if (is_array($x) && $x[0] === 'r') $cs[] = $x[1]; } else $cs[] = $c[1]; } elseif (is_array($c) && $c[0] === 'a') foreach ($c[1] as $x) if (is_array($x) && $x[0] === 'r') $cs[] = $x[1];
            $out[] = ['num' => is_array($ref) ? $ref[1] : 0, 'box' => $box, 'res' => $inh['Resources'] ?? ['d', []], 'rot' => (int)$this->num($inh['Rotate'] ?? 0), 'contents' => $cs];
        };
        $walk($this->dict(['r', $this->root])['Pages'] ?? null, [], 0); return $out;
    }
    /* 글꼴 정보: ['two' => 2바이트 코드?, 'w' => [코드 => 폭], 'dw' => 기본 폭, 'uni' => [코드 => 글자], 'bold'] */
    function font($ref) {
        $key = is_array($ref) && $ref[0] === 'r' ? $ref[1] : md5(serialize($ref)); if (isset($this->fonts[$key])) return $this->fonts[$key];
        $d = $this->dict($ref); $f = ['two' => false, 'w' => [], 'dw' => 500, 'uni' => [], 'bold' => (bool)preg_match('/bold|black|heavy/i', $this->name($d['BaseFont'] ?? null)) || (bool)preg_match('/[a-z_](?:E?B|Bd)$/', $this->name($d['BaseFont'] ?? null)), /* 나눔스퀘어B 처럼 이름 끝의 B·EB·Bd 도 굵은 글꼴 */ 'ansi' => true];
        if ($this->name($d['Subtype'] ?? null) === 'Type0') {
            $f['two'] = true; $f['ansi'] = false; $de = $this->dict($this->arr($d['DescendantFonts'] ?? null)[0] ?? null); $f['dw'] = (float)$this->num($de['DW'] ?? 1000, 1000);
            $W = $this->arr($de['W'] ?? null); $i = 0; $n = count($W);
            while ($i < $n) { $c = $this->num($W[$i]); $x = $this->val($W[$i + 1] ?? null);
                if (is_array($x) && $x[0] === 'a') { foreach ($x[1] as $j => $w) $f['w'][$c + $j] = (float)$this->num($w); $i += 2; }
                else { $c2 = (int)$this->num($x); $w = (float)$this->num($W[$i + 2] ?? 0); for ($k = $c; $k <= $c2 && $k - $c < 70000; $k++) $f['w'][$k] = $w; $i += 3; } }
        } else {
            $fc = (int)$this->num($d['FirstChar'] ?? 0); foreach ($this->arr($d['Widths'] ?? null) as $j => $w) $f['w'][$fc + $j] = (float)$this->num($w);
            $fd = $this->dict($d['FontDescriptor'] ?? null); $f['dw'] = (float)$this->num($fd['MissingWidth'] ?? 500, 500);
        }
        $tu = $d['ToUnicode'] ?? null;
        if (is_array($tu) && $tu[0] === 'r' && ($cm = $this->stream($tu[1])) !== null) {
            $f['ansi'] = false; $u = function ($h) { $b = (string)@hex2bin(strlen($h) % 2 ? '0' . $h : $h); return $b === '' ? '' : (string)@mb_convert_encoding($b, 'UTF-8', 'UTF-16BE'); };
            if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cm, $mm)) foreach ($mm[1] as $blk) if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/', $blk, $pp, PREG_SET_ORDER)) foreach ($pp as $x) $f['uni'][hexdec($x[1])] = $u($x[2]);
            if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cm, $mm)) foreach ($mm[1] as $blk) if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(?:<([0-9A-Fa-f]*)>|\[(.*?)\])/s', $blk, $pp, PREG_SET_ORDER)) foreach ($pp as $x) {
                $a = hexdec($x[1]); $b = min(hexdec($x[2]), $a + 70000);
                if (($x[4] ?? '') !== '') { preg_match_all('/<([0-9A-Fa-f]*)>/', $x[4], $ar); foreach ($ar[1] as $j => $h) if ($a + $j <= $b) $f['uni'][$a + $j] = $u($h); }
                else { $h = $x[3]; $base = hexdec(substr($h, -4)); $pre = substr($h, 0, -4); for ($k = $a; $k <= $b; $k++) $f['uni'][$k] = $u($pre . sprintf('%04X', ($base + $k - $a) & 0xFFFF)); } }
        }
        return $this->fonts[$key] = $f;
    }
}

function pr_mul($a, $b) { return [$a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3], $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3], $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5]]; }
function pr_pt($m, $x, $y) { return [$x * $m[0] + $y * $m[2] + $m[4], $x * $m[1] + $y * $m[3] + $m[5]]; }

/* 쪽 내용을 해석: 글자(자리·크기·색·굵기), 선, 칠한 네모, 그림 자리, 그리고 글 찍는 연산자의 바이트 자리(지울 때 씀)
   돌려줌: ['glyphs' => [[x0, x1, y, 크기, 글자, 색, 굵게, 연산자 번호]], 'lines' => [[x0, y0, x1, y1, 색, 굵기]], 'fills' => [[x0, y0, x1, y1, 색]], 'images' => [[x0, y0, x1, y1, 그림 객체 번호]], 'ops' => [[시작, 끝, 대신 넣을 글]]] */
function pr_content($doc, $data, $res, $ctm = [1, 0, 0, 1, 0, 0], $depth = 0, &$out = null) {
    if ($out === null) $out = ['glyphs' => [], 'lines' => [], 'fills' => [], 'images' => [], 'ops' => []];
    $R = $doc->dict($res); $fontsD = $doc->dict($R['Font'] ?? null); $xoD = $doc->dict($R['XObject'] ?? null);
    $gs = ['ctm' => $ctm, 'fill' => '000000', 'stroke' => '000000', 'lw' => 1, 'clip' => null, 'font' => null, 'fbold' => false, 'size' => 0, 'tc' => 0, 'tw' => 0, 'th' => 1, 'tl' => 0, 'rise' => 0]; $stack = [];
    $tm = [1, 0, 0, 1, 0, 0]; $tlm = $tm; $path = []; $rects = []; $cur = null; $clipNext = false; $st = []; $n = strlen($data); $p = 0; $argStart = null;
    $col = function ($a) { $c = array_map('floatval', $a); $k = count($c); if ($k === 1) $c = [$c[0], $c[0], $c[0]]; elseif ($k === 4) $c = [(1 - $c[0]) * (1 - $c[3]), (1 - $c[1]) * (1 - $c[3]), (1 - $c[2]) * (1 - $c[3])]; elseif ($k !== 3) return null; return sprintf('%02X%02X%02X', max(0, min(255, round($c[0] * 255))), max(0, min(255, round($c[1] * 255))), max(0, min(255, round($c[2] * 255)))); };
    $show = function ($items, $a, $b) use (&$gs, &$tm, &$out, $doc, $depth) {
        $f = $gs['font']; $opi = count($out['ops']); $adv = 0; $any = false; $size = $gs['size']; $th = $gs['th'];
        foreach ($items as $it) {
            if (is_int($it) || is_float($it)) { $tx = -$it / 1000 * $size * $th; $tm = pr_mul([1, 0, 0, 1, $tx, 0], $tm); $adv += $tx; continue; }
            if (!is_array($it) || $it[0] !== 's' || !$f) continue; $s = $it[1]; $two = $f['two']; $len = strlen($s);
            for ($i = 0; $i < $len; $i += $two ? 2 : 1) {
                $code = $two ? (ord($s[$i]) << 8) | ord($s[$i + 1] ?? "\0") : ord($s[$i]);
                $w = $f['w'][$code] ?? $f['dw']; $ch = $f['uni'][$code] ?? ($f['ansi'] ? (string)@mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252') : '');
                $tx = ($w / 1000 * $size + $gs['tc'] + (!$two && $code === 32 ? $gs['tw'] : 0)) * $th;
                $M = pr_mul($tm, $gs['ctm']); [$x0, $y0] = pr_pt($M, 0, $gs['rise']); [$x1, $y1] = pr_pt($M, $tx, $gs['rise']);
                $sz = $size * sqrt($M[2] * $M[2] + $M[3] * $M[3]);
                $cl = $gs['clip']; if ($cl && (($x0 + $x1) / 2 < $cl[0] - 1 || ($x0 + $x1) / 2 > $cl[2] + 1 || $y0 + $sz * 0.3 < $cl[1] - 1 || $y0 + $sz * 0.3 > $cl[3] + 1)) $ch = ''; // 잘려서 안 보이는 글자
                if ($ch !== '' && abs($y1 - $y0) < 0.5 && $x1 >= $x0) { $out['glyphs'][] = [$x0, $x1, $y0, $sz, $ch, $gs['fill'], $gs['fbold'], $depth === 0 ? $opi : -1]; $any = true; }
                $tm = pr_mul([1, 0, 0, 1, $tx, 0], $tm); $adv += $tx;
            }
        }
        if ($depth === 0) $out['ops'][] = [$a, $b, $size * $th != 0 ? '[' . rtrim(rtrim(sprintf('%.3F', -$adv * 1000 / ($size * $th)), '0'), '.') . '] TJ' : '', $any];
    };
    $paint = function ($fill, $stroke) use (&$path, &$rects, &$out, &$gs) {
        foreach ($rects as [$x, $y, $w, $h]) { [$ax, $ay] = pr_pt($gs['ctm'], $x, $y); [$bx, $by] = pr_pt($gs['ctm'], $x + $w, $y + $h); $x0 = min($ax, $bx); $x1 = max($ax, $bx); $y0 = min($ay, $by); $y1 = max($ay, $by);
            if ($fill) { if ($x1 - $x0 < 1.6 || $y1 - $y0 < 1.6) $out['lines'][] = $x1 - $x0 < $y1 - $y0 ? [($x0 + $x1) / 2, $y0, ($x0 + $x1) / 2, $y1, $gs['fill'], $x1 - $x0] : [$x0, ($y0 + $y1) / 2, $x1, ($y0 + $y1) / 2, $gs['fill'], $y1 - $y0]; else $out['fills'][] = [$x0, $y0, $x1, $y1, $gs['fill']]; }
            if ($stroke) { $lw = $gs['lw'] * sqrt(abs($gs['ctm'][0] * $gs['ctm'][3] - $gs['ctm'][1] * $gs['ctm'][2])); $sc = $gs['stroke']; $out['lines'][] = [$x0, $y0, $x1, $y0, $sc, $lw]; $out['lines'][] = [$x0, $y1, $x1, $y1, $sc, $lw]; $out['lines'][] = [$x0, $y0, $x0, $y1, $sc, $lw]; $out['lines'][] = [$x1, $y0, $x1, $y1, $sc, $lw]; } }
        if ($stroke || $fill) foreach ($path as $sub) { $k = count($sub);
            if ($fill && $k >= 4) { $xs = array_column($sub, 0); $ys = array_column($sub, 1); $x0 = min($xs); $x1 = max($xs); $y0 = min($ys); $y1 = max($ys); $axis = true; for ($i = 1; $i < $k; $i++) if (abs($sub[$i][0] - $sub[$i - 1][0]) > 0.3 && abs($sub[$i][1] - $sub[$i - 1][1]) > 0.3) $axis = false;
                if ($axis) { if ($x1 - $x0 < 1.6 || $y1 - $y0 < 1.6) $out['lines'][] = $x1 - $x0 < $y1 - $y0 ? [($x0 + $x1) / 2, $y0, ($x0 + $x1) / 2, $y1, $gs['fill'], $x1 - $x0] : [$x0, ($y0 + $y1) / 2, $x1, ($y0 + $y1) / 2, $gs['fill'], $y1 - $y0]; else $out['fills'][] = [$x0, $y0, $x1, $y1, $gs['fill']]; } }
            if ($stroke) for ($i = 1; $i < $k; $i++) { [$ax, $ay] = $sub[$i - 1]; [$bx, $by] = $sub[$i]; if (abs($ax - $bx) < 0.6 || abs($ay - $by) < 0.6) $out['lines'][] = [min($ax, $bx), min($ay, $by), max($ax, $bx), max($ay, $by), $gs['stroke'], $gs['lw'] * sqrt(abs($gs['ctm'][0] * $gs['ctm'][3] - $gs['ctm'][1] * $gs['ctm'][2]))]; } }
        $path = []; $rects = [];
    };
    while ($p < $n) {
        pr_ws($data, $p); if ($p >= $n) break; $q = $p; $v = pr_val($data, $p, false);
        if (!is_array($v) || $v[0] !== 'op') { if ($argStart === null) $argStart = $q; if ($p > $q) $st[] = $v; continue; }
        $op = $v[1]; $a0 = $argStart ?? $q; $argStart = null; $A = $st; $st = []; $N = function ($i) use ($A) { $x = $A[$i] ?? 0; return is_int($x) || is_float($x) ? $x : 0; };
        if ($clipNext && in_array($op, ['n', 'f', 'F', 'f*', 'S', 's', 'B', 'B*', 'b', 'b*'], true)) { $clipNext = false;
            if (count($rects) === 1 && !$path) { [$rx, $ry, $rw, $rh] = $rects[0]; [$ax, $ay] = pr_pt($gs['ctm'], $rx, $ry); [$bx, $by] = pr_pt($gs['ctm'], $rx + $rw, $ry + $rh); $c = [min($ax, $bx), min($ay, $by), max($ax, $bx), max($ay, $by)]; $o = $gs['clip']; $gs['clip'] = $o ? [max($o[0], $c[0]), max($o[1], $c[1]), min($o[2], $c[2]), min($o[3], $c[3])] : $c; } }
        switch ($op) {
            case 'W': case 'W*': $clipNext = true; break;
            case 'q': $stack[] = $gs; break;
            case 'Q': if ($stack) $gs = array_pop($stack); break;
            case 'cm': $gs['ctm'] = pr_mul([$N(0), $N(1), $N(2), $N(3), $N(4), $N(5)], $gs['ctm']); break;
            case 'g': case 'rg': case 'k': case 'sc': case 'scn': $nums = array_values(array_filter($A, function ($x) { return is_int($x) || is_float($x); })); if (($c = $col($nums)) !== null) $gs['fill'] = $c; break;
            case 'G': case 'RG': case 'K': case 'SC': case 'SCN': $nums = array_values(array_filter($A, function ($x) { return is_int($x) || is_float($x); })); if (($c = $col($nums)) !== null) $gs['stroke'] = $c; break;
            case 'w': $gs['lw'] = $N(0); break;
            case 'BT': $tm = [1, 0, 0, 1, 0, 0]; $tlm = $tm; break;
            case 'Tf': $nm = is_array($A[0] ?? null) ? $A[0][1] : ''; $gs['font'] = isset($fontsD[$nm]) ? $doc->font($fontsD[$nm]) : null; $gs['fbold'] = $gs['font'] ? $gs['font']['bold'] : false; $gs['size'] = $N(1); break;
            case 'Tc': $gs['tc'] = $N(0); break; case 'Tw': $gs['tw'] = $N(0); break; case 'Tz': $gs['th'] = $N(0) / 100; break; case 'TL': $gs['tl'] = $N(0); break; case 'Ts': $gs['rise'] = $N(0); break;
            case 'Td': $tlm = pr_mul([1, 0, 0, 1, $N(0), $N(1)], $tlm); $tm = $tlm; break;
            case 'TD': $gs['tl'] = -$N(1); $tlm = pr_mul([1, 0, 0, 1, $N(0), $N(1)], $tlm); $tm = $tlm; break;
            case 'Tm': $tlm = [$N(0), $N(1), $N(2), $N(3), $N(4), $N(5)]; $tm = $tlm; break;
            case 'T*': $tlm = pr_mul([1, 0, 0, 1, 0, -$gs['tl']], $tlm); $tm = $tlm; break;
            case 'Tj': $show([$A[0] ?? null], $a0, $p); break;
            case 'TJ': $show(is_array($A[0] ?? null) && $A[0][0] === 'a' ? $A[0][1] : [], $a0, $p); break;
            case "'": $tlm = pr_mul([1, 0, 0, 1, 0, -$gs['tl']], $tlm); $tm = $tlm; $show([$A[0] ?? null], $p, $p); break;
            case '"': $gs['tw'] = $N(0); $gs['tc'] = $N(1); $tlm = pr_mul([1, 0, 0, 1, 0, -$gs['tl']], $tlm); $tm = $tlm; $show([$A[2] ?? null], $p, $p); break;
            case 're': $rects[] = [$N(0), $N(1), $N(2), $N(3)]; break;
            case 'm': $path[] = [pr_pt($gs['ctm'], $N(0), $N(1))]; break;
            case 'l': if ($path) $path[count($path) - 1][] = pr_pt($gs['ctm'], $N(0), $N(1)); break;
            case 'c': case 'v': case 'y': if ($path) $path[count($path) - 1][] = [NAN, NAN]; break;
            case 'h': if ($path && ($s0 = $path[count($path) - 1])) $path[count($path) - 1][] = $s0[0]; break;
            case 'f': case 'F': case 'f*': $paint(true, false); break;
            case 'S': $paint(false, true); break; case 's': if ($path && ($s0 = $path[count($path) - 1])) $path[count($path) - 1][] = $s0[0]; $paint(false, true); break;
            case 'B': case 'B*': case 'b': case 'b*': $paint(true, true); break;
            case 'n': $path = []; $rects = []; break;
            case 'Do': $nm = is_array($A[0] ?? null) ? $A[0][1] : ''; $x = $xoD[$nm] ?? null; $xd = $doc->dict($x); $sub = $doc->name($xd['Subtype'] ?? null);
                if ($sub === 'Image') { $c = [pr_pt($gs['ctm'], 0, 0), pr_pt($gs['ctm'], 1, 0), pr_pt($gs['ctm'], 0, 1), pr_pt($gs['ctm'], 1, 1)]; $out['images'][] = [min(array_column($c, 0)), min(array_column($c, 1)), max(array_column($c, 0)), max(array_column($c, 1)), is_array($x) && $x[0] === 'r' ? $x[1] : 0]; }
                elseif ($sub === 'Form' && $depth < 3 && is_array($x) && $x[0] === 'r' && ($fd = $doc->stream($x[1])) !== null) { $mx = array_map(function ($t) use ($doc) { return (float)$doc->num($t); }, $doc->arr($xd['Matrix'] ?? null)); pr_content($doc, $fd, $xd['Resources'] ?? $res, count($mx) === 6 ? pr_mul($mx, $gs['ctm']) : $gs['ctm'], $depth + 1, $out); }
                break;
            case 'BI': $e = $p; while (($e = strpos($data, 'EI', $e)) !== false) { if (preg_match('/\s/', $data[$e - 1] ?? ' ') && preg_match('/\s|$/', $data[$e + 2] ?? ' ')) break; $e += 2; } $p = $e === false ? $n : $e + 2; break;
        }
    }
    foreach ($out['lines'] as $i => $l) if (is_nan($l[0]) || is_nan($l[1]) || is_nan($l[2]) || is_nan($l[3])) unset($out['lines'][$i]);
    $out['lines'] = array_values($out['lines']);
    return $out;
}
/* 쪽 하나를 읽음: 내용 바이트와 해석 결과 */
function pr_page($doc, $pg) {
    $data = ''; foreach ($pg['contents'] as $c) { $s = $doc->stream($c); if ($s === null) return null; $data .= $s . "\n"; }
    return ['data' => $data] + pr_content($doc, $data, $pg['res']);
}
/* PDF 안의 그림 하나를 파일로 쓸 수 있는 바이트로: ['jpg'|'png', 바이트, 폭, 높이]. 지원하지 않는 꼴이면 null
   (JPEG 는 그대로, 8비트 회색·RGB 는 PNG 로 다시 쌈. 투명 정보(SMask)가 있으면 PNG 에 함께 넣음) */
function pr_image($doc, $num) {
    $o = $doc->obj[$num] ?? null; if (!$o || !$o['s']) return null; $d = $o['v'][1]; $w = (int)$doc->num($d['Width'] ?? 0); $h = (int)$doc->num($d['Height'] ?? 0); if ($w < 1 || $h < 1 || $w * $h > 16000000) return null;
    $f = $doc->val($d['Filter'] ?? null); $fs = is_array($f) ? ($f[0] === 'n' ? [$f[1]] : array_map(function ($x) use ($doc) { return $doc->name($x); }, $f[1])) : [];
    if ($fs === ['DCTDecode']) return ['jpg', substr($doc->d, $o['s'][0], $o['s'][1]), $w, $h];
    if ((int)$doc->num($d['BitsPerComponent'] ?? 8) !== 8) return null; $raw = $doc->stream($num); if ($raw === null) return null;
    $cs = $doc->val($d['ColorSpace'] ?? null); $csn = is_array($cs) && $cs[0] === 'n' ? $cs[1] : (is_array($cs) && $cs[0] === 'a' ? $doc->name($cs[1][0] ?? null) : '');
    if ($csn === 'ICCBased') { $n = (int)$doc->num($doc->dict($cs[1][1] ?? null)['N'] ?? 3); $csn = $n === 1 ? 'DeviceGray' : ($n === 3 ? 'DeviceRGB' : ''); }
    $ch = $csn === 'DeviceRGB' || $csn === 'CalRGB' ? 3 : ($csn === 'DeviceGray' || $csn === 'CalGray' ? 1 : 0); if (!$ch || strlen($raw) < $w * $h * $ch) return null;
    $dp = $doc->dict($d['DecodeParms'] ?? null); if ((int)$doc->num($dp['Predictor'] ?? 1) > 1) return null;
    $alpha = null; $sm = $d['SMask'] ?? null;
    if (is_array($sm) && $sm[0] === 'r' && ($so = $doc->obj[$sm[1]] ?? null) && $so['s']) { $sd = $so['v'][1]; if ((int)$doc->num($sd['Width'] ?? 0) === $w && (int)$doc->num($sd['Height'] ?? 0) === $h && (int)$doc->num($sd['BitsPerComponent'] ?? 8) === 8 && (int)$doc->num($doc->dict($sd['DecodeParms'] ?? null)['Predictor'] ?? 1) <= 1) { $a = $doc->stream($sm[1]); if ($a !== null && strlen($a) >= $w * $h) $alpha = $a; } }
    $rows = ''; $bpp = $ch + ($alpha !== null ? 1 : 0);
    for ($y = 0; $y < $h; $y++) { $line = substr($raw, $y * $w * $ch, $w * $ch);
        if ($alpha !== null) { $al = substr($alpha, $y * $w, $w); $px = str_split($line, $ch); $m = ''; foreach ($px as $i => $q) $m .= $q . $al[$i]; $line = $m; }
        $rows .= "\0" . $line; }
    $chunk = function ($t, $b) { return pack('N', strlen($b)) . $t . $b . pack('N', crc32($t . $b)); };
    $ct = $ch === 3 ? ($alpha !== null ? 6 : 2) : ($alpha !== null ? 4 : 0);
    return ['png', "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, $ct, 0, 0, 0)) . $chunk('IDAT', gzcompress($rows, 6)) . $chunk('IEND', ''), $w, $h];
}
