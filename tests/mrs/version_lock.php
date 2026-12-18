<?php
/* 프로그램 버전 번호 잠금 (사용자 지시 2026-12-11 "메인화면에 갱신된 프로그램 버전정보를 수정할때마다 갱신해줘")
   화면에 보이는 버전은 mrs/sw.js 의 mrs-shell-v주.부.수 입니다(2026-12-18 사용자 "2.x.x": 화면 전면 변경=주, 기능 추가=부, 작은 수정=수). mrs/ 의 파일을 하나라도 고치면 이 버전을 올려야 합니다.
   - version_lock.json 에는 "마지막으로 기록한 번호"와 "그때 mrs/ 파일 전체의 지문"이 들어 있습니다.
   - run_tests.php 가 지금 지문과 비교해, 파일이 바뀌었는데 번호가 그대로면 실패시킵니다.
   고친 뒤 순서:  ① mrs/sw.js 의 mrs-shell-v 버전을 올림(예: 2.0.0 → 2.0.1)  ② php tests/mrs/version_lock.php  ③ 시험 3종 실행
   (번호를 올리지 않고 ②만 돌리면 기록하지 않고 멈춥니다.) */
function mrs_version_now($root) {
    $files = [];
    exec('git -C ' . escapeshellarg($root) . ' ls-files -z --cached --others --exclude-standard -- mrs 2>/dev/null', $out, $rc);
    if ($rc === 0 && $out) $files = array_filter(explode("\0", implode("\n", $out)));
    if (!$files) return null; // git 이 없는 곳에서는 확인하지 못함
    sort($files, SORT_STRING); $h = hash_init('sha256');
    foreach ($files as $f) {
        if ($f === 'mrs/sw.js' || strpos($f, 'mrs/data/') === 0 || $f === 'mrs/config.php' || !is_file("$root/$f")) continue; // 번호가 적힌 파일 자신과 서버 자료는 뺌
        hash_update($h, $f . "\0" . hash_file('sha256', "$root/$f") . "\n");
    }
    preg_match('/mrs-shell-v(\d+(?:\.\d+){0,2})/', (string)@file_get_contents("$root/mrs/sw.js"), $m);
    return ['cache' => mrs_ver_norm($m[1] ?? '0'), 'hash' => hash_final($h)];
}
/* 예전 기록(번호 하나 N)은 1.0.N 으로 읽음 */
function mrs_ver_norm($v) { $v = (string)$v; return strpos($v, '.') === false ? '1.0.' . (int)$v : $v; }
function mrs_version_lock() { $j = json_decode((string)@file_get_contents(__DIR__ . '/version_lock.json'), true); $j = is_array($j) ? $j : ['cache' => '0', 'hash' => '']; $j['cache'] = mrs_ver_norm($j['cache'] ?? '0'); return $j; }
/* 시험이 쓰는 판정: [통과 여부, 실패했을 때 할 일] */
function mrs_version_check($root) {
    $now = mrs_version_now($root); if (!$now) return [true, 'git 없음: 확인 건너뜀'];
    $lock = mrs_version_lock();
    if ($now['hash'] === $lock['hash']) return [version_compare($now['cache'], $lock['cache'], '=='), "파일은 그대로인데 번호가 기록({$lock['cache']})과 다름({$now['cache']}): php tests/mrs/version_lock.php 로 다시 기록"];
    if (version_compare($now['cache'], $lock['cache'], '<=')) return [false, "mrs/ 파일을 고쳤는데 버전 번호가 그대로({$now['cache']}): mrs/sw.js 의 mrs-shell-v 버전을 올린 뒤 php tests/mrs/version_lock.php"];
    return [false, "번호는 올렸음({$lock['cache']} → {$now['cache']}): php tests/mrs/version_lock.php 로 기록을 남기세요"];
}
if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $root = dirname(__DIR__, 2); $now = mrs_version_now($root); $lock = mrs_version_lock();
    if (!$now) { fwrite(STDERR, "git 으로 파일 목록을 얻지 못했습니다.\n"); exit(1); }
    if ($now['hash'] !== $lock['hash'] && version_compare($now['cache'], $lock['cache'], '<=')) { fwrite(STDERR, "mrs/ 파일이 바뀌었습니다. 먼저 mrs/sw.js 의 번호({$now['cache']})를 올리세요.\n"); exit(1); }
    file_put_contents(__DIR__ . '/version_lock.json', json_encode($now + ['note' => '손으로 고치지 않습니다. php tests/mrs/version_lock.php 가 씁니다.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    echo "기록함: 버전 {$now['cache']}\n";
}
