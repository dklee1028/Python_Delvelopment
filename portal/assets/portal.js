/* DATANEX 통합 첫 화면 1.2.2 (업무용 차분한 화면) */
(function () {
  "use strict";
  var CFG = window.PORTAL_CONFIG || { systems: [] };
  var systems = (CFG.systems || []).filter(function (s) { return s.show !== false; });
  var reduce = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
  var $ = function (id) { return document.getElementById(id); };
  var LS = "dx_portal_recent";

  if (CFG.title) document.title = CFG.title;
  $("yr").textContent = new Date().getFullYear();

  /* 시계·인사 (분 단위) */
  var days = ["일", "월", "화", "수", "목", "금", "토"];
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function tick() {
    var d = new Date(), h = d.getHours();
    $("time").textContent = pad(h) + ":" + pad(d.getMinutes());
    $("date").textContent = d.getFullYear() + "." + pad(d.getMonth() + 1) + "." + pad(d.getDate()) + " (" + days[d.getDay()] + ")";
    $("greet").textContent = h < 6 ? "늦은 시간까지 수고 많으십니다" : h < 12 ? "좋은 아침입니다" : h < 18 ? "좋은 오후입니다" : "오늘도 수고 많으셨습니다";
  }
  tick(); setInterval(tick, 15000);

  /* 카드 */
  var recent = null;
  try { recent = localStorage.getItem(LS); } catch (e) {}
  function esc(t) { return String(t == null ? "" : t).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }

  var ICON = {
    pms: '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5 12 12l9-4.5M12 12v9"/>',
    mrs: '<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h6"/>',
    cms: '<circle cx="9" cy="8" r="3.2"/><path d="M3.5 20c.6-3.4 2.8-5.5 5.5-5.5s4.9 2.1 5.5 5.5"/><circle cx="17" cy="9" r="2.5"/><path d="M16.5 14.6c2.2.3 3.6 2.1 4 4.9"/>'
  };
  function icon(s) {
    var p = ICON[s.key];
    return p ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">' + p + "</svg>" : esc((s.name || "?").charAt(0));
  }
  var wrap = $("cards");
  wrap.style.setProperty("--n", Math.max(1, Math.min(4, systems.length)));
  systems.forEach(function (s, i) {
    var a = document.createElement("a");
    a.className = "card";
    a.href = s.url;
    a.style.setProperty("--c1", s.color || "#1969A5");
    a.setAttribute("aria-label", s.name + " " + (s.ko || "") + " 들어가기");
    var chev = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5l7 7-7 7"/></svg>';
    a.innerHTML =
      '<span class="state wait" data-state><i></i><em>확인 중</em></span>' +
      '<div class="art"><div class="disc">' + icon(s) + "</div></div>" +
      '<div class="label">' + esc(s.name) + (recent === s.key ? " · 최근 사용" : "") + "</div>" +
      '<div class="title">' + esc(s.ko || s.full) + "</div>" +
      '<div class="bottom"><p class="desc">' + esc(s.desc) + '</p><span class="arrow" aria-hidden="true">' + chev + "</span></div>";
    a.title = s.name + " · " + (s.full || "") + "  (키 " + (i + 1) + ")";
    wrap.appendChild(a);
    a.addEventListener("click", function (e) {
      if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) { remember(s.key); return; }
      e.preventDefault();
      launch(s, a);
    });
    checkState(s, a.querySelector("[data-state]"));
  });

  /* 바로가기 주소 (복사) */
  var direct = $("direct");
  systems.forEach(function (s) {
    var b = document.createElement("button");
    b.type = "button";
    var full = new URL(s.url, location.href).href;
    b.innerHTML = "<b>" + esc(s.name) + "</b> " + esc(full.replace(/^https?:\/\//, "")) + " <em>복사</em>";
    b.title = s.name + " 바로가기 주소 복사";
    b.addEventListener("click", function () { copy(full); toast(s.name + " 주소를 복사했습니다."); });
    direct.appendChild(b);
  });

  function copy(t) {
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).catch(function () {}); return; }
    var ta = document.createElement("textarea"); ta.value = t; document.body.appendChild(ta); ta.select();
    try { document.execCommand("copy"); } catch (e) {}
    ta.remove();
  }
  var tt;
  function toast(m) {
    var el = $("toast"); el.textContent = m; el.classList.add("on");
    clearTimeout(tt); tt = setTimeout(function () { el.classList.remove("on"); }, 2200);
  }
  function remember(k) { try { localStorage.setItem(LS, k); } catch (e) {} }

  /* 시스템이 응답하는지 열 때 한 번 확인 */
  function checkState(s, el) {
    var em = el.querySelector("em");
    var url = new URL(s.url, location.href);
    var same = url.origin === location.origin;
    var done = false;
    function set(cls, txt) { if (done) return; done = true; el.className = "state " + cls; em.textContent = txt; }
    var timer = setTimeout(function () { set("bad", "응답 늦음"); }, 6000);
    fetch(url.href, { method: "GET", cache: "no-store", mode: same ? "same-origin" : "no-cors", credentials: "same-origin", redirect: "follow" })
      .then(function (r) {
        clearTimeout(timer);
        var ok = !same || (r.status > 0 && r.status < 500 && r.status !== 404);
        set(ok ? "ok" : "bad", ok ? "운영 중" : "연결 안 됨");
      })
      .catch(function () { clearTimeout(timer); set("bad", "연결 안 됨"); });
  }

  /* 키보드 1·2·3 */
  document.addEventListener("keydown", function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    var t = e.target && e.target.tagName;
    if (t === "INPUT" || t === "TEXTAREA") return;
    if (!$("guide").hidden) return;
    var n = parseInt(e.key, 10);
    if (n >= 1 && n <= systems.length) launch(systems[n - 1], wrap.children[n - 1]);
  });

  /* 넘어가기: 화면이 살짝 뒤로 물러나며 사라짐 */
  var going = false, world = $("world");
  function launch(s, card) {
    if (going) return; going = true;
    remember(s.key);
    if (card) card.classList.add("pressed");
    if (reduce) { location.href = s.url; return; }
    // 눌린 모습을 잠깐 보여 준 뒤 물러나기
    setTimeout(function () {
      world.style.transformOrigin = "50% " + (scrollY + innerHeight / 2) + "px";
      world.classList.add("zoomout");
    }, 160);
    setTimeout(function () { location.href = s.url; }, 580);
  }
  /* ---------- 설치: Windows 는 설치 파일을 바로 내려받기 ---------- */
  var ib = $("installBtn"), guide = $("guide");
  var ua = navigator.userAgent || "";
  var isWin = /Windows/i.test(ua), isMac = /Macintosh/i.test(ua) && !("ontouchend" in document);
  var standalone = (window.matchMedia && matchMedia("(display-mode: standalone)").matches) || navigator.standalone === true;
  if ("serviceWorker" in navigator && location.protocol !== "file:") {
    navigator.serviceWorker.register("sw.js").catch(function () {});
  }
  if (!standalone) ib.hidden = false;
  if (isWin) $("installTxt").textContent = "설치 파일 받기";
  else if (isMac) $("installTxt").textContent = "바로가기 받기";
  function download(href, name) {
    var a = document.createElement("a"); a.href = href; if (name) a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
  }
  function openGuide() { guide.hidden = false; $("guideClose").focus(); }
  ib.addEventListener("click", function () {
    if (isWin) {
      download("download/DATANEX_Setup.exe");
      toast("설치 파일을 받고 있습니다. 받은 파일을 실행하세요.");
      setTimeout(openGuide, 600);
    } else if (isMac) {
      download("download/DATANEX_Portal.webloc", "DATANEX_Portal.webloc");
      toast("바로가기 파일을 받았습니다. 바탕화면이나 Dock 에 두세요.");
    } else {
      openGuide();
    }
  });
  $("guideClose").addEventListener("click", function () { guide.hidden = true; });
  guide.addEventListener("click", function (e) { if (e.target === guide) guide.hidden = true; });
  document.addEventListener("keydown", function (e) { if (e.key === "Escape") guide.hidden = true; });

  window.addEventListener("pageshow", function (e) {
    if (!e.persisted) return;
    going = false; world.classList.remove("zoomout");
    Array.prototype.forEach.call(wrap.children, function (c) { c.classList.remove("pressed"); });
  });
})();
