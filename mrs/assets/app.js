/* MRS – Management Report System (vanilla JS SPA, hash routing) */
"use strict";

// ───────────────────────── 기본 유틸 ─────────────────────────
const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];
const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
const S = { me: null, catalog: null, customers: [] };
const STATUS = { critical: "위험", warning: "요주의", normal: "정상" };
const COLOR = { critical: "var(--red)", warning: "var(--amber)", normal: "var(--green)" };
const TCOLOR = { critical: "var(--red-t)", warning: "var(--amber-t)", normal: "var(--green-t)" }; // 글자용 (흰 바탕 명암비 4.5:1 이상)

// PHP 웹호스팅용: 모든 요청을 api/index.php?p=경로 로 보내고, PUT/DELETE/PATCH 는 POST + 헤더로 바꿉니다.
const apiUrl = (path) => { const [p, q] = path.split("?"); return "api/index.php?p=" + p.split("/").map(encodeURIComponent).join("/") + (q ? "&" + q : ""); };
async function api(path, opt = {}) {
  const m = opt.method || "GET";
  const init = { method: m === "GET" ? "GET" : "POST", headers: {}, credentials: "same-origin" };
  if (m !== "GET") { init.headers["X-MRS"] = "1"; if (m !== "POST") init.headers["X-HTTP-Method-Override"] = m; }
  if (opt.form) init.body = opt.form;
  else if (opt.body !== undefined) { init.body = "b64:" + btoa(unescape(encodeURIComponent(JSON.stringify(opt.body)))); init.headers["Content-Type"] = "text/plain"; }
  const res = await fetch(apiUrl(path), init);
  if (res.status === 401 && !path.startsWith("auth/")) { S.me = null; render(); throw new Error("로그인이 필요합니다."); }
  const ct = res.headers.get("content-type") || "";
  const data = ct.includes("json") ? await res.json() : await res.text();
  if (!ct.includes("json")) throw new Error(`서버 응답 오류 (${res.status}). 호스팅이 요청을 막았거나 서버 설정 문제일 수 있습니다.`);
  if (!res.ok) throw new Error((data && data.detail) ? (typeof data.detail === "string" ? data.detail : JSON.stringify(data.detail)) : res.statusText);
  return data;
}
const can = (p) => S.me && S.me.permissions.includes(p);

const toastWarnings = (r) => ((r && r.warnings) || []).forEach((w) => toast(w, "err"));
function toast(msg, kind = "") {
  const t = document.createElement("div");
  t.className = "toast " + kind;
  t.setAttribute("role", kind === "err" ? "alert" : "status");
  t.innerHTML = `<span class="ti">${kind === "err" ? I.warn : kind === "ok" ? I.ok : I.info}</span><span>${esc(msg)}</span>`;
  $("#toasts").appendChild(t);
  setTimeout(() => { t.style.transition = "opacity .4s"; t.style.opacity = 0; setTimeout(() => t.remove(), 400); }, kind === "err" ? 7000 : 3800); // 오류는 읽을 시간을 더 줍니다
}
async function busy(btn, fn) {
  const html = btn.innerHTML; btn.disabled = true; btn.innerHTML = `<span class="spin"></span> 처리 중…`;
  try { return await fn(); } catch (e) { toast(e.message, "err"); } finally { btn.disabled = false; btn.innerHTML = html; }
}
function modal(html, cls = "") {
  // 모달을 연 버튼에 포커스가 남아 있으면 Enter 가 그 버튼을 다시 눌러 모달이 겹겹이 쌓입니다 → 포커스를 모달 안으로 옮김
  const opener = document.activeElement; if (opener && opener !== document.body) opener.blur();
  const bg = document.createElement("div");
  bg.className = "modal-bg";
  bg.innerHTML = `<div class="modal ${cls}" role="dialog" aria-modal="true" tabindex="-1">${html}</div>`;
  bg.addEventListener("mousedown", (e) => { if (e.target === bg) bg.remove(); });
  $("#modal-root").appendChild(bg);
  $$("[data-close]", bg).forEach((b) => b.onclick = () => bg.remove());
  // 첫 입력칸, 없으면 주 버튼(확인·저장)에 포커스
  const first = $$("input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([readonly]):not([disabled]), select, textarea:not([readonly])", bg).find((x) => x.offsetParent !== null);
  setTimeout(() => { if (bg.isConnected) (first || modalPrimary(bg) || $("[data-close]", bg) || $(".modal", bg)).focus(); }, 0);
  // 닫히면 원래 버튼으로 포커스만 돌려줌 (다시 열리지 않음)
  new MutationObserver((_, ob) => { if (!bg.isConnected) { ob.disconnect(); if (opener && opener.isConnected && !$(".modal-bg")) try { opener.focus({ preventScroll: true }); } catch (_) {} } }).observe($("#modal-root"), { childList: true });
  return bg;
}
// Enter 로 누를 버튼: 확인·저장(primary). 위험 버튼(삭제 등)은 [취소]+[위험] 두 개뿐인 확인창일 때만
const modalPrimary = (bg) => {
  const bs = $$(".actions .btn", bg).filter((b) => !b.disabled && b.offsetParent !== null && b.closest(".actions").parentElement.closest(".modal-bg") === bg);
  const p = bs.filter((b) => b.classList.contains("primary")).pop(); if (p) return p;
  return bs.length === 2 && bs[1].classList.contains("danger") && bs[0].hasAttribute("data-close") ? bs[1] : null;
};
// 모달 키보드: 맨 위 모달에만 적용 · Esc = 닫기(취소) · Enter = 확인/저장 · Tab 은 모달 안에서만 이동
// 입력칸에서 Enter → 같은 창(카드·폼) 안의 다음 칸으로. 다음 칸이 없으면 null
const FIELD_SEL = "input:not([type=hidden]):not([type=file]):not([type=button]):not([type=submit]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled]):not([readonly])";
const isTextInput = (t) => t.tagName === "INPUT" && !["checkbox", "radio", "button", "submit", "file", "hidden"].includes(t.type);
function nextField(t, box) {
  const f = $$(FIELD_SEL, box).filter((x) => x.offsetParent !== null);
  const i = f.indexOf(t); return i >= 0 && i < f.length - 1 ? f[i + 1] : null;
}
function goNext(n) { n.focus(); if (n.select && isTextInput(n)) try { n.select(); } catch (_) {} }
// 모달이 없는 일반 화면: 입력칸 Enter = 다음 칸 (로그인처럼 form 이면 마지막 칸 Enter = 제출)
addEventListener("keydown", (e) => {
  if (e.key !== "Enter" || e.shiftKey || e.ctrlKey || e.altKey || e.isComposing || e.keyCode === 229) return;
  if ($("#modal-root > .modal-bg")) return;
  const t = e.target; if (!isTextInput(t) && t.tagName !== "SELECT") return;
  const box = t.closest("form") || t.closest(".card") || t.closest(".content"); if (!box) return;
  const n = nextField(t, box);
  if (n) { e.preventDefault(); goNext(n); }
});
addEventListener("keydown", (e) => {
  const all = $$("#modal-root > .modal-bg"); const bg = all[all.length - 1]; if (!bg) return;
  if (e.isComposing || e.keyCode === 229) return; // 한글 입력 조합 중
  if (e.key === "Escape") { e.preventDefault(); bg.remove(); return; }
  const t = e.target;
  if (!bg.contains(t)) { // 모달 밖(뒤 화면)에 포커스가 있으면 키가 뒤 화면 버튼을 누르지 않게 막음
    if (e.key === "Enter" || e.key === " ") { e.preventDefault(); const p = e.key === "Enter" && modalPrimary(bg); if (p) p.click(); else $(".modal", bg).focus(); }
    if (e.key === "Tab") { e.preventDefault(); $(".modal", bg).focus(); }
    return;
  }
  if (e.key === "Enter" && e.ctrlKey) { const p = modalPrimary(bg); if (p) { e.preventDefault(); p.click(); } return; } // Ctrl+Enter = 어디서든 저장 (메모칸 포함)
  if (e.key === "Enter" && !e.shiftKey) {
    if (["TEXTAREA", "BUTTON", "A"].includes(t.tagName)) return; // 줄바꿈 · 버튼 자체 동작
    // 입력칸·선택칸: 다음 칸으로, 마지막 칸이면 확인·저장
    const n = (isTextInput(t) || t.tagName === "SELECT") && nextField(t, bg);
    if (n) { e.preventDefault(); goNext(n); return; }
    if (t.tagName === "INPUT" && !isTextInput(t)) return;
    const p = modalPrimary(bg); if (p) { e.preventDefault(); p.click(); }
  } else if (e.key === "Tab") {
    const f = $$("a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled])", bg).filter((x) => x.offsetParent !== null);
    if (!f.length) return;
    if (e.shiftKey && (t === f[0] || !f.includes(t))) { e.preventDefault(); f[f.length - 1].focus(); }
    else if (!e.shiftKey && (t === f[f.length - 1] || !f.includes(t))) { e.preventDefault(); f[0].focus(); }
  }
}, true);
function confirmBox(msg, okLabel = "확인", noLabel = "취소") {
  return new Promise((ok) => {
    const m = modal(`<h3>확인</h3><p style="white-space:pre-line">${esc(msg)}</p><div class="actions"><button class="btn" data-close>${esc(noLabel)}</button><button class="btn primary" id="cf-ok">${esc(okLabel)}</button></div>`);
    $("#cf-ok", m).onclick = () => { m.remove(); ok(true); };
  });
}
function countUp(el) {
  const end = +el.dataset.count; const t0 = performance.now();
  const step = (t) => { const p = Math.min(1, (t - t0) / 900); el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3))).toLocaleString(); if (p < 1) requestAnimationFrame(step); };
  requestAnimationFrame(step);
}
function animate(root) {
  $$("[data-count]", root).forEach(countUp);
  requestAnimationFrame(() => $$(".bar > i[data-w]", root).forEach((b) => b.style.width = b.dataset.w + "%"));
  $$(".ring[data-p]", root).forEach((r) => {
    const end = +r.dataset.p; const t0 = performance.now();
    const f = (t) => { const p = Math.min(1, (t - t0) / 1000); const v = end * (1 - Math.pow(1 - p, 3)); r.style.setProperty("--p", v); $("b", r).textContent = Math.round(v); if (p < 1) requestAnimationFrame(f); };
    requestAnimationFrame(f);
  });
}
function confetti() {
  const c = $("#confetti"), x = c.getContext("2d"); c.width = innerWidth; c.height = innerHeight;
  const cols = ["#1969a5", "#2b86c9", "#5fb2ee", "#ffd36e", "#2e9e6a", "#ffffff"];
  const ps = Array.from({ length: 160 }, () => ({ x: innerWidth / 2, y: innerHeight / 3, vx: (Math.random() - .5) * 16, vy: Math.random() * -14 - 4, s: Math.random() * 6 + 4, c: cols[Math.floor(Math.random() * cols.length)], r: Math.random() * 6 }));
  let n = 0;
  const loop = () => {
    x.clearRect(0, 0, c.width, c.height);
    ps.forEach((p) => { p.vy += .45; p.x += p.vx; p.y += p.vy; p.r += .1; x.save(); x.translate(p.x, p.y); x.rotate(p.r); x.fillStyle = p.c; x.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2); x.restore(); });
    if (++n < 160) requestAnimationFrame(loop); else x.clearRect(0, 0, c.width, c.height);
  };
  loop();
}
const chip = (st, label) => `<span class="chip ${esc(st)}"><span class="dot"></span>${esc(label || STATUS[st] || st)}</span>`;
const ring = (score, st, size = 84) => `<div class="ring" data-p="${score}" style="--c:${COLOR[st] || "var(--blue)"};width:${size}px;height:${size}px"><b>0</b></div>`;
const dt = (s) => esc(String(s || "").replace("T", " ").slice(0, 16)); // 날짜·시각은 YYYY-MM-DD HH:mm 로 통일
const fmtBytes = (n) => n > 1048576 ? (n / 1048576).toFixed(1) + " MB" : (n / 1024).toFixed(0) + " KB";
const gb = (v) => v >= 1024 ? (v / 1024).toFixed(1) + " TB" : (v || 0).toFixed(0) + " GB";

// ───────────────────────── 아이콘 ─────────────────────────
const I = {
  cal: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>',
  search: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>',
  tool: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.5-.5-.5-2.5z"/></svg>',
  puzzle: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3h4v3a2 2 0 1 0 4 0V3h3v7h-3a2 2 0 1 0 0 4h3v7h-7v-3a2 2 0 1 0-4 0v3H3v-7h3a2 2 0 1 0 0-4H3V3z"/></svg>',
  slide: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="13" rx="1.5"/><path d="M12 17v4M8 21h8"/></svg>',
  sheet: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="1.5"/><path d="M4 9h16M4 15h16M10 3v18"/></svg>',
  menu: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>',
  moon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>',
  down: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>',
  link: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/></svg>',
  ok: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12.5l3 3 5-6"/></svg>',
  warn: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18h.01"/></svg>',
  info: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5h.01"/></svg>',
  folder: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>',
  dash: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>',
  plus: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>',
  doc: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h6"/></svg>',
  users: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6M17 11a3 3 0 1 0 0-6M22 21c0-3-2-5-5-5.5"/></svg>',
  server: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/></svg>',
  tpl: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/></svg>',
  gear: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/></svg>',
  box: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 7l9-4 9 4v10l-9 4-9-4z"/><path d="M3 7l9 4 9-4M12 11v10"/></svg>',
  shield: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l8 4v5c0 5-3.5 8.5-8 9-4.5-.5-8-4-8-9V7z"/><path d="M9 12l2 2 4-4"/></svg>',
};

// ───────────────────────── 라우팅 ─────────────────────────
const ROUTES = [
  ["dashboard", "대시보드", I.dash, "report.view"],
  ["wlnew", "기록 추가", I.plus, "worklog.write"],
  ["incidents", "장애 건 · 벤더 케이스", I.warn, "customer.view"],
  ["worklog", "기록 조회", I.doc, "customer.view"],
  ["wlstats", "통계 · 기간 보고", I.dash, "customer.view"],
  ["new", "점검 시작", I.plus, "report.create"],
  ["reports", "점검 건 · 보고서", I.doc, "report.view"],
  ["customers", "고객 · 전산담당자", I.users, "customer.view"],
  ["logs", "장비 · 로그 보관함", I.server, "customer.view"],
  ["collect", "오프라인 수집함", I.box, "log.upload"],
  ["templates", "고객 전용 양식", I.tpl, "report.view"],
  ["fwrules", "버전·펌웨어 기준", I.doc, "report.view"],
  ["users", "사용자 · 권한", I.shield, "report.view"],
  ["settings", "시스템 설정", I.gear, "settings.manage"],
];
// 왼쪽 메뉴: 묶음 제목 + 가는 선으로 이어진 하위 메뉴 (트리 모양)
const NAV_GROUPS = [
  [null, I.dash, ["dashboard"]], // 제목 없는 묶음 = 대분류(최상위) 메뉴
  ["작업 일지", I.tool, ["wlnew", "incidents", "worklog", "wlstats"]], // v31: 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록
  ["점검 · 보고서", I.doc, ["new", "reports"]],
  ["고객 · 장비", I.server, ["customers", "logs", "collect", "templates"]],
  ["관리", I.gear, ["fwrules", "users", "settings"]],
];
function navHtml() {
  const ok = ROUTES.filter((r) => can(r[3]) && (!S.offline || r[0] === "collect" || (r[0] === "wlnew" && !S.standalone)));
  return NAV_GROUPS.map(([t, ico, ids]) => {
    const items = ok.filter((r) => ids.includes(r[0]));
    if (!items.length) return "";
    if (!t) return items.map((r) => `<a class="ng-top" href="#/${r[0]}" data-r="${r[0]}">${ico}<span>${r[1]}</span></a>`).join("");
    return `<div class="ng"><div class="ng-h">${ico}<span>${t}</span></div><div class="ng-c">${items.map((r) => `<a href="#/${r[0]}" data-r="${r[0]}"><span>${r[1]}</span></a>`).join("")}</div></div>`;
  }).join("");
}
let deferredInstall = null;
addEventListener("beforeinstallprompt", (e) => { e.preventDefault(); deferredInstall = e; const b = $("#install-btn"); if (b) b.hidden = false; });
addEventListener("hashchange", () => route());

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
  $("#app").innerHTML = `
  <a class="skip" href="#" id="skip">본문으로 건너뛰기</a>
  <div class="shell">
    <aside class="side" id="side">
      <div class="brand"><img src="assets/icons/mrs-192.png" alt=""><div><b>MRS</b><span>Management Report System</span></div></div>
      <nav class="nav" aria-label="주 메뉴">${navHtml()}</nav>
      <div class="foot"><div class="dx"><img src="assets/img/logo_color.png" alt="DATANEX"></div><span>MRS v1.0 · ${esc(S.me.role_label)}</span></div>
    </aside>
    <div class="main">
      <header class="top">
        <button class="btn ghost burger" id="burger" aria-label="메뉴 열기">${I.menu}</button>
        <h1 id="page-title">MRS</h1>
        <div class="right row">
          ${S.standalone ? "" : `<button class="btn sm install" id="install-btn" ${deferredInstall ? "" : "hidden"}>${I.down} 내 PC에 MRS 설치</button>`}
          <button class="btn sm ghost" id="theme-btn" title="밝게 / 어둡게" aria-label="화면 테마 바꾸기">${I.moon}</button>
          <span class="who" title="${esc(S.me.full_name || S.me.username)} · ${esc(S.me.role_label)}"><i class="av" aria-hidden="true">${esc([...(S.me.full_name || S.me.username || "?")][0])}</i><span class="who-t"><b>${esc(S.me.full_name || S.me.username)}</b><small>${esc(S.me.role_label)}</small></span></span>
          ${S.offline ? '<span class="chip warning">오프라인</span>' : '<button class="btn sm ghost" id="mysign-btn" title="보고서·점검표 서명란에 넣을 내 서명을 미리 등록합니다">내 서명</button><button class="btn sm ghost" id="pw-btn">비밀번호</button><button class="btn sm ghost" id="logout-btn">로그아웃</button>'}
        </div>
      </header>
      <main class="content" id="view" tabindex="-1"></main>
    </div>
  </div>`;
  $("#burger").onclick = () => $("#side").classList.toggle("open");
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

// ───────────────────────── 작업 일지 (v31) ─────────────────────────
// 사이트별 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록. 내부용 (고객 보고서에는 들어가지 않음)
const WL_KIND = { fault: "장애지원", work: "작업지원", remote: "원격지원", part: "부품교체", mail: "메일대응", etc: "기타" };
const wlChip = (k) => `<span class="chip wlk wlk-${esc(k)}">${esc(WL_KIND[k] || k)}</span>`;
const wlLocal = (d = new Date()) => { const x = new Date(d.getTime() - d.getTimezoneOffset() * 60000); return x.toISOString().slice(0, 16); }; // 이 기기의 지금 시각 YYYY-MM-DDTHH:mm
const wlQs = (o) => Object.entries(o).filter(([, v]) => v !== "" && v != null).map(([k, v]) => k + "=" + encodeURIComponent(v)).join("&");
const wlPlace = (r) => esc(r.customer_name) + (r.site_name ? " · " + esc(r.site_name) : "") + (r.customer_ended ? ' <span class="chip gray">계약 종료</span>' : "");
// 장비 화면 등 다른 화면의 버튼: [이 장비에 기록] [이 장비 기록 모두 보기]
addEventListener("click", (e) => {
  const n = e.target.closest("[data-wlnew]"), a = e.target.closest("[data-wlall]");
  if (n) { e.preventDefault(); const [c, s, q] = n.dataset.wlnew.split(":"); S.wlPre = { customer_id: +c || "", site_id: +s || "", equipment_id: +q || "" }; location.hash = "#/wlnew"; }
  else if (a) { e.preventDefault(); const [c, q] = a.dataset.wlall.split(":"); S.wlF = { customer_id: +c || "", equipment_id: +q || "", equipment_name: a.dataset.name || "" }; location.hash = "#/worklog"; }
});

// ───────────────────────── 작업 일지 더하기 (v33): 사진 · 오프라인 임시 저장 ─────────────────────────
const WLF = new Map(); // 화면에 그린 기록의 사진 목록 (기록 id → [사진…])
const wlPhotoUrl = (f) => apiUrl("worklog/files/" + f.id);
function wlThumbs(r) {
  const fs = r.files || []; WLF.set(r.id, fs);
  return fs.length ? `<span class="wl-phs">${fs.map((f, i) => `<button type="button" class="wl-ph" data-ph="${r.id}:${i}" aria-label="사진 ${i + 1} 크게 보기"><img src="${wlPhotoUrl(f)}" alt="" loading="lazy"></button>`).join("")}</span>` : "";
}
// 큰 사진은 올리기 전에 긴 변 1920 으로 줄임 (휴대폰 사진 한 장이 수 MB → 수백 KB). 줄일 수 없으면 원본 그대로
async function wlShrink(file) {
  try {
    const bmp = await createImageBitmap(file, { imageOrientation: "from-image" });
    const k = Math.min(1, 1920 / Math.max(bmp.width, bmp.height));
    if (k === 1 && file.size < 1500000 && /jpe?g/i.test(file.type)) { bmp.close && bmp.close(); return file; }
    const c = document.createElement("canvas"); c.width = Math.max(1, Math.round(bmp.width * k)); c.height = Math.max(1, Math.round(bmp.height * k));
    const g = c.getContext("2d"); g.fillStyle = "#fff"; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height); bmp.close && bmp.close();
    const b = await new Promise((ok) => c.toBlob(ok, "image/jpeg", 0.85));
    return b ? new File([b], (file.name || "photo").replace(/\.\w+$/, "") + ".jpg", { type: "image/jpeg" }) : file;
  } catch (_) { return file; }
}
async function wlUpload(id, files) {
  const fd = new FormData(); files.forEach((f, i) => fd.append("files[]", f, f.name || `photo${i + 1}.jpg`));
  return api(`worklog/${id}/files`, { method: "POST", form: fd });
}
function wlPhotoView(rid, idx) {
  const fs = WLF.get(rid) || []; if (!fs.length) return;
  let i = Math.min(idx, fs.length - 1);
  const m = modal("", "wide wl-pv"), box = $(".modal", m);
  const draw = () => {
    const f = fs[i];
    box.innerHTML = `<div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">사진 ${i + 1} / ${fs.length}</h3><span class="small muted">${esc(f.name)} · ${esc(f.by)} · ${dt(f.at)}</span></div>
      <div class="wl-pv-img"><img src="${wlPhotoUrl(f)}" alt="기록에 붙인 사진 ${i + 1}"></div>
      <div class="actions">${fs.length > 1 ? '<button class="btn" data-pv="-1">이전</button><button class="btn" data-pv="1">다음</button>' : ""}<a class="btn" href="${wlPhotoUrl(f)}" download="${esc(f.name || "photo.jpg")}">${I.down} 내려받기</a>${can("worklog.write") ? '<button class="btn danger" data-pvdel>이 사진 지우기</button>' : ""}<button class="btn primary" data-pvx>닫기</button></div>`;
  };
  box.onclick = async (e) => {
    const nv = e.target.closest("[data-pv]");
    if (nv) { i = (i + +nv.dataset.pv + fs.length) % fs.length; draw(); return; }
    if (e.target.closest("[data-pvx]")) { m.remove(); return; }
    if (e.target.closest("[data-pvdel]")) {
      if (!await confirmBox("이 사진을 지울까요? 지운 사실은 감사 기록에 남습니다.", "지우기")) return;
      try { await api("worklog/files/" + fs[i].id, { method: "DELETE" }); fs.splice(i, 1); toast("사진을 지웠습니다.", "ok"); m.remove(); route(); } catch (err) { toast(err.message, "err"); }
    }
  };
  draw();
}
// 이미 적은 기록에 사진 더 붙이기: [사진] 버튼 → 파일 고르기 → 줄여서 올림
function wlPhotoAdd(rid) {
  const inp = document.createElement("input"); inp.type = "file"; inp.accept = "image/*"; inp.multiple = true;
  inp.onchange = async () => {
    const fl = [...inp.files]; if (!fl.length) return;
    toast(`사진 ${fl.length}장을 올리는 중입니다.`);
    try { await wlUpload(rid, await Promise.all(fl.map(wlShrink))); toast("사진을 붙였습니다.", "ok"); route(); } catch (e) { toast(e.message, "err"); }
  };
  inp.click();
}
addEventListener("click", (e) => {
  const ph = e.target.closest("[data-ph]"), ad = e.target.closest("[data-phadd]");
  if (ph) { e.preventDefault(); const [r, i] = ph.dataset.ph.split(":"); wlPhotoView(+r, +i); }
  else if (ad) { e.preventDefault(); wlPhotoAdd(+ad.dataset.phadd); }
});
const wlKey = () => (crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + "-" + Math.random().toString(36).slice(2, 12) + "-" + Math.random().toString(36).slice(2, 12));
// 쓰던 글: 창을 닫거나 새로 고쳐도 하루 동안 남김 (이 기기에만)
const wlDraft = {
  get() { try { const d = JSON.parse(localStorage.getItem("mrs-wl-draft") || "null"); return d && d.uid === S.me.id && Date.now() - d.t < 86400000 && (d.F.body || "").trim() ? d : null; } catch (_) { return null; } },
  set(F) { try { localStorage.setItem("mrs-wl-draft", JSON.stringify({ uid: S.me.id, t: Date.now(), F: { customer_id: F.customer_id, site_id: F.site_id, equipment_id: F.equipment_id, kind: F.kind, body: F.body } })); } catch (_) {} },
  clear() { try { localStorage.removeItem("mrs-wl-draft"); } catch (_) {} },
};
// 임시 저장함: 인터넷이 안 될 때 적은 기록(사진 포함)을 이 기기 브라우저에 두었다가 연결되면 올림
const WLQ = {
  db: null, busy: false,
  open() {
    if (this.db) return this.db;
    this.db = new Promise((ok, no) => {
      if (!("indexedDB" in window)) return no(new Error("이 브라우저는 임시 저장을 지원하지 않습니다."));
      const r = indexedDB.open("mrs-wlq", 1);
      r.onupgradeneeded = () => r.result.createObjectStore("q", { keyPath: "key" });
      r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error || new Error("임시 저장함을 열 수 없습니다."));
    });
    return this.db;
  },
  async tx(mode, fn) {
    const db = await this.open();
    return new Promise((ok, no) => { const t = db.transaction("q", mode); const r = fn(t.objectStore("q")); t.oncomplete = () => ok(r && r.result); t.onerror = () => no(t.error); t.onabort = () => no(t.error || new Error("저장 공간이 부족할 수 있습니다.")); });
  },
  put(it) { return this.tx("readwrite", (s) => s.put(it)); },
  del(key) { return this.tx("readwrite", (s) => s.delete(key)); },
  list() { return this.tx("readonly", (s) => s.getAll()).then((x) => (x || []).filter((it) => !it.uid || it.uid === S.me.id).sort((a, b) => (a.saved_at < b.saved_at ? -1 : 1))); },
  async count() { try { return (await this.list()).length; } catch (_) { return 0; } },
  // 오프라인에서 [기록 추가]를 열 때 쓸 고객·사이트·장비 목록 (온라인일 때 받아 둠)
  cat() { try { return JSON.parse(localStorage.getItem("mrs-wl-cat") || "null"); } catch (_) { return null; } },
  async prep() { if (S.wlPrepped || S.offline || !can("worklog.write")) return; S.wlPrepped = true; try { localStorage.setItem("mrs-wl-cat", JSON.stringify(await api("worklog/offcat"))); } catch (_) {} },
  // 올리기: 하나씩 올리고 올린 것은 지움. 인터넷이 끊기면 멈추고, 서버가 거절한 것은 이유를 적어 남겨 둠
  async flush() {
    if (this.busy || S.offline) return null; this.busy = true; let ok = 0, bad = 0;
    try {
      for (const it of await this.list()) {
        try {
          const r = await api("worklog", { method: "POST", body: { ...it.data, client_key: it.key } });
          if (it.photos && it.photos.length && !(r.duplicate && r.files.length)) await wlUpload(r.id, it.photos);
          await this.del(it.key); ok++;
        } catch (e) { if (e instanceof TypeError || !S.me) break; bad++; it.err = e.message; await this.put(it); }
      }
    } finally { this.busy = false; }
    return { ok, bad, left: await this.count() };
  },
  // 로그인했거나 인터넷이 다시 됐을 때: 남은 것이 있으면 알아서 올림
  async auto() {
    if (S.offline || !S.me || !can("worklog.write") || !(await this.count())) return;
    const r = await this.flush().catch(() => null); if (!r) return;
    if (r.ok) toast(`임시 저장한 기록 ${r.ok}건을 올렸습니다.${r.bad ? ` ${r.bad}건은 올리지 못했습니다. [기록 추가]에서 이유를 확인하세요.` : ""}`, r.bad ? "err" : "ok");
    else if (r.bad) toast(`임시 저장한 기록 ${r.bad}건을 올리지 못했습니다. [기록 추가]에서 이유를 확인하세요.`, "err");
    if (r.ok || r.bad) { const h = location.hash.replace(/^#\/?/, "").split("/")[0] || "dashboard"; if (["dashboard", "worklog", "wlnew"].includes(h) && !$(".modal-bg")) route(); }
  },
};
addEventListener("online", () => setTimeout(() => WLQ.auto(), 2500));
// 화면 위에 '올리지 않은 기록' 묶음을 붙임 (없으면 아무것도 안 그림)
async function wlqMount(v) {
  let items = []; try { items = await WLQ.list(); } catch (_) {}
  const old = $(".wlq", v); if (old) old.remove();
  if (!items.length || !v.isConnected) return;
  const el = document.createElement("div"); el.className = "card wlq";
  el.innerHTML = `<div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">이 기기에 임시 저장한 기록 <span class="amber">${items.length}건</span></h3><span class="small muted">아직 서버에 올리지 않았습니다.${S.offline ? " 인터넷이 되면 올립니다." : ""}</span>
      <span class="right"></span>${S.offline ? "" : '<button class="btn sm primary" data-wlq-up>지금 올리기</button>'}</div>
    <ul class="eq-hist-ev" style="margin-top:8px">${items.map((it) => `<li><span class="muted nowrap">${esc((it.data.work_at || "").replace("T", " "))}</span> ${wlChip(it.data.kind)} <b>${esc((it.label || {}).customer || "")}</b>${(it.label || {}).equipment ? " · " + esc(it.label.equipment) : ""} ${esc((it.data.body || "").slice(0, 80))}${it.photos && it.photos.length ? ` <span class="small muted">· 사진 ${it.photos.length}장</span>` : ""}
      ${it.err ? `<div class="small" style="color:var(--red-t)">올리지 못함: ${esc(it.err)}</div>` : ""} <button class="btn sm danger" data-wlq-del="${esc(it.key)}">지우기</button></li>`).join("")}</ul>`;
  v.prepend(el);
  const up = $("[data-wlq-up]", el);
  if (up) up.onclick = (e) => busy(e.target, async () => {
    const r = await WLQ.flush(); if (!r) throw new Error("지금은 올릴 수 없습니다. 잠시 뒤에 다시 눌러 주세요.");
    toast(r.ok ? `${r.ok}건을 올렸습니다.${r.bad ? ` ${r.bad}건은 올리지 못했습니다.` : ""}` : r.bad ? `${r.bad}건을 올리지 못했습니다. 이유를 확인해 주세요.` : "인터넷 연결을 확인해 주세요.", r.ok && !r.bad ? "ok" : "err");
    route();
  });
  $$("[data-wlq-del]", el).forEach((b) => b.onclick = async () => {
    const it = items.find((x) => x.key === b.dataset.wlqDel);
    if (!await confirmBox(`임시 저장한 이 기록을 지울까요? 서버에 올리지 않은 채로 없어집니다.\n\n${(it.data.body || "").slice(0, 120)}`, "지우기")) return;
    await WLQ.del(it.key); wlqMount(v);
  });
}

// 기록 추가 · 수정: 고객(최근 간 곳) → 사이트 → 장비 → 분류 → 내용. 일시와 작성자는 자동
async function pageWlNew(v, id) {
  // 인터넷이 안 되면: 받아 둔 고객·장비 목록으로 열고, 적은 기록은 이 기기에 임시 저장
  let O = null, OFFL = !!S.offline, CAT = null;
  if (!OFFL) { try { O = await api("worklog/options"); } catch (e) { if (!(e instanceof TypeError)) throw e; OFFL = true; } }
  if (OFFL) {
    CAT = WLQ.cat();
    if (id) { v.innerHTML = '<div class="missing">인터넷이 안 되는 동안에는 이미 올린 기록을 고칠 수 없습니다. 새 기록은 적을 수 있습니다.</div>'; return; }
    if (!CAT) { v.innerHTML = '<div class="missing">이 기기에 받아 둔 고객·장비 목록이 없습니다. 인터넷이 되는 곳에서 한 번 로그인하면 자동으로 받아 두고, 그 뒤로는 인터넷 없이도 기록을 적을 수 있습니다.</div>'; return; }
    O = { can_write: can("worklog.write"), customers: CAT.customers, recent: [] };
  }
  if (!O.can_write) { v.innerHTML = '<div class="missing">작업 일지를 쓸 권한이 없습니다. 조회와 통계는 볼 수 있습니다.</div>'; return; }
  const cur = id ? await api("worklog/" + id) : null;
  const pre = S.wlPre || {}; S.wlPre = null;
  const F = { customer_id: cur ? cur.customer_id : pre.customer_id || "", site_id: cur ? cur.site_id || "" : pre.site_id || "", equipment_id: cur ? cur.equipment_id || "" : pre.equipment_id || "",
    kind: cur ? cur.kind : pre.incident_id ? "fault" : "", body: cur ? cur.body : "", work_at: cur ? cur.work_at.replace(" ", "T") : wlLocal(),
    incident_id: cur ? cur.incident_id || "" : pre.incident_id || "", case_id: cur ? cur.case_id || "" : "" };
  const fixed = !cur && pre.incident_id ? pre : null; // 장애 건 화면의 [덧붙이기]에서 온 경우: 그 건에 붙임
  const useDraft = !cur && !fixed && !pre.customer_id; let restored = false; // 쓰던 글 되살리기 (다른 화면에서 고객·장비를 정해 온 경우는 빼고)
  if (useDraft) { const d = wlDraft.get(); if (d && O.customers.some((c) => c.id === +d.F.customer_id || !d.F.customer_id)) { Object.assign(F, d.F); restored = true; } }
  let PH = []; // 이번에 붙일 사진 [{ file, url }]
  const CP = { open: false, q: "", tab: "" }; // 고객 고르기: 찾는 말, 정·부·전체 탭
  let P = { sites: [], equipment: [], incidents: [] };
  const loadP = async () => {
    if (OFFL) { const c = CAT.customers.find((x) => x.id === +F.customer_id); P = c ? { sites: c.sites, equipment: c.equipment, incidents: [] } : { sites: [], equipment: [], incidents: [] }; return; }
    try { P = F.customer_id ? await api("worklog/options/" + F.customer_id) : { sites: [], equipment: [], incidents: [] }; }
    catch (e) { if (!(e instanceof TypeError)) throw e; const c = ((WLQ.cat() || {}).customers || []).find((x) => x.id === +F.customer_id); P = c ? { sites: c.sites, equipment: c.equipment, incidents: [] } : { sites: [], equipment: [], incidents: [] }; }
  };
  await loadP();
  if (cur) $("#page-title").textContent = "기록 수정";
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition; let rec = null;
  const keep = () => { const b = $("#wl-body", v), t = $("#wl-at", v); if (b) F.body = b.value; if (t) F.work_at = t.value; if (useDraft) wlDraft.set(F); };
  const draw = () => {
    const eqs = P.equipment.filter((e) => !F.site_id || !e.site_id || e.site_id === +F.site_id);
    const cust = O.customers.find((c) => c.id === +F.customer_id) || {}, cname = cust.name || "";
    const nMain = O.customers.filter((c) => c.main).length; if (!CP.tab) CP.tab = nMain ? "main" : "all";
    const incs = P.incidents || [];
    const curFiles = cur ? cur.files || [] : []; if (cur) WLF.set(cur.id, curFiles);
    v.innerHTML = `<div class="card wl-form">
      ${OFFL ? `<div class="hint-box">인터넷이 안 됩니다. 적은 기록은 이 기기에 임시 저장하고, 연결되면 올립니다. 고객·장비 목록은 ${esc((CAT.at || "").slice(0, 16))}에 받아 둔 것입니다.</div>` : ""}
      ${restored ? `<div class="hint-box">쓰던 글을 불러왔습니다. <button type="button" class="btn sm" id="wl-drx">지우고 새로 쓰기</button></div>` : ""}
      ${fixed ? `<div class="hint-box">장애 건 <b>${esc(fixed.incident_title || "#" + fixed.incident_id)}</b>에 덧붙입니다.</div>` : ""}
      <div class="wl-f"><label class="f" for="wl-cq">고객 · 사이트 <span class="req">*</span></label>
        ${F.customer_id && !CP.open ? `<div class="wl-csel"><b>${esc(cname)}</b>${(P.sites.find((x) => x.id === +F.site_id) || {}).name ? ` <span class="muted">· ${esc(P.sites.find((x) => x.id === +F.site_id).name)}</span>` : ""}${cust.ended ? ' <span class="chip gray">계약 종료</span>' : ""}<button type="button" class="btn sm" id="wl-cchg">고객 바꾸기</button></div>`
        : `<input type="search" id="wl-cq" placeholder="고객이나 사이트 이름으로 찾기" autocomplete="off" value="${esc(CP.q)}">
          <div id="wl-cres"></div>
          ${O.recent.length ? `<div class="small muted" style="margin:8px 0 4px">최근 적은 곳</div><div class="wl-picks">${O.recent.map((r, i) => `<button type="button" class="wl-pick" data-rec="${i}">${esc(r.customer_name)}${r.site_name ? " · " + esc(r.site_name) : ""}</button>`).join("")}</div>` : ""}
          <div class="small muted" style="margin:8px 0 4px">또는 눌러서 고르기</div>
          <div class="tabs wl-ctabs" style="margin:0 0 6px;border:0">${[["main", `정 담당 ${nMain}`], ["sub", `부 담당 ${O.customers.length - nMain}`], ["all", `전체 ${O.customers.length}`]].map(([k, l]) => `<button type="button" data-ct="${k}" class="${CP.tab === k ? "on" : ""}">${l}</button>`).join("")}</div>
          <div class="wl-clist" id="wl-clist"></div>
          ${F.customer_id ? '<button type="button" class="btn sm" id="wl-ckeep" style="margin-top:6px">그대로 두기</button>' : ""}`}</div>
      ${F.customer_id && P.sites.length > 1 ? `<div class="wl-f"><span class="f">사이트</span><div class="wl-picks"><button type="button" class="wl-pick ${!F.site_id ? "on" : ""}" data-site="">정하지 않음</button>${P.sites.map((s) => `<button type="button" class="wl-pick ${s.id === +F.site_id ? "on" : ""}" data-site="${s.id}">${esc(s.name)}</button>`).join("")}</div></div>` : ""}
      ${F.customer_id ? `<div class="wl-f"><span class="f">장비 <span class="small muted" style="font-weight:400">고르지 않아도 됩니다${eqs.length >= 4 ? ` · ${eqs.length}대` : ""}</span></span>
        ${eqs.length >= 4 ? `<div class="wl-eqlist" role="listbox" aria-label="장비"><button type="button" role="option" aria-selected="${!F.equipment_id}" class="${!F.equipment_id ? "on" : ""}" data-eq="">장비 없음</button>${eqs.map((e) => `<button type="button" role="option" aria-selected="${e.id === +F.equipment_id}" class="${e.id === +F.equipment_id ? "on" : ""}" data-eq="${e.id}"><b>${esc(e.name)}</b>${e.model ? ` <span class="small">${esc(e.model)}</span>` : ""}${e.maint_off ? ' <span class="small">(유지보수 중단)</span>' : ""}</button>`).join("")}</div>`
        : `<div class="wl-picks"><button type="button" class="wl-pick ${!F.equipment_id ? "on" : ""}" data-eq="">장비 없음</button>${eqs.map((e) => `<button type="button" class="wl-pick ${e.id === +F.equipment_id ? "on" : ""}" data-eq="${e.id}">${esc(e.name)}${e.maint_off ? ' <span class="small">(유지보수 중단)</span>' : ""}</button>`).join("")}</div>`}
        ${!P.equipment.length ? `<div class="small muted" style="margin-top:4px">${esc(cname)}에 등록된 장비가 없습니다. 장비 없이 적을 수 있습니다.</div>` : ""}</div>` : ""}
      <div class="wl-f"><span class="f">분류 <span class="req">*</span></span><div class="wl-kinds">${Object.entries(WL_KIND).map(([k, l]) => `<button type="button" class="wl-pick ${F.kind === k ? "on" : ""}" data-kind="${k}">${l}</button>`).join("")}</div></div>
      ${!fixed && F.kind === "fault" && F.customer_id && !(cur && cur.incident_id) ? `<div class="wl-f"><span class="f">장애 건</span><div class="wl-picks"><button type="button" class="wl-pick ${!F.incident_id ? "on" : ""}" data-inc="">새 장애 건으로 시작</button>${incs.map((i) => `<button type="button" class="wl-pick ${i.id === +F.incident_id ? "on" : ""}" data-inc="${i.id}">${esc(i.title)}${i.equipment_name ? " · " + esc(i.equipment_name) : ""} <span class="small">(${esc(i.span)}째)</span></button>`).join("")}</div>
        <div class="small muted">${F.incident_id ? "고른 장애 건에 덧붙입니다." : OFFL ? "인터넷이 안 되는 동안에는 진행 중인 장애 건에 덧붙일 수 없습니다. 올리면 새 장애 건으로 시작합니다." : "저장하면 장애 건이 진행 중으로 남아 대시보드에 보입니다. 조치와 벤더 케이스를 이어서 붙이고 끝나면 완료 처리합니다."}</div></div>` : ""}
      <div class="wl-f"><label class="f" for="wl-body">내용 <span class="req">*</span></label>
        <textarea id="wl-body" rows="7" placeholder="한 줄이면 됩니다. 예: 디스크 0a.00.5 장애 알림, 스페어로 재구성 중">${esc(F.body)}</textarea>
        ${SR ? `<button type="button" class="btn sm" id="wl-mic" style="margin-top:6px">${I.info} 말로 입력</button> <span class="small muted" id="wl-mic-s"></span>` : ""}</div>
      <div class="wl-f"><span class="f">사진 <span class="small muted" style="font-weight:400">붙이지 않아도 됩니다 · 기록 하나에 10장까지 · 큰 사진은 줄여서 올립니다</span></span>
        ${curFiles.length || PH.length ? `<div class="wl-phs" style="margin-bottom:6px">${curFiles.map((f, i) => `<button type="button" class="wl-ph" data-ph="${cur.id}:${i}" aria-label="사진 ${i + 1} 크게 보기"><img src="${wlPhotoUrl(f)}" alt="" loading="lazy"></button>`).join("")}${PH.map((ph, i) => `<span class="wl-ph new"><img src="${ph.url}" alt="새로 붙일 사진 ${i + 1}"><button type="button" data-phx="${i}" aria-label="이 사진 빼기">×</button></span>`).join("")}</div>` : ""}
        <label class="btn sm wl-phbtn"><input type="file" id="wl-ph" accept="image/*" multiple hidden>${I.plus} 사진 붙이기</label></div>
      <div class="wl-f"><label class="f" for="wl-at">일시</label><input type="datetime-local" id="wl-at" value="${esc(F.work_at)}" max="${wlLocal(new Date(Date.now() + 600000))}">
        <div class="small muted" style="margin-top:4px">지금 시각이 들어가 있습니다. 지난 일을 적을 때만 바꾸세요. 작성자는 ${esc(S.me.full_name || S.me.username)}(으)로 남습니다.</div></div>
      <div class="wl-bar">${OFFL ? "" : `<a class="btn" href="${F.incident_id && (fixed || cur) ? "#/incident/" + F.incident_id : "#/worklog"}">취소</a>`}${cur ? "" : '<button class="btn" id="wl-more">저장하고 하나 더</button>'}<button class="btn primary" id="wl-save">${cur ? "고친 내용 저장" : "저장"}</button></div>
    </div>`;
    const pickC = async (cid, sid) => { keep(); if (+cid !== +F.customer_id) { F.equipment_id = ""; if (!fixed) F.incident_id = ""; } F.customer_id = +cid || ""; F.site_id = +sid || ""; CP.open = false; CP.q = ""; await loadP(); if (!F.site_id && P.sites.length === 1) F.site_id = P.sites[0].id; draw(); };
    $$("[data-rec]", v).forEach((b) => b.onclick = () => { const r = O.recent[+b.dataset.rec]; pickC(r.customer_id, r.site_id || ""); });
    if ($("#wl-cchg", v)) $("#wl-cchg", v).onclick = () => { keep(); CP.open = true; draw(); $("#wl-cq", v).focus(); };
    if ($("#wl-ckeep", v)) $("#wl-ckeep", v).onclick = () => { keep(); CP.open = false; draw(); };
    const cq = $("#wl-cq", v);
    if (cq) {
      const crow = (c, st) => `<button type="button" data-pc="${c.id}:${st ? st.id : ""}"><b>${esc(c.name)}</b>${st ? ` <span class="muted">· ${esc(st.name)}</span>` : ""}${c.main ? ' <span class="chip gray">정</span>' : ""}${c.ended ? ' <span class="small muted">(계약 종료)</span>' : ""}</button>`;
      const bind = (box) => $$("[data-pc]", box).forEach((b) => b.onclick = () => { const [c, st] = b.dataset.pc.split(":"); pickC(c, st); });
      // 찾기: 고객 이름이나 사이트 이름에 찾는 말이 들어 있는 것. 사이트 이름이 맞으면 그 사이트까지 고름
      const search = () => {
        const q = cq.value.trim().toLowerCase(), box = $("#wl-cres", v); CP.q = cq.value;
        if (!q) { box.innerHTML = ""; return; }
        const hit = []; O.customers.forEach((c) => { if (c.name.toLowerCase().includes(q)) hit.push([c, null]); (c.sites || []).forEach((st) => { if (st.name.toLowerCase().includes(q)) hit.push([c, st]); }); });
        box.innerHTML = hit.length ? `<div class="wl-clist found">${hit.slice(0, 30).map(([c, st]) => crow(c, st)).join("")}</div>${hit.length > 30 ? `<div class="small muted">${hit.length}곳 가운데 30곳만 보입니다. 이름을 더 적어 주세요.</div>` : ""}` : '<div class="small muted" style="margin-top:4px">맞는 고객이 없습니다.</div>';
        bind(box);
      };
      cq.oninput = search; cq.onkeydown = (e) => { if (e.key === "Enter" && !e.isComposing) { e.preventDefault(); const f = $("#wl-cres [data-pc]", v); if (f) f.click(); } };
      const list = () => { const box = $("#wl-clist", v), cs = O.customers.filter((c) => CP.tab === "all" || (CP.tab === "main") === !!c.main); box.innerHTML = cs.length ? cs.map((c) => crow(c, null)).join("") : `<div class="small muted" style="padding:8px">${CP.tab === "main" ? "정 담당인 고객이 없습니다. [부 담당]이나 [전체]에서 고르세요." : "고객이 없습니다."}</div>`; bind(box); };
      $$("[data-ct]", v).forEach((b) => b.onclick = () => { CP.tab = b.dataset.ct; $$("[data-ct]", v).forEach((x) => x.classList.toggle("on", x === b)); list(); });
      list(); if (CP.q) search();
    }
    $$("[data-site]", v).forEach((b) => b.onclick = () => { keep(); F.site_id = +b.dataset.site || ""; const e = P.equipment.find((x) => x.id === +F.equipment_id); if (e && F.site_id && e.site_id && e.site_id !== F.site_id) F.equipment_id = ""; draw(); });
    $$("[data-eq]", v).forEach((b) => b.onclick = () => { keep(); F.equipment_id = +b.dataset.eq || ""; const e = P.equipment.find((x) => x.id === F.equipment_id); if (e && e.site_id) F.site_id = e.site_id; draw(); });
    $$("[data-kind]", v).forEach((b) => b.onclick = () => { keep(); F.kind = b.dataset.kind; draw(); $("#wl-body", v).focus(); });
    $$("[data-inc]", v).forEach((b) => b.onclick = () => { keep(); F.incident_id = +b.dataset.inc || ""; draw(); });
    $("#wl-body", v).oninput = keep;
    if ($("#wl-drx", v)) $("#wl-drx", v).onclick = () => { wlDraft.clear(); restored = false; Object.assign(F, { customer_id: "", site_id: "", equipment_id: "", kind: "", body: "" }); P = { sites: [], equipment: [], incidents: [] }; draw(); };
    $("#wl-ph", v).onchange = async (e) => {
      keep(); const room = 10 - curFiles.length - PH.length, fl = [...e.target.files];
      if (fl.length > room) toast(`사진은 기록 하나에 10장까지입니다. ${Math.max(0, room)}장만 붙입니다.`, "err");
      for (const f of fl.slice(0, Math.max(0, room))) { const x = await wlShrink(f); PH.push({ file: x, url: URL.createObjectURL(x) }); }
      draw();
    };
    $$("[data-phx]", v).forEach((b) => b.onclick = () => { keep(); const [x] = PH.splice(+b.dataset.phx, 1); if (x) URL.revokeObjectURL(x.url); draw(); });
    const save = (more) => (e) => busy(e.target, async () => {
      keep();
      if (!F.customer_id) throw new Error("고객을 골라 주세요."); if (!F.kind) throw new Error("분류를 골라 주세요."); if (!F.body.trim()) throw new Error("내용을 적어 주세요.");
      const body = { customer_id: F.customer_id, site_id: F.site_id || null, equipment_id: F.equipment_id || null, kind: F.kind, body: F.body, work_at: F.work_at, incident_id: F.incident_id || null, case_id: F.case_id || null };
      if (!cur) body.client_key = F.key || (F.key = wlKey()); // 올리다 끊겨 다시 눌러도 한 번만 들어가게 하는 표
      let r = null;
      if (!OFFL) { try { r = await api(cur ? "worklog/" + cur.id : "worklog", { method: cur ? "PUT" : "POST", body }); } catch (err) { if (!(err instanceof TypeError) || cur) throw err; } }
      if (!r) { // 인터넷이 안 됨: 이 기기에 임시 저장
        const eq = P.equipment.find((x) => x.id === +F.equipment_id), st = P.sites.find((x) => x.id === +F.site_id);
        await WLQ.put({ key: body.client_key, uid: S.me.id, data: body, label: { customer: cname, site: st ? st.name : "", equipment: eq ? eq.name : "" }, photos: PH.map((x) => x.file), saved_at: new Date().toISOString() });
        PH.forEach((x) => URL.revokeObjectURL(x.url)); PH = []; wlDraft.clear(); restored = false; F.key = null; F.body = ""; if (!fixed) { F.kind = ""; F.incident_id = ""; } F.work_at = wlLocal();
        toast("인터넷이 안 되어 이 기기에 임시 저장했습니다. 연결되면 올립니다.", "ok"); draw(); scrollTo(0, 0); return;
      }
      if (PH.length) {
        try { await wlUpload(r.id, PH.map((x) => x.file)); }
        catch (err) { toast("기록은 저장했지만 사진을 올리지 못했습니다: " + err.message + " [기록 조회]의 [사진]으로 다시 붙일 수 있습니다.", "err"); }
        PH.forEach((x) => URL.revokeObjectURL(x.url)); PH = [];
      }
      wlDraft.clear(); restored = false; F.key = null;
      const newInc = !cur && !F.incident_id && r.incident_id;
      toast(cur ? "고친 내용을 저장했습니다." : newInc ? "기록했습니다. 장애 건이 진행 중으로 남았습니다." : "기록했습니다.", "ok");
      if (more) { F.body = ""; if (!fixed) { F.kind = ""; F.incident_id = ""; } F.work_at = wlLocal(); await loadP(); draw(); scrollTo(0, 0); } else location.hash = r.incident_id ? "#/incident/" + r.incident_id : "#/worklog";
    });
    $("#wl-save", v).onclick = save(false); if ($("#wl-more", v)) $("#wl-more", v).onclick = save(true);
    if (!cur) wlqMount(v);
    const mic = $("#wl-mic", v);
    if (mic) mic.onclick = () => {
      if (rec) { rec.stop(); return; }
      rec = new SR(); rec.lang = "ko-KR"; rec.interimResults = false; rec.continuous = true;
      const st = $("#wl-mic-s", v); st.textContent = "듣는 중입니다. 다시 누르면 멈춥니다.";
      rec.onresult = (ev) => { const ta = $("#wl-body", v); for (let i = ev.resultIndex; i < ev.results.length; i++) if (ev.results[i].isFinal) ta.value = (ta.value ? ta.value.replace(/\s*$/, " ") : "") + ev.results[i][0].transcript.trim(); };
      rec.onerror = (ev) => { st.textContent = ev.error === "not-allowed" ? "마이크 사용이 막혀 있습니다. 자판의 마이크로 받아쓰기를 쓸 수 있습니다." : "말을 알아듣지 못했습니다."; };
      rec.onend = () => { rec = null; if (st.textContent.startsWith("듣는")) st.textContent = ""; };
      try { rec.start(); } catch (_) { rec = null; }
    };
  };
  draw();
}

// 기록 조회: 기간·고객·분류·작성자·찾는 말로 거르고, 고치고 지우고, 엑셀로 내려받기
async function pageWorklog(v) {
  const O = await api("worklog/options");
  const F = S.wlF = Object.assign({ from: "", to: "", customer_id: "", equipment_id: "", equipment_name: "", kind: "", user_id: "", q: "", page: 1 }, S.wlF || {});
  const qs = (page) => wlQs({ from: F.from, to: F.to, customer_id: F.customer_id, equipment_id: F.equipment_id, kind: F.kind, user_id: F.user_id, q: F.q, page });
  const load = async () => {
    const D = await api("worklog?" + qs(F.page));
    const any = F.from || F.to || F.customer_id || F.equipment_id || F.kind || F.user_id || F.q;
    v.innerHTML = `<div class="card wl-filter">
      <div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
        <div><label class="f" for="wf-from">기간</label><div class="row" style="gap:4px;flex-wrap:nowrap"><input type="date" id="wf-from" value="${esc(F.from)}" aria-label="시작일"><span class="muted">~</span><input type="date" id="wf-to" value="${esc(F.to)}" aria-label="끝일"></div></div>
        <div><label class="f" for="wf-c">고객</label><select id="wf-c"><option value="">전체</option>${O.customers.map((c) => `<option value="${c.id}" ${c.id === +F.customer_id ? "selected" : ""}>${esc(c.name)}${c.ended ? " (계약 종료)" : ""}</option>`).join("")}</select></div>
        <div><label class="f" for="wf-k">분류</label><select id="wf-k"><option value="">전체</option>${Object.entries(WL_KIND).map(([k, l]) => `<option value="${k}" ${F.kind === k ? "selected" : ""}>${l}</option>`).join("")}</select></div>
        <div><label class="f" for="wf-u">작성자</label><select id="wf-u"><option value="">전체</option>${O.users.map((u) => `<option value="${u.id}" ${u.id === +F.user_id ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select></div>
        <div class="grow" style="min-width:160px"><label class="f" for="wf-q">찾는 말</label><input type="search" id="wf-q" value="${esc(F.q)}" placeholder="내용, 고객, 장비 이름"></div>
        <button class="btn primary" id="wf-go">${I.search} 찾기</button>${any ? '<button class="btn" id="wf-clr">조건 지우기</button>' : ""}
      </div>
      ${F.equipment_id ? `<div class="hint-box" style="margin-top:8px">장비 <b>${esc(F.equipment_name || "#" + F.equipment_id)}</b>의 기록만 보고 있습니다. <button class="btn sm" id="wf-eqx">장비 조건 풀기</button></div>` : ""}
    </div>
    <div class="card">
      <div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">기록 <span class="muted" style="font-weight:400">${D.total.toLocaleString()}건</span></h3>
        <span class="wl-cnt">${Object.entries(WL_KIND).map(([k, l]) => `<button type="button" class="wl-cntb ${F.kind === k ? "on" : ""}" data-fk="${k}">${wlChip(k)} <b>${D.by_kind[k] || 0}</b></button>`).join("")}</span>
        <span class="right"></span>${D.total ? `<a class="btn sm" href="${apiUrl("worklog/export?" + qs(""))}" download>${I.down} 엑셀</a>` : ""}${O.can_write ? `<a class="btn sm primary" href="#/wlnew">${I.plus} 기록</a>` : ""}</div>
      ${D.rows.length ? `<table class="t mlist wl-t" style="margin-top:10px"><thead><tr><th>일시</th><th>분류</th><th>고객 · 사이트</th><th>장비</th><th>내용</th><th>작성자</th>${O.can_write ? "<th></th>" : ""}</tr></thead><tbody>
        ${D.rows.map((r) => `<tr><td data-l="일시" class="nowrap">${dt(r.work_at)}</td><td data-l="분류">${wlChip(r.kind)}</td><td data-l="고객">${wlPlace(r)}</td><td data-l="장비" class="${r.equipment_name ? "" : "wl-none"}">${r.equipment_name ? esc(r.equipment_name) : '<span class="muted">-</span>'}</td>
          <td data-l="내용" class="wl-body">${esc(r.body)}${r.edited ? ` <span class="small muted">(고침 ${dt(r.updated_at)})</span>` : ""}${r.incident_id ? ` <a class="small nowrap" href="#/incident/${r.incident_id}">장애 건 보기</a>` : ""}${wlThumbs(r)}</td><td data-l="작성자" class="nowrap">${esc(r.created_name)}</td><td class="wl-brk" aria-hidden="true"></td>
          ${O.can_write ? `<td class="nowrap wl-act"><a class="btn sm" href="#/wlnew/${r.id}">수정</a> <button class="btn sm" data-phadd="${r.id}">사진</button> <button class="btn sm danger" data-del="${r.id}">삭제</button></td>` : ""}</tr>`).join("")}</tbody></table>
        ${D.pages > 1 ? `<div class="row" style="justify-content:center;gap:8px;margin-top:12px"><button class="btn sm" id="wf-prev" ${D.page <= 1 ? "disabled" : ""}>이전</button><span class="small muted">${D.page} / ${D.pages}</span><button class="btn sm" id="wf-next" ${D.page >= D.pages ? "disabled" : ""}>다음</button></div>` : ""}`
        : `<div class="empty"><div class="big">${I.folder}</div>${any ? "조건에 맞는 기록이 없습니다." : "아직 기록이 없습니다."}${O.can_write && !any ? `<div style="margin-top:10px"><a class="btn sm primary" href="#/wlnew">${I.plus} 첫 기록 남기기</a></div>` : ""}</div>`}
    </div>`;
    const read = () => { F.from = $("#wf-from", v).value; F.to = $("#wf-to", v).value; F.customer_id = +$("#wf-c", v).value || ""; F.kind = $("#wf-k", v).value; F.user_id = +$("#wf-u", v).value || ""; F.q = $("#wf-q", v).value.trim(); F.page = 1; };
    const go = async () => { read(); try { await load(); } catch (e) { toast(e.message, "err"); } };
    $("#wf-go", v).onclick = go; ["#wf-c", "#wf-k", "#wf-u", "#wf-from", "#wf-to"].forEach((s) => $(s, v).onchange = go);
    $("#wf-q", v).onkeydown = (e) => { if (e.key === "Enter" && !e.isComposing) { e.preventDefault(); go(); } };
    if ($("#wf-clr", v)) $("#wf-clr", v).onclick = () => { S.wlF = null; pageWorklog(v); };
    if ($("#wf-eqx", v)) $("#wf-eqx", v).onclick = () => { F.equipment_id = ""; F.equipment_name = ""; go(); };
    $$("[data-fk]", v).forEach((b) => b.onclick = () => { read(); F.kind = F.kind === b.dataset.fk ? "" : b.dataset.fk; load(); });
    if ($("#wf-prev", v)) $("#wf-prev", v).onclick = () => { F.page--; load(); }; if ($("#wf-next", v)) $("#wf-next", v).onclick = () => { F.page++; load(); };
    $$("[data-del]", v).forEach((b) => b.onclick = async () => {
      const r = D.rows.find((x) => x.id === +b.dataset.del);
      if (!await confirmBox(`이 기록을 지울까요?\n\n${r.work_at} · ${WL_KIND[r.kind]} · ${r.customer_name}\n${r.body.slice(0, 120)}\n\n지운 내용은 감사 기록에 남습니다.`, "지우기")) return;
      try { await api("worklog/" + r.id, { method: "DELETE" }); toast("지웠습니다.", "ok"); await load(); } catch (e) { toast(e.message, "err"); }
    });
  };
  await load();
}

// 통계: 기간 안의 분류별 건수, 달별 추이, 고객별·장비별·작성자별
async function pageWlStats(v) {
  const O = await api("worklog/options");
  const now = new Date(), y = now.getFullYear(), ymd = (d) => wlLocal(d).slice(0, 10);
  const PRE = { year: ["올해", `${y}-01-01`, ymd(now)], m12: ["최근 12개월", ymd(new Date(y, now.getMonth() - 11, 1)), ymd(now)], last: ["작년", `${y - 1}-01-01`, `${y - 1}-12-31`], month: ["이번 달", ymd(new Date(y, now.getMonth(), 1)), ymd(now)] };
  const F = S.wlSF = Object.assign({ pre: "year", from: PRE.year[1], to: PRE.year[2], customer_id: "" }, S.wlSF || {});
  const toList = (extra) => { S.wlF = Object.assign({ from: F.from, to: F.to, customer_id: F.customer_id }, extra); location.hash = "#/worklog"; };
  const load = async () => {
    const D = await api("worklog/stats?" + wlQs({ from: F.from, to: F.to, customer_id: F.customer_id }));
    const K = Object.keys(WL_KIND), mx = Math.max(1, ...D.months.map((m) => m.total));
    const kcells = (r) => K.map((k) => `<td data-l="${WL_KIND[k]}" class="num">${r[k] || '<span class="muted">0</span>'}</td>`).join("");
    const khead = K.map((k) => `<th class="num">${WL_KIND[k]}</th>`).join("");
    v.innerHTML = `<div class="card wl-filter"><div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
        <div><span class="f">기간</span><div class="tabs" style="margin:0;border:0" id="ws-pre">${Object.entries(PRE).map(([k, p]) => `<button data-pre="${k}" class="${F.pre === k ? "on" : ""}">${p[0]}</button>`).join("")}</div></div>
        <div class="row" style="gap:4px;flex-wrap:nowrap"><input type="date" id="ws-from" value="${esc(F.from)}" aria-label="시작일"><span class="muted">~</span><input type="date" id="ws-to" value="${esc(F.to)}" aria-label="끝일"></div>
        <div><label class="f" for="ws-c">고객</label><select id="ws-c"><option value="">전체</option>${O.customers.map((c) => `<option value="${c.id}" ${c.id === +F.customer_id ? "selected" : ""}>${esc(c.name)}${c.ended ? " (계약 종료)" : ""}</option>`).join("")}</select></div>
        <span class="right"></span><a class="btn sm" href="${apiUrl("worklog/export?" + wlQs({ from: F.from, to: F.to, customer_id: F.customer_id }))}" download>${I.down} 기록 엑셀</a><a class="btn sm primary" href="${apiUrl("worklog/report?" + wlQs({ from: F.from, to: F.to, customer_id: F.customer_id }))}" download>${I.down} 기간 보고 엑셀</a></div>
      <div class="small muted" style="margin-top:6px">${esc(D.from)} ~ ${esc(D.to)} · 내부용입니다. 기록된 것만 셉니다. 숫자를 누르면 그 기록을 조회합니다.</div></div>
    <div class="wl-kpis">
      <button type="button" class="card kpi click" data-kk=""><div class="l">전체 기록</div><div class="v">${D.total.toLocaleString()}</div></button>
      ${K.map((k) => `<button type="button" class="card kpi click" data-kk="${k}"><div class="l">${wlChip(k)}</div><div class="v">${(D.by_kind[k] || 0).toLocaleString()}</div></button>`).join("")}</div>
    <div class="card wl-inc"><h3>장애 건 · 벤더 케이스 <span class="small muted" style="font-weight:400">이 기간에 접수한 건</span></h3>
      <dl><div><dt>접수한 장애 건</dt><dd>${D.incidents.opened}</dd></div><div><dt>완료</dt><dd>${D.incidents.done}</dd></div><div><dt>진행 중</dt><dd class="${D.incidents.open ? "red" : ""}">${D.incidents.open}</dd></div>
      <div><dt>완료 건 평균 걸린 시간</dt><dd>${esc(D.incidents.avg_span) || '<span class="muted">완료한 건 없음</span>'}</dd></div><div><dt>연 벤더 케이스</dt><dd>${D.incidents.cases}</dd></div><div><dt>그중 종료</dt><dd>${D.incidents.cases_closed}</dd></div></dl></div>
    <div class="card" style="margin-top:var(--sp-4)"><h3>달별 기록 수</h3>
      <div class="legend" style="margin-bottom:8px">${K.map((k) => `<span><i class="wlb-${k}"></i>${WL_KIND[k]}</span>`).join("")}</div>
      <div style="overflow:auto"><table class="t wl-mt"><thead><tr><th>달</th><th style="min-width:160px">추이</th>${khead}<th class="num">합계</th></tr></thead><tbody>
        ${D.months.map((m) => `<tr><td class="nowrap">${esc(m.month)}</td><td><div class="wl-stack" style="width:${Math.round(m.total / mx * 100)}%" role="img" aria-label="${esc(m.month)} ${m.total}건">${K.map((k) => m[k] ? `<span class="wlb-${k}" style="flex:${m[k]}" title="${WL_KIND[k]} ${m[k]}"></span>` : "").join("")}</div></td>${K.map((k) => `<td class="num">${m[k] || '<span class="muted">0</span>'}</td>`).join("")}<td class="num"><b>${m.total}</b></td></tr>`).join("")}
        </tbody></table></div></div>
    <div class="grid g2" style="margin-top:var(--sp-4)">
      <div class="card"><h3>고객별</h3>${D.customers.length ? `<div style="overflow:auto"><table class="t"><thead><tr><th>고객</th>${khead}<th class="num">합계</th></tr></thead><tbody>
        ${D.customers.map((r) => `<tr><td><a href="#" data-sc="${r.id}">${esc(r.name)}</a></td>${kcells(r)}<td class="num"><b>${r.total}</b></td></tr>`).join("")}</tbody></table></div>` : '<div class="small muted">기록이 없습니다.</div>'}</div>
      <div class="card"><h3>작성자별</h3>${D.users.length ? `<div style="overflow:auto"><table class="t"><thead><tr><th>작성자</th>${khead}<th class="num">합계</th></tr></thead><tbody>
        ${D.users.map((r) => `<tr><td><a href="#" data-su="${r.id}">${esc(r.name)}</a></td>${kcells(r)}<td class="num"><b>${r.total}</b></td></tr>`).join("")}</tbody></table></div>` : '<div class="small muted">기록이 없습니다.</div>'}</div>
    </div>
    <div class="card" style="margin-top:var(--sp-4)"><h3>장비별 <span class="small muted" style="font-weight:400">장애지원이 많은 순 · 설치일은 장비 등록 값</span></h3>${D.equipment.length ? `<div style="overflow:auto"><table class="t"><thead><tr><th>장비</th><th>고객</th><th>설치일</th>${khead}<th class="num">합계</th></tr></thead><tbody>
        ${D.equipment.map((r) => `<tr><td><a href="#" data-se="${r.id}" data-name="${esc(r.name)}">${esc(r.name)}</a>${r.model ? ` <span class="small muted">${esc(r.model)}</span>` : ""}</td><td>${esc(r.customer_name)}</td><td class="nowrap">${r.installed_at ? `${esc(r.installed_at)} <span class="small muted">(${esc(r.age)})</span>` : '<span class="muted">-</span>'}</td>${kcells(r)}<td class="num"><b>${r.total}</b></td></tr>`).join("")}</tbody></table></div>` : '<div class="small muted">장비를 고른 기록이 없습니다.</div>'}</div>`;
    const re = async () => { try { await load(); } catch (e) { toast(e.message, "err"); } };
    $$("[data-pre]", v).forEach((b) => b.onclick = () => { F.pre = b.dataset.pre; F.from = PRE[F.pre][1]; F.to = PRE[F.pre][2]; re(); });
    $("#ws-from", v).onchange = (e) => { F.from = e.target.value; F.pre = ""; re(); }; $("#ws-to", v).onchange = (e) => { F.to = e.target.value; F.pre = ""; re(); };
    $("#ws-c", v).onchange = (e) => { F.customer_id = +e.target.value || ""; re(); };
    $$("[data-kk]", v).forEach((b) => b.onclick = () => toList({ kind: b.dataset.kk }));
    $$("[data-sc]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ customer_id: +a.dataset.sc }); });
    $$("[data-su]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ user_id: +a.dataset.su }); });
    $$("[data-se]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ equipment_id: +a.dataset.se, equipment_name: a.dataset.name }); });
    animate(v);
  };
  await load();
}
// ───────────────────────── 장애 건 · 벤더 케이스 (v32) ─────────────────────────
const CASE_ST = { open: "열림", vendor: "벤더 대기", customer: "고객 대기", part: "부품 대기", solved: "해결", closed: "종료" };
const caseChip = (k) => `<span class="chip ${k.status === "closed" || k.status === "solved" ? "normal" : "warning"}">${esc(CASE_ST[k.status] || k.status)}</span>${k.stale ? ` <span class="chip critical" title="멈춘 케이스">${esc(k.stale_why)}</span>` : ""}`;
const incChip = (i) => `<span class="chip ${i.status === "open" ? "critical" : "normal"}">${i.status === "open" ? "진행 중" : "완료"}</span>`;
const incSpan = (i) => i.span ? (i.status === "open" ? `${esc(i.span)}째` : `걸린 시간 ${esc(i.span)}`) : "";
const incPlace = (i) => esc(i.customer_name) + (i.site_name ? " · " + esc(i.site_name) : "") + (i.equipment_name ? " · " + esc(i.equipment_name) : "");
const incRow = (i) => `<a class="inc-row" href="#/incident/${i.id}"><span class="inc-r1">${incChip(i)}<b>${esc(i.title || "(제목 없음)")}</b></span>
  <span class="small muted">${incPlace(i)}</span>
  <span class="inc-r3 small"><span class="muted">${incSpan(i)} · 접수 ${dt(i.opened_at)} · 담당 ${esc(i.owner_name || "-")}</span>${(i.cases || []).map((k) => `<span class="inc-case">${esc(k.vendor)} ${esc(k.case_no)} ${caseChip(k)}</span>`).join("") || '<span class="muted">벤더 케이스 없음</span>'}</span></a>`;
async function copyText(t) {
  try { await navigator.clipboard.writeText(t); } catch (_) { const ta = document.createElement("textarea"); ta.value = t; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); }
  toast("복사했습니다. 벤더 케이스 창에 붙여 넣으세요.", "ok");
}
// 대시보드 카드: 진행 중 장애(오래된 순)와 멈춘 벤더 케이스
function incDashHtml(d) {
  if (!d || (!d.open_n && !d.stale_n)) return "";
  return `<div class="grid g2 inc-dash">
    <div class="card inc-card-open"><div class="row" style="gap:8px"><h3 style="margin:0">진행 중 장애 <span class="inc-n">${d.open_n}건</span></h3><span class="small muted">오래된 순</span><a class="btn sm right" href="#/incidents">모두 보기</a></div>
      ${d.open.length ? d.open.slice(0, 6).map(incRow).join("") : '<div class="small muted" style="margin-top:8px">진행 중인 장애가 없습니다.</div>'}</div>
    <div class="card inc-card-stale"><div class="row" style="gap:8px"><h3 style="margin:0">멈춘 벤더 케이스 <span class="inc-n">${d.stale_n}건</span></h3><span class="small muted">${d.stale_days}일 넘게 그대로이거나 확인일이 지난 것</span></div>
      ${d.stale.length ? d.stale.slice(0, 6).map((k) => `<a class="inc-row" href="#/incident/${k.incident_id}"><span class="inc-r1">${caseChip(k)}<b>${esc(k.vendor)} ${esc(k.case_no)}</b>${k.priority ? `<span class="small muted">${esc(k.priority)}</span>` : ""}</span>
        <span class="small muted">${esc(k.customer_name)}${k.equipment_name ? " · " + esc(k.equipment_name) : ""} · ${esc(k.title)}</span></a>`).join("") : '<div class="small muted" style="margin-top:8px">멈춘 케이스가 없습니다.</div>'}</div></div>`;
}
async function pageIncidents(v) {
  S.incTab = S.incTab || "open";
  const D = await api("incidents?status=" + S.incTab);
  v.innerHTML = `<div class="card"><div class="row" style="gap:8px;flex-wrap:wrap"><div class="tabs" style="margin:0;border:0">${[["open", `진행 중 ${D.counts.open}`], ["done", `완료 ${D.counts.done}`], ["all", "전체"]].map(([k, l]) => `<button data-it="${k}" class="${S.incTab === k ? "on" : ""}">${l}</button>`).join("")}</div>
      <span class="right"></span>${can("settings.manage") ? '<button class="btn sm" id="inc-mail" title="멈춘 벤더 케이스 알림 메일을 지금 한 번 보냅니다. 평소에는 하루 한 번 자동으로 나갑니다.">멈춘 케이스 알림 지금 보내기</button>' : ""}${can("worklog.write") ? `<a class="btn sm primary" href="#/wlnew">${I.plus} 기록</a>` : ""}</div>
    <p class="small muted" style="margin:6px 0 0">분류를 장애지원으로 기록하면 장애 건이 진행 중으로 생깁니다. 조치와 벤더 케이스를 덧붙이고 끝나면 완료 처리합니다. 벤더 케이스가 ${D.stale_days}일 넘게 그대로이면 멈춘 케이스로 표시합니다.</p>
    ${D.rows.length ? D.rows.map(incRow).join("") : `<div class="empty"><div class="big">${I.folder}</div>${S.incTab === "open" ? "진행 중인 장애가 없습니다." : "해당하는 장애 건이 없습니다."}</div>`}</div>`;
  $$("[data-it]", v).forEach((b) => b.onclick = () => { S.incTab = b.dataset.it; pageIncidents(v); });
  if ($("#inc-mail", v)) $("#inc-mail", v).onclick = (e) => busy(e.target, async () => { const r = await api("worklog/stale-mail", { method: "POST", body: {} }); toast(r.sent ? `알림 메일 ${r.sent}통을 보냈습니다.` : "보낼 알림이 없습니다. 멈춘 케이스가 없거나, 지난 7일 안에 이미 알린 케이스입니다.", "ok"); });
}
async function pageIncident(v, id) {
  const load = async () => {
    const D = await api("incidents/" + id), W = D.can_write;
    const days = {}; D.logs.forEach((l) => (days[l.work_at.slice(0, 10)] = days[l.work_at.slice(0, 10)] || []).push(l));
    const caseNo = (cid) => { const k = D.cases.find((x) => x.id === cid); return k ? k.case_no : ""; };
    v.innerHTML = `<div class="card inc-head ${D.status}">
      <div class="row" style="gap:8px;flex-wrap:wrap">${incChip(D)}<span class="small muted">${incSpan(D)}</span><a class="btn sm right" href="#/incidents">목록</a></div>
      <h2 class="inc-title">${esc(D.title || "(제목 없음)")}</h2>
      <dl class="inc-kv"><dt>고객 · 사이트</dt><dd>${esc(D.customer_name)}${D.site_name ? " · " + esc(D.site_name) : ""}</dd>
        <dt>장비</dt><dd>${D.equipment_name ? `<a href="#/logs/${D.customer_id}">${esc(D.equipment_name)}</a>${D.equipment_model ? " · " + esc(D.equipment_model) : ""}` : '<span class="muted">고르지 않음</span>'}</dd>
        <dt>접수</dt><dd>${dt(D.opened_at)} · 담당 ${esc(D.owner_name || "-")}</dd>
        ${D.status === "done" ? `<dt>완료</dt><dd>${dt(D.closed_at)}</dd><dt>원인</dt><dd class="pre">${esc(D.cause) || '<span class="muted">적지 않음</span>'}</dd><dt>조치</dt><dd class="pre">${esc(D.action) || '<span class="muted">적지 않음</span>'}</dd>` : ""}</dl>
      ${W ? `<div class="inc-acts">${D.status === "open" ? `<button class="btn primary" id="in-add">${I.plus} 덧붙이기</button><button class="btn" id="in-close">${I.ok} 완료 처리</button>` : `<button class="btn" id="in-add">${I.plus} 덧붙이기</button><button class="btn" id="in-reopen">다시 열기</button>`}<button class="btn" id="in-title">제목 고치기</button><button class="btn danger" id="in-del">삭제</button></div>` : ""}</div>
    <div class="card" style="margin-top:var(--sp-4)"><div class="row" style="gap:8px"><h3 style="margin:0">벤더 케이스 <span class="muted" style="font-weight:400">${D.cases.length}건</span></h3>${W ? `<span class="right"></span><button class="btn sm" id="in-paste">${I.doc} 벤더 메일 붙여 넣기</button><button class="btn sm" id="in-case">${I.plus} 벤더 케이스 붙이기</button>` : ""}</div>
      ${D.cases.length ? D.cases.map((k) => `<div class="case-box ${k.status === "closed" ? "closed" : ""}" data-case="${k.id}">
        <div class="row" style="gap:8px;flex-wrap:wrap"><b class="case-no">${esc(k.vendor)} ${esc(k.case_no)}</b>${k.priority ? `<span class="chip gray">${esc(k.priority)}</span>` : ""}${caseChip(k)}<span class="small muted">연 날짜 ${esc(k.opened_at)}${k.status === "closed" ? ` · 종료 ${dt(k.closed_at)}` : k.days != null ? ` · ${k.days}일째` : ""}</span></div>
        ${k.status === "closed" ? `<dl class="inc-kv" style="margin-top:8px"><dt>원인</dt><dd class="pre">${esc(k.cause)}</dd><dt>조치</dt><dd class="pre">${esc(k.action)}</dd><dt>교체 부품</dt><dd class="pre">${esc(k.parts) || '<span class="muted">없음</span>'}</dd>${k.rma_no ? `<dt>RMA</dt><dd>${esc(k.rma_no)}</dd>` : ""}${k.tracking_no ? `<dt>운송장</dt><dd>${esc(k.tracking_no)}</dd>` : ""}</dl>
          ${W ? `<div class="inc-acts"><button class="btn sm" data-kre>케이스 다시 열기</button><button class="btn sm danger" data-kdel>삭제</button></div>` : ""}`
        : `${W ? `<div class="case-f"><span class="f">상태 <span class="small muted" style="font-weight:400">한 번 눌러 바꿉니다</span></span><div class="case-sts">${["open", "vendor", "customer", "part", "solved"].map((s) => `<button type="button" class="wl-pick ${k.status === s ? "on" : ""}" data-kst="${s}">${CASE_ST[s]}</button>`).join("")}</div></div>
          <div class="case-grid"><div><label class="f" for="kc-${k.id}">다음 확인일</label><input type="date" id="kc-${k.id}" data-kf="next_check" value="${esc(k.next_check)}"></div>
            <div><label class="f" for="kr-${k.id}">RMA 번호</label><input type="text" id="kr-${k.id}" data-kf="rma_no" value="${esc(k.rma_no)}"></div>
            <div><label class="f" for="kt-${k.id}">운송장</label><input type="text" id="kt-${k.id}" data-kf="tracking_no" value="${esc(k.tracking_no)}"></div></div>
          <div class="case-f"><label class="f" for="kn-${k.id}">진행 기록</label><textarea id="kn-${k.id}" data-knote rows="2" placeholder="벤더 답변, 로그 업로드, 부품 발송, 부품 도착처럼 한 줄씩 적습니다. 벤더 메일 글을 붙여 넣어도 됩니다."></textarea></div>
          <div class="inc-acts"><button class="btn primary sm" data-ksave>진행 기록 · 바꾼 값 저장</button><button class="btn sm" data-kcopy>${I.doc} 벤더에 보낼 요약 복사</button><a class="btn sm" href="https://mysupport.netapp.com/" target="_blank" rel="noopener" data-kna title="케이스 번호를 복사하고 NetApp 지원 사이트를 엽니다. 사이트의 케이스 찾기에 붙여 넣으세요.">${I.link} 번호 복사 · NetApp 지원 사이트</a><button class="btn sm" data-kclose>케이스 종료</button><button class="btn sm danger" data-kdel>삭제</button></div>`
          : `<div class="small muted" style="margin-top:6px">다음 확인일 ${esc(k.next_check) || "-"} · RMA ${esc(k.rma_no) || "-"} · 운송장 ${esc(k.tracking_no) || "-"}</div>`}`}
      </div>`).join("") : '<div class="small muted" style="margin-top:8px">붙은 벤더 케이스가 없습니다. 벤더 지원이 필요하면 케이스 번호를 붙여 두세요.</div>'}</div>
    <div class="card" style="margin-top:var(--sp-4)"><h3>진행 기록 <span class="muted" style="font-weight:400">${D.logs.length}줄 · 최근 것이 위</span></h3>
      ${Object.keys(days).length ? Object.entries(days).map(([d, ls]) => `<div class="inc-day">${esc(d)}</div><ul class="eq-hist-ev inc-logs">${ls.map((l) => `<li class="${l.is_auto ? "inc-auto" : ""}"><span class="muted nowrap">${esc(l.work_at.slice(11))}</span> ${l.is_auto ? "" : wlChip(l.kind)}${l.case_id ? ` <span class="chip gray">케이스 ${esc(caseNo(l.case_id))}</span>` : ""} <span class="pre">${esc(l.body)}</span> <span class="small muted">· ${esc(l.created_name)}</span>${W && !l.is_auto ? ` <a class="small" href="#/wlnew/${l.id}">수정</a> <a class="small" href="#" data-phadd="${l.id}">사진</a>` : ""}${wlThumbs(l)}</li>`).join("")}</ul>`).join("") : '<div class="small muted">기록이 없습니다.</div>'}</div>`;
    if (!W) return;
    const run = async (fn, okMsg) => { try { await fn(); if (okMsg) toast(okMsg, "ok"); await load(); } catch (e) { toast(e.message, "err"); } };
    $("#in-add", v).onclick = () => { S.wlPre = { customer_id: D.customer_id, site_id: D.site_id || "", equipment_id: D.equipment_id || "", incident_id: D.id, incident_title: D.title }; location.hash = "#/wlnew"; };
    if ($("#in-close", v)) $("#in-close", v).onclick = () => {
      const m = modal(`<h3>장애 건 완료 처리</h3><p class="small muted" style="margin:0 0 8px">${esc(D.title)}</p>
        <label class="f" for="ic-at">완료 일시</label><input type="datetime-local" id="ic-at" value="${wlLocal()}">
        <label class="f" for="ic-cause">원인 <span class="small muted">모르면 비워 둡니다</span></label><textarea id="ic-cause" rows="2"></textarea>
        <label class="f" for="ic-act">조치</label><textarea id="ic-act" rows="2"></textarea>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="ic-ok">완료 처리</button></div>`);
      $("#ic-ok", m).onclick = (e) => busy(e.target, async () => { await api(`incidents/${id}/close`, { method: "POST", body: { closed_at: $("#ic-at", m).value, cause: $("#ic-cause", m).value, action: $("#ic-act", m).value } }); m.remove(); toast("완료 처리했습니다.", "ok"); await load(); });
    };
    if ($("#in-reopen", v)) $("#in-reopen", v).onclick = async () => { if (await confirmBox("이 장애 건을 다시 진행 중으로 열까요?", "다시 열기")) run(() => api(`incidents/${id}/reopen`, { method: "POST", body: {} }), "다시 열었습니다."); };
    $("#in-title", v).onclick = () => formModal("제목 고치기", [["title", "제목", "text", true, true]], { title: D.title }, async (d) => { await api("incidents/" + id, { method: "PUT", body: d }); await load(); });
    $("#in-del", v).onclick = async () => { if (!await confirmBox(`이 장애 건을 지울까요?\n\n${D.title}\n\n덧붙인 기록 ${D.logs.length}줄은 지우지 않고 작업 일지에 그대로 남습니다.`, "지우기")) return; try { await api("incidents/" + id, { method: "DELETE" }); toast("지웠습니다.", "ok"); location.hash = "#/incidents"; } catch (e) { toast(e.message, "err"); } };
    if ($("#in-case", v)) $("#in-case", v).onclick = () => formModal("벤더 케이스 붙이기 (NetApp)", [["case_no", "케이스 번호", "text", true], ["priority", "우선순위", [["", "정하지 않음"], ...D.prios.map((p) => [p, p])]], ["opened_at", "연 날짜", "date"], ["next_check", "다음 확인일 (지나면 멈춘 케이스로 알림)", "date"]],
      { opened_at: wlLocal().slice(0, 10) }, async (d) => { await api(`incidents/${id}/cases`, { method: "POST", body: d }); await load(); });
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
        `장비: ${D.equipment_name || "(고르지 않음)"}${D.equipment_model ? " (" + D.equipment_model + ")" : ""}`, `시리얼: ${D.equipment_serial || "(등록 값 없음)"}`, `OS 버전: ${D.equipment_os || "(등록 값 없음)"}`,
        `증상: ${D.title}`, `접수: ${D.opened_at}`, "경과:", ...D.logs.slice().reverse().filter((l) => !/^(상태: |벤더 케이스 )/.test(l.body)).map((l) => `- ${l.work_at} ${l.body.replace(/\n/g, " / ")}`)].join("\n"));
      const cl = $("[data-kclose]", box); if (cl) cl.onclick = () => formModal(`케이스 종료 · ${esc(k.vendor)} ${esc(k.case_no)}`, [["cause", "원인", "textarea", true, true], ["action", "조치", "textarea", true, true], ["parts", "교체 부품 (파트넘버, 수량, 새 시리얼 · 없으면 비워 둠)", "textarea", false, true]], {},
        async (d) => { await api(`cases/${k.id}/close`, { method: "POST", body: d }); await load(); });
      const re = $("[data-kre]", box); if (re) re.onclick = async () => { if (await confirmBox(`${k.vendor} ${k.case_no} 케이스를 다시 열까요? 상태가 벤더 대기로 바뀝니다.`, "다시 열기")) run(() => api("cases/" + k.id, { method: "PUT", body: { status: "vendor" } }), "케이스를 다시 열었습니다."); };
      const dl = $("[data-kdel]", box); if (dl) dl.onclick = async () => { if (await confirmBox(`${k.vendor} ${k.case_no} 케이스를 지울까요?\n진행 기록은 지우지 않고 장애 건에 남습니다.`, "지우기")) run(() => api("cases/" + k.id, { method: "DELETE" }), "케이스를 지웠습니다."); };
    });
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

async function route() {
  if (!S.me) return;
  const [name, arg] = location.hash.replace(/^#\/?/, "").split("/");
  const r = S.offline ? (name === "wlnew" && !S.standalone && can("worklog.write") ? "wlnew" : "collect") : name === "equipment" ? "customers" : (name || "dashboard");
  $$(".nav a").forEach((a) => a.classList.toggle("on", a.dataset.r === r || (r === "report" && a.dataset.r === "reports") || (r === "incident" && a.dataset.r === "incidents")));
  $("#side")?.classList.remove("open");
  const view = $("#view");
  view.innerHTML = '<div class="skeleton" style="width:40%"></div><div class="skeleton"></div><div class="skeleton" style="width:70%"></div>';
  view.style.animation = "none"; void view.offsetWidth; view.style.animation = "";
  if (!S.catalog && !S.offline) S.catalog = await api("catalog").catch(() => null);
  const pages = { collect: pageCollect, dashboard: pageDashboard, new: pageNew, reports: pageReports, report: pageReport, customers: pageCustomers, logs: pageLogs, templates: pageTemplates, users: pageUsers, settings: pageSettings, fwrules: pageFwRules, wlnew: pageWlNew, worklog: pageWorklog, wlstats: pageWlStats, incidents: pageIncidents, incident: pageIncident };
  const title = { report: "점검 건 · 보고서 상세", incident: "장애 건" }[r] || (ROUTES.find((x) => x[0] === r) || [, "MRS"])[1];
  $("#page-title").textContent = title;
  try { await (pages[r] || pageDashboard)(view, arg); animate(view); a11yHeadings(view); if (r === "dashboard" || r === "worklog") wlqMount(view); } catch (e) { view.innerHTML = `<div class="missing">${esc(e.message)}</div>`; }
}

// ───────────────────────── 로그인 ─────────────────────────
function renderLogin() {
  $("#app").innerHTML = `
  <main class="login"><div class="orb a"></div><div class="orb b"></div>
    <form class="login-card" id="login-form">
      <div class="row"><img class="mrs" src="assets/icons/mrs-192.png" alt="MRS"><img class="logo right" src="assets/img/logo_color.png" alt="DATANEX"></div>
      <h1>Management Report System</h1>
      <p class="muted" style="margin:4px 0 18px">로그만 넣으면, 컨설턴트 수준의 보고서가 완성됩니다.</p>
      <label class="f" for="lg-u">아이디</label><input type="text" id="lg-u" name="username" autocomplete="username" required autofocus>
      <label class="f" for="lg-p">비밀번호</label><input type="password" id="lg-p" name="password" autocomplete="current-password" required>
      <button class="btn primary" style="width:100%;margin-top:20px;padding:12px">로그인</button>
    </form></main>`;
  $("#login-form").onsubmit = async (e) => {
    e.preventDefault(); const f = new FormData(e.target);
    try {
      let lr = await api("auth/login", { method: "POST", body: { username: String(f.get("username")).trim(), password: f.get("password") } });
      if (lr.otp_required) { lr = await otpStep(lr.email); if (!lr) return; }
      if (lr.otp_off) setTimeout(() => toast(lr.otp_off === "email" ? "이메일이 등록되지 않아 메일 인증 코드 없이 로그인했습니다. [사용자·권한]에서 이메일을 등록하세요." : lr.otp_off === "send" ? "인증 코드 메일을 보내지 못해 코드 없이 로그인했습니다. 메일 설정을 확인하세요." : "메일 발송이 설정되지 않아 로그인 인증 코드가 꺼져 있습니다. [시스템 설정]에서 메일을 설정하세요.", "err"), 1500);
      try { S.me = await api("auth/me"); } catch (_) { throw new Error("로그인은 되었지만 로그인 상태가 유지되지 않습니다. 주소를 https://www.datanex.io.kr/mrs/ 로 열었는지 확인하고, 계속되면 관리자에게 알려 주세요."); }
      S.catalog = null; S.offline = false; OFF.saveMe(); render();
    }
    catch (err) { toast(err.message, "err"); e.target.animate([{ transform: "translateX(0)" }, { transform: "translateX(-8px)" }, { transform: "translateX(8px)" }, { transform: "translateX(0)" }], { duration: 300 }); }
  };
}
// 로그인 2단계: 메일로 받은 6자리 코드 입력
function otpStep(email) {
  return new Promise((done) => {
    const card = $("#login-form");
    card.innerHTML = `<div class="row"><img class="mrs" src="assets/icons/mrs-192.png" alt="MRS"><img class="logo right" src="assets/img/logo_color.png" alt="DATANEX"></div>
      <h1>메일 인증 코드</h1><p class="muted" style="margin:4px 0 18px"><b>${esc(email)}</b>(으)로 보낸 6자리 코드를 5분 안에 입력하세요.</p>
      <label class="f" for="lg-o">인증 코드</label><input id="lg-o" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" required style="width:100%;box-sizing:border-box;font-size:22px;letter-spacing:8px;text-align:center">
      <button class="btn primary" style="width:100%;margin-top:20px;padding:12px">확인</button>
      <div class="row small" style="margin-top:12px"><a href="#" id="lg-re">코드 다시 받기</a><a href="#" class="right" id="lg-back">처음으로</a></div>`;
    $("#lg-o").focus();
    $("#lg-re").onclick = async (e) => { e.preventDefault(); try { await api("auth/otp-resend", { method: "POST", body: {} }); toast("코드를 다시 보냈습니다.", "ok"); } catch (err) { toast(err.message, "err"); } };
    $("#lg-back").onclick = (e) => { e.preventDefault(); done(null); renderLogin(); };
    card.onsubmit = async (e) => {
      e.preventDefault();
      try { done(await api("auth/otp", { method: "POST", body: { code: $("#lg-o").value } })); }
      catch (err) { toast(err.message, "err"); if (/다시 로그인|처음부터/.test(err.message)) { done(null); renderLogin(); } else { $("#lg-o").value = ""; $("#lg-o").focus(); } }
    };
  });
}
function changePassword() {
  const m = modal(`<h3>비밀번호 변경</h3><label class="f">현재 비밀번호</label><input type="password" id="pw-c"><label class="f">새 비밀번호 (8자 이상, 영문+숫자)</label><input type="password" id="pw-n">
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="pw-save">변경</button></div>`);
  $("#pw-save", m).onclick = (e) => busy(e.target, async () => { await api("auth/password", { method: "POST", body: { current: $("#pw-c", m).value, new: $("#pw-n", m).value } }); m.remove(); S.me.must_change_pw = false; toast("변경되었습니다.", "ok"); });
}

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

// ───────────────────────── 보고서 생성 마법사 ─────────────────────────
async function pageNew(v, arg) {
  const W = { step: 1, customer: null, type: "regular", subtype: "os_upgrade", template_id: null, eq: [], logs: [], pending: [], include_perf: true, ct: "", plan: {}, date: new Date().toISOString().slice(0, 10), codes: ["PM"] };
  W.cs = "main"; S.customers = await api("customers?scope=main");
  if (!S.customers.length) { W.cs = "sub"; S.customers = await api("customers?scope=sub"); }
  if (+arg) { try { W.customer = await api("customers/" + +arg); W.step = 2; } catch (_) {} } // 보관함·고객 화면에서 이 고객으로 바로
  const C = S.catalog;
  const steps = ["고객 선택", "문서 종류 · 양식", "장비 · 로그", "세부 정보 · 시작"];
  const wzKeep = () => { if (W.step === 4 && $("#dt")) { if (W.type === "workplan") W.date = $("#dt").value; else W.idate = $("#dt").value; if ($("#ti")) W.title = $("#ti").value; } }; // 단계를 옮겨도 4단계에 적은 값 유지
  const wzBody = () => { wzKeep();
    return { customer_id: W.customer.id, report_type: W.type, work_subtype: W.type === "workplan" ? W.subtype : "", template_id: W.template_id, title: $("#ti") ? $("#ti").value.trim() : "",
          inspection_date: W.type === "workplan" ? W.date : (W.idate || ""), inspection_auto: W.type !== "workplan" && !W.idate, equipment_ids: W.eq, log_ids: W.logs, service_codes: W.codes, plan: W.type === "workplan" ? W.plan : {}, include_perf: W.include_perf, sign_required: !!(W.sign ?? signDefault(W.customer, W.type)), std_form_id: W.type !== "custom" && W.std ? W.std : null, site_id: W.type !== "workplan" ? (W.site || null) : null }; };
  // 점검 이력 대장: 고른 장비의 소속 사이트가 하나면 그 대장, 아니면 첫 대장 (2개 이상이면 4단계에서 고름)
  const wzSites = async () => { W.sites = await api(`customers/${W.customer.id}/sites`).catch(() => []); const key = W.eq.join(",");
    if (W.siteKey === key && W.sites.find((x) => x.id === W.site)) return;
    const ids = [...new Set(W.eq.map((id) => (W.customer.equipment.find((e) => e.id === id) || {}).site_id).filter((x) => x && W.sites.find((y) => y.id === x)))];
    W.siteKey = key; W.site = ids.length === 1 ? ids[0] : (W.sites[0] || {}).id || null; W.siteWhy = ids.length === 1 ? "eq" : ids.length > 1 ? "mixed" : "none"; };
  const wzSiteOpen = () => { wzKeep(); historyDialog(W.customer, { siteId: W.site, done: async () => { wzKeep(); W.customer = await api("customers/" + W.customer.id); draw(); } }); };
  const wzSiteCard = () => { const st = W.sites.find((x) => x.id === W.site);
    return `<div class="card" style="margin-top:16px" id="wz-site"><h3>점검 이력 대장</h3>
      ${!st ? `<div class="small">이 고객은 아직 사이트(점검 이력 대장)가 없습니다. 그대로 시작하면 <b>'기본'</b> 대장이 만들어지고, 최종 확정 때 이번 점검이 첫 줄로 쌓입니다. 과거 점검이 있으면 먼저 넣어 두세요.</div>`
        : `<div class="row" style="gap:8px;flex-wrap:wrap">${W.sites.length > 1 ? `<select id="wz-site-sel" style="width:auto;min-width:200px">${W.sites.map((x) => `<option value="${x.id}" ${x.id === W.site ? "selected" : ""}>${esc(x.name)} (이력 ${x.rows}줄)</option>`).join("")}</select>` : `<b>${esc(st.name)}</b>`}
            <span class="small muted">${st.rows ? `이력 ${st.rows}줄${st.last ? ` · 마지막 점검 ${esc(st.last)}` : ""}` : "아직 이력이 없습니다"}</span></div>
          <div class="small muted" style="margin-top:6px">${W.siteWhy === "eq" ? "고른 장비의 소속 사이트 대장입니다. " : W.siteWhy === "mixed" ? "<b>고른 장비의 소속 사이트가 서로 다릅니다.</b> 이번 점검을 쌓을 대장을 골라 주세요. " : W.sites.length > 1 ? "<b>고른 장비에 소속 사이트가 정해져 있지 않습니다.</b> 이번 점검을 쌓을 대장을 골라 주세요. " : ""}최종 확정하면 이 대장에 이번 점검이 한 줄 쌓이고, 문서에는 이 대장의 최근 3년 이력이 들어갑니다.</div>`}
      <div class="row" style="margin-top:10px"><button class="btn sm" id="wz-site-open">${st && st.rows ? "대장 보기 · 고치기" : "과거 이력 먼저 넣기"}</button></div></div>`; };
  // 이력이 없는 대장으로 시작할 때 한 번 묻습니다: 과거 이력을 먼저 넣을지, 건너뛸지
  const wzHistAsk = () => new Promise((res) => { const st = (W.sites || []).find((x) => x.id === W.site);
    if (W.type === "workplan" || W.histAsked || (st && st.rows)) return res(true);
    W.histAsked = true;
    const m = modal(`<h3>과거 점검 이력을 먼저 넣을까요?</h3><p class="small">${st ? `'${esc(st.name)}' 대장` : "이 고객의 점검 이력 대장"}에 아직 이력이 없습니다. MRS 를 쓰기 전의 점검이 있으면 지금 한 줄씩 직접 넣어 두세요. 건너뛰어도 되고, 나중에 고객 화면이나 점검 건 화면에서 넣을 수 있습니다.</p>
      <div class="actions"><button class="btn" id="ha-skip">건너뛰고 시작</button><button class="btn primary" id="ha-go">과거 이력 먼저 넣기</button></div>`);
    $("#ha-skip", m).onclick = () => { m.remove(); res(true); };
    $("#ha-go", m).onclick = () => { m.remove(); res(false); wzSiteOpen(); }; });
  const wzLogEq = () => W.eq.filter((id) => (W.curEq || []).includes(id) || W.logs.some((l) => (W.logMap || {})[l] === id)); // 고른 장비 중 로그가 있는 장비
  const draw = async () => {
    v.innerHTML = `<div class="steps">${steps.map((s, i) => i + 1 < W.step ? `<button type="button" class="s done back" data-wzgo="${i + 1}" title="이 단계로 돌아갑니다. 고른 값은 그대로입니다"><i>✓</i>${s}<span class="small muted"> ↩ 돌아가기</span></button>` : `<div class="s ${i + 1 === W.step ? "on" : ""}"><i>${i + 1}</i>${s}</div>`).join("")}</div>${W.step > 1 ? '<div class="small muted" style="margin:-12px 0 12px">끝난 단계(✓)를 누르거나 아래 [← 이전]으로 돌아갈 수 있습니다. 고르고 적은 값은 그대로 남습니다.</div>' : ""}<div id="wz"></div>
      ${W.step === 4 && W.type !== "custom" ? `<div class="hint-box" style="margin-top:14px">${I.info}<span>${wzLogEq().length
        ? `<b>현장용 출력은 분석 뒤에 합니다.</b> 고른 장비 ${W.eq.length}대 중 ${wzLogEq().length}대에 로그가 있습니다. [분석 시작]으로 점검 건을 만든 뒤, 점검 건 화면 맨 위 <b>[생성된 문서]</b> 칸의 [현장용 출력]에서 뽑으세요. ③ 진단 의견을 검토·확정하면 <b>진단 의견까지 담아</b> 출력할 수 있습니다.${W.eq.length > wzLogEq().length ? ` 로그가 없는 장비 ${W.eq.length - wzLogEq().length}대는 점검표에 손으로 적는 빈칸 표로 나옵니다.` : ""}`
        : `<b>고른 장비에 로그가 없습니다.</b> 현장에 먼저 가신다면 [빈 양식 현장 출력]으로 점검 건(번호)을 만들고 손으로 적을 양식을 뽑으세요. 분석 전이라 진단·의견 칸은 빈칸으로 나옵니다. 현장에서 돌아와 로그를 넣으면 같은 점검 건에서 분석과 진단이 이어집니다.`}</span></div>` : ""}
      <div class="row" style="margin-top:20px"><button class="btn" id="wz-prev" ${W.step === 1 ? "disabled" : ""}>← 이전</button><span class="right"></span>
      ${W.step === 4 && W.type !== "custom" && !wzLogEq().length ? `<button class="btn" id="wz-field" title="아직 로그가 없을 때: 점검 건(번호)을 만들고, 현장에서 손으로 적을 빈 양식을 출력합니다. 진단·의견 칸은 빈칸입니다">🖨️ 빈 양식 현장 출력</button>` : ""}<button class="btn primary" id="wz-next">${W.step === 4 ? "✨ 분석 시작 & 보고서 초안 만들기" : "다음 →"}</button></div>`;
    $("#wz-field") && ($("#wz-field").onclick = async (e) => { // 현장에 먼저 갈 때: 점검 건(초안·번호)을 바로 만들고, 그 번호가 찍힌 현장용 문서를 출력합니다
      if (!W.eq.length) return toast("장비를 1대 이상 선택하세요.", "err");
      const btn = e.currentTarget; if (!(await wzHistAsk())) return;
      busy(btn, async () => { const r = await api("reports", { method: "POST", body: wzBody() }); S.openSheet = r.id; S.openSheetBlank = true; toast(`점검 건 ${r.report_no} 을 만들었습니다. 빈 양식을 출력하세요.`, "ok"); location.hash = "#/report/" + r.id; });
    });
    const z = $("#wz");
    if (W.step === 1) {
      z.innerHTML = `<div class="card"><div class="row"><input type="search" id="cq" placeholder="고객명/주소 검색" style="max-width:360px"><div class="tabs" style="margin:0;border:0">${[["main", "정 (내가 정 담당)"], ["sub", "부 (그 외 모든 사이트)"]].map(([k, l]) => `<button data-cs="${k}" class="${W.cs === k ? "on" : ""}">${l}</button>`).join("")}</div>
        ${can("customer.edit") ? '<a class="btn right" href="#/customers">＋ 고객 등록/기존 DB 연결</a>' : ""}</div><div id="cl" style="margin-top:10px"></div></div>`;
      const list = () => {
        const q = $("#cq").value.trim();
        const rank = (c) => !c.health ? 3 : c.health.crit ? 0 : c.health.warn ? 1 : 2; // 위험 → 요주의 → 정상 → 장비 없음
        const rows = S.customers.filter((c) => !q || c.name.includes(q) || (c.address || "").includes(q)).sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name, "ko"));
        $("#cl").innerHTML = rows.length ? `<div style="overflow:auto;max-height:560px"><table class="t mlist wz-cl"><thead><tr><th style="width:28px"></th><th>고객</th><th>주소 · 사이트</th><th>내 담당</th><th>정 담당자</th><th style="text-align:center">장비</th><th style="text-align:center">보고서</th><th>최근 상태</th></tr></thead><tbody>
          ${rows.map((c) => `<tr class="click ${W.customer?.id === c.id ? "sel" : ""}" data-c="${c.id}"><td><input type="radio" name="wzc" ${W.customer?.id === c.id ? "checked" : ""} tabindex="-1"></td>
            <td><b>${esc(c.name)}</b></td><td class="small muted" data-l="주소">${esc(c.address || c.site || "-")}</td><td data-l="내 담당">${c.my_role ? roleChip(c.my_role) : '<span class="muted small">-</span>'}</td>
            <td class="small" data-l="정 담당자">${esc((c.main || {}).name || "-")}</td><td style="text-align:center" data-l="장비">${c.equipment_count}</td><td style="text-align:center" data-l="보고서">${c.report_count}</td><td data-l="최근 상태">${c.health ? healthCell(c.health) : '<span class="muted small">-</span>'}</td></tr>`).join("")}</tbody></table></div>`
          : '<div class="empty">등록된 고객이 없습니다. 고객 메뉴에서 등록하세요.</div>';
        $$("[data-c]", z).forEach((o) => o.onclick = async () => { W.customer = await api("customers/" + o.dataset.c); W.sign = undefined; W.eq = []; W.logs = []; W.eqInit = false; W.pastOpen = []; list(); });
      };
      $("#cq").oninput = list; list();
      $$("[data-cs]", z).forEach((b) => b.onclick = async () => { W.cs = b.dataset.cs; $$("[data-cs]", z).forEach((x) => x.classList.toggle("on", x === b)); S.customers = await api("customers?scope=" + W.cs); list(); });
    } else if (W.step === 2) {
      const types = [["regular", I.cal, "정기점검 보고서", "정기 예방 점검 결과"], ["special", I.search, "특별점검 보고서", "장애·이상 징후 집중 점검"], ["workplan", I.tool, "작업계획서", "OS·컨트롤러·디스크·장애처리 등"], ["custom", I.puzzle, "고객 양식 보고서", "고객이 요청한 별도 양식"]];
      const tpls = await api("templates?customer_id=" + W.customer.id);
      let cforms = await api(`customers/${W.customer.id}/forms`).catch(() => ({ current: [] }));
      const forms = await api("forms").catch(() => []);
      const fbox = await api(`customers/${W.customer.id}/form-box`).catch(() => ({ includes: [], presets: [] }));
      z.innerHTML = `<div class="card"><h3>문서 종류</h3><div class="pick">${types.map(([k, e, t, d]) => `<div class="opt ${W.type === k ? "on" : ""}" data-t="${k}"><div class="em">${e}</div><b>${t}</b><small>${d}</small></div>`).join("")}</div>
        <div id="sub" style="margin-top:18px"></div></div>`;
      const sub = () => {
        let h = "";
        if (W.type === "workplan") h += `<h3>작업 유형</h3><div class="pick">${Object.entries(C.work_subtypes).map(([k, l]) => `<div class="opt ${W.subtype === k ? "on" : ""}" data-s="${k}"><b>${esc(l)}</b></div>`).join("")}</div>`;
        // 고객 전용 양식: 여기서 바로 고르고, 지정된 양식은 '선택됨'으로 표시 (지정은 이 고객·이 보고서 종류에 저장되어 다음에도 씀)
        const cf = cforms.current.filter((x) => x.report_type === W.type || x.report_type === "").sort((a, b) => (b.selected_at > a.selected_at ? 1 : -1))[0]; // 서버와 같이 가장 최근 지정
        const curId = cf && cf.form_id ? cf.form_id : 0, canSel = can("customer.edit");
        const fl = forms.filter((f) => (!f.customer_id || f.customer_id === W.customer.id) && (!f.report_type || f.report_type === W.type));
        if (W.type !== "custom") { // 양식 ①: 표준 양식 / 고객 표준 양식(여러 개). 현장용 출력과 최종 보고서가 같은 양식을 씁니다
          const hasDef = fbox.includes.some((x) => x.type === W.type), ps = fbox.presets.filter((x) => x.spec.type === W.type);
          if (W.std && !ps.some((x) => x.id === W.std)) W.std = 0;
          h += `<div class="row" style="margin-top:16px;gap:8px"><h3 style="margin:0">양식</h3><span class="chip ${W.std ? "normal" : "gray"}">${W.std ? "✓ 고객 표준 양식" : hasDef ? "고객 표준 양식 · 기본" : "표준 양식"}</span></div>
            <p class="small muted" style="margin:4px 0 8px">고른 양식(포함 항목과 순서)으로 <b>현장용 출력</b>과 <b>최종 보고서</b>가 같이 나옵니다. 점검 건을 만든 뒤에도 [포함 항목 고르기]에서 바꾸거나, 고친 구성에 이름을 붙여 새 고객 표준 양식으로 저장할 수 있습니다.</p>
            <div class="pick sf-pick" role="radiogroup" aria-label="양식"><div class="opt ${!W.std ? "on" : ""}" data-sf="0" tabindex="0" role="radio" aria-checked="${!W.std}"><b>${hasDef ? "고객 표준 양식 · 기본" : "표준 양식"}</b><small>${hasDef ? "이 고객에 저장해 둔 기본 구성" : "MRS 표준 구성 그대로"}</small></div>
            ${ps.map((x) => `<div class="opt ${W.std === x.id ? "on" : ""}" data-sf="${x.id}" tabindex="0" role="radio" aria-checked="${W.std === x.id}"><b>${esc(x.name)}</b><small>${x.shared ? "공용 · " : ""}항목 ${x.spec.inc.length}개${x.spec.extra.length ? ` · 추가 표 ${x.spec.extra.length}개` : ""}</small></div>`).join("")}</div>`;
          h += `<div class="row" style="margin-top:16px;gap:8px"><h3 style="margin:0">고객 전용 양식</h3>${curId ? `<span class="chip normal">✓ 선택됨: ${esc(cf.form_name)}</span>` : '<span class="chip gray">표준 양식만</span>'}
            ${can("template.manage") ? '<a class="small right" href="#/templates">양식 만들기·관리 →</a>' : ""}</div>
            <p class="small muted" style="margin:4px 0 8px">고른 양식은 이 고객의 ${esc(C.report_types[W.type] || "")}에 저장되어 다음 보고서에도 그대로 씁니다. 표준 보고서(PPT·엑셀·PDF)는 늘 함께 만들어집니다.${canSel ? "" : " 양식을 바꾸려면 고객 수정 권한이 필요합니다."}</p>
            ${fl.length ? `<div class="fgrid sm wz-forms" role="radiogroup" aria-label="고객 전용 양식">
              <div class="fcard ${canSel ? "pick" : ""} ${!curId ? "on" : ""}" data-wf="0" tabindex="0" role="radio" aria-checked="${!curId}"><div class="fth std" style="width:110px;height:155px"><span>MRS 표준<br><small>(고객 전용 양식 없음)</small></span></div><div class="fmeta"><b class="small">표준 양식만</b>${!curId ? '<div class="small sel-tag">✓ 선택됨</div>' : ""}</div></div>
              ${fl.map((f) => `<div class="fcard ${canSel ? "pick" : ""} ${curId === f.id ? "on" : ""}" data-wf="${f.id}" tabindex="0" role="radio" aria-checked="${curId === f.id}">${formThumb(f.spec, 110)}<div class="fmeta"><b class="small">${esc(f.name)}</b><div class="small muted">${f.customer_name ? "전용" : "공용"}</div>${curId === f.id ? '<div class="small sel-tag">✓ 선택됨</div>' : ""}<button class="btn sm ghost" data-wzoom="${f.id}" style="margin-top:4px">🔍 크게</button></div></div>`).join("")}</div>`
              : `<div class="small muted">아직 만든 고객 전용 양식이 없습니다.${can("template.manage") ? ' <a href="#/templates">[고객 전용 양식]에서 만들기</a>' : ""} 지금은 표준 보고서만 만들어집니다.</div>`}`;
        }
        if (W.type === "custom" || tpls.length) h += `<h3 style="margin-top:16px">치환자 양식 (PPT·엑셀 파일) ${W.type === "custom" ? '<span class="chip critical">필수</span>' : '<span class="chip gray">선택</span>'}</h3>
          ${tpls.length ? `<div class="pick">${tpls.map((t) => `<div class="opt ${W.template_id === t.id ? "on" : ""}" data-tp="${t.id}"><div class="em">${t.file_format === "pptx" ? I.slide : I.sheet}</div><b>${esc(t.name)}</b><small>${esc(t.original_name)}</small>${W.template_id === t.id ? '<small class="sel-tag">✓ 선택됨</small>' : ""}</div>`).join("")}</div>`
            : `<div class="muted small">등록된 치환자 양식이 없습니다.${can("template.manage") ? ' <a href="#/templates">[고객 전용 양식] › 치환자 양식</a>에서 올리세요.' : ""}</div>`}`;
        h += '<p class="small muted" style="margin-top:10px">※ 어떤 종류든 PPT · 엑셀 · PDF 세 가지 파일이 항상 함께 만들어집니다.</p>';
        $("#sub").innerHTML = h;
        $$("[data-wzoom]", z).forEach((b) => b.onclick = (e) => { e.stopPropagation(); formThumbBig(forms.find((f) => f.id === +b.dataset.wzoom)); });
        if (canSel) $$("[data-wf]", z).forEach((o) => { const go = async () => {
          const fid = +o.dataset.wf; if (fid === curId) return;
          const f = forms.find((x) => x.id === fid);
          if (!(await confirmBox(`${W.customer.name}의 ${C.report_types[W.type]} 양식을 '${fid ? f.name : "표준 양식만"}'(으)로 지정할까요?\n\n지금 만드는 보고서와 이 뒤에 만드는 보고서에 적용됩니다. 이미 만든 보고서는 그대로입니다.`, "지정"))) return;
          try { await api(`customers/${W.customer.id}/forms`, { method: "POST", body: { report_type: W.type, form_id: fid || null, note: "보고서 생성 화면에서 지정" } }); cforms = await api(`customers/${W.customer.id}/forms`); toast(fid ? `'${f.name}' 양식을 지정했습니다.` : "표준 양식만 쓰도록 했습니다.", "ok"); sub(); }
          catch (e) { toast(e.message, "err"); } };
          o.onclick = (e) => { if (!e.target.closest("[data-wzoom]")) go(); }; o.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); go(); } }; });
        $$("[data-sf]", z).forEach((o) => { o.onclick = () => { W.std = +o.dataset.sf; sub(); }; o.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); o.onclick(); } }; });
        $$("[data-s]", z).forEach((o) => o.onclick = () => { W.subtype = o.dataset.s; W.plan = {}; sub(); });
        $$("[data-tp]", z).forEach((o) => o.onclick = () => { W.template_id = W.template_id === +o.dataset.tp ? null : +o.dataset.tp; sub(); });
      };
      $$("[data-t]", z).forEach((o) => o.onclick = () => { W.type = o.dataset.t; $$("[data-t]", z).forEach((x) => x.classList.toggle("on", x === o)); sub(); });
      sub();
    } else if (W.step === 3) {
      const eqs = W.customer.equipment.filter((e) => e.is_active && !e.disposed);
      // 이번 점검 로그 + 장비별 지난 점검 로그(장비마다 최근 100건)를 두 번에 불러옴 (장비 수만큼 따로 부르면 장비가 많을 때 느림)
      const [logs, pastAll] = await Promise.all([api(`customers/${W.customer.id}/logs?period=all&state=cur`), eqs.length ? api(`customers/${W.customer.id}/logs?period=all&state=past&per_eq=100`) : []]);
      const eqIds = new Set(eqs.map((e) => e.id)), etcs = logs.filter((l) => l.etc), past = pastAll.filter((l) => !l.etc && eqIds.has(l.equipment_id)); W.pastOpen = W.pastOpen || [];
      logs.splice(0, logs.length, ...logs.filter((l) => !l.etc)); // 기타 파일(사진·문서)은 분석에 쓰지 않으므로 고르는 목록에서 뺌
      W.curEq = [...new Set(logs.map((l) => l.equipment_id).filter(Boolean))]; W.logMap = {}; [...logs, ...past].forEach((l) => { W.logMap[l.id] = l.equipment_id; }); // 4단계에서 '로그가 있는 장비'를 가림
      const ageDays = (l) => Math.floor((Date.now() - new Date(l.collected_at.replace(" ", "T"))) / 864e5), OLD = 31; // 수집한 지 31일 이상 된 이번 점검 로그는 '오래된 로그'
      const exIds = new Set(eqs.filter((e) => e.maint_off).map((e) => e.id)); W.eq = W.eq.filter((id) => !exIds.has(id)); // 유지보수 중단 장비는 보고서에 넣지 않음
      if (!W.eqInit) { W.eqInit = true; W.eq = [...new Set([...W.eq, ...logs.filter((l) => ageDays(l) < OLD).map((l) => l.equipment_id).filter((id) => eqs.some((e) => e.id === id))])]; } // 최근 이번 점검 로그가 있는 장비는 미리 체크
      let box = []; try { box = (await OFF.list()).filter((it) => it.cid === W.customer.id); } catch (_) {}
      W.ct = W.ct || ""; // 수집 일시는 파일 내용에서 읽음. 파일에 날짜가 없을 때만 이 값을 씀
      const unassigned = logs.filter((l) => !l.equipment_id);
      const logRow = (l) => `<label class="file-row"><input type="checkbox" data-l="${l.id}" data-le="${l.equipment_id}" ${W.logs.includes(l.id) ? "checked" : ""}><div class="grow"><b class="small">${esc(l.original_name)}</b>${l.past ? ` <span class="chip gray">지난 점검${(l.used_in || []).length ? " · " + esc(l.used_in.map((r) => r.no).join(", ")) + "에 씀" : ""}</span>` : ageDays(l) >= OLD ? ` <span class="chip warning" title="초기화하지 않은 채 남은 로그입니다. 이번 점검에 맞는지 확인하세요">오래된 로그 · ${ageDays(l)}일 전</span>` : ""}
        <div class="small muted">수집 ${colAt(l)} ${colEditBtn(l)} · ${fmtBytes(l.size_bytes)} · Aggr ${l.summary.aggregates} · Vol ${l.summary.volumes}</div></div>${chip(l.summary.status)}
        ${!l.past && arch ? `<button class="btn sm ghost" data-lx="${l.id}" title="이번 보고서에 쓰지 않게 지난 점검 로그로 옮깁니다. 파일은 보관함에 남고 아래 🗂 지난 점검 로그에서 다시 고를 수 있습니다">빼기</button>` : ""}${can("log.delete") ? `<button class="btn sm ghost danger" data-ldel="${l.id}" title="보관함에서 이 로그 파일을 지웁니다" aria-label="${esc(l.original_name)} 파일 삭제">🗑</button>` : ""}</label>`;
      const curOf = (eid) => logs.filter((l) => l.equipment_id === eid), arch = W.customer.can_archive_logs;
      const curAll = logs.filter((l) => l.equipment_id && eqs.some((e) => e.id === l.equipment_id));
      z.innerHTML = `<div class="card"><div class="row" style="flex-wrap:wrap;gap:10px"><span id="vt"></span><span class="right"></span>
          <label class="small muted" for="ct" title="수집 일시는 파일 안의 PuTTY 헤더·date 출력·AutoSupport 시각에서 읽습니다. 파일에 날짜가 없을 때만 이 값을 씁니다">파일에 날짜가 없을 때 수집 일시</label><input type="datetime-local" id="ct" style="max-width:220px" value="${esc(W.ct)}">
          <button class="btn sm" data-cmd="${W.type === "special" ? "special" : "regular"}" data-mode="${eqMode(eqs.find((e) => W.eq.includes(e.id)) || eqs[0])}">📋 점검 명령어</button>${can("equipment.edit") ? '<button class="btn sm" id="add-eq">＋ 장비 추가</button>' : ""}</div>
        <p class="small muted" style="margin:10px 0 0">① 점검할 장비에 체크 → ② <b>그 장비 칸에</b> 로그 파일(.txt .log .zip .gz)·AutoSupport·perf_archive.7z 를 끌어다 놓거나, 아래 <b>오프라인 수집함</b>에서 가져오세요. 로그를 고르지 않은 장비는 이번 점검 로그 중 가장 최근 것을 자동으로 씁니다.
          지난 점검 로그로 만들려면 장비 칸 아래 <b>🗂 지난 점검 로그</b>에서 고르세요. 보고서를 만든 뒤 보고서 화면의 <b>[🔄 로그 초기화]</b>를 누르면 다음 점검은 빈 칸에서 시작합니다.
          초기화하지 않아 지난달 로그가 남아 있으면 로그 옆 <b>[빼기]</b>나 장비 칸의 <b>[모두 빼기]</b>로 뺀 뒤 새 로그를 넣으세요. 뺀 로그는 지우지 않고 지난 점검 로그로 보관함에 남습니다.${arch ? "" : " (빼기는 이 고객의 정 담당자·그 팀장·관리자만 할 수 있습니다)"}</p>
        ${arch && curAll.length ? `<div class="row small" style="margin-top:8px;gap:8px"><button class="btn sm" id="lx-all">↩ 모든 장비의 이번 점검 로그 빼기 (${curAll.length}건)</button><span class="muted">초기화하지 않은 지난달 로그를 한꺼번에 지난 점검 로그로 옮깁니다. 파일은 보관함에 남습니다.</span></div>` : ""}
        <label class="row small" style="margin-top:8px;gap:6px"><input type="checkbox" id="ipf" ${W.include_perf ? "checked" : ""}> <b>특별점검</b> 보고서에 성능 아카이브 세부 분석을 넣기 (최근 120일 이내 1건 · 정기점검 보고서에는 넣지 않음) · CPU·디스크·네트워크 사용률 표는 정기·특별 모두 로그에서 자동</label></div>
      ${can("log.upload") ? `<div class="card wz-box" style="margin-top:14px"><div class="row" style="gap:8px">${I.folder}<b>오프라인 수집함</b>
          ${box.length ? `<span class="small">이 PC 수집함에 이 고객 자료 <b>${box.length}건</b> · ${esc([...new Set(box.map((it) => it.ename))].join(", "))}</span><button class="btn sm primary right" id="wz-box-in">⬆ ${box.length}건 장비 칸에 넣기</button>`
            : '<span class="small muted">이 PC 수집함에 이 고객 자료가 없습니다. 내부망에서 수집한 .mrsbox 파일이 있으면 여세요.</span><span class="right"></span>'}
          <button class="btn sm" id="wz-box-f">📂 .mrsbox 파일 열기</button><input type="file" id="wz-box-ff" accept=".mrsbox" multiple hidden><a class="btn sm ghost" href="#/collect/${W.customer.id}">오프라인 수집 화면</a></div><div id="wz-box-st"></div></div>` : ""}
      <div class="grid g2" style="margin-top:14px">${eqs.map((e) => `<div class="card${exIds.has(e.id) ? " eq-excl" : ""}" data-box="${e.id}" style="${W.eq.includes(e.id) ? "outline:2px solid var(--blue)" : ""}">
          ${exIds.has(e.id) ? `<div class="eq-excl-note">⛔ ${EQ_EXCL_MSG}${e.maint_off_reason ? `<div class="muted" style="font-weight:500">사유: ${esc(e.maint_off_reason)} · ${esc(e.maint_off_at || "")}</div>` : ""}</div>` : ""}
          <div class="row" style="gap:8px"><label class="row grow" style="gap:8px;cursor:${exIds.has(e.id) ? "not-allowed" : "pointer"}"><input type="checkbox" data-e="${e.id}" ${W.eq.includes(e.id) ? "checked" : ""} ${exIds.has(e.id) ? "disabled" : ""}><b>🗄️ ${esc(e.name)} · ${esc(e.model || "모델 미상")}</b> ${eqClassChip(e)}${maintOffChip(e)}</label>${can("equipment.edit") ? `<button class="btn sm ghost" data-wrm="${e.id}" aria-label="${esc(e.name)} 장비 삭제">🗑 삭제</button>` : ""}</div>
          <div class="small muted">S/N ${esc(e.serial || "-")} · OS ${esc(e.os_version || "-")}${e.exclude_vols ? ` · 보고서 제외: ${esc(e.exclude_vols)}` : ""}</div>
          <div class="small" style="margin-top:6px">${perfLine(e.last_perf)}${W.type !== "special" && e.last_perf ? ' <span class="muted">(성능 아카이브는 특별점검 보고서에만 들어갑니다)</span>' : ""}</div>
          ${can("log.upload") ? `<div class="drop" data-drop="${e.id}" style="margin-top:10px;padding:14px"><b>📥 ${esc(e.name)} 로그 · AutoSupport · perf_archive.7z · 기타 파일</b><div class="small muted">여기로 끌어다 놓거나 클릭 · 같은 파일이 이미 있으면 어떻게 할지 묻습니다</div><input type="file" multiple hidden></div><div data-up="${e.id}"></div>` : ""}
          ${etcs.some((l) => l.equipment_id === e.id) ? `<div class="small muted" style="margin-top:6px">📎 기타 파일 ${etcs.filter((l) => l.equipment_id === e.id).length}건 (보관만, 분석에는 안 씀)</div>` : ""}
          ${curOf(e.id).length ? `<div class="row small" style="margin-top:8px;gap:6px"><b>이번 점검 로그 ${curOf(e.id).length}건</b> <button class="btn sm ghost" data-lun="${e.id}" title="이 장비에서 체크한 로그를 모두 체크 해제합니다 (보관함·이번 점검 상태는 그대로)">선택 해제</button>${arch ? `<button class="btn sm right" data-lxa="${e.id}" title="이 장비의 이번 점검 로그를 모두 지난 점검 로그로 옮깁니다 (파일은 보관함에 남음)">모두 빼기</button>` : ""}</div>` : ""}
          <div style="max-height:190px;overflow:auto;margin-top:4px">${curOf(e.id).map(logRow).join("") || `<div class="small muted">이번 점검 로그가 없습니다. 위 칸에 넣거나 아래 지난 점검 로그에서 고르세요.</div>`}</div>
          ${(() => { const pl = past.filter((l) => l.equipment_id === e.id); if (!pl.length) return ""; const open = W.pastOpen.includes(e.id) || pl.some((l) => W.logs.includes(l.id));
            return `<details class="past-pick" data-pd="${e.id}" ${open ? "open" : ""}><summary class="small">🗂 보관함의 지난 점검 로그에서 고르기 <span class="muted">(${pl.length}건${pl.some((l) => W.logs.includes(l.id)) ? ` · ${pl.filter((l) => W.logs.includes(l.id)).length}건 고름` : ""})</span></summary><div style="max-height:170px;overflow:auto">${pl.map(logRow).join("")}</div></details>`; })()}</div>`).join("") || '<div class="card empty">장비가 없습니다. 장비를 추가하세요.</div>'}</div>
      ${unassigned.length ? `<div class="card" style="margin-top:14px"><h3>장비가 지정되지 않은 로그 ${unassigned.length}건</h3><p class="small muted">예전에 장비 없이 올린 로그는 보고서에 쓰지 않습니다. [장비 · 로그 보관함]에서 장비를 지정하면 여기 장비 칸에 나타납니다.</p>
        ${unassigned.slice(0, 10).map((l) => `<div class="file-row"><b class="grow small">${esc(l.original_name)}</b><span class="small muted">${dt(l.collected_at)}</span></div>`).join("")}</div>` : ""}`;
      const vt = () => { $("#vt").innerHTML = W.eq.length ? `<span class="variant">📐 ${W.eq.length}대 선택</span>` : ''; };
      vt();
      const pick = (id, on) => { if (on && exIds.has(id)) { toast(EQ_EXCL_MSG, "err"); return; } W.eq = on ? [...new Set([...W.eq, id])] : W.eq.filter((x) => x !== id); const cb = $(`[data-e="${id}"]`, z); if (cb) cb.checked = on; const bx = $(`[data-box="${id}"]`, z); if (bx) bx.style.outline = on ? "2px solid var(--blue)" : ""; vt(); };
      $$("[data-e]", z).forEach((c) => c.onchange = () => pick(+c.dataset.e, c.checked));
      $$("[data-pd]", z).forEach((d) => d.ontoggle = () => { const id = +d.dataset.pd; W.pastOpen = d.open ? [...new Set([...W.pastOpen, id])] : W.pastOpen.filter((x) => x !== id); });
      $$("[data-l]", z).forEach((c) => c.onchange = () => { const id = +c.dataset.l; W.logs = c.checked ? [...new Set([...W.logs, id])] : W.logs.filter((x) => x !== id); if (c.checked && +c.dataset.le) pick(+c.dataset.le, true); });
      // 초기화하지 않고 남은 지난달 로그를 이번 보고서에서 뺌: 지난 점검 로그로 옮김 (파일은 보관함에 남고, 🗂 지난 점검 로그에서 다시 고를 수 있음)
      const moveOut = async (ids, btn, msg) => { if (!ids.length) return; if (msg && !(await confirmBox(msg, "빼기"))) return;
        await busy(btn, async () => { try { const r = await api(`customers/${W.customer.id}/logs/archive`, { method: "POST", body: { ids } });
          W.logs = W.logs.filter((x) => !ids.includes(x)); toast(`로그 ${r.changed}건을 이번 점검에서 뺐습니다. 보관함에 지난 점검 로그로 남아 있습니다.`, "ok"); draw(); } catch (e) { toast(e.message, "err"); } }); };
      const stop = (e) => { e.preventDefault(); e.stopPropagation(); };
      $$("[data-lx]", z).forEach((b) => b.onclick = (e) => { stop(e); moveOut([+b.dataset.lx], b); });
      $$("[data-lxa]", z).forEach((b) => b.onclick = () => { const eid = +b.dataset.lxa, ls = curOf(eid); moveOut(ls.map((l) => l.id), b, `${eqs.find((x) => x.id === eid)?.name || ""}의 이번 점검 로그 ${ls.length}건을 모두 뺄까요?\n\n지우지 않고 지난 점검 로그로 옮깁니다. 필요하면 🗂 지난 점검 로그에서 다시 고를 수 있습니다.`); });
      $("#lx-all") && ($("#lx-all").onclick = (e) => moveOut(curAll.map((l) => l.id), e.currentTarget, `모든 장비의 이번 점검 로그 ${curAll.length}건을 뺄까요?\n\n지우지 않고 지난 점검 로그로 옮깁니다. 필요하면 장비 칸의 🗂 지난 점검 로그에서 다시 고를 수 있습니다.`));
      $$("[data-lun]", z).forEach((b) => b.onclick = () => { const ids = curOf(+b.dataset.lun).map((l) => l.id); W.logs = W.logs.filter((x) => !ids.includes(x)); draw(); });
      $$("[data-ldel]", z).forEach((b) => b.onclick = async (e) => { stop(e); const id = +b.dataset.ldel, l = logs.concat(past).find((x) => x.id === id);
        if (!(await confirmBox(`'${l?.original_name || ""}' 파일을 보관함에서 지울까요?\n\n지우면 되돌릴 수 없습니다. 보관만 하고 이번 보고서에서 빼려면 [빼기]를 쓰세요.`, "파일 삭제"))) return;
        await busy(b, async () => { try { await api("logs/" + id, { method: "DELETE" }); W.logs = W.logs.filter((x) => x !== id); toast("로그 파일을 지웠습니다.", "ok"); draw(); } catch (err) { toast(err.message, "err"); } }); });
      $("#ct").onchange = () => { W.ct = $("#ct").value; };
      bindColEdit(z, logs.concat(past), () => draw());
      $("#ipf").onchange = () => { W.include_perf = $("#ipf").checked; };
      bindCmd(z);
      $("#add-eq") && ($("#add-eq").onclick = () => equipmentForm(W.customer.id, null, async () => { W.customer = await api("customers/" + W.customer.id); draw(); }));
      $$("[data-wrm]", z).forEach((b) => b.onclick = () => { const id = +b.dataset.wrm; removeEquipment(eqs.find((x) => x.id === id), async () => {
        const gone = new Set(logs.concat(past).filter((l) => l.equipment_id === id).map((l) => l.id));
        W.eq = W.eq.filter((x) => x !== id); W.logs = W.logs.filter((x) => !gone.has(x)); W.customer = await api("customers/" + W.customer.id); draw(); }); });
      $$("[data-drop]", z).forEach((d) => { const eid = +d.dataset.drop; setupDrop(d, $("input", d), async (files) => {
        W.ct = $("#ct").value;
        try {
          const r = await dropToEquipment(W.customer.id, eid, files, W.ct, $(`[data-up="${eid}"]`, z));
          r.logs.filter((l) => !l.etc).forEach((l) => W.logs.push(l.id)); if (!W.eq.includes(eid)) W.eq.push(eid);
          W.customer = await api("customers/" + W.customer.id); draw();
        } catch (e) { toast(e.message, "err"); $(`[data-up="${eid}"]`, z).innerHTML = ""; }
      }); });
      // 오프라인 수집함 → 장비 칸 (올린 자료는 수집함에서 지움)
      $("#wz-box-in") && ($("#wz-box-in").onclick = (e) => busy(e.target, async () => {
        const st = $("#wz-box-st"); let ok = 0, bad = 0;
        for (const it of box.slice().reverse()) {
          if (!eqs.some((x) => x.id === it.eid)) { bad++; continue; }
          try { const r = await boxUpload(it, st); r.logs.filter((l) => !l.etc).forEach((l) => W.logs.push(l.id)); if (!W.eq.includes(it.eid)) W.eq.push(it.eid); ok++; } catch (_) { bad++; }
        }
        toast(`수집함 자료 ${ok}건을 장비 칸에 넣었습니다.${bad ? ` 넣지 못한 ${bad}건은 수집함에 남아 있습니다.` : ""}`, bad ? "err" : "ok");
        W.customer = await api("customers/" + W.customer.id); draw();
      }));
      $("#wz-box-f") && ($("#wz-box-f").onclick = () => $("#wz-box-ff").click());
      $("#wz-box-ff") && ($("#wz-box-ff").onchange = async (e) => {
        for (const f of [...e.target.files]) { try { const r = await OFF.importBox(f); toast(`${f.name}: ${r.added}건을 수집함에 담았습니다${r.skip ? ` · 이미 있는 ${r.skip}건 건너뜀` : ""}`, "ok"); } catch (err) { toast(`${f.name}: ${err.message}`, "err"); } }
        draw();
      });
    } else if (W.step === 4) {
      if (W.type !== "workplan") await wzSites();
      if (W.type === "workplan" && !W.plan.steps) W.plan = { steps: JSON.parse(JSON.stringify(C.default_steps[W.subtype] || C.default_steps.etc)), rollback: C.default_rollback[W.subtype] || "", schedule: "", purpose: "", target: "", workers: [{ company: "", name: S.me.full_name, role: "작업 책임", phone: S.me.phone, email: S.me.email }] };
      z.innerHTML = `<div class="card"><h3>기본 정보</h3><div class="grid g3">
        <div><label class="f">${W.type === "workplan" ? "작성일" : "점검일 <span class=\"small muted\">(비우면 로그 수집일자)</span>"}</label><input type="date" id="dt" value="${W.type === "workplan" ? W.date : (W.idate || "")}">${W.type === "workplan" ? "" : '<div class="small muted" style="margin-top:4px">로그 파일 안의 수집 일자(PuTTY 헤더·date 출력·AutoSupport 시각)를 점검일로 씁니다. 보고서 생성일은 따로 기록됩니다.</div>'}</div>
        <div style="grid-column:span 2"><label class="f">보고서 제목 (비우면 자동)</label><input type="text" id="ti" value="${esc(W.title || "")}" placeholder="${esc(W.customer.name)} ${W.type === "workplan" ? esc(C.work_subtypes[W.subtype]) + " 작업계획서" : esc(C.report_types[W.type])}"></div></div>
        ${W.type !== "workplan" ? `<label class="f">Service Code</label><div class="row">${C.service_codes.map((s) => `<label class="chip ${W.codes.includes(s) ? "" : "gray"}" style="cursor:pointer"><input type="checkbox" data-sc="${s}" ${W.codes.includes(s) ? "checked" : ""} hidden>${s}${C.service_profile?.[s] ? ` <span class="small" style="opacity:.75">${esc(C.service_profile[s].label)}</span>` : ""}</label>`).join("")}</div>
          <div class="small muted" style="margin-top:6px">${svcHint(W.codes)}</div>` : ""}
        <label class="sg-toggle row"><input type="checkbox" id="wz-sign" ${W.sign ?? signDefault(W.customer, W.type) ? "checked" : ""}> <span><b>고객 서명 받기</b> <span class="small muted">— 최종 확정 뒤 운영담당자에게 서명을 받고, 서명본을 유지보수 담당자에게 보냅니다. ${W.customer.report_mode === "sign" ? "이 고객은 '서명 확인 필요'로 설정되어 있습니다." : "이 고객은 '일반(바로 메일)'입니다."}</span></span></label>
        </div>${W.type === "workplan" ? `<div class="card" style="margin-top:16px" id="planbox"></div>` : wzSiteCard()}`;
      $("#wz-site-sel") && ($("#wz-site-sel").onchange = (e) => { wzKeep(); W.site = +e.target.value; W.siteWhy = "pick"; draw(); });
      $("#wz-site-open") && ($("#wz-site-open").onclick = wzSiteOpen);
      $$("[data-sc]", z).forEach((c) => c.parentElement.onclick = (e) => { e.preventDefault(); c.checked = !c.checked; W.codes = c.checked ? [...W.codes, c.dataset.sc] : W.codes.filter((x) => x !== c.dataset.sc); c.parentElement.classList.toggle("gray", !c.checked); const h = c.closest(".row").nextElementSibling; if (h) h.innerHTML = svcHint(W.codes); });
      if (W.type === "workplan") planEditor($("#planbox"), W.plan);
      $("#wz-sign").onchange = (e) => { W.sign = e.target.checked; };
    }
    $("#wz-prev").onclick = () => { wzKeep(); W.step--; draw(); };
    $$(".steps .s[data-wzgo]", v).forEach((b) => b.onclick = () => { wzKeep(); W.step = +b.dataset.wzgo; draw(); }); // 끝난 단계를 누르면 그 단계로 (고른 값은 그대로)
    $("#wz-next").onclick = async (e) => {
      if (W.step === 1 && !W.customer) return toast("고객을 선택하세요.", "err");
      if (W.step === 2 && W.type === "custom" && !W.template_id) return toast("고객 전용 양식을 선택하세요.", "err");
      if (W.step === 3 && !W.eq.length) return toast("장비를 1대 이상 선택하세요.", "err");
      if (W.step === 4) {
        if (W.type === "workplan") W.date = $("#dt").value; else W.idate = $("#dt").value;
        const btn = e.currentTarget; if (!(await wzHistAsk())) return;
        const body = wzBody();
        return busy(btn, async () => { const r = await api("reports", { method: "POST", body }); toast("로그 분석 완료! 이제 AI 진단 조언을 받아 보세요.", "ok"); location.hash = "#/report/" + r.id; });
      }
      W.step++; draw();
    };
  };
  draw();
}

// 로그 수집 일시: 파일 내용(PuTTY 헤더·date 출력·AutoSupport) 또는 엔지니어 입력. 확인 안 된 것은 날짜를 보여 주지 않음 (추정 금지)
const COL_SRC = { putty: "PuTTY 헤더", date: "date 출력", asup: "AutoSupport", input: "직접 입력" };
const colAt = (l) => l.collected_known ? `${esc(l.collected_at.replace("T", " ").slice(0, 16))} <span class="muted" title="수집 일시 근거">· ${esc(COL_SRC[l.collected_src] || l.collected_src)}</span>` : '<span class="chip warning">수집일자 미확인</span>';
const colEditBtn = (l) => !l.etc && can("log.upload") ? `<button class="btn sm ghost" data-cat="${l.id}" title="수집 일시를 직접 넣습니다">${l.collected_known ? "✏️" : "입력"}</button>` : "";
function bindColEdit(root, logs, done) {
  $$("[data-cat]", root).forEach((b) => b.onclick = (e) => { e.preventDefault(); e.stopPropagation(); const l = logs.find((x) => x.id === +b.dataset.cat); if (!l) return;
    const m = modal(`<h3>수집 일시 넣기</h3><p class="small"><b>${esc(l.original_name)}</b></p>
      <p class="small muted">${l.collected_known ? `지금 값: ${esc(l.collected_at.replace("T", " ").slice(0, 16))} (${esc(COL_SRC[l.collected_src] || "")})` : "파일 내용(PuTTY 헤더·date 출력·AutoSupport 시각)에서 수집 일자를 찾지 못한 로그입니다."} 장비에서 로그를 받은 날짜·시각을 넣으세요. 이 로그를 쓴 보고서의 점검일도 이 날짜로 맞춰집니다.</p>
      <input type="datetime-local" id="cat-v" value="${l.collected_known ? esc(l.collected_at.replace(" ", "T").slice(0, 16)) : ""}">
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="cat-ok">저장</button></div>`);
    $("#cat-ok", m).onclick = (ev) => busy(ev.target, async () => { const v = $("#cat-v", m).value; if (!v) return toast("수집 일시를 넣어 주세요.", "err");
      try { await api(`logs/${l.id}/collected`, { method: "POST", body: { collected_at: v.replace("T", " ") } }); m.remove(); toast("수집 일시를 저장했습니다.", "ok"); done(); } catch (err) { toast(err.message, "err"); } }); });
}
// 폴더에서 고른 파일 중 숨김·시스템 파일은 뺌
const skipFile = (f) => /^\.|^(thumbs\.db|desktop\.ini)$/i.test(f.name) || f.size === 0;
// 끌어다 놓은 폴더 안 파일을 모두 꺼냄 (하위 폴더 포함)
async function dropFiles(dt) {
  const ents = [...(dt.items || [])].map((it) => it.webkitGetAsEntry && it.webkitGetAsEntry()).filter(Boolean);
  if (!ents.some((e) => e.isDirectory)) return [...dt.files];
  const out = [];
  const walk = async (e) => {
    if (e.isFile) { const f = await new Promise((ok, no) => e.file(ok, no)).catch(() => null); if (f) out.push(f); return; }
    const rd = e.createReader(); let batch;
    do { batch = await new Promise((ok) => rd.readEntries(ok, () => ok([]))); for (const c of batch) await walk(c); } while (batch.length && out.length < 2000);
  };
  for (const e of ents) await walk(e);
  return out.filter((f) => !skipFile(f));
}
function setupDrop(drop, input, onFiles) {
  drop.onclick = (e) => { if (!e.target.closest("[data-dir]")) input.click(); };
  input.onchange = () => { const fs = [...input.files]; input.value = ""; fs.length && onFiles(fs); };
  ["dragenter", "dragover"].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add("over"); }));
  ["dragleave", "drop"].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove("over"); }));
  drop.addEventListener("drop", async (e) => { const fs = await dropFiles(e.dataTransfer); if (fs.length) onFiles(fs); else toast("올릴 파일이 없습니다.", "err"); });
  // 폴더 선택 버튼 (drop 안의 [data-dir] 버튼 + webkitdirectory 입력칸)
  const dirBtn = $("[data-dir]", drop.parentElement), dirIn = $("input[webkitdirectory]", drop.parentElement);
  if (dirBtn && dirIn) {
    dirBtn.onclick = (e) => { e.stopPropagation(); dirIn.click(); };
    dirIn.onchange = async () => {
      const all = [...dirIn.files]; dirIn.value = ""; const fs = all.filter((f) => !skipFile(f));
      if (!fs.length) return toast("폴더에 올릴 파일이 없습니다.", "err");
      const dir = (fs[0].webkitRelativePath || "").split("/")[0] || "폴더";
      if (fs.length > 1 && !(await confirmBox(`'${dir}' 폴더의 파일 ${fs.length}개${all.length > fs.length ? ` (숨김·빈 파일 ${all.length - fs.length}개 제외)` : ""}를 이 장비에 올릴까요?\n로그가 아닌 파일은 '기타 파일'로 보관만 합니다.`, "올리기"))) return;
      onFiles(fs);
    };
  }
}

// 단계 번호: 단계 이름이 바뀌는 곳마다 1, 2, 3… 같은 단계 안에서는 1-1, 1-2 … (순서를 옮기면 바로 다시 매김)
const phaseName = (p) => String(p || "").replace(/^\s*\d+(\s*[.\-)]\s*\d+)*\s*[.)]?\s*/, "").trim();
function stepNumbers(steps) { let pi = 0, si = 0, last = null; return steps.map((s) => { const n = phaseName(s.phase); if (last === null || n !== last) { pi++; si = 0; last = n; } si++; return { no: `${pi}-${si}`, pn: pi, first: si === 1 }; }); }
function planEditor(box, plan) {
  const C = S.catalog;
  plan.steps = (plan.steps || []).map((s) => ({ ...s, phase: phaseName(s.phase) }));
  const draw = () => {
    const nums = stepNumbers(plan.steps);
    const total = plan.steps.reduce((a, s) => a + (+s.minutes || 0), 0);
    box.innerHTML = `<h3>작업 계획</h3><div class="grid g2">
      <div><label class="f">작업 일정</label><input type="text" data-p="schedule" value="${esc(plan.schedule || "")}" placeholder="예) 2026-12-05(토) 22:00 ~ 02:00"></div>
      <div><label class="f">작업 장소</label><input type="text" data-p="location" value="${esc(plan.location || "")}"></div>
      <div><label class="f">작업 목적 / 원인</label><input type="text" data-p="purpose" value="${esc(plan.purpose || "")}" placeholder="예) EOS 대응, 디스크 Fail 교체"></div>
      <div><label class="f">목표 버전 / 교체 부품</label><input type="text" data-p="target" value="${esc(plan.target || "")}" placeholder="예) ONTAP 9.14.1P5"></div></div>
      <label class="f">상세 작업 절차 <span class="chip">총 ${total}분 · ${Math.floor(total / 60)}시간 ${total % 60}분</span></label>
      <div style="overflow:auto"><table class="t steps-table"><thead><tr><th style="width:52px">No</th><th>단계</th><th>작업 항목</th><th style="width:40%">작업 상세</th><th style="width:80px">분</th><th style="width:130px">서비스 영향</th><th></th></tr></thead><tbody>
      ${plan.steps.map((s, i) => `<tr style="${nums[i].first && i ? "border-top:2px solid var(--line)" : ""}"><td class="mono"><b>${nums[i].no}</b></td><td><div class="row" style="gap:4px;flex-wrap:nowrap"><span class="small muted">${nums[i].pn}.</span><input type="text" data-s="${i}" data-k="phase" value="${esc(s.phase)}" placeholder="단계 이름"></div></td><td><input type="text" data-s="${i}" data-k="activity" value="${esc(s.activity)}"></td>
        <td><input type="text" data-s="${i}" data-k="detail" value="${esc(s.detail)}"></td><td><input type="number" data-s="${i}" data-k="minutes" value="${esc(s.minutes)}"></td>
        <td><input type="text" data-s="${i}" data-k="impact" value="${esc(s.impact)}"></td>
        <td style="white-space:nowrap"><button class="btn sm ghost" data-up="${i}" title="위로" ${i ? "" : "disabled"}>↑</button><button class="btn sm ghost" data-dn="${i}" title="아래로" ${i < plan.steps.length - 1 ? "" : "disabled"}>↓</button><button class="btn sm ghost" data-ins="${i}" title="아래에 단계 추가">＋</button><button class="btn sm ghost danger" data-rm="${i}">✕</button></td></tr>`).join("")}
      </tbody></table></div><button class="btn sm" id="add-step" style="margin-top:8px">＋ 단계 추가</button>
      <label class="f">롤백 계획</label><textarea data-p="rollback">${esc(plan.rollback || "")}</textarea>
      <label class="f">작업자</label>${(plan.workers || []).map((w, i) => `<div class="grid g4" style="margin-bottom:6px">${["company", "name", "role", "phone"].map((k) => `<input type="text" data-w="${i}" data-k="${k}" value="${esc(w[k] || "")}" placeholder="${{ company: "회사", name: "이름", role: "역할", phone: "연락처" }[k]}">`).join("")}</div>`).join("")}
      <button class="btn sm" id="add-w">＋ 작업자 추가</button>`;
    $$("[data-p]", box).forEach((i) => i.oninput = () => plan[i.dataset.p] = i.value);
    $$("[data-s][data-k=phase]", box).forEach((i) => i.onchange = () => draw());
    $$("[data-s]", box).forEach((i) => i.oninput = () => { plan.steps[+i.dataset.s][i.dataset.k] = i.dataset.k === "minutes" ? +i.value : i.value; if (i.dataset.k === "minutes") { const t = plan.steps.reduce((a, s) => a + (+s.minutes || 0), 0); $(".chip", box).textContent = `총 ${t}분 · ${Math.floor(t / 60)}시간 ${t % 60}분`; } });
    $$("[data-w]", box).forEach((i) => i.oninput = () => plan.workers[+i.dataset.w][i.dataset.k] = i.value);
    $$("[data-rm]", box).forEach((b) => b.onclick = () => { plan.steps.splice(+b.dataset.rm, 1); draw(); });
    $$("[data-up]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.up; if (i > 0) { [plan.steps[i - 1], plan.steps[i]] = [plan.steps[i], plan.steps[i - 1]]; draw(); } });
    $$("[data-dn]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.dn; if (i < plan.steps.length - 1) { [plan.steps[i + 1], plan.steps[i]] = [plan.steps[i], plan.steps[i + 1]]; draw(); } });
    $$("[data-ins]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.ins; plan.steps.splice(i + 1, 0, { phase: plan.steps[i].phase, activity: "", detail: "", minutes: 10, impact: "없음" }); draw(); });
    $("#add-step", box).onclick = () => { plan.steps.push({ phase: plan.steps.length ? plan.steps[plan.steps.length - 1].phase : "", activity: "", detail: "", minutes: 10, impact: "없음" }); draw(); };
    $("#add-w", box).onclick = () => { (plan.workers = plan.workers || []).push({}); draw(); };
  };
  draw();
}

// ───────────────────────── 보고서 상세(편집 워크플로) ─────────────────────────
async function pageReport(v, id) {
  let R = await api("reports/" + id);
  const C = S.catalog;
  const vis = JSON.parse(JSON.stringify(R.visual_inspection || {}));
  // 로그에서 이상이 보인 항목은 육안점검을 '비정상'으로 미리 채웁니다 (엔지니어가 확인 후 바꿀 수 있음)
  let auto = {};
  const nAuto = () => Object.values(auto).reduce((a, x) => a + Object.keys(x).length, 0); // 로그로 미리 표시한 항목 수
  const fillAuto = () => { auto = {}; R.equipments.forEach((e) => Object.entries(e.visual_hints || {}).forEach(([k, why]) => { (auto[e.id] = auto[e.id] || {})[k] = why; vis[e.id] = vis[e.id] || {}; if (!vis[e.id][k]) vis[e.id][k] = "비정상"; })); };
  fillAuto();
  const draw = () => {
    const stage = R.status === "sent" ? 6 : R.status === "completed" ? 5 : R.status === "review" ? 4 : R.diagnosis_reviewed ? 3 : R.ai_advice ? 2 : 1;
    const SG = R.sign || {}, signed = SG.status === "done";
    const FO = R.field_out, flow = ["로그 분석", "AI 진단 조언", "엔지니어 검토", "보고서 생성", "육안점검·최종의견", SG.required ? "고객 서명·발송" : "메일 발송"];
    const noLog = R.equipments.filter((e) => !(e.log_ids || []).length).length, locked = !!R.locked || signed || ["completed", "sent"].includes(R.status), canRelog = can("report.edit") && !locked;
    const editable = can("report.edit") && !locked; // 최종 확정·발송·서명한 보고서는 읽기 전용 (정정본으로만)
    v.classList.toggle("rep-locked", locked);
    const docsBlock = `<div class="grid g2" style="margin-top:16px">
      <div class="card" id="sec-docs"><h3>${locked ? "🔒 완료된 문서" : "생성된 문서"} ${locked ? '<span class="chip normal" title="최종 확정한 문서입니다. 바꿀 수 없습니다">최종본</span>' : R.files.some((f) => !["sheet", "scan", "signed"].includes(f.kind)) ? '<span class="chip warning" title="아직 최종 확정 전의 검토용 문서입니다. 아래 ⑤에서 최종 확정하면 최종본으로 바뀌고 잠깁니다">검토본 · 확정 전</span>' : ""}</h3>${["completed", "sent"].includes(R.status) && R.can_log_reset ? (R.log_reset
        ? `<div class="reset-line done">${I.info}<span class="grow">이 고객의 로그 ${R.log_reset}건을 '지난 점검'으로 보관했습니다. 다음 보고서는 새로 넣은 로그로 시작합니다.</span><button class="btn sm ghost" id="r-reset-undo">되돌리기</button></div>`
        : `<div class="reset-line">${I.info}<span class="grow">이 점검이 끝났으면 <b>로그 초기화</b>를 누르세요. 이 고객 모든 장비의 로그를 지우지 않고 '지난 점검'으로 보관하고, 다음 보고서는 빈 칸에서 시작합니다.</span><button class="btn sm" id="r-reset">🔄 로그 초기화</button></div>`) : ""}${R.files.length ? `<div class="doc-list">${Object.values(R.files.reduce((g, f) => { const k = f.kind + "|" + f.filename.replace(/\.[^.]+$/, ""); (g[k] = g[k] || { name: f.filename.replace(/\.[^.]+$/, ""), kind: f.kind, at: f.created_at, files: [] }).files.push(f); return g; }, {})).map((d) => `<div class="doc-line${["sheet", "scan"].includes(d.kind) ? " scan" : ""}"><div class="grow doc-name" title="${esc(d.name)}"><b>${d.kind === "form" ? "고객 전용 양식" + (R.form?.name ? " · " + esc(R.form.name) : "") : d.kind === "custom" ? "고객 전용 양식" : FILE_KIND[d.kind] || "표준 보고서"}</b><span class="small muted">${["sheet", "scan"].includes(d.kind) ? esc([d.files[0].by, dt(d.at), d.files[0].pages ? d.files[0].pages + "쪽" : "", fmtBytes(d.files[0].size), d.files[0].note].filter(Boolean).join(" · ")) : dt(d.at)}</span></div>
        ${d.files.sort((a, b) => ["pptx", "xlsx", "pdf"].indexOf(a.format) - ["pptx", "xlsx", "pdf"].indexOf(b.format)).map((f) => `<a class="doc-fmt" href="${apiUrl(`reports/${R.id}/files/${f.id}`)}" title="${esc(f.filename)} 내려받기 (${fmtBytes(f.size)})" aria-label="${f.format.toUpperCase()} 내려받기"><span class="file-ico ${f.format}" aria-hidden="true">${f.format === "pptx" ? "PPT" : f.format === "xlsx" ? "XLS" : f.format === "pdf" ? "PDF" : "IMG"}</span></a>${["pdf", "jpg", "jpeg", "png"].includes(f.format) ? `<a class="btn sm view-btn" href="${apiUrl(`reports/${R.id}/files/${f.id}`)}&view=1" target="_blank" rel="noopener" aria-label="${f.format === "pdf" ? "PDF" : "사진"} 새 탭에서 보기">보기</a>` : ""}${d.kind === "sheet" && f.ai_read && f.ai_read.applied_at ? `<span class="chip normal" title="AI 가 읽은 값을 ${esc(f.ai_read.applied_by)} 님이 확인해 육안 점검에 반영 · ${esc(f.ai_read.applied_at)}">✓ 판독 반영</span>` : ""}${d.kind === "sheet" && editable && ["pdf", "jpg", "jpeg", "png"].includes(f.format) ? `<button class="btn sm" data-scanread="${f.id}" title="이 스캔을 AI 로 읽어 육안 점검 결과를 제안받습니다. 확인한 뒤에만 점검 건에 반영됩니다">🔎 자동 판독</button>` : ""}${d.kind === "sheet" && editable ? `<label class="btn sm ghost" tabindex="0" title="다른 파일로 바꿉니다">교체<input type="file" data-sheetrep="${f.id}" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" hidden></label><button class="btn sm ghost" data-sheetdet="${f.id}" title="보고서에서 떼어 고객의 스캔 파일에 남깁니다">떼기</button><button class="btn sm ghost" data-sheetdel="${f.id}" aria-label="${esc(f.filename)} 지우기">지우기</button>` : ""}${["signed", "scan"].includes(d.kind) && can("template.manage") ? `<button class="btn sm" data-asform="${f.id}" title="서명받은 이 문서를 이 고객의 양식으로 등록합니다. 등록한 뒤 칸·항목·순서를 고칠 수 있습니다">양식으로 등록</button>` : ""}`).join("")}</div>`).join("")}</div>` : '<div class="empty"><div class="big">📄</div>아직 생성된 문서가 없습니다. 아래 ③에서 [④ 보고서 생성]을 누르면 여기에 검토본이 나오고, ⑤에서 최종 확정하면 같은 자리에서 최종본으로 바뀝니다.</div>'}
        ${(R.revisions || []).length ? `<details class="revs"><summary>이전 판 ${R.revisions.length}개 (정정 전 파일)</summary>${R.revisions.map((x) => `<div class="rev"><div class="small"><b>R${x.revision === 0 ? "0 (처음 판)" : x.revision}</b> · ${dt(x.at)} · ${esc(x.by)}<div class="muted">정정 사유: ${esc(x.reason)}</div></div>
          ${x.files.map((f) => `<a class="small" href="${apiUrl(`reports/${R.id}/revisions/${x.id}/${f.idx}`)}">${esc(f.filename)}</a>`).join("<br>")}</div>`).join("")}</details>` : ""}
        <div class="sheet-line"><span class="grow small"><b>현장 점검표</b> <span class="muted">${locked ? "최종 확정한 보고서라 스캔을 더 붙이거나 바꿀 수 없습니다. 점검표는 열람용으로만 출력되고 기록이 남지 않습니다" : "인쇄해서 현장에서 체크·서명 → 스캔(사진)을 올리면 이 보고서에 붙습니다"}</span></span>
          <button class="btn sm" id="sheet-open">🖨️ ${locked ? "점검표 열람용 출력" : "현장용 출력"}</button>${R.loose_scans && editable ? `<button class="btn sm" id="scan-link" title="이 고객에 붙여 둔 스캔 중에서 골라 이 보고서에 연결합니다">🔗 올려 둔 스캔 연결 (${R.loose_scans})</button>` : ""}${editable ? `<label class="btn sm" tabindex="0">📎 스캔 올리기<input type="file" id="sheet-up" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" hidden></label>` : ""}</div></div>
      <div class="card" id="sec-6"><h3>⑥ ${SG.required ? "고객 서명 · 메일 발송" : "고객 담당자 메일 발송"}</h3>
        ${R.approval?.required && ["completed", "sent"].includes(R.status) ? (R.approval.pending
          ? `<div class="hint-box" style="margin-bottom:10px">${I.warn}<span><b>팀장 승인 필요</b> · 종합 판정이 '위험'인 보고서는 팀장(또는 관리자)이 승인해야 고객에게 보낼 수 있습니다.${R.approval.can_approve ? "" : " 하루가 지나도 승인이 없으면 팀장에게 알림 메일이 갑니다."}</span></div>${R.approval.can_approve ? `<button class="btn" id="appr-btn">${I.ok} 내용 확인 · 승인</button> ` : ""}`
          : `<div class="small" style="margin-bottom:10px"><span class="chip normal">승인됨</span> ${esc(R.approval.approved_by)} · ${dt(R.approval.approved_at)}</div>`) : ""}
        ${signPanel(R)}
        ${["completed", "sent"].includes(R.status) && can("report.send") ? (R.approval?.pending && !R.approval.can_approve ? '<button class="btn primary" disabled title="팀장 승인 뒤에 보낼 수 있습니다">✉️ 메일로 보내기 (승인 대기)</button>' : SG.required && !signed ? `<button class="btn ghost sm" id="send-btn" title="서명 없이 일반 메일로 보냅니다">서명 없이 메일로 보내기</button>` : `<button class="btn ${signed ? "" : "primary"}" id="send-btn">✉️ ${signed ? "다른 분께도 메일 보내기" : "메일로 보내기"}</button>`) : '<div class="muted">최종 확정된 보고서만 발송할 수 있습니다.</div>'}
        ${R.mails.length ? `<div class="timeline" style="margin-top:14px">${R.mails.map((m) => `<div class="tl"><b>${m.status === "sent" ? "발송 완료" : "발송 실패"}</b> <span class="small muted">${dt(m.at)}</span><div class="small">${esc(m.to.join(", "))}</div>${m.error ? `<div class="small" style="color:var(--red-t)">${esc(m.error)}</div>` : ""}</div>`).join("")}</div>` : ""}
      </div>
    </div>`;
    v.innerHTML = `
    <div class="card"><div class="row"><div class="grow"><div class="small muted mono">${esc(R.report_no)}${R.revision ? ` <span class="chip warning">정정본 R${R.revision}</span>` : ""}</div><h2 style="font-size:22px">${esc(R.title)}</h2>
      ${R.revision ? `<div class="hint-box" style="margin-top:8px">${I.info}<span><b>정정 사유</b> · ${esc(R.revision_note || "-")}</span></div>` : ""}
      ${R.form ? `<div class="hint-box" style="margin-top:8px">${I.info}<span><b>고객 전용 양식</b> · ${esc(R.form.name)}${R.form.deleted ? " (삭제된 양식)" : ""} — 보고서를 만들면 표준 보고서와 함께 이 양식으로도 PPT·엑셀·PDF 가 만들어집니다.</span></div>` : ""}
      ${signed ? `<div class="hint-box lock" style="margin-top:8px">${I.ok}<span><b>고객 서명 완료</b> · ${esc(SG.signed_name)} · ${esc(SG.signed_at || "")} · ${esc(SG.method_label)} — 서명을 받은 보고서라 내용을 고칠 수 없습니다. 고쳐야 하면 <b>[정정본 만들기]</b>로 새 판을 만들고 서명을 다시 받으세요.</span></div>` : ""}
      ${locked && !signed ? `<div class="hint-box lock" style="margin-top:8px">${I.ok}<span><b>🔒 최종 확정한 보고서 · 읽기 전용</b>${R.status === "sent" ? " · 고객에게 발송함" : ""} — 내용·양식·로그·스캔을 바꿀 수 없습니다. 완료된 문서는 바로 아래 <b>[완료된 문서]</b>에 있습니다. 고쳐야 하면 <b>[정정본 만들기]</b>(관리자·팀장, 사유 필수)로 새 판을 여세요. 서명 받기와 메일 발송은 그대로 할 수 있습니다.</span></div>` : ""}
      <div class="row small" style="margin-top:6px">${chip(R.status, R.status_label)} ${SG.required ? signChip(SG) : ""} ${chip(R.overall_status || "normal", R.overall_label)} <span class="chip">${esc(R.report_type_label)}${R.work_subtype_label ? " · " + esc(R.work_subtype_label) : ""}</span>
      <span class="chip">📐 ${R.equipment_count}대</span><span class="muted">${esc(R.customer_name)} · ${R.report_type === "workplan" ? `작성일 ${esc(R.inspection_date)}` : R.inspection_date ? `점검일 ${esc(R.inspection_date)} <span title="점검일 근거">(${R.inspection_src === "log" ? "로그 수집일자" : "직접 입력"})</span>` : '<span class="chip warning" title="쓴 로그에서 수집 일자를 확인하지 못했습니다. 보관함에서 로그 수집 일시를 넣거나 [정보 수정]에서 점검일을 넣으세요">점검일 미확인</span>'} · 보고서 생성일 ${esc(R.created_date || "")}</span></div></div>
      ${editable ? '<button class="btn" id="edit-meta">✏️ 정보 수정</button>' : ""}${R.can_reopen ? '<button class="btn" id="reopen-r">정정본 만들기</button>' : ""}${can("report.delete") ? '<button class="btn danger" id="del-r">삭제</button>' : ""}</div>
      ${!locked && (FO || (noLog && canRelog)) ? `<div class="hint-box field-box" style="margin-top:10px">${I.info}<span class="grow">${FO ? `<b>🖨️ 현장용 출력</b> ${FO.n}회 · 마지막 ${esc(FO.at)} · ${FO.mode === "blank" ? "빈 양식" : "로그 값 포함"}. ` : ""}${noLog ? `장비 ${noLog}대는 아직 로그가 없습니다. ` : ""}현장에서 돌아오면 아래 <b>[생성된 문서]</b> 칸에서 스캔을 올리고, 로그를 넣은 뒤 <b>[새 로그로 다시 분석]</b>을 누르면 ② AI 진단부터 이어집니다. 이 점검 건은 최종 보고서를 확정해야 끝납니다.</span>${canRelog ? '<button class="btn sm" id="relog-up">＋ 로그 넣기</button><button class="btn sm primary" id="relog-btn">🔄 새 로그로 다시 분석</button>' : ""}</div>` : ""}
      <div class="flow" style="margin-top:18px">${FO ? '<button type="button" class="n done go" data-flowgo="sec-docs" title="[생성된 문서] 칸으로 갑니다"><i>✓</i>현장용 출력</button>' : ""}${flow.map((f, i) => `<button type="button" class="n go ${i < stage ? "done" : i === stage ? (locked ? "todo" : "cur") : ""}" data-flowgo="${["sec-1", "sec-2", "sec-3", "sec-3", "sec-5", "sec-6"][i]}" title="이 단계의 칸으로 갑니다"><i>${i < stage ? "✓" : i + 1}</i>${f}${locked && i === stage ? ' <span class="small muted">(남은 절차)</span>' : ""}</button>`).join("")}</div>
      <div class="row small flow-back">${editable && (R.status === "review" || R.diagnosis_reviewed) ? `<button class="btn sm" id="step-back" title="입력한 값은 지우지 않고 진행 단계만 한 단계 앞으로 돌립니다">↩ 이전 단계로 (${R.status === "review" ? "④ 보고서 생성 전으로" : "③ 진단 의견 검토로"})</button>` : ""}<span class="muted">${locked ? "최종 확정한 보고서는 이전 단계로 돌릴 수 없습니다. 고치려면 [정정본 만들기]를 쓰세요. 단계를 누르면 그 칸을 볼 수 있습니다." : "단계를 누르면 그 칸으로 갑니다. 이전 단계의 내용은 언제든 고칠 수 있고, 입력한 값은 그대로 남습니다."}</span></div></div>

    ${docsBlock}
    <h3 style="margin:20px 0 10px" id="sec-1">① 로그 분석 결과</h3>
    <div class="grid ${R.equipments.length === 1 ? "" : R.equipments.length === 2 ? "g2" : R.equipments.length === 3 ? "g3" : "g4"}">${R.equipments.map((e) => eqCard(e, R.equipments.length === 1)).join("")}</div>
    ${R.report_type !== "workplan" ? svcCard(R, editable) : ""}
    ${incCard(R, editable)}${vendorCard(R, editable)}

    <div class="grid g2 pair" style="margin-top:16px">
      <div class="card" id="sec-2"><h3>② Claude AI 진단 조언 <span class="chip critical">필수</span></h3>
        ${R.ai_advice ? `<div class="ai-badge"><span class="sparkle">✦</span> ${esc(R.ai_model)} · ${esc(R.ai_generated_at)}</div><div class="ai-box">${esc(R.ai_advice)}</div>`
          : `<div class="empty"><div class="big">✨</div>로그 분석 결과를 바탕으로 전문 컨설턴트 관점의 장애·진단 조언을 받습니다.</div>`}
        ${editable ? `<label class="f">추가로 AI에게 알려줄 현장 메모 (선택)</label><textarea id="ai-notes" style="min-height:60px" placeholder="예) 고객이 최근 성능 저하를 호소, 증설 예산 검토 중"></textarea>
        <div class="foot"><button class="btn primary" id="ai-btn">✨ ${R.ai_advice ? "AI 조언 다시 받기" : "AI 진단 조언 받기"}</button>
        ${C.ai_enabled ? "" : '<span class="small muted">※ API 키 미설정 – 규칙 기반 초안</span>'}</div>` : ""}
      </div>
      <div class="card" id="sec-3"><h3>③ 엔지니어 검토 · 진단 의견 확정 <span class="chip critical">필수</span></h3>
        <div class="ai-badge side-badge">✎ 보고서에 그대로 담기는 글입니다. 제목·번호·표로 정리하면 PDF·PPT·엑셀에도 같은 구조로 나옵니다.</div>
        <textarea id="diag" ${editable ? "" : "readonly"} placeholder="AI 조언을 받으면 여기에 초안이 채워집니다. 검토 후 수정하세요.">${esc(R.diagnosis)}</textarea>
        ${editable ? `<label class="row" style="margin-top:10px"><input type="checkbox" id="diag-ok" ${R.diagnosis_reviewed ? "checked" : ""}> <b>AI 조언을 검토했으며, 위 내용으로 진단 의견을 확정합니다.</b></label>
        <div class="foot"><button class="btn" id="diag-save">저장</button><button class="btn primary right" id="gen-btn" ${R.ai_advice ? "" : "disabled"}>📄 ④ 보고서 생성 (PPT + 엑셀)</button></div>` : ""}
      </div>
    </div>

    ${R.ai_advice && (editable || (R.ai_chat || []).length) ? `<div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">💬 AI 와 대화하며 진단 의견 다듬기</h3><span class="small muted">분석 데이터·처음 조언·지금 진단 의견·이전 대화를 기억합니다</span></div>
      <div class="ai-chat" id="ac-log" style="margin-top:10px;max-height:360px">${(R.ai_chat || []).map((t, i) => `<div class="me">${esc(t.q)}</div><div class="bot">${esc(t.reply)}${t.diagnosis ? `<details style="margin-top:6px"><summary class="small">수정안 보기</summary><div style="margin-top:4px">${esc(t.diagnosis)}</div></details>${editable ? `<button class="btn sm" data-acu="${i}" style="margin-top:6px">이 수정안을 ③에 넣기</button>` : ""}` : ""}${(t.form_rows || []).length ? `<div class="small" style="margin-top:6px">${t.form_rows.map((x) => `📋 ${esc(x.title || "표 " + x.table)}: ${esc(x.row.join(" | "))}`).join("<br>")}</div>${editable && R.form_tables?.length ? `<button class="btn sm" data-acf="${i}" style="margin-top:6px">양식 표에 넣기</button>` : ""}` : ""}</div>`).join("") || `<p class="small muted">예: "볼륨 사용률 얘기를 더 구체적으로 써 줘", "왜 위험으로 봤어?", "고객이 읽기 쉽게 3줄로 줄여 줘"${R.form_tables?.length ? `, "점검 이력에 12월 5일, 담당자 홍길동, 정기점검 기록해 줘"` : ""}</p>`}</div>
      ${editable ? `<div class="row" style="margin-top:8px;gap:8px;align-items:flex-end"><textarea id="ac-in" rows="2" style="flex:1;min-height:52px" placeholder="AI 에게 질문하거나 고칠 점을 말하세요 (Ctrl+Enter 로 보내기)"></textarea><button class="btn primary" id="ac-go">보내기</button></div>` : ""}</div>` : ""}

    ${formFillCard(R, editable)}
    ${histCard(R)}

    ${R.report_type === "workplan" && editable ? '<div class="card" style="margin-top:16px" id="planbox"></div><div class="row" style="margin-top:8px"><button class="btn right" id="plan-save">작업 계획 저장</button></div>' : ""}

    <div class="card" style="margin-top:16px" id="sec-5"><h3>⑤ 육안 점검 최종 선택 · 엔지니어 최종 Comment <span class="chip critical">필수</span></h3>
      ${R.status === "draft" ? '<div class="muted">보고서(검토본)를 먼저 생성하면 최종 확정 단계가 열립니다.</div>' : `
      ${nAuto() ? `<div class="hint-box" style="margin-bottom:10px">${I.info} 로그에서 이상이 보인 항목 ${nAuto()}개를 '비정상'으로 미리 표시했습니다. 현장에서 직접 확인하고, 맞지 않으면 바꿔 주세요. (최종 판단은 엔지니어가 합니다)</div>` : ""}
      ${R.equipments.length > 3 ? `<div class="vis-nav" id="vis-nav"><span class="small muted">장비 ${R.equipments.length}대 · ◀ ▶ 버튼, 표를 옆으로 끌기, 아래 막대로 넘기거나 장비를 눌러 이동</span>${R.equipments.map((e) => `<button class="btn sm" data-visgo="${e.id}">#${e.seq} ${esc(e.name)} <span class="vis-cnt" data-viscnt="${e.id}"></span></button>`).join("")}</div>` : ""}
      <div class="vis-box" id="vis-box"><button type="button" class="vis-arrow l" data-visstep="-1" aria-label="이전 장비 보기" hidden>◀</button><button type="button" class="vis-arrow r" data-visstep="1" aria-label="다음 장비 보기" hidden>▶</button><span class="vis-pos" id="vis-pos" hidden></span>
      <div class="vis-wrap" id="vis-wrap" tabindex="0" aria-label="육안 점검 표 (좌우 화살표 키로 넘기기)"><table class="vis ${R.equipments.length > 3 ? "many" : ""}"><thead><tr><th>점검 항목</th>${R.equipments.map((e) => `<th data-visth="${e.id}">#${e.seq} ${esc(e.name)}${editable ? `<div style="margin-top:4px"><button class="btn sm allok" data-allok="${e.id}">✓ 전체 정상</button></div>` : ""}</th>`).join("")}</tr></thead>
      <tbody>${C.visual_items.map(([k, l]) => `<tr><td>${esc(l)}</td>${R.equipments.map((e) => `<td><div class="vis-cell"><div class="seg">${C.visual_choices.map((c) => `<button data-eq="${e.id}" data-k="${k}" data-v="${c}" class="${(vis[e.id] || {})[k] === c ? "on" : ""}" ${editable ? "" : "disabled"}>${c}</button>`).join("")}</div>${(auto[e.id] || {})[k] ? `<span class="small auto-note" title="로그 자동 · ${esc(auto[e.id][k])}">로그 자동 · ${esc(String(auto[e.id][k]))}</span>` : ""}</div></td>`).join("")}</tr>`).join("")}</tbody></table></div></div>
      <label class="f">엔지니어 최종 Comment <span class="req">*</span></label><textarea id="final" ${editable ? "" : "readonly"} placeholder="점검/작업 결과를 정리하는 최종 의견을 입력하세요.">${esc(R.final_comment)}</textarea>
      ${R.missing.length ? `<div class="missing" style="margin-top:10px">완료 전 필요한 항목: ${R.missing.map(esc).join(" · ")}</div>` : '<div class="ok-box" style="margin-top:10px">모든 필수 항목이 입력되었습니다.</div>'}
      ${editable ? `<div class="row" style="margin-top:12px"><button class="btn primary right" id="fin-btn">${I.ok} 최종 확정 · 최종본 생성</button></div>` : ""}`}
    </div>

    `;
    bind();
  };
  const reload = async (msg, ign) => {
    const before = JSON.parse(JSON.stringify(auto)); R = await api("reports/" + id); Object.assign(vis, R.visual_inspection || {}); fillAuto();
    if (ign) { let n = 0; R.equipments.forEach((e) => { const b = before[e.id] || {}, a = auto[e.id] || {}, x = vis[e.id] = vis[e.id] || {}; // 무시 설정에 따라 관련 육안 점검도 바꿈
      Object.keys(b).forEach((k) => { if (!a[k] && x[k] === "비정상") { x[k] = "정상"; n++; } }); Object.keys(a).forEach((k) => { if (!b[k] && x[k] === "정상") { x[k] = "비정상"; n++; } }); });
      if (n) msg += ` 관련 육안 점검 ${n}개 항목도 바꿨습니다.`; }
    draw(); animate(v); if (msg) toast(msg, "ok");
  };
  const bind = () => {
    $("#reopen-r") && ($("#reopen-r").onclick = () => {
      const m = modal(`<h3>정정본 만들기</h3><p class="small">최종 확정된 보고서를 다시 엽니다. 지금 파일은 "이전 판"으로 보관되고, 번호에 <b>-R${(R.revision || 0) + 1}</b>이 붙습니다. 고친 뒤 다시 최종 확정하고 메일을 보내면 제목에 "정정본"이 표시됩니다.</p>
        <label class="f" for="rv-why">정정 사유 <span class="req">*</span></label><textarea id="rv-why" rows="3" placeholder="예: 2번 장비 디스크 용량 수치 오기 수정"></textarea>
        <p class="small muted">사유는 고객 메일에도 함께 나갑니다.</p>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="rv-go">정정본 만들기</button></div>`);
      $("#rv-go", m).onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/reopen`, { method: "POST", body: { reason: $("#rv-why", m).value } }); m.remove(); await reload("정정본으로 다시 열었습니다. 고친 뒤 최종 확정하세요."); });
    });
    $("#del-r") && ($("#del-r").onclick = async () => { if (await confirmBox("보고서와 생성된 파일을 삭제할까요?")) { try { await api("reports/" + id, { method: "DELETE" }); toast("삭제되었습니다.", "ok"); location.hash = "#/reports"; } catch (e) { toast(e.message, "err"); } } });
    $("#edit-meta") && ($("#edit-meta").onclick = () => editReportMeta(R, reload));
    $("#ai-btn") && ($("#ai-btn").onclick = (e) => busy(e.target, async () => {
      const b = e.target, t0 = Date.now(), tick = setInterval(() => { b.innerHTML = `<span class="spin"></span> AI 진단 중… ${Math.floor((Date.now() - t0) / 1000)}초`; }, 500);
      let r; try { r = await api(`reports/${id}/ai-advice`, { method: "POST", body: { notes: $("#ai-notes").value, replace_diagnosis: true } }); } finally { clearInterval(tick); }
      if (r.ai_note) toast(r.ai_note); await reload(`AI 조언이 도착했습니다 (${r.ai_seconds ?? "?"}초). 검토 후 확정해 주세요.`);
    }));
    $("#ac-go") && ($("#ac-go").onclick = (e) => busy(e.target, async () => {
      const q = $("#ac-in").value.trim(); if (!q) throw new Error("AI 에게 할 말을 적어 주세요.");
      if ($("#diag") && $("#diag").value !== (R.diagnosis || "")) await saveDiag(); // 엔지니어가 고친 최신 의견을 AI 가 보도록 먼저 저장
      e.target.innerHTML = '<span class="spin"></span> 생각 중…';
      const r = await api(`reports/${id}/ai-chat`, { method: "POST", body: { message: q } }); R.ai_chat = r.chat; $("#ac-in").value = ""; await reload();
      const l = $("#ac-log"); if (l) l.scrollTop = l.scrollHeight;
    }));
    $("#ac-in") && $("#ac-in").addEventListener("keydown", (e) => { if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $("#ac-go").click(); } });
    { const l = $("#ac-log"); if (l) l.scrollTop = l.scrollHeight; }
    const fxSave = async () => { const extra = { _in: {}, _eq: {} }; $$("[data-fx]", v).forEach((t) => { extra[t.dataset.fx] = { rows: t.value.split("\n").map((l) => l.trim()).filter(Boolean).map((l) => l.split("|").map((c) => c.trim())) }; });
      $$("[data-fin]", v).forEach((t) => { if (t.dataset.eq) (extra._eq[t.dataset.eq] = extra._eq[t.dataset.eq] || {})[t.dataset.fin] = t.value.trim(); else extra._in[t.dataset.fin] = t.value.trim(); });
      const r = await api(`reports/${id}/form-extra`, { method: "PUT", body: { extra } }); R.form_tables = r.form_tables; R.form_inputs = r.form_inputs; R.form_carried = ""; const n = $("#fx-carried"); if (n) n.hidden = true; $$("[data-fin]", v).forEach((t) => t.classList.toggle("fx-new", !t.value.trim())); return r; };
    const logReset = (undo) => async (e) => {
      if (!(await confirmBox(undo ? "초기화를 되돌릴까요? 이 초기화로 넘긴 로그를 다시 '이번 점검' 로그로 씁니다." : "로그를 초기화할까요?\n\n· 이 고객 모든 장비의 로그·성능 파일을 지우지 않고 '지난 점검'으로 보관합니다.\n· 다음 보고서는 새로 넣은 로그만 자동으로 씁니다. (3단계에서 지난 점검 로그를 직접 고를 수도 있습니다)\n· 이 보고서 내용은 바뀌지 않습니다."))) return;
      await busy(e.target, async () => { await api(`reports/${id}/log-reset`, { method: "POST", body: { undo } }); await reload(undo ? "되돌렸습니다." : "로그를 초기화했습니다. 다음 점검 로그를 새로 넣어 주세요."); });
    };
    $("#r-reset") && ($("#r-reset").onclick = logReset(false)); $("#r-reset-undo") && ($("#r-reset-undo").onclick = logReset(true));
    $$("#fx-save, #fx-save2", v).forEach((bt) => bt.onclick = (e) => busy(e.target, async () => { await fxSave(); toast("저장했습니다. [보고서 생성]을 다시 누르면 고객 전용 양식 파일에 들어갑니다.", "ok"); }));
    $$("[data-acf]", v).forEach((b) => b.onclick = () => busy(b, async () => {
      for (const x of R.ai_chat[+b.dataset.acf].form_rows || []) { const ta = $(`[data-fx="${x.table}"]`, v); if (ta) ta.value = (ta.value.trim() ? ta.value.trim() + "\n" : "") + x.row.join(" | "); }
      await fxSave(); const c = $("[data-fx]", v); c && c.scrollIntoView({ block: "center" }); toast("양식 표에 넣고 저장했습니다. [보고서 생성]을 다시 누르면 파일에 들어갑니다.", "ok");
    }));
    $$("[data-acu]", v).forEach((b) => b.onclick = () => { const t = R.ai_chat[+b.dataset.acu]; $("#diag").value = t.diagnosis; if ($("#diag-ok")) $("#diag-ok").checked = false; $("#diag").scrollIntoView({ block: "center" }); toast("수정안을 ③에 넣었습니다. 검토하고 [저장]·확인란 체크로 확정하세요.", "ok"); });
    const saveDiag = () => api(`reports/${id}/diagnosis`, { method: "PUT", body: { diagnosis: $("#diag").value, reviewed: $("#diag-ok").checked } });
    $("#diag-save") && ($("#diag-save").onclick = (e) => busy(e.target, async () => { await saveDiag(); await reload("저장되었습니다."); }));
    dxMount($("#diag"), $("#diag") && !$("#diag").readOnly); // ③ 진단 의견: 문서형 편집기
    histCardLoad(R, !!$("#diag") && !$("#diag").readOnly, reload); // 점검 이력 카드 (문서에 들어갈 표)
    $$("[data-flowgo]", v).forEach((b) => b.onclick = () => { const t = document.getElementById(b.dataset.flowgo); if (!t) return; t.scrollIntoView({ behavior: "smooth", block: "start" }); t.classList.add("sec-flash"); setTimeout(() => t.classList.remove("sec-flash"), 1600); });
    $("#step-back") && ($("#step-back").onclick = async (e) => {
      const toGen = R.status === "review";
      if (!(await confirmBox(toGen ? "④ 보고서 생성 전 단계로 돌아갈까요?\n\n진단 의견, 육안 점검, 최종 Comment 등 입력한 값은 그대로 남습니다. 지금 검토본 파일도 남아 있다가, [④ 보고서 생성]을 다시 누르면 새 검토본으로 바뀝니다." : "③ 진단 의견 검토 단계로 돌아갈까요?\n\n진단 의견 글은 그대로 남고 '검토 확정' 체크만 풀립니다. 고친 뒤 다시 확정하면 됩니다.", "이전 단계로"))) return;
      busy(e.target, async () => { const r = await api(`reports/${id}/step-back`, { method: "POST", body: {} }); await reload(r.stepped === "generate" ? "④ 보고서 생성 전 단계로 돌아왔습니다. 입력한 값은 그대로입니다." : "③ 진단 의견 검토 단계로 돌아왔습니다. 입력한 값은 그대로입니다."); const t = document.getElementById("sec-3"); t && t.scrollIntoView({ behavior: "smooth", block: "start" }); });
    });
    $("#gen-btn") && ($("#gen-btn").onclick = (e) => busy(e.target, async () => {
      if (!$("#diag-ok").checked) throw new Error("진단 의견 검토 확인란을 체크하세요.");
      await saveDiag(); const g = await api(`reports/${id}/generate`, { method: "POST" }); await reload("검토본 PPT·엑셀·PDF가 생성되었습니다. 육안점검과 최종 Comment로 마무리하세요."); toastWarnings(g);
    }));
    $("#svc-save") && ($("#svc-save").onclick = (e) => busy(e.target, async () => {
      const svc = {}; $$("[data-svc]", v).forEach((t) => { const [c, k] = t.dataset.svc.split("."); (svc[c] = svc[c] || {})[k] = t.value.trim(); });
      const plan = Object.assign({}, R.plan || {}, { service: svc }); await api(`reports/${id}/plan`, { method: "PUT", body: { plan } }); R.plan = plan;
      toast("서비스 작업 내역을 저장했습니다. 보고서를 다시 생성하면 반영됩니다.", "ok");
    }));
    if ($("#planbox")) { planEditor($("#planbox"), R.plan); $("#plan-save").onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/plan`, { method: "PUT", body: { plan: R.plan } }); toast("저장되었습니다. 보고서를 다시 생성하면 반영됩니다.", "ok"); }); }
    // 장비가 많을 때: 장비별 입력 개수 표시, 누르면 그 장비 열로 이동 (첫 열 '점검 항목'은 고정)
    const visCnt = () => $$("[data-viscnt]", v).forEach((c) => { const id = c.dataset.viscnt, n = C.visual_items.filter(([k]) => (vis[id] || {})[k]).length; c.textContent = `${n}/${C.visual_items.length}`; c.classList.toggle("done", n === C.visual_items.length); });
    $$("[data-visgo]", v).forEach((b) => b.onclick = () => { const w = $("#vis-wrap"), th = $(`[data-visth="${b.dataset.visgo}"]`, v), first = $("table.vis th", v);
      if (w && th) w.scrollTo({ left: th.offsetLeft - first.offsetWidth - 8, behavior: "smooth" }); th && th.classList.remove("flash-col"); void th?.offsetWidth; th && th.classList.add("flash-col"); });
    visCnt();
    // 옆으로 넘기기: ◀ ▶ 버튼(장비 한 칸씩), 마우스로 끌기, 키보드 ← →, 지금 보는 장비 번호 표시
    const vw = $("#vis-wrap", v);
    if (vw) {
            const ths = $$("[data-visth]", v), first = $("table.vis th", v);
      const upd = () => {
        const over = vw.scrollWidth > vw.clientWidth + 2, x = vw.scrollLeft, max = vw.scrollWidth - vw.clientWidth;
        $$("[data-visstep]", v).forEach((b) => { b.hidden = !over; b.disabled = +b.dataset.visstep < 0 ? x <= 2 : x >= max - 2; });
        vw.classList.toggle("sh-l", over && x > 2); vw.classList.toggle("sh-r", over && x < max - 2);
        const pos = $("#vis-pos", v); pos.hidden = !over;
        if (over) { const l = x + first.offsetWidth, r = x + vw.clientWidth, seen = ths.map((t, i) => [i, t]).filter(([, t]) => t.offsetLeft + t.offsetWidth / 2 >= l && t.offsetLeft + t.offsetWidth / 2 <= r).map(([i]) => i + 1);
          pos.textContent = seen.length ? `${seen[0]}${seen.length > 1 ? "–" + seen[seen.length - 1] : ""} / ${ths.length}대 보는 중` : ""; }
      };
      const step = (d) => { const x = vw.scrollLeft, at = ths.map((t) => t.offsetLeft - first.offsetWidth), t = d > 0 ? at.find((o) => o > x + 4) : [...at].reverse().find((o) => o < x - 4);
        vw.scrollTo({ left: t == null ? (d > 0 ? vw.scrollWidth : 0) : Math.max(0, t), behavior: "smooth" }); };
      $$("[data-visstep]", v).forEach((b) => b.onclick = () => step(+b.dataset.visstep));
      vw.addEventListener("scroll", upd, { passive: true }); window.addEventListener("resize", upd); upd();
      vw.addEventListener("keydown", (e) => { if (e.target !== vw) return; if (e.key === "ArrowRight" || e.key === "ArrowLeft") { e.preventDefault(); step(e.key === "ArrowRight" ? 1 : -1); } });
      // 마우스로 끌어서 넘기기 (버튼을 누를 때는 끌기로 보지 않음)
      let drag = null;
      vw.addEventListener("pointerdown", (e) => { if (e.pointerType !== "mouse" || e.button !== 0 || vw.scrollWidth <= vw.clientWidth) return; drag = { x: e.clientX, l: vw.scrollLeft, moved: false }; });
      vw.addEventListener("pointermove", (e) => { if (!drag) return; const dx = e.clientX - drag.x; if (!drag.moved && Math.abs(dx) < 6) return;
        if (!drag.moved) { drag.moved = true; vw.classList.add("dragging"); try { vw.setPointerCapture(e.pointerId); } catch (_) {} }
        vw.scrollLeft = drag.l - dx; });
      const end = () => { if (drag && drag.moved) { vw.classList.remove("dragging"); const stop = (ev) => { ev.stopPropagation(); ev.preventDefault(); }; vw.addEventListener("click", stop, { capture: true, once: true }); setTimeout(() => vw.removeEventListener("click", stop, true), 0); } drag = null; };
      vw.addEventListener("pointerup", end); vw.addEventListener("pointercancel", end);
      // 세로 휠을 돌려도, Shift+휠로 옆으로 넘기기
      vw.addEventListener("wheel", (e) => { if (e.shiftKey && !e.deltaX && vw.scrollWidth > vw.clientWidth) { e.preventDefault(); vw.scrollLeft += e.deltaY; } }, { passive: false });
    }
    if (!can("report.edit") || R.locked || ["completed", "sent"].includes(R.status)) $$(".seg button[data-eq], [data-allok]", v).forEach((b) => b.disabled = true);
    $$(".seg button[data-eq]", v).forEach((b) => b.onclick = () => {
      (vis[b.dataset.eq] = vis[b.dataset.eq] || {})[b.dataset.k] = b.dataset.v;
      $$(`.seg button[data-eq="${b.dataset.eq}"][data-k="${b.dataset.k}"]`, v).forEach((x) => x.classList.toggle("on", x === b)); visCnt();
    });
    $$("[data-allok]", v).forEach((b) => b.onclick = () => { const e = b.dataset.allok; vis[e] = vis[e] || {}; C.visual_items.forEach(([k]) => { if (!vis[e][k]) vis[e][k] = "정상"; });
      $$(`.seg button[data-eq="${e}"]`, v).forEach((x) => x.classList.toggle("on", vis[e][x.dataset.k] === x.dataset.v)); visCnt(); });
    $("#fin-btn") && ($("#fin-btn").onclick = (e) => busy(e.target, async () => {
      const f = await api(`reports/${id}/finalize`, { method: "PUT", body: { visual_inspection: vis, final_comment: $("#final").value } });
      await reload(f.approval?.pending && !f.approval.can_approve ? "최종본이 완성되었습니다. 위험 판정이라 팀장 승인 뒤에 보낼 수 있습니다." : "최종본이 완성되었습니다!"); confetti(); toastWarnings(f);
      if (f.sign?.required && f.sign.status !== "done" && can("report.send") && !(f.approval?.pending && !f.approval.can_approve)) {
        if (await confirmBox("고객 서명을 받아야 하는 보고서입니다.\n지금 운영담당자에게 서명 요청 메일을 보낼까요?\n\n· 현장에서 바로 받거나 종이 서명본을 올리려면 [나중에]를 누르고 ⑥ 카드에서 고르세요.", "서명 요청", "나중에")) signRequestDialog(R, reload);
      }
      // 최종 확정할 때 로그 초기화를 한 번 권함 ([아니요]면 보고서 화면의 [🔄 로그 초기화] 버튼은 그대로)
      if (!f.log_reset && f.can_log_reset && await confirmBox("최종본을 만들었습니다. 이 고객의 로그도 초기화할까요?\n\n· 모든 장비의 로그·성능 파일을 지우지 않고 '지난 점검'으로 보관합니다.\n· 다음 보고서는 새로 넣은 로그로 시작합니다.\n· 나중에 [되돌리기]로 취소할 수 있습니다.", "초기화", "아니요")) {
        await api(`reports/${id}/log-reset`, { method: "POST", body: {} }); await reload("로그를 초기화했습니다. 다음 점검 로그를 새로 넣어 주세요.");
      }
    }));
    $("#send-btn") && ($("#send-btn").onclick = () => sendMail(R, reload, !!R.sign?.required && R.sign.status !== "done"));
    bindSign(R, reload);
    $("#inc-edit") && ($("#inc-edit").onclick = () => incDialog(R, reload));
    vendorBind(R, reload);
    $("#sheet-open") && ($("#sheet-open").onclick = () => sheetDialog(null, R, { reload }));
    if (S.pendingScan && S.pendingScan.id === R.id) { const f = S.pendingScan.file; S.pendingScan = null; if ($("#sg-paper")) signPaperDialog(R, reload, f); else toast("이 보고서는 지금 종이 서명본을 올릴 수 없는 상태입니다.", "err"); }
    $("#sheet-up") && ($("#sheet-up").onchange = (e) => busy(e.target.parentElement, async () => {
      const f = e.target.files[0]; e.target.value = ""; if (!f) return; const fd = new FormData(); fd.append("file", f);
      await api(`reports/${id}/sheet-scan`, { method: "POST", form: fd }); await reload("현장 점검표 스캔을 이 보고서에 붙였습니다.");
    }));
    $$("[data-sheetrep]", v).forEach((i) => i.onchange = async () => { const f = i.files[0]; i.value = ""; if (!f) return; const fd = new FormData(); fd.append("file", f); try { await api(`reports/${id}/files/${i.dataset.sheetrep}/replace`, { method: "POST", form: fd }); await reload("스캔 파일을 교체했습니다."); } catch (e) { toast(e.message, "err"); } });
    $$("[data-sheetdet]", v).forEach((b) => b.onclick = async () => { if (!(await confirmBox("이 스캔을 보고서에서 뗄까요? 파일은 지워지지 않고 고객 화면의 [스캔 파일]에 남아, 다른 보고서에 다시 연결할 수 있습니다.", "떼기"))) return; busy(b, async () => { await api(`reports/${id}/files/${b.dataset.sheetdet}/detach`, { method: "POST", body: {} }); await reload("보고서에서 뗐습니다. 고객 화면의 [스캔 파일]에 있습니다."); }); });
    $$("[data-asform]", v).forEach((x) => x.onclick = () => asFormDialog(R, +x.dataset.asform));
    $$("[data-scanread]", v).forEach((x) => x.onclick = () => scanReadDialog(R, +x.dataset.scanread, reload));
    $("#scan-link") && ($("#scan-link").onclick = () => scanDialog({ id: R.customer_id, name: R.customer_name }, { report: R, done: reload }));
    $$("[data-sheetdel]", v).forEach((b) => b.onclick = () => busy(b, async () => {
      if (!await confirmBox("이 현장 점검표 스캔을 지울까요?", "지우기")) return;
      await api(`reports/${id}/files/${b.dataset.sheetdel}`, { method: "DELETE" }); await reload("지웠습니다.");
    }));
    $("#appr-btn") && ($("#appr-btn").onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/approve`, { method: "POST", body: {} }); await reload("승인했습니다. 이제 고객에게 보낼 수 있습니다."); }));
    $$("[data-pv]", v).forEach((a) => a.onclick = (ev) => { ev.preventDefault(); perfDetail(+a.dataset.pv); });
    bindIgnore(v, R, reload);
    $("#relog-btn") && ($("#relog-btn").onclick = (e) => busy(e.target, async () => { const r = await api(`reports/${id}/relog`, { method: "POST", body: {} }); await reload(r.relog_count ? `로그 ${r.relog_count}건으로 다시 분석했습니다. ② AI 진단 조언부터 이어서 하세요.` : "아직 쓸 수 있는 로그가 없습니다. 먼저 로그를 넣어 주세요."); }));
    $("#relog-up") && ($("#relog-up").onclick = () => sheetDialog(null, R, { reload, logsOnly: true }));
  };
  draw();
  if (S.openSheet === R.id) { const bl = !!S.openSheetBlank; S.openSheet = null; S.openSheetBlank = false; sheetDialog(null, R, { reload, blank: bl }); } // [점검 시작] › [현장용 출력부터]로 왔을 때
}

// 진단별 조치 방법 (NetApp KB·공식 문서 기준): 간단하면 단계, 복잡하면 문서 링크
function guideHtml(g) {
  if (!g) return "";
  return `<details class="kb-guide"><summary class="small">🛠 조치 방법 <span class="chip ${g.level === "simple" ? "normal" : "gray"}">${g.level === "simple" ? "직접 조치" : "공식 문서 참고"}</span></summary>
    ${g.steps.length ? `<ol class="small">${g.steps.map((s) => `<li>${esc(s)}</li>`).join("")}</ol>` : ""}
    ${g.refs.length ? `<div class="small kb-refs">${g.refs.map((r) => `<a href="${esc(r.url)}" target="_blank" rel="noopener noreferrer">📘 ${esc(r.title)}</a>`).join("")}</div>` : ""}</details>`;
}
/* ---------- 엔지니어 진단 의견: 문서형 편집기 ----------
   보고서에 담기는 글을 제목·소제목·번호·글머리·들여쓰기·표로 정리합니다. 저장은 글 그대로(api/inc/diag_doc.php 와 같은 규칙):
   # 제목 · ## 소제목 · 1. 번호 · - 글머리 · 앞 공백 2칸 = 한 단계 · | 칸 | 칸 | 표 · **굵게**
   예전 글([제목], ■ 소제목, - **강조**)도 같은 규칙으로 읽어 기호 없이 보여 줍니다. */
function dxParse(text) {
  const out = []; let tbl = null;
  const lvOf = (sp) => Math.min(3, Math.floor([...sp].reduce((n, ch) => n + (ch === "\t" ? 2 : 1), 0) / 2));
  const strip = (s) => s.replace(/\*\*(.+?)\*\*/g, "$1").replace(/`([^`]+)`/g, "$1").trim();
  const flush = () => { if (tbl) { out.push({ t: "table", rows: tbl }); tbl = null; } };
  String(text || "").replace(/\r\n?/g, "\n").split("\n").forEach((raw) => {
    const ln = raw.replace(/\s+$/, ""), tr = ln.trim(); let m;
    if (tr.length > 1 && tr[0] === "|" && tr.endsWith("|")) {
      const inner = tr.slice(1, -1); if (!tbl) tbl = [];
      if (!(/^[\s:\-|]+$/.test(inner) && inner.includes("-"))) tbl.push(inner.split("|").map((c) => strip(c)));
      return;
    }
    flush();
    if (tr === "") { if (out.length && out[out.length - 1].t !== "gap") out.push({ t: "gap" }); return; }
    if ((m = tr.match(/^(#{1,6})\s+(.+)$/))) return out.push({ t: m[1].length === 1 ? "h1" : "h2", text: strip(m[2]) });
    if ((m = tr.match(/^\[([^\[\]]{1,60})\]$/))) return out.push({ t: "h1", text: m[1].trim() });
    if ((m = tr.match(/^[■▶◆]\s*(.+)$/))) return out.push({ t: "h2", text: strip(m[1]) });
    if ((m = tr.match(/^\*\*([^*]+)\*\*\s*:?$/))) return out.push({ t: "h2", text: m[1].trim() });
    if ((m = ln.match(/^([ \t]*)(\d{1,3})[.)]\s+(.+)$/))) return out.push({ t: "ol", lv: lvOf(m[1]), n: +m[2], text: m[3].trim() });
    if ((m = ln.match(/^([ \t]*)(?:[-•·∙▪◦]|\*(?!\*))\s+(.+)$/))) return out.push({ t: "ul", lv: lvOf(m[1]), text: m[2].trim() });
    out.push({ t: "p", lv: lvOf(ln.match(/^[ \t]*/)[0]), text: tr });
  });
  flush();
  while (out.length && out[out.length - 1].t === "gap") out.pop();
  return out;
}
function dxInline(s) { return esc(String(s).replace(/`([^`]+)`/g, "$1")).replace(/\*\*(.+?)\*\*/g, "<b>$1</b>").replace(/\*\*/g, ""); }
function dxHtml(text) {
  const out = []; let stack = [];
  const str = (l) => `<${l.tag}${l.tag === "ol" && l.start > 1 ? ` start="${l.start}"` : ""}>${l.items.map((it) => `<li>${it.html}${it.kids.map(str).join("")}</li>`).join("")}</${l.tag}>`;
  dxParse(text).forEach((b) => {
    if (b.t === "ol" || b.t === "ul") {
      const L = Math.min(b.lv, stack.length); stack.length = Math.min(stack.length, L + 1);
      let list = stack[L];
      if (!list || list.tag !== b.t) {
        list = { tag: b.t, start: b.n || 1, items: [] };
        if (L === 0) out.push(list); else { const up = stack[L - 1].items; up[up.length - 1].kids.push(list); }
        stack[L] = list; stack.length = L + 1;
      }
      list.items.push({ html: dxInline(b.text) || "<br>", kids: [] }); return;
    }
    stack = [];
    if (b.t === "h1") out.push(`<h3>${dxInline(b.text)}</h3>`);
    else if (b.t === "h2") out.push(`<h4>${dxInline(b.text)}</h4>`);
    else if (b.t === "p") out.push(`<p${b.lv ? ` data-lv="${b.lv}"` : ""}>${dxInline(b.text)}</p>`);
    else if (b.t === "table" && b.rows.length) { const n = Math.max(...b.rows.map((r) => r.length)); out.push(`<table><tbody>${b.rows.map((r, i) => `<tr>${Array.from({ length: n }, (_, k) => `<${i ? "td" : "th"}>${esc(r[k] || "") || "<br>"}</${i ? "td" : "th"}>`).join("")}</tr>`).join("")}</tbody></table>`); }
  });
  return out.map((x) => typeof x === "string" ? x : str(x)).join("");
}
/* 편집기 안의 문서 → 저장할 글 */
function dxText(root) {
  const out = [], BLOCK = "p,div,ul,ol,table,h1,h2,h3,h4,h5,h6,blockquote";
  const blank = () => { if (out.length && out[out.length - 1] !== "") out.push(""); };
  const inl = (n) => { let s = ""; n.childNodes.forEach((c) => {
    if (c.nodeType === 3) s += c.nodeValue.replace(/\u00a0/g, " ").replace(/\s*\n\s*/g, " ");
    else if (c.nodeType === 1) { const t = c.tagName; if (t === "BR") s += "\n"; else if (t === "UL" || t === "OL" || t === "TABLE") return; else {
      const x = inl(c), bold = t === "B" || t === "STRONG" || c.style.fontWeight === "bold" || +c.style.fontWeight >= 600;
      s += bold && x.trim() ? x.replace(/^(\s*)([\s\S]*?)(\s*)$/, (m0, a, mid, z) => a + "**" + mid.replace(/\*\*/g, "") + "**" + z) : x; } }
  }); return s.replace(/\*\*\*\*/g, ""); };
  const one = (s) => s.replace(/\n+/g, " ").replace(/\s{2,}/g, " ").trim();
  const list = (el, lv) => { let n = el.tagName === "OL" ? (+el.getAttribute("start") || 1) : 0;
    [...el.children].forEach((li) => {
      if (li.tagName === "UL" || li.tagName === "OL") return list(li, lv + 1);
      const t = one(inl(li)); if (t) out.push("  ".repeat(Math.min(lv, 3)) + (el.tagName === "OL" ? n++ + ". " : "- ") + t);
      [...li.children].forEach((c) => { if (c.tagName === "UL" || c.tagName === "OL") list(c, lv + 1); });
    }); };
  const table = (el) => { const rows = [...el.rows].map((r) => [...r.cells].map((c) => one(inl(c)).replace(/\|/g, "/").replace(/\*\*/g, ""))).filter((r, i) => r.length && (i === 0 || r.some((c) => c))); // 빈 줄은 저장하지 않음
    if (!rows.length || !rows.some((r) => r.some((c) => c))) return; blank();
    rows.forEach((r, i) => { out.push("| " + r.join(" | ") + " |"); if (i === 0) out.push("|" + r.map(() => " --- ").join("|") + "|"); }); out.push(""); };
  const walk = (el, lv) => el.childNodes.forEach((c) => {
    if (c.nodeType === 3) { const t = c.nodeValue.replace(/\u00a0/g, " ").trim(); if (t) out.push("  ".repeat(lv) + t); return; }
    if (c.nodeType !== 1) return; const t = c.tagName;
    if (/^H[1-6]$/.test(t)) { const x = one(inl(c)).replace(/\*\*/g, ""); if (x) { blank(); out.push((+t[1] <= 3 ? "# " : "## ") + x); } }
    else if (t === "UL" || t === "OL") list(c, lv);
    else if (t === "TABLE") table(c);
    else if (t === "BLOCKQUOTE") walk(c, Math.min(lv + 1, 3));
    else if (t === "BR") blank();
    else { const dl = Math.min(3, lv + (+c.dataset.lv || 0));
      if (c.querySelector(BLOCK)) return walk(c, dl);
      const x = inl(c); if (!x.trim()) return blank();
      x.split("\n").forEach((l) => { if (l.trim()) out.push("  ".repeat(dl) + l.trim()); }); }
  });
  walk(root, 0);
  while (out.length && out[out.length - 1] === "") out.pop();
  return out.join("\n");
}
/* textarea(#diag) 를 문서형 편집기로. 값은 계속 textarea 가 갖고(저장·AI 대화가 그대로 씀), 편집기와 서로 맞춥니다 */
function dxMount(ta, editable) {
  if (!ta) return;
  const wrap = document.createElement("div"); wrap.className = "dx" + (S.dxWide ? " wide" : "");
  const B = (k, label, title) => `<button type="button" class="dx-b" data-dx="${k}" title="${title}">${label}</button>`;
  wrap.innerHTML = (editable ? `<div class="dx-bar" role="toolbar" aria-label="진단 의견 서식">
    ${B("h1", "제목", "이 줄을 큰 제목으로")}${B("h2", "소제목", "이 줄을 소제목으로")}${B("p", "본문", "이 줄을 보통 글로")}<span class="dx-sep"></span>
    ${B("b", "<b>가</b>", "고른 글을 굵게 (Ctrl+B)")}${B("ol", "1. 번호", "번호 항목")}${B("ul", "• 글머리", "글머리 항목")}${B("in", "들여쓰기", "한 단계 안으로 (Tab)")}${B("out", "내어쓰기", "한 단계 밖으로 (Shift+Tab)")}<span class="dx-sep"></span>
    ${B("tbl", "▦ 표", "3칸 3줄 표 넣기 (첫 줄이 머리줄)")}<span class="dx-tb" hidden>${B("r+", "줄 추가", "아래에 줄 추가")}${B("c+", "칸 추가", "오른쪽에 칸 추가")}${B("r-", "줄 삭제", "이 줄 삭제")}${B("c-", "칸 삭제", "이 칸(열) 삭제")}</span>
    <span class="grow"></span>${B("raw", "기호로 편집", "서식 기호(#, -, |)가 보이는 글로 직접 고칩니다")}${B("wide", S.dxWide ? "⤡ 좁게" : "⤢ 넓게", "편집 칸을 화면 너비로 넓히거나 되돌립니다")}</div>` : "")
    + `<div class="dx-ed" ${editable ? 'contenteditable="true"' : ""} role="textbox" aria-multiline="true" aria-label="엔지니어 진단 의견" data-ph="${esc(ta.getAttribute("placeholder") || "")}"></div>`;
  ta.after(wrap); wrap.append(ta); ta.classList.add("dx-raw"); ta.hidden = true;
  const ed = $(".dx-ed", wrap), desc = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, "value");
  const render = () => { ed.innerHTML = dxHtml(desc.get.call(ta)); };
  const sync = () => { desc.set.call(ta, dxText(ed)); if (!ed.textContent.trim() && !ed.querySelector("table")) ed.innerHTML = ""; };
  Object.defineProperty(ta, "value", { configurable: true, get() { return desc.get.call(ta); }, set(v) { desc.set.call(ta, v); render(); } }); // 다른 곳에서 값을 넣으면(AI 수정안 넣기 등) 편집기도 함께 바뀜
  render();
  if (!editable) return;
  try { document.execCommand("defaultParagraphSeparator", false, "p"); } catch (e) { /* 옛 브라우저 */ }
  const cellAt = () => { let n = getSelection().anchorNode; while (n && n !== ed) { if (n.nodeType === 1 && (n.tagName === "TD" || n.tagName === "TH")) return n; n = n.parentNode; } return null; };
  const inLi = () => { let n = getSelection().anchorNode; while (n && n !== ed) { if (n.nodeType === 1 && n.tagName === "LI") return true; n = n.parentNode; } return false; };
  const caret = (el) => { const r = document.createRange(); r.selectNodeContents(el); r.collapse(true); const s = getSelection(); s.removeAllRanges(); s.addRange(r); };
  // 블록(표·붙여 넣은 여러 줄)은 지금 줄 아래에 넣습니다. 지금 줄이 비어 있으면 그 자리에 넣습니다
  const putBlocks = (html) => { const tmp = document.createElement("div"); tmp.innerHTML = html; const nodes = [...tmp.childNodes]; if (!nodes.length) return null;
    let ref = getSelection().anchorNode; if (!ref || !ed.contains(ref)) ref = null; while (ref && ref !== ed && ref.parentNode !== ed) ref = ref.parentNode; if (ref === ed) ref = null;
    if (ref && ref.nodeType === 3) { const p0 = document.createElement("p"); ref.replaceWith(p0); p0.append(ref); ref = p0; }
    if (ref && !ref.textContent.trim() && !ref.querySelector("table")) ref.replaceWith(...nodes); else if (ref) ref.after(...nodes); else ed.append(...nodes);
    return nodes; };
  const caretEnd = (el) => { const r = document.createRange(); r.selectNodeContents(el); r.collapse(false); const s0 = getSelection(); s0.removeAllRanges(); s0.addRange(r); };
  const tbState = () => { const tb = $(".dx-tb", wrap); if (tb) tb.hidden = !cellAt(); };
  const cmd = (k) => {
    const X = (c, v) => document.execCommand(c, false, v);
    if (k === "raw") { const raw = ta.hidden; if (raw) { ta.hidden = false; ed.hidden = true; } else { ta.hidden = true; ed.hidden = false; render(); }
      $$(".dx-b", wrap).forEach((b) => { if (b.dataset.dx !== "raw" && b.dataset.dx !== "wide") b.disabled = raw; }); $('[data-dx="raw"]', wrap).textContent = raw ? "문서로 보기" : "기호로 편집"; return; }
    if (k === "wide") { S.dxWide = !S.dxWide; wrap.classList.toggle("wide", S.dxWide); wrap.closest(".card").classList.toggle("dx-wide", S.dxWide); $('[data-dx="wide"]', wrap).textContent = S.dxWide ? "⤡ 좁게" : "⤢ 넓게"; return; }
    ed.focus();
    const cell = cellAt();
    if (k === "h1") X("formatBlock", "H3"); else if (k === "h2") X("formatBlock", "H4"); else if (k === "p") X("formatBlock", "P");
    else if (k === "b") X("bold"); else if (k === "ol") X("insertOrderedList"); else if (k === "ul") X("insertUnorderedList");
    else if (k === "in") X("indent"); else if (k === "out") X("outdent");
    else if (k === "tbl") { if (cell) return toast("표 안에는 표를 넣을 수 없습니다.", "err"); const ns = putBlocks(`<table><tbody><tr>${"<th><br></th>".repeat(3)}</tr>${`<tr>${"<td><br></td>".repeat(3)}</tr>`.repeat(2)}</tbody></table><p><br></p>`); caret(ns[0].rows[0].cells[0]); }
    else if (cell) { const tr = cell.parentNode, tb = cell.closest("table"), ri = tr.rowIndex, ci = cell.cellIndex, n = tr.cells.length;
      if (k === "r+") { const nr = tb.insertRow(ri + 1); for (let i = 0; i < n; i++) nr.insertCell().innerHTML = "<br>"; caret(nr.cells[ci]); }
      if (k === "c+") [...tb.rows].forEach((r) => { const c = document.createElement(r.rowIndex === 0 ? "th" : "td"); c.innerHTML = "<br>"; r.insertBefore(c, r.cells[ci + 1] || null); });
      if (k === "r-") { if (tb.rows.length > 1) { tb.deleteRow(ri); caret(tb.rows[Math.min(ri, tb.rows.length - 1)].cells[ci]); } else tb.remove(); }
      if (k === "c-") { if (n > 1) { [...tb.rows].forEach((r) => r.cells[ci] && r.deleteCell(ci)); caret(tr.cells[Math.min(ci, n - 2)]); } else tb.remove(); }
    }
    sync(); tbState();
  };
  $(".dx-bar", wrap).onmousedown = (e) => { if (e.target.closest(".dx-b")) e.preventDefault(); }; // 글에서 고른 자리를 잃지 않게
  $(".dx-bar", wrap).onclick = (e) => { const b = e.target.closest(".dx-b"); if (b && !b.disabled) cmd(b.dataset.dx); };
  ed.addEventListener("input", sync);
  ed.addEventListener("keyup", tbState); ed.addEventListener("mouseup", tbState);
  ed.addEventListener("keydown", (e) => {
    if (e.key !== "Tab") return; const cell = cellAt();
    if (cell) { e.preventDefault(); const all = [...cell.closest("table").querySelectorAll("th,td")], i = all.indexOf(cell) + (e.shiftKey ? -1 : 1);
      if (i >= all.length) { cmd("r+"); const tb = cell.closest("table"); caret(tb.rows[tb.rows.length - 1].cells[0]); } else if (i >= 0) caret(all[i]); return; }
    if (inLi()) { e.preventDefault(); cmd(e.shiftKey ? "out" : "in"); }
  });
  ed.addEventListener("paste", (e) => { e.preventDefault(); const t = (e.clipboardData || window.clipboardData).getData("text/plain"); if (!t) return;
    if (/\n/.test(t.trim()) && !cellAt()) { const ns = putBlocks(dxHtml(t)); if (ns) { caretEnd(ns[ns.length - 1]); sync(); } } else document.execCommand("insertText", false, t.replace(/\s*\n\s*/g, " ")); });
  ed.addEventListener("drop", (e) => e.preventDefault());
  if (S.dxWide) wrap.closest(".card").classList.add("dx-wide");
}
function eqCard(e, wide) {
  const a = e.analysis || { score: 0, status: "normal", findings: [], capacity: {} };
  const cap = a.capacity || {};
  return `<div class="card"><div class="row">${ring(a.score, a.status)}<div class="grow"><div class="small muted">System ${e.seq}</div><b style="font-size:15px">${esc(e.name)} · ${esc(e.model || "-")}</b>
    <div class="small muted">S/N ${esc(e.serial || "-")} · OS ${e.os_version ? esc(e.os_version) : '<span title="이 보고서에 쓴 로그에 NetApp Release 줄이 없습니다">로그에 없음</span>'}</div><div style="margin-top:4px">${chip(a.status, a.status_label)}</div></div></div>
    ${cap.total_gb ? `<div style="margin-top:12px"><div class="row small"><span>Data 용량</span><b class="right">${cap.pct}% · ${gb(cap.used_gb)} / ${gb(cap.total_gb)}</b></div><div class="bar"><i data-w="${cap.pct}" style="background:${cap.pct >= 95 ? "var(--red)" : cap.pct >= 85 ? "var(--amber)" : "var(--blue)"}"></i></div></div>` : '<div class="small muted" style="margin-top:12px">용량 데이터 없음 (로그 미연결)</div>'}
    ${wide && e.aggregates.length ? `<div class="grid g2" style="margin-top:12px">${e.aggregates.slice(0, 8).map((g) => `<div><div class="row small"><span class="mono">${esc(g.name)}</span><span class="right">${g.pct}%</span></div><div class="bar"><i data-w="${g.pct}" style="background:${g.pct >= 95 ? "var(--red)" : g.pct >= 85 ? "var(--amber)" : "var(--blue)"}"></i></div></div>`).join("")}</div>` : ""}
    ${eqInfo(e)}
    <div style="margin-top:12px">${a.findings.length ? a.findings.map((f, i) => `<div class="finding"><span class="sev ${f.severity}"></span><div class="grow"><b class="small">${esc(f.title)}</b><div class="small muted">${esc(f.recommendation)}</div>${guideHtml(f.guide)}</div>
        ${can("report.edit") && f.severity !== "info" ? `<button class="btn sm" data-ign="${e.id}:${i}" title="이 항목을 판정에서 빼기">무시</button>` : ""}</div>`).join("")
      : '<div class="ok-box">주요 이상 징후가 없습니다.</div>'}
    ${(a.ignored || []).length ? `<details style="margin-top:8px"><summary class="small muted" style="cursor:pointer">무시 설정 항목 ${a.ignored.length}건 (판정·점수에서 제외)</summary>${a.ignored.map((f) => `<div class="finding"><span class="sev info"></span><div class="grow"><span class="small ign">${esc(f.title)}</span>
        <div class="small muted">${f.ignored.all ? "모든 장비" : "이 장비"} · ${esc(f.ignored.reason || "사유 없음")}</div></div>${can("report.edit") ? `<button class="btn sm" data-unign="${f.ignored.id}">해제</button>` : ""}</div>`).join("")}</details>` : ""}</div></div>`;
}
// 진단 항목 '무시' 설정 → 이 장비의 이후·과거 보고서에 계속 반영 (모든 장비 공통은 관리자만)
function bindIgnore(v, R, reload) {
  $$("[data-ign]", v).forEach((b) => b.onclick = () => {
    const [eid, i] = b.dataset.ign.split(":").map(Number); const e = R.equipments.find((x) => x.id === eid); const f = e.analysis.findings[i];
    const m = modal(`<h3>진단 항목 무시 설정</h3><div class="finding"><span class="sev ${f.severity}"></span><div><b class="small">${esc(f.title)}</b><div class="small muted">${esc(f.category)} · ${esc(f.detail || "")}</div></div></div>
      <label class="f">적용 범위</label><label class="row small" style="gap:6px"><input type="radio" name="isc" value="eq" checked> 이 장비(${esc(e.name)})에만 — 이후 보고서와 다시 분석하는 과거 보고서에 계속 적용</label>
      ${can("user.manage") ? '<label class="row small" style="gap:6px;margin-top:4px"><input type="radio" name="isc" value="all"> 모든 장비 (관리자)</label>' : ""}
      <label class="f">사유</label><input type="text" id="irs" placeholder="예: 고객 요청으로 사용하지 않는 포트, 시험용 볼륨 등">
      <p class="small muted">수치가 달라져도(예: 사용률 91% → 93%) 같은 항목으로 보고 계속 뺍니다. [시스템 설정 › 무시 설정 항목]에서 언제든 해제할 수 있습니다.</p>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="igo">무시 설정</button></div>`);
    $("#igo", m).onclick = (ev) => busy(ev.target, async () => {
      const all = ($("[name=isc]:checked", m) || {}).value === "all";
      await api("ignore-rules", { method: "POST", body: { equipment_id: all ? null : eid, key: f.key, category: f.category, title: f.title, reason: $("#irs", m).value, report_id: R.id } });
      m.remove(); reload("무시 설정을 반영해 다시 분석했습니다. 보고서를 다시 생성하면 반영됩니다.", true);
    });
  });
  $$("[data-unign]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("무시 설정을 해제할까요? 다시 판정에 포함됩니다.")) { await api(`ignore-rules/${b.dataset.unign}?report_id=${R.id}`, { method: "DELETE" }); reload("무시 설정을 해제했습니다.", true); } });
}

// 서비스 코드별 보고서 구성 안내 · 작업 내역 입력 카드
const SEC_KO = { system: "용량·진단", util: "CPU·디스크·네트워크 사용률", checks: "점검 항목 결과표", visual: "육안 점검" };
function svcHint(codes, here) {
  const P = (S.catalog || {}).service_profile || {}; const cs = (codes || []).filter((c) => P[c]); const use = cs.length ? cs : ["PM"];
  const sec = [...new Set(use.flatMap((c) => P[c] ? P[c].sections : []))];
  const work = cs.filter((c) => P[c].fields.length);
  return `📄 보고서 구성: ${sec.map((x) => SEC_KO[x]).join(" · ") || "작업 내역"}${work.length ? ` + <b>서비스 작업 내역</b>(${work.join(", ")})${here ? "" : " — 보고서 상세 화면에서 입력"}` : ""}${cs.length ? "" : " (코드 미선택 = PM)"}`;
}
function svcCard(R, editable) {
  const P = (S.catalog || {}).service_profile || {}; const sv = (R.plan && R.plan.service) || {};
  const cs = (R.service_codes || []).filter((c) => P[c] && P[c].fields.length);
  if (!cs.length) return `<div class="small muted" style="margin-top:10px">${svcHint(R.service_codes)}</div>`;
  return `<div class="card" style="margin-top:16px"><h3>🛠 서비스 작업 내역 </h3><div class="small muted" style="margin:-6px 0 10px">${svcHint(R.service_codes, true)} · 적은 칸만 보고서에 들어갑니다</div>
    <div class="grid ${cs.length > 1 ? "g2" : ""}">${cs.map((c) => `<div><b>${esc(c)} · ${esc(P[c].label)}</b>${P[c].fields.map(([k, l, ph]) => `<label class="f">${esc(l)}</label>
      <textarea data-svc="${c}.${k}" rows="2" style="min-height:54px" placeholder="${esc(ph)}" ${editable ? "" : "readonly"}>${esc((sv[c] || {})[k] || "")}</textarea>`).join("")}</div>`).join("")}</div>
    ${editable ? '<div class="row" style="margin-top:10px"><button class="btn right" id="svc-save">작업 내역 저장</button></div>' : ""}</div>`;
}
// 장비 카드 아래 한 줄 정보: 점검 항목 결과(cDOT·7-Mode), 제외한 볼륨, 자동 선택한 로그, 성능 아카이브
const CK_LABEL = { normal: ["정상", "normal"], warning: ["요주의", "warning"], critical: ["위험", "critical"], info: ["참고", "gray"], missing: ["로그 없음", "gray"] };
function eqInfo(e) {
  const out = [];
  const cs = e.cmd_summary || {};
  if ((e.os_mode === "cdot" || e.os_mode === "7mode") && Object.keys(cs).length) out.push(`<div class="row small" style="gap:4px;flex-wrap:wrap"><span class="muted">점검 항목</span>${Object.entries(CK_LABEL).filter(([k]) => cs[k]).map(([k, [l, c]]) => `<span class="chip ${c}" style="font-size:11px">${l} ${cs[k]}</span>`).join("")}</div>`);
  if (e.util && (e.util.nodes.length || e.util.ifaces.length)) {
    const lv = (x) => x == null ? "gray" : x >= 80 ? "critical" : x >= 60 ? "warning" : "normal";
    out.push(`<div class="row small" style="gap:4px;flex-wrap:wrap"><span class="muted">사용률</span>${e.util.nodes.map((n) => `<span class="chip ${lv(Math.max(n.cpu_avg || 0, n.disk_avg || 0))}" style="font-size:11px">${esc(n.node)} CPU ${n.cpu_avg ?? "-"}% · 디스크 ${n.disk_avg ?? "-"}%</span>`).join("")}
      ${e.util.ifaces.slice(0, 3).map((x) => `<span class="chip ${lv(x.util)}" style="font-size:11px">${esc(x.if)} ${x.util ?? "-"}%</span>`).join("")}</div>`);
  }
  if (e.auto_logs) out.push('<div class="small muted">📄 로그를 고르지 않아 이 장비의 가장 최근 로그를 썼습니다.</div>');
  if (e.volumes_hidden) out.push(`<div class="small muted">🙈 SVM 루트·제외 설정 볼륨 ${e.volumes_hidden}개는 보고서에서 뺐습니다.</div>`);
  if (e.perf) out.push(`<div class="small">📈 성능 아카이브 <b>${esc(e.perf.file)}</b> · ${esc(e.perf.uploaded || "")} · 성능 진단 ${e.perf.findings}건 <a href="#" data-pv="${e.perf.id}">자세히</a></div>`);
  return out.length ? `<div style="margin-top:10px;display:grid;gap:4px">${out.join("")}</div>` : "";
}

async function editReportMeta(R, reload) {
  const cust = await api("customers/" + R.customer_id);
  const logs = await api(`customers/${R.customer_id}/logs?period=all`);
  const tpls = await api("templates?customer_id=" + R.customer_id);
  const C = S.catalog;
  const m = modal(`<h3>보고서 정보 수정</h3>
    <div class="grid g2"><div><label class="f">제목</label><input type="text" id="m-ti" value="${esc(R.title)}"></div><div><label class="f">${R.report_type === "workplan" ? "작성일" : "점검일"}</label><input type="date" id="m-dt" value="${esc(R.inspection_date)}">${R.report_type === "workplan" ? "" : `<label class="row small" style="gap:6px;margin-top:4px"><input type="checkbox" id="m-dta" ${R.inspection_src !== "input" ? "checked" : ""}> 로그 수집일자로 (직접 넣으려면 해제)</label>`}</div>
    <div><label class="f">보고서 종류</label><select id="m-ty">${Object.entries(C.report_types).map(([k, l]) => `<option value="${k}" ${k === R.report_type ? "selected" : ""}>${l}</option>`).join("")}</select></div>
    <div><label class="f">작업 유형</label><select id="m-st"><option value="">-</option>${Object.entries(C.work_subtypes).map(([k, l]) => `<option value="${k}" ${k === R.work_subtype ? "selected" : ""}>${l}</option>`).join("")}</select></div>
    <div><label class="f">담당 엔지니어 <span class="small muted">(보고서 연락처)</span></label><select id="m-en">${(C.engineers || []).map((u) => `<option value="${u.id}" ${u.id === R.engineer_id ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select></div>
    <div><label class="f">고객 전용 양식</label><select id="m-tp"><option value="">(없음)</option>${tpls.map((t) => `<option value="${t.id}" ${t.id === R.template_id ? "selected" : ""}>${esc(t.name)}</option>`).join("")}</select></div></div>
    <label class="f">장비</label><div class="row">${cust.equipment.map((e) => `${e.maint_off && !R.equipment_ids.includes(e.id) ? `<label class="chip eqc-off" title="${EQ_EXCL_MSG}"><input type="checkbox" disabled> ${esc(e.name)} (유지보수 중단)</label>` : `<label class="chip gray"><input type="checkbox" class="m-eq" value="${e.id}" ${R.equipment_ids.includes(e.id) ? "checked" : ""}> ${esc(e.name)}</label>`}`).join("")}</div>
    <label class="f">로그</label><div style="max-height:200px;overflow:auto">${logs.map((l) => `<label class="file-row"><input type="checkbox" class="m-lg" value="${l.id}" ${R.log_ids.includes(l.id) ? "checked" : ""}><span class="grow">${esc(l.original_name)} <span class="small muted">${esc(l.equipment_name)} · ${dt(l.collected_at)}</span>${l.past ? ' <span class="chip gray">지난 점검</span>' : ""}</span></label>`).join("")}</div>
    <label class="row small" style="margin-top:10px;gap:6px"><input type="checkbox" id="m-pf" ${R.include_perf !== false ? "checked" : ""}> 성능 아카이브 분석 결과를 보고서에 넣기 (특별점검 보고서만)</label>
    <p class="small muted">장비/로그를 바꾸면 분석이 다시 실행되고, 완료된 보고서는 '검토 중'으로 돌아가 최종 확정을 다시 받습니다.</p>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="m-save">저장 · 재분석</button></div>`, "wide");
  $("#m-save", m).onclick = (e) => busy(e.target, async () => {
    await api("reports/" + R.id, { method: "PUT", body: { customer_id: R.customer_id, report_type: $("#m-ty", m).value, work_subtype: $("#m-st", m).value, template_id: +$("#m-tp", m).value || null,
      title: $("#m-ti", m).value, inspection_date: $("#m-dta", m)?.checked ? "" : $("#m-dt", m).value, inspection_auto: !!$("#m-dta", m)?.checked, equipment_ids: $$(".m-eq:checked", m).map((x) => +x.value), log_ids: $$(".m-lg:checked", m).map((x) => +x.value),
      service_codes: R.service_codes, plan: R.plan, engineer_id: +$("#m-en", m).value || null, include_perf: $("#m-pf", m).checked } });
    m.remove(); await reload("수정되었습니다.");
  });
}

const signDefault = (c, type) => !!c && c.report_mode === "sign" && (!(c.sign_types || []).length || c.sign_types.includes(type));
const FILE_KIND = { signed: "고객 서명본", scan: "고객 서명본 (종이 스캔)", sheet: "현장 점검표 스캔" };
const signChip = (sg) => sg.status === "done" ? '<span class="chip normal sg-chip">✍️ 서명 완료</span>' : '<span class="chip warning sg-chip">✍️ 서명 대기</span>';
function signPanel(R) {
  const SG = R.sign || {}, done = SG.status === "done", fin = ["completed", "sent"].includes(R.status);
  const open = (SG.requests || []).find((q) => q.state === "open");
  const sendOk = can("report.send") && !(R.approval?.pending && !R.approval.can_approve);
  const tl = (SG.requests || []).length ? `<details class="sg-hist"${done ? "" : " open"}><summary>서명 기록 ${SG.requests.length}건</summary><div class="timeline">${SG.requests.map((q) => `<div class="tl"><b>${esc(q.state_label)}</b> <span class="small muted">${esc(q.method_label)}${q.revision ? ` · R${q.revision}` : ""}</span>
      <div class="small">${esc(q.signer || q.signed_name || "-")}${q.email ? ` &lt;${esc(q.email)}&gt;` : ""} · 요청 ${esc(q.created_at)}${q.state === "open" ? ` · ${esc(q.expires_at)}까지` : ""}${q.opened_at && !q.signed_at ? ` · 열어 봄 ${esc(q.opened_at)}` : ""}</div>
      ${q.signed_at ? `<div class="small">서명 ${esc(q.signed_at)} · ${esc(q.signed_name)}${q.signed_title ? " " + esc(q.signed_title) : ""}${q.ip ? ` · IP ${esc(q.ip)}` : ""}</div>` : ""}
      ${q.mail_status === "failed" ? `<div class="small" style="color:var(--red-t)">메일 실패: ${esc(q.mail_error)}</div>` : ""}${q.revoke_reason ? `<div class="small muted">취소 사유: ${esc(q.revoke_reason)}</div>` : ""}</div>`).join("")}</div></details>` : "";
  if (!SG.required) return (can("report.edit") && R.status !== "sent" ? `<label class="row sg-toggle"><input type="checkbox" id="sg-on"> <span>이번 보고서는 <b>고객 서명</b>을 받고 보내기</span></label>` : "") + tl;
  const who = SG.signers?.length ? SG.signers.map((c) => esc(c.name)).join(", ") : '<span style="color:var(--red-t)">운영담당자 없음</span>';
  let h = `<div class="sg-box ${done ? "done" : "wait"}"><div class="row"><b class="grow">${done ? "✍️ 고객 서명 완료" : "✍️ 고객 서명 확인 필요"}</b>${!done && can("report.edit") ? '<label class="small row" style="gap:4px"><input type="checkbox" id="sg-on" checked> 서명 받기</label>' : ""}</div>`;
  if (done) h += `<div class="small" style="margin-top:4px">${esc(SG.signed_name)} · ${esc(SG.signed_at || "")} · ${esc(SG.method_label)}<br>서명본은 유지보수 담당자 · 운영담당자 · 담당 엔지니어에게 자동으로 보냅니다.</div>
    ${sendOk ? '<div class="row" style="margin-top:10px"><button class="btn sm" id="sg-deliver">서명본 다시 보내기</button></div>' : ""}`;
  else {
    h += `<div class="small sg-who">서명: ${who} <span class="muted">(운영담당자)</span> → 서명본 받는 분: ${SG.deliver_to?.length ? SG.deliver_to.map(esc).join(", ") : "-"}${SG.deliver_cc?.length ? ` <span class="muted">· 참조 ${SG.deliver_cc.map(esc).join(", ")}</span>` : ""}</div>`;
    if (!fin) h += '<div class="small muted" style="margin-top:6px">최종 확정하면 서명을 요청할 수 있습니다.</div>';
    else if (!can("report.send")) h += '<div class="small muted" style="margin-top:6px">서명 요청은 발송 권한이 있는 사용자가 합니다.</div>';
    else {
      if (open) h += `<div class="small sg-open">${I.info}<span><b>${esc(open.signer)}</b>님께 ${open.method === "onsite" ? "현장 서명 화면을 열었습니다" : "서명 요청을 보냈습니다"} · ${esc(open.created_at)} · ${esc(open.expires_at)}까지${open.opened_at ? ` · <b>열어 봄</b> ${esc(open.opened_at)}` : " · 아직 열어 보지 않음"}</span></div>`;
      h += `<div class="sg-acts">${sendOk ? `<button class="btn primary sm" id="sg-req">✉️ ${open ? "서명 요청 다시 보내기" : "서명 요청 메일"}</button><button class="btn sm" id="sg-onsite">📱 현장에서 바로 서명</button><button class="btn sm" id="sg-paper">📄 종이 서명본 올리기</button>` : '<span class="small muted">위험 판정이라 팀장 승인 뒤에 서명을 요청할 수 있습니다.</span>'}${open ? '<button class="btn sm ghost" id="sg-cancel">요청 취소</button>' : ""}</div>`;
    }
  }
  return h + "</div>" + tl;
}
function bindSign(R, reload) {
  const id = R.id;
  $("#sg-on") && ($("#sg-on").onchange = (e) => busy(e.target, async () => {
    const on = e.target.checked;
    if (!on && (R.sign.requests || []).some((q) => q.state === "open") && !await confirmBox("보낸 서명 요청이 취소됩니다. 서명 받기를 끌까요?", "끄기")) { e.target.checked = true; return; }
    await api(`reports/${id}/sign-required`, { method: "PUT", body: { on } }); await reload(on ? "이 보고서는 고객 서명을 받은 뒤 보냅니다." : "이 보고서는 서명 없이 바로 보냅니다.");
  }));
  $("#sg-req") && ($("#sg-req").onclick = () => signRequestDialog(R, reload));
  $("#sg-onsite") && ($("#sg-onsite").onclick = () => signOnsiteDialog(R, reload));
  $("#sg-paper") && ($("#sg-paper").onclick = () => signPaperDialog(R, reload));
  $("#sg-cancel") && ($("#sg-cancel").onclick = (e) => busy(e.target, async () => {
    if (!await confirmBox("보낸 서명 링크를 더 이상 쓸 수 없게 합니다. 취소할까요?", "요청 취소", "닫기")) return;
    await api(`reports/${id}/sign-cancel`, { method: "POST", body: {} }); await reload("서명 요청을 취소했습니다.");
  }));
  $("#sg-deliver") && ($("#sg-deliver").onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/sign-deliver`, { method: "POST", body: {} }); await reload("서명본을 다시 보냈습니다."); }));
}
const signerPick = (SG) => {
  const cs = SG.contacts || [], def = (SG.signers || [])[0];
  return `<label class="f" for="sg-who">서명하실 분</label><select id="sg-who">${cs.map((c) => `<option value="${c.id}" ${def && def.id === c.id ? "selected" : ""}>${esc(c.name)}${c.position ? " " + esc(c.position) : ""} · ${esc(c.email)}${c.role === "ops" ? " (운영담당자)" : c.role === "maint" ? " (유지보수 담당자)" : ""}</option>`).join("")}<option value="0" ${cs.length ? "" : "selected"}>직접 입력…</option></select>
    <div class="grid g2 sg-manual" ${cs.length ? "hidden" : ""}><div><label class="f" for="sg-nm">이름</label><input type="text" id="sg-nm"></div><div><label class="f" for="sg-em">이메일</label><input type="email" id="sg-em" placeholder="name@example.com"></div></div>`;
};
const signerBind = (m) => { const s = $("#sg-who", m); s.onchange = () => { $(".sg-manual", m).hidden = s.value !== "0"; }; };
const signerBody = (m) => { const v = +$("#sg-who", m).value; return v ? { contact_id: v } : { name: $("#sg-nm", m).value.trim(), email: ($("#sg-em", m) || {}).value?.trim() || "" }; };
function signRequestDialog(R, reload) {
  const SG = R.sign || {};
  const m = modal(`<h3>✉️ 고객 서명 요청</h3><p class="small muted" style="margin-top:0">보고서 PDF와 <b>1회용 서명 링크</b>(${SG.days || 7}일 유효)를 메일로 보냅니다. 받는 분은 로그인 없이 보고서를 보고 손글씨로 서명합니다. 서명하면 서명본 PDF가 만들어져 ${SG.deliver_to?.length ? esc(SG.deliver_to.join(", ")) : "유지보수 담당자"}께 자동으로 갑니다.</p>
    ${signerPick(SG)}
    <label class="f" for="sg-msg">함께 보낼 말 (선택)</label><textarea id="sg-msg" rows="3" placeholder="예) 지난주 점검 결과입니다. 확인 후 서명 부탁드립니다."></textarea>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sg-go">서명 요청 보내기</button></div>`);
  signerBind(m);
  $("#sg-go", m).onclick = (e) => busy(e.target, async () => {
    const b = signerBody(m); if (!b.contact_id && (!b.name || !b.email)) throw new Error("서명하실 분의 이름과 이메일을 넣으세요.");
    await api(`reports/${R.id}/sign-request`, { method: "POST", body: { method: "web", message: $("#sg-msg", m).value, ...b } });
    m.remove(); await reload("서명 요청 메일을 보냈습니다. 서명하면 알림 없이 바로 서명본이 발송됩니다.");
  });
}
function signOnsiteDialog(R, reload) {
  const SG = R.sign || {};
  const m = modal(`<h3>📱 현장에서 바로 서명</h3><p class="small muted" style="margin-top:0">이 기기(태블릿·노트북)에서 서명 화면을 엽니다. 고객이 보고서를 확인하고 바로 서명하면 서명본이 자동으로 발송됩니다. 링크는 하루 동안만 쓸 수 있습니다.</p>
    ${signerPick(SG)}
    <div id="sg-link"></div>
    <div class="actions"><button class="btn" data-close>닫기</button><button class="btn primary" id="sg-go">서명 화면 만들기</button></div>`);
  signerBind(m);
  $("#sg-go", m).onclick = (e) => busy(e.target, async () => {
    const b = signerBody(m); if (!b.contact_id && !b.name) throw new Error("서명하실 분의 이름을 넣으세요.");
    const r = await api(`reports/${R.id}/sign-request`, { method: "POST", body: { method: "onsite", ...b } });
    const link = r.sign_result?.link || "";
    $("#sg-link", m).innerHTML = `<div class="ok-box" style="margin-top:12px">서명 화면을 만들었습니다. 아래 버튼으로 열어 고객에게 기기를 건네세요.</div>
      <div class="row" style="margin-top:8px"><a class="btn primary" href="${esc(link)}" target="_blank" rel="noopener">✍️ 서명 화면 열기</a><button class="btn" id="sg-copy">링크 복사</button></div>`;
    $("#sg-copy", m).onclick = () => { navigator.clipboard?.writeText(link).then(() => toast("링크를 복사했습니다.", "ok"), () => toast(link)); };
    e.target.hidden = true; $("[data-close]", m).onclick = () => { m.remove(); reload(); };
  });
}
function signPaperDialog(R, reload, preFile = null) {
  const SG = R.sign || {}, def = (SG.signers || [])[0];
  const m = modal(`<h3>📄 종이 서명본 올리기</h3><p class="small muted" style="margin-top:0">출력한 보고서에 받은 서명을 스캔(또는 사진)으로 올립니다. 서명란 옆 QR·보고서 번호(<b class="mono">${esc(R.report_no)}</b>)가 이 보고서와 같은지 확인하세요.</p>
    <label class="f" for="sp-file">스캔 파일 (PDF·JPG·PNG, 30MB까지) <span class="req">*</span></label>${preFile ? `<div class="file-row"><span class="grow">📎 <b>${esc(preFile.name)}</b> <span class="small muted">${fmtBytes(preFile.size)}</span></span></div>` : '<input type="file" id="sp-file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*">'}
    <div class="grid g3"><div><label class="f" for="sp-nm">서명하신 분 <span class="req">*</span></label><input type="text" id="sp-nm" value="${esc(def?.name || "")}"></div><div><label class="f" for="sp-ti">직함</label><input type="text" id="sp-ti" value="${esc(def?.position || "")}"></div><div><label class="f" for="sp-dt">서명일</label><input type="date" id="sp-dt" value="${new Date().toISOString().slice(0, 10)}"></div></div>
    <label class="row nw" style="margin-top:12px"><input type="checkbox" id="sp-send" checked> <span>올린 서명본을 ${SG.deliver_to?.length ? esc(SG.deliver_to.join(", ")) : "유지보수 담당자"}께 바로 보내기</span></label>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sp-go">올리고 서명 완료</button></div>`);
  $("#sp-go", m).onclick = (e) => busy(e.target, async () => {
    const f = preFile || $("#sp-file", m).files[0]; if (!f) throw new Error("스캔 파일을 고르세요."); if (!$("#sp-nm", m).value.trim()) throw new Error("서명하신 분의 이름을 넣으세요.");
    const fd = new FormData(); fd.append("file", f); fd.append("signed_name", $("#sp-nm", m).value.trim()); fd.append("signed_title", $("#sp-ti", m).value.trim()); fd.append("signed_date", $("#sp-dt", m).value); fd.append("send", $("#sp-send", m).checked ? "1" : "0");
    const r = await api(`reports/${R.id}/sign-paper`, { method: "POST", form: fd });
    m.remove(); await reload(r.mail?.status === "failed" ? "서명본을 올렸지만 메일 발송은 실패했습니다: " + r.mail.error : r.mail?.status === "sent" ? "서명본을 올리고 발송했습니다." : "서명본을 올렸습니다."); confetti();
  });
}
function sendMail(R, reload, skipSign = false) {
  const m = modal(`<h3>✉️ 보고서 메일 발송</h3>${skipSign ? `<div class="hint-box" style="margin-bottom:6px">${I.warn}<span>이 보고서는 <b>고객 서명 확인</b>이 필요합니다. 서명 없이 보내면 서명 대기 상태는 그대로 남습니다. 서명을 받으려면 [서명 요청]을 쓰세요.</span></div>` : ""}
    <label class="f">받는 사람 (고객 담당자)</label><div class="row">${R.recipients.map((r) => `<label class="chip ${r.default ? "" : "gray"}"><input type="checkbox" class="rc" value="${esc(r.email)}" ${r.default ? "checked" : ""}> ${esc(r.name)} &lt;${esc(r.email)}&gt;</label>`).join("") || '<span class="muted small">등록된 담당자 이메일이 없습니다.</span>'}</div>
    <label class="f">추가 받는 사람 (쉼표로 구분)</label><input type="text" id="to-x" placeholder="name@example.com">
    <label class="f">참조(CC)</label><input type="text" id="cc" value="${esc(S.me.email || "")}">
    <label class="f">제목</label><input type="text" id="sj" value="[${esc(R.vendor?.name || S.catalog?.company_name || "DATANEX")}] ${esc(R.title)} (${esc(R.inspection_date)})">
    <label class="f">본문</label><textarea id="bd" style="min-height:220px">안녕하세요, ${esc(R.customer_name)} 담당자님.\n\n${esc(R.title)}를 첨부와 같이 송부드립니다.\n검토 부탁드립니다.\n\n감사합니다.\n${esc(S.me.full_name || "")} ${esc(S.me.title || "")} 드림</textarea>
    <label class="f">첨부 형식</label><div class="small muted" style="margin-bottom:4px">기본은 PDF 한 개만 보냅니다. 엑셀이나 PPT 가 필요하면 함께 골라 주세요.</div>${R.files.map((f, i) => `<label class="file-row"><input type="checkbox" class="af" value="${f.id}" ${(R.files.some((x) => x.format === "pdf") ? f.format === "pdf" : i === 0) ? "checked" : ""}><div class="file-ico ${f.format}" style="width:30px;height:30px;font-size:10px">${f.format.toUpperCase()}</div><span class="grow">${esc(f.filename)}</span></label>`).join("")}
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="go">보내기</button></div>`, "wide");
  $("#go", m).onclick = (e) => busy(e.target, async () => {
    const to = [...$$(".rc:checked", m).map((x) => x.value), ...$("#to-x", m).value.split(",").map((s) => s.trim()).filter(Boolean)];
    if (R.files.length && !$$(".af:checked", m).length) throw new Error("첨부할 파일을 하나 이상 고르세요.");
    await api(`reports/${R.id}/send`, { method: "POST", body: { to, cc: $("#cc", m).value.split(",").map((s) => s.trim()).filter(Boolean), subject: $("#sj", m).value, message: $("#bd", m).value, file_ids: $$(".af:checked", m).map((x) => +x.value), skip_sign: skipSign } });
    m.remove(); await reload("메일이 발송되었습니다."); confetti();
  });
}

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
      <span class="right"></span>${can("customer.edit") ? `<button class="btn sm" id="legacy">${I.link} PMS 고객 불러오기</button><button class="btn sm primary" id="new-c">＋ 신규 고객</button>` : ""}</div>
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
      <td><a class="rlink" href="#/customers/${c.id}"><b>${esc(c.name)}</b></a> ${c.linked ? '<span class="chip gray" style="font-size:11.5px">PMS</span>' : ""}${modeChip(c.report_mode)}${c.ended ? ` <span class="chip gray" style="font-size:11.5px">계약 종료 ${esc(c.ended.at)}</span>${c.ended.purge_due ? ' <span class="chip warning" style="font-size:11.5px">정리 후보</span>' : ""}` : ""}<div class="small muted">${esc(c.site || c.address || "")}</div></td>
      <td class="small">${c.main ? `<b>${esc(c.main.name)}</b>` : '<span class="muted">없음</span>'}</td>
      <td style="text-align:center"><b>${c.equipment_count}</b>대${c.percall_count + c.adhoc_count || c.maint_off_count ? `<div class="small">${c.percall_count + c.adhoc_count ? `<span class="chip eqc-percall" style="font-size:11.5px">퍼콜 / 임의 ${c.percall_count + c.adhoc_count}</span>` : ""}${c.maint_off_count ? ` <span class="chip eqc-off" style="font-size:11.5px">유지보수 중단 ${c.maint_off_count}</span>` : ""}</div>` : ""}${c.disposed_count ? `<div class="small muted">파기 ${c.disposed_count}</div>` : ""}</td>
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
    <label class="row small" style="margin-top:6px"><input type="checkbox" id="sr-mc"> 이 메모를 엔지니어 최종 Comment 끝에 붙이기</label></div>
    <label class="row small" style="margin-top:10px"><input type="checkbox" id="sr-ok"> <b>스캔과 대조해 확인했습니다.</b> 위 값을 이 점검 건의 육안 점검에 반영합니다.</label>
    <div class="actions"><button class="btn ghost" id="sr-again" title="스캔을 다시 AI 로 보내 읽습니다">다시 읽기</button><button class="btn" data-close>닫기</button><button class="btn primary" id="sr-go">확인 후 반영</button></div>`, "wide fm");
  $$("[data-sr]", m).forEach((x) => x.onchange = () => x.parentElement.classList.toggle("sr-empty", !x.value));
  $("#sr-again", m).onclick = (e) => busy(e.target, async () => { await api(`reports/${R.id}/files/${fileId}/read`, { method: "POST", body: {} }); m.remove(); scanReadDialog(R, fileId, reload); });
  $("#sr-go", m).onclick = (e) => busy(e.target, async () => {
    if (!$("#sr-ok", m).checked) return toast("스캔과 대조해 확인했다는 체크를 해 주세요.", "err");
    const values = {}; $$("[data-sr]", m).forEach((x) => { if (x.value) (values[x.dataset.sr] = values[x.dataset.sr] || {})[x.dataset.k] = x.value; });
    const r = await api(`reports/${R.id}/files/${fileId}/read`, { method: "PUT", body: { confirmed: true, values, memo: $("#sr-memo", m).value, memo_to_comment: $("#sr-mc", m).checked } });
    m.remove(); await reload(`육안 점검 ${r.applied}칸을 반영했습니다. ⑤ 육안 점검에서 다시 확인하고 최종 확정하세요.`);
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
    s.innerHTML = `<option value="">고객 기본을 따름 (${esc(X.customer_default || V.own)})</option><option value="0">자사 (${esc(V.own)})</option>` + V.vendors.filter((x) => x.active || String(x.id) === cur).map((x) => `<option value="${x.id}">${esc(x.name)}${x.active ? "" : " (사용 중지)"}</option>`).join("");
    s.value = cur;
    s.onchange = async () => {
      const done = ["completed", "sent"].includes(R.status);
      if (done && !(await confirmBox("제출 회사를 바꾸면 문서가 달라지므로 보고서가 검토 단계로 돌아갑니다. 바꾼 뒤 [보고서 생성]과 최종 확정을 다시 해 주세요. 바꿀까요?", "바꾸기"))) { s.value = cur; return; }
      try { await api(`reports/${R.id}/vendor`, { method: "PUT", body: { vendor_id: s.value === "" ? null : +s.value } }); await reload("제출 회사를 바꿨습니다. [보고서 생성]을 다시 누르면 파일에 반영됩니다."); } catch (e) { toast(e.message, "err"); s.value = cur; }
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
  const ed = hxCanEdit(); let all = false, sites = [], sid = opt.siteId || null;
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
    $("#hx-add", m) && ($("#hx-add", m).hidden = !sid);
    $("#hx-sites", m).innerHTML = !sites.length ? "" : `<div class="row hx-sitebar"><div class="tabs" style="margin:0">${sites.map((x) => `<button data-hs="${x.id}" class="${x.id === sid ? "on" : ""}">${esc(x.name)} <span class="eqf-n">${x.rows}</span></button>`).join("")}</div>${ed ? '<button class="btn sm ghost" id="hs-add">＋ 사이트 추가</button>' : ""}</div>
      <div class="row small muted hx-siteinfo"><span>장비 <b>${cur.eq}</b>대 · 이 대장을 쓰는 점검 건 <b>${cur.reports}</b>건${cur.last ? ` · 마지막 점검 ${esc(cur.last)}` : ""}${cur.note ? ` · ${esc(cur.note)}` : ""}</span>
        ${ed ? '<span class="right"></span><button class="btn sm ghost" id="hs-ed">사이트 이름 고치기</button><button class="btn sm ghost danger" id="hs-rm">사이트 지우기</button>' : ""}</div>`;
    $$("[data-hs]", m).forEach((b) => b.onclick = () => { sid = +b.dataset.hs; all = false; load(); });
    $("#hs-add", m) && ($("#hs-add", m).onclick = () => siteForm(c, null, async (r) => { sid = r.id; await after(); }));
    $("#hs-ed", m) && ($("#hs-ed", m).onclick = () => siteForm(c, cur, after));
    $("#hs-rm", m) && ($("#hs-rm", m).onclick = async () => { if (!await confirmBox(`'${cur.name}' 사이트를 지울까요?\n\n이력 줄이 있거나 이 대장을 쓰는 점검 건이 있으면 지워지지 않습니다. 속한 장비 ${cur.eq}대는 '사이트 정하지 않음'이 됩니다.`, "지우기")) return;
      try { await api("sites/" + cur.id, { method: "DELETE" }); toast("사이트를 지웠습니다.", "ok"); sid = null; await after(); } catch (e) { toast(e.message, "err"); } });
    if (!sid) { $("#hx-body", m).innerHTML = `<div class="empty"><div class="big">🗓️</div>아직 사이트가 없습니다. 사이트를 만들면 그 사이트의 점검 이력 대장이 생깁니다.${ed ? '<div style="margin-top:10px"><button class="btn sm primary" id="hs-first">＋ 사이트 만들기</button></div>' : ""}</div>`;
      $("#hs-first", m) && ($("#hs-first", m).onclick = () => siteForm(c, null, async (r) => { sid = r.id; await after(); })); return; }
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
  $("#hx-add", m) && ($("#hx-add", m).onclick = () => historyForm(c, null, after, sid, sites));
  await load();
}
/* 점검 건 화면의 '점검 이력' 카드: 이 문서에 들어갈 이력 표를 그대로 보여 주고, 그 자리에서 과거 줄을 넣고 고치며 이번 점검 줄의 주요 내용을 적습니다 */
function histCard(R) {
  if (R.report_type === "workplan") return "";
  const it = ((R.include || {}).items || []).find((i) => i.key === "history"), on = !it || (it.on && it.avail);
  return `<div class="card" id="sec-hist" style="margin-top:16px"><div class="row"><h3 style="margin:0">🗓️ 점검 이력</h3>
      <span class="chip ${on ? "normal" : "gray"}">${on ? "문서에 포함" : "문서에서 제외됨"}</span><span class="small muted grow">${on ? "아래 표가 보고서의 '점검 이력' 쪽에 그대로 들어갑니다." : "[포함 항목 고르기]에서 '점검 이력'을 켜면 문서에 들어갑니다. 이력은 꺼져 있어도 계속 쌓입니다."}</span></div>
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
          <div class="small" style="margin-top:4px"><button class="btn sm ghost" id="hx-cur-fc" title="⑤ 의 엔지니어 최종 Comment 첫 줄을 가져옵니다">최종 Comment 에서 가져오기</button></div>` : esc(cur.note || cur.summary)}</td>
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
  $("#hx-cur-fc") && ($("#hx-cur-fc").onclick = () => { const t = (($("#final") || {}).value || R.final_comment || "").split(/\r?\n/).map((x) => x.trim()).filter((x) => x)[0] || ""; if (!t) return toast("엔지니어 최종 Comment 가 아직 비어 있습니다.", "err"); $("#hx-cur-note").value = t.slice(0, 500); $("#hx-cur-note").focus(); });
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
    if (uf) $("#sh-mh", m).innerHTML = bl ? "고객 전용 양식을 <b>값 없이</b> 출력합니다. 고객·장비 등록 정보와 점검 건 번호만 들어가고, 로그에서 온 값·판정·육안 점검·진단 의견은 빈칸입니다." : "고객 전용 양식에 <b>이 점검 건의 로그 분석 값</b>을 넣어 출력합니다. 육안 점검·진단 의견·최종 Comment·서명은 현장에서 적도록 비워 둡니다.";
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
  $("#page-title").textContent = "장비 등록 · " + c.name;
  // 서비스별 필터: 유지보수 / 퍼콜 / 임의 / 유지보수 중단 (중단 장비는 다른 칸에서 빠짐)
  S.eqSvc = S.eqSvc || "";
  const eqSvc = [["", "전체"], ["maint", "유지보수"], ["percall", "퍼콜"], ["adhoc", "임의"], ["off", "유지보수 중단"]];
  const svcOf = (e) => e.maint_off ? "off" : e.equip_class;
  const eqCnt = (k) => c.equipment.filter((e) => !e.disposed && (!k || svcOf(e) === k)).length;
  box.innerHTML = `<div class="row" style="margin-bottom:12px"><a class="btn sm" href="#/customers">← 고객 현황</a></div>
    <div class="card"><div class="row"><div class="grow"><h2 style="font-size:22px">${esc(c.name)} ${c.my_role ? roleChip(c.my_role) : ""}</h2><div class="muted">${esc(c.address || "")} ${c.site ? "· " + esc(c.site) : ""}</div>
      ${c.ended ? `<div class="hint-box" style="margin:8px 0">${I.info}<span><b>계약 종료</b> ${esc(c.ended.at)}${c.ended.note ? " · " + esc(c.ended.note) : ""}. ${c.ended.purged_at ? `로그·성능 원본은 ${dt(c.ended.purged_at)}에 정리했습니다.` : c.ended.purge_due ? `종료 후 3년이 지나 로그·성능 원본을 정리할 수 있습니다.${S.me.role === "admin" ? ' <button class="btn sm danger" id="purge-c">원본 정리</button>' : ""}` : `${esc(c.ended.purge_from)}부터 원본 정리 후보가 됩니다.`}</span></div>` : ""}
      <div class="row" style="gap:6px;margin-top:6px">${c.report_mode === "sign" ? `<span class="chip sg-mode">✍ 서명 확인 고객 · ${esc((c.sign_types || []).map((t) => (S.catalog?.report_types || {})[t] || t).join(", ") || "모든 보고서")}</span>` : '<span class="chip gray">보고 방식 · 일반 (바로 메일)</span>'}</div>
      ${c.linked ? `<span class="chip gray" style="margin-top:6px">PMS 고객 연결 · ID ${esc(c.legacy_customer_id)}</span>` : '<span class="chip gray" style="margin-top:6px">MRS 단독 등록</span>'}${c.vendor_name ? ` <span class="chip sent" style="margin-top:6px" title="이 고객의 보고서·현장 점검표는 이 회사 이름과 로고로 나옵니다">제출 회사 · ${esc(c.vendor_name)}</span>` : ""}</div>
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
      <label class="small row right" style="gap:6px"><input type="checkbox" id="shw-d" ${S.showDisposed ? "checked" : ""}> 파기장비 포함</label><button class="btn sm" id="scan-c" title="이 고객의 스캔 파일 전체: 현장 점검표·빈 양식 스캔, 종이 서명본. 보고서가 없어도 올려 두고 나중에 연결">📎 스캔 파일${c.scan_count ? ` (${c.scan_count})` : ""}</button><button class="btn sm" id="hist-c" title="사이트마다 점검 이력 대장이 하나입니다. 사이트 만들기·고치기, 과거 이력 직접 입력·수정·삭제. 보고서를 확정하면 고른 대장에 자동으로 쌓입니다">🗓️ 사이트 · 점검 이력${(c.sites || []).length ? ` (${c.sites.length})` : ""}</button>${can("report.create") && !c.ended ? `<a class="btn sm primary" id="start-c" href="#/new/${c.id}" title="점검 건을 시작합니다. 문서 종류와 양식, 장비·로그를 고른 뒤 현장용으로 먼저 출력하거나 바로 보고서 초안을 만듭니다">▶ 점검 시작</a>` : ""}${eqEd ? '<button class="btn sm primary" id="add-eq">＋ 장비 등록</button>' : ""}</div>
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
  const drawEq = () => {
    const list = c.equipment.filter((e) => !S.eqSvc || svcOf(e) === S.eqSvc);
    $("#eqd-b").innerHTML = list.map((e) => `<tr class="eqd-r${e.maint_off ? " off" : ""}${e.disposed ? " is-off" : ""}" data-go="${e.id}" tabindex="0" title="눌러서 이 장비의 로그 보관함 · 이력 보기">
        <td data-l="시스템"><b>${esc(e.name)}</b>${e.site_name ? ` <span class="chip gray" title="소속 사이트 (점검 이력 대장)">${esc(e.site_name)}</span>` : ""}${e.disposed ? `<div class="small"><span class="chip gray">파기 ${esc(e.disposed_at)}</span> ${esc(e.dispose_note)}</div>` : ""}${e.maint_off ? `<div class="small eqd-why">⛔ ${esc(e.maint_off_at || "")} 중단 · ${esc(e.maint_off_reason || "")}</div>` : ""}</td>
        <td data-l="서비스">${eqClassChip(e)}${maintOffChip(e)}</td><td data-l="모델">${esc([e.vendor, e.model].filter(Boolean).join(" ") || "-")}</td><td class="mono small" data-l="S/N">${esc(e.serial || "-")}</td><td class="small" data-l="OS">${esc(e.os_version || "-")}</td>
        <td class="small" data-l="최신 로그">${e.last_log ? `${healthCell({ crit: e.last_log.crit, warn: e.last_log.warn })} <span class="muted">${esc(e.last_log.at)}</span>` : '<span class="muted">로그 없음</span>'}</td>
        <td class="eqd-act">${eqEd ? (e.disposed ? `<button class="btn sm" data-rst="${e.id}">복원</button><button class="btn sm danger" data-req="${e.id}">완전 삭제</button>`
          : `<button class="btn sm" data-eeq="${e.id}">수정</button><button class="btn sm${e.maint_off ? " primary" : ""}" data-mof="${e.id}">${e.maint_off ? "유지보수 재개" : "유지보수 중단"}</button><button class="btn sm danger" data-dsp="${e.id}">파기</button>`) : ""}</td></tr>`).join("")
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
      ${on.length ? `<div class="row" style="gap:14px;margin-top:10px;flex-wrap:wrap">${on.map((x) => `<div class="row" style="gap:8px">${byId[x.form_id] ? `<button class="fth-btn" data-cfb="${x.form_id}" aria-label="양식 크게 보기">${formThumb(byId[x.form_id].spec, 60)}</button>` : ""}<div><b>${esc(x.form_name)}</b><div class="small muted">${esc(formTypeLabel(x.report_type))} · ${dt(x.selected_at)} ${esc(x.selected_by)} 지정</div><div class="small muted">지정 후 작성 보고서 ${x.reports_since}건</div></div></div>`).join("")}</div>` : ""}`;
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
  $("#sheet-c") && ($("#sheet-c").onclick = () => sheetDialog(c));
  $("#hist-c") && ($("#hist-c").onclick = () => historyDialog(c, { done: refresh }));
  $("#scan-c") && ($("#scan-c").onclick = () => scanDialog(c, { done: () => route() }));
  $("#incd-c") && ($("#incd-c").onclick = () => incDefaultDialog(c));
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
  $$("[data-req]", box).forEach((b) => b.onclick = async () => { if (await confirmBox("장비를 완전히 삭제할까요? (로그·보고서 이력이 있으면 삭제되지 않습니다)")) { try { await api("equipment/" + b.dataset.req, { method: "DELETE" }); toast("삭제되었습니다.", "ok"); refresh(); } catch (e) { toast(e.message, "err"); } } });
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
const EQ_CLASS = [["maint", "유지보수 대상장비"], ["percall", "퍼콜 대상장비"], ["adhoc", "임의 장비"]];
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
const eqClassChip = (e) => { const c = e.equip_class || "maint", x = EQ_CLASS.find((y) => y[0] === c) || EQ_CLASS[0]; return `<span class="chip eqc-${x[0]}" title="장비 구분: ${esc(x[1])}">${esc(x[1].replace(" 대상장비", ""))}</span>`; };
const equipmentForm = async (cid, e, done) => { const sites = await api(`customers/${cid}/sites`).catch(() => []); // 소속 사이트 = 점검 이력 대장. 사이트는 고객 화면의 [사이트 · 점검 이력]에서 만듭니다
  return formModal(e ? "장비 수정" : "장비 등록", [["name", "시스템명/호스트명", "text", true], ["equip_class", "장비 구분", { radio: EQ_CLASS }, false, 2],
  ["site_id", sites.length ? "소속 사이트 (점검 이력 대장)" : "소속 사이트 (고객 화면의 [사이트 · 점검 이력]에서 사이트를 먼저 만듭니다)", [["", "정하지 않음"], ...sites.map((x) => [x.id, x.name])]], ["vendor", "제조사"], ["model", "모델 (로그에서 자동 인식)"], ["serial", "System S/N"], ["os_version", "OS 버전 (로그의 NetApp Release 값으로 자동 갱신)"], ["ha_type", "HA 구성 (예: HA Pair)"], ["disk_info", "디스크 (예: SAS 24EA)"], ["location", "위치"], ["installed_at", "설치일 (오래된 장비 판단 기준 · 모르면 비워 둠)", "date"], ["contract_type", "계약 유형"], ["mgmt_host", "관리 IP (첫 로그에서 자동 수집 · 직접 수정 가능)"], ["exclude_vols", "보고서에서 뺄 SVM·볼륨 (쉼표 구분, * 가능 · 예: svm01, svm02:vol_tmp* · SVM 루트·vol0 는 자동 제외)", "text", false, true], ["memo", "메모", "textarea", false, true],
  // 수정할 때만: 기한 만료·중도 해지로 유지보수 대상이 아니게 되면 체크 + 사유 → 비활성 (새 점검 건 불가)
  ...(e ? [["maint_off", "유지보수 중단 (기한 만료·중도 해지 등 — 새 점검 건에 넣을 수 없음)", "check", false, 2], ["maint_off_reason", "중단 사유 (체크하면 필수)"]] : [])], e ? { ...e, site_id: e.site_id || "" } : { vendor: "NetApp", equip_class: "maint", site_id: sites.length === 1 ? sites[0].id : "" },
  async (d) => {
    const { maint_off: off, maint_off_reason: why, ...body } = d;
    if (e && off && !why) throw new Error("유지보수 중단 사유를 입력하세요.");
    await api(e ? "equipment/" + e.id : `customers/${cid}/equipment`, { method: e ? "PUT" : "POST", body: { ...body, is_active: true } });
    if (e && (!!off !== !!e.maint_off || (off && why !== (e.maint_off_reason || "")))) await api(`equipment/${e.id}/maint`, { method: "POST", body: { off: !!off, reason: why } });
    done(); }, { cls: "wide eq-form", cols: 3 }); };
// 장비 삭제: 이력(로그·보고서·성능 아카이브)이 없으면 완전히 지우고, 있으면 기록을 지키려고 '파기'로 처리 (서버가 판단)
function removeEquipment(e, done) {
  const used = e.n_logs > 0 || e.last_perf;
  const m = modal(`<h3>장비 삭제</h3><p><b>${esc(e.name)}</b>${e.model ? ` (${esc(e.model)})` : ""} 장비를 목록에서 뺍니다.</p>
    <p class="small muted">${used ? `이 장비에는 보관된 로그 ${e.n_logs}건${e.last_perf ? "·성능 아카이브" : ""}가 있어 기록을 지우지 않고 <b>파기</b>로 처리합니다.` : "로그나 보고서 이력이 없으면 완전히 지웁니다. 보고서에 쓴 적이 있으면 <b>파기</b>로 처리합니다."}
      파기한 장비는 현황과 새 점검 건에서 빠지고, [파기장비 포함]을 켜면 로그와 함께 다시 보고 복원할 수 있습니다.</p>
    <label class="f" for="rq-n">사유 / 메모 <span class="muted">(파기로 처리될 때 남김)</span></label><input type="text" id="rq-n" placeholder="예) 2026-11 장비 교체로 철수">
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn danger" id="rq-go">삭제</button></div>`);
  $("#rq-go", m).onclick = (ev) => busy(ev.target, async () => {
    try { const r = await api("equipment/" + e.id, { method: "DELETE", body: { or_dispose: true, note: $("#rq-n", m).value } }); m.remove(); toast(r.disposed ? "이력이 있어 파기 처리했습니다." : "삭제했습니다.", "ok"); await done(r); }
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

// ───────────────────────── 장비별 업로드 (로그 · 성능 아카이브) ─────────────────────────
const nowLocal = () => new Date(Date.now() - new Date().getTimezoneOffset() * 6e4).toISOString().slice(0, 16);
const isPerfFile = (f) => /\.7z$/i.test(f.name) || (/perf/i.test(f.name) && /\.(zip|tgz|tar|gz)$/i.test(f.name));
const fmtSize = (n) => n >= 1073741824 ? (n / 1073741824).toFixed(2) + " GB" : fmtBytes(n || 0);
const PERF_ST = { uploading: "올리는 중", uploaded: "분석 대기", done: "분석 완료", unreadable: "지표 없음", failed: "실패" };
const PERF_KO = { cpu: "CPU", latency: "지연시간", ops: "IOPS", throughput: "처리량", disk: "디스크", net: "네트워크", other: "기타" };
const nfmt = (v) => v == null || isNaN(v) ? "-" : Math.abs(v) >= 1000 ? Math.round(v).toLocaleString() : Math.abs(v) >= 10 ? (+v).toFixed(1) : (+v).toFixed(2);
const SPIN = '<span style="display:inline-block;width:14px;height:14px;border:2px solid var(--blue);border-right-color:transparent;border-radius:50%;animation:rot .7s linear infinite"></span>';
const perfLine = (lp) => lp ? `📈 성능 아카이브 ${dt(lp.at)} · ${esc(PERF_ST[lp.status] || lp.status)}` : '<span class="muted">📈 성능 아카이브 없음</span>';

// 성능 아카이브(perf_archive.7z)는 PHP 호스팅에서 풀 수 없어서, 브라우저 안의 7-Zip(WASM)으로 풀고 요약만 서버로 보냅니다.
function extractPerf(file, onProg) {
  return new Promise((ok, no) => {
    let w; try { w = new Worker("assets/perf_worker.js"); } catch (e) { return no(e); }
    w.onmessage = (ev) => { const d = ev.data || {}; if (d.type === "progress") onProg(d.stage, d.pct); else if (d.type === "done") { w.terminate(); ok(d.summary); } else if (d.type === "error") { w.terminate(); no(new Error(d.message)); } };
    w.onerror = (e) => { w.terminate(); no(new Error(e.message || "압축 해제 프로그램을 불러오지 못했습니다.")); };
    w.postMessage({ file });
  });
}
// 원본은 호스팅 업로드 한도에 맞춰 조각으로 나눠 올립니다 (보관 90일 뒤 자동 삭제).
async function uploadPerf(eid, file, onProg) {
  const cfg = await api("perf/config");
  if (file.size > cfg.max_bytes) throw new Error(`${file.name}: ${fmtSize(cfg.max_bytes)}보다 커서 올릴 수 없습니다.`);
  let rec = await api(`equipment/${eid}/perf`, { method: "POST", body: { name: file.name, size: file.size, upload: true } });
  if (rec.duplicate) { // 이름·크기가 같은 성능 아카이브가 이미 있음 → 고르게 함
    const p = rec.duplicate, ch = (await dupDecide([{ file: file.name, perf: true, info: `${p.original_name} · ${fmtSize(p.size_bytes)} · ${p.status_label} · 올린 날 ${dt(p.created_at)}` }]))[0];
    if (ch !== "new") return null;
    rec = await api(`equipment/${eid}/perf`, { method: "POST", body: { name: file.name, size: file.size, upload: true, force_dup: true } });
  }
  const cs = rec.chunk_size || cfg.chunk_size;
  let upPct = 0, exPct = 0, exStage = "준비";
  const show = () => onProg(`원본 올리기 ${upPct}% · 압축 풀어 분석 ${exPct}% (${exStage})`);
  const upload = (async () => {
    for (let off = 0; off < file.size; off += cs) {
      for (let t = 1; ; t++) {
        try { const fd = new FormData(); fd.append("chunk", file.slice(off, off + cs), "chunk.bin"); await api(`perf/${rec.id}/chunk?offset=${off}`, { method: "POST", form: fd }); break; }
        catch (e) { if (t >= 4) throw new Error("원본 올리기 실패: " + e.message); await new Promise((r) => setTimeout(r, 1500 * t)); }
      }
      upPct = Math.min(100, Math.round((off + cs) / file.size * 100)); show();
    }
  })();
  upload.catch(() => {});
  let summary;
  try { summary = await extractPerf(file, (st, pc) => { exStage = st; exPct = pc; show(); }); exPct = 100; exStage = "완료"; show(); }
  catch (e) { summary = { archive: file.name, metrics: [], files: [], note: "브라우저에서 압축을 풀지 못했습니다: " + e.message }; }
  await upload;
  onProg(cfg.ai_enabled ? "Claude AI 가 성능 자료를 분석하는 중…" : "규칙 기반으로 분석하는 중…");
  let r = await api(`perf/${rec.id}/summary`, { method: "POST", body: { summary, ai: true } });
  if (!["done", "unreadable", "failed"].includes(r.status)) r = await api(`perf/${rec.id}/analyze`, { method: "POST", body: { ai: true } });
  return r;
}
// 로그 시리얼이 고른 장비와 다를 때: 맞는 장비로 옮기기 / 장비 시리얼 갱신 / 그대로 두기
function serialCheck(log, c) {
  return new Promise((done) => {
    const m = c.match;
    const d = modal(`<h3>${I.warn} 장비 시리얼이 다릅니다</h3>
      <p class="small"><b>${esc(c.file)}</b> 로그의 시리얼은 <b class="mono">${esc(c.log_serial)}</b>인데, 고른 장비 <b>${esc(c.equipment)}</b>의 시리얼은 <span class="mono">${esc(c.equipment_serial)}</span>입니다.</p>
      ${m ? `<div class="hint-box">${I.info}<span>이 시리얼은 ${m.other_customer ? `<b>다른 고객</b> <b>${esc(m.customer)}</b>의 ` : ""}<b>${esc(m.equipment)}</b> (S/N <span class="mono">${esc(m.serial)}</span>) 장비와 맞습니다. 잘못 넣었다면 그 장비로 옮기세요.</span></div>`
        : `<p class="small muted">같은 시리얼을 가진 다른 장비가 없습니다. 컨트롤러·메인보드 교체로 시리얼이 바뀌었다면 장비 시리얼을 로그 값으로 갱신하세요.</p>`}
      <div class="actions"><button class="btn" data-close>그대로 두기</button>
        ${m ? `<button class="btn primary" id="sc-move">${esc(m.customer)} · ${esc(m.equipment)}(으)로 옮기기</button>` : can("equipment.edit") ? `<button class="btn primary" id="sc-upd">장비 시리얼을 ${esc(c.log_serial)}(으)로 갱신</button>` : ""}</div>`);
    $("[data-close]", d).addEventListener("click", () => done());
    $("#sc-move", d) && ($("#sc-move", d).onclick = (e) => busy(e.target, async () => { await api(`logs/${log.id}/move`, { method: "POST", body: { equipment_id: m.equipment_id } }); d.remove(); toast(`${m.customer} · ${m.equipment} 장비로 옮겼습니다.`, "ok"); done(); }));
    $("#sc-upd", d) && ($("#sc-upd", d).onclick = (e) => busy(e.target, async () => { await api(`equipment/${c.equipment_id}/serial`, { method: "POST", body: { serial: c.log_serial } }); d.remove(); toast("장비 시리얼을 갱신했습니다.", "ok"); done(); }));
  });
}
// AutoSupport(body.7z): 브라우저에서 풀어 점검에 쓰는 파일만 텍스트로 묶음 (AutoSupport 가 아니면 isAsup=false)
function extractAsup(file, onProg) {
  return new Promise((ok, no) => {
    let w; try { w = new Worker("assets/asup_worker.js"); } catch (e) { return no(e); }
    w.onmessage = (ev) => { const d = ev.data || {}; if (d.type === "progress") onProg(d.stage); else if (d.type === "done") { w.terminate(); ok(d); } else if (d.type === "error") { w.terminate(); no(new Error(d.message)); } };
    w.onerror = (e) => { w.terminate(); no(new Error(e.message || "압축 해제 프로그램을 불러오지 못했습니다.")); };
    w.postMessage({ file });
  });
}
// AutoSupport 헤더의 생성 시각 "Sun Nov 29 00:26:54 +0900 2026" → 이 PC 시각 "2026-11-29T00:26"
function asupTime(g) {
  const m = String(g || "").match(/^\w+\s+(\w+)\s+(\d+)\s+([\d:]+)\s+([+-]\d{4})\s+(\d{4})$/); if (!m) return "";
  const d = new Date(`${m[1]} ${m[2]} ${m[5]} ${m[3]} GMT${m[4]}`); if (isNaN(d)) return "";
  return new Date(d.getTime() - d.getTimezoneOffset() * 6e4).toISOString().slice(0, 16);
}
// 장비 칸에 넣은 파일: AutoSupport(body.7z)는 로그로, perf_archive.7z 는 성능 분석으로, 나머지는 그 장비의 로그로 보관
async function dropToEquipment(cid, eid, files, collectedAt, box, note) {
  const row = (name, msg) => `<div class="file-row">${SPIN}<b class="grow small">${esc(name)}</b><span class="small muted">${esc(msg)}</span></div>`;
  const z7 = files.filter(isPerfFile), asups = [];
  for (const f of z7) if (/\.7z$/i.test(f.name) && f.size <= 300 * 1048576) {
    box.innerHTML = row(f.name, "AutoSupport 파일인지 확인 중…");
    try { const r = await extractAsup(f, (st) => { box.innerHTML = row(f.name, "AutoSupport 푸는 중 · " + st); }); if (r.isAsup) asups.push({ f, r }); }
    catch (e) { if (/body|asup/i.test(f.name)) throw new Error(`${f.name}: AutoSupport 파일을 풀지 못했습니다. ${e.message}`); }
  }
  const perf = z7.filter((f) => !asups.some((a) => a.f === f)), logs = files.filter((f) => !isPerfFile(f));
  const done = { logs: [], perf: [] };
  const fdLogs = (fs, at, nt, force) => { const fd = new FormData(); fs.forEach((f) => fd.append("files[]", f)); fd.append("equipment_id", eid); if (at) fd.append("collected_at", at); if (nt) fd.append("note", nt); if (force) fd.append("force_dup", "1"); return fd; };
  // 올리고, 같은 내용이 이미 있으면 파일마다 어떻게 할지 고르게 함 (그대로 / 이번 점검으로 다시 쓰기 / 새로 따로 보관 / 빼기)
  // 폴더째 올릴 때 서버 한도(한 번에 파일 20개·전송 크기)를 넘지 않게 나눠 보냄. 중복 확인은 끝난 뒤 한 번에
  const postLogs = async (fs, at, nt, force) => {
    const parts = []; let cur = [], sz = 0;
    for (const f of fs) { if (cur.length && (cur.length >= 10 || sz + f.size > 8 * 1048576)) { parts.push(cur); cur = []; sz = 0; } cur.push(f); sz += f.size; }
    if (cur.length) parts.push(cur);
    const out = [];
    for (let i = 0; i < parts.length; i++) {
      if (parts.length > 1) box.innerHTML = row(`${fs.length}개 파일`, `로그 분석 중… ${i + 1}/${parts.length} 묶음`);
      out.push(...await api(`customers/${cid}/logs`, { method: "POST", form: fdLogs(parts[i], at, nt, force) }));
    }
    return out;
  };
  const sendLogs = async (fs, at, nt) => {
    const up = await postLogs(fs, at, nt);
    for (const l of up) if (l.serial_check) await serialCheck(l, l.serial_check);
    const d = up.filter((l) => l.duplicate); if (!d.length) return up;
    const ch = await dupDecide(d.map((l) => ({ file: l.duplicate, past: l.past, info: `${l.original_name} · ${l.past ? "지난 점검" + (l.used_report?.no ? " · " + l.used_report.no : "") : "이번 점검"} · 수집 ${dt(l.collected_at)}` })));
    const out = up.filter((l) => !l.duplicate), again = [];
    for (let i = 0; i < d.length; i++) { const l = d[i];
      if (ch[i] === "new") { const f = fs.find((x) => x.name === l.duplicate); if (f) again.push(f); }
      else if (ch[i] === "reuse") { await api(`logs/${l.id}/reuse`, { method: "POST" }); l.past = false; out.push(l); }
      else if (ch[i] === "keep") out.push(l); }
    if (again.length) { const up2 = await postLogs(again, at, nt, true); for (const l of up2) if (l.serial_check) await serialCheck(l, l.serial_check); out.push(...up2); toast(`${again.length}개 파일을 새로 따로 보관했습니다.`, "ok"); }
    if (ch.includes("reuse")) toast("고른 지난 점검 로그를 이번 점검으로 다시 씁니다.", "ok");
    return out;
  };
  for (const { f, r } of asups) { // 장비·생성 시각별 로그로 보관 (시각은 AutoSupport 헤더 기준)
    const H = r.header || {}, at = asupTime(H.generated) || collectedAt;
    const name = `ASUP_${(H.hostname || "node").replace(/[^\w.-]/g, "_")}_${(at || nowLocal()).replace(/[-:T]/g, "").slice(0, 12)}.txt`;
    box.innerHTML = row(f.name, "AutoSupport 분석 중…");
    const up = await sendLogs([new File([r.text], name, { type: "text/plain" })], at, [note, `AutoSupport ${f.name}${H.subject ? " · " + H.subject : ""}`].filter(Boolean).join(" · ").slice(0, 480));
    done.logs.push(...up); if (!up.some((l) => !l.duplicate)) continue; toast(`${f.name}: AutoSupport (${H.hostname || "-"} · ${H.model || "-"} · ${(at || "").replace("T", " ")})를 이 장비 로그로 보관했습니다.`, "ok");
  }
  if (logs.length) {
    box.innerHTML = row(logs.length > 3 ? `${logs[0].name} 외 ${logs.length - 1}개` : logs.map((f) => f.name).join(", "), "로그 분석 중…");
    const up = await sendLogs(logs, collectedAt, note); done.logs.push(...up);
    if (up.length && !up.some((l) => l.serial_check)) toastWarnings(up[0]);
    const nl = up.filter((l) => !l.duplicate && !l.etc).length, ne = up.filter((l) => !l.duplicate && l.etc).length;
    if (nl || ne) toast(`${[nl ? `로그 ${nl}개` : "", ne ? `기타 파일 ${ne}개` : ""].filter(Boolean).join(", ")}를 이 장비에 보관했습니다.`, "ok");
  }
  for (const f of perf) {
    box.innerHTML = row(f.name, "준비 중…");
    const r = await uploadPerf(eid, f, (msg) => { box.innerHTML = row(f.name, msg); });
    if (!r) continue; done.perf.push(r); toast(`${f.name}: ${r.status_label}${r.findings_count ? ` · 진단 ${r.findings_count}건` : ""}`, r.status === "done" ? "ok" : "");
  }
  box.innerHTML = "";
  return done;
}
// 오프라인 수집함 자료 1건을 그 장비 로그·성능 아카이브로 올리고 수집함에서 지움 (보관함·수집 화면·[점검 시작] 3단계에서 씀)
async function boxUpload(it, box) {
  box = box || document.createElement("div");
  const f = it.blob instanceof File ? it.blob : new File([it.blob], it.name, { type: it.blob.type || "application/octet-stream" });
  try { const r = await dropToEquipment(it.cid, it.eid, [f], it.collected_at, box, `오프라인 수집함 · ${TYPE_KO[it.type] || ""}`); await OFF.del(it.id); return r; }
  catch (e) { box.innerHTML = `<div class="small" style="color:var(--red-t)">⚠️ ${esc(it.name)}: ${esc(e.message)}</div>`; throw e; }
}
// 이 장비에 내용이 같은 파일이 이미 있을 때 파일마다 고르게 함 → ["keep" | "reuse" | "new" | "skip", …]
//  keep  = 새로 올리지 않고 이미 있는 것을 씀 · reuse = 지난 점검 로그를 이번 점검으로 되돌려 씀 · new = 그래도 새로 따로 보관 · skip = 이번에는 빼기
function dupDecide(items) {
  return new Promise((done) => {
    const opts = (it) => (it.perf ? [["keep", "올리지 않기 (이미 있는 것 그대로)"], ["new", "그래도 새로 따로 보관"]]
      : [...(it.past ? [["reuse", "이미 있는 로그를 이번 점검으로 되돌려 쓰기"]] : []), ["keep", it.past ? "올리지 않기 (지난 점검 그대로 두고 이 보고서에만 쓰기)" : "올리지 않기 (이미 있는 로그 그대로 쓰기)"], ["new", "그래도 새 파일로 따로 보관"], ["skip", "이번에는 빼기"]]);
    const m = modal(`<h3>⚠️ 이미 있는 파일입니다 (${items.length}건)</h3>
      <p class="small muted">이 장비에 내용이 똑같은 파일이 이미 보관되어 있습니다. 파일마다 어떻게 할지 고르세요.</p>
      ${items.map((it, i) => `<div class="dup-row"><b class="small">${esc(it.file)}</b><div class="small muted">이미 있는 파일: ${esc(it.info)}</div>
        <select data-dup="${i}" aria-label="${esc(it.file)} 처리">${opts(it).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join("")}</select></div>`).join("")}
      ${items.length > 1 ? `<div class="row small" style="gap:6px;margin-top:8px">모두 <button class="btn sm" data-dall="keep">올리지 않기</button><button class="btn sm" data-dall="new">새로 보관</button></div>` : ""}
      <div class="actions"><button class="btn primary" id="dup-ok">확인</button></div>`);
    let fin = false; const end = (v) => { if (fin) return; fin = true; ob.disconnect(); m.remove(); done(v); };
    const ob = new MutationObserver(() => { if (!m.isConnected) end(items.map(() => "keep")); }); ob.observe($("#modal-root"), { childList: true });
    $$("[data-dall]", m).forEach((b) => b.onclick = () => $$("[data-dup]", m).forEach((x) => x.value = b.dataset.dall));
    $("#dup-ok", m).onclick = () => end($$("[data-dup]", m).map((x) => x.value));
  });
}
async function perfDetail(id, reload) {
  const p = await api("perf/" + id); const a = p.analysis || {}; const sm = p.summary || {}; const k = a.kpi || {}; const as = sm.asup || null;
  const kp = [["cpu", "CPU 평균(최대 노드)", "%"], ["latency_ms", "지연시간", "ms"], ["disk_util", "디스크 사용률", "%"], ["ops", "IOPS", ""]].filter(([x]) => k[x] != null);
  const m = modal(`<h3>📈 ${esc(p.original_name)}</h3>
    <div class="row small" style="gap:8px;flex-wrap:wrap">${p.verdict ? chip(p.verdict) : ""}<span class="chip gray">${esc(p.status_label)}</span><span class="muted">기간 ${esc(p.period_from || "-")} ~ ${esc(p.period_to || "-")} · ${fmtSize(p.size_bytes)} · 올린 날 ${dt(p.created_at)}</span></div>
    ${as ? `<div class="small muted" style="margin-top:6px">🗄️ ${esc(as.hostname || "")} ${esc(as.model || "")} · ONTAP ${esc(as.os || "-")} ${as.cluster ? "· 클러스터 " + esc(as.cluster) : ""}</div>` : ""}
    ${kp.length ? `<div class="grid g4" style="margin-top:12px">${kp.map(([x, l, u]) => `<div class="card kpi"><div class="l">${l}</div><div class="v" style="font-size:20px">${nfmt(k[x])}${u}</div></div>`).join("")}</div>` : ""}
    ${sm.note ? `<div class="missing" style="margin-top:10px">${esc(sm.note)}</div>` : ""}
    <h3 style="margin-top:14px">분석 의견 ${p.ai_model ? `<span class="chip gray">${esc(p.ai_model)}</span>` : ""}</h3><div class="ai-box">${esc(a.text || "아직 분석 결과가 없습니다.")}</div>
    ${(a.findings || []).length ? `<h3 style="margin-top:14px">진단 ${a.findings.length}건</h3>${a.findings.map((f) => `<div class="finding"><span class="sev ${f.severity}"></span><div><b class="small">${esc(f.title)}</b><div class="small muted">${esc(f.detail || "")}</div><div class="small">→ ${esc(f.recommendation || "")}</div>${guideHtml(f.guide)}</div></div>`).join("")}` : ""}
    ${(sm.metrics || []).length ? `<h3 style="margin-top:14px">성능 지표 (상위 ${Math.min(40, sm.metrics.length)}개)</h3><div style="overflow:auto;max-height:300px"><table class="t"><thead><tr><th>구분</th><th>개체</th><th>카운터</th><th>평균</th><th>P95</th><th>최대</th></tr></thead><tbody>
      ${sm.metrics.slice(0, 40).map((x) => `<tr><td>${esc(PERF_KO[x.group] || x.group)}</td><td class="small">${esc(x.object)}</td><td class="mono small">${esc(x.counter)}${x.unit ? ` (${esc(x.unit)})` : ""}</td><td>${nfmt(x.avg)}</td><td>${nfmt(x.p95)}</td><td>${nfmt(x.max)}</td></tr>`).join("")}</tbody></table></div>` : ""}
    <p class="small muted" style="margin-top:12px">원본 보관: ${p.file_available ? (p.keep_forever ? "<b>계속 보관</b> (자동 삭제 안 함)" : `<b>${esc(p.expires_at)}</b>까지 · 이후 원본만 자동 삭제되고 분석 결과는 남습니다`) : p.file_deleted_at ? `원본 삭제됨 (${esc(p.file_deleted_at)}) · 분석 결과는 남아 있습니다` : "원본 없음"}</p>
    <div class="actions">${can("log.upload") ? `<button class="btn" id="pa-re">다시 분석</button>${p.file_available ? `<button class="btn" id="pa-ext">보관 90일 연장</button><button class="btn" id="pa-keep">${p.keep_forever ? "자동 삭제 다시 켜기" : "계속 보관"}</button>` : ""}` : ""}
      ${p.file_available ? `<a class="btn" href="${apiUrl(`perf/${p.id}/download`)}">⬇ 원본</a>` : ""}${can("log.delete") ? '<button class="btn danger" id="pa-del">삭제</button>' : ""}<button class="btn" data-close>닫기</button></div>`, "wide");
  animate(m);
  const again = async (msg) => { m.remove(); if (msg) toast(msg, "ok"); reload && reload(); perfDetail(id, reload); };
  $("#pa-re", m) && ($("#pa-re", m).onclick = (e) => busy(e.target, async () => { await api(`perf/${id}/analyze`, { method: "POST", body: { ai: true } }); again("다시 분석했습니다."); }));
  $("#pa-ext", m) && ($("#pa-ext", m).onclick = (e) => busy(e.target, async () => { await api("perf/" + id, { method: "PUT", body: { extend_days: 90 } }); again("보관 기간을 90일 늘렸습니다."); }));
  $("#pa-keep", m) && ($("#pa-keep", m).onclick = (e) => busy(e.target, async () => { await api("perf/" + id, { method: "PUT", body: { keep_forever: !p.keep_forever } }); again(p.keep_forever ? "기한이 지나면 자동 삭제됩니다." : "자동 삭제하지 않고 계속 보관합니다."); }));
  $("#pa-del", m) && ($("#pa-del", m).onclick = async () => { if (await confirmBox("성능 아카이브와 분석 결과를 삭제할까요?")) { await api("perf/" + id, { method: "DELETE" }); m.remove(); toast("삭제되었습니다.", "ok"); reload && reload(); } });
}
// 장비 방식: 로그·OS 버전에 '7-Mode'가 있거나 7.x 이면 7-Mode, 아니면 cDOT(ONTAP 9)
const eqMode = (e) => (e && (e.os_mode === "7mode" || /7-mode/i.test(e.os_version || "") || /^[1-7]\./.test(e.os_version || ""))) ? "7mode" : "cdot";
const MODE_KO = { cdot: "cDOT (ONTAP 9)", "7mode": "7-Mode" };
const cmdKey = (kind, mode) => kind + (mode === "7mode" ? "_7mode" : "");
const modeTabs = (mode, attr) => `<div class="tabs mode-tabs">${Object.entries(MODE_KO).map(([k, l]) => `<button ${attr}="${k}" class="${mode === k ? "on" : ""}">${l}</button>`).join("")}</div>`;
// 점검 명령어 (정기점검 = 평시, 특별점검 = 평시 + 상세) · cDOT / 7-Mode 따로
function showCmds(kind, mode = "cdot") {
  const txt = ((S.catalog || {}).cmd_scripts || {})[cmdKey(kind, mode)] || "";
  const m = modal(`<h3>📋 ${MODE_KO[mode]} 점검 명령어</h3>
    ${modeTabs(mode, "data-cm")}
    <div class="tabs"><button data-ck="regular" class="${kind === "regular" ? "on" : ""}">정기점검 (평시)</button><button data-ck="special" class="${kind === "special" ? "on" : ""}">특별점검 (평시 + 상세)</button></div>
    <p class="small muted">장비에 SSH(${mode === "7mode" ? "7-Mode 는 telnet/SSH" : "SSH"})로 접속해 아래 명령어를 실행하고, 화면 출력 전체를 텍스트 파일로 저장해 <b>해당 장비 칸</b>에 넣으세요. 결과는 보고서의 점검 항목 표에 자동으로 채워집니다. 장비 방식(cDOT / 7-Mode)은 로그의 프롬프트로 알아봅니다.</p>
    <textarea id="ckt" readonly style="min-height:340px;font-family:ui-monospace,Consolas,monospace;font-size:12px">${esc(txt)}</textarea>
    <div class="actions"><button class="btn" data-close>닫기</button><button class="btn primary" id="ckc">📋 복사</button></div>`, "wide");
  $$("[data-ck]", m).forEach((b) => b.onclick = () => { m.remove(); showCmds(b.dataset.ck, mode); });
  $$("[data-cm]", m).forEach((b) => b.onclick = () => { m.remove(); showCmds(kind, b.dataset.cm); });
  $("#ckc", m).onclick = async () => {
    try { await navigator.clipboard.writeText(txt); } catch (_) { const t = $("#ckt", m); t.select(); document.execCommand("copy"); }
    toast("명령어를 복사했습니다.", "ok");
  };
}
const bindCmd = (root) => $$("[data-cmd]", root).forEach((b) => b.onclick = () => showCmds(b.dataset.cmd, b.dataset.mode || "cdot"));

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
  v.innerHTML = `<div class="card"><div class="row" style="gap:8px"><select id="lc" style="max-width:280px" aria-label="고객">${custs.map((x) => `<option value="${x.id}" ${x.id === cid ? "selected" : ""}>${x.my_role === "main" ? "[정] " : "[부] "}${esc(x.name)}</option>`).join("")}</select>
    <select id="le" style="max-width:220px" aria-label="장비"><option value="">전체 장비</option>${eqs.map((e) => `<option value="${e.id}">${esc(e.name)}${e.model ? ` (${esc(e.model)})` : ""}</option>`).join("")}</select>
    ${periodHtml("log")}<label class="small row" style="gap:6px"><input type="checkbox" id="shw-d" ${S.showDisposed ? "checked" : ""}> 파기장비 포함</label>
    ${can("report.create") ? `<a class="btn sm primary right" href="#/new/${cid}">＋ 이 고객 점검 시작 (로그 넣기)</a>` : ""}</div>
    <p class="small muted" style="margin:8px 0 0">고객·장비별로 로그와 기타 파일(사진·문서 등)을 시점마다 보관합니다. 아래 <b>파일 올리기</b>에서 넣거나, 오프라인 수집함 자료를 올리거나, <b>[점검 시작] › 3. 장비·로그</b>에서 넣어도 여기에 쌓입니다. 같은 파일이 이미 있으면 어떻게 할지 묻습니다.
      보고서 화면에서 <b>[🔄 로그 초기화]</b>를 누르면 이 고객의 로그가 모두 <span class="chip gray">지난 점검</span>으로 넘어가고, 다음 보고서는 새로 넣은 로그만 자동으로 씁니다. 지난 점검 로그도 [점검 시작] 3단계에서 골라 쓸 수 있습니다.</p></div>
  ${up ? `<div class="grid g2 pair" style="margin-top:14px"><div class="card"><h3>📥 파일 올리기</h3>
      <div class="grid g2"><div><label class="f" for="lu-e">장비</label><select id="lu-e">${eqs.filter((e) => !e.disposed).map((e) => `<option value="${e.id}" ${e.id === luEq ? "selected" : ""}>${esc(e.name)}${e.model ? ` (${esc(e.model)})` : ""}</option>`).join("") || "<option value=''>장비 없음</option>"}</select></div>
        <div><label class="f" for="lu-at">파일에 날짜가 없을 때 수집 일시</label><input type="datetime-local" id="lu-at" value="" title="수집 일시는 파일 안의 PuTTY 헤더·date 출력·AutoSupport 시각에서 읽습니다. 파일에 날짜가 없을 때만 이 값을 씁니다"></div></div>
      <div class="drop" id="lu-drop" style="margin-top:10px;padding:14px"><b>📥 로그 · AutoSupport(body.7z) · perf_archive.7z · 기타 파일(사진·문서 등)</b><div class="small muted">파일이나 <b>폴더</b>를 여기로 끌어다 놓거나 클릭 · 로그가 아닌 파일은 '기타 파일'로 보관만 하고 분석에는 쓰지 않습니다</div>
        <button type="button" class="btn sm" data-dir style="margin-top:8px">📁 폴더 선택해서 올리기</button><input type="file" multiple hidden></div><input type="file" webkitdirectory directory multiple hidden aria-label="올릴 폴더"><div id="lu-st"></div></div>
    <div class="card wz-box"><h3>${I.folder} 오프라인 수집함</h3><div id="lu-box"></div>
      <div class="row" style="gap:6px;margin-top:8px"><button class="btn sm" id="lu-bf">📂 .mrsbox 파일 열기</button><input type="file" id="lu-bff" accept=".mrsbox" multiple hidden><a class="btn sm ghost" href="#/collect/${cid}">오프라인 수집 화면</a></div><div id="lu-bst"></div></div></div>` : ""}
  <div class="card" style="margin-top:14px"><div class="row" style="gap:8px"><h3 style="margin:0">장비별 보관 현황</h3>${eqEd ? '<button class="btn sm right" id="add-eq">＋ 장비 추가</button>' : ""}</div>${eqs.length ? `<div style="overflow:auto;margin-top:10px"><table class="t mlist arch-eq"><thead><tr><th>장비</th><th>이번 점검 로그</th><th>보관 로그</th><th>최근 로그</th><th>성능 아카이브</th><th>관리 IP</th>${eqEd ? "<th></th>" : ""}</tr></thead><tbody>
    ${eqs.map((e) => `<tr class="click${e.disposed ? " is-off" : ""}${e.id === luEq ? " picked" : ""}${S.luOpen[cid] === e.id ? " open" : ""}" data-eqrow="${e.id}" title="${!e.disposed && up ? "눌러서 파일 올리기 장비로 고르고, 이 장비에 올린 로그 보기" : "눌러서 이 장비에 올린 로그 보기"}"><td><b>${esc(e.name)}</b> ${eqClassChip(e)}${maintOffChip(e)}${e.disposed ? ' <span class="chip gray">파기</span>' : ""}<div class="small muted">${esc(e.model || "-")} · S/N ${esc(e.serial || "-")}</div></td>
      <td data-l="이번 점검">${e.n_cur_logs ? `<span class="chip sent">${e.n_cur_logs}건 준비됨</span>` : '<span class="small muted">없음</span>'}</td>
      <td class="small" data-l="보관 로그">${e.n_logs ? `${e.n_logs}건${e.n_logs > e.n_cur_logs ? ` <span class="muted">(지난 점검 ${e.n_logs - e.n_cur_logs})</span>` : ""}` : '<span class="muted">-</span>'}</td>
      <td class="small" data-l="최근 로그">${e.last_log ? `${healthCell({ crit: e.last_log.crit, warn: e.last_log.warn })} <span class="muted">${esc(e.last_log.at)}</span>` : '<span class="muted">-</span>'}</td>
      <td class="small" data-l="성능">${e.last_perf ? perfLine(e.last_perf) : '<span class="muted">-</span>'}</td>
      <td class="small mono" data-l="관리 IP">${esc(e.mgmt_host || (e.access || {}).cluster_mgmt || "-")}</td>${eqEd ? `<td style="white-space:nowrap">${e.disposed ? `<button class="btn sm" data-lrs="${e.id}">복원</button>` : `<button class="btn sm" data-led="${e.id}">수정</button><button class="btn sm danger" data-lrm="${e.id}">삭제</button>`}</td>` : ""}</tr>
      <tr class="eq-logs" data-eqlogs="${e.id}" ${S.luOpen[cid] === e.id ? "" : "hidden"}><td colspan="${eqCols}"><div class="eq-logs-in"></div></td></tr>`).join("")}</tbody></table></div>` : `<div class="empty" style="margin-top:10px">장비가 없습니다.${eqEd ? " [＋ 장비 추가]로 등록하세요." : ""}</div>`}</div>
  <div class="card" style="margin-top:14px"><div class="row" style="gap:8px"><h3 style="margin:0">로그 보관함</h3><div class="tabs arch-tabs" role="tablist">${[["all", "전체"], ["cur", "이번 점검"], ["past", "지난 점검"]].map(([k, l]) => `<button role="tab" data-lt="${k}" class="${S.logTab === k ? "on" : ""}" aria-selected="${S.logTab === k}">${l}</button>`).join("")}</div></div><div id="tl" style="margin-top:10px"></div></div>
  <div class="card" style="margin-top:14px"><h3>📈 성능 아카이브 (perf_archive)</h3><div id="pl"></div></div>`;
  $("#lc").onchange = () => location.hash = "#/logs/" + $("#lc").value;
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
    const useCell = (l) => `${!l.past ? '<span class="chip sent">이번 점검</span>' : '<span class="chip gray">지난 점검</span>'}${l.etc ? "" : (l.used_in || []).length ? ` ${usedLinks(l)}` : ' <span class="small muted">보고서에 안 씀</span>'}`;
    const arch = c.can_archive_logs;
    $("#tl").innerHTML = ((del || arch) && shown.length ? `<div class="row arch-bulk" style="gap:6px"><label class="small row" style="gap:6px"><input type="checkbox" id="lg-all"> 보이는 ${shown.length}건 모두 고르기</label>
      ${arch ? '<button class="btn sm" id="lg-arch" disabled title="지우지 않고 지난 점검으로 보관">고른 로그를 지난 점검으로</button><button class="btn sm ghost" id="lg-unarch" disabled>고른 로그를 이번 점검으로</button>' : ""}${del ? `<button class="btn sm danger" id="lg-del" disabled>고른 로그 삭제</button>${nPast ? `<button class="btn sm ghost danger" id="lg-del-past">지난 점검 로그 모두 삭제</button>` : ""}<button class="btn sm ghost danger right" id="lg-del-all">이 고객 로그 모두 삭제</button>` : ""}</div>` : "")
      + (shown.length ? `<div style="overflow:auto"><table class="t mlist arch-log"><thead><tr>${del || arch ? '<th class="ck"></th>' : ""}<th>수집 일시</th><th>장비</th><th>파일</th><th>상태</th><th>보고서 사용</th><th></th></tr></thead><tbody>
      ${Object.entries(byMon).sort(([a], [b]) => a === "?" ? -1 : b === "?" ? 1 : b.localeCompare(a)).map(([m, ls]) => `<tr class="grp"><td colspan="${del || arch ? 7 : 6}">${del || arch ? `<label class="row" style="display:inline-flex;gap:6px;cursor:pointer"><input type="checkbox" data-lmon="${m}" aria-label="${m === "?" ? "수집일자 미확인" : esc(m.replace("-", "년 ")) + "월"} 로그 모두 고르기">` : ""}${m === "?" ? '수집일자 미확인 <span class="small muted">(파일에 날짜가 없음 · [입력]으로 넣어 주세요)</span>' : esc(m.replace("-", "년 ")) + "월"} <span class="muted">· ${ls.length}건</span>${del || arch ? "</label>" : ""}</td></tr>
      ${ls.map((l) => `<tr class="${l.past ? "is-past" : ""}">${del || arch ? `<td class="ck"><input type="checkbox" data-lsel="${l.id}" data-mon="${m}" data-past="${l.past ? 1 : 0}" aria-label="${esc(l.original_name)} 고르기"></td>` : ""}
        <td class="small nowrap" data-l="수집 일시">${l.etc ? esc(l.collected_at.replace("T", " ").slice(0, 16)) : colAt(l)} ${colEditBtn(l)}</td>
        <td class="small" data-l="장비">${l.equipment_name ? esc(l.equipment_name) : up ? `<select class="small" data-as="${l.id}" aria-label="장비 지정"><option value="">장비 지정…</option>${eqs.filter((e) => !e.disposed).map((e) => `<option value="${e.id}">${esc(e.name)}</option>`).join("")}</select>` : '<span style="color:var(--red-t)">장비 미지정</span>'}</td>
        <td data-l="파일"><b class="small fname" title="${esc(l.original_name)}">${l.etc ? "📎 " : ""}${esc(l.original_name)}</b><div class="small muted">${fmtBytes(l.size_bytes)}${l.etc ? "" : ` · Aggr ${l.summary.aggregates} · Vol ${l.summary.volumes}${l.summary.failed_disks ? " · ❗Failed Disk " + l.summary.failed_disks : ""}`}${l.note ? ` · ${esc(l.note.slice(0, 40))}` : ""}</div></td>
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
    $$("[data-lrm]", v).forEach((b) => b.onclick = () => removeEquipment(eqs.find((x) => x.id === +b.dataset.lrm), again));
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
        <td data-l="파일"><b class="small fname" title="${esc(l.original_name)}">${l.etc ? "📎 " : ""}${esc(l.original_name)}</b><div class="small muted">${fmtBytes(l.size_bytes)}${l.etc ? "" : ` · Aggr ${l.summary.aggregates} · Vol ${l.summary.volumes}${l.summary.failed_disks ? " · ❗Failed Disk " + l.summary.failed_disks : ""}`}${l.note ? ` · ${esc(l.note.slice(0, 40))}` : ""}</div></td>
        <td data-l="상태">${l.etc ? '<span class="chip gray">기타 파일</span>' : chip(l.summary.status)}</td>
        <td data-l="보고서">${!l.past ? '<span class="chip sent">이번 점검</span>' : '<span class="chip gray">지난 점검</span>'}${l.etc ? "" : (l.used_in || []).length ? (l.used_in || []).map((r) => ` <a class="chip normal" href="#/report/${r.id}" title="이 로그를 분석에 쓴 보고서 · 점검일 ${esc(r.date || "")}">${esc(r.no)}${r.date ? ` · ${esc(r.date.slice(0, 7))}` : ""}</a>`).join("") : ' <span class="small muted">보고서에 안 씀</span>'}</td>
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
  $$("[data-eqrow]", v).forEach((tr) => tr.onclick = (e) => { if (e.target.closest("a, button, select, input")) return; pickEq(+tr.dataset.eqrow); openEq(+tr.dataset.eqrow); });
  if (S.luOpen[cid] && eqs.some((e) => e.id === S.luOpen[cid])) eqLogs(S.luOpen[cid]);
  // 장비 등록현황에서 장비를 눌러 들어온 경우: 그 장비 줄로 스크롤하고 강조
  if (S.luFocus) { const fid = S.luFocus, tr = $(`[data-eqrow="${fid}"]`, v); S.luFocus = null;
    if (tr) { pickEq(fid); setTimeout(() => { tr.scrollIntoView({ behavior: "smooth", block: "start" }); tr.classList.add("flash"); }, 200); } }
  if (up) {
    const refresh = async () => { const st = $("#lu-st").innerHTML; await pageLogs(v, cid); if (st && $("#lu-st")) $("#lu-st").innerHTML = ""; };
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

async function logDetail(id) {
  const l = await api("logs/" + id);
  const p = l.parsed || {}; const a = l.analysis;
  const m = modal(`<h3>📄 ${esc(l.original_name)}</h3><div class="row">${ring(a.score, a.status, 70)}<div><div>${chip(a.status, a.status_label)}</div>
    <div class="small muted" style="margin-top:6px">모델 ${esc(p.system?.model || "-")} · OS ${esc(p.system?.os_version || "-")} · S/N ${esc(p.system?.serial || "-")}</div></div></div>
    <div class="tabs" style="margin-top:14px"><button class="on" data-tab="f">진단</button><button data-tab="a">Aggregate</button><button data-tab="v">Volume</button><button data-tab="e">이벤트</button></div>
    <div data-pane="f">${a.findings.map((f) => `<div class="finding"><span class="sev ${f.severity}"></span><div><b>${esc(f.title)}</b><div class="small muted">${esc(f.detail)}</div><div class="small">→ ${esc(f.recommendation)}</div>${guideHtml(f.guide)}</div></div>`).join("") || '<div class="ok-box">이상 없음</div>'}</div>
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
  const inp = (d) => `<div${d.multi ? ' style="grid-column:1 / -1"' : ""}><label class="f">${esc(d.label)}</label>${d.multi ? `<textarea data-fin="${d.key}" ${d.eq_id ? `data-eq="${d.eq_id}"` : ""} rows="3" class="${String(d.value).trim() ? "" : "fx-new"}" ${ro}>${esc(d.value)}</textarea>` : `<input type="text" data-fin="${d.key}" ${d.eq_id ? `data-eq="${d.eq_id}"` : ""} value="${esc(d.value)}" class="${String(d.value).trim() ? "" : "fx-new"}" ${ro}>`}</div>`;
  const tbl = (t) => `<label class="f" style="margin-top:10px">${esc(t.title || "표")} <span class="small muted">(열: ${esc(t.columns.join(" | "))}${t.repeat ? " · 장비 줄 아래에 붙습니다" : ""})</span></label>${t.history ? '<p class="small muted" style="margin:0 0 4px">과거 점검 줄을 넣거나 고칠 수 있습니다. 이번 점검 줄(점검일·작업자)은 보고서를 만들 때 자동으로 맨 아래에 붙고, 같은 일자의 줄을 직접 적으면 적은 대로 나옵니다.</p>' : ""}<textarea data-fx="${t.i}" rows="${Math.min(14, t.rows.length + 2)}" placeholder="${esc(t.columns.join(" | "))}  ← 한 줄에 한 행, 칸은 | 로 나눔" ${ro}>${esc(t.rows.map((r) => r.join(" | ")).join("\n"))}</textarea>`;
  const eqIds = [...new Set([...I.eq.map((d) => d.eq_id), ...T.filter((t) => t.eq_id).map((t) => t.eq_id)])];
  const eqName = (id) => (I.eq.find((d) => d.eq_id === id) || T.find((t) => t.eq_id === id) || {}).eq || "";
  const empty = [...I.report, ...I.eq].filter((d) => !String(d.value).trim()).length;
  return `<div class="card" style="margin-top:16px" id="fx-card"><div class="row"><h3 style="margin:0">📋 고객 전용 양식 · 작성 시 입력</h3><span class="small muted">${esc(R.form?.name || "")} · 로그로 채울 수 없는 칸과 표의 줄을 적습니다. 저장한 뒤 [보고서 생성]을 다시 누르면 파일에 들어갑니다</span>
      ${empty ? `<span class="chip warning right">빈 칸 ${empty}개</span>` : ""}${editable ? `<button class="btn primary sm ${empty ? "" : "right"}" id="fx-save2">입력 저장</button>` : ""}</div>
    ${R.form_carried ? `<p class="small" id="fx-carried" style="color:var(--amber-t);margin:8px 0 0">지난 보고서 ${esc(R.form_carried)} 에 넣은 값을 이어받았습니다. 이번 점검 값이 맞는지 확인하고 고친 뒤 저장하세요.</p>` : ""}
    ${I.report.length ? `<div class="grid g3" style="margin-top:10px">${I.report.map(inp).join("")}</div>` : ""}
    ${T.filter((t) => !t.eq_id).map(tbl).join("")}
    ${eqIds.map((id, k) => `<details class="fx-eq" ${k === 0 || eqIds.length <= 2 ? "open" : ""}><summary><b>${esc(eqName(id))}</b> <span class="small muted">입력 칸 ${I.eq.filter((d) => d.eq_id === id).length}개 · 표 ${T.filter((t) => t.eq_id === id).length}개</span></summary>
      ${I.eq.some((d) => d.eq_id === id) ? `<div class="grid g3" style="margin-top:8px">${I.eq.filter((d) => d.eq_id === id).map(inp).join("")}</div>` : ""}${T.filter((t) => t.eq_id === id).map(tbl).join("")}</details>`).join("")}
    ${editable ? '<div class="row" style="margin-top:10px"><button class="btn primary right" id="fx-save">입력 저장</button></div>' : ""}</div>`;
}

// ───────────────────────── 고객 전용 양식 ─────────────────────────
// ───────────────────────── 고객 전용 양식 (AI 재현 양식) ─────────────────────────
const FORM_ACCENT = { blue: "#4A7FB0", navy: "#2F4A66", teal: "#3E8A8A", green: "#5A9A7B", plum: "#7A5C8E", slate: "#5F6B7A" };
const FORM_SEC = { heading: "큰 제목", kv: "이름-값 표", table: "표", visual: "육안 점검", findings: "진단 결과", health: "종합 판정·장비 헬스", aggr: "Aggregate 현황 (로그)", volumes: "볼륨 현황 (로그)", disks: "디스크 구성 (로그)", steps: "작업 절차", text: "글 상자", signature: "확인·서명", spacer: "빈 여백", page_break: "다음 장으로", eq_start: "장비별 반복 시작", eq_end: "장비별 반복 끝", cover: "표지" };
const FORM_STEPS = [["analyze", "원본 구조 분석", "쪽·표·칸을 하나씩 읽고, 로그로 채울 칸과 작성 때 입력할 칸을 나눕니다"], ["build", "양식 설계 만들기", "분석한 구조대로 MRS 양식을 만듭니다"], ["verify", "원본과 대조·보완", "원본과 쪽마다 견주어 빠진 칸·잘못 연결된 칸을 고칩니다"]];
/* 깊은 AI 분석을 단계별로 돌리며 진행 상황을 보여 줍니다. 끝나면 마지막 양식(f)을 돌려줍니다 */
async function formDeepRun(id, hint, box) {
  const st = {}; let f = null;
  const show = (cur, err) => { box.innerHTML = `<div class="fdeep">${FORM_STEPS.map(([k, t, d], i) => `<div class="fd-step ${st[k] || ""}"><i>${st[k] === "done" ? "✓" : st[k] === "run" ? '<span class="spin"></span>' : i + 1}</i><div><b>${t}</b><div class="small muted">${st[k] === "run" ? d + " (단계마다 1~4분)" : st[k] === "err" ? esc(err) : st[k] === "done" && f?.deep?.steps?.[k] ? esc(f.deep.steps[k].model + " · " + f.deep.steps[k].at) : d}</div></div></div>`).join("")}</div>`; };
  for (const [k] of FORM_STEPS) {
    st[k] = "run"; show();
    try { f = await api(`forms/${id}/ai-deep`, { method: "POST", body: { step: k, hint } }); st[k] = "done"; show(); }
    catch (e) { st[k] = "err"; show(k, e.message); throw e; }
  }
  return f;
}
/* AI 가 원본을 분석한 결과: 칸마다 어디서 채우는지 */
function formDeepView(f) {
  const A = f.deep?.analysis; if (!A) return "";
  const L = f.src_labels || {}, cls = { log: "normal", report: "sent", input: "warning", rows: "warning", visual: "review", ai: "sent", fixed: "gray", sign: "gray", company: "gray" };
  const chip = (x) => `<span class="chip ${cls[x.source] || "gray"}">${esc(L[x.source] || x.source)}</span>${x.scope === "eq" ? ' <span class="chip gray">장비별</span>' : ""}`;
  const cnt = (k) => A.fields.filter((x) => x.source === k).length + A.tables.filter((x) => x.source === k).length;
  const notes = Object.entries(f.deep.steps || {}).flatMap(([k, v]) => [...(v.changes || []).map((x) => "✓ " + x), ...(v.not_done || []).map((x) => "△ " + x)]);
  return `<div class="fsec fdeep-view"><div class="row"><b>✦ AI 원본 분석</b><span class="small muted">${esc(A.doc_kind)}${A.customer ? " · 고객 " + esc(A.customer) : ""}${A.submitter ? " · 제출 " + esc(A.submitter) : ""}</span></div>
    <p class="small" style="margin:2px 0">${esc(A.summary)}</p>
    <div class="row" style="gap:6px;flex-wrap:wrap">${["log", "report", "input", "rows", "visual", "ai"].filter(cnt).map((k) => `<span class="chip ${cls[k]}">${esc(L[k])} ${cnt(k)}</span>`).join("")}${A.repeat.exists ? `<span class="chip gray">장비마다 반복: ${esc(A.repeat.pages || A.repeat.unit)}</span>` : ""}</div>
    <details><summary class="small">쪽별 구성 (${A.pages.length}쪽)</summary><table class="t" style="margin-top:6px"><tbody>${A.pages.map((p) => `<tr><td class="small" style="white-space:nowrap">${p.no}쪽</td><td class="small"><b>${esc(p.role)}</b></td><td class="small muted">${p.items.map(esc).join(" · ")}</td></tr>`).join("")}</tbody></table></details>
    <details><summary class="small">칸별 채우는 방법 (칸 ${A.fields.length}개 · 표 ${A.tables.length}개)</summary><div style="overflow:auto;max-height:420px"><table class="t" style="margin-top:6px"><thead><tr><th>쪽</th><th>위치</th><th>칸</th><th>원본 예시</th><th>채우는 방법</th><th>이유</th></tr></thead><tbody>
      ${A.fields.map((x) => `<tr><td class="small">${x.page || ""}</td><td class="small muted">${esc(x.section)}</td><td class="small"><b>${esc(x.label)}</b></td><td class="small muted">${esc(x.example)}</td><td class="small" style="white-space:nowrap">${chip(x)}</td><td class="small muted">${esc(x.why)}</td></tr>`).join("")}
      ${A.tables.map((x) => `<tr><td class="small">${x.page || ""}</td><td class="small muted">표</td><td class="small"><b>${esc(x.title)}</b></td><td class="small muted">${esc(x.columns.join(" | "))}</td><td class="small" style="white-space:nowrap">${chip(x)}</td><td class="small muted">${esc(x.why)}</td></tr>`).join("")}</tbody></table></div></details>
    ${notes.length || A.cautions.length ? `<details><summary class="small">AI 가 남긴 말 (${notes.length + A.cautions.length})</summary><div class="small" style="margin-top:6px">${[...notes, ...A.cautions.map((x) => "※ " + x)].map(esc).join("<br>")}</div></details>` : ""}</div>`;
}
const formTypeLabel = (t) => t ? (S.catalog.report_types[t] || t) : "모든 보고서";
/* 양식 첫 장 모양을 작은 그림으로 (설계만 보고 그립니다. 값은 {{치환자}} 대신 예시 글자) */
function formThumb(spec, w = 200) {
  const acc = FORM_ACCENT[spec.accent] || FORM_ACCENT.blue, k = w / 400;
  const ph = (s) => esc(String(s || "").replace(/\{\{\s*([\w.]+)\s*\}\}/g, (_, x) => ({ customer_name: "예시 고객사", inspection_date: "2026-11-30", report_no: "MRS-001" }[x] || "····")));
  const cells = (n, head) => `<div class="fr${head ? " h" : ""}">${"<i></i>".repeat(Math.max(1, Math.min(n, 8)))}</div>`;
  const ttl = (s) => s.title ? `<div class="fs" style="border-color:${acc}">${ph(s.title)}</div>` : "";
  const body = (spec.sections || []).map((s) => {
    if (s.type === "heading") return `<div class="fhd" style="color:${acc};border-color:${acc}">${ph(s.text)}</div>`;
    if (s.type === "kv") return ttl(s) + `<div class="ftb">${s.rows.slice(0, 6).reduce((a, r, i) => (s.cols === 2 ? (i % 2 ? a : a.concat([[r, s.rows[i + 1]]])) : a.concat([[r]])), []).map((p) => `<div class="fr kv">${p.map((r) => r ? `<b>${ph(r[0])}</b><i>${ph(r[1])}</i>` : "<b></b><i></i>").join("")}</div>`).join("")}</div>`;
    if (s.type === "table") return ttl(s) + `<div class="ftb">${s.columns.length ? `<div class="fr h">${s.columns.slice(0, 8).map((c) => `<i>${ph(c)}</i>`).join("")}</div>` : ""}${[...(s.rows || []).slice(0, 3).map((r) => `<div class="fr">${r.slice(0, 8).map((c) => `<i>${ph(c)}</i>`).join("")}</div>`), ...(s.repeat ? [cells(s.columns.length || (s.row || []).length), cells(s.columns.length || (s.row || []).length)] : [])].join("")}</div>`;
    if (s.type === "visual") return ttl(s) + `<div class="ftb"><div class="fr h"><i>점검 항목</i><i>System 1</i><i>System 2</i></div>${(s.items || Object.keys(S.formHelp?.visual || {}).slice(0, 12)).slice(0, 6).map((x) => `<div class="fr"><i>${esc((s.labels || {})[x] || (S.formHelp?.visual || {})[x] || x)}</i><i class="ok">정상</i><i class="ok">정상</i></div>`).join("")}</div>`;
    if (s.type === "findings") return ttl(s) + `<div class="ftb"><div class="fr h">${(s.columns || ["장비", "등급", "구분", "진단 내용", "권고 조치"]).map((c) => `<i>${esc(c)}</i>`).join("")}</div>${cells(5)}</div>`;
    if (s.type === "text") return ttl(s) + `<div class="ftx" style="border-color:${acc}"><span></span><span></span><span style="width:60%"></span></div>`;
    if (s.type === "signature") return ttl(s) + `<div class="ftb"><div class="fr kv"><b>${esc((s.labels || {}).company || "회사명")}</b><i>${esc(spec.company?.name || "DATANEX")}</i><b>${esc((s.labels || {}).contact || "연락처")}</b><i></i></div><div class="fr kv"><b>${esc((s.labels || {}).engineer || "점검자")}</b><i>${s.engineer_sign ? '<span class="fsign">✍ 서명</span>' : "(서명)"}</i><b>${esc((s.labels || {}).customer || "고객 확인")}</b><i style="text-align:right">(서명)</i></div></div>`;
    if (s.type === "page_break") return '<div class="fpb"></div>';
    if (s.type === "spacer") return `<div style="height:${Math.round(Math.min(s.size || 1, 30) * 12)}px"></div>`;
    if (s.type === "cover") return `<div class="fcover"><b>${ph(s.title || spec.title)}</b><span style="color:${acc}">[예시 고객사]</span>${(s.lines || []).map((l) => `<small>${ph(l)}</small>`).join("")}<em>${esc(spec.company?.name || "DATANEX")}</em></div><div class="fpb"></div>`;
    if (s.type === "eq_start") return `<div class="fpb"></div><div class="feq" style="color:${acc};border-color:${acc}">▼ 장비마다 반복${s.title ? " · " + ph(s.title) : ""}</div>`;
    if (s.type === "eq_end") return `<div class="feq" style="color:${acc};border-color:${acc}">▲ 반복 끝</div>`;
    if (["aggr", "volumes", "disks", "health", "steps"].includes(s.type)) { const c = s.columns ? s.columns.map((x) => x[0]) : { aggr: ["Aggr", "Total", "Used", "%", "Avail"], volumes: ["Volume", "Total", "Used", "%", "Inode"], disks: ["구분", "전체", "OS", "데이터", "스페어"], health: ["장비", "판정", "점수", "HW", "용량"], steps: ["No.", "단계", "작업", "세부", "분"] }[s.type]; return `<div class="fs" style="border-color:${acc}">${ph(s.title || FORM_SEC[s.type])}</div><div class="ftb"><div class="fr h">${c.slice(0, 8).map((x) => `<i>${esc(x)}</i>`).join("")}</div>${cells(c.length)}${cells(c.length)}</div>`; }
    return "";
  }).join("");
  return `<div class="fth" style="width:${w}px;height:${Math.round(w * 1.414)}px" aria-hidden="true"><div class="fth-in" style="transform:scale(${k})">
    <div class="fcv"><div class="fbar" style="background:${acc}"></div><div style="flex:1;min-width:0"><div class="ft">${esc(spec.title)}</div><div class="fsub">${esc([spec.subtitle, "예시 고객사", "2026-11-30"].filter(Boolean).join(" · "))}</div></div><div class="fco">${spec.company?.logo ? `<img src="${apiUrl("forms/logo/" + spec.company.logo)}" alt="">` : esc(spec.company?.name || "DATANEX")}</div></div>${body}</div></div>`;
}
function formThumbBig(f) {
  const m = modal(`<h3>${esc(f.name)}</h3><div style="display:flex;justify-content:center;overflow:auto;max-height:70vh">${formThumb(f.spec, Math.min(520, innerWidth - 80))}</div>
    <p class="small muted">설계 모양을 줄여 그린 그림입니다. 실제 글자·값은 미리보기 파일에서 확인하세요.</p>
    <div class="actions">${f.id ? `<a class="btn" href="${apiUrl(`forms/${f.id}/preview`)}&fmt=pdf" target="_blank" rel="noopener">PDF 미리보기</a>` : ""}<button class="btn primary" data-close>닫기</button></div>`, "wide");
  return m;
}

async function pageTemplates(v, arg) {
  if (!S.formHelp) S.formHelp = await api("forms/help");
  if (arg && /^\d+$/.test(arg)) return formEditor(v, +arg);
  const tab = S.tplTab || "forms";
  v.innerHTML = `<div class="tabs">${[["forms", "고객 전용 양식"], ["status", "양식 선택 현황"], ["legacy", "치환자 양식 (파일에 {{ }} 직접 넣기)"]].map(([k, l]) => `<button data-tt="${k}" class="${tab === k ? "on" : ""}">${l}</button>`).join("")}</div><div id="tt-box"></div>`;
  $$("[data-tt]", v).forEach((b) => b.onclick = () => { S.tplTab = b.dataset.tt; route(); });
  const box = $("#tt-box", v);
  if (tab === "legacy") return legacyTemplates(box);
  if (tab === "status") return formStatus(box);
  const [forms, custs] = await Promise.all([api("forms"), api("customers?scope=all")]);
  const ed = can("template.manage");
  box.innerHTML = `<div class="card"><div class="row"><div class="grow"><h3 style="margin:0">양식</h3><p class="small muted" style="margin:4px 0 0">고객이 쓰던 고객 전용 양식(PPT·엑셀·워드·PDF·사진)을 올리면 AI 가 같은 구조로 다시 만들고, 글꼴·색·간격은 MRS 표준으로 다듬습니다. 고객에게 양식을 지정하면 그때부터 새로 만드는 보고서가 그 양식으로 함께 만들어집니다(PPT·엑셀·PDF).</p></div>
    ${ed ? '<button class="btn primary sm" id="fm-new">＋ 양식 만들기</button>' : ""}${can("customer.edit") ? '<button class="btn sm" id="fm-sel">고객에 양식 지정</button>' : ""}</div>
    <div class="fgrid" style="margin-top:14px">${forms.map((f) => `<div class="fcard"><button class="fth-btn" data-big="${f.id}" aria-label="${esc(f.name)} 크게 보기">${formThumb(f.spec, 168)}</button>
      <div class="fmeta"><b>${esc(f.name)}</b><div class="small muted">${f.customer_name ? esc(f.customer_name) + " 전용" : "공용"} · ${esc(formTypeLabel(f.report_type))}</div>
        <div class="small muted">쓰는 고객 ${f.selected_by}곳 · 작성 보고서 ${f.reports}건</div><div class="small muted">${dt(f.updated_at)} ${esc(f.updated_by || "")}${f.ai_model ? " · AI" : ""}</div>
        <div class="row" style="gap:4px;margin-top:6px"><a class="btn sm" href="#/templates/${f.id}">${ed ? "열기·수정" : "보기"}</a>${ed ? `<button class="btn sm" data-cp="${f.id}">복사</button><button class="btn sm danger" data-del="${f.id}">삭제</button>` : ""}</div></div></div>`).join("")
      || `<div class="empty" style="grid-column:1/-1"><div class="big">🗂</div>아직 만든 고객 전용 양식이 없습니다.${ed ? " [＋ 양식 만들기]에서 고객 전용 양식 파일을 올려 보세요." : ""}</div>`}</div></div>`;
  $$("[data-big]", v).forEach((b) => b.onclick = () => formThumbBig(forms.find((f) => f.id === +b.dataset.big)));
  $("#fm-new") && ($("#fm-new").onclick = () => formCreate(custs));
  $("#fm-sel") && ($("#fm-sel").onclick = () => formSelect(null, custs, forms));
  $$("[data-cp]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { const f = await api(`forms/${b.dataset.cp}/copy`, { method: "POST", body: {} }); toast("복사했습니다.", "ok"); location.hash = "#/templates/" + f.id; }));
  $$("[data-del]", v).forEach((b) => b.onclick = async () => {
    const f = forms.find((x) => x.id === +b.dataset.del);
    if (!(await confirmBox(`'${f.name}' 양식을 삭제할까요?${f.selected_by ? ` 이 양식을 쓰는 고객 ${f.selected_by}곳은 표준 양식으로 돌아갑니다.` : ""}${f.reports ? " 이미 만든 보고서는 그대로 둡니다." : ""}`))) return;
    try { await api("forms/" + f.id, { method: "DELETE" }); toast("삭제했습니다.", "ok"); route(); } catch (e) { toast(e.message, "err"); }
  });
}
function formCreate(custs) {
  const ai = S.formHelp.ai;
  const m = modal(`<h3>고객 전용 양식 만들기</h3>
    <label class="f">고객이 쓰던 양식 파일 <span class="small muted">(PPT·엑셀·워드·PDF·사진, 15MB 이하. 비우면 표준 양식으로 시작)</span></label>
    <div class="drop" id="fdrop"><b id="ffn">파일을 끌어다 놓거나 클릭</b><input type="file" id="ff" accept=".pptx,.xlsx,.docx,.pdf,.png,.jpg,.jpeg" hidden></div>
    <div class="grid g2"><div><label class="f">양식 이름 <span class="small muted">(비우면 양식 제목)</span></label><input type="text" id="fn"></div>
      <div><label class="f">고객 전용 <span class="small muted">(비우면 공용)</span></label><select id="fc"><option value="">공용</option>${custs.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">보고서 종류</label><select id="ft"><option value="">모든 보고서</option>${Object.entries(S.catalog.report_types).filter(([k]) => k !== "custom").map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select></div>
      <div><label class="f">AI 로 재현</label><label class="row small" style="gap:6px;margin-top:8px"><input type="checkbox" id="fa" ${ai ? "checked" : "disabled"}> ${ai ? "AI(Claude)가 원본을 깊게 분석해 만들기" : "AI 키가 없어 규칙으로 만듭니다"}</label></div></div>
    ${ai ? '<p class="small muted" style="margin:4px 0 0">샘플을 넣으면 AI 가 ① 쪽·표·칸을 하나씩 분석 → ② 양식 만들기 → ③ 원본과 대조·보완 순서로 처리합니다 (3~10분). 로그로 채울 칸과 보고서 작성 때 입력할 칸을 나누어 주고, 만든 뒤에는 AI 와 대화하며 고칠 수 있습니다.</p>' : ""}
    <div id="fdeep-box"></div>
    <label class="f">AI 에게 덧붙일 말 <span class="small muted">(선택)</span></label><input type="text" id="fh" placeholder="예: 2페이지 '조치 내역' 표는 장비별로 한 줄씩">
    <p class="small muted">원본 파일 내용이 AI 로 보내집니다. PPT·엑셀·워드는 고객사 이름을 {{customer_name}} 으로 바꿔 보내고, PDF·사진은 그대로 보냅니다. 'AI 사용 안 함' 고객 전용 양식은 AI 로 보내지 않습니다.</p>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="fs">만들기</button></div>`);
  let file = null;
  setupDrop($("#fdrop", m), $("#ff", m), (fs) => { file = fs[0]; $("#ffn", m).textContent = "📎 " + file.name; });
  $("#fs", m).onclick = (e) => busy(e.target, async () => {
    const fd = new FormData(); fd.append("name", $("#fn", m).value.trim()); if ($("#fc", m).value) fd.append("customer_id", $("#fc", m).value); fd.append("report_type", $("#ft", m).value);
    const deep = $("#fa", m).checked && !!file;
    fd.append("use_ai", $("#fa", m).checked ? "1" : "0"); fd.append("deep", deep ? "1" : "0"); fd.append("hint", $("#fh", m).value); if (file) fd.append("file", file);
    e.target.closest(".modal").querySelector("#fs").innerHTML = '<span class="spin"></span> ' + (deep ? "AI 가 분석하고 있습니다…" : "양식을 읽고 있습니다…");
    let f = await api("forms", { method: "POST", form: fd });
    if (f.deep_pending) {
      $$("input, select, .drop", m).forEach((x) => { x.disabled = true; x.style.pointerEvents = "none"; });
      try { f = await formDeepRun(f.id, $("#fh", m).value, $("#fdeep-box", m)); }
      catch (err) { m.remove(); toast("AI 분석이 중간에 멈췄습니다: " + err.message + " 양식 화면의 [AI 로 다시 깊게 분석]으로 이어서 할 수 있습니다.", "err"); location.hash = "#/templates/" + f.id; return; }
      m.remove(); toast("AI 가 양식을 만들었습니다. 분석 결과와 미리보기를 확인하고, 다른 곳은 AI 와 대화하며 고치세요.", "ok"); location.hash = "#/templates/" + f.id; return;
    }
    m.remove(); toast(f.warning || "양식을 만들었습니다. 미리보기로 확인하고, 다른 곳은 고치거나 AI 와 대화하며 바꾸세요.", f.warning ? "err" : "ok"); location.hash = "#/templates/" + f.id;
    if (f.ai_notes && (f.ai_notes.changes.length || f.ai_notes.not_done.length)) setTimeout(() => modal(`<h3>AI 가 양식을 만들며 한 일</h3><div class="ai-chat"><div class="bot">${f.ai_notes.changes.map((x) => "✓ " + esc(x)).join("<br>") || "원본 그대로 옮겼습니다."}${f.ai_notes.not_done.length ? `<div class="nd">${f.ai_notes.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : ""}</div></div><div class="actions"><button class="btn primary" data-close>확인</button></div>`), 900);
  });
}
/* 고객에게 양식 지정 (양식마다 썸네일, 누르면 크게) */
async function formSelect(cid, custs, forms, done) {
  custs = custs || await api("customers?scope=all"); forms = (forms || await api("forms"));
  let pick = null;
  const m = modal(`<h3>고객 전용 양식 지정</h3>
    <div class="grid g2"><div><label class="f">고객 <span class="req">*</span></label><select id="sc-c"><option value="">고객 선택</option>${custs.map((c) => `<option value="${c.id}" ${c.id === cid ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">보고서 종류</label><select id="sc-t"><option value="">모든 보고서</option>${Object.entries(S.catalog.report_types).filter(([k]) => k !== "custom").map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select></div></div>
    <label class="f">양식 <span class="small muted">(그림을 누르면 고르기, 🔍 는 크게 보기)</span></label><div class="fgrid sm" id="sc-g"></div>
    <label class="f">메모 <span class="small muted">(선택)</span></label><input type="text" id="sc-n" placeholder="예: 2027년 계약부터 고객 전용 양식 사용">
    <div class="hint-box" style="margin-top:10px">${I.info}<span>지정한 시점 이후 새로 만드는 보고서부터 이 양식으로 작성됩니다. 이미 만든 보고서는 그대로입니다. 표준 MRS 보고서도 늘 함께 만들어집니다.</span></div>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sc-s">지정</button></div>`, "wide");
  const draw = () => {
    const c = +$("#sc-c", m).value, t = $("#sc-t", m).value;
    const list = forms.filter((f) => (!f.customer_id || f.customer_id === c) && (!f.report_type || !t || f.report_type === t));
    $("#sc-g", m).innerHTML = `<div class="fcard pick ${pick === 0 ? "on" : ""}" data-pk="0"><div class="fth std" style="width:132px;height:187px"><span>MRS 표준 보고서<br><small>(고객 전용 양식 없음)</small></span></div><div class="fmeta"><b>표준 양식만</b><div class="small muted">고객 전용 양식 해제</div></div></div>`
      + list.map((f) => `<div class="fcard pick ${pick === f.id ? "on" : ""}" data-pk="${f.id}" tabindex="0" role="radio" aria-checked="${pick === f.id}">${formThumb(f.spec, 132)}<div class="fmeta"><b>${esc(f.name)}</b><div class="small muted">${f.customer_name ? "전용" : "공용"} · ${esc(formTypeLabel(f.report_type))}</div><button class="btn sm ghost" data-zoom="${f.id}">🔍 크게</button></div></div>`).join("");
    $$("[data-pk]", m).forEach((x) => x.onclick = (e) => { if (e.target.closest("[data-zoom]")) return; pick = +x.dataset.pk; draw(); });
    $$("[data-zoom]", m).forEach((x) => x.onclick = () => formThumbBig(forms.find((f) => f.id === +x.dataset.zoom)));
  };
  $("#sc-c", m).onchange = draw; $("#sc-t", m).onchange = draw; draw();
  $("#sc-s", m).onclick = (e) => busy(e.target, async () => {
    const c = +$("#sc-c", m).value; if (!c) throw new Error("고객을 고르세요."); if (pick === null) throw new Error("양식을 고르세요.");
    await api(`customers/${c}/forms`, { method: "POST", body: { report_type: $("#sc-t", m).value, form_id: pick || null, note: $("#sc-n", m).value } });
    m.remove(); toast(pick ? "양식을 지정했습니다. 지금부터 새로 만드는 보고서에 적용됩니다." : "표준 양식으로 되돌렸습니다.", "ok"); done ? done() : route();
  });
}
async function formStatus(box) {
  const [d, forms, custs] = await Promise.all([api("form-selections"), api("forms"), api("customers?scope=all")]);
  const byId = Object.fromEntries(forms.map((f) => [f.id, f]));
  box.innerHTML = `<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:14px">
      <div class="card kpi"><div class="v">${d.with_form}</div><div class="l">고객 전용 양식을 쓰는 고객</div></div><div class="card kpi"><div class="v">${d.customers - d.with_form}</div><div class="l">표준 양식만 쓰는 고객</div></div>
      <div class="card kpi"><div class="v">${forms.length}</div><div class="l">만든 고객 전용 양식</div></div></div>
    <div class="card"><div class="row"><h3 style="margin:0">양식 선택 현황</h3><span class="small muted">고객·보고서 종류별로 지금 적용 중인 양식</span>${can("customer.edit") ? '<button class="btn primary sm right" id="st-add">고객에 양식 지정</button>' : ""}</div>
    <div style="overflow:auto"><table class="t" style="margin-top:10px"><thead><tr><th>고객</th><th>보고서 종류</th><th>적용 양식</th><th>지정일</th><th>지정한 사람</th><th style="text-align:center">지정 후 작성 보고서</th><th>메모</th><th></th></tr></thead><tbody>
    ${d.current.map((r) => `<tr><td><a href="#/customers/${r.customer_id}"><b>${esc(r.customer_name)}</b></a></td><td>${esc(formTypeLabel(r.report_type))}</td>
      <td>${r.form_id ? `<span class="row" style="gap:8px">${byId[r.form_id] ? `<button class="fth-btn" data-big="${r.form_id}" aria-label="양식 크게 보기">${formThumb(byId[r.form_id].spec, 40)}</button>` : ""}<span><b>${esc(r.form_name)}</b>${r.form_deleted ? ' <span class="chip gray">삭제됨</span>' : ""}</span></span>` : '<span class="muted">표준 양식</span>'}</td>
      <td class="small">${dt(r.selected_at)}</td><td class="small">${esc(r.selected_by)}</td><td style="text-align:center">${r.form_id ? r.reports_since + "건" : "-"}</td><td class="small muted">${esc(r.note)}</td>
      <td style="white-space:nowrap"><button class="btn sm" data-hist="${r.customer_id}">기록</button>${can("customer.edit") ? `<button class="btn sm" data-chg="${r.customer_id}">변경</button>` : ""}</td></tr>`).join("")
      || '<tr><td colspan="8" class="muted">아직 양식을 지정한 고객이 없습니다. 모든 고객이 표준 양식으로 작성합니다.</td></tr>'}</tbody></table></div></div>`;
  $$("[data-big]", box).forEach((b) => b.onclick = () => formThumbBig(byId[+b.dataset.big]));
  $("#st-add") && ($("#st-add").onclick = () => formSelect(null, custs, forms));
  $$("[data-chg]", box).forEach((b) => b.onclick = () => formSelect(+b.dataset.chg, custs, forms));
  $$("[data-hist]", box).forEach((b) => b.onclick = async () => {
    const h = await api(`customers/${b.dataset.hist}/forms`);
    modal(`<h3>양식 지정 기록</h3><table class="t"><thead><tr><th>지정일</th><th>보고서 종류</th><th>양식</th><th>지정한 사람</th><th>메모</th></tr></thead><tbody>${h.history.map((r) => `<tr><td class="small">${dt(r.selected_at)}</td><td>${esc(formTypeLabel(r.report_type))}</td><td>${r.form_id ? esc(r.form_name) : '<span class="muted">표준 양식</span>'}</td><td class="small">${esc(r.selected_by)}</td><td class="small muted">${esc(r.note)}</td></tr>`).join("")}</tbody></table><div class="actions"><button class="btn primary" data-close>닫기</button></div>`, "wide");
  });
}
/* 양식 편집: 왼쪽 썸네일·미리보기·AI 명령·기록, 오른쪽 섹션 편집 */
async function formEditor(v, id) {
  const [f, custs] = await Promise.all([api("forms/" + id), api("customers?scope=all")]);
  const ed = can("template.manage"); let spec = JSON.parse(JSON.stringify(f.spec)); let dirty = false;
  const H = S.formHelp;
  const lines = (rows, sep = " | ") => (rows || []).map((r) => r.join(sep)).join("\n");
  const unl = (t, n) => t.split("\n").map((x) => x.trim()).filter(Boolean).map((x) => x.split("|").map((c) => c.trim()));
  const secHtml = (s, i) => {
    const inp = (k, val, ph = "") => `<input type="text" data-f="${k}" data-i="${i}" value="${esc(val || "")}" placeholder="${esc(ph)}" ${ed ? "" : "readonly"}>`;
    let b = "";
    if (s.type === "heading") b = inp("text", s.text, "예: 1. 고객 정보");
    else if (s.type === "spacer") b = `<label class="f">여백 크기</label><div class="row" style="gap:6px;align-items:center"><input type="number" data-f="size" data-i="${i}" value="${s.size || 1}" min="0.2" max="30" step="0.1" style="width:90px" ${ed ? "" : "readonly"}><span class="small">cm</span>${ed ? [0.5, 1, 2, 5, 10].map((x) => `<button class="btn sm ghost" data-sz="${x}" data-i="${i}">${x}cm</button>`).join("") : ""}</div><p class="small muted">바로 위 블록과 아래 블록 사이에 세로로 빈 공간을 둡니다 (최대 30cm, PPT·엑셀·PDF 공통). 남은 쪽보다 크면 다음 내용은 다음 장에서 시작합니다.</p>`;
    else if (s.type === "cover") b = `<label class="f">표지 제목 <span class="small muted">(비우면 문서 제목)</span></label>${inp("title", s.title, "예: 정기점검 보고서")}<label class="f">덧붙일 줄 <span class="small muted">(선택, 한 줄에 하나. 예: {{inspection_date}})</span></label><textarea data-f="clines" data-i="${i}" rows="2" ${ed ? "" : "readonly"}>${esc((s.lines || []).join("\n"))}</textarea><p class="small muted">맨 앞에 표지 한 장을 둡니다. 큰 제목, [고객명], 제출 회사가 자동으로 들어가고 본문은 다음 장부터 시작합니다.</p>`;
    else if (s.type === "eq_start") b = `<label class="f">장비 첫머리 제목 <span class="small muted">(선택)</span></label>${inp("title", s.title, "예: - 점검 내용 -")}<p class="small muted">여기부터 [장비별 반복 끝]까지를 장비마다 새 장에 되풀이합니다. 안에서는 {{eq.model}}·{{eq.in.키}} 같은 장비 값을 쓰고, 로그 표는 그 장비만 나옵니다.</p>`;
    else if (s.type === "eq_end") b = "";
    else if (s.type !== "page_break") b = `<label class="f">제목</label>${inp("title", s.title, "표 위 작은 제목 (선택)")}`;
    if (s.type === "aggr" || s.type === "volumes") b += `<label class="f">열 <span class="small muted">('머리글 = 필드' 를 | 로 나눔. 비우면 MRS 기본 열. 필드: ${s.type === "aggr" ? "name, node, total, used, avail, pct, state, blank" : "name, node, aggr, total, used, avail, pct, inode, state, blank"})</span></label><input type="text" data-f="dcols" data-i="${i}" value="${esc((s.columns || []).map((c) => c[0] + " = " + c[1]).join(" | "))}" placeholder="볼륨명 = name | 전체용량(GB) = total | 사용량(GB) = used" ${ed ? "" : "readonly"}>
      <div class="row small" style="gap:14px"><label class="row" style="gap:6px"><input type="checkbox" data-f="unitgb" data-i="${i}" ${s.unit === "gb" ? "checked" : ""} ${ed ? "" : "disabled"}> 용량을 GB 숫자로만</label>${s.type === "volumes" ? `<label class="row" style="gap:6px">볼륨 수 <input type="number" data-f="limit" data-i="${i}" value="${s.limit || 10}" min="1" max="50" style="width:70px" ${ed ? "" : "readonly"}></label>` : ""}</div><p class="small muted">값은 로그에서 읽은 것만 넣습니다. blank 열은 빈칸으로 둡니다.</p>`;
    if (["disks", "health", "steps"].includes(s.type)) b += '<p class="small muted">보고서마다 MRS 가 자동으로 채웁니다.</p>';
    if (s.type === "kv") b += `<label class="f">한 줄에 '이름 | 값' <span class="small muted">(값에 {{치환자}})</span></label><textarea data-f="kvrows" data-i="${i}" rows="${Math.min(10, s.rows.length + 1)}" ${ed ? "" : "readonly"}>${esc(lines(s.rows))}</textarea>
      <label class="row small" style="gap:6px"><input type="checkbox" data-f="cols" data-i="${i}" ${s.cols === 2 ? "checked" : ""} ${ed ? "" : "disabled"}> 한 줄에 두 쌍씩</label>`;
    if (s.type === "table") b += `<label class="f">머리줄 <span class="small muted">(칸은 | 로 나눔)</span></label><input type="text" data-f="columns" data-i="${i}" value="${esc(s.columns.join(" | "))}" ${ed ? "" : "readonly"}>
      <label class="row small" style="gap:6px;margin-top:6px"><input type="checkbox" data-f="repeat" data-i="${i}" ${s.repeat ? "checked" : ""} ${ed ? "" : "disabled"}> 장비마다 한 줄씩 (아래 줄 모양)</label>
      <label class="row small" style="gap:6px"><input type="checkbox" data-f="history" data-i="${i}" ${s.history ? "checked" : ""} ${ed ? "" : "disabled"}> 점검 이력 표 (과거 줄은 보고서에서 넣고 고치며, 이번 점검 줄은 자동으로 붙음)</label>
      ${s.repeat ? `<input type="text" data-f="row" data-i="${i}" value="${esc((s.row || []).join(" | "))}" placeholder="{{eq.seq}} | {{eq.model}} | {{eq.serial}}" ${ed ? "" : "readonly"}>` : ""}
      <label class="f">고정된 줄 <span class="small muted">(한 줄에 한 행, 칸은 |)</span></label><textarea data-f="rows" data-i="${i}" rows="${Math.min(8, (s.rows || []).length + 1)}" ${ed ? "" : "readonly"}>${esc(lines(s.rows))}</textarea>`;
    if (s.type === "visual") b += `<label class="f">넣을 항목과 양식에 쓰는 이름</label><div class="grid g2" style="gap:4px">${Object.entries(H.visual).map(([k, l]) => `<label class="row small" style="gap:6px"><input type="checkbox" data-vk="${k}" data-i="${i}" ${!s.items || s.items.includes(k) ? "checked" : ""} ${ed ? "" : "disabled"}><input type="text" data-vl="${k}" data-i="${i}" value="${esc((s.labels || {})[k] || "")}" placeholder="${esc(l)}" ${ed ? "" : "readonly"}></label>`).join("")}</div>`;
    if (s.type === "text") b += `<label class="f">내용</label><textarea data-f="text" data-i="${i}" rows="3" ${ed ? "" : "readonly"}>${esc(s.text || "")}</textarea>`;
    if (s.type === "findings") b += '<p class="small muted">MRS 진단 결과(장비·등급·구분·내용·권고)가 자동으로 들어갑니다.</p>';
    if (s.type === "signature") b += `<p class="small muted">회사·연락처·점검자(서명)·고객 확인(서명) 칸이 자동으로 들어갑니다.</p>
      <label class="row small" style="gap:6px"><input type="checkbox" data-f="engineer_sign" data-i="${i}" ${s.engineer_sign ? "checked" : ""} ${ed ? "" : "disabled"}> 점검자 칸에 엔지니어 서명 이미지 넣기</label>
      <p class="small muted" style="margin:2px 0 0 22px">서명은 [사용자 관리]에서 사람마다 올립니다. 서명을 올리지 않은 엔지니어는 '(서명)' 글자로 나옵니다.</p>`;
    return `<div class="fsec"><div class="row"><span class="chip gray">${i + 1}</span><b>${FORM_SEC[s.type]}</b>${ed ? `<span class="right"></span><button class="btn sm ghost" data-mv="${i}" data-d="-1" aria-label="위로">▲</button><button class="btn sm ghost" data-mv="${i}" data-d="1" aria-label="아래로">▼</button><button class="btn sm ghost danger" data-rm="${i}" aria-label="섹션 삭제">✕</button>` : ""}</div>${b}</div>`;
  };
  const draw = () => {
    const co = spec.company && spec.company.mode === "other" ? spec.company : null;
    v.innerHTML = `<div class="row" style="margin-bottom:12px"><a class="btn sm" href="#/templates">← 고객 전용 양식</a><h2 style="font-size:18px;margin:0 8px">${esc(f.name)}</h2>${f.source_name ? `<span class="small muted">원본 ${f.has_source ? `<a href="${apiUrl(`forms/${f.id}/source`)}">${esc(f.source_name)}</a>` : esc(f.source_name)}</span>` : ""}
      <span class="right small muted" id="fe-dirty">${dirty ? "● 저장하지 않은 변경" : ""}</span>${ed ? '<button class="btn primary" id="fe-save">저장</button>' : ""}</div>
    <div class="grid fe-grid">
      <div class="card fe-left"><button class="fth-btn" id="fe-big" aria-label="크게 보기">${formThumb(spec, 300)}</button>
        <div class="row" style="gap:6px;margin-top:10px;flex-wrap:wrap"><span class="small muted">예시 내용으로 미리보기</span><button class="btn sm" data-pv="pdf">PDF</button><button class="btn sm" data-pv="pptx">PPT</button><button class="btn sm" data-pv="xlsx">엑셀</button></div>
        ${ed ? `<h3 style="margin-top:18px">AI 와 대화하며 수정</h3>${H.ai && f.has_source ? `<button class="btn sm" id="fe-deep" style="width:100%;margin-bottom:8px">✦ AI 로 원본 다시 깊게 분석${f.deep?.analysis ? "" : " (아직 분석 전)"}</button>` : ""}${H.ai ? `${(f.chat || []).length ? `<div class="ai-chat" id="fe-chat">${f.chat.map((c) => `<div class="me">${esc(c.cmd)}</div><div class="bot">${(c.changes || []).map((x) => "✓ " + esc(x)).join("<br>") || "변경 없음"}${(c.not_done || []).length ? `<div class="nd">${c.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : ""}</div>`).join("")}</div>` : '<p class="small muted">이전 대화를 기억합니다. "아까 그 표", "원본처럼" 같은 말도 알아듣습니다. 번호는 오른쪽 구성의 번호입니다.</p>'}
          <textarea id="fe-ai" rows="3" placeholder="예: 원본 엑셀처럼 3장으로 나눠 줘 / 2번 표에 '계약 번호' 칸 추가 (Ctrl+Enter 로 보내기)"></textarea>
          <div class="row" style="gap:4px;flex-wrap:wrap;margin-top:6px">${["색을 남색으로 바꿔 줘", "서명 칸 이름을 '고객사 확인'으로", "장비 표에 설치 위치 칸 추가", "육안 점검을 다음 장에서 시작"].map((x) => `<button class="btn sm ghost" data-ex="${esc(x)}">${esc(x)}</button>`).join("")}</div>
          <button class="btn primary" id="fe-ai-go" style="margin-top:8px;width:100%">AI 에게 보내기</button><p class="small muted">AI 가 고친 결과를 전/후 그림으로 먼저 보여 드리고, [적용]을 눌러야 저장됩니다. 적용한 뒤에도 수정 기록에서 되돌릴 수 있습니다.</p>` : '<p class="small muted">AI 키가 없어 AI 명령을 쓸 수 없습니다. 오른쪽에서 직접 고치세요.</p>'}` : ""}
        <h3 style="margin-top:18px">수정 기록</h3>${f.history.length ? `<div class="fe-hist">${f.history.map((h, i) => `<div class="row small"><span class="grow">${esc(h.at)} ${esc(h.by)}<br><span class="muted">${esc(h.note)} 이전</span></span>${ed ? `<button class="btn sm" data-rs="${i}">되돌리기</button>` : ""}</div>`).join("")}</div>` : '<p class="small muted">아직 수정 기록이 없습니다.</p>'}
      </div>
      <div class="card"><div class="grid g2">
        <div><label class="f">양식 이름</label><input type="text" id="fe-name" value="${esc(f.name)}" ${ed ? "" : "readonly"}></div>
        <div><label class="f">문서 제목</label><input type="text" id="fe-title" value="${esc(spec.title)}" ${ed ? "" : "readonly"}></div>
        <div><label class="f">부제</label><input type="text" id="fe-sub" value="${esc(spec.subtitle)}" ${ed ? "" : "readonly"}></div>
        <div><label class="f">강조 색</label><div class="row" style="gap:6px;margin-top:4px">${Object.entries(FORM_ACCENT).map(([k, c]) => `<button class="swatch ${spec.accent === k ? "on" : ""}" data-ac="${k}" style="background:${c}" aria-label="${k}" ${ed ? "" : "disabled"}></button>`).join("")}</div></div>
        <div><label class="f">고객 전용</label><select id="fe-cust" ${ed ? "" : "disabled"}><option value="">공용</option>${custs.map((c) => `<option value="${c.id}" ${c.id === f.customer_id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
        <div><label class="f">보고서 종류</label><select id="fe-type" ${ed ? "" : "disabled"}><option value="">모든 보고서</option>${Object.entries(S.catalog.report_types).filter(([k]) => k !== "custom").map(([k, l]) => `<option value="${k}" ${k === f.report_type ? "selected" : ""}>${l}</option>`).join("")}</select></div></div>
        <div class="fsec" style="margin-top:14px"><div class="row"><b>제출 회사</b><span class="small muted">이 양식으로 낸 보고서의 머리말·바닥글·서명 칸에 나오는 회사</span></div>
          <div class="row" style="gap:16px;margin-top:6px"><label class="row small" style="gap:6px"><input type="radio" name="fe-co" value="self" ${co ? "" : "checked"} ${ed ? "" : "disabled"}> 자사 (DATANEX · 시스템 설정의 회사 정보)</label>
            <label class="row small" style="gap:6px"><input type="radio" name="fe-co" value="other" ${co ? "checked" : ""} ${ed ? "" : "disabled"}> 다른 회사 이름으로 제출</label></div>
          ${co ? `<div class="grid g2" style="margin-top:8px">
            <div><label class="f">회사명 <span class="req">*</span></label><input type="text" data-co="name" value="${esc(co.name || "")}" placeholder="예: OO정보통신" ${ed ? "" : "readonly"}></div>
            <div><label class="f">주소</label><input type="text" data-co="address" value="${esc(co.address || "")}" ${ed ? "" : "readonly"}></div>
            <div><label class="f">대표 전화 <span class="small muted">(비우면 엔지니어 연락처)</span></label><input type="text" data-co="tel" value="${esc(co.tel || "")}" ${ed ? "" : "readonly"}></div>
            <div><label class="f">이메일 <span class="small muted">(비우면 엔지니어 이메일)</span></label><input type="text" data-co="email" value="${esc(co.email || "")}" ${ed ? "" : "readonly"}></div></div>
            <label class="f">로고 <span class="small muted">(선택, PNG·JPG. 없으면 회사명을 글자로 넣습니다)</span></label>
            <div class="row" style="gap:10px;align-items:center"><div class="sign-pv">${co.logo ? `<img src="${apiUrl("forms/logo/" + co.logo)}" alt="${esc(co.name)} 로고">` : '<span class="small muted">로고 없음</span>'}</div>
              ${ed ? `<input type="file" id="fe-logo" accept="image/png,image/jpeg" aria-label="로고 파일">${co.logo ? '<button class="btn sm ghost danger" id="fe-logo-rm">로고 빼기</button>' : ""}` : ""}</div>
            ${!co.name ? '<p class="small" style="color:var(--amber-t)">회사명을 적어야 다른 회사로 저장됩니다.</p>' : ""}` : ""}
        </div>
        ${formDeepView(f)}
        <div class="fsec" style="margin-top:8px"><div class="row"><b>작성 시 입력 칸</b><span class="small muted">로그로 알 수 없어 엔지니어가 보고서를 만들 때 채우는 칸. 같은 고객의 다음 보고서에는 지난 값이 이어집니다</span></div>
          <textarea id="fe-inputs" rows="${Math.min(12, (spec.inputs || []).length + 2)}" placeholder="키 | 이름 | 장비별 또는 보고서 | 기본값(선택)   예: cpu | CPU | 장비별" ${ed ? "" : "readonly"}>${esc((spec.inputs || []).map((x) => [x.key, x.label, x.scope === "eq" ? "장비별" : "보고서", (x.multi ? "여러줄 " : "") + (x.default || "")].join(" | ").replace(/ \| $/, "")).join("\n"))}</textarea>
          <p class="small muted">양식 안에서는 장비별 칸을 {{eq.in.키}}, 보고서 칸을 {{in.키}} 로 씁니다. 줄 수가 달라지는 표(점검 이력·LUN·IP 등)는 '고정된 줄'을 비운 표로 두면 보고서 화면에서 줄을 넣습니다.</p></div>
        <h3 style="margin-top:16px">구성 <span class="small muted">(위에서 아래 순서로 그려집니다)</span></h3>
        <div id="fe-secs">${spec.sections.map(secHtml).join("")}</div>
        ${ed ? `<div class="row" style="gap:6px;margin-top:8px"><select id="fe-addt" style="width:auto">${Object.entries(FORM_SEC).map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select><button class="btn sm" id="fe-add">＋ 섹션 추가</button><button class="btn sm ghost right" id="fe-json">고급: 설계 JSON</button></div>` : ""}
        <details style="margin-top:14px"><summary class="small">쓸 수 있는 {{치환자}} 보기</summary><table class="t" style="margin-top:6px">${Object.entries(H.placeholders).filter(([k]) => !/^eq\d|eqN/.test(k)).map(([k, d]) => `<tr><td class="mono small">{{${esc(k)}}}</td><td class="small">${esc(d)}</td></tr>`).join("")}
          ${Object.entries(H.eq).map(([k, d]) => `<tr><td class="mono small">{{${esc(k)}}}</td><td class="small">${esc(d)} <span class="muted">(장비마다 한 줄 표에서)</span></td></tr>`).join("")}</table></details>
      </div></div>`;
    bind();
  };
  const mark = () => { dirty = true; const d = $("#fe-dirty"); if (d) d.textContent = "● 저장하지 않은 변경"; const t = $("#fe-big"); if (t) t.innerHTML = formThumb(spec, 300); };
  const save = async (note) => { const r = await api("forms/" + id, { method: "PUT", body: { name: $("#fe-name").value.trim(), customer_id: +$("#fe-cust").value || null, report_type: $("#fe-type").value, spec, note } }); Object.assign(f, r); spec = JSON.parse(JSON.stringify(r.spec)); dirty = false; return r; };
  const bind = () => {
    $("#fe-big").onclick = () => formThumbBig({ ...f, spec });
    $$("[data-pv]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { if (dirty && ed) { await save("미리보기 전 저장"); draw(); } window.open(apiUrl(`forms/${id}/preview`) + "&fmt=" + b.dataset.pv, b.dataset.pv === "pdf" ? "_blank" : "_self"); }));
    if (!ed) return;
    $("#fe-save").onclick = (e) => busy(e.target, async () => { await save("직접 수정"); toast("저장했습니다.", "ok"); draw(); });
    $("#fe-title").oninput = (e) => { spec.title = e.target.value; mark(); };
    $("#fe-sub").oninput = (e) => { spec.subtitle = e.target.value; mark(); };
    $("#fe-inputs").oninput = (e) => { spec.inputs = e.target.value.split("\n").map((l) => l.split("|").map((c) => c.trim())).filter((r) => /^[a-z][a-z0-9_]*$/.test(r[0] || "")).map((r) => { const d = r[3] || "", multi = /^여러줄/.test(d); return { key: r[0], label: r[1] || r[0], scope: /장비|eq/.test(r[2] || "") ? "eq" : "report", ...(multi ? { multi: true } : {}), ...(d.replace(/^여러줄\s*/, "") ? { default: d.replace(/^여러줄\s*/, "") } : {}) }; }); mark(); };
    $("#fe-deep") && ($("#fe-deep").onclick = async () => {
      if (!(await confirmBox("원본 샘플을 AI 가 처음부터 다시 깊게 분석해 양식을 새로 만듭니다 (3~10분). 지금 구성은 수정 기록에 남아 되돌릴 수 있습니다. 진행할까요?"))) return;
      if (dirty) await save("AI 깊은 분석 전 저장");
      const m = modal(`<h3>AI 깊은 분석</h3><div id="fdeep-box"></div><p class="small muted">창을 닫지 말고 기다려 주세요.</p>`);
      try { await formDeepRun(id, $("#fe-ai") ? $("#fe-ai").value.trim() : "", $("#fdeep-box", m)); m.remove(); toast("AI 가 양식을 다시 만들었습니다.", "ok"); } catch (e) { m.remove(); toast(e.message, "err"); }
      route();
    });
    ["#fe-name", "#fe-cust", "#fe-type"].forEach((s) => $(s).addEventListener("change", mark));
    $$('[name="fe-co"]', v).forEach((r) => r.onchange = () => { if (r.value === "other") spec.company = { mode: "other", name: "", ...(spec.company || {}) }; else delete spec.company; mark(); draw(); });
    $$("[data-co]", v).forEach((el) => el.oninput = () => { spec.company[el.dataset.co] = el.value; mark(); });
    $("#fe-logo") && ($("#fe-logo").onchange = (e) => busy(e.target, async () => {
      const file = e.target.files[0]; if (!file) return; const fd = new FormData(); fd.append("file", file);
      const r = await api("forms/logo", { method: "POST", form: fd }); spec.company.logo = r.logo; mark(); draw(); toast("로고를 넣었습니다. [저장]을 눌러 확정하세요.", "ok");
    }));
    $("#fe-logo-rm") && ($("#fe-logo-rm").onclick = () => { delete spec.company.logo; mark(); draw(); });
    $$("[data-ac]", v).forEach((b) => b.onclick = () => { spec.accent = b.dataset.ac; $$("[data-ac]", v).forEach((x) => x.classList.toggle("on", x === b)); mark(); });
    $$("[data-f]", v).forEach((el) => {
      const ev = el.type === "checkbox" ? "change" : "input";
      el.addEventListener(ev, () => {
        const s = spec.sections[+el.dataset.i], k = el.dataset.f;
        if (k === "kvrows") s.rows = unl(el.value).map((r) => [r[0] || "", r.slice(1).join(" | ")]);
        else if (k === "cols") s.cols = el.checked ? 2 : 1;
        else if (k === "columns") s.columns = el.value.split("|").map((c) => c.trim()).filter((c, j, a) => c || j < a.length - 1);
        else if (k === "row") s.row = el.value.split("|").map((c) => c.trim());
        else if (k === "rows") s.rows = unl(el.value);
        else if (k === "size") s.size = Math.max(0.2, Math.min(30, +el.value || 1));
        else if (k === "clines") s.lines = el.value.split("\n").map((x) => x.trim()).filter(Boolean).slice(0, 4);
        else if (k === "history") { if (el.checked) s.history = true; else delete s.history; }
        else if (k === "dcols") { const c = el.value.split("|").map((x) => x.split("=").map((y) => y.trim())).filter((x) => x.length === 2 && x[1]); if (c.length) s.columns = c; else delete s.columns; }
        else if (k === "unitgb") { if (el.checked) s.unit = "gb"; else delete s.unit; }
        else if (k === "limit") s.limit = Math.max(1, Math.min(50, +el.value || 10));
        else if (k === "engineer_sign") { if (el.checked) s.engineer_sign = true; else delete s.engineer_sign; }
        else if (k === "repeat") { s.repeat = el.checked ? "equipment" : undefined; if (el.checked && !s.row) s.row = s.columns.map(() => ""); mark(); return draw(); }
        else s[k] = el.value;
        mark();
      });
    });
    $$("[data-vk]", v).forEach((el) => el.onchange = () => { const s = spec.sections[+el.dataset.i]; s.items = $$(`[data-vk][data-i="${el.dataset.i}"]`, v).filter((x) => x.checked).map((x) => x.dataset.vk); mark(); });
    $$("[data-vl]", v).forEach((el) => el.oninput = () => { const s = spec.sections[+el.dataset.i]; s.labels = s.labels || {}; if (el.value.trim()) s.labels[el.dataset.vl] = el.value.trim(); else delete s.labels[el.dataset.vl]; mark(); });
    $$("[data-sz]", v).forEach((b) => b.onclick = () => { spec.sections[+b.dataset.i].size = +b.dataset.sz; mark(); draw(); });
    $$("[data-mv]", v).forEach((b) => b.onclick = () => { const i = +b.dataset.mv, j = i + +b.dataset.d; if (j < 0 || j >= spec.sections.length) return; [spec.sections[i], spec.sections[j]] = [spec.sections[j], spec.sections[i]]; dirty = true; draw(); });
    $$("[data-rm]", v).forEach((b) => b.onclick = () => { spec.sections.splice(+b.dataset.rm, 1); dirty = true; draw(); });
    $("#fe-add").onclick = () => {
      const t = $("#fe-addt").value;
      if (t === "cover") { if (!spec.sections.some((x) => x.type === "cover")) spec.sections.unshift({ type: "cover", title: "", lines: [] }); dirty = true; draw(); return; }
      spec.sections.push({ heading: { type: t, text: "새 제목" }, kv: { type: t, title: "", cols: 1, rows: [["항목", ""]] }, table: { type: t, title: "", columns: ["항목", "내용"], rows: [] }, text: { type: t, title: "", text: "" }, spacer: { type: t, size: 1 } }[t] || { type: t, title: t === "page_break" ? undefined : FORM_SEC[t] });
      dirty = true; draw(); $("#fe-secs").lastElementChild?.scrollIntoView({ block: "center" });
    };
    $("#fe-json").onclick = () => {
      const m = modal(`<h3>양식 설계 (JSON)</h3><p class="small muted">익숙한 분만 고치세요. 저장하면 형식을 검사해 맞지 않는 부분은 빼고 저장합니다.</p><textarea id="fj" class="mono" rows="22" style="font-size:12px">${esc(JSON.stringify(spec, null, 2))}</textarea>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="fj-ok">적용</button></div>`, "wide");
      $("#fj-ok", m).onclick = () => { try { spec = JSON.parse($("#fj", m).value); m.remove(); dirty = true; draw(); } catch (e) { toast("JSON 형식 오류: " + e.message, "err"); } };
    };
    $$("[data-ex]", v).forEach((b) => b.onclick = () => { const t = $("#fe-ai"); t.value = (t.value ? t.value + "\n" : "") + b.dataset.ex; t.focus(); });
    $("#fe-ai-go") && ($("#fe-ai-go").onclick = (e) => busy(e.target, async () => {
      const cmd = $("#fe-ai").value.trim(); if (!cmd) throw new Error("AI 에게 시킬 수정 내용을 적어 주세요.");
      if (dirty) await save("AI 수정 전 저장");
      e.target.innerHTML = '<span class="spin"></span> AI 가 원본과 현재 양식을 보고 고치는 중… (1분 정도)';
      const r = await api(`forms/${id}/ai-edit`, { method: "POST", body: { instruction: cmd } });
      const w = Math.min(300, Math.floor((innerWidth - 120) / 2));
      const m = modal(`<h3>AI 수정 제안</h3><div class="small muted" style="margin-bottom:8px">요청: ${esc(cmd)}</div>
        <div class="row" style="gap:16px;justify-content:center;align-items:flex-start;flex-wrap:wrap"><div><div class="small muted" style="text-align:center">지금</div>${formThumb(spec, w)}</div><div><div class="small" style="text-align:center"><b>AI 제안</b></div>${formThumb(r.spec, w)}</div></div>
        <div class="ai-chat" style="margin-top:12px"><div class="bot">${r.changes.map((x) => "✓ " + esc(x)).join("<br>") || "바꾼 내용이 없습니다."}${r.not_done.length ? `<div class="nd">${r.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : ""}</div></div>
        <details style="margin-top:8px"><summary class="small">제안된 구성 (번호)</summary><pre class="small" style="white-space:pre-wrap">${esc(r.outline)}</pre></details>
        <div class="actions"><button class="btn" data-close>적용 안 함</button><button class="btn" id="ap-pdf">PDF 로 미리보기</button><button class="btn primary" id="ap-ok">적용</button></div>`, "wide");
      $("#ap-pdf", m).onclick = (ev) => busy(ev.target, async () => {
        const res = await fetch(apiUrl("forms/preview"), { method: "POST", credentials: "same-origin", headers: { "X-MRS": "1", "Content-Type": "text/plain" }, body: "b64:" + btoa(unescape(encodeURIComponent(JSON.stringify({ spec: r.spec, fmt: "pdf", name: f.name })))) });
        if (!res.ok) throw new Error("미리보기를 만들지 못했습니다."); window.open(URL.createObjectURL(await res.blob()), "_blank");
      });
      $("#ap-ok", m).onclick = (ev) => busy(ev.target, async () => {
        const x = await api("forms/" + id, { method: "PUT", body: { spec: r.spec, ai: { cmd, changes: r.changes, not_done: r.not_done, model: r.model } } });
        Object.assign(f, x); spec = JSON.parse(JSON.stringify(x.spec)); dirty = false; m.remove(); toast("AI 제안을 적용했습니다.", "ok"); draw();
        const c = $("#fe-chat"); if (c) c.scrollTop = c.scrollHeight;
      });
    }));
    $("#fe-ai") && $("#fe-ai").addEventListener("keydown", (e) => { if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $("#fe-ai-go").click(); } });
    { const c = $("#fe-chat"); if (c) c.scrollTop = c.scrollHeight; }
    $$("[data-rs]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { if (!(await confirmBox("이 시점의 설계로 되돌릴까요? (지금 설계도 기록에 남습니다)"))) return; const r = await api(`forms/${id}/restore`, { method: "POST", body: { index: +b.dataset.rs } }); Object.assign(f, r); spec = JSON.parse(JSON.stringify(r.spec)); dirty = false; toast("되돌렸습니다.", "ok"); draw(); }));
  };
  draw();
}

/* 예전 방식: 고객 PPT·엑셀 파일에 {{치환자}}를 직접 넣어 올리는 양식 */
async function legacyTemplates(v) {
  const [tpls, ph, custs] = await Promise.all([api("templates"), api("templates/placeholders"), api("customers")]);
  const cname = Object.fromEntries(custs.map((c) => [c.id, c.name]));
  const ed = can("template.manage");
  v.innerHTML = `<div class="grid" style="grid-template-columns:1fr minmax(280px,380px);align-items:start" id="tg">
    <div class="card"><div class="row"><h3 style="margin:0">등록된 고객 전용 양식</h3>${ed ? '<button class="btn primary sm right" id="new-t">＋ 양식 등록</button>' : ""}</div>
      <table class="t" style="margin-top:12px"><thead><tr><th>양식</th><th>고객</th><th>종류</th><th>치환자</th><th></th></tr></thead><tbody>
      ${tpls.map((t) => `<tr><td><b><span class="ti-i">${t.file_format === "pptx" ? I.slide : I.sheet}</span> ${esc(t.name)}</b><div class="small muted">${esc(t.original_name)} · ${dt(t.updated_at)}</div></td><td>${esc(cname[t.customer_id] || "공용")}</td>
        <td>${esc(S.catalog.report_types[t.report_type] || t.report_type)}</td><td class="small">${t.placeholders.length}개</td>
        <td style="white-space:nowrap"><a class="btn sm" href="${apiUrl(`templates/${t.id}/download`)}">⬇</a>${ed ? `<button class="btn sm" data-et="${t.id}">수정</button><button class="btn sm danger" data-rt="${t.id}">삭제</button>` : ""}</td></tr>`).join("") || '<tr><td colspan="5" class="muted">등록된 양식이 없습니다.</td></tr>'}</tbody></table></div>
    <div class="card"><h3>양식 작성 방법</h3><p class="small muted">고객 전용 양식(PPT/엑셀)의 원하는 위치에 <code>{{치환자}}</code>를 입력해 등록하면, 보고서 생성 시 자동으로 값이 채워집니다. 표준 PPT·엑셀도 항상 함께 생성됩니다.</p>
      <table class="t">${Object.entries(ph).map(([k, d]) => `<tr><td class="mono small">{{${esc(k)}}}</td><td class="small">${esc(d)}</td></tr>`).join("")}</table></div></div>`;
  if (innerWidth < 1000) $("#tg", v).style.gridTemplateColumns = "1fr";
  const form = (t) => {
    const m = modal(`<h3>${t ? "양식 수정" : "고객 전용 양식 등록"}</h3><label class="f">양식 이름 <span class="req">*</span></label><input type="text" id="tn" value="${esc(t?.name || "")}">
      <div class="grid g2"><div><label class="f">고객 (비우면 공용)</label><select id="tc"><option value="">공용</option>${custs.map((c) => `<option value="${c.id}" ${t?.customer_id === c.id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">보고서 종류</label><select id="tr">${Object.entries(S.catalog.report_types).map(([k, l]) => `<option value="${k}" ${t?.report_type === k ? "selected" : ""}>${l}</option>`).join("")}</select></div></div>
      <label class="f">설명</label><input type="text" id="td" value="${esc(t?.description || "")}">
      <label class="f">파일 (.pptx / .xlsx) ${t ? "(교체 시에만)" : '<span class="req">*</span>'}</label><div class="drop" id="tdrop"><b id="tfn">파일을 끌어다 놓거나 클릭</b><input type="file" id="tf" accept=".pptx,.xlsx" hidden></div>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="ts">저장</button></div>`);
    let file = null;
    setupDrop($("#tdrop", m), $("#tf", m), (fs) => { file = fs[0]; $("#tfn", m).textContent = "📎 " + file.name; });
    $("#ts", m).onclick = (e) => busy(e.target, async () => {
      const fd = new FormData(); fd.append("name", $("#tn", m).value); fd.append("report_type", $("#tr", m).value); if ($("#tc", m).value) fd.append("customer_id", $("#tc", m).value);
      fd.append("description", $("#td", m).value); if (file) fd.append("file", file); else if (!t) throw new Error("파일을 선택하세요.");
      const r = await api(t ? "templates/" + t.id : "templates", { method: t ? "PUT" : "POST", form: fd });
      m.remove(); toast(`저장되었습니다. 치환자 ${r.placeholders.length}개 인식`, "ok"); route();
    });
  };
  $("#new-t", v) && ($("#new-t", v).onclick = () => form(null));
  $$("[data-et]", v).forEach((b) => b.onclick = () => form(tpls.find((t) => t.id === +b.dataset.et)));
  $$("[data-rt]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("양식을 삭제할까요?")) { await api("templates/" + b.dataset.rt, { method: "DELETE" }); route(); } });
}

// ───────────────────────── 사용자 · 권한 ─────────────────────────
async function pageUsers(v) {
  const [users, cat, depts] = await Promise.all([api("users"), api("permissions"), api("depts")]);
  const admin = can("user.manage"), leader = S.me.role === "manager" && !admin;
  const deptOpts = (sel) => `<option value="">부서 없음</option>${depts.map((d) => `<option value="${d.id}" ${sel === d.id ? "selected" : ""}>${esc(d.name)}</option>`).join("")}`;
  const deptCell = (u) => u.dept_name ? esc(u.dept_name) : '<span class="muted">-</span>'; // 부서 변경은 [수정] 창에서
  const fDept = S.userDept || "";
  const mine = (u) => admin || (leader && !!u.dept_id && u.dept_id === S.me.dept_id); // 팀장은 같은 부서 사람만
  v.innerHTML = `<div class="card"><div class="row"><h3 style="margin:0">사용자</h3>${admin ? '<button class="btn primary sm right" id="new-u">＋ 사용자 등록</button>' : ""}</div>
    <div class="row small" style="margin-top:10px;gap:6px"><span class="muted">부서</span><select id="u-df" style="width:auto"><option value="">전체</option>${depts.map((d) => `<option value="${d.id}" ${String(d.id) === String(fDept) ? "selected" : ""}>${esc(d.name)} (${d.users})</option>`).join("")}<option value="none" ${fDept === "none" ? "selected" : ""}>부서 없음</option></select></div>
    <table class="t" style="margin-top:8px"><thead><tr><th>아이디</th><th>이름</th><th>부서</th><th>역할</th><th>연락처</th><th>담당 고객</th><th>권한</th><th>최근 로그인</th><th></th></tr></thead><tbody>
    ${users.filter((u) => !fDept || (fDept === "none" ? !u.dept_id : String(u.dept_id) === String(fDept))).map((u) => `<tr style="${u.is_active ? "" : "opacity:.5"}"><td class="mono">${esc(u.username)}</td><td><b>${esc(u.full_name)}</b> <span class="small muted">${esc(u.title)}</span>${u.has_sign ? ' <span class="chip normal" title="엔지니어 서명이 등록되어 있습니다">✍️ 서명</span>' : u.role === "engineer" || u.role === "manager" ? ' <span class="chip gray" title="엔지니어 서명이 아직 없습니다. [수정]에서 등록할 수 있습니다">서명 없음</span>' : ""}</td><td class="small">${deptCell(u)}</td><td>${chip(u.role === "admin" ? "critical" : u.role === "manager" ? "warning" : u.role === "engineer" ? "sent" : "gray", u.role_label)}</td>
      <td class="small">${esc(u.email)}<br>${esc(u.phone)}</td><td class="small"><a href="#/customers" data-uc="${u.id}">정 ${u.assigned.main}곳</a></td><td class="small">${u.permissions.length}/${Object.keys(cat.permissions).length}</td><td class="small muted">${esc((u.last_login_at || "").replace("T", " ").slice(0, 16))}</td>
      <td style="white-space:nowrap">${admin ? `<button class="btn sm" data-eu="${u.id}">수정</button>` : ""}${mine(u) && u.assigned.main ? `<button class="btn sm" data-tr="${u.id}">담당 이관</button>` : ""}</td></tr>`).join("")}</tbody></table></div>
    ${admin ? `<div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">부서 설정</h3><span class="small muted">사용자를 부서에 배정하면 대시보드에서 부서별 장비 현황을 볼 수 있습니다.</span></div>
      <table class="t" style="margin-top:8px;max-width:640px"><thead><tr><th style="width:70px">순서</th><th>부서 이름</th><th style="width:80px">인원</th><th style="width:150px"></th></tr></thead><tbody>
      ${depts.map((d) => `<tr><td><input type="number" data-dso="${d.id}" value="${d.sort_no}" style="width:60px"></td><td><input type="text" data-dnm="${d.id}" value="${esc(d.name)}"></td><td class="small">${d.users}명</td>
        <td style="white-space:nowrap"><button class="btn sm" data-dsv="${d.id}">저장</button><button class="btn sm danger" data-ddl="${d.id}">삭제</button></td></tr>`).join("") || '<tr><td colspan="4" class="muted small">아직 부서가 없습니다.</td></tr>'}
      <tr><td><input type="number" id="nd-so" value="${depts.length + 1}" style="width:60px"></td><td><input type="text" id="nd-nm" placeholder="새 부서 이름 (예: 기술지원1팀)"></td><td></td><td><button class="btn sm primary" id="nd-add">＋ 추가</button></td></tr></tbody></table></div>` : ""}
    ${admin ? `<div class="card" style="margin-top:16px"><div class="row" style="margin-bottom:8px"><h3 style="margin:0">감사 로그</h3><span class="right">${periodHtml("aud")}</span></div><div id="audit"></div></div>` : ""}`;
  $("#u-df").onchange = (e) => { S.userDept = e.target.value; route(); };
  if (admin) {
    $("#nd-add").onclick = (e) => busy(e.target, async () => { await api("depts", { method: "POST", body: { name: $("#nd-nm").value.trim(), sort_no: +$("#nd-so").value || 0 } }); toast("부서를 추가했습니다.", "ok"); route(); });
    $$("[data-dsv]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { const id = b.dataset.dsv; await api("depts/" + id, { method: "PUT", body: { name: $(`[data-dnm="${id}"]`, v).value.trim(), sort_no: +$(`[data-dso="${id}"]`, v).value || 0 } }); toast("저장되었습니다.", "ok"); route(); }));
    $$("[data-ddl]", v).forEach((b) => b.onclick = async () => { const d = depts.find((x) => x.id === +b.dataset.ddl); if (await confirmBox(`'${d.name}' 부서를 삭제할까요? 소속 사용자 ${d.users}명은 '부서 없음'이 됩니다.`)) { await api("depts/" + d.id, { method: "DELETE" }); toast("삭제되었습니다.", "ok"); route(); } });
  }
  const form = (u) => {
    const ov = { ...(u?.overrides || {}) };
    const m = modal(`<h3>${u ? "사용자 수정" : "사용자 등록"}</h3><div class="grid g2">
      <div><label class="f">아이디 <span class="req">*</span></label><input type="text" id="un" value="${esc(u?.username || "")}" ${u ? "readonly" : ""}></div>
      <div><label class="f">비밀번호 ${u ? "(변경 시에만)" : '<span class="req">*</span>'}</label><input type="password" id="up"></div>
      <div><label class="f">이름</label><input type="text" id="uf" value="${esc(u?.full_name || "")}"></div><div><label class="f">직급</label><input type="text" id="ut" value="${esc(u?.title || "")}"></div>
      <div><label class="f">이메일</label><input type="email" id="ue" value="${esc(u?.email || "")}"></div><div><label class="f">연락처</label><input type="text" id="uph" value="${esc(u?.phone || "")}"></div>
      <p class="small muted" style="grid-column:1/-1;margin:0">이 사용자가 담당 엔지니어인 보고서에는 위 연락처와 이메일이 회사 연락처로 표시됩니다.</p>
      <div style="grid-column:1/-1" class="usg-box"><label class="f" for="usg">✍️ 엔지니어 서명 <span class="small muted">(선택) 이 사용자가 담당 엔지니어인 보고서·현장 점검표의 <b>점검자 서명란</b>에 들어갑니다. ${u ? "" : "새 사용자를 등록하면서 함께 넣을 수 있습니다. "}본인이 위쪽 [내 서명]에서 등록하는 것과 같은 서명입니다.</span></label>
        <div class="row" style="gap:10px;align-items:center;flex-wrap:wrap"><div class="sign-pv" id="usg-pv">${u?.has_sign ? `<img src="${apiUrl(`users/${u.id}/sign`)}&v=${u.sign_v}" alt="등록된 서명">` : '<span class="small muted">등록된 서명 없음</span>'}</div>
          <button type="button" class="btn sm" id="usg-draw">✍️ 직접 그리기</button><label class="btn sm" tabindex="0">📎 그림 파일 고르기<input type="file" id="usg" accept="image/png,image/jpeg" hidden></label><button type="button" class="btn sm ghost" id="usg-undo" hidden>고른 서명 취소</button>${u?.has_sign ? '<button type="button" class="btn sm ghost danger" id="usg-del">서명 지우기</button>' : ""}</div>
        <div class="small muted" id="usg-msg" style="margin-top:4px">그림 파일은 PNG·JPG, 흰 바탕이나 투명 바탕. 아래 [저장]을 눌러야 등록됩니다.</div></div>
      <div><label class="f">부서</label><select id="ud">${deptOpts(u?.dept_id || null)}</select></div><div></div>
      <div><label class="f">역할</label><select id="ur">${Object.entries(cat.roles).map(([k, l]) => `<option value="${k}" ${(u?.role || "engineer") === k ? "selected" : ""}>${l}</option>`).join("")}</select></div>
      <div><label class="row" style="margin-top:28px"><input type="checkbox" id="ua" ${u?.is_active !== false ? "checked" : ""}> 활성</label></div></div>
      <label class="f">세부 권한 (역할 기본값에서 개별 조정)</label><div class="perm-grid" id="pg"></div>
      <div class="actions">${u && u.id !== S.me.id ? '<button class="btn danger" id="udel" style="margin-right:auto">사용자 삭제</button>' : ""}<button class="btn" data-close>취소</button><button class="btn primary" id="us">저장</button></div>`, "wide");
    // 정 고객이 있으면 받을 사람을 꼭 고르게 합니다 (삭제·비활성 모두)
    const pickHeir = (title, note) => new Promise((done) => {
      if (!u.assigned.main) return confirmBox(note).then((ok) => done(ok ? { to_user_id: 0 } : null));
      const others = users.filter((x) => x.is_active && x.id !== u.id);
      const d = modal(`<h3>${title}</h3><p class="small">${esc(u.full_name || u.username)}님은 정 담당 고객이 <b>${u.assigned.main}곳</b> 있습니다. 이 고객과 진행 중인 보고서를 넘겨받을 사람을 고르세요.</p>
        <label class="f" for="heir">넘겨받을 사용자</label><select id="heir"><option value="">선택하세요</option>${others.map((x) => `<option value="${x.id}">${esc(x.full_name || x.username)}${x.dept_name ? " · " + esc(x.dept_name) : ""}</option>`).join("")}</select>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="heir-go">넘기고 진행</button></div>`);
      $("[data-close]", d).addEventListener("click", () => done(null));
      $("#heir-go", d).onclick = () => { const v = +$("#heir", d).value; if (!v) return toast("넘겨받을 사용자를 고르세요.", "err"); d.remove(); done({ to_user_id: v }); };
    });
    $("#udel", m) && ($("#udel", m).onclick = async () => {
      const h = await pickHeir("사용자 삭제", `'${u.full_name || u.username}' 사용자를 삭제할까요?`); if (!h) return;
      try { await api("users/" + u.id, { method: "DELETE", body: h }); m.remove(); toast("삭제했습니다. 정 고객은 넘겨받은 사람에게 옮겼습니다.", "ok"); route(); } catch (e) { toast(e.message, "err"); }
    });
    const drawPerm = () => {
      const base = new Set(cat.role_defaults[$("#ur", m).value]);
      $("#pg", m).innerHTML = Object.entries(cat.permissions).map(([k, l]) => { const on = k in ov ? ov[k] : base.has(k); return `<label><input type="checkbox" data-pm="${k}" ${on ? "checked" : ""}> ${esc(l)} ${k in ov ? '<span class="chip warning" style="font-size:11.5px">개별</span>' : ""}</label>`; }).join("");
      $$("[data-pm]", m).forEach((c) => c.onchange = () => { const b = base.has(c.dataset.pm); if (c.checked === b) delete ov[c.dataset.pm]; else ov[c.dataset.pm] = c.checked; drawPerm(); });
    };
    $("#ur", m).onchange = () => { for (const k in ov) delete ov[k]; drawPerm(); }; drawPerm();
    let signDel = false, signNew = null; // signNew = 새로 그렸거나 고른 서명 (저장할 때 올림)
    const pv0 = $("#usg-pv", m).innerHTML;
    const signPick = (blob, how) => { signNew = blob; signDel = false; $("#usg-pv", m).innerHTML = `<img src="${URL.createObjectURL(blob)}" alt="새 서명">`; $("#usg-msg", m).innerHTML = `<b>${how}</b> 서명을 골랐습니다. 아래 [저장]을 누르면 등록됩니다.`; $("#usg-undo", m).hidden = false; };
    $("#usg", m).onchange = (e) => { const f = e.target.files[0]; if (f) signPick(f, "그림 파일"); };
    $("#usg-draw", m).onclick = async () => { const b = await signDrawDialog($("#uf", m).value.trim() || $("#un", m).value.trim()); if (b) { $("#usg", m).value = ""; signPick(b, "직접 그린"); } };
    $("#usg-undo", m).onclick = (e) => { signNew = null; $("#usg", m).value = ""; $("#usg-pv", m).innerHTML = pv0; $("#usg-msg", m).textContent = "고른 서명을 취소했습니다."; e.target.hidden = true; };
    $("#usg-del", m) && ($("#usg-del", m).onclick = (e) => { signDel = true; signNew = null; $("#usg", m).value = ""; $("#usg-undo", m).hidden = true; $("#usg-pv", m).innerHTML = '<span class="small muted">저장하면 서명을 지웁니다</span>'; e.target.remove(); });
    $("#us", m).onclick = (e) => busy(e.target, async () => {
      let heir = {};
      if (u && u.is_active && !$("#ua", m).checked) { heir = await pickHeir("사용자 비활성", `'${u.full_name || u.username}' 사용자를 비활성으로 바꿀까요?`); if (!heir) return; }
      const body = { ...heir, username: $("#un", m).value.trim(), password: $("#up", m).value || null, full_name: $("#uf", m).value, title: $("#ut", m).value, email: $("#ue", m).value, phone: $("#uph", m).value, role: $("#ur", m).value, dept_id: $("#ud", m).value ? +$("#ud", m).value : null, is_active: $("#ua", m).checked, overrides: ov };
      const saved = await api(u ? "users/" + u.id : "users", { method: u ? "PUT" : "POST", body });
      const sf = signNew;
      try {
        if (sf) { const fd = new FormData(); fd.append("file", sf, sf.name || "sign.png"); const nu = await api(`users/${saved.id}/sign`, { method: "POST", form: fd }); if (saved.id === S.me.id) S.me = { ...S.me, has_sign: nu.has_sign, sign_v: nu.sign_v }; }
        else if (signDel && u) { await api(`users/${u.id}/sign`, { method: "DELETE" }); if (u.id === S.me.id) S.me = { ...S.me, has_sign: false, sign_v: "" }; }
      } catch (e2) { m.remove(); toast(`사용자는 저장했지만 서명은 등록하지 못했습니다: ${e2.message} 사용자 수정에서 서명을 다시 넣어 주세요.`, "err"); route(); return; }
      m.remove(); toast(sf ? "저장되었습니다. 서명도 등록했습니다." : "저장되었습니다.", "ok"); route();
    });
  };
  $("#new-u") && ($("#new-u").onclick = () => form(null));
  $$("[data-uc]", v).forEach((a) => a.onclick = () => { S.custScope = "user:" + a.dataset.uc; });
  // 담당 이관: 정 담당만 옮기고, 고객의 장비·로그·보고서는 그대로 둡니다.
  $$("[data-tr]", v).forEach((b) => b.onclick = () => {
    const u = users.find((x) => x.id === +b.dataset.tr);
    const m = modal(`<h3>담당 고객 이관</h3><p><b>${esc(u.full_name || u.username)}</b>님이 정 담당인 고객 ${u.assigned.main}곳을 다른 사용자에게 옮깁니다. 고객의 장비·로그·보고서는 그대로 유지됩니다.</p>
      <label class="f">받을 사용자</label><select id="tto">${users.filter((x) => x.is_active && x.id !== u.id && (admin || mine(x))).map((x) => `<option value="${x.id}">${esc(x.full_name || x.username)}</option>`).join("")}</select>
      <label class="row small" style="margin-top:10px;gap:6px"><input type="checkbox" id="trep" checked> 진행 중(미완료) 보고서의 담당 엔지니어도 함께 변경</label>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="tgo">이관</button></div>`);
    $("#tgo", m).onclick = (e) => busy(e.target, async () => { const r = await api(`users/${u.id}/transfer`, { method: "POST", body: { to_user_id: +$("#tto", m).value, reports: $("#trep", m).checked } }); m.remove(); toast(`${r.moved}개 고객을 옮겼습니다.`, "ok"); route(); });
  });
  $$("[data-eu]", v).forEach((b) => b.onclick = () => form(users.find((u) => u.id === +b.dataset.eu)));
  if (admin) {
    const loadAudit = async () => { const logs = await api("audit?" + periodQs("aud", new URLSearchParams({ limit: 300 })));
    $("#audit").innerHTML = `<table class="t"><thead><tr><th>시각</th><th>사용자</th><th>작업</th><th>대상</th></tr></thead><tbody>${logs.map((l) => `<tr><td class="small muted">${esc(l.at.replace("T", " ").slice(0, 16))}</td><td>${esc(l.user)}</td><td class="mono small">${esc(l.action)}</td><td class="small">${esc(l.target)} ${esc(l.detail).slice(0, 80)}</td></tr>`).join("")}</tbody></table>`;
      $("#audit").insertAdjacentHTML("beforeend", logs.length ? "" : '<div class="small muted">이 기간의 기록이 없습니다.</div>'); };
    periodBind(v, "aud", loadAudit); await loadAudit();
  }
}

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

// ───────────────────────── 오프라인 수집함 ─────────────────────────
// 내부망(인터넷 안 되는 곳)에서도: 장비·정기/특별 선택 → 명령어 실행 → 출력·perf 파일을 이 PC 브라우저에 보관
// 인터넷이 되는 곳에서 [점검 시작] 3단계의 [장비 칸에 넣기]로 장비별 로그·성능 아카이브가 됩니다. 별도 프로그램 없음.
const OFF = {
  db: null,
  open() {
    if (this.db) return this.db;
    this.db = new Promise((ok, no) => {
      if (!("indexedDB" in window)) return no(new Error("이 브라우저는 오프라인 보관을 지원하지 않습니다."));
      const r = indexedDB.open("mrs-collect", 1);
      r.onupgradeneeded = () => r.result.createObjectStore("items", { keyPath: "id", autoIncrement: true });
      r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error || new Error("오프라인 보관함을 열 수 없습니다."));
    });
    return this.db;
  },
  async tx(mode, fn) {
    const db = await this.open();
    return new Promise((ok, no) => { const t = db.transaction("items", mode); const st = t.objectStore("items"); const r = fn(st); t.oncomplete = () => ok(r && r.result); t.onerror = () => no(t.error); t.onabort = () => no(t.error || new Error("저장 공간이 부족할 수 있습니다.")); });
  },
  add(it) { return this.tx("readwrite", (s) => s.add(it)); },
  del(id) { return this.tx("readwrite", (s) => s.delete(id)); },
  list() { return this.tx("readonly", (s) => s.getAll()).then((x) => (x || []).sort((a, b) => b.id - a.id)); },
  async count() { try { return (await this.list()).length; } catch (_) { return 0; } },
  // 담당 고객·장비·관리 IP·명령어 (온라인일 때 받아 두고, 오프라인에서 꺼내 씀)
  cat() { if (SA) return SA.cat; try { return JSON.parse(localStorage.getItem("mrs-off-cat") || "null"); } catch (_) { return null; } },
  // 브라우저가 저장 공간이 부족할 때 수집함을 지우지 않도록 '영구 보관'을 요청
  persist() { try { navigator.storage && navigator.storage.persist && navigator.storage.persist(); } catch (_) {} },
  // 온라인으로 로그인할 때마다 장비 목록·명령어를 미리 받아 둡니다 → 내부망에서 바로 수집 가능
  prep() { if (S.prepped || !can("log.upload")) return; S.prepped = true; this.persist(); this.refresh(S.colScope).catch(() => {}); },
  // 수집함 → 파일 한 개(.mrsbox): "MRSBOX1 <목록 바이트 수>\n" + 목록(JSON) + 파일 내용을 차례로 이어 붙임
  async exportBox(items) {
    const meta = items.map(({ blob, id, ...m }) => ({ ...m, size: blob.size, mime: blob.type || "" }));
    const head = new TextEncoder().encode(JSON.stringify({ v: 1, by: S.me.full_name || S.me.username, made_at: nowLocal(), items: meta }));
    return new Blob([`MRSBOX1 ${head.length}\n`, head, ...items.map((it) => it.blob)], { type: "application/octet-stream" });
  },
  async importBox(file) {
    const first = await file.slice(0, 40).text(); const m = first.match(/^MRSBOX1 (\d+)\n/);
    if (!m) throw new Error("MRS 수집함 파일(.mrsbox)이 아닙니다.");
    let pos = m[0].length; const head = JSON.parse(await file.slice(pos, pos + +m[1]).text()); pos += +m[1];
    const have = new Set((await this.list()).map((x) => [x.eid, x.name, x.collected_at, x.size].join("|")));
    let added = 0, skip = 0;
    for (const it of head.items) {
      const blob = file.slice(pos, pos + it.size, it.mime || "application/octet-stream"); pos += it.size;
      if (blob.size !== it.size) throw new Error("파일이 중간에 잘렸습니다. 다시 내보내 주세요.");
      if (have.has([it.eid, it.name, it.collected_at, it.size].join("|"))) { skip++; continue; }
      const { mime, ...rest } = it; await this.add({ ...rest, blob: new Blob([blob], { type: mime || "application/octet-stream" }) }); added++;
    }
    return { added, skip, by: head.by, made_at: head.made_at };
  },
  async refresh(scope) {
    const c = await api("collect/catalog" + (scope ? "?scope=" + scope : ""));
    try { localStorage.setItem("mrs-off-cat", JSON.stringify(c)); } catch (_) {}
    return c;
  },
  saveMe() { try { if (S.me) localStorage.setItem("mrs-off-me", JSON.stringify({ id: S.me.id, username: S.me.username, full_name: S.me.full_name, role_label: S.me.role_label, permissions: S.me.permissions })); } catch (_) {} },
  me() { try { return JSON.parse(localStorage.getItem("mrs-off-me") || "null"); } catch (_) { return null; } },
};
const TYPE_KO = { regular: "정기점검", special: "특별점검" };
function accessHtml(e) {
  const a = e.access || {}; const L = [];
  if (e.mgmt_host) L.push(["관리 IP", e.mgmt_host]);
  if (a.cluster_mgmt && a.cluster_mgmt !== e.mgmt_host) L.push(["Cluster mgmt", a.cluster_mgmt]);
  Object.entries(a.node_mgmt || {}).forEach(([n, ip]) => L.push([n + " node mgmt", ip]));
  Object.entries(a.sp || {}).forEach(([n, ip]) => L.push([n + " SP", ip]));
  if (!L.length) return '<div class="small muted">관리 IP가 아직 없습니다. 이 장비의 로그(network interface show 포함)를 한 번 올리면 자동으로 채워지고, [장비 수정]에서 직접 넣을 수도 있습니다.</div>';
  const host = e.mgmt_host || a.cluster_mgmt || Object.values(a.node_mgmt || {})[0];
  return `<div class="row small" style="gap:6px;flex-wrap:wrap">${L.map(([k, v]) => `<span class="chip gray">${esc(k)} <b class="mono">${esc(v)}</b></span>`).join("")}</div>
    <div class="small muted" style="margin-top:4px">접속 예: <span class="mono">ssh admin@${esc(host)}</span> (PuTTY 등에서 세션 로그를 켜 두면 출력이 그대로 파일로 저장됩니다)</div>`;
}
async function pageCollect(v, arg) {
  let cat = OFF.cat();
  if (!S.offline) { try { cat = await OFF.refresh(S.colScope); } catch (e) { if (!cat) throw e; toast("최근에 받아 둔 장비 목록을 씁니다: " + e.message); } }
  if (!cat) { v.innerHTML = '<div class="card empty"><div class="big">📥</div>인터넷이 되는 곳에서 MRS에 한 번 로그인해 [오프라인 수집함]을 열어 두어야 내부망에서 장비 목록을 쓸 수 있습니다.</div>'; return; }
  const [ac, ae] = String(arg || "").split(".").map(Number);
  let saved = null; try { saved = JSON.parse(localStorage.getItem("mrs-off-sel") || "null"); } catch (_) {}
  const st = S.col = S.col || saved || { cid: null, eid: null, type: "regular" };
  if (ac) { st.cid = ac; st.eid = ae || null; }
  const cust = cat.customers.find((c) => c.id === st.cid) || cat.customers[0];
  if (!cust) { v.innerHTML = '<div class="card empty">담당 고객이 없습니다.</div>'; return; }
  st.cid = cust.id; const eq = cust.equipment.find((e) => e.id === st.eid) || cust.equipment[0]; st.eid = eq ? eq.id : null;
  if (!st.mode || st.modeEid !== st.eid) { st.mode = eqMode(eq); st.modeEid = st.eid; } // 장비를 바꾸면 그 장비 방식으로
  const script = (cat.cmd_scripts || {})[cmdKey(st.type, st.mode)] || "";
  try { localStorage.setItem("mrs-off-sel", JSON.stringify(st)); } catch (_) {}
  const online = !S.offline && navigator.onLine;
  v.innerHTML = `${S.standalone ? `<div class="card" style="margin-bottom:12px;border-left:4px solid var(--amber)"><b>💻 MRS 오프라인 수집기</b> <span class="small muted">${esc(SA.me.full_name || SA.me.username)} · 장비 목록 ${esc(SA.cat.at || "-")} 기준</span>
      <p class="small" style="margin:6px 0 0">인터넷 없이 이 파일만으로 수집합니다. 수집이 끝나면 아래 수집함의 <b>[💾 파일로 내보내기]</b>로 .mrsbox 파일을 만들고, 인터넷 되는 PC의 MRS <b>[장비·로그 보관함]</b>이나 <b>[점검 시작] › 3. 장비·로그</b>의 <b>[📂 .mrsbox 파일 열기]</b>로 넣으세요. 장비가 새로 생기면 MRS에서 수집기 파일을 다시 받으세요.</p></div>` : ""}
  <div class="card"><div class="row" style="flex-wrap:wrap;gap:8px"><b>${online ? "🟢 인터넷 연결됨" : "🟠 오프라인 (내부망)"}</b>
      <span class="small muted">장비 목록 기준 ${esc(cat.at || "-")}${S.offline ? " · 수집만 가능, 보고서에 넣기는 인터넷 연결 후" : ""}</span>
      ${online ? `<label class="small row right" style="gap:6px"><input type="checkbox" id="col-all" ${S.colScope === "all" ? "checked" : ""}> 부 사이트도 보기</label><button class="btn sm" id="col-sa" title="인터넷이 없는 PC에서도 열리는 수집 전용 파일(HTML 1개)">💻 오프라인 수집기 파일 받기</button>` : ""}</div>
    <p class="small muted" style="margin:8px 0 0">① 고객·장비와 <b>정기점검/특별점검</b>을 고르면 그 장비의 관리 IP와 명령어가 나옵니다. ② PuTTY 등으로 접속해 명령어를 실행하고 ③ 출력 전체를 붙여 넣거나 저장한 파일·perf_archive.7z 를 넣어 [수집함에 담기]. 수집한 내용은 <b>이 PC 브라우저에만</b> 보관되며, 인터넷이 되면 아래 <b>[⬆ 올리기]</b>로 바로 장비·로그 보관함에 올리거나, [장비·로그 보관함]·[점검 시작] › 3. 장비·로그에서 넣습니다.</p></div>
  <div class="grid g2 pair" style="margin-top:14px">
    <div class="card"><h3>1. 장비 · 점검 종류</h3>
      <div class="grid g2"><div><label class="f">고객</label><select id="col-c">${cat.customers.map((c) => `<option value="${c.id}" ${c.id === cust.id ? "selected" : ""}>${c.my_role === "main" ? "[정] " : "[부] "}${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">장비</label><select id="col-e">${cust.equipment.map((e) => `<option value="${e.id}" ${e.id === st.eid ? "selected" : ""}>${esc(e.name)} (${esc(e.model || "-")})</option>`).join("") || "<option value=''>장비 없음</option>"}</select></div></div>
      <div id="col-prog" class="col-prog" style="margin-top:8px"></div>
      <div class="tabs" style="margin-top:12px"><button data-ty="regular" class="${st.type === "regular" ? "on" : ""}">정기점검 (평시)</button><button data-ty="special" class="${st.type === "special" ? "on" : ""}">특별점검 (평시 + 상세)</button></div>
      ${eq ? `<div style="margin-bottom:10px"><div class="small muted" style="margin-bottom:4px">🗄️ ${esc(eq.name)} · S/N ${esc(eq.serial || "-")} · OS ${esc(eq.os_version || "-")}</div>${accessHtml(eq)}</div>` : ""}
      ${modeTabs(st.mode, "data-md")}
      <label class="f">${MODE_KO[st.mode]} ${TYPE_KO[st.type]} 명령어 <span class="small muted">(CPU·디스크·네트워크 사용률 명령어 포함)</span></label>
      <textarea id="col-sc" readonly style="min-height:260px;font-family:ui-monospace,Consolas,monospace;font-size:12px">${esc(script)}</textarea>
      <div class="foot"><button class="btn" id="col-cp">📋 명령어 복사</button></div></div>
    <div class="card"><h3>2. 출력 · 파일 넣기</h3>
      <div class="grid g2"><div><label class="f">수집 시점</label><input type="datetime-local" id="col-at" value="${nowLocal()}"></div></div>
      <label class="f">명령어 출력 붙여넣기</label><textarea id="col-tx" placeholder="${st.mode === "7mode" ? "filer1> sysconfig -a" : "cluster1::> system node show"} ... 처럼 프롬프트가 포함된 출력 전체를 붙여 넣으세요" style="min-height:170px;font-family:ui-monospace,Consolas,monospace;font-size:12px"></textarea>
      <div class="drop" id="col-drop" style="margin-top:10px;padding:14px"><b>📎 저장한 로그 파일 · AutoSupport(body.7z) · perf_archive.7z</b><div class="small muted">여기로 끌어다 놓거나 클릭 (.txt .log .zip .gz .7z)</div><input type="file" multiple hidden></div>
      <div id="col-files" class="small" style="margin-top:6px"></div>
      <div class="foot"><button class="btn primary" id="col-add" ${eq ? "" : "disabled"}>📥 수집함에 담기</button></div></div>
  </div>
  <div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">수집함 (이 PC에 보관 중)</h3><span class="right"></span><button class="btn sm" id="col-ex">💾 파일로 내보내기</button><button class="btn sm" id="col-im">📂 파일 가져오기</button><input type="file" id="col-imf" accept=".mrsbox" multiple hidden>${online && can("log.upload") ? '<button class="btn primary sm" id="col-upall">⬆ 모두 보관함에 올리기</button>' : ""}${online && can("report.create") ? `<a class="btn sm" href="#/new/${cust.id}">보고서 만들며 넣기 →</a>` : ""}</div><div id="col-ust"></div><div id="col-list" style="margin-top:10px"></div></div>`;
  let picked = [];
  const showPicked = () => { $("#col-files").innerHTML = picked.map((f, i) => `<div class="file-row"><span class="grow">${isPerfFile(f) ? "📈" : "📄"} ${esc(f.name)} <span class="muted">${fmtSize(f.size)}</span></span><button class="btn sm" data-px="${i}">빼기</button></div>`).join("");
    $$("[data-px]", v).forEach((b) => b.onclick = () => { picked.splice(+b.dataset.px, 1); showPicked(); }); };
  setupDrop($("#col-drop"), $("#col-drop input"), (fs) => { picked = picked.concat(fs); showPicked(); });
  $("#col-c").onchange = () => { st.cid = +$("#col-c").value; st.eid = null; pageCollect(v); };
  $("#col-e").onchange = () => { st.eid = +$("#col-e").value; pageCollect(v); };
  $$("[data-ty]", v).forEach((b) => b.onclick = () => { st.type = b.dataset.ty; pageCollect(v); });
  $$("[data-md]", v).forEach((b) => b.onclick = () => { st.mode = b.dataset.md; st.modeEid = st.eid; pageCollect(v); });
  $("#col-sa") && ($("#col-sa").onclick = (e) => busy(e.target, async () => { await buildStandalone(); toast("수집기 파일을 받았습니다. USB 등으로 내부망 PC에 옮겨 더블클릭하면 열립니다.", "ok"); }));
  $("#col-ex").onclick = (e) => busy(e.target, async () => {
    const items = await OFF.list(); if (!items.length) return toast("수집함이 비어 있습니다.", "err");
    const stamp = nowLocal().replace(/[-:T]/g, "").slice(0, 12);
    saveBlob(await OFF.exportBox(items.slice().reverse()), `MRS_box_${safeName()}_${stamp}.mrsbox`);
    if (await confirmBox(`${items.length}건을 파일로 내보냈습니다. 파일이 제대로 저장된 것을 확인했다면, 이 PC 수집함에서 지울까요? (지우지 않아도 됩니다)`, "지우기")) { for (const it of items) await OFF.del(it.id); listItems(); }
  });
  $("#col-im").onclick = () => $("#col-imf").click();
  $("#col-imf").onchange = async (e) => {
    for (const f of [...e.target.files]) { try { const r = await OFF.importBox(f); toast(`${f.name}: ${r.added}건 가져옴${r.skip ? ` · 이미 있는 ${r.skip}건 건너뜀` : ""} (${r.by || "-"} · ${r.made_at || ""})`, "ok"); } catch (err) { toast(`${f.name}: ${err.message}`, "err"); } }
    e.target.value = ""; listItems();
  };
  $("#col-all") && ($("#col-all").onchange = () => { S.colScope = $("#col-all").checked ? "all" : ""; pageCollect(v); });
  $("#col-cp").onclick = async () => { try { await navigator.clipboard.writeText(script); } catch (_) { $("#col-sc").select(); document.execCommand("copy"); } toast("명령어를 복사했습니다.", "ok"); };
  $("#col-add").onclick = async () => {
    const txt = $("#col-tx").value.trim();
    if (!txt && !picked.length) return toast("출력을 붙여 넣거나 파일을 넣으세요.", "err");
    const at = $("#col-at").value || nowLocal(); const base = { cid: cust.id, cname: cust.name, eid: eq.id, ename: eq.name, type: st.type, collected_at: at, saved_at: nowLocal() };
    try {
      if (txt) await OFF.add({ ...base, kind: "log", name: `${eq.name}_${st.type}_${at.replace(/[-:T]/g, "").slice(0, 12)}.txt`, blob: new Blob([txt], { type: "text/plain" }), size: new Blob([txt]).size });
      for (const f of picked) await OFF.add({ ...base, kind: isPerfFile(f) ? "perf" : "log", name: f.name, blob: f, size: f.size });
    } catch (e) { return toast("보관하지 못했습니다: " + e.message, "err"); }
    toast(`${(txt ? 1 : 0) + picked.length}건을 수집함에 담았습니다.`, "ok");
    $("#col-tx").value = ""; picked = []; showPicked(); listItems();
  };
  const upOk = online && can("log.upload");
  const listItems = async () => {
    let items = []; try { items = await OFF.list(); } catch (e) { $("#col-list").innerHTML = `<div class="missing">${esc(e.message)}</div>`; return; }
    // 이 고객 장비별 수집 현황: 수집함에 담은 장비 ✓, 아직 안 담은 장비 ○ (누르면 그 장비로 바꿈)
    const done = new Set(items.filter((it) => it.cid === cust.id).map((it) => it.eid)); const ceq = cust.equipment.filter((e) => !e.disposed);
    if ($("#col-prog")) $("#col-prog").innerHTML = ceq.length ? `<span class="small muted">이 고객 수집 현황 <b style="color:${done.size >= ceq.length ? "var(--green-t)" : "var(--amber-t)"}">${ceq.filter((e) => done.has(e.id)).length}/${ceq.length}대</b>${ceq.some((e) => !done.has(e.id)) ? " · 아직 안 담은 장비가 있습니다" : " · 모두 담았습니다"}</span>
      <div class="row" style="gap:6px;flex-wrap:wrap;margin-top:4px">${ceq.map((e) => `<button class="btn sm ${done.has(e.id) ? "cp-done" : "cp-todo"} ${e.id === st.eid ? "cp-cur" : ""}" data-cpe="${e.id}" title="${done.has(e.id) ? "수집함에 담음" : "아직 안 담음"}">${done.has(e.id) ? "✓" : "○"} ${esc(e.name)}</button>`).join("")}</div>` : "";
    $$("[data-cpe]", v).forEach((x) => x.onclick = () => { st.eid = +x.dataset.cpe; pageCollect(v); });
    $("#col-list").innerHTML = items.length ? `<div style="overflow:auto"><table class="t"><thead><tr><th>고객 · 장비</th><th>종류</th><th>파일</th><th>수집 시점</th><th></th></tr></thead><tbody>${items.map((it) => `<tr>
      <td><b class="small">${esc(it.cname)}</b><div class="small muted">🗄️ ${esc(it.ename)}</div></td><td><span class="chip ${it.type === "special" ? "warning" : "gray"}">${TYPE_KO[it.type]}</span></td>
      <td class="small">${it.kind === "perf" ? "📈" : "📄"} ${esc(it.name)} <span class="muted">${fmtSize(it.size)}</span></td><td class="small">${esc(it.collected_at.replace("T", " "))}</td>
      <td style="white-space:nowrap">${upOk ? `<button class="btn sm" data-ui="${it.id}" title="장비·로그 보관함에 올리고 수집함에서 지움">⬆ 올리기</button>` : ""}<button class="btn sm danger" data-di="${it.id}">삭제</button></td></tr>`).join("")}</tbody></table></div>`
      : '<div class="small muted">수집함이 비어 있습니다.</div>';
    $$("[data-di]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("이 PC에서 수집 자료를 지울까요? (올리지 않은 자료는 되살릴 수 없습니다)")) { await OFF.del(+b.dataset.di); listItems(); } });
    $$("[data-ui]", v).forEach((b) => b.onclick = () => busy(b, async () => { const it = items.find((x) => x.id === +b.dataset.ui); try { await boxUpload(it, $("#col-ust")); toast(`${it.ename} · ${it.name}: 보관함에 올렸습니다.`, "ok"); } catch (e) { toast(e.message, "err"); } listItems(); }));
    $("#col-upall") && ($("#col-upall").onclick = (e) => busy(e.target, async () => {
      if (!items.length) return toast("수집함이 비어 있습니다.", "err"); let ok = 0, bad = 0;
      for (const it of items.slice().reverse()) { try { await boxUpload(it, $("#col-ust")); ok++; } catch (_) { bad++; } }
      toast(`${ok}건을 장비·로그 보관함에 올렸습니다.${bad ? ` 올리지 못한 ${bad}건은 수집함에 남아 있습니다.` : ""}`, bad ? "err" : "ok"); listItems();
    }));
  };
  listItems();
}
// 오프라인 ↔ 온라인 전환: 인터넷이 다시 되면 로그인 상태를 확인하고 일반 화면으로
addEventListener("online", async () => {
  if (!S.offline || S.standalone) return;
  try { const me = await api("auth/me"); S.me = me; S.offline = false; toast("인터넷에 연결되었습니다. 수집함 자료는 [오프라인 수집함]의 [⬆ 올리기]나 [장비·로그 보관함]에서 올립니다.", "ok"); render(); }
  catch (e) { if (!(e instanceof TypeError)) { S.offline = false; S.me = null; render(); } }
});
// 파일 이름은 영문·숫자만 (한글 이름은 일부 브라우저에서 'download'로 바뀌어 저장됨)
const safeName = () => String(S.me.username || "user").replace(/[^A-Za-z0-9_.-]/g, "") || "user";
function saveBlob(blob, name) {
  const a = document.createElement("a"); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click();
  setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 4000);
}
// 오프라인 수집기: 화면(css·js)·로고·내 장비 목록·명령어를 HTML 파일 한 개로 묶어 내려받기 (서버·인터넷 없이 더블클릭으로 열림)
async function buildStandalone() {
  const cat = await OFF.refresh(S.colScope);
  const get = async (u) => { const r = await fetch(u, { cache: "no-store" }); if (!r.ok) throw new Error(`${u} 를 읽지 못했습니다 (${r.status})`); return r; };
  const uri = async (u) => { const b = await (await get(u)).blob(); return new Promise((ok) => { const fr = new FileReader(); fr.onload = () => ok(fr.result); fr.readAsDataURL(b); }); };
  const [css, js, logo, icon] = await Promise.all([get("assets/app.css").then((r) => r.text()), get("assets/app.js").then((r) => r.text()), uri("assets/img/logo_color.png"), uri("assets/icons/mrs-192.png")]);
  const me = { id: S.me.id, username: S.me.username, full_name: S.me.full_name, role_label: S.me.role_label, permissions: S.me.permissions };
  const data = JSON.stringify({ me, cat }).replace(/</g, "\\u003c");
  const code = js.split("assets/img/logo_color.png").join(logo).split("assets/icons/mrs-192.png").join(icon).replace(/<\/script/gi, "<\\/script");
  const name = (S.me.full_name || S.me.username || "").replace(/[\\/:*?"<>|\s]/g, "");
  const html = `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>MRS 오프라인 수집기 · ${esc(name)}</title><link rel="icon" href="${icon}"><style>${css}</style></head>
<body><div id="app"></div><div id="toasts" aria-live="polite"></div><div id="modal-root"></div><canvas id="confetti" aria-hidden="true"></canvas>
<script>window.MRS_STANDALONE=${data};<\/script><script>${code}<\/script></body></html>`;
  saveBlob(new Blob([html], { type: "text/html;charset=utf-8" }), `MRS_collector_${safeName()}_${nowLocal().slice(0, 10).replace(/-/g, "")}.html`);
}

boot();

// ───────────────────────── 접근성 보조 ─────────────────────────
// 화면을 그린 뒤, 이름표가 없는 입력칸에 가까운 라벨·placeholder·title 로 이름을 붙입니다 (화면 읽기 프로그램용).
// 새로 들어온 요소만 살펴서 큰 표를 다시 그릴 때도 느려지지 않게 합니다.
let a11yId = 0;
const txt = (el) => (el ? el.textContent.trim().split("\n")[0].trim() : "");
function a11yName(el) {
  const tr = el.closest("tr");
  if (tr && (el.type === "radio" || el.type === "checkbox")) for (const td of tr.cells) if (!td.contains(el) && txt(td)) return txt(td);
  let name = el.placeholder || el.title || "";
  if (!name && el.tagName === "SELECT" && el.options.length) name = el.options[0].text.replace(/[…]$/, "");
  const wrap = el.parentElement && el.parentElement.previousElementSibling;
  if (!name && wrap && wrap.tagName === "LABEL") name = txt(wrap);
  if (!name) { const td = el.closest("td"), tb = el.closest("table"); if (td && tb) name = txt(tb.tHead?.rows[0]?.cells[td.cellIndex]); }
  return name;
}
function a11yFix(root) {
  $$("input:not([type=hidden]), select, textarea", root).forEach((el) => {
    if ((el.labels && el.labels.length) || el.hasAttribute("aria-label") || el.hasAttribute("aria-labelledby")) return;
    const prev = el.previousElementSibling;
    if (prev && prev.tagName === "LABEL" && !prev.htmlFor && !prev.querySelector("input,select,textarea")) { if (!el.id) el.id = "a11y-" + (++a11yId); prev.htmlFor = el.id; return; }
    const name = a11yName(el); if (name) el.setAttribute("aria-label", name);
  });
  $$("th", root).forEach((th) => { if (!th.children.length && !th.textContent.trim() && !th.hasAttribute("aria-label")) th.setAttribute("aria-label", "작업"); });
}
// 쪽 제목(h1) 바로 아래 카드 제목은 2단계로 — 쪽마다 한 번 (route 에서 호출)
function a11yHeadings(view) { if (!view.querySelector("h2")) $$("h3:not([aria-level])", view).forEach((h) => h.setAttribute("aria-level", "2")); }
let a11yT = 0, a11yRoots = new Set();
const a11yObs = new MutationObserver((ms) => {
  for (const m of ms) for (const n of m.addedNodes) if (n.nodeType === 1) a11yRoots.add(n);
  if (!a11yRoots.size) return;
  clearTimeout(a11yT);
  a11yT = setTimeout(() => { const roots = [...a11yRoots].filter((r) => r.isConnected); a11yRoots = new Set(); roots.filter((r) => !roots.some((o) => o !== r && o.contains(r))).forEach(a11yFix); }, 80);
});
a11yObs.observe($("#app"), { childList: true, subtree: true });
a11yObs.observe($("#modal-root"), { childList: true, subtree: true });
