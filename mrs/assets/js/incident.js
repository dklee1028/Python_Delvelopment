/* MRS 화면 · 지원 건 · 벤더 케이스 목록과 상세
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 지원 건 · 벤더 케이스 (v32) ─────────────────────────
const CASE_ST = { open: "열림", vendor: "벤더 대기", customer: "고객 대기", part: "부품 대기", solved: "해결", closed: "종료" };
const caseChip = (k) => `<span class="chip ${k.status === "closed" || k.status === "solved" ? "normal" : "warning"}">${esc(CASE_ST[k.status] || k.status)}</span>${k.stale ? ` <span class="chip critical" title="멈춘 케이스">${esc(k.stale_why)}</span>` : ""}`;
const incChip = (i) => `<span class="chip ${i.status === "open" ? "critical" : "normal"}">${i.status === "open" ? "진행 중" : "완료"}</span>`;
const incSpan = (i) => i.span ? (i.status === "open" ? `${esc(i.span)}째` : `걸린 시간 ${esc(i.span)}`) : "";
const incPlace = (i) => esc(i.customer_name) + (wlSiteNames(i) ? " · " + esc(wlSiteNames(i)) : "") + (i.equipment_name ? " · " + esc(wlEqNames(i)) : "");
const incRow = (i) => `<a class="inc-row" href="#/incident/${i.id}"><span class="inc-r1">${incChip(i)}${wlChip(i.kind)}${i.overdue ? `<span class="chip critical">미해결 ${i.days}일째</span>` : ""}${i.note_new ? `<span class="chip note-new">새 의견 ${i.note_new}</span>` : ""}<b>${esc(i.title || "(제목 없음)")}</b></span>
  <span class="small muted">${incPlace(i)}</span>
  <span class="inc-r3 small"><span class="muted">${incSpan(i)} · 접수 ${dt(i.opened_at)} · 담당 ${esc(i.owner_name || "-")}</span>${(i.cases || []).map((k) => `<span class="inc-case">${esc(k.vendor)} ${esc(k.case_no)} ${caseChip(k)}</span>`).join("") || '<span class="muted">벤더 케이스 없음</span>'}</span></a>`;
async function copyText(t) {
  try { await navigator.clipboard.writeText(t); } catch (_) { const ta = document.createElement("textarea"); ta.value = t; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); }
  toast("복사했습니다. 벤더 케이스 창에 붙여 넣으세요.", "ok");
}
// 대시보드 카드: 진행 중인 지원 건(오래된 순)와 멈춘 벤더 케이스
function incDashHtml(d) {
  if (!d || (!d.open_n && !d.stale_n && !d.note_new_n)) return "";
  return `<div class="grid g2 inc-dash">
    <div class="card inc-card-open"><div class="row" style="gap:8px"><h3 style="margin:0">진행 중인 지원 건 <span class="inc-n">${d.open_n}건</span></h3><span class="small muted">오래된 순</span>${d.note_new_n ? `<a class="chip note-new inc-nn-link" href="#/incidents/unread" title="내가 아직 읽지 않은 의견이 달린 지원 건만 봅니다">읽지 않은 의견 ${d.note_new_n}</a>` : ""}${d.overdue_n ? `<a class="chip critical inc-od-link right" href="#/overdue">1개월 넘은 미해결 ${d.overdue_n}건</a>` : '<span class="right"></span>'}<a class="btn sm" href="#/incidents">모두 보기</a></div>
      ${d.open.length ? d.open.slice(0, 6).map(incRow).join("") : '<div class="small muted" style="margin-top:8px">진행 중인 지원 건이 없습니다.</div>'}</div>
    <div class="card inc-card-stale"><div class="row" style="gap:8px"><h3 style="margin:0">멈춘 벤더 케이스 <span class="inc-n">${d.stale_n}건</span></h3><span class="small muted">${d.stale_days}일 넘게 그대로이거나 확인일이 지난 것</span></div>
      ${d.stale.length ? d.stale.slice(0, 6).map((k) => `<a class="inc-row" href="#/incident/${k.incident_id}"><span class="inc-r1">${caseChip(k)}${wlChip(k.kind)}<b>${esc(k.vendor)} ${esc(k.case_no)}</b>${k.priority ? `<span class="small muted">${esc(k.priority)}</span>` : ""}</span>
        <span class="small muted">${esc(k.customer_name)}${k.equipment_name ? " · " + esc(k.equipment_name) : ""} · ${esc(k.title)}</span></a>`).join("") : '<div class="small muted" style="margin-top:8px">멈춘 케이스가 없습니다.</div>'}</div></div>`;
}
async function pageIncidents(v, arg) {
  if (arg === "unread") { S.incTab = "all"; S.incKind = ""; S.incEq = null; S.incUnread = true; } // 대시보드의 [읽지 않은 의견]에서 온 경우
  S.incTab = S.incTab || "open"; S.incKind = S.incKind || "";
  const EQ = S.incEq || null; // 통계의 [장비별 장애 현황]에서 온 경우: 그 장비의 건만
  // 고객·사이트로 찾기 (사용자 지시 2026-12-10 "사이트로 찾는 칸을 넣어줘"). 사이트는 고객을 고르면 나옴. 고른 값은 화면을 떠났다 와도 그대로
  if (!S.incCs) { try { S.incCs = (await api("worklog/options")).customers || []; } catch (_) { S.incCs = []; } }
  const CS = S.incCs, SS = S.incC ? ((CS.find((c) => c.id === +S.incC) || {}).sites || []) : []; if (S.incSite && !SS.some((s) => s.id === +S.incSite)) S.incSite = "";
  const D = await api("incidents?status=" + S.incTab + (S.incKind ? "&kind=" + S.incKind : "") + (S.incC ? "&customer_id=" + S.incC : "") + (S.incSite ? "&site_id=" + S.incSite : "") + (EQ ? "&equipment_id=" + EQ.id : "") + (S.incUnread ? "&unread=1" : "")), nAll = Object.values(D.by_kind).reduce((a, b) => a + b, 0);
  v.innerHTML = `<div class="card"><div class="row" style="gap:8px;flex-wrap:wrap"><div class="tabs" style="margin:0;border:0">${[["open", `진행 중 ${D.counts.open}`], ["done", `완료 ${D.counts.done}`], ["all", "전체"]].map(([k, l]) => `<button data-it="${k}" class="${S.incTab === k ? "on" : ""}">${l}</button>`).join("")}</div>
      <span class="right"></span><button type="button" class="btn sm" id="inc-print" title="지금 보이는 지원 건 목록을 출력합니다">🖨 출력</button>${can("settings.manage") ? '<button class="btn sm" id="inc-mail" title="멈춘 벤더 케이스 알림 메일을 지금 한 번 보냅니다. 평소에는 하루 한 번 자동으로 나갑니다.">멈춘 케이스 알림 지금 보내기</button>' : ""}${can("worklog.write") ? `<a class="btn sm primary" href="#/wlnew">${I.plus} 기록</a>` : ""}</div>
    <div class="wl-picks inc-kinds" role="group" aria-label="분류로 거르기"><button type="button" class="wl-pick ${!S.incKind ? "on" : ""}" data-ik="">모든 분류 ${nAll}</button>${Object.keys(D.kinds).map((k) => `<button type="button" class="wl-pick ${S.incKind === k ? "on" : ""}" data-ik="${k}">${esc(D.kinds[k])} ${D.by_kind[k] || 0}</button>`).join("")}</div>
    <div class="row inc-find" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:8px"><div><label class="f" for="inc-c">고객</label><select id="inc-c"><option value="">전체</option>${CS.map((c) => `<option value="${c.id}" ${c.id === +S.incC ? "selected" : ""}>${esc(c.name)}${c.ended ? " (계약 종료)" : ""}</option>`).join("")}</select></div>
      ${S.incC ? `<div><label class="f" for="inc-s">사이트</label>${SS.length ? `<select id="inc-s"><option value="">전체</option>${SS.map((s) => `<option value="${s.id}" ${s.id === +S.incSite ? "selected" : ""}>${esc(s.name)}</option>`).join("")}</select>` : '<span class="small muted">이 고객은 사이트가 없습니다</span>'}</div>` : '<span class="small muted" style="padding-bottom:8px">고객을 고르면 사이트로도 찾을 수 있습니다</span>'}
      ${S.incC ? '<button type="button" class="btn sm" id="inc-fx" style="margin-bottom:2px">조건 지우기</button>' : ""}</div>
    ${S.incSite ? '<div class="small muted" style="margin-top:4px">그 사이트의 장비가 들어간 건이 모두 나옵니다. 두 사이트의 장비를 함께 고른 건은 두 사이트 모두에서 보입니다.</div>' : ""}
    <label class="row small inc-unread" style="gap:6px;margin-top:8px"><input type="checkbox" id="inc-unread" ${S.incUnread ? "checked" : ""}> 읽지 않은 의견이 있는 건만 ${D.note_new_n ? `<span class="chip note-new">새 의견 ${D.note_new_n}</span>` : '<span class="muted">(읽지 않은 의견 없음)</span>'}</label>
    ${EQ ? `<div class="hint-box" style="margin-top:8px">장비 <b>${esc(EQ.name)}</b>의 건만 보고 있습니다. <button type="button" class="btn sm" id="inc-eqx">모든 장비 보기</button></div>` : ""}
    <p class="small muted" style="margin:6px 0 0">[기록 추가]에서 장애지원·작업지원·원격지원·부품교체·메일대응으로 기록하면 지원 건이 진행 중으로 생깁니다. 조치와 벤더 케이스를 덧붙이고 끝나면 완료 처리합니다. 정기점검·특별점검 건은 [점검 시작]에서 점검 건과 함께 생기고 보고서를 최종 확정하면 자동으로 완료됩니다. 기타는 건이 생기지 않습니다. 벤더 케이스가 ${D.stale_days}일 넘게 그대로이면 멈춘 케이스로 표시합니다.</p>
    ${D.rows.length ? D.rows.map(incRow).join("") : `<div class="empty"><div class="big">${I.folder}</div>${S.incTab === "open" && !S.incKind && !EQ && !S.incUnread && !S.incC ? "진행 중인 지원 건이 없습니다." : "해당하는 지원 건이 없습니다."}</div>`}</div>`;
  $$("[data-it]", v).forEach((b) => b.onclick = () => { S.incTab = b.dataset.it; pageIncidents(v); });
  $$("[data-ik]", v).forEach((b) => b.onclick = () => { S.incKind = b.dataset.ik; pageIncidents(v); });
  if ($("#inc-eqx", v)) $("#inc-eqx", v).onclick = () => { S.incEq = null; pageIncidents(v); };
  $("#inc-c", v).onchange = (e) => { S.incC = +e.target.value || ""; S.incSite = ""; pageIncidents(v); };
  if ($("#inc-s", v)) $("#inc-s", v).onchange = (e) => { S.incSite = +e.target.value || ""; pageIncidents(v); };
  if ($("#inc-fx", v)) $("#inc-fx", v).onclick = () => { S.incC = ""; S.incSite = ""; pageIncidents(v); };
  $("#inc-unread", v).onchange = (e) => { S.incUnread = e.target.checked; pageIncidents(v); };
  $("#inc-print", v).onclick = () => { const cn = (CS.find((c) => c.id === +S.incC) || {}).name, sn = (SS.find((s) => s.id === +S.incSite) || {}).name;
    mrsPrintView("지원 건 목록", [{ open: "진행 중", done: "완료", all: "전체" }[S.incTab], S.incKind ? D.kinds[S.incKind] : "모든 분류", cn ? "고객 " + cn : "", sn ? "사이트 " + sn : "", EQ ? "장비 " + EQ.name : "", `${D.rows.length}건`].filter(Boolean).join(" · "), v, { drop: "p.small.muted, .inc-find, .inc-unread, .hint-box" }); };
  if ($("#inc-mail", v)) $("#inc-mail", v).onclick = (e) => busy(e.target, async () => { const r = await api("worklog/stale-mail", { method: "POST", body: {} }); toast(r.sent ? `알림 메일 ${r.sent}통을 보냈습니다.` : "보낼 알림이 없습니다. 멈춘 케이스가 없거나, 지난 7일 안에 이미 알린 케이스입니다.", "ok"); });
}
async function pageIncident(v, id) {
  // 이어 적기: 건 화면 안에서 바로 덧붙임 (사용자 지시 2026-12-10: 덧붙일 때 [기록 추가] 화면으로 빠지지 않게). 분류는 건의 분류가 기본
  const AF = { kind: "", body: "", at: "", files: [], feq: [], key: null, eq: null }; // eq = 이 기록의 장비 (v38: 건에 장비가 여러 대면 고름. 기본은 건의 장비 모두)
  const load = async () => {
    const D = await api("incidents/" + id), W = D.can_write;
    if (!AF.kind) AF.kind = D.kind; if (!AF.at) AF.at = wlLocal();
    AF.eq = AF.eq ? AF.eq.filter((x) => D.equipment_ids.includes(x)) : D.equipment_ids.slice();
    // v39 붙일 파일마다 넣을 장비: 이 기록의 장비 가운데에서. 숫자 = 고른 장비, null = 일부러 안 고름, 그 밖 = 아직 안 정함 (기록의 장비가 한 대면 그 장비)
    AF.feq = AF.files.map((_, i) => { const q = AF.feq[i]; if (q === null || (q && AF.eq.includes(+q))) return q; return AF.eq.length === 1 && can("log.upload") ? AF.eq[0] : ""; });
    if (W && !S.wlMax) { try { S.wlMax = (await api("worklog/options")).upload_max || 0; } catch (_) {} }
    S.incFold = S.incFold || {}; const KO = !!S.incFold[id]; // 벤더 케이스 칸은 접어 두고 필요할 때만 펼침 (사용자 지시 2026-12-10). 저장해 다시 그려도 펼친 상태는 그대로
    const days = {}; D.logs.forEach((l) => (days[l.work_at.slice(0, 10)] = days[l.work_at.slice(0, 10)] || []).push(l));
    const pend = D.is_inspect ? D.docs.find((d) => d.report_type !== "workplan" && ["draft", "review"].includes(d.status)) : null; // 점검 분류 건: 끝나지 않은 점검 문서가 있으면 손으로 완료하지 않음
    const AK = Object.entries(WL_KIND).filter(([k]) => D.is_inspect || !wlInspect(k)); // 정기점검·특별점검 분류는 점검으로 시작한 건에서만
    if (!AK.some(([k]) => k === AF.kind)) AF.kind = D.kind;
    const caseEq = (k) => D.equipments.find((e) => e.id === (k.equipment_id || D.equipment_id)) || null; // 케이스의 장비 (고르지 않았으면 건의 대표 장비)
    const caseNo = (cid) => { const k = D.cases.find((x) => x.id === cid); return k ? k.case_no : ""; };
    v.innerHTML = `<div class="card inc-head ${D.status}">
      <div class="row" style="gap:8px;flex-wrap:wrap">${incChip(D)}${wlChip(D.kind)}${D.overdue ? `<a class="chip critical" href="#/overdue" title="접수한 지 1개월이 지나도 완료하지 않은 건입니다">미해결 ${D.days}일째</a>` : ""}<span class="small muted">${incSpan(D)}</span><span class="right"></span><button type="button" class="btn sm" id="in-print" title="이 지원 건의 내용과 진행 기록을 출력합니다">🖨 출력</button><a class="btn sm" href="${D.overdue ? "#/overdue" : "#/incidents"}">목록</a></div>
      <h2 class="inc-title">${esc(D.title || "(제목 없음)")}</h2>
      <dl class="inc-kv"><dt>고객 · 사이트</dt><dd>${esc(D.customer_name)}${(D.sites || []).length ? " · " + esc(D.sites.map((s) => s.name).join(", ")) : D.site_name ? " · " + esc(D.site_name) : ""}</dd>
        <dt>장비</dt><dd id="in-eqs">${D.equipments.length ? D.equipments.map((e) => `<span class="in-eq"><a href="#/logs/${D.customer_id}">${esc(e.name)}</a>${e.model ? ` <span class="muted">${esc(e.model)}</span>` : ""}${e.maint_off ? ' <span class="small muted">(유지보수 중단)</span>' : ""}</span>`).join("") + (D.equipments.length > 1 ? ` <span class="chip gray">${D.equipments.length}대</span>` : "") : '<span class="muted">고르지 않음</span>'}${W && !(D.is_inspect && D.docs.length) ? ' <button type="button" class="btn sm ghost" id="in-eqedit">장비 고치기</button>' : ""}</dd>
        <dt>접수</dt><dd>${dt(D.opened_at)} · 담당 ${esc(D.owner_name || "-")}</dd>
        ${D.status === "done" ? `<dt>완료</dt><dd>${dt(D.closed_at)}</dd><dt>원인</dt><dd class="pre">${esc(D.cause) || '<span class="muted">적지 않음</span>'}</dd><dt>조치</dt><dd class="pre">${esc(D.action) || '<span class="muted">적지 않음</span>'}</dd>` : ""}</dl>
      ${W ? `<div class="inc-acts">${D.status === "open" ? `<button class="btn primary" id="in-add">${I.plus} 덧붙이기</button>${pend ? `<a class="btn" id="in-pend" href="#/report/${pend.id}" title="점검 건을 최종 확정하면 이 건은 자동으로 완료됩니다">${I.doc} 보고서 열기 · 최종 확정하면 자동 완료</a>` : `<button class="btn" id="in-close">${I.ok} 완료 처리</button>`}` : `<button class="btn" id="in-add">${I.plus} 덧붙이기</button><button class="btn" id="in-reopen">다시 열기</button>`}<button class="btn" id="in-title">제목 · 분류 고치기</button><button class="btn danger" id="in-del">삭제</button></div>` : ""}</div>
    <div class="card inc-docs" id="in-docs" style="margin-top:var(--sp-4)"><div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">문서 <span class="muted" style="font-weight:400">${D.docs.length}개</span></h3><span class="right"></span>
        ${D.can_doc && !D.is_inspect ? `<button class="btn sm" data-mkdoc="workplan" title="이 건의 고객과 장비를 그대로 가져가 작업계획서를 만듭니다. 만든 문서는 이 건에 붙습니다">${I.plus} 작업계획서 만들기</button><button class="btn sm" data-mkdoc="special" title="이 건의 고객과 장비를 그대로 가져가 특별점검 보고서를 만듭니다. 만든 문서는 이 건에 붙습니다">${I.plus} 특별점검 보고서 만들기</button><button class="btn sm ${D.status === "done" && !D.docs.some((d) => d.doc_mode === "done") ? "primary" : ""}" data-mkdoc="done" title="처리를 끝낸 뒤 고객에게 낼 보고서를 만듭니다. 이 건의 기록 가운데 고른 것만 가져올 수 있습니다">${I.plus} ${D.kind === "fault" ? "장애처리 보고서" : "완료 보고서"} 만들기</button>` : ""}</div>
      <p class="small muted" style="margin:6px 0 0">${D.is_inspect ? `[점검 시작]에서 만든 점검 건(보고서)입니다. 보고서를 <b>최종 확정하면 이 건은 자동으로 완료</b>됩니다. 점검하면서 한 일은 아래 [이어 적기]에 적어 두세요.` : `이 건으로 고객에게 낼 문서를 여기서 만듭니다. 고객과 장비를 다시 고르지 않아도 됩니다.${D.equipment_off ? " 이 건의 장비는 유지보수 중단 장비라 문서에는 넣을 수 없습니다. 문서에 넣을 장비를 [점검 시작] 화면에서 골라 주세요." : ""} 작업 일지 기록은 내부용이라 문서에 자동으로 들어가지 않습니다.`}</p>
      ${D.docs.length ? D.docs.map((d) => `<${can("report.view") ? `a href="#/report/${d.id}"` : "div"} class="inc-row inc-doc" data-doc="${d.id}"><span class="inc-r1">${chip(d.status, d.status_label)}<span class="chip">${esc(d.type_label)}</span>${d.locked ? '<span class="chip normal" title="최종 확정한 문서입니다. 읽기 전용">🔒 최종본</span>' : ""}<b>${esc(d.title || d.report_no)}</b></span>
        <span class="small muted"><span class="mono">${esc(d.report_no)}</span> · 장비 ${d.equipment_count}대 · 만든 날 ${dt(d.created_at)}</span></${can("report.view") ? "a" : "div"}>`).join("") : `<div class="small muted" style="margin-top:8px">붙은 문서가 없습니다.</div>`}</div>
    <div class="card" style="margin-top:var(--sp-4)"><div class="row" style="gap:8px"><h3 style="margin:0">벤더 케이스 <span class="muted" style="font-weight:400">${D.cases.length}건</span></h3><span class="right"></span><button class="btn sm" id="in-fold" aria-expanded="${KO ? "true" : "false"}" aria-controls="in-cases">${KO ? "접기" : "펼쳐 보기"}</button></div>
      ${KO ? "" : `<div class="case-sum small">${D.cases.length ? D.cases.map((k) => `<span class="case-sum-i"><b>${esc(k.vendor)} ${esc(k.case_no)}</b> ${caseChip(k)}</span>`).join("") : '<span class="muted">붙은 벤더 케이스가 없습니다.</span>'}<span class="muted">${W ? "케이스를 붙이거나 진행 기록·RMA·운송장을 넣으려면 [펼쳐 보기]를 누르세요." : "자세한 내용은 [펼쳐 보기]를 누르세요."}</span></div>`}
      <div id="in-cases" ${KO ? "" : "hidden"}>${W ? `<div class="row" style="gap:8px;flex-wrap:wrap;margin-top:10px"><button class="btn sm" id="in-paste">${I.doc} 벤더 메일 붙여 넣기</button><button class="btn sm" id="in-case">${I.plus} 벤더 케이스 붙이기</button></div>` : ""}
      ${D.cases.length ? D.cases.map((k) => `<div class="case-box ${k.status === "closed" ? "closed" : ""}" data-case="${k.id}">
        <div class="row" style="gap:8px;flex-wrap:wrap"><b class="case-no">${esc(k.vendor)} ${esc(k.case_no)}</b>${D.equipments.length > 1 && caseEq(k) ? `<span class="chip gray" title="이 케이스의 장비">${esc(caseEq(k).name)}</span>` : ""}${k.priority ? `<span class="chip gray">${esc(k.priority)}</span>` : ""}${caseChip(k)}<span class="small muted">연 날짜 ${esc(k.opened_at)}${k.status === "closed" ? ` · 종료 ${dt(k.closed_at)}` : k.days != null ? ` · ${k.days}일째` : ""}</span></div>
        ${k.status === "closed" ? `<dl class="inc-kv" style="margin-top:8px"><dt>원인</dt><dd class="pre">${esc(k.cause)}</dd><dt>조치</dt><dd class="pre">${esc(k.action)}</dd><dt>교체 부품</dt><dd class="pre">${esc(k.parts) || '<span class="muted">없음</span>'}</dd>${k.rma_no ? `<dt>RMA</dt><dd>${esc(k.rma_no)}</dd>` : ""}${k.tracking_no ? `<dt>운송장</dt><dd>${esc(k.tracking_no)}</dd>` : ""}</dl>
          ${W ? `<div class="inc-acts"><button class="btn sm" data-kre>케이스 다시 열기</button><button class="btn sm danger" data-kdel>삭제</button></div>` : ""}`
        : `${W ? `<div class="case-f"><span class="f">상태 <span class="small muted" style="font-weight:400">한 번 눌러 바꿉니다</span></span><div class="case-sts">${["open", "vendor", "customer", "part", "solved"].map((s) => `<button type="button" class="wl-pick ${k.status === s ? "on" : ""}" data-kst="${s}">${CASE_ST[s]}</button>`).join("")}</div></div>
          <div class="case-grid"><div><label class="f" for="kc-${k.id}">다음 확인일</label><input type="date" id="kc-${k.id}" data-kf="next_check" value="${esc(k.next_check)}"></div>
            <div><label class="f" for="kr-${k.id}">RMA 번호</label><input type="text" id="kr-${k.id}" data-kf="rma_no" value="${esc(k.rma_no)}"></div>
            <div><label class="f" for="kt-${k.id}">운송장</label><input type="text" id="kt-${k.id}" data-kf="tracking_no" value="${esc(k.tracking_no)}"></div></div>
          <div class="case-f"><label class="f" for="kn-${k.id}">진행 기록</label><textarea id="kn-${k.id}" data-knote rows="2" placeholder="벤더 답변, 로그 업로드, 부품 발송, 부품 도착처럼 한 줄씩 적습니다. 벤더 메일 글을 붙여 넣어도 됩니다."></textarea></div>
          <div class="inc-acts"><button class="btn primary sm" data-ksave>진행 기록 · 바꾼 값 저장</button><button class="btn sm" data-kcopy>${I.doc} 벤더에 보낼 요약 복사</button><a class="btn sm" href="https://mysupport.netapp.com/" target="_blank" rel="noopener" data-kna title="케이스 번호를 복사하고 NetApp 지원 사이트를 엽니다. 사이트의 케이스 찾기에 붙여 넣으세요.">${I.link} 번호 복사 · NetApp 지원 사이트</a><button class="btn sm" data-kclose>케이스 종료</button><button class="btn sm danger" data-kdel>삭제</button></div>`
          : `<div class="small muted" style="margin-top:6px">다음 확인일 ${esc(k.next_check) || "-"} · RMA ${esc(k.rma_no) || "-"} · 운송장 ${esc(k.tracking_no) || "-"}</div>`}`}
      </div>`).join("") : '<div class="small muted" style="margin-top:8px">붙은 벤더 케이스가 없습니다. 벤더 지원이 필요하면 케이스 번호를 붙여 두세요.</div>'}</div></div>
    <div class="card inc-notes" style="margin-top:var(--sp-4)" id="in-notes">
      ${incNotesFold(D.id, D.note_n, D.note_new, `<p class="small muted" style="margin:0 0 6px">진행 기록(한 일)과 따로, 어떻게 풀지에 대한 의견을 답니다.</p>` + incNotesHtml(D.notes, D.id, W, D.me_id, D.can_manage, true))}</div>
    <div class="card" style="margin-top:var(--sp-4)"><h3>진행 기록 <span class="muted" style="font-weight:400">${D.logs.length}줄 · 최근 것이 위</span></h3>
      ${W ? `<div class="inc-add" id="in-addbox"><label class="f" for="ia-body">이어 적기 <span class="small muted" style="font-weight:400">이 건에 바로 덧붙입니다. 저장해도 이 화면에 그대로 있습니다${D.status === "done" ? " · 완료한 건입니다" : ""}</span></label>
        <div class="wl-kinds">${AK.map(([k, l]) => `<button type="button" class="wl-pick ${AF.kind === k ? "on" : ""}" data-ak="${k}">${l}</button>`).join("")}</div>
        ${D.equipments.length > 1 ? `<div class="ia-eqs" id="ia-eqs"><span class="small muted">이 기록의 장비</span>${D.equipments.map((e) => `<button type="button" class="wl-pick ${AF.eq.includes(e.id) ? "on" : ""}" aria-pressed="${AF.eq.includes(e.id)}" data-aeq="${e.id}">${esc(e.name)}</button>`).join("")}<span class="small muted">누를 때마다 고르고 뺍니다</span></div>` : ""}
        <textarea id="ia-body" rows="3" placeholder="작업내용을 자세히 기록해 주세요">${esc(AF.body)}</textarea>
        ${AF.files.length ? `<div class="wl-phs">${AF.files.map((f, i) => `<span class="wl-fl new">${I.doc}<span>${esc(f.name)}</span><button type="button" data-afx="${i}" aria-label="이 파일 빼기">×</button></span>`).join("")}</div>${wlFeqBox(AF.files.map((f) => f.name), AF.eq.map((q) => D.equipments.find((e) => e.id === q)).filter(Boolean), AF.feq, "data-afe")}` : ""}
        <div class="inc-add-bar"><input type="datetime-local" id="ia-at" aria-label="일시" value="${esc(AF.at)}" max="${wlLocal(new Date(Date.now() + 600000))}"><label class="btn sm wl-phbtn"><input type="file" id="ia-ph" multiple hidden>${I.plus} 사진 · 파일 붙이기</label><span class="right"></span><button class="btn primary" id="ia-save">${I.plus} 덧붙이기 저장</button></div></div>` : ""}
      ${Object.keys(days).length ? Object.entries(days).map(([d, ls]) => `<div class="inc-day">${esc(d)}</div><ul class="eq-hist-ev inc-logs">${ls.map((l) => `<li class="${l.is_auto ? "inc-auto" : ""}"><span class="muted nowrap">${esc(l.work_at.slice(11))}</span> ${l.is_auto ? "" : wlChip(l.kind)}${l.case_id ? ` <span class="chip gray">케이스 ${esc(caseNo(l.case_id))}</span>` : ""} <span class="pre">${esc(l.body)}</span> <span class="small muted">· ${esc(l.created_name)}</span>${W && !l.is_auto ? ` <a class="small" href="#/wlnew/${l.id}">수정</a> <a class="small" href="#" data-phadd="${l.id}">사진·파일 붙이기</a>` : ""}${wlThumbs(l)}</li>`).join("")}</ul>`).join("") : '<div class="small muted">기록이 없습니다.</div>'}</div>`;
    $("#in-fold", v).onclick = () => { S.incFold[id] = !KO; load(); };
    incNotesBind(v, load);
    // 이 건에서 문서 만들기: 고객·장비·문서 종류를 들고 [점검 시작]으로. 만든 문서는 이 건에 붙음
    $$("[data-mkdoc]", v).forEach((b) => b.onclick = () => { S.wzPre = { customer_id: D.customer_id, type: b.dataset.mkdoc === "done" ? "workplan" : b.dataset.mkdoc, doc_mode: b.dataset.mkdoc === "done" ? "done" : "", subtype: D.doc_subtype || (b.dataset.mkdoc === "done" ? "etc" : ""), eq: D.equipment_ids.slice(), incident_id: D.id, incident_title: D.title, incident_kind_label: D.kind_label, from: "incident" }; location.hash = "#/new"; });
    if (!W) return;
    const run = async (fn, okMsg) => { try { await fn(); if (okMsg) toast(okMsg, "ok"); await load(); } catch (e) { toast(e.message, "err"); } };
    const akeep = () => { const b = $("#ia-body", v), t = $("#ia-at", v); if (b) AF.body = b.value; if (t) AF.at = t.value; };
    $("#in-print", v).onclick = async () => { if (!S.incFold[id] && D.cases.length) { S.incFold[id] = true; await load(); } // 접어 둔 벤더 케이스도 펼쳐서 출력
      mrsPrintView(`지원 건 · ${D.title || "(제목 없음)"}`, `${D.customer_name} · ${D.kind_label} · ${D.status_label} · 접수 ${D.opened_at}`, v, { wide: false, drop: ".inc-add, .inc-acts, .inc-notes-add" }); };
    if ($("#in-add", v)) $("#in-add", v).onclick = () => { $("#in-addbox", v).scrollIntoView({ block: "center", behavior: "smooth" }); $("#ia-body", v).focus({ preventScroll: true }); };
    $("#ia-body", v).oninput = akeep; $("#ia-at", v).onchange = akeep;
    $$("[data-aeq]", v).forEach((b) => b.onclick = () => { akeep(); const q = +b.dataset.aeq; AF.eq = AF.eq.includes(q) ? AF.eq.filter((x) => x !== q) : D.equipment_ids.filter((x) => x === q || AF.eq.includes(x)); b.classList.toggle("on", AF.eq.includes(q)); b.setAttribute("aria-pressed", AF.eq.includes(q)); if (AF.files.length) load(); });
    $$("[data-afe]", v).forEach((x) => x.onchange = () => { AF.feq[+x.dataset.afe] = +x.value || null; });
    $$("[data-ak]", v).forEach((b) => b.onclick = () => { akeep(); AF.kind = b.dataset.ak; $$("[data-ak]", v).forEach((x) => x.classList.toggle("on", x === b)); $("#ia-body", v).focus(); });
    $("#ia-ph", v).onchange = async (e) => { akeep(); const room = 10 - AF.files.length, fl = [...e.target.files]; if (fl.length > room) toast(`사진과 파일은 기록 하나에 10개까지입니다. ${Math.max(0, room)}개만 붙입니다.`, "err");
      for (const f of fl.slice(0, Math.max(0, room))) { const x = await wlShrink(f); if (wlTooBig([x])) continue; AF.files.push(x); } await load(); $("#ia-body", v).focus(); };
    $$("[data-afx]", v).forEach((b) => b.onclick = async () => { akeep(); AF.files = AF.files.filter((_, i) => i !== +b.dataset.afx); AF.feq = AF.feq.filter((_, i) => i !== +b.dataset.afx); await load(); });
    $("#ia-save", v).onclick = (e) => busy(e.target, async () => {
      akeep(); if (!AF.body.trim()) throw new Error("내용을 적어 주세요.");
      const r = await api("worklog", { method: "POST", body: { customer_id: D.customer_id, site_id: D.site_id || null, equipment_id: AF.eq[0] || null, equipment_ids: AF.eq, kind: AF.kind, body: AF.body, work_at: AF.at, incident_id: D.id, client_key: AF.key || (AF.key = wlKey()) } });
      if (AF.files.length) { try { await wlUpload(r.id, AF.files, AF.feq); } catch (err) { toast("기록은 저장했지만 사진·파일을 올리지 못했습니다: " + err.message + " 그 줄의 [사진·파일 붙이기]로 다시 붙일 수 있습니다.", "err"); } }
      Object.assign(AF, { kind: D.kind, body: "", at: "", files: [], feq: [], key: null, eq: null }); toast("덧붙였습니다.", "ok"); await load(); $("#ia-body", v).focus({ preventScroll: true });
    });
    $("#ia-body", v).onkeydown = (e) => { if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $("#ia-save", v).click(); } };
    if ($("#in-close", v)) $("#in-close", v).onclick = () => {
      const m = modal(`<h3>${esc(D.kind_label)} 건 완료 처리</h3><p class="small muted" style="margin:0 0 8px">${esc(D.title)}</p>
        <label class="f" for="ic-at">완료 일시</label><input type="datetime-local" id="ic-at" value="${wlLocal()}">
        <label class="f" for="ic-cause">원인 <span class="small muted">모르면 비워 둡니다</span></label><textarea id="ic-cause" rows="2"></textarea>
        <label class="f" for="ic-act">조치</label><textarea id="ic-act" rows="2"></textarea>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="ic-ok">완료 처리</button></div>`);
      $("#ic-ok", m).onclick = (e) => busy(e.target, async () => { await api(`incidents/${id}/close`, { method: "POST", body: { closed_at: $("#ic-at", m).value, cause: $("#ic-cause", m).value, action: $("#ic-act", m).value } }); m.remove(); toast("완료 처리했습니다.", "ok"); await load();
        // 완료한 김에 고객에게 낼 보고서로 이어 가기 (v40). 점검 건은 보고서가 이미 있으므로 묻지 않음
        if (D.can_doc && !D.is_inspect && !D.docs.some((d) => d.doc_mode === "done") && await confirmBox(`고객에게 낼 ${D.kind === "fault" ? "장애처리 보고서" : "완료 보고서"}를 지금 만들까요?\n\n· 이 건의 고객과 장비를 그대로 가져갑니다.\n· 이 건의 기록은 고른 것만 가져올 수 있습니다.\n· 나중에 이 화면의 [문서]에서 만들어도 됩니다.`, "보고서 만들기", "나중에")) { const b = $('[data-mkdoc="done"]', v); if (b) b.click(); } });
    };
    if ($("#in-reopen", v)) $("#in-reopen", v).onclick = async () => { if (await confirmBox("이 지원 건을 다시 진행 중으로 열까요?", "다시 열기")) run(() => api(`incidents/${id}/reopen`, { method: "POST", body: {} }), "다시 열었습니다."); };
    $("#in-title", v).onclick = () => formModal("제목 · 분류 고치기", [["title", "제목", "text", true, true], ["kind", "분류", Object.keys(WL_KIND).filter((k) => wlTracked(k) && wlInspect(k) === !!D.is_inspect).map((k) => [k, WL_KIND[k]])]], { title: D.title, kind: D.kind }, async (d) => { await api("incidents/" + id, { method: "PUT", body: d }); await load(); });
    if ($("#in-eqedit", v)) $("#in-eqedit", v).onclick = async () => {
      let P = null; try { P = await api("worklog/options/" + D.customer_id); } catch (e) { return toast(e.message, "err"); }
      if (!P.equipment.length) return toast("이 고객에 등록된 장비가 없습니다.", "err");
      formModal("이 건의 장비 고치기", [["equipment_ids", "장비 (여러 대를 고를 수 있습니다)", { checks: P.equipment.map((e) => [String(e.id), e.name + (e.model ? " · " + e.model : "") + (e.maint_off ? " (유지보수 중단)" : "")]), hint: "건의 장비만 바꿉니다. 이미 적은 기록마다의 장비는 그대로입니다." }, false, true]],
        { equipment_ids: D.equipment_ids.map(String) }, async (d) => { await api(`incidents/${id}/equipment`, { method: "PUT", body: { equipment_ids: (d.equipment_ids || []).map(Number) } }); AF.eq = null; await load(); });
    };
    $("#in-del", v).onclick = async () => { if (!await confirmBox(`이 지원 건을 지울까요?\n\n${D.title}\n\n덧붙인 기록 ${D.logs.length}줄은 지우지 않고 작업 일지에 그대로 남습니다.`, "지우기")) return; try { await api("incidents/" + id, { method: "DELETE" }); toast("지웠습니다.", "ok"); location.hash = "#/incidents"; } catch (e) { toast(e.message, "err"); } };
    if ($("#in-case", v)) $("#in-case", v).onclick = () => formModal("벤더 케이스 붙이기 (NetApp)", [["case_no", "케이스 번호", "text", true], ["priority", "우선순위", [["", "정하지 않음"], ...D.prios.map((p) => [p, p])]], ["opened_at", "연 날짜", "date"], ["next_check", "다음 확인일 (지나면 멈춘 케이스로 알림)", "date"], ...(D.equipments.length > 1 ? [["equipment_id", "어느 장비의 케이스인지", D.equipments.map((e) => [e.id, e.name + (e.model ? " · " + e.model : "")])]] : [])],
      { opened_at: wlLocal().slice(0, 10), equipment_id: D.equipment_id }, async (d) => { await api(`incidents/${id}/cases`, { method: "POST", body: d }); await load(); });
    // 붙여 넣은 벤더 메일 글에서 케이스 번호·우선순위·RMA·운송장을 찾아 칸에 채움. 저장은 엔지니어가 확인한 뒤 직접
    const fillCase = (kid, f, note) => {
      const box = $(`[data-case="${kid}"]`, v); if (!box) return;
      if (f.rma_no && $('[data-kf="rma_no"]', box)) $('[data-kf="rma_no"]', box).value = f.rma_no;
      if (f.tracking_no && $('[data-kf="tracking_no"]', box)) $('[data-kf="tracking_no"]', box).value = f.tracking_no;
      const n = $("[data-knote]", box); if (n && note) n.value = (n.value.trim() ? n.value.trim() + "\n" : "") + note;
      box.classList.add("filled"); box.scrollIntoView({ block: "center", behavior: "smooth" });
      toast("칸에 채웠습니다. 확인하고 [진행 기록 · 바꾼 값 저장]을 눌러야 저장됩니다.", "ok");
    };
    if ($("#in-paste", v)) $("#in-paste", v).onclick = () => {
      const m = modal(`<h3>벤더 메일 붙여 넣기</h3><p class="small muted" style="margin:0 0 8px">NetApp 에서 받은 메일이나 지원 사이트의 글을 그대로 붙여 넣으면 케이스 번호, 우선순위, RMA 번호, 운송장을 찾습니다. 글에 적힌 값만 찾고, 저장하기 전에 확인합니다.</p>
        <textarea id="wp-t" rows="8" placeholder="여기에 붙여 넣기"></textarea>
        <label class="row small" style="gap:6px;margin-top:6px"><input type="checkbox" id="wp-ai" checked> AI 로 1~3줄 요약도 받기 <span class="muted">(붙여 넣은 글이 Claude 로 전송됩니다. 끄면 이름표가 붙은 값만 찾습니다)</span></label>
        <div id="wp-r"></div>
        <div class="actions"><button class="btn" data-close>닫기</button><button class="btn primary" id="wp-go">값 찾기</button></div>`, "wide");
      $("#wp-go", m).onclick = (e) => busy(e.target, async () => {
        const text = $("#wp-t", m).value.trim(); if (!text) throw new Error("글을 붙여 넣어 주세요.");
        const R = await api("worklog/paste", { method: "POST", body: { text, customer_id: D.customer_id, ai: $("#wp-ai", m).checked } }), f = R.fields;
        const open = D.cases.filter((k) => k.status !== "closed"), hit = f.case_no ? D.cases.find((k) => k.case_no === f.case_no) : null;
        const src = (k) => f[k] ? `<b>${esc(f[k])}</b> <span class="small muted">${R.source[k] === "ai" ? "AI 가 찾았고 글에 그대로 있음" : "이름표 옆에 적힌 값"}</span>` : '<span class="muted">글에서 찾지 못함</span>';
        const opts = [...open.map((k) => [String(k.id), `${k.vendor} ${k.case_no} 칸에 채우기`]), ...(f.case_no && !hit ? [["new", `새 케이스 ${f.case_no} 붙이기`]] : [])];
        const def = hit && hit.status !== "closed" ? String(hit.id) : f.case_no && !hit ? "new" : open.length === 1 && !f.case_no ? String(open[0].id) : "";
        $("#wp-r", m).innerHTML = `<dl class="inc-kv" style="margin-top:10px"><dt>케이스 번호</dt><dd>${src("case_no")}</dd><dt>우선순위</dt><dd>${src("priority")}</dd><dt>RMA 번호</dt><dd>${src("rma_no")}</dd><dt>운송장</dt><dd>${src("tracking_no")}</dd></dl>
          ${R.ai_note ? `<div class="small muted" style="margin-top:6px">${esc(R.ai_note)}</div>` : ""}
          ${hit && hit.status === "closed" ? `<div class="hint-box" style="margin-top:8px">${esc(hit.vendor)} ${esc(hit.case_no)} 케이스는 이미 종료되어 있습니다. 채우려면 먼저 [케이스 다시 열기]를 눌러 주세요.</div>` : ""}
          <label class="f" for="wp-note" style="margin-top:10px">진행 기록에 넣을 글 ${R.ai === "used" ? '<span class="small muted" style="font-weight:400">AI 가 쓴 요약입니다. 메일과 맞는지 확인하고 고쳐 주세요</span>' : '<span class="small muted" style="font-weight:400">직접 적습니다</span>'}</label>
          <textarea id="wp-note" rows="3">${esc(R.summary)}</textarea>
          ${opts.length ? `<label class="f" for="wp-to" style="margin-top:10px">어디에 채울까요</label><div class="row" style="gap:8px;flex-wrap:wrap"><select id="wp-to" style="flex:1;min-width:200px">${def ? "" : '<option value="">고르기</option>'}${opts.map(([val, l]) => `<option value="${val}" ${val === def ? "selected" : ""}>${esc(l)}</option>`).join("")}</select><button class="btn primary" id="wp-fill">칸에 채우기</button></div>`
            : '<div class="small muted" style="margin-top:8px">채울 케이스가 없습니다. 글에서 케이스 번호를 찾지 못했고 열려 있는 케이스도 없습니다. [벤더 케이스 붙이기]로 번호를 직접 넣어 주세요.</div>'}`;
        if ($("#wp-fill", m)) $("#wp-fill", m).onclick = () => {
          const to = $("#wp-to", m).value, note = $("#wp-note", m).value.trim(); if (!to) return toast("어디에 채울지 골라 주세요.", "err");
          if (to !== "new") { const k = D.cases.find((x) => x.id === +to); if (f.case_no && k.case_no !== f.case_no) toast(`글의 케이스 번호(${f.case_no})가 고른 케이스(${k.case_no})와 다릅니다. 맞는지 확인해 주세요.`, "err"); m.remove(); fillCase(+to, f, note); return; }
          m.remove();
          formModal("벤더 케이스 붙이기 (NetApp)", [["case_no", "케이스 번호", "text", true], ["priority", "우선순위", [["", "정하지 않음"], ...D.prios.map((x) => [x, x])]], ["opened_at", "연 날짜", "date"], ["next_check", "다음 확인일 (지나면 멈춘 케이스로 알림)", "date"]],
            { case_no: f.case_no, priority: f.priority || "", opened_at: wlLocal().slice(0, 10) }, async (d) => { const nk = await api(`incidents/${id}/cases`, { method: "POST", body: d }); await load(); if (f.rma_no || f.tracking_no || note) fillCase(nk.id, f, note); });
        };
      });
    };
    $$("[data-case]", v).forEach((box) => {
      const k = D.cases.find((x) => x.id === +box.dataset.case);
      const na = $("[data-kna]", box); if (na) na.onclick = () => { try { navigator.clipboard.writeText(k.case_no); toast(`케이스 번호 ${k.case_no}을(를) 복사했습니다. NetApp 지원 사이트의 케이스 찾기에 붙여 넣으세요.`, "ok"); } catch (_) {} };
      const vals = () => { const o = {}; $$("[data-kf]", box).forEach((i) => o[i.dataset.kf] = i.value.trim()); const n = $("[data-knote]", box); if (n) o.note = n.value.trim(); return o; };
      $$("[data-kst]", box).forEach((b) => b.onclick = () => run(() => api("cases/" + k.id, { method: "PUT", body: { ...vals(), status: b.dataset.kst } }), b.dataset.kst === k.status ? "" : `상태를 ${CASE_ST[b.dataset.kst]}(으)로 바꿨습니다.`));
      const sv = $("[data-ksave]", box); if (sv) sv.onclick = () => run(() => api("cases/" + k.id, { method: "PUT", body: vals() }), "저장했습니다.");
      const cp = $("[data-kcopy]", box); if (cp) cp.onclick = () => copyText([`[${k.vendor} 케이스 ${k.case_no}${k.priority ? " · " + k.priority : ""}]`, `고객: ${D.customer_name}${D.site_name ? " / " + D.site_name : ""}`,
        ...((q) => [`장비: ${q ? q.name : "(고르지 않음)"}${q && q.model ? " (" + q.model + ")" : ""}`, `시리얼: ${(q && q.serial) || "(등록 값 없음)"}`, `OS 버전: ${(q && q.os) || "(등록 값 없음)"}`])(caseEq(k) || (D.equipment_id ? { name: D.equipment_name, model: D.equipment_model, serial: D.equipment_serial, os: D.equipment_os } : null)),
        ...(D.equipments.length > 1 ? [`이 건의 다른 장비: ${D.equipments.filter((e) => e !== caseEq(k)).map((e) => e.name).join(", ")}`] : []),
        `증상: ${D.title}`, `접수: ${D.opened_at}`, "경과:", ...D.logs.slice().reverse().filter((l) => !/^(상태: |벤더 케이스 )/.test(l.body)).map((l) => `- ${l.work_at} ${l.body.replace(/\n/g, " / ")}`)].join("\n"));
      const cl = $("[data-kclose]", box); if (cl) cl.onclick = () => formModal(`케이스 종료 · ${esc(k.vendor)} ${esc(k.case_no)}`, [["cause", "원인", "textarea", true, true], ["action", "조치", "textarea", true, true], ["parts", "교체 부품 (파트넘버, 수량, 새 시리얼 · 없으면 비워 둠)", "textarea", false, true]], {},
        async (d) => { await api(`cases/${k.id}/close`, { method: "POST", body: d }); await load(); });
      const re = $("[data-kre]", box); if (re) re.onclick = async () => { if (await confirmBox(`${k.vendor} ${k.case_no} 케이스를 다시 열까요? 상태가 벤더 대기로 바뀝니다.`, "다시 열기")) run(() => api("cases/" + k.id, { method: "PUT", body: { status: "vendor" } }), "케이스를 다시 열었습니다."); };
      const dl = $("[data-kdel]", box); if (dl) dl.onclick = async () => { if (await confirmBox(`${k.vendor} ${k.case_no} 케이스를 지울까요?\n진행 기록은 지우지 않고 지원 건에 남습니다.`, "지우기")) run(() => api("cases/" + k.id, { method: "DELETE" }), "케이스를 지웠습니다."); };
    });
  };
  await load();
}

// 의견: 건마다 다는 말 (v35). 누가 언제 썼는지 남고, 쓴 사람과 관리자만 지움
function incNotesHtml(notes, iid, canWrite, meId, canManage, all) {
  return `${canWrite ? `<div class="inc-note-add"><textarea rows="${all ? 2 : 1}" data-nt="${iid}" aria-label="의견" placeholder="의견을 적어 주세요"></textarea><button type="button" class="btn sm primary" data-nadd="${iid}">의견 달기</button></div>` : ""}
    ${notes.length ? `<ul class="inc-note-list">${notes.map((n) => `<li class="${n.is_new ? "new" : ""}"><span class="inc-note-h">${n.is_new ? '<span class="chip note-new">새 의견</span>' : ""}<b>${esc(n.created_name)}</b> <span class="small muted">${dt(n.created_at)}</span>${canWrite && (n.created_by === meId || canManage) ? ` <a href="#" class="small" data-ndel="${n.id}">지우기</a>` : ""}</span><span class="pre">${esc(n.body)}</span></li>`).join("")}</ul>` : `<div class="small muted">${all ? "아직 의견이 없습니다." : "의견 없음"}</div>`}`;
}
// 의견 칸은 평소 접어 둠 (사용자 지시 2026-12-10 "의견도 평상시에는 접어 있게 하고 읽지 않은 의견이 있음 표시"). 접힌 머리에 의견 수와 새 의견 수가 보이고, 펼치면 읽은 것으로 침
function incNotesFold(iid, n, nNew, inner) {
  S.noteOpen = S.noteOpen || {}; const op = !!S.noteOpen[iid];
  return `<div class="inc-nf ${op ? "open" : ""} ${nNew ? "has-new" : ""}" data-nf="${iid}" data-nfnew="${nNew || 0}"><button type="button" class="inc-nf-h" data-nfx="${iid}" aria-expanded="${op}"><span class="inc-nf-t">의견 ${n}개</span>${nNew ? `<span class="chip note-new">새 의견 ${nNew}</span>` : ""}<span class="inc-nf-a">${op ? "접기" : (n ? "펼쳐 보기" : "펼쳐서 의견 달기")}</span></button>${op ? `<div class="inc-nf-b">${inner}</div>` : ""}</div>`;
}
function incNotesBind(v, reload) {
  S.noteOpen = S.noteOpen || {}; S.noteDraft = S.noteDraft || {};
  $$("[data-nfx]", v).forEach((b) => b.onclick = async () => {
    const id = b.dataset.nfx, t = $(`[data-nt="${id}"]`, v); if (t) S.noteDraft[id] = t.value; // 접어도 쓰던 의견은 남김
    S.noteOpen[id] = !S.noteOpen[id]; try { await reload(); } catch (e) { toast(e.message, "err"); }
    const nb = $(`[data-nfx="${id}"]`, v); if (nb) nb.focus({ preventScroll: true });
  });
  $$("[data-nt]", v).forEach((t) => { if (!t.value && S.noteDraft[t.dataset.nt]) t.value = S.noteDraft[t.dataset.nt]; });
  // 펼쳐 있는 칸에 새 의견이 있으면 읽은 것으로 남김. 지금 화면의 [새 의견] 표시는 그대로 두고 다음에 열 때부터 사라짐
  $$(".inc-nf.open", v).forEach((el) => { if (+el.dataset.nfnew > 0) api(`incidents/${el.dataset.nf}/notes/seen`, { method: "POST", body: {} }).catch(() => {}); });
  $$("[data-nadd]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => {
    const t = $(`[data-nt="${b.dataset.nadd}"]`, v), body = t.value.trim(); if (!body) throw new Error("의견을 적어 주세요.");
    await api(`incidents/${b.dataset.nadd}/notes`, { method: "POST", body: { body } }); t.value = ""; S.noteDraft[b.dataset.nadd] = ""; toast("의견을 달았습니다.", "ok"); await reload();
  }));
  $$("[data-nt]", v).forEach((t) => t.onkeydown = (e) => { if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $(`[data-nadd="${t.dataset.nt}"]`, v).click(); } });
  $$("[data-ndel]", v).forEach((a) => a.onclick = async (e) => { e.preventDefault(); if (!await confirmBox("이 의견을 지울까요?", "지우기")) return; try { await api("incident-notes/" + a.dataset.ndel, { method: "DELETE" }); toast("지웠습니다.", "ok"); await reload(); } catch (err) { toast(err.message, "err"); } });
}
// 미해결 장애 및 작업: 접수한 지 1개월이 지나도 완료하지 않은 지원 건만 모아 봄 (사용자 지시 2026-12-10)
async function pageOverdue(v) {
  const F = S.odF = Object.assign({ kind: "", customer_id: "", owner_id: "", idle: "", unread: "" }, S.odF || {});
  S.odOpen = S.odOpen || {};
  const load = async () => {
    const keepNotes = {}; $$("[data-nt]", v).forEach((t) => { if (t.value.trim()) keepNotes[t.dataset.nt] = t.value; }); // 다시 그려도 쓰던 의견은 남김
    const QS = wlQs(F), D = await api("incidents/overdue?" + QS);
    const sel = (id, label, list, cur, all) => `<div><label class="f" for="${id}">${label}</label><select id="${id}"><option value="">${all}</option>${list.map((x) => `<option value="${x.id}" ${x.id === +cur ? "selected" : ""}>${esc(x.name)}</option>`).join("")}</select></div>`;
    v.innerHTML = `<div class="card od-top"><div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
        ${sel("od-c", "고객", D.customers, F.customer_id, "전체")}${sel("od-o", "담당", D.owners, F.owner_id, "전체")}
        <label class="row small od-idle" style="gap:6px"><input type="checkbox" id="od-idle" ${F.idle ? "checked" : ""}> 진행 없는 건만 <span class="muted">(${D.idle_days}일 넘게 진행 기록 없음)</span></label>
        <label class="row small od-idle" style="gap:6px"><input type="checkbox" id="od-unread" ${F.unread ? "checked" : ""}> 읽지 않은 의견이 있는 건만 ${D.note_new_n ? `<span class="chip note-new">새 의견 ${D.note_new_n}</span>` : ""}</label>
        <span class="right"></span><button type="button" class="btn sm" id="od-print">🖨 출력</button><a class="btn sm" href="${apiUrl("incidents/overdue/export?" + QS)}" download>${I.down} 엑셀</a></div>
      <div class="wl-picks inc-kinds" role="group" aria-label="분류로 거르기"><button type="button" class="wl-pick ${!F.kind ? "on" : ""}" data-ok="">모든 분류 ${D.total}</button>${Object.keys(D.kinds).map((k) => `<button type="button" class="wl-pick ${F.kind === k ? "on" : ""}" data-ok="${k}">${esc(D.kinds[k])} ${D.by_kind[k] || 0}</button>`).join("")}</div>
      <dl class="wl-one-kv od-kv"><div><dt>미해결</dt><dd class="${D.total ? "red" : ""}">${D.total}건</dd></div><div><dt>${D.idle_days}일 넘게 진행 없음</dt><dd class="${D.idle_n ? "red" : ""}">${D.idle_n}건</dd></div><div><dt>가장 오래된 건</dt><dd>${D.oldest_days != null ? D.oldest_days + "일째" : '<span class="muted">-</span>'}</dd></div></dl>
      <p class="small muted" style="margin:6px 0 0">접수한 지 1개월이 지나도 완료하지 않은 지원 건입니다(${esc(D.cut)} 이전 접수, 기타는 건이 아니라 들어가지 않습니다). 오래된 순으로 보입니다. 완료 처리하면 이 목록에서 빠집니다.</p></div>
    ${D.rows.length ? D.rows.map((i) => { const op = !!S.odOpen[i.id], L = i.last_log; return `<div class="card od-card ${i.idle ? "idle" : ""}" data-od="${i.id}">
      <div class="inc-r1">${wlChip(i.kind)}<span class="chip critical">${i.days}일째</span>${i.idle ? `<span class="chip warning">진행 없음 ${i.idle_days}일</span>` : ""}<a class="od-title" href="#/incident/${i.id}"><b>${esc(i.title || "(제목 없음)")}</b></a></div>
      <div class="small muted">${incPlace(i)} · 접수 ${dt(i.opened_at)} · 담당 ${esc(i.owner_name || "-")}</div>
      <dl class="inc-kv od-prog"><dt>마지막 진행</dt><dd>${L ? `<span class="nowrap">${dt(L.work_at)}</span> ${wlChip(L.kind)} <span class="pre">${esc(L.body)}</span> <span class="small muted">· ${esc(L.created_name)} · ${i.idle_days}일 전 · 진행 기록 ${i.log_n}줄</span>` : '<span class="muted">진행 기록이 없습니다.</span>'}</dd>
        <dt>벤더 케이스</dt><dd>${i.cases.length ? i.cases.map((k) => `<span class="inc-case">${esc(k.vendor)} ${esc(k.case_no)} ${caseChip(k)}${k.next_check ? ` <span class="small muted">확인일 ${esc(k.next_check)}</span>` : ""}</span>`).join(" ") : '<span class="muted">없음</span>'}</dd>
        <dt>의견</dt><dd>${incNotesFold(i.id, i.note_n, i.note_new, incNotesHtml(i.notes, i.id, D.can_write, D.me_id, D.can_manage, false) + (i.note_n > i.notes.length ? `<a class="small" href="#/incident/${i.id}">의견 ${i.note_n}개 모두 보기</a>` : ""))}</dd></dl>
      ${op ? `<ul class="eq-hist-ev inc-logs od-recent">${i.recent.map((l) => `<li class="${l.is_auto ? "inc-auto" : ""}"><span class="muted nowrap">${dt(l.work_at)}</span> ${l.is_auto ? "" : wlChip(l.kind)} <span class="pre">${esc(l.body)}</span> <span class="small muted">· ${esc(l.created_name)}</span></li>`).join("") || '<li class="muted">기록이 없습니다.</li>'}</ul>` : ""}
      <div class="inc-acts"><a class="btn sm primary" href="#/incident/${i.id}">건 열기 · 이어 적기</a><button type="button" class="btn sm" data-odx="${i.id}" aria-expanded="${op}">${op ? "최근 진행 접기" : "최근 진행 3줄 보기"}</button></div></div>`; }).join("")
    : `<div class="card"><div class="empty"><div class="big">${I.ok}</div>${D.total ? "거른 조건에 맞는 미해결 건이 없습니다." : "1개월 넘게 풀리지 않은 건이 없습니다."}</div></div>`}`;
    $$("[data-nt]", v).forEach((t) => { if (keepNotes[t.dataset.nt]) t.value = keepNotes[t.dataset.nt]; });
    const re = async () => { try { await load(); } catch (e) { toast(e.message, "err"); } };
    $("#od-print", v).onclick = () => mrsPrintView("미해결 장애 및 작업", [(D.customers.find((x) => x.id === +F.customer_id) || {}).name, (D.owners.find((x) => x.id === +F.owner_id) || {}).name, F.idle ? "진행 없는 건만" : "", F.unread ? "읽지 않은 의견이 있는 건만" : ""].filter(Boolean).join(" · "), v, { drop: ".od-notebox" });
    $("#od-c", v).onchange = (e) => { F.customer_id = +e.target.value || ""; re(); }; $("#od-o", v).onchange = (e) => { F.owner_id = +e.target.value || ""; re(); };
    $("#od-idle", v).onchange = (e) => { F.idle = e.target.checked ? 1 : ""; re(); };
    $("#od-unread", v).onchange = (e) => { F.unread = e.target.checked ? 1 : ""; re(); };
    $$("[data-ok]", v).forEach((b) => b.onclick = () => { F.kind = b.dataset.ok; re(); });
    $$("[data-odx]", v).forEach((b) => b.onclick = () => { S.odOpen[b.dataset.odx] = !S.odOpen[b.dataset.odx]; re(); });
    incNotesBind(v, re);
  };
  await load();
}

// 장비 이력 화면에 넣는 작업 일지 묶음 (최근 8줄)
function wlEquipHtml(h) {
  const w = h.worklog; if (!w) return "";
  const bk = w.by_kind || {};
  return `<div class="eq-hist-one"><div><div class="eq-hist-h">작업 일지 <span class="small muted" style="font-weight:400">${w.total}건${w.total ? " · " + Object.keys(WL_KIND).filter((k) => bk[k]).map((k) => `${WL_KIND[k]} ${bk[k]}`).join(", ") : ""}</span>
    ${can("worklog.write") ? ` <button class="btn sm" data-wlnew="${h.customer_id}:${h.site_id || ""}:${h.id}">${I.plus} 이 장비에 기록</button>` : ""}${w.total ? ` <button class="btn sm" data-wlall="${h.customer_id}:${h.id}" data-name="${esc(h.name)}">모두 보기</button>` : ""}</div>
    ${w.rows.length ? `<ul class="eq-hist-ev">${w.rows.slice(0, 8).map((r) => `<li><span class="muted nowrap">${dt(r.work_at)}</span> ${wlChip(r.kind)} ${esc(r.body)} <span class="small muted">· ${esc(r.created_name)}</span>${wlThumbs(r)}</li>`).join("")}</ul>` : '<div class="small muted">아직 기록이 없습니다.</div>'}</div></div>`;
}
