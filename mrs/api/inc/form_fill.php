<?php
/* 원본 그대로 채우기 (2026-12-11 "양식대로 그대로 만들어"):
   고객이 올린 양식 파일(PPT·엑셀·워드)을 그대로 복사해, 값이 들어갈 칸의 글만 바꿉니다. 글꼴·색·표 모양·로고·배치는 건드리지 않습니다.
   - ff_scan  : 파일 안의 글(단락·표 칸)을 차례로 읽어 번호(id)를 붙임
   - ff_guess : 규칙으로 채울 칸을 찾음 (이름표 옆 칸, Aggregate·볼륨·장비·문제점 표, □정상 □비정상, 엔지니어 의견). AI 를 쓰지 않음
   - ff_fill  : 채울 칸 표(map)대로 값을 넣어 새 파일을 만듦. 값은 로그·등록 정보에서 확인된 것만, 없으면 빈칸
   id  : PPT 단락 s3.p12 · 표 칸 s3.t0.r1.c2 / 워드 d.p4 · d.t1.r0.c1 / 엑셀 x1.B4
   map : ['cells' => [id => 넣을 글 ({{값}} 포함, '' = 비움, false = 단락 지움)],
          'rows'  => [['tbl' => 표 id, 'row' => 본뜰 줄, 'end' => 견본 마지막 줄, 'list' => aggr|vol|eq|findings, 'eq' => 장비 순번(0 = 전체), 'max' => 줄 수 한도, 'cells' => [칸 => 넣을 글]]],
          'inputs' => [키 => 이름]  (보고서 작성 때 입력하는 칸 {{in.키}})] */

const FF_EXT = ['pptx', 'xlsx', 'docx'];
const FF_LISTS = ['aggr' => 'Aggregate 목록', 'vol' => '볼륨 목록', 'eq' => '장비 목록', 'findings' => '문제점·조치 목록', 'history' => '점검 이력 (이력 대장에서 누적)', 'extra' => '작성 시 입력하는 표', 'logtbl' => '로그에서 읽는 표 (Network 구성·FC·LUN·사용률)'];
const FF_LABELS = [ // 이름표 → 값 종류 (위에서부터 먼저 맞는 것)
    'report_no' => '/(보고서|문서)\s*번호|report\s*no/iu',
    'company' => '/^(서비스\s*)?(지원|제출|점검|작업|수행)?\s*(회사|업체)\s*명?$|^(service\s*)?company$|^vendor$/iu',
    'customer' => '/^(고객\s*(사명|사|명)?|업체\s*명|기관\s*명|customer(\s*name)?|client)$/iu',
    'date' => '/^(점검|작업|방문|작성|보고)?\s*(일자|일시|날짜|일)$|^date$/iu',
    'site' => '/^(설치\s*)?(위치|장소)$|^location$|^site$/iu',
    'address' => '/^주소$|^address$/iu',
    'contact' => '/^(고객\s*)?담당자?$|^contact$|^person in charge$/iu',
    'engineer' => '/^(점검자|엔지니어|작업자|담당\s*엔지니어|engineer|작성자)$/iu',
    'tel' => '/^(연락처|전화(\s*번호)?|tel\.?|phone|h\.?p\.?)$/iu',
    'email' => '/^(e-?mail|이메일|메일)$/iu',
    'model' => '/^(장비\s*)?(모델|model)(\s*명)?$/iu',
    'serial' => '/s\/n|serial|시리얼|일련\s*번호/iu',
    'os' => '/^(ontap|os|펌웨어|firmware)(\s*(ver(sion)?\.?|버전))?$|^(ver(sion)?\.?|버전)$/iu',
    'disk' => '/^(disk(\s*type)?|디스크(\s*구성)?|장비\s*사양)$/iu',
    'host' => '/^(hostname|host|호스트(\s*(명|네임|이름))?|장비\s*명|시스템\s*명)$/iu',
    // 점검 사항 칸 (2026-12-11): 육안 점검에서 고른 값이 있으면 그 값, 없으면 로그 판정. 둘 다 없으면 빈칸
    'st_volt' => '/^(전압|voltage)(\s*상태)?$/iu', 'st_temp' => '/^(온도|temperature)(\s*상태)?$/iu', 'st_psu' => '/^(파워\s*서플라이|전원(\s*장치|\s*공급\s*장치)?|power(\s*supply)?|psu)(\s*상태)?$/iu', 'st_fan' => '/^(팬|fan|냉각\s*팬)(\s*상태)?$/iu',
    'st_batt' => '/^(nvmem|nvram|배터리|battery)\s*(상태|status)$/iu', 'st_net' => '/^(network|네트워크)\s*(상태|status)$/iu', 'st_ha' => '/^(ha|cluster|클러스터|cf)\s*(상태|status)$/iu',
    'st_log' => '/^(log|로그|이벤트|system\s*log)(\s*(메시지|message|상태))?$/iu', 'st_disk' => '/^(디스크|disk|hdd)\s*(상태|status)$/iu',
    'opinion' => '/엔지니어\s*의견|종합\s*의견|진단\s*의견|점검\s*의견|engineer.?s\s*opinion/iu',
    'comment' => '/^(특이\s*사항|최종\s*(의견|comment)|comment|engineer\s*comment)$/iu',
    'overall' => '/^(종합\s*판정|overall(\s*status)?)$/iu',
    'purpose' => '/^작업\s*목적$/u', 'plan_title' => '/^작업\s*명$/u', // 작업계획서 양식에서만 채움
    'x' => '/^(remarks?|비\s*고|note|고객\s*확인|확인자|사용\s*용도|용도|작업\s*구분|점검\s*(목적|대상|방법|도구)|(network|네트워크|fc|san|fcp)\s*구성)$/iu', // 이름표이지만 MRS 값으로 채우지 않는 칸
];
const FF_VIS = ['logical' => '/logical|논리/iu', 'volume' => '/volume|볼륨/iu', 'partner_fw' => '/partner|f\/w|펌웨어/iu', 'controller' => '/controller|컨트롤러|i\/o/iu', 'psu' => '/power|전원|psu/iu',
    'fan' => '/fan|팬|냉각/iu', 'battery' => '/battery|배터리|bbu|nvram/iu', 'sfp' => '/sfp|gbic/iu', 'syslog' => '/log|로그/iu', 'cache' => '/cache|캐시/iu', 'cable' => '/cable|케이블|port|포트/iu', 'hdd' => '/hdd|disk|디스크|spare/iu'];
const FF_BOX = '/[□☐■☑☒▣]\s*(정상|비정상|양호|불량|이상\s*없음|이상\s*있음|N\/A|해당\s*없음)/u';

/* ───────── XML 훑기 ───────── */
/* $st 에서 시작하는 <$tag …> 의 짝이 맞는 닫는 태그 바로 뒤 위치 (같은 이름이 겹쳐 있어도) */
function ff_close($xml, $st, $tag) {
    $d = 0; $p = $st;
    while (preg_match("#<(/?)$tag(?=[ >/])[^>]*?(/?)>#", $xml, $m, PREG_OFFSET_CAPTURE, $p)) {
        $p = $m[0][1] + strlen($m[0][0]);
        if ($m[2][0] === '/') { if ($d === 0) return $p; continue; }
        $d += $m[1][0] === '/' ? -1 : 1;
        if ($d <= 0) return $p;
    }
    return null;
}
/* 맨 바깥의 <$tag> 요소들로 나눔: [앞 글, [요소…], [요소 뒤 글…]] */
function ff_split($xml, $tag) {
    $items = []; $seps = []; $pos = 0; $head = null;
    while (preg_match("#<$tag(?=[ >])#", $xml, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $st = $m[0][1]; $end = ff_close($xml, $st, $tag); if ($end === null) break;
        if ($head === null) $head = substr($xml, 0, $st); else $seps[] = substr($xml, $pos, $st - $pos);
        $items[] = substr($xml, $st, $end - $st); $pos = $end;
    }
    if ($head === null) return [$xml, [], []];
    $seps[] = substr($xml, $pos);
    return [$head, $items, $seps];
}
function ff_dec($s) { return html_entity_decode((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8'); }
/* 단락 하나의 글 (줄바꿈 태그는 \n) */
function ff_text($frag, $ns) {
    $frag = preg_replace("#<$ns:pPr\\b[^>]*/>|<$ns:pPr\\b[^>]*>.*?</$ns:pPr>#s", '', $frag); // 탭 설정 같은 단락 속성은 글이 아님
    preg_match_all("#<$ns:t(?:\\s[^>]*)?>(.*?)</$ns:t>|<$ns:br\\b[^>]*/?>|<$ns:tab\\b[^>]*/>#s", $frag, $m, PREG_SET_ORDER); $t = '';
    foreach ($m as $x) $t .= isset($x[1]) ? ff_dec($x[1]) : (strpos($x[0], ':br') !== false ? "\n" : ' ');
    return $t;
}
/* 본문을 단락·표 단위로 훑어 $fn(종류, 조각, 앞의 사이 글) 이 돌려준 글로 바꿈. 글상자를 품은 단락은 안쪽을 따로 훑음 */
function ff_walk($xml, $ns, $fn) {
    $out = ''; $pos = 0;
    while (preg_match("#<$ns:(tbl|p)(?=[ >])#", $xml, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $st = $m[0][1]; $kind = $m[1][0]; $end = ff_close($xml, $st, "$ns:$kind"); if ($end === null) break;
        $frag = substr($xml, $st, $end - $st); $gap = substr($xml, $pos, $st - $pos);
        if ($kind === 'p' && preg_match("#<$ns:(tbl|p)(?=[ >])#", $frag, $x, 0, 3)) {
            $o = strpos($frag, '>') + 1; $c = strrpos($frag, '</'); $fn('gap', '', $gap);
            $new = substr($frag, 0, $o) . ff_walk(substr($frag, $o, $c - $o), $ns, $fn) . substr($frag, $c);
        } else $new = $fn($kind, $frag, $gap);
        $out .= $gap . $new; $pos = $end;
    }
    return $out . substr($xml, $pos);
}
/* 표 조각 → 줄·칸. 병합으로 가려진 칸은 skip */
function ff_tbl_parse($frag, $ns) {
    [$head, $trs, $seps] = ff_split($frag, "$ns:tr"); $rows = [];
    foreach ($trs as $tr) {
        [$rh, $tcs, $cs] = ff_split($tr, "$ns:tc"); $cells = [];
        foreach ($tcs as $tc) {
            $open = substr($tc, 0, strpos($tc, '>') + 1);
            $skip = $ns === 'a' ? (bool)preg_match('/\b[hv]Merge="(1|true)"/', $open) : (bool)preg_match('#<w:vMerge(\s+w:val="continue")?\s*/>#', $tc);
            $nested = strpos($tc, "<$ns:tbl", 3) !== false;
            [, $ps] = $nested ? [null, []] : ff_split($tc, "$ns:p");
            $cells[] = ['frag' => $tc, 'text' => trim(implode("\n", array_map(function ($p) use ($ns) { return ff_text($p, $ns); }, $ps))), 'skip' => $skip || $nested];
        }
        $rows[] = ['head' => $rh, 'cells' => $cells, 'seps' => $cs];
    }
    return ['head' => $head, 'rows' => $rows, 'seps' => $seps];
}
function ff_row_join($row) { $x = $row['head']; foreach ($row['cells'] as $i => $c) $x .= $c['frag'] . $row['seps'][$i]; return $x; }

/* ───────── 글 바꾸기 (모양은 원래 단락·글자 조각의 것을 물려받음) ───────── */
function ff_xe($s) { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
function ff_p_make($model, $ns, $line) {
    preg_match("#^<$ns:p(?=[ >])[^>]*>#", $model, $open);
    preg_match("#<$ns:pPr\b[^>]*/>|<$ns:pPr\b[^>]*>.*?</$ns:pPr>#s", $model, $ppr); $ppr = $ppr[0] ?? '';
    $rest = $ppr !== '' ? str_replace($ppr, '', $model) : $model; $rpr = '';
    if (preg_match("#<$ns:r(?=[ >])[^>]*>.*?</$ns:r>#s", $rest, $run) && preg_match("#<$ns:rPr\b[^>]*/>|<$ns:rPr\b[^>]*>.*?</$ns:rPr>#s", $run[0], $rp)) $rpr = $rp[0];
    if ($ns === 'a') {
        preg_match('#<a:endParaRPr\b[^>]*/>|<a:endParaRPr\b[^>]*>.*?</a:endParaRPr>#s', $model, $end); $end = $end[0] ?? '';
        if ($rpr === '' && $end !== '') $rpr = str_replace('a:endParaRPr', 'a:rPr', $end); // 빈 칸: 단락 끝 글자 모양을 물려받음
        if ($line === '' && $end === '' && $rpr !== '') $end = preg_match('#^<a:rPr\b([^>]*?)/?>#', $rpr, $ra) ? '<a:endParaRPr' . $ra[1] . '/>' : ''; // 비우는 칸: 글자 크기를 남겨야 줄 높이가 그대로
        return ($open[0] ?? '<a:p>') . $ppr . ($line === '' ? '' : '<a:r>' . $rpr . '<a:t>' . ff_xe($line) . '</a:t></a:r>') . $end . '</a:p>';
    }
    if ($rpr === '' && preg_match('#<w:rPr\b[^>]*>.*?</w:rPr>#s', $ppr, $rp)) $rpr = $rp[0]; // 빈 칸: 단락 기호의 글자 모양
    return ($open[0] ?? '<w:p>') . $ppr . ($line === '' ? '' : '<w:r>' . $rpr . '<w:t xml:space="preserve">' . ff_xe($line) . '</w:t></w:r>') . '</w:p>';
}
/* 앞부분이 같은 글이면 앞쪽 글자 조각(이름표의 굵기·색)은 그대로 두고 달라지는 뒤쪽만 바꿈. 못 하면 null */
function ff_p_tail($frag, $ns, $old, $new) {
    if (preg_match("#<$ns:(br|fld|tab|hyperlink|fldChar|fldSimple|ins|del)\b#", $frag)) return null;
    preg_match_all("#<$ns:r(?=[ >])[^>]*>.*?</$ns:r>#s", $frag, $m, PREG_OFFSET_CAPTURE); $runs = $m[0];
    if (count($runs) < 2) return null;
    $txt = array_map(function ($r) use ($ns) { return ff_text($r[0], $ns); }, $runs); if (implode('', $txt) !== $old) return null;
    $P = 0; $n = min(mb_strlen($old), mb_strlen($new)); while ($P < $n && mb_substr($old, $P, 1) === mb_substr($new, $P, 1)) $P++;
    if ($P === 0) return null;
    $k = count($runs) - 1; $at = 0;
    foreach ($txt as $i => $t) { $len = mb_strlen($t); if ($P < $at + $len) { $k = $i; break; } $at += $len; }
    if ($P >= mb_strlen($old)) $at = mb_strlen($old) - mb_strlen($txt[$k]);
    $keep = mb_substr($txt[$k], 0, max(0, $P - $at)) . mb_substr($new, $P);
    $tOpen = $ns === 'a' ? '<a:t>' : '<w:t xml:space="preserve">'; $done = false;
    $run = preg_replace_callback("#<$ns:t(?:\s[^>]*)?>.*?</$ns:t>|<$ns:t\s*/>#s", function ($x) use (&$done, $keep, $tOpen, $ns) { if ($done) return ''; $done = true; return $tOpen . ff_xe($keep) . "</$ns:t>"; }, $runs[$k][0]);
    if (!$done) return null;
    $out = substr($frag, 0, $runs[$k][1]) . $run; $pos = $runs[$k][1] + strlen($runs[$k][0]);
    for ($j = $k + 1; $j < count($runs); $j++) { $out .= substr($frag, $pos, $runs[$j][1] - $pos); $pos = $runs[$j][1] + strlen($runs[$j][0]); }
    return $out . substr($frag, $pos);
}
function ff_p_set($frag, $ns, $text) {
    $lines = explode("\n", str_replace("\r", '', (string)$text));
    if (count($lines) === 1 && ($t = ff_p_tail($frag, $ns, ff_text($frag, $ns), $lines[0])) !== null) return $t;
    $out = ''; foreach ($lines as $ln) $out .= ff_p_make($frag, $ns, $ln); return $out;
}
function ff_cell_set($cell, $ns, $text) {
    if (strpos($cell, "<$ns:tbl", 3) !== false) return $cell;
    [$head, $ps, $seps] = ff_split($cell, "$ns:p"); if (!$ps) return $cell;
    $old = trim(implode("\n", array_map(function ($p) use ($ns) { return ff_text($p, $ns); }, $ps))); if ($old === (string)$text) return $cell;
    if (count($ps) === 1) return $head . ff_p_set($ps[0], $ns, $text) . $seps[0];
    $new = ''; foreach (explode("\n", str_replace("\r", '', (string)$text)) as $i => $ln) $new .= ff_p_make($ps[min($i, count($ps) - 1)], $ns, $ln); // 줄마다 그 자리 단락의 모양
    return $head . $new . end($seps);
}

/* ───────── 파일의 부분 목록 ───────── */
/* [[id 머리, 파일 안 이름, 화면에 보일 이름], …] — PPT 는 발표 순서, 엑셀은 시트 순서 */
function ff_parts($z, $ext) {
    $o = []; $rel = function ($path) use ($z) { $t = []; preg_match_all('#<Relationship\b[^>]*>#', (string)$z->getFromName($path), $m); foreach ($m[0] as $r) if (preg_match('#\bId="([^"]+)"#', $r, $a) && preg_match('#\bTarget="([^"]+)"#', $r, $b)) $t[$a[1]] = $b[1]; return $t; };
    if ($ext === 'pptx') {
        $tg = $rel('ppt/_rels/presentation.xml.rels'); preg_match_all('#<p:sldId\b[^>]*\br:id="([^"]+)"#', (string)$z->getFromName('ppt/presentation.xml'), $sm); $n = 0;
        foreach ($sm[1] as $rid) { $name = 'ppt/' . ltrim(preg_replace('#^/ppt/#', '', $tg[$rid] ?? ''), '/'); if (preg_match('#slides/slide(\d+)\.xml$#', $name, $x) && $z->locateName($name) !== false) $o[] = ['s' . $x[1], $name, '슬라이드 ' . (++$n)]; }
    } elseif ($ext === 'docx') {
        if ($z->locateName('word/document.xml') !== false) $o[] = ['d', 'word/document.xml', '본문'];
        for ($i = 0; $i < $z->numFiles; $i++) if (preg_match('#^word/(header|footer)(\d+)\.xml$#', $z->getNameIndex($i), $x)) $o[] = [$x[1][0] . $x[2], $x[0], $x[1] === 'header' ? '머리말' : '바닥글'];
    } elseif ($ext === 'xlsx') {
        $tg = $rel('xl/_rels/workbook.xml.rels'); preg_match_all('#<sheet\b[^>]*>#', (string)$z->getFromName('xl/workbook.xml'), $sm); $n = 0;
        foreach ($sm[0] as $s) {
            if (!preg_match('#\br:id="([^"]+)"#', $s, $a)) continue; $name = 'xl/' . ltrim(preg_replace('#^/xl/#', '', $tg[$a[1]] ?? ''), '/');
            if (!preg_match('#worksheets/[^/]+\.xml$#', $name) || $z->locateName($name) === false) continue;
            $o[] = ['x' . (++$n), $name, '시트 ' . (preg_match('#\bname="([^"]*)"#', $s, $nm) ? ff_dec($nm[1]) : $n)];
        }
    }
    return $o;
}

/* ───────── 엑셀 시트 ───────── */
function ff_col_n($c) { $n = 0; foreach (str_split($c) as $ch) $n = $n * 26 + ord($ch) - 64; return $n; }
function ff_col_s($n) { $s = ''; while ($n > 0) { $n--; $s = chr(65 + $n % 26) . $s; $n = intdiv($n, 26); } return $s; }
function ff_xl_strings($z) {
    $ss = []; $x = $z->getFromName('xl/sharedStrings.xml'); if ($x === false) return $ss;
    preg_match_all('#<si>(.*?)</si>|<si\s*/>#s', $x, $m);
    foreach ($m[1] as $si) { $si = preg_replace('#<rPh\b.*?</rPh>#s', '', (string)$si); preg_match_all('#<t(?:\s[^>]*)?>(.*?)</t>#s', $si, $t); $ss[] = ff_dec(implode('', $t[1])); }
    return $ss;
}
/* 시트 → ['pre', 'rows' => [줄 번호 => ['attr', 'cells' => [열 번호 => ['attr','body','text','kind']]]], 'post', 'merges' => [[c1,r1,c2,r2],…]] */
function ff_xl_parse($xml, $ss) {
    $a = strpos($xml, '<sheetData'); if ($a === false) return null; $gt = strpos($xml, '>', $a); $data = ''; $rest = substr($xml, $gt + 1);
    if ($xml[$gt - 1] !== '/') { $e = strpos($xml, '</sheetData>', $gt); if ($e === false) return null; $data = substr($xml, $gt + 1, $e - $gt - 1); $rest = substr($xml, $e + 12); }
    $S = ['pre' => rtrim(substr($xml, 0, $gt), '/') . '>', 'rows' => [], 'post' => '</sheetData>' . $rest, 'merges' => []]; $m = [3 => $data, 4 => $rest];
    preg_match_all('#<row\b([^>]*?)(?:/>|>(.*?)</row>)#s', $m[3] ?? '', $rs, PREG_SET_ORDER);
    foreach ($rs as $r) {
        if (!preg_match('#\br="(\d+)"#', $r[1], $rn)) continue; $cells = [];
        preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $r[2] ?? '', $cs, PREG_SET_ORDER);
        foreach ($cs as $c) {
            if (!preg_match('#\br="([A-Z]+)\d+"#', $c[1], $ref)) continue; $body = $c[2] ?? ''; $text = ''; $kind = '';
            if (strpos($body, '<f') !== false) $kind = 'f';
            if (preg_match('#\bt="s"#', $c[1]) && preg_match('#<v>(\d+)</v>#', $body, $v)) { $text = $ss[(int)$v[1]] ?? ''; $kind = $kind ?: 's'; }
            elseif (preg_match('#<is>(.*?)</is>#s', $body, $is)) { preg_match_all('#<t(?:\s[^>]*)?>(.*?)</t>#s', $is[1], $t); $text = ff_dec(implode('', $t[1])); $kind = $kind ?: 's'; }
            elseif (preg_match('#<v>(.*?)</v>#s', $body, $v)) { $text = ff_dec($v[1]); $kind = $kind ?: 'n'; }
            $cells[ff_col_n($ref[1])] = ['attr' => trim(preg_replace('#\s*\br="[^"]*"#', '', $c[1])), 'body' => $body, 'text' => $text, 'kind' => $kind];
        }
        $S['rows'][(int)$rn[1]] = ['attr' => trim(preg_replace('#\s*\br="\d+"#', '', $r[1])), 'cells' => $cells];
    }
    preg_match_all('#<mergeCell\b[^>]*\bref="([A-Z]+)(\d+):([A-Z]+)(\d+)"#', $m[4], $mg, PREG_SET_ORDER);
    foreach ($mg as $g) $S['merges'][] = [ff_col_n($g[1]), (int)$g[2], ff_col_n($g[3]), (int)$g[4]];
    return $S;
}
function ff_xl_cell_set($cell, $text) {
    $a = trim(preg_replace('#\s*\bt="[^"]*"#', '', $cell['attr']));
    if ((string)$text === '') return ['attr' => $a, 'body' => '', 'text' => '', 'kind' => ''];
    return ['attr' => trim($a . ' t="inlineStr"'), 'body' => '<is><t xml:space="preserve">' . ff_xe(str_replace("\r", '', $text)) . '</t></is>', 'text' => (string)$text, 'kind' => 's'];
}
function ff_xl_join($S) {
    ksort($S['rows']); $x = $S['pre'];
    foreach ($S['rows'] as $rn => $row) {
        ksort($row['cells']); $x .= '<row r="' . $rn . '"' . ($row['attr'] !== '' ? ' ' . $row['attr'] : '') . '>';
        foreach ($row['cells'] as $cn => $c) $x .= '<c r="' . ff_col_s($cn) . $rn . '"' . ($c['attr'] !== '' ? ' ' . $c['attr'] : '') . ($c['body'] === '' ? '/>' : '>' . $c['body'] . '</c>');
        $x .= '</row>';
    }
    $post = $S['post'];
    if (preg_match('#<mergeCells\b[^>]*>.*?</mergeCells>#s', $post, $mm)) {
        $mc = ''; foreach ($S['merges'] as $g) $mc .= '<mergeCell ref="' . ff_col_s($g[0]) . $g[1] . ':' . ff_col_s($g[2]) . $g[3] . '"/>';
        $post = str_replace($mm[0], $S['merges'] ? '<mergeCells count="' . count($S['merges']) . '">' . $mc . '</mergeCells>' : '', $post);
    }
    return $x . $post;
}
/* 견본 줄 a..b 를 $new(줄 여러 개)로 바꾸고 아래 줄·병합을 밀거나 당김 */
function ff_xl_rows($S, $a, $b, $new) {
    $n = count($new); $delta = $n - ($b - $a + 1); $rows = []; $tplMerges = [];
    foreach ($S['merges'] as $g) if ($g[1] === $a && $g[3] === $a) $tplMerges[] = $g;
    foreach ($S['rows'] as $rn => $row) {
        if ($rn >= $a && $rn <= $b) continue;
        if ($rn > $b && $delta) { foreach ($row['cells'] as $cn => $c) if ($c['kind'] === 'f') $row['cells'][$cn]['body'] = preg_replace_callback('#<f\b([^>]*)>(.*?)</f>#s', function ($m) use ($rn, $delta) { return '<f' . $m[1] . '>' . preg_replace('/(?<![A-Za-z0-9_!$])(\$?[A-Z]{1,3})' . $rn . '(?![0-9])/', '${1}' . ($rn + $delta), $m[2]) . '</f>'; }, $c['body']); $rows[$rn + $delta] = $row; }
        else $rows[$rn] = $row;
    }
    foreach ($new as $i => $row) $rows[$a + $i] = $row;
    $mg = [];
    foreach ($S['merges'] as $g) {
        if ($g[3] < $a) $mg[] = $g;
        elseif ($g[1] > $b) $mg[] = [$g[0], $g[1] + $delta, $g[2], $g[3] + $delta];
        elseif ($g[1] >= $a && $g[3] <= $b) continue;                                  // 견본 줄 안의 병합: 본뜰 줄의 것만 아래에서 줄마다 다시 만듦
        elseif ($g[1] <= $a && $g[3] >= $b) $mg[] = [$g[0], $g[1], $g[2], max($g[1], $g[3] + $delta)]; // 목록 옆에 세로로 길게 병합한 칸
        else $mg[] = $g;
    }
    for ($i = 0; $i < $n; $i++) foreach ($tplMerges as $g) $mg[] = [$g[0], $a + $i, $g[2], $a + $i];
    $S['rows'] = $rows; $S['merges'] = $mg; return $S;
}

/* ───────── 읽기: 글마다 번호 붙이기 ─────────
   blocks: ['kind' => 'p', 'id', 'loc', 'text', 'grp'] / ['kind' => 'tbl', 'id', 'loc', 'grid' => 엑셀 시트?, 'rows' => [['r' => 줄, 'cells' => [['id', 'k' => 칸, 'text', 'skip']]]]] */
function ff_scan($path, $ext) {
    if (in_array($ext, LF_EXT, true)) return lf_blocks(lf_layout($path)); // PDF·스캔·사진 양식: 배치 엔진이 읽은 표·글
    $z = new ZipArchive(); if ($z->open($path) !== true) throw new Exception('양식 파일을 열 수 없습니다.');
    $blocks = []; $ss = $ext === 'xlsx' ? ff_xl_strings($z) : [];
    foreach (ff_parts($z, $ext) as [$pfx, $name, $loc]) {
        $xml = (string)$z->getFromName($name);
        if ($ext === 'xlsx') {
            $S = ff_xl_parse($xml, $ss); if (!$S) continue; $rows = [];
            $hid = []; $span = []; foreach ($S['merges'] as $g) { $span["{$g[1]}.{$g[0]}"] = $g[2] - $g[0] + 1; for ($r = $g[1]; $r <= $g[3]; $r++) for ($c = $g[0]; $c <= $g[2]; $c++) if ($r !== $g[1] || $c !== $g[0]) $hid["$r.$c"] = 1; }
            foreach ($S['rows'] as $rn => $row) { $cells = [];
                foreach ($row['cells'] as $cn => $c) $cells[] = ['id' => "$pfx." . ff_col_s($cn) . $rn, 'k' => ff_col_s($cn), 'ci' => $cn, 'span' => $span["$rn.$cn"] ?? 1, 'text' => trim($c['text']), 'skip' => isset($hid["$rn.$cn"]), 'f' => $c['kind'] === 'f'];
                if ($cells) $rows[] = ['r' => $rn, 'cells' => $cells]; }
            $blocks[] = ['kind' => 'tbl', 'id' => $pfx, 'loc' => $loc, 'grid' => true, 'rows' => $rows];
            continue;
        }
        $ns = $ext === 'pptx' ? 'a' : 'w'; $st = ['p' => 0, 't' => 0, 'g' => 0];
        ff_walk($xml, $ns, function ($kind, $frag, $gap) use (&$blocks, &$st, $pfx, $loc, $ns) {
            $st['g'] += substr_count($gap, '<p:txBody'); if ($kind === 'gap') return '';
            if ($kind === 'p') $blocks[] = ['kind' => 'p', 'id' => "$pfx.p" . $st['p']++, 'loc' => $loc, 'text' => ff_text($frag, $ns), 'grp' => $st['g']];
            else { $T = ff_tbl_parse($frag, $ns); $id = "$pfx.t" . $st['t']++; $rows = [];
                foreach ($T['rows'] as $ri => $row) { $cells = []; foreach ($row['cells'] as $ci => $c) $cells[] = ['id' => "$id.r$ri.c$ci", 'k' => $ci, 'text' => $c['text'], 'skip' => $c['skip']]; $rows[] = ['r' => $ri, 'cells' => $cells]; }
                $blocks[] = ['kind' => 'tbl', 'id' => $id, 'loc' => $loc, 'grid' => false, 'rows' => $rows]; }
            return $frag;
        });
    }
    $z->close();
    return $blocks;
}

/* ───────── 규칙으로 채울 칸 찾기 ───────── */
function ff_norm($t) { $t = trim(preg_replace('/\s+/u', ' ', (string)$t)); $t = preg_replace('/\s*[:：]\s*$/u', '', $t); return trim(preg_replace('/\s*[\(（][^()（）]*[\)）]\s*$/u', '', $t)); }
function ff_label($t) {
    if (strpos((string)$t, "\n") !== false) return null; $n = ff_norm($t); if ($n === '' || mb_strlen($n) > 24) return null;
    foreach (FF_LABELS as $k => $re) if (preg_match($re, $n)) return $k; return null;
}
function ff_vis_key($t) {
    $n = strtolower(preg_replace('/[^A-Za-z0-9가-힣]/u', '', ff_norm($t))); if ($n === '' || mb_strlen($n) > 30) return null;
    foreach (VISUAL_ITEMS as [$k, $l]) if ($n === strtolower(preg_replace('/[^A-Za-z0-9가-힣]/u', '', $l))) return $k;
    foreach (FF_VIS as $k => $re) if (preg_match($re, (string)$t)) return $k; return null;
}
function ff_date_tpl($old, $base = 'inspection_date') {
    $s = preg_match('/\d{4}\s*년/u', $old) ? '_kr' : (preg_match('/\d{4}\s*\.\s*\d/', $old) ? '_dot' : (preg_match('#\d{4}\s*/\s*\d#', $old) ? '_slash' : ''));
    return '{{' . $base . $s . '}}';
}
/* 머리줄을 보고 어떤 목록 표인지: [종류, [칸 => 넣을 글]] 또는 null. $sample = 첫 견본 줄의 글 (단위 맞추기) */
function ff_list_kind($cells, $sample = []) {
    $heads = []; foreach ($cells as $c) if (empty($c['skip']) && ($t = trim(preg_replace('/\s+/u', ' ', (string)$c['text']))) !== '') { if (mb_strlen($t) > 30) return null; $heads[$c['k']] = $t; }
    if (count($heads) < 2) return null;
    $has = function ($re) use ($heads) { foreach ($heads as $h) if (preg_match($re, $h)) return true; return false; };
    $kind = null;
    if ($has('/문제점|issue|이상\s*(내용|사항)|장애\s*내용/iu') && $has('/조치|action|권고|recommend/iu')) $kind = 'findings';
    elseif (count($heads) >= 3 && $has('/volume|볼륨|^vol$/iu') && $has('/%|size|total|used|용량|사용|avail|크기/iu')) $kind = 'vol';
    elseif (count($heads) >= 3 && $has('/aggr|애그리/iu') && $has('/%|size|total|used|용량|사용|avail|크기/iu')) $kind = 'aggr';
    elseif (count($heads) >= 3 && count(array_filter($heads, function ($h) { return in_array(ff_label($h), ['model', 'serial', 'os'], true); })) >= 2
        && 2 * count(array_filter($heads, function ($h) { if (ff_label($h)) return true; foreach (FB_EQ_COL as $re => $ph) if (preg_match($re, ff_norm($h))) return true; return false; })) > count($heads)) $kind = 'eq'; // 머리줄 칸의 과반이 열 이름일 때만 (이름표 옆에 값이 있는 표는 아님)
    elseif (count($heads) >= 3 && $has('/일자|날짜|점검일|작업일|^date$/iu') && $has('/작업\s*자|점검\s*자|엔지니어|담당|engineer/iu') && $has('/내용|내역|작업\s*명|비고|description/iu')) $kind = 'history'; // 점검 이력 표
    if (!$kind && lv_table_kind('', array_values($heads))) { // 로그에서 읽는 표: Network 구성(Port·IP) · FC(Port·Link) · LUN · 노드별 사용률 (2026-12-11)
        $out = []; $cols = []; foreach ($cells as $c) { if (!empty($c['skip'])) continue; $h = $heads[$c['k']] ?? ''; if ($h === '') { $out[(string)$c['k']] = ''; continue; } $cols[] = $h; $out[(string)$c['k']] = '{{row.c' . count($cols) . '}}'; }
        return ['logtbl', $out, $cols];
    }
    if (!$kind) return null;
    $out = [];
    foreach ($cells as $c) {
        if (!empty($c['skip'])) continue; $h = $heads[$c['k']] ?? ''; $smp = (string)($sample[$c['k']] ?? ''); $t = '';
        if ($kind === 'findings') $t = preg_match('/조치|action|권고|recommend/iu', $h) ? '{{row.action}}' : (preg_match('/등급|수준|severity/iu', $h) ? '{{row.severity}}' : (preg_match('/장비|system|host/iu', $h) ? '{{row.eq}}' : (preg_match('/구분|분류|category/iu', $h) ? '{{row.category}}' : (preg_match('/문제점|issue|이상|장애|내용|현상/iu', $h) ? '{{row.title}}' : ''))));
        elseif ($kind === 'history') $t = preg_match('/일자|날짜|점검일|작업일|^date$/iu', $h) ? '{{row.date}}' : (preg_match('/작업\s*자|점검\s*자|엔지니어|담당|engineer/iu', $h) ? '{{row.engineer}}' : (preg_match('/내용|내역|작업\s*명|description/iu', $h) ? '{{row.work}}' : (preg_match('/구분|종류/u', $h) ? '{{row.kind}}' : (preg_match('/결과|판정/u', $h) ? '{{row.result}}' : (preg_match('/^(no\.?|번호|순번)$/iu', $h) ? '{{row.seq}}' : (preg_match('/제품|대상|장비/u', $h) ? '{{row.target}}' : ''))))));
        elseif ($kind === 'eq') { $lk = ff_label($h); $t = ['model' => '{{eq.model}}', 'serial' => '{{eq.serial}}', 'os' => '{{eq.os}}', 'disk' => '{{eq.disk}}', 'host' => '{{eq.name}}', 'site' => '{{eq.location}}'][$lk] ?? '';
            $qty = count(array_filter($heads, function ($x) { return (bool)preg_match('/^(qty|수량|개수)$/iu', ff_norm($x)); })) > 0; // 'Disk Type' 옆에 'Qty' 칸이 따로 있는 표: 종류와 개수를 나눠 적음
            if ($qty && $lk === 'disk') $t = '{{eq.disk_type}}'; if ($qty && preg_match('/^(qty|수량|개수)$/iu', ff_norm($h))) $t = '{{eq.disk_qty}}';
            if ($t === '' && $lk !== 'x' && !preg_match('/^(qty|수량)$/iu', ff_norm($h))) foreach (FB_EQ_COL as $re => $ph) if (preg_match($re, ff_norm($h))) { $t = $ph; break; } }
        else {
            $u = preg_match('/GB/i', $h) ? '_gb' : (preg_match('/TB/i', $h) ? '_tb' : ''); if ($u !== '' && $smp !== '' && !preg_match('/[GT]B/i', $smp)) $u .= 'n'; if ($u === '_gbn' && preg_match('/^\d+$/', $smp)) $u = '_gbi'; if ($u === '_gb' && preg_match('/^\d+GB$/i', $smp)) $u = '_gbc'; // 견본이 9791 · 1249GB 꼴이면 그 꼴대로 // 머리줄에 단위가 있으면 그 단위로 (견본 값에 단위 글자가 없으면 숫자만), 없으면 크기에 맞는 단위
            if (preg_match('/^(no\.?|번호|순번|#)$/iu', $h)) $t = '{{row.seq}}';
            elseif (preg_match('/inode/iu', $h)) $t = '{{row.inode}}';
            elseif (preg_match('/snap|스냅/iu', $h)) $t = $kind === 'vol' ? '{{row.snap}}' : ''; // 볼륨 스냅샷 용량 = df 의 .snapshot 줄 사용/전체 GB (2026-12-17)
            elseif ($kind === 'vol' && preg_match('/^(용도|protocol|프로토콜|access\s*type|서비스)$/iu', $h)) $t = '{{row.use}}'; // SAN(LUN 있음)·NAS(junction 있음) (2026-12-17)
            elseif (preg_match('/%|률|percent|^cap/iu', $h)) $t = '{{row.pct}}';
            elseif (preg_match('/node|노드|svm|vserver|컨트롤러/iu', $h)) $t = '{{row.node}}';
            elseif (preg_match('/aggr|애그리/iu', $h)) $t = $kind === 'vol' ? '{{row.aggr}}' : '{{row.name}}';
            elseif (preg_match('/volume|볼륨|^vol$|name|이름|명$/iu', $h)) $t = '{{row.name}}';
            elseif (preg_match('/avail|free|가용|여유|남은/iu', $h)) $t = '{{row.avail' . $u . '}}';
            elseif (preg_match('/used|사용/iu', $h)) $t = '{{row.used' . $u . '}}';
            elseif (preg_match('/total|size|전체|용량|크기/iu', $h)) $t = '{{row.total' . $u . '}}';
            elseif (preg_match('/state|status|상태/iu', $h)) $t = '{{row.state}}';
            elseif (preg_match('/remark|비고|판정/iu', $h) && preg_match('/check|monitor|normal/i', $smp)) $t = '{{row.remark}}';
        }
        $out[(string)$c['k']] = $t; // 로그에 없는 칸(Protocol 등)은 빈칸
    }
    return [$kind, $out];
}
function ff_guess($blocks, $cust = '', $type = '') {
    $cells = []; $rows = []; $cnt = []; $nb = count($blocks); $seenK = [];
    // 작업계획서·완료 보고서 양식: 표의 내용(계획한 볼륨·절차)은 양식에 적힌 대로 두고 고객·일자·담당 같은 칸만 채움
    $plan = $type === 'workplan'; if (!$plan && !in_array($type, ['regular', 'special'], true)) foreach (array_slice($blocks, 0, 40) as $b) { $t = $b['kind'] === 'p' ? $b['text'] : implode(' ', array_map(function ($r) { return implode(' ', array_column($r['cells'], 'text')); }, array_slice($b['rows'], 0, 3))); if (preg_match('/계획서|완료\s*보고서|work\s*plan/iu', $t)) { $plan = true; break; } }
    $blk = function () use (&$cnt) { return max(1, max(array_merge([0], array_values($cnt)))); }; // 지금 몇 번째 장비 칸인지
    $tpl = function ($k, $old, $sig, $lab = '') use (&$cnt, $blk, $plan) {
        $n = function () use (&$cnt, $k) { $cnt[$k] = ($cnt[$k] ?? 0) + 1; return $cnt[$k]; };
        switch ($k) {
            case 'report_no': return '{{report_no}}'; case 'company': return '{{company_name}}'; case 'customer': return '{{customer_name}}'; case 'date': return ff_date_tpl($old, preg_match('/작성|보고/u', $lab) ? 'report_made_date' : 'inspection_date');
            case 'site': return '{{customer_site}}'; case 'address': return '{{customer_address}}'; case 'contact': return '{{contact_name}}';
            case 'engineer': return '{{engineer_name}} {{engineer_title}}' . (preg_match('/\(\s*(서명|인)\s*\)/u', $old, $m) ? ' ' . $m[0] : '');
            case 'tel': return $sig ? '{{engineer_phone}}' : '{{contact_phone}}'; case 'email': return $sig ? '{{engineer_email}}' : '{{contact_email}}';
            case 'model': return '{{eq' . $n() . '_model}}'; case 'serial': return '{{eq' . $n() . '_serial}}'; case 'os': return '{{eq' . $n() . '_os}}'; case 'disk': return '{{eq' . $n() . '_disk}}'; case 'host': return '{{eq' . $n() . '_name}}';
            case 'opinion': return $plan ? null : '{{diagnosis}}'; case 'comment': return $plan ? null : '{{final_comment}}'; case 'overall': return $plan ? null : '{{overall_status}}';
            case 'st_volt': case 'st_temp': case 'st_psu': case 'st_fan': case 'st_batt': case 'st_net': case 'st_ha': case 'st_log': case 'st_disk': return $plan ? null : '{{eq' . $blk() . '_st.' . substr($k, 3) . '}}';
            case 'purpose': return $plan ? '{{plan_purpose}}' : null; case 'plan_title': return $plan ? '{{plan_title}}' : null;
        }
        if (strpos($k, 'lv.') === 0) return $plan ? null : '{{eq' . $blk() . '_' . $k . '}}'; // 로그 값 칸 (CPU·Memory·사용률·지연 등, 2026-12-11)
        return null;
    };
    $box = function ($vk, $text) use ($blk) { $n = $blk(); return preg_replace_callback(FF_BOX, function ($m) use ($vk, $n) { $c = preg_match('/비정상|불량|있음/u', $m[1]) ? 'bad' : (preg_match('/N\/A|해당/u', $m[1]) ? 'na' : 'ok'); return '{{eq' . $n . '_chk.' . $vk . '.' . $c . '}}' . mb_substr($m[0], 1); }, $text); };
    foreach ($blocks as $bi => $b) {
        if ($b['kind'] === 'tbl') {
            $R = $b['rows']; $used = []; $nr = count($R);
            // 1) 목록 표: 머리줄 아래 견본 줄들을 로그 값 줄로 바꿈
            for ($ri = 0; $ri < $nr && !$plan; $ri++) {
                $deep = !$b['grid'] && $ri > 1; if (isset($used[$ri]) || $ri + 1 >= $nr) continue;
                $hk = array_column(array_filter($R[$ri]['cells'], function ($c) { return empty($c['skip']) && $c['text'] !== ''; }), 'k'); if (count($hk) < 2) continue;
                if ($b['grid'] && $R[$ri + 1]['r'] !== $R[$ri]['r'] + 1) continue;
                $numy = function ($row) { $f = array_filter($row['cells'], function ($c) { return $c['text'] !== '' && empty($c['skip']); }); return $f && 2 * count(array_filter($f, function ($c) { return (bool)preg_match('/\d/', $c['text']); })) >= count($f); }; // 칸의 절반 이상에 숫자가 있으면 머리줄이 아니라 값 줄 (aggr1 | 52.3 TB …)
                if ($numy($R[$ri])) continue;
                $smp = array_column($R[$ri + 1]['cells'], 'text', 'k'); $L = ff_list_kind($R[$ri]['cells'], $smp); if (!$L) continue;
                if ($deep && ($L[0] !== 'logtbl' || !in_array(lv_table_kind('', $L[2]), ['net', 'fc', 'netfc', 'lun'], true))) continue; // 표 가운데의 머리줄은 로그에서 읽는 표(Network 구성·FC 등)만 (2026-12-11 ② 한 쪽짜리 스캔 양식)
                $filled = function ($row) use ($hk) { return array_filter($row['cells'], function ($c) { return $c['text'] !== '' && empty($c['skip']); }); };
                $blank = !$filled($R[$ri + 1]); $end = $ri + 1;
                for ($j = $ri + 2; $j < $nr; $j++) {
                    if ($b['grid'] && $R[$j]['r'] !== $R[$j - 1]['r'] + 1) break;
                    $f = $filled($R[$j]); $first = $f ? ff_norm(reset($f)['text']) : '';
                    if (preg_match('/^(합계|총계|소계|계|total|sum)$/iu', $first)) break;
                    if ($b['grid']) { if ($blank ? (bool)$f : (count($f) < 2 || array_diff(array_column($f, 'k'), $hk) || (!$numy($R[$j]) && ff_list_kind($R[$j]['cells'])))) break; }
                    $end = $j;
                }
                $rule = ['tbl' => $b['id'], 'head' => $R[$ri]['r'], 'row' => $R[$ri + 1]['r'], 'end' => $R[$end]['r'], 'list' => $L[0], 'eq' => $L[0] === 'eq' ? 0 : $blk(), 'max' => 0, 'cells' => $L[1]] + (isset($L[2]) ? ['cols' => $L[2], 'x' => $b['title'] ?? ''] : []);
                if ($L[0] === 'vol') for ($k = $bi - 1; $k >= max(0, $bi - 2); $k--) if ($blocks[$k]['kind'] === 'p' && preg_match('/(주요|상위|top)\D{0,8}(\d+)/iu', $blocks[$k]['text'], $m)) { $rule['max'] = (int)$m[2]; break; }
                $rows[] = $rule; for ($j = $ri; $j <= $end; $j++) $used[$j] = 1; $ri = $end;
            }
            // 장비마다 ☐ 한 칸씩인 점검표 (머리줄에 1 2 3 …): 정상 ☑ / 비정상 ☒ / 고르지 않았으면 ☐
            if (!$b['grid'] && $nr > 1 && !$plan) { $numc = []; foreach ($R[0]['cells'] as $c) if (preg_match('/^\d{1,2}$/', $c['text'])) $numc[(string)$c['k']] = (int)$c['text'];
                if (count($numc) >= 2) foreach ($R as $ri => $row) { if ($ri === 0) continue; $vk = null; foreach ($row['cells'] as $c) { if (isset($numc[(string)$c['k']])) break; if ($c['text'] !== '' && ($x = ff_vis_key($c['text']))) $vk = $x; }
                    if ($vk) foreach ($row['cells'] as $c) if (isset($numc[(string)$c['k']]) && preg_match('/^[□☐■☑☒▣]$/u', $c['text'])) $cells[$c['id']] = '{{eq' . $numc[(string)$c['k']] . '_box.' . $vk . '}}'; } }
            // 2) 이름표 옆 칸, 육안 점검 □
            $sigAll = false; if (!$b['grid']) foreach ($R as $row) foreach ($row['cells'] as $c) if (in_array(ff_label($c['text']), ['engineer', 'company'], true)) $sigAll = true;
            foreach ($R as $ri => $row) {
                if (isset($used[$ri])) continue; $C = array_values(array_filter($row['cells'], function ($c) { return empty($c['skip']); })); $nc = count($C);
                $sig = $sigAll; if ($b['grid']) foreach ([$ri - 1, $ri, $ri + 1] as $q) foreach ($R[$q]['cells'] ?? [] as $c) if (in_array(ff_label($c['text']), ['engineer', 'company'], true)) $sig = true;
                for ($i = 0; $i < $nc; $i++) {
                    $t = $C[$i]['text']; if ($t === '') continue;
                    if (!$plan && $i + 1 < $nc && preg_match(FF_BOX, $C[$i + 1]['text']) && ($vk = ff_vis_key($t))) { for ($j = $i + 1; $j < $nc && preg_match(FF_BOX, $C[$j]['text']); $j++) $cells[$C[$j]['id']] = $box($vk, $C[$j]['text']); $i = $j - 1; continue; }
                    $k = ff_label($t) ?: (($lk = lv_key($t)) ? 'lv.' . $lk : null);
                    if (!$k) { // 한 칸 안에 '이름: 값'
                        if (!isset($cells[$C[$i]['id']]) && empty($C[$i]['f']) && preg_match('/^(\s*)([^:：\n(]{1,12}?)(\s*[:：]\s*)(\S.*)$/us', $t, $m) && strpos($t, "\n") === false && ($k2 = ff_label($m[2]) ?: (($lk = lv_key($m[2])) ? 'lv.' . $lk : null)) && !in_array($k2, ['opinion', 'comment', 'tel', 'email'], true) && ($v = $tpl($k2, $m[4], false, $m[2])) !== null) $cells[$C[$i]['id']] = $m[1] . $m[2] . $m[3] . $v;
                        continue;
                    }
                    $below = null; if (!$b['grid'] || ($R[$ri + 1]['r'] ?? -1) === $row['r'] + 1) foreach ($R[$ri + 1]['cells'] ?? [] as $c) if ((string)$c['k'] === (string)$C[$i]['k']) $below = $c;
                    if ($below && empty($below['skip']) && $below['text'] !== '' && !ff_label($below['text']) && !lv_key($below['text']) && !in_array($k, ['opinion', 'comment'], true)) continue; // 아래로 값이 이어지면 이름표가 아니라 열 머리
                    $nx = null;
                    if ($b['grid']) { foreach ($C as $c) if ($c['ci'] === $C[$i]['ci'] + $C[$i]['span']) $nx = $c; }
                    elseif ($i + 1 < $nc) $nx = $C[$i + 1];
                    elseif (in_array($k, ['opinion', 'comment'], true) && isset($R[$ri + 1]) && !isset($used[$ri + 1])) { $n2 = array_values(array_filter($R[$ri + 1]['cells'], function ($c) { return empty($c['skip']); })); if (count($n2) === 1) $nx = $n2[0]; }
                    if (!$nx || !empty($nx['f']) || isset($cells[$nx['id']]) || ff_label($nx['text']) || lv_key($nx['text']) || preg_match(FF_BOX, $nx['text'])) continue;
                    if (preg_match('/^(비\s*고|remarks?|note|qty|수량|내용|항목|구분|결과|상태|확인|no\.?|번호)$/iu', ff_norm($nx['text']))) continue;       // 옆 칸도 열 머리
                    if ($k === 'date' && $nx['text'] !== '' && !preg_match('/\d|\{/', $nx['text'])) continue;                                   // 날짜 칸에 숫자가 없으면 값 칸이 아님
                    if ($k === 'contact' && isset($seenK["$bi.contact"])) $k = 'tel'; $seenK["$bi.$k"] = 1;                                     // 같은 표의 두 번째 담당자 칸은 연락처
                    if (($v = $tpl($k, $nx['text'], $k === 'tel' && isset($seenK["$bi.contact"]) ? false : $sig, $t)) !== null) { $cells[$nx['id']] = $v; if (!$b['grid']) $i++; }
                }
            }
            continue;
        }
        // 단락
        $t = $b['text']; if (trim($t) === '' || isset($cells[$b['id']])) continue;
        if (preg_match('/^(.*?)\(\s*S\/N\s*[:：]\s*[^)]*\)(.*)$/us', $t, $m) && strpos($t, "\n") === false) { // 장비 제목 줄: NetApp FAS2240 (S/N: …)
            $cnt['serial'] = ($cnt['serial'] ?? 0) + 1; $n = $cnt['serial']; $cnt['model'] = max($cnt['model'] ?? 0, $n);
            $cells[$b['id']] = (preg_match('/^\s*([A-Za-z]+\s+)?[A-Z]{1,4}[ -]?[A-Z]?\d{2,5}\w*\s*$/', $m[1]) ? '{{eq' . $n . '_vendor}} {{eq' . $n . '_model}} ' : $m[1]) . '(S/N: {{eq' . $n . '_serial}})' . $m[2]; continue;
        }
        if (preg_match('/^(Normal|Warning|Critical)$/', trim($t)) && max(array_merge([0], array_values($cnt))) >= 1) { $cells[$b['id']] = '{{eq' . $blk() . '_status_en}}'; continue; } // 장비 제목 옆 판정 딱지
        if (preg_match('/^(\s*)([^:：\n(|]{1,12}?)(\s*[:：]\s*)([^|\n]*\S)$/us', $t, $m) && ($k = ff_label($m[2])) && !in_array($k, ['opinion', 'comment', 'tel', 'email'], true)) { if (($v = $tpl($k, $m[4], false, $m[2])) !== null) $cells[$b['id']] = $m[1] . $m[2] . $m[3] . $v; continue; }
        $k = ff_label($t); $nx = $blocks[$bi + 1] ?? null;
        if ($k === 'company' && $nx && $nx['kind'] === 'p' && $nx['loc'] === $b['loc'] && trim($nx['text']) !== '' && mb_strlen($nx['text']) <= 40 && !ff_label($nx['text'])) $cells[$nx['id']] = '{{company_name}}';
        if (!$plan && ($k === 'opinion' || $k === 'comment')) { // 제목 아래 글 상자(같은 상자의 단락들)를 진단 의견으로
            $first = null; $grp = null;
            for ($j = $bi + 1; $j < $nb && $j <= $bi + 40; $j++) {
                $x = $blocks[$j]; if ($x['kind'] !== 'p' || $x['loc'] !== $b['loc']) break;
                if ($first === null) { if (trim($x['text']) === '') continue; if (ff_label($x['text'])) break; $first = $j; $grp = $x['grp']; $cells[$x['id']] = $k === 'opinion' ? '{{diagnosis}}' : '{{final_comment}}'; continue; }
                if (ff_label($x['text']) || ($grp === 0 && trim($x['text']) === '')) break;
                if ($x['grp'] !== $grp && !preg_match('/^\s*([-·•*※▶▷○●■□◆]|\d+[.)])/u', $x['text'])) break; // 다른 글 상자는 글머리표로 이어지는 줄만
                $cells[$x['id']] = false;
            }
        }
    }
    // 고객사 이름이 그대로 적힌 곳
    if (mb_strlen(trim($cust)) >= 2) {
        $rep = function ($id, $t) use (&$cells, $cust) { if (!isset($cells[$id]) && mb_strpos($t, $cust) !== false && strpos($t, '{{') === false) $cells[$id] = str_replace($cust, '{{customer_name}}', $t); };
        foreach ($blocks as $b) { if ($b['kind'] === 'p') $rep($b['id'], $b['text']); else foreach ($b['rows'] as $row) foreach ($row['cells'] as $c) if (empty($c['skip']) && empty($c['f'])) $rep($c['id'], $c['text']); }
    }
    // 양식에 엔지니어 최종 Comment 칸이 따로 없으면 진단 의견 아래에 이어 붙임 (필수 항목)
    $all = json_encode($cells, JSON_UNESCAPED_UNICODE); if (strpos($all, '{{final_comment}}') === false) foreach ($cells as $id => $v) if ($v === '{{diagnosis}}') { $cells[$id] = "{{diagnosis}}\n{{final_comment}}"; break; }
    // 장비 칸이 한 벌뿐이면 표·육안 점검은 장비를 가리지 않음 (PPT 는 채울 때 장비마다 그 장을 복사)
    unset($cnt['x']); if (max(array_merge([0], array_values($cnt))) <= 1) { foreach ($cells as $id => $v) if (is_string($v)) $cells[$id] = str_replace('{{eq1_chk.', '{{chk.', $v); foreach ($rows as $i => $r) $rows[$i]['eq'] = 0; }
    return ['v' => 1, 'cells' => $cells, 'rows' => $rows, 'inputs' => []];
}
/* 저장 전 정리 */
function ff_clean($map) {
    $o = ['v' => 1, 'cells' => [], 'rows' => [], 'inputs' => []]; $idre = '/^([sg]\d+\.(p\d+|t\d+\.r\d+\.c\d+)|[dhf]\d*\.(p\d+|t\d+\.r\d+\.c\d+)|x\d+\.[A-Z]{1,3}\d+)$/';
    foreach (array_slice((array)($map['cells'] ?? []), 0, 3000, true) as $id => $v) if (preg_match($idre, (string)$id)) $o['cells'][(string)$id] = $v === false ? false : mb_substr(str_replace("\r", '', is_scalar($v) ? (string)$v : ''), 0, 4000);
    foreach (array_slice((array)($map['rows'] ?? []), 0, 60) as $r) {
        if (!is_array($r) || !isset(FF_LISTS[$r['list'] ?? '']) || !preg_match('/^([sg]\d+\.t\d+|[dhf]\d*\.t\d+|x\d+)$/', (string)($r['tbl'] ?? ''))) continue;
        $row = (int)($r['row'] ?? -1); $end = max($row, (int)($r['end'] ?? $row)); if ($row < 0 || $end - $row > 2000) continue; $c = [];
        foreach (array_slice((array)($r['cells'] ?? []), 0, 60, true) as $k => $v) if (preg_match('/^(\d{1,3}|[A-Z]{1,3})$/', (string)$k)) $c[(string)$k] = mb_substr(is_scalar($v) ? (string)$v : '', 0, 500);
        $o['rows'][] = ['tbl' => (string)$r['tbl'], 'head' => (int)($r['head'] ?? max(0, $row - 1)), 'row' => $row, 'end' => $end, 'list' => $r['list'], 'eq' => max(0, min(20, (int)($r['eq'] ?? 0))), 'max' => max(0, min(500, (int)($r['max'] ?? 0))), 'cells' => $c] + (($r['list'] ?? '') === 'extra' ? ['x' => mb_substr(is_scalar($r['x'] ?? null) ? (string)$r['x'] : '', 0, 120)] : [])
            + (($r['list'] ?? '') === 'logtbl' ? ['cols' => array_map(function ($x) { return mb_substr(is_scalar($x) ? (string)$x : '', 0, 60); }, array_slice(array_values((array)($r['cols'] ?? [])), 0, 30)), 'x' => mb_substr(is_scalar($r['x'] ?? null) ? (string)$r['x'] : '', 0, 120)] : []);
    }
    foreach (array_slice((array)($map['inputs'] ?? []), 0, 40, true) as $k => $l) if (preg_match('/^[a-z][a-z0-9_]{0,29}$/', (string)$k)) $o['inputs'][(string)$k] = mb_substr(trim(is_scalar($l) ? (string)$l : ''), 0, 60) ?: (string)$k;
    if (isset($map['lf']) && is_array($map['lf']) && function_exists('lf_clean')) $o['lf'] = lf_clean($map['lf']); // 배치 양식(PDF)의 쪽 묶음·견본 값
    if (isset($map['up']) && is_numeric($map['up'])) $o['up'] = (int)$map['up']; // 예전 표 올리기를 했다는 표시 (ff_map_up)
    return $o;
}
function ff_blocks_n($map) { $n = 0; if (preg_match_all('/\{\{\s*eq(\d+)_/', json_encode($map, JSON_UNESCAPED_UNICODE), $m)) $n = max(array_map('intval', $m[1])); foreach ($map['rows'] ?? [] as $r) $n = max($n, (int)$r['eq']); return $n; }

/* ───────── 값 ───────── */
function ff_chk($eqs, $pfx = '') {
    $o = [];
    foreach (VISUAL_ITEMS as [$k]) {
        $vals = array_map(function ($e) use ($k) { return (string)($e['visual'][$k] ?? ''); }, $eqs);
        $res = in_array('비정상', $vals, true) ? '비정상' : (!$vals || in_array('', $vals, true) ? '' : (in_array('정상', $vals, true) ? '정상' : 'N/A')); // 하나라도 안 골랐으면 표시하지 않음
        foreach (['ok' => '정상', 'bad' => '비정상', 'na' => 'N/A'] as $c => $w) $o["{$pfx}chk.$k.$c"] = $res === $w ? '■' : '□';
        $o["{$pfx}vis.$k"] = $res; $o["{$pfx}box.$k"] = $res === '정상' ? '☑' : ($res === '비정상' ? '☒' : '☐');
    }
    return $o;
}
/* 점검 사항 칸의 값: [육안 점검 항목, 로그 판정 영역, 정상일 때 글] */
const FF_STATE = ['volt' => ['', 'hw', '정상'], 'temp' => ['', 'hw', '정상'], 'psu' => ['psu', 'hw', '정상'], 'fan' => ['fan', 'hw', '정상'], 'batt' => ['battery', 'hw', '정상'], 'net' => ['cable', 'net', '정상'], 'ha' => ['', 'ha', '정상'], 'log' => ['syslog', 'log', '특이사항 없음'], 'disk' => ['hdd', 'disk', '정상']];
function ff_state($e, $vi, $dom, $ok) {
    $c = $vi !== '' ? (string)($e['visual'][$vi] ?? '') : ''; if ($c === '정상') return $ok; if ($c === '비정상') return '비정상'; if ($c === 'N/A') return 'N/A';
    foreach ((array)($e['analysis']['health']['domains'] ?? []) as $d) if (($d['key'] ?? '') === $dom) return ['normal' => $ok, 'warning' => '주의', 'critical' => '위험'][$d['status'] ?? ''] ?? '';
    return ''; // 고르지도 않았고 로그에도 없으면 빈칸
}
function ff_values($ctx, $spec = null) {
    $v = fb_values($ctx, $spec); $r = $ctx['report']; $v['plan_title'] = (string)($ctx['plan_title'] ?? '');
    foreach (['inspection_date' => (string)($r['date'] ?? ''), 'report_made_date' => (string)($r['made'] ?? ''), 'today' => today()] as $k => $d) {
        $t = preg_match('/^\d{4}-\d{2}-\d{2}/', $d) ? strtotime(substr($d, 0, 10)) : false;
        $v[$k . '_kr'] = $t ? date('Y년 m월 d일', $t) : ''; $v[$k . '_dot'] = $t ? date('Y.m.d', $t) : ''; $v[$k . '_slash'] = $t ? date('Y/m/d', $t) : '';
    }
    foreach ($ctx['equipments'] as $e) {
        $p = "eq{$e['seq']}_"; $v[$p . 'vendor'] = (string)($e['vendor'] ?? ''); $v[$p . 'ha'] = (string)($e['ha_type'] ?? ''); $v[$p . 'location'] = (string)($e['location'] ?? '');
        $v[$p . 'hostname'] = (string)(((array)($e['parsed']['system'] ?? []))['hostname'] ?? '') ?: (string)$e['name'];
        $v[$p . 'status_en'] = eq_status_text($e); // Normal · Warning · Critical, 로그로 판정하지 못했으면 '확인 못 함'
        $v += ff_chk([$e], $p);
        foreach (FF_STATE as $sk => [$vi, $dom, $ok]) $v[$p . 'st.' . $sk] = ff_state($e, $vi, $dom, $ok);
        foreach (lv_eq($e) as $lk => $lx) $v[$p . 'lv.' . $lk] = $lx; // 로그 값 (없으면 빈칸)
    }
    $v += ff_chk($ctx['equipments']);
    if (!empty($ctx['blank'])) foreach ($v as $k => $x) if (is_string($x)) $v[$k] = ''; // 빈 양식 미리보기: 값 칸은 모두 빈칸
    return $v;
}
function ff_size($k, $gb) {
    if ($gb === null || $gb === '' || !is_numeric($gb)) return [$k => '', "{$k}_gb" => '', "{$k}_gbn" => '', "{$k}_gbi" => '', "{$k}_gbc" => '', "{$k}_tb" => '', "{$k}_tbn" => ''];
    $g = (float)$gb; return [$k => human_gb($g), "{$k}_gb" => number_format($g, 0) . ' GB', "{$k}_gbn" => number_format($g, 0), "{$k}_gbi" => (string)round($g), "{$k}_gbc" => round($g) . 'GB', "{$k}_tb" => number_format($g / 1024, 2) . ' TB', "{$k}_tbn" => number_format($g / 1024, 2)];
}
/* 목록 표에 넣을 줄들 (값은 로그에서 읽은 것만) */
function ff_list_rows($rule, $ctx, $scope = 0) {
    $eqs = $ctx['equipments']; $n = (int)($rule['eq'] ?? 0) ?: $scope;
    if ($n > 0) $eqs = array_values(array_filter($eqs, function ($e) use ($n) { return (int)$e['seq'] === $n; }));
    $rows = []; $kind = $rule['list'];
    if ($kind === 'eq') foreach ($eqs as $e) { $L = (array)($e['parsed']['disk_layout'] ?? []); // 디스크 종류·개수는 로그의 RAID 구성표에 있을 때만
        $rows[] = fb_eq_values($e, null, $ctx) + ['eq.disk_type' => implode(' / ', (array)($L['types'] ?? [])), 'eq.disk_qty' => !empty($L['total']) ? (string)$L['total'] : '']; }
    elseif ($kind === 'aggr' || $kind === 'vol') {
        foreach ($eqs as $e) foreach ((array)($e['parsed'][$kind === 'aggr' ? 'aggregates' : 'volumes'] ?? []) as $a) {
            $tot = $a['total_gb'] ?? null; $used = $a['used_gb'] ?? null; $av = $a['avail_gb'] ?? (is_numeric($tot) && is_numeric($used) ? $tot - $used : null); $pct = $a['pct'] ?? null;
            $vx = $kind === 'vol' ? lv_vol_extra((array)$e['parsed'], (string)($a['node'] ?? ''), (string)($a['name'] ?? '')) : ['snap' => '', 'use' => '']; // 스냅샷 용량·용도 (로그에 있을 때만, 2026-12-17)
            $rows[] = ['row.node' => (string)($a['node'] ?? ''), 'row.name' => (string)($a['name'] ?? ''), 'row.aggr' => (string)($a['aggr'] ?? ''), 'row.state' => (string)($a['state'] ?? ''), 'row.eq' => (string)$e['name'], 'row.snap' => (string)$vx['snap'], 'row.use' => (string)$vx['use'],
                'row.pct' => is_numeric($pct) ? $pct . '%' : '', 'row.inode' => isset($a['inode_pct']) && is_numeric($a['inode_pct']) ? $a['inode_pct'] . '%' : '', 'row.remark' => is_numeric($pct) ? vol_remark($pct) : '', '_pct' => is_numeric($pct) ? (float)$pct : -1]
                + ff_size('row.total', $tot) + ff_size('row.used', $used) + ff_size('row.avail', $av);
        }
        $max = (int)($rule['max'] ?? 0);
        if ($max > 0 && count($rows) > $max) { usort($rows, function ($a, $b) { return $b['_pct'] <=> $a['_pct']; }); $rows = array_slice($rows, 0, $max); } // 줄 수 한도가 있으면 사용률 높은 순
    } elseif ($kind === 'findings') {
        foreach ($eqs as $e) foreach ((array)($e['analysis']['findings'] ?? []) as $f) $rows[] = ['row.title' => (string)($f['title'] ?? ''), 'row.detail' => (string)($f['detail'] ?? ''), 'row.action' => (string)($f['recommendation'] ?? ''),
            'row.severity' => (string)($f['severity'] ?? ''), 'row.category' => (string)($f['category'] ?? ''), 'row.eq' => (string)$e['name']];
        if (!$rows) { $ok = $eqs && !array_filter($eqs, function ($e) { return no_finding_row($e)[0] !== 'Normal'; }); // 로그로 판정한 장비만 '특이사항 없음'
            $rows[] = ['row.title' => $ok ? '특이사항 없음' : NA_TEXT, 'row.detail' => '', 'row.action' => $ok ? '특이사항 없음' : '', 'row.severity' => '', 'row.category' => '', 'row.eq' => '']; }
    }
    elseif ($kind === 'logtbl') { foreach ($eqs as $e) foreach (lv_rows($e, (string)($rule['x'] ?? ''), (array)($rule['cols'] ?? [])) as $r) { $it = []; foreach ($r as $ci => $cv) $it['row.c' . ($ci + 1)] = $cv; $rows[] = $it; } } // 로그 줄 (없으면 빈 줄)
    elseif ($kind === 'history') { // 점검 이력 대장의 줄(지난 점검) + 이번 점검
        foreach ((array)(($ctx['history'] ?? [])['raw'] ?? []) as $h) $rows[] = ['row.date' => (string)$h['date'], 'row.engineer' => (string)$h['engineer'], 'row.kind' => (string)$h['kind'], 'row.target' => (string)$h['target'], 'row.result' => (string)$h['result_label'],
            'row.work' => (string)$h['note'] !== '' ? (string)$h['note'] : ((string)$h['kind'] !== '' ? fb_history_what($h['date'], $h['kind']) : (string)$h['summary'])];
    } elseif ($kind === 'extra') { // 보고서 화면의 [작성 시 입력] 표에 적은 줄
        $spec = (array)($ctx['form_spec'] ?? []); $X = (array)($ctx['form_extra'] ?? []);
        foreach ((array)($spec['sections'] ?? []) as $si => $sec) { if (($sec['type'] ?? '') !== 'table' || (string)($sec['title'] ?? '') !== (string)($rule['x'] ?? '')) continue;
            foreach (($n > 0 ? $eqs : []) ?: [null] as $e) foreach (fb_extra_rows($X, $e && $n > 0 ? "$si@{$e['id']}" : (string)$si, $sec) as $r) { $it = []; foreach (array_values($r) as $ci => $cv) $it['row.c' . ($ci + 1)] = (string)$cv; $rows[] = $it; }
            break; }
    }
    foreach ($rows as $i => $r) { $rows[$i]['row.seq'] = (string)($i + 1); unset($rows[$i]['_pct']); }
    return $rows;
}

/* ───────── 채우기 ───────── */
function ff_xml_ok($xml) { if (!function_exists('xml_parser_create')) return true; $p = xml_parser_create('UTF-8'); $ok = xml_parse($p, $xml, true) === 1; xml_parser_free($p); return $ok; }
function ff_tpl($map, $id, $text) { if (array_key_exists($id, $map['cells'])) return $map['cells'][$id]; return strpos($text, '{{') !== false ? $text : null; } // 양식에 직접 적은 {{값}} 도 채움
/* PPT·워드의 한 부분 */
function ff_fill_xml($xml, $ns, $pfx, $map, $vals, $ctx, $scope, &$more = null) {
    $st = ['p' => 0, 't' => 0, 'give' => [], 'op' => null, 'opk' => []]; $rules = []; foreach ($map['rows'] as $r) $rules[$r['tbl']] = $r; $orig = $xml;
    $xml = ff_walk($xml, $ns, function ($kind, $frag) use (&$st, $ns, $pfx, $map, $vals, $ctx, $scope, $rules) {
        if ($kind === 'gap') return '';
        if ($kind === 'p') {
            $n = $st['p']++; $text = ff_text($frag, $ns); $t = ff_tpl($map, "$pfx.p$n", $text); if ($t === null) return $frag;
            if ($t === false) { if (isset($st['opk'][$n])) return '<!--ffop:b-->' . $frag; $g = $st['give'][$n] ?? ''; return $g === '' ? '' : ff_p_set($frag, $ns, $g); } // 지우는 단락이라도 위에서 넘겨받은 줄이 있으면 그 줄을 이 단락 모양으로
            $new = fb_sub($t, $vals); if ($new === $text) return $frag;
            // 여러 줄(진단 의견)이고 바로 아래가 지우는 단락들이면: 줄을 하나씩 그 단락들에 나눠 넣어 각 줄의 자리·모양을 살림
            $lines = explode("\n", str_replace("\r", '', $new)); $chain = []; for ($k = $n + 1; ($map['cells']["$pfx.p$k"] ?? null) === false; $k++) $chain[] = $k;
            if ($ns === 'a' && $st['op'] === null && strpos($t, '{{diagnosis}}') !== false) { $st['op'] = $lines; foreach ($chain as $k) $st['opk'][$k] = 1; return '<!--ffop:a-->' . ff_p_make($frag, $ns, $lines[0]); } // PPT 의 의견 칸: 아래에서 한 상자로 모아 크기에 맞춤
            if (count($lines) > 1 && $chain) { $new = array_shift($lines); foreach ($chain as $i => $k) { if (!$lines) break; $st['give'][$k] = $i === count($chain) - 1 ? implode("\n", $lines) : array_shift($lines); if ($i === count($chain) - 1) $lines = []; } }
            return ff_p_set($frag, $ns, $new);
        }
        $id = "$pfx.t" . $st['t']++; $T = ff_tbl_parse($frag, $ns); $rule = $rules[$id] ?? null; $out = $T['head'];
        foreach ($T['rows'] as $ri => $row) {
            if ($rule && $ri > $rule['row'] && $ri <= $rule['end']) continue; // 견본 줄은 지움
            if ($rule && $ri === $rule['row']) {
                $items = ff_list_rows($rule, $ctx, $scope) ?: [[]];
                foreach ($row['cells'] as $ci => $c) { // 견본 줄마다 글자 모양이 다르면(값에 따라 색을 칠한 양식) 가장 흔한 모양의 칸을 본뜸
                    $sig = []; for ($q = $rule['row']; $q <= min($rule['end'], count($T['rows']) - 1); $q++) if (isset($T['rows'][$q]['cells'][$ci])) $sig[$q] = ff_sig($T['rows'][$q]['cells'][$ci]['frag'], $ns);
                    $cntS = array_count_values($sig); arsort($cntS); $top = (string)key($cntS); if ($sig && $sig[$rule['row']] !== $top && $cntS[$top] > $cntS[$sig[$rule['row']]]) $row['cells'][$ci]['frag'] = $T['rows'][array_search($top, $sig, true)]['cells'][$ci]['frag'];
                }
                foreach ($items as $n => $it) {
                    $r2 = $row; foreach ($r2['cells'] as $ci => $c) if (!$c['skip']) $r2['cells'][$ci]['frag'] = ff_cell_set($c['frag'], $ns, fb_sub((string)($rule['cells'][(string)$ci] ?? ''), $it + $vals));
                    $x = ff_row_join($r2); if ($n > 0) $x = preg_replace('#<a:extLst>(?:(?!</a:extLst>).)*?rowId(?:(?!</a:extLst>).)*?</a:extLst>(?=\s*</a:tr>$)#s', '', $x); // 복사한 줄의 줄 번호표는 뺌
                    $out .= $x;
                }
                $out .= $T['seps'][min($rule['end'], count($T['seps']) - 1)]; continue;
            }
            foreach ($row['cells'] as $ci => $c) {
                if ($c['skip']) continue; $t = ff_tpl($map, "$id.r$ri.c$ci", $c['text']); if ($t === null || $t === false) continue;
                $row['cells'][$ci]['frag'] = ff_cell_set($c['frag'], $ns, fb_sub($t, $vals));
            }
            $out .= ff_row_join($row) . $T['seps'][$ri];
        }
        return $out;
    });
    if ($ns === 'a') $xml = ff_pptx_reflow($orig, $xml);
    if ($ns === 'a' && $st['op'] !== null) { $m2 = []; $xml = ff_pptx_opinion($xml, $st['op'], $m2); if ($m2) $more = $m2; } // 자리를 민 뒤에 의견 상자를 모음
    if ($ns === 'a') $xml = preg_replace_callback('#<p:txBody>.*?</p:txBody>#s', function ($m) { return preg_match('#<a:p[ >/]#', $m[0]) ? $m[0] : str_replace('</p:txBody>', '<a:p><a:endParaRPr lang="ko-KR"/></a:p></p:txBody>', $m[0]); }, $xml); // 글 상자에는 단락이 하나는 있어야 함
    return $xml;
}
/* 칸의 글자 모양 표시 (첫 글자 조각의 속성) */
function ff_sig($cell, $ns) { return preg_match("#<$ns:rPr\\b[^>]*/>|<$ns:rPr\\b[^>]*>.*?</$ns:rPr>#s", $cell, $m) ? preg_replace('/\s(dirty|err|lang|altLang|smtClean)="[^"]*"/', '', $m[0]) : ''; }
/* 슬라이드 맨 바깥 도형들: [시작, 끝, y, cy, 표 줄 높이 합(표가 아니면 null)] */
function ff_pptx_shapes($xml) {
    $o = []; $pos = strpos($xml, '<p:spTree'); if ($pos === false) return $o;
    while (preg_match('#<p:(sp|pic|graphicFrame|cxnSp|grpSp)(?=[ >])#', $xml, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $st = $m[0][1]; $end = ff_close($xml, $st, 'p:' . $m[1][0]); if ($end === null) break; $f = substr($xml, $st, $end - $st); $pos = $end;
        if (!preg_match('#<a:off\b[^>]*\by="(-?\d+)"#', $f, $y, PREG_OFFSET_CAPTURE) || !preg_match('#<a:ext\b[^>]*\bcy="(\d+)"#', $f, $c, PREG_OFFSET_CAPTURE)) { $o[] = null; continue; }
        $h = strpos($f, '<a:tbl>') !== false ? ff_tbl_h($f) : null;
        $o[] = ['y' => (int)$y[1][0], 'ypos' => $st + $y[1][1], 'ylen' => strlen($y[1][0]), 'cy' => (int)$c[1][0], 'cpos' => $st + $c[1][1], 'clen' => strlen($c[1][0]), 'h' => $h];
    }
    return $o;
}
/* 글자 너비 어림 (글자 크기 1 기준): 한글·한자는 1, 그 밖은 0.55 */
function ff_text_w($s) { $w = preg_match_all('/[\x{1100}-\x{11FF}\x{2E80}-\x{9FFF}\x{AC00}-\x{D7A3}\x{FF00}-\x{FFEF}]/u', (string)$s); return $w + (mb_strlen((string)$s) - $w) * 0.55; }
/* 너비 $wPt(pt) 칸에 글자 크기 $sz(pt)로 $lines 를 넣을 때의 높이(pt) 어림 */
function ff_text_h($lines, $wPt, $sz) { $n = 0; foreach ($lines as $ln) $n += max(1, (int)ceil(ff_text_w($ln) * $sz / max(10, $wPt))); return $n * $sz * 1.2; }
/* PPT 표의 높이 어림: 줄 높이 합. 칸의 글이 길어 여러 줄로 넘어가면 그만큼 더함 (글자 크기가 적힌 칸만) */
function ff_tbl_h($f) {
    preg_match_all('#<a:gridCol\b[^>]*\bw="(\d+)"#', $f, $g); $cols = array_map('intval', $g[1]); $sum = 0;
    if (!preg_match_all('#<a:tr\b[^>]*\bh="(\d+)"[^>]*>(.*?)</a:tr>#s', $f, $trs, PREG_SET_ORDER)) return null;
    foreach ($trs as $tr) {
        $h = (int)$tr[1]; $ci = 0; preg_match_all('#<a:tc\b([^>]*)(?:/>|>(.*?)</a:tc>)#s', $tr[2], $tcs, PREG_SET_ORDER);
        foreach ($tcs as $tc) {
            $span = preg_match('#\bgridSpan="(\d+)"#', $tc[1], $m) ? (int)$m[1] : 1; $w = array_sum(array_slice($cols, $ci, $span)); $ci += $span; $body = $tc[2] ?? '';
            if ($w <= 0 || preg_match('#\b(hMerge|vMerge)="1"|\browSpan="#', $tc[1]) || !preg_match('#\bsz="(\d+)"#', $body, $z)) continue;
            preg_match_all('#<a:p\b.*?</a:p>#s', $body, $ps); $lines = array_map(function ($p) { return ff_text($p, 'a'); }, $ps[0]); if (trim(implode('', $lines)) === '') continue;
            $h = max($h, (int)round(ff_text_h($lines, $w / 12700 - 14.4, (int)$z[1] / 100) * 12700) + 91440);
        }
        $sum += $h;
    }
    return $sum;
}
/* PPT 의 의견 칸: 여러 줄 의견을 한 상자에 모으고(양식이 줄마다 다른 글 상자면 그 자리를 합침), 넘치면 글자를 줄이고(70%까지), 그래도 넘치는 줄은 $more 로 돌려줌.
   첫 줄은 양식의 첫 줄 모양(판정 줄), 나머지는 둘째 줄 모양을 물려받음 */
function ff_pptx_opinion($xml, $lines, &$more) {
    $S = []; $pos = 0;
    while (preg_match('#<p:sp(?=[ >])#', $xml, $m, PREG_OFFSET_CAPTURE, $pos)) { $a = $m[0][1]; $e = ff_close($xml, $a, 'p:sp'); if ($e === null) break; $f = substr($xml, $a, $e - $a); $pos = $e; if (strpos($f, '<!--ffop:') !== false) $S[] = [$a, $e, $f]; }
    $strip = function ($x) { return str_replace(['<!--ffop:a-->', '<!--ffop:b-->'], '', $x); };
    $first = null; foreach ($S as $i => $s) if (strpos($s[2], '<!--ffop:a-->') !== false) { $first = $i; break; }
    if ($first === null || !preg_match('#<!--ffop:a-->(<a:p\b.*?</a:p>)#s', $S[$first][2], $pa)) return $strip($xml);
    $pb = preg_match('#<!--ffop:b-->(<a:p\b.*?</a:p>)#s', implode('', array_column($S, 2)), $x) ? $x[1] : $pa[1];
    $geo = function ($f) { return preg_match('#<a:off\b[^>]*\bx="(-?\d+)"[^>]*\by="(-?\d+)"[^>]*/>\s*<a:ext\b[^>]*\bcx="(\d+)"[^>]*\bcy="(\d+)"[^>]*/>#', $f, $g) ? [(int)$g[1], (int)$g[2], (int)$g[3], (int)$g[4], $g[0]] : null; };
    $G = $geo($S[$first][2]); $merge = false; $drop = [];
    foreach ($S as $i => $s) { // 줄마다 따로 있던 글 상자: 자리를 합치고, 글이 비게 되는 상자는 뺌
        if ($i === $first) continue; $rest = preg_replace('#<!--ffop:b--><a:p\b.*?</a:p>#s', '', $s[2]); $g = $geo($s[2]);
        if ($G && $g) { $r = max($G[0] + $G[2], $g[0] + $g[2]); $b = max($G[1] + $G[3], $g[1] + $g[3]); $G[0] = min($G[0], $g[0]); $G[1] = min($G[1], $g[1]); $G[2] = $r - $G[0]; $G[3] = $b - $G[1]; $merge = true; }
        $drop[$i] = trim(ff_text($rest, 'a')) === '' ? '' : $rest;
    }
    $sz = preg_match('#\bsz="(\d+)"#', $pb, $z) ? (int)$z[1] / 100 : (preg_match('#\bsz="(\d+)"#', $pa[1], $z) ? (int)$z[1] / 100 : 12);
    $scale = 1.0; $shown = $lines; $more = [];
    if ($G) {
        $w = $G[2] / 12700 - 14.4; $avail = $G[3] / 12700 - 7.2;
        foreach ([1.0, 0.9, 0.8, 0.7] as $sc) { $scale = $sc; if (ff_text_h($lines, $w, $sz * $sc) <= $avail) break; }
        if (ff_text_h($lines, $w, $sz * $scale) > $avail) { // 70% 로도 넘침: 들어가는 줄까지만 두고 나머지는 이어지는 장으로
            $note = '(의견이 길어 마지막 장에 이어집니다)'; $shown = [];
            foreach ($lines as $i => $ln) { if ($shown && ff_text_h(array_merge($shown, [$ln, $note]), $w, $sz * $scale) > $avail) { $more = array_slice($lines, $i); break; } $shown[] = $ln; }
            if ($more) $shown[] = $note;
        }
    }
    $rest = $more;
    $ps = ''; foreach ($shown as $i => $ln) $ps .= ff_p_make($i === 0 ? $pa[1] : $pb, 'a', $ln);
    $f = preg_replace('#<!--ffop:b--><a:p\b.*?</a:p>#s', '', $S[$first][2]); $f = str_replace($pa[0], $ps, $f);
    if ($G && $merge) $f = str_replace($G[4], '<a:off x="' . $G[0] . '" y="' . $G[1] . '"/><a:ext cx="' . $G[2] . '" cy="' . $G[3] . '"/>', $f);
    $f = ff_body_fit($f, $scale, $merge || count($shown) > 1);
    for ($i = count($S) - 1; $i >= 0; $i--) $xml = substr($xml, 0, $S[$i][0]) . ($i === $first ? $f : $drop[$i]) . substr($xml, $S[$i][1]);
    $more = $rest ? ['lines' => $rest, 'sp' => $strip($f), 'pa' => $pa[1], 'pb' => $pb, 'x' => $G[0], 'cx' => $G[2], 'sz' => $sz] : [];
    return $strip($xml);
}
/* 글 상자 설정: 줄 바꿈 켜고 위부터 채우며, $scale < 1 이면 글자 줄임 비율을 적음 */
function ff_body_fit($sp, $scale, $top) {
    return preg_replace_callback('#<a:bodyPr\b([^>]*?)(/>|>(.*?)</a:bodyPr>)#s', function ($m) use ($scale, $top) {
        $at = preg_replace('#\s(wrap)="[^"]*"#', '', $m[1]) . ' wrap="square"'; if ($top) $at = preg_replace('#\sanchor="[^"]*"#', '', $at) . ' anchor="t"';
        $in = preg_replace('#<a:(spAutoFit|noAutofit|normAutofit)\b[^>]*/>#', '', $m[3] ?? '');
        return '<a:bodyPr' . $at . '>' . $in . ($scale < 1 ? '<a:normAutofit fontScale="' . (int)round($scale * 100000) . '" lnSpcReduction="10000"/>' : '<a:noAutofit/>') . '</a:bodyPr>';
    }, $sp, 1);
}
/* 의견이 넘친 줄을 담는 이어지는 장: 그 장을 복사해 도형을 모두 빼고, 의견 상자만 쪽 전체 크기로 둠 (바탕·머리글은 양식의 것) */
function ff_pptx_more_slides($xml, $more, $H) {
    $a = strpos($xml, '<p:spTree>'); $b = strrpos($xml, '</p:spTree>'); if ($a === false || $b === false || !preg_match('#</p:grpSpPr>|<p:grpSpPr\s*/>#', $xml, $g, PREG_OFFSET_CAPTURE, $a)) return [];
    $head = substr($xml, 0, $g[0][1] + strlen($g[0][0])); $tail = preg_replace('#<p:timing\b.*?</p:timing>#s', '', substr($xml, $b));
    $put = function ($sp, $ps, $y, $cy, $scale, $id) use ($more) {
        $sp = preg_replace('#(<p:txBody>.*?)<a:p\b.*</a:p>(\s*</p:txBody>)#s', '${1}' . str_replace(['\\', '$'], ['\\\\', '\\$'], $ps) . '${2}', $sp, 1);
        $sp = preg_replace('#<a:off\b[^>]*/>\s*<a:ext\b[^>]*/>#', '<a:off x="' . $more['x'] . '" y="' . $y . '"/><a:ext cx="' . $more['cx'] . '" cy="' . $cy . '"/>', $sp, 1);
        $sp = preg_replace('#(<p:cNvPr\b[^>]*\bid=")\d+"#', '${1}' . $id . '"', $sp, 1);
        return ff_body_fit($sp, $scale, true);
    };
    $m = (int)round($H * 0.05); $th = (int)round($more['sz'] * 2.4 * 12700); $y = $m + $th; $cy = $H - $y - $m; $w = $more['cx'] / 12700 - 14.4; $avail = $cy / 12700 - 7.2; $out = []; $lines = $more['lines'];
    while ($lines && count($out) < 20) {
        $scale = 1.0; foreach ([1.0, 0.9, 0.8] as $sc) { $scale = $sc; if (ff_text_h($lines, $w, $more['sz'] * $sc) <= $avail) break; }
        $page = []; while ($lines && (!$page || ff_text_h(array_merge($page, [$lines[0]]), $w, $more['sz'] * $scale) <= $avail)) $page[] = array_shift($lines);
        $ps = ''; foreach ($page as $ln) $ps .= ff_p_make($more['pb'], 'a', $ln);
        $out[] = $head . $put($more['sp'], ff_p_make($more['pa'], 'a', '의견 (앞 장에서 이어짐)'), $m, $th, 1.0, 9001) . $put($more['sp'], $ps, $y, $cy, $scale, 9002) . $tail;
    }
    return $out;
}
/* 표의 줄이 늘었으면 그 아래 도형은 아래로 밀고, 표를 감싼 상자는 늘임 (PPT 는 도형 자리가 고정이라 그대로 두면 겹침).
   줄이 줄었을 때는 당기지 않음: 글이 길어 줄이 두 줄로 넘어가면 실제 높이를 알 수 없어, 빈 자리를 남기는 쪽이 겹치는 것보다 안전 */
function ff_pptx_reflow($before, $after) {
    $A = ff_pptx_shapes($before); $B = ff_pptx_shapes($after); if (!$A || count($A) !== count($B)) return $after;
    $d = []; foreach ($A as $i => $a) if ($a && $B[$i] && $a['h'] !== null && $B[$i]['h'] !== null && $B[$i]['h'] > $a['h']) $d[$i] = $B[$i]['h'] - $a['h'];
    if (!$d) return $after; $edits = [];
    foreach ($A as $j => $s) {
        if (!$s || !$B[$j]) continue; $shift = 0; $grow = $d[$j] ?? 0;
        foreach ($d as $i => $dv) { if ($i === $j) continue; $top = $A[$i]['y']; $bot = $top + ($A[$i]['cy'] > 1.5 * $A[$i]['h'] ? $A[$i]['h'] : max($A[$i]['cy'], $A[$i]['h'])); // 틀 높이가 줄 높이 합보다 훨씬 크면(자동 생성 파일) 줄 높이 합이 실제 아래 끝
            if ($s['y'] >= $bot - 30000) $shift += $dv; elseif ($s['y'] <= $top && $s['y'] + $s['cy'] >= $bot) $grow += $dv; }
        if ($shift) $edits[] = [$B[$j]['ypos'], $B[$j]['ylen'], (string)($s['y'] + $shift)];
        if ($grow && !empty($GLOBALS['ff_slide_h']) && $s['y'] + $s['cy'] + $grow > $GLOBALS['ff_slide_h']) $grow = 0; // 쪽 전체 바탕 같은 상자는 쪽 밖으로 늘이지 않음
        if ($grow) $edits[] = [$B[$j]['cpos'], $B[$j]['clen'], (string)max(0, $s['cy'] + $grow)];
    }
    usort($edits, function ($a, $b) { return $b[0] <=> $a[0]; });
    foreach ($edits as [$p, $l, $v]) $after = substr($after, 0, $p) . $v . substr($after, $p + $l);
    return $after;
}
function ff_fill_sheet($xml, $ss, $pfx, $map, $vals, $ctx) {
    $S = ff_xl_parse($xml, $ss); if (!$S) return $xml;
    foreach ($S['rows'] as $rn => $row) foreach ($row['cells'] as $cn => $c) if ($c['kind'] === 's' && strpos($c['text'], '{{') !== false && !array_key_exists("$pfx." . ff_col_s($cn) . $rn, $map['cells'])) $S['rows'][$rn]['cells'][$cn] = ff_xl_cell_set($c, fb_sub($c['text'], $vals));
    foreach ($map['cells'] as $id => $t) {
        if ($t === false || !preg_match('/^' . $pfx . '\.([A-Z]+)(\d+)$/', $id, $m)) continue; $cn = ff_col_n($m[1]); $rn = (int)$m[2];
        $c = $S['rows'][$rn]['cells'][$cn] ?? ['attr' => '', 'body' => '', 'text' => '', 'kind' => '']; if ($c['kind'] === 'f') continue; // 수식 칸은 건드리지 않음
        if (!isset($S['rows'][$rn])) $S['rows'][$rn] = ['attr' => '', 'cells' => []];
        $new = fb_sub($t, $vals); if ($new !== $c['text']) $S['rows'][$rn]['cells'][$cn] = ff_xl_cell_set($c, $new);
    }
    $rules = array_values(array_filter($map['rows'], function ($r) use ($pfx) { return $r['tbl'] === $pfx; })); usort($rules, function ($a, $b) { return $b['row'] <=> $a['row']; }); // 아래 표부터 (위 표가 줄 번호를 밀기 전에)
    foreach ($rules as $rule) {
        $a = $rule['row']; $tplRow = $S['rows'][$a] ?? ['attr' => '', 'cells' => []]; $new = [];
        foreach ($rule['cells'] as $k => $t) { $cn = ff_col_n($k); $sig = []; for ($q = $a; $q <= $rule['end']; $q++) if (isset($S['rows'][$q]['cells'][$cn])) $sig[$q] = $S['rows'][$q]['cells'][$cn]['attr']; // 가장 흔한 칸 모양
            if (!isset($sig[$a])) continue; $cntS = array_count_values(array_map(function ($x) { return preg_replace('#\s*\bt="[^"]*"#', '', $x); }, $sig)); arsort($cntS); $top = (string)key($cntS); $mine = preg_replace('#\s*\bt="[^"]*"#', '', $sig[$a]);
            if ($mine !== $top && $cntS[$top] > $cntS[$mine]) foreach ($sig as $q => $x) if (preg_replace('#\s*\bt="[^"]*"#', '', $x) === $top) { $tplRow['cells'][$cn]['attr'] = $x; break; } }
        foreach (ff_list_rows($rule, $ctx) ?: [[]] as $n => $it) {
            $row = $tplRow;
            foreach ($rule['cells'] as $k => $t) { $cn = ff_col_n($k); $c = $row['cells'][$cn] ?? ['attr' => '', 'body' => '', 'text' => '', 'kind' => '']; if ($c['kind'] !== 'f') $row['cells'][$cn] = ff_xl_cell_set($c, fb_sub($t, $it + $vals)); }
            if ($n > 0) foreach ($row['cells'] as $cn => $c) if ($c['kind'] === 'f') $row['cells'][$cn]['body'] = preg_replace_callback('#<f\b([^>]*)>(.*?)</f>#s', function ($m) use ($a, $n) { return '<f' . $m[1] . '>' . preg_replace('/(?<![A-Za-z0-9_!$])(\$?[A-Z]{1,3})' . $a . '(?![0-9])/', '${1}' . ($a + $n), $m[2]) . '</f>'; }, preg_replace('#<v>.*?</v>#s', '', $c['body'])); // 같은 줄을 가리키는 수식은 새 줄 번호로
            $new[] = $row;
        }
        $S = ff_xl_rows($S, $a, $rule['end'], $new);
    }
    return ff_xl_join($S);
}
/* 원본 $src 를 복사해 $out 에 채움. 돌려주는 값: 화면에 알릴 경고 */
function ff_fill($src, $ext, $map, $ctx, $out, $spec = null) {
    if (in_array($ext, LF_EXT, true)) { [$L, $w] = lf_fill(lf_layout($src), $map, $ctx, $spec); lf_pdf($L, $out); return $w; } // PDF 양식의 미리보기 (보고서는 lf_build 가 PPT·엑셀·PDF 를 함께 만듦)
    if (!in_array($ext, FF_EXT, true)) throw new Exception('원본 그대로 채울 수 없는 파일 형식입니다.');
    if (!@copy($src, $out)) throw new Exception('양식 파일을 복사할 수 없습니다.');
    $z = new ZipArchive(); if ($z->open($out) !== true) { @unlink($out); throw new Exception('양식 파일을 열 수 없습니다.'); }
    $map = ff_clean($map); $vals = ff_values($ctx, $spec); $warn = []; $put = []; $parts = ff_parts($z, $ext);
    $B = ff_blocks_n($map); $E = count($ctx['equipments']); $bad = [];
    $try = function ($name, $old, $new, $loc) use (&$put, &$bad) { if ($new === $old) return true; if (!ff_xml_ok($new)) { $bad[] = $loc; return false; } $put[$name] = $new; return true; };
    if ($ext === 'xlsx') {
        $ss = ff_xl_strings($z);
        foreach ($parts as [$pfx, $name, $loc]) { $xml = (string)$z->getFromName($name); $try($name, $xml, ff_fill_sheet($xml, $ss, $pfx, $map, $vals, $ctx), $loc); }
        if ($put && ($sx = $z->getFromName('xl/sharedStrings.xml')) !== false) { // 바꾼 칸의 예전 글(견본 값)이 글자 목록에 남지 않게: 어느 시트도 쓰지 않는 글은 비움
            $ref = []; foreach ($parts as [$pfx, $name, $loc]) if (preg_match_all('#<c\b[^>]*\bt="s"[^>]*>\s*(?:<f\b.*?</f>\s*|<f\b[^>]*/>\s*)?<v>(\d+)</v>#s', $put[$name] ?? (string)$z->getFromName($name), $rm)) foreach ($rm[1] as $n) $ref[(int)$n] = 1;
            $i = -1; $sx2 = preg_replace_callback('#<si\s*/>|<si>.*?</si>#s', function ($m) use (&$i, $ref) { $i++; return isset($ref[$i]) ? $m[0] : '<si><t/></si>'; }, $sx);
            if ($sx2 !== null && $sx2 !== $sx && ff_xml_ok($sx2)) $put['xl/sharedStrings.xml'] = $sx2;
        }
        if ($put && $z->locateName('xl/calcChain.xml') !== false) { // 줄이 움직이면 계산 순서표가 어긋나므로 지움 (엑셀이 열 때 다시 만듦)
            $z->deleteName('xl/calcChain.xml');
            foreach (['[Content_Types].xml' => '#<Override\b[^>]*calcChain[^>]*/>#', 'xl/_rels/workbook.xml.rels' => '#<Relationship\b[^>]*calcChain[^>]*/>#'] as $n => $re) if (($x = $z->getFromName($n)) !== false) $put[$n] = preg_replace($re, '', $x);
        }
    } else {
        $ns = $ext === 'pptx' ? 'a' : 'w'; $dup = $ext === 'pptx' && $B === 1 && $E > 1; $copies = []; // 장비 칸이 한 벌인 PPT: 장비마다 그 장을 복사
        $eqPfx = []; if ($dup) { foreach ($map['cells'] as $id => $t) if (is_string($t) && strpos($t, '{{eq1_') !== false) $eqPfx[strtok($id, '.')] = 1; }
        $H = $ext === 'pptx' && preg_match('#<p:sldSz\b[^>]*\bcy="(\d+)"#', (string)$z->getFromName('ppt/presentation.xml'), $hm) ? (int)$hm[1] : 0; $over = []; $GLOBALS['ff_slide_h'] = $H;
        $low = function ($x) { $b = 0; foreach (ff_pptx_shapes($x) as $s) if ($s) $b = max($b, $s['y'] + max($s['cy'], (int)$s['h'])); return $b; };
        foreach ($parts as [$pfx, $name, $loc]) {
            $xml = (string)$z->getFromName($name); $mine = $dup && isset($eqPfx[$pfx]); $more = null;
            $new = ff_fill_xml($xml, $ns, $pfx, $map, $mine ? ff_scope_vals($vals, 1) : $vals, $ctx, $mine ? 1 : 0, $more);
            if ($try($name, $xml, $new, $loc) && $H) {
                if ($more) foreach (ff_pptx_more_slides($new, $more, $H) as $x) if (ff_xml_ok($x)) $copies[99999][] = [$name, $x]; // 넘친 의견은 맨 뒤에 이어지는 장으로
                if ($low($new) > $H * 1.01 && $low($xml) <= $H * 1.01) $over[] = $loc;
            }
            if ($mine) for ($i = 2; $i <= $E; $i++) { $x = ff_fill_xml($xml, $ns, $pfx, $map, ff_scope_vals($vals, $i), $ctx, $i); if (ff_xml_ok($x)) $copies[$i][] = [$name, $x]; }
        }
        if ($copies) { ksort($copies); $put = ff_pptx_add_slides($z, $copies, $put) + $put; }
        if ($over) $warn[] = '값이 길어 ' . implode(', ', array_unique($over)) . ' 의 내용이 쪽 아래로 넘쳤습니다. 받은 PPT 에서 자리를 확인해 주세요.';
        if (!$dup && $B >= 1 && $E > $B) $warn[] = "이 양식에는 장비 {$B}대분 칸만 있어, 모델·S/N 같은 칸에는 앞의 {$B}대만 들어갔습니다 (선택한 장비 {$E}대).";
    }
    foreach ($put as $n => $x) $z->addFromString($n, $x);
    $z->close();
    if ($bad) $warn[] = '양식의 일부(' . implode(', ', array_unique($bad)) . ')는 값을 넣지 못해 원본 그대로 두었습니다.';
    return $warn;
}
/* $n 번째 장비의 값을 '첫 장비' 자리에 놓음 (장비마다 복사한 장을 채울 때) */
function ff_scope_vals($vals, $n) {
    foreach ($vals as $k => $v) { if (strncmp($k, "eq{$n}_", strlen("eq{$n}_")) !== 0) continue; $s = substr($k, strlen("eq{$n}_")); $vals["eq1_$s"] = $v; if (preg_match('/^(chk|vis|box)\./', $s)) $vals[$s] = $v; }
    return $vals;
}
/* 복사한 슬라이드를 파일에 더함: $copies[장비 순번] = [[원본 슬라이드 이름, 채운 XML], …]. 원본 장들 바로 뒤에 장비 순서대로 놓음 */
function ff_pptx_add_slides($z, $copies, $put) {
    $max = 0; for ($i = 0; $i < $z->numFiles; $i++) if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $z->getNameIndex($i), $m)) $max = max($max, (int)$m[1]);
    $ct = $put['[Content_Types].xml'] ?? (string)$z->getFromName('[Content_Types].xml'); $rels = (string)$z->getFromName('ppt/_rels/presentation.xml.rels'); $pres = (string)$z->getFromName('ppt/presentation.xml');
    preg_match_all('#<p:sldId\b[^>]*\bid="(\d+)"[^>]*\br:id="([^"]+)"[^>]*/>#', $pres, $ids, PREG_SET_ORDER); $nextId = 256; $byRid = []; foreach ($ids as $s) { $nextId = max($nextId, (int)$s[1] + 1); $byRid[$s[2]] = $s[0]; }
    $after = ''; $lastTag = null; $new = [];
    foreach ($copies as $eq => $list) foreach ($list as [$name, $xml]) {
        $no = ++$max; $nn = "ppt/slides/slide$no.xml"; $new[$nn] = $xml;
        $r = $z->getFromName('ppt/slides/_rels/' . basename($name) . '.rels'); if ($r !== false) $new["ppt/slides/_rels/slide$no.xml.rels"] = preg_replace('#<Relationship\b[^>]*notesSlide[^>]*/>#', '', $r); // 발표자 노트는 원본 장에만
        $ct = str_replace('</Types>', '<Override PartName="/' . $nn . '" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/></Types>', $ct);
        $rid = "rIdMrs$no"; $rels = str_replace('</Relationships>', '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide' . $no . '.xml"/></Relationships>', $rels);
        $after .= '<p:sldId id="' . ($nextId++) . '" r:id="' . $rid . '"/>';
        if (preg_match('#<Relationship\b[^>]*\bTarget="/?(?:ppt/)?slides/' . preg_quote(basename($name), '#') . '"[^>]*>#', $rels, $rm) && preg_match('#\bId="([^"]+)"#', $rm[0], $im) && isset($byRid[$im[1]])) { $p = strpos($pres, $byRid[$im[1]]); if ($lastTag === null || $p > strpos($pres, $lastTag)) $lastTag = $byRid[$im[1]]; }
    }
    $pres = $lastTag !== null ? str_replace($lastTag, $lastTag . $after, $pres) : str_replace('</p:sldIdLst>', $after . '</p:sldIdLst>', $pres);
    return $new + ['[Content_Types].xml' => $ct, 'ppt/_rels/presentation.xml.rels' => $rels, 'ppt/presentation.xml' => $pres];
}

/* ───────── 양식(mrs_form)과 잇기 ───────── */
function ff_src($f) { $p = (string)($f['source_path'] ?? ''); if ($p === '' || !empty($f['variant_of'])) return null; /* MRS 디자인 변형본은 늘 MRS 모양으로 */ $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION)); $full = data_dir() . '/' . $p; if (!is_file($full)) return null; if (in_array($ext, LF_EXT, true)) return lf_can($full) ? [$full, $ext] : null; /* 글 정보가 있는 PDF, AI 로 읽어 둔 스캔·사진 */ return in_array($ext, FF_EXT, true) ? [$full, $ext] : null; }
/* 이 양식으로 보고서를 어떻게 만드는지: original = 원본 파일 그대로 채우기, rebuild = MRS 모양으로 다시 그리기. 원본(PPT·엑셀·워드)이 있으면 기본은 original */
function ff_mode($f) { return ff_src($f) && ($f['fill_mode'] ?? '') !== 'rebuild' ? 'original' : 'rebuild'; }
/* 원본 파일에서 채울 칸을 규칙으로 찾음 (PDF 는 배치 엔진) */
function ff_guess_src($s, $cust, $type) { return (in_array($s[1], LF_EXT, true) ? lf_guess(lf_layout($s[0]), $cust, $type) : ff_guess(ff_scan($s[0], $s[1]), $cust, $type)) + ['up' => FF_MAP_UP]; } // 새로 찾은 표는 올리기가 필요 없음
/* 채울 칸 표. 아직 없으면 규칙으로 찾아 저장해 둠 */
function ff_map($f) {
    $m = jd($f['fill_map'] ?? '', null); if (is_array($m) && isset($m['cells'])) return ff_map_up($f, ff_clean($m));
    $s = ff_src($f); if (!$s) return ff_clean([]);
    $m = ff_guess_src($s, $f['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) : '', (string)($f['report_type'] ?? ''));
    $d = ['fill_map' => je(ff_clean($m))]; if (in_array($s[1], LF_EXT, true)) $d['spec'] = je(lf_spec_merge(fb_clean(jd($f['spec'], [])), $m)); // PDF 양식: 입력 칸·입력 표를 설계에 더해 보고서 화면에 보이게
    upd('mrs_form', $d, $f['id']);
    return ff_clean($m);
}
/* 예전에 저장한 채울 칸 표 올리기 (2026-12-17): 볼륨 표의 스냅샷 용량·용도 칸이 빈칸('')으로 저장돼 있으면 원본을 다시 읽어 새 규칙 값만 넣음. 엔지니어가 직접 적은 칸은 그대로 */
const FF_MAP_UP = 2;
function ff_map_up($f, $m) {
    if ((int)($m['up'] ?? 0) >= FF_MAP_UP) return $m;
    $need = false; foreach ($m['rows'] as $r) if ($r['list'] === 'vol' && in_array('', $r['cells'], true)) $need = true;
    if ($need && ($s = ff_src($f))) {
        try { $g = ff_clean(ff_guess_src($s, '', (string)($f['report_type'] ?? ''))); } catch (Throwable $e) { $g = null; }
        if ($g) foreach ($m['rows'] as $i => $r) { if ($r['list'] !== 'vol') continue;
            foreach ($g['rows'] as $gr) if ($gr['tbl'] === $r['tbl'] && $gr['list'] === 'vol') foreach ($gr['cells'] as $k => $t)
                if (in_array($t, ['{{row.snap}}', '{{row.use}}'], true) && ($r['cells'][$k] ?? null) === '') $m['rows'][$i]['cells'][$k] = $t; }
    }
    $m['up'] = FF_MAP_UP; if (!empty($f['id'])) upd('mrs_form', ['fill_map' => je($m)], $f['id']);
    return $m;
}
/* 작성 시 입력 칸({{in.키}})을 양식 설계의 입력 칸 목록에 맞춰 둠 → 보고서 화면의 [작성 시 입력]에 그대로 보임 */
function ff_spec_inputs($spec, $map) {
    preg_match_all('/\{\{\s*(eq\.)?in\.([a-z][a-z0-9_]{0,29})\s*\}\}/', json_encode(['c' => $map['cells'] ?? [], 'r' => $map['rows'] ?? []], JSON_UNESCAPED_UNICODE), $m, PREG_SET_ORDER); $have = array_column((array)($spec['inputs'] ?? []), 'key');
    foreach ($m as $x) if (!in_array($x[2], $have, true)) { $have[] = $x[2]; $spec['inputs'][] = ['key' => $x[2], 'label' => $map['inputs'][$x[2]] ?? $x[2], 'scope' => $x[1] !== '' ? 'eq' : 'report']; } // {{eq.in.키}} 는 장비마다 입력
    return $spec;
}
/* 화면에 쓸 값 이름 목록 */
function ff_keys() {
    $k = [];
    foreach (placeholder_help() as $key => $l) if (strpos($key, 'eqN') === false) $k[$key] = $l;
    $k += ['inspection_date_kr' => '점검일 (2026년 01월 20일 꼴)', 'inspection_date_dot' => '점검일 (2026.01.20 꼴)', 'today' => '오늘 날짜', 'contact_position' => '담당자 직급'];
    foreach (['model' => '모델', 'serial' => '시리얼(S/N)', 'os' => 'OS 버전', 'disk' => '디스크 구성', 'name' => '장비 이름', 'hostname' => '호스트 이름(로그)', 'status' => '장비 판정', 'vendor' => '제조사', 'ha' => 'HA 구성', 'location' => '설치 위치'] as $s => $l) $k["eq1_$s"] = "첫 장비 $l (eq2_, eq3_ … 도 가능)";
    foreach (['cpu' => 'CPU 클럭 (sysconfig)', 'mem' => 'Memory (sysconfig)', 'nvram' => 'NVRAM (sysconfig)', 'license' => '라이선스', 'ha' => 'HA (Enabled/Disabled)', 'cpu_util' => 'CPU 사용률 (sysstat · 성능 로그)', 'disk_util' => '디스크 사용률',
        'net_util' => '네트워크 사용률(가장 높은 포트)', 'net_traffic' => '네트워크 수신/송신 Mb/s', 'latency' => '지연시간 ms (성능 로그)', 'iops' => 'IOPS (성능 로그)', 'throughput' => '처리량 (성능 로그)'] as $s => $l) $k["eq1_lv.$s"] = "첫 장비 $l · 로그에 없으면 빈칸";
    foreach (VISUAL_ITEMS as [$vk, $l]) $k["chk.$vk.ok"] = "육안 점검 $l: 정상이면 ■ 아니면 □ (.bad = 비정상, .na = N/A)";
    return $k;
}
const FF_ROW_KEYS = ['aggr' => ['row.node' => '노드', 'row.name' => 'Aggregate 이름', 'row.total' => '전체', 'row.used' => '사용', 'row.avail' => '가용', 'row.pct' => '사용률', 'row.state' => '상태', 'row.remark' => '판정(사용률 기준)', 'row.seq' => '번호'],
    'vol' => ['row.node' => 'SVM/노드', 'row.name' => '볼륨 이름', 'row.aggr' => 'Aggregate', 'row.total' => '전체', 'row.used' => '사용', 'row.avail' => '가용', 'row.pct' => '사용률', 'row.inode' => 'inode 사용률', 'row.snap' => '스냅샷 용량(사용/전체 GB, df .snapshot)', 'row.use' => '용도(SAN·NAS)', 'row.remark' => '판정(사용률 기준)', 'row.seq' => '번호'],
    'eq' => ['eq.seq' => '순번', 'eq.name' => '장비 이름', 'eq.model' => '모델', 'eq.serial' => '시리얼', 'eq.os' => 'OS 버전', 'eq.status' => '판정', 'eq.disk' => '디스크 구성', 'eq.disk_type' => '디스크 종류', 'eq.disk_qty' => '디스크 개수', 'eq.location' => '설치 위치'],
    'findings' => ['row.title' => '문제점', 'row.detail' => '상세', 'row.action' => '조치·권고', 'row.severity' => '등급', 'row.category' => '구분', 'row.eq' => '장비'],
    'history' => ['row.date' => '점검일', 'row.engineer' => '작업자', 'row.work' => '작업 내용', 'row.kind' => '점검 종류', 'row.target' => '대상', 'row.result' => '결과'],
    'logtbl' => ['row.c1' => '1번째 열 (머리글로 정함)', 'row.c2' => '2번째 열', 'row.c3' => '3번째 열', 'row.c4' => '4번째 열', 'row.c5' => '5번째 열', 'row.c6' => '6번째 열'],
    'extra' => ['row.c1' => '1번째 열', 'row.c2' => '2번째 열', 'row.c3' => '3번째 열', 'row.c4' => '4번째 열', 'row.c5' => '5번째 열', 'row.c6' => '6번째 열']];
/* 화면에 보낼 것: 원본의 글과 넣을 값 */
function ff_out($f) {
    $s = ff_src($f); $ext = $s ? $s[1] : strtolower(pathinfo((string)($f['source_path'] ?? ''), PATHINFO_EXTENSION)); $full = ($f['source_path'] ?? '') !== '' ? data_dir() . '/' . $f['source_path'] : '';
    $vis = $full !== '' && vf_has($full) ? json_decode((string)@file_get_contents($full . '.lf/vision.json'), true) : null;
    $o = ['mode' => ff_mode($f), 'can' => (bool)$s, 'ext' => $ext, 'lf' => in_array($ext, LF_EXT, true), // lf = 같은 모양의 PPT·엑셀·PDF 세 가지로 다시 그리는 양식
        'vision' => is_array($vis) ? ['unread' => $vis['unread'] ?? [], 'at' => substr((string)($vis['at'] ?? ''), 0, 16), 'pages' => count($vis['pages'] ?? [])] : null, // AI 가 스캔·사진을 읽어 만든 배치
        'vision_can' => $full !== '' && empty($f['variant_of']) && is_file($full) && vf_can_read($full, $ext) && function_exists('form_ai_allowed') && form_ai_allowed($f['customer_id'] ?? null), 'blocks' => [], 'rows' => [], 'inputs' => (object)[], 'keys' => ff_keys(), 'lists' => FF_LISTS, 'row_keys' => FF_ROW_KEYS, 'stats' => ['cells' => 0, 'rows' => 0, 'eq_blocks' => 0]];
    if (!$s) return $o;
    $map = ff_map($f); $cut = function ($t) { return mb_strlen($t) > 160 ? mb_substr($t, 0, 160) . '…' : $t; };
    foreach (ff_scan($s[0], $s[1]) as $b) {
        if ($b['kind'] === 'p') { if (trim($b['text']) === '' && !array_key_exists($b['id'], $map['cells'])) continue; $o['blocks'][] = ['kind' => 'p', 'id' => $b['id'], 'loc' => $b['loc'], 'text' => $cut($b['text'])] + (array_key_exists($b['id'], $map['cells']) ? ['map' => $map['cells'][$b['id']]] : []); continue; }
        $rows = [];
        foreach ($b['rows'] as $row) { $cs = []; foreach ($row['cells'] as $c) { if (!empty($c['skip'])) continue; if ($b['grid'] && $c['text'] === '' && !array_key_exists($c['id'], $map['cells'])) continue; $cs[] = ['id' => $c['id'], 'k' => (string)$c['k'], 'text' => $cut($c['text'])] + (array_key_exists($c['id'], $map['cells']) ? ['map' => $map['cells'][$c['id']]] : []) + (!empty($c['f']) ? ['f' => true] : []); } if ($cs) $rows[] = ['r' => $row['r'], 'cells' => $cs]; }
        if ($rows) $o['blocks'][] = ['kind' => 'tbl', 'id' => $b['id'], 'loc' => $b['loc'], 'grid' => $b['grid'], 'rows' => array_slice($rows, 0, 400)];
    }
    $o['rows'] = $map['rows']; $o['inputs'] = (object)$map['inputs']; $o['stats'] = ['cells' => count($map['cells']), 'rows' => count($map['rows']), 'eq_blocks' => ff_blocks_n($map)];
    return $o;
}
