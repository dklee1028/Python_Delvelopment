<?php
/* 고객 점검양식 (AI 재현 양식)
   고객이 쓰던 점검양식 파일(PPT·엑셀·워드·PDF·사진)을 받아, 같은 구조(항목·표·순서·명칭)를 '양식 설계(spec)' JSON 으로 만들고
   MRS 가 그 설계대로 PPT·엑셀·PDF 를 그립니다. 글꼴·색·간격은 MRS 표준으로 맞춰 가독성과 조화를 높입니다.

   spec = { title, subtitle, accent, sections: [ ... ] }
   섹션 종류
     heading   { text }                                   큰 제목 (예: "1. 고객 정보")
     kv        { title, cols:1|2, rows:[[이름, 값], ...] } 이름-값 표 (값에 {{치환자}})
     table     { title, columns:[...], rows:[[...]], repeat:"equipment", row:[...], widths:[...] }
               repeat 가 equipment 이면 장비마다 row 를 한 줄씩 ({{eq.model}} 등)
     visual    { title, items:[키...], labels:{키:이름} }   육안 점검 결과 (장비별 열)
     findings  { title, columns:[5개] }                    진단 결과 (장비·등급·구분·내용·권고)
     text      { title, text }                            글 상자 (예: {{diagnosis}})
     signature { title, labels:{company,contact,engineer,customer}, engineer_sign:true|false }  확인·서명 (engineer_sign = 엔지니어 서명 이미지 넣기)
   company { mode:'self'|'other', name, address, tel, email, logo }  이 양식을 제출하는 회사 (self = 설정의 자사 정보)
     spacer { size }  빈 여백 (size = cm, 0.2~30)
     page_break {}                                        다음 장(PPT)·다음 쪽(PDF)에서 시작
     cover { title, lines:[...] }                         표지 (맨 앞 한 장: 큰 제목·[고객명]·덧붙일 줄·제출 회사). 본문은 다음 장부터
     table 의 history:true                                점검 이력 표: 엔지니어가 넣은 과거 줄 + 이번 점검 줄 자동 (일자·작업자·작업내용 열을 머리글로 찾음)
     eq_start { title } … eq_end {}                       사이 섹션을 장비마다 새 장에 되풀이 ({{eq.*}} 사용, 자동 표는 그 장비만)
   inputs [{key, label, scope:'report'|'eq', multi, default}]  로그로 채울 수 없는 칸: 보고서 작성 때 엔지니어가 입력 ({{in.key}} / 장비별 {{eq.in.key}})
   aggr·volumes 의 columns [[머리글, 필드], ...] unit:'gb'  고객 양식의 열 순서대로 (로그에 없는 필드는 빈칸) */

const FB_TYPES = ['heading', 'kv', 'table', 'visual', 'findings', 'health', 'aggr', 'volumes', 'disks', 'steps', 'text', 'signature', 'spacer', 'page_break', 'eq_start', 'eq_end', 'cover'];
/* aggr·volumes 표에 고를 수 있는 필드 (로그에서 읽은 값만. snapshot·usage 처럼 로그에 없는 칸은 'blank' 로 빈칸) */
const FB_COLS = ['aggr' => ['name' => 'Aggregate 이름', 'node' => '노드', 'total' => '전체', 'used' => '사용', 'avail' => '가용', 'pct' => '사용률', 'state' => '상태', 'blank' => '빈칸'],
    'volumes' => ['name' => '볼륨 이름', 'node' => 'SVM/노드', 'aggr' => 'Aggregate', 'total' => '전체', 'used' => '사용', 'avail' => '가용', 'pct' => '사용률', 'inode' => 'inode 사용률', 'state' => '상태', 'blank' => '빈칸']];
/* 로그 데이터로 채우는 표 (양식에는 자리만, 값은 보고서마다 MRS 가 채움) */
const FB_DATA_TYPES = ['health' => '종합 판정·장비 헬스', 'aggr' => 'Aggregate 현황', 'volumes' => '볼륨 현황', 'disks' => '디스크 구성', 'steps' => '작업 절차'];
const FB_ACCENT = ['blue' => '4A7FB0', 'navy' => '2F4A66', 'teal' => '3E8A8A', 'green' => '5A9A7B', 'plum' => '7A5C8E', 'slate' => '5F6B7A'];
const FB_EXT = ['pptx', 'xlsx', 'docx', 'pdf', 'png', 'jpg', 'jpeg'];
const FB_EQ_KEYS = ['seq' => '장비 순번', 'name' => '장비 이름', 'model' => '모델', 'serial' => '시리얼(S/N)', 'os' => 'OS 버전', 'status' => '장비 판정', 'score' => '건강 점수',
    'disk' => '디스크 구성', 'hostname' => '호스트 이름(로그)', 'location' => '설치 위치', 'ha' => 'HA 구성', 'findings' => '주요 진단 요약'];

function fb_accent($spec) { return FB_ACCENT[$spec['accent'] ?? ''] ?? C_BLUE; }

/* ---------- 설계 정리 (AI 가 만든 것도 여기서 한 번 더 걸러 저장) ---------- */
function fb_str($v, $n) { return mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', is_scalar($v) ? (string)$v : '')), 0, $n); }
function fb_row($r, $n = 8) { return array_map(function ($c) { return fb_str(is_array($c) ? ($c['v'] ?? '') : $c, 600); }, array_slice(array_values((array)$r), 0, $n)); }
function fb_clean($spec) {
    $spec = (array)$spec;
    $o = ['title' => fb_str($spec['title'] ?? '', 120) ?: '점검 보고서', 'subtitle' => fb_str($spec['subtitle'] ?? '', 200),
        'accent' => isset(FB_ACCENT[$spec['accent'] ?? '']) ? $spec['accent'] : 'blue', 'sections' => []];
    $vk = array_column(VISUAL_ITEMS, 0);
    foreach (array_slice((array)($spec['sections'] ?? []), 0, 80) as $s) {
        $s = (array)$s; $t = $s['type'] ?? ''; if (!in_array($t, FB_TYPES, true)) continue;
        $x = ['type' => $t]; $title = fb_str($s['title'] ?? '', 120); if ($title !== '') $x['title'] = $title;
        if ($t === 'heading') { $x['text'] = fb_str($s['text'] ?? ($s['title'] ?? ''), 120); unset($x['title']); if ($x['text'] === '') continue; }
        elseif ($t === 'kv') {
            $x['cols'] = (int)($s['cols'] ?? 1) === 2 ? 2 : 1;
            $x['rows'] = array_values(array_filter(array_map(function ($r) { $r = fb_row($r, 2); return [$r[0] ?? '', $r[1] ?? '']; }, array_slice((array)($s['rows'] ?? []), 0, 60)), function ($r) { return $r[0] !== '' || $r[1] !== ''; }));
            if (!$x['rows']) continue;
        } elseif ($t === 'table') {
            $x['columns'] = fb_row($s['columns'] ?? []); $n = count($x['columns']);
            if (($s['repeat'] ?? '') === 'equipment') { $x['repeat'] = 'equipment'; $x['row'] = fb_row($s['row'] ?? [], max(1, $n ?: 8)); }
            $x['rows'] = array_map('fb_row', array_slice((array)($s['rows'] ?? []), 0, 80)); if (!empty($s['history'])) $x['history'] = true;
            $w = array_map('floatval', array_slice((array)($s['widths'] ?? []), 0, 8)); if ($w && count($w) === max($n, count($x['rows'][0] ?? [])) && min($w) > 0) $x['widths'] = $w;
            if (!$n && !$x['rows'] && empty($x['row'])) continue;
        } elseif ($t === 'visual') {
            $it = array_values(array_intersect(array_map('strval', (array)($s['items'] ?? [])), $vk)); if ($it) $x['items'] = $it;
            $lb = []; foreach ((array)($s['labels'] ?? []) as $k => $v) if (in_array($k, $vk, true) && fb_str($v, 60) !== '') $lb[$k] = fb_str($v, 60); if ($lb) $x['labels'] = $lb;
        } elseif ($t === 'cover') { $x['title'] = $title; $x['lines'] = array_values(array_filter(array_map(function ($l) { return fb_str($l, 120); }, array_slice((array)($s['lines'] ?? []), 0, 4)), 'strlen'));
        } elseif ($t === 'eq_start' || $t === 'eq_end') { if ($t === 'eq_end') unset($x['title']);
        } elseif (isset(FB_DATA_TYPES[$t])) {
            if (isset(FB_COLS[$t]) && !empty($s['columns'])) { $c = []; foreach (array_slice((array)$s['columns'], 0, 8) as $p) { $p = array_values((array)$p); $f = (string)($p[1] ?? ''); if (isset(FB_COLS[$t][$f])) $c[] = [fb_str($p[0] ?? '', 40) ?: FB_COLS[$t][$f], $f]; } if ($c) $x['columns'] = $c; if (($s['unit'] ?? '') === 'gb') $x['unit'] = 'gb'; }
            if ($t === 'volumes') $x['limit'] = max(1, min(50, (int)($s['limit'] ?? 10))); if ($t === 'health' && array_key_exists('criteria', $s)) $x['criteria'] = (bool)$s['criteria'];
        } elseif ($t === 'findings') { $c = fb_row($s['columns'] ?? [], 5); if (count($c) === 5) $x['columns'] = $c; }
        elseif ($t === 'text') { $x['text'] = fb_str($s['text'] ?? '', 4000); }
        elseif ($t === 'spacer') { unset($x['title']); $x['size'] = fb_space($s['size'] ?? 1); }
        elseif ($t === 'signature') { if (!empty($s['engineer_sign'])) $x['engineer_sign'] = true; $lb = []; foreach (['company', 'contact', 'engineer', 'customer'] as $k) if (fb_str($s['labels'][$k] ?? '', 30) !== '') $lb[$k] = fb_str($s['labels'][$k], 30); if ($lb) $x['labels'] = $lb; }
        $o['sections'][] = $x;
    }
    if (!$o['sections']) $o['sections'] = fb_default_spec()['sections'];
    // eq_start·eq_end 짝 맞추기 (겹치지 않게, 닫히지 않으면 끝에서 닫음)
    $open = false; $secs = [];
    foreach ($o['sections'] as $x) { if ($x['type'] === 'eq_start') { if ($open) $secs[] = ['type' => 'eq_end']; $open = true; } elseif ($x['type'] === 'eq_end') { if (!$open) continue; $open = false; } $secs[] = $x; }
    if ($open) $secs[] = ['type' => 'eq_end'];
    // 표지는 하나만, 맨 앞으로
    $cv = null; $rest = []; foreach ($secs as $x) { if ($x['type'] === 'cover') { if (!$cv) $cv = $x; } else $rest[] = $x; }
    $o['sections'] = $cv ? array_merge([$cv], $rest) : $rest;
    $in = []; $seen = [];
    foreach (array_slice((array)($spec['inputs'] ?? []), 0, 40) as $i) {
        $i = (array)$i; $k = strtolower(fb_str($i['key'] ?? '', 30)); if (!preg_match('/^[a-z][a-z0-9_]{0,29}$/', $k) || isset($seen[$k])) continue; $seen[$k] = 1;
        $y = ['key' => $k, 'label' => fb_str($i['label'] ?? '', 60) ?: $k, 'scope' => ($i['scope'] ?? '') === 'eq' ? 'eq' : 'report'];
        if (!empty($i['multi'])) $y['multi'] = true; if (fb_str($i['default'] ?? '', 300) !== '') $y['default'] = fb_str($i['default'], 300);
        $in[] = $y;
    }
    if ($in) $o['inputs'] = $in;
    $c = (array)($spec['company'] ?? []);
    if (($c['mode'] ?? '') === 'other' && fb_str($c['name'] ?? '', 100) !== '') {
        $o['company'] = ['mode' => 'other', 'name' => fb_str($c['name'], 100), 'address' => fb_str($c['address'] ?? '', 200), 'tel' => fb_str($c['tel'] ?? '', 50), 'email' => fb_str($c['email'] ?? '', 120)];
        if (preg_match('#^[\w\-]+\.(png|jpg)$#', (string)($c['logo'] ?? ''))) $o['company']['logo'] = $c['logo'];
    }
    return $o;
}
function fb_space($v) { $v = is_numeric($v) ? (float)$v : 1.0; return round(max(0.2, min(30.0, $v)), 1); }
function fb_default_spec($title = '정기점검 보고서') {
    return ['title' => $title, 'subtitle' => 'Storage Inspection Report', 'accent' => 'blue', 'sections' => [
        ['type' => 'heading', 'text' => '1. 점검 개요'],
        ['type' => 'kv', 'title' => '고객 정보', 'cols' => 2, 'rows' => [['고객명', '{{customer_name}}'], ['점검일', '{{inspection_date}}'], ['설치 장소', '{{customer_site}}'], ['고객 담당', '{{contact_name}}'], ['보고서 번호', '{{report_no}}'], ['종합 판정', '{{overall_status}}']]],
        ['type' => 'table', 'title' => '점검 장비', 'columns' => ['No.', '장비', '모델', 'S/N', 'OS', '판정'], 'repeat' => 'equipment', 'row' => ['{{eq.seq}}', '{{eq.name}}', '{{eq.model}}', '{{eq.serial}}', '{{eq.os}}', '{{eq.status}}'], 'rows' => [], 'widths' => [0.6, 1.8, 1.6, 2, 1.2, 1]],
        ['type' => 'heading', 'text' => '2. 점검 결과'],
        ['type' => 'visual', 'title' => '육안 점검'],
        ['type' => 'findings', 'title' => '진단 결과'],
        ['type' => 'text', 'title' => '종합 의견', 'text' => '{{diagnosis}}'],
        ['type' => 'text', 'title' => '엔지니어 의견', 'text' => '{{final_comment}}'],
        ['type' => 'signature', 'title' => '확인'],
    ]];
}

/* 서명받은 표준 보고서 → 고객 양식 설계.
   그 보고서의 포함 항목(켠 것·순서)을 양식 섹션으로 옮깁니다. 값은 굳히지 않고 치환자({{ }})와 자동 표로만 남기므로
   고객 값·서명 이미지·서명 일시는 양식에 들어가지 않고, 이 양식으로 만드는 보고서마다 새로 채워집니다.
   $items = inc_resolve 결과. 돌려주는 값: [설계, 양식에 옮기지 못한 항목 이름들] */
function fb_spec_from_report($type, $typeLabel, $items) {
    $on = []; $ord = []; $skip = [];
    foreach ($items as $it) { if (empty($it['on'])) continue; $on[$it['key']] = true; if (!empty($it['no'])) $ord[$it['key']] = (int)$it['no']; }
    $has = function ($k) use ($on) { return !empty($on[$k]); };
    $seq = function ($keys) use ($ord, $has) { // 켠 것만, 번호가 있으면 번호 순서대로
        $keys = array_values(array_filter($keys, $has)); $pos = array_flip($keys);
        usort($keys, function ($x, $y) use ($ord, $pos) { return [($ord[$x] ?? 9999), $pos[$x]] <=> [($ord[$y] ?? 9999), $pos[$y]]; }); return $keys;
    };
    $S = [];
    if ($has('cover')) $S[] = ['type' => 'cover', 'title' => $typeLabel, 'lines' => ['점검일  {{inspection_date}}', '문서 번호  {{report_no}}']];
    if ($has('history')) { $S[] = ['type' => 'table', 'title' => '점검 이력', 'columns' => ['점검일', '점검자', '점검 내용', '비고'], 'rows' => [], 'history' => true, 'widths' => [1.2, 1.2, 3.2, 1.6]]; $S[] = ['type' => 'page_break']; }
    $S[] = ['type' => 'heading', 'text' => '1. 점검 개요'];
    $S[] = ['type' => 'kv', 'title' => '점검 정보', 'cols' => 2, 'rows' => [['고객명', '{{customer_name}}'], ['점검일', '{{inspection_date}}'], ['설치 장소', '{{customer_site}}'], ['고객 담당', '{{contact_name}}'], ['보고서 번호', '{{report_no}}'], ['종합 판정', '{{overall_status}}']]];
    $S[] = ['type' => 'table', 'title' => '점검 대상 정보', 'columns' => ['No.', '장비', '모델', 'S/N', 'OS', '판정'], 'repeat' => 'equipment', 'row' => ['{{eq.seq}}', '{{eq.name}}', '{{eq.model}}', '{{eq.serial}}', '{{eq.os}}', '{{eq.status}}'], 'rows' => [], 'widths' => [0.6, 1.8, 1.6, 2, 1.2, 1]];
    if ($type === 'workplan') { $S[] = ['type' => 'heading', 'text' => '2. 작업 절차']; $S[] = ['type' => 'steps', 'title' => '작업 절차']; }
    else {
        $S[] = ['type' => 'heading', 'text' => '2. 점검 결과'];
        if ($has('health')) $S[] = ['type' => 'health', 'title' => '종합 판정 · 장비 헬스'];
        foreach ($seq(['criteria', 'scope', 'visual']) as $k) { if ($k === 'visual') $S[] = ['type' => 'visual', 'title' => '육안 점검']; }
        $eqk = $seq(['disks', 'aggr', 'vol']);
        if ($eqk) {
            $S[] = ['type' => 'eq_start', 'title' => '{{eq.name}} ({{eq.model}})'];
            foreach ($eqk as $k) $S[] = ['type' => ['disks' => 'disks', 'aggr' => 'aggr', 'vol' => 'volumes'][$k], 'title' => ['disks' => '디스크 구성', 'aggr' => 'Aggregate 현황', 'vol' => '볼륨 현황'][$k]];
            $S[] = ['type' => 'eq_end'];
        }
        if ($has('findings')) $S[] = ['type' => 'findings', 'title' => '로그 분석 진단'];
    }
    $S[] = ['type' => 'text', 'title' => '엔지니어 진단 의견', 'text' => '{{diagnosis}}'];
    $S[] = ['type' => 'text', 'title' => '최종 Comment', 'text' => '{{final_comment}}'];
    $S[] = ['type' => 'signature', 'title' => '확인 및 서명', 'engineer_sign' => $has('eng_sign')];
    // 양식 설계에 같은 종류의 섹션이 없는 항목 (양식 편집 화면에서 표로 직접 더할 수 있음)
    foreach ($items as $it) { if (empty($it['on'])) continue; if (in_array($it['key'], $has('health') ? ['scope', 'kpi', 'util'] : ['criteria', 'scope', 'kpi', 'util'], true)) $skip[] = $it['label']; } // 판정 기준 표는 종합 판정 섹션에 함께 나옵니다
    $nc = count(array_filter($items, function ($it) { return !empty($it['on']) && !empty($it['cmd']); })); if ($nc) $skip[] = "점검 명령어별 결과 {$nc}개";
    return [fb_clean(['title' => $typeLabel, 'subtitle' => '', 'accent' => 'blue', 'sections' => $S]), $skip];
}

/* ---------- 값 채우기 ---------- */
/* 양식에 지정한 제출 회사로 보고서 내용의 회사 정보를 바꿉니다 (세 형식 공통) */
function fb_logo_path($name) { if (!preg_match('#^[\w\-]+\.(png|jpg)$#', (string)$name)) return null; $p = data_dir() . '/forms/logos/' . $name; return is_file($p) ? $p : null; }
function fb_ctx($spec, $ctx) {
    if (isset($ctx['brand'])) return $ctx;
    if (function_exists('brand_now') && brand_now()) { $ctx['brand'] = brand_now(); return $ctx; } // 보고서에서 고른 제출 회사가 양식에 적힌 회사보다 먼저
    $c = $spec['company'] ?? null; $ctx['brand'] = null;
    if ($c && ($c['mode'] ?? '') === 'other') {
        $e = $ctx['engineer'];
        $ctx['company'] = ['name' => $c['name'], 'address' => $c['address'] ?? '', 'tel' => ($c['tel'] ?? '') ?: ($e['phone'] ?? ''), 'email' => ($c['email'] ?? '') ?: ($e['email'] ?? '')];
        $ctx['brand'] = ['name' => $c['name'], 'logo' => fb_logo_path($c['logo'] ?? '')];
    }
    return $ctx;
}
/* 보고서별로 양식 표에 더한 줄: form_extra = {"섹션번호": {"title": 표 제목, "rows": [[..],..]}} (양식이 바뀌어 번호가 어긋나면 제목으로 찾음) */
function fb_extra_rows($X, $si, $s) { // $si = 섹션 번호, 장비별 반복 안의 표는 '번호@장비ID'
    $e = $X[(string)$si] ?? null; $t = (string)($s['title'] ?? ''); $at = strpos((string)$si, '@') !== false ? strstr((string)$si, '@') : '';
    if (!$e || (($e['title'] ?? '') !== '' && $t !== '' && $e['title'] !== $t)) { $e = null; foreach ($X as $k => $v) if ($t !== '' && is_array($v) && ($v['title'] ?? '') === $t && (strpos((string)$k, '@') !== false ? strstr((string)$k, '@') : '') === $at) { $e = $v; break; } }
    return $e ? array_map(function ($r) { return array_map(function ($c) { return mb_substr((string)$c, 0, 500); }, (array)$r); }, array_slice((array)($e['rows'] ?? []), 0, 100)) : [];
}
function fb_extra_clean($in, $spec, $eqIds = null) {
    $o = []; $in = (array)$in; $grp = fb_eq_groups($spec);
    $IN = fb_inputs($spec);
    $ri = []; foreach ($IN as $d) if ($d['scope'] === 'report' && array_key_exists($d['key'], (array)($in['_in'] ?? []))) $ri[$d['key']] = fb_str(((array)$in['_in'])[$d['key']], 2000);
    if ($ri) $o['_in'] = $ri;
    $ei = []; foreach ((array)($in['_eq'] ?? []) as $eid => $vals) { $eid = (int)$eid; if (!$eid || ($eqIds !== null && !in_array($eid, $eqIds, true))) continue; $r = []; foreach ($IN as $d) if ($d['scope'] === 'eq' && array_key_exists($d['key'], (array)$vals)) $r[$d['key']] = fb_str(((array)$vals)[$d['key']], 2000); if ($r) $ei[(string)$eid] = $r; }
    if ($ei) $o['_eq'] = (object)$ei;
    foreach ($in as $k => $v) {
        if (!preg_match('/^(\d+)(?:@(\d+))?$/', (string)$k, $km)) continue; $i = (int)$km[1]; $eid = isset($km[2]) ? (int)$km[2] : 0;
        $s = $spec['sections'][$i] ?? null; if (!$s || $s['type'] !== 'table') continue;
        if ($eid ? (!isset($grp[$i]) || ($eqIds !== null && !in_array($eid, $eqIds, true))) : isset($grp[$i])) continue; // 장비별 반복 안의 표는 장비마다
        $k = $eid ? "$i@$eid" : (string)$i;
        $n = max(1, count($s['columns'])); $rows = [];
        foreach (array_slice((array)($v['rows'] ?? []), 0, 100) as $r) { $r = array_map(function ($c) { return mb_substr(trim((string)$c), 0, 500); }, array_slice(array_values((array)$r), 0, $n)); if (implode('', $r) !== '') $rows[] = array_pad($r, $n, ''); }
        if ($rows) $o[$k] = ['title' => (string)($s['title'] ?? ''), 'rows' => $rows];
    }
    return $o;
}
/* 화면·AI 에 보여 줄 양식의 표 목록 (보고서별 줄을 더할 수 있는 표) */
function fb_extra_tables($spec, $X, $eqs = []) { // $eqs = [['id'=>..,'label'=>..], ...] 장비별 반복 안의 표는 장비마다 한 칸
    $o = []; $grp = fb_eq_groups($spec); $hd = ''; $at = array_flip((array)((((array)$X)['_auto'] ?? [])['t'] ?? [])); // 로그에서 읽어 채운 표
    foreach ($spec['sections'] as $i => $s) {
        if ($s['type'] === 'heading') $hd = trim($s['text'], " -\t");
        if ($s['type'] !== 'table' || !$s['columns']) continue;
        if (($s['title'] ?? '') === '') $s['title'] = $hd; // 제목 없는 표는 바로 위 큰 제목으로 부름
        if (isset($grp[$i])) { foreach ($eqs as $e) { $k = "$i@{$e['id']}"; $o[] = ['i' => $k, 'title' => $s['title'] ?? '', 'eq_id' => (int)$e['id'], 'eq' => $e['label'], 'columns' => $s['columns'], 'repeat' => !empty($s['repeat']), 'rows' => fb_extra_rows($X, $k, $s), 'auto' => isset($at[$k])]; } continue; }
        $o[] = ['i' => (string)$i, 'title' => $s['title'] ?? '', 'columns' => $s['columns'], 'repeat' => !empty($s['repeat']), 'history' => !empty($s['history']), 'rows' => fb_extra_rows($X, $i, $s), 'auto' => isset($at[(string)$i])];
    }
    return $o;
}
/* 점검 이력 표의 '이번 점검' 줄: 머리글로 열을 찾아 일자·작업자·작업내용을 채움 (다른 열은 지난 줄의 값을 따르거나 빈칸) */
function fb_history_row($cols, $date, $engineer, $what, $prev = null) {
    $r = []; $hit = false;
    foreach ($cols as $i => $c) {
        if (preg_match('/일자|날짜|점검일|작업일|date/iu', $c)) { $r[] = (string)$date; $hit = true; }
        elseif (preg_match('/작업자|점검자|엔지니어|담당|engineer/iu', $c)) $r[] = (string)$engineer;
        elseif (preg_match('/내용|내역|비고|작업$|점검$/u', $c)) $r[] = (string)$what;
        else $r[] = $prev ? (string)($prev[$i] ?? '') : '';
    }
    return $hit && $date !== '' ? $r : null;
}
function fb_history_what($date, $label) { $m = (int)substr((string)$date, 5, 2); return ($m ? $m . '월 ' : '') . preg_replace('/\s*보고서$/u', '', (string)$label); }
/* 점검 이력 표의 열 → 이력 대장 값 이름 (원본 모양 양식의 규칙과 같음) */
function fb_history_col($h) {
    $h = trim((string)$h);
    return preg_match('/일자|날짜|점검일|작업일|^date$/iu', $h) ? 'date' : (preg_match('/작업\s*자|점검\s*자|엔지니어|담당|engineer/iu', $h) ? 'engineer' : (preg_match('/내용|내역|작업\s*명|비고|description/iu', $h) ? 'work'
        : (preg_match('/구분|종류/u', $h) ? 'kind' : (preg_match('/결과|판정/u', $h) ? 'result' : (preg_match('/^(no\.?|번호|순번)$/iu', $h) ? 'seq' : (preg_match('/제품|대상|장비/u', $h) ? 'target' : ''))))));
}
/* MRS 모양 고객 양식의 점검 이력 표: 이력 대장의 줄(지난 점검 + 이번 점검)을 양식의 열에 맞춰 넣고, 양식 칸에 따로 적은 줄 중 대장에 없는 날짜의 줄을 더함.
   같은 날짜를 양식 칸에 직접 적었으면 적은 대로 (대장 줄 대신). 날짜 순, 이번 점검 줄은 맨 아래 */
function fb_history_ledger($cols, $raw, $typed) {
    $map = array_map('fb_history_col', array_values((array)$cols)); $di = array_search('date', $map, true);
    $mine = []; foreach ((array)$typed as $r) { $d = $di === false ? '' : trim((string)($r[$di] ?? '')); $mine[] = [$d, array_values((array)$r)]; }
    $typedDates = array_filter(array_column($mine, 0), 'strlen');
    $past = []; $cur = [];
    foreach ($raw as $h) { $h = (array)$h; $d = (string)($h['date'] ?? '');
        if ($d !== '' && in_array($d, $typedDates, true)) continue; // 양식 칸에 같은 날짜 줄을 적었으면 그 줄을 씀
        $v = ['date' => $d, 'engineer' => (string)($h['engineer'] ?? ''), 'kind' => (string)($h['kind'] ?? ''), 'target' => (string)($h['target'] ?? ''), 'result' => (string)($h['result_label'] ?? ''),
            'work' => (string)($h['note'] ?? '') !== '' ? (string)$h['note'] : ((string)($h['kind'] ?? '') !== '' ? fb_history_what($d, $h['kind']) : (string)($h['summary'] ?? ''))];
        $row = array_map(function ($k) use ($v) { return $k !== '' && $k !== 'seq' ? $v[$k] : ''; }, $map);
        if (!empty($h['cur'])) $cur[] = [$d, $row]; else $past[] = [$d, $row]; }
    $all = array_merge($past, $mine); usort($all, function ($a, $b) { return strcmp($a[0] === '' ? '9999' : $a[0], $b[0] === '' ? '9999' : $b[0]); });
    $rows = array_column(array_merge($all, $cur), 1); $si = array_search('seq', $map, true);
    if ($si !== false) foreach ($rows as $i => &$r) if (trim((string)($r[$si] ?? '')) === '') $r[$si] = (string)($i + 1); unset($r);
    return $rows;
}
/* 줄들에 이번 점검 줄을 붙임 (같은 일자가 이미 있으면 그대로) */
function fb_history_merge($cols, $rows, $date, $engineer, $what) {
    $di = null; foreach ($cols as $i => $c) if (preg_match('/일자|날짜|점검일|작업일|date/iu', $c)) { $di = $i; break; }
    if ($di === null || (string)$date === '') return $rows;
    foreach ($rows as $r) if (trim((string)($r[$di] ?? '')) === (string)$date) return $rows;
    $n = fb_history_row($cols, $date, $engineer, $what, $rows ? end($rows) : null); if ($n) $rows[] = $n;
    return $rows;
}
/* 장비별 반복(eq_start~eq_end) 안에 있는 섹션 번호 → 반복 시작 번호 */
function fb_eq_groups($spec) { $g = []; $st = null; foreach ($spec['sections'] as $i => $s) { if ($s['type'] === 'eq_start') { $st = $i; continue; } if ($s['type'] === 'eq_end') { $st = null; continue; } if ($st !== null) $g[$i] = $st; } return $g; }
/* 작성 시 입력 칸 목록 (양식에 정의한 것 + 섹션에 {{in.x}}·{{eq.in.x}} 로만 쓴 것) */
function fb_inputs($spec) {
    $o = []; foreach ($spec['inputs'] ?? [] as $d) $o[$d['key']] = $d;
    preg_match_all('/\{\{\s*(eq\.)?in\.([a-z][a-z0-9_]{0,29})\s*\}\}/', json_encode($spec['sections'], JSON_UNESCAPED_UNICODE), $m, PREG_SET_ORDER);
    foreach ($m as $x) if (!isset($o[$x[2]])) $o[$x[2]] = ['key' => $x[2], 'label' => $x[2], 'scope' => $x[1] ? 'eq' : 'report'];
    return array_values($o);
}
/* 보고서 화면에 보여 줄 입력 칸 (값 = 이 보고서에 넣은 값, 없으면 기본값) */
function fb_inputs_out($spec, $X, $eqs = []) {
    $X = (array)$X; $ri = (array)($X['_in'] ?? []); $ei = (array)($X['_eq'] ?? []); $o = ['report' => [], 'eq' => []];
    foreach (fb_inputs($spec) as $d) {
        if ($d['scope'] === 'report') $o['report'][] = $d + ['value' => array_key_exists($d['key'], $ri) ? $ri[$d['key']] : ($d['default'] ?? ''), 'filled' => array_key_exists($d['key'], $ri)];
        else foreach ($eqs as $e) { $v = (array)($ei[(string)$e['id']] ?? []); $o['eq'][] = $d + ['eq_id' => (int)$e['id'], 'eq' => $e['label'], 'value' => array_key_exists($d['key'], $v) ? $v[$d['key']] : ($d['default'] ?? ''), 'filled' => array_key_exists($d['key'], $v),
            'auto' => in_array($d['key'], (array)(((array)((((array)($X['_auto'] ?? []))['eq']) ?? []))[(string)$e['id']] ?? []), true)]; } // auto = 로그에서 읽은 값
    }
    return $o;
}
function fb_in_val($d, $vals, $ctx) { if (array_key_exists($d['key'], $vals)) return (string)$vals[$d['key']]; if (($d['default'] ?? '') !== '') return $d['default']; return !empty($ctx['blank']) ? '' : (!empty($ctx['sample']) ? "‹{$d['label']}›" : ''); }
function fb_values($ctx, $spec = null) {
    $v = tpl_values($ctx);
    if ($spec) { $ri = (array)(((array)($ctx['form_extra'] ?? []))['_in'] ?? []); foreach (fb_inputs($spec) as $d) if ($d['scope'] === 'report') $v['in.' . $d['key']] = fb_in_val($d, $ri, $ctx); }
    $v['today'] = today(); $v['findings_count'] = (string)array_sum(array_map(function ($e) { return count($e['analysis']['findings'] ?? []); }, $ctx['equipments']));
    $v['contact_position'] = $ctx['customer']['contact_position'] ?? '';
    return $v;
}
function fb_eq_values($e, $spec = null, $ctx = []) {
    $v = ['eq.seq' => (string)$e['seq'], 'eq.name' => $e['name'], 'eq.hostname' => (string)(((array)($e['parsed']['system'] ?? []))['hostname'] ?? '') ?: (string)$e['name'], /* 로그에 호스트 이름이 없으면 등록한 장비 이름 */ 'eq.label' => (string)($e['label'] ?? ''), 'eq.model' => $e['model'], 'eq.serial' => $e['serial'], 'eq.os' => $e['os_version'], 'eq.status' => $e['analysis']['status_label'] ?? '',
        'eq.score' => (string)($e['analysis']['score'] ?? ''), 'eq.disk' => $e['disk_info'] ?? '', 'eq.location' => $e['location'] ?? '', 'eq.ha' => $e['ha_type'] ?? '',
        'eq.findings' => implode("\n", array_map(function ($f) { return '· ' . $f['title']; }, array_slice($e['analysis']['findings'] ?? [], 0, 5))) ?: (no_finding_row($e)[0] === 'Normal' ? '이상 없음' : NA_TEXT)]; // 로그로 판정했을 때만 '이상 없음'
    foreach (VISUAL_ITEMS as [$k]) $v["eq.vi_$k"] = $e['visual'][$k] ?? '';
    if ($spec) { $ei = (array)(((array)(((array)($ctx['form_extra'] ?? []))['_eq'] ?? []))[(string)($e['id'] ?? '')] ?? []); foreach (fb_inputs($spec) as $d) if ($d['scope'] === 'eq') $v['eq.in.' . $d['key']] = fb_in_val($d, $ei, $ctx); }
    if (!empty($ctx['blank'])) foreach ($v as $k => $x) if (is_string($x)) $v[$k] = ''; // 빈 양식 미리보기
    return $v;
}
function fb_sub($s, $vals) { return preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', function ($m) use ($vals) { return (string)($vals[$m[1]] ?? ''); }, (string)$s); }
function fb_tone($v) {
    $k = mb_strtolower(trim(preg_replace('/^[●▲■–\s]+/u', '', (string)$v))); if ($k === '' || $k === '미확인' || $k === NA_TEXT) return null;
    if (preg_match('/비정상|critical|위험|불량|fail|이상 있음|점검 필요/u', $k)) return 'critical';
    if (preg_match('/warning|요주의|주의|monitor/u', $k)) return 'warning';
    if (preg_match('/^(정상|normal|양호|ok|good)\b|^정상/u', $k)) return 'normal';
    return null;
}
function fb_status_cols($head) { $o = []; foreach ($head as $i => $h) if (preg_match('/상태|판정|결과|status|등급/iu', is_array($h) ? ($h['v'] ?? '') : $h)) $o[] = $i; return $o; }

/* 설계 + 보고서 내용 → 그리기 블록 (세 형식이 같은 블록을 씁니다)
   eq_start~eq_end 사이 섹션은 장비마다 새 장에서 되풀이: {{eq.*}}·{{eq.in.*}} 를 그 장비 값으로, 자동 표(aggr·volumes·disks·visual·findings)는 그 장비만 */
function fb_blocks($spec, $ctx) {
    $V = fb_values($ctx, $spec); $eqs = $ctx['equipments']; $out = []; $X = (array)($ctx['form_extra'] ?? []);
    $secs = $spec['sections']; $n = count($secs);
    for ($si = 0; $si < $n; $si++) {
        $s = $secs[$si];
        if ($s['type'] === 'eq_end') continue;
        if ($s['type'] === 'cover') { $out[] = ['t' => 'cover', 'title' => fb_sub($s['title'] ?: $spec['title'], $V), 'customer' => $ctx['customer']['name'], 'lines' => array_map(function ($l) use ($V) { return fb_sub($l, $V); }, $s['lines'] ?? [])]; continue; }
        if ($s['type'] === 'eq_start') {
            $grp = []; for ($j = $si + 1; $j < $n && $secs[$j]['type'] !== 'eq_end'; $j++) $grp[$j] = $secs[$j];
            foreach ($eqs ?: [] as $e) {
                $EV = fb_eq_values($e, $spec, $ctx) + $V; $out[] = ['t' => 'break'];
                if (!empty($s['title'])) $out[] = ['t' => 'heading', 'text' => fb_sub($s['title'], $EV)];
                foreach ($grp as $gi => $g) fb_sec($out, $g, $gi, $EV, [$e], $X, $ctx, $gi . '@' . $e['id'], $spec);
            }
            $si = $j; continue;
        }
        fb_sec($out, $s, $si, $V, $eqs, $X, $ctx, (string)$si, $spec);
    }
    return $out;
}
function fb_sec(&$out, $s, $si, $V, $eqs, $X, $ctx, $xk, $spec) {
        $t = $s['type']; $title = isset($s['title']) ? fb_sub($s['title'], $V) : '';
        if ($t === 'page_break') { $out[] = ['t' => 'break']; return; }
        if ($t === 'spacer') { $out[] = ['t' => 'space', 'cm' => $s['size'] ?? 1.0]; return; }
        if ($t === 'heading') { $out[] = ['t' => 'heading', 'text' => fb_sub($s['text'], $V)]; return; }
        if ($t === 'text') { $out[] = ['t' => 'text', 'title' => $title, 'text' => trim(fb_sub($s['text'] ?? '', $V)) ?: '-', 'doc' => preg_match('/^\{\{\s*diagnosis\s*\}\}$/', trim($s['text'] ?? '')) && trim((string)($ctx['diagnosis'] ?? '')) !== '' ? (string)$ctx['diagnosis'] : null]; return; } // doc = 진단 의견만 든 글 상자 (PDF·엑셀은 문서 구조대로)
        if ($t === 'kv') {
            $cells = array_map(function ($r) use ($V) { return [fb_sub($r[0], $V), fb_sub($r[1], $V) ?: '-']; }, $s['rows']);
            if ($s['cols'] === 2) { $rows = []; foreach (array_chunk($cells, 2) as $p) $rows[] = array_merge($p[0], $p[1] ?? ['', '']); $o = ['col_w' => [1.2, 2.6, 1.2, 2.6], 'label_cols' => [0, 2]]; }
            else { $rows = $cells; $o = ['col_w' => [1.4, 6.6], 'label_cols' => [0]]; }
            $out[] = ['t' => 'table', 'title' => $title, 'rows' => $rows, 'o' => $o + ['header' => false, 'align' => ['c', 'l', 'c', 'l'], 'status' => []]]; return;
        }
        if ($t === 'table') {
            $head = array_map(function ($c) use ($V) { return fb_sub($c, $V); }, $s['columns']); $rows = $head ? [$head] : [];
            foreach ($s['rows'] as $r) $rows[] = array_map(function ($c) use ($V) { return fb_sub($c, $V); }, $r);
            if (($s['repeat'] ?? '') === 'equipment') foreach ($eqs as $e) { $EV = fb_eq_values($e, $spec, $ctx) + $V; $rows[] = array_map(function ($c) use ($EV) { return fb_sub($c, $EV); }, $s['row']); }
            $xr = fb_extra_rows($X, $xk, $s); // 이 보고서에만 넣은 줄 (점검 이력 등)
            if (!empty($s['history']) && empty($ctx['sample'])) $xr = ($hraw = (array)(((array)($ctx['history'] ?? []))['raw'] ?? [])) ? fb_history_ledger($s['columns'], $hraw, $xr) // 점검 이력 표: 이력 대장(과거 줄·이번 점검) + 양식 칸에 따로 적은 줄 (2026-12-11 과거 이력이 고객 양식에 안 들어가던 것)
                : fb_history_merge($s['columns'], $xr, $ctx['report']['date'] ?? '', $ctx['engineer']['name'] ?? '', fb_history_what($ctx['report']['date'] ?? '', $ctx['report']['type_label'] ?? ''));
            foreach ($xr as $r1) $rows[] = $r1;
            if (!$rows) return;
            $n = max(array_map('count', $rows)); foreach ($rows as &$r) $r = array_pad($r, $n, ''); unset($r);
            $w = $s['widths'] ?? null; if (!$w || count($w) !== $n) $w = fb_auto_widths($rows);
            $out[] = ['t' => 'table', 'title' => $title, 'rows' => $rows, 'o' => ['header' => (bool)$head, 'col_w' => $w, 'status' => $head ? fb_status_cols($head) : [], 'label_cols' => []]]; return;
        }
        if ($t === 'visual') {
            $keys = $s['items'] ?? array_column(VISUAL_ITEMS, 0); $names = array_column(VISUAL_ITEMS, 1, 0);
            $rows = [array_merge(['점검 항목'], array_map(function ($e) { return "System {$e['seq']}\n" . $e['model']; }, $eqs ?: [['seq' => 1, 'model' => '-']]))];
            foreach ($keys as $k) { $r = [($s['labels'][$k] ?? '') ?: $names[$k]]; foreach ($eqs as $e) $r[] = ($e['visual'][$k] ?? '') ?: (!empty($ctx['field_out']) ? '' : '-'); if (!$eqs) $r[] = '-'; $rows[] = $r; } // 현장용 출력: 손으로 적게 빈칸
            $n = count($rows[0]);
            $out[] = ['t' => 'table', 'title' => $title ?: '육안 점검', 'rows' => $rows, 'o' => ['header' => true, 'col_w' => array_merge([2.4], array_fill(0, $n - 1, max(1.0, 5.6 / max(1, $n - 1)))), 'status' => range(1, $n - 1), 'label_cols' => [0], 'align' => array_merge(['l'], array_fill(0, $n - 1, 'c'))]]; return;
        }
        if ($t === 'health' && !empty($ctx['field_blank'])) { // 현장용 빈 양식: 판정·점수는 빈칸 (값을 지어내지 않음)
            $B = health_board($ctx);
            $out[] = ['t' => 'table', 'title' => $title ?: '종합 판정 및 장비 헬스', 'rows' => [['종합 판정', '']], 'o' => ['header' => false, 'col_w' => [1.4, 6.6], 'label_cols' => [0], 'status' => [], 'align' => ['c', 'l']]];
            $rows = [array_merge(['장비', '판정', '점수'], $B['labels'])]; $n = count($rows[0]);
            foreach ($B['rows'] as $r) $rows[] = array_pad(['#' . $r['seq'] . ' ' . $r['name']], $n, '');
            $out[] = ['t' => 'table', 'title' => '', 'rows' => $rows, 'o' => ['header' => true, 'col_w' => array_merge([2.0, 0.8, 0.6], array_fill(0, $n - 3, 0.9)), 'status' => [], 'label_cols' => [], 'align' => array_merge(['l'], array_fill(0, $n - 1, 'c'))]];
            if ($s['criteria'] ?? true) $out[] = ['t' => 'table', 'title' => '판정 기준', 'rows' => health_criteria_rows(), 'o' => ['header' => true, 'col_w' => [1.3, 2.6, 2.6, 2.6], 'status' => [], 'label_cols' => [0], 'align' => ['c', 'l', 'l', 'l']]];
            return;
        }
        if ($t === 'health') {
            $B = health_board($ctx);
            $out[] = ['t' => 'table', 'title' => $title ?: '종합 판정 및 장비 헬스', 'rows' => [['종합 판정', $B['word'] . '  (' . $B['summary'] . ')']], 'o' => ['header' => false, 'col_w' => [1.4, 6.6], 'label_cols' => [0], 'status' => [1], 'align' => ['c', 'l']]];
            $rows = [array_merge(['장비', '판정', '점수'], $B['labels'])];
            foreach ($B['rows'] as $r) { $c = ['#' . $r['seq'] . ' ' . $r['name'], HEALTH_WORD[$r['status']], $r['score'] === null ? '-' : (string)$r['score']]; foreach ($B['keys'] as $k) { $v = $r['domains'][$k] ?? 'na'; $c[] = HEALTH_MARK[$v] . ' ' . HEALTH_WORD[$v]; } $rows[] = $c; }
            $n = count($rows[0]);
            $out[] = ['t' => 'table', 'title' => '', 'rows' => $rows, 'o' => ['header' => true, 'col_w' => array_merge([2.0, 0.8, 0.6], array_fill(0, $n - 3, 0.9)), 'status' => range(1, $n - 1), 'label_cols' => [], 'align' => array_merge(['l'], array_fill(0, $n - 1, 'c'))]];
            $out[] = ['t' => 'note', 'text' => "● 정상  ▲ 주의  ■ 위험  – 확인 못 함(로그에 해당 출력 없음, 판정 제외) · " . HEALTH_RULE_TEXT];
            if ($s['criteria'] ?? true) $out[] = ['t' => 'table', 'title' => '판정 기준', 'rows' => health_criteria_rows(), 'o' => ['header' => true, 'col_w' => [1.3, 2.6, 2.6, 2.6], 'status' => [], 'label_cols' => [0], 'align' => ['c', 'l', 'l', 'l']]];
            return;
        }
        if ($t === 'steps') { // 작업계획서의 상세 절차 (보고서마다 엔지니어가 적은 단계)
            $rows = [['No.', '단계', '작업 내용', '세부 사항', '영향', '소요(분)']];
            foreach ($ctx['plan']['steps'] ?? [] as $st) $rows[] = [$st['no'] ?? '', $st['phase'] ?? '', $st['activity'] ?? '', $st['detail'] ?? '', $st['impact'] ?? '', (string)($st['minutes'] ?? '')];
            if (count($rows) === 1) $rows[] = ['-', '-', '등록된 절차가 없습니다.', '', '', ''];
            $out[] = ['t' => 'table', 'title' => $title ?: '상세 작업 절차', 'rows' => $rows, 'o' => ['header' => true, 'col_w' => [0.6, 1.0, 2.2, 3.2, 1.0, 0.7], 'status' => [], 'label_cols' => [], 'align' => ['c', 'l', 'l', 'l', 'l', 'c']]];
            return;
        }
        if (in_array($t, ['aggr', 'volumes', 'disks'], true)) {
            foreach ($eqs as $e) {
                $tt = ($title ?: FB_DATA_TYPES[$t]) . (count($eqs) > 1 ? " – System {$e['seq']} " . $e['name'] : '');
                if (!empty($s['columns']) && $t !== 'disks') { [$rows, $o] = fb_data_cols($t, $e, $s); }
                elseif ($t === 'aggr') { $rows = p_aggr_rows($e, 30); $o = ['col_w' => [1.6, 1.8, 1.0, 1.0, 0.8, 1.0], 'align' => ['l', 'l', 'r', 'r', 'c', 'r']]; }
                elseif ($t === 'volumes') { $rows = p_vol_rows($e, $s['limit'] ?? 10); $o = ['col_w' => [1.3, 1.8, 1.0, 1.0, 0.8, 0.8, 1.0], 'align' => ['l', 'l', 'r', 'r', 'c', 'c', 'c'], 'status' => [6]]; }
                else { $d = disk_report_rows($e); $rows = $d['layout'] ?: [['구분', '내용'], ['디스크 구성', '로그에 RAID 구성표(vol status -r / sysconfig -r)가 없습니다.']]; $o = ['col_w' => $d['layout'] ? [1.5, 0.9, 0.6, 0.7, 0.8, 0.6, 1.4, 1.0] : [1.4, 6.6], 'align' => array_fill(0, 8, 'c')]; }
                if (!empty($ctx['field_blank'])) { // 현장용 빈 양식: 값 없이 손으로 적을 빈 줄만
                    if ($t === 'disks') { $rows = [['구분', '파트넘버', '용량', '개수', '비고']]; $o = ['col_w' => [1.6, 2.0, 1.2, 1.0, 2.2], 'align' => array_fill(0, 5, 'c')]; }
                    $hd = $rows[0]; $rows = [$hd]; for ($bi = 0; $bi < 5; $bi++) $rows[] = array_fill(0, count($hd), ''); unset($o['status']);
                }
                $out[] = ['t' => 'table', 'title' => $tt, 'rows' => $rows, 'o' => $o + ['header' => true, 'status' => [], 'label_cols' => []]];
            }
            return;
        }
        if ($t === 'findings') {
            $rows = [$s['columns'] ?? ['장비', '등급', '구분', '진단 내용', '권고 조치']];
            foreach ($eqs as $e) foreach ($e['analysis']['findings'] ?? [] as $f) $rows[] = ["System {$e['seq']}", STATUS_TEXT[$f['severity']] ?? $f['severity'], $f['category'], $f['title'] . (!empty($f['detail']) ? ' - ' . $f['detail'] : ''), $f['recommendation'] ?? ''];
            if (!empty($ctx['field_blank'])) { $rows = [$rows[0]]; for ($bi = 0; $bi < 4; $bi++) $rows[] = array_fill(0, count($rows[0]), ''); }
            elseif (count($rows) === 1) $rows[] = ['-', 'Normal', '-', '주요 이상 징후가 발견되지 않았습니다.', '정기 모니터링 유지'];
            $out[] = ['t' => 'table', 'title' => $title ?: '진단 결과', 'rows' => $rows, 'o' => ['header' => true, 'col_w' => [1.1, 0.9, 1.1, 3.6, 2.6], 'status' => [1], 'label_cols' => [], 'align' => ['c', 'c', 'c', 'l', 'l']]]; return;
        }
        if ($t === 'signature') {
            $L = ($s['labels'] ?? []) + ['company' => '회사명', 'contact' => '연락처', 'engineer' => '점검자', 'customer' => '고객 확인'];
            $e = $ctx['engineer']; $c = $ctx['company'];
            $img = !empty($s['engineer_sign']) ? ($e['sign'] ?? null) : null; $en = trim($e['name'] . ' ' . ($e['title'] ?? ''));
            $tel = ($ctx['brand'] ?? null) ? ($c['tel'] ?? '') : ($e['phone'] ?: ($c['tel'] ?? '')); $mail = ($ctx['brand'] ?? null) ? ($c['email'] ?? '') : $e['email'];
            $rows = [[$L['company'], $c['name'] ?: '-', $L['contact'], trim($tel . ($mail ? '  ' . $mail : '')) ?: '-'],
                [$L['engineer'], $img ? ['v' => $en ?: '-', 'align' => 'l'] : $en . ' (서명)', $L['customer'], sign_cell(customer_signer($ctx))]];
            $out[] = ['t' => 'table', 'title' => $title, 'rows' => $rows, 'o' => ['header' => false, 'col_w' => [1.2, 3.0, 1.2, 2.6], 'label_cols' => [0, 2], 'status' => [], 'align' => ['c', 'l', 'c', 'l'], 'sign' => true, 'sign_img' => $img]];
        }
}
/* aggr·volumes 를 고객 양식의 열 순서로 (로그에서 읽은 값만, 없는 값·blank 는 빈칸) */
function fb_data_cols($t, $e, $s) {
    $list = $t === 'aggr' ? array_slice($e['parsed']['aggregates'] ?? [], 0, 60) : array_slice($e['parsed']['volumes'] ?? [], 0, $s['limit'] ?? 10);
    $gb = function ($v) use ($s) { if ($v === null || $v === '') return ''; return ($s['unit'] ?? '') === 'gb' ? number_format((float)$v, 0, '.', '') : human_gb($v); };
    $rows = [array_column($s['columns'], 0)]; $al = [];
    foreach ($s['columns'] as [$h, $f]) $al[] = in_array($f, ['total', 'used', 'avail'], true) ? 'r' : (in_array($f, ['pct', 'inode', 'state'], true) ? 'c' : 'l');
    foreach ($list as $a) {
        $r = [];
        foreach ($s['columns'] as [$h, $f]) {
            switch ($f) {
                case 'name': $r[] = (string)$a['name']; break; case 'node': $r[] = (string)($a['node'] ?? ''); break; case 'aggr': $r[] = (string)($a['aggr'] ?? ''); break;
                case 'total': $r[] = $gb($a['total_gb'] ?? null); break; case 'used': $r[] = $gb($a['used_gb'] ?? null); break; case 'avail': $r[] = $gb($a['avail_gb'] ?? null); break;
                case 'pct': $r[] = isset($a['pct']) ? $a['pct'] . '%' : ''; break; case 'inode': $r[] = isset($a['inode_pct']) ? $a['inode_pct'] . '%' : ''; break;
                case 'state': $r[] = (string)($a['state'] ?? ''); break; default: $r[] = '';
            }
        }
        $rows[] = $r;
    }
    if (count($rows) === 1) { $r = array_fill(0, count($s['columns']), ''); $r[0] = '로그 데이터 없음'; $rows[] = $r; }
    $w = array_map(function ($c) { return $c[1] === 'name' ? 2.0 : ($c[1] === 'blank' ? 1.1 : 1.0); }, $s['columns']);
    return [$rows, ['col_w' => $w, 'align' => $al]];
}
/* 열 너비: 내용 길이에 맞춰 (짧은 번호 칸은 좁게, 긴 설명 칸은 넓게) */
function fb_auto_widths($rows) {
    $n = count($rows[0]); $w = array_fill(0, $n, 1.0);
    for ($i = 0; $i < $n; $i++) { $m = 2; foreach (array_slice($rows, 0, 30) as $r) { $v = (string)(is_array($r[$i] ?? '') ? ($r[$i]['v'] ?? '') : ($r[$i] ?? '')); foreach (explode("\n", $v) as $ln) $m = max($m, min(40, text_pt($ln, 1))); } $w[$i] = max(0.6, sqrt($m)); }
    return $w;
}
function fb_cell_v($c) { return is_array($c) ? (string)($c['v'] ?? '') : (string)$c; }

/* ---------- PPT (16:9) ---------- */
function fb_build_pptx($spec, $ctx, $path) {
    $ctx = fb_ctx($spec, $ctx); $brand = $ctx['brand'];
    $sw = WIDE_W; $sh = WIDE_H; $L = cm(1.2); $W = $sw - 2 * $L; $bottom = $sh - cm(1.35); $acc = fb_accent($spec);
    $prs = new Pptx($sw, $sh); $slides = []; $s = null; $y = 0; $y0 = 0; $size = 9;
    $title = $spec['title']; $sub = trim($ctx['customer']['name'] . '  ·  ' . $ctx['report']['date'] . '  ·  No. ' . $ctx['report']['no']);
    $new = function ($first = false) use (&$s, &$y, &$y0, &$slides, $prs, $sw, $L, $W, $acc, $title, $sub, $spec, $brand) {
        $s = $prs->slide(); $slides[] = $s;
        if ($first) {
            k_rect($s, 0, 0, $sw, cm(3.1), C_LIGHT); k_rect($s, 0, cm(3.1), $sw, cm(0.06), C_SKY); k_rect($s, $L, cm(0.75), cm(0.16), cm(1.6), $acc);
            k_text($s, $L + cm(0.45), cm(0.6), $W - cm(6), cm(1.1), $title, 22, true, C_NAVY, 'l', 'm', 1.0);
            k_text($s, $L + cm(0.45), cm(1.7), $W - cm(6), cm(0.7), trim(($spec['subtitle'] ? $spec['subtitle'] . '  ·  ' : '') . $sub), 10, false, C_GREY, 'l', 'm', 1.0);
            if ($brand) k_brand($s, $sw - $L - cm(4.2), cm(1.5), cm(4.2), cm(1.3), $brand, 'r', 12); else k_logo($s, $sw - $L - cm(3.2), cm(1.5), cm(3.2), 'color');
            $y = cm(3.7); $y0 = $y;
        } else {
            $y0 = cm(1.8);
            k_rect($s, $L, cm(0.55), cm(0.12), cm(0.6), $acc);
            k_text($s, $L + cm(0.3), cm(0.45), $W * 0.6, cm(0.8), $title, 12, true, C_NAVY, 'l', 'm', 1.0);
            k_text($s, $L + $W * 0.5, cm(0.45), $W * 0.5, cm(0.8), $sub, 8, false, C_GREY, 'r', 'm', 1.0);
            k_line($s, $L, cm(1.45), $L + $W, cm(1.45));
            $y = cm(1.8);
        }
    };
    $head = function ($t) use (&$s, &$y, $L, $W, $acc) {
        k_rect($s, $L, $y + cm(0.1), cm(0.12), cm(0.45), $acc);
        k_text($s, $L + cm(0.3), $y, $W - cm(0.3), cm(0.65), $t, 11, true, C_NAVY, 'l', 'm', 1.0); $y += cm(0.8);
    };
    $blocks = fb_blocks($spec, $ctx); $cover = ($blocks[0]['t'] ?? '') === 'cover' ? array_shift($blocks) : null;
    if ($cover) { // 표지 한 장
        $slides[] = p_cover($prs, $cover, $acc, $brand);
        $new();
    } else $new(true);
    foreach ($blocks as $b) {
        if ($b['t'] === 'cover') continue;
        if ($b['t'] === 'break') { if ($y > $y0 + cm(0.1)) $new(); continue; } // 이미 새 장의 첫머리면 넘기지 않음
        if ($b['t'] === 'space') { $y = min($bottom, $y + (int)cm($b['cm'])); continue; }
        if ($b['t'] === 'heading') {
            if ($y + cm(2.2) > $bottom) $new();
            k_text($s, $L, $y, $W, cm(0.8), $b['text'], 14, true, $acc, 'l', 'm', 1.0); k_line($s, $L, $y + cm(0.82), $L + $W, $y + cm(0.82), $acc, 1.0); $y += cm(1.05); continue;
        }
        if ($b['t'] === 'note') { $y -= cm(0.25); k_text($s, $L, $y, $W, cm(0.6), $b['text'], 7, false, C_GREY, 'l', 't', 1.05); $y += cm(0.75); continue; }
        if ($b['t'] === 'text') {
            $lines = []; foreach (explode("\n", $b['text']) as $ln) { $per = max(10, (int)floor(($W / 12700 - 20) / ($size * 1.0))); do { $lines[] = mb_substr($ln, 0, $per); $ln = mb_substr($ln, $per); } while ($ln !== ''); }
            $lh = $size * 1.35 * 12700; $first = true;
            while ($lines) {
                $room = (int)floor(($bottom - $y - ($first && $b['title'] ? cm(0.8) : 0) - cm(0.4)) / $lh);
                if ($room < 2) { $new(); continue; }
                if ($first && $b['title']) $head($b['title']); $first = false;
                $chunk = array_splice($lines, 0, $room); $h = (int)(count($chunk) * $lh + cm(0.35));
                k_rect($s, $L, $y, $W, $h, C_PALE, C_LINE); k_rect($s, $L, $y, cm(0.08), $h, $acc);
                k_text($s, $L + cm(0.25), $y + cm(0.1), $W - cm(0.4), $h - cm(0.1), implode("\n", $chunk), $size, false, C_INK, 'l', 't', 1.2);
                $y += $h + cm(0.35);
            }
            continue;
        }
        // 표: 슬라이드를 넘으면 행을 나눠 다음 장에 머리줄과 함께 이어 그립니다
        $o = $b['o']; $rows = $b['rows']; $hd = $o['header'] ? array_shift($rows) : null; $n = count($b['rows'][0]);
        $cw = $o['col_w'] ?? array_fill(0, $n, 1); $tot = array_sum($cw); $widths = array_map(function ($v) use ($W, $tot) { return (int)($W * $v / $tot); }, $cw);
        $sgi = $o['sign_img'] ?? null; $minh = $sgi ? cm(1.4) : cm(0.62);
        $rh = function ($r) use ($widths, $size, $minh) { $h = $minh; foreach ($r as $i => $c) $h = max($h, row_need(fb_cell_v($c), $widths[$i] ?? $widths[0], $size)); return $h; };
        $hh = $hd ? $rh($hd) : 0; $first = true;
        $st = $o['status']; $tint = function ($ri, $c, $v) use ($st) { if (!in_array($c, $st, true)) return null; $t = fb_tone($v); return $t ? STATUS_COLOR[$t] : null; };
        $opt = ['col_w' => $cw, 'header' => (bool)$hd, 'size' => $size, 'label_cols' => $o['label_cols'], 'align' => $o['align'] ?? array_fill(0, $n, 'c'), 'tint' => $tint, 'row_h' => $minh];
        if ($sgi && $y + ($b['title'] ? cm(0.8) : 0) + array_sum(array_map($rh, $rows)) > $bottom) $new(); // 서명 표는 나누지 않습니다
        while ($rows || ($first && !$hd && !$rows)) {
            $tt = $first && $b['title'] ? cm(0.8) : 0;
            $avail = $bottom - $y - $tt - $hh;
            $take = []; $used = 0;
            foreach ($rows as $r) { $h = $rh($r); if ($take && $used + $h > $avail) break; if (!$take && $h > $avail && $y > cm(4)) break; $take[] = $r; $used += $h; }
            if (!$take) { $new(); continue; }
            if ($tt) $head($b['title']); $first = false;
            $y = k_table($s, $L, $y, $W, $hd ? array_merge([$hd], $take) : $take, $opt);
            if ($sgi && count($take) === 2 && ($sz = @getimagesize($sgi))) { // 점검자 칸 오른쪽에 서명 그림
                $kw = array_map(function ($v) use ($W, $tot) { return (int)($W * $v / $tot); }, $cw); $h1 = $rh($take[1]);
                $bw = (int)($kw[1] * 0.45); $bh = $h1 - cm(0.2); $k = min($bw / $sz[0], $bh / $sz[1]); $ih = (int)($sz[1] * $k); $iw = (int)($sz[0] * $k);
                k_image($s, $sgi, $L + $kw[0] + $kw[1] - $iw - cm(0.3), $y - $h1 + intdiv($h1 - $ih, 2), $ih);
            }
            $y += cm(0.35);
            $rows = array_slice($rows, count($take));
            if ($rows) $new();
        }
    }
    $tot = count($slides); foreach ($slides as $i => $sl) if (!($cover && $i === 0)) k_footer($sl, $sw, $sh, $ctx['company'], $i + 1, $tot, $brand);
    $prs->save($path);
}

/* ---------- 엑셀 (한 시트, 8칸 격자에 표를 맞춰 합침) ---------- */
function fb_build_xlsx($spec, $ctx, $path) {
    $ctx = fb_ctx($spec, $ctx);
    $x = new Xlsx(); $x->title = $spec['title']; $ws = $x->sheet(mb_substr($spec['title'], 0, 28) ?: '보고서'); $acc = fb_accent($spec);
    $blocks = fb_blocks($spec, $ctx);
    if (($blocks[0]['t'] ?? '') === 'cover') { // 표지 시트
        $cv = array_shift($blocks); x_cover($x, $cv + ['company' => $ctx['company']['name'] ?: 'DATANEX'], $acc);
    }
    $wc = 8; foreach ($blocks as $b) if ($b['t'] === 'table') $wc = max($wc, min(12, count($b['rows'][0])));
    for ($c = 1; $c <= $wc; $c++) $ws->widths[$c] = 13;
    $ws->merges[] = 'A1:' . col_letter($wc) . '1'; $ws->merges[] = 'A2:' . col_letter($wc) . '2';
    for ($r = 1; $r <= 2; $r++) for ($c = 1; $c <= $wc; $c++) $ws->set($r, $c, null, $x->st->get(['fill' => C_LIGHT]));
    $ws->set(1, 1, $spec['title'], $x->st->get(['size' => 18, 'bold' => true, 'color' => C_NAVY, 'fill' => C_LIGHT, 'indent' => 1]));
    $ws->set(2, 1, trim(($spec['subtitle'] ? $spec['subtitle'] . '  ·  ' : '') . $ctx['customer']['name'] . '  ·  ' . $ctx['report']['date'] . '  ·  No. ' . $ctx['report']['no']), $x->st->get(['size' => 9, 'color' => C_GREY, 'fill' => C_LIGHT, 'indent' => 1]));
    if ($ctx['brand']) { if ($ctx['brand']['logo']) $ws->images[] = [$ctx['brand']['logo'], max(1, $wc - 1), 1, 34, 0, 6]; else $ws->set(1, $wc, $ctx['brand']['name'], $x->st->get(['size' => 12, 'bold' => true, 'color' => C_NAVY, 'fill' => C_LIGHT, 'h' => 'right'])); }
    else $ws->images[] = [__DIR__ . '/../../assets/img/logo_color.png', max(1, $wc - 1), 1, 18, 0, 14];
    if ($ctx['brand'] && !$ctx['brand']['logo']) { $ws->merges[0] = 'A1:' . col_letter($wc - 1) . '1'; }
    $ws->heights[1] = 36; $ws->heights[2] = 20; for ($c = 1; $c <= $wc; $c++) $ws->set(3, $c, null, $x->st->get(['fill' => $acc])); $ws->heights[3] = 2;
    $r = 5;
    $sec = function ($t, $size = 11) use ($x, $ws, &$r, $acc) { $ws->set($r, 1, '▌ ' . $t, $x->st->get(['size' => $size, 'bold' => true, 'color' => $size > 11 ? $acc : C_NAVY])); $ws->heights[$r] = $size > 11 ? 26 : 21; $r++; };
    foreach ($blocks as $b) {
        if ($b['t'] === 'break' || $b['t'] === 'cover') continue;
        if ($b['t'] === 'space') { $pt = max(4, round($b['cm'] * 28.35)); while ($pt > 0) { $ws->heights[$r] = min(400, $pt); $pt -= 400; $r++; } continue; } // 엑셀 행 높이 한도(409pt)를 넘으면 여러 행으로
        if ($b['t'] === 'heading') { $r++; $sec($b['text'], 13); continue; }
        if ($b['t'] === 'note') { $r--; $ws->merges[] = "A$r:" . col_letter($wc) . $r; $ws->set($r, 1, $b['text'], $x->st->get(['size' => 8, 'color' => C_GREY, 'wrap' => true, 'v' => 'top'])); $ws->heights[$r] = 26; $r += 2; continue; }
        if ($b['t'] === 'text') {
            if ($b['title']) $sec($b['title']);
            if (!empty($b['doc'])) { $r = x_diag($x, $ws, $r, $b['doc'], $wc); continue; } // 진단 의견은 문서 구조대로
            $ws->merges[] = "A$r:" . col_letter($wc) . $r; $st = $x->st->get(['size' => 10, 'wrap' => true, 'v' => 'top', 'fill' => C_PALE, 'border' => true]);
            for ($c = 1; $c <= $wc; $c++) $ws->set($r, $c, $c === 1 ? $b['text'] : null, $st);
            $lines = 0; foreach (explode("\n", $b['text']) as $ln) $lines += max(1, (int)ceil(text_pt($ln, 1) / ($wc * 6.2)));
            $ws->heights[$r] = min(409, 15 * $lines + 8); $r += 2; continue;
        }
        if ($b['title']) $sec($b['title']);
        $o = $b['o']; $n = count($b['rows'][0]); $cw = $o['col_w'] ?? array_fill(0, $n, 1);
        // 열 n 개를 격자 wc 칸에 비율대로 나눠 배정 (각 열 최소 1칸)
        $tot = array_sum($cw); $span = array_map(function ($v) use ($tot, $wc, $n) { return max(1, (int)round($v / $tot * $wc)); }, $cw);
        while (array_sum($span) > $wc) { $i = array_search(max($span), $span, true); if ($span[$i] <= 1) break; $span[$i]--; }
        while (array_sum($span) < $wc) { $i = array_search(max($cw), $cw, true); $span[$i]++; $cw[$i] = -1; if (max($cw) < 0) $cw = array_fill(0, $n, 1); }
        if (array_sum($span) > $wc) $span = array_fill(0, $n, 1);
        foreach ($b['rows'] as $i => $row) {
            $head = $o['header'] && $i === 0; $col = 1; $hmax = 1;
            foreach ($row as $j => $cell) {
                $v = fb_cell_v($cell); $sp = $span[$j] ?? 1; $al = is_array($cell) ? ($cell['align'] ?? null) : null;
                $stx = ['size' => 9.5, 'border' => true, 'wrap' => true, 'h' => $al === 'r' ? 'right' : ($head || (($o['align'][$j] ?? 'c') === 'c' && mb_strlen($v) < 25) ? 'center' : 'left')];
                if ($head) $stx += ['fill' => C_HEAD, 'bold' => true, 'color' => C_NAVY];
                elseif (in_array($j, $o['label_cols'], true)) $stx += ['fill' => C_LIGHT, 'bold' => true, 'color' => C_NAVY];
                if (!$head && in_array($j, $o['status'], true) && ($t = fb_tone($v))) { $stx['color'] = STATUS_COLOR[$t]; $stx['bold'] = true; }
                $sid = $x->st->get($stx);
                for ($k = 0; $k < $sp; $k++) $ws->set($r, $col + $k, $k ? null : $v, $sid);
                if ($i === 1 && $j === 1 && !empty($o['sign_img'])) { $ws->images[] = [$o['sign_img'], $col + max(0, $sp - 1), $r, 40, 0, 4]; $hmax = max($hmax, 3); }
                if ($sp > 1) $ws->merges[] = col_letter($col) . $r . ':' . col_letter($col + $sp - 1) . $r;
                $lines = 0; foreach (explode("\n", $v) as $ln) $lines += max(1, (int)ceil(text_pt($ln, 1) / max(4, $sp * 6.2)));
                $hmax = max($hmax, $lines); $col += $sp;
            }
            $ws->heights[$r] = min(409, max(20, 14 * $hmax + 6)); $r++;
        }
        $r++;
    }
    $ws->landscape = false;
    $x->save($path);
}

/* ---------- PDF (A4 세로, 쪽이 넘치면 이어서) ---------- */
class FormFlow extends PdfFlow {
    public $acc = C_BLUE; public $y0 = 0;
    function page($cover = false) { $this->page0($cover); $this->y0 = $this->y; }
    function page0($cover = false) {
        $b = $this->ctx['brand'] ?? null;
        if ($b && $b['logo'] && $cover) { $n = $this->ctx['company']['name']; $this->ctx['company']['name'] = ' '; parent::page($cover); $this->ctx['company']['name'] = $n; $this->pdf->imageFit($b['logo'], $this->m + $this->W - 130, 18, 130, 28, 'r'); return; }
        parent::page($cover);
    }
    function section($t) { $this->need(90); $p = $this->pdf; $p->rect($this->m, $this->y + 1, 2.5, 11, $this->acc); $p->text($this->m + 8, $this->y, $t, 10.5, true, C_NAVY); $this->y += 18; }
    function heading($t) { $this->need(110); $p = $this->pdf; $this->y += 4; $p->text($this->m, $this->y, $t, 13, true, $this->acc); $this->y += 19; $p->line($this->m, $this->y, $this->m + $this->W, $this->y, $this->acc, 0.8); $this->y += 10; }
}
function fb_build_pdf($spec, $ctx, $path) {
    $ctx = fb_ctx($spec, $ctx); $c2 = $ctx; $c2['report']['type_label'] = $spec['title']; $c2['report']['variant_label'] = ''; $c2['plan_title'] = $spec['title'];
    $F = new FormFlow($c2); $F->acc = fb_accent($spec);
    $blocks = fb_blocks($spec, $ctx); $cover = ($blocks[0]['t'] ?? '') === 'cover' ? array_shift($blocks) : null;
    if ($cover) { // 표지 한 쪽
        $b0 = $ctx['brand'] ?? null; pdf_cover($F, $cover + ['company' => $ctx['company']['name'] ?: 'DATANEX'], $F->acc, $b0 && $b0['logo'] ? $b0['logo'] : null);
        $F->page(false);
    } else {
        $F->page(true);
        if ($spec['subtitle']) { $F->pdf->text($F->m, $F->y - 8, $spec['subtitle'], 8.5, false, C_GREY_T); $F->gap(8); }
    }
    foreach ($blocks as $b) {
        if ($b['t'] === 'cover') continue;
        if ($b['t'] === 'break') { if ($F->y > $F->y0 + 12) $F->page(); continue; }
        if ($b['t'] === 'space') { $F->y = min($F->bottom, $F->y + $b['cm'] * 28.35); continue; }
        if ($b['t'] === 'heading') { $F->heading($b['text']); continue; }
        if ($b['t'] === 'note') { $F->y -= 6; $F->para($b['text'], 6.8, C_GREY_T); continue; }
        if (!empty($b['title'])) $F->section($b['title']);
        if ($b['t'] === 'text') { if (!empty($b['doc'])) pdf_diag($F, $b['doc'], $F->acc); else $F->para($b['text'], 9, C_INK, ['fill' => C_PALE, 'bar' => $F->acc]); continue; }
        $o = $b['o']; $st = $o['status'];
        $tint = function ($r, $c, $v) use ($st) { if (!in_array($c, $st, true)) return null; $t = fb_tone($v); return $t ? STATUS_TEXT_COLOR[$t] : null; };
        $rows = $b['rows']; $sgi = $o['sign_img'] ?? null; $lh = 8.5 * 1.45;
        if ($sgi) { $rows[1][1]["v"] .= "\n \n "; $F->need(5 * $lh + 30); } // 서명 칸은 3줄 높이로
        $F->table($rows, ['col_w' => $o['col_w'] ?? null, 'header' => $o['header'], 'size' => 8.5, 'label_cols' => $o['label_cols'], 'align' => $o['align'] ?? [], 'tint' => $tint]);
        if ($sgi) { $cw = $o['col_w']; $t = array_sum($cw); $w0 = $F->W * $cw[0] / $t; $w1 = $F->W * $cw[1] / $t; $h1 = 3 * $lh + 7; $F->pdf->imageFit($sgi, $F->m + $w0 + $w1 * 0.5, $F->y - 10 - $h1 + 3, $w1 * 0.5 - 6, $h1 - 6, 'r'); }
    }
    $F->footers(); file_put_contents($path, $F->pdf->output());
}
function fb_build_all($spec, $ctx, $dir, $stem) {
    $made = []; $warn = [];
    fb_build_pptx($spec, $ctx, "$dir/$stem.pptx"); $made[] = ['pptx', "$stem.pptx"];
    fb_build_xlsx($spec, $ctx, "$dir/$stem.xlsx"); $made[] = ['xlsx', "$stem.xlsx"];
    try { fb_build_pdf($spec, $ctx, "$dir/$stem.pdf"); $made[] = ['pdf', "$stem.pdf"]; }
    catch (Throwable $e) { error_log('MRS form PDF: ' . $e->getMessage()); @unlink("$dir/$stem.pdf"); $warn[] = '고객 양식 PDF 를 만들지 못했습니다. PPT·엑셀은 정상입니다.'; }
    return [$made, $warn];
}

/* 미리보기용 예시 보고서 (실제 고객 자료는 쓰지 않습니다) */
function fb_sample_ctx() {
    $vis = []; foreach (VISUAL_ITEMS as $i => [$k]) $vis[$k] = $i === 1 ? '비정상' : '정상';
    $mk = function ($seq, $model, $sn, $st, $find) use ($vis) {
        return ['id' => $seq, 'seq' => $seq, 'label' => "System $seq ($model)", 'name' => "NODE-0$seq", 'vendor' => 'NetApp', 'model' => $model, 'serial' => $sn, 'os_version' => 'ONTAP 9.13.1P8',
            'disk_info' => '24 x 1.8TB SAS', 'ha_type' => 'HA Pair', 'location' => '본사 전산실 A-03', 'visual' => $seq === 1 ? $vis : array_map(function () { return '정상'; }, $vis),
            'parsed' => ['aggregates' => [['node' => "NODE-0$seq", 'name' => 'aggr1_data', 'total_gb' => 40960, 'used_gb' => $seq === 1 ? 35000 : 18000, 'pct' => $seq === 1 ? 85 : 44, 'avail_gb' => $seq === 1 ? 5960 : 22960]],
                'volumes' => [['node' => 'svm1', 'name' => 'vol_data01', 'total_gb' => 10240, 'used_gb' => 8900, 'pct' => 87, 'inode_pct' => 12], ['node' => 'svm1', 'name' => 'vol_home', 'total_gb' => 4096, 'used_gb' => 1500, 'pct' => 37, 'inode_pct' => 5]],
                'disks' => ['failed' => [], 'spare' => 2], 'os_mode' => 'cdot', 'system' => ['os_version' => '9.13.1P8', 'hostname' => "NODE-0$seq"]],
            'analysis' => ['score' => $st === 'warning' ? 82 : 96, 'status' => $st, 'status_label' => STATUS_LONG[$st], 'findings' => $find]];
    };
    return ['sample' => true, 'customer' => ['name' => '예시 고객사', 'address' => '서울시 중구 예시로 1', 'site' => '본사 전산실', 'contact_name' => '홍길동', 'contact_position' => '과장', 'contact_phone' => '02-000-0000', 'contact_email' => 'it@example.com'],
        'report' => ['id' => 0, 'no' => 'MRS-예시-001', 'type' => 'regular', 'type_label' => '정기점검 보고서', 'subtype_label' => '', 'title' => '예시 고객사 정기점검 보고서', 'date' => today(), 'made' => today(), 'variant' => '', 'variant_label' => '',
            'overall_status' => 'warning', 'overall_label' => STATUS_LONG['warning'], 'service_codes' => ['PM'], 'sections' => [], 'service' => []],
        'company' => ['name' => conf('company_name') ?: 'DATANEX', 'address' => conf('company_address') ?: '', 'tel' => '02-000-0000', 'email' => 'engineer@example.com', 'sign' => (function_exists('me') && ($u = me())) ? user_sign_path(one("SELECT sign_file FROM mrs_user WHERE id=?", [$u['id']])) : null], // 미리보기는 지금 사용자의 서명
        'engineer' => ['name' => '김엔지', 'title' => '책임', 'phone' => '010-0000-0000', 'email' => 'engineer@example.com', 'sign' => (function_exists('me') && ($u = me())) ? user_sign_path(one("SELECT sign_file FROM mrs_user WHERE id=?", [$u['id']])) : null], // 미리보기는 지금 사용자의 서명
        'equipments' => [$mk(1, 'AFF A300', '7219XXXXXX01', 'warning', [['severity' => 'warning', 'category' => '하드웨어', 'title' => 'PSU 2 경고', 'detail' => '전원 공급 장치 2번 입력 전압 낮음', 'recommendation' => '전원 케이블·PDU 점검']]),
            $mk(2, 'AFF A300', '7219XXXXXX02', 'normal', [])],
        'diagnosis' => "1. 전체 시스템은 정상 운영 중입니다.\n2. System 1 의 PSU 2 경고는 전원 케이블 점검을 권장합니다.", 'final_comment' => '다음 정기점검 때 PSU 상태를 다시 확인하겠습니다.',
        'plan' => [], 'plan_title' => '', 'scope' => []];
}

/* 빈 양식 미리보기용: 원본 모양은 그대로, 값 칸은 모두 빈칸 (2026-12-11 "미리보기에는 원본 데이타가 없는 빈칸으로") */
function fb_blank_ctx() {
    $c = fb_sample_ctx(); $c['sample'] = true; $c['blank'] = true;
    $c['customer'] = array_map(function () { return ''; }, $c['customer']);
    foreach (['no', 'title', 'date', 'made', 'type_label', 'subtype_label'] as $k) $c['report'][$k] = '';
    $c['report']['overall_status'] = 'normal'; $c['report']['overall_label'] = '';
    $c['engineer'] = ['name' => '', 'title' => '', 'phone' => '', 'email' => '', 'sign' => null];
    $c['company']['sign'] = null;
    $c['equipments'] = [['id' => 1, 'seq' => 1, 'label' => '', 'name' => '', 'vendor' => '', 'model' => '', 'serial' => '', 'os_version' => '', 'disk_info' => '', 'ha_type' => '', 'location' => '', 'visual' => [],
        'parsed' => ['aggregates' => [], 'volumes' => [], 'disks' => [], 'os_mode' => '', 'system' => []], 'analysis' => ['score' => null, 'status' => 'normal', 'status_label' => '', 'findings' => []]]];
    $c['diagnosis'] = ''; $c['final_comment'] = '';
    return $c;
}

/* ---------- 받은 양식 파일 읽기 ---------- */
function fb_x($s) { return trim(html_entity_decode(strip_tags(str_replace(['<a:br/>', '<w:br/>', '<w:tab/>'], ["\n", "\n", ' '], $s)), ENT_QUOTES | ENT_XML1, 'UTF-8')); }
function fb_extract($path, $ext) {
    if (in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true)) return '';
    $z = new ZipArchive(); if ($z->open($path) !== true) throw new Exception('파일을 열 수 없습니다.');
    $out = [];
    if ($ext === 'pptx') {
        $names = []; for ($i = 0; $i < $z->numFiles; $i++) if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $z->getNameIndex($i), $m)) $names[(int)$m[1]] = $z->getNameIndex($i);
        ksort($names);
        foreach ($names as $no => $n) {
            $out[] = "[슬라이드 $no]"; $xml = $z->getFromName($n);
            preg_match_all('#<a:tbl>.*?</a:tbl>|<a:p>.*?</a:p>|<a:p\s[^>]*>.*?</a:p>#s', $xml, $mm);
            foreach ($mm[0] as $blk) {
                if (strpos($blk, '<a:tbl>') === 0) { $out[] = '<표>'; preg_match_all('#<a:tr\b.*?</a:tr>#s', $blk, $tr); foreach ($tr[0] as $row) { preg_match_all('#<a:tc\b.*?</a:tc>#s', $row, $tc); $out[] = '| ' . implode(' | ', array_map(function ($c) { return preg_replace('/\s*(\r\n|\r|\n)\s*/', ' / ', fb_x(preg_replace('#</a:p>#', "\n", $c))); }, $tc[0])) . ' |'; } $out[] = '</표>'; }
                elseif (($t = fb_x($blk)) !== '') $out[] = $t;
            }
        }
    } elseif ($ext === 'docx') {
        $xml = (string)$z->getFromName('word/document.xml');
        preg_match_all('#<w:tbl>.*?</w:tbl>|<w:p(?:\s[^>]*)?>.*?</w:p>#s', $xml, $mm);
        foreach ($mm[0] as $blk) {
            if (strpos($blk, '<w:tbl>') === 0) { $out[] = '<표>'; preg_match_all('#<w:tr(?:\s[^>]*)?>.*?</w:tr>#s', $blk, $tr); foreach ($tr[0] as $row) { preg_match_all('#<w:tc>.*?</w:tc>#s', $row, $tc); $out[] = '| ' . implode(' | ', array_map(function ($c) { preg_match_all('#<w:t(?:\s[^>]*)?>(.*?)</w:t>#s', $c, $t); return fb_x(implode('', $t[1])); }, $tc[0])) . ' |'; } $out[] = '</표>'; }
            else { preg_match_all('#<w:t(?:\s[^>]*)?>(.*?)</w:t>#s', $blk, $t); $s = fb_x(implode('', $t[1])); if ($s !== '') $out[] = $s; }
        }
    } elseif ($ext === 'xlsx') {
        $ss = []; if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false) { preg_match_all('#<si>(.*?)</si>#s', $x, $m); foreach ($m[1] as $si) { preg_match_all('#<t(?:\s[^>]*)?>(.*?)</t>#s', $si, $t); $ss[] = fb_x(implode('', $t[1])); } }
        $names = []; for ($i = 0; $i < $z->numFiles; $i++) if (preg_match('#^xl/worksheets/sheet(\d+)\.xml$#', $z->getNameIndex($i), $m)) $names[(int)$m[1]] = $z->getNameIndex($i);
        ksort($names); $wb = (string)$z->getFromName('xl/workbook.xml'); preg_match_all('#<sheet\b[^>]*name="([^"]*)"#', $wb, $sn);
        foreach (array_values($names) as $k => $n) {
            $xml = $z->getFromName($n); $out[] = '[시트 ' . html_entity_decode($sn[1][$k] ?? (string)($k + 1), ENT_QUOTES | ENT_XML1, 'UTF-8') . ']';
            preg_match_all('#<mergeCell ref="([A-Z]+\d+:[A-Z]+\d+)"#', $xml, $mg); if ($mg[1]) $out[] = '(병합 셀: ' . implode(', ', array_slice($mg[1], 0, 80)) . ')';
            preg_match_all('#<row\b[^>]*r="(\d+)"[^>]*>(.*?)</row>#s', $xml, $rows, PREG_SET_ORDER); $cnt = 0;
            foreach ($rows as $row) {
                preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $row[2], $cs, PREG_SET_ORDER); $cells = [];
                foreach ($cs as $c) {
                    if (!preg_match('#r="([A-Z]+)\d+"#', $c[1], $ref)) continue; $body = $c[2] ?? ''; $v = '';
                    if (preg_match('#t="s"#', $c[1]) && preg_match('#<v>(\d+)</v>#', $body, $vv)) $v = $ss[(int)$vv[1]] ?? '';
                    elseif (preg_match('#<is>(.*?)</is>#s', $body, $is)) $v = fb_x($is[1]);
                    elseif (preg_match('#<v>(.*?)</v>#s', $body, $vv)) $v = fb_x($vv[1]);
                    if ($v !== '') $cells[] = "[{$ref[1]}] " . preg_replace('/\s*(\r\n|\r|\n)\s*/', ' / ', $v);
                }
                if ($cells) { $out[] = "행{$row[1]}: " . implode('  ', $cells); if (++$cnt >= 300) break; }
            }
        }
    }
    $z->close();
    return mb_substr(implode("\n", $out), 0, 60000);
}

/* ---------- AI ---------- */
function fb_schema_help() {
    $ph = []; foreach (placeholder_help() as $k => $d) if (strpos($k, 'eq1_') !== 0 && strpos($k, 'eqN') === false) $ph[] = "{{{$k}}} $d";
    $ph[] = '{{eq1_model}} 처럼 eq번호_항목 (name, model, serial, os, disk, status, score, vi_<육안키>) 은 특정 장비 값';
    $eq = []; foreach (FB_EQ_KEYS as $k => $d) $eq[] = "{{eq.$k}} $d"; foreach (VISUAL_ITEMS as [$k, $l]) $eq[] = "{{eq.vi_$k}} 육안 점검 $l";
    return "출력은 JSON 하나만 (설명·코드블록 없이):\n"
        . '{"title":"양식 제목","subtitle":"부제(선택)","accent":"' . implode('|', array_keys(FB_ACCENT)) . '","sections":[ ... ]}' . "\n"
        . "섹션 종류:\n"
        . '- {"type":"heading","text":"1. 고객 정보"}  큰 제목' . "\n"
        . '- {"type":"kv","title":"표 제목(선택)","cols":1 또는 2,"rows":[["이름","값 또는 {{치환자}}"],...]}  이름-값 표. cols 2 는 한 줄에 두 쌍' . "\n"
        . '- {"type":"table","title":"..","columns":["머리줄",...],"rows":[["고정 내용",...]],"repeat":"equipment","row":["{{eq.seq}}","{{eq.model}}",...],"widths":[1,2,...]}  일반 표. 장비마다 한 줄이면 repeat+row, 고정된 줄은 rows' . "\n"
        . '- {"type":"visual","title":"육안 점검","items":["' . implode('","', array_column(VISUAL_ITEMS, 0)) . '" 중 필요한 것],"labels":{"psu":"양식에 적힌 이름"}}  장비별 정상/비정상 표' . "\n"
        . '- {"type":"findings","title":"..","columns":["장비","등급","구분","진단 내용","권고 조치"]}  MRS 진단 결과 표 (자동)' . "\n"
        . '- {"type":"health","title":"종합 판정","criteria":true}  종합 판정 + 장비×영역 신호등(정상·주의·위험·미확인) + 판정 기준표 (자동)' . "\n"
        . '- {"type":"aggr","title":"Aggregate 현황"}  장비마다 Aggregate 용량 표 (로그 값 자동)' . "\n"
        . '- {"type":"volumes","title":"주요 볼륨","limit":10}  장비마다 볼륨 사용률 표, 사용률 높은 순 limit 개 (로그 값 자동)' . "\n"
        . '- {"type":"steps","title":"상세 작업 절차"}  작업계획서의 단계별 절차 표 (보고서마다 엔지니어가 적은 절차 자동)' . "\n"
        . '- {"type":"disks","title":"디스크 구성"}  장비마다 디스크 구성(전체·OS·데이터·스페어·고장·파트넘버) 표 (로그 값 자동)' . "\n"
        . '- {"type":"text","title":"..","text":"{{diagnosis}} 같은 글"}  글 상자' . "\n"
        . '- {"type":"signature","title":"..","labels":{"company":"회사명","contact":"연락처","engineer":"점검자","customer":"고객 확인"},"engineer_sign":true}  서명 칸 (엔지니어·고객 이름 자동, engineer_sign 이 true 면 엔지니어 서명 그림. 이미 있는 값은 그대로 둡니다)' . "\n"
        . '- {"type":"spacer","size":1}  블록 사이 빈 여백 (cm, 0.2~30)' . "\n"
        . '- {"type":"page_break"}  다음 장에서 시작' . "\n"
        . '- {"type":"cover","title":"정기점검 보고서","lines":["{{inspection_date}}"]}  표지 한 장 (큰 제목, [고객명], 덧붙일 줄, 제출 회사가 자동). 원본에 표지가 있으면 맨 앞에 둡니다. 본문은 다음 장부터 시작' . "\n"
        . '- 점검 이력 표(과거 점검 날짜·작업자·내용이 쌓이는 표)는 {"type":"table","title":"점검 이력","history":true,"columns":[원본 열],"rows":[]} 로 두고, 원본처럼 전용 쪽이면 앞뒤에 page_break 로 한 쪽을 따로 줍니다. 과거 줄은 엔지니어가 넣거나 고치고, 이번 점검 줄은 자동으로 붙습니다.' . "\n"
        . '- {"type":"eq_start","title":"- 점검 내용 -"} … {"type":"eq_end"}  사이 섹션을 장비(컨트롤러)마다 새 장에 되풀이. 안에서는 {{eq.*}}·{{eq.in.*}} 를 kv·text·table 어디서나 쓰고, aggr·volumes·disks·visual·findings 는 그 장비만 나옵니다. 장비마다 같은 모양의 쪽이 반복되는 원본이면 반드시 이것으로 (장비 수만큼 섹션을 복사하지 않음)' . "\n"
        . '- aggr·volumes 에 "columns":[["원본 머리글","필드"],...],"unit":"gb" 를 주면 원본 열 순서로 그립니다. aggr 필드: ' . implode(', ', array_keys(FB_COLS['aggr'])) . ' / volumes 필드: ' . implode(', ', array_keys(FB_COLS['volumes'])) . ' (blank = 로그에 없는 칸, 빈칸으로 둠). unit gb = 숫자만(GB)' . "\n"
        . "작성 시 입력 칸 (로그로 알 수 없는 값):\n"
        . '- 설계 최상위에 "inputs":[{"key":"cpu","label":"CPU","scope":"eq","default":""},{"key":"next_plan","label":"다음 점검 계획","scope":"report","multi":true}] 를 두고, 섹션에서 보고서 전체 값은 {{in.키}}, 장비별 값은 {{eq.in.키}} 로 씁니다. key 는 영문 소문자·숫자·_ (30자). 엔지니어가 보고서를 만들 때 화면에서 채웁니다.' . "\n"
        . '- 행 수가 보고서마다 다른 표(점검 이력, LUN 목록, 네트워크 포트·IP, 스냅미러 관계, 작업 내역 등)는 columns 만 두고 rows 는 비운 table 로 둡니다. 엔지니어가 보고서마다 줄을 넣고, 같은 고객의 다음 보고서에는 지난 줄이 이어집니다. eq_start 안의 표는 장비마다 따로 넣습니다.' . "\n"
        . "MRS 가 로그에서 읽는 값 (이것만 로그 값으로 연결, 나머지는 작성 시 입력): 모델({{eq.model}}), 시리얼({{eq.serial}}), 호스트 이름({{eq.hostname}}), OS 버전({{eq.os}}), 디스크 구성({{eq.disk}}, disks 표), Aggregate 이름·전체·사용·가용·사용률(aggr), 볼륨 이름·전체·사용·가용·사용률·inode 사용률(volumes), HA·장애·포트 다운·이벤트 로그를 종합한 진단 결과(findings·health). CPU·메모리·NVRAM·라이선스·IP·LUN·스냅미러·스냅샷 용량·볼륨 용도·실사용량(dedupe 반영) 등은 로그에서 읽지 않습니다.\n"
        . "보고서 전체 치환자:\n" . implode("\n", $ph) . "\n장비별 치환자 (table 의 repeat:\"equipment\" row 안에서):\n" . implode("\n", $eq);
}
/* 양식 구성을 번호 붙은 목록으로 ("3번 표", "육안 점검 위에" 같은 말을 알아듣게) */
function fb_outline($spec) {
    $o = ["제목: {$spec['title']}" . ($spec['subtitle'] ? " / 부제: {$spec['subtitle']}" : '') . " / 강조색: {$spec['accent']}"]; $page = 1;
    foreach ($spec['sections'] as $i => $s) {
        $n = $i + 1; $t = $s['type'];
        if ($t === 'page_break') { $page++; $o[] = "$n. [다음 장으로] → 여기부터 {$page}장"; continue; }
        if ($t === 'spacer') { $o[] = "$n. [빈 여백] {$s['size']}cm"; continue; }
        if ($t === 'cover') { $page++; $o[] = "$n. [표지] 한 장 (제목: " . ($s['title'] ?: $spec['title']) . ", [고객명]" . (!empty($s['lines']) ? ', ' . implode(' / ', $s['lines']) : '') . ", 제출 회사) → 본문은 {$page}장부터"; continue; }
        if ($t === 'eq_start') { $o[] = "$n. [장비별 반복 시작] 장비마다 새 장" . (!empty($s['title']) ? ", 첫머리 제목: {$s['title']}" : ''); continue; }
        if ($t === 'eq_end') { $o[] = "$n. [장비별 반복 끝]"; continue; }
        $d = $t === 'heading' ? "[큰 제목] {$s['text']}" : '[' . (['kv' => '이름-값 표', 'table' => '표', 'visual' => '육안 점검', 'findings' => '진단 결과', 'text' => '글 상자', 'signature' => '확인·서명'][$t] ?? (FB_DATA_TYPES[$t] ?? $t) . ($t === 'steps' ? ' (보고서 값 자동)' : ' (로그 값 자동)')) . ']' . (!empty($s['title']) ? " {$s['title']}" : '');
        if ($t === 'kv') $d .= ' (' . implode(', ', array_column($s['rows'], 0)) . ')' . ($s['cols'] === 2 ? ' 한 줄 두 쌍' : '');
        if ($t === 'table') $d .= ' 열: ' . implode(' | ', $s['columns']) . (!empty($s['repeat']) ? ' / 장비마다 한 줄' : '') . (!empty($s['history']) ? ' / 점검 이력(이번 점검 줄 자동)' : '') . (count($s['rows']) ? ' / 고정 줄 ' . count($s['rows']) . '개' : '');
        if (!empty($s['columns']) && isset(FB_COLS[$t])) $d .= ' 열: ' . implode(' | ', array_map(function ($c) { return "$c[0]($c[1])"; }, $s['columns']));
        if ($t === 'visual') $d .= ' 항목 ' . count($s['items'] ?? VISUAL_ITEMS) . '개';
        if ($t === 'text') $d .= ' 내용: ' . mb_substr($s['text'] ?? '', 0, 40);
        $o[] = "$n. $d";
    }
    $o[] = "(총 {$page}장" . (array_filter($spec['sections'], function ($x) { return $x['type'] === 'eq_start'; }) ? ' + 장비 수만큼 반복 장' : '') . ')';
    if (!empty($spec['inputs'])) $o[] = '작성 시 입력 칸: ' . implode(', ', array_map(function ($i) { return "{$i['label']}(" . ($i['scope'] === 'eq' ? "{{eq.in.{$i['key']}}} 장비별" : "{{in.{$i['key']}}}") . ')'; }, $spec['inputs']));
    return implode("\n", $o);
}
/* AI 응답: {"changes":[...], "not_done":[...], "spec":{...}} (예전처럼 설계만 와도 받음) */
function fb_ai_json($text) {
    $a = strpos($text, '{'); $b = strrpos($text, '}'); if ($a === false || $b === false) throw new Exception('AI 응답에서 양식 설계를 찾지 못했습니다.');
    $j = json_decode(substr($text, $a, $b - $a + 1), true); if (!is_array($j)) throw new Exception('AI 응답 형식이 올바르지 않습니다.');
    $spec = isset($j['spec']) && is_array($j['spec']) ? $j['spec'] : $j; if (empty($spec['sections'])) throw new Exception('AI 응답에 양식 구성이 없습니다.');
    $list = function ($v) { return array_values(array_filter(array_map(function ($x) { return fb_str($x, 300); }, array_slice((array)$v, 0, 12)))); };
    return ['spec' => fb_clean($spec), 'changes' => $list($j['changes'] ?? []), 'not_done' => $list($j['not_done'] ?? [])];
}
function fb_ai_rules() {
    return "할 수 있는 것과 없는 것:\n- 할 수 있음: 섹션 추가·삭제·순서 바꾸기, 제목·항목 이름·열 바꾸기, 장 나누기(page_break), 블록 사이 빈 여백(spacer, cm), 강조색(" . implode('/', array_keys(FB_ACCENT)) . "), 표 열 너비 비율(widths), 이름-값 표 한 줄 두 쌍(cols:2), 치환자 연결.\n"
        . "- 할 수 없음(설계에 없는 기능): 셀 병합, 칸마다 다른 글꼴·글자 크기·색, 그림·로고 넣기, 가로/세로 방향 바꾸기, 쪽 여백. 이런 요청은 가장 가까운 방법으로 하고 not_done 에 무엇을 못 했는지와 대신 한 것을 적습니다.\n"
        . "- '3장으로'처럼 장 수를 말하면 page_break 로 나눕니다. 슬라이드 한 장에 넘치는 내용은 MRS 가 자동으로 다음 장에 이어 그리므로, 장 수는 page_break 개수 + 1 이 최소입니다.\n"
        . "- 'N번'은 아래 <현재 구성> 목록의 번호입니다.\n\n"
        . "출력은 JSON 하나만 (설명·코드블록 없이):\n"
        . '{"changes":["바꾼 것을 사용자가 알아볼 말로 한 줄씩"],"not_done":["못 한 것과 이유, 대신 한 것"],"spec":{양식 설계 전체}}' . "\n\n";
}
function fb_src_blocks($srcText, $srcPath) { // 처음 올린 원본 양식 (PDF·사진은 파일 그대로, 나머지는 읽은 글)
    $ext = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION));
    if ($srcPath && is_file($srcPath) && in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true) && filesize($srcPath) <= 15 * 1024 * 1024) {
        $data = base64_encode((string)file_get_contents($srcPath));
        return [[$ext === 'pdf' ? ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $data]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $ext === 'png' ? 'image/png' : 'image/jpeg', 'data' => $data]], ['type' => 'text', 'text' => '위는 고객이 처음 올린 원본 양식입니다.']], ''];
    }
    return [[], $srcText !== '' ? "<원본 양식 내용 (고객이 처음 올린 파일을 읽은 것. 표는 | 로 칸 구분, 엑셀은 [열] 위치)>\n" . mb_substr($srcText, 0, 40000) . "\n</원본 양식 내용>\n\n" : ''];
}
function fb_ai_from_source($text, $path, $ext, $hint) {
    $sys = "당신은 스토리지 유지보수 회사의 점검 보고서 양식 디자이너입니다. 고객이 쓰던 점검양식을 받아 MRS 양식 설계(JSON)로 똑같이 재현합니다.\n"
        . "규칙:\n1. 원본의 구조를 그대로 지킵니다: 장(페이지·시트·슬라이드) 나눔, 섹션 순서, 표의 행·열, 항목 이름, 번호 체계, 체크 항목을 빠뜨리거나 새로 지어내지 않습니다. 원본의 장이 바뀌는 곳에는 page_break 를 넣습니다.\n"
        . "2. 빈칸(고객이 채우던 자리)은 알맞은 {{치환자}}로 채웁니다. 맞는 치환자가 없으면 빈 문자열로 둡니다. 장비 목록 표는 repeat:\"equipment\" 로 바꿉니다.\n"
        . "3. 디자인만 다듬습니다: 오탈자·띄어쓰기·용어 통일, 이름-값 쌍은 kv 표로, 긴 글은 text 로. 글꼴·색·선은 MRS 가 정하므로 accent 색 하나만 고릅니다(원본 주조색과 가까운 것).\n"
        . "4. 육안 점검·하드웨어 상태 체크 항목은 visual 섹션(labels 에 원본 이름)으로, 장애·진단 내용 칸은 findings 또는 {{diagnosis}} 로 연결합니다.\n"
        . "5. 원본에 서명·확인란이 있으면 signature 로 둡니다.\n6. 엑셀의 병합 셀은 같은 내용의 한 칸으로 보고, 실제 데이터(예: 고객 장비 값)가 적혀 있으면 그 자리를 치환자로 바꿉니다.\n"
        . "7. 원본이 이미 작성된 보고서라면 그 안의 값(다른 고객 이름·주소·연락처, 시리얼, 용량 수치, 판정 문구, 진단 문장, 제출 회사 이름)을 절대 고정 문구로 옮기지 않습니다. 치환자({{customer_name}}, {{overall_status}}, {{diagnosis}}, {{company_name}} 등)나 로그 값 표(aggr·volumes·disks·findings·health)로 바꿉니다. Aggregate·볼륨·디스크 표는 rows 에 숫자를 넣지 말고 aggr/volumes/disks 섹션을 씁니다.\n"
        . "8. 원본에 종합 판정·점검 결과 요약 칸이 있으면 health 섹션으로 바꿔 판정 신호등과 판정 기준이 나오게 합니다. {{diagnosis}}(진단 의견)와 {{final_comment}}(엔지니어 최종 Comment)는 필수라 원본에 없어도 서명 앞에 넣습니다.\n\n"
        . fb_ai_rules() . fb_schema_help();
    $intro = "아래 고객 점검양식을 MRS 양식 설계로 재현하세요. changes 에는 원본과 달라진 점(다듬은 점)을, not_done 에는 그대로 옮기지 못한 부분을 적습니다." . ($hint ? "\n사용자 요청: $hint" : '');
    [$blocks, $stext] = fb_src_blocks($text, in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true) ? $path : '');
    $user = $blocks ? array_merge($blocks, [['type' => 'text', 'text' => $intro]]) : $intro . "\n\n" . $stext;
    [$out, $model] = claude_call($sys, $user, 16000, 'high');
    $r = fb_ai_json($out); return [$r['spec'], $model, $r];
}
/* 양식 분석·수정에 쓰는 모델: 설정 ai_form_model (비면 가장 깊게 읽는 Fable) */
function fb_ai_model() { return conf('ai_form_model') ?: 'claude-fable-5-2'; }
/* ── 깊은 분석 (양식 등록 창): ① 원본 구조 분석 → ② 설계 만들기 → ③ 원본과 대조해 보완. 단계마다 따로 요청(호스팅 시간 제한을 넘지 않게) ── */
const FB_SRC = ['log' => '로그 자동', 'report' => '보고서 값', 'input' => '작성 시 입력', 'rows' => '작성 시 줄 입력', 'visual' => '육안 점검', 'ai' => 'AI 진단·엔지니어 의견', 'fixed' => '고정 문구', 'sign' => '서명', 'company' => '제출 회사'];
function fb_ai_analyze($text, $path, $ext, $hint) {
    $sys = "당신은 스토리지(NetApp 등) 유지보수 회사의 문서 분석가입니다. 고객이 쓰던 점검 보고서·작업계획서 샘플을 한 쪽씩 깊게 읽고, 이 양식을 자동 보고서 시스템(MRS)으로 재현하기 위한 구조 분석서를 JSON 으로 씁니다.\n"
        . "분석할 것:\n1. 문서 종류(정기점검/특별점검/작업계획서 등), 이미 값이 채워진 보고서인지 빈 양식인지, 제출 회사(바닥글·표지 아래 회사)와 받는 고객.\n"
        . "2. 쪽마다 역할(표지, 점검 이력, 장비별 점검 내용, 부록 등)과 그 쪽의 섹션·표 순서. 쪽 번호는 원본 그대로.\n"
        . "3. 같은 모양이 장비(컨트롤러·노드)마다 반복되는지: 반복이면 몇 쪽부터 몇 쪽이 한 단위인지, 장비 몇 대인지, 장비마다 달라지는 칸이 무엇인지.\n"
        . "4. 모든 칸(이름-값 칸, 표의 열)을 하나씩: 원본 이름, 원본에 적힌 예시 값, 값의 출처(source)를 아래 중 하나로 분류하고 이유를 짧게.\n"
        . "   log = MRS 가 로그에서 읽는 값(아래 목록에 있는 것만) / report = 고객명·점검일·엔지니어 등 보고서 기본 값 / input = 로그로 알 수 없어 엔지니어가 작성 때 입력할 한 칸 / rows = 줄 수가 보고서마다 달라 작성 때 줄로 입력하는 표(점검 이력, LUN, IP, 스냅미러 등) / visual = 육안·상태 점검 결과(정상/비정상) / ai = 장애·진단 의견, 엔지니어 의견 / fixed = 매번 같은 고정 문구 / sign = 서명·확인란 / company = 제출 회사 정보.\n"
        . "   장비별로 다른 값이면 scope=eq, 보고서 전체에 하나면 scope=report. input 이면 영문 key(소문자_숫자) 를 제안.\n"
        . "5. 로그 값은 사실만: MRS 로그 목록에 없는 값을 log 로 분류하지 않습니다(예: CPU·메모리·NVRAM·라이선스·IP·LUN·스냅미러·스냅샷·볼륨 용도·실사용량은 input/rows). 원본 예시 값은 다른 고객 자료이므로 고정 문구로 옮기지 않습니다.\n"
        . "6. 서명·확인란의 위치와 칸 이름, 쪽 머리말·바닥글 문구, 안내 문구(※, ● 등 고정 문구).\n7. 재현할 때 주의할 점(병합 칸, 두 쌍씩 놓인 이름-값 표, 장비마다 디스크 구성이 여러 줄 등).\n\n"
        . "MRS 가 로그에서 읽는 값: 모델, 시리얼, 호스트 이름, OS 버전, 디스크 구성(전체·OS·데이터·스페어·파트넘버), Aggregate 이름·전체·사용·가용·사용률, 볼륨 이름·전체·사용·가용·사용률·inode 사용률, HA·장애·포트·이벤트 로그 기반 진단(findings/health).\n"
        . "MRS 보고서 기본 값: " . implode(', ', array_map(function ($k, $d) { return "$d"; }, array_keys(placeholder_help()), placeholder_help())) . "\n육안 점검 항목: " . implode(', ', array_column(VISUAL_ITEMS, 1)) . "\n\n"
        . "출력은 JSON 하나만 (설명·코드블록 없이):\n"
        . '{"doc_kind":"..","report_type":"regular|special|workplan|","filled_sample":true,"customer":"..","submitter":"..","summary":"이 양식을 한두 문장으로",'
        . '"pages":[{"no":1,"role":"표지","items":["제목 \'정기점검 보고서\'","고객명 [..]","제출 회사"]}],'
        . '"repeat":{"exists":true,"unit":"장비 1대","pages":"3~4쪽이 한 단위","count":4,"title":"- 점검 내용 -"},'
        . '"fields":[{"page":3,"section":"1. 장비 스펙","label":"CPU","example":"1.7 GHz","source":"input","scope":"eq","key":"cpu","why":"로그에서 읽지 않음"}],'
        . '"tables":[{"page":2,"title":"점검 이력","columns":["제품","일자","작업자","작업내용"],"source":"rows","scope":"report","why":".."}],'
        . '"signatures":[{"page":2,"labels":["확인자","작업자"]}],"fixed_text":["※ .."],"cautions":[".."]}';
    $intro = "아래 샘플을 쪽마다 빠짐없이 분석하세요. 표의 모든 열과 이름-값 칸을 fields/tables 에 넣습니다." . ($hint ? "\n사용자 요청: $hint" : '');
    [$blocks, $stext] = fb_src_blocks($text, in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true) ? $path : '');
    $user = $blocks ? array_merge($blocks, [['type' => 'text', 'text' => $intro]]) : $intro . "\n\n" . $stext;
    [$out, $model] = claude_call($sys, $user, 20000, 'xhigh', fb_ai_model(), 280);
    $a = strpos($out, '{'); $b = strrpos($out, '}'); $j = $a !== false ? json_decode(substr($out, $a, $b - $a + 1), true) : null;
    if (!is_array($j)) throw new Exception('AI 구조 분석 결과를 읽지 못했습니다.');
    return [fb_analysis_clean($j), $model];
}
function fb_analysis_clean($j) {
    $L = function ($v, $n, $f) { return array_values(array_filter(array_map($f, array_slice((array)$v, 0, $n)))); };
    $str = function ($v, $n = 300) { return fb_str($v, $n); };
    return ['doc_kind' => $str($j['doc_kind'] ?? '', 80), 'report_type' => isset(REPORT_TYPES[$j['report_type'] ?? '']) ? $j['report_type'] : '', 'filled_sample' => !empty($j['filled_sample']),
        'customer' => $str($j['customer'] ?? '', 100), 'submitter' => $str($j['submitter'] ?? '', 100), 'summary' => $str($j['summary'] ?? '', 500),
        'pages' => $L($j['pages'] ?? [], 60, function ($p) use ($str) { $p = (array)$p; return ['no' => (int)($p['no'] ?? 0), 'role' => $str($p['role'] ?? '', 60), 'items' => array_values(array_filter(array_map(function ($x) use ($str) { return $str($x, 160); }, array_slice((array)($p['items'] ?? []), 0, 30))))]; }),
        'repeat' => (function ($r) use ($str) { $r = (array)$r; return ['exists' => !empty($r['exists']), 'unit' => $str($r['unit'] ?? '', 80), 'pages' => $str($r['pages'] ?? '', 80), 'count' => (int)($r['count'] ?? 0), 'title' => $str($r['title'] ?? '', 80)]; })($j['repeat'] ?? []),
        'fields' => $L($j['fields'] ?? [], 200, function ($f) use ($str) { $f = (array)$f; $src = isset(FB_SRC[$f['source'] ?? '']) ? $f['source'] : 'input'; $lb = $str($f['label'] ?? '', 80); if ($lb === '') return null;
            return ['page' => (int)($f['page'] ?? 0), 'section' => $str($f['section'] ?? '', 80), 'label' => $lb, 'example' => $str($f['example'] ?? '', 120), 'source' => $src, 'scope' => ($f['scope'] ?? '') === 'eq' ? 'eq' : 'report', 'key' => preg_match('/^[a-z][a-z0-9_]{0,29}$/', (string)($f['key'] ?? '')) ? $f['key'] : '', 'why' => $str($f['why'] ?? '', 160)]; }),
        'tables' => $L($j['tables'] ?? [], 60, function ($t) use ($str) { $t = (array)$t; $src = isset(FB_SRC[$t['source'] ?? '']) ? $t['source'] : 'rows';
            return ['page' => (int)($t['page'] ?? 0), 'title' => $str($t['title'] ?? '', 80), 'columns' => array_values(array_map(function ($c) use ($str) { return $str($c, 40); }, array_slice((array)($t['columns'] ?? []), 0, 10))), 'source' => $src, 'scope' => ($t['scope'] ?? '') === 'eq' ? 'eq' : 'report', 'why' => $str($t['why'] ?? '', 160)]; }),
        'signatures' => $L($j['signatures'] ?? [], 10, function ($x) use ($str) { $x = (array)$x; return ['page' => (int)($x['page'] ?? 0), 'labels' => array_values(array_map(function ($c) use ($str) { return $str($c, 30); }, array_slice((array)($x['labels'] ?? []), 0, 6)))]; }),
        'fixed_text' => $L($j['fixed_text'] ?? [], 20, function ($x) use ($str) { return $str($x, 300); }), 'cautions' => $L($j['cautions'] ?? [], 20, function ($x) use ($str) { return $str($x, 300); })];
}
function fb_ai_build($an, $text, $path, $ext, $hint) {
    $sys = "당신은 스토리지 유지보수 회사의 점검 보고서 양식 디자이너입니다. 원본 샘플과 그 구조 분석서를 받아 MRS 양식 설계(JSON)로 원본과 똑같이 재현합니다.\n"
        . "규칙:\n1. 분석서의 쪽·섹션·표·열·칸 이름·번호 체계·순서를 모두 옮깁니다. 빠뜨리거나 지어내지 않습니다. 원본의 쪽이 바뀌는 곳에 page_break.\n"
        . "2. 장비마다 반복되는 쪽은 eq_start … eq_end 하나로 (repeat.title 이 있으면 eq_start 의 title). 장비 수만큼 복사하지 않습니다.\n"
        . "3. 분석서의 source 대로 연결: log → 해당 치환자나 aggr/volumes/disks/findings/health (aggr·volumes 는 columns 로 원본 열 순서, 로그에 없는 열은 blank) / report → {{치환자}} / input → inputs 에 정의하고 {{in.key}}·{{eq.in.key}} / rows → rows 를 비운 table (원본 열 그대로) / visual → {{eq.vi_키}} 또는 visual 섹션 (원본 이름을 살려 가장 가까운 육안 항목에 연결, 맞는 항목이 없으면 input) / ai → {{diagnosis}} 또는 장비별 의견 input / sign → signature (labels 에 원본 칸 이름, engineer 칸은 작업자·점검자) / company → 설계 최상위 company {mode:'other', name} (제출 회사가 DATANEX 가 아니면).\n"
        . "4. 원본 예시 값(다른 고객 이름·수치·IP·시리얼·날짜·사람 이름)은 절대 고정 문구로 넣지 않습니다. 고객명은 {{customer_name}}.\n"
        . "5. 원본 이름-값 표가 한 줄에 두 쌍이면 kv cols:2. 디자인만 다듬고(오탈자·용어 통일) 구조는 그대로. accent 는 원본 주조색과 가까운 것.\n"
        . "6. {{diagnosis}}(진단 의견)와 {{final_comment}}(엔지니어 최종 Comment)는 필수라 원본에 없어도 마지막 서명 앞에 넣습니다.\n"
        . "7. 원본에 표지가 있으면 맨 앞에 cover (원본 표지의 제목 그대로). 점검 이력 표는 history:true 로 두고 원본처럼 전용 쪽을 줍니다(같은 쪽에 서명란이 있으면 함께).\n\n"
        . fb_ai_rules() . fb_schema_help();
    $intro = "<구조 분석서>\n" . je($an) . "\n</구조 분석서>\n\n위 분석서와 원본으로 MRS 양식 설계를 만드세요. changes 에는 원본과 달라진 점, not_done 에는 그대로 옮기지 못한 부분." . ($hint ? "\n사용자 요청: $hint" : '');
    [$blocks, $stext] = fb_src_blocks($text, in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true) ? $path : '');
    $user = $blocks ? array_merge($blocks, [['type' => 'text', 'text' => $intro]]) : $stext . $intro;
    [$out, $model] = claude_call($sys, $user, 24000, 'high', fb_ai_model(), 280);
    return [fb_ai_json($out), $model];
}
function fb_ai_verify($an, $spec, $text, $path, $ext) {
    $sys = "당신은 꼼꼼한 검수자입니다. 원본 샘플, 구조 분석서, MRS 양식 설계를 쪽마다 대조해 빠진 칸·표·열, 잘못된 연결(로그에 없는 값을 로그로 연결, 고정 문구로 남은 다른 고객의 값, 장비별 값이 보고서 전체 값으로 된 것), 순서·이름 차이를 찾아 고친 전체 설계를 돌려줍니다.\n"
        . "고칠 게 없으면 설계를 그대로 돌려주고 changes 는 빈 배열. changes 에는 고친 것을 '3쪽 장비 스펙: License 칸 추가' 처럼, not_done 에는 MRS 로 재현할 수 없어 남은 차이를 적습니다.\n\n" . fb_ai_rules() . fb_schema_help();
    $intro = "<구조 분석서>\n" . je($an) . "\n</구조 분석서>\n\n<현재 구성>\n" . fb_outline($spec) . "\n</현재 구성>\n\n<현재 설계>\n" . je($spec) . "\n</현재 설계>\n\n원본과 쪽마다 대조해 검수하고 고친 설계를 주세요.";
    [$blocks, $stext] = fb_src_blocks($text, in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true) ? $path : '');
    $user = $blocks ? array_merge($blocks, [['type' => 'text', 'text' => $intro]]) : $stext . $intro;
    [$out, $model] = claude_call($sys, $user, 24000, 'high', fb_ai_model(), 280);
    return [fb_ai_json($out), $model];
}
/* 분석서의 입력 칸을 설계 inputs 로 보충 (AI 가 섹션에 {{in.x}} 만 쓰고 정의를 빠뜨린 경우 이름을 분석서에서) */
function fb_inputs_from_analysis($spec, $an) {
    $have = array_column($spec['inputs'] ?? [], 'key'); $lab = [];
    foreach ($an['fields'] ?? [] as $f) if ($f['key'] !== '') $lab[$f['key']] = $f;
    foreach (fb_inputs($spec) as $d) if (!in_array($d['key'], $have, true)) { $f = $lab[$d['key']] ?? null; $spec['inputs'][] = ['key' => $d['key'], 'label' => $f ? $f['label'] : $d['label'], 'scope' => $d['scope']]; }
    return fb_clean($spec);
}

/* 대화형 수정: 원본 양식 + 현재 구성(번호) + 현재 설계 + 이전 지시들 + 이번 지시 */
function fb_ai_edit($spec, $instruction, $srcText = '', $srcPath = '', $chat = []) {
    $sys = "당신은 점검 보고서 양식 디자이너입니다. 사용자와 대화하며 MRS 양식 설계(JSON)를 고칩니다.\n"
        . "- 이번 지시를 정확히 반영한 전체 설계를 돌려줍니다. 지시하지 않은 섹션·문구는 그대로 둡니다.\n"
        . "- 이전 대화가 함께 오면 그 흐름을 이어서 이해합니다 ('아까 그거', '다시 원래대로' 등).\n"
        . "- 사용자가 '원본/첨부한 파일처럼'이라고 하면 원본 양식의 장 나눔·표·항목·순서를 따릅니다.\n"
        . "- 지시가 모호하면 가장 그럴듯하게 해석해 실행하고, 어떻게 해석했는지 changes 에 적습니다.\n\n" . fb_ai_rules() . fb_schema_help();
    [$blocks, $stext] = fb_src_blocks($srcText, $srcPath);
    $hist = '';
    foreach (array_slice($chat, -6) as $c) $hist .= "사용자: {$c['cmd']}\nAI 가 한 것: " . implode(' / ', $c['changes'] ?? []) . (!empty($c['not_done']) ? "\nAI 가 못 한 것: " . implode(' / ', $c['not_done']) : '') . "\n\n";
    $txt = $stext . "<현재 구성>\n" . fb_outline($spec) . "\n</현재 구성>\n\n<현재 설계>\n" . je($spec) . "\n</현재 설계>\n\n"
        . ($hist ? "<이전 대화>\n$hist</이전 대화>\n\n" : '') . "<이번 지시>\n" . mb_substr($instruction, 0, 2000) . "\n</이번 지시>";
    $user = $blocks ? array_merge($blocks, [['type' => 'text', 'text' => $txt]]) : $txt;
    [$out, $model] = claude_call($sys, $user, 24000, 'high', fb_ai_model(), 280);
    return [fb_ai_json($out), $model];
}

/* API 키가 없을 때: 표·글 줄을 규칙으로 읽어 대강의 설계를 만듭니다 (화면에서 바로 고칠 수 있음) */
const FB_LABEL_MAP = [
    '/(서비스|지원|제출|점검)\s*(지원\s*)?(회사|업체)|^회사\s*명$/u' => '{{company_name}}',
    '/고객\s*(사|명)|업체\s*명|^customer(\s*name)?$/iu' => '{{customer_name}}', '/점검\s*(일|일자|날짜)|작업\s*일|방문\s*일|^date$/iu' => '{{inspection_date}}',
    '/(보고서|문서)\s*번호|report\s*no/iu' => '{{report_no}}', '/주소|설치\s*(장소|위치)|위치|^location$|^site$/iu' => '{{customer_site}}', '/고객\s*담당|담당자|^contact$/iu' => '{{contact_name}}', '/연락처|전화|phone|tel/iu' => '{{contact_phone}}',
    '/종합\s*(의견|판정)|진단\s*의견|엔지니어\s*의견|engineer.?s\s*opinion|점검\s*결과/iu' => '{{diagnosis}}', '/특이\s*사항|비고|comment|의견/iu' => '{{final_comment}}',
    '/점검자|엔지니어|작업자|engineer/iu' => '{{engineer_name}}', '/모델|model/iu' => '{{eq1_model}}', '/시리얼|s\/n|serial/iu' => '{{eq1_serial}}', '/\bos\b|버전|version|ontap|^ver/iu' => '{{eq1_os}}',
    '/디스크|disk/iu' => '{{eq1_disk}}', '/장비\s*명|호스트|hostname|^host$/iu' => '{{eq1_name}}', '/상태|판정/u' => '{{overall_status}}',
];
const FB_VIS_MAP = ['/전원|power|psu/iu' => 'psu', '/fan|팬|냉각/iu' => 'fan', '/디스크|hdd|disk/iu' => 'hdd', '/컨트롤러|controller/iu' => 'controller', '/배터리|battery|bbu/iu' => 'battery',
    '/sfp/iu' => 'sfp', '/로그|log/iu' => 'syslog', '/볼륨|volume/iu' => 'volume', '/케이블|cable|포트|port/iu' => 'cable', '/캐시|cache|메모리/iu' => 'cache'];
function fb_guess_ph($label) { foreach (FB_LABEL_MAP as $re => $ph) if (preg_match($re, $label)) return $ph; return ''; }
const FB_EQ_COL = ['/^(no\.?|번호|순번|#)$/iu' => '{{eq.seq}}', '/모델|model/iu' => '{{eq.model}}', '/시리얼|s\/n|serial/iu' => '{{eq.serial}}', '/os|버전|version/iu' => '{{eq.os}}',
    '/상태|판정|status/iu' => '{{eq.status}}', '/위치|location/iu' => '{{eq.location}}', '/디스크|disk/iu' => '{{eq.disk}}', '/장비|호스트|host|시스템|system|이름|name/iu' => '{{eq.name}}', '/점수|score/iu' => '{{eq.score}}'];
function fb_guess($text, $title = '') {
    $sec = []; $grp = []; $prevRow = null; $skipLong = false; $sub = '';
    $inSteps = false;
    $emit = function ($rows) use (&$sec, &$title, &$skipLong, &$emit, &$inSteps) {
        if (count($rows) > 1) $skipLong = false;
        if ($inSteps) { // 작업 절차표 뒤에 이어지는 예시 단계 줄(번호·소요 시간)은 버림 — 절차는 보고서마다 MRS 가 채움
            $tx = implode(' ', array_map(function ($r) { return implode(' ', $r); }, $rows));
            if (preg_match('/(^|\s)\d+(\.\d+)*\.?\s|\d+\s*분/u', $tx) && !preg_match('/롤백|rollback|서명|확인자|비상\s*연락|연락처/iu', $tx)) return;
            $inSteps = false;
        }
        $rows = array_values(array_filter($rows, function ($r) { return implode('', $r) !== '' || count($r) > 1; }));
        if (!$rows) return;
        $cnt = function ($r) { return count(array_filter($r, function ($c) { return $c !== ''; })); };
        if (count($rows) > 1 && $cnt($rows[0]) === 1 && $cnt($rows[1]) >= 2) { $emit([$rows[0]]); $emit(array_slice($rows, 1)); return; } // 표 위 한 칸 줄은 제목
        $allTxt = implode(' ', array_map(function ($r) { return implode(' ', $r); }, $rows));
        $last = end($rows); if (count($rows) > 3 && preg_match('/고객\s*확인|확인자|서명/u', implode(' ', $last))) { $emit(array_slice($rows, 0, -1)); $emit([$last]); return; } // 큰 표 끝의 서명 줄은 따로
        if (count($rows) <= 3 && preg_match('/고객\s*확인|확인자|서명|sign/iu', $allTxt)) { // 서명·확인란 (회사명·연락처 줄 포함): 값은 MRS 가 채움
            $lb = []; foreach (array_merge(...$rows) as $c) { if ($c === '') continue; if (preg_match('/고객|확인/u', $c)) $lb['customer'] = mb_substr($c, 0, 30); elseif (preg_match('/점검자|엔지니어|작성자/u', $c)) $lb['engineer'] = mb_substr($c, 0, 30); }
            $sec[] = ['type' => 'signature', 'title' => '확인'] + ($lb ? ['labels' => $lb] : []); return;
        }
        $n = max(array_map('count', $rows)); if ($n > 1 && $n % 2 && $n < 4) $n++; foreach ($rows as &$r) $r = array_pad($r, $n, ''); unset($r);
        $filled = array_values(array_filter($rows[0], function ($c) { return $c !== ''; }));
        if (count($rows) === 1 && count($filled) === 1) { // 칸 하나짜리 줄 = 제목
            $t = $filled[0]; if ($title === '') { $title = $t; return; }
            $ph = fb_guess_ph($t); if (in_array($ph, ['{{diagnosis}}', '{{final_comment}}'], true)) { $sec[] = ['type' => 'text', 'title' => $t, 'text' => $ph]; $skipLong = true; return; }
            $sec[] = ['type' => 'heading', 'text' => $t]; return;
        }
        $all = implode(' ', array_map(function ($r) { return implode(' ', $r); }, $rows));
        if (preg_match('/고객\s*확인|확인자|서명|sign/iu', $all) && count($rows) <= 2) { // 서명·확인란
            $lb = []; $flat = array_values(array_filter(array_merge(...$rows), function ($c) { return $c !== ''; }));
            foreach ($flat as $c) { if (preg_match('/고객|확인/u', $c)) $lb['customer'] = $c; elseif (preg_match('/점검자|엔지니어|작성자|담당/u', $c)) $lb['engineer'] = $c; }
            $sec[] = ['type' => 'signature', 'title' => '확인'] + ($lb ? ['labels' => $lb] : []); return;
        }
        $vis = 0; foreach ($rows as $r) foreach (FB_VIS_MAP as $re => $k) if (preg_match($re, $r[0])) { $vis++; break; }
        if ($vis >= 3 && $vis >= (count($rows) - 1) / 2) { // 하드웨어 점검 항목 → 육안 점검
            $it = []; $lb = []; foreach ($rows as $r) foreach (FB_VIS_MAP as $re => $k) if (preg_match($re, $r[0]) && !in_array($k, $it, true)) { $it[] = $k; $lb[$k] = $r[0]; break; }
            $sec[] = ['type' => 'visual', 'title' => '육안 점검', 'items' => $it, 'labels' => $lb]; return;
        }
        // 이름 | 빈칸 (| 이름 | 빈칸) 줄이 많으면 이름-값 표
        // 원본이 다른 고객 값으로 채워진 보고서여도, 이름 칸이 알려진 항목이면 값은 치환자로 바꿉니다 (예시 값을 고정 문구로 남기지 않음)
        $pairs = 0; foreach ($rows as $r) for ($i = 0; $i + 1 < $n; $i += 2) if ($r[$i] !== '' && ($r[$i + 1] === '' || fb_guess_ph($r[$i]) !== '')) $pairs++;
        if ($n <= 4 && $n % 2 === 0 && $pairs >= count($rows) * ($n / 2) / 2) {
            $kv = []; foreach ($rows as $r) for ($i = 0; $i + 1 < $n; $i += 2) if ($r[$i] !== '') $kv[] = [$r[$i], fb_guess_ph($r[$i]) ?: $r[$i + 1]];
            if ($kv && $kv[0][1] !== '' && strpos($kv[0][1], '{{') === false && count($kv) > 1) array_shift($kv); // '구분 | 내용' 같은 머리줄은 뺌
            $sec[] = ['type' => 'kv', 'cols' => $n === 4 ? 2 : 1, 'rows' => $kv]; return;
        }
        $hj = implode(' ', $rows[0]);
        $ttl = function () use (&$sec) { $l = end($sec); if ($l && $l['type'] === 'heading') { array_pop($sec); return $l['text']; } return ''; }; // 바로 위 제목은 표 제목으로 (같은 제목 두 번 방지)
        if (preg_match('/aggr/iu', $hj) && preg_match('/used|사용|total|용량/iu', $hj)) { $sec[] = ['type' => 'aggr', 'title' => $ttl()]; return; } // 로그 값으로 채우는 표 (원본의 예시 수치는 버림)
        if (preg_match('/volume|볼륨/iu', $hj) && preg_match('/used|사용|total|용량/iu', $hj)) { $sec[] = ['type' => 'volumes', 'title' => $ttl(), 'limit' => max(5, min(30, count($rows) - 1))]; return; }
        if (preg_match('/activity|작업\s*(내용|항목|절차)|절차/iu', $hj) && preg_match('/time|소요|시간|분/iu', $hj)) { $sec[] = ['type' => 'steps', 'title' => $ttl()]; $inSteps = true; return; } // 작업 절차표: 원본의 예시 단계 대신 이 보고서의 절차
        if (preg_match('/spare|스페어/iu', $hj) && preg_match('/disk|디스크/iu', $hj)) { $sec[] = ['type' => 'disks', 'title' => $ttl()]; return; }
        $head = array_shift($rows); $body = array_values(array_filter($rows, function ($r) { return trim(implode('', array_slice($r, 1))) !== '' || !preg_match('/^\d*$/', $r[0]); }));
        $row = []; $hit = 0; foreach ($head as $h) { $v = ''; foreach (FB_EQ_COL as $re => $ph) if ($h !== '' && preg_match($re, $h)) { $v = $ph; $hit++; break; } $row[] = $v; }
        if ($hit >= 2) { $sec[] = ['type' => 'table', 'columns' => $head, 'repeat' => 'equipment', 'row' => $row, 'rows' => []]; return; } // 장비 목록 표 → 장비마다 한 줄 (원본에 적힌 예시 장비 줄은 버림)
        $sec[] = ['type' => 'table', 'columns' => $head, 'rows' => $body];
    };
    $flush = function () use (&$grp, $emit) { if ($grp) $emit($grp); $grp = []; };
    foreach (preg_split("/\r\n|\n|\r/", $text) as $ln) {
        $ln = trim($ln);
        if ($ln === '' || preg_match('/^\[(슬라이드|시트) /u', $ln) || $ln === '<표>' || preg_match('/^\(병합 셀/u', $ln)) { if ($ln !== '<표>') { $flush(); $prevRow = null; } continue; }
        if ($ln === '</표>') { $flush(); continue; }
        if (preg_match('/^\|(.*)\|$/u', $ln, $m)) { $grp[] = array_map('trim', explode('|', $m[1])); continue; }
        if (preg_match('/^행(\d+): (.*)$/u', $ln, $m)) { // 엑셀: 빈 행이 끼면 다른 표, 칸 위치(A, B, ...)를 지켜 빈칸도 살림
            if ($prevRow !== null && (int)$m[1] !== $prevRow + 1) $flush(); $prevRow = (int)$m[1];
            preg_match_all('/\[([A-Z]+)\] ((?:(?!\s{2}\[[A-Z]+\] ).)*)/u', $m[2], $cc, PREG_SET_ORDER); $r = [];
            foreach ($cc as $c) { $col = 0; foreach (str_split($c[1]) as $ch) $col = $col * 26 + ord($ch) - 64; while (count($r) < $col - 1) $r[] = ''; $r[] = trim($c[2]); }
            $grp[] = $r; continue;
        }
        $flush();
        if ($title === '') { $title = $ln; continue; }
        if ($sub === '' && !$sec && preg_match('/^[A-Za-z][A-Za-z \-&]{3,60}$/', $ln)) { $sub = $ln; continue; } // 제목 아래 영문 한 줄 = 부제
        if (preg_match('/^\(주\)|^㈜|주식회사|co\.,?\s*ltd/iu', $ln)) continue; // 다른 회사 이름 (제출 회사는 MRS 설정·양식의 회사 정보로)
        if (preg_match('/종합\s*판정\s*[:：]/u', $ln)) { $sec[] = ['type' => 'kv', 'cols' => 1, 'rows' => [['종합 판정', '{{overall_status}}']]]; continue; } // 예시 판정 문구 대신 이 보고서의 판정
        if ($skipLong && (mb_strlen($ln) > 40 || preg_match('/^[-•·*▶■□●○\d]/u', $ln))) continue; // 진단 의견 칸 뒤 예시 문장·목록은 버림 ({{diagnosis}} 가 채움)
        if (mb_strlen($ln) > 40) { $sec[] = ['type' => 'text', 'text' => $ln]; continue; }
        $skipLong = false; $ph = fb_guess_ph($ln);
        if ($ph === '{{company_name}}') { $sec[] = ['type' => 'kv', 'cols' => 1, 'rows' => [[$ln, '{{company_name}}']]]; continue; }
        if (in_array($ph, ['{{diagnosis}}', '{{final_comment}}'], true)) { $sec[] = ['type' => 'heading', 'text' => $ln]; $sec[] = ['type' => 'text', 'text' => $ph]; $skipLong = true; continue; } // '종합 의견' 제목 + 글 상자 (뒤따르는 안내 문장은 뺌)
        $sec[] = ['type' => 'heading', 'text' => $ln];
    }
    $flush();
    if (!$sec || (count($sec) < 2 && !isset(FB_DATA_TYPES[$sec[0]['type']]))) return fb_default_spec($title ?: '점검 보고서');
    $ty = array_column($sec, 'type'); $js0 = json_encode($sec, JSON_UNESCAPED_UNICODE);
    if (($k = array_search('steps', $ty, true)) !== false) { // 작업계획서 양식: 개요·롤백이 원본 예시 글 속에만 있었으면 이 보고서 값으로
        if (strpos($js0, '{{plan_purpose}}') === false) array_splice($sec, $k, 0, [['type' => 'kv', 'title' => '작업 개요', 'cols' => 1, 'rows' => [['고객사', '{{customer_name}}'], ['작업 일정', '{{plan_schedule}}'], ['대상 장비', '{{equipment_list}}'], ['작업 목적', '{{plan_purpose}}']]]]);
        if (strpos($js0, '{{plan_rollback}}') === false) { $k = array_search('steps', array_column($sec, 'type'), true); array_splice($sec, $k + 1, 0, [['type' => 'text', 'title' => '롤백 계획', 'text' => '{{plan_rollback}}']]); }
    }
    if (!in_array('signature', array_column($sec, 'type'), true)) $sec[] = ['type' => 'signature', 'title' => '확인'];
    // 진단 의견(AI 조언 검토본)과 엔지니어 최종 Comment 는 모든 보고서의 필수 항목이라 원본에 칸이 없으면 서명 앞에 넣습니다
    $js = json_encode($sec, JSON_UNESCAPED_UNICODE); $si = array_search('signature', array_column($sec, 'type'), true); $add = [];
    if (strpos($js, '{{diagnosis}}') === false) $add[] = ['type' => 'text', 'title' => '장애 및 진단 의견', 'text' => '{{diagnosis}}'];
    if (strpos($js, '{{final_comment}}') === false) $add[] = ['type' => 'text', 'title' => '엔지니어 최종 Comment', 'text' => '{{final_comment}}'];
    if ($add) array_splice($sec, $si, 0, $add);
    return fb_clean(['title' => mb_substr($title ?: '점검 보고서', 0, 60), 'subtitle' => $sub, 'accent' => 'blue', 'sections' => $sec]);
}

/* ---------- 고객별 선택 ---------- */
/* 고객·보고서 종류에 지금 걸려 있는 양식 (없으면 null). 종류를 비워 둔 선택은 모든 종류에 적용 */
function fb_current($cid, $type) {
    $r = one("SELECT * FROM mrs_customer_form WHERE customer_id=? AND (report_type=? OR report_type='') ORDER BY id DESC LIMIT 1", [(int)$cid, (string)$type]);
    if (!$r || !$r['form_id']) return null;
    return one("SELECT * FROM mrs_form WHERE id=? AND status<>'deleted'", [$r['form_id']]) ? $r : null;
}
