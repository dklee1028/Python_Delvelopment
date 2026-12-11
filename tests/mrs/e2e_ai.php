<?php
/* 시험용 가짜 Claude API — php -S 의 라우터로 돌며, 받은 요청의 내용 종류만 적어 두고 시험이 정해 둔 답을 돌려줍니다.
   어디로도 보내지 않습니다. 답: $AI_MOCK_DIR/reply.txt (없으면 500), 받은 요청: $AI_MOCK_DIR/req.jsonl  (e2e_lib.php 가 띄웁니다) */
$dir = getenv('AI_MOCK_DIR'); $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$kinds = []; foreach ((array)($body['messages'][0]['content'] ?? []) as $b) $kinds[] = ($b['type'] ?? '?') . (isset($b['source']['media_type']) ? ':' . $b['source']['media_type'] : '');
file_put_contents("$dir/req.jsonl", json_encode(['path' => $_SERVER['REQUEST_URI'], 'kinds' => $kinds, 'key' => substr($_SERVER['HTTP_X_API_KEY'] ?? '', 0, 7), 'system' => mb_substr((string)($body['system'] ?? ''), 0, 60)], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
header('Content-Type: application/json');
$q = glob("$dir/reply*.txt") ?: []; sort($q); // reply1.txt, reply2.txt … 를 차례로 한 번씩, 다 쓰면 reply.txt
$f = $q && basename($q[0]) !== 'reply.txt' ? $q[0] : "$dir/reply.txt";
if (!is_file($f)) { http_response_code(500); echo '{"type":"error","error":{"type":"api_error","message":"no reply"}}'; return; }
$text = (string)file_get_contents($f); if (basename($f) !== 'reply.txt') unlink($f);
echo json_encode(['id' => 'msg_mock', 'type' => 'message', 'role' => 'assistant', 'model' => 'mock-vision', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]], JSON_UNESCAPED_UNICODE);
