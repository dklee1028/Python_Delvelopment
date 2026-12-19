/* MRS 화면 · 새 점검 건 만들기(고객 → 장비 → 로그 → 종류), 작업계획서 편집기
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 보고서 생성 마법사 ─────────────────────────
async function pageNew(v, arg) {
  const W = { step: 1, customer: null, type: "regular", subtype: "os_upgrade", template_id: null, eq: [], logs: [], pending: [], include_perf: true, ct: "", plan: {}, date: new Date().toISOString().slice(0, 10), codes: ["PM"] };
  W.cs = "main"; S.customers = await api("customers?scope=main");
  if (!S.customers.length) { W.cs = "sub"; S.customers = await api("customers?scope=sub"); }
  if (+arg) { try { W.customer = await api("customers/" + +arg); W.step = 2; } catch (_) {} } // 보관함·고객 화면에서 이 고객으로 바로
  // 작업 일지·지원 건에서 넘어온 경우 (v37): 고객·장비·문서 종류를 그대로 가져오고, 지원 건에서 왔으면 만든 문서를 그 건에 붙임
  const pre = S.wzPre; S.wzPre = null;
  if (pre && pre.customer_id) { try { W.customer = await api("customers/" + +pre.customer_id); W.step = 2;
    if (pre.type) W.type = pre.type; if (pre.subtype) W.subtype = pre.subtype;
    if (pre.doc_mode === "done") { W.type = "workplan"; W.done = true; } // 완료 보고서 (v40): 작업 문서 틀에서 끝난 뒤 내는 문서
    const ok = new Set(W.customer.equipment.filter((e) => e.is_active && !e.disposed && !e.maint_off).map((e) => e.id));
    W.eq = (pre.eq || []).filter((x) => ok.has(x)); W.preSkip = (pre.eq || []).length - W.eq.length; W.eqInit = true; W.eqOnly = W.eq.length > 0; W.eqShow = W.eq.slice(); // 넘겨받았으면 최근 로그로 다른 장비를 자동 체크하지 않고, 고른 장비 칸만 먼저 보임 (사용자 지시 2026-12-10 "선택한 장비만 보여야 정상") · 넘어온 장비만 미리 체크 (유지보수 중단·파기 장비는 문서에 넣지 않음)
    if (pre.incident_id) W.incident = { id: +pre.incident_id, title: pre.incident_title || "", kind_label: pre.incident_kind_label || "" }; W.preFrom = pre.from || "";
  } catch (_) {} }
  const C = S.catalog;
  const steps = ["고객 선택", "문서 종류 · 양식", "장비 · 로그", "세부 정보 · 시작"];
  const wzKeep = () => { if (W.step === 4 && $("#dt")) { if (W.type === "workplan") W.date = $("#dt").value; else W.idate = $("#dt").value; if ($("#ti")) W.title = $("#ti").value; if ($("#wz-vd")) { W.vd = $("#wz-vd").value; W.vdName = $("#wz-vdn") ? $("#wz-vdn").value.trim() : ""; } } }; // 단계를 옮겨도 4단계에 적은 값 유지
  const wzBody = () => { wzKeep();
    return { customer_id: W.customer.id, report_type: W.type, doc_mode: W.type === "workplan" && W.done ? "done" : "", work_subtype: W.type === "workplan" ? W.subtype : "", template_id: W.template_id, title: $("#ti") ? $("#ti").value.trim() : "",
          inspection_date: W.type === "workplan" ? W.date : (W.idate || ""), inspection_auto: W.type !== "workplan" && !W.idate, equipment_ids: W.eq, log_ids: W.logs, service_codes: W.codes, plan: W.type === "workplan" ? W.plan : {}, include_perf: W.include_perf, sign_required: !!(W.sign ?? signDefault(W.customer, W.type)), std_form_id: W.type !== "custom" && W.std ? W.std : null, site_id: W.type !== "workplan" ? (W.site || null) : null, incident_id: W.incident ? W.incident.id : null, ...(W.vd === "new" ? (W.vdName ? { vendor_name: W.vdName } : {}) : W.vd != null && W.vd !== "" ? { vendor_id: +W.vd } : {}) }; };
  // 점검 이력 대장: 고른 장비의 소속 사이트가 하나면 그 대장, 아니면 첫 대장 (2개 이상이면 4단계에서 고름)
  const wzSites = async () => { W.sites = await api(`customers/${W.customer.id}/sites`).catch(() => []); const key = W.eq.join(",");
    if (W.siteKey === key && W.sites.find((x) => x.id === W.site)) return;
    const ids = [...new Set(W.eq.map((id) => (W.customer.equipment.find((e) => e.id === id) || {}).site_id).filter((x) => x && W.sites.find((y) => y.id === x)))];
    W.siteKey = key; W.site = ids.length === 1 ? ids[0] : (W.sites[0] || {}).id || null; W.siteWhy = ids.length === 1 ? "eq" : ids.length > 1 ? "mixed" : "none"; };
  const wzSiteOpen = () => { wzKeep(); historyDialog(W.customer, { siteId: W.site, done: async () => { wzKeep(); W.customer = await api("customers/" + W.customer.id); draw(); } }); };
  const wzSiteCard = () => { const st = W.sites.find((x) => x.id === W.site);
    return `<div class="card" style="margin-top:16px" id="wz-site"><h3>점검 이력 대장</h3>
      ${!st ? `<div class="small">이 고객은 아직 사이트(점검 이력 대장)가 없습니다. 그대로 시작하면 <b>'기본'</b> 대장이 만들어지고, 최종 확정 때 이번 점검이 첫 줄로 쌓입니다. 과거 점검이 있으면 먼저 넣어 두세요.</div>`
        : `<div class="row" style="gap:8px;flex-wrap:wrap">${W.sites.length > 1 ? `<select id="wz-site-sel" style="width:auto;min-width:200px">${W.sites.map((x) => `<option value="${x.id}" ${x.id === W.site ? "selected" : ""}>${esc(x.name)} (이력 ${x.rows}줄)</option>`).join("")}</select>` : `<b>${esc(st.name)}</b>`}
            <span class="small muted">${st.rows ? `이력 ${st.rows}줄${st.last ? ` · 마지막 점검 ${esc(st.last)}` : ""}` : "아직 이력이 없습니다"}</span></div>
          <div class="small muted" style="margin-top:6px">${W.siteWhy === "eq" ? "고른 장비의 소속 사이트 대장입니다. " : W.siteWhy === "mixed" ? "<b>고른 장비의 소속 사이트가 서로 다릅니다.</b> 이번 점검을 쌓을 대장을 골라 주세요. " : W.sites.length > 1 ? "<b>고른 장비에 소속 사이트가 정해져 있지 않습니다.</b> 이번 점검을 쌓을 대장을 골라 주세요. " : ""}최종 확정하면 이 대장에 이번 점검이 한 줄 쌓이고, 문서에는 이 대장의 최근 3년 이력이 들어갑니다.</div>`}
      <div class="row" style="margin-top:10px"><button class="btn sm" id="wz-site-open">${st && st.rows ? "대장 보기 · 고치기" : "과거 이력 먼저 넣기"}</button></div></div>`; };
  // 이력이 없는 대장으로 시작할 때 한 번 묻습니다: 과거 이력을 먼저 넣을지, 건너뛸지
  const wzHistAsk = () => new Promise((res) => { const st = (W.sites || []).find((x) => x.id === W.site);
    if (W.type === "workplan" || W.histAsked || (st && st.rows)) return res(true);
    W.histAsked = true;
    const m = modal(`<h3>과거 점검 이력을 먼저 넣을까요?</h3><p class="small">${st ? `'${esc(st.name)}' 대장` : "이 고객의 점검 이력 대장"}에 아직 이력이 없습니다. MRS 를 쓰기 전의 점검이 있으면 지금 한 줄씩 직접 넣어 두세요. 건너뛰어도 되고, 나중에 고객 화면이나 점검 건 화면에서 넣을 수 있습니다.</p>
      <div class="actions"><button class="btn" id="ha-skip">건너뛰고 시작</button><button class="btn primary" id="ha-go">과거 이력 먼저 넣기</button></div>`);
    $("#ha-skip", m).onclick = () => { m.remove(); res(true); };
    $("#ha-go", m).onclick = () => { m.remove(); res(false); wzSiteOpen(); }; });
  const wzLogEq = () => W.eq.filter((id) => (W.curEq || []).includes(id) || W.logs.some((l) => (W.logMap || {})[l] === id)); // 고른 장비 중 로그가 있는 장비
  const draw = async () => {
    v.innerHTML = `<div class="steps">${steps.map((s, i) => i + 1 < W.step ? `<button type="button" class="s done back" data-wzgo="${i + 1}" title="이 단계로 돌아갑니다. 고른 값은 그대로입니다"><i>✓</i>${s}<span class="small muted"> ↩ 돌아가기</span></button>` : `<div class="s ${i + 1 === W.step ? "on" : ""}"><i>${i + 1}</i>${s}</div>`).join("")}</div>${W.step > 1 ? '<div class="small muted" style="margin:-12px 0 12px">끝난 단계(✓)를 누르거나 아래 [← 이전]으로 돌아갈 수 있습니다. 고르고 적은 값은 그대로 남습니다.</div>' : ""}${W.incident && W.step > 1 ? `<div class="hint-box wz-inc" id="wz-inc">${I.link}<span><b>${esc(W.customer.name)}</b> · 지원 건 <a href="#/incident/${W.incident.id}"><b>${esc(W.incident.kind_label ? W.incident.kind_label + " · " : "")}${esc(W.incident.title || "#" + W.incident.id)}</b></a>에 붙는 문서를 만듭니다. 만든 뒤 지원 건 화면의 [문서]에서 바로 열 수 있습니다.${W.preSkip ? ` 유지보수 중단·파기 장비 ${W.preSkip}대는 문서에 넣을 수 없어 뺐습니다.` : ""} <button type="button" class="btn sm" id="wz-incx">연결하지 않기</button></span></div>`
        : !W.incident && W.preFrom === "wlnew" && W.step > 1 && (W.type === "regular" || W.type === "special") ? `<div class="hint-box wz-inc" id="wz-inc">${I.info}<span>작업 일지에서 넘어왔습니다. 고객은 <b>${esc(W.customer.name)}</b>입니다. 점검 건을 만들면 <b>${W.type === "special" ? "특별점검" : "정기점검"} 지원 건</b>이 함께 생겨 작업 일지에서도 보이고, 보고서를 최종 확정하면 자동으로 완료됩니다.${W.preSkip ? ` 유지보수 중단·파기 장비 ${W.preSkip}대는 문서에 넣을 수 없어 뺐습니다.` : ""}</span></div>` : ""}<div id="wz"></div>
      ${W.step === 4 && W.type !== "custom" ? `<div class="hint-box" style="margin-top:14px">${I.info}<span>${wzLogEq().length
        ? `<b>현장용 출력은 분석 뒤에 합니다.</b> 고른 장비 ${W.eq.length}대 중 ${wzLogEq().length}대에 로그가 있습니다. [분석 시작]으로 점검 건을 만든 뒤, 점검 건 화면 맨 위 <b>[생성된 문서]</b> 칸의 [현장용 출력]에서 뽑으세요. ③ 진단 의견을 검토·확정하면 <b>진단 의견까지 담아</b> 출력할 수 있습니다.${W.eq.length > wzLogEq().length ? ` 로그가 없는 장비 ${W.eq.length - wzLogEq().length}대는 점검표에 손으로 적는 빈칸 표로 나옵니다.` : ""}<div style="margin-top:6px"><b>새 로그 없이 현장에 먼저 가신다면</b> [로그 없이 현장 먼저]를 누르세요. 지금 남아 있는 로그(지난 점검 때 넣고 초기화하지 않은 것 등)는 쓰지 않고 점검 건(번호)만 만들어 빈 양식을 뽑습니다. 현장에서 돌아와 <b>새로 넣은 로그</b>로 분석이 이어집니다.</div>`
        : `<b>고른 장비에 로그가 없습니다.</b> 현장에 먼저 가신다면 [빈 양식 현장 출력]으로 점검 건(번호)을 만들고 손으로 적을 양식을 뽑으세요. 분석 전이라 진단·의견 칸은 빈칸으로 나옵니다. 현장에서 돌아와 로그를 넣으면 같은 점검 건에서 분석과 진단이 이어집니다.`}</span></div>` : ""}
      <div class="row" style="margin-top:20px"><button class="btn" id="wz-prev" ${W.step === 1 ? "disabled" : ""}>← 이전</button><span class="right"></span>
      ${W.step === 4 && W.type !== "custom" ? `<button class="btn" id="wz-field" title="로그 없이 현장에 먼저 갈 때: 점검 건(번호)을 만들고, 현장에서 손으로 적을 빈 양식을 출력합니다. 남아 있는 로그는 쓰지 않고, 진단·의견 칸은 빈칸입니다">${wzLogEq().length ? "🖨️ 로그 없이 현장 먼저 (빈 양식)" : "🖨️ 빈 양식 현장 출력"}</button>` : ""}<button class="btn primary${W.step === 4 ? " go" : ""}" id="wz-next">${W.step === 4 ? "✨ 분석 시작 & 보고서 초안 만들기" : "다음 →"}</button></div>`;
    $("#wz-field") && ($("#wz-field").onclick = async (e) => { // 현장에 먼저 갈 때: 점검 건(초안·번호)을 바로 만들고, 그 번호가 찍힌 현장용 문서를 출력합니다
      if (!W.eq.length) return toast("장비를 1대 이상 선택하세요.", "err");
      const btn = e.currentTarget; if (!(await wzHistAsk())) return;
      busy(btn, async () => { const r = await api("reports", { method: "POST", body: { ...wzBody(), log_ids: [], field_first: true } }); S.openSheet = r.id; S.openSheetBlank = true; toast(`점검 건 ${r.report_no} 을 만들었습니다. 빈 양식을 출력하세요.`, "ok"); location.hash = "#/report/" + r.id; });
    });
    if ($("#wz-incx")) $("#wz-incx").onclick = () => { wzKeep(); W.incident = null; draw(); };
    const z = $("#wz");
    if (W.step === 1) {
      z.innerHTML = `<div class="card"><div class="row"><input type="search" id="cq" placeholder="고객명/주소 검색" style="max-width:360px"><div class="tabs" style="margin:0;border:0">${[["main", "정 (내가 정 담당)"], ["sub", "부 (그 외 모든 사이트)"]].map(([k, l]) => `<button data-cs="${k}" class="${W.cs === k ? "on" : ""}">${l}</button>`).join("")}</div>
        ${can("customer.edit") ? '<a class="btn right" href="#/customers">＋ 고객 등록/기존 DB 연결</a>' : ""}</div><div id="cl" style="margin-top:10px"></div></div>`;
      const list = () => {
        const q = $("#cq").value.trim();
        const rank = (c) => !c.health ? 3 : c.health.crit ? 0 : c.health.warn ? 1 : 2; // 위험 → 요주의 → 정상 → 장비 없음
        const rows = S.customers.filter((c) => !q || c.name.includes(q) || (c.address || "").includes(q)).sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name, "ko"));
        $("#cl").innerHTML = rows.length ? `<div style="overflow:auto;max-height:560px"><table class="t mlist wz-cl"><thead><tr><th style="width:28px"></th><th>고객</th><th>주소 · 사이트</th><th>내 담당</th><th>정 담당자</th><th style="text-align:center">장비</th><th style="text-align:center">보고서</th><th>최근 상태</th></tr></thead><tbody>
          ${rows.map((c) => `<tr class="click ${W.customer?.id === c.id ? "sel" : ""}" data-c="${c.id}"><td><input type="radio" name="wzc" ${W.customer?.id === c.id ? "checked" : ""} tabindex="-1"></td>
            <td><b>${esc(c.name)}</b></td><td class="small muted" data-l="주소">${esc(c.address || c.site || "-")}</td><td data-l="내 담당">${c.my_role ? roleChip(c.my_role) : '<span class="muted small">-</span>'}</td>
            <td class="small" data-l="정 담당자">${esc((c.main || {}).name || "-")}</td><td style="text-align:center" data-l="장비">${c.equipment_count}</td><td style="text-align:center" data-l="보고서">${c.report_count}</td><td data-l="최근 상태">${c.health ? healthCell(c.health) : '<span class="muted small">-</span>'}</td></tr>`).join("")}</tbody></table></div>`
          : '<div class="empty">등록된 고객이 없습니다. 고객 메뉴에서 등록하세요.</div>';
        $$("[data-c]", z).forEach((o) => o.onclick = async () => { W.customer = await api("customers/" + o.dataset.c); W.sign = undefined; W.eq = []; W.logs = []; W.eqInit = false; W.eqOnly = false; W.eqShow = []; W.eqAll = false; W.eqHid = false; W.pastOpen = []; W.incident = null; W.preSkip = 0; list(); });
      };
      $("#cq").oninput = list; list();
      $$("[data-cs]", z).forEach((b) => b.onclick = async () => { W.cs = b.dataset.cs; $$("[data-cs]", z).forEach((x) => x.classList.toggle("on", x === b)); S.customers = await api("customers?scope=" + W.cs); list(); });
    } else if (W.step === 2) {
      const types = [["regular", I.cal, "정기점검 보고서", "정기 예방 점검 결과"], ["special", I.search, "특별점검 보고서", "장애·이상 징후 집중 점검"], ["workplan", I.tool, "작업계획서", "OS·컨트롤러·디스크·장애처리 등"], ["done", I.ok, "완료 보고서", "장애 처리·작업을 끝낸 뒤 고객에게 내는 보고서"], ["custom", I.puzzle, "고객 양식 보고서", "고객이 요청한 별도 양식"]];
      const tpls = await api("templates?customer_id=" + W.customer.id);
      let cforms = await api(`customers/${W.customer.id}/forms`).catch(() => ({ current: [] }));
      const forms = await api("forms").catch(() => []);
      const fbox = await api(`customers/${W.customer.id}/form-box`).catch(() => ({ includes: [], presets: [] }));
      z.innerHTML = `<div class="card"><h3>문서 종류</h3><div class="pick">${types.map(([k, e, t, d]) => `<div class="opt ${(k === "done" ? W.type === "workplan" && W.done : W.type === k && !(k === "workplan" && W.done)) ? "on" : ""}" data-t="${k}"><div class="em">${e}</div><b>${t}</b><small>${d}</small></div>`).join("")}</div>
        <div id="sub" style="margin-top:18px"></div></div>`;
      const sub = () => {
        let h = "";
        if (W.type === "workplan") h += `<h3>${W.done ? "끝낸 작업의 유형 <span class=\"small muted\" style=\"font-weight:400\">장애 처리를 고르면 문서 이름이 '장애처리 보고서'가 됩니다</span>" : "작업 유형"}</h3><div class="pick">${Object.entries(C.work_subtypes).map(([k, l]) => `<div class="opt ${W.subtype === k ? "on" : ""}" data-s="${k}"><b>${esc(l)}</b></div>`).join("")}</div>`;
        // 고객 전용 양식: 여기서 바로 고르고, 지정된 양식은 '선택됨'으로 표시 (지정은 이 고객·이 보고서 종류에 저장되어 다음에도 씀)
        const cf = cforms.current.filter((x) => x.report_type === W.type || x.report_type === "").sort((a, b) => (b.selected_at > a.selected_at ? 1 : -1))[0]; // 서버와 같이 가장 최근 지정
        const curId = cf && cf.form_id ? cf.form_id : 0, canSel = can("customer.edit");
        const fl = forms.filter((f) => (!f.customer_id || f.customer_id === W.customer.id) && (!f.report_type || f.report_type === W.type));
        if (W.type !== "custom") { // 양식 ①: 표준 양식 / 고객 표준 양식(여러 개). 현장용 출력과 최종 보고서가 같은 양식을 씁니다
          const hasDef = fbox.includes.some((x) => x.type === W.type), ps = fbox.presets.filter((x) => x.spec.type === W.type);
          if (W.std && !ps.some((x) => x.id === W.std)) W.std = 0;
          h += `<div class="row" style="margin-top:16px;gap:8px"><h3 style="margin:0">양식</h3><span class="chip ${W.std ? "normal" : "gray"}">${W.std ? "✓ 고객 표준 양식" : hasDef ? "고객 표준 양식 · 기본" : "표준 양식"}</span></div>
            <p class="small muted" style="margin:4px 0 8px">고른 양식(포함 항목과 순서)으로 <b>현장용 출력</b>과 <b>최종 보고서</b>가 같이 나옵니다. 점검 건을 만든 뒤에도 [포함 항목 고르기]에서 바꾸거나, 고친 구성에 이름을 붙여 새 고객 표준 양식으로 저장할 수 있습니다.</p>
            <div class="pick sf-pick" role="radiogroup" aria-label="양식"><div class="opt ${!W.std ? "on" : ""}" data-sf="0" tabindex="0" role="radio" aria-checked="${!W.std}"><b>${hasDef ? "고객 표준 양식 · 기본" : "표준 양식"}</b><small>${hasDef ? "이 고객에 저장해 둔 기본 구성" : "MRS 표준 구성 그대로"}</small></div>
            ${ps.map((x) => `<div class="opt ${W.std === x.id ? "on" : ""}" data-sf="${x.id}" tabindex="0" role="radio" aria-checked="${W.std === x.id}"><b>${esc(x.name)}</b><small>${x.shared ? "공용 · " : ""}항목 ${x.spec.inc.length}개${x.spec.extra.length ? ` · 추가 표 ${x.spec.extra.length}개` : ""}</small></div>`).join("")}</div>`;
          h += `<div class="row" style="margin-top:16px;gap:8px"><h3 style="margin:0">고객 전용 양식</h3>${curId ? `<span class="chip normal">✓ 선택됨: ${esc(cf.form_name)}</span>` : '<span class="chip gray">표준 양식만</span>'}
            ${can("template.manage") ? '<a class="small right" href="#/templates">양식 만들기·관리 →</a>' : ""}</div>
            <p class="small muted" style="margin:4px 0 8px">고른 양식은 이 고객의 ${esc(C.report_types[W.type] || "")}에 저장되어 다음 보고서에도 그대로 씁니다. 표준 보고서(PPT·엑셀·PDF)는 늘 함께 만들어집니다.${canSel ? "" : " 양식을 바꾸려면 고객 수정 권한이 필요합니다."}</p>
            ${fl.length ? `<div class="fgrid sm wz-forms" role="radiogroup" aria-label="고객 전용 양식">
              <div class="fcard ${canSel ? "pick" : ""} ${!curId ? "on" : ""}" data-wf="0" tabindex="0" role="radio" aria-checked="${!curId}"><div class="fth std" style="width:110px;height:155px"><span>MRS 표준<br><small>(고객 전용 양식 없음)</small></span></div><div class="fmeta"><b class="small">표준 양식만</b>${!curId ? '<div class="small sel-tag">✓ 선택됨</div>' : ""}</div></div>
              ${fl.map((f) => `<div class="fcard ${canSel ? "pick" : ""} ${curId === f.id ? "on" : ""}" data-wf="${f.id}" tabindex="0" role="radio" aria-checked="${curId === f.id}">${formPic(f, 110)}<div class="fmeta"><b class="small">${esc(f.name)}</b><div class="small muted">${f.customer_name ? "전용" : "공용"}</div>${curId === f.id ? '<div class="small sel-tag">✓ 선택됨</div>' : ""}<button class="btn sm ghost" data-wzoom="${f.id}" style="margin-top:4px">🔍 크게</button></div></div>`).join("")}</div>`
              : `<div class="small muted">아직 만든 고객 전용 양식이 없습니다.${can("template.manage") ? ' <a href="#/templates">[고객 전용 양식]에서 만들기</a>' : ""} 지금은 표준 보고서만 만들어집니다.</div>`}`;
        }
        if (W.type === "custom" || tpls.length) h += `<h3 style="margin-top:16px">치환자 양식 (PPT·엑셀 파일) ${W.type === "custom" ? '<span class="chip critical">필수</span>' : '<span class="chip gray">선택</span>'}</h3>
          ${tpls.length ? `<div class="pick">${tpls.map((t) => `<div class="opt ${W.template_id === t.id ? "on" : ""}" data-tp="${t.id}"><div class="em">${t.file_format === "pptx" ? I.slide : I.sheet}</div><b>${esc(t.name)}</b><small>${esc(t.original_name)}</small>${W.template_id === t.id ? '<small class="sel-tag">✓ 선택됨</small>' : ""}</div>`).join("")}</div>`
            : `<div class="muted small">등록된 치환자 양식이 없습니다.${can("template.manage") ? ' <a href="#/templates">[고객 전용 양식] › 치환자 양식</a>에서 올리세요.' : ""}</div>`}`;
        h += '<p class="small muted" style="margin-top:10px">※ 어떤 종류든 PPT · 엑셀 · PDF 세 가지 파일이 항상 함께 만들어집니다.</p>';
        $("#sub").innerHTML = h;
        $$("[data-wzoom]", z).forEach((b) => b.onclick = (e) => { e.stopPropagation(); formThumbBig(forms.find((f) => f.id === +b.dataset.wzoom)); });
        if (canSel) $$("[data-wf]", z).forEach((o) => { const go = async () => {
          const fid = +o.dataset.wf; if (fid === curId) return;
          const f = forms.find((x) => x.id === fid);
          if (!(await confirmBox(`${W.customer.name}의 ${C.report_types[W.type]} 양식을 '${fid ? f.name : "표준 양식만"}'(으)로 지정할까요?\n\n지금 만드는 보고서와 이 뒤에 만드는 보고서에 적용됩니다. 이미 만든 보고서는 그대로입니다.`, "지정"))) return;
          try { await api(`customers/${W.customer.id}/forms`, { method: "POST", body: { report_type: W.type, form_id: fid || null, note: "보고서 생성 화면에서 지정" } }); cforms = await api(`customers/${W.customer.id}/forms`); toast(fid ? `'${f.name}' 양식을 지정했습니다.` : "표준 양식만 쓰도록 했습니다.", "ok"); sub(); }
          catch (e) { toast(e.message, "err"); } };
          o.onclick = (e) => { if (!e.target.closest("[data-wzoom]")) go(); }; o.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); go(); } }; });
        $$("[data-sf]", z).forEach((o) => { o.onclick = () => { W.std = +o.dataset.sf; sub(); }; o.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); o.onclick(); } }; });
        $$("[data-s]", z).forEach((o) => o.onclick = () => { W.subtype = o.dataset.s; W.subtypeTouched = true; W.plan = {}; sub(); });
        $$("[data-tp]", z).forEach((o) => o.onclick = () => { W.template_id = W.template_id === +o.dataset.tp ? null : +o.dataset.tp; sub(); });
      };
      $$("[data-t]", z).forEach((o) => o.onclick = () => { const k = o.dataset.t, dn = k === "done"; if (!!W.done !== dn) W.plan = {}; W.done = dn; W.type = dn ? "workplan" : k; if (dn && !W.subtypeTouched && !W.incident) W.subtype = "incident"; $$("[data-t]", z).forEach((x) => x.classList.toggle("on", x === o)); sub(); });
      sub();
    } else if (W.step === 3) {
      const eqs = W.customer.equipment.filter((e) => e.is_active && !e.disposed);
      // 이번 점검 로그 + 장비별 지난 점검 로그(장비마다 최근 100건)를 두 번에 불러옴 (장비 수만큼 따로 부르면 장비가 많을 때 느림)
      const [logs, pastAll] = await Promise.all([api(`customers/${W.customer.id}/logs?period=all&state=cur`), eqs.length ? api(`customers/${W.customer.id}/logs?period=all&state=past&per_eq=100`) : []]);
      const eqIds = new Set(eqs.map((e) => e.id)), etcs = logs.filter((l) => l.etc), past = pastAll.filter((l) => !l.etc && eqIds.has(l.equipment_id)); W.pastOpen = W.pastOpen || [];
      logs.splice(0, logs.length, ...logs.filter((l) => !l.etc)); // 기타 파일(사진·문서)은 분석에 쓰지 않으므로 고르는 목록에서 뺌
      W.curEq = [...new Set(logs.map((l) => l.equipment_id).filter(Boolean))]; W.logMap = {}; [...logs, ...past].forEach((l) => { W.logMap[l.id] = l.equipment_id; }); // 4단계에서 '로그가 있는 장비'를 가림
      const ageDays = (l) => Math.floor((Date.now() - new Date(l.collected_at.replace(" ", "T"))) / 864e5), OLD = 31; // 수집한 지 31일 이상 된 이번 점검 로그는 '오래된 로그'
      const exIds = new Set(eqs.filter((e) => e.maint_off).map((e) => e.id)); W.eq = W.eq.filter((id) => !exIds.has(id)); // 유지보수 중단 장비는 보고서에 넣지 않음
      if (!W.eqInit) { W.eqInit = true; W.eq = [...new Set([...W.eq, ...logs.filter((l) => ageDays(l) < OLD).map((l) => l.equipment_id).filter((id) => eqs.some((e) => e.id === id))])];  const one = eqs.filter((e) => !exIds.has(e.id)); if (!W.eq.length && one.length === 1) W.eq = [one[0].id]; } // 점검할 수 있는 장비가 1대뿐이면 로그가 없어도 미리 체크 (로그 없이 현장 먼저 갈 때 4단계로 바로) // 최근 이번 점검 로그가 있는 장비는 미리 체크
      // 작업 일지·지원 건에서 장비를 골라 넘어왔으면 그 장비 칸만 보이고, 나머지는 [다른 장비도 보기]로 펼침
      const shown = W.eqOnly && !W.eqAll ? eqs.filter((e) => (W.eqShow || []).includes(e.id) || W.eq.includes(e.id)) : eqs, hidN = eqs.length - shown.length;
      let box = []; try { box = (await OFF.list()).filter((it) => it.cid === W.customer.id); } catch (_) {}
      W.ct = W.ct || ""; // 수집 일시는 파일 내용에서 읽음. 파일에 날짜가 없을 때만 이 값을 씀
      const unassigned = logs.filter((l) => !l.equipment_id);
      const logRow = (l) => `<label class="file-row${justUp(l.id) ? " just-up" : ""}"><input type="checkbox" data-l="${l.id}" data-le="${l.equipment_id}" ${W.logs.includes(l.id) ? "checked" : ""}><div class="grow"><b class="small">${esc(l.original_name)}</b>${justUpTag(l.id)}${l.past ? ` <span class="chip gray">지난 점검${(l.used_in || []).length ? " · " + esc(l.used_in.map((r) => r.no).join(", ")) + "에 씀" : ""}</span>` : ageDays(l) >= OLD ? ` <span class="chip warning" title="초기화하지 않은 채 남은 로그입니다. 이번 점검에 맞는지 확인하세요">오래된 로그 · ${ageDays(l)}일 전</span>` : ""}
        <div class="small muted">수집 ${colAt(l)} ${colEditBtn(l)} · ${fmtBytes(l.size_bytes)} · Aggr ${l.summary.aggregates} · Vol ${l.summary.volumes}</div></div>${chip(l.summary.status)}
        ${!l.past && arch ? `<button class="btn sm ghost" data-lx="${l.id}" title="이번 보고서에 쓰지 않게 지난 점검 로그로 옮깁니다. 파일은 보관함에 남고 아래 🗂 지난 점검 로그에서 다시 고를 수 있습니다">빼기</button>` : ""}${can("log.delete") ? `<button class="btn sm ghost danger" data-ldel="${l.id}" title="보관함에서 이 로그 파일을 지웁니다" aria-label="${esc(l.original_name)} 파일 삭제">🗑</button>` : ""}</label>`;
      const curOf = (eid) => logs.filter((l) => l.equipment_id === eid), arch = W.customer.can_archive_logs;
      const curAll = logs.filter((l) => l.equipment_id && eqs.some((e) => e.id === l.equipment_id));
      z.innerHTML = `<div class="card"><div class="row" style="flex-wrap:wrap;gap:10px"><span id="vt"></span><span class="right"></span>
          <label class="small muted" for="ct" title="수집 일시는 파일 안의 PuTTY 헤더·date 출력·AutoSupport 시각에서 읽습니다. 파일에 날짜가 없을 때만 이 값을 씁니다">파일에 날짜가 없을 때 수집 일시</label><input type="datetime-local" id="ct" style="max-width:220px" value="${esc(W.ct)}">
          <button class="btn sm" data-cmd="${W.type === "special" ? "special" : "regular"}" data-mode="${eqMode(eqs.find((e) => W.eq.includes(e.id)) || eqs[0])}">📋 점검 명령어</button>${can("equipment.edit") ? '<button class="btn sm" id="add-eq">＋ 장비 추가</button>' : ""}</div>
        <p class="small muted" style="margin:10px 0 0">① 점검할 장비에 체크 → ② <b>그 장비 칸에</b> 로그 파일(.txt .log .zip .gz)·AutoSupport·perf_archive.7z 를 끌어다 놓거나, 아래 <b>오프라인 수집함</b>에서 가져오세요. 로그를 고르지 않은 장비는 이번 점검 로그 중 가장 최근 것을 자동으로 씁니다.
          지난 점검 로그로 만들려면 장비 칸 아래 <b>🗂 지난 점검 로그</b>에서 고르세요. 보고서를 만든 뒤 보고서 화면의 <b>[🔄 로그 초기화]</b>를 누르면 다음 점검은 빈 칸에서 시작합니다.
          초기화하지 않아 지난달 로그가 남아 있으면 로그 옆 <b>[빼기]</b>나 장비 칸의 <b>[모두 빼기]</b>로 뺀 뒤 새 로그를 넣으세요. 뺀 로그는 지우지 않고 지난 점검 로그로 보관함에 남습니다.${arch ? "" : " (빼기는 이 고객의 정 담당자·그 팀장·관리자만 할 수 있습니다)"}</p>
        ${arch && curAll.length ? `<div class="row small" style="margin-top:8px;gap:8px"><button class="btn sm" id="lx-all">↩ 모든 장비의 이번 점검 로그 빼기 (${curAll.length}건)</button><span class="muted">초기화하지 않은 지난달 로그를 한꺼번에 지난 점검 로그로 옮깁니다. 파일은 보관함에 남습니다.</span></div>` : ""}
        <label class="row small" style="margin-top:8px;gap:6px"><input type="checkbox" id="ipf" ${W.include_perf ? "checked" : ""}> <b>특별점검</b> 보고서에 성능 아카이브 세부 분석을 넣기 (최근 120일 이내 1건 · 정기점검 보고서에는 넣지 않음) · CPU·디스크·네트워크 사용률 표는 정기·특별 모두 로그에서 자동</label></div>
      ${can("log.upload") ? `<div class="card wz-box" style="margin-top:14px"><div class="row" style="gap:8px">${I.folder}<b>오프라인 수집함</b>
          ${box.length ? `<span class="small">이 PC 수집함에 이 고객 자료 <b>${box.length}건</b> · ${esc([...new Set(box.map((it) => it.ename))].join(", "))}</span><button class="btn sm primary right" id="wz-box-in">⬆ ${box.length}건 장비 칸에 넣기</button>`
            : '<span class="small muted">이 PC 수집함에 이 고객 자료가 없습니다. 내부망에서 수집한 .mrsbox 파일이 있으면 여세요.</span><span class="right"></span>'}
          <button class="btn sm" id="wz-box-f">📂 .mrsbox 파일 열기</button><input type="file" id="wz-box-ff" accept=".mrsbox" multiple hidden><a class="btn sm ghost" href="#/collect/${W.customer.id}">오프라인 수집 화면</a></div><div id="wz-box-st"></div></div>` : ""}
      <div class="grid g2" style="margin-top:14px">${shown.map((e) => `<div class="card${exIds.has(e.id) ? " eq-excl" : ""}" data-box="${e.id}" style="${W.eq.includes(e.id) ? "outline:2px solid var(--blue)" : ""}">
          ${exIds.has(e.id) ? `<div class="eq-excl-note">⛔ ${EQ_EXCL_MSG}${e.maint_off_reason ? `<div class="muted" style="font-weight:500">사유: ${esc(e.maint_off_reason)} · ${esc(e.maint_off_at || "")}</div>` : ""}</div>` : ""}
          <div class="row" style="gap:8px"><label class="row grow" style="gap:8px;cursor:${exIds.has(e.id) ? "not-allowed" : "pointer"}"><input type="checkbox" data-e="${e.id}" ${W.eq.includes(e.id) ? "checked" : ""} ${exIds.has(e.id) ? "disabled" : ""}><b>🗄️ ${esc(e.name)} · ${esc(e.model || "모델 미상")}</b> ${eqClassChip(e)}${maintOffChip(e)}</label><button type="button" class="btn sm ghost" data-wrm="${e.id}" aria-label="${esc(e.name)} 장비를 이번 점검에서 빼기" title="이 화면에서만 뺍니다. 장비 등록과 보관한 로그는 그대로 남습니다.">✕ 이번 점검에서 빼기</button></div>
          <div class="small muted">S/N ${esc(e.serial || "-")} · OS ${esc(e.os_version || "-")}${e.exclude_vols ? ` · 보고서 제외: ${esc(e.exclude_vols)}` : ""}</div>
          <div class="small" style="margin-top:6px">${perfLine(e.last_perf)}${W.type !== "special" && e.last_perf ? ' <span class="muted">(성능 아카이브는 특별점검 보고서에만 들어갑니다)</span>' : ""}</div>
          ${can("log.upload") ? `<div class="drop calm" data-drop="${e.id}" title="로그(.txt .log .zip .gz) · AutoSupport · perf_archive.7z · 기타 파일. 같은 파일이 이미 있으면 어떻게 할지 묻습니다"><span class="drop-ic" aria-hidden="true">⤓</span> 로그 파일을 끌어 놓거나 <u>눌러서 고르기</u><input type="file" multiple hidden></div><div data-up="${e.id}">${upDoneHtml(e.id)}</div>` : ""}
          ${etcs.some((l) => l.equipment_id === e.id) ? `<div class="small muted" style="margin-top:6px">📎 기타 파일 ${etcs.filter((l) => l.equipment_id === e.id).length}건 (보관만, 분석에는 안 씀)</div>` : ""}
          ${curOf(e.id).length ? `<div class="row small" style="margin-top:8px;gap:6px"><b>이번 점검 로그 ${curOf(e.id).length}건</b> <button class="btn sm ghost" data-lun="${e.id}" title="이 장비에서 체크한 로그를 모두 체크 해제합니다 (보관함·이번 점검 상태는 그대로)">선택 해제</button>${arch ? `<button class="btn sm right" data-lxa="${e.id}" title="이 장비의 이번 점검 로그를 모두 지난 점검 로그로 옮깁니다 (파일은 보관함에 남음)">모두 빼기</button>` : ""}</div>` : ""}
          <div style="max-height:190px;overflow:auto;margin-top:4px">${curOf(e.id).map(logRow).join("") || `<div class="small muted">이번 점검 로그가 없습니다. 위 칸에 넣거나 아래 지난 점검 로그에서 고르세요.</div>`}</div>
          ${(() => { const pl = past.filter((l) => l.equipment_id === e.id); if (!pl.length) return ""; const open = W.pastOpen.includes(e.id) || pl.some((l) => W.logs.includes(l.id));
            return `<details class="past-pick" data-pd="${e.id}" ${open ? "open" : ""}><summary class="small">🗂 보관함의 지난 점검 로그에서 고르기 <span class="muted">(${pl.length}건${pl.some((l) => W.logs.includes(l.id)) ? ` · ${pl.filter((l) => W.logs.includes(l.id)).length}건 고름` : ""})</span></summary><div style="max-height:170px;overflow:auto">${pl.map(logRow).join("")}</div></details>`; })()}</div>`).join("") || '<div class="card empty">장비가 없습니다. 장비를 추가하세요.</div>'}</div>
      ${W.eqOnly && eqs.length > (W.eqAll ? 0 : shown.length) ? `<div class="row small wz-eqmore" style="margin-top:10px;gap:8px"><button type="button" class="btn sm" id="wz-eqall" aria-expanded="${W.eqAll ? "true" : "false"}">${W.eqAll ? "고른 장비만 보기" : `＋ 고르지 않은 장비 ${hidN}대도 보기`}</button><span class="muted">${W.eqAll ? "이 고객의 장비를 모두 보이고 있습니다." : W.eqHid ? "이번 점검에서 뺀 장비는 보이지 않을 뿐, 장비 등록은 그대로 남아 있습니다." : `${W.preFrom === "incident" ? "지원 건" : "작업 일지"}에서 고른 장비만 보이고 있습니다. 다른 장비는 체크되어 있지 않습니다.`}</span></div>` : ""}
      ${unassigned.length ? `<div class="card" style="margin-top:14px"><h3>장비가 지정되지 않은 로그 ${unassigned.length}건</h3><p class="small muted">예전에 장비 없이 올린 로그는 보고서에 쓰지 않습니다. [장비 · 로그 보관함]에서 장비를 지정하면 여기 장비 칸에 나타납니다.</p>
        ${unassigned.slice(0, 10).map((l) => `<div class="file-row"><b class="grow small">${esc(l.original_name)}</b><span class="small muted">${dt(l.collected_at)}</span></div>`).join("")}</div>` : ""}`;
      const vt = () => { $("#vt").innerHTML = W.eq.length ? `<span class="variant">📐 ${W.eq.length}대 선택</span>` : ''; };
      vt();
      if ($("#wz-eqall", z)) $("#wz-eqall", z).onclick = () => { W.eqAll = !W.eqAll; if (!W.eqAll) W.eqShow = [...new Set([...(W.eqShow || []), ...W.eq])]; draw(); };
      const pick = (id, on) => { if (on && exIds.has(id)) { toast(EQ_EXCL_MSG, "err"); return; } W.eq = on ? [...new Set([...W.eq, id])] : W.eq.filter((x) => x !== id); const cb = $(`[data-e="${id}"]`, z); if (cb) cb.checked = on; const bx = $(`[data-box="${id}"]`, z); if (bx) bx.style.outline = on ? "2px solid var(--blue)" : ""; vt(); };
      $$("[data-e]", z).forEach((c) => c.onchange = () => pick(+c.dataset.e, c.checked));
      $$("[data-pd]", z).forEach((d) => d.ontoggle = () => { const id = +d.dataset.pd; W.pastOpen = d.open ? [...new Set([...W.pastOpen, id])] : W.pastOpen.filter((x) => x !== id); });
      $$("[data-l]", z).forEach((c) => c.onchange = () => { const id = +c.dataset.l; W.logs = c.checked ? [...new Set([...W.logs, id])] : W.logs.filter((x) => x !== id); if (c.checked && +c.dataset.le) pick(+c.dataset.le, true); });
      // 초기화하지 않고 남은 지난달 로그를 이번 보고서에서 뺌: 지난 점검 로그로 옮김 (파일은 보관함에 남고, 🗂 지난 점검 로그에서 다시 고를 수 있음)
      const moveOut = async (ids, btn, msg) => { if (!ids.length) return; if (msg && !(await confirmBox(msg, "빼기"))) return;
        await busy(btn, async () => { try { const r = await api(`customers/${W.customer.id}/logs/archive`, { method: "POST", body: { ids } });
          W.logs = W.logs.filter((x) => !ids.includes(x)); toast(`로그 ${r.changed}건을 이번 점검에서 뺐습니다. 보관함에 지난 점검 로그로 남아 있습니다.`, "ok"); draw(); } catch (e) { toast(e.message, "err"); } }); };
      const stop = (e) => { e.preventDefault(); e.stopPropagation(); };
      $$("[data-lx]", z).forEach((b) => b.onclick = (e) => { stop(e); moveOut([+b.dataset.lx], b); });
      $$("[data-lxa]", z).forEach((b) => b.onclick = () => { const eid = +b.dataset.lxa, ls = curOf(eid); moveOut(ls.map((l) => l.id), b, `${eqs.find((x) => x.id === eid)?.name || ""}의 이번 점검 로그 ${ls.length}건을 모두 뺄까요?\n\n지우지 않고 지난 점검 로그로 옮깁니다. 필요하면 🗂 지난 점검 로그에서 다시 고를 수 있습니다.`); });
      $("#lx-all") && ($("#lx-all").onclick = (e) => moveOut(curAll.map((l) => l.id), e.currentTarget, `모든 장비의 이번 점검 로그 ${curAll.length}건을 뺄까요?\n\n지우지 않고 지난 점검 로그로 옮깁니다. 필요하면 장비 칸의 🗂 지난 점검 로그에서 다시 고를 수 있습니다.`));
      $$("[data-lun]", z).forEach((b) => b.onclick = () => { const ids = curOf(+b.dataset.lun).map((l) => l.id); W.logs = W.logs.filter((x) => !ids.includes(x)); draw(); });
      $$("[data-ldel]", z).forEach((b) => b.onclick = async (e) => { stop(e); const id = +b.dataset.ldel, l = logs.concat(past).find((x) => x.id === id);
        if (!(await confirmBox(`'${l?.original_name || ""}' 파일을 보관함에서 지울까요?\n\n지우면 되돌릴 수 없습니다. 보관만 하고 이번 보고서에서 빼려면 [빼기]를 쓰세요.`, "파일 삭제"))) return;
        await busy(b, async () => { try { await api("logs/" + id, { method: "DELETE" }); W.logs = W.logs.filter((x) => x !== id); toast("로그 파일을 지웠습니다.", "ok"); draw(); } catch (err) { toast(err.message, "err"); } }); });
      $("#ct").onchange = () => { W.ct = $("#ct").value; };
      bindColEdit(z, logs.concat(past), () => draw());
      $("#ipf").onchange = () => { W.include_perf = $("#ipf").checked; };
      bindCmd(z);
      $("#add-eq") && ($("#add-eq").onclick = () => equipmentForm(W.customer.id, null, async () => { W.customer = await api("customers/" + W.customer.id); draw(); }));
      // 이번 점검에서 빼기: 화면의 선택에서만 뺍니다. 장비 등록은 건드리지 않습니다(사용자 지시 2026-12-10 "화면에서의 선택만을 제거… 장비등록을 제거하면 안된다"). 파기·삭제는 장비 등록 현황에서만 합니다
      $$("[data-wrm]", z).forEach((b) => b.onclick = () => { const id = +b.dataset.wrm, e = eqs.find((x) => x.id === id);
        const gone = new Set(logs.concat(past).filter((l) => l.equipment_id === id).map((l) => l.id));
        W.eqShow = (W.eqOnly && !W.eqAll ? shown : eqs).map((x) => x.id).filter((x) => x !== id); W.eqOnly = true; W.eqAll = false; W.eqHid = true;
        W.eq = W.eq.filter((x) => x !== id); W.logs = W.logs.filter((x) => !gone.has(x)); draw();
        toast(`${e ? e.name : "장비"}을(를) 이번 점검에서 뺐습니다. 장비 등록은 그대로 남아 있습니다.`, "ok"); });
      $$("[data-drop]", z).forEach((d) => { const eid = +d.dataset.drop; setupDrop(d, $("input", d), async (files) => {
        W.ct = $("#ct").value;
        try {
          const r = await dropToEquipment(W.customer.id, eid, files, W.ct, $(`[data-up="${eid}"]`, z));
          r.logs.filter((l) => !l.etc).forEach((l) => W.logs.push(l.id)); if (!W.eq.includes(eid)) W.eq.push(eid);
          W.customer = await api("customers/" + W.customer.id); draw();
        } catch (e) { toast(e.message, "err"); $(`[data-up="${eid}"]`, z).innerHTML = ""; }
      }); });
      // 오프라인 수집함 → 장비 칸 (올린 자료는 수집함에서 지움)
      $("#wz-box-in") && ($("#wz-box-in").onclick = (e) => busy(e.target, async () => {
        const st = $("#wz-box-st"); let ok = 0, bad = 0;
        for (const it of box.slice().reverse()) {
          if (!eqs.some((x) => x.id === it.eid)) { bad++; continue; }
          try { const r = await boxUpload(it, st); r.logs.filter((l) => !l.etc).forEach((l) => W.logs.push(l.id)); if (!W.eq.includes(it.eid)) W.eq.push(it.eid); ok++; } catch (_) { bad++; }
        }
        toast(`수집함 자료 ${ok}건을 장비 칸에 넣었습니다.${bad ? ` 넣지 못한 ${bad}건은 수집함에 남아 있습니다.` : ""}`, bad ? "err" : "ok");
        W.customer = await api("customers/" + W.customer.id); draw();
      }));
      $("#wz-box-f") && ($("#wz-box-f").onclick = () => $("#wz-box-ff").click());
      $("#wz-box-ff") && ($("#wz-box-ff").onchange = async (e) => {
        for (const f of [...e.target.files]) { try { const r = await OFF.importBox(f); toast(`${f.name}: ${r.added}건을 수집함에 담았습니다${r.skip ? ` · 이미 있는 ${r.skip}건 건너뜀` : ""}`, "ok"); } catch (err) { toast(`${f.name}: ${err.message}`, "err"); } }
        draw();
      });
    } else if (W.step === 4) {
      if (W.type !== "workplan") await wzSites();
      if (W.type === "workplan" && W.done && !W.plan.steps) W.plan = { doc: "done", steps: [], parts: [], schedule: "", purpose: "", cause: "", result: "", followup: "", workers: [{ company: "", name: S.me.full_name, role: "작업 책임", phone: S.me.phone, email: S.me.email }] };
      if (W.type === "workplan" && !W.plan.steps) W.plan = { steps: JSON.parse(JSON.stringify(C.default_steps[W.subtype] || C.default_steps.etc)), rollback: C.default_rollback[W.subtype] || "", schedule: "", purpose: "", target: "", workers: [{ company: "", name: S.me.full_name, role: "작업 책임", phone: S.me.phone, email: S.me.email }] };
      z.innerHTML = `<div class="card"><h3>기본 정보</h3><div class="grid g3">
        <div><label class="f">${W.type === "workplan" ? "작성일" : "점검일 <span class=\"small muted\">(비우면 로그 수집일자)</span>"}</label><input type="date" id="dt" value="${W.type === "workplan" ? W.date : (W.idate || "")}">${W.type === "workplan" ? "" : '<div class="small muted" style="margin-top:4px">로그 파일 안의 수집 일자(PuTTY 헤더·date 출력·AutoSupport 시각)를 점검일로 씁니다. 보고서 생성일은 따로 기록됩니다.</div>'}</div>
        <div style="grid-column:span 2"><label class="f">보고서 제목 (비우면 자동)</label><input type="text" id="ti" value="${esc(W.title || "")}" placeholder="${esc(W.customer.name)} ${W.type === "workplan" ? (W.done ? esc(doneTitle(W.subtype, C)) : esc(C.work_subtypes[W.subtype]) + " 작업계획서") : esc(C.report_types[W.type])}"></div></div>
        ${W.type !== "workplan" ? `<label class="f">Service Code</label><div class="row">${C.service_codes.map((s) => `<label class="chip ${W.codes.includes(s) ? "" : "gray"}" style="cursor:pointer"><input type="checkbox" data-sc="${s}" ${W.codes.includes(s) ? "checked" : ""} hidden>${s}${C.service_profile?.[s] ? ` <span class="small" style="opacity:.75">${esc(C.service_profile[s].label)}</span>` : ""}</label>`).join("")}</div>
          <div class="small muted" style="margin-top:6px">${svcHint(W.codes)}</div>` : ""}
        <div class="wz-vd" id="wz-vdbox"><label class="f" for="wz-vd">점검 회사 <span class="small muted">(보고서에 적히는 회사 이름)</span></label>
          <div class="row" style="gap:8px;flex-wrap:wrap"><select id="wz-vd" style="max-width:320px"><option value="">불러오는 중…</option></select>
            <input type="text" id="wz-vdn" maxlength="100" placeholder="회사 이름을 적어 주세요" value="${esc(W.vdName || "")}" style="max-width:280px" ${W.vd === "new" ? "" : "hidden"} aria-label="점검 회사 이름 직접 적기"></div>
          <div class="small muted" style="margin-top:4px">다른 회사 이름으로 보고서를 낼 때 고르거나 [＋ 직접 적기]로 적습니다. 표지·머리띠·꼬리말·서명란 소속·메일 인사말에 이 회사가 적힙니다. 직접 적은 회사는 제출 회사 목록에 올라가 다음부터 고를 수 있습니다.</div></div>
        <label class="sg-toggle row"><input type="checkbox" id="wz-sign" ${W.sign ?? signDefault(W.customer, W.type) ? "checked" : ""}> <span><b>고객 서명 받기</b> <span class="small muted">— 최종 확정 뒤 운영담당자에게 서명을 받고, 서명본을 유지보수 담당자에게 보냅니다. ${W.customer.report_mode === "sign" ? "이 고객은 '서명 확인 필요'로 설정되어 있습니다." : "이 고객은 '일반(바로 메일)'입니다."}</span></span></label>
        </div>${W.type === "workplan" ? `<div class="card" style="margin-top:16px" id="planbox"></div>` : wzSiteCard()}`;
      $("#wz-site-sel") && ($("#wz-site-sel").onchange = (e) => { wzKeep(); W.site = +e.target.value; W.siteWhy = "pick"; draw(); });
      $("#wz-site-open") && ($("#wz-site-open").onclick = wzSiteOpen);
      $$("[data-sc]", z).forEach((c) => c.parentElement.onclick = (e) => { e.preventDefault(); c.checked = !c.checked; W.codes = c.checked ? [...W.codes, c.dataset.sc] : W.codes.filter((x) => x !== c.dataset.sc); c.parentElement.classList.toggle("gray", !c.checked); const h = c.closest(".row").nextElementSibling; if (h) h.innerHTML = svcHint(W.codes); });
      if (W.type === "workplan") planEditor($("#planbox"), W.plan, { incident: W.incident, subtype: W.subtype });
      $("#wz-sign").onchange = (e) => { W.sign = e.target.checked; };
      { const sel = $("#wz-vd"), inp = $("#wz-vdn"); // 점검 회사: 고객 기본 / 자사 / 등록한 회사 / 직접 적기
        api("vendors").then((V) => { if (!sel.isConnected) return;
          const base = V.vendors.find((x) => x.id === W.customer.vendor_id);
          sel.innerHTML = `<option value="">고객 기본을 따름 (${esc(base ? base.name : V.own)})</option><option value="0">자사 (${esc(V.own)})</option>` + V.vendors.filter((x) => x.active).map((x) => `<option value="${x.id}">${esc(x.name)}</option>`).join("") + '<option value="new">＋ 직접 적기…</option>';
          sel.value = W.vd ?? ""; if (sel.value !== String(W.vd ?? "")) { sel.value = ""; W.vd = ""; }
        }).catch(() => { sel.innerHTML = '<option value="">고객 기본을 따름</option><option value="new">＋ 직접 적기…</option>'; sel.value = W.vd === "new" ? "new" : ""; });
        sel.onchange = () => { W.vd = sel.value; inp.hidden = sel.value !== "new"; if (!inp.hidden) inp.focus(); };
        inp.oninput = () => { W.vdName = inp.value.trim(); }; }
    }
    $("#wz-prev").onclick = () => { wzKeep(); W.step--; draw(); };
    $$(".steps .s[data-wzgo]", v).forEach((b) => b.onclick = () => { wzKeep(); W.step = +b.dataset.wzgo; draw(); }); // 끝난 단계를 누르면 그 단계로 (고른 값은 그대로)
    $("#wz-next").onclick = async (e) => {
      if (W.step === 1 && !W.customer) return toast("고객을 선택하세요.", "err");
      if (W.step === 2 && W.type === "custom" && !W.template_id) return toast("고객 전용 양식을 선택하세요.", "err");
      if (W.step === 3 && !W.eq.length) return toast("장비를 1대 이상 선택하세요.", "err");
      if (W.step === 4) {
        if (W.type === "workplan") W.date = $("#dt").value; else W.idate = $("#dt").value;
        const btn = e.currentTarget; if (!(await wzHistAsk())) return;
        const body = wzBody();
        return busy(btn, async () => { const r = await api("reports", { method: "POST", body }); toast("로그 분석 완료! 이제 AI 진단 조언을 받아 보세요.", "ok"); location.hash = "#/report/" + r.id; });
      }
      W.step++; draw();
    };
  };
  draw();
}

// 로그 수집 일시: 파일 내용(PuTTY 헤더·date 출력·AutoSupport) 또는 엔지니어 입력. 확인 안 된 것은 날짜를 보여 주지 않음 (추정 금지)
const COL_SRC = { putty: "PuTTY 헤더", date: "date 출력", asup: "AutoSupport", input: "직접 입력" };
const colAt = (l) => l.collected_known ? `${esc(l.collected_at.replace("T", " ").slice(0, 16))} <span class="muted" title="수집 일시 근거">· ${esc(COL_SRC[l.collected_src] || l.collected_src)}</span>` : '<span class="chip warning">수집일자 미확인</span>';
const colEditBtn = (l) => !l.etc && can("log.upload") ? `<button class="btn sm ghost" data-cat="${l.id}" title="수집 일시를 직접 넣습니다">${l.collected_known ? "✏️" : "입력"}</button>` : "";
function bindColEdit(root, logs, done) {
  $$("[data-cat]", root).forEach((b) => b.onclick = (e) => { e.preventDefault(); e.stopPropagation(); const l = logs.find((x) => x.id === +b.dataset.cat); if (!l) return;
    const m = modal(`<h3>수집 일시 넣기</h3><p class="small"><b>${esc(l.original_name)}</b></p>
      <p class="small muted">${l.collected_known ? `지금 값: ${esc(l.collected_at.replace("T", " ").slice(0, 16))} (${esc(COL_SRC[l.collected_src] || "")})` : "파일 내용(PuTTY 헤더·date 출력·AutoSupport 시각)에서 수집 일자를 찾지 못한 로그입니다."} 장비에서 로그를 받은 날짜·시각을 넣으세요. 이 로그를 쓴 보고서의 점검일도 이 날짜로 맞춰집니다.</p>
      <input type="datetime-local" id="cat-v" value="${l.collected_known ? esc(l.collected_at.replace(" ", "T").slice(0, 16)) : ""}">
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="cat-ok">저장</button></div>`);
    $("#cat-ok", m).onclick = (ev) => busy(ev.target, async () => { const v = $("#cat-v", m).value; if (!v) return toast("수집 일시를 넣어 주세요.", "err");
      try { await api(`logs/${l.id}/collected`, { method: "POST", body: { collected_at: v.replace("T", " ") } }); m.remove(); toast("수집 일시를 저장했습니다.", "ok"); done(); } catch (err) { toast(err.message, "err"); } }); });
}
// 폴더에서 고른 파일 중 숨김·시스템 파일은 뺌
const skipFile = (f) => /^\.|^(thumbs\.db|desktop\.ini)$/i.test(f.name) || f.size === 0;
// 끌어다 놓은 폴더 안 파일을 모두 꺼냄 (하위 폴더 포함)
async function dropFiles(dt) {
  const ents = [...(dt.items || [])].map((it) => it.webkitGetAsEntry && it.webkitGetAsEntry()).filter(Boolean);
  if (!ents.some((e) => e.isDirectory)) return [...dt.files];
  const out = [];
  const walk = async (e) => {
    if (e.isFile) { const f = await new Promise((ok, no) => e.file(ok, no)).catch(() => null); if (f) out.push(f); return; }
    const rd = e.createReader(); let batch;
    do { batch = await new Promise((ok) => rd.readEntries(ok, () => ok([]))); for (const c of batch) await walk(c); } while (batch.length && out.length < 2000);
  };
  for (const e of ents) await walk(e);
  return out.filter((f) => !skipFile(f));
}
function setupDrop(drop, input, onFiles) {
  const land = () => { drop.classList.remove("got"); void drop.offsetWidth; drop.classList.add("got"); }; // 파일을 받았다는 짧은 표시 (2026-12-15)
  drop.onclick = (e) => { if (!e.target.closest("[data-dir]")) input.click(); };
  input.onchange = () => { const fs = [...input.files]; input.value = ""; if (fs.length) { land(); onFiles(fs); } };
  ["dragenter", "dragover"].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add("over"); }));
  ["dragleave", "drop"].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove("over"); }));
  drop.addEventListener("drop", async (e) => { const fs = await dropFiles(e.dataTransfer); if (fs.length) { land(); onFiles(fs); } else toast("올릴 파일이 없습니다.", "err"); });
  // 폴더 선택 버튼 (drop 안의 [data-dir] 버튼 + webkitdirectory 입력칸)
  const dirBtn = $("[data-dir]", drop.parentElement), dirIn = $("input[webkitdirectory]", drop.parentElement);
  if (dirBtn && dirIn) {
    dirBtn.onclick = (e) => { e.stopPropagation(); dirIn.click(); };
    dirIn.onchange = async () => {
      const all = [...dirIn.files]; dirIn.value = ""; const fs = all.filter((f) => !skipFile(f));
      if (!fs.length) return toast("폴더에 올릴 파일이 없습니다.", "err");
      const dir = (fs[0].webkitRelativePath || "").split("/")[0] || "폴더";
      if (fs.length > 1 && !(await confirmBox(`'${dir}' 폴더의 파일 ${fs.length}개${all.length > fs.length ? ` (숨김·빈 파일 ${all.length - fs.length}개 제외)` : ""}를 이 장비에 올릴까요?\n로그가 아닌 파일은 '기타 파일'로 보관만 합니다.`, "올리기"))) return;
      land(); onFiles(fs);
    };
  }
}

// 단계 번호: 단계 이름이 바뀌는 곳마다 1, 2, 3… 같은 단계 안에서는 1-1, 1-2 … (순서를 옮기면 바로 다시 매김)
const phaseName = (p) => String(p || "").replace(/^\s*\d+(\s*[.\-)]\s*\d+)*\s*[.)]?\s*/, "").trim();
function stepNumbers(steps) { let pi = 0, si = 0, last = null; return steps.map((s) => { const n = phaseName(s.phase); if (last === null || n !== last) { pi++; si = 0; last = n; } si++; return { no: `${pi}-${si}`, pn: pi, first: si === 1 }; }); }
// 완료 보고서의 문서 이름 (서버 done_title 과 같게)
const doneTitle = (sub, C) => sub === "incident" ? "장애처리 보고서" : sub === "etc" || !(C.work_subtypes || {})[sub] ? "작업 완료 보고서" : C.work_subtypes[sub] + " 완료 보고서";
/* 완료 보고서 내용 (v40): 실제로 한 일을 적음. opt.incident 가 있으면 그 지원 건의 작업 일지 기록을 엔지니어가 골라 가져올 수 있음 (자동으로는 넣지 않음) */
function doneEditor(box, plan, opt = {}) {
  plan.doc = "done"; plan.steps = plan.steps || []; plan.parts = plan.parts || []; plan.workers = plan.workers || [];
  const fault = opt.subtype === "incident", inc = opt.incident && can("customer.view") ? opt.incident : null;
  const draw = () => {
    box.innerHTML = `<h3>완료 보고 내용</h3><p class="small muted" style="margin:0 0 8px">실제로 한 일만 적습니다. 비워 둔 칸은 보고서에 '-'로 나옵니다. 작업 일지 기록은 내부용이라 자동으로 들어가지 않습니다.</p>
      <div class="grid g2">
      <div><label class="f">작업 일시</label><input type="text" data-p="schedule" value="${esc(plan.schedule || "")}" placeholder="예) 2026-12-05(토) 22:00 ~ 02:00"></div>
      <div><label class="f">작업 장소</label><input type="text" data-p="location" value="${esc(plan.location || "")}"></div></div>
      <label class="f">${fault ? "장애 내용" : "작업 내용"}</label><input type="text" data-p="purpose" value="${esc(plan.purpose || "")}" placeholder="${fault ? "예) 0a.00.3 디스크 Failed" : "예) ONTAP 9.14.1P5 업그레이드"}">
      <label class="f">원인 <span class="small muted" style="font-weight:400">확인한 것만 적습니다. 모르면 비워 둡니다</span></label><textarea data-p="cause" rows="2">${esc(plan.cause || "")}</textarea>
      <div class="row" style="gap:8px;margin-top:10px"><label class="f" style="margin:0">${fault ? "조치 경과" : "작업 내용 상세"} <span class="chip">${plan.steps.length}줄</span></label><span class="right"></span>${inc ? `<button type="button" class="btn sm" id="dn-imp" title="이 문서가 붙은 지원 건의 작업 일지 기록 가운데 고른 것만 가져옵니다">${I.link} 지원 건 기록에서 골라 가져오기</button>` : ""}</div>
      <div style="overflow:auto"><table class="t steps-table dn-steps"><thead><tr><th style="width:44px">No</th><th style="width:170px">일시</th><th>작업 내용</th><th style="width:34%">세부 사항</th><th style="width:110px">작업자</th><th style="width:110px">비고</th><th></th></tr></thead><tbody>
      ${plan.steps.map((s, i) => `<tr><td class="mono"><b>${i + 1}</b></td>${["phase", "activity", "detail", "who", "impact"].map((k) => `<td><input type="text" data-s="${i}" data-k="${k}" value="${esc(s[k] || "")}" ${k === "phase" ? 'placeholder="2026-12-05 22:00"' : ""}></td>`).join("")}
        <td style="white-space:nowrap"><button class="btn sm ghost" data-up="${i}" title="위로" ${i ? "" : "disabled"}>↑</button><button class="btn sm ghost" data-dn="${i}" title="아래로" ${i < plan.steps.length - 1 ? "" : "disabled"}>↓</button><button class="btn sm ghost danger" data-rm="${i}" aria-label="이 줄 지우기">✕</button></td></tr>`).join("") || '<tr><td colspan="7" class="small muted">적은 줄이 없습니다. [＋ 줄 추가]로 한 일을 시간 순서대로 적어 주세요.</td></tr>'}
      </tbody></table></div><button class="btn sm" id="add-step" style="margin-top:8px">＋ 줄 추가</button>
      <label class="f">교체 · 납품 부품 <span class="small muted" style="font-weight:400">없으면 비워 둡니다</span></label>
      ${plan.parts.map((p, i) => `<div class="dn-part">${[["name", "부품명"], ["pn", "Part No."], ["sn", "S/N (기존 → 신규)"], ["qty", "수량"], ["note", "비고"]].map(([k, ph]) => `<input type="text" data-pt="${i}" data-k="${k}" value="${esc(p[k] || "")}" placeholder="${ph}" aria-label="${ph}">`).join("")}<button class="btn sm ghost danger" data-ptx="${i}" aria-label="이 부품 지우기">✕</button></div>`).join("")}
      <button class="btn sm" id="add-part">＋ 부품 추가</button>
      <label class="f">${fault ? "조치 후 상태" : "결과"}</label><textarea data-p="result" rows="3" placeholder="예) 교체 후 재구성 완료, 스페어 정상 확인">${esc(plan.result || "")}</textarea>
      <label class="f">향후 계획 · 권고 <span class="small muted" style="font-weight:400">없으면 비워 둡니다</span></label><textarea data-p="followup" rows="2">${esc(plan.followup || "")}</textarea>
      <label class="f">담당자</label>${plan.workers.map((w, i) => `<div class="grid g4" style="margin-bottom:6px">${["company", "name", "role", "phone"].map((k) => `<input type="text" data-w="${i}" data-k="${k}" value="${esc(w[k] || "")}" placeholder="${{ company: "회사", name: "이름", role: "역할", phone: "연락처" }[k]}">`).join("")}</div>`).join("")}
      <button class="btn sm" id="add-w">＋ 담당자 추가</button>`;
    $$("[data-p]", box).forEach((i) => i.oninput = () => plan[i.dataset.p] = i.value);
    $$("[data-s]", box).forEach((i) => i.oninput = () => { plan.steps[+i.dataset.s][i.dataset.k] = i.value; });
    $$("[data-pt]", box).forEach((i) => i.oninput = () => { plan.parts[+i.dataset.pt][i.dataset.k] = i.value; });
    $$("[data-w]", box).forEach((i) => i.oninput = () => plan.workers[+i.dataset.w][i.dataset.k] = i.value);
    $$("[data-rm]", box).forEach((b) => b.onclick = () => { plan.steps.splice(+b.dataset.rm, 1); draw(); });
    $$("[data-ptx]", box).forEach((b) => b.onclick = () => { plan.parts.splice(+b.dataset.ptx, 1); draw(); });
    $$("[data-up]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.up; if (i > 0) { [plan.steps[i - 1], plan.steps[i]] = [plan.steps[i], plan.steps[i - 1]]; draw(); } });
    $$("[data-dn]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.dn; if (i < plan.steps.length - 1) { [plan.steps[i + 1], plan.steps[i]] = [plan.steps[i], plan.steps[i + 1]]; draw(); } });
    $("#add-step", box).onclick = () => { plan.steps.push({ phase: "", activity: "", detail: "", who: S.me.full_name || "", impact: "" }); draw(); };
    $("#add-part", box).onclick = () => { plan.parts.push({ name: "", pn: "", sn: "", qty: "", note: "" }); draw(); };
    $("#add-w", box).onclick = () => { plan.workers.push({}); draw(); };
    if ($("#dn-imp", box)) $("#dn-imp", box).onclick = async () => {
      let D; try { D = await api("incidents/" + inc.id); } catch (e) { return toast(e.message, "err"); }
      const ls = D.logs.filter((l) => !l.is_auto).sort((a, b) => (a.work_at > b.work_at ? 1 : -1));
      const m = modal(`<h3>지원 건 기록에서 골라 가져오기</h3><p class="small muted" style="margin:0 0 8px">${esc(D.kind_label)} · ${esc(D.title)} · 고른 줄만 [${fault ? "조치 경과" : "작업 내용 상세"}]에 들어갑니다. 내부용으로 적은 말이니 가져온 뒤 고객에게 보일 말로 다듬어 주세요.</p>
        ${ls.length ? `<div class="dn-imp-list">${ls.map((l, i) => `<label class="dn-imp-row"><input type="checkbox" data-il="${i}"><span class="small muted nowrap">${esc(l.work_at.slice(0, 16))}</span><span class="pre grow">${esc(l.body)}</span><span class="small muted nowrap">${esc(l.created_name)}</span></label>`).join("")}</div>` : '<div class="small muted">이 건에 적은 기록이 없습니다.</div>'}
        ${D.cause ? `<label class="row small" style="margin-top:8px"><input type="checkbox" id="dn-ic"> 건을 완료할 때 적은 <b>원인</b>을 [원인] 칸에 넣기${plan.cause ? " (지금 적힌 내용 뒤에 덧붙임)" : ""}</label>` : ""}
        ${D.action ? `<label class="row small" style="margin-top:4px"><input type="checkbox" id="dn-ia"> 건을 완료할 때 적은 <b>조치</b>를 [${fault ? "조치 후 상태" : "결과"}] 칸에 넣기${plan.result ? " (지금 적힌 내용 뒤에 덧붙임)" : ""}</label>` : ""}
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="dn-imp-ok">고른 것 가져오기</button></div>`, "wide");
      $("#dn-imp-ok", m).onclick = () => {
        const pick = $$("[data-il]:checked", m).map((x) => ls[+x.dataset.il]);
        pick.forEach((l) => { const [first, ...rest] = String(l.body).split("\n"); plan.steps.push({ phase: l.work_at.slice(0, 16), activity: first.trim(), detail: rest.join(" ").trim(), who: l.created_name || "", impact: "" }); });
        const add = (k, v) => { plan[k] = plan[k] ? plan[k] + "\n" + v : v; };
        if ($("#dn-ic", m) && $("#dn-ic", m).checked) add("cause", D.cause); if ($("#dn-ia", m) && $("#dn-ia", m).checked) add("result", D.action);
        m.remove(); toast(pick.length ? `${pick.length}줄을 가져왔습니다. 고객에게 보일 말로 다듬어 주세요.` : "가져왔습니다.", "ok"); draw();
      };
    };
  };
  draw();
}
function planEditor(box, plan, opt) {
  if (plan.doc === "done") return doneEditor(box, plan, opt);
  plan.steps = (plan.steps || []).map((s) => ({ ...s, phase: phaseName(s.phase) }));
  const draw = () => {
    const nums = stepNumbers(plan.steps);
    const total = plan.steps.reduce((a, s) => a + (+s.minutes || 0), 0);
    box.innerHTML = `<h3>작업 계획</h3><div class="grid g2">
      <div><label class="f">작업 일정</label><input type="text" data-p="schedule" value="${esc(plan.schedule || "")}" placeholder="예) 2026-12-05(토) 22:00 ~ 02:00"></div>
      <div><label class="f">작업 장소</label><input type="text" data-p="location" value="${esc(plan.location || "")}"></div>
      <div><label class="f">작업 목적 / 원인</label><input type="text" data-p="purpose" value="${esc(plan.purpose || "")}" placeholder="예) EOS 대응, 디스크 Fail 교체"></div>
      <div><label class="f">목표 버전 / 교체 부품</label><input type="text" data-p="target" value="${esc(plan.target || "")}" placeholder="예) ONTAP 9.14.1P5"></div></div>
      <label class="f">상세 작업 절차 <span class="chip">총 ${total}분 · ${Math.floor(total / 60)}시간 ${total % 60}분</span></label>
      <div style="overflow:auto"><table class="t steps-table"><thead><tr><th style="width:52px">No</th><th>단계</th><th>작업 항목</th><th style="width:40%">작업 상세</th><th style="width:80px">분</th><th style="width:130px">서비스 영향</th><th></th></tr></thead><tbody>
      ${plan.steps.map((s, i) => `<tr style="${nums[i].first && i ? "border-top:2px solid var(--line)" : ""}"><td class="mono"><b>${nums[i].no}</b></td><td><div class="row" style="gap:4px;flex-wrap:nowrap"><span class="small muted">${nums[i].pn}.</span><input type="text" data-s="${i}" data-k="phase" value="${esc(s.phase)}" placeholder="단계 이름"></div></td><td><input type="text" data-s="${i}" data-k="activity" value="${esc(s.activity)}"></td>
        <td><input type="text" data-s="${i}" data-k="detail" value="${esc(s.detail)}"></td><td><input type="number" data-s="${i}" data-k="minutes" value="${esc(s.minutes)}"></td>
        <td><input type="text" data-s="${i}" data-k="impact" value="${esc(s.impact)}"></td>
        <td style="white-space:nowrap"><button class="btn sm ghost" data-up="${i}" title="위로" ${i ? "" : "disabled"}>↑</button><button class="btn sm ghost" data-dn="${i}" title="아래로" ${i < plan.steps.length - 1 ? "" : "disabled"}>↓</button><button class="btn sm ghost" data-ins="${i}" title="아래에 단계 추가">＋</button><button class="btn sm ghost danger" data-rm="${i}">✕</button></td></tr>`).join("")}
      </tbody></table></div><button class="btn sm" id="add-step" style="margin-top:8px">＋ 단계 추가</button>
      <label class="f">롤백 계획</label><textarea data-p="rollback">${esc(plan.rollback || "")}</textarea>
      <label class="f">작업자</label>${(plan.workers || []).map((w, i) => `<div class="grid g4" style="margin-bottom:6px">${["company", "name", "role", "phone"].map((k) => `<input type="text" data-w="${i}" data-k="${k}" value="${esc(w[k] || "")}" placeholder="${{ company: "회사", name: "이름", role: "역할", phone: "연락처" }[k]}">`).join("")}</div>`).join("")}
      <button class="btn sm" id="add-w">＋ 작업자 추가</button>`;
    $$("[data-p]", box).forEach((i) => i.oninput = () => plan[i.dataset.p] = i.value);
    $$("[data-s][data-k=phase]", box).forEach((i) => i.onchange = () => draw());
    $$("[data-s]", box).forEach((i) => i.oninput = () => { plan.steps[+i.dataset.s][i.dataset.k] = i.dataset.k === "minutes" ? +i.value : i.value; if (i.dataset.k === "minutes") { const t = plan.steps.reduce((a, s) => a + (+s.minutes || 0), 0); $(".chip", box).textContent = `총 ${t}분 · ${Math.floor(t / 60)}시간 ${t % 60}분`; } });
    $$("[data-w]", box).forEach((i) => i.oninput = () => plan.workers[+i.dataset.w][i.dataset.k] = i.value);
    $$("[data-rm]", box).forEach((b) => b.onclick = () => { plan.steps.splice(+b.dataset.rm, 1); draw(); });
    $$("[data-up]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.up; if (i > 0) { [plan.steps[i - 1], plan.steps[i]] = [plan.steps[i], plan.steps[i - 1]]; draw(); } });
    $$("[data-dn]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.dn; if (i < plan.steps.length - 1) { [plan.steps[i + 1], plan.steps[i]] = [plan.steps[i], plan.steps[i + 1]]; draw(); } });
    $$("[data-ins]", box).forEach((b) => b.onclick = () => { const i = +b.dataset.ins; plan.steps.splice(i + 1, 0, { phase: plan.steps[i].phase, activity: "", detail: "", minutes: 10, impact: "없음" }); draw(); });
    $("#add-step", box).onclick = () => { plan.steps.push({ phase: plan.steps.length ? plan.steps[plan.steps.length - 1].phase : "", activity: "", detail: "", minutes: 10, impact: "없음" }); draw(); };
    $("#add-w", box).onclick = () => { (plan.workers = plan.workers || []).push({}); draw(); };
  };
  draw();
}
