<?php
/* MRS API 길(route): 고객 양식 파일, 고객 점검양식(AI 재현), 서명본을 양식으로, 양식 보관함
   api/index.php 가 불러 씁니다. 이 파일만 따로 열면 아무 일도 하지 않습니다. */
if (!function_exists('route')) { http_response_code(404); exit; }

/* ===== 고객 양식 ===== */
function tpl_out($t) {
    return ['id' => (int)$t['id'], 'name' => $t['name'], 'report_type' => $t['report_type'], 'customer_id' => $t['customer_id'] === null ? null : (int)$t['customer_id'], 'file_format' => $t['file_format'],
        'original_name' => $t['original_name'] ?: '', 'description' => $t['description'] ?: '', 'placeholders' => jd($t['placeholders'], []), 'is_active' => (bool)(int)$t['is_active'], 'updated_at' => substr($t['updated_at'], 0, 16)];
}
route('GET', 'templates/placeholders', function () { need_login(); out(placeholder_help()); });
route('GET', 'templates', function () {
    need('report.view'); $c = (int)g('customer_id', 0);
    $rows = $c ? all("SELECT * FROM mrs_report_template WHERE customer_id=? OR customer_id IS NULL ORDER BY name", [$c]) : all("SELECT * FROM mrs_report_template ORDER BY name");
    out(array_map('tpl_out', $rows));
});
function tpl_store() {
    $f = upload_list('file')[0] ?? null; if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) fail(upload_err($f['error']));
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)); if (!in_array($ext, ['pptx', 'xlsx'], true)) fail('pptx 또는 xlsx 양식만 등록할 수 있습니다.');
    protect_dir(data_dir() . '/templates'); $rel = 'templates/' . bin2hex(random_bytes(12)) . ".$ext";
    if (!move_uploaded_file($f['tmp_name'], data_dir() . "/$rel") && !rename($f['tmp_name'], data_dir() . "/$rel")) fail('양식을 저장할 수 없습니다.', 500);
    try { $ph = tpl_scan(data_dir() . "/$rel", $ext); } catch (Throwable $e) { @unlink(data_dir() . "/$rel"); fail('양식 파일을 읽을 수 없습니다.'); }
    return ['stored_path' => $rel, 'file_format' => $ext, 'original_name' => mb_substr($f['name'], 0, 300), 'placeholders' => je($ph)];
}
function tpl_form() {
    $d = ['name' => s($_POST['name'] ?? '', 200), 'report_type' => s($_POST['report_type'] ?? 'regular', 30), 'customer_id' => (int)($_POST['customer_id'] ?? 0) ?: null,
        'description' => s($_POST['description'] ?? '', 5000), 'is_active' => b($_POST['is_active'] ?? true) ? 1 : 0, 'updated_at' => now()];
    if ($d['name'] === '') fail('양식 이름을 입력하세요.'); return $d;
}
route('POST', 'templates', function () { need('template.manage'); $d = tpl_form(); $f = tpl_store(); if (!$f) fail('양식 파일을 선택하세요.'); $id = ins('mrs_report_template', $d + $f + ['created_at' => now()]); audit('template.create', $d['name']); out(tpl_out(one("SELECT * FROM mrs_report_template WHERE id=?", [$id]))); });
route('PUT', 'templates/(\d+)', function ($id) {
    need('template.manage'); $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$id]); if (!$t) fail('양식을 찾을 수 없습니다.', 404);
    $d = tpl_form(); $f = tpl_store(); if ($f) { @unlink(data_dir() . '/' . $t['stored_path']); $d += $f; }
    upd('mrs_report_template', $d, $id); audit('template.update', $d['name']); out(tpl_out(one("SELECT * FROM mrs_report_template WHERE id=?", [$id])));
});
route('GET', 'templates/(\d+)/download', function ($id) { need('report.view'); $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$id]); if (!$t) fail('양식을 찾을 수 없습니다.', 404); send_file(data_dir() . '/' . $t['stored_path'], $t['original_name'] ?: "template.{$t['file_format']}"); });
route('DELETE', 'templates/(\d+)', function ($id) {
    need('template.manage'); $t = one("SELECT * FROM mrs_report_template WHERE id=?", [$id]); if (!$t) fail('양식을 찾을 수 없습니다.', 404);
    if (val("SELECT COUNT(*) FROM mrs_report WHERE template_id=? AND (status IN ('completed','sent') OR COALESCE(sign_status,'')='done')", [$id])) fail('이 양식으로 최종 확정한 보고서가 있어 지울 수 없습니다.');
    @unlink(data_dir() . '/' . $t['stored_path']); q("UPDATE mrs_report SET template_id=NULL WHERE template_id=?", [$id]); q("DELETE FROM mrs_report_template WHERE id=?", [$id]); audit('template.delete', $t['name']); out(['ok' => true]);
});

/* ===== 고객 점검양식 (AI 재현) ===== */
function form_get($id) { $f = one("SELECT * FROM mrs_form WHERE id=? AND status<>'deleted'", [(int)$id]); if (!$f) fail('양식을 찾을 수 없습니다.', 404); return $f; }
/* 원본 모양 그대로 쓰는 양식이면 화면에 원본 모양을 보여 주기 위한 정보: lf = PDF·스캔·사진(쪽 그림 있음), office = PPT·엑셀·워드 */
function form_orig($f) {
    $s = ff_src($f); if (!$s || ff_mode($f) !== 'original') return null;
    if (!in_array($s[1], LF_EXT, true)) return ['kind' => 'office', 'ext' => $s[1]];
    if (!lf_can($s[0])) return null;
    $n = 0; $lj = $s[0] . '.lf/' . (vf_has($s[0]) ? 'vision.json' : 'layout.json'); if (is_file($lj)) { $j = json_decode((string)file_get_contents($lj), true); $n = count((array)($j['pages'] ?? [])); }
    return ['kind' => 'lf', 'ext' => $s[1], 'pages' => $n];
}
function form_out($f, $full = false) {
    $uses = (int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=?", [$f['id']]);
    $cust = $f['customer_id'] ? val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) : '';
    $sel = all("SELECT customer_id, report_type, form_id FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form GROUP BY customer_id, report_type)");
    $d = ['id' => (int)$f['id'], 'name' => $f['name'], 'customer_id' => $f['customer_id'] === null ? null : (int)$f['customer_id'], 'customer_name' => $cust ?: '', 'report_type' => $f['report_type'] ?: '',
        'source_name' => $f['source_name'] ?: '', 'has_source' => (bool)$f['source_path'], 'fill_mode' => ff_mode($f), 'fill_can' => (bool)ff_src($f), 'ai_model' => $f['ai_model'] ?: '', 'updated_at' => substr((string)$f['updated_at'], 0, 16),
        'updated_by' => (string)val("SELECT full_name FROM mrs_user WHERE id=?", [(int)$f['updated_by']]), 'reports' => $uses,
        'selected_by' => count(array_filter($sel, function ($s) use ($f) { return (int)$s['form_id'] === (int)$f['id']; })), 'spec' => fb_clean(jd($f['spec'], [])),
        'variant_of' => !empty($f['variant_of']) ? (int)$f['variant_of'] : null, 'variant_of_name' => !empty($f['variant_of']) ? (string)val("SELECT name FROM mrs_form WHERE id=?", [$f['variant_of']]) : '', // MRS 디자인 변형본이면 원본 모양 양식
        'variants' => array_map(function ($x) { return ['id' => (int)$x['id'], 'name' => $x['name']]; }, all("SELECT id, name FROM mrs_form WHERE variant_of=? AND status<>'deleted' ORDER BY id", [$f['id']])),
        'ai_note' => jd($f['ai_note'] ?? '', null), 'orig' => form_orig($f)];
    if ($full) { $d['history'] = array_map(function ($h) { return ['at' => $h['at'] ?? '', 'by' => $h['by'] ?? '', 'note' => $h['note'] ?? '']; }, array_reverse(jd($f['history'], [])));
        $d['chat'] = form_chat($f); $d['outline'] = fb_outline($d['spec']); $d['deep'] = jd($f['ai_analysis'] ?? '', null); $d['inputs'] = fb_inputs($d['spec']); $d['src_labels'] = FB_SRC; $d['form_model'] = fb_ai_model(); }
    return $d;
}
/* 설계를 바꿀 때마다 이전 설계를 history 에 쌓아 되돌릴 수 있게 합니다 */
function form_save_spec($f, $spec, $note, $model = null, $ai = null) {
    $h = jd($f['history'], []); $h[] = ['at' => substr(now(), 0, 16), 'by' => me()['full_name'] ?? '', 'note' => $note, 'spec' => jd($f['spec'], [])] + ($ai ? ['ai' => $ai] : []); $h = array_slice($h, -20);
    $d = ['spec' => je(fb_clean($spec)), 'history' => je($h), 'updated_by' => me()['id'], 'updated_at' => now()]; if ($model) $d['ai_model'] = $model;
    upd('mrs_form', $d, $f['id']);
}
/* AI 와 나눈 수정 대화 (적용한 것만, 오래된 순) */
function form_chat($f) { $o = []; foreach (jd($f['history'], []) as $h) if (!empty($h['ai'])) $o[] = $h['ai'] + ['at' => $h['at'] ?? '']; return array_slice($o, -10); }
function form_ai_allowed($cid) { return conf('anthropic_key') && !($cid && (int)val("SELECT ai_off FROM mrs_customer WHERE id=?", [$cid])); }
route('GET', 'forms', function () { need('report.view'); out(array_map('form_out', all("SELECT * FROM mrs_form WHERE status<>'deleted' ORDER BY updated_at DESC, id DESC"))); });
route('GET', 'forms/help', function () {
    need_login(); $eq = []; foreach (FB_EQ_KEYS as $k => $d) $eq["eq.$k"] = $d; foreach (VISUAL_ITEMS as [$k, $l]) $eq["eq.vi_$k"] = "육안 점검 $l";
    out(['placeholders' => placeholder_help(), 'eq' => $eq, 'types' => FB_TYPES, 'accent' => FB_ACCENT, 'visual' => array_column(VISUAL_ITEMS, 1, 0), 'ai' => (bool)conf('anthropic_key')]);
});
route('GET', 'forms/(\d+)', function ($id) { need('report.view'); out(form_out(form_get($id), true)); });
/* 새 양식: 받은 파일을 읽어 AI(키가 없으면 규칙)로 설계를 만들거나, 파일 없이 기본 설계로 시작 */
route('POST', 'forms', function () {
    $u = need('template.manage'); $name = s($_POST['name'] ?? '', 200); $cid = (int)($_POST['customer_id'] ?? 0) ?: null; $type = s($_POST['report_type'] ?? '', 30);
    if ($type !== '' && !isset(REPORT_TYPES[$type])) $type = '';
    if ($cid && !one("SELECT id FROM mrs_customer WHERE id=?", [$cid])) fail('고객을 찾을 수 없습니다.', 404);
    $f = upload_list('file')[0] ?? null; $rel = null; $text = ''; $src = ''; $warn = ''; $model = null;
    if ($f && $f['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($f['error'] !== UPLOAD_ERR_OK) fail(upload_err($f['error']));
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)); if (!in_array($ext, FB_EXT, true)) fail('PPT(.pptx), 엑셀(.xlsx), 워드(.docx), PDF, 사진(PNG·JPG) 양식만 읽을 수 있습니다.');
        if ($f['size'] > 15 * 1024 * 1024) fail('양식 파일은 15MB 이하로 올려 주세요.');
        protect_dir(data_dir() . '/forms'); $rel = 'forms/' . bin2hex(random_bytes(12)) . ".$ext";
        if (!move_uploaded_file($f['tmp_name'], data_dir() . "/$rel") && !rename($f['tmp_name'], data_dir() . "/$rel")) fail('양식을 저장할 수 없습니다.', 500);
        $src = mb_substr($f['name'], 0, 300);
        try { $text = fb_extract(data_dir() . "/$rel", $ext); } catch (Throwable $e) { @unlink(data_dir() . "/$rel"); fail('양식 파일을 읽을 수 없습니다. 파일이 손상되지 않았는지 확인하세요.'); }
        if ($cid && ($cn = (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid])) !== '') $text = str_replace($cn, '{{customer_name}}', $text); // 고객사 이름은 AI 로 보내지 않고 치환자로
        $wantOrig = ($_POST['fill'] ?? 'original') !== 'rebuild'; $vision = null; $vwarn = '';
        if ($wantOrig && in_array($ext, LF_EXT, true) && !lf_can(data_dir() . "/$rel")) { // 스캔·사진 양식: AI 가 그림을 보고 표·글·선의 자리를 읽어 원본 모양 배치로 (그림으로 깔지 않음)
            if (!form_ai_allowed($cid)) $vwarn = !conf('anthropic_key') ? 'AI 키가 없어 스캔·사진 양식을 원본 모양으로 읽지 못했습니다. ' : '이 고객은 AI 사용이 꺼져 있어 스캔·사진 양식을 원본 모양으로 읽지 못했습니다. ';
            else try { $vision = vf_read(data_dir() . "/$rel", $ext); $model = $vision['model'] ?: null; } catch (Throwable $e) { error_log('MRS 스캔 양식 AI 읽기: ' . $e->getMessage()); $vwarn = 'AI 로 스캔·사진 양식을 읽지 못했습니다(' . $e->getMessage() . '). '; } }
        $fillOrig = (in_array($ext, FF_EXT, true) || (in_array($ext, LF_EXT, true) && lf_can(data_dir() . "/$rel"))) && $wantOrig; // PPT·엑셀·워드·PDF(글 정보가 있는 것)는 기본이 원본 그대로 (AI 없이 바로 등록). 스캔·사진은 AI 로 읽었을 때
        $useAi = !$fillOrig && b($_POST['use_ai'] ?? true) && form_ai_allowed($cid); $first = null; $deep = $useAi && b($_POST['deep'] ?? false);
        if ($fillOrig) $spec = $text !== '' ? fb_guess($text) : fb_default_spec($name ?: '점검 보고서'); // 현장용 출력·입력 칸에 쓰는 설계는 규칙으로
        elseif ($deep) $spec = fb_default_spec($name ?: '점검 보고서'); // 깊은 분석: 여기서는 파일만 받고, 화면이 forms/{id}/ai-deep 을 단계별로 부릅니다
        elseif ($useAi) {
            try { [$spec, $model, $first] = fb_ai_from_source($text, data_dir() . "/$rel", $ext, s($_POST['hint'] ?? '', 500)); }
            catch (Throwable $e) { $warn = 'AI 로 만들지 못해 규칙으로 만들었습니다: ' . $e->getMessage(); $spec = fb_guess($text); }
        } else {
            if (in_array($ext, ['pdf', 'png', 'jpg', 'jpeg'], true)) $warn = '글자 정보가 없는 PDF(스캔)·사진 양식은 AI 로만 읽을 수 있어 기본 설계로 시작했습니다. 아래에서 고치거나 AI 명령으로 바꾸세요.';
            elseif (!conf('anthropic_key')) $warn = 'AI 키가 없어 규칙으로 만들었습니다. 원본과 다른 곳은 직접 고치세요.';
            else $warn = 'AI 사용이 꺼진 고객이라 규칙으로 만들었습니다.';
            $spec = $text !== '' ? fb_guess($text) : fb_default_spec($name ?: '점검 보고서');
        }
    } else $spec = fb_default_spec($name ?: '점검 보고서');
    if (!empty($vwarn)) $warn = $vwarn . $warn;
    $spec = fb_clean($spec); if ($name === '') $name = $spec['title'];
    $id = ins('mrs_form', ['name' => $name, 'customer_id' => $cid, 'report_type' => $type, 'source_name' => $src, 'source_path' => $rel, 'source_text' => $text, 'spec' => je($spec), 'history' => '[]',
        'ai_model' => $model, 'status' => 'active', 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    $fill = null;
    if ($rel) { // 원본 그대로 채우기: 채울 칸을 규칙으로 찾아 둠. 파일을 읽지 못하면 다시 그리는 방식으로
        $mode = 'rebuild';
        if (!empty($fillOrig)) { try { $m = ff_guess_src([data_dir() . "/$rel", $ext], $cid ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$cid]) : '', $type); $fd = ['fill_map' => je(ff_clean($m))]; $mode = 'original'; $fill = ['cells' => count($m['cells']), 'rows' => count($m['rows'])];
                if (in_array($ext, LF_EXT, true)) { $fd['spec'] = je(lf_spec($name, $m)); $fill['pages'] = count(lf_layout(data_dir() . "/$rel")['pages']); $fill['inputs'] = count($m['inputs']);
                    if ($vision) { $fill['vision'] = 1; $fill['unread'] = $vision['unread']; }
                    $fill['history'] = $cid ? lf_history_import($cid, lf_history_rows(lf_layout(data_dir() . "/$rel"), $m)) : 0; } // 양식에 적힌 지난 점검 이력을 그 고객의 이력 대장에 넣음 (같은 날짜 줄이 있으면 건너뜀)
                upd('mrs_form', $fd, $id); }
            catch (Throwable $e) { error_log('MRS 양식 읽기: ' . $e->getMessage()); $warn = '올린 파일의 칸을 읽지 못해 MRS 모양으로 다시 그리는 방식으로 등록했습니다.'; } }
        upd('mrs_form', ['fill_mode' => $mode], $id);
    }
    audit('form.create', $name, $src ? "원본 $src" . (!empty($vision) ? ' (AI 로 스캔·사진 읽음)' : ($model ? ' (AI)' : '')) . ($fill ? ' (원본 그대로 채우기)' : '') : '기본 설계');
    out(form_out(form_get($id), true) + ['fill' => $fill, 'warning' => $warn, 'deep_pending' => !empty($deep), 'ai_notes' => !empty($first) ? ['changes' => $first['changes'], 'not_done' => $first['not_done']] : null]);
});
/* 깊은 AI 분석 (양식 등록 창·편집 화면): step = analyze(원본 구조 분석) → build(설계 만들기) → verify(원본과 대조해 보완). 단계마다 한 번씩 부릅니다 */
route('POST', 'forms/(\d+)/ai-deep', function ($id) use ($in) {
    need('template.manage'); @set_time_limit(320); $f = form_get($id); $step = (string)($in['step'] ?? '');
    if (!$f['source_path'] || !is_file($src = data_dir() . '/' . $f['source_path'])) fail('원본 양식 파일이 없어 분석할 수 없습니다. 샘플 파일을 올려 새로 만드세요.');
    if (!conf('anthropic_key')) fail('AI 키가 설정되지 않았습니다. [시스템 설정 › Claude AI]에서 키를 넣어 주세요.');
    if (!form_ai_allowed($f['customer_id'])) fail('이 고객은 외부 AI 사용이 꺼져 있습니다.');
    $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION)); $text = (string)$f['source_text']; $hint = s($in['hint'] ?? '', 500);
    $D = jd($f['ai_analysis'] ?? '', []); if (!is_array($D)) $D = [];
    $log = function ($model, $r = null) use (&$D, $step) { $D['steps'][$step] = ['at' => substr(now(), 0, 16), 'model' => $model, 'changes' => $r['changes'] ?? [], 'not_done' => $r['not_done'] ?? []]; };
    try {
        if ($step === 'analyze') {
            [$an, $model] = fb_ai_analyze($text, $src, $ext, $hint); $D = ['analysis' => $an, 'hint' => $hint, 'steps' => []]; $log($model);
            upd('mrs_form', ['ai_analysis' => je($D), 'updated_at' => now()], $id);
        } elseif ($step === 'build' || $step === 'verify') {
            if (empty($D['analysis'])) fail('먼저 원본 구조 분석을 해야 합니다.');
            if ($step === 'build') [$r, $model] = fb_ai_build($D['analysis'], $text, $src, $ext, $hint ?: ($D['hint'] ?? ''));
            else [$r, $model] = fb_ai_verify($D['analysis'], fb_clean(jd($f['spec'], [])), $text, $src, $ext);
            $spec = fb_inputs_from_analysis($r['spec'], $D['analysis']); $log($model, $r);
            form_save_spec($f, $spec, $step === 'build' ? 'AI 깊은 분석: 설계 만들기' : 'AI 깊은 분석: 원본 대조 보완', $model);
            $d = ['ai_analysis' => je($D)];
            if ($step === 'build' && (int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=?", [$id]) === 0) { // 아직 안 쓴 양식이면 제목·종류도 분석 결과로
                if ($f['report_type'] === '' && $D['analysis']['report_type'] !== '') $d['report_type'] = $D['analysis']['report_type'];
                if (preg_match('/^(점검 보고서|정기점검 보고서)?$/u', (string)$f['name']) || $f['name'] === pathinfo((string)$f['source_name'], PATHINFO_FILENAME)) $d['name'] = mb_substr(trim(($f['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) . ' ' : '') . $spec['title']), 0, 200);
            }
            upd('mrs_form', $d, $id);
        } else fail('알 수 없는 단계입니다.');
    } catch (Throwable $e) { fail('AI 분석 실패 (' . ['analyze' => '구조 분석', 'build' => '설계 만들기', 'verify' => '원본 대조'][$step] . '): ' . $e->getMessage()); }
    audit('form.ai_deep', $f['name'], $step . ' · ' . ($D['steps'][$step]['model'] ?? ''));
    out(form_out(form_get($id), true));
});
route('PUT', 'forms/(\d+)', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $d = ['updated_at' => now()];
    if (isset($in['name'])) { $d['name'] = s($in['name'], 200); if ($d['name'] === '') fail('양식 이름을 입력하세요.'); }
    if (array_key_exists('customer_id', $in)) {
        $d['customer_id'] = (int)$in['customer_id'] ?: null;
        if ($d['customer_id'] && !one("SELECT id FROM mrs_customer WHERE id=?", [$d['customer_id']])) fail('고객을 찾을 수 없습니다.', 404);
        if ($d['customer_id'] && val("SELECT COUNT(*) FROM mrs_customer_form WHERE form_id=? AND customer_id<>?", [$id, $d['customer_id']])) fail('다른 고객이 이 양식을 쓰고 있어 한 고객 전용으로 바꿀 수 없습니다. 먼저 그 고객의 양식 선택을 푸세요.');
    }
    if (isset($in['report_type'])) $d['report_type'] = isset(REPORT_TYPES[$in['report_type']]) ? $in['report_type'] : '';
    upd('mrs_form', $d, $id);
    if (isset($in['spec'])) {
        if (!is_array($in['spec'])) fail('양식 설계 형식이 올바르지 않습니다.');
        $ai = null; if (!empty($in['ai']['cmd'])) { $L = function ($v) { return array_map(function ($x) { return mb_substr((string)$x, 0, 300); }, array_slice((array)$v, 0, 12)); };
            $ai = ['cmd' => s($in['ai']['cmd'], 2000), 'changes' => $L($in['ai']['changes'] ?? []), 'not_done' => $L($in['ai']['not_done'] ?? [])]; }
        form_save_spec(form_get($id), $in['spec'], s($in['note'] ?? '', 200) ?: ($ai ? 'AI: ' . mb_substr($ai['cmd'], 0, 120) : '직접 수정'), $ai ? s($in['ai']['model'] ?? '', 60) : null, $ai);
    }
    audit('form.update', $d['name'] ?? $f['name']); out(form_out(form_get($id), true));
});
route('POST', 'forms/(\d+)/ai-edit', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $cmd = s($in['instruction'] ?? '', 2000); if ($cmd === '') fail('AI 에게 시킬 수정 내용을 적어 주세요.');
    if (!ai_key()) fail('AI 키가 설정되지 않아 AI 명령을 쓸 수 없습니다. 설정 → AI 에서 키를 넣거나, 설계를 직접 고치세요.');
    if (!form_ai_allowed($f['customer_id'])) fail('이 고객은 외부 AI 사용이 꺼져 있습니다.');
    // 바로 저장하지 않고 제안만 돌려줍니다. 화면에서 전/후를 비교하고 [적용]하면 PUT 으로 저장 (대화 기록에 남음)
    $base = is_array($in['spec'] ?? null) ? fb_clean($in['spec']) : fb_clean(jd($f['spec'], []));
    try { [$r, $model] = fb_ai_edit($base, $cmd, (string)$f['source_text'], $f['source_path'] ? data_dir() . '/' . $f['source_path'] : '', form_chat($f)); } catch (Throwable $e) { fail('AI 수정 실패: ' . $e->getMessage()); }
    unset($r['spec']['company']); if (isset($base['company'])) $r['spec']['company'] = $base['company']; // 제출 회사·로고는 AI 가 바꾸지 않습니다
    audit('form.ai_edit', $f['name'], mb_substr($cmd, 0, 200));
    out($r + ['model' => $model, 'outline' => fb_outline($r['spec'])]);
});
route('POST', 'forms/(\d+)/restore', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $h = array_reverse(jd($f['history'], [])); $i = (int)($in['index'] ?? -1);
    if (!isset($h[$i]['spec'])) fail('되돌릴 기록이 없습니다.');
    form_save_spec($f, $h[$i]['spec'], '되돌리기: ' . ($h[$i]['at'] ?? '')); audit('form.restore', $f['name'], $h[$i]['at'] ?? ''); out(form_out(form_get($id), true));
});
route('POST', 'forms/(\d+)/copy', function ($id) use ($in) {
    $u = need('template.manage'); $f = form_get($id); $to = (int)($in['customer_id'] ?? 0); // customer_id 를 주면 그 고객 양식으로 복사 (공용 양식 가져오기)
    if ($to) { if (!one("SELECT id FROM mrs_customer WHERE id=?", [$to])) fail('고객을 찾을 수 없습니다.', 404); if ($f['customer_id'] && (int)$f['customer_id'] !== $to) fail('다른 고객 전용 양식은 가져올 수 없습니다.'); $f['customer_id'] = $to; }
    $rel = null; if ($f['source_path'] && is_file($sp = data_dir() . '/' . $f['source_path'])) { $rel = 'forms/' . bin2hex(random_bytes(12)) . '.' . strtolower(pathinfo($sp, PATHINFO_EXTENSION)); if (!@copy($sp, data_dir() . "/$rel")) $rel = null; } // 원본 파일도 함께 (원본 그대로 채우기에 필요)
    $nid = ins('mrs_form', ['name' => mb_substr($f['name'] . ' (복사)', 0, 200), 'customer_id' => $f['customer_id'], 'report_type' => $f['report_type'], 'source_name' => $f['source_name'], 'source_path' => $rel, 'source_text' => $f['source_text'],
        'fill_mode' => $rel ? ($f['fill_mode'] ?? null) : null, 'fill_map' => $rel ? ($f['fill_map'] ?? null) : null, 'spec' => $f['spec'], 'history' => '[]', 'ai_model' => $f['ai_model'], 'status' => 'active', 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    audit('form.copy', $f['name']); out(form_out(form_get($nid), true));
});
/* 삭제: 이미 이 양식으로 만든 보고서가 있으면 기록은 남기고(다시 생성 가능) 목록에서만 숨깁니다. 고객 선택은 표준 양식으로 되돌립니다 */
route('DELETE', 'forms/(\d+)', function ($id) {
    $u = need('template.manage'); $f = form_get($id);
    foreach (all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form GROUP BY customer_id, report_type)") as $s)
        if ((int)$s['form_id'] === (int)$id) ins('mrs_customer_form', ['customer_id' => $s['customer_id'], 'report_type' => $s['report_type'], 'form_id' => null, 'note' => '양식 삭제: ' . mb_substr($f['name'], 0, 200), 'selected_by' => $u['id'], 'selected_at' => now()]);
    if ((int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=?", [$id])) upd('mrs_form', ['status' => 'deleted', 'updated_at' => now()], $id);
    else { if ($f['source_path'] && !(int)val("SELECT COUNT(*) FROM mrs_form WHERE source_path=? AND id<>?", [$f['source_path'], $id])) @unlink(data_dir() . '/' . $f['source_path']); q("DELETE FROM mrs_form WHERE id=?", [$id]); } // 원본 파일은 변형본·원본 모양 양식이 함께 쓰므로 마지막 하나를 지울 때만
    audit('form.delete', $f['name']); out(['ok' => true]);
});
/* 제출 회사 로고: 올리면 파일 이름을 돌려주고, 화면이 설계(spec.company.logo)에 넣어 저장합니다 */
route('POST', 'forms/logo', function () {
    need('template.manage'); $rel = store_image(upload_list('file')[0] ?? null, 'forms/logos', 'logo', 900, 300);
    audit('form.logo', basename($rel)); out(['logo' => basename($rel)]);
});
route('GET', 'forms/logo/([\w\-]+\.(?:png|jpg))', function ($name) {
    need_login(); $p = fb_logo_path($name); if (!$p) fail('로고 파일이 없습니다.', 404);
    send_file($p, $name, substr($p, -4) === '.jpg' ? 'image/jpeg' : 'image/png', true);
});
/* ===== 원본 그대로 채우기: 올린 양식 파일의 칸에 값만 넣음 (api/inc/form_fill.php) ===== */
route('GET', 'forms/(\d+)/fill', function ($id) { need('report.view'); out(ff_out(form_get($id))); });
route('PUT', 'forms/(\d+)/fill', function ($id) use ($in) {
    need('template.manage'); $f = form_get($id); $d = ['updated_by' => me()['id'], 'updated_at' => now()]; $note = [];
    if (isset($in['mode'])) { if ($in['mode'] !== 'rebuild' && !ff_src($f)) fail('원본 양식 파일(PPT·엑셀·워드·PDF)이 없어 원본 그대로 채울 수 없습니다. 파일을 올려 양식을 새로 만드세요.'); $d['fill_mode'] = $in['mode'] === 'rebuild' ? 'rebuild' : 'original'; $note[] = $d['fill_mode'] === 'original' ? '원본 그대로 채우기' : 'MRS 모양으로 다시 그리기'; }
    if (isset($in['map'])) { if (!is_array($in['map'])) fail('채울 칸 형식이 올바르지 않습니다.'); $in['map']['lf'] = (array)((jd($f['fill_map'] ?? '', []))['lf'] ?? []); $in['map']['up'] = FF_MAP_UP; /* 화면에서 고친 표는 다시 올리지 않음 */ $m = ff_clean($in['map']); $d['fill_map'] = je($m); /* 쪽 묶음·견본 값은 화면에서 고치지 않으므로 저장된 것을 그대로 */ $d['spec'] = je(fb_clean(ff_spec_inputs(fb_clean(jd($f['spec'], [])), $m))); $note[] = '채울 칸 ' . count($m['cells']) . '곳 · 목록 표 ' . count($m['rows']) . '개'; }
    upd('mrs_form', $d, $id); audit('form.fill', $f['name'], implode(' · ', $note)); out(ff_out(form_get($id)));
});
route('POST', 'forms/(\d+)/fill/guess', function ($id) { // 채울 칸을 규칙으로 다시 찾음 (직접 고친 내용은 지워짐)
    need('template.manage'); $f = form_get($id); $s = ff_src($f); if (!$s) fail('원본 양식 파일(PPT·엑셀·워드·PDF)이 없습니다.');
    try { $m = ff_guess_src($s, $f['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) : '', (string)$f['report_type']); } catch (Throwable $e) { fail('양식 파일을 읽을 수 없습니다: ' . $e->getMessage()); }
    upd('mrs_form', (in_array($s[1], LF_EXT, true) ? ['spec' => je(lf_spec_merge(fb_clean(jd($f['spec'], [])), $m))] : []) + ['fill_map' => je(ff_clean($m)), 'updated_by' => me()['id'], 'updated_at' => now()], $id); audit('form.fill_guess', $f['name']); out(ff_out(form_get($id)));
});
/* MRS 디자인 변형본 (2026-12-11 "원본모양 그대로는 유지하고 MRS기존 디자인으로 변형을 추가 하는것을 선택", "변형할 경우 AI의견", "둘다 양식선택에서 보이게")
   원본 모양 양식은 그대로 두고, 같은 원본 파일로 내용(쪽·섹션·표·항목)은 그대로 MRS 표준 디자인으로 다시 그린 양식을 하나 더 만듭니다. 변형에 대한 AI 의견을 붙입니다 */
const FORM_VARIANT_HINT = "이 양식은 원본 모양 양식과 따로 'MRS 기존 디자인 변형본'으로 만듭니다. 내용(쪽 구성·섹션 순서·표의 행과 열·항목 이름·체크 항목)은 하나도 빼거나 보태지 말고, 디자인만 MRS 표준 보고서 디자인으로 바꿉니다. changes 에는 디자인이 어떻게 바뀌었는지와 엔지니어가 확인할 점, 더 읽기 좋은 배치 제안을 적고, not_done 에는 MRS 디자인으로 옮기지 못한 원본 요소(병합 칸·로고·색 등)와 대신 한 것을 적습니다.";
function form_layout_text($L, $map = [], $pages = null, $eq = false) { // 배치 → fb_guess 가 읽는 글 (표는 <표> | 칸 |). 원본 모양 양식이 값을 넣던 칸은 그 치환자로, 그 밖의 값 칸(다른 고객의 예시 값)은 비움 (사실만). $eq = 장비 반복 쪽 (eq.in.* 칸도 살림)
    $cells = (array)($map['cells'] ?? []); $o = []; $listRow = []; foreach ((array)($map['rows'] ?? []) as $rule) for ($r = $rule['row']; $r <= $rule['end']; $r++) $listRow[$rule['tbl'] . '.' . $r] = 1; // 목록 표의 견본 줄 (다른 고객 값)
    $ok = function ($t) use ($eq) { return is_string($t) && preg_match('/\{\{/', $t) && !preg_match($eq ? '/\{\{\s*(in\.|row\.|eq\d+_(lv|st|chk|box)\.)/' : '/\{\{\s*(eq\.|in\.|row\.|eq\d+_(lv|st|chk|box)\.)/', $t); };
    foreach (lf_blocks($L) as $b) { $pn = (int)substr(strtok($b['id'], '.'), 1); if ($pages !== null && !in_array($pn, $pages, true)) continue;
        if ($b['kind'] === 'p') { if (!empty($b['fix']) && ($o || $pn > 1)) continue; $t = $cells[$b['id']] ?? null; $o[] = $ok($t) ? $t : $b['text']; continue; }
        $o[] = '<표>'; foreach ($b['rows'] as $r) { $row = []; if (isset($listRow[$b['id'] . '.' . $r['r']])) { $o[] = '| ' . implode(' | ', array_fill(0, count($r['cells']), '')) . ' |'; continue; }
            foreach ($r['cells'] as $c) { while (count($row) < $c['k']) $row[] = ''; $t = $cells[$c['id']] ?? null; $row[] = $ok($t) ? $t : ($c['lab'] || array_key_exists($c['id'], $cells) === false && $c['text'] !== '' && !preg_match('/\d/', $c['text']) ? str_replace("\n", ' ', $c['text']) : ''); }
            $o[] = '| ' . implode(' | ', $row) . ' |'; }
        $o[] = '</표>'; }
    return implode("\n", $o);
}
/* 규칙으로 만드는 변형본 설계: 표지·이력 쪽 + 장비 한 대분 쪽을 [장비별 반복]으로, 원본 모양 양식의 작성 시 입력 칸을 그대로 이어받음 */
function form_variant_rule($L, $map, $f, $cn) {
    $pg = $map['lf']['pg'] ?? null; $sub = function ($t) use ($cn) { return $cn !== '' ? str_replace($cn, '{{customer_name}}', $t) : $t; };
    if (!$pg || empty($pg['n'])) { $t = $sub(form_layout_text($L, $map)); return [$t !== '' ? fb_guess($t) : fb_default_spec($f['name']), $t]; }
    $pre = $sub(form_layout_text($L, $map, $pg['s'] > 1 ? range(1, $pg['s'] - 1) : [])); $tm = $sub(form_layout_text($L, $map, range($pg['s'], $pg['s'] + $pg['n'] - 1), true));
    $A = $pre !== '' ? fb_guess($pre) : ['title' => $f['name'], 'sections' => []]; $B = fb_guess($tm, $A['title'] ?: $f['name']);
    $eqs = json_decode(preg_replace('/\{\{\s*eq1_(\w+)\s*\}\}/', '{{eq.$1}}', json_encode($B['sections'], JSON_UNESCAPED_UNICODE)), true) ?: [];
    $tail = function ($x) { return $x['type'] === 'signature' || $x['type'] === 'text' && preg_match('/\{\{(diagnosis|final_comment)\}\}/', (string)($x['text'] ?? '')); }; // 진단 의견·최종 Comment·서명은 끝에 한 번만
    $end = array_values(array_filter($A['sections'], $tail)) ?: array_values(array_filter($eqs, $tail)); $not = function ($x) use ($tail) { return !$tail($x); };
    $spec = ['title' => $A['title'] ?: $f['name'], 'sections' => array_merge(array_values(array_filter($A['sections'], $not)), [['type' => 'eq_start']], array_values(array_filter($eqs, $not)), [['type' => 'eq_end']], $end)];
    foreach ($spec['sections'] as $i => $x) if ($x['type'] === 'table' && empty($x['repeat']) && ($c = implode(' ', (array)($x['columns'] ?? []))) && preg_match('/일자|날짜|점검일|작업일/u', $c) && preg_match('/작업\s*자|점검\s*자|엔지니어|담당/u', $c)) $spec['sections'][$i]['history'] = true; // 점검 이력 표는 이력 대장에서
    $orig = fb_clean(jd($f['spec'], [])); if (!empty($orig['inputs'])) $spec['inputs'] = $orig['inputs'];
    return [$spec, $pre . "\n" . $tm];
}
function form_variant_make($f) {
    if (!empty($f['variant_of'])) fail('이미 MRS 디자인 변형본입니다. 원본 모양 양식에서 만들어 주세요.');
    $p = (string)$f['source_path']; $src = $p !== '' ? data_dir() . "/$p" : ''; if ($src === '' || !is_file($src)) fail('원본 양식 파일이 없어 변형본을 만들 수 없습니다.');
    $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION)); $text = (string)$f['source_text'];
    $cn = $f['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) : ''; $rule = null;
    if (in_array($ext, LF_EXT, true) && lf_can($src)) { try { $rule = form_variant_rule(lf_layout($src), ff_map($f), $f, $cn); if ($text === '') $text = $rule[1]; } catch (Throwable $e) { $rule = null; } } // PDF·스캔·사진: 읽어 둔 배치로 (규칙으로 만들 때)
    if ($cn !== '') $text = str_replace($cn, '{{customer_name}}', $text);
    $note = ['by' => 'rule', 'changes' => [], 'not_done' => [], 'why' => '', 'at' => substr(now(), 0, 16)]; $model = null; $spec = null;
    if (!form_ai_allowed($f['customer_id'])) $note['why'] = conf('anthropic_key') ? '이 고객은 AI 사용이 꺼져 있어 AI 의견 없이 규칙으로 만들었습니다.' : 'AI 키가 없어 AI 의견 없이 규칙으로 만들었습니다.';
    else { @set_time_limit(320);
        try { [$spec, $model, $r] = fb_ai_from_source($text, $src, $ext, FORM_VARIANT_HINT); $note = ['by' => 'ai', 'changes' => array_values(array_slice((array)($r['changes'] ?? []), 0, 30)), 'not_done' => array_values(array_slice((array)($r['not_done'] ?? []), 0, 30)), 'why' => '', 'model' => $model, 'at' => substr(now(), 0, 16)]; }
        catch (Throwable $e) { $spec = null; $note['why'] = 'AI 로 만들지 못해 규칙으로 만들었습니다: ' . $e->getMessage(); } }
    if (!$spec) $spec = $rule ? $rule[0] : ($text !== '' ? fb_guess($text) : fb_default_spec($f['name']));
    $spec = fb_clean($spec); $u = me(); $name = mb_substr(preg_replace('/\s*\(MRS 디자인\)$/u', '', $f['name']) . ' (MRS 디자인)', 0, 200);
    $id = ins('mrs_form', ['name' => $name, 'customer_id' => $f['customer_id'], 'report_type' => $f['report_type'] ?? '', 'source_name' => $f['source_name'], 'source_path' => $p, 'source_text' => $text, 'spec' => je($spec),
        'history' => je([['at' => substr(now(), 0, 16), 'by' => $u['full_name'] ?? '', 'note' => 'MRS 디자인 변형본 만듦 (원본 모양 양식: ' . $f['name'] . ')', 'spec' => $spec] + ($note['by'] === 'ai' ? ['ai' => ['cmd' => 'MRS 기존 디자인으로 변형 (내용은 그대로)', 'changes' => $note['changes'], 'not_done' => $note['not_done']]] : [])]),
        'ai_model' => $model, 'status' => 'active', 'fill_mode' => 'rebuild', 'variant_of' => (int)$f['id'], 'ai_note' => je($note), 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    audit('form.variant', $name, '원본 모양 양식 #' . $f['id'] . ($note['by'] === 'ai' ? ' (AI 의견)' : ' (규칙)'));
    return form_get($id);
}
route('POST', 'forms/(\d+)/variant', function ($id) { need('template.manage'); $v = form_variant_make(form_get($id)); out(form_out($v, true)); });
route('POST', 'forms/(\d+)/vision', function ($id) { // 스캔·사진 양식을 AI 로 (다시) 읽어 원본 모양 배치를 만듦. 채울 칸도 새로 찾음 (직접 고친 내용은 지워짐)
    need('template.manage'); $f = form_get($id); $p = (string)$f['source_path']; $src = data_dir() . "/$p"; $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
    if ($p === '' || !is_file($src)) fail('원본 양식 파일이 없습니다.');
    if (!vf_can_read($src, $ext)) fail('스캔·사진 양식(글자 정보가 없는 PDF, PNG·JPG)만 AI 로 읽습니다.');
    if (!conf('anthropic_key')) fail('AI 키가 설정되지 않았습니다. [시스템 설정 › Claude AI]에서 키를 넣어 주세요.');
    if (!form_ai_allowed($f['customer_id'])) fail('이 고객은 외부 AI 사용이 꺼져 있습니다.');
    try { $L = vf_read($src, $ext); } catch (Throwable $e) { fail('AI 로 양식을 읽지 못했습니다: ' . $e->getMessage()); }
    $cn = $f['customer_id'] ? (string)val("SELECT name FROM mrs_customer WHERE id=?", [$f['customer_id']]) : ''; $m = lf_guess($L, $cn, (string)$f['report_type']) + ['up' => FF_MAP_UP];
    upd('mrs_form', ['fill_map' => je(ff_clean($m)), 'spec' => je(lf_spec($f['name'], $m)), 'fill_mode' => 'original', 'ai_model' => $L['model'] ?: $f['ai_model'], 'updated_by' => me()['id'], 'updated_at' => now()], $id);
    audit('form.vision', $f['name'], count($L['pages']) . '쪽 · 읽지 못한 곳 ' . count($L['unread']));
    out(ff_out(form_get($id)));
});
/* 원본 모양 양식의 쪽 그림(SVG, 예시 값으로 채움): 목록·고르기·편집 화면 썸네일용 */
route('GET', 'forms/(\d+)/page', function ($id) {
    need('report.view'); $f = form_get($id); $s = ff_src($f); if (!$s || ff_mode($f) !== 'original' || !in_array($s[1], LF_EXT, true)) fail('원본 모양 양식이 아닙니다.', 404);
    try { $L = lf_fill(lf_layout($s[0]), ff_map($f), fb_blank_ctx(), fb_clean(jd($f['spec'], [])))[0]; } catch (Throwable $e) { fail('양식 그림을 만들 수 없습니다: ' . $e->getMessage()); }
    $n = max(1, min(count($L['pages']), (int)g('n', '1'))); $svg = lf_svg($L, $n - 1);
    if (ob_get_level()) ob_end_clean(); header('Content-Type: image/svg+xml; charset=utf-8'); header('Cache-Control: private, max-age=300'); header('X-Pages: ' . count($L['pages'])); echo $svg; exit;
});
route('GET', 'forms/(\d+)/fill/preview', function ($id) { // 예시 내용으로 채운 원본 양식을 바로 내려받기
    need('report.view'); $f = form_get($id); $s = ff_src($f); if (!$s) fail('원본 양식 파일(PPT·엑셀·워드·PDF)이 없습니다.', 404);
    $lf = in_array($s[1], LF_EXT, true); $fmt = $lf ? (in_array(g('fmt', ''), ['pptx', 'xlsx'], true) ? g('fmt', '') : 'pdf') : $s[1]; // PDF·스캔·사진 양식은 PPT·엑셀·PDF 로 받아 볼 수 있음
    $dir = data_dir() . '/tmp'; if (!is_dir($dir)) mkdir($dir, 0755, true); protect_dir($dir); $p = "$dir/ff_" . bin2hex(random_bytes(8)) . '.' . $fmt;
    $pctx = g('sample', '') === '1' ? fb_sample_ctx() : fb_blank_ctx(); // 기본은 빈 양식(원본 모양에 값 칸은 빈칸), sample=1 이면 예시 값
    try { if ($lf) { $L = lf_fill(lf_layout($s[0]), ff_map($f), $pctx, fb_clean(jd($f['spec'], [])))[0]; if ($fmt === 'pptx') lf_pptx($L, $p, $f['name']); elseif ($fmt === 'xlsx') lf_xlsx($L, $p, $f['name']); else lf_pdf($L, $p, $f['name']); }
        else ff_fill($s[0], $s[1], ff_map($f), $pctx, $p, fb_clean(jd($f['spec'], []))); } catch (Throwable $e) { @unlink($p); fail('미리보기를 만들 수 없습니다: ' . $e->getMessage()); }
    register_shutdown_function(function () use ($p) { @unlink($p); });
    send_file($p, safe_stem($f['name']) . '_원본양식_' . (g('sample', '') === '1' ? '예시' : '빈양식') . '.' . $fmt, $fmt === 'pdf' ? 'application/pdf' : 'application/octet-stream', $fmt === 'pdf' && g('inline', '') === '1'); // inline=1: 화면 안에서 PDF 로 바로 보기
});
route('GET', 'forms/(\d+)/source', function ($id) { need('report.view'); $f = form_get($id); if (!$f['source_path']) fail('원본 파일이 없습니다.', 404); send_file(data_dir() . '/' . $f['source_path'], $f['source_name'] ?: 'form'); });
/* 미리보기: 예시 보고서 내용으로 PPT·엑셀·PDF 를 만들어 바로 내려받기 (저장 전 설계는 POST 로 보내 미리 볼 수 있음) */
function form_preview($spec, $fmt, $name) {
    if (!in_array($fmt, ['pptx', 'xlsx', 'pdf'], true)) fail('형식은 pptx, xlsx, pdf 중 하나입니다.');
    $spec = fb_clean($spec); $dir = data_dir() . '/tmp'; if (!is_dir($dir)) mkdir($dir, 0755, true); protect_dir($dir);
    foreach (glob("$dir/fp_*") ?: [] as $old) if (filemtime($old) < time() - 3600) @unlink($old);
    $p = "$dir/fp_" . bin2hex(random_bytes(8)) . ".$fmt"; $ctx = fb_sample_ctx();
    if ($fmt === 'pptx') fb_build_pptx($spec, $ctx, $p); elseif ($fmt === 'xlsx') fb_build_xlsx($spec, $ctx, $p); else fb_build_pdf($spec, $ctx, $p);
    register_shutdown_function(function () use ($p) { @unlink($p); });
    send_file($p, safe_stem($name ?: $spec['title']) . "_미리보기.$fmt", $fmt === 'pdf' ? 'application/pdf' : 'application/octet-stream', $fmt === 'pdf');
}
route('GET', 'forms/(\d+)/preview', function ($id) { need('report.view'); $f = form_get($id); form_preview(jd($f['spec'], []), g('fmt', 'pdf'), $f['name']); });
route('POST', 'forms/preview', function () use ($in) { need('report.view'); form_preview((array)($in['spec'] ?? []), (string)($in['fmt'] ?? 'pdf'), s($in['name'] ?? '', 100)); });

/* 고객별 양식 선택: 고른 시점 이후 새로 만드는 보고서부터 그 양식으로 작성 (이미 만든 보고서는 그대로) */
function form_sel_out($s) {
    return ['customer_id' => (int)$s['customer_id'], 'report_type' => $s['report_type'] ?: '', 'form_id' => $s['form_id'] === null ? null : (int)$s['form_id'],
        'form_name' => $s['form_id'] ? (string)val("SELECT name FROM mrs_form WHERE id=?", [$s['form_id']]) : '', 'form_deleted' => $s['form_id'] && val("SELECT status FROM mrs_form WHERE id=?", [$s['form_id']]) === 'deleted',
        'note' => $s['note'] ?: '', 'selected_at' => substr((string)$s['selected_at'], 0, 16), 'selected_by' => (string)val("SELECT full_name FROM mrs_user WHERE id=?", [(int)$s['selected_by']]),
        'reports_since' => $s['form_id'] ? (int)val("SELECT COUNT(*) FROM mrs_report WHERE customer_id=? AND form_id=? AND created_at>=?", [$s['customer_id'], $s['form_id'], $s['selected_at']]) : 0];
}
route('GET', 'form-selections', function () {
    need('report.view');
    $cur = all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form GROUP BY customer_id, report_type) ORDER BY selected_at DESC");
    $names = []; foreach (all("SELECT id, name FROM mrs_customer") as $c) $names[$c['id']] = $c['name'];
    $rows = []; foreach ($cur as $s) if (isset($names[$s['customer_id']])) $rows[] = form_sel_out($s) + ['customer_name' => $names[$s['customer_id']]];
    out(['current' => $rows, 'customers' => count($names), 'with_form' => count(array_unique(array_column(array_filter($rows, function ($r) { return $r['form_id']; }), 'customer_id')))]);
});
route('GET', 'customers/(\d+)/forms', function ($cid) {
    need('report.view'); customer_out($cid);
    out(['current' => array_map('form_sel_out', all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form WHERE customer_id=? GROUP BY report_type)", [$cid])),
        'history' => array_map('form_sel_out', all("SELECT * FROM mrs_customer_form WHERE customer_id=? ORDER BY id DESC LIMIT 50", [$cid]))]);
});
route('POST', 'customers/(\d+)/forms', function ($cid) use ($in) {
    $u = need('customer.edit'); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $type = s($in['report_type'] ?? '', 30); if ($type !== '' && !isset(REPORT_TYPES[$type])) fail('알 수 없는 보고서 종류입니다.');
    $fid = (int)($in['form_id'] ?? 0) ?: null; if ($fid) { $f = form_get($fid); if ($f['customer_id'] && (int)$f['customer_id'] !== (int)$cid) fail('다른 고객 전용 양식입니다.'); }
    ins('mrs_customer_form', ['customer_id' => (int)$cid, 'report_type' => $type, 'form_id' => $fid, 'note' => s($in['note'] ?? '', 300), 'selected_by' => $u['id'], 'selected_at' => now()]);
    audit('form.select', $c['name'], ($fid ? $f['name'] : '표준 양식') . ' · ' . ($type ? REPORT_TYPES[$type] : '모든 보고서'));
    out(['ok' => true]);
});

/* ===== 서명받은 문서를 고객 양식으로 등록 =====
   서명이 끝난 보고서의 서명본(PDF) 또는 종이 서명 스캔을 원본 파일로 붙여 그 고객의 양식(mrs_form)을 만듭니다.
   MRS 가 만든 문서이므로 구성은 파일을 다시 읽지 않고 보고서의 구성 정보에서 그대로 가져옵니다:
   고객 양식으로 만든 보고서면 그 양식 설계를 복사하고, 표준 보고서면 포함 항목(켠 것·순서)을 양식 섹션으로 옮깁니다.
   값·서명 이미지·서명 일시는 양식에 넣지 않습니다(치환자·자동 표만). 만든 뒤 양식 편집 화면에서 칸·항목·순서를 고칠 수 있습니다 */
function report_sign_files($rid) { return all("SELECT * FROM mrs_report_file WHERE report_id=? AND kind IN ('signed','scan') ORDER BY kind='signed' DESC, id DESC", [$rid]); }
route('POST', 'reports/(\d+)/as-form', function ($id) use ($in) {
    $u = need('template.manage'); $r = report_get($id); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$r['customer_id']]);
    $files = report_sign_files($id); if (!$files) fail('고객 서명을 받은 문서(서명본 또는 종이 서명 스캔)가 있는 보고서만 양식으로 등록할 수 있습니다.');
    $fid = (int)($in['file_id'] ?? 0); $sf = $files[0]; if ($fid) { $sf = null; foreach ($files as $x) if ((int)$x['id'] === $fid) $sf = $x; if (!$sf) fail('서명 문서를 찾을 수 없습니다.', 404); }
    $src = data_dir() . '/' . $sf['stored_path']; if (!is_file($src)) fail('서명 문서 파일이 서버에 없습니다.', 404);
    $ext = strtolower($sf['file_format']); protect_dir(data_dir() . '/forms'); $rel = 'forms/' . bin2hex(random_bytes(12)) . ".$ext";
    if (!@copy($src, data_dir() . "/$rel")) fail('양식 원본을 저장할 수 없습니다.', 500);
    $text = ''; try { $text = fb_extract(data_dir() . "/$rel", $ext); } catch (Throwable $e) { $text = ''; }
    if ($c['name'] !== '') $text = str_replace($c['name'], '{{customer_name}}', $text);
    $skip = []; $base = null; $tl = REPORT_TYPES[$r['report_type']] ?? '점검 보고서';
    // base=standard: 고객 양식으로 만든 보고서라도 표준 보고서 구성에서 만듦 (서명받은 문서가 표준 보고서일 때)
    if (($in['base'] ?? '') !== 'standard' && $r['form_id'] && ($base = one("SELECT * FROM mrs_form WHERE id=?", [$r['form_id']]))) { $spec = fb_clean(jd($base['spec'], [])); $how = "고객 양식 '{$base['name']}' 설계 복사"; }
    else { $ctx = build_context($r); [$spec, $skip] = fb_spec_from_report($r['report_type'], $tl, inc_report_items($r, $ctx)); $how = '표준 보고서 구성(포함 항목·순서)에서 만듦'; }
    $name = s($in['name'] ?? '', 200); if ($name === '') $name = mb_substr($c['name'] . ' ' . $tl . ' (서명본 ' . report_no_disp($r) . ')', 0, 200);
    $nid = ins('mrs_form', ['name' => $name, 'customer_id' => (int)$c['id'], 'report_type' => $r['report_type'], 'source_name' => mb_substr('서명본 · ' . $sf['filename'], 0, 300), 'source_path' => $rel, 'source_text' => $text,
        'spec' => je($spec), 'history' => je([['at' => substr(now(), 0, 16), 'by' => $u['full_name'] ?? '', 'note' => '서명받은 문서에서 등록: ' . report_no_disp($r) . " · $how", 'spec' => $spec]]),
        'ai_model' => $base['ai_model'] ?? null, 'status' => 'active', 'created_by' => $u['id'], 'created_at' => now(), 'updated_by' => $u['id'], 'updated_at' => now()]);
    $applied = false;
    if (b($in['apply'] ?? false) && in_array('customer.edit', $u['perms'], true)) { // 이후 만드는 이 종류 보고서부터 이 양식으로 (기존 양식 지정 기록에 한 줄)
        ins('mrs_customer_form', ['customer_id' => (int)$c['id'], 'report_type' => $r['report_type'], 'form_id' => $nid, 'note' => mb_substr('서명본 ' . report_no_disp($r) . ' 에서 등록', 0, 300), 'selected_by' => $u['id'], 'selected_at' => now()]); $applied = true;
    }
    audit('form.from_signed', $name, report_no_disp($r) . ' · ' . $sf['filename']);
    out(['form' => form_out(form_get($nid)), 'how' => $how, 'not_carried' => $skip, 'applied' => $applied]);
});
/* ===== 고객 양식 보관함: 이 고객의 양식을 한곳에서 =====
   새 저장소를 만들지 않고 이미 있는 세 곳을 모아 보여 줍니다:
   forms = 고객 점검양식(mrs_form, 이 고객 것 + 공용), includes = 보고서·점검표 기본 구성(mrs_customer.include_sel), presets = 저장한 현장 점검표·빈 양식 구성(mrs_sheet_preset) */
route('GET', 'customers/(\d+)/form-box', function ($cid) {
    need('report.view'); $c = one("SELECT * FROM mrs_customer WHERE id=?", [$cid]); if (!$c) fail('고객을 찾을 수 없습니다.', 404);
    $cur = all("SELECT * FROM mrs_customer_form WHERE id IN (SELECT MAX(id) FROM mrs_customer_form WHERE customer_id=? GROUP BY report_type)", [$cid]);
    $forms = [];
    foreach (all("SELECT * FROM mrs_form WHERE status<>'deleted' AND (customer_id=? OR customer_id IS NULL) ORDER BY customer_id IS NULL, updated_at DESC, id DESC", [$cid]) as $f) {
        $ap = []; foreach ($cur as $s) if ((int)$s['form_id'] === (int)$f['id']) $ap[] = $s['report_type'] === '' ? '모든 보고서' : (REPORT_TYPES[$s['report_type']] ?? $s['report_type']);
        $forms[] = ['id' => (int)$f['id'], 'name' => $f['name'], 'shared' => $f['customer_id'] === null, 'report_type' => $f['report_type'] ?: '', 'type_label' => $f['report_type'] ? (REPORT_TYPES[$f['report_type']] ?? '') : '모든 보고서',
            'source_name' => $f['source_name'] ?: '', 'from_signed' => strncmp((string)$f['source_name'], '서명본 · ', strlen('서명본 · ')) === 0, 'ai' => (bool)$f['ai_model'],
            'created_at' => substr((string)$f['created_at'], 0, 10), 'updated_at' => substr((string)$f['updated_at'], 0, 16),
            'reports' => (int)val("SELECT COUNT(*) FROM mrs_report WHERE form_id=? AND customer_id=?", [$f['id'], $cid]), 'last_used' => substr((string)val("SELECT MAX(created_at) FROM mrs_report WHERE form_id=? AND customer_id=?", [$f['id'], $cid]), 0, 10),
            'applied' => $ap, 'sections' => count((array)(jd($f['spec'], [])['sections'] ?? []))];
    }
    $inc = []; $all = jd($c['include_sel'] ?? '', []);
    foreach (INC_TYPES as $t => $label) { if (!isset($all[$t])) continue; $sel = inc_sel_clean($all[$t]); $inc[] = ['type' => $t, 'label' => $label, 'on' => count($sel['on']), 'off' => count($sel['off'])]; }
    out(['forms' => $forms, 'includes' => $inc, 'presets' => sheet_presets($cid), 'customer' => ['id' => (int)$c['id'], 'name' => $c['name']]]);
});
