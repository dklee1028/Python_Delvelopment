<?php
/* Claude 기반 장애·진단 조언 생성.
   엔지니어는 이 결과를 그대로 쓰지 않고 반드시 검토·수정한 뒤 '진단 의견'으로 확정합니다.
   API 키가 없거나 호출이 실패하면 규칙 기반 초안을 돌려주며, 그 사실을 표시합니다.
   웹호스팅에서는 composer(공식 PHP SDK)를 쓸 수 없어 Messages API 를 cURL 로 직접 호출합니다. */

const AI_SYSTEM_PROMPT = "당신은 엔터프라이즈 스토리지(NetApp ONTAP 중심) 전문 컨설턴트입니다.
엔지니어가 수집한 로그 분석 결과를 바탕으로 고객 제출용 보고서에 들어갈 '장애 및 진단 의견' 초안을 작성합니다.

작성 원칙:
- 한국어, 간결한 보고서 문체(~입니다/~권장합니다). 과장하지 말고 근거(수치, 이벤트명)를 함께 적습니다.
- 데이터에 없는 사실은 만들지 않습니다. 확인이 필요한 부분은 \"현장 확인 필요\"로 표시합니다.
- os_version 은 로그의 sysconfig -a / version 출력 중 \"NetApp Release\" 옆 값만 들어 있습니다. 빈칸이면 버전을 추측하거나 모델·연식으로 짐작하지 말고 \"로그에서 OS 버전 미확인\"으로만 적고, 버전 기준 판단(지원 종료·업그레이드 권고)은 하지 않습니다. 시리얼·모델·수치도 데이터에 있는 값만 씁니다.
- 다음 구성으로 작성합니다:
  [종합 판정] 한 줄 (정상/요주의/위험 + 핵심 사유)
  [주요 진단] 장비별 핵심 문제를 우선순위(위험→요주의) 순으로 번호 목록
  [권고 사항] 즉시 조치 / 단기(1개월) / 중장기 로 나눈 실행 가능한 조치
- 작업계획서인 경우: [작업 리스크]와 [사전 확인 사항], [롤백 고려사항]을 추가합니다.
- OS 버전 검증: 각 장비의 os_version 을 os_version_risk_list(회사가 관리하는 내장 버전 위험 목록, list_updated 는 목록 갱신일)와 대조해
  [주요 진단]에 지원 단계(정식 지원·제한 지원·셀프 서비스 종료 여부)와 해당 위험을 적고, 필요하면 업그레이드를 권고합니다.
  verified=false 인 줄은 \"(근거 확인 필요)\"를 붙이고 단정하지 않습니다. 목록에 없는 버전별 버그·취약점은 추측해 단정하지 말고,
  알고 있는 내용이 있으면 \"NetApp 공식 자료로 확인 필요\"라고 밝혀 적습니다. 7-Mode 는 ONTAP(cDOT) 와 별도 계열입니다.
- 펌웨어 검증: os_version_risk_list.firmware_inventory(로그에서 읽은 SP/BMC 버전, 디스크 모델별 펌웨어와 수량, 어댑터 펌웨어)를
  firmware_rules(회사 기준: 권장 최소 버전·알려진 위험 범위, matched 에 해당 장치)와 대조해 OS·SP·디스크 펌웨어·인터페이스 펌웨어를 모두 점검 결과에 적습니다.
  기준이 없는 항목은 \"기준 목록 없음 – NetApp 공식 자료(DQP·펌웨어 다운로드 페이지)로 확인 필요\"로 표시하고 구버전이라고 단정하지 않습니다.
- 진단 근거: findings[].evidence 는 MRS 가 로그에서 확인한 실제 내용입니다 (events = 이벤트 이름별 건수·처음~마지막 시각·노드·대표 메시지 원문, ko = 한글 뜻, desc = NetApp EMS 설명서 원문 /
  volumes = 사용률 높은 볼륨 / alerts = system health alert show 의 알림 ID·대상·원인·조치). [주요 진단]에는 \"ERROR 302건\" 처럼 숫자만 쓰지 말고
  많은 이벤트 이름 1~3개와 그 뜻(desc 를 우리말로 풀어 한 줄), 건수·기간·노드를 적어 무엇이 문제인지 구분되게 씁니다. evidence 에 없는 이벤트·원인은 지어내지 않습니다.
- 전체 분량은 A4 반 페이지 이내로 유지합니다.";

/* 대화(ai-chat)에서만 붙이는 [조치 방법]·부품 규칙. 처음 조언(ai-advice)은 [조치 방법]을 MRS 가 KB·부품 DB 로 직접 붙이므로 AI 가 쓰지 않습니다 */
const AI_GUIDE_RULES = "- [조치 방법] 섹션을 [권고 사항] 뒤에 둡니다. 주요 진단(위험·요주의)마다 findings[].guide(회사가 NetApp Knowledge Base·공식 문서에서 정리한 조치 안내)를 근거로 씁니다.
  · guide.level = simple 이면 엔지니어가 바로 할 수 있는 조치이므로 guide.steps 의 명령어를 2~4단계로 직접 안내합니다 (<aggr> 같은 칸은 실제 이름표로 채움).
  · guide.level = docs 이거나 원인이 여러 가지·부품 교체·업그레이드가 필요한 경우는 한두 줄로 요점만 쓰고 \"참고: 문서 제목 – URL\" 로 guide.refs 의 공식 문서를 안내합니다.
  · URL 은 guide.refs 에 있는 주소만 그대로 씁니다. 주소를 지어내거나 바꾸지 않습니다. 맞는 문서가 없으면 \"kb.netapp.com 에서 '<이벤트명·증상>' 검색\"으로 적습니다.
  · guide 가 없는 진단은 일반적인 확인 절차만 짧게 적고 \"현장 확인 필요\"를 붙입니다.
- 부품: findings[].parts 는 MRS 가 그 진단과 관련된 부품을 내부 부품 DB 에서 조회한 결과입니다(items = 로그 장치 → 파트넘버·사양, note = 주의).
  부품 교체·증설이 필요한 진단이면 [조치 방법]에 이 파트넘버를 \"교체 부품(부품 DB): ...\" 로 적고 note 가 있으면 함께 적습니다. parts 가 없으면 파트넘버를 짐작해 적지 않습니다. ([조치 방법]은 A4 반 페이지 분량에 넣지 않으며, 진단당 4줄 이내로 씁니다.)";

/* 처음 조언(ai-advice) 전용: 20초 안에 끝나도록 쓸 것만 쓰게 합니다 */
const AI_ADVICE_RULES = "

이번 출력 규칙 (빠른 초안):
- [종합 판정], [주요 진단], [권고 사항] (작업계획서면 [작업 리스크]·[사전 확인 사항]·[롤백 고려사항]까지)만 씁니다.
- [조치 방법]과 교체 부품(파트넘버) 안내는 MRS 가 NetApp Knowledge Base·부품 DB 기준으로 이 글 뒤에 자동으로 붙이므로 쓰지 않습니다. URL 도 쓰지 않습니다.
- 군더더기 없이 짧게: [주요 진단]은 진단당 1~2줄, 전체 30줄 이내. 장비가 4대 이상이면 같은 문제는 한 줄로 묶어 장비 이름표를 나열합니다.
- 생각은 짧게 하고 바로 씁니다.";

/* $guides=false (처음 조언): [조치 방법]은 MRS 가 직접 붙이므로 findings 의 guide·parts 를 빼고 보냅니다 (입력이 줄어 응답이 빨라짐).
   disk_layout 의 디스크 위치 목록(dk)·디스크별 종류(dt)는 AI 판단에 쓰이지 않아 늘 빼고 개수만 보냅니다 (장비당 약 6KB). */
function ai_slim_findings($fs, $guides) {
    $fs = array_map(function ($f) { return isset($f['evidence']) ? ['evidence' => ai_slim_evidence($f['evidence'])] + $f : $f; }, (array)$fs);
    if ($guides) return $fs;
    return array_map(function ($f) { unset($f['guide'], $f['parts'], $f['key']); return $f; }, $fs);
}
/* 진단 근거를 AI 입력 크기에 맞게: 15줄, 원문 설명 240자, 주소는 뺌 (응답 속도) */
function ai_slim_evidence($v) {
    if (!is_array($v) || empty($v['rows'])) return $v;
    $v['rows'] = array_map(function ($r) { if (!is_array($r)) return $r; unset($r['url']); foreach (['desc', 'action', 'msg'] as $k) if (isset($r[$k])) $r[$k] = mb_substr((string)$r[$k], 0, 240); return $r; }, array_slice($v['rows'], 0, 15));
    unset($v['note']); return $v;
}
function ai_slim_layout($l) {
    if (!is_array($l)) return $l;
    if (!empty($l['rows'])) $l['rows'] = array_map(function ($r) { unset($r['dk'], $r['dt'], $r['pt'], $r['wc']); return $r; }, $l['rows']);
    return $l;
}
function ai_payload($type, $sub, $customer, $eqs, $extra, $guides = true) {
    $slim = [];
    foreach ($eqs as $e) {
        $p = $e['parsed'] ?? []; $a = $e['analysis'] ?? [];
        $slim[] = [
            'system' => $e['label'] ?? '', 'model' => $e['model'] ?? '', 'os_version' => $e['os_version'] ?? '',
            'analysis' => ['status' => $a['status'] ?? null, 'score' => $a['score'] ?? null, 'findings' => ai_slim_findings($a['findings'] ?? [], $guides), 'capacity' => $a['capacity'] ?? null],
            'autosupport_header' => $p['asup'] ?? null, // AutoSupport(body.7z)에서 읽은 경우: 호스트·모델·생성 시각·주제
            'os_version_risk_list' => $a['os_risk'] ?? null, // 내장 OS 버전 위험 목록에서 이 버전에 해당하는 줄 (verified=false 는 근거 확인 필요)
            'aggregates' => array_map(function ($x) { return array_intersect_key($x, array_flip(['node', 'name', 'pct', 'total_gb', 'avail_gb'])); }, array_slice($p['aggregates'] ?? [], 0, 10)),
            'top_volumes' => array_map(function ($x) { return array_intersect_key($x, array_flip(['name', 'pct', 'inode_pct'])); }, array_slice($p['volumes'] ?? [], 0, 10)),
            'disk_layout' => ai_slim_layout($p['disk_layout'] ?? null), // 로그 RAID 구성표에서 센 디스크 수 (비ADP: aggr0 = OS, ADP: os=null 은 OS 가 데이터 디스크 파티션에 있음)
            'disk_parts' => array_map(function ($d) { return ['model' => $d['model'], 'pn' => $d['pn'], 'match' => $d['match'], 'type' => $d['spec']['type'] ?? '', 'capacity' => $d['spec']['capacity'] ?? '', 'rpm' => $d['spec']['rpm'] ?? '', 'iface' => $d['spec']['iface'] ?? '']; }, array_slice((array)($a['parts']['disks'] ?? []), 0, 8)),
            'failed_disks' => array_slice($p['disks']['failed'] ?? [], 0, 10), 'ha' => $p['ha'] ?? null, 'ports_down' => $p['ports_down'] ?? [], 'events' => is_array($p['events'] ?? null) ? array_diff_key($p['events'], ['groups' => 1]) : null, // 이름별 내용은 findings[].evidence 에
            'performance_archive' => empty($e['perf']) ? null : ['period' => $e['perf']['period'], 'kpi' => $e['perf']['kpi'], 'analysis_text' => mb_substr($e['perf']['text'], 0, 3000),
                'metrics' => array_map(function ($m) { return array_intersect_key($m, array_flip(['group', 'object', 'counter', 'unit', 'avg', 'p95', 'max'])); }, array_slice($e['perf']['metrics'], 0, 20))],
        ];
    }
    return je(['report_type' => REPORT_TYPES[$type] ?? $type, 'work_type' => WORK_SUBTYPES[$sub] ?? '', 'customer' => $customer,
        'equipment_count' => count($eqs), 'equipments' => $slim, 'engineer_notes' => $extra]);
}

function ai_rule_based($eqs, $type = 'regular') {
    $ok = function ($e) { return !isset($e['analysis']['health']) ? !empty($e['analysis']) : !empty($e['analysis']['health']['judged']); }; // 로그로 판정한 장비만
    $st = array_map(function ($e) { return $e['analysis']['status'] ?? 'normal'; }, array_filter($eqs, $ok));
    $verdict = !$st ? NA_TEXT . ' (로그 없음)' : (in_array('critical', $st, true) ? '위험 (Critical)' : (in_array('warning', $st, true) ? '요주의 (Warning)' : '정상 (Normal)'));
    $L = ["[종합 판정: $verdict]", '', '[주요 진단]']; $n = 1; $recs = [];
    foreach ($eqs as $e) {
        $fs = $e['analysis']['findings'] ?? [];
        if (!$fs && !$ok($e)) { $L[] = "$n. {$e['label']}: 로그가 없어 확인하지 못했습니다."; $n++; continue; }
        if (!$fs) { $L[] = "$n. {$e['label']}: 주요 지표가 정상 범위 내에서 안정적으로 운영되고 있습니다."; $n++; continue; }
        foreach ($fs as $x) {
            if ($x['severity'] === 'info') continue;
            $L[] = "$n. {$e['label']}: {$x['title']} - {$x['detail']}"; $recs[] = $x['recommendation']; $n++;
            if (!empty($x['evidence']['rows']) && $x['evidence']['kind'] !== 'lines') foreach (explode("\n", ev_evidence_text($x['evidence'], 3)) as $ln) $L[] = '   ' . $ln; // 로그에서 확인한 실제 내용
        }
    }
    $L[] = ''; $L[] = '[권고 사항]';
    foreach (array_unique($recs) as $r) $L[] = "- $r";
    if (!$recs) $L[] = $st ? '- 현 상태 유지를 위해 정기적인 모니터링을 권장합니다.' : '- 장비 로그를 수집해 넣은 뒤 다시 점검하십시오.';
    $G = ai_guide_lines($eqs); if ($G) { $L[] = ''; $L[] = '[조치 방법] (NetApp Knowledge Base·공식 문서 기준)'; foreach ($G as $g) $L[] = $g; }
    if ($type === 'workplan') { $L[] = ''; $L[] = '[작업 리스크]'; $L[] = '- 작업 전 AutoSupport 수집 및 구성 백업을 완료하십시오.'; $L[] = '- HA Takeover 가능 여부와 Spare 디스크 상태를 사전에 확인하십시오.'; }
    return implode("\n", $L);
}

/* 규칙 기반 초안의 [조치 방법]: 같은 조치는 한 번만, 간단 = 단계, 복잡 = 참고 문서 */
function ai_guide_lines($eqs) {
    $L = []; $seen = [];
    foreach ($eqs as $e) foreach ($e['analysis']['findings'] ?? [] as $x) {
        $g = $x['guide'] ?? null; $pt = $x['parts'] ?? null;
        if ((!$g && !$pt) || ($x['severity'] ?? '') === 'info') continue;
        $k = $g ? $g['id'] : 'p:' . $x['title']; if (isset($seen[$k])) continue; $seen[$k] = 1;
        $L[] = "■ {$x['title']}" . ($g && $g['level'] === 'docs' ? ' (공식 문서 참고)' : '');
        if ($g) { foreach ($g['steps'] as $i => $s) $L[] = '  ' . ($i + 1) . ". $s"; foreach ($g['refs'] as $r) $L[] = "  참고: {$r['title']} – {$r['url']}"; }
        if ($pt) { foreach ($pt['items'] as $it) $L[] = "  교체 부품(부품 DB): $it"; if (!empty($pt['note'])) $L[] = "  ※ {$pt['note']}"; }
    }
    return $L;
}
function ai_all_findings($eqs) { $f = []; foreach ($eqs as $e) foreach ($e['analysis']['findings'] ?? [] as $x) $f[] = $x; return $f; }

/* Claude Messages API 호출 (cURL). 성공 시 [text, model], 실패 시 예외 */
/* 저장된 키에서 복사할 때 딸려 온 공백·줄바꿈·따옴표를 뺍니다 */
function ai_key() { return preg_replace('/[\s"\'`]+/', '', (string)conf('anthropic_key')); }
/* API 오류를 사람이 알아들을 말로 */
function ai_http_error($code, $res, $raw) {
    $msg = $res['error']['message'] ?? mb_substr((string)$raw, 0, 200);
    if ($code === 401) return 'Anthropic API 키가 올바르지 않습니다 (401). 키가 삭제·만료됐거나 일부만 복사됐을 수 있습니다. [시스템 설정 › Claude AI]에 Claude Console(platform.claude.com) › API Keys 에서 새로 만든 키(sk-ant-로 시작)를 넣고 [AI 키 확인]을 눌러 주세요.';
    if ($code === 403) return 'Anthropic API 키에 이 기능 권한이 없습니다 (403). 키의 워크스페이스·권한을 확인하세요.';
    if ($code === 402 || stripos($msg, 'credit') !== false) return 'Anthropic 계정의 크레딧(결제)이 부족합니다. Claude Console 의 Billing 을 확인하세요.';
    if ($code === 404 && stripos($msg, 'model') !== false) return "AI 모델 이름을 찾을 수 없습니다 (404): $msg. [시스템 설정 › Claude AI]의 모델 칸을 비우면 기본 모델을 씁니다.";
    if ($code === 429) return 'AI 사용량 한도에 걸렸습니다 (429). 잠시 뒤 다시 시도하세요.';
    if ($code === 529 || $code >= 500) return "AI 서버가 바쁘거나 일시 오류입니다 ($code). 잠시 뒤 다시 시도하세요.";
    return 'API 오류 ' . $code . ': ' . $msg;
}
function claude_call($system, $user, $maxTokens = 16000, $effort = 'medium', $model = null, $timeout = 170) {
    $key = ai_key();
    if (!$key) throw new Exception('Anthropic API 키가 설정되지 않았습니다.');
    if (!function_exists('curl_init')) throw new Exception('PHP cURL 확장이 없습니다.');
    $body = [
        'model' => $model ?: (conf('ai_model') ?: 'claude-opus-5-5'), 'max_tokens' => $maxTokens, 'system' => $system,
        'output_config' => ['effort' => $effort], 'fallbacks' => 'default',
        'messages' => [['role' => 'user', 'content' => $user]],
    ];
    $ch = curl_init(ai_endpoint());
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2026-10-21', 'anthropic-beta: server-side-fallback-2026-07-01'],
        CURLOPT_POSTFIELDS => je($body)]);
    $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
    if ($raw === false) throw new Exception("연결 실패: $cerr");
    $res = json_decode($raw, true);
    if ($code >= 400 || !is_array($res)) throw new Exception(ai_http_error((int)$code, is_array($res) ? $res : [], $raw));
    if (($res['stop_reason'] ?? '') === 'refusal') throw new Exception('AI가 응답을 거절했습니다.');
    $text = trim(implode("\n", array_column(array_filter($res['content'] ?? [], function ($b) { return ($b['type'] ?? '') === 'text'; }), 'text')));
    if ($text === '') throw new Exception('빈 응답');
    return [$text, $res['model'] ?? $body['model']];
}

/* ── 빠른 호출 (AI 진단 조언·대화) ──
   스트리밍으로 받으면서 마감 시각(deadline, microtime)을 넘기면 바로 끊고 예외(AiTimeout)를 던집니다.
   fast=true 면 speed:"fast"(같은 모델, 출력 속도 최대 2.5배, 토큰 단가 2배)로 보내고,
   빠른 모드 한도(429/529)·미지원(400) 이면 남은 시간이 있을 때 표준 속도로 한 번 더 보냅니다.
   성공 시 [text, model, meta(secs, speed, in, out, stop)] */
class AiTimeout extends Exception {}
function ai_endpoint() { return (getenv('MRS_ANTHROPIC_URL') ?: 'https://api.anthropic.com') . '/v1/messages'; }
function ai_time_limit() { $v = (int)conf('ai_time_limit'); return $v >= 10 && $v <= 120 ? $v : 20; }
function ai_fast_on() { return conf('ai_speed') !== 'standard'; }
function claude_quick($system, $user, $o = []) {
    $key = ai_key();
    if (!$key) throw new Exception('Anthropic API 키가 설정되지 않았습니다.');
    if (!function_exists('curl_init')) throw new Exception('PHP cURL 확장이 없습니다.');
    $t0 = microtime(true); $deadline = $o['deadline'] ?? ($t0 + 60); $fast = $o['fast'] ?? ai_fast_on();
    $body = [
        'model' => conf('ai_model') ?: 'claude-opus-5-5', 'max_tokens' => $o['max_tokens'] ?? 6000, 'system' => $system, 'stream' => true,
        'output_config' => ['effort' => $o['effort'] ?? 'low'], 'fallbacks' => 'default',
        'messages' => [['role' => 'user', 'content' => $user]],
    ];
    for ($try = 0; $try < 2; $try++) {
        if ($fast) $body['speed'] = 'fast'; else unset($body['speed']);
        $left = $deadline - microtime(true);
        if ($left < 2) throw new AiTimeout('제한 시간 초과');
        $st = ['buf' => '', 'raw' => '', 'text' => '', 'model' => '', 'stop' => '', 'in' => 0, 'out' => 0, 'speed' => '', 'err' => null, 'late' => false];
        $ch = curl_init(ai_endpoint());
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_CONNECTTIMEOUT => min(8, (int)ceil($left)), CURLOPT_TIMEOUT_MS => (int)($left * 1000),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: text/event-stream', 'x-api-key: ' . $key, 'anthropic-version: 2026-10-21', 'anthropic-beta: server-side-fallback-2026-07-01'],
            CURLOPT_POSTFIELDS => je($body),
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$st, $deadline) {
                if (microtime(true) > $deadline) { $st['late'] = true; return 0; } // 0 을 돌려주면 cURL 이 바로 끊음
                if (strlen($st['raw']) < 4000) $st['raw'] .= $chunk;
                $st['buf'] .= $chunk;
                while (($p = strpos($st['buf'], "\n")) !== false) {
                    $line = rtrim(substr($st['buf'], 0, $p), "\r"); $st['buf'] = substr($st['buf'], $p + 1);
                    if (strncmp($line, 'data:', 5) !== 0) continue;
                    $ev = json_decode(trim(substr($line, 5)), true); if (!is_array($ev)) continue;
                    switch ($ev['type'] ?? '') {
                        case 'message_start': $st['model'] = $ev['message']['model'] ?? ''; $st['in'] = (int)($ev['message']['usage']['input_tokens'] ?? 0); $st['speed'] = $ev['message']['usage']['speed'] ?? ''; break;
                        case 'content_block_delta': if (($ev['delta']['type'] ?? '') === 'text_delta') $st['text'] .= $ev['delta']['text']; break;
                        case 'message_delta': $st['stop'] = $ev['delta']['stop_reason'] ?? $st['stop']; $st['out'] = (int)($ev['usage']['output_tokens'] ?? $st['out']); if (!empty($ev['usage']['speed'])) $st['speed'] = $ev['usage']['speed']; break;
                        case 'error': $st['err'] = $ev['error'] ?? ['message' => 'stream error']; break;
                    }
                }
                return strlen($chunk);
            }]);
        $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); $errno = curl_errno($ch); curl_close($ch);
        if ($st['late'] || $errno === 28) throw new AiTimeout('제한 시간 초과');
        if ($ok === false && $code < 400) throw new Exception("연결 실패: $cerr");
        if ($code >= 400) {
            $res = json_decode($st['raw'], true);
            // 빠른 모드 한도·용량 초과(429/529) 또는 이 모델이 빠른 모드를 받지 않음(400) → 표준 속도로 한 번 더
            if ($fast && in_array($code, [400, 429, 529], true) && $try === 0) { $fast = false; continue; }
            throw new Exception(ai_http_error($code, is_array($res) ? $res : [], $st['raw']));
        }
        if ($st['err']) {
            if ($fast && $try === 0 && in_array($st['err']['type'] ?? '', ['overloaded_error', 'rate_limit_error'], true)) { $fast = false; continue; }
            throw new Exception('AI 응답 중 오류: ' . ($st['err']['message'] ?? ''));
        }
        if ($st['stop'] === 'refusal') throw new Exception('AI가 응답을 거절했습니다.');
        $text = trim($st['text']);
        if ($text === '') throw new Exception('빈 응답');
        return [$text, $st['model'] ?: $body['model'], ['secs' => round(microtime(true) - $t0, 1), 'speed' => $st['speed'] ?: ($fast ? 'fast' : 'standard'), 'in' => $st['in'], 'out' => $st['out'], 'stop' => $st['stop']]];
    }
    throw new Exception('AI 호출 실패');
}

/* ── AI 로 보내기 전에 고객 식별 정보를 가립니다 ──
   고객사 이름, 장비 이름·시리얼·관리 IP, 노드·SVM·애그리게이트·볼륨 이름, 모든 IPv4 주소를 CUST_A, HOST_1, IP_1 같은 이름표로 바꿔 보내고,
   돌아온 글에서는 원래 이름으로 되돌립니다. 이름표의 짝(map)은 서버 메모리에만 있고 저장·전송하지 않습니다. */
function ai_mask_names($customer, $eqs) {
    $n = ['CUST' => [], 'HOST' => [], 'SN' => [], 'VOL' => [], 'AGGR' => [], 'SVM' => []];
    if (trim((string)$customer) !== '') $n['CUST'][] = $customer;
    foreach ($eqs as $e) {
        foreach (['label', 'name', 'hostname'] as $k) if (!empty($e[$k])) $n['HOST'][] = $e[$k];
        if (!empty($e['serial'])) foreach (preg_split('/[\s,\/]+/', $e['serial']) as $sn) if (strlen($sn) >= 4) $n['SN'][] = $sn;
        $p = $e['parsed'] ?? [];
        foreach ($p['aggregates'] ?? [] as $x) { if (!empty($x['name'])) $n['AGGR'][] = $x['name']; if (!empty($x['node'])) $n['HOST'][] = $x['node']; }
        foreach ($p['volumes'] ?? [] as $x) { if (!empty($x['name'])) $n['VOL'][] = $x['name']; foreach (['svm', 'node'] as $k) if (!empty($x[$k]) && is_string($x[$k])) $n['SVM'][] = $x[$k]; }
        foreach (array_keys($p['nodes'] ?? []) as $nd) if (is_string($nd)) $n['HOST'][] = $nd;
        $sy = (array)($p['system'] ?? []); $as = (array)($p['asup'] ?? []); $hx = (array)($p['ha'] ?? []);
        if (!empty($sy['hostname'])) $n['HOST'][] = $sy['hostname'];
        foreach ((array)($sy['nodes'] ?? []) as $nd) { if (is_string($nd)) $n['HOST'][] = $nd; elseif (!empty($nd['node'])) $n['HOST'][] = $nd['node']; }
        foreach (['hostname', 'cluster', 'partner'] as $k) if (!empty($as[$k]) && is_string($as[$k])) $n['HOST'][] = $as[$k];
        foreach ((array)($hx['nodes'] ?? []) as $nd) foreach (['node', 'partner'] as $k) if (!empty($nd[$k]) && is_string($nd[$k])) $n['HOST'][] = $nd[$k];
    }
    return $n;
}
function ai_mask($text, $names) {
    $map = []; $seen = [];
    foreach ($names as $kind => $list) {
        $i = 0;
        foreach (array_unique(array_filter(array_map('strval', $list), function ($v) { return mb_strlen(trim($v)) >= 2; })) as $v) {
            if (isset($seen[$v])) continue;
            $tag = $kind === 'CUST' ? 'CUST_' . chr(65 + $i) : $kind . '_' . ($i + 1); $i++;
            $seen[$v] = $tag; $map[$tag] = $v;
        }
    }
    uksort($seen, function ($a, $b) { return mb_strlen($b) - mb_strlen($a); }); // 긴 이름부터 바꿔야 겹친 이름이 안 깨짐
    foreach ($seen as $v => $tag) $text = str_replace([$v, trim(json_encode($v), '"')], $tag, $text);
    $ip = 0; $ips = [];
    $text = preg_replace_callback('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', function ($m) use (&$ip, &$ips, &$map) {
        if (!isset($ips[$m[0]])) { $ips[$m[0]] = 'IP_' . (++$ip); $map[$ips[$m[0]]] = $m[0]; } return $ips[$m[0]];
    }, $text);
    return [$text, $map];
}
function ai_unmask($text, $map) {
    uksort($map, function ($a, $b) { return strlen($b) - strlen($a); }); // IP_10 을 IP_1 보다 먼저
    return strtr($text, $map);
}

/* AI 가 지시와 달리 [조치 방법]을 써 왔으면 그 부분은 버리고 MRS 가 KB·부품 DB 로 만든 것을 붙입니다 */
function ai_strip_guide($text) { $p = mb_strpos($text, '[조치 방법]'); return $p === false ? $text : rtrim(mb_substr($text, 0, $p)); }
function ai_with_guide($text, $eqs) {
    $G = ai_guide_lines($eqs);
    return $G ? $text . "\n\n[조치 방법] (NetApp Knowledge Base·공식 문서 기준)\n" . implode("\n", $G) : $text;
}
/* 처음 조언: 요청 시작부터 ai_time_limit()초(기본 20) 안에 끝나도록, 저장·응답에 쓸 1.5초를 남기고 Claude 를 기다립니다.
   넘기면 규칙 기반 초안으로 바꾸고 그 사실을 알립니다. */
function ai_generate($type, $sub, $customer, $eqs, $extra = '', $start = null) {
    if (!conf('anthropic_key')) return ['text' => ai_rule_based($eqs, $type), 'model' => 'rule-based', 'fallback' => true, 'note' => 'Anthropic API 키가 설정되지 않아 규칙 기반 초안을 만들었습니다.'];
    $start = $start ?: ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)); $limit = ai_time_limit();
    try {
        [$masked, $map] = ai_mask(ai_payload($type, $sub, $customer, $eqs, $extra, false), ai_mask_names($customer, $eqs));
        [$text, $model, $meta] = claude_quick(AI_SYSTEM_PROMPT . AI_ADVICE_RULES, "다음 분석 데이터를 바탕으로 보고서용 장애 및 진단 의견을 작성해 주세요. 고객·장비·볼륨 이름과 IP 는 CUST_A, HOST_1, VOL_1, IP_1 같은 이름표로 가려져 있으니 이름표를 그대로 써 주세요.\n\n" . $masked,
            ['deadline' => $start + $limit - 1.5, 'max_tokens' => 6000, 'effort' => 'low']);
        $text = ai_with_guide(ai_strip_guide(ai_unmask($text, $map)), $eqs);
        $note = $meta['stop'] === 'max_tokens' ? 'AI 응답이 길이 제한에 걸려 끝부분이 잘렸을 수 있습니다. 검토해 주세요.' : '';
        return ['text' => kb_clean_urls($text, kb_allowed_urls(ai_all_findings($eqs))), 'model' => $model, 'fallback' => false, 'note' => $note, 'masked' => count($map), 'meta' => $meta];
    } catch (AiTimeout $e) {
        error_log('MRS Claude 제한 시간 초과 (' . $limit . '초)');
        return ['text' => ai_rule_based($eqs, $type), 'model' => 'rule-based', 'fallback' => true, 'timeout' => true, 'note' => "Claude 응답이 {$limit}초 안에 끝나지 않아 규칙 기반 초안을 넣었습니다. [AI 조언 받기]를 다시 누르면 다시 시도합니다."];
    } catch (Throwable $e) {
        error_log('MRS Claude 호출 실패: ' . $e->getMessage());
        return ['text' => ai_rule_based($eqs, $type), 'model' => 'rule-based', 'fallback' => true, 'note' => 'Claude 호출에 실패해 규칙 기반 초안을 만들었습니다: ' . $e->getMessage()];
    }
}

/* 진단 의견 대화: 분석 데이터 + 처음 조언 + 지금 진단 의견 + 이전 대화 + 이번 질문을 함께 보내, 질문에는 답하고 고쳐 달라면 전체 수정안을 돌려줍니다 */
function ai_chat_turn($r, $ctx, $extra, $question, $chat, $tables = []) {
    $customer = $ctx['customer']['name']; $eqs = $ctx['equipments'];
    $hist = ''; foreach (array_slice($chat, -8) as $t) $hist .= "엔지니어: {$t['q']}\nAI: {$t['reply']}" . (!empty($t['diagnosis']) ? "\n(이때 AI 가 낸 수정안)\n{$t['diagnosis']}" : '') . "\n\n";
    $body = "<분석 데이터>\n" . ai_payload($r['report_type'], $r['work_subtype'], $customer, $eqs, $extra) . "\n</분석 데이터>\n\n"
        . "<AI 가 처음 쓴 진단 조언>\n" . ($r['ai_advice'] ?: '(없음)') . "\n</AI 가 처음 쓴 진단 조언>\n\n"
        . "<지금 진단 의견 (엔지니어가 고친 최신본)>\n" . ($r['diagnosis'] ?: '(없음)') . "\n</지금 진단 의견>\n\n"
        . ($tables ? "<고객 점검양식의 표 (이 보고서에만 줄을 더할 수 있음)>\n" . implode("\n", array_map(function ($t) { return "표 {$t['i']}: " . ($t['title'] ?: '(제목 없음)') . (!empty($t['eq']) ? " [{$t['eq']}]" : '') . ' / 열: ' . implode(' | ', $t['columns']) . ($t['rows'] ? ' / 이미 넣은 줄: ' . implode(' ; ', array_map(function ($r) { return implode(' | ', $r); }, $t['rows'])) : ''); }, $tables)) . "\n</고객 점검양식의 표>\n\n" : '')
        . ($hist ? "<이전 대화>\n$hist</이전 대화>\n\n" : '') . "<엔지니어 메시지>\n" . mb_substr($question, 0, 3000) . "\n</엔지니어 메시지>";
    [$masked, $map] = ai_mask($body, ai_mask_names($customer, $eqs));
    $sys = AI_SYSTEM_PROMPT . "\n" . AI_GUIDE_RULES . "\n\n지금은 엔지니어와 대화하며 위 보고서의 '장애 및 진단 의견'을 함께 다듬습니다.\n"
        . "- 이전 대화의 흐름을 이어서 이해합니다 ('아까 그 부분', '더 짧게' 등).\n"
        . "- 질문이면 분석 데이터에 근거해 답하고, 데이터에 없는 것은 없다고 말합니다. 추측은 추측이라고 밝힙니다.\n"
        . "- 의견을 고쳐 달라는 요청이면 '지금 진단 의견'을 바탕으로 요청한 부분만 고친 전체 진단 의견을 diagnosis 에 넣고, reply 에는 무엇을 바꿨는지 짧게 적습니다. 질문만 했으면 diagnosis 는 빈 문자열입니다.\n"
        . "- diagnosis 의 서식: 큰 제목 줄은 '# 제목', 소제목 줄은 '## 소제목', 번호 항목은 '1. 내용', 글머리 항목은 '- 내용', 하위 항목은 앞에 공백 2칸, 표는 '| 칸 | 칸 |' 줄(첫 줄이 머리줄), 강조는 **굵게**. 지금 진단 의견이 이 서식이면 그대로 지킵니다.\n"
        . "- 이름표(CUST_A, HOST_1, IP_1 등)는 그대로 씁니다.\n"
        . ($tables ? "- 고객 점검양식의 표(점검 이력 등)에 기록해 달라는 요청이면, 알맞은 표 번호와 그 표의 열 순서에 맞춘 값으로 form_rows 에 넣습니다 (예: 날짜는 YYYY-MM-DD). 모르는 칸은 빈 문자열로 두고 reply 에 무엇을 넣었는지 적습니다. 요청이 없으면 form_rows 는 빈 배열입니다.\n" : '')
        . "출력은 JSON 하나만: {\"reply\":\"엔지니어에게 하는 답\",\"diagnosis\":\"수정한 전체 진단 의견 또는 빈 문자열\"" . ($tables ? ",\"form_rows\":[{\"table\":\"표 번호 (목록의 표 뒤 글자 그대로. 예: 3 또는 12@7)\",\"row\":[\"칸1\",\"칸2\"]}]" : '') . "}";
    try { [$text, $model] = claude_quick($sys, $masked, ['deadline' => microtime(true) + 60, 'max_tokens' => 12000, 'effort' => 'low']); }
    catch (AiTimeout $e) { throw new Exception('AI 가 60초 안에 답하지 못했습니다. 요청을 짧게 나눠 다시 보내 주세요.'); }
    $a = strpos($text, '{'); $b = strrpos($text, '}'); $j = ($a !== false && $b !== false) ? json_decode(substr($text, $a, $b - $a + 1), true) : null;
    $reply = is_array($j) ? (string)($j['reply'] ?? '') : $text; $diag = is_array($j) ? trim((string)($j['diagnosis'] ?? '')) : '';
    $fr = []; $ok = array_column($tables, null, 'i');
    if (is_array($j)) foreach (array_slice((array)($j['form_rows'] ?? []), 0, 20) as $x) { $i = (string)($x['table'] ?? ''); if (!isset($ok[$i])) continue; $fr[] = ['table' => $i, 'title' => $ok[$i]['title'], 'row' => array_pad(array_map(function ($c) use ($map) { return mb_substr(ai_unmask((string)$c, $map), 0, 500); }, array_slice(array_values((array)($x['row'] ?? [])), 0, count($ok[$i]['columns']))), count($ok[$i]['columns']), '')]; }
    $ok = kb_allowed_urls(ai_all_findings($eqs));
    return ['reply' => kb_clean_urls(ai_unmask($reply, $map), $ok), 'diagnosis' => $diag === '' ? '' : kb_clean_urls(ai_unmask($diag, $map), $ok), 'form_rows' => $fr, 'model' => $model, 'masked' => count($map)];
}
