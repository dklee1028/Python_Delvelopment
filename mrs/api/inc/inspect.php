<?php
/* 정기점검 주기 — 고객마다 점검 주기(매월·분기·반기·연 1회)를 정하면
   마지막 정기점검 보고서의 점검일에 주기를 더해 다음 예정일을 계산합니다.
   - 예정일 7일 전: 정 담당 엔지니어에게 알림 메일
   - 예정일이 지남: 정 담당과 같은 부서 팀장(없으면 관리자)에게 알림 메일
   공유 호스팅이라 cron 이 없으므로, 하루 첫 요청이 응답을 보낸 뒤에 한 번 확인합니다.
   같은 예정일에 대해서는 단계(7일 전 / 기한 초과)마다 한 번만 보냅니다. */

const INSPECT_CYCLES = [0 => '없음', 1 => '매월', 3 => '분기', 6 => '반기', 12 => '연 1회'];
const INSPECT_SOON_DAYS = 7;

function inspect_cycle($v) { $v = (int)$v; return isset(INSPECT_CYCLES[$v]) ? $v : 0; }
function inspect_add_months($date, $n) {
    $d = DateTime::createFromFormat('!Y-m-d', substr((string)$date, 0, 10)); if (!$d) return null;
    $day = (int)$d->format('j'); $d->modify('first day of this month')->modify("+$n month");
    $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($day, (int)$d->format('t'))); // 1월 31일 + 1개월 = 2월 말일
    return $d->format('Y-m-d');
}
/* 고객별 점검 예정 (주기가 있는 고객만): [customer_id => [cycle, label, last, due, days, state]]
   state: overdue(기한 지남) / soon(7일 안) / month(이번 달 안) / ok */
function inspect_due_map($ids = null) {
    $w = $ids === null ? '' : ($ids ? ' AND c.id IN (' . implode(',', array_map('intval', $ids)) . ')' : ' AND 1=0');
    // 끝난(최종 확정·발송) 정기점검만 '마지막 점검'으로 칩니다. 작성 중인 보고서는 progress 로 따로 표시
    $rows = all("SELECT c.id, c.name, c.inspect_cycle, c.created_at,
        (SELECT MAX(r.inspection_date) FROM mrs_report r WHERE r.customer_id=c.id AND r.report_type='regular' AND r.status IN ('completed','sent')) last,
        (SELECT r.id FROM mrs_report r WHERE r.customer_id=c.id AND r.report_type='regular' AND r.status NOT IN ('completed','sent') ORDER BY r.id DESC LIMIT 1) prog,
        (SELECT COUNT(*) FROM mrs_log_file l WHERE l.customer_id=c.id AND l.used_report_id IS NULL AND l.kind IS NULL) cur
        FROM mrs_customer c WHERE c.inspect_cycle>0 AND (c.contract_ended_at IS NULL OR c.contract_ended_at='')$w"); // 계약 종료 고객은 빼고
    $today = new DateTime('today'); $ym = $today->format('Y-m'); $out = [];
    foreach ($rows as $r) {
        $cy = inspect_cycle($r['inspect_cycle']); if (!$cy) continue;
        $last = $r['last'] ? substr($r['last'], 0, 10) : '';
        $due = $last ? inspect_add_months($last, $cy) : substr((string)$r['created_at'], 0, 10); // 한 번도 안 했으면 등록일부터 바로 예정
        if (!$due) $due = $today->format('Y-m-d');
        $days = (int)$today->diff(new DateTime($due))->format('%r%a');
        $state = $days < 0 ? 'overdue' : ($days <= INSPECT_SOON_DAYS ? 'soon' : (substr($due, 0, 7) === $ym ? 'month' : 'ok'));
        $p = $r['prog'] ? one("SELECT id, report_no, status FROM mrs_report WHERE id=?", [$r['prog']]) : null;
        $out[(int)$r['id']] = ['name' => $r['name'], 'cycle' => $cy, 'label' => INSPECT_CYCLES[$cy], 'last' => $last, 'due' => $due, 'days' => $days, 'state' => $state,
            'done_month' => substr($last, 0, 7) === $ym, 'progress' => $p ? ['id' => (int)$p['id'], 'no' => $p['report_no'], 'status' => $p['status']] : null,
            'logs_only' => !$p && (int)$r['cur'] > 0 ? (int)$r['cur'] : 0]; // 이번 점검 로그는 있는데 진행 중 보고서가 없음
    }
    return $out;
}
/* 대시보드 '정기점검 진행' 카드: 대시보드 범위(전체 / 우리 부서 / 내 담당)를 따릅니다 */
function inspect_board($me, $scope) {
    $ids = null;
    if ($scope === 'mine' || $scope === 'team') {
        $us = array_merge([(int)$me['id']], $scope === 'team' ? team_ids($me['id']) : []);
        $ids = array_map('intval', array_column(all("SELECT customer_id FROM mrs_customer_assign WHERE kind='main' AND user_id IN (" . implode(',', $us) . ")"), 'customer_id'));
    }
    $mains = []; foreach (all("SELECT a.customer_id, u.full_name, u.username FROM mrs_customer_assign a JOIN mrs_user u ON u.id=a.user_id WHERE a.kind='main'") as $a) $mains[$a['customer_id']] = $a['full_name'] ?: $a['username'];
    $n = ['total' => 0, 'overdue' => 0, 'month' => 0, 'progress' => 0, 'done_month' => 0, 'logs_only' => 0]; $items = [];
    foreach (inspect_due_map($ids) as $cid => $d) {
        $n['total']++; $todo = $d['state'] === 'overdue' || $d['state'] === 'soon' || substr($d['due'], 0, 7) === date('Y-m');
        if ($d['state'] === 'overdue') $n['overdue']++; elseif ($todo) $n['month']++;
        if ($d['progress']) $n['progress']++;
        if ($d['done_month']) $n['done_month']++;
        if ($d['logs_only']) $n['logs_only']++;
        if ($todo || $d['done_month'] || $d['logs_only']) $items[] = ['customer_id' => $cid, 'engineer' => $mains[$cid] ?? ''] + $d;
    }
    // 기한 지남 → 곧 → 이번 달 → 이번 달 완료 순, 같은 단계는 예정일 순
    $rank = function ($x) { return $x['state'] === 'overdue' ? 0 : ($x['done_month'] && $x['state'] === 'ok' ? 3 : ($x['state'] === 'soon' ? 1 : 2)); };
    usort($items, function ($a, $b) use ($rank) { return [$rank($a), $a['due']] <=> [$rank($b), $b['due']]; });
    return $n + ['items' => array_slice($items, 0, 15)];
}

/* 하루 한 번 알림 메일 */
function inspect_remind_due() { return get_setting('inspect_remind_day', '') !== date('Y-m-d'); }
function inspect_remind_run() {
    if (!inspect_remind_due()) return;
    set_setting('inspect_remind_day', date('Y-m-d')); // 먼저 표시해 두어 동시에 두 번 보내지 않게
    if (!mail_ready()) return;
    $sent = jd(get_setting('inspect_notice', '')) ?: []; // customer_id => "soon:2026-12-05" / "over:2026-12-05"
    $box = []; // 받는 사람 메일 => [이름, [줄...]]
    $add = function ($u, $line) use (&$box) { if (!$u || !filter_var($u['email'] ?? '', FILTER_VALIDATE_EMAIL)) return; $box[$u['email']][0] = $u['full_name'] ?: $u['username']; $box[$u['email']][1][] = $line; };
    $admins = all("SELECT * FROM mrs_user WHERE role='admin' AND is_active=1 AND email<>''");
    foreach (inspect_due_map() as $cid => $d) {
        if ($d['state'] !== 'overdue' && $d['state'] !== 'soon') continue;
        $stage = ($d['state'] === 'overdue' ? 'over:' : 'soon:') . $d['due'];
        if (($sent[$cid] ?? '') === $stage || $d['progress']) continue; /* 이미 보냈거나, 정기점검 보고서를 쓰는 중이면 건너뜀 */
        $c = one("SELECT name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) continue;
        $main = one("SELECT u.* FROM mrs_customer_assign a JOIN mrs_user u ON u.id=a.user_id AND u.is_active=1 WHERE a.customer_id=? AND a.kind='main'", [$cid]);
        $who = $main ? ($main['full_name'] ?: $main['username']) : '정 담당 없음';
        if ($d['state'] === 'soon') {
            $line = "- {$c['name']}: {$d['label']} 정기점검 예정일 {$d['due']} (" . ($d['days'] ? "{$d['days']}일 남음" : '오늘') . ')';
            if ($main) $add($main, $line); else foreach ($admins as $a) $add($a, $line . " · $who");
        } else {
            $line = "- {$c['name']}: {$d['label']} 정기점검 예정일 {$d['due']}에서 " . (-$d['days']) . "일 지남 · 정 담당 $who";
            $boss = $main && $main['dept_id'] ? all("SELECT * FROM mrs_user WHERE role='manager' AND is_active=1 AND dept_id=? AND id<>?", [$main['dept_id'], $main['id']]) : [];
            foreach ($boss ?: $admins as $b) $add($b, $line);
            if ($main) $add($main, $line);
        }
        $sent[$cid] = $stage;
    }
    $company = conf('company_name') ?: 'MRS'; $err = [];
    foreach ($box as $to => [$name, $lines]) {
        $over = count(array_filter($lines, function ($l) { return strpos($l, '지남') !== false; }));
        $text = "{$name}님, 정기점검 일정 알림입니다.\n\n" . implode("\n", array_unique($lines)) . "\n\nMRS 에서 정기점검 보고서를 만들면 다음 예정일이 자동으로 바뀝니다.";
        try { mail_send([$to], [], "[$company] 정기점검 " . ($over ? "기한 초과 {$over}곳" : '예정 알림'), $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), []); }
        catch (Throwable $e) { $err[] = $to; error_log('MRS 점검 알림 실패: ' . $e->getMessage()); }
    }
    set_setting('inspect_notice', je($sent));
    if ($box) audit('inspect.remind', date('Y-m-d'), count($box) . '명' . ($err ? ' (실패 ' . count($err) . ')' : ''));
}
