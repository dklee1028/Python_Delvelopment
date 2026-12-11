/* MRS 화면 · 로그인, 비밀번호 바꾸기
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

// ───────────────────────── 로그인 ─────────────────────────
function renderLogin() {
  // PMS 로그인 화면과 같은 배치: 왼쪽 위 회사 로고, 왼쪽 큰 글, 오른쪽 로그인 칸 (사용자 지시 2026-12-11)
  document.title = "MRS · 로그인";
  $("#app").innerHTML = `
  <main class="login"><div class="glow"></div>
    <div class="lg-head"><img src="assets/img/logo_white.png" alt="DATANEX"></div>
    <div class="lg-body">
      <div class="lg-copy"><div class="eyebrow">Management Report System</div><h2>로그만 넣으면,<br>보고서가<br>완성되도록.</h2><p>로그 분석과 진단, 보고서 작성과 고객 발송까지 점검의 흐름 전체를 한 화면에서 관리합니다.</p></div>
      <form class="lg-card" id="login-form"><h1>로그인</h1>
        <div class="fld"><label class="f" for="lg-u">아이디</label><input type="text" id="lg-u" name="username" autocomplete="username" required autofocus></div>
        <div class="fld"><label class="f" for="lg-p">비밀번호</label><input type="password" id="lg-p" name="password" autocomplete="current-password" required></div>
        <button class="btn primary" type="submit">로그인</button>
        <p class="hint">계정이 없거나 비밀번호를 잊은 경우 관리자에게 문의하세요.</p>
      </form>
    </div><div class="lg-foot">© ${new Date().getFullYear()} DATANEX</div></main>`;
  $("#login-form").onsubmit = async (e) => {
    e.preventDefault(); const f = new FormData(e.target);
    try {
      let lr = await api("auth/login", { method: "POST", body: { username: String(f.get("username")).trim(), password: f.get("password") } });
      if (lr.otp_required) { lr = await otpStep(lr.email); if (!lr) return; }
      if (lr.otp_off) setTimeout(() => toast(lr.otp_off === "email" ? "이메일이 등록되지 않아 메일 인증 코드 없이 로그인했습니다. [사용자·권한]에서 이메일을 등록하세요." : lr.otp_off === "send" ? "인증 코드 메일을 보내지 못해 코드 없이 로그인했습니다. 메일 설정을 확인하세요." : "메일 발송이 설정되지 않아 로그인 인증 코드가 꺼져 있습니다. [시스템 설정]에서 메일을 설정하세요.", "err"), 1500);
      try { S.me = await api("auth/me"); } catch (_) { throw new Error("로그인은 되었지만 로그인 상태가 유지되지 않습니다. 주소를 https://www.datanex.io.kr/mrs/ 로 열었는지 확인하고, 계속되면 관리자에게 알려 주세요."); }
      S.catalog = null; S.offline = false; OFF.saveMe(); render();
    }
    catch (err) { toast(err.message, "err"); e.target.animate([{ transform: "translateX(0)" }, { transform: "translateX(-8px)" }, { transform: "translateX(8px)" }, { transform: "translateX(0)" }], { duration: 300 }); }
  };
}
// 로그인 2단계: 메일로 받은 6자리 코드 입력
function otpStep(email) {
  return new Promise((done) => {
    const card = $("#login-form");
    card.innerHTML = `<h1>메일 인증 코드</h1><p class="hint" style="margin:-10px 0 16px"><b>${esc(email)}</b>(으)로 보낸 6자리 코드를 5분 안에 입력하세요.</p>
      <div class="fld"><label class="f" for="lg-o">인증 코드</label><input id="lg-o" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" required style="font-size:22px;letter-spacing:8px;text-align:center"></div>
      <button class="btn primary" type="submit">확인</button>
      <div class="row small" style="margin-top:14px"><a href="#" id="lg-re">코드 다시 받기</a><a href="#" class="right" id="lg-back">처음으로</a></div>`;
    $("#lg-o").focus();
    $("#lg-re").onclick = async (e) => { e.preventDefault(); try { await api("auth/otp-resend", { method: "POST", body: {} }); toast("코드를 다시 보냈습니다.", "ok"); } catch (err) { toast(err.message, "err"); } };
    $("#lg-back").onclick = (e) => { e.preventDefault(); done(null); renderLogin(); };
    card.onsubmit = async (e) => {
      e.preventDefault();
      try { done(await api("auth/otp", { method: "POST", body: { code: $("#lg-o").value } })); }
      catch (err) { toast(err.message, "err"); if (/다시 로그인|처음부터/.test(err.message)) { done(null); renderLogin(); } else { $("#lg-o").value = ""; $("#lg-o").focus(); } }
    };
  });
}
function changePassword() {
  const m = modal(`<h3>비밀번호 변경</h3><label class="f">현재 비밀번호</label><input type="password" id="pw-c"><label class="f">새 비밀번호 (8자 이상, 영문+숫자)</label><input type="password" id="pw-n">
    <div class="actions"><button class="btn" data-close>취소</button><button class="btn primary" id="pw-save">변경</button></div>`);
  $("#pw-save", m).onclick = (e) => busy(e.target, async () => { await api("auth/password", { method: "POST", body: { current: $("#pw-c", m).value, new: $("#pw-n", m).value } }); m.remove(); S.me.must_change_pw = false; toast("변경되었습니다.", "ok"); });
}
