<?php
/* MRS API 길(route): 오프라인 수집함에 줄 고객·장비·명령어 목록
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 오프라인 수집함: 담당 고객의 장비·관리 IP·명령어를 한 번에 받아 PC 에 보관 ===== */
// scope=main (MRS 수집기 2.4.0~): 내가 정 담당인 고객만, 없으면 빈 목록 (사용자 지시 2026-12-16 "정담당만 받아야 하는데").
//   known_c·known_e(쉼표로 이은 MRS 번호)를 주면, 그중 MRS 에서 지웠거나 파기·사용 안 함인 것을 gone 으로 알려 줌 → 수집기가 표시하고 점검을 막음.
// 그 밖(화면의 오프라인 수집함): 예전 그대로 정 담당 먼저, scope=all 이거나 정 담당이 없으면 전체.
function collector_ids($v) { return array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$v)), function ($x) { return $x > 0; }))), 0, 3000); }
function collector_gone($kc, $ke) {
    $gc = []; $ge = [];
    if ($kc) { $have = array_map('intval', array_column(all('SELECT id FROM mrs_customer WHERE id IN (' . implode(',', array_fill(0, count($kc), '?')) . ')', $kc), 'id'));
        foreach ($kc as $id) if (!in_array($id, $have, true)) $gc[(string)$id] = 'MRS 에서 삭제됨'; }
    if ($ke) { $rows = []; foreach (all('SELECT id, disposed_at, is_active FROM mrs_equipment WHERE id IN (' . implode(',', array_fill(0, count($ke), '?')) . ')', $ke) as $r) $rows[(int)$r['id']] = $r;
        foreach ($ke as $id) { $r = $rows[$id] ?? null;
            if (!$r) $ge[(string)$id] = 'MRS 에서 삭제됨'; elseif ($r['disposed_at']) $ge[(string)$id] = 'MRS 에서 파기됨'; elseif (!(int)$r['is_active']) $ge[(string)$id] = 'MRS 에서 사용 안 함'; } }
    return ['customers' => (object)$gc, 'equipment' => (object)$ge];
}
route('GET', 'collect/catalog', function () {
    $u = need('log.upload'); $uid = (int)$u['id']; $sc = g('scope'); $main = in_array($sc, ['main', 'mine'], true);
    if (function_exists('pms_eq_auto')) pms_eq_auto(); // 수집기가 목록을 받기 전에 PMS 대상장비를 먼저 맞춤 (수집기가 같은 장비를 따로 만들지 않게)
    $rows = all("SELECT c.id, c.name, a.kind FROM mrs_customer c JOIN mrs_customer_assign a ON a.customer_id=c.id AND a.user_id=? AND a.kind='main' ORDER BY c.name", [$uid]);
    // scope=mine (수집기 2.4.0~, 사용자 지시 2026-12-16 "정 담당 고객사와 부 담당 고객사를 두칸으로… 부로 되어 있는 것도 데이타 동시 업데이트"): 정 담당 + 부 담당(정이 아닌 고객 = 부, MRS 규칙)
    if ($sc === 'mine' || (!$main && ($sc === 'all' || !$rows))) { $seen = array_column($rows, 'id'); foreach (all("SELECT id, name, '' kind FROM mrs_customer ORDER BY name") as $c) if (!in_array($c['id'], $seen)) $rows[] = $sc === 'mine' ? ['kind' => 'sub'] + $c : $c; }
    $cs = [];
    foreach (array_slice($rows, 0, $sc === 'mine' ? 1000 : 300) as $c) {
        $eqs = array_map(function ($e) { $d = eq_out($e); return array_intersect_key($d, array_flip(['id', 'name', 'vendor', 'model', 'serial', 'os_version', 'mgmt_host', 'access', 'last_log', 'equip_class', 'pms'])); },
            all("SELECT * FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL AND is_active=1 ORDER BY name", [$c['id']]));
        $cs[] = ['id' => (int)$c['id'], 'name' => $c['name'], 'my_role' => $c['kind'] ?: '', 'equipment' => $eqs];
    }
    $o = ['at' => now(), 'customers' => $cs, 'cmd_scripts' => cmd_scripts_all()];
    if ($main) $o += ['scope' => $sc, 'gone' => collector_gone(collector_ids(g('known_c')), collector_ids(g('known_e')))];
    out($o);
});

/* ===== MRS 수집기 (윈도우 프로그램, 2026-12-15) =====
   사용자 지시 2026-12-15: NetAppInspector 를 오프라인 수집기 안에 넣고, 고객·장비가 MRS 에 있으면 가져다 쓰고, 없어서 수집기에서 입력했으면
   인터넷이 될 때 MRS 에 고객·장비를 자동 등록하고 그 고객에 로그를 등록. 결과는 바탕화면이 아니라 수집기 안에 보관했다가 자동으로 올림.
   - 로그인: 수집기는 collect/login(아이디·비밀번호, 2026-12-16~)으로 수집기 열쇠를 한 번 받아 암호화해 둠 (예전: auth/login+메일 코드 → collect/token). 이후 X-MRS-Collector 머리글로 collect/ 길만 씀.
   - 자동 등록은 로그 올리기 권한만 있으면 됨 (감사 기록에 '수집기 자동 등록'). 같은 이름 고객·같은 시리얼/이름 장비가 있으면 새로 만들지 않고 그것을 씀.
   - 같은 장비에 내용이 똑같은 로그가 이미 있으면 새로 저장하지 않음 (기존 중복 규칙 그대로) → duplicate 로 알림. */
const COLLECTOR_MAX_TOKENS = 20;
function collector_hash($tk) { return hash('sha256', 'mrs-collector|' . $tk); }
function collector_user($tk) {
    if (!preg_match('/^[a-f0-9]{64}$/', $tk) || !has_table('mrs_collector_token')) return null;
    $t = one("SELECT * FROM mrs_collector_token WHERE token_hash=? AND revoked_at IS NULL", [collector_hash($tk)]); if (!$t) return null;
    $u = one("SELECT * FROM mrs_user WHERE id=? AND is_active=1", [$t['user_id']]); if (!$u) return null;
    if (substr((string)$t['last_used_at'], 0, 16) !== substr(now(), 0, 16)) upd('mrs_collector_token', ['last_used_at' => now(), 'last_ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)], $t['id']);
    $GLOBALS['MRS_COLLECTOR_TOKEN'] = (int)$t['id'];
    return $u;
}
function collector_tok_out($t) { return ['id' => (int)$t['id'], 'device' => $t['device'], 'created_at' => substr((string)$t['created_at'], 0, 16), 'last_used_at' => substr((string)$t['last_used_at'], 0, 16), 'last_ip' => (string)$t['last_ip'], 'current' => (int)($GLOBALS['MRS_COLLECTOR_TOKEN'] ?? 0) === (int)$t['id']]; }
// 수집기 열쇠 받기: 화면(세션)으로 로그인한 상태에서만. 같은 PC 이름으로 다시 받으면 예전 열쇠는 끊음
function collector_issue($u, $in, $how) {
    $dev = s($in['device'] ?? '', 100) ?: 'PC';
    q("UPDATE mrs_collector_token SET revoked_at=? WHERE user_id=? AND device=? AND revoked_at IS NULL", [now(), $u['id'], $dev]);
    if ((int)val("SELECT COUNT(*) FROM mrs_collector_token WHERE user_id=? AND revoked_at IS NULL", [$u['id']]) >= COLLECTOR_MAX_TOKENS) fail('연결된 수집기가 너무 많습니다. MRS [오프라인 수집함]에서 쓰지 않는 수집기를 끊은 뒤 다시 하세요.', 409);
    $tk = bin2hex(random_bytes(32)); $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $id = ins('mrs_collector_token', ['user_id' => $u['id'], 'token_hash' => collector_hash($tk), 'device' => $dev, 'created_at' => now(), 'last_used_at' => now(), 'last_ip' => $ip]);
    ins('mrs_audit_log', ['at' => now(), 'user_id' => $u['id'], 'user_name' => mb_substr(($u['full_name'] ?: $u['username']), 0, 110), 'action' => 'collector.token',
        'target' => mb_substr($dev, 0, 150), 'detail' => "수집기 연결 #$id ($how)", 'ip' => $ip]);
    return ['token' => $tk, 'id' => (int)$id, 'device' => $dev, 'user' => user_out($u)];
}
route('POST', 'collect/token', function () use ($in) {
    $u = need('log.upload'); if (!empty($GLOBALS['MRS_COLLECTOR_TOKEN'])) fail('수집기 열쇠로는 새 열쇠를 받을 수 없습니다. 다시 로그인하세요.', 403);
    out(collector_issue($u, $in, '화면 로그인'));
});
/* 수집기 연결: 아이디·비밀번호만 (메일 인증 코드 없이). 사용자 지시 2026-12-16 "수집기에서는 아이디 패스워드로 연결되게 해주고".
   화면 로그인과 같은 비밀번호 확인·5번 틀리면 10분 잠김. 받은 열쇠는 collect/ 길(목록 받기·로그 올리기)만 쓸 수 있고 MRS 화면에서 끊을 수 있음.
   비밀번호만으로 열쇠가 나가므로, 메일이 설정된 계정에는 "새 수집기가 연결됨" 알림 메일을 보냄 (본인이 아니면 바로 끊고 비밀번호를 바꾸도록). */
route('POST', 'collect/login', function () use ($in) {
    $u = auth_password_check($in); $u['perms'] = effective_perms($u);
    if (!in_array('log.upload', $u['perms'], true)) fail('로그 올리기 권한이 있는 MRS 계정만 수집기에 연결할 수 있습니다.', 403);
    $r = collector_issue($u, $in, '수집기에서 아이디·비밀번호');
    if (mail_ready() && filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
        try { $company = conf('company_name') ?: 'MRS';
            $text = "MRS 계정({$u['username']})으로 MRS 수집기가 연결되었습니다.\n\nPC 이름: {$r['device']}\n시각: " . now() . "\nIP: " . ($_SERVER['REMOTE_ADDR'] ?? '') .
                "\n\n직접 연결하지 않았다면 MRS [오프라인 수집함]에서 이 수집기 연결을 끊고 비밀번호를 바꾼 뒤 관리자에게 알려 주세요.";
            mail_send([$u['email']], [], "[$company] MRS 수집기 연결 알림", $text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')), []);
        } catch (Throwable $e) { error_log('MRS 수집기 연결 알림 메일 실패: ' . $e->getMessage()); }
    }
    out($r);
});
// mrs_version: 수집기 [MRS 연결] 창에 연결된 MRS 버전을 보여 줌 (사용자 지시 2026-12-16 "버전정보도 계속 업데이트 해줘 헷갈리게 하지 말고")
function mrs_app_version() { return preg_match('/mrs-shell-v(\d+(?:\.\d+){0,2})/', (string)@file_get_contents(dirname(__DIR__, 2) . '/sw.js'), $m) ? (strpos($m[1], '.') === false ? '1.0.' . $m[1] : $m[1]) : ''; }
route('GET', 'collect/me', function () { $u = need('log.upload'); out(['user' => user_out($u), 'at' => now(), 'collector' => (int)($GLOBALS['MRS_COLLECTOR_TOKEN'] ?? 0), 'mrs_version' => mrs_app_version()]); });
// 내 수집기 목록 · 끊기 (MRS 화면의 오프라인 수집함, 또는 수집기의 [MRS 연결 끊기])
// 윈도우 수집기 설치 파일 (GitHub 자동 빌드에서 받아 이 자리에 올림). 2026-12-15: 시작 메뉴·바탕화면 바로가기를 만드는 설치 프로그램
// MRS_Collector_Setup.exe 를 먼저 찾고, 없으면 예전 단일 실행 파일 MRS_Collector.exe
const COLLECTOR_APPS = ['download/MRS_Collector_Setup.exe', 'download/MRS_Collector.exe'];
route('GET', 'collect/tokens', function () { $u = need('log.upload'); $app = null;
    foreach (COLLECTOR_APPS as $rel) { $f = dirname(__DIR__, 2) . '/' . $rel; if (is_file($f)) { $app = ['url' => $rel, 'name' => basename($rel), 'size' => filesize($f), 'at' => date('Y-m-d H:i', filemtime($f)), 'setup' => strpos($rel, '_Setup') !== false]; break; } }
    out(['items' => array_map('collector_tok_out', all("SELECT * FROM mrs_collector_token WHERE user_id=? AND revoked_at IS NULL ORDER BY id DESC", [$u['id']])), 'app' => $app]); });
route('DELETE', 'collect/tokens/(\d+)', function ($id) {
    $u = need('log.upload'); $t = one("SELECT * FROM mrs_collector_token WHERE id=? AND revoked_at IS NULL", [$id]);
    if (!$t || ((int)$t['user_id'] !== (int)$u['id'] && !can_manage_user($u, (int)$t['user_id']))) fail('수집기 연결을 찾을 수 없습니다.', 404);
    upd('mrs_collector_token', ['revoked_at' => now()], $id); audit('collector.revoke', $t['device'], '수집기 연결 #' . $id); out(['ok' => true]);
});
/* 이름 비교: 앞뒤·중간 빈칸과 대소문자를 무시 ("(주) 데이터넥스" = "(주)데이터넥스") */
function collector_key($s) { return mb_strtolower(preg_replace('/\s+/u', '', (string)$s)); }
function collector_find_customer($name) {
    $k = collector_key($name); if ($k === '') return null;
    foreach (all("SELECT id, name, contract_ended_at FROM mrs_customer ORDER BY (contract_ended_at IS NULL OR contract_ended_at='') DESC, id") as $c) if (collector_key($c['name']) === $k) return $c;
    return null;
}
function collector_find_legacy($name) { // 기존 고객 DB(PMS)에 같은 이름이 꼭 하나 있으면 그 고객과 잇기
    $t = legacy_table(); if (!$t) return null; [$sql, $ext, $where, $q] = legacy_select($t); $k = collector_key($name); $hit = [];
    foreach (all("$sql WHERE $where") as $r) if (collector_key($r['name']) === $k) $hit[] = legacy_row($r, $ext);
    return count($hit) === 1 && !one("SELECT id FROM mrs_customer WHERE legacy_customer_id=?", [$hit[0]['id']]) ? $hit[0] : null;
}
function collector_customer($in, $u, &$made) {
    $made = false; $cid = (int)($in['customer_id'] ?? 0);
    // MRS 번호를 붙여 보냈는데 그 고객을 MRS 에서 지웠으면 새로 만들지 않고 거절 (2026-12-16: 지운 고객이 수집기 로그로 되살아나지 않게)
    if ($cid) { $c = one("SELECT id, name FROM mrs_customer WHERE id=?", [$cid]); if ($c) return $c;
        fail("MRS 에서 삭제된 고객입니다(번호 $cid). 수집기 [수집한 로그]에서 [올릴 곳 바꾸기]로 다른 고객·장비를 골라 주세요.", 410); }
    $name = s($in['customer_name'] ?? '', 200); if ($name === '') fail('고객 이름이 없습니다.');
    if ($c = collector_find_customer($name)) return $c;
    $lg = collector_find_legacy($name); $by = $u['full_name'] ?: $u['username'];
    $id = ins('mrs_customer', ['name' => $lg ? $lg['name'] : $name, 'address' => $lg ? $lg['address'] : s($in['customer_address'] ?? '', 500), 'site' => '', 'legacy_customer_id' => $lg ? $lg['id'] : null,
        'memo' => "MRS 수집기에서 자동 등록 ($by, " . substr(now(), 0, 16) . ')', 'created_at' => now(), 'updated_at' => now()]);
    assign_set((int)$id, (int)$u['id']); // 현장에서 수집한 엔지니어를 정 담당으로 (나중에 관리자·팀장이 바꿀 수 있음)
    audit('customer.create', $name, '수집기 자동 등록' . ($lg ? ' · 기존 고객 DB와 이음' : '')); $made = true;
    return one("SELECT id, name FROM mrs_customer WHERE id=?", [$id]);
}
function collector_equipment($cid, $in, &$made) {
    $made = false; $eid = (int)($in['equipment_id'] ?? 0);
    if ($eid) { // MRS 번호로 왔으면 그 장비만 씀: 지웠거나 다른 고객으로 옮겼거나 파기했으면 새로 만들지 않고 거절 (2026-12-16)
        $e = one("SELECT * FROM mrs_equipment WHERE id=?", [$eid]); $how = '수집기 [수집한 로그]에서 [올릴 곳 바꾸기]로 다른 장비를 골라 주세요.';
        if (!$e) fail("MRS 에서 삭제된 장비입니다(번호 $eid). $how", 410);
        if ((int)$e['customer_id'] !== (int)$cid) fail("'{$e['name']}' 장비는 MRS 에서 다른 고객으로 옮겨졌습니다. $how", 410);
        if ($e['disposed_at']) fail("'{$e['name']}' 장비는 MRS 에서 파기 처리되어 로그를 올릴 수 없습니다. $how", 410);
        return $e; }
    $name = s($in['equipment_name'] ?? '', 100); $ser = s($in['serial'] ?? '', 200); if ($name === '') fail('장비 이름이 없습니다.');
    $pms = function_exists('pms_eq_sync_customer') && pms_eq_sync_customer($cid); // PMS 대상장비를 먼저 가져와 같은 시리얼이면 그 장비에 올림 (중복 장비를 만들지 않음)
    $rows = all("SELECT * FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL ORDER BY id", [$cid]);
    if ($ser !== '') foreach ($rows as $e) if ($e['serial'] && (stripos($e['serial'], $ser) !== false || pms_serial_match($e['serial'], $ser))) return $e;
    foreach ($rows as $e) if (collector_key($e['name']) === collector_key($name)) return $e;
    $nodes = []; foreach ((array)jd((string)($in['nodes'] ?? ''), []) as $n) { $nn = s($n['node'] ?? '', 60); $ip = s($n['ip'] ?? '', 60); if ($nn !== '' && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) $nodes[$nn] = $ip; }
    $mode = ($in['mode'] ?? '') === '7mode' ? '7mode' : 'cdot';
    $d = ['name' => $name, 'vendor' => 'NetApp', 'model' => s($in['model'] ?? '', 100), 'serial' => $ser, 'os_version' => '', 'memo' => 'MRS 수집기에서 자동 등록 (' . ($mode === '7mode' ? '7-Mode' : 'cDOT') . ')',
        'is_active' => 1, 'equip_class' => $pms ? 'self' : 'maint', /* PMS 동기화가 켜져 있는데 PMS 대상장비에 없으면 자체 지원 (대상 밖은 대부분 자체 지원, 사용자 2026-12-16. 나중에 PMS 에 들어오면 동기화 때 유지보수로 바뀜) */ 'mgmt_host' => $nodes ? (string)array_values($nodes)[0] : '', 'access_info' => $nodes ? je(['cluster_mgmt' => '', 'node_mgmt' => $nodes, 'sp' => [], 'at' => now()]) : null,
        'customer_id' => (int)$cid, 'created_at' => now(), 'updated_at' => now()];
    $id = ins('mrs_equipment', $d); audit_eq('equipment.create', $id, $name, '수집기 자동 등록' . ($pms ? ' · PMS 대상장비에 없어 자체 지원' : '')); $made = true;
    return one("SELECT * FROM mrs_equipment WHERE id=?", [$id]);
}
// 수집기 → MRS: 로그 한 개 (+ 필요하면 고객·장비 자동 등록)
route('POST', 'collect/sync', function () {
    $u = need('log.upload'); $in = $_POST; $files = upload_list('files');
    if (count($files) !== 1) fail('로그 파일을 한 개씩 올립니다. (서버 post_max_size 한도를 넘었을 수 있습니다)');
    $f = $files[0]; if ($f['error'] !== UPLOAD_ERR_OK) fail($f['name'] . ': ' . upload_err($f['error'])); if ($f['size'] > 200 * 1048576) fail($f['name'] . ': 200MB 를 초과합니다.', 413);
    $cust = collector_customer($in, $u, $cmade); $cid = (int)$cust['id'];
    $eq = collector_equipment($cid, $in, $emade);
    $at = trim((string)($in['collected_at'] ?? '')); $kind = s($in['kind'] ?? '', 40);
    $one = log_store_one($cid, $eq, $f, ['in_ts' => $at !== '' ? strtotime($at) : false, 'note' => 'MRS 수집기' . ($kind !== '' ? " · $kind" : '') . ' · ' . ($u['full_name'] ?: $u['username']), 'ts' => time()]);
    if (!$one['dup']) { // 장비 칸이 비어 있으면 로그에서 읽은 값(사실)으로 채움: 모델·OS 버전
        $sys = (array)(jd((string)val("SELECT parsed FROM mrs_log_file WHERE id=?", [$one['id']]), [])['system'] ?? []); $fill = [];
        $e2 = one("SELECT model, os_version FROM mrs_equipment WHERE id=?", [$eq['id']]);
        if (trim((string)$e2['model']) === '' && !empty($sys['model'])) $fill['model'] = mb_substr((string)$sys['model'], 0, 100);
        if (trim((string)$e2['os_version']) === '' && !empty($sys['os_version'])) $fill['os_version'] = mb_substr((string)$sys['os_version'], 0, 100);
        if ($fill) upd('mrs_equipment', $fill + ['updated_at' => now()], $eq['id']);
    }
    audit('log.upload', $cust['name'], 'MRS 수집기: ' . $f['name'] . ($one['dup'] ? ' (같은 파일이 이미 있어 새로 저장 안 함)' : ''));
    $names = eq_names($cid);
    out(['customer' => ['id' => $cid, 'name' => $cust['name'], 'created' => $cmade], 'equipment' => ['id' => (int)$eq['id'], 'name' => $eq['name'], 'created' => $emade],
        'duplicate' => $one['dup'], 'log' => log_out(one("SELECT * FROM mrs_log_file WHERE id=?", [$one['id']]), $names), 'warnings' => $one['warn']]);
});
// 수집기가 예전에 올린 로그·성능 아카이브가 MRS 에 아직 있는지 확인 (2026-12-16 사용자 요청: "MRS에서 지웠을수도 있으니 확인하여 서버에 없으면
// 올렸으나 서버에는 지워짐을 알아 볼수있게"). 번호만 받아 남아 있는 번호만 돌려줌. 수집기는 지워진 것을 다시 올리지 않고 표시만 함.
route('POST', 'collect/exists', function () use ($in) {
    need('log.upload'); $r = []; $src = $in ?: $_POST;
    foreach (['logs' => 'mrs_log_file', 'perf' => 'mrs_perf_archive'] as $k => $t) {
        $ids = collector_ids($src[$k] ?? ''); $r[$k] = [];
        foreach (array_chunk($ids, 500) as $part)
            foreach (q("SELECT id FROM $t WHERE id IN (" . implode(',', $part) . ")")->fetchAll() as $row) $r[$k][] = (int)$row['id'];
    }
    out($r + ['at' => now()]);
});
// 수집기 → MRS: 성능 아카이브(perf_archive.7z 등) 원본을 나눠 올리고, 수집기가 PC 에서 풀어 만든 요약을 보냄 (2026-12-15 사용자 요청
// "넷앱스토리지에서 나오는 perf_status나 아카이브 자료, 오토서포트자료 들을 등록"). 화면의 성능 아카이브 올리기와 같은 규칙(이름·크기 같으면 중복).
// 고객·장비가 MRS 에 없으면 로그와 같은 규칙으로 자동 등록.
function collector_perf_own($id, $u) {
    $r = perf_get($id);
    if ((int)$r['uploaded_by'] !== (int)$u['id']) fail('이 수집기가 시작한 성능 아카이브가 아닙니다.', 403);
    return $r;
}
route('POST', 'collect/perf', function () use ($in) {
    $u = need('log.upload');
    $cust = collector_customer($in, $u, $cmade); $cid = (int)$cust['id'];
    $eq = collector_equipment($cid, $in, $emade);
    $r = perf_start_one($u, $eq, $in);
    out(['customer' => ['id' => $cid, 'name' => $cust['name'], 'created' => $cmade], 'equipment' => ['id' => (int)$eq['id'], 'name' => $eq['name'], 'created' => $emade], 'perf' => $r]);
});
route('POST', 'collect/perf/(\d+)/chunk', function ($id) { $u = need('log.upload'); collector_perf_own($id, $u); out(perf_chunk_one($id)); });
route('POST', 'collect/perf/(\d+)/summary', function ($id) use ($in) { $u = need('log.upload'); collector_perf_own($id, $u); out(perf_summary_one($id, $in)); });
