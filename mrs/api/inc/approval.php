<?php
/* 위험 판정 보고서 팀장 승인 — 종합 판정이 '위험'인 보고서는 팀장(같은 부서 manager) 또는 관리자가 승인해야 고객에게 보낼 수 있습니다.
   - 승인할 수 있는 사람이 직접 [메일로 보내기]를 누르면 그 자리에서 승인한 것으로 기록합니다.
   - 최종 확정 뒤 하루가 지나도 승인이 없으면 팀장(없으면 관리자)에게 알림 메일을 하루 한 번 보냅니다.
   - 정정본으로 다시 열면 승인은 지워지고 다시 받아야 합니다. */

function approval_needed($r) {
    return ($r['overall_status'] ?? '') === 'critical' && in_array($r['status'], ['completed', 'sent'], true) && empty($r['approved_at']);
}
function can_approve($me, $r) {
    return $me && (is_admin_u($me) || (is_leader_u($me) && !empty($r['engineer_id']) && can_manage_user($me, (int)$r['engineer_id'])));
}
function approval_info($r, $me) {
    return ['required' => ($r['overall_status'] ?? '') === 'critical', 'pending' => approval_needed($r), 'approved_at' => $r['approved_at'] ?? null,
        'approved_by' => empty($r['approved_by']) ? '' : (string)val("SELECT COALESCE(NULLIF(full_name,''), username) FROM mrs_user WHERE id=?", [$r['approved_by']]),
        'can_approve' => can_approve($me, $r)];
}
function approval_set($r, $me) {
    upd('mrs_report', ['approved_by' => (int)$me['id'], 'approved_at' => now()], (int)$r['id']);
    audit('report.approve', report_no_disp($r));
}
/* 내가 승인할 보고서 (대시보드) */
function approval_pending_for($me) {
    if (!is_admin_u($me) && !is_leader_u($me)) return [];
    $w = is_admin_u($me) ? '' : ' AND engineer_id IN (' . implode(',', array_merge([(int)$me['id']], team_ids($me['id']))) . ')'; // 팀장: 우리 부서 엔지니어 보고서만
    return all("SELECT r.id FROM mrs_report r WHERE r.overall_status='critical' AND r.status IN ('completed','sent') AND (r.approved_at IS NULL OR r.approved_at='')" . str_replace('engineer_id', 'r.engineer_id', $w) . " ORDER BY r.completed_at");
}
/* 승인할 사람: 담당 엔지니어와 같은 부서 팀장, 없으면 관리자 */
function approval_approvers($r) {
    $eng = $r['engineer_id'] ? one("SELECT * FROM mrs_user WHERE id=?", [$r['engineer_id']]) : null;
    $boss = $eng && $eng['dept_id'] ? all("SELECT * FROM mrs_user WHERE role='manager' AND is_active=1 AND dept_id=? AND id<>?", [$eng['dept_id'], $eng['id']]) : [];
    return $boss ?: all("SELECT * FROM mrs_user WHERE role='admin' AND is_active=1");
}
function approval_remind_due() { return get_setting('approval_remind_day', '') !== date('Y-m-d'); }
function approval_remind_run() {
    if (!approval_remind_due()) return;
    set_setting('approval_remind_day', date('Y-m-d'));
    if (!mail_ready()) return;
    $cut = date('Y-m-d H:i:s', time() - 86400); $box = [];
    foreach (all("SELECT * FROM mrs_report WHERE overall_status='critical' AND status IN ('completed','sent') AND (approved_at IS NULL OR approved_at='') AND completed_at<?", [$cut]) as $r) {
        $cn = (string)val("SELECT name FROM mrs_customer WHERE id=?", [$r['customer_id']]);
        $eng = $r['engineer_id'] ? (string)val("SELECT COALESCE(NULLIF(full_name,''), username) FROM mrs_user WHERE id=?", [$r['engineer_id']]) : '-';
        $line = '- ' . report_no_disp($r) . " · $cn · {$r['title']} (작성 $eng, 확정 " . substr((string)$r['completed_at'], 0, 16) . ')';
        foreach (approval_approvers($r) as $u) if (filter_var($u['email'], FILTER_VALIDATE_EMAIL)) { $box[$u['email']][0] = $u['full_name'] ?: $u['username']; $box[$u['email']][1][] = $line; }
        upd('mrs_report', ['approval_reminded_at' => now()], (int)$r['id']);
    }
    $company = conf('company_name') ?: 'MRS';
    foreach ($box as $to => [$name, $lines]) {
        $text = "{$name}님, 위험 판정 보고서 " . count($lines) . "건이 승인을 기다리고 있습니다.\n\n" . implode("\n", $lines) . "\n\nMRS 보고서 화면에서 내용을 확인하고 [승인]을 누르면 엔지니어가 고객에게 보낼 수 있습니다.";
        try { mail_send([$to], [], "[$company] 위험 판정 보고서 승인 대기 " . count($lines) . '건', $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), []); }
        catch (Throwable $e) { error_log('MRS 승인 알림 실패: ' . $e->getMessage()); }
    }
    if ($box) audit('approval.remind', date('Y-m-d'), count($box) . '명');
}
