<?php
/* 시험용 가짜 메일 서버 — 받은 메일을 폴더에 파일로만 남기고 어디로도 보내지 않습니다.
   실행: php e2e_smtp.php <포트> <받은 메일을 둘 폴더>   (e2e_lib.php 가 띄웁니다) */
$srv = stream_socket_server('tcp://127.0.0.1:' . (int)$argv[1], $en, $es); if (!$srv) exit(1);
$dir = $argv[2]; @mkdir($dir, 0700, true); $n = 0;
while (true) {
    $c = @stream_socket_accept($srv, 3600); if (!$c) continue;
    stream_set_timeout($c, 20); fwrite($c, "220 fake.test ESMTP\r\n"); $rcpt = []; $from = '';
    while (($l = fgets($c)) !== false) {
        $u = strtoupper(substr($l, 0, 4));
        if ($u === 'EHLO' || $u === 'HELO') fwrite($c, "250-fake.test\r\n250 SIZE 52428800\r\n");
        elseif ($u === 'MAIL') { $from = trim($l); fwrite($c, "250 OK\r\n"); }
        elseif ($u === 'RCPT') { $rcpt[] = trim($l); fwrite($c, "250 OK\r\n"); }
        elseif ($u === 'DATA') {
            fwrite($c, "354 go\r\n"); $msg = '';
            while (($d = fgets($c)) !== false) { if ($d === ".\r\n") break; $msg .= $d; }
            file_put_contents(sprintf('%s/%04d.eml', $dir, ++$n), implode("\n", $rcpt) . "\n$from\n\n" . $msg);
            fwrite($c, "250 queued\r\n"); $rcpt = [];
        }
        elseif ($u === 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
        elseif ($u === 'RSET' || $u === 'NOOP') fwrite($c, "250 OK\r\n");
        else fwrite($c, "250 OK\r\n");
    }
    fclose($c);
}
