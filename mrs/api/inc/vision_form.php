<?php
/* 스캔·사진 양식 → 배치(lf_) (2026-12-11 ② "스캔·사진 양식도 원본 모양 그대로", "원본그림으로 하면 안되고")
   글 정보가 없는 PDF(스캔)와 사진(PNG·JPG) 양식은 AI(Claude) 가 그림을 보고 표·글·선·네모의 자리와 모양을 읽어
   lf_from_pdf 와 같은 배치로 만듭니다. 원본 그림을 바탕으로 깔지 않습니다. 표는 진짜 표, 글은 고칠 수 있는 글입니다.
   로고처럼 글로 옮길 수 없는 그림만 원본에서 그 자리를 잘라 그림으로 넣습니다(GD 가 있을 때).
   - 사실만: 종이에 인쇄된 글자를 그대로 옮기고, 확실히 읽지 못한 글자는 (?) 로 두고 unread 에 적습니다.
   - 결과는 원본 옆 폴더의 vision.json 에 저장해 두고, 다시 읽으라고 할 때만 AI 를 다시 부릅니다.
   - 좌표는 쪽 너비·높이를 0~1000 으로 본 값으로 받아 pt 로 바꿉니다. 글자 크기도 쪽 너비 1000 기준 단위. */

const VF_EXT = ['png', 'jpg', 'jpeg'];
const VF_MAX_PAGES = 12;
const VF_IMG_MAX = 3900000; // AI 로 보내는 그림 한 장 크기 한도 (base64 전 바이트)
const VF_SYSTEM = "당신은 종이 양식(점검 보고서·점검표)을 스캔하거나 사진으로 찍은 그림을 보고, 같은 모양으로 다시 그릴 수 있게 구조를 옮겨 적는 일을 합니다.\n"
    . "규칙:\n1. 종이에 인쇄되거나 적힌 글자를 그대로 옮깁니다. 고치거나 요약하거나 보태지 않습니다. 확실히 읽지 못한 글자는 (?) 로 두고 unread 에 적습니다.\n"
    . "2. 자리(x, y, w, h)는 쪽 왼쪽 위를 0, 오른쪽 끝을 x=1000, 아래 끝을 y=1000 으로 본 값입니다. 쪽이 기울어 있으면 바로 세운 것으로 보고 적습니다.\n"
    . "3. 줄로 둘러싸인 칸들은 반드시 표(tbl)로 적습니다. 표의 x 는 세로선 자리들(왼쪽 끝부터 오른쪽 끝까지), y 는 가로선 자리들(위 끝부터 아래 끝까지)이고, 칸은 줄 번호 r·칸 번호 c(0부터)와 합친 수 rs·cs 로 적습니다.\n"
    . "4. 글자 크기 sz 는 쪽 너비 1000 기준 단위입니다 (A4 본문 10pt 글자는 약 17).\n"
    . "5. 로고·사진·도장처럼 글로 옮길 수 없는 그림은 logo 로 자리만 적습니다. 서명·손도장도 logo 로 적고 sig 를 true 로 합니다.\n"
    . "6. 출력은 JSON 하나만 (설명·코드블록 없이).";

function vf_user($pages, $multi) {
    return ($multi ? "이 PDF 의 쪽마다 구조를 옮겨 적으세요 (쪽 수: $pages)." : "이 그림은 양식 한 쪽입니다. 구조를 옮겨 적으세요.") . "\n\n출력 형식:\n"
        . '{"pages":[{"items":[' . "\n"
        . ' {"t":"txt","x":80,"y":40,"w":300,"h":30,"tx":"정기점검 보고서","sz":30,"b":true,"co":"000000","al":"c"},' . "\n"
        . ' {"t":"tbl","x":[60,250,940],"y":[100,140,180],"bc":"000000","cells":[{"r":0,"c":0,"tx":"고객사","b":true,"bg":"D9D9D9","al":"c","sz":16},{"r":0,"c":1,"tx":"","al":"l"},{"r":1,"c":0,"cs":2,"tx":"점검 내용","al":"c"}]},' . "\n"
        . ' {"t":"line","x0":60,"y0":95,"x1":940,"y1":95,"co":"000000","w":1},' . "\n"
        . ' {"t":"rect","x":60,"y":20,"w":880,"h":60,"fill":"1F4E79","stroke":""},' . "\n"
        . ' {"t":"logo","x":800,"y":20,"w":120,"h":50,"sig":false}' . "\n"
        . ']}],"unread":["확실히 읽지 못한 곳: 쪽 번호와 위치"]}' . "\n"
        . "al 은 l(왼쪽)·c(가운데)·r(오른쪽). co·bg·fill 은 6자리 색 코드(없으면 빈 문자열). b 는 굵은 글씨. 빈 칸도 표의 칸으로 적습니다 (tx 빈 문자열). 표 안의 글은 칸의 tx 에만 적고 txt 로 따로 적지 않습니다.";
}

/* 원본의 쪽 크기(pt)와 그림: [['w','h','img' => [형식, 바이트] 또는 null]] */
function vf_pages($src, $ext) {
    if (in_array($ext, VF_EXT, true)) {
        $info = @getimagesize($src); if (!$info || $info[0] < 20 || $info[1] < 20) throw new Exception('그림 파일을 읽을 수 없습니다.');
        $W = $info[0] > $info[1] ? 841.89 : 595.28; // 가로로 긴 사진은 A4 가로, 아니면 A4 세로 너비에 맞춤
        return [['w' => $W, 'h' => round($W * $info[1] / $info[0], 2), 'img' => [$ext === 'png' ? 'png' : 'jpg', (string)file_get_contents($src)]]];
    }
    $doc = new PrDoc((string)file_get_contents($src)); if ($doc->encrypted) throw new Exception('암호가 걸린 PDF 는 읽을 수 없습니다.');
    $out = [];
    foreach ($doc->pages() as $pn => $pg) {
        if ($pn >= VF_MAX_PAGES) break; [$x0, $y0, $x1, $y1] = $pg['box']; $W = $x1 - $x0; $H = $y1 - $y0; if ($W < 50 || $H < 50) continue;
        if ((($pg['rot'] % 360) + 360) % 180 === 90) [$W, $H] = [$H, $W];
        $img = null; $r = pr_page($doc, $pg); // 쪽을 거의 덮는 스캔 그림 한 장이 있으면 그 그림을 씀
        if ($r && !(($pg['rot'] % 360))) { foreach ($r['images'] as $im) { if (!$im[4] || ($im[2] - $im[0]) < 0.8 * $W || ($im[3] - $im[1]) < 0.8 * $H) continue; $pi = pr_image($doc, $im[4]); if ($pi) { $img = [$pi[0], $pi[1]]; break; } } }
        $out[] = ['w' => round($W, 2), 'h' => round($H, 2), 'img' => $img];
    }
    if (!$out) throw new Exception('PDF 에서 쪽을 찾지 못했습니다.');
    return $out;
}
/* AI 로 보낼 그림: 너무 크면 GD 로 줄임 (긴 변 2000px, JPEG) */
function vf_img_block($fmt, $bytes) {
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bytes))) {
        $w = imagesx($im); $h = imagesy($im); $k = min(1, 2000 / max($w, $h));
        if ($k < 1 || strlen($bytes) > VF_IMG_MAX) { $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k)); $d = imagecreatetruecolor($nw, $nh); imagefill($d, 0, 0, imagecolorallocate($d, 255, 255, 255)); imagecopyresampled($d, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start(); imagejpeg($d, null, 85); $bytes = (string)ob_get_clean(); $fmt = 'jpg'; imagedestroy($d); }
        imagedestroy($im);
    }
    if (strlen($bytes) > VF_IMG_MAX) throw new Exception('그림이 너무 커서 AI 로 보낼 수 없습니다. 해상도를 낮춰 다시 올려 주세요.');
    return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $fmt === 'png' ? 'image/png' : 'image/jpeg', 'data' => base64_encode($bytes)]];
}
/* AI 응답 글 → JSON */
function vf_json($text) {
    $a = strpos($text, '{'); $b = strrpos($text, '}'); $j = $a !== false && $b !== false ? json_decode(substr($text, $a, $b - $a + 1), true) : null;
    if (!is_array($j) || !isset($j['pages']) || !is_array($j['pages'])) throw new Exception('AI 응답 형식이 올바르지 않습니다 (응답이 너무 길어 잘렸을 수 있습니다).');
    return $j;
}

function vf_num($v, $lo = 0, $hi = 1000) { return is_numeric($v) ? max($lo, min($hi, (float)$v)) : null; }
function vf_col($v, $def = '') { $v = strtoupper(ltrim(trim((string)$v), '#')); return preg_match('/^[0-9A-F]{6}$/', $v) ? $v : $def; }
function vf_tx($v) { return is_scalar($v) ? mb_substr(str_replace("\r", '', trim((string)$v)), 0, 2000) : ''; }
function vf_al($v) { return in_array($v, ['l', 'c', 'r'], true) ? $v : 'l'; }
/* 0~1000 값의 목록을 정리 (작은 것부터, 너무 붙은 것은 하나로) */
function vf_edges($a) { $v = []; foreach ((array)$a as $x) if (($x = vf_num($x)) !== null) $v[] = $x; sort($v); $out = []; foreach ($v as $x) if (!$out || $x - end($out) >= 2) $out[] = $x; return $out; }

/* AI 가 적은 한 쪽 → 배치 쪽 (pt). $crop(x,y,w,h) = 로고 그림 이름(없으면 null) */
function vf_page($P, $W, $H, $crop) {
    $sx = $W / 1000; $sy = $H / 1000; $items = [];
    $szpt = function ($v, $def) use ($sx) { $v = is_numeric($v) ? (float)$v * $sx : $def; return round(max(5, min(40, $v)), 2); };
    foreach (array_slice((array)($P['items'] ?? []), 0, 600) as $it) {
        if (!is_array($it)) continue; $t = (string)($it['t'] ?? '');
        if ($t === 'txt') { $tx = vf_tx($it['tx'] ?? ''); if ($tx === '') continue; $x = vf_num($it['x'] ?? null); $y = vf_num($it['y'] ?? null); if ($x === null || $y === null) continue;
            $sz = $szpt($it['sz'] ?? null, 10); $w = vf_num($it['w'] ?? 0, 1, 1000 - $x) ?: mb_strlen($tx) * $sz * 0.6 / $sx; $h = vf_num($it['h'] ?? 0, 1, 1000 - $y) ?: $sz * 1.25 / $sy;
            $items[] = ['t' => 'txt', 'x' => $x * $sx, 'y' => $y * $sy, 'w' => $w * $sx, 'h' => max($h * $sy, $sz * 1.25), 'tx' => $tx, 'sz' => $sz, 'b' => empty($it['b']) ? 0 : 1, 'co' => vf_col($it['co'] ?? '', '000000'), 'al' => vf_al($it['al'] ?? 'l')]; }
        elseif ($t === 'tbl') { $xs = vf_edges($it['x'] ?? []); $ys = vf_edges($it['y'] ?? []); if (count($xs) < 2 || count($ys) < 2) continue;
            $nc = count($xs) - 1; $nr = count($ys) - 1; if ($nc > 40 || $nr > 120) continue; $own = []; $cells = []; $bc = vf_col($it['bc'] ?? '', '000000'); $tsz = $szpt($it['sz'] ?? null, 9);
            foreach (array_slice((array)($it['cells'] ?? []), 0, 3000) as $c) { if (!is_array($c)) continue;
                $r = (int)($c['r'] ?? -1); $q = (int)($c['c'] ?? -1); if ($r < 0 || $q < 0 || $r >= $nr || $q >= $nc || isset($own["$r.$q"])) continue;
                $rs = max(1, min($nr - $r, (int)($c['rs'] ?? 1))); $cs = max(1, min($nc - $q, (int)($c['cs'] ?? 1)));
                for ($i = $r; $i < $r + $rs; $i++) for ($k = $q; $k < $q + $cs; $k++) if (isset($own["$i.$k"])) { $rs = max(1, $i - $r); break 2; } // 겹치면 겹치기 전까지만
                for ($i = $r; $i < $r + $rs; $i++) for ($k = $q; $k < $q + $cs; $k++) if (isset($own["$i.$k"])) { $cs = max(1, $k - $q); break 2; }
                for ($i = $r; $i < $r + $rs; $i++) for ($k = $q; $k < $q + $cs; $k++) $own["$i.$k"] = 1;
                $cw = ($xs[$q + $cs] - $xs[$q]) * $sx;
                $cells[] = ['r' => $r, 'c' => $q, 'rs' => $rs, 'cs' => $cs, 'tx' => vf_tx($c['tx'] ?? ''), 'bd' => [1, 1, 1, 1], 'sz' => $szpt($c['sz'] ?? null, $tsz), 'b' => empty($c['b']) ? 0 : 1, 'co' => vf_col($c['co'] ?? '', '000000'), 'al' => vf_al($c['al'] ?? 'l'), 'va' => 'm', 'lh' => 0, 'pad' => round(max(1.5, min(5, $cw * 0.04)), 1), 'bg' => vf_col($c['bg'] ?? '')]; }
            for ($i = 0; $i < $nr; $i++) for ($k = 0; $k < $nc; $k++) if (!isset($own["$i.$k"])) $cells[] = ['r' => $i, 'c' => $k, 'rs' => 1, 'cs' => 1, 'tx' => '', 'bd' => [1, 1, 1, 1], 'sz' => $tsz, 'b' => 0, 'co' => '000000', 'al' => 'l', 'va' => 'm', 'lh' => 0, 'pad' => 3, 'bg' => '']; // 적지 않은 칸은 빈 칸
            usort($cells, function ($a, $b) { return [$a['r'], $a['c']] <=> [$b['r'], $b['c']]; });
            $items[] = ['t' => 'tbl', 'x' => array_map(function ($v) use ($sx) { return $v * $sx; }, $xs), 'y' => array_map(function ($v) use ($sy) { return $v * $sy; }, $ys), 'cells' => $cells, 'bc' => $bc, 'bw' => 0.6]; }
        elseif ($t === 'line') { $p = []; foreach (['x0', 'y0', 'x1', 'y1'] as $k) $p[$k] = vf_num($it[$k] ?? null); if (in_array(null, $p, true)) continue;
            if (abs($p['x1'] - $p['x0']) < 1 && abs($p['y1'] - $p['y0']) < 1) continue;
            $items[] = ['t' => 'line', 'x0' => $p['x0'] * $sx, 'y0' => $p['y0'] * $sy, 'x1' => $p['x1'] * $sx, 'y1' => $p['y1'] * $sy, 'co' => vf_col($it['co'] ?? '', '000000'), 'w' => (float)max(0.3, min(3.0, is_numeric($it['w'] ?? null) ? (float)$it['w'] : 0.8))]; }
        elseif ($t === 'rect') { $x = vf_num($it['x'] ?? null); $y = vf_num($it['y'] ?? null); if ($x === null || $y === null) continue; $w = vf_num($it['w'] ?? 0, 0, 1000 - $x); $h = vf_num($it['h'] ?? 0, 0, 1000 - $y); if ($w < 1 || $h < 1) continue;
            $fill = vf_col($it['fill'] ?? ''); $st = vf_col($it['stroke'] ?? ''); if ($fill === '' && $st === '') continue; if ($fill === 'FFFFFF' && $st === '') continue;
            $items[] = ['t' => 'rect', 'x' => $x * $sx, 'y' => $y * $sy, 'w' => $w * $sx, 'h' => $h * $sy, 'fill' => $fill, 'stroke' => $st, 'lw' => $st !== '' ? 0.8 : 0] + ($w > 750 && $h > 750 ? ['fix' => 1] : []); }
        elseif ($t === 'logo' || $t === 'img') { $x = vf_num($it['x'] ?? null); $y = vf_num($it['y'] ?? null); if ($x === null || $y === null) continue; $w = vf_num($it['w'] ?? 0, 0, 1000 - $x); $h = vf_num($it['h'] ?? 0, 0, 1000 - $y); if ($w < 3 || $h < 3 || $w * $h > 250000) continue; // 쪽 넓이의 1/4 보다 큰 그림은 원본을 통째로 까는 것이라 넣지 않음
            if (!empty($it['sig'])) continue; // 견본에 있던 서명·도장은 새 보고서에 옮기지 않음
            $src = $crop($x, $y, $w, $h); if ($src !== null) $items[] = ['t' => 'img', 'x' => $x * $sx, 'y' => $y * $sy, 'w' => $w * $sx, 'h' => $h * $sy, 'src' => $src]; }
    }
    return ['w' => round($W, 2), 'h' => round($H, 2), 'items' => $items];
}
/* 로고 자리를 원본 그림에서 잘라 PNG 로 저장 → 그림 이름. GD 가 없거나 그림이 없으면 null (로고 없이 그림) */
function vf_cropper($img, $dir, $pi, &$imgs) {
    $im = null; $n = 0;
    return function ($x, $y, $w, $h) use ($img, $dir, $pi, &$imgs, &$im, &$n) {
        if (!$img || !function_exists('imagecreatefromstring')) return null;
        if ($im === null) $im = @imagecreatefromstring($img[1]) ?: false; if (!$im) return null;
        $iw = imagesx($im); $ih = imagesy($im); $cx = (int)floor($x / 1000 * $iw); $cy = (int)floor($y / 1000 * $ih); $cw = (int)ceil($w / 1000 * $iw); $ch = (int)ceil($h / 1000 * $ih);
        $cw = min($cw, $iw - $cx); $ch = min($ch, $ih - $cy); if ($cw < 4 || $ch < 4) return null;
        $d = imagecreatetruecolor($cw, $ch); imagecopy($d, $im, 0, 0, $cx, $cy, $cw, $ch); $name = 'v' . ($pi + 1) . '_' . (++$n) . '_' . bin2hex(random_bytes(3)) . '.png';
        if (!is_dir($dir)) @mkdir($dir, 0755, true); $ok = @imagepng($d, "$dir/$name"); imagedestroy($d); if (!$ok) return null;
        $key = 'v' . ($pi + 1) . '_' . $n; $imgs[$key] = ['f' => $name, 'w' => $cw, 'h' => $ch]; return $key;
    };
}
/* AI 응답(쪽마다 JSON) → 배치 */
function vf_build($pages, $answers, $dir) {
    $L = ['v' => LF_V, 'lh' => 1.3, 'pages' => [], 'imgs' => [], 'vision' => 1, 'unread' => []];
    foreach ($pages as $i => $pg) { $P = $answers[$i] ?? ['items' => []]; $L['pages'][] = vf_page($P, $pg['w'], $pg['h'], vf_cropper($pg['img'], $dir, $i, $L['imgs'])); }
    foreach ($answers['_unread'] ?? [] as $u) if (is_string($u) && trim($u) !== '' && count($L['unread']) < 60) $L['unread'][] = mb_substr(trim($u), 0, 160);
    $n = 0; foreach ($L['pages'] as $P) $n += count($P['items']); if (!$n) throw new Exception('AI 가 양식에서 표·글을 찾지 못했습니다.');
    return lf_tidy($L);
}
/* 스캔·사진 양식을 AI 로 읽어 배치를 만들고 vision.json 에 저장 → 배치 */
function vf_read($src, $ext) {
    $ext = strtolower($ext); if (!in_array($ext, array_merge(['pdf'], VF_EXT), true)) throw new Exception('PDF·PNG·JPG 양식만 AI 로 읽을 수 있습니다.');
    @set_time_limit(900); $pages = vf_pages($src, $ext); $dir = $src . '.lf'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $answers = ['_unread' => []]; $model = '';
    $allImg = !array_filter($pages, function ($p) { return !$p['img']; });
    if ($allImg) { // 쪽마다 그림 한 장씩 보냄
        foreach ($pages as $i => $pg) { [$text, $model] = claude_call(VF_SYSTEM, [vf_img_block($pg['img'][0], $pg['img'][1]), ['type' => 'text', 'text' => vf_user(1, false)]], 16000, 'medium', null, 240);
            $j = vf_json($text); $answers[$i] = $j['pages'][0] ?? ['items' => []]; foreach ((array)($j['unread'] ?? []) as $u) $answers['_unread'][] = (count($pages) > 1 ? ($i + 1) . '쪽: ' : '') . (is_string($u) ? $u : ''); }
    } else { // 그림을 꺼내지 못한 스캔 PDF 는 PDF 통째로 (앞쪽 VF_MAX_PAGES 쪽까지)
        if (filesize($src) > 15 * 1024 * 1024) throw new Exception('15MB 가 넘는 PDF 는 AI 로 읽을 수 없습니다.');
        [$text, $model] = claude_call(VF_SYSTEM, [['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode((string)file_get_contents($src))]], ['type' => 'text', 'text' => vf_user(count($pages), true)]], 32000, 'medium', null, 300);
        $j = vf_json($text); foreach ($pages as $i => $pg) $answers[$i] = $j['pages'][$i] ?? ['items' => []]; $answers['_unread'] = (array)($j['unread'] ?? []);
    }
    $L = vf_build($pages, $answers, $dir) + ['model' => $model, 'at' => now()];
    if (@file_put_contents("$dir/vision.json", json_encode($L, JSON_UNESCAPED_UNICODE)) === false) throw new Exception('읽은 배치를 저장할 수 없습니다.'); @unlink("$dir/none"); @unlink("$dir/layout.json");
    $keep = array_column($L['imgs'], 'f'); foreach (glob("$dir/v*_*.png") ?: [] as $old) if (!in_array(basename($old), $keep, true)) @unlink($old); // 전에 읽은 로고 조각은 새로 읽은 뒤에만 지움
    $L['dir'] = $dir; return $L;
}
/* AI 로 읽을 수 있는 양식인지: 사진, 또는 글 정보가 없는 PDF(스캔) */
function vf_can_read($src, $ext) { return in_array($ext, VF_EXT, true) || ($ext === 'pdf' && (vf_has($src) || !lf_can($src))); }
/* AI 로 읽어 둔 배치가 있는지 */
function vf_has($src) { return is_file($src . '.lf/vision.json'); }
