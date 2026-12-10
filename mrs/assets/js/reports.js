/* MRS 화면 · 보고서 목록과 미리 보기
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 보고서 관리 ─────────────────────────
// 목록 기간: 기본은 최근 3개월. 그 이전 자료는 '전체 기간' 또는 '기간 지정'으로 조회합니다
const PERIOD_OPTS = [["3", "최근 3개월"], ["6", "최근 6개월"], ["12", "최근 1년"], ["all", "전체 기간"], ["custom", "기간 지정 (지난 자료 조회)"]];
function periodGet(id) { S.period = S.period || {}; return S.period[id] || { k: id === "rep" ? "all" : "3", f: "", t: "" }; } // 점검 건 · 보고서 목록은 기본이 전체 기간 (만든 보고서가 빠지지 않게)
function periodHtml(id) {
  const p = periodGet(id);
  return `<span class="row" style="gap:4px;flex-wrap:nowrap"><select data-pk="${id}" style="width:auto" title="목록 기간">${PERIOD_OPTS.map(([k, l]) => `<option value="${k}" ${p.k === k ? "selected" : ""}>${l}</option>`).join("")}</select>
    <span data-pc="${id}" class="row" style="gap:4px;flex-wrap:nowrap;${p.k === "custom" ? "" : "display:none"}"><input type="date" data-pf="${id}" value="${esc(p.f || "")}" style="width:auto"><span class="muted">~</span><input type="date" data-pt="${id}" value="${esc(p.t || "")}" style="width:auto"></span></span>`;
}
function periodBind(root, id, onChange) {
  const sel = $(`[data-pk="${id}"]`, root), box = $(`[data-pc="${id}"]`, root), f = $(`[data-pf="${id}"]`, root), t = $(`[data-pt="${id}"]`, root);
  if (!sel) return;
  const save = () => { S.period[id] = { k: sel.value, f: f.value, t: t.value }; box.style.display = sel.value === "custom" ? "" : "none"; };
  sel.onchange = () => { save(); if (sel.value === "custom" && !f.value && !t.value) return f.focus(); onChange(); };
  f.onchange = t.onchange = () => { save(); onChange(); };
}
function periodQs(id, qs = new URLSearchParams()) {
  const p = periodGet(id);
  if (p.k === "all") qs.set("period", "all");
  else if (p.k === "custom") { qs.set("period", "custom"); if (p.f) qs.set("date_from", p.f); if (p.t) qs.set("date_to", p.t); }
  else if (p.k !== "3") { const d = new Date(); d.setMonth(d.getMonth() - +p.k); qs.set("date_from", d.toISOString().slice(0, 10)); }
  return qs;
}
async function pageReports(v) {
  const C = S.catalog;
  // F = 화면 안에서 좁히는 조건(고객·사이트·장비)과 묶는 기준. 다른 화면에서 S.repF 를 넣고 오면 그 조건으로 열립니다 (장비 화면의 [이 장비 보고서 보기])
  const F = S.repF = Object.assign({ g: "eq", cid: "", site: "", eq: "", open: {}, sel: null, seq: "" }, S.repF || {});
  const GROUPS = [["eq", "장비별"], ["ym", "시점별"], ["cust", "고객별"], ["flat", "묶지 않음"]];
  v.innerHTML = `<div class="card"><div class="row filters"><input type="search" id="q" placeholder="제목·번호·고객 검색" style="max-width:240px">
    <select id="fc" style="max-width:190px" aria-label="고객"></select><select id="fsi" style="max-width:170px" aria-label="사이트"></select><select id="feq" style="max-width:190px" aria-label="장비"></select>
    ${periodHtml("rep")}
    <select id="ft" style="max-width:160px"><option value="">전체 종류</option>${Object.entries(C.report_types).map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select>
    <select id="fs" style="max-width:140px"><option value="">전체 상태</option>${Object.entries(C.status).map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select>
    <select id="fsc" style="max-width:140px"><option value="all">전체 보고서</option>${["admin", "manager"].includes(S.me.role) || can("user.manage") ? '<option value="team">우리 부서</option>' : ""}<option value="mine">내 보고서</option></select>
    <select id="fen" style="max-width:150px"><option value="">모든 담당자</option>${(C.engineers || []).map((u) => `<option value="${u.id}" ${String(u.id) === String(S.repEngineer || "") ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select>
    ${can("report.create") ? '<a class="btn primary right" href="#/new">＋ 점검 시작</a>' : ""}</div>
    <div class="row" style="gap:10px;margin-top:10px;flex-wrap:wrap"><span class="small muted">묶어 보기</span><div class="seg rg-seg" role="group" aria-label="묶는 기준">${GROUPS.map(([k, l]) => `<button type="button" data-rg="${k}" class="${F.g === k ? "on" : ""}" aria-pressed="${F.g === k}">${l}</button>`).join("")}</div>
      <span class="small muted" id="rg-count"></span><button class="btn sm ghost" id="rg-reset" hidden>조건 지우기</button><span class="grow"></span><button class="btn sm ghost" id="rg-openall">모두 펼치기</button><button class="btn sm ghost" id="rg-closeall">모두 접기</button></div>
    <div class="row" id="rsel-bar" style="gap:8px;margin-top:6px"></div>
    <div class="small muted" style="margin-top:6px">지금까지 만든 보고서가 모두 보입니다 (완료·발송 완료·서명 완료·정정본 포함). 보고서 줄을 누르면 오른쪽에서 미리 보고, [이전] [다음]으로 같은 묶음의 보고서를 이어서 봅니다.</div>
    <div class="rg-split" style="margin-top:10px"><div id="rl"></div><aside id="rpv" class="rg-pv" hidden aria-label="보고서 미리 보기"></aside></div></div>`;
  let ALL = [], SEQ = {}, BY = {};
  const dOf = (r) => r.inspection_date || r.created_date || "";
  const siteOf = (r, e) => (e && e.site) || r.customer_site || "사이트 미지정";
  const eqsOf = (r) => (r.equipments || []).filter((e) => (!F.eq || String(e.id) === F.eq) && (!F.site || siteOf(r, e) === F.site));
  const shown = () => ALL.filter((r) => (!F.cid || String(r.customer_id) === F.cid) && (!(F.site || F.eq) || eqsOf(r).length));
  const lastOf = (rs) => rs.reduce((m, r) => dOf(r) > m ? dOf(r) : m, "");
  const meta = (rs) => `<span class="rg-meta">보고서 <b>${rs.length}</b>건${lastOf(rs) ? ` · 마지막 ${esc(lastOf(rs))}` : ""}</span>`;
  const leaf = (r, seq) => `<div class="rg-leaf${F.sel === r.id && F.seq === seq ? " on" : ""}" role="button" tabindex="0" data-pv="${r.id}" data-seq="${esc(seq)}">
    <b class="rg-d">${esc(dOf(r) || "날짜 없음")}</b><span class="rg-t">${esc(r.report_type_label)}${r.work_subtype_label ? ` · ${esc(r.work_subtype_label)}` : ""}</span><span class="mono small muted">${esc(r.report_no)}</span>
    <span class="rg-ti small">${esc(r.title)}</span>${r.equipment_count > 1 ? `<span class="chip gray" title="${esc((r.equipments || []).map((e) => e.name).join(", "))}">장비 ${r.equipment_count}대</span>` : ""}
    ${chip(r.overall_status || "normal")}${chip(r.status, r.status_label)}<span class="small muted rg-en">${esc(r.engineer_name || "")}</span></div>`;
  // 묶음 한 단계: key 는 펼침 기억과 [이전/다음] 순서에 씁니다
  const grp = (key, icon, name, rs, body, openDefault) => `<details class="rg" data-gk="${esc(key)}" ${(key in F.open ? F.open[key] : openDefault) ? "open" : ""}><summary><span class="rg-name">${icon} ${esc(name)}</span>${meta(rs)}</summary><div class="rg-body">${body}</div></details>`;
  const leaves = (key, rs) => { const s = [...rs].sort((a, b) => dOf(b).localeCompare(dOf(a)) || b.id - a.id); SEQ[key] = s.map((r) => r.id); return s.map((r) => leaf(r, key)).join(""); };
  const uniq = (rs) => [...new Map(rs.map((r) => [r.id, r])).values()];
  const tree = (rows) => {
    SEQ = {}; const few = rows.length <= 30 || !!F.eq;
    if (F.g === "ym") { const Y = {}; rows.forEach((r) => { const d = dOf(r), y = d ? d.slice(0, 4) : "?", m = d ? d.slice(0, 7) : "?"; ((Y[y] = Y[y] || {})[m] = Y[y][m] || []).push(r); });
      return Object.keys(Y).sort().reverse().map((y, yi) => grp("y|" + y, "🗓", y === "?" ? "날짜 없음" : y + "년", Object.values(Y[y]).flat(), Object.keys(Y[y]).sort().reverse().map((m, mi) => grp("m|" + m, "", m === "?" ? "날짜 없음" : `${m.slice(0, 4)}년 ${+m.slice(5)}월`, Y[y][m], leaves("m|" + m, Y[y][m]), few || (yi === 0 && mi === 0))).join(""), yi === 0 || few)).join(""); }
    const Cs = {}; rows.forEach((r) => (Cs[r.customer_id] = Cs[r.customer_id] || { name: r.customer_name, rs: [] }).rs.push(r));
    const cl = Object.entries(Cs).sort((a, b) => a[1].name.localeCompare(b[1].name, "ko"));
    if (F.g === "cust") return cl.map(([cid, c]) => grp("c|" + cid, "🏢", c.name, c.rs, leaves("c|" + cid, c.rs), few || cl.length === 1)).join("");
    return cl.map(([cid, c]) => { const Ss = {}; // 고객 > 사이트 > 장비
      c.rs.forEach((r) => { const es = eqsOf(r); (es.length ? es : [null]).forEach((e) => { const s = siteOf(r, e), k = e ? e.id : 0; const E = ((Ss[s] = Ss[s] || {})[k] = Ss[s][k] || { e, rs: [] }); E.rs.push(r); }); });
      const sl = Object.keys(Ss).sort((a, b) => a.localeCompare(b, "ko"));
      return grp("c|" + cid, "🏢", c.name, c.rs, sl.map((s) => { const el = Object.values(Ss[s]).sort((a, b) => (a.e ? a.e.name : "").localeCompare(b.e ? b.e.name : "", "ko"));
        return grp(`s|${cid}|${s}`, "📍", s, uniq(el.flatMap((x) => x.rs)), el.map((x) => { const k = `e|${cid}|${x.e ? x.e.id : 0}`; return grp(k, "🖥", x.e ? x.e.name + (x.e.model ? ` (${x.e.model})` : "") : "장비 없음", x.rs, leaves(k, x.rs), few); }).join(""), true); }).join(""), cl.length <= 3 || few); }).join("");
  };
  const opts = (el, first, list, val) => { el.innerHTML = `<option value="">${first}</option>` + list.map(([k, l]) => `<option value="${esc(k)}" ${String(k) === String(val) ? "selected" : ""}>${esc(l)}</option>`).join(""); };
  const draw = () => {
    BY = Object.fromEntries(ALL.map((r) => [r.id, r]));
    // 고르는 칸: 고객 → 그 고객의 사이트 → 그 사이트의 장비 순으로 좁혀집니다
    const cs = [...new Map(ALL.map((r) => [r.customer_id, r.customer_name])).entries()].sort((a, b) => a[1].localeCompare(b[1], "ko"));
    const inC = ALL.filter((r) => !F.cid || String(r.customer_id) === F.cid), sites = new Set(), eqs = new Map();
    inC.forEach((r) => (r.equipments || []).forEach((e) => { const s = siteOf(r, e); sites.add(s); if (!F.site || s === F.site) eqs.set(e.id, (F.cid ? "" : r.customer_name + " · ") + e.name); }));
    if (F.site && !sites.has(F.site)) F.site = ""; if (F.eq && !eqs.has(+F.eq)) F.eq = "";
    opts($("#fc"), "전체 고객", cs, F.cid); opts($("#fsi"), "전체 사이트", [...sites].sort((a, b) => a.localeCompare(b, "ko")).map((s) => [s, s]), F.site);
    opts($("#feq"), "전체 장비", [...eqs.entries()].sort((a, b) => a[1].localeCompare(b[1], "ko")), F.eq);
    const rows = shown(); $("#rg-count").innerHTML = `보고서 <b>${rows.length}</b>건${rows.length !== ALL.length ? ` <span class="muted">(전체 ${ALL.length}건 중)</span>` : ""}`;
    $("#rg-reset").hidden = !(F.cid || F.site || F.eq); $("#rg-openall").hidden = $("#rg-closeall").hidden = F.g === "flat";
    $$("[data-rg]", v).forEach((b) => { b.classList.toggle("on", b.dataset.rg === F.g); b.setAttribute("aria-pressed", b.dataset.rg === F.g); });
    const rl = $("#rl");
    if (F.g === "flat") { $("#rsel-bar").innerHTML = ""; rl.innerHTML = reportTable(rows); bindReportRows(rl, rows, load); pvClose(); return; }
    $("#rsel-bar").innerHTML = "";
    rl.innerHTML = rows.length ? `<div class="rg-tree">${tree(rows)}</div>` : reportTable([]);
    $$("details.rg", rl).forEach((d) => d.addEventListener("toggle", () => { F.open[d.dataset.gk] = d.open; }));
    $$("[data-pv]", rl).forEach((x) => { const go = () => pv(+x.dataset.pv, x.dataset.seq); x.onclick = go; x.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); go(); } }; });
    if (F.sel && BY[F.sel] && SEQ[F.seq] && SEQ[F.seq].includes(F.sel)) pv(F.sel, F.seq, true); else pvClose();
  };
  const pvClose = () => { const back = F.sel && matchMedia("(max-width: 900px)").matches ? $(`.rg-leaf[data-pv="${F.sel}"]`, v) : null; setTimeout(() => back && back.scrollIntoView({ block: "center" }), 0); F.sel = null; const a = $("#rpv"); if (a) { a.hidden = true; a.innerHTML = ""; } $(".rg-split", v).classList.remove("has-pv"); $$(".rg-leaf.on", v).forEach((x) => x.classList.remove("on")); };
  // 미리 보기: 같은 묶음(같은 장비·같은 달·같은 고객) 안에서 [이전] [다음]
  const pv = async (id, seq, keep) => {
    const a = $("#rpv"), ids = SEQ[seq] || [id], i = ids.indexOf(id), r = BY[id]; if (!r) return pvClose();
    const wasOpen = !a.hidden; F.sel = id; F.seq = seq; a.hidden = false; $(".rg-split", v).classList.add("has-pv");
    if (!wasOpen && !keep && matchMedia("(max-width: 900px)").matches) a.scrollIntoView({ block: "start" });
    $$(".rg-leaf", v).forEach((x) => x.classList.toggle("on", +x.dataset.pv === id && x.dataset.seq === seq));
    const gname = (() => { const d = $(`details.rg[data-gk="${CSS.escape(seq)}"] > summary .rg-name`, v); return d ? d.textContent.trim() : ""; })();
    const head = `<div class="rg-pv-nav"><button class="btn sm" id="pv-prev" ${i < ids.length - 1 ? "" : "disabled"} title="같은 묶음의 더 예전 보고서">◀ 이전</button><span class="small grow" style="text-align:center"><b>${esc(gname)}</b><br><span class="muted">${ids.length - i} / ${ids.length} (시점 순)</span></span><button class="btn sm" id="pv-next" ${i > 0 ? "" : "disabled"} title="같은 묶음의 더 최근 보고서">다음 ▶</button><button class="btn sm ghost" id="pv-x" aria-label="미리 보기 닫기">✕</button></div>
      <div class="rg-pv-h"><div><b>${esc(r.title)}</b><div class="small muted mono">${esc(r.report_no)}</div></div><div class="row" style="gap:4px;flex-wrap:wrap">${chip(r.overall_status || "normal")}${chip(r.status, r.status_label)}</div></div>
      <div class="small muted">${esc(r.customer_name)} · 점검일 ${esc(dOf(r) || "-")} · 담당 ${esc(r.engineer_name || "-")}</div>`;
    const bindNav = () => { $("#pv-x").onclick = pvClose; $("#pv-prev").onclick = () => pv(ids[i + 1], seq); $("#pv-next").onclick = () => pv(ids[i - 1], seq); };
    if (!keep || !a.innerHTML) { a.innerHTML = head + '<div class="small muted" style="margin-top:12px">불러오는 중…</div>'; bindNav(); }
    let R; try { R = await api("reports/" + id); } catch (e) { a.innerHTML = head + `<div class="small" style="color:var(--red-t);margin-top:12px">${esc(e.message)}</div>`; return bindNav(); }
    if (F.sel !== id) return; // 그 사이 다른 보고서를 눌렀음
    const docs = (R.files || []).filter((f) => !["sheet", "scan"].includes(f.kind)), pdf = docs.filter((f) => f.format === "pdf").pop();
    a.innerHTML = head + `<div class="row" style="gap:6px;flex-wrap:wrap;margin:10px 0"><a class="btn sm primary" href="#/report/${id}">점검 건 열기</a>
      ${docs.map((f) => `<a class="btn sm" href="${apiUrl(`reports/${id}/files/${f.id}`)}" title="${esc(f.filename)}">⬇ ${f.format === "pptx" ? "PPT" : f.format === "xlsx" ? "엑셀" : f.format.toUpperCase()}</a>`).join("")}
      ${pdf ? `<a class="btn sm" target="_blank" rel="noopener" href="${apiUrl(`reports/${id}/files/${pdf.id}`)}&view=1">PDF 새 창에서 보기</a>` : ""}
      ${can("report.delete") && (!R.locked || S.me.role === "admin") ? '<button class="btn sm ghost danger right" id="pv-del">삭제</button>' : ""}</div>
      <div class="rg-pv-eq small">${(R.equipments || []).map((e) => `<span class="chip gray">#${e.seq} ${esc(e.name)}${e.model ? ` · ${esc(e.model)}` : ""}</span>`).join(" ")}</div>
      ${pdf ? `<iframe class="rg-pv-doc" title="${esc(r.report_no)} PDF" src="${apiUrl(`reports/${id}/files/${pdf.id}`)}&view=1"></iframe>` : '<div class="hint-box" style="margin-top:10px">' + I.info + "<span>아직 생성한 문서(PDF)가 없습니다. 아래는 지금까지 적은 내용입니다.</span></div>"}
      <details class="rg-pv-sum" ${pdf ? "" : "open"}><summary>진단 의견 · 최종 Comment</summary>
        <div class="dx-ed rg-pv-diag">${dxHtml(R.diagnosis) || '<span class="muted">진단 의견이 아직 없습니다.</span>'}</div>
        ${R.final_comment ? `<div class="small" style="margin-top:8px"><b>엔지니어 최종 Comment</b><div style="white-space:pre-wrap">${esc(R.final_comment)}</div></div>` : ""}</details>`;
    bindNav();
    $("#pv-del") && ($("#pv-del").onclick = () => delReports([r], async () => { F.sel = null; await load(); }));
    if (!keep && matchMedia("(max-width: 900px)").matches) a.scrollIntoView({ block: "start" });
  };
  const load = async () => {
    const qs = periodQs("rep", new URLSearchParams({ q: $("#q").value, status: $("#fs").value, report_type: $("#ft").value, scope: $("#fsc").value, engineer_id: $("#fen").value }));
    ALL = await api("reports?" + qs); draw();
  };
  let t; $("#q").oninput = () => { clearTimeout(t); t = setTimeout(load, 250); }; $("#fs").onchange = load; $("#ft").onchange = load; $("#fsc").onchange = load; $("#fen").onchange = () => { S.repEngineer = $("#fen").value; load(); };
  $("#fc").onchange = () => { F.cid = $("#fc").value; F.site = ""; F.eq = ""; draw(); }; $("#fsi").onchange = () => { F.site = $("#fsi").value; F.eq = ""; draw(); }; $("#feq").onchange = () => { F.eq = $("#feq").value; draw(); };
  $("#rg-reset").onclick = () => { F.cid = F.site = F.eq = ""; draw(); };
  $$("[data-rg]", v).forEach((b) => b.onclick = () => { F.g = b.dataset.rg; F.open = {}; F.sel = null; draw(); });
  $("#rg-openall").onclick = () => { $$("details.rg", v).forEach((d) => { d.open = true; F.open[d.dataset.gk] = true; }); };
  $("#rg-closeall").onclick = () => { $$("details.rg", v).forEach((d) => { d.open = false; F.open[d.dataset.gk] = false; }); };
  periodBind(v, "rep", load);
  await load();
}
