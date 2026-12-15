/* MRS 화면 · 장비 · 로그 보관함
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 장비 · 로그 보관함 ─────────────────────────
// 장비 이력: 구분·등록일·로그 현황·이 장비가 들어간 보고서·등록/변경 기록
// 로그를 수집 시점(연·월)별로: [["2026-12", [로그…]], …] 최근 달이 위, 날짜 모르는 로그는 맨 위
function eqLogMonths(ls) {
  const g = {}; ls.forEach((l) => { const m = l.collected_known === false || !l.collected_at ? "?" : String(l.collected_at).slice(0, 7); (g[m] = g[m] || []).push(l); });
  return Object.entries(g).sort(([a], [b]) => a === "?" ? -1 : b === "?" ? 1 : b.localeCompare(a));
}
function eqHistoryHtml(h) {
  if (!h) return "";
  const lg = h.logs || {};
  return `<div class="eq-hist">
    <div class="eq-hist-top">${eqClassChip(h)}${maintOffChip(h)}<span class="small">설치 <b>${h.installed_at ? esc(h.installed_at) : "-"}</b>${h.installed_age ? ` <span class="muted">(${esc(h.installed_age)})</span>` : ""}</span><span class="small">등록 <b>${esc(h.created_at || "-")}</b></span>${h.disposed_at ? `<span class="chip gray">파기 ${esc(h.disposed_at)}</span>` : ""}
      <span class="small">로그 <b>${lg.total || 0}</b>건 <span class="muted">(이번 점검 ${lg.cur || 0}${lg.first ? ` · ${esc(lg.first)} ~ ${esc(lg.last)}` : ""})</span></span>
      <span class="small">보고서 <b>${h.reports.length}</b>건${h.reports.length ? ` · 마지막 ${esc(h.reports[0].date || "-")}` : ""}</span>${h.reports.length && can("report.view") ? `<button class="btn sm" data-eqrep="${h.id}">이 장비 보고서 보기</button>` : ""}</div>
    ${h.maint_off ? `<div class="eq-excl-note" style="margin-top:8px">⛔ 유지보수 중단 ${esc(h.maint_off_at || "")} · 사유: ${esc(h.maint_off_reason || "-")} — 새 점검 건에 넣을 수 없습니다.</div>` : ""}
    ${wlEquipHtml(h)}
    <div class="eq-hist-one">
      <div><div class="eq-hist-h">등록 · 변경 기록</div>${h.events.length ? `<ul class="eq-hist-ev">${h.events.slice(0, 10).map((e) => `<li><span class="muted nowrap">${esc(e.at)}</span> <b>${esc(e.action)}</b>${e.detail ? ` <span class="muted">${esc(e.detail)}</span>` : ""} <span class="small muted">· ${esc(e.user)}</span></li>`).join("")}</ul>` : '<div class="small muted">기록이 없습니다.</div>'}</div>
    </div></div>`;
}
async function pageLogs(v, cid) {
  const all_ = await api("customers?scope=all");
  const custs = [...all_.filter((x) => x.my_role === "main"), ...all_.filter((x) => x.my_role !== "main")];
  cid = +cid || custs[0]?.id;
  if (!cid) { v.innerHTML = '<div class="card empty"><div class="big">🗄️</div>고객을 먼저 등록하세요.</div>'; return; }
  const c = await api(`customers/${cid}${S.showDisposed ? "?disposed=1" : ""}`);
  const up = can("log.upload"), del = can("log.delete"), eqEd = can("equipment.edit"); const eqs = c.equipment; const eqName = Object.fromEntries(eqs.map((e) => [e.id, e.name]));
  S.logTab = S.logTab || "all";
  // 파일 올리기 장비: 고객마다 마지막에 고른 장비를 기억 (올린 뒤 화면을 다시 그려도 그대로)
  // 브라우저를 새로 열어도 유지되게 이 PC에도 저장 (저장이 막혀 있으면 이번 화면에서만 기억)
  if (!S.luEq) { S.luEq = {}; try { S.luEq = JSON.parse(localStorage.getItem("mrs_luEq") || "{}") || {}; } catch (_) {} }
  S.luOpen = S.luOpen || {};
  const luEq = eqs.some((e) => e.id === +S.luEq[cid] && !e.disposed) ? +S.luEq[cid] : (eqs.find((e) => !e.disposed) || {}).id;
  const eqCols = 6 + (eqEd ? 1 : 0);
  v.innerHTML = `<div class="card"><div class="row" style="gap:8px"><div class="lc-find"><input type="search" id="lc-q" placeholder="고객 이름으로 찾기" aria-label="고객 찾기" autocomplete="off" style="max-width:200px"><div id="lc-res" class="lc-res" hidden></div></div><select id="lc" style="max-width:280px" aria-label="고객 고르기" title="찾기 칸에 이름을 적거나 여기서 고릅니다">${custs.map((x) => `<option value="${x.id}" ${x.id === cid ? "selected" : ""}>${x.my_role === "main" ? "[정] " : "[부] "}${esc(x.name)}</option>`).join("")}</select>
    <select id="le" style="max-width:220px" aria-label="장비"><option value="">전체 장비</option>${eqs.map((e) => `<option value="${e.id}">${esc(e.name)}${e.model ? ` (${esc(e.model)})` : ""}</option>`).join("")}</select>
    ${periodHtml("log")}<label class="small row" style="gap:6px"><input type="checkbox" id="shw-d" ${S.showDisposed ? "checked" : ""}> 파기장비 포함</label>
    ${can("report.create") ? `<a class="btn sm primary right" href="#/new/${cid}">＋ 이 고객 점검 시작 (로그 넣기)</a>` : ""}</div>
    <p class="small muted" style="margin:8px 0 0">고객·장비별로 로그와 기타 파일(사진·문서 등)을 시점마다 보관합니다. 아래 <b>파일 올리기</b>에서 넣거나, 오프라인 수집함 자료를 올리거나, <b>[점검 시작] › 3. 장비·로그</b>에서 넣어도 여기에 쌓입니다. 같은 파일이 이미 있으면 어떻게 할지 묻습니다.
      보고서 화면에서 <b>[🔄 로그 초기화]</b>를 누르면 이 고객의 로그가 모두 <span class="chip gray">지난 점검</span>으로 넘어가고, 다음 보고서는 새로 넣은 로그만 자동으로 씁니다. 지난 점검 로그도 [점검 시작] 3단계에서 골라 쓸 수 있습니다.</p></div>
  ${up ? `<div class="grid g2 pair" style="margin-top:14px"><div class="card"><h3>📥 파일 올리기</h3>
      <div class="grid g2"><div><label class="f" for="lu-e">장비</label><select id="lu-e">${eqs.filter((e) => !e.disposed).map((e) => `<option value="${e.id}" ${e.id === luEq ? "selected" : ""}>${esc(e.name)}${e.model ? ` (${esc(e.model)})` : ""}</option>`).join("") || "<option value=''>장비 없음</option>"}</select></div>
        <div><label class="f" for="lu-at">파일에 날짜가 없을 때 수집 일시</label><input type="datetime-local" id="lu-at" value="" title="수집 일시는 파일 안의 PuTTY 헤더·date 출력·AutoSupport 시각에서 읽습니다. 파일에 날짜가 없을 때만 이 값을 씁니다"></div></div>
      <div class="drop calm" id="lu-drop" title="로그 · AutoSupport(body.7z) · perf_archive.7z · 기타 파일(사진·문서 등). 로그가 아닌 파일은 '기타 파일'로 보관만 하고 분석에는 쓰지 않습니다"><span class="drop-ic" aria-hidden="true">⤓</span> 파일이나 폴더를 끌어 놓거나 <u>눌러서 고르기</u>
        <button type="button" class="btn sm ghost" data-dir>📁 폴더 고르기</button><input type="file" multiple hidden></div><input type="file" webkitdirectory directory multiple hidden aria-label="올릴 폴더"><div id="lu-st"></div></div>
    <div class="card wz-box"><h3>${I.folder} 오프라인 수집함</h3><div id="lu-box"></div>
      <div class="row" style="gap:6px;margin-top:8px"><button class="btn sm" id="lu-bf">📂 .mrsbox 파일 열기</button><input type="file" id="lu-bff" accept=".mrsbox" multiple hidden><a class="btn sm ghost" href="#/collect/${cid}">오프라인 수집 화면</a></div><div id="lu-bst"></div></div></div>` : ""}
  <div class="card" style="margin-top:14px"><div class="row" style="gap:8px"><h3 style="margin:0">장비별 보관 현황</h3>${eqEd ? '<button class="btn sm right" id="add-eq">＋ 장비 추가</button>' : ""}</div>${eqs.length ? `<div style="overflow:auto;margin-top:10px"><table class="t mlist arch-eq"><thead><tr><th>장비</th><th>이번 점검 로그</th><th>보관 로그</th><th>최근 로그</th><th>성능 아카이브</th><th>관리 IP</th>${eqEd ? "<th></th>" : ""}</tr></thead><tbody>
    ${eqs.map((e) => `<tr class="click${e.disposed ? " is-off" : ""}${e.id === luEq ? " picked" : ""}${S.luOpen[cid] === e.id ? " open" : ""}" data-eqrow="${e.id}" title="${!e.disposed && up ? "눌러서 파일 올리기 장비로 고르고, 이 장비에 올린 로그 보기" : "눌러서 이 장비에 올린 로그 보기"}"><td><b>${esc(e.name)}</b> ${eqClassChip(e)}${maintOffChip(e)}${e.disposed ? ' <span class="chip gray">파기</span>' : ""} <button type="button" class="btn sm ghost eq-prt" data-eqprt="${e.id}" title="이 장비의 지원 기록(작업 일지)을 일·월·년·기간으로 출력합니다">🖨 지원 기록</button><div class="small muted">${esc(e.model || "-")} · S/N ${esc(e.serial || "-")}</div></td>
      <td data-l="이번 점검">${e.n_cur_logs ? `<span class="chip sent">${e.n_cur_logs}건 준비됨</span>` : '<span class="small muted">없음</span>'}</td>
      <td class="small" data-l="보관 로그">${e.n_logs ? `${e.n_logs}건${e.n_logs > e.n_cur_logs ? ` <span class="muted">(지난 점검 ${e.n_logs - e.n_cur_logs})</span>` : ""}` : '<span class="muted">-</span>'}</td>
      <td class="small" data-l="최근 로그">${e.last_log ? `${healthCell({ crit: e.last_log.crit, warn: e.last_log.warn })} <span class="muted">${esc(e.last_log.at)}</span>` : '<span class="muted">-</span>'}</td>
      <td class="small" data-l="성능">${e.last_perf ? perfLine(e.last_perf) : '<span class="muted">-</span>'}</td>
      <td class="small mono" data-l="관리 IP">${esc(e.mgmt_host || (e.access || {}).cluster_mgmt || "-")}</td>${eqEd ? `<td style="white-space:nowrap">${e.disposed ? `<button class="btn sm" data-lrs="${e.id}">복원</button>` : `<button class="btn sm" data-led="${e.id}">수정</button>`}</td>` : ""}</tr>
      <tr class="eq-logs" data-eqlogs="${e.id}" ${S.luOpen[cid] === e.id ? "" : "hidden"}><td colspan="${eqCols}"><div class="eq-logs-in"></div></td></tr>`).join("")}</tbody></table></div>` : `<div class="empty" style="margin-top:10px">장비가 없습니다.${eqEd ? " [＋ 장비 추가]로 등록하세요." : ""}</div>`}</div>
  <div class="card" style="margin-top:14px"><div class="row" style="gap:8px"><h3 style="margin:0">로그 보관함</h3><div class="tabs arch-tabs" role="tablist">${[["all", "전체"], ["cur", "이번 점검"], ["past", "지난 점검"]].map(([k, l]) => `<button role="tab" data-lt="${k}" class="${S.logTab === k ? "on" : ""}" aria-selected="${S.logTab === k}">${l}</button>`).join("")}</div></div><div id="tl" style="margin-top:10px"></div></div>
  <div class="card" style="margin-top:14px"><h3>📈 성능 아카이브 (perf_archive)</h3><div id="pl"></div></div>`;
  $("#lc").onchange = () => location.hash = "#/logs/" + $("#lc").value;
  { // 고객 찾기 (사용자 지시 2026-12-10 "조회 창이 있게 하고… 그옆으로 드롭다운"): 이름 일부를 적으면 아래에 나오고, 누르거나 Enter 로 그 고객의 보관함으로
    const q = $("#lc-q"), res = $("#lc-res"); let hits = [];
    const show = () => { const k = q.value.trim().toLowerCase(); if (!k) { res.hidden = true; res.innerHTML = ""; hits = []; return; }
      hits = custs.filter((x) => String(x.name).toLowerCase().includes(k)).slice(0, 12);
      res.innerHTML = hits.length ? hits.map((x) => `<button type="button" data-lcp="${x.id}">${x.my_role === "main" ? "[정] " : "[부] "}${esc(x.name)}</button>`).join("") : '<div class="small muted" style="padding:6px 10px">맞는 고객이 없습니다.</div>'; res.hidden = false;
      $$("[data-lcp]", res).forEach((b) => b.onclick = () => { location.hash = "#/logs/" + b.dataset.lcp; }); };
    q.oninput = show; q.onkeydown = (e) => { if (e.key === "Enter" && hits.length) { e.preventDefault(); location.hash = "#/logs/" + hits[0].id; } else if (e.key === "Escape") { q.value = ""; show(); } };
    q.onblur = () => setTimeout(() => { res.hidden = true; }, 200); q.onfocus = show; }
  const load = async () => {
    const qs = new URLSearchParams(); if (S.showDisposed) qs.set("disposed", "1"); if ($("#le").value) qs.set("equipment_id", $("#le").value); periodQs("log", qs);
    const [logs, perfs] = await Promise.all([api(`customers/${cid}/logs?` + qs), api(`customers/${cid}/perf?` + qs)]);
    $("#pl").innerHTML = perfs.length ? `<div style="overflow:auto"><table class="t"><thead><tr><th>파일</th><th>장비</th><th>수집 기간</th><th>분석</th><th>원본 보관</th><th></th></tr></thead><tbody>${perfs.map((p) => `<tr>
      <td><b class="small">${esc(p.original_name)}</b><div class="small muted">${fmtSize(p.size_bytes)} · ${dt(p.created_at)}</div></td><td class="small">${esc(eqName[p.equipment_id] || "-")}</td>
      <td class="small">${esc(p.period_from || "-")}<br>~ ${esc(p.period_to || "-")}</td>
      <td>${p.verdict ? chip(p.verdict) : ""} <span class="small muted">${esc(p.status_label)}${p.findings_count ? ` · 진단 ${p.findings_count}건` : ""}</span></td>
      <td class="small">${p.file_available ? (p.keep_forever ? "계속 보관" : `${esc(p.expires_at)}까지`) : p.file_deleted_at ? `<span class="muted">원본 삭제됨 ${esc(p.file_deleted_at)}</span>` : p.status === "uploading" ? `<span class="muted">올리는 중 ${Math.round(p.received_bytes / Math.max(1, p.size_bytes) * 100)}%</span>` : "-"}</td>
      <td style="white-space:nowrap"><button class="btn sm" data-pv="${p.id}">결과</button>${p.file_available ? `<a class="btn sm" href="${apiUrl(`perf/${p.id}/download`)}" aria-label="원본 내려받기">⬇</a>` : ""}</td></tr>`).join("")}</tbody></table></div>`
      : '<div class="small muted">이 기간에 성능 아카이브가 없습니다. 위 [파일 올리기]나 [점검 시작] 3단계 장비 칸에 perf_archive.7z 를 넣으면 여기에 보관됩니다.</div>';
    $$("[data-pv]", v).forEach((b) => b.onclick = () => perfDetail(+b.dataset.pv, load));
    const nPast = logs.filter((l) => l.past).length, nCur = logs.length - nPast;
    $$("[data-lt]", v).forEach((b) => { const n = { all: logs.length, cur: nCur, past: nPast }[b.dataset.lt]; b.innerHTML = `${{ all: "전체", cur: "이번 점검", past: "지난 점검" }[b.dataset.lt]} <span class="n">${n}</span>`; });
    const shown = logs.filter((l) => S.logTab === "all" || (S.logTab === "past") === l.past);
    const byMon = {}; shown.forEach((l) => { const k = l.collected_known ? l.collected_at.slice(0, 7) : "?"; (byMon[k] = byMon[k] || []).push(l); }); // 수집 일자 기준 월별, 미확인은 맨 앞 따로
    // 보고서 사용: 이 로그를 실제로 분석에 쓴 보고서 (초기화한 보고서가 아님) + 이번/지난 점검 상태
    const usedLinks = (l) => (l.used_in || []).map((r) => `<a class="chip normal" href="#/report/${r.id}" title="이 로그를 분석에 쓴 보고서 · 점검일 ${esc(r.date || "")}">${esc(r.no)}${r.date ? ` · ${esc(r.date.slice(0, 7))}` : ""}</a>`).join(" ");
    const useCell = (l) => `${logStateChip(l)}${l.etc ? "" : (l.used_in || []).length ? ` ${usedLinks(l)}` : ' <span class="small muted">보고서에 안 씀</span>'}`;
    const arch = c.can_archive_logs;
    $("#tl").innerHTML = ((del || arch) && shown.length ? `<div class="row arch-bulk" style="gap:6px"><label class="small row" style="gap:6px"><input type="checkbox" id="lg-all"> 보이는 ${shown.length}건 모두 고르기</label>
      ${arch ? '<button class="btn sm" id="lg-arch" disabled title="지우지 않고 지난 점검으로 보관">고른 로그를 지난 점검으로</button><button class="btn sm ghost" id="lg-unarch" disabled>고른 로그를 이번 점검으로</button>' : ""}${del ? `<button class="btn sm danger" id="lg-del" disabled>고른 로그 삭제</button>${nPast ? `<button class="btn sm ghost danger" id="lg-del-past">지난 점검 로그 모두 삭제</button>` : ""}<button class="btn sm ghost danger right" id="lg-del-all">이 고객 로그 모두 삭제</button>` : ""}</div>` : "")
      + (shown.length ? `<div style="overflow:auto"><table class="t mlist arch-log"><thead><tr>${del || arch ? '<th class="ck"></th>' : ""}<th>수집 일시</th><th>장비</th><th>파일</th><th>상태</th><th>보고서 사용</th><th></th></tr></thead><tbody>
      ${Object.entries(byMon).sort(([a], [b]) => a === "?" ? -1 : b === "?" ? 1 : b.localeCompare(a)).map(([m, ls]) => `<tr class="grp"><td colspan="${del || arch ? 7 : 6}">${del || arch ? `<label class="row" style="display:inline-flex;gap:6px;cursor:pointer"><input type="checkbox" data-lmon="${m}" aria-label="${m === "?" ? "수집일자 미확인" : esc(m.replace("-", "년 ")) + "월"} 로그 모두 고르기">` : ""}${m === "?" ? '수집일자 미확인 <span class="small muted">(파일에 날짜가 없음 · [입력]으로 넣어 주세요)</span>' : esc(m.replace("-", "년 ")) + "월"} <span class="muted">· ${ls.length}건</span>${del || arch ? "</label>" : ""}</td></tr>
      ${ls.map((l) => `<tr class="${l.past ? "is-past" : ""}${justUp(l.id) ? " just-up" : ""}">${del || arch ? `<td class="ck"><input type="checkbox" data-lsel="${l.id}" data-mon="${m}" data-past="${l.past ? 1 : 0}" aria-label="${esc(l.original_name)} 고르기"></td>` : ""}
        <td class="small nowrap" data-l="수집 일시">${l.etc ? esc(l.collected_at.replace("T", " ").slice(0, 16)) : colAt(l)} ${colEditBtn(l)}</td>
        <td class="small" data-l="장비">${l.equipment_name ? esc(l.equipment_name) : up ? `<select class="small" data-as="${l.id}" aria-label="장비 지정"><option value="">장비 지정…</option>${eqs.filter((e) => !e.disposed).map((e) => `<option value="${e.id}">${esc(e.name)}</option>`).join("")}</select>` : '<span style="color:var(--red-t)">장비 미지정</span>'}</td>
        <td data-l="파일"><b class="small fname" title="${esc(l.original_name)}">${l.etc ? "📎 " : ""}${esc(l.original_name)}</b>${justUpTag(l.id)}<div class="small muted">${fmtBytes(l.size_bytes)}${l.etc ? "" : ` · Aggr ${l.summary.aggregates} · Vol ${l.summary.volumes}${l.summary.failed_disks ? " · ❗Failed Disk " + l.summary.failed_disks : ""}`}${l.note ? ` · ${esc(l.note.slice(0, 40))}` : ""}</div></td>
        <td data-l="상태">${l.etc ? '<span class="chip gray">기타 파일</span>' : chip(l.summary.status)}</td><td data-l="보고서">${useCell(l)}${l.raw_purge_at ? `<div class="small muted">원본 삭제 예정 ${esc(l.raw_purge_at)}</div>` : l.raw_gone ? '<div class="small muted">원본 삭제됨 (분석 결과만)</div>' : ""}</td>
        <td class="nowrap">${l.etc ? "" : `<button class="btn sm" data-view="${l.id}">상세</button>`}${l.raw_gone ? "" : `<a class="btn sm" href="${apiUrl(`logs/${l.id}/download`)}" aria-label="원본 내려받기">⬇</a>`}${del ? `<button class="btn sm ghost danger" data-rm="${l.id}" aria-label="${esc(l.original_name)} 삭제">삭제</button>` : ""}</td></tr>`).join("")}`).join("")}</tbody></table></div>`
      : `<div class="empty"><div class="big">📭</div>${S.logTab === "cur" ? `이번 점검 로그가 없습니다.${up ? " 위 [파일 올리기]로 넣으세요." : ""}` : "조건에 맞는 로그가 없습니다. 기간을 넓혀 보세요."}</div>`);
    const selIds = () => $$("[data-lsel]", v).filter((x) => x.checked).map((x) => +x.dataset.lsel);
    const bulk = async (body, msg, btn) => { if (!(await confirmBox(msg))) return; await busy(btn, async () => { const r = await api(`customers/${cid}/logs/delete`, { method: "POST", body }); toast(`로그 ${r.deleted}건을 삭제했습니다.`, "ok"); route(); }); };
    const selBy = (past) => $$("[data-lsel]", v).filter((x) => x.checked && x.dataset.past === (past ? "1" : "0")).map((x) => +x.dataset.lsel);
    const syncDel = () => { const n = selIds().length; if ($("#lg-del")) { $("#lg-del").disabled = !n; $("#lg-del").textContent = n ? `고른 로그 ${n}건 삭제` : "고른 로그 삭제"; }
      const a = selBy(false).length, u = selBy(true).length;
      if ($("#lg-arch")) { $("#lg-arch").disabled = !a; $("#lg-arch").textContent = a ? `고른 ${a}건을 지난 점검으로` : "고른 로그를 지난 점검으로"; }
      if ($("#lg-unarch")) { $("#lg-unarch").disabled = !u; $("#lg-unarch").textContent = u ? `고른 ${u}건을 이번 점검으로` : "고른 로그를 이번 점검으로"; } };
    const archive = async (undo, btn) => { const ids = selBy(undo); if (!(await confirmBox(undo ? `고른 지난 점검 로그 ${ids.length}건을 다시 '이번 점검' 로그로 쓸까요?` : `고른 로그 ${ids.length}건을 '지난 점검'으로 보관할까요?\n\n지우지 않고, 다음 보고서에 자동으로 들어가지 않게만 합니다. 필요하면 [점검 시작] 3단계에서 직접 고를 수 있습니다.`))) return;
      await busy(btn, async () => { const r = await api(`customers/${cid}/logs/archive`, { method: "POST", body: { ids, undo } }); toast(`${r.changed}건을 ${undo ? "이번 점검" : "지난 점검"}으로 옮겼습니다.`, "ok"); route(); }); };
    $("#lg-arch") && ($("#lg-arch").onclick = (e) => archive(false, e.target)); $("#lg-unarch") && ($("#lg-unarch").onclick = (e) => archive(true, e.target));
    $$("[data-lsel]", v).forEach((x) => x.onchange = () => { const mb = $(`[data-lmon="${x.dataset.mon}"]`, v); if (mb) mb.checked = $$(`[data-mon="${x.dataset.mon}"]`, v).every((y) => y.checked); syncDel(); });
    $$("[data-lmon]", v).forEach((mb) => mb.onchange = () => { $$(`[data-mon="${mb.dataset.lmon}"]`, v).forEach((x) => x.checked = mb.checked); syncDel(); }); // 이 달 로그 모두 고르기
    $("#lg-all") && ($("#lg-all").onchange = (e) => { $$("[data-lsel], [data-lmon]", v).forEach((x) => x.checked = e.target.checked); syncDel(); });
    const warn = "\n\n이미 만든 보고서 파일(PPT·엑셀·PDF)은 그대로 남습니다. 삭제한 로그는 되살릴 수 없습니다.";
    $("#lg-del") && ($("#lg-del").onclick = (e) => bulk({ ids: selIds() }, `고른 로그 ${selIds().length}건을 삭제할까요?` + warn, e.target));
    $("#lg-del-past") && ($("#lg-del-past").onclick = (e) => bulk({ scope: "past" }, "초기화한 지난 점검 로그를 모두 삭제할까요? (기간·장비 조건과 상관없이 이 고객 전체)" + warn, e.target));
    $("#lg-del-all") && ($("#lg-del-all").onclick = (e) => bulk({ scope: "all" }, "이 고객의 로그를 모두 삭제할까요? (기간·장비 조건과 상관없이 이 고객의 모든 로그)" + warn, e.target));
    $$("[data-view]", v).forEach((b) => b.onclick = () => logDetail(+b.dataset.view));
    bindColEdit($("#tl"), logs, load);
    $$("[data-as]", v).forEach((s) => s.onchange = async () => { if (!s.value) return; await api(`logs/${s.dataset.as}?equipment_id=${s.value}`, { method: "PATCH" }); toast("장비가 지정되었습니다.", "ok"); load(); });
    $$("[data-rm]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("이 로그를 삭제할까요?" + warn)) { await api("logs/" + b.dataset.rm, { method: "DELETE" }); toast("삭제했습니다.", "ok"); route(); } });
  };
  $$("[data-lt]", v).forEach((b) => b.onclick = () => { S.logTab = b.dataset.lt; $$("[data-lt]", v).forEach((x) => { x.classList.toggle("on", x === b); x.setAttribute("aria-selected", x === b); }); load(); });
  $("#le").onchange = load; periodBind(v, "log", load);
  if (eqEd) {
    const again = () => pageLogs(v, cid);
    $("#add-eq").onclick = () => equipmentForm(cid, null, again);
    $$("[data-led]", v).forEach((b) => b.onclick = () => equipmentForm(cid, eqs.find((x) => x.id === +b.dataset.led), again));
    $$("[data-lrs]", v).forEach((b) => b.onclick = async () => { try { await api(`equipment/${b.dataset.lrs}/restore`, { method: "POST" }); toast("복원했습니다.", "ok"); again(); } catch (e) { toast(e.message, "err"); } });
  }
  $("#shw-d").onchange = () => { S.showDisposed = $("#shw-d").checked; route(); };
  // 장비별 보관 현황 줄 아래: 그 장비에 올린 로그 목록 (상세·내려받기·삭제)
  const eqLogs = async (id) => {
    const box = $(`[data-eqlogs="${id}"] .eq-logs-in`, v); if (!box) return;
    box.innerHTML = '<div class="small muted">불러오는 중…</div>';
    let ls = [], hs = null; try { [ls, hs] = await Promise.all([api(`customers/${cid}/logs?period=all&equipment_id=${id}${S.showDisposed ? "&disposed=1" : ""}`), api(`equipment/${id}/history`).catch(() => null)]); } catch (e) { box.innerHTML = `<div class="small" style="color:var(--red-t)">${esc(e.message)}</div>`; return; }
    const nm = eqName[id] || "";
    box.innerHTML = (ls.length ? `<div class="small" style="margin-bottom:6px"><b>${esc(nm)}</b>에 올린 로그 <b>${ls.length}</b>건 <span class="muted">(수집 시점별 · 최근 순 · 지난 점검 로그 포함)</span></div>
      <div style="overflow:auto"><table class="t mlist eq-log-t"><thead><tr><th>수집 일시</th><th>파일</th><th>상태</th><th>보고서 사용</th><th></th></tr></thead><tbody>${eqLogMonths(ls).map(([m, g]) => `<tr class="grp"><td colspan="5">${m === "?" ? '수집일자 미확인 <span class="small muted">(파일에 날짜가 없음 · ✏️ 로 넣어 주세요)</span>' : esc(m.replace("-", "년 ")) + "월"} <span class="muted">· ${g.length}건${g.some((l) => !l.past) ? " · 이번 점검 " + g.filter((l) => !l.past).length : ""}${g.some((l) => !l.etc && l.summary.status === "critical") ? " · 위험 " + g.filter((l) => !l.etc && l.summary.status === "critical").length : ""}${g.some((l) => !l.etc && l.summary.status === "warning") ? " · 요주의 " + g.filter((l) => !l.etc && l.summary.status === "warning").length : ""}</span></td></tr>${g.map((l) => `<tr class="${l.past ? "is-past" : ""}">
        <td class="small nowrap" data-l="수집 일시">${l.etc ? esc(l.collected_at.replace("T", " ").slice(0, 16)) : colAt(l)} ${colEditBtn(l)}</td>
        <td data-l="파일"><b class="small fname" title="${esc(l.original_name)}">${l.etc ? "📎 " : ""}${esc(l.original_name)}</b>${justUpTag(l.id)}<div class="small muted">${fmtBytes(l.size_bytes)}${l.etc ? "" : ` · Aggr ${l.summary.aggregates} · Vol ${l.summary.volumes}${l.summary.failed_disks ? " · ❗Failed Disk " + l.summary.failed_disks : ""}`}${l.note ? ` · ${esc(l.note.slice(0, 40))}` : ""}</div></td>
        <td data-l="상태">${l.etc ? '<span class="chip gray">기타 파일</span>' : chip(l.summary.status)}</td>
        <td data-l="보고서">${logStateChip(l)}${l.etc ? "" : (l.used_in || []).length ? (l.used_in || []).map((r) => ` <a class="chip normal" href="#/report/${r.id}" title="이 로그를 분석에 쓴 보고서 · 점검일 ${esc(r.date || "")}">${esc(r.no)}${r.date ? ` · ${esc(r.date.slice(0, 7))}` : ""}</a>`).join("") : ' <span class="small muted">보고서에 안 씀</span>'}</td>
        <td class="nowrap">${l.etc ? "" : `<button class="btn sm" data-elv="${l.id}">상세</button>`}${l.raw_gone ? "" : `<a class="btn sm" href="${apiUrl(`logs/${l.id}/download`)}" aria-label="원본 내려받기">⬇</a>`}${del ? `<button class="btn sm ghost danger" data-elr="${l.id}" aria-label="${esc(l.original_name)} 삭제">삭제</button>` : ""}</td></tr>`).join("")}`).join("")}</tbody></table></div>`
      : `<div class="small muted">${esc(nm)}에 올린 로그가 없습니다.${up ? " 위 [파일 올리기]로 넣으세요." : ""}</div>`) + eqHistoryHtml(hs); // 올린 로그가 위, 보고서 이력·변경 기록이 아래
    $$("[data-elv]", box).forEach((b) => b.onclick = () => logDetail(+b.dataset.elv));
    // 보고서는 [점검 건 · 보고서]에서 봅니다: 이 고객·이 장비로 좁혀 장비별 묶음으로 엽니다
    $$("[data-eqrep]", box).forEach((b) => b.onclick = () => { S.repF = { g: "eq", cid: String(cid), site: "", eq: String(id), open: {}, sel: null, seq: "" }; S.repEngineer = ""; location.hash = "#/reports"; });
    bindColEdit(box, ls, () => eqLogs(id));
    $$("[data-elr]", box).forEach((b) => b.onclick = async () => {
      if (!(await confirmBox("이 로그를 삭제할까요?\n\n이미 만든 보고서 파일(PPT·엑셀·PDF)은 그대로 남습니다. 삭제한 로그는 되살릴 수 없습니다."))) return;
      await busy(b, async () => { await api("logs/" + b.dataset.elr, { method: "DELETE" }); toast("삭제했습니다.", "ok"); await pageLogs(v, cid); });
    });
  };
  const openEq = (id) => {
    S.luOpen[cid] = S.luOpen[cid] === id ? null : id;
    $$("[data-eqlogs]", v).forEach((tr) => { tr.hidden = +tr.dataset.eqlogs !== S.luOpen[cid]; });
    $$("[data-eqrow]", v).forEach((tr) => tr.classList.toggle("open", +tr.dataset.eqrow === S.luOpen[cid]));
    if (S.luOpen[cid]) eqLogs(S.luOpen[cid]);
  };
  const pickEq = (id) => {
    if (!up || !$("#lu-e") || !eqs.some((e) => e.id === id && !e.disposed)) return;
    S.luEq[cid] = id; try { localStorage.setItem("mrs_luEq", JSON.stringify(S.luEq)); } catch (_) {}
    $("#lu-e").value = String(id);
    $$("[data-eqrow]", v).forEach((tr) => tr.classList.toggle("picked", +tr.dataset.eqrow === id));
    const card = $("#lu-drop").closest(".card"); card.classList.toggle("flash", false); void card.offsetWidth; card.classList.add("flash");
  };
  if (up && $("#lu-e")) $("#lu-e").onchange = () => pickEq(+$("#lu-e").value);
  $$("[data-eqprt]", v).forEach((b) => b.onclick = () => eqWorklogPrint(eqs.find((x) => x.id === +b.dataset.eqprt), c));
  $$("[data-eqrow]", v).forEach((tr) => tr.onclick = (e) => { if (e.target.closest("a, button, select, input")) return; pickEq(+tr.dataset.eqrow); openEq(+tr.dataset.eqrow); });
  if (S.luOpen[cid] && eqs.some((e) => e.id === S.luOpen[cid])) eqLogs(S.luOpen[cid]);
  // 장비 등록현황에서 장비를 눌러 들어온 경우: 그 장비 줄로 스크롤하고 강조
  if (S.luFocus) { const fid = S.luFocus, tr = $(`[data-eqrow="${fid}"]`, v); S.luFocus = null;
    if (tr) { pickEq(fid); setTimeout(() => { tr.scrollIntoView({ behavior: "smooth", block: "start" }); tr.classList.add("flash"); }, 200); } }
  if (up) {
    const refresh = async () => { await pageLogs(v, cid); const e2 = +($("#lu-e") || {}).value; if ($("#lu-st")) $("#lu-st").innerHTML = e2 ? upDoneHtml(e2) : ""; }; // 다시 그린 뒤에도 ✓ 올림 완료를 잠깐 보임
    if ($("#lu-drop")) setupDrop($("#lu-drop"), $("#lu-drop input"), async (files) => {
      const eid = +$("#lu-e").value; if (!eid) return toast("장비를 먼저 고르세요.", "err");
      try { await dropToEquipment(cid, eid, files, $("#lu-at").value, $("#lu-st")); await refresh(); } catch (e) { toast(e.message, "err"); $("#lu-st").innerHTML = ""; }
    });
    // 이 PC 오프라인 수집함에 담긴 이 고객 자료 → 보관함으로 (올린 자료는 수집함에서 지움)
    const drawBox = async () => {
      let box = []; try { box = (await OFF.list()).filter((it) => it.cid === cid); } catch (_) {}
      $("#lu-box").innerHTML = box.length ? `<div class="small">이 PC 수집함에 이 고객 자료 <b>${box.length}건</b></div>
        <div style="max-height:150px;overflow:auto;margin-top:6px">${box.map((it) => `<div class="file-row small"><span class="grow">${it.kind === "perf" ? "📈" : "📄"} ${esc(it.ename)} · ${esc(it.name)} <span class="muted">${fmtSize(it.size)} · ${esc(it.collected_at.replace("T", " "))}</span></span></div>`).join("")}</div>
        <button class="btn sm primary" id="lu-bin" style="margin-top:8px">⬆ ${box.length}건 보관함에 올리기</button>`
        : '<div class="small muted">이 PC 수집함에 이 고객 자료가 없습니다. 내부망에서 만든 .mrsbox 파일이 있으면 여세요.</div>';
      $("#lu-bin") && ($("#lu-bin").onclick = (e) => busy(e.target, async () => {
        let ok = 0, bad = 0;
        for (const it of box.slice().reverse()) { if (!eqs.some((x) => x.id === it.eid && !x.disposed)) { bad++; continue; } try { await boxUpload(it, $("#lu-bst")); ok++; } catch (_) { bad++; } }
        toast(`수집함 자료 ${ok}건을 보관함에 올렸습니다.${bad ? ` 올리지 못한 ${bad}건은 수집함에 남아 있습니다.` : ""}`, bad ? "err" : "ok"); await refresh();
      }));
    };
    $("#lu-bf").onclick = () => $("#lu-bff").click();
    $("#lu-bff").onchange = async (e) => { for (const f of [...e.target.files]) { try { const r = await OFF.importBox(f); toast(`${f.name}: ${r.added}건을 수집함에 담았습니다${r.skip ? ` · 이미 있는 ${r.skip}건 건너뜀` : ""}`, "ok"); } catch (err) { toast(`${f.name}: ${err.message}`, "err"); } } e.target.value = ""; drawBox(); };
    drawBox();
  }
  await load();
}

/* 로그 보정 표시 (2026-12-15): 잘리거나 뒤섞인 로그를 어떻게 바로잡아 읽었는지. 옮긴 조각·뺀 줄을 엔지니어가 알 수 있게 */
function repairBox(notes, line) {
  if (!notes || !notes.length) return "";
  const icon = { move: "↪", split: "✂", drop: "🚫", info: "ℹ" };
  return `<details class="repair-box" style="margin-top:12px;border:1px solid var(--amber-t,#c98a00);border-radius:8px;padding:8px 10px;background:rgba(255,190,0,.06)">
    <summary class="small" style="cursor:pointer"><b>🛠 ${esc(line || "로그 보정")}</b> <span class="muted">(펼쳐 보기)</span></summary>
    <div class="small muted" style="margin:6px 0">로그가 중간에 잘렸거나 명령어 출력이 뒤섞여 있어, 각 명령 출력의 머리줄·표 모양을 보고 제자리로 옮겨 읽었습니다. 구별할 수 없거나 앞뒤가 맞지 않는 줄은 빼고 읽어 그 값은 빈칸입니다(추정하지 않음).</div>
    ${notes.map((n) => `<div class="small" style="margin:3px 0">${icon[n.k] || "·"} ${n.cmd ? `<span class="mono">${esc(n.cmd)}</span> · ` : ""}${esc(n.msg)}${n.line ? `<div class="mono muted" style="font-size:11px;margin-left:18px">${esc(n.line)}</div>` : ""}${n.more ? ` <span class="muted">(외 ${n.more}건)</span>` : ""}</div>`).join("")}
  </details>`;
}
async function logDetail(id) {
  const l = await api("logs/" + id);
  const p = l.parsed || {}; const a = l.analysis;
  const m = modal(`<h3>📄 ${esc(l.original_name)}</h3><div class="row">${ring(a.score, a.status, 70)}<div><div>${chip(a.status, a.status_label)}</div>
    <div class="small muted" style="margin-top:6px">모델 ${esc(p.system?.model || "-")} · OS ${esc(p.system?.os_version || "-")} · S/N ${esc(p.system?.serial || "-")}</div></div></div>
    ${repairBox(p.repair, l.repair_line)}
    <div class="tabs" style="margin-top:14px"><button class="on" data-tab="f">진단</button><button data-tab="a">Aggregate</button><button data-tab="v">Volume</button><button data-tab="e">이벤트</button></div>
    <div data-pane="f">${a.findings.map((f) => `<div class="finding"><span class="sev ${f.severity}"></span><div><b>${esc(f.title)}</b>${evLine(f)}<div class="small">→ ${esc(f.recommendation)}</div><div class="ev-acts">${evidenceHtml(f.evidence)}${guideHtml(f.guide)}</div></div></div>`).join("") || '<div class="ok-box">이상 없음</div>'}</div>
    <div data-pane="a" hidden><table class="t"><thead><tr><th>Aggr</th><th>Node</th><th>Total</th><th>Used%</th></tr></thead><tbody>${(p.aggregates || []).map((g) => `<tr><td>${esc(g.name)}</td><td>${esc(g.node)}</td><td>${gb(g.total_gb)}</td><td>${g.pct}%</td></tr>`).join("")}</tbody></table></div>
    <div data-pane="v" hidden><table class="t"><thead><tr><th>Volume</th><th>Total</th><th>Used%</th><th>Inode%</th></tr></thead><tbody>${(p.volumes || []).map((g) => `<tr><td>${esc(g.name)}</td><td>${gb(g.total_gb)}</td><td>${g.pct}%</td><td>${g.inode_pct ?? "-"}</td></tr>`).join("")}</tbody></table></div>
    <div data-pane="e" hidden><table class="t"><thead><tr><th>Severity</th><th>Event</th><th>Count</th></tr></thead><tbody>${(p.events?.top || []).map((x) => `<tr><td>${esc(x.severity)}</td><td class="mono small">${esc(x.event)}</td><td>${x.count}</td></tr>`).join("")}</tbody></table></div>
    <div class="actions"><button class="btn" data-close>닫기</button></div>`, "wide");
  $$("[data-tab]", m).forEach((b) => b.onclick = () => { $$("[data-tab]", m).forEach((x) => x.classList.toggle("on", x === b)); $$("[data-pane]", m).forEach((pn) => pn.hidden = pn.dataset.pane !== b.dataset.tab); });
  animate(m);
}

/* 보고서 화면: 고객 전용 양식의 '작성 시 입력' (로그로 채울 수 없는 칸·표 줄). 보고서 전체 값 → 장비별 값 순서 */
function formFillCard(R, editable) {
  const T = R.form_tables || [], I = R.form_inputs || { report: [], eq: [] };
  if (!T.length && !I.report.length && !I.eq.length) return "";
  const ro = editable ? "" : "readonly";
  const lg = '<span class="chip sent" style="font-size:10px;padding:0 6px;margin-left:4px" title="로그에서 읽은 값입니다. 고치면 고친 값이 들어갑니다.">로그</span>'; // 로그에서 읽어 미리 채운 칸·표 (2026-12-11)
  const inp = (d) => `<div${d.multi ? ' style="grid-column:1 / -1"' : ""}><label class="f">${esc(d.label)}${d.auto ? lg : ""}</label>${d.multi ? `<textarea data-fin="${d.key}" ${d.eq_id ? `data-eq="${d.eq_id}"` : ""} rows="3" class="${String(d.value).trim() ? "" : "fx-new"}" ${ro}>${esc(d.value)}</textarea>` : `<input type="text" data-fin="${d.key}" ${d.eq_id ? `data-eq="${d.eq_id}"` : ""} value="${esc(d.value)}" class="${String(d.value).trim() ? "" : "fx-new"}" ${ro}>`}</div>`;
  const tbl = (t) => `<label class="f" style="margin-top:10px">${esc(t.title || "표")}${t.auto ? lg : ""} <span class="small muted">(열: ${esc(t.columns.join(" | "))}${t.repeat ? " · 장비 줄 아래에 붙습니다" : ""})</span></label>${t.history ? '<p class="small muted fx-hist-note" style="margin:0 0 4px">이 표에는 아래 <b>🗓️ 점검 이력</b> 카드(이력 대장)의 지난 점검 줄과 이번 점검 줄이 자동으로 들어갑니다. 과거 이력은 그 카드의 <b>[＋ 과거 이력 넣기]</b>로 넣으세요. 여기에는 대장에 없는 줄만 적고, 같은 날짜를 적으면 적은 대로 나옵니다.</p>' : ""}<textarea data-fx="${t.i}" rows="${Math.min(14, t.rows.length + 2)}" placeholder="${esc(t.columns.join(" | "))}  ← 한 줄에 한 행, 칸은 | 로 나눔" ${ro}>${esc(t.rows.map((r) => r.join(" | ")).join("\n"))}</textarea>`;
  const eqIds = [...new Set([...I.eq.map((d) => d.eq_id), ...T.filter((t) => t.eq_id).map((t) => t.eq_id)])];
  const eqName = (id) => (I.eq.find((d) => d.eq_id === id) || T.find((t) => t.eq_id === id) || {}).eq || "";
  const empty = [...I.report, ...I.eq].filter((d) => !String(d.value).trim()).length;
  return `<div class="card" style="margin-top:16px" id="fx-card"><div class="row"><h3 style="margin:0">📋 고객 전용 양식 · 작성 시 입력</h3><span class="small muted">${esc(R.form?.name || "")} · 로그에서 읽은 값(<b>로그</b> 표시)은 미리 채워 두었습니다. 로그에 없는 칸과 표의 줄을 적고, 틀린 값은 고칩니다. 저장한 뒤 [보고서 생성]을 다시 누르면 파일에 들어갑니다</span>
      ${empty ? `<span class="chip warning right">빈 칸 ${empty}개</span>` : ""}${editable ? `<button class="btn primary sm ${empty ? "" : "right"}" id="fx-save2">입력 저장</button>` : ""}</div>
    ${R.form_carried ? `<p class="small" id="fx-carried" style="color:var(--amber-t);margin:8px 0 0">지난 보고서 ${esc(R.form_carried)} 에 넣은 값을 이어받았습니다. 이번 점검 값이 맞는지 확인하고 고친 뒤 저장하세요.</p>` : ""}
    ${I.report.length ? `<div class="grid g3" style="margin-top:10px">${I.report.map(inp).join("")}</div>` : ""}
    ${T.filter((t) => !t.eq_id).map(tbl).join("")}
    ${eqIds.map((id, k) => `<details class="fx-eq" ${k === 0 || eqIds.length <= 2 ? "open" : ""}><summary><b>${esc(eqName(id))}</b> <span class="small muted">입력 칸 ${I.eq.filter((d) => d.eq_id === id).length}개 · 표 ${T.filter((t) => t.eq_id === id).length}개</span></summary>
      ${I.eq.some((d) => d.eq_id === id) ? `<div class="grid g3" style="margin-top:8px">${I.eq.filter((d) => d.eq_id === id).map(inp).join("")}</div>` : ""}${T.filter((t) => t.eq_id === id).map(tbl).join("")}</details>`).join("")}
    ${editable ? '<div class="row" style="margin-top:10px"><button class="btn primary right" id="fx-save">입력 저장</button></div>' : ""}</div>`;
}
// 보관함 한 줄의 상태 표시 (v39): 이번 점검 / 지난 점검 / 작업 일지에 붙여 넣은 자료 (누르면 그 지원 건으로)
function logStateChip(l) {
  const wl = l.from_worklog ? (l.incident_id ? ` <a class="chip wl-src" href="#/incident/${l.incident_id}" title="작업 일지 기록에 붙여 넣은 파일입니다. 누르면 그 지원 건을 엽니다.">작업 일지</a>` : ' <span class="chip wl-src" title="작업 일지 기록에 붙여 넣은 파일입니다.">작업 일지</span>') : "";
  if (l.from_worklog && l.past && !l.used_report) return wl.trim(); // 점검 로그가 아니라 지원 기록의 자료 (보고서가 자동으로 집지 않음)
  return (!l.past ? '<span class="chip sent">이번 점검</span>' : '<span class="chip gray">지난 점검</span>') + wl;
}
