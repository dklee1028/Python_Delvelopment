<?php
/* 윈도우 수집기 실제 시험용 임시 MRS 사이트 (2026-12-15, 사용자 지시 "파일이 정말 올라가는지 로컬 수집기 테스트를 해라 장비등록도 포함해서").
   e2e 와 같은 방법으로 임시 폴더에 SQLite MRS 를 새로 깔고, 엔지니어 eng1 과 MRS 에 이미 있는 고객·장비 하나를 만든 뒤
   <폴더>/site.json 에 주소를 적고 기다린다. <폴더>/stop 이 생기면 고객·장비·로그 표를 <폴더>/dump.json 에 적고 끝낸다.
   운영 서버·운영 DB 는 건드리지 않는다.   php tests/mrs/collector_site.php <폴더> */
require __DIR__ . '/e2e_lib.php';
$out = $argv[1] ?? '';
if ($out === '') { echo "폴더를 주세요\n"; exit(2); }
@mkdir($out, 0700, true);
e2e_start();
login('admin');
$r = post('users', ['username' => 'eng1', 'full_name' => '김엔지', 'password' => E2E_PW, 'role' => 'engineer', 'email' => '', 'is_active' => true]);
if ($r[0] !== 200) { echo "엔지니어 만들기 실패: " . json_encode($r[1], JSON_UNESCAPED_UNICODE) . "\n"; exit(2); }
$c = post('customers', ['name' => 'MRS등록고객', 'address' => '서울 시험로 9'])[1];
post("customers/{$c['id']}/equipment", ['name' => 'aff-mrs', 'vendor' => 'NetApp', 'model' => 'AFF-A250', 'serial' => '952000000001', 'os_version' => '9.13.1P5']);
// 2026-12-16 "정담당만 받아야": eng1 은 MRS등록고객의 정 담당, 남의고객은 담당이 아님 → 수집기에는 MRS등록고객만
post("customers/{$c['id']}/assign", ['kind' => 'main', 'user_id' => (int)$r[1]['id']]);
$o = post('customers', ['name' => '남의고객', 'address' => '서울 시험로 10'])[1];
post("customers/{$o['id']}/equipment", ['name' => 'aff-other', 'vendor' => 'NetApp']);
file_put_contents("$out/site.json", json_encode(['base' => $E2E['base'], 'user' => 'eng1', 'pw' => E2E_PW], JSON_UNESCAPED_UNICODE));
echo "READY {$E2E['base']}\n";
for ($i = 0; $i < 3600 && !is_file("$out/stop"); $i++) usleep(500000);
$pdo = new PDO('sqlite:' . glob($E2E['dir'] . '/mrs/data/*.sqlite')[0]);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$q = function ($sql) use ($pdo) { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); };
$dump = ['customers' => $q('SELECT id,name,memo FROM mrs_customer ORDER BY id'),
         'equipment' => $q('SELECT id,customer_id,name,vendor,model,serial,os_version,memo FROM mrs_equipment ORDER BY id'),
         'logs' => $q('SELECT id,customer_id,equipment_id,collected_at,collected_src,original_name,stored_path FROM mrs_log_file ORDER BY id'),
         'assign' => $q('SELECT * FROM mrs_customer_assign'),
         'audit' => $q("SELECT action,detail FROM mrs_audit_log ORDER BY id DESC LIMIT 20"),
         'perf' => $q('SELECT id,customer_id,equipment_id,original_name,size_bytes,received_bytes,status,summary FROM mrs_perf_archive ORDER BY id'),
         'tokens' => $q('SELECT id,user_id,device,last_used_at,revoked_at FROM mrs_collector_token')];
foreach ($dump['logs'] as &$l) {
    $f = $E2E['dir'] . '/mrs/data/' . $l['stored_path'];
    $l['exists'] = is_file($f); $l['size'] = is_file($f) ? filesize($f) : 0; $l['head'] = is_file($f) ? substr((string)file_get_contents($f), 0, 300) : '';
}
unset($l);
file_put_contents("$out/dump.json", json_encode($dump, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
echo "DUMPED\n";
