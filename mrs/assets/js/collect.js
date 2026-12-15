/* MRS 화면 · 오프라인 수집함
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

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
      <div class="drop calm" id="col-drop" title="저장한 로그 파일 · AutoSupport(body.7z) · perf_archive.7z (.txt .log .zip .gz .7z)"><span class="drop-ic" aria-hidden="true">⤓</span> 저장한 로그 파일을 끌어 놓거나 <u>눌러서 고르기</u><input type="file" multiple hidden></div>
      <div id="col-files" class="small" style="margin-top:6px"></div>
      <div class="foot"><button class="btn primary" id="col-add" ${eq ? "" : "disabled"}>📥 수집함에 담기</button></div></div>
  </div>
  <div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">수집함 (이 PC에 보관 중)</h3><span class="right"></span><button class="btn sm" id="col-ex">💾 파일로 내보내기</button><button class="btn sm" id="col-im">📂 파일 가져오기</button><input type="file" id="col-imf" accept=".mrsbox" multiple hidden>${online && can("log.upload") ? '<button class="btn primary sm" id="col-upall">⬆ 모두 보관함에 올리기</button>' : ""}${online && can("report.create") ? `<a class="btn sm" href="#/new/${cust.id}">보고서 만들며 넣기 →</a>` : ""}</div><div id="col-ust"></div><div id="col-list" style="margin-top:10px"></div></div>
  ${online && !S.standalone && can("log.upload") ? '<div class="card" style="margin-top:16px" id="col-app"></div>' : ""}`;
  let picked = [];
  let fresh = new Set(); // 방금 넣은 파일: ✓ 표시가 잠깐 튀어오름 (2026-12-15)
  const showPicked = () => { $("#col-files").innerHTML = picked.map((f, i) => `<div class="file-row${fresh.has(f) ? " just-up" : ""}"><span class="grow">${fresh.has(f) ? '<span class="up-ck" aria-hidden="true">✓</span> ' : ""}${isPerfFile(f) ? "📈" : "📄"} ${esc(f.name)} <span class="muted">${fmtSize(f.size)}</span></span><button class="btn sm" data-px="${i}">빼기</button></div>`).join("");
    $$("[data-px]", v).forEach((b) => b.onclick = () => { picked.splice(+b.dataset.px, 1); showPicked(); }); };
  setupDrop($("#col-drop"), $("#col-drop input"), (fs) => { picked = picked.concat(fs); fresh = new Set(fs); showPicked(); toast(`파일 ${fs.length}개를 넣었습니다. [📥 수집함에 담기]를 누르면 이 PC 수집함에 보관합니다.`, "ok"); });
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
  if ($("#col-app")) collectorApp($("#col-app"));
}
// MRS 수집기(윈도우 프로그램, 2026-12-15): MobaXterm 으로 명령어를 하나씩 보내 수집 → 수집기 안 보관 → 인터넷 되면 자동으로 올림
// (고객·장비가 MRS 에 없으면 그때 자동 등록). 여기서는 받기 안내와 이 계정에 연결된 수집기 목록·끊기만.
async function collectorApp(el) {
  let d; try { d = await api("collect/tokens"); } catch (e) { el.innerHTML = `<div class="missing">${esc(e.message)}</div>`; return; }
  el.innerHTML = `<div class="row" style="flex-wrap:wrap;gap:8px"><h3 style="margin:0">🖥️ MRS 수집기 (윈도우 프로그램)</h3><span class="right"></span>
      ${d.app ? `<a class="btn primary sm" href="${esc(d.app.url)}" download>⬇ 수집기 ${d.app.setup ? "설치 파일 " : ""}받기 <span class="small">(${fmtSize(d.app.size)} · ${esc(d.app.at)})</span></a>` : '<span class="small muted">수집기 설치 파일이 아직 서버에 없습니다. 관리자가 download/MRS_Collector_Setup.exe 로 올리면 여기서 받습니다.</span>'}</div>
    <p class="small muted" style="margin:8px 0">MobaXterm 창에 명령어를 하나씩 보내고 프롬프트가 다시 나오면 다음 명령어를 보내 로그가 섞이지 않습니다. 명령어는 MRS 정기점검·특별점검 목록을 그대로 씁니다.
      로그는 수집기 안에 보관했다가 <b>인터넷이 연결되면 자동으로</b> 이 MRS에 올리고, MRS에 없는 고객·장비는 그때 <b>자동 등록</b>합니다(같은 로그가 이미 있으면 새로 저장하지 않음). 수집기에서 [MRS 연결]로 한 번 로그인하면 됩니다.</p>
    <b class="small">이 계정에 연결된 수집기</b>
    ${d.items.length ? `<table class="t" style="margin-top:6px"><thead><tr><th>PC 이름</th><th>연결한 때</th><th>마지막 사용</th><th></th></tr></thead><tbody>${d.items.map((t) => `<tr><td>💻 ${esc(t.device)}</td><td class="small">${esc(t.created_at)}</td><td class="small">${esc(t.last_used_at || "-")} <span class="muted">${esc(t.last_ip || "")}</span></td>
      <td><button class="btn sm danger" data-ctk="${t.id}" title="이 PC 수집기는 다시 로그인해야 올릴 수 있습니다">연결 끊기</button></td></tr>`).join("")}</tbody></table>` : '<div class="small muted" style="margin-top:4px">연결된 수집기가 없습니다.</div>'}`;
  $$("[data-ctk]", el).forEach((b) => b.onclick = async () => {
    if (!(await confirmBox("이 수집기 연결을 끊을까요? 그 PC 수집기는 다시 로그인해야 MRS에 올릴 수 있습니다. (수집기 안의 로그는 그대로 남습니다)", "연결 끊기"))) return;
    try { await api("collect/tokens/" + b.dataset.ctk, { method: "DELETE" }); toast("수집기 연결을 끊었습니다.", "ok"); } catch (e) { toast(e.message, "err"); }
    collectorApp(el);
  });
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
  const [css, js, logo, icon] = await Promise.all([get("assets/app.css").then((r) => r.text()), Promise.all($$('script[src^="assets/js/"]').map((s) => get(s.getAttribute("src")).then((r) => r.text()))).then((a) => a.join("\n")), uri("assets/img/logo_color.png"), uri("assets/icons/mrs-192.png")]);
  const me = { id: S.me.id, username: S.me.username, full_name: S.me.full_name, role_label: S.me.role_label, permissions: S.me.permissions };
  const data = JSON.stringify({ me, cat }).replace(/</g, "\\u003c");
  const code = js.split("assets/img/logo_color.png").join(logo).split("assets/icons/mrs-192.png").join(icon).replace(/<\/script/gi, "<\\/script");
  const name = (S.me.full_name || S.me.username || "").replace(/[\\/:*?"<>|\s]/g, "");
  const html = `<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>MRS 오프라인 수집기 · ${esc(name)}</title><link rel="icon" href="${icon}"><style>${css}</style></head>
<body><div id="app"></div><div id="toasts" aria-live="polite"></div><div id="modal-root"></div><canvas id="confetti" aria-hidden="true"></canvas>
<script>window.MRS_STANDALONE=${data};<\/script><script>${code}<\/script></body></html>`;
  saveBlob(new Blob([html], { type: "text/html;charset=utf-8" }), `MRS_collector_${safeName()}_${nowLocal().slice(0, 10).replace(/-/g, "")}.html`);
}
