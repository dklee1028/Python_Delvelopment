/* MRS 화면 · 시스템 설정, 버전·펌웨어 기준 목록
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 시스템 설정 ─────────────────────────
// ───────────────────────── 버전·펌웨어 기준 목록 (OS·SP·디스크·인터페이스) ─────────────────────────
// 모두 조회 가능. 추가·수정·삭제와 [기준 목록 업데이트](기본 목록 적용 / 파일 가져오기)는 관리자만, 자동으로 돌지 않습니다.
async function pageFwRules(v) {
  let D = await api("fw-rules"); let tab = "os";
  const SEV = { critical: "위험", warning: "요주의", info: "참고" };
  const KIND = { life: "지원 기간", issue: "알려진 위험", min: "권장 최소 버전" };
  const draw = () => {
    const rows = D.rows.filter((r) => r.component === tab);
    const vn = (x) => String(x).split(/[^0-9]+/).filter(Boolean).map(Number), vcmp = (x, y) => { const a = vn(x), b = vn(y); for (let i = 0; i < Math.max(a.length, b.length); i++) { const d = (a[i] || 0) - (b[i] || 0); if (d) return d; } return 0; };
    const ord = (x, y) => (x.family === "7mode") - (y.family === "7mode") || vcmp(y.ver_to, x.ver_to); // ONTAP 먼저, 최신 릴리스부터
    const life = rows.filter((r) => r.kind === "life").sort(ord), other = rows.filter((r) => r.kind !== "life").sort(ord);
    const today = new Date().toISOString().slice(0, 10);
    const stage = (r) => today > r.self_end ? '<span class="chip critical">모든 지원 종료</span>' : today > r.limited_end ? '<span class="chip warning">셀프 서비스만</span>' : today > r.full_end ? '<span class="chip warning">제한 지원</span>' : '<span class="chip normal">정식 지원</span>';
    const ver = (r) => r.component === "os" ? (r.ver_from === "0" ? `${esc(r.ver_to)} 이하` : r.ver_from === r.ver_to ? esc(r.ver_from) : `${esc(r.ver_from)} ~ ${esc(r.ver_to)}`) : r.kind === "min" ? `${esc(r.ver_to)} 미만이면 해당` : `${esc(r.ver_from || "처음")} ~ ${esc(r.ver_to)}`;
    const vchip = (r) => r.verified ? '<span class="chip normal" title="공식 자료로 확인한 내용">확인됨</span>' : '<span class="chip warning" title="보고서·AI 조언에 (근거 확인 필요)로 표시됩니다">근거 확인 필요</span>';
    const act = (r) => D.can_edit ? `<td style="white-space:nowrap"><button class="btn sm" data-ed="${r.id}">수정</button> <button class="btn sm danger" data-del="${r.id}">삭제</button></td>` : "";
    v.innerHTML = `<div class="card" style="margin-bottom:14px"><div class="row" style="flex-wrap:wrap;gap:8px"><b>버전·펌웨어 기준 목록</b>
        <span class="small muted">마지막 갱신 ${D.updated_at ? dt(D.updated_at) : "없음"}${D.updated_by ? " · " + esc(D.updated_by) : ""}</span>
        ${D.stale ? '<span class="chip warning">6개월 넘게 갱신 안 됨</span>' : ""}
        ${D.can_edit ? `<span class="right"></span><button class="btn sm" id="fw-inv">장비 버전 현황</button><button class="btn sm" id="fw-ex">${I.down} 내보내기</button><button class="btn sm" id="fw-add">${I.plus} 항목 추가</button><button class="btn sm primary" id="fw-up">기준 목록 업데이트</button>` : ""}</div>
      <p class="small muted" style="margin:8px 0 0">장비 로그의 OS 버전·SP 버전·디스크 펌웨어·인터페이스 펌웨어를 이 목록과 비교해 진단 항목을 자동으로 만들고, [AI 조언]에서 함께 검증합니다. '근거 확인 필요' 항목은 보고서에 단정하지 않고 확인 필요로 표시합니다.
      ${D.can_edit ? "목록은 자동으로 바뀌지 않습니다. 관리자가 [기준 목록 업데이트]를 눌러 적용하세요." : "목록 변경은 관리자만 할 수 있습니다."}</p></div>
      <div class="tabs">${Object.entries(D.components).map(([k, l]) => `<button data-tab="${k}" class="${k === tab ? "on" : ""}">${esc(l)} <span class="small muted">${D.rows.filter((r) => r.component === k).length}</span></button>`).join("")}</div>
      ${tab === "os" ? `<div class="card" style="margin-bottom:14px"><h3>릴리스별 지원 기간</h3><div style="overflow:auto"><table class="t"><thead><tr><th>계열</th><th>릴리스</th><th>정식 지원(패치) 종료</th><th>제한 지원 종료</th><th>셀프 서비스 종료</th><th>오늘 기준</th><th>근거</th>${D.can_edit ? "<th></th>" : ""}</tr></thead><tbody>
        ${life.map((r) => `<tr><td>${esc(D.families[r.family] || r.family)}</td><td><b>${ver(r)}</b></td><td>${esc(r.full_end)}</td><td>${esc(r.limited_end)}</td><td>${esc(r.self_end)}</td><td>${stage(r)}</td><td>${vchip(r)}</td>${act(r)}</tr>`).join("") || '<tr><td colspan="8" class="muted">없음</td></tr>'}</tbody></table></div>
        <p class="small muted" style="margin:6px 0 0">정식 지원이 끝나면 '요주의', 셀프 서비스까지 모두 끝나면 '위험'으로 판정합니다. 종료 180일 전부터 '참고'로 알립니다.</p></div>` : ""}
      <div class="card"><h3>${tab === "os" ? "알려진 위험" : "권장 버전 · 알려진 위험"}</h3><div style="overflow:auto"><table class="t"><thead><tr>${tab === "os" ? "<th>계열</th>" : "<th>대상</th>"}<th>종류</th><th>버전</th><th>판정</th><th>내용</th><th>근거</th>${D.can_edit ? "<th></th>" : ""}</tr></thead><tbody>
        ${other.map((r) => `<tr><td>${tab === "os" ? esc(D.families[r.family] || r.family) : `<code>${esc(r.match_pat || "전체")}</code>`}</td><td>${KIND[r.kind]}</td><td>${ver(r)}</td><td>${chip(r.severity, SEV[r.severity] || r.severity)}</td>
          <td><b>${esc(r.title)}</b>${r.detail ? `<div class="small muted">${esc(r.detail)}</div>` : ""}${r.source ? `<div class="small muted">출처: ${esc(r.source)}</div>` : ""}</td><td>${vchip(r)}</td>${act(r)}</tr>`).join("") || `<tr><td colspan="7" class="muted">${tab === "os" ? "없음" : "아직 기준이 없습니다. 같은 모델 디스크 펌웨어 혼재·노드 간 SP 버전 차이는 기준 없이도 자동으로 알립니다."}</td></tr>`}</tbody></table></div></div>`;
    $$("[data-tab]", v).forEach((b) => b.onclick = () => { tab = b.dataset.tab; draw(); });
    if (!D.can_edit) return;
    $$("[data-ed]", v).forEach((b) => b.onclick = () => edit(D.rows.find((r) => r.id === +b.dataset.ed)));
    $$("[data-del]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("이 항목을 삭제할까요?")) { await api("fw-rules/" + b.dataset.del, { method: "DELETE" }); await refresh("삭제했습니다."); } });
    $("#fw-add").onclick = () => edit({ component: tab, kind: tab === "os" ? "issue" : "min", family: "cdot", severity: "warning", verified: false });
    $("#fw-ex").onclick = () => saveBlob(new Blob([JSON.stringify({ mrs_fw_rules: 1, exported_at: nowLocal(), rows: D.rows.map(({ id, seed, edited, updated_at, ...r }) => r) }, null, 1)], { type: "application/json" }), `MRS_fw_rules_${nowLocal().slice(0, 10).replace(/-/g, "")}.json`);
    $("#fw-up").onclick = update; $("#fw-inv").onclick = inventory;
  };
  const refresh = async (msg) => { D = await api("fw-rules"); draw(); if (msg) toast(msg, "ok"); };
  const edit = (r) => {
    const os = r.component === "os";
    const m = modal(`<h3>${r.id ? "기준 수정" : "기준 추가"} · ${esc(D.components[r.component])}</h3>
      <div class="grid g2">${os ? `<div><label class="f">계열</label><select id="e-fam">${Object.entries(D.families).map(([k, l]) => `<option value="${k}" ${r.family === k ? "selected" : ""}>${esc(l)}</option>`).join("")}</select></div>
        <div><label class="f">종류</label><select id="e-kind"><option value="life" ${r.kind === "life" ? "selected" : ""}>지원 기간</option><option value="issue" ${r.kind === "issue" ? "selected" : ""}>알려진 위험</option></select></div>`
      : `<div><label class="f">대상 (모델·이름에 들어가는 글자, /정규식/ 가능, 비우면 전체)</label><input id="e-pat" value="${esc(r.match_pat || "")}" placeholder="예: X357_S16433T8ATE, QLogic 2532, BMC"></div>
        <div><label class="f">종류</label><select id="e-kind"><option value="min" ${r.kind === "min" ? "selected" : ""}>권장 최소 버전 (미만이면 해당)</option><option value="issue" ${r.kind === "issue" ? "selected" : ""}>알려진 위험 버전 범위</option></select></div>`}
        <div class="vr"><label class="f">버전 시작</label><input id="e-from" value="${esc(r.ver_from || "")}" placeholder="${os ? "예: 9.8 (처음부터면 0)" : "비우면 처음부터"}"></div>
        <div><label class="f" id="e-tol">버전 끝</label><input id="e-to" value="${esc(r.ver_to || "")}" placeholder="${os ? "예: 9.8 또는 9.9.1P10" : "예: NA51, 5.10"}"></div>
        <div class="lf"><label class="f">정식 지원(패치) 종료</label><input type="date" id="e-full" value="${esc(r.full_end || "")}"></div>
        <div class="lf"><label class="f">제한 지원 종료</label><input type="date" id="e-lim" value="${esc(r.limited_end || "")}"></div>
        <div class="lf"><label class="f">셀프 서비스 종료</label><input type="date" id="e-self" value="${esc(r.self_end || "")}"></div>
        <div class="nf"><label class="f">판정</label><select id="e-sev">${Object.entries(SEV).map(([k, l]) => `<option value="${k}" ${r.severity === k ? "selected" : ""}>${l}</option>`).join("")}</select></div></div>
      <div class="nf"><label class="f">제목</label><input id="e-title" value="${esc(r.title || "")}" placeholder="예: 특정 펌웨어에서 디스크 오류 증가"></div>
      <div class="nf"><label class="f">설명</label><textarea id="e-detail" style="min-height:60px">${esc(r.detail || "")}</textarea></div>
      <div class="nf"><label class="f">권고 조치</label><input id="e-rec" value="${esc(r.recommendation || "")}"></div>
      <label class="f">출처 (문서 이름·번호·주소)</label><input id="e-src" value="${esc(r.source || "")}" placeholder="예: NetApp KB 1234567, Bug ID, 펌웨어 릴리스 노트">
      <label class="row small" style="margin-top:10px;gap:6px"><input type="checkbox" id="e-ver" ${r.verified ? "checked" : ""}> 공식 자료로 확인한 내용입니다 (체크하지 않으면 '근거 확인 필요'로 표시)</label>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="e-save">저장</button></div>`, "fwm");
    const sync = () => { const k = $("#e-kind", m).value; $$(".lf", m).forEach((x) => x.style.display = k === "life" ? "" : "none"); $$(".nf", m).forEach((x) => x.style.display = k === "life" ? "none" : ""); $(".vr", m).style.display = k === "min" ? "none" : ""; $("#e-tol", m).textContent = k === "min" ? "권장 최소 버전" : "버전 끝"; };
    $("#e-kind", m).onchange = sync; sync();
    $("#e-save", m).onclick = (ev) => busy(ev.target, async () => {
      const body = { component: r.component, family: os ? $("#e-fam", m).value : "", kind: $("#e-kind", m).value, match_pat: os ? "" : $("#e-pat", m).value, ver_from: $("#e-from", m).value, ver_to: $("#e-to", m).value,
        full_end: $("#e-full", m).value, limited_end: $("#e-lim", m).value, self_end: $("#e-self", m).value, severity: $("#e-sev", m).value, title: $("#e-title", m).value, detail: $("#e-detail", m).value,
        recommendation: $("#e-rec", m).value, source: $("#e-src", m).value, verified: $("#e-ver", m).checked };
      await api(r.id ? "fw-rules/" + r.id : "fw-rules", { method: r.id ? "PUT" : "POST", body }); m.remove(); await refresh("저장했습니다. 다음 분석부터 반영됩니다.");
    });
  };
  const update = () => {
    const m = modal(`<h3>기준 목록 업데이트</h3>
      <div class="card" style="margin-bottom:10px"><b>① 프로그램에 들어 있는 기본 목록 적용</b><p class="small muted" style="margin:4px 0 8px">MRS 새 버전에 담긴 NetApp 공식 지원 종료일(기본 ${D.seed_count}줄)을 넣습니다. 관리자가 고친 줄과 직접 추가한 줄은 그대로 둡니다.</p><button class="btn" id="u-seed">기본 목록 적용</button></div>
      <div class="card"><b>② 파일에서 가져오기 (JSON)</b><p class="small muted" style="margin:4px 0 8px">다른 MRS 에서 [내보내기] 한 파일이나 회사에서 정리한 기준 파일을 넣습니다. 같은 항목은 고치고 없는 항목은 추가합니다.</p>
        <label class="row small" style="gap:6px"><input type="checkbox" id="u-rep"> 지금 목록을 모두 지우고 파일 내용으로 바꾸기</label>
        <div class="row" style="margin-top:8px"><input type="file" id="u-file" accept=".json,application/json"><button class="btn primary" id="u-imp">가져오기</button></div></div>
      <div class="actions"><button class="btn" data-close>닫기</button></div>`);
    $("#u-seed", m).onclick = (ev) => busy(ev.target, async () => { const r = await api("fw-rules/update", { method: "POST", body: { mode: "seed" } }); m.remove(); await refresh(`기본 목록을 적용했습니다. 추가 ${r.added}줄, 갱신 확인 ${r.updated}줄`); });
    $("#u-imp", m).onclick = (ev) => busy(ev.target, async () => {
      const f = $("#u-file", m).files[0]; if (!f) throw new Error("파일을 고르세요.");
      let j; try { j = JSON.parse(await f.text()); } catch (_) { throw new Error("JSON 파일을 읽지 못했습니다."); }
      const rows = Array.isArray(j) ? j : j.rows;
      if ($("#u-rep", m).checked && !(await confirmBox(`지금 목록 ${D.rows.length}줄을 모두 지우고 파일의 ${(rows || []).length}줄로 바꿀까요?`))) return;
      const r = await api("fw-rules/update", { method: "POST", body: { rows, replace: $("#u-rep", m).checked } }); m.remove(); await refresh(`가져왔습니다. 추가 ${r.added}줄, 갱신 ${r.updated}줄`);
    });
  };
  const inventory = async () => {
    const d = await api("fw-rules/inventory");
    const tbl = (t, o) => `<h4 style="margin:12px 0 4px">${t}</h4>${Object.keys(o).length ? `<table class="t"><tbody>${Object.entries(o).map(([k, n]) => `<tr><td>${esc(k)}</td><td style="text-align:right">${n}</td></tr>`).join("")}</tbody></table>` : '<div class="small muted">로그에서 읽은 값이 없습니다.</div>'}`;
    modal(`<h3>장비 버전 현황 (장비별 최신 로그)</h3><p class="small muted">기준을 정할 때 참고하세요. 숫자는 장비 수(디스크는 디스크 수)입니다.</p><div style="max-height:60vh;overflow:auto">
      ${tbl("OS 버전", d.os)}${tbl("SP/BMC 버전", d.sp)}${tbl("디스크 모델 · 펌웨어", d.disks)}${tbl("어댑터 · 펌웨어", d.adapters)}</div><div class="actions"><button class="btn" data-close>닫기</button></div>`, "wide");
  };
  draw();
}

async function pageSettings(v) {
  const d = await api("settings");
  const groups = [
    ["회사 정보", ["company_name", "company_address"]],
    ["메일 발송", ["mail_method", "mail_from", "mail_from_name"]],
    ["일반 SMTP", ["smtp_host", "smtp_port", "smtp_security", "smtp_user", "smtp_password"]],
    ["Microsoft 365 (OAuth)", ["m365_tenant", "m365_client_id", "m365_client_secret"]],
    ["Claude AI", ["anthropic_key", "ai_model", "ai_speed", "ai_time_limit", "ai_form_model"]],
    ["고객 서명 확인", ["site_url", "sign_days"]],
    ["작업 일지 · 멈춘 벤더 케이스", ["wl_stale_days", "wl_stale_mail"]],
    ["기존 고객 DB 연동", ["legacy_table"]],
  ];
  const by = Object.fromEntries(d.items.map((x) => [x.key, x]));
  const field = (x) => {
    if (x.kind === "select") return `<div><label class="f">${esc(x.label)}</label><select data-k="${x.key}">${Object.entries(x.options || {}).map(([k, l]) => `<option value="${esc(k)}" ${x.value === k ? "selected" : ""}>${esc(l)}</option>`).join("")}</select></div>`;
    const ph = x.secret ? (x.is_set ? `저장됨 ${x.masked} (바꿀 때만 입력)` : "미설정") : "";
    const type = x.kind === "password" ? "password" : x.kind === "number" ? "number" : "text";
    return `<div><label class="f">${esc(x.label)}</label><input type="${type}" data-k="${x.key}" value="${x.secret ? "" : esc(x.value)}" placeholder="${esc(ph)}" autocomplete="new-password">
      ${x.secret && x.is_set && x.source === "db" ? `<label class="small row" style="margin-top:4px"><input type="checkbox" data-clear="${x.key}"> 저장된 값 지우기</label>` : ""}</div>`;
  };
  const note = {
    "회사 정보": "보고서의 연락처와 이메일은 담당 엔지니어의 사용자 정보(사용자 · 권한)에서 가져옵니다.",
    "메일 발송": "카페24 등 웹호스팅은 외부 SMTP 포트(587·465)로 나가는 연결을 막는 경우가 많습니다(Connection refused). 그때는 발송 방식을 '호스팅 서버 메일'로 고르고 보내는 사람 주소만 넣으세요. 첨부파일도 그대로 보냅니다. 회사 Microsoft 365에서 \"보안 기본값\" 때문에 SMTP 로그인이 막히면(535 5.7.139) 발송 방식을 Microsoft 365로 바꾸세요. 이때 보내는 사람 주소는 실제 회사 메일함 주소여야 합니다.",
    "고객 서명 확인": "서명 링크 메일에 들어갈 MRS 주소입니다(예: https://www.datanex.io.kr/mms). 비우면 지금 접속한 주소를 씁니다. 링크 유효 기간은 1~60일(기본 7일)이며, 현장 서명 링크는 하루만 쓸 수 있습니다.",
    "일반 SMTP": "보내는 사람 주소를 비우면 SMTP 계정 주소로 보냅니다. Gmail·네이버웍스 등은 앱 비밀번호가 필요할 수 있습니다.",
    "Microsoft 365 (OAuth)": "Azure 포털 → Microsoft Entra ID → 앱 등록에서 만든 앱의 값을 넣습니다. API 권한에 Microsoft Graph의 Mail.Send(애플리케이션 권한)를 추가하고 \"관리자 동의\"를 눌러야 합니다. 자세한 순서는 설치 안내서(README_설치안내.md)를 보세요.",
    "Claude AI": "API 키는 Claude Console(platform.claude.com) → API Keys에서 발급합니다. 사용한 만큼 과금되며 결제 수단 등록이 필요합니다. 키가 없으면 규칙 기반 초안으로 대신 작성합니다. AI 진단 조언은 제한 시간(기본 20초) 안에 끝나지 않으면 규칙 기반 초안으로 바꿔 넣습니다. 걸린 시간은 감사 로그(report.ai)에 남습니다. 빠른 모드는 같은 모델을 더 빨리 돌리는 대신 토큰 단가가 2배입니다(보고서 1건에 약 100~200원).",
    "기존 고객 DB 연동": `PMS 파트관리시스템의 고객 테이블(기본 pms_customers)을 읽기 전용으로 불러옵니다. 현재 상태: ${d.legacy_ok ? '<b style="color:var(--green-t)">연결됨</b>' : '<b style="color:var(--red-t)">테이블 없음</b>'}`,
  };
  const chk = (ok, label) => `<span class="chip ${ok ? "" : "warning"}">${ok ? "✔" : "!"} ${label}</span>`;
  v.innerHTML = groups.map(([t, ks]) => `<div class="card" data-grp="${esc(t)}" style="margin-bottom:16px"><h3>${t}</h3><div class="grid g2">${ks.map((k) => field(by[k])).join("")}</div>
    <p class="small muted" style="margin-top:10px">${note[t]}</p>
    ${t === "Claude AI" ? '<div class="row" style="margin-top:8px;gap:8px"><button class="btn sm" id="ai-test">AI 키 확인</button><span class="small muted">저장된 키로 Anthropic 에 접속해 키가 살아 있는지 봅니다 (비용 없음)</span></div>' : ""}
    ${t === "메일 발송" ? `<label class="f" for="tm-to">테스트 메일 받을 주소</label><div class="row" style="margin-top:0"><input type="email" id="tm-to" placeholder="예: me@company.com" value="${esc(S.me.email || "")}" style="max-width:280px"><button class="btn sm" id="tm">테스트 메일 보내기</button><button class="btn sm" id="tm-steps" title="단문부터 첨부까지 5통을 차례로 보내 어디서 막히는지 확인합니다">단계별 발송 테스트</button></div><div id="tm-steps-out"></div>` : ""}</div>`).join("")
    + `<div class="card" style="margin-bottom:16px"><div class="row"><h3 style="margin:0">제출 회사 (다른 회사 이름으로 내는 보고서)</h3><button class="btn sm primary right" id="vd-add">＋ 제출 회사 등록</button></div>
      <p class="small muted" style="margin:8px 0">점검은 우리 직원이 하지만 보고서를 다른 회사 이름으로 내야 할 때 쓰는 회사 목록입니다. 고객 수정 창에서 고객 기본 제출 회사를 정하고, 보고서 화면에서 한 건씩 바꿀 수 있습니다. 고르면 표지·머리띠 로고·꼬리말·서명란 소속·현장 점검표·메일 인사말이 그 회사로 바뀝니다. 로고는 PNG·JPG(가로로 긴 그림 권장), 없으면 회사 이름 글자로 나옵니다.</p>
      <div id="vd-list"><span class="small muted">불러오는 중…</span></div></div>`
    + `<div class="card" style="margin-bottom:16px"><h3>CMS 동기화 (거래처 → MRS 고객 · 설치 사이트 → 센터 · 장비)</h3>
      <p class="small muted" style="margin:0 0 8px">같은 DB 의 CMS 를 읽기만 해서 <b>고객 기준</b>으로 가져옵니다: CMS 거래처 → MRS 고객(장비가 없어도), 계약의 설치 사이트 → 그 고객의 센터, 고객장비운용현황(워런티 장비 + 유지보수 대상장비 + 백계약) → 그 고객·센터의 장비. CMS 가 기준이고, 가져온 뒤에도 MRS 에서 고치거나 지울 수 있습니다. 대상장비 이외(자체 지원·퍼콜·기타 장비)는 고객 화면에서 직접 추가합니다. 같은 S/N 이면 수집기가 먼저 만든 장비와 합칩니다.</p>
      <div id="pe-box"><span class="small muted">불러오는 중…</span></div></div>`
    + `<div class="card" style="margin-bottom:16px"><div class="row"><h3 style="margin:0">백업</h3><a class="btn sm primary right" href="${apiUrl("backup")}">${I.down} 백업 내려받기 (DB + 파일)</a></div>
      <p class="small" style="margin:8px 0 0">매달 5일에 관리자 메일로 백업을 자동으로 보냅니다. 전체가 15MB 를 넘으면 DB 만 첨부하니, 파일까지 받으려면 위 버튼을 쓰세요. 받은 파일은 회사 NAS 처럼 서버 밖에 보관하세요.</p>
      <div class="small muted" style="margin-top:6px">마지막 백업: ${d.backup.last_at ? dt(d.backup.last_at) : "아직 없음"} · 메일: ${esc(d.backup.mail || "아직 보낸 적 없음")} · 다음 자동 발송: ${esc(d.backup.next)}</div></div>`
    + `<div class="card" style="margin-bottom:16px"><h3>서버 점검</h3><div class="row">${chk(d.zip, "zip (PPT·엑셀)")}${chk(d.curl, "cURL (Claude)")}${chk(d.openssl, "openssl (암호화·메일)")}<span class="chip gray">PHP ${esc(d.php)}</span><span class="chip gray">업로드 한도 ${esc(d.upload_max)} / ${esc(d.post_max)}</span></div>
      <p class="small muted" style="margin-top:8px">대용량 로그(수십 MB)를 올리려면 호스팅 관리 화면에서 upload_max_filesize·post_max_size 를 늘려 주세요.</p></div>`
    + `<div class="card" style="margin-bottom:16px"><h3>무시 설정 항목</h3><p class="small muted" style="margin:0 0 8px">보고서 화면의 진단 항목에서 [무시]를 누르면 여기에 쌓입니다. 같은 장비의 이후 보고서(그리고 다시 분석하는 과거 보고서)에서 판정·점수에 자동으로 빠집니다.</p><div id="ign-list" class="small muted">불러오는 중…</div></div>`
    + `<div class="row save-bar"><span class="small muted">SMTP 비밀번호, Microsoft 365 클라이언트 암호, API 키는 암호화해 저장합니다.</span><button class="btn primary right" id="st-save">설정 저장</button></div>`;
  const ignDraw = async () => {
    const rs = await api("ignore-rules"); const box = $("#ign-list", v); if (!box) return;
    box.className = ""; box.innerHTML = rs.length ? `<table class="t"><thead><tr><th>적용 범위</th><th>항목</th><th>사유</th><th>설정</th><th></th></tr></thead><tbody>${rs.map((r) => `<tr><td class="small">${r.equipment_id ? `${esc(r.customer_name)} · <b>${esc(r.equipment_name)}</b>` : '<span class="chip warning">모든 장비</span>'}</td>
      <td><span class="small muted">${esc(r.category)}</span> ${esc(r.title)}</td><td class="small">${esc(r.reason || "-")}</td><td class="small muted">${esc(r.created_by)} · ${dt(r.created_at)}</td><td><button class="btn sm" data-ignx="${r.id}">해제</button></td></tr>`).join("")}</tbody></table>`
      : '<span class="small muted">설정된 항목이 없습니다.</span>';
    $$("[data-ignx]", box).forEach((b) => b.onclick = async () => { if (await confirmBox("무시 설정을 해제할까요? 다음 분석부터 다시 판정에 포함됩니다.")) { try { await api("ignore-rules/" + b.dataset.ignx, { method: "DELETE" }); toast("해제했습니다.", "ok"); } catch (e) { toast(e.message, "err"); } ignDraw(); } });
  };
  ignDraw().catch(() => {});
  vendorAdmin($("#vd-list", v));
  pmsEqAdmin($("#pe-box", v));
  // 발송 방식에 맞는 입력 칸만 보이기
  const sync = () => { const m = $("[data-k=mail_method]", v).value; $("[data-grp='일반 SMTP']", v).style.display = m === "smtp" ? "" : "none"; $("[data-grp='Microsoft 365 (OAuth)']", v).style.display = m === "m365" ? "" : "none"; };
  $("[data-k=mail_method]", v).onchange = sync; sync();
  $("#st-save").onclick = (e) => busy(e.target, async () => {
    const values = {};
    $$("[data-k]", v).forEach((i) => { values[i.dataset.k] = i.value; });
    const clear = $$("[data-clear]:checked", v).map((c) => c.dataset.clear);
    await api("settings", { method: "PUT", body: { values, clear } });
    S.catalog = null; toast("설정을 저장했습니다.", "ok"); route();
  });
  $("#ai-test") && ($("#ai-test").onclick = (e) => busy(e.target, async () => {
    if ($("[data-k=anthropic_key]", v)?.value) return toast("새 키를 먼저 [저장]한 뒤 확인해 주세요.", "err");
    const r = await api("settings/test-ai", { method: "POST", body: {} });
    toast(`AI 키가 정상입니다 (…${r.key_tail}). 모델 ${r.model}${r.model_listed ? "" : " 은 이 키의 모델 목록에 없습니다. 모델 칸을 비우면 기본 모델을 씁니다."}`, r.model_listed ? "ok" : "err");
  }));
  $("#tm").onclick = (e) => busy(e.target, async () => {
    if ($$("[data-k]", v).some((i) => !i.dataset.k.endsWith("secret") && !i.dataset.k.endsWith("password") && i.type !== "password" && i.value !== (by[i.dataset.k] || {}).value)) return toast("바뀐 설정을 먼저 [저장]한 뒤 테스트해 주세요.", "err");
    await api("settings/test-mail", { method: "POST", body: { to: $("#tm-to").value } });
    toast("테스트 메일을 보냈습니다.", "ok");
  });
  $("#tm-steps") && ($("#tm-steps").onclick = (e) => busy(e.target, async () => {
    const r = await api("settings/test-mail-steps", { method: "POST", body: { to: $("#tm-to").value } });
    $("#tm-steps-out").innerHTML = `<div class="hint" style="margin-top:10px">발송 방식: <b>${esc(r.method)}</b> · ${esc(r.to)} 받은편지함(스팸함 포함)에서 제목의 <b>[MRS 발송테스트 n/5]</b> 번호 중 몇 번이 왔는지 확인해 주세요. 서버가 받았다(접수)는 것과 실제 도착은 다를 수 있습니다.</div>
      <table class="t" style="margin-top:6px"><thead><tr><th>번호</th><th>내용</th><th>서버 접수</th><th>걸린 시간</th></tr></thead><tbody>${r.steps.map((s) => `<tr><td>${s.no}</td><td>${esc(s.label)}</td><td>${s.skipped ? `<span class="muted">건너뜀</span>` : s.ok ? `<b style="color:#15803d">접수됨</b>` : `<b style="color:#b91c1c">실패</b>`}${s.error ? `<div class="muted" style="font-size:12px">${esc(s.error)}</div>` : ""}</td><td>${s.sec != null ? s.sec + "초" : ""}</td></tr>`).join("")}</tbody></table>`;
  }));
}
