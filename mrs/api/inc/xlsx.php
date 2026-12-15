<?php
/* XLSX 작성기 (ZipArchive 로 OOXML 직접 작성) + 보고서 엑셀 버전 (PPT 와 같은 내용 + 원본 수치 전체) */

class XStyles {
    public $fonts = []; public $fills = []; public $borders = []; public $xfs = [];
    function __construct() {
        $this->font(10, false, '1F2937');
        $this->fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>'];
        $this->borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>'];
        $this->xfs = ['<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'];
    }
    private function idx(&$arr, $x) { $k = array_search($x, $arr, true); if ($k === false) { $arr[] = $x; $k = count($arr) - 1; } return $k; }
    function font($size, $bold, $color, $name = null) { return $this->idx($this->fonts, '<font>' . ($bold ? '<b/>' : '') . '<sz val="' . $size . '"/><color rgb="FF' . $color . '"/><name val="' . xe($name ?: FONT) . '"/><family val="' . ($name ? 3 : 2) . '"/><charset val="129"/></font>'); }
    /* o: size,bold,color,fill,border,h,v,wrap,indent */
    function get($o) {
        $o += ['size' => 10, 'bold' => false, 'color' => '1F2937', 'fill' => null, 'border' => false, 'h' => null, 'v' => 'center', 'wrap' => false, 'indent' => 0, 'font' => null];
        $f = $this->font($o['size'], $o['bold'], $o['color'], $o['font']);
        $fi = $o['fill'] ? $this->idx($this->fills, '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $o['fill'] . '"/><bgColor indexed="64"/></patternFill></fill>') : 0;
        $b = $o['border'] ? $this->idx($this->borders, '<border>' . implode('', array_map(function ($e) { return "<$e style=\"thin\"><color rgb=\"FF" . C_LINE . "\"/></$e>"; }, ['left', 'right', 'top', 'bottom'])) . '<diagonal/></border>') : 0;
        $al = '<alignment' . ($o['h'] ? ' horizontal="' . $o['h'] . '"' : '') . ' vertical="' . $o['v'] . '"' . ($o['wrap'] ? ' wrapText="1"' : '') . ($o['indent'] ? ' indent="' . $o['indent'] . '"' : '') . '/>';
        return $this->idx($this->xfs, '<xf numFmtId="0" fontId="' . $f . '" fillId="' . $fi . '" borderId="' . $b . '" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">' . $al . '</xf>');
    }
    function xml() {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="' . count($this->fonts) . '">' . implode('', $this->fonts) . '</fonts><fills count="' . count($this->fills) . '">' . implode('', $this->fills) . '</fills>'
            . '<borders count="' . count($this->borders) . '">' . implode('', $this->borders) . '</borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . implode('', $this->xfs) . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="1"><dxf><font><b/><color rgb="FF' . C_RED . '"/></font></dxf></dxfs></styleSheet>';
    }
}
class XSheet {
    public $name; public $cells = []; public $merges = []; public $widths = []; public $heights = []; public $cf = []; public $image = null; public $images = []; public $landscape = false;
    /* 그림: [파일, 열, 행, 높이px, 열 안 x 오프셋px, 행 안 y 오프셋px] */
    function pics() { $l = $this->images; if ($this->image) $l[] = $this->image; return array_values(array_filter($l, function ($i) { return is_file($i[0]); })); }
    function __construct($name) { $this->name = $name; }
    function set($r, $c, $v, $style = 0) { $this->cells[$r][$c] = [$v, $style]; }
    function style($r, $c, $style) { $v = $this->cells[$r][$c][0] ?? null; $this->cells[$r][$c] = [$v, $style]; }
}
function col_letter($c) { $s = ''; while ($c > 0) { $m = ($c - 1) % 26; $s = chr(65 + $m) . $s; $c = intdiv($c - 1, 26); } return $s; }
function clean_x($s) { return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s); }

class Xlsx {
    public $sheets = []; public $st; public $title = '';
    function __construct() { $this->st = new XStyles(); }
    function sheet($name, $at = null) {
        $name = mb_substr(preg_replace('#[\\\\/*?:\[\]]#', '_', $name), 0, 31);
        $s = new XSheet($name);
        if ($at === null) $this->sheets[] = $s; else array_splice($this->sheets, $at, 0, [$s]);
        return $s;
    }
    function save($path) {
        $z = new ZipArchive();
        if ($z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new Exception('엑셀 파일을 만들 수 없습니다.');
        $n = count($this->sheets); $ov = ''; $wbr = []; $sh = '';
        $hasImg = false; $media = [];
        foreach ($this->sheets as $i => $s) {
            $k = $i + 1;
            $ov .= '<Override PartName="/xl/worksheets/sheet' . $k . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            if ($s->pics()) { $ov .= '<Override PartName="/xl/drawings/drawing' . $k . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>'; $hasImg = true; }
            $wbr[] = ["rId$k", 'worksheet', "worksheets/sheet$k.xml"];
            $sh .= '<sheet name="' . xe($s->name) . '" sheetId="' . $k . '" r:id="rId' . $k . '"/>';
        }
        $wbr[] = ['rId' . ($n + 1), 'styles', 'styles.xml'];
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Default Extension="jpg" ContentType="image/jpeg"/><Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>' . $ov . '</Types>');
        $z->addFromString('_rels/.rels', rels_xml([['rId1', 'officeDocument', 'xl/workbook.xml'], ['rId2', 'package/2006/relationships/metadata/core-properties', 'docProps/core.xml'], ['rId3', 'extended-properties', 'docProps/app.xml']]));
        $z->addFromString('docProps/core.xml', core_xml($this->title ?: 'MRS Report'));
        $z->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>MRS</Application></Properties>');
        $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets>' . $sh . '</sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', rels_xml($wbr));
        foreach ($this->sheets as $i => $s) {
            $k = $i + 1;
            $z->addFromString("xl/worksheets/sheet$k.xml", $this->sheet_xml($s, $k));
            if ($pics = $s->pics()) {
                $z->addFromString("xl/worksheets/_rels/sheet$k.xml.rels", rels_xml([['rId1', 'drawing', "../drawings/drawing$k.xml"]]));
                $anc = ''; $drel = [];
                foreach ($pics as $j => $pi) {
                    [$img, $col, $row, $hpx] = $pi; $ox = (int)($pi[4] ?? 0); $oy = $pi[5] ?? null;
                    $sz = getimagesize($img); $wpx = (int)round($hpx * $sz[0] / $sz[1]);
                    if (!isset($media[$img])) $media[$img] = 'image' . (count($media) + 1) . '.' . (($sz[2] ?? 0) === IMAGETYPE_JPEG ? 'jpg' : 'png');
                    $rid = 'rId' . ($j + 1); $drel[] = [$rid, 'image', '../media/' . $media[$img]];
                    $anc .= '<xdr:oneCellAnchor><xdr:from><xdr:col>' . ($col - 1) . '</xdr:col><xdr:colOff>' . ($ox * 9525) . '</xdr:colOff><xdr:row>' . ($row - 1) . '</xdr:row><xdr:rowOff>' . ($oy === null ? 90000 : (int)$oy * 9525) . '</xdr:rowOff></xdr:from><xdr:ext cx="' . ($wpx * 9525) . '" cy="' . ($hpx * 9525) . '"/>'
                        . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="' . ($j + 2) . '" name="Picture ' . ($j + 1) . '"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr><xdr:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                        . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . ($wpx * 9525) . '" cy="' . ($hpx * 9525) . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
                }
                $z->addFromString("xl/drawings/drawing$k.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . $anc . '</xdr:wsDr>');
                $z->addFromString("xl/drawings/_rels/drawing$k.xml.rels", rels_xml($drel));
            }
        }
        foreach ($media as $src => $name) $z->addFile($src, "xl/media/$name");
        $z->addFromString('xl/styles.xml', $this->st->xml());
        if (!$z->close()) throw new Exception('엑셀 파일 저장에 실패했습니다.');
    }
    private function sheet_xml($s, $k) {
        $cols = '';
        if ($s->widths) { $cols = '<cols>'; foreach ($s->widths as $c => $w) $cols .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"/>'; $cols .= '</cols>'; }
        ksort($s->cells); $rows = '';
        $allRows = array_unique(array_merge(array_keys($s->cells), array_keys($s->heights))); sort($allRows);
        foreach ($allRows as $r) {
            $cells = $s->cells[$r] ?? []; ksort($cells);
            $rows .= '<row r="' . $r . '"' . (isset($s->heights[$r]) ? ' ht="' . $s->heights[$r] . '" customHeight="1"' : '') . '>';
            foreach ($cells as $c => [$v, $st]) {
                $ref = col_letter($c) . $r; $sa = $st ? ' s="' . $st . '"' : '';
                if ($v === null || $v === '') $rows .= '<c r="' . $ref . '"' . $sa . '/>';
                elseif (is_int($v) || is_float($v)) $rows .= '<c r="' . $ref . '"' . $sa . '><v>' . $v . '</v></c>';
                else $rows .= '<c r="' . $ref . '"' . $sa . ' t="inlineStr"><is><t xml:space="preserve">' . xe(clean_x($v)) . '</t></is></c>';
            }
            $rows .= '</row>';
        }
        $mg = $s->merges ? '<mergeCells count="' . count($s->merges) . '">' . implode('', array_map(function ($m) { return '<mergeCell ref="' . $m . '"/>'; }, $s->merges)) . '</mergeCells>' : '';
        $cf = ''; $p = 1;
        foreach ($s->cf as [$ref, $kind]) {
            if ($kind === 'databar') $cf .= '<conditionalFormatting sqref="' . $ref . '"><cfRule type="dataBar" priority="' . $p++ . '"><dataBar><cfvo type="num" val="0"/><cfvo type="num" val="100"/><color rgb="FF' . C_BLUE . '"/></dataBar></cfRule></conditionalFormatting>';
            else $cf .= '<conditionalFormatting sqref="' . $ref . '"><cfRule type="cellIs" dxfId="0" priority="' . $p++ . '" operator="greaterThanOrEqual"><formula>95</formula></cfRule></conditionalFormatting>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0" showGridLines="0"' . ($k === 1 ? ' tabSelected="1"' : '') . '/></sheetViews><sheetFormatPr defaultRowHeight="16.5"/>'
            . $cols . '<sheetData>' . $rows . '</sheetData>' . $mg . $cf
            . '<printOptions horizontalCentered="1"/><pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="' . ($s->landscape ? 'landscape' : 'portrait') . '" fitToWidth="1" fitToHeight="0"/><headerFooter><oddFooter>&amp;C&amp;8&amp;P / &amp;N</oddFooter></headerFooter>'
            . ($s->pics() ? '<drawing r:id="rId1"/>' : '') . '</worksheet>';
    }
}

/* ---------- 보고서 엑셀 ---------- */
function x_title($x, $ws, $title, $sub, $wc = 8) {
    $ws->merges[] = "A1:" . col_letter($wc) . "1"; $ws->merges[] = "A2:" . col_letter($wc) . "2";
    $navy = $x->st->get(['fill' => C_LIGHT]);
    for ($r = 1; $r <= 2; $r++) for ($c = 1; $c <= $wc; $c++) $ws->set($r, $c, null, $navy);
    $ws->set(1, 1, $title, $x->st->get(['size' => 18, 'bold' => true, 'color' => C_NAVY, 'fill' => C_LIGHT, 'indent' => 1]));
    $ws->set(2, 1, $sub, $x->st->get(['size' => 9, 'color' => C_GREY, 'fill' => C_LIGHT, 'indent' => 1]));
    $ws->heights[1] = 36; $ws->heights[2] = 20;
    $blue = $x->st->get(['fill' => C_BLUE]); for ($c = 1; $c <= $wc; $c++) $ws->set(3, $c, null, $blue);
    $ws->heights[3] = 2;
    return 5;
}
function x_section($x, $ws, $r, $text) { $ws->set($r, 1, '▌ ' . $text, $x->st->get(['size' => 12, 'bold' => true, 'color' => C_NAVY])); $ws->heights[$r] = 22; return $r + 1; }
function x_table($x, $ws, $r, $rows, $o = []) {
    $o += ['header' => true, 'label_cols' => [], 'status_col' => null, 'tint' => null];
    foreach ($rows as $i => $row) {
        foreach (array_values($row) as $j => $v) {
            $h = null; $rs = 1; $cont = false; $vb = is_array($v) && !empty($v['bold']);
            if (is_array($v)) { $h = ['l' => 'left', 'c' => 'center', 'r' => 'right'][$v['align'] ?? ''] ?? null; $rs = (int)($v['rs'] ?? 1); $cont = !empty($v['cont']); $v = $cont ? null : ($v['v'] ?? ''); } // 칸별 정렬 (서명 칸 등), 여러 행 합친 칸
            if ($rs > 1) $ws->merges[] = col_letter($j + 1) . ($r + $i) . ':' . col_letter($j + 1) . ($r + $i + $rs - 1);
            $head = $o['header'] && $i === 0;
            $long = is_string($v) && mb_strlen($v) >= 25;
            $st = ['size' => 9.5, 'border' => true, 'wrap' => true, 'h' => ($head || !$long) ? 'center' : null];
            if ($vb) $st['bold'] = true;
            if ($head) $st += ['fill' => C_HEAD, 'bold' => true, 'color' => C_NAVY];
            elseif (in_array($j, $o['label_cols'], true)) $st += ['fill' => C_LIGHT, 'bold' => true, 'color' => C_NAVY];
            if (!$head && $o['status_col'] === $j && ($t = status_tint($v))) { $st['color'] = $t; $st['bold'] = true; }
            if (!$head && $o['tint'] && ($t = ($o['tint'])($j, $v))) { $st['color'] = $t; $st['bold'] = true; }
            if ($h) $st['h'] = $h;
            if ($rs > 1 || $cont) $st['v'] = 'center';
            if (!$head && is_array($row[array_keys($row)[$j]] ?? null)) { $cv = $row[array_keys($row)[$j]]; foreach (['fill', 'color', 'bold', 'font'] as $k) if (isset($cv[$k])) $st[$k] = $cv[$k]; } // 칸마다 지정한 바탕·글자색 (헬스 신호등)
            $ws->set($r + $i, $j + 1, $v, $x->st->get($st));
        }
    }
    return $r + count($rows) + 1;
}
/* Disk 칸의 ADP 파티션 줄(탭으로 나뉨): 엑셀 칸에는 탭 위치가 없어 고정폭 글꼴(Consolas) + 빈칸 채움으로 세로줄을 맞춤. 한글은 2칸으로 셈 */
const X_MONO = 'Consolas';
function x_tab_cells($rows, $col) {
    $tl = tab_lines($rows, $col); if (!$tl) return $rows;
    $cw = function ($t) { $n = 0; foreach (preg_split('//u', (string)$t, -1, PREG_SPLIT_NO_EMPTY) as $ch) $n += mb_ord($ch) > 0x2E80 ? 2 : 1; return $n; };
    $stops = tab_stops($tl, $cw, 2);
    foreach ($rows as $i => &$r) { $v = $r[$col] ?? null; if ($i === 0 || !is_string($v)) continue;
        if (strpos($v, "\t") === false) { $r[$col] = ['v' => $v, 'align' => 'l']; continue; } // 같은 칸의 머리줄도 왼쪽 맞춤
        $o = ''; foreach (explode("\t", $v) as $j => $sg) { if ($j) $o .= str_repeat(' ', max(1, $stops[$j - 1] - $cw($o))); $o .= $sg; }
        $r[$col] = ['v' => $o, 'font' => X_MONO, 'align' => 'l']; }
    unset($r);
    return $rows;
}
function x_note($x, $ws, $r, $text, $fill = null, $wc = 8) {
    $ws->merges[] = "A$r:" . col_letter($wc) . $r;
    $st = $x->st->get(['size' => 10, 'wrap' => true, 'v' => 'top', 'fill' => $fill]);
    for ($c = 1; $c <= $wc; $c++) $ws->set($r, $c, $c === 1 ? $text : null, $st);
    $ws->heights[$r] = min(409, 15 * (substr_count($text, "\n") + 2 + intdiv(mb_strlen($text), 90)));
    return $r + 2;
}
/* 표지 시트 (맨 앞): 큰 제목 · [고객명] · 덧붙일 줄 · (확인란) · 제출 회사. 고객 양식과 표준 보고서가 함께 씁니다 */
function x_cover($x, $cv, $acc = C_BLUE, $ctx = null) {
    $cs = $x->sheet('표지', 0); for ($c = 1; $c <= 8; $c++) $cs->widths[$c] = 13;
    $put = function ($r, $v, $st, $h, $a = 'A', $b = 'H') use ($cs, $x) { $cs->merges[] = "$a$r:$b$r"; $cs->set($r, ord($a) - 64, $v, $x->st->get($st + ['h' => 'center', 'v' => 'center'])); $cs->heights[$r] = $h; };
    for ($c = 1; $c <= 8; $c++) $cs->set(2, $c, null, $x->st->get(['fill' => $acc])); $cs->heights[2] = 5; // 위쪽 얇은 브랜드 띠 하나만 (인쇄 잉크 절약)
    if (logo_file()) $cs->image = [logo_file(), 1, 4, 26];
    if (!empty($cv['en'])) $put(9, mb_strtoupper($cv['en']), ['size' => 10, 'bold' => true, 'color' => $acc], 20);
    $put(10, $cv['title'], ['size' => 30, 'bold' => true, 'color' => C_BLACK], 60); $put(12, $cv['customer'], ['size' => 20, 'bold' => true, 'color' => C_NAVY], 40);
    foreach ($cv['lines'] as $i => $ln) $put(14 + $i, $ln, ['size' => 11, 'color' => C_GREY], 22);
    if (!empty($cv['confirm'])) { // 담당 엔지니어 확인(B~D) · 고객 확인(E~G)
        $sg = $ctx['customer_sign'] ?? null; $k = $cv['confirm'];
        $boxes = [['B', 'D', '담당 엔지니어 확인', $k['eng_org'], $k['eng_name'], sign_when($ctx['engineer']['signed_at'] ?? ''), $k['eng_sign'] ?? null, 4],
            ['E', 'G', '고객 확인', $cv['customer'], $sg ? trim($sg['name'] . ' ' . $sg['title']) : $k['cust_name'], sign_when($sg['at'] ?? ''), $sg['image'] ?? null, 7]];
        foreach ($boxes as [$a, $b, $t, $org, $name, $when, $img, $ic]) {
            $put(19, $t, ['size' => 10, 'bold' => true, 'color' => C_NAVY, 'fill' => C_HEAD, 'border' => true], 20, $a, $b); $put(20, $org, ['size' => 9, 'color' => C_GREY, 'border' => true], 18, $a, $b);
            $put(21, ($name !== '' ? $name : '') . ($img && is_file($img) ? '' : '   (인)'), ['size' => 12, 'bold' => true, 'color' => C_INK, 'border' => true], 44, $a, $b);
            $put(22, $when, ['size' => 8, 'color' => C_GREY, 'border' => true], 16, $a, $b);
            if ($img && is_file($img)) $cs->images[] = [$img, $ic, 21, 40, 4, 8];
        }
    }
    $put(26, $cv['company'] ?? 'DATANEX', ['size' => 15, 'bold' => true, 'color' => C_INK], 32); $cs->landscape = false;
    return $cs;
}
/* 점검 이력 시트 (최근 3년, 이번 점검 줄은 굵게) */
function x_history($x, $ctx, $at = null) {
    $H = $ctx['history']; $ws = $x->sheet('점검 이력', $at);
    $r = x_title($x, $ws, '점검 이력', "{$ctx['customer']['name']} · 점검일 기준 최근 " . INC_HISTORY_YEARS . "년 ({$H['from']} 이후)", 6);
    $ws->widths = [1 => 6, 13, 14, 12, 9, 64];
    $rows = [$H['head']]; foreach ($H['rows'] as $i => $rw) $rows[] = $i === $H['cur'] ? array_map(function ($v) { return ['v' => $v, 'bold' => true]; }, $rw) : $rw;
    if (count($rows) === 1) $rows[] = ['-', '', '', '', '', '기록된 점검 이력이 없습니다.'];
    $r = x_table($x, $ws, $r, $rows);
    if ($H['cur'] !== null) $ws->set($r, 1, '※ 굵은 줄이 이번 점검입니다.', $x->st->get(['size' => 8, 'color' => C_GREY]));
}
function x_summary($x, $ctx) {
    $ws = $x->sheet('요약');
    $r = x_title($x, $ws, $ctx['report']['title'], "{$ctx['report']['type_label']} · No. {$ctx['report']['no']} · {$ctx['report']['date']}");
    $ws->widths = [1 => 16, 20, 18, 24, 14, 14, 12, 12];
    if (logo_file()) $ws->image = [logo_file(), 7, 1, 20];
    $c = $ctx['customer'];
    $r = x_section($x, $ws, $r, '고객 정보 (Customer Info)');
    $r = x_table($x, $ws, $r, [
        ['Customer', $c['name'], '점검일', $ctx['report']['date']],
        ['Location', $c['site'] ?: $c['address'], '보고서 생성일', $ctx['report']['made']],
        ['Contact', implode(' / ', array_filter([$c['contact_name'], $c['contact_phone'], $c['contact_email']])), '보고서 번호', $ctx['report']['no']],
        ['판정', $ctx['report']['overall_label'], '보고서 유형', $ctx['report']['type_label'] . ($ctx['report']['subtype_label'] ? ' · ' . $ctx['report']['subtype_label'] : '')],
    ], ['header' => false, 'label_cols' => [0, 2], 'status_col' => 1]);
    // 공용 기본 구성 (2026-12-11): 고객 정보 → 운영 건전성 평가 → 장비 현황 → 디스크·AGGR·볼륨·inode·네트워크 현황·명령어별 상태 조견표
    if (inc_on($ctx, 'health')) $r = x_health($x, $ws, $r, $ctx);
    $r = x_section($x, $ws, $r, '장비 현황 (Equipment Status)');
    $start = $r; $rows = array_merge([['No.', 'System', 'Model', 'System S/N', 'OS Ver', 'Disk', 'Status', 'Health']], equip_rows($ctx['equipments'], true));
    $rows = x_tab_cells($rows, 5);
    // S/N(D)·Disk(F) 칸: 가장 긴 줄이 한 줄에 다 들어가는 폭, 줄 수만큼 행 높이
    $xw = function ($c) use ($rows) { $w = 0; foreach ($rows as $rw) foreach (explode("\n", cell_v($rw[$c])) as $ln) { $t = 0; foreach (preg_split('//u', $ln, -1, PREG_SPLIT_NO_EMPTY) as $ch) $t += mb_ord($ch) > 0x2E80 ? 1.8 : 1.0; $w = max($w, $t); } return $w + 3; };
    $ws->widths[4] = max($ws->widths[4], $xw(3)); $ws->widths[5] = max($ws->widths[5], $xw(4)); $ws->widths[6] = max($ws->widths[6], $xw(5));
    foreach (array_slice($rows, 1) as $i => $rw) $ws->heights[$r + 1 + $i] = 16;
    $r = x_table($x, $ws, $r, $rows, ['status_col' => 6]);
    $ws->cf[] = ['H' . ($start + 1) . ':H' . ($start + count($rows) - 1), 'databar'];
    $one = std_one($ctx); $e1 = $one ? $ctx['equipments'][0] : null; // 1대: System 시트 없이 이 시트 한 흐름
    if ($one) [, $r] = x_system($x, $ctx, $e1, $ws, $r, ['hw']);
    $r = x_std($x, $ws, $r, $ctx);
    if ($one) [, $r] = x_system($x, $ctx, $e1, $ws, $r, ['lun', 'util', 'checks', 'findings', 'files']);
    if (!empty($ctx['inc_order'])) foreach (inc_seq($ctx, ['criteria', 'scope', 'visual']) as $k) { // 순서를 골랐으면 종합 구역을 번호 순서대로 요약 시트에
        if ($k === 'criteria' && inc_on($ctx, 'criteria')) $r = x_criteria($x, $ws, $r, max(8, 3 + count(health_board($ctx)['keys'])));
        if ($k === 'scope' && inc_on($ctx, 'scope') && !empty($ctx['scope'])) {
            $r = x_section($x, $ws, $r, '점검 범위 (Inspection Scope)'); $r0 = $r;
            $r = x_table($x, $ws, $r, array_map(function ($v) { return array_pad([$v[0], $v[1]], 8, ''); }, $ctx['scope']), ['header' => false, 'label_cols' => [0]]);
            foreach ($ctx['scope'] as $i => $v) { $ws->merges[] = 'B' . ($r0 + $i) . ':H' . ($r0 + $i); $ws->heights[$r0 + $i] = max(18, 15 * (int)ceil(mb_strlen((string)$v[1]) / 60)); }
        }
        if ($k === 'visual' && !empty(($ctx['report']['sections'] ?? [])['visual'])) { $r = x_section($x, $ws, $r, '육안 점검 (Visual Inspection)'); $r = x_table($x, $ws, $r, x_visual_rows($ctx), x_visual_opt()); }
    }
    elseif (inc_on($ctx, 'health') && inc_on($ctx, 'criteria')) $r = x_criteria($x, $ws, $r, max(8, 3 + count(health_board($ctx)['keys'])));
    if (count($ctx['equipments']) >= 2 && inc_on($ctx, 'kpi')) {
        $r = x_section($x, $ws, $r, '장비별 Data 용량 사용률 / 건강 점수');
        $s0 = $r; $rows = [['System', 'Data 사용률(%)', '건강 점수', '판정']];
        foreach ($ctx['equipments'] as $e) $rows[] = ['#' . $e['seq'] . ' ' . $e['model'], $e['analysis']['capacity']['pct'], $e['analysis']['score'] ?? '-', eq_status_text($e)];
        $r = x_table($x, $ws, $r, $rows, ['status_col' => 3]);
        $ws->cf[] = ['B' . ($s0 + 1) . ':C' . ($s0 + count($rows) - 1), 'databar'];
    }
    $r = x_section($x, $ws, $r, '장애 및 진단 의견 (엔지니어 검토 완료)');
    $r = x_diag($x, $ws, $r, $ctx['diagnosis']); // 제목·번호·표 구조대로
    return [$ws, $r];
}
/* 공용 기본 현황 표 (모든 장비, 엑셀은 줄을 자르지 않고 전부) */
function x_std($x, $ws, $r, $ctx) {
    foreach (std_sections($ctx, 0) as $s) {
        $r = x_section($x, $ws, $r, $s['title']);
        if (!$s['rows']) { $r = x_note($x, $ws, $r, $s['note']); continue; }
        $o = ['status_col' => ['sum_vol' => 6, 'sum_inode' => 4][$s['key']] ?? null];
        if ($s['key'] === 'sum_cmd') $o = ['label_cols' => [0], 'tint' => function ($j, $v) { $k = std_ck_tint($v); return $j >= 3 && $k ? STATUS_COLOR[$k] : null; }];
        $r = x_table($x, $ws, $r, $s['rows'], $o);
        if ($s['note'] !== '') $r = x_note($x, $ws, $r - 1, $s['note']);
    }
    return $r;
}
/* 종합 판정 및 장비 헬스 (요약 시트): 판정 줄 + 확인이 필요한 영역 + 장비 × 영역 신호등 + 판정 기준 */
const X_SOFT = ['critical' => 'F6E4E1', 'warning' => 'F6EEDC', 'normal' => 'E2F0E8', 'na' => 'FFFFFF'];
function x_hcolor($st) { return $st === 'na' ? C_GREY : STATUS_COLOR[$st]; }
function x_health($x, $ws, $r, $ctx) {
    $B = health_board($ctx); $st = $B['status']; $nc = 3 + count($B['keys']);
    for ($c = 9; $c <= $nc; $c++) $ws->widths[$c] = $ws->widths[$c] ?? 12;
    $r = x_section($x, $ws, $r, '현재 장비 운영 건전성 평가 (Health Overview)');
    $ws->merges[] = "A$r:B$r"; $ws->merges[] = "C$r:" . col_letter($nc) . $r;
    $big = $x->st->get(['size' => 16, 'bold' => true, 'color' => x_hcolor($st), 'fill' => X_SOFT[$st] === 'FFFFFF' ? C_PALE : X_SOFT[$st], 'h' => 'center', 'border' => true]);
    $ws->set($r, 1, '종합 판정: ' . $B['word'], $big); $ws->set($r, 2, null, $big);
    $sm = $x->st->get(['size' => 10, 'color' => C_INK, 'fill' => C_PALE, 'indent' => 1, 'border' => true]);
    for ($c = 3; $c <= $nc; $c++) $ws->set($r, $c, $c === 3 ? $B['summary'] : null, $sm);
    $ws->heights[$r] = 30; $r++;
    $multi = count($ctx['equipments']) > 1;
    foreach (array_slice($B['notes'], 0, 8) as [$sv, $lab, $seq, $note]) {
        $ws->merges[] = "A$r:" . col_letter($nc) . $r;
        $ws->set($r, 1, HEALTH_MARK[$sv] . ' ' . HEALTH_WORD[$sv] . ' · ' . $lab . ($multi ? " (#$seq)" : '') . ($note !== '' ? ' — ' . $note : ''), $x->st->get(['size' => 9.5, 'color' => x_hcolor($sv), 'indent' => 1])); $r++;
    }
    $r++;
    $rows = [array_merge(['장비', '판정', '점수'], $B['labels'])];
    foreach ($B['rows'] as $row) {
        $c = ['#' . $row['seq'] . ' ' . $row['name'], ['v' => HEALTH_WORD[$row['status']], 'color' => x_hcolor($row['status']), 'bold' => true], $row['score'] ?? '-'];
        foreach ($B['keys'] as $k) { $v = $row['domains'][$k] ?? 'na'; $c[] = ['v' => HEALTH_MARK[$v] . ' ' . HEALTH_WORD[$v], 'color' => x_hcolor($v), 'fill' => X_SOFT[$v], 'bold' => !in_array($v, ['na', 'normal'], true)]; }
        $rows[] = $c;
    }
    $r = x_table($x, $ws, $r, $rows) - 1;
    $ws->merges[] = "A$r:" . col_letter($nc) . $r;
    $ws->set($r, 1, "● 정상  ▲ 주의  ■ 위험  – 확인 못 함(로그에 해당 출력 없음, 판정 제외)\n" . HEALTH_RULE_TEXT, $x->st->get(['size' => 8, 'color' => C_GREY, 'wrap' => true, 'v' => 'top'])); $ws->heights[$r] = 30;
    return $r + 2;
}
/* 판정 기준 표 (요약 시트) */
function x_criteria($x, $ws, $r, $nc) {
    $r = x_section($x, $ws, $r, '판정 기준 (Health Criteria)');
    $cr = health_criteria_rows(); $rows = [];
    foreach ($cr as $i => $c) $rows[] = $i === 0 ? ['점검 영역', ['v' => '● 정상', 'color' => C_GREEN], '', '', ['v' => '▲ 주의', 'color' => C_AMBER], '', '', ['v' => '■ 위험', 'color' => C_RED]] : [$c[0], $c[1], '', '', $c[2], '', '', $c[3]];
    foreach ($rows as $i => $_) { $rr = $r + $i; $ws->merges[] = "B$rr:D$rr"; $ws->merges[] = "E$rr:G$rr"; if ($nc > 8) $ws->merges[] = "H$rr:" . col_letter($nc) . $rr; }
    $rows = array_map(function ($row) use ($nc) { return array_pad($row, $nc, ''); }, $rows);
    for ($i = 1; $i < count($rows); $i++) $ws->heights[$r + $i] = 30; // 합친 칸은 높이가 저절로 늘지 않음
    return x_table($x, $ws, $r, $rows, ['label_cols' => [0]]);
}
/* 마지막 장비 시트 맨 아래: 엔지니어 최종 Comment + 점검자·고객 서명 (장비 시트가 없으면 요약 뒤 새 시트) */
function x_final($x, $ctx, $ws = null, $r = 0) {
    if (!$ws) { $ws = $x->sheet('점검 확인'); $r = x_title($x, $ws, '점검 완료 확인', "{$ctx['report']['type_label']} · No. {$ctx['report']['no']} · {$ctx['report']['date']}"); $ws->widths = [1 => 16, 20, 18, 24, 14, 14, 12, 12]; }
    else $r += 1;
    $r = x_section($x, $ws, $r, '엔지니어 최종 Comment');
    $r = x_note($x, $ws, $r, $ctx['final_comment'], C_LIGHT);
    $r = x_section($x, $ws, $r, '점검자 확인 및 서명');
    $eng = $ctx['engineer'];
    x_table($x, $ws, $r, [['회사명', $ctx['company']['name'], '연락처', $eng['phone'] ?: ($ctx['company']['tel'] ?? '')],
        ['점검자', trim($eng['name'] . ' ' . $eng['title']) . ' (서명)', '이메일', $eng['email'] ?: ($ctx['company']['email'] ?? '')],
        ['회사 주소', $ctx['company']['address'], '고객확인', sign_cell(customer_signer($ctx))],
        ['서명 일시', sign_when_v($eng['signed_at'] ?? ''), '서명 일시', sign_when_v($ctx['customer_sign']['at'] ?? '')]], ['header' => false, 'label_cols' => [0, 2]]); // 서명 아래에 실제 확정·서명 시각 (없으면 빈 칸)
    if (!empty($eng['sign']) && is_file($eng['sign'])) { $ws->heights[$r + 1] = 30; $ws->images[] = [$eng['sign'], 2, $r + 1, 34, 150, 3]; } // 점검자 칸: 미리 등록한 엔지니어 서명
}
/* 장비 한 대 시트. $ws 를 주면 그 시트의 $r 줄부터 $only 조각만 (1대 보고서: 요약 시트 한 흐름) */
function x_system($x, $ctx, $e, $ws = null, $r = 0, $only = null) {
    if (!$ws) {
    $ws = $x->sheet("System {$e['seq']}");
    $r = x_title($x, $ws, "System {$e['seq']} · {$e['vendor']} {$e['model']}", "S/N {$e['serial']} · OS {$e['os_version']} · {$e['analysis']['status_label']} · Health {$e['analysis']['score']}");
    $ws->widths = [1 => 16, 22, 14, 14, 11, 11, 14, 16];
    }
    $d = disk_report_rows($e);
    $parts = [];
    $parts['disks'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    if ($d['layout'] && inc_on($ctx, 'disks')) {
        $r = x_section($x, $ws, $r, '디스크 구성 (Disk Configuration)');
        $r = x_table($x, $ws, $r, $d['layout']);
        if ($d['aggrs']) { $ws->set($r, 1, '애그리거트별: ' . $d['aggrs'], $x->st->get(['size' => 9])); $r++; }
        $ws->set($r, 1, $d['note'], $x->st->get(['size' => 8, 'color' => C_GREY])); $r += 2;
    }
    };
    $parts['aggr'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    if (inc_on($ctx, 'aggr')) {
    $r = x_section($x, $ws, $r, 'Aggregate 현황'); $a0 = $r;
    $rows = [['Node', 'Aggr Name', 'Total(GB)', 'Used(GB)', 'Used(%)', 'Avail(GB)', 'State']];
    foreach ($e['parsed']['aggregates'] ?? [] as $a) $rows[] = $a['total_gb'] === null ? [$a['node'] ?? '', $a['name'], '', '', '', '', $a['state'] ?? '']
        : [$a['node'] ?? '', $a['name'], round($a['total_gb'], 1), round($a['used_gb'], 1), (int)$a['pct'], round($a['avail_gb'], 1), $a['state'] ?? ''];
    $r = x_table($x, $ws, $r, $rows);
    if (count($rows) > 1) { $ref = 'E' . ($a0 + 1) . ':E' . ($a0 + count($rows) - 1); $ws->cf[] = [$ref, 'databar']; $ws->cf[] = [$ref, 'ge95']; }
    }
    };
    $parts['vol'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    // 엑셀은 볼륨 전체 목록을 싣는 문서라, '볼륨 현황'을 직접 끈 경우(포함 항목에서 해제)에만 뺍니다
    if (!isset($ctx['inc_off']) || !in_array('vol', $ctx['inc_off'], true)) {
    $r = x_section($x, $ws, $r, 'Volume 현황 (전체)'); $v0 = $r;
    $rows = [['Node/SVM', 'Volume', 'Total(GB)', 'Used(GB)', 'Used(%)', 'Inode(%)', 'Remarks', 'Aggregate']];
    foreach ($e['parsed']['volumes'] ?? [] as $v) $rows[] = [$v['node'] ?? '', $v['name'], round($v['total_gb'], 1), round($v['used_gb'], 1), (int)$v['pct'], isset($v['inode_pct']) ? (int)$v['inode_pct'] : '-', vol_remark($v['pct']), $v['aggr'] ?? ''];
    $r = x_table($x, $ws, $r, $rows, ['status_col' => 6]);
    if (count($rows) > 1) $ws->cf[] = ['E' . ($v0 + 1) . ':E' . ($v0 + count($rows) - 1), 'databar'];
    if (!empty($e['parsed']['volumes_hidden'])) { $ws->set($r, 1, "※ 루트·제외 볼륨 {$e['parsed']['volumes_hidden']}개는 표에서 뺐습니다.", $x->st->get(['size' => 8, 'color' => C_GREY])); $r++; }
    }
    };
    $parts['hw'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    if (inc_on($ctx, 'hw') && ($t = lv_hw_table($e))) {
        $r = x_section($x, $ws, $r, '하드웨어 사양 (sysconfig -a)');
        $r = x_table($x, $ws, $r, $t);
        if (($n = lv_hw_note($e)) !== '') { $ws->set($r, 1, $n, $x->st->get(['size' => 8, 'color' => C_GREY])); $r += 2; }
    }
    };
    $parts['lun'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    if (inc_on($ctx, 'lun')) { // 엑셀은 LUN 전체 목록
        [$t, $n] = lv_lun_table($e, 2000);
        if ($t) { $r = x_section($x, $ws, $r, "LUN 현황 ({$n}개)"); $r = x_table($x, $ws, $r, $t); }
    }
    };
    $parts['util'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    if (!empty($e['util']) && inc_on($ctx, 'util')) {
        [$n, $i] = util_tables($e['util'], 50);
        if ($n) { $r = x_section($x, $ws, $r, '시스템 사용률 – 노드별 CPU · 디스크 · 네트워크'); $r = x_table($x, $ws, $r, $n, ['status_col' => 4]); }
        if ($i) { $r = x_section($x, $ws, $r, '시스템 사용률 – 인터페이스별 네트워크'); $r = x_table($x, $ws, $r, $i, ['status_col' => 6]); }
    }
    };
    $parts['findings'] = function () use ($x, $ws, $ctx, $e, $d, &$r) {
    if (inc_on($ctx, 'findings')) {
    $r = x_section($x, $ws, $r, '로그 분석 진단 (Diagnostic Findings)');
    $rows = [['등급', '구분', '진단', '상세', '권고 조치']];
    foreach ($e['analysis']['findings'] as $f) $rows[] = [STATUS_TEXT[$f['severity']], $f['category'], $f['title'], $f['detail'], $f['recommendation']];
    if (count($rows) === 1) $rows[] = ['Normal', '-', '주요 이상 징후 없음', '', '정기 모니터링 유지'];
    $r = x_table($x, $ws, $r, $rows, ['status_col' => 0]);
    // 진단 근거: 로그에서 확인한 실제 내용 전부 (이벤트는 이름별, NetApp 설명 원문 포함). 2026-12-15
    foreach (ev_findings($e) as $f) { $r = x_section($x, $ws, $r, '진단 근거 – ' . $f['title']); $r = x_table($x, $ws, $r, ev_evidence_table($f['evidence'], 60, true)); if (!empty($f['evidence']['note'])) $r = x_note($x, $ws, $r, $f['evidence']['note']); }
    // 진단별 조치 방법 (간단 = 단계, 복잡 = 공식 문서 URL). 같은 조치는 한 번만
    $seen = []; $gs = [];
    foreach ($e['analysis']['findings'] as $f) { $g = $f['guide'] ?? null; if (!$g || $f['severity'] === 'info' || isset($seen[$g['id']])) continue; $seen[$g['id']] = 1; $gs[] = '■ ' . $f['title'] . ($g['level'] === 'docs' ? ' (공식 문서 참고)' : '') . "\n" . x_guide_text($g); }
    if ($gs) { $r = x_section($x, $ws, $r, '조치 방법 (NetApp Knowledge Base · 공식 문서 기준)'); foreach ($gs as $t) $r = x_note($x, $ws, $r, $t) - 1; $r++; }
    $top = $e['parsed']['events']['top'] ?? [];
    if ($top) {
        $r = x_section($x, $ws, $r, '주요 이벤트 (Top Events)');
        $rows = [['Severity', 'Event', 'Count']]; foreach ($top as $t) $rows[] = [strtoupper($t['severity']), $t['event'], (int)$t['count']];
        $r = x_table($x, $ws, $r, $rows, ['tint' => function ($j, $v) { return $j === 0 ? (in_array($v, ['EMERGENCY', 'ALERT'], true) ? C_RED : C_AMBER) : null; }]);
    }
    }
    };
    if ($only !== null) { // 1대 보고서: 정한 조각만 정한 순서로
        foreach ($only as $k) {
            if ($k === 'checks') { if ((($ctx['report']['sections'] ?? [])['checks'] ?? false) && !empty($e['cmd_checks'])) $r = x_checks($x, $ws, $r, $e, true); }
            elseif ($k === 'util') { if (($ctx['report']['sections'] ?? [])['util'] ?? false) $parts['util'](); }
            elseif ($k === 'files') { if (!empty($e['parsed']['files'])) { $ws->set($r, 1, '분석 로그: ' . implode(', ', $e['parsed']['files']), $x->st->get(['size' => 8, 'color' => C_GREY])); $r++; }
                if (($rl = eq_repair_line($e)) !== '') { $ws->set($r, 1, $rl, $x->st->get(['size' => 8, 'color' => C_GREY])); $r++; } }
            elseif (($ctx['report']['sections'] ?? [])['system'] ?? true) $parts[$k]();
        }
        return [$ws, $r];
    }
    foreach (inc_seq($ctx, ['hw', 'disks', 'aggr', 'vol', 'lun', 'util', 'findings']) as $k) $parts[$k](); // 고른 순서대로 (정하지 않았으면 지금까지의 순서)
    if ((($ctx['report']['sections'] ?? [])['checks'] ?? false) && !empty($e['cmd_checks'])) $r = x_checks($x, $ws, $r, $e);
    if (!empty($e['parsed']['files'])) { $ws->set($r, 1, '분석 로그: ' . implode(', ', $e['parsed']['files']), $x->st->get(['size' => 8, 'color' => C_GREY])); $r++; }
    if (($rl = eq_repair_line($e)) !== '') { $ws->set($r, 1, $rl, $x->st->get(['size' => 8, 'color' => C_GREY])); $r++; } // 로그 보정 참고 (2026-12-15)
    return [$ws, $r];
}
/* 점검 항목 결과 (명령어별 결과·확인 내용) */
function x_checks($x, $ws, $r, $e, $one = false) {
    $r = x_section($x, $ws, $r, '점검 항목 결과' . ($one ? ' (Check Results by Command)' : ''));
    $rows = [['항목', '명령어', '확인 포인트', '결과', '확인 내용']];
    foreach ($e['cmd_checks'] as $c) $rows[] = [$c['group'], $c['cmd'], $c['point'], STATUS_TEXT[$c['status']] ?? '', $c['summary']];
    return x_table($x, $ws, $r, $rows, ['status_col' => 3]);
}
function x_service($x, $ctx) {
    if (empty($ctx['report']['service'])) return;
    $ws = $x->sheet('서비스 작업');
    $r = x_title($x, $ws, '서비스 작업 내역', 'Service Code: ' . implode(', ', $ctx['report']['service_codes']), 4);
    $ws->widths = [1 => 18, 90];
    foreach ($ctx['report']['service'] as $sv) { $r = x_section($x, $ws, $r, $sv['title']); $r = x_table($x, $ws, $r, $sv['rows'], ['header' => false, 'label_cols' => [0]]); }
}
function x_perf($x, $ctx, $e) {
    $pf = $e['perf']; if (!$pf) return;
    $ws = $x->sheet("성능 #{$e['seq']}");
    $per = ($pf['period']['from'] ?? '') ? ' · 기간 ' . $pf['period']['from'] . ' ~ ' . ($pf['period']['to'] ?? '') : '';
    $r = x_title($x, $ws, "System {$e['seq']} 성능 세부 분석 (Performance Archive)", $pf['file'] . " · 업로드 {$pf['uploaded']}$per · 판정 " . STATUS_TEXT[$pf['status']], 7);
    $ws->widths = [1 => 12, 22, 34, 12, 12, 12, 10];
    if ($sr = perf_system_rows($pf)) {
        $r = x_section($x, $ws, $r, '시스템 점검 (아카이브의 AutoSupport 정보)');
        $rows = [['점검 항목', '확인 내용', '결과']]; foreach ($sr as [$k, $v, $st2]) $rows[] = [$k, $v, ['normal' => '정상', 'warning' => '요주의', 'critical' => '위험', 'info' => '참고'][$st2]];
        $r = x_table($x, $ws, $r, $rows);
    }
    if ($pf['metrics']) {
        $r = x_section($x, $ws, $r, '주요 지표');
        $rows = [['구분', '오브젝트', '카운터', '평균', '95%', '최대', '단위']];
        foreach ($pf['metrics'] as $m) $rows[] = [PERF_GROUP_KO[$m['group']] ?? $m['group'], $m['object'], $m['counter'], $m['avg'], $m['p95'], $m['max'], $m['unit']];
        $r = x_table($x, $ws, $r, $rows);
    }
    if ($pf['findings']) {
        $r = x_section($x, $ws, $r, '성능 진단');
        $rows = [['등급', '진단', '상세', '권고 조치']]; foreach ($pf['findings'] as $f) $rows[] = [STATUS_TEXT[$f['severity']], $f['title'], $f['detail'], $f['recommendation']];
        $r = x_table($x, $ws, $r, $rows, ['status_col' => 0]);
    }
    $r = x_section($x, $ws, $r, '세부 분석 의견' . ($pf['model'] && $pf['model'] !== 'rule-based' ? ' (AI 초안, 엔지니어 검토)' : ''));
    foreach (explode("\n", $pf['text']) as $ln) { $ws->set($r, 1, $ln, $x->st->get(['size' => 9])); $ws->merges[] = "A$r:G$r"; $r++; }
}
function x_visual_rows($ctx) {
    $eqs = $ctx['equipments']; $rows = [array_merge(['Inspection Item'], array_map(function ($e) { return "#{$e['seq']} {$e['model']}"; }, $eqs))];
    foreach (VISUAL_ITEMS as [$k, $label]) { $row = [$label]; foreach ($eqs as $e) $row[] = $e['visual'][$k] ?? '-'; $rows[] = $row; }
    return $rows;
}
function x_visual_opt() { return ['label_cols' => [0], 'tint' => function ($j, $v) { return $j > 0 ? ($v === '비정상' ? C_RED : ($v === '정상' ? C_GREEN : null)) : null; }]; }
function x_visual($x, $ctx) {
    $eqs = $ctx['equipments']; $n = count($eqs);
    $ord = !empty($ctx['inc_order']);
    $ws = $x->sheet($ord ? '자동점검' : '육안점검');
    $r = x_title($x, $ws, $ord ? '주요 점검 항목 – 로그 기반 자동 점검' : '주요 점검 항목 – 육안 점검', $ord ? '육안 점검 결과는 요약 시트에 있습니다' : '엔지니어 최종 선택 결과', 2 + $n);
    $ws->widths = [1 => 28]; for ($i = 0; $i < $n; $i++) $ws->widths[2 + $i] = 14; $ws->widths[2 + $n] = 30;
    if (empty($ctx['inc_order'])) $r = x_table($x, $ws, $r, x_visual_rows($ctx), x_visual_opt()); // 순서를 골랐으면 육안 점검 표는 요약 시트의 제 번호 자리에
    $r = x_section($x, $ws, $r, '로그 기반 자동 점검 매트릭스');
    $rows = [array_merge(['Category', 'Inspection Item'], array_map(function ($e) { return '#' . $e['seq']; }, $eqs), ['Standard / Criteria'])];
    foreach (INSPECTION_MATRIX as [$cat, $item, $crit]) { $row = [$cat, $item]; foreach ($eqs as $e) $row[] = $e['checks'][$item] ?? NA_TEXT; $row[] = $crit; $rows[] = $row; }
    x_table($x, $ws, $r, $rows, ['label_cols' => [0], 'tint' => function ($j, $v) { return ['✔' => C_GREEN, '!' => C_AMBER, '✖' => C_RED][$v] ?? null; }]);
}
function x_workplan($x, $ctx) {
    $ws = $x->sheet('세부작업계획', 1); $ws->landscape = true; $plan = $ctx['plan'];
    $r = x_title($x, $ws, $ctx['plan_title'], "{$ctx['customer']['name']} · {$ctx['report']['subtype_label']} · " . ($plan['schedule'] ?? ''), 7);
    $ws->widths = [1 => 6, 20, 24, 60, 18, 10, 22];
    $r = x_table($x, $ws, $r, [
        ['고객사', $ctx['customer']['name'], '', '작업 장소', $plan['location'] ?? '', '', ''],
        ['작업 일정', $plan['schedule'] ?? '', '', '작업 목적', $plan['purpose'] ?? '', '', ''],
        ['대상 장비', implode(', ', array_map(function ($e) { return "{$e['model']}({$e['name']})"; }, $ctx['equipments'])), '', '목표 버전/부품', $plan['target'] ?? '', '', ''],
    ], ['header' => false, 'label_cols' => [0, 3]]);
    $eng = $ctx['engineer']; $who = $ctx['company']['name'] . "\n" . trim($eng['name'] . ' ' . $eng['title']);
    $rows = [['No', 'Type(단계)', 'Activity', '상세 작업 내용', 'Who', 'Time(분)', '서비스 영향/비고']]; $tot = 0;
    foreach ($plan['steps'] ?? [] as $i => $s) { $m = (int)($s['minutes'] ?? 0); $tot += $m; $rows[] = [$s['no'] ?? $i + 1, $s['phase'] ?? '', $s['activity'] ?? '', $s['detail'] ?? '', ($s['who'] ?? '') ?: $who, $m, $s['impact'] ?? '']; }
    $rows[] = ['', '', '', '총 소요시간', '', $tot, ''];
    $r = x_table($x, $ws, $r, $rows, ['tint' => function ($j, $v) { return ($j === 6 && is_string($v) && $v !== '' && mb_strpos($v, '없음') === false) ? C_RED : null; }]);
    $r = x_section($x, $ws, $r, '롤백 계획');
    x_table($x, $ws, $r, [['롤백 기준', ($plan['rollback_criteria'] ?? '') ?: '작업 단계별 정상 확인 실패, 서비스 영향 허용 시간 초과 시'],
        ['롤백 절차', $plan['rollback'] ?? ''], ['의사 결정', ($plan['decision_maker'] ?? '') ?: '고객사 담당자와 협의 후 결정']], ['header' => false, 'label_cols' => [0]]);
    for ($k = 0; $k < 3; $k++) { $ws->merges[] = 'B' . ($r + $k) . ':G' . ($r + $k); $ws->heights[$r + $k] = 32; }
}
function build_xlsx($ctx, $path) {
    $x = new Xlsx(); $x->title = $ctx['report']['title'];
    // 구성: 종합(요약·작업·서비스·육안) → 장비마다 자기 시트(+ 성능) → 마지막 장비 시트 맨 아래에 최종 Comment·서명
    $sum = x_summary($x, $ctx);
    if (!empty($ctx['report']['done'])) x_done($x, $ctx); elseif ($ctx['report']['type'] === 'workplan') x_workplan($x, $ctx);
    x_service($x, $ctx);
    $SEC = $ctx['report']['sections'] ?? service_sections([]);
    if ($SEC['visual'] ?? false) x_visual($x, $ctx);
    $last = [null, 0];
    $one = std_one($ctx);
    if ($one) $last = $sum; // 1대: 장비 시트 없이 요약 시트 맨 아래에 최종 의견·서명
    foreach ($ctx['equipments'] as $e) {
        if (!$one && (($SEC['system'] ?? false) || ($SEC['checks'] ?? false) || ($SEC['util'] ?? false))) $last = x_system($x, $ctx, $e);
        x_perf($x, $ctx, $e);
    }
    x_final($x, $ctx, $last[0], $last[1]); // 마지막 장비 시트 맨 아래
    if (!empty($ctx['history'])) x_history($x, $ctx, 0); // 맨 앞: 표지 → 점검 이력 → 요약 …
    if (!empty($ctx['cover'])) x_cover($x, $ctx['cover'], C_BLUE, $ctx);
    $x->save($path);
}
/* 엑셀 '조치 방법' 칸: 단계 + 참고 문서 URL */
function x_guide_text($g) {
    if (!$g) return '';
    $L = []; foreach ($g['steps'] as $i => $st) $L[] = ($i + 1) . ". $st";
    foreach ($g['refs'] as $r) $L[] = "참고: {$r['title']} – {$r['url']}";
    return implode("\n", $L);
}
