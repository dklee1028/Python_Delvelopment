<?php
/* MRS 화면 진입점 — 설치 전이면 설치 화면으로 보냅니다. */
if (!is_file(__DIR__ . '/config.php')) { header('Location: install.php'); exit; }
header('Cache-Control: no-cache');
header('X-Frame-Options: SAMEORIGIN'); // 다른 사이트가 MRS 화면을 몰래 틀(iframe)에 넣지 못하게
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
/* 화면 코드는 기능별 파일입니다. 아래 순서대로 부릅니다 (core 가 맨 앞, boot 가 맨 뒤). 새 화면은 파일을 만들고 이 목록과 sw.js 의 JS 목록에 이름을 넣습니다. */
$JS = ['core', 'season', 'nav', 'worklog', 'incident', 'auth', 'dashboard', 'wizard', 'report', 'reports', 'customers', 'sitesplit', 'equipment', 'logs', 'forms', 'users', 'settings', 'collect', 'usage', 'qrscan', 'boot'];
$v = @filemtime(__DIR__ . '/assets/app.css') ?: 1; foreach ($JS as $j) $v = max($v, (int)@filemtime(__DIR__ . "/assets/js/$j.js")); // 파일 하나만 바뀌어도 새로 받게
/* 화면에 보이는 프로그램 버전 (사용자 지시 2026-12-11 "버전정보를 수정할때마다 갱신", 2026-12-18 "2.x.x"): sw.js 의 mrs-shell-v주.부.수 (예전 번호 하나 N 은 1.0.N) 와 가장 늦게 바뀐 파일의 시각.
   번호는 수정할 때마다 sw.js 에서 올리고(안 올리면 시험이 실패), 시각은 서버에 올린 파일 시각에서 저절로 나옵니다. */
$vn = preg_match('/mrs-shell-v(\d+(?:\.\d+){0,2})/', (string)@file_get_contents(__DIR__ . '/sw.js'), $vm) ? (strpos($vm[1], '.') === false ? '1.0.' . $vm[1] : $vm[1]) : '';
$vt = $v; foreach (array_merge([__FILE__, __DIR__ . '/sw.js', __DIR__ . '/manifest.webmanifest', __DIR__ . '/sign.php', __DIR__ . '/api/index.php', __DIR__ . '/api/lib.php'], glob(__DIR__ . '/api/inc/*.php') ?: [], glob(__DIR__ . '/api/routes/*.php') ?: []) as $vf) $vt = max($vt, (int)@filemtime($vf));
$vd = (new DateTime('@' . $vt))->setTimezone(new DateTimeZone('Asia/Seoul'))->format('Y-m-d H:i');
?><!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>MRS · Maintenance Report System</title>
<meta name="mrs-version" content="<?= $vn !== '' ? htmlspecialchars($vn) : '1.0' ?>|<?= $vd ?>">
<meta name="description" content="DATANEX 유지보수 보고서 자동 생성 시스템">
<meta name="theme-color" content="#1969A5">
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="assets/icons/mrs-32.png?v=2" type="image/png">
<link rel="apple-touch-icon" href="assets/icons/mrs-180.png?v=2">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="MRS">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/variable/pretendardvariable-dynamic-subset.min.css">
<link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
</head>
<body>
<div id="app"></div>
<div id="toasts" aria-live="polite"></div>
<div id="modal-root"></div>
<canvas id="confetti" aria-hidden="true"></canvas>
<?php foreach ($JS as $j) echo "<script src=\"assets/js/$j.js?v=$v\"></script>\n"; ?>
</body>
</html>
