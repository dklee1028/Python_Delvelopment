/* NetApp AutoSupport(body.7z) 를 브라우저 안의 7-Zip(WASM)으로 풀어, 점검에 쓰는 파일만 한 개의 텍스트로 묶습니다.
   서버(PHP 호스팅)는 7z 를 풀 수 없어서 이렇게 하고, 묶은 텍스트를 그 장비의 로그로 올립니다.
   - 헤더(X-HEADER-DATA): 호스트·시리얼·모델·ONTAP 버전·생성 시각
   - SYSCONFIG-A / SYSCONFIG-R 등 *.txt: SP·어댑터·디스크 펌웨어, RAID·Spare·고장 디스크
   - EMS-LOG-FILE: 우선순위 0~3(EMERGENCY·ALERT·ERROR) 이벤트만 한 줄씩
   X-HEADER-DATA.TXT 가 없으면 AutoSupport 가 아니라고 알려 주고(isAsup=false) 성능 아카이브로 처리하게 합니다. */
importScripts("vendor/7z/7zz.umd.js");
let SZ = null; let OUT = [];
async function sevenZip() {
  if (!SZ) SZ = await SevenZip({ locateFile: (p) => "vendor/7z/" + p, print: (s) => OUT.push(s), printErr: () => {} });
  return SZ;
}
const post = (type, x) => self.postMessage({ type, ...x });
const dec = new TextDecoder("utf-8", { fatal: false });
const PER_FILE = 400 * 1024, TOTAL = 4 * 1024 * 1024;
function walk(fs, dir, out) {
  for (const n of fs.readdir(dir)) {
    if (n === "." || n === "..") continue;
    const p = dir + "/" + n, st = fs.stat(p);
    if (fs.isDir(st.mode)) walk(fs, p, out); else out.push({ path: p, name: n, size: st.size });
  }
  return out;
}
const EMS_SEV = { 0: "EMERGENCY", 1: "ALERT", 2: "ERROR", 3: "ERROR" };
function emsLines(xml) {
  const out = []; const re = /<LR\s([^>]*)>\s*<([\w.\-]+)([\s\S]*?)<\/LR>/g; let m;
  while ((m = re.exec(xml)) && out.length < 3000) {
    const a = m[1], p = +((a.match(/\bp="(\d)"/) || [])[1] ?? 9); if (!(p in EMS_SEV)) continue;
    const d = (a.match(/\bd="([^"]*)"/) || [])[1] || "", n = (a.match(/\bn="([^"]*)"/) || [])[1] || "";
    const ev = m[2].replace(/_\d+$/, ""), attrs = m[3].replace(/\/?>\s*$/, "").replace(/\s+/g, " ").trim().slice(0, 200);
    out.push(`${d} [${n}] ${EMS_SEV[p]} ${ev}: ${attrs}`);
  }
  return out;
}
function header(t) {
  const h = {}; t.split(/\r?\n/).forEach((l) => { const m = l.match(/^X-Netapp-asup-([\w-]+):\s*(.*)$/i); if (m) h[m[1].toLowerCase()] = m[2].trim(); });
  return { hostname: h["hostname"] || "", serial: h["serial-num"] || "", model: h["model-name"] || "", os: h["os-version"] || "", generated: h["generated-on"] || "",
    subject: h["subject"] || "", cluster: h["cluster-name"] || "", partner: h["partner-hostname"] || "", type: h["payload-type"] || "" };
}
self.onmessage = async (ev) => {
  const { file } = ev.data;
  try {
    post("progress", { stage: "7-Zip 준비" });
    const sz = await sevenZip(); const fs = sz.FS;
    const root = "/s" + Date.now(); fs.mkdir(root); fs.mkdir(root + "/o");
    const arc = root + "/a.7z"; fs.writeFile(arc, new Uint8Array(await file.arrayBuffer()));
    OUT = []; try { sz.callMain(["l", "-ba", arc]); } catch (e) {} // 먼저 목록만 보고 AutoSupport 인지 판단 (성능 아카이브는 풀지 않음)
    if (!OUT.some((l) => /(^|[\/\s])X-HEADER-DATA\.TXT\s*$/i.test(l))) { try { fs.unlink(arc); } catch (e) {} post("done", { isAsup: false }); return; }
    post("progress", { stage: "압축 푸는 중" });
    try { sz.callMain(["x", "-y", "-bso0", "-bsp0", "-o" + root + "/o", arc]); } catch (e) { /* 일부 손상돼도 계속 */ }
    try { fs.unlink(arc); } catch (e) {}
    const list = walk(fs, root + "/o", []);
    const hf = list.find((f) => /^X-HEADER-DATA\.TXT$/i.test(f.name));
    if (!hf) { post("done", { isAsup: false }); return; }
    const read = (f, cap = PER_FILE) => { const b = fs.readFile(f.path); return dec.decode(b.length > cap ? b.subarray(b.length - cap) : b); };
    const gunzip = (f) => { const o = root + "/g" + Math.random().toString(36).slice(2); fs.mkdir(o); try { sz.callMain(["x", "-y", "-bso0", "-bsp0", "-o" + o, f.path]); } catch (e) {} const g = walk(fs, o, [])[0]; return g ? dec.decode(fs.readFile(g.path)) : ""; };
    const head = read(hf); const H = header(head);
    const parts = [`MRS-ASUP-BUNDLE 1 (${file.name})`, head.trim()]; let total = 0; const used = [];
    const add = (name, text) => { if (!text.trim() || total > TOTAL) return; const t = text.length > PER_FILE ? text.slice(-PER_FILE) : text; total += t.length; used.push(name); parts.push(`===== ASUP FILE: ${name} =====`, t.trimEnd()); };
    const pri = (n) => /^SYSCONFIG-A/i.test(n) ? 0 : /^SYSCONFIG-R/i.test(n) ? 1 : /^SYSTEM-SERIAL/i.test(n) ? 2 : 5;
    const txt = list.filter((f) => /\.txt$/i.test(f.name) && !/^X-HEADER-DATA/i.test(f.name) && !/^sp-/i.test(f.name)).sort((a, b) => pri(a.name) - pri(b.name) || a.size - b.size);
    for (const f of txt) { post("progress", { stage: f.name }); add(f.name, read(f)); }
    const ems = list.find((f) => /^EMS-LOG-FILE(\.gz)?$/i.test(f.name));
    if (ems) { post("progress", { stage: "EMS 이벤트" }); const l = emsLines(/\.gz$/i.test(ems.name) ? gunzip(ems) : read(ems, 8 * 1024 * 1024)); add("EMS-LOG-FILE (EMERGENCY·ALERT·ERROR)", l.join("\n") || "(EMERGENCY/ALERT/ERROR 이벤트 없음)"); }
    post("done", { isAsup: true, header: H, files: used, total: list.length, text: parts.join("\n") + "\n" });
  } catch (e) {
    post("error", { message: (e && e.message) || String(e) });
  }
};
