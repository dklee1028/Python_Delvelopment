/* MRS 화면 회귀 시험 — 실제 브라우저(Chromium)로 화면을 열어, 전에 되던 것이 지금도 되는지 확인합니다.
   실행: node tests/mrs/ui_tests.js   (PHP 8 + Playwright 필요. 시험 사이트는 임시 폴더에 새로 만들고 끝나면 지웁니다)
   새 화면·새 요청을 넣을 때마다 여기에 한 줄씩 더합니다. */
const { spawn } = require('child_process');
const path = require('path');
let chromium;
try { ({ chromium } = require('playwright')); } catch (e) { console.log('Playwright 가 없어 화면 시험을 건너뜁니다.'); process.exit(0); }

let n = 0, fail = 0;
const ok = (name, cond, extra) => { n++; if (cond) console.log('  ok   ' + name); else { fail++; console.log('  FAIL ' + name + (extra !== undefined ? '\n       ' + String(typeof extra === 'string' ? extra : JSON.stringify(extra)).slice(0, 600) : '')); } };
const section = (t) => console.log('\n[' + t + ']');

(async () => {
  const site = spawn('php', [path.join(__dirname, 'ui_site.php')], { stdio: ['pipe', 'pipe', 'inherit'] });
  const info = await new Promise((res, rej) => { let buf = ''; site.stdout.on('data', (d) => { buf += d; const i = buf.indexOf('\n'); if (i >= 0) { try { res(JSON.parse(buf.slice(0, i))); } catch (e) { rej(new Error(buf)); } } }); site.on('exit', () => rej(new Error('시험 사이트를 만들지 못했습니다: ' + buf))); });
  const browser = await chromium.launch();
  const done = async (code) => { await browser.close().catch(() => {}); site.stdin.end(); process.exit(code); };
  try {
    const newPage = async (viewport) => {
      const ctx = await browser.newContext({ viewport, timezoneId: 'Asia/Seoul', locale: 'ko-KR', serviceWorkers: 'block', acceptDownloads: true });
      await ctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, (r) => r.abort()); // 바깥 글꼴 등은 부르지 않음
      const page = await ctx.newPage(); const errs = [];
      page.on('pageerror', (e) => errs.push('스크립트 오류: ' + e.message));
      page.on('response', (r) => { if (r.status() >= 500) errs.push('서버 오류 ' + r.status() + ' ' + r.url().replace(info.base, '')); });
      await page.goto(info.base);
      await page.fill('#lg-u', 'admin'); await page.fill('#lg-p', info.pw); await page.click('#login-form button');
      await page.waitForSelector('#view', { timeout: 15000 });
      return { page, errs };
    };
    const go = async (page, hash) => { await page.evaluate((h) => { location.hash = h; }, hash); await page.waitForTimeout(500); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(200); };
    const text = async (page, sel = '#view') => (await page.innerText(sel)).replace(/\s+/g, ' ');
    const toasts = async (page) => page.$$eval('.toast', (t) => t.map((x) => x.innerText.trim())).catch(() => []);

    const { page, errs } = await newPage({ width: 1400, height: 900 });

    section('로그인 · 왼쪽 메뉴');
    ok('로그인하면 대시보드가 열림', /대시보드/.test(await text(page, 'body')));
    const menu = await page.$$eval('#nav a[data-r], nav a[data-r]', (a) => a.map((x) => x.dataset.r));
    ok('왼쪽 메뉴 순서: 대시보드, 작업 일지 5개(미해결 장애 및 작업 포함, 2026-12-10), 점검·보고서 2개, 고객·장비 4개, 관리 3개', menu.join(',') === 'dashboard,wlnew,incidents,overdue,worklog,wlstats,new,reports,customers,logs,collect,templates,fwrules,users,settings', menu.join(','));
    const groups = await page.$$eval('.ng-h', (h) => h.map((x) => x.innerText.trim()));
    ok('메뉴 대분류: 작업 일지 / 점검 · 보고서 / 고객 · 장비 / 관리', groups.join('|') === '작업 일지|점검 · 보고서|고객 · 장비|관리', groups.join('|'));

    section('모든 화면이 오류 없이 열림');
    const screens = [['dashboard', '진행 중인 지원 건'], ['wlnew', '분류'], ['incidents', '지원 건'], ['overdue', '미해결'], ['worklog', '찾는 말'], ['wlstats', '기간 보고 엑셀'], ['new', '고객 선택'], ['reports', '보고서'], ['customers', '고객'], [`customers/${info.customer}`, '화면고객'],
      ['logs', '로그'], [`logs/${info.customer}`, 'UIA'], ['collect', '수집'], ['templates', '양식'], ['fwrules', '기준'], ['users', '사용자'], ['settings', '설정'], [`incident/${info.incident}`, '진행 기록']];
    for (const [h, word] of screens) {
      const before = errs.length; await go(page, '#/' + h); const t = await text(page);
      ok(`[${h}] 화면이 열리고 내용이 보임`, t.length > 40 && t.includes(word) && errs.length === before, errs.slice(before).join(' / ') || t.slice(0, 200));
    }

    section('작업 일지: 기록 추가 (2026-12-10 화면 고침)');
    await go(page, '#/wlnew');
    ok('고객 고르기: 검색 칸이 먼저, [정 담당][부 담당][전체] 탭', (await page.$('#wl-cq')) !== null && /정 담당/.test(await text(page)) && /부 담당/.test(await text(page)) && /전체/.test(await text(page)));
    const kinds = await page.$$eval('[data-kind]', (b) => b.map((x) => ({ t: x.innerText.trim(), y: Math.round(x.getBoundingClientRect().top) })));
    ok('분류 여섯 개가 한 줄에', kinds.length === 6 && new Set(kinds.map((k) => k.y)).size === 1 && kinds.map((k) => k.t).join(',') === '장애지원,작업지원,원격지원,부품교체,메일대응,기타', kinds);
    await page.fill('#wl-cq', '화면'); await page.waitForTimeout(400);
    const pick = await page.$('#wl-cres [data-pc]'); ok('고객을 이름으로 찾음', pick !== null); if (pick) { await pick.click(); await page.waitForTimeout(600); }
    ok('내용 칸 안내 글 "작업내용을 자세히 기록해 주세요"', (await page.getAttribute('#wl-body', 'placeholder')) === '작업내용을 자세히 기록해 주세요');
    await page.click('[data-kind="etc"]'); await page.fill('#wl-body', '화면에서 적은 기타 기록'); await page.click('#wl-save'); await page.waitForTimeout(1200);
    const tw = (await toasts(page)).join(' ');
    await go(page, '#/worklog');
    ok('저장한 기록이 [기록 조회]에 보임', (await text(page)).includes('화면에서 적은 기타 기록'), tw);

    section('지원 건: 이어 적기 (2026-12-10 "연속적인 작업이 계속 있어야 하는데 기록추가로 빠져 버리네")');
    await go(page, `#/incident/${info.incident}`);
    ok('건 화면에 [이어 적기] 칸이 있음', (await page.$('#in-addbox')) !== null && (await page.$('#ia-body')) !== null);
    const lines0 = await page.$$eval('.inc-logs li', (l) => l.length);
    await page.fill('#ia-body', '이어 적은 첫 줄'); await page.click('#ia-save'); await page.waitForTimeout(1200);
    const hash1 = await page.evaluate(() => location.hash);
    ok('덧붙이기를 저장해도 건 화면에 그대로 있음(기록 추가 화면으로 안 빠짐)', hash1 === `#/incident/${info.incident}`, hash1);
    ok('방금 적은 줄이 진행 기록 맨 위에 보임', (await page.$$eval('.inc-logs li', (l) => l.length)) === lines0 + 1 && (await page.innerText('.inc-logs li')).includes('이어 적은 첫 줄'), await page.$$eval('.inc-logs li', (l) => l.map((x) => x.innerText.slice(0, 60))));
    await page.fill('#ia-body', '이어 적은 둘째 줄'); await page.click('#ia-save'); await page.waitForTimeout(1200);
    ok('이어서 한 줄 더 적을 수 있음(연속 작업)', (await page.evaluate(() => location.hash)) === `#/incident/${info.incident}` && (await page.$$eval('.inc-logs li', (l) => l.length)) === lines0 + 2);
    ok('벤더 케이스 칸은 접어 두고 [펼쳐 보기]', (await page.$('#in-fold')) !== null);

    section('미해결 장애 및 작업 · 의견 (2026-12-10)');
    await go(page, '#/overdue');
    const ot = await text(page);
    ok('1개월 넘은 건이 카드로 보임(지난 날 수, 마지막 진행, 벤더 케이스, 의견 칸)', (await page.$(`[data-od="${info.overdue}"]`)) !== null && /화면 시험 미해결 건/.test(ot) && /40일째/.test(ot) && /마지막 진행/.test(ot) && /진행 없음/.test(ot), ot.slice(0, 300));
    ok('한 달이 안 된 건은 목록에 없음', (await page.$(`[data-od="${info.incident}"]`)) === null);
    // 의견 접어 두기 · 읽지 않은 의견 (2026-12-10 "의견도 평상시에는 접어 있게 하고 읽지 않은 의견이 있음 표시")
    const nfH = `[data-od="${info.overdue}"] [data-nfx="${info.overdue}"]`;
    const h0 = (await page.innerText(nfH)).replace(/\s+/g, ' ');
    ok('의견 칸은 평소 접혀 있고 머리에 의견 수와 새 의견 수가 보임', (await page.$(`[data-nt="${info.overdue}"]`)) === null && (await page.$(`[data-od="${info.overdue}"] .inc-note-list`)) === null && /의견 1개/.test(h0) && /새 의견 1/.test(h0) && (await page.getAttribute(nfH, 'aria-expanded')) === 'false' && !ot.includes('엔지니어가 먼저 단 의견'), h0);
    await go(page, '#/dashboard');
    ok('대시보드에 읽지 않은 의견 수', (await page.$('a.inc-nn-link[href="#/incidents/unread"]')) !== null && /읽지 않은 의견 1/.test(await text(page)));
    await page.click('a.inc-nn-link'); await page.waitForTimeout(1200);
    const ul = await text(page);
    ok('[읽지 않은 의견]을 누르면 그런 건만 모아 보이고 건마다 새 의견 표시', (await page.isChecked('#inc-unread')) && /화면 시험 미해결 건/.test(ul) && /새 의견 1/.test(ul) && !/디스크 장애 접수/.test(ul), ul.slice(0, 300));
    await page.uncheck('#inc-unread'); await page.waitForTimeout(900);
    await go(page, '#/overdue');
    await page.click(nfH); await page.waitForTimeout(1200);
    ok('펼치면 의견과 의견 적는 칸이 보이고 새 의견에 표시', (await page.$(`[data-nt="${info.overdue}"]`)) !== null && (await page.innerText(`[data-od="${info.overdue}"] .inc-note-list li.new`)).includes('엔지니어가 먼저 단 의견') && (await page.getAttribute(nfH, 'aria-expanded')) === 'true');
    await go(page, '#/dashboard');
    ok('펼쳐 읽은 뒤에는 대시보드의 읽지 않은 의견이 사라짐', (await page.$('a.inc-nn-link')) === null);
    await go(page, '#/overdue');
    const h1 = (await page.innerText(nfH)).replace(/\s+/g, ' ');
    ok('읽은 뒤에는 새 의견 표시가 없고, 펼친 상태는 화면을 옮겨도 그대로', /의견 1개/.test(h1) && !/새 의견/.test(h1) && (await page.$(`[data-od="${info.overdue}"] .inc-note-list li.new`)) === null && (await page.$(`[data-nt="${info.overdue}"]`)) !== null, h1);
    await page.fill(`[data-nt="${info.overdue}"]`, '화면에서 단 의견'); await page.click(`[data-nadd="${info.overdue}"]`); await page.waitForTimeout(1200);
    ok('그 자리에서 의견을 달면 화면을 떠나지 않고 바로 보임', (await page.evaluate(() => location.hash)) === '#/overdue' && (await page.innerText(`[data-od="${info.overdue}"]`)).includes('화면에서 단 의견') && (await page.inputValue(`[data-nt="${info.overdue}"]`)) === '');
    await page.click(`[data-odx="${info.overdue}"]`); await page.waitForTimeout(900);
    ok('[최근 진행 3줄 보기]로 진행 기록을 펼침', (await page.$(`[data-od="${info.overdue}"] .od-recent`)) !== null);
    await go(page, `#/incident/${info.overdue}`);
    const it = await text(page);
    ok('건 화면에 미해결 표시와 의견 칸(같은 건은 목록에서 펼친 그대로 펼쳐 있음)', /미해결 40일째/.test(it) && /화면에서 단 의견/.test(it) && /의견 2개/.test(it) && (await page.$('#in-notes')) !== null, it.slice(0, 200));
    await page.click('#in-notes [data-nfx]'); await page.waitForTimeout(1000);
    const it2 = await text(page);
    ok('건 화면에서 [접기]를 누르면 의견이 접히고 머리만 남음', /의견 2개/.test(it2) && !/화면에서 단 의견/.test(it2) && (await page.$('#in-notes [data-nt]')) === null && (await page.getAttribute('#in-notes [data-nfx]', 'aria-expanded')) === 'false', it2.slice(0, 200));
    await go(page, `#/incident/${info.incident}`);
    ok('다른 건의 의견 칸은 처음부터 접혀 있음', (await page.getAttribute('#in-notes [data-nfx]', 'aria-expanded')) === 'false' && (await page.$('#in-notes [data-nt]')) === null && /의견 0개/.test(await text(page)));
    await go(page, '#/dashboard');
    ok('대시보드에 미해결 건수와 가는 길', (await page.$('a[href="#/overdue"].inc-od-link')) !== null && /1개월 넘은 미해결 1건/.test(await text(page)));

    section('점검 시작 4단계 → 점검 건');
    await go(page, '#/new');
    await page.click('#view >> text=화면고객'); await page.waitForTimeout(400);
    for (let i = 0; i < 3; i++) { await page.click('#wz-next'); await page.waitForTimeout(1000); }
    const t4 = await text(page);
    ok('4단계까지 넘어감(고객 → 종류 → 장비·로그 → 세부 정보)', /세부 정보 · 시작/.test(t4) && /분석 시작/.test(await page.innerText('#wz-next')), t4.slice(0, 200));
    await page.click('#wz-next'); await page.waitForTimeout(1200);
    const skip = await page.$('#ha-skip'); ok('점검 이력이 없으면 "먼저 넣을까요?"를 묻고 건너뛸 수 있음', skip !== null); if (skip) { await skip.click(); }
    await page.waitForFunction(() => /^#\/report\/\d+/.test(location.hash), null, { timeout: 20000 }).catch(() => {}); await page.waitForTimeout(1500);
    const hash2 = await page.evaluate(() => location.hash);
    ok('점검 건이 만들어지고 그 화면으로 감', /^#\/report\/\d+/.test(hash2), hash2 + ' · ' + (await toasts(page)).join(' / ') + ' · ' + (await text(page)).slice(0, 200));
    if (/^#\/report\/\d+/.test(hash2)) {
      const tr = await text(page);
      ok('점검 건 화면에 장비 분석(용량 91%)과 AI 진단 조언 단계가 보임', /UIA/.test(tr) && /91/.test(tr) && /AI/.test(tr), tr.slice(0, 300));
    }

    section('작업 일지 ↔ 점검·보고서 잇기 1단계 (2026-12-10 "작업일지와 점검.보고서를 물 흐르듯 연계")');
    if (/^#\/report\/\d+/.test(hash2)) {
      const ri = (await page.$('#rep-inc')) ? (await page.innerText('#rep-inc')).replace(/\s+/g, ' ') : '';
      ok('점검 건 화면에 함께 생긴 정기점검 지원 건이 보이고 "최종 확정하면 자동 완료" 안내', /정기점검/.test(ri) && /진행 중/.test(ri) && /자동으로 완료/.test(ri), ri);
      await page.click('#rep-inc a[href^="#/incident/"]'); await page.waitForTimeout(1200);
      const hi = await page.evaluate(() => location.hash), di = (await page.$('#in-docs')) ? (await page.innerText('#in-docs')).replace(/\s+/g, ' ') : '';
      ok('지원 건으로 넘어가면 [문서] 칸에 그 점검 건이 보임', /^#\/incident\/\d+/.test(hi) && /문서 1개/.test(di) && /정기점검 보고서/.test(di) && (await page.$(`#in-docs a[href="${hash2}"]`)) !== null, hi + ' · ' + di);
      ok('점검 분류 건은 손으로 완료하는 대신 [보고서 열기 · 최종 확정하면 자동 완료]', (await page.$('#in-close')) === null && (await page.$(`#in-pend[href="${hash2}"]`)) !== null);
      const ak = await page.$$eval('[data-ak]', (b) => b.map((x) => x.innerText.trim()));
      ok('점검 분류 건의 [이어 적기]에서는 정기점검·특별점검 분류도 고를 수 있고 기본은 정기점검', ak.includes('정기점검') && ak.includes('특별점검') && (await page.innerText('[data-ak].on')).trim() === '정기점검', ak);
      await page.fill('#ia-body', '점검 중 이어 적은 줄'); await page.click('#ia-save'); await page.waitForTimeout(1200);
      ok('점검 분류 건에도 이어 적기가 되고 화면을 떠나지 않음', (await page.evaluate(() => location.hash)) === hi && (await page.innerText('.inc-logs li')).includes('점검 중 이어 적은 줄'));
      await page.click(`#in-docs a[href="${hash2}"]`); await page.waitForTimeout(1500);
      ok('[문서]의 줄을 누르면 그 점검 건으로 돌아감', (await page.evaluate(() => location.hash)) === hash2);
      await page.click('#rep-inc-logs'); await page.waitForTimeout(900);
      const lg = (await page.$('.rep-inclogs')) ? (await page.innerText('.modal, .rep-inclogs')).replace(/\s+/g, ' ') : '';
      ok('점검 건 화면의 [건 기록 보기]로 작업 일지 기록을 보고 골라 복사할 수 있음 (자동으로 넣지 않음)', /점검 중 이어 적은 줄/.test(lg) && (await page.$$('[data-cp]')).length >= 2 && (await page.$('#cp-all')) !== null, lg.slice(0, 200));
      await page.keyboard.press('Escape'); await page.waitForTimeout(300); const mc = await page.$('.rep-inclogs'); if (mc) { await page.click('[data-close]'); await page.waitForTimeout(300); }
    }
    await go(page, `#/incident/${info.incident}`);
    const ak2 = await page.$$eval('[data-ak]', (b) => b.map((x) => x.innerText.trim()));
    ok('장애 건의 [이어 적기] 분류는 전처럼 여섯 가지 (점검 분류 없음)', ak2.join(',') === '장애지원,작업지원,원격지원,부품교체,메일대응,기타', ak2);
    ok('장애 건 화면에 [문서] 칸과 [작업계획서 만들기]·[특별점검 보고서 만들기], 완료 처리는 전처럼 손으로', (await page.$('#in-docs [data-mkdoc="workplan"]')) !== null && (await page.$('#in-docs [data-mkdoc="special"]')) !== null && (await page.$('#in-close')) !== null && /붙은 문서가 없습니다/.test(await page.innerText('#in-docs')));
    await page.click('#in-docs [data-mkdoc="workplan"]'); await page.waitForTimeout(1500);
    const wzi = (await page.$('#wz-inc')) ? (await page.innerText('#wz-inc')).replace(/\s+/g, ' ') : '';
    ok('[작업계획서 만들기]를 누르면 고객을 다시 고르지 않고 2단계에서 시작, 어느 건에 붙는지 보임', (await page.evaluate(() => location.hash)) === '#/new' && /디스크 장애 접수/.test(wzi) && /장애지원/.test(wzi) && /문서 종류/.test(await text(page)), wzi);
    ok('문서 종류는 작업계획서, 작업 유형은 장애 건이라 장애 처리가 미리 골라져 있음', (await page.$('.opt.on[data-t="workplan"]')) !== null && (await page.$('.opt.on[data-s="incident"]')) !== null);
    await page.click('#wz-next'); await page.waitForTimeout(1200);
    const eqChecked = await page.$$eval('#wz input[type="checkbox"]:checked', (c) => c.length);
    ok('3단계에서 건의 장비가 미리 체크되어 있음', eqChecked >= 1 && /UIA/.test(await text(page)), eqChecked);
    await page.click('#wz-next'); await page.waitForTimeout(1200);
    await page.click('#wz-next'); await page.waitForFunction(() => /^#\/report\/\d+/.test(location.hash), null, { timeout: 20000 }).catch(() => {}); await page.waitForTimeout(1500);
    const hash3 = await page.evaluate(() => location.hash);
    const ri3 = (await page.$('#rep-inc')) ? (await page.innerText('#rep-inc')).replace(/\s+/g, ' ') : '';
    ok('만든 작업계획서가 그 장애 건에 붙어 있음 (연결 풀기 가능)', /^#\/report\/\d+/.test(hash3) && hash3 !== hash2 && /장애지원/.test(ri3) && /디스크 장애 접수/.test(ri3) && (await page.$('#rep-inc-x')) !== null, hash3 + ' · ' + ri3 + ' · ' + (await toasts(page)).join(' / '));
    await go(page, `#/incident/${info.incident}`);
    const di3 = (await page.innerText('#in-docs')).replace(/\s+/g, ' ');
    ok('장애 건의 [문서] 칸에 방금 만든 작업계획서가 보이고, 만든 사실이 진행 기록에 남음', /문서 1개/.test(di3) && /장애 처리 작업계획서/.test(di3) && /문서를 만들었습니다/.test(await text(page)), di3);
    await go(page, '#/wlnew');
    const k6 = await page.$$eval('[data-kind]', (b) => b.map((x) => ({ t: x.innerText.trim(), y: Math.round(x.getBoundingClientRect().top) })));
    const ki = await page.$$eval('[data-kindi]', (b) => b.map((x) => ({ t: x.innerText.trim(), y: Math.round(x.getBoundingClientRect().top) })));
    ok('기록 추가: 여섯 분류는 전처럼 한 줄, 그 아래 [점검] 줄에 정기점검·특별점검', k6.length === 6 && new Set(k6.map((k) => k.y)).size === 1 && ki.map((k) => k.t).join(',') === '정기점검,특별점검' && ki[0].y > k6[0].y, [k6, ki]);
    await page.fill('#wl-cq', '화면'); await page.waitForTimeout(400); const pk2 = await page.$('#wl-cres [data-pc]'); if (pk2) { await pk2.click(); await page.waitForTimeout(700); }
    await page.click('[data-kindi="regular"]'); await page.waitForTimeout(600);
    const ins = (await page.$('#wl-insp')) ? (await page.innerText('#wl-insp')).replace(/\s+/g, ' ') : '';
    ok('정기점검을 고르면 [점검 시작]으로 안내하고, 이미 시작한 점검은 골라 덧붙일 수 있음', /점검 시작/.test(ins) && (await page.$('#wl-goinsp:not([disabled])')) !== null && (await page.$$('#wl-insp [data-inc]')).length >= 1, ins);
    await page.fill('#wl-body', '건 없이 저장 시도'); await page.click('#wl-save'); await page.waitForTimeout(900);
    ok('점검을 고르지 않고 저장하면 막고 이유를 알려 줌', (await toasts(page)).join(' ').includes('시작하러 가기') && (await page.evaluate(() => location.hash)) === '#/wlnew', (await toasts(page)).join(' / '));
    await page.click('#wl-goinsp'); await page.waitForTimeout(1500);
    const wz2 = (await page.$('#wz-inc')) ? (await page.innerText('#wz-inc')).replace(/\s+/g, ' ') : '';
    ok('[정기점검 시작하러 가기]는 고른 고객을 들고 점검 시작 2단계로, 정기점검이 골라져 있음', (await page.evaluate(() => location.hash)) === '#/new' && /작업 일지에서 넘어왔습니다/.test(wz2) && (await page.$('.opt.on[data-t="regular"]')) !== null && /화면고객/.test(await text(page, 'body')), wz2);
    await go(page, '#/wlnew'); const dx = await page.$('#wl-drx'); if (dx) { await dx.click(); await page.waitForTimeout(300); }
    await go(page, '#/incidents');
    ok('지원 건 목록의 분류 거르기에 정기점검·특별점검', /정기점검 \d/.test(await text(page)) && /특별점검 \d/.test(await text(page)));
    await go(page, '#/overdue');
    ok('미해결 장애 및 작업의 분류에는 점검 분류가 없음', !/정기점검/.test(await text(page)) && !/특별점검/.test(await text(page)));

    section('장비 여러 대 고르기 2단계 (2026-12-10 "작업일지에도 장비 선택시 여러대를 선택가능하게")');
    await go(page, '#/wlnew'); { const dx2 = await page.$('#wl-drx'); if (dx2) { await dx2.click(); await page.waitForTimeout(300); } }
    await page.fill('#wl-cq', '화면'); await page.waitForTimeout(400); { const pk = await page.$('#wl-cres [data-pc]'); if (pk) { await pk.click(); await page.waitForTimeout(700); } }
    await page.click(`[data-eq="${info.equipment}"]`); await page.waitForTimeout(300); await page.click(`[data-eq="${info.equipment2}"]`); await page.waitForTimeout(300);
    const on2 = await page.$$eval('[data-eq].on', (b) => b.map((x) => x.innerText.trim()));
    ok('기록 추가: 장비를 누를 때마다 더 골라져 두 대가 함께 골라짐 ("2대 고름")', on2.join(',') === 'UIA,UIB' && /2대 고름/.test(await page.innerText('#wl-eqf')), on2);
    await page.click(`[data-eq="${info.equipment}"]`); await page.waitForTimeout(300);
    ok('고른 장비를 다시 누르면 그 장비만 빠짐', (await page.$$eval('[data-eq].on', (b) => b.map((x) => x.innerText.trim()))).join(',') === 'UIB');
    await page.click('[data-eq=""]'); await page.waitForTimeout(300);
    ok('[장비 없음]을 누르면 모두 빠짐', (await page.$$eval('[data-eq].on', (b) => b.map((x) => x.innerText.trim()))).join(',') === '장비 없음');
    await page.click(`[data-eq="${info.equipment2}"]`); await page.waitForTimeout(300); await page.click(`[data-eq="${info.equipment}"]`); await page.waitForTimeout(300);
    await page.click('[data-kind="fault"]'); await page.waitForTimeout(300); await page.fill('#wl-body', '두 대 동시 장애 (화면 시험)'); await page.click('#wl-save'); await page.waitForTimeout(1500);
    await go(page, '#/worklog');
    const rowM = await page.$$eval('tr', (t) => t.map((x) => x.innerText.replace(/\s+/g, ' ')).filter((x) => x.includes('두 대 동시 장애')));
    ok('저장한 기록이 [기록 조회]에 고른 장비 두 대와 함께 보임 (고른 순서)', rowM.length === 1 && /UIB, UIA/.test(rowM[0]), rowM);
    await go(page, '#/incidents');
    await page.click('a.inc-row:has-text("두 대 동시 장애")'); await page.waitForTimeout(1200);
    const hm = await page.evaluate(() => location.hash), eqs = (await page.innerText('#in-eqs')).replace(/\s+/g, ' ');
    ok('그 기록으로 생긴 지원 건 화면에 장비 두 대와 [장비 고치기]', /^#\/incident\/\d+/.test(hm) && /UIB/.test(eqs) && /UIA/.test(eqs) && /2대/.test(eqs) && (await page.$('#in-eqedit')) !== null, eqs);
    const aeq = await page.$$eval('[data-aeq]', (b) => b.map((x) => x.innerText.trim() + (x.classList.contains('on') ? '*' : '')));
    ok('[이어 적기]에서 이 기록의 장비를 고를 수 있고 기본은 건의 장비 모두', aeq.join(',') === 'UIB*,UIA*', aeq);
    await page.click(`[data-aeq="${info.equipment}"]`); await page.fill('#ia-body', 'UIB 만 조치'); await page.click('#ia-save'); await page.waitForTimeout(1200);
    ok('한 대만 골라 이어 적어도 건의 장비는 그대로 두 대, 다음 줄의 기본은 다시 모두', /UIB 만 조치/.test(await page.innerText('.inc-logs li')) && /2대/.test(await page.innerText('#in-eqs')) && (await page.$$('[data-aeq].on')).length === 2);
    await page.click('#in-eqedit'); await page.waitForTimeout(900);
    const cks = await page.$$eval('[data-ck="equipment_ids"]', (c) => c.map((x) => x.checked));
    ok('[장비 고치기] 창에 이 고객의 장비가 체크 상자로, 지금 장비가 체크되어 있음', cks.length === 2 && cks.every(Boolean), cks);
    await page.uncheck(`[data-ck="equipment_ids"][value="${info.equipment2}"]`); await page.click('#fm-save'); await page.waitForTimeout(1200);
    const eq1 = (await page.innerText('#in-eqs')).replace(/\s+/g, ' ');
    ok('장비를 한 대로 줄이면 건 화면에 바로 반영되고 이어 적기의 장비 고르기는 사라짐', /UIA/.test(eq1) && !/UIB/.test(eq1) && (await page.$('#ia-eqs')) === null, eq1);
    await page.click('#in-docs [data-mkdoc="workplan"]'); await page.waitForTimeout(1500); await page.click('#wz-next'); await page.waitForTimeout(1200);
    ok('건에서 문서를 만들면 건의 장비가 3단계에 미리 체크됨', (await page.$$eval('#wz input[type="checkbox"]:checked', (c) => c.length)) >= 1);

    section('휴대폰 폭(390)에서도 열림');
    const m = await newPage({ width: 390, height: 844 });
    for (const h of ['dashboard', 'wlnew', `incident/${info.incident}`, 'overdue', 'reports']) {
      const before = m.errs.length; await go(m.page, '#/' + h);
      const wide = await m.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      ok(`[${h}] 휴대폰 폭에서 오류 없고 옆으로 밀리지 않음`, m.errs.length === before && wide <= 2, m.errs.slice(before).join(' / ') || '넘침 ' + wide + 'px');
    }

    ok('시험 내내 스크립트 오류·서버 오류 없음', errs.length === 0 && m.errs.length === 0, errs.concat(m.errs).join(' / '));
  } catch (e) { fail++; console.log('  FAIL 시험이 중간에 멈춤: ' + e.message); }
  console.log(`\n${n} 개 중 ${n - fail} 개 통과` + (fail ? `, ${fail} 개 실패` : ''));
  await done(fail ? 1 : 0);
})();
