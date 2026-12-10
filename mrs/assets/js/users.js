/* MRS 화면 · 사용자 · 부서 · 권한
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 사용자 · 권한 ─────────────────────────
async function pageUsers(v) {
  const [users, cat, depts] = await Promise.all([api("users"), api("permissions"), api("depts")]);
  const admin = can("user.manage"), leader = S.me.role === "manager" && !admin;
  const deptOpts = (sel) => `<option value="">부서 없음</option>${depts.map((d) => `<option value="${d.id}" ${sel === d.id ? "selected" : ""}>${esc(d.name)}</option>`).join("")}`;
  const deptCell = (u) => u.dept_name ? esc(u.dept_name) : '<span class="muted">-</span>'; // 부서 변경은 [수정] 창에서
  const fDept = S.userDept || "";
  const mine = (u) => admin || (leader && !!u.dept_id && u.dept_id === S.me.dept_id); // 팀장은 같은 부서 사람만
  v.innerHTML = `<div class="card"><div class="row"><h3 style="margin:0">사용자</h3>${admin ? '<button class="btn primary sm right" id="new-u">＋ 사용자 등록</button>' : ""}</div>
    <div class="row small" style="margin-top:10px;gap:6px"><span class="muted">부서</span><select id="u-df" style="width:auto"><option value="">전체</option>${depts.map((d) => `<option value="${d.id}" ${String(d.id) === String(fDept) ? "selected" : ""}>${esc(d.name)} (${d.users})</option>`).join("")}<option value="none" ${fDept === "none" ? "selected" : ""}>부서 없음</option></select></div>
    <table class="t" style="margin-top:8px"><thead><tr><th>아이디</th><th>이름</th><th>부서</th><th>역할</th><th>연락처</th><th>담당 고객</th><th>권한</th><th>최근 로그인</th><th></th></tr></thead><tbody>
    ${users.filter((u) => !fDept || (fDept === "none" ? !u.dept_id : String(u.dept_id) === String(fDept))).map((u) => `<tr style="${u.is_active ? "" : "opacity:.5"}"><td class="mono">${esc(u.username)}</td><td><b>${esc(u.full_name)}</b> <span class="small muted">${esc(u.title)}</span>${u.has_sign ? ' <span class="chip normal" title="엔지니어 서명이 등록되어 있습니다">✍️ 서명</span>' : u.role === "engineer" || u.role === "manager" ? ' <span class="chip gray" title="엔지니어 서명이 아직 없습니다. [수정]에서 등록할 수 있습니다">서명 없음</span>' : ""}</td><td class="small">${deptCell(u)}</td><td>${chip(u.role === "admin" ? "critical" : u.role === "manager" ? "warning" : u.role === "engineer" ? "sent" : "gray", u.role_label)}</td>
      <td class="small">${esc(u.email)}<br>${esc(u.phone)}</td><td class="small"><a href="#/customers" data-uc="${u.id}">정 ${u.assigned.main}곳</a></td><td class="small">${u.permissions.length}/${Object.keys(cat.permissions).length}</td><td class="small muted">${esc((u.last_login_at || "").replace("T", " ").slice(0, 16))}</td>
      <td style="white-space:nowrap">${admin ? `<button class="btn sm" data-eu="${u.id}">수정</button>` : ""}${mine(u) && u.assigned.main ? `<button class="btn sm" data-tr="${u.id}">담당 이관</button>` : ""}</td></tr>`).join("")}</tbody></table></div>
    ${admin ? `<div class="card" style="margin-top:16px"><div class="row"><h3 style="margin:0">부서 설정</h3><span class="small muted">사용자를 부서에 배정하면 대시보드에서 부서별 장비 현황을 볼 수 있습니다.</span></div>
      <table class="t" style="margin-top:8px;max-width:640px"><thead><tr><th style="width:70px">순서</th><th>부서 이름</th><th style="width:80px">인원</th><th style="width:150px"></th></tr></thead><tbody>
      ${depts.map((d) => `<tr><td><input type="number" data-dso="${d.id}" value="${d.sort_no}" style="width:60px"></td><td><input type="text" data-dnm="${d.id}" value="${esc(d.name)}"></td><td class="small">${d.users}명</td>
        <td style="white-space:nowrap"><button class="btn sm" data-dsv="${d.id}">저장</button><button class="btn sm danger" data-ddl="${d.id}">삭제</button></td></tr>`).join("") || '<tr><td colspan="4" class="muted small">아직 부서가 없습니다.</td></tr>'}
      <tr><td><input type="number" id="nd-so" value="${depts.length + 1}" style="width:60px"></td><td><input type="text" id="nd-nm" placeholder="새 부서 이름 (예: 기술지원1팀)"></td><td></td><td><button class="btn sm primary" id="nd-add">＋ 추가</button></td></tr></tbody></table></div>` : ""}
    ${admin ? `<div class="card" style="margin-top:16px"><div class="row" style="margin-bottom:8px"><h3 style="margin:0">감사 로그</h3><span class="right">${periodHtml("aud")}</span></div><div id="audit"></div></div>` : ""}`;
  $("#u-df").onchange = (e) => { S.userDept = e.target.value; route(); };
  if (admin) {
    $("#nd-add").onclick = (e) => busy(e.target, async () => { await api("depts", { method: "POST", body: { name: $("#nd-nm").value.trim(), sort_no: +$("#nd-so").value || 0 } }); toast("부서를 추가했습니다.", "ok"); route(); });
    $$("[data-dsv]", v).forEach((b) => b.onclick = (e) => busy(e.target, async () => { const id = b.dataset.dsv; await api("depts/" + id, { method: "PUT", body: { name: $(`[data-dnm="${id}"]`, v).value.trim(), sort_no: +$(`[data-dso="${id}"]`, v).value || 0 } }); toast("저장되었습니다.", "ok"); route(); }));
    $$("[data-ddl]", v).forEach((b) => b.onclick = async () => { const d = depts.find((x) => x.id === +b.dataset.ddl); if (await confirmBox(`'${d.name}' 부서를 삭제할까요? 소속 사용자 ${d.users}명은 '부서 없음'이 됩니다.`)) { await api("depts/" + d.id, { method: "DELETE" }); toast("삭제되었습니다.", "ok"); route(); } });
  }
  const form = (u) => {
    const ov = { ...(u?.overrides || {}) };
    const m = modal(`<h3>${u ? "사용자 수정" : "사용자 등록"}</h3><div class="grid g2">
      <div><label class="f">아이디 <span class="req">*</span></label><input type="text" id="un" value="${esc(u?.username || "")}" ${u ? "readonly" : ""}></div>
      <div><label class="f">비밀번호 ${u ? "(변경 시에만)" : '<span class="req">*</span>'}</label><input type="password" id="up"></div>
      <div><label class="f">이름</label><input type="text" id="uf" value="${esc(u?.full_name || "")}"></div><div><label class="f">직급</label><input type="text" id="ut" value="${esc(u?.title || "")}"></div>
      <div><label class="f">이메일</label><input type="email" id="ue" value="${esc(u?.email || "")}"></div><div><label class="f">연락처</label><input type="text" id="uph" value="${esc(u?.phone || "")}"></div>
      <p class="small muted" style="grid-column:1/-1;margin:0">이 사용자가 담당 엔지니어인 보고서에는 위 연락처와 이메일이 회사 연락처로 표시됩니다.</p>
      <div style="grid-column:1/-1" class="usg-box"><label class="f" for="usg">✍️ 엔지니어 서명 <span class="small muted">(선택) 이 사용자가 담당 엔지니어인 보고서·현장 점검표의 <b>점검자 서명란</b>에 들어갑니다. ${u ? "" : "새 사용자를 등록하면서 함께 넣을 수 있습니다. "}본인이 위쪽 [내 서명]에서 등록하는 것과 같은 서명입니다.</span></label>
        <div class="row" style="gap:10px;align-items:center;flex-wrap:wrap"><div class="sign-pv" id="usg-pv">${u?.has_sign ? `<img src="${apiUrl(`users/${u.id}/sign`)}&v=${u.sign_v}" alt="등록된 서명">` : '<span class="small muted">등록된 서명 없음</span>'}</div>
          <button type="button" class="btn sm" id="usg-draw">✍️ 직접 그리기</button><label class="btn sm" tabindex="0">📎 그림 파일 고르기<input type="file" id="usg" accept="image/png,image/jpeg" hidden></label><button type="button" class="btn sm ghost" id="usg-undo" hidden>고른 서명 취소</button>${u?.has_sign ? '<button type="button" class="btn sm ghost danger" id="usg-del">서명 지우기</button>' : ""}</div>
        <div class="small muted" id="usg-msg" style="margin-top:4px">그림 파일은 PNG·JPG, 흰 바탕이나 투명 바탕. 아래 [저장]을 눌러야 등록됩니다.</div></div>
      <div><label class="f">부서</label><select id="ud">${deptOpts(u?.dept_id || null)}</select></div><div></div>
      <div><label class="f">역할</label><select id="ur">${Object.entries(cat.roles).map(([k, l]) => `<option value="${k}" ${(u?.role || "engineer") === k ? "selected" : ""}>${l}</option>`).join("")}</select></div>
      <div><label class="row" style="margin-top:28px"><input type="checkbox" id="ua" ${u?.is_active !== false ? "checked" : ""}> 활성</label></div></div>
      <label class="f">세부 권한 (역할 기본값에서 개별 조정)</label><div class="perm-grid" id="pg"></div>
      <div class="actions">${u && u.id !== S.me.id ? '<button class="btn danger" id="udel" style="margin-right:auto">사용자 삭제</button>' : ""}<button class="btn" data-close>취소</button><button class="btn primary" id="us">저장</button></div>`, "wide");
    // 정 고객이나 진행 중인 보고서가 있으면 인수인계할 사람을 꼭 고르게 합니다 (삭제·비활성 모두)
    const pickHeir = (title, note) => new Promise((done) => {
      if (!u.assigned.main && !u.assigned.open_reports) return confirmBox(note).then((ok) => done(ok ? { to_user_id: 0 } : null));
      const others = users.filter((x) => x.is_active && x.id !== u.id);
      const d = modal(`<h3>${title}</h3><p class="small">${esc(u.full_name || u.username)}님은 ${[u.assigned.main ? `정 담당 고객이 <b>${u.assigned.main}곳</b>` : "", u.assigned.open_reports ? `진행 중인 보고서가 <b>${u.assigned.open_reports}건</b>` : ""].filter(Boolean).join(", ")} 있습니다. 인수인계할 담당자를 고르세요. 고객과 진행 중인 보고서가 그 사람에게 넘어갑니다.</p>
        <label class="f" for="heir">인수인계할 담당자</label><select id="heir"><option value="">선택하세요</option>${others.map((x) => `<option value="${x.id}">${esc(x.full_name || x.username)}${x.dept_name ? " · " + esc(x.dept_name) : ""}</option>`).join("")}</select>
        <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="heir-go">넘기고 진행</button></div>`);
      $("[data-close]", d).addEventListener("click", () => done(null));
      $("#heir-go", d).onclick = () => { const v = +$("#heir", d).value; if (!v) return toast("인수인계할 담당자를 고르세요.", "err"); d.remove(); done({ to_user_id: v }); };
    });
    $("#udel", m) && ($("#udel", m).onclick = async () => {
      const h = await pickHeir("사용자 삭제", `'${u.full_name || u.username}' 사용자를 삭제할까요?`); if (!h) return;
      try { await api("users/" + u.id, { method: "DELETE", body: h }); m.remove(); toast("삭제했습니다. 정 고객은 넘겨받은 사람에게 옮겼습니다.", "ok"); route(); } catch (e) { toast(e.message, "err"); }
    });
    const drawPerm = () => {
      const base = new Set(cat.role_defaults[$("#ur", m).value]);
      $("#pg", m).innerHTML = Object.entries(cat.permissions).map(([k, l]) => { const on = k in ov ? ov[k] : base.has(k); return `<label><input type="checkbox" data-pm="${k}" ${on ? "checked" : ""}> ${esc(l)} ${k in ov ? '<span class="chip warning" style="font-size:11.5px">개별</span>' : ""}</label>`; }).join("");
      $$("[data-pm]", m).forEach((c) => c.onchange = () => { const b = base.has(c.dataset.pm); if (c.checked === b) delete ov[c.dataset.pm]; else ov[c.dataset.pm] = c.checked; drawPerm(); });
    };
    $("#ur", m).onchange = () => { for (const k in ov) delete ov[k]; drawPerm(); }; drawPerm();
    let signDel = false, signNew = null; // signNew = 새로 그렸거나 고른 서명 (저장할 때 올림)
    const pv0 = $("#usg-pv", m).innerHTML;
    const signPick = (blob, how) => { signNew = blob; signDel = false; $("#usg-pv", m).innerHTML = `<img src="${URL.createObjectURL(blob)}" alt="새 서명">`; $("#usg-msg", m).innerHTML = `<b>${how}</b> 서명을 골랐습니다. 아래 [저장]을 누르면 등록됩니다.`; $("#usg-undo", m).hidden = false; };
    $("#usg", m).onchange = (e) => { const f = e.target.files[0]; if (f) signPick(f, "그림 파일"); };
    $("#usg-draw", m).onclick = async () => { const b = await signDrawDialog($("#uf", m).value.trim() || $("#un", m).value.trim()); if (b) { $("#usg", m).value = ""; signPick(b, "직접 그린"); } };
    $("#usg-undo", m).onclick = (e) => { signNew = null; $("#usg", m).value = ""; $("#usg-pv", m).innerHTML = pv0; $("#usg-msg", m).textContent = "고른 서명을 취소했습니다."; e.target.hidden = true; };
    $("#usg-del", m) && ($("#usg-del", m).onclick = (e) => { signDel = true; signNew = null; $("#usg", m).value = ""; $("#usg-undo", m).hidden = true; $("#usg-pv", m).innerHTML = '<span class="small muted">저장하면 서명을 지웁니다</span>'; e.target.remove(); });
    $("#us", m).onclick = (e) => busy(e.target, async () => {
      let heir = {};
      if (u && u.is_active && !$("#ua", m).checked) { heir = await pickHeir("사용자 비활성", `'${u.full_name || u.username}' 사용자를 비활성으로 바꿀까요?`); if (!heir) return; }
      const body = { ...heir, username: $("#un", m).value.trim(), password: $("#up", m).value || null, full_name: $("#uf", m).value, title: $("#ut", m).value, email: $("#ue", m).value, phone: $("#uph", m).value, role: $("#ur", m).value, dept_id: $("#ud", m).value ? +$("#ud", m).value : null, is_active: $("#ua", m).checked, overrides: ov };
      const saved = await api(u ? "users/" + u.id : "users", { method: u ? "PUT" : "POST", body });
      const sf = signNew;
      try {
        if (sf) { const fd = new FormData(); fd.append("file", sf, sf.name || "sign.png"); const nu = await api(`users/${saved.id}/sign`, { method: "POST", form: fd }); if (saved.id === S.me.id) S.me = { ...S.me, has_sign: nu.has_sign, sign_v: nu.sign_v }; }
        else if (signDel && u) { await api(`users/${u.id}/sign`, { method: "DELETE" }); if (u.id === S.me.id) S.me = { ...S.me, has_sign: false, sign_v: "" }; }
      } catch (e2) { m.remove(); toast(`사용자는 저장했지만 서명은 등록하지 못했습니다: ${e2.message} 사용자 수정에서 서명을 다시 넣어 주세요.`, "err"); route(); return; }
      m.remove(); toast(sf ? "저장되었습니다. 서명도 등록했습니다." : "저장되었습니다.", "ok"); route();
    });
  };
  $("#new-u") && ($("#new-u").onclick = () => form(null));
  $$("[data-uc]", v).forEach((a) => a.onclick = () => { S.custScope = "user:" + a.dataset.uc; });
  // 담당 이관: 정 담당만 옮기고, 고객의 장비·로그·보고서는 그대로 둡니다.
  $$("[data-tr]", v).forEach((b) => b.onclick = () => {
    const u = users.find((x) => x.id === +b.dataset.tr);
    const m = modal(`<h3>담당 고객 이관</h3><p><b>${esc(u.full_name || u.username)}</b>님이 정 담당인 고객 ${u.assigned.main}곳을 다른 사용자에게 옮깁니다. 고객의 장비·로그·보고서는 그대로 유지됩니다.</p>
      <label class="f">받을 사용자</label><select id="tto">${users.filter((x) => x.is_active && x.id !== u.id && (admin || mine(x))).map((x) => `<option value="${x.id}">${esc(x.full_name || x.username)}</option>`).join("")}</select>
      <label class="row small" style="margin-top:10px;gap:6px"><input type="checkbox" id="trep" checked> 진행 중(미완료) 보고서의 담당 엔지니어도 함께 변경</label>
      <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="tgo">이관</button></div>`);
    $("#tgo", m).onclick = (e) => busy(e.target, async () => { const r = await api(`users/${u.id}/transfer`, { method: "POST", body: { to_user_id: +$("#tto", m).value, reports: $("#trep", m).checked } }); m.remove(); toast(`${r.moved}개 고객을 옮겼습니다.`, "ok"); route(); });
  });
  $$("[data-eu]", v).forEach((b) => b.onclick = () => form(users.find((u) => u.id === +b.dataset.eu)));
  if (admin) {
    const loadAudit = async () => { const logs = await api("audit?" + periodQs("aud", new URLSearchParams({ limit: 300 })));
    $("#audit").innerHTML = `<table class="t"><thead><tr><th>시각</th><th>사용자</th><th>작업</th><th>대상</th></tr></thead><tbody>${logs.map((l) => `<tr><td class="small muted">${esc(l.at.replace("T", " ").slice(0, 16))}</td><td>${esc(l.user)}</td><td class="mono small">${esc(l.action)}</td><td class="small">${esc(l.target)} ${esc(l.detail).slice(0, 80)}</td></tr>`).join("")}</tbody></table>`;
      $("#audit").insertAdjacentHTML("beforeend", logs.length ? "" : '<div class="small muted">이 기간의 기록이 없습니다.</div>'); };
    periodBind(v, "aud", loadAudit); await loadAudit();
  }
}
