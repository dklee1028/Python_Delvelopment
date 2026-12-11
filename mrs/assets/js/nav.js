/* MRS 화면 · 메뉴와 화면 이동(주소 # 뒤 경로 → 화면 함수)
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 라우팅 ─────────────────────────
const ROUTES = [ // [주소, 메뉴 이름, 아이콘, 권한, 화면 제목 아래 한 줄 설명]
  ["dashboard", "대시보드", I.dash, "report.view", ""],
  ["wlnew", "기록 추가", I.plus, "worklog.write", "장애 지원·작업 지원 내용을 그 자리에서 적습니다"],
  ["incidents", "지원 건 · 벤더 케이스", I.warn, "customer.view", "진행 중인 지원 건과 벤더 케이스"],
  ["overdue", "미해결 장애 및 작업", I.warn, "customer.view", "접수 1개월이 지나도 완료하지 않은 지원 건"], // (사용자 지시 2026-12-10)
  ["worklog", "기록 조회", I.doc, "customer.view", "기간·고객·분류로 기록 찾기"],
  ["wlstats", "통계 · 기간 보고", I.dash, "customer.view", "엔지니어별·장비별 통계와 기간 보고"],
  ["new", "점검 시작", I.plus, "report.create", "고객과 장비를 고르고 로그를 넣어 점검 건을 만듭니다"],
  ["reports", "점검 건 · 보고서", I.doc, "report.view", "점검 건과 완성한 보고서 관리"],
  ["customers", "고객 · 전산담당자", I.users, "customer.view", "고객, 전산담당자, 장비 등록"],
  ["logs", "장비 · 로그 보관함", I.server, "customer.view", "장비별·시점별 로그 보관과 조회"],
  ["collect", "오프라인 수집함", I.box, "log.upload", "인터넷이 안 되는 곳에서 모은 로그"],
  ["templates", "고객 전용 양식", I.tpl, "report.view", "고객이 원하는 양식 등록"],
  ["fwrules", "버전·펌웨어 기준", I.doc, "report.view", "권장 버전과 펌웨어 기준"],
  ["users", "사용자 · 권한", I.shield, "report.view", "사용자 등록과 권한"],
  ["settings", "시스템 설정", I.gear, "settings.manage", "메일, AI, 회사 정보"],
];
// 화면 틀은 PMS 와 같은 배치입니다(사용자 지시 2026-12-11 "PMS랑 똑같이 하고 색깔톤만 다르게"):
// 위쪽 줄에 큰 메뉴(묶음), 그 아래 줄에 묶음 안의 화면, 휴대폰은 아래쪽에 큰 메뉴
const NAV_GROUPS = [ // [열쇠, 이름, 아이콘, 화면들]
  ["home", "대시보드", I.dash, ["dashboard"]],
  ["wl", "작업 일지", I.tool, ["wlnew", "incidents", "overdue", "worklog", "wlstats"]], // v31: 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록
  ["rep", "점검 · 보고서", I.doc, ["new", "reports"]],
  ["cust", "고객 · 장비", I.server, ["customers", "logs", "collect", "templates"]],
  ["adm", "관리", I.gear, ["fwrules", "users", "settings"]],
];
const navOk = () => ROUTES.filter((r) => can(r[3]) && (!S.offline || r[0] === "collect" || (r[0] === "wlnew" && !S.standalone)));
const navSecs = () => { const ok = navOk(); return NAV_GROUPS.map(([k, t, ico, ids]) => ({ k, t, ico, items: ok.filter((r) => ids.includes(r[0])) })).filter((g) => g.items.length); };
function navHtml() { return navSecs().map((g) => `<a href="#/${g.items[0][0]}" data-s="${g.k}">${g.ico}<span>${g.t}</span></a>`).join(""); }
let deferredInstall = null;
addEventListener("beforeinstallprompt", (e) => { e.preventDefault(); deferredInstall = e; const b = $("#install-btn"); if (b) b.hidden = false; });
addEventListener("hashchange", () => route());
// 휴대폰에서 글자판이 올라오면 아래쪽 메뉴를 감춰 입력 칸을 가리지 않게 합니다 (PMS 와 같음)
if (window.visualViewport) {
  const kb = () => document.body.classList.toggle("kb", matchMedia("(max-width: 900px)").matches && visualViewport.height < innerHeight * 0.78 && /INPUT|TEXTAREA|SELECT/.test((document.activeElement || {}).tagName || ""));
  visualViewport.addEventListener("resize", kb); document.addEventListener("focusin", () => setTimeout(kb, 300)); document.addEventListener("focusout", () => setTimeout(kb, 100));
}

// 'MRS 오프라인 수집기' 파일(HTML 한 개)로 열었을 때: 서버 없이 수집함만 씁니다
const SA = window.MRS_STANDALONE || null;
async function boot() {
  try { document.documentElement.dataset.theme = localStorage.getItem("mrs-theme") || "light"; } catch (_) {}
  if (SA) { S.me = SA.me; S.offline = true; S.standalone = true; OFF.persist(); return render(); }
  if ("serviceWorker" in navigator) navigator.serviceWorker.register("sw.js").catch(() => {});
  try { S.me = await api("auth/me"); OFF.saveMe(); }
  catch (e) {
    S.me = null;
    // 인터넷이 안 되는 곳(내부망): 마지막으로 로그인했던 사용자로 '오프라인 수집함'만 엽니다
    if (e instanceof TypeError && OFF.me()) { S.me = OFF.me(); S.offline = true; }
  }
  render();
}

function render() {
  if (!S.me) return renderLogin();
  const nm = S.me.full_name || S.me.username || "?";
  $("#app").innerHTML = `
  <a class="skip" href="#" id="skip">본문으로 건너뛰기</a>
  <div class="app" id="shell">
    <header class="ptop">
      <a class="pbrand" href="#/${S.offline ? "collect" : "dashboard"}" aria-label="MRS 홈"><img src="assets/img/logo_color.png" alt="DATANEX"><b>MRS</b></a>
      <nav class="secs" id="nav" aria-label="주 메뉴">${navHtml()}</nav><span class="sp"></span>
      ${S.offline ? '<span class="chip warning">오프라인</span>' : ""}
      ${S.standalone ? "" : `<button class="kbtn" id="install-btn" ${deferredInstall ? "" : "hidden"} title="바탕화면에 MRS 아이콘을 만듭니다">${I.down}<span>내 PC에 MRS 설치</span></button>`}
      <div class="userbox" id="ub" tabindex="0" role="button" aria-haspopup="true" aria-label="${esc(nm)} · ${esc(S.me.role_label)} · 내 메뉴" title="${esc(nm)} · ${esc(S.me.role_label)}"><i class="av" aria-hidden="true">${esc([...nm][0])}</i><div class="who-t"><div class="nm">${esc(nm)}</div><div class="rl">${esc(S.me.role_label)}</div></div>
        <div class="umenu" id="ub-menu">${S.offline ? "" : `<button id="mysign-btn" title="보고서·점검표 서명란에 넣을 내 서명을 미리 등록합니다">${I.pen}내 서명</button><button id="pw-btn">${I.key}비밀번호 변경</button>`}<button id="theme-btn">${I.moon}밝게 / 어둡게</button>${S.offline ? "" : `<button id="logout-btn">${I.exit}로그아웃</button>`}</div></div>
    </header>
    <div class="subnav" id="subnav" hidden></div>
    <main class="page"><div class="phead"><h1 id="page-title">MRS</h1><p id="page-sub"></p></div><div class="content" id="view" tabindex="-1"></div></main>
    <footer class="pfoot">© ${new Date().getFullYear()} DATANEX · MRS v1.0</footer>
    <nav class="tabbar" aria-label="주 메뉴">${navHtml()}</nav>
  </div>`;
  // 오른쪽 위 내 이름 칸: 누르면 내 서명·비밀번호·밝게/어둡게·로그아웃이 펼쳐집니다 (PMS 와 같음)
  const ub = $("#ub"), mn = $("#ub-menu");
  ub.onclick = (e) => { if (e.target.closest("button")) { mn.classList.remove("open"); return; } mn.classList.toggle("open"); };
  ub.onkeydown = (e) => { if ((e.key === "Enter" || e.key === " ") && e.target === ub) { e.preventDefault(); mn.classList.toggle("open"); } else if (e.key === "Escape") mn.classList.remove("open"); };
  if (!render.bound) { render.bound = true; document.addEventListener("click", (e) => { if (!e.target.closest("#ub")) $("#ub-menu")?.classList.remove("open"); }); }
  $("#logout-btn") && ($("#logout-btn").onclick = async () => { await api("auth/logout", { method: "POST" }); S.me = null; try { localStorage.removeItem("mrs-off-me"); } catch (_) {} render(); });
  $("#theme-btn").onclick = () => { const t = document.documentElement.dataset.theme === "dark" ? "light" : "dark"; document.documentElement.dataset.theme = t; try { localStorage.setItem("mrs-theme", t); } catch (_) {} };
  $("#skip").onclick = (e) => { e.preventDefault(); $("#view").focus(); }; // 메뉴를 건너뛰고 본문으로 (주소 # 경로는 건드리지 않음)
  $("#install-btn") && ($("#install-btn").onclick = async () => { if (!deferredInstall) return toast("브라우저 메뉴 › '앱 설치'를 이용하세요."); deferredInstall.prompt(); await deferredInstall.userChoice; deferredInstall = null; $("#install-btn").hidden = true; });
  $("#pw-btn") && ($("#pw-btn").onclick = changePassword);
  $("#mysign-btn") && ($("#mysign-btn").onclick = mySignDialog);
  route();
  if (S.offline) return;
  OFF.prep(); WLQ.prep(); setTimeout(() => WLQ.auto(), 1500);
  if (S.me.must_change_pw) setTimeout(() => { toast("임시 비밀번호로 로그인했습니다. 비밀번호를 바꿔 주세요."); changePassword(); }, 400);
  if (!localStorage.getItem("mrs-install-hint") && !matchMedia("(display-mode: standalone)").matches) {
    setTimeout(() => { toast("처음 오셨군요! 상단 '내 PC에 MRS 설치'로 바탕화면에 MRS 아이콘을 만들 수 있습니다."); }, 1200);
    try { localStorage.setItem("mrs-install-hint", "1"); } catch (_) {}
  }
}

// 주소(# 뒤 경로)에 맞는 화면 함수를 부릅니다. 새 화면은 아래 pages 표와 위 ROUTES(메뉴)에 한 줄씩 넣습니다
let routeSeq = 0;
async function route() {
  if (!S.me) return;
  const [name, arg] = location.hash.replace(/^#\/?/, "").split("/");
  const r = S.offline ? (name === "wlnew" && !S.standalone && can("worklog.write") ? "wlnew" : "collect") : name === "equipment" ? "customers" : (name || "dashboard");
  // 위쪽 큰 메뉴와 그 아래 줄(묶음 안의 화면)에 지금 화면을 표시합니다. 아래 줄은 묶음이 바뀔 때만 새로 그립니다(깜빡임 막기)
  const cur = { report: "reports", incident: "incidents" }[r] || r, sec = navSecs().find((g) => g.items.some((x) => x[0] === cur));
  $$("[data-s]").forEach((a) => a.classList.toggle("on", !!sec && a.dataset.s === sec.k));
  const sub = $("#subnav"), subKey = sec && sec.items.length > 1 ? sec.k + ":" + sec.items.map((x) => x[0]).join(",") : "";
  if (sub.dataset.k !== subKey) { sub.dataset.k = subKey; sub.hidden = !subKey; sub.innerHTML = subKey ? `<div class="sub-in">${sec.items.map((x) => `<a href="#/${x[0]}" data-r="${x[0]}">${x[1]}</a>`).join("")}</div>` : ""; }
  $$("a", sub).forEach((a) => a.classList.toggle("on", a.dataset.r === cur));
  const subOn = $("a.on", sub), subIn = $(".sub-in", sub); if (subOn && subIn && subIn.scrollWidth > subIn.clientWidth) subIn.scrollLeft = subOn.offsetLeft - (subIn.clientWidth - subOn.offsetWidth) / 2;
  $("#shell").classList.toggle("has-sub", !!subKey);
  // 화면을 옮길 때마다 본문 틀을 새것으로 바꿉니다. 앞 화면이 늦게 받은 자료로 지금 화면을 덮어쓰거나 오류를 띄우지 못하게 합니다
  const my = ++routeSeq, old = $("#view"), view = old.cloneNode(false); old.replaceWith(view);
  // 깜빡임 막기(2026-12-10): 새 화면이 그려질 때까지 앞 화면을 그대로 보여 줍니다(눌리지는 않음). 빈 틀은 처음 열 때만 보입니다.
  // 떠오르는 움직임(.enter)은 다른 화면으로 옮길 때 한 번만 주고, 같은 화면을 다시 그릴 때는 주지 않습니다
  const moved = old.dataset.r !== r; view.dataset.r = r; view.classList.remove("enter");
  if (old.childNodes.length && !old.querySelector(":scope > .skeleton")) { for (const n of old.childNodes) view.appendChild(n.cloneNode(true)); view.classList.add("stale"); }
  else view.innerHTML = '<div class="skeleton" style="width:40%"></div><div class="skeleton"></div><div class="skeleton" style="width:70%"></div>';
  const mo = new MutationObserver(() => { mo.disconnect(); view.classList.remove("stale"); if (!moved) return; view.classList.add("enter"); window.scrollTo(0, 0); setTimeout(() => view.classList.remove("enter"), 450); });
  mo.observe(view, { childList: true });
  if (!S.catalog && !S.offline) S.catalog = await api("catalog").catch(() => null);
  if (my !== routeSeq) return;
  const pages = { collect: pageCollect, dashboard: pageDashboard, new: pageNew, reports: pageReports, report: pageReport, customers: pageCustomers, logs: pageLogs, templates: pageTemplates, users: pageUsers, settings: pageSettings, fwrules: pageFwRules, wlnew: pageWlNew, worklog: pageWorklog, wlstats: pageWlStats, overdue: pageOverdue, incidents: pageIncidents, incident: pageIncident };
  const title = { report: "점검 건 · 보고서 상세", incident: "지원 건" }[r] || (ROUTES.find((x) => x[0] === r) || [, "MRS"])[1];
  $("#page-title").textContent = title; $("#page-sub").textContent = name === r ? (ROUTES.find((x) => x[0] === r) || [])[4] || "" : "";
  $(".phead").hidden = r === "dashboard"; // 대시보드는 인사말이 제목 구실을 합니다 (PMS 와 같음)
  try { await (pages[r] || pageDashboard)(view, arg); if (my !== routeSeq) return; animate(view); a11yHeadings(view); if (r === "dashboard" || r === "worklog") wlqMount(view); }
  catch (e) { if (my === routeSeq) view.innerHTML = `<div class="missing">${esc(e.message)}</div>`; }
}
