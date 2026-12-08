<?php
/* MRS 고객 서명 페이지 — 메일로 받은 1회용 링크(sign.php?t=...)로 로그인 없이 보고서를 확인하고 서명합니다. */
define('MRS_PUBLIC_ENTRY', true);
$_GET['p'] = isset($_GET['f']) ? 'public/sign/file' : 'public/sign';
require __DIR__ . '/api/index.php';
