/* DATANEX 통합 첫 화면 1.0.1 */
(function () {
  "use strict";
  var CFG = window.PORTAL_CONFIG || { systems: [] };
  var systems = (CFG.systems || []).filter(function (s) { return s.show !== false; });
  var reduce = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
  var $ = function (id) { return document.getElementById(id); };
  var LS = "dx_portal_recent";

  if (CFG.title) document.title = CFG.title;
  $("yr").textContent = new Date().getFullYear();

  /* ---------- 시계·인사 ---------- */
  var days = ["일", "월", "화", "수", "목", "금", "토"];
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function tick() {
    var d = new Date(), h = d.getHours();
    $("time").textContent = pad(h) + ":" + pad(d.getMinutes()) + ":" + pad(d.getSeconds());
    $("date").textContent = d.getFullYear() + "." + pad(d.getMonth() + 1) + "." + pad(d.getDate()) + " (" + days[d.getDay()] + ")";
    $("greet").textContent = h < 6 ? "늦은 밤에도 수고 많으십니다" : h < 11 ? "좋은 아침입니다" : h < 14 ? "점심 맛있게 드셨나요" : h < 18 ? "오후도 힘내세요" : "오늘 하루 수고 많으셨습니다";
  }
  tick(); setInterval(tick, 1000);

  /* ---------- 돌아가는 문구 ---------- */
  var phrases = ["Parts to Reports.", "Every Customer, Covered.", "Built by DATANEX."];
  var rot = $("rotator"), pi = 0;
  setTimeout(function () {
    rot.classList.add("ready");
    if (reduce) return;
    setInterval(function () {
      rot.classList.add("out");
      setTimeout(function () {
        pi = (pi + 1) % phrases.length;
        rot.textContent = phrases[pi];
        rot.classList.remove("out");
      }, 380);
    }, 3200);
  }, 1500);

  /* ---------- 카드 ---------- */
  var recent = null;
  try { recent = localStorage.getItem(LS); } catch (e) {}
  var arrow = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
  function esc(t) { return String(t == null ? "" : t).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }

  var wrap = $("cards");
  wrap.style.setProperty("--n", Math.max(1, Math.min(4, systems.length)));
  systems.forEach(function (s, i) {
    var a = document.createElement("a");
    a.className = "card";
    a.href = s.url;
    a.dataset.key = s.key;
    a.style.setProperty("--c1", s.color || "#2f9bff");
    a.style.setProperty("--c2", s.color2 || s.color || "#00e0ff");
    a.style.setProperty("--i", i);
    a.setAttribute("aria-label", s.name + " " + (s.ko || "") + " 들어가기");
    a.innerHTML =
      (recent === s.key ? '<div class="recent">★ 최근에 쓴 시스템</div>' : "") +
      '<div class="inner">' +
        '<div class="row1"><span class="key"><kbd>' + (i + 1) + "</kbd> 바로 들어가기</span>" +
        '<span class="state wait" data-state><i></i><em>확인 중</em></span></div>' +
        '<div class="orb"><div class="ring"></div><div class="ring r2"></div><div class="core">' + esc(s.name) + '</div><div class="sat"></div><div class="sat s2"></div></div>' +
        '<div class="name"><h2>' + esc(s.name) + '</h2><div class="full">' + esc(s.full) + '</div><div class="ko">' + esc(s.ko) + "</div></div>" +
        '<p class="desc">' + esc(s.desc) + "</p>" +
        '<div class="go"><span>' + esc(s.name) + " 들어가기 " + arrow + "</span></div>" +
      "</div>";
    a.addEventListener("animationend", function (e) { if (e.animationName === "cardIn") a.classList.add("ready"); });
    wrap.appendChild(a);
    bindTilt(a);
    a.addEventListener("click", function (e) {
      if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) { remember(s.key); return; }
      e.preventDefault();
      launch(s, a);
    });
    checkState(s, a.querySelector("[data-state]"));
  });
  if (reduce) Array.prototype.forEach.call(wrap.children, function (c) { c.classList.add("ready"); });

  /* 바로가기 주소 (복사) */
  var direct = $("direct");
  systems.forEach(function (s) {
    var b = document.createElement("button");
    b.type = "button";
    var full = new URL(s.url, location.href).href;
    b.innerHTML = "<b>" + esc(s.name) + "</b> " + esc(full.replace(/^https?:\/\//, "")) + " <em>복사</em>";
    b.title = s.name + " 바로가기 주소 복사";
    b.addEventListener("click", function () {
      copy(full);
      toast(s.name + " 주소를 복사했습니다. 이 주소로 바로 들어갈 수도 있습니다.");
    });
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
    clearTimeout(tt); tt = setTimeout(function () { el.classList.remove("on"); }, 2600);
  }
  function remember(k) { try { localStorage.setItem(LS, k); } catch (e) {} }

  /* 시스템이 응답하는지 가볍게 확인 */
  function checkState(s, el) {
    var em = el.querySelector("em");
    var url = new URL(s.url, location.href);
    var same = url.origin === location.origin;
    var done = false;
    var timer = setTimeout(function () { if (!done) { done = true; el.className = "state bad"; em.textContent = "응답 늦음"; } }, 6000);
    fetch(url.href, { method: "GET", cache: "no-store", mode: same ? "same-origin" : "no-cors", credentials: "same-origin", redirect: "follow" })
      .then(function (r) {
        if (done) return; done = true; clearTimeout(timer);
        var ok = !same || (r.status > 0 && r.status < 500 && r.status !== 404);
        el.className = "state " + (ok ? "ok" : "bad");
        em.textContent = ok ? "운영 중" : "연결 안 됨";
      })
      .catch(function () {
        if (done) return; done = true; clearTimeout(timer);
        el.className = "state bad"; em.textContent = "연결 안 됨";
      });
  }

  /* ---------- 3D 기울기 ---------- */
  function bindTilt(card) {
    if (reduce || !window.matchMedia("(hover:hover)").matches) return;
    card.addEventListener("pointermove", function (e) {
      var r = card.getBoundingClientRect();
      var x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
      card.style.setProperty("--ry", ((x - 0.5) * 16).toFixed(2) + "deg");
      card.style.setProperty("--rx", ((0.5 - y) * 14).toFixed(2) + "deg");
      card.style.setProperty("--mx", (x * 100).toFixed(1) + "%");
      card.style.setProperty("--my", (y * 100).toFixed(1) + "%");
    });
    card.addEventListener("pointerleave", function () {
      card.style.setProperty("--rx", "0deg"); card.style.setProperty("--ry", "0deg");
    });
  }

  /* ---------- 키보드 ---------- */
  document.addEventListener("keydown", function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    var n = parseInt(e.key, 10);
    if (n >= 1 && n <= systems.length) {
      var c = wrap.children[n - 1]; launch(systems[n - 1], c);
    }
    secret(e.key);
  });

  /* ---------- 순간 이동 ---------- */
  var going = false;
  function launch(s, card) {
    if (going) return; going = true;
    remember(s.key);
    if (reduce) { location.href = s.url; return; }
    card.classList.add("launch");
    wrap.classList.add("dim");
    burst(card, s.color2 || s.color);
    var w = $("warp"), lab = $("warpLabel");
    w.style.setProperty("--wc", s.color);
    lab.innerHTML = esc(s.name) + "<small>" + esc(s.ko || s.full || "") + "</small>";
    setTimeout(function () { w.classList.add("on"); warp(s.color, s.color2); }, 250);
    setTimeout(function () { location.href = s.url; }, 1350);
  }
  // 뒤로 가기로 돌아왔을 때 원래대로
  window.addEventListener("pageshow", function (e) {
    if (!e.persisted) return;
    going = false; $("warp").classList.remove("on"); wrap.classList.remove("dim");
    Array.prototype.forEach.call(wrap.children, function (c) { c.classList.remove("launch"); });
  });

  function warp(c1, c2) {
    var cv = $("warpc"), ctx = cv.getContext("2d");
    var W = cv.width = innerWidth * devicePixelRatio, H = cv.height = innerHeight * devicePixelRatio;
    var stars = [], cx = W / 2, cy = H / 2, t0 = performance.now();
    for (var i = 0; i < 520; i++) stars.push({ a: Math.random() * Math.PI * 2, d: Math.random() * 40, v: 2 + Math.random() * 10, c: Math.random() < 0.5 ? c1 : c2 || "#fff" });
    (function f(now) {
      var t = (now - t0) / 1000;
      ctx.fillStyle = "rgba(3,5,12," + (t < 0.1 ? 1 : 0.28) + ")"; ctx.fillRect(0, 0, W, H);
      var sp = 1 + t * t * 26;
      stars.forEach(function (s) {
        var d0 = s.d; s.d += s.v * sp * devicePixelRatio;
        var x0 = cx + Math.cos(s.a) * d0, y0 = cy + Math.sin(s.a) * d0, x1 = cx + Math.cos(s.a) * s.d, y1 = cy + Math.sin(s.a) * s.d;
        ctx.strokeStyle = s.c; ctx.globalAlpha = Math.min(1, s.d / 300); ctx.lineWidth = 1.2 * devicePixelRatio + s.d / 500;
        ctx.beginPath(); ctx.moveTo(x0, y0); ctx.lineTo(x1, y1); ctx.stroke();
        if (s.d > Math.max(W, H)) { s.d = Math.random() * 20; }
      });
      ctx.globalAlpha = 1;
      if (t < 1.4) requestAnimationFrame(f);
    })(t0);
  }

  /* ---------- 배경: 데이터 네트워크 ---------- */
  var net = $("net"), g = net.getContext("2d"), DPR = Math.min(2, window.devicePixelRatio || 1);
  var nodes = [], packets = [], sparks = [], mouse = { x: -9999, y: -9999 }, NW, NH;
  var palette = ["#3aa0ff", "#8f7dff", "#2ee6c0", "#ffffff"];
  function size() {
    NW = innerWidth; NH = innerHeight;
    net.width = NW * DPR; net.height = NH * DPR; g.setTransform(DPR, 0, 0, DPR, 0, 0);
    var count = Math.round(Math.min(130, (NW * NH) / 11000));
    nodes = [];
    for (var i = 0; i < count; i++) nodes.push({ x: Math.random() * NW, y: Math.random() * NH, vx: (Math.random() - 0.5) * 0.35, vy: (Math.random() - 0.5) * 0.35, r: 1 + Math.random() * 1.8, c: palette[(Math.random() * palette.length) | 0] });
  }
  size(); addEventListener("resize", size);
  addEventListener("pointermove", function (e) {
    mouse.x = e.clientX; mouse.y = e.clientY;
    if (!reduce && Math.random() < 0.35) sparks.push({ x: e.clientX, y: e.clientY, vx: (Math.random() - 0.5) * 1.4, vy: (Math.random() - 0.5) * 1.4 - 0.4, l: 1, c: palette[(Math.random() * 3) | 0] });
  });
  addEventListener("pointerleave", function () { mouse.x = mouse.y = -9999; });

  var LINK = 130;
  function frame() {
    g.clearRect(0, 0, NW, NH);
    var i, j, a, b, dx, dy, d;
    for (i = 0; i < nodes.length; i++) {
      a = nodes[i];
      dx = a.x - mouse.x; dy = a.y - mouse.y; d = Math.sqrt(dx * dx + dy * dy);
      if (d < 160 && d > 0) { a.vx += (dx / d) * 0.06; a.vy += (dy / d) * 0.06; }
      a.vx *= 0.985; a.vy *= 0.985;
      if (Math.abs(a.vx) < 0.05) a.vx += (Math.random() - 0.5) * 0.05;
      if (Math.abs(a.vy) < 0.05) a.vy += (Math.random() - 0.5) * 0.05;
      a.x += a.vx; a.y += a.vy;
      if (a.x < -20) a.x = NW + 20; if (a.x > NW + 20) a.x = -20;
      if (a.y < -20) a.y = NH + 20; if (a.y > NH + 20) a.y = -20;
    }
    for (i = 0; i < nodes.length; i++) {
      a = nodes[i];
      for (j = i + 1; j < nodes.length; j++) {
        b = nodes[j]; dx = a.x - b.x; dy = a.y - b.y; d = dx * dx + dy * dy;
        if (d < LINK * LINK) {
          d = Math.sqrt(d);
          g.strokeStyle = "rgba(110,170,255," + (0.22 * (1 - d / LINK)).toFixed(3) + ")";
          g.lineWidth = 1; g.beginPath(); g.moveTo(a.x, a.y); g.lineTo(b.x, b.y); g.stroke();
          if (!reduce && packets.length < 40 && Math.random() < 0.0009) packets.push({ a: a, b: b, t: 0, c: a.c });
        }
      }
    }
    for (i = 0; i < nodes.length; i++) {
      a = nodes[i]; g.fillStyle = a.c; g.globalAlpha = 0.8;
      g.beginPath(); g.arc(a.x, a.y, a.r, 0, 6.283); g.fill();
    }
    g.globalAlpha = 1;
    // 링크를 따라 흐르는 데이터 조각
    for (i = packets.length - 1; i >= 0; i--) {
      var p = packets[i]; p.t += 0.018;
      if (p.t >= 1) { packets.splice(i, 1); continue; }
      var x = p.a.x + (p.b.x - p.a.x) * p.t, y = p.a.y + (p.b.y - p.a.y) * p.t;
      g.shadowBlur = 12; g.shadowColor = p.c; g.fillStyle = p.c;
      g.beginPath(); g.arc(x, y, 2.4, 0, 6.283); g.fill(); g.shadowBlur = 0;
    }
    // 마우스 불꽃
    for (i = sparks.length - 1; i >= 0; i--) {
      var s = sparks[i]; s.x += s.vx; s.y += s.vy; s.vy += 0.02; s.l -= 0.022;
      if (s.l <= 0) { sparks.splice(i, 1); continue; }
      g.globalAlpha = s.l; g.fillStyle = s.c; g.beginPath(); g.arc(s.x, s.y, 2.2 * s.l + 0.4, 0, 6.283); g.fill();
    }
    g.globalAlpha = 1;
    if (!reduce || !frame.once) { frame.once = true; requestAnimationFrame(frame); }
  }
  if (reduce) { frame.once = true; frame(); } else requestAnimationFrame(frame);

  function burst(el, color) {
    var r = el.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2;
    for (var k = 0; k < 90; k++) {
      var an = Math.random() * 6.283, sp = 2 + Math.random() * 7;
      sparks.push({ x: cx, y: cy, vx: Math.cos(an) * sp, vy: Math.sin(an) * sp, l: 1.4, c: Math.random() < 0.5 ? color : "#ffffff" });
    }
  }

  /* ---------- 숨은 재미: 로고 누르기 / "datanex" 입력 ---------- */
  var buf = "";
  function secret(k) {
    if (!k || k.length !== 1) return;
    buf = (buf + k.toLowerCase()).slice(-7);
    if (buf === "datanex") fireworks();
  }
  document.querySelector(".brand").addEventListener("click", function (e) { e.preventDefault(); fireworks(); });
  function fireworks() {
    if (reduce) return;
    toast("DATANEX 화이팅! 🎉");
    for (var n = 0; n < 6; n++) (function (n) {
      setTimeout(function () {
        var x = NW * (0.15 + Math.random() * 0.7), y = NH * (0.15 + Math.random() * 0.45);
        var col = palette[(Math.random() * 3) | 0];
        for (var k = 0; k < 70; k++) {
          var an = Math.random() * 6.283, sp = 1 + Math.random() * 5;
          sparks.push({ x: x, y: y, vx: Math.cos(an) * sp, vy: Math.sin(an) * sp, l: 1.5, c: Math.random() < 0.6 ? col : "#fff" });
        }
      }, n * 260);
    })(n);
  }
})();
