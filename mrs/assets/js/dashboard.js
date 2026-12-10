/* MRS 화면 · 대시보드
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 대시보드 ─────────────────────────
async function pageDashboard(v) {
  S.dashScope = S.dashScope || "all";
  const d = await api("dashboard?scope=" + S.dashScope);
  const hour = new Date().getHours();
  const hi = hour < 12 ? "좋은 아침입니다" : hour < 18 ? "좋은 오후입니다" : "수고 많으셨습니다";
  const E = d.eq_status || []; S.dashEq = E;
  const cnt = (rows) => ({ c: rows.filter((x) => x.status === "critical").length, w: rows.filter((x) => x.status === "warning").length, n: rows.filter((x) => x.status === "normal").length, x: rows.filter((x) => x.status === "nolog").length });
  const all_ = cnt(E);
  const stack = (k) => { const t = k.c + k.w + k.n + k.x || 1; return `<div class="stack">${[["c", k.c], ["w", k.w], ["n", k.n], ["x", k.x]].map(([c, n]) => n ? `<span class="${c}" style="width:${n / t * 100}%" title="${n}"></span>` : "").join("")}</div>`; };
  S.dashBy = S.dashBy || "eng";
  const grouped = (() => { const g = {}; E.forEach((x) => { const k = S.dashBy === "dept" ? (x.dept || "부서 없음") : (x.engineer || "정 담당 없음"); (g[k] = g[k] || []).push(x); });
    return Object.entries(g).map(([k, rows]) => [k, rows, cnt(rows)]).sort((a, b) => b[2].c - a[2].c || b[2].w - a[2].w || b[1].length - a[1].length); })();
  const ST = { ...Object.fromEntries(Object.keys(STATUS).map((k) => [k, [STATUS[k], COLOR[k], TCOLOR[k]]])), nolog: ["로그 없음", "#b8c2ce", "var(--muted)"] };
  const risky = E.filter((x) => x.status === "critical" || x.status === "warning");
  v.innerHTML = `
  <div class="row dash-head"><b style="font-size:15px">${hi}, ${esc(S.me.full_name || S.me.username)}님</b><span class="small muted">이번 달 보고서 ${d.this_month}건</span>
    <div class="tabs right" style="margin:0;border:0" id="dsc">${[["all", "전체"], ...(d.can_team ? [["team", "우리 부서"]] : []), ["mine", "내 담당"]].map(([k, l]) => `<button data-ds="${k}" class="${S.dashScope === k ? "on" : ""}">${l}</button>`).join("")}</div>
    ${can("worklog.write") ? `<a class="btn primary sm wl-dashbtn" href="#/wlnew">${I.plus} 기록</a>` : ""}${can("report.create") ? '<a class="btn primary sm" href="#/new">＋ 점검 시작</a>' : ""}</div>
  ${d.worklog ? incDashHtml(d.worklog.incidents) : ""}
  ${d.worklog && d.worklog.today_mine_n ? `<div class="card wl-today"><div class="row" style="gap:8px"><h3 style="margin:0">오늘 내 기록 <span class="muted" style="font-weight:400">${d.worklog.today_mine_n}건</span></h3><span class="small muted">이번 달 전체 ${d.worklog.month_n}건</span><a class="btn sm right" href="#/worklog">기록 조회</a></div>
    <ul class="eq-hist-ev" style="margin-top:8px">${d.worklog.today_mine.map((r) => `<li><span class="muted nowrap">${esc(r.work_at.slice(11))}</span> ${wlChip(r.kind)} <b>${esc(r.customer_name)}</b>${r.equipment_name ? " · " + esc(r.equipment_name) : ""} ${esc(r.body)}</li>`).join("")}</ul></div>` : ""}
  ${d.unassigned ? `<a class="hint-box dash-warn" href="#/customers" data-unas>${I.warn}<span>정 담당이 정해지지 않은 고객이 <b>${d.unassigned}곳</b> 있습니다. 점검이 빠지지 않도록 담당을 정해 주세요. <u>고객 보기</u></span></a>` : ""}
  <div class="grid g5 dash-kpi" style="margin-top:10px">
    ${[["위험 · 요주의 장비", risky.length, "risk"], ["고객", d.customers, "customers"], ["관리 장비", d.equipment, "eq"], ["보관 로그 · 최근 3개월", d.logs, "logs"], ["보고서 · 3개월+진행 중", d.reports, "reports"]].map(([l, n, k]) =>
      `<div class="card kpi click${k === "risk" ? " kpi-risk" + (n ? " on" : "") : ""}" data-kp="${k}" tabindex="0" role="button"><div class="row"><div class="l">${l}</div><span class="go right">${k === "risk" ? "보기 →" : "목록 →"}</span></div><div class="v" data-count="${n}">0</div></div>`).join("")}
  </div>
  <div class="grid dash-main" style="margin-top:12px">
<div class="card" id="risk-card"><div class="row" style="margin-bottom:8px"><h3 style="margin:0">위험 · 요주의 장비</h3><span class="small muted right">줄을 누르면 장비 · 로그 보관함</span></div>
      <div class="dash-risk" style="overflow:auto;max-height:420px" tabindex="0" role="region" aria-label="위험 · 요주의 장비 목록"><table class="t mlist"><thead><tr><th>판정</th><th>고객</th><th>장비</th><th>정 담당</th><th>진단 건수</th><th>최근 로그</th></tr></thead><tbody>
      ${risky.sort((a, b) => (a.status === "critical" ? 0 : 1) - (b.status === "critical" ? 0 : 1) || b.crit - a.crit).map((x) => `<tr class="click" data-eqc="${x.customer_id}"><td>${chip(x.status)} <b class="m-only">${esc(x.customer)} · ${esc(x.name)}</b></td><td class="m-hide">${esc(x.customer)}</td><td class="m-hide"><b>${esc(x.name)}</b> <span class="small muted">${esc(x.model)}</span>${x.serial ? `<div class="small muted mono">S/N ${esc(x.serial)}</div>` : ""}</td><td class="small" data-l="정 담당">${esc(x.engineer || "-")}${x.dept ? `<div class="muted">${esc(x.dept)}</div>` : ""}</td><td class="small" data-l="진단">${x.crit ? `<b style="color:var(--red-t)">위험 ${x.crit}</b>` : ""}${x.crit && x.warn ? " · " : ""}${x.warn ? `<span style="color:var(--amber-t)">요주의 ${x.warn}</span>` : ""}</td><td class="small muted" data-l="최근 로그">${dt(x.at)}</td></tr>`).join("") || '<tr><td colspan="6"><div class="ok-box">위험·요주의 장비가 없습니다.</div></td></tr>'}</tbody></table></div></div>
    <div class="card"><div class="row" style="margin-bottom:8px"><h3 style="margin:0">장비 판정 현황</h3><span class="small muted">장비별 최신 로그 기준 · 총 ${E.length}대</span>
      <div class="tabs right" style="margin:0;border:0">${[["eng", "담당자별"], ["dept", "부서별"]].map(([k, l]) => `<button data-by="${k}" class="${S.dashBy === k ? "on" : ""}">${l}</button>`).join("")}</div></div>
      <div class="row" style="gap:18px;margin-bottom:10px">${Object.entries(ST).map(([k, [l, , t]]) => `<div><div class="small muted">${l}</div><b style="font-size:22px;color:${t}">${all_[{ critical: "c", warning: "w", normal: "n", nolog: "x" }[k]]}</b></div>`).join("")}<div class="grow">${stack(all_)}</div></div>
      <div class="legend" style="margin-bottom:6px">${Object.values(ST).map(([l, c]) => `<span><i style="background:${c}"></i>${l}</span>`).join("")}</div>
      <table class="t dash-grp"><thead><tr><th>${S.dashBy === "dept" ? "부서" : "정 담당자"}</th><th style="width:34%">판정 분포</th><th style="text-align:center">위험</th><th style="text-align:center">요주의</th><th style="text-align:center">정상</th><th style="text-align:center">계</th></tr></thead><tbody>
      ${grouped.map(([k, rows, c]) => { return `<tr class="click" data-grp="${esc(k)}"><td><b>${esc(k)}</b></td><td>${stack(c)}</td><td style="text-align:center;color:var(--red-t);font-weight:700">${c.c || ""}</td><td style="text-align:center;color:var(--amber-t);font-weight:700">${c.w || ""}</td><td style="text-align:center">${c.n || ""}</td><td style="text-align:center">${rows.length}</td></tr>`; }).join("") || '<tr><td colspan="6" class="muted small">장비가 없습니다.</td></tr>'}</tbody></table></div>
  </div>
  ${d.purge_candidates ? `<a class="hint-box dash-warn" href="#/customers" data-ended>${I.info}<span>계약 종료 후 3년이 지난 고객 <b>${d.purge_candidates}곳</b>의 로그·성능 원본을 정리할 수 있습니다. <u>계약 종료 고객 보기</u></span></a>` : ""}
  ${inspectCard(d.inspect)}
  <div class="card" style="margin-top:12px"><h3>최근 보고서</h3>${reportTable(d.recent, true)}</div>
  ${(d.approvals || []).length ? `<div class="card appr-card" style="margin-top:12px"><h3>승인 대기 · 위험 판정 보고서 ${d.approvals_total || d.approvals.length}건${(d.approvals_total || 0) > d.approvals.length ? ` <span class="small muted">(오래된 ${d.approvals.length}건 표시)</span>` : ""}</h3><p class="small muted" style="margin:0 0 8px">승인해야 담당 엔지니어가 고객에게 보낼 수 있습니다. 줄을 눌러 내용을 확인하고 [승인]을 누르세요.</p>${reportTable(d.approvals, true)}</div>` : ""}
  ${(d.sign_wait || []).length ? `<div class="card sg-card" style="margin-top:12px"><div class="row" style="margin-bottom:6px"><h3 style="margin:0">✍️ 고객 서명 대기 ${d.sign_wait_total || d.sign_wait.length}건</h3>${can("report.send") ? `<label class="btn sm right" tabindex="0" title="종이 서명본 스캔을 올리면 QR·파일 이름의 보고서 번호로 보고서를 찾아 줍니다">📎 서명본 스캔으로 찾기<input type="file" id="dash-scan" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" hidden></label>` : ""}</div><p class="small muted" style="margin:0 0 8px">최종 확정했지만 고객 서명을 아직 받지 못한 보고서입니다. 줄을 눌러 서명 요청을 보내거나 종이 서명본을 올리세요.</p>${reportTable(d.sign_wait, true)}</div>` : ""}
  ${d.attention.length ? `<div class="card" style="margin-top:12px"><h3>위험 판정 보고서</h3>${reportTable(d.attention, true)}</div>` : ""}
  ${(d.team || []).length ? `<div class="card" style="margin-top:12px"><h3>${S.me.role === "admin" || can("user.manage") ? "전체 담당자 현황" : "우리 부서 현황"}</h3><div style="overflow:auto"><table class="t"><thead><tr><th>담당자</th><th>부서</th><th style="text-align:center">정 담당 고객</th><th style="text-align:center">진행 중</th><th style="text-align:center">이번 달 완료</th><th style="text-align:center">위험 보고서</th><th style="text-align:center">위험 고객</th><th>최근 로그인</th></tr></thead><tbody>
    ${d.team.map((t) => `<tr class="click" data-eng="${t.id}"><td><b>${esc(t.name)}</b> <span class="small muted">${esc(t.title)} · ${esc(t.role_label)}</span></td><td class="small">${t.dept ? esc(t.dept) : '<span class="muted">-</span>'}</td>
      <td style="text-align:center">${t.main}</td><td style="text-align:center">${t.in_progress}</td><td style="text-align:center">${t.done_month}</td>
      <td style="text-align:center">${t.critical ? `<span class="chip critical">${t.critical}</span>` : "0"}</td><td style="text-align:center">${t.crit_customers ? `<span class="chip critical">${t.crit_customers}</span>` : "0"}</td><td class="small muted">${dt(t.last_login)}</td></tr>`).join("")}</tbody></table></div></div>` : ""}`;
  $$("[data-by]", v).forEach((b) => b.onclick = () => { S.dashBy = b.dataset.by; route(); });
  $("[data-unas]", v) && ($("[data-unas]", v).onclick = () => { S.custScope = "unassigned"; });
  $("[data-ended]", v) && ($("[data-ended]", v).onclick = () => { S.custScope = "ended"; });
  $$("[data-eqc]", v).forEach((r) => r.onclick = () => { location.hash = "#/logs/" + r.dataset.eqc; });
  $$("[data-insp]", v).forEach((r) => r.onclick = (e) => { if (!e.target.closest("a")) location.hash = "#/customers/" + r.dataset.insp; });
  $$("[data-grp]", v).forEach((r) => r.onclick = () => eqListModal(`${r.dataset.grp} 장비`, grouped.find(([k]) => k === r.dataset.grp)[1]));
  $$("[data-kp]", v).forEach((c) => c.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); c.click(); } });
  $$("[data-kp]", v).forEach((c) => c.onclick = () => {
    const k = c.dataset.kp;
    if (k === "customers") { S.custScope = "all"; location.hash = "#/customers"; }
    else if (k === "reports") { S.repEngineer = ""; location.hash = "#/reports"; }
    else if (k === "eq") eqListModal("관리 장비", E);
    else if (k === "risk") $("#risk-card").scrollIntoView({ behavior: "smooth", block: "start" });
    else logListModal();
  });
  bindReportRows(v);
  $("#dash-scan") && ($("#dash-scan").onchange = (e) => busy(e.target.parentElement, async () => { const f = e.target.files[0]; e.target.value = ""; if (f) await scanFind(f, d.sign_wait || []); }));
  $$("[data-ds]", v).forEach((b) => b.onclick = () => { S.dashScope = b.dataset.ds; route(); });
  $$("[data-eng]", v).forEach((r) => r.onclick = () => { S.repEngineer = r.dataset.eng; location.hash = "#/reports"; });
}
// 종이 서명본 스캔 → 보고서 찾기: ① 사진이면 브라우저 QR 인식(지원할 때) ② 파일 이름의 보고서 번호 ③ 서명 대기 목록에서 고르기
async function scanFind(file, waits) {
  let no = "";
  if (/^image\//.test(file.type) && "BarcodeDetector" in window) {
    try { const bd = new BarcodeDetector({ formats: ["qr_code"] }); const img = await createImageBitmap(file); const codes = await bd.detect(img);
      const hit = codes.map((c) => c.rawValue).find((x) => /MRS-\d{8}-\d{3}/.test(x)); if (hit) no = hit.match(/MRS-\d{8}-\d{3}(-R\d+)?/)[0]; } catch (_) {}
  }
  if (!no) { const mm = file.name.match(/MRS-\d{8}-\d{3}(-R\d+)?/i); if (mm) no = mm[0].toUpperCase(); }
  let r = null;
  if (no) { try { r = await api("reports/by-no/" + no); } catch (err) { toast(err.message, "err"); } }
  const go = (rid) => { S.pendingScan = { id: +rid, file }; location.hash = "#/report/" + rid; };
  if (r) { toast(`보고서 ${no} 를 찾았습니다. 서명하신 분 이름을 확인하고 올리세요.`, "ok"); return go(r.id); }
  if (!waits.length) return toast("스캔에서 보고서 번호를 찾지 못했습니다. 보고서 화면에서 [종이 서명본 올리기]로 올려 주세요.", "err");
  const m = modal(`<h3>어느 보고서의 서명본인가요?</h3><p class="small muted" style="margin-top:0">스캔에서 보고서 번호(QR)를 읽지 못했습니다. <b>${esc(file.name)}</b>를 붙일 보고서를 고르세요.</p>
    <div class="sheet-eqs">${waits.map((x) => `<label class="file-row"><input type="radio" name="sf-r" value="${x.id}"><span class="grow"><b>${esc(x.title)}</b><div class="small muted mono">${esc(x.report_no)} · ${esc(x.customer_name)}</div></span></label>`).join("")}</div>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sf-go">이 보고서에 올리기</button></div>`);
  $("#sf-go", m).onclick = () => { const x = $("[name=sf-r]:checked", m); if (!x) return toast("보고서를 고르세요.", "err"); m.remove(); go(x.value); };
}

// 대시보드 '정기점검 진행' 카드: 이번 달 할 일 대비 끝난 곳, 기한 지난 곳, 작성 중인 곳
function inspectCard(k) {
  if (!k || !k.total) return `<div class="card" style="margin-top:12px"><h3>정기점검 진행</h3><div class="small muted">정기점검 주기가 정해진 고객이 없습니다. 고객 [수정]에서 주기(매월·분기·반기·연 1회)를 정하면 예정일과 진행 상황이 여기에 나옵니다.</div></div>`;
  const goal = k.done_month + k.month + k.overdue, pct = goal ? Math.round(k.done_month / goal * 100) : 100;
  const st = (x) => x.state === "overdue" ? `<span class="chip critical">${-x.days}일 지남</span>` : x.done_month && x.state === "ok" ? '<span class="chip normal">이번 달 완료</span>'
    : x.state === "soon" ? `<span class="chip warning">${x.days ? x.days + "일 남음" : "오늘"}</span>` : '<span class="chip gray">이번 달 예정</span>';
  return `<div class="card insp-card" style="margin-top:12px"><div class="row" style="margin-bottom:10px"><h3 style="margin:0">정기점검 진행</h3><span class="small muted">주기가 정해진 고객 ${k.total}곳 · 이번 달 기준${k.logs_only ? ` · <b style="color:var(--blue)">로그만 있고 보고서 없는 곳 ${k.logs_only}</b>` : ""}</span><a class="small right" href="#/customers">고객 목록 →</a></div>
    <div class="insp-kpi">${[["기한 지남", k.overdue, "var(--red-t)"], ["이번 달 남음", k.month, "var(--amber-t)"], ["작성 중", k.progress, "var(--blue)"], ["이번 달 완료", k.done_month, "var(--green-t)"]].map(([l, n, c]) => `<div><div class="small muted">${l}</div><b style="color:${n ? c : "var(--muted)"}">${n}</b><span class="small muted">곳</span></div>`).join("")}
      <div class="grow"><div class="small muted">이번 달 진행률 ${pct}%</div><div class="insp-bar" role="progressbar" aria-valuenow="${pct}" aria-valuemin="0" aria-valuemax="100" aria-label="이번 달 정기점검 진행률"><span style="width:${pct}%"></span></div></div></div>
    ${k.items.length ? `<div style="overflow:auto;margin-top:10px"><table class="t mlist"><thead><tr><th>상태</th><th>고객</th><th>주기</th><th>예정일</th><th>마지막 점검</th><th>정 담당</th><th>진행</th></tr></thead><tbody>
      ${k.items.map((x) => `<tr class="click" data-insp="${x.customer_id}"><td>${st(x)} <b class="m-only">${esc(x.name)}</b></td><td class="m-hide"><b>${esc(x.name)}</b></td><td class="small" data-l="주기">${esc(x.label)}</td><td class="small mono" data-l="예정일">${esc(x.due)}</td><td class="small muted" data-l="마지막 점검">${esc(x.last || "없음")}</td><td class="small" data-l="정 담당">${esc(x.engineer || "없음")}</td>
        <td class="small" data-l="진행">${x.logs_only ? `<a class="chip sent" href="#/new/${x.customer_id}" title="이번 점검 로그 ${x.logs_only}건이 있는데 진행 중 보고서가 없습니다">로그 있음 · 보고서 없음</a>` : x.progress ? `<a href="#/report/${x.progress.id}">${chip(x.progress.status, (S.catalog?.status || {})[x.progress.status])} ${esc(x.progress.no)}</a>` : x.done_month && x.state === "ok" ? '<span class="muted">완료</span>' : can("report.create") ? '<a class="btn sm" href="#/new">보고서 만들기</a>' : "-"}</td></tr>`).join("")}</tbody></table></div>`
      : '<div class="ok-box" style="margin-top:10px">이번 달 남은 정기점검이 없습니다.</div>'}</div>`;
}
// 대시보드 목록 창: 장비 / 로그
function eqListModal(title, rows) {
  const m = modal(`<h3>${esc(title)} <span class="small muted" style="font-weight:400">${rows.length}대</span></h3><input type="search" id="eqf" placeholder="고객·장비·담당자 검색" style="max-width:260px">
    <div style="overflow:auto;max-height:60vh;margin-top:8px"><table class="t"><thead><tr><th>판정</th><th>고객</th><th>장비</th><th>모델</th><th>정 담당</th><th>부서</th><th>최근 로그</th></tr></thead><tbody id="eqb"></tbody></table></div>
    <div class="actions"><button class="btn" data-close>닫기</button></div>`, "wide");
  const draw = () => { const q = $("#eqf", m).value.trim();
    $("#eqb", m).innerHTML = rows.filter((x) => !q || [x.customer, x.name, x.engineer, x.dept, x.model].join(" ").includes(q)).map((x) => `<tr class="click" data-eqc="${x.customer_id}"><td>${x.status === "nolog" ? '<span class="chip gray">로그 없음</span>' : chip(x.status)}</td><td>${esc(x.customer)}</td><td><b>${esc(x.name)}</b></td><td class="small">${esc(x.model)}</td><td class="small">${esc(x.engineer || "-")}</td><td class="small">${esc(x.dept || "-")}</td><td class="small muted">${esc(x.at || "-")}</td></tr>`).join("");
    $$("[data-eqc]", m).forEach((r) => r.onclick = () => { m.remove(); location.hash = "#/logs/" + r.dataset.eqc; }); };
  $("#eqf", m).oninput = draw; draw();
}
async function logListModal() {
  let rows = await api("logs-recent?" + periodQs("lgm", new URLSearchParams({ limit: 500 })));
  const m = modal(`<h3>보관 로그 <span class="small muted" style="font-weight:400" id="lgn">${rows.length}건</span></h3><div class="row" style="gap:6px"><input type="search" id="lgf" placeholder="고객·장비·파일 검색" style="max-width:260px">${periodHtml("lgm")}</div>
    <div style="overflow:auto;max-height:60vh;margin-top:8px"><table class="t"><thead><tr><th>수집 시점</th><th>고객</th><th>장비</th><th>파일</th><th>판정</th></tr></thead><tbody id="lgb"></tbody></table></div>
    <div class="actions"><button class="btn" data-close>닫기</button></div>`, "wide");
  const draw = () => { const q = $("#lgf", m).value.trim();
    $("#lgb", m).innerHTML = rows.filter((x) => !q || [x.customer_name, x.equipment_name, x.original_name].join(" ").includes(q)).map((x) => `<tr class="click" data-lc="${x.customer_id}"><td class="small">${dt(x.collected_at)}</td><td>${esc(x.customer_name)}</td><td>${esc(x.equipment_name || "-")}</td><td class="small">${esc(x.original_name)}</td><td>${chip(x.status || "normal")}</td></tr>`).join("");
    $$("[data-lc]", m).forEach((r) => r.onclick = () => { m.remove(); location.hash = "#/logs/" + r.dataset.lc; }); };
  periodBind(m, "lgm", async () => { rows = await api("logs-recent?" + periodQs("lgm", new URLSearchParams({ limit: 500 }))); $("#lgn", m).textContent = rows.length + "건"; draw(); });
  $("#lgf", m).oninput = draw; draw();
}
function reportTable(rows, compact = false) {
  if (!rows.length) return `<div class="empty"><div class="big">${I.folder}</div>아직 보고서가 없습니다.${can("report.create") ? '<div style="margin-top:10px"><a class="btn sm primary" href="#/new">＋ 점검 시작</a></div>' : ""}</div>`;
  const sel = !compact && can("report.delete"); // 보고서 관리 목록: 골라서 삭제
  return `<table class="t mlist"><thead><tr>${sel ? '<th class="m-hide" style="width:28px"><input type="checkbox" id="rsel-all" aria-label="전체 선택"></th>' : ""}<th>보고서</th><th>고객</th><th>담당</th><th>유형</th>${compact ? "" : "<th>장비</th>"}<th>판정</th><th>상태</th><th>수정일</th>${compact ? "" : "<th></th>"}</tr></thead><tbody>
  ${rows.map((r) => `<tr class="click" data-open="${r.id}">${sel ? `<td class="m-hide"><input type="checkbox" data-rsel="${r.id}" aria-label="${esc(r.report_no)} 선택"></td>` : ""}<td><a class="rlink" href="#/report/${r.id}"><b>${esc(r.title)}</b></a><div class="small muted mono">${esc(r.report_no)}</div></td><td data-l="고객">${esc(r.customer_name)}</td>
    <td class="small" data-l="담당">${esc(r.engineer_name || "-")}${r.created_by_name && r.created_by_name !== r.engineer_name ? `<div class="muted">작성 ${esc(r.created_by_name)}</div>` : ""}</td>
    <td data-l="유형">${esc(r.report_type_label)}${r.work_subtype_label ? `<div class="small muted">${esc(r.work_subtype_label)}</div>` : ""}</td>
    ${compact ? "" : `<td data-l="장비">${r.equipment_count}대</td>`}
    <td data-l="판정">${chip(r.overall_status || "normal")}</td><td data-l="상태">${chip(r.status, r.status_label)}${r.sign_required && r.sign_status ? `<div style="margin-top:3px">${signChip({ status: r.sign_status })}</div>` : ""}${r.field_out && ["draft", "review"].includes(r.status) ? `<div style="margin-top:3px"><span class="chip sent" title="현장용으로 출력한 점검 건입니다. 최종 보고서를 확정해야 끝납니다 · 마지막 출력 ${esc(r.field_out.at)}">🖨️ 현장 출력함</span></div>` : ""}${r.scan_count ? `<div style="margin-top:3px"><span class="chip gray" title="이 보고서에 붙은 스캔 파일(현장 점검표 스캔·종이 서명본) 수">📎 스캔 ${r.scan_count}</span></div>` : ""}</td><td class="small muted" data-l="수정일">${dt(r.updated_at)}</td>
    ${compact ? "" : `<td style="white-space:nowrap" class="m-hide"><a class="btn sm" href="#/report/${r.id}">열기</a>${sel ? `<button class="btn sm danger" data-rdel="${r.id}">삭제</button>` : ""}</td>`}</tr>`).join("")}
  </tbody></table>`;
}
function bindReportRows(v, rows = [], reload) {
  // 줄 어디를 눌러도 열림 (체크칸·버튼은 제외)
  $$("[data-open]", v).forEach((tr) => tr.onclick = (e) => { if (!e.target.closest("button, a, input, label")) location.hash = "#/report/" + tr.dataset.open; });
  if (!reload) return;
  const picked = () => $$("[data-rsel]", v).filter((c) => c.checked).map((c) => +c.dataset.rsel);
  const bar = $("#rsel-bar"), upd = () => { const n = picked().length; if (bar) bar.innerHTML = n ? `<span class="small"><b>${n}건</b> 선택</span><button class="btn sm danger" id="rsel-del">선택 삭제</button><button class="btn sm ghost" id="rsel-clr">선택 해제</button>` : "";
    $("#rsel-del") && ($("#rsel-del").onclick = () => delReports(rows.filter((r) => picked().includes(r.id)), reload));
    $("#rsel-clr") && ($("#rsel-clr").onclick = () => { $$("[data-rsel], #rsel-all", v).forEach((c) => c.checked = false); upd(); }); };
  $$("[data-rsel]", v).forEach((c) => c.onchange = upd);
  $("#rsel-all", v) && ($("#rsel-all", v).onchange = (e) => { $$("[data-rsel]", v).forEach((c) => c.checked = e.target.checked); upd(); });
  $$("[data-rdel]", v).forEach((b) => b.onclick = () => delReports(rows.filter((r) => r.id === +b.dataset.rdel), reload));
  upd();
}
// 보고서 삭제 (목록에서 한 건 또는 여러 건). 생성된 PPT·엑셀·PDF 파일도 함께 지우고, 이 보고서로 초기화한 로그는 지난 점검으로 남김
async function delReports(list, reload) {
  if (!list.length) return;
  const sent = list.filter((r) => ["sent", "approved"].includes(r.status)).length;
  const msg = `${list.length === 1 ? `"${list[0].title}" (${list[0].report_no})` : `보고서 ${list.length}건`}을 삭제할까요? 생성된 파일도 함께 지워지고 되돌릴 수 없습니다.${sent ? ` 이 중 ${sent}건은 승인·발송된 보고서입니다.` : ""}`;
  if (!(await confirmBox(msg, "삭제"))) return;
  let ok = 0; const errs = [];
  for (const r of list) { try { await api("reports/" + r.id, { method: "DELETE" }); ok++; } catch (e) { errs.push(`${r.report_no}: ${e.message}`); } }
  if (ok) toast(`${ok}건 삭제했습니다.`, "ok"); if (errs.length) toast(errs.join(" / "), "err");
  await reload();
}
