<?php
/* MRS API 길(route): 센터(사이트)별 장비 배분 (2026-12-17, MRS 1.0.151)
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다.

   사용자 지시 2026-12-17: "한사이트에 지역별로 센터가 있을 수 있다. 전체유지보수 대상장비를 센터별(사이트)로 배분하는 기능을 넣어 달라는 거야,
   기존에 사이트 등록하는 기능이 있잖아"
   - 센터 = 이미 있는 사이트(mrs_site, 고객 화면 [사이트 · 점검 이력]에서 등록). 장비의 소속은 mrs_equipment.site_id.
   - PMS 장비 동기화가 PMS 사이트 이름으로 센터를 만들고 처음 넣어 줌. 그 뒤 여기서 옮긴 것은 PMS 사이트 이름이 바뀌지 않는 한 그대로 둠 (pms_sync.php).
   - 장비를 옮겨도 이미 만든 점검 건·이력 줄의 대장은 바뀌지 않음 (점검 건은 mrs_report.site_id 를 따로 가짐). */
if (!function_exists('route')) { http_response_code(404); exit; }

/* 유지보수 대상장비 = 구분이 유지보수이고 유지보수 중단이 아닌 장비 */
const SPLIT_MAINT = "e.equip_class='maint' AND (e.maint_off_at IS NULL OR e.maint_off_at='')";

// 고객 목록: 고객마다 유지보수 대상장비 수, 센터 수, 센터가 정해지지 않은 장비 수
route('GET', 'site-split', function () {
    need('customer.view');
    if (function_exists('pms_eq_auto')) pms_eq_auto(); // PMS 사이트 이름도 한 시간에 한 번 새로 가져옴
    $st = []; foreach (all("SELECT customer_id, COUNT(*) n FROM mrs_site GROUP BY customer_id") as $s) $st[(int)$s['customer_id']] = (int)$s['n'];
    $eq = []; foreach (all("SELECT e.customer_id, COUNT(*) n, SUM(CASE WHEN " . SPLIT_MAINT . " THEN 1 ELSE 0 END) m,
            SUM(CASE WHEN " . SPLIT_MAINT . " AND (e.site_id IS NULL OR e.site_id=0) THEN 1 ELSE 0 END) mu, SUM(CASE WHEN e.site_id IS NULL OR e.site_id=0 THEN 1 ELSE 0 END) u
            FROM mrs_equipment e WHERE e.disposed_at IS NULL GROUP BY e.customer_id") as $x) $eq[(int)$x['customer_id']] = $x;
    $out = [];
    foreach (all("SELECT id, name, legacy_customer_id FROM mrs_customer WHERE contract_ended_at IS NULL OR contract_ended_at='' ORDER BY name") as $c) {
        $x = $eq[(int)$c['id']] ?? null; if (!$x) continue; // 장비가 없는 고객은 배분할 것이 없음
        $out[] = ['id' => (int)$c['id'], 'name' => $c['name'], 'linked' => (bool)$c['legacy_customer_id'], 'sites' => $st[(int)$c['id']] ?? 0,
            'eq' => (int)$x['n'], 'maint' => (int)$x['m'], 'maint_unset' => (int)$x['mu'], 'unset' => (int)$x['u']];
    }
    out(['customers' => $out, 'pms' => function_exists('pms_eq_ready') && (bool)pms_eq_ready()]);
});
// 한 고객: 센터 목록과 장비 전체 (센터별 수 포함)
route('GET', 'site-split/(\d+)', function ($cid) {
    $me = need('customer.view'); $c = one("SELECT id, name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $eqs = all("SELECT e.id, e.name, e.model, e.serial, e.location, e.equip_class, e.maint_off_at, e.site_id, e.pms_eq_id, e.pms_gone_at, e.pms_base FROM mrs_equipment e WHERE e.customer_id=? AND e.disposed_at IS NULL ORDER BY e.name, e.id", [$cid]);
    $cnt = []; $mc = [];
    foreach ($eqs as $e) { $k = (int)$e['site_id']; $cnt[$k] = ($cnt[$k] ?? 0) + 1; if ($e['equip_class'] === 'maint' && !$e['maint_off_at']) $mc[$k] = ($mc[$k] ?? 0) + 1; }
    $sites = array_map(function ($s) use ($cnt, $mc) { return ['id' => (int)$s['id'], 'name' => $s['name'], 'note' => (string)$s['note'], 'pms_name' => (string)($s['pms_name'] ?? ''), 'eq' => $cnt[(int)$s['id']] ?? 0, 'maint' => $mc[(int)$s['id']] ?? 0]; },
        all("SELECT * FROM mrs_site WHERE customer_id=? ORDER BY id", [$cid]));
    $ids = array_column($sites, 'id');
    out(['customer' => ['id' => (int)$c['id'], 'name' => $c['name']], 'sites' => $sites, 'unset' => ['eq' => $cnt[0] ?? 0, 'maint' => $mc[0] ?? 0],
        'can_edit' => in_array('equipment.edit', $me['perms'], true), 'can_site' => (bool)array_intersect(['report.edit', 'customer.edit'], $me['perms']),
        'equipment' => array_map(function ($e) use ($ids) { $b = jd((string)$e['pms_base'], []); $sid = (int)$e['site_id'];
            return ['id' => (int)$e['id'], 'name' => $e['name'], 'model' => (string)$e['model'], 'serial' => (string)$e['serial'], 'location' => (string)$e['location'],
                'class' => eq_class($e['equip_class']), 'class_label' => EQ_CLASSES[eq_class($e['equip_class'])], 'maint' => $e['equip_class'] === 'maint' && !$e['maint_off_at'], 'maint_off' => (bool)$e['maint_off_at'],
                'site_id' => in_array($sid, $ids, true) ? $sid : null, 'pms' => !empty($e['pms_eq_id']) && empty($e['pms_gone_at']), 'pms_site' => is_array($b) ? (string)($b['site'] ?? '') : ''];
        }, $eqs)]);
});
// 여러 장비를 한 센터로 옮기기 (site_id = 0 이면 '센터 미지정'으로)
route('PUT', 'site-split/(\d+)', function ($cid) use ($in) {
    need('equipment.edit'); $c = one("SELECT id, name FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $sid = (int)($in['site_id'] ?? 0); $sname = '센터 미지정';
    if ($sid) { $s = one("SELECT id, name FROM mrs_site WHERE id=? AND customer_id=?", [$sid, $cid]); if (!$s) fail('이 고객의 센터(사이트)가 아닙니다.'); $sname = $s['name']; }
    $ids = array_values(array_unique(array_filter(array_map('intval', is_array($in['equipment_ids'] ?? null) ? $in['equipment_ids'] : []))));
    if (!$ids) fail('옮길 장비를 고르세요.');
    $moved = []; $skip = 0;
    foreach (array_chunk($ids, 500) as $ch) foreach (all("SELECT id, name, site_id FROM mrs_equipment WHERE customer_id=? AND disposed_at IS NULL AND id IN (" . implode(',', $ch) . ")", [$cid]) as $e) {
        if ((int)$e['site_id'] === $sid) { $skip++; continue; }
        upd('mrs_equipment', ['site_id' => $sid ?: null, 'updated_at' => now()], $e['id']); $moved[] = $e['name'];
        audit_eq('equipment.site', $e['id'], $e['name'], "센터 배분 → $sname");
    }
    $bad = count($ids) - count($moved) - $skip; // 다른 고객 장비·파기 장비는 옮기지 않음
    out(['moved' => count($moved), 'same' => $skip, 'ignored' => $bad, 'site' => $sname]);
});
