/* MRS 화면 · QR (MRS 2.3.0, 사용자 2026-12-19 "핸드폰 카메라로 qr을 찍으면 파일을 보거나 다운로드… 스캔을 해서 올리면 해당 고객 점검 했던 해당일시를 인지하여 등록")
   ① #/qr/{코드}: 휴대폰 카메라로 종이의 QR 을 찍으면 열리는 화면. 로그인한 사람만(보고서 보기 권한) 그 점검 건의 파일을 보고 내려받습니다.
   ② 스캔 올리기(QR 자동 인식): 스캔·사진·PDF 에서 QR 을 읽어 고객·점검 건·점검일을 찾고, 확인 창에서 확인한 뒤 등록합니다.
      - QR 그림 읽기는 브라우저에서 무료 판독기 jsQR(Apache-2.0, assets/vendor/jsqr) 로 합니다. 윈도우 PC 크롬·엣지·휴대폰 모두 됩니다.
      - PDF 는 쪽마다 들어 있는 스캔 그림(JPEG·Flate)을 꺼내 읽습니다. 흑백 팩스식 압축(CCITT·JBIG2) PDF 는 못 읽고, 그때는 직접 고릅니다.
      - MRS 가 만든 PDF 는 문서 정보(MRS-QR)로도 찾습니다(서버). 마지막으로 파일 이름의 보고서 번호를 봅니다.
      - 기본 등록 종류는 '종이 서명본'(사용자 답 "서명본"). 지금 상태에서 안 되면(확정 전·이미 서명됨) 현장 점검표 스캔·고객 스캔 보관 중 되는 것으로 바뀌고, 확인 창에서 바꿀 수 있습니다.
      - 등록은 원래 길(종이 서명본·현장 점검표 스캔·고객 스캔)로 하므로 잠긴 보고서·서명·팀장 승인 규칙이 그대로 지켜집니다. */
"use strict";

let jsqrP = null;
function loadJsQR() {
  if (window.jsQR) return Promise.resolve(window.jsQR);
  return jsqrP = jsqrP || new Promise((ok, no) => { const s = document.createElement("script"); s.src = "assets/vendor/jsqr/jsQR.js?v=1.4.0"; s.onload = () => ok(window.jsQR); s.onerror = () => { jsqrP = null; no(new Error("QR 판독기를 불러오지 못했습니다.")); }; document.head.appendChild(s); });
}
const QR_RE = /MRS-SHEET-C\d+-\d{8}|MRS-\d{8}-\d{3,}(?:-R\d+)?/i;
// 그림 한 장(ImageBitmap·Image·Canvas)에서 QR 글 찾기: 통째로(긴 변 1600·2400) → 안 되면 원본 크기로 4등분해서
function qrFromBitmap(jsQR, bmp) {
  const W = bmp.width, H = bmp.height; if (!W || !H) return "";
  const cv = document.createElement("canvas"), cx = cv.getContext("2d", { willReadFrequently: true });
  const tryAt = (sx, sy, sw, sh, max) => {
    const k = Math.min(1, max / Math.max(sw, sh)); cv.width = Math.max(1, Math.round(sw * k)); cv.height = Math.max(1, Math.round(sh * k));
    cx.fillStyle = "#fff"; cx.fillRect(0, 0, cv.width, cv.height); cx.drawImage(bmp, sx, sy, sw, sh, 0, 0, cv.width, cv.height);
    const d = cx.getImageData(0, 0, cv.width, cv.height), r = jsQR(d.data, d.width, d.height, { inversionAttempts: "attemptBoth" });
    return r && QR_RE.test(r.data) ? r.data : "";
  };
  for (const mx of [1600, 2400, 1000]) { const t = tryAt(0, 0, W, H, mx); if (t) return t; }
  if (Math.max(W, H) > 1400) { // 큰 스캔: 4등분(겹치게) 해서 오른쪽 아래(서명란 QR 자리)부터
    const hw = Math.ceil(W * 0.6), hh = Math.ceil(H * 0.6);
    for (const [x, y] of [[W - hw, H - hh], [0, H - hh], [W - hw, 0], [0, 0]]) { const t = tryAt(x, y, hw, hh, 1800); if (t) return t; }
  }
  return "";
}
// PDF 안의 그림 꺼내기 (스캐너 PDF: 쪽마다 JPEG 한 장이 보통). 큰 그림부터 최대 8장
async function pdfImages(buf) {
  const u8 = new Uint8Array(buf), s = new TextDecoder("latin1").decode(u8), out = [];
  const re = /\/Subtype\s*\/Image/g; let m;
  while ((m = re.exec(s)) && out.length < 40) {
    const os = s.lastIndexOf(" obj", m.index); if (os < 0) continue;
    const st = s.indexOf("stream", m.index); if (st < 0) continue;
    const dict = s.slice(os, st); if (/endobj/.test(dict)) continue; // 다른 객체로 넘어감
    let p = st + 6; if (s[p] === "\r") p++; if (s[p] === "\n") p++;
    let len = 0; const lm = dict.match(/\/Length\s+(\d+)(\s+\d+\s+R)?/);
    if (lm && !lm[2]) len = +lm[1];
    else if (lm) { const rm = s.match(new RegExp("(?:^|[\\r\\n ])" + lm[1] + "\\s+0\\s+obj\\s*(\\d+)")); len = rm ? +rm[1] : 0; }
    if (!len || p + len > u8.length) { const e = s.indexOf("endstream", p); if (e < 0) continue; len = e - p; }
    const num = (k) => { const x = dict.match(new RegExp("/" + k + "\\s+(\\d+)")); return x ? +x[1] : 0; };
    out.push({ dict, data: u8.subarray(p, p + len), w: num("Width"), h: num("Height"), bpc: num("BitsPerComponent") || 8, pred: num("Predictor"), cols: num("Colors") });
  }
  return out.sort((a, b) => b.w * b.h - a.w * a.h).slice(0, 8);
}
async function inflate(data) { const ds = new DecompressionStream("deflate"); const r = new Response(new Blob([data]).stream().pipeThrough(ds)); return new Uint8Array(await r.arrayBuffer()); }
// PNG 예측(Predictor ≥ 10) 풀기
function unpredict(raw, rowLen, bpp) {
  const rows = Math.floor(raw.length / (rowLen + 1)), out = new Uint8Array(rows * rowLen);
  for (let y = 0; y < rows; y++) {
    const f = raw[y * (rowLen + 1)], src = y * (rowLen + 1) + 1, dst = y * rowLen;
    for (let x = 0; x < rowLen; x++) {
      const a = x >= bpp ? out[dst + x - bpp] : 0, b = y ? out[dst - rowLen + x] : 0, c = x >= bpp && y ? out[dst - rowLen + x - bpp] : 0; let v = raw[src + x];
      if (f === 1) v += a; else if (f === 2) v += b; else if (f === 3) v += (a + b) >> 1;
      else if (f === 4) { const pp = a + b - c, pa = Math.abs(pp - a), pb = Math.abs(pp - b), pc = Math.abs(pp - c); v += pa <= pb && pa <= pc ? a : pb <= pc ? b : c; }
      out[dst + x] = v & 255;
    }
  }
  return out;
}
async function pdfImageBitmap(im) {
  if (/\/DCTDecode/.test(im.dict)) return createImageBitmap(new Blob([im.data], { type: "image/jpeg" }));
  if (!/\/FlateDecode/.test(im.dict) || /\/(CCITTFaxDecode|JBIG2Decode|JPXDecode)/.test(im.dict) || !im.w || !im.h || typeof DecompressionStream === "undefined") return null;
  let raw = await inflate(im.data);
  const comps = im.cols || Math.max(1, Math.round(raw.length / (im.w * im.h * (im.bpc / 8)))) , rowLen = Math.ceil(im.w * comps * im.bpc / 8);
  if (im.pred >= 10) raw = unpredict(raw, rowLen, Math.max(1, Math.ceil(comps * im.bpc / 8)));
  const img = new ImageData(im.w, im.h), px = img.data;
  for (let y = 0; y < im.h; y++) for (let x = 0; x < im.w; x++) {
    const o = (y * im.w + x) * 4; let r, g, b;
    if (im.bpc === 1) { const bit = (raw[y * rowLen + (x >> 3)] >> (7 - (x & 7))) & 1; r = g = b = /\/Decode\s*\[\s*1\s+0/.test(im.dict) ? (bit ? 0 : 255) : (bit ? 255 : 0); }
    else if (comps >= 3) { const i = y * rowLen + x * comps; r = raw[i]; g = raw[i + 1]; b = raw[i + 2]; }
    else { r = g = b = raw[y * rowLen + x * comps]; }
    px[o] = r; px[o + 1] = g; px[o + 2] = b; px[o + 3] = 255;
  }
  return createImageBitmap(img);
}
/* 파일에서 QR 글 읽기 → { text, how } (못 읽으면 text = "") */
async function qrDecodeFile(file) {
  try {
    const jsQR = await loadJsQR();
    if (/^image\//.test(file.type) || /\.(jpe?g|png)$/i.test(file.name)) {
      const bmp = await createImageBitmap(file, { imageOrientation: "from-image" }).catch(() => createImageBitmap(file));
      return { text: qrFromBitmap(jsQR, bmp), how: "qr" };
    }
    if (/pdf$/i.test(file.type) || /\.pdf$/i.test(file.name)) {
      const buf = await file.arrayBuffer(), head = new TextDecoder("latin1").decode(new Uint8Array(buf).subarray(Math.max(0, buf.byteLength - 4096)));
      const kw = head.match(/\/Keywords \(MRS-QR ([^)\s]+)\)/); if (kw && QR_RE.test(kw[1])) return { text: kw[1], how: "pdf" };
      for (const im of await pdfImages(buf)) { try { const bmp = await pdfImageBitmap(im); if (!bmp) continue; const t = qrFromBitmap(jsQR, bmp); if (t) return { text: t, how: "qr" }; } catch (_) {} }
    }
  } catch (_) {}
  return { text: "", how: "" };
}
const QR_SRC = { qr: "스캔 속 QR", pdf: "PDF 안 MRS 표시", name: "파일 이름의 보고서 번호" };
const QR_GO = { sign: "종이 서명본으로 올리기", sheet: "현장 점검표 스캔으로 등록", cust: "고객 스캔 파일로 보관" };
/* 스캔 한 개 등록: QR 읽기 → 서버 확인 → 확인 창 → 등록. 못 읽으면 고객·점검 건 고르기 */
async function scanRegister(file) {
  toast("스캔에서 QR 을 읽는 중입니다…");
  const q = await qrDecodeFile(file);
  const fd = new FormData(); fd.append("qr", q.text || ""); fd.append("name", file.name);
  if (!q.text && /\.pdf$/i.test(file.name) && file.size <= 30 * 1048576) fd.append("file", file); // 브라우저가 못 읽은 PDF 는 서버도 한 번 봄
  const x = await api("scan/identify", { method: "POST", form: fd });
  if (!x.found) { if (x.error) toast(`QR(${x.code})은 읽었지만 ${x.error}`, "err"); return scanPick(file, x.error ? "" : "스캔에서 QR·보고서 번호를 찾지 못했습니다."); }
  scanConfirm(file, x);
}
function scanOptsHtml(o, name) {
  return `<div class="sheet-eqs">${o.options.map((p) => `<label class="file-row${p.ok ? "" : " muted"}"><input type="radio" name="${name}" value="${p.key}" ${p.key === o.default ? "checked" : ""} ${p.ok ? "" : "disabled"}><span class="grow"><b>${esc(p.label)}</b>${p.why ? `<div class="small muted">${esc(p.why)}</div>` : ""}</span></label>`).join("")}</div>`;
}
function scanConfirm(file, x) {
  const R = x.report, rows = (x.reports || []);
  const repLine = (r) => `<b>${esc(r.title)}</b><div class="small muted mono">${esc(r.report_no)} · ${esc(r.type_label)} · 점검일 ${esc(r.inspection_date || "-")} · ${esc(r.status_label)}${r.sign_status === "done" ? " · 서명 완료" : r.sign_required ? " · 서명 대기" : ""}</div>`;
  const m = modal(`<h3>📎 스캔 등록 확인</h3>
    <div class="ok-box" style="margin-bottom:10px">${esc(QR_SRC[x.source] || "QR")}에서 찾았습니다. 맞는지 확인한 뒤 등록하세요.</div>
    <table class="tbl kv"><tbody>
      <tr><th>파일</th><td>📎 ${esc(file.name)} <span class="small muted">${fmtBytes(file.size)}</span></td></tr>
      <tr><th>고객</th><td><b>${esc(x.customer.name)}</b>${x.customer.address ? `<div class="small muted">${esc(x.customer.address)}</div>` : ""}</td></tr>
      ${x.kind === "sheet" ? `<tr><th>점검표 출력일</th><td>${esc(x.date)} <span class="small muted">(고객 기준 현장 점검표 · 이 날 출력한 종이)</span></td></tr>` : ""}
      ${R ? `<tr><th>점검 건</th><td>${repLine(R)}</td></tr><tr><th>점검일</th><td><b>${esc(R.inspection_date || "-")}</b></td></tr>` : ""}
    </tbody></table>
    ${!R && rows.length ? `<label class="f">어느 점검 건인가요? <span class="small muted">${x.same_day ? "같은 날 점검 건이 여러 개입니다" : "같은 날 점검 건이 없어 가까운 날 점검 건을 보여 드립니다"}</span></label>
      <div class="sheet-eqs">${rows.map((r) => `<label class="file-row"><input type="radio" name="sc-r" value="${r.id}"><span class="grow">${repLine(r)}</span></label>`).join("")}
      <label class="file-row"><input type="radio" name="sc-r" value="0" checked><span class="grow"><b>점검 건에 붙이지 않고 고객 스캔 파일로 보관</b></span></label></div>` : ""}
    ${!R && !rows.length ? '<p class="small muted">이 고객의 가까운 날 점검 건이 없습니다. 고객 스캔 파일로 보관하고, 점검 건을 만든 뒤 고객 화면 [스캔 파일]에서 연결하세요.</p>' : ""}
    <label class="f">어떻게 등록할까요?</label><div id="sc-opts">${scanOptsHtml(x, "sc-k")}</div>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn ghost" id="sc-other">다른 점검 건 고르기</button><button class="btn primary" id="sc-go">등록</button></div>`, "wide");
  const curRep = () => R || (rows.find((r) => String(r.id) === ($("[name=sc-r]:checked", m) || {}).value) || null);
  const sync = () => { const r = curRep(); const o = r ? (x.report_opts?.[String(r.id)] || x) : { options: [{ key: "cust", label: "고객 스캔 파일로만 보관", ok: can("report.edit"), why: can("report.edit") ? "" : "보고서 작성 권한이 없습니다." }], default: can("report.edit") ? "cust" : "" };
    if (!R) $("#sc-opts", m).innerHTML = scanOptsHtml(o, "sc-k"); const k = ($("[name=sc-k]:checked", m) || {}).value; $("#sc-go", m).textContent = QR_GO[k] || "등록"; $("#sc-go", m).disabled = !k; };
  $$("[name=sc-r]", m).forEach((r) => r.onchange = sync); m.addEventListener("change", (e) => { if (e.target.name === "sc-k") sync(); }); sync();
  $("#sc-other", m).onclick = () => { m.remove(); scanPick(file, ""); };
  $("#sc-go", m).onclick = (e) => busy(e.target, async () => { const k = ($("[name=sc-k]:checked", m) || {}).value; if (!k) throw new Error("등록 방법을 고르세요."); await scanDo(file, k, curRep(), x.customer, x.kind === "sheet" ? x.date : (R?.inspection_date || "")); m.remove(); });
}
async function scanDo(file, k, rep, cust, date) {
  if (k === "sign") { // 서명하신 분 이름을 받는 원래 창(종이 서명본 올리기)으로: 서명·승인·발송 규칙 그대로
    S.pendingScan = { id: +rep.id, file }; const h = "#/report/" + rep.id; if (location.hash === h) route(); else location.hash = h; return;
  }
  const fd = new FormData(); fd.append("file", file);
  if (k === "sheet") { await api(`reports/${rep.id}/sheet-scan`, { method: "POST", form: fd }); toast(`${rep.report_no} 점검 건에 현장 점검표 스캔을 붙였습니다.`, "ok"); const h = "#/report/" + rep.id; if (location.hash === h) route(); else location.hash = h; return; }
  fd.append("note", "현장 점검표" + (date ? " · " + date : "")); await api(`customers/${cust.id}/scans`, { method: "POST", form: fd });
  toast(`${cust.name} 고객 스캔 파일에 보관했습니다. 고객 화면 [스캔 파일]에서 점검 건에 연결할 수 있습니다.`, "ok");
}
/* QR 을 못 읽었을 때: 고객 → 점검 건 고르기 (예전처럼 직접) */
async function scanPick(file, msg) {
  const cs = await api("customers?scope=all").catch(() => []); const list = (Array.isArray(cs) ? cs : cs.items || cs.customers || []).filter((c) => !c.ended);
  const m = modal(`<h3>📎 어느 고객 · 점검 건의 스캔인가요?</h3>${msg ? `<div class="hint-box" style="margin-bottom:8px">${I.warn}<span>${esc(msg)} 직접 골라 주세요. 흐리거나 QR 이 가려진 스캔, 흑백 팩스식 PDF 는 읽지 못할 수 있습니다.</span></div>` : ""}
    <div class="file-row"><span class="grow">📎 <b>${esc(file.name)}</b> <span class="small muted">${fmtBytes(file.size)}</span></span></div>
    <label class="f" for="sp-c">고객</label><select id="sp-c"><option value="">고객을 고르세요…</option>${list.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join("")}</select>
    <div id="sp-r"></div>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sp-go" disabled>등록</button></div>`, "wide");
  let reps = [], cur = null;
  const draw = () => { const r = reps.find((x) => String(x.id) === ($("[name=sp-r]:checked", m) || {}).value);
    $("#sp-k", m).innerHTML = r ? scanOptsHtml(qrOptsLocal(r), "sp-kk") : scanOptsHtml({ options: [{ key: "cust", label: "고객 스캔 파일로만 보관", ok: can("report.edit"), why: "" }], default: "cust" }, "sp-kk");
    const k = ($("[name=sp-kk]:checked", m) || {}).value; $("#sp-go", m).disabled = !k; $("#sp-go", m).textContent = QR_GO[k] || "등록"; };
  $("#sp-c", m).onchange = async (e) => {
    const cid = e.target.value; $("#sp-r", m).innerHTML = ""; $("#sp-go", m).disabled = true; if (!cid) return;
    const d = await api(`reports?customer_id=${cid}&period=all`).catch(() => null); reps = ((d && (d.items || d.reports)) || (Array.isArray(d) ? d : [])).slice(0, 30); cur = list.find((c) => String(c.id) === cid);
    $("#sp-r", m).innerHTML = `<label class="f">점검 건</label><div class="sheet-eqs">${reps.map((r) => `<label class="file-row"><input type="radio" name="sp-r" value="${r.id}"><span class="grow"><b>${esc(r.title)}</b><div class="small muted mono">${esc(r.report_no)} · 점검일 ${esc(r.inspection_date || "-")} · ${esc(r.status_label || "")}</div></span></label>`).join("")}<label class="file-row"><input type="radio" name="sp-r" value="0" checked><span class="grow"><b>점검 건에 붙이지 않고 고객 스캔 파일로 보관</b></span></label></div><label class="f">어떻게 등록할까요?</label><div id="sp-k"></div>`;
    $$("[name=sp-r]", m).forEach((x) => x.onchange = draw); m.addEventListener("change", (ev) => { if (ev.target.name === "sp-kk") draw(); }); draw();
  };
  $("#sp-go", m).onclick = (e) => busy(e.target, async () => { const k = ($("[name=sp-kk]:checked", m) || {}).value, r = reps.find((x) => String(x.id) === ($("[name=sp-r]:checked", m) || {}).value);
    if (!k || !cur) throw new Error("고객과 등록 방법을 고르세요."); await scanDo(file, k, r ? { id: r.id, report_no: r.report_no } : null, cur, r?.inspection_date || ""); m.remove(); });
}
// 목록 줄만으로 판단하는 등록 가능 여부 (서버가 다시 확인합니다)
function qrOptsLocal(r) {
  const signOk = can("report.send") && ["completed", "sent"].includes(r.status) && r.sign_status !== "done", sheetOk = can("report.edit") && !["completed", "sent"].includes(r.status) && r.sign_status !== "done";
  const o = [{ key: "sign", label: "종이 서명본", ok: signOk, why: signOk ? "" : r.sign_status === "done" ? "이미 고객 서명을 받은 보고서입니다." : "아직 최종 확정 전입니다." },
    { key: "sheet", label: "현장 점검표 스캔", ok: sheetOk, why: sheetOk ? "" : "최종 확정한 보고서에는 붙일 수 없습니다 (정정본으로만)." },
    { key: "cust", label: "고객 스캔 파일로만 보관", ok: can("report.edit"), why: "" }];
  return { options: o, default: (o.find((x) => x.ok) || {}).key || "" };
}
/* 보고서 화면에서 올릴 때: QR 이 다른 보고서를 가리키면 한 번 묻습니다 (읽지 못하면 그냥 올림) */
async function qrMismatchOk(file, R) {
  const q = await qrDecodeFile(file); const mm = q.text.match(QR_RE); if (!mm) return true;
  const code = mm[0].toUpperCase(); if (/^MRS-SHEET-C(\d+)-/.test(code)) return +code.match(/C(\d+)-/)[1] === +R.customer_id || await confirmBox(`이 스캔의 QR 은 다른 고객의 현장 점검표(${code})입니다. 그래도 이 보고서에 올릴까요?`, "그래도 올리기");
  return code.replace(/-R\d+$/, "") === String(R.report_no).replace(/-R\d+$/, "") || await confirmBox(`이 스캔의 QR 은 다른 보고서(${code})입니다. 이 보고서는 ${R.report_no} 입니다. 그래도 올릴까요?`, "그래도 올리기");
}

/* ① 휴대폰으로 QR 을 찍으면 열리는 화면 (#/qr/코드). 로그인은 화면 틀이 먼저 요구합니다 */
async function pageQr(v, code) {
  const x = await api("qr/" + encodeURIComponent(code || ""));
  const ico = (f) => `<span class="file-ico ${f.format}" aria-hidden="true">${f.format === "pptx" ? "PPT" : f.format === "xlsx" ? "XLS" : f.format === "pdf" ? "PDF" : f.format === "docx" ? "DOC" : "IMG"}</span>`;
  const R = x.report;
  v.innerHTML = `<div class="qr-page">
    <div class="card"><div class="small muted">QR 로 연 점검 건 · <span class="mono">${esc(x.code)}</span></div>
      <h2 style="margin:6px 0 2px">${esc(x.customer.name)}</h2>${x.customer.address ? `<div class="small muted">${esc(x.customer.address)}</div>` : ""}
      ${R ? `<div class="qr-kv"><div><span>점검 건</span><b>${esc(R.title)}</b></div><div><span>보고서 번호</span><b class="mono">${esc(R.report_no)}</b></div><div><span>종류</span><b>${esc(R.type_label)}</b></div><div><span>점검일</span><b>${esc(R.inspection_date || "-")}</b></div><div><span>상태</span><b>${esc(R.status_label)}${R.sign_status === "done" ? " · 서명 완료" : R.sign_required ? " · 서명 대기" : ""}</b></div></div>
        <div class="row" style="margin-top:10px"><a class="btn" href="#/report/${R.id}">점검 건 화면 열기</a></div>` : `<div class="qr-kv"><div><span>점검표 출력일</span><b>${esc(x.date)}</b></div></div>`}
    </div>
    ${R ? `<div class="card"><h3 style="margin:0 0 8px">파일 ${x.files.length}개</h3>${x.files.length ? `<div class="qr-files">${x.files.map((f) => `<div class="qr-file">${ico(f)}<div class="grow"><b>${esc(f.kind_label)}</b><div class="small muted">${esc(f.filename)} · ${fmtBytes(f.size)} · ${dt(f.at)}</div></div>
        ${f.viewable ? `<a class="btn sm" href="${apiUrl(`reports/${R.id}/files/${f.id}`)}&view=1" target="_blank" rel="noopener">보기</a>` : ""}<a class="btn sm primary" href="${apiUrl(`reports/${R.id}/files/${f.id}`)}" download>내려받기</a></div>`).join("")}</div>`
        : '<p class="muted small" style="margin:0">아직 만든 파일이 없습니다. 최종 확정하면 PPT·엑셀·PDF 가 여기에 생깁니다.</p>'}</div>`
      : `<div class="card"><h3 style="margin:0 0 8px">${x.same_day ? "이 날의 점검 건" : "가까운 날 점검 건"}</h3>${x.reports.length ? x.reports.map((r) => `<a class="qr-file" href="#/qr/${encodeURIComponent(r.report_no)}"><div class="grow"><b>${esc(r.title)}</b><div class="small muted mono">${esc(r.report_no)} · 점검일 ${esc(r.inspection_date || "-")} · ${esc(r.status_label)}</div></div><span class="go">열기 →</span></a>`).join("") : '<p class="muted small" style="margin:0">이 고객의 가까운 날 점검 건이 없습니다.</p>'}</div>`}
  </div>`;
}
