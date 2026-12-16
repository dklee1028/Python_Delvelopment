<?php
date_default_timezone_set('Asia/Seoul'); // MRS(api/lib.php)와 같은 시간대로 맞춤
/* MRS 전 과정 회귀 시험의 도구 — 시험 사이트를 임시 폴더에 새로 깔고(SQLite), 실제 API 를 불러 확인합니다.
   운영 서버·운영 DB 는 건드리지 않습니다. 시험이 끝나면 임시 폴더를 지웁니다.
   가짜 로그는 여기서 만들어 씁니다 (고객 실제 로그는 저장소에 넣지 않습니다). */

$E2E = ['fail' => 0, 'n' => 0, 'jar' => [], 'base' => '', 'dir' => '', 'proc' => null, 'failed' => []];

function e2e_start() {
    global $E2E;
    $src = dirname(__DIR__, 2) . '/mrs';
    $dir = sys_get_temp_dir() . '/mrs_e2e_' . bin2hex(random_bytes(4));
    mkdir("$dir/mrs", 0700, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($src));
        if (preg_match('#^/(data|config\.php)#', $rel)) continue; // 개발 중 생긴 설정·자료는 가져가지 않음
        if ($f->isDir()) @mkdir("$dir/mrs$rel", 0700, true); else copy($f->getPathname(), "$dir/mrs$rel");
    }
    // 가짜 Claude API (e2e_ai.php). 키를 넣은 시험에서만 쓰임 — 진짜 Anthropic 으로는 아무것도 보내지 않음
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $aport = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
    $E2E['aidir'] = "$dir/ai"; mkdir($E2E['aidir'], 0700, true);
    $E2E['ai'] = proc_open([PHP_BINARY, '-S', "127.0.0.1:$aport", __DIR__ . '/e2e_ai.php'], [['pipe', 'r'], ['file', "$dir/ai.log", 'w'], ['file', "$dir/ai.log", 'a']], $apipes, $dir, ['AI_MOCK_DIR' => $E2E['aidir']] + getenv());
    for ($i = 0; $i < 50; $i++) { usleep(100000); if (@fsockopen('127.0.0.1', $aport, $en, $es, 0.2)) break; }
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
    $E2E['proc'] = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=80M', '-S', "127.0.0.1:$port", '-t', $dir], [['pipe', 'r'], ['file', "$dir/server.log", 'w'], ['file', "$dir/server.log", 'a']], $pipes, $dir, ['PHP_CLI_SERVER_WORKERS' => '1', 'MRS_ANTHROPIC_URL' => "http://127.0.0.1:$aport"] + getenv());
    $E2E['dir'] = $dir; $E2E['base'] = "http://127.0.0.1:$port/mrs/";
    for ($i = 0; $i < 50; $i++) { usleep(100000); if (@fsockopen('127.0.0.1', $port, $en, $es, 0.2)) break; }
    register_shutdown_function('e2e_stop');
    // 설치 (SQLite). 관리자 계정 admin
    $ch = curl_init($E2E['base'] . 'install.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['driver' => 'sqlite', 'admin_id' => 'admin', 'admin_name' => '관리자', 'admin_pw' => E2E_PW, 'admin_email' => ''])]);
    $html = (string)curl_exec($ch); curl_close($ch);
    if (!is_file("$dir/mrs/config.php")) { echo "설치 실패\n" . strip_tags($html) . "\n"; exit(2); }
}
/* 가짜 Claude API 의 답을 정함: 글 하나면 매번 그 답, 목록이면 차례로 한 번씩 */
function ai_reply($texts) { global $E2E; foreach (glob($E2E['aidir'] . '/reply*.txt') ?: [] as $f) unlink($f); if (is_string($texts)) { file_put_contents($E2E['aidir'] . '/reply.txt', $texts); return; } foreach (array_values($texts) as $i => $t) file_put_contents(sprintf('%s/reply%03d.txt', $E2E['aidir'], $i + 1), $t); }
function ai_none() { global $E2E; foreach (glob($E2E['aidir'] . '/reply*.txt') ?: [] as $f) unlink($f); }
/* 가짜 Claude API 가 받은 요청들 [['kinds' => ['image:image/png', 'text'], 'key', 'system']] 을 읽고 비움 */
function ai_reqs() { global $E2E; $f = $E2E['aidir'] . '/req.jsonl'; $o = array_map(function ($l) { return json_decode($l, true); }, array_filter(explode("\n", (string)@file_get_contents($f)))); @unlink($f); return $o; }
function ai_on() { return put('settings', ['values' => ['anthropic_key' => 'sk-ant-test0000000000000000000000000']]); }
function ai_off() { return put('settings', ['values' => [], 'clear' => ['anthropic_key']]); }
/* 가짜 메일 서버를 띄우고 MRS 가 그리로 보내게 설정합니다. 받은 메일은 mails() 로 읽습니다 */
function mail_on() {
    global $E2E;
    if (empty($E2E['smtp'])) {
        $sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
        $E2E['maildir'] = $E2E['dir'] . '/mail'; $E2E['smtp_port'] = $port;
        $E2E['smtp'] = proc_open([PHP_BINARY, __DIR__ . '/e2e_smtp.php', (string)$port, $E2E['maildir']], [['pipe', 'r'], ['file', $E2E['dir'] . '/smtp.log', 'w'], ['file', $E2E['dir'] . '/smtp.log', 'a']], $pipes);
        for ($i = 0; $i < 50; $i++) { usleep(100000); if ($f = @fsockopen('127.0.0.1', $port, $en, $es, 0.2)) { fwrite($f, "QUIT\r\n"); fclose($f); break; } }
    }
    return put('settings', ['values' => ['mail_method' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => $E2E['smtp_port'], 'smtp_security' => 'none', 'mail_from' => 'mrs@example.com', 'mail_from_name' => 'MRS 시험', 'company_name' => 'DATANEX']]);
}
function mail_off() { return put('settings', ['values' => ['smtp_host' => '']]); }
/* 받은 메일 목록: 각 메일은 [to 줄들, 제목, 원문] */
function mails() {
    global $E2E; $o = [];
    foreach (glob(($E2E['maildir'] ?? '/nonexistent') . '/*.eml') ?: [] as $f) {
        $raw = (string)file_get_contents($f); $subj = '';
        if (preg_match('/^Subject: (.*(?:\r?\n[ \t].*)*)/mi', $raw, $m)) $subj = function_exists('iconv_mime_decode') ? (string)@iconv_mime_decode(preg_replace('/\r?\n[ \t]/', ' ', $m[1]), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $m[1];
        preg_match_all('/^RCPT TO:<([^>]+)>/mi', $raw, $rc);
        $o[] = ['to' => $rc[1], 'subject' => $subj, 'raw' => $raw, 'attach' => preg_match_all('/Content-Disposition: attachment/i', $raw)];
    }
    return $o;
}
function e2e_stop() {
    global $E2E; if (!$E2E['proc']) return;
    if (!empty($E2E['smtp'])) { @proc_terminate($E2E['smtp']); @proc_close($E2E['smtp']); $E2E['smtp'] = null; }
    if (!empty($E2E['ai'])) { @proc_terminate($E2E['ai']); @proc_close($E2E['ai']); $E2E['ai'] = null; }
    @proc_terminate($E2E['proc']); @proc_close($E2E['proc']); $E2E['proc'] = null;
    if (getenv('E2E_KEEP')) { echo "임시 사이트를 남겼습니다: {$E2E['dir']}\n"; return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($E2E['dir'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($E2E['dir']);
}
const E2E_PW = 'Test!2345678';

/* API 호출. $as = 누구로 부를지(로그인한 이름). 돌려주는 값: [HTTP 코드, 풀어 낸 JSON 또는 원문, 응답 머리] */
function call($method, $path, $body = null, $as = 'admin', $files = null) {
    global $E2E;
    $q = ''; if (($i = strpos($path, '?')) !== false) { $q = '&' . substr($path, $i + 1); $path = substr($path, 0, $i); }
    $ch = curl_init($E2E['base'] . 'api/index.php?p=' . $path . $q);
    $jar = $E2E['dir'] . "/jar_$as.txt"; $h = ['Accept-Encoding: identity'];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120];
    if ($method !== 'GET') {
        $h[] = 'X-MRS: 1'; $h[] = 'X-HTTP-Method-Override: ' . $method; $o[CURLOPT_POST] = true;
        if ($files !== null) { $o[CURLOPT_POSTFIELDS] = $files + (array)$body; }
        else { $o[CURLOPT_POSTFIELDS] = json_encode($body ?? new stdClass(), JSON_UNESCAPED_UNICODE); $h[] = 'Content-Type: application/json'; }
    }
    $o[CURLOPT_HTTPHEADER] = $h; curl_setopt_array($ch, $o);
    $res = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $head = substr($res, 0, $hs); $raw = substr($res, $hs); $j = json_decode($raw, true);
    return [$code, $j === null ? $raw : $j, $head];
}
function get($p, $as = 'admin') { return call('GET', $p, null, $as); }
function post($p, $b = [], $as = 'admin') { return call('POST', $p, $b, $as); }
function put($p, $b = [], $as = 'admin') { return call('PUT', $p, $b, $as); }
function del($p, $b = [], $as = 'admin') { return call('DELETE', $p, $b, $as); }
function upload($p, $fields, $name, $data, $as = 'admin', $field = 'files[]') {
    global $E2E; $tmp = $E2E['dir'] . '/up_' . bin2hex(random_bytes(4)); file_put_contents($tmp, $data);
    $r = call('POST', $p, $fields, $as, [$field => new CURLFile($tmp, 'application/octet-stream', $name)]); @unlink($tmp); return $r;
}
function page($rel) { global $E2E; $ch = curl_init($E2E['base'] . $rel); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]); $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return [$c, $r]; }
function login($user, $pw = E2E_PW) { return call('POST', 'auth/login', ['username' => $user, 'password' => $pw], $user); }
function detail($r) { return is_array($r[1]) ? (string)($r[1]['detail'] ?? '') : ''; }

function section($t) { echo "\n[$t]\n"; }
/* 확인 한 건. $why = 누가 언제 요청한 것인지(실패했을 때 무엇이 깨졌는지 알 수 있게) */
function ok($name, $cond, $info = '') {
    global $E2E; $E2E['n']++;
    if ($cond) { echo "  ok   $name\n"; return true; }
    $E2E['fail']++; $E2E['failed'][] = $name;
    echo "  FAIL $name" . ($info !== '' ? "\n       " . (is_string($info) ? $info : json_encode($info, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)) : '') . "\n"; return false;
}
function eq($name, $got, $want) { return ok($name, $got === $want, '기대: ' . json_encode($want, JSON_UNESCAPED_UNICODE) . ' / 실제: ' . mb_substr((string)json_encode($got, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 600)); }
function has($name, $text, $needle) { return ok($name, is_string($text) && mb_strpos($text, $needle) !== false, "찾는 글: $needle / 실제 앞부분: " . mb_substr(is_string($text) ? $text : json_encode($text, JSON_UNESCAPED_UNICODE), 0, 300)); }
function hasnt($name, $text, $needle) { return ok($name, is_string($text) && mb_strpos($text, $needle) === false, "있으면 안 되는 글: $needle"); }
function e2e_done() {
    global $E2E; echo "\n{$E2E['n']} 개 중 " . ($E2E['n'] - $E2E['fail']) . " 개 통과" . ($E2E['fail'] ? ", {$E2E['fail']} 개 실패\n" : "\n");
    foreach ($E2E['failed'] as $f) echo "  - $f\n";
    exit($E2E['fail'] ? 1 : 0);
}

/* 만든 파일(PPT·엑셀·PDF) 안의 글자를 꺼냅니다 */
function file_bytes($rid, $fid, $as = 'admin') { return call('GET', "reports/$rid/files/$fid", null, $as)[1]; }
function zip_text($bytes) {
    global $E2E; $tmp = $E2E['dir'] . '/z_' . bin2hex(random_bytes(4)); file_put_contents($tmp, is_string($bytes) ? $bytes : ''); $z = new ZipArchive(); $t = '';
    if ($z->open($tmp) === true) { for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); if (preg_match('/\.(xml|rels)$/', $n)) $t .= ' ' . html_entity_decode(strip_tags(str_replace(['</a:p>', '</a:t>', '</t>', '</c>', '</row>', '</w:p>'], ' ', (string)$z->getFromIndex($i))), ENT_QUOTES | ENT_XML1, 'UTF-8'); } $z->close(); }
    @unlink($tmp); return $t;
}
/* PDF 글자: pdftotext 가 있으면 그것으로, 없으면 null (그 확인은 건너뜀) */
function pdf_text($bytes) {
    global $E2E; if (!is_string($bytes) || strncmp($bytes, '%PDF', 4) !== 0) return '';
    $bin = trim((string)@shell_exec('command -v pdftotext 2>/dev/null')); if ($bin === '') return null;
    $tmp = $E2E['dir'] . '/p_' . bin2hex(random_bytes(4)) . '.pdf'; file_put_contents($tmp, $bytes);
    $t = (string)shell_exec(escapeshellarg($bin) . ' -layout ' . escapeshellarg($tmp) . ' - 2>/dev/null'); @unlink($tmp); return $t;
}
function squash($s) { return preg_replace('/\s+/u', ' ', (string)$s); }

/* ───────── 가짜 cDOT 로그 ─────────
   o: name(클러스터), os(또는 [노드1, 노드2]), serials[2], used(aggr1 사용률 %), date('Wed Aug 14 15:07:55 2024' 꼴, '' 이면 날짜 없음),
      putty('2025.08.12 20:39:53' 꼴 머리), down(Down 포트 수), spare(스페어 디스크 수), root(루트 애그리거트 이름 틀), alert(EMERGENCY 이벤트 넣기) */
function fx_raid_hdr() { return "      RAID Disk\tDevice  \tHA  SHELF BAY CHAN Pool Type  RPM  Used (MB/blks)    Phys (MB/blks)\n      ---------\t------  \t------------- ---- ---- ---- ----- --------------    --------------"; }
function fx_raid_row($role, $dev, $shelf, $bay) { return "      $role \t$dev \t0b    $shelf   $bay   SA:B   0  FSAS  7200 3807816/7798408704 3815447/7814037168 "; }
function fx_log($o = []) {
    $o += ['name' => 'TESTA', 'os' => '9.13.1P10', 'serials' => ['952200000111', '952200000222'], 'used' => 60, 'date' => 'Wed Aug 14 15:07:55 2024', 'putty' => '', 'down' => 0, 'spare' => 1, 'data' => 8, 'alert' => false, 'model' => 'FAS2720'];
    $n = $o['name']; $n1 = "$n-01"; $n2 = "$n-02"; $os = (array)$o['os']; $os1 = $os[0]; $os2 = $os[1] ?? $os[0]; $P = "$n::*> ";
    $size = 100; $avail = round($size * (100 - $o['used']) / 100, 2);
    $t = $o['putty'] !== '' ? "=~=~=~=~=~=~=~=~=~=~=~= PuTTY log {$o['putty']} =~=~=~=~=~=~=~=~=~=~=~=\n" : '';
    $t .= "{$P}rows 0\n\n{$P}cluster show\nNode                 Health  Eligibility   Epsilon\n-------------------- ------- ------------  ------------\n" . sprintf("%-20s true    true          false\n%-20s true    true          false\n", $n1, $n2) . "2 entries were displayed.\n\n";
    $t .= "{$P}node show\nNode      Health Eligibility Uptime        Model       Owner    Location\n--------- ------ ----------- ------------- ----------- -------- ---------------\n$n1 true true        25 days 20:15 {$o['model']}\n$n2 true true        25 days 20:41 {$o['model']}\n2 entries were displayed.\n\n";
    $t .= "{$P}storage failover show\n                              Takeover\nNode           Partner        Possible State Description\n-------------- -------------- -------- -------------------------------------\n" . sprintf("%-14s %-14s true     Connected to %s\n%-14s %-14s true     Connected to %s\n", $n1, $n2, $n2, $n2, $n1, $n1) . "2 entries were displayed.\n\n";
    if ($o['alert']) $t .= "{$P}event log show\nTime                Node             Severity      Event\n------------------- ---------------- ------------- ---------------------------\n8/14/2024 10:00:00  $n1      EMERGENCY     callhome.battery.low: Call home for BATTERY LOW.\n1 entries were displayed.\n\n";
    $t .= "{$P}aggr show\n\nAggregate     Size Available Used% State   #Vols  Nodes            RAID Status\n--------- -------- --------- ----- ------- ------ ---------------- ------------\n"
        . sprintf("aggr1     %7.2fTB  %7.2fTB  %3d%% online       2 %-16s raid_dp,\n                                                                   normal\n", $size, $avail, $o['used'], $n1)
        . "aggr0_{$n}_01 3.10TB 154.1GB 95% online     1 $n1      raid_dp,\n                                                                   normal\naggr0_{$n}_02 3.10TB 154.1GB 95% online     1 $n2      raid_dp,\n                                                                   normal\n3 entries were displayed.\n\n";
    $t .= "{$P}vol show\nVserver   Volume       Aggregate    State      Type       Size  Available Used%\n--------- ------------ ------------ ---------- ---- ---------- ---------- -----\n$n1 vol0       aggr0_{$n}_01 online RW      2.94TB     2.74TB    1%\n$n2 vol0       aggr0_{$n}_02 online RW      2.94TB     2.74TB    1%\nsvm01     data01       aggr1        online     RW         30TB    10.33TB   63%\nsvm01     svm01_root   aggr1        online     RW          1GB    971.5MB    0%\n4 entries were displayed.\n\n";
    $ports = ''; foreach (['e0a' => 'up', 'e0b' => 'up', 'e0c' => $o['down'] > 0 ? 'down' : 'up', 'e0d' => $o['down'] > 1 ? 'down' : 'up'] as $p => $st) $ports .= sprintf("%-9s Default      Default          %-4s 1500  auto/%-5s %-8s false\n", $p, $st, $st === 'up' ? '10000' : '-', $st === 'up' ? 'healthy' : '-');
    $t .= "{$P}net port show\n  (network port show)\n\nNode: $n1\n                                                                       Ignore\n                                                  Speed(Mbps) Health   Health\nPort      IPspace      Broadcast Domain Link MTU  Admin/Oper  Status   Status\n--------- ------------ ---------------- ---- ---- ----------- -------- ------\n$ports\n";
    $t .= "{$P}version\nNetApp Release $os1: Wed Jun 19 12:23:45 UTC 2024\n\n";
    if ($o['date'] !== '') $t .= "{$P}date\nNode      Date                     Time zone\n--------- ------------------------ -------------------------\n$n1\n          {$o['date']} Asia/Seoul\n$n2\n          {$o['date']} Asia/Seoul\n2 entries were displayed.\n\n";
    $t .= "{$P}run -node * sysconfig -a\n2 entries were acted on.\n\nNode: $n1\n\tNetApp Release $os1: Wed Jun 19 08:23:45 EDT 2024\n\tSystem ID: 0538262452 ($n1); partner ID: 0538262445 ($n2)\n\tSystem Serial Number: {$o['serials'][0]} ($n1)\n\tSystem Rev: E2\n\nNode: $n2\n\tNetApp Release $os2: Wed Jun 19 08:23:45 EDT 2024\n\tSystem ID: 0538262445 ($n2); partner ID: 0538262452 ($n1)\n\tSystem Serial Number: {$o['serials'][1]} ($n2)\n\tSystem Rev: E2\n\n";
    $t .= "{$P}run -node * vol status -r\n2 entries were acted on.\n\n";
    foreach ([[$n1, '01', '0a.00.'], [$n2, '02', '0a.01.']] as [$node, $sfx, $dev]) {
        $t .= "Node: $node\nAggregate aggr0_{$n}_$sfx (online, raid_dp) (block checksums)\n  Plex /aggr0_{$n}_$sfx/plex0 (online, normal, active, pool0)\n    RAID group /aggr0_{$n}_$sfx/plex0/rg0 (normal, block checksums)\n\n" . fx_raid_hdr() . "\n";
        $shelf = $sfx === '01' ? 0 : 1; $b = 0;
        foreach (['dparity', 'parity ', 'data   '] as $role) { $t .= fx_raid_row($role, $dev . $b, $shelf, $b) . "\n"; $b++; }
        if ($sfx === '01') { $t .= "\nAggregate aggr1 (online, raid_dp) (block checksums)\n  Plex /aggr1/plex0 (online, normal, active, pool0)\n    RAID group /aggr1/plex0/rg0 (normal, block checksums)\n\n" . fx_raid_hdr() . "\n"; for ($i = 0; $i < $o['data']; $i++) { $t .= fx_raid_row($i < 2 ? 'parity ' : 'data   ', $dev . $b, $shelf, $b) . "\n"; $b++; } }
        $t .= "\nPool0 spare disks\n\n" . fx_raid_hdr() . "\nSpare disks for block checksum\n";
        if ($sfx === '01') for ($i = 0; $i < $o['spare']; $i++) { $t .= fx_raid_row('spare  ', $dev . $b, $shelf, $b) . "\n"; $b++; }
        $t .= "\n";
    }
    return str_replace("\n", "\r\n", $t);
}
/* 작은 PNG (사진·서명·스캔 올리기 시험용) */
function fx_png($w = 40, $h = 20) { if (!function_exists('imagecreatetruecolor')) return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='); /* gd 없는 PC: 1x1 그림 */ $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255)); imageline($im, 2, 2, $w - 3, $h - 3, imagecolorallocate($im, 0, 0, 0)); ob_start(); imagepng($im); $d = ob_get_clean(); imagedestroy($im); return $d; }

/* 고객 서명 페이지(sign.php): 로그인 없이 토큰으로만. $body 가 있으면 서명 제출(POST) */
function sign_page_call($token, $body = null, $file = '') {
    global $E2E; $ch = curl_init($E2E['base'] . 'sign.php?t=' . rawurlencode($token) . ($file !== '' ? '&f=1&kind=' . $file : ''));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60];
    if ($body !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_HTTPHEADER] = ['X-MRS: 1', 'Content-Type: text/plain']; $o[CURLOPT_POSTFIELDS] = 'b64:' . base64_encode(json_encode($body, JSON_UNESCAPED_UNICODE)); }
    curl_setopt_array($ch, $o); $raw = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); $j = json_decode($raw, true);
    return [$c, $j === null ? $raw : $j];
}

/* 화면 글 확인용: 화면 스크립트(assets/js)를 index.php 의 $JS 순서대로 이어 붙인 것 */
function ui_src() {
    global $E2E; static $s = null; if ($s !== null) return $s; $root = $E2E['dir'] . '/mrs'; $s = '';
    if (preg_match('/\$JS = \[([^\]]+)\];/', (string)file_get_contents("$root/index.php"), $m)) foreach (explode(',', $m[1]) as $j) $s .= (string)@file_get_contents("$root/assets/js/" . trim($j, " '\"\n") . '.js') . "\n";
    return $s;
}

/* ───────── 원본 그대로 채우기 시험용 양식 파일 (2026-12-11) ─────────
   고객이 쓰던 양식처럼: 이름표 옆에 견본 값, 견본 줄이 든 목록 표, □ 점검 칸, 의견 칸, 그리고 값과 상관없는 고정 글·그림 파일 */
function fx_zip($parts) { global $E2E; $tmp = $E2E['dir'] . '/fx_' . bin2hex(random_bytes(4)); $z = new ZipArchive(); $z->open($tmp, ZipArchive::CREATE); foreach ($parts as $n => $x) $z->addFromString($n, $x); $z->close(); $b = file_get_contents($tmp); @unlink($tmp); return $b; }
function zip_part($bytes, $name) { global $E2E; $tmp = $E2E['dir'] . '/zp_' . bin2hex(random_bytes(4)); file_put_contents($tmp, is_string($bytes) ? $bytes : ''); $z = new ZipArchive(); $x = null; if ($z->open($tmp) === true) { $x = $z->getFromName($name); $z->close(); } @unlink($tmp); return $x === false ? null : $x; }
function zip_names($bytes) { global $E2E; $tmp = $E2E['dir'] . '/zn_' . bin2hex(random_bytes(4)); file_put_contents($tmp, is_string($bytes) ? $bytes : ''); $z = new ZipArchive(); $o = []; if ($z->open($tmp) === true) { for ($i = 0; $i < $z->numFiles; $i++) $o[] = $z->getNameIndex($i); $z->close(); } @unlink($tmp); return $o; }
/* ───────── PDF 양식 시험용 파일 (2026-12-11 "어떠한 형태의 고객양식을 넣어도 그대로 생성") ─────────
   워드에서 PDF 로 저장한 고객 양식처럼: 표지, 점검 이력 표(지난 줄 3개), 장비마다 한 쪽(스펙·점검 사항·AGGR 목록·LUN 표·의견) × 2대. 값은 모두 지어낸 견본입니다 */
function pdf_words($bytes) { global $E2E; if (!is_string($bytes) || strncmp($bytes, '%PDF', 4)) return ''; $d = $E2E['dir'] . '/pw_' . bin2hex(random_bytes(4)); @mkdir($d); $L = lf_from_pdf($bytes, $d); $o = [];
    foreach ($L['pages'] as $i => $P) { $o[] = '<쪽' . ($i + 1) . '>'; foreach ($P['items'] as $it) { if ($it['t'] === 'txt') $o[] = $it['tx']; elseif ($it['t'] === 'tbl') foreach ($it['cells'] as $c) if ($c['tx'] !== '') $o[] = $c['tx']; } } return squash(implode(' ', $o)); }
function fx_scan_pdf() { // 글자 정보가 없는 PDF (스캔본처럼 빈 쪽 하나)
    $o = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>", "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>", "<< /Length 20 >>\nstream\n0 0 595 842 re f    \nendstream"];
    $b = "%PDF-1.4\n"; $off = []; foreach ($o as $i => $x) { $off[] = strlen($b); $b .= ($i + 1) . " 0 obj\n$x\nendobj\n"; } $xr = strlen($b); $b .= "xref\n0 5\n0000000000 65535 f \n"; foreach ($off as $f) $b .= sprintf("%010d 00000 n \n", $f);
    return $b . "trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n$xr\n%%EOF\n";
}
function fx_form_pdf() {
    global $E2E; $R = dirname(__DIR__, 2) . '/mrs/api/inc/';
    if (!function_exists('lf_pdf')) foreach (['pdf_read', 'pptx_kit', 'pdf', 'xlsx', 'layout_form'] as $f) require_once $R . $f . '.php';
    $txt = function ($x, $y, $w, $t, $sz = 10, $b = 0, $co = '000000', $fix = 0) { return ['t' => 'txt', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $sz * 1.25, 'tx' => $t, 'sz' => $sz, 'b' => $b, 'co' => $co, 'al' => 'l'] + ($fix ? ['fix' => 1] : []); };
    $tbl = function ($x, $y0, $rows) { $ys = [$y0]; $cells = [];
        foreach ($rows as $r => $row) { $ys[] = $y0 + 16 * ($r + 1); $c = 0;
            foreach ($row as $cell) { [$t, $cs, $bg, $b] = (array)$cell + [1 => 1, 2 => '', 3 => 0]; $cells[] = ['r' => $r, 'c' => $c, 'rs' => 1, 'cs' => $cs, 'tx' => $t, 'bd' => [1, 1, 1, 1], 'sz' => 9, 'b' => $b, 'co' => '000000', 'al' => $b ? 'l' : 'c', 'va' => 'm', 'lh' => 0, 'pad' => 5, 'bg' => $bg]; $c += $cs; } }
        return ['t' => 'tbl', 'x' => $x, 'y' => $ys, 'cells' => $cells, 'bc' => '000000', 'bw' => 0.5]; };
    $T = function ($t, $cs) { return [$t, $cs, 'C6D9F1', 1]; }; $H = function ($t) { return [$t, 1, 'D9D9D9', 1]; }; $K = function ($t) { return [$t, 1, 'F2F2F2', 1]; };
    $frame = function ($n) use ($txt) { return [['t' => 'rect', 'x' => 15, 'y' => 21, 'w' => 564, 'h' => 798, 'fill' => '', 'stroke' => '948A54', 'lw' => 2, 'fix' => 1], $txt(36, 38, 200, '양식고정문구 PD-55 점검 보고서', 10, 0, '4F81BD', 1), ['t' => 'line', 'x0' => 42, 'y0' => 786, 'x1' => 565, 'y1' => 786, 'co' => '000000', 'w' => 0.5, 'fix' => 1], $txt(430, 794, 80, '견본점검회사 |', 10, 0, '000000', 1), $txt(520, 794, 10, (string)$n, 10, 0, '000000', 1)]; };
    $X4 = [36, 130, 290, 380, 559]; $pages = []; $D = function ($m) { return date('Y-m-d', strtotime(date('Y-m-15') . " -$m months")); }; // 이력 날짜는 늘 최근 1년 안 (이력은 3년치만 보이므로)
    $pages[] = ['w' => 595.32, 'h' => 841.92, 'items' => [$txt(170, 150, 270, '정기점검 보고서', 30, 1, '595959'), $txt(190, 230, 250, '[견본고객사]', 26, 1, '215868'), $txt(230, 600, 180, '견본점검회사', 16, 1)]];
    $pages[] = ['w' => 595.32, 'h' => 841.92, 'items' => array_merge($frame(2), [$txt(250, 68, 100, '- 점검 이력 -', 14, 1),
        $tbl([58, 148, 236, 318, 537], 104, [[$H('제품'), $H('일자'), $H('작업자'), $H('작업내용')], ['스토리지', $D(10), '김견본', '견본 정기점검 가'], ['스토리지', $D(9), '김견본', '견본 정기점검 나'], ['스토리지', $D(8), '박견본', '견본 정기점검 다']]),
        $tbl([286, 419, 559], 660, [[$K('확인자'), $K('작업자')], ['', '']])])];
    foreach ([['PDMODEL-A', 'pdhost-01', 'SN700001', '9.1P1', '1.7 GHz', '64 GB', 'sampleaggr_a', '/vol/pd_a/lun1'], ['PDMODEL-B', 'pdhost-02', 'SN700002', '9.1P2', '2.1 GHz', '32 GB', 'sampleaggr_b', '/vol/pd_b/lun1']] as $i => [$mo, $ho, $sn, $os, $cpu, $mem, $ag, $lun])
        $pages[] = ['w' => 595.32, 'h' => 841.92, 'items' => array_merge($frame(3 + $i), [$txt(250, 68, 100, '- 점검 내용 -', 14, 1),
            $tbl($X4, 86, [[$T('1. 장비 스펙', 4)], [$K('모델명'), $mo, $K('CPU'), $cpu], [$K('호스트 네임'), $ho, $K('Memory'), $mem], [$K('시리얼 넘버'), $sn, $K('OS 버전'), $os]]),
            $tbl($X4, 170, [[$T('2. 점검 사항', 4)], [$K('전압'), '정상', $K('온도'), '정상'], [$K('파워서플라이'), '정상', $K('디스크 상태'), '정상']]),
            $tbl($X4, 240, [[$T('3. AGGR 전체 할당 용량 현황', 4)], [$H('AGGR 명'), $H('전체용량(GB)'), $H('할당 사용량(GB)'), $H('가용량(GB)')], [$ag . '1', '9791', '9291', '500'], [$ag . '2', '4000', '1000', '3000']]),
            $tbl($X4, 330, [[$T('4. LUN 현황', 4)], [$H('LUN 명'), $H('용량'), $H('LUN 상태'), $H('Mapping 상태')], [$lun, '700GB', 'Online', 'Mapped (견본APP)'], [str_replace('lun1', 'lun2', $lun), '300GB', 'Online', 'Mapped (견본DB)']]),
            $tbl([36, 559], 420, [[$T('5. 엔지니어 의견 및 작업내역', 1)], ['견본의견: 특이 사항 없음']])])];
    $p = $E2E['dir'] . '/fx_' . bin2hex(random_bytes(4)) . '.pdf'; lf_pdf(['v' => 3, 'lh' => 1.5, 'imgs' => [], 'pages' => $pages], $p); $b = file_get_contents($p); @unlink($p); return $b;
}
/* 로그 값 시험용 명령 출력 (2026-12-11 로그 값으로 고객 양식 채우기): network interface show · fcp adapter · sysstat -x · sysconfig -a 사양 · lun show · lun mapped show · license · cluster ha show */
function fx_lv_log($n, $o = []) {
    $o += ['cpu' => 23, 'ghz' => '2.4', 'mem' => '131072', 'lun' => true]; $P = "$n::*> "; $n1 = "$n-01"; $n2 = "$n-02";
    $t = "{$P}network interface show\n            Logical    Status     Network            Current       Current Is\nVserver     Interface  Admin/Oper Address/Mask       Node          Port    Home\n----------- ---------- ---------- ------------------ ------------- ------- ----\n"
        . "Cluster\n            {$n1}_clus1 up/up   169.254.1.1/16     $n1       e0a     true\n$n\n            cluster_mgmt up/up    172.16.1.80/24     $n1       e0M     true\n            {$n1}_mgmt1 up/up   172.16.1.81/24     $n1       e0M     true\n            {$n2}_mgmt1 up/up   172.16.1.83/24     $n2       e0M     true\n"
        . "svm_nas\n            nas1         up/up    10.10.10.111/22    $n1       e2a     true\n5 entries were displayed.\n\n";
    $t .= "{$P}network fcp adapter show -fields node,adapter,status-oper,data-link-rate\nnode    adapter status-oper data-link-rate\n------- ------- ----------- --------------\n$n1 1a      online      8\n$n2 1a      offline     0\n2 entries were displayed.\n\n";
    $t .= "{$P}system node run -node $n1 -command \"sysstat -x -c 3 1\"\n CPU    NFS   CIFS   HTTP   Total     Net   kB/s    Disk   kB/s    Tape   kB/s  Cache  Cache    CP  CP  Disk\n";
    foreach ([$o['cpu'], $o['cpu'] + 2, $o['cpu'] - 2] as $c) $t .= sprintf(" %2d%%    100      0      0     100   1000   2000   3000   4000      0      0   >60  100%%    0%%  -    15%%\n", $c);
    $t .= "\n{$P}system node run -node $n1 -command sysconfig -a\n\tSystem Serial Number: 952200000111 ($n1)\n\tslot 0: System Board {$o['ghz']} GHz (System Board XXXVIII F3)\n\t\tProcessors:         16\n\t\tProcessor type:     Intel(R) Xeon(R) CPU D-1587 @ {$o['ghz']}0GHz\n\t\tMemory Size:        {$o['mem']} MB\n\tslot 0: NVMEM\n\t\tMemory Size:        8190 MB\n\n";
    if ($o['lun']) $t .= "{$P}lun show\nVserver   Path                            State   Mapped   Type        Size\n--------- ------------------------------- ------- -------- -------- --------\nsvm1      /vol/lvdata/lunA                online  mapped   linux       700GB\nsvm1      /vol/lvdata/lunB                offline unmapped linux        10GB\n2 entries were displayed.\n\n"
        . "{$P}lun mapped show\nVserver    Path                                      Igroup   LUN ID  Protocol\n---------- ----------------------------------------  -------  ------  --------\nsvm1       /vol/lvdata/lunA                          APPGRP        0  fcp\n\n";
    $t .= "{$P}system license show\nSerial Number: 1-80-000008\nOwner: $n\nPackage           Type     Description           Expiration\n----------------- -------- --------------------- -------------------\nNFS               license  NFS License           -\nFCP               license  FCP License           -\n\n{$P}cluster ha show\nHigh Availability Configured: true\n\n";
    return str_replace("\n", "\r\n", $t);
}
/* AGGR 실 사용 · 스냅미러 · 볼륨 스냅샷·용도 시험용 명령 출력 (2026-12-17 사용자 "aggr show -instance · snapmirror 관련 명령 · snapshot 과 vol status 를 참조"): aggr show -instance · df -g · snapmirror show -instance · job schedule show. 값은 지어낸 견본 */
function fx_sm_log($n, $o = []) {
    $o += ['sm' => true, 'phys2' => '753GB']; $P = "$n::*> "; $n1 = "$n-01";
    $t = "{$P}aggr show -instance\n\n                                         Aggregate: aggr0_{$n}_01\n                                      Storage Type: hdd\n                                         Owner Name: $n1\n                                              Size: 753GB\n                                         Used Size: 700GB\n                           Total Physical Used Size: {$o['phys2']}\n\n"
        . "                                         Aggregate: aggr1_sm\n                                         Owner Name: $n1\n                                              Size: 9.56TB\n                                         Used Size: 8.21TB\n                           Total Physical Used Size: 5.37TB\n2 entries were displayed.\n\n";
    $t .= "{$P}df -g\nFilesystem               total       used      avail capacity  Mounted on                 Vserver\n/vol/smdata/             500GB      300GB      200GB      60%  /smdata                    svm_sm\n/vol/smdata/.snapshot     26GB       17GB        9GB      65%  /smdata/.snapshot          svm_sm\n"
        . "/vol/lvdata/             800GB      710GB       90GB      89%  ---                        svm1\n/vol/lvdata/.snapshot     40GB        2GB       38GB       5%  ---                        svm1\n4 entries were displayed.\n\n";
    if ($o['sm']) $t .= "{$P}snapmirror show -instance\n\n                                  Source Path: svm_sm:smdata\n                             Destination Path: svm_dr:smdata_dst\n                            Relationship Type: XDP\n                       SnapMirror Schedule: smdaily\n                                 Mirror State: Snapmirrored\n                          Relationship Status: Idle\n                                      Healthy: true\n                                     Lag Time: 9:12:00\n\n";
    $t .= "{$P}job schedule show\nName                Type      Description\n------------------- --------- -----------------------------------------------------\nsmdaily             cron      @1:00\nhourly              cron      @:05\nweekly              cron      Sun@0:15\n3 entries were displayed.\n\n";
    return str_replace("\n", "\r\n", $t);
}
/* ② 스캔·사진 양식 시험: 종이 양식을 찍은 사진(PNG, 오른쪽 위에 파란 로고), 그 사진을 JPEG 로 담은 스캔 PDF(글 정보 없음) */
function fx_scan_png($w = 1190, $h = 1684) {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255)); $k = imagecolorallocate($im, 0, 0, 0);
    imagefilledrectangle($im, (int)($w * 0.8), (int)($h * 0.02), (int)($w * 0.95), (int)($h * 0.07), imagecolorallocate($im, 31, 78, 121)); // 로고 자리
    foreach ([100, 130, 160, 190, 220, 250, 280, 310, 340] as $y) imageline($im, (int)($w * 0.06), (int)($h * $y / 1000), (int)($w * 0.94), (int)($h * $y / 1000), $k);
    ob_start(); imagepng($im); $b = ob_get_clean(); imagedestroy($im); return $b;
}
function fx_scan_jpg_pdf() {
    $im = imagecreatefromstring(fx_scan_png(1190, 1684)); ob_start(); imagejpeg($im, null, 80); $j = ob_get_clean(); imagedestroy($im);
    $o = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>", "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /XObject << /Im0 5 0 R >> >> /Contents 4 0 R >>"];
    $c = "q 595.28 0 0 841.89 0 0 cm /Im0 Do Q"; $o[] = "<< /Length " . strlen($c) . " >>\nstream\n$c\nendstream";
    $o[] = "<< /Type /XObject /Subtype /Image /Width 1190 /Height 1684 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($j) . " >>\nstream\n$j\nendstream";
    $pdf = "%PDF-1.4\n"; $off = [];
    foreach ($o as $i => $x) { $off[] = strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n$x\nendobj\n"; }
    $xr = strlen($pdf); $pdf .= "xref\n0 " . (count($o) + 1) . "\n0000000000 65535 f \n"; foreach ($off as $q) $pdf .= sprintf("%010d 00000 n \n", $q);
    return $pdf . "trailer\n<< /Size " . (count($o) + 1) . " /Root 1 0 R >>\nstartxref\n$xr\n%%EOF\n";
}
/* 가짜 Claude 가 돌려줄 '읽은 양식' (쪽 너비·높이 0~1000): 제목, 장비 스펙·성능·Network 표, 로고, 서명(버려야 함), 쪽 전체 그림(버려야 함) */
function fx_vision_json($title = '사진양식 점검 보고서', $unread = ['1쪽 아래 손글씨 메모']) {
    $T = function ($r, $t) { return ['r' => $r, 'c' => 0, 'cs' => 4, 'tx' => $t, 'b' => true, 'bg' => 'C6D9F1', 'al' => 'l', 'sz' => 15]; };
    $row = function ($r, $a) { $o = []; foreach ($a as $c => $t) $o[] = ['r' => $r, 'c' => $c, 'tx' => $t, 'b' => $c % 2 === 0, 'bg' => $c % 2 === 0 ? 'F2F2F2' : '', 'al' => $c % 2 === 0 ? 'l' : 'c']; return $o; };
    $X = [60, 220, 490, 640, 940];
    $items = [['t' => 'txt', 'x' => 100, 'y' => 30, 'w' => 600, 'h' => 40, 'tx' => $title, 'sz' => 40, 'b' => true, 'co' => '1F4E79', 'al' => 'c'],
        ['t' => 'logo', 'x' => 800, 'y' => 20, 'w' => 150, 'h' => 50],
        ['t' => 'tbl', 'x' => $X, 'y' => [100, 130, 160, 190, 220], 'bc' => '000000', 'cells' => array_merge([$T(0, '1. 장비 스펙')], $row(1, ['모델명', 'VISMODEL-X', 'CPU', '9.9 GHz']), $row(2, ['시리얼 넘버', 'SNVIS001', 'Memory', '999 MB']), $row(3, ['OS 버전', '9.0', 'NVRAM', '1 MB']))],
        ['t' => 'tbl', 'x' => $X, 'y' => [250, 280, 310, 340], 'cells' => array_merge([$T(0, '2. 성능')], $row(1, ['CPU 사용률', '99%', '디스크 사용률', '98%']), $row(2, ['Latency', '9 ms', 'IOPS', '9999']))],
        ['t' => 'tbl', 'x' => [60, 200, 490, 640, 940], 'y' => [370, 400, 430, 460, 490], 'cells' => array_merge([$T(0, '3. Network 구성 · FC 구성')], [['r' => 1, 'c' => 0, 'tx' => 'Port', 'b' => true, 'bg' => 'D9D9D9'], ['r' => 1, 'c' => 1, 'tx' => 'IP', 'b' => true, 'bg' => 'D9D9D9'], ['r' => 1, 'c' => 2, 'tx' => 'Port', 'b' => true, 'bg' => 'D9D9D9'], ['r' => 1, 'c' => 3, 'tx' => 'Link상태', 'b' => true, 'bg' => 'D9D9D9']], [['r' => 2, 'c' => 0, 'tx' => 'e9z'], ['r' => 2, 'c' => 1, 'tx' => '9.9.9.9/24'], ['r' => 2, 'c' => 2, 'tx' => '9z'], ['r' => 2, 'c' => 3, 'tx' => 'UP(1Gb)'], ['r' => 3, 'c' => 0, 'tx' => 'e9y'], ['r' => 3, 'c' => 1, 'tx' => '9.9.9.8/24']])],
        ['t' => 'line', 'x0' => 60, 'y0' => 950, 'x1' => 940, 'y1' => 950, 'co' => '000000', 'w' => 1],
        ['t' => 'txt', 'x' => 60, 'y' => 960, 'w' => 300, 'h' => 15, 'tx' => '견본점검회사', 'sz' => 15, 'al' => 'l'],
        ['t' => 'logo', 'x' => 700, 'y' => 880, 'w' => 120, 'h' => 50, 'sig' => true],
        ['t' => 'img', 'x' => 0, 'y' => 0, 'w' => 1000, 'h' => 1000]];
    return "다음과 같이 읽었습니다.\n" . json_encode(['pages' => [['items' => $items]], 'unread' => $unread], JSON_UNESCAPED_UNICODE);
}
/* 로그 값 칸·표가 있는 PDF 양식 (표지 + 장비 쪽 하나): 사양·사용률 칸, Network 구성·FC 구성 표, 노드별 사용률 표 */
function fx_form_pdf_lv() {
    global $E2E; $R = dirname(__DIR__, 2) . '/mrs/api/inc/';
    if (!function_exists('lf_pdf')) foreach (['pdf_read', 'pptx_kit', 'pdf', 'xlsx', 'layout_form'] as $f) require_once $R . $f . '.php';
    $txt = function ($x, $y, $w, $t, $sz = 10, $b = 0) { return ['t' => 'txt', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $sz * 1.25, 'tx' => $t, 'sz' => $sz, 'b' => $b, 'co' => '000000', 'al' => 'l']; };
    $tbl = function ($x, $y0, $rows) { $ys = [$y0]; $cells = [];
        foreach ($rows as $r => $row) { $ys[] = $y0 + 16 * ($r + 1); $c = 0;
            foreach ($row as $cell) { [$t, $cs, $bg, $b] = (array)$cell + [1 => 1, 2 => '', 3 => 0]; $cells[] = ['r' => $r, 'c' => $c, 'rs' => 1, 'cs' => $cs, 'tx' => $t, 'bd' => [1, 1, 1, 1], 'sz' => 9, 'b' => $b, 'co' => '000000', 'al' => $b ? 'l' : 'c', 'va' => 'm', 'lh' => 0, 'pad' => 5, 'bg' => $bg]; $c += $cs; } }
        return ['t' => 'tbl', 'x' => $x, 'y' => $ys, 'cells' => $cells, 'bc' => '000000', 'bw' => 0.5]; };
    $T = function ($t, $cs) { return [$t, $cs, 'C6D9F1', 1]; }; $H = function ($t) { return [$t, 1, 'D9D9D9', 1]; }; $K = function ($t) { return [$t, 1, 'F2F2F2', 1]; };
    $X4 = [36, 130, 290, 380, 559];
    $pages = [['w' => 595.32, 'h' => 841.92, 'items' => [$txt(170, 150, 270, '로그값 점검 보고서', 24, 1), $txt(190, 230, 250, '[로그값고객]', 20, 1)]],
        ['w' => 595.32, 'h' => 841.92, 'items' => [$txt(250, 60, 100, '- 점검 내용 -', 14, 1),
            $tbl($X4, 86, [[$T('1. 장비 스펙', 4)], [$K('모델명'), 'LVMODEL-X', $K('CPU'), '9.9 GHz'], [$K('시리얼 넘버'), 'SNLV0001', $K('Memory'), '999 MB'], [$K('OS 버전'), '9.0', $K('NVRAM'), '1 MB']]),
            $tbl($X4, 170, [[$T('2. 성능', 4)], [$K('CPU 사용률'), '99%', $K('디스크 사용률'), '98%'], [$K('Latency'), '9 ms', $K('IOPS'), '9999']]),
            $tbl([36, 120, 290, 380, 559], 240, [[$T('3. Network 구성 · FC 구성', 4)], [$H('Port'), $H('IP'), $H('Port'), $H('Link상태')], ['e9z', '9.9.9.9/24', '9z', 'UP(1Gb)'], ['e9y', '9.9.9.8/24', '', '']]),
            $tbl($X4, 320, [[$T('4. 노드별 사용률', 4)], [$H('노드'), $H('CPU'), $H('Disk'), $H('Network')], ['견본노드', '1%', '1%', '1 Mb/s']]),
            $tbl($X4, 390, [[$T('5. LUN 현황', 4)], [$H('LUN 명'), $H('용량'), $H('LUN 상태'), $H('Mapping 상태')], ['/vol/sample/lun9', '9GB', 'Online', 'Mapped (견본)']])]]];
    $p = $E2E['dir'] . '/fx_' . bin2hex(random_bytes(4)) . '.pdf'; lf_pdf(['v' => 3, 'lh' => 1.5, 'imgs' => [], 'pages' => $pages], $p); $b = file_get_contents($p); @unlink($p); return $b;
}
/* AGGR 실 사용 · 볼륨 스냅샷·용도 · 스냅미러 상태 표가 있는 PDF 양식 (한국전기공사협회 양식의 표 머리글을 본뜸, 값은 지어낸 견본, 2026-12-17) */
function fx_form_pdf_sm() {
    global $E2E; $R = dirname(__DIR__, 2) . '/mrs/api/inc/';
    if (!function_exists('lf_pdf')) foreach (['pdf_read', 'pptx_kit', 'pdf', 'xlsx', 'layout_form'] as $f) require_once $R . $f . '.php';
    $txt = function ($x, $y, $w, $t, $sz = 10, $b = 0) { return ['t' => 'txt', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $sz * 1.25, 'tx' => $t, 'sz' => $sz, 'b' => $b, 'co' => '000000', 'al' => 'l']; };
    $tbl = function ($x, $y0, $rows) { $ys = [$y0]; $cells = [];
        foreach ($rows as $r => $row) { $ys[] = $y0 + 16 * ($r + 1); $c = 0;
            foreach ($row as $cell) { [$t, $cs, $bg, $b] = (array)$cell + [1 => 1, 2 => '', 3 => 0]; $cells[] = ['r' => $r, 'c' => $c, 'rs' => 1, 'cs' => $cs, 'tx' => $t, 'bd' => [1, 1, 1, 1], 'sz' => 9, 'b' => $b, 'co' => '000000', 'al' => $b ? 'l' : 'c', 'va' => 'm', 'lh' => 0, 'pad' => 5, 'bg' => $bg]; $c += $cs; } }
        return ['t' => 'tbl', 'x' => $x, 'y' => $ys, 'cells' => $cells, 'bc' => '000000', 'bw' => 0.5]; };
    $T = function ($t, $cs) { return [$t, $cs, 'C6D9F1', 1]; }; $H = function ($t) { return [$t, 1, 'D9D9D9', 1]; }; $K = function ($t) { return [$t, 1, 'F2F2F2', 1]; };
    $pages = [['w' => 595.32, 'h' => 841.92, 'items' => [$txt(170, 150, 270, '복제 점검 보고서', 24, 1), $txt(190, 230, 250, '[복제고객]', 20, 1)]],
        ['w' => 595.32, 'h' => 841.92, 'items' => [$txt(250, 60, 100, '- 점검 내용 -', 14, 1),
            $tbl([36, 130, 290, 380, 559], 86, [[$T('1. 장비 스펙', 4)], [$K('모델명'), 'SMMODEL-X', $K('시리얼 넘버'), 'SNSM0001']]),
            $tbl([36, 210, 385, 559], 150, [[$T('2. AGGR 실 사용 용량 현황', 3)], [$H('전체용량(GB)'), $H('실 사용량(GB)'), $H('스냅샷 공간 포함 실 가용량(GB)')], ['10544', '6261', '4283']]),
            $tbl([36, 150, 250, 340, 450, 559], 230, [[$T('3. Volume 용량 현황', 5)], [$H('볼륨명'), $H('전체용량(GB)'), $H('사용량(GB)'), $H('스냅샷용량'), $H('용도')], ['견본vol1', '1000', '500', '17/535', 'SAN'], ['견본vol2', '100', '50', '1/5', 'NAS']]),
            $tbl([36, 210, 385, 559], 330, [[$T('4. 스냅미러 상태', 3)], [$H('source'), $H('destination'), $H('변경 전 업데이트 스케줄')], ['견본:src', '견본:dst', '0100 (매일 01시 업데이트)']])]]];
    $p = $E2E['dir'] . '/fx_' . bin2hex(random_bytes(4)) . '.pdf'; lf_pdf(['v' => 3, 'lh' => 1.5, 'imgs' => [], 'pages' => $pages], $p); $b = file_get_contents($p); @unlink($p); return $b;
}
function fx_form_pptx() {
    $X = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'; $id = 1; $y = 300000;
    $sp = function ($text, $h = 300000, $rpr = '<a:rPr lang="ko-KR" sz="1100" b="1"><a:solidFill><a:srgbClr val="1F4E79"/></a:solidFill></a:rPr>') use (&$id, &$y) { $id++; $x = '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="T' . $id . '"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr><p:spPr><a:xfrm><a:off x="400000" y="' . $y . '"/><a:ext cx="6000000" cy="' . $h . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr><p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:r>' . $rpr . '<a:t>' . htmlspecialchars($text, ENT_XML1) . '</a:t></a:r></a:p></p:txBody></p:sp>'; $y += $h + 60000; return $x; };
    $tbl = function ($rows) use (&$id, &$y) { $id++; $n = count($rows[0]); $w = intdiv(6000000, $n); $g = str_repeat('<a:gridCol w="' . $w . '"/>', $n); $tr = '';
        foreach ($rows as $r) { $tr .= '<a:tr h="250000">'; foreach ($r as $c) $tr .= '<a:tc><a:txBody><a:bodyPr/><a:lstStyle/><a:p><a:r><a:rPr lang="ko-KR" sz="900"/><a:t>' . htmlspecialchars($c, ENT_XML1) . '</a:t></a:r></a:p></a:txBody><a:tcPr/></a:tc>'; $tr .= '</a:tr>'; }
        $h = 250000 * count($rows); $x = '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="' . $id . '" name="표' . $id . '"/><p:cNvGraphicFramePr/><p:nvPr/></p:nvGraphicFramePr><p:xfrm><a:off x="400000" y="' . $y . '"/><a:ext cx="6000000" cy="' . $h . '"/></p:xfrm><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table"><a:tbl><a:tblPr firstRow="1"/><a:tblGrid>' . $g . '</a:tblGrid>' . $tr . '</a:tbl></a:graphicData></a:graphic></p:graphicFrame>'; $y += $h + 60000; return $x; };
    $body = $sp('스토리지 서비스 보고서') . $sp('양식고정문구 XK-77 (본 문서는 대외비입니다)')
        . $tbl([['Customer', '견본고객사', 'Date', '2026-01-28'], ['Model', 'NetApp FAS2240', 'System S/N', '941426000232'], ['ONTAP Ver', '8.1.3 7-Mode', 'Location', '견본전산실']])
        . $sp('Aggregate 현황') . $tbl([['Node', 'Aggr Name', 'Total Size', 'Used Size', 'Used (%)', 'Available'], ['SAMPLENODE1', 'sampleaggr0', '12.5 TB', '11.9 TB', '96%', '0.5 TB'], ['SAMPLENODE2', 'sampleaggr1', '52.3 TB', '52.1 TB', '100%', '0.2 TB']])
        . $sp('주요 점검 항목') . $tbl([['HDD / Spare Disk', '□ 정상', '□ 비정상', 'Power Supply', '□ 정상', '□ 비정상'], ['Fan Status', '□ 정상', '□ 비정상', 'Battery Status', '□ 정상', '□ 비정상']])
        . $sp('엔지니어 의견 (Engineer\'s Opinion)') . $sp('[종합 판정: 견본판정문구]', 220000, '<a:rPr lang="ko-KR" sz="1000" b="1"><a:solidFill><a:srgbClr val="C00000"/></a:solidFill></a:rPr>') . $sp('- 견본의견 첫째 줄입니다.', 220000, '<a:rPr lang="ko-KR" sz="900"/>') . $sp('- 견본의견 둘째 줄입니다.', 220000, '<a:rPr lang="ko-KR" sz="900"/>')
        . $tbl([['회사명', '견본회사', '연락처', '010-0000-0000'], ['점검자', '견본점검자 (서명)', '고객확인', '(서명)']]);
    $ns = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
    return fx_zip([
        '[Content_Types].xml' => $X . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="bin" ContentType="application/octet-stream"/><Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/><Override PartName="/ppt/slides/slide1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/></Types>',
        '_rels/.rels' => $X . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/></Relationships>',
        'ppt/presentation.xml' => $X . "<p:presentation $ns><p:sldIdLst><p:sldId id=\"256\" r:id=\"rId2\"/></p:sldIdLst><p:sldSz cx=\"6858000\" cy=\"9906000\"/><p:notesSz cx=\"6858000\" cy=\"9144000\"/></p:presentation>",
        'ppt/_rels/presentation.xml.rels' => $X . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide1.xml"/></Relationships>',
        'ppt/slides/slide1.xml' => $X . "<p:sld $ns><p:cSld><p:spTree><p:nvGrpSpPr><p:cNvPr id=\"1\" name=\"\"/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/>$body</p:spTree></p:cSld></p:sld>",
        'ppt/media/logo_keep.bin' => 'LOGO-BYTES-고객로고-그대로']);
}
function fx_form_docx() {
    $X = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $p = function ($t, $rpr = '<w:rPr><w:b/><w:color w:val="1F4E79"/></w:rPr>') { return '<w:p><w:r>' . $rpr . '<w:t>' . htmlspecialchars($t, ENT_XML1) . '</w:t></w:r></w:p>'; };
    $tbl = function ($rows) use ($p) { $x = '<w:tbl><w:tblPr/><w:tblGrid/>'; foreach ($rows as $r) { $x .= '<w:tr>'; foreach ($r as $c) $x .= '<w:tc><w:tcPr/>' . $p($c, '<w:rPr><w:sz w:val="18"/></w:rPr>') . '</w:tc>'; $x .= '</w:tr>'; } return $x . '</w:tbl>'; };
    $body = $p('정기점검 보고서') . $p('워드고정문구 WD-55') . $tbl([['고객사', '견본고객사', '점검일자', '2026년 01월 28일'], ['모델명', 'FAS2240', 'S/N', '941426000232']])
        . $p('문제점 및 조치사항') . $tbl([['문제점', '조치사항'], ['견본문제점 하나', '견본조치 하나']]);
    return fx_zip([
        '[Content_Types].xml' => $X . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
        '_rels/.rels' => $X . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'word/document.xml' => $X . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '<w:sectPr/></w:body></w:document>']);
}
function fx_form_xlsx() {
    $X = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'; $ss = []; $rows = '';
    $grid = [['점검 보고서'], ['엑셀고정문구 XL-33'], ['고객사', '견본고객사', '점검일자', '2026-01-28'], ['모델명', 'FAS2240', 'S/N', '941426000232'], [], ['Aggregate', 'Size', 'Used', 'Avail', 'Used %'], ['sampleaggr0', '12.5 TB', '11.9 TB', '0.5 TB', '96%'], ['sampleaggr1', '52.3 TB', '52.1 TB', '0.2 TB', '100%'], [], ['맨아래고정 END-9']];
    foreach ($grid as $ri => $r) { if (!$r) continue; $rows .= '<row r="' . ($ri + 1) . '">'; foreach ($r as $ci => $c) { $ss[] = '<si><t>' . htmlspecialchars($c, ENT_XML1) . '</t></si>'; $rows .= '<c r="' . chr(65 + $ci) . ($ri + 1) . '" t="s"><v>' . (count($ss) - 1) . '</v></c>'; } $rows .= '</row>'; }
    return fx_zip([
        '[Content_Types].xml' => $X . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>',
        '_rels/.rels' => $X . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => $X . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="점검" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => $X . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>',
        'xl/sharedStrings.xml' => $X . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . implode('', $ss) . '</sst>',
        'xl/worksheets/sheet1.xml' => $X . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $rows . '</sheetData></worksheet>']);
}

