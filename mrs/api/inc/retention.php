<?php
/* 계약 종료 고객 — 계약이 끝난 고객을 표시하면 고객 목록(기본)·대시보드·정기점검 알림에서 빠지고, 자료는 그대로 남습니다.
   종료 후 RETAIN_YEARS 년이 지나면 매달 관리자에게 '정리 후보'를 메일로 알립니다.
   관리자가 확인하고 [원본 정리]를 누르면 로그·성능 아카이브 원본 파일만 지우고, 보고서와 분석 결과는 남깁니다. 자동으로 지우지는 않습니다. */

const RETAIN_YEARS = 3;

function retention_cut() { return date('Y-m-d H:i:s', strtotime('-' . RETAIN_YEARS . ' years')); }
function retention_info($c) {
    if (empty($c['contract_ended_at'])) return null;
    return ['at' => substr($c['contract_ended_at'], 0, 10), 'note' => $c['contract_end_note'] ?? '', 'purged_at' => $c['raw_purged_at'] ?? null,
        'purge_from' => date('Y-m-d', strtotime(substr($c['contract_ended_at'], 0, 10) . ' +' . RETAIN_YEARS . ' years')),
        'purge_due' => empty($c['raw_purged_at']) && $c['contract_ended_at'] <= retention_cut()];
}
function retention_candidates() {
    return all("SELECT * FROM mrs_customer WHERE contract_ended_at IS NOT NULL AND contract_ended_at<>'' AND contract_ended_at<=? AND (raw_purged_at IS NULL OR raw_purged_at='') ORDER BY contract_ended_at", [retention_cut()]);
}
/* 원본 정리: 로그·성능 파일을 지우고 기록(분석 결과)은 남깁니다 */
function retention_purge($cid) {
    $n = 0; $bytes = 0;
    foreach (all("SELECT id, stored_path, size_bytes FROM mrs_log_file WHERE customer_id=? AND stored_path<>''", [$cid]) as $l) {
        $p = data_dir() . '/' . $l['stored_path']; if (is_file($p) && @unlink($p)) { $n++; $bytes += (int)$l['size_bytes']; }
        q("UPDATE mrs_log_file SET stored_path='', updated_at=? WHERE id=?", [now(), $l['id']]);
    }
    foreach (all("SELECT id, stored_path, size_bytes FROM mrs_perf_archive WHERE customer_id=? AND stored_path<>'' AND file_deleted_at IS NULL", [$cid]) as $p) {
        $f = data_dir() . '/' . $p['stored_path']; if (is_file($f) && @unlink($f)) { $n++; $bytes += (int)$p['size_bytes']; }
        q("UPDATE mrs_perf_archive SET file_deleted_at=?, updated_at=? WHERE id=?", [now(), now(), $p['id']]);
    }
    q("UPDATE mrs_customer SET raw_purged_at=? WHERE id=?", [now(), $cid]);
    return ['files' => $n, 'mb' => round($bytes / 1048576, 1)];
}
function retention_remind_due() { return get_setting('retention_notice_month', '') !== date('Y-m'); }
function retention_remind_run() {
    if (!retention_remind_due()) return;
    set_setting('retention_notice_month', date('Y-m'));
    $list = retention_candidates(); if (!$list || !mail_ready()) return;
    $admins = array_values(array_filter(array_column(all("SELECT email FROM mrs_user WHERE role='admin' AND is_active=1 AND email<>''"), 'email'), function ($e) { return filter_var($e, FILTER_VALIDATE_EMAIL); }));
    if (!$admins) return;
    $lines = array_map(function ($c) { return "- {$c['name']} (계약 종료 " . substr($c['contract_ended_at'], 0, 10) . ')'; }, $list);
    $company = conf('company_name') ?: 'MRS';
    $text = "계약이 끝난 지 " . RETAIN_YEARS . "년이 지난 고객 " . count($list) . "곳의 로그·성능 원본 파일을 정리할 수 있습니다.\n\n" . implode("\n", $lines)
        . "\n\nMRS [고객] → [계약 종료] 탭에서 고객을 열어 확인한 뒤 [원본 정리]를 누르면 로그·성능 파일만 지우고 보고서는 남깁니다. 자동으로 지우지는 않습니다.";
    try { mail_send($admins, [], "[$company] 계약 종료 고객 자료 정리 후보 " . count($list) . '곳', $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), []); audit('retention.remind', date('Y-m'), count($list) . '곳'); }
    catch (Throwable $e) { error_log('MRS 자료 정리 알림 실패: ' . $e->getMessage()); }
}
