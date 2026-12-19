<?php
/* MRS 전 과정 회귀 시험 — 사용자가 요청해 반영된 동작을 하나씩, 실제 API 를 불러 확인합니다.
   실행: php tests/mrs/e2e_tests.php            (임시 폴더에 SQLite 시험 사이트를 새로 깔고, 끝나면 지웁니다)
         E2E_KEEP=1 php tests/mrs/e2e_tests.php (끝난 뒤 시험 사이트를 남겨 직접 열어 볼 때)
   운영 서버·운영 DB 는 건드리지 않습니다. 메일·AI 는 설정하지 않은 상태(메일 안 나감, 규칙 기반 초안)로 봅니다.
   새 기능을 넣거나 고칠 때: 여기에 그 요청을 한 줄 이상 더하고, 전체가 통과하는지 본 뒤 올립니다.
   각 묶음 제목의 "요청 N" 은 프로젝트 요청 사항 번호, 날짜는 사용자가 지시한 날입니다. */
require __DIR__ . '/e2e_lib.php';
e2e_start();
function one_row($pdo, $sql) { return $pdo->query($sql)->fetch(PDO::FETCH_ASSOC) ?: []; }

section('요청 12·14 · 설치, PC 에 설치(MRS 아이콘), 화면 파일');
[$c, $html] = page('index.php');
eq('첫 화면이 열림', $c, 200);
has('앱 이름표(manifest) 연결', $html, 'manifest.webmanifest');
$mf = json_decode(substr(page('manifest.webmanifest')[1], strpos(page('manifest.webmanifest')[1], '{')), true);
has('설치 이름이 MRS', (string)($mf['short_name'] ?? ''), 'MRS');
ok('설치 아이콘 192·512 가 있음', count(array_filter($mf['icons'] ?? [], function ($i) { return page($i['src'])[0] === 200; })) >= 2, $mf['icons'] ?? null);
// 2026-12-11 "데스크탑앱 모양을 PMS랑 똑같이 하고 색깔톤만 다르게" → 사용자 선택 "설치 아이콘만": PMS 아이콘과 같은 모양(네모 꽉 찬 어두운 바탕), 색 톤은 보라
ok('설치 아이콘: 192 · 512 · 휴대폰용 세 가지 모두 제 크기의 네모 꽉 찬 PNG 이고 모서리가 투명하지 않은 어두운 바탕 (PMS 아이콘과 같은 모양)', count($mf['icons'] ?? []) === 3 && !array_filter($mf['icons'], function ($i) { $b = page($i['src'])[1]; $b = substr($b, strpos($b, "\r\n\r\n") + 4); $im = @getimagesizefromstring($b); [$w] = explode('x', $i['sizes']); if (!$im || $im[0] !== (int)$w || $im[1] !== (int)$w) return true; if (!function_exists('imagecreatefromstring')) return false; $g = imagecreatefromstring($b); $c = imagecolorsforindex($g, imagecolorat($g, 0, 0)); return $c['alpha'] !== 0 || $c['red'] + $c['green'] + $c['blue'] > 120; }), $mf['icons'] ?? null);
// 2026-12-11 "앱아이콘이 자동을 업데이트가 안되네": Chrome 144 부터는 아이콘 주소가 같으면 그림이 바뀌어도 설치한 앱 아이콘을 다시 받지 않음 → 아이콘을 바꿀 때마다 주소 뒤 ?v= 번호를 올림
ok('설치 아이콘 주소에 판 번호(?v=)가 붙어 있고 세 아이콘이 같은 번호 (아이콘 그림을 바꾸면 이 번호를 올려야 이미 설치한 PC 에 새 아이콘이 제안됨)', count(array_unique(array_map(function ($i) { return preg_match('/\\.png\\?v=(\\d+)$/', $i['src'], $x) ? $x[1] : 'none' . $i['src']; }, $mf['icons'] ?? []))) === 1 && preg_match('/\\?v=[2-9]\\d*$/', $mf['icons'][0]['src'] ?? ''), $mf['icons'] ?? null);
ok('아이콘 색 톤은 PMS(파랑)와 다른 보라: 오른쪽 위 빛이 파랑보다 붉은 기가 많음', (function () { if (!function_exists('imagecreatefromstring')) return true; $b = page('assets/icons/mrs-512.png')[1]; $g = imagecreatefromstring(substr($b, strpos($b, "\r\n\r\n") + 4)); $c = imagecolorsforindex($g, imagecolorat($g, 480, 20)); return $c['blue'] > 150 && $c['red'] > $c['green']; })());
// 2026-12-11 "메인화면에 갱신된 프로그램 버전정보를 수정할때마다 갱신해줘"
preg_match('/<meta name="mrs-version" content="(\\d+\\.\\d+\\.\\d+)\\|(\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2})">/', $html, $vm); preg_match('/mrs-shell-v(\\d+\\.\\d+\\.\\d+)/', page('sw.js')[1], $sm);
ok('첫 화면의 버전이 sw.js 의 버전과 같고(주.부.수, 2026-12-18 "2.x.x" 로 2.0.0 부터) 갱신 일시가 붙음', $vm && $sm && $vm[1] === $sm[1] && version_compare($vm[1], '2.0.0', '>='), [$vm, $sm[1] ?? null]);
ok('갱신 일시는 가장 늦게 바뀐 파일의 시각: 파일을 올리면 저절로 바뀜', (function () use ($vm) { global $E2E; $f = $E2E['dir'] . '/mrs/api/inc/util.php'; touch($f, strtotime('2031-03-04 05:06:00 Asia/Seoul')); clearstatcache(); $h = page('index.php')[1]; touch($f); return strpos($h, '|2031-03-04 05:06">') !== false; })());
preg_match_all('#<script src="(assets/js/[a-z]+\.js)#', $html, $m);
ok('화면 파일을 모두 부르고 모두 있음', count($m[1]) >= 17 && !array_filter($m[1], function ($s) { return page($s)[0] !== 200; }), $m[1]);
$sw = page('sw.js')[1];
ok('오프라인용 목록(sw.js)과 첫 화면이 부르는 파일이 같음', !array_filter($m[1], function ($s) use ($sw) { return strpos($sw, '"' . basename($s, '.js') . '"') === false; }));
eq('로그인 전에는 API 를 못 씀', get('customers', 'nobody')[0], 401);
eq('화면이 붙이는 머리 없이 보낸 저장 요청은 막음', (function () { global $E2E; $ch = curl_init($E2E['base'] . 'api/index.php?p=auth/login'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}']); curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return $c; })(), 403);
eq('data 폴더는 밖에서 못 엶(.htaccess 가 있음)', is_file($E2E['dir'] . '/mrs/data/.htaccess'), true);

section('요청 15 · 로그인, 사용자 등록·수정·삭제, 권한');
$r = login('admin'); eq('관리자 로그인', $r[0], 200);
eq('틀린 비밀번호는 거절', call('POST', 'auth/login', ['username' => 'admin', 'password' => 'wrong-pass-1!'], 'x1')[0] >= 400, true);
$perms = get('permissions')[1];
ok('권한 목록과 역할(관리자·팀장·엔지니어·조회자)', isset($perms['permissions']['report.create'], $perms['roles']['engineer'], $perms['roles']['viewer']), array_keys($perms['roles'] ?? []));
$dept = post('depts', ['name' => '기술1팀'])[1]; $deptId = (int)($dept['id'] ?? ($dept[0]['id'] ?? 0));
if (!$deptId) { $ds = get('depts')[1]; $deptId = (int)($ds[0]['id'] ?? 0); }
ok('부서 만들기', $deptId > 0, $dept);
$mk = function ($u, $name, $role, $extra = []) use ($deptId) { return post('users', ['username' => $u, 'full_name' => $name, 'password' => E2E_PW, 'role' => $role, 'email' => '', 'dept_id' => $deptId, 'is_active' => true] + $extra); };
$r = $mk('eng1', '김엔지', 'engineer'); eq('엔지니어 등록', $r[0], 200); $eng1 = (int)($r[1]['id'] ?? 0);
$r = $mk('eng2', '박엔지', 'engineer'); $eng2 = (int)($r[1]['id'] ?? 0);
$r = $mk('lead1', '이팀장', 'manager'); $lead1 = (int)($r[1]['id'] ?? 0);
$r = $mk('view1', '최조회', 'viewer'); $view1 = (int)($r[1]['id'] ?? 0);
ok('같은 아이디는 두 번 못 만듦', $mk('eng1', '중복', 'engineer')[0] >= 400);
ok('약한 비밀번호는 거절', post('users', ['username' => 'weak1', 'full_name' => '약함', 'password' => '1234', 'role' => 'engineer'])[0] >= 400);
foreach (['eng1', 'eng2', 'lead1', 'view1'] as $u) { $r = login($u); if ($r[0] !== 200) ok("$u 로그인", false, $r[1]); }
eq('조회자는 고객을 못 만듦', post('customers', ['name' => '안됨'], 'view1')[0], 403);
eq('엔지니어는 사용자를 못 만듦', post('users', ['username' => 'zz1', 'full_name' => 'zz', 'password' => E2E_PW, 'role' => 'engineer'], 'eng1')[0], 403);
$r = put("users/$view1", ['username' => 'view1', 'full_name' => '최조회', 'role' => 'viewer', 'is_active' => true, 'overrides' => ['customer.edit' => true]]);
ok('사용자별로 권한을 더 줄 수 있음', $r[0] === 200 && in_array('customer.edit', $r[1]['permissions'] ?? [], true), $r[1]);
put("users/$view1", ['username' => 'view1', 'full_name' => '최조회', 'role' => 'viewer', 'is_active' => true, 'overrides' => []]);
$r = $mk('tmp1', '임시', 'engineer'); $tmp1 = (int)($r[1]['id'] ?? 0);
eq('사용자 삭제', del("users/$tmp1")[0], 200);
ok('지운 사용자는 목록에 없음', !in_array('tmp1', array_column(get('users')[1], 'username'), true));
ok('감사 기록에 남음', (function () { $a = get('audit')[1]; $rows = $a['items'] ?? $a; return (bool)array_filter((array)$rows, function ($x) { return strpos((string)($x['action'] ?? ''), 'user.') === 0; }); })());

section('요청 1·2·13 · 고객 DB: 기존 PMS 고객 연결, 고객·전산담당자 등록·수정·삭제');
// 기존 DB 에 테이블만 더하는 방식인지: mrs_ 로 시작하는 표만 만들고, PMS 표(pms_customers)는 읽기만 함
$dbf = glob($E2E['dir'] . '/mrs/data/*.sqlite')[0]; $pdo = new PDO('sqlite:' . $dbf); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$tabs = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
ok('MRS 가 만든 표는 모두 mrs_ 로 시작', !array_filter($tabs, function ($t) { return strpos($t, 'mrs_') !== 0; }), $tabs);
$pdo->exec("CREATE TABLE pms_customers (id INTEGER PRIMARY KEY, name TEXT, address TEXT, code TEXT, phone TEXT, contact1 TEXT, contact1_phone TEXT, contact1_email TEXT, contact2 TEXT, contact2_phone TEXT, is_active INTEGER DEFAULT 1)");
$pdo->exec("INSERT INTO pms_customers (id,name,address,code,contact1,contact1_phone,contact1_email) VALUES (501,'피엠에스은행','서울 중구 1','PB','홍길동','010-1111-2222','hong@example.com'),(502,'피엠에스병원','경기 평택 2','PH','','','')");
$r = get('legacy/customers')[1];
ok('PMS 고객 목록을 읽음(고객명·주소)', ($r['enabled'] ?? false) && count($r['items']) === 2 && $r['items'][0]['address'] !== '', $r);
$r = post('legacy/customers/501/link', ['kind' => 'main']); $cPms = (int)($r[1]['id'] ?? 0);
ok('PMS 고객을 MRS 고객으로 연결(이름·주소 그대로)', $r[0] === 200 && $r[1]['name'] === '피엠에스은행' && $r[1]['address'] === '서울 중구 1' && $r[1]['linked'] === true, $r[1]);
$pc = get("customers/$cPms")[1]['contacts'] ?? [];
ok('PMS 담당자를 전산담당자 첫 값으로 가져옴', ($pc[0]['name'] ?? '') === '홍길동' && ($pc[0]['email'] ?? '') === 'hong@example.com', $pc);
$pdo->exec("UPDATE pms_customers SET address='서울 중구 99' WHERE id=501");
post('legacy/sync'); eq('PMS 에서 주소가 바뀌면 [동기화]로 따라옴', get("customers/$cPms")[1]['address'], '서울 중구 99');
eq('PMS 표는 그대로(줄 수 변함 없음)', (int)$pdo->query('SELECT COUNT(*) FROM pms_customers')->fetchColumn(), 2);
// MRS 에서 따로 등록
$r = post('customers', ['name' => '시험고객A', 'address' => '서울 시험로 1', 'site' => '본사', 'inspect_cycle' => 3]); $cA = (int)($r[1]['id'] ?? 0);
ok('신규 고객 등록(MRS 단독)', $r[0] === 200 && $cA > 0 && $r[1]['linked'] === false, $r[1]);
$r = put("customers/$cA", ['name' => '시험고객A', 'address' => '서울 시험로 2', 'site' => '본사', 'inspect_cycle' => 3, 'memo' => '메모']);
eq('고객 수정', $r[1]['address'] ?? '', '서울 시험로 2');
$r = post("customers/$cA/contacts", ['name' => '운영담당', 'email' => 'ops@example.com', 'phone' => '010', 'department' => '전산팀', 'is_primary' => true, 'receive_reports' => true, 'sign_role' => 'ops']); $ctOps = (int)($r[1]['id'] ?? 0);
ok('전산담당자 등록', $r[0] === 200 && $ctOps > 0, $r[1]);
$r = post("customers/$cA/contacts", ['name' => '유지보수담당', 'email' => 'maint@example.com', 'sign_role' => 'maint', 'receive_reports' => true]); $ctMt = (int)($r[1]['id'] ?? 0);
$r = put("contacts/$ctOps", ['name' => '운영담당', 'email' => 'ops@example.com', 'phone' => '010-9', 'department' => '전산팀', 'is_primary' => true, 'receive_reports' => true, 'sign_role' => 'ops']);
ok('전산담당자 수정', $r[0] === 200, $r[1]);
$r = post("customers/$cA/contacts", ['name' => '지울사람', 'email' => 'del@example.com']); $ctDel = (int)($r[1]['id'] ?? 0);
eq('전산담당자 삭제', del("contacts/$ctDel")[0], 200);
ok('담당자 목록에 두 명', count(get("customers/$cA")[1]['contacts']) === 2);
ok('이메일 없는 서명 담당자는 거절', post("customers/$cA/contacts", ['name' => '메일없음', 'sign_role' => 'ops'])[0] >= 400);
$r = post('customers', ['name' => '지울고객']); $cDel = (int)$r[1]['id'];
eq('고객 삭제', del("customers/$cDel")[0], 200);
eq('지운 고객은 없음', get("customers/$cDel")[0], 404);
// 정/부 담당
$r = post("customers/$cA/assign", ['kind' => 'main'], 'eng1');
ok('내가 정 담당하기', $r[0] === 200 && (get("customers/$cA", 'eng1')[1]['my_role'] ?? '') === 'main', $r[1]);
eq('다른 사람에게는 부 사이트', get("customers/$cA", 'eng2')[1]['my_role'] ?? '', 'sub');

section('장비 등록·구분(유지보수/퍼콜/임의)·유지보수 중단·파기 (2026-12-03)');
$mkEq = function ($cid, $name, $x = []) { return post("customers/$cid/equipment", ['name' => $name, 'vendor' => 'NetApp', 'model' => 'FAS2720'] + $x); };
$r = $mkEq($cA, 'TESTA'); $e1 = (int)($r[1]['id'] ?? 0);
ok('장비 등록, 구분 기본값은 유지보수', $r[0] === 200 && $r[1]['equip_class'] === 'maint', $r[1]);
$e2 = (int)$mkEq($cA, 'TESTB')[1]['id']; $e3 = (int)$mkEq($cA, 'TESTC')[1]['id']; $e4 = (int)$mkEq($cA, 'TESTD')[1]['id']; $e5 = (int)$mkEq($cA, 'TESTE', ['equip_class' => 'percall'])[1]['id'];
eq('퍼콜 장비로 등록', get("customers/$cA")[1]['equipment'][4]['equip_class'] ?? '', 'percall');
$r = put("equipment/$e5", ['name' => 'TESTE', 'vendor' => 'NetApp', 'model' => 'FAS2750', 'equip_class' => 'adhoc', 'installed_at' => '2019-03-01']);
ok('장비 수정(구분·모델·설치일)', $r[0] === 200 && $r[1]['equip_class'] === 'adhoc' && $r[1]['model'] === 'FAS2750' && $r[1]['installed_at'] === '2019-03-01', $r[1]);
ok('설치일은 오늘보다 뒤일 수 없음', put("equipment/$e5", ['name' => 'TESTE', 'installed_at' => '2099-01-01'])[0] >= 400);
ok('유지보수 중단은 사유가 필수', post("equipment/$e4/maint", ['off' => true, 'reason' => ''])[0] >= 400);
$r = post("equipment/$e4/maint", ['off' => true, 'reason' => '계약 변경']);
ok('유지보수 중단(사유 기록)', $r[0] === 200 && (function () use ($cA, $e4) { foreach (get("customers/$cA")[1]['equipment'] as $e) if ($e['id'] === $e4) return $e['maint_off'] && $e['maint_off_reason'] === '계약 변경'; })(), $r[1]);
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e4]]);
ok('유지보수 중단 장비로는 새 보고서를 못 만듦', $r[0] >= 400 && mb_strpos(detail($r), '유지보수가 중단') !== false, $r[1]);
eq('유지보수 재개', post("equipment/$e4/maint", ['off' => false, 'reason' => '재계약'])[0], 200);
$h = get("equipment/$e4/history")[1];
ok('장비 이력에 중단·재개가 남음', count(array_filter($h['events'] ?? $h['audit'] ?? [], function ($x) { return in_array($x['action'] ?? '', ['유지보수 중단', '유지보수 재개'], true); })) === 2, $h['events'] ?? null);
$eX = (int)$mkEq($cA, 'TESTX')[1]['id'];
eq('장비 파기', post("equipment/$eX/dispose", ['note' => '반납'])[0], 200);
ok('파기 장비에는 로그를 못 올림', upload("customers/$cA/logs", ['equipment_id' => $eX], 'x.txt', fx_log())[0] >= 400);
eq('파기 되돌리기', post("equipment/$eX/restore")[0], 200);
eq('장비 삭제', del("equipment/$eX")[0], 200);

section('요청 4 · 로그 올리기: 장비별·시점별 보관과 조회, 사실만 기록 (2026-11-30, 2026-12-01)');
$r = upload("customers/$cA/logs", ['equipment_id' => $e1], 'TESTA_20240814.txt', fx_log(['name' => 'TESTA'])); $l1 = (int)($r[1][0]['id'] ?? 0);
ok('로그를 장비를 정해 올림', $r[0] === 200 && $l1 > 0 && $r[1][0]['equipment_id'] === $e1, $r[1]);
eq('수집 일시는 파일 안 date 출력에서(올린 날 아님)', [$r[1][0]['collected_at'], $r[1][0]['collected_src']], ['2024-08-14 15:07', 'date']);
eq('OS 버전은 NetApp Release 옆 값', $r[1][0]['summary']['os_version'], '9.13.1P10');
ok('장비를 안 고르면 못 올림', upload("customers/$cA/logs", [], 'a.txt', fx_log())[0] >= 400);
$eqs = array_column(get("customers/$cA")[1]['equipment'], null, 'id');
eq('장비 시리얼이 비어 있으면 로그 값(두 컨트롤러)으로 채움', $eqs[$e1]['serial'], '952200000111 / 952200000222');
$lg = get("logs/$l1")[1];
eq('시리얼은 System Serial Number', $lg['parsed']['system']['serial'] ?? '', '952200000111 / 952200000222');
$dl = $lg['parsed']['disk_layout'] ?? [];
eq('디스크 구성: aggr0 은 OS, RAID 그룹은 데이터, spare 는 Hot Spare (노드 1)', [$dl['rows'][0]['total'] ?? 0, $dl['rows'][0]['os'] ?? 0, $dl['rows'][0]['data'] ?? 0, $dl['rows'][0]['spare'] ?? 0], [12, 3, 8, 1]);
eq('파트너 노드의 OS 디스크도 셈', $dl['rows'][1]['os'] ?? 0, 3);
// 같은 파일을 또 올리면 몰래 쌓지 않고 알려 줌
$r = upload("customers/$cA/logs", ['equipment_id' => $e1], 'TESTA_20240814.txt', fx_log(['name' => 'TESTA']));
ok('같은 로그를 또 올리면 새로 쌓지 않고 중복이라고 알림', ($r[1][0]['id'] ?? 0) === $l1 && isset($r[1][0]['duplicate']), $r[1]);
$r = upload("customers/$cA/logs", ['equipment_id' => $e1, 'force_dup' => '1'], 'TESTA_20240814.txt', fx_log(['name' => 'TESTA'])); $l1dup = (int)($r[1][0]['id'] ?? 0);
ok('[그래도 새로 보관]을 고르면 따로 보관', $l1dup > 0 && $l1dup !== $l1, $r[1]);
eq('로그 한 건 삭제', del("logs/$l1dup")[0], 200);
// 날짜가 없는 로그
$r = upload("customers/$cA/logs", ['equipment_id' => $e2], 'TESTB_nodate.txt', fx_log(['name' => 'TESTB', 'date' => '', 'serials' => ['952200000333', '952200000444']])); $l2 = (int)($r[1][0]['id'] ?? 0);
ok('파일에 날짜가 없으면 수집일자 미확인(올린 날로 채웠다고 하지 않음)', $r[1][0]['collected_known'] === false && $r[1][0]['collected_src'] === '' && mb_strpos(implode(' ', $r[1][0]['warnings'] ?? []), '수집 일자') !== false, $r[1]);
eq('엔지니어가 수집 일시를 직접 넣음', post("logs/$l2/collected", ['collected_at' => '2026-11-20 14:00'])[0], 200);
$x = array_column(get("customers/$cA/logs?period=all")[1], null, 'id');
eq('직접 넣은 수집 일시가 기록됨(근거: 입력)', [$x[$l2]['collected_at'], $x[$l2]['collected_src']], ['2026-11-20 14:00', 'input']);
// PuTTY 머리
$r = upload("customers/$cA/logs", ['equipment_id' => $e3], 'TESTC_putty.txt', fx_log(['name' => 'TESTC', 'date' => '', 'putty' => '2026.11.21 09:30:00', 'serials' => ['952200000555', '952200000666'], 'used' => 96, 'down' => 2])); $l3 = (int)($r[1][0]['id'] ?? 0);
eq('PuTTY 머리의 시각을 수집 일시로', [$r[1][0]['collected_at'], $r[1][0]['collected_src']], ['2026-11-21 09:30', 'putty']);
// 기타 파일
$r = upload("customers/$cA/logs", ['equipment_id' => $e3], '랙사진.jpg', fx_png()); $lEtc = (int)($r[1][0]['id'] ?? 0);
ok('사진·문서는 기타 파일로 보관만(분석에서 빠짐)', ($r[1][0]['etc'] ?? false) === true, $r[1]);
// 시리얼이 다른 로그
$r = upload("customers/$cA/logs", ['equipment_id' => $e1], 'wrong_serial.txt', fx_log(['name' => 'TESTZ', 'serials' => ['952200000555', '952200000666'], 'date' => 'Fri Nov 20 10:00:00 2026'])); $lWrong = (int)($r[1][0]['id'] ?? 0);
ok('로그 시리얼이 고른 장비와 다르면 알리고, 맞는 장비로 옮기기를 권함', isset($r[1][0]['serial_check']) && (int)($r[1][0]['serial_check']['match']['equipment_id'] ?? 0) === $e3, $r[1][0]['serial_check'] ?? $r[1]);
$r = post("logs/$lWrong/move", ['equipment_id' => $e3]);
eq('맞는 장비로 옮김', $r[1]['equipment_id'] ?? 0, $e3);
del("logs/$lWrong");
// 조회: 장비별, 기간
$all = get("customers/$cA/logs?period=all")[1];
eq('장비별로 조회', array_values(array_unique(array_column(get("customers/$cA/logs?period=all&equipment_id=$e1")[1], 'equipment_id'))), [$e1]);
ok('오래전에 수집한 로그도 올린 직후 기본 목록(최근 3개월)에 보임 (2026-12-02 사라지던 문제)', in_array($l1, array_column(get("customers/$cA/logs")[1], 'id'), true));
eq('원본 내려받기', call('GET', "logs/$l1/download")[1], fx_log(['name' => 'TESTA']));
// 지난 점검으로 옮기기·되돌리기 (정 담당·그 팀장·관리자만)
eq('정 담당이 아닌 엔지니어는 [빼기] 불가', post("customers/$cA/logs/archive", ['ids' => [$l1]], 'eng2')[0], 403);
eq('정 담당은 이번 점검 로그를 지난 점검으로 뺌', post("customers/$cA/logs/archive", ['ids' => [$l1]], 'eng1')[1]['changed'] ?? 0, 1);
$x = array_column(get("customers/$cA/logs?period=all")[1], null, 'id');
ok('뺀 로그는 지우지 않고 지난 점검으로 남음', $x[$l1]['past'] === true && $x[$l1]['raw_gone'] === false, $x[$l1]);
ok('지난 점검 로그에 원본 삭제 예정일(1년 뒤)이 보임', (string)$x[$l1]['raw_purge_at'] !== '', $x[$l1]);
eq('되돌리기', post("customers/$cA/logs/archive", ['ids' => [$l1], 'undo' => true], 'eng1')[1]['changed'] ?? 0, 1);
eq('조회자는 로그를 못 올림', upload("customers/$cA/logs", ['equipment_id' => $e1], 'v.txt', fx_log(), 'view1')[0], 403);


section('요청 3·5·6·7·17 · 점검 건: 고객·종류·장비·로그로 만들고, AI 조언 → 엔지니어 검토 → 생성 → 육안 점검·최종 Comment');
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1, $e2, $e3], 'service_codes' => ['PM']], 'eng1'); $R1 = (int)($r[1]['id'] ?? 0); $d = $r[1];
ok('고객·종류·장비를 고르면 점검 건과 보고서 번호가 바로 생김', $r[0] === 200 && $R1 > 0 && preg_match('/^MRS-\d{8}-\d{3}$/', $d['report_no']) === 1, $d);
eq('장비 3대 → 2~3대용 구성', $d['variant'], 'multi');
eq('점검일 = 실제로 쓴 로그 중 가장 늦은 수집일 (2026-12-01)', [$d['inspection_date'], $d['inspection_src']], ['2026-11-21', 'log']);
ok('보고서 생성일은 따로 기록', $d['created_date'] === date('Y-m-d'));
eq('종합 판정 = 가장 나쁜 장비', $d['overall_status'], 'critical');
$E = array_column($d['equipments'], null, 'id');
eq('장비 OS 는 로그 값으로', $E[$e1]['os_version'], '9.13.1P10');
ok('사용률 96% 애그리거트 → 위험 진단', (bool)array_filter($E[$e3]['analysis']['findings'], function ($f) { return $f['severity'] === 'critical' && mb_strpos($f['title'], 'aggr1') !== false; }), $E[$e3]['analysis']['findings']);
ok('Down 포트 진단', (bool)array_filter($E[$e3]['analysis']['findings'], function ($f) { return mb_strpos($f['title'], 'Down 포트') !== false; }));
ok('헬스 9개 영역, 로그에 없는 영역은 판정에서 뺌 (2026-12-01)', count($E[$e1]['analysis']['health']['domains'] ?? []) === 9 && (bool)array_filter($E[$e1]['analysis']['health']['domains'], function ($x) { return $x['status'] === 'na'; }), $E[$e1]['analysis']['health'] ?? null);
ok('진단마다 조치 방법이 붙음', (bool)array_filter($E[$e3]['analysis']['findings'], function ($f) { return !empty($f['guide']) || !empty($f['recommendation']); }));
$r = post("reports/$R1/generate", [], 'eng1');
ok('AI 진단 조언 없이는 보고서를 못 만듦(필수)', $r[0] >= 400 && mb_strpos(detail($r), 'AI 진단 조언') !== false, $r[1]);
$r = post("reports/$R1/ai-advice", ['notes' => '현장 메모'], 'eng1');
ok('AI 진단 조언 받기 (키가 없으면 규칙 기반 초안)', $r[0] === 200 && mb_strpos($r[1]['ai_advice'], '종합 판정') !== false && $r[1]['ai_model'] === 'rule-based', [$r[0], $r[1]['ai_model'] ?? detail($r)]);
has('AI 조언에 [조치 방법]이 붙음', $r[1]['ai_advice'], '조치 방법');
$r = post("reports/$R1/generate", [], 'eng1');
ok('엔지니어가 검토·확정하지 않으면 못 만듦(필수)', $r[0] >= 400, $r[1]);
$diag = "# 종합 의견\n1. TESTC aggr1 사용률 96%\n  - 증설 검토\n| 항목 | 값 |\n| 용량 | 96% |\n**엔지니어가 고친 문장**";
$r = put("reports/$R1/diagnosis", ['diagnosis' => $diag, 'reviewed' => true], 'eng1');
ok('엔지니어가 AI 조언을 고쳐서 진단 의견으로 확정', $r[0] === 200 && $r[1]['diagnosis'] === $diag && $r[1]['diagnosis_reviewed'] === true, $r[1]);
$r = put("reports/$R1/finalize", ['visual_inspection' => [], 'final_comment' => 'x'], 'eng1');
ok('육안 점검을 고르지 않으면 최종 확정 불가 (검토본은 없어도 됨, 2026-12-16)', $r[0] >= 400 && mb_strpos(detail($r), '육안점검') !== false, $r[1]);
$r = post("reports/$R1/generate", [], 'eng1'); $F = array_column($r[1]['files'] ?? [], null, 'format');
ok('PPT · 엑셀 · PDF 세 가지가 항상 같이 만들어짐', $r[0] === 200 && isset($F['pptx'], $F['xlsx'], $F['pdf']), $r[1]['files'] ?? $r[1]);
has('확정 전 파일 이름에 검토본', $F['pdf']['filename'] ?? '', '검토본');
eq('상태: 검토 중', $r[1]['status'], 'review');
$r = put("reports/$R1/finalize", ['visual_inspection' => [], 'final_comment' => '최종 의견'], 'eng1');
ok('육안 점검을 다 고르지 않으면 최종 확정 불가(필수)', $r[0] >= 400 && mb_strpos(detail($r), '육안점검') !== false, $r[1]);
$visAll = function ($eids, $over = []) { $keys = ['hdd', 'psu', 'controller', 'syslog', 'sfp', 'logical', 'battery', 'volume', 'cache', 'partner_fw', 'fan', 'cable']; $v = []; foreach ($eids as $e) foreach ($keys as $k) $v[$e][$k] = $over[$e][$k] ?? '정상'; return $v; };
$r = put("reports/$R1/finalize", ['visual_inspection' => $visAll([$e1, $e2, $e3]), 'final_comment' => ''], 'eng1');
ok('엔지니어 의견(예전 이름 최종 Comment)이 없으면 최종 확정 불가(필수) — 2026-12-11 이름을 "엔지니어 의견"으로', $r[0] >= 400 && mb_strpos(detail($r), '엔지니어 의견') !== false, $r[1]);
$r = put("reports/$R1/finalize", ['visual_inspection' => $visAll([$e1, $e2, $e3], [$e3 => ['logical' => '비정상', 'cable' => 'N/A']]), 'final_comment' => "최종 의견입니다.\nTESTC 증설 필요."], 'eng1');
ok('육안 점검 + 최종 Comment 로 최종 확정', $r[0] === 200 && $r[1]['status'] === 'completed' && $r[1]['locked'] === true, [$r[0], detail($r)]);
$d = $r[1]; $F = array_column($d['files'], null, 'format');
hasnt('최종본 파일 이름에는 검토본이 없음', $F['pdf']['filename'], '검토본');
$pdf = pdf_text(file_bytes($R1, $F['pdf']['id'])); $ppt = zip_text(file_bytes($R1, $F['pptx']['id'])); $xls = zip_text(file_bytes($R1, $F['xlsx']['id']));
ok('세 파일 모두 실제 파일(PDF·ZIP)로 내려받음', $pdf !== '' && strlen($ppt) > 500 && strlen($xls) > 500);
foreach (['PDF' => $pdf, 'PPT' => $ppt, '엑셀' => $xls] as $nm => $t) {
    if ($t === null) continue; $q = squash($t);
    has("$nm: 고객명", $q, '시험고객A');
    has("$nm: 보고서 번호", $q, $d['report_no']);
    has("$nm: 점검일과 보고서 생성일을 따로 적음", $q, '보고서 생성일');
    has("$nm: 엔지니어가 고친 진단 의견이 들어감", $q, '엔지니어가 고친 문장');
    has("$nm: 엔지니어 최종 Comment", $q, 'TESTC 증설 필요');
    has("$nm: 육안 점검 결과", $q, '비정상');
    has("$nm: 디스크 구성 표기 3(OS)+6(D)+2(P)+1(H) — 파티션 없는 디스크는 데이터·패리티·스페어 구분 (2026-12-15)", $q, '3(OS)+6(D)+2(P)+1(H)');
    has("$nm: 컨트롤러별 시리얼 C#1", $q, 'C#1');
    foreach (['1대용', '2~3대용', '4대 이상용', '평시', '로그에 있는 명령어'] as $ban) hasnt("$nm: '$ban' 문구는 넣지 않음 (2026-12-01)", $q, $ban);
    hasnt("$nm: 진단 의견 기호(#, **)가 그대로 찍히지 않음", $q, '**엔지니어');
}
if ($pdf !== null) { $q = squash($pdf);
    has('PDF: 표지에 담당 엔지니어 확인·고객 확인 (2026-12-09)', $q, '담당 엔지니어 확인');
    has('PDF: 점검 이력 쪽', $q, '점검 이력');
    has('PDF: 종합 판정과 판정 기준 표', $q, '판정 기준');
    has('PDF: 서명 일시', $q, '서명 일시');
    ok('PDF: 요약(종합 판정)이 장비별 내용보다 앞', mb_strpos($q, '종합 판정') < mb_strpos($q, 'Down 포트'));
}
$R1no = $d['report_no'];

section('요청 5 · 장비 수에 따라 세 가지 구성 (1대 / 2~3대 / 4대 이상)');
upload("customers/$cA/logs", ['equipment_id' => $e4], 'TESTD.txt', fx_log(['name' => 'TESTD', 'serials' => ['952200000777', '952200000888'], 'date' => 'Sun Nov 22 10:00:00 2026']));
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'special', 'equipment_ids' => [$e2]], 'eng1'); $R2 = (int)$r[1]['id'];
eq('1대 → 1대용', $r[1]['variant'], 'single');
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1, $e2, $e3, $e4]], 'eng1'); $R3 = (int)$r[1]['id'];
eq('4대 → 4대 이상용', $r[1]['variant'], 'fleet');
ok('장비를 안 고르면 못 만듦', post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => []], 'eng1')[0] >= 400);
ok('다른 고객의 장비는 못 넣음', post('reports', ['customer_id' => $cPms, 'report_type' => 'regular', 'equipment_ids' => [$e1]], 'eng1')[0] >= 400);
$mkDocs = function ($rid, $eids, $as = 'eng1') use ($visAll) { post("reports/$rid/ai-advice", [], $as); $x = get("reports/$rid", $as)[1]; put("reports/$rid/diagnosis", ['diagnosis' => $x['ai_advice'], 'reviewed' => true], $as); return post("reports/$rid/generate", [], $as); };
$sizes = [];
foreach ([[$R2, [$e2]], [$R3, [$e1, $e2, $e3, $e4]]] as [$rid, $eids]) { $r = $mkDocs($rid, $eids); $f = array_column($r[1]['files'] ?? [], null, 'format'); ok("점검 건 $rid: 세 파일 생성", isset($f['pptx'], $f['xlsx'], $f['pdf']), $r[1]); $sizes[$rid] = pdf_text(file_bytes($rid, $f['pdf']['id'] ?? 0)); }
if ($sizes[$R2] !== null) ok('1대용과 4대 이상용 문서는 구성이 다름', squash($sizes[$R2]) !== squash($sizes[$R3]) && mb_strpos(squash($sizes[$R3]), 'TESTD') !== false && mb_strpos(squash($sizes[$R2]), 'TESTD') === false);
has('특별점검 보고서 제목', get("reports/$R2", 'eng1')[1]['title'], '특별점검');

section('보고서 생성은 최종 확정 때 (2026-12-16 "AI조언 다음 저장만 하고 최종 엔지니어 의견 넣고 확정할때 보고서 생성")');
$R5 = (int)post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1]], 'eng1')[1]['id'];
$r = put("reports/$R5/finalize", ['visual_inspection' => $visAll([$e1]), 'final_comment' => '의견'], 'eng1');
ok('2026-12-16 AI 진단 조언 없이는 최종 확정 불가', $r[0] >= 400 && mb_strpos(detail($r), 'AI 진단 조언') !== false, $r[1]);
post("reports/$R5/ai-advice", [], 'eng1'); $x = get("reports/$R5", 'eng1')[1];
$r = put("reports/$R5/diagnosis", ['diagnosis' => $x['ai_advice'], 'reviewed' => true], 'eng1');
ok('2026-12-16 ③ [저장]은 진단 의견만 저장하고 파일은 만들지 않음 (작성 중 그대로)', $r[0] === 200 && $r[1]['status'] === 'draft' && !array_filter($r[1]['files'], function ($f) { return !in_array($f['kind'] ?? '', ['sheet', 'scan', 'signed'], true); }), [$r[1]['status'] ?? null, $r[1]['files'] ?? null]);
$r = put("reports/$R5/final-draft", ['visual_inspection' => $visAll([$e1]), 'final_comment' => '엔지니어 임시 의견'], 'eng1');
ok('2026-12-16 육안 점검·엔지니어 의견 임시 저장 (파일 없음, 상태 그대로)', $r[0] === 200 && $r[1]['final_comment'] === '엔지니어 임시 의견' && $r[1]['status'] === 'draft' && !in_array('엔지니어 의견', $r[1]['missing'], true) && !$r[1]['files'], [$r[0], $r[1]['missing'] ?? detail($r)]);
$r = post("reports/$R5/step-back", [], 'eng1');
ok('2026-12-16 이전 단계로 = ③ 진단 의견 검토로 (확정 체크만 풀림, 입력값 그대로)', $r[0] === 200 && $r[1]['stepped'] === 'diagnosis' && $r[1]['diagnosis_reviewed'] === false && $r[1]['final_comment'] === '엔지니어 임시 의견', [$r[0], detail($r)]);
$r = put("reports/$R5/finalize", ['visual_inspection' => $visAll([$e1]), 'final_comment' => '최종 의견'], 'eng1');
ok('2026-12-16 진단 의견 확정을 풀면 최종 확정 불가', $r[0] >= 400 && mb_strpos(detail($r), '진단 의견') !== false, $r[1]);
put("reports/$R5/diagnosis", ['diagnosis' => $x['ai_advice'], 'reviewed' => true], 'eng1');
$r = put("reports/$R5/finalize", ['visual_inspection' => $visAll([$e1]), 'final_comment' => "최종 확정 때 만든 의견"], 'eng1'); $F5 = array_column($r[1]['files'] ?? [], null, 'format');
ok('2026-12-16 검토본 없이(작성 중에서) [최종 확정]을 누르면 PPT·엑셀·PDF 최종본이 만들어지고 완료', $r[0] === 200 && $r[1]['status'] === 'completed' && $r[1]['locked'] === true && isset($F5['pptx'], $F5['xlsx'], $F5['pdf']), [$r[0], detail($r)]);
if (isset($F5['pdf'])) { hasnt('2026-12-16 최종 확정 때 만든 파일 이름에 검토본 없음', $F5['pdf']['filename'], '검토본'); $t5 = pdf_text(file_bytes($R5, $F5['pdf']['id'])); if ($t5 !== null) has('2026-12-16 최종 확정 때 만든 PDF 에 엔지니어 의견이 들어감', squash($t5), squash('최종 확정 때 만든 의견')); }
ok('2026-12-16 최종 확정 뒤에는 임시 저장도 막힘', put("reports/$R5/final-draft", ['final_comment' => '바꿈'], 'eng1')[0] >= 400);


section('완료된 보고서 잠금 · 정정본 (2026-11-29, 2026-12-09 "사인이 완료된 것은 더이상 수정이나 변경이 불가능하도록")');
$lockTry = [
    '기본 정보 수정' => put("reports/$R1", ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1]], 'eng1'),
    '진단 의견 수정' => put("reports/$R1/diagnosis", ['diagnosis' => '바꿈', 'reviewed' => true], 'eng1'),
    'AI 조언 다시 받기' => post("reports/$R1/ai-advice", [], 'eng1'),
    '보고서 다시 생성' => post("reports/$R1/generate", [], 'eng1'),
    '다시 최종 확정' => put("reports/$R1/finalize", ['visual_inspection' => $visAll([$e1, $e2, $e3]), 'final_comment' => '바꿈'], 'eng1'),
    '로그 다시 고르기' => post("reports/$R1/relog", [], 'eng1'),
    '이전 단계로' => post("reports/$R1/step-back", [], 'eng1'),
    '포함 항목 바꾸기' => put("reports/$R1/include", ['reset' => true], 'eng1'),
    '제출 회사 바꾸기' => put("reports/$R1/vendor", ['vendor_id' => 0], 'eng1'),
    '점검 이력 대장 바꾸기' => put("reports/$R1/site", ['site_id' => 999], 'eng1'),
    '관리자도 내용 수정 불가' => put("reports/$R1/diagnosis", ['diagnosis' => '관리자가 바꿈', 'reviewed' => true]),
];
foreach ($lockTry as $nm => $r) ok("최종 확정 뒤 막힘: $nm", $r[0] >= 400, [$r[0], detail($r)]);
$after = get("reports/$R1")[1];
ok('잠긴 보고서의 내용은 그대로', $after['diagnosis'] === $diag && $after['final_comment'] === "최종 의견입니다.\nTESTC 증설 필요." && count($after['files']) === 3);
ok('완료된 문서는 그대로 열 수 있음', strncmp((string)file_bytes($R1, $F['pdf']['id'], 'view1'), '%PDF', 4) === 0);
ok('엔지니어 본인은 정정본을 못 만듦(관리자·팀장만)', post("reports/$R1/reopen", ['reason' => '오타 수정합니다'], 'eng1')[0] === 403);
ok('정정 사유는 필수', post("reports/$R1/reopen", ['reason' => ''], 'lead1')[0] >= 400);
$r = post("reports/$R1/reopen", ['reason' => '용량 수치 오타 정정'], 'lead1');
ok('팀장이 사유를 적고 정정본을 엶', $r[0] === 200 && $r[1]['revision'] === 1 && $r[1]['status'] === 'review' && $r[1]['locked'] === false, [$r[0], detail($r)]);
ok('이전 판 파일은 보관됨', count($r[1]['revisions'][0]['files'] ?? []) === 3 && strncmp((string)get("reports/$R1/revisions/{$r[1]['revisions'][0]['id']}/2")[1], '%PDF', 4) === 0 || (bool)array_filter($r[1]['revisions'][0]['files'] ?? [], function ($f) { return $f['format'] === 'pdf'; }), $r[1]['revisions'] ?? null);
put("reports/$R1/diagnosis", ['diagnosis' => $diag . "\n정정: 97%", 'reviewed' => true], 'eng1'); post("reports/$R1/generate", [], 'eng1');
$r = put("reports/$R1/finalize", ['visual_inspection' => $visAll([$e1, $e2, $e3]), 'final_comment' => '정정 최종 의견'], 'eng1');
ok('정정본을 다시 최종 확정', $r[0] === 200 && $r[1]['status'] === 'completed', [$r[0], detail($r)]);
has('정정본 번호에 -R1', $r[1]['report_no'] . ' ' . json_encode(array_column($r[1]['files'], 'filename'), JSON_UNESCAPED_UNICODE), 'R1');

section('요청 11 · 최종 문서를 고객 담당자 메일로 첨부 발송, 위험 보고서는 팀장 승인 (2026-11-29)');
mail_on();
$d = get("reports/$R1", 'eng1')[1];
ok('받는 사람 기본값 = 보고서를 받는 전산담당자', in_array('ops@example.com', array_column($d['recipients'], 'email'), true), $d['recipients']);
ok('위험 판정 보고서는 승인 대기', $d['approval']['required'] === true && $d['approval']['pending'] === true, $d['approval']);
$r = post("reports/$R1/send", ['to' => ['ops@example.com']], 'eng1');
ok('엔지니어는 승인 전 위험 보고서를 못 보냄', $r[0] === 409, [$r[0], detail($r)]);
eq('팀장이 아닌 엔지니어는 승인 못 함', post("reports/$R1/approve", [], 'eng2')[0], 403);
eq('팀장 승인', post("reports/$R1/approve", [], 'lead1')[0], 200);
ok('확정 안 된 보고서는 못 보냄', post("reports/$R2/send", ['to' => ['ops@example.com']], 'eng1')[0] >= 400);
ok('받는 사람이 없으면 못 보냄', post("reports/$R1/send", ['to' => []], 'eng1')[0] >= 400);
$n0 = count(mails());
$r = post("reports/$R1/send", ['to' => ['ops@example.com'], 'cc' => ['maint@example.com']], 'eng1');
ok('메일 발송', $r[0] === 200 && ($r[1]['status'] ?? '') === 'sent', [$r[0], detail($r)]);
$ms = array_slice(mails(), $n0); $m = $ms[0] ?? ['to' => [], 'subject' => '', 'raw' => '', 'attach' => 0];
ok('고객 담당자에게 실제로 나감(받는 사람·참조)', in_array('ops@example.com', $m['to'], true) && in_array('maint@example.com', $m['to'], true), $m['to']);
ok('보고서 파일이 첨부됨(기본 PDF)', $m['attach'] >= 1 && stripos($m['raw'], '.pdf') !== false, $m['attach']);
has('정정본은 제목에 [정정본 R1]', $m['subject'], '정정본 R1');
$d = get("reports/$R1")[1];
ok('발송 기록이 남음', count($d['mails']) === 1 && $d['mails'][0]['status'] === 'sent', $d['mails']);
$r = post("reports/$R1/send", ['to' => ['ops@example.com'], 'file_ids' => array_column($d['files'], 'id')], 'eng1'); $m = array_slice(mails(), $n0 + 1)[0] ?? ['attach' => 0];
eq('파일을 고르면 PPT·엑셀·PDF 를 모두 첨부', $m['attach'], 3);
eq('조회자는 메일을 못 보냄', post("reports/$R1/send", ['to' => ['ops@example.com']], 'view1')[0], 403);
mail_off();
$r = post("reports/$R1/send", ['to' => ['ops@example.com']], 'eng1');
ok('메일 설정이 없으면 보냈다고 하지 않고 이유를 알림', $r[0] >= 400 || ($r[1]['mails'][0]['status'] ?? '') === 'failed', [$r[0], detail($r)]);

section('로그 초기화 · 지난 점검 로그 (2026-11-30, 2026-12-01)');
ok('확정 전 보고서에서는 초기화 불가', post("reports/$R3/log-reset", [], 'eng1')[0] >= 400);
ok('기타 파일은 분석·자동 선택에 안 쓰임', !in_array($lEtc, array_merge(...array_map(function ($e) { return (array)($e['analysis']['log_ids'] ?? []); }, get("reports/$R3")[1]['equipments'])), true));
eq('보고서 삭제 권한이 없는 엔지니어는 못 지움', del("reports/$R3", [], 'eng1')[0], 403);
$r = del("reports/$R3");
ok('작성 중인 점검 건 삭제(권한 있는 사람)', $r[0] === 200 && get("reports/$R3")[0] === 404, [$r[0], detail($r)]);
eq('담당이 아닌 엔지니어는 초기화 불가', post("reports/$R1/log-reset", [], 'eng2')[0], 403);
$r = post("reports/$R1/log-reset", [], 'eng1');
ok('최종 확정 보고서에서 [로그 초기화]', $r[0] === 200 && $r[1]['log_reset'] > 0, [$r[0], detail($r), $r[1]['log_reset'] ?? null]);
$x = array_column(get("customers/$cA/logs?period=all")[1], null, 'id');
ok('초기화한 로그는 지워지지 않고 지난 점검으로', $x[$l1]['past'] === true && $x[$l1]['raw_gone'] === false && ($x[$l1]['used_report'] ?? null) !== null, $x[$l1]);
ok("'보고서 사용' 칸 = 그 로그를 실제로 분석에 쓴 보고서", in_array($R1, array_column($x[$l1]['used_in'], 'id'), true), $x[$l1]['used_in']);
ok('다른 진행 중 점검 건이 쓰는 로그는 초기화에서 빼 둠', $x[$l2]['past'] === false, $x[$l2]);
ok('두 번 초기화 불가', post("reports/$R1/log-reset", [], 'eng1')[0] >= 400);
$r = post("reports/$R1/log-reset", ['undo' => true], 'eng1');
ok('[되돌리기]', $r[0] === 200 && array_column(get("customers/$cA/logs?period=all")[1], null, 'id')[$l1]['past'] === false);


section('포함 항목 고르기 · 순서 (2026-12-09)');
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1, $e3]], 'eng1'); $R4 = (int)$r[1]['id'];
$items = array_column($r[1]['include']['items'], null, 'key');
ok('기본 항목(점검 정보·진단 의견·최종 Comment·서명란)은 항상 포함(잠김)', $items['info']['locked'] && $items['info']['on'] && count(array_filter($items, function ($i) { return $i['locked']; })) >= 4, array_keys(array_filter($items, function ($i) { return $i['locked']; })));
ok('로그에 없는 항목은 못 고름', (bool)array_filter($items, function ($i) { return !$i['avail']; }));
ok('표지·점검 이력·종합 판정·판정 기준·점검 범위·육안 점검을 고를 수 있음', isset($items['cover'], $items['history'], $items['health'], $items['criteria'], $items['scope'], $items['visual']), array_slice(array_keys($items), 0, 14));
$r = put("reports/$R4/include", ['on' => ['visual', 'scope', 'health', 'cover']], 'eng1'); $it = array_column($r[1]['include']['items'], null, 'key');
ok('체크한 것만 포함, 나머지는 빠짐 (점검 이력은 2026-12-11 부터 공용 보고서 기본이라 늘 포함)', $it['visual']['on'] && $it['scope']['on'] && $it['health']['on'] && $it['history']['on'] && $it['history']['locked'] && !$it['criteria']['on'], array_map(function ($k) use ($it) { return [$k, $it[$k]['on'], $it[$k]['no']]; }, ['visual', 'scope', 'health', 'history', 'criteria']));
ok('체크한 순서대로 번호(육안 점검 1, 점검 범위 2)', $it['visual']['no'] === 1 && $it['scope']['no'] === 2, [$it['visual']['no'], $it['scope']['no']]);
$r = $mkDocs($R4, [$e1, $e3]); $f = array_column($r[1]['files'], null, 'format'); $t = pdf_text(file_bytes($R4, $f['pdf']['id']));
if ($t !== null) { $q = squash($t);
    ok('PDF 에 육안 점검이 점검 범위보다 먼저 나옴(고른 순서대로)', mb_strpos($q, '육안 점검 (Visual') !== false && mb_strpos($q, '육안 점검 (Visual') < mb_strpos($q, '점검 범위 (Scope)'), mb_substr($q, 0, 400));
    hasnt('뺀 항목(판정 기준)은 PDF 에 없음', $q, '판정 기준 (Health Criteria)');
    has('점검 이력은 체크하지 않아도 들어감 (2026-12-11 공용 보고서 기본 구성)', $q, '점검 이력 (Inspection History)');
    $qp = squash(zip_text(file_bytes($R4, $f['pptx']['id']))); $qx = squash(zip_text(file_bytes($R4, $f['xlsx']['id'])));
    ok('PPT·엑셀에도 같은 순서(육안 점검 → 점검 범위)', mb_strpos($qp, '육안 점검') < mb_strpos($qp, '점검 범위') && mb_strpos($qx, '육안 점검') < mb_strpos($qx, '점검 범위'), [mb_strpos($qp, '육안 점검'), mb_strpos($qp, '점검 범위'), mb_strpos($qx, '육안 점검'), mb_strpos($qx, '점검 범위')]);
    hasnt('엑셀에도 뺀 항목(판정 기준)이 없음', $qx, '판정 기준');
}
$r = put("reports/$R4/include", ['on' => ['visual', 'scope', 'health', 'cover'], 'save_default' => true], 'eng1');
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1]], 'eng1'); $R5 = (int)$r[1]['id']; $it = array_column($r[1]['include']['items'], null, 'key');
ok('고객 기본 구성으로 저장하면 다음 보고서가 그대로 따름', $it['visual']['on'] && !$it['criteria']['on'] && $r[1]['include']['customer_default'] === true, $r[1]['include']['customer_default']);
put("customers/$cA/include", ['type' => 'regular', 'reset' => true]);
$r = put("reports/$R5/include", ['reset' => true], 'eng1'); $it = array_column($r[1]['include']['items'], null, 'key');
ok('[기본 구성으로] 되돌리기', $it['criteria']['on'] && $it['history']['on']);
$r = put("reports/$R5/include", ['on' => ['cover', 'health'], 'save_as' => '간단 양식'], 'eng1');
ok('고친 구성을 이름 붙여 고객 표준 양식으로 저장(고객당 여러 개)', $r[0] === 200 && ($r[1]['std_form']['name'] ?? $r[1]['form_name'] ?? '') !== '' || mb_strpos(json_encode(get("customers/$cA/form-box")[1], JSON_UNESCAPED_UNICODE), '간단 양식') !== false);
del("reports/$R5");

section('점검 이력 · 사이트별 대장 (2026-12-09)');
$sites = get("customers/$cA/sites")[1]; $siteList = $sites['sites'] ?? $sites;
ok("사이트가 없던 고객은 '기본' 대장이 자동으로 생김", count($siteList) === 1 && $siteList[0]['name'] === '기본', $siteList);
$s0 = (int)$siteList[0]['id'];
$r = post("sites/$s0/history", ['date' => '2025-09-10', 'kind' => '정기점검', 'engineer' => '옛담당', 'result' => 'normal', 'note' => '과거 점검 직접 입력']);
eq('과거 이력 한 줄 직접 입력', $r[0], 200);
ok('오늘보다 뒤 날짜는 거절', post("sites/$s0/history", ['date' => '2099-01-01'])[0] >= 400);
post("sites/$s0/history", ['date' => '2020-01-10', 'kind' => '정기점검', 'engineer' => '옛담당', 'note' => '3년 넘은 줄']);
$h = get("sites/$s0/history")[1];
ok('최종 확정한 점검은 대장에 자동으로 한 줄 쌓임', (bool)array_filter($h['rows'], function ($x) use ($R1) { return $x['auto'] === true && $x['report_id'] === $R1; }), $h['rows']);
ok('목록은 최근 3년만(더 오래된 줄은 개수로)', !array_filter($h['rows'], function ($x) { return $x['date'] === '2020-01-10'; }) && $h['older'] === 1 && $h['years'] === 3, [$h['older'], $h['years']]);
$man = array_values(array_filter($h['rows'], function ($x) { return $x['auto'] === false; }))[0];
eq('직접 넣은 줄 수정', put("history/{$man['id']}", ['date' => '2025-09-11', 'kind' => '정기점검', 'engineer' => '옛담당', 'result' => 'warning', 'note' => '고친 내용'])[0], 200);
$hv = get("reports/$R4/history", 'eng1')[1];
ok('점검 건 화면의 이력 카드: 과거 줄 + 이번 점검 줄', mb_strpos(json_encode($hv, JSON_UNESCAPED_UNICODE), '고친 내용') !== false && mb_strpos(json_encode($hv, JSON_UNESCAPED_UNICODE), '2025-09-11') !== false, $hv);
$r = put("reports/$R4/history-note", ['note' => '이번 점검 주요 내용 메모'], 'eng1');
ok('이번 점검 줄의 주요 내용을 미리 적음', $r[0] === 200 && mb_strpos(json_encode($r[1], JSON_UNESCAPED_UNICODE), '이번 점검 주요 내용 메모') !== false, $r[1]);
ok('일괄 올리기(여러 줄 붙여 넣기) 길은 없음 (사용자: "엑셀로 올리는 것은 의미 없다")', post("sites/$s0/history/bulk", ['rows' => []])[0] === 404 && post("customers/$cA/history/import", [])[0] === 404);
$r = post("customers/$cA/sites", ['name' => '대전센터']); $s1 = (int)($r[1]['id'] ?? 0);
ok('사이트(지역별 대장)를 더 만듦', $r[0] === 200 && $s1 > 0);
ok('같은 이름 사이트는 거절', post("customers/$cA/sites", ['name' => '대전센터'])[0] >= 400);
put("equipment/$e4", ['name' => 'TESTD', 'vendor' => 'NetApp', 'model' => 'FAS2720', 'site_id' => $s1]);
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e4]], 'eng1'); $R6 = (int)$r[1]['id'];
$hv = get("reports/$R6/history", 'eng1')[1];
ok('장비의 소속 사이트 대장이 자동으로 골라짐', (int)($hv['site']['id'] ?? $hv['site_id'] ?? 0) === $s1, $hv['site'] ?? array_keys($hv));
ok('점검 건이 쓰는 대장은 지울 수 없음', del("sites/$s1")[0] >= 400);
ok('이력 줄이 있는 대장은 지울 수 없음', del("sites/$s0")[0] >= 400);
$r = put("reports/$R6/site", ['site_id' => $s0], 'eng1');
ok('확정 전에는 대장을 바꿀 수 있음', $r[0] === 200);
$t = pdf_text(file_bytes($R1, array_column(get("reports/$R1")[1]['files'], null, 'format')['pdf']['id']));
if ($t !== null) has('확정한 문서의 점검 이력 표에 이번 점검 줄', squash($t), '굵은 줄이 이번 점검');
del("reports/$R6");

section('제출 회사: 다른 회사 이름으로 내는 문서 (2026-12-09)');
$r = post('vendors', ['name' => '시험파트너㈜', 'address' => '부산 파트너로 9', 'tel' => '051-000-0000', 'email' => '']); $vid = (int)($r[1]['id'] ?? 0);
ok('제출 회사 등록', $r[0] === 200 && $vid > 0, $r[1]);
eq('엔지니어는 제출 회사를 못 만듦', post('vendors', ['name' => 'x'], 'eng1')[0], 403);
$r = put("reports/$R4/vendor", ['vendor_id' => $vid], 'eng1');
ok('이 보고서만 다른 회사 이름으로', $r[0] === 200 && $r[1]['vendor']['name'] === '시험파트너㈜' && $r[1]['vendor']['other'] === true, $r[1]['vendor'] ?? $r[1]);
$r = post("reports/$R4/generate", [], 'eng1'); $f = array_column($r[1]['files'], null, 'format'); $t = pdf_text(file_bytes($R4, $f['pdf']['id']));
if ($t !== null) { has('PDF 에 제출 회사 이름', squash($t), '시험파트너㈜'); hasnt('PDF 에 자사 이름(DATANEX)이 남지 않음', squash($t), 'DATANEX'); }
has('PPT 에도 제출 회사 이름', squash(zip_text(file_bytes($R4, $f['pptx']['id']))), '시험파트너㈜');
ok('쓰고 있는 제출 회사는 지울 수 없음', del("vendors/$vid")[0] >= 400);
$r = put("reports/$R4/vendor", ['vendor_id' => 0], 'eng1'); eq('자사로 되돌림', $r[1]['vendor']['other'] ?? null, false);


section('현장용 출력(현장 점검표) · 스캔 파일 (2026-12-09 워크플로 통합)');
$r = call('GET', "reports/$R4/sheet", null, 'eng1'); $t = pdf_text($r[1]);
ok('점검 건에서 현장용 출력(PDF)', strncmp((string)$r[1], '%PDF', 4) === 0);
if ($t !== null) { $q = squash($t); has('점검표에 보고서 번호가 찍힘(초안·번호가 이미 있음)', $q, get("reports/$R4")[1]['report_no']); has('점검표에 장비 이름', $q, 'TESTA'); has('점검표에 육안 점검 체크 칸', $q, 'Power Supply'); has('로그 값이 들어감(OS)', $q, '9.13.1P10'); }
$d = get("reports/$R4", 'eng1')[1];
ok("현장용으로 뽑은 기록이 점검 건에 남음", !empty($d['field_out']) && (int)($d['field_out']['n'] ?? $d['field_out']['count'] ?? 1) >= 1, $d['field_out']);
$r = call('GET', "reports/$R4/sheet?blank=1", null, 'eng1'); $t = pdf_text($r[1]);
if ($t !== null) { $q = squash($t); has('빈 양식으로 뽑으면 현장 작성용 표가 나옴', $q, '현장 작성용 빈 양식'); ok('빈 양식에는 로그 수집일 대신 손으로 체크하는 칸', substr_count($q, '□ 완료') >= 2 && mb_strpos($q, '현장 작성') !== false); }
eq('조회자도 점검표를 볼 수 있음(보고서 조회 권한)', call('GET', "reports/$R4/sheet", null, 'view1')[0], 200);
$r = call('GET', "customers/$cA/sheet?eq=$e5&type=regular", null, 'eng1'); $t = pdf_text($r[1]);
ok('보고서 없이 고객·장비 기준 빈 점검표', strncmp((string)$r[1], '%PDF', 4) === 0);
if ($t !== null) has('로그가 없는 장비는 빈칸 표로 나옴(장비 이름은 있음)', squash($t), 'TESTE');
$r = post("customers/$cA/sheet-presets", ['name' => '현장 기본', 'shared' => false, 'spec' => ['type' => 'regular', 'inc' => ['visual'], 'tables' => [], 'extra' => []]], 'eng1');
ok('현장용 빈 양식 구성을 이름 붙여 저장·불러오기', $r[0] === 200 && mb_strpos(json_encode(get("customers/$cA/sheet-presets", 'eng1')[1], JSON_UNESCAPED_UNICODE), '현장 기본') !== false, $r[1]);
// 스캔
$r = upload("reports/$R4/sheet-scan", [], '점검표스캔.png', fx_png(200, 120), 'eng1', 'file');
$scan = array_values(array_filter($r[1]['files'] ?? [], function ($f) { return $f['kind'] === 'sheet'; }))[0] ?? null;
ok('현장 점검표 스캔을 점검 건에 올림', $r[0] === 200 && $scan, [$r[0], detail($r)]);
$r = upload("customers/$cA/scans", ['note' => '보고서 없이 먼저'], '먼저올린스캔.png', fx_png(200, 120), 'eng1', 'file');
$sc = get("customers/$cA/scans", 'eng1')[1]; $loose = array_values(array_filter($sc['scans'] ?? [], function ($x) { return ($x['src'] ?? '') === 'customer'; }))[0] ?? null;
ok('보고서 없이 스캔을 고객에 먼저 올림', $r[0] === 200 && $loose, $sc);
ok('고객 스캔 목록에 보고서에 붙은 것과 따로 올린 것이 함께 보임', count($sc['scans'] ?? []) >= 2);
$r = post("customers/$cA/scans/{$loose['id']}/attach", ['report_id' => $R4], 'eng1');
ok('따로 올린 스캔을 점검 건에 연결', $r[0] === 200 && count(array_filter(get("reports/$R4")[1]['files'], function ($f) { return $f['kind'] === 'sheet'; })) === 2, [$r[0], detail($r)]);
$r = post("reports/$R4/files/{$scan['id']}/detach", [], 'eng1');
ok('스캔을 점검 건에서 떼면 고객 쪽에 남음', $r[0] === 200 && count(array_filter(get("reports/$R4")[1]['files'], function ($f) { return $f['kind'] === 'sheet'; })) === 1, [$r[0], detail($r)]);
$r = post("reports/$R4/files/{$scan['id']}/read", [], 'eng1');
ok('AI 키가 없으면 스캔 자동 판독은 안내와 함께 거절(지어내지 않음)', $r[0] >= 400, [$r[0], detail($r)]);

section('고객 서명 확인 흐름 (2026-12-08)');
mail_on();
$r = post('customers', ['name' => '서명고객B', 'address' => '대전 서명로 5', 'report_mode' => 'sign', 'sign_types' => []]); $cB = (int)$r[1]['id'];
eq("고객 보고 방식을 '서명 확인 필요'로", $r[1]['report_mode'], 'sign');
$bOps = (int)post("customers/$cB/contacts", ['name' => '비운영', 'email' => 'b-ops@example.com', 'sign_role' => 'ops', 'receive_reports' => true])[1]['id'];
post("customers/$cB/contacts", ['name' => '비유지', 'email' => 'b-maint@example.com', 'sign_role' => 'maint', 'receive_reports' => true]);
post("customers/$cB/assign", ['kind' => 'main'], 'eng1');
$b1 = (int)post("customers/$cB/equipment", ['name' => 'SIGNA', 'vendor' => 'NetApp', 'model' => 'FAS2720'], 'eng1')[1]['id'];
upload("customers/$cB/logs", ['equipment_id' => $b1], 'SIGNA.txt', fx_log(['name' => 'SIGNA', 'serials' => ['B0000000001', 'B0000000002'], 'date' => 'Mon Nov 23 10:00:00 2026']), 'eng1');
$r = post('reports', ['customer_id' => $cB, 'report_type' => 'regular', 'equipment_ids' => [$b1]], 'eng1'); $RS = (int)$r[1]['id'];
eq('서명 고객의 새 보고서는 서명 받기가 기본', $r[1]['sign_required'], true);
$mkDocs($RS, [$b1]);
$r = put("reports/$RS/finalize", ['visual_inspection' => $visAll([$b1]), 'final_comment' => '서명 받을 최종 의견'], 'eng1');
ok('최종 확정하면 서명 대기', $r[0] === 200 && $r[1]['sign_status'] === 'wait', [$r[0], detail($r), $r[1]['sign_status'] ?? null]);
$r = post("reports/$RS/send", ['to' => ['b-ops@example.com']], 'eng1');
ok('서명 전에는 그냥 메일로 못 보냄(서명 없이 보내기를 골라야 함)', $r[0] === 409, [$r[0], detail($r)]);
$n0 = count(mails());
$r = post("reports/$RS/sign-request", ['method' => 'web', 'contact_id' => $bOps, 'message' => '확인 부탁드립니다'], 'eng1');
ok('운영담당자에게 서명 요청', $r[0] === 200 && $r[1]['sign_status'] === 'requested' || ($r[1]['sign']['status'] ?? '') !== '', [$r[0], detail($r), $r[1]['sign_status'] ?? null]);
$m = array_slice(mails(), $n0)[0] ?? ['to' => [], 'raw' => '', 'attach' => 0];
ok('서명 요청 메일이 운영담당자에게 나감', in_array('b-ops@example.com', $m['to'], true), $m['to']);
$body = quoted_printable_decode($m['raw']); if (preg_match_all('/base64\s+([A-Za-z0-9+\/=\s]{200,})/', $m['raw'], $bm)) foreach ($bm[1] as $b64) $body .= "\n" . base64_decode(preg_replace('/\s+/', '', $b64));
ok('메일에 1회용 서명 링크(sign.php?t=…)', preg_match('/sign\.php\?t=([A-Za-z0-9_\-]+)/', $body, $tm) === 1, mb_substr($body, 0, 300));
$tok = $tm[1] ?? '';
[$c, $pg] = sign_page_call($tok);
ok('고객이 로그인 없이 서명 페이지를 엶', $c === 200 && is_string($pg) && mb_strpos($pg, get("reports/$RS")[1]['report_no']) !== false, [$c, is_string($pg) ? mb_substr(strip_tags($pg), 0, 200) : $pg]);
ok('서명 페이지에서 보고서 PDF 를 볼 수 있음', strncmp((string)sign_page_call($tok, null, 'doc')[1], '%PDF', 4) === 0);
ok('틀린 링크는 열리지 않음', sign_page_call('wrongtoken1234567890')[0] !== 200 || mb_strpos((string)sign_page_call('wrongtoken1234567890')[1], get("reports/$RS")[1]['report_no']) === false);
ok('서명 페이지로는 다른 API 를 못 씀', (function () { global $E2E; $ch = curl_init($E2E['base'] . 'sign.php?p=customers'); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); $x = (string)curl_exec($ch); curl_close($ch); return mb_strpos($x, '서명고객B') === false; })());
$r = sign_page_call($tok, ['agree' => false, 'name' => '비운영', 'image' => 'data:image/png;base64,' . base64_encode(fx_png(300, 120))]);
ok('확인 체크 없이는 서명 불가', $r[0] >= 400, $r);
$n1 = count(mails());
$r = sign_page_call($tok, ['agree' => true, 'name' => '비운영', 'title' => '과장', 'image' => 'data:image/png;base64,' . base64_encode(fx_png(300, 120))]);
ok('고객 서명 완료', $r[0] === 200 && ($r[1]['ok'] ?? false) === true, $r);
ok('같은 링크로 두 번 서명 불가(1회용)', sign_page_call($tok, ['agree' => true, 'name' => '비운영', 'image' => 'data:image/png;base64,' . base64_encode(fx_png(300, 120))])[0] >= 400);
$d = get("reports/$RS", 'eng1')[1];
ok('서명 완료 상태·서명자·서명 일시가 기록됨', $d['sign_status'] === 'done' && $d['sign']['signed_name'] === '비운영' && (string)$d['sign']['signed_at'] !== '', $d['sign']);
$sf = array_values(array_filter($d['files'], function ($f) { return $f['kind'] === 'signed'; }))[0] ?? ($d['sign_files'][0] ?? null);
ok('서명본 PDF 가 만들어짐', $sf !== null, array_map(function ($f) { return [$f['kind'], $f['filename']]; }, $d['files']));
if ($sf) { $t = pdf_text(file_bytes($RS, $sf['id'])); if ($t !== null) { has('서명본에 서명자 이름', squash($t), '비운영'); ok('서명본에 서명 일시(날짜)가 찍힘', preg_match('/서명 일시\s*' . date('Y-m-d') . '/u', squash($t)) === 1, mb_substr(squash($t), 0, 500)); } }
$m = array_slice(mails(), $n1)[0] ?? ['to' => [], 'attach' => 0];
ok('서명본이 유지보수 담당자(받는 사람)·운영담당자(참조)에게 자동 발송', in_array('b-maint@example.com', $m['to'], true) && in_array('b-ops@example.com', $m['to'], true) && $m['attach'] >= 1, $m['to']);
foreach (['진단 의견 수정' => put("reports/$RS/diagnosis", ['diagnosis' => 'x', 'reviewed' => true], 'eng1'), '서명 받기 끄기' => put("reports/$RS/sign-required", ['on' => false], 'eng1'), '종이 서명본 다시 올리기' => upload("reports/$RS/sign-paper", ['signed_name' => '또'], 's.png', fx_png(), 'eng1', 'file'), '다시 최종 확정' => put("reports/$RS/finalize", ['visual_inspection' => $visAll([$b1]), 'final_comment' => 'x'], 'eng1')] as $nm => $r) ok("서명 완료 뒤 막힘: $nm", $r[0] >= 400, [$r[0], detail($r)]);
eq('서명 완료 보고서는 엔지니어가 못 지움(관리자만)', del("reports/$RS", [], 'lead1')[0], 403);
// 종이 서명본
$r = post('reports', ['customer_id' => $cB, 'report_type' => 'special', 'equipment_ids' => [$b1]], 'eng1'); $RP = (int)$r[1]['id']; $mkDocs($RP, [$b1]);
put("reports/$RP/finalize", ['visual_inspection' => $visAll([$b1]), 'final_comment' => '종이 서명'], 'eng1');
ok('서명자 이름 없이는 종이 서명본 등록 불가', upload("reports/$RP/sign-paper", [], 'paper.png', fx_png(300, 200), 'eng1', 'file')[0] >= 400);
$r = upload("reports/$RP/sign-paper", ['signed_name' => '종이서명자', 'signed_date' => '2026-11-24'], 'paper.png', fx_png(300, 200), 'eng1', 'file');
ok('종이 서명본(스캔) 올리면 서명 완료', $r[0] === 200 && $r[1]['sign_status'] === 'done' && $r[1]['sign']['method'] === 'paper', [$r[0], detail($r)]);
// 현장 서명
$r = post('reports', ['customer_id' => $cB, 'report_type' => 'regular', 'equipment_ids' => [$b1], 'sign_required' => true], 'eng1'); $RO = (int)$r[1]['id']; $mkDocs($RO, [$b1]);
put("reports/$RO/finalize", ['visual_inspection' => $visAll([$b1]), 'final_comment' => '현장 서명'], 'eng1');
$r = post("reports/$RO/sign-request", ['method' => 'onsite', 'name' => '현장서명자'], 'eng1');
ok('현장에서 바로 서명: 메일 없이 링크를 돌려줌', $r[0] === 200 && preg_match('/sign\.php\?t=([A-Za-z0-9_\-]+)/', (string)($r[1]['sign_result']['link'] ?? ''), $om) === 1, [$r[0], detail($r)]);
eq('서명 요청 취소', post("reports/$RO/sign-cancel", [], 'eng1')[0], 200);
ok('취소한 링크로는 서명 불가', sign_page_call($om[1] ?? 'x', ['agree' => true, 'name' => '현장서명자', 'image' => 'data:image/png;base64,' . base64_encode(fx_png(300, 120))])[0] >= 400);
$r = post("reports/$RO/send", ['to' => ['b-ops@example.com'], 'skip_sign' => true], 'eng1');
ok('[서명 없이 보내기]를 고르면 메일 발송', $r[0] === 200, [$r[0], detail($r)]);
// 일반 고객은 보고서마다 켤 수 있음
$r = put("reports/$R4/sign-required", ['on' => true], 'eng1'); eq('일반 고객도 이번 보고서만 서명 받기 켬', $r[1]['sign_required'] ?? null, true);
put("reports/$R4/sign-required", ['on' => false], 'eng1');
mail_off();

section('엔지니어 서명 등록 (2026-12-09)');
$r = upload("users/$eng1/sign", [], 'sign.png', fx_png(300, 120), 'eng1', 'file');
ok('본인 서명 이미지 등록', $r[0] === 200 && $r[1]['has_sign'] === true, [$r[0], detail($r)]);
eq('다른 사람 서명은 못 바꿈', upload("users/$eng1/sign", [], 'sign.png', fx_png(300, 120), 'eng2', 'file')[0], 403);
eq('관리자는 사용자 서명을 등록해 줄 수 있음', upload("users/$eng2/sign", [], 'sign.png', fx_png(300, 120), 'admin', 'file')[0], 200);
$it = array_column(get("reports/$R4", 'eng1')[1]['include']['items'], null, 'key');
eq('서명을 등록하면 포함 항목의 엔지니어 등록 서명을 고를 수 있음', $it['eng_sign']['avail'], true);
eq('서명 지우기', del("users/$eng2/sign")[0], 200);


section('작업 일지: 기록 추가·조회·통계 (2026-12-09 ~ 12-10)');
$ago = function ($min) { return date('Y-m-d H:i', time() - $min * 60); };
$r = post('worklog', ['customer_id' => $cA, 'kind' => 'etc', 'body' => '기타 한 줄 기록 시험', 'work_at' => $ago(120)], 'eng1'); $wEtc = (int)($r[1]['id'] ?? 0);
ok('기타 분류는 한 줄 기록으로 끝남(지원 건이 안 생김)', $r[0] === 200 && $wEtc && empty($r[1]['incident_id']), $r);
eq('분류 여섯 가지에 정기점검·특별점검을 더함 (v37, 사용자 지시 2026-12-10)', array_values(get('worklog/stats', 'eng1')[1]['kinds']), ['장애지원', '작업지원', '원격지원', '부품교체', '메일대응', '정기점검', '특별점검', '기타']);
ok('고객·분류·내용이 없으면 저장 안 됨', post('worklog', ['customer_id' => $cA, 'kind' => 'etc', 'body' => '', 'work_at' => $ago(10)], 'eng1')[0] === 400 && post('worklog', ['customer_id' => $cA, 'kind' => '', 'body' => 'x', 'work_at' => $ago(10)], 'eng1')[0] === 400);
ok('미래 일시는 저장 안 됨', post('worklog', ['customer_id' => $cA, 'kind' => 'etc', 'body' => 'x', 'work_at' => date('Y-m-d H:i', time() + 7200)], 'eng1')[0] === 400);
ok('조회자는 기록을 못 씀', post('worklog', ['customer_id' => $cA, 'kind' => 'etc', 'body' => 'x', 'work_at' => $ago(10)], 'view1')[0] === 403);
ok('다른 고객의 장비는 못 고름', post('worklog', ['customer_id' => $cB, 'kind' => 'etc', 'body' => 'x', 'work_at' => $ago(10), 'equipment_id' => $e1], 'eng1')[0] === 400);
$wInc = [];
foreach (['fault' => '장애지원', 'work' => '작업지원', 'remote' => '원격지원', 'part' => '부품교체', 'mail' => '메일대응'] as $k => $lb) {
    $r = post('worklog', ['customer_id' => $cA, 'kind' => $k, 'body' => "$lb 접수 시험", 'work_at' => $ago(100), 'equipment_id' => $e1], 'eng1'); $wInc[$k] = $r[1];
    $i = !empty($r[1]['incident_id']) ? get('incidents/' . $r[1]['incident_id'], 'eng1')[1] : [];
    ok("$lb 기록은 지원 건(진행 중)을 만듦 (2026-12-10 \"기타만 빼고\")", $r[0] === 200 && ($i['status'] ?? '') === 'open' && ($i['kind'] ?? '') === $k && ($i['kind_label'] ?? '') === $lb, [$r[0], detail($r), $i['kind'] ?? null]);
}
$IF = (int)$wInc['fault']['incident_id']; $IW = (int)$wInc['work']['incident_id'];
$r = post('worklog', ['customer_id' => $cA, 'kind' => 'fault', 'body' => '이어 적기: 디스크 교체함', 'work_at' => $ago(50), 'incident_id' => $IF], 'eng2');
$d = get("incidents/$IF", 'eng1')[1];
ok('지원 건에 이어 적으면 새 건이 아니라 같은 건의 진행 기록에 붙음 (2026-12-10 "연속적인 작업")', $r[0] === 200 && (int)$r[1]['incident_id'] === $IF && count($d['logs']) === 2, [$r[0], count($d['logs'] ?? [])]);
ok('진행 기록은 최근 것이 위', mb_strpos($d['logs'][0]['body'], '이어 적기') !== false);
has('건 화면에 [이어 적기] 칸이 있고 기록 추가 화면으로 보내지 않음', ui_src(), 'in-addbox');
$r = get('incidents?status=open&customer_id=' . $cA, 'eng1')[1]; $rows = $r['rows'] ?? $r['items'] ?? [];
// v37: 앞에서 [점검 시작]으로 만든 점검 건마다 정기점검·특별점검 지원 건이 함께 생깁니다. 작업 일지로 만든 다섯 건은 그대로 다섯 건이고, 점검 분류 건은 DB 의 진행 중 점검 건 수와 같아야 합니다
$notInsp = function ($x) { return !in_array($x['kind'], ['regular', 'special'], true); };
$nInspA = (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE customer_id=$cA AND status='open' AND kind IN ('regular','special')")->fetchColumn();
$nInspAll = (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE status='open' AND kind IN ('regular','special')")->fetchColumn();
ok('지원 건 목록(진행 중)에 다섯 건', count(array_filter($rows, $notInsp)) === 5 && count($rows) === 5 + $nInspA, [count($rows), $nInspA]);
$oi = get("worklog/options/$cA", 'eng1')[1]['incidents'];
ok('고객에게 진행 중인 건이 [기록 추가]의 고를 목록에 나옴', count(array_filter($oi, $notInsp)) === 5 && count($oi) === 5 + $nInspA);
$r = put("incidents/$IF", ['title' => 'TESTA 디스크 장애', 'kind' => 'fault'], 'eng1'); eq('지원 건 제목 고침', $r[1]['title'] ?? null, 'TESTA 디스크 장애');
ok('지원 건 분류를 기타로는 못 바꿈', put("incidents/$IF", ['title' => 'x', 'kind' => 'etc'], 'eng1')[0] === 400);

section('벤더 케이스 (NetApp, 멈춘 케이스 7일)');
$r = post("incidents/$IF/cases", ['case_no' => '2009123456', 'priority' => 'P2', 'opened_at' => date('Y-m-d')], 'eng1'); $K1 = (int)($r[1]['cases'][0]['id'] ?? $r[1]['id'] ?? 0);
$d = get("incidents/$IF", 'eng1')[1]; $K1 = (int)($d['cases'][0]['id'] ?? 0);
ok('지원 건에 벤더 케이스를 붙임(벤더는 NetApp)', $r[0] === 200 && $K1 && $d['cases'][0]['vendor'] === 'NetApp' && $d['cases'][0]['status'] === 'open', $r);
ok('케이스를 열면 진행 기록에 자동 줄이 남음', (bool)array_filter($d['logs'], function ($l) { return $l['is_auto'] && mb_strpos($l['body'], '벤더 케이스 열림') !== false; }));
$r = post("incidents/$IW/cases", ['case_no' => '2009777777'], 'eng1'); $dW = get("incidents/$IW", 'eng1')[1]; $K2 = (int)($dW['cases'][0]['id'] ?? 0);
ok('장애가 아닌 건(작업지원)에도 벤더 케이스를 붙이고 자동 줄은 그 건의 분류를 따름', $r[0] === 200 && $K2 && (bool)array_filter($dW['logs'], function ($l) { return $l['is_auto'] && $l['kind'] === 'work'; }), $r);
ok('같은 번호 케이스는 두 번 못 붙임', post("incidents/$IF/cases", ['case_no' => '2009123456'], 'eng1')[0] === 400);
$r = put("cases/$K1", ['status' => 'part', 'rma_no' => 'RMA-77', 'tracking_no' => 'TRK-9', 'next_check' => date('Y-m-d', time() + 86400 * 2)], 'eng1');
$c1 = get("incidents/$IF", 'eng1')[1]['cases'][0];
ok('케이스 상태(부품 대기)·RMA·운송장·다음 확인일', $r[0] === 200 && $c1['status_label'] === '부품 대기' && $c1['rma_no'] === 'RMA-77' && $c1['tracking_no'] === 'TRK-9' && !$c1['stale'], $c1);
eq('케이스 상태 여섯 가지', array_values(get("incidents/$IF", 'eng1')[1]['case_status']), ['열림', '벤더 대기', '고객 대기', '부품 대기', '해결', '종료']);
ok('케이스가 열려 있으면 지원 건을 완료할 수 없음', post("incidents/$IF/close", ['cause' => 'a', 'action' => 'b'], 'eng1')[0] === 409);
ok('케이스가 붙은 지원 건은 지울 수 없음', del("incidents/$IF", [], 'eng1')[0] === 400);
$pdo->exec("UPDATE mrs_vendor_case SET status_at='" . date('Y-m-d H:i:s', time() - 86400 * 8) . "', next_check=NULL WHERE id=$K1");
$c1 = get("incidents/$IF", 'eng1')[1]['cases'][0]; $dash = get('dashboard', 'eng1')[1];
ok('7일 넘게 상태가 그대로면 멈춘 케이스', $c1['stale'] === true && (int)get("incidents/$IF", 'eng1')[1]['stale_days'] === 7, $c1);
$wd = $dash['worklog'] ?? $dash['wl'] ?? null;
ok('대시보드에 진행 중 지원 건·멈춘 케이스', $wd && (int)$wd['incidents']['open_n'] === 5 + $nInspAll && (int)$wd['incidents']['stale_n'] === 1, array_keys($dash));
$pdo->exec("UPDATE mrs_vendor_case SET status_at='" . date('Y-m-d H:i:s') . "', next_check='" . date('Y-m-d', time() - 86400) . "' WHERE id=$K2");
ok('다음 확인일이 지나도 멈춘 케이스', get("incidents/$IW", 'eng1')[1]['cases'][0]['stale'] === true);
mail_on(); $n0 = count(mails()); $pdo->exec("UPDATE mrs_user SET email='eng1@datanex.example' WHERE id=$eng1");
$r = post('worklog/stale-mail', [], 'admin'); $ms = array_slice(mails(), $n0); $pdo->exec("UPDATE mrs_user SET email='' WHERE id=$eng1");
ok('멈춘 케이스 알림 메일이 담당 엔지니어에게 나감', $r[0] === 200 && (int)$r[1]['sent'] === 1 && count($ms) === 1 && $ms[0]['to'] === ['eng1@datanex.example'], [$r[1], array_column($ms, 'to')]);
ok('알림 메일은 고객에게 가지 않음', !array_filter($ms, function ($m) { return (bool)array_filter($m['to'], function ($t) { return preg_match('/^(a-|b-|ops|it)/', $t); }); }), array_column($ms, 'to'));
ok('알림 메일은 관리자만 직접 보낼 수 있음', post('worklog/stale-mail', [], 'eng1')[0] === 403);
ok('종료는 원인·조치를 적어야 함', post("cases/$K1/close", ['cause' => '', 'action' => ''], 'eng1')[0] === 400 && put("cases/$K1", ['status' => 'closed'], 'eng1')[0] === 400);
$r = post("cases/$K1/close", ['cause' => '디스크 불량', 'action' => '디스크 교체', 'parts' => 'X336A 1개'], 'eng1');
$d = get("incidents/$IF", 'eng1')[1];
ok('케이스 종료(원인·조치·부품)를 적으면 부품교체 기록이 건에 남음', $r[0] === 200 && $d['cases'][0]['status'] === 'closed' && (bool)array_filter($d['logs'], function ($l) { return $l['kind'] === 'part' && mb_strpos($l['body'], '교체 부품: X336A 1개') !== false; }), $r[1]);
$r = post("incidents/$IF/close", ['cause' => '디스크 불량', 'action' => '교체 완료'], 'eng1');
ok('엔지니어가 지원 건을 완료로 닫음, 걸린 시간이 나옴', $r[0] === 200 && $r[1]['status'] === 'done' && $r[1]['span'] !== '', $r);
ok('완료한 건에는 케이스를 못 붙임', post("incidents/$IF/cases", ['case_no' => '1'], 'eng1')[0] === 400);
$r = post("incidents/$IF/reopen", [], 'eng1'); ok('지원 건 다시 열기', $r[0] === 200 && $r[1]['status'] === 'open'); post("incidents/$IF/close", ['cause' => '디스크 불량', 'action' => '교체 완료'], 'eng1');
post("cases/$K2/close", ['cause' => 'c', 'action' => 'a'], 'eng1');
$rm = (int)$wInc['mail']['incident_id']; $r = del('worklog/' . $wInc['mail']['id'], [], 'eng1');
ok('잘못 적은 기록을 지우면 빈 지원 건도 함께 지워짐', $r[0] === 200 && get("incidents/$rm", 'eng1')[0] === 404, $r);

section('작업 일지: 조회·통계·기간 보고·붙임 파일');
$r = get('worklog?customer_id=' . $cA, 'eng1')[1];
$nInspLog = (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog WHERE customer_id=$cA AND is_auto=0 AND kind IN ('regular','special')")->fetchColumn(); // v37: 점검을 시작한 줄 (점검 건마다 한 줄)
ok('기록 조회: 시스템이 남긴 자동 줄은 빠짐', $r['total'] === 8 + $nInspLog && $r['total'] - $r['by_kind']['regular'] - $r['by_kind']['special'] === 8 && !array_filter($r['rows'], function ($x) { return $x['is_auto']; }), [$r['total'], $r['by_kind']]);
ok('분류로 거르기', get("worklog?customer_id=$cA&kind=fault", 'eng1')[1]['total'] === 2 && get("worklog?customer_id=$cA&kind=etc", 'eng1')[1]['total'] === 1);
ok('글로 찾기(내용)', get('worklog?q=' . rawurlencode('디스크 교체함'), 'eng1')[1]['total'] === 1);
ok('엔지니어로 거르기', get("worklog?user_id=$eng2", 'eng1')[1]['total'] === 1);
ok('기간으로 거르기(어제까지는 0건)', get('worklog?to=' . date('Y-m-d', time() - 86400 * 2), 'eng1')[1]['total'] === 0);
sleep(1); $r = put("worklog/$wEtc", ['customer_id' => $cA, 'kind' => 'etc', 'body' => '기타 한 줄 기록 고침', 'work_at' => $ago(120)], 'eng2');
ok('수정은 엔지니어 누구나, 고친 표시와 감사 기록', $r[0] === 200 && $r[1]['edited'] === true && $r[1]['body'] === '기타 한 줄 기록 고침', $r);
ok('예전 한 줄 기록은 내용만 고쳐도 건이 안 생김', empty($r[1]['incident_id']));
$st = get('worklog/stats?from=' . date('Y') . '-01-01', 'eng1')[1];
ok('통계: 분류별 건수', $st['total'] - $st['by_kind']['regular'] - $st['by_kind']['special'] === 8 && $st['by_kind']['fault'] === 2 && $st['by_kind']['etc'] === 1, $st['by_kind']);
ok('통계: 고객별·장비별·달별', count($st['customers']) >= 1 && count($st['equipment']) >= 1 && count($st['months']) >= 1);
$u = array_column($st['users'], null, 'id');
ok('통계: 엔지니어별 비교', isset($u[$eng1], $u[$eng2]), array_keys($u));
$s1u = get("worklog/stats?user_id=$eng2", 'eng1')[1];
ok('통계: 엔지니어 한 사람만 조회', $s1u['total'] === 1 && $s1u['user_id'] === $eng2 && $s1u['user_name'] !== '', [$s1u['total'], $s1u['user_name']]);
$ef = array_column($st['equip_faults'], null, 'id');
ok('통계: 장비별 장애 현황(장애지원 건만 셈)', isset($ef[$e1]) && (int)$ef[$e1]['n'] === 1, $st['equip_faults']);
$x = call('GET', 'worklog/report?from=' . date('Y') . '-01-01', null, 'eng1'); $xt = zip_text($x[1], '/xl\/workbook\.xml/');
ok('기간 보고 엑셀(내부용)', $x[0] === 200 && strncmp((string)$x[1], 'PK', 2) === 0);
foreach (['기록 수', '엔지니어별', '장비별 장애', '벤더 케이스'] as $sh) has("기간 보고 엑셀에 [$sh]", $xt, $sh);
ok('기록 조회 엑셀 내려받기', strncmp((string)call('GET', "worklog/export?customer_id=$cA", null, 'eng1')[1], 'PK', 2) === 0);
$r = upload("worklog/$wEtc/files", [], 'shot.png', fx_png(2400, 1200), 'eng1', 'files[]');
$f0 = $r[1]['files'][0] ?? null;
ok('기록에 사진 붙이기(큰 사진은 1920 으로 줄임)', $r[0] === 200 && $f0 && (int)($f0['w'] ?? $f0['width'] ?? 0) <= 1920, $r);
$r = upload("worklog/$wEtc/files", [], '작업결과.txt', "작업 결과 로그\nok\n", 'eng1', 'files[]'); $f1 = $r[1]['files'][1] ?? null;
ok('사진 말고 관련 파일도 붙임', $r[0] === 200 && $f1, $r);
if ($f1) { $g = call('GET', 'worklog/files/' . $f1['id'], null, 'view1'); ok('붙인 파일을 바로 봄', $g[0] === 200 && strpos((string)$g[1], '작업 결과 로그') !== false); }
ok('실행 파일 같은 것은 못 붙임', upload("worklog/$wEtc/files", [], 'x.php', '<?php echo 1;', 'eng1', 'files[]')[0] === 400);
if ($f0) { $r = del('worklog/files/' . $f0['id'], [], 'eng1'); ok('붙인 사진 지우기', $r[0] === 200 && count($r[1]['files']) === 1); }
$r = post('worklog/paste', ['customer_id' => $cA, 'text' => "Case Number: 2009555111\nPriority: P3\nRMA: 8001234567\nTracking Number: 1Z999AA10123456784\n안녕하세요"], 'eng1');
ok('벤더 메일 붙여 넣기: 이름표가 붙은 값만 채움(AI 키 없음)', $r[0] === 200 && $r[1]['fields']['case_no'] === '2009555111' && $r[1]['fields']['priority'] === 'P3' && $r[1]['ai'] === 'off', $r[1]);
$r = post('worklog/paste', ['customer_id' => $cA, 'text' => '케이스 이야기는 없는 글입니다.'], 'eng1');
ok('글에 없는 값은 지어내지 않음(빈칸)', $r[1]['fields']['case_no'] === '' && $r[1]['fields']['rma_no'] === '', $r[1]['fields']);
$ck = 'e2e-' . bin2hex(random_bytes(6)); $a = post('worklog', ['customer_id' => $cA, 'kind' => 'etc', 'body' => '오프라인에서 적은 글', 'work_at' => $ago(5), 'client_key' => $ck], 'eng1'); $b = post('worklog', ['customer_id' => $cA, 'kind' => 'etc', 'body' => '오프라인에서 적은 글', 'work_at' => $ago(5), 'client_key' => $ck], 'eng1');
ok('오프라인 임시 저장을 두 번 올려도 한 번만 들어감', $a[1]['id'] === $b[1]['id'] && !empty($b[1]['duplicate']));
$oc = get('worklog/offcat', 'eng1')[1]; $ocs = $oc['customers'] ?? $oc;
ok('오프라인용 고객·사이트·장비 목록', count($ocs) >= 3 && isset(array_values($ocs)[0]['equipment']), array_keys($oc));
$r = get("equipment/$e1/history", 'eng1')[1];
ok('장비 이력 화면에 그 장비의 작업 일지', (int)($r['worklog']['total'] ?? 0) >= 3, array_keys($r));
ok('[오래된 장비] 메뉴는 지움(2026-12-10), 설치일 칸은 유지', mb_strpos(ui_src(), "'wlold'") === false && array_key_exists('installed_at', get("customers/$cA", 'eng1')[1]['equipment'][0]));
$nav = ui_src(); $p1 = mb_strpos($nav, '기록 추가'); 
ok('왼쪽 메뉴 [작업 일지] 대분류: 기록 추가, 지원 건 · 벤더 케이스, 기록 조회, 통계 · 기간 보고', preg_match('/기록 추가.{0,400}지원 건 · 벤더 케이스.{0,400}기록 조회.{0,400}통계 · 기간 보고/su', $nav) === 1);

section('요청 8 · 작업계획서 (OS, 컨트롤러, 디스크 교체, 장애 처리 등)');
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'workplan', 'work_subtype' => 'os_upgrade', 'equipment_ids' => [$e1], 'inspection_date' => date('Y-m-d')], 'eng1'); $RW = (int)($r[1]['id'] ?? 0); $dW = $r[1];
ok('작업계획서(OS 업그레이드)를 만듦', $r[0] === 200 && $RW && mb_strpos($dW['title'], 'OS 업그레이드 작업계획서') !== false, [$r[0], detail($r), $dW['title'] ?? null]);
$steps = $dW['plan']['steps'] ?? [];
ok('작업 종류에 맞는 기본 단계가 채워짐(사전 작업 ~ 최종 점검)', count($steps) >= 5 && mb_strpos(json_encode($steps, JSON_UNESCAPED_UNICODE), 'OS 업그레이드') !== false && mb_strpos(json_encode($steps, JSON_UNESCAPED_UNICODE), '최종 점검') !== false, array_keys($dW['plan'] ?? []));
foreach (['controller' => '컨트롤러 교체', 'disk' => '디스크 교체', 'incident' => '장애 처리'] as $wt => $lb) {
    $x = post('reports', ['customer_id' => $cA, 'report_type' => 'workplan', 'work_subtype' => $wt, 'equipment_ids' => [$e1], 'inspection_date' => date('Y-m-d')], 'eng1');
    ok("작업계획서 종류: $lb", $x[0] === 200 && mb_strpos($x[1]['title'], "$lb 작업계획서") !== false, [$x[0], $x[1]['title'] ?? detail($x)]); del('reports/' . (int)$x[1]['id']);
}
$pl = $dW['plan']; $pl['steps'][0]['detail'] = '엔지니어가 고친 사전 회의 내용'; $pl['rollback'] = '원복 계획 시험 글';
$r = put("reports/$RW/plan", ['plan' => $pl], 'eng1');
ok('작업 단계를 엔지니어가 고침', $r[0] === 200 && mb_strpos(json_encode($r[1]['plan'], JSON_UNESCAPED_UNICODE), '엔지니어가 고친 사전 회의 내용') !== false, detail($r));
$r = $mkDocs($RW, [$e1]); $f = array_column($r[1]['files'] ?? [], null, 'format');
ok('작업계획서도 AI 조언·검토 뒤 PPT·엑셀·PDF 생성', isset($f['pptx'], $f['xlsx'], $f['pdf']), detail($r));
$t = isset($f['pdf']) ? pdf_text(file_bytes($RW, $f['pdf']['id'])) : null;
if ($t !== null) { $q = squash($t); has('작업계획서 문서에 고친 단계가 들어감', $q, squash('엔지니어가 고친 사전 회의 내용')); has('작업계획서 문서 제목', $q, squash('OS 업그레이드 작업계획서')); }
ok('작업계획서도 현장용 출력 대상', strncmp((string)call('GET', "reports/$RW/sheet", null, 'eng1')[1], '%PDF', 4) === 0);
$r = put("reports/$RW/finalize", ['visual_inspection' => $visAll([$e1]), 'final_comment' => '작업 계획 확정'], 'eng1');
ok('작업계획서 최종 확정', $r[0] === 200 && in_array($r[1]['status'], ['completed', 'sent'], true), detail($r));
$h = get("reports/$RW/history", 'eng1'); $hr = json_encode($h[1], JSON_UNESCAPED_UNICODE);
ok('작업계획서는 점검 이력에 안 쌓임', mb_strpos($hr, get("reports/$RW")[1]['report_no']) === false, mb_substr($hr, 0, 300));

section('요청 9 · 보고서 관리: 목록·찾기·수정·삭제, 대시보드');
$all = get('reports?period=all', 'eng1')[1]; $rows = $all['items'] ?? $all['rows'] ?? $all;
ok('보고서 목록(전체 기간)에 만든 보고서가 모두 남음', count($rows) >= 6, is_array($all) ? array_keys($all) : $all);
$one = $rows[0];
ok('목록 줄에 번호·제목·고객·상태·장비', isset($one['report_no'], $one['title'], $one['customer_name'], $one['status']) && array_key_exists('equipments', $one), array_keys($one));
$f1 = get('reports?period=all&report_type=workplan', 'eng1')[1]; $f1 = $f1['items'] ?? $f1['rows'] ?? $f1;
ok('종류로 거르기(작업계획서)', count($f1) === 1 && (int)$f1[0]['id'] === $RW, count($f1));
$f2 = get("reports?period=all&customer_id=$cB", 'eng1')[1]; $f2 = $f2['items'] ?? $f2['rows'] ?? $f2;
ok('고객으로 거르기', count($f2) >= 1 && !array_filter($f2, function ($x) use ($cB) { return (int)$x['customer_id'] !== $cB; }));
$no = get("reports/$R4")[1]['report_no']; $f3 = get('reports?period=all&q=' . rawurlencode($no), 'eng1')[1]; $f3 = $f3['items'] ?? $f3['rows'] ?? $f3;
ok('보고서 번호로 찾기', count($f3) === 1 && (int)$f3[0]['id'] === $R4);
$f4 = get('reports?period=all&status=draft', 'eng1')[1]; $f4 = $f4['items'] ?? $f4['rows'] ?? $f4;
ok('상태로 거르기', !array_filter($f4, function ($x) { return $x['status'] !== 'draft'; }));
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1]], 'eng1'); $RD = (int)$r[1]['id'];
$r = put("reports/$RD", ['title' => '제목을 고친 보고서', 'report_type' => 'regular', 'customer_id' => $cA, 'equipment_ids' => [$e1]], 'eng1');
ok('진행 중 보고서 수정(제목)', $r[0] === 200 && $r[1]['title'] === '제목을 고친 보고서', detail($r));
eq('엔지니어는 보고서를 못 지움(삭제 권한 없음)', del("reports/$RD", [], 'eng1')[0], 403);
eq('팀장·관리자는 진행 중 보고서를 지움', del("reports/$RD", [], 'admin')[0], 200);
eq('지운 보고서는 목록·상세에서 없어짐', get("reports/$RD")[0], 404);
$lockedId = $RW; ok('최종 확정한 보고서는 팀장도 못 지움(관리자만)', del("reports/$lockedId", [], 'lead1')[0] === 403);
$db = get('dashboard', 'eng1')[1];
ok('대시보드: 고객·장비·보고서 수, 상태별, 최근 보고서, 주의 보고서', $db['customers'] >= 2 && $db['equipment'] >= 4 && $db['reports'] >= 5 && count($db['recent']) >= 5 && isset($db['by_status'], $db['attention'], $db['inspect']), array_keys($db));
ok('대시보드: 판정이 위험인 보고서가 [주의]에 모임', !array_filter($db['attention'], function ($x) { return $x['overall_status'] !== 'critical'; }));
ok('대시보드: 점검 주기 현황(고객별 다음 점검)', is_array($db['inspect']) && $db['inspect'], $db['inspect']);
eq('조회자도 대시보드를 봄', get('dashboard', 'view1')[0], 200);

section('사용자 삭제·비활성 때 인수인계 (2026-12-10 리뷰 뒤 결정)');
$r = $mk('eng3', '박인계', 'engineer'); $eng3 = (int)($r[1]['id'] ?? 0); login('eng3');
$r = post('customers', ['name' => '인계고객']); $cH = (int)$r[1]['id']; $eH = (int)$mkEq($cH, 'HAND1')[1]['id'];
post("customers/$cH/assign", ['kind' => 'main', 'user_id' => $eng3]);
upload("customers/$cH/logs", ['equipment_id' => $eH], 'HAND1.txt', fx_log(['name' => 'HAND1', 'serials' => ['952200001111', '952200001112'], 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = post('reports', ['customer_id' => $cH, 'report_type' => 'regular', 'equipment_ids' => [$eH]], 'eng3'); $RH = (int)$r[1]['id'];
$r = del("users/$eng3");
ok('정 담당 고객·진행 중 보고서가 있는 사용자는 인수인계 없이 못 지움', $r[0] === 409 && mb_strpos(detail($r), '인수인계') !== false, detail($r));
$r = put("users/$eng3", ['username' => 'eng3', 'full_name' => '박인계', 'role' => 'engineer', 'dept_id' => $deptId, 'is_active' => false]);
ok('비활성으로 바꿀 때도 인수인계 담당이 필요', $r[0] === 409, [$r[0], detail($r)]);
$r = call('DELETE', "users/$eng3", ['to_user_id' => $eng2]);
ok('인수인계 담당을 고르면 삭제됨', $r[0] === 200, detail($r));
$cu = get("customers/$cH")[1]; $as = json_encode($cu['assign'] ?? $cu['assigns'] ?? $cu, JSON_UNESCAPED_UNICODE);
ok('정 담당 고객이 인수인계 받은 사람에게 넘어감', (int)$pdo->query("SELECT user_id FROM mrs_customer_assign WHERE customer_id=$cH AND kind='main'")->fetchColumn() === $eng2);
eq('진행 중 보고서의 담당 엔지니어도 넘어감', (int)get("reports/$RH")[1]['engineer_id'], $eng2);
ok('보고서·로그·장비는 고객에 그대로 남음', get("reports/$RH")[0] === 200 && count(get("customers/$cH/logs")[1]['items'] ?? get("customers/$cH/logs")[1]) >= 1);
eq('본인 계정은 못 지움', del('users/' . (int)get('auth/me')[1]['id'])[0], 400);

section('계약 종료 · 유지보수 제외 고객 (기록은 남김)');
$r = post("customers/$cH/contract", ['ended' => true, 'date' => date('Y-m-d'), 'note' => '계약 만료']);
ok('계약 종료로 표시', $r[0] === 200 && !empty($r[1]['ended']), array_keys($r[1]));
ok('계약 종료 고객의 보고서·로그는 그대로 조회됨', get("reports/$RH")[0] === 200);
$r = post('worklog', ['customer_id' => $cH, 'kind' => 'etc', 'body' => '계약 종료 뒤 문의 전화', 'work_at' => $ago(3)], 'eng1');
ok('계약 종료 고객에도 작업 일지를 적을 수 있음', $r[0] === 200 && $r[1]['customer_ended'] === true, detail($r));
ok('보고서·작업 일지가 있는 고객은 지울 수 없음', del("customers/$cH")[0] === 400);
ok('종료 3년이 안 지나면 원본 정리 못 함', post("customers/$cH/purge-raw", [])[0] === 400);
eq('원본 정리는 관리자만', post("customers/$cH/purge-raw", [], 'eng1')[0], 403);
$r = post("customers/$cH/contract", ['ended' => false]); ok('계약 재개', $r[0] === 200 && empty($r[1]['ended']));

section('버전·펌웨어 기준, 무시 규칙');
$fw = get('fw-rules', 'eng1'); ok('버전·펌웨어 기준 목록을 봄', $fw[0] === 200 && count($fw[1]['rows']) >= 1, is_array($fw[1]) ? array_keys($fw[1]) : $fw[1]);
eq('기준은 관리자만 바꿈', post('fw-rules', ['component' => 'os', 'kind' => 'issue', 'family' => 'cdot', 'ver_from' => '9.13.1', 'ver_to' => '9.13.1P10', 'severity' => 'warning', 'title' => 'x'], 'eng1')[0], 403);
$r = post('fw-rules', ['component' => 'os', 'kind' => 'issue', 'family' => 'cdot', 'ver_from' => '9.13.1', 'ver_to' => '9.13.1P10', 'severity' => 'warning', 'title' => '시험용 OS 알려진 문제', 'detail' => '시험 기준', 'fix' => '9.13.1P11 이상'], 'admin'); $fwId = (int)($r[1]['id'] ?? 0);
ok('관리자가 OS 버전 기준을 추가', $r[0] === 200 && $fwId, detail($r));
post("reports/$RH/relog", [], 'eng2'); $d = get("reports/$RH", 'eng2')[1]; $fj = json_encode($d['equipments'] ?? $d, JSON_UNESCAPED_UNICODE);
ok('추가한 기준이 그 버전을 쓰는 장비의 진단에 나타남', mb_strpos($fj, '시험용 OS 알려진 문제') !== false, mb_substr($fj, 0, 400));
$fd = null; foreach (($d['equipments'] ?? []) as $e) foreach (($e['analysis']['findings'] ?? []) as $x) if (mb_strpos($x['title'], '시험용 OS 알려진 문제') !== false) $fd = $x;
ok('진단 항목마다 무시할 수 있는 열쇠가 있음', (bool)$fd);
if ($fd) {
    $r = post('ignore-rules', ['equipment_id' => $eH, 'category' => $fd['category'], 'title' => $fd['title'], 'key' => $fd['key'] ?? '', 'reason' => '고객과 협의함', 'report_id' => $RH], 'eng2');
    ok('진단 항목을 이 장비에서 무시하도록 등록', $r[0] === 200, detail($r));
    $d = get("reports/$RH", 'eng2')[1]; $left = false; foreach ($d['equipments'] as $e) foreach (($e['analysis']['findings'] ?? []) as $x) if (mb_strpos($x['title'], '시험용 OS 알려진 문제') !== false && empty($x['ignored'])) $left = true;
    $ign = false; foreach ($d['equipments'] as $e) foreach (($e['analysis']['ignored'] ?? []) as $x) if (mb_strpos($x['title'], '시험용 OS 알려진 문제') !== false && ($x['ignored']['reason'] ?? '') === '고객과 협의함') $ign = true;
    ok('무시한 항목은 판정에서 빠지고 [무시한 항목]에 사유와 함께 남음', !$left && $ign);
    ok('모든 장비에 적용하는 무시 규칙은 관리자만', post('ignore-rules', ['category' => $fd['category'], 'title' => $fd['title']], 'eng2')[0] === 403);
    $ig = get('ignore-rules', 'eng2')[1]; $igr = $ig['items'] ?? $ig['rules'] ?? $ig; ok('무시 규칙 목록·삭제', count($igr) >= 1 && del('ignore-rules/' . (int)$igr[0]['id'], [], 'eng2')[0] === 200, $ig);
}
del("fw-rules/$fwId", [], 'admin');

section('시스템 설정 · 백업 · 보안');
eq('설정은 관리자만 봄', get('settings', 'eng1')[0], 403);
$st = get('settings')[1]; $sj = json_encode($st, JSON_UNESCAPED_UNICODE);
ok('설정 화면 값(메일·AI·회사)', mb_strpos($sj, 'smtp_host') !== false && mb_strpos($sj, 'company_name') !== false && (mb_strpos($sj, 'ai_api_key') !== false || mb_strpos($sj, 'anthropic') !== false), mb_substr($sj, 0, 300));
put('settings', ['values' => ['smtp_pass' => 'S3cret!pw']]); $sj = json_encode(get('settings')[1], JSON_UNESCAPED_UNICODE);
ok('저장한 비밀번호는 화면으로 다시 내보내지 않음', mb_strpos($sj, 'S3cret!pw') === false);
$bk = call('GET', 'backup'); ok('백업 파일 내려받기(관리자)', $bk[0] === 200 && strncmp((string)$bk[1], 'PK', 2) === 0 && strlen($bk[1]) > 1000, [$bk[0], strlen((string)$bk[1])]);
eq('백업은 관리자만', call('GET', 'backup', null, 'eng1')[0], 403);
$raw = function ($method, $p, $hdr = []) { global $E2E; $ch = curl_init($E2E['base'] . 'api/index.php?p=' . $p); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr, CURLOPT_POSTFIELDS => $method === 'GET' ? null : '{}']); $b = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return [$c, $b]; };
eq('로그인 없이는 고객 목록을 못 봄', $raw('GET', 'customers')[0], 401);
eq('로그인 없이는 보고서 파일을 못 받음', $raw('GET', "reports/$R1/files/1")[0], 401);
ok('X-MRS 머리글 없는 변경 요청은 거절(다른 사이트에서 보낸 요청 막기)', in_array($raw('POST', 'auth/logout')[0], [400, 403], true), $raw('POST', 'auth/logout'));
foreach (['data/mrs.sqlite', 'data/.htaccess', 'api/config.php', 'api/inc/analyzer.php'] as $pth) { $ch = curl_init($E2E['base'] . $pth); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); $b = (string)curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); if ($pth === 'api/inc/analyzer.php' || $pth === 'api/config.php') ok("$pth 를 주소로 직접 불러도 내용이 안 나옴", strpos($b, 'function ') === false && strpos($b, 'db_pass') === false, [$c, substr($b, 0, 80)]); }
ok('data 폴더는 웹에서 막는 설정 파일이 있음', is_file($E2E['dir'] . '/mrs/data/.htaccess') && stripos((string)file_get_contents($E2E['dir'] . '/mrs/data/.htaccess'), 'deny') !== false);
$au = get('audit')[1]; $rows = $au['items'] ?? $au; $acts = array_unique(array_column((array)$rows, 'action'));
ok('감사 기록: 보고서·고객·작업 일지 변경이 남음', count(array_intersect(['report.finalize', 'worklog.edit', 'user.delete'], $acts)) >= 2 || count($acts) >= 10, array_slice($acts, 0, 40));

section('요청 8 · 고객이 원하는 별도 양식 등록 (치환자 양식 · 고객 양식 설계)');
$mkX = function ($cells) { global $E2E; $tmp = $E2E['dir'] . '/tpl_' . bin2hex(random_bytes(4)) . '.xlsx'; $z = new ZipArchive(); $z->open($tmp, ZipArchive::CREATE);
    $ss = ''; $row = ''; foreach ($cells as $i => $c) { $ss .= '<si><t>' . htmlspecialchars($c, ENT_XML1) . '</t></si>'; $row .= '<row r="' . ($i + 1) . '"><c r="A' . ($i + 1) . '" t="s"><v>' . $i . '</v></c></row>'; }
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="점검" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
    $z->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $ss . '</sst>');
    $z->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $row . '</sheetData></worksheet>');
    $z->close(); $b = file_get_contents($tmp); @unlink($tmp); return $b; };
$ph = get('templates/placeholders', 'eng1'); ok('치환자 안내 목록', $ph[0] === 200 && mb_strpos(json_encode($ph[1], JSON_UNESCAPED_UNICODE), 'customer_name') !== false);
$r = upload('templates', ['name' => '고객A 전용 엑셀 양식', 'report_type' => 'regular', 'customer_id' => $cA, 'description' => '시험'], 'custom.xlsx', $mkX(['고객 전용 점검서', '고객: {{customer_name}}', '번호: {{report_no}}', '의견: {{final_comment}}']), 'admin', 'file'); $tplId = (int)($r[1]['id'] ?? 0);
ok('고객 전용 양식 파일(xlsx) 등록', $r[0] === 200 && $tplId, detail($r));
ok('pptx·xlsx 가 아닌 파일은 양식으로 못 올림', upload('templates', ['name' => 'x'], 'x.txt', 'abc', 'admin', 'file')[0] === 400);
eq('엔지니어는 양식을 못 등록(양식 관리 권한)', upload('templates', ['name' => 'x'], 'c.xlsx', $mkX(['a']), 'eng1', 'file')[0], 403);
ok('양식 목록에 보임(그 고객 것 + 공용)', (bool)array_filter(get("templates?customer_id=$cA", 'eng1')[1], function ($t) use ($tplId) { return (int)$t['id'] === $tplId; }));
$r = call('PUT', "templates/$tplId", ['name' => '고객A 전용 엑셀 양식 v2', 'report_type' => 'regular', 'customer_id' => $cA], 'admin', []);
ok('양식 이름 수정', $r[0] === 200 && $r[1]['name'] === '고객A 전용 엑셀 양식 v2', detail($r));
ok('양식 없이 고객 양식 보고서는 못 만듦', post('reports', ['customer_id' => $cA, 'report_type' => 'custom', 'equipment_ids' => [$e1]], 'eng1')[0] === 400);
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'custom', 'template_id' => $tplId, 'equipment_ids' => [$e1]], 'eng1'); $RC = (int)($r[1]['id'] ?? 0);
ok('고객 양식으로 보고서를 만듦', $r[0] === 200 && $RC, detail($r));
$r = $mkDocs($RC, [$e1]); $fs = $r[1]['files'] ?? []; $cf = null; foreach ($fs as $x) if (mb_strpos(json_encode($x, JSON_UNESCAPED_UNICODE), '양식') !== false || ($x['kind'] ?? '') === 'custom') $cf = $x;
ok('고객 양식 보고서 파일 생성', $r[0] === 200 && count($fs) >= 1, detail($r) ?: $fs);
$found = false; foreach ($fs as $x) { $zt = $x['format'] === 'xlsx' ? zip_text(file_bytes($RC, $x['id'])) : ''; if (mb_strpos($zt, '고객 전용 점검서') !== false) { $found = true; has('양식의 치환자가 실제 값으로 바뀜(고객명)', $zt, '고객: 시험고객A'); has('양식의 치환자가 실제 값으로 바뀜(보고서 번호)', $zt, '번호: ' . get("reports/$RC")[1]['report_no']); hasnt('남은 치환자가 없음', $zt, '{{customer_name}}'); } }
ok('등록한 양식 파일 그대로를 바탕으로 문서가 나옴', $found, array_column($fs, 'format'));
put("reports/$RC/finalize", ['visual_inspection' => $visAll([$e1]), 'final_comment' => '고객 양식 확정'], 'eng1');
ok('확정한 보고서가 쓴 양식은 못 지움', del("templates/$tplId")[0] === 400);

$r = call('POST', 'forms', ['name' => '고객A 점검 양식(설계)', 'customer_id' => $cA, 'report_type' => 'regular'], 'admin', []); $fmId = (int)($r[1]['id'] ?? 0);
ok('고객 양식 설계를 새로 만듦(샘플 없이 기본 설계)', $r[0] === 200 && $fmId && !empty($r[1]['spec']['sections'] ?? $r[1]['spec']), [$r[0], detail($r)]);
$r = upload('forms', ['name' => '샘플에서 만든 양식', 'customer_id' => $cA, 'use_ai' => '0', 'fill' => 'rebuild'], 'sample.xlsx', $mkX(['시험고객A 정기 점검서', '1. 점검 개요', '2. 디스크 상태', '3. 종합 의견']), 'admin', 'file'); $fm2 = (int)($r[1]['id'] ?? 0);
ok('샘플 파일을 올려 양식을 만듦(AI 키 없으면 규칙으로, 경고 표시)', $r[0] === 200 && $fm2 && ($r[1]['warning'] ?? '') !== '', [$r[0], detail($r), $r[1]['warning'] ?? null]);
ok('샘플 속 고객 이름은 치환자로 바뀌어 보관(AI 로 고객명을 보내지 않음)', mb_strpos((string)$pdo->query("SELECT source_text FROM mrs_form WHERE id=$fm2")->fetchColumn(), '{{customer_name}}') !== false && mb_strpos((string)$pdo->query("SELECT source_text FROM mrs_form WHERE id=$fm2")->fetchColumn(), '시험고객A') === false);
ok('AI 키가 없으면 깊은 AI 분석은 안내와 함께 멈춤', post("forms/$fm2/ai-deep", ['step' => 'analyze'])[0] === 400);
$pv = call('GET', "forms/$fmId/preview?fmt=pdf", null, 'admin'); ok('양식 미리 보기(PDF)', strncmp((string)$pv[1], '%PDF', 4) === 0, [$pv[0], is_array($pv[1]) ? $pv[1] : substr((string)$pv[1], 0, 60)]);
$r = post("customers/$cA/forms", ['report_type' => 'regular', 'form_id' => $fmId, 'note' => '이번 분기부터']); ok('고객이 쓸 양식으로 고름', $r[0] === 200, detail($r));
$bx = get("customers/$cA/form-box", 'eng1')[1]; $bj = json_encode($bx, JSON_UNESCAPED_UNICODE);
ok('고객 화면 안 [양식] 상자에 양식과 적용 상태가 보임', mb_strpos($bj, '고객A 점검 양식(설계)') !== false && mb_strpos($bj, '정기점검 보고서') !== false, mb_substr($bj, 0, 300));
$r = post('reports', ['customer_id' => $cA, 'report_type' => 'regular', 'equipment_ids' => [$e1]], 'eng1'); $RF = (int)$r[1]['id'];
ok('고른 뒤 새로 만드는 보고서부터 그 양식으로 작성', (int)($r[1]['form_id'] ?? $r[1]['form']['id'] ?? 0) === $fmId, array_keys($r[1]));
ok('이미 만든 보고서는 그대로(예전 보고서에는 양식이 안 붙음)', (int)(get("reports/$R4", 'eng1')[1]['form_id'] ?? 0) === 0);
$r = $mkDocs($RF, [$e1]); ok('고객 양식 설계로 PPT·엑셀·PDF 생성', count($r[1]['files'] ?? []) >= 3, detail($r));
ok('고객 전용 양식으로 현장용 출력', strncmp((string)call('GET', "reports/$RF/form-sheet", null, 'eng1')[1], '%PDF', 4) === 0);
$r = post("forms/$fmId/copy", []); ok('양식 복사', $r[0] === 200 && (int)$r[1]['id'] !== $fmId, detail($r)); 
ok('양식 삭제(지운 양식은 목록에서 빠짐)', del('forms/' . (int)$r[1]['id'])[0] === 200 && !array_filter(get('forms')[1]['items'] ?? get('forms')[1], function ($f) use ($r) { return (int)$f['id'] === (int)$r[1]['id']; }));
post("customers/$cA/forms", ['report_type' => 'regular', 'form_id' => 0]); del("reports/$RF");
$r = post("reports/$RS/as-form", [], 'admin'); ok('서명받은 문서를 고객 양식으로 등록', $r[0] === 200 && !empty($r[1]['id'] ?? $r[1]['form']['id'] ?? null), [$r[0], detail($r)]);
ok('서명받은 문서가 없는 보고서는 양식으로 못 만듦', post("reports/$R4/as-form", [], 'admin')[0] === 400);

section('사실만 기록 원칙 (2026-12-01, 2026-12-10 "확인 못 함")');
$r = post('customers', ['name' => '사실고객', 'ai_off' => true]); $cF = (int)$r[1]['id']; $eF1 = (int)$mkEq($cF, 'FACT1')[1]['id']; $eF2 = (int)$mkEq($cF, 'FACT2')[1]['id'];
upload("customers/$cF/logs", ['equipment_id' => $eF1], 'FACT1.txt', fx_log(['name' => 'FACT1', 'os' => ['9.13.1P10', '9.12.1P4'], 'serials' => ['952200002221', '952200002222'], 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = post('reports', ['customer_id' => $cF, 'report_type' => 'regular', 'equipment_ids' => [$eF1, $eF2]], 'eng1'); $RX = (int)$r[1]['id']; $d = get("reports/$RX", 'eng1')[1];
$E = array_column($d['equipments'], null, 'id'); $fj = json_encode($E[$eF1]['analysis']['findings'] ?? [], JSON_UNESCAPED_UNICODE);
ok('HA 두 노드의 OS 버전이 다르면 위험으로 알림(두 버전 모두 표시)', mb_strpos($fj, 'HA 노드 OS 버전 불일치') !== false && mb_strpos($fj, '9.13.1P10') !== false && mb_strpos($fj, '9.12.1P4') !== false && ($E[$eF1]['analysis']['status'] ?? '') === 'critical', mb_substr($fj, 0, 300));
$an = $E[$eF2]['analysis']; ok('로그가 없는 장비는 판정하지 않음: "확인 못 함", 점수 없음, 아홉 영역 모두 판정 안 함', mb_strpos($an['status_label'], '확인 못 함') !== false && $an['score'] === null && $an['health']['judged'] === false && !array_filter($an['health']['domains'], function ($x) { return $x['status'] !== 'na'; }), [$an['status_label'], $an['score']]);
$r = post("reports/$RX/ai-advice", [], 'eng1'); $d = get("reports/$RX", 'eng1')[1];
ok('"AI 사용 안 함" 고객은 외부 AI 로 보내지 않고 규칙 기반 조언', $r[0] === 200 && trim((string)$d['ai_advice']) !== '' && mb_strpos(json_encode([$r[1]['ai_source'] ?? '', $r[1]['ai_note'] ?? '', $d['ai_model'] ?? ''], JSON_UNESCAPED_UNICODE), 'claude') === false, [$r[0], detail($r)]);
put("reports/$RX/diagnosis", ['diagnosis' => $d['ai_advice'], 'reviewed' => true], 'eng1'); $r = post("reports/$RX/generate", [], 'eng1'); $f = array_column($r[1]['files'] ?? [], null, 'format');
$t = isset($f['pdf']) ? pdf_text(file_bytes($RX, $f['pdf']['id'])) : null;
if ($t !== null) { $q = squash($t); has('문서: 로그가 없는 장비의 값은 "확인 못 함"', $q, squash('확인 못 함')); has('문서: OS 버전 불일치가 적힘', $q, squash('HA 노드 OS 버전 불일치')); hasnt('문서: "미확인"·"판정 불가" 같은 다른 표기를 섞어 쓰지 않음', $q, squash('판정 불가')); }
$xt = isset($f['xlsx']) ? zip_text(file_bytes($RX, $f['xlsx']['id'])) : ''; has('엑셀에도 "확인 못 함"', $xt, '확인 못 함');
$pt = isset($f['pptx']) ? zip_text(file_bytes($RX, $f['pptx']['id'])) : ''; has('PPT에도 "확인 못 함"', $pt, '확인 못 함');

section('미해결 장애 및 작업 · 의견 (2026-12-10 "1개월이 지나도 해결되지 않은 문제들만 모아서", "의견을 달 수 있도록")');
$cO = (int)post('customers', ['name' => '미해결고객', 'address' => '서울'])[1]['id'];
$eO = (int)post("customers/$cO/equipment", ['name' => 'ODA', 'vendor' => 'NetApp', 'model' => 'FAS2720'])[1]['id'];
$od0 = get('incidents/overdue', 'eng1')[1]; $base = (int)$od0['total'];
$ago = function ($d) { return date('Y-m-d H:i', time() - $d * 86400); };
$w1 = post('worklog', ['customer_id' => $cO, 'equipment_id' => $eO, 'kind' => 'fault', 'body' => "40일 전 장애\n아직 못 고침", 'work_at' => $ago(40)], 'eng1')[1]; $O1 = (int)$w1['incident_id'];
$w2 = post('worklog', ['customer_id' => $cO, 'kind' => 'work', 'body' => '35일 전 작업 요청', 'work_at' => $ago(35)], 'eng2')[1]; $O2 = (int)$w2['incident_id'];
$w3 = post('worklog', ['customer_id' => $cO, 'kind' => 'remote', 'body' => '10일 전 원격 요청', 'work_at' => $ago(10)], 'eng1')[1]; $O3 = (int)$w3['incident_id'];
$w4 = post('worklog', ['customer_id' => $cO, 'kind' => 'etc', 'body' => '40일 전 기타 한 줄', 'work_at' => $ago(40)], 'eng1')[1];
$w5 = post('worklog', ['customer_id' => $cO, 'kind' => 'mail', 'body' => '45일 전 메일 문의', 'work_at' => $ago(45)], 'eng1')[1]; $O5 = (int)$w5['incident_id'];
post("incidents/$O5/close", ['cause' => 'x', 'action' => 'y'], 'eng1');
post('worklog', ['customer_id' => $cO, 'kind' => 'work', 'body' => '어제 고객과 일정 조율', 'work_at' => $ago(1), 'incident_id' => $O2], 'eng2');
$od = get('incidents/overdue', 'eng1'); $D = $od[1]; $rows = array_column($D['rows'], null, 'id');
ok('접수 1개월이 지난 진행 중 건만 모임: 40일 전 장애·35일 전 작업은 들어가고, 10일 전 건·완료한 건·기타 기록은 안 들어감', $od[0] === 200 && (int)$D['total'] === $base + 2 && isset($rows[$O1], $rows[$O2]) && !isset($rows[$O3]) && !isset($rows[$O5]) && empty($w4['incident_id']), [$D['total'], $base, array_keys($rows)]);
ok('오래된 순으로 나옴', array_search($O1, array_column($D['rows'], 'id')) < array_search($O2, array_column($D['rows'], 'id')));
ok('건마다 지난 날 수·담당·진행 기록 수·마지막 진행 기록이 나옴', (int)$rows[$O1]['days'] === 40 && $rows[$O1]['owner_name'] === '김엔지' && (int)$rows[$O1]['log_n'] === 1 && $rows[$O2]['last_log']['body'] === '어제 고객과 일정 조율' && (int)$rows[$O2]['log_n'] === 2 && $rows[$O2]['last_log']['created_name'] === '박엔지', [$rows[$O1]['days'], $rows[$O1]['owner_name'], $rows[$O2]['last_log']]);
ok('진행 없음: 진행 기록이 14일 넘게 없는 건만 표시(40일째 그대로인 건은 표시, 어제 적은 건은 아님)', $rows[$O1]['idle'] === true && (int)$rows[$O1]['idle_days'] === 40 && $rows[$O2]['idle'] === false && (int)$rows[$O2]['idle_days'] === 1 && (int)$D['idle_days'] === 14, [$rows[$O1]['idle_days'], $rows[$O2]['idle_days']]);
post("incidents/$O1/cases", ['case_no' => '2009555555', 'priority' => 'P2'], 'eng1');
$r1 = array_column(get('incidents/overdue', 'eng1')[1]['rows'], null, 'id')[$O1];
ok('벤더 케이스 상태가 함께 보이고, 케이스가 열린 자동 줄은 진행 기록 수에 안 들어감', count($r1['cases']) === 1 && $r1['cases'][0]['status_label'] === '열림' && (int)$r1['case_open'] === 1 && (int)$r1['log_n'] === 1 && count($r1['recent']) === 2, [$r1['log_n'], count($r1['recent'])]);
$f = get("incidents/overdue?kind=work&customer_id=$cO", 'eng1')[1]; ok('분류·고객으로 거르기', count($f['rows']) === 1 && (int)$f['rows'][0]['id'] === $O2 && (int)$f['total'] === $base + 2, array_column($f['rows'], 'id'));
$f = get("incidents/overdue?owner_id=$eng2", 'eng1')[1]; ok('담당으로 거르기', in_array($O2, array_column($f['rows'], 'id'), true) && !in_array($O1, array_column($f['rows'], 'id'), true));
$f = get("incidents/overdue?idle=1&customer_id=$cO", 'eng1')[1]; ok('진행 없는 건만 거르기', array_column($f['rows'], 'id') === [$O1], array_column($f['rows'], 'id'));
ok('조회자도 미해결 목록을 볼 수 있음', get('incidents/overdue', 'view1')[0] === 200);
$d1 = get("incidents/$O1", 'eng1')[1]; $d3 = get("incidents/$O3", 'eng1')[1];
ok('건 화면·목록에도 미해결 표시와 지난 날 수', $d1['overdue'] === true && (int)$d1['days'] === 40 && $d3['overdue'] === false && (int)$d3['days'] === 10, [$d1['overdue'], $d1['days'], $d3['overdue']]);
ok('대시보드에 미해결 건수', (int)get('dashboard', 'eng1')[1]['worklog']['incidents']['overdue_n'] === $base + 2);
// 의견
$n1 = post("incidents/$O1/notes", ['body' => '벤더에 에스컬레이션 요청하세요'], 'lead1'); $n2 = post("incidents/$O1/notes", ['body' => '다음 주 방문 때 교체 예정'], 'eng1');
ok('팀장·엔지니어가 건에 의견을 달고, 쓴 사람과 때가 남음', $n1[0] === 200 && $n2[0] === 200 && $n1[1]['body'] === '벤더에 에스컬레이션 요청하세요' && $n1[1]['created_name'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $n1[1]['created_at']) === 1, $n1);
eq('빈 의견은 못 닮', post("incidents/$O1/notes", ['body' => '  '], 'eng1')[0], 400);
eq('조회자는 의견을 못 닮', post("incidents/$O1/notes", ['body' => '안됨'], 'view1')[0], 403);
$r1 = array_column(get('incidents/overdue', 'eng1')[1]['rows'], null, 'id')[$O1];
ok('미해결 목록에서 최근 의견이 위부터 보임', (int)$r1['note_n'] === 2 && $r1['notes'][0]['body'] === '다음 주 방문 때 교체 예정' && $r1['notes'][1]['body'] === '벤더에 에스컬레이션 요청하세요', $r1['notes']);
$d1 = get("incidents/$O1", 'eng1')[1];
ok('건 화면에도 의견이 보이고, 의견은 진행 기록·통계의 기록 수에 안 들어감', count($d1['notes']) === 2 && count(array_filter($d1['logs'], function ($l) { return !$l['is_auto']; })) === 1 && (int)$r1['log_n'] === 1);
eq('남이 쓴 의견은 엔지니어가 못 지움', del('incident-notes/' . (int)$n1[1]['id'], [], 'eng1')[0], 403);
ok('쓴 사람은 자기 의견을 지움', del('incident-notes/' . (int)$n2[1]['id'], [], 'eng1')[0] === 200 && count(get("incidents/$O1", 'eng1')[1]['notes']) === 1);
ok('관리자는 남의 의견도 지움', del('incident-notes/' . (int)$n1[1]['id'])[0] === 200 && count(get("incidents/$O1", 'eng1')[1]['notes']) === 0);
post("incidents/$O2/notes", ['body' => '완료 전 고객 확인 필요'], 'lead1');
$x = call('GET', "incidents/overdue/export?customer_id=$cO", null, 'eng1')[1]; $xt = zip_text($x);
ok('미해결 목록 엑셀: 건·마지막 진행·의견이 들어감', mb_strpos($xt, '미해결 장애 및 작업') !== false && mb_strpos($xt, '40일 전 장애') !== false && mb_strpos($xt, '어제 고객과 일정 조율') !== false && mb_strpos($xt, '완료 전 고객 확인 필요') !== false, mb_substr($xt, 0, 300));
post("cases/" . (int)$r1['cases'][0]['id'] . "/close", ['cause' => '디스크', 'action' => '교체'], 'eng1'); $r = post("incidents/$O1/close", ['cause' => '디스크 불량', 'action' => '교체'], 'eng1');
$D = get('incidents/overdue', 'eng1')[1];
ok('완료 처리하면 미해결 목록에서 빠짐', $r[0] === 200 && (int)$D['total'] === $base + 1 && !in_array($O1, array_column($D['rows'], 'id'), true), [$r[0], $D['total']]);
ok('의견이 달린 건은 기록을 다 지워도 건이 남음', del('worklog/' . (int)$w2['id'], [], 'eng2')[0] === 200 && get("incidents/$O2", 'eng1')[0] === 200);
ok('건을 지우면 의견도 함께 지워짐', (function () use ($O3) { post("incidents/$O3/notes", ['body' => '지울 건의 의견'], 'eng1'); return del("incidents/$O3", [], 'eng1')[0] === 200 && get("incidents/$O3", 'eng1')[0] === 404; })());
ok('왼쪽 메뉴 [작업 일지]에 [미해결 장애 및 작업]이 지원 건 다음에 있음', preg_match('/지원 건 · 벤더 케이스.{0,300}미해결 장애 및 작업.{0,400}기록 조회/su', ui_src()) === 1);

section('의견 접어 두기 · 읽지 않은 의견 표시 (2026-12-10 "의견도 평상시에는 접어 있게 하고 읽지 않은 의견이 있음 표시")');
$wU = post('worklog', ['customer_id' => $cO, 'equipment_id' => $eO, 'kind' => 'fault', 'body' => '50일 전 장애 새 의견 시험', 'work_at' => $ago(50)], 'eng1')[1]; $OU = (int)$wU['incident_id'];
$odRow = function ($who) use ($cO, $OU) { return array_column(get("incidents/overdue?customer_id=$cO", $who)[1]['rows'], null, 'id')[$OU]; };
$lsRow = function ($who) use ($cO, $OU) { return array_column(get("incidents?status=open&customer_id=$cO", $who)[1]['rows'], null, 'id')[$OU]; };
$dashN = function ($who) { return (int)get('dashboard', $who)[1]['worklog']['incidents']['note_new_n']; };
$b1 = $dashN('eng1'); $b2 = $dashN('eng2'); $bl = $dashN('lead1');
$r = $odRow('eng1'); ok('의견이 없는 건은 의견 0개·새 의견 0', (int)$r['note_n'] === 0 && (int)$r['note_new'] === 0, [$r['note_n'], $r['note_new']]);
$u1 = post("incidents/$OU/notes", ['body' => '팀장 의견 하나'], 'lead1'); $u2 = post("incidents/$OU/notes", ['body' => '팀장 의견 둘'], 'lead1');
$r = $odRow('eng1'); ok('남이 단 의견은 읽기 전까지 새 의견으로 셈(미해결 목록)', (int)$r['note_n'] === 2 && (int)$r['note_new'] === 2 && $r['notes'][0]['is_new'] === true && $r['notes'][1]['is_new'] === true, $r['notes']);
$r = $odRow('lead1'); ok('내가 쓴 의견은 새 의견으로 치지 않음', (int)$r['note_n'] === 2 && (int)$r['note_new'] === 0 && $r['notes'][0]['is_new'] === false, [$r['note_new']]);
$d = get("incidents/$OU", 'eng1')[1]; $l = $lsRow('eng1');
ok('건 화면·지원 건 목록에도 의견 수와 새 의견 수', (int)$d['note_n'] === 2 && (int)$d['note_new'] === 2 && $d['notes'][0]['is_new'] === true && (int)$l['note_n'] === 2 && (int)$l['note_new'] === 2, [$d['note_new'], $l['note_new']]);
ok('대시보드에 내가 읽지 않은 의견 수(내가 쓴 사람이면 안 늘어남)', $dashN('eng1') === $b1 + 2 && $dashN('lead1') === $bl, [$dashN('eng1'), $b1, $dashN('lead1'), $bl]);
ok('건을 열어 보기만 해서는 읽음이 되지 않음(의견 칸은 접혀 있으므로)', (int)get("incidents/$OU", 'eng1')[1]['note_new'] === 2);
$s = post("incidents/$OU/notes/seen", [], 'eng1');
$r = $odRow('eng1'); $d = get("incidents/$OU", 'eng1')[1];
ok('의견 칸을 펼치면(읽음 표시) 새 의견이 0이 됨', $s[0] === 200 && (int)$s[1]['last_note_id'] === (int)$u2[1]['id'] && (int)$r['note_new'] === 0 && (int)$d['note_new'] === 0 && $d['notes'][0]['is_new'] === false && (int)$lsRow('eng1')['note_new'] === 0 && $dashN('eng1') === $b1, [$s, $r['note_new']]);
ok('읽음은 사람마다 따로: 다른 엔지니어에게는 그대로 새 의견', (int)$odRow('eng2')['note_new'] === 2 && $dashN('eng2') === $b2 + 2);
$u3 = post("incidents/$OU/notes", ['body' => '팀장 의견 셋'], 'lead1');
$d = get("incidents/$OU", 'eng1')[1];
ok('읽은 뒤에 달린 의견만 다시 새 의견', (int)$d['note_n'] === 3 && (int)$d['note_new'] === 1 && array_column($d['notes'], 'is_new', 'body') === ['팀장 의견 셋' => true, '팀장 의견 둘' => false, '팀장 의견 하나' => false], array_column($d['notes'], 'is_new', 'body'));
$u4 = post("incidents/$OU/notes", ['body' => '엔지니어 답'], 'eng1');
ok('의견을 달면 단 사람은 그때까지의 의견을 읽은 것으로 침', $u4[0] === 200 && (int)get("incidents/$OU", 'eng1')[1]['note_new'] === 0 && count(array_filter($u4[1]['notes'], function ($n) { return $n['is_new']; })) === 0);
ok('상대에게는 내 답이 새 의견으로 보임', (int)$odRow('lead1')['note_new'] === 1 && $dashN('lead1') === $bl + 1);
$rv = $odRow('view1'); $sv = post("incidents/$OU/notes/seen", [], 'view1');
ok('조회자도 새 의견 표시를 보고 읽음 표시를 남길 수 있음(의견은 못 닮)', (int)$rv['note_new'] === 4 && $sv[0] === 200 && (int)$odRow('view1')['note_new'] === 0 && post("incidents/$OU/notes", ['body' => '안됨'], 'view1')[0] === 403, [$rv['note_new'], $sv[0]]);
$fa = get("incidents?status=all&unread=1", 'eng2')[1]; $fb = get("incidents?status=all&unread=1", 'eng1')[1];
ok('지원 건 목록: 읽지 않은 의견이 있는 건만 거르기', in_array($OU, array_column($fa['rows'], 'id'), true) && !in_array($OU, array_column($fb['rows'], 'id'), true) && count(array_filter($fa['rows'], function ($x) { return (int)$x['note_new'] === 0; })) === 0 && (int)$fa['note_new_n'] === $dashN('eng2'), [array_column($fa['rows'], 'id'), array_column($fb['rows'], 'id')]);
$fa = get("incidents/overdue?unread=1&customer_id=$cO", 'eng2')[1]; $fb = get("incidents/overdue?unread=1&customer_id=$cO", 'view1')[1];
ok('미해결 목록: 읽지 않은 의견이 있는 건만 거르기', in_array($OU, array_column($fa['rows'], 'id'), true) && !in_array($OU, array_column($fb['rows'], 'id'), true) && (int)$fa['note_new_n'] >= 4, [array_column($fa['rows'], 'id'), array_column($fb['rows'], 'id')]);
ok('새 의견을 쓴 사람이 지우면 상대의 새 의견 수도 줄어듦', del('incident-notes/' . (int)$u4[1]['id'], [], 'eng1')[0] === 200 && (int)$odRow('lead1')['note_new'] === 0 && $dashN('lead1') === $bl);
eq('없는 건에는 읽음 표시를 못 남김', post('incidents/99999999/notes/seen', [], 'eng1')[0], 404);
ok('건을 지우면 그 건의 새 의견도 대시보드에서 빠짐', del("incidents/$OU", [], 'eng1')[0] === 200 && $dashN('eng2') === $b2 && get("incidents/$OU", 'eng1')[0] === 404, [$dashN('eng2'), $b2]);
$us = ui_src();
ok('화면: 의견 칸은 접어 두고 머리에 "의견 N개 · 새 의견 M", 펼치면 읽음 표시를 남김', strpos($us, 'function incNotesFold') !== false && strpos($us, '의견 ${n}개') !== false && strpos($us, '새 의견 ${nNew}') !== false && strpos($us, '/notes/seen') !== false);

section('작업 일지 ↔ 점검·보고서 잇기 1단계 (2026-12-10 "작업일지와 점검.보고서를 물 흐르듯 연계", "정기정검,특별점검을 별도 분류로")');
$r = post('customers', ['name' => '연계고객']); $cL = (int)$r[1]['id']; $eL1 = (int)$mkEq($cL, 'LINK1')[1]['id']; $eL2 = (int)$mkEq($cL, 'LINK2')[1]['id']; $eL3 = (int)$mkEq($cL, 'LINK3')[1]['id'];
post("customers/$cL/assign", ['kind' => 'main', 'user_id' => $eng1]);
post("equipment/$eL3/maint", ['off' => true, 'reason' => '계약 변경']);
upload("customers/$cL/logs", ['equipment_id' => $eL1], 'LINK1.txt', fx_log(['name' => 'LINK1', 'serials' => ['952200003331', '952200003332'], 'date' => 'Tue Dec  1 10:00:00 2026']));
$incOf = function ($rid) use ($pdo) { return (int)$pdo->query("SELECT incident_id FROM mrs_report WHERE id=" . (int)$rid)->fetchColumn(); };
$NOW = ['work_at' => date('Y-m-d H:i')];
$incRow = function ($iid) use ($pdo) { return $pdo->query("SELECT * FROM mrs_incident WHERE id=" . (int)$iid)->fetch(PDO::FETCH_ASSOC); };
// ── 정기점검: [점검 시작] → 지원 건이 함께 생김 → 최종 확정하면 자동 완료
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'regular', 'equipment_ids' => [$eL1, $eL2]], 'eng1'); $RL = (int)$r[1]['id']; $IL = $incOf($RL); $il = $incRow($IL);
ok('[점검 시작]으로 정기점검을 만들면 정기점검 지원 건이 진행 중으로 함께 생김', $RL && $IL && $il['kind'] === 'regular' && $il['status'] === 'open' && (int)$il['customer_id'] === $cL && (int)$il['owner_id'] === $eng1, $il);
$d = get("reports/$RL", 'eng1')[1];
ok('점검 건 화면에 연결된 지원 건이 보임', ($d['incident']['id'] ?? 0) === $IL && $d['incident']['kind_label'] === '정기점검' && $d['incident']['status'] === 'open' && $d['incident']['log_n'] === 1, $d['incident'] ?? null);
$di = get("incidents/$IL", 'eng1')[1];
ok('지원 건 화면에 그 점검 건이 문서로 보임 (번호·종류·상태)', count($di['docs']) === 1 && $di['docs'][0]['id'] === $RL && $di['docs'][0]['report_no'] === $d['report_no'] && $di['docs'][0]['type_label'] === '정기점검 보고서' && $di['docs'][0]['locked'] === false && $di['is_inspect'] === true, $di['docs']);
ok('점검을 시작한 사실이 작업 일지 기록 한 줄로 남음 (정기점검, 사람 기록)', count($di['logs']) === 1 && $di['logs'][0]['kind'] === 'regular' && $di['logs'][0]['is_auto'] === false && mb_strpos($di['logs'][0]['body'], $d['report_no']) !== false && mb_strpos($di['logs'][0]['body'], 'LINK1, LINK2') !== false, $di['logs']);
ok('기록 조회·통계에 정기점검으로 잡힘', get("worklog?customer_id=$cL&kind=regular", 'eng1')[1]['total'] === 1 && get('worklog/stats?from=' . date('Y') . "-01-01&customer_id=$cL", 'eng1')[1]['by_kind']['regular'] === 1);
$r = post('worklog', $NOW + ['customer_id' => $cL, 'kind' => 'regular', 'body' => '건 없이 정기점검'], 'eng1');
ok('[기록 추가]에서 정기점검·특별점검을 건 없이 바로 만들 수는 없음 ([점검 시작]으로 안내)', $r[0] >= 400 && mb_strpos(detail($r), '점검 시작') !== false && post('worklog', $NOW + ['customer_id' => $cL, 'kind' => 'special', 'body' => 'x'], 'eng1')[0] >= 400, [$r[0], detail($r)]);
$r = post('worklog', $NOW + ['customer_id' => $cL, 'equipment_id' => $eL1, 'kind' => 'regular', 'body' => '현장 점검: 팬 소음 확인', 'incident_id' => $IL], 'eng1'); $WL1 = (int)$r[1]['id'];
ok('시작한 점검의 지원 건에는 정기점검 기록을 이어 적을 수 있음', $r[0] === 200 && $r[1]['incident_id'] === $IL && $r[1]['kind'] === 'regular', [$r[0], detail($r)]);
ok('점검 중 다른 분류(부품교체)의 일도 그 건에 이어 적을 수 있음', post('worklog', $NOW + ['customer_id' => $cL, 'equipment_id' => $eL1, 'kind' => 'part', 'body' => '팬 교체', 'incident_id' => $IL], 'eng1')[0] === 200);
$r = post('worklog', $NOW + ['customer_id' => $cL, 'kind' => 'fault', 'body' => "LINK2 디스크 장애\n고객 전화", 'equipment_id' => $eL2], 'eng1'); $IFL = (int)$r[1]['incident_id'];
ok('정기점검 분류는 점검으로 시작한 건에만: 장애 건에는 못 적음', post('worklog', $NOW + ['customer_id' => $cL, 'kind' => 'regular', 'body' => 'x', 'incident_id' => $IFL], 'eng1')[0] >= 400);
ok('지원 건 분류는 점검 ↔ 그 밖 사이에서 못 바꿈 (정기 ↔ 특별은 됨)', put("incidents/$IL", ['title' => 't', 'kind' => 'fault'], 'eng1')[0] >= 400 && put("incidents/$IFL", ['title' => 'LINK2 디스크 장애', 'kind' => 'regular'], 'eng1')[0] >= 400 && put("incidents/$IL", ['title' => $il['title'], 'kind' => 'special'], 'eng1')[0] === 200 && put("incidents/$IL", ['title' => $il['title'], 'kind' => 'regular'], 'eng1')[0] === 200);
$r = post("incidents/$IL/close", ['cause' => '', 'action' => ''], 'eng1');
ok('보고서 최종 확정 전에는 점검 건을 손으로 완료하지 못함 (보고서 없이 마감 불가)', $r[0] === 409 && mb_strpos(detail($r), '최종 확정') !== false, [$r[0], detail($r)]);
$r = del("incidents/$IL", [], 'eng1');
ok('문서가 붙은 지원 건은 지우지 못함', $r[0] === 409 && mb_strpos(detail($r), '문서') !== false && $incRow($IL) !== false, [$r[0], detail($r)]);
$od = get('incidents/overdue', 'eng1')[1]; $pdo->exec("UPDATE mrs_incident SET opened_at='" . date('Y-m-d H:i:s', time() - 86400 * 45) . "' WHERE id IN ($IL, $IFL)");
$od2 = get('incidents/overdue', 'eng1')[1]; $ids2 = array_column($od2['rows'], 'id');
ok('미해결 장애 및 작업에는 점검 분류 건이 들어가지 않음 (장애 건은 들어감)', in_array($IFL, $ids2, true) && !in_array($IL, $ids2, true) && $od2['total'] === $od['total'] + 1 && !isset($od2['kinds']['regular']) && !isset($od2['by_kind']['special']) && get("incidents/$IL", 'eng1')[1]['overdue'] === false, [$ids2, array_keys($od2['kinds'])]);
$pdo->exec("UPDATE mrs_incident SET opened_at='" . date('Y-m-d H:i:s', time() - 3600) . "' WHERE id IN ($IL, $IFL)");
$edit = function ($rid, $ch, $as = 'eng1') { $x = get("reports/$rid", $as)[1]; return put("reports/$rid", $ch + ['customer_id' => $x['customer_id'], 'report_type' => $x['report_type'], 'work_subtype' => $x['work_subtype'] ?? '', 'title' => $x['title'], 'inspection_date' => $x['inspection_date'], 'inspection_auto' => false, 'equipment_ids' => $x['equipment_ids'], 'log_ids' => $x['log_ids'], 'service_codes' => $x['service_codes'], 'engineer_id' => $x['engineer_id']], $as); };
$r = $edit($RL, ['engineer_id' => $eng2]); $o1 = (int)$incRow($IL)['owner_id']; $edit($RL, ['engineer_id' => $eng1]);
ok('[정보 수정]으로 보고서 담당 엔지니어를 바꾸면 점검 건의 담당도 따라 바뀜', $r[0] === 200 && $o1 === $eng2 && (int)$incRow($IL)['owner_id'] === $eng1, [$r[0], detail($r), $o1]);
$r = $edit($RL, ['report_type' => 'special']); $k1 = $incRow($IL)['kind']; $edit($RL, ['report_type' => 'regular']);
ok('[정보 수정]으로 정기 ↔ 특별을 바꾸면 점검 건의 분류도 따라 바뀜', $r[0] === 200 && $k1 === 'special' && $incRow($IL)['kind'] === 'regular', [$r[0], detail($r), $k1]);
$r = $edit($RL, ['equipment_ids' => [$eL2]]); $q1 = (int)$incRow($IL)['equipment_id']; $edit($RL, ['equipment_ids' => [$eL1, $eL2]]);
ok('[정보 수정]으로 장비를 바꾸면 점검 건의 장비도 문서의 장비로 맞춰짐', $r[0] === 200 && $q1 === $eL2 && in_array((int)$incRow($IL)['equipment_id'], [$eL1, $eL2], true), [$r[0], detail($r), $q1]);
$t0 = $incRow($IL)['title']; $r = $edit($RL, ['title' => '연계고객 12월 정기점검']); $t1 = $incRow($IL)['title']; put("incidents/$IL", ['title' => '손으로 고친 제목', 'kind' => 'regular'], 'eng1'); $edit($RL, ['title' => '또 바꾼 문서 제목']);
ok('문서 제목을 바꾸면 건 제목도 따라가되, 엔지니어가 건 제목을 따로 고쳤으면 그대로 둠', $t1 === '연계고객 12월 정기점검' && $incRow($IL)['title'] === '손으로 고친 제목', [$t0, $t1, $incRow($IL)['title']]);
$mkDocs($RL, [$eL1, $eL2]);
$bLogs = count(get("incidents/$IL", 'eng1')[1]['logs']);
$r = put("reports/$RL/finalize", ['visual_inspection' => $visAll([$eL1, $eL2]), 'final_comment' => '연계 시험 최종 의견'], 'eng1');
$il = $incRow($IL); $di = get("incidents/$IL", 'eng1')[1];
ok('보고서를 최종 확정하면 점검 지원 건이 자동으로 완료됨', $r[0] === 200 && $il['status'] === 'done' && $il['closed_at'] !== null && mb_strpos((string)$il['action'], '최종 확정') !== false, [$r[0], detail($r), $il['status']]);
ok('자동 완료는 시스템 줄로 남고(통계 건수에 안 들어감) 문서는 최종본으로 보임', count($di['logs']) === $bLogs + 1 && $di['logs'][0]['is_auto'] === true && $di['docs'][0]['locked'] === true && get("worklog?customer_id=$cL&kind=regular", 'eng1')[1]['total'] === 2, [count($di['logs']), $bLogs]);
ok('최종 확정한 문서는 건에 붙이거나 떼는 것도 못 함 (잠금)', put("reports/$RL/incident", ['incident_id' => $IFL], 'eng1')[0] >= 400 && put("reports/$RL/incident", ['incident_id' => null], 'eng1')[0] >= 400 && $incOf($RL) === $IL);
$hs = $pdo->query("SELECT COUNT(*) FROM mrs_inspect_history WHERE report_id=$RL")->fetchColumn();
ok('점검 이력 대장에는 전과 같이 한 줄만 쌓임 (지원 건 때문에 겹쳐 쌓이지 않음)', (int)$hs === 1, $hs);
// ── 장애 건 → 작업계획서 → (완료는 엔지니어가)
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'workplan', 'work_subtype' => 'disk', 'equipment_ids' => [$eL2], 'inspection_date' => date('Y-m-d'), 'incident_id' => $IFL], 'eng1'); $RWL = (int)$r[1]['id'];
$di = get("incidents/$IFL", 'eng1')[1];
ok('지원 건 화면에서 만든 작업계획서는 그 건에 붙음 (새 건이 생기지 않음)', $r[0] === 200 && $incOf($RWL) === $IFL && count($di['docs']) === 1 && $di['docs'][0]['type_label'] === '디스크 교체 작업계획서' && $r[1]['incident']['id'] === $IFL, [$r[0], detail($r), $di['docs']]);
ok('문서를 만든 사실은 건에 시스템 줄로 남음', $di['logs'][0]['is_auto'] === true && mb_strpos($di['logs'][0]['body'], '문서를 만들었습니다') !== false && mb_strpos($di['logs'][0]['body'], 'LINK2') !== false, $di['logs'][0]);
ok('건에서 문서를 만들 때 장애지원은 장애 처리, 부품교체는 디스크 교체가 기본 작업 종류', $di['doc_subtype'] === 'incident' && $di['can_doc'] === true && get("incidents/$IFL", 'view1')[1]['can_doc'] === false);
$nInc = (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE customer_id=$cL")->fetchColumn();
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'workplan', 'work_subtype' => 'os_upgrade', 'equipment_ids' => [$eL1], 'inspection_date' => date('Y-m-d')], 'eng1'); $RW0 = (int)$r[1]['id'];
ok('건 없이 만든 작업계획서는 지금처럼 건 없이 남음', $r[0] === 200 && $incOf($RW0) === 0 && $r[1]['incident'] === null && (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE customer_id=$cL")->fetchColumn() === $nInc);
ok('다른 고객의 지원 건에는 문서를 붙여 만들 수 없음', post('reports', ['customer_id' => $cA, 'report_type' => 'workplan', 'work_subtype' => 'disk', 'equipment_ids' => [$e1], 'inspection_date' => date('Y-m-d'), 'incident_id' => $IFL], 'eng1')[0] >= 400);
$pk = get("customers/$cL/incidents-pick", 'eng1')[1];
ok('붙일 수 있는 지원 건 목록: 그 고객의 건만, 점검 분류 건은 빠짐', in_array($IFL, array_column($pk, 'id'), true) && !in_array($IL, array_column($pk, 'id'), true) && count(array_filter($pk, function ($x) use ($cL) { return (int)$x['customer_id'] !== $cL; })) === 0, array_column($pk, 'id'));
$r = put("reports/$RW0/incident", ['incident_id' => $IFL], 'eng1');
ok('이미 만든 문서를 지원 건에 붙임 (문서 내용은 그대로)', $r[0] === 200 && $r[1]['incident']['id'] === $IFL && $r[1]['title'] === get("reports/$RW0", 'eng1')[1]['title'] && count(get("incidents/$IFL", 'eng1')[1]['docs']) === 2, [$r[0], detail($r)]);
ok('조회자는 문서를 붙이거나 떼지 못함', put("reports/$RW0/incident", ['incident_id' => null], 'view1')[0] === 403);
ok('점검 분류 건에는 다른 문서를 붙이지 못하고, 점검 건의 연결은 떼지 못함', put("reports/$RW0/incident", ['incident_id' => $IL], 'eng1')[0] >= 400);
$r = put("reports/$RW0/incident", ['incident_id' => null], 'eng1');
ok('문서를 건에서 뗌 (둘 다 남고 연결만 풀림)', $r[0] === 200 && $r[1]['incident'] === null && get("reports/$RW0", 'eng1')[0] === 200 && count(get("incidents/$IFL", 'eng1')[1]['docs']) === 1);
$mkDocs($RWL, [$eL2]); $r = put("reports/$RWL/finalize", ['visual_inspection' => [], 'final_comment' => ''], 'eng1');
ok('작업계획서를 최종 확정해도 장애 건은 자동으로 닫히지 않음 (작업은 아직 안 했으므로)', $incRow($IFL)['status'] === 'open', [$r[0], detail($r)]);
// 건의 기록을 다 지워도 문서가 붙은 건은 남음
foreach (get("incidents/$IFL", 'eng1')[1]['logs'] as $l) if (!$l['is_auto']) del('worklog/' . $l['id'], [], 'eng1');
ok('문서가 붙은 건은 사람이 적은 기록을 다 지워도 남음', $incRow($IFL) !== false && $incOf($RWL) === $IFL);
ok('작업 일지 기록은 문서(보고서) 내용에 자동으로 들어가지 않음', mb_strpos(json_encode(get("reports/$RWL", 'eng1')[1], JSON_UNESCAPED_UNICODE), '고객 전화') === false && mb_strpos(json_encode(get("reports/$RL", 'eng1')[1], JSON_UNESCAPED_UNICODE), '팬 소음 확인') === false);
// ── 장애 건에서 특별점검 보고서: 그 건에 붙고 새 점검 건이 생기지 않음, 확정해도 장애 건은 그대로
$r = post('worklog', $NOW + ['customer_id' => $cL, 'kind' => 'fault', 'body' => 'LINK1 이상 징후', 'equipment_id' => $eL1], 'eng1'); $IF2 = (int)$r[1]['incident_id'];
$nInc = (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE customer_id=$cL")->fetchColumn();
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'special', 'equipment_ids' => [$eL1], 'incident_id' => $IF2], 'eng1'); $RS = (int)$r[1]['id'];
ok('장애 건에서 만든 특별점검 보고서는 그 장애 건에 붙음 (특별점검 건이 따로 생기지 않음)', $incOf($RS) === $IF2 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE customer_id=$cL")->fetchColumn() === $nInc);
// ── 특별점검을 [점검 시작]에서 바로: 특별점검 건, 지우면 정리
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'special', 'equipment_ids' => [$eL2]], 'eng1'); $RS2 = (int)$r[1]['id']; $IS2 = $incOf($RS2);
ok('[점검 시작]으로 만든 특별점검은 특별점검 지원 건', $incRow($IS2)['kind'] === 'special' && (int)$incRow($IS2)['equipment_id'] === $eL2);
ok('유지보수 중단 장비는 건에서 넘겨도 문서에 넣지 못함 (기존 규칙 그대로)', post('reports', ['customer_id' => $cL, 'report_type' => 'workplan', 'work_subtype' => 'disk', 'equipment_ids' => [$eL3], 'inspection_date' => date('Y-m-d'), 'incident_id' => $IF2], 'eng1')[0] >= 400 && count(get("incidents/$IF2", 'eng1')[1]['docs']) === 1);
ok('점검 건을 지우면, 따로 적은 것이 없는 점검 지원 건도 함께 지워짐 (주인 없는 진행 중 건이 남지 않음)', del("reports/$RS2")[0] === 200 && $incRow($IS2) === false && (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog WHERE incident_id=$IS2")->fetchColumn() === 0);
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'special', 'equipment_ids' => [$eL2]], 'eng1'); $RS3 = (int)$r[1]['id']; $IS3 = $incOf($RS3);
post('worklog', $NOW + ['customer_id' => $cL, 'kind' => 'special', 'body' => '특별점검 중 적은 기록', 'incident_id' => $IS3], 'eng1');
ok('적어 둔 기록이 있으면 점검 건을 지워도 기록은 남고 건만 닫힘', del("reports/$RS3")[0] === 200 && $incRow($IS3)['status'] === 'done' && get("worklog?customer_id=$cL&kind=special", 'eng1')[1]['total'] >= 2 && get("incidents/$IS3", 'eng1')[1]['docs'] === []);
ok('장애 건에 붙은 문서를 지우면 건은 그대로 남고 지웠다는 줄만 남음', del("reports/$RS")[0] === 200 && $incRow($IF2)['status'] === 'open' && mb_strpos(get("incidents/$IF2", 'eng1')[1]['logs'][0]['body'], '문서를 지웠습니다') !== false);
// ── 열린 벤더 케이스가 있으면 자동 완료하지 않음
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'regular', 'equipment_ids' => [$eL1]], 'eng1'); $RK = (int)$r[1]['id']; $IK = $incOf($RK);
$k = post("incidents/$IK/cases", ['case_no' => '2009990001', 'opened_at' => date('Y-m-d')], 'eng1');
$mkDocs($RK, [$eL1]); $r = put("reports/$RK/finalize", ['visual_inspection' => $visAll([$eL1]), 'final_comment' => '케이스 열린 채 확정'], 'eng1');
ok('열린 벤더 케이스가 있으면 최종 확정해도 점검 지원 건을 자동 완료하지 않음 (보고서는 확정됨)', $r[0] === 200 && $r[1]['status'] === 'completed' && $incRow($IK)['status'] === 'open', [$r[0], detail($r)]);
// ── 인수인계: 진행 중 점검 문서의 담당이 넘어가면 점검 건 담당도 넘어감
$r = $mk('eng4', '최연계', 'engineer'); $eng4 = (int)$r[1]['id']; login('eng4');
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'regular', 'equipment_ids' => [$eL2]], 'eng4'); $RH2 = (int)$r[1]['id']; $IH2 = $incOf($RH2);
$r = del("users/$eng4", ['to_user_id' => $eng2]);
ok('사용자를 지우며 인수인계하면 진행 중 점검 문서와 그 점검 지원 건의 담당이 함께 넘어감', $r[0] === 200 && (int)$pdo->query("SELECT engineer_id FROM mrs_report WHERE id=$RH2")->fetchColumn() === $eng2 && (int)$incRow($IH2)['owner_id'] === $eng2, [$r[0], detail($r), $incRow($IH2)['owner_id']]);
$us = ui_src();
ok('화면: 기록 추가의 점검 분류는 [점검 시작]으로 넘기고 고른 고객·장비를 들고 감', strpos($us, 'data-kindi=') !== false && strpos($us, 'id="wl-goinsp"') !== false && strpos($us, 'S.wzPre = { customer_id: +F.customer_id, type: F.kind') !== false);
ok('화면: 점검 시작이 넘어온 고객·장비·종류·지원 건을 받고, 만든 문서를 건에 붙임', strpos($us, 'const pre = S.wzPre; S.wzPre = null;') !== false && strpos($us, 'incident_id: W.incident ? W.incident.id : null') !== false && strpos($us, 'id="wz-incx"') !== false);
ok('화면: 지원 건의 [문서] 칸과 [작업계획서 만들기]·[특별점검 보고서 만들기], 보고서 화면의 연결된 지원 건', strpos($us, 'id="in-docs"') !== false && strpos($us, 'data-mkdoc="workplan"') !== false && strpos($us, 'data-mkdoc="special"') !== false && strpos($us, 'id="rep-inc"') !== false && strpos($us, 'id="rep-inc-logs"') !== false && strpos($us, 'id="rep-inc-pick"') !== false);
ok('화면: 인터넷이 안 될 때는 점검 분류를 고를 수 없음 (오프라인 임시 저장 대상 아님)', strpos($us, '!OFFL && (inInsp ||') !== false);

section('장비 여러 대 고르기 2단계 (2026-12-10 "작업일지에도 장비 선택시 여러대를 선택가능하게")');
$r = post('customers', ['name' => '여러대고객']); $cM = (int)$r[1]['id']; $m1 = (int)$mkEq($cM, 'MULTI1')[1]['id']; $m2 = (int)$mkEq($cM, 'MULTI2')[1]['id']; $m3 = (int)$mkEq($cM, 'MULTI3')[1]['id']; $m4 = (int)$mkEq($cM, 'MULTI4')[1]['id'];
post("customers/$cM/assign", ['kind' => 'main', 'user_id' => $eng1]); post("equipment/$m4/maint", ['off' => true, 'reason' => '계약 변경']);
$r = post('worklog', $NOW + ['customer_id' => $cM, 'kind' => 'fault', 'body' => "MULTI1·2 동시 장애\n전원 이상", 'equipment_ids' => [$m2, $m1]], 'eng1'); $WM = (int)$r[1]['id']; $IM = (int)$r[1]['incident_id'];
ok('기록 하나에 장비를 여러 대 고름 (고른 순서대로, 대표 장비는 첫 장비)', $r[0] === 200 && $r[1]['equipment_ids'] === [$m2, $m1] && $r[1]['equipment_id'] === $m2 && $r[1]['equipment_names'] === 'MULTI2, MULTI1' && count($r[1]['equipments']) === 2, [$r[0], detail($r), $r[1]['equipment_ids'] ?? null]);
$di = get("incidents/$IM", 'eng1')[1];
ok('그 기록으로 생긴 지원 건도 같은 장비 여러 대를 가짐', $di['equipment_ids'] === [$m2, $m1] && $di['equipment_names'] === 'MULTI2, MULTI1' && $di['logs'][0]['equipment_ids'] === [$m2, $m1], $di['equipment_ids']);
ok('다른 고객의 장비가 하나라도 섞이면 저장하지 않음', post('worklog', $NOW + ['customer_id' => $cM, 'kind' => 'etc', 'body' => 'x', 'equipment_ids' => [$m1, $e1]], 'eng1')[0] >= 400);
$r = post('worklog', $NOW + ['customer_id' => $cM, 'kind' => 'etc', 'body' => '예전 방식 한 대', 'equipment_id' => $m3], 'eng1'); $WS = (int)$r[1]['id'];
ok('예전처럼 장비 한 대만 보내도 그대로 됨 (오프라인에 남아 있던 기록)', $r[0] === 200 && $r[1]['equipment_ids'] === [$m3] && $r[1]['equipment_id'] === $m3);
$r = post('worklog', $NOW + ['customer_id' => $cM, 'kind' => 'etc', 'body' => '장비 없음', 'equipment_ids' => []], 'eng1');
ok('장비를 고르지 않아도 됨', $r[0] === 200 && $r[1]['equipment_ids'] === [] && $r[1]['equipment_id'] === null);
ok('장비로 기록 찾기: 여러 대 가운데 둘째로 고른 장비로도 찾음', in_array($WM, array_column(get("worklog?customer_id=$cM&equipment_id=$m1", 'eng1')[1]['rows'], 'id'), true) && in_array($WM, array_column(get("worklog?customer_id=$cM&equipment_id=$m2", 'eng1')[1]['rows'], 'id'), true) && !in_array($WM, array_column(get("worklog?customer_id=$cM&equipment_id=$m3", 'eng1')[1]['rows'], 'id'), true));
ok('장비로 지원 건 찾기: 둘째 장비로도 찾음', in_array($IM, array_column(get("incidents?status=all&equipment_id=$m1", 'eng1')[1]['rows'], 'id'), true) && !in_array($IM, array_column(get("incidents?status=all&equipment_id=$m3", 'eng1')[1]['rows'], 'id'), true));
$r = post('worklog', $NOW + ['customer_id' => $cM, 'kind' => 'part', 'body' => 'MULTI3 디스크도 교체', 'equipment_ids' => [$m3], 'incident_id' => $IM], 'eng1');
ok('건에 없던 장비를 골라 덧붙이면 건의 장비에 더해짐 (있던 장비는 그대로)', $r[0] === 200 && get("incidents/$IM", 'eng1')[1]['equipment_ids'] === [$m2, $m1, $m3]);
$r = post('worklog', $NOW + ['customer_id' => $cM, 'kind' => 'fault', 'body' => 'MULTI1 만 재부팅', 'equipment_ids' => [$m1], 'incident_id' => $IM], 'eng1'); $WO = (int)$r[1]['id'];
ok('건의 장비 가운데 한 대만 골라 덧붙일 수 있고 건의 장비는 줄지 않음', $r[1]['equipment_ids'] === [$m1] && get("incidents/$IM", 'eng1')[1]['equipment_ids'] === [$m2, $m1, $m3]);
$r = put("worklog/$WM", $NOW + ['customer_id' => $cM, 'kind' => 'fault', 'body' => "MULTI1·2 동시 장애\n전원 이상", 'equipment_ids' => [$m1, $m2, $m3], 'incident_id' => $IM], 'eng1');
ok('기록을 고쳐 장비를 더하고 순서를 바꿈', $r[0] === 200 && $r[1]['equipment_ids'] === [$m1, $m2, $m3] && $r[1]['equipment_id'] === $m1);
$r = put("worklog/$WM", $NOW + ['customer_id' => $cM, 'kind' => 'fault', 'body' => '내용만 고침', 'equipment_id' => $m1, 'incident_id' => $IM], 'eng1');
ok('예전 화면이 대표 장비 한 대만 보내 고쳐도 고른 여러 대는 그대로', $r[0] === 200 && $r[1]['equipment_ids'] === [$m1, $m2, $m3] && $r[1]['body'] === '내용만 고침');
$st = get('worklog/stats?from=' . date('Y') . "-01-01&customer_id=$cM", 'eng1')[1]; $se = array_column($st['equipment'], null, 'id');
ok('통계 장비별 기록 수: 그 장비가 들어간 기록마다 한 번씩 (합은 전체 기록 수보다 클 수 있음)', ($se[$m1]['total'] ?? 0) === 2 && ($se[$m2]['total'] ?? 0) === 1 && ($se[$m3]['total'] ?? 0) === 3 && $se[$m1]['fault'] === 2 && $se[$m3]['part'] === 1 && $st['total'] === 5 && array_sum(array_column($st['equipment'], 'total')) === 6, [array_column($st['equipment'], 'total', 'name'), $st['total']]);
$sf = array_column($st['equip_faults'], null, 'id');
ok('통계 장비별 장애 현황: 여러 대를 고른 장애 건은 장비마다 한 건', ($sf[$m1]['n'] ?? 0) === 1 && ($sf[$m2]['n'] ?? 0) === 1 && ($sf[$m3]['n'] ?? 0) === 1 && $st['incidents']['opened'] === 1, array_column($st['equip_faults'], 'n', 'name'));
$r = put("incidents/$IM/equipment", ['equipment_ids' => [$m1, $m2]], 'eng1');
ok('건의 장비 고치기: 건의 장비만 바뀌고 이미 적은 기록의 장비는 그대로', $r[0] === 200 && $r[1]['equipment_ids'] === [$m1, $m2] && get("worklog/$WM", 'eng1')[1]['equipment_ids'] === [$m1, $m2, $m3], [$r[0], detail($r)]);
ok('건의 장비 고치기는 작업 일지 권한, 다른 고객 장비는 안 됨', put("incidents/$IM/equipment", ['equipment_ids' => [$m1]], 'view1')[0] === 403 && put("incidents/$IM/equipment", ['equipment_ids' => [$e1]], 'eng1')[0] >= 400 && get("incidents/$IM", 'eng1')[1]['equipment_ids'] === [$m1, $m2]);
$k1 = post("incidents/$IM/cases", ['case_no' => '2009990101', 'opened_at' => date('Y-m-d'), 'equipment_id' => $m2], 'eng1'); $k2 = post("incidents/$IM/cases", ['case_no' => '2009990102', 'opened_at' => date('Y-m-d')], 'eng1');
ok('벤더 케이스가 어느 장비의 것인지 고름 (건의 장비 중에서만, 안 고르면 대표 장비)', $k1[0] === 200 && $k1[1]['equipment_id'] === $m2 && $k2[1]['equipment_id'] === null && post("incidents/$IM/cases", ['case_no' => '2009990103', 'opened_at' => date('Y-m-d'), 'equipment_id' => $m3], 'eng1')[0] >= 400, [$k1[0], detail($k1)]);
$xm = squash(zip_text(call('GET', 'worklog/report?from=' . date('Y') . "-01-01&customer_id=$cM", null, 'eng1')[1]));
ok('기간 보고 엑셀: 기록의 장비 칸에 고른 장비 모두, 케이스에는 그 케이스의 장비', mb_strpos($xm, 'MULTI1, MULTI2, MULTI3') !== false && mb_strpos($xm, '2009990101') !== false, mb_substr($xm, 0, 300));
$sd = array_column(get('dashboard', 'eng1')[1]['worklog']['incidents']['open'], null, 'id');
ok('대시보드의 진행 중 지원 건에도 장비 여러 대가 보임', ($sd[$IM]['equipment_names'] ?? '') === 'MULTI1, MULTI2', $sd[$IM]['equipment_names'] ?? null);
$r = post('reports', ['customer_id' => $cM, 'report_type' => 'workplan', 'work_subtype' => 'incident', 'equipment_ids' => [$m1, $m2, $m3], 'inspection_date' => date('Y-m-d'), 'incident_id' => $IM], 'eng1'); $RM = (int)$r[1]['id'];
ok('건에서 장비 여러 대로 작업계획서를 만들고, 문서에만 넣은 장비는 건의 장비에도 더해짐', $r[0] === 200 && $r[1]['equipment_count'] === 3 && get("incidents/$IM", 'eng1')[1]['equipment_ids'] === [$m1, $m2, $m3] && get("incidents/$IM", 'eng1')[1]['docs'][0]['equipment_count'] === 3, [$r[0], detail($r)]);
$dd = get("incidents/$IM", 'eng1')[1];
put("incidents/$IM/equipment", ['equipment_ids' => [$m1, $m4]], 'eng1');
ok('유지보수 중단 장비도 기록·건에는 고를 수 있고(기록은 남김), 건 화면이 문서에는 못 넣는다고 알려 줌', get("incidents/$IM", 'eng1')[1]['equipment_off'] === 1 && $dd['equipment_off'] === 0 && get("incidents/$IM", 'eng1')[1]['equipments'][1]['maint_off'] === true);
// 정기점검: 점검 지원 건의 장비 = 문서의 장비 모두
$r = post('reports', ['customer_id' => $cM, 'report_type' => 'regular', 'equipment_ids' => [$m1, $m2, $m3]], 'eng1'); $RM2 = (int)$r[1]['id']; $IM2 = $incOf($RM2); $di = get("incidents/$IM2", 'eng1')[1];
ok('[점검 시작]으로 만든 점검 지원 건과 시작 줄은 문서의 장비 모두를 가짐', $di['equipment_ids'] === [$m1, $m2, $m3] && $di['logs'][0]['equipment_ids'] === [$m1, $m2, $m3], $di['equipment_ids']);
$edit($RM2, ['equipment_ids' => [$m2, $m3]]);
ok('[정보 수정]으로 문서의 장비를 바꾸면 점검 지원 건의 장비도 그대로 따라감', get("incidents/$IM2", 'eng1')[1]['equipment_ids'] === [$m2, $m3]);
$r = put("incidents/$IM2/equipment", ['equipment_ids' => [$m1]], 'eng1');
ok('점검 지원 건의 장비는 건 화면에서 못 고침 (보고서의 [정보 수정]에서)', $r[0] >= 400 && mb_strpos(detail($r), '정보 수정') !== false);
ok('장비 화면의 작업 일지: 둘째로 고른 장비에서도 그 기록이 보임', in_array($WM, array_column(get("equipment/$m2/history", 'eng1')[1]['worklog']['rows'] ?? [], 'id'), true), array_keys(get("equipment/$m2/history", 'eng1')[1] ?? []));
// 지우면 장비 표도 정리
del("worklog/$WO", [], 'eng1');
ok('기록을 지우면 그 기록의 장비 줄도 지워짐', (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_equipment WHERE worklog_id=$WO")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_equipment WHERE worklog_id NOT IN (SELECT id FROM mrs_worklog)")->fetchColumn() === 0);
// 올리기(v37 → v38): 예전 기록·건의 장비 한 대가 장비 표로 옮겨짐
$SCHEMA_NOW = preg_match("/const SCHEMA_V = '(\\d+)'/", (string)file_get_contents(__DIR__ . '/../../mrs/api/lib.php'), $mm) ? $mm[1] : ''; // 올린 뒤에는 지금 판 번호가 됨
$nW = (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog WHERE equipment_id IS NOT NULL AND is_auto=0")->fetchColumn(); $nI = (int)$pdo->query("SELECT COUNT(*) FROM mrs_incident WHERE equipment_id IS NOT NULL")->fetchColumn();
$keepW = (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_equipment WHERE worklog_id=$WM")->fetchColumn();
$pdo->exec("DELETE FROM mrs_worklog_equipment WHERE worklog_id<>$WM"); $pdo->exec("DELETE FROM mrs_incident_equipment"); $pdo->exec("UPDATE mrs_setting SET v='37' WHERE k='schema_v'");
$one = get("worklog/$WS", 'eng1')[1];
ok('v37 에서 올리면 예전 기록·건의 장비 한 대가 장비 표로 옮겨지고(줄은 그대로), 이미 여러 대인 기록은 건드리지 않음', (int)$pdo->query("SELECT COUNT(DISTINCT worklog_id) FROM mrs_worklog_equipment")->fetchColumn() === $nW && (int)$pdo->query("SELECT COUNT(DISTINCT incident_id) FROM mrs_incident_equipment")->fetchColumn() === $nI && (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_equipment WHERE worklog_id=$WM")->fetchColumn() === $keepW && $one['equipment_ids'] === [$m3] && $pdo->query("SELECT v FROM mrs_setting WHERE k='schema_v'")->fetchColumn() === $SCHEMA_NOW, [$nW, (int)$pdo->query("SELECT COUNT(DISTINCT worklog_id) FROM mrs_worklog_equipment")->fetchColumn()]);
put("incidents/$IM/equipment", ['equipment_ids' => [$m1, $m2, $m3]], 'eng1');
$us = ui_src();
ok('화면: 기록 추가의 장비는 누를 때마다 고르고 빼는 여러 대 고르기, 저장할 때 모두 보냄', strpos($us, 'aria-multiselectable="true"') !== false && strpos($us, 'equipment_ids: F.equipment_ids') !== false && strpos($us, 'id="wl-eqn"') !== false);
ok('화면: 건 화면의 장비 여러 대·[장비 고치기], 이어 적기에서 이 기록의 장비 고르기, 케이스의 장비', strpos($us, 'id="in-eqedit"') !== false && strpos($us, 'data-aeq=') !== false && strpos($us, '"어느 장비의 케이스인지"') !== false && strpos($us, 'eq: D.equipment_ids.slice()') !== false);
ok('화면: 통계의 장비별 표에 여러 대를 어떻게 세는지 적음', strpos($us, '장비마다 한 번씩 세므로') !== false && strpos($us, '장비마다 한 건씩 셉니다') !== false);

section('파일·자료를 장비별로 보관함에 3단계 (2026-12-10 "파일이나 자료를 올릴때도 해당 장비 별로")');
$r = post('customers', ['name' => '붙임고객']); $cF = (int)$r[1]['id']; $f1e = (int)$mkEq($cF, 'FILEA')[1]['id']; $f2e = (int)$mkEq($cF, 'FILEB')[1]['id']; $f3e = (int)$mkEq($cF, 'FILEC')[1]['id'];
post("customers/$cF/assign", ['kind' => 'main', 'user_id' => $eng1]);
$r = post('worklog', $NOW + ['customer_id' => $cF, 'kind' => 'fault', 'body' => 'FILEA·B 장애', 'equipment_ids' => [$f1e, $f2e]], 'eng1'); $WF = (int)$r[1]['id']; $IF = (int)$r[1]['incident_id'];
$logA = function ($date = 'Wed Dec  9 10:00:00 2026') { return fx_log(['name' => 'FILEA', 'serials' => ['952200007711', '952200007712'], 'date' => $date]); };
$allLogs = function () use ($cF) { return get("customers/$cF/logs?period=all", 'eng1')[1]; };
// 로그 파일을 장비 A 로
$r = upload("worklog/$WF/files", ['equipment_ids[]' => $f1e], 'FILEA_fault.txt', $logA(), 'eng1');
$fa = $r[1]['files'][0] ?? null; $LA = (int)($fa['log_id'] ?? 0);
ok('장비를 정해 붙인 로그는 그 장비의 보관함에 들어가고 기록에도 붙어 있음', $r[0] === 200 && $fa && $fa['equipment_id'] === $f1e && $fa['equipment_name'] === 'FILEA' && $fa['in_store'] && $LA > 0 && $fa['kind'] === 'text' && $fa['log_parsed'] && $r[1]['stored_n'] === 1, [$r[0], detail($r), $fa]);
$la = array_values(array_filter($allLogs(), function ($l) use ($LA) { return $l['id'] === $LA; }))[0] ?? null;
ok('보관함 목록에 그 파일이 장비 A 것으로 보이고 작업 일지에서 온 것으로 표시됨 (어느 기록·지원 건인지도)', $la && $la['equipment_id'] === $f1e && $la['from_worklog'] === true && $la['worklog_id'] === $WF && $la['incident_id'] === $IF && !$la['etc'], $la);
ok('로그로 분석됨 (수집 일자는 파일 안의 date 출력 그대로)', $la && $la['collected_known'] && substr($la['collected_at'], 0, 10) === '2026-12-09', $la ? [$la['collected_at'], $la['collected_src']] : null);
ok('장애 건 기록에 붙인 로그는 이번 점검 로그가 아닌 자료로 보관 (원본 자동 삭제 예정 없음)', $la && $la['past'] === true && $la['raw_purge_at'] === null && $la['used_report'] === null, $la ? [$la['past'], $la['raw_purge_at']] : null);
ok('비어 있던 장비 시리얼은 로그 값으로 채워짐 (기존 보관함 규칙 그대로)', strpos((string)$pdo->query("SELECT serial FROM mrs_equipment WHERE id=$f1e")->fetchColumn(), '952200007711') !== false);
$g = call('GET', 'worklog/files/' . $fa['id'], null, 'view1'); ok('기록에서 그 파일을 그대로 엶', $g[0] === 200 && strpos((string)$g[1], 'FILEA') !== false, $g[0]);
// 사진을 장비 B 로
$r = upload("worklog/$WF/files", ['equipment_id' => $f2e], '랙 사진.png', fx_png(2400, 1200), 'eng1'); $fb = $r[1]['files'][1] ?? null; $LB = (int)($fb['log_id'] ?? 0);
ok('사진도 장비를 정하면 그 장비 보관함에 들어감 (줄여서 보관)', $r[0] === 200 && $fb && $fb['kind'] === 'photo' && $fb['equipment_id'] === $f2e && $LB > 0 && (!function_exists('imagecreatetruecolor') || $fb['w'] === 1920), [$r[0], detail($r), $fb]);
$lb = get("logs/$LB", 'eng1')[1]; ok('보관함의 그 사진은 기타 파일 (분석·보고서 자동 선택에서 빠짐)', ($lb['etc'] ?? null) === true && $lb['from_worklog'] === true, $lb['etc'] ?? null);
$g = call('GET', 'worklog/files/' . $fb['id'], null, 'eng1'); ok('보관함에 들어간 사진도 기록에서 보임', $g[0] === 200 && strlen((string)$g[1]) > 60, $g[0]);
ok('일지 폴더에는 사본을 남기지 않음 (원본은 보관함 한 곳)', (string)$pdo->query("SELECT stored_path FROM mrs_worklog_file WHERE id=" . (int)$fb['id'])->fetchColumn() === '');
// 장비 안 고름
$r = upload("worklog/$WF/files", [], '메모.txt', "메모\n", 'eng1'); $fc = $r[1]['files'][2] ?? null;
ok('장비를 고르지 않은 파일은 예전처럼 기록에만 붙음', $r[0] === 200 && $fc && $fc['equipment_id'] === null && !$fc['in_store'] && $r[1]['stored_n'] === 0, $fc);
eq('보관함에는 둘만 있음', count($allLogs()), 2);
// 막는 것
eq('기록에 고르지 않은 장비로는 못 넣음', upload("worklog/$WF/files", ['equipment_id' => $f3e], 'c.txt', "x\n", 'eng1')[0], 400);
eq('다른 고객의 장비로는 못 넣음', upload("worklog/$WF/files", ['equipment_id' => $e1], 'c.txt', "x\n", 'eng1')[0], 400);
eq('파기된 장비로는 못 넣음', upload("worklog/$wEtc/files", ['equipment_id' => $eX], 'c.txt', "x\n", 'eng1')[0], 400);
eq('막힌 뒤에 붙임이 늘지 않음', count(get("worklog/$WF", 'eng1')[1]['files']), 3);
// 같은 파일 다시
$r = upload("worklog/$WF/files", ['equipment_id' => $f1e], 'FILEA_again.txt', $logA(), 'eng1'); $fd = $r[1]['files'][3] ?? null;
ok('같은 내용의 파일을 같은 장비에 또 붙이면 보관함에 새로 넣지 않고 그 파일에 이음 (알려 줌)', $r[0] === 200 && $fd && $fd['log_id'] === $LA && count($r[1]['file_notes']) === 1 && count($allLogs()) === 2, [$r[0], $r[1]['file_notes'] ?? null]);
// 시리얼 다름: 장비 A 의 로그를 시리얼이 빈 장비 B 에 붙임
$r = upload("worklog/$WF/files", ['equipment_id' => $f2e], 'wrong.txt', $logA('Wed Dec  9 11:00:00 2026'), 'eng1'); $fw = $r[1]['files'][4] ?? null;
ok('다른 장비의 시리얼인 로그를 붙이면 알려 줌 (맞는 장비 이름과 함께)', $r[0] === 200 && count($r[1]['serial_checks']) === 1 && ($r[1]['serial_checks'][0]['match']['equipment'] ?? '') === 'FILEA' && $r[1]['serial_checks'][0]['log_id'] === $fw['log_id'], $r[1]['serial_checks'] ?? detail($r));
ok('그때 시리얼이 비어 있던 장비 B 의 시리얼을 그 값으로 채우지 않음', (string)$pdo->query("SELECT COALESCE(serial,'') FROM mrs_equipment WHERE id=$f2e")->fetchColumn() === '');
$r = put('worklog/files/' . $fw['id'] . '/equipment', ['equipment_id' => $f1e], 'eng1'); $fw2 = $r[1]['files'][4] ?? null;
ok('붙임의 장비를 바꾸면 보관함의 장비도 바뀜 (맞는 장비면 알림 없음)', $r[0] === 200 && $fw2['equipment_id'] === $f1e && get('logs/' . $fw['log_id'], 'eng1')[1]['equipment_id'] === $f1e && !$r[1]['serial_checks'], [$r[0], detail($r)]);
eq('같은 기록이 넣은 파일에 이어진 붙임은 장비를 바꿀 수 있음', put('worklog/files/' . $fd['id'] . '/equipment', ['equipment_id' => $f2e], 'eng1')[0], 200);
put('worklog/files/' . $fd['id'] . '/equipment', ['equipment_id' => $f1e], 'eng1');
$r = post('worklog', $NOW + ['customer_id' => $cF, 'kind' => 'etc', 'body' => '보관함에 이미 있던 파일', 'equipment_ids' => [$f3e, $f2e]], 'eng1'); $WG = (int)$r[1]['id'];
$lx = (int)upload("customers/$cF/logs", ['equipment_id' => $f3e], 'FILEC.txt', fx_log(['name' => 'FILEC', 'serials' => ['952200007731', '952200007732'], 'date' => 'Tue Dec  8 10:00:00 2026']))[1][0]['id'];
$r = upload("worklog/$WG/files", ['equipment_id' => $f3e], 'FILEC_copy.txt', fx_log(['name' => 'FILEC', 'serials' => ['952200007731', '952200007732'], 'date' => 'Tue Dec  8 10:00:00 2026']), 'eng1'); $fx = $r[1]['files'][0] ?? null;
ok('보관함에 이미 있던 파일과 같은 것을 붙이면 그 파일에 잇고, 그 파일의 이번 점검 상태는 그대로 둠', $fx && $fx['log_id'] === $lx && get("logs/$lx", 'eng1')[1]['past'] === false && get("logs/$lx", 'eng1')[1]['from_worklog'] === false, $fx);
eq('이미 보관함에 있던 파일에 이어진 붙임은 여기서 장비를 못 바꿈 (보관함에서)', put('worklog/files/' . $fx['id'] . '/equipment', ['equipment_id' => $f2e], 'eng1')[0], 409);
// 기록에만 붙어 있던 것을 보관함으로
$r = put('worklog/files/' . $fc['id'] . '/equipment', ['equipment_id' => $f2e], 'eng1'); $fc2 = $r[1]['files'][2] ?? null;
ok('기록에만 붙어 있던 파일을 나중에 장비 보관함으로 보냄', $r[0] === 200 && $fc2['in_store'] && $fc2['equipment_id'] === $f2e, [$r[0], detail($r)]);
ok('장비 로그로 읽히지 않는 글 파일(메모)은 로그가 아니라 기타 파일로 보관 (장비의 최근 로그 상태를 바꾸지 않음)', get('logs/' . $fc2['log_id'], 'eng1')[1]['etc'] === true && $fc2['log_parsed'] === false && !$r[1]['file_notes'], [$fc2, $r[1]['file_notes']]);
$g = call('GET', 'worklog/files/' . $fc['id'], null, 'eng1'); ok('보낸 뒤에도 기록에서 열림', $g[0] === 200 && strpos((string)$g[1], '메모') !== false);
eq('장비 지정을 없애지는 못함', put('worklog/files/' . $fc['id'] . '/equipment', ['equipment_id' => 0], 'eng1')[0], 400);
eq('조회자는 장비를 못 바꿈', put('worklog/files/' . $fc['id'] . '/equipment', ['equipment_id' => $f1e], 'view1')[0], 403);
// 다른 보고서가 자동으로 집지 않음
$r = post('reports', ['customer_id' => $cF, 'report_type' => 'regular', 'equipment_ids' => [$f1e], 'title' => '붙임 정기'], 'eng1'); $RF = (int)$r[1]['id'];
$a = get("reports/$RF", 'eng1')[1]; $IR = (int)$a['incident']['id'];
ok('장애 기록에 붙인 로그를 다른 정기점검 보고서가 자동으로 집지 않음', $r[0] === 200 && $a['equipments'][0]['log_ids'] === [], $a['equipments'][0]['log_ids'] ?? null);
// 같은 건의 문서는 자동으로 씀
$r = post('reports', ['customer_id' => $cF, 'report_type' => 'special', 'equipment_ids' => [$f1e], 'title' => '장애 특별점검', 'incident_id' => $IF], 'eng1'); $RS = (int)$r[1]['id'];
$a2 = get("reports/$RS", 'eng1')[1];
ok('그 장애 건에서 만든 특별점검 보고서는 건의 기록에 붙인 로그를 자동으로 씀 (가장 최근 것)', $r[0] === 200 && $a2['equipments'][0]['log_ids'] === [(int)$fw['log_id']], $a2['equipments'][0]['log_ids'] ?? detail($r));
eq('보고서에 쓴 붙임은 장비를 못 바꿈', put('worklog/files/' . $fw['id'] . '/equipment', ['equipment_id' => $f2e], 'eng1')[0], 409);
// 점검 건의 기록에 붙인 로그는 이번 점검 로그
$line = get("incidents/$IR", 'eng1')[1]['logs'][0]['id'];
$r = upload("worklog/$line/files", ['equipment_id' => $f1e], 'FILEA_insp.txt', $logA('Thu Dec 10 09:00:00 2026'), 'eng1'); $fi = $r[1]['files'][0] ?? null; $LI = (int)($fi['log_id'] ?? 0);
$li = get("logs/$LI", 'eng1')[1];
ok('정기점검 건의 기록에 붙인 로그는 이번 점검 로그로 들어감', $r[0] === 200 && $li['past'] === false && $li['from_worklog'] === true && $li['incident_id'] === $IR, [$r[0], detail($r)]);
post("reports/$RF/relog", [], 'eng1'); $a = get("reports/$RF", 'eng1')[1];
ok('그 정기점검 보고서에서 로그를 다시 고르면 그 로그를 씀', in_array($LI, $a['equipments'][0]['log_ids'], true), $a['equipments'][0]['log_ids']);
// 떼기·지우기
$r = del('worklog/files/' . $fa['id'], [], 'eng1');
ok('붙임을 기록에서 떼면 보관함에는 그대로 남음', $r[0] === 200 && $r[1]['log_kept'] === true && get("logs/$LA", 'eng1')[0] === 200 && count($r[1]['files']) === 4, [$r[0], detail($r)]);
eq('보관함에서 지우는 것은 로그 삭제 권한이 있는 사람만', del("logs/$LB", [], 'eng1')[0], 403);
del("logs/$LB");
$fb3 = array_values(array_filter(get("worklog/$WF", 'eng1')[1]['files'], function ($f) use ($fb) { return $f['id'] === $fb['id']; }))[0] ?? null;
ok('보관함에서 지운 파일은 기록에 원본 없음으로 남음 (붙였던 사실은 남김)', $fb3 && $fb3['gone'] === true && !$fb3['in_store'] && call('GET', 'worklog/files/' . $fb['id'], null, 'eng1')[0] === 410, $fb3);
$n0 = count($allLogs()); $r = post("customers/$cF/logs/delete", ['scope' => 'past']);
ok('[지난 점검 로그 전부 삭제]는 작업 일지에 붙여 넣은 자료를 지우지 않음', $r[0] === 200 && count($allLogs()) === $n0, [$r[1], $n0, count($allLogs())]);
del("worklog/$WF", [], 'eng1');
ok('기록을 지워도 보관함에 들어간 파일은 남음', get('logs/' . $fw['log_id'], 'eng1')[0] === 200 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_file WHERE worklog_id=$WF")->fetchColumn() === 0);
// 화면
$wj = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/worklog.js'); $ij = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/incident.js'); $lj = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/logs.js');
ok('화면: 붙일 파일마다 넣을 장비를 고르고(기록 추가·이어 적기·더 붙이기), 올릴 때 파일 순서대로 보냄', strpos($wj, 'data-phe') !== false && strpos($ij, 'data-afe') !== false && strpos($wj, 'data-pfe') !== false && strpos($wj, 'equipment_ids[]') !== false && strpos($wj, 'photo_eqs') !== false);
ok('화면: 붙임에 장비 이름표, 크게 보기에서 [장비 보관함에 넣기]·[장비 바꾸기], 보관함에 [작업 일지] 표시', strpos($wj, 'wl-feq') !== false && strpos($wj, 'data-pveq') !== false && strpos($lj, 'logStateChip') !== false && strpos($lj, 'wl-src') !== false);

section('완료 보고서 4단계 (2026-12-10 "작업일지와 점검.보고서를 물 흐르듯 연계": 장애처리 보고서 · 작업 완료 보고서)');
$r = post('customers', ['name' => '완료고객']); $cD = (int)$r[1]['id']; $d1 = (int)$mkEq($cD, 'DONEA')[1]['id']; $d2 = (int)$mkEq($cD, 'DONEB')[1]['id']; $d3 = (int)$mkEq($cD, 'DONEC')[1]['id']; $d4 = (int)$mkEq($cD, 'DONED')[1]['id'];
post("customers/$cD/assign", ['kind' => 'main', 'user_id' => $eng1]);
$r = post('worklog', $NOW + ['customer_id' => $cD, 'kind' => 'fault', 'body' => "내부메모 디스크 장애\n0a.00.3 Failed 내부용", 'equipment_ids' => [$d1]], 'eng1'); $ID = (int)$r[1]['incident_id'];
$planD = ['schedule' => '2026-12-10 14:00 ~ 16:00', 'purpose' => '0a.00.3 디스크 장애', 'cause' => '디스크 미디어 오류 누적', 'result' => '교체 후 재구성 완료', 'followup' => '동일 로트 모니터링',
  'steps' => [['phase' => '2026-12-10 14:00', 'activity' => '장애 디스크 확인', 'detail' => 'disk show -broken', 'who' => '김엔지', 'impact' => ''], ['phase' => '2026-12-10 14:30', 'activity' => '디스크 교체', 'detail' => '핫스왑', 'who' => '김엔지', 'impact' => '무중단']],
  'parts' => [['name' => '1.2TB SAS', 'pn' => 'X342A-R6', 'sn' => 'WFKF8GVL', 'qty' => '1', 'note' => '장애 교체'], ['name' => '', 'pn' => '', 'sn' => '', 'qty' => '', 'note' => '']], 'workers' => [['company' => 'DATANEX', 'name' => '김엔지', 'role' => '작업', 'phone' => '010-0000-0000']]];
$r = post('reports', ['customer_id' => $cD, 'report_type' => 'workplan', 'work_subtype' => 'incident', 'doc_mode' => 'done', 'equipment_ids' => [$d1], 'incident_id' => $ID, 'plan' => $planD], 'eng1'); $RD = (int)($r[1]['id'] ?? 0);
ok('지원 건에서 완료 보고서를 만듦: 장애 처리면 이름이 장애처리 보고서, 종류는 완료 보고서', $r[0] === 200 && $r[1]['title'] === '완료고객 장애처리 보고서' && $r[1]['report_type_label'] === '완료 보고서' && $r[1]['doc_label'] === '장애처리 보고서' && $r[1]['doc_mode'] === 'done' && $r[1]['report_type'] === 'workplan', [$r[0], detail($r), $r[1]['title'] ?? '']);
ok('적은 줄만 들어감: 작업계획서의 기본 절차·롤백을 미리 채우지 않음', count($r[1]['plan']['steps']) === 2 && !isset($r[1]['plan']['rollback']) && $r[1]['plan']['doc'] === 'done', $r[1]['plan'] ?? null);
$di = get("incidents/$ID", 'eng1')[1]; $dd = $di['docs'][0] ?? null;
ok('지원 건의 [문서]에 장애처리 보고서로 보이고, 건에 남는 줄에도 그 이름', $dd && $dd['type_label'] === '장애처리 보고서' && $dd['doc_mode'] === 'done' && strpos(implode(' ', array_column($di['logs'], 'body')), '장애처리 보고서') !== false, $dd);
$r = post('reports', ['customer_id' => $cD, 'report_type' => 'workplan', 'work_subtype' => 'disk', 'doc_mode' => 'done', 'equipment_ids' => [$d1, $d2]], 'eng1'); $RD2 = (int)$r[1]['id'];
ok('작업 유형에 따라 이름: 디스크 교체 완료 보고서, 적은 줄이 없으면 빈 채로', $r[1]['title'] === '완료고객 디스크 교체 완료 보고서' && $r[1]['plan']['steps'] === [] && $r[1]['incident'] === null, [$r[1]['title'] ?? '', $r[1]['plan']['steps'] ?? null]);
$r = post('reports', ['customer_id' => $cD, 'report_type' => 'workplan', 'work_subtype' => 'etc', 'doc_mode' => 'done', 'equipment_ids' => [$d1, $d2, $d3, $d4]], 'eng1'); $RD4 = (int)$r[1]['id'];
ok('기타 작업은 작업 완료 보고서, 장비 수에 따른 세 가지 구성(1대·2~3대·4대 이상)은 다른 문서와 같게', $r[1]['title'] === '완료고객 작업 완료 보고서' && count(array_unique([get("reports/$RD", 'eng1')[1]['variant'], get("reports/$RD2", 'eng1')[1]['variant'], $r[1]['variant']])) === 3, [$r[1]['title'] ?? '', $r[1]['variant'] ?? '']);
$r = post('reports', ['customer_id' => $cD, 'report_type' => 'workplan', 'work_subtype' => 'disk', 'equipment_ids' => [$d1]], 'eng1'); $RW = (int)$r[1]['id'];
ok('작업계획서는 그대로: 기본 절차와 롤백이 채워지고 이름도 작업계획서', $r[1]['doc_mode'] === '' && count($r[1]['plan']['steps']) > 2 && isset($r[1]['plan']['rollback']) && $r[1]['title'] === '완료고객 디스크 교체 작업계획서' && $r[1]['report_type_label'] === '작업계획서', [$r[1]['title'] ?? '', $r[1]['doc_mode'] ?? null]);
$r = post('reports', ['customer_id' => $cD, 'report_type' => 'special', 'doc_mode' => 'done', 'equipment_ids' => [$d1]], 'eng1');
ok('점검 보고서에는 완료 보고서 표시가 붙지 않음', $r[0] === 200 && $r[1]['doc_mode'] === '' && $r[1]['report_type_label'] === '특별점검 보고서', [$r[1]['doc_mode'] ?? null]);
$cur = get("reports/$RD", 'eng1')[1];
$r = put("reports/$RD", ['customer_id' => $cD, 'report_type' => 'workplan', 'work_subtype' => 'incident', 'doc_mode' => '', 'equipment_ids' => [$d1], 'title' => $cur['title'], 'plan' => $cur['plan'], 'inspection_date' => $cur['inspection_date']], 'eng1');
ok('[정보 수정]으로는 완료 보고서를 작업계획서로 바꿀 수 없음 (만들 때 정함)', $r[0] === 200 && $r[1]['doc_mode'] === 'done' && count($r[1]['plan']['steps']) === 2 && $r[1]['incident']['id'] === $ID, [$r[0], detail($r), $r[1]['doc_mode'] ?? null]);
// 출력
$g = $mkDocs($RD, [$d1]); $FD = array_column($g[1]['files'] ?? [], null, 'format');
ok('PPT · 엑셀 · PDF 세 가지로 만들어지고 파일 이름에 장애처리 보고서', $g[0] === 200 && isset($FD['pptx'], $FD['xlsx'], $FD['pdf']) && mb_strpos($FD['pdf']['filename'], '장애처리_보고서') !== false, [$g[0], detail($g), array_keys($FD)]);
$dx = squash(zip_text(file_bytes($RD, $FD['xlsx']['id']))); $dp = squash(zip_text(file_bytes($RD, $FD['pptx']['id']))); $dpdf = pdf_text(file_bytes($RD, $FD['pdf']['id']));
foreach (['엑셀' => $dx, 'PPT' => $dp] as $nm => $tx) {
    ok("$nm: 원인·조치 경과·교체 부품·조치 후 상태가 적은 대로 들어감", mb_strpos($tx, squash('디스크 미디어 오류 누적')) !== false && mb_strpos($tx, squash('조치 경과')) !== false && mb_strpos($tx, squash('disk show -broken')) !== false && mb_strpos($tx, 'X342A-R6') !== false && mb_strpos($tx, 'WFKF8GVL') !== false && mb_strpos($tx, squash('교체 후 재구성 완료')) !== false && mb_strpos($tx, squash('2026-12-10 14:30')) !== false, mb_substr($tx, 0, 400));
    ok("$nm: 작업계획서의 롤백 계획·서비스 영향은 없고, 작업 일지의 내부 기록도 들어가지 않음", mb_strpos($tx, '롤백') === false && mb_strpos($tx, squash('서비스 영향')) === false && mb_strpos($tx, '내부메모') === false && mb_strpos($tx, '내부용') === false);
}
if ($dpdf !== null) ok('PDF: 장애처리 보고서 제목과 조치 경과·교체 부품·조치 후 상태, 롤백 없음', mb_strpos(squash($dpdf), squash('장애처리 보고서')) !== false && mb_strpos(squash($dpdf), squash('조치 경과')) !== false && mb_strpos($dpdf, 'X342A-R6') !== false && mb_strpos(squash($dpdf), squash('조치 후 상태')) !== false && mb_strpos($dpdf, '롤백') === false, mb_substr((string)$dpdf, 0, 300));
ok('비어 있는 부품 줄은 출력에 넣지 않음', substr_count($dx, 'X342A-R6') === 1 && mb_strpos($dx, squash('장애 교체')) !== false);
$g2 = $mkDocs($RD2, [$d1, $d2]); $F2 = array_column($g2[1]['files'] ?? [], null, 'format'); $x2 = squash(zip_text(file_bytes($RD2, $F2['xlsx']['id'])));
ok('적지 않은 칸은 지어내지 않고 - 로, 적은 줄이 없으면 없다고 표시 (장애가 아니면 원인 칸은 적었을 때만)', $g2[0] === 200 && mb_strpos($x2, squash('적은 내용이 없습니다')) !== false && mb_strpos($x2, squash('작업 내용 상세')) !== false && mb_strpos($x2, '원인') === false && mb_strpos($x2, squash('교체 · 납품 부품')) === false, mb_substr($x2, 0, 300));
ok('완료 보고서의 AI 조언에는 작업 전 리스크 항목이 없음', mb_strpos((string)get("reports/$RD", 'eng1')[1]['ai_advice'], '작업 리스크') === false);
// 확정·잠금·건
$r = put("reports/$RD/finalize", ['visual_inspection' => $visAll([$d1]), 'final_comment' => '조치 완료 확인'], 'eng1');
ok('다른 문서와 같은 필수 항목(진단 검토·육안 점검·최종 Comment)으로 최종 확정', $r[0] === 200 && $r[1]['status'] === 'completed' && $r[1]['locked'] === true, [$r[0], detail($r)]);
ok('최종 확정해도 장애 지원 건은 자동으로 닫히지 않음 (엔지니어가 완료 처리)', get("incidents/$ID", 'eng1')[1]['status'] === 'open');
ok('확정한 완료 보고서는 내용을 고칠 수 없음', put("reports/$RD/plan", ['plan' => ['doc' => 'done', 'steps' => []]], 'eng1')[0] >= 400 && count(get("reports/$RD", 'eng1')[1]['plan']['steps']) === 2);
eq('문서가 붙은 건은 지울 수 없음 (기존 규칙 그대로)', del("incidents/$ID", [], 'eng1')[0], 409);
$r = post("incidents/$ID/close", ['cause' => '디스크 불량', 'action' => '교체'], 'eng1'); ok('건을 완료 처리함', $r[0] === 200 && $r[1]['status'] === 'done', detail($r));
ok('보고서 목록에서 완료 보고서로 보임', (function () use ($RD) { foreach (get('reports?period=all', 'eng1')[1] as $x) if ($x['id'] === $RD) return $x['report_type_label'] === '완료 보고서' && $x['doc_mode'] === 'done'; return false; })());
$wzj = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/wizard.js'); $inj = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/incident.js');
ok('화면: 점검 시작의 문서 종류에 완료 보고서, 지원 건의 [문서]에 만들기 버튼, 완료 처리 뒤 이어 만들기, 건 기록은 골라서만 가져옴', strpos($wzj, '["done", I.ok, "완료 보고서"') !== false && strpos($inj, 'data-mkdoc="done"') !== false && strpos($inj, '를 지금 만들까요?') !== false && strpos($wzj, 'id="dn-imp"') !== false && strpos($wzj, '<input type="checkbox" data-il="${i}">') !== false);

section('사이트별 이력 · 컴팩트 보기 · 한 번에 고르기 (2026-12-10 "해당장비별로도 이력이 남고 사이트별로도 이력이 남아야", "컴팩트하게 보여지게 하고 펼치기를 적극적으로")');
$r = post('customers', ['name' => '사이트고객']); $cS = (int)$r[1]['id']; post("customers/$cS/assign", ['kind' => 'main', 'user_id' => $eng1]);
$sA = (int)post("customers/$cS/sites", ['name' => '서울센터'])[1]['id']; $sB = (int)post("customers/$cS/sites", ['name' => '부산센터'])[1]['id'];
$qa1 = (int)$mkEq($cS, 'SITEA1', ['site_id' => $sA])[1]['id']; $qa2 = (int)$mkEq($cS, 'SITEA2', ['site_id' => $sA])[1]['id']; $qb1 = (int)$mkEq($cS, 'SITEB1', ['site_id' => $sB])[1]['id']; $qn = (int)$mkEq($cS, 'SITENONE')[1]['id'];
foreach ([[$qa1, $sA, 'SITEA1'], [$qa2, $sA, 'SITEA2'], [$qb1, $sB, 'SITEB1']] as [$q, $s, $nm]) put("equipment/$q", ['name' => $nm, 'vendor' => 'NetApp', 'model' => 'FAS2720', 'site_id' => $s]);
$w1 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => "서울만 한 대\n둘째 줄", 'equipment_ids' => [$qa1]], 'eng1')[1]['id'];
$w2 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => '서울 두 대', 'equipment_ids' => [$qa1, $qa2]], 'eng1')[1]['id'];
$w3 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => '서울과 부산에 걸침', 'equipment_ids' => [$qa1, $qb1]], 'eng1')[1]['id'];
$w4 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => '장비 없이 부산', 'site_id' => $sB], 'eng1')[1]['id'];
$w5 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => '사이트 없는 장비', 'equipment_ids' => [$qn]], 'eng1')[1]['id'];
$w6 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => '아무것도 안 고름'], 'eng1')[1]['id'];
ok('기록 여섯 줄을 만듦 (한 사이트 한 대·두 대, 두 사이트에 걸침, 장비 없이 사이트만, 사이트 없는 장비, 아무것도 없음)', $w1 && $w2 && $w3 && $w4 && $w5 && $w6);
$ids = function ($q) { $r = get($q, 'eng1'); $x = array_column($r[1]['rows'], 'id'); sort($x); return $x; };
eq('서울센터로 찾으면 서울 장비를 고른 기록이 모두 나옴 (두 사이트에 걸친 기록 포함)', $ids("worklog?customer_id=$cS&site_id=$sA"), [$w1, $w2, $w3]);
eq('부산센터로 찾으면 걸친 기록과 장비 없이 부산으로 적은 기록이 나옴', $ids("worklog?customer_id=$cS&site_id=$sB"), [$w3, $w4]);
$row = function ($id) use ($cS) { foreach (get("worklog?customer_id=$cS", 'eng1')[1]['rows'] as $x) if ($x['id'] === $id) return $x; return null; };
$x3 = $row($w3); $x4 = $row($w4); $x5 = $row($w5); $x1 = $row($w1);
ok('두 사이트에 걸친 기록은 사이트 두 곳이 모두 적혀 나옴 (예전에는 사이트 없음으로 저장)', array_column($x3['sites'], 'name') === ['서울센터', '부산센터'] && $x3['site_names'] === '서울센터, 부산센터' && $x3['site_id'] === null, $x3['sites']);
ok('한 사이트의 기록·장비 없이 적은 기록·사이트 없는 장비의 기록', array_column($x1['sites'], 'id') === [$sA] && array_column($x4['sites'], 'id') === [$sB] && $x5['sites'] === [] && $x5['site_names'] === '');
ok('장비마다 어느 사이트인지 함께 나옴', array_column($x3['equipments'], 'site_name') === ['서울센터', '부산센터']);
eq('장비별 이력은 그대로: 그 장비를 고른 기록 모두', $ids("worklog?customer_id=$cS&equipment_id=$qa1"), [$w1, $w2, $w3]);
$st = get("worklog/stats?customer_id=$cS&from=" . date('Y') . '-01-01', 'eng1')[1]; $bs = []; foreach ($st['sites'] as $s) $bs[$s['name']] = $s;
ok('통계에 사이트별 줄: 서울 3, 부산 2 (걸친 기록은 사이트마다 한 번, 같은 사이트의 장비 두 대는 한 번만)', ($bs['서울센터']['total'] ?? 0) === 3 && ($bs['부산센터']['total'] ?? 0) === 2 && $bs['서울센터']['customer_id'] === $cS && $bs['서울센터']['etc'] === 3, $st['sites']);
ok('사이트가 없는 기록은 따로 셈 (사이트 없는 장비 1 + 아무것도 안 고름 1)', count($st['no_site']) === 1 && $st['no_site'][0]['total'] === 2 && $st['no_site'][0]['customer_id'] === $cS, $st['no_site']);
$be = []; foreach ($st['equipment'] as $e) $be[$e['name']] = $e;
ok('장비별 줄에 고객과 사이트가 붙어 고객 › 사이트 › 장비로 내려갈 수 있음', $be['SITEA1']['site_id'] === $sA && $be['SITEB1']['site_id'] === $sB && $be['SITENONE']['site_id'] === null && $be['SITEA1']['customer_id'] === $cS && $be['SITEA1']['total'] === 3);
ok('고객 합계는 기록 수 그대로 6', $st['total'] === 6 && $st['customers'][0]['total'] === 6);
$sw = get("sites/$sA/worklog", 'eng1');
ok('사이트 화면의 지원 이력: 그 사이트의 기록과 분류별 수', $sw[0] === 200 && $sw[1]['total'] === 3 && $sw[1]['by_kind']['etc'] === 3 && count($sw[1]['rows']) === 3 && $sw[1]['site']['name'] === '서울센터', detail($sw));
eq('없는 사이트의 지원 이력은 404', get('sites/999999/worklog', 'eng1')[0], 404);
$hx = get("sites/$sA/history", 'eng1');
ok('점검 이력 대장에는 작업 일지 기록이 들어가지 않음 (대장은 고객 문서, 일지는 내부용)', $hx[0] === 200 && count($hx[1]['rows']) === 0, detail($hx));
$xl = zip_text(call('GET', "worklog/export?customer_id=$cS", null, 'eng1')[1]);
ok('엑셀의 사이트 칸에도 걸친 사이트가 모두 적힘', mb_strpos($xl, '서울센터, 부산센터') !== false);
$pg = get("worklog?customer_id=$cS&per=200", 'eng1')[1]; $pg0 = get("worklog?customer_id=$cS&per=99999", 'eng1')[1]; $pg1 = get("worklog?customer_id=$cS", 'eng1')[1];
ok('묶어 보기는 한 쪽에 200줄까지, 평소는 50줄 그대로', $pg['per'] === 200 && $pg0['per'] === 200 && $pg1['per'] === 50);
$wjs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/worklog.js'); $cjs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/customers.js'); $css = (string)file_get_contents(__DIR__ . '/../../mrs/assets/app.css');
ok('화면: 기록 조회는 한 줄 요약에 펼치기, 사이트로 찾기, 고객·사이트로 묶기, 모두 펼치기·접기', strpos($wjs, 'data-row="${r.id}"') !== false && strpos($wjs, 'class="wl-det"') !== false && strpos($wjs, 'id="wf-s"') !== false && strpos($wjs, 'data-grp="site"') !== false && strpos($wjs, 'id="wf-open"') !== false && strpos($wjs, 'id="wf-fold"') !== false);
ok('화면: 통계는 고객 › 사이트 › 장비로 펼치고, 긴 표(달별·엔지니어별·장비별 장애)는 접어 둠', strpos($wjs, '고객 › 사이트 › 장비별 기록 수') !== false && substr_count($wjs, '<details class="card wl-sec"') === 3 && strpos($wjs, 'data-tk="${k}"') !== false);
ok('화면: 사이트 창에 점검 이력과 지원 이력을 나란히', strpos($cjs, 'data-ht="wl"') !== false && strpos($cjs, 'sites/${sid}/worklog') !== false);
ok('화면: 장비 한 번에 고르기(전체·사이트별·해제), 장비별 붙임 칸, 점검 줄 앞 이름표 없음', strpos($wjs, 'id="wl-eqall"') !== false && strpos($wjs, 'data-eqsite="${s.id}"') !== false && strpos($wjs, 'id="wl-eqnone"') !== false && strpos($wjs, 'data-pheq="${e.id}"') !== false && strpos($wjs, '<div class="wl-kinds2"><span class="small muted">점검</span>') === false);
ok('화면: 작업 일지 장비 목록의 줄 높이를 절반으로 (44 → 24, 휴대폰 36)', strpos($css, '.wl-eqlist button { min-height: 24px;') !== false && strpos($css, '.wl-eqlist button { min-height: 36px;') !== false);
ok('화면: 점검 시작은 넘겨받은 장비만 보이고 체크함 (자동 체크 안 함)', strpos((string)file_get_contents(__DIR__ . '/../../mrs/assets/js/wizard.js'), 'W.eqInit = true; W.eqOnly = W.eq.length > 0;') !== false);

section('지원 건 목록을 사이트로 찾기 (2026-12-10 "사이트로 찾는 칸을 넣어줘")');
$i1 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'fault', 'body' => '서울과 부산 동시 장애', 'equipment_ids' => [$qa1, $qb1]], 'eng1')[1]['incident_id'];
$i2 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'work', 'body' => '서울 작업', 'equipment_ids' => [$qa2]], 'eng1')[1]['incident_id'];
$i3 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'remote', 'body' => '부산 원격 (장비 없이)', 'site_id' => $sB], 'eng1')[1]['incident_id'];
$i4 = (int)post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'part', 'body' => '사이트 없는 장비 부품', 'equipment_ids' => [$qn]], 'eng1')[1]['incident_id'];
ok('지원 건 네 개를 만듦 (두 사이트에 걸침, 서울만, 장비 없이 부산, 사이트 없는 장비)', $i1 && $i2 && $i3 && $i4 && count(array_unique([$i1, $i2, $i3, $i4])) === 4);
$iids = function ($q) { $r = get($q, 'eng1'); $x = array_column($r[1]['rows'], 'id'); sort($x); return [$x, $r[1]['counts']['open'], array_sum($r[1]['by_kind'])]; };
eq('서울센터로 찾으면 서울 장비가 들어간 건 (걸친 건 포함), 탭의 건수와 분류별 수도 같은 조건', $iids("incidents?status=open&customer_id=$cS&site_id=$sA"), [[$i1, $i2], 2, 2]);
eq('부산센터로 찾으면 걸친 건과 장비 없이 부산으로 적은 건', $iids("incidents?status=open&customer_id=$cS&site_id=$sB"), [[$i1, $i3], 2, 2]);
eq('사이트를 고르지 않으면 그 고객의 건 모두', $iids("incidents?status=open&customer_id=$cS"), [[$i1, $i2, $i3, $i4], 4, 4]);
eq('사이트와 분류를 함께 걸 수 있음', $iids("incidents?status=open&customer_id=$cS&site_id=$sB&kind=remote")[0], [$i3]);
eq('없는 사이트로 찾으면 빈 목록 (오류 아님)', $iids("incidents?status=open&customer_id=$cS&site_id=999999")[0], []);
$one = get("incidents/$i1", 'eng1')[1];
ok('걸친 건은 사이트 두 곳이 모두 적혀 나옴', array_column($one['sites'], 'name') === ['서울센터', '부산센터'] && $one['site_names'] === '서울센터, 부산센터', $one['sites'] ?? null);
post("incidents/$i1/close", ['cause' => '원인', 'action' => '조치'], 'eng1');
eq('완료한 건은 완료 탭에서 같은 사이트 조건으로 찾음', [$iids("incidents?status=done&customer_id=$cS&site_id=$sB")[0], $iids("incidents?status=open&customer_id=$cS&site_id=$sB")[0]], [[$i1], [$i3]]);
$ijs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/incident.js');
ok('화면: 지원 건 목록에 고객·사이트 고르는 칸과 조건 지우기', strpos($ijs, 'id="inc-c"') !== false && strpos($ijs, 'id="inc-s"') !== false && strpos($ijs, 'id="inc-fx"') !== false && strpos($ijs, '"&site_id=" + S.incSite') !== false);

section('장비 완전 삭제 · 화면에서만 빼기 (2026-12-10 "장비등록을 제거하면 안된다", "파기는 장비등록현황에서만… 완전 삭제도")');
$p1 = (int)$mkEq($cS, 'PURGE1', ['site_id' => $sA])[1]['id']; $p2 = (int)$mkEq($cS, 'PURGE2', ['site_id' => $sA])[1]['id']; $p3 = (int)$mkEq($cS, 'PURGE3')[1]['id'];
$wp = post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'work', 'body' => '완전 삭제할 장비와 남는 장비 작업', 'equipment_ids' => [$p1, $qa2]], 'eng1')[1]; $WP = (int)$wp['id']; $IP = (int)$wp['incident_id'];
$wq = post('worklog', $NOW + ['customer_id' => $cS, 'kind' => 'etc', 'body' => '완전 삭제할 장비만 고른 기록', 'equipment_ids' => [$p1]], 'eng1')[1]; $WQ = (int)$wq['id'];
$up = upload("worklog/$WP/files", ['equipment_ids[]' => $p1], 'PURGE1_log.txt', fx_log(['name' => 'PURGE1', 'serials' => ['952200009911', '952200009912']]), 'eng1');
$LP = (int)($up[1]['files'][0]['log_id'] ?? 0); $lpPath = (string)$pdo->query("SELECT stored_path FROM mrs_log_file WHERE id=$LP")->fetchColumn();
$u1 = get("equipment/$p1/usage", 'admin')[1];
ok('완전 삭제 전에 딸린 것을 알려 줌 (로그 1 · 작업 일지 2 · 지원 건 1, 보고서 없음)', $LP > 0 && $u1['logs'] === 1 && $u1['worklogs'] === 2 && $u1['incidents'] === 1 && $u1['reports'] === 0 && $u1['blocked'] === '' && $u1['can'] === true, $u1);
$rp = post('reports', ['customer_id' => $cS, 'report_type' => 'special', 'equipment_ids' => [$p2]], 'eng1'); $RP = (int)$rp[1]['id'];
$u2 = get("equipment/$p2/usage", 'admin')[1]; $x2 = post("equipment/$p2/purge", ['confirm' => 'PURGE2'], 'admin');
ok('보고서에 들어간 장비는 완전 삭제하지 않음 (파기로 안내)', $RP > 0 && $u2['reports'] === 1 && $u2['can'] === false && mb_strpos($u2['blocked'], '파기') !== false && $x2[0] >= 400 && mb_strpos(detail($x2), '보고서 1건') !== false && (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$p2")->fetchColumn() === 1, [$u2, detail($x2)]);
ok('장비 이름을 똑같이 적지 않으면 지우지 않음', post("equipment/$p1/purge", ['confirm' => 'purge'], 'admin')[0] >= 400 && post("equipment/$p1/purge", [], 'admin')[0] >= 400 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$p1")->fetchColumn() === 1);
eq('조회 권한만 있으면 완전 삭제도, 딸린 것 보기도 못 함', [post("equipment/$p1/purge", ['confirm' => 'PURGE1'], 'view1')[0], get("equipment/$p1/usage", 'view1')[0]], [403, 403]);
$x1 = post("equipment/$p1/purge", ['confirm' => 'PURGE1'], 'admin');
ok('완전 삭제: 장비 등록과 보관한 로그(파일까지)가 지워짐', $x1[0] === 200 && $x1[1]['deleted'] === true && (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$p1")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_log_file WHERE equipment_id=$p1")->fetchColumn() === 0 && $lpPath !== '' && !file_exists($E2E['dir'] . '/data/' . $lpPath) && get("equipment/$p1/usage", 'admin')[0] === 404, [$x1[0], detail($x1), $lpPath]);
$a = get("worklog/$WP", 'eng1')[1]; $b2 = get("worklog/$WQ", 'eng1')[1]; $ip = get("incidents/$IP", 'eng1')[1];
ok('작업 일지 기록과 지원 건은 남고 그 장비 연결만 떨어짐 (남은 장비가 대표 장비)', $a['body'] === '완전 삭제할 장비와 남는 장비 작업' && $a['equipment_ids'] === [$qa2] && $a['equipment_id'] === $qa2 && $ip['equipment_ids'] === [$qa2] && $b2['equipment_ids'] === [] && $b2['equipment_id'] === null, [$a['equipment_ids'] ?? null, $ip['equipment_ids'] ?? null, $b2['equipment_ids'] ?? null]);
ok('장비만 고른 기록은 장비가 지워져도 그 사이트의 기록으로 남음', ($b2['site_id'] ?? null) === $sA && in_array($WQ, array_column(get("sites/$sA/worklog", 'eng1')[1]['rows'], 'id'), true), $b2['site_id'] ?? null);
ok('붙임 파일은 기록에 남고 보관함 연결만 지워짐', (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_file WHERE worklog_id=$WP")->fetchColumn() === 1 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_worklog_file WHERE worklog_id=$WP AND (log_id IS NOT NULL OR equipment_id IS NOT NULL)")->fetchColumn() === 0);
ok('딸린 것이 없는 장비는 바로 완전 삭제', post("equipment/$p3/purge", ['confirm' => 'PURGE3'], 'admin')[0] === 200 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$p3")->fetchColumn() === 0);
ok('보고서에 들어간 장비는 파기와 복원이 그대로 됨', post("equipment/$p2/dispose", ['note' => '철수'], 'admin')[0] === 200 && post("equipment/$p2/restore", [], 'admin')[0] === 200 && get("reports/$RP", 'eng1')[0] === 200);
$wz = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/wizard.js'); $ljs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/logs.js'); $cjs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/customers.js');
ok('화면: 점검 시작의 장비 칸은 [이번 점검에서 빼기]만 있고 서버에 장비를 지우라고 하지 않음', strpos($wz, '이번 점검에서 빼기') !== false && strpos($wz, 'removeEquipment') === false && !preg_match('/equipment\/[^;]{0,80}method: "DELETE"/', $wz) && strpos($wz, '/purge') === false && strpos($wz, '/dispose') === false && strpos($wz, '🗑 삭제') === false);
ok('화면: 장비·로그 보관함에는 장비 삭제·파기 버튼이 없음 (복원과 수정만)', strpos($ljs, 'data-lrm') === false && strpos($ljs, 'removeEquipment') === false && strpos($ljs, '/dispose') === false && strpos($ljs, '/purge') === false && strpos($ljs, 'data-lrs') !== false);
ok('화면: 파기와 완전 삭제는 장비 등록 현황에만 (이름을 적어야 지움)', strpos($cjs, 'data-dsp="${e.id}"') !== false && strpos($cjs, 'function purgeEquipment') !== false && strpos($cjs, 'id="pg-n"') !== false && strpos($cjs, 'function removeEquipment') === false && substr_count($cjs . $wz . $ljs, 'or_dispose') === 0);

section('점검 시작에서 점검 회사 고르기 · 직접 적기 (2026-12-10 "점검회사를 선택하거나 기입할 수 있게")');
$nv0 = (int)$pdo->query("SELECT COUNT(*) FROM mrs_vendor")->fetchColumn();
$rv = post('reports', ['customer_id' => $cS, 'report_type' => 'regular', 'equipment_ids' => [$qa2], 'vendor_name' => '  한빛점검서비스 '], 'eng1'); $RV = (int)$rv[1]['id'];
$vid = (int)$pdo->query("SELECT id FROM mrs_vendor WHERE name='한빛점검서비스'")->fetchColumn();
ok('직접 적은 회사 이름으로 보고서가 만들어지고 제출 회사 목록에 올라감', $rv[0] === 200 && $rv[1]['vendor']['name'] === '한빛점검서비스' && $rv[1]['vendor']['other'] === true && $vid > 0 && (int)$rv[1]['vendor']['sel'] === $vid && (int)$pdo->query("SELECT COUNT(*) FROM mrs_vendor")->fetchColumn() === $nv0 + 1, $rv[1]['vendor'] ?? detail($rv));
$rv2 = post('reports', ['customer_id' => $cS, 'report_type' => 'special', 'equipment_ids' => [$qa2], 'vendor_name' => '한빛점검서비스'], 'eng1');
ok('같은 이름을 다시 적으면 있는 회사를 씀 (두 번 올리지 않음)', (int)$rv2[1]['vendor']['sel'] === $vid && (int)$pdo->query("SELECT COUNT(*) FROM mrs_vendor")->fetchColumn() === $nv0 + 1);
$rv3 = post('reports', ['customer_id' => $cS, 'report_type' => 'special', 'equipment_ids' => [$qa2], 'vendor_id' => $vid], 'eng1'); $rv4 = post('reports', ['customer_id' => $cS, 'report_type' => 'special', 'equipment_ids' => [$qa2], 'vendor_id' => 0], 'eng1'); $rv5 = post('reports', ['customer_id' => $cS, 'report_type' => 'special', 'equipment_ids' => [$qa2]], 'eng1');
ok('목록에서 고르면 그 회사, 자사를 고르면 자사, 안 고르면 고객 기본을 따름', $rv3[1]['vendor']['name'] === '한빛점검서비스' && $rv4[1]['vendor']['sel'] === 0 && $rv4[1]['vendor']['other'] === false && $rv5[1]['vendor']['sel'] === null, [$rv3[1]['vendor'] ?? null, $rv4[1]['vendor'] ?? null, $rv5[1]['vendor'] ?? null]);
ok('없는 회사 번호로는 만들지 않음', post('reports', ['customer_id' => $cS, 'report_type' => 'special', 'equipment_ids' => [$qa2], 'vendor_id' => 99999], 'eng1')[0] >= 400);
$R5v = (int)$rv5[1]['id']; $pv = put("reports/$R5v/vendor", ['vendor_name' => '새로적은점검회사'], 'eng1');
ok('만든 보고서에서도 회사 이름을 직접 적어 바꿀 수 있음', $pv[0] === 200 && $pv[1]['vendor']['name'] === '새로적은점검회사' && (int)$pdo->query("SELECT COUNT(*) FROM mrs_vendor")->fetchColumn() === $nv0 + 2, detail($pv));
ok('예전처럼 번호로 바꾸거나 고객 기본으로 되돌리는 것도 그대로', put("reports/$R5v/vendor", ['vendor_id' => $vid], 'eng1')[1]['vendor']['name'] === '한빛점검서비스' && put("reports/$R5v/vendor", ['vendor_id' => null], 'eng1')[1]['vendor']['sel'] === null);
ok('조회 권한만 있으면 점검 회사를 바꾸지 못함', put("reports/$R5v/vendor", ['vendor_name' => '몰래'], 'view1')[0] === 403 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_vendor WHERE name='몰래'")->fetchColumn() === 0);
ok('화면: 점검 시작 4단계에 점검 회사 고르기와 직접 적기 칸', strpos($wz, 'id="wz-vd"') !== false && strpos($wz, 'id="wz-vdn"') !== false && strpos($wz, '＋ 직접 적기…') !== false && strpos($wz, 'vendor_name: W.vdName') !== false && strpos($cjs, '<option value="new">＋ 직접 적기…</option>') !== false);

section('깜빡임 · 버튼 크기와 색 · 보관함 고객 찾기 · 출력 (2026-12-10)');
$nav = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/nav.js'); $css = (string)file_get_contents(__DIR__ . '/../../mrs/assets/app.css'); $core = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/core.js');
$wjs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/worklog.js'); $ijs = (string)file_get_contents(__DIR__ . '/../../mrs/assets/js/incident.js');
ok('깜빡임: 떠오르는 움직임은 다른 화면으로 옮길 때(#view.enter)만, 화면 안에서 다시 그릴 때는 없음', strpos($css, '#view.enter > .card') !== false && !preg_match('/^\s*#view > \.card[^{]*\{ animation: rise-in/m', $css) && strpos($nav, 'view.classList.add("enter")') !== false && strpos($nav, 'if (!moved) return;') !== false);
ok('깜빡임: 화면을 옮길 때 앞 화면을 그대로 두었다가 바꿈 (빈 틀은 처음에만)', strpos($nav, 'view.appendChild(n.cloneNode(true))') !== false && strpos($nav, 'view.classList.add("stale")') !== false && strpos($nav, 'view.style.animation = "none"') === false);
ok('분류 버튼: 점검 줄도 같은 여섯 칸 격자, 모두 옅은 회색이고 고르면 남색 (분류마다 다른 색 아님)', strpos($css, '.wl-kinds2 { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr));') !== false && strpos($css, '.wl-pick[class*="wlp-"] { background: rgba(110,120,135,.12);') !== false && strpos($css, '.wl-pick[class*="wlp-"].on { background: var(--navy);') !== false && substr_count($css, '.wl-pick.wlp-') === 0 && substr_count($wjs, 'class="wl-pick wlp-${k} ') === 2);
ok('보관함: 고객 찾기 칸과 고르는 목록이 나란히', strpos($ljs, 'id="lc-q"') !== false && strpos($ljs, 'id="lc"') !== false && strpos($ljs, 'data-lcp="${x.id}"') !== false);
ok('보관함: 장비 줄마다 지원 기록 출력 (일·월·년·기간)', strpos($ljs, 'data-eqprt="${e.id}"') !== false && strpos($wjs, 'function eqWorklogPrint') !== false && strpos($wjs, '["day", "일"], ["month", "월"], ["year", "년"], ["range", "기간"]') !== false);
ok('출력: 기록 조회·통계·지원 건 목록·지원 건 상세·미해결에 출력 버튼', strpos($wjs, 'id="wf-print"') !== false && strpos($wjs, 'id="ws-print"') !== false && strpos($ijs, 'id="inc-print"') !== false && strpos($ijs, 'id="in-print"') !== false && strpos($ijs, 'id="od-print"') !== false && strpos($core, 'function mrsPrint(') !== false && strpos($core, '내부용') !== false);
$d1 = date('Y-m-d'); $pr = get("worklog?equipment_id=$qa2&from=$d1&to=$d1&per=200", 'eng1')[1]; $pr0 = get("worklog?equipment_id=$qa2&from=2001-01-01&to=2001-12-31&per=200", 'eng1')[1];
ok('장비 지원 기록은 기간으로 좁혀 읽음 (오늘 것은 나오고 옛 기간은 0건)', $pr['total'] >= 1 && in_array($WP, array_column($pr['rows'], 'id'), true) && $pr0['total'] === 0, [$pr['total'], $pr0['total']]);

section('고객 전용 양식을 원본 모양 그대로 채우기 (2026-12-11 "기본적인 양식만 계속 만들어 내는데 양식대로 그대로 만들어")');
$r = post('customers', ['name' => '원본고객', 'address' => '서울 원본로 9', 'site' => '본사 전산실']); $cO = (int)$r[1]['id'];
$eO1 = (int)$mkEq($cO, 'OA')[1]['id']; $eO2 = (int)$mkEq($cO, 'OB')[1]['id'];
foreach ([[$eO1, 'OA'], [$eO2, 'OB']] as [$e, $n]) upload("customers/$cO/logs", ['equipment_id' => $e], "$n.txt", fx_log(['name' => $n, 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = upload('forms', ['name' => '원본 PPT 양식', 'customer_id' => $cO, 'report_type' => 'regular'], 'form.pptx', fx_form_pptx(), 'admin', 'file'); $fP = (int)($r[1]['id'] ?? 0);
ok('PPT 양식을 올리면 AI 없이 바로 [원본 그대로 채우기]로 등록됨 (오류·경고 없음)', $r[0] === 200 && $fP && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['warning'] ?? '') === '' && ($r[1]['fill']['cells'] ?? 0) >= 10 && ($r[1]['fill']['rows'] ?? 0) === 1, [$r[0], detail($r), $r[1]['fill'] ?? null, $r[1]['warning'] ?? null]);
$F = get("forms/$fP/fill", 'eng1'); $fm = []; foreach ($F[1]['blocks'] ?? [] as $b) foreach ($b['kind'] === 'p' ? [$b] : array_merge(...array_column($b['rows'], 'cells')) as $c) if (array_key_exists('map', $c)) $fm[$c['text']] = $c['map'];
ok('채울 칸을 규칙으로 찾음: 견본 고객명·날짜·모델·S/N·OS 버전 자리에 그 값이 들어가게', $F[0] === 200 && ($fm['견본고객사'] ?? '') === '{{customer_name}}' && ($fm['2026-01-28'] ?? '') === '{{inspection_date}}' && ($fm['NetApp FAS2240'] ?? '') === '{{eq1_model}}' && ($fm['941426000232'] ?? '') === '{{eq1_serial}}' && ($fm['8.1.3 7-Mode'] ?? '') === '{{eq1_os}}', $fm);
ok('목록 표(Aggregate)의 견본 줄은 실제 목록으로 바꾸게, 의견 자리에는 진단 의견이 들어가게 찾음', ($F[1]['rows'][0]['list'] ?? '') === 'aggr' && $F[1]['rows'][0]['row'] === 1 && $F[1]['rows'][0]['end'] === 2 && mb_strpos((string)($fm['[종합 판정: 견본판정문구]'] ?? ''), '{{diagnosis}}') !== false, [$F[1]['rows'] ?? null]);
ok('양식고정문구처럼 값과 상관없는 글은 건드리지 않음(채울 칸에 없음)', !isset($fm['양식고정문구 XK-77 (본 문서는 대외비입니다)']) && !isset($fm['스토리지 서비스 보고서']));
$pv = call('GET', "forms/$fP/fill/preview", null, 'admin'); ok('예시 값으로 채운 원본 양식을 바로 받아 볼 수 있음', $pv[0] === 200 && is_string($pv[1]) && strncmp($pv[1], 'PK', 2) === 0 && mb_strpos(zip_text($pv[1]), '양식고정문구 XK-77') !== false && mb_strpos(zip_text($pv[1]), '견본고객사') === false, [$pv[0], is_array($pv[1]) ? $pv[1] : strlen((string)$pv[1])]);
post("customers/$cO/forms", ['report_type' => 'regular', 'form_id' => $fP]);
$r = post('reports', ['customer_id' => $cO, 'report_type' => 'regular', 'equipment_ids' => [$eO1, $eO2]], 'eng1'); $RO = (int)($r[1]['id'] ?? 0);
$g = $mkDocs($RO, [$eO1, $eO2]); $ff = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; }));
ok('보고서를 만들면 고객 전용 양식 파일이 원본과 같은 형식(PPT) 하나로 나오고, 표준 PPT·엑셀·PDF 도 함께 나옴', $g[0] === 200 && count($ff) === 1 && $ff[0]['format'] === 'pptx' && count(array_filter($g[1]['files'], function ($x) { return $x['kind'] === 'standard'; })) === 3, [$g[0], detail($g), array_map(function ($x) { return $x['kind'] . ':' . $x['format']; }, $g[1]['files'] ?? [])]);
$ob = $ff ? file_bytes($RO, $ff[0]['id'], 'eng1') : ''; $ot = squash(zip_text($ob)); $s1 = (string)zip_part($ob, 'ppt/slides/slide1.xml'); $names = zip_names($ob);
ok('원본의 고정 글·그림 파일은 그대로 남음 (모양을 새로 그리지 않음)', mb_strpos($ot, '양식고정문구 XK-77 (본 문서는 대외비입니다)') !== false && zip_part($ob, 'ppt/media/logo_keep.bin') === 'LOGO-BYTES-고객로고-그대로' && strpos($s1, 'srgbClr val="1F4E79"') !== false, mb_substr($ot, 0, 200));
ok('견본 값은 사라지고 실제 값이 들어감: 고객명·점검일·모델·S/N(로그)·OS 버전(로그)', mb_strpos($ot, '견본고객사') === false && mb_strpos($ot, 'NetApp FAS2240') === false && mb_strpos($ot, '941426000232') === false && mb_strpos($ot, 'Customer 원본고객') !== false && mb_strpos($ot, 'Model FAS2720') !== false && mb_strpos($ot, '952200000111 / 952200000222') !== false && mb_strpos($ot, 'ONTAP Ver 9.13.1P10') !== false && mb_strpos($ot, 'Location 본사 전산실') !== false, mb_substr($ot, 0, 400));
ok('목록 표: 견본 2줄 대신 로그의 Aggregate 3줄 (줄 수가 달라도 줄을 늘림)', mb_strpos($ot, 'sampleaggr') === false && mb_strpos($ot, 'OA-01 aggr0_OA_01 3.1 TB 2.9 TB 95% 154 GB') !== false && mb_strpos($ot, 'OA-01 aggr1 100.0 TB 60.0 TB 60% 40.0 TB') !== false && substr_count($s1, '<a:tr ') === 3 + 4 + 2 + 2, [substr_count($s1, '<a:tr '), mb_substr($ot, 200, 300)]);
ok('장비 칸이 한 벌인 양식에 장비 2대: 그 장을 장비마다 복사 (둘째 장에는 둘째 장비 값)', in_array('ppt/slides/slide2.xml', $names, true) && mb_strpos(squash(zip_text(fx_zip(['a.xml' => (string)zip_part($ob, 'ppt/slides/slide2.xml')]))), 'OB-01 aggr0_OB_01') !== false && mb_strpos($s1, 'aggr0_OB_01') === false && substr_count((string)zip_part($ob, 'ppt/presentation.xml'), '<p:sldId ') === count(preg_grep('#^ppt/slides/slide\d+\.xml$#', $names)), $names);
ok('진단 의견이 의견 칸에 들어가고(첫 줄은 양식의 판정 줄 모양), 견본 의견은 사라짐', mb_strpos($ot, '종합 판정:') !== false && mb_strpos($ot, '견본판정문구') === false && mb_strpos($ot, '견본의견') === false && (bool)preg_match('#srgbClr val="C00000"/></a:solidFill></a:rPr><a:t>[^<]*종합 판정#u', $s1), mb_substr($ot, 300, 300));
ok('의견이 칸보다 길면 넘친 줄은 맨 뒤에 이어지는 장으로 (겹쳐 쓰지 않음)', mb_strpos($ot, '(의견이 길어 마지막 장에 이어집니다)') !== false && mb_strpos($ot, '의견 (앞 장에서 이어짐)') !== false && count(preg_grep('#^ppt/slides/slide\d+\.xml$#', $names)) >= 3, $names);
$ys = (function () use ($s1) { preg_match_all('#<a:off x="\d+" y="(\d+)"/>#', $s1, $m); return array_map('intval', $m[1]); })();
ok('아래 도형은 늘어난 표만큼 아래로 밀림 (4줄이 된 표 바로 아래 제목이 표 끝 + 원래 간격, 위쪽은 그대로)', count($ys) >= 8 && $ys[0] === 300000 && $ys[5] - $ys[4] === 4 * 250000 + 60000 && $ys[6] - $ys[5] === 360000, $ys);
ok('육안 점검을 아직 안 했으면 □ 그대로 (추정해서 체크하지 않음)', mb_strpos($ot, 'HDD / Spare Disk □ 정상 □ 비정상') !== false);
ok('만든 파일은 깨지지 않은 XML', (function () use ($ob, $names) { foreach ($names as $n) if (preg_match('/\.(xml|rels)$/', $n)) { $d = new DOMDocument(); if (!@$d->loadXML((string)zip_part($ob, $n))) return false; } return true; })());
$vO = $visAll([$eO1, $eO2], [$eO1 => ['psu' => '비정상']]); $r = put("reports/$RO/finalize", ['visual_inspection' => $vO, 'final_comment' => '원본 양식 최종 의견'], 'eng1');
$ff2 = array_values(array_filter(get("reports/$RO", 'eng1')[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; })); $ob2 = $ff2 ? file_bytes($RO, $ff2[0]['id'], 'eng1') : ''; $t1 = squash(zip_text(fx_zip(['a.xml' => (string)zip_part($ob2, 'ppt/slides/slide1.xml')]))); $t2 = squash(zip_text(fx_zip(['a.xml' => (string)zip_part($ob2, 'ppt/slides/slide2.xml')])));
ok('최종 확정하면 육안 점검 결과가 양식의 □ 칸에 체크됨 (장비별: 첫 장비 전원 비정상, 둘째 장비 정상)', $r[0] === 200 && mb_strpos($t1, 'HDD / Spare Disk ■ 정상 □ 비정상 Power Supply □ 정상 ■ 비정상') !== false && mb_strpos($t2, 'Power Supply ■ 정상 □ 비정상') !== false, [detail($r), mb_substr($t1, 150, 250)]);
ok('최종 Comment 도 의견 칸 뒤에 이어 들어감', mb_strpos(squash(zip_text($ob2)), '원본 양식 최종 의견') !== false);
// 채울 칸 고치기 · 방식 바꾸기
$m = ['cells' => [], 'rows' => $F[1]['rows'], 'inputs' => []]; foreach ($F[1]['blocks'] as $b) foreach ($b['kind'] === 'p' ? [$b] : array_merge(...array_column($b['rows'], 'cells')) as $c) { if (array_key_exists('map', $c)) $m['cells'][$c['id']] = $c['map']; if ($c['text'] === '견본전산실') $m['cells'][$c['id']] = '{{in.room}}'; if ($c['text'] === '스토리지 서비스 보고서') $m['cells'][$c['id']] = '{{customer_name}} 스토리지 보고서'; }
eq('엔지니어는 채울 칸을 못 고침(양식 관리 권한)', put("forms/$fP/fill", ['map' => $m], 'eng1')[0], 403);
$r = put("forms/$fP/fill", ['map' => $m]); $sp = get("forms/$fP")[1]['spec'];
ok('채울 칸을 고쳐 저장: 글자와 값을 섞어 쓸 수 있고, {{in.키}} 는 작성 시 입력 칸으로 등록됨', $r[0] === 200 && in_array('room', array_column($sp['inputs'] ?? [], 'key'), true), [detail($r), $sp['inputs'] ?? null]);
$pv = call('GET', "forms/$fP/fill/preview?sample=1", null, 'admin'); ok('고친 칸이 결과에 반영됨', is_string($pv[1]) && (bool)preg_match('/\S+ 스토리지 보고서/u', squash(zip_text($pv[1]))) && mb_strpos(zip_text($pv[1]), '스토리지 서비스 보고서') === false);
$r = post("forms/$fP/fill/guess", []); ok('[규칙으로 다시 찾기]는 처음 찾은 대로 되돌림', $r[0] === 200 && $r[1]['stats']['cells'] === $F[1]['stats']['cells'] && $r[1]['stats']['rows'] === 1, $r[1]['stats'] ?? detail($r));
$r = post("forms/$fP/copy", []); $fPc = (int)($r[1]['id'] ?? 0); $pv = call('GET', "forms/$fPc/fill/preview", null, 'admin');
ok('양식을 복사하면 원본 파일과 채울 칸도 같이 복사됨', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && is_string($pv[1]) && strncmp($pv[1], 'PK', 2) === 0, [detail($r), $r[1]['fill_mode'] ?? null]); del("forms/$fPc");
$r = put("forms/$fP/fill", ['mode' => 'rebuild']); $rb = post('reports', ['customer_id' => $cO, 'report_type' => 'regular', 'equipment_ids' => [$eO1]], 'eng1'); $RO2 = (int)$rb[1]['id']; $g = $mkDocs($RO2, [$eO1]);
ok('[MRS 모양으로 다시 그리기]로 바꾸면 예전처럼 MRS 가 그린 PPT·엑셀·PDF 가 나옴', $r[0] === 200 && $r[1]['mode'] === 'rebuild' && count(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; })) === 3, array_map(function ($x) { return $x['kind'] . ':' . $x['format']; }, $g[1]['files'] ?? []));
ok('다시 [원본 그대로]로 되돌릴 수 있음', put("forms/$fP/fill", ['mode' => 'original'])[1]['mode'] === 'original'); del("reports/$RO2");
// 워드 · 엑셀 양식
$r = upload('forms', ['name' => '원본 워드 양식', 'customer_id' => $cO, 'report_type' => 'special'], 'form.docx', fx_form_docx(), 'admin', 'file'); $fD = (int)($r[1]['id'] ?? 0);
ok('워드 양식도 원본 그대로 채우기로 등록', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['fill']['cells'] ?? 0) >= 4, [detail($r), $r[1]['fill'] ?? null]);
post("customers/$cO/forms", ['report_type' => 'special', 'form_id' => $fD]); $RD = (int)post('reports', ['customer_id' => $cO, 'report_type' => 'special', 'equipment_ids' => [$eO1]], 'eng1')[1]['id']; $g = $mkDocs($RD, [$eO1]);
$fd = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; })); $dt = $fd ? squash(zip_text(file_bytes($RD, $fd[0]['id'], 'eng1'))) : '';
ok('워드 양식 결과: 워드 파일 그대로, 고정 글 유지, 고객명·날짜(년 월 일 꼴)·모델·S/N 이 들어가고 문제점 표는 진단 결과로', count($fd) === 1 && $fd[0]['format'] === 'docx' && mb_strpos($dt, '워드고정문구 WD-55') !== false && mb_strpos($dt, '고객사 원본고객') !== false && mb_strpos($dt, '2026년 12월 01일') !== false && mb_strpos($dt, '모델명 FAS2720') !== false && mb_strpos($dt, '견본문제점') === false && mb_strpos($dt, '견본고객사') === false, mb_substr($dt, 0, 300));
$r = upload('forms', ['name' => '원본 엑셀 양식', 'customer_id' => $cO, 'report_type' => 'special'], 'form.xlsx', fx_form_xlsx(), 'admin', 'file'); $fX = (int)($r[1]['id'] ?? 0);
ok('엑셀 양식도 원본 그대로 채우기로 등록 (목록 표의 견본 2줄을 한 묶음으로 찾음)', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['fill']['rows'] ?? 0) === 1, [detail($r), $r[1]['fill'] ?? null]);
post("customers/$cO/forms", ['report_type' => 'special', 'form_id' => $fX]); $RX = (int)post('reports', ['customer_id' => $cO, 'report_type' => 'special', 'equipment_ids' => [$eO1]], 'eng1')[1]['id']; $g = $mkDocs($RX, [$eO1]);
$fx = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; })); $xb = $fx ? file_bytes($RX, $fx[0]['id'], 'eng1') : ''; $xs = (string)zip_part($xb, 'xl/worksheets/sheet1.xml'); $xt = squash(html_entity_decode(strip_tags(str_replace(['</c>', '</row>'], ' ', $xs))));
ok('엑셀 양식 결과: 엑셀 파일 그대로, 값이 들어가고, 목록이 견본 2줄에서 3줄로 늘어난 만큼 아래 고정 글의 줄 번호가 밀림(10 → 11)', count($fx) === 1 && $fx[0]['format'] === 'xlsx' && mb_strpos($xt, '원본고객') !== false && mb_strpos($xt, 'aggr0_OA_01 3.1 TB 2.9 TB 154 GB 95%') !== false && (bool)preg_match('#<row r="(\d+)"[^>]*>\s*<c r="A\1"[^>]*t="s"#', substr($xs, (int)strrpos($xs, '<row ')), $mm) && (int)$mm[1] === 11, [mb_substr($xt, 0, 200), $mm ?? null]);
$pv = [200, $xb];
ok('엑셀: 바뀐 칸의 견본 글이 파일 안 어디에도 남지 않음 (다른 고객 견본이 새지 않게)', is_string($pv[1]) && mb_strpos(zip_text($pv[1]), '견본고객사') === false && mb_strpos(zip_text($pv[1]), 'sampleaggr') === false && mb_strpos(zip_text($pv[1]), '엑셀고정문구 XL-33') !== false);
$r = upload('forms', ['name' => '원본 없이 다시 그리기', 'customer_id' => $cO, 'use_ai' => '0', 'fill' => 'rebuild'], 'form.pptx', fx_form_pptx(), 'admin', 'file');
ok('등록할 때 [MRS 모양으로 다시 그리기]를 고르면 예전 방식으로 등록됨', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'rebuild' && empty($r[1]['fill']), [detail($r), $r[1]['fill_mode'] ?? null]); del('forms/' . (int)$r[1]['id']);
ok('원본 파일이 없는 양식(기본 설계)은 원본 그대로 채우기를 켤 수 없음', put("forms/$fmId/fill", ['mode' => 'original'])[0] === 400 && get("forms/$fmId")[1]['fill_mode'] === 'rebuild');
section('PDF 양식도 그대로: 구조를 읽어 PPT·엑셀·PDF 로 다시 만듦 (2026-12-11 "어떠한 형태의 고객양식을 넣어도 그대로 생성", "원본그림으로 하면 안되고", "MRS 고객양식등록에 내장되게 엔진화")');
$r = post('customers', ['name' => '견본고객사', 'address' => '서울 피디에프로 3', 'site' => '본사 전산실']); $cF = (int)$r[1]['id']; $sl = get("customers/$cF/sites")[1]; $sF = (int)(($sl['sites'] ?? $sl)[0]['id'] ?? 0);
$eF1 = (int)$mkEq($cF, 'PA', ['serial' => 'SN700001'])[1]['id']; $eF2 = (int)$mkEq($cF, 'PB', ['serial' => 'SN-OTHER-9'])[1]['id'];
foreach ([[$eF1, 'PA'], [$eF2, 'PB']] as [$e, $n]) upload("customers/$cF/logs", ['equipment_id' => $e], "$n.txt", fx_log(['name' => $n, 'date' => 'Tue Dec  1 10:00:00 2026']));
$fxPdf = fx_form_pdf(); $t0 = microtime(true);
$r = upload('forms', ['name' => 'PDF 고객 양식', 'customer_id' => $cF, 'report_type' => 'regular'], 'form.pdf', $fxPdf, 'admin', 'file'); $fF = (int)($r[1]['id'] ?? 0);
ok('PDF 양식을 올리면 AI 없이 바로 [원본 그대로]로 등록됨 (오류·경고 없음, 5초 안)', $r[0] === 200 && $fF && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['warning'] ?? '') === '' && ($r[1]['fill']['pages'] ?? 0) === 4 && microtime(true) - $t0 < 5, [$r[0], detail($r), $r[1]['fill'] ?? null, $r[1]['warning'] ?? null]);
$F = get("forms/$fF/fill", 'eng1'); $fm = []; foreach ($F[1]['blocks'] ?? [] as $b) foreach ($b['kind'] === 'p' ? [$b] : array_merge(...array_column($b['rows'], 'cells')) as $c) if (array_key_exists('map', $c)) $fm[$c['text']] = $c['map'];
ok('PDF 의 표·칸을 읽어 채울 칸을 찾음: 모델명·호스트 네임·시리얼·OS 버전 (첫 장비 쪽을 본으로)', $F[0] === 200 && ($F[1]['ext'] ?? '') === 'pdf' && ($fm['PDMODEL-A'] ?? '') === '{{eq1_model}}' && ($fm['pdhost-01'] ?? '') === '{{eq1_name}}' && ($fm['SN700001'] ?? '') === '{{eq1_serial}}' && ($fm['9.1P1'] ?? '') === '{{eq1_os}}' && !isset($fm['PDMODEL-B']), $fm);
ok('점검 사항 칸(전압·온도·파워서플라이·디스크 상태)은 상태 값 자리로 찾음', count(array_filter($fm, function ($v) { return is_string($v) && (bool)preg_match('/^\{\{eq1_st\.(volt|temp|psu|disk)\}\}$/', $v); })) >= 1 && in_array('{{eq1_st.psu}}', array_map(function ($c) { return $c['map'] ?? null; }, array_merge(...array_map(function ($b) { return $b['kind'] === 'p' ? [] : array_merge(...array_column($b['rows'], 'cells')); }, $F[1]['blocks']))), true));
ok('로그에 없는 칸(CPU·Memory)은 보고서 작성 때 장비별로 적는 칸으로, 장비별 의견 칸은 그 장비의 진단 내용으로', ($fm['1.7 GHz'] ?? '') === '{{eq.in.cpu}}' && ($fm['64 GB'] ?? '') === '{{eq.in.memory}}' && ($fm['견본의견: 특이 사항 없음'] ?? '') === '{{eq.findings}}' && ($r[1]['fill']['inputs'] ?? 0) === 2, [$fm, $F[1]['inputs'] ?? null]);
$kinds = array_column($F[1]['rows'] ?? [], 'list');
ok('목록 표를 종류별로 찾음: 점검 이력·AGGR 목록·작성 시 입력 표(LUN 현황)', in_array('history', $kinds, true) && in_array('aggr', $kinds, true) && in_array('extra', $kinds, true) && isset($F[1]['lists']['history'], $F[1]['row_keys']['history']['row.date']), $F[1]['rows'] ?? null);
// 점검 이력: 양식에 적힌 지난 줄을 대장으로
$sl = get("customers/$cF/sites")[1]; $sF = (int)(($sl['sites'] ?? $sl)[0]['id'] ?? 0); $hF = get("sites/$sF/history")[1]['rows'] ?? []; // 대장(사이트)이 없던 고객이면 등록할 때 '기본' 대장이 생김
ok('"점검이력도 스캔하여 과거데이타 입력되게": 양식에 적힌 지난 점검 3줄이 그 고객의 점검 이력 대장에 들어감 (날짜·작업자·내용)', ($r[1]['fill']['history'] ?? 0) === 3 && count($hF) === 3 && in_array('김견본', array_column($hF, 'engineer'), true) && in_array('견본 정기점검 다', array_column($hF, 'note'), true), [$r[1]['fill'] ?? null, $hF]);
$r2 = upload('forms', ['name' => 'PDF 고객 양식 다시', 'customer_id' => $cF, 'report_type' => 'special'], 'form.pdf', $fxPdf, 'admin', 'file');
ok('같은 양식을 또 올려도 이력이 두 번 들어가지 않음', $r2[0] === 200 && ($r2[1]['fill']['history'] ?? -1) === 0 && count(get("sites/$sF/history")[1]['rows'] ?? []) === 3, $r2[1]['fill'] ?? detail($r2)); del('forms/' . (int)($r2[1]['id'] ?? 0));
$r = post("sites/$sF/history", ['date' => date('Y-m-d', strtotime('-40 days')), 'kind' => '정기점검', 'engineer' => '추가작업자', 'target' => '스토리지', 'note' => '직접 추가한 점검'], 'eng1');
ok('"추가로 입력하든지 수정하든지": 대장에 줄을 더하고 고칠 수 있음', $r[0] === 200 && put('history/' . (int)$hF[0]['id'], ['date' => $hF[0]['date'], 'kind' => $hF[0]['kind'], 'engineer' => '고친작업자', 'target' => '스토리지', 'note' => $hF[0]['note']], 'eng1')[0] === 200, detail($r));
// 미리보기
$pv = call('GET', "forms/$fF/fill/preview", null, 'admin'); $pt = pdf_words($pv[1]);
ok('예시 값으로 채운 PDF 를 바로 받아 볼 수 있음 (고정 글은 그대로, 견본 값은 사라짐)', $pv[0] === 200 && mb_strpos($pt, '양식고정문구 PD-55 점검 보고서') !== false && mb_strpos($pt, 'PDMODEL-A') === false && mb_strpos($pt, 'sampleaggr') === false, [$pv[0], mb_substr($pt, 0, 300)]);
$pp = call('GET', "forms/$fF/fill/preview?fmt=pptx", null, 'admin'); $px = call('GET', "forms/$fF/fill/preview?fmt=xlsx", null, 'admin');
ok('PDF 양식의 미리보기를 PPT·엑셀로도 받을 수 있음', is_string($pp[1]) && is_string($px[1]) && in_array('ppt/slides/slide4.xml', zip_names($pp[1]), true) && in_array('xl/worksheets/sheet4.xml', zip_names($px[1]), true), [$pp[0], $px[0]]);
// 보고서
post("customers/$cF/forms", ['report_type' => 'regular', 'form_id' => $fF]);
$r = post('reports', ['customer_id' => $cF, 'report_type' => 'regular', 'equipment_ids' => [$eF1, $eF2]], 'eng1'); $RF = (int)($r[1]['id'] ?? 0); $xF = get("reports/$RF", 'eng1')[1]; $fi = [];
foreach ($xF['form_inputs']['eq'] ?? [] as $i) $fi[$i['key'] . '@' . $i['eq_id']] = $i['value'];
ok('견본 값은 시리얼이 같은 장비에만 처음 값으로 들어가고, 다른 장비는 빈칸 (추정하지 않음)', ($fi["cpu@$eF1"] ?? null) === '1.7 GHz' && ($fi["memory@$eF1"] ?? null) === '64 GB' && ($fi["cpu@$eF2"] ?? null) === '' && ($fi["memory@$eF2"] ?? null) === '', $fi);
$g = $mkDocs($RF, [$eF1, $eF2]); $ff = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; })); $fmts = array_column($ff, 'format'); sort($fmts);
ok('"PPT,엑셀,PDF 속성을 반영하여 생성": 양식 모양의 PPT·엑셀·PDF 세 파일이 나오고, 표준 3종도 함께 나옴 (경고 없음)', $g[0] === 200 && $fmts === ['pdf', 'pptx', 'xlsx'] && count(array_filter($g[1]['files'], function ($x) { return $x['kind'] === 'standard'; })) === 3 && empty($g[1]['warnings']), [$g[0], detail($g), $fmts, $g[1]['warnings'] ?? null]);
$byF = []; foreach ($ff as $x) $byF[$x['format']] = file_bytes($RF, $x['id'], 'eng1'); $wt = pdf_words($byF['pdf'] ?? ''); $pg = preg_split('/<쪽\d+>/u', $wt); // $pg[1] = 1쪽
ok('PDF 결과: 원본의 고정 글·쪽 틀은 그대로, 고객명은 실제 고객명으로', mb_strpos($wt, '정기점검 보고서') !== false && mb_strpos($wt, '[견본고객사]') !== false && substr_count($wt, '양식고정문구 PD-55 점검 보고서') >= 4, mb_substr($wt, 0, 200));
ok('장비 쪽이 장비 수만큼 되풀이되고 값은 로그에서 (모델·호스트·시리얼·OS·AGGR 목록), 견본 값은 남지 않음', count($pg) >= 6 && mb_strpos($pg[3], 'FAS2720') !== false && mb_strpos($pg[3], 'aggr0_PA_01') !== false && mb_strpos($pg[4], 'aggr0_PB_01') !== false && mb_strpos($pg[3], 'aggr0_PB_01') === false && mb_strpos($pg[3], '952200000111') !== false && mb_strpos($wt, 'PDMODEL') === false && mb_strpos($wt, 'pdhost') === false && mb_strpos($wt, 'sampleaggr') === false && mb_strpos($wt, '9.1P1') === false, [count($pg), mb_substr($pg[3] ?? '', 0, 400)]);
ok('작성 시 입력 칸·표: 시리얼이 같은 첫 장비 쪽에만 견본 값(CPU·LUN 표), 둘째 장비 쪽은 빈칸', mb_strpos($pg[3], '1.7 GHz') !== false && mb_strpos($pg[3], '/vol/pd_a/lun1') !== false && mb_strpos($pg[4], '1.7 GHz') === false && mb_strpos($pg[4], '/vol/pd') === false && mb_strpos($wt, '2.1 GHz') === false && mb_strpos($wt, '/vol/pd_b') === false, mb_substr($pg[4] ?? '', 0, 400));
ok('점검 이력 쪽: 대장의 지난 줄(고친 작업자·직접 추가한 줄 포함) 뒤에 이번 점검 줄이 붙음', mb_strpos($pg[2], '고친작업자') !== false && mb_strpos($pg[2], '추가작업자') !== false && mb_strpos($pg[2], '직접 추가한 점검') !== false && mb_strpos($pg[2], '견본 정기점검 다') !== false && mb_strpos($pg[2], (string)$xF['inspection_date']) !== false && mb_strpos($pg[2], '확인자') !== false, $pg[2] ?? '');
ok('장비별 의견 칸에는 견본 의견 대신 그 장비의 진단 내용, 종합 진단은 맨 뒤 [종합 의견] 쪽에', mb_strpos($wt, '견본의견') === false && mb_strpos((string)end($pg), '종합 의견') !== false && mb_strpos((string)end($pg), '종합 판정') !== false, mb_substr((string)end($pg), 0, 300));
ok('"원본그림으로 하면 안되고": PDF 는 그림을 깔지 않고 글자·선으로 그림 (그림 개체 없음, 글자를 읽을 수 있음)', strpos($byF['pdf'], '/Subtype /Image') === false && strpos($byF['pdf'], '/Subtype/Image') === false && mb_strlen($wt) > 500);
$pn = zip_names($byF['pptx'] ?? ''); $ps = (string)zip_part($byF['pptx'] ?? '', 'ppt/slides/slide3.xml'); $pT = squash(zip_text($byF['pptx'] ?? ''));
ok('PPT 결과: 쪽마다 한 장, 표는 진짜 표(고칠 수 있는 칸), 바탕 그림 없음, 값이 들어 있음', count(preg_grep('#^ppt/slides/slide\d+\.xml$#', $pn)) === count($pg) - 1 && substr_count($ps, '<a:tbl>') === 5 && strpos($ps, '<p:pic>') === false && !preg_grep('#^ppt/media/(?!mrs_qr\.png$)#', $pn) && mb_strpos($pT, 'aggr0_PA_01') !== false && mb_strpos($pT, 'PDMODEL') === false && strpos($ps, 'C6D9F1') !== false, [count($pn), substr_count($ps, '<a:tbl>')]);
$xn = zip_names($byF['xlsx'] ?? ''); $xT = squash(zip_text($byF['xlsx'] ?? '')); $x3 = (string)zip_part($byF['xlsx'] ?? '', 'xl/worksheets/sheet3.xml');
ok('엑셀 결과: 쪽마다 시트 하나, 칸 병합·값이 들어 있고 그림 없음', count(preg_grep('#^xl/worksheets/sheet\d+\.xml$#', $xn)) === count($pg) - 1 && strpos($x3, '<mergeCell ') !== false && mb_strpos($xT, 'aggr0_PA_01') !== false && mb_strpos($xT, '양식고정문구 PD-55') !== false && mb_strpos($xT, 'PDMODEL') === false && !preg_grep('#^xl/(media|drawings)/(?!(mrs_qr\.png|mrs_qr_drawing\.xml|_rels/mrs_qr_drawing\.xml\.rels)$)#', $xn), [count($xn), mb_substr($xT, 0, 200)]);
ok('만든 PPT·엑셀은 깨지지 않은 XML', (function () use ($byF) { foreach (['pptx', 'xlsx'] as $k) foreach (zip_names($byF[$k]) as $n) if (preg_match('/\.(xml|rels)$/', $n)) { $d = new DOMDocument(); if (!@$d->loadXML((string)zip_part($byF[$k], $n))) return false; } return true; })());
$stRow = function ($t) { return preg_match('/파워서플라이 (\S+) 디스크 상태 (\S+)/u', $t, $m) ? [$m[1], $m[2]] : null; };
$vF = $visAll([$eF1, $eF2], [$eF1 => ['psu' => '비정상']]); $r = put("reports/$RF/finalize", ['visual_inspection' => $vF, 'final_comment' => 'PDF 양식 최종 의견'], 'eng1');
$ff2 = array_values(array_filter(get("reports/$RF", 'eng1')[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form' && $x['format'] === 'pdf'; })); $w2 = pdf_words($ff2 ? file_bytes($RF, $ff2[0]['id'], 'eng1') : ''); $pg2 = preg_split('/<쪽\d+>/u', $w2);
ok('최종 확정하면 육안 점검에서 고른 값이 점검 사항 칸에 (첫 장비 파워서플라이 비정상, 둘째 장비 정상), 최종 Comment 는 종합 의견 쪽에', $r[0] === 200 && $stRow($pg2[3] ?? '') === ['비정상', '정상'] && $stRow($pg2[4] ?? '') === ['정상', '정상'] && mb_strpos((string)end($pg2), 'PDF 양식 최종 의견') !== false, [detail($r), $stRow($pg2[3] ?? ''), $stRow($pg2[4] ?? '')]);
// 채울 칸 고치기
$m = ['cells' => [], 'rows' => $F[1]['rows'], 'inputs' => (array)$F[1]['inputs']]; foreach ($F[1]['blocks'] as $b) foreach ($b['kind'] === 'p' ? [$b] : array_merge(...array_column($b['rows'], 'cells')) as $c) if (array_key_exists('map', $c)) $m['cells'][$c['id']] = $c['map'];
$r = put("forms/$fF/fill", ['map' => $m]); $pv = call('GET', "forms/$fF/fill/preview", null, 'admin'); $pt2 = pdf_words($pv[1]);
ok('채울 칸을 화면에서 저장해도 장비별 쪽 묶음·견본 값 정보가 지워지지 않음 (미리보기가 전과 같음)', $r[0] === 200 && $r[1]['stats']['rows'] === count($F[1]['rows']) && $pt2 === $pt, [detail($r), mb_substr($pt2, 0, 200)]);
$r = post("forms/$fF/fill/guess", []); ok('[규칙으로 다시 찾기]도 PDF 양식에서 됨', $r[0] === 200 && $r[1]['stats']['cells'] === $F[1]['stats']['cells'] && $r[1]['stats']['rows'] === $F[1]['stats']['rows'], $r[1]['stats'] ?? detail($r));
$r = put("forms/$fF/fill", ['mode' => 'rebuild']); ok('PDF 양식도 [MRS 모양으로 다시 그리기]로 바꿨다가 되돌릴 수 있음', $r[0] === 200 && $r[1]['mode'] === 'rebuild' && put("forms/$fF/fill", ['mode' => 'original'])[1]['mode'] === 'original');
$r = upload('forms', ['name' => '스캔 PDF 양식', 'customer_id' => $cF, 'use_ai' => '0'], 'scan.pdf', fx_scan_pdf(), 'admin', 'file');
ok('글자 정보가 없는 PDF(스캔본)는 오류 없이 예전 방식(다시 그리기)으로 등록되고 그렇게 알려 줌', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'rebuild' && mb_strpos((string)($r[1]['warning'] ?? ''), '스캔') !== false, [$r[0], detail($r), $r[1]['fill_mode'] ?? null, $r[1]['warning'] ?? null]);
ok('PHP 만으로 동작 (외부 프로그램을 부르지 않음: 운영 호스팅에 LibreOffice·poppler 없음)', !preg_match('/\b(exec|shell_exec|proc_open|passthru|system|popen)\s*\(/', (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/layout_form.php') . (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/pdf_read.php')));
hasnt('서버 기록에 PHP 경고·오류가 없음 (양식 등록·생성 과정)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined array key');

section('① 로그 값으로 고객 양식 채우기: CPU·디스크 사용률·Network 구성·FC·노드별 사용률 (2026-12-11 "값은 로그나 성능로그등의 자료에서 감지하여 채울수 있도록", "진행해줘")');
$r = post('customers', ['name' => '로그값고객', 'address' => '서울 로그로 1']); $cL = (int)$r[1]['id']; $eL = (int)$mkEq($cL, 'LV', ['serial' => 'SN-LV-1'])[1]['id'];
upload("customers/$cL/logs", ['equipment_id' => $eL], 'LV.txt', fx_log(['name' => 'LV', 'date' => 'Tue Dec  1 10:00:00 2026']) . fx_lv_log('LV'));
$r = upload('forms', ['name' => '로그값 양식', 'customer_id' => $cL, 'report_type' => 'regular'], 'lvform.pdf', fx_form_pdf_lv(), 'admin', 'file'); $fL = (int)($r[1]['id'] ?? 0);
ok('양식 등록: 사용률·지연·IOPS 칸은 알아보기 쉬운 키로 장비별 입력 칸이 됨 (cpu_util · disk_util · latency · iops)', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['fill']['inputs'] ?? 0) === 7, [detail($r), $r[1]['fill'] ?? null]);
post("customers/$cL/forms", ['report_type' => 'regular', 'form_id' => $fL]);
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'regular', 'equipment_ids' => [$eL]], 'eng1'); $RL = (int)($r[1]['id'] ?? 0); $xL = get("reports/$RL", 'eng1')[1];
$li = []; foreach ($xL['form_inputs']['eq'] ?? [] as $i) $li[$i['key']] = [$i['value'], !empty($i['auto'])]; $lt = []; foreach ($xL['form_tables'] ?? [] as $t) $lt[$t['title']] = [$t['rows'], !empty($t['auto'])];
ok('CPU·디스크 사용률은 로그(sysstat -x)에서 읽어 미리 채우고 [로그] 표시 (평균과 최대)', ($li['cpu_util'] ?? null) === ['23% (최대 25%)', true] && ($li['disk_util'] ?? null) === ['15% (최대 15%)', true], $li);
ok('로그에 없는 값(지연·IOPS: 성능 파일 없음)은 빈칸, 견본 값(9 ms · 9999)을 쓰지 않음', ($li['latency'] ?? null) === ['', false] && ($li['iops'] ?? null) === ['', false], $li);
ok('Network 구성 · FC 구성 표: network interface show 와 fcp adapter show 에서 포트·IP·링크 (클러스터 내부망 169.254 는 뺌, 견본 줄은 버림)', ($lt['Network 구성 · FC 구성'][1] ?? false) && ($lt['Network 구성 · FC 구성'][0][0] ?? null) === ['e0M (LV-01)', "172.16.1.80/24\n172.16.1.81/24", '1a (LV-01)', 'UP(8Gb)'] && ($lt['Network 구성 · FC 구성'][0][1][3] ?? null) === 'DOWN' && strpos(json_encode($lt), '169.254') === false && strpos(json_encode($lt), '9.9.9.9') === false, $lt['Network 구성 · FC 구성'] ?? $lt);
ok('노드별 사용률 표: 노드 이름은 로그 그대로, CPU·디스크 평균/최대, 네트워크 수신/송신', ($lt['노드별 사용률'][0] ?? null) === [['LV-01', '23% / 25%', '15% / 15%', '8 / 16 Mb/s']], $lt['노드별 사용률'] ?? null);
$ex = ['_eq' => [$eL => []]]; foreach ($xL['form_inputs']['eq'] as $i) $ex['_eq'][$eL][$i['key']] = $i['value']; $ex['_eq'][$eL]['cpu_util'] = '30% (엔지니어 확인)';
foreach ($xL['form_tables'] as $t) $ex[$t['i']] = ['rows' => $t['rows']];
$r = put("reports/$RL/form-extra", ['extra' => $ex], 'eng1'); $li2 = []; foreach ($r[1]['form_inputs']['eq'] ?? [] as $i) $li2[$i['key']] = [$i['value'], !empty($i['auto'])];
$st = json_decode((string)$pdo->query("SELECT form_extra FROM mrs_report WHERE id=$RL")->fetchColumn(), true) ?: [];
ok('엔지니어가 고친 값은 고친 대로, 손대지 않은 로그 값은 저장하지 않고 로그를 따라감', $r[0] === 200 && ($li2['cpu_util'] ?? null) === ['30% (엔지니어 확인)', false] && ($li2['disk_util'] ?? null) === ['15% (최대 15%)', true] && array_keys((array)(($st['_eq'] ?? [])[$eL] ?? [])) === ['cpu_util'] && !array_filter(array_keys($st), function ($k) { return preg_match('/^\d/', (string)$k); }), [$li2, $st]);
$g = $mkDocs($RL, [$eL]); $fl = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form' && $x['format'] === 'pdf'; })); $wl = pdf_words($fl ? file_bytes($RL, $fl[0]['id'], 'eng1') : '');
ok('만든 양식 PDF 에 로그 값과 고친 값이 들어가고 견본 값은 남지 않음', $g[0] === 200 && mb_strpos($wl, '30% (엔지니어 확인)') !== false && mb_strpos($wl, '172.16.1.81/24') !== false && mb_strpos($wl, 'UP(8Gb)') !== false && mb_strpos($wl, '8 / 16 Mb/s') !== false && mb_strpos($wl, '9.9.9.9') === false && mb_strpos($wl, '9999') === false && mb_strpos($wl, '99%') === false, [detail($g), mb_substr($wl, 0, 600)]);
hasnt('서버 기록에 PHP 경고·오류가 없음 (로그 값 채우기)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('② 스캔·사진 양식도 원본 모양 그대로: AI 가 표·글·선의 자리를 읽어 배치로 (2026-12-11 "진행해줘", "원본그림으로 하면 안되고")');
$r = post('customers', ['name' => '사진양식고객', 'address' => '서울 사진로 2']); $cV = (int)$r[1]['id']; $eV = (int)$mkEq($cV, 'VS', ['serial' => 'SN-VS-1'])[1]['id'];
upload("customers/$cV/logs", ['equipment_id' => $eV], 'VS.txt', fx_log(['name' => 'VS', 'date' => 'Tue Dec  1 10:00:00 2026']) . fx_lv_log('VS'));
ai_reqs(); $r = upload('forms', ['name' => '사진 양식 (키 없음)', 'customer_id' => $cV], 'photo.png', fx_scan_png(), 'admin', 'file');
ok('AI 키가 없으면 사진 양식은 예전처럼 [다시 그리기]로 등록하고 왜 그런지 알려 줌, AI 로 아무것도 보내지 않음', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'rebuild' && mb_strpos((string)($r[1]['warning'] ?? ''), 'AI 키가 없어 스캔·사진 양식을 원본 모양으로 읽지 못했습니다') !== false && !ai_reqs(), [detail($r), $r[1]['warning'] ?? null]);
$fK = (int)($r[1]['id'] ?? 0); $F = get("forms/$fK/fill")[1]; ok('키가 없을 때 양식 화면: [AI 로 읽기]를 내놓지 않음', ($F['can'] ?? true) === false && ($F['vision_can'] ?? true) === false && array_key_exists('vision', $F) && $F['vision'] === null, $F);
ai_on(); ai_reply(fx_vision_json());
$r = upload('forms', ['name' => '사진 양식', 'customer_id' => $cV, 'report_type' => 'regular'], 'photo.png', fx_scan_png(), 'admin', 'file'); $fV = (int)($r[1]['id'] ?? 0); $q = ai_reqs();
ok('AI 키가 있으면 사진 양식도 [원본 그대로]로 등록: AI 가 읽은 표·글로 채울 칸을 찾고 읽지 못한 곳을 알려 줌', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['fill']['vision'] ?? 0) === 1 && ($r[1]['fill']['pages'] ?? 0) === 1 && ($r[1]['fill']['unread'] ?? []) === ['1쪽 아래 손글씨 메모'] && ($r[1]['fill']['inputs'] ?? 0) >= 7 && ($r[1]['fill']['rows'] ?? 0) === 1, [detail($r), $r[1]['fill'] ?? null]);
ok('AI 로는 사진 한 장과 설명만 보냄 (사진 그대로, 한 번)', count($q) === 1 && $q[0]['kinds'] === ['image:image/png', 'text'] && $q[0]['key'] === 'sk-ant-' && $q[0]['path'] === '/v1/messages', $q);
$F = get("forms/$fV/fill")[1]; $cells = []; foreach ($F['blocks'] as $b) foreach ($b['kind'] === 'p' ? [$b] : array_merge(...array_column($b['rows'], 'cells')) as $c) if (isset($c['map']) && is_string($c['map'])) $cells[$c['text']] = $c['map'];
ok('양식 화면: AI 가 읽은 배치라고 알리고(1쪽, 읽지 못한 곳), [AI 로 다시 읽기] 가능, PPT·엑셀·PDF 세 가지로 나옴', ($F['vision']['pages'] ?? 0) === 1 && ($F['vision']['unread'] ?? []) === ['1쪽 아래 손글씨 메모'] && !empty($F['vision_can']) && !empty($F['lf']) && $F['mode'] === 'original', [$F['vision'] ?? null, $F['vision_can'] ?? null, $F['lf'] ?? null]);
ok('사진에서 읽은 칸 옆에 넣을 값: 모델·시리얼은 장비 값, CPU·사용률·지연은 장비별 작성 시 입력 칸(로그 값이 기본), 한 쪽짜리 양식도 장비 한 대분 쪽으로 봄', ($cells['VISMODEL-X'] ?? '') === '{{eq1_model}}' && ($cells['SNVIS001'] ?? '') === '{{eq1_serial}}' && ($cells['9.9 GHz'] ?? '') === '{{eq.in.cpu}}' && ($cells['99%'] ?? '') === '{{eq.in.cpu_util}}' && ($cells['9 ms'] ?? '') === '{{eq.in.latency}}' && in_array('extra', array_column($F['rows'], 'list'), true), [$cells, array_column($F['rows'], 'list')]);
$vjf = glob($E2E['dir'] . '/mrs/data/forms/*.png.lf/vision.json'); $vj = json_decode((string)@file_get_contents($vjf[0] ?? ''), true) ?: [];
$imgs = array_values(array_filter($vj['pages'][0]['items'] ?? [], function ($it) { return $it['t'] === 'img'; })); $types = array_count_values(array_column($vj['pages'][0]['items'] ?? [], 't'));
ok('원본 사진을 바탕으로 깔지 않음: 쪽 전체 그림·서명은 버리고, 로고만 그 자리를 잘라 넣음 (표 3개는 진짜 표)', count($imgs) === 1 && $imgs[0]['w'] < 100 && ($types['tbl'] ?? 0) === 3 && ($types['line'] ?? 0) === 1 && count($vjf) === 1 && is_file(dirname($vjf[0]) . '/' . ($vj['imgs'][$imgs[0]['src'] ?? '']['f'] ?? 'none')), [$imgs, $types]);
$pv = call('GET', "forms/$fV/fill/preview", null, 'admin'); $pw = pdf_words($pv[1]); $pp = call('GET', "forms/$fV/fill/preview?fmt=pptx", null, 'admin');
ok('예시 값으로 받기: 사진 양식도 PDF(기본)·PPT 로 받아 볼 수 있음, 제목·표 글이 글자로 들어감', $pv[0] === 200 && mb_strpos($pw, '사진양식 점검 보고서') !== false && mb_strpos($pw, '1. 장비 스펙') !== false && $pp[0] === 200 && in_array('ppt/presentation.xml', zip_names($pp[1]), true), [$pv[0], mb_substr($pw, 0, 200), $pp[0]]);
post("customers/$cV/forms", ['report_type' => 'regular', 'form_id' => $fV]);
$r = post('reports', ['customer_id' => $cV, 'report_type' => 'regular', 'equipment_ids' => [$eV]], 'eng1'); $RV = (int)($r[1]['id'] ?? 0);
ai_off(); $g = $mkDocs($RV, [$eV]); ai_on(); /* 진단 조언은 규칙으로 (가짜 AI 의 답이 의견에 섞이지 않게) */ $ff = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form'; })); $fp = array_values(array_filter($ff, function ($x) { return $x['format'] === 'pdf'; }));
$wv = pdf_words($fp ? file_bytes($RV, $fp[0]['id'], 'eng1') : '');
ok('보고서: 사진 양식 모양 그대로 PPT·엑셀·PDF 세 가지가 만들어지고, 로그 값(IP·FC 링크·CPU 사용률)이 들어가며 견본 값은 남지 않음', $g[0] === 200 && count($ff) === 3 && mb_strpos($wv, '사진양식 점검 보고서') !== false && mb_strpos($wv, 'VS-01') !== false && mb_strpos($wv, 'UP(8Gb)') !== false && mb_strpos($wv, '23% (최대 25%)') !== false && mb_strpos($wv, '9.9.9.9') === false && mb_strpos($wv, '9999') === false && mb_strpos($wv, 'VISMODEL-X') === false, [detail($g), array_column($ff, 'format'), mb_substr($wv, 0, 500)]);
ai_reply(fx_vision_json('스캔양식 점검 보고서', [])); ai_reqs();
$r = upload('forms', ['name' => '스캔 PDF 양식(AI)', 'customer_id' => $cV], 'scan.pdf', fx_scan_jpg_pdf(), 'admin', 'file'); $fS = (int)($r[1]['id'] ?? 0); $q = ai_reqs();
ok('스캔 PDF(글 정보 없음)도 AI 가 읽어 [원본 그대로]: 쪽의 스캔 그림만 꺼내 보냄 (PDF 통째가 아님)', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['fill']['vision'] ?? 0) === 1 && count($q) === 1 && $q[0]['kinds'] === ['image:image/jpeg', 'text'], [detail($r), $r[1]['fill'] ?? null, $q]);
$pv = call('GET', "forms/$fS/fill/preview", null, 'admin'); ok('스캔 PDF 양식 예시 PDF: 읽은 글이 글자로 들어감 (크기는 원본 쪽 크기 A4)', $pv[0] === 200 && mb_strpos(pdf_words($pv[1]), '스캔양식 점검 보고서') !== false, $pv[0]);
ai_none(); $r = post("forms/$fV/vision", []);
ok('[AI 로 다시 읽기]가 실패하면 알려 주고, 전에 읽은 배치·로고는 그대로 둠', $r[0] >= 400 && mb_strpos(detail($r), 'AI 로 양식을 읽지 못했습니다') !== false && mb_strpos(pdf_words(call('GET', "forms/$fV/fill/preview", null, 'admin')[1]), '사진양식 점검 보고서') !== false, detail($r));
ai_reply(fx_vision_json('다시 읽은 점검 보고서', [])); $r = post("forms/$fV/vision", []);
ok('[AI 로 다시 읽기]: 새로 읽은 배치로 바뀌고 채울 칸도 다시 찾음', $r[0] === 200 && ($r[1]['vision']['unread'] ?? null) === [] && $r[1]['mode'] === 'original' && mb_strpos(pdf_words(call('GET', "forms/$fV/fill/preview", null, 'admin')[1]), '다시 읽은 점검 보고서') !== false, detail($r));
$r = post("forms/$fF/vision", []); ok('글 정보가 있는 PDF·PPT 는 AI 로 읽지 않음 (규칙으로 읽은 것을 그대로)', $r[0] === 400 && ($F2 = get("forms/$fF/fill")[1]) && empty($F2['vision_can']) && $F2['vision'] === null, detail($r));
ai_reqs(); $r = upload('forms', ['name' => 'PDF 양식(키 있음)', 'customer_id' => $cV], 'text.pdf', fx_form_pdf_lv(), 'admin', 'file');
ok('키가 있어도 글 정보가 있는 PDF 는 AI 로 보내지 않고 바로 등록', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && empty($r[1]['fill']['vision']) && !ai_reqs(), detail($r));
$r = post('customers', ['name' => 'AI끔고객', 'address' => '서울', 'ai_off' => 1]); $cO = (int)$r[1]['id']; $pdo->exec("UPDATE mrs_customer SET ai_off=1 WHERE id=$cO");
ai_reply(fx_vision_json()); $r = upload('forms', ['name' => 'AI 끈 고객 사진 양식', 'customer_id' => $cO], 'photo.png', fx_scan_png(), 'admin', 'file');
ok('AI 사용을 끈 고객의 사진 양식은 AI 로 보내지 않고 [다시 그리기]로 등록하며 그렇게 알려 줌', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'rebuild' && mb_strpos((string)($r[1]['warning'] ?? ''), 'AI 사용이 꺼져') !== false && !ai_reqs(), [detail($r), $r[1]['warning'] ?? null]);
ai_off(); ai_none();
hasnt('서버 기록에 PHP 경고·오류가 없음 (스캔·사진 양식)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');
ok('PHP 만으로 동작 (AI 읽기 모듈도 외부 프로그램을 부르지 않음)', !preg_match('/\b(exec|shell_exec|proc_open|passthru|system|popen)\s*\(/', (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/api/inc/vision_form.php')));

section('③ Memory·LUN 목록을 표준 보고서(PDF·PPT·엑셀)에도: 하드웨어 사양·LUN 현황 (2026-12-11 "진행해줘", 로그에서 확인된 값만)');
$r = post('customers', ['name' => 'LUN고객', 'address' => '서울 LUN로 3']); $cU = (int)$r[1]['id']; $eU = (int)$mkEq($cU, 'LU', ['serial' => 'SN-LU-1'])[1]['id'];
$eU0 = (int)$mkEq($cU, 'LZ', ['serial' => 'SN-LZ-1'])[1]['id'];
upload("customers/$cU/logs", ['equipment_id' => $eU], 'LU.txt', fx_log(['name' => 'LU', 'date' => 'Tue Dec  1 10:00:00 2026']) . fx_lv_log('LU'));
upload("customers/$cU/logs", ['equipment_id' => $eU0], 'LZ.txt', fx_log(['name' => 'LZ', 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = post('reports', ['customer_id' => $cU, 'report_type' => 'regular', 'equipment_ids' => [$eU]], 'eng1'); $RU = (int)($r[1]['id'] ?? 0); $it = array_column($r[1]['include']['items'] ?? [], null, 'key');
ok('포함 항목에 [하드웨어 사양]·[LUN 현황]이 있고 로그에 있으면 기본으로 켜짐', ($it['hw']['avail'] ?? false) && ($it['hw']['on'] ?? false) && ($it['lun']['avail'] ?? false) && ($it['lun']['on'] ?? false), [$it['hw'] ?? null, $it['lun'] ?? null]);
$r = $mkDocs($RU, [$eU]); $f = array_column($r[1]['files'] ?? [], null, 'format');
$qp = squash(zip_text(file_bytes($RU, $f['pptx']['id'] ?? 0))); $qx = squash(zip_text(file_bytes($RU, $f['xlsx']['id'] ?? 0)));
foreach (['PPT' => $qp, '엑셀' => $qx] as $nm => $q) ok("$nm: 하드웨어 사양(Memory 131072 MB · NVRAM 8190 MB · 2.4 GHz)과 LUN 현황(/vol/lvdata/lunA 700GB · APPGRP · offline)", mb_strpos($q, '하드웨어 사양') !== false && mb_strpos($q, '131072 MB') !== false && mb_strpos($q, '8190 MB') !== false && mb_strpos($q, 'LUN 현황') !== false && mb_strpos($q, '/vol/lvdata/lunA') !== false && mb_strpos($q, 'APPGRP') !== false && mb_strpos($q, 'offline') !== false, mb_substr($q, 0, 300));
$t = pdf_text(file_bytes($RU, $f['pdf']['id'] ?? 0));
if ($t !== null) { $q = squash($t); ok('PDF: 하드웨어 사양과 LUN 현황이 들어감', mb_strpos($q, '하드웨어 사양') !== false && mb_strpos($q, '131072 MB') !== false && mb_strpos($q, '/vol/lvdata/lunA') !== false && mb_strpos($q, 'APPGRP') !== false, mb_substr($q, 0, 400)); }
$on = array_keys(array_filter($it, function ($i) { return $i['on'] && $i['key'] !== 'hw'; }));
$r = put("reports/$RU/include", ['on' => $on], 'eng1'); $it2 = array_column($r[1]['include']['items'] ?? [], null, 'key');
$r = $mkDocs($RU, [$eU]); $f = array_column($r[1]['files'] ?? [], null, 'format'); $qx = squash(zip_text(file_bytes($RU, $f['xlsx']['id'] ?? 0))); $qp = squash(zip_text(file_bytes($RU, $f['pptx']['id'] ?? 0)));
ok('[하드웨어 사양]을 빼면 PPT·엑셀에서 빠지고 LUN 현황은 남음', !($it2['hw']['on'] ?? true) && mb_strpos($qx, '하드웨어 사양') === false && mb_strpos($qp, '하드웨어 사양') === false && mb_strpos($qx, 'LUN 현황') !== false, [$it2['hw'] ?? null]);
$r = post('reports', ['customer_id' => $cU, 'report_type' => 'regular', 'equipment_ids' => [$eU0]], 'eng1'); $RZ = (int)($r[1]['id'] ?? 0); $it = array_column($r[1]['include']['items'] ?? [], null, 'key');
$r = $mkDocs($RZ, [$eU0]); $f = array_column($r[1]['files'] ?? [], null, 'format'); $qx = squash(zip_text(file_bytes($RZ, $f['xlsx']['id'] ?? 0)));
ok('로그에 사양·LUN 이 없으면 고를 수 없고 보고서에도 빈 표를 만들지 않음 (추정 금지)', !($it['hw']['avail'] ?? true) && !($it['lun']['avail'] ?? true) && mb_strpos($qx, '하드웨어 사양') === false && mb_strpos($qx, 'LUN 현황') === false, [$it['hw'] ?? null, $it['lun'] ?? null]);
ok('고객 양식에도: 장비 스펙의 Memory·NVRAM 칸은 로그 값(131072 MB · 8190 MB), 견본 값(999 MB · 1 MB)은 남지 않음', mb_strpos($wl, '131072 MB') !== false && mb_strpos($wl, '8190 MB') !== false && mb_strpos($wl, '999 MB') === false, mb_substr($wl, 0, 500));
hasnt('서버 기록에 PHP 경고·오류가 없음 (사양·LUN)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('성능 파일 값이 고객 양식 칸으로 (2026-12-16 "안한것 다해주고": 성능 로그 값 연결을 실제 성능 파일로 확인)');
$r = post('customers', ['name' => '성능값고객', 'address' => '서울 성능로 7']); $cPF = (int)$r[1]['id']; $ePF = (int)$mkEq($cPF, 'PF', ['serial' => 'SN-PF-1'])[1]['id'];
upload("customers/$cPF/logs", ['equipment_id' => $ePF], 'PF.txt', fx_log(['name' => 'PF', 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = post("equipment/$ePF/perf", ['name' => 'perf_archive.7z', 'size' => 10, 'upload' => false]); $pid = (int)($r[1]['id'] ?? 0);
$sum = ['period' => ['from' => date('Y-m-d', strtotime('-3 days')) . ' 00:00:00', 'to' => date('Y-m-d', strtotime('-2 days')) . ' 00:00:00'], 'metrics' => [
    ['group' => 'latency', 'object' => 'volume', 'counter' => 'avg_latency', 'unit' => 'us', 'n' => 100, 'avg' => 1850, 'p95' => 4000, 'max' => 9000],
    ['group' => 'ops', 'object' => 'system', 'counter' => 'total_ops', 'unit' => '/s', 'n' => 100, 'avg' => 12345, 'p95' => 20000, 'max' => 30000],
    ['group' => 'throughput', 'object' => 'system', 'counter' => 'read_data', 'unit' => 'MB/s', 'n' => 100, 'avg' => 210.5, 'p95' => 300, 'max' => 400]]];
$r = post("perf/$pid/summary", ['summary' => $sum, 'ai' => false]);
ok('성능 아카이브 요약을 올리면 분석까지 끝남', $r[0] === 200 && in_array($r[1]['status'] ?? '', ['done', 'unreadable'], true), [detail($r), $r[1]['status'] ?? null]);
$r = upload('forms', ['name' => '성능값 양식', 'customer_id' => $cPF, 'report_type' => 'regular'], 'pfform.pdf', fx_form_pdf_lv(), 'admin', 'file'); $fPF = (int)($r[1]['id'] ?? 0);
post("customers/$cPF/forms", ['report_type' => 'regular', 'form_id' => $fPF]);
$r = post('reports', ['customer_id' => $cPF, 'report_type' => 'regular', 'equipment_ids' => [$ePF]], 'eng1'); $RPF = (int)($r[1]['id'] ?? 0);
$pi = []; foreach (get("reports/$RPF", 'eng1')[1]['form_inputs']['eq'] ?? [] as $i) $pi[$i['key']] = [$i['value'], !empty($i['auto'])];
ok('정기점검이라도 고객 양식을 쓰면 성능 파일에서 지연(1850us → 1.85 ms)·IOPS(12,345)를 읽어 칸을 미리 채우고 [로그] 표시', ($pi['latency'] ?? null) === ['1.85 ms', true] && ($pi['iops'] ?? null) === ['12,345', true], $pi);
$g = $mkDocs($RPF, [$ePF]); $fl = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form' && $x['format'] === 'pdf'; })); $wp = pdf_words($fl ? file_bytes($RPF, $fl[0]['id'], 'eng1') : '');
ok('만든 양식 PDF 에 성능 값이 들어가고 견본 값(9 ms · 9999)은 남지 않음', $g[0] === 200 && mb_strpos($wp, '1.85 ms') !== false && mb_strpos($wp, '12,345') !== false && mb_strpos($wp, '9999') === false, mb_substr($wp, 0, 400));
ok('점검일(로그 받은 날 2026-12-01)보다 뒤에 올린 성능 파일도 씀: 화면에 보인 값과 만든 파일의 값이 같음', (get("reports/$RPF", 'eng1')[1]['inspection_date'] ?? '') < substr((string)$pdo->query("SELECT created_at FROM mrs_perf_archive WHERE id=$pid")->fetchColumn(), 0, 10) && mb_strpos($wp, '1.85 ms') !== false);
hasnt('서버 기록에 PHP 경고·오류가 없음 (성능 값)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('MRS 기존 디자인 변형본: 원본 모양 양식은 그대로, 변형본을 하나 더 (2026-12-11 "원본모양 그대로는 유지하고 MRS기존 디자인으로 변형을 추가 하는것을 선택", "변형할 경우 AI의견", "둘다 양식선택에서 보이게")');
$r = post('customers', ['name' => '변형본고객', 'address' => '서울 변형로 3']); $cW = (int)$r[1]['id'];
$r = upload('forms', ['name' => '변형 시험 양식', 'customer_id' => $cW, 'report_type' => 'regular'], 'vform.pdf', fx_form_pdf_lv(), 'admin', 'file'); $fW = (int)($r[1]['id'] ?? 0);
ok('원본 모양 양식은 예전처럼 그대로 등록 (변형본을 만들어도 이 양식은 바뀌지 않음)', $r[0] === 200 && ($r[1]['fill_mode'] ?? '') === 'original' && ($r[1]['variants'] ?? null) === [] && array_key_exists('variant_of', $r[1]) && $r[1]['variant_of'] === null, detail($r));
ai_reqs(); $r = post("forms/$fW/variant", []); $vW = (int)($r[1]['id'] ?? 0);
ok('AI 키가 없으면 변형본을 규칙으로 만들고 AI 의견이 없는 까닭을 적음 (AI 로 보내지 않음)', $r[0] === 200 && $r[1]['name'] === '변형 시험 양식 (MRS 디자인)' && $r[1]['variant_of'] === $fW && $r[1]['variant_of_name'] === '변형 시험 양식' && $r[1]['fill_mode'] === 'rebuild' && ($r[1]['ai_note']['by'] ?? '') === 'rule' && mb_strpos((string)($r[1]['ai_note']['why'] ?? ''), 'AI 키가 없어') !== false && !ai_reqs(), [detail($r), $r[1]['ai_note'] ?? null]);
$vj = json_encode($r[1]['spec'] ?? [], JSON_UNESCAPED_UNICODE);
ok('변형본 내용은 원본 양식에서 (장비 스펙·성능·Network 구성 항목, 장비 쪽은 장비마다 반복, 작성 시 입력 칸 이어받음), 원본의 예시 값은 옮기지 않음, 디자인은 MRS 모양', mb_strpos($vj, '장비 스펙') !== false && mb_strpos($vj, 'Network') !== false && mb_strpos($vj, 'eq_start') !== false && mb_strpos($vj, '{{eq.model}}') !== false && mb_strpos($vj, '{{eq.in.cpu_util}}') !== false && mb_strpos($vj, '9.9.9.9') === false && mb_strpos($vj, 'LVMODEL-X') === false && mb_strpos($vj, '9999') === false && ($F = get("forms/$vW/fill")[1]) && $F['mode'] === 'rebuild' && $F['can'] === false && empty($F['vision_can']), [$r[1]['spec']['sections'] ?? null]);
$all = get('forms')[1]; $ids = array_column($all, 'id'); $o = get("forms/$fW")[1];
ok('두 양식 모두 양식 목록·양식 선택에 보이고, 원본 모양 양식에는 변형본이 이어져 있음', in_array($fW, $ids, true) && in_array($vW, $ids, true) && ($o['variants'] ?? []) === [['id' => $vW, 'name' => '변형 시험 양식 (MRS 디자인)']], $o['variants'] ?? null);
$r = post("customers/$cW/forms", ['report_type' => 'regular', 'form_id' => $vW]); ok('고객에게 변형본을 지정할 수 있음', $r[0] === 200, detail($r));
$r = put("forms/$vW/fill", ['mode' => 'original']); ok('변형본은 원본 그대로 채우기로 바꿀 수 없음 (늘 MRS 디자인)', $r[0] === 400, detail($r));
$r = post("forms/$vW/variant", []); ok('변형본의 변형본은 만들지 않음', $r[0] === 400 && mb_strpos(detail($r), '이미 MRS 디자인 변형본') !== false, detail($r));
ai_on(); ai_reply(json_encode(['changes' => ['표지를 MRS 표준 표지로 바꿈', '장비 스펙 표를 두 쌍씩 놓는 이름-값 표로'], 'not_done' => ['원본의 병합 칸은 한 칸으로 옮김'], 'spec' => ['title' => '변형 시험 양식', 'sections' => [['type' => 'cover'], ['type' => 'heading', 'text' => '1. 장비 스펙'], ['type' => 'kv', 'rows' => [['모델명', '{{eq.model}}']]]]]], JSON_UNESCAPED_UNICODE));
$r = post("forms/$fW/variant", []); $q = ai_reqs(); $v2 = (int)($r[1]['id'] ?? 0);
ok('AI 키가 있으면 AI 가 변형본을 만들고 의견(바뀐 점·옮기지 못한 점)을 붙임, 원본 PDF 를 그대로 보냄', $r[0] === 200 && ($r[1]['ai_note']['by'] ?? '') === 'ai' && ($r[1]['ai_note']['changes'] ?? []) === ['표지를 MRS 표준 표지로 바꿈', '장비 스펙 표를 두 쌍씩 놓는 이름-값 표로'] && ($r[1]['ai_note']['not_done'] ?? []) === ['원본의 병합 칸은 한 칸으로 옮김'] && count($q) === 1 && ($q[0]['kinds'][0] ?? '') === 'document:application/pdf' && count($r[1]['chat'] ?? []) === 1, [detail($r), $r[1]['ai_note'] ?? null, $q]);
ai_off(); ai_none();
$r = call('DELETE', "forms/$fW", null, 'admin'); $s2 = call('GET', "forms/$vW/source", null, 'admin');
ok('원본 모양 양식을 지워도 변형본이 쓰는 원본 파일은 남음', $r[0] === 200 && $s2[0] === 200 && strncmp((string)$s2[1], '%PDF', 4) === 0, [$r[0], $s2[0]]);
$r = post('reports', ['customer_id' => $cW, 'report_type' => 'regular', 'equipment_ids' => []], 'eng1');
hasnt('서버 기록에 PHP 경고·오류가 없음 (변형본)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('원본 모양 양식의 그림·미리보기는 원본 모양 그대로, 값 칸은 빈칸 (2026-12-11 "PDF점검보고서를 올려서 만들어 달라니 저따위로", "미리보기에는 원본 데이타가 없는 빈칸으로")');
$r = post('customers', ['name' => '미리보기고객', 'address' => '서울 미리로 1']); $cP = (int)$r[1]['id'];
$r = upload('forms', ['name' => '원본 미리보기 양식', 'customer_id' => $cP, 'report_type' => 'regular'], 'pv.pdf', fx_form_pdf_lv(), 'admin', 'file'); $fP = (int)($r[1]['id'] ?? 0);
$fl = array_column(get('forms')[1] ?? [], null, 'id');
ok('양식 목록: 원본 모양 그대로 쓰는 PDF 양식은 원본 그림 표시용 정보(orig.kind=lf, 쪽 수)', ($fl[$fP]['orig']['kind'] ?? '') === 'lf' && ($fl[$fP]['orig']['pages'] ?? 0) === 2, $fl[$fP]['orig'] ?? null);
$r = call('GET', "forms/$fP/page?n=2");
ok('쪽 그림(SVG): 원본의 이름표·표 머리글은 그대로, 견본 값(LVMODEL-X · 999 MB · 9.9.9.9)은 빈칸', $r[0] === 200 && is_string($r[1]) && strpos($r[1], '<svg') !== false && strpos($r[1], 'Memory') !== false && strpos($r[1], 'Link상태') !== false && strpos($r[1], 'LVMODEL-X') === false && strpos($r[1], '999 MB') === false && strpos($r[1], '9.9.9.9') === false && strpos($r[1], '‹') === false, [$r[0], is_string($r[1]) ? mb_substr($r[1], 0, 200) : $r[1]]);
$r = call('GET', "forms/$fP/fill/preview"); $w = pdf_words(is_string($r[1]) ? $r[1] : '');
ok('원본 양식 미리보기 PDF 도 기본은 빈 양식 (예시 고객사·견본 값 없음, 이름표는 있음)', $r[0] === 200 && mb_strpos($w, 'Memory') !== false && mb_strpos($w, '예시 고객사') === false && mb_strpos($w, 'LVMODEL-X') === false && mb_strpos($w, '999 MB') === false && mb_strpos($w, '‹') === false, mb_substr($w, 0, 300));
$r = call('GET', "forms/$fP/fill/preview?sample=1"); $w = pdf_words(is_string($r[1]) ? $r[1] : '');
ok('예시 값이 필요하면 sample=1 로 예전처럼 받을 수 있음', $r[0] === 200 && mb_strpos($w, 'AFF A300') !== false, mb_substr($w, 0, 200));
$r = upload('forms', ['name' => '다시 그리기 양식', 'customer_id' => $cP, 'report_type' => 'regular', 'fill' => 'rebuild', 'use_ai' => '0'], 'pv2.pdf', fx_form_pdf_lv(), 'admin', 'file'); $fR = (int)($r[1]['id'] ?? 0);
$fl = array_column(get('forms')[1] ?? [], null, 'id');
ok('[MRS 모양으로 다시 그리기] 양식과 변형본은 예전처럼 MRS 설계 그림 (orig 없음)', array_key_exists('orig', $fl[$fR] ?? []) && $fl[$fR]['orig'] === null && call('GET', "forms/$fR/page")[0] === 404, [$fl[$fR]['orig'] ?? 'x', $fl[$fR]['fill_mode'] ?? null]);
hasnt('서버 기록에 PHP 경고·오류가 없음 (원본 미리보기)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

if (getenv('E2E_PROBE')) { eval(file_get_contents(getenv('E2E_PROBE'))); }
section('공용 점검보고서 기본 구성 (2026-12-11 "표지(서명),이력,고객정보,현재장비 운영건전성평가,장비현황,디스크현황,AGGR현황,볼륨현황,inode현황,네트웍현황,장비별,서명 이것을 기본으로 유지하고 현재 개발되어 있는 사항은 그대로", "로그 진단의견도 넣어주고 기본으로 넣었던 엔지니어 의견도", "로그 명령어별 상태 조견표도", "로그에 있는 명령어만")');
$r = post('customers', ['name' => '기본구성고객', 'address' => '서울 기본로 12']); $cB = (int)$r[1]['id']; $eB = [];
$dfi = function ($n) { return str_replace("\n", "\r\n", "$n::*> df -i\nFilesystem               iused      ifree  %iused  Mounted on\n/vol/data01/           900000     100000     91%  /vol/data01/\n\n"); };
foreach (['BA', 'BB'] as $nm) { $id = (int)$mkEq($cB, $nm, ['serial' => "SN-$nm"])[1]['id']; $eB[] = $id; upload("customers/$cB/logs", ['equipment_id' => $id], "$nm.txt", fx_log(['name' => $nm, 'date' => 'Tue Dec  1 10:00:00 2026']) . fx_lv_log($nm) . $dfi($nm)); }
$r = post('reports', ['customer_id' => $cB, 'report_type' => 'regular', 'equipment_ids' => $eB], 'eng1'); $RB = (int)($r[1]['id'] ?? 0); $it = array_column($r[1]['include']['items'] ?? [], null, 'key');
ok('포함 항목: 기본 구성은 모두 필수(체크 해제 불가)로 보임', !array_filter(['cover', 'history', 'info', 'health', 'target', 'sum_disk', 'sum_aggr', 'sum_vol', 'sum_inode', 'sum_net', 'sum_cmd', 'findings', 'opinion', 'final'], function ($k) use ($it) { return empty($it[$k]['locked']) || empty($it[$k]['on']); }), array_map(function ($k) use ($it) { return [$k, $it[$k]['locked'] ?? null]; }, ['cover', 'sum_disk', 'sum_cmd', 'findings']));
$r = put("reports/$RB/include", ['on' => ['hw'], 'off' => ['cover', 'history', 'health', 'sum_net', 'findings']], 'eng1'); $it2 = array_column($r[1]['include']['items'] ?? [], null, 'key');
ok('기본 항목은 보고서에서 꺼도 그대로 들어감', ($it2['cover']['on'] ?? false) && ($it2['sum_net']['on'] ?? false) && ($it2['findings']['on'] ?? false), [$it2['cover'] ?? null, $it2['sum_net'] ?? null]);
$r = $mkDocs($RB, $eB); $f = array_column($r[1]['files'] ?? [], null, 'format');
$t = pdf_text(file_bytes($RB, $f['pdf']['id'] ?? 0));
if ($t !== null) { $q = squash($t); $pos = []; foreach (['점검 이력', '고객 정보', '현재 장비 운영 건전성 평가', '장비 현황', '디스크 현황', 'AGGR 현황', '볼륨 현황', 'inode 현황', '네트워크 현황', '로그 명령어별 상태 조견표', '엔지니어 진단 의견', 'System 1', '로그 분석 진단', '엔지니어 최종 Comment', '점검자 확인 및 서명'] as $k) $pos[$k] = mb_strpos($q, $k);
    $ord = $pos; asort($ord); ok('PDF: 표지 → 점검 이력 → 고객 정보 → 운영 건전성 평가 → 장비 현황 → 디스크 → AGGR → 볼륨 → inode → 네트워크 → 명령어 조견표 → 진단 의견 → 장비별(로그 분석 진단) → 최종 Comment·서명', !in_array(false, $pos, true) && array_keys($ord) === array_keys($pos), $pos);
    ok('PDF: 두 장비가 한 표에, inode 91%·네트워크 IP·FC·명령어 상태', mb_strpos($q, '#2 BB') !== false && mb_strpos($q, '91%') !== false && mb_strpos($q, '10.10.10.111/22') !== false && mb_strpos($q, 'UP(8Gb)') !== false && mb_strpos($q, 'df -i') !== false, mb_substr($q, 0, 300)); }
foreach (['pptx' => 'PPT', 'xlsx' => '엑셀'] as $fm => $nm) { $q = squash(zip_text(file_bytes($RB, $f[$fm]['id'] ?? 0)));
    ok("$nm: 기본 현황 표(디스크·AGGR·볼륨·inode·네트워크·명령어 조견표)와 운영 건전성 평가가 들어감", !array_filter(['현재 장비 운영 건전성 평가', '장비 현황', '디스크 현황', 'AGGR 현황', '볼륨 현황', 'inode 현황', '네트워크 현황', '로그 명령어별 상태 조견표', '로그 분석 진단', '하드웨어 사양'], function ($k) use ($q) { return mb_strpos($q, $k) === false; }), mb_substr($q, 0, 300)); }
$r = post('reports', ['customer_id' => $cB, 'report_type' => 'workplan', 'equipment_ids' => [$eB[0]], 'plan' => ['work_type' => 'os']], 'eng1'); $RW = (int)($r[1]['id'] ?? 0); $wi = array_column($r[1]['include']['items'] ?? [], null, 'key');
ok('작업계획서에는 기본 현황 항목이 없음 (공용 점검보고서만)', $RW > 0 && !isset($wi['sum_disk']) && !isset($wi['sum_cmd']), array_keys($wi));
hasnt('서버 기록에 PHP 경고·오류가 없음 (기본 구성)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('보고서 화면·고객 양식 요청 (2026-12-11 23:33 "엔지니어 의견", "전체 양식을 검토", "생성된 고객양식을 적용하여 점검이력의 과거이력 넣을시 저장 안되고")');
$r = post('customers', ['name' => '이력양식고객', 'address' => '서울 이력로 5']); $cH = (int)$r[1]['id']; $eH = (int)$mkEq($cH, 'HX', ['serial' => 'SN700001'])[1]['id'];
upload("customers/$cH/logs", ['equipment_id' => $eH], 'HX.txt', fx_log(['name' => 'HX', 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = upload('forms', ['name' => '이력 원본 양식', 'customer_id' => $cH, 'report_type' => 'regular'], 'form.pdf', fx_form_pdf(), 'admin', 'file'); $fH = (int)($r[1]['id'] ?? 0);
$r = post("forms/$fH/variant", []); $vH = (int)($r[1]['id'] ?? 0);
ok('원본 모양 양식에서 MRS 모양 변형본을 만들면 점검 이력 표가 이력 표로 표시됨', $vH > 0 && (bool)array_filter($r[1]['spec']['sections'] ?? [], function ($x) { return ($x['type'] ?? '') === 'table' && !empty($x['history']); }), detail($r));
post("customers/$cH/forms", ['report_type' => 'regular', 'form_id' => $vH]);
$r = post('reports', ['customer_id' => $cH, 'report_type' => 'regular', 'equipment_ids' => [$eH]], 'eng1'); $RH = (int)($r[1]['id'] ?? 0);
$hv = get("reports/$RH/history", 'eng1'); $sH = (int)($hv[1]['site']['id'] ?? 0);
$r = post("sites/$sH/history", ['date' => '2025-12-15', 'kind' => '정기점검', 'engineer' => '대장과거작업자', 'result' => '', 'note' => '대장에 넣은 과거 이력'], 'eng1');
ok('고객 양식을 쓰는 점검 건에서 과거 이력 넣기가 저장됨 (점검 이력 카드)', $r[0] === 200 && in_array('대장에 넣은 과거 이력', array_column(get("reports/$RH/history", 'eng1')[1]['rows'] ?? [], 'note'), true), detail($r));
$xH = get("reports/$RH", 'eng1')[1]; $ht = array_values(array_filter($xH['form_tables'] ?? [], function ($t) { return !empty($t['history']); }));
$hrow = array_map(function ($c) { return preg_match('/일자|날짜|점검일/u', $c) ? '2025-07-07' : (preg_match('/작업\s*자|점검\s*자|담당/u', $c) ? '양식칸작업자' : (preg_match('/내용|내역/u', $c) ? '양식 칸에 적은 줄' : '')); }, $ht[0]['columns'] ?? []); // 양식의 열 순서대로 (일자·작업자·작업내용)
$r = put("reports/$RH/form-extra", ['extra' => [$ht[0]['i'] ?? '0' => ['rows' => [$hrow]]]], 'eng1');
ok('양식 칸(작성 시 입력)의 점검 이력 표에 적은 줄도 저장됨', $r[0] === 200 && strpos(json_encode($r[1]['form_tables'] ?? [], JSON_UNESCAPED_UNICODE), '양식 칸에 적은 줄') !== false, detail($r));
$g = $mkDocs($RH, [$eH]); $fp = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form' && $x['format'] === 'pdf'; }));
$wH = pdf_words($fp ? file_bytes($RH, $fp[0]['id'], 'eng1') : ''); $hi = mb_strpos($wH, '점검 이력');
ok('만든 고객 양식(MRS 모양)의 점검 이력 표에 대장의 과거 줄 + 양식 칸에 적은 줄 + 이번 점검 줄이 날짜 순으로 들어감 (예전에는 대장 줄이 빠짐)', $g[0] === 200 && $hi !== false && ($a = mb_strpos($wH, '양식 칸에 적은 줄')) !== false && ($b = mb_strpos($wH, '대장에 넣은 과거 이력')) !== false && $a < $b && mb_strpos($wH, '견본 정기점검 다') !== false && mb_strpos($wH, (string)$xH['inspection_date']) > $b, mb_substr($wH, (int)$hi, 600));
$vf = get("forms/$vH")[1]; $pv = call('POST', 'forms/preview', ['spec' => $vf['spec'], 'fmt' => 'pdf', 'name' => $vf['name']], 'admin'); $pw = pdf_words($pv[1]);
ok('"고객양식 미리보기에서 전체 양식을 검토": 화면에서 쓰는 전체 미리보기(PDF)에 모든 쪽이 들어감 (점검 이력·장비 쪽·종합 의견)', $pv[0] === 200 && preg_match_all('/<쪽\d+>/u', $pw) >= 3 && mb_strpos($pw, '점검 이력') !== false, [$pv[0], preg_match_all('/<쪽\d+>/u', $pw), mb_substr($pw, 0, 200)]);
$mi = get("reports/$RH", 'eng1')[1]['missing'] ?? [];
ok('완료 전 필요한 항목에 "엔지니어 의견" (예전 "엔지니어 최종 Comment")', in_array('엔지니어 의견', $mi, true) && !in_array('엔지니어 최종 Comment', $mi, true), $mi);
hasnt('서버 기록에 PHP 경고·오류가 없음 (요청 5가지)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('장비 1대 공용 보고서는 장비별 장 없이 한 흐름 (2026-12-12 "1대일 경우에는 표준양식에서 시스템1로 해서 따로 장을 별도로 만들 필요는 없는 것 같다", "1대 보고서에 전체에 내용이 포함되면 좋을 듯", "위에 이야기 한것 작업해줘")');
$r = post('customers', ['name' => '한대고객', 'address' => '서울 한대로 1']); $c1 = (int)$r[1]['id'];
$e1d = (int)$mkEq($c1, 'ONE', ['serial' => 'SN-ONE'])[1]['id']; upload("customers/$c1/logs", ['equipment_id' => $e1d], 'ONE.txt', fx_log(['name' => 'ONE', 'date' => 'Tue Dec  1 10:00:00 2026']) . fx_lv_log('ONE') . $dfi('ONE'));
$one = function ($opt, $off = []) use ($c1, $e1d, $mkDocs) { // $opt = 체크할 항목, $off = 체크를 푼 항목 (로그에 있을 때만 고를 수 있는 것)
    $r = post('reports', ['customer_id' => $c1, 'report_type' => 'regular', 'equipment_ids' => [$e1d]], 'eng1'); $rid = (int)($r[1]['id'] ?? 0);
    $on = []; foreach ($r[1]['include']['items'] ?? [] as $it) if (!$it['locked'] && $it['avail'] && ($it['on'] || in_array($it['key'], $opt, true)) && !in_array($it['key'], $off, true)) $on[] = $it['key'];
    put("reports/$rid/include", ['on' => $on], 'eng1');
    $g = $mkDocs($rid, [$e1d]); $f = array_column($g[1]['files'] ?? [], null, 'format');
    return [$rid, pdf_text(file_bytes($rid, $f['pdf']['id'] ?? 0)), squash(zip_text(file_bytes($rid, $f['pptx']['id'] ?? 0))), file_bytes($rid, $f['xlsx']['id'] ?? 0)];
};
$sheets = function ($bytes) { global $E2E; $tmp = $E2E['dir'] . '/x_' . bin2hex(random_bytes(4)); file_put_contents($tmp, (string)$bytes); $z = new ZipArchive(); $w = ''; if ($z->open($tmp) === true) { $w = (string)$z->getFromName('xl/workbook.xml'); $z->close(); } @unlink($tmp); preg_match_all('/<sheet [^>]*name="([^"]+)"/', $w, $m); return $m[1]; };
$it1 = array_column(post('reports', ['customer_id' => $c1, 'report_type' => 'regular', 'equipment_ids' => [$e1d]], 'eng1')[1]['include']['items'] ?? [], null, 'key');
ok('이 로그에서는 하드웨어 사양·LUN 을 고를 수 있음 (로그에 있을 때만)', !empty($it1['hw']['avail']) && !empty($it1['lun']['avail']), [$it1['hw'] ?? null, $it1['lun'] ?? null]);
[$RA, $tA, $pA, $xA] = $one([], ['hw', 'lun']);
if ($tA !== null) { $q = squash($tA);
    hasnt('1대 PDF(기본): "System 1 |" 장비별 장이 없음', $q, 'System 1 |');
    hasnt('1대 PDF(기본): 명령어 조견표 대신 점검 항목 결과 (같은 내용 두 번 안 넣음)', $q, '로그 명령어별 상태 조견표');
    ok('1대 PDF(기본): 체크를 푼 하드웨어 사양·LUN 은 없음', mb_strpos($q, '하드웨어 사양') === false && mb_strpos($q, 'LUN 현황') === false, '');
    $pos = []; foreach (['점검 이력', '고객 정보', '현재 장비 운영 건전성 평가', '장비 현황', '디스크 현황', 'AGGR 현황', '볼륨 현황', 'inode 현황', '네트워크 현황', '점검 항목 결과', '로그 분석 진단', '엔지니어 진단 의견', '엔지니어 최종 Comment', '점검자 확인 및 서명'] as $k) $pos[$k] = mb_strpos($q, $k);
    $ord = $pos; asort($ord); ok('1대 PDF(기본): 표지 → 점검 이력 → 고객 정보 → 운영 건전성 → 장비 현황 → 디스크 → AGGR → 볼륨 → inode → 네트워크 → 점검 항목 결과 → 로그 분석 진단 → 진단 의견 → 엔지니어 의견·서명', !in_array(false, $pos, true) && array_keys($ord) === array_keys($pos), $pos);
    ok('1대 PDF(기본): 장비별 표(Aggregate 현황·Volume 현황)는 기본 현황과 겹쳐 다시 안 나옴, 점검 항목 결과·로그 분석 진단은 한 번씩', mb_substr_count($q, '점검 항목 결과') === 1 && mb_substr_count($q, '로그 분석 진단') === 1 && mb_strpos($q, 'Aggregate 현황') === false, [mb_substr_count($q, '점검 항목 결과'), mb_substr_count($q, '로그 분석 진단')]); }
hasnt('1대 PPT(기본): 명령어 조견표 없음 (점검 항목 결과로)', $pA, '로그 명령어별 상태 조견표');
ok('1대 PPT(기본): 점검 항목 결과·로그 분석 진단이 들어가고 "– System 1" 장 제목·장비별 장 제목이 없음', mb_strpos($pA, '점검 항목 결과') !== false && mb_strpos($pA, '로그 분석 진단') !== false && mb_strpos($pA, '– System 1') === false && mb_strpos($pA, 'System 1 · ONE') === false, mb_substr($pA, 0, 200));
ok('1대 엑셀(기본): "System 1" 시트 없음, 요약 시트에 점검 항목 결과·로그 분석 진단·최종 Comment·서명', !in_array('System 1', $sheets($xA), true) && ($qx = squash(zip_text($xA))) && mb_strpos($qx, '점검 항목 결과') !== false && mb_strpos($qx, '로그 분석 진단') !== false && mb_strpos($qx, '점검자 확인 및 서명') !== false && mb_strpos($qx, '로그 명령어별 상태 조견표') === false, $sheets($xA));
[$RB1, $tB, $pB, $xB] = $one(['hw', 'lun']);
if ($tB !== null) { $q = squash($tB); $pos = []; foreach (['장비 현황', '하드웨어 사양', '디스크 현황', '네트워크 현황', 'LUN 현황', '점검 항목 결과', '로그 분석 진단', '엔지니어 진단 의견'] as $k) $pos[$k] = mb_strpos($q, $k);
    $ord = $pos; asort($ord); ok('1대 PDF(하드웨어 사양·LUN 체크): 괄호 자리에 들어감 — 장비 현황 → (하드웨어 사양) → 디스크 … 네트워크 → (LUN) → 점검 항목 결과', !in_array(false, $pos, true) && array_keys($ord) === array_keys($pos), $pos);
    hasnt('1대 PDF(체크): 그래도 장비별 장 없음', $q, 'System 1 |'); }
ok('1대 PPT(체크): 하드웨어 사양·LUN 이 들어가고 "– System 1" 꼬리가 없음', mb_strpos($pB, '하드웨어 사양') !== false && mb_strpos($pB, 'LUN 현황') !== false && mb_strpos($pB, '– System 1') === false, '');
$qx = squash(zip_text($xB)); $hp = mb_strpos($qx, '하드웨어 사양'); $dp = mb_strpos($qx, '디스크 현황'); $lp = mb_strpos($qx, 'LUN 현황'); $cp = mb_strpos($qx, '점검 항목 결과');
ok('1대 엑셀(체크): 요약 시트 한 흐름에 하드웨어 사양(디스크 앞)·LUN(점검 항목 결과 앞), System 시트 없음', $hp !== false && $dp !== false && $lp !== false && $cp !== false && $hp < $dp && $dp < $lp && $lp < $cp && !in_array('System 1', $sheets($xB), true), [$hp, $dp, $lp, $cp, $sheets($xB)]);
$g2 = $mkDocs($RB, $eB); $f2 = array_column($g2[1]['files'] ?? [], null, 'format'); $t2 = pdf_text(file_bytes($RB, $f2['pdf']['id'] ?? 0));
if ($t2 !== null) ok('2대 이상은 예전 그대로: 명령어 조견표 + 장비별 장(System 1 | · System 2 |)', mb_strpos(squash($t2), '로그 명령어별 상태 조견표') !== false && mb_strpos(squash($t2), 'System 1 |') !== false && mb_strpos(squash($t2), 'System 2 |') !== false, '');
ok('2대 이상 엑셀은 예전 그대로 System 시트가 장비마다', in_array('System 1', $sheets(file_bytes($RB, $f2['xlsx']['id'] ?? 0)), true) && in_array('System 2', $sheets(file_bytes($RB, $f2['xlsx']['id'] ?? 0)), true), '');
hasnt('서버 기록에 PHP 경고·오류가 없음 (1대 한 흐름)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');


section('장애 유형별 무시(보고서 포함·제외)가 화면·PDF·PPT·엑셀에 반영 (2026-12-12 "장애 유형별로 보고서에 포함것과 아닌것을 선택할수 있게 전에 개발했는데 지금도 그렇게 동작하고 있는거 맞지?")');
$r = post('customers', ['name' => '무시고객', 'address' => '서울 무시로 1']); $cI = (int)$r[1]['id'];
$eI = (int)$mkEq($cI, 'IGN', ['serial' => 'SN-IGN'])[1]['id']; upload("customers/$cI/logs", ['equipment_id' => $eI], 'IGN.txt', fx_log(['name' => 'IGN', 'alert' => true, 'down' => 1, 'date' => 'Tue Dec  1 10:00:00 2026']));
$RI = (int)post('reports', ['customer_id' => $cI, 'report_type' => 'regular', 'equipment_ids' => [$eI]], 'eng1')[1]['id'];
$ignDocs = function () use ($RI, $eI, $mkDocs) { $g = $mkDocs($RI, [$eI]); $f = array_column($g[1]['files'] ?? [], null, 'format');
    return [squash((string)pdf_text(file_bytes($RI, $f['pdf']['id'] ?? 0))), squash(zip_text(file_bytes($RI, $f['pptx']['id'] ?? 0))), squash(zip_text(file_bytes($RI, $f['xlsx']['id'] ?? 0)))]; };
$fnd = function () use ($RI) { $d = get("reports/$RI", 'eng1')[1]; $a = $d['equipments'][0]['analysis'] ?? []; return [array_column($a['findings'] ?? [], null, 'title'), array_column($a['ignored'] ?? [], null, 'title'), $a]; };
[$F0, , $A0] = $fnd(); $tSys = ''; $tNet = ''; foreach ($F0 as $t => $x) { if ($x['category'] === '시스템 로그' && mb_strpos($t, 'EMERGENCY/ALERT') !== false) $tSys = $t; if ($x['category'] === '네트워크' && mb_strpos($t, 'Down 포트') !== false) $tNet = $t; }
ok('시험 로그에서 시스템 로그(EMERGENCY/ALERT)·Down 포트 두 유형이 진단에 나옴', $tSys !== '' && $tNet !== '', array_keys($F0));
[$p0, $s0, $x0] = $ignDocs();
ok('무시 전: PDF·PPT·엑셀에 시스템 로그 장애가 들어감', mb_strpos($p0, $tSys) !== false && mb_strpos($s0, $tSys) !== false && mb_strpos($x0, $tSys) !== false, [$tSys]);
$r = post('ignore-rules', ['equipment_id' => $eI, 'category' => $F0[$tSys]['category'], 'title' => $tSys, 'key' => $F0[$tSys]['key'], 'reason' => '배터리 교체 완료', 'report_id' => $RI], 'eng1');
ok('엔지니어가 시스템 로그 유형을 이 장비에서 빼기(무시) 등록', $r[0] === 200, detail($r));
[$F1, $G1, $A1] = $fnd();
ok('화면: 뺀 유형은 진단 목록에서 빠지고 [무시 설정 항목]에 사유와 함께, 다른 유형(Down 포트)은 그대로', !isset($F1[$tSys]) && ($G1[$tSys]['ignored']['reason'] ?? '') === '배터리 교체 완료' && isset($F1[$tNet]), [array_keys($F1), array_keys($G1)]);
ok('뺀 유형만큼 점수·위험 건수가 줄어듦 (판정에서도 제외)', ($A1['counts']['critical'] ?? 9) < ($A0['counts']['critical'] ?? 0) && ($A1['score'] ?? 0) >= ($A0['score'] ?? 0), [$A0['counts'] ?? null, $A1['counts'] ?? null, $A0['score'] ?? null, $A1['score'] ?? null]);
[$p1, $s1, $x1] = $ignDocs();
ok('무시 후: PDF·PPT·엑셀에서 그 유형의 진단이 빠짐', mb_strpos($p1, $tSys) === false && mb_strpos($s1, $tSys) === false && mb_strpos($x1, $tSys) === false, [mb_strpos($p1, $tSys), mb_strpos($s1, $tSys), mb_strpos($x1, $tSys)]);
ok('무시 후: 빼지 않은 유형(Down 포트)은 PDF·PPT·엑셀에 그대로', mb_strpos($p1, $tNet) !== false && mb_strpos($s1, $tNet) !== false && mb_strpos($x1, $tNet) !== false, [$tNet]);
ok('무시 후: 명령어 조견표·점검 항목 결과에도 Critical 대신 "무시 설정 (사유)"로 나옴 — PDF·PPT·엑셀 (2026-12-12 "둘 다 고치기")', mb_strpos($p1, '무시 설정 (배터리 교체 완료)') !== false && mb_strpos($s1, '무시 설정 (배터리 교체 완료)') !== false && mb_strpos($x1, '무시 설정 (배터리 교체 완료)') !== false, '');
hasnt('무시 후: PDF 점검 항목 결과에 이벤트 로그 Critical 이 남지 않음', $p1, 'Critical EMERGENCY/ALERT');
hasnt('무시 후: 엑셀 주요 이벤트(Top Events) 표에서 무시한 이벤트가 빠짐', $x1, 'callhome.battery.low');
$R2I = (int)post('reports', ['customer_id' => $cI, 'report_type' => 'regular', 'equipment_ids' => [$eI]], 'eng1')[1]['id']; $d2 = get("reports/$R2I", 'eng1')[1];
ok('같은 장비의 다음 보고서에도 계속 빠짐', !in_array($tSys, array_column($d2['equipments'][0]['analysis']['findings'] ?? [], 'title'), true), '');
$rid = (int)($G1[$tSys]['ignored']['id'] ?? 0); eq('무시 해제', del("ignore-rules/$rid?report_id=$RI", [], 'eng1')[0], 200);
[$F2] = $fnd(); [$p2, $s2, $x2] = $ignDocs();
ok('해제하면 다시 진단과 PDF·PPT·엑셀에 들어감', isset($F2[$tSys]) && mb_strpos($p2, $tSys) !== false && mb_strpos($s2, $tSys) !== false && mb_strpos($x2, $tSys) !== false, array_keys($F2));
ok('해제하면 조견표는 다시 Critical, 엑셀 Top Events 에 이벤트가 다시 나옴', mb_strpos($p2, '무시 설정 (배터리 교체 완료)') === false && mb_strpos($x2, 'callhome.battery.low') !== false && mb_strpos($p2, 'Critical EMERGENCY/ALERT') !== false, '');
hasnt('서버 기록에 PHP 경고·오류가 없음 (장애 유형 무시)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('ADP 파티션별 Disk 표기 (사용자 지시 2026-12-15 "ADP 의 파티션별 구별… P1~4 세로 줄을 맞추어")');
$r = post('customers', ['name' => 'ADP고객', 'address' => '서울 파티션로 1']); $cP = (int)$r[1]['id'];
$eP = (int)$mkEq($cP, 'ADPC', ['serial' => 'SN-ADP', 'model' => 'AFF-A250'])[1]['id'];
$adpLog = function () { $P = "ADPC::*> "; $ag = function ($n, $rows) { $o = "Aggregate $n (online, raid_dp) (block checksums)\n  Plex /$n/plex0 (online, normal, active, pool0)\n    RAID group /$n/plex0/rg0 (normal, block checksums)\n\n" . fx_raid_hdr() . "\n"; foreach ($rows as $x) $o .= fx_raid_row($x[0], $x[1], 0, $x[2]) . "\n"; return $o . "\n"; };
    $role = function ($b) { return $b === 0 ? 'dparity' : ($b === 1 ? 'parity ' : 'data   '); }; $p1 = $p2 = $p3 = [];
    for ($b = 0; $b < 8; $b++) { $p1[] = [$role($b), "0a.00.{$b}P1", $b]; $p2[] = [$role($b), "0a.00.{$b}P2", $b]; if ($b < 5) $p3[] = [$role($b), "0a.00.{$b}P3", $b]; }
    $t = "{$P}version\nNetApp Release 9.13.1P5: Wed Jun 19 12:23:45 UTC 2024\n\n{$P}run -node * vol status -r\n1 entry was acted on.\n\nNode: ADPC-01\n" . $ag('aggr0_ADPC_01', $p3) . $ag('aggr1_ssd', array_merge($p1, $p2))
        . "Pool0 spare disks\n\n" . fx_raid_hdr() . "\nSpare disks for block checksum\n" . fx_raid_row('spare  ', '0a.00.8P1', 0, 8) . "\n" . fx_raid_row('spare  ', '0a.00.8P2', 0, 8) . "\n" . fx_raid_row('spare  ', '0a.00.8P3', 0, 8) . "\n\n";
    return str_replace("\n", "\r\n", $t); };
$r = upload("customers/$cP/logs", ['equipment_id' => $eP], 'ADPC_20261215.txt', $adpLog()); ok('ADP 로그 올림', $r[0] === 200, detail($r));
$RP = (int)post('reports', ['customer_id' => $cP, 'report_type' => 'regular', 'equipment_ids' => [$eP]], 'eng1')[1]['id'];
$g = $mkDocs($RP, [$eP]); $f = array_column($g[1]['files'] ?? [], null, 'format');
$raw = function ($b) use ($E2E) { $tmp = $E2E['dir'] . '/adp_' . bin2hex(random_bytes(4)); file_put_contents($tmp, (string)$b); $z = new ZipArchive(); $t = ''; if ($z->open($tmp) === true) { for ($i = 0; $i < $z->numFiles; $i++) $t .= $z->getFromIndex($i); $z->close(); } @unlink($tmp); return $t; };
$pp = $raw(file_bytes($RP, $f['pptx']['id'] ?? 0)); $xx = $raw(file_bytes($RP, $f['xlsx']['id'] ?? 0)); $pd = pdf_text(file_bytes($RP, $f['pdf']['id'] ?? 0));
ok('PPT: 머리줄 9개 [ADP] 와 P1·P2·P3 줄 (탭 위치로 세로줄)', mb_strpos($pp, '9개 [ADP]') !== false && mb_strpos($pp, "P1\t\t6(D)\t2(P)\t1(H)") !== false && mb_strpos($pp, "P3\t5(OS)\t0(D)\t0(P)\t1(H)") !== false && mb_strpos($pp, '<a:tabLst><a:tab pos=') !== false);
ok('엑셀: P1~P3 줄이 고정폭 글꼴(Consolas)로 칸이 맞춰짐', (bool)preg_match('/P1 +6\(D\) +2\(P\) +1\(H\)/', $xx) && (bool)preg_match('/P3 +5\(OS\) +0\(D\) +0\(P\) +1\(H\)/', $xx) && mb_strpos($xx, 'Consolas') !== false);
if ($pd !== null) { $q = squash($pd); ok('PDF: P1~P3 줄과 각 값이 들어감', mb_strpos($q, '9개 [ADP]') !== false && (bool)preg_match('/P1 6\(D\) 2\(P\) 1\(H\)/', $q) && (bool)preg_match('/P3 5\(OS\) 0\(D\) 0\(P\) 1\(H\)/', $q), mb_substr($q, mb_strpos($q, 'ADP]') ?: 0, 200)); }
hasnt('서버 기록에 PHP 경고·오류가 없음 (ADP 표기)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('진단 항목에 실제 에러 내용 설명 (사용자 지시 2026-12-15 "로그 에러 내용이 적장 뭔지를 잘 모르겠다.. 에러 내용을 조금 설명이 있어야 구분가능")');
$r = post('customers', ['name' => '이벤트고객', 'address' => '서울 이벤트로 1']); $cV = (int)$r[1]['id'];
$eV = (int)$mkEq($cV, 'EVT', ['serial' => 'SN-EVT'])[1]['id'];
$evLog = fx_log(['name' => 'EVT', 'alert' => true, 'date' => 'Tue Dec 15 10:00:00 2026']) . str_replace("\n", "\r\n", "EVT::*> event log show -severity ERROR\nTime                Node             Severity      Event\n------------------- ---------------- ------------- ---------------------------\n"
    . "12/10/2026 09:00:00 EVT-02           ERROR         wafl.vol.full: Insufficient space on volume data01@vserver:abc to perform operation.\n12/12/2026 09:00:00 EVT-01           ERROR         wafl.vol.full: Insufficient space on volume data01@vserver:abc to perform operation.\n"
    . "12/09/2026 01:00:00 EVT-01           ERROR         secd.dns.srv.lookup.failed: DNS SRV lookup failed\n3 entries were displayed.\n\n"
    . "EVT::*> system health alert show -instance\n                  Node: EVT-01\n               Monitor: node-connect\n              Alert ID: DualPathToDiskShelf_Alert\n     Alerting Resource: 50:05:0c:c1:02:00:aa:bb\n    Perceived Severity: Major\n        Probable Cause: Connection_establishment_error\n           Description: Disk shelf 2 does not have two paths to controller EVT-01.\n    Corrective Actions: 1. Connect disk shelf 2 via two paths.\n\n");
$r = upload("customers/$cV/logs", ['equipment_id' => $eV], 'EVT_20261215.txt', $evLog); ok('이벤트·헬스 알림이 든 로그 올림', $r[0] === 200, detail($r));
$RV = (int)post('reports', ['customer_id' => $cV, 'report_type' => 'regular', 'equipment_ids' => [$eV]], 'eng1')[1]['id'];
$aV = get("reports/$RV", 'eng1')[1]['equipments'][0]['analysis'] ?? []; $FV = array_column($aV['findings'] ?? [], null, 'title');
$fE = $FV['ERROR 이벤트 3건'] ?? []; $fA = $FV['EMERGENCY/ALERT 이벤트 1건'] ?? []; $fH = null; foreach ($FV as $t => $x) if (mb_strpos($t, '활성 헬스 알림') === 0) $fH = $x;
ok('화면 응답: ERROR 진단에 이벤트 이름별 근거 (wafl.vol.full 2건·처음~마지막·노드 2개·메시지·한글 뜻·NetApp 원문)', ($fE['evidence']['rows'][0]['event'] ?? '') === 'wafl.vol.full' && ($fE['evidence']['rows'][0]['count'] ?? 0) === 2
    && ($fE['evidence']['rows'][0]['when'] ?? '') === '2026-12-10 09:00:00 ~ 2026-12-12 09:00:00' && ($fE['evidence']['rows'][0]['nodes'] ?? '') === 'EVT-02, EVT-01' && ($fE['evidence']['rows'][0]['ko'] ?? '') !== '' && ($fE['evidence']['rows'][0]['desc'] ?? '') !== '', $fE['evidence']['rows'][0] ?? $FV);
ok('화면 응답: EMERGENCY/ALERT 진단의 한 줄 요약에 이름과 뜻 (callhome.battery.low · 배터리)', mb_strpos($fA['detail'] ?? '', 'callhome.battery.low 1건: NVRAM/NVMEM 배터리 충전량 부족') === 0, $fA['detail'] ?? '');
ok('화면 응답: 헬스 알림 진단에 알림 ID·원인·조치', ($fH['evidence']['rows'][0]['id'] ?? '') === 'DualPathToDiskShelf_Alert' && ($fH['evidence']['rows'][0]['cause'] ?? '') === 'Connection_establishment_error' && ($fH['evidence']['rows'][0]['action'] ?? '') !== '', $fH['evidence'] ?? null);
$g = $mkDocs($RV, [$eV]); $f = array_column($g[1]['files'] ?? [], null, 'format');
$pV = squash((string)pdf_text(file_bytes($RV, $f['pdf']['id'] ?? 0))); $sV = squash(zip_text(file_bytes($RV, $f['pptx']['id'] ?? 0))); $xV = squash(zip_text(file_bytes($RV, $f['xlsx']['id'] ?? 0)));
foreach (['PDF' => $pV, 'PPT' => $sV, '엑셀' => $xV] as $k => $t) ok("$k: 진단 근거에 이벤트 이름·한글 뜻·대표 메시지·헬스 알림 ID", mb_strpos($t, '진단 근거') !== false && mb_strpos($t, 'wafl.vol.full') !== false && mb_strpos($t, '볼륨이 가득 차 쓰기 요청을 처리하지 못함') !== false
    && mb_strpos($t, 'Insufficient space on volume data01') !== false && mb_strpos($t, 'DualPathToDiskShelf_Alert') !== false, $k);
ok('엑셀: NetApp 설명 원문(This message occurs …)까지', mb_strpos($xV, 'This message occurs') !== false, '');
$adv = (string)(get("reports/$RV", 'eng1')[1]['ai_advice'] ?? '');
ok('AI 조언(규칙 기반 초안)에도 이벤트 이름·건수가 들어감', mb_strpos($adv, 'wafl.vol.full [ERROR] 2건') !== false, mb_substr($adv, 0, 600));
$r = post('ignore-rules', ['equipment_id' => $eV, 'category' => '시스템 로그', 'title' => 'ERROR 이벤트 3건', 'key' => $fE['key'] ?? '', 'reason' => '시험', 'report_id' => $RV], 'eng1');
$aV2 = get("reports/$RV", 'eng1')[1]['equipments'][0]['analysis'] ?? [];
ok('무시(보고서 포함·제외)는 예전처럼 ERROR 묶음 단위로 그대로 동작 (키 "시스템 로그|ERROR 이벤트 #건")', ($fE['key'] ?? '') === '시스템 로그|ERROR 이벤트 #건' && !in_array('ERROR 이벤트 3건', array_column($aV2['findings'] ?? [], 'title'), true) && in_array('ERROR 이벤트 3건', array_column($aV2['ignored'] ?? [], 'title'), true), detail($r));
hasnt('서버 기록에 PHP 경고·오류가 없음 (진단 근거)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('잘리거나 뒤섞인 로그 보정 (사용자 지시 2026-12-15 "로그가 중간에 잘리거나 명령어 출력이 뒤섞이거나 … 데이터가 구별 불가능하고 논리적으로 이해가 안 되는 경우에는 해당 로그는 무시")');
require_once __DIR__ . '/fx_repair.php';
$r = post('customers', ['name' => '보정고객', 'address' => '서울 보정로 1']); $cQ = (int)$r[1]['id'];
$eQ = (int)$mkEq($cQ, 'cl1', ['serial' => 'SN-RPR', 'model' => 'AFF-A250'])[1]['id'];
$FX = fx_repair_logs(); $mixed = str_replace("aggr2_data   10.00TB   9.00TB   10% online       3 cl1-02           raid_dp,\n                                                                   normal\n3 entries were displayed.\n\ncl1::> df -h", "aggr2_data   10.00TB   9.0cl1::> df -h", $FX['swap']); // 뒤섞임 + 줄 중간 프롬프트로 잘린 줄
$r = upload("customers/$cQ/logs", ['equipment_id' => $eQ], 'cl1_mixed_20261214.txt', str_replace("\n", "\r\n", $mixed)); ok('뒤섞이고 잘린 로그 올림', $r[0] === 200, detail($r));
has('올릴 때 알림에 로그 보정 한 줄', json_encode($r[1], JSON_UNESCAPED_UNICODE), '로그 보정: 뒤섞인 출력');
$lid = (int)(get("customers/$cQ/logs?equipment_id=$eQ")[1][0]['id'] ?? 0);
$ld = get("logs/$lid")[1];
eq('로그 상세: aggregate 는 온전한 두 줄만 (잘린 aggr2_data 는 빈칸, 엉뚱한 "svm1"·"---------" 없음)', array_column($ld['parsed']['aggregates'] ?? [], 'pct', 'name'), ['aggr0_n1' => 95, 'aggr1_data' => 75]);
eq('로그 상세: volume show 출력은 제자리로 옮겨 읽힘', array_intersect_key(array_column($ld['parsed']['volumes'] ?? [], 'pct', 'name'), ['vol_a' => 1, 'vol_b' => 1]), ['vol_a' => 80, 'vol_b' => 12]);
ok('로그 상세: 보정 기록(옮김·나눔·뺌)과 한 줄 요약', count(array_intersect(['move', 'split', 'drop'], array_column($ld['parsed']['repair'] ?? [], 'k'))) === 3 && mb_strpos($ld['repair_line'] ?? '', '빼고 읽음') !== false, $ld['repair_line'] ?? '');
$RQ = (int)post('reports', ['customer_id' => $cQ, 'report_type' => 'regular', 'equipment_ids' => [$eQ]], 'eng1')[1]['id'];
$dq = get("reports/$RQ", 'eng1')[1];
has('보고서 화면 장비 카드에 로그 보정 한 줄', $dq['equipments'][0]['repair_line'] ?? '', '로그 보정:');
$g = $mkDocs($RQ, [$eQ]); $f = array_column($g[1]['files'] ?? [], null, 'format');
$raw = function ($b) use ($E2E) { $tmp = $E2E['dir'] . '/rp_' . bin2hex(random_bytes(4)); file_put_contents($tmp, (string)$b); $z = new ZipArchive(); $t = ''; if ($z->open($tmp) === true) { for ($i = 0; $i < $z->numFiles; $i++) $t .= $z->getFromIndex($i); $z->close(); } @unlink($tmp); return $t; };
$pp = $raw(file_bytes($RQ, $f['pptx']['id'] ?? 0)); $xx = $raw(file_bytes($RQ, $f['xlsx']['id'] ?? 0)); $pd = pdf_text(file_bytes($RQ, $f['pdf']['id'] ?? 0));
// 사용자 답 2026-12-15 "보이게 하면 안된다": 고객에게 나가는 보고서(PDF·PPT·엑셀)에는 로그 보정 줄을 넣지 않고 화면에만 보인다
ok('보고서 파일이 만들어짐 (로그 보정 로그)', $pp !== '' && $xx !== '', detail($g));
hasnt('PPT 에 로그 보정 줄이 없음 (고객에게 안 보임)', $pp, '로그 보정');
hasnt('엑셀에 로그 보정 줄이 없음 (고객에게 안 보임)', $xx, '로그 보정');
if ($pd !== null) hasnt('PDF 에 로그 보정 줄이 없음 (고객에게 안 보임)', squash($pd), '로그 보정');
hasnt('PPT 에 잘린 줄 값(9.0)이 aggregate 로 들어가지 않음', $pp, 'aggr2_data');
$r = upload("customers/$cQ/logs", ['equipment_id' => $eQ, 'force_dup' => 1], 'cl1_clean_20261214.txt', fx_repair_clean()); ok('온전한 로그 올림', $r[0] === 200, detail($r));
hasnt('온전한 로그는 보정 알림 없음', json_encode($r[1], JSON_UNESCAPED_UNICODE), '로그 보정');
hasnt('서버 기록에 PHP 경고·오류가 없음 (로그 보정)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('MRS 수집기: 수집기 안 보관 → 인터넷 되면 고객·장비 자동 등록·로그 등록 (사용자 지시 2026-12-15 "netappinspecter를 오프라인시 로그 수집을 위한 수집기 안에 기능으로 구현… MRS에서 해당 고객과 장비를 자동 등록하고 해당 고객에 로그를 등록", "저장경로가 바탕화면이나 경로를 설정하게 되어 있는데 수집기로 해주고 인터넷 연결되면 자동 등록")');
// 수집기 열쇠로 부르기 (쿠키 없이 X-MRS-Collector 머리글만)
$ctok = function ($method, $path, $tok, $fields = null, $file = null) use ($E2E) {
    $q = ''; if (($i = strpos($path, '?')) !== false) { $q = '&' . substr($path, $i + 1); $path = substr($path, 0, $i); }
    $ch = curl_init($E2E['base'] . 'api/index.php?p=' . $path . $q); $h = ['Accept-Encoding: identity', 'X-MRS-Collector: ' . $tok]; $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120];
    $tmp = null;
    if ($method !== 'GET') { $h[] = 'X-MRS: 1'; $h[] = 'X-HTTP-Method-Override: ' . $method; $o[CURLOPT_POST] = true; $pf = (array)$fields;
        if ($file) { $tmp = $E2E['dir'] . '/ct_' . bin2hex(random_bytes(4)); file_put_contents($tmp, $file[1]); $pf['files[]'] = new CURLFile($tmp, 'text/plain', $file[0]); }
        $o[CURLOPT_POSTFIELDS] = $pf; }
    $o[CURLOPT_HTTPHEADER] = $h; curl_setopt_array($ch, $o); $raw = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); if ($tmp) @unlink($tmp);
    $j = json_decode($raw, true); return [$code, $j === null ? $raw : $j];
};
// 수집기가 남기는 로그 모양: 명령어마다 구분선 + 장비 프롬프트를 그대로 붙인 명령 줄
$insp = function ($host = 'cl1') { $n = 0; $c = fx_repair_clean($host);
    $b = preg_replace_callback('/^' . preg_quote($host, '/') . '::> (.+)$/m', function ($m) use (&$n, $host) { $n++; return str_repeat('#', 78) . "\n# [" . sprintf('%02d', $n) . "/07] {$m[1]}\n# 실행 시각: 2026-12-14 10:00:0$n\n" . str_repeat('#', 78) . "\n$host::> {$m[1]}"; }, $c);
    return str_repeat('=', 78) . "\n NetApp 점검 로그 : cDOT 평시 점검\n 시작 시각    : 2026-12-14 10:00:00\n" . str_repeat('=', 78) . "\n\n" . $b; };
$r = post('collect/token', ['device' => 'FIELD-PC1'], 'eng1'); $TK = $r[1]['token'] ?? '';
ok('수집기 열쇠 받기 (화면 로그인 상태에서, 64자리)', $r[0] === 200 && strlen($TK) === 64, detail($r));
eq('열쇠로 collect/me', $ctok('GET', 'collect/me', $TK)[1]['user']['username'] ?? '', 'eng1');
eq('열쇠로는 collect/ 밖의 길을 못 씀 (고객 목록)', $ctok('GET', 'customers', $TK)[0], 401);
eq('열쇠로 새 열쇠를 받을 수 없음', $ctok('POST', 'collect/token', $TK, ['device' => 'x'])[0], 403);
eq('틀린 열쇠는 거절', $ctok('GET', 'collect/me', str_repeat('a', 64))[0], 401);
ok('조회자는 수집기 열쇠를 못 받음 (로그 올리기 권한 필요)', post('collect/token', ['device' => 'V'], 'view1')[0] === 403);
$cat = $ctok('GET', 'collect/catalog?scope=all', $TK);
ok('열쇠로 고객·장비·명령어 목록 받기', $cat[0] === 200 && !empty($cat[1]['customers']) && strpos($cat[1]['cmd_scripts']['regular'] ?? '', 'cluster date show') !== false, $cat[0]);
$nm = '수집기신규고객 ' . bin2hex(random_bytes(2));
$fields = ['customer_name' => $nm, 'equipment_name' => 'new-cl1', 'mode' => 'cdot', 'nodes' => json_encode([['node' => 'new-cl1-01', 'ip' => '10.20.30.41'], ['node' => 'new-cl1-02', 'ip' => '10.20.30.42']]), 'collected_at' => '2026-12-14 10:30:00', 'kind' => 'cDOT 평시 (정기점검)'];
$r = $ctok('POST', 'collect/sync', $TK, $fields, ['new-cl1_cDOT_평시_20261214_100000.log', $insp()]);
ok('새 고객·새 장비 로그 올림 → 둘 다 자동 등록', $r[0] === 200 && ($r[1]['customer']['created'] ?? 0) === true && ($r[1]['equipment']['created'] ?? 0) === true && ($r[1]['duplicate'] ?? 1) === false, $r);
$CN = (int)($r[1]['customer']['id'] ?? 0); $EN = (int)($r[1]['equipment']['id'] ?? 0);
eq('수집 일시는 로그 안 cluster date show 에서 (수집기 로그 모양을 MRS 파서가 읽음)', [$r[1]['log']['collected_at'] ?? '', $r[1]['log']['collected_src'] ?? ''], ['2026-12-14 10:00', 'date']);
eq('한글 파일 이름 그대로 보관', $r[1]['log']['original_name'] ?? '', 'new-cl1_cDOT_평시_20261214_100000.log');
$cd = get("customers/$CN", 'eng1')[1];
eq('자동 등록 고객의 정 담당 = 수집한 엔지니어', $cd['main']['name'] ?? ($cd['assign']['main']['name'] ?? ''), '김엔지');
$eqd = array_values(array_filter($cd['equipment'] ?? [], function ($e) use ($EN) { return $e['id'] === $EN; }))[0] ?? [];
eq('자동 등록 장비: 이름·NetApp·로그에서 읽은 OS·컨트롤러 관리 IP', [$eqd['name'] ?? '', $eqd['vendor'] ?? '', $eqd['os_version'] ?? '', $eqd['mgmt_host'] ?? '', $eqd['access']['node_mgmt']['new-cl1-02'] ?? ''], ['new-cl1', 'NetApp', '9.13.1P5', '10.20.30.41', '10.20.30.42']);
has('자동 등록 장비 메모에 수집기 등록 표시', $eqd['memo'] ?? '', 'MRS 수집기에서 자동 등록');
eq('그 고객 보관함에 로그 1건', count(get("customers/$CN/logs", 'eng1')[1]['items'] ?? get("customers/$CN/logs", 'eng1')[1]), 1);
$r = $ctok('POST', 'collect/sync', $TK, $fields, ['new-cl1_again.log', $insp()]);
ok('같은 로그를 다시 올리면 새로 저장 안 함 (기존 중복 규칙)', $r[0] === 200 && ($r[1]['duplicate'] ?? 0) === true && ($r[1]['customer']['created'] ?? 1) === false && ($r[1]['equipment']['created'] ?? 1) === false, $r);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_name' => '  ' . str_replace(' ', '  ', $nm) . ' ', 'equipment_name' => 'NEW-CL1'] + $fields, ['new-cl1_b.log', $insp() . "\n# 두 번째 수집\n"]);
ok('이름 빈칸·대소문자가 달라도 같은 고객·장비로 (새로 만들지 않음)', $r[0] === 200 && ($r[1]['customer']['id'] ?? 0) === $CN && ($r[1]['equipment']['id'] ?? 0) === $EN && !$r[1]['customer']['created'] && !$r[1]['equipment']['created'] && !$r[1]['duplicate'], $r);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $CN, 'equipment_id' => $EN], ['new-cl1_c.log', $insp('cl1') . "\n# 세 번째\n"]);
ok('MRS 번호로 올리기 (이미 등록된 고객·장비)', $r[0] === 200 && ($r[1]['equipment']['id'] ?? 0) === $EN, $r);
eq('고객 이름이 같은 고객은 하나만', count(array_filter(get('customers?scope=all', 'admin')[1], function ($c) use ($CN) { return $c['id'] === $CN; })), 1);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_name' => $nm], ['x.log', 'x']); eq('장비 이름 없으면 거절', $r[0], 400);
// 2026-12-16 사용자 "로그파일 올린것은 추가로 없다고 또 올리지 말고 MRS에서 지웠을수도 있으니 확인하여 서버에 없으면 올렸으나 서버에는 지워짐을 알아 볼수있게"
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $CN, 'equipment_id' => $EN], ['exists-chk.log', $insp('cl1') . "\n# 있는지 확인 시험\n"]); $LX = (int)($r[1]['log']['id'] ?? 0);
$x = $ctok('POST', 'collect/exists', $TK, ['logs' => "$LX,99999999", 'perf' => '99999998']);
ok('collect/exists: 남아 있는 번호만 돌려줌', $x[0] === 200 && ($x[1]['logs'] ?? null) === [$LX] && ($x[1]['perf'] ?? null) === [], $x);
eq('collect/exists: 로그 올리기 권한 필요', post('collect/exists', ['logs' => (string)$LX], 'view1')[0], 403);
ok('MRS 화면에서 로그 삭제', del("logs/$LX", [], 'admin')[0] === 200);
$x = $ctok('POST', 'collect/exists', $TK, ['logs' => (string)$LX]);
ok('지운 로그는 collect/exists 에서 빠짐 (수집기가 "올렸으나 MRS 에서 지워짐"으로 표시)', $x[0] === 200 && ($x[1]['logs'] ?? null) === [], $x);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $CN, 'equipment_id' => $EN], ['exists-chk.log', $insp('cl1') . "\n# 있는지 확인 시험\n"]);
ok('사용자가 골라 다시 올리면 새로 저장 (중복 아님)', $r[0] === 200 && ($r[1]['duplicate'] ?? 1) === false && (int)($r[1]['log']['id'] ?? 0) !== $LX, $r);
// 2026-12-16 사용자 "정담당만 받아야 하는데" + MRS 에서 고치거나 지운 것을 수집기에 반영, 지운 것은 되살리지 않음
$cm = $ctok('GET', 'collect/catalog?scope=main', $TK);
$cmIds = array_map(function ($c) { return $c['id']; }, $cm[1]['customers'] ?? []);
ok('수집기 목록(scope=main): 내가 정 담당인 고객만 (방금 자동 등록된 고객 포함, 다른 사람 고객 없음)', $cm[0] === 200 && ($cm[1]['scope'] ?? '') === 'main' && in_array($CN, $cmIds, true)
    && !array_filter($cm[1]['customers'], function ($c) { return $c['my_role'] !== 'main'; }) && count($cmIds) < count($cat[1]['customers'] ?? []), [$cmIds, count($cat[1]['customers'] ?? [])]);
$cm2 = $ctok('GET', 'collect/catalog?scope=main', post('collect/token', ['device' => 'V2'], 'eng2')[1]['token'] ?? '');
ok('정 담당 고객이 없으면 빈 목록 (전체를 대신 주지 않음)', $cm2[0] === 200 && !array_filter($cm2[1]['customers'] ?? [], function ($c) use ($CN) { return $c['id'] === $CN; }), $cm2[1]['customers'] ?? $cm2);
// 지울 고객·장비 하나씩 만들어 두기 (eng1 정 담당)
$gn = '수집기삭제시험 ' . bin2hex(random_bytes(2));
$r = $ctok('POST', 'collect/sync', $TK, ['customer_name' => $gn, 'equipment_name' => 'gone-cl', 'mode' => 'cdot'], ['gone.log', $insp() . "\n# 삭제 시험\n"]);
$GC = (int)($r[1]['customer']['id'] ?? 0); $GE = (int)($r[1]['equipment']['id'] ?? 0);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $CN, 'customer_name' => $nm, 'equipment_name' => 'gone-eq2', 'mode' => 'cdot'], ['gone2.log', $insp() . "\n# 장비 삭제 시험\n"]); $GE2 = (int)($r[1]['equipment']['id'] ?? 0);
ok('지울 시험 고객·장비 준비', $GC > 0 && $GE > 0 && $GE2 > 0 && $GE2 !== $EN, [$GC, $GE, $GE2]);
$g0 = $ctok('GET', "collect/catalog?scope=main&known_c=$CN,$GC&known_e=$EN,$GE,$GE2", $TK)[1]['gone'] ?? null;
eq('아무것도 안 지웠으면 gone 비어 있음', [count((array)($g0['customers'] ?? [1])), count((array)($g0['equipment'] ?? [1]))], [0, 0]);
$rn = put("equipment/$EN", ['name' => 'new-cl1-renamed', 'vendor' => 'NetApp', 'mgmt_host' => '10.20.30.41'], 'admin');
$cmr = $ctok('GET', 'collect/catalog?scope=main', $TK)[1]['customers'] ?? []; $myc = array_values(array_filter($cmr, function ($c) use ($CN) { return $c['id'] === $CN; }))[0] ?? [];
ok('MRS 에서 바꾼 장비 이름이 목록에 그대로 (수집기가 맞춤)', in_array('new-cl1-renamed', array_column($myc['equipment'] ?? [], 'name'), true), [$rn[0], array_column($myc['equipment'] ?? [], 'name')]);
$d1 = post("equipment/$GE2/purge", ['confirm' => 'gone-eq2'], 'admin');
$d2 = del("customers/$GC", ['confirm' => $gn], 'admin');
$g1 = $ctok('GET', "collect/catalog?scope=main&known_c=$CN,$GC&known_e=$EN,$GE,$GE2", $TK)[1]['gone'] ?? [];
ok('MRS 에서 지운 고객·장비 → gone 으로 알려 줌 (남은 것은 안 알림)', isset($g1['customers'][(string)$GC]) && isset($g1['equipment'][(string)$GE2]) && isset($g1['equipment'][(string)$GE]) && !isset($g1['customers'][(string)$CN]) && !isset($g1['equipment'][(string)$EN]), [$d1[0], $d2[0], $g1]);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $GC, 'customer_name' => $gn, 'equipment_name' => 'gone-cl', 'mode' => 'cdot'], ['gone3.log', $insp() . "\n# 지운 뒤\n"]);
ok('지운 고객 번호로 올리면 새로 만들지 않고 410 거절', $r[0] === 410 && strpos(json_encode($r[1], JSON_UNESCAPED_UNICODE), '삭제된 고객') !== false && !array_filter(get('customers?scope=all', 'admin')[1], function ($c) use ($gn) { return $c['name'] === $gn; }), $r);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $CN, 'equipment_id' => $GE2, 'equipment_name' => 'gone-eq2', 'mode' => 'cdot'], ['gone4.log', $insp() . "\n# 지운 장비\n"]);
ok('지운 장비 번호로 올리면 새로 만들지 않고 410 거절', $r[0] === 410 && strpos(json_encode($r[1], JSON_UNESCAPED_UNICODE), '삭제된 장비') !== false
    && !array_filter(get("customers/$CN", 'eng1')[1]['equipment'] ?? [], function ($e) { return $e['name'] === 'gone-eq2'; }), $r);
$r = $ctok('POST', 'collect/sync', $TK, ['customer_id' => $CN, 'equipment_name' => 'brand-new-eq', 'mode' => 'cdot'], ['new5.log', $insp() . "\n# 번호 없는 새 장비\n"]);
ok('번호 없이 수집기에서 처음 넣은 장비는 지금처럼 자동 등록', $r[0] === 200 && ($r[1]['equipment']['created'] ?? false) === true, $r);
// 2026-12-16 사용자 "수집기에서는 아이디 패스워드로 연결되게 해주고 … 정 담당 고객사와 부 담당 고객사를 두칸(위/아래)으로 … 부로 되어 있는 것도 데이타 동시 업데이트", "버전정보도 계속 업데이트"
$r = post('collect/login', ['username' => 'eng1', 'password' => E2E_PW, 'device' => 'FIELD-PC9'], 'view1'); $TK9 = $r[1]['token'] ?? ''; $ID9 = (int)($r[1]['id'] ?? 0);
ok('수집기 연결: 아이디·비밀번호만으로 열쇠 (메일 인증 코드 없음)', $r[0] === 200 && strlen($TK9) === 64 && empty($r[1]['otp_required']) && ($r[1]['user']['username'] ?? '') === 'eng1', $r);
$me9 = $ctok('GET', 'collect/me', $TK9)[1];
preg_match('/mrs-shell-v(\d+\.\d+\.\d+)/', (string)file_get_contents(dirname(__DIR__, 2) . '/mrs/sw.js'), $swm);
eq('그 열쇠로 collect/me, 연결된 MRS 버전도 알려 줌 (주.부.수)', [$me9['user']['username'] ?? '', $me9['mrs_version'] ?? ''], ['eng1', $swm[1] ?? 'sw.js 에 버전 없음']);
eq('그 열쇠로도 collect/ 밖의 길은 못 씀', $ctok('GET', 'customers', $TK9)[0], 401);
eq('틀린 비밀번호는 거절', post('collect/login', ['username' => 'eng1', 'password' => 'wrong-pw', 'device' => 'X'], 'view1')[0], 401);
eq('로그 올리기 권한이 없는 계정은 수집기 연결 불가', post('collect/login', ['username' => 'view1', 'password' => E2E_PW, 'device' => 'X'], 'view1')[0], 403);
has('감사 기록: 수집기에서 아이디·비밀번호로 연결', json_encode(get('audit?q=' . urlencode('수집기 연결'), 'admin')[1], JSON_UNESCAPED_UNICODE), '수집기에서 아이디·비밀번호');
ok('MRS 화면 내 수집기 목록에 새 PC (여기서 끊을 수 있음)', in_array('FIELD-PC9', array_column(get('collect/tokens', 'eng1')[1]['items'] ?? [], 'device'), true));
$mine = $ctok('GET', "collect/catalog?scope=mine&known_c=$CN&known_e=$EN", $TK9);
$roles = []; foreach ($mine[1]['customers'] ?? [] as $c) $roles[$c['id']] = $c['my_role'];
ok('수집기 목록(scope=mine): 정 담당은 main, 나머지 고객은 부 담당(sub)으로 함께 (장비까지)', $mine[0] === 200 && ($mine[1]['scope'] ?? '') === 'mine' && ($roles[$CN] ?? '') === 'main'
    && in_array('sub', $roles, true) && !array_diff(array_unique(array_values($roles)), ['main', 'sub']) && isset($mine[1]['gone']), [$mine[1]['scope'] ?? null, array_count_values($roles)]);
ok('시험용 FIELD-PC9 연결 끊기 (아래 시험은 FIELD-PC1 기준)', del('collect/tokens/' . $ID9, [], 'eng1')[0] === 200 && $ctok('GET', 'collect/me', $TK9)[0] === 401);
$r = $ctok('GET', 'collect/catalog', $TK);
ok('화면용 목록(scope 없음)은 예전 그대로 (gone 없음)', $r[0] === 200 && !isset($r[1]['gone']), array_keys((array)$r[1]));
has('감사 기록에 수집기 자동 등록', json_encode(get('audit?q=' . urlencode('수집기'), 'admin')[1], JSON_UNESCAPED_UNICODE), '수집기 자동 등록');
$tl = get('collect/tokens', 'eng1')[1]['items'] ?? []; ok('내 수집기 목록에 이 PC', ($tl[0]['device'] ?? '') === 'FIELD-PC1', $tl);
ok('다른 엔지니어의 수집기는 못 끊음', del('collect/tokens/' . (int)($tl[0]['id'] ?? 0), [], 'eng2')[0] === 404);
// 파이썬 수집기 자체로 같은 흐름 (로그인 → 열쇠 → 목록 → 보관함에서 자동 올리기 → 중복 → 오프라인 → 보류 → 끊기)
$py = getenv('MRS_PY') ?: 'python3'; $fx = $E2E['dir'] . '/insp_fx.log'; file_put_contents($fx, $insp('pycl'));
$cmd = escapeshellarg($py) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/mrs-collector/tests/test_mrs_live.py') . ' ' . escapeshellarg(rtrim($E2E['base'], '/')) . ' eng1 ' . escapeshellarg(E2E_PW) . ' ' . escapeshellarg($fx) . ' 2>&1';
$pyo = (string)shell_exec($cmd); $lines = array_values(array_filter(explode("\n", trim($pyo)))); $PJ = json_decode((string)end($lines), true);
if (!is_array($PJ) && strpos($pyo, 'ModuleNotFoundError') !== false) echo "  (건너뜀: 파이썬 cryptography 없음)\n";
else {
    ok('수집기: MRS 로그인·열쇠 받기·암호화 보관 (파일에 열쇠 원문 없음)', is_array($PJ) && $PJ['login'] === 'ok' && $PJ['token_len'] === 64 && $PJ['token_saved'] && !$PJ['token_plain_in_file'], $pyo);
    ok('수집기: 아이디·비밀번호로 연결, 틀린 비밀번호는 401', is_array($PJ) && ($PJ['bad_pw'] ?? 0) === 401, $pyo);
    ok('수집기: 정·부 담당 고객을 함께 받아 위(정)·아래(부) 두 칸으로', is_array($PJ) && ($PJ['catalog_scope'] ?? '') === 'mine' && ($PJ['roles'] ?? []) === ['main', 'sub'] && ($PJ['role_lists'][0] ?? 0) > 0 && ($PJ['role_lists'][1] ?? 0) > 0, $pyo);
    ok('수집기: MRS 고객·장비 목록과 MRS 명령어를 받아 씀', is_array($PJ) && ($PJ['catalog'][0] ?? 0) > 0 && $PJ['mrs_cmd_file'] && $PJ['mrs_cmd_has_df'], $pyo);
    ok('수집기: 수집기에서 넣은 고객·장비 → 보관함에서 자동으로 올리며 MRS 자동 등록, 번호 기록', is_array($PJ) && $PJ['sent'] === 1 && $PJ['created'] === [true, true] && $PJ['ids'] === $PJ['res_ids'] && $PJ['pending_after'] === 0 && $PJ['sent_box'] === ['sent'], $pyo);
    ok('수집기: 로그마다 MRS 올림 상태 — 올리는 중 → 올림 완료, 수집 확인 요약 유지', is_array($PJ) && $PJ['uploading_before_sent'] === true && $PJ['sent_label'] === ['올림 완료'] && $PJ['sent_check'] === [true], $pyo);
    ok('수집기: 같은 로그 다시 → 이미 MRS 에 있음', is_array($PJ) && $PJ['again_dup'] === true && in_array('dup', $PJ['again_state'], true), $pyo);
    ok('수집기: 이미 올린 것과 같은 파일은 자동으로 안 올림 (골라서 [올리기]하면 올림), 올린 로그가 MRS 에 있는지 확인', is_array($PJ) && ($PJ['again_auto'] ?? null) === ['same'] && ($PJ['again_auto_sent'] ?? 1) === 0
        && ($PJ['server_check'][0]['new_removed'] ?? null) === 0 && ($PJ['perf_again_auto'] ?? null) === ['same'], $pyo);
    ok('수집기: 인터넷 안 되면 보관함에 그대로 (다음에 다시)', is_array($PJ) && $PJ['offline_event'] === 'offline' && $PJ['offline_state'] === ['pending'], $pyo);
    ok('수집기: 중간에 끊긴 로그(보류)는 자동으로 안 올림', is_array($PJ) && $PJ['hold_kept'] === true, $pyo);
    ok('수집기: PC 폴더 파일 등록 — AutoSupport·성능 아카이브·perfstat 텍스트를 MRS 에 올리고 고객·장비 자동 등록', is_array($PJ) && ($PJ['files_sent'] ?? null) === ['asup', 'perf', 'text'] && !$PJ['files_errors'] && $PJ['files_same_equipment'] && $PJ['files_created'] === [true, true] && $PJ['files_box_state'] === ['sent', 'sent', 'sent'], $pyo);
    ok('수집기: 성능 아카이브는 MRS 성능 보관함으로 (요약까지 끝)', is_array($PJ) && ($PJ['perf_status'] ?? '') === 'done', $pyo);
    ok('수집기: 같은 성능 아카이브 다시 → 이미 MRS 에 있음', is_array($PJ) && ($PJ['perf_again_dup'] ?? null) === [true], $pyo);
    ok('수집기: 연결 끊은 열쇠는 더 못 씀', is_array($PJ) && $PJ['after_revoke'] === 'auth', $pyo);
}
// 2026-12-15 "설치 후 PC에 앱이 안보인다" → 시작 메뉴·바탕화면 바로가기를 만드는 설치 파일(MRS_Collector_Setup.exe)을 먼저 내려 줌
(function () { global $E2E; $dd = $E2E['dir'] . '/mrs/download'; @mkdir($dd, 0700, true);
    file_put_contents("$dd/MRS_Collector.exe", 'MZold'); $a1 = get('collect/tokens', 'eng1')[1]['app'] ?? null;
    file_put_contents("$dd/MRS_Collector_Setup.exe", 'MZsetup'); $a2 = get('collect/tokens', 'eng1')[1]['app'] ?? null;
    ok('수집기 받기: 설치 파일(MRS_Collector_Setup.exe)이 있으면 그것을, 없으면 예전 exe 를 내려 줌', ($a1['url'] ?? '') === 'download/MRS_Collector.exe' && empty($a1['setup']) && ($a2['url'] ?? '') === 'download/MRS_Collector_Setup.exe' && $a2['setup'] === true && $a2['size'] === 7 && substr(page('download/MRS_Collector_Setup.exe')[1], -7) === 'MZsetup', [$a1, $a2]);
    unlink("$dd/MRS_Collector.exe"); unlink("$dd/MRS_Collector_Setup.exe"); })();
$r = del('collect/tokens/' . (int)($tl[0]['id'] ?? 0), [], 'eng1'); ok('MRS 화면에서 수집기 연결 끊기', $r[0] === 200, detail($r));
eq('끊은 열쇠는 거절', $ctok('GET', 'collect/me', $TK)[0], 401);
hasnt('서버 기록에 PHP 경고·오류가 없음 (수집기)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');


section('CMS 고객장비운용현황 → MRS 장비 동기화 — 워런티 장비 + 유지보수 대상장비 + 백계약 (사용자 지시 2026-12-16 "동기화해서 가져오게 만들어 주고 수집기(웹버전,윈도우 별도 버전)과의 충돌이 없도록… 기준은 pms데이타가 주 데이타로… 대상장비 이외는 임의로 추가나 잠시 지원 해주거나 퍼콜 지원등", 2026-12-19 "PMS랑 연동하던 유지보수 대상장비와 백계약현황은 CMS의 고객장비운용현황이랑 연동하여 워런티 장비+유지보수대상장비 및 배계약현황등의 데이타를 연동", 답 "무조건 대상이 아니라 선택가능하게 해주고 우런티 일경우 항시 표시 해주고 백계약 대상장비이면 이것도 백계약중인 장비 임을 표시", "기존쓰레기가 남는 것이없도로 없애주기 바란다")');
// CMS 1.26.7 의 표 모양 그대로 (같은 DB, MRS 는 읽기만 함)
$pdo->exec("CREATE TABLE cms_partners (id INTEGER PRIMARY KEY, type TEXT, company_name TEXT NOT NULL, address TEXT, contact_name TEXT, contact_phone TEXT, contact_email TEXT, pms_customer_id TEXT, is_active INTEGER DEFAULT 1, deleted_at TEXT)");
$pdo->exec("CREATE TABLE cms_mnt_contracts (id INTEGER PRIMARY KEY, mnt_no TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'own', category TEXT NOT NULL DEFAULT 'maint', site_name TEXT NOT NULL, site_partner_id INTEGER, partner_id INTEGER, partner_name TEXT, start_date TEXT NOT NULL, end_date TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'active', renewed_from INTEGER, renewed_to INTEGER, deleted_at TEXT)");
$pdo->exec("CREATE TABLE cms_mnt_equip (id INTEGER PRIMARY KEY, mnt_id INTEGER NOT NULL, src TEXT NOT NULL DEFAULT 'manual', warranty_id INTEGER, back_id INTEGER, maker TEXT, equip_name TEXT NOT NULL, model TEXT, serial_no TEXT, disk_type TEXT, sla TEXT, qty INTEGER NOT NULL DEFAULT 1, back_mode TEXT NOT NULL DEFAULT 'back', location TEXT, w_start TEXT, w_end TEXT, note TEXT, sort_order INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)");
$pdo->exec("CREATE TABLE cms_warranty (id INTEGER PRIMARY KEY, w_no TEXT NOT NULL, contract_id INTEGER, partner_id INTEGER, site_name TEXT NOT NULL, equip_name TEXT NOT NULL, maker TEXT, model TEXT, serial_no TEXT, qty INTEGER DEFAULT 1, location TEXT, delivery_date TEXT, w_start TEXT NOT NULL, w_end TEXT NOT NULL, vendor_name TEXT, vendor_w_end TEXT, state TEXT NOT NULL DEFAULT 'active', mnt_id INTEGER, deleted_at TEXT)");
$pdo->exec("CREATE TABLE cms_backs (id INTEGER PRIMARY KEY, b_no TEXT NOT NULL, mnt_id INTEGER NOT NULL, vendor_name TEXT NOT NULL, contract_no TEXT, sla TEXT, start_date TEXT NOT NULL, end_date TEXT NOT NULL, amount INTEGER DEFAULT 0, deleted_at TEXT)");
$pdo->exec("CREATE TABLE pms_bcontract (id INTEGER PRIMARY KEY, customer_id INTEGER, customer_name TEXT NOT NULL, site_name TEXT, equip_model TEXT NOT NULL, serial_no TEXT NOT NULL, vendor TEXT, contract_no TEXT, sla TEXT, start_date TEXT, end_date TEXT, is_active INTEGER NOT NULL DEFAULT 1)");
$pdo->exec("INSERT INTO cms_partners (id,company_name,pms_customer_id) VALUES (1,'피엠에스은행','501'),(2,'피엠에스병원','502'),(3,'리셀러상사',NULL)");
$pdo->exec("INSERT INTO cms_partners (id,company_name,address,contact_name,contact_phone,contact_email) VALUES (4,'신규고객사','대전 유성구 4','김담당','010-4444-4444','kim@new.example')");
$pdo->exec("INSERT INTO cms_mnt_contracts (id,mnt_no,site_name,site_partner_id,partner_id,start_date,end_date,state,renewed_to,category) VALUES
 (10,'MA-2025-010','피엠에스은행',1,1,'2025-01-01','2025-12-31','renewed',11,'maint'),
 (11,'MA-2026-011','피엠에스은행',1,1,'2026-01-01','2027-12-31','active',NULL,'maint'),
 (12,'MA-2026-012','피엠에스병원',2,2,'2026-01-01','2027-12-31','terminated',NULL,'maint'),
 (13,'OT-2026-013','피엠에스은행',1,1,'2026-01-01','2027-12-31','active',NULL,'other'),
 (14,'MA-2026-014','피엠에스병원',2,2,'2026-01-01','2027-12-31','active',NULL,'maint'),
 (15,'MA-2026-015','피엠에스은행',1,1,'2026-01-01','2027-12-31','active',NULL,'maint'),
 (16,'MA-2026-016','피엠에스은행 부산센터',1,1,'2026-01-01','2027-12-31','active',NULL,'maint'),
 (17,'MA-2026-017','신규고객사',4,4,'2026-06-01','2028-05-31','active',NULL,'maint')");
$pdo->exec("INSERT INTO cms_backs (id,b_no,mnt_id,vendor_name,contract_no,sla,start_date,end_date) VALUES (1,'BC-2026-001',11,'한국넷앱파트너','NP-7788','4H','2026-01-01','2027-12-31')");
$pdo->exec("INSERT INTO pms_bcontract (customer_name,equip_model,serial_no,vendor,contract_no,sla,start_date,end_date,is_active) VALUES ('피엠에스은행','FAS2720','SND555','PMS백계약사','PB-55','NBD','2026-01-01','2027-12-31',1)");
$pdo->exec("INSERT INTO cms_warranty (id,w_no,partner_id,site_name,equip_name,maker,model,serial_no,location,delivery_date,w_start,w_end,state,mnt_id) VALUES
 (5,'WR-2025-005',1,'피엠에스은행','FAS2820 HA','NetApp','FAS2820','SNW500','본점','2024-07-01','2024-07-01','2027-06-30','active',11),
 (6,'WR-2026-006',1,'피엠에스은행','AFF C30 HA','NetApp','AFF C30','SNWTY6','본점 2층','2026-03-02','2026-03-02','2029-03-01','active',NULL),
 (7,'WR-2022-007',1,'피엠에스은행','FAS2650','NetApp','FAS2650','SNWEXP7','','2022-01-01','2022-01-01','2025-01-01','active',NULL),
 (8,'WR-2026-008',3,'피엠에스은행','E2824','NetApp','E2824','SNRES8','','2026-05-01','2026-05-01','2029-05-01','active',NULL)");
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,src,warranty_id,back_id,maker,equip_name,model,serial_no,back_mode,location,w_start,w_end) VALUES
 (101,11,'pms',NULL,1,'NetApp','AFF A250','AFF A250','SNB100','back','본점 전산실',NULL,NULL),
 (102,11,'pms',NULL,NULL,'NetApp','FAS2720','FAS2720','SND555','back','DR 센터',NULL,NULL),
 (103,11,'warranty',5,NULL,'NetApp','FAS2820 HA','FAS2820','SNW500','self','본점','2024-07-01','2027-06-30'),
 (107,11,'pms',NULL,NULL,'NetApp','FAS8200','FAS8200','SNC777','back','본점 전산실',NULL,NULL),
 (100,10,'manual',NULL,NULL,'NetApp','옛 계약 장비','FAS2240','SNOLDREN','back','',NULL,NULL),
 (104,12,'pms',NULL,NULL,'NetApp','해지 장비','FAS2554','SNTERM4','back','평택',NULL,NULL),
 (105,13,'manual',NULL,NULL,'NetApp','기타 매출 품목','X','SNOTHER','back','',NULL,NULL),
 (108,14,'pms',NULL,NULL,'NetApp','FAS2750','FAS2750','SNA001, SNA002','back','평택 IDC',NULL,NULL),
 (110,15,'pms',NULL,NULL,'NetApp','AFF A150','AFF A150','SNG150','back','부산',NULL,NULL),
 (114,16,'pms',NULL,NULL,'NetApp','AFF A20','AFF A20','SNBUSAN','back','부산 2층',NULL,NULL)");
$cmsN = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM cms_mnt_equip)+(SELECT COUNT(*) FROM cms_warranty)+(SELECT COUNT(*) FROM cms_backs)')->fetchColumn();
$TKP = post('collect/login', ['username' => 'eng1', 'password' => E2E_PW, 'device' => 'FIELD-PMS'], 'view1')[1]['token'] ?? '';
// (준비) 동기화를 켜기 전: 수집기가 먼저 자동 등록한 은행 장비 + 예전(2.1.0 까지) PMS 장비 표 연동이 남긴 장비·설정·기록
$r = $ctok('POST', 'collect/sync', $TKP, ['customer_id' => $cPms, 'equipment_name' => 'bank-cl1', 'serial' => 'SND555', 'mode' => 'cdot', 'collected_at' => '2026-12-14 10:30:00'], ['bank-cl1_pms.log', $insp('bank-cl1')]);
$EB = (int)($r[1]['equipment']['id'] ?? 0); ok('(준비) 동기화 전 수집기 자동 등록 장비 bank-cl1 (S/N SND555)', $r[0] === 200 && ($r[1]['equipment']['created'] ?? 0) === true, $r);
$old = function ($name, $serial, $model, $pid, $memo = 'PMS 유지보수 대상장비에서 가져옴') use ($pdo, $cPms) {
    $id = (int)(post("customers/$cPms/equipment", ['name' => $name, 'serial' => $serial, 'model' => $model, 'vendor' => 'NetApp'], 'eng1')[1]['id'] ?? 0);
    $pdo->exec("UPDATE mrs_equipment SET pms_eq_id='$pid', memo='$memo', pms_maint=1, pms_base='', pms_synced_at='2026-12-17 09:00:00' WHERE id=$id"); return $id; };
$O1 = $old('AFF A250', 'SNB100', 'AFF A250', '9002'); $O2 = $old('본점-8200', '', 'FAS8200', '9004'); $O3 = $old('FAS2240', 'SNOLD1', 'FAS2240', '9003'); $O4 = $old('old-cl9', 'SNOLD9', 'FAS2552', '9005'); $O5 = $old('mrs-own', 'SNOWN5', 'FAS2620', '9011', '수집기 자동 등록');
$r = $ctok('POST', 'collect/sync', $TKP, ['customer_id' => $cPms, 'equipment_id' => $O4], ['old9.log', $insp('old-cl9')]);
ok('(준비) 예전 PMS 번호로 이어진 장비 5대 (그중 old-cl9 는 로그가 있음)', $O1 && $O2 && $O3 && $O4 && $O5 && $r[0] === 200 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_log_file WHERE equipment_id=$O4")->fetchColumn() > 0, [$O1, $O2, $O3, $O4, $O5, detail($r)]);
// 2.1.0 까지의 DB 모양: pms_echo 열(PMS [MRS 연동] 줄과 이어 둔 장비), mrs_site.pms_name 열(PMS 사이트 이름으로 만든 센터), 예전 PMS 번호의 '다시 가져오지 않음' 기록, PMS 장비 표 설정
$pdo->exec("ALTER TABLE mrs_equipment ADD COLUMN pms_echo INT NOT NULL DEFAULT 0"); $pdo->exec("ALTER TABLE mrs_site ADD COLUMN pms_name VARCHAR(100)");
$pdo->exec("UPDATE mrs_equipment SET pms_eq_id='9010', pms_echo=1, pms_base='{}' WHERE id=$EN");
$pdo->exec("INSERT INTO mrs_pms_eq_skip (pms_eq_id, customer_id, name, serial, reason, by_user, created_at) VALUES ('9009', $cPms, '예전 지운 장비', 'SNX9', 'MRS 에서 삭제', 1, '2026-12-17 10:00:00'), ('m999', $cPms, 'CMS 지운 장비', 'SNX8', 'MRS 에서 삭제', 1, '2026-12-19 10:00:00')");
$pdo->exec("DELETE FROM mrs_setting WHERE k='pms_eq_map'"); $pdo->exec("INSERT INTO mrs_setting (k, v, is_secret) VALUES ('pms_eq_map', '{\"table\":\"pms_equip\",\"cols\":{\"id\":\"id\",\"customer\":\"customer_id\"},\"auto\":1,\"v\":2}', 0)");
$pdo->exec("UPDATE mrs_setting SET v='46' WHERE k='schema_v'");
$S = get('pms-eq/setup')[1]; // 2.1.1 로 올리면 한 번만 정리 (v47)
$ecols = $pdo->query("PRAGMA table_info(mrs_equipment)")->fetchAll(PDO::FETCH_COLUMN, 1); $scols = $pdo->query("PRAGMA table_info(mrs_site)")->fetchAll(PDO::FETCH_COLUMN, 1);
ok('2.1.1 정리(v47): 안 쓰는 열 pms_echo·mrs_site.pms_name 을 지움', !in_array('pms_echo', $ecols, true) && !in_array('pms_name', $scols, true) && $pdo->query("SELECT v FROM mrs_setting WHERE k='schema_v'")->fetchColumn() === '50', [$ecols, $scols]); // 2.2.0 에서 스키마 v50 (클릭 기록 표)
eq('2.1.1 정리: PMS [MRS 연동] 줄과 이어 두던 장비는 PMS 연결만 뗌 (장비·이름은 그대로)', array_values(one_row($pdo, "SELECT pms_eq_id, pms_base FROM mrs_equipment WHERE id=$EN")), [null, null]);
eq("2.1.1 정리: 예전 PMS 번호의 '다시 가져오지 않음' 기록은 지우고 CMS 번호 기록은 둠", $pdo->query("SELECT pms_eq_id FROM mrs_pms_eq_skip ORDER BY id")->fetchAll(PDO::FETCH_COLUMN), ['m999']);
ok('2.1.1 정리: 예전 PMS 장비 표 설정은 CMS 원본으로 바꾸되 자동 동기화는 끔 (관리자가 미리 보기로 먼저 확인)', ($S['map']['table'] ?? '') === '@cms' && empty($S['map']['auto']) && !isset($S['map']['cols']) && ($S['map']['from_pms'] ?? '') === 'pms_equip' && ($S['ready'] ?? false) === true, $S['map'] ?? $S);
ok('설정 화면: CMS 표(워런티·백계약 포함)를 알아보고, 예전 PMS 번호로 이어진 장비 5대가 남았다고 알림, PMS 표 고르기는 없음', ($S['cms']['ok'] ?? false) && $S['cms']['warranty'] && $S['cms']['backs'] && ($S['old_links'] ?? 0) === 5 && !isset($S['tables']) && !isset($S['fields']), $S);
$pdo->exec("DELETE FROM mrs_pms_eq_skip");
eq('설정 화면은 관리자만', put('pms-eq/setup', ['table' => '@cms'], 'eng1')[0], 403);
eq('예전 PMS 장비 표는 이제 원본으로 못 고름', put('pms-eq/setup', ['table' => 'pms_bcontract'])[0], 400);
$r = put('pms-eq/setup', ['table' => '@cms', 'auto' => false]); ok('원본 CMS 고객장비운용현황 (칸 고르기 없이)', $r[0] === 200 && ($r[1]['ready'] ?? false) === true, $r);
eq('상태: 원본 이름 CMS', get('pms-eq/status', 'eng1')[1]['src'] ?? '', 'CMS');
$eqN = (int)$pdo->query('SELECT COUNT(*) FROM mrs_equipment')->fetchColumn();
eq('조회자는 동기화 못 함', post('pms-eq/sync', ['dry' => 1], 'view1')[0], 403);
$p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1];
$nn = array_column($p['new'] ?? [], null, 'serial'); $lk = array_column($p['link'] ?? [], 'by', 'id'); $cl = array_column($p['cleanup'] ?? [], null, 'id');
ok('미리 보기: 새로 6대 (워런티 SNW500·SNWTY6·SNRES8, 병원 FAS2750, 은행 AFF A150·부산센터 AFF A20), 대상 아님 2대(해지 계약·만료 워런티)',
    count($nn) === 6 && isset($nn['SNW500'], $nn['SNWTY6'], $nn['SNRES8'], $nn['SNA001, SNA002'], $nn['SNG150'], $nn['SNBUSAN']) && ($p['not_target'] ?? 0) === 2 && ($p['total'] ?? 0) === 11, [$p['new'] ?? $p, $p['not_target'] ?? null, $p['total'] ?? null]);
eq('미리 보기 (고객 기준, 사용자 2026-12-19 "CMS의 고객(사이트 기준)으로 동기화", 카드 답 "거래처 = 고객, 사이트 = 센터"): CMS 고객 3곳, 새 고객 2곳(병원·장비 없는 신규고객사), 은행은 PMS 고객 번호로 이음, 새 센터는 거래처 이름과 다른 설치 사이트만',
    [$p['customers'] ?? 0, array_column($p['cust_new'] ?? [], 'name'), array_column($p['cust_link'] ?? [], 'by', 'name'), array_column($p['site_new'] ?? [], 'name'), $nn['SNBUSAN']['site'] ?? ''],
    [3, ['피엠에스병원', '신규고객사'], ['피엠에스은행' => 'PMS 고객 번호'], ['피엠에스은행 부산센터'], '피엠에스은행 부산센터']);
ok('미리 보기: 워런티로만 있는 장비(SNWTY6)는 "워런티 장비(점검 대상 아님)", 유지보수로 넘어간 워런티 장비(SNW500)는 유지보수 대상 + 워런티', $nn['SNWTY6']['maint'] === false && $nn['SNWTY6']['warranty'] === true && $nn['SNW500']['maint'] === true && $nn['SNW500']['warranty'] === true, $nn);
ok('미리 보기: 수집기 장비(S/N 같음)와 예전 PMS 장비(같은 S/N · S/N 이 비었으면 같은 모델이 꼭 하나)를 CMS 장비와 이음 (새로 만들지 않음)',
    ($lk[$EB] ?? '') === '시리얼' && ($lk[$O1] ?? '') === '시리얼 (원본 번호 9002 → m101)' && ($lk[$O2] ?? '') === '모델 (원본 번호 9004 → m107)' && count($lk) === 3, $p['link'] ?? $p);
ok('미리 보기: 예전 PMS 연동 정리 3대 — 기록 없는 PMS 장비는 지움, 로그가 있는 장비·MRS 가 먼저 만든 장비는 남기고 연결만 뗌',
    count($cl) === 3 && ($cl[$O3]['act'] ?? '') === 'delete' && ($cl[$O4]['act'] ?? '') === 'unlink' && strpos($cl[$O4]['why'] ?? '', '로그') !== false && ($cl[$O5]['act'] ?? '') === 'unlink' && ($cl[$O3]['old'] ?? '') === '9003' && !count($p['gone'] ?? []), [$p['cleanup'] ?? $p, $p['gone'] ?? null]);
ok('갱신되어 다음 계약이 있는 예전 계약 줄·기타 매출 계약은 읽지 않음', !isset($nn['SNOLDREN']) && !isset($nn['SNOTHER']), array_keys($nn));
eq('미리 보기는 아무것도 바꾸지 않음', [(int)$pdo->query('SELECT COUNT(*) FROM mrs_equipment')->fetchColumn(), (string)$pdo->query("SELECT pms_eq_id FROM mrs_equipment WHERE id=$O1")->fetchColumn()], [$eqN, '9002']);
$p = post('pms-eq/sync', ['customer_id' => $cPms, 'clean' => 1], 'eng1')[1];
ok('고객 한 곳(은행)만 동기화: 그 고객을 CMS 거래처와 잇고 그 고객 장비만 가져오되, 다른 고객은 만들지 않고 예전 PMS 연동도 정리하지 않음', !count($p['cleanup'] ?? []) && (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$O3")->fetchColumn() === 1 && count($p['link'] ?? []) === 3 && count($p['new'] ?? []) === 5 && !count($p['cust_new'] ?? []) && count($p['cust_link'] ?? []) === 1, $p);
$p = post('pms-eq/sync', [], 'eng1')[1];
ok('[동기화 실행]에 정리 요청(clean)이 없으면 정리 목록만 보여 주고 지우지 않음 (남은 병원 고객·장비, 장비 없는 신규고객사는 가져옴)', count($p['cleanup'] ?? []) === 3 && ($p['cleaned'] ?? 1) === 0 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$O3")->fetchColumn() === 1 && count($p['new'] ?? []) === 1 && ($p['new'][0]['pid'] ?? '') === 'm108' && count($p['cust_new'] ?? []) === 2, $p);
$p = post('pms-eq/sync', ['clean' => 1], 'eng1')[1];
$o4 = one_row($pdo, "SELECT pms_eq_id, maint_off_at, maint_off_reason, disposed_at FROM mrs_equipment WHERE id=$O4"); $o5 = one_row($pdo, "SELECT pms_eq_id, maint_off_at FROM mrs_equipment WHERE id=$O5");
ok('[동기화 실행] 예전 PMS 연동 정리: 기록 없는 PMS 장비는 지움, 로그 있는 장비는 남기고 PMS 연결을 떼고 유지보수 중단, MRS 장비는 연결만 뗌',
    ($p['cleaned'] ?? 0) === 3 && !(int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE id=$O3")->fetchColumn() && $o4 && $o4['pms_eq_id'] === null && strpos((string)$o4['maint_off_reason'], 'CMS 에 없는 예전 PMS 연동 장비') === 0 && !$o4['disposed_at'] && (int)$pdo->query("SELECT COUNT(*) FROM mrs_log_file WHERE equipment_id=$O4")->fetchColumn() > 0 && $o5['pms_eq_id'] === null && !$o5['maint_off_at'], [$p['cleanup'] ?? $p, $o4, $o5]);
eq('정리 뒤 예전 PMS 번호로 이어진 장비 0대, 다시 동기화해도 정리할 것 없음', [get('pms-eq/setup')[1]['old_links'] ?? -1, count(post('pms-eq/sync', ['dry' => 1], 'eng1')[1]['cleanup'] ?? [1])], [0, 0]);
has('감사 기록에 예전 PMS 연동 정리', json_encode(get('audit?q=' . urlencode('예전 PMS 연동 정리'), 'admin')[1], JSON_UNESCAPED_UNICODE), 'old-cl9');
$cH = (int)$pdo->query("SELECT id FROM mrs_customer WHERE legacy_customer_id='502'")->fetchColumn();
ok('PMS 고객(피엠에스병원)이 MRS 에 없으면 PMS 고객과 이어서 만듦 (CMS 사이트의 공유 거래처 = PMS 고객 번호)', $cH > 0);
$h1 = get("customers/$cH")[1]['equipment'][0] ?? [];
$cN = (int)$pdo->query("SELECT id FROM mrs_customer WHERE name='신규고객사'")->fetchColumn(); $CN4 = $cN ? get("customers/$cN")[1] : [];
eq('장비가 없어도 CMS 계약이 살아 있는 거래처는 MRS 고객으로 (주소·담당자는 CMS 거래처 값, CMS 표시)', [$CN4['address'] ?? '', $CN4['contacts'][0]['name'] ?? '', $CN4['contacts'][0]['email'] ?? '', count($CN4['equipment'] ?? [1]), $CN4['cms_linked'] ?? false, $CN4['linked'] ?? true],
    ['대전 유성구 4', '김담당', 'kim@new.example', 0, true, false]);
eq('MRS 고객은 CMS 거래처 번호로 이어 둠 (은행 1 · 병원 2 · 신규 4), 리셀러(매출처만)는 고객이 아님', [(int)$pdo->query("SELECT cms_partner_id FROM mrs_customer WHERE id=$cPms")->fetchColumn(), (int)$pdo->query("SELECT cms_partner_id FROM mrs_customer WHERE id=$cH")->fetchColumn(), (int)$pdo->query("SELECT cms_partner_id FROM mrs_customer WHERE id=$cN")->fetchColumn(), (int)$pdo->query("SELECT COUNT(*) FROM mrs_customer WHERE name='리셀러상사'")->fetchColumn()], [1, 2, 4, 0]);
$sBs = (int)$pdo->query("SELECT id FROM mrs_site WHERE customer_id=$cPms AND name='피엠에스은행 부산센터'")->fetchColumn();
eq('설치 사이트가 거래처 이름과 다른 계약 → 그 고객의 센터로 만들고 장비를 넣음 (CMS 표시)', [$sBs > 0, (int)$pdo->query("SELECT site_id FROM mrs_equipment WHERE pms_eq_id='m114'")->fetchColumn() === $sBs, (string)$pdo->query("SELECT cms_site FROM mrs_site WHERE id=$sBs")->fetchColumn(), (int)$pdo->query("SELECT COUNT(*) FROM mrs_site WHERE customer_id=$cPms AND name='피엠에스은행'")->fetchColumn()], [true, true, '피엠에스은행 부산센터', 0]);
eq('새로 가져온 장비: CMS 장비명·S/N·위치·유지보수 구분·CMS 표시·유지보수 기간', [$h1['name'] ?? '', $h1['serial'] ?? '', $h1['location'] ?? '', $h1['equip_class'] ?? '', $h1['pms'] ?? false, $h1['pms_lock'] ?? false, $h1['pms_src'] ?? '', $h1['pms_base']['end'] ?? '', $h1['pms_eq_id'] ?? ''],
    ['FAS2750', 'SNA001, SNA002', '평택 IDC', 'maint', true, true, 'CMS', '2027-12-31', 'm108']);
$C = get("customers/$cPms", 'eng1')[1]; $ce = []; foreach ($C['equipment'] ?? [] as $e) $ce[$e['id']] = $e;
eq('수집기가 먼저 만든 장비와 합침: 이름(클러스터 이름)은 MRS 것, 모델·위치는 CMS 것', [$ce[$EB]['name'] ?? '', $ce[$EB]['model'] ?? '', $ce[$EB]['location'] ?? '', $ce[$EB]['pms_eq_id'] ?? '', count(array_filter($ce, function ($e) { return strpos($e['serial'], 'SND555') !== false; }))], ['bank-cl1', 'FAS2720', 'DR 센터', 'm102', 1]);
eq('예전 PMS 장비는 CMS 번호로 옮겨 이어짐 (S/N 이 빈 장비는 CMS S/N 으로 채움, 메모의 PMS 문구도 바꿈)', [$ce[$O1]['pms_eq_id'] ?? '', $ce[$O2]['pms_eq_id'] ?? '', $ce[$O2]['serial'] ?? '', $ce[$O2]['name'] ?? '', $ce[$O1]['memo'] ?? ''], ['m101', 'm107', 'SNC777', '본점-8200', 'CMS 유지보수 대상장비 (예전 PMS 연동에서 옮김)']);
$b = $ce[$O1] ?? [];
ok('유지보수 대상장비 + CMS 백계약: "백계약 중" 표시, 계약 정보(번호·업체·SLA·기간), 구분 유지보수로 고정', $b['bc'] === true && ($b['bc_info']['no'] ?? '') === 'BC-2026-001' && ($b['bc_info']['vendor'] ?? '') === '한국넷앱파트너' && ($b['bc_info']['sla'] ?? '') === '4H' && ($b['bc_info']['end'] ?? '') === '2027-12-31' && $b['equip_class'] === 'maint' && $b['pms_lock'] === true && $b['warranty'] === false, $b);
$d5 = $ce[$EB] ?? [];
ok('CMS 백계약이 없으면 PMS 백계약(같은 S/N)으로 "백계약 중" (CMS 화면 규칙과 같음)', $d5['bc'] === true && ($d5['bc_info']['from'] ?? '') === 'PMS 백계약' && ($d5['bc_info']['no'] ?? '') === 'PB-55', $d5);
$bs = []; foreach ($ce as $e) $bs[$e['serial']] = $e;
$w5 = $bs['SNW500'] ?? [];
ok('워런티에서 유지보수로 넘어간 장비: 유지보수 대상장비 + 워런티 표시(만료일), 진행 형태 자체라 백계약 없음', $w5 && $w5['equip_class'] === 'maint' && $w5['warranty'] === true && $w5['warranty_end'] === '2027-06-30' && $w5['bc'] === false && $w5['pms_eq_id'] === 'w5' && $w5['installed_at'] === '2024-07-01', $w5);
$w6 = $bs['SNWTY6'] ?? [];
ok('워런티 장비: 구분 "워런티 장비"로 들어오고 점검 대상(유지보수) 아님, 워런티 표시는 항상, 구분은 잠그지 않음', $w6 && $w6['equip_class'] === 'warranty' && $w6['equip_class_label'] === '워런티 장비' && $w6['warranty'] === true && $w6['pms_lock'] === false && $w6['name'] === 'AFF C30 HA', $w6);
ok('리셀러가 매출처인 워런티 장비도 사이트 이름으로 고객을 찾음', isset($bs['SNRES8']) && $bs['SNRES8']['equip_class'] === 'warranty', array_keys($bs));
ok('해지된 계약·만료된 워런티 장비는 가져오지 않음', !isset($bs['SNTERM4']) && !isset($bs['SNWEXP7']) && !(int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE serial='SNTERM4'")->fetchColumn());
$p = post('pms-eq/sync', [], 'eng1')[1];
ok('다시 동기화: 바뀐 것 없음 (중복 없음)', !count($p['new']) && !count($p['link']) && !count($p['update']) && !count($p['gone']) && ($p['same'] ?? 0) === 9 && !count($p['cust_new']) && !count($p['site_new']), $p);
$r = put('equipment/' . $w6['id'], ['name' => $w6['name'], 'equip_class' => 'maint', 'serial' => $w6['serial'], 'model' => $w6['model'], 'vendor' => $w6['vendor']], 'eng1');
ok('워런티 장비를 엔지니어가 유지보수 대상장비로 골라 넣을 수 있음 (선택 가능)', $r[0] === 200 && ($r[1]['equip_class'] ?? '') === 'maint' && ($r[1]['warranty'] ?? false) === true, $r);
post('pms-eq/sync', [], 'eng1');
eq('다시 동기화해도 엔지니어가 고른 구분 그대로, 워런티 표시도 그대로', array_values(one_row($pdo, "SELECT equip_class, warranty_on FROM mrs_equipment WHERE id=" . (int)$w6['id'])), ['maint', 1]);
// 가져온 뒤 MRS 에서 고치기: CMS 값이 그대로면 MRS 값 유지, CMS 가 바뀌면 CMS 값으로
$eA = $O1;
$r = put("equipment/$eA", ['name' => '본점-A250', 'model' => 'AFF A250 (메모)', 'serial' => 'SNB100', 'vendor' => 'NetApp', 'equip_class' => 'percall', 'mgmt_host' => '10.1.1.10']);
eq('MRS 에서 수정 가능 (이름·모델·관리 IP). 구분은 CMS 유지보수 대상장비라 유지보수로 고정', [$r[0], $r[1]['name'] ?? '', $r[1]['model'] ?? '', $r[1]['mgmt_host'] ?? '', $r[1]['equip_class'] ?? ''], [200, '본점-A250', 'AFF A250 (메모)', '10.1.1.10', 'maint']);
post('pms-eq/sync', [], 'eng1'); $a = one_row($pdo, "SELECT name, model, mgmt_host FROM mrs_equipment WHERE id=$eA");
eq('CMS 값이 그대로면 MRS 에서 고친 값을 그대로 둠', [$a['name'], $a['model'], $a['mgmt_host']], ['본점-A250', 'AFF A250 (메모)', '10.1.1.10']);
$pdo->exec("UPDATE cms_mnt_equip SET model='AFF A400', equip_name='CMS 새 이름' WHERE id=101");
$p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1];
ok('미리 보기: CMS 모델이 바뀌면 MRS 에서 고친 값을 CMS 값으로 바꾼다고 표시', ($p['update'][0]['changes'][0]['to'] ?? '') === 'AFF A400' && ($p['update'][0]['changes'][0]['edited'] ?? false) === true, $p['update'] ?? null);
post('pms-eq/sync', [], 'eng1'); $a = one_row($pdo, "SELECT name, model, mgmt_host FROM mrs_equipment WHERE id=$eA");
eq('CMS 가 주: CMS 값이 바뀌면 CMS 값으로, 시스템명(CMS 장비명이 바뀌어도)·관리 IP 는 MRS 것 그대로', [$a['name'], $a['model'], $a['mgmt_host']], ['본점-A250', 'AFF A400', '10.1.1.10']);
// 수집기와 충돌 없음
$r = $ctok('POST', 'collect/sync', $TKP, ['customer_id' => $cPms, 'equipment_name' => 'a250-다른이름', 'serial' => 'SNB100', 'mode' => 'cdot'], ['a250.log', $insp('a250x')]);
ok('수집기가 CMS 장비의 S/N 으로 올리면 그 장비에 올림 (새 장비 안 만듦)', $r[0] === 200 && ($r[1]['equipment']['id'] ?? 0) === $eA && ($r[1]['equipment']['created'] ?? true) === false, $r);
$r = $ctok('POST', 'collect/sync', $TKP, ['customer_id' => $cPms, 'equipment_name' => 'temp-cl9', 'serial' => 'SNZ999', 'mode' => 'cdot'], ['temp.log', $insp('temp-cl9')]);
$EZ = (int)($r[1]['equipment']['id'] ?? 0);
eq('CMS 장비에 없는 장비를 수집기가 올리면 자체 지원으로 자동 등록 (사용자 2026-12-16 "대상 밖은 자체 지원일 경우가 대부분")', [$r[0], $r[1]['equipment']['created'] ?? null, $pdo->query("SELECT equip_class FROM mrs_equipment WHERE id=$EZ")->fetchColumn()], [200, true, 'self']);
$cat = $ctok('GET', 'collect/catalog?scope=mine', $TKP)[1]; $ct = [];
foreach ($cat['customers'] ?? [] as $c) if ($c['id'] === $cPms) foreach ($c['equipment'] as $e) $ct[$e['id']] = $e;
eq('수집기 목록(정·부)에 CMS 장비가 같은 번호로 하나만, 표시·구분 포함', [isset($ct[$eA]), $ct[$eA]['pms'] ?? null, $ct[$eA]['equip_class'] ?? '', $ct[$EZ]['equip_class'] ?? '', count(array_filter($ct, function ($e) { return $e['serial'] === 'SNB100'; }))], [true, true, 'maint', 'self', 1]);
// 대상장비 이외는 MRS 에서 직접 추가
eq('같은 S/N 의 CMS 장비가 있으면 직접 추가해도 새로 만들지 않음 (409)', post("customers/$cPms/equipment", ['name' => '중복시도', 'serial' => 'SNB100'], 'eng1')[0], 409);
$r = post("customers/$cPms/equipment", ['name' => '퍼콜-장비', 'serial' => 'SNP001', 'equip_class' => 'percall'], 'eng1');
eq('대상장비 이외(퍼콜) 직접 추가', [$r[0], $r[1]['equip_class'] ?? '', $r[1]['pms'] ?? null], [200, 'percall', false]);
$r = post("customers/$cPms/equipment", ['name' => '잠시지원-장비'], 'eng1');
eq('구분을 안 고르면 CMS 동기화 중에는 자체 지원', [$r[0], $r[1]['equip_class'] ?? '', $r[1]['equip_class_label'] ?? ''], [200, 'self', '자체 지원']);
$r = post("customers/$cPms/equipment", ['name' => '기타-장비', 'equip_class' => 'adhoc'], 'eng1');
eq('드문 경우는 기타 장비로 등록 (사용자 2026-12-16 "임의 장비 보다 기타 장비로")', [$r[0], $r[1]['equip_class'] ?? '', $r[1]['equip_class_label'] ?? ''], [200, 'adhoc', '기타 장비']);
$r = put("equipment/" . (int)$r[1]['id'], ['name' => '기타-장비', 'equip_class' => 'self'], 'eng1');
eq('등록한 뒤 자체 지원으로 바꿀 수 있음', [$r[0], $r[1]['equip_class'] ?? ''], [200, 'self']);
ok('고객 현황표에 자체 지원 수', (function () use ($cPms) { foreach (get('customers?scope=all', 'eng1')[1] as $c) if ($c['id'] === $cPms) return ($c['self_count'] ?? 0) >= 3; return false; })());
eq('고객 화면에 CMS 동기화 켜짐 표시 (장비 추가 기본 = 자체 지원)', get("customers/$cPms")[1]['pms_eq_on'] ?? null, true);
// 같은 S/N 이 다른 고객에 있으면 확인 필요 (새로 만들지 않음)
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,maker,equip_name,model,serial_no) VALUES (109,14,'NetApp','FAS2820','FAS2820','SNZ999')");
$p = post('pms-eq/sync', [], 'eng1')[1];
ok('같은 S/N 이 다른 고객 장비에 있으면 만들지 않고 확인 필요로 알림', count($p['conflict'] ?? []) === 1 && ($p['conflict'][0]['equipment_id'] ?? 0) === $EZ && !count($p['new']), $p['conflict'] ?? $p);
// CMS 대상에서 빠지면 지우지 않고 유지보수 중단, 돌아오면 다시
$eG = (int)$pdo->query("SELECT id FROM mrs_equipment WHERE pms_eq_id='m110'")->fetchColumn();
$pdo->exec("UPDATE cms_mnt_contracts SET state='terminated' WHERE id=15");
$p = post('pms-eq/sync', [], 'eng1')[1]; $a = one_row($pdo, "SELECT maint_off_at, maint_off_reason, pms_gone_at FROM mrs_equipment WHERE id=$eG");
ok('CMS 계약 해지 → 장비는 남기고 유지보수 중단 (사유: CMS 유지보수 대상에서 빠짐)', count($p['gone'] ?? []) === 1 && $a['maint_off_at'] && strpos($a['maint_off_reason'], 'CMS 유지보수 대상에서 빠짐') === 0 && $a['pms_gone_at'], $a);
eq('대상에서 빠진 장비는 구분을 다시 바꿀 수 있음', put("equipment/$eG", ['name' => 'AFF A150', 'equip_class' => 'percall'])[1]['equip_class'] ?? '', 'percall');
$pdo->exec("UPDATE cms_mnt_contracts SET state='active' WHERE id=15");
$p = post('pms-eq/sync', [], 'eng1')[1]; $a = one_row($pdo, "SELECT maint_off_at, equip_class, pms_gone_at FROM mrs_equipment WHERE id=$eG");
ok('다시 CMS 대상 → 유지보수 중단이 풀리고 유지보수 대상장비로', count($p['back'] ?? []) === 1 && !$a['maint_off_at'] && $a['equip_class'] === 'maint' && !$a['pms_gone_at'], $a);
// MRS 에서 지운 CMS 장비는 다시 가져오지 않음 → [다시 가져오기]
$r = del('equipment/' . (int)$h1['id'], [], 'eng1'); ok('CMS 에서 가져온 장비도 MRS 에서 삭제 가능', $r[0] === 200 && ($r[1]['deleted'] ?? false), $r);
$p = post('pms-eq/sync', [], 'eng1')[1];
ok('지운 CMS 장비는 다음 동기화 때 되살리지 않음', !count($p['new']) && count($p['skipped'] ?? []) === 1, $p);
$sk = get('pms-eq/status', 'eng1')[1]['skipped'] ?? [];
ok('다시 가져오지 않는 목록에 표시', ($sk[0]['pms_eq_id'] ?? '') === 'm108', $sk);
del('pms-eq/skip/' . (int)($sk[0]['id'] ?? 0), [], 'eng1'); $p = post('pms-eq/sync', [], 'eng1')[1];
ok('[다시 가져오기] → 다음 동기화 때 새로 가져옴', count($p['new'] ?? []) === 1 && ($p['new'][0]['pid'] ?? '') === 'm108', $p['new'] ?? $p);
// 자동 동기화: 고객 현황·수집기 목록·대시보드를 열 때 한 시간에 한 번 (켰을 때)
put('pms-eq/setup', ['table' => '@cms', 'auto' => true]);
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,maker,equip_name,model,serial_no) VALUES (111,11,'NetApp','AFF C250','AFF C250','SNAUTO8')");
get('customers', 'eng1'); eq('마지막 동기화가 한 시간 안이면 자동으로 다시 돌지 않음', (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE serial='SNAUTO8'")->fetchColumn(), 0);
$pdo->exec("UPDATE mrs_setting SET v='{\"at\":\"2020-01-01 00:00:00\"}' WHERE k='pms_eq_last'");
get('customers', 'eng1'); eq('한 시간이 지나 고객 현황을 열면 자동 동기화', (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE serial='SNAUTO8'")->fetchColumn(), 1);
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,maker,equip_name,model,serial_no) VALUES (112,11,'NetApp','AFF C800','AFF C800','SNAUTO9')");
$pdo->exec("UPDATE mrs_setting SET v='{\"at\":\"2020-01-01 00:00:00\"}' WHERE k='pms_eq_last'");
$ctok('GET', 'collect/catalog?scope=mine', $TKP); eq('수집기가 목록을 받을 때도 자동 동기화 (수집기가 같은 장비를 따로 만들지 않게)', (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE serial='SNAUTO9'")->fetchColumn(), 1);
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,maker,equip_name,model,serial_no) VALUES (113,11,'NetApp','AFF A90','AFF A90','SNAUTO10')");
$pdo->exec("UPDATE mrs_setting SET v='{\"at\":\"2020-01-01 00:00:00\"}' WHERE k='pms_eq_last'");
get('dashboard', 'eng1'); eq('대시보드(첫 화면)를 열 때도 자동 동기화', (int)$pdo->query("SELECT COUNT(*) FROM mrs_equipment WHERE serial='SNAUTO10'")->fetchColumn(), 1);
$pdo->exec("DELETE FROM cms_mnt_equip WHERE id=112"); $pdo->exec("UPDATE mrs_setting SET v='{\"at\":\"2020-01-01 00:00:00\"}' WHERE k='pms_eq_last'");
get('dashboard', 'eng1'); $a9 = one_row($pdo, "SELECT maint_off_reason, disposed_at FROM mrs_equipment WHERE serial='SNAUTO9'");
ok('CMS 에서 장비 줄을 지워도 MRS 는 지우지 않고 유지보수 대상에서 빠짐 (사용자 2026-12-16 "빠지는 장비는 유지보수 대상 장비에서 빠지는 프로세스로")', $a9 && strpos((string)$a9['maint_off_reason'], 'CMS 에 없음') !== false && !$a9['disposed_at'], $a9);
put('pms-eq/setup', ['table' => '@cms', 'auto' => false]);
// CMS 에서 워런티 장비를 유지보수 계약으로 넘김 → 같은 MRS 장비가 유지보수 대상장비로
$pdo->exec("UPDATE cms_warranty SET mnt_id=11 WHERE id=8");
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,src,warranty_id,maker,equip_name,model,serial_no,back_mode,w_start,w_end) VALUES (106,11,'warranty',8,'NetApp','E2824','E2824','SNRES8','back','2026-05-01','2029-05-01')");
$e8 = (int)$pdo->query("SELECT id FROM mrs_equipment WHERE serial='SNRES8'")->fetchColumn(); post('pms-eq/sync', [], 'eng1'); $x8 = one_row($pdo, "SELECT id, equip_class, pms_eq_id, pms_maint, warranty_on FROM mrs_equipment WHERE serial='SNRES8'");
ok('CMS 에서 워런티 장비가 유지보수 계약으로 넘어가면 같은 MRS 장비가 유지보수 대상장비로 (워런티 표시 유지)', $x8 && (int)$x8['id'] === $e8 && $x8['equip_class'] === 'maint' && (int)$x8['pms_maint'] === 1 && (int)$x8['warranty_on'] === 1 && $x8['pms_eq_id'] === 'w8', $x8);
// 백계약 종료 → 표시 없어짐
$pdo->exec("UPDATE cms_backs SET end_date='2025-12-31' WHERE id=1"); $p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1];
ok('미리 보기: 백계약이 끝나면 "백계약 중 → 없음"으로 바뀐다고 알림', (bool)array_filter($p['update'] ?? [], function ($u) { return (bool)array_filter($u['changes'], function ($c) { return $c['field'] === 'bc' && $c['to'] === '없음'; }); }), $p['update'] ?? $p);
post('pms-eq/sync', [], 'eng1'); eq('백계약이 끝난 장비는 "백계약 중" 표시가 없어짐', (int)$pdo->query("SELECT bc_on FROM mrs_equipment WHERE pms_eq_id='m101'")->fetchColumn(), 0);
has('감사 기록에 CMS 동기화', json_encode(get('audit?q=' . urlencode('CMS'), 'admin')[1], JSON_UNESCAPED_UNICODE), 'CMS 고객장비운용현황');
eq('CMS 표는 읽기만 (시험이 넣고 지운 줄만)', (int)$pdo->query('SELECT (SELECT COUNT(*) FROM cms_mnt_equip)+(SELECT COUNT(*) FROM cms_warranty)+(SELECT COUNT(*) FROM cms_backs)')->fetchColumn(), $cmsN + 4);
$tabs = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE 'pms_%' AND name NOT LIKE 'cms_%'")->fetchAll(PDO::FETCH_COLUMN);
ok('MRS 가 더한 표는 mrs_ 로 시작 (mrs_pms_eq_skip)', in_array('mrs_pms_eq_skip', $tabs, true) && !array_filter($tabs, function ($t) { return strpos($t, 'mrs_') !== 0; }), $tabs);
hasnt('서버 기록에 PHP 경고·오류가 없음 (CMS 장비 동기화)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('센터(사이트)별 장비 배분 (사용자 지시 2026-12-17 "한사이트에 지역별로 센터가 있을 수 있다. 전체유지보수 대상장비를 센터별(사이트)로 배분하는 기능… 기존에 사이트 등록하는 기능이 있잖아")');
$mk = function ($cid, $n) { return (int)(post("customers/$cid/sites", ['name' => $n], 'eng1')[1]['id'] ?? 0); };
$sBon = $mk($cPms, '본점 전산실'); $sDr = $mk($cPms, 'DR 센터'); $sBu = $mk($cPms, '부산 센터'); $sPt = $mk($cH, '평택 IDC');
ok('기존 사이트 등록 기능으로 센터 등록 (은행 본점 전산실·DR 센터·부산 센터, 병원 평택 IDC)', $sBon && $sDr && $sBu && $sPt, [$sBon, $sDr, $sBu, $sPt]);
$siteOf = function ($pid) use ($pdo) { return (int)$pdo->query("SELECT site_id FROM mrs_equipment WHERE pms_eq_id='$pid'")->fetchColumn(); };
eq('CMS 장비는 센터 미지정으로 들어옴 (CMS 동기화는 센터를 만들거나 넣지 않음)', [$siteOf('m101'), $siteOf('m110'), $siteOf('m108')], [0, 0, 0]);
$L = get('site-split', 'view1'); $lc = []; foreach ($L[1]['customers'] ?? [] as $c) $lc[$c['id']] = $c;
ok('조회자도 배분 현황은 봄: 고객마다 유지보수 대상장비·센터 수·센터 미지정 수', $L[0] === 200 && isset($lc[$cPms]) && $lc[$cPms]['sites'] >= 3 && $lc[$cPms]['maint_unset'] >= 1, $lc[$cPms] ?? $L);
$eA1 = (int)$pdo->query("SELECT id FROM mrs_equipment WHERE pms_eq_id='m101'")->fetchColumn(); $eG1 = (int)$pdo->query("SELECT id FROM mrs_equipment WHERE pms_eq_id='m110'")->fetchColumn(); $eH = (int)$pdo->query("SELECT id FROM mrs_equipment WHERE pms_eq_id='m108'")->fetchColumn();
$D = get("site-split/$cPms", 'eng1')[1]; $de = []; foreach ($D['equipment'] ?? [] as $e) $de[$e['id']] = $e;
ok('고객 한 곳: 센터 목록(장비 수)과 장비 전체(센터·구분·CMS 표시), 예전 PMS 사이트 칸 없음', in_array('부산 센터', array_column($D['sites'] ?? [], 'name'), true) && isset($de[$eA1]) && $de[$eA1]['site_id'] === null && ($de[$eA1]['pms'] ?? false) === true && ($de[$eA1]['maint'] ?? false) === true && !array_key_exists('pms_site', $de[$eA1]) && !array_key_exists('pms_name', $D['sites'][0] ?? []) && ($D['can_edit'] ?? false) === true, $D);
eq('조회자는 장비를 옮기지 못함', put("site-split/$cPms", ['equipment_ids' => [$eA1], 'site_id' => $sBu], 'view1')[0], 403);
eq('다른 고객의 센터로는 못 옮김', put("site-split/$cPms", ['equipment_ids' => [$eA1], 'site_id' => $sPt], 'eng1')[0], 400);
$r = put("site-split/$cPms", ['equipment_ids' => [$eA1, $eG1, $eH], 'site_id' => $sDr], 'eng1')[1];
ok('여러 장비를 한꺼번에 DR 센터로 (다른 고객 장비는 건드리지 않음)', ($r['moved'] ?? 0) === 2 && ($r['ignored'] ?? 0) === 1 && $siteOf('m101') === $sDr && $siteOf('m110') === $sDr && $siteOf('m108') === 0, $r);
$r = put("site-split/$cPms", ['equipment_ids' => [$eG1], 'site_id' => $sDr], 'eng1')[1];
ok('이미 그 센터면 옮기지 않음', ($r['moved'] ?? 1) === 0 && ($r['same'] ?? 0) === 1, $r);
$r = put("site-split/$cPms", ['equipment_ids' => [$eG1], 'site_id' => 0], 'eng1')[1];
ok("'센터 미지정'으로 되돌리기", ($r['moved'] ?? 0) === 1 && $siteOf('m110') === 0, $r);
put("site-split/$cPms", ['equipment_ids' => [$eG1], 'site_id' => $sBu], 'eng1');
$pdo->exec("UPDATE cms_mnt_equip SET location='부산 신사옥' WHERE id=110"); post('pms-eq/sync', [], 'eng1');
eq('CMS 동기화는 MRS 에서 옮긴 센터를 바꾸지 않음 (CMS 위치가 바뀌어도 위치 칸만 바뀜)', [$siteOf('m101'), $siteOf('m110'), (string)$pdo->query("SELECT location FROM mrs_equipment WHERE pms_eq_id='m110'")->fetchColumn()], [$sDr, $sBu, '부산 신사옥']);
$pdo->exec("UPDATE cms_mnt_contracts SET site_name='피엠에스은행 부산신사옥' WHERE id=16"); $p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1];
ok('CMS 설치 사이트 이름이 바뀌면 미리 보기에 새 센터와 장비 옮김을 알림', in_array('피엠에스은행 부산신사옥', array_column($p['site_new'] ?? [], 'name'), true) && (bool)array_filter($p['update'] ?? [], function ($u) { return (bool)array_filter($u['changes'], function ($c) { return $c['field'] === 'site' && $c['to'] === '피엠에스은행 부산신사옥'; }); }), $p);
post('pms-eq/sync', [], 'eng1');
eq('CMS 가 주: 설치 사이트가 바뀐 장비만 새 센터로 (다른 장비의 센터는 그대로)', [$siteOf('m114') === (int)$pdo->query("SELECT id FROM mrs_site WHERE customer_id=$cPms AND name='피엠에스은행 부산신사옥'")->fetchColumn() && $siteOf('m114') > 0, $siteOf('m101')], [true, $sDr]);
$r = del("sites/$sBu", [], 'eng1');
ok('센터를 지우면 그 센터 장비는 센터 미지정이 됨 (장비는 그대로)', $r[0] === 200 && $siteOf('m110') === 0 && $eG1 > 0, $r);
has('감사 기록에 센터 배분', json_encode(get('audit?q=' . urlencode('equipment.site'), 'admin')[1], JSON_UNESCAPED_UNICODE), '센터 배분');
// 계약·워런티가 모두 끝난 CMS 고객 → 지우지 않고 '계약 종료' (사람이 누른 전체 [동기화 실행] 때만), 다시 살아나면 풂
$pdo->exec("UPDATE cms_mnt_contracts SET state='terminated' WHERE id=17");
$p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1]; ok('미리 보기: 계약이 모두 끝난 신규고객사를 계약 종료로 표시한다고 알림', array_column($p['cust_end'] ?? [], 'name') === ['신규고객사'], $p['cust_end'] ?? $p);
post('pms-eq/sync', [], 'eng1'); eq('정리 요청(clean)이 없으면 계약 종료 표시를 하지 않음', (string)$pdo->query("SELECT COALESCE(contract_ended_at,'') FROM mrs_customer WHERE id=$cN")->fetchColumn(), '');
post('pms-eq/sync', ['clean' => 1], 'eng1'); $ce4 = one_row($pdo, "SELECT contract_ended_at, contract_end_note FROM mrs_customer WHERE id=$cN");
ok('[동기화 실행] → 고객은 지우지 않고 계약 종료 (고객 현황 [계약 종료] 탭으로)', $ce4['contract_ended_at'] && strpos($ce4['contract_end_note'], 'CMS 계약·워런티가 모두 끝남') === 0 && in_array($cN, array_column(get('customers?scope=ended', 'admin')[1], 'id'), true), $ce4);
$pdo->exec("UPDATE cms_mnt_contracts SET state='active' WHERE id=17"); $p = post('pms-eq/sync', ['clean' => 1], 'eng1')[1];
ok('CMS 계약이 다시 살아나면 CMS 가 붙인 계약 종료 표시만 풂', array_column($p['cust_back'] ?? [], 'name') === ['신규고객사'] && !$pdo->query("SELECT contract_ended_at FROM mrs_customer WHERE id=$cN")->fetchColumn(), $p['cust_back'] ?? $p);
post("customers/$cH/contract", ['ended' => true, 'note' => '고객 요청 해지']); post('pms-eq/sync', ['clean' => 1], 'eng1');
ok('사람이 직접 한 계약 종료는 CMS 계약이 살아 있어도 풀지 않음', (bool)$pdo->query("SELECT contract_ended_at FROM mrs_customer WHERE id=$cH")->fetchColumn());
// 2.1.3 (2026-12-19 "태평양… 2.1.2업데이트하고 실행… 2.1.1하고 전혀 차이가 없다"): CMS 거래처 표에 없는 설치 사이트(PMS 에 없는 고객)는 CMS 화면처럼 사이트 이름 자체를 고객으로
$pdo->exec("INSERT INTO cms_mnt_contracts (id,mnt_no,site_name,site_partner_id,partner_id,start_date,end_date,state,category) VALUES (30,'MA-2026-030','태평양',NULL,3,'2026-01-01','2027-12-31','active','maint'),(31,'MA-2026-031','(주)태평양',NULL,3,'2026-01-01','2027-12-31','active','maint'),(32,'MA-2024-032','끝난사이트',NULL,3,'2024-01-01','2024-12-31','active','maint')");
$pdo->exec("INSERT INTO cms_mnt_equip (id,mnt_id,maker,equip_name,model,serial_no) VALUES (130,30,'NetApp','FAS2750','FAS2750','SNTPY30'),(131,31,'NetApp','FAS2554A','FAS2554','SNTPY31'),(132,32,'NetApp','E2824','E2824','SNEND32')");
$pdo->exec("INSERT INTO cms_warranty (id,w_no,partner_id,site_name,equip_name,maker,model,serial_no,delivery_date,w_start,w_end,state,mnt_id) VALUES (30,'WR-2026-030',3,'수협은행','AFF A150','NetApp','AFF A150','SNSH30','2026-02-01','2026-02-01','2029-01-31','active',NULL)");
$r = post('customers', ['name' => '수 협 은 행', 'address' => '서울 송파구 오금로 62']); $cSh = (int)$r[1]['id'];
$p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1]; $cn = array_column($p['cust_new'] ?? [], 'from', 'name');
ok('2.1.3 미리 보기: 거래처 표에 없는 CMS 사이트(태평양·(주)태평양)를 새 고객으로, 같은 이름 MRS 고객(수협은행)은 이음, 장비는 고객을 잇지 못한 장비로 빠지지 않음',
    ($cn['태평양'] ?? '') === 'CMS 사이트 이름 (거래처 표에 없음)' && isset($cn['(주)태평양']) && in_array('수 협 은 행', array_column($p['cust_link'] ?? [], 'name'), true) && !count($p['no_customer'] ?? []) && count(array_intersect(['m130', 'm131', 'w30'], array_column($p['new'] ?? [], 'pid'))) === 3, $p);
ok('2.1.3 미리 보기: 계약이 모두 끝난 사이트는 만들지 않고 이유를 보여 줌', in_array('끝난사이트', array_column($p['cust_skip'] ?? [], 'name'), true) && strpos(json_encode($p['cust_skip'], JSON_UNESCAPED_UNICODE), '2024-12-31') !== false && !isset($cn['끝난사이트']), $p['cust_skip'] ?? $p);
$p = post('pms-eq/sync', [], 'eng1')[1]; $cT = (int)$pdo->query("SELECT id FROM mrs_customer WHERE name='태평양'")->fetchColumn();
ok('2.1.3 실행: 태평양 고객이 생기고 장비가 그 고객 아래로, 수협은행 워런티 장비는 기존 같은 이름 고객으로', $cT > 0 && (int)$pdo->query("SELECT customer_id FROM mrs_equipment WHERE pms_eq_id='m130'")->fetchColumn() === $cT && (int)$pdo->query("SELECT customer_id FROM mrs_equipment WHERE pms_eq_id='w30'")->fetchColumn() === $cSh
    && (string)$pdo->query("SELECT cms_site_key FROM mrs_customer WHERE id=$cT")->fetchColumn() === 's:태평양' && !$pdo->query("SELECT COUNT(*) FROM mrs_customer WHERE name='끝난사이트'")->fetchColumn(), $p);
$cl = array_column(get('customers?scope=all', 'admin')[1], 'cms_linked', 'id'); ok('2.1.3: 사이트 이름으로 이어진 고객도 고객 현황에 CMS 표시', !empty($cl[$cT]) && !empty($cl[$cSh]), [$cl[$cT] ?? null, $cl[$cSh] ?? null]);
$p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1]; ok('2.1.3 다시 동기화: 고객·장비가 더 생기지 않음', !count($p['cust_new']) && !count($p['new']) && !count($p['cust_link']), $p);
$pdo->exec("INSERT INTO cms_partners (id,company_name) VALUES (9,'태평양')"); $p = post('pms-eq/sync', [], 'eng1')[1];
ok('2.1.3: 나중에 CMS 거래처 표에 같은 이름 거래처가 생기면 같은 MRS 고객을 그 거래처와 이음 (고객을 새로 만들지 않음)', !count($p['cust_new']) && (int)$pdo->query("SELECT cms_partner_id FROM mrs_customer WHERE id=$cT")->fetchColumn() === 9 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_customer WHERE name='태평양'")->fetchColumn() === 1 && in_array($cT, array_column($p['cust_link'], 'id'), true), $p);
$pdo->exec("UPDATE cms_mnt_contracts SET state='terminated' WHERE id=31"); $p = post('pms-eq/sync', ['dry' => 1], 'eng1')[1];
ok('2.1.3: 사이트 이름으로 이어진 고객도 계약이 모두 끝나면 계약 종료 표시 대상', in_array('(주)태평양', array_column($p['cust_end'] ?? [], 'name'), true), $p['cust_end'] ?? $p);
$pdo->exec("UPDATE cms_mnt_contracts SET state='active' WHERE id=31");
put('pms-eq/setup', ['table' => '']); ok('설정을 끄면 준비 안 됨', (get('pms-eq/setup')[1]['ready'] ?? true) === false);
hasnt('서버 기록에 PHP 경고·오류가 없음 (센터별 장비 배분)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');

section('AGGR 실 사용 · 스냅미러 상태 · 볼륨 스냅샷 용량·용도를 로그에서 (2026-12-17 "aggr은 로그에 aggr show와 aggr show -instance을보고 snapmirror는 관련 명령어 보고 snapshot과 vol status를 참조 하면 알수 있을 거다")');
$r = post('customers', ['name' => '복제고객', 'address' => '서울 복제로 5']); $cS = (int)$r[1]['id'];
$eS1 = (int)$mkEq($cS, 'SMA', ['serial' => 'SN-SM-1'])[1]['id']; $eS2 = (int)$mkEq($cS, 'SMB', ['serial' => 'SN-SM-2'])[1]['id'];
upload("customers/$cS/logs", ['equipment_id' => $eS1], 'SMA.txt', fx_log(['name' => 'SMA', 'date' => 'Tue Dec  1 10:00:00 2026']) . fx_lv_log('SMA') . fx_sm_log('SMA'));
upload("customers/$cS/logs", ['equipment_id' => $eS2], 'SMB.txt', fx_log(['name' => 'SMB', 'date' => 'Tue Dec  1 10:00:00 2026']));
$r = upload('forms', ['name' => '복제 양식', 'customer_id' => $cS, 'report_type' => 'regular'], 'smform.pdf', fx_form_pdf_sm(), 'admin', 'file'); $fS = (int)($r[1]['id'] ?? 0);
$F = get("forms/$fS/fill")[1]; $vr = array_values(array_filter($F['rows'] ?? [], function ($x) { return $x['list'] === 'vol'; }));
ok('양식 등록: 볼륨 표의 스냅샷용량 칸 = 스냅샷 용량, 용도 칸 = SAN·NAS (예전에는 빈칸으로 둠)', $r[0] === 200 && count($vr) === 1 && in_array('{{row.snap}}', $vr[0]['cells'], true) && in_array('{{row.use}}', $vr[0]['cells'], true), [detail($r), $F['rows'] ?? null]);
post("customers/$cS/forms", ['report_type' => 'regular', 'form_id' => $fS]);
$r = post('reports', ['customer_id' => $cS, 'report_type' => 'regular', 'equipment_ids' => [$eS1, $eS2]], 'eng1'); $RS = (int)($r[1]['id'] ?? 0); $xS = get("reports/$RS", 'eng1')[1];
$st = []; foreach ($xS['form_tables'] ?? [] as $t) $st[$t['title'] . '#' . ($t['eq_id'] ?? 0)] = [$t['rows'], !empty($t['auto'])];
ok('AGGR 실 사용 용량 현황: aggr show -instance 의 Size 합 · Total Physical Used Size 합 · 그 차이 (GB, [로그] 표시), 로그에 없는 장비는 빈칸', ($st["AGGR 실 사용 용량 현황#$eS1"] ?? null) === [[['10542', '6252', '4291']], true] && ($st["AGGR 실 사용 용량 현황#$eS2"][0] ?? null) !== [['10544', '6261', '4283']] && strpos(json_encode($st["AGGR 실 사용 용량 현황#$eS2"] ?? []), '6252') === false, $st);
ok('스냅미러 상태: snapmirror show -instance 의 원본·대상, 스케줄 이름을 job schedule show 로 풀어 적음, 견본 줄은 버림', ($st["스냅미러 상태#$eS1"] ?? null) === [[['svm_sm:smdata', 'svm_dr:smdata_dst', 'smdaily (매일 01:00 업데이트)']], true] && strpos(json_encode($st, JSON_UNESCAPED_UNICODE), '견본:src') === false, $st);
$g = $mkDocs($RS, [$eS1, $eS2]); $fl = array_values(array_filter($g[1]['files'] ?? [], function ($x) { return $x['kind'] === 'form' && $x['format'] === 'pdf'; })); $ws = pdf_words($fl ? file_bytes($RS, $fl[0]['id'], 'eng1') : '');
ok('만든 양식 PDF: 볼륨 줄에 스냅샷 용량(df .snapshot 사용/전체 GB)과 용도(LUN 있음 SAN · junction 있음 NAS)', $g[0] === 200 && mb_strpos($ws, 'smdata 500 300 17/26 NAS') !== false && mb_strpos($ws, 'lvdata 800 710 2/40 SAN') !== false, [detail($g), mb_substr($ws, 0, 900)]);
ok('만든 양식 PDF: AGGR 실 사용 · 스냅미러 값은 로그가 있는 장비에만 한 번씩, 견본 값(10544 · 17/535 · 0100 (매일 01시 …))은 남지 않음', mb_substr_count($ws, '6252') === 1 && mb_substr_count($ws, 'smdaily (매일 01:00 업데이트)') === 1 && mb_strpos($ws, '10544') === false && mb_strpos($ws, '17/535') === false && mb_strpos($ws, '01시 업데이트') === false && mb_strpos($ws, '견본vol') === false, mb_substr($ws, 0, 900));
$m = json_decode((string)$pdo->query("SELECT fill_map FROM mrs_form WHERE id=$fS")->fetchColumn(), true); unset($m['up']);
foreach ($m['rows'] as $i => $rr) if ($rr['list'] === 'vol') foreach ($rr['cells'] as $k => $v) if (in_array($v, ['{{row.snap}}', '{{row.use}}'], true)) $m['rows'][$i]['cells'][$k] = '';
$pdo->prepare("UPDATE mrs_form SET fill_map=? WHERE id=?")->execute([json_encode($m, JSON_UNESCAPED_UNICODE), $fS]);
$F = get("forms/$fS/fill")[1]; $vr = array_values(array_filter($F['rows'] ?? [], function ($x) { return $x['list'] === 'vol'; }));
ok('예전에 등록한 양식(스냅샷·용도 칸이 빈칸으로 저장됨)도 다시 등록하지 않고 열 때 그 두 칸만 새 규칙으로 채움', in_array('{{row.snap}}', $vr[0]['cells'] ?? [], true) && in_array('{{row.use}}', $vr[0]['cells'] ?? [], true), $vr);
$m = json_decode((string)$pdo->query("SELECT fill_map FROM mrs_form WHERE id=$fS")->fetchColumn(), true);
foreach ($m['rows'] as $i => $rr) if ($rr['list'] === 'vol') foreach ($rr['cells'] as $k => $v) if ($v === '{{row.use}}') $m['rows'][$i]['cells'][$k] = '';
$r = put("forms/$fS/fill", ['map' => $m]); $F = get("forms/$fS/fill")[1]; $vr = array_values(array_filter($F['rows'] ?? [], function ($x) { return $x['list'] === 'vol'; }));
ok('관리자가 [채울 칸]에서 일부러 비운 칸은 다시 채우지 않음', $r[0] === 200 && !in_array('{{row.use}}', $vr[0]['cells'] ?? [], true) && in_array('{{row.snap}}', $vr[0]['cells'] ?? [], true), $vr);
hasnt('서버 기록에 PHP 경고·오류가 없음 (AGGR 실 사용·스냅미러·스냅샷)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');


section('사용 기록(화면 클릭) · 관리자 전용 모니터링 · DB 보관 파일 (2026-12-19 "클릭위치마다 로그를남겨 데이타를 누적한다... 관리자만 볼수 있도록... 일/주/월/년간을 모니터링... 파일을 db에 보관하고 다운로드")');
$ev = [['page' => 'customers', 'title' => '고객 · 전산담당자', 't' => '고객 등록 › 저장', 'tag' => 'button', 'area' => 'modal', 'x' => 640, 'y' => 410, 'vw' => 1440, 'vh' => 900, 'dt' => 120000],
    ['page' => 'customers', 'title' => '고객 · 전산담당자', 't' => '＋ 고객 등록', 'tag' => 'button', 'area' => 'view', 'x' => 1300, 'y' => 120, 'vw' => 1440, 'vh' => 900, 'flag' => 'rage', 'dt' => 1000],
    ['page' => 'dash<b>board', 'title' => '대시보드', 't' => '  위험 ·   요주의  ', 'tag' => 'div', 'area' => 'zzz', 'x' => -5, 'y' => 99999999, 'vw' => 390, 'vh' => 800, 'flag' => 'bad', 'dt' => 0]];
$r = post('track/clicks', ['sess' => 'abc123', 'ev' => $ev], 'eng1');
ok('로그인한 사용자 화면이 보낸 클릭 3개를 저장 (모으기 켜짐)', $r[0] === 200 && ($r[1]['n'] ?? 0) === 3 && ($r[1]['on'] ?? null) === true, $r);
$r = post('track/clicks', ['ev' => [['page' => 'reports', 't' => '보고서 열기', 'area' => 'view', 'flag' => 'err', 'x' => 500, 'y' => 300, 'vw' => 1440, 'vh' => 900]]], 'view1');
ok('조회자 화면의 클릭도 모음', $r[0] === 200 && ($r[1]['n'] ?? 0) === 1, $r);
ok('로그인하지 않으면 클릭을 받지 않음', post('track/clicks', ['ev' => $ev], 'nobody')[0] === 401);
$bad = $pdo->query("SELECT page, target, area, x, y, flag FROM mrs_click_log WHERE target LIKE '위험%'")->fetch(PDO::FETCH_ASSOC);
eq('이상한 값은 걸러 저장 (화면 이름 글자만, 빈칸 정리, 모르는 영역=기타, 좌표 범위, 모르는 표시는 버림)', array_map('strval', $bad ?: []), ['page' => 'dashbboard', 'target' => '위험 · 요주의', 'area' => 'other', 'x' => '0', 'y' => '100000', 'flag' => '']);
$at = (string)$pdo->query("SELECT at FROM mrs_click_log WHERE target='고객 등록 › 저장'")->fetchColumn();
ok('화면에 모아 둔 동안 지난 시간만큼 앞 시각으로 저장 (2분 전 클릭)', abs(time() - 120 - strtotime($at)) <= 5, $at);
$r = post('track/clicks', ['ev' => array_fill(0, 400, ['page' => 'logs', 't' => '찾기', 'area' => 'view'])], 'eng2');
ok('한 번에 300개까지만 받음', ($r[1]['n'] ?? 0) === 300, $r[1] ?? $r);
foreach (['eng1', 'lead1', 'view1'] as $who) eq("관리자가 아니면 모니터링을 못 봄 ($who)", get('usage/summary', $who)[0], 403);
put("users/$lead1", ['username' => 'lead1', 'full_name' => '이팀장', 'role' => 'manager', 'is_active' => true, 'overrides' => ['user.manage' => true, 'settings.manage' => true]]);
eq('팀장에게 사용자·설정 권한을 모두 켜 줘도 모니터링은 관리자만', get('usage/summary', 'lead1')[0], 403);
put("users/$lead1", ['username' => 'lead1', 'full_name' => '이팀장', 'role' => 'manager', 'is_active' => true, 'overrides' => []]);
ok('관리자가 아니면 보관 파일·원본·설정도 못 씀', get('usage/files', 'eng1')[0] === 403 && get('usage/raw', 'eng1')[0] === 403 && put('usage/settings', ['on' => false], 'eng1')[0] === 403 && post('usage/files', ['from' => date('Y-m-d'), 'to' => date('Y-m-d')], 'eng1')[0] === 403);
$sum = [];
foreach (['day' => 24, 'week' => 7, 'month' => (int)date('t'), 'year' => 12] as $per => $nb) {
    $d = get("usage/summary?period=$per&date=" . date('Y-m-d'))[1]; $sum[$per] = $d;
    ok("모니터링 $per: 막대 $nb 개, 클릭 304 · 사람 3 · 반복 1 · 오류 1, 앞 기간 비교 값", count($d['series'] ?? []) === $nb && ($d['total']['n'] ?? 0) === 304 && $d['total']['u'] === 3 && $d['total']['r'] === 1 && $d['total']['e'] === 1 && array_sum(array_column($d['series'], 'n')) === 304 && isset($d['prev']['n']), [$per, $d['total'] ?? $d, count($d['series'] ?? [])]);
}
$w = $sum['week']; $tg = array_column($w['targets'], 'n', 'target');
ok('주 단위: 월요일부터 일요일까지, 앞 기간은 그 앞 주', date('N', strtotime($w['from'])) === '1' && strtotime($w['to']) - strtotime($w['from']) === 6 * 86400 && $w['prev_to'] === date('Y-m-d', strtotime($w['from'] . ' -1 day')), [$w['from'], $w['to'], $w['prev_from'], $w['prev_to']]);
ok('화면별·많이 누른 곳·사용자별·개선 참고(반복·오류) 값', ($w['pages'][0]['page'] ?? '') === 'logs' && ($tg['찾기'] ?? 0) === 300 && ($tg['고객 등록 › 저장'] ?? 0) === 1 && count($w['users']) === 3 && count($w['flags']) === 2 && $w['users'][0]['n'] === 300, [$w['pages'], $w['flags']]);
ok('요일×시간 칸 합 = 클릭 수, 영역 비율, 좁은 화면 비율', array_sum(array_map('array_sum', $w['heat'])) === 304 && ($w['areas']['modal'] ?? 0) === 1 && $w['mobile']['m'] === 1, [$w['areas'], $w['mobile']]);
$d = get('usage/summary?period=week&user=' . $eng1)[1]; ok('사용자 거르기', $d['total']['n'] === 3 && $d['total']['u'] === 1, $d['total']);
$d = get('usage/summary?period=week&page=customers')[1]; ok('화면 거르기', $d['total']['n'] === 2, $d['total']);
$p = get('usage/points?period=week&page=customers')[1]; ok('클릭 위치 지도: 그 화면의 좌표 (x·y·화면 폭)', count($p['points'] ?? []) === 2 && in_array([640, 410, 1440, 900, 'modal', '고객 등록 › 저장', ''], $p['points'], true), $p);
$r = get('usage/raw?q=' . rawurlencode('저장'))[1]; ok('클릭 원본: 찾기', ($r['total'] ?? 0) === 1 && $r['rows'][0]['user_name'] === '김엔지', $r);
$r = get('usage/raw?flag=rage')[1]; ok('클릭 원본: 반복 클릭만', ($r['total'] ?? 0) === 1, $r['total'] ?? $r);
$r = get('usage/raw?off=100')[1]; ok('클릭 원본: 100줄씩 넘김', count($r['rows']) === 100 && $r['total'] === 304, [$r['total'], count($r['rows'])]);
$r = post('usage/files', ['from' => date('Y-m-d', strtotime('-1 day')), 'to' => date('Y-m-d'), 'note' => '시험 보관']);
ok('기간을 골라 파일 만들기 → DB 에 보관 (엑셀 1개)', $r[0] === 200 && count($r[1]['ids'] ?? []) === 1, $r);
$fid = (int)($r[1]['ids'][0] ?? 0); $fl = get('usage/files')[1]; $f0 = $fl['files'][0] ?? [];
ok('보관 파일 목록: 이름·기간·직접·엑셀·원본 줄 수·크기·만든 사람', $f0['id'] === $fid && $f0['kind'] === 'manual' && $f0['fmt'] === 'xlsx' && $f0['rows'] === 304 && $f0['size'] > 1000 && ($f0['by'] ?? '') !== '', $f0);
$dl = get("usage/files/$fid/download"); $zt = zip_text($dl[1]);
ok('내려받기: 엑셀 파일(요약·화면별·많이 누른 곳·사용자별·날짜별·원본)', $dl[0] === 200 && strncmp((string)$dl[1], 'PK', 2) === 0 && mb_strpos($zt, '고객 등록 › 저장') !== false && mb_strpos($zt, '많이 누른 곳') !== false && mb_strpos($zt, '반복 클릭') !== false && stripos($dl[2], '.xlsx') !== false, mb_substr($zt, 0, 300));
$b64 = (string)$pdo->query("SELECT content FROM mrs_click_file WHERE id=$fid")->fetchColumn();
ok('파일은 서버 폴더가 아니라 DB 칸에 들어 있음 (내려받은 것과 같은 내용)', $b64 !== '' && base64_decode($b64) === $dl[1] && !glob($E2E['dir'] . '/mrs/data/*click*'), strlen($b64));
eq('관리자가 아니면 내려받기 못 함', get("usage/files/$fid/download", 'eng1')[0], 403);
ok('기간이 거꾸로이거나 1년을 넘으면 거절', post('usage/files', ['from' => date('Y-m-d'), 'to' => date('Y-m-d', strtotime('-3 days'))])[0] === 400 && post('usage/files', ['from' => '2024-01-01', 'to' => '2025-06-01'])[0] === 400);
$r = put('usage/settings', ['on' => false, 'keep_months' => 12]); ok('모으기 끄기·원본 보관 12개월', $r[0] === 200 && $r[1]['on'] === false && $r[1]['keep_months'] === 12, $r);
$r = post('track/clicks', ['ev' => $ev], 'eng1'); ok('모으기를 끄면 화면이 보낸 클릭을 저장하지 않고 화면에 끄라고 알림', ($r[1]['on'] ?? null) === false && ($r[1]['n'] ?? -1) === 0 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_click_log")->fetchColumn() === 304, $r);
put('usage/settings', ['on' => true]);
$lm = date('Y-m-15', strtotime(date('Y-m-01') . ' -1 month')); $old = date('Y-m-15', strtotime(date('Y-m-01') . ' -30 months'));
foreach ([$lm, $lm, $old] as $dd) $pdo->exec("INSERT INTO mrs_click_log (at, day, user_id, user_name, page, target, area) VALUES ('$dd 10:00:00', '$dd', $eng1, '김엔지', 'reports', '지난달 클릭', 'view')");
$pdo->exec("UPDATE mrs_setting SET v='' WHERE k='click_archive_month'");
$r = post('usage/archive'); $auto = $pdo->query("SELECT d_from, d_to, n_rows FROM mrs_click_file WHERE kind='auto' ORDER BY d_from")->fetchAll(PDO::FETCH_ASSOC);
ok('매달 자동 보관: 지난달까지 파일이 없는 달마다 엑셀을 DB 에 만듦 (이번 달은 아직)', $r[0] === 200 && count($auto) === 2 && $auto[1]['d_from'] === substr($lm, 0, 8) . '01' && (int)$auto[1]['n_rows'] === 2 && $auto[1]['d_to'] === date('Y-m-t', strtotime($lm)), $auto);
ok('보관 기간(12개월)이 지나고 그 달 파일이 있는 원본 줄만 지움 (지난달·이번 달 원본은 남음)', !(int)$pdo->query("SELECT COUNT(*) FROM mrs_click_log WHERE day='$old'")->fetchColumn() && (int)$pdo->query("SELECT COUNT(*) FROM mrs_click_log WHERE day='$lm'")->fetchColumn() === 2 && (int)$pdo->query("SELECT COUNT(*) FROM mrs_click_log WHERE day>='" . date('Y-m-01') . "'")->fetchColumn() >= 304);
$n0 = (int)$pdo->query("SELECT COUNT(*) FROM mrs_click_file")->fetchColumn(); $pdo->exec("UPDATE mrs_setting SET v='' WHERE k='click_archive_month'"); post('usage/archive');
eq('다시 돌려도 같은 달 파일을 또 만들지 않음', (int)$pdo->query("SELECT COUNT(*) FROM mrs_click_file")->fetchColumn(), $n0);
eq('관리자가 아니면 보관 파일을 지우지 못함', del("usage/files/$fid", [], 'eng1')[0], 403);
$r = del("usage/files/$fid"); ok('보관 파일 지우기', $r[0] === 200 && !(int)$pdo->query("SELECT COUNT(*) FROM mrs_click_file WHERE id=$fid")->fetchColumn());
$au = $pdo->query("SELECT action FROM mrs_audit_log WHERE action LIKE 'usage.%'")->fetchAll(PDO::FETCH_COLUMN);
ok('파일 만들기·내려받기·지우기·설정은 감사 기록에 남음', in_array('usage.file', $au, true) && in_array('usage.download', $au, true) && in_array('usage.file_delete', $au, true) && in_array('usage.settings', $au, true), $au);
$bk = get('backup'); $bj = json_decode((string)zip_part($bk[1], 'db.json'), true);
ok('백업(db.json)에 클릭 기록·합계·보관 파일 표가 들어감', isset($bj['tables']['mrs_click_log'], $bj['tables']['mrs_click_day'], $bj['tables']['mrs_click_file']), array_keys($bj['tables'] ?? []));
hasnt('서버 기록에 PHP 경고·오류가 없음 (사용 기록)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');
hasnt('서버 기록에 PHP 경고가 없음 (사용 기록, Warning)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Warning');


section('QR 로 점검 건 파일 보기 · 스캔 올리면 QR 로 고객·점검 건·점검일 찾기 (2026-12-19 "핸드폰 카메라로 qr을 찍으면 파일을 보거나 다운로드… 스캔을 해서 올리면 해당 고객 점검 했던 해당일시를 인지" · 답 "휴대폰 로그인 필수,서명본 그리고 무료판독기")');
put('settings', ['values' => ['site_url' => 'https://www.datanex.io.kr/mrs/']]);
$cQ = (int)post('customers', ['name' => 'QR고객', 'address' => '서울 QR로 1', 'report_mode' => 'sign', 'sign_types' => []])[1]['id'];
post("customers/$cQ/contacts", ['name' => 'QR운영', 'email' => 'q-ops@example.com', 'sign_role' => 'ops', 'receive_reports' => true]); post("customers/$cQ/assign", ['kind' => 'main'], 'eng1');
$q1 = (int)post("customers/$cQ/equipment", ['name' => 'QRSYS', 'vendor' => 'NetApp', 'model' => 'FAS2720'], 'eng1')[1]['id'];
upload("customers/$cQ/logs", ['equipment_id' => $q1], 'QRSYS.txt', fx_log(['name' => 'QRSYS', 'serials' => ['Q0000000001', 'Q0000000002'], 'date' => 'Mon Nov 23 10:00:00 2026']), 'eng1');
$r = post('reports', ['customer_id' => $cQ, 'report_type' => 'regular', 'equipment_ids' => [$q1], 'sign_required' => true], 'eng1'); $RQ = (int)$r[1]['id']; $mkDocs($RQ, [$q1]);
put("reports/$RQ/finalize", ['visual_inspection' => $visAll([$q1]), 'final_comment' => 'QR 시험'], 'eng1');
$dq = get("reports/$RQ")[1]; $noQ = $dq['report_no']; $dateQ = $dq['inspection_date'];
$pq = array_values(array_filter($dq['files'], function ($f) { return $f['format'] === 'pdf' && $f['kind'] === 'report'; }))[0] ?? (array_values(array_filter($dq['files'], function ($f) { return $f['format'] === 'pdf'; }))[0] ?? null);
$pqb = $pq ? (string)file_bytes($RQ, $pq['id']) : '';
has('서명 확인 보고서 PDF 의 QR 에 MRS 주소가 들어감 (문서 정보 MRS-QR 로 확인)', $pqb, "/Keywords (MRS-QR https://www.datanex.io.kr/mrs/#/qr/$noQ)");
$sh = (string)call('GET', "reports/$RQ/sheet", null, 'eng1')[1];
has('현장 점검표(보고서 기준) QR 도 MRS 주소', $sh, "/Keywords (MRS-QR https://www.datanex.io.kr/mrs/#/qr/$noQ)");
$shc = (string)call('GET', "customers/$cQ/sheet?type=regular", null, 'eng1')[1];
has('현장 점검표(고객 기준) QR 은 고객 번호·출력일 주소', $shc, "/Keywords (MRS-QR https://www.datanex.io.kr/mrs/#/qr/MRS-SHEET-C$cQ-" . date('Ymd') . ")");
ok('QR 그림 자체도 주소를 담음: 서버 QR 만들기 → 무료 판독기(jsQR)로 읽어 같은 주소 (node)', (function () use ($noQ) {
    global $E2E; require_once dirname(__DIR__, 2) . '/mrs/api/inc/qr.php'; $u = "https://www.datanex.io.kr/mrs/#/qr/$noQ"; $f = $E2E['dir'] . '/qrm.json'; file_put_contents($f, json_encode(['t' => $u, 'm' => qr_matrix($u)]));
    $js = 'const jsQR=require(process.argv[1]);const x=JSON.parse(require("fs").readFileSync(process.argv[2]));const n=x.m.length,s=4,q=4,W=(n+2*q)*s,d=new Uint8ClampedArray(W*W*4).fill(255);for(let r=0;r<n;r++)for(let c=0;c<n;c++)if(x.m[r][c])for(let a=0;a<s;a++)for(let b=0;b<s;b++){const i=(((r+q)*s+a)*W+(c+q)*s+b)*4;d[i]=d[i+1]=d[i+2]=0;}const o=jsQR(d,W,W);process.stdout.write(o?o.data:"");';
    $out = shell_exec('node -e ' . escapeshellarg($js) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/mrs/assets/vendor/jsqr/jsQR.js') . ' ' . escapeshellarg($f) . ' 2>&1');
    return $out === $u; })());
// 휴대폰 화면 (로그인 필수)
eq('로그인하지 않으면 QR 화면 자료를 주지 않음 (공개 주소 없음)', get("qr/$noQ", 'nobody')[0], 401);
$r = get("qr/$noQ", 'view1');
ok('로그인한 조회자: 고객·점검 건·점검일·파일 목록', $r[0] === 200 && $r[1]['kind'] === 'report' && $r[1]['report']['id'] === $RQ && $r[1]['date'] === $dateQ && $r[1]['customer']['name'] === 'QR고객' && count($r[1]['files']) >= 3, $r[1]);
$pf = array_values(array_filter($r[1]['files'] ?? [], function ($f) { return $f['format'] === 'pdf'; }))[0] ?? null;
ok('QR 화면의 파일을 보고(PDF 바로 보기) 내려받음', $pf && $pf['viewable'] && strncmp((string)call('GET', "reports/$RQ/files/{$pf['id']}?view=1", null, 'view1')[1], '%PDF', 4) === 0);
ok('PPT·엑셀도 목록에 있음 (내려받기)', count(array_intersect(['pptx', 'xlsx'], array_column($r[1]['files'] ?? [], 'format'))) === 2, array_column($r[1]['files'] ?? [], 'format'));
ok('예전 종이(번호만 든 QR)·정정본 번호도 같은 점검 건', get("qr/$noQ-R1", 'view1')[1]['report']['id'] === $RQ);
$r = get("qr/MRS-SHEET-C$cQ-" . str_replace('-', '', $dateQ), 'view1');
ok('고객 점검표 QR: 고객과 그날 점검 건 목록', $r[0] === 200 && $r[1]['kind'] === 'sheet' && $r[1]['same_day'] === true && in_array($RQ, array_column(array_merge($r[1]['reports'], $r[1]['report'] ? [$r[1]['report']] : []), 'id'), true), $r[1]);
eq('없는 번호는 찾을 수 없음', get('qr/MRS-19990101-999', 'view1')[0], 404);
ok('QR 로 연 기록이 감사 기록에 남음', (int)$pdo->query("SELECT COUNT(*) FROM mrs_audit_log WHERE action='qr.open'")->fetchColumn() >= 2);
// 스캔 올리기 전 확인 (QR → 고객·점검 건·점검일, 등록 방법)
$r = post('scan/identify', ['qr' => "https://www.datanex.io.kr/mrs/#/qr/$noQ", 'name' => 'IMG_0001.jpg'], 'eng1');
$ok = array_column($r[1]['options'] ?? [], 'ok', 'key');
ok('브라우저가 읽은 QR → 고객·점검 건·점검일, 기본은 종이 서명본 (확정·서명 대기)', ($r[1]['found'] ?? false) && $r[1]['source'] === 'qr' && $r[1]['report']['id'] === $RQ && $r[1]['date'] === $dateQ && $r[1]['default'] === 'sign' && $ok['sign'] && !$ok['sheet'], $r[1]);
$r = upload('scan/identify', ['name' => '스캔.pdf'], '스캔.pdf', $pqb, 'eng1', 'file');
ok('브라우저가 못 읽은 MRS PDF 는 서버가 문서 정보(MRS-QR)로 찾음', ($r[1]['found'] ?? false) && $r[1]['source'] === 'pdf' && $r[1]['report']['id'] === $RQ, $r[1]);
$r = post('scan/identify', ['qr' => '', 'name' => "서명본_{$noQ}.pdf"], 'eng1');
ok('QR 이 없으면 파일 이름의 보고서 번호로', ($r[1]['found'] ?? false) && $r[1]['source'] === 'name' && $r[1]['report']['id'] === $RQ, $r[1]);
$r = post('scan/identify', ['qr' => 'https://example.com/x', 'name' => 'scan001.pdf'], 'eng1');
ok('못 찾으면 found=false (화면은 직접 고르기)', $r[0] === 200 && ($r[1]['found'] ?? null) === false, $r[1]);
$r = post('scan/identify', ['qr' => 'MRS-19990101-999'], 'eng1');
ok('읽었지만 없는 번호: 이유와 함께 found=false', ($r[1]['found'] ?? null) === false && mb_strpos((string)($r[1]['error'] ?? ''), '찾을 수 없') !== false, $r[1]);
$RQ2 = (int)post('reports', ['customer_id' => $cQ, 'report_type' => 'special', 'equipment_ids' => [$q1]], 'eng1')[1]['id'];
$r = post('scan/identify', ['qr' => get("reports/$RQ2")[1]['report_no']], 'eng1'); $ok = array_column($r[1]['options'] ?? [], 'ok', 'key');
ok('확정 전 점검 건: 서명본은 막히고 현장 점검표 스캔이 기본', $r[1]['default'] === 'sheet' && !$ok['sign'] && $ok['sheet'], $r[1]);
$r = post('scan/identify', ['qr' => $noQ], 'view1'); $ok = array_column($r[1]['options'] ?? [], 'ok', 'key');
ok('조회자는 찾기만 되고 등록 방법은 모두 막힘', ($r[1]['found'] ?? false) && !$ok['sign'] && !$ok['sheet'] && !$ok['cust'] && $r[1]['default'] === '', $r[1]);
eq('로그인하지 않으면 스캔 확인 불가', post('scan/identify', ['qr' => $noQ], 'nobody')[0], 401);
$r = post('scan/identify', ['qr' => "MRS-SHEET-C$cQ-20200101"], 'eng1');
ok('고객 점검표 QR 인데 가까운 날 점검 건이 없으면 고객 스캔 보관', ($r[1]['found'] ?? false) && $r[1]['kind'] === 'sheet' && !$r[1]['report'] && !$r[1]['reports'] && $r[1]['default'] === 'cust', $r[1]);
// 확인 창에서 [종이 서명본으로 올리기] → 원래 길(sign-paper)
$r = upload("reports/$RQ/sign-paper", ['signed_name' => 'QR서명자', 'send' => '0'], 'paper_qr.jpg', fx_png(300, 200), 'eng1', 'file');
ok('QR 로 찾은 점검 건에 종이 서명본 등록 → 서명 완료', $r[0] === 200 && $r[1]['sign_status'] === 'done', [$r[0], detail($r)]);
$r = post('scan/identify', ['qr' => $noQ], 'eng1'); $ok = array_column($r[1]['options'] ?? [], 'ok', 'key');
ok('서명 뒤 같은 QR 을 다시 올리면 서명본·점검표 모두 막히고 고객 스캔 보관만 (잠금 규칙)', !$ok['sign'] && !$ok['sheet'] && $ok['cust'] && $r[1]['default'] === 'cust', $r[1]);
$r = get("qr/$noQ", 'view1'); ok('서명 뒤 휴대폰 화면에 종이 서명본도 보임', in_array('scan', array_column($r[1]['files'] ?? [], 'kind'), true), array_column($r[1]['files'] ?? [], 'kind'));
$ui = ui_src();
ok('화면: 무료 판독기(jsQR) 파일·라이선스가 들어 있음', is_file(dirname(__DIR__, 2) . '/mrs/assets/vendor/jsqr/jsQR.js') && is_file(dirname(__DIR__, 2) . '/mrs/assets/vendor/jsqr/LICENSE.txt'));
ok('화면: 대시보드 [스캔 올리기 (QR 자동 인식)], 확인 창, 직접 고르기, #/qr 화면', mb_strpos($ui, '스캔 올리기 (QR 자동 인식)') !== false && mb_strpos($ui, 'function scanConfirm') !== false && mb_strpos($ui, 'function scanPick') !== false && mb_strpos($ui, 'qr: pageQr') !== false);
section('모든 보고서 파일에 휴대폰용 QR (2026-12-20 "모든보고서에는 qr을 넣토록한다")');
$allf = $pdo->query("SELECT f.id, f.report_id, f.file_format, f.kind, f.filename, r.report_no, r.revision FROM mrs_report_file f JOIN mrs_report r ON r.id=f.report_id WHERE f.kind IN ('standard','custom','form','signed')")->fetchAll(PDO::FETCH_ASSOC);
$bad = []; $cnt = []; $xmlbad = [];
foreach ($allf as $f) {
    $b = (string)file_bytes($f['report_id'], $f['id']); $fmt = $f['file_format']; @$cnt[$f['kind'] . '/' . $fmt]++;
    if (($dd = getenv('MRS_QR_DUMP')) && $fmt === 'pdf') { @mkdir($dd, 0777, true); file_put_contents($dd . '/' . $f['id'] . '.pdf', $b); }
    if ($fmt === 'pdf') { if (strpos($b, '/Keywords (MRS-QR ') === false || strpos($b, '#/qr/' . $f['report_no']) === false) $bad[] = $f['filename']; continue; }
    if (!in_array($fmt, ['pptx', 'xlsx', 'docx'], true)) continue;
    $media = ['pptx' => 'ppt/media/mrs_qr.png', 'xlsx' => 'xl/media/mrs_qr.png', 'docx' => 'word/media/mrs_qr.png'][$fmt];
    if (zip_part($b, $media) === null) { $bad[] = $f['filename']; continue; }
    if ($dd = getenv('MRS_QR_DUMP')) { @mkdir($dd, 0777, true); file_put_contents($dd . '/' . $f['id'] . '.' . $fmt, $b); } // 손 확인용 (LibreOffice 로 열어 보기)
    foreach (zip_names($b) as $n) if (preg_match('/\.(xml|rels)$/', $n)) { $d = new DOMDocument(); $xs = (string)zip_part($b, $n); if ($xs === '' || !@$d->loadXML($xs)) $xmlbad[] = $f['filename'] . ':' . $n; }
}
ok('시험 중 만든 모든 보고서 파일(표준·고객 양식·다시 그린 양식·서명본 / PDF·PPT·엑셀·워드)에 QR 이 들어감', !$bad && count($allf) > 20, ['빠진 파일' => array_slice($bad, 0, 10), '종류별' => $cnt]);
ok('종류가 고루 시험됨 (표준 PPT·엑셀·PDF, 고객 양식, 서명본)', isset($cnt['standard/pptx'], $cnt['standard/xlsx'], $cnt['standard/pdf'], $cnt['signed/pdf']) && (isset($cnt['form/pptx']) || isset($cnt['custom/pptx']) || isset($cnt['custom/docx']) || isset($cnt['form/docx'])), $cnt);
ok('QR 을 넣은 파일 안의 XML 이 모두 바른 꼴 (파일이 깨지지 않음)', !$xmlbad, array_slice($xmlbad, 0, 10));
$fq = array_values(array_filter($allf, function ($f) use ($RQ) { return (int)$f['report_id'] === $RQ && $f['file_format'] === 'pptx'; }))[0] ?? null;
ok('PPT 속 QR 그림을 무료 판독기로 읽으면 그 점검 건 주소', (function () use ($fq, $noQ) {
    global $E2E; if (!$fq) return false; $png = zip_part((string)file_bytes($fq['report_id'], $fq['id']), 'ppt/media/mrs_qr.png'); if (!function_exists('imagecreatefromstring') || !$png) return true; // gd 없는 PC 는 넣었는지만
    $im = imagecreatefromstring($png); $w = imagesx($im); $h = imagesy($im); $px = []; for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) $px[] = imagecolorat($im, $x, $y) & 255;
    $f = $E2E['dir'] . '/qrpng.json'; file_put_contents($f, json_encode(['w' => $w, 'h' => $h, 'p' => $px]));
    $js = 'const jsQR=require(process.argv[1]);const x=JSON.parse(require("fs").readFileSync(process.argv[2]));const d=new Uint8ClampedArray(x.w*x.h*4);x.p.forEach((v,i)=>{d[i*4]=d[i*4+1]=d[i*4+2]=v;d[i*4+3]=255;});const o=jsQR(d,x.w,x.h);process.stdout.write(o?o.data:"");';
    return shell_exec('node -e ' . escapeshellarg($js) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/mrs/assets/vendor/jsqr/jsQR.js') . ' ' . escapeshellarg($f) . ' 2>&1') === "https://www.datanex.io.kr/mrs/#/qr/$noQ"; })());
put('settings', ['values' => ['site_url' => '']]);
hasnt('서버 기록에 PHP 경고·오류가 없음 (QR)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Undefined');
hasnt('서버 기록에 PHP 경고가 없음 (QR, Warning)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Warning');

section('로그 없이 현장 먼저 (2026-12-20 "로그없이 현장에 먼저갈때는 되는지 확인해줘… 4단계 점프가 안됨")');
$cL = (int)post('customers', ['name' => '현장먼저고객'])[1]['id']; $eL = (int)$mkEq($cL, 'FF1')[1]['id'];
$r = upload("customers/$cL/logs", ['equipment_id' => $eL], 'FF1_old.txt', fx_log(['name' => 'FF1'])); $lOld = (int)($r[1][0]['id'] ?? 0);
$pdo->prepare("UPDATE mrs_log_file SET created_at=? WHERE id=?")->execute([date('Y-m-d H:i:s', time() - 40 * 86400), $lOld]); // 지난 점검 때 넣고 초기화하지 않은 로그
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'regular', 'equipment_ids' => [$eL], 'log_ids' => [], 'field_first' => true]); $RL = (int)($r[1]['id'] ?? 0);
$logsOf = function ($rid) use ($pdo) { $a = json_decode((string)$pdo->query("SELECT analysis FROM mrs_report WHERE id=" . (int)$rid)->fetchColumn(), true) ?: []; $o = []; foreach ($a as $k => $x) $o = array_merge($o, (array)($x['log_ids'] ?? [])); return $o; };
ok('남은 이번 점검 로그가 있어도 [로그 없이 현장 먼저]로 만든 점검 건은 그 로그를 쓰지 않음 (빈 양식으로 출력)', $r[0] === 200 && $RL && $logsOf($RL) === [], [$r[0], $logsOf($RL)]);
$r = post("reports/$RL/relog", []); ok('다시 분석해도 옛 로그를 자동으로 집지 않음', $r[0] === 200 && $logsOf($RL) === [], [$r[0], $logsOf($RL)]);
$b = get("reports/$RL/sheet?blank=1")[1]; ok('이 점검 건에서 빈 양식 현장용 PDF 가 나옴', strpos((string)$b, '%PDF') === 0, substr((string)$b, 0, 80));
$b = get("reports/$RL/sheet")[1]; ok('이 점검 건에서 로그 값 포함 현장용 PDF 도 나옴 (로그 없는 칸은 손으로 적는 빈칸)', strpos((string)$b, '%PDF') === 0, substr((string)$b, 0, 80));
$r = upload("customers/$cL/logs", ['equipment_id' => $eL], 'FF1_new.txt', fx_log(['name' => 'FF1', 'date' => 'Sat Dec 19 10:00:00 2026']) . "\n# 현장에서 새로 받은 로그\n"); $lNew = (int)($r[1][0]['id'] ?? 0);
$r = post("reports/$RL/relog", []); ok('현장에서 돌아와 새로 넣은 로그로 [새 로그로 다시 분석] → 새 로그만 씀', $r[0] === 200 && $logsOf($RL) === [$lNew], [$r[0], $logsOf($RL), $lNew, $lOld]);
$r = post('reports', ['customer_id' => $cL, 'report_type' => 'regular', 'equipment_ids' => [$eL], 'log_ids' => []]); $RL2 = (int)($r[1]['id'] ?? 0);
ok('[분석 시작](보통 길)은 예전처럼 남은 로그를 자동으로 씀', $r[0] === 200 && count($logsOf($RL2)) === 1, $logsOf($RL2));
$ui = ui_src();
ok('화면: 4단계에 로그가 남아 있어도 [로그 없이 현장 먼저] 단추, 누르면 field_first 로 만들고 남은 로그는 안 보냄, 장비 1대면 3단계에서 미리 체크', mb_strpos($ui, '로그 없이 현장 먼저 (빈 양식)') !== false && strpos($ui, 'log_ids: [], field_first: true') !== false && mb_strpos($ui, '점검할 수 있는 장비가 1대뿐이면') !== false);
hasnt('서버 기록에 PHP 경고가 없음 (현장 먼저)', (string)@file_get_contents($E2E['dir'] . '/server.log'), 'Warning');


e2e_done();
