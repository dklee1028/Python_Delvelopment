/* MRS 화면 · 메뉴와 화면 이동(주소 # 뒤 경로 → 화면 함수)
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 라우팅 ─────────────────────────
const ROUTES = [
  ["dashboard", "대시보드", I.dash, "report.view"],
  ["wlnew", "기록 추가", I.plus, "worklog.write"],
  ["incidents", "지원 건 · 벤더 케이스", I.warn, "customer.view"],
  ["overdue", "미해결 장애 및 작업", I.warn, "customer.view"], // 접수 1개월이 지나도 완료하지 않은 지원 건 (사용자 지시 2026-12-10)
  ["worklog", "기록 조회", I.doc, "customer.view"],
  ["wlstats", "통계 · 기간 보고", I.dash, "customer.view"],
  ["new", "점검 시작", I.plus, "report.create"],
  ["reports", "점검 건 · 보고서", I.doc, "report.view"],
  ["customers", "고객 · 전산담당자", I.users, "customer.view"],
  ["sitesplit", "센터(사이트)별 장비 배분", I.server, "customer.view"], // 1.0.151: 한 고객의 유지보수 대상장비를 지역별 센터(사이트)로 나눔 (사용자 2026-12-17)
  ["logs", "장비 · 로그 보관함", I.server, "customer.view"],
  ["collect", "오프라인 수집함", I.box, "log.upload"],
  ["templates", "고객 전용 양식", I.tpl, "report.view"],
  ["fwrules", "버전·펌웨어 기준", I.doc, "report.view"],
  ["users", "사용자 · 권한", I.shield, "report.view"],
  ["settings", "시스템 설정", I.gear, "settings.manage"],
  ["usage", "사용 기록 모니터링", I.dash, "@admin"], // 2.2.0: 화면 클릭 기록 — 관리자(역할)만 (사용자 2026-12-19 "관리자만 볼수 있도록")
];
// 왼쪽 메뉴: 묶음 제목 + 가는 선으로 이어진 하위 메뉴 (트리 모양)
const NAV_GROUPS = [
  [null, I.dash, ["dashboard"]], // 제목 없는 묶음 = 대분류(최상위) 메뉴
  ["작업 일지", I.tool, ["wlnew", "incidents", "overdue", "worklog", "wlstats"]], // v31: 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록
  ["점검 · 보고서", I.doc, ["new", "reports"]],
  ["고객 · 장비", I.server, ["customers", "sitesplit", "logs", "collect", "templates"]],
  ["관리", I.gear, ["fwrules", "users", "settings", "usage"]],
];
/* 2.0.0 샘플화면 디자인(사용자 2026-12-18 "샘플화면으로 디자인 해줘"): 왼쪽은 아이콘 위·글자 아래의 좁은 메뉴 줄(묶음 5개).
   묶음을 누르면 그 묶음의 첫 화면으로 가고, 마우스를 올리면 하위 메뉴가 옆으로 펼쳐집니다. 본문 위에는 같은 묶음의 하위 메뉴가 탭으로 보입니다. */
const navGroupOf = (r) => NAV_GROUPS.find((g) => g[2].includes(r === "report" ? "reports" : r === "incident" ? "incidents" : r));
const navOk = (r) => can(r[3]) && (!S.offline || r[0] === "collect" || (r[0] === "wlnew" && !S.standalone));
function navHtml() {
  const ok = ROUTES.filter(navOk);
  return NAV_GROUPS.map(([t, ico, ids]) => {
    const items = ok.filter((r) => ids.includes(r[0]));
    if (!items.length) return "";
    if (!t) return items.map((r) => `<a class="ng-top" href="#/${r[0]}" data-r="${r[0]}">${ico}<span>${r[1]}</span></a>`).join("");
    return `<div class="ng"><a class="ng-h" href="#/${items[0][0]}" data-g="${esc(t)}" aria-haspopup="true">${ico}<span>${t}</span></a><div class="ng-c"><div class="ng-ct" aria-hidden="true">${esc(t)}</div>${items.map((r) => `<a href="#/${r[0]}" data-r="${r[0]}"><span>${r[1]}</span></a>`).join("")}</div></div>`;
  }).join("");
}
// 본문 위 탭 줄: 지금 화면이 든 묶음의 하위 메뉴 (메뉴 줄과 같은 권한 규칙)
function subnavHtml(r) {
  const g = navGroupOf(r); if (!g || !g[0]) return "";
  const items = ROUTES.filter((x) => g[2].includes(x[0]) && navOk(x));
  if (items.length < 2) return "";
  const cur = r === "report" ? "reports" : r === "incident" ? "incidents" : r;
  return `<div class="subnav-in" role="tablist" aria-label="${esc(g[0])}">${items.map((x) => `<a href="#/${x[0]}" data-sr="${x[0]}" role="tab" aria-selected="${x[0] === cur}" class="${x[0] === cur ? "on" : ""}">${x[1]}</a>`).join("")}</div>`;
}
let deferredInstall = null;
addEventListener("beforeinstallprompt", (e) => { e.preventDefault(); deferredInstall = e; installBtnSync(); });
addEventListener("appinstalled", () => { deferredInstall = null; installBtnSync(); });
/* [내 PC에 MRS 설치] 버튼 (2026-12-11 고침, 사용자 "안된다": 이미 설치한 PC 에서도 버튼이 보이고 눌러도 알림 한 줄뿐이었음)
   - 설치한 앱 창으로 열었으면 버튼을 감춥니다.
   - 브라우저가 설치 창을 띄울 수 있으면(아직 설치 안 함) "내 PC에 MRS 설치" → 누르면 바로 설치 창.
   - 그렇지 않으면(이미 설치했거나 브라우저가 막음) "MRS 앱 열기 · 설치 안내" → 누르면 여는 법·아이콘 바꾸는 법·다시 설치하는 법을 창으로 보여 줍니다. */
const inApp = () => matchMedia("(display-mode: standalone)").matches || matchMedia("(display-mode: window-controls-overlay)").matches || navigator.standalone === true;
function installBtnSync() {
  const b = $("#install-btn"); if (!b) return;
  b.style.display = inApp() ? "none" : "";
  b.innerHTML = `${I.down} ${deferredInstall ? "내 PC에 MRS 설치" : "MRS 앱 열기 · 설치 안내"}`;
}
function installGuide() {
  modal(`<h3>MRS 앱 열기 · 설치 안내</h3>
    <p class="small muted" style="margin-top:0">이 브라우저에는 MRS 가 <b>이미 설치되어 있거나</b>, 브라우저가 설치 창을 바로 띄우지 못하는 상태입니다.</p>
    <div class="inst-g"><b>1. 이미 설치했다면 — 앱으로 열기</b><p>주소창 오른쪽 끝의 <b>[앱에서 열기]</b>를 누르면 MRS 창이 따로 열립니다. 바탕화면·작업 표시줄(Mac 은 Dock·Launchpad)의 MRS 아이콘으로도 열 수 있습니다.</p></div>
    <div class="inst-g"><b>2. 아이콘이 예전 그림이라면 — 새 아이콘 받기</b><p>① MRS 앱 창을 모두 닫았다가 다시 엽니다. ② 앱 창 오른쪽 위 <b>점 세 개(⋮)</b>를 누릅니다. ③ <b>[앱 업데이트 검토]</b>가 보이면 눌러서 확인합니다. 이 줄이 안 보이면 아래 3번처럼 지우고 다시 설치하면 바로 바뀝니다. 자료는 서버에 있어서 지워도 없어지지 않습니다.</p></div>
    <div class="inst-g"><b>3. 지우고 다시 설치하기</b><p>① MRS 앱 창 오른쪽 위 <b>점 세 개(⋮) › [MRS 제거]</b>. ② 이 화면(브라우저)을 새로 고칩니다(F5). ③ 주소창 오른쪽 끝의 <b>설치 아이콘(모니터에 ↓)</b> 또는 위쪽 <b>[내 PC에 MRS 설치]</b>를 누릅니다.</p></div>
    <div class="inst-g"><b>4. 처음 설치인데 버튼이 안 먹는다면</b><p>Chrome·Edge 의 <b>점 세 개(⋮) › 전송, 저장, 공유 › 페이지를 앱으로 설치</b>를 누릅니다. 주소가 <b>https://www.datanex.io.kr/mrs/</b> 인지도 확인하세요.</p></div>
    <div class="actions"><button class="btn primary" data-close>확인</button></div>`);
}
addEventListener("hashchange", () => route());

// 'MRS 오프라인 수집기' 파일(HTML 한 개)로 열었을 때: 서버 없이 수집함만 씁니다
const SA = window.MRS_STANDALONE || null;
async function boot() {
  try { document.documentElement.dataset.theme = localStorage.getItem("mrs-theme") || "light"; } catch (_) {}
  seasonApply(); // 2.5.0 계절·명절 테마 (season.js)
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
  $("#app").innerHTML = `
  <a class="skip" href="#" id="skip">본문으로 건너뛰기</a>
  <div class="shell">
    <header class="top">
      <button class="btn ghost burger" id="burger" aria-label="메뉴 열기">${I.menu}</button>
      <a class="top-logo" href="#/dashboard" title="대시보드"><img src="assets/icons/mrs-192.png" alt="MRS"></a>
      <div class="top-t"><h1 id="page-title">MRS</h1><div class="brand"><b>MRS</b> <span>Maintenance Report System</span></div></div>
      <div class="right row top-links">
        <span class="who" title="${esc(S.me.full_name || S.me.username)} · ${esc(S.me.role_label)}"><i class="st-dot${S.offline ? " off" : ""}" aria-hidden="true"></i><span class="who-t"><b>${esc(S.me.full_name || S.me.username)}</b><small>${esc(S.me.role_label)}</small></span></span>
        ${S.standalone ? "" : `<button class="tlk" id="install-btn">${I.down} 내 PC에 MRS 설치</button>`}
        ${S.offline ? '<span class="chip warning">오프라인</span>' : '<button class="tlk" id="mysign-btn" title="보고서·점검표 서명란에 넣을 내 서명을 미리 등록합니다">내 서명</button><button class="tlk" id="pw-btn">비밀번호</button>'}
        <button class="tlk tlk-i" id="season-btn" data-ssn-set title="계절 · 명절 테마 (켜기 · 끄기 · 둘러보기)" aria-label="계절 · 명절 테마 설정">${I.leaf}</button>
        <button class="tlk tlk-i" id="theme-btn" title="밝게 / 어둡게" aria-label="화면 테마 바꾸기">${I.moon}</button>
        ${S.offline ? "" : '<button class="tlk" id="logout-btn">로그아웃</button>'}
      </div>
    </header>
    <aside class="side" id="side">
      <nav class="nav" aria-label="주 메뉴">${navHtml()}</nav>
      <div class="foot"><div class="dx"><img src="assets/img/logo_color.png" alt="DATANEX"></div><span id="ver-line">MRS v${esc(MRS_VER.v)} · ${esc(S.me.role_label)}</span>${MRS_VER.d ? `<span class="ver-d" id="ver-date" title="프로그램을 마지막으로 고쳐 올린 시각">갱신 ${esc(MRS_VER.d)}</span>` : ""}</div>
    </aside>
    <div class="main">
      <div class="subnav" id="subnav" hidden></div>
      <main class="content" id="view" tabindex="-1"></main>
    </div>
  </div>`;
  $("#burger").onclick = () => $("#side").classList.toggle("open");
  /* 2.0.1 (사용자 2026-12-18 "해당 명령을 누르고 메뉴판 영역을 벗어나면 자동으로 없어졌으면"): 펼친 하위 메뉴에서 하나를 누르면 바로 닫고,
     마우스가 그 묶음을 벗어나면 다음에 올릴 때 다시 펼칩니다. 누른 링크에 포커스가 남아 :focus-within 으로 계속 펼쳐져 있던 것을 막습니다. */
  $$("#side .ng").forEach((g) => {
    g.addEventListener("click", (e) => { if (!e.target.closest("a")) return; g.classList.add("shut"); if (g.contains(document.activeElement)) document.activeElement.blur(); });
    g.addEventListener("mouseleave", () => { g.classList.remove("shut"); if (g.contains(document.activeElement)) document.activeElement.blur(); });
  });
  $("#logout-btn") && ($("#logout-btn").onclick = async () => { await api("auth/logout", { method: "POST" }); S.me = null; try { localStorage.removeItem("mrs-off-me"); } catch (_) {} render(); });
  $("#theme-btn").onclick = () => { const t = document.documentElement.dataset.theme === "dark" ? "light" : "dark"; document.documentElement.dataset.theme = t; try { localStorage.setItem("mrs-theme", t); } catch (_) {} };
  $("#skip").onclick = (e) => { e.preventDefault(); $("#view").focus(); }; // 메뉴를 건너뛰고 본문으로 (주소 # 경로는 건드리지 않음)
  $("#install-btn") && ($("#install-btn").onclick = async () => { if (!deferredInstall) return installGuide(); deferredInstall.prompt(); await deferredInstall.userChoice; deferredInstall = null; installBtnSync(); });
  installBtnSync();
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
  $$(".nav a[data-r]").forEach((a) => a.classList.toggle("on", a.dataset.r === r || (r === "report" && a.dataset.r === "reports") || (r === "incident" && a.dataset.r === "incidents")));
  { const g = navGroupOf(r); $$(".nav .ng-h").forEach((a) => a.classList.toggle("on", !!g && a.dataset.g === g[0])); const sn = $("#subnav"); if (sn) { sn.innerHTML = subnavHtml(r); sn.hidden = !sn.innerHTML; } }
  $("#side")?.classList.remove("open");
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
  const pages = { collect: pageCollect, dashboard: pageDashboard, new: pageNew, reports: pageReports, report: pageReport, customers: pageCustomers, sitesplit: pageSiteSplit, logs: pageLogs, templates: pageTemplates, users: pageUsers, settings: pageSettings, fwrules: pageFwRules, wlnew: pageWlNew, worklog: pageWorklog, wlstats: pageWlStats, overdue: pageOverdue, incidents: pageIncidents, incident: pageIncident, usage: pageUsage, qr: pageQr };
  const title = { report: "점검 건 · 보고서 상세", incident: "지원 건", qr: "QR 로 연 점검 건" }[r] || (ROUTES.find((x) => x[0] === r) || [, "MRS"])[1];
  $("#page-title").textContent = title;
  try { await (pages[r] || pageDashboard)(view, arg); if (my !== routeSeq) return; animate(view); a11yHeadings(view); if (r === "dashboard" || r === "worklog") wlqMount(view); }
  catch (e) { if (my === routeSeq) view.innerHTML = `<div class="missing">${esc(e.message)}</div>`; }
}
