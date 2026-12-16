<?php
/* MRS API 길(route): 로그인·내 정보, 사용자·부서·권한, 무시 규칙, 버전·펌웨어 기준, 담당 고객 넘기기
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 인증 · 사용자 ===== */
function user_out($u) {
    return ['id' => (int)$u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'] ?: '', 'email' => $u['email'] ?: '', 'phone' => $u['phone'] ?: '', 'title' => $u['title'] ?: '',
        'role' => $u['role'], 'role_label' => ROLE_LABELS[$u['role']] ?? $u['role'], 'permissions' => effective_perms($u), 'overrides' => (object)jd($u['permissions'], []),
        'is_active' => (bool)(int)$u['is_active'], 'must_change_pw' => (bool)(int)$u['must_change_pw'], 'last_login_at' => $u['last_login_at'],
        'has_sign' => (bool)user_sign_path($u), 'sign_v' => user_sign_path($u) ? substr(md5((string)$u['sign_file']), 0, 8) : '',
        'dept_id' => empty($u['dept_id']) ? null : (int)$u['dept_id'], 'dept_name' => empty($u['dept_id']) ? '' : (string)val("SELECT name FROM mrs_dept WHERE id=?", [$u['dept_id']]),

        'assigned' => ['open_reports' => open_reports_of($u['id']), 'main' => (int)val("SELECT COUNT(*) FROM mrs_customer_assign WHERE user_id=? AND kind='main'", [$u['id']]),
            'sub_all' => (int)val("SELECT COUNT(*) FROM mrs_customer WHERE id NOT IN (SELECT customer_id FROM mrs_customer_assign WHERE user_id=? AND kind='main')", [$u['id']])]]; // 정이 아닌 사이트는 모두 부
}
route('POST', 'auth/login', function () use ($in) {
    $u = auth_password_check($in);
    // 2단계 인증: 메일 발송이 설정되어 있고 이메일이 있는 계정은 로그인할 때마다 메일로 6자리 코드를 확인합니다.
    // 메일 설정이 없거나 이메일이 없는 계정은 잠기지 않도록 비밀번호만으로 들어오고 화면에 경고를 띄웁니다.
    $otpOff = !mail_ready() ? 'mail' : (!filter_var($u['email'], FILTER_VALIDATE_EMAIL) ? 'email' : '');
    if (!$otpOff) {
        try { otp_send($u); session_regenerate_id(true); out(['otp_required' => true, 'email' => otp_mask_email($u['email'])]); }
        catch (Throwable $e) { error_log('MRS 로그인 코드 메일 실패: ' . $e->getMessage()); $otpOff = 'send'; audit('login.otp_mail_failed', $u['username']); }
    }
    login_finish($u, $otpOff);
});
/* 아이디·비밀번호 확인 (5번 틀리면 10분 잠김). 화면 로그인과 MRS 수집기 연결(collect/login)이 같이 씀 */
function auth_password_check($in) {
    $u = one("SELECT * FROM mrs_user WHERE username=?", [s($in['username'] ?? '', 64)]);
    $okpw = password_verify((string)($in['password'] ?? ''), $u ? $u['password_hash'] : '$2y$10$abcdefghijklmnopqrstuuJ8m4mCkG7F1nA8V8l9m6S5x0zZQyY1C'); // 없는 아이디도 같은 시간이 걸리게 (아이디 추측 방지)
    if ($u && $u['locked_until'] && $u['locked_until'] > now()) fail('아이디 또는 비밀번호가 올바르지 않거나, 여러 번 틀려 잠시 잠겼습니다. 10분 뒤 다시 시도하세요.', 401); // 잠김도 같은 응답 (아이디 추측 방지)
    if (!$u || !(int)$u['is_active'] || !$okpw) {
        if ($u) { $fc = (int)$u['fail_count'] + 1; upd('mrs_user', ['fail_count' => $fc >= 5 ? 0 : $fc, 'locked_until' => $fc >= 5 ? date('Y-m-d H:i:s', time() + 600) : null], $u['id']); }
        fail('아이디 또는 비밀번호가 올바르지 않거나, 여러 번 틀려 잠시 잠겼습니다. 10분 뒤 다시 시도하세요.', 401);
    }
    upd('mrs_user', ['fail_count' => 0, 'locked_until' => null], $u['id']);
    return $u;
}
function otp_mask_email($e) { [$a, $d] = explode('@', $e, 2) + ['', '']; return mb_substr($a, 0, 2) . str_repeat('*', max(1, mb_strlen($a) - 2)) . '@' . $d; }
function otp_send($u) {
    $code = (string)random_int(100000, 999999);
    $_SESSION['otp'] = ['uid' => (int)$u['id'], 'hash' => hash('sha256', $code . session_id_salt()), 'exp' => time() + 300, 'tries' => 0, 'sent' => time()];
    $company = conf('company_name') ?: 'MRS';
    $text = "MRS 로그인 인증 코드: $code\n\n5분 안에 로그인 화면에 입력하세요. 직접 로그인하지 않았다면 비밀번호가 새었을 수 있으니 바로 비밀번호를 바꾸고 관리자에게 알려 주세요.";
    mail_send([$u['email']], [], "[$company] MRS 로그인 인증 코드 $code", $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), []);
}
function session_id_salt() { if (empty($_SESSION['otp_salt'])) $_SESSION['otp_salt'] = bin2hex(random_bytes(16)); return $_SESSION['otp_salt']; }
function login_finish($u, $otpOff = '') {
    unset($_SESSION['otp']); session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id']; $_SESSION['seen'] = time();
    upd('mrs_user', ['last_login_at' => now(), 'fail_count' => 0, 'locked_until' => null], $u['id']);
    audit('login', '', $otpOff ? '2단계 인증 없음 (' . $otpOff . ')' : '메일 인증 코드 확인');
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$u['id']])) + ['otp_off' => $otpOff]);
}
route('POST', 'auth/otp', function () use ($in) {
    $o = $_SESSION['otp'] ?? null; if (!$o) fail('로그인을 처음부터 다시 해 주세요.', 401);
    if (time() > $o['exp']) { unset($_SESSION['otp']); fail('인증 코드가 만료되었습니다. 다시 로그인하세요.', 401); }
    $code = preg_replace('/\D/', '', (string)($in['code'] ?? ''));
    if (!hash_equals($o['hash'], hash('sha256', $code . session_id_salt()))) {
        $_SESSION['otp']['tries']++;
        if ($_SESSION['otp']['tries'] >= 5) { unset($_SESSION['otp']); audit('login.otp_fail', (string)$o['uid']); fail('인증 코드를 5번 틀렸습니다. 다시 로그인하세요.', 401); }
        fail('인증 코드가 맞지 않습니다. (' . (5 - $_SESSION['otp']['tries']) . '번 남음)', 400);
    }
    $u = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [$o['uid']]); if (!$u) fail('로그인을 처음부터 다시 해 주세요.', 401);
    login_finish($u);
});
route('POST', 'auth/otp-resend', function () {
    $o = $_SESSION['otp'] ?? null; if (!$o) fail('로그인을 처음부터 다시 해 주세요.', 401);
    if (time() - $o['sent'] < 60) fail('1분 뒤에 다시 보낼 수 있습니다.', 429);
    $u = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [$o['uid']]); if (!$u) fail('로그인을 처음부터 다시 해 주세요.', 401);
    try { otp_send($u); } catch (Throwable $e) { fail('인증 코드 메일을 보내지 못했습니다. 잠시 뒤 다시 로그인하세요.', 503); }
    out(['ok' => true]);
});
route('POST', 'auth/logout', function () { $_SESSION = []; session_destroy(); out(['ok' => true]); });
// 정기 비밀번호 변경(3개월)은 없앴습니다. 로그인마다 메일 인증 코드로 확인합니다. (mrs_user.pw_due_at 열은 쓰지 않고 남겨 둠)
route('GET', 'auth/me', function () { out(user_out(need_login())); });
route('POST', 'auth/password', function () use ($in) {
    $u = need_login();
    if (!password_verify((string)($in['current'] ?? ''), $u['password_hash'])) fail('현재 비밀번호가 올바르지 않습니다.');
    if ($e = pw_check((string)($in['new'] ?? ''))) fail($e);
    upd('mrs_user', ['password_hash' => password_hash($in['new'], PASSWORD_DEFAULT), 'must_change_pw' => 0, 'updated_at' => now()], $u['id']);
    audit('password.change', $u['username']);
    out(['ok' => true]);
});
route('GET', 'permissions', function () { need_login(); out(['permissions' => PERMISSIONS, 'roles' => ROLE_LABELS, 'role_defaults' => role_defaults()]); });
route('GET', 'users', function () { need_login(); out(array_map('user_out', all("SELECT * FROM mrs_user ORDER BY is_active DESC, id"))); });
function user_save($id, $in) {
    $me = need('user.manage');
    $role = $in['role'] ?? 'engineer';
    if (!isset(ROLE_LABELS[$role])) fail('알 수 없는 역할입니다.');
    $ov = []; foreach ((array)($in['overrides'] ?? []) as $k => $v) if (isset(PERMISSIONS[$k])) $ov[$k] = (bool)$v;
    $d = ['full_name' => s($in['full_name'] ?? '', 100), 'email' => s($in['email'] ?? '', 200), 'phone' => s($in['phone'] ?? '', 50), 'title' => s($in['title'] ?? '', 50),
        'role' => $role, 'permissions' => je((object)$ov), 'is_active' => b($in['is_active'] ?? true) ? 1 : 0, 'updated_at' => now()];
    if (array_key_exists('dept_id', $in)) { $dp = (int)$in['dept_id'] ?: null; if ($dp && !one("SELECT id FROM mrs_dept WHERE id=?", [$dp])) fail('부서를 찾을 수 없습니다.'); $d['dept_id'] = $dp; }
    if ($d['email'] && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) fail('이메일 형식이 올바르지 않습니다.');
    $pw = (string)($in['password'] ?? '');
    if ($id === null) {
        $un = s($in['username'] ?? '', 64);
        if (!preg_match('/^[A-Za-z0-9_.\-]{3,64}$/', $un)) fail('아이디는 영문/숫자 3자 이상이어야 합니다.');
        if (one("SELECT id FROM mrs_user WHERE username=?", [$un])) fail('이미 존재하는 아이디입니다.');
        if ($e = pw_check($pw)) fail('초기 ' . $e);
        $id = ins('mrs_user', $d + ['username' => $un, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_pw' => 1, 'created_at' => now()]);
        audit('user.create', $un);
    } else {
        $u = one("SELECT * FROM mrs_user WHERE id=?", [$id]); if (!$u) fail('사용자를 찾을 수 없습니다.', 404);
        if ((int)$u['id'] === (int)$me['id'] && ($role !== 'admin' || !$d['is_active'])) fail('본인의 관리자 권한/활성 상태는 변경할 수 없습니다.');
        if ((int)$u['is_active'] && !$d['is_active']) handover_main($u, (int)($in['to_user_id'] ?? 0)); // 비활성으로 바꿀 때도 정 고객을 넘김
        if ($pw !== '') { if ($e = pw_check($pw)) fail($e); $d['password_hash'] = password_hash($pw, PASSWORD_DEFAULT); $d['must_change_pw'] = 1; }
        upd('mrs_user', $d, $id);
        audit('user.update', $u['username']);
    }
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$id])));
}
/* ----- 부서 ----- */
function dept_list() { return array_map(function ($d) { return ['id' => (int)$d['id'], 'name' => $d['name'], 'sort_no' => (int)$d['sort_no'], 'users' => (int)val("SELECT COUNT(*) FROM mrs_user WHERE dept_id=? AND is_active=1", [$d['id']])]; }, all("SELECT * FROM mrs_dept ORDER BY sort_no, name")); }
route('GET', 'depts', function () { need_login(); out(dept_list()); });
// 부서 한 칸만 바꾸는 API (화면은 [수정] 창의 PUT users/{id} 를 쓰지만, 일괄 처리·자동화용으로 남겨 둡니다)
route('POST', 'users/(\d+)/dept', function ($id) use ($in) {
    need('user.manage'); if (!one("SELECT id FROM mrs_user WHERE id=?", [$id])) fail('사용자를 찾을 수 없습니다.', 404);
    $dp = (int)($in['dept_id'] ?? 0) ?: null; if ($dp && !one("SELECT id FROM mrs_dept WHERE id=?", [$dp])) fail('부서를 찾을 수 없습니다.');
    q("UPDATE mrs_user SET dept_id=? WHERE id=?", [$dp, $id]); audit('user.dept', "#$id", $dp ? (string)val("SELECT name FROM mrs_dept WHERE id=?", [$dp]) : '(없음)'); out(['ok' => true]);
});
route('POST', 'depts', function () use ($in) {
    need('user.manage'); $n = s($in['name'] ?? '', 100); if ($n === '') fail('부서 이름을 입력하세요.');
    if (one("SELECT id FROM mrs_dept WHERE name=?", [$n])) fail('이미 있는 부서입니다.');
    ins('mrs_dept', ['name' => $n, 'sort_no' => (int)($in['sort_no'] ?? 0), 'created_at' => now()]); audit('dept.create', $n); out(dept_list());
});
route('PUT', 'depts/(\d+)', function ($id) use ($in) {
    need('user.manage'); if (!one("SELECT id FROM mrs_dept WHERE id=?", [$id])) fail('부서를 찾을 수 없습니다.', 404);
    $n = s($in['name'] ?? '', 100); if ($n === '') fail('부서 이름을 입력하세요.');
    upd('mrs_dept', ['name' => $n, 'sort_no' => (int)($in['sort_no'] ?? 0)], $id); audit('dept.update', $n); out(dept_list());
});
route('DELETE', 'depts/(\d+)', function ($id) {
    need('user.manage'); $d = one("SELECT * FROM mrs_dept WHERE id=?", [$id]); if (!$d) fail('부서를 찾을 수 없습니다.', 404);
    q("UPDATE mrs_user SET dept_id=NULL WHERE dept_id=?", [$id]); q("DELETE FROM mrs_dept WHERE id=?", [$id]); audit('dept.delete', $d['name']); out(dept_list());
});
/* ----- 무시 규칙: 판정에서 뺄 진단 항목. 이 장비 전용(과거·이후 보고서 모두) 또는 모든 장비 ----- */
function ignore_out($r) {
    $e = $r['equipment_id'] ? one("SELECT e.name, c.name cname FROM mrs_equipment e JOIN mrs_customer c ON c.id=e.customer_id WHERE e.id=?", [$r['equipment_id']]) : null;
    return ['id' => (int)$r['id'], 'equipment_id' => $r['equipment_id'] ? (int)$r['equipment_id'] : null, 'equipment_name' => $e['name'] ?? '', 'customer_name' => $e['cname'] ?? '',
        'key' => $r['rule_key'], 'category' => $r['category'] ?: '', 'title' => $r['title'] ?: '', 'reason' => $r['reason'] ?: '', 'created_by' => user_name($r['created_by']), 'created_at' => substr((string)$r['created_at'], 0, 16)];
}
function ignore_changed($eid, $rid) {
    // 장비 현황(대시보드) 판정을 다시 계산하고, 보고서에서 눌렀으면 그 보고서를 다시 분석
    q("UPDATE mrs_log_file SET status=NULL" . ($eid ? " WHERE equipment_id=?" : ''), $eid ? [$eid] : []);
    if (!$rid || !($r = one("SELECT * FROM mrs_report WHERE id=?", [$rid])) || report_locked($r)) return; // 최종 확정·서명한 보고서는 그대로 둠
    // 무시 설정으로 사라진 육안 점검 제안은 '비정상' → '정상', 해제로 다시 생긴 제안은 '정상' → '비정상'
    $hints = function ($r) { $o = []; foreach ((array)jd($r['analysis'] ?? '', []) as $e => $a) $o[$e] = (array)($a['analysis']['visual_hints'] ?? []); return $o; };
    $before = $hints($r); run_analysis($r); $r = one("SELECT * FROM mrs_report WHERE id=?", [$rid]); $after = $hints($r);
    $vis = (array)jd($r['visual_inspection'], []); $n = 0;
    foreach ($before + $after as $e => $_) {
        foreach (array_diff_key($before[$e] ?? [], $after[$e] ?? []) as $k => $_) if (($vis[$e][$k] ?? '') === '비정상') { $vis[$e][$k] = '정상'; $n++; }
        foreach (array_diff_key($after[$e] ?? [], $before[$e] ?? []) as $k => $_) if (($vis[$e][$k] ?? '') === '정상') { $vis[$e][$k] = '비정상'; $n++; }
    }
    if ($n) upd('mrs_report', ['visual_inspection' => je((object)$vis)], $rid);
}
/* ----- 버전·펌웨어 기준 목록 (OS·SP·디스크·인터페이스). 모두 조회 가능, 바꾸기·업데이트는 관리자만 (자동으로 돌지 않음) ----- */
function fw_rules_changed($me, $what) {
    set_setting('os_risk_updated', now()); set_setting('os_risk_updated_by', $me['full_name'] ?: $me['username']);
    q("UPDATE mrs_log_file SET status=NULL"); audit('fwrule.' . $what, $what); // 대시보드 장비 판정 다시 계산
}
route('GET', 'fw-rules', function () {
    $me = need('report.view'); $at = get_setting('os_risk_updated', '');
    out(['rows' => array_map('os_risk_out', all("SELECT * FROM mrs_os_risk ORDER BY component, kind DESC, family, id")), 'updated_at' => $at, 'updated_by' => get_setting('os_risk_updated_by', ''),
        'stale' => !$at || $at < date('Y-m-d H:i:s', time() - 180 * 86400), 'can_edit' => is_admin_u($me), 'components' => FW_COMPONENTS, 'families' => OS_RISK_FAMILIES, 'seed_count' => count(os_risk_seed())]);
});
route('POST', 'fw-rules', function () use ($in) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 바꿀 수 있습니다.', 403);
    $id = ins('mrs_os_risk', os_risk_clean($in) + ['is_active' => 1, 'edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']]);
    fw_rules_changed($me, 'create'); out(os_risk_out(one("SELECT * FROM mrs_os_risk WHERE id=?", [$id])));
});
route('PUT', 'fw-rules/(\d+)', function ($id) use ($in) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 바꿀 수 있습니다.', 403);
    if (!one("SELECT id FROM mrs_os_risk WHERE id=?", [$id])) fail('항목을 찾을 수 없습니다.', 404);
    upd('mrs_os_risk', os_risk_clean($in) + ['is_active' => empty($in['inactive']) ? 1 : 0, 'edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']], (int)$id);
    fw_rules_changed($me, 'update'); out(os_risk_out(one("SELECT * FROM mrs_os_risk WHERE id=?", [$id])));
});
route('DELETE', 'fw-rules/(\d+)', function ($id) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 바꿀 수 있습니다.', 403);
    q("DELETE FROM mrs_os_risk WHERE id=?", [$id]); fw_rules_changed($me, 'delete'); out(['ok' => true]);
});
/* [기준 목록 업데이트] ① 프로그램에 든 기본 목록 적용 ② 파일(JSON) 가져오기 — 같은 줄(구성요소·계열·대상·버전·제목)은 고치고 없는 줄은 추가 */
route('POST', 'fw-rules/update', function () use ($in) {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 업데이트할 수 있습니다.', 403);
    if (($in['mode'] ?? '') === 'seed') { $n = os_risk_seed_sync(); fw_rules_changed($me, 'seed'); out(['added' => $n, 'updated' => count(os_risk_seed()) - $n]); }
    $rows = $in['rows'] ?? null; if (!is_array($rows) || !$rows) fail('가져올 항목이 없습니다. MRS 에서 내보낸 JSON 파일인지 확인하세요.');
    if (count($rows) > 2000) fail('한 번에 2000줄까지 가져올 수 있습니다.');
    $clean = array_map(function ($r) { return os_risk_clean((array)$r); }, array_values($rows)); // 한 줄이라도 틀리면 아무것도 바꾸지 않음
    $add = 0; $chg = 0;
    if (!empty($in['replace'])) q("DELETE FROM mrs_os_risk");
    foreach ($clean as $c) {
        $ex = one("SELECT id FROM mrs_os_risk WHERE component=? AND kind=? AND family=? AND COALESCE(match_pat,'')=? AND COALESCE(ver_from,'')=? AND COALESCE(ver_to,'')=? AND COALESCE(title,'')=?",
            [$c['component'], $c['kind'], $c['family'], $c['match_pat'], $c['ver_from'], $c['ver_to'], $c['title']]);
        if ($ex) { upd('mrs_os_risk', $c + ['edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']], (int)$ex['id']); $chg++; }
        else { ins('mrs_os_risk', $c + ['is_active' => 1, 'edited' => 1, 'updated_at' => now(), 'updated_by' => $me['id']]); $add++; }
    }
    fw_rules_changed($me, 'import'); out(['added' => $add, 'updated' => $chg]);
});
/* 장비들의 최신 로그에서 읽은 버전 현황 (기준을 정할 때 참고, 관리자) */
route('GET', 'fw-rules/inventory', function () {
    $me = need_login(); if (!is_admin_u($me)) fail('관리자만 볼 수 있습니다.', 403);
    $os = []; $sp = []; $dk = []; $ad = [];
    foreach (all("SELECT l.parsed FROM mrs_log_file l JOIN (SELECT MAX(id) m FROM mrs_log_file WHERE equipment_id IS NOT NULL AND kind IS NULL GROUP BY equipment_id) x ON x.m=l.id") as $l) {
        $p = jd($l['parsed'], []); $v = (string)($p['system']['os_version'] ?? ''); if ($v !== '') $os[$v] = ($os[$v] ?? 0) + 1;
        $fw = (array)($p['fw'] ?? []);
        foreach ((array)($fw['sp'] ?? []) as $x) { $k = $x['type'] . ' ' . $x['version']; $sp[$k] = ($sp[$k] ?? 0) + 1; }
        foreach ((array)($fw['disks'] ?? []) as $m => $vs) foreach ($vs as $fv => $n) $dk["$m $fv"] = ($dk["$m $fv"] ?? 0) + $n;
        foreach ((array)($fw['adapters'] ?? []) as $x) { $k = $x['desc'] . ' | ' . $x['fw']; $ad[$k] = ($ad[$k] ?? 0) + 1; }
    }
    foreach ([&$os, &$sp, &$dk, &$ad] as &$a) arsort($a);
    out(['os' => $os, 'sp' => $sp, 'disks' => $dk, 'adapters' => array_slice($ad, 0, 100, true)]);
});
route('GET', 'ignore-rules', function () {
    need('report.view'); $eid = (int)g('equipment_id', 0);
    out(array_map('ignore_out', all("SELECT * FROM mrs_ignore_rule" . ($eid ? " WHERE equipment_id=? OR equipment_id IS NULL" : '') . " ORDER BY id DESC", $eid ? [$eid] : [])));
});
route('POST', 'ignore-rules', function () use ($in) {
    $me = need('report.edit'); $eid = (int)($in['equipment_id'] ?? 0) ?: null;
    if ($eid && !one("SELECT id FROM mrs_equipment WHERE id=?", [$eid])) fail('장비를 찾을 수 없습니다.', 404);
    if (!$eid && !is_admin_u($me)) fail('모든 장비에 적용하는 무시 규칙은 관리자만 만들 수 있습니다.', 403);
    $key = s($in['key'] ?? '', 300); if ($key === '') $key = finding_key(['category' => $in['category'] ?? '', 'title' => $in['title'] ?? '']);
    if ($key === '|') fail('무시할 항목을 고르세요.');
    $ex = one("SELECT id FROM mrs_ignore_rule WHERE rule_key=? AND " . ($eid ? "equipment_id=?" : "equipment_id IS NULL"), $eid ? [$key, $eid] : [$key]);
    if (!$ex) ins('mrs_ignore_rule', ['equipment_id' => $eid, 'rule_key' => $key, 'category' => s($in['category'] ?? '', 50), 'title' => s($in['title'] ?? '', 300),
        'reason' => s($in['reason'] ?? '', 500), 'created_by' => $me['id'], 'created_at' => now()]);
    audit('ignore.create', s($in['title'] ?? $key, 150), $eid ? "equipment $eid" : '모든 장비');
    ignore_changed($eid, (int)($in['report_id'] ?? 0)); out(['ok' => true]);
});
route('DELETE', 'ignore-rules/(\d+)', function ($id) {
    $me = need('report.edit'); $r = one("SELECT * FROM mrs_ignore_rule WHERE id=?", [$id]); if (!$r) fail('규칙을 찾을 수 없습니다.', 404);
    if (!$r['equipment_id'] && !is_admin_u($me)) fail('모든 장비에 적용된 무시 규칙은 관리자만 해제할 수 있습니다.', 403);
    q("DELETE FROM mrs_ignore_rule WHERE id=?", [$id]); audit('ignore.delete', $r['title'] ?: $r['rule_key']);
    ignore_changed($r['equipment_id'] ? (int)$r['equipment_id'] : null, (int)g('report_id', 0)); out(['ok' => true]);
});
/* ----- 팀 = 같은 부서. 관리자는 전체, 팀장(역할)은 본인 부서 사람들을 관리합니다 ----- */
function is_admin_u($u) { return $u['role'] === 'admin' || in_array('user.manage', $u['perms'], true); }
function is_leader_u($u) { return $u['role'] === 'manager'; }
function team_ids($uid) { $d = (int)val("SELECT dept_id FROM mrs_user WHERE id=?", [(int)$uid]); return $d ? array_map('intval', array_column(all("SELECT id FROM mrs_user WHERE dept_id=? AND id<>?", [$d, (int)$uid]), 'id')) : []; }
function can_manage_user($me, $tid) {
    if (!$tid) return false;
    if (is_admin_u($me) || (int)$tid === (int)$me['id']) return true;
    return is_leader_u($me) && in_array((int)$tid, team_ids($me['id']), true);
}
/* 현황을 볼 수 있는 사용자: 관리자 = 전체(null), 팀장 = 본인+같은 부서, 그 외 = 본인 */
function visible_user_ids($me) { if (is_admin_u($me)) return null; return is_leader_u($me) ? array_merge([(int)$me['id']], team_ids($me['id'])) : [(int)$me['id']]; }
route('POST', 'users', function () use ($in) { user_save(null, $in); });
/* 엔지니어 서명 이미지: 관리자(사용자 관리 권한) 또는 본인이 올리고 지웁니다. 양식의 서명 칸에서 '서명 이미지 넣기'를 켜면 보고서에 들어갑니다 */
function sign_target($id) {
    $me = need_login(); $u = one("SELECT * FROM mrs_user WHERE id=?", [$id]); if (!$u) fail('사용자를 찾을 수 없습니다.', 404);
    if ((int)$me['id'] !== (int)$id && !in_array('user.manage', effective_perms($me), true)) fail('본인 서명만 바꿀 수 있습니다.', 403);
    return $u;
}
route('POST', 'users/(\d+)/sign', function ($id) {
    $u = sign_target($id); $rel = store_image(upload_list('file')[0] ?? null, 'signs', 'u' . (int)$id, 600, 240);
    if ($old = user_sign_path($u)) @unlink($old);
    upd('mrs_user', ['sign_file' => $rel, 'updated_at' => now()], $id); audit('user.sign', $u['username'], '서명 이미지 등록');
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$id])));
});
route('DELETE', 'users/(\d+)/sign', function ($id) {
    $u = sign_target($id); if ($old = user_sign_path($u)) @unlink($old);
    upd('mrs_user', ['sign_file' => null, 'updated_at' => now()], $id); audit('user.sign', $u['username'], '서명 이미지 삭제');
    out(user_out(one("SELECT * FROM mrs_user WHERE id=?", [$id])));
});
route('GET', 'users/(\d+)/sign', function ($id) {
    need_login(); $p = user_sign_path(one("SELECT sign_file FROM mrs_user WHERE id=?", [$id])); if (!$p) fail('등록된 서명이 없습니다.', 404);
    send_file($p, 'sign.' . pathinfo($p, PATHINFO_EXTENSION), substr($p, -4) === '.jpg' ? 'image/jpeg' : 'image/png', true);
});
route('PUT', 'users/(\d+)', function ($id) use ($in) { user_save((int)$id, $in); });
route('DELETE', 'users/(\d+)', function ($id) use ($in) {
    $me = need('user.manage');
    $u = one("SELECT * FROM mrs_user WHERE id=?", [$id]); if (!$u) fail('사용자를 찾을 수 없습니다.', 404);
    if ((int)$u['id'] === (int)$me['id']) fail('본인 계정은 삭제할 수 없습니다.');
    if ($u['role'] === 'admin' && !val("SELECT COUNT(*) FROM mrs_user WHERE role='admin' AND is_active=1 AND id<>?", [$id])) fail('마지막 관리자는 삭제할 수 없습니다.');
    handover_main($u, (int)($in['to_user_id'] ?? 0));
    // 진행 중이 아닌 보고서의 담당 엔지니어 기록은 비우고 계정만 삭제
    q("UPDATE mrs_report SET engineer_id=NULL WHERE engineer_id=?", [$id]);
    q("DELETE FROM mrs_customer_assign WHERE user_id=?", [$id]);
    q("DELETE FROM mrs_user WHERE id=?", [$id]);
    audit('user.delete', $u['username']);
    out(['ok' => true]);
});
function transfer_main($from, $to, $only = [], $reports = false) {
    $n = 0;
    foreach (all("SELECT * FROM mrs_customer_assign WHERE user_id=? AND kind='main'", [$from['id']]) as $a) {
        if ($only && !in_array((int)$a['customer_id'], $only, true)) continue;
        assign_set((int)$a['customer_id'], (int)$to['id']); $n++;
    }
    if ($reports) { q("UPDATE mrs_report SET engineer_id=? WHERE engineer_id=? AND status NOT IN ('completed','sent')", [$to['id'], $from['id']]); inc_sync_owner_all(); }
    audit('assign.transfer', $from['username'] . ' → ' . $to['username'], "{$n}개 고객");
    return $n;
}
/* 진행 중(확정 전)인 보고서 가운데 이 사용자가 담당 엔지니어인 것의 수 */
function open_reports_of($uid) { return (int)val("SELECT COUNT(*) FROM mrs_report WHERE engineer_id=? AND status NOT IN ('completed','sent')", [(int)$uid]); }
/* 퇴사·비활성: 정 고객이나 진행 중인 보고서가 있으면 인수인계할 사람을 꼭 정해야 합니다 (빠뜨려 방치되는 고객·담당자 없는 보고서가 없게. 사용자 지시 2026-12-10) */
function handover_main($u, $toId) {
    $cnt = (int)val("SELECT COUNT(*) FROM mrs_customer_assign WHERE user_id=? AND kind='main'", [$u['id']]); $open = open_reports_of($u['id']);
    if (!$cnt && !$open) return 0;
    $to = $toId ? one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [(int)$toId]) : null;
    if (!$to || (int)$to['id'] === (int)$u['id']) fail('이 사용자는 ' . implode(', ', array_filter([$cnt ? "정 담당 고객 {$cnt}곳" : '', $open ? "진행 중인 보고서 {$open}건" : ''])) . '이 있습니다. 인수인계할 사용자를 고르세요.', 409);
    if ($cnt) return transfer_main($u, $to, [], true);
    q("UPDATE mrs_report SET engineer_id=? WHERE engineer_id=? AND status NOT IN ('completed','sent')", [$to['id'], $u['id']]); inc_sync_owner_all();
    audit('assign.transfer', $u['username'] . ' → ' . $to['username'], "진행 중인 보고서 {$open}건");
    return 0;
}
/* 담당 고객 이관: 한 사용자의 정/부 배정을 다른 사용자에게 옮깁니다. 보고서·로그·장비는 고객에 붙어 있어 그대로 유지됩니다. */
route('POST', 'users/(\d+)/transfer', function ($id) use ($in) {
    $me = need_login(); $from = one("SELECT * FROM mrs_user WHERE id=?", [$id]); $to = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [(int)($in['to_user_id'] ?? 0)]);
    if (!$from || !$to) fail('사용자를 찾을 수 없습니다.', 404);
    if (!can_manage_user($me, $from['id']) || !can_manage_user($me, $to['id'])) fail('담당 이관은 관리자, 또는 같은 부서 안에서 팀장만 할 수 있습니다.', 403);
    if ((int)$from['id'] === (int)$to['id']) fail('같은 사용자입니다.');
    out(['moved' => transfer_main($from, $to, array_map('intval', (array)($in['customer_ids'] ?? [])), b($in['reports'] ?? false))]);
});
route('GET', 'audit', function () {
    need('user.manage');
    $p = []; $w = period_where('at', $p);
    $rows = all("SELECT * FROM mrs_audit_log WHERE 1=1$w ORDER BY id DESC LIMIT " . min(500, max(1, (int)g('limit', 100))), $p);
    out(array_map(function ($r) { return ['at' => str_replace(' ', 'T', $r['at']), 'user' => $r['user_name'] ?: '-', 'action' => $r['action'], 'target' => $r['target'] ?: '', 'detail' => $r['detail'] ?: '']; }, $rows));
});
