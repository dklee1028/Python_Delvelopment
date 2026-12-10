<?php
/* MRS API 길(route): 오프라인 수집함에 줄 고객·장비·명령어 목록
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 오프라인 수집함: 담당 고객의 장비·관리 IP·명령어를 한 번에 받아 PC 에 보관 ===== */
route('GET', 'collect/catalog', function () {
    $u = need('log.upload'); $uid = (int)$u['id'];
    $rows = all("SELECT c.id, c.name, a.kind FROM mrs_customer c JOIN mrs_customer_assign a ON a.customer_id=c.id AND a.user_id=? AND a.kind='main' ORDER BY c.name", [$uid]);
    if (g('scope') === 'all' || !$rows) { $seen = array_column($rows, 'id'); foreach (all("SELECT id, name, '' kind FROM mrs_customer ORDER BY name") as $c) if (!in_array($c['id'], $seen)) $rows[] = $c; }
    $cs = [];
    foreach (array_slice($rows, 0, 300) as $c) {
        $eqs = array_map(function ($e) { $d = eq_out($e); return array_intersect_key($d, array_flip(['id', 'name', 'vendor', 'model', 'serial', 'os_version', 'mgmt_host', 'access', 'last_log'])); },
            all("SELECT * FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL AND is_active=1 ORDER BY name", [$c['id']]));
        $cs[] = ['id' => (int)$c['id'], 'name' => $c['name'], 'my_role' => $c['kind'] ?: '', 'equipment' => $eqs];
    }
    out(['at' => now(), 'customers' => $cs, 'cmd_scripts' => cmd_scripts_all()]);
});
