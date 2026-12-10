<?php
/* 고객 서명 페이지 HTML (sign.php). 로그인 없는 화면이라 앱 스크립트를 쓰지 않고 이 파일 하나로 그립니다. */
function sign_page($q, $r, $err, $token) {
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $vd = $r ? report_vendor($r) : null; $company = company_for($vd)['name']; $state = $q ? sign_req_state($q) : 'error';
    $eng = $r ? eng_for_vendor(engineer_of($r), $vd) : ['name' => '', 'title' => '', 'phone' => '', 'email' => ''];
    $engLine = trim($eng['name'] . ' ' . $eng['title']) . ($eng['phone'] ? ' · ' . $eng['phone'] : '') . ($eng['email'] ? ' · ' . $eng['email'] : '');
    $t = rawurlencode($token);
    $body = '';
    if ($state === 'error') {
        $body = "<section class='card msg'><div class='ico warn'>!</div><h2>링크를 열 수 없습니다</h2><p>" . $h($err) . "</p></section>";
    } elseif ($state === 'revoked' || $state === 'expired') {
        $why = $state === 'expired' ? '서명 링크 유효 기간(' . $h(substr($q['expires_at'], 0, 16)) . ')이 지났습니다.' : '이 서명 링크는 더 이상 쓸 수 없습니다. 보고서가 수정되었거나 새 링크가 발송되었을 수 있습니다.';
        $body = "<section class='card msg'><div class='ico warn'>!</div><h2>서명할 수 없는 링크입니다</h2><p>$why</p><p class='sub'>담당 엔지니어에게 새 링크를 요청해 주세요." . ($engLine ? '<br>' . $h($engLine) : '') . "</p></section>";
    } else {
        $no = report_no_disp($r); $cust = (string)val("SELECT name FROM mrs_customer WHERE id=?", [$r['customer_id']]);
        $eqn = (int)val("SELECT COUNT(*) FROM mrs_report_equipment WHERE report_id=?", [$r['id']]);
        $ov = $r['overall_status'] ?: ''; $ovl = $ov ? (STATUS_LONG[$ov] ?? '') : '';
        $date = $r['inspection_date'] ?: substr((string)$r['created_at'], 0, 10);
        $info = "<dl class='kv'><dt>보고서</dt><dd><b>" . $h($r['title']) . "</b></dd><dt>고객사</dt><dd>" . $h($cust) . "</dd><dt>보고서 번호</dt><dd class='mono'>" . $h($no) . "</dd>"
            . "<dt>" . ($r['report_type'] === 'workplan' ? '작성일' : '점검일') . "</dt><dd>" . $h($date) . "</dd><dt>대상 장비</dt><dd>{$eqn}대" . ($ovl && $r['report_type'] !== 'workplan' ? " · <span class='st st-$ov'>" . $h($ovl) . "</span>" : '') . "</dd>"
            . ($engLine ? "<dt>담당 엔지니어</dt><dd>" . $h($engLine) . "</dd>" : '') . "</dl>";
        if ($state === 'signed') {
            $canDl = $q['signed_file_id'] && strtotime($q['signed_at']) >= time() - 30 * 86400;
            $body = "<section class='card msg ok'><div class='ico ok'>✓</div><h2>서명이 완료되었습니다</h2><p>" . $h(trim($q['signed_name'] . ' ' . $q['signed_title'])) . " 님 · " . $h(substr($q['signed_at'], 0, 16)) . "</p>"
                . "<p class='sub'>서명이 들어간 최종 보고서가 담당자 메일로 발송되었습니다. 아래에서 바로 내려받아 보관하실 수도 있습니다.</p>"
                . ($canDl ? "<a class='btn primary' href='sign.php?t=$t&amp;f=1&amp;kind=signed&amp;dl=1'>서명본 PDF 내려받기</a>" : '')
                . "</section><section class='card'>$info</section>";
        } else {
            $exp = substr($q['expires_at'], 0, 16);
            $body = "<section class='card'><div class='eyebrow'>보고서 확인</div>$info
                <div class='doc-row'><a class='btn' href='sign.php?t=$t&amp;f=1' target='_blank' rel='noopener'>보고서 PDF 새 창으로 보기</a><a class='btn ghost' href='sign.php?t=$t&amp;f=1&amp;dl=1'>내려받기</a></div>
                <iframe class='pdf' src='sign.php?t=$t&amp;f=1#view=FitH' title='보고서 PDF'></iframe></section>
              <form class='card' id='sf' novalidate><div class='eyebrow'>서명</div>
                <div class='grid'><label>이름 <span class='req'>*</span><input id='nm' autocomplete='name' value='" . $h($q['signer_name']) . "' required></label><label>직책 · 부서<input id='tt' placeholder='예: 전산운영팀 과장'></label></div>
                <div class='pad-h'><span>아래 칸에 손가락이나 마우스로 서명해 주세요</span><button type='button' class='link' id='clr'>다시 쓰기</button></div>
                <div class='pad'><canvas id='cv' aria-label='서명 입력 칸'></canvas><span class='ph' id='ph'>여기에 서명</span></div>
                <label class='agree'><input type='checkbox' id='ag'> 위 보고서 내용을 확인했으며, 이에 서명합니다.</label>
                <button class='btn primary big' id='go' type='submit'>서명 완료</button>
                <p class='note'>서명 시각과 접속 IP, 원본 보고서 정보가 함께 기록됩니다. 링크 유효 기간: " . $h($exp) . " 까지 · 한 번만 서명할 수 있습니다.</p>
                <p class='err' id='er' role='alert'></p></form>";
        }
    }
    if (ob_get_level()) ob_clean();
    http_response_code($state === 'error' ? 404 : 200);
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex, nofollow');
    echo "<!doctype html><html lang='ko'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width, initial-scale=1, viewport-fit=cover'><meta name='robots' content='noindex,nofollow'>
<title>보고서 확인 및 서명 · " . $h($company) . "</title><link rel='icon' href='assets/icons/mrs-32.png'>
<link rel='stylesheet' href='https://cdn.jsdelivr.net/gh/orioncactus/pretendard@v1.3.9/dist/web/variable/pretendardvariable-dynamic-subset.min.css'>
<style>
:root{--blue:#1969a5;--navy:#0b2e4f;--ink:#111c2a;--text:#273444;--muted:#667385;--line:#e2e8f0;--bg:#f3f6fa;--ok:#1e7a4f;--warn:#9a5b00;--red:#b42318}
*{box-sizing:border-box}body{margin:0;font-family:Pretendard,'Malgun Gothic','Apple SD Gothic Neo',system-ui,sans-serif;background:var(--bg);color:var(--text);font-size:15px;line-height:1.6;-webkit-font-smoothing:antialiased}
header{background:var(--navy);color:#fff;padding:18px 20px 54px}header .in{max-width:760px;margin:0 auto;display:flex;align-items:center;gap:12px}
header .logo{background:#fff;border-radius:8px;padding:6px 10px;display:flex}header .logo img{height:16px;display:block}header h1{font-size:17px;margin:0;font-weight:700;letter-spacing:-.01em}
main{max-width:760px;margin:-38px auto 40px;padding:0 16px;display:grid;gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:22px;box-shadow:0 1px 2px rgba(11,46,79,.05),0 8px 24px rgba(11,46,79,.05)}
.eyebrow{font-size:12px;font-weight:700;color:var(--blue);letter-spacing:.04em;margin-bottom:12px}
.kv{display:grid;grid-template-columns:110px 1fr;gap:8px 14px;margin:0}.kv dt{color:var(--muted);font-size:13px}.kv dd{margin:0;color:var(--ink);font-size:14px}
.mono{font-family:ui-monospace,Consolas,monospace;font-size:13px!important}.st{font-weight:700}.st-critical{color:var(--red)}.st-warning{color:var(--warn)}.st-normal{color:var(--ok)}
.doc-row{display:flex;gap:8px;flex-wrap:wrap;margin-top:18px}.pdf{width:100%;height:560px;border:1px solid var(--line);border-radius:10px;margin-top:14px;background:#f7f9fb}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;border:1px solid #cfd8e3;background:#fff;color:var(--ink);border-radius:10px;padding:10px 16px;font:inherit;font-size:14px;font-weight:600;text-decoration:none;cursor:pointer}
.btn.ghost{border-color:transparent;color:var(--blue)}.btn.primary{background:var(--blue);border-color:var(--blue);color:#fff}.btn.big{width:100%;padding:15px;font-size:16px;margin-top:6px}
.btn:disabled{opacity:.55;cursor:default}
label{display:block;font-size:13px;color:var(--muted);font-weight:600}input:not([type=checkbox]){display:block;width:100%;margin-top:6px;padding:11px 12px;border:1px solid #cfd8e3;border-radius:10px;font:inherit;font-size:15px;color:var(--ink)}
input:focus{outline:2px solid rgba(25,105,165,.35);border-color:var(--blue)}.req{color:var(--red)}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.pad-h{display:flex;justify-content:space-between;align-items:center;margin:18px 0 6px;font-size:13px;color:var(--muted);font-weight:600}
.link{background:none;border:0;color:var(--blue);font:inherit;font-size:13px;font-weight:600;cursor:pointer;padding:4px}
.pad{position:relative;border:1.5px dashed #b9c6d6;border-radius:12px;background:#fbfcfe;height:200px;touch-action:none}.pad canvas{position:absolute;inset:0;width:100%;height:100%;border-radius:12px}
.pad .ph{position:absolute;inset:0;display:grid;place-items:center;color:#b3bfcd;font-size:18px;pointer-events:none}
.agree{display:flex;gap:10px;align-items:flex-start;margin:16px 0 10px;font-size:14px;color:var(--ink);font-weight:500}.agree input{width:18px;height:18px;margin-top:2px;flex:none}
.note{font-size:12px;color:var(--muted);margin:10px 0 0}.err{color:var(--red);font-size:13px;font-weight:600;margin:8px 0 0;min-height:1em}
.msg{text-align:center;padding:34px 22px}.msg h2{margin:12px 0 6px;font-size:20px;color:var(--ink)}.msg p{margin:4px 0}.msg .sub{color:var(--muted);font-size:14px;margin:10px 0 18px}
.ico{width:54px;height:54px;border-radius:50%;display:grid;place-items:center;margin:0 auto;font-size:26px;font-weight:800}.ico.ok{background:#e3f3ea;color:var(--ok)}.ico.warn{background:#fdf1dc;color:var(--warn)}
footer{max-width:760px;margin:0 auto 30px;padding:0 20px;color:var(--muted);font-size:12px;text-align:center}
@media(max-width:640px){.pdf{display:none}.grid{grid-template-columns:1fr}.kv{grid-template-columns:92px 1fr}.card{padding:18px}header h1{font-size:16px}}
</style></head><body><header><div class='in'><span class='logo'>" . ($vd ? "<b style='font-size:17px;color:#0B2E4F'>" . $h($company) . '</b>' : "<img src='assets/img/logo_color.png' alt='" . $h($company) . "'>") . "</span><h1>보고서 확인 및 서명</h1></div></header><main>$body</main>
<footer>" . $h($company . (conf('company_address') ? ' · ' . conf('company_address') : '')) . "</footer>";
    if ($state === 'open') echo <<<'JS'
<script>
(function () {
  var cv = document.getElementById('cv'), ph = document.getElementById('ph'), ctx = cv.getContext('2d'), drawn = 0, last = null;
  function size() { var r = cv.getBoundingClientRect(), d = Math.max(1, window.devicePixelRatio || 1), img = drawn ? cv.toDataURL() : null;
    cv.width = Math.round(r.width * d); cv.height = Math.round(r.height * d); ctx.setTransform(d, 0, 0, d, 0, 0); ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#0b1f3a'; ctx.lineWidth = 2.6;
    if (img) { var im = new Image(); im.onload = function () { ctx.drawImage(im, 0, 0, r.width, r.height); }; im.src = img; } }
  size(); window.addEventListener('resize', size);
  function pt(e) { var r = cv.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; }
  cv.addEventListener('pointerdown', function (e) { e.preventDefault(); cv.setPointerCapture(e.pointerId); last = pt(e); ctx.beginPath(); ctx.arc(last.x, last.y, 1.2, 0, 7); ctx.fill(); });
  cv.addEventListener('pointermove', function (e) { if (!last) return; var p = pt(e); ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(p.x, p.y); ctx.stroke(); last = p; drawn++; ph.style.display = 'none'; });
  ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (n) { cv.addEventListener(n, function () { last = null; }); });
  document.getElementById('clr').onclick = function () { ctx.clearRect(0, 0, cv.width, cv.height); drawn = 0; ph.style.display = ''; };
  document.getElementById('sf').onsubmit = function (e) {
    e.preventDefault(); var er = document.getElementById('er'), go = document.getElementById('go'); er.textContent = '';
    var nm = document.getElementById('nm').value.trim();
    if (nm.length < 2) { er.textContent = '이름을 입력해 주세요.'; return; }
    if (drawn < 8) { er.textContent = '서명 칸에 서명해 주세요.'; return; }
    if (!document.getElementById('ag').checked) { er.textContent = '보고서 내용을 확인했다는 항목에 체크해 주세요.'; return; }
    // 흰 바탕 JPG 로 (투명 PNG 를 못 읽는 서버도 있어서)
    var o = document.createElement('canvas'); o.width = cv.width; o.height = cv.height; var oc = o.getContext('2d'); oc.fillStyle = '#fff'; oc.fillRect(0, 0, o.width, o.height); oc.drawImage(cv, 0, 0);
    var body = JSON.stringify({ name: nm, title: document.getElementById('tt').value.trim(), agree: true, image: o.toDataURL('image/jpeg', 0.9) });
    go.disabled = true; go.textContent = '서명을 저장하는 중…';
    fetch(location.href, { method: 'POST', headers: { 'X-MRS': '1', 'Content-Type': 'text/plain' }, body: 'b64:' + btoa(unescape(encodeURIComponent(body))) })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.detail || '서명을 저장하지 못했습니다.'); return j; }); })
      .then(function () { location.reload(); })
      .catch(function (x) { er.textContent = x.message; go.disabled = false; go.textContent = '서명 완료'; });
  };
})();
</script>
JS;
    echo "</body></html>"; exit;
}
