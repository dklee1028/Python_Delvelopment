/* MRS 화면 · 앱 시작(boot)과 접근성 보조
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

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
