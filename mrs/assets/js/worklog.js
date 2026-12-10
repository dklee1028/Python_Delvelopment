/* MRS 화면 · 작업 일지: 기록 추가, 사진·관련 파일, 임시 저장함, 기록 조회, 통계 · 기간 보고
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 작업 일지 (v31) ─────────────────────────
// 사이트별 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록. 내부용 (고객 보고서에는 들어가지 않음)
const WL_KIND = { fault: "장애지원", work: "작업지원", remote: "원격지원", part: "부품교체", mail: "메일대응", regular: "정기점검", special: "특별점검", etc: "기타" };
const wlInspect = (k) => k === "regular" || k === "special"; // 점검 분류 (v37): [점검 시작]에서 점검 건과 함께 지원 건이 생기고, 보고서를 최종 확정하면 자동 완료
const wlTracked = (k) => !!k && k !== "etc" && k in WL_KIND; // 지원 건으로 처리하는 분류 (기타만 저장하면 끝나는 한 줄 기록)
// 장비 이름들 (v38: 여러 대). 세 대까지는 모두 적고, 넘으면 "A, B 외 3대"
const wlEqNames = (o, max = 3) => { const n = (o.equipments || []).map((e) => e.name); if (!n.length) return o.equipment_name || ""; return n.length <= max ? n.join(", ") : `${n.slice(0, 2).join(", ")} 외 ${n.length - 2}대`; };
const wlChip = (k) => `<span class="chip wlk wlk-${esc(k)}">${esc(WL_KIND[k] || k)}</span>`;
const wlLocal = (d = new Date()) => { const x = new Date(d.getTime() - d.getTimezoneOffset() * 60000); return x.toISOString().slice(0, 16); }; // 이 기기의 지금 시각 YYYY-MM-DDTHH:mm
const wlQs = (o) => Object.entries(o).filter(([, v]) => v !== "" && v != null).map(([k, v]) => k + "=" + encodeURIComponent(v)).join("&");
// 사이트 이름들: 고른 장비의 사이트 전부 (두 곳까지 적고, 넘으면 "A 외 2곳")
const wlSiteNames = (r) => { const n = (r.sites || []).map((s) => s.name); if (!n.length) return r.site_name || ""; return n.length <= 2 ? n.join(", ") : `${n[0]} 외 ${n.length - 1}곳`; };
const wlPlace = (r) => esc(r.customer_name) + (wlSiteNames(r) ? " · " + esc(wlSiteNames(r)) : "") + (r.customer_ended ? ' <span class="chip gray">계약 종료</span>' : "");
// 장비 화면 등 다른 화면의 버튼: [이 장비에 기록] [이 장비 기록 모두 보기]
addEventListener("click", (e) => {
  const n = e.target.closest("[data-wlnew]"), a = e.target.closest("[data-wlall]");
  if (n) { e.preventDefault(); const [c, s, q] = n.dataset.wlnew.split(":"); S.wlPre = { customer_id: +c || "", site_id: +s || "", equipment_id: +q || "" }; location.hash = "#/wlnew"; }
  else if (a) { e.preventDefault(); const [c, q] = a.dataset.wlall.split(":"); S.wlF = { customer_id: +c || "", equipment_id: +q || "", equipment_name: a.dataset.name || "" }; location.hash = "#/worklog"; }
});

// ───────────────────────── 작업 일지 더하기 (v33): 사진 · 오프라인 임시 저장 ─────────────────────────
const WLF = new Map(); // 화면에 그린 기록의 사진 목록 (기록 id → [사진…])
const wlPhotoUrl = (f) => apiUrl("worklog/files/" + f.id);
const wlIsPhoto = (f) => !f.kind || f.kind === "photo";
const wlSize = (n) => n >= 1048576 ? (n / 1048576).toFixed(1) + "MB" : Math.max(1, Math.round(n / 1024)) + "KB";
// 붙은 것 하나: 사진은 작은 그림, 관련 파일(로그·문서)은 이름표. 누르면 크게 보거나 내용을 봄
// v39: 장비를 정해 붙인 것은 그 장비의 로그·데이터 보관함에 들어가 있음 → 장비 이름표를 붙임. 보관함에서 지운 것은 '원본 없음'
const wlFeqTag = (f) => f.gone ? '<em class="wl-feq gone">원본 없음</em>' : f.in_store && f.equipment_name ? `<em class="wl-feq" title="${esc(f.equipment_name)} 의 로그·데이터 보관함에 있습니다">${esc(f.equipment_name)}</em>` : "";
const wlThumb = (rid, f, i) => f.gone ? `<button type="button" class="wl-fl gone" data-ph="${rid}:${i}" title="${esc(f.name)} · 로그·데이터 보관함에서 지웠거나 원본을 정리한 파일입니다">${I.doc}<span>${esc(f.name)}</span>${wlFeqTag(f)}</button>`
  : wlIsPhoto(f) ? `<button type="button" class="wl-ph${f.in_store ? " st" : ""}" data-ph="${rid}:${i}" aria-label="사진 ${esc(f.name)} 크게 보기${f.in_store && f.equipment_name ? " · " + esc(f.equipment_name) + " 보관함" : ""}"><img src="${wlPhotoUrl(f)}" alt="" loading="lazy">${wlFeqTag(f)}</button>`
  : `<button type="button" class="wl-fl" data-ph="${rid}:${i}" title="${esc(f.name)} · ${wlSize(f.size)}">${I.doc}<span>${esc(f.name)}</span>${wlFeqTag(f)}</button>`;
// 붙일 파일마다 넣을 장비 고르기. names = 파일 이름들, eqs = 고를 수 있는 장비 [{id, name}], cur = 파일마다 고른 장비 번호(없으면 ""), attr = select 에 붙일 data 이름
const wlFeqBox = (names, eqs, cur, attr) => !names.length || !eqs.length || !can("log.upload") ? "" : `<div class="wl-fes"><div class="small muted">넣을 장비를 고르면 그 장비의 로그·데이터 보관함에도 들어갑니다. 고르지 않으면 이 기록에만 붙습니다.</div>
  ${names.map((n, i) => `<label class="wl-fe"><span class="wl-fe-n" title="${esc(n)}">${esc(n)}</span><select ${attr}="${i}" aria-label="${esc(n)} 을(를) 넣을 장비"><option value="">장비 지정 안 함 (기록에만)</option>${eqs.map((e) => `<option value="${e.id}" ${+cur[i] === e.id ? "selected" : ""}>${esc(e.name)} 보관함에 넣기</option>`).join("")}</select></label>`).join("")}</div>`;
// 올린 뒤 서버가 알려 준 것: 같은 파일이 이미 있음·수집 일자를 못 찾음(알림), 로그 시리얼이 고른 장비와 다름(옮길지 물음)
async function wlUpDone(r) {
  ((r && r.file_notes) || []).filter((n) => !/시리얼/.test(n)).forEach((n) => toast(n, "err"));
  for (const c of (r && r.serial_checks) || []) await serialCheck({ id: c.log_id }, c);
  return r;
}
function wlThumbs(r) {
  const fs = r.files || []; WLF.set(r.id, fs);
  return fs.length ? `<span class="wl-phs">${fs.map((f, i) => wlThumb(r.id, f, i)).join("")}</span>` : "";
}
// 큰 사진은 올리기 전에 긴 변 1920 으로 줄임 (휴대폰 사진 한 장이 수 MB → 수백 KB). 줄일 수 없으면 원본 그대로
async function wlShrink(file) {
  if (!/^image\//.test(file.type || "")) return file; // 로그·문서 같은 관련 파일은 그대로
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
// 서버(PHP 설정)가 받는 파일 하나의 크기. 프로그램 한도는 없고, 이 값보다 큰 파일은 서버가 받지 못하므로 올리기 전에 알려 줌 (0 = 모름·한도 없음)
const wlTooBig = (files) => { const mx = +S.wlMax || 0, big = mx ? files.filter((f) => f.size > mx) : []; if (big.length) toast(`${big.map((f) => f.name).join(", ")} 은(는) 이 서버가 받는 크기(파일 하나 ${wlSize(mx)})를 넘어 올릴 수 없습니다. 서버의 올리기 한도를 늘려야 합니다.`, "err"); return big.length > 0; };
async function wlUpload(id, files, eqs) {
  const fd = new FormData(); files.forEach((f, i) => { fd.append("files[]", f, f.name || `file${i + 1}`); fd.append("equipment_ids[]", (eqs && +eqs[i]) || 0); }); // 파일마다 넣을 장비 (0 = 기록에만)
  return wlUpDone(await api(`worklog/${id}/files`, { method: "POST", form: fd }));
}
// 기록 하나에서 파일의 장비로 고를 수 있는 것: 기록에 고른 장비, 없으면 그 고객의 장비 모두
async function wlFileEqs(rec) {
  if (!can("log.upload")) return [];
  if ((rec.equipments || []).length) return rec.equipments;
  try { return ((await api("worklog/options/" + rec.customer_id)).equipment || []).map((e) => ({ id: e.id, name: e.name })); } catch (_) { return []; }
}
function wlPhotoView(rid, idx) {
  const fs = WLF.get(rid) || []; if (!fs.length) return;
  let i = Math.min(idx, fs.length - 1);
  const m = modal("", "wide wl-pv"), box = $(".modal", m);
  const draw = () => {
    const f = fs[i];
    const ph = wlIsPhoto(f), url = wlPhotoUrl(f);
    box.innerHTML = `<div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">${ph ? "사진" : "파일"} ${i + 1} / ${fs.length}</h3><span class="small muted">${esc(f.name)} · ${wlSize(f.size)} · ${esc(f.by)} · ${dt(f.at)}</span></div>
      ${f.gone ? "" : ph ? `<div class="wl-pv-img"><img src="${url}" alt="기록에 붙인 사진 ${i + 1}"></div>`
        : f.kind === "text" ? '<pre class="wl-pv-txt" tabindex="0">불러오는 중입니다.</pre>'
        : f.kind === "pdf" ? `<iframe class="wl-pv-doc" title="${esc(f.name)}" src="${url}"></iframe>`
        : `<div class="hint-box" style="margin:10px 0">${I.info}<span>이 파일은 화면에서 바로 볼 수 없습니다. [내려받기]로 받아서 여세요.</span></div>`}
      <div class="wl-pv-st small" id="wl-pv-st">${f.gone ? `${I.warn} 원본이 없습니다. 로그·데이터 보관함에서 지웠거나 원본을 정리한 파일입니다.` : f.in_store ? `${I.info} <b>${esc(f.equipment_name)}</b> 의 로그·데이터 보관함에 들어 있습니다${f.log_parsed ? " (로그로 분석됨)" : ""}.` : "이 기록에만 붙어 있습니다 (장비 보관함에는 없음)."}
        ${!f.gone && can("worklog.write") && can("log.upload") ? `<button class="btn sm" data-pveq>${f.in_store ? "장비 바꾸기" : "장비 보관함에 넣기"}</button>` : ""}</div>
      <div class="actions">${fs.length > 1 ? '<button class="btn" data-pv="-1">이전</button><button class="btn" data-pv="1">다음</button>' : ""}${f.gone ? "" : `<a class="btn" href="${url}&dl=1" download="${esc(f.name || "file")}">${I.down} 내려받기</a>`}${can("worklog.write") ? `<button class="btn danger" data-pvdel>이 ${ph ? "사진" : "파일"} ${f.in_store ? "기록에서 떼기" : "지우기"}</button>` : ""}<button class="btn primary" data-pvx>닫기</button></div>`;
    if (f.kind === "text" && !f.gone) { // 로그 같은 글 파일은 앞 300KB 를 그대로 보여 줌 (전체는 내려받기)
      const pre = $(".wl-pv-txt", box), at = i;
      fetch(url, { credentials: "same-origin" }).then((r) => { if (!r.ok) throw new Error("파일을 불러오지 못했습니다."); return r.blob(); }).then((b) => b.slice(0, 307200).text().then((t) => [t, b.size]))
        .then(([t, n]) => { if (at === i && pre.isConnected) pre.textContent = t + (n > 307200 ? `\n\n… 앞 300KB 만 보여 줍니다. 전체 ${wlSize(n)} 는 [내려받기]로 받으세요.` : ""); })
        .catch((e) => { if (pre.isConnected) pre.textContent = e.message; });
    }
  };
  box.onclick = async (e) => {
    const nv = e.target.closest("[data-pv]");
    if (nv) { i = (i + +nv.dataset.pv + fs.length) % fs.length; draw(); return; }
    if (e.target.closest("[data-pvx]")) { m.remove(); return; }
    if (e.target.closest("[data-pvdel]")) {
      const st = fs[i].in_store;
      if (!await confirmBox(st ? `'${fs[i].name}' 을(를) 이 기록에서 뗄까요? ${fs[i].equipment_name} 의 로그·데이터 보관함에는 그대로 남습니다. 보관함에서도 지우려면 고객 화면의 로그·데이터 보관함에서 지우세요. 뗀 사실은 감사 기록에 남습니다.` : `'${fs[i].name}' 을(를) 지울까요? 지운 사실은 감사 기록에 남습니다.`, st ? "기록에서 떼기" : "지우기")) return;
      try { await api("worklog/files/" + fs[i].id, { method: "DELETE" }); fs.splice(i, 1); toast(st ? "기록에서 뗐습니다. 보관함에는 남아 있습니다." : "지웠습니다.", "ok"); m.remove(); route(); } catch (err) { toast(err.message, "err"); }
    }
    if (e.target.closest("[data-pveq]")) { // 이 붙임의 장비 정하기·바꾸기
      const f = fs[i];
      try {
        const rec = await api("worklog/" + rid), eqs = await wlFileEqs(rec);
        if (!eqs.length) { toast("이 고객에 고를 수 있는 장비가 없습니다.", "err"); return; }
        const d = modal(`<h3>${f.in_store ? "장비 바꾸기" : "장비 보관함에 넣기"}</h3><p class="small muted">${esc(f.name)}${f.in_store ? " · 보관함의 이 파일이 고른 장비의 것으로 바뀝니다." : " · 고른 장비의 로그·데이터 보관함에 들어가고, 이 기록에도 그대로 붙어 있습니다."}</p>
          <label class="f" for="wl-pveq-s">장비</label><select id="wl-pveq-s">${eqs.map((q) => `<option value="${q.id}" ${q.id === f.equipment_id ? "selected" : ""}>${esc(q.name)}</option>`).join("")}</select>
          <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="wl-pveq-ok">${f.in_store ? "바꾸기" : "넣기"}</button></div>`);
        $("#wl-pveq-ok", d).onclick = (ev) => busy(ev.target, async () => {
          const r = await api(`worklog/files/${f.id}/equipment`, { method: "PUT", body: { equipment_id: +$("#wl-pveq-s", d).value } });
          d.remove(); m.remove(); toast(f.in_store ? "장비를 바꿨습니다." : "장비 보관함에 넣었습니다.", "ok"); await wlUpDone(r); route();
        });
      } catch (err) { toast(err.message, "err"); }
    }
  };
  draw();
}
// 이미 적은 기록에 사진·관련 파일 더 붙이기: [파일] 버튼 → 고르기 → 사진은 줄여서 올림
function wlPhotoAdd(rid) {
  const inp = document.createElement("input"); inp.type = "file"; inp.multiple = true;
  inp.onchange = async () => {
    const fl = [...inp.files]; if (!fl.length) return;
    const sh = await Promise.all(fl.map(wlShrink)); if (wlTooBig(sh)) return;
    const send = async (eqs) => { toast(`${fl.length}개를 올리는 중입니다.`); try { const r = await wlUpload(rid, sh, eqs); toast(r.stored_n ? `붙였습니다. ${r.stored_n}개는 장비 보관함에도 넣었습니다.` : "붙였습니다.", "ok"); route(); } catch (e) { toast(e.message, "err"); } };
    let eqs = []; try { eqs = await wlFileEqs(await api("worklog/" + rid)); } catch (_) {}
    if (!eqs.length) return send(null);
    // 기록의 장비가 한 대면 그 장비가 미리 골라져 있음. 여러 대면 파일마다 고름
    const cur = sh.map(() => eqs.length === 1 ? eqs[0].id : "");
    const d = modal(`<h3>사진 · 파일 붙이기</h3>${wlFeqBox(sh.map((f) => f.name), eqs, cur, "data-pfe")}<div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="wl-pfe-ok">${I.plus} 붙이기</button></div>`);
    $("#wl-pfe-ok", d).onclick = () => { const pick = $$("[data-pfe]", d).map((x) => +x.value || 0); d.remove(); send(pick); };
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
  set(F) { try { localStorage.setItem("mrs-wl-draft", JSON.stringify({ uid: S.me.id, t: Date.now(), F: { customer_id: F.customer_id, site_id: F.site_id, equipment_id: F.equipment_id, equipment_ids: F.equipment_ids || [], kind: F.kind, body: F.body } })); } catch (_) {} },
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
          if (it.photos && it.photos.length && !(r.duplicate && r.files.length)) await wlUpload(r.id, it.photos, it.photo_eqs || null);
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
  if (!OFFL) { try { O = await api("worklog/options"); S.wlMax = O.upload_max || 0; } catch (e) { if (!(e instanceof TypeError)) throw e; OFFL = true; } }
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
    kind: cur ? cur.kind : pre.incident_id ? pre.incident_kind || "fault" : "", body: cur ? cur.body : "", work_at: cur ? cur.work_at.replace(" ", "T") : wlLocal(),
    incident_id: cur ? cur.incident_id || "" : pre.incident_id || "", case_id: cur ? cur.case_id || "" : "" };
  F.equipment_ids = cur ? (cur.equipment_ids || []).slice() : (pre.equipment_ids || (pre.equipment_id ? [+pre.equipment_id] : [])).slice(); // v38: 장비 여러 대. equipment_id 에는 첫 장비(대표)를 맞춰 둠
  F.sitePick = !cur && !!pre.site_id && !F.equipment_ids.length; // 사이트 화면에서 사이트만 들고 넘어왔으면 그 사이트의 장비로 좁혀 보임
  const eqSync = () => { F.equipment_ids = [...new Set((F.equipment_ids || []).map(Number).filter(Boolean))]; F.equipment_id = F.equipment_ids[0] || ""; };
  const fixed = !cur && pre.incident_id ? pre : null; // 지원 건 화면의 [덧붙이기]에서 온 경우: 그 건에 붙임
  const useDraft = !cur && !fixed && !pre.customer_id; let restored = false; // 쓰던 글 되살리기 (다른 화면에서 고객·장비를 정해 온 경우는 빼고)
  if (useDraft) { const d = wlDraft.get(); if (d && O.customers.some((c) => c.id === +d.F.customer_id || !d.F.customer_id)) { Object.assign(F, d.F); if (!Array.isArray(F.equipment_ids)) F.equipment_ids = F.equipment_id ? [+F.equipment_id] : []; restored = true; } }
  eqSync();
  let PH = []; // 이번에 붙일 사진·파일 [{ file, url, eq }] (eq = 넣을 장비, "" = 기록에만)
  // 파일의 장비로 고를 수 있는 것: 이 기록에 고른 장비, 없으면 이 고객의 장비 모두
  const fileEqs = () => { const pick = (F.equipment_ids || []).map((id) => P.equipment.find((x) => x.id === id)).filter(Boolean); return pick.length ? pick : P.equipment; };
  // 기록의 장비가 바뀌면 파일의 장비도 맞춤: 고를 수 없게 된 장비는 비우고, 아직 안 정한 파일은 기록의 장비가 한 대일 때 그 장비로
  // 장비별 붙임 칸을 보일 장비: 점검이 아닌 분류에서 두 대 이상 골랐고 보관함에 넣을 권한이 있을 때
  const insp0x = () => wlInspect(F.kind);
  const eqAtt = () => !insp0x() && F.equipment_ids.length >= 2 && can("log.upload") ? F.equipment_ids.map((id) => P.equipment.find((x) => x.id === id)).filter(Boolean) : [];
  const phFit = () => { const fe = fileEqs(), one = F.equipment_ids.length === 1 && can("log.upload") ? F.equipment_ids[0] : ""; PH.forEach((x) => { if (x.eq && !fe.some((e) => e.id === +x.eq)) x.eq = ""; if (x.eq === undefined || (x.eq === "" && !x.touched)) x.eq = one; }); };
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
  const insp0 = () => !!$("#wl-insp", v);
  const keep = () => { const b = $("#wl-body", v), t = $("#wl-at", v); if (b) F.body = b.value; if (t) F.work_at = t.value; if (useDraft) wlDraft.set(F); };
  const draw = () => {
    phFit();
    const sf = F.sitePick ? +F.site_id || 0 : 0; // 사이트를 직접 골랐을 때만 그 사이트의 장비로 좁힘. 장비를 골라 따라온 사이트로는 좁히지 않아 다른 사이트의 장비도 이어서 고를 수 있음
    const eqs = P.equipment.filter((e) => !sf || !e.site_id || e.site_id === sf);
    eqSync(); const EQS = new Set(F.equipment_ids), hidEq = P.equipment.filter((e) => EQS.has(e.id) && !eqs.includes(e));
    const cust = O.customers.find((c) => c.id === +F.customer_id) || {}, cname = cust.name || "";
    const nMain = O.customers.filter((c) => c.main).length; if (!CP.tab) CP.tab = nMain ? "main" : "all";
    const allIncs = P.incidents || [], incs = allIncs.filter((i) => !wlInspect(i.kind)), inspIncs = allIncs.filter((i) => wlInspect(i.kind)); // 점검 분류 건은 따로 보임
    const inInsp = !!(fixed && wlInspect(fixed.incident_kind)) || !!(cur && cur.incident_id && wlInspect(cur.incident_kind)); // 점검 분류 건에 덧붙이는 중
    const insp = wlInspect(F.kind) && !inInsp; // 기록 추가에서 정기점검·특별점검을 고른 경우: [점검 시작]으로 안내
    const keepOne = !!cur && !cur.incident_id && cur.kind === F.kind && F.kind !== "fault"; // v33 까지 한 줄로 끝난 기록을 고칠 때: 기본은 건을 만들지 않음
    if (!keepOne && F.incident_id === "new") F.incident_id = "";
    const curFiles = cur ? cur.files || [] : []; if (cur) WLF.set(cur.id, curFiles);
    v.innerHTML = `<div class="card wl-form">
      ${OFFL ? `<div class="hint-box">인터넷이 안 됩니다. 적은 기록은 이 기기에 임시 저장하고, 연결되면 올립니다. 고객·장비 목록은 ${esc((CAT.at || "").slice(0, 16))}에 받아 둔 것입니다.</div>` : ""}
      ${restored ? `<div class="hint-box">쓰던 글을 불러왔습니다. <button type="button" class="btn sm" id="wl-drx">지우고 새로 쓰기</button></div>` : ""}
      ${fixed ? `<div class="hint-box">지원 건 <b>${esc(fixed.incident_title || "#" + fixed.incident_id)}</b>에 덧붙입니다.</div>` : ""}
      <div class="wl-col"><div class="wl-f"><label class="f" for="wl-cq">고객 · 사이트 <span class="req">*</span></label>
        ${F.customer_id && !CP.open ? `<div class="wl-csel"><b>${esc(cname)}</b>${(P.sites.find((x) => x.id === +F.site_id) || {}).name ? ` <span class="muted">· ${esc(P.sites.find((x) => x.id === +F.site_id).name)}</span>` : ""}${cust.ended ? ' <span class="chip gray">계약 종료</span>' : ""}<button type="button" class="btn sm" id="wl-cchg">고객 바꾸기</button></div>`
        : `<input type="search" id="wl-cq" placeholder="고객이나 사이트 이름으로 찾기" autocomplete="off" value="${esc(CP.q)}">
          <div id="wl-cres"></div>
          ${O.recent.length ? `<div class="small muted" style="margin:8px 0 4px">최근 적은 곳</div><div class="wl-picks">${O.recent.map((r, i) => `<button type="button" class="wl-pick" data-rec="${i}">${esc(r.customer_name)}${r.site_name ? " · " + esc(r.site_name) : ""}</button>`).join("")}</div>` : ""}
          <div class="small muted" style="margin:8px 0 4px">또는 눌러서 고르기</div>
          <div class="tabs wl-ctabs" style="margin:0 0 6px;border:0">${[["main", `정 담당 ${nMain}`], ["sub", `부 담당 ${O.customers.length - nMain}`], ["all", `전체 ${O.customers.length}`]].map(([k, l]) => `<button type="button" data-ct="${k}" class="${CP.tab === k ? "on" : ""}">${l}</button>`).join("")}</div>
          <div class="wl-clist" id="wl-clist"></div>
          ${F.customer_id ? '<button type="button" class="btn sm" id="wl-ckeep" style="margin-top:6px">그대로 두기</button>' : ""}`}</div>
      ${F.customer_id && P.sites.length > 1 ? `<div class="wl-f"><span class="f">사이트</span><div class="wl-picks"><button type="button" class="wl-pick ${!F.site_id ? "on" : ""}" data-site="">정하지 않음</button>${P.sites.map((s) => `<button type="button" class="wl-pick ${s.id === +F.site_id ? "on" : ""}" data-site="${s.id}">${esc(s.name)}</button>`).join("")}</div></div>` : ""}
      ${F.customer_id ? `<div class="wl-f" id="wl-eqf"><span class="f">장비 <span class="small muted" style="font-weight:400">여러 대를 고를 수 있습니다 · 고르지 않아도 됩니다${eqs.length >= 4 ? ` · ${eqs.length}대` : ""}</span>${F.equipment_ids.length > 1 ? ` <span class="chip gray" id="wl-eqn">${F.equipment_ids.length}대 고름</span>` : ""}</span>
        ${eqs.length >= 2 ? `<div class="row wl-eqbar" style="gap:6px;flex-wrap:wrap;margin-bottom:6px"><button type="button" class="btn sm" id="wl-eqall" title="보이는 장비를 모두 고릅니다">전체 선택 <span class="muted">${eqs.length}대</span></button>${!sf && P.sites.length > 1 ? P.sites.filter((s) => eqs.some((e) => e.site_id === s.id)).map((s) => `<button type="button" class="btn sm" data-eqsite="${s.id}" title="${esc(s.name)} 사이트의 장비를 모두 고릅니다">${esc(s.name)} 모두 <span class="muted">${eqs.filter((e) => e.site_id === s.id).length}대</span></button>`).join("") : ""}${F.equipment_ids.length ? '<button type="button" class="btn sm ghost" id="wl-eqnone">선택 해제</button>' : ""}</div>` : ""}
        ${eqs.length >= 4 ? `<div class="wl-eqlist" role="listbox" aria-label="장비" aria-multiselectable="true"><button type="button" role="option" aria-selected="${!F.equipment_ids.length}" class="${!F.equipment_ids.length ? "on" : ""}" data-eq="">장비 없음</button>${eqs.map((e) => `<button type="button" role="option" aria-selected="${EQS.has(e.id)}" class="${EQS.has(e.id) ? "on" : ""}" data-eq="${e.id}"><b>${esc(e.name)}</b>${e.model ? ` <span class="small">${esc(e.model)}</span>` : ""}${e.maint_off ? ' <span class="small">(유지보수 중단)</span>' : ""}</button>`).join("")}</div>`
        : `<div class="wl-picks"><button type="button" class="wl-pick ${!F.equipment_ids.length ? "on" : ""}" data-eq="">장비 없음</button>${eqs.map((e) => `<button type="button" class="wl-pick ${EQS.has(e.id) ? "on" : ""}" aria-pressed="${EQS.has(e.id)}" data-eq="${e.id}">${esc(e.name)}${e.maint_off ? ' <span class="small">(유지보수 중단)</span>' : ""}</button>`).join("")}</div>`}
        ${hidEq.length ? `<div class="small muted" style="margin-top:4px">다른 사이트의 장비 ${hidEq.length}대(${esc(hidEq.map((e) => e.name).join(", "))})도 골라져 있습니다. 사이트를 [정하지 않음]으로 두면 모든 장비가 보입니다.</div>` : ""}
        ${!P.equipment.length ? `<div class="small muted" style="margin-top:4px">${esc(cname)}에 등록된 장비가 없습니다. 장비 없이 적을 수 있습니다.</div>` : ""}</div>` : ""}
      <div class="wl-f"><span class="f">분류 <span class="req">*</span></span><div class="wl-kinds">${Object.entries(WL_KIND).filter(([k]) => !wlInspect(k)).map(([k, l]) => `<button type="button" class="wl-pick wlp-${k} ${F.kind === k ? "on" : ""}" data-kind="${k}">${l}</button>`).join("")}</div>
        ${!OFFL && (inInsp || (!fixed && !(cur && cur.incident_id))) ? `<div class="wl-kinds2">${Object.entries(WL_KIND).filter(([k]) => wlInspect(k)).map(([k, l]) => `<button type="button" class="wl-pick wlp-${k} ${F.kind === k ? "on" : ""}" data-kindi="${k}">${l}</button>`).join("")}${inInsp ? "" : '<span class="small muted">점검 건(보고서)과 함께 시작합니다</span>'}</div>` : ""}</div>
      ${insp ? `<div class="wl-f wl-insp" id="wl-insp"><span class="f">${WL_KIND[F.kind]}</span>
        <div class="hint-box" style="margin:0 0 8px">${I.info}<span><b>${WL_KIND[F.kind]}은 [점검 시작]에서 시작합니다.</b> 점검 건(보고서)과 ${WL_KIND[F.kind]} 지원 건이 함께 만들어지고, 보고서를 최종 확정하면 지원 건도 자동으로 완료됩니다. 여기서 고른 고객과 장비는 그대로 가져갑니다.</span></div>
        ${can("report.create") ? `<button type="button" class="btn primary" id="wl-goinsp" ${F.customer_id ? "" : "disabled"}>${WL_KIND[F.kind]} 시작하러 가기 →</button>${F.customer_id ? "" : ' <span class="small muted">고객을 먼저 골라 주세요.</span>'}` : '<div class="small muted">점검을 시작하려면 보고서 작성 권한이 필요합니다.</div>'}
        ${inspIncs.length ? `<div class="small muted" style="margin:10px 0 4px">이미 시작한 점검에 한 일을 덧붙이려면 고르세요</div><div class="wl-picks">${inspIncs.map((i) => `<button type="button" class="wl-pick ${i.id === +F.incident_id ? "on" : ""}" data-inc="${i.id}">${esc(i.kind_label || "")} · ${esc(i.title)} <span class="small">(${esc(i.span)}째)</span></button>`).join("")}</div>` : ""}</div>` : ""}
      ${!insp && !fixed && wlTracked(F.kind) && F.customer_id && !(cur && cur.incident_id) ? `<div class="wl-f"><span class="f">지원 건</span><div class="wl-picks">${keepOne ? `<button type="button" class="wl-pick ${!F.incident_id ? "on" : ""}" data-inc="">건 없이 그대로 두기</button>` : ""}<button type="button" class="wl-pick ${keepOne ? (F.incident_id === "new" ? "on" : "") : !F.incident_id ? "on" : ""}" data-inc="${keepOne ? "new" : ""}">새 지원 건으로 시작</button>${incs.map((i) => `<button type="button" class="wl-pick ${i.id === +F.incident_id ? "on" : ""}" data-inc="${i.id}">${esc(i.kind_label || "")} · ${esc(i.title)}${i.equipment_name ? " · " + esc(i.equipment_name) : ""} <span class="small">(${esc(i.span)}째)</span></button>`).join("")}</div>
        <div class="small muted">${F.incident_id && F.incident_id !== "new" ? "고른 지원 건에 덧붙입니다." : keepOne && !F.incident_id ? "예전에 한 줄로 끝낸 기록입니다. 그대로 두면 지원 건이 생기지 않습니다." : OFFL ? "인터넷이 안 되는 동안에는 진행 중인 지원 건에 덧붙일 수 없습니다. 올리면 새 지원 건으로 시작합니다." : `저장하면 ${WL_KIND[F.kind]} 건이 진행 중으로 남아 대시보드에 보입니다. 조치와 벤더 케이스를 이어서 붙이고 끝나면 완료 처리합니다.`}</div></div>` : ""}
      ${!fixed && F.kind === "etc" && !(cur && cur.incident_id) ? '<div class="small muted wl-etc">기타는 저장하면 끝나는 한 줄 기록입니다. 지원 건이 생기지 않습니다.</div>' : ""}
      </div><div class="wl-col"><div class="wl-f"><label class="f" for="wl-body">내용 <span class="req">*</span></label>
        <textarea id="wl-body" rows="7" placeholder="작업내용을 자세히 기록해 주세요">${esc(F.body)}</textarea>
        ${SR ? `<button type="button" class="btn sm" id="wl-mic" style="margin-top:6px">${I.info} 말로 입력</button> <span class="small muted" id="wl-mic-s"></span>` : ""}</div>
      <div class="wl-f"><span class="f">사진 · 관련 파일 <span class="small muted" style="font-weight:400">붙이지 않아도 됩니다 · 로그, 문서(PDF·엑셀·워드·한글), 압축 파일도 됩니다 · 기록 하나에 10개까지 · 크기 제한 없음${S.wlMax ? ` (이 서버는 파일 하나 ${wlSize(S.wlMax)}까지 받습니다)` : ""}</span></span>
        ${curFiles.length || PH.length ? `<div class="wl-phs" style="margin-bottom:6px">${curFiles.map((f, i) => wlThumb(cur.id, f, i)).join("")}${PH.map((ph, i) => /^image\//.test(ph.file.type || "") ? `<span class="wl-ph new"><img src="${ph.url}" alt="새로 붙일 사진 ${i + 1}"><button type="button" data-phx="${i}" aria-label="이 사진 빼기">×</button></span>` : `<span class="wl-fl new">${I.doc}<span>${esc(ph.file.name)}</span><button type="button" data-phx="${i}" aria-label="이 파일 빼기">×</button></span>`).join("")}</div>` : ""}
        ${wlFeqBox(PH.map((x) => x.file.name), fileEqs(), PH.map((x) => x.eq), "data-phe")}
        ${eqAtt().length ? `<div class="wl-eqatt" id="wl-eqatt"><div class="small muted">장비를 ${eqAtt().length}대 골랐습니다. <b>장비마다 따로 붙이면</b> 그 장비의 로그·데이터 보관함에 들어갑니다 (로그는 로그로, 사진·문서는 기타 파일로).</div>
          ${eqAtt().map((e) => { const n = PH.filter((x) => +x.eq === e.id); return `<div class="wl-eqatt-r"><b>${esc(e.name)}</b>${e.model ? ` <span class="small muted">${esc(e.model)}</span>` : ""}<span class="small ${n.length ? "" : "muted"} grow">${n.length ? `${n.length}개 · ${esc(n.map((x) => x.file.name).join(", "))}` : "붙인 것 없음"}</span><label class="btn sm wl-phbtn"><input type="file" data-pheq="${e.id}" multiple hidden>${I.plus} ${esc(e.name)}에 붙이기</label></div>`; }).join("")}</div>` : ""}
        <label class="btn sm wl-phbtn"><input type="file" id="wl-ph" multiple hidden>${I.plus} ${eqAtt().length ? "장비와 상관없는 사진 · 파일 붙이기 (기록에만)" : F.equipment_ids.length === 1 && can("log.upload") && !insp0x() ? "사진 · 파일 붙이기 (이 장비 보관함에도 들어감)" : "사진 · 파일 붙이기"}</label></div>
      <div class="wl-f"><label class="f" for="wl-at">일시</label><input type="datetime-local" id="wl-at" value="${esc(F.work_at)}" max="${wlLocal(new Date(Date.now() + 600000))}">
        <div class="small muted" style="margin-top:4px">지금 시각이 들어가 있습니다. 지난 일을 적을 때만 바꾸세요. 작성자는 ${esc(S.me.full_name || S.me.username)}(으)로 남습니다.</div></div>
      <div class="wl-bar">${OFFL ? "" : `<a class="btn" href="${F.incident_id && (fixed || cur) ? "#/incident/" + F.incident_id : "#/worklog"}">취소</a>`}${cur ? "" : '<button class="btn" id="wl-more">저장하고 하나 더</button>'}<button class="btn primary" id="wl-save">${cur ? "고친 내용 저장" : "저장"}</button></div></div>
    </div>`;
    const pickC = async (cid, sid) => { keep(); if (+cid !== +F.customer_id) { F.equipment_id = ""; F.equipment_ids = []; if (!fixed) { F.incident_id = ""; F.case_id = ""; } } F.customer_id = +cid || ""; F.site_id = +sid || ""; F.sitePick = !!F.site_id; CP.open = false; CP.q = ""; await loadP(); if (!F.site_id && P.sites.length === 1) F.site_id = P.sites[0].id; draw(); };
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
    $$("[data-site]", v).forEach((b) => b.onclick = () => { keep(); F.site_id = +b.dataset.site || ""; F.sitePick = !!F.site_id; if (F.site_id) F.equipment_ids = F.equipment_ids.filter((id) => { const e = P.equipment.find((x) => x.id === id); return !e || !e.site_id || e.site_id === F.site_id; }); eqSync(); draw(); }); // 사이트를 정하면 다른 사이트의 장비는 뺌
    // 한 번에 고르기 (사용자 지시 2026-12-10 "전체선택으로 할 수 있는 버튼"): 전체 · 사이트별 모두 · 선택 해제. 이미 고른 것은 그대로 두고 더함
    const eqMany = (ids) => { keep(); F.equipment_ids = ids === null ? [] : [...new Set([...F.equipment_ids, ...ids])].slice(0, 60); eqSync();
      const st = [...new Set(F.equipment_ids.map((id) => (P.equipment.find((x) => x.id === id) || {}).site_id || 0))]; if (st.length === 1 && st[0]) F.site_id = st[0]; else if (st.length > 1) F.site_id = ""; draw(); };
    const eqVis = () => { const s0 = F.sitePick ? +F.site_id || 0 : 0; return P.equipment.filter((e) => !s0 || !e.site_id || e.site_id === s0); };
    if ($("#wl-eqall", v)) $("#wl-eqall", v).onclick = () => eqMany(eqVis().map((e) => e.id));
    if ($("#wl-eqnone", v)) $("#wl-eqnone", v).onclick = () => eqMany(null);
    $$("[data-eqsite]", v).forEach((b) => b.onclick = () => eqMany(eqVis().filter((e) => e.site_id === +b.dataset.eqsite).map((e) => e.id)));
    $$("[data-eq]", v).forEach((b) => b.onclick = () => { keep(); const q = +b.dataset.eq || 0; // 누를 때마다 고르고 빼기 (여러 대). [장비 없음]은 모두 빼기
      if (!q) F.equipment_ids = []; else if (F.equipment_ids.includes(q)) F.equipment_ids = F.equipment_ids.filter((x) => x !== q); else F.equipment_ids.push(q);
      eqSync(); const st = [...new Set(F.equipment_ids.map((id) => (P.equipment.find((x) => x.id === id) || {}).site_id || 0))];
      if (st.length === 1 && st[0]) F.site_id = st[0]; else if (st.length > 1) F.site_id = ""; // 고른 장비가 모두 같은 사이트면 그 사이트, 섞였으면 정하지 않음
      const y = (v.querySelector(".wl-eqlist") || {}).scrollTop || 0; draw(); const l = v.querySelector(".wl-eqlist"); if (l) l.scrollTop = y; });
    $$("[data-kind], [data-kindi]", v).forEach((b) => b.onclick = () => { keep(); const was = F.kind; F.kind = b.dataset.kind || b.dataset.kindi; if (!fixed && !(cur && cur.incident_id) && (!wlTracked(F.kind) || wlInspect(F.kind) !== wlInspect(was))) F.incident_id = ""; draw(); if (!insp0()) $("#wl-body", v).focus(); });
    if ($("#wl-goinsp", v)) $("#wl-goinsp", v).onclick = () => { keep(); // 고른 고객·장비·분류를 들고 [점검 시작]으로. 쓰던 글은 이 기기에 남아 돌아오면 다시 보임
      S.wzPre = { customer_id: +F.customer_id, type: F.kind, eq: F.equipment_ids.slice(), from: "wlnew" }; location.hash = "#/new"; };
    $$("[data-inc]", v).forEach((b) => b.onclick = () => { keep(); F.incident_id = b.dataset.inc === "new" ? "new" : +b.dataset.inc || ""; draw(); });
    $("#wl-body", v).oninput = keep;
    if ($("#wl-drx", v)) $("#wl-drx", v).onclick = () => { wlDraft.clear(); restored = false; Object.assign(F, { customer_id: "", site_id: "", equipment_id: "", equipment_ids: [], kind: "", body: "" }); P = { sites: [], equipment: [], incidents: [] }; draw(); };
    const phAdd = (eq) => async (e) => { // eq = 장비별 칸에서 붙이면 그 장비, 아래 단추로 붙이면 정하지 않음
      keep(); const room = 10 - curFiles.length - PH.length, fl = [...e.target.files];
      if (fl.length > room) toast(`사진과 파일은 기록 하나에 10개까지입니다. ${Math.max(0, room)}개만 붙입니다.`, "err");
      for (const f of fl.slice(0, Math.max(0, room))) { const x = await wlShrink(f); if (wlTooBig([x])) continue; PH.push(eq ? { file: x, url: URL.createObjectURL(x), eq, touched: true } : { file: x, url: URL.createObjectURL(x) }); }
      draw();
    };
    $("#wl-ph", v).onchange = phAdd(0);
    $$("[data-pheq]", v).forEach((i) => i.onchange = phAdd(+i.dataset.pheq));
    $$("[data-phe]", v).forEach((x) => x.onchange = () => { const it = PH[+x.dataset.phe]; if (it) { it.eq = +x.value || ""; it.touched = true; } });
    $$("[data-phx]", v).forEach((b) => b.onclick = () => { keep(); const [x] = PH.splice(+b.dataset.phx, 1); if (x) URL.revokeObjectURL(x.url); draw(); });
    const save = (more) => (e) => busy(e.target, async () => {
      keep();
      if (!F.customer_id) throw new Error("고객을 골라 주세요."); if (!F.kind) throw new Error("분류를 골라 주세요.");
      if (wlInspect(F.kind) && !F.incident_id) throw new Error(`${WL_KIND[F.kind]}은 [${WL_KIND[F.kind]} 시작하러 가기]로 시작합니다. 이미 시작한 점검에 덧붙이려면 그 점검을 골라 주세요.`);
      if (!F.body.trim()) throw new Error("내용을 적어 주세요.");
      eqSync(); const body = { customer_id: F.customer_id, site_id: F.site_id || null, equipment_id: F.equipment_id || null, equipment_ids: F.equipment_ids, kind: F.kind, body: F.body, work_at: F.work_at, incident_id: F.incident_id === "new" ? null : F.incident_id || null, case_id: F.case_id || null };
      if (F.incident_id === "new") body.new_incident = true;
      if (!cur) body.client_key = F.key || (F.key = wlKey()); // 올리다 끊겨 다시 눌러도 한 번만 들어가게 하는 표
      let r = null;
      if (!OFFL) { try { r = await api(cur ? "worklog/" + cur.id : "worklog", { method: cur ? "PUT" : "POST", body }); } catch (err) { if (!(err instanceof TypeError) || cur) throw err; } }
      if (!r) { // 인터넷이 안 됨: 이 기기에 임시 저장
        const eqn = F.equipment_ids.map((id) => (P.equipment.find((x) => x.id === id) || {}).name).filter(Boolean).join(", "), eq = eqn ? { name: eqn } : null, st = P.sites.find((x) => x.id === +F.site_id);
        await WLQ.put({ key: body.client_key, uid: S.me.id, data: body, label: { customer: cname, site: st ? st.name : "", equipment: eq ? eq.name : "" }, photos: PH.map((x) => x.file), photo_eqs: PH.map((x) => +x.eq || 0), saved_at: new Date().toISOString() });
        PH.forEach((x) => URL.revokeObjectURL(x.url)); PH = []; wlDraft.clear(); restored = false; F.key = null; F.body = ""; if (!fixed) { F.kind = ""; F.incident_id = ""; } F.work_at = wlLocal();
        toast("인터넷이 안 되어 이 기기에 임시 저장했습니다. 연결되면 올립니다.", "ok"); draw(); scrollTo(0, 0); return;
      }
      if (PH.length) {
        try { await wlUpload(r.id, PH.map((x) => x.file), PH.map((x) => x.eq)); }
        catch (err) { toast("기록은 저장했지만 사진·파일을 올리지 못했습니다: " + err.message + " [기록 조회]의 [파일]로 다시 붙일 수 있습니다.", "err"); }
        PH.forEach((x) => URL.revokeObjectURL(x.url)); PH = [];
      }
      wlDraft.clear(); restored = false; F.key = null;
      const newInc = (!cur && !F.incident_id && r.incident_id) || (F.incident_id === "new" && r.incident_id);
      toast(newInc ? "기록했습니다. 지원 건이 진행 중으로 남았습니다." : cur ? "고친 내용을 저장했습니다." : newInc ? "기록했습니다. 지원 건이 진행 중으로 남았습니다." : "기록했습니다.", "ok");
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
  const O = await api("worklog/options"); S.wlMax = O.upload_max || 0;
  const F = S.wlF = Object.assign({ from: "", to: "", customer_id: "", site_id: "", equipment_id: "", equipment_name: "", kind: "", user_id: "", q: "", page: 1, group: "" }, S.wlF || {});
  // 컴팩트 보기 (사용자 지시 2026-12-10 "컴팩트하게 보여지게 하고 펼치기를 적극적으로"): 한 줄에는 요약만, 줄을 누르면 그 자리에서 펼침. 펼친 줄·접은 묶음은 화면을 떠났다 와도 기억
  const OPEN = S.wlOpen = S.wlOpen || new Set(), FOLD = S.wlFold = S.wlFold || new Set();
  const qs = (page) => wlQs({ from: F.from, to: F.to, customer_id: F.customer_id, site_id: F.site_id, equipment_id: F.equipment_id, kind: F.kind, user_id: F.user_id, q: F.q, page, per: page && F.group ? 200 : "" });
  const sitesOf = (cid) => ((O.customers.find((c) => c.id === +cid) || {}).sites || []);
  let D = null;
  const line1 = (b) => { const s = String(b || "").split("\n").map((x) => x.trim()).filter(Boolean); return { t: s[0] || "", more: s.length > 1 }; };
  const rowHtml = (r) => { const open = OPEN.has(r.id), l = line1(r.body), nf = (r.files || []).length;
    return `<tr class="wl-row ${open ? "open" : ""}" data-row="${r.id}" tabindex="0" role="button" aria-expanded="${open}" title="${open ? "누르면 접습니다" : "누르면 펼쳐 전체 내용을 봅니다"}">
        <td data-l="일시" class="nowrap">${dt(r.work_at)}</td><td data-l="분류">${wlChip(r.kind)}</td><td data-l="고객">${wlPlace(r)}</td>
        <td data-l="장비" class="${r.equipment_name || (r.equipments || []).length ? "" : "wl-none"}" ${(r.equipments || []).length > 2 ? `title="${esc(r.equipment_names)}"` : ""}>${r.equipment_name || (r.equipments || []).length ? esc(wlEqNames(r, 2)) : '<span class="muted">-</span>'}</td>
        <td data-l="내용" class="wl-body1"><span class="wl-1l">${esc(l.t)}</span>${l.more ? ' <span class="small muted nowrap">…더 있음</span>' : ""}${nf ? ` <span class="chip gray nowrap" title="붙임 ${nf}개">${I.link} ${nf}</span>` : ""}${r.incident_id ? ' <span class="chip gray nowrap">지원 건</span>' : ""}</td>
        <td data-l="작성자" class="nowrap">${esc(r.created_name)}</td><td class="wl-tg" aria-hidden="true">${open ? "▾" : "▸"}</td></tr>
      ${open ? `<tr class="wl-det" data-det="${r.id}"><td colspan="7"><div class="wl-detb">
        <div class="wl-det-body">${esc(r.body)}${r.edited ? ` <span class="small muted">(고침 ${dt(r.updated_at)})</span>` : ""}</div>
        <dl class="wl-det-kv">${(r.sites || []).length ? `<div><dt>사이트</dt><dd>${(r.sites || []).map((s) => esc(s.name)).join(", ")}</dd></div>` : ""}
          <div><dt>장비</dt><dd>${(r.equipments || []).length ? r.equipments.map((e) => `<span class="chip gray">${esc(e.name)}${e.model ? ` <span class="muted">${esc(e.model)}</span>` : ""}</span>`).join(" ") : r.equipment_name ? esc(r.equipment_name) : '<span class="muted">고르지 않음</span>'}</dd></div>
          <div><dt>적은 때</dt><dd>${dt(r.created_at)} · ${esc(r.created_name)}</dd></div></dl>
        ${wlThumbs(r)}
        <div class="row wl-det-act">${r.incident_id ? `<a class="btn sm" href="#/incident/${r.incident_id}">지원 건 보기</a>` : ""}${O.can_write ? `<a class="btn sm" href="#/wlnew/${r.id}">수정</a><button class="btn sm" data-phadd="${r.id}" title="사진이나 관련 파일(로그·문서)을 붙입니다">파일</button><button class="btn sm danger" data-del="${r.id}">삭제</button>` : ""}</div></div></td></tr>` : ""}`; };
  // 묶어 보기: 고객 › 사이트. 두 사이트에 걸친 기록은 두 사이트 아래에 모두 보임
  const grouped = () => { const G = new Map();
    D.rows.forEach((r) => { const c = G.get(r.customer_id) || G.set(r.customer_id, { name: r.customer_name, n: 0, s: new Map() }).get(r.customer_id); c.n++;
      const ss = (r.sites || []).length ? r.sites : [{ id: 0, name: "사이트 정하지 않음" }];
      ss.forEach((s) => { const g = c.s.get(s.id) || c.s.set(s.id, { name: s.name, rows: [] }).get(s.id); g.rows.push(r); }); });
    return [...G.entries()].map(([cid, c]) => { const kc = "c" + cid, fc = FOLD.has(kc);
      return `<tr class="wl-g1" data-g="${kc}" tabindex="0" role="button" aria-expanded="${!fc}"><td colspan="7"><b>${fc ? "▸" : "▾"} ${esc(c.name)}</b> <span class="chip gray">${c.n}건</span></td></tr>` + (fc ? "" : [...c.s.entries()].map(([sid, g]) => { const ks = kc + "s" + sid, fs = FOLD.has(ks);
        return `<tr class="wl-g2" data-g="${ks}" tabindex="0" role="button" aria-expanded="${!fs}"><td colspan="7">${fs ? "▸" : "▾"} ${esc(g.name)} <span class="chip gray">${g.rows.length}건</span></td></tr>` + (fs ? "" : g.rows.map(rowHtml).join("")); }).join("")); }).join(""); };
  const paint = () => {
    const any = F.from || F.to || F.customer_id || F.site_id || F.equipment_id || F.kind || F.user_id || F.q, ss = F.customer_id ? sitesOf(F.customer_id) : [];
    v.innerHTML = `<div class="card wl-filter">
      <div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
        <div><label class="f" for="wf-from">기간</label><div class="row" style="gap:4px;flex-wrap:nowrap"><input type="date" id="wf-from" value="${esc(F.from)}" aria-label="시작일"><span class="muted">~</span><input type="date" id="wf-to" value="${esc(F.to)}" aria-label="끝일"></div></div>
        <div><label class="f" for="wf-c">고객</label><select id="wf-c"><option value="">전체</option>${O.customers.map((c) => `<option value="${c.id}" ${c.id === +F.customer_id ? "selected" : ""}>${esc(c.name)}${c.ended ? " (계약 종료)" : ""}</option>`).join("")}</select></div>
        ${ss.length ? `<div><label class="f" for="wf-s">사이트</label><select id="wf-s"><option value="">전체</option>${ss.map((s) => `<option value="${s.id}" ${s.id === +F.site_id ? "selected" : ""}>${esc(s.name)}</option>`).join("")}</select></div>` : ""}
        <div><label class="f" for="wf-k">분류</label><select id="wf-k"><option value="">전체</option>${Object.entries(WL_KIND).map(([k, l]) => `<option value="${k}" ${F.kind === k ? "selected" : ""}>${l}</option>`).join("")}</select></div>
        <div><label class="f" for="wf-u">작성자</label><select id="wf-u"><option value="">전체</option>${O.users.map((u) => `<option value="${u.id}" ${u.id === +F.user_id ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select></div>
        <div class="grow" style="min-width:160px"><label class="f" for="wf-q">찾는 말</label><input type="search" id="wf-q" value="${esc(F.q)}" placeholder="내용, 고객, 장비 이름"></div>
        <button class="btn primary" id="wf-go">${I.search} 찾기</button>${any ? '<button class="btn" id="wf-clr">조건 지우기</button>' : ""}
      </div>
      ${F.equipment_id ? `<div class="hint-box" style="margin-top:8px">장비 <b>${esc(F.equipment_name || "#" + F.equipment_id)}</b>의 기록만 보고 있습니다. <button class="btn sm" id="wf-eqx">장비 조건 풀기</button></div>` : ""}
      ${F.site_id && ss.length ? `<div class="small muted" style="margin-top:6px">사이트로 찾으면 그 사이트의 장비를 고른 기록이 모두 나옵니다. 두 사이트의 장비를 함께 고른 기록은 두 사이트 모두에서 보입니다.</div>` : ""}
    </div>
    <div class="card">
      <div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">기록 <span class="muted" style="font-weight:400">${D.total.toLocaleString()}건</span></h3>
        <span class="wl-cnt">${Object.entries(WL_KIND).map(([k, l]) => `<button type="button" class="wl-cntb ${F.kind === k ? "on" : ""}" data-fk="${k}">${wlChip(k)} <b>${D.by_kind[k] || 0}</b></button>`).join("")}</span>
        <span class="right"></span>${D.total ? `<a class="btn sm" href="${apiUrl("worklog/export?" + qs(""))}" download>${I.down} 엑셀</a>` : ""}${O.can_write ? `<a class="btn sm primary" href="#/wlnew">${I.plus} 기록</a>` : ""}</div>
      ${D.rows.length ? `<div class="row wl-view" style="gap:6px;flex-wrap:wrap;margin-top:10px"><div class="tabs" style="margin:0;border:0" role="group" aria-label="보기"><button type="button" data-grp="" class="${F.group ? "" : "on"}">시간순</button><button type="button" data-grp="site" class="${F.group ? "on" : ""}">고객 · 사이트로 묶기</button></div>
          <span class="right"></span><span class="small muted">줄을 누르면 펼쳐집니다${OPEN.size ? ` · ${D.rows.filter((r) => OPEN.has(r.id)).length}줄 펼침` : ""}</span><button type="button" class="btn sm" id="wf-print" title="지금 조건에 맞는 기록을 모두 출력합니다">🖨 출력</button><button type="button" class="btn sm" id="wf-open">모두 펼치기</button><button type="button" class="btn sm" id="wf-fold">모두 접기</button></div>
        <table class="t mlist wl-t wl-c" style="margin-top:8px"><thead><tr><th>일시</th><th>분류</th><th>고객 · 사이트</th><th>장비</th><th>내용</th><th>작성자</th><th></th></tr></thead><tbody>
        ${F.group ? grouped() : D.rows.map(rowHtml).join("")}</tbody></table>
        ${F.group && D.total > D.rows.length ? `<div class="small muted" style="margin-top:6px">묶음의 건수는 이 쪽에 보이는 ${D.rows.length}건 기준입니다. 전체는 ${D.total.toLocaleString()}건입니다.</div>` : ""}
        ${D.pages > 1 ? `<div class="row" style="justify-content:center;gap:8px;margin-top:12px"><button class="btn sm" id="wf-prev" ${D.page <= 1 ? "disabled" : ""}>이전</button><span class="small muted">${D.page} / ${D.pages}</span><button class="btn sm" id="wf-next" ${D.page >= D.pages ? "disabled" : ""}>다음</button></div>` : ""}`
        : `<div class="empty"><div class="big">${I.folder}</div>${any ? "조건에 맞는 기록이 없습니다." : "아직 기록이 없습니다."}${O.can_write && !any ? `<div style="margin-top:10px"><a class="btn sm primary" href="#/wlnew">${I.plus} 첫 기록 남기기</a></div>` : ""}</div>`}
    </div>`;
    const read = () => { F.from = $("#wf-from", v).value; F.to = $("#wf-to", v).value; const c0 = F.customer_id; F.customer_id = +$("#wf-c", v).value || ""; F.site_id = F.customer_id === c0 && $("#wf-s", v) ? +$("#wf-s", v).value || "" : F.customer_id === c0 ? F.site_id : ""; F.kind = $("#wf-k", v).value; F.user_id = +$("#wf-u", v).value || ""; F.q = $("#wf-q", v).value.trim(); F.page = 1; };
    const go = async () => { read(); try { await load(); } catch (e) { toast(e.message, "err"); } };
    $("#wf-go", v).onclick = go; ["#wf-c", "#wf-s", "#wf-k", "#wf-u", "#wf-from", "#wf-to"].forEach((s) => $(s, v) && ($(s, v).onchange = go));
    $("#wf-q", v).onkeydown = (e) => { if (e.key === "Enter" && !e.isComposing) { e.preventDefault(); go(); } };
    if ($("#wf-clr", v)) $("#wf-clr", v).onclick = () => { S.wlF = { group: F.group }; pageWorklog(v); };
    if ($("#wf-eqx", v)) $("#wf-eqx", v).onclick = () => { F.equipment_id = ""; F.equipment_name = ""; go(); };
    $$("[data-fk]", v).forEach((b) => b.onclick = () => { read(); F.kind = F.kind === b.dataset.fk ? "" : b.dataset.fk; load(); });
    if ($("#wf-prev", v)) $("#wf-prev", v).onclick = () => { F.page--; load(); }; if ($("#wf-next", v)) $("#wf-next", v).onclick = () => { F.page++; load(); };
    $$("[data-grp]", v).forEach((b) => b.onclick = () => { if (F.group === b.dataset.grp) return; F.group = b.dataset.grp; F.page = 1; load(); });
    const keepY = (fn) => { const y = scrollY; fn(); paint(); scrollTo(0, y); };
    const tog = (set, k) => keepY(() => { if (set.has(k)) set.delete(k); else set.add(k); });
    const act = (el, fn) => { el.onclick = (e) => { if (e.target.closest("a, button, input, select, textarea")) return; fn(); }; el.onkeydown = (e) => { if ((e.key === "Enter" || e.key === " ") && e.target === el) { e.preventDefault(); fn(); } }; };
    $$("[data-row]", v).forEach((tr) => act(tr, () => tog(OPEN, +tr.dataset.row)));
    $$("[data-g]", v).forEach((tr) => act(tr, () => tog(FOLD, tr.dataset.g)));
    if ($("#wf-print", v)) $("#wf-print", v).onclick = (ev) => busy(ev.target, async () => { // 지금 조건의 기록을 모두 출력 (쪽 나눔과 상관없이)
      const cn = (O.customers.find((c) => c.id === +F.customer_id) || {}).name, sn = (sitesOf(F.customer_id).find((s) => s.id === +F.site_id) || {}).name, un = (O.users.find((u) => u.id === +F.user_id) || {}).name;
      const sub = [F.from || F.to ? `${F.from || "처음"} ~ ${F.to || "지금"}` : "전체 기간", cn ? "고객 " + cn : "", sn ? "사이트 " + sn : "", F.equipment_name ? "장비 " + F.equipment_name : "", F.kind ? WL_KIND[F.kind] : "", un ? "작성자 " + un : "", F.q ? `찾는 말 "${F.q}"` : ""].filter(Boolean).join(" · ");
      try { await wlPrintRecords({ from: F.from, to: F.to, customer_id: F.customer_id, site_id: F.site_id, equipment_id: F.equipment_id, kind: F.kind, user_id: F.user_id, q: F.q }, "작업 일지 기록", sub); } catch (err) { toast(err.message, "err"); } });
    if ($("#wf-open", v)) $("#wf-open", v).onclick = () => keepY(() => { D.rows.forEach((r) => OPEN.add(r.id)); FOLD.clear(); });
    if ($("#wf-fold", v)) $("#wf-fold", v).onclick = () => keepY(() => { D.rows.forEach((r) => OPEN.delete(r.id)); });
    $$("[data-del]", v).forEach((b) => b.onclick = async () => {
      const r = D.rows.find((x) => x.id === +b.dataset.del);
      if (!await confirmBox(`이 기록을 지울까요?\n\n${r.work_at} · ${WL_KIND[r.kind]} · ${r.customer_name}\n${r.body.slice(0, 120)}\n\n지운 내용은 감사 기록에 남습니다.`, "지우기")) return;
      try { await api("worklog/" + r.id, { method: "DELETE" }); OPEN.delete(r.id); toast("지웠습니다.", "ok"); await load(); } catch (e) { toast(e.message, "err"); }
    });
  };
  const load = async () => { D = await api("worklog?" + qs(F.page)); paint(); };
  await load();
}

// 통계: 기간 안의 분류별 건수, 달별 추이, 고객별·장비별·작성자별
async function pageWlStats(v) {
  const O = await api("worklog/options"); S.wlMax = O.upload_max || 0;
  const now = new Date(), y = now.getFullYear(), ymd = (d) => wlLocal(d).slice(0, 10);
  const PRE = { year: ["올해", `${y}-01-01`, ymd(now)], m12: ["최근 12개월", ymd(new Date(y, now.getMonth() - 11, 1)), ymd(now)], last: ["작년", `${y - 1}-01-01`, `${y - 1}-12-31`], month: ["이번 달", ymd(new Date(y, now.getMonth(), 1)), ymd(now)] };
  const F = S.wlSF = Object.assign({ pre: "year", from: PRE.year[1], to: PRE.year[2], customer_id: "", user_id: "" }, S.wlSF || {});
  const toList = (extra) => { S.wlF = Object.assign({ from: F.from, to: F.to, customer_id: F.customer_id }, F.user_id ? { user_id: F.user_id } : {}, extra); location.hash = "#/worklog"; };
  const K0 = Object.keys(WL_KIND);
  const TR = S.wlTree = S.wlTree || new Set(); let SEC = {}; try { SEC = JSON.parse(localStorage.getItem("mrs-wl-sec") || "{}") || {}; } catch (_) {}
  const load = async () => {
    const QS = wlQs({ from: F.from, to: F.to, customer_id: F.customer_id, user_id: F.user_id });
    const D = await api("worklog/stats?" + QS);
    const US = [...O.users]; D.users.forEach((u) => { if (!US.some((x) => x.id === u.id)) US.push({ id: u.id, name: u.name }); }); if (F.user_id && !US.some((x) => x.id === +F.user_id)) US.push({ id: +F.user_id, name: D.user_name || "#" + F.user_id });
    const one = F.user_id ? D.users.find((u) => u.id === +F.user_id) || null : null, IK = K0.filter(wlTracked);
    const K = K0, mx = Math.max(1, ...D.months.map((m) => m.total));
    const kcells = (r) => K.map((k) => `<td data-l="${WL_KIND[k]}" class="num">${r[k] || '<span class="muted">0</span>'}</td>`).join("");
    const khead = K.map((k) => `<th class="num">${WL_KIND[k]}</th>`).join("");
    const m0 = D.months.findIndex((m) => m.total > 0), mShown = m0 > 0 ? D.months.slice(m0) : D.months; // 기록이 처음 생긴 달부터
    // 컴팩트 보기 (사용자 지시 2026-12-10): 위에는 요약, 아래 표들은 접어 두고 펼침. 고객 › 사이트 › 장비 순으로 내려감. 펼친 곳은 기억
    const sec = (k) => SEC[k] ? "open" : "";
    const tg = (k, has) => has ? `<button type="button" class="wl-tgb" data-tk="${k}" aria-expanded="${TR.has(k)}" aria-label="${TR.has(k) ? "접기" : "펼치기"}">${TR.has(k) ? "▾" : "▸"}</button>` : '<span class="wl-tgb none"></span>';
    const eqRow = (r) => `<tr class="wl-tr3"><td><span class="wl-tgb none"></span><a href="#" data-se="${r.id}" data-name="${esc(r.name)}">${esc(r.name)}</a>${r.model ? ` <span class="small muted">${esc(r.model)}</span>` : ""}${r.installed_at ? ` <span class="small muted nowrap">설치 ${esc(r.installed_at)} (${esc(r.age)})</span>` : ""}</td>${kcells(r)}<td class="num"><b>${r.total}</b></td></tr>`;
    const treeKeys = () => { const ks = []; D.customers.forEach((c) => { ks.push("c" + c.id, "n" + c.id); }); D.sites.forEach((s) => ks.push("s" + s.id)); return ks; };
    const tree = () => `<div class="card wl-tree" style="margin-top:var(--sp-4)"><div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">고객 › 사이트 › 장비별 기록 수</h3><span class="right"></span>${D.customers.length ? '<button type="button" class="btn sm" id="ws-topen">모두 펼치기</button><button type="button" class="btn sm" id="ws-tfold">모두 접기</button>' : ""}</div>
      <div class="small muted" style="margin:4px 0 8px">고객을 펼치면 사이트가, 사이트를 펼치면 장비가 나옵니다. 이름을 누르면 그 기록을 조회합니다. 장비를 여러 대 고른 기록은 장비마다 한 번씩 세므로(두 사이트에 걸치면 사이트마다도) 아래 줄의 합이 윗줄보다 클 수 있습니다.</div>
      ${D.customers.length ? `<div style="overflow:auto"><table class="t wl-st"><thead><tr><th>고객 › 사이트 › 장비</th>${khead}<th class="num">합계</th></tr></thead><tbody>${D.customers.map((c) => {
        const ss = D.sites.filter((s) => s.customer_id === c.id), ns = D.no_site.find((x) => x.customer_id === c.id), eqNo = D.equipment.filter((e) => e.customer_id === c.id && !e.site_id), kc = "c" + c.id, has = ss.length > 0 || eqNo.length > 0;
        let h = `<tr class="wl-tr1"><td>${tg(kc, has)}<a href="#" data-sc="${c.id}">${esc(c.name)}</a>${ss.length ? ` <span class="small muted nowrap">사이트 ${ss.length}곳</span>` : ""}</td>${kcells(c)}<td class="num"><b>${c.total}</b></td></tr>`;
        if (!has || !TR.has(kc)) return h;
        ss.forEach((s) => { const es = D.equipment.filter((e) => e.site_id === s.id), ks = "s" + s.id;
          h += `<tr class="wl-tr2"><td>${tg(ks, es.length > 0)}<a href="#" data-ss="${s.id}" data-c="${c.id}">${esc(s.name)}</a>${es.length ? ` <span class="small muted nowrap">장비 ${es.length}대</span>` : ""}</td>${kcells(s)}<td class="num"><b>${s.total}</b></td></tr>`;
          if (TR.has(ks)) h += es.map(eqRow).join(""); });
        if (ns || eqNo.length) { const kn = "n" + c.id; h += `<tr class="wl-tr2"><td>${tg(kn, eqNo.length > 0)}<span class="muted">사이트 정하지 않음</span>${eqNo.length ? ` <span class="small muted nowrap">장비 ${eqNo.length}대</span>` : ""}</td>${kcells(ns || {})}<td class="num"><b>${ns ? ns.total : 0}</b></td></tr>`; if (TR.has(kn)) h += eqNo.map(eqRow).join(""); }
        return h; }).join("")}</tbody></table></div>` : '<div class="small muted">기록이 없습니다.</div>'}</div>`;
    v.innerHTML = `<div class="card wl-filter"><div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
        <div><span class="f">기간</span><div class="tabs" style="margin:0;border:0" id="ws-pre">${Object.entries(PRE).map(([k, p]) => `<button data-pre="${k}" class="${F.pre === k ? "on" : ""}">${p[0]}</button>`).join("")}</div></div>
        <div class="row" style="gap:4px;flex-wrap:nowrap"><input type="date" id="ws-from" value="${esc(F.from)}" aria-label="시작일"><span class="muted">~</span><input type="date" id="ws-to" value="${esc(F.to)}" aria-label="끝일"></div>
        <div><label class="f" for="ws-c">고객</label><select id="ws-c"><option value="">전체</option>${O.customers.map((c) => `<option value="${c.id}" ${c.id === +F.customer_id ? "selected" : ""}>${esc(c.name)}${c.ended ? " (계약 종료)" : ""}</option>`).join("")}</select></div>
        <div><label class="f" for="ws-u">엔지니어</label><select id="ws-u"><option value="">전체 (모두 비교)</option>${US.map((u) => `<option value="${u.id}" ${u.id === +F.user_id ? "selected" : ""}>${esc(u.name)}${u.id === S.me.id ? " (나)" : ""}</option>`).join("")}</select></div>
        ${+F.user_id !== S.me.id ? '<button type="button" class="btn sm" id="ws-me">내 현황</button>' : ""}
        <span class="right"></span><button type="button" class="btn sm" id="ws-print" title="고객·사이트·장비, 달별, 엔지니어별 표를 모두 펼쳐 출력합니다">🖨 출력</button><a class="btn sm" href="${apiUrl("worklog/export?" + QS)}" download>${I.down} 기록 엑셀</a><a class="btn sm primary" href="${apiUrl("worklog/report?" + QS)}" download>${I.down} 기간 보고 엑셀</a></div>
      <div class="small muted" style="margin-top:6px">${esc(D.from)} ~ ${esc(D.to)} · 내부용입니다. 기록된 것만 셉니다. 숫자를 누르면 그 기록을 조회합니다.</div></div>
    ${F.user_id ? `<div class="card wl-one"><div class="row" style="gap:8px;flex-wrap:wrap"><h3 style="margin:0">${esc(D.user_name || (one || {}).name || "")} 엔지니어의 지원 현황</h3><span class="small muted">개인 조회 · 기록은 이 사람이 적은 것, 지원 건은 이 사람이 담당인 것</span><button type="button" class="btn sm right" id="ws-all">전체 엔지니어 보기</button></div>
      ${one ? `<dl class="wl-one-kv"><div><dt>기록</dt><dd>${one.total}</dd></div><div><dt>지원한 고객</dt><dd>${one.customers}</dd></div><div><dt>맡은 지원 건</dt><dd>${one.inc_opened}</dd></div><div><dt>완료</dt><dd>${one.inc_done}</dd></div><div><dt>진행 중</dt><dd class="${one.inc_open ? "red" : ""}">${one.inc_open}</dd></div><div><dt>완료 건 평균 걸린 시간</dt><dd>${esc(one.inc_avg) || '<span class="muted">완료한 건 없음</span>'}</dd></div><div><dt>마지막 기록일</dt><dd>${esc(one.last_at) || '<span class="muted">-</span>'}</dd></div></dl>` : '<div class="small muted" style="margin-top:8px">이 기간에 이 엔지니어의 기록과 지원 건이 없습니다.</div>'}</div>` : ""}
    <div class="wl-kpis">
      <button type="button" class="card kpi click" data-kk=""><div class="l">전체 기록</div><div class="v">${D.total.toLocaleString()}</div></button>
      ${K.map((k) => `<button type="button" class="card kpi click" data-kk="${k}"><div class="l">${wlChip(k)}</div><div class="v">${(D.by_kind[k] || 0).toLocaleString()}</div></button>`).join("")}</div>
    <div class="card wl-inc"><h3>지원 건 · 벤더 케이스 <span class="small muted" style="font-weight:400">이 기간에 접수한 건</span></h3>
      <div class="small muted wl-inc-bk">접수한 지원 건의 분류: ${IK.map((k) => `${WL_KIND[k]} ${D.incidents.by_kind[k] || 0}`).join(" · ")}</div>
      <dl><div><dt>접수한 지원 건</dt><dd>${D.incidents.opened}</dd></div><div><dt>완료</dt><dd>${D.incidents.done}</dd></div><div><dt>진행 중</dt><dd class="${D.incidents.open ? "red" : ""}">${D.incidents.open}</dd></div>
      <div><dt>완료 건 평균 걸린 시간</dt><dd>${esc(D.incidents.avg_span) || '<span class="muted">완료한 건 없음</span>'}</dd></div><div><dt>연 벤더 케이스</dt><dd>${D.incidents.cases}</dd></div><div><dt>그중 종료</dt><dd>${D.incidents.cases_closed}</dd></div></dl></div>
    <details class="card wl-sec" data-sec="months" ${sec("months")} style="margin-top:var(--sp-4)"><summary><h3>달별 기록 수 <span class="chip gray">${mShown.length}개월</span></h3></summary>
      <div class="legend" style="margin-bottom:8px">${K.map((k) => `<span><i class="wlb-${k}"></i>${WL_KIND[k]}</span>`).join("")}</div>
      <div style="overflow:auto"><table class="t wl-mt"><thead><tr><th>달</th><th style="min-width:160px">추이</th>${khead}<th class="num">합계</th></tr></thead><tbody>
        ${mShown.map((m) => `<tr><td class="nowrap">${esc(m.month)}</td><td><div class="wl-stack" style="width:${Math.round(m.total / mx * 100)}%" role="img" aria-label="${esc(m.month)} ${m.total}건">${K.map((k) => m[k] ? `<span class="wlb-${k}" style="flex:${m[k]}" title="${WL_KIND[k]} ${m[k]}"></span>` : "").join("")}</div></td>${K.map((k) => `<td class="num">${m[k] || '<span class="muted">0</span>'}</td>`).join("")}<td class="num"><b>${m.total}</b></td></tr>`).join("")}
        </tbody></table></div>${m0 > 0 ? `<div class="small muted" style="margin-top:6px">${esc(D.months[0].month)} ~ ${esc(D.months[m0 - 1].month)} (${m0}개월)은 기록이 없어 줄였습니다.</div>` : ""}</details>
    ${tree()}
    ${F.user_id ? "" : `<details class="card wl-sec" data-sec="users" ${sec("users")} style="margin-top:var(--sp-4)"><summary><h3>엔지니어별 지원 현황 <span class="chip gray">${D.users.length}명</span> <span class="small muted" style="font-weight:400">전체 비교 · 기록은 작성자, 지원 건은 담당자 기준 · 이름을 누르면 그 사람만 봅니다</span></h3></summary>${D.users.length ? `<div style="overflow:auto"><table class="t wl-st wl-ut"><thead><tr><th>엔지니어</th>${khead}<th class="num">기록 합계</th><th class="num">고객 수</th><th class="num">맡은 지원 건</th><th class="num">완료</th><th class="num">진행 중</th><th>평균 걸린 시간</th><th>마지막 기록일</th></tr></thead><tbody>
        ${D.users.map((r) => `<tr><td><a href="#" data-su="${r.id}">${esc(r.name)}</a></td>${kcells(r)}<td data-l="기록 합계" class="num"><b>${r.total}</b></td><td data-l="고객 수" class="num">${r.customers}</td><td data-l="맡은 지원 건" class="num">${r.inc_opened}</td><td data-l="완료" class="num">${r.inc_done}</td><td data-l="진행 중" class="num ${r.inc_open ? "red" : ""}">${r.inc_open}</td><td data-l="평균 걸린 시간" class="nowrap">${esc(r.inc_avg) || '<span class="muted">-</span>'}</td><td data-l="마지막 기록일" class="nowrap">${esc(r.last_at) || '<span class="muted">-</span>'}</td></tr>`).join("")}</tbody></table></div>` : '<div class="small muted">기록이 없습니다.</div>'}</details>`}
    <details class="card wl-sec" data-sec="faults" ${sec("faults")} style="margin-top:var(--sp-4)"><summary><h3>장비별 장애 현황 <span class="chip gray">${D.equip_faults.length}대</span> <span class="small muted" style="font-weight:400">이 기간에 접수한 장애지원 건 · 많은 순 · 건수를 누르면 그 장비의 장애 건으로 갑니다 · 장비를 여러 대 고른 건은 장비마다 한 건씩 셉니다</span></h3></summary>${D.equip_faults.length ? `<div style="overflow:auto"><table class="t wl-st wl-ut"><thead><tr><th>장비</th><th>고객</th><th>설치일</th><th class="num">장애 건</th><th class="num">진행 중</th><th class="num">완료</th><th>평균 걸린 시간</th><th class="num">벤더 케이스</th><th class="num">부품교체 기록</th><th>마지막 장애 접수</th></tr></thead><tbody>
        ${D.equip_faults.map((r) => `<tr><td>${esc(r.name)}${r.model ? ` <span class="small muted">${esc(r.model)}</span>` : ""}</td><td data-l="고객">${esc(r.customer_name)}</td><td data-l="설치일" class="nowrap">${r.installed_at ? `${esc(r.installed_at)} <span class="small muted">(${esc(r.age)})</span>` : '<span class="muted">-</span>'}</td><td data-l="장애 건" class="num"><a href="#" data-ef="${r.id}" data-name="${esc(r.name)}"><b>${r.n}</b></a></td><td data-l="진행 중" class="num ${r.open ? "red" : ""}">${r.open}</td><td data-l="완료" class="num">${r.done}</td><td data-l="평균 걸린 시간" class="nowrap">${esc(r.avg_span) || '<span class="muted">-</span>'}</td><td data-l="벤더 케이스" class="num">${r.cases}</td><td data-l="부품교체 기록" class="num">${r.parts ? `<a href="#" data-ep="${r.id}" data-name="${esc(r.name)}">${r.parts}</a>` : '<span class="muted">0</span>'}</td><td data-l="마지막 장애 접수" class="nowrap">${esc(r.last_at)}</td></tr>`).join("")}</tbody></table></div>
        ${D.fault_no_eq ? `<div class="small muted" style="margin-top:6px">장비를 고르지 않은 장애지원 건 ${D.fault_no_eq}건은 이 표에 없습니다.</div>` : ""}` : `<div class="small muted">이 기간에 장비를 고른 장애지원 건이 없습니다.${D.fault_no_eq ? ` 장비를 고르지 않은 장애지원 건은 ${D.fault_no_eq}건 있습니다.` : ""}</div>`}</details>`;
    const re = async () => { try { await load(); } catch (e) { toast(e.message, "err"); } };
    $$("[data-pre]", v).forEach((b) => b.onclick = () => { F.pre = b.dataset.pre; F.from = PRE[F.pre][1]; F.to = PRE[F.pre][2]; re(); });
    $("#ws-from", v).onchange = (e) => { F.from = e.target.value; F.pre = ""; re(); }; $("#ws-to", v).onchange = (e) => { F.to = e.target.value; F.pre = ""; re(); };
    $("#ws-c", v).onchange = (e) => { F.customer_id = +e.target.value || ""; re(); };
    $$("[data-kk]", v).forEach((b) => b.onclick = () => toList({ kind: b.dataset.kk }));
    $$("[data-sc]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ customer_id: +a.dataset.sc }); });
    $$("[data-ss]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ customer_id: +a.dataset.c, site_id: +a.dataset.ss }); });
    const repaint = () => { const y = scrollY; re().then(() => scrollTo(0, y)); };
    $$("[data-tk]", v).forEach((b) => b.onclick = () => { const k = b.dataset.tk; if (TR.has(k)) TR.delete(k); else TR.add(k); repaint(); });
    if ($("#ws-print", v)) $("#ws-print", v).onclick = () => { // 접힌 나무와 표를 모두 펼친 뒤 화면 그대로 출력
      treeKeys().forEach((k) => TR.add(k)); const cn = (O.customers.find((c) => c.id === +F.customer_id) || {}).name;
      re().then(() => mrsPrintView("작업 일지 통계", [`${F.from} ~ ${F.to}`, cn ? "고객 " + cn : "", one ? "엔지니어 " + one.name : ""].filter(Boolean).join(" · "), v, { drop: ".wl-tgb, .wl-filter" })); };
    if ($("#ws-topen", v)) $("#ws-topen", v).onclick = () => { treeKeys().forEach((k) => TR.add(k)); repaint(); };
    if ($("#ws-tfold", v)) $("#ws-tfold", v).onclick = () => { TR.clear(); repaint(); };
    $$("details[data-sec]", v).forEach((d) => d.ontoggle = () => { SEC[d.dataset.sec] = d.open ? 1 : 0; try { localStorage.setItem("mrs-wl-sec", JSON.stringify(SEC)); } catch (_) {} });
    $$("[data-su]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); F.user_id = +a.dataset.su; re().then(() => scrollTo(0, 0)); });
    $("#ws-u", v).onchange = (e) => { F.user_id = +e.target.value || ""; re(); };
    if ($("#ws-me", v)) $("#ws-me", v).onclick = () => { F.user_id = S.me.id; re(); };
    if ($("#ws-all", v)) $("#ws-all", v).onclick = () => { F.user_id = ""; re(); };
    $$("[data-ef]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); S.incTab = "all"; S.incKind = "fault"; S.incEq = { id: +a.dataset.ef, name: a.dataset.name }; location.hash = "#/incidents"; });
    $$("[data-ep]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ equipment_id: +a.dataset.ep, equipment_name: a.dataset.name, kind: "part" }); });
    $$("[data-se]", v).forEach((a) => a.onclick = (e) => { e.preventDefault(); toList({ equipment_id: +a.dataset.se, equipment_name: a.dataset.name }); });
    animate(v);
  };
  await load();
}

/* 작업 일지 기록을 표로 출력: 조건에 맞는 기록을 모두 읽어(한 번에 200줄씩) 일시·분류·고객·사이트·장비·내용 전체·작성자로 */
async function wlFetchAll(params) {
  const rows = []; let total = 0, bk = {};
  for (let page = 1; page <= 25; page++) { const D = await api("worklog?" + wlQs({ ...params, page, per: 200 })); total = D.total; bk = D.by_kind; rows.push(...D.rows); if (page >= D.pages || !D.rows.length) break; }
  return { rows, total, by_kind: bk };
}
function wlPrintTable(D) {
  if (!D.rows.length) return '<div class="pr-empty">이 조건에 맞는 기록이 없습니다.</div>';
  const kinds = Object.keys(WL_KIND).filter((k) => D.by_kind[k]).map((k) => `${WL_KIND[k]} ${D.by_kind[k]}`).join(" · ");
  return `<p class="pr-sum"><b>모두 ${D.total}건</b>${kinds ? ` (${esc(kinds)})` : ""}${D.rows.length < D.total ? ` · 앞의 ${D.rows.length}건만 실었습니다` : ""}</p>
    <table class="pr"><thead><tr><th>일시</th><th>분류</th><th>고객 · 사이트</th><th>장비</th><th>내용</th><th>작성자</th></tr></thead><tbody>${D.rows.map((r) => `<tr><td class="nw">${dt(r.work_at)}</td><td class="nw">${esc(WL_KIND[r.kind] || r.kind_label || r.kind)}</td>
      <td>${esc(r.customer_name)}${wlSiteNames(r) ? `<br>${esc(wlSiteNames(r))}` : ""}</td><td>${(r.equipments || []).length ? r.equipments.map((e) => esc(e.name)).join(", ") : esc(r.equipment_name || "-")}</td>
      <td class="pre">${esc(r.body)}${(r.files || []).length ? `\n(붙임 ${r.files.length}개)` : ""}</td><td class="nw">${esc(r.created_name)}</td></tr>`).join("")}</tbody></table>`;
}
async function wlPrintRecords(params, title, sub) { const D = await wlFetchAll(params); return mrsPrint({ title, sub, wide: true, html: wlPrintTable(D) }); }
/* 장비별 지원 기록 출력 (장비·로그 보관함): 일·월·년·기간을 골라 출력하거나 엑셀로 받음 (사용자 지시 2026-12-10 "장비별 지원기록을 출력…(일,월,년,기간)") */
function eqWorklogPrint(e, cust) {
  const now = wlLocal().slice(0, 10), y = now.slice(0, 4), P = { mode: "month" };
  const m = modal(`<h3>🖨 장비 지원 기록 출력</h3><p><b>${esc(e.name)}</b>${e.model ? ` (${esc(e.model)})` : ""} · ${esc(cust.name)}</p>
    <div class="wl-picks" role="group" aria-label="기간 단위">${[["day", "일"], ["month", "월"], ["year", "년"], ["range", "기간"], ["all", "전체"]].map(([k, l]) => `<button type="button" class="wl-pick" data-pm="${k}">${l}</button>`).join("")}</div>
    <div class="row" id="ep-in" style="gap:8px;flex-wrap:wrap;margin-top:8px"></div><div class="small muted" id="ep-n" style="margin-top:8px" aria-live="polite"></div>
    <div class="actions"><button class="btn" data-close>닫기</button><a class="btn" id="ep-xl" download>${I.down} 엑셀</a><button class="btn primary" id="ep-go">🖨 출력</button></div>`);
  const range = () => {
    const v = (id) => ($("#" + id, m) || {}).value || "";
    if (P.mode === "day") return [v("ep-d"), v("ep-d"), v("ep-d")];
    if (P.mode === "month") { const mo = v("ep-m"); if (!/^\d{4}-\d{2}$/.test(mo)) return ["", "", ""]; const last = new Date(+mo.slice(0, 4), +mo.slice(5, 7), 0).getDate(); return [mo + "-01", `${mo}-${String(last).padStart(2, "0")}`, mo.replace("-", "년 ") + "월"]; }
    if (P.mode === "year") { const yy = v("ep-y"); return /^\d{4}$/.test(yy) ? [yy + "-01-01", yy + "-12-31", yy + "년"] : ["", "", ""]; }
    if (P.mode === "range") return [v("ep-f"), v("ep-t"), `${v("ep-f") || "처음"} ~ ${v("ep-t") || "지금"}`];
    return ["", "", "전체 기간"]; };
  const params = () => { const [from, to] = range(); return { equipment_id: e.id, from, to }; };
  const count = async () => { const [f, t, label] = range(), ok = P.mode === "all" || P.mode === "range" ? true : !!f; $("#ep-go", m).disabled = !ok;
    $("#ep-xl", m).href = apiUrl("worklog/export?" + wlQs(params()));
    if (!ok) { $("#ep-n", m).textContent = "날짜를 넣어 주세요."; return; }
    try { const D = await api("worklog?" + wlQs({ ...params(), per: 50 })); $("#ep-n", m).textContent = `${label}: 이 장비의 지원 기록 ${D.total}건`; } catch (err) { $("#ep-n", m).textContent = err.message; } };
  const draw = () => { $$("[data-pm]", m).forEach((b) => b.classList.toggle("on", b.dataset.pm === P.mode));
    $("#ep-in", m).innerHTML = { day: `<label class="f" for="ep-d">날짜</label><input type="date" id="ep-d" value="${now}">`, month: `<label class="f" for="ep-m">달</label><input type="month" id="ep-m" value="${now.slice(0, 7)}">`,
      year: `<label class="f" for="ep-y">연도</label><input type="number" id="ep-y" min="2000" max="2100" value="${y}" style="max-width:110px">`,
      range: `<label class="f" for="ep-f">기간</label><input type="date" id="ep-f" value="${y}-01-01" aria-label="시작일"><span>~</span><input type="date" id="ep-t" value="${now}" aria-label="끝일">`, all: '<span class="small muted">처음부터 지금까지의 기록을 모두 출력합니다.</span>' }[P.mode];
    $$("input", $("#ep-in", m)).forEach((i) => i.onchange = count); count(); };
  $$("[data-pm]", m).forEach((b) => b.onclick = () => { P.mode = b.dataset.pm; draw(); });
  $("#ep-go", m).onclick = (ev) => busy(ev.target, async () => { try { await wlPrintRecords(params(), `장비 지원 기록 · ${e.name}`, `${cust.name}${e.model ? " · " + e.model : ""}${e.serial ? " · S/N " + e.serial : ""} · ${range()[2]}`); } catch (err) { toast(err.message, "err"); } });
  draw();
}
