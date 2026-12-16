/* MRS 화면 · 장비별 로그·성능 파일 올리기
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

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
      <p class="small"><b>${esc(c.file)}</b> 로그의 시리얼은 <b class="mono">${esc(c.log_serial)}</b>인데, 고른 장비 <b>${esc(c.equipment)}</b>의 시리얼은 ${c.equipment_serial ? `<span class="mono">${esc(c.equipment_serial)}</span>입니다.` : "비어 있습니다. 다른 장비의 시리얼이라 채우지 않았습니다."}</p>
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
/* 방금 올린 파일 표시 (사용자 요청 2026-12-15 "올리면 올라갔다는 느낌"): 올린 로그 id·장비별 요약을 잠깐 기억해 다시 그린 화면에도 ✓ 를 보임 */
const UPJ = { ids: new Map(), eq: {} };
const justUp = (id) => { const t = UPJ.ids.get(id); return !!t && Date.now() - t < 20000; };
const justUpTag = (id) => justUp(id) ? ' <span class="chip up-new">✓ 방금 올림</span>' : "";
function upDoneHtml(eid) { const d = UPJ.eq[eid]; if (!d || Date.now() - d.at > 8000) return "";
  return `<div class="up-done" role="status"><span class="up-ck" aria-hidden="true">✓</span><b>${d.n}개 파일 올림 완료</b><span class="small muted grow">${esc(d.names)}</span></div>`; }
async function dropToEquipment(cid, eid, files, collectedAt, box, note) {
  // 파일마다 한 줄: 올리는 중(돌아가는 표시) → 끝나면 ✓ 올라감 (짧은 튀어오름). 지금 하는 일은 맨 아래 한 줄
  const st = new Map(files.map((f) => [f, "wait"])); let msg = "";
  const paint = () => { box.innerHTML = `<div class="up-list">${files.slice(0, 30).map((f) => { const s = st.get(f);
      return `<div class="up-f ${s}">${s === "ok" ? '<span class="up-ck" aria-hidden="true">✓</span>' : SPIN}<span class="grow small">${esc(f.name)}</span><span class="small muted">${s === "ok" ? "올라감" : fmtSize(f.size)}</span></div>`; }).join("")}${files.length > 30 ? `<div class="small muted">외 ${files.length - 30}개</div>` : ""}</div>${msg ? `<div class="small muted up-msg">${esc(msg)}</div>` : ""}`; };
  const row = (name, m) => { msg = `${name} · ${m}`; paint(); return box.innerHTML; };
  const okf = (fs) => { fs.forEach((f) => st.set(f, "ok")); msg = ""; paint(); };
  paint();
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
    done.logs.push(...up); okf([f]); if (!up.some((l) => !l.duplicate)) continue; toast(`${f.name}: AutoSupport (${H.hostname || "-"} · ${H.model || "-"} · ${(at || "").replace("T", " ")})를 이 장비 로그로 보관했습니다.`, "ok");
  }
  if (logs.length) {
    box.innerHTML = row(logs.length > 3 ? `${logs[0].name} 외 ${logs.length - 1}개` : logs.map((f) => f.name).join(", "), "로그 분석 중…");
    const up = await sendLogs(logs, collectedAt, note); done.logs.push(...up); okf(logs);
    if (up.length && !up.some((l) => l.serial_check)) toastWarnings(up[0]);
    const nl = up.filter((l) => !l.duplicate && !l.etc).length, ne = up.filter((l) => !l.duplicate && l.etc).length;
    if (nl || ne) toast(`${[nl ? `로그 ${nl}개` : "", ne ? `기타 파일 ${ne}개` : ""].filter(Boolean).join(", ")}를 이 장비에 보관했습니다.`, "ok");
  }
  for (const f of perf) {
    box.innerHTML = row(f.name, "준비 중…");
    const r = await uploadPerf(eid, f, (msg) => { box.innerHTML = row(f.name, msg); });
    if (!r) continue; done.perf.push(r); okf([f]); toast(`${f.name}: ${r.status_label}${r.findings_count ? ` · 진단 ${r.findings_count}건` : ""}`, r.status === "done" ? "ok" : "");
  }
  const now = Date.now(); done.logs.forEach((l) => UPJ.ids.set(l.id, now));
  UPJ.eq[eid] = { at: now, n: files.length, names: files.length > 3 ? `${files[0].name} 외 ${files.length - 1}개` : files.map((f) => f.name).join(", ") };
  box.innerHTML = upDoneHtml(eid);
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
    ${(a.findings || []).length ? `<h3 style="margin-top:14px">진단 ${a.findings.length}건</h3>${a.findings.map((f) => `<div class="finding"><span class="sev ${f.severity}"></span><div><b class="small">${esc(f.title)}</b>${evLine(f)}<div class="small">→ ${esc(f.recommendation || "")}</div><div class="ev-acts">${evidenceHtml(f.evidence)}${guideHtml(f.guide)}</div></div></div>`).join("")}` : ""}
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
