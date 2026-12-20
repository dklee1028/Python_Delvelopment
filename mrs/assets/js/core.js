/* MRS 화면 · 기본 도구: 화면 요소 찾기, API 호출, 알림, 창(modal), 확인 창, 아이콘
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";
// 프로그램 버전과 갱신 일시: index.php 가 머리(meta)에 적어 줍니다 (sw.js 의 주.부.수 버전, 가장 늦게 바뀐 파일 시각). 파일 한 개로 연 수집기에는 없어서 1.0 만 보입니다
const MRS_VER = (() => { const m = document.querySelector('meta[name="mrs-version"]'), [v, d] = (m ? m.content : "1.0|").split("|"); return { v: v || "1.0", d: d || "" }; })();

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
const can = (p) => S.me && (p === "@admin" ? S.me.role === "admin" : S.me.permissions.includes(p)); // "@admin" = 관리자 역할만 (권한을 켜 줘도 다른 역할은 안 됨)

const toastWarnings = (r) => ((r && r.warnings) || []).forEach((w) => toast(w, "err"));
function toast(msg, kind = "") {
  if (kind === "err" && typeof CLK !== "undefined") CLK.err(); // 2.2.0: 누른 뒤 3초 안에 뜬 오류 알림은 그 클릭에 '클릭 뒤 오류' 표시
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
    // 취소·Esc·바깥 누르기로 닫아도 false 로 끝나야 합니다 (끝나지 않으면 부른 쪽 버튼이 '처리 중'에 멈춤)
    let done = false; const fin = (v) => { if (!done) { done = true; ok(v); } };
    $("#cf-ok", m).onclick = () => { fin(true); m.remove(); };
    new MutationObserver((_, o) => { if (!m.isConnected) { o.disconnect(); fin(false); } }).observe($("#modal-root"), { childList: true });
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
// 종합 판정 칩: 로그로 판정하지 못한 점검 건은 정상이 아니라 '확인 못 함' (작업계획서는 판정이 없어 예전대로)
const ovChip = (r, label) => r.overall_status ? chip(r.overall_status, label) : r.report_type === "workplan" ? chip("normal", label) : '<span class="chip gray">확인 못 함</span>';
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
  leaf: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.5 19 2c1 2 2 4.2 2 8 0 5.5-4.8 10-10 10Z"/><path d="M2 21c0-3 1.9-5.4 5.2-6.1C9.5 14.4 12 13 13 11"/></svg>', // 2.5.0 계절·명절 테마 단추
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

/* 출력(2026-12-10, 사용자 지시 "출력이 필요한 곳은 출력을 지원"): 보이지 않는 틀(#mrs-print)에 인쇄용 문서를 만들어 브라우저의 인쇄 창을 엽니다(PDF 로 저장도 여기서).
   머리에는 제목·조건·출력 일시·출력한 사람·"내부용"이 적힙니다. mrsPrint = 만든 표를 출력, mrsPrintView = 지금 화면을 그대로(접힌 곳은 펼치고 버튼·입력 칸은 빼고) 출력 */
function mrsPrint({ title, sub = "", html = "", wide = false }) {
  const old = $("#mrs-print"); if (old) old.remove();
  const f = document.createElement("iframe"); f.id = "mrs-print"; f.title = "출력"; f.setAttribute("aria-hidden", "true"); f.tabIndex = -1;
  f.style.cssText = "position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden"; document.body.appendChild(f);
  const d = new Date(), p2 = (n) => String(n).padStart(2, "0"), when = `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())} ${p2(d.getHours())}:${p2(d.getMinutes())}`;
  const css = `@page { size: A4 ${wide ? "landscape" : "portrait"}; margin: 12mm; }
    html, body.mrs-print { background: #fff !important; color: #111; height: auto; overflow: visible; display: block; margin: 0; padding: 0; font-size: 11px; }
    .pr-head { border-bottom: 2px solid #1b3a5c; padding-bottom: 6px; margin-bottom: 10px; } .pr-head h1 { font-size: 17px; margin: 0 0 3px; color: #1b3a5c; }
    .pr-sub { font-size: 11px; color: #333; } .pr-meta { font-size: 10px; color: #666; margin-top: 2px; }
    .pr-sum { margin: 0 0 8px; font-size: 11px; } table.pr { width: 100%; border-collapse: collapse; } table.pr th, table.pr td { border: 1px solid #b9c2cc; padding: 4px 6px; vertical-align: top; text-align: left; font-size: 10.5px; }
    table.pr th { background: #eef2f6; white-space: nowrap; } table.pr td.pre { white-space: pre-wrap; word-break: break-word; } table.pr td.nw { white-space: nowrap; } table.pr tr { break-inside: avoid; } thead { display: table-header-group; }
    .pr-empty { padding: 20px; text-align: center; color: #666; border: 1px dashed #b9c2cc; }
    .pr-view .card { box-shadow: none !important; border: 1px solid #c8d0d8; break-inside: auto; margin-top: 8px; animation: none !important; } .pr-view * { animation: none !important; transition: none !important; }
    .pr-view a { color: inherit; text-decoration: none; } .pr-view [style*="overflow"] { overflow: visible !important; } .pr-view details > summary { list-style: none; font-weight: 700; }`;
  const doc = f.contentDocument; doc.open();
  doc.write(`<!doctype html><html lang="ko"><head><meta charset="utf-8"><title>${esc(title)}</title><link rel="stylesheet" href="assets/app.css"><style>${css}</style></head><body class="mrs-print">
    <header class="pr-head"><h1>${esc(title)}</h1>${sub ? `<div class="pr-sub">${esc(sub)}</div>` : ""}<div class="pr-meta">출력 ${when} · ${esc(S.me ? S.me.full_name || S.me.username || "" : "")} · 내부용</div></header>${html}</body></html>`);
  doc.close();
  let done = false; const go = () => { if (done) return; done = true; try { f.contentWindow.focus(); if (!window.MRS_NO_PRINT) f.contentWindow.print(); } catch (_) {} };
  const css1 = doc.querySelector("link"); if (css1) { css1.onload = () => setTimeout(go, 50); css1.onerror = go; } setTimeout(go, 1500);
  return f;
}
function mrsPrintView(title, sub, node, { wide = true, drop = "" } = {}) {
  const c = node.cloneNode(true);
  $$("details", c).forEach((x) => x.open = true);
  $$("button, input, select, textarea, label, .btn, .tabs, .wl-picks, .no-print, .skeleton, [hidden]" + (drop ? ", " + drop : ""), c).forEach((x) => x.remove());
  return mrsPrint({ title, sub, wide, html: `<div class="pr-view">${c.innerHTML}</div>` });
}
