/* MRS 화면 · 사용 기록(화면 클릭) 모으기와 관리자 전용 모니터링 (MRS 2.2.0, 2026-12-19)
   사용자 지시(2026-12-19): "클릭위치마다 로그를남겨 데이타를 누적한다... 이것은 관리자만 볼수 있도록 화면을 제공하고 시스템 개선에 사용할 수 있도록 한다...
   일/주/월/년간을 모니터링 할 수 있도록 한다. 파일을 db에 보관하고 다운로드 가능하게 한다."
   - CLK: 로그인한 화면에서 클릭마다 화면 이름·누른 곳 이름·영역·좌표를 모아 8초마다(또는 25개마다, 창을 닫거나 숨길 때) track/clicks 로 보냄.
     입력칸에 적은 값·비밀번호는 보내지 않고, 칸의 이름(안내 글)만 보냄. 오프라인 수집함·수집기 파일에서는 모으지 않음.
     같은 곳을 1초 안에 3번 넘게 누르면 '반복 클릭'(답답함 신호), 누른 뒤 3초 안에 오류 알림이 뜨면 '클릭 뒤 오류' 표시를 붙임.
   - pageUsage: 관리자만 메뉴에 보이고 서버도 관리자만 허락. [모니터링] 일·주·월·년, [클릭 원본], [보관 파일 · 설정](DB 안에 보관한 엑셀 파일 내려받기).
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

const CLK = {
  q: [], on: true, timer: 0, sess: Math.random().toString(36).slice(2, 12), lastKey: "", lastT: 0, rep: 0,
  label(el) {
    const clean = (s) => String(s || "").replace(/\s+/g, " ").trim();
    const tag = el.tagName.toLowerCase();
    if (/^(input|select|textarea)$/.test(tag)) {
      const lb = el.id && document.querySelector(`label[for="${CSS.escape(el.id)}"]`);
      const name = clean(el.getAttribute("aria-label") || (lb && lb.textContent) || el.placeholder || el.title || el.name || (el.closest("label") && el.closest("label").textContent) || el.type);
      return `${tag === "select" ? "고르기" : el.type === "checkbox" ? "체크" : el.type === "radio" ? "선택" : "입력칸"}: ${name}`.slice(0, 120); // 적은 값은 보내지 않음
    }
    let t = clean(el.getAttribute("aria-label") || el.getAttribute("title") || "");
    if (!t) t = clean(el.innerText || el.textContent || "");
    if (!t && el.querySelector) { const im = el.querySelector("img[alt]"); if (im) t = clean(im.alt); }
    if (!t) t = el.id ? "#" + el.id : tag;
    if (tag === "tr") t = "표 줄: " + t;
    return t.slice(0, 120);
  },
  area(el) {
    return el.closest(".modal") ? "modal" : el.closest("#side") ? "nav" : el.closest("#subnav") ? "subnav" : el.closest("header.top") ? "top" : el.closest("#view") ? "view" : "other";
  },
  page() { return (location.hash.replace(/^#\/?/, "").split("/")[0] || "dashboard").replace(/[^a-z0-9_-]/gi, "").slice(0, 60); },
  click(e) {
    if (!S.me || S.offline || S.standalone || !CLK.on || !e.isTrusted) return;
    const raw = e.target instanceof Element ? e.target : null; if (!raw) return;
    const el = raw.closest('a,button,input,select,textarea,label,summary,[role="button"],[role="tab"],[data-r],tr.click,tr[data-id],.chip,.click,[tabindex]:not([tabindex="-1"])') || raw;
    const area = CLK.area(el);
    let t = CLK.label(el);
    // 표·카드 같은 큰 칸을 누르면 그 안의 글 전체가 이름이 되지 않게: 누른 자리의 짧은 글, 없으면 '빈 곳'
    if (t.length > 60 && !/^(a|button|tr)$/i.test(el.tagName)) { const own = String(raw.innerText || raw.textContent || "").replace(/\s+/g, " ").trim(); t = own && own.length <= 60 ? own : "빈 곳 (" + (US_AREA[area] || area) + ")"; }
    if (area === "modal") { const h = el.closest(".modal").querySelector("h3,h2"); if (h) t = (h.textContent.replace(/\s+/g, " ").trim().slice(0, 40) + " › " + t).slice(0, 200); }
    const page = CLK.page(), key = page + "|" + t, now = Date.now();
    CLK.rep = key === CLK.lastKey && now - CLK.lastT < 1000 ? CLK.rep + 1 : 1; CLK.lastKey = key; CLK.lastT = now;
    CLK.q.push({ page, title: ($("#page-title") || {}).textContent || "", t, tag: el.tagName.toLowerCase(), area, x: Math.round(e.clientX), y: Math.round(e.clientY + scrollY), vw: innerWidth, vh: innerHeight, flag: CLK.rep >= 3 ? "rage" : "", ts: now });
    if (CLK.q.length >= 25) CLK.flush(); else if (!CLK.timer) CLK.timer = setTimeout(() => CLK.flush(), 8000);
  },
  err() { const l = CLK.q[CLK.q.length - 1]; if (l && Date.now() - l.ts < 3000) l.flag = "err"; },
  flush(keep = false) {
    clearTimeout(CLK.timer); CLK.timer = 0;
    if (!CLK.q.length || !S.me || S.offline) return;
    const batch = CLK.q.splice(0, 60), now = Date.now();
    const body = "b64:" + btoa(unescape(encodeURIComponent(JSON.stringify({ sess: CLK.sess, ev: batch.map(({ ts, ...r }) => ({ ...r, dt: now - ts })) }))));
    fetch(apiUrl("track/clicks"), { method: "POST", headers: { "X-MRS": "1", "Content-Type": "text/plain" }, body, credentials: "same-origin", keepalive: keep && body.length < 60000 })
      .then((r) => r.ok ? r.json() : null).then((d) => { if (d && d.on === false) { CLK.on = false; CLK.q = []; } })
      .catch(() => { if (!keep && CLK.q.length < 300) CLK.q.unshift(...batch); }); // 인터넷이 잠깐 끊기면 다음에 다시 (한 번 더 모아 보냄)
    if (CLK.q.length) CLK.timer = setTimeout(() => CLK.flush(), 1000);
  },
};
document.addEventListener("click", CLK.click, true);
addEventListener("visibilitychange", () => { if (document.visibilityState === "hidden") CLK.flush(true); });
addEventListener("pagehide", () => CLK.flush(true));

// ───────────────────────── 관리자 화면 ─────────────────────────
const US_PER = [["day", "일"], ["week", "주"], ["month", "월"], ["year", "년"]];
const US_AREA = { view: "본문", nav: "왼쪽 메뉴", subnav: "위 탭", top: "위 띠", modal: "창", other: "기타" };
const usPage = (k) => ({ report: "점검 건 · 보고서 상세", incident: "지원 건 상세", equipment: "장비 상세", usage: "사용 기록 모니터링" }[k] || (ROUTES.find((r) => r[0] === k) || [, k || "-"])[1]);
const usFmt = (n) => Number(n || 0).toLocaleString("ko-KR");
const usDelta = (a, b) => { if (!b) return a ? '<span class="us-up">새로 생김</span>' : '<span class="muted">-</span>'; const p = Math.round((a - b) / b * 100); return p === 0 ? '<span class="muted">같음</span>' : `<span class="${p > 0 ? "us-up" : "us-dn"}">${p > 0 ? "▲" : "▼"} ${Math.abs(p)}%</span>`; };
const usShift = (d, per, k) => { const t = new Date(d + "T00:00:00"); if (per === "day") t.setDate(t.getDate() + k); else if (per === "week") t.setDate(t.getDate() + 7 * k); else if (per === "month") t.setMonth(t.getMonth() + k, 1); else t.setFullYear(t.getFullYear() + k); return t.toLocaleDateString("sv-SE"); };
const usToday = () => new Date().toLocaleDateString("sv-SE");
const usKb = (b) => b >= 1048576 ? (b / 1048576).toFixed(1) + "MB" : Math.max(1, Math.round(b / 1024)) + "KB";

async function pageUsage(v) {
  if (!S.me || S.me.role !== "admin") { v.innerHTML = '<div class="missing">관리자만 볼 수 있는 화면입니다.</div>'; return; }
  const F = S.useF = S.useF || { tab: "mon", period: "week", date: usToday(), user: 0, page: "", mapPage: "" };
  v.innerHTML = `<div class="row us-head"><div class="tabs" style="margin:0;border:0" id="us-tabs">${[["mon", "모니터링"], ["raw", "클릭 원본"], ["files", "보관 파일 · 설정"]].map(([k, l]) => `<button data-ut="${k}" class="${F.tab === k ? "on" : ""}">${l}</button>`).join("")}</div>
    <span class="small muted right">관리자 전용 · 화면 클릭을 모아 시스템 개선에 씁니다</span></div><div id="us-body"></div>`;
  $$("[data-ut]", v).forEach((b) => b.onclick = () => { F.tab = b.dataset.ut; $$("[data-ut]", v).forEach((x) => x.classList.toggle("on", x === b)); draw(); });
  const body = $("#us-body", v);
  const draw = () => { clearInterval(S.useLive); body.innerHTML = '<div class="skeleton"></div><div class="skeleton" style="width:70%"></div>'; return (F.tab === "raw" ? usRaw : F.tab === "files" ? usFiles : usMon)(body, F).catch((e) => body.innerHTML = `<div class="missing">${esc(e.message)}</div>`); };
  await draw();
}

async function usMon(box, F) {
  const qs = () => `period=${F.period}&date=${F.date}&user=${F.user || 0}&page=${encodeURIComponent(F.page)}`;
  const d = await api("usage/summary?" + qs());
  const rangeTxt = d.period === "day" ? d.from : d.period === "year" ? d.from.slice(0, 4) + "년" : d.period === "month" ? d.from.slice(0, 7).replace("-", "년 ") + "월" : `${d.from} ~ ${d.to.slice(5)}`;
  const T = d.total, P = d.prev, max = Math.max(1, ...d.series.map((s) => Math.max(s.n, s.prev)));
  const pmax = Math.max(1, ...d.pages.map((p) => p.n)), umax = Math.max(1, ...d.users.map((u) => u.n));
  const hmax = Math.max(1, ...d.heat.flat());
  const seen = new Set(d.pages.map((p) => p.page));
  const unused = ROUTES.filter((r) => navOk(r) && !seen.has(r[0]));
  const areaT = Object.values(d.areas).reduce((a, b) => a + b, 0) || 1;
  const W = 1000, H = 210, bw = W / d.series.length; // 글자가 늘어나지 않게 비율은 그대로 두고 폭에 맞춰 줄임
  const prevPts = d.series.map((s, i) => `${(i + .5) * bw},${H - 18 - s.prev / max * (H - 34)}`).join(" ");
  const chart = `<svg class="us-chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="기간별 클릭 수 막대 그래프">
      ${[.25, .5, .75, 1].map((g) => `<line x1="0" x2="${W}" y1="${H - 18 - g * (H - 34)}" y2="${H - 18 - g * (H - 34)}" class="us-grid"/>`).join("")}
      ${d.series.map((s, i) => { const h = s.n / max * (H - 34); return `<g class="us-b" style="--d:${i * 18}ms"><rect x="${i * bw + bw * .18}" y="${H - 18 - h}" width="${bw * .64}" height="${Math.max(h, s.n ? 2 : 0)}" rx="3"><title>${esc(s.label)} · 클릭 ${usFmt(s.n)}회 · ${s.u}명 (앞 기간 ${usFmt(s.prev)}회)</title></rect>
        ${d.series.length <= 31 ? `<text x="${(i + .5) * bw}" y="${H - 4}" text-anchor="middle">${esc(d.period === "month" ? (i % 2 ? "" : s.label) : s.label)}</text>` : ""}</g>`; }).join("")}
      <polyline points="${prevPts}" class="us-prev"><title>앞 기간</title></polyline></svg>`;
  box.innerHTML = `
  <div class="row us-bar">
    <div class="seg" role="group" aria-label="기간 단위">${US_PER.map(([k, l]) => `<button data-per="${k}" class="${F.period === k ? "on" : ""}">${l}</button>`).join("")}</div>
    <button class="btn sm ghost" id="us-prev" aria-label="앞 기간">◀</button><b class="us-range">${esc(rangeTxt)}</b><button class="btn sm ghost" id="us-next" aria-label="다음 기간">▶</button>
    <button class="btn sm ghost" id="us-today">오늘</button>
    <select id="us-user" aria-label="사용자 거르기"><option value="0">모든 사용자</option>${d.user_list.map((u) => `<option value="${u.id}" ${+F.user === u.id ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select>
    <select id="us-page" aria-label="화면 거르기"><option value="">모든 화면</option>${[...new Set([...d.pages.map((p) => p.page), ...(F.page ? [F.page] : [])])].map((k) => `<option value="${esc(k)}" ${F.page === k ? "selected" : ""}>${esc(usPage(k))}</option>`).join("")}</select>
    <span class="right us-live" title="최근 5분 동안의 클릭"><i></i>지금 ${d.live.u}명 · 5분간 ${usFmt(d.live.n)}회</span>
    <button class="btn sm" id="us-save" title="지금 보는 기간의 기록을 엑셀 파일로 만들어 DB 에 보관합니다">${I.down} 이 기간 파일로 보관</button>
  </div>
  ${d.on ? "" : '<div class="hint-box" style="margin-top:8px">' + I.warn + '<span>지금 클릭 모으기가 <b>꺼져 있습니다</b>. [보관 파일 · 설정]에서 켤 수 있습니다.</span></div>'}
  ${d.first_day ? "" : '<div class="hint-box" style="margin-top:8px">' + I.info + '<span>아직 모인 기록이 없습니다. 사용자들이 화면을 쓰기 시작하면 몇 초 뒤부터 여기에 쌓입니다.</span></div>'}
  <div class="grid g5 us-kpi">
    ${[["클릭 수", T.n, P.n, ""], ["사용한 사람", T.u, P.u, "명"], ["사용한 화면", T.pg, P.pg, "개"], ["반복 클릭", T.r, P.r, "회", "같은 곳을 1초 안에 3번 넘게 누름 — 반응이 느리거나 눌린 줄 모르는 곳"], ["클릭 뒤 오류", T.e, P.e, "회", "누르고 3초 안에 오류 알림이 뜬 클릭"]].map(([l, n, p, u, tip], i) =>
      `<div class="card kpi us-k${i > 2 && n ? " warn" : ""}" ${tip ? `title="${esc(tip)}"` : ""}><div class="l">${l}</div><div class="v"><span data-count="${n}">0</span><small>${u}</small></div><div class="small">앞 기간 ${usFmt(p)}${u} · ${usDelta(n, p)}</div></div>`).join("")}
  </div>
  <div class="card us-chart-card"><div class="row"><h3 style="margin:0">${{ day: "시간별", week: "요일별", month: "날짜별", year: "달별" }[d.period]} 클릭</h3><span class="small muted right"><i class="us-lg b"></i>이 기간 <i class="us-lg p"></i>앞 기간 (${esc(d.prev_from)} ~ ${esc(d.prev_to)})</span></div><div class="us-chart-w">${chart}</div></div>
  <div class="grid g2 us-g">
    <div class="card"><h3>화면별 사용</h3>${d.pages.length ? `<ul class="us-list">${d.pages.slice(0, 15).map((p) => `<li><button class="us-pg" data-pg="${esc(p.page)}" title="이 화면만 보기"><span>${esc(usPage(p.page))}</span><b>${usFmt(p.n)}</b></button><div class="bar"><i data-w="${p.n / pmax * 100}"></i></div><span class="small muted">${p.u}명${p.r ? ` · <span class="t-amber">반복 ${p.r}</span>` : ""}${p.e ? ` · <span class="t-red">오류 ${p.e}</span>` : ""}</span></li>`).join("")}</ul>` : '<div class="empty small">기록이 없습니다.</div>'}</div>
    <div class="card"><h3>많이 누른 곳 Top 30</h3><div class="us-scroll"><table class="t"><thead><tr><th>#</th><th>화면</th><th>누른 곳</th><th class="num">클릭</th><th class="num">사람</th></tr></thead><tbody>
      ${d.targets.map((t, i) => `<tr><td class="muted">${i + 1}</td><td class="small nowrap">${esc(usPage(t.page))}</td><td>${esc(t.target)}${t.r ? ' <span class="chip warning">반복</span>' : ""}${t.e ? ' <span class="chip critical">오류</span>' : ""}</td><td class="num"><b>${usFmt(t.n)}</b></td><td class="num">${t.u}</td></tr>`).join("") || '<tr><td colspan="5" class="muted">기록이 없습니다.</td></tr>'}</tbody></table></div></div>
  </div>
  <div class="grid g2 us-g">
    <div class="card"><h3>사용자별</h3><div class="us-scroll"><table class="t"><thead><tr><th>사용자</th><th>클릭</th><th class="num">사용한 날</th><th>가장 많이 쓴 화면</th><th>마지막 클릭</th></tr></thead><tbody>
      ${d.users.map((u) => `<tr class="click" data-uu="${u.user_id}" title="이 사용자만 보기"><td><b>${esc(u.name)}</b> <span class="small muted">${esc(u.role)}</span></td><td style="min-width:120px"><div class="row" style="gap:6px"><div class="bar" style="flex:1"><i data-w="${u.n / umax * 100}"></i></div><b class="small">${usFmt(u.n)}</b></div></td><td class="num">${u.days}</td><td class="small">${esc(usPage(u.top_page))}</td><td class="small muted nowrap">${dt(u.last_at)}</td></tr>`).join("") || '<tr><td colspan="5" class="muted">기록이 없습니다.</td></tr>'}</tbody></table></div></div>
    <div class="card"><h3>요일 × 시간</h3>${d.raw_ok || !d.first_day ? "" : `<p class="small muted">원본 줄은 ${esc(d.raw_from)} 부터 남아 있어 그 앞은 빠져 있습니다.</p>`}
      <div class="us-heat" role="table" aria-label="요일과 시간별 클릭 수">${["월", "화", "수", "목", "금", "토", "일"].map((w, r) => `<div class="us-hr" role="row"><span class="us-hl" role="rowheader">${w}</span>${d.heat[r].map((n, h) => `<i role="cell" style="--a:${n ? .12 + .88 * n / hmax : 0}" title="${w}요일 ${h}시 · ${usFmt(n)}회"></i>`).join("")}</div>`).join("")}
      <div class="us-hr us-hx"><span class="us-hl"></span>${Array.from({ length: 24 }, (_, h) => `<em>${h % 3 ? "" : h}</em>`).join("")}</div></div></div>
  </div>
  <div class="grid g2 us-g">
    <div class="card"><h3>클릭 위치 지도</h3><div class="row" style="gap:6px;margin-bottom:6px"><select id="us-mp" aria-label="지도로 볼 화면">${d.pages.map((p) => `<option value="${esc(p.page)}" ${(F.mapPage || (d.pages[0] || {}).page) === p.page ? "selected" : ""}>${esc(usPage(p.page))} (${usFmt(p.n)})</option>`).join("") || '<option value="">기록 없음</option>'}</select><span class="small muted">점 하나 = 클릭 하나 · <i class="us-dot"></i>보통 <i class="us-dot r"></i>반복·오류 · 창 안 클릭은 네모</span></div>
      <div class="us-map-w"><canvas id="us-map" width="960" height="600" aria-label="클릭 위치 지도"></canvas><div class="us-map-tip small muted" id="us-map-tip"></div></div></div>
    <div class="card"><h3>개선 참고</h3>
      <div class="us-tip"><b>반복 클릭 · 클릭 뒤 오류가 많은 곳</b>${d.flags.length ? `<ul>${d.flags.map((f) => `<li><span class="small muted">${esc(usPage(f.page))}</span> ${esc(f.target)} — ${f.r ? `<span class="t-amber">반복 ${f.r}</span>` : ""}${f.r && f.e ? " · " : ""}${f.e ? `<span class="t-red">오류 ${f.e}</span>` : ""} <span class="small muted">/ 클릭 ${usFmt(f.n)}</span></li>`).join("")}</ul>` : '<p class="small muted">없습니다.</p>'}</div>
      <div class="us-tip"><b>이 기간에 아무도 쓰지 않은 메뉴</b>${d.first_day ? (unused.length ? `<p>${unused.map((r) => `<span class="chip gray">${esc(r[1])}</span>`).join(" ")}</p>` : '<p class="small muted">모든 메뉴가 쓰였습니다.</p>') : '<p class="small muted">기록이 쌓이면 보입니다.</p>'}</div>
      <div class="us-tip"><b>어디를 누르나</b><div class="us-areas">${Object.entries(d.areas).sort((a, b) => b[1] - a[1]).map(([k, n]) => `<span><em style="--w:${n / areaT * 100}%"></em>${esc(US_AREA[k] || k)} <b>${Math.round(n / areaT * 100)}%</b></span>`).join("") || '<span class="small muted">기록 없음</span>'}</div>
        <p class="small muted" style="margin-top:6px">휴대폰·좁은 화면(폭 900px 미만) 클릭 ${d.mobile.n ? Math.round(d.mobile.m / d.mobile.n * 100) : 0}%</p></div>
    </div>
  </div>`;
  animate(box);
  const go = () => usMon(box, F);
  $$("[data-per]", box).forEach((b) => b.onclick = () => { F.period = b.dataset.per; go(); });
  $("#us-prev", box).onclick = () => { F.date = usShift(d.date, F.period, -1); go(); };
  $("#us-next", box).onclick = () => { F.date = usShift(d.date, F.period, 1); go(); };
  $("#us-today", box).onclick = () => { F.date = usToday(); go(); };
  $("#us-user", box).onchange = (e) => { F.user = +e.target.value; go(); };
  $("#us-page", box).onchange = (e) => { F.page = e.target.value; go(); };
  $$("[data-pg]", box).forEach((b) => b.onclick = () => { F.page = F.page === b.dataset.pg ? "" : b.dataset.pg; go(); });
  $$("[data-uu]", box).forEach((tr) => tr.onclick = () => { F.user = +F.user === +tr.dataset.uu ? 0 : +tr.dataset.uu; go(); });
  $("#us-save", box).onclick = (e) => busy(e.currentTarget, async () => { await api("usage/files", { method: "POST", body: { from: d.from, to: d.to, note: `모니터링 화면에서 (${rangeTxt})` } }); toast("이 기간 기록을 파일로 만들어 DB 에 보관했습니다. [보관 파일 · 설정]에서 내려받을 수 있습니다.", "ok"); });
  const mp = $("#us-mp", box);
  const drawMap = async () => {
    const cv = $("#us-map", box), x = cv.getContext("2d"), page = mp.value; F.mapPage = page; x.clearRect(0, 0, cv.width, cv.height);
    // 화면 틀(2.0.0 디자인: 위 72px 띠, 왼쪽 104px 메뉴 줄)을 옅게 그려 위치를 가늠하게 함. 좌표는 화면 폭 기준으로 줄임
    const sc = cv.width / 1440; const cs = getComputedStyle(document.documentElement);
    x.fillStyle = "rgba(74,85,103,.10)"; x.fillRect(0, 0, 104 * sc, cv.height); x.fillStyle = "rgba(25,105,165,.07)"; x.fillRect(0, 0, cv.width, 72 * sc);
    if (!page) return;
    const r = await api(`usage/points?${qs()}&page=${encodeURIComponent(page)}`).catch(() => ({ points: [] }));
    const n = r.points.length; $("#us-map-tip", box).textContent = n ? `${usFmt(n)}개 클릭 (최근 5,000개까지) · 화면 폭에 맞춰 줄여 그림` : "좌표가 있는 클릭이 없습니다.";
    const blue = cs.getPropertyValue("--blue").trim() || "#1969a5";
    r.points.forEach(([px, py, vw, , area, , flag]) => {
      const s2 = cv.width / Math.max(vw, 320), X = px * s2, Y = py * s2; if (Y > cv.height) return;
      x.globalAlpha = n > 800 ? .25 : .45; x.fillStyle = flag ? "#d64545" : blue;
      if (area === "modal") x.fillRect(X - 3, Y - 3, 6, 6); else { x.beginPath(); x.arc(X, Y, flag ? 5 : 4, 0, 7); x.fill(); }
    });
    x.globalAlpha = 1;
  };
  mp.onchange = drawMap; drawMap();
  // 일 단위로 오늘을 보고 있으면 30초마다 저절로 새로 읽음 (보는 동안만)
  clearInterval(S.useLive);
  if (F.period === "day" && d.date === usToday()) S.useLive = setInterval(() => { if (!box.isConnected) return clearInterval(S.useLive); if (!document.hidden && !$(".modal-bg")) go(); }, 30000);
}

async function usRaw(box, F) {
  const R = F.raw = F.raw || { from: usShift(usToday(), "day", -6), to: usToday(), q: "", flag: "", off: 0 };
  const d = await api(`usage/raw?from=${R.from}&to=${R.to}&user=${F.user || 0}&page=${encodeURIComponent(F.page)}&q=${encodeURIComponent(R.q)}&flag=${R.flag}&off=${R.off}`);
  box.innerHTML = `<div class="row us-bar"><label class="small">기간 <input type="date" id="ur-f" value="${esc(d.from)}"> ~ <input type="date" id="ur-t" value="${esc(d.to)}"></label>
      <input id="ur-q" placeholder="누른 곳·화면·사용자 찾기" value="${esc(R.q)}" style="min-width:200px">
      <select id="ur-fl" aria-label="표시 거르기"><option value="">모든 클릭</option><option value="rage" ${R.flag === "rage" ? "selected" : ""}>반복 클릭만</option><option value="err" ${R.flag === "err" ? "selected" : ""}>클릭 뒤 오류만</option></select>
      <button class="btn sm" id="ur-go">찾기</button>${F.user || F.page ? `<span class="small muted">모니터링에서 고른 ${F.user ? "사용자" : ""}${F.user && F.page ? "·" : ""}${F.page ? "화면(" + esc(usPage(F.page)) + ")" : ""}만 <button class="btn sm ghost" id="ur-clr">모두 보기</button></span>` : ""}
      <span class="right small muted">${usFmt(d.total)}줄</span><button class="btn sm" id="ur-save">${I.down} 이 기간 파일로 보관</button></div>
    <div class="card" style="margin-top:8px;padding:0"><div class="us-scroll" style="max-height:none"><table class="t"><thead><tr><th>시각</th><th>사용자</th><th>화면</th><th>누른 곳</th><th>영역</th><th class="num">위치(x,y)</th><th>화면 크기</th><th></th></tr></thead><tbody>
      ${d.rows.map((r) => `<tr><td class="small nowrap">${esc(r.at)}</td><td class="small">${esc(r.user_name)}</td><td class="small nowrap">${esc(usPage(r.page))}</td><td>${esc(r.target)}</td><td class="small">${esc(US_AREA[r.area] || r.area)}</td><td class="num small mono">${r.x},${r.y}</td><td class="small muted mono">${r.vw}×${r.vh}</td><td>${r.flag === "rage" ? '<span class="chip warning">반복</span>' : r.flag === "err" ? '<span class="chip critical">오류</span>' : ""}</td></tr>`).join("") || '<tr><td colspan="8"><div class="empty small">기록이 없습니다.</div></td></tr>'}</tbody></table></div></div>
    <div class="row" style="margin-top:8px;justify-content:center;gap:8px"><button class="btn sm" id="ur-pv" ${d.off ? "" : "disabled"}>◀ 앞</button><span class="small muted">${d.total ? `${usFmt(d.off + 1)}–${usFmt(Math.min(d.off + 100, d.total))}` : "0"} / ${usFmt(d.total)}</span><button class="btn sm" id="ur-nx" ${d.off + 100 < d.total ? "" : "disabled"}>다음 ▶</button></div>`;
  const go = () => usRaw(box, F);
  $("#ur-go", box).onclick = () => { Object.assign(R, { from: $("#ur-f", box).value, to: $("#ur-t", box).value, q: $("#ur-q", box).value.trim(), flag: $("#ur-fl", box).value, off: 0 }); go(); };
  $("#ur-q", box).onkeydown = (e) => { if (e.key === "Enter") $("#ur-go", box).click(); };
  $("#ur-fl", box).onchange = () => $("#ur-go", box).click();
  $("#ur-clr", box) && ($("#ur-clr", box).onclick = () => { F.user = 0; F.page = ""; R.off = 0; go(); });
  $("#ur-pv", box).onclick = () => { R.off = Math.max(0, R.off - 100); go(); };
  $("#ur-nx", box).onclick = () => { R.off += 100; go(); };
  $("#ur-save", box).onclick = (e) => busy(e.currentTarget, async () => { await api("usage/files", { method: "POST", body: { from: $("#ur-f", box).value, to: $("#ur-t", box).value, note: "클릭 원본 화면에서" } }); toast("파일로 만들어 DB 에 보관했습니다.", "ok"); });
}

async function usFiles(box, F) {
  const d = await api("usage/files");
  const mStart = usToday().slice(0, 8) + "01";
  box.innerHTML = `<div class="grid g2 us-g">
    <div class="card"><h3>모으기 설정</h3>
      <label class="row" style="gap:8px"><input type="checkbox" id="uf-on" ${d.on ? "checked" : ""}> <b>화면 클릭 모으기</b> <span class="small muted">끄면 새로 모으지 않습니다 (모인 기록은 그대로)</span></label>
      <label class="row" style="gap:8px;margin-top:10px">클릭 원본 줄 보관 <select id="uf-keep">${[[6, "6개월"], [12, "12개월"], [24, "24개월"], [36, "36개월"], [60, "60개월"], [0, "무기한"]].map(([k, l]) => `<option value="${k}" ${d.keep_months === k ? "selected" : ""}>${l}</option>`).join("")}</select></label>
      <p class="small muted" style="margin-top:6px">보관 기간이 지난 원본 줄은 <b>그 달 기록 파일이 DB 에 보관된 뒤에만</b> 지웁니다. 일·주·월·년 모니터링 합계와 보관 파일은 지우지 않습니다.<br>지금 원본 ${usFmt(d.raw_rows)}줄${d.raw_from ? ` (${esc(d.raw_from)} 부터)` : ""} · 매달 첫 접속 때 지난달 파일을 저절로 만듭니다${d.archive_month ? ` (마지막 확인 ${esc(d.archive_month)})` : ""}.</p>
      <div class="row" style="margin-top:8px;gap:6px"><button class="btn sm primary" id="uf-save">설정 저장</button><button class="btn sm" id="uf-arch" title="매달 자동으로 하는 일을 지금 합니다">지난달까지 파일 지금 만들기</button></div></div>
    <div class="card"><h3>기간을 골라 파일 만들기</h3>
      <div class="row" style="gap:6px;flex-wrap:wrap"><input type="date" id="uf-f" value="${mStart}"> ~ <input type="date" id="uf-t" value="${usToday()}">
        ${[["오늘", usToday(), usToday()], ["이번 달", mStart, usToday()], ["올해", usToday().slice(0, 4) + "-01-01", usToday()]].map(([l, a, b]) => `<button class="btn sm ghost" data-rg="${a}|${b}">${l}</button>`).join("")}</div>
      <input id="uf-note" placeholder="메모 (선택)" style="width:100%;margin-top:8px" maxlength="300">
      <p class="small muted" style="margin-top:6px">엑셀 한 파일에 요약·화면별·많이 누른 곳·사용자별·날짜별·원본 시트가 들어갑니다. 원본이 ${usFmt(20000)}줄을 넘으면 나머지는 CSV 파일로 나눠 함께 보관합니다. 한 번에 1년까지.</p>
      <button class="btn primary" id="uf-make" style="margin-top:6px">${I.down} 파일 만들어 DB 에 보관</button></div>
  </div>
  <div class="card" style="margin-top:12px"><div class="row"><h3 style="margin:0">DB 에 보관한 기록 파일</h3><span class="small muted right">${d.files.length}개</span></div>
    <div class="us-scroll" style="max-height:none;margin-top:8px"><table class="t"><thead><tr><th>파일</th><th>기간</th><th>구분</th><th class="num">원본 줄</th><th class="num">크기</th><th>만든 사람 · 때</th><th></th></tr></thead><tbody>
    ${d.files.map((f) => `<tr><td><b>${esc(f.name)}</b>${f.note ? `<div class="small muted">${esc(f.note)}</div>` : ""}</td><td class="small nowrap">${esc(f.from)} ~ ${esc(f.to)}</td><td>${f.kind === "auto" ? '<span class="chip pms">매달 자동</span>' : '<span class="chip draft">직접</span>'} <span class="small muted">${f.fmt === "xlsx" ? "엑셀" : "CSV"}</span></td><td class="num">${usFmt(f.rows)}</td><td class="num small">${usKb(f.size)}</td><td class="small muted">${esc(f.by || "")}<div>${dt(f.at)}</div></td>
      <td class="nowrap"><a class="btn sm" href="${apiUrl(`usage/files/${f.id}/download`)}" download>${I.down} 내려받기</a><button class="btn sm ghost danger" data-del="${f.id}" aria-label="${esc(f.name)} 삭제">삭제</button></td></tr>`).join("") || '<tr><td colspan="7"><div class="empty small">아직 보관한 파일이 없습니다.</div></td></tr>'}</tbody></table></div></div>`;
  const go = () => usFiles(box, F);
  $$("[data-rg]", box).forEach((b) => b.onclick = () => { const [a, c] = b.dataset.rg.split("|"); $("#uf-f", box).value = a; $("#uf-t", box).value = c; });
  $("#uf-save", box).onclick = (e) => busy(e.currentTarget, async () => { await api("usage/settings", { method: "PUT", body: { on: $("#uf-on", box).checked, keep_months: +$("#uf-keep", box).value } }); CLK.on = $("#uf-on", box).checked; toast("저장했습니다.", "ok"); go(); });
  $("#uf-arch", box).onclick = (e) => busy(e.currentTarget, async () => { await api("usage/archive", { method: "POST" }); toast("지난달까지 기록 파일을 확인해 없는 달을 만들었습니다.", "ok"); go(); });
  $("#uf-make", box).onclick = (e) => busy(e.currentTarget, async () => { const r = await api("usage/files", { method: "POST", body: { from: $("#uf-f", box).value, to: $("#uf-t", box).value, note: $("#uf-note", box).value } }); toast(`파일 ${r.ids.length}개를 DB 에 보관했습니다.`, "ok"); go(); });
  $$("[data-del]", box).forEach((b) => b.onclick = async () => { if (!(await confirmBox("이 기록 파일을 DB 에서 지울까요? 되돌릴 수 없습니다."))) return; await api(`usage/files/${b.dataset.del}`, { method: "DELETE" }).then(() => { toast("지웠습니다.", "ok"); go(); }).catch((er) => toast(er.message, "err")); });
}
