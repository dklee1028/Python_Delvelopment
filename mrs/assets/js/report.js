/* MRS 화면 · 점검 건 화면: 분석, 진단 의견, 육안 점검, 확정, 서명, 메일
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 보고서 상세(편집 워크플로) ─────────────────────────
async function pageReport(v, id) {
  let R = await api("reports/" + id);
  const C = S.catalog;
  const vis = JSON.parse(JSON.stringify(R.visual_inspection || {}));
  // 로그에서 이상이 보인 항목은 육안점검을 '비정상'으로 미리 채웁니다 (엔지니어가 확인 후 바꿀 수 있음)
  let auto = {};
  const nAuto = () => Object.values(auto).reduce((a, x) => a + Object.keys(x).length, 0); // 로그로 미리 표시한 항목 수
  const fillAuto = () => { auto = {}; R.equipments.forEach((e) => Object.entries(e.visual_hints || {}).forEach(([k, why]) => { (auto[e.id] = auto[e.id] || {})[k] = why; vis[e.id] = vis[e.id] || {}; if (!vis[e.id][k]) vis[e.id][k] = "비정상"; })); };
  fillAuto();
  const draw = () => {
    // 진행 단계 (2026-12-16 사용자 요청): AI 조언 → 진단 의견 검토·[저장] → ④ 육안 점검 → ⑤ 엔지니어 의견 → ⑥ [최종 확정]을 누를 때 보고서(PPT·엑셀·PDF) 생성 → ⑦ 발송
    const visLack = (R.missing || []).some((x) => /육안점검/.test(x)), finLack = (R.missing || []).includes("엔지니어 의견");
    const stage = R.status === "sent" ? 7 : R.status === "completed" ? 6 : !R.ai_advice ? 1 : !R.diagnosis_reviewed ? 2 : visLack ? 3 : finLack ? 4 : 5;
    const SG = R.sign || {}, signed = SG.status === "done";
    const FO = R.field_out, flow = ["로그 분석", "AI 진단 조언", "엔지니어 검토·저장", "육안 점검", "엔지니어 의견", "최종 확정·보고서 생성", SG.required ? "고객 서명·발송" : "메일 발송"];
    const noLog = R.equipments.filter((e) => !(e.log_ids || []).length).length, locked = !!R.locked || signed || ["completed", "sent"].includes(R.status), canRelog = can("report.edit") && !locked;
    const editable = can("report.edit") && !locked; // 최종 확정·발송·서명한 보고서는 읽기 전용 (정정본으로만)
    v.classList.toggle("rep-locked", locked);
    const docsBlock = `<div class="grid g2" style="margin-top:16px">
      <div class="card" id="sec-docs"><h3>${locked ? "🔒 완료된 문서" : "생성된 문서"} ${locked ? '<span class="chip normal" title="최종 확정한 문서입니다. 바꿀 수 없습니다">최종본</span>' : R.files.some((f) => !["sheet", "scan", "signed"].includes(f.kind)) ? '<span class="chip warning" title="아직 최종 확정 전의 검토용 문서입니다. 아래 ⑥에서 최종 확정하면 최종본으로 바뀌고 잠깁니다">검토본 · 확정 전</span>' : ""}</h3>${["completed", "sent"].includes(R.status) && R.can_log_reset ? (R.log_reset
        ? `<div class="reset-line done">${I.info}<span class="grow">이 고객의 로그 ${R.log_reset}건을 '지난 점검'으로 보관했습니다. 다음 보고서는 새로 넣은 로그로 시작합니다.</span><button class="btn sm ghost" id="r-reset-undo">되돌리기</button></div>`
        : `<div class="reset-line">${I.info}<span class="grow">이 점검이 끝났으면 <b>로그 초기화</b>를 누르세요. 이 고객 모든 장비의 로그를 지우지 않고 '지난 점검'으로 보관하고, 다음 보고서는 빈 칸에서 시작합니다.</span><button class="btn sm" id="r-reset">🔄 로그 초기화</button></div>`) : ""}${R.files.length ? `<div class="doc-list">${Object.values(R.files.reduce((g, f) => { const k = f.kind + "|" + f.filename.replace(/\.[^.]+$/, ""); (g[k] = g[k] || { name: f.filename.replace(/\.[^.]+$/, ""), kind: f.kind, at: f.created_at, files: [] }).files.push(f); return g; }, {})).map((d) => `<div class="doc-line${["sheet", "scan"].includes(d.kind) ? " scan" : ""}"><div class="grow doc-name" title="${esc(d.name)}"><b>${d.kind === "form" ? "고객 전용 양식" + (R.form?.name ? " · " + esc(R.form.name) : "") : d.kind === "custom" ? "고객 전용 양식" : FILE_KIND[d.kind] || "표준 보고서"}</b><span class="small muted">${["sheet", "scan"].includes(d.kind) ? esc([d.files[0].by, dt(d.at), d.files[0].pages ? d.files[0].pages + "쪽" : "", fmtBytes(d.files[0].size), d.files[0].note].filter(Boolean).join(" · ")) : dt(d.at)}</span></div>
        ${d.files.sort((a, b) => ["pptx", "xlsx", "pdf"].indexOf(a.format) - ["pptx", "xlsx", "pdf"].indexOf(b.format)).map((f) => `<a class="doc-fmt" href="${apiUrl(`reports/${R.id}/files/${f.id}`)}" title="${esc(f.filename)} 내려받기 (${fmtBytes(f.size)})" aria-label="${f.format.toUpperCase()} 내려받기"><span class="file-ico ${f.format}" aria-hidden="true">${f.format === "pptx" ? "PPT" : f.format === "xlsx" ? "XLS" : f.format === "pdf" ? "PDF" : f.format === "docx" ? "DOC" : "IMG"}</span></a>${["pdf", "jpg", "jpeg", "png"].includes(f.format) ? `<a class="btn sm view-btn" href="${apiUrl(`reports/${R.id}/files/${f.id}`)}&view=1" target="_blank" rel="noopener" aria-label="${f.format === "pdf" ? "PDF" : "사진"} 새 탭에서 보기">보기</a>` : ""}${d.kind === "sheet" && f.ai_read && f.ai_read.applied_at ? `<span class="chip normal" title="AI 가 읽은 값을 ${esc(f.ai_read.applied_by)} 님이 확인해 육안 점검에 반영 · ${esc(f.ai_read.applied_at)}">✓ 판독 반영</span>` : ""}${d.kind === "sheet" && editable && ["pdf", "jpg", "jpeg", "png"].includes(f.format) ? `<button class="btn sm" data-scanread="${f.id}" title="이 스캔을 AI 로 읽어 육안 점검 결과를 제안받습니다. 확인한 뒤에만 점검 건에 반영됩니다">🔎 자동 판독</button>` : ""}${d.kind === "sheet" && editable ? `<label class="btn sm ghost" tabindex="0" title="다른 파일로 바꿉니다">교체<input type="file" data-sheetrep="${f.id}" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" hidden></label><button class="btn sm ghost" data-sheetdet="${f.id}" title="보고서에서 떼어 고객의 스캔 파일에 남깁니다">떼기</button><button class="btn sm ghost" data-sheetdel="${f.id}" aria-label="${esc(f.filename)} 지우기">지우기</button>` : ""}${["signed", "scan"].includes(d.kind) && can("template.manage") ? `<button class="btn sm" data-asform="${f.id}" title="서명받은 이 문서를 이 고객의 양식으로 등록합니다. 등록한 뒤 칸·항목·순서를 고칠 수 있습니다">양식으로 등록</button>` : ""}`).join("")}</div>`).join("")}</div>` : '<div class="empty"><div class="big">📄</div>아직 생성된 문서가 없습니다. ③ 진단 의견을 확정해 [저장]하고, ④ 육안 점검과 ⑤ 엔지니어 의견을 넣은 뒤 ⑥ [최종 확정 · 보고서 생성]을 누르면 여기에 PPT·엑셀·PDF 최종본이 만들어집니다.</div>'}
        ${(R.revisions || []).length ? `<details class="revs"><summary>이전 판 ${R.revisions.length}개 (정정 전 파일)</summary>${R.revisions.map((x) => `<div class="rev"><div class="small"><b>R${x.revision === 0 ? "0 (처음 판)" : x.revision}</b> · ${dt(x.at)} · ${esc(x.by)}<div class="muted">정정 사유: ${esc(x.reason)}</div></div>
          ${x.files.map((f) => `<a class="small" href="${apiUrl(`reports/${R.id}/revisions/${x.id}/${f.idx}`)}">${esc(f.filename)}</a>`).join("<br>")}</div>`).join("")}</details>` : ""}
        <div class="sheet-line"><span class="grow small"><b>현장 점검표</b> <span class="muted">${locked ? "최종 확정한 보고서라 스캔을 더 붙이거나 바꿀 수 없습니다. 점검표는 열람용으로만 출력되고 기록이 남지 않습니다" : "인쇄해서 현장에서 체크·서명 → 스캔(사진)을 올리면 이 보고서에 붙습니다"}</span></span>
          <button class="btn sm" id="sheet-open">🖨️ ${locked ? "점검표 열람용 출력" : "현장용 출력"}</button>${R.loose_scans && editable ? `<button class="btn sm" id="scan-link" title="이 고객에 붙여 둔 스캔 중에서 골라 이 보고서에 연결합니다">🔗 올려 둔 스캔 연결 (${R.loose_scans})</button>` : ""}${editable ? `<label class="btn sm" tabindex="0">📎 스캔 올리기<input type="file" id="sheet-up" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*" hidden></label>` : ""}</div></div>
      <div class="card" id="sec-6"><h3>⑦ ${SG.required ? "고객 서명 · 메일 발송" : "고객 담당자 메일 발송"}</h3>
        ${R.approval?.required && ["completed", "sent"].includes(R.status) ? (R.approval.pending
          ? `<div class="hint-box" style="margin-bottom:10px">${I.warn}<span><b>팀장 승인 필요</b> · 종합 판정이 '위험'인 보고서는 팀장(또는 관리자)이 승인해야 고객에게 보낼 수 있습니다.${R.approval.can_approve ? "" : " 하루가 지나도 승인이 없으면 팀장에게 알림 메일이 갑니다."}</span></div>${R.approval.can_approve ? `<button class="btn" id="appr-btn">${I.ok} 내용 확인 · 승인</button> ` : ""}`
          : `<div class="small" style="margin-bottom:10px"><span class="chip normal">승인됨</span> ${esc(R.approval.approved_by)} · ${dt(R.approval.approved_at)}</div>`) : ""}
        ${signPanel(R)}
        ${["completed", "sent"].includes(R.status) && can("report.send") ? (R.approval?.pending && !R.approval.can_approve ? '<button class="btn primary" disabled title="팀장 승인 뒤에 보낼 수 있습니다">✉️ 메일로 보내기 (승인 대기)</button>' : SG.required && !signed ? `<button class="btn ghost sm" id="send-btn" title="서명 없이 일반 메일로 보냅니다">서명 없이 메일로 보내기</button>` : `<button class="btn ${signed ? "" : "primary"}" id="send-btn">✉️ ${signed ? "다른 분께도 메일 보내기" : "메일로 보내기"}</button>`) : '<div class="muted">최종 확정된 보고서만 발송할 수 있습니다.</div>'}
        ${R.mails.length ? `<div class="timeline" style="margin-top:14px">${R.mails.map((m) => `<div class="tl"><b>${m.status === "sent" ? "발송 완료" : "발송 실패"}</b> <span class="small muted">${dt(m.at)}</span><div class="small">${esc(m.to.join(", "))}</div>${m.error ? `<div class="small" style="color:var(--red-t)">${esc(m.error)}</div>` : ""}</div>`).join("")}</div>` : ""}
      </div>
    </div>`;
    v.innerHTML = `
    <div class="card"><div class="row"><div class="grow"><div class="small muted mono">${esc(R.report_no)}${R.revision ? ` <span class="chip warning">정정본 R${R.revision}</span>` : ""}</div><h2 style="font-size:22px">${esc(R.title)}</h2>
      ${R.revision ? `<div class="hint-box" style="margin-top:8px">${I.info}<span><b>정정 사유</b> · ${esc(R.revision_note || "-")}</span></div>` : ""}
      ${R.form ? `<div class="hint-box" style="margin-top:8px">${I.info}<span><b>고객 전용 양식</b> · ${esc(R.form.name)}${R.form.deleted ? " (삭제된 양식)" : ""} — 보고서를 만들면 표준 보고서와 함께 이 양식으로도 PPT·엑셀·PDF 가 만들어집니다.</span></div>` : ""}
      ${signed ? `<div class="hint-box lock" style="margin-top:8px">${I.ok}<span><b>고객 서명 완료</b> · ${esc(SG.signed_name)} · ${esc(SG.signed_at || "")} · ${esc(SG.method_label)} — 서명을 받은 보고서라 내용을 고칠 수 없습니다. 고쳐야 하면 <b>[정정본 만들기]</b>로 새 판을 만들고 서명을 다시 받으세요.</span></div>` : ""}
      ${locked && !signed ? `<div class="hint-box lock" style="margin-top:8px">${I.ok}<span><b>🔒 최종 확정한 보고서 · 읽기 전용</b>${R.status === "sent" ? " · 고객에게 발송함" : ""} — 내용·양식·로그·스캔을 바꿀 수 없습니다. 완료된 문서는 바로 아래 <b>[완료된 문서]</b>에 있습니다. 고쳐야 하면 <b>[정정본 만들기]</b>(관리자·팀장, 사유 필수)로 새 판을 여세요. 서명 받기와 메일 발송은 그대로 할 수 있습니다.</span></div>` : ""}
      <div class="row small" style="margin-top:6px">${chip(R.status, R.status_label)} ${SG.required ? signChip(SG) : ""} ${chip(R.overall_status || "normal", R.overall_label)} <span class="chip">${esc(R.report_type_label)}${R.work_subtype_label ? " · " + esc(R.work_subtype_label) : ""}</span>
      <span class="chip">📐 ${R.equipment_count}대</span><span class="muted">${esc(R.customer_name)} · ${R.report_type === "workplan" ? `작성일 ${esc(R.inspection_date)}` : R.inspection_date ? `점검일 ${esc(R.inspection_date)} <span title="점검일 근거">(${R.inspection_src === "log" ? "로그 수집일자" : "직접 입력"})</span>` : '<span class="chip warning" title="쓴 로그에서 수집 일자를 확인하지 못했습니다. 보관함에서 로그 수집 일시를 넣거나 [정보 수정]에서 점검일을 넣으세요">점검일 미확인</span>'} · 보고서 생성일 ${esc(R.created_date || "")}</span></div></div>
      ${editable ? '<button class="btn" id="edit-meta">✏️ 정보 수정</button>' : ""}${R.can_reopen ? '<button class="btn" id="reopen-r">정정본 만들기</button>' : ""}${can("report.delete") ? '<button class="btn danger" id="del-r">삭제</button>' : ""}</div>
      ${R.incident ? `<div class="hint-box rep-inc" id="rep-inc" style="margin-top:10px">${I.link}<span class="grow">지원 건 ${can("customer.view") ? `<a href="#/incident/${R.incident.id}"><b>${esc(R.incident.kind_label)} · ${esc(R.incident.title || "#" + R.incident.id)}</b></a>` : `<b>${esc(R.incident.kind_label)} · ${esc(R.incident.title || "#" + R.incident.id)}</b>`} <span class="chip ${R.incident.status === "open" ? "critical" : "normal"}">${esc(R.incident.status_label)}</span> <span class="muted">접수 ${dt(R.incident.opened_at)} · 담당 ${esc(R.incident.owner_name || "-")} · 기록 ${R.incident.log_n}줄</span>${["regular", "special"].includes(R.incident.kind) && R.incident.status === "open" && R.report_type !== "workplan" ? '<div class="small muted">이 점검 건을 최종 확정하면 지원 건도 자동으로 완료됩니다.</div>' : ""}</span>
        ${can("customer.view") && R.incident.log_n ? '<button class="btn sm" id="rep-inc-logs" title="이 건에 적어 둔 작업 일지 기록을 봅니다. 필요한 줄만 복사해 진단 의견이나 작업 내용에 붙여 넣을 수 있습니다">건 기록 보기</button>' : ""}${editable && !["regular", "special"].includes(R.incident.kind) ? '<button class="btn sm ghost" id="rep-inc-x">연결 풀기</button>' : ""}</div>`
        : editable && can("customer.view") ? `<div class="row small rep-inc-none" style="margin-top:8px"><button class="btn sm ghost" id="rep-inc-pick" title="이 문서를 이 고객의 지원 건(장애·작업)에 붙입니다. 문서 내용은 바뀌지 않습니다">${I.link} 지원 건에 붙이기</button></div>` : ""}
      ${!locked && (FO || (noLog && canRelog)) ? `<div class="hint-box field-box" style="margin-top:10px">${I.info}<span class="grow">${FO ? `<b>🖨️ 현장용 출력</b> ${FO.n}회 · 마지막 ${esc(FO.at)} · ${FO.mode === "blank" ? "빈 양식" : "로그 값 포함"}. ` : ""}${noLog ? `장비 ${noLog}대는 아직 로그가 없습니다. ` : ""}현장에서 돌아오면 아래 <b>[생성된 문서]</b> 칸에서 스캔을 올리고, 로그를 넣은 뒤 <b>[새 로그로 다시 분석]</b>을 누르면 ② AI 진단부터 이어집니다. 이 점검 건은 최종 보고서를 확정해야 끝납니다.</span>${canRelog ? '<button class="btn sm" id="relog-up">＋ 로그 넣기</button><button class="btn sm primary" id="relog-btn">🔄 새 로그로 다시 분석</button>' : ""}</div>` : ""}
      ${S.finJust === +R.id && R.status === "completed" && can("report.send") ? `<div class="fin-next" id="fin-next" role="status"><span class="fin-ck" aria-hidden="true">✓</span><span class="grow"><b>최종본이 완성되었습니다.</b> <span class="muted">${R.approval?.pending && !R.approval.can_approve ? "위험 판정이라 팀장 승인 뒤에 고객 담당자에게 보낼 수 있습니다." : SG.required && !signed ? "고객 서명을 받은 뒤 서명본을 보내거나, 서명 없이 바로 보낼 수 있습니다." : "이제 고객 담당자에게 메일로 보내세요."}</span></span>${R.approval?.pending && !R.approval.can_approve ? "" : `<button class="btn primary" id="fin-mail">✉️ 메일 보내기</button>`}<button class="btn ghost sm" id="fin-go6" title="아래 ⑦ 메일 발송 칸으로 갑니다">⑦ 칸 보기</button></div>` : ""}
      <div class="flow" style="margin-top:18px">${FO ? '<button type="button" class="n done go" data-flowgo="sec-docs" title="[생성된 문서] 칸으로 갑니다"><i>✓</i>현장용 출력</button>' : ""}${flow.map((f, i) => `<button type="button" class="n go ${i < stage ? "done" : i === stage ? (locked ? "todo" : "cur") : ""}" data-flowgo="${["sec-1", "sec-2", "sec-3", "sec-5", "sec-final", "sec-fin", "sec-6"][i]}" title="이 단계의 칸으로 갑니다"><i>${i < stage ? "✓" : i + 1}</i>${f}${locked && i === stage ? ' <span class="small muted">(남은 절차)</span>' : ""}</button>`).join("")}</div>
      <div class="row small flow-back">${editable && (R.status === "review" || R.diagnosis_reviewed) ? '<button class="btn sm" id="step-back" title="입력한 값은 지우지 않고 진행 단계만 한 단계 앞으로 돌립니다">↩ 이전 단계로 (③ 진단 의견 검토로)</button>' : ""}<span class="muted">${locked ? "최종 확정한 보고서는 이전 단계로 돌릴 수 없습니다. 고치려면 [정정본 만들기]를 쓰세요. 단계를 누르면 그 칸을 볼 수 있습니다." : "단계를 누르면 그 칸으로 갑니다. 이전 단계의 내용은 언제든 고칠 수 있고, 입력한 값은 그대로 남습니다."}</span></div></div>

    ${docsBlock}
    <h3 style="margin:20px 0 10px" id="sec-1">① 로그 분석 결과</h3>
    <div class="grid ${R.equipments.length === 1 ? "" : R.equipments.length === 2 ? "g2" : R.equipments.length === 3 ? "g3" : "g4"}">${R.equipments.map((e) => eqCard(e, R.equipments.length === 1)).join("")}</div>
    ${R.report_type !== "workplan" ? svcCard(R, editable) : ""}
    ${incCard(R, editable)}${vendorCard(R, editable)}

    <div class="grid g2 pair" style="margin-top:16px">
      <div class="card" id="sec-2"><h3>② Claude AI 진단 조언 <span class="chip critical">필수</span></h3>
        ${R.ai_advice ? `<div class="ai-badge"><span class="sparkle">✦</span> ${esc(R.ai_model)} · ${esc(R.ai_generated_at)}</div><div class="ai-box">${esc(R.ai_advice)}</div>`
          : `<div class="empty"><div class="big">✨</div>로그 분석 결과를 바탕으로 전문 컨설턴트 관점의 장애·진단 조언을 받습니다.</div>`}
        ${editable ? `<label class="f">추가로 AI에게 알려줄 현장 메모 (선택)</label><textarea id="ai-notes" style="min-height:60px" placeholder="예) 고객이 최근 성능 저하를 호소, 증설 예산 검토 중"></textarea>
        <div class="foot"><button class="btn primary" id="ai-btn">✨ ${R.ai_advice ? "AI 조언 다시 받기" : "AI 진단 조언 받기"}</button>
        ${C.ai_enabled ? "" : '<span class="small muted">※ API 키 미설정 – 규칙 기반 초안</span>'}</div>` : ""}
      </div>
      <div class="card" id="sec-3"><h3>③ 엔지니어 검토 · 진단 의견 확정 <span class="chip critical">필수</span></h3>
        <div class="ai-badge side-badge">✎ 보고서에 그대로 담기는 글입니다. 제목·번호·표로 정리하면 PDF·PPT·엑셀에도 같은 구조로 나옵니다.</div>
        <textarea id="diag" ${editable ? "" : "readonly"} placeholder="AI 조언을 받으면 여기에 초안이 채워집니다. 검토 후 수정하세요.">${esc(R.diagnosis)}</textarea>
        ${editable ? `<div class="foot"><div class="small muted diag-next">저장한 뒤 아래 ④ 육안 점검과 ⑤ 엔지니어 의견을 넣고 ⑥ [최종 확정]을 누르면 보고서(PPT·엑셀·PDF)가 만들어집니다.</div>
        <div class="row diag-okrow"><label class="row grow"><input type="checkbox" id="diag-ok" ${R.diagnosis_reviewed ? "checked" : ""}> <b>AI 조언을 검토했으며, 위 내용으로 진단 의견을 확정합니다.</b></label><button class="btn primary" id="diag-save">저장</button></div></div>` : ""}
      </div>
    </div>

    ${R.ai_advice && (editable || (R.ai_chat || []).length) ? `<div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">💬 AI 와 대화하며 진단 의견 다듬기</h3><span class="small muted">분석 데이터·처음 조언·지금 진단 의견·이전 대화를 기억합니다</span></div>
      <div class="ai-chat" id="ac-log" style="margin-top:10px;max-height:360px">${(R.ai_chat || []).map((t, i) => `<div class="me">${esc(t.q)}</div><div class="bot">${esc(t.reply)}${t.diagnosis ? `<details style="margin-top:6px"><summary class="small">수정안 보기</summary><div style="margin-top:4px">${esc(t.diagnosis)}</div></details>${editable ? `<button class="btn sm" data-acu="${i}" style="margin-top:6px">이 수정안을 ③에 넣기</button>` : ""}` : ""}${(t.form_rows || []).length ? `<div class="small" style="margin-top:6px">${t.form_rows.map((x) => `📋 ${esc(x.title || "표 " + x.table)}: ${esc(x.row.join(" | "))}`).join("<br>")}</div>${editable && R.form_tables?.length ? `<button class="btn sm" data-acf="${i}" style="margin-top:6px">양식 표에 넣기</button>` : ""}` : ""}</div>`).join("") || `<p class="small muted">예: "볼륨 사용률 얘기를 더 구체적으로 써 줘", "왜 위험으로 봤어?", "고객이 읽기 쉽게 3줄로 줄여 줘"${R.form_tables?.length ? `, "점검 이력에 12월 5일, 담당자 홍길동, 정기점검 기록해 줘"` : ""}</p>`}</div>
      ${editable ? `<div class="row" style="margin-top:8px;gap:8px;align-items:flex-end"><textarea id="ac-in" rows="2" style="flex:1;min-height:52px" placeholder="AI 에게 질문하거나 고칠 점을 말하세요 (Ctrl+Enter 로 보내기)"></textarea><button class="btn primary" id="ac-go">보내기</button></div>` : ""}</div>` : ""}

    ${formFillCard(R, editable)}
    ${histCard(R)}

    ${R.report_type === "workplan" && editable ? '<div class="card" style="margin-top:16px" id="planbox"></div><div class="row" style="margin-top:8px"><button class="btn right" id="plan-save">' + (R.doc_mode === "done" ? "완료 보고 내용 저장" : "작업 계획 저장") + '</button></div>' : ""}

    <div class="card" style="margin-top:16px" id="sec-5"><h3>④ 육안 점검 최종 선택 <span class="chip critical">필수</span></h3>
      ${R.diagnosis_reviewed || R.status !== "draft" ? "" : '<div class="hint-box" style="margin-bottom:10px">' + I.info + ' ③ 진단 의견을 확정해 [저장]한 뒤 육안 점검과 엔지니어 의견을 넣고 ⑥ 최종 확정을 누르세요. 지금 미리 골라 두어도 됩니다.</div>'}${`
      ${nAuto() ? `<div class="hint-box" style="margin-bottom:10px">${I.info} 로그에서 이상이 보인 항목 ${nAuto()}개를 '비정상'으로 미리 표시했습니다. 현장에서 직접 확인하고, 맞지 않으면 바꿔 주세요. (최종 판단은 엔지니어가 합니다)</div>` : ""}
      ${R.equipments.length > 3 ? `<div class="vis-nav" id="vis-nav"><span class="small muted">장비 ${R.equipments.length}대 · ◀ ▶ 버튼, 표를 옆으로 끌기, 아래 막대로 넘기거나 장비를 눌러 이동</span>${R.equipments.map((e) => `<button class="btn sm" data-visgo="${e.id}">#${e.seq} ${esc(e.name)} <span class="vis-cnt" data-viscnt="${e.id}"></span></button>`).join("")}</div>` : ""}
      <div class="vis-box" id="vis-box"><button type="button" class="vis-arrow l" data-visstep="-1" aria-label="이전 장비 보기" hidden>◀</button><button type="button" class="vis-arrow r" data-visstep="1" aria-label="다음 장비 보기" hidden>▶</button><span class="vis-pos" id="vis-pos" hidden></span>
      <div class="vis-wrap" id="vis-wrap" tabindex="0" aria-label="육안 점검 표 (좌우 화살표 키로 넘기기)"><table class="vis ${R.equipments.length > 3 ? "many" : ""}"><thead><tr><th>점검 항목</th>${R.equipments.map((e) => `<th data-visth="${e.id}">#${e.seq} ${esc(e.name)}${editable ? `<div style="margin-top:4px"><button class="btn sm allok" data-allok="${e.id}">✓ 전체 정상</button></div>` : ""}</th>`).join("")}</tr></thead>
      <tbody>${C.visual_items.map(([k, l]) => `<tr><td>${esc(l)}</td>${R.equipments.map((e) => `<td><div class="vis-cell"><div class="seg">${C.visual_choices.map((c) => `<button data-eq="${e.id}" data-k="${k}" data-v="${c}" class="${(vis[e.id] || {})[k] === c ? "on" : ""}" ${editable ? "" : "disabled"}>${c}</button>`).join("")}</div>${(auto[e.id] || {})[k] ? `<span class="small auto-note" title="로그 자동 · ${esc(auto[e.id][k])}">로그 자동 · ${esc(String(auto[e.id][k]))}</span>` : ""}</div></td>`).join("")}</tr>`).join("")}</tbody></table></div></div>
      <h3 class="sec-final" id="sec-final">⑤ 엔지니어 의견 <span class="chip critical">필수</span></h3>
      <textarea id="final" ${editable ? "" : "readonly"} aria-label="엔지니어 의견" placeholder="점검/작업 결과를 정리하는 엔지니어 의견을 입력하세요. 보고서 마지막의 의견·서명 쪽에 들어갑니다.">${esc(R.final_comment)}</textarea>
      ${R.missing.length ? `<div class="missing" style="margin-top:10px">완료 전 필요한 항목: ${R.missing.map(esc).join(" · ")}</div>` : '<div class="ok-box" style="margin-top:10px">모든 필수 항목이 입력되었습니다.</div>'}
      ${editable ? `<div class="fin-row" id="sec-fin"><span class="fin-no">⑥</span><span class="grow small muted">최종 확정을 누르면 진단 의견·육안 점검·엔지니어 의견을 담아 <b>PPT · 엑셀 · PDF 최종본</b>을 만들고 잠급니다.</span><button class="btn" id="fin-save" title="육안 점검과 엔지니어 의견을 저장만 합니다. 보고서 파일은 만들지 않습니다">저장</button><button class="btn ghost sm" id="gen-btn" title="확정하지 않고 지금 내용으로 검토본(PPT·엑셀·PDF)을 미리 만들어 봅니다. 선택 사항입니다" ${R.ai_advice && R.diagnosis_reviewed ? "" : "disabled"}>검토본 미리 보기</button><button class="btn primary" id="fin-btn">${I.ok} 최종 확정 · 보고서 생성</button></div>` : ""}`}
    </div>

    `;
    bind();
  };
  const reload = async (msg, ign) => {
    const before = JSON.parse(JSON.stringify(auto)); R = await api("reports/" + id); Object.assign(vis, R.visual_inspection || {}); fillAuto();
    if (ign) { let n = 0; R.equipments.forEach((e) => { const b = before[e.id] || {}, a = auto[e.id] || {}, x = vis[e.id] = vis[e.id] || {}; // 무시 설정에 따라 관련 육안 점검도 바꿈
      Object.keys(b).forEach((k) => { if (!a[k] && x[k] === "비정상") { x[k] = "정상"; n++; } }); Object.keys(a).forEach((k) => { if (!b[k] && x[k] === "정상") { x[k] = "비정상"; n++; } }); });
      if (n) msg += ` 관련 육안 점검 ${n}개 항목도 바꿨습니다.`; }
    draw(); animate(v); if (msg) toast(msg, "ok");
  };
  const bind = () => {
    $("#reopen-r") && ($("#reopen-r").onclick = () => {
      const m = modal(`<h3>정정본 만들기</h3><p class="small">최종 확정된 보고서를 다시 엽니다. 지금 파일은 "이전 판"으로 보관되고, 번호에 <b>-R${(R.revision || 0) + 1}</b>이 붙습니다. 고친 뒤 다시 최종 확정하고 메일을 보내면 제목에 "정정본"이 표시됩니다.</p>
        <label class="f" for="rv-why">정정 사유 <span class="req">*</span></label><textarea id="rv-why" rows="3" placeholder="예: 2번 장비 디스크 용량 수치 오기 수정"></textarea>
        <p class="small muted">사유는 고객 메일에도 함께 나갑니다.</p>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="rv-go">정정본 만들기</button></div>`);
      $("#rv-go", m).onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/reopen`, { method: "POST", body: { reason: $("#rv-why", m).value } }); m.remove(); await reload("정정본으로 다시 열었습니다. 고친 뒤 최종 확정하세요."); });
    });
    $("#del-r") && ($("#del-r").onclick = async () => { if (await confirmBox("보고서와 생성된 파일을 삭제할까요?" + (R.incident && ["regular", "special"].includes(R.incident.kind) && R.incident.status === "open" ? `\n\n이 점검과 함께 만들어진 ${R.incident.kind_label} 지원 건도 정리합니다. 따로 적어 둔 기록이 없으면 함께 지우고, 기록·붙임·의견·벤더 케이스가 있으면 그대로 남기고 건만 닫습니다.` : R.incident ? "\n\n지원 건은 그대로 남고, 문서를 지웠다는 줄만 남습니다." : ""))) { try { await api("reports/" + id, { method: "DELETE" }); toast("삭제되었습니다.", "ok"); location.hash = "#/reports"; } catch (e) { toast(e.message, "err"); } } });
    $("#edit-meta") && ($("#edit-meta").onclick = () => editReportMeta(R, reload));
    // 연결된 지원 건 (v37): 문서 내용은 건드리지 않고 연결만 바꿈. 건 기록은 내부용이라 자동으로 넣지 않고, 엔지니어가 골라 복사해 붙임
    const incSet = async (iid, msg) => { try { await api(`reports/${id}/incident`, { method: "PUT", body: { incident_id: iid } }); toast(msg, "ok"); await reload(); } catch (e) { toast(e.message, "err"); } };
    $("#rep-inc-x") && ($("#rep-inc-x").onclick = async () => { if (await confirmBox("이 문서를 지원 건에서 뗄까요?\n\n문서와 지원 건은 둘 다 그대로 남고 연결만 풀립니다.", "연결 풀기")) incSet(null, "연결을 풀었습니다."); });
    $("#rep-inc-pick") && ($("#rep-inc-pick").onclick = async () => {
      let rows = []; try { rows = await api(`customers/${R.customer_id}/incidents-pick`); } catch (e) { return toast(e.message, "err"); }
      const m = modal(`<h3>지원 건에 붙이기</h3><p class="small muted" style="margin:0 0 8px">${esc(R.customer_name)}의 진행 중인 지원 건과 최근 완료한 건입니다. 붙여도 문서 내용은 바뀌지 않습니다.</p>
        ${rows.length ? rows.map((i) => `<button type="button" class="inc-row inc-pickrow" data-pk="${i.id}"><span class="inc-r1">${incChip(i)}${wlChip(i.kind)}<b>${esc(i.title || "(제목 없음)")}</b></span><span class="small muted">${incPlace(i)} · 접수 ${dt(i.opened_at)} · 담당 ${esc(i.owner_name || "-")}</span></button>`).join("") : '<div class="small muted">붙일 수 있는 지원 건이 없습니다. [작업 일지] › [기록 추가]에서 먼저 기록해 주세요.</div>'}
        <div class="actions"><button class="btn" data-close>닫기</button></div>`);
      $$("[data-pk]", m).forEach((b) => b.onclick = () => { m.remove(); incSet(+b.dataset.pk, "지원 건에 붙였습니다."); });
    });
    $("#rep-inc-logs") && ($("#rep-inc-logs").onclick = async () => {
      let D = null; try { D = await api("incidents/" + R.incident.id); } catch (e) { return toast(e.message, "err"); }
      const ls = D.logs.filter((l) => !l.is_auto).reverse(), line = (l) => `${l.work_at} ${WL_KIND[l.kind] || l.kind} (${l.created_name})\n${l.body}`;
      const put = async (t) => { try { await navigator.clipboard.writeText(t); } catch (_) { const ta = document.createElement("textarea"); ta.value = t; document.body.appendChild(ta); ta.select(); document.execCommand("copy"); ta.remove(); } toast("복사했습니다. 진단 의견이나 작업 내용 칸에 붙여 넣으세요.", "ok"); };
      const m = modal(`<h3>지원 건 기록 <span class="muted" style="font-weight:400">${ls.length}줄 · 오래된 것이 위</span></h3>
        <p class="small muted" style="margin:0 0 8px">${esc(D.kind_label)} · ${esc(D.title)}. 작업 일지는 내부용이라 문서에 자동으로 들어가지 않습니다. 고객에게 낼 내용만 골라 [복사]한 뒤 문서의 칸에 붙여 넣고 다듬어 주세요.</p>
        <div class="rep-inclogs">${ls.map((l, i) => `<div class="rep-inclog"><div class="row small" style="gap:6px"><span class="muted nowrap">${dt(l.work_at)}</span>${wlChip(l.kind)}<span class="muted">${esc(l.created_name)}</span><span class="right"></span><button type="button" class="btn sm" data-cp="${i}">복사</button></div><div class="pre small">${esc(l.body)}</div></div>`).join("")}</div>
        ${D.status === "done" && (D.cause || D.action) ? `<dl class="inc-kv small" style="margin-top:8px"><dt>원인</dt><dd class="pre">${esc(D.cause) || "-"}</dd><dt>조치</dt><dd class="pre">${esc(D.action) || "-"}</dd></dl>` : ""}
        <div class="actions"><button class="btn" data-close>닫기</button><button class="btn" id="cp-all">전체 복사</button></div>`);
      $$("[data-cp]", m).forEach((b) => b.onclick = () => put(line(ls[+b.dataset.cp])));
      $("#cp-all", m).onclick = () => put(ls.map(line).join("\n\n"));
    });
    $("#ai-btn") && ($("#ai-btn").onclick = (e) => busy(e.target, async () => {
      const b = e.target, t0 = Date.now(), tick = setInterval(() => { b.innerHTML = `<span class="spin"></span> AI 진단 중… ${Math.floor((Date.now() - t0) / 1000)}초`; }, 500);
      let r; try { r = await api(`reports/${id}/ai-advice`, { method: "POST", body: { notes: $("#ai-notes").value, replace_diagnosis: true } }); } finally { clearInterval(tick); }
      if (r.ai_note) toast(r.ai_note); await reload(`AI 조언이 도착했습니다 (${r.ai_seconds ?? "?"}초). 검토 후 확정해 주세요.`);
    }));
    $("#ac-go") && ($("#ac-go").onclick = (e) => busy(e.target, async () => {
      const q = $("#ac-in").value.trim(); if (!q) throw new Error("AI 에게 할 말을 적어 주세요.");
      if ($("#diag") && $("#diag").value !== (R.diagnosis || "")) await saveDiag(); // 엔지니어가 고친 최신 의견을 AI 가 보도록 먼저 저장
      e.target.innerHTML = '<span class="spin"></span> 생각 중…';
      const r = await api(`reports/${id}/ai-chat`, { method: "POST", body: { message: q } }); R.ai_chat = r.chat; $("#ac-in").value = ""; await reload();
      const l = $("#ac-log"); if (l) l.scrollTop = l.scrollHeight;
    }));
    $("#ac-in") && $("#ac-in").addEventListener("keydown", (e) => { if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $("#ac-go").click(); } });
    { const l = $("#ac-log"); if (l) l.scrollTop = l.scrollHeight; }
    const fxSave = async () => { const extra = { _in: {}, _eq: {} }; $$("[data-fx]", v).forEach((t) => { extra[t.dataset.fx] = { rows: t.value.split("\n").map((l) => l.trim()).filter(Boolean).map((l) => l.split("|").map((c) => c.trim())) }; });
      $$("[data-fin]", v).forEach((t) => { if (t.dataset.eq) (extra._eq[t.dataset.eq] = extra._eq[t.dataset.eq] || {})[t.dataset.fin] = t.value.trim(); else extra._in[t.dataset.fin] = t.value.trim(); });
      const r = await api(`reports/${id}/form-extra`, { method: "PUT", body: { extra } }); R.form_tables = r.form_tables; R.form_inputs = r.form_inputs; R.form_carried = ""; const n = $("#fx-carried"); if (n) n.hidden = true; $$("[data-fin]", v).forEach((t) => t.classList.toggle("fx-new", !t.value.trim())); return r; };
    const logReset = (undo) => async (e) => {
      if (!(await confirmBox(undo ? "초기화를 되돌릴까요? 이 초기화로 넘긴 로그를 다시 '이번 점검' 로그로 씁니다." : "로그를 초기화할까요?\n\n· 이 고객 모든 장비의 로그·성능 파일을 지우지 않고 '지난 점검'으로 보관합니다.\n· 다음 보고서는 새로 넣은 로그만 자동으로 씁니다. (3단계에서 지난 점검 로그를 직접 고를 수도 있습니다)\n· 이 보고서 내용은 바뀌지 않습니다."))) return;
      await busy(e.target, async () => { await api(`reports/${id}/log-reset`, { method: "POST", body: { undo } }); await reload(undo ? "되돌렸습니다." : "로그를 초기화했습니다. 다음 점검 로그를 새로 넣어 주세요."); });
    };
    $("#r-reset") && ($("#r-reset").onclick = logReset(false)); $("#r-reset-undo") && ($("#r-reset-undo").onclick = logReset(true));
    $$("#fx-save, #fx-save2", v).forEach((bt) => bt.onclick = (e) => busy(e.target, async () => { await fxSave(); toast("저장했습니다. ⑥ 최종 확정(또는 검토본 미리 보기) 때 고객 전용 양식 파일에 들어갑니다.", "ok"); }));
    $$("[data-acf]", v).forEach((b) => b.onclick = () => busy(b, async () => {
      for (const x of R.ai_chat[+b.dataset.acf].form_rows || []) { const ta = $(`[data-fx="${x.table}"]`, v); if (ta) ta.value = (ta.value.trim() ? ta.value.trim() + "\n" : "") + x.row.join(" | "); }
      await fxSave(); const c = $("[data-fx]", v); c && c.scrollIntoView({ block: "center" }); toast("양식 표에 넣고 저장했습니다. ⑥ 최종 확정 때 파일에 들어갑니다.", "ok");
    }));
    $$("[data-acu]", v).forEach((b) => b.onclick = () => { const t = R.ai_chat[+b.dataset.acu]; $("#diag").value = t.diagnosis; if ($("#diag-ok")) $("#diag-ok").checked = false; $("#diag").scrollIntoView({ block: "center" }); toast("수정안을 ③에 넣었습니다. 검토하고 [저장]·확인란 체크로 확정하세요.", "ok"); });
    const saveFinal = () => $("#final") && !$("#final").readOnly ? api(`reports/${id}/final-draft`, { method: "PUT", body: { visual_inspection: vis, final_comment: $("#final").value } }) : null; // 육안 점검·엔지니어 의견 임시 저장
    const saveDiag = () => api(`reports/${id}/diagnosis`, { method: "PUT", body: { diagnosis: $("#diag").value, reviewed: $("#diag-ok").checked } });
    // ③ [저장]: 진단 의견만 저장 (보고서 파일은 ⑥ 최종 확정 때 만듦, 2026-12-16). 확정 체크를 했으면 ④ 육안 점검으로 내려감
    $("#diag-save") && ($("#diag-save").onclick = (e) => busy(e.target, async () => { const ok = $("#diag-ok").checked; await saveFinal(); await saveDiag(); await reload(ok ? "진단 의견을 확정해 저장했습니다. 이제 ④ 육안 점검과 ⑤ 엔지니어 의견을 넣고 ⑥ 최종 확정을 누르세요." : "저장했습니다. 확정하려면 확인란을 체크하고 다시 [저장]을 누르세요.");
      if (ok) { const t = document.getElementById("sec-5"); t && t.scrollIntoView({ behavior: "smooth", block: "start" }); } }));
    dxMount($("#diag"), $("#diag") && !$("#diag").readOnly); // ③ 진단 의견: 문서형 편집기
    pairSync(); // ② AI 조언 칸을 ③ 진단 의견 칸(서식 줄 포함)과 같은 높이로 (2026-12-11)
    histCardLoad(R, !!$("#diag") && !$("#diag").readOnly, reload); // 점검 이력 카드 (문서에 들어갈 표)
    $$("[data-flowgo]", v).forEach((b) => b.onclick = () => { const t = document.getElementById(b.dataset.flowgo); if (!t) return; t.scrollIntoView({ behavior: "smooth", block: "start" }); t.classList.add("sec-flash"); setTimeout(() => t.classList.remove("sec-flash"), 1600); });
    $("#step-back") && ($("#step-back").onclick = async (e) => {
      if (!(await confirmBox("③ 진단 의견 검토 단계로 돌아갈까요?\n\n진단 의견 글, 육안 점검, 엔지니어 의견은 그대로 남고 '검토 확정' 체크만 풀립니다. 고친 뒤 다시 확정해 [저장]하면 됩니다.", "이전 단계로"))) return;
      busy(e.target, async () => { await api(`reports/${id}/step-back`, { method: "POST", body: {} }); await reload("③ 진단 의견 검토 단계로 돌아왔습니다. 입력한 값은 그대로입니다."); const t = document.getElementById("sec-3"); t && t.scrollIntoView({ behavior: "smooth", block: "start" }); });
    });
    // 검토본 미리 보기 (선택): 확정하지 않고 지금 내용으로 파일을 만들어 봄. 입력한 육안 점검·엔지니어 의견은 먼저 저장
    $("#gen-btn") && ($("#gen-btn").onclick = (e) => busy(e.target, async () => {
      if (!$("#diag-ok").checked) throw new Error("③ 진단 의견 확인란을 체크하고 [저장]하세요.");
      await saveDiag(); await saveFinal(); const g = await api(`reports/${id}/generate`, { method: "POST" }); await reload("검토본 PPT·엑셀·PDF를 만들었습니다(위 [생성된 문서]). 확인한 뒤 ⑥ 최종 확정을 누르세요."); toastWarnings(g);
    }));
    $("#fin-save") && ($("#fin-save").onclick = (e) => busy(e.target, async () => { await saveFinal(); await reload("육안 점검과 엔지니어 의견을 저장했습니다. 다 넣었으면 ⑥ 최종 확정을 누르세요."); }));
    $("#svc-save") && ($("#svc-save").onclick = (e) => busy(e.target, async () => {
      const svc = {}; $$("[data-svc]", v).forEach((t) => { const [c, k] = t.dataset.svc.split("."); (svc[c] = svc[c] || {})[k] = t.value.trim(); });
      const plan = Object.assign({}, R.plan || {}, { service: svc }); await api(`reports/${id}/plan`, { method: "PUT", body: { plan } }); R.plan = plan;
      toast("서비스 작업 내역을 저장했습니다. ⑥ 최종 확정(또는 검토본 미리 보기) 때 보고서에 반영됩니다.", "ok");
    }));
    if ($("#planbox")) { if (R.doc_mode === "done") R.plan.doc = "done"; planEditor($("#planbox"), R.plan, { incident: R.incident, subtype: R.work_subtype }); $("#plan-save").onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/plan`, { method: "PUT", body: { plan: R.plan } }); toast("저장되었습니다. ⑥ 최종 확정(또는 검토본 미리 보기) 때 보고서에 반영됩니다.", "ok"); }); }
    // 장비가 많을 때: 장비별 입력 개수 표시, 누르면 그 장비 열로 이동 (첫 열 '점검 항목'은 고정)
    const visCnt = () => $$("[data-viscnt]", v).forEach((c) => { const id = c.dataset.viscnt, n = C.visual_items.filter(([k]) => (vis[id] || {})[k]).length; c.textContent = `${n}/${C.visual_items.length}`; c.classList.toggle("done", n === C.visual_items.length); });
    $$("[data-visgo]", v).forEach((b) => b.onclick = () => { const w = $("#vis-wrap"), th = $(`[data-visth="${b.dataset.visgo}"]`, v), first = $("table.vis th", v);
      if (w && th) w.scrollTo({ left: th.offsetLeft - first.offsetWidth - 8, behavior: "smooth" }); th && th.classList.remove("flash-col"); void th?.offsetWidth; th && th.classList.add("flash-col"); });
    visCnt();
    // 옆으로 넘기기: ◀ ▶ 버튼(장비 한 칸씩), 마우스로 끌기, 키보드 ← →, 지금 보는 장비 번호 표시
    const vw = $("#vis-wrap", v);
    if (vw) {
            const ths = $$("[data-visth]", v), first = $("table.vis th", v);
      const upd = () => {
        const over = vw.scrollWidth > vw.clientWidth + 2, x = vw.scrollLeft, max = vw.scrollWidth - vw.clientWidth;
        $$("[data-visstep]", v).forEach((b) => { b.hidden = !over; b.disabled = +b.dataset.visstep < 0 ? x <= 2 : x >= max - 2; });
        vw.classList.toggle("sh-l", over && x > 2); vw.classList.toggle("sh-r", over && x < max - 2);
        const pos = $("#vis-pos", v); pos.hidden = !over;
        if (over) { const l = x + first.offsetWidth, r = x + vw.clientWidth, seen = ths.map((t, i) => [i, t]).filter(([, t]) => t.offsetLeft + t.offsetWidth / 2 >= l && t.offsetLeft + t.offsetWidth / 2 <= r).map(([i]) => i + 1);
          pos.textContent = seen.length ? `${seen[0]}${seen.length > 1 ? "–" + seen[seen.length - 1] : ""} / ${ths.length}대 보는 중` : ""; }
      };
      const step = (d) => { const x = vw.scrollLeft, at = ths.map((t) => t.offsetLeft - first.offsetWidth), t = d > 0 ? at.find((o) => o > x + 4) : [...at].reverse().find((o) => o < x - 4);
        vw.scrollTo({ left: t == null ? (d > 0 ? vw.scrollWidth : 0) : Math.max(0, t), behavior: "smooth" }); };
      $$("[data-visstep]", v).forEach((b) => b.onclick = () => step(+b.dataset.visstep));
      vw.addEventListener("scroll", upd, { passive: true }); window.addEventListener("resize", upd); upd();
      vw.addEventListener("keydown", (e) => { if (e.target !== vw) return; if (e.key === "ArrowRight" || e.key === "ArrowLeft") { e.preventDefault(); step(e.key === "ArrowRight" ? 1 : -1); } });
      // 마우스로 끌어서 넘기기 (버튼을 누를 때는 끌기로 보지 않음)
      let drag = null;
      vw.addEventListener("pointerdown", (e) => { if (e.pointerType !== "mouse" || e.button !== 0 || vw.scrollWidth <= vw.clientWidth) return; drag = { x: e.clientX, l: vw.scrollLeft, moved: false }; });
      vw.addEventListener("pointermove", (e) => { if (!drag) return; const dx = e.clientX - drag.x; if (!drag.moved && Math.abs(dx) < 6) return;
        if (!drag.moved) { drag.moved = true; vw.classList.add("dragging"); try { vw.setPointerCapture(e.pointerId); } catch (_) {} }
        vw.scrollLeft = drag.l - dx; });
      const end = () => { if (drag && drag.moved) { vw.classList.remove("dragging"); const stop = (ev) => { ev.stopPropagation(); ev.preventDefault(); }; vw.addEventListener("click", stop, { capture: true, once: true }); setTimeout(() => vw.removeEventListener("click", stop, true), 0); } drag = null; };
      vw.addEventListener("pointerup", end); vw.addEventListener("pointercancel", end);
      // 세로 휠을 돌려도, Shift+휠로 옆으로 넘기기
      vw.addEventListener("wheel", (e) => { if (e.shiftKey && !e.deltaX && vw.scrollWidth > vw.clientWidth) { e.preventDefault(); vw.scrollLeft += e.deltaY; } }, { passive: false });
    }
    if (!can("report.edit") || R.locked || ["completed", "sent"].includes(R.status)) $$(".seg button[data-eq], [data-allok]", v).forEach((b) => b.disabled = true);
    $$(".seg button[data-eq]", v).forEach((b) => b.onclick = () => {
      (vis[b.dataset.eq] = vis[b.dataset.eq] || {})[b.dataset.k] = b.dataset.v;
      $$(`.seg button[data-eq="${b.dataset.eq}"][data-k="${b.dataset.k}"]`, v).forEach((x) => x.classList.toggle("on", x === b)); visCnt();
    });
    $$("[data-allok]", v).forEach((b) => b.onclick = () => { const e = b.dataset.allok; vis[e] = vis[e] || {}; C.visual_items.forEach(([k]) => { if (!vis[e][k]) vis[e][k] = "정상"; });
      $$(`.seg button[data-eq="${e}"]`, v).forEach((x) => x.classList.toggle("on", vis[e][x.dataset.k] === x.dataset.v)); visCnt(); });
    $("#fin-btn") && ($("#fin-btn").onclick = (e) => busy(e.target, async () => {
      if ($("#diag") && !$("#diag").readOnly && ($("#diag").value !== (R.diagnosis || "") || $("#diag-ok").checked !== !!R.diagnosis_reviewed)) await saveDiag(); // ③ 에서 고치고 [저장]을 안 눌렀어도 같이 저장
      e.target.innerHTML = '<span class="spin"></span> 보고서 만드는 중…';
      const f = await api(`reports/${id}/finalize`, { method: "PUT", body: { visual_inspection: vis, final_comment: $("#final").value } });
      S.finJust = +id; // 최종 확정 뒤: 화면 맨 위 '메일 보내기' 칸 (사용자 요청 2026-12-15)
      await reload(f.approval?.pending && !f.approval.can_approve ? "최종본이 완성되었습니다. 위험 판정이라 팀장 승인 뒤에 보낼 수 있습니다." : "최종본이 완성되었습니다!"); confetti(); toastWarnings(f);
      if (f.doc_mode === "done" && f.incident && f.incident.status === "open") toast("연결된 지원 건이 아직 진행 중입니다. 지원 건 화면에서 [완료 처리]를 눌러 마무리하세요.");
      if (f.sign?.required && f.sign.status !== "done" && can("report.send") && !(f.approval?.pending && !f.approval.can_approve)) {
        if (await confirmBox("고객 서명을 받아야 하는 보고서입니다.\n지금 운영담당자에게 서명 요청 메일을 보낼까요?\n\n· 현장에서 바로 받거나 종이 서명본을 올리려면 [나중에]를 누르고 ⑦ 카드에서 고르세요.", "서명 요청", "나중에")) signRequestDialog(R, reload);
      }
      // 최종 확정할 때 로그 초기화를 한 번 권함 ([아니요]면 보고서 화면의 [🔄 로그 초기화] 버튼은 그대로)
      if (!f.log_reset && f.can_log_reset && await confirmBox("최종본을 만들었습니다. 이 고객의 로그도 초기화할까요?\n\n· 모든 장비의 로그·성능 파일을 지우지 않고 '지난 점검'으로 보관합니다.\n· 다음 보고서는 새로 넣은 로그로 시작합니다.\n· 나중에 [되돌리기]로 취소할 수 있습니다.", "초기화", "아니요")) {
        await api(`reports/${id}/log-reset`, { method: "POST", body: {} }); await reload("로그를 초기화했습니다. 다음 점검 로그를 새로 넣어 주세요.");
      }
      // 맨 위로 올라가 메일 보내기 화면으로 (승인 대기·서명 받기를 고른 경우는 맨 위 안내만)
      finTop();
      if (!$(".modal") && $("#fin-mail") && !(R.sign?.required && R.sign.status !== "done")) sendMail(R, reload);
    }));
    const finTop = () => { window.scrollTo({ top: 0, behavior: "smooth" }); const b = $("#fin-next"); if (b) { b.classList.remove("sec-flash"); void b.offsetWidth; b.classList.add("sec-flash"); } };
    $("#fin-mail") && ($("#fin-mail").onclick = () => sendMail(R, reload, !!R.sign?.required && R.sign.status !== "done"));
    $("#fin-go6") && ($("#fin-go6").onclick = () => { const c = $("#sec-6"); if (c) { c.scrollIntoView({ behavior: "smooth", block: "start" }); c.classList.remove("sec-flash"); void c.offsetWidth; c.classList.add("sec-flash"); } });
    $("#send-btn") && ($("#send-btn").onclick = () => sendMail(R, reload, !!R.sign?.required && R.sign.status !== "done"));
    bindSign(R, reload);
    $("#inc-edit") && ($("#inc-edit").onclick = () => incDialog(R, reload));
    vendorBind(R, reload);
    $("#sheet-open") && ($("#sheet-open").onclick = () => sheetDialog(null, R, { reload }));
    if (S.pendingScan && S.pendingScan.id === R.id) { const f = S.pendingScan.file; S.pendingScan = null; if ($("#sg-paper")) signPaperDialog(R, reload, f); else toast("이 보고서는 지금 종이 서명본을 올릴 수 없는 상태입니다.", "err"); }
    $("#sheet-up") && ($("#sheet-up").onchange = (e) => busy(e.target.parentElement, async () => {
      const f = e.target.files[0]; e.target.value = ""; if (!f) return; if (!(await qrMismatchOk(f, R))) return; const fd = new FormData(); fd.append("file", f);
      await api(`reports/${id}/sheet-scan`, { method: "POST", form: fd }); await reload("현장 점검표 스캔을 이 보고서에 붙였습니다.");
    }));
    $$("[data-sheetrep]", v).forEach((i) => i.onchange = async () => { const f = i.files[0]; i.value = ""; if (!f) return; const fd = new FormData(); fd.append("file", f); try { await api(`reports/${id}/files/${i.dataset.sheetrep}/replace`, { method: "POST", form: fd }); await reload("스캔 파일을 교체했습니다."); } catch (e) { toast(e.message, "err"); } });
    $$("[data-sheetdet]", v).forEach((b) => b.onclick = async () => { if (!(await confirmBox("이 스캔을 보고서에서 뗄까요? 파일은 지워지지 않고 고객 화면의 [스캔 파일]에 남아, 다른 보고서에 다시 연결할 수 있습니다.", "떼기"))) return; busy(b, async () => { await api(`reports/${id}/files/${b.dataset.sheetdet}/detach`, { method: "POST", body: {} }); await reload("보고서에서 뗐습니다. 고객 화면의 [스캔 파일]에 있습니다."); }); });
    $$("[data-asform]", v).forEach((x) => x.onclick = () => asFormDialog(R, +x.dataset.asform));
    $$("[data-scanread]", v).forEach((x) => x.onclick = () => scanReadDialog(R, +x.dataset.scanread, reload));
    $("#scan-link") && ($("#scan-link").onclick = () => scanDialog({ id: R.customer_id, name: R.customer_name }, { report: R, done: reload }));
    $$("[data-sheetdel]", v).forEach((b) => b.onclick = () => busy(b, async () => {
      if (!await confirmBox("이 현장 점검표 스캔을 지울까요?", "지우기")) return;
      await api(`reports/${id}/files/${b.dataset.sheetdel}`, { method: "DELETE" }); await reload("지웠습니다.");
    }));
    $("#appr-btn") && ($("#appr-btn").onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/approve`, { method: "POST", body: {} }); await reload("승인했습니다. 이제 고객에게 보낼 수 있습니다."); }));
    $$("[data-pv]", v).forEach((a) => a.onclick = (ev) => { ev.preventDefault(); perfDetail(+a.dataset.pv); });
    bindIgnore(v, R, reload);
    $("#relog-btn") && ($("#relog-btn").onclick = (e) => busy(e.target, async () => { const r = await api(`reports/${id}/relog`, { method: "POST", body: {} }); await reload(r.relog_count ? `로그 ${r.relog_count}건으로 다시 분석했습니다. ② AI 진단 조언부터 이어서 하세요.` : "아직 쓸 수 있는 로그가 없습니다. 먼저 로그를 넣어 주세요."); }));
    $("#relog-up") && ($("#relog-up").onclick = () => sheetDialog(null, R, { reload, logsOnly: true }));
  };
  draw();
  if (S.openSheet === R.id) { const bl = !!S.openSheetBlank; S.openSheet = null; S.openSheetBlank = false; sheetDialog(null, R, { reload, blank: bl }); } // [점검 시작] › [현장용 출력부터]로 왔을 때
}

// 진단별 조치 방법 (NetApp KB·공식 문서 기준): 간단하면 단계, 복잡하면 문서 링크
/* 진단 항목의 실제 내용 (사용자 지시 2026-12-15 "에러 내용이 뭔지 모르겠다, 설명이 있어야 구분 가능").
   한 줄 요약은 늘 보이고, 이벤트·볼륨·알림별 표는 [로그 근거 보기]를 눌러 펼침. 값은 로그에 있는 그대로, 설명은 NetApp EMS 설명서 원문 */
function evLine(f) { const v = f.evidence; const t = v && v.line ? v.line : (f.detail && !/^명령어: /.test(f.detail) ? f.detail : ""); return t ? `<div class="small ev-line" title="로그에서 확인한 내용">📄 ${esc(t)}</div>` : ""; }
function evidenceHtml(v) {
  if (!v || !(v.rows || []).length) return "";
  const n = v.rows.length; let body = "", lab = "";
  if (v.kind === "events") {
    lab = `${n}종 · ${v.total || v.rows.reduce((s, r) => s + r.count, 0)}건`;
    body = v.rows.map((r) => `<div class="ev-item"><div><b class="mono">${esc(r.event)}</b> <span class="chip ${r.severity === "ERROR" ? "warning" : "critical"}">${esc(r.severity)}</span> <b>${r.count}건</b>${r.when ? ` <span class="muted">· ${esc(r.when)}</span>` : ""}${r.nodes ? ` <span class="muted">· ${esc(r.nodes)}</span>` : ""}</div>
      ${r.ko ? `<div>뜻: ${esc(r.ko)}</div>` : ""}${r.msg ? `<div class="mono ev-msg">${esc(r.msg)}</div>` : ""}
      ${r.desc || r.action ? `<details class="ev-doc"><summary class="muted">NetApp 설명 (원문)</summary>${r.desc ? `<div>${esc(r.desc)}</div>` : ""}${r.action ? `<div><b>조치</b> ${esc(r.action)}</div>` : ""}${r.url ? `<a href="${esc(r.url)}" target="_blank" rel="noopener noreferrer">📘 EMS 설명서</a>` : ""}</details>` : ""}</div>`).join("");
  } else if (v.kind === "volumes") {
    lab = `${n}개`;
    body = `<table class="ev-tbl"><tr><th>볼륨</th><th>사용률</th><th>SVM/노드</th><th>애그리거트</th><th>사용 / 전체</th></tr>${v.rows.map((r) => `<tr><td class="mono">${esc(r.name)}</td><td><b>${r.pct}%</b></td><td>${esc(r.svm)}</td><td>${esc(r.aggr)}</td><td>${esc(r.size)}</td></tr>`).join("")}</table>`;
  } else if (v.kind === "alerts") {
    lab = `${n}건`;
    const L = [["cause", "원인"], ["desc", "설명"], ["effect", "영향"], ["action", "조치"]];
    body = v.rows.map((r) => `<div class="ev-item"><div><b class="mono">${esc(r.id || "-")}</b>${r.severity ? ` <span class="chip warning">${esc(r.severity)}</span>` : ""}${r.node ? ` <span class="muted">· ${esc(r.node)}</span>` : ""}${r.time ? ` <span class="muted">· ${esc(r.time)}</span>` : ""}</div>
      ${r.resource ? `<div>대상: <span class="mono">${esc(r.resource)}</span>${r.monitor ? ` <span class="muted">(${esc(r.monitor)}${r.subsystem ? " · " + esc(r.subsystem) : ""})</span>` : ""}</div>` : ""}${L.filter(([k]) => r[k]).map(([k, t]) => `<div>${t}: ${esc(r[k])}</div>`).join("")}</div>`).join("");
  } else { lab = `${n}줄`; body = `<pre class="ev-pre">${esc(v.rows.join("\n"))}</pre>`; }
  return `<details class="kb-guide ev-box"><summary class="small">🔎 로그 근거 보기 <span class="chip gray">${lab}</span></summary><div class="small">${body}${v.note ? `<div class="muted ev-note">${esc(v.note)}</div>` : ""}</div></details>`;
}
function guideHtml(g) {
  if (!g) return "";
  return `<details class="kb-guide"><summary class="small">🛠 조치 방법 <span class="chip ${g.level === "simple" ? "normal" : "gray"}">${g.level === "simple" ? "직접 조치" : "공식 문서 참고"}</span></summary>
    ${g.steps.length ? `<ol class="small">${g.steps.map((s) => `<li>${esc(s)}</li>`).join("")}</ol>` : ""}
    ${g.refs.length ? `<div class="small kb-refs">${g.refs.map((r) => `<a href="${esc(r.url)}" target="_blank" rel="noopener noreferrer">📘 ${esc(r.title)}</a>`).join("")}</div>` : ""}</details>`;
}
/* ---------- 엔지니어 진단 의견: 문서형 편집기 ----------
   보고서에 담기는 글을 제목·소제목·번호·글머리·들여쓰기·표로 정리합니다. 저장은 글 그대로(api/inc/diag_doc.php 와 같은 규칙):
   # 제목 · ## 소제목 · 1. 번호 · - 글머리 · 앞 공백 2칸 = 한 단계 · | 칸 | 칸 | 표 · **굵게**
   예전 글([제목], ■ 소제목, - **강조**)도 같은 규칙으로 읽어 기호 없이 보여 줍니다. */
function dxParse(text) {
  const out = []; let tbl = null;
  const lvOf = (sp) => Math.min(3, Math.floor([...sp].reduce((n, ch) => n + (ch === "\t" ? 2 : 1), 0) / 2));
  const strip = (s) => s.replace(/\*\*(.+?)\*\*/g, "$1").replace(/`([^`]+)`/g, "$1").trim();
  const flush = () => { if (tbl) { out.push({ t: "table", rows: tbl }); tbl = null; } };
  String(text || "").replace(/\r\n?/g, "\n").split("\n").forEach((raw) => {
    const ln = raw.replace(/\s+$/, ""), tr = ln.trim(); let m;
    if (tr.length > 1 && tr[0] === "|" && tr.endsWith("|")) {
      const inner = tr.slice(1, -1); if (!tbl) tbl = [];
      if (!(/^[\s:\-|]+$/.test(inner) && inner.includes("-"))) tbl.push(inner.split("|").map((c) => strip(c)));
      return;
    }
    flush();
    if (tr === "") { if (out.length && out[out.length - 1].t !== "gap") out.push({ t: "gap" }); return; }
    if ((m = tr.match(/^(#{1,6})\s+(.+)$/))) return out.push({ t: m[1].length === 1 ? "h1" : "h2", text: strip(m[2]) });
    if ((m = tr.match(/^\[([^\[\]]{1,60})\]$/))) return out.push({ t: "h1", text: m[1].trim() });
    if ((m = tr.match(/^[■▶◆]\s*(.+)$/))) return out.push({ t: "h2", text: strip(m[1]) });
    if ((m = tr.match(/^\*\*([^*]+)\*\*\s*:?$/))) return out.push({ t: "h2", text: m[1].trim() });
    if ((m = ln.match(/^([ \t]*)(\d{1,3})[.)]\s+(.+)$/))) return out.push({ t: "ol", lv: lvOf(m[1]), n: +m[2], text: m[3].trim() });
    if ((m = ln.match(/^([ \t]*)(?:[-•·∙▪◦]|\*(?!\*))\s+(.+)$/))) return out.push({ t: "ul", lv: lvOf(m[1]), text: m[2].trim() });
    out.push({ t: "p", lv: lvOf(ln.match(/^[ \t]*/)[0]), text: tr });
  });
  flush();
  while (out.length && out[out.length - 1].t === "gap") out.pop();
  return out;
}
function dxInline(s) { return esc(String(s).replace(/`([^`]+)`/g, "$1")).replace(/\*\*(.+?)\*\*/g, "<b>$1</b>").replace(/\*\*/g, ""); }
function dxHtml(text) {
  const out = []; let stack = [];
  const str = (l) => `<${l.tag}${l.tag === "ol" && l.start > 1 ? ` start="${l.start}"` : ""}>${l.items.map((it) => `<li>${it.html}${it.kids.map(str).join("")}</li>`).join("")}</${l.tag}>`;
  dxParse(text).forEach((b) => {
    if (b.t === "ol" || b.t === "ul") {
      const L = Math.min(b.lv, stack.length); stack.length = Math.min(stack.length, L + 1);
      let list = stack[L];
      if (!list || list.tag !== b.t) {
        list = { tag: b.t, start: b.n || 1, items: [] };
        if (L === 0) out.push(list); else { const up = stack[L - 1].items; up[up.length - 1].kids.push(list); }
        stack[L] = list; stack.length = L + 1;
      }
      list.items.push({ html: dxInline(b.text) || "<br>", kids: [] }); return;
    }
    stack = [];
    if (b.t === "h1") out.push(`<h3>${dxInline(b.text)}</h3>`);
    else if (b.t === "h2") out.push(`<h4>${dxInline(b.text)}</h4>`);
    else if (b.t === "p") out.push(`<p${b.lv ? ` data-lv="${b.lv}"` : ""}>${dxInline(b.text)}</p>`);
    else if (b.t === "table" && b.rows.length) { const n = Math.max(...b.rows.map((r) => r.length)); out.push(`<table><tbody>${b.rows.map((r, i) => `<tr>${Array.from({ length: n }, (_, k) => `<${i ? "td" : "th"}>${esc(r[k] || "") || "<br>"}</${i ? "td" : "th"}>`).join("")}</tr>`).join("")}</tbody></table>`); }
  });
  return out.map((x) => typeof x === "string" ? x : str(x)).join("");
}
/* 편집기 안의 문서 → 저장할 글 */
function dxText(root) {
  const out = [], BLOCK = "p,div,ul,ol,table,h1,h2,h3,h4,h5,h6,blockquote";
  const blank = () => { if (out.length && out[out.length - 1] !== "") out.push(""); };
  const inl = (n) => { let s = ""; n.childNodes.forEach((c) => {
    if (c.nodeType === 3) s += c.nodeValue.replace(/\u00a0/g, " ").replace(/\s*\n\s*/g, " ");
    else if (c.nodeType === 1) { const t = c.tagName; if (t === "BR") s += "\n"; else if (t === "UL" || t === "OL" || t === "TABLE") return; else {
      const x = inl(c), bold = t === "B" || t === "STRONG" || c.style.fontWeight === "bold" || +c.style.fontWeight >= 600;
      s += bold && x.trim() ? x.replace(/^(\s*)([\s\S]*?)(\s*)$/, (m0, a, mid, z) => a + "**" + mid.replace(/\*\*/g, "") + "**" + z) : x; } }
  }); return s.replace(/\*\*\*\*/g, ""); };
  const one = (s) => s.replace(/\n+/g, " ").replace(/\s{2,}/g, " ").trim();
  const list = (el, lv) => { let n = el.tagName === "OL" ? (+el.getAttribute("start") || 1) : 0;
    [...el.children].forEach((li) => {
      if (li.tagName === "UL" || li.tagName === "OL") return list(li, lv + 1);
      const t = one(inl(li)); if (t) out.push("  ".repeat(Math.min(lv, 3)) + (el.tagName === "OL" ? n++ + ". " : "- ") + t);
      [...li.children].forEach((c) => { if (c.tagName === "UL" || c.tagName === "OL") list(c, lv + 1); });
    }); };
  const table = (el) => { const rows = [...el.rows].map((r) => [...r.cells].map((c) => one(inl(c)).replace(/\|/g, "/").replace(/\*\*/g, ""))).filter((r, i) => r.length && (i === 0 || r.some((c) => c))); // 빈 줄은 저장하지 않음
    if (!rows.length || !rows.some((r) => r.some((c) => c))) return; blank();
    rows.forEach((r, i) => { out.push("| " + r.join(" | ") + " |"); if (i === 0) out.push("|" + r.map(() => " --- ").join("|") + "|"); }); out.push(""); };
  const walk = (el, lv) => el.childNodes.forEach((c) => {
    if (c.nodeType === 3) { const t = c.nodeValue.replace(/\u00a0/g, " ").trim(); if (t) out.push("  ".repeat(lv) + t); return; }
    if (c.nodeType !== 1) return; const t = c.tagName;
    if (/^H[1-6]$/.test(t)) { const x = one(inl(c)).replace(/\*\*/g, ""); if (x) { blank(); out.push((+t[1] <= 3 ? "# " : "## ") + x); } }
    else if (t === "UL" || t === "OL") list(c, lv);
    else if (t === "TABLE") table(c);
    else if (t === "BLOCKQUOTE") walk(c, Math.min(lv + 1, 3));
    else if (t === "BR") blank();
    else { const dl = Math.min(3, lv + (+c.dataset.lv || 0));
      if (c.querySelector(BLOCK)) return walk(c, dl);
      const x = inl(c); if (!x.trim()) return blank();
      x.split("\n").forEach((l) => { if (l.trim()) out.push("  ".repeat(dl) + l.trim()); }); }
  });
  walk(root, 0);
  while (out.length && out[out.length - 1] === "") out.pop();
  return out.join("\n");
}
/* textarea(#diag) 를 문서형 편집기로. 값은 계속 textarea 가 갖고(저장·AI 대화가 그대로 씀), 편집기와 서로 맞춥니다 */
// ② AI 조언 칸(빈칸·조언 글) 높이 = 옆 ③ 진단 의견 칸 높이. 서식 줄이 두 줄로 접히거나 창 크기가 바뀌어도 따라감 (넓게 보기면 맞추지 않음)
function pairSync() {
  const dx = $(".pair .dx"), sec = $("#sec-2"); if (!dx || !sec) return;
  const set = () => { const h = dx.classList.contains("wide") ? 0 : dx.offsetHeight; if (h) sec.style.setProperty("--pair-box-h", h + "px"); else sec.style.removeProperty("--pair-box-h"); };
  set(); if (window.ResizeObserver) { if (pairSync.ro) pairSync.ro.disconnect(); pairSync.ro = new ResizeObserver(set); pairSync.ro.observe(dx); }
}
function dxMount(ta, editable) {
  if (!ta) return;
  const wrap = document.createElement("div"); wrap.className = "dx" + (S.dxWide ? " wide" : "");
  const B = (k, label, title) => `<button type="button" class="dx-b" data-dx="${k}" title="${title}">${label}</button>`;
  wrap.innerHTML = (editable ? `<div class="dx-bar" role="toolbar" aria-label="진단 의견 서식">
    ${B("h1", "제목", "이 줄을 큰 제목으로")}${B("h2", "소제목", "이 줄을 소제목으로")}${B("p", "본문", "이 줄을 보통 글로")}<span class="dx-sep"></span>
    ${B("b", "<b>가</b>", "고른 글을 굵게 (Ctrl+B)")}${B("ol", "1. 번호", "번호 항목")}${B("ul", "• 글머리", "글머리 항목")}${B("in", "들여쓰기", "한 단계 안으로 (Tab)")}${B("out", "내어쓰기", "한 단계 밖으로 (Shift+Tab)")}<span class="dx-sep"></span>
    ${B("tbl", "▦ 표", "3칸 3줄 표 넣기 (첫 줄이 머리줄)")}<span class="dx-tb" hidden>${B("r+", "줄 추가", "아래에 줄 추가")}${B("c+", "칸 추가", "오른쪽에 칸 추가")}${B("r-", "줄 삭제", "이 줄 삭제")}${B("c-", "칸 삭제", "이 칸(열) 삭제")}</span>
    <span class="grow"></span>${B("raw", "기호로 편집", "서식 기호(#, -, |)가 보이는 글로 직접 고칩니다")}${B("wide", S.dxWide ? "⤡ 좁게" : "⤢ 넓게", "편집 칸을 화면 너비로 넓히거나 되돌립니다")}</div>` : "")
    + `<div class="dx-ed" ${editable ? 'contenteditable="true"' : ""} role="textbox" aria-multiline="true" aria-label="엔지니어 진단 의견" data-ph="${esc(ta.getAttribute("placeholder") || "")}"></div>`;
  ta.after(wrap); wrap.append(ta); ta.classList.add("dx-raw"); ta.hidden = true;
  const ed = $(".dx-ed", wrap), desc = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, "value");
  const render = () => { ed.innerHTML = dxHtml(desc.get.call(ta)); };
  const sync = () => { desc.set.call(ta, dxText(ed)); if (!ed.textContent.trim() && !ed.querySelector("table")) ed.innerHTML = ""; };
  Object.defineProperty(ta, "value", { configurable: true, get() { return desc.get.call(ta); }, set(v) { desc.set.call(ta, v); render(); } }); // 다른 곳에서 값을 넣으면(AI 수정안 넣기 등) 편집기도 함께 바뀜
  render();
  if (!editable) return;
  try { document.execCommand("defaultParagraphSeparator", false, "p"); } catch (e) { /* 옛 브라우저 */ }
  const cellAt = () => { let n = getSelection().anchorNode; while (n && n !== ed) { if (n.nodeType === 1 && (n.tagName === "TD" || n.tagName === "TH")) return n; n = n.parentNode; } return null; };
  const inLi = () => { let n = getSelection().anchorNode; while (n && n !== ed) { if (n.nodeType === 1 && n.tagName === "LI") return true; n = n.parentNode; } return false; };
  const caret = (el) => { const r = document.createRange(); r.selectNodeContents(el); r.collapse(true); const s = getSelection(); s.removeAllRanges(); s.addRange(r); };
  // 블록(표·붙여 넣은 여러 줄)은 지금 줄 아래에 넣습니다. 지금 줄이 비어 있으면 그 자리에 넣습니다
  const putBlocks = (html) => { const tmp = document.createElement("div"); tmp.innerHTML = html; const nodes = [...tmp.childNodes]; if (!nodes.length) return null;
    let ref = getSelection().anchorNode; if (!ref || !ed.contains(ref)) ref = null; while (ref && ref !== ed && ref.parentNode !== ed) ref = ref.parentNode; if (ref === ed) ref = null;
    if (ref && ref.nodeType === 3) { const p0 = document.createElement("p"); ref.replaceWith(p0); p0.append(ref); ref = p0; }
    if (ref && !ref.textContent.trim() && !ref.querySelector("table")) ref.replaceWith(...nodes); else if (ref) ref.after(...nodes); else ed.append(...nodes);
    return nodes; };
  const caretEnd = (el) => { const r = document.createRange(); r.selectNodeContents(el); r.collapse(false); const s0 = getSelection(); s0.removeAllRanges(); s0.addRange(r); };
  const tbState = () => { const tb = $(".dx-tb", wrap); if (tb) tb.hidden = !cellAt(); };
  const cmd = (k) => {
    const X = (c, v) => document.execCommand(c, false, v);
    if (k === "raw") { const raw = ta.hidden; if (raw) { ta.hidden = false; ed.hidden = true; } else { ta.hidden = true; ed.hidden = false; render(); }
      $$(".dx-b", wrap).forEach((b) => { if (b.dataset.dx !== "raw" && b.dataset.dx !== "wide") b.disabled = raw; }); $('[data-dx="raw"]', wrap).textContent = raw ? "문서로 보기" : "기호로 편집"; return; }
    if (k === "wide") { S.dxWide = !S.dxWide; wrap.classList.toggle("wide", S.dxWide); wrap.closest(".card").classList.toggle("dx-wide", S.dxWide); $('[data-dx="wide"]', wrap).textContent = S.dxWide ? "⤡ 좁게" : "⤢ 넓게"; return; }
    ed.focus();
    const cell = cellAt();
    if (k === "h1") X("formatBlock", "H3"); else if (k === "h2") X("formatBlock", "H4"); else if (k === "p") X("formatBlock", "P");
    else if (k === "b") X("bold"); else if (k === "ol") X("insertOrderedList"); else if (k === "ul") X("insertUnorderedList");
    else if (k === "in") X("indent"); else if (k === "out") X("outdent");
    else if (k === "tbl") { if (cell) return toast("표 안에는 표를 넣을 수 없습니다.", "err"); const ns = putBlocks(`<table><tbody><tr>${"<th><br></th>".repeat(3)}</tr>${`<tr>${"<td><br></td>".repeat(3)}</tr>`.repeat(2)}</tbody></table><p><br></p>`); caret(ns[0].rows[0].cells[0]); }
    else if (cell) { const tr = cell.parentNode, tb = cell.closest("table"), ri = tr.rowIndex, ci = cell.cellIndex, n = tr.cells.length;
      if (k === "r+") { const nr = tb.insertRow(ri + 1); for (let i = 0; i < n; i++) nr.insertCell().innerHTML = "<br>"; caret(nr.cells[ci]); }
      if (k === "c+") [...tb.rows].forEach((r) => { const c = document.createElement(r.rowIndex === 0 ? "th" : "td"); c.innerHTML = "<br>"; r.insertBefore(c, r.cells[ci + 1] || null); });
      if (k === "r-") { if (tb.rows.length > 1) { tb.deleteRow(ri); caret(tb.rows[Math.min(ri, tb.rows.length - 1)].cells[ci]); } else tb.remove(); }
      if (k === "c-") { if (n > 1) { [...tb.rows].forEach((r) => r.cells[ci] && r.deleteCell(ci)); caret(tr.cells[Math.min(ci, n - 2)]); } else tb.remove(); }
    }
    sync(); tbState();
  };
  $(".dx-bar", wrap).onmousedown = (e) => { if (e.target.closest(".dx-b")) e.preventDefault(); }; // 글에서 고른 자리를 잃지 않게
  $(".dx-bar", wrap).onclick = (e) => { const b = e.target.closest(".dx-b"); if (b && !b.disabled) cmd(b.dataset.dx); };
  ed.addEventListener("input", sync);
  ed.addEventListener("keyup", tbState); ed.addEventListener("mouseup", tbState);
  ed.addEventListener("keydown", (e) => {
    if (e.key !== "Tab") return; const cell = cellAt();
    if (cell) { e.preventDefault(); const all = [...cell.closest("table").querySelectorAll("th,td")], i = all.indexOf(cell) + (e.shiftKey ? -1 : 1);
      if (i >= all.length) { cmd("r+"); const tb = cell.closest("table"); caret(tb.rows[tb.rows.length - 1].cells[0]); } else if (i >= 0) caret(all[i]); return; }
    if (inLi()) { e.preventDefault(); cmd(e.shiftKey ? "out" : "in"); }
  });
  ed.addEventListener("paste", (e) => { e.preventDefault(); const t = (e.clipboardData || window.clipboardData).getData("text/plain"); if (!t) return;
    if (/\n/.test(t.trim()) && !cellAt()) { const ns = putBlocks(dxHtml(t)); if (ns) { caretEnd(ns[ns.length - 1]); sync(); } } else document.execCommand("insertText", false, t.replace(/\s*\n\s*/g, " ")); });
  ed.addEventListener("drop", (e) => e.preventDefault());
  if (S.dxWide) wrap.closest(".card").classList.add("dx-wide");
}
function eqCard(e, wide) {
  const a = e.analysis || { score: 0, status: "normal", findings: [], capacity: {} };
  const cap = a.capacity || {};
  return `<div class="card"><div class="row">${ring(a.score, a.status)}<div class="grow"><div class="small muted">System ${e.seq}</div><b style="font-size:15px">${esc(e.name)} · ${esc(e.model || "-")}</b>
    <div class="small muted">S/N ${esc(e.serial || "-")} · OS ${e.os_version ? esc(e.os_version) : '<span title="이 보고서에 쓴 로그에 NetApp Release 줄이 없습니다">로그에 없음</span>'}</div><div style="margin-top:4px">${chip(a.status, a.status_label)}</div></div></div>
    ${cap.total_gb ? `<div style="margin-top:12px"><div class="row small"><span>Data 용량</span><b class="right">${cap.pct}% · ${gb(cap.used_gb)} / ${gb(cap.total_gb)}</b></div><div class="bar"><i data-w="${cap.pct}" style="background:${cap.pct >= 95 ? "var(--red)" : cap.pct >= 85 ? "var(--amber)" : "var(--blue)"}"></i></div></div>` : '<div class="small muted" style="margin-top:12px">용량 데이터 없음 (로그 미연결)</div>'}
    ${wide && e.aggregates.length ? `<div class="grid g2" style="margin-top:12px">${e.aggregates.slice(0, 8).map((g) => `<div><div class="row small"><span class="mono">${esc(g.name)}</span><span class="right">${g.pct}%</span></div><div class="bar"><i data-w="${g.pct}" style="background:${g.pct >= 95 ? "var(--red)" : g.pct >= 85 ? "var(--amber)" : "var(--blue)"}"></i></div></div>`).join("")}</div>` : ""}
    ${eqInfo(e)}
    ${e.repair_line ? `<div class="small repair-line" style="margin-top:8px;color:var(--amber-t,#9a6a00)" title="로그 보관함에서 로그를 열면 옮긴 조각·뺀 줄을 하나씩 볼 수 있습니다">🛠 ${esc(e.repair_line)}</div>` : ""}
    <div style="margin-top:12px">${a.findings.length ? a.findings.map((f, i) => `<div class="finding"><span class="sev ${f.severity}"></span><div class="grow"><b class="small">${esc(f.title)}</b>${evLine(f)}<div class="small muted">${esc(f.recommendation)}</div><div class="ev-acts">${evidenceHtml(f.evidence)}${guideHtml(f.guide)}</div></div>
        ${can("report.edit") && f.severity !== "info" ? `<button class="btn sm" data-ign="${e.id}:${i}" title="이 항목을 판정에서 빼기">무시</button>` : ""}</div>`).join("")
      : '<div class="ok-box">주요 이상 징후가 없습니다.</div>'}
    ${(a.ignored || []).length ? `<details style="margin-top:8px"><summary class="small muted" style="cursor:pointer">무시 설정 항목 ${a.ignored.length}건 (판정·점수에서 제외)</summary>${a.ignored.map((f) => `<div class="finding"><span class="sev info"></span><div class="grow"><span class="small ign">${esc(f.title)}</span>
        <div class="small muted">${f.ignored.all ? "모든 장비" : "이 장비"} · ${esc(f.ignored.reason || "사유 없음")}</div></div>${can("report.edit") ? `<button class="btn sm" data-unign="${f.ignored.id}">해제</button>` : ""}</div>`).join("")}</details>` : ""}</div></div>`;
}
// 진단 항목 '무시' 설정 → 이 장비의 이후·과거 보고서에 계속 반영 (모든 장비 공통은 관리자만)
function bindIgnore(v, R, reload) {
  $$("[data-ign]", v).forEach((b) => b.onclick = () => {
    const [eid, i] = b.dataset.ign.split(":").map(Number); const e = R.equipments.find((x) => x.id === eid); const f = e.analysis.findings[i];
    const m = modal(`<h3>진단 항목 무시 설정</h3><div class="finding"><span class="sev ${f.severity}"></span><div><b class="small">${esc(f.title)}</b><div class="small muted">${esc(f.category)} · ${esc(f.detail || "")}</div></div></div>
      <label class="f">적용 범위</label><label class="row small" style="gap:6px"><input type="radio" name="isc" value="eq" checked> 이 장비(${esc(e.name)})에만 — 이후 보고서와 다시 분석하는 과거 보고서에 계속 적용</label>
      ${can("user.manage") ? '<label class="row small" style="gap:6px;margin-top:4px"><input type="radio" name="isc" value="all"> 모든 장비 (관리자)</label>' : ""}
      <label class="f">사유</label><input type="text" id="irs" placeholder="예: 고객 요청으로 사용하지 않는 포트, 시험용 볼륨 등">
      <p class="small muted">수치가 달라져도(예: 사용률 91% → 93%) 같은 항목으로 보고 계속 뺍니다. [시스템 설정 › 무시 설정 항목]에서 언제든 해제할 수 있습니다.</p>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="igo">무시 설정</button></div>`);
    $("#igo", m).onclick = (ev) => busy(ev.target, async () => {
      const all = ($("[name=isc]:checked", m) || {}).value === "all";
      await api("ignore-rules", { method: "POST", body: { equipment_id: all ? null : eid, key: f.key, category: f.category, title: f.title, reason: $("#irs", m).value, report_id: R.id } });
      m.remove(); reload("무시 설정을 반영해 다시 분석했습니다. ⑥ 최종 확정(또는 검토본 미리 보기) 때 보고서에 반영됩니다.", true);
    });
  });
  $$("[data-unign]", v).forEach((b) => b.onclick = async () => { if (await confirmBox("무시 설정을 해제할까요? 다시 판정에 포함됩니다.")) { await api(`ignore-rules/${b.dataset.unign}?report_id=${R.id}`, { method: "DELETE" }); reload("무시 설정을 해제했습니다.", true); } });
}

// 서비스 코드별 보고서 구성 안내 · 작업 내역 입력 카드
const SEC_KO = { system: "용량·진단", util: "CPU·디스크·네트워크 사용률", checks: "점검 항목 결과표", visual: "육안 점검" };
function svcHint(codes, here) {
  const P = (S.catalog || {}).service_profile || {}; const cs = (codes || []).filter((c) => P[c]); const use = cs.length ? cs : ["PM"];
  const sec = [...new Set(use.flatMap((c) => P[c] ? P[c].sections : []))];
  const work = cs.filter((c) => P[c].fields.length);
  return `📄 보고서 구성: ${sec.map((x) => SEC_KO[x]).join(" · ") || "작업 내역"}${work.length ? ` + <b>서비스 작업 내역</b>(${work.join(", ")})${here ? "" : " — 보고서 상세 화면에서 입력"}` : ""}${cs.length ? "" : " (코드 미선택 = PM)"}`;
}
function svcCard(R, editable) {
  const P = (S.catalog || {}).service_profile || {}; const sv = (R.plan && R.plan.service) || {};
  const cs = (R.service_codes || []).filter((c) => P[c] && P[c].fields.length);
  if (!cs.length) return `<div class="small muted" style="margin-top:10px">${svcHint(R.service_codes)}</div>`;
  return `<div class="card" style="margin-top:16px"><h3>🛠 서비스 작업 내역 </h3><div class="small muted" style="margin:-6px 0 10px">${svcHint(R.service_codes, true)} · 적은 칸만 보고서에 들어갑니다</div>
    <div class="grid ${cs.length > 1 ? "g2" : ""}">${cs.map((c) => `<div><b>${esc(c)} · ${esc(P[c].label)}</b>${P[c].fields.map(([k, l, ph]) => `<label class="f">${esc(l)}</label>
      <textarea data-svc="${c}.${k}" rows="2" style="min-height:54px" placeholder="${esc(ph)}" ${editable ? "" : "readonly"}>${esc((sv[c] || {})[k] || "")}</textarea>`).join("")}</div>`).join("")}</div>
    ${editable ? '<div class="row" style="margin-top:10px"><button class="btn right" id="svc-save">작업 내역 저장</button></div>' : ""}</div>`;
}
// 장비 카드 아래 한 줄 정보: 점검 항목 결과(cDOT·7-Mode), 제외한 볼륨, 자동 선택한 로그, 성능 아카이브
const CK_LABEL = { normal: ["정상", "normal"], warning: ["요주의", "warning"], critical: ["위험", "critical"], info: ["참고", "gray"], missing: ["로그 없음", "gray"] };
function eqInfo(e) {
  const out = [];
  const cs = e.cmd_summary || {};
  if ((e.os_mode === "cdot" || e.os_mode === "7mode") && Object.keys(cs).length) out.push(`<div class="row small" style="gap:4px;flex-wrap:wrap"><span class="muted">점검 항목</span>${Object.entries(CK_LABEL).filter(([k]) => cs[k]).map(([k, [l, c]]) => `<span class="chip ${c}" style="font-size:11px">${l} ${cs[k]}</span>`).join("")}</div>`);
  if (e.util && (e.util.nodes.length || e.util.ifaces.length)) {
    const lv = (x) => x == null ? "gray" : x >= 80 ? "critical" : x >= 60 ? "warning" : "normal";
    out.push(`<div class="row small" style="gap:4px;flex-wrap:wrap"><span class="muted">사용률</span>${e.util.nodes.map((n) => `<span class="chip ${lv(Math.max(n.cpu_avg || 0, n.disk_avg || 0))}" style="font-size:11px">${esc(n.node)} CPU ${n.cpu_avg ?? "-"}% · 디스크 ${n.disk_avg ?? "-"}%</span>`).join("")}
      ${e.util.ifaces.slice(0, 3).map((x) => `<span class="chip ${lv(x.util)}" style="font-size:11px">${esc(x.if)} ${x.util ?? "-"}%</span>`).join("")}</div>`);
  }
  if (e.auto_logs) out.push('<div class="small muted">📄 로그를 고르지 않아 이 장비의 가장 최근 로그를 썼습니다.</div>');
  if (e.volumes_hidden) out.push(`<div class="small muted">🙈 SVM 루트·제외 설정 볼륨 ${e.volumes_hidden}개는 보고서에서 뺐습니다.</div>`);
  if (e.perf) out.push(`<div class="small">📈 성능 아카이브 <b>${esc(e.perf.file)}</b> · ${esc(e.perf.uploaded || "")} · 성능 진단 ${e.perf.findings}건 <a href="#" data-pv="${e.perf.id}">자세히</a></div>`);
  return out.length ? `<div style="margin-top:10px;display:grid;gap:4px">${out.join("")}</div>` : "";
}

async function editReportMeta(R, reload) {
  const cust = await api("customers/" + R.customer_id);
  const logs = await api(`customers/${R.customer_id}/logs?period=all`);
  const tpls = await api("templates?customer_id=" + R.customer_id);
  const C = S.catalog;
  const m = modal(`<h3>보고서 정보 수정</h3>
    <div class="grid g2"><div><label class="f">제목</label><input type="text" id="m-ti" value="${esc(R.title)}"></div><div><label class="f">${R.report_type === "workplan" ? "작성일" : "점검일"}</label><input type="date" id="m-dt" value="${esc(R.inspection_date)}">${R.report_type === "workplan" ? "" : `<label class="row small" style="gap:6px;margin-top:4px"><input type="checkbox" id="m-dta" ${R.inspection_src !== "input" ? "checked" : ""}> 로그 수집일자로 (직접 넣으려면 해제)</label>`}</div>
    <div><label class="f">보고서 종류</label><select id="m-ty">${Object.entries(C.report_types).map(([k, l]) => `<option value="${k}" ${k === R.report_type ? "selected" : ""}>${l}</option>`).join("")}</select></div>
    <div><label class="f">작업 유형</label><select id="m-st"><option value="">-</option>${Object.entries(C.work_subtypes).map(([k, l]) => `<option value="${k}" ${k === R.work_subtype ? "selected" : ""}>${l}</option>`).join("")}</select></div>
    <div><label class="f">담당 엔지니어 <span class="small muted">(보고서 연락처)</span></label><select id="m-en">${(C.engineers || []).map((u) => `<option value="${u.id}" ${u.id === R.engineer_id ? "selected" : ""}>${esc(u.name)}</option>`).join("")}</select></div>
    <div><label class="f">고객 전용 양식</label><select id="m-tp"><option value="">(없음)</option>${tpls.map((t) => `<option value="${t.id}" ${t.id === R.template_id ? "selected" : ""}>${esc(t.name)}</option>`).join("")}</select></div></div>
    <label class="f">장비</label><div class="row">${cust.equipment.map((e) => `${e.maint_off && !R.equipment_ids.includes(e.id) ? `<label class="chip eqc-off" title="${EQ_EXCL_MSG}"><input type="checkbox" disabled> ${esc(e.name)} (유지보수 중단)</label>` : `<label class="chip gray"><input type="checkbox" class="m-eq" value="${e.id}" ${R.equipment_ids.includes(e.id) ? "checked" : ""}> ${esc(e.name)}</label>`}`).join("")}</div>
    <label class="f">로그</label><div style="max-height:200px;overflow:auto">${logs.map((l) => `<label class="file-row"><input type="checkbox" class="m-lg" value="${l.id}" ${R.log_ids.includes(l.id) ? "checked" : ""}><span class="grow">${esc(l.original_name)} <span class="small muted">${esc(l.equipment_name)} · ${dt(l.collected_at)}</span>${l.past ? ' <span class="chip gray">지난 점검</span>' : ""}</span></label>`).join("")}</div>
    <label class="row small" style="margin-top:10px;gap:6px"><input type="checkbox" id="m-pf" ${R.include_perf !== false ? "checked" : ""}> 성능 아카이브 분석 결과를 보고서에 넣기 (특별점검 보고서만)</label>
    <p class="small muted">장비/로그를 바꾸면 분석이 다시 실행되고, 완료된 보고서는 '검토 중'으로 돌아가 최종 확정을 다시 받습니다.</p>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="m-save">저장 · 재분석</button></div>`, "wide");
  $("#m-save", m).onclick = (e) => busy(e.target, async () => {
    await api("reports/" + R.id, { method: "PUT", body: { customer_id: R.customer_id, report_type: $("#m-ty", m).value, work_subtype: $("#m-st", m).value, template_id: +$("#m-tp", m).value || null,
      title: $("#m-ti", m).value, inspection_date: $("#m-dta", m)?.checked ? "" : $("#m-dt", m).value, inspection_auto: !!$("#m-dta", m)?.checked, equipment_ids: $$(".m-eq:checked", m).map((x) => +x.value), log_ids: $$(".m-lg:checked", m).map((x) => +x.value),
      service_codes: R.service_codes, plan: R.plan, engineer_id: +$("#m-en", m).value || null, include_perf: $("#m-pf", m).checked } });
    m.remove(); await reload("수정되었습니다.");
  });
}

const signDefault = (c, type) => !!c && c.report_mode === "sign" && (!(c.sign_types || []).length || c.sign_types.includes(type));
const FILE_KIND = { signed: "고객 서명본", scan: "고객 서명본 (종이 스캔)", sheet: "현장 점검표 스캔" };
const signChip = (sg) => sg.status === "done" ? '<span class="chip normal sg-chip">✍️ 서명 완료</span>' : '<span class="chip warning sg-chip">✍️ 서명 대기</span>';
function signPanel(R) {
  const SG = R.sign || {}, done = SG.status === "done", fin = ["completed", "sent"].includes(R.status);
  const open = (SG.requests || []).find((q) => q.state === "open");
  const sendOk = can("report.send") && !(R.approval?.pending && !R.approval.can_approve);
  const tl = (SG.requests || []).length ? `<details class="sg-hist"${done ? "" : " open"}><summary>서명 기록 ${SG.requests.length}건</summary><div class="timeline">${SG.requests.map((q) => `<div class="tl"><b>${esc(q.state_label)}</b> <span class="small muted">${esc(q.method_label)}${q.revision ? ` · R${q.revision}` : ""}</span>
      <div class="small">${esc(q.signer || q.signed_name || "-")}${q.email ? ` &lt;${esc(q.email)}&gt;` : ""} · 요청 ${esc(q.created_at)}${q.state === "open" ? ` · ${esc(q.expires_at)}까지` : ""}${q.opened_at && !q.signed_at ? ` · 열어 봄 ${esc(q.opened_at)}` : ""}</div>
      ${q.signed_at ? `<div class="small">서명 ${esc(q.signed_at)} · ${esc(q.signed_name)}${q.signed_title ? " " + esc(q.signed_title) : ""}${q.ip ? ` · IP ${esc(q.ip)}` : ""}</div>` : ""}
      ${q.mail_status === "failed" ? `<div class="small" style="color:var(--red-t)">메일 실패: ${esc(q.mail_error)}</div>` : ""}${q.revoke_reason ? `<div class="small muted">취소 사유: ${esc(q.revoke_reason)}</div>` : ""}</div>`).join("")}</div></details>` : "";
  if (!SG.required) return (can("report.edit") && R.status !== "sent" ? `<label class="row sg-toggle"><input type="checkbox" id="sg-on"> <span>이번 보고서는 <b>고객 서명</b>을 받고 보내기</span></label>` : "") + tl;
  const who = SG.signers?.length ? SG.signers.map((c) => esc(c.name)).join(", ") : '<span style="color:var(--red-t)">운영담당자 없음</span>';
  let h = `<div class="sg-box ${done ? "done" : "wait"}"><div class="row"><b class="grow">${done ? "✍️ 고객 서명 완료" : "✍️ 고객 서명 확인 필요"}</b>${!done && can("report.edit") ? '<label class="small row" style="gap:4px"><input type="checkbox" id="sg-on" checked> 서명 받기</label>' : ""}</div>`;
  if (done) h += `<div class="small" style="margin-top:4px">${esc(SG.signed_name)} · ${esc(SG.signed_at || "")} · ${esc(SG.method_label)}<br>서명본은 유지보수 담당자 · 운영담당자 · 담당 엔지니어에게 자동으로 보냅니다.</div>
    ${sendOk ? '<div class="row" style="margin-top:10px"><button class="btn sm" id="sg-deliver">서명본 다시 보내기</button></div>' : ""}`;
  else {
    h += `<div class="small sg-who">서명: ${who} <span class="muted">(운영담당자)</span> → 서명본 받는 분: ${SG.deliver_to?.length ? SG.deliver_to.map(esc).join(", ") : "-"}${SG.deliver_cc?.length ? ` <span class="muted">· 참조 ${SG.deliver_cc.map(esc).join(", ")}</span>` : ""}</div>`;
    if (!fin) h += '<div class="small muted" style="margin-top:6px">최종 확정하면 서명을 요청할 수 있습니다.</div>';
    else if (!can("report.send")) h += '<div class="small muted" style="margin-top:6px">서명 요청은 발송 권한이 있는 사용자가 합니다.</div>';
    else {
      if (open) h += `<div class="small sg-open">${I.info}<span><b>${esc(open.signer)}</b>님께 ${open.method === "onsite" ? "현장 서명 화면을 열었습니다" : "서명 요청을 보냈습니다"} · ${esc(open.created_at)} · ${esc(open.expires_at)}까지${open.opened_at ? ` · <b>열어 봄</b> ${esc(open.opened_at)}` : " · 아직 열어 보지 않음"}</span></div>`;
      h += `<div class="sg-acts">${sendOk ? `<button class="btn primary sm" id="sg-req">✉️ ${open ? "서명 요청 다시 보내기" : "서명 요청 메일"}</button><button class="btn sm" id="sg-onsite">📱 현장에서 바로 서명</button><button class="btn sm" id="sg-paper">📄 종이 서명본 올리기</button>` : '<span class="small muted">위험 판정이라 팀장 승인 뒤에 서명을 요청할 수 있습니다.</span>'}${open ? '<button class="btn sm ghost" id="sg-cancel">요청 취소</button>' : ""}</div>`;
    }
  }
  return h + "</div>" + tl;
}
function bindSign(R, reload) {
  const id = R.id;
  $("#sg-on") && ($("#sg-on").onchange = (e) => busy(e.target, async () => {
    const on = e.target.checked;
    if (!on && (R.sign.requests || []).some((q) => q.state === "open") && !await confirmBox("보낸 서명 요청이 취소됩니다. 서명 받기를 끌까요?", "끄기")) { e.target.checked = true; return; }
    await api(`reports/${id}/sign-required`, { method: "PUT", body: { on } }); await reload(on ? "이 보고서는 고객 서명을 받은 뒤 보냅니다." : "이 보고서는 서명 없이 바로 보냅니다.");
  }));
  $("#sg-req") && ($("#sg-req").onclick = () => signRequestDialog(R, reload));
  $("#sg-onsite") && ($("#sg-onsite").onclick = () => signOnsiteDialog(R, reload));
  $("#sg-paper") && ($("#sg-paper").onclick = () => signPaperDialog(R, reload));
  $("#sg-cancel") && ($("#sg-cancel").onclick = (e) => busy(e.target, async () => {
    if (!await confirmBox("보낸 서명 링크를 더 이상 쓸 수 없게 합니다. 취소할까요?", "요청 취소", "닫기")) return;
    await api(`reports/${id}/sign-cancel`, { method: "POST", body: {} }); await reload("서명 요청을 취소했습니다.");
  }));
  $("#sg-deliver") && ($("#sg-deliver").onclick = (e) => busy(e.target, async () => { await api(`reports/${id}/sign-deliver`, { method: "POST", body: {} }); await reload("서명본을 다시 보냈습니다."); }));
}
const signerPick = (SG) => {
  const cs = SG.contacts || [], def = (SG.signers || [])[0];
  return `<label class="f" for="sg-who">서명하실 분</label><select id="sg-who">${cs.map((c) => `<option value="${c.id}" ${def && def.id === c.id ? "selected" : ""}>${esc(c.name)}${c.position ? " " + esc(c.position) : ""} · ${esc(c.email)}${c.role === "ops" ? " (운영담당자)" : c.role === "maint" ? " (유지보수 담당자)" : ""}</option>`).join("")}<option value="0" ${cs.length ? "" : "selected"}>직접 입력…</option></select>
    <div class="grid g2 sg-manual" ${cs.length ? "hidden" : ""}><div><label class="f" for="sg-nm">이름</label><input type="text" id="sg-nm"></div><div><label class="f" for="sg-em">이메일</label><input type="email" id="sg-em" placeholder="name@example.com"></div></div>`;
};
const signerBind = (m) => { const s = $("#sg-who", m); s.onchange = () => { $(".sg-manual", m).hidden = s.value !== "0"; }; };
const signerBody = (m) => { const v = +$("#sg-who", m).value; return v ? { contact_id: v } : { name: $("#sg-nm", m).value.trim(), email: ($("#sg-em", m) || {}).value?.trim() || "" }; };
function signRequestDialog(R, reload) {
  const SG = R.sign || {};
  const m = modal(`<h3>✉️ 고객 서명 요청</h3><p class="small muted" style="margin-top:0">보고서 PDF와 <b>1회용 서명 링크</b>(${SG.days || 7}일 유효)를 메일로 보냅니다. 받는 분은 로그인 없이 보고서를 보고 손글씨로 서명합니다. 서명하면 서명본 PDF가 만들어져 ${SG.deliver_to?.length ? esc(SG.deliver_to.join(", ")) : "유지보수 담당자"}께 자동으로 갑니다.</p>
    ${signerPick(SG)}
    <label class="f" for="sg-msg">함께 보낼 말 (선택)</label><textarea id="sg-msg" rows="3" placeholder="예) 지난주 점검 결과입니다. 확인 후 서명 부탁드립니다."></textarea>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sg-go">서명 요청 보내기</button></div>`);
  signerBind(m);
  $("#sg-go", m).onclick = (e) => busy(e.target, async () => {
    const b = signerBody(m); if (!b.contact_id && (!b.name || !b.email)) throw new Error("서명하실 분의 이름과 이메일을 넣으세요.");
    await api(`reports/${R.id}/sign-request`, { method: "POST", body: { method: "web", message: $("#sg-msg", m).value, ...b } });
    m.remove(); await reload("서명 요청 메일을 보냈습니다. 서명하면 알림 없이 바로 서명본이 발송됩니다.");
  });
}
function signOnsiteDialog(R, reload) {
  const SG = R.sign || {};
  const m = modal(`<h3>📱 현장에서 바로 서명</h3><p class="small muted" style="margin-top:0">이 기기(태블릿·노트북)에서 서명 화면을 엽니다. 고객이 보고서를 확인하고 바로 서명하면 서명본이 자동으로 발송됩니다. 링크는 하루 동안만 쓸 수 있습니다.</p>
    ${signerPick(SG)}
    <div id="sg-link"></div>
    <div class="actions"><button class="btn" data-close>닫기</button><button class="btn primary" id="sg-go">서명 화면 만들기</button></div>`);
  signerBind(m);
  $("#sg-go", m).onclick = (e) => busy(e.target, async () => {
    const b = signerBody(m); if (!b.contact_id && !b.name) throw new Error("서명하실 분의 이름을 넣으세요.");
    const r = await api(`reports/${R.id}/sign-request`, { method: "POST", body: { method: "onsite", ...b } });
    const link = r.sign_result?.link || "";
    $("#sg-link", m).innerHTML = `<div class="ok-box" style="margin-top:12px">서명 화면을 만들었습니다. 아래 버튼으로 열어 고객에게 기기를 건네세요.</div>
      <div class="row" style="margin-top:8px"><a class="btn primary" href="${esc(link)}" target="_blank" rel="noopener">✍️ 서명 화면 열기</a><button class="btn" id="sg-copy">링크 복사</button></div>`;
    $("#sg-copy", m).onclick = () => { navigator.clipboard?.writeText(link).then(() => toast("링크를 복사했습니다.", "ok"), () => toast(link)); };
    e.target.hidden = true; $("[data-close]", m).onclick = () => { m.remove(); reload(); };
  });
}
function signPaperDialog(R, reload, preFile = null) {
  const SG = R.sign || {}, def = (SG.signers || [])[0];
  const m = modal(`<h3>📄 종이 서명본 올리기</h3><p class="small muted" style="margin-top:0">출력한 보고서에 받은 서명을 스캔(또는 사진)으로 올립니다. 서명란 옆 QR·보고서 번호(<b class="mono">${esc(R.report_no)}</b>)가 이 보고서와 같은지 확인하세요.</p>
    <label class="f" for="sp-file">스캔 파일 (PDF·JPG·PNG, 30MB까지) <span class="req">*</span></label>${preFile ? `<div class="file-row"><span class="grow">📎 <b>${esc(preFile.name)}</b> <span class="small muted">${fmtBytes(preFile.size)}</span></span></div>` : '<input type="file" id="sp-file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/*">'}
    <div class="grid g3"><div><label class="f" for="sp-nm">서명하신 분 <span class="req">*</span></label><input type="text" id="sp-nm" value="${esc(def?.name || "")}"></div><div><label class="f" for="sp-ti">직함</label><input type="text" id="sp-ti" value="${esc(def?.position || "")}"></div><div><label class="f" for="sp-dt">서명일</label><input type="date" id="sp-dt" value="${new Date().toISOString().slice(0, 10)}"></div></div>
    <label class="row nw" style="margin-top:12px"><input type="checkbox" id="sp-send" checked> <span>올린 서명본을 ${SG.deliver_to?.length ? esc(SG.deliver_to.join(", ")) : "유지보수 담당자"}께 바로 보내기</span></label>
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="sp-go">올리고 서명 완료</button></div>`);
  $("#sp-go", m).onclick = (e) => busy(e.target, async () => {
    const f = preFile || $("#sp-file", m).files[0]; if (!f) throw new Error("스캔 파일을 고르세요."); if (!$("#sp-nm", m).value.trim()) throw new Error("서명하신 분의 이름을 넣으세요.");
    if (!preFile && !(await qrMismatchOk(f, R))) return; // 2.3.0: 스캔 QR 이 다른 보고서면 한 번 묻기
    const fd = new FormData(); fd.append("file", f); fd.append("signed_name", $("#sp-nm", m).value.trim()); fd.append("signed_title", $("#sp-ti", m).value.trim()); fd.append("signed_date", $("#sp-dt", m).value); fd.append("send", $("#sp-send", m).checked ? "1" : "0");
    const r = await api(`reports/${R.id}/sign-paper`, { method: "POST", form: fd });
    m.remove(); await reload(r.mail?.status === "failed" ? "서명본을 올렸지만 메일 발송은 실패했습니다: " + r.mail.error : r.mail?.status === "sent" ? "서명본을 올리고 발송했습니다." : "서명본을 올렸습니다."); confetti();
  });
}
function sendMail(R, reload, skipSign = false) {
  const m = modal(`<h3>✉️ 보고서 메일 발송</h3>${skipSign ? `<div class="hint-box" style="margin-bottom:6px">${I.warn}<span>이 보고서는 <b>고객 서명 확인</b>이 필요합니다. 서명 없이 보내면 서명 대기 상태는 그대로 남습니다. 서명을 받으려면 [서명 요청]을 쓰세요.</span></div>` : ""}
    <label class="f">받는 사람 (고객 담당자)</label><div class="row">${R.recipients.map((r) => `<label class="chip ${r.default ? "" : "gray"}"><input type="checkbox" class="rc" value="${esc(r.email)}" ${r.default ? "checked" : ""}> ${esc(r.name)} &lt;${esc(r.email)}&gt;</label>`).join("") || '<span class="muted small">등록된 담당자 이메일이 없습니다.</span>'}</div>
    <label class="f">추가 받는 사람 (쉼표로 구분)</label><input type="text" id="to-x" placeholder="name@example.com">
    <label class="f">참조(CC)</label><input type="text" id="cc" value="${esc(S.me.email || "")}">
    <label class="f">제목</label><input type="text" id="sj" value="[${esc(R.vendor?.name || S.catalog?.company_name || "DATANEX")}] ${esc(R.title)} (${esc(R.inspection_date)})">
    <label class="f">본문</label><textarea id="bd" style="min-height:220px">안녕하세요, ${esc(R.customer_name)} 담당자님.\n\n${esc(R.title)}를 첨부와 같이 송부드립니다.\n검토 부탁드립니다.\n\n감사합니다.\n${esc(S.me.full_name || "")} ${esc(S.me.title || "")} 드림</textarea>
    <label class="f">첨부 형식</label><div class="small muted" style="margin-bottom:4px">기본은 PDF 한 개만 보냅니다. 엑셀이나 PPT 가 필요하면 함께 골라 주세요.</div>${R.files.map((f, i) => `<label class="file-row"><input type="checkbox" class="af" value="${f.id}" ${(R.files.some((x) => x.format === "pdf") ? f.format === "pdf" : i === 0) ? "checked" : ""}><div class="file-ico ${f.format}" style="width:30px;height:30px;font-size:10px">${f.format.toUpperCase()}</div><span class="grow">${esc(f.filename)}</span></label>`).join("")}
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="go">보내기</button></div>`, "wide");
  $("#go", m).onclick = (e) => busy(e.target, async () => {
    const to = [...$$(".rc:checked", m).map((x) => x.value), ...$("#to-x", m).value.split(",").map((s) => s.trim()).filter(Boolean)];
    if (R.files.length && !$$(".af:checked", m).length) throw new Error("첨부할 파일을 하나 이상 고르세요.");
    await api(`reports/${R.id}/send`, { method: "POST", body: { to, cc: $("#cc", m).value.split(",").map((s) => s.trim()).filter(Boolean), subject: $("#sj", m).value, message: $("#bd", m).value, file_ids: $$(".af:checked", m).map((x) => +x.value), skip_sign: skipSign } });
    m.remove(); await reload("메일이 발송되었습니다."); confetti();
  });
}
