/* MRS 화면 · 고객 목록과 고객 화면: 담당자, 장비, 사이트·점검 이력, 스캔 파일, 제출 회사, 현장용 출력
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 고객 · 전산담당자 · 장비 ─────────────────────────
// 고객 현황표: 평소에는 내가 정/부로 맡은 고객만, 필요하면 전체·미배정·다른 담당자 고객을 봅니다.
const roleChip = (r) => r === "main" ? '<span class="chip sent">정</span>' : r === "sub" ? '<span class="chip gray">부</span>' : "";
const healthCell = (h) => {
  if (!h) return '<span class="small muted">로그 없음</span>';
  const parts = [];
  if (h.crit) parts.push(`<span class="chip critical">위험 ${h.crit}</span>`);
  if (h.warn) parts.push(`<span class="chip warning">요주의 ${h.warn}</span>`);
  if (!parts.length) parts.push('<span class="chip normal">정상</span>');
  return parts.join(" ");
};
async function pageCustomers(v, id) {
  if (id) return customerDetail(v, +id);
  const users = can("customer.edit") ? await api("users").catch(() => []) : [];
  const mgrU = can("user.manage") || S.me.role === "manager"; // 정 담당 지정은 관리자·팀장
  if (!S.custScope || S.custScope === "mine") S.custScope = mgrU ? "all" : "main"; // 관리자·팀장은 전체부터, 엔지니어는 내 정 사이트부터
  v.innerHTML = `<div class="card"><div class="row" style="flex-wrap:wrap;gap:8px">
      <div class="tabs" style="margin:0;border:0" id="sc">${[["main", "정 (내가 정 담당)"], ["sub", "부 (그 외 모든 사이트)"], ...(S.me.role === "manager" ? [["team", "우리 부서 고객"]] : []), ["all", "전체"], ["unassigned", "정 담당 미지정"], ["ended", "계약 종료"]].map(([k, l]) => `<button data-sc="${k}" class="${S.custScope === k ? "on" : ""}">${l}</button>`).join("")}</div>
      ${users.length ? `<select id="su" style="max-width:180px"><option value="">담당자별 정 사이트…</option>${users.filter((u) => u.is_active).map((u) => `<option value="user:${u.id}" ${S.custScope === "user:" + u.id ? "selected" : ""}>${esc(u.full_name || u.username)} (정 ${u.assigned.main})</option>`).join("")}</select>` : ""}
      <input type="search" id="cq" placeholder="고객명·주소 검색" style="max-width:240px">
      <span class="right"></span>${can("customer.edit") ? `<button class="btn sm" id="legacy">${I.link} PMS 고객 불러오기</button>${can("equipment.edit") ? `<button class="btn sm" id="pms-eq">${I.link} CMS 동기화 (고객·센터·장비)</button>` : ""}<a class="btn sm" href="#/sitesplit">${I.server} 센터별 장비 배분</a><button class="btn sm primary" id="new-c">＋ 신규 고객</button>` : ""}</div>
    <div id="sum" class="row small muted" style="margin-top:10px;gap:14px"></div>
    <div style="overflow:auto;margin-top:8px"><table class="t cust-t"><thead><tr><th>고객</th><th>정 담당</th><th style="text-align:center">운영 장비</th><th>현재 상태 (최신 로그)</th><th>최근 로그</th><th>최근 보고서</th><th>다음 정기점검</th><th style="text-align:center">내 담당</th></tr></thead><tbody id="cl"></tbody></table></div></div>`;
  let rows = [];
  const load = async () => { $("#cl").innerHTML = '<tr><td colspan="8" class="muted">불러오는 중…</td></tr>'; rows = await api("customers?scope=" + encodeURIComponent(S.custScope)); draw(); };
  const draw = () => {
    const q = $("#cq").value.trim();
    const list = rows.filter((c) => !q || c.name.includes(q) || (c.address || "").includes(q) || (c.site || "").includes(q));
    const eqs = list.reduce((a, c) => a + c.equipment_count, 0), bad = list.filter((c) => c.health && (c.health.crit || c.health.warn)).length;
    $("#sum").innerHTML = `<span>고객 <b>${list.length}</b>곳</span><span>운영 장비 <b>${eqs}</b>대</span><span>문제 있는 고객 <b style="color:var(--red-t)">${bad}</b>곳</span>${(() => { const n = list.filter((c) => c.inspect?.state === "overdue").length; return n ? `<span>정기점검 기한 지남 <b style="color:var(--red-t)">${n}</b>곳</span>` : ""; })()}`;
    $("#cl").innerHTML = list.map((c) => `<tr data-c="${c.id}" style="cursor:pointer">
      <td><a class="rlink" href="#/customers/${c.id}"><b>${esc(c.name)}</b></a> ${c.linked ? '<span class="chip gray" style="font-size:11.5px">PMS</span>' : ""}${c.cms_linked ? '<span class="chip pms" style="font-size:11.5px" title="CMS 거래처와 이어진 고객">CMS</span>' : ""}${modeChip(c.report_mode)}${c.ended ? ` <span class="chip gray" style="font-size:11.5px">계약 종료 ${esc(c.ended.at)}</span>${c.ended.purge_due ? ' <span class="chip warning" style="font-size:11.5px">정리 후보</span>' : ""}` : ""}<div class="small muted">${esc(c.site || c.address || "")}</div></td>
      <td class="small">${c.main ? `<b>${esc(c.main.name)}</b>` : '<span class="muted">없음</span>'}</td>
      <td style="text-align:center"><b>${c.equipment_count}</b>대${(c.self_count || 0) + c.percall_count + c.adhoc_count || c.maint_off_count ? `<div class="small">${(c.self_count || 0) + c.percall_count + c.adhoc_count ? `<span class="chip eqc-percall" style="font-size:11.5px" title="유지보수 대상 밖: 자체 지원 ${c.self_count || 0} · 퍼콜 ${c.percall_count} · 기타 ${c.adhoc_count}">대상 밖 ${(c.self_count || 0) + c.percall_count + c.adhoc_count}</span>` : ""}${c.maint_off_count ? ` <span class="chip eqc-off" style="font-size:11.5px">유지보수 중단 ${c.maint_off_count}</span>` : ""}</div>` : ""}${c.disposed_count ? `<div class="small muted">파기 ${c.disposed_count}</div>` : ""}</td>
      <td>${c.equipment_count ? healthCell(c.health) : '<span class="small muted">장비 없음</span>'}</td>
      <td class="small">${c.health?.last_log ? esc(c.health.last_log) : "-"}</td>
      <td class="small">${c.last_report ? `${esc(c.last_report.date || "")} ${esc(c.last_report.type)}<div>${chip(c.last_report.status, (S.catalog?.status || {})[c.last_report.status])}</div>` : '<span class="muted">-</span>'}</td>
      <td class="small">${dueCell(c.inspect)}</td>
      <td style="text-align:center;white-space:nowrap">${c.my_role ? roleChip(c.my_role) : ""}
        ${c.my_role === "main" ? `<button class="btn sm" data-as="${c.id}" data-k="none">정 해제</button>` : can("customer.edit") && (!c.main || mgrU) ? `<button class="btn sm" data-as="${c.id}" data-k="main">${c.main ? "정 가져오기" : "정 담당하기"}</button>` : ""}</td></tr>`).join("")
      || `<tr><td colspan="8" class="empty">${$("#cq").value.trim() ? `'${esc($("#cq").value.trim())}' 검색 결과가 없습니다.` : S.custScope === "main" ? `내가 정 담당인 고객이 아직 없습니다.<div style="margin-top:10px"><button class="btn sm primary" data-goscope="unassigned">정 담당 미지정 고객 보기</button> <button class="btn sm" data-goscope="all">전체 고객 보기</button></div>` : S.custScope === "unassigned" ? "모든 고객에 정 담당이 있습니다." : S.custScope === "ended" ? "계약 종료로 표시한 고객이 없습니다." : `고객이 없습니다.${can("customer.edit") ? '<div style="margin-top:10px"><button class="btn sm primary" data-gonew>＋ 신규 고객 등록</button></div>' : ""}`}</td></tr>`;
    $$("[data-goscope]", v).forEach((b) => b.onclick = () => $(`[data-sc="${b.dataset.goscope}"]`, v).click());
    $("[data-gonew]", v) && ($("[data-gonew]", v).onclick = () => $("#new-c").click());
    $$("[data-c]", v).forEach((r) => r.onclick = (e) => { if (!e.target.closest("select,button,a")) location.hash = "#/customers/" + r.dataset.c; });
    $$("[data-as]", v).forEach((b) => b.onclick = (e) => busy(b, async () => {
      e.stopPropagation();
      try { await api(`customers/${b.dataset.as}/assign`, { method: "POST", body: { kind: b.dataset.k } }); toast(b.dataset.k === "none" ? "정 담당을 해제했습니다. 이 고객은 이제 부 사이트입니다." : "정 담당으로 지정했습니다.", "ok"); load(); }
      catch (err) { toast(err.message, "err"); }
    }));
  };
  $$("[data-sc]", v).forEach((b) => b.onclick = () => { S.custScope = b.dataset.sc; $$("[data-sc]", v).forEach((x) => x.classList.toggle("on", x === b)); if ($("#su")) $("#su").value = ""; load(); });
  $("#su") && ($("#su").onchange = () => { if (!$("#su").value) return; S.custScope = $("#su").value; $$("[data-sc]", v).forEach((x) => x.classList.remove("on")); load(); });
  $("#cq").oninput = draw;
  $("#new-c") && ($("#new-c").onclick = () => customerForm(null, async (c) => { await api(`customers/${c.id}/assign`, { method: "POST", body: { kind: "main" } }).catch(() => {}); location.hash = "#/customers/" + c.id; }));
  $("#legacy") && ($("#legacy").onclick = () => legacyDialog(load));
  $("#pms-eq") && ($("#pms-eq").onclick = () => pmsSyncDialog(load));
  await load();
}

/* ---------- 포함 항목 고르기 (보고서·현장 점검표 공용) ----------
   점검 정보·점검 대상 등 '필수'는 항상 들어가고, 나머지는 체크한 것만 문서에 들어갑니다. 로그에 결과가 없는 항목은 고를 수 없습니다 */
function incHtml(items) {
  const groups = [], by = {};
  items.forEach((it) => { if (!by[it.group]) { by[it.group] = []; groups.push(it.group); } by[it.group].push(it); });
  const row = (it) => `<label class="inc-i${it.avail ? "" : " na"}${it.locked ? " lock" : ""}"><input type="checkbox" class="inc-c" value="${esc(it.key)}" data-g="${esc(it.group)}" data-l="${esc(it.label)}" data-z="${it.zone || ""}" data-no="${it.no || 0}" ${it.locked || (it.on && it.avail) ? "checked" : ""} ${it.locked || !it.avail ? "disabled" : ""} ${it.verdict && it.avail ? 'data-v="1"' : ""}>
        ${it.zone ? `<span class="inc-no off" title="문서에 나오는 순서 (체크한 순서)"></span><span class="inc-mv" hidden><button type="button" data-incmv="-1" aria-label="${esc(it.label)} 순서 앞으로" title="앞 번호로">▲</button><button type="button" data-incmv="1" aria-label="${esc(it.label)} 순서 뒤로" title="뒤 번호로">▼</button></span>` : ""}<span class="grow">${it.tag ? `<span class="inc-tag">${esc(it.tag)}</span> ` : ""}<b>${esc(it.label)}</b> <span class="small muted">${it.cmd ? `<code>${esc(it.sub)}</code>` : esc(it.sub)}</span></span>
        ${it.locked ? '<span class="chip">필수</span>' : !it.avail ? `<span class="chip gray">${it.key === "eng_sign" ? "등록된 서명 없음" : "로그 없음"}</span>` : it.basis ? `<span class="chip warning" title="이 항목에서 주의·위험으로 판정한 결과 수">판정 근거 ${it.basis}건</span>` : ""}</label>`;
  return `<div class="row small muted inc-ordbar"><span class="grow"><span class="inc-no demo">1</span> 번호는 <b>체크한 순서</b>이고, 그 순서대로 문서에 나옵니다. 번호 옆 <b>▲ ▼</b>로 순서를 한 칸씩 옮길 수 있습니다. 체크를 풀면 뒤 번호가 당겨지고, 다시 체크하면 맨 뒤 번호를 받습니다. 표지·점검 이력·종합 판정·필수 항목은 자리가 정해져 있어 번호가 없습니다.</span><button type="button" class="btn sm ghost" data-incord>번호를 목록 순서로 되돌리기</button></div><div class="inc-list">${groups.map((g) => {
    const its = by[g], sel = its.filter((i) => !i.locked && i.avail);
    return `<fieldset class="inc-g"><legend><span>${esc(g)}</span>${sel.length > 1 ? `<button type="button" class="btn sm ghost" data-incg="${esc(g)}">모두 켜기/끄기</button>` : ""}</legend>
      ${its.filter((it) => !it.cmd || it.avail).map(row).join("")}${its.some((it) => it.cmd && !it.avail) ? `<details class="inc-na"><summary>로그에 없는 명령어 ${its.filter((it) => it.cmd && !it.avail).length}개 보기 (고를 수 없음)</summary><div class="inc-g2">${its.filter((it) => it.cmd && !it.avail).map(row).join("")}</div></details>` : ""}</fieldset>`;
  }).join("")}</div>
    <div class="hint-box inc-warn" hidden></div>`;
}
/* 켠 항목 목록: 번호 없는 항목(화면 순서) + 구역별로 체크한 순서. 이 순서가 그대로 저장되어 문서 순서가 됩니다 */
const incOn = (root) => { const o = ($(".inc-list", root) || {})._incOrd || {}, z = [].concat(o.a || [], o.b || [], o.c || []); return $$(".inc-c:checked:not(:disabled)", root).filter((x) => !x.dataset.z).map((x) => x.value).concat(z); };
function incBind(root, onChange) {
  const warn = () => {
    const off = $$('.inc-c[data-v="1"]:not(:checked)', root).map((x) => x.dataset.l), w = $(".inc-warn", root); if (!w) return;
    w.hidden = !off.length; w.innerHTML = off.length ? `${I.info}<span><b>종합 판정의 근거가 되는 항목을 뺐습니다</b> · ${off.map(esc).join(", ")}<br>판정 결과는 그대로지만 그 근거가 문서에 보이지 않습니다.</span>` : "";
  };
  // 순서 번호: 구역(a 종합 · b 장비별 현황 · c 점검 명령어)마다 체크한 순서를 기억
  const zs = () => $$(".inc-c:not(:disabled)", root).filter((x) => x.dataset.z);
  const ord = ($(".inc-list", root) || root)._incOrd = { a: [], b: [], c: [] };
  const fromList = () => { ["a", "b", "c"].forEach((z) => { ord[z] = zs().filter((x) => x.dataset.z === z && x.checked).map((x) => x.value); }); };
  zs().filter((x) => x.checked).sort((p, q) => (+p.dataset.no || 9999) - (+q.dataset.no || 9999)).forEach((x) => ord[x.dataset.z].push(x.value)); // 저장된 번호대로 시작
  const paint = () => zs().forEach((x) => { const row = x.closest(".inc-i"), n = row.querySelector(".inc-no"), mv = row.querySelector(".inc-mv"), l = ord[x.dataset.z], i = l.indexOf(x.value); if (n) { n.textContent = i < 0 ? "" : i + 1; n.classList.toggle("off", i < 0); }
    if (mv) { mv.hidden = i < 0 || l.length < 2; const [up, dn] = mv.querySelectorAll("button"); up.disabled = i <= 0; dn.disabled = i >= l.length - 1; } });
  // ▲ ▼: 같은 구역 안에서 앞·뒤 번호와 자리를 바꿉니다
  $$("[data-incmv]", root).forEach((b) => b.addEventListener("click", (e) => { e.preventDefault(); e.stopPropagation(); const x = b.closest(".inc-i").querySelector(".inc-c"), l = ord[x.dataset.z], i = l.indexOf(x.value), j = i + (+b.dataset.incmv); if (i < 0 || j < 0 || j >= l.length) return; [l[i], l[j]] = [l[j], l[i]]; paint(); onChange && onChange(); }));
  const sync = (x) => { if (!x.dataset.z) return; const l = ord[x.dataset.z], i = l.indexOf(x.value); if (x.checked && i < 0) l.push(x.value); if (!x.checked && i >= 0) l.splice(i, 1); };
  $$("[data-incg]", root).forEach((b) => b.onclick = () => { const cs = $$(`.inc-c:not(:disabled)`, root).filter((x) => x.dataset.g === b.dataset.incg); const all = cs.every((x) => x.checked); cs.forEach((x) => { x.checked = !all; sync(x); }); paint(); warn(); onChange && onChange(); });
  $$(".inc-c", root).forEach((x) => x.addEventListener("change", () => { sync(x); paint(); warn(); onChange && onChange(); }));
  $("[data-incord]", root) && ($("[data-incord]", root).onclick = () => { fromList(); paint(); onChange && onChange(); });
  paint(); warn();
}
/* 스캔 파일 관리 창: 고객의 스캔 전체(보고서에 붙은 것 + 고객에 붙여 둔 것). 보기·내려받기·교체·삭제, 보고서에 연결·떼기, 기간·연결 여부로 거르기.
   opt.report 를 주면 그 보고서에 연결하는 용도(붙여 둔 스캔만 보여 주고 [이 보고서에 연결]) */
/* 서명받은 문서를 이 고객의 양식으로 등록 (보고서 화면의 서명본·종이 서명 스캔 줄) */
/* 스캔 자동 판독: 현장에서 손으로 체크한 스캔을 AI 가 읽어 육안 점검 결과를 제안 → 엔지니어가 스캔과 대조해 고치고 [확인 후 반영].
   AI 가 읽지 못한 칸은 빈칸으로 두고, 빈칸은 반영하지 않습니다 (지금 값 그대로) */
async function scanReadDialog(R, fileId, reload) {
  const C = S.catalog, url = apiUrl(`reports/${R.id}/files/${fileId}`) + "&view=1";
  let D = null; try { D = await api(`reports/${R.id}/files/${fileId}/read`); } catch (_) {}
  if (!D) {
    if (!(await confirmBox("이 스캔 그림을 Claude(AI)로 보내 육안 점검 표시를 읽습니다.\n\n· 스캔에는 종이에 인쇄된 고객·장비 이름이 그대로 보입니다(그림은 가릴 수 없습니다).\n· 읽은 값은 제안입니다. 스캔과 대조해 확인한 뒤에만 점검 건에 반영됩니다.\n· 또렷하지 않은 칸은 빈칸으로 둡니다.\n\n보낼까요?", "보내서 읽기"))) return;
    const w = modal(`<h3>🔎 스캔 읽는 중…</h3><p class="small muted">스캔 크기에 따라 1분쯤 걸릴 수 있습니다.</p>`);
    try { D = await api(`reports/${R.id}/files/${fileId}/read`, { method: "POST", body: {} }); } catch (e) { w.remove(); return toast(e.message, "err"); }
    w.remove();
  }
  const P = D.proposal, cur = D.current || {}, opts = (v) => `<option value=""></option>` + C.visual_choices.map((c) => `<option ${c === v ? "selected" : ""}>${esc(c)}</option>`).join("");
  const m = modal(`<h3>🔎 스캔 자동 판독 · 확인</h3>
    <p class="small muted" style="margin-top:0">AI 가 스캔에서 읽은 <b>제안</b>입니다. <a href="${url}" target="_blank" rel="noopener"><b>스캔 열기</b></a>로 종이와 대조해 틀린 칸을 고친 뒤 반영하세요. <b>빈칸은 반영하지 않고</b> 지금 값을 그대로 둡니다. ${esc(P.model || "")} · ${dt(P.at)}${P.applied_at ? ` · 전에 ${esc(P.applied_by || "")} 님이 ${dt(P.applied_at)}에 반영` : ""}</p>
    ${P.no_table ? `<div class="missing" style="margin-bottom:8px">이 스캔에서 육안 점검 표를 찾지 못했습니다. 스캔을 보면서 직접 골라 주세요.</div>` : ""}
    ${(P.unread || []).length ? `<div class="hint-box" style="margin-bottom:8px">${I.warn}<span><b>확실히 읽지 못한 칸 ${P.unread.length}곳</b> (빈칸으로 두었습니다): ${P.unread.map(esc).join(", ")}</span></div>` : ""}
    <div class="fm-body"><div class="tbl-wrap"><table class="t sr-t"><thead><tr><th>점검 항목</th>${D.equipments.map((e) => `<th>System ${e.seq}<div class="small muted">${esc(e.name)}</div></th>`).join("")}</tr></thead>
      <tbody>${C.visual_items.map(([k, l]) => `<tr><td>${esc(l)}</td>${D.equipments.map((e) => { const v = ((P.eq || {})[e.id] || {})[k] || "", now = (cur[e.id] || {})[k] || ""; return `<td class="${v ? "" : "sr-empty"}"><select data-sr="${e.id}" data-k="${k}" aria-label="${esc(l)} · System ${e.seq}">${opts(v)}</select>${now && now !== v ? `<div class="small muted">지금 값: ${esc(now)}</div>` : ""}</td>`; }).join("")}</tr>`).join("")}</tbody></table></div>
    <label class="f" style="margin-top:10px">손글씨 메모 (특이사항 · 조치 내용)</label><textarea id="sr-memo" style="min-height:70px" placeholder="AI 가 읽은 손글씨 메모입니다. 스캔과 대조해 고치세요.">${esc(P.memo || "")}</textarea>
    <label class="row small" style="margin-top:6px"><input type="checkbox" id="sr-mc"> 이 메모를 엔지니어 의견 끝에 붙이기</label></div>
    <label class="row small" style="margin-top:10px"><input type="checkbox" id="sr-ok"> <b>스캔과 대조해 확인했습니다.</b> 위 값을 이 점검 건의 육안 점검에 반영합니다.</label>
    <div class="actions"><button class="btn ghost" id="sr-again" title="스캔을 다시 AI 로 보내 읽습니다">다시 읽기</button><button class="btn" data-close>닫기</button><button class="btn primary" id="sr-go">확인 후 반영</button></div>`, "wide fm");
  $$("[data-sr]", m).forEach((x) => x.onchange = () => x.parentElement.classList.toggle("sr-empty", !x.value));
  $("#sr-again", m).onclick = (e) => busy(e.target, async () => { await api(`reports/${R.id}/files/${fileId}/read`, { method: "POST", body: {} }); m.remove(); scanReadDialog(R, fileId, reload); });
  $("#sr-go", m).onclick = (e) => busy(e.target, async () => {
    if (!$("#sr-ok", m).checked) return toast("스캔과 대조해 확인했다는 체크를 해 주세요.", "err");
    const values = {}; $$("[data-sr]", m).forEach((x) => { if (x.value) (values[x.dataset.sr] = values[x.dataset.sr] || {})[x.dataset.k] = x.value; });
    const r = await api(`reports/${R.id}/files/${fileId}/read`, { method: "PUT", body: { confirmed: true, values, memo: $("#sr-memo", m).value, memo_to_comment: $("#sr-mc", m).checked } });
    m.remove(); await reload(`육안 점검 ${r.applied}칸을 반영했습니다. ④ 육안 점검에서 다시 확인하고 ⑤ 엔지니어 의견을 적은 뒤 ⑥ 최종 확정을 누르세요.`);
  });
}
function asFormDialog(R, fileId) {
  const f = (R.sign_files || []).find((x) => x.id === fileId) || {}, canAp = can("customer.edit");
  const m = modal(`<h3>서명받은 문서를 고객 전용 양식으로 등록</h3>
    <p class="small muted" style="margin-top:0"><b>${esc(f.filename || "")}</b> 을(를) <b>${esc(R.customer_name)}</b>의 양식으로 등록합니다. 이 문서는 MRS가 만든 것이라, 파일을 다시 읽지 않고 이 보고서의 <b>구성 정보(항목·순서·표)</b>를 그대로 양식으로 옮깁니다. 서명받은 파일은 양식의 원본으로 함께 보관됩니다.</p>
    <div class="fm-body">
    <label class="f" for="af-name">양식 이름</label><input type="text" id="af-name" maxlength="200" placeholder="${esc(R.customer_name + " " + R.report_type_label + " (서명본 " + R.report_no + ")")}">
    ${R.form_name ? `<label class="f">양식의 바탕</label><div class="seg eqc" role="radiogroup" aria-label="양식의 바탕"><label><input type="radio" name="af-b" value="form" checked><span>고객 전용 양식 '${esc(R.form_name)}'의 설계</span></label><label><input type="radio" name="af-b" value="standard"><span>표준 보고서 구성</span></label></div><div class="small muted" style="margin-top:4px">이 보고서는 표준 보고서와 고객 전용 양식 문서를 함께 만들었습니다. 서명받은 문서에 맞는 쪽을 고르세요.</div>` : ""}
    <ul class="small muted" style="margin:10px 0 0;padding-left:18px"><li>고객 값·점검 결과·<b>서명 이미지·서명 일시</b>는 양식에 굳지 않습니다. 이 양식으로 보고서를 만들 때마다 새로 채워지고, 서명란은 빈칸으로 나옵니다.</li><li>등록한 뒤 <b>[고객 전용 양식]</b> 편집 화면에서 칸·항목·순서를 고치고, AI에게 고쳐 달라고 할 수 있습니다.</li><li>양식 설계에 같은 종류가 없는 항목(점검 범위, 장비 요약 지표, 시스템 사용률, 점검 명령어별 결과)은 자동으로 옮겨지지 않습니다. 결과 창에서 알려 드립니다.</li></ul>
    ${canAp ? `<label class="row small" style="margin-top:10px"><input type="checkbox" id="af-ap"> 등록하면서 이 고객의 <b>${esc(R.report_type_label)}</b> 양식으로 바로 지정 (지정 이후에 만드는 보고서부터 적용, 이미 만든 보고서는 그대로)</label>` : ""}</div>
    <div class="actions"><button class="btn" data-close>닫기</button><button class="btn primary" id="af-go">양식으로 등록</button></div>`, "wide fm");
  $("#af-go", m).onclick = (e) => busy(e.target, async () => {
    const r = await api(`reports/${R.id}/as-form`, { method: "POST", body: { file_id: fileId, name: $("#af-name", m).value.trim(), base: ($("[name=af-b]:checked", m) || {}).value || "", apply: !!$("#af-ap", m)?.checked } });
    m.remove();
    const d = modal(`<h3>양식으로 등록했습니다</h3><p style="margin-top:0"><b>${esc(r.form.name)}</b></p>
      <div class="small">만든 방법: ${esc(r.how)}</div><div class="small">${r.applied ? "이 고객의 양식으로 지정했습니다. 지금부터 만드는 보고서에 적용됩니다." : "아직 이 고객에 지정하지 않았습니다. [양식 보관함]에서 [이 양식 지정]을 누르면 적용됩니다."}</div>
      ${r.not_carried.length ? `<div class="inc-warn" style="margin-top:10px"><b>양식에 옮기지 못한 항목</b>: ${esc(r.not_carried.join(", "))}<div class="small" style="margin-top:4px">양식 설계에 같은 종류의 섹션이 없습니다. 필요하면 양식 편집 화면에서 표로 더하세요.</div></div>` : ""}
      <div class="actions"><button class="btn" data-close>닫기</button><button class="btn" id="af-box">🗂 양식 보관함</button><a class="btn primary" href="#/templates/${r.form.id}" id="af-open">양식 열기·수정</a></div>`);
    $("#af-open", d).addEventListener("click", () => d.remove());
    $("#af-box", d).onclick = () => { d.remove(); formBoxDialog({ id: R.customer_id, name: R.customer_name }); };
  });
}
/* 양식 보관함: 이 고객의 양식을 한곳에서 (고객 전용 양식 · 고객 표준 양식 · 현장용 출력으로 저장한 양식) */
function formBoxDialog(c, done) {
  const edF = can("template.manage"), edC = can("customer.edit") || can("report.edit"), edP = can("report.edit"); let changed = false, D = null;
  const m = modal(`<h3>🗂 양식 보관함 · ${esc(c.name)}</h3><p class="small muted" style="margin-top:0">이 고객의 양식을 한곳에서 봅니다. 양식은 <b>지정한 뒤에 만드는 보고서</b>부터 적용되고, 이미 만든 보고서는 바뀌지 않습니다.</p>
    <div class="fm-body" id="fb-body"><div class="small muted">불러오는 중…</div></div><div class="actions"><button class="btn" data-close>닫기</button></div>`, "wide fm");
  const act = async (fn, msg) => { try { await fn(); changed = true; await load(); msg && toast(msg, "ok"); } catch (e) { toast(e.message, "err"); } };
  const draw = () => {
    const own = D.forms.filter((f) => !f.shared), sh = D.forms.filter((f) => f.shared);
    const frow = (f) => `<tr><td data-l="양식"><b>${esc(f.name)}</b> ${f.from_signed ? '<span class="chip">서명본에서 등록</span>' : ""}${f.shared ? '<span class="chip gray">공용</span>' : ""}${f.applied.length ? `<span class="chip normal" title="${esc(f.applied.join(", "))}">적용 중 · ${esc(f.applied.join(", "))}</span>` : ""}<div class="small muted">${esc(f.source_name ? "원본 " + f.source_name : "원본 파일 없음")} · 섹션 ${f.sections}개</div></td>
      <td data-l="종류" class="small">${esc(f.type_label)}</td><td data-l="만든 날" class="small">${esc(f.created_at || "-")}<div class="muted">고침 ${esc(f.updated_at || "-")}</div></td><td data-l="마지막 사용" class="small">${f.last_used ? esc(f.last_used) + `<div class="muted">보고서 ${f.reports}건</div>` : '<span class="muted">아직 안 씀</span>'}</td>
      <td class="fb-act"><a class="btn sm" href="#/templates/${f.id}" data-go>${edF ? "열기·수정" : "보기"}</a>${edF && !f.shared ? ` <button class="btn sm ghost" data-fcp="${f.id}">복사</button>` : ""}${edF && f.shared ? ` <button class="btn sm ghost" data-fim="${f.id}" title="이 고객 전용으로 복사해 따로 고칠 수 있게 합니다">이 고객용으로 가져오기</button>` : ""}${edC ? (f.applied.length ? ` <button class="btn sm ghost" data-fun="${f.id}">지정 해제</button>` : ` <button class="btn sm ghost" data-fap="${f.id}">이 양식 지정</button>`) : ""}${edF && !f.shared ? ` <button class="btn sm danger" data-fdel="${f.id}">삭제</button>` : ""}</td></tr>`;
    const tbl = (rows) => `<div class="tbl-wrap"><table class="t scan-t"><thead><tr><th>양식</th><th>종류</th><th>만든 날</th><th>마지막 사용</th><th></th></tr></thead><tbody>${rows.map(frow).join("")}</tbody></table></div>`;
    $("#fb-body", m).innerHTML = `
      <label class="f">고객 전용 양식 (${own.length})</label><div class="small muted" style="margin-bottom:4px">고객이 쓰던 양식 파일이나 서명받은 문서에서 만든 양식입니다. 칸·항목·순서는 [열기·수정]에서 고칩니다.</div>
      ${own.length ? tbl(own) : '<div class="small muted">이 고객 전용 양식이 없습니다. 보고서 화면의 서명 문서 줄에서 [양식으로 등록]을 누르거나, [고객 전용 양식] 메뉴에서 양식 파일을 올려 만드세요.</div>'}
      ${sh.length ? `<label class="f" style="margin-top:14px">공용 양식 (${sh.length})</label><div class="small muted" style="margin-bottom:4px">모든 고객이 함께 쓰는 양식입니다. 이 고객만 다르게 고치려면 [이 고객용으로 가져오기]로 복사하세요.</div>${tbl(sh)}` : ""}
      <label class="f" style="margin-top:14px">고객 표준 양식 · 기본 (${D.includes.length})</label><div class="small muted" style="margin-bottom:4px">문서 종류별 기본 구성입니다. [점검 시작]에서 양식을 따로 고르지 않으면 이 구성으로 현장용 출력과 보고서가 나옵니다.</div>
      ${D.includes.length ? `<div class="tbl-wrap"><table class="t scan-t"><tbody>${D.includes.map((x) => `<tr><td data-l="종류"><b>${esc(x.label)}</b><div class="small muted">켠 항목 ${x.on}개 · 끈 항목 ${x.off}개</div></td><td class="fb-act">${edC ? `<button class="btn sm" data-ied="${x.type}">수정</button> <button class="btn sm danger" data-idel="${x.type}">지우기</button>` : ""}</td></tr>`).join("")}</tbody></table></div>` : `<div class="small muted">저장한 고객 표준 양식이 없습니다(표준 양식을 씁니다).${edC ? ' <button class="btn sm" data-ied="regular">고객 표준 양식 만들기</button>' : ""}</div>`}
      <label class="f" style="margin-top:14px">고객 표준 양식 · 이름을 붙여 저장한 것 (${D.presets.length})</label><div class="small muted" style="margin-bottom:4px">고객마다 여러 개를 둘 수 있습니다. [점검 시작] 2단계에서 골라 쓰고, 점검 건의 [포함 항목 고르기]나 [현장용 출력] 창에서 이름을 붙여 저장합니다. 고른 항목·순서와, 현장용 빈 양식의 표 칸·추가 표가 들어 있습니다.</div>
      ${D.presets.length ? `<div class="tbl-wrap"><table class="t scan-t"><tbody>${D.presets.map((x) => `<tr><td data-l="구성"><b>${esc(x.name)}</b> ${x.shared ? '<span class="chip gray">공용</span>' : ""}<div class="small muted">${esc(({ regular: "정기점검", special: "특별점검", workplan: "작업계획서" })[x.spec.type] || "")} · 항목 ${x.spec.inc.length}개 · 추가 표 ${x.spec.extra.length}개 · 고침 ${esc((x.updated_at || "-").slice(0, 16))}</div></td><td class="fb-act">${c.equipment ? `<button class="btn sm" data-pop>점검 시작에서 쓰기</button> ` : ""}${edP ? `<button class="btn sm ghost" data-pcp="${x.id}">복사</button> <button class="btn sm danger" data-pdel="${x.id}">삭제</button>` : ""}</td></tr>`).join("")}</tbody></table></div>` : '<div class="small muted">저장한 양식이 없습니다. [현장용 출력] › 빈 양식에서 이름을 정해 저장하세요.</div>'}`;
    const F = (id) => D.forms.find((f) => f.id === +id), P = (id) => D.presets.find((x) => x.id === +id);
    $$("[data-go]", m).forEach((a) => a.addEventListener("click", () => m.remove()));
    $$("[data-fcp]", m).forEach((b) => b.onclick = () => act(() => api(`forms/${b.dataset.fcp}/copy`, { method: "POST", body: {} }), "복사했습니다."));
    $$("[data-fim]", m).forEach((b) => b.onclick = () => act(() => api(`forms/${b.dataset.fim}/copy`, { method: "POST", body: { customer_id: c.id } }), "이 고객용으로 가져왔습니다."));
    $$("[data-fap]", m).forEach((b) => b.onclick = async () => { const f = F(b.dataset.fap); if (await confirmBox(`'${f.name}' 양식을 이 고객의 ${f.type_label} 양식으로 지정할까요? 지금부터 만드는 보고서에 적용됩니다.`, "지정")) act(() => api(`customers/${c.id}/forms`, { method: "POST", body: { report_type: f.report_type, form_id: f.id, note: "양식 보관함에서 지정" } }), "지정했습니다."); });
    $$("[data-fun]", m).forEach((b) => b.onclick = async () => { const f = F(b.dataset.fun); if (await confirmBox(`'${f.name}' 지정을 풀고 표준 양식으로 되돌릴까요? 이미 만든 보고서는 그대로입니다.`, "지정 해제")) act(() => api(`customers/${c.id}/forms`, { method: "POST", body: { report_type: f.report_type, form_id: null, note: "양식 보관함에서 지정 해제" } }), "표준 양식으로 되돌렸습니다."); });
    $$("[data-fdel]", m).forEach((b) => b.onclick = async () => { const f = F(b.dataset.fdel); if (await confirmBox(`'${f.name}' 양식을 삭제할까요?${f.reports ? ` 이 양식으로 만든 보고서 ${f.reports}건의 기록은 남습니다.` : ""}${f.applied.length ? " 지정은 표준 양식으로 되돌아갑니다." : ""}`, "삭제")) act(() => api(`forms/${f.id}`, { method: "DELETE" }), "삭제했습니다."); });
    $$("[data-ied]", m).forEach((b) => b.onclick = () => { m.remove(); incDefaultDialog(c); });
    $$("[data-idel]", m).forEach((b) => b.onclick = async () => { if (await confirmBox("이 고객 표준 양식을 지우고 표준 양식으로 되돌릴까요?", "지우기")) act(() => api(`customers/${c.id}/include`, { method: "PUT", body: { type: b.dataset.idel, reset: true } }), "지웠습니다."); });
    $$("[data-pop]", m).forEach((b) => b.onclick = () => { m.remove(); location.hash = "#/new/" + c.id; toast("[점검 시작] 마지막 단계의 [현장용 출력부터]에서 [빈 양식]을 고르고 [저장한 양식]에서 불러오세요."); });
    $$("[data-pcp]", m).forEach((b) => b.onclick = () => { const x = P(b.dataset.pcp); act(() => api(`customers/${c.id}/sheet-presets`, { method: "POST", body: { name: (x.name + " (복사)").slice(0, 100), shared: false, spec: x.spec } }), "복사했습니다."); });
    $$("[data-pdel]", m).forEach((b) => b.onclick = async () => { const x = P(b.dataset.pdel); if (await confirmBox(`저장한 양식 '${x.name}'${x.shared ? " (공용 — 모든 고객에서 사라집니다)" : ""}을 삭제할까요?`, "삭제")) act(() => api(`customers/${c.id}/sheet-presets/${x.id}`, { method: "DELETE" }), "삭제했습니다."); });
  };
  const load = async () => { D = await api(`customers/${c.id}/form-box`); draw(); };
  const ob = new MutationObserver(() => { if (!document.body.contains(m)) { ob.disconnect(); if (changed && done) done(); } }); ob.observe(document.body, { childList: true, subtree: true });
  load().catch((e) => { $("#fb-body", m).innerHTML = `<div class="missing">${esc(e.message)}</div>`; });
}
function scanDialog(c, opt = {}) {
  const ed = can("report.edit"), R = opt.report || null; let changed = false, D = null;
  const m = modal(`<h3>📎 스캔 파일 · ${esc(c.name)}</h3><p class="small muted" style="margin-top:0">${R ? `이 고객에 올려 둔 스캔 중에서 골라 <b>${esc(R.report_no)}</b> 보고서에 연결합니다.` : "현장 점검표·빈 양식 스캔과 종이 서명본을 고객·보고서별로 관리합니다. 보고서가 아직 없으면 여기에 먼저 올려 두고, 보고서를 만든 뒤 연결하세요."}</p>
    <div class="fm-body">
    <div class="row scan-bar" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
      <div><label class="f" for="sc-from">올린 날 (부터)</label><input type="date" id="sc-from"></div><div><label class="f" for="sc-to">(까지)</label><input type="date" id="sc-to"></div>
      ${R ? "" : `<div><label class="f" for="sc-flt">보고서 연결</label><select id="sc-flt"><option value="">전체</option><option value="r">보고서에 연결됨</option><option value="c">연결 안 됨 (고객에 붙여 둠)</option></select></div>`}
      <span class="grow"></span>${ed ? `<input type="text" id="sc-note" placeholder="메모 (선택, 예: 12월 정기점검 빈 양식)" style="max-width:260px" aria-label="올릴 스캔 메모"><label class="btn sm primary" tabindex="0">＋ 스캔 올리기<input type="file" id="sc-up" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" multiple hidden></label>` : ""}</div>
    <div id="sc-list" style="margin-top:10px"><div class="small muted">불러오는 중…</div></div></div>
    <div class="actions"><span class="small muted grow" id="sc-sum"></span><button class="btn" data-close>닫기</button></div>`, "wide fm");
  const url = (x, view) => apiUrl(x.src === "report" ? `reports/${x.report.id}/files/${x.id}` : `customers/${c.id}/scans/${x.id}/file`) + (view ? "&view=1" : "");
  const draw = () => {
    const flt = ($("#sc-flt", m) || {}).value || (R ? "c" : ""), list = D.scans.filter((x) => !flt || (flt === "r" ? x.src === "report" : x.src === "customer"));
    $("#sc-sum", m).textContent = `전체 ${D.total}개 중 ${list.length}개 표시`;
    $("#sc-list", m).innerHTML = list.length ? `<div class="tbl-wrap"><table class="t scan-t"><thead><tr><th>파일</th><th>종류</th><th>보고서</th><th>올린 사람 · 시각</th><th></th></tr></thead><tbody>${list.map((x) => `<tr>
        <td data-l="파일"><b class="scan-fn">${esc(x.filename)}</b><div class="small muted">${esc([x.format.toUpperCase(), x.pages ? x.pages + "쪽" : "", fmtBytes(x.size)].filter(Boolean).join(" · "))}${x.note ? ` · ${esc(x.note)}` : ""}${x.from_report ? ` · ${esc(x.from_report)}에서 뗌` : ""}</div></td>
        <td data-l="종류" class="small">${esc(x.kind_label)}</td>
        <td data-l="보고서" class="small">${x.report ? `<a href="#/report/${x.report.id}" data-go><b>${esc(x.report.no)}</b></a><div class="muted">${esc(x.report.type_label)}${x.report.date ? " · " + esc(x.report.date) : ""}</div>` : (ed && !R && D.reports.length ? `<select data-att="${x.id}" aria-label="연결할 보고서" style="max-width:220px"><option value="">연결 안 됨 · 보고서 고르기…</option>${D.reports.map((r) => `<option value="${r.id}">${esc(r.no)}${r.date ? " · " + esc(r.date) : ""}</option>`).join("")}</select>` : '<span class="chip gray">연결 안 됨</span>')}</td>
        <td data-l="올린 사람" class="small">${esc(x.by || "-")}<div class="muted">${esc(x.at)}</div></td>
        <td style="white-space:nowrap"><a class="btn sm" href="${url(x, true)}" target="_blank" rel="noopener">보기</a> <a class="btn sm ghost" href="${url(x)}">내려받기</a>${ed && R && x.src === "customer" ? ` <button class="btn sm primary" data-attr="${x.id}">이 보고서에 연결</button>` : ""}${ed && !R && x.kind === "sheet" ? ` <label class="btn sm ghost" tabindex="0">교체<input type="file" data-rep="${x.key}" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" hidden></label>${x.src === "report" ? ` <button class="btn sm ghost" data-det="${x.key}">떼기</button>` : ""} <button class="btn sm danger" data-del="${x.key}">지우기</button>` : ""}</td></tr>`).join("")}</tbody></table></div>`
      : `<div class="empty"><div class="big">📎</div>${D.total ? "조건에 맞는 스캔이 없습니다." : "올린 스캔이 없습니다."}</div>`;
    const by = (k) => D.scans.find((x) => x.key === k), act = async (fn, msg) => { try { const r = await fn(); changed = true; await load(); msg && toast(msg, "ok"); return r; } catch (e) { toast(e.message, "err"); } };
    $$("[data-go]", m).forEach((a) => a.addEventListener("click", () => m.remove()));
    $$("[data-att]", m).forEach((s) => s.onchange = () => { if (s.value) act(() => api(`customers/${c.id}/scans/${s.dataset.att}/attach`, { method: "POST", body: { report_id: +s.value } }), "보고서에 연결했습니다."); });
    $$("[data-attr]", m).forEach((b) => b.onclick = () => act(() => api(`customers/${c.id}/scans/${b.dataset.attr}/attach`, { method: "POST", body: { report_id: R.id } }), "이 보고서에 연결했습니다."));
    $$("[data-rep]", m).forEach((i) => i.onchange = () => { const f = i.files[0], x = by(i.dataset.rep); i.value = ""; if (!f) return; const fd = new FormData(); fd.append("file", f); act(() => api(x.src === "report" ? `reports/${x.report.id}/files/${x.id}/replace` : `customers/${c.id}/scans/${x.id}/replace`, { method: "POST", form: fd }), "교체했습니다."); });
    $$("[data-det]", m).forEach((b) => b.onclick = async () => { const x = by(b.dataset.det); if (await confirmBox(`${x.report.no} 보고서에서 이 스캔을 뗄까요? 파일은 남고 '연결 안 됨'으로 바뀝니다.`, "떼기")) act(() => api(`reports/${x.report.id}/files/${x.id}/detach`, { method: "POST", body: {} }), "보고서에서 뗐습니다."); });
    $$("[data-del]", m).forEach((b) => b.onclick = async () => { const x = by(b.dataset.del); if (await confirmBox(`'${x.filename}' 스캔을 지울까요? 지운 파일은 되돌릴 수 없습니다.`, "지우기")) act(() => api(x.src === "report" ? `reports/${x.report.id}/files/${x.id}` : `customers/${c.id}/scans/${x.id}`, { method: "DELETE" }), "지웠습니다."); });
  };
  const load = async () => { const q = [$("#sc-from", m).value ? "from=" + $("#sc-from", m).value : "", $("#sc-to", m).value ? "to=" + $("#sc-to", m).value : ""].filter(Boolean).join("&"); D = await api(`customers/${c.id}/scans${q ? "?" + q : ""}`); draw(); };
  ["#sc-from", "#sc-to"].forEach((s) => $(s, m).onchange = () => load().catch((e) => toast(e.message, "err")));
  $("#sc-flt", m) && ($("#sc-flt", m).onchange = draw);
  $("#sc-up", m) && ($("#sc-up", m).onchange = async (e) => { const fs = [...e.target.files]; e.target.value = ""; if (!fs.length) return; const fd = new FormData(); fs.forEach((f) => fd.append("file[]", f)); fd.append("note", $("#sc-note", m).value.trim());
    try { await api(`customers/${c.id}/scans`, { method: "POST", form: fd }); changed = true; $("#sc-note", m).value = ""; await load(); toast(`스캔 ${fs.length}개를 올렸습니다. 보고서를 만든 뒤 [보고서 고르기]로 연결하세요.`, "ok"); } catch (err) { toast(err.message, "err"); } });
  const ob = new MutationObserver(() => { if (!document.body.contains(m)) { ob.disconnect(); if (changed && opt.done) opt.done(); } }); ob.observe(document.body, { childList: true, subtree: true });
  load().catch((e) => { $("#sc-list", m).innerHTML = `<div class="missing">${esc(e.message)}</div>`; });
}
/* 보고서 화면 카드: 제출 회사 (다른 회사 이름으로 내는 보고서). 고객 기본을 따르거나 이 보고서만 바꿉니다 */
function vendorCard(R, editable) {
  const X = R.vendor; if (!X) return "";
  return `<div class="card" style="margin-top:16px"><div class="row" style="gap:10px;flex-wrap:wrap"><h3 style="margin:0">🏢 제출 회사</h3>
      <span class="chip ${X.other ? "sent" : "gray"}">${esc(X.name)}</span><span class="small muted grow">${X.sel === null ? (X.customer_default ? "고객 기본 제출 회사" : "자사") : "이 보고서에서 고름"} · 표지·머리띠 로고·꼬리말·서명란 소속·메일 인사말에 이 회사가 적힙니다</span>
      ${editable ? `<select id="vd-sel" aria-label="제출 회사" style="max-width:260px"><option value="">불러오는 중…</option></select>` : ""}</div>
    ${X.other ? `<div class="small muted" style="margin-top:6px">※ 다른 회사 이름으로 내는 보고서입니다. 문서에는 담당 엔지니어의 메일 주소 대신 제출 회사 메일(등록한 경우)만 적습니다. 메일을 보내는 계정 주소는 바뀌지 않습니다.</div>` : ""}</div>`;
}
function vendorBind(R, reload) {
  const s = $("#vd-sel"); if (!s || !R.vendor) return; const X = R.vendor;
  api("vendors").then((V) => {
    const cur = X.sel === null ? "" : String(X.sel);
    s.innerHTML = `<option value="">고객 기본을 따름 (${esc(X.customer_default || V.own)})</option><option value="0">자사 (${esc(V.own)})</option>` + V.vendors.filter((x) => x.active || String(x.id) === cur).map((x) => `<option value="${x.id}">${esc(x.name)}${x.active ? "" : " (사용 중지)"}</option>`).join("") + '<option value="new">＋ 직접 적기…</option>';
    s.value = cur;
    s.onchange = async () => {
      let nm = ""; // 직접 적기: 회사 이름을 받아 그 이름으로 (없던 회사면 제출 회사 목록에 올라감)
      if (s.value === "new") { nm = await new Promise((res) => { const m = modal(`<h3>점검 회사 직접 적기</h3><label class="f" for="vd-nm">회사 이름</label><input type="text" id="vd-nm" maxlength="100" placeholder="보고서에 적힐 회사 이름">
        <p class="small muted">적은 회사는 제출 회사 목록에 올라가 다음부터 고를 수 있습니다. 주소·로고는 시스템 설정의 제출 회사에서 채웁니다.</p><div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="vd-ok">이 이름으로</button></div>`);
        let v = ""; $("#vd-ok", m).onclick = () => { v = $("#vd-nm", m).value.trim(); if (!v) return toast("회사 이름을 적어 주세요.", "err"); m.remove(); res(v); };
        new MutationObserver((_, o) => { if (!m.isConnected) { o.disconnect(); res(v); } }).observe(document.body, { childList: true, subtree: true }); $("#vd-nm", m).focus(); });
        if (!nm) { s.value = cur; return; } }
      const done = ["completed", "sent"].includes(R.status);
      if (done && !(await confirmBox("제출 회사를 바꾸면 문서가 달라지므로 보고서가 검토 단계로 돌아갑니다. 바꾼 뒤 [보고서 생성]과 최종 확정을 다시 해 주세요. 바꿀까요?", "바꾸기"))) { s.value = cur; return; }
      try { await api(`reports/${R.id}/vendor`, { method: "PUT", body: nm ? { vendor_name: nm } : { vendor_id: s.value === "" ? null : +s.value } }); await reload("제출 회사를 바꿨습니다. [보고서 생성]을 다시 누르면 파일에 반영됩니다."); } catch (e) { toast(e.message, "err"); s.value = cur; }
    };
  }).catch(() => { s.innerHTML = '<option value="">목록을 불러오지 못했습니다</option>'; });
}
/* 시스템 설정: 제출 회사 목록 (등록·수정·로고·사용 중지·삭제) */
function vendorAdmin(box) {
  const draw = (V) => {
    box.innerHTML = V.vendors.length ? `<div class="tbl-wrap"><table class="t"><thead><tr><th>회사</th><th>주소 · 연락처</th><th>로고</th><th>사용</th><th></th></tr></thead><tbody>${V.vendors.map((x) => `<tr><td><b>${esc(x.name)}</b>${x.active ? "" : ' <span class="chip gray">사용 중지</span>'}</td>
        <td class="small">${esc(x.address || "-")}<div class="muted">${esc([x.tel, x.email].filter(Boolean).join(" · ") || "연락처 없음")}</div></td>
        <td>${x.has_logo ? `<img src="${apiUrl(`vendors/${x.id}/logo`)}&t=${Date.now()}" alt="${esc(x.name)} 로고" style="max-height:26px;max-width:130px;vertical-align:middle">` : '<span class="small muted">없음 (회사 이름 글자로 표시)</span>'}</td>
        <td class="small">고객 ${x.customers} · 보고서 ${x.reports}</td>
        <td style="white-space:nowrap"><button class="btn sm" data-ved="${x.id}">수정</button> <label class="btn sm" tabindex="0">로고 올리기<input type="file" data-vlg="${x.id}" accept=".png,.jpg,.jpeg,image/png,image/jpeg" hidden></label>${x.has_logo ? ` <button class="btn sm ghost" data-vlx="${x.id}">로고 지우기</button>` : ""} <button class="btn sm danger" data-vrm="${x.id}">삭제</button></td></tr>`).join("")}</tbody></table></div>`
      : '<div class="small muted">등록된 제출 회사가 없습니다. 모든 문서가 자사 이름으로 나옵니다.</div>';
    const call = async (fn, msg) => { try { draw(await fn()); msg && toast(msg, "ok"); } catch (e) { toast(e.message, "err"); } };
    const form = (x) => formModal(x ? "제출 회사 수정" : "제출 회사 등록", [["name", "회사명 (문서에 적히는 이름)", "text", true, true], ["address", "주소 (꼬리말·메일 서명에 적힘)", "text", false, true], ["tel", "대표 전화"], ["email", "대표 메일 (문서의 엔지니어 메일 자리에 적힘, 비우면 빈칸)"]].concat(x ? [["active", "새 점검 건·고객에서 고를 수 있음 (끄면 사용 중지)", "check", false, true]] : []),
      x || { active: true }, async (d) => { draw(x ? await api("vendors/" + x.id, { method: "PUT", body: d }) : await api("vendors", { method: "POST", body: d })); toast("저장했습니다.", "ok"); });
    $$("[data-ved]", box).forEach((b) => b.onclick = () => form(V.vendors.find((x) => String(x.id) === b.dataset.ved)));
    $$("[data-vlg]", box).forEach((i) => i.onchange = () => { const f = i.files[0]; i.value = ""; if (!f) return; const fd = new FormData(); fd.append("file", f); call(() => api(`vendors/${i.dataset.vlg}/logo`, { method: "POST", form: fd }), "로고를 올렸습니다."); });
    $$("[data-vlx]", box).forEach((b) => b.onclick = () => call(() => api(`vendors/${b.dataset.vlx}/logo`, { method: "DELETE" }), "로고를 지웠습니다."));
    $$("[data-vrm]", box).forEach((b) => b.onclick = async () => { if (await confirmBox("이 제출 회사를 지울까요? 고객이나 보고서에서 쓰고 있으면 지울 수 없습니다.", "지우기")) call(() => api("vendors/" + b.dataset.vrm, { method: "DELETE" }), "지웠습니다."); });
    const add = $("#vd-add"); if (add) add.onclick = () => form(null);
  };
  api("vendors").then(draw).catch((e) => { box.innerHTML = `<div class="missing">${esc(e.message)}</div>`; });
}
/* 보고서 화면 카드: 지금 구성 요약 + [포함 항목 고르기] */
function incCard(R, editable) {
  const X = R.include; if (!X) return "";
  const sel = X.items.filter((i) => !i.locked), on = sel.filter((i) => i.on && i.avail), off = sel.filter((i) => i.avail && !i.on), na = sel.filter((i) => !i.avail && !i.cmd);
  const names = (l, n = 6) => l.slice(0, n).map((i) => esc(i.label)).join(", ") + (l.length > n ? ` 외 ${l.length - n}` : "");
  return `<div class="card inc-card" style="margin-top:16px"><div class="row"><h3 style="margin:0">📑 양식 · 포함 항목</h3><span class="small muted grow">표지·점검 이력·종합 판정·장비별 현황·점검 명령어 결과 중 문서에 넣을 것을 고릅니다. 현장용 출력과 최종 보고서(PPT·엑셀·PDF)가 같이 따릅니다</span>
      ${editable ? '<button class="btn sm" id="inc-edit">포함 항목 고르기</button>' : ""}</div>
    <div class="inc-sum small"><span class="chip">필수 ${X.items.filter((i) => i.locked).length}</span><span class="chip normal">포함 ${on.length}</span>${off.length ? `<span class="chip warning">제외 ${off.length}</span>` : ""}
      <span class="chip ${R.std_form ? "normal" : "gray"}">${R.std_form ? "고객 표준 양식 · " + esc(R.std_form.name) : X.custom ? "이 점검 건에서 고름" : X.customer_default ? "고객 표준 양식 · 기본" : "표준 양식"}</span>
      ${off.length ? `<span class="muted">제외: ${names(off)}</span>` : ""}${na.length ? `<span class="muted">로그 없음: ${names(na, 4)}</span>` : ""}</div>
    ${X.has_form ? `<div class="small muted" style="margin-top:6px">※ 고객 전용 양식 파일은 양식이 구성을 정하므로 이 선택을 따르지 않습니다. 표준 보고서에만 적용됩니다.</div>` : ""}</div>`;
}
function incDialog(R, reload) {
  const X = R.include, canDef = can("report.edit") || can("customer.edit");
  const m = modal(`<h3>보고서 포함 항목</h3><p class="small muted" style="margin-top:0">체크한 항목만 보고서(PPT·엑셀·PDF)에 들어갑니다. <b>필수</b> 항목은 뺄 수 없고, 이번 로그에 결과가 없는 항목은 <b>로그 없음</b>으로 표시되어 고를 수 없습니다.</p>
    <div class="bl-ps" style="margin-bottom:8px"><select id="inc-ps" aria-label="고객 표준 양식 불러오기"><option value="">고객 표준 양식 불러오기…</option></select><span class="small muted">불러오면 이 점검 건의 포함 항목과 순서가 그 양식대로 바뀝니다.</span></div>
    <div class="fm-body">${incHtml(X.items)}</div>
    <div class="bl-ps" style="margin-top:10px"><input type="text" id="inc-name" maxlength="100" placeholder="이름을 정해 고객 표준 양식으로 저장 (비우면 이 점검 건에만 적용)" aria-label="고객 표준 양식 이름" style="flex:1;min-width:260px" value="${esc(R.std_form ? R.std_form.name : "")}"><label class="small" title="체크하면 다른 고객에서도 고를 수 있습니다"><input type="checkbox" id="inc-sh"> 공용</label></div>
    ${canDef ? `<label class="row small" style="margin-top:8px"><input type="checkbox" id="inc-def"> 이 구성을 <b>${esc(R.customer_name)}</b>의 ${esc(R.report_type_label)} <b>기본</b> 고객 표준 양식으로도 저장 (양식을 고르지 않은 새 점검 건이 이렇게 나옵니다)</label>` : ""}
    <div class="actions">${X.custom ? '<button class="btn ghost" id="inc-reset">고객 표준 양식으로 되돌리기</button>' : ""}<button class="btn" data-close>취소</button><button class="btn primary" id="inc-save">저장</button></div>`, "wide fm");
  incBind(m);
  const done = "포함 항목을 저장했습니다. [보고서 생성]을 다시 누르면 파일에 반영됩니다.";
  api(`customers/${R.customer_id}/sheet-presets`).then((r) => { const ty = R.report_type === "custom" ? "regular" : R.report_type; $("#inc-ps", m).insertAdjacentHTML("beforeend", r.presets.filter((x) => x.spec.type === ty).map((x) => `<option value="${x.id}">${esc(x.name)}${x.shared ? " (공용)" : ""}</option>`).join("")); }).catch(() => {});
  $("#inc-ps", m).onchange = (e) => { const v = +e.target.value; if (!v) return; busy(e.target, async () => { await api(`reports/${R.id}/include`, { method: "PUT", body: { std_form_id: v } }); m.remove(); await reload("고객 표준 양식을 불러왔습니다. 현장용 출력과 보고서가 이 양식을 따릅니다."); }); };
  $("#inc-save", m).onclick = (e) => busy(e.target, async () => { const nm = $("#inc-name", m).value.trim(); await api(`reports/${R.id}/include`, { method: "PUT", body: { on: incOn(m), save_default: !!$("#inc-def", m)?.checked, save_as: nm, save_shared: $("#inc-sh", m).checked } }); m.remove(); await reload(nm ? `포함 항목을 저장하고 고객 표준 양식 '${nm}'(으)로도 저장했습니다.` : done); });
  $("#inc-reset", m) && ($("#inc-reset", m).onclick = (e) => busy(e.target, async () => { await api(`reports/${R.id}/include`, { method: "PUT", body: { reset: true } }); m.remove(); await reload("고객 표준 양식으로 되돌렸습니다."); }));
}
/* 고객 화면: 보고서 종류별 기본 구성 (로그와 무관하게 미리 정해 둠) */
async function incDefaultDialog(c) {
  const T = [["regular", "정기점검"], ["special", "특별점검"], ["workplan", "작업계획서"], ["sheet", "현장 점검표"]]; let type = "regular", X = null;
  const m = modal(`<h3>고객 표준 양식 · ${esc(c.name)}</h3><p class="small muted" style="margin-top:0">이 고객의 보고서·현장 점검표에 기본으로 넣을 항목을 미리 정해 둡니다. 새 점검 건는 이 구성대로 체크되어 나오고, 보고서마다 따로 바꿀 수 있습니다. 실제 문서에는 그때 로그에 결과가 있는 항목만 들어갑니다.</p>
    <div class="seg eqc" role="radiogroup" aria-label="종류">${T.map(([v, t], i) => `<label><input type="radio" name="incd-t" value="${v}" ${i ? "" : "checked"}><span>${t}</span></label>`).join("")}</div>
    <div class="fm-body" id="incd-body" style="margin-top:10px"></div>
    <div class="actions"><button class="btn ghost" id="incd-reset">MRS 기본으로</button><button class="btn" data-close>닫기</button><button class="btn primary" id="incd-save">저장</button></div>`, "wide fm");
  const load = async () => { X = await api(`customers/${c.id}/include?type=${type}`); $("#incd-body", m).innerHTML = `<div class="small muted" style="margin-bottom:6px">${X.customer_default ? "저장된 고객 표준 양식입니다." : "아직 저장한 양식이 없어 표준 양식을 보여 줍니다."}</div>` + incHtml(X.items); incBind($("#incd-body", m)); };
  $$("[name=incd-t]", m).forEach((r) => r.onchange = () => { type = r.value; load(); });
  $("#incd-save", m).onclick = (e) => busy(e.target, async () => { await api(`customers/${c.id}/include`, { method: "PUT", body: { type, on: incOn(m) } }); toast("고객 표준 양식을 저장했습니다.", "ok"); await load(); });
  $("#incd-reset", m).onclick = (e) => busy(e.target, async () => { await api(`customers/${c.id}/include`, { method: "PUT", body: { type, reset: true } }); toast("표준 양식으로 되돌렸습니다.", "ok"); await load(); });
  await load();
}
/* 사이트 = 점검 이력 대장 (mrs_site). 고객마다 보통 1개, 지역별로 나뉘면 2개 이상.
   · 처음에는 대장부터: 지난 점검(MRS 이전)은 한 줄씩 직접 쳐서 넣고, 고치고 지울 수 있음 (엑셀 올리기·여러 줄 붙여 넣기는 없음)
   · 점검할 때: [점검 시작]에서 장비의 소속 사이트 대장이 자동으로 골라지고, 2개 이상이면 고름. 최종 확정하면 고른 대장에 한 줄 자동
   · 문서(보고서·현장 점검표)의 '점검 이력' 표 = 고른 대장의 점검일 기준 최근 3년 + 이번 점검 줄
   고객 화면의 [사이트 · 점검 이력] 창과 점검 건 화면의 '점검 이력' 카드가 같은 자료를 봅니다 */
const HX_RESULT = [["", "기록 없음"], ["normal", "정상"], ["warning", "주의"], ["critical", "위험"]];
const hxCanEdit = () => can("customer.edit") || can("report.edit");
// 한 줄 넣기·고치기. sid = 넣을 대장, sites = 이 고객의 대장 목록 (2개 이상이면 고칠 때 다른 대장으로 옮길 수 있음)
function historyForm(c, h, done, sid, sites = []) {
  if (!h && !sid) return toast("점검 이력 대장(사이트)을 먼저 만들어 주세요.", "err"); // 대장 없이 저장하면 길을 못 찾던 오류 막기
  const mv = h && sites.length > 1 ? [["site_id", "대장 (다른 사이트의 대장으로 옮기려면 바꿉니다)", sites.map((x) => [x.id, x.name])]] : [];
  return formModal(h ? (h.auto ? "이력 수정 (보고서에서 온 줄은 주요 내용만)" : "이력 수정") : "과거 이력 넣기",
    (h?.auto ? [["note", `주요 내용 (비우면 보고서 요약 '${esc(h.summary || "-")}' 을 씁니다. 고쳐도 보고서 원본은 바뀌지 않습니다)`, "textarea", false, true]]
      : [["date", "점검일", "date", true], ["kind", "구분 (정기점검·특별점검·장애 처리 등)", "text", true], ["engineer", "점검자"], ["result", "결과", HX_RESULT], ["note", "주요 내용", "textarea", false, true]]).concat(mv),
    h ? { ...h, site_id: sid } : { kind: "정기점검" },
    async (d) => { await api(h ? "history/" + h.id : `sites/${sid}/history`, { method: h ? "PUT" : "POST", body: d }); await done(); });
}
async function historyDelete(h, done) {
  if (!await confirmBox(`${h.date} ${h.kind} 이력을 지울까요?${h.auto ? `\n\n보고서${h.report_no ? " " + h.report_no : ""} 확정으로 자동으로 쌓인 줄입니다. 대장에서만 지워지고 보고서는 그대로 남습니다.` : ""}`, "지우기")) return;
  await api("history/" + h.id, { method: "DELETE" }); toast("지웠습니다.", "ok"); await done();
}
const hxSrc = (h) => h.auto ? `<span class="chip normal" title="보고서 확정으로 자동 입력">자동</span>${h.report_id ? ` <a class="small" href="#/report/${h.report_id}" data-hxgo>${esc(h.report_no)}</a>` : ""}` : '<span class="chip gray">직접 입력</span>';
// 사이트 만들기·고치기
function siteForm(c, st, done) {
  return formModal(st ? "사이트 수정" : "사이트 만들기", [["name", "사이트 이름 (예: 본사, 대전센터)", "text", true], ["note", "메모 (선택)"]], st || {},
    async (d) => { const r = await api(st ? "sites/" + st.id : `customers/${c.id}/sites`, { method: st ? "PUT" : "POST", body: d }); await done(r); });
}
// 고객의 사이트와 대장. opt.siteId = 처음 열 대장, opt.done = 무엇이든 바뀐 뒤 부름
async function historyDialog(c, opt = {}) {
  const ed = hxCanEdit(); let all = false, sites = [], sid = opt.siteId || null, tab = opt.tab === "wl" ? "wl" : "hx"; // tab: 점검 이력(대장) / 지원 이력(작업 일지)
  const m = modal(`<h3>사이트 · 점검 이력 대장 · ${esc(c.name)}</h3>
    <ol class="small muted hx-how"><li><b>사이트마다 점검 이력 대장이 하나</b>입니다. 보통 1개이고, 지역별로 나뉘면 사이트를 더 만듭니다. 장비가 어느 사이트인지는 장비 수정 창의 '소속 사이트'에서 고릅니다.</li>
      <li><b>처음에는 대장부터</b> 씁니다. 지난 점검은 [＋ 과거 이력 넣기]로 한 줄씩 직접 넣고, 넣은 줄은 언제든 [수정] [삭제]합니다.</li>
      <li><b>점검할 때</b> [점검 시작]에서 대장을 고르면, 보고서를 <b>최종 확정</b>할 때 그 대장에 이번 점검이 한 줄 쌓입니다. 문서에는 고른 대장의 <b>최근 3년</b>이 들어갑니다.</li></ol>
    <div id="hx-sites"></div><div class="fm-body" id="hx-body"></div>
    <div class="actions"><button class="btn" data-close>닫기</button>${ed ? '<button class="btn primary" id="hx-add">＋ 과거 이력 넣기</button>' : ""}</div>`, "wide fm");
  const after = async () => { await load(); if (opt.done) opt.done(); };
  const load = async () => {
    sites = await api(`customers/${c.id}/sites`); if (!sites.find((x) => x.id === sid)) sid = (sites[0] || {}).id || null;
    const cur = sites.find((x) => x.id === sid);
    $("#hx-add", m) && ($("#hx-add", m).hidden = tab === "wl"); // 사이트가 없어도 보임: 누르면 '기본' 대장을 만들고 넣음 (2026-12-11 이력 없는 고객에서 저장 오류)
    $("#hx-sites", m).innerHTML = !sites.length ? "" : `<div class="row hx-sitebar"><div class="tabs" style="margin:0">${sites.map((x) => `<button data-hs="${x.id}" class="${x.id === sid ? "on" : ""}">${esc(x.name)} <span class="eqf-n">${x.rows}</span></button>`).join("")}</div>${ed ? '<button class="btn sm ghost" id="hs-add">＋ 사이트 추가</button>' : ""}</div>
      <div class="row small muted hx-siteinfo"><span>장비 <b>${cur.eq}</b>대 · 이 대장을 쓰는 점검 건 <b>${cur.reports}</b>건${cur.last ? ` · 마지막 점검 ${esc(cur.last)}` : ""}${cur.note ? ` · ${esc(cur.note)}` : ""}</span>
        ${ed ? '<span class="right"></span><button class="btn sm ghost" id="hs-ed">사이트 이름 고치기</button><button class="btn sm ghost danger" id="hs-rm">사이트 지우기</button>' : ""}</div>
      ${can("customer.view") ? `<div class="tabs hx-tabs" role="tablist" style="margin:8px 0 0"><button type="button" role="tab" aria-selected="${tab === "hx"}" data-ht="hx" class="${tab === "hx" ? "on" : ""}">점검 이력 <span class="small muted">(대장 · 고객에게 나가는 문서)</span></button><button type="button" role="tab" aria-selected="${tab === "wl"}" data-ht="wl" class="${tab === "wl" ? "on" : ""}">지원 이력 <span class="small muted">(작업 일지 · 내부용)</span></button></div>` : ""}`;
    $$("[data-ht]", m).forEach((b) => b.onclick = () => { tab = b.dataset.ht; load(); });
    $$("[data-hs]", m).forEach((b) => b.onclick = () => { sid = +b.dataset.hs; all = false; load(); });
    $("#hs-add", m) && ($("#hs-add", m).onclick = () => siteForm(c, null, async (r) => { sid = r.id; await after(); }));
    $("#hs-ed", m) && ($("#hs-ed", m).onclick = () => siteForm(c, cur, after));
    $("#hs-rm", m) && ($("#hs-rm", m).onclick = async () => { if (!await confirmBox(`'${cur.name}' 사이트를 지울까요?\n\n이력 줄이 있거나 이 대장을 쓰는 점검 건이 있으면 지워지지 않습니다. 속한 장비 ${cur.eq}대는 '사이트 정하지 않음'이 됩니다.`, "지우기")) return;
      try { await api("sites/" + cur.id, { method: "DELETE" }); toast("사이트를 지웠습니다.", "ok"); sid = null; await after(); } catch (e) { toast(e.message, "err"); } });
    if (!sid) { $("#hx-body", m).innerHTML = `<div class="empty"><div class="big">🗓️</div>아직 사이트가 없습니다. 사이트를 만들면 그 사이트의 점검 이력 대장이 생깁니다.${ed ? '<div style="margin-top:10px"><button class="btn sm primary" id="hs-first">＋ 사이트 만들기</button></div>' : ""}</div>`;
      $("#hs-first", m) && ($("#hs-first", m).onclick = () => siteForm(c, null, async (r) => { sid = r.id; await after(); })); return; }
    if (tab === "wl") { // 이 사이트의 작업 일지 기록: 이 사이트의 장비를 고른 기록 + 이 사이트로 적은 기록. 대장에는 들어가지 않음
      const w = await api(`sites/${sid}/worklog`);
      $("#hx-body", m).innerHTML = `<div class="row small" style="gap:6px;flex-wrap:wrap;margin-bottom:8px"><b>기록 ${w.total.toLocaleString()}건</b>${Object.entries(WL_KIND).filter(([k]) => w.by_kind[k]).map(([k]) => `<span>${wlChip(k)} ${w.by_kind[k]}</span>`).join("")}<span class="right"></span>${w.total ? '<button type="button" class="btn sm" id="hx-wlall">기록 조회에서 모두 보기</button>' : ""}</div>`
        + (w.rows.length ? `<div class="table-wrap"><table class="t hx hx-wl"><thead><tr><th>일시</th><th>분류</th><th>장비</th><th>내용</th><th>작성자</th></tr></thead><tbody>${w.rows.map((r) => `<tr><td class="nowrap">${dt(r.work_at)}</td><td>${wlChip(r.kind)}</td><td>${r.equipment_name || (r.equipments || []).length ? esc(wlEqNames(r, 2)) : '<span class="muted">-</span>'}</td><td>${esc(String(r.body).split("\n")[0])}${r.incident_id ? ` <a class="small nowrap" href="#/incident/${r.incident_id}" data-hxgo>지원 건 보기</a>` : ""}</td><td class="nowrap">${esc(r.created_name)}</td></tr>`).join("")}</tbody></table></div>${w.total > w.rows.length ? `<div class="small muted" style="margin-top:6px">최근 ${w.rows.length}건만 보입니다.</div>` : ""}`
          : `<div class="empty"><div class="big">🗒️</div>'${esc(cur.name)}' 사이트에 적은 작업 일지 기록이 아직 없습니다. 기록 추가에서 이 사이트의 장비를 고르면 여기에 쌓입니다.</div>`)
        + '<div class="small muted" style="margin-top:8px">지원 이력은 내부용이라 점검 이력 대장과 고객 문서에는 들어가지 않습니다. 두 사이트의 장비를 함께 고른 기록은 두 사이트 모두에 보입니다.</div>';
      $("#hx-wlall", m) && ($("#hx-wlall", m).onclick = () => { S.wlF = { customer_id: c.id, site_id: sid }; m.remove(); if (location.hash === "#/worklog") render(); else location.hash = "#/worklog"; }); // 이미 기록 조회 화면이면 그 자리에서 다시 그림
      $$("[data-hxgo]", m).forEach((x) => x.onclick = () => m.remove());
      return; }
    const d = await api(`sites/${sid}/history${all ? "?all=1" : ""}`);
    $("#hx-body", m).innerHTML = (d.rows.length ? `<div class="table-wrap"><table class="t hx"><thead><tr><th>점검일</th><th>구분</th><th>점검자</th><th>결과</th><th>주요 내용</th><th>입력</th>${ed ? "<th></th>" : ""}</tr></thead><tbody>
      ${d.rows.map((h, i) => `<tr><td class="mono">${esc(h.date || "미확인")}</td><td>${esc(h.kind)}</td><td>${esc(h.engineer)}</td><td>${h.result ? chip(h.result, h.result_label) : '<span class="muted">-</span>'}</td><td>${esc(h.note || h.summary)}</td>
        <td>${hxSrc(h)}</td>
        ${ed ? `<td class="nowrap"><button class="btn sm ghost" data-hxe="${i}">수정</button><button class="btn sm ghost danger" data-hxd="${i}">삭제</button></td>` : ""}</tr>`).join("")}</tbody></table></div>`
      : `<div class="empty"><div class="big">🗓️</div>'${esc(cur.name)}' 대장에 아직 이력이 없습니다. 지난 점검은 아래 [＋ 과거 이력 넣기]로 넣고, 이번 점검부터는 보고서를 최종 확정하면 자동으로 쌓입니다.</div>`)
      + `<div class="row small muted" style="margin-top:8px">${all ? "전체 이력을 보고 있습니다." : `최근 ${d.years}년 (${esc(d.from)} 이후)`}${d.older && !all ? ` · 그 전 이력 ${d.older}건 <button class="btn sm ghost" id="hx-all">모두 보기</button>` : ""}</div>`;
    $("#hx-all", m) && ($("#hx-all", m).onclick = () => { all = true; load(); });
    $$("[data-hxgo]", m).forEach((x) => x.onclick = () => m.remove());
    $$("[data-hxe]", m).forEach((x) => x.onclick = () => historyForm(c, d.rows[+x.dataset.hxe], after, sid, sites));
    $$("[data-hxd]", m).forEach((x) => x.onclick = () => historyDelete(d.rows[+x.dataset.hxd], after));
  };
  $("#hx-add", m) && ($("#hx-add", m).onclick = (e) => busy(e.currentTarget, async () => {
    if (!sid) { const r = await api(`customers/${c.id}/sites`, { method: "POST", body: { name: "기본" } }); sid = r.id; await after(); toast("이 고객의 첫 점검 이력 대장 '기본'을 만들었습니다. 지난 점검을 넣으세요.", "ok"); } // 대장이 없던 고객: 점검 시작 때와 같은 '기본' 대장
    historyForm(c, null, after, sid, sites); }));
  await load();
}
/* 점검 건 화면의 '점검 이력' 카드: 이 문서에 들어갈 이력 표를 그대로 보여 주고, 그 자리에서 과거 줄을 넣고 고치며 이번 점검 줄의 주요 내용을 적습니다 */
function histCard(R) {
  if (R.report_type === "workplan") return "";
  const it = ((R.include || {}).items || []).find((i) => i.key === "history"), on = !it || (it.on && it.avail);
  return `<div class="card" id="sec-hist" style="margin-top:16px"><div class="row"><h3 style="margin:0">🗓️ 점검 이력</h3>
      <span class="chip ${on ? "normal" : "gray"}">${on ? "문서에 포함" : "문서에서 제외됨"}</span><span class="small muted grow">${on ? "아래 표가 보고서의 '점검 이력' 쪽에 그대로 들어갑니다." + (R.form ? " 고객 전용 양식의 점검 이력 표에도 들어갑니다." : "") : "[포함 항목 고르기]에서 '점검 이력'을 켜면 문서에 들어갑니다. 이력은 꺼져 있어도 계속 쌓입니다."}</span></div>
    <div id="hist-box" style="margin-top:10px"><div class="small muted">불러오는 중…</div></div></div>`;
}
async function histCardLoad(R, editable, reload) {
  const box = $("#hist-box"); if (!box) return;
  let d; try { d = await api(`reports/${R.id}/history`); } catch (e) { box.innerHTML = `<div class="small" style="color:var(--red-t)">${esc(e.message)}</div>`; return; }
  const ed = hxCanEdit() && !R.locked, c = { id: R.customer_id, name: R.customer_name, equipment: R.equipments }, cur = d.cur, again = () => histCardLoad(R, editable, reload);
  const pick = editable && ed && d.sites.length > 1; // 대장이 2개 이상이고 확정 전이면 이 점검 건이 쓸 대장을 바꿀 수 있음
  box.innerHTML = `<div class="row hx-led"><span class="small muted">이 점검 건이 쓰는 대장</span>${pick ? `<select id="hx-site">${d.sites.map((x) => `<option value="${x.id}" ${x.id === d.site.id ? "selected" : ""}>${esc(x.name)} (이력 ${x.rows}줄)</option>`).join("")}</select>` : `<b>${esc(d.site.name)}</b>`}
      <span class="small muted">${pick ? "대장을 바꾸면 아래 표와 문서가 그 대장의 이력으로 바뀝니다." : d.sites.length > 1 ? "확정한 뒤에는 대장을 바꿀 수 없습니다." : "이 고객은 대장이 하나입니다. 지역별로 나뉘면 [사이트 관리]에서 사이트를 더 만드세요."}</span></div>
    <ol class="small muted hx-how"><li><b>지난 점검</b>은 '${esc(d.site.name)}' 대장에서 가져옵니다 (점검일 ${esc(d.until)} 기준 최근 ${d.years}년, ${esc(d.from)} 이후). 지금 <b>${d.rows.length}</b>줄${d.older ? `, 그 전 이력 ${d.older}줄은 문서에 넣지 않습니다` : ""}.</li>
      <li>빠진 점검은 [＋ 과거 이력 넣기]로 한 줄씩 직접 넣고, 틀린 줄은 [수정] [삭제]합니다. 여기서 고치면 이 대장을 쓰는 다음 보고서에도 그대로 나옵니다.</li>
      <li><b>이번 점검</b> 줄은 맨 아래에 자동으로 붙고, <b>최종 확정</b>하면 '${esc(d.site.name)}' 대장에 한 줄 쌓입니다.</li></ol>
    <div class="table-wrap"><table class="t hx"><thead><tr><th style="width:44px">No.</th><th>점검일</th><th>구분</th><th>점검자</th><th>결과</th><th>주요 내용</th><th>입력</th>${ed ? "<th></th>" : ""}</tr></thead><tbody>
      ${d.rows.map((h, i) => `<tr><td class="mono">${i + 1}</td><td class="mono">${esc(h.date || "미확인")}</td><td>${esc(h.kind)}</td><td>${esc(h.engineer)}</td><td>${h.result ? chip(h.result, h.result_label) : '<span class="muted">-</span>'}</td><td>${esc(h.note || h.summary)}</td><td>${hxSrc(h)}</td>
        ${ed ? `<td class="nowrap"><button class="btn sm ghost" data-hxe="${i}">수정</button><button class="btn sm ghost danger" data-hxd="${i}">삭제</button></td>` : ""}</tr>`).join("")}
      ${cur ? `<tr class="hx-cur"><td class="mono">${d.rows.length + 1}</td><td class="mono">${esc(cur.date || "-")}</td><td>${esc(cur.kind)}</td><td>${esc(cur.engineer)}</td><td>${cur.result ? chip(cur.result, cur.result_label) : '<span class="muted">-</span>'}</td>
        <td>${editable ? `<div class="row" style="gap:6px;flex-wrap:nowrap"><input id="hx-cur-note" maxlength="500" value="${esc(cur.note)}" placeholder="${esc(cur.summary ? "비우면: " + cur.summary : "이번 점검의 주요 내용 (예: 디스크 1개 교체, 이상 없음)")}" style="min-width:180px;flex:1"><button class="btn sm" id="hx-cur-save">저장</button></div>
          <div class="small" style="margin-top:4px"><button class="btn sm ghost" id="hx-cur-fc" title="⑤ 엔지니어 의견의 첫 줄을 가져옵니다">엔지니어 의견에서 가져오기</button></div>` : esc(cur.note || cur.summary)}</td>
        <td><span class="chip sent">이번 점검</span></td>${ed ? "<td></td>" : ""}</tr>` : ""}</tbody></table></div>
    ${ed ? `<div class="row" style="gap:6px;margin-top:10px;flex-wrap:wrap"><button class="btn sm" id="hx-add2">＋ 과거 이력 넣기</button><button class="btn sm ghost" id="hx-all2">대장 전체 보기 · 사이트 관리</button></div>` : ""}`;
  $$("[data-hxe]", box).forEach((b) => b.onclick = () => historyForm(c, d.rows[+b.dataset.hxe], again, d.site.id, d.sites));
  $$("[data-hxd]", box).forEach((b) => b.onclick = () => historyDelete(d.rows[+b.dataset.hxd], again));
  $("#hx-add2") && ($("#hx-add2").onclick = () => historyForm(c, null, again, d.site.id, d.sites));
  $("#hx-all2") && ($("#hx-all2").onclick = () => historyDialog(c, { siteId: d.site.id, done: again }));
  $("#hx-site") && ($("#hx-site").onchange = async (e) => { try { await api(`reports/${R.id}/site`, { method: "PUT", body: { site_id: +e.target.value } }); toast("이 점검 건의 대장을 바꿨습니다.", "ok"); } catch (x) { toast(x.message, "err"); } await again(); });
  const save = (b) => busy(b, async () => { await api(`reports/${R.id}/history-note`, { method: "PUT", body: { note: $("#hx-cur-note").value } }); toast("이번 점검 줄의 주요 내용을 저장했습니다.", "ok"); await again(); });
  $("#hx-cur-save") && ($("#hx-cur-save").onclick = (e) => save(e.currentTarget));
  $("#hx-cur-note") && ($("#hx-cur-note").onkeydown = (e) => { if (e.key === "Enter") { e.preventDefault(); save($("#hx-cur-save")); } });
  $("#hx-cur-fc") && ($("#hx-cur-fc").onclick = () => { const t = (($("#final") || {}).value || R.final_comment || "").split(/\r?\n/).map((x) => x.trim()).filter((x) => x)[0] || ""; if (!t) return toast("엔지니어 의견이 아직 비어 있습니다.", "err"); $("#hx-cur-note").value = t.slice(0, 500); $("#hx-cur-note").focus(); });
}
/* 서명 그리는 칸 (마우스·손가락·펜). 내 서명 창과 사용자 등록·수정 창이 같이 씁니다 */
function signPad(cv) {
  const g = cv.getContext("2d"); let drawn = false, down = false;
  g.lineWidth = 3; g.lineCap = "round"; g.lineJoin = "round"; g.strokeStyle = "#111827";
  const pos = (e) => { const r = cv.getBoundingClientRect(); return [(e.clientX - r.left) * cv.width / r.width, (e.clientY - r.top) * cv.height / r.height]; };
  cv.addEventListener("pointerdown", (e) => { down = true; drawn = true; cv.setPointerCapture(e.pointerId); const [x, y] = pos(e); g.beginPath(); g.moveTo(x, y); g.lineTo(x + 0.1, y + 0.1); g.stroke(); e.preventDefault(); });
  cv.addEventListener("pointermove", (e) => { if (!down) return; const [x, y] = pos(e); g.lineTo(x, y); g.stroke(); e.preventDefault(); });
  ["pointerup", "pointercancel", "pointerleave"].forEach((t) => cv.addEventListener(t, () => { down = false; }));
  return { drawn: () => drawn, clear: () => { g.clearRect(0, 0, cv.width, cv.height); drawn = false; }, blob: () => new Promise((ok) => cv.toBlob(ok, "image/png")) };
}
/* 서명을 그려서 돌려주는 작은 창 (사용자 등록·수정 창에서). 취소하면 null */
function signDrawDialog(name) {
  return new Promise((done) => {
    let res = null;
    const m = modal(`<h3>서명 직접 그리기</h3><p class="small muted" style="margin-top:0">${name ? `<b>${esc(name)}</b> 님의 서명을 ` : "서명을 "}아래 칸에 그려 주세요 (마우스·손가락·펜). [이 서명 쓰기]를 누른 뒤 사용자 창에서 <b>저장</b>해야 등록됩니다.</p>
      <div class="ms-pad"><canvas id="sd-cv" width="600" height="220" aria-label="서명을 그리는 칸"></canvas></div>
      <div class="actions"><button class="btn ghost" id="sd-clear">다시 그리기</button><button class="btn" data-close>취소</button><button class="btn primary" id="sd-ok">이 서명 쓰기</button></div>`);
    const pad = signPad($("#sd-cv", m));
    $("#sd-clear", m).onclick = () => pad.clear();
    $("#sd-ok", m).onclick = async () => { if (!pad.drawn()) return toast("서명을 먼저 그려 주세요.", "err"); res = await pad.blob(); m.remove(); };
    const iv = setInterval(() => { if (!document.body.contains(m)) { clearInterval(iv); done(res); } }, 150);
  });
}
/* 내 서명 등록: 그림 파일을 올리거나 화면에 직접 그려 미리 등록해 두면 보고서·점검표의 점검자(담당 엔지니어) 서명란에 들어갑니다 */
function mySignDialog() {
  const u = S.me;
  const m = modal(`<h3>내 서명 등록</h3><p class="small muted" style="margin-top:0">미리 등록해 두면 내가 담당 엔지니어인 보고서·현장 점검표의 <b>점검자(담당 엔지니어) 서명란</b>에 자동으로 들어갑니다. 보고서는 <b>최종 확정본</b>부터 들어가고 검토본에는 넣지 않습니다. 보고서마다 [포함 항목]에서 '엔지니어 등록 서명'을 끌 수 있습니다. 서명 아래에는 보고서를 최종 확정한 일시가 찍힙니다.</p>
    <label class="f">지금 등록된 서명</label><div class="sign-pv" id="ms-pv">${u.has_sign ? `<img src="${apiUrl(`users/${u.id}/sign`)}&v=${u.sign_v}" alt="등록된 서명">` : '<span class="small muted">등록된 서명 없음</span>'}</div>
    <label class="f">직접 그리기 <span class="small muted">(마우스·손가락·펜)</span></label>
    <div class="ms-pad"><canvas id="ms-cv" width="600" height="220" aria-label="서명을 그리는 칸"></canvas></div>
    <div class="row" style="margin-top:6px"><button class="btn sm ghost" id="ms-clear">다시 그리기</button><span class="small muted grow">또는 그림 파일(PNG·JPG, 흰 바탕이나 투명 바탕)</span><input type="file" id="ms-file" accept="image/png,image/jpeg"></div>
    <div class="actions">${u.has_sign ? '<button class="btn ghost danger" id="ms-del">등록한 서명 지우기</button>' : ""}<button class="btn" data-close>닫기</button><button class="btn primary" id="ms-save">서명 등록</button></div>`);
  const cv = $("#ms-cv", m), pad = signPad(cv);
  $("#ms-clear", m).onclick = () => pad.clear();
  const after = async (nu, msg) => { S.me = { ...S.me, has_sign: nu.has_sign, sign_v: nu.sign_v }; m.remove(); toast(msg, "ok"); };
  $("#ms-save", m).onclick = (e) => busy(e.target, async () => {
    const f = $("#ms-file", m).files[0]; let blob = f;
    if (!f) { if (!pad.drawn()) throw new Error("서명을 그리거나 그림 파일을 골라 주세요."); blob = await pad.blob(); }
    const fd = new FormData(); fd.append("file", blob, f ? f.name : "sign.png");
    await after(await api(`users/${u.id}/sign`, { method: "POST", form: fd }), "서명을 등록했습니다. 다음에 만드는 보고서부터 들어갑니다.");
  });
  $("#ms-del", m) && ($("#ms-del", m).onclick = async () => { if (!await confirmBox("등록한 서명을 지울까요?", "지우기")) return; await after(await api(`users/${u.id}/sign`, { method: "DELETE" }), "서명을 지웠습니다."); });
}

/* 현장 점검표 (인쇄용 PDF): 장비와 넣을 내용을 골라 점검표를 엽니다. 현장에서 체크·서명한 종이는 보고서 화면에서 스캔으로 올립니다.
   c = 고객(장비 기준) 또는 R = 보고서(보고서 장비 기준). 점검 정보·점검 대상은 항상 들어가고, 나머지는 로그에 있는 내용 중 체크한 것만 들어갑니다 */
function sheetDialog(c, R = null, opt = {}) {
  const eqs = R ? [] : c.equipment.filter((e) => !e.disposed && !e.maint_off);
  if (!R && !eqs.length) return toast("점검표에 넣을 장비가 없습니다. 장비를 먼저 등록하세요.", "err");
  const canDef = can("report.edit") || can("customer.edit"), canPs = can("report.edit"), picked = {}, cid = R ? R.customer_id : c.id;
  const canUse = !!R && can("report.edit") && ["draft", "review"].includes(R.status) && !(R.sign && R.sign.status === "done");
  // 장비별로 점검표에 쓸 로그: SEL[장비] = 고른 로그 ID들 (비면 그 장비는 빈칸으로 인쇄). 처음에는 서버가 정한 기본(이번 점검 최신 로그 / 보고서에 쓴 로그)
  const EQ = R ? (R.equipments || []) : eqs, SEL = {}, upOk = can("log.upload"); let ALL = null;
  // 빈 양식 구성: 표별 칸 이름·빈 줄 수, 추가 표. 저장한 양식을 불러오면 고른 항목과 순서도 같이 바뀝니다
  const B = { tables: {}, extra: [] }; let DEF = null, PS = [], LIM = { cols: 10, rows: 40, extra: 8 }, psInc = null;
  const lockedR = !!(R && (R.locked || ["completed", "sent"].includes(R.status)));
  const m = modal(`<h3>${lockedR ? "점검표 열람용 출력" : "현장용 출력"}</h3>${lockedR ? `<div class="hint-box lock" style="margin-bottom:8px">${I.ok}<span><b>🔒 최종 확정한 보고서입니다.</b> 여기서 무엇을 골라도 보고서와 완료된 문서는 바뀌지 않고, 출력 기록도 남지 않습니다. 완료된 문서는 보고서 화면의 [완료된 문서]에서 받으세요.</span></div>` : ""}<p class="small muted" style="margin-top:0">점검표(PDF)에 넣을 내용을 골라 엽니다. <b>점검 정보·점검 대상 정보·서명란</b>은 항상 들어가고, 나머지는 체크한 것만 들어갑니다.${lockedR ? "" : " 인쇄해서 현장에서 체크하고 서명받은 뒤, 보고서 화면의 <b>[스캔 올리기]</b>로 올려 주세요."}</p>
    <div class="fm-body">
    ${R && R.form ? `<label class="f">양식</label><div class="seg eqc" role="radiogroup" aria-label="양식"><label><input type="radio" name="sh-f" value="std" checked><span>${R.std_form ? "고객 표준 양식 · " + esc(R.std_form.name) : "표준 양식 (이 점검 건의 포함 항목)"}</span></label><label><input type="radio" name="sh-f" value="form"><span>고객 전용 양식 · ${esc(R.form.name)}</span></label></div>` : ""}
    <label class="f">출력 방식</label><div class="seg eqc" role="radiogroup" aria-label="출력 방식">
      <label><input type="radio" name="sh-m" value="log" checked><span>로그 값 포함</span></label><label><input type="radio" name="sh-m" value="blank"><span>빈 양식</span></label></div>
    <div class="small muted" id="sh-mh" style="margin:4px 0 2px"></div>
    ${R ? (() => { const ok = !!R.diagnosis_reviewed && !!String(R.diagnosis || "").trim(); return `<label class="row small sh-diag${ok ? "" : " off"}" id="sh-diagl" style="margin-top:8px"><input type="checkbox" id="sh-diag" ${ok ? "checked" : "disabled"}> <span><b>🩺 진단 의견 넣기</b> — AI 조언을 엔지니어가 검토·확정한 <b>진단 의견</b>을 점검표에 넣습니다. ${ok ? "검토 전의 AI 조언 원문은 넣지 않습니다." : "<b>아직 켤 수 없습니다.</b> 점검 건 화면 ③에서 진단 의견을 <b>검토·확정</b>한 뒤에 켜집니다. 검토하지 않은 AI 내용이 고객 앞 종이에 나가지 않게 하기 위해서입니다."}</span></label>`; })() : ""}
    ${R ? "" : `<label class="f">점검 구분</label><div class="seg eqc" role="radiogroup" aria-label="점검 구분">${[["regular", "정기점검"], ["special", "특별점검"], ["workplan", "작업"]].map(([v, t], i) => `<label><input type="radio" name="sh-t" value="${v}" ${(opt.type ? v === opt.type : !i) ? "checked" : ""}><span>${t}</span></label>`).join("")}</div>
`}
    <label class="f">① 장비 · 로그 (${EQ.length}대)</label><div class="small muted" id="sh-lh" style="margin-bottom:2px"></div>
    <div class="sheet-eqs">${EQ.map((e) => `<div class="sh-eq"><label class="file-row">${R ? "" : `<input type="checkbox" class="sh-e" value="${e.id}" ${!opt.eq || opt.eq.includes(e.id) ? "checked" : ""}>`}<span class="grow"><b>${esc(e.name)}</b> <span class="small muted">${esc(e.model || "")} ${e.serial ? "· S/N " + esc(e.serial) : ""}</span></span><span class="small muted" data-shlog="${e.id}"></span>${R ? "" : eqClassChip(e)}</label><div class="sh-logs" data-sl="${e.id}" hidden></div></div>`).join("")}</div>
    <div id="sh-ps" hidden></div>
    <label class="f" id="sh-inc-l">② 포함 항목</label><div id="sh-inc"><div class="small muted">불러오는 중…</div></div>
    <div id="sh-bl" hidden></div></div>
    ${canDef && !R ? `<label class="row small" id="sh-defl" style="margin-top:10px"><input type="checkbox" id="sh-def"> 이 구성을 이 고객의 현장용 출력 고객 표준 양식으로 저장</label>` : ""}
    ${canUse ? `<label class="row small" id="sh-usel" style="margin-top:10px"><input type="checkbox" id="sh-use" ${opt.logsOnly || (R.status === "draft" && !R.ai_advice) ? "checked" : ""}> 여기서 고른 로그를 <b>이 점검 건의 로그로 정하고 다시 분석</b> (보고서 초안 내용이 이 로그로 바뀝니다)</label>` : ""}
    <div class="actions"><button class="btn" data-close>닫기</button>${canUse ? '<button class="btn" id="sh-useonly">로그만 반영</button>' : ""}<button class="btn primary" id="sh-go">${I.doc} 현장용 PDF 열기</button></div>`, "wide fm");
  const useLogs = async () => { const l = [].concat(...EQ.map((e) => SEL[e.id] || [])); const r = await api(`reports/${R.id}/relog`, { method: "POST", body: { log_ids: l } }); return r.relog_count; };
  $("#sh-useonly", m) && ($("#sh-useonly", m).onclick = (e) => busy(e.target, async () => { if (blank()) return toast("[로그 값 포함]을 고른 뒤 로그를 정해 주세요.", "err"); const n = await useLogs(); m.remove(); opt.reload && await opt.reload(n ? `로그 ${n}건으로 다시 분석했습니다. ② AI 진단 조언부터 이어서 하세요.` : "고른 로그가 없어 로그 없이 두었습니다."); }));
  if (opt.blank) { const rb = $('[name=sh-m][value=blank]', m); if (rb) rb.checked = true; } // 로그 없이 [빈 양식 현장 출력]으로 왔을 때
  const diagSync = () => { const l = $("#sh-diagl", m); if (l) l.style.display = blank() ? "none" : ""; }; // 빈 양식에는 진단 의견을 넣지 않음
  $$("[name=sh-m]", m).forEach((x) => x.addEventListener("change", diagSync)); setTimeout(diagSync, 0);
  const diagQ = () => (!blank() && $("#sh-diag", m)?.checked ? "&diag=1" : "");
  if (opt.logsOnly) { // 현장에서 돌아와 로그만 넣을 때: 출력에 쓰는 칸은 감춥니다
    $("h3", m).textContent = "로그 넣기 · 고르기"; $("p", m).innerHTML = "장비마다 이 점검 건에 쓸 <b>로그를 넣거나 고른 뒤 [로그만 반영]</b>을 누르면, 그 로그로 다시 분석하고 ② AI 진단 조언부터 이어집니다. 넣은 로그는 그 장비의 로그 보관함에도 보관됩니다.";
    m.classList.add("logs-only"); $("#sh-useonly", m) && $("#sh-useonly", m).classList.add("primary");
  }
  const ids = () => $$(".sh-e:checked", m).map((x) => x.value);
  const blank = () => ($("[name=sh-m]:checked", m) || {}).value === "blank";
  const useForm = () => ($("[name=sh-f]:checked", m) || {}).value === "form"; // 고객 전용 양식으로 출력 (양식이 구성을 정하므로 포함 항목은 고르지 않음)
  const split = (v) => v.split(",").map((x) => x.trim()).filter(Boolean);
  const num = (v, d) => Math.max(1, Math.min(LIM.rows, parseInt(v, 10) || d));
  const setB = (sp) => { // 기본값 위에 주어진 구성을 덮어 씁니다
    Object.keys(DEF).forEach((k) => { const t = (sp && sp.tables && sp.tables[k]) || {}; B.tables[k] = { cols: (t.cols && t.cols.length ? t.cols : DEF[k].cols).slice(), rows: t.rows || DEF[k].rows }; });
    B.extra = ((sp && sp.extra) || []).map((x) => ({ title: x.title, cols: x.cols.slice(), rows: x.rows, each: !!x.each }));
  };
  const blankHtml = () => { // 켠 표만 칸 수정 줄을 보여 줍니다
    const box = $("#sh-bl", m); if (!blank() || !DEF) { box.hidden = true; return; } box.hidden = false;
    const onKeys = $$(".inc-c:checked", m).map((x) => x.value), shown = ["disks", "aggr", "vol", "findings"].filter((k) => onKeys.includes(k)); if (onKeys.some((k) => k.startsWith("cmd:"))) shown.push("cmd");
    box.innerHTML = `<label class="f">양식 칸 수정</label><div class="small muted" style="margin-bottom:6px">표마다 <b>칸 이름</b>을 쉼표로 구분해 적습니다(칸을 더하거나 빼려면 이름을 더하거나 지우면 됩니다. 표 하나에 ${LIM.cols}칸까지). <b>빈 줄 수</b>는 손으로 적을 줄 수입니다. 값은 인쇄되지 않고 빈칸으로 나옵니다.</div>
      ${shown.length ? shown.map((k) => `<div class="bl-row"><b>${esc(DEF[k].title)}</b><input type="text" data-blc="${k}" value="${esc(B.tables[k].cols.join(", "))}" aria-label="${esc(DEF[k].title)} 칸 이름">${k === "cmd" ? '<span class="small muted bl-n">구분·항목·명령어 뒤에 붙는 칸</span>' : `<label class="small bl-n">빈 줄 <input type="number" min="1" max="${LIM.rows}" data-blr="${k}" value="${B.tables[k].rows}" aria-label="${esc(DEF[k].title)} 빈 줄 수"></label>`}<button type="button" class="btn sm ghost" data-bld="${k}" title="기본 칸으로 되돌리기">기본값</button></div>`).join("") : '<div class="small muted">포함 항목에서 디스크 구성·Aggregate·볼륨·진단이나 점검 명령어를 체크하면 그 표의 칸을 여기서 고칠 수 있습니다.</div>'}
      <label class="f" style="margin-top:10px">추가 표 (직접 만드는 표)</label>
      ${B.extra.map((x, i) => `<div class="bl-row bl-x"><input type="text" data-bxt="${i}" value="${esc(x.title)}" placeholder="표 제목 (예: 교체 부품 내역)" aria-label="추가 표 제목"><input type="text" data-bxc="${i}" value="${esc(x.cols.join(", "))}" placeholder="칸 이름 (쉼표로 구분)" aria-label="추가 표 칸 이름"><label class="small bl-n">빈 줄 <input type="number" min="1" max="${LIM.rows}" data-bxr="${i}" value="${x.rows}" aria-label="추가 표 빈 줄 수"></label><label class="small bl-n" title="체크하면 장비마다 이 표가 한 번씩 나옵니다. 풀면 문서에 한 번만 나옵니다"><input type="checkbox" data-bxe="${i}" ${x.each ? "checked" : ""}> 장비마다</label><button type="button" class="btn sm ghost" data-bxd="${i}">지우기</button></div>`).join("")}
      ${B.extra.length < LIM.extra ? '<button type="button" class="btn sm" id="bl-add">＋ 표 추가</button>' : ""}`;
    $$("[data-blc]", box).forEach((x) => x.onchange = () => { const v = split(x.value).slice(0, x.dataset.blc === "cmd" ? 5 : LIM.cols); B.tables[x.dataset.blc].cols = v.length ? v : DEF[x.dataset.blc].cols.slice(); x.value = B.tables[x.dataset.blc].cols.join(", "); });
    $$("[data-blr]", box).forEach((x) => x.onchange = () => { x.value = B.tables[x.dataset.blr].rows = num(x.value, DEF[x.dataset.blr].rows); });
    $$("[data-bld]", box).forEach((x) => x.onclick = () => { const k = x.dataset.bld; B.tables[k] = { cols: DEF[k].cols.slice(), rows: DEF[k].rows }; blankHtml(); });
    $$("[data-bxt]", box).forEach((x) => x.onchange = () => { B.extra[x.dataset.bxt].title = x.value.trim(); });
    $$("[data-bxc]", box).forEach((x) => x.onchange = () => { B.extra[x.dataset.bxc].cols = split(x.value).slice(0, LIM.cols); x.value = B.extra[x.dataset.bxc].cols.join(", "); });
    $$("[data-bxr]", box).forEach((x) => x.onchange = () => { x.value = B.extra[x.dataset.bxr].rows = num(x.value, 3); });
    $$("[data-bxe]", box).forEach((x) => x.onchange = () => { B.extra[x.dataset.bxe].each = x.checked; });
    $$("[data-bxd]", box).forEach((x) => x.onclick = () => { B.extra.splice(+x.dataset.bxd, 1); blankHtml(); });
    $("#bl-add", box) && ($("#bl-add", box).onclick = () => { B.extra.push({ title: "", cols: [], rows: 3, each: false }); blankHtml(); const l = $$("[data-bxt]", box); l[l.length - 1].focus(); });
  };
  const spec = () => ({ tables: B.tables, extra: B.extra.filter((x) => x.title && x.cols.length) });
  const psHtml = () => { // 저장한 양식 불러오기 · 지금 구성 저장
    const box = $("#sh-ps", m); if (!DEF || useForm()) { box.hidden = true; return; } box.hidden = false;
    box.innerHTML = `<label class="f">고객 표준 양식 (저장한 양식)</label><div class="bl-ps"><select id="ps-sel" aria-label="저장한 양식 불러오기"><option value="">${PS.length ? "저장한 양식 불러오기…" : "저장한 양식이 없습니다"}</option>${PS.map((x) => `<option value="${x.id}">${esc(x.name)}${x.shared ? " (공용)" : ""}</option>`).join("")}</select>
      ${canPs ? `<button type="button" class="btn sm ghost" id="ps-del" disabled>지우기</button><span class="bl-sep"></span><input type="text" id="ps-name" maxlength="100" placeholder="이름을 정해 지금 구성 저장" aria-label="저장할 이름"><label class="small" title="체크하면 다른 고객에서도 불러올 수 있습니다"><input type="checkbox" id="ps-sh"> 공용</label><button type="button" class="btn sm" id="ps-save">저장</button>` : ""}</div>
      <div class="small muted" style="margin-top:4px">불러오면 고른 항목과 순서, 표 칸 구성, 추가 표가 저장한 대로 바뀝니다. 같은 이름으로 저장하면 덮어씁니다. ${R ? "여기서 불러온 것은 이번 출력에만 쓰입니다. 점검 건의 양식 자체를 바꾸려면 점검 건 화면의 [포함 항목 고르기]에서 불러오세요." : ""}</div>`;
    $("#ps-sel", box).onchange = async (e) => {
      const x = PS.find((q) => String(q.id) === e.target.value); $("#ps-del", box) && ($("#ps-del", box).disabled = !x); if (!x) return;
      setB(x.spec); psInc = x.spec.inc.slice(); Object.keys(picked).forEach((k) => delete picked[k]);
      if (!R) { const t = $(`[name=sh-t][value="${x.spec.type}"]`, m); if (t) t.checked = true; }
      if ($("#ps-name", box)) { $("#ps-name", box).value = x.name; $("#ps-sh", box).checked = x.shared; }
      await load(); toast(`'${x.name}' 구성을 불러왔습니다.`);
    };
    $("#ps-save", box) && ($("#ps-save", box).onclick = (e) => busy(e.target, async () => {
      const name = $("#ps-name", box).value.trim(); if (!name) return toast("저장할 이름을 넣어 주세요.", "err");
      const bad = B.extra.find((x) => !x.title || !x.cols.length); if (bad) return toast("추가 표는 제목과 칸 이름을 모두 넣어야 저장됩니다.", "err");
      const sh = $("#ps-sh", box).checked, r = await api(`customers/${cid}/sheet-presets`, { method: "POST", body: { name, shared: sh, spec: Object.assign(spec(), { inc: incOn(m), off: $$(".inc-c:not(:checked):not(:disabled)", m).map((x) => x.value), type: R ? (R.report_type === "custom" ? "regular" : R.report_type) : (($("[name=sh-t]:checked", m) || {}).value || "regular") }) } });
      PS = r.presets; psHtml(); $("#ps-sel", m).value = String(r.id); $("#ps-del", m) && ($("#ps-del", m).disabled = false); $("#ps-name", m).value = name; $("#ps-sh", m).checked = sh;
      toast(r.replaced ? `'${name}' 구성을 덮어썼습니다.` : `'${name}' 구성을 저장했습니다. 다음부터 [저장한 양식]에서 불러올 수 있습니다.`);
    }));
    $("#ps-del", box) && ($("#ps-del", box).onclick = async (e) => {
      const x = PS.find((q) => String(q.id) === $("#ps-sel", box).value); if (!x) return;
      if (!(await confirmBox(`저장한 양식 '${x.name}'${x.shared ? " (공용 — 모든 고객에서 사라집니다)" : ""}을 지울까요?`, "지우기"))) return;
      await busy(e.target, async () => { PS = (await api(`customers/${cid}/sheet-presets/${x.id}`, { method: "DELETE" })).presets; psHtml(); toast("지웠습니다."); });
    });
  };
  const fetchLogs = async () => { ALL = (await api(`customers/${cid}/logs?period=all&per_eq=30`)).filter((l) => !l.etc); };
  const logQ = () => EQ.filter((e) => SEL[e.id]).map((e) => `${e.id}:${SEL[e.id].join(".")}`).join(";");
  const upLogs = async (eid, files) => { // 그 자리에서 넣은 로그는 평소처럼 그 장비의 로그 보관함에 보관되고, 이 점검표에는 방금 넣은 로그를 씁니다
    if (!files.length) return; const st = $(`[data-slst="${eid}"]`, m);
    try { const r = await dropToEquipment(cid, +eid, files, "", st); await fetchLogs(); const nw = [...new Set(r.logs.filter((l) => !l.etc).map((l) => l.id))]; if (nw.length) SEL[eid] = nw; await load(); }
    catch (e) { toast(e.message, "err"); st && (st.innerHTML = ""); }
  };
  const logsHtml = () => {
    EQ.forEach((e) => {
      const box = $(`[data-sl="${e.id}"]`, m), off = blank() || (!R && !$(`.sh-e[value="${e.id}"]`, m).checked); box.hidden = off; if (off) return;
      const ls = (ALL || []).filter((l) => l.equipment_id === e.id), sel = SEL[e.id] || [];
      box.innerHTML = `${ls.length ? ls.map((l) => `<label class="sh-log"><input type="checkbox" class="sh-l" data-eq="${e.id}" value="${l.id}" ${sel.includes(l.id) ? "checked" : ""}><span class="grow sh-ln">${esc(l.original_name)}</span><span class="small muted">${l.collected_known ? "수집 " + esc(l.collected_at.slice(0, 10)) : "수집일자 미확인"}</span><span class="chip ${l.past ? "gray" : ""}">${l.past ? "지난 점검" + (l.used_report?.no ? " · " + esc(l.used_report.no) : "") : "이번 점검"}</span></label>`).join("") : '<div class="small muted">이 장비에 올려 둔 로그가 없습니다.</div>'}
        <div class="sh-lf"><span class="small muted grow">${sel.length ? (sel.length > 1 ? `로그 ${sel.length}개를 합쳐서 씁니다.` : "") : "로그를 고르지 않으면 이 장비는 값 없이 <b>빈칸</b>으로 인쇄됩니다."}</span>${upOk ? `<label class="btn sm" tabindex="0" title="파일을 고르거나 이 칸에 끌어다 놓으세요. 이 장비의 로그 보관함에 보관됩니다">＋ 로그 넣기<input type="file" data-slup="${e.id}" multiple hidden></label>` : ""}</div><div data-slst="${e.id}"></div>`;
      $$(".sh-l", box).forEach((x) => x.onchange = () => { SEL[e.id] = $$(".sh-l:checked", box).map((y) => +y.value); reload(); });
      $("[data-slup]", box) && ($("[data-slup]", box).onchange = (ev) => { const fs = [...ev.target.files]; ev.target.value = ""; upLogs(e.id, fs); });
      if (upOk && !box.dataset.dz) { box.dataset.dz = "1"; // 끌어다 놓기
        box.addEventListener("dragover", (ev) => { ev.preventDefault(); box.classList.add("over"); }); box.addEventListener("dragleave", () => box.classList.remove("over"));
        box.addEventListener("drop", (ev) => { ev.preventDefault(); box.classList.remove("over"); upLogs(e.id, [...(ev.dataTransfer?.files || [])]); }); }
    });
    $("#sh-lh", m).innerHTML = blank() ? "" : `장비마다 점검표에 쓸 <b>로그를 고르거나 그 자리에서 넣습니다</b>. 처음에는 ${R ? "이 보고서에 쓴 로그" : "이번 점검 로그 중 가장 최근 것"}이 골라져 있습니다.${R ? (canUse ? " 아래 체크를 켜면 고른 로그가 이 점검 건의 로그가 됩니다." : " 여기서 로그를 바꿔도 보고서 내용은 바뀌지 않습니다.") : ""}`;
  };
  const load = async () => {
    const bl = blank();
    if (!bl && ALL === null) await fetchLogs();
    if (!DEF) { const r = await api(`customers/${cid}/sheet-presets`); DEF = r.defaults; PS = r.presets; LIM = r.limits;
      const sf = R && R.std_form ? PS.find((x) => x.id === R.std_form.id) : null; setB(sf ? sf.spec : null); } // 이 점검 건의 고객 표준 양식에 표 칸 구성이 있으면 빈 양식에 그대로 씀
    const lq = bl ? "" : `&logs=${encodeURIComponent(logQ())}`;
    const X = await api(R ? `reports/${R.id}/sheet-include?v=1${bl ? "&blank=1" : lq}` : `customers/${c.id}/include?type=sheet&eq=${ids().join(",") || "0"}${bl ? "&blank=1" : lq}`);
    if (!bl) (X.logs || []).forEach((l) => { if (!SEL[l.id]) SEL[l.id] = l.log_ids.slice(); }); // 처음: 서버가 정한 기본 로그
    if (psInc) { const l = psInc; psInc = null; X.items.forEach((it) => { if (!it.locked) { const i = l.indexOf(it.key); it.on = i >= 0; it.no = i >= 0 ? i + 1 : 0; } }); } // 불러온 구성: 고른 항목과 순서
    if (bl) X.items.forEach((it) => { it.verdict = false; it.basis = 0; }); // 빈 양식에는 판정이 없음
    X.items.forEach((it) => { if (it.key in picked && !it.locked) it.on = picked[it.key]; }); // 장비를 바꿔도 방금 고른 것은 그대로
    const box = $("#sh-inc", m); box.innerHTML = incHtml(X.items);
    incBind(box, () => { $$(".inc-c:not(:disabled)", box).forEach((x) => { picked[x.value] = x.checked; }); blankHtml(); });
    $$(".inc-c:not(:disabled)", box).forEach((x) => { picked[x.value] = x.checked; });
    $$("[data-shlog]", m).forEach((x) => { x.textContent = ""; });
    if (!bl) (X.logs || []).forEach((l) => { const s = $(`[data-shlog="${l.id}"]`, m); if (s) s.textContent = l.has_log ? (l.log_at ? `로그 수집 ${l.log_at}` : "로그 수집일자 미확인") : "로그 없음 · 빈칸으로 인쇄"; });
    logsHtml();
    $("#sh-mh", m).innerHTML = bl ? "로그 값은 넣지 않고 <b>손으로 적을 빈칸</b>만 인쇄합니다. 로그가 없어도 모든 항목을 고를 수 있고, 아래에서 표의 칸을 고치거나 표를 더할 수 있습니다." : "먼저 <b>① 장비별 로그</b>를 정하면, <b>② 포함 항목</b>은 고른 로그에 결과가 있는 것만 체크할 수 있게 다시 계산됩니다.";
    $("#sh-defl", m) && ($("#sh-defl", m).style.display = bl ? "none" : ""); $("#sh-usel", m) && ($("#sh-usel", m).style.display = bl ? "none" : "");
    psHtml(); blankHtml();
    const uf = useForm(); ["#sh-inc", "#sh-inc-l", "#sh-bl", "#sh-ps"].forEach((q) => { const x = $(q, m); if (!x) return; if (uf) x.style.display = "none"; else x.style.display = ""; });
    if (uf) $("#sh-mh", m).innerHTML = bl ? "고객 전용 양식을 <b>값 없이</b> 출력합니다. 고객·장비 등록 정보와 점검 건 번호만 들어가고, 로그에서 온 값·판정·육안 점검·진단 의견은 빈칸입니다." : "고객 전용 양식에 <b>이 점검 건의 로그 분석 값</b>을 넣어 출력합니다. 육안 점검·진단 의견·엔지니어 의견·서명은 현장에서 적도록 비워 둡니다.";
  };
  const reload = () => load().catch((e) => toast(e.message, "err"));
  $$(".sh-e", m).forEach((x) => x.addEventListener("change", reload));
  $$("[name=sh-m]", m).forEach((x) => x.addEventListener("change", () => { Object.keys(picked).forEach((k) => delete picked[k]); reload(); }));
  $$("[name=sh-f]", m).forEach((x) => x.addEventListener("change", reload));
  $("#sh-go", m).onclick = async (ev) => {
    if (!R && !ids().length) return toast("장비를 1대 이상 고르세요.", "err");
    const btn = ev.currentTarget, relog = R && !blank() && $("#sh-use", m)?.checked;
    const win = relog ? window.open("", "_blank") : null; // 다시 분석을 기다린 뒤 열어도 팝업이 막히지 않게 창을 먼저 엽니다
    if (relog) { try { await busy(btn, useLogs); } catch (e) { win && win.close(); return toast(e.message, "err"); } }
    const bl = blank(); let q = `inc=${encodeURIComponent(incOn(m).join(","))}`;
    if (useForm()) { const u = apiUrl(`reports/${R.id}/form-sheet`) + `&view=1${bl ? "&blank=1" : ""}${diagQ()}`; if (win) { win.opener = null; win.location = u; } else window.open(u, "_blank", "noopener"); if (opt.reload) setTimeout(() => opt.reload().catch(() => {}), 1500); return; }
    if (bl) {
      if (B.extra.some((x) => (x.title && !x.cols.length) || (!x.title && x.cols.length))) return toast("추가 표는 제목과 칸 이름을 모두 넣어 주세요.", "err");
      q += `&blank=1&spec=${btoa(unescape(encodeURIComponent(JSON.stringify(spec())))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "")}`;
    } else { q += `&logs=${encodeURIComponent(logQ())}`; if ($("#sh-def", m)?.checked) q += "&save=1"; }
    q += "&view=1" + (R ? diagQ() : "");
    const url = apiUrl(R ? `reports/${R.id}/sheet` : `customers/${c.id}/sheet`) + (R ? `&${q}` : `&eq=${ids().join(",")}&type=${($("[name=sh-t]:checked", m) || {}).value || "regular"}&${q}`);
    if (win) { win.opener = null; win.location = url; } else window.open(url, "_blank", "noopener");
    if (R && opt.reload) setTimeout(() => opt.reload().catch(() => {}), 1500); // 현장용 출력 기록을 화면에 반영
  };
  load().catch((e) => { $("#sh-inc", m).innerHTML = `<div class="missing">${esc(e.message)}</div>`; });
}
async function customerDetail(box, id) {
  S.showDisposed = !!S.showDisposed;
  const c = await api(`customers/${id}${S.showDisposed ? "?disposed=1" : ""}`);
  const ed = can("customer.edit"), eqEd = can("equipment.edit");
  const mgr = can("user.manage") || ["admin", "manager"].includes(S.me.role);
  const users = mgr ? await api("users").catch(() => []) : [];
  $("#page-title").textContent = "장비 등록 · " + c.name; S.pmsEq = !!c.pms_eq_on; S.pmsSrc = "CMS";
  // 서비스별 필터: 유지보수 / 자체 지원 / 퍼콜 / 기타 / 유지보수 중단 (중단 장비는 다른 칸에서 빠짐)
  S.eqSvc = S.eqSvc || "";
  const eqSvc = [["", "전체"], ["maint", "유지보수"], ["warranty", "워런티"], ["self", "자체 지원"], ["percall", "퍼콜"], ["adhoc", "기타"], ["off", "유지보수 중단"]];
  const svcOf = (e) => e.maint_off ? "off" : e.equip_class;
  const eqCnt = (k) => c.equipment.filter((e) => !e.disposed && (!k || svcOf(e) === k)).length;
  box.innerHTML = `<div class="row" style="margin-bottom:12px"><a class="btn sm" href="#/customers">← 고객 현황</a></div>
    <div class="card"><div class="row"><div class="grow"><h2 style="font-size:22px">${esc(c.name)} ${c.my_role ? roleChip(c.my_role) : ""}</h2><div class="muted">${esc(c.address || "")} ${c.site ? "· " + esc(c.site) : ""}</div>
      ${c.ended ? `<div class="hint-box" style="margin:8px 0">${I.info}<span><b>계약 종료</b> ${esc(c.ended.at)}${c.ended.note ? " · " + esc(c.ended.note) : ""}. ${c.ended.purged_at ? `로그·성능 원본은 ${dt(c.ended.purged_at)}에 정리했습니다.` : c.ended.purge_due ? `종료 후 3년이 지나 로그·성능 원본을 정리할 수 있습니다.${S.me.role === "admin" ? ' <button class="btn sm danger" id="purge-c">원본 정리</button>' : ""}` : `${esc(c.ended.purge_from)}부터 원본 정리 후보가 됩니다.`}</span></div>` : ""}
      <div class="row" style="gap:6px;margin-top:6px">${c.report_mode === "sign" ? `<span class="chip sg-mode">✍ 서명 확인 고객 · ${esc((c.sign_types || []).map((t) => (S.catalog?.report_types || {})[t] || t).join(", ") || "모든 보고서")}</span>` : '<span class="chip gray">보고 방식 · 일반 (바로 메일)</span>'}</div>
      ${c.linked ? `<span class="chip gray" style="margin-top:6px">PMS 고객 연결 · ID ${esc(c.legacy_customer_id)}</span>` : '<span class="chip gray" style="margin-top:6px">MRS 단독 등록</span>'}${c.cms_linked ? ' <span class="chip pms" style="margin-top:6px">CMS 거래처 연결</span>' : ""}${c.vendor_name ? ` <span class="chip sent" style="margin-top:6px" title="이 고객의 보고서·현장 점검표는 이 회사 이름과 로고로 나옵니다">제출 회사 · ${esc(c.vendor_name)}</span>` : ""}</div>
      ${ed ? `<button class="btn" id="ed-c">수정</button><button class="btn" id="ct-c">${c.ended ? "계약 재개" : "계약 종료"}</button><button class="btn danger" id="rm-c">삭제</button>` : ""}</div>${c.memo ? `<p class="small muted">${esc(c.memo)}</p>` : ""}
      <div class="row" style="margin-top:12px;gap:10px;flex-wrap:wrap"><span class="small"><b>정 담당</b> ${c.main ? esc(c.main.name) : '<span class="muted">미지정</span>'}</span>
        <span class="small muted">정 담당이 아닌 사람에게는 모두 '부' 사이트입니다.</span>
        <span class="small"><b>다음 정기점검</b> ${c.inspect ? `<span class="due due-${c.inspect.state}">${esc(c.inspect.due)}</span> <span class="muted">(${esc(c.inspect.label)} · 마지막 ${esc(c.inspect.last || "없음")})</span>` : '<span class="muted">주기 없음 ([수정]에서 정하기)</span>'}</span>${c.ai_off ? '<span class="chip gray">AI 사용 안 함</span>' : ""}
        <span class="right"></span>
        ${c.my_role === "main" ? '<button class="btn sm" id="my-as" data-k="none">정 해제</button>' : can("customer.edit") && (!c.main || mgr) ? `<button class="btn sm" id="my-as" data-k="main">${c.main ? "내가 정 가져오기" : "내가 정 담당하기"}</button>` : ""}
        ${mgr && users.length ? `<select id="ot-u" style="width:auto"><option value="">다른 사람을 정 담당으로…</option>${users.filter((u) => u.is_active).map((u) => `<option value="${u.id}">${esc(u.full_name || u.username)}${u.dept_name ? " · " + esc(u.dept_name) : ""}</option>`).join("")}</select>
          <button class="btn sm" id="ot-go">지정</button>` : ""}</div>
      <p class="small muted" style="margin:8px 0 0">정 담당을 바꾸거나 다른 사람에게 옮겨도 이 고객의 장비·로그·보고서는 그대로 유지됩니다.</p></div>
    <div class="card" style="margin-top:16px" id="c-eq"><div class="row" style="flex-wrap:wrap;gap:8px"><h3 style="margin:0">장비 등록현황</h3>
      <span class="small muted">운영 ${c.equipment_count}대${c.disposed_count ? ` · 파기 ${c.disposed_count}대` : ""}</span>
      <label class="small row right" style="gap:6px"><input type="checkbox" id="shw-d" ${S.showDisposed ? "checked" : ""}> 파기장비 포함</label>${eqEd && c.pms_eq_on && (c.linked || c.cms_linked) ? `<button class="btn sm" id="pms-c" title="CMS 유지보수 대상장비·워런티 장비·백계약을 이 고객으로 가져옵니다 (CMS 가 기준)">${I.link} CMS 동기화 (고객·센터·장비)</button>` : ""}<a class="btn sm" id="split-c" href="#/sitesplit/${c.id}" title="지역별 센터(사이트)가 여러 곳이면 유지보수 대상장비를 센터별로 나눕니다">${I.server} 센터별 장비 배분</a><button class="btn sm" id="scan-c" title="이 고객의 스캔 파일 전체: 현장 점검표·빈 양식 스캔, 종이 서명본. 보고서가 없어도 올려 두고 나중에 연결">📎 스캔 파일${c.scan_count ? ` (${c.scan_count})` : ""}</button><button class="btn sm" id="hist-c" title="사이트마다 점검 이력 대장이 하나입니다. 사이트 만들기·고치기, 과거 이력 직접 입력·수정·삭제. 보고서를 확정하면 고른 대장에 자동으로 쌓입니다">🗓️ 사이트 · 점검 이력${(c.sites || []).length ? ` (${c.sites.length})` : ""}</button>${can("report.create") && !c.ended ? `<a class="btn sm primary" id="start-c" href="#/new/${c.id}" title="점검 건을 시작합니다. 문서 종류와 양식, 장비·로그를 고른 뒤 현장용으로 먼저 출력하거나 바로 보고서 초안을 만듭니다">▶ 점검 시작</a>` : ""}${eqEd ? '<button class="btn sm primary" id="add-eq">＋ 장비 등록</button>' : ""}</div>
      <div class="row" style="flex-wrap:wrap;gap:8px;margin-top:10px"><div class="tabs eqf-tabs" style="margin:0;border:0" id="eqf">${eqSvc.map(([k, l]) => `<button data-sv="${k}" class="${S.eqSvc === k ? "on" : ""}">${l} <span class="eqf-n">${eqCnt(k)}</span></button>`).join("")}</div>
        <span class="small muted right">장비 줄을 누르면 그 장비의 로그 보관함 · 이력으로 이동합니다.</span></div>
      <div style="overflow:auto"><table class="t mlist eqd-t" style="margin-top:8px"><thead><tr><th>시스템</th><th>서비스</th><th>모델</th><th>S/N</th><th>OS</th><th>최신 로그 상태</th><th></th></tr></thead><tbody id="eqd-b"></tbody></table></div></div>
    <div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">전산 담당자</h3>${ed ? '<button class="btn sm right" id="add-ct">＋ 담당자 추가</button>' : ""}</div>
      ${c.report_mode === "sign" && !c.contacts.some((x) => x.sign_role === "ops") ? `<div class="hint-box" style="margin-top:10px">${I.warn}<span>서명 확인 고객입니다. 서명할 <b>운영담당자</b>와 서명본을 받을 <b>유지보수 담당자</b>를 담당자 [수정]에서 지정해 주세요.</span></div>` : ""}
      <table class="t" style="margin-top:12px"><thead><tr><th>이름</th><th>부서/직책</th><th>이메일</th><th>연락처</th><th>보고서 수신</th><th></th></tr></thead><tbody>
      ${c.contacts.map((x) => `<tr><td><b>${esc(x.name)}</b> ${x.is_primary ? '<span class="chip">대표</span>' : ""}${signRoleChip(x.sign_role)}</td><td>${esc(x.department)} ${esc(x.position)}</td><td>${esc(x.email)}</td><td>${esc(x.phone)}</td><td>${x.receive_reports ? "✅" : "—"}</td>
        <td style="white-space:nowrap">${ed ? `<button class="btn sm" data-ect="${x.id}">수정</button><button class="btn sm danger" data-rct="${x.id}">삭제</button>` : ""}</td></tr>`).join("") || '<tr><td colspan="6" class="muted">등록된 담당자가 없습니다.</td></tr>'}</tbody></table></div>
    <div class="card" style="margin-top:16px" id="c-forms"></div>`;
  const refresh = () => route();
  $("#pms-c", box) && ($("#pms-c", box).onclick = () => pmsSyncDialog(refresh, id));
  const drawEq = () => {
    const list = c.equipment.filter((e) => !S.eqSvc || svcOf(e) === S.eqSvc);
    $("#eqd-b").innerHTML = list.map((e) => `<tr class="eqd-r${e.maint_off ? " off" : ""}${e.disposed ? " is-off" : ""}" data-go="${e.id}" tabindex="0" title="눌러서 이 장비의 로그 보관함 · 이력 보기">
        <td data-l="시스템"><b>${esc(e.name)}</b>${e.site_name ? ` <span class="chip gray" title="소속 사이트 (점검 이력 대장)">${esc(e.site_name)}</span>` : ""}${e.disposed ? `<div class="small"><span class="chip gray">파기 ${esc(e.disposed_at)}</span> ${esc(e.dispose_note)}</div>` : ""}${e.maint_off ? `<div class="small eqd-why">⛔ ${esc(e.maint_off_at || "")} 중단 · ${esc(e.maint_off_reason || "")}</div>` : ""}</td>
        <td data-l="서비스">${eqClassChip(e)}${maintOffChip(e)}${pmsChip(e)}${wtyBcChips(e)}</td><td data-l="모델">${esc([e.vendor, e.model].filter(Boolean).join(" ") || "-")}</td><td class="mono small" data-l="S/N">${esc(e.serial || "-")}</td><td class="small" data-l="OS">${esc(e.os_version || "-")}</td>
        <td class="small" data-l="최신 로그">${e.last_log ? `${healthCell({ crit: e.last_log.crit, warn: e.last_log.warn })} <span class="muted">${esc(e.last_log.at)}</span>` : '<span class="muted">로그 없음</span>'}</td>
        <td class="eqd-act">${eqEd ? (e.disposed ? `<button class="btn sm" data-rst="${e.id}">복원</button><button class="btn sm danger" data-req="${e.id}">완전 삭제</button>`
          : `<button class="btn sm" data-eeq="${e.id}">수정</button><button class="btn sm${e.maint_off ? " primary" : ""}" data-mof="${e.id}">${e.maint_off ? "유지보수 재개" : "유지보수 중단"}</button><button class="btn sm danger" data-dsp="${e.id}">파기</button><button class="btn sm ghost eq-purge" data-req="${e.id}">완전 삭제</button>`) : ""}</td></tr>`).join("")
      || `<tr><td colspan="7" class="muted">${c.equipment.length ? "이 서비스의 장비가 없습니다." : "등록된 장비가 없습니다. [＋ 장비 등록]으로 추가하세요."}</td></tr>`;
    const go = (tr) => { const eid = +tr.dataset.go; S.luOpen = S.luOpen || {}; S.luOpen[id] = eid; S.luFocus = eid; location.hash = "#/logs/" + id; };
    $$("[data-go]", box).forEach((tr) => { tr.onclick = (ev) => { if (ev.target.closest("button, a, input, select")) return; go(tr); };
      tr.onkeydown = (ev) => { if (ev.key === "Enter" && ev.target === tr) { ev.preventDefault(); go(tr); } }; });
    $$("[data-mof]", box).forEach((b) => b.onclick = () => maintToggle(c.equipment.find((x) => x.id === +b.dataset.mof), refresh));
    bindEqActs();
  };
  $$("#eqf [data-sv]", box).forEach((b) => b.onclick = () => { S.eqSvc = b.dataset.sv; $$("#eqf [data-sv]", box).forEach((x) => x.classList.toggle("on", x === b)); drawEq(); });
  const assign = async (body) => { try { const r = await api(`customers/${id}/assign`, { method: "POST", body }); toast(body.kind === "none" ? "정 담당을 해제했습니다." : `${r.main ? r.main.name : ""} 님을 정 담당으로 지정했습니다.`, "ok"); refresh(); } catch (e) { toast(e.message, "err"); } };
  $("#my-as") && ($("#my-as").onclick = () => assign({ kind: $("#my-as").dataset.k }));
  $("#ot-go") && ($("#ot-go").onclick = () => $("#ot-u").value ? assign({ user_id: +$("#ot-u").value, kind: "main" }) : toast("담당자를 고르세요.", "err"));
  $("#shw-d").onchange = () => { S.showDisposed = $("#shw-d").checked; refresh(); };
  api(`customers/${id}/forms`).then(async (cf) => { // 점검양식: 지금 적용 중인 양식과 지정 버튼
    const forms = cf.current.some((x) => x.form_id) ? await api("forms") : []; const byId = Object.fromEntries(forms.map((f) => [f.id, f]));
    const on = cf.current.filter((x) => x.form_id);
    $("#c-forms").innerHTML = `<div class="row"><h3 style="margin:0">양식</h3><span class="small muted">${on.length ? "고객 양식으로 함께 작성" : "표준 MRS 보고서만 작성"}</span><span class="grow"></span><button class="btn sm" id="c-fbox" title="이 고객의 양식 전부: 고객 전용 양식, 고객 표준 양식, 현장용 출력으로 저장한 양식">🗂 양식 보관함</button>${ed ? '<button class="btn sm" id="c-fsel">양식 지정</button>' : ""}</div>
      ${on.length ? `<div class="row" style="gap:14px;margin-top:10px;flex-wrap:wrap">${on.map((x) => `<div class="row" style="gap:8px">${byId[x.form_id] ? `<button class="fth-btn" data-cfb="${x.form_id}" aria-label="양식 크게 보기">${formPic(byId[x.form_id], 60)}</button>` : ""}<div><b>${esc(x.form_name)}</b><div class="small muted">${esc(formTypeLabel(x.report_type))} · ${dt(x.selected_at)} ${esc(x.selected_by)} 지정</div><div class="small muted">지정 후 작성 보고서 ${x.reports_since}건</div></div></div>`).join("")}</div>` : ""}`;
    $$("[data-cfb]", box).forEach((b) => b.onclick = () => formThumbBig(byId[+b.dataset.cfb]));
    $("#c-fbox") && ($("#c-fbox").onclick = () => formBoxDialog(c, refresh));
    $("#c-fsel") && ($("#c-fsel").onclick = async () => { if (!S.formHelp) S.formHelp = await api("forms/help"); formSelect(id, null, null, refresh); });
  }).catch(() => { const x = $("#c-forms"); if (x) x.remove(); });
  $("#ed-c") && ($("#ed-c").onclick = () => customerForm(c, refresh));
  $("#ct-c") && ($("#ct-c").onclick = () => {
    if (c.ended) return confirmBox(`${c.name} 고객을 다시 계약 중으로 되돌릴까요? 고객 목록·대시보드·정기점검 알림에 다시 나옵니다.`).then((ok) => ok && api(`customers/${id}/contract`, { method: "POST", body: { ended: false } }).then(() => { toast("계약 중으로 되돌렸습니다.", "ok"); route(); }).catch((e) => toast(e.message, "err")));
    const m = modal(`<h3>계약 종료</h3><p class="small">계약 종료로 표시하면 고객 목록·대시보드·정기점검 알림에서 빠집니다. 장비·로그·보고서는 그대로 남고, [고객] → [계약 종료] 탭에서 다시 볼 수 있습니다. ${3}년이 지나면 관리자에게 로그·성능 원본 정리 후보로 알립니다.</p>
      <label class="f" for="ce-d">종료일</label><input type="date" id="ce-d" value="${new Date().toISOString().slice(0, 10)}">
      <label class="f" for="ce-n">메모 (선택)</label><input id="ce-n" placeholder="예: 2026년 유지보수 계약 미갱신">
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="ce-go">계약 종료로 표시</button></div>`);
    $("#ce-go", m).onclick = (e) => busy(e.target, async () => { await api(`customers/${id}/contract`, { method: "POST", body: { ended: true, date: $("#ce-d", m).value, note: $("#ce-n", m).value } }); m.remove(); toast("계약 종료로 표시했습니다.", "ok"); location.hash = "#/customers"; });
  });
  $("#purge-c") && ($("#purge-c").onclick = async (e) => {
    if (!await confirmBox(`${c.name} 고객의 로그·성능 원본 파일을 지울까요? 보고서와 분석 결과는 남고, 원본 파일은 되돌릴 수 없습니다. 지우기 전에 [시스템 설정] → [백업 내려받기]로 백업해 두세요.`)) return;
    busy(e.target, async () => { const r = await api(`customers/${id}/purge-raw`, { method: "POST", body: {} }); toast(`원본 파일 ${r.files}개(${r.mb}MB)를 정리했습니다.`, "ok"); route(); });
  });
  $("#rm-c") && ($("#rm-c").onclick = async () => { if (await delCustomer(c)) location.hash = "#/customers"; });
  $("#add-ct") && ($("#add-ct").onclick = () => contactForm(id, null, refresh));
  $("#hist-c") && ($("#hist-c").onclick = () => historyDialog(c, { done: refresh }));
  $("#scan-c") && ($("#scan-c").onclick = () => scanDialog(c, { done: () => route() }));
  $$("[data-ect]", box).forEach((b) => b.onclick = () => contactForm(id, c.contacts.find((x) => x.id === +b.dataset.ect), refresh));
  $$("[data-rct]", box).forEach((b) => b.onclick = async () => { if (await confirmBox("담당자를 삭제할까요?")) { await api("contacts/" + b.dataset.rct, { method: "DELETE" }); refresh(); } });
  $("#add-eq") && ($("#add-eq").onclick = () => equipmentForm(id, null, refresh));
  function bindEqActs() {
  $$("[data-eeq]", box).forEach((b) => b.onclick = () => equipmentForm(id, c.equipment.find((x) => x.id === +b.dataset.eeq), refresh));
  $$("[data-dsp]", box).forEach((b) => b.onclick = () => {
    const e = c.equipment.find((x) => x.id === +b.dataset.dsp);
    const m = modal(`<h3>장비 파기 처리</h3><p><b>${esc(e.name)}</b> (${esc(e.model)})를 파기 처리합니다. 현황과 새 점검 건 선택에서는 빠지지만, 로그와 보고서 이력은 그대로 남아 [파기장비 포함]을 켜면 다시 볼 수 있습니다.</p>
      <label class="f">파기 사유 / 메모</label><input type="text" id="dn" placeholder="예) 2026-11 장비 교체로 철수">
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn danger" id="dgo">파기 처리</button></div>`);
    $("#dgo", m).onclick = (ev) => busy(ev.target, async () => { await api(`equipment/${e.id}/dispose`, { method: "POST", body: { note: $("#dn", m).value } }); m.remove(); toast("파기 처리했습니다.", "ok"); refresh(); });
  });
  $$("[data-rst]", box).forEach((b) => b.onclick = async () => { await api(`equipment/${b.dataset.rst}/restore`, { method: "POST" }); toast("복원했습니다.", "ok"); refresh(); });
  $$("[data-req]", box).forEach((b) => b.onclick = () => purgeEquipment(c.equipment.find((x) => x.id === +b.dataset.req), refresh));
  }
  drawEq();
}

function formModal(title, fields, data, onSave, opt = {}) {
  // 입력 창: 제목·저장 버튼은 고정, 가운데 입력칸만 스크롤 → 화면이 작아도 [저장]이 항상 보임
  const m = modal(`<h3>${title}</h3><div class="fm-body"><div class="grid ${opt.cols === 3 ? "g3 fm3" : "g2"}">${fields.map(([k, l, type, req, full]) => `<div ${full === 2 ? 'class="fm-span2"' : full ? 'style="grid-column:1 / -1"' : ""}>
    ${type === "check" ? `<label class="row" style="margin-top:28px"><input type="checkbox" data-k="${k}" ${data[k] ? "checked" : ""}> ${l}</label>`
      : type && type.checks ? `<label class="f">${l}</label><div class="row fm-checks" data-checks="${k}">${type.checks.map(([v, t]) => `<label class="chk"><input type="checkbox" data-ck="${k}" value="${esc(v)}" ${(data[k] || []).includes(v) ? "checked" : ""}> ${esc(t)}</label>`).join("")}</div>${type.hint ? `<div class="small muted" style="margin-top:4px">${type.hint}</div>` : ""}`
      : type && type.radio ? `<label class="f">${l}</label><div class="seg eqc" role="radiogroup" aria-label="${esc(l)}">${type.radio.map(([v, t]) => `<label><input type="radio" name="fm-${k}" data-k="${k}" value="${v}" ${String(data[k] ?? type.radio[0][0]) === String(v) ? "checked" : ""}><span>${esc(t)}</span></label>`).join("")}</div>`
      : Array.isArray(type) ? `<label class="f">${l}</label><select data-k="${k}">${type.map(([v, t]) => `<option value="${v}" ${String(data[k] ?? type[0][0]) === String(v) ? "selected" : ""}>${esc(t)}</option>`).join("")}</select>`
      : `<label class="f">${l}${req ? '<span class="req">*</span>' : ""}</label>${type === "textarea" ? `<textarea data-k="${k}">${esc(data[k] || "")}</textarea>` : `<input type="${type || "text"}" data-k="${k}" value="${esc(data[k] ?? "")}">`}`}</div>`).join("")}</div>
    </div><div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="fm-save">저장</button></div>`, "fm " + (opt.cls || ""));
  $("#fm-save", m).onclick = (e) => busy(e.target, async () => {
    const out = {}; $$("[data-k]", m).forEach((i) => { if (i.type === "radio") { if (i.checked) out[i.dataset.k] = i.value; } else out[i.dataset.k] = i.type === "checkbox" ? i.checked : i.value.trim(); });
    $$("[data-checks]", m).forEach((g) => { out[g.dataset.checks] = $$("[data-ck]", g).filter((i) => i.checked).map((i) => i.value); });
    for (const [k, l, , req] of fields) if (req && !out[k]) throw new Error(l + " 을(를) 입력하세요.");
    const r = await onSave(out); m.remove(); toast("저장되었습니다.", "ok"); return r;
  });
  // Enter 로 저장 (여러 줄 입력칸·선택 상자·버튼 제외). 고르지 않은 항목은 기본값 그대로 저장
  m.addEventListener("keydown", (ev) => { if (ev.key !== "Enter" || ev.isComposing || ev.shiftKey) return; const t = ev.target; if (["TEXTAREA", "BUTTON", "SELECT", "A"].includes(t.tagName)) return; ev.preventDefault(); $("#fm-save", m).click(); });
  const first = $("input[data-k]:not([type=radio]):not([type=checkbox]), textarea[data-k]", m); if (first) setTimeout(() => first.focus(), 30);
  if (opt.onReady) opt.onReady(m);
}
const INSPECT_CYCLES = [[0, "정기점검 없음"], [1, "매월"], [3, "분기 (3개월)"], [6, "반기 (6개월)"], [12, "연 1회"]];
// 다음 점검 예정일 칸: 기한 지남은 빨강, 7일 안은 주황
const dueCell = (d) => !d ? '<span class="small muted">주기 없음</span>'
  : `<span class="due due-${d.state}">${esc(d.due)}</span><div class="small muted">${esc(d.label)} · ${d.days < 0 ? `<b class="t-red">${-d.days}일 지남</b>` : d.days === 0 ? "<b>오늘</b>" : d.days + "일 남음"}</div>`;
const customerForm = async (c, done) => { let V = { own: "DATANEX", vendors: [] }; try { V = await api("vendors"); } catch (e) { /* 목록을 못 읽으면 자사만 */ }
  const vOpts = [[0, `자사 (${V.own})`]].concat(V.vendors.filter((x) => x.active || x.id === c?.vendor_id).map((x) => [x.id, x.name + (x.active ? "" : " (사용 중지)")]));
  return formModal(c ? "고객 수정" : "고객 신규 등록", [["name", "고객명", "text", true], ["site", "설치 위치 (전산실/IDC)"], ["address", "주소", "text", false, true], ["memo", "메모", "textarea", false, true], ["inspect_cycle", "정기점검 주기 (마지막 정기점검 보고서 점검일 + 주기 = 다음 예정일)", INSPECT_CYCLES, false, true], ["ai_off", "AI 사용 안 함 (계약상 고객 자료를 외부 AI로 보내면 안 되는 고객)", "check", false, true],
  ["vendor_id", "제출 회사 (이 고객 보고서·점검표에 적히는 회사. 다른 회사 이름으로 낼 때 고릅니다. 목록은 [시스템 설정]의 제출 회사에서 등록)", vOpts, false, true],
  ["report_mode", "보고 방식", { radio: REPORT_MODES }, false, true],
  ["sign_types", "서명 받을 보고서 종류", { checks: SIGN_TYPES(), hint: "'서명 확인 필요' 고객에서 고른 종류만 서명을 받습니다. 운영담당자(서명)·유지보수 담당자(최종 보고 수신)는 아래 [전산 담당자]에서 지정하세요." }, false, true]],
  { report_mode: "mail", ...(c || {}), vendor_id: c?.vendor_id || 0, sign_types: c?.sign_types?.length ? c.sign_types : SIGN_TYPES().map((x) => x[0]) },
  async (d) => { const r = await api(c ? "customers/" + c.id : "customers", { method: c ? "PUT" : "POST", body: { ...d, vendor_id: +d.vendor_id || 0, legacy_customer_id: c?.legacy_customer_id || null } }); done(r); },
  { onReady: (m) => { const sync = () => { const on = ($("[data-k=report_mode]:checked", m) || {}).value === "sign"; const g = $("[data-checks=sign_types]", m).parentElement; g.classList.toggle("fm-off", !on); $$("[data-ck]", g).forEach((i) => { i.disabled = !on; }); };
    $$("[data-k=report_mode]", m).forEach((i) => i.addEventListener("change", sync)); sync(); } }); };
const REPORT_MODES = [["mail", "일반 · 완료 후 바로 메일"], ["sign", "서명 확인 필요 · 서명 후 발송"]];
const SIGN_TYPES = () => Object.entries(S.catalog?.report_types || {}).filter(([k]) => k !== "custom");
const SIGN_ROLES = [["", "일반 담당자"], ["ops", "운영담당자 (서명하는 분)"], ["maint", "유지보수 담당자 (서명본 최종 수신)"]];
const signRoleChip = (r) => r === "ops" ? '<span class="chip sg-ops">서명</span>' : r === "maint" ? '<span class="chip sg-maint">최종 수신</span>' : "";
const modeChip = (m) => m === "sign" ? '<span class="chip sg-mode" title="보고 방식: 서명 확인 필요">✍ 서명 확인</span>' : "";
const contactForm = (cid, ct, done) => formModal(ct ? "담당자 수정" : "전산 담당자 등록", [["name", "이름", "text", true], ["department", "부서"], ["position", "직책"], ["phone", "연락처"], ["email", "이메일", "email", false, true], ["sign_role", "서명 확인 역할 (서명 확인 고객만)", SIGN_ROLES, false, true], ["receive_reports", "보고서 메일 수신", "check"], ["is_primary", "대표 담당자", "check"]], ct || { receive_reports: true },
  async (d) => { await api(ct ? "contacts/" + ct.id : `customers/${cid}/contacts`, { method: ct ? "PUT" : "POST", body: d }); done(); });
// 장비 구분: 기본은 유지보수 대상장비 (시스템명만 넣고 Enter 를 치면 유지보수로 등록)
const EQ_CLASS = [["maint", "유지보수 대상장비"], ["self", "자체 지원"], ["percall", "퍼콜 대상장비"], ["adhoc", "기타 장비"], ["warranty", "워런티 장비"]]; // 2.1.0: 워런티 장비 (CMS 에서 워런티로만 들어온 장비, 유지보수 대상으로 바꿀 수 있음) // 2026-12-16: 자체 지원 추가, 임의 장비 → 기타 장비
const EQ_EXCL_MSG = "유지보수가 중단된 장비는 보고서를 만들 수 없습니다. 보고서가 필요하면 먼저 유지보수를 재개하세요.";
// 유지보수 중단 표시 (기한 만료·중도 해지 등, 사유와 함께)
const maintOffChip = (e) => e.maint_off ? `<span class="chip eqc-off" title="유지보수 중단 ${esc(e.maint_off_at || "")} · ${esc(e.maint_off_reason || "")}">유지보수 중단</span>` : "";
// 유지보수 중단 / 재개 (사유 필수)
function maintToggle(e, done) {
  const off = !e.maint_off;
  const m = modal(`<h3>${off ? "유지보수 중단" : "유지보수 재개"}</h3>
    <p class="small"><b>${esc(e.name)}</b>${e.model ? ` (${esc(e.model)})` : ""} ${off ? "장비를 유지보수 대상에서 뺍니다. 장비·로그·보고서 이력은 그대로 남고, <b>새 점검 건에는 넣을 수 없습니다.</b> 언제든 다시 재개할 수 있습니다." : `장비를 다시 유지보수 대상으로 되돌립니다.${e.maint_off_reason ? `<br><span class="muted">중단 사유: ${esc(e.maint_off_reason)} (${esc(e.maint_off_at || "")})</span>` : ""}`}</p>
    <label class="f" for="mo-r">${off ? '사유 <span class="req">*</span>' : "메모 (선택)"}</label><input id="mo-r" placeholder="${off ? "예) 2026-12 유지보수 계약 기한 만료 / 고객 요청으로 중도 해지" : "예) 2027년 계약 갱신"}">
    ${off ? `<div class="row small" style="gap:6px;margin-top:8px;flex-wrap:wrap">${["유지보수 계약 기한 만료", "중도 해지", "장비 이전·교체 예정"].map((t) => `<button type="button" class="btn sm ghost" data-mr="${t}">${t}</button>`).join("")}</div>` : ""}
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn ${off ? "danger" : "primary"}" id="mo-go">${off ? "유지보수 중단" : "유지보수 재개"}</button></div>`);
  $$("[data-mr]", m).forEach((b) => b.onclick = () => { $("#mo-r", m).value = b.dataset.mr; $("#mo-r", m).focus(); });
  $("#mo-r", m).focus(); $("#mo-r", m).onkeydown = (ev) => { if (ev.key === "Enter" && !ev.isComposing) { ev.preventDefault(); $("#mo-go", m).click(); } };
  $("#mo-go", m).onclick = (ev) => busy(ev.target, async () => {
    const reason = $("#mo-r", m).value.trim(); if (off && !reason) { toast("유지보수 중단 사유를 입력하세요.", "err"); $("#mo-r", m).focus(); return; }
    try { await api(`equipment/${e.id}/maint`, { method: "POST", body: { off, reason } }); m.remove(); toast(off ? "유지보수 중단으로 표시했습니다." : "유지보수를 재개했습니다.", "ok"); done(); } catch (err) { toast(err.message, "err"); }
  });
}
// CMS 유지보수 대상장비·워런티 장비와 이어진 장비 표시 (2026-12-16 PMS 로 시작, 2.1.0 CMS). CMS 값과 다르게 MRS 에서 고친 칸은 마우스를 올리면 CMS 값이 보임 (시스템명은 MRS 것이라 비교하지 않음)
const PMS_F = { serial: ["S/N", "serial"], model: ["모델", "model"], vendor: ["제조사", "vendor"], location: ["위치", "location"], installed: ["설치일", "installed_at"] };
const pmsDiff = (e) => !e.pms_base ? [] : Object.entries(PMS_F).filter(([k, [, f]]) => (e.pms_base[k] || "") !== "" && String(e[f] || "") !== String(e.pms_base[k])).map(([k, [l]]) => `${l}: CMS ${e.pms_base[k]}`);
const pmsChip = (e) => { if (!e.pms) return "";
  const P = e.pms_src || "CMS";
  if (e.pms_gone) return ` <span class="chip warning" title="${P} 유지보수·워런티 대상에서 빠졌습니다. 다시 대상이 되면 자동으로 돌아옵니다">${P} 대상 아님</span>`;
  const df = pmsDiff(e), per = e.pms_base && (e.pms_base.start || e.pms_base.end) ? ` · 유지보수 ${e.pms_base.start || ""} ~ ${e.pms_base.end || ""}` : "";
  return ` <span class="chip pms" title="${P} ${e.pms_maint ? "유지보수 대상장비" : "워런티 장비"} (${P} 장비 #${esc(e.pms_eq_id)}${esc(per)} · 동기화 ${esc(e.pms_synced_at || "")})${df.length ? `&#10;MRS 에서 고친 값 (${P} 값이 바뀌면 ${P} 값으로 바뀜):&#10;` + esc(df.join("\n")).replace(/\n/g, "&#10;") : ""}">${P}${df.length ? " ✎" : ""}</span>`; };
// 2.1.0 워런티·백계약 표시: 장비 구분과 상관없이 항상 (사용자 2026-12-19 "우런티 일경우 항시 표시 해주고 백계약 대상장비이면 이것도 백계약중인 장비 임을 표시")
const bcText = (b) => !b ? "" : [b.from, b.no && "번호 " + b.no, b.contract_no && "매입처 계약 " + b.contract_no, b.vendor && "업체 " + b.vendor, b.sla && "SLA " + b.sla, (b.start || b.end) && `기간 ${b.start || ""} ~ ${b.end || ""}`].filter(Boolean).join(" · ");
const wtyBcChips = (e) => (e.warranty ? ` <span class="chip wty" title="워런티 장비${e.warranty_end ? " · 만료 " + esc(e.warranty_end) : ""}">워런티${e.warranty_end ? " ~" + esc(e.warranty_end.slice(2)) : ""}</span>` : "")
  + (e.bc ? ` <span class="chip bc" title="백계약 중인 장비&#10;${esc(bcText(e.bc_info))}">백계약 중</span>` : "");
const eqClassChip = (e) => { const c = e.equip_class || "maint", x = EQ_CLASS.find((y) => y[0] === c) || EQ_CLASS[0]; return `<span class="chip eqc-${x[0]}" title="장비 구분: ${esc(x[1])}">${esc(x[1].replace(" 대상장비", ""))}</span>`; };
const equipmentForm = async (cid, e, done) => { const sites = await api(`customers/${cid}/sites`).catch(() => []); // 소속 사이트 = 점검 이력 대장. 사이트는 고객 화면의 [사이트 · 점검 이력]에서 만듭니다
  const lock = e && e.pms_lock, pd = e ? pmsDiff(e) : [];
  return formModal(e ? "장비 수정" : "장비 등록", [["name", "시스템명/호스트명", "text", true], ["equip_class", lock ? `장비 구분 (${e.pms_src || "CMS"} 유지보수 대상장비 → 유지보수로 고정)` : e && e.warranty ? "장비 구분 (워런티 장비 · 점검 대상으로 넣으려면 유지보수 대상장비를 고르세요)" : "장비 구분", { radio: lock ? EQ_CLASS.slice(0, 1) : EQ_CLASS }, false, 2],
  ["site_id", sites.length ? "소속 사이트 (점검 이력 대장)" : "소속 사이트 (고객 화면의 [사이트 · 점검 이력]에서 사이트를 먼저 만듭니다)", [["", "정하지 않음"], ...sites.map((x) => [x.id, x.name])]], ["vendor", "제조사"], ["model", "모델 (로그에서 자동 인식)"], ["serial", "System S/N"], ["os_version", "OS 버전 (로그의 NetApp Release 값으로 자동 갱신)"], ["ha_type", "HA 구성 (예: HA Pair)"], ["disk_info", "디스크 (예: SAS 24EA)"], ["location", "위치"], ["installed_at", "설치일 (오래된 장비 판단 기준 · 모르면 비워 둠)", "date"], ["contract_type", "계약 유형"], ["mgmt_host", "관리 IP (첫 로그에서 자동 수집 · 직접 수정 가능)"], ["exclude_vols", "보고서에서 뺄 SVM·볼륨 (쉼표 구분, * 가능 · 예: svm01, svm02:vol_tmp* · SVM 루트·vol0 는 자동 제외)", "text", false, true], ["memo", "메모", "textarea", false, true],
  // 수정할 때만: 기한 만료·중도 해지로 유지보수 대상이 아니게 되면 체크 + 사유 → 비활성 (새 점검 건 불가)
  ...(e ? [["maint_off", "유지보수 중단 (기한 만료·중도 해지 등 — 새 점검 건에 넣을 수 없음)", "check", false, 2], ["maint_off_reason", "중단 사유 (체크하면 필수)"]] : [])], e ? { ...e, site_id: e.site_id || "" } : { vendor: "NetApp", equip_class: S.pmsEq ? "self" : "maint", site_id: sites.length === 1 ? sites[0].id : "" },
  async (d) => {
    const { maint_off: off, maint_off_reason: why, ...body } = d;
    if (e && off && !why) throw new Error("유지보수 중단 사유를 입력하세요.");
    await api(e ? "equipment/" + e.id : `customers/${cid}/equipment`, { method: e ? "PUT" : "POST", body: { ...body, is_active: true } });
    if (e && (!!off !== !!e.maint_off || (off && why !== (e.maint_off_reason || "")))) await api(`equipment/${e.id}/maint`, { method: "POST", body: { off: !!off, reason: why } });
    done(); }, { cls: "wide eq-form", cols: 3, onReady: (m) => { // CMS 장비 안내: CMS 가 주 · 고친 값은 CMS 값이 바뀔 때까지 유지
      const P = (e && e.pms_src) || S.pmsSrc || "CMS";
      const wb = e && (e.warranty || e.bc) ? `<div class="hint-box" style="margin:0 0 10px">${I.info}<span>${e.warranty ? `<b>워런티 장비</b>${e.warranty_end ? ` (만료 ${esc(e.warranty_end)})` : ""}. ` : ""}${e.bc ? `<b>백계약 중</b> — ${esc(bcText(e.bc_info))}` : ""}<br><span class="small muted">${P} 에서 받은 값이라 여기서 고칠 수 없습니다 (${P} 에서 고치면 다음 동기화 때 바뀝니다).</span></span></div>` : "";
      const note = wb + (e && e.pms ? `<div class="hint-box" style="margin:0 0 10px">${I.info}<span><b>${P} ${e.pms_maint ? "유지보수 대상장비" : "워런티 장비"}</b>${e.pms_gone ? ` (지금은 ${P} 대상에서 빠짐)` : ""}입니다. S/N·모델·제조사·위치·설치일은 ${P} 가 기준이라, 여기서 고쳐도 <b>${P} 에서 그 값이 바뀌면 ${P} 값으로 바뀝니다</b>. 시스템명·관리 IP·HA·디스크·메모 등 나머지는 MRS 값 그대로 둡니다.${pd.length ? `<br><span class="small">지금 ${P} 와 다른 값: ${esc(pd.join(" · "))}</span>` : ""}</span></div>`
        : !e && S.pmsEq ? `<div class="hint-box" style="margin:0 0 10px">${I.info}<span>${P} 유지보수 대상장비·워런티 장비는 ${P} 에서 자동으로 들어옵니다. 여기서는 <b>대상장비 이외</b> 장비를 추가합니다. 대부분은 <b>자체 지원</b>, 퍼콜은 <b>퍼콜 대상장비</b>, 그 밖의 드문 경우는 <b>기타 장비</b>로 고르세요. 같은 S/N 의 ${P} 장비가 있으면 새로 만들지 않습니다.</span></div>` : "");
      if (note) $(".fm-body", m).insertAdjacentHTML("afterbegin", note); } }); };
// 장비 완전 삭제(2026-12-10): 장비 등록 현황에서만 씁니다. 먼저 무엇이 딸려 있는지 보여 주고, 장비 이름을 똑같이 적어야 지웁니다.
// 보고서에 들어간 장비는 서버가 막습니다(파기만 가능). 로그·성능 아카이브는 함께 지우고, 작업 일지·지원 건 기록은 남기고 연결만 뗍니다
async function purgeEquipment(e, done) {
  let u; try { u = await api(`equipment/${e.id}/usage`); } catch (err) { return toast(err.message, "err"); }
  const li = [[u.logs, `보관한 로그 ${u.logs}건`, "파일까지 함께 지웁니다"], [u.perf, `성능 아카이브 ${u.perf}건`, "파일까지 함께 지웁니다"], [u.worklogs, `작업 일지 기록 ${u.worklogs}건`, "기록은 남기고 이 장비 연결만 뗍니다"], [u.incidents, `지원 건 ${u.incidents}건`, "건은 남기고 이 장비 연결만 뗍니다"]].filter((x) => x[0]);
  const why = u.blocked || (!u.can ? "보관한 로그가 있는 장비를 완전히 삭제하려면 로그 삭제 권한이 있어야 합니다." : "");
  const m = modal(`<h3>장비 완전 삭제</h3><p><b>${esc(e.name)}</b>${e.model ? ` (${esc(e.model)})` : ""} 장비 등록을 완전히 지웁니다. <b>되돌릴 수 없습니다.</b></p>
    ${li.length ? `<ul class="small eq-purge-list">${li.map((x) => `<li><b>${x[1]}</b> <span class="muted">${x[2]}</span></li>`).join("")}</ul>` : '<p class="small muted">이 장비에 딸린 로그·보고서·작업 일지 기록이 없습니다.</p>'}
    ${why ? `<div class="missing" id="pg-why">${esc(why)}</div><div class="actions"><button class="btn" data-close>닫기</button></div>`
      : `<p class="small muted">기록을 남겨 두려면 완전 삭제 대신 [파기]를 쓰세요. 파기한 장비는 복원할 수 있습니다.</p>
    <label class="f" for="pg-n">확인을 위해 장비 이름 <b>${esc(e.name)}</b> 을(를) 그대로 적어 주세요</label><input type="text" id="pg-n" autocomplete="off">
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn danger" id="pg-go" disabled>완전 삭제</button></div>`}`);
  if (why) return;
  $("#pg-n", m).oninput = () => { $("#pg-go", m).disabled = $("#pg-n", m).value.trim() !== String(e.name).trim(); };
  $("#pg-go", m).onclick = (ev) => busy(ev.target, async () => {
    try { await api(`equipment/${e.id}/purge`, { method: "POST", body: { confirm: $("#pg-n", m).value } }); m.remove(); toast("장비를 완전히 삭제했습니다.", "ok"); await done(); }
    catch (err) { toast(err.message, "err"); }
  });
}

// 고객 삭제 (직접 등록·PMS 에서 불러온 고객 모두). 불러온 고객은 MRS 쪽만 지우고 PMS 원본은 그대로 → 다시 불러올 수 있음
async function delCustomer(c) {
  if (c.report_count) { toast(`보고서가 ${c.report_count}건 있어 삭제할 수 없습니다. [보고서 관리]에서 보고서를 먼저 삭제하거나 [계약 종료]를 쓰세요.`, "err"); return false; }
  const msg = `${c.name} 고객을 삭제할까요?\n담당자·장비·로그·성능 아카이브가 함께 지워지고 되돌릴 수 없습니다.${c.linked ? "\nPMS 에서 불러온 고객입니다. PMS 원본은 그대로 두며, 필요하면 [PMS 고객 불러오기]로 다시 연결할 수 있습니다." : ""}`;
  if (!(await confirmBox(msg, "삭제"))) return false;
  try { await api("customers/" + c.id, { method: "DELETE" }); toast("삭제했습니다.", "ok"); return true; } catch (e) { toast(e.message, "err"); return false; }
}
// PMS 고객 전체 목록 (개수 제한 없음). 여기서 바로 연결하고, 원하면 정 담당까지 맡습니다.
async function legacyDialog(onDone) {
  const m = modal(`<h3>🔗 PMS 고객 불러오기</h3><p class="small muted">PMS 고객 테이블을 읽기 전용으로 불러옵니다. <b>정 담당으로 연결</b>을 누르면 내가 정 담당이 되고, <b>연결만</b>을 누르면 MRS에 등록만 합니다(나에게는 부 사이트). PMS 쪽 데이터는 바꾸지 않습니다.</p>
    <div class="row"><input type="search" id="lq" placeholder="고객명·코드·주소로 거르기"><label class="small row" style="gap:6px;white-space:nowrap"><input type="checkbox" id="lonly"> 미연결만</label><button class="btn" id="lsync" title="연결된 고객명·주소를 PMS 기준으로 갱신">동기화</button></div>
    <div class="small muted" id="lcnt" style="margin-top:8px"></div><div id="lr" class="lg-list" style="margin-top:8px;height:56vh;overflow:auto"></div>
    <div class="actions"><button class="btn" data-close>닫기</button></div>`, "wide");
  const r = await api("legacy/customers");
  if (!r.enabled) { $("#lr", m).innerHTML = '<div class="missing">PMS 고객 테이블을 찾지 못했습니다. [시스템 설정] → 기존 고객 DB 연동에서 테이블 이름을 확인하세요.</div>'; return; }
  let changed = false;
  const draw = () => {
    const q = $("#lq", m).value.trim(), only = $("#lonly", m).checked;
    const list = r.items.filter((x) => (!q || x.name.includes(q) || (x.code || "").includes(q) || (x.address || "").includes(q)) && (!only || !x.mrs_customer_id));
    $("#lcnt", m).textContent = `PMS 고객 ${r.total}곳 중 ${list.length}곳 표시 · 연결됨 ${r.items.filter((x) => x.mrs_customer_id).length}곳`;
    $("#lr", m).innerHTML = `<table class="t lg-tbl"><colgroup><col style="width:9%"><col style="width:22%"><col style="width:25%"><col style="width:11%"><col style="width:33%"></colgroup><thead><tr><th>코드</th><th>고객명</th><th>주소</th><th>정 담당</th><th></th></tr></thead><tbody>${list.map((x) => `<tr><td class="mono small">${esc(x.code || x.id)}</td><td><b>${esc(x.name)}</b></td><td class="small">${esc(x.address)}</td>
      <td class="small">${x.mrs_customer_id ? esc(x.main_name || "미지정") : '<span class="muted">-</span>'}</td>
      <td><div class="row" style="gap:4px;flex-wrap:wrap"><button class="btn sm primary" data-link="${esc(x.id)}" data-k="main">정 담당으로 연결</button><button class="btn sm" data-link="${esc(x.id)}" data-k="">연결만</button>${x.mrs_customer_id ? `<a class="btn sm ghost" href="#/customers/${x.mrs_customer_id}">열기</a>${can("customer.edit") ? `<button class="btn sm danger" data-unlink="${x.mrs_customer_id}" data-nm="${esc(x.name)}">MRS에서 삭제</button>` : ""}` : ""}</div></td></tr>`).join("") || `<tr><td colspan="5" class="empty">${q ? `'${esc(q)}' 검색 결과가 없습니다.` : "표시할 고객이 없습니다."}</td></tr>`}</tbody></table>`;
    $$("[data-unlink]", m).forEach((b) => b.onclick = async () => {
      if (!(await delCustomer({ id: +b.dataset.unlink, name: b.dataset.nm, linked: true }))) return;
      r.items.forEach((x) => { if (x.mrs_customer_id === +b.dataset.unlink) { x.mrs_customer_id = null; x.main_name = ""; } }); changed = true; draw();
    });
    $$("[data-link]", m).forEach((b) => b.onclick = (e) => busy(e.target, async () => {
      const c = await api(`legacy/customers/${encodeURIComponent(b.dataset.link)}/link`, { method: "POST", body: { kind: b.dataset.k } });
      const it = r.items.find((x) => x.id === b.dataset.link); it.mrs_customer_id = c.id; it.main_name = c.main ? c.main.name : ""; changed = true;
      toast(b.dataset.k === "main" && c.my_role !== "main" ? `${c.name} 연결 완료. 이미 ${c.main ? c.main.name : "다른"} 님이 정 담당이라 나에게는 부 사이트입니다.` : `${c.name} → ${c.my_role === "main" ? "정 담당으로 " : ""}연결`, "ok"); draw();
    }));
  };
  $("#lq", m).oninput = draw; $("#lonly", m).onchange = draw;
  $("#lsync", m).onclick = (e) => busy(e.target, async () => { const x = await api("legacy/sync", { method: "POST" }); toast(`${x.updated}건 갱신`, "ok"); });
  m.addEventListener("mousedown", () => {}, { once: true });
  const obs = new MutationObserver(() => { if (!document.body.contains(m) && changed && onDone) { obs.disconnect(); onDone(); } });
  obs.observe($("#modal-root"), { childList: true });
  draw();
}

/* ===== CMS 고객장비운용현황 → MRS 고객·센터·장비 동기화 (2026-12-16 PMS 로 시작, 2.1.0 CMS, 2.1.1 예전 PMS 연동 정리, 2.1.2 고객 기준) =====
   미리 보기(바뀌는 것만 보여 줌) → [동기화 실행]. CMS 가 기준이고, MRS 에서 지운 CMS 장비는 다시 가져오지 않음([다시 가져오기]로 풀기). cid 를 주면 그 고객만.
   예전 PMS 장비 번호로 이어진 채 CMS 와 이어지지 않은 장비는 미리 보기에 '예전 PMS 연동 정리'로 먼저 보여 주고, 전체 [동기화 실행] 때 정리 */
async function pmsSyncDialog(onDone, cid) {
  const P = "CMS";
  const m = modal(`<h3>CMS 동기화 — 고객 · 센터 · 장비${cid ? " (이 고객)" : ""}</h3><div id="ps-b"><span class="small muted">CMS 고객장비운용현황(유지보수 대상장비·워런티 장비·백계약)을 읽는 중…</span></div>
    <div class="actions"><button class="btn" data-close>닫기</button><button class="btn primary" id="ps-go" disabled>동기화 실행</button></div>`, "wide pms-sync");
  const L = (a, f) => a.length ? `<ul class="small ps-list">${a.slice(0, 30).map(f).join("")}${a.length > 30 ? `<li class="muted">… 외 ${a.length - 30}건</li>` : ""}</ul>` : "";
  const FL = { serial: "S/N", model: "모델", vendor: "제조사", location: "위치", installed: "설치일", class: "구분", site: "센터", warranty: "워런티", bc: "백계약" };
  let load;
  const draw = (p, st) => {
    const sec = [["cust_new", "① 새로 만들 고객 (CMS 거래처 · 설치 사이트)", (x) => `<li><b>${esc(x.name)}</b>${x.from && x.from !== "CMS 거래처" ? ` <span class="chip gray" style="font-size:11px">${esc(x.from)}</span>` : ""}${x.pms ? ` <span class="muted">PMS 고객 ${esc(x.pms)} · PMS 담당자도 가져옴</span>` : ""}</li>`],
      ["cust_link", "① 이미 MRS 에 있어 CMS 거래처와 이을 고객", (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.cms || "")}${x.by ? " · " + esc(x.by) + "이(가) 같음" : ""}</span></li>`],
      ["cust_end", cid ? "" : "① 계약·워런티가 모두 끝나 '계약 종료'로 표시할 고객 (지우지 않음)", (x) => `<li><b>${esc(x.name)}</b></li>`],
      ["cust_back", cid ? "" : "① CMS 계약이 다시 살아나 '계약 종료'를 풀 고객", (x) => `<li><b>${esc(x.name)}</b></li>`],
      ["site_new", "② 새로 만들 센터 (CMS 설치 사이트)", (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.customer)}</span></li>`],
      ["new", "③ 새로 가져올 장비", (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.customer)}${x.site ? " › " + esc(x.site) : ""} · ${esc(x.serial || "S/N 없음")}</span>${x.maint === false ? ' <span class="chip eqc-warranty">워런티 장비 (점검 대상 아님 · 바꿀 수 있음)</span>' : ""}${x.warranty ? ` <span class="chip wty">워런티${x.w_end ? " ~" + esc(x.w_end) : ""}</span>` : ""}${x.bc ? ' <span class="chip bc">백계약 중</span>' : ""}</li>`],
      ["link", `③ 이미 MRS 에 있어 ${P} 장비와 이을 장비 (수집기·직접 등록·예전 PMS 연동 장비와 합침)`, (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.customer)} · ${esc(x.by)}이(가) 같음</span></li>`],
      ["update", `③ ${P} 값이 바뀌어 고칠 장비`, (x) => `<li><b>${esc(x.name)}</b> ${x.changes.map((c) => `<span class="muted">${FL[c.field] || c.field}: ${esc(c.from || "(빈칸)")} → <b>${esc(c.to)}</b>${c.edited ? ` <span class="chip warning">MRS 에서 고친 값을 ${P} 값으로</span>` : ""}</span>`).join(" · ")}</li>`],
      ["gone", `③ ${P} 유지보수·워런티 대상에서 빠져 유지보수 중단할 장비 (지우지 않음)`, (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.why)}</span></li>`],
      ["back", `③ ${P} 대상으로 돌아와 다시 시작할 장비`, (x) => `<li><b>${esc(x.name)}</b></li>`],
      ["cleanup", "예전 PMS 연동 정리 (CMS 와 이어지지 않은 예전 PMS 번호 장비)", (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.customer)} · ${esc(x.serial || "S/N 없음")} · PMS 번호 ${esc(x.old)}</span> ${x.act === "delete" ? '<span class="chip warning">지움</span>' : '<span class="chip gray">남기고 연결만 뗌</span>'} <span class="muted">${esc(x.why)}</span></li>`],
      ["conflict", "확인 필요 (자동으로 처리하지 않음)", (x) => `<li><b>${esc(x.name)}</b> <span class="t-red">${esc(x.why)}</span></li>`],
      ["no_customer", `${P} 고객(사이트)을 MRS 고객과 잇지 못한 장비`, (x) => `<li><b>${esc(x.name)}</b> <span class="muted">고객 값 ${esc(x.customer || "(빈칸)")}${x.why ? " · " + esc(x.why) : ""}</span></li>`],
      ["cust_skip", cid ? "" : `${P} 고객으로 만들지 않은 곳 (계약·워런티가 모두 끝남)`, (x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.why || "")}</span></li>`]];
    const n = (k) => (p[k] || []).length, any = ["new", "link", "update", "gone", "back", "cust_new", "cust_link", "site_new"].some((k) => n(k)) || (!cid && (n("cleanup") || n("cust_end") || n("cust_back")));
    $("#ps-b", m).innerHTML = `<div class="row small" style="gap:10px;flex-wrap:wrap"><span>${P} 고객(계약·워런티 중) <b>${p.customers ?? "-"}</b>곳</span><span>${P} 장비 <b>${p.total}</b>대</span><span>바뀔 것 없음 <b>${p.same}</b></span><span class="muted">대상 아님(해지·종료·만료) ${p.not_target}</span></div>
      ${sec.filter(([k, t]) => t && n(k)).map(([k, t, f]) => `<h4 style="margin:12px 0 4px">${t} <span class="chip gray">${n(k)}</span></h4>${L(p[k], f)}`).join("") || `<p class="small muted" style="margin-top:10px">MRS 가 이미 ${P} 와 같습니다.</p>`}
      ${p.dry && !cid && (n("cust_end") || n("cust_back")) ? `<div class="hint-box" style="margin-top:10px">${I.info}<span>[동기화 실행]을 누르면 위 <b>계약 종료 표시</b>도 함께 합니다. 고객·장비·보고서는 지우지 않고, 고객 현황의 [계약 종료] 탭으로 옮겨집니다.</span></div>` : ""}
      ${p.dry && !cid && n("cleanup") ? `<div class="hint-box warn" style="margin-top:10px">${I.info}<span>[동기화 실행]을 누르면 위 <b>예전 PMS 연동 정리</b>도 함께 합니다. '지움'은 예전 PMS 연동으로 만들어졌고 로그·보고서·작업 기록이 하나도 없는 장비만이며 되돌릴 수 없습니다. 기록이 있는 장비는 지우지 않고 PMS 연결만 떼고 유지보수 중단으로 둡니다.</span></div>` : ""}
      ${p.dry ? "" : `<div class="hint-box" style="margin-top:10px"><span>동기화를 마쳤습니다 (${esc(p.at)})${p.cleaned ? ` · 정리·계약 종료 표시 ${p.cleaned}건` : ""}.</span></div>`}
      ${st && st.skipped.length ? `<h4 style="margin:14px 0 4px">MRS 에서 지워 다시 가져오지 않는 ${P} 장비 <span class="chip gray">${st.skipped.length}</span></h4><ul class="small ps-list">${st.skipped.map((x) => `<li><b>${esc(x.name)}</b> <span class="muted">${esc(x.serial || "")} · ${esc(x.reason)} ${esc(x.at)}</span> <button class="btn sm" data-unskip="${x.id}">다시 가져오기</button></li>`).join("")}</ul>` : ""}
      <p class="small muted" style="margin-top:10px"><b>고객 기준</b>: ① CMS 고객(계약의 설치 사이트 거래처, 거래처 표에 없으면 CMS 화면처럼 사이트 이름 자체)을 MRS 고객으로 먼저 맞추고(장비가 없어도 계약·워런티가 살아 있으면), ② 계약의 설치 사이트를 그 고객의 센터로, ③ 장비를 그 고객·센터 아래로 가져옵니다. 설치 사이트 이름이 거래처 이름과 같으면 고객 자체라 센터를 만들지 않습니다. ${P} 가 기준입니다. S/N·모델·제조사·위치·설치일은 ${P} 값이 바뀌었을 때만 덮어쓰고, MRS 에서 고친 값은 ${P} 값이 그대로면 유지합니다. 워런티로만 들어온 장비는 구분이 <b>워런티 장비</b>(점검 대상 아님)로 들어오고, 장비 수정에서 유지보수 대상장비로 바꿀 수 있습니다. 워런티·백계약 표시는 ${P} 값 그대로입니다. 시스템명·관리 IP·HA·디스크·메모·로그에서 읽은 OS 는 건드리지 않고, [센터별 장비 배분]에서 옮긴 센터는 CMS 설치 사이트가 바뀔 때만 따라갑니다. 대상장비 이외(자체 지원·퍼콜·기타 장비)는 장비 등록에서 직접 추가하세요.</p>`;
    $("#ps-go", m).disabled = !p.dry || !any;
    $$("[data-unskip]", m).forEach((b) => b.onclick = () => busy(b, async () => { await api("pms-eq/skip/" + b.dataset.unskip, { method: "DELETE" }); toast("다음 동기화 때 다시 가져옵니다.", "ok"); await load(); }));
  };
  load = async () => { try { const [p, st] = await Promise.all([api("pms-eq/sync", { method: "POST", body: { dry: 1, customer_id: cid || 0 } }), api("pms-eq/status").catch(() => null)]); draw(p, st); }
    catch (e) { $("#ps-b", m).innerHTML = `<div class="missing">${esc(e.message)}</div>`; } };
  $("#ps-go", m).onclick = (e) => busy(e.target, async () => { const p = await api("pms-eq/sync", { method: "POST", body: { customer_id: cid || 0, clean: cid ? 0 : 1 } }); draw(p, await api("pms-eq/status").catch(() => null)); toast("CMS 동기화를 마쳤습니다.", "ok"); onDone && onDone(); });
  await load();
}
/* 설정 › 장비 동기화 (관리자): CMS 고객장비운용현황(워런티 + 유지보수 대상장비 + 백계약) 켜기·끄기. 칸은 MRS 가 알아서 읽음 (예전 PMS 장비 표 고르기는 2.1.1 에서 뺌) */
async function pmsEqAdmin(el) {
  let d; try { d = await api("pms-eq/setup"); } catch (e) { el.innerHTML = `<div class="missing">${esc(e.message)}</div>`; return; }
  const draw = () => {
    const on = d.map.table === d.cms.value;
    el.innerHTML = `${d.cms.ok ? "" : '<div class="missing" style="margin-bottom:10px">이 DB 에 CMS 유지보수 장비 표(cms_mnt_equip · cms_mnt_contracts)가 없습니다. CMS 가 같은 DB 를 쓰는지 확인해 주세요.</div>'}
      <div class="grid g2"><div><label class="f">CMS 고객장비운용현황 연동</label><label class="row small"><input type="checkbox" id="pe-on" ${on ? "checked" : ""} ${d.cms.ok ? "" : "disabled"}> 사용 (워런티 + 유지보수 대상장비 + 백계약)</label></div>
      <div><label class="f">자동 동기화</label><label class="row small"><input type="checkbox" id="pe-auto" ${d.map.auto ? "checked" : ""}> 대시보드·고객 현황·수집기 목록을 열 때 한 시간에 한 번 자동으로 (CMS 에서 추가된 장비는 추가, 빠진 장비는 유지보수 대상에서 뺌)</label></div></div>
      <div class="hint-box" style="margin-top:10px">${I.info}<span><b>CMS 고객장비운용현황</b>을 그대로 읽습니다 (CMS 표는 바꾸지 않음).<br>
      · <b>유지보수 대상장비</b>: CMS 유지보수 계약의 대상 장비 (해지·종료된 계약 제외, 갱신 계약은 새 계약 기준) → 구분 '유지보수 대상장비'로 고정<br>
      · <b>워런티 장비</b>: 유지보수로 넘어가지 않은 워런티 장비 (만료 전) → 구분 '워런티 장비'로 들어오며 점검 대상이 아님. 장비 수정에서 유지보수 대상장비로 바꿀 수 있음<br>
      · <b>워런티 표시</b>: 워런티 만료 전이면 구분과 상관없이 항상 '워런티' 표시 · <b>백계약 중 표시</b>: CMS 백계약(종료 전), 없으면 PMS 백계약(같은 S/N)<br>
      · <b>고객 = CMS 거래처</b> (계약의 사이트 거래처, 장비가 없어도 계약·워런티가 살아 있으면) · <b>센터 = 계약의 설치 사이트</b> (거래처 이름과 다를 때)
      ${d.cms.ok && !d.cms.warranty ? '<br><b class="t-red">이 DB 에 CMS 워런티 표(cms_warranty)가 없습니다 — 유지보수 장비만 읽습니다.</b>' : ""}${d.cms.ok && !d.cms.backs ? '<br><span class="muted">CMS 백계약 표(cms_backs)가 없습니다.</span>' : ""}</span></div>
      ${d.old_links ? `<div class="hint-box warn" style="margin-top:10px">${I.info}<span>예전 PMS 장비 번호로 이어진 장비가 <b>${d.old_links}대</b> 남아 있습니다. <b>[미리 보기 · 동기화]</b>에서 CMS 장비와 다시 이어지는 것과 정리할 것(지울 것·연결만 뗄 것)을 먼저 확인한 뒤 [동기화 실행]을 누르세요.</span></div>` : ""}
      <div class="row" style="margin-top:10px;gap:8px"><span class="small muted">상태: ${d.ready ? '<b style="color:var(--green-t)">동기화 준비됨</b>' : "사용 안 함"}${d.legacy_ok ? "" : ' · <b class="t-red">기존 고객 DB 연동이 안 됨</b>'}${d.last ? ` · 마지막 동기화 ${esc(d.last.at || "")}${d.last.by ? " (" + esc(d.last.by) + ")" : ""}` : ""}</span>
        <button class="btn sm right" id="pe-save">장비 동기화 설정 저장</button>${d.ready ? '<button class="btn sm primary" id="pe-run">미리 보기 · 동기화</button>' : ""}</div>`;
    $("#pe-save", el).onclick = (e) => busy(e.target, async () => {
      const r = await api("pms-eq/setup", { method: "PUT", body: { table: $("#pe-on", el).checked ? d.cms.value : "", auto: $("#pe-auto", el).checked } }); d = await api("pms-eq/setup"); draw(); toast(r.ready ? "저장했습니다. [미리 보기 · 동기화]로 확인하세요." : "저장했습니다.", "ok"); });
    $("#pe-run", el) && ($("#pe-run", el).onclick = () => pmsSyncDialog(() => { api("pms-eq/setup").then((x) => { d = x; draw(); }).catch(() => {}); }));
  };
  draw();
}
