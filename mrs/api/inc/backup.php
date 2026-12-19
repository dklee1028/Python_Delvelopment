<?php
/* 백업 — DB(mrs_ 테이블 전체)와 data 폴더(로그·보고서 파일·고객 양식)를 zip 하나로 묶습니다.
   - 설정 화면 [백업 내려받기]: 그 자리에서 전체 zip 을 내려받습니다.
   - 매달 5일(그 뒤 첫 접속): 관리자 메일로 자동 발송. 공유 호스팅이라 cron 이 없으므로 5일 이후 첫 요청이 응답을 보낸 뒤에 만듭니다.
     전체 zip 이 메일 첨부 한도(BACKUP_MAIL_MAX)보다 크면 DB 만 첨부하고, 전체는 설정 화면에서 내려받도록 안내합니다.
   - 서버에는 최근 3개만 남깁니다 (data/backups, .htaccess 로 외부 접근 차단).
   비밀값(SMTP·API 키)은 DB 안에서도 암호화된 채로 들어가며, 풀 열쇠는 config.php 에만 있어 백업 파일만으로는 읽을 수 없습니다. */

const BACKUP_MAIL_MAX = 15 * 1024 * 1024; // 메일 첨부 한도 (대부분 메일 서버 20~25MB, 인코딩 여유)
const BACKUP_SKIP_DIRS = ['backups', 'sess', 'tmp'];

function backup_dir() { $d = data_dir() . '/backups'; if (!is_dir($d)) @mkdir($d, 0775, true); return $d; }

/* DB 의 mrs_ 테이블을 JSON 으로 (표 이름 => [행...]) */
function backup_db_json() {
    $tables = driver() === 'sqlite'
        ? array_column(all("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'mrs\\_%' ESCAPE '\\'"), 'name')
        : array_map(function ($r) { return array_values($r)[0]; }, all("SHOW TABLES LIKE 'mrs\\_%'"));
    $out = ['made_at' => now(), 'schema_v' => SCHEMA_V, 'tables' => []];
    foreach ($tables as $t) if (preg_match('/^mrs_[a-z0-9_]+$/', $t)) {
        // 2.2.0: 클릭 원본은 줄이 아주 많아질 수 있어 20만 줄이 넘으면 백업에서 뺌 (지난달까지는 DB 의 기록 파일 mrs_click_file 과 합계 mrs_click_day 에 남아 있음)
        if ($t === 'mrs_click_log' && ($cn = (int)val("SELECT COUNT(*) FROM mrs_click_log")) > 200000) { $out['skipped'][$t] = "$cn rows"; continue; }
        $out['tables'][$t] = all("SELECT * FROM $t");
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

/* zip 만들기. $files=false 면 DB 만. 만든 파일 경로를 돌려줍니다 */
function backup_build($files = true) {
    if (!class_exists('ZipArchive')) throw new Exception('서버에 PHP zip 확장이 없어 백업을 만들 수 없습니다.');
    $path = backup_dir() . '/mrs-backup-' . date('Ymd-His') . ($files ? '' : '-db') . '.zip';
    $z = new ZipArchive(); if ($z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new Exception('백업 파일을 만들 수 없습니다.');
    $z->addFromString('db.json', backup_db_json());
    $z->addFromString('README.txt', "MRS 백업 (" . now() . ")\n- db.json: mrs_ 테이블 전체 (표 이름별 행 목록)\n- data/: 올린 로그, 만든 보고서 파일, 고객 양식\n되살릴 때는 README_설치안내.md 의 '백업과 복구'를 보세요.\n");
    if ($files) {
        $base = data_dir(); $len = strlen($base) + 1;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue; $rel = str_replace('\\', '/', substr($f->getPathname(), $len));
            $top = explode('/', $rel)[0];
            if (in_array($top, BACKUP_SKIP_DIRS, true) || substr($rel, -7) === '.sqlite') continue;
            $z->addFile($f->getPathname(), 'data/' . $rel);
        }
    }
    $z->close();
    backup_prune();
    set_setting('backup_last_at', now());
    return $path;
}
function backup_prune($keep = 3) {
    $all = glob(backup_dir() . '/mrs-backup-*.zip') ?: []; rsort($all);
    foreach (array_slice($all, $keep) as $old) @unlink($old);
}

/* 매달 5일 이후 첫 요청에서 한 번: 관리자 메일로 보냅니다 */
function backup_monthly_due() { return (int)date('j') >= 5 && get_setting('backup_mail_month', '') !== date('Y-m'); }
function backup_monthly_run() {
    if (!backup_monthly_due()) return;
    set_setting('backup_mail_month', date('Y-m')); // 먼저 표시해 두어 동시에 두 번 보내지 않게
    $admins = array_values(array_filter(array_column(all("SELECT email FROM mrs_user WHERE role='admin' AND is_active=1 AND email<>''"), 'email'), function ($e) { return filter_var($e, FILTER_VALIDATE_EMAIL); }));
    try {
        if (!$admins) throw new Exception('이메일이 등록된 관리자가 없습니다.');
        $full = backup_build(true); $att = $full; $note = '전체 백업(DB + 파일)을 첨부했습니다.';
        if (filesize($full) > BACKUP_MAIL_MAX) {
            $att = backup_build(false);
            $note = '전체 백업이 ' . round(filesize($full) / 1048576, 1) . 'MB 로 메일 첨부 한도를 넘어 DB 만 첨부했습니다. 파일까지 포함한 전체 백업은 MRS [시스템 설정] → [백업 내려받기]에서 받으세요.';
        }
        $company = conf('company_name') ?: 'MRS';
        $text = "MRS 월간 백업 (" . date('Y-m') . ")\n\n$note\n\n이 메일의 첨부 파일은 안전한 곳(회사 NAS 등)에 따로 보관하세요.\n서버에는 최근 백업 3개만 남깁니다.";
        mail_send($admins, [], "[$company] MRS 월간 백업 " . date('Y-m'), $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), [[basename($att), $att]]);
        set_setting('backup_mail_status', now() . ' 발송 완료 · ' . implode(', ', $admins));
        audit('backup.mail', date('Y-m'), basename($att));
    } catch (Throwable $e) {
        error_log('MRS 월간 백업 실패: ' . $e->getMessage());
        set_setting('backup_mail_status', now() . ' 실패: ' . $e->getMessage());
    }
}
