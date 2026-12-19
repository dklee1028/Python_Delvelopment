/* MRS 화면 · 센터(사이트)별 장비 배분 (2026-12-17, 1.0.151)
   사용자 지시: "한사이트에 지역별로 센터가 있을 수 있다. 전체유지보수 대상장비를 센터별(사이트)로 배분하는 기능을 넣어 달라는 거야, 기존에 사이트 등록하는 기능이 있잖아"
   - 센터 = 이미 있는 사이트 등록 기능(고객 화면 [사이트 · 점검 이력])의 사이트. 여기서도 [＋ 센터 등록]으로 같은 사이트를 만듦.
   - 왼쪽: 고객 목록(유지보수 대상장비 수, 센터 수, 센터 미지정 수). 오른쪽: 고른 고객의 센터 카드와 장비 표.
   - 장비를 여러 대 체크 → 센터 고르기 → [이 센터로 옮기기]. 줄마다 센터를 바로 바꿀 수도 있음.
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

async function pageSiteSplit(v, arg) {
  const F = S.splitF = S.splitF || { q: "", maintOnly: true, site: "all" };
  let list = null, cid = arg ? +arg : (S.splitCid || 0), d = null; const sel = new Set();
  const loadList = async () => { list = await api("site-split"); if (!cid || !list.customers.find((c) => c.id === cid)) cid = (list.customers.find((c) => c.maint_unset) || list.customers[0] || {}).id || 0; };
  const loadCust = async () => { S.splitCid = cid; d = cid ? await api("site-split/" + cid) : null; [...sel].forEach((id) => { if (!d || !d.equipment.find((e) => e.id === id)) sel.delete(id); }); };
  const siteName = (id) => id ? ((d.sites.find((s) => s.id === id) || {}).name || "") : "";
  const drawList = () => {
    const q = F.q.trim(), cs = list.customers.filter((c) => !q || c.name.includes(q));
    $("#sp-cl", v).innerHTML = cs.map((c) => `<button class="sp-c${c.id === cid ? " on" : ""}" data-cid="${c.id}"><b>${esc(c.name)}</b>${c.linked ? ' <span class="chip pms">PMS</span>' : ""}
        <span class="sp-cn"><span>유지보수 <b>${c.maint}</b>대</span><span>센터 <b>${c.sites}</b></span>${c.maint_unset ? `<span class="t-red">미지정 <b>${c.maint_unset}</b></span>` : '<span class="t-green">배분 끝</span>'}</span></button>`).join("")
      || '<p class="small muted" style="padding:8px">장비가 있는 고객이 없습니다.</p>';
    $$("[data-cid]", v).forEach((b) => b.onclick = async () => { cid = +b.dataset.cid; sel.clear(); F.site = "all"; history.replaceState(null, "", "#/sitesplit/" + cid); drawList(); $("#sp-main", v).innerHTML = '<div class="skeleton"></div>'; await loadCust(); drawMain(); });
  };
  const drawMain = () => {
    const box = $("#sp-main", v); if (!d) { box.innerHTML = '<div class="empty">왼쪽에서 고객을 고르세요.</div>'; return; }
    const eqAll = d.equipment.filter((e) => !F.maintOnly || e.maint);
    const shown = eqAll.filter((e) => F.site === "all" || (F.site === "none" ? !e.site_id : e.site_id === +F.site));
    const cnt = (sid) => eqAll.filter((e) => sid === null ? !e.site_id : e.site_id === sid).length;
    const opts = (cur) => `<option value="0" ${!cur ? "selected" : ""}>센터 미지정</option>${d.sites.map((s) => `<option value="${s.id}" ${cur === s.id ? "selected" : ""}>${esc(s.name)}</option>`).join("")}`;
    box.innerHTML = `<div class="row" style="gap:8px;flex-wrap:wrap"><h2 style="font-size:20px;margin:0">${esc(d.customer.name)}</h2><span class="small muted">센터 ${d.sites.length}곳 · ${F.maintOnly ? "유지보수 대상장비" : "운영 장비"} ${eqAll.length}대</span>
        <span class="right"></span><a class="btn sm ghost" href="#/customers/${d.customer.id}">고객 화면</a>${d.can_site ? `<button class="btn sm" id="sp-addsite">＋ 센터 등록</button>` : ""}</div>
      <div class="sp-sites">
        <button class="sp-s${F.site === "all" ? " on" : ""}" data-site="all"><b>전체</b><span>${eqAll.length}대</span></button>
        ${d.sites.map((s) => `<button class="sp-s${F.site === String(s.id) ? " on" : ""}" data-site="${s.id}" title="${esc(s.note || "")}"><b>${esc(s.name)}</b>${s.cms_site ? ' <span class="chip pms" title="CMS 계약의 설치 사이트로 만든 센터">CMS</span>' : ""}<span>${cnt(s.id)}대</span></button>`).join("")}
        <button class="sp-s none${F.site === "none" ? " on" : ""}" data-site="none"><b>센터 미지정</b><span class="${cnt(null) ? "t-red" : ""}">${cnt(null)}대</span></button></div>
      ${!d.sites.length ? `<div class="hint-box" style="margin:10px 0">${I.info}<span>이 고객에는 아직 센터(사이트)가 없습니다. 지역별 센터가 있으면 <b>[＋ 센터 등록]</b>으로 먼저 만들어 주세요. 센터가 한 곳뿐이면 나누지 않아도 됩니다.</span></div>` : ""}
      <div class="row" style="gap:10px;margin-top:10px;flex-wrap:wrap"><label class="small row" style="gap:6px"><input type="checkbox" id="sp-mo" ${F.maintOnly ? "checked" : ""}> 유지보수 대상장비만 (자체 지원·퍼콜·기타·유지보수 중단 장비 빼고)</label></div>
      ${d.can_edit && d.sites.length ? `<div class="row sp-bulk"><span class="small"><b id="sp-n">${sel.size}</b>대 선택</span><select id="sp-to" aria-label="옮길 센터">${opts(F.site !== "all" && F.site !== "none" ? +F.site : d.sites[0].id)}</select>
        <button class="btn sm primary" id="sp-move">이 센터로 옮기기</button><span class="small muted">장비를 체크하고 센터를 고르면 한꺼번에 옮깁니다. 줄의 센터 칸에서 한 대씩 바꿀 수도 있습니다.</span></div>` : ""}
      <div style="overflow:auto;margin-top:8px"><table class="t sp-t"><thead><tr>${d.can_edit && d.sites.length ? '<th style="width:34px"><input type="checkbox" id="sp-all" aria-label="보이는 장비 모두 고르기"></th>' : ""}<th>장비</th><th>모델</th><th>S/N</th><th>구분</th><th>PMS 사이트 · 설치 위치</th><th style="min-width:170px">센터(사이트)</th></tr></thead>
      <tbody>${shown.map((e) => `<tr data-e="${e.id}" class="${sel.has(e.id) ? "sel" : ""}">${d.can_edit && d.sites.length ? `<td><input type="checkbox" class="sp-c" data-e="${e.id}" ${sel.has(e.id) ? "checked" : ""} aria-label="${esc(e.name)} 고르기"></td>` : ""}
        <td><b>${esc(e.name)}</b>${e.pms ? ' <span class="chip pms" title="CMS 고객장비운용현황과 이어진 장비">CMS</span>' : ""}</td><td class="small">${esc(e.model || "-")}</td><td class="small">${esc(e.serial || "-")}</td>
        <td class="small"><span class="chip eqc-${e.class}" style="font-size:11.5px">${esc(e.class_label)}</span>${e.maint_off ? ' <span class="chip gray" style="font-size:11.5px">유지보수 중단</span>' : ""}</td>
        <td class="small">${esc(e.location || "-")}</td>
        <td>${d.can_edit && d.sites.length ? `<select class="sp-one" data-e="${e.id}" aria-label="${esc(e.name)} 센터">${opts(e.site_id)}</select>` : e.site_id ? esc(siteName(e.site_id)) : '<span class="t-red small">미지정</span>'}</td></tr>`).join("")
        || `<tr><td colspan="7" class="empty">${F.site === "none" ? "센터가 정해지지 않은 장비가 없습니다. 배분이 끝났습니다." : "보일 장비가 없습니다."}</td></tr>`}</tbody></table></div>
      <p class="small muted" style="margin-top:8px">CMS 동기화가 CMS 계약의 설치 사이트 이름으로 센터를 만들고 장비를 처음 넣어 줍니다. 여기서 옮긴 장비는 CMS 설치 사이트가 바뀌지 않는 한 그대로 둡니다. 장비를 옮겨도 이미 만든 점검 건·점검 이력 대장은 바뀌지 않습니다.</p>`;
    const syncSel = () => { $("#sp-n", box) && ($("#sp-n", box).textContent = sel.size); $$("tr[data-e]", box).forEach((t) => t.classList.toggle("sel", sel.has(+t.dataset.e))); };
    $$("[data-site]", box).forEach((b) => b.onclick = () => { F.site = b.dataset.site; drawMain(); });
    $("#sp-mo", box).onchange = (e) => { F.maintOnly = e.target.checked; drawMain(); };
    $$(".sp-c", box).forEach((c) => c.onchange = () => { c.checked ? sel.add(+c.dataset.e) : sel.delete(+c.dataset.e); syncSel(); });
    $("#sp-all", box) && ($("#sp-all", box).onchange = (e) => { shown.forEach((x) => e.target.checked ? sel.add(x.id) : sel.delete(x.id)); $$(".sp-c", box).forEach((c) => c.checked = e.target.checked); syncSel(); });
    $$("tr[data-e]", box).forEach((t) => t.onclick = (e) => { if (e.target.closest("a,input,button,select")) return; const c = $(".sp-c", t); if (c) { c.checked = !c.checked; c.onchange(); } });
    const move = async (ids, to) => {
      const r = await api("site-split/" + cid, { method: "PUT", body: { equipment_ids: ids, site_id: to } });
      toast(r.moved ? `${r.moved}대를 '${r.site}'(으)로 옮겼습니다.` : `옮길 장비가 없습니다 (이미 '${r.site}').`, r.moved ? "ok" : ""); sel.clear(); await reload();
    };
    $("#sp-move", box) && ($("#sp-move", box).onclick = (e) => busy(e.target, async () => { if (!sel.size) return toast("옮길 장비를 먼저 체크하세요.", "err"); await move([...sel], +$("#sp-to", box).value); }));
    $$(".sp-one", box).forEach((s) => s.onchange = () => busy(s, () => move([+s.dataset.e], +s.value)));
    $("#sp-addsite", box) && ($("#sp-addsite", box).onclick = () => formModal("센터(사이트) 등록", [["name", "센터 이름 (예: 본점 전산실, DR 센터, 부산 센터)", "text", true], ["note", "메모 (주소·층 등)"]], {},
      async (x) => { const r = await api(`customers/${cid}/sites`, { method: "POST", body: x }); toast(`센터 '${x.name}'을(를) 등록했습니다. 장비를 체크해 이 센터로 옮기세요.`, "ok"); F.site = String(r.id); await reload(); }));
  };
  const reload = async () => { await Promise.all([loadList(), loadCust()]); drawList(); drawMain(); };
  await loadList(); await loadCust();
  v.innerHTML = `<div class="card sp-help small">${I.info} <span>한 고객에 지역별 <b>센터(사이트)</b>가 여러 곳이면, 그 고객의 <b>유지보수 대상장비 전체</b>를 센터별로 나눕니다. 센터는 고객 화면의 <b>[사이트 · 점검 이력]</b>에서 등록한 사이트와 같고, 이 화면에서도 등록할 수 있습니다.${list.pms ? " CMS 동기화가 계약의 설치 사이트 이름으로 센터를 만들고 장비를 처음 넣어 줍니다." : ""}</span></div>
    <div class="sp-wrap"><div class="card sp-left"><input type="search" id="sp-q" placeholder="고객 검색" value="${esc(F.q)}"><div id="sp-cl" class="sp-cl"></div></div><div class="card sp-main" id="sp-main"></div></div>`;
  $("#sp-q", v).oninput = (e) => { F.q = e.target.value; drawList(); };
  drawList(); drawMain();
}
