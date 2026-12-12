/* MRS 화면 · 고객 전용 양식(AI 재현 양식) 등록과 편집
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 고객 전용 양식 ─────────────────────────
// ───────────────────────── 고객 전용 양식 (AI 재현 양식) ─────────────────────────
const FORM_ACCENT = { blue: "#4A7FB0", navy: "#2F4A66", teal: "#3E8A8A", green: "#5A9A7B", plum: "#7A5C8E", slate: "#5F6B7A" };
const FORM_SEC = { heading: "큰 제목", kv: "이름-값 표", table: "표", visual: "육안 점검", findings: "진단 결과", health: "종합 판정·장비 헬스", aggr: "Aggregate 현황 (로그)", volumes: "볼륨 현황 (로그)", disks: "디스크 구성 (로그)", steps: "작업 절차", text: "글 상자", signature: "확인·서명", spacer: "빈 여백", page_break: "다음 장으로", eq_start: "장비별 반복 시작", eq_end: "장비별 반복 끝", cover: "표지" };
const FORM_STEPS = [["analyze", "원본 구조 분석", "쪽·표·칸을 하나씩 읽고, 로그로 채울 칸과 작성 때 입력할 칸을 나눕니다"], ["build", "양식 설계 만들기", "분석한 구조대로 MRS 양식을 만듭니다"], ["verify", "원본과 대조·보완", "원본과 쪽마다 견주어 빠진 칸·잘못 연결된 칸을 고칩니다"]];
/* 깊은 AI 분석을 단계별로 돌리며 진행 상황을 보여 줍니다. 끝나면 마지막 양식(f)을 돌려줍니다 */
async function formDeepRun(id, hint, box) {
  const st = {}; let f = null;
  const show = (cur, err) => { box.innerHTML = `<div class="fdeep">${FORM_STEPS.map(([k, t, d], i) => `<div class="fd-step ${st[k] || ""}"><i>${st[k] === "done" ? "✓" : st[k] === "run" ? '<span class="spin"></span>' : i + 1}</i><div><b>${t}</b><div class="small muted">${st[k] === "run" ? d + " (단계마다 1~4분)" : st[k] === "err" ? esc(err) : st[k] === "done" && f?.deep?.steps?.[k] ? esc(f.deep.steps[k].model + " · " + f.deep.steps[k].at) : d}</div></div></div>`).join("")}</div>`; };
  for (const [k] of FORM_STEPS) {
    st[k] = "run"; show();
    try { f = await api(`forms/${id}/ai-deep`, { method: "POST", body: { step: k, hint } }); st[k] = "done"; show(); }
    catch (e) { st[k] = "err"; show(k, e.message); throw e; }
  }
  return f;
}
/* AI 가 원본을 분석한 결과: 칸마다 어디서 채우는지 */
function formDeepView(f) {
  const A = f.deep?.analysis; if (!A) return "";
  const L = f.src_labels || {}, cls = { log: "normal", report: "sent", input: "warning", rows: "warning", visual: "review", ai: "sent", fixed: "gray", sign: "gray", company: "gray" };
  const chip = (x) => `<span class="chip ${cls[x.source] || "gray"}">${esc(L[x.source] || x.source)}</span>${x.scope === "eq" ? ' <span class="chip gray">장비별</span>' : ""}`;
  const cnt = (k) => A.fields.filter((x) => x.source === k).length + A.tables.filter((x) => x.source === k).length;
  const notes = Object.entries(f.deep.steps || {}).flatMap(([k, v]) => [...(v.changes || []).map((x) => "✓ " + x), ...(v.not_done || []).map((x) => "△ " + x)]);
  return `<div class="fsec fdeep-view"><div class="row"><b>✦ AI 원본 분석</b><span class="small muted">${esc(A.doc_kind)}${A.customer ? " · 고객 " + esc(A.customer) : ""}${A.submitter ? " · 제출 " + esc(A.submitter) : ""}</span></div>
    <p class="small" style="margin:2px 0">${esc(A.summary)}</p>
    <div class="row" style="gap:6px;flex-wrap:wrap">${["log", "report", "input", "rows", "visual", "ai"].filter(cnt).map((k) => `<span class="chip ${cls[k]}">${esc(L[k])} ${cnt(k)}</span>`).join("")}${A.repeat.exists ? `<span class="chip gray">장비마다 반복: ${esc(A.repeat.pages || A.repeat.unit)}</span>` : ""}</div>
    <details><summary class="small">쪽별 구성 (${A.pages.length}쪽)</summary><table class="t" style="margin-top:6px"><tbody>${A.pages.map((p) => `<tr><td class="small" style="white-space:nowrap">${p.no}쪽</td><td class="small"><b>${esc(p.role)}</b></td><td class="small muted">${p.items.map(esc).join(" · ")}</td></tr>`).join("")}</tbody></table></details>
    <details><summary class="small">칸별 채우는 방법 (칸 ${A.fields.length}개 · 표 ${A.tables.length}개)</summary><div style="overflow:auto;max-height:420px"><table class="t" style="margin-top:6px"><thead><tr><th>쪽</th><th>위치</th><th>칸</th><th>원본 예시</th><th>채우는 방법</th><th>이유</th></tr></thead><tbody>
      ${A.fields.map((x) => `<tr><td class="small">${x.page || ""}</td><td class="small muted">${esc(x.section)}</td><td class="small"><b>${esc(x.label)}</b></td><td class="small muted">${esc(x.example)}</td><td class="small" style="white-space:nowrap">${chip(x)}</td><td class="small muted">${esc(x.why)}</td></tr>`).join("")}
      ${A.tables.map((x) => `<tr><td class="small">${x.page || ""}</td><td class="small muted">표</td><td class="small"><b>${esc(x.title)}</b></td><td class="small muted">${esc(x.columns.join(" | "))}</td><td class="small" style="white-space:nowrap">${chip(x)}</td><td class="small muted">${esc(x.why)}</td></tr>`).join("")}</tbody></table></div></details>
    ${notes.length || A.cautions.length ? `<details><summary class="small">AI 가 남긴 말 (${notes.length + A.cautions.length})</summary><div class="small" style="margin-top:6px">${[...notes, ...A.cautions.map((x) => "※ " + x)].map(esc).join("<br>")}</div></details>` : ""}</div>`;
}
const formTypeLabel = (t) => t ? (S.catalog.report_types[t] || t) : "모든 보고서";
/* 양식 첫 장 모양을 작은 그림으로 (설계만 보고 그립니다. 값은 {{치환자}} 대신 예시 글자) */
/* 양식 그림: 원본 모양 그대로 쓰는 양식은 원본 모양(PDF·스캔·사진은 쪽 그림, PPT·엑셀·워드는 원본 표시), 아니면 MRS 설계 그림 (2026-12-11 "그대로 만든거냐") */
function formPic(f, w = 200) {
  const o = f && f.orig, h = Math.round(w * 1.414);
  if (o && o.kind === "lf") return `<div class="fth fth-orig" style="width:${w}px;height:${h}px" title="원본 모양 그대로 (빈 양식)"><img src="${apiUrl(`forms/${f.id}/page`)}&n=1&v=${encodeURIComponent(f.updated_at || "")}" alt="" loading="lazy"></div>`;
  if (o && o.kind === "office") return `<div class="fth std fth-orig" style="width:${w}px;height:${h}px"><span>${esc(o.ext.toUpperCase())} 원본<br><small>올린 파일 모양 그대로</small></span></div>`;
  return formThumb(f.spec, w);
}
function formThumb(spec, w = 200) {
  const acc = FORM_ACCENT[spec.accent] || FORM_ACCENT.blue, k = w / 400;
  const ph = (s) => esc(String(s || "").replace(/\{\{\s*([\w.]+)\s*\}\}/g, (_, x) => ({ customer_name: "예시 고객사", inspection_date: "2026-11-30", report_no: "MRS-001" }[x] || "····")));
  const cells = (n, head) => `<div class="fr${head ? " h" : ""}">${"<i></i>".repeat(Math.max(1, Math.min(n, 8)))}</div>`;
  const ttl = (s) => s.title ? `<div class="fs" style="border-color:${acc}">${ph(s.title)}</div>` : "";
  const body = (spec.sections || []).map((s) => {
    if (s.type === "heading") return `<div class="fhd" style="color:${acc};border-color:${acc}">${ph(s.text)}</div>`;
    if (s.type === "kv") return ttl(s) + `<div class="ftb">${s.rows.slice(0, 6).reduce((a, r, i) => (s.cols === 2 ? (i % 2 ? a : a.concat([[r, s.rows[i + 1]]])) : a.concat([[r]])), []).map((p) => `<div class="fr kv">${p.map((r) => r ? `<b>${ph(r[0])}</b><i>${ph(r[1])}</i>` : "<b></b><i></i>").join("")}</div>`).join("")}</div>`;
    if (s.type === "table") return ttl(s) + `<div class="ftb">${s.columns.length ? `<div class="fr h">${s.columns.slice(0, 8).map((c) => `<i>${ph(c)}</i>`).join("")}</div>` : ""}${[...(s.rows || []).slice(0, 3).map((r) => `<div class="fr">${r.slice(0, 8).map((c) => `<i>${ph(c)}</i>`).join("")}</div>`), ...(s.repeat ? [cells(s.columns.length || (s.row || []).length), cells(s.columns.length || (s.row || []).length)] : [])].join("")}</div>`;
    if (s.type === "visual") return ttl(s) + `<div class="ftb"><div class="fr h"><i>점검 항목</i><i>System 1</i><i>System 2</i></div>${(s.items || Object.keys(S.formHelp?.visual || {}).slice(0, 12)).slice(0, 6).map((x) => `<div class="fr"><i>${esc((s.labels || {})[x] || (S.formHelp?.visual || {})[x] || x)}</i><i class="ok">정상</i><i class="ok">정상</i></div>`).join("")}</div>`;
    if (s.type === "findings") return ttl(s) + `<div class="ftb"><div class="fr h">${(s.columns || ["장비", "등급", "구분", "진단 내용", "권고 조치"]).map((c) => `<i>${esc(c)}</i>`).join("")}</div>${cells(5)}</div>`;
    if (s.type === "text") return ttl(s) + `<div class="ftx" style="border-color:${acc}"><span></span><span></span><span style="width:60%"></span></div>`;
    if (s.type === "signature") return ttl(s) + `<div class="ftb"><div class="fr kv"><b>${esc((s.labels || {}).company || "회사명")}</b><i>${esc(spec.company?.name || "DATANEX")}</i><b>${esc((s.labels || {}).contact || "연락처")}</b><i></i></div><div class="fr kv"><b>${esc((s.labels || {}).engineer || "점검자")}</b><i>${s.engineer_sign ? '<span class="fsign">✍ 서명</span>' : "(서명)"}</i><b>${esc((s.labels || {}).customer || "고객 확인")}</b><i style="text-align:right">(서명)</i></div></div>`;
    if (s.type === "page_break") return '<div class="fpb"></div>';
    if (s.type === "spacer") return `<div style="height:${Math.round(Math.min(s.size || 1, 30) * 12)}px"></div>`;
    if (s.type === "cover") return `<div class="fcover"><b>${ph(s.title || spec.title)}</b><span style="color:${acc}">[예시 고객사]</span>${(s.lines || []).map((l) => `<small>${ph(l)}</small>`).join("")}<em>${esc(spec.company?.name || "DATANEX")}</em></div><div class="fpb"></div>`;
    if (s.type === "eq_start") return `<div class="fpb"></div><div class="feq" style="color:${acc};border-color:${acc}">▼ 장비마다 반복${s.title ? " · " + ph(s.title) : ""}</div>`;
    if (s.type === "eq_end") return `<div class="feq" style="color:${acc};border-color:${acc}">▲ 반복 끝</div>`;
    if (["aggr", "volumes", "disks", "health", "steps"].includes(s.type)) { const c = s.columns ? s.columns.map((x) => x[0]) : { aggr: ["Aggr", "Total", "Used", "%", "Avail"], volumes: ["Volume", "Total", "Used", "%", "Inode"], disks: ["구분", "전체", "OS", "데이터", "스페어"], health: ["장비", "판정", "점수", "HW", "용량"], steps: ["No.", "단계", "작업", "세부", "분"] }[s.type]; return `<div class="fs" style="border-color:${acc}">${ph(s.title || FORM_SEC[s.type])}</div><div class="ftb"><div class="fr h">${c.slice(0, 8).map((x) => `<i>${esc(x)}</i>`).join("")}</div>${cells(c.length)}${cells(c.length)}</div>`; }
    return "";
  }).join("");
  return `<div class="fth" style="width:${w}px;height:${Math.round(w * 1.414)}px" aria-hidden="true"><div class="fth-in" style="transform:scale(${k})">
    <div class="fcv"><div class="fbar" style="background:${acc}"></div><div style="flex:1;min-width:0"><div class="ft">${esc(spec.title)}</div><div class="fsub">${esc([spec.subtitle, "예시 고객사", "2026-11-30"].filter(Boolean).join(" · "))}</div></div><div class="fco">${spec.company?.logo ? `<img src="${apiUrl("forms/logo/" + spec.company.logo)}" alt="">` : esc(spec.company?.name || "DATANEX")}</div></div>${body}</div></div>`;
}
function formThumbBig(f) {
  const o = f.orig;
  if (o && o.kind === "lf") { const pg = (n) => `${apiUrl(`forms/${f.id}/page`)}&n=${n}&v=${encodeURIComponent(f.updated_at || "")}`;
    const m = modal(`<h3>${esc(f.name)} <span class="chip gray">원본 모양 그대로</span></h3>
    <div class="fpv-frame fpv-pages" id="fpv-pages" aria-label="${esc(f.name)} 원본 모양 미리보기"><img src="${pg(1)}" alt="1쪽"></div>
    <p class="small muted">올린 양식을 원본 모양 그대로, 값 칸은 비워서 보여 주는 미리보기입니다. 모든 쪽(<b id="fpv-n">1</b>쪽, 장비 쪽은 한 대분)을 아래로 스크롤해서 검토하세요. 보고서를 만들면 이 빈칸에 로그·입력 값이 들어간 PPT·엑셀·PDF 가 나옵니다.</p>
    <div class="actions"><a class="btn" href="${apiUrl(`forms/${f.id}/fill/preview`)}&fmt=pptx">⬇ PPT</a><a class="btn" href="${apiUrl(`forms/${f.id}/fill/preview`)}&fmt=xlsx">⬇ 엑셀</a><a class="btn" href="${apiUrl(`forms/${f.id}/fill/preview`)}">⬇ PDF</a><button class="btn primary" data-close>닫기</button></div>`, "wide");
    fetch(pg(1), { credentials: "same-origin" }).then((r) => { const n = +(r.headers.get("X-Pages") || 1), box = $("#fpv-pages", m), nn = $("#fpv-n", m); if (nn) nn.textContent = n; for (let i = 2; i <= Math.min(n, 200) && box; i++) box.insertAdjacentHTML("beforeend", `<img src="${pg(i)}" alt="${i}쪽" loading="lazy">`); }).catch(() => {});
    return m; }
  if (o && o.kind === "office") return modal(`<h3>${esc(f.name)} <span class="chip gray">원본 모양 그대로</span></h3>
    <p>올린 ${esc(o.ext.toUpperCase())} 파일의 모양(표·색·로고·글꼴)을 그대로 두고 값만 넣어 만듭니다. 빈 양식 파일을 받아 확인하세요.</p>
    <div class="actions"><a class="btn" href="${apiUrl(`forms/${f.id}/fill/preview`)}">⬇ 빈 양식 받기</a><button class="btn primary" data-close>닫기</button></div>`);
  // MRS 모양 양식: 줄인 그림 한 장 대신 양식 전체(모든 쪽)를 PDF 로 바로 보여 줌. 저장 전 설계도 그대로 (2026-12-11 "고객양식 미리보기에서 전체 양식을 검토")
  const m = modal(`<h3>${esc(f.name)} <span class="chip gray">양식 전체 미리보기</span></h3>
    <div class="fpv-frame fpv-pdf" id="fpv-pdf"><div class="fpv-wait small muted">양식 전체를 그리는 중…</div></div>
    <p class="small muted" id="fpv-note">예시 고객·장비 값으로 채운 양식 전체입니다(모든 쪽). 장비마다 되풀이하는 쪽은 예시 장비 수만큼 나옵니다. 스크롤해서 끝까지 검토하세요.</p>
    <div class="actions">${f.id ? `<a class="btn" href="${apiUrl(`forms/${f.id}/preview`)}&fmt=pptx">⬇ PPT</a><a class="btn" href="${apiUrl(`forms/${f.id}/preview`)}&fmt=xlsx">⬇ 엑셀</a>` : ""}<a class="btn" id="fpv-open" target="_blank" rel="noopener" hidden>새 창으로 열기</a><button class="btn primary" data-close>닫기</button></div>`, "wide fpv-modal");
  (async () => {
    const box = $("#fpv-pdf", m);
    try { const res = await fetch(apiUrl("forms/preview"), { method: "POST", credentials: "same-origin", headers: { "X-MRS": "1", "Content-Type": "text/plain" }, body: "b64:" + btoa(unescape(encodeURIComponent(JSON.stringify({ spec: f.spec, fmt: "pdf", name: f.name })))) });
      if (!res.ok || !(res.headers.get("content-type") || "").includes("pdf")) throw new Error(((await res.json().catch(() => ({}))).detail) || "미리보기를 만들지 못했습니다.");
      const url = URL.createObjectURL(await res.blob()); if (!box.isConnected) return URL.revokeObjectURL(url);
      box.innerHTML = `<iframe src="${url}#view=FitH" title="${esc(f.name)} 양식 전체 미리보기"></iframe>`; const o = $("#fpv-open", m); o.href = url; o.hidden = false;
      new MutationObserver((_, ob) => { if (!m.isConnected) { URL.revokeObjectURL(url); ob.disconnect(); } }).observe(document.body, { childList: true });
    } catch (e) { box.innerHTML = `<div style="display:flex;justify-content:center;overflow:auto;height:100%">${formThumb(f.spec, Math.min(520, innerWidth - 80))}</div>`; $("#fpv-note", m).textContent = "전체 미리보기를 만들지 못해 설계 모양을 줄여 그린 그림을 보여 드립니다: " + e.message; }
  })();
  return m;
}

async function pageTemplates(v, arg) {
  if (!S.formHelp) S.formHelp = await api("forms/help");
  if (arg && /^\d+$/.test(arg)) return formEditor(v, +arg);
  const tab = S.tplTab || "forms";
  v.innerHTML = `<div class="tabs">${[["forms", "고객 전용 양식"], ["status", "양식 선택 현황"], ["legacy", "치환자 양식 (파일에 {{ }} 직접 넣기)"]].map(([k, l]) => `<button data-tt="${k}" class="${tab === k ? "on" : ""}">${l}</button>`).join("")}</div><div id="tt-box"></div>`;
  $$("[data-tt]", v).forEach((b) => b.onclick = () => { S.tplTab = b.dataset.tt; route(); });
  const box = $("#tt-box", v);
  if (tab === "legacy") return legacyTemplates(box);
  if (tab === "status") return formStatus(box);
  const [forms, custs] = await Promise.all([api("forms"), api("customers?scope=all")]);
  const ed = can("template.manage");
  box.innerHTML = `<div class="card"><div class="row"><div class="grow"><h3 style="margin:0">양식</h3><p class="small muted" style="margin:4px 0 0">고객이 쓰던 고객 전용 양식(PPT·엑셀·워드·PDF·사진)을 올리면 AI 가 같은 구조로 다시 만들고, 글꼴·색·간격은 MRS 표준으로 다듬습니다. 고객에게 양식을 지정하면 그때부터 새로 만드는 보고서가 그 양식으로 함께 만들어집니다(PPT·엑셀·PDF).</p></div>
    ${ed ? '<button class="btn primary sm" id="fm-new">＋ 양식 만들기</button>' : ""}${can("customer.edit") ? '<button class="btn sm" id="fm-sel">고객에 양식 지정</button>' : ""}</div>
    <div class="fgrid" style="margin-top:14px">${forms.map((f) => `<div class="fcard"><button class="fth-btn" data-big="${f.id}" aria-label="${esc(f.name)} 크게 보기">${formPic(f, 168)}</button>
      <div class="fmeta"><b>${esc(f.name)}</b>${formKindChip(f)}<div class="small muted">${f.customer_name ? esc(f.customer_name) + " 전용" : "공용"} · ${esc(formTypeLabel(f.report_type))}</div>
        <div class="small muted">쓰는 고객 ${f.selected_by}곳 · 작성 보고서 ${f.reports}건</div><div class="small muted">${dt(f.updated_at)} ${esc(f.updated_by || "")}${f.ai_model ? " · AI" : ""}</div>
        <div class="row" style="gap:4px;margin-top:6px"><a class="btn sm" href="#/templates/${f.id}">${ed ? "열기·수정" : "보기"}</a>${ed ? `<button class="btn sm" data-cp="${f.id}">복사</button><button class="btn sm danger" data-del="${f.id}">삭제</button>` : ""}</div></div></div>`).join("")
      || `<div class="empty" style="grid-column:1/-1"><div class="big">🗂</div>아직 만든 고객 전용 양식이 없습니다.${ed ? " [＋ 양식 만들기]에서 고객 전용 양식 파일을 올려 보세요." : ""}</div>`}</div></div>`;
  $$("[data-big]", v).forEach((b) => b.onclick = () => formThumbBig(forms.find((f) => f.id === +b.dataset.big)));
  $("#fm-new") && ($("#fm-new").onclick = () => formCreate(custs));
  $("#fm-sel") && ($("#fm-sel").onclick = () => formSelect(null, custs, forms));
  $$("[data-cp]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { const f = await api(`forms/${b.dataset.cp}/copy`, { method: "POST", body: {} }); toast("복사했습니다.", "ok"); location.hash = "#/templates/" + f.id; }));
  $$("[data-del]", v).forEach((b) => b.onclick = async () => {
    const f = forms.find((x) => x.id === +b.dataset.del);
    if (!(await confirmBox(`'${f.name}' 양식을 삭제할까요?${f.selected_by ? ` 이 양식을 쓰는 고객 ${f.selected_by}곳은 표준 양식으로 돌아갑니다.` : ""}${f.reports ? " 이미 만든 보고서는 그대로 둡니다." : ""}`))) return;
    try { await api("forms/" + f.id, { method: "DELETE" }); toast("삭제했습니다.", "ok"); route(); } catch (e) { toast(e.message, "err"); }
  });
}
function formCreate(custs) {
  const ai = S.formHelp.ai;
  const m = modal(`<h3>고객 전용 양식 만들기</h3>
    <label class="f">고객이 쓰던 양식 파일 <span class="small muted">(PPT·엑셀·워드·PDF·사진, 15MB 이하. 비우면 표준 양식으로 시작)</span></label>
    <div class="drop" id="fdrop"><b id="ffn">파일을 끌어다 놓거나 클릭</b><input type="file" id="ff" accept=".pptx,.xlsx,.docx,.pdf,.png,.jpg,.jpeg" hidden></div>
    <div class="grid g2"><div><label class="f">양식 이름 <span class="small muted">(비우면 양식 제목)</span></label><input type="text" id="fn"></div>
      <div><label class="f">고객 전용 <span class="small muted">(비우면 공용)</span></label><select id="fc"><option value="">공용</option>${custs.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">보고서 종류</label><select id="ft"><option value="">모든 보고서</option>${Object.entries(S.catalog.report_types).filter(([k]) => k !== "custom").map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select></div>
      <div style="grid-column:1/-1"><label class="f">만드는 방법</label>
        <label class="row small" style="gap:6px;margin-top:6px"><input type="radio" name="fill" id="fo" value="original" checked> <span><b>올린 양식 파일 그대로 쓰기</b> — PPT·엑셀·워드 원본의 모양(표·색·로고·글꼴)은 그대로 두고 값만 넣습니다. PDF 는 표·글·선을 읽어 같은 모양의 PPT·엑셀·PDF 로 다시 만듭니다(그림으로 깔지 않음). AI 없이 바로 등록됩니다.${ai ? " 사진·스캔한 PDF 는 AI 가 표·글·선의 자리를 읽어 같은 모양으로 다시 만듭니다(그림으로 깔지 않음, 쪽마다 1분 안팎)." : ""}</span></label>
        <label class="row small" style="gap:6px;margin-top:4px"><input type="radio" name="fill" id="fr" value="rebuild"> <span>MRS 모양으로 다시 그리기 — 양식의 구성만 본떠 MRS 가 새로 그립니다 ${ai ? "" : " (AI 키가 없으면 사진·스캔한 PDF 양식은 이 방법만 됩니다)"}.</span></label></div>
      <div id="fv-box" style="grid-column:1/-1"><label class="row small" style="gap:6px"><input type="checkbox" id="fv"> <span><b>MRS 기존 디자인 변형본도 추가</b> — 원본 모양 양식은 그대로 만들고, 내용은 같게 MRS 표준 보고서 디자인으로 다시 그린 양식을 하나 더 만듭니다. 두 양식 모두 양식 선택에 보이고, 변형본에는 AI 의견이 붙습니다${ai ? "" : " (AI 키가 없으면 AI 의견 없이 규칙으로)"}.</span></label></div>
      <div id="fa-box" hidden><label class="f">AI 로 재현</label><label class="row small" style="gap:6px;margin-top:8px"><input type="checkbox" id="fa" ${ai ? "checked" : "disabled"}> ${ai ? "AI(Claude)가 원본을 깊게 분석해 만들기" : "AI 키가 없어 규칙으로 만듭니다"}</label></div></div>
    <div id="fa-more" hidden>${ai ? '<p class="small muted" style="margin:4px 0 0">샘플을 넣으면 AI 가 ① 쪽·표·칸을 하나씩 분석 → ② 양식 만들기 → ③ 원본과 대조·보완 순서로 처리합니다 (3~10분). 로그로 채울 칸과 보고서 작성 때 입력할 칸을 나누어 주고, 만든 뒤에는 AI 와 대화하며 고칠 수 있습니다.</p>' : ""}
    <div id="fdeep-box"></div>
    <label class="f">AI 에게 덧붙일 말 <span class="small muted">(선택)</span></label><input type="text" id="fh" placeholder="예: 2페이지 '조치 내역' 표는 장비별로 한 줄씩">
    <p class="small muted">원본 파일 내용이 AI 로 보내집니다. PPT·엑셀·워드는 고객사 이름을 {{customer_name}} 으로 바꿔 보내고, PDF·사진은 그대로 보냅니다. 'AI 사용 안 함' 고객 전용 양식은 AI 로 보내지 않습니다.</p></div>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="fs">만들기</button></div>`);
  let file = null;
  const OK = ai ? /\.(pptx|xlsx|docx|pdf|png|jpe?g)$/i : /\.(pptx|xlsx|docx|pdf)$/i; // 사진은 AI 가 읽을 수 있을 때만 원본 모양으로
  const orig = () => $("#fo", m).checked && (!file || OK.test(file.name)) && !!file; // 원본 그대로 쓰기 (스캔·사진을 AI 로 읽지 못하면 서버가 다시 그리기로 돌림)
  const sync = () => { const no = !!file && !OK.test(file.name); if (no) $("#fr", m).checked = true; $("#fo", m).disabled = no; const rb = $("#fr", m).checked || !file; $("#fa-box", m).hidden = !rb; $("#fv-box", m).hidden = rb; $("#fa-more", m).hidden = !rb; };
  $$('input[name="fill"]', m).forEach((x) => x.onchange = sync); sync();
  setupDrop($("#fdrop", m), $("#ff", m), (fs) => { file = fs[0]; $("#ffn", m).textContent = "📎 " + file.name; sync(); });
  $("#fs", m).onclick = (e) => busy(e.target, async () => {
    const fd = new FormData(); fd.append("name", $("#fn", m).value.trim()); if ($("#fc", m).value) fd.append("customer_id", $("#fc", m).value); fd.append("report_type", $("#ft", m).value);
    const deep = !orig() && $("#fa", m).checked && !!file;
    fd.append("fill", orig() ? "original" : "rebuild");
    fd.append("use_ai", !orig() && $("#fa", m).checked ? "1" : "0"); fd.append("deep", deep ? "1" : "0"); fd.append("hint", $("#fh", m).value); if (file) fd.append("file", file);
    e.target.closest(".modal").querySelector("#fs").innerHTML = '<span class="spin"></span> ' + (deep ? "AI 가 분석하고 있습니다…" : orig() && ai && /\.(png|jpe?g|pdf)$/i.test(file.name) ? "양식을 읽고 있습니다 (스캔·사진이면 AI 가 쪽마다 1분 안팎)…" : "양식을 읽고 있습니다…");
    let f = await api("forms", { method: "POST", form: fd });
    if (f.deep_pending) {
      $$("input, select, .drop", m).forEach((x) => { x.disabled = true; x.style.pointerEvents = "none"; });
      try { f = await formDeepRun(f.id, $("#fh", m).value, $("#fdeep-box", m)); }
      catch (err) { m.remove(); toast("AI 분석이 중간에 멈췄습니다: " + err.message + " 양식 화면의 [AI 로 다시 깊게 분석]으로 이어서 할 수 있습니다.", "err"); location.hash = "#/templates/" + f.id; return; }
      m.remove(); toast("AI 가 양식을 만들었습니다. 분석 결과와 미리보기를 확인하고, 다른 곳은 AI 와 대화하며 고치세요.", "ok"); location.hash = "#/templates/" + f.id; return;
    }
    if (f.fill && $("#fv", m).checked) { e.target.closest(".modal").querySelector("#fs").innerHTML = '<span class="spin"></span> MRS 디자인 변형본을 만들고 있습니다 (AI 의견 포함, 1~3분)…';
      try { const v = await api(`forms/${f.id}/variant`, { method: "POST", body: {} }); f.variant = v; } catch (err) { f.variant_err = err.message; } }
    if (f.fill) { m.remove(); if (f.variant || f.variant_err) setTimeout(() => toast(f.variant ? `MRS 디자인 변형본 '${f.variant.name}'도 만들었습니다. 두 양식 모두 양식 선택에 보입니다.${f.variant.ai_note && f.variant.ai_note.by !== "ai" ? " " + f.variant.ai_note.why : " AI 의견은 변형본 화면에서 볼 수 있습니다."}` : "변형본을 만들지 못했습니다: " + f.variant_err + " 양식 화면의 [＋ 변형본 만들기]로 다시 해 보세요.", f.variant ? "ok" : "err"), 400); toast(`올린 양식 파일 그대로 등록했습니다. 값을 넣을 칸 ${f.fill.cells}곳, 목록 표 ${f.fill.rows}개를 찾았습니다.${f.fill.pages ? (f.fill.vision ? ` AI 가 스캔·사진 ${f.fill.pages}쪽의 표·글·선을 읽어 같은 모양의 PPT·엑셀·PDF 로 만듭니다.${f.fill.unread && f.fill.unread.length ? ` 확실히 읽지 못한 곳 ${f.fill.unread.length}곳은 양식 화면에서 확인하세요.` : ""}` : ` PDF ${f.fill.pages}쪽을 읽어 PPT·엑셀·PDF 로 만듭니다.`) : ""}${f.fill.inputs ? ` 로그에 없는 칸 ${f.fill.inputs}개는 보고서 작성 때 장비별로 적습니다.` : ""}${f.fill.history ? ` 양식에 적힌 지난 점검 이력 ${f.fill.history}줄을 점검 이력 대장에 넣었습니다.` : ""} [원본 그대로 채우기]에서 확인하고 예시 값으로 받아 보세요.`, "ok"); location.hash = "#/templates/" + f.id; return; }
    m.remove(); toast(f.warning || "양식을 만들었습니다. 미리보기로 확인하고, 다른 곳은 고치거나 AI 와 대화하며 바꾸세요.", f.warning ? "err" : "ok"); location.hash = "#/templates/" + f.id;
    if (f.ai_notes && (f.ai_notes.changes.length || f.ai_notes.not_done.length)) setTimeout(() => modal(`<h3>AI 가 양식을 만들며 한 일</h3><div class="ai-chat"><div class="bot">${f.ai_notes.changes.map((x) => "✓ " + esc(x)).join("<br>") || "원본 그대로 옮겼습니다."}${f.ai_notes.not_done.length ? `<div class="nd">${f.ai_notes.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : ""}</div></div><div class="actions"><button class="btn primary" data-close>확인</button></div>`), 900);
  });
}
/* 고객에게 양식 지정 (양식마다 썸네일, 누르면 크게) */
/* 양식 종류 표시: 원본 모양 그대로 / MRS 디자인 변형본 (2026-12-11 "둘다 양식선택에서 보이게") */
function formKindChip(f) { return f.variant_of ? ' <span class="chip note fkind">MRS 디자인 변형본</span>' : f.fill_mode === "original" ? ' <span class="chip gray fkind">원본 모양</span>' : ""; }
/* 양식 화면의 변형본 칸: 변형본이면 원본 모양 양식과 AI 의견, 원본 모양 양식이면 변형본 목록과 [변형본 만들기] */
function formVariantBox(f, ed) {
  if (f.variant_of) { const n = f.ai_note || {};
    return `<div class="fsec fvar" style="margin-top:8px"><div class="row"><b>MRS 디자인 변형본</b><span class="small muted">원본 모양 양식 <a href="#/templates/${f.variant_of}">${esc(f.variant_of_name || "#" + f.variant_of)}</a>의 내용은 그대로 두고 디자인만 MRS 표준 보고서 디자인으로 바꾼 양식입니다. 두 양식 모두 [고객에 양식 지정]에서 고를 수 있습니다.</span></div>
      <div class="ai-chat" style="margin-top:6px"><div class="bot"><b>AI 의견</b>${n.at ? ` <span class="small muted">${esc(n.at)}</span>` : ""}<br>${n.by === "ai" ? ((n.changes || []).map((x) => "✓ " + esc(x)).join("<br>") || "원본 내용을 그대로 MRS 디자인으로 옮겼습니다.") + ((n.not_done || []).length ? `<div class="nd">${n.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : "") : `<span class="muted">${esc(n.why || "AI 의견이 없습니다.")}</span>`}</div></div></div>`; }
  if (!f.has_source) return "";
  return `<div class="fsec fvar" style="margin-top:8px"><div class="row"><b>MRS 디자인 변형본</b><span class="small muted">이 양식(원본 모양)은 그대로 두고, 내용은 같게 MRS 기존 보고서 디자인으로 다시 그린 양식을 하나 더 만듭니다. AI 가 변형에 대한 의견을 붙입니다.</span>${ed ? '<button class="btn sm right" id="fe-var">＋ 변형본 만들기</button>' : ""}</div>
    ${(f.variants || []).length ? `<div class="small" style="margin-top:6px">만든 변형본: ${f.variants.map((x) => `<a href="#/templates/${x.id}">${esc(x.name)}</a>`).join(" · ")}</div>` : ""}</div>`;
}
async function formSelect(cid, custs, forms, done) {
  custs = custs || await api("customers?scope=all"); forms = (forms || await api("forms"));
  let pick = null;
  const m = modal(`<h3>고객 전용 양식 지정</h3>
    <div class="grid g2"><div><label class="f">고객 <span class="req">*</span></label><select id="sc-c"><option value="">고객 선택</option>${custs.map((c) => `<option value="${c.id}" ${c.id === cid ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">보고서 종류</label><select id="sc-t"><option value="">모든 보고서</option>${Object.entries(S.catalog.report_types).filter(([k]) => k !== "custom").map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select></div></div>
    <label class="f">양식 <span class="small muted">(그림을 누르면 고르기, 🔍 는 크게 보기)</span></label><div class="fgrid sm" id="sc-g"></div>
    <label class="f">메모 <span class="small muted">(선택)</span></label><input type="text" id="sc-n" placeholder="예: 2027년 계약부터 고객 전용 양식 사용">
    <div class="hint-box" style="margin-top:10px">${I.info}<span>지정한 시점 이후 새로 만드는 보고서부터 이 양식으로 작성됩니다. 이미 만든 보고서는 그대로입니다. 표준 MRS 보고서도 늘 함께 만들어집니다.</span></div>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sc-s">지정</button></div>`, "wide");
  const draw = () => {
    const c = +$("#sc-c", m).value, t = $("#sc-t", m).value;
    const list = forms.filter((f) => (!f.customer_id || f.customer_id === c) && (!f.report_type || !t || f.report_type === t));
    $("#sc-g", m).innerHTML = `<div class="fcard pick ${pick === 0 ? "on" : ""}" data-pk="0"><div class="fth std" style="width:132px;height:187px"><span>MRS 표준 보고서<br><small>(고객 전용 양식 없음)</small></span></div><div class="fmeta"><b>표준 양식만</b><div class="small muted">고객 전용 양식 해제</div></div></div>`
      + list.map((f) => `<div class="fcard pick ${pick === f.id ? "on" : ""}" data-pk="${f.id}" tabindex="0" role="radio" aria-checked="${pick === f.id}">${formPic(f, 132)}<div class="fmeta"><b>${esc(f.name)}</b>${formKindChip(f)}<div class="small muted">${f.customer_name ? "전용" : "공용"} · ${esc(formTypeLabel(f.report_type))}</div><button class="btn sm ghost" data-zoom="${f.id}">🔍 크게</button></div></div>`).join("");
    $$("[data-pk]", m).forEach((x) => x.onclick = (e) => { if (e.target.closest("[data-zoom]")) return; pick = +x.dataset.pk; draw(); });
    $$("[data-zoom]", m).forEach((x) => x.onclick = () => formThumbBig(forms.find((f) => f.id === +x.dataset.zoom)));
  };
  $("#sc-c", m).onchange = draw; $("#sc-t", m).onchange = draw; draw();
  $("#sc-s", m).onclick = (e) => busy(e.target, async () => {
    const c = +$("#sc-c", m).value; if (!c) throw new Error("고객을 고르세요."); if (pick === null) throw new Error("양식을 고르세요.");
    await api(`customers/${c}/forms`, { method: "POST", body: { report_type: $("#sc-t", m).value, form_id: pick || null, note: $("#sc-n", m).value } });
    m.remove(); toast(pick ? "양식을 지정했습니다. 지금부터 새로 만드는 보고서에 적용됩니다." : "표준 양식으로 되돌렸습니다.", "ok"); done ? done() : route();
  });
}
async function formStatus(box) {
  const [d, forms, custs] = await Promise.all([api("form-selections"), api("forms"), api("customers?scope=all")]);
  const byId = Object.fromEntries(forms.map((f) => [f.id, f]));
  box.innerHTML = `<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:14px">
      <div class="card kpi"><div class="v">${d.with_form}</div><div class="l">고객 전용 양식을 쓰는 고객</div></div><div class="card kpi"><div class="v">${d.customers - d.with_form}</div><div class="l">표준 양식만 쓰는 고객</div></div>
      <div class="card kpi"><div class="v">${forms.length}</div><div class="l">만든 고객 전용 양식</div></div></div>
    <div class="card"><div class="row"><h3 style="margin:0">양식 선택 현황</h3><span class="small muted">고객·보고서 종류별로 지금 적용 중인 양식</span>${can("customer.edit") ? '<button class="btn primary sm right" id="st-add">고객에 양식 지정</button>' : ""}</div>
    <div style="overflow:auto"><table class="t" style="margin-top:10px"><thead><tr><th>고객</th><th>보고서 종류</th><th>적용 양식</th><th>지정일</th><th>지정한 사람</th><th style="text-align:center">지정 후 작성 보고서</th><th>메모</th><th></th></tr></thead><tbody>
    ${d.current.map((r) => `<tr><td><a href="#/customers/${r.customer_id}"><b>${esc(r.customer_name)}</b></a></td><td>${esc(formTypeLabel(r.report_type))}</td>
      <td>${r.form_id ? `<span class="row" style="gap:8px">${byId[r.form_id] ? `<button class="fth-btn" data-big="${r.form_id}" aria-label="양식 크게 보기">${formPic(byId[r.form_id], 40)}</button>` : ""}<span><b>${esc(r.form_name)}</b>${r.form_deleted ? ' <span class="chip gray">삭제됨</span>' : ""}</span></span>` : '<span class="muted">표준 양식</span>'}</td>
      <td class="small">${dt(r.selected_at)}</td><td class="small">${esc(r.selected_by)}</td><td style="text-align:center">${r.form_id ? r.reports_since + "건" : "-"}</td><td class="small muted">${esc(r.note)}</td>
      <td style="white-space:nowrap"><button class="btn sm" data-hist="${r.customer_id}">기록</button>${can("customer.edit") ? `<button class="btn sm" data-chg="${r.customer_id}">변경</button>` : ""}</td></tr>`).join("")
      || '<tr><td colspan="8" class="muted">아직 양식을 지정한 고객이 없습니다. 모든 고객이 표준 양식으로 작성합니다.</td></tr>'}</tbody></table></div></div>`;
  $$("[data-big]", box).forEach((b) => b.onclick = () => formThumbBig(byId[+b.dataset.big]));
  $("#st-add") && ($("#st-add").onclick = () => formSelect(null, custs, forms));
  $$("[data-chg]", box).forEach((b) => b.onclick = () => formSelect(+b.dataset.chg, custs, forms));
  $$("[data-hist]", box).forEach((b) => b.onclick = async () => {
    const h = await api(`customers/${b.dataset.hist}/forms`);
    modal(`<h3>양식 지정 기록</h3><table class="t"><thead><tr><th>지정일</th><th>보고서 종류</th><th>양식</th><th>지정한 사람</th><th>메모</th></tr></thead><tbody>${h.history.map((r) => `<tr><td class="small">${dt(r.selected_at)}</td><td>${esc(formTypeLabel(r.report_type))}</td><td>${r.form_id ? esc(r.form_name) : '<span class="muted">표준 양식</span>'}</td><td class="small">${esc(r.selected_by)}</td><td class="small muted">${esc(r.note)}</td></tr>`).join("")}</tbody></table><div class="actions"><button class="btn primary" data-close>닫기</button></div>`, "wide");
  });
}
/* 양식 편집: 왼쪽 썸네일·미리보기·AI 명령·기록, 오른쪽 섹션 편집 */
async function formEditor(v, id) {
  const [f, custs] = await Promise.all([api("forms/" + id), api("customers?scope=all")]);
  const ed = can("template.manage"); let spec = JSON.parse(JSON.stringify(f.spec)); let dirty = false;
  const H = S.formHelp;
  const lines = (rows, sep = " | ") => (rows || []).map((r) => r.join(sep)).join("\n");
  const unl = (t, n) => t.split("\n").map((x) => x.trim()).filter(Boolean).map((x) => x.split("|").map((c) => c.trim()));
  const secHtml = (s, i) => {
    const inp = (k, val, ph = "") => `<input type="text" data-f="${k}" data-i="${i}" value="${esc(val || "")}" placeholder="${esc(ph)}" ${ed ? "" : "readonly"}>`;
    let b = "";
    if (s.type === "heading") b = inp("text", s.text, "예: 1. 고객 정보");
    else if (s.type === "spacer") b = `<label class="f">여백 크기</label><div class="row" style="gap:6px;align-items:center"><input type="number" data-f="size" data-i="${i}" value="${s.size || 1}" min="0.2" max="30" step="0.1" style="width:90px" ${ed ? "" : "readonly"}><span class="small">cm</span>${ed ? [0.5, 1, 2, 5, 10].map((x) => `<button class="btn sm ghost" data-sz="${x}" data-i="${i}">${x}cm</button>`).join("") : ""}</div><p class="small muted">바로 위 블록과 아래 블록 사이에 세로로 빈 공간을 둡니다 (최대 30cm, PPT·엑셀·PDF 공통). 남은 쪽보다 크면 다음 내용은 다음 장에서 시작합니다.</p>`;
    else if (s.type === "cover") b = `<label class="f">표지 제목 <span class="small muted">(비우면 문서 제목)</span></label>${inp("title", s.title, "예: 정기점검 보고서")}<label class="f">덧붙일 줄 <span class="small muted">(선택, 한 줄에 하나. 예: {{inspection_date}})</span></label><textarea data-f="clines" data-i="${i}" rows="2" ${ed ? "" : "readonly"}>${esc((s.lines || []).join("\n"))}</textarea><p class="small muted">맨 앞에 표지 한 장을 둡니다. 큰 제목, [고객명], 제출 회사가 자동으로 들어가고 본문은 다음 장부터 시작합니다.</p>`;
    else if (s.type === "eq_start") b = `<label class="f">장비 첫머리 제목 <span class="small muted">(선택)</span></label>${inp("title", s.title, "예: - 점검 내용 -")}<p class="small muted">여기부터 [장비별 반복 끝]까지를 장비마다 새 장에 되풀이합니다. 안에서는 {{eq.model}}·{{eq.in.키}} 같은 장비 값을 쓰고, 로그 표는 그 장비만 나옵니다.</p>`;
    else if (s.type === "eq_end") b = "";
    else if (s.type !== "page_break") b = `<label class="f">제목</label>${inp("title", s.title, "표 위 작은 제목 (선택)")}`;
    if (s.type === "aggr" || s.type === "volumes") b += `<label class="f">열 <span class="small muted">('머리글 = 필드' 를 | 로 나눔. 비우면 MRS 기본 열. 필드: ${s.type === "aggr" ? "name, node, total, used, avail, pct, state, blank" : "name, node, aggr, total, used, avail, pct, inode, state, blank"})</span></label><input type="text" data-f="dcols" data-i="${i}" value="${esc((s.columns || []).map((c) => c[0] + " = " + c[1]).join(" | "))}" placeholder="볼륨명 = name | 전체용량(GB) = total | 사용량(GB) = used" ${ed ? "" : "readonly"}>
      <div class="row small" style="gap:14px"><label class="row" style="gap:6px"><input type="checkbox" data-f="unitgb" data-i="${i}" ${s.unit === "gb" ? "checked" : ""} ${ed ? "" : "disabled"}> 용량을 GB 숫자로만</label>${s.type === "volumes" ? `<label class="row" style="gap:6px">볼륨 수 <input type="number" data-f="limit" data-i="${i}" value="${s.limit || 10}" min="1" max="50" style="width:70px" ${ed ? "" : "readonly"}></label>` : ""}</div><p class="small muted">값은 로그에서 읽은 것만 넣습니다. blank 열은 빈칸으로 둡니다.</p>`;
    if (["disks", "health", "steps"].includes(s.type)) b += '<p class="small muted">보고서마다 MRS 가 자동으로 채웁니다.</p>';
    if (s.type === "kv") b += `<label class="f">한 줄에 '이름 | 값' <span class="small muted">(값에 {{치환자}})</span></label><textarea data-f="kvrows" data-i="${i}" rows="${Math.min(10, s.rows.length + 1)}" ${ed ? "" : "readonly"}>${esc(lines(s.rows))}</textarea>
      <label class="row small" style="gap:6px"><input type="checkbox" data-f="cols" data-i="${i}" ${s.cols === 2 ? "checked" : ""} ${ed ? "" : "disabled"}> 한 줄에 두 쌍씩</label>`;
    if (s.type === "table") b += `<label class="f">머리줄 <span class="small muted">(칸은 | 로 나눔)</span></label><input type="text" data-f="columns" data-i="${i}" value="${esc(s.columns.join(" | "))}" ${ed ? "" : "readonly"}>
      <label class="row small" style="gap:6px;margin-top:6px"><input type="checkbox" data-f="repeat" data-i="${i}" ${s.repeat ? "checked" : ""} ${ed ? "" : "disabled"}> 장비마다 한 줄씩 (아래 줄 모양)</label>
      <label class="row small" style="gap:6px"><input type="checkbox" data-f="history" data-i="${i}" ${s.history ? "checked" : ""} ${ed ? "" : "disabled"}> 점검 이력 표 (고객의 점검 이력 대장에서 지난 줄과 이번 점검 줄이 자동으로 들어감)</label>
      ${s.repeat ? `<input type="text" data-f="row" data-i="${i}" value="${esc((s.row || []).join(" | "))}" placeholder="{{eq.seq}} | {{eq.model}} | {{eq.serial}}" ${ed ? "" : "readonly"}>` : ""}
      <label class="f">고정된 줄 <span class="small muted">(한 줄에 한 행, 칸은 |)</span></label><textarea data-f="rows" data-i="${i}" rows="${Math.min(8, (s.rows || []).length + 1)}" ${ed ? "" : "readonly"}>${esc(lines(s.rows))}</textarea>`;
    if (s.type === "visual") b += `<label class="f">넣을 항목과 양식에 쓰는 이름</label><div class="grid g2" style="gap:4px">${Object.entries(H.visual).map(([k, l]) => `<label class="row small" style="gap:6px"><input type="checkbox" data-vk="${k}" data-i="${i}" ${!s.items || s.items.includes(k) ? "checked" : ""} ${ed ? "" : "disabled"}><input type="text" data-vl="${k}" data-i="${i}" value="${esc((s.labels || {})[k] || "")}" placeholder="${esc(l)}" ${ed ? "" : "readonly"}></label>`).join("")}</div>`;
    if (s.type === "text") b += `<label class="f">내용</label><textarea data-f="text" data-i="${i}" rows="3" ${ed ? "" : "readonly"}>${esc(s.text || "")}</textarea>`;
    if (s.type === "findings") b += '<p class="small muted">MRS 진단 결과(장비·등급·구분·내용·권고)가 자동으로 들어갑니다.</p>';
    if (s.type === "signature") b += `<p class="small muted">회사·연락처·점검자(서명)·고객 확인(서명) 칸이 자동으로 들어갑니다.</p>
      <label class="row small" style="gap:6px"><input type="checkbox" data-f="engineer_sign" data-i="${i}" ${s.engineer_sign ? "checked" : ""} ${ed ? "" : "disabled"}> 점검자 칸에 엔지니어 서명 이미지 넣기</label>
      <p class="small muted" style="margin:2px 0 0 22px">서명은 [사용자 관리]에서 사람마다 올립니다. 서명을 올리지 않은 엔지니어는 '(서명)' 글자로 나옵니다.</p>`;
    return `<div class="fsec"><div class="row"><span class="chip gray">${i + 1}</span><b>${FORM_SEC[s.type]}</b>${ed ? `<span class="right"></span><button class="btn sm ghost" data-mv="${i}" data-d="-1" aria-label="위로">▲</button><button class="btn sm ghost" data-mv="${i}" data-d="1" aria-label="아래로">▼</button><button class="btn sm ghost danger" data-rm="${i}" aria-label="섹션 삭제">✕</button>` : ""}</div>${b}</div>`;
  };
  const draw = () => {
    const co = spec.company && spec.company.mode === "other" ? spec.company : null;
    v.innerHTML = `<div class="row" style="margin-bottom:12px"><a class="btn sm" href="#/templates">← 고객 전용 양식</a><h2 style="font-size:18px;margin:0 8px">${esc(f.name)}</h2>${f.source_name ? `<span class="small muted">원본 ${f.has_source ? `<a href="${apiUrl(`forms/${f.id}/source`)}">${esc(f.source_name)}</a>` : esc(f.source_name)}</span>` : ""}
      <span class="right small muted" id="fe-dirty">${dirty ? "● 저장하지 않은 변경" : ""}</span>${ed ? '<button class="btn primary" id="fe-save">저장</button>' : ""}</div>
    <div class="grid fe-grid">
      <div class="card fe-left"><button class="fth-btn" id="fe-big" aria-label="크게 보기">${f.orig ? formPic(f, 300) : formThumb(spec, 300)}</button>
        ${f.orig ? `<div class="row" style="gap:6px;margin-top:10px;flex-wrap:wrap"><span class="small muted"><b>원본 모양 그대로</b> 빈 양식 미리보기</span>${f.orig.kind === "lf" ? `<a class="btn sm" href="${apiUrl(`forms/${f.id}/fill/preview`)}&inline=1" target="_blank" rel="noopener">PDF</a><a class="btn sm" href="${apiUrl(`forms/${f.id}/fill/preview`)}&fmt=pptx">PPT</a><a class="btn sm" href="${apiUrl(`forms/${f.id}/fill/preview`)}&fmt=xlsx">엑셀</a>` : `<a class="btn sm" href="${apiUrl(`forms/${f.id}/fill/preview`)}">${esc(f.orig.ext.toUpperCase())}</a>`}</div>
        <details class="small" style="margin-top:8px"><summary class="muted">대체용 MRS 모양 미리보기</summary><div class="row" style="gap:6px;margin-top:6px;flex-wrap:wrap"><button class="btn sm" data-pv="pdf">PDF</button><button class="btn sm" data-pv="pptx">PPT</button><button class="btn sm" data-pv="xlsx">엑셀</button></div></details>`
          : `<div class="row" style="gap:6px;margin-top:10px;flex-wrap:wrap"><span class="small muted">예시 내용으로 미리보기</span><button class="btn sm" data-pv="pdf">PDF</button><button class="btn sm" data-pv="pptx">PPT</button><button class="btn sm" data-pv="xlsx">엑셀</button></div>`}
        ${ed ? `<h3 style="margin-top:18px">AI 와 대화하며 수정</h3>${H.ai && f.has_source ? `<button class="btn sm" id="fe-deep" style="width:100%;margin-bottom:8px">✦ AI 로 원본 다시 깊게 분석${f.deep?.analysis ? "" : " (아직 분석 전)"}</button>` : ""}${H.ai ? `${(f.chat || []).length ? `<div class="ai-chat" id="fe-chat">${f.chat.map((c) => `<div class="me">${esc(c.cmd)}</div><div class="bot">${(c.changes || []).map((x) => "✓ " + esc(x)).join("<br>") || "변경 없음"}${(c.not_done || []).length ? `<div class="nd">${c.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : ""}</div>`).join("")}</div>` : '<p class="small muted">이전 대화를 기억합니다. "아까 그 표", "원본처럼" 같은 말도 알아듣습니다. 번호는 오른쪽 구성의 번호입니다.</p>'}
          <textarea id="fe-ai" rows="3" placeholder="예: 원본 엑셀처럼 3장으로 나눠 줘 / 2번 표에 '계약 번호' 칸 추가 (Ctrl+Enter 로 보내기)"></textarea>
          <div class="row" style="gap:4px;flex-wrap:wrap;margin-top:6px">${["색을 남색으로 바꿔 줘", "서명 칸 이름을 '고객사 확인'으로", "장비 표에 설치 위치 칸 추가", "육안 점검을 다음 장에서 시작"].map((x) => `<button class="btn sm ghost" data-ex="${esc(x)}">${esc(x)}</button>`).join("")}</div>
          <button class="btn primary" id="fe-ai-go" style="margin-top:8px;width:100%">AI 에게 보내기</button><p class="small muted">AI 가 고친 결과를 전/후 그림으로 먼저 보여 드리고, [적용]을 눌러야 저장됩니다. 적용한 뒤에도 수정 기록에서 되돌릴 수 있습니다.</p>` : '<p class="small muted">AI 키가 없어 AI 명령을 쓸 수 없습니다. 오른쪽에서 직접 고치세요.</p>'}` : ""}
        <h3 style="margin-top:18px">수정 기록</h3>${f.history.length ? `<div class="fe-hist">${f.history.map((h, i) => `<div class="row small"><span class="grow">${esc(h.at)} ${esc(h.by)}<br><span class="muted">${esc(h.note)} 이전</span></span>${ed ? `<button class="btn sm" data-rs="${i}">되돌리기</button>` : ""}</div>`).join("")}</div>` : '<p class="small muted">아직 수정 기록이 없습니다.</p>'}
      </div>
      <div class="card">${f.orig ? `<div class="hint-box" style="margin-bottom:12px">${I.info}<span><b>이 양식은 올린 원본 모양 그대로 만듭니다.</b> 보고서를 만들면 왼쪽 그림과 같은 모양(원본 ${esc(f.orig.ext.toUpperCase())}${f.orig.pages ? " " + f.orig.pages + "쪽" : ""})에 로그 값이 들어간 파일이 나옵니다. 값을 넣을 칸은 아래 <b>[원본 그대로 채우기]</b>에서 고칩니다. 이 아래 구성(제목·섹션)은 원본으로 만들지 못할 때만 쓰는 <b>대체용 MRS 모양</b>입니다.</span></div>` : ""}<div class="grid g2">
        <div><label class="f">양식 이름</label><input type="text" id="fe-name" value="${esc(f.name)}" ${ed ? "" : "readonly"}></div>
        <div><label class="f">문서 제목</label><input type="text" id="fe-title" value="${esc(spec.title)}" ${ed ? "" : "readonly"}></div>
        <div><label class="f">부제</label><input type="text" id="fe-sub" value="${esc(spec.subtitle)}" ${ed ? "" : "readonly"}></div>
        <div><label class="f">강조 색</label><div class="row" style="gap:6px;margin-top:4px">${Object.entries(FORM_ACCENT).map(([k, c]) => `<button class="swatch ${spec.accent === k ? "on" : ""}" data-ac="${k}" style="background:${c}" aria-label="${k}" ${ed ? "" : "disabled"}></button>`).join("")}</div></div>
        <div><label class="f">고객 전용</label><select id="fe-cust" ${ed ? "" : "disabled"}><option value="">공용</option>${custs.map((c) => `<option value="${c.id}" ${c.id === f.customer_id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
        <div><label class="f">보고서 종류</label><select id="fe-type" ${ed ? "" : "disabled"}><option value="">모든 보고서</option>${Object.entries(S.catalog.report_types).filter(([k]) => k !== "custom").map(([k, l]) => `<option value="${k}" ${k === f.report_type ? "selected" : ""}>${l}</option>`).join("")}</select></div></div>
        <div class="fsec" style="margin-top:14px"><div class="row"><b>제출 회사</b><span class="small muted">이 양식으로 낸 보고서의 머리말·바닥글·서명 칸에 나오는 회사</span></div>
          <div class="row" style="gap:16px;margin-top:6px"><label class="row small" style="gap:6px"><input type="radio" name="fe-co" value="self" ${co ? "" : "checked"} ${ed ? "" : "disabled"}> 자사 (DATANEX · 시스템 설정의 회사 정보)</label>
            <label class="row small" style="gap:6px"><input type="radio" name="fe-co" value="other" ${co ? "checked" : ""} ${ed ? "" : "disabled"}> 다른 회사 이름으로 제출</label></div>
          ${co ? `<div class="grid g2" style="margin-top:8px">
            <div><label class="f">회사명 <span class="req">*</span></label><input type="text" data-co="name" value="${esc(co.name || "")}" placeholder="예: OO정보통신" ${ed ? "" : "readonly"}></div>
            <div><label class="f">주소</label><input type="text" data-co="address" value="${esc(co.address || "")}" ${ed ? "" : "readonly"}></div>
            <div><label class="f">대표 전화 <span class="small muted">(비우면 엔지니어 연락처)</span></label><input type="text" data-co="tel" value="${esc(co.tel || "")}" ${ed ? "" : "readonly"}></div>
            <div><label class="f">이메일 <span class="small muted">(비우면 엔지니어 이메일)</span></label><input type="text" data-co="email" value="${esc(co.email || "")}" ${ed ? "" : "readonly"}></div></div>
            <label class="f">로고 <span class="small muted">(선택, PNG·JPG. 없으면 회사명을 글자로 넣습니다)</span></label>
            <div class="row" style="gap:10px;align-items:center"><div class="sign-pv">${co.logo ? `<img src="${apiUrl("forms/logo/" + co.logo)}" alt="${esc(co.name)} 로고">` : '<span class="small muted">로고 없음</span>'}</div>
              ${ed ? `<input type="file" id="fe-logo" accept="image/png,image/jpeg" aria-label="로고 파일">${co.logo ? '<button class="btn sm ghost danger" id="fe-logo-rm">로고 빼기</button>' : ""}` : ""}</div>
            ${!co.name ? '<p class="small" style="color:var(--amber-t)">회사명을 적어야 다른 회사로 저장됩니다.</p>' : ""}` : ""}
        </div>
        ${f.has_source ? '<div id="fe-fill"></div>' : ""}
        ${formVariantBox(f, ed)}
        ${formDeepView(f)}
        <div class="fsec" style="margin-top:8px"><div class="row"><b>작성 시 입력 칸</b><span class="small muted">로그로 알 수 없어 엔지니어가 보고서를 만들 때 채우는 칸. 같은 고객의 다음 보고서에는 지난 값이 이어집니다</span></div>
          <textarea id="fe-inputs" rows="${Math.min(12, (spec.inputs || []).length + 2)}" placeholder="키 | 이름 | 장비별 또는 보고서 | 기본값(선택)   예: cpu | CPU | 장비별" ${ed ? "" : "readonly"}>${esc((spec.inputs || []).map((x) => [x.key, x.label, x.scope === "eq" ? "장비별" : "보고서", (x.multi ? "여러줄 " : "") + (x.default || "")].join(" | ").replace(/ \| $/, "")).join("\n"))}</textarea>
          <p class="small muted">양식 안에서는 장비별 칸을 {{eq.in.키}}, 보고서 칸을 {{in.키}} 로 씁니다. 줄 수가 달라지는 표(점검 이력·LUN·IP 등)는 '고정된 줄'을 비운 표로 두면 보고서 화면에서 줄을 넣습니다.</p></div>
        <h3 style="margin-top:16px">구성 <span class="small muted">(위에서 아래 순서로 그려집니다)</span></h3>
        <div id="fe-secs">${spec.sections.map(secHtml).join("")}</div>
        ${ed ? `<div class="row" style="gap:6px;margin-top:8px"><select id="fe-addt" style="width:auto">${Object.entries(FORM_SEC).map(([k, l]) => `<option value="${k}">${l}</option>`).join("")}</select><button class="btn sm" id="fe-add">＋ 섹션 추가</button><button class="btn sm ghost right" id="fe-json">고급: 설계 JSON</button></div>` : ""}
        <details style="margin-top:14px"><summary class="small">쓸 수 있는 {{치환자}} 보기</summary><table class="t" style="margin-top:6px">${Object.entries(H.placeholders).filter(([k]) => !/^eq\d|eqN/.test(k)).map(([k, d]) => `<tr><td class="mono small">{{${esc(k)}}}</td><td class="small">${esc(d)}</td></tr>`).join("")}
          ${Object.entries(H.eq).map(([k, d]) => `<tr><td class="mono small">{{${esc(k)}}}</td><td class="small">${esc(d)} <span class="muted">(장비마다 한 줄 표에서)</span></td></tr>`).join("")}</table></details>
      </div></div>`;
    bind();
  };
  const mark = () => { dirty = true; const d = $("#fe-dirty"); if (d) d.textContent = "● 저장하지 않은 변경"; const t = $("#fe-big"); if (t && !f.orig) t.innerHTML = formThumb(spec, 300); };
  const save = async (note) => { const r = await api("forms/" + id, { method: "PUT", body: { name: $("#fe-name").value.trim(), customer_id: +$("#fe-cust").value || null, report_type: $("#fe-type").value, spec, note } }); Object.assign(f, r); spec = JSON.parse(JSON.stringify(r.spec)); dirty = false; return r; };
  const bind = () => {
    $("#fe-var") && ($("#fe-var").onclick = (e) => busy(e.target, async () => { e.target.innerHTML = '<span class="spin"></span> 변형본을 만들고 있습니다 (AI 의견 포함, 1~3분)…'; const v = await api(`forms/${id}/variant`, { method: "POST", body: {} }); toast(`MRS 디자인 변형본 '${v.name}'을 만들었습니다. 원본 모양 양식과 함께 양식 선택에 보입니다.${v.ai_note && v.ai_note.by !== "ai" ? " " + v.ai_note.why : ""}`, "ok"); location.hash = "#/templates/" + v.id; }));
    $("#fe-fill") && formFill(f, $("#fe-fill"), ed, async () => { Object.assign(f, await api("forms/" + id)); if (!dirty) { spec = JSON.parse(JSON.stringify(f.spec)); draw(); } });
    $("#fe-big").onclick = () => formThumbBig({ ...f, spec });
    $$("[data-pv]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { if (dirty && ed) { await save("미리보기 전 저장"); draw(); } window.open(apiUrl(`forms/${id}/preview`) + "&fmt=" + b.dataset.pv, b.dataset.pv === "pdf" ? "_blank" : "_self"); }));
    if (!ed) return;
    $("#fe-save").onclick = (e) => busy(e.target, async () => { await save("직접 수정"); toast("저장했습니다.", "ok"); draw(); });
    $("#fe-title").oninput = (e) => { spec.title = e.target.value; mark(); };
    $("#fe-sub").oninput = (e) => { spec.subtitle = e.target.value; mark(); };
    $("#fe-inputs").oninput = (e) => { spec.inputs = e.target.value.split("\n").map((l) => l.split("|").map((c) => c.trim())).filter((r) => /^[a-z][a-z0-9_]*$/.test(r[0] || "")).map((r) => { const d = r[3] || "", multi = /^여러줄/.test(d); return { key: r[0], label: r[1] || r[0], scope: /장비|eq/.test(r[2] || "") ? "eq" : "report", ...(multi ? { multi: true } : {}), ...(d.replace(/^여러줄\s*/, "") ? { default: d.replace(/^여러줄\s*/, "") } : {}) }; }); mark(); };
    $("#fe-deep") && ($("#fe-deep").onclick = async () => {
      if (!(await confirmBox("원본 샘플을 AI 가 처음부터 다시 깊게 분석해 양식을 새로 만듭니다 (3~10분). 지금 구성은 수정 기록에 남아 되돌릴 수 있습니다. 진행할까요?"))) return;
      if (dirty) await save("AI 깊은 분석 전 저장");
      const m = modal(`<h3>AI 깊은 분석</h3><div id="fdeep-box"></div><p class="small muted">창을 닫지 말고 기다려 주세요.</p>`);
      try { await formDeepRun(id, $("#fe-ai") ? $("#fe-ai").value.trim() : "", $("#fdeep-box", m)); m.remove(); toast("AI 가 양식을 다시 만들었습니다.", "ok"); } catch (e) { m.remove(); toast(e.message, "err"); }
      route();
    });
    ["#fe-name", "#fe-cust", "#fe-type"].forEach((s) => $(s).addEventListener("change", mark));
    $$('[name="fe-co"]', v).forEach((r) => r.onchange = () => { if (r.value === "other") spec.company = { mode: "other", name: "", ...(spec.company || {}) }; else delete spec.company; mark(); draw(); });
    $$("[data-co]", v).forEach((el) => el.oninput = () => { spec.company[el.dataset.co] = el.value; mark(); });
    $("#fe-logo") && ($("#fe-logo").onchange = (e) => busy(e.target, async () => {
      const file = e.target.files[0]; if (!file) return; const fd = new FormData(); fd.append("file", file);
      const r = await api("forms/logo", { method: "POST", form: fd }); spec.company.logo = r.logo; mark(); draw(); toast("로고를 넣었습니다. [저장]을 눌러 확정하세요.", "ok");
    }));
    $("#fe-logo-rm") && ($("#fe-logo-rm").onclick = () => { delete spec.company.logo; mark(); draw(); });
    $$("[data-ac]", v).forEach((b) => b.onclick = () => { spec.accent = b.dataset.ac; $$("[data-ac]", v).forEach((x) => x.classList.toggle("on", x === b)); mark(); });
    $$("[data-f]", v).forEach((el) => {
      const ev = el.type === "checkbox" ? "change" : "input";
      el.addEventListener(ev, () => {
        const s = spec.sections[+el.dataset.i], k = el.dataset.f;
        if (k === "kvrows") s.rows = unl(el.value).map((r) => [r[0] || "", r.slice(1).join(" | ")]);
        else if (k === "cols") s.cols = el.checked ? 2 : 1;
        else if (k === "columns") s.columns = el.value.split("|").map((c) => c.trim()).filter((c, j, a) => c || j < a.length - 1);
        else if (k === "row") s.row = el.value.split("|").map((c) => c.trim());
        else if (k === "rows") s.rows = unl(el.value);
        else if (k === "size") s.size = Math.max(0.2, Math.min(30, +el.value || 1));
        else if (k === "clines") s.lines = el.value.split("\n").map((x) => x.trim()).filter(Boolean).slice(0, 4);
        else if (k === "history") { if (el.checked) s.history = true; else delete s.history; }
        else if (k === "dcols") { const c = el.value.split("|").map((x) => x.split("=").map((y) => y.trim())).filter((x) => x.length === 2 && x[1]); if (c.length) s.columns = c; else delete s.columns; }
        else if (k === "unitgb") { if (el.checked) s.unit = "gb"; else delete s.unit; }
        else if (k === "limit") s.limit = Math.max(1, Math.min(50, +el.value || 10));
        else if (k === "engineer_sign") { if (el.checked) s.engineer_sign = true; else delete s.engineer_sign; }
        else if (k === "repeat") { s.repeat = el.checked ? "equipment" : undefined; if (el.checked && !s.row) s.row = s.columns.map(() => ""); mark(); return draw(); }
        else s[k] = el.value;
        mark();
      });
    });
    $$("[data-vk]", v).forEach((el) => el.onchange = () => { const s = spec.sections[+el.dataset.i]; s.items = $$(`[data-vk][data-i="${el.dataset.i}"]`, v).filter((x) => x.checked).map((x) => x.dataset.vk); mark(); });
    $$("[data-vl]", v).forEach((el) => el.oninput = () => { const s = spec.sections[+el.dataset.i]; s.labels = s.labels || {}; if (el.value.trim()) s.labels[el.dataset.vl] = el.value.trim(); else delete s.labels[el.dataset.vl]; mark(); });
    $$("[data-sz]", v).forEach((b) => b.onclick = () => { spec.sections[+b.dataset.i].size = +b.dataset.sz; mark(); draw(); });
    $$("[data-mv]", v).forEach((b) => b.onclick = () => { const i = +b.dataset.mv, j = i + +b.dataset.d; if (j < 0 || j >= spec.sections.length) return; [spec.sections[i], spec.sections[j]] = [spec.sections[j], spec.sections[i]]; dirty = true; draw(); });
    $$("[data-rm]", v).forEach((b) => b.onclick = () => { spec.sections.splice(+b.dataset.rm, 1); dirty = true; draw(); });
    $("#fe-add").onclick = () => {
      const t = $("#fe-addt").value;
      if (t === "cover") { if (!spec.sections.some((x) => x.type === "cover")) spec.sections.unshift({ type: "cover", title: "", lines: [] }); dirty = true; draw(); return; }
      spec.sections.push({ heading: { type: t, text: "새 제목" }, kv: { type: t, title: "", cols: 1, rows: [["항목", ""]] }, table: { type: t, title: "", columns: ["항목", "내용"], rows: [] }, text: { type: t, title: "", text: "" }, spacer: { type: t, size: 1 } }[t] || { type: t, title: t === "page_break" ? undefined : FORM_SEC[t] });
      dirty = true; draw(); $("#fe-secs").lastElementChild?.scrollIntoView({ block: "center" });
    };
    $("#fe-json").onclick = () => {
      const m = modal(`<h3>양식 설계 (JSON)</h3><p class="small muted">익숙한 분만 고치세요. 저장하면 형식을 검사해 맞지 않는 부분은 빼고 저장합니다.</p><textarea id="fj" class="mono" rows="22" style="font-size:12px">${esc(JSON.stringify(spec, null, 2))}</textarea>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="fj-ok">적용</button></div>`, "wide");
      $("#fj-ok", m).onclick = () => { try { spec = JSON.parse($("#fj", m).value); m.remove(); dirty = true; draw(); } catch (e) { toast("JSON 형식 오류: " + e.message, "err"); } };
    };
    $$("[data-ex]", v).forEach((b) => b.onclick = () => { const t = $("#fe-ai"); t.value = (t.value ? t.value + "\n" : "") + b.dataset.ex; t.focus(); });
    $("#fe-ai-go") && ($("#fe-ai-go").onclick = (e) => busy(e.target, async () => {
      const cmd = $("#fe-ai").value.trim(); if (!cmd) throw new Error("AI 에게 시킬 수정 내용을 적어 주세요.");
      if (dirty) await save("AI 수정 전 저장");
      e.target.innerHTML = '<span class="spin"></span> AI 가 원본과 현재 양식을 보고 고치는 중… (1분 정도)';
      const r = await api(`forms/${id}/ai-edit`, { method: "POST", body: { instruction: cmd } });
      const w = Math.min(300, Math.floor((innerWidth - 120) / 2));
      const m = modal(`<h3>AI 수정 제안</h3><div class="small muted" style="margin-bottom:8px">요청: ${esc(cmd)}</div>
        <div class="row" style="gap:16px;justify-content:center;align-items:flex-start;flex-wrap:wrap"><div><div class="small muted" style="text-align:center">지금</div>${formThumb(spec, w)}</div><div><div class="small" style="text-align:center"><b>AI 제안</b></div>${formThumb(r.spec, w)}</div></div>
        <div class="ai-chat" style="margin-top:12px"><div class="bot">${r.changes.map((x) => "✓ " + esc(x)).join("<br>") || "바꾼 내용이 없습니다."}${r.not_done.length ? `<div class="nd">${r.not_done.map((x) => "△ " + esc(x)).join("<br>")}</div>` : ""}</div></div>
        <details style="margin-top:8px"><summary class="small">제안된 구성 (번호)</summary><pre class="small" style="white-space:pre-wrap">${esc(r.outline)}</pre></details>
        <div class="actions"><button class="btn" data-close>적용 안 함</button><button class="btn" id="ap-pdf">PDF 로 미리보기</button><button class="btn primary" id="ap-ok">적용</button></div>`, "wide");
      $("#ap-pdf", m).onclick = (ev) => busy(ev.target, async () => {
        const res = await fetch(apiUrl("forms/preview"), { method: "POST", credentials: "same-origin", headers: { "X-MRS": "1", "Content-Type": "text/plain" }, body: "b64:" + btoa(unescape(encodeURIComponent(JSON.stringify({ spec: r.spec, fmt: "pdf", name: f.name })))) });
        if (!res.ok) throw new Error("미리보기를 만들지 못했습니다."); window.open(URL.createObjectURL(await res.blob()), "_blank");
      });
      $("#ap-ok", m).onclick = (ev) => busy(ev.target, async () => {
        const x = await api("forms/" + id, { method: "PUT", body: { spec: r.spec, ai: { cmd, changes: r.changes, not_done: r.not_done, model: r.model } } });
        Object.assign(f, x); spec = JSON.parse(JSON.stringify(x.spec)); dirty = false; m.remove(); toast("AI 제안을 적용했습니다.", "ok"); draw();
        const c = $("#fe-chat"); if (c) c.scrollTop = c.scrollHeight;
      });
    }));
    $("#fe-ai") && $("#fe-ai").addEventListener("keydown", (e) => { if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $("#fe-ai-go").click(); } });
    { const c = $("#fe-chat"); if (c) c.scrollTop = c.scrollHeight; }
    $$("[data-rs]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { if (!(await confirmBox("이 시점의 설계로 되돌릴까요? (지금 설계도 기록에 남습니다)"))) return; const r = await api(`forms/${id}/restore`, { method: "POST", body: { index: +b.dataset.rs } }); Object.assign(f, r); spec = JSON.parse(JSON.stringify(r.spec)); dirty = false; toast("되돌렸습니다.", "ok"); draw(); }));
  };
  draw();
}

/* 예전 방식: 고객 PPT·엑셀 파일에 {{치환자}}를 직접 넣어 올리는 양식 */
async function legacyTemplates(v) {
  const [tpls, ph, custs] = await Promise.all([api("templates"), api("templates/placeholders"), api("customers")]);
  const cname = Object.fromEntries(custs.map((c) => [c.id, c.name]));
  const ed = can("template.manage");
  v.innerHTML = `<div class="grid" style="grid-template-columns:1fr minmax(280px,380px);align-items:start" id="tg">
    <div class="card"><div class="row"><h3 style="margin:0">등록된 고객 전용 양식</h3>${ed ? '<button class="btn primary sm right" id="new-t">＋ 양식 등록</button>' : ""}</div>
      <table class="t" style="margin-top:12px"><thead><tr><th>양식</th><th>고객</th><th>종류</th><th>치환자</th><th></th></tr></thead><tbody>
      ${tpls.map((t) => `<tr><td><b><span class="ti-i">${t.file_format === "pptx" ? I.slide : I.sheet}</span> ${esc(t.name)}</b><div class="small muted">${esc(t.original_name)} · ${dt(t.updated_at)}</div></td><td>${esc(cname[t.customer_id] || "공용")}</td>
        <td>${esc(S.catalog.report_types[t.report_type] || t.report_type)}</td><td class="small">${t.placeholders.length}개</td>
        <td style="white-space:nowrap"><a class="btn sm" href="${apiUrl(`templates/${t.id}/download`)}">⬇</a>${ed ? `<button class="btn sm" data-et="${t.id}">수정</button><button class="btn sm danger" data-rt="${t.id}">삭제</button>` : ""}</td></tr>`).join("") || '<tr><td colspan="5" class="muted">등록된 양식이 없습니다.</td></tr>'}</tbody></table></div>
    <div class="card"><h3>양식 작성 방법</h3><p class="small muted">고객 전용 양식(PPT/엑셀)의 원하는 위치에 <code>{{치환자}}</code>를 입력해 등록하면, 보고서 생성 시 자동으로 값이 채워집니다. 표준 PPT·엑셀도 항상 함께 생성됩니다.</p>
      <table class="t">${Object.entries(ph).map(([k, d]) => `<tr><td class="mono small">{{${esc(k)}}}</td><td class="small">${esc(d)}</td></tr>`).join("")}</table></div></div>`;
  if (innerWidth < 1000) $("#tg", v).style.gridTemplateColumns = "1fr";
  const form = (t) => {
    const m = modal(`<h3>${t ? "양식 수정" : "고객 전용 양식 등록"}</h3><label class="f">양식 이름 <span class="req">*</span></label><input type="text" id="tn" value="${esc(t?.name || "")}">
      <div class="grid g2"><div><label class="f">고객 (비우면 공용)</label><select id="tc"><option value="">공용</option>${custs.map((c) => `<option value="${c.id}" ${t?.customer_id === c.id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}</select></div>
      <div><label class="f">보고서 종류</label><select id="tr">${Object.entries(S.catalog.report_types).map(([k, l]) => `<option value="${k}" ${t?.report_type === k ? "selected" : ""}>${l}</option>`).join("")}</select></div></div>
      <label class="f">설명</label><input type="text" id="td" value="${esc(t?.description || "")}">
      <label class="f">파일 (.pptx / .xlsx) ${t ? "(교체 시에만)" : '<span class="req">*</span>'}</label><div class="drop" id="tdrop"><b id="tfn">파일을 끌어다 놓거나 클릭</b><input type="file" id="tf" accept=".pptx,.xlsx" hidden></div>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="ts">저장</button></div>`);
    let file = null;
    setupDrop($("#tdrop", m), $("#tf", m), (fs) => { file = fs[0]; $("#tfn", m).textContent = "📎 " + file.name; });
    $("#ts", m).onclick = (e) => busy(e.target, async () => {
      const fd = new FormData(); fd.append("name", $("#tn", m).value); fd.append("report_type", $("#tr", m).value); if ($("#tc", m).value) fd.append("customer_id", $("#tc", m).value);
      fd.append("description", $("#td", m).value); if (file) fd.append("file", file); else if (!t) throw new Error("파일을 선택하세요.");
      const r = await api(t ? "templates/" + t.id : "templates", { method: t ? "PUT" : "POST", form: fd });
      m.remove(); toast(`저장되었습니다. 치환자 ${r.placeholders.length}개 인식`, "ok"); route();
    });
  };
  $("#new-t", v) && ($("#new-t", v).onclick = () => form(null));
  $$("[data-et]", v).forEach((b) => b.onclick = () => form(tpls.find((t) => t.id === +b.dataset.et)));
  $$("[data-rt]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("양식을 삭제할까요?")) { await api("templates/" + b.dataset.rt, { method: "DELETE" }); route(); } });
}

/* ===== 원본 그대로 채우기: 올린 양식 파일(PPT·엑셀·워드·PDF)의 어느 칸에 어떤 값을 넣는지 보고 고침 (2026-12-11) =====
   넣을 값: 비워 두면 원본 글 그대로 · {{이름}} 은 보고서 값 · 글자를 그대로 적어도 됨 */
async function formFill(f, box, ed, changed) {
  let F; try { F = await api(`forms/${f.id}/fill`); } catch (e) { box.innerHTML = `<div class="fsec"><b>원본 그대로 채우기</b><p class="small" style="color:var(--red-t)">${esc(e.message)}</p></div>`; return; }
  let all = false, dirty = false;
  const ACT = { keep: "원본 글 그대로", fill: "값 넣기", blank: "빈칸으로", del: "줄 지움" };
  const act = (c) => c.map === undefined ? "keep" : c.map === false ? "del" : c.map === "" ? "blank" : "fill";
  const cells = () => { const o = []; F.blocks.forEach((b) => { if (b.kind === "p") o.push(b); else b.rows.forEach((r) => { if (F.rows.some((x) => x.tbl === b.id && r.r >= x.row && r.r <= x.end)) return; r.cells.forEach((c) => o.push({ ...c, loc: b.loc, ref: c })); }); }); return o; };
  const find = (id) => { for (const b of F.blocks) { if (b.kind === "p") { if (b.id === id) return b; } else for (const r of b.rows) for (const c of r.cells) if (c.id === id) return c; } return null; };
  const head = (rule, k) => { const b = F.blocks.find((x) => x.id === rule.tbl); const r = b && b.rows.find((x) => x.r === rule.head); const c = r && r.cells.find((x) => x.k === String(k)); return c ? c.text : ""; };
  const where = (c) => { const m = /\.t(\d+)\.r(\d+)\.c(\d+)$/.exec(c.id) || /^x\d+\.([A-Z]+\d+)$/.exec(c.id); return esc(c.loc) + (m ? (m.length === 2 ? " · " + m[1] : ` · 표 ${+m[1] + 1} ${+m[2] + 1}줄 ${+m[3] + 1}칸`) : ""); };
  const say = (t) => String(t).replace(/\{\{\s*([^}]+?)\s*\}\}/g, (m, k) => "[" + String((/^chk\..+\.(ok|bad|na)$/.test(k) ? String(F.keys[k.replace(/\.(ok|bad|na)$/, ".ok")] || k).replace(/:.*$/, "") + ({ ok: " 정상", bad: " 비정상", na: " N/A" })[k.split(".").pop()] + "이면 ■" : "") || F.keys[k] || (/^in\./.test(k) ? "작성 시 입력: " + (F.inputs[k.slice(3)] || k.slice(3)) : /^eq\d+_/.test(k) ? k.replace(/^eq(\d+)_.*/, "$1번째 장비 ") + String(F.keys[k.replace(/^eq\d+_/, "eq1_")] || k).replace(/^첫 장비 /, "").replace(/ \(eq2_.*$/, "") : k)).replace(/ \(eq2_.*$/, "").replace(/:.*$/, "") + "]"); // {{이름}} 을 우리말로 풀어 보여 줌
  const draw = () => {
    const on = F.mode === "original", list = cells().filter((c) => all || c.map !== undefined);
    box.innerHTML = `<div class="fsec ffill" style="margin-top:8px"><div class="row"><b>원본 그대로 채우기</b><span class="chip ${on ? "normal" : "gray"}">${on ? "켜짐" : "꺼짐"}</span><span class="small muted">보고서를 만들 때 올린 양식 파일(${esc(F.ext.toUpperCase())})의 모양은 그대로 두고 값만 넣습니다${F.lf ? ` (${F.ext === "pdf" ? "PDF" : "사진"} 양식은 같은 모양의 PPT·엑셀·PDF 세 가지로 나옵니다)` : ""}</span></div>
      ${F.vision ? `<div class="hint-box ff-vis" style="margin-top:6px">${I.info}<span>AI 가 스캔·사진 ${F.vision.pages}쪽을 보고 표·글·선의 자리를 읽어 만든 배치입니다 (${esc(F.vision.at)}). 원본 그림은 깔지 않습니다. ${F.vision.unread.length ? `확실히 읽지 못한 곳: ${F.vision.unread.map(esc).join(" · ")} — 예시 값으로 받아 원본과 대조하세요.` : "예시 값으로 받아 원본과 대조해 보세요."}</span>${ed && F.vision_can ? '<button class="btn sm" id="ff-vis">AI 로 다시 읽기</button>' : ""}</div>` : ""}
      ${!F.can ? (F.vision_can ? `<p class="small muted">스캔·사진 양식입니다. AI 가 표·글·선의 자리를 읽으면 원본 모양 그대로(그림으로 깔지 않고) PPT·엑셀·PDF 로 만들 수 있습니다.</p>${ed ? '<button class="btn sm primary" id="ff-vis">AI 로 읽어 원본 모양 만들기</button>' : ""}` : '<p class="small muted">이 양식에는 원본 PPT·엑셀·워드·PDF(글자 정보가 있는 것) 파일이 없어 MRS 모양으로 그립니다. 원본 모양 그대로 받으려면 [고객 전용 양식 만들기]에서 파일을 올려 새로 만드세요. 스캔·사진 양식은 AI 키가 있고 AI 사용이 켜진 고객이면 AI 로 읽을 수 있습니다.</p>') : `
      <div class="row" style="gap:16px;margin-top:6px;flex-wrap:wrap"><label class="row small" style="gap:6px"><input type="radio" name="ff-mode" value="original" ${on ? "checked" : ""} ${ed ? "" : "disabled"}> 올린 양식 파일 그대로 (권장)</label>
        <label class="row small" style="gap:6px"><input type="radio" name="ff-mode" value="rebuild" ${on ? "" : "checked"} ${ed ? "" : "disabled"}> MRS 모양으로 다시 그리기 (아래 '구성'대로)</label></div>
      ${on ? `<div class="row" style="gap:6px;margin-top:8px;flex-wrap:wrap"><span class="small">값을 넣는 칸 <b>${F.stats.cells}</b>곳 · 목록 표 <b>${F.stats.rows}</b>개${F.stats.eq_blocks ? ` · 장비 ${F.stats.eq_blocks}대분 칸` : ""}</span><span class="right"></span>
        <a class="btn sm" id="ff-pv" href="${apiUrl(`forms/${f.id}/fill/preview`)}">⬇ 빈 양식(원본 모양) 받기</a>${F.lf ? `<a class="btn sm" id="ff-pv-pptx" href="${apiUrl(`forms/${f.id}/fill/preview`)}&fmt=pptx">⬇ PPT</a><a class="btn sm" id="ff-pv-xlsx" href="${apiUrl(`forms/${f.id}/fill/preview`)}&fmt=xlsx">⬇ 엑셀</a>` : ""}${ed ? '<button class="btn sm" id="ff-guess">규칙으로 다시 찾기</button><button class="btn sm primary" id="ff-save">채울 칸 저장</button>' : ""}</div>
      <p class="small muted" style="margin:6px 0">넣을 값은 로그와 등록 정보에서 확인된 것만 들어가고, 모르는 값은 빈칸으로 둡니다. 아래에 없는 글은 원본 그대로 나옵니다. ${F.ext === "pptx" && F.stats.eq_blocks === 1 ? "장비 칸이 한 벌인 양식이라, 장비가 여러 대면 그 장을 장비마다 복사합니다. " : ""}진단 의견이 칸보다 길면 글자를 줄이고, 그래도 넘치면 마지막에 이어지는 장을 붙입니다.</p>
      ${F.rows.map((r, i) => `<div class="ff-rule"><div class="row small" style="gap:8px;flex-wrap:wrap"><b>목록 표</b><select data-rl="${i}" ${ed ? "" : "disabled"}>${Object.entries(F.lists).map(([k, l]) => `<option value="${k}" ${k === r.list ? "selected" : ""}>${esc(l)}</option>`).join("")}</select><span class="muted">${esc((F.blocks.find((b) => b.id === r.tbl) || {}).loc || "")} · 견본 ${r.end - r.row + 1}줄을 실제 목록으로 바꿉니다${r.eq ? ` · ${r.eq}번째 장비만` : ""}</span>
          <label class="row" style="gap:4px">최대 <input type="number" data-rmax="${i}" value="${r.max || ""}" min="0" max="500" placeholder="모두" style="width:70px" ${ed ? "" : "readonly"}> 줄</label>${ed ? `<span class="right"></span><button class="btn sm ghost danger" data-rrm="${i}" title="이 표를 목록으로 채우지 않고 원본 그대로 둡니다">목록으로 채우지 않기</button>` : ""}</div>
        <div class="ff-cols">${Object.entries(r.cells).map(([k, t]) => `<label class="small"><span class="muted">${esc(head(r, k) || k + " 열")}</span><input type="text" list="ff-rk-${esc(r.list)}" data-rc="${i}" data-k="${esc(k)}" value="${esc(t)}" placeholder="빈칸" ${ed ? "" : "readonly"}></label>`).join("")}</div></div>`).join("")}
      <table class="t ff-t" style="margin-top:8px"><thead><tr><th>자리</th><th>원본에 적힌 글</th><th style="width:130px">어떻게</th><th>넣을 값</th></tr></thead><tbody>
        ${list.map((c) => { const a = act(c); return `<tr><td class="small muted">${where(c)}</td><td class="small ff-src">${esc(c.text) || '<span class="muted">(빈 칸)</span>'}</td>
          <td><select data-fa="${esc(c.id)}" ${ed && !c.f ? "" : "disabled"}>${Object.entries(ACT).filter(([k]) => k !== "del" || a === "del").map(([k, l]) => `<option value="${k}" ${k === a ? "selected" : ""}>${l}</option>`).join("")}</select></td>
          <td>${c.f ? '<span class="small muted">수식 칸 (건드리지 않음)</span>' : a === "fill" ? `<input type="text" list="ff-keys" data-fv="${esc(c.id)}" value="${esc(c.map)}" placeholder="{{customer_name}} 처럼 고르거나 글자를 적으세요" ${ed ? "" : "readonly"}><div class="small muted ff-say">${esc(say(c.map))}</div>` : a === "del" ? '<span class="small muted">위 의견이 길면 이어 쓰는 자리</span>' : ""}</td></tr>`; }).join("") || '<tr><td colspan="4" class="small muted">값을 넣는 칸이 없습니다. [원본의 모든 글 보기]를 켜고 값을 넣을 칸을 고르세요.</td></tr>'}</tbody></table>
      <label class="row small" style="gap:6px;margin-top:6px"><input type="checkbox" id="ff-all" ${all ? "checked" : ""}> 원본의 모든 글 보기 (값을 넣을 칸을 더 고를 때)</label>
      <datalist id="ff-keys">${Object.entries(F.keys).map(([k, l]) => `<option value="{{${esc(k)}}}">${esc(l)}</option>`).join("")}<option value="{{in.키}}">보고서를 만들 때 엔지니어가 적는 칸 (키는 영문 소문자)</option></datalist>
      ${Object.entries(F.row_keys).map(([n, ks]) => `<datalist id="ff-rk-${n}">${Object.entries(ks).map(([k, l]) => `<option value="{{${esc(k)}}}">${esc(l)}</option>`).join("")}</datalist>`).join("")}` : '<p class="small muted">지금은 아래 \'구성\'대로 MRS 가 새로 그립니다. 올린 양식의 모양 그대로 받으려면 위에서 [올린 양식 파일 그대로]를 고르세요.</p>'}`}</div>`;
    bind();
  };
  const map = () => { const m = { cells: {}, rows: F.rows, inputs: { ...F.inputs } }; F.blocks.forEach((b) => (b.kind === "p" ? [b] : b.rows.flatMap((r) => r.cells)).forEach((c) => { if (c.map !== undefined) m.cells[c.id] = c.map; })); return m; };
  const save = async () => { F = await api(`forms/${f.id}/fill`, { method: "PUT", body: { map: map() } }); dirty = false; };
  const bind = () => {
    $$('input[name="ff-mode"]', box).forEach((x) => x.onchange = async () => { try { if (dirty) await save(); F = await api(`forms/${f.id}/fill`, { method: "PUT", body: { mode: x.value } }); toast(x.value === "original" ? "이제 올린 양식 파일 그대로 값을 넣어 만듭니다." : "이제 MRS 모양으로 다시 그려 만듭니다.", "ok"); } catch (e) { toast(e.message, "err"); } draw(); changed && changed(); });
    const al = $("#ff-all", box); if (al) al.onchange = () => { all = al.checked; draw(); };
    $$("[data-fa]", box).forEach((x) => x.onchange = () => { const c = find(x.dataset.fa); if (!c) return; if (x.value === "keep") delete c.map; else c.map = x.value === "blank" ? "" : x.value === "del" ? false : (typeof c.map === "string" && c.map ? c.map : c.text); dirty = true; draw(); });
    $$("[data-fv]", box).forEach((x) => x.oninput = () => { const c = find(x.dataset.fv); if (c) { c.map = x.value; dirty = true; } });
    $$("[data-rc]", box).forEach((x) => x.oninput = () => { F.rows[+x.dataset.rc].cells[x.dataset.k] = x.value; dirty = true; });
    $$("[data-rl]", box).forEach((x) => x.onchange = () => { F.rows[+x.dataset.rl].list = x.value; dirty = true; draw(); });
    $$("[data-rmax]", box).forEach((x) => x.oninput = () => { F.rows[+x.dataset.rmax].max = +x.value || 0; dirty = true; });
    $$("[data-rrm]", box).forEach((x) => x.onclick = () => { F.rows.splice(+x.dataset.rrm, 1); dirty = true; draw(); });
    const sv = $("#ff-save", box); if (sv) sv.onclick = (e) => busy(e.target, async () => { await save(); toast("채울 칸을 저장했습니다. [빈 양식(원본 모양) 받기]로 확인해 보세요.", "ok"); draw(); changed && changed(); });
    const pv = $("#ff-pv", box); if (pv) pv.onclick = async (e) => { if (!dirty || !ed) return; e.preventDefault(); try { await save(); location.href = pv.href; } catch (err) { toast(err.message, "err"); } };
    const vs = $("#ff-vis", box); if (vs) vs.onclick = async (e) => { if (F.can && !await confirmBox("AI 가 스캔·사진 양식을 다시 읽습니다. 채울 칸도 새로 찾으므로 여기서 직접 고친 내용은 지워집니다. 계속할까요?", "다시 읽기")) return; busy(e.target, async () => { e.target.innerHTML = '<span class="spin"></span> AI 가 읽고 있습니다 (쪽마다 1분 안팎)…'; F = await api(`forms/${f.id}/vision`, { method: "POST" }); dirty = false; toast(`AI 가 ${F.vision.pages}쪽을 읽었습니다. 값을 넣을 칸 ${F.stats.cells}곳, 목록 표 ${F.stats.rows}개를 찾았습니다.${F.vision.unread.length ? ` 확실히 읽지 못한 곳 ${F.vision.unread.length}곳은 원본과 대조하세요.` : ""}`, "ok"); draw(); changed && changed(); }); };
    const gs = $("#ff-guess", box); if (gs) gs.onclick = async (e) => { if (!await confirmBox("채울 칸을 규칙으로 다시 찾습니다. 여기서 직접 고친 내용은 지워집니다. 계속할까요?", "다시 찾기")) return; busy(e.target, async () => { F = await api(`forms/${f.id}/fill/guess`, { method: "POST" }); dirty = false; toast(`값을 넣을 칸 ${F.stats.cells}곳, 목록 표 ${F.stats.rows}개를 찾았습니다.`, "ok"); draw(); }); };
  };
  draw();
}
