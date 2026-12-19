<?php
/* 모든 보고서 파일에 휴대폰용 QR 넣기 (MRS 2.4.0, 사용자 2026-12-20 "모든보고서에는 qr을 넣토록한다")
   - PDF: 만드는 동안 Pdf::$docQr 를 켜 두면 첫 쪽 오른쪽 위에 그립니다 (pdf.php output). 표준·고객 양식·다시 그린 양식·작업계획서·완료 보고서·서명본 PDF 모두 같은 Pdf 로 만듭니다.
   - PPT·엑셀·워드: 다 만든 파일(zip)에 QR 그림(PNG)을 넣습니다. PPT = 첫 슬라이드 오른쪽 위, 엑셀 = 첫 시트 내용 오른쪽 옆(내용을 가리지 않게), 워드 = 첫 쪽 오른쪽 위(글 위에 떠 있음).
   - QR 안의 글 = qr_link(보고서 번호): 휴대폰으로 찍으면 로그인 뒤 그 점검 건 파일 (#/qr). 외부 라이브러리 없음(PNG 도 직접 만듦). */

/* QR → PNG (흑백 8비트, 조용한 테두리 4칸). GD 없이도 됩니다 */
function qr_png($text, $mod = 8) {
    $m = qr_matrix($text); $n = count($m); $q = 4; $W = ($n + 2 * $q) * $mod; $raw = '';
    for ($y = 0; $y < $W; $y++) { $r = intdiv($y, $mod) - $q; $line = "\0";
        for ($x = 0; $x < $W; $x++) { $c = intdiv($x, $mod) - $q; $line .= ($r >= 0 && $r < $n && $c >= 0 && $c < $n && $m[$r][$c]) ? "\0" : "\xFF"; }
        $raw .= $line; }
    $chunk = function ($t, $d) { return pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d)); };
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $W, $W, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw, 9)) . $chunk('IEND', '');
}
/* zip 안 경로 풀기: 기준 파일 폴더 + 상대 경로 */
function qr_zip_path($base, $target) {
    if ($target !== '' && $target[0] === '/') return ltrim($target, '/');
    $parts = explode('/', dirname($base) === '.' ? '' : dirname($base)); $parts = array_values(array_filter($parts, 'strlen'));
    foreach (explode('/', $target) as $p) { if ($p === '..') array_pop($parts); elseif ($p !== '.' && $p !== '') $parts[] = $p; }
    return implode('/', $parts);
}
// ZipArchive 는 같은 열기 안에서 고친 파일을 다시 읽으면 false 를 줌 → 고친 내용을 따로 기억해 두고 읽음
function qr_zbuf($z, $reset = false) { static $m = []; $k = spl_object_id($z); if ($reset) { unset($m[$k]); return null; } if (!isset($m[$k])) $m[$k] = new ArrayObject(); return $m[$k]; }
function qr_zget($z, $n) { $b = qr_zbuf($z); return isset($b[$n]) ? $b[$n] : $z->getFromName($n); }
function qr_zput($z, $n, $s) { $b = qr_zbuf($z); $b[$n] = $s; return $z->addFromString($n, $s); }
function qr_rels_path($part) { return (dirname($part) === '.' ? '' : dirname($part) . '/') . '_rels/' . basename($part) . '.rels'; }
/* rels 에 관계 하나 더하기 → 새 rId */
function qr_rels_add($z, $relsPath, $type, $target) {
    $x = qr_zget($z, $relsPath); if ($x === false) $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';
    $i = 900; while (strpos($x, "Id=\"rId$i\"") !== false) $i++;
    $x = str_replace('</Relationships>', "<Relationship Id=\"rId$i\" Type=\"$type\" Target=\"$target\"/></Relationships>", $x); qr_zput($z, $relsPath, $x);
    return "rId$i";
}
function qr_ct_png($z) {
    $ct = (string)qr_zget($z, '[Content_Types].xml');
    if (!preg_match('/<Default[^>]+Extension="png"/i', $ct)) { $ct = preg_replace('#<Types([^>]*)>#', '<Types$1><Default Extension="png" ContentType="image/png"/>', $ct, 1); qr_zput($z, '[Content_Types].xml', $ct); }
}
function qr_first_target($z, $doc, $re) { // 문서(presentation.xml·workbook.xml) 의 첫 슬라이드·시트 → zip 안 경로
    $x = (string)qr_zget($z, $doc); if (!preg_match($re, $x, $m)) return '';
    $rels = (string)qr_zget($z, qr_rels_path($doc));
    if (!preg_match('#<Relationship\b[^>]*\bId="' . preg_quote($m[1], '#') . '"[^>]*>#', $rels, $rm) || !preg_match('#Target="([^"]+)"#', $rm[0], $tm)) return '';
    return qr_zip_path($doc, $tm[1]);
}
const QR_REL_IMG = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';
/* PPT·엑셀·워드 파일에 QR 넣기. 실패하면 파일은 그대로 두고 false */
function qr_stamp_ooxml($path, $fmt, $text) {
    if (!in_array($fmt, ['pptx', 'xlsx', 'docx'], true) || !is_file($path) || $text === '') return false;
    $z = new ZipArchive(); if ($z->open($path) !== true) return false; qr_zbuf($z, true);
    try { $ok = ['pptx' => 'qr_stamp_pptx', 'xlsx' => 'qr_stamp_xlsx', 'docx' => 'qr_stamp_docx'][$fmt]($z, qr_png($text)); }
    catch (Throwable $e) { error_log('MRS QR 넣기: ' . $e->getMessage()); $ok = false; }
    qr_zbuf($z, true); $z->close(); return $ok;
}
function qr_stamp_pptx($z, $png) {
    $slide = qr_first_target($z, 'ppt/presentation.xml', '#<p:sldId\b[^>]*\br:id="([^"]+)"#'); if ($slide === '' || ($x = qr_zget($z, $slide)) === false) return false;
    if (strpos($x, 'name="MRS QR"') !== false) return true; // 이미 넣음
    $cx = 12192000; if (preg_match('#<p:sldSz\b[^>]*\bcx="(\d+)"#', (string)qr_zget($z, 'ppt/presentation.xml'), $m)) $cx = (int)$m[1];
    qr_zput($z, 'ppt/media/mrs_qr.png', $png); qr_ct_png($z);
    $rid = qr_rels_add($z, qr_rels_path($slide), QR_REL_IMG, qr_zip_rel($slide, 'ppt/media/mrs_qr.png'));
    $s = 640080; $off = 120000; $px = $cx - $s - $off; // 0.7인치, 오른쪽 위
    $pic = '<p:pic><p:nvPicPr><p:cNvPr id="9901" name="MRS QR" descr="휴대폰으로 찍으면 MRS 에서 이 점검 건 파일을 봅니다 (로그인 필요)"/><p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr>'
        . '<p:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></p:blipFill><p:spPr><a:xfrm><a:off x="' . $px . '" y="' . $off . '"/><a:ext cx="' . $s . '" cy="' . $s . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>'
        . '<p:sp><p:nvSpPr><p:cNvPr id="9902" name="MRS QR 안내"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr><p:spPr><a:xfrm><a:off x="' . ($px - 120000) . '" y="' . ($off + $s) . '"/><a:ext cx="' . ($s + 240000) . '" cy="160000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/></p:spPr>'
        . '<p:txBody><a:bodyPr wrap="none" lIns="0" tIns="0" rIns="0" bIns="0" anchor="t"/><a:lstStyle/><a:p><a:pPr algn="ctr"/><a:r><a:rPr lang="ko-KR" sz="600"><a:solidFill><a:srgbClr val="6B7280"/></a:solidFill></a:rPr><a:t>휴대폰으로 보기</a:t></a:r></a:p></p:txBody></p:sp>';
    if (strpos($x, '</p:spTree>') === false) return false;
    if (strpos($x, 'xmlns:a=') === false) $x = preg_replace('#<p:sld\b#', '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"', $x, 1);
    if (strpos($x, 'xmlns:r=') === false) $x = preg_replace('#<p:sld\b#', '<p:sld xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"', $x, 1);
    qr_zput($z, $slide, str_replace('</p:spTree>', $pic . '</p:spTree>', $x)); return true;
}
/* 기준 파일에서 대상 파일로 가는 상대 경로 (같은 zip 안) */
function qr_zip_rel($from, $to) {
    $a = array_values(array_filter(explode('/', dirname($from)), function ($p) { return $p !== '' && $p !== '.'; })); $b = explode('/', $to); $i = 0;
    while ($i < count($a) && $i < count($b) - 1 && $a[$i] === $b[$i]) $i++;
    return str_repeat('../', count($a) - $i) . implode('/', array_slice($b, $i));
}
function qr_xl_col($ref) { $n = 0; foreach (str_split(strtoupper(preg_replace('/[^A-Za-z]/', '', $ref))) as $ch) $n = $n * 26 + ord($ch) - 64; return $n; } // A=1
// 첫 시트의 마지막 열 안쪽 오른쪽 위에 둠 (인쇄 범위를 넓히지 않게). 열이 좁으면 그 다음 칸에.
function qr_xl_place($x) {
    $last = 0; if (preg_match('#<dimension ref="[A-Z]+\d+:([A-Z]+)\d+"#', $x, $m)) $last = qr_xl_col($m[1]);
    if (preg_match_all('#<c\b[^>]*\br="([A-Z]+)\d+"#', $x, $mm)) foreach ($mm[1] as $c) $last = max($last, qr_xl_col($c));
    if (preg_match_all('#<col\b[^>]*\bmax="(\d+)"#', $x, $mm)) foreach ($mm[1] as $c) if ((int)$c < 200) $last = max($last, (int)$c);
    if ($last < 1) return [0, 91440];
    $w = 8.43; if (preg_match_all('#<col\b([^>]*)/?>#', $x, $mm)) foreach ($mm[1] as $a) if (preg_match('#min="(\d+)"#', $a, $a1) && preg_match('#max="(\d+)"#', $a, $a2) && preg_match('#width="([\d.]+)"#', $a, $a3) && $a1[1] <= $last && $last <= $a2[1]) $w = (float)$a3[1];
    $emu = (int)round(($w * 7 + 5) * 9525); $qr = 640080;
    $L = ''; for ($n = $last; $n > 0; $n = intdiv($n - 1, 26)) $L = chr(65 + ($n - 1) % 26) . $L;
    if (preg_match('#<c\b[^>]*\br="' . $L . '[1-4]"[^>]*(?<!/)>(?:(?!</c>).)*<(?:v|is)\b#s', $x)) return [$last, 91440]; // 마지막 열 위쪽에 글이 있으면 가리지 않게 옆 칸으로
    return $emu >= $qr + 45720 ? [$last - 1, $emu - $qr - 45720] : [$last, 91440];
}
function qr_stamp_xlsx($z, $png) {
    $sheet = qr_first_target($z, 'xl/workbook.xml', '#<sheet\b[^>]*\br:id="([^"]+)"#'); if ($sheet === '' || ($x = qr_zget($z, $sheet)) === false) return false;
    $col = qr_xl_place($x); $off = $col[1]; $col = $col[0];
    qr_zput($z, 'xl/media/mrs_qr.png', $png); qr_ct_png($z);
    $anchor = '<xdr:oneCellAnchor><xdr:from><xdr:col>' . $col . '</xdr:col><xdr:colOff>' . $off . '</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>45720</xdr:rowOff></xdr:from><xdr:ext cx="640080" cy="640080"/>'
        . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="9901" name="MRS QR" descr="휴대폰으로 찍으면 MRS 에서 이 점검 건 파일을 봅니다 (로그인 필요)"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
        . '<xdr:blipFill><a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:embed="%RID%"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
    $srels = (string)qr_zget($z, qr_rels_path($sheet));
    if (preg_match('#<drawing\b[^>]*r:id="([^"]+)"#', $x, $dm) && preg_match('#<Relationship\b[^>]*\bId="' . preg_quote($dm[1], '#') . '"[^>]*Target="([^"]+)"#', $srels, $tm)) { // 시트에 그림판이 이미 있으면 거기에 더함
        $dr = qr_zip_path($sheet, $tm[1]); $dx = (string)qr_zget($z, $dr); if ($dx === '' || strpos($dx, 'name="MRS QR"') !== false) return $dx !== '';
        $rid = qr_rels_add($z, qr_rels_path($dr), QR_REL_IMG, qr_zip_rel($dr, 'xl/media/mrs_qr.png'));
        qr_zput($z, $dr, preg_replace('#</xdr:wsDr>#', str_replace('%RID%', $rid, $anchor) . '</xdr:wsDr>', $dx, 1)); return true;
    }
    $dr = 'xl/drawings/mrs_qr_drawing.xml';
    qr_zput($z, $dr, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
        . str_replace('%RID%', qr_rels_add($z, qr_rels_path($dr), QR_REL_IMG, '../media/mrs_qr.png'), $anchor) . '</xdr:wsDr>');
    $ct = (string)qr_zget($z, '[Content_Types].xml');
    $ct = str_replace('</Types>', '<Override PartName="/' . $dr . '" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/></Types>', $ct); qr_zput($z, '[Content_Types].xml', $ct);
    $rid = qr_rels_add($z, qr_rels_path($sheet), 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing', qr_zip_rel($sheet, $dr));
    if (strpos($x, 'xmlns:r=') === false) $x = preg_replace('#<worksheet\b#', '<worksheet xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"', $x, 1);
    $tag = '<drawing r:id="' . $rid . '"/>'; $done = false; // 시트 XML 순서: drawing 은 legacyDrawing·picture·oleObjects·controls·webPublishItems·tableParts·extLst 앞
    foreach (['<legacyDrawing', '<legacyDrawingHF', '<drawingHF', '<picture', '<oleObjects', '<controls', '<webPublishItems', '<tableParts', '<extLst'] as $t) if (($p = strpos($x, $t)) !== false) { $x = substr($x, 0, $p) . $tag . substr($x, $p); $done = true; break; }
    if (!$done) $x = str_replace('</worksheet>', $tag . '</worksheet>', $x);
    qr_zput($z, $sheet, $x); return true;
}
function qr_stamp_docx($z, $png) {
    $doc = 'word/document.xml'; $x = qr_zget($z, $doc); if ($x === false || strpos($x, 'name="MRS QR"') !== false) return $x !== false;
    qr_zput($z, 'word/media/mrs_qr.png', $png); qr_ct_png($z);
    $rid = qr_rels_add($z, 'word/_rels/document.xml.rels', QR_REL_IMG, 'media/mrs_qr.png'); $s = 640080;
    $run = '<w:r><w:drawing><wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="251659264" behindDoc="0" locked="0" layoutInCell="1" allowOverlap="1"'
        . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<wp:simplePos x="0" y="0"/><wp:positionH relativeFrom="page"><wp:posOffset>' . (7560310 - $s - 228600) . '</wp:posOffset></wp:positionH><wp:positionV relativeFrom="page"><wp:posOffset>152400</wp:posOffset></wp:positionV>'
        . '<wp:extent cx="' . $s . '" cy="' . $s . '"/><wp:effectExtent l="0" t="0" r="0" b="0"/><wp:wrapNone/><wp:docPr id="9901" name="MRS QR" descr="휴대폰으로 찍으면 MRS 에서 이 점검 건 파일을 봅니다 (로그인 필요)"/><wp:cNvGraphicFramePr/>'
        . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="9901" name="mrs_qr.png"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
        . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $s . '" cy="' . $s . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:anchor></w:drawing></w:r>';
    if (preg_match('#<w:pgSz\b[^>]*w:w="(\d+)"#', $x, $m)) $run = str_replace('<wp:posOffset>' . (7560310 - $s - 228600) . '</wp:posOffset>', '<wp:posOffset>' . ((int)$m[1] * 635 - $s - 228600) . '</wp:posOffset>', $run); // 쪽 폭(트윕 → EMU)
    if (preg_match('#<w:body>\s*<w:p\b[^>]*?(/?)>#', $x, $pm, PREG_OFFSET_CAPTURE)) { // 첫 문단 안에 (빈 문단이면 열어서)
        $at = $pm[0][1] + strlen($pm[0][0]);
        if ($pm[1][0] !== '/' && preg_match('#\G\s*<w:pPr\b(?:[^>]*/>|.*?</w:pPr>)#s', $x, $pp, 0, $at)) $at += strlen($pp[0]); // 문단 속성(w:pPr) 은 맨 앞이어야 함
        $x = $pm[1][0] === '/' ? substr($x, 0, $pm[0][1]) . substr($pm[0][0], 0, -2) . '>' . $run . '</w:p>' . substr($x, $at) : substr($x, 0, $at) . $run . substr($x, $at);
    } else $x = preg_replace('#<w:body>#', '<w:body><w:p>' . $run . '</w:p>', $x, 1);
    qr_zput($z, $doc, $x); return true;
}
/* generate_files·서명본에서 부름: 만든 파일 목록에 QR 넣기 */
function qr_stamp_made($dir, $made, $text) { foreach ($made as $m) if (in_array($m[0], ['pptx', 'xlsx', 'docx'], true)) qr_stamp_ooxml("$dir/{$m[2]}", $m[0], $text); }
