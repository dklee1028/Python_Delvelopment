<?php
/* 현장에서 손으로 체크한 스캔(현장 점검표·빈 양식)을 AI 로 읽어 육안 점검 결과를 '제안'합니다.
   - 읽은 값은 제안일 뿐입니다. 엔지니어가 스캔과 대조해 확인·수정한 뒤 [확인 후 반영]을 눌러야 점검 건에 들어갑니다.
   - 사실만: 표시가 또렷하게 보이는 칸만 값을 주고, 흐리거나 겹치거나 비어 있으면 빈칸으로 둡니다 (추정 금지).
   - 고객이 'AI 사용 안 함'이면 보내지 않습니다. 글로 보내는 부분에는 고객·장비 이름을 넣지 않고 System 1, 2 … 로만 부릅니다.
     스캔 그림에는 종이에 인쇄된 고객·장비 이름이 그대로 보이므로, 이 기능은 그 그림을 Claude 로 보내는 것임을 화면에서 알립니다. */

const SCAN_READ_MAX = 15728640; // 15MB
const SCAN_READ_SYSTEM = "당신은 스토리지 유지보수 엔지니어가 현장에서 손으로 체크한 점검표 스캔을 옮겨 적는 일을 돕습니다.\n"
    . "규칙:\n1. 종이에 실제로 보이는 표시만 옮깁니다. 표시가 흐리거나, 두 칸에 걸쳐 있거나, 지우고 다시 쓴 흔적이 있어 확실하지 않으면 그 칸은 빈 문자열로 두고 unread 에 적습니다. 추측하지 않습니다.\n"
    . "2. 아무 표시가 없는 칸은 빈 문자열입니다. 인쇄된 글자(항목 이름·보기)는 표시가 아닙니다.\n"
    . "3. 손글씨 메모(특이사항·조치 내용)는 읽히는 글자만 그대로 옮기고, 못 읽는 낱말은 (?) 로 둡니다. 내용을 고치거나 보태지 않습니다.\n"
    . "4. 출력은 JSON 하나만 (설명·코드블록 없이).";

function scan_read_user($eqs) {
    $items = implode("\n", array_map(function ($v) { return "- {$v[0]}: {$v[1]}"; }, VISUAL_ITEMS));
    $sys = implode("\n", array_map(function ($e) { return "- System {$e['seq']} (모델 {$e['model']})"; }, $eqs));
    return "위 스캔은 현장 점검표입니다. '육안 점검' 표에서 장비(System 번호)마다 항목별로 어느 보기에 체크했는지 읽어 주세요.\n\n"
        . "보기: " . implode(' / ', VISUAL_CHOICES) . "\n\n<육안 점검 항목 (열쇠: 종이에 인쇄된 이름)>\n$items\n</육안 점검 항목>\n\n<장비>\n$sys\n</장비>\n\n"
        . "출력 형식:\n" . '{"systems":[{"seq":1,"items":{"항목 열쇠":"정상|비정상|N/A 중 하나 또는 빈 문자열"}}],"memo":"손글씨 특이사항·조치 내용 (없거나 못 읽으면 빈 문자열)","unread":["확실히 읽지 못한 칸: System 번호와 항목 이름"],"no_table":false}'
        . "\n육안 점검 표가 스캔에 없으면 no_table 을 true 로 하고 systems 는 빈 배열로 둡니다.";
}
/* AI 응답 → 제안. 목록에 없는 항목·보기는 버리고, 값이 없는 칸은 빈칸으로 남깁니다. $eqs = [['id'=>, 'seq'=>, ...]] */
function scan_read_clean($text, $eqs) {
    $a = strpos($text, '{'); $b = strrpos($text, '}'); $j = $a !== false && $b !== false ? json_decode(substr($text, $a, $b - $a + 1), true) : null;
    if (!is_array($j)) throw new Exception('AI 응답 형식이 올바르지 않습니다.');
    $keys = array_column(VISUAL_ITEMS, 0); $bySeq = []; foreach ($eqs as $e) $bySeq[(int)$e['seq']] = (int)$e['id'];
    $out = ['eq' => [], 'memo' => mb_substr(trim(is_string($j['memo'] ?? null) ? $j['memo'] : ''), 0, 2000), 'unread' => [], 'no_table' => !empty($j['no_table']), 'read' => 0];
    foreach ((array)($j['systems'] ?? []) as $s) {
        $eid = $bySeq[(int)($s['seq'] ?? 0)] ?? 0; if (!$eid) continue;
        foreach ((array)($s['items'] ?? []) as $k => $v) { if (!in_array($k, $keys, true)) continue; $v = is_string($v) ? trim($v) : ''; if (!in_array($v, VISUAL_CHOICES, true)) $v = ''; $out['eq'][(string)$eid][$k] = $v; if ($v !== '') $out['read']++; }
    }
    foreach (array_slice((array)($j['unread'] ?? []), 0, 40) as $u) if (is_string($u) && trim($u) !== '') $out['unread'][] = mb_substr(trim($u), 0, 120);
    return $out;
}
/* 스캔 파일 한 개를 읽어 제안을 돌려줍니다. $path = 파일 경로, $fmt = pdf·jpg·jpeg·png */
function scan_read_ai($path, $fmt, $eqs) {
    $fmt = strtolower($fmt); if (!in_array($fmt, ['pdf', 'jpg', 'jpeg', 'png'], true)) throw new Exception('PDF·JPG·PNG 스캔만 읽을 수 있습니다.');
    if (!is_file($path)) throw new Exception('스캔 파일을 찾을 수 없습니다.'); if (filesize($path) > SCAN_READ_MAX) throw new Exception('15MB 가 넘는 스캔은 읽을 수 없습니다. 해상도를 낮춰 다시 올려 주세요.');
    $data = base64_encode((string)file_get_contents($path));
    $src = $fmt === 'pdf' ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $data]]
        : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $fmt === 'png' ? 'image/png' : 'image/jpeg', 'data' => $data]];
    [$text, $model] = claude_call(SCAN_READ_SYSTEM, [$src, ['type' => 'text', 'text' => scan_read_user($eqs)]], 4000, 'medium', null, 110);
    return scan_read_clean($text, $eqs) + ['model' => $model, 'at' => now()];
}
/* 엔지니어가 확인한 값만 점검 건의 육안 점검에 반영: 값이 있는 칸만 덮어쓰고, 빈칸은 지금 값을 그대로 둡니다 */
function scan_read_merge($vis, $values, $eids) {
    $keys = array_column(VISUAL_ITEMS, 0); $n = 0;
    foreach ((array)$values as $eid => $items) { if (!in_array((int)$eid, $eids, true)) continue;
        foreach ((array)$items as $k => $v) if (in_array($k, $keys, true) && in_array($v, VISUAL_CHOICES, true)) { $vis[(string)(int)$eid][$k] = $v; $n++; } }
    return [$vis, $n];
}
