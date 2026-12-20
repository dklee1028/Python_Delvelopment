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
    ok('왼쪽 메뉴 순서: 대시보드, 작업 일지 5개(미해결 장애 및 작업 포함, 2026-12-10), 점검·보고서 2개, 고객·장비 5개(센터별 장비 배분, 2026-12-17), 관리 4개(사용 기록 모니터링, 2026-12-19 관리자만)', menu.join(',') === 'dashboard,wlnew,incidents,overdue,worklog,wlstats,new,reports,customers,sitesplit,logs,collect,templates,fwrules,users,settings,usage', menu.join(','));
    const groups = await page.$$eval('.ng-h', (h) => h.map((x) => x.innerText.trim()));
    ok('메뉴 대분류: 작업 일지 / 점검 · 보고서 / 고객 · 장비 / 관리', groups.join('|') === '작업 일지|점검 · 보고서|고객 · 장비|관리', groups.join('|'));

    section('설치 버튼 (2026-12-11 "안된다": 이미 설치한 PC 에서 눌러도 알림 한 줄뿐이던 것)');
    const ib = await page.evaluate(() => { const b = document.querySelector('#install-btn'); return { shown: getComputedStyle(b).display !== 'none', t: b.innerText.trim() }; });
    ok('브라우저가 설치 창을 띄울 수 없을 때(이미 설치 등) 버튼 이름이 "MRS 앱 열기 · 설치 안내"', ib.shown && ib.t === 'MRS 앱 열기 · 설치 안내', ib);
    await page.click('#install-btn'); await page.waitForTimeout(300);
    const ig = await page.evaluate(() => { const m = document.querySelector('.modal'); return m ? m.innerText.replace(/\s+/g, ' ') : ''; });
    ok('누르면 안내 창: 앱에서 열기 · 새 아이콘 받기(앱 업데이트 검토) · 지우고 다시 설치 · 처음 설치', /앱에서 열기/.test(ig) && /앱 업데이트 검토/.test(ig) && /MRS 제거/.test(ig) && /페이지를 앱으로 설치/.test(ig) && /지워도 없어지지 않습니다/.test(ig), ig.slice(0, 200));
    await page.click('.modal [data-close]'); await page.waitForTimeout(200);
    await page.evaluate(() => { const e = new Event('beforeinstallprompt'); e.prompt = () => { window.__prompted = true; }; e.userChoice = Promise.resolve({ outcome: 'accepted' }); window.dispatchEvent(e); }); await page.waitForTimeout(100);
    ok('설치할 수 있을 때는 버튼 이름이 "내 PC에 MRS 설치"', (await page.innerText('#install-btn')).trim() === '내 PC에 MRS 설치');
    await page.click('#install-btn'); await page.waitForTimeout(200);
    ok('누르면 바로 브라우저 설치 창을 띄우고, 설치 뒤에는 안내 버튼으로 바뀜', await page.evaluate(() => window.__prompted === true && document.querySelector('#install-btn').innerText.trim() === 'MRS 앱 열기 · 설치 안내' && !document.querySelector('.modal')));

    section('메인 화면의 프로그램 버전 (2026-12-11 "버전정보를 수정할때마다 갱신")');
    const vr = await page.evaluate(() => ({ line: (document.querySelector('#ver-line') || {}).innerText || '', date: (document.querySelector('#ver-date') || {}).innerText || '', shown: !!document.querySelector('#ver-date') && document.querySelector('#ver-date').getBoundingClientRect().height > 0 }));
    ok('왼쪽 아래에 MRS v주.부.수(2.0.0 부터, 2026-12-18) · 역할, 그 아래에 갱신 일시가 보임', /^MRS v[2-9]\d*\.\d+\.\d+ · /.test(vr.line.trim()) && /^갱신 \d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(vr.date.trim()) && vr.shown, vr);
    { const lp = await browser.newContext({ viewport: { width: 1200, height: 800 }, serviceWorkers: 'block' }); await lp.route(/^https?:\/\/(?!127\.0\.0\.1)/, (x) => x.abort()); const pg = await lp.newPage(); await pg.goto(info.base); await pg.waitForSelector('#lg-ver');
      ok('로그인 화면에도 같은 버전과 갱신 일시', /^MRS v[2-9]\d*\.\d+\.\d+ · 갱신 \d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test((await pg.innerText('#lg-ver')).trim()) && (await pg.innerText('#lg-ver')).includes(vr.line.trim().split(' · ')[0])); await lp.close(); }

    section('이름: Maintenance Report System (2026-12-11 "유지보수 리포트 시스템 이라면 달라야", "바꿔줘")');
    ok('창 제목과 왼쪽 위 이름이 Maintenance Report System', (await page.title()) === 'MRS · Maintenance Report System' && (await page.innerText('.brand')).replace(/\s+/g, ' ').trim() === 'MRS Maintenance Report System' && !/Management Report/.test(await page.content()), await page.innerText('.brand'));
    { const lp = await browser.newContext({ viewport: { width: 1200, height: 800 }, serviceWorkers: 'block' }); await lp.route(/^https?:\/\/(?!127\.0\.0\.1)/, (x) => x.abort()); const pg = await lp.newPage(); await pg.goto(info.base); await pg.waitForSelector('#login-form');
      ok('로그인 화면의 큰 이름도 Maintenance Report System', (await pg.innerText('#login-form h1')).trim() === 'Maintenance Report System'); await lp.close(); }

    section('샘플화면 디자인 (2026-12-18 "샘플화면으로 디자인 해줘", MRS 2.0.0)');
    { const sx = await page.evaluate(() => { const s = document.querySelector('.shell > .side'), t = document.querySelector('.shell > .top'); return { rail: Math.round(s.getBoundingClientRect().width), topH: Math.round(t.getBoundingClientRect().height), bg: getComputedStyle(s).backgroundColor, links: [...document.querySelectorAll('.top-links .tlk')].map((x) => x.id) }; });
      ok('왼쪽은 104px 회청색 메뉴 줄, 위는 72px 흰 띠 + 글자 메뉴(내 서명·비밀번호·로그아웃)', sx.rail === 104 && sx.topH === 72 && sx.bg === 'rgb(74, 85, 103)' && ['mysign-btn', 'pw-btn', 'logout-btn'].every((i) => sx.links.includes(i)), sx); }
    await go(page, '#/customers');
    { const sn = await page.$$eval('#subnav a[data-sr]', (a) => a.map((x) => x.dataset.sr + (x.classList.contains('on') ? '*' : '')));
      ok('본문 위에 같은 묶음의 하위 메뉴 탭 (고객 · 장비 5개, 지금 화면에 표시)', sn.join(',') === 'customers*,sitesplit,logs,collect,templates', sn); }
    await page.hover('.ng-h[data-g="관리"]'); await page.waitForTimeout(200);
    ok('메뉴 묶음에 마우스를 올리면 하위 메뉴가 옆으로 펼쳐짐', await page.evaluate(() => getComputedStyle(document.querySelector('.ng-h[data-g="관리"] + .ng-c')).display === 'block'));
    await page.click('.ng-h[data-g="관리"] + .ng-c a[data-r="users"]'); await go(page, '#/users');
    { const st = await page.evaluate(() => ({ d: getComputedStyle(document.querySelector('.ng-h[data-g="관리"] + .ng-c')).display, t: document.querySelector('#page-title').innerText }));
      ok('2026-12-18 "명령을 누르고 메뉴판 영역을 벗어나면 자동으로 없어지게": 하위 메뉴를 누르면 화면이 바뀌고 펼친 메뉴는 바로 닫힘', st.d === 'none' && st.t === '사용자 · 권한', st); }
    await page.mouse.move(700, 500); await page.waitForTimeout(150);
    ok('메뉴판을 벗어난 뒤에는 펼친 메뉴가 없고, 다시 올리면 또 펼쳐짐', await page.evaluate(() => getComputedStyle(document.querySelector('.ng-h[data-g="관리"] + .ng-c')).display === 'none') && await (async () => { await page.hover('.ng-h[data-g="관리"]'); await page.waitForTimeout(150); const d = await page.evaluate(() => getComputedStyle(document.querySelector('.ng-h[data-g="관리"] + .ng-c')).display); await page.mouse.move(700, 500); await page.waitForTimeout(150); return d === 'block'; })());
    ok('메뉴 묶음을 누르면 그 묶음 첫 화면으로 감 (작업 일지 → 기록 추가)', await page.evaluate(() => document.querySelector('.ng-h[data-g="작업 일지"]').getAttribute('href') === '#/wlnew'));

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

    section('파일·자료를 장비별로 보관함에 3단계 (2026-12-10 "파일이나 자료를 올릴때도 해당 장비 별로")');
    const shot3 = async (pg, name) => { if (process.env.UI_SHOTS) await pg.screenshot({ path: path.join(process.env.UI_SHOTS, name), fullPage: false }); };
    const PNG1 = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
    await go(page, '#/wlnew'); { const dx3 = await page.$('#wl-drx'); if (dx3) { await dx3.click(); await page.waitForTimeout(300); } }
    await page.fill('#wl-cq', '화면'); await page.waitForTimeout(400); { const pk = await page.$('#wl-cres [data-pc]'); if (pk) { await pk.click(); await page.waitForTimeout(700); } }
    await page.click(`[data-eq="${info.equipment}"]`); await page.waitForTimeout(300); await page.click(`[data-eq="${info.equipment2}"]`); await page.waitForTimeout(300);
    await page.click('[data-kind="fault"]'); await page.waitForTimeout(300); await page.fill('#wl-body', '붙임 장비별 (화면 시험)');
    await page.setInputFiles('#wl-ph', [{ name: 'UIA_수집로그.txt', mimeType: 'text/plain', buffer: Buffer.from('UIA::> version\nNetApp Release 9.13.1P10: Wed Jun 19 12:23:45 UTC 2024\n') }, { name: '작업결과.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4 test') }]);
    await page.waitForSelector('.wl-fes'); await page.waitForTimeout(300);
    const sel0 = await page.$$eval('[data-phe]', (s) => s.map((x) => x.value + '|' + [...x.options].map((o) => o.textContent.trim()).join('/')));
    ok('기록 추가: 붙일 파일마다 넣을 장비를 고르는 칸이 생기고, 기록에 고른 장비만 나옴 (두 대면 처음에는 지정 안 함)', sel0.length === 2 && sel0.every((x) => x.startsWith('|장비 지정 안 함 (기록에만)/UIA 보관함에 넣기/UIB 보관함에 넣기')), sel0);
    await page.selectOption('[data-phe="0"]', String(info.equipment)); await page.waitForTimeout(200);
    await shot3(page, '31_기록추가_파일마다_장비.png');
    await page.click(`[data-eq="${info.equipment2}"]`); await page.waitForTimeout(400);
    ok('기록의 장비를 한 대로 줄이면 아직 안 정한 파일은 그 장비로 맞춰지고, 고른 것은 그대로', (await page.$$eval('[data-phe]', (s) => s.map((x) => x.value))).join(',') === `${info.equipment},${info.equipment}`, await page.$$eval('[data-phe]', (s) => s.map((x) => x.value)));
    await page.selectOption('[data-phe="1"]', ''); await page.click(`[data-eq="${info.equipment2}"]`); await page.waitForTimeout(400);
    ok('일부러 [장비 지정 안 함]으로 둔 파일은 그대로 둠', (await page.$$eval('[data-phe]', (s) => s.map((x) => x.value))).join(',') === `${info.equipment},`);
    await page.selectOption('[data-phe="1"]', String(info.equipment2));
    await page.click('#wl-save'); await page.waitForTimeout(2200);
    const h3 = await page.evaluate(() => location.hash);
    const tags = await page.$$eval('.inc-logs .wl-feq', (t) => t.map((x) => x.innerText.trim()));
    ok('저장하면 지원 건 화면의 붙임에 들어간 장비 이름표가 붙음', /^#\/incident\/\d+/.test(h3) && tags.join(',') === 'UIA,UIB', [h3, tags]);
    await shot3(page, '32_지원건_붙임_장비_이름표.png');
    await page.click('.inc-logs .wl-fl'); await page.waitForSelector('#wl-pv-st');
    const st3 = (await page.innerText('#wl-pv-st')).replace(/\s+/g, ' ');
    ok('붙임을 열면 어느 장비 보관함에 있는지와 [장비 바꾸기]가 보이고, 지우기는 [기록에서 떼기]', /UIA 의 로그·데이터 보관함에 들어 있습니다/.test(st3) && /장비 바꾸기/.test(st3) && /기록에서 떼기/.test(await page.innerText('.wl-pv')), st3);
    await shot3(page, '33_붙임_보기_보관함_안내.png');
    await page.click('[data-pveq]'); await page.waitForSelector('#wl-pveq-s'); await page.selectOption('#wl-pveq-s', String(info.equipment2)); await page.click('#wl-pveq-ok'); await page.waitForTimeout(1500);
    ok('[장비 바꾸기]로 다른 장비로 옮기면 이름표가 바뀜', (await page.$$eval('.inc-logs .wl-feq', (t) => t.map((x) => x.innerText.trim()))).join(',') === 'UIB,UIB', await page.$$eval('.inc-logs .wl-feq', (t) => t.map((x) => x.innerText.trim())));
    // 이어 적기에서도
    await page.setInputFiles('#ia-ph', [{ name: '랙사진.png', mimeType: 'image/png', buffer: PNG1 }]); await page.waitForSelector('[data-afe]');
    const afe = await page.$eval('[data-afe]', (x) => [...x.options].map((o) => o.textContent.trim()).join('/'));
    ok('[이어 적기]에서 붙이는 파일도 장비를 고름 (이 기록의 장비 가운데)', /UIA 보관함에 넣기/.test(afe) && /UIB 보관함에 넣기/.test(afe), afe);
    await page.click(`[data-aeq="${info.equipment2}"]`); await page.waitForTimeout(700);
    ok('이 기록의 장비를 한 대로 줄이면 붙일 파일의 장비가 그 장비로 미리 골라짐', (await page.$eval('[data-afe]', (x) => x.value)) === String(info.equipment), await page.$eval('[data-afe]', (x) => x.value));
    await page.fill('#ia-body', '랙 사진 붙임'); await page.click('#ia-save'); await page.waitForTimeout(1800);
    ok('이어 적은 줄의 사진에도 장비 이름표', (await page.$$eval('.inc-logs li:first-child .wl-ph .wl-feq', (t) => t.map((x) => x.innerText.trim()))).join(',') === 'UIA');
    // 이미 적은 줄에 더 붙이기
    const [fc3] = await Promise.all([page.waitForEvent('filechooser'), page.click('.inc-logs li:first-child [data-phadd]')]);
    await fc3.setFiles([{ name: '메모.txt', mimeType: 'text/plain', buffer: Buffer.from('메모\n') }]); await page.waitForSelector('[data-pfe]');
    ok('이미 적은 줄에 [사진·파일 붙이기]를 해도 넣을 장비를 물음 (그 줄의 장비가 한 대면 미리 골라짐)', (await page.$eval('[data-pfe]', (x) => x.value)) === String(info.equipment));
    await shot3(page, '34_더_붙이기_장비_고르기.png');
    await page.selectOption('[data-pfe="0"]', ''); await page.click('#wl-pfe-ok'); await page.waitForTimeout(1500);
    const li1 = await page.$$eval('.inc-logs li:first-child .wl-fl', (t) => t.map((x) => x.innerText.replace(/\s+/g, ' ').trim()));
    ok('[장비 지정 안 함]으로 붙이면 예전처럼 기록에만 붙음 (이름표 없음)', li1.length === 1 && li1[0] === '메모.txt', li1);
    // 보관함
    await go(page, '#/logs/' + info.customer); await page.waitForTimeout(600);
    const lt3 = await text(page);
    ok('고객의 로그·데이터 보관함에 그 파일들이 장비별로 보이고 [작업 일지] 표시가 붙음', /UIA_수집로그\.txt/.test(lt3) && /작업결과\.pdf/.test(lt3) && (await page.$$('.chip.wl-src')).length >= 3, lt3.slice(0, 300));
    await shot3(page, '35_보관함_작업일지_표시.png');
    const href3 = await page.$eval('a.chip.wl-src', (a) => a.getAttribute('href'));
    ok('[작업 일지] 표시를 누르면 그 지원 건으로 감', href3 === h3, [href3, h3]);

    section('완료 보고서 4단계 (2026-12-10 "작업일지와 점검.보고서를 물 흐르듯 연계": 장애처리 보고서)');
    await go(page, h3); await page.waitForTimeout(600);
    const mk4 = (await page.$('#in-docs [data-mkdoc="done"]')) ? (await page.innerText('#in-docs [data-mkdoc="done"]')).trim() : '';
    ok('장애 건의 [문서] 칸에 [장애처리 보고서 만들기]가 있고, 작업계획서·특별점검 만들기는 그대로', /장애처리 보고서 만들기/.test(mk4) && (await page.$('#in-docs [data-mkdoc="workplan"]')) !== null && (await page.$('#in-docs [data-mkdoc="special"]')) !== null, mk4);
    await shot3(page, '41_지원건_완료보고서_만들기.png');
    await page.click('#in-docs [data-mkdoc="done"]'); await page.waitForTimeout(1500);
    const cards4 = await page.$$eval('[data-t]', (o) => o.map((x) => x.dataset.t + (x.classList.contains('on') ? '*' : '')));
    ok('점검 시작의 문서 종류에 [완료 보고서]가 있고 그것만 골라져 있음 (작업계획서는 안 골라짐), 유형은 장애 처리', cards4.includes('done*') && cards4.includes('workplan') && cards4.filter((c) => c.endsWith('*')).length === 1 && (await page.$('.opt.on[data-s="incident"]')) !== null, cards4);
    await shot3(page, '42_문서종류_완료보고서.png');
    await page.click('#wz-next'); await page.waitForTimeout(1200); await page.click('#wz-next'); await page.waitForTimeout(1200);
    const s4 = await text(page);
    ok('마지막 단계에 완료 보고 내용 칸이 나오고 제목 자리에 장애처리 보고서, 작업계획서의 원복 계획 칸은 없음', /완료 보고 내용/.test(s4) && /조치 경과/.test(s4) && !/원복/.test(s4) && /장애처리 보고서/.test(await page.$eval('#ti', (x) => x.placeholder)), s4.slice(0, 200));
    await page.click('#wz-next'); await page.waitForFunction(() => /^#\/report\/\d+/.test(location.hash), null, { timeout: 20000 }).catch(() => {}); await page.waitForTimeout(1500);
    const h4 = await page.evaluate(() => location.hash), tx4 = await text(page);
    ok('만든 장애처리 보고서가 그 건에 붙어 있고, 저장 버튼 이름이 [완료 보고 내용 저장]', /^#\/report\/\d+/.test(h4) && /장애처리 보고서/.test(tx4) && (await page.$('#rep-inc')) !== null && (await page.innerText('#plan-save')).trim() === '완료 보고 내용 저장', h4 + ' · ' + (await toasts(page)).join(' / '));
    ok('처음에는 조치 경과가 비어 있음 (작업 일지 기록이 자동으로 들어가지 않음)', (await page.$$('#planbox [data-s]')).length === 0);
    await page.click('#dn-imp'); await page.waitForSelector('#dn-imp-ok');
    const il4 = await page.$$eval('[data-il]', (c) => c.map((x) => x.checked));
    ok('[지원 건 기록에서 가져오기] 창에 그 건의 기록이 체크 상자로 나오고 처음에는 아무것도 골라져 있지 않음', il4.length >= 2 && il4.every((x) => !x), il4);
    await page.waitForTimeout(500); await shot3(page, '43_기록에서_골라_가져오기.png');
    await page.check('[data-il="0"]'); await page.click('#dn-imp-ok'); await page.waitForTimeout(500);
    const row4 = await page.$$eval('#planbox [data-s="0"]', (i) => i.map((x) => x.value));
    ok('고른 한 줄만 조치 경과에 들어옴 (일시·내용·작업자), 고친 뒤 저장할 수 있음', (await page.$$('#planbox [data-s]')).length === 5 && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(row4[0]) && row4[1] === '붙임 장비별 (화면 시험)' && row4[3] !== '', row4);
    await page.fill('#planbox [data-s="0"][data-k="activity"]', '디스크 교체 완료'); await page.click('#add-part'); await page.fill('#planbox [data-pt="0"][data-k="name"]', '디스크'); await page.fill('#planbox [data-pt="0"][data-k="pn"]', 'X336A-R6');
    await page.fill('#planbox [data-p="result"]', '교체 후 재구성 완료');
    await shot3(page, '44_완료보고_내용_편집.png');
    await page.click('#plan-save'); await page.waitForTimeout(1500);
    await go(page, h4); await page.waitForTimeout(800);
    ok('저장한 내용이 다시 열어도 그대로', (await page.$eval('#planbox [data-s="0"][data-k="activity"]', (x) => x.value)) === '디스크 교체 완료' && (await page.$eval('#planbox [data-pt="0"][data-k="pn"]', (x) => x.value)) === 'X336A-R6' && (await page.$eval('#planbox [data-p="result"]', (x) => x.value)) === '교체 후 재구성 완료');
    await go(page, h3); await page.waitForTimeout(600);
    const di4 = (await page.innerText('#in-docs')).replace(/\s+/g, ' ');
    ok('지원 건의 [문서] 칸에 장애처리 보고서로 보이고, 이미 만들었으니 건의 기록 본문은 바뀌지 않음', /장애처리 보고서/.test(di4) && /붙임 장비별 \(화면 시험\)/.test(await text(page)), di4);
    await go(page, '#/reports'); await page.waitForTimeout(800);
    ok('보고서 목록에도 완료 보고서로 구분되어 보임', /완료 보고서|장애처리 보고서/.test(await text(page)));
    await shot3(page, '45_보고서_목록.png');

    section('점검 시작에 넘겨받은 장비만 (2026-12-10 "선택하지도 않은 장비가 장비.로그 단계에 가보면 예전 선택한것이 보인다")');
    const toInsp = async (eqIds) => {
      await page.evaluate(() => localStorage.removeItem('mrs-wl-draft')); await go(page, '#/wlnew');
      await page.fill('#wl-cq', '화면'); await page.waitForTimeout(400); const pk = await page.$('#wl-cres [data-pc]'); if (pk) { await pk.click(); await page.waitForTimeout(700); }
      for (const id of eqIds) { await page.click(`[data-eq="${id}"]`); await page.waitForTimeout(250); }
      await page.click('[data-kindi="regular"]'); await page.waitForTimeout(500); await page.click('#wl-goinsp'); await page.waitForTimeout(1500); await page.click('#wz-next'); await page.waitForTimeout(1500);
      return { boxes: await page.$$eval('[data-box]', (b) => b.map((x) => +x.dataset.box)), on: await page.$$eval('[data-e]:checked', (c) => c.map((x) => +x.dataset.e)), logs: (await page.$$('[data-l]')).length };
    };
    const curLog = await page.evaluate(async (a) => { const fd = new FormData(); fd.append('files[]', new File(['UIB::> version\nNetApp Release 9.13.1P10: Wed Jun 19 12:23:45 UTC 2024\n'], 'UIB_이번점검.txt', { type: 'text/plain' })); fd.append('equipment_id', a.eq2); try { await api(`customers/${a.c}/logs`, { method: 'POST', form: fd }); return 'ok'; } catch (e) { return e.message; } }, { c: info.customer, eq2: info.equipment2 });
    const g1 = await toInsp([info.equipment]);
    ok('장비 한 대만 골라 넘어가면 장비·로그 단계에 그 장비 칸만 보이고 그 장비만 체크됨 (최근 로그가 있는 다른 장비가 끼지 않음)', g1.boxes.join(',') === String(info.equipment) && g1.on.join(',') === String(info.equipment), [g1, curLog]);
    const more5 = (await page.$('#wz-eqall')) ? (await page.innerText('.wz-eqmore')).replace(/\s+/g, ' ') : '';
    ok('아래에 [고르지 않은 장비 1대도 보기]가 있고, 작업 일지에서 고른 장비만 보인다고 알려 줌', /고르지 않은 장비 1대도 보기/.test(more5) && /작업 일지에서 고른 장비만/.test(more5), more5);
    await shot3(page, '51_넘겨받은_장비만.png');
    await page.click('#wz-eqall'); await page.waitForTimeout(1200);
    const g2 = { boxes: await page.$$eval('[data-box]', (b) => b.length), on: await page.$$eval('[data-e]:checked', (c) => c.map((x) => +x.dataset.e)) };
    ok('펼치면 다른 장비도 보이지만 체크는 안 되어 있고, 직접 체크하면 더해짐', g2.boxes === 2 && g2.on.join(',') === String(info.equipment), g2);
    await page.check(`[data-e="${info.equipment2}"]`); await page.click('#wz-eqall'); await page.waitForTimeout(1200);
    ok('더 고른 뒤 다시 접으면 고른 두 대가 모두 보임', (await page.$$('[data-box]')).length === 2 && (await page.$$('[data-e]:checked')).length === 2);
    const g3 = await toInsp([]);
    ok('장비를 고르지 않고 넘어가면 장비가 모두 보이고 아무것도 체크되어 있지 않음 (예전 로그로 미리 체크하지 않음)', g3.boxes.length === 2 && g3.on.length === 0 && (await page.$('#wz-eqall')) === null, g3);
    await go(page, '#/new/' + info.customer); await page.waitForTimeout(1200); await page.click('#wz-next'); await page.waitForTimeout(1500);
    { // 2026-12-15 "드레그 해서 올리면 올라갔다는 느낌", "드레그 해서 올리라는 창도 너무 강한 느낌… 간단하게"
      const dz = await page.evaluate(() => { const d = document.querySelector('.drop[data-drop]'); if (!d) return null; const c = getComputedStyle(d); return { calm: d.classList.contains('calm'), bw: c.borderTopWidth, h: Math.round(d.getBoundingClientRect().height), bold: !!d.querySelector('b'), t: d.innerText.trim() }; });
      ok('점검 시작 장비 칸의 끌어놓기 칸: 한 줄·얇은 점선·굵은 글씨 없음', dz && dz.calm && dz.bw === '1px' && dz.h <= 48 && !dz.bold && /끌어 놓거나/.test(dz.t), dz);
      const eid = await page.$eval('.drop[data-drop]', (d) => d.dataset.drop);
      await page.setInputFiles(`.drop[data-drop="${eid}"] input[type=file]`, [{ name: 'UIDROP_올림확인.txt', mimeType: 'text/plain', buffer: Buffer.from('UIA::> version\nNetApp Release 9.13.1P10: Wed Jun 19 12:23:45 UTC 2024\n# drop-test ' + Date.now() + '\n') }]); // 내용이 같은 파일이 있으면 '이미 있는 파일' 창이 뜨므로 내용을 다르게
      await page.waitForSelector('.up-done', { timeout: 15000 }).catch(() => {});
      const up = await page.evaluate(() => ({ done: (document.querySelector(`.up-done`) || {}).innerText || '', row: [...document.querySelectorAll('.file-row.just-up')].map((x) => x.innerText.replace(/\s+/g, ' ')) }));
      ok('파일을 올리면 장비 칸에 "✓ 1개 파일 올림 완료"와, 이번 점검 로그 줄에 "✓ 방금 올림" 이 잠깐 보임', /1개 파일 올림 완료/.test(up.done) && up.row.some((t) => /UIDROP_올림확인\.txt/.test(t) && /방금 올림/.test(t)), up);
      await shot3(page, '95_로그올림_완료표시.png').catch(() => {});
    }
    ok('[점검 시작]을 직접 열었을 때는 전처럼 최근 이번 점검 로그가 있는 장비가 미리 체크됨', (await page.$$eval('[data-e]:checked', (c) => c.map((x) => +x.dataset.e))).includes(info.equipment2), [curLog, await page.$$eval('[data-e]:checked', (c) => c.map((x) => +x.dataset.e))]);

    section('사이트별 이력 · 컴팩트 보기 · 한 번에 고르기 (2026-12-10 "사이트별로도 이력이 남아야", "컴팩트하게 보여지게 하고 펼치기를 적극적으로", "전체선택 버튼", "세로 넓이 절반")');
    const mk = await page.evaluate(async () => {
      const c = await api('customers', { method: 'POST', body: { name: '묶음고객' } });
      const sa = await api(`customers/${c.id}/sites`, { method: 'POST', body: { name: '서울센터' } }), sb = await api(`customers/${c.id}/sites`, { method: 'POST', body: { name: '부산센터' } });
      const eq = {}; for (const [n, s] of [['SEL1', sa.id], ['SEL2', sa.id], ['SEL3', sa.id], ['PUS1', sb.id], ['PUS2', sb.id]]) { const e = await api(`customers/${c.id}/equipment`, { method: 'POST', body: { name: n, vendor: 'NetApp', model: 'FAS2720' } }); await api('equipment/' + e.id, { method: 'PUT', body: { name: n, vendor: 'NetApp', model: 'FAS2720', site_id: s } }); eq[n] = e.id; }
      return { c: c.id, sa: sa.id, sb: sb.id, eq };
    });
    await page.evaluate(() => localStorage.removeItem('mrs-wl-draft')); await go(page, '#/wlnew');
    await page.fill('#wl-cq', '묶음'); await page.waitForTimeout(400); await page.click('#wl-cres [data-pc]'); await page.waitForTimeout(800);
    const bar = (await page.innerText('.wl-eqbar')).replace(/\s+/g, ' ');
    ok('기록 추가의 장비 칸에 [전체 선택]과 사이트별 [모두] 단추가 있음', /전체 선택 5대/.test(bar) && /서울센터 모두 3대/.test(bar) && /부산센터 모두 2대/.test(bar) && (await page.$('#wl-eqnone')) === null, bar);
    const rh = await page.$$eval('.wl-eqlist button', (b) => b.map((x) => Math.round(x.getBoundingClientRect().height)));
    ok('장비 목록의 한 줄 높이가 절반으로 줄어듦 (44 → 30 이하)', rh.length === 6 && Math.max(...rh) <= 30, rh);
    ok('정기점검·특별점검 단추 앞에 "점검" 이름표가 없음', (await page.$$eval('.wl-kinds2 > span', (s) => s.map((x) => x.innerText.trim()))).every((x) => x !== '점검') && (await page.$$('[data-kindi]')).length === 2);
    await page.click(`[data-eqsite="${mk.sa}"]`); await page.waitForTimeout(400);
    ok('[서울센터 모두]를 누르면 서울 장비 세 대가 골라지고 고른 수가 보임', (await page.$$('[data-eq].on')).length === 3 && /3대 고름/.test(await page.innerText('#wl-eqf')), await page.innerText('#wl-eqf'));
    ok('장비를 골라 사이트가 따라와도 다른 사이트의 장비가 그대로 보여 이어서 고를 수 있음', (await page.$$('[data-eq]')).length === 6 && (await page.$$('[data-eqsite]')).length === 2);
    await page.click('#wl-eqnone'); await page.waitForTimeout(400);
    await page.click('#wl-eqall'); await page.waitForTimeout(400);
    ok('[전체 선택]을 누르면 다섯 대가 모두 골라지고 [선택 해제]가 생김', (await page.$$('[data-eq].on')).length === 5 && (await page.$('#wl-eqnone')) !== null);
    await shot3(page, '61_장비_한번에_고르기.png');
    await page.click('#wl-eqnone'); await page.waitForTimeout(400);
    ok('[선택 해제]를 누르면 모두 빠짐', (await page.$$('[data-eq].on')).length === 1 && (await page.$eval('[data-eq].on', (b) => b.dataset.eq)) === '');
    await page.click(`[data-eq="${mk.eq.SEL1}"]`); await page.waitForTimeout(300); await page.click(`[data-eq="${mk.eq.PUS1}"]`); await page.waitForTimeout(300);
    await page.click('[data-kind="work"]'); await page.waitForTimeout(400); await page.fill('#wl-body', '두 사이트 작업 첫 줄\n둘째 줄 자세한 내용');
    const att = (await page.$('#wl-eqatt')) ? (await page.innerText('#wl-eqatt')).replace(/\s+/g, ' ') : '';
    ok('장비를 두 대 고르면 장비마다 따로 붙이는 칸이 생김 (점검이 아닌 분류)', /SEL1/.test(att) && /PUS1/.test(att) && (await page.$$('[data-pheq]')).length === 2 && /SEL1에 붙이기/.test(att), att);
    await page.setInputFiles(`[data-pheq="${mk.eq.PUS1}"]`, [{ name: 'PUS1_작업로그.txt', mimeType: 'text/plain', buffer: Buffer.from('PUS1::> version\nNetApp Release 9.13.1P10: Wed Jun 19 12:23:45 UTC 2024\n') }]); await page.waitForTimeout(700);
    await page.setInputFiles(`[data-pheq="${mk.eq.SEL1}"]`, [{ name: 'SEL1_랙.png', mimeType: 'image/png', buffer: PNG1 }]); await page.waitForTimeout(700);
    const phe6 = await page.$$eval('[data-phe]', (s) => s.map((x) => x.value));
    ok('장비 칸에서 붙인 파일은 그 장비로 정해짐', phe6.join(',') === `${mk.eq.PUS1},${mk.eq.SEL1}` && /1개 · PUS1_작업로그\.txt/.test(await page.innerText('#wl-eqatt')), phe6);
    await shot3(page, '62_장비별_붙임_칸.png');
    await page.click('#wl-save'); await page.waitForTimeout(2500);
    const tags6 = await page.$$eval('.inc-logs .wl-feq', (t) => t.map((x) => x.innerText.trim()));
    ok('저장하면 파일이 저마다 그 장비의 보관함으로 들어감 (이름표 PUS1, SEL1)', tags6.slice().sort().join(',') === 'PUS1,SEL1', tags6);
    await page.evaluate((m) => { S.wlF = { customer_id: m.c }; S.wlOpen = new Set(); S.wlFold = new Set(); }, mk); await go(page, '#/worklog'); await page.waitForTimeout(800);
    const r6 = await page.$$eval('tr.wl-row', (t) => t.map((x) => x.innerText.replace(/\s+/g, ' ')));
    ok('기록 조회는 한 줄 요약: 본문 첫 줄만, 사이트 두 곳, 붙임 수가 보이고 둘째 줄은 안 보임', r6.length === 1 && /두 사이트 작업 첫 줄/.test(r6[0]) && !/둘째 줄 자세한/.test(r6[0]) && /서울센터, 부산센터/.test(r6[0]) && /SEL1, PUS1/.test(r6[0]) && (await page.$$('tr.wl-det')).length === 0, r6);
    await shot3(page, '63_기록조회_한줄_요약.png');
    await page.click('tr.wl-row td[data-l="내용"]'); await page.waitForTimeout(400);
    const d6 = (await page.$('tr.wl-det')) ? (await page.innerText('tr.wl-det')).replace(/\s+/g, ' ') : '';
    ok('줄을 누르면 그 자리에서 펼쳐져 본문 전체·사이트·장비·붙임·수정 단추가 나옴', /둘째 줄 자세한 내용/.test(d6) && /서울센터, 부산센터/.test(d6) && /SEL1/.test(d6) && /PUS1_작업로그\.txt/.test(d6) && /수정/.test(d6) && /지원 건 보기/.test(d6) && (await page.$eval('tr.wl-row', (x) => x.getAttribute('aria-expanded'))) === 'true', d6);
    await shot3(page, '64_기록조회_펼침.png');
    await go(page, '#/dashboard'); await go(page, '#/worklog'); await page.waitForTimeout(700);
    ok('다른 화면에 갔다 와도 펼친 줄이 그대로', (await page.$$('tr.wl-det')).length === 1);
    await page.click('#wf-fold'); await page.waitForTimeout(300);
    ok('[모두 접기]와 [모두 펼치기]', (await page.$$('tr.wl-det')).length === 0 && (await page.click('#wf-open'), await page.waitForTimeout(300), (await page.$$('tr.wl-det')).length === 1));
    await page.click('#wf-fold'); await page.waitForTimeout(300);
    await page.selectOption('#wf-s', String(mk.sb)); await page.waitForTimeout(900);
    ok('사이트로 찾기: 부산센터를 골라도 두 사이트에 걸친 그 기록이 나옴', (await page.$$('tr.wl-row')).length === 1 && /두 사이트 작업/.test(await page.innerText('tr.wl-row')));
    await page.selectOption('#wf-s', ''); await page.waitForTimeout(900);
    await page.click('[data-grp="site"]'); await page.waitForTimeout(900);
    const g6 = await page.$$eval('tr.wl-g1, tr.wl-g2', (t) => t.map((x) => x.innerText.replace(/\s+/g, ' ').trim()));
    ok('[고객 · 사이트로 묶기]: 고객 아래 서울센터·부산센터 묶음이 생기고 걸친 기록은 두 곳 모두에 보임', g6.length === 3 && /묶음고객 1건/.test(g6[0]) && /서울센터 1건/.test(g6.join('|')) && /부산센터 1건/.test(g6.join('|')) && (await page.$$('tr.wl-row')).length === 2, g6);
    await shot3(page, '65_기록조회_사이트로_묶기.png');
    await page.click('tr.wl-g2'); await page.waitForTimeout(300);
    ok('묶음 머리를 누르면 그 묶음이 접힘', (await page.$$('tr.wl-row')).length === 1);
    await page.click('tr.wl-g2'); await page.waitForTimeout(300); await page.click('[data-grp=""]'); await page.waitForTimeout(700);
    await page.evaluate((m) => { S.wlSF = { pre: 'year', from: new Date().getFullYear() + '-01-01', to: new Date().toLocaleDateString('sv-SE') /* 한국 날짜 (UTC 날짜를 쓰면 한국 아침 9시 전에 오늘 기록이 빠짐) */, customer_id: m.c, user_id: '' }; S.wlTree = new Set(); localStorage.removeItem('mrs-wl-sec'); }, mk);
    await go(page, '#/wlstats'); await page.waitForTimeout(900);
    const tr6 = async () => page.$$eval('.wl-tree tbody tr', (t) => t.map((x) => x.className + ':' + x.cells[0].innerText.replace(/\s+/g, ' ').trim() + ':' + x.cells[x.cells.length - 1].innerText.trim()));
    const t0 = await tr6();
    ok('통계: 처음에는 고객 한 줄만 (컴팩트), 긴 표 셋은 접혀 있음', t0.length === 1 && /^wl-tr1:.*묶음고객 사이트 2곳:1$/.test(t0[0]) && (await page.$$('details.wl-sec')).length === 3 && (await page.$$('details.wl-sec[open]')).length === 0, t0);
    await shot3(page, '66_통계_접힌_모습.png');
    await page.click(`[data-tk="c${mk.c}"]`); await page.waitForTimeout(700);
    const t1 = await tr6();
    ok('고객을 펼치면 사이트별 줄이 나옴 (서울 1, 부산 1: 걸친 기록은 사이트마다 한 번)', t1.length === 3 && t1.some((x) => /^wl-tr2:.*서울센터 장비 1대:1$/.test(x)) && t1.some((x) => /^wl-tr2:.*부산센터 장비 1대:1$/.test(x)), t1);
    await page.click(`[data-tk="s${mk.sa}"]`); await page.waitForTimeout(700);
    const t2 = await tr6();
    ok('사이트를 펼치면 그 사이트의 장비별 줄이 나옴', t2.length === 4 && t2.some((x) => /^wl-tr3:.*SEL1/.test(x)), t2);
    await shot3(page, '67_통계_고객_사이트_장비.png');
    await page.click('#ws-tfold'); await page.waitForTimeout(600); const tf = (await tr6()).length; await page.click('#ws-topen'); await page.waitForTimeout(600);
    ok('[모두 접기]·[모두 펼치기]', tf === 1 && (await tr6()).length === 5);
    await page.click('details.wl-sec[data-sec="users"] > summary'); await page.waitForTimeout(300); await go(page, '#/dashboard'); await go(page, '#/wlstats'); await page.waitForTimeout(800);
    ok('펼친 칸(엔지니어별)과 펼친 고객·사이트는 다시 와도 그대로', (await page.$('details.wl-sec[data-sec="users"][open]')) !== null && (await page.$$('details.wl-sec[open]')).length === 1 && (await tr6()).length === 5);
    await page.click(`[data-ss="${mk.sb}"]`); await page.waitForTimeout(900);
    ok('사이트 이름을 누르면 그 사이트의 기록 조회로 감', (await page.evaluate(() => location.hash)) === '#/worklog' && (await page.$eval('#wf-s', (x) => x.value)) === String(mk.sb) && (await page.$$('tr.wl-row')).length === 1);
    await page.evaluate(async (m) => { const c = await api('customers/' + m.c); historyDialog(c, { siteId: m.sa }); }, mk); await page.waitForSelector('[data-ht="wl"]');
    ok('사이트 창에 [점검 이력]과 [지원 이력]이 나란히 있고 처음은 점검 이력', (await page.$('[data-ht="hx"].on')) !== null && (await page.$$('[data-ht]')).length === 2);
    await page.click('[data-ht="wl"]'); await page.waitForSelector('.hx-wl');
    const hw = (await page.innerText('#hx-body')).replace(/\s+/g, ' ');
    ok('[지원 이력]에 그 사이트의 작업 일지 기록이 보이고 내부용이라고 알려 줌, 과거 이력 넣기 단추는 숨음', /기록 1건/.test(hw) && /두 사이트 작업 첫 줄/.test(hw) && /내부용/.test(hw) && (await page.$eval('#hx-add', (b) => b.hidden)), hw);
    await shot3(page, '68_사이트_지원_이력.png');
    await page.click('#hx-wlall'); await page.waitForTimeout(900);
    ok('[기록 조회에서 모두 보기]는 그 사이트 조건으로 기록 조회를 엶', (await page.evaluate(() => location.hash)) === '#/worklog' && (await page.$eval('#wf-s', (x) => x.value)) === String(mk.sa));

    section('지원 건 목록을 사이트로 찾기 (2026-12-10 "사이트로 찾는 칸을 넣어줘")');
    await page.evaluate(() => { S.incTab = 'open'; S.incKind = ''; S.incEq = null; S.incUnread = false; S.incC = ''; S.incSite = ''; S.incCs = null; }); await go(page, '#/incidents'); await page.waitForTimeout(800);
    const n0 = (await page.$$('a.inc-row')).length;
    ok('지원 건 목록에 [고객] 고르는 칸이 있고, 고객을 고르기 전에는 사이트 칸 대신 안내가 보임', (await page.$('#inc-c')) !== null && (await page.$('#inc-s')) === null && /고객을 고르면 사이트로도/.test(await page.innerText('.inc-find')) && n0 >= 2, n0);
    await page.selectOption('#inc-c', String(mk.c)); await page.waitForTimeout(900);
    const so = await page.$$eval('#inc-s option', (o) => o.map((x) => x.textContent.trim()));
    ok('고객을 고르면 그 고객의 건만 남고 [사이트] 칸이 생김', so.join(',') === '전체,서울센터,부산센터' && (await page.$$('a.inc-row')).length === 1 && /두 사이트 작업 첫 줄/.test(await page.innerText('a.inc-row')), so);
    ok('목록의 한 줄에 사이트 두 곳이 모두 적힘', /서울센터, 부산센터/.test(await page.innerText('a.inc-row')), await page.innerText('a.inc-row'));
    await page.selectOption('#inc-s', String(mk.sb)); await page.waitForTimeout(900);
    ok('부산센터를 골라도 두 사이트에 걸친 건이 나오고 안내가 보임', (await page.$$('a.inc-row')).length === 1 && /두 사이트 모두에서 보입니다/.test(await text(page)) && /진행 중 1/.test(await page.innerText('[data-it="open"]')));
    await shot3(page, '71_지원건_사이트로_찾기.png');
    await go(page, '#/dashboard'); await go(page, '#/incidents'); await page.waitForTimeout(800);
    ok('다른 화면에 갔다 와도 고른 고객과 사이트가 그대로', (await page.$eval('#inc-c', (x) => x.value)) === String(mk.c) && (await page.$eval('#inc-s', (x) => x.value)) === String(mk.sb));
    await page.click('#inc-fx'); await page.waitForTimeout(900);
    ok('[조건 지우기]를 누르면 전체 목록으로 돌아감', (await page.$$('a.inc-row')).length === n0 && (await page.$eval('#inc-c', (x) => x.value)) === '' && (await page.$('#inc-s')) === null);

    section('깜빡임 없이 바뀜 (2026-12-10 "화면 선택시마다 화면이 깜빡인다", "깜빡임은 전체적인 현상같다")');
    await go(page, '#/dashboard'); await page.waitForTimeout(600);
    const flick = await page.evaluate(async () => {
      const seen = { skeleton: false, empty: false }; const tick = () => { const v = document.querySelector('#view'); if (v.querySelector('.skeleton')) seen.skeleton = true; if (!v.children.length) seen.empty = true; };
      const mo = new MutationObserver(tick); mo.observe(document.querySelector('.shell') || document.body, { childList: true, subtree: true });
      for (const h of ['#/worklog', '#/incidents', '#/overdue', '#/wlstats', '#/logs', '#/reports', '#/customers', '#/wlnew']) { location.hash = h; for (let i = 0; i < 40; i++) { tick(); await new Promise((r) => setTimeout(r, 25)); } }
      mo.disconnect(); return seen;
    });
    ok('화면을 옮길 때 빈 틀(회색 줄)이나 빈 화면이 끼어들지 않음 (여덟 화면)', flick.skeleton === false && flick.empty === false, flick);
    await page.waitForTimeout(700);
    ok('옮긴 뒤 화면은 눌리는 상태로 돌아오고 움직임 표시가 남지 않음', await page.evaluate(() => { const v = document.querySelector('#view'); return !v.classList.contains('stale') && !v.classList.contains('enter') && v.dataset.r === 'wlnew'; }));
    await page.fill('#wl-cq', '묶음'); await page.waitForTimeout(400); await page.click('#wl-cres [data-pc]'); await page.waitForTimeout(800);
    const anim = async () => page.evaluate(() => [...document.querySelectorAll('#view > .card, #view > .grid > *')].map((c) => getComputedStyle(c).animationName).filter((x) => x !== 'none'));
    await page.click('[data-kind="work"]'); const a1 = await anim(); await page.waitForTimeout(300); await page.click('[data-kind="fault"]'); const a2 = await anim();
    ok('기록 추가에서 분류를 골라도 카드가 다시 떠오르지 않음', a1.length === 0 && a2.length === 0, a1.concat(a2));
    await go(page, '#/worklog'); await page.waitForTimeout(600);
    await page.evaluate(() => { route(); }); await page.waitForTimeout(60); const a3 = await page.evaluate(() => ({ sk: !!document.querySelector('#view .skeleton'), n: document.querySelector('#view').children.length })); await page.waitForTimeout(700); const a4 = await anim();
    ok('같은 화면을 다시 그릴 때(저장 뒤 새로 고침 등)도 빈 틀·떠오름 없음', a3.sk === false && a3.n > 0 && a4.length === 0 && !(await page.evaluate(() => document.querySelector('#view').classList.contains('enter'))), [a3, a4]);

    section('분류 버튼 크기와 옅은 색 (2026-12-10 "크기가 다르다 똑같이 해주고 버튼에 옅은 색감을")');
    await page.evaluate(() => localStorage.removeItem('mrs-wl-draft')); await go(page, '#/wlnew'); await page.waitForTimeout(500);
    const kb = await page.$$eval('[data-kind], [data-kindi]', (b) => b.map((x) => { const r = x.getBoundingClientRect(), s = getComputedStyle(x); return { k: x.dataset.kind || x.dataset.kindi, w: Math.round(r.width), h: Math.round(r.height), bg: s.backgroundColor, on: x.classList.contains('on') }; }));
    ok('장애지원~기타 여섯 개와 정기점검·특별점검 버튼의 가로·세로가 같음', kb.length === 8 && new Set(kb.map((x) => x.w)).size === 1 && new Set(kb.map((x) => x.h)).size === 1, kb.map((x) => `${x.k}:${x.w}x${x.h}`).join(' '));
    const off = kb.filter((x) => !x.on);
    ok('고르지 않은 버튼은 모두 같은 옅은 회색 (2026-12-10 "옅은 회색으로 하고 선택되면 진하게")', off.length >= 7 && new Set(off.map((x) => x.bg)).size === 1 && /rgba\(110, 120, 135/.test(off[0].bg), off.map((x) => x.bg));
    await page.click('[data-kindi="special"]'); await page.waitForTimeout(300); await page.click('[data-kind="part"]'); await page.waitForTimeout(300);
    const onb = await page.$$eval('[data-kind], [data-kindi]', (b) => b.filter((x) => x.classList.contains('on')).map((x) => { const s = getComputedStyle(x); return { k: x.dataset.kind || x.dataset.kindi, bg: s.backgroundColor, c: s.color }; }));
    ok('고른 버튼 하나만 진한 남색 바탕에 흰 글자', onb.length === 1 && onb[0].k === 'part' && !/rgba\(110, 120, 135/.test(onb[0].bg) && onb[0].c === 'rgb(255, 255, 255)', onb);
    await shot3(page, '81_분류_버튼_크기와_색.png');

    section('점검 시작: 이번 점검에서 빼기 (2026-12-10 "화면에서의 선택만을 제거… 장비등록을 제거하면 안된다")');
    await page.evaluate((m) => { S.wzPre = { customer_id: m.c, type: 'regular', eq: [m.eq.SEL1, m.eq.SEL2], from: 'wlnew' }; }, mk); await go(page, '#/new'); await page.waitForTimeout(900);
    await page.click('#wz-next'); await page.waitForTimeout(1500);
    ok('장비 칸에 [이번 점검에서 빼기]가 있고 [삭제]는 없음', (await page.$(`[data-wrm="${mk.eq.SEL1}"]`)) !== null && /이번 점검에서 빼기/.test(await page.innerText(`[data-wrm="${mk.eq.SEL1}"]`)) && !/🗑 삭제/.test(await text(page)));
    await page.click(`[data-wrm="${mk.eq.SEL1}"]`); await page.waitForTimeout(700);
    const afterRm = await page.evaluate(async (m) => { const c = await api('customers/' + m.c + '?disposed=1'); const e = c.equipment.find((x) => x.id === m.eq.SEL1); return { there: !!e, disposed: !!(e && e.disposed), n: c.equipment.length }; }, mk);
    ok('빼면 화면에서만 사라지고 다른 장비의 체크는 그대로', (await page.$(`[data-e="${mk.eq.SEL1}"]`)) === null && (await page.$eval(`[data-e="${mk.eq.SEL2}"]`, (x) => x.checked)) === true);
    ok('장비 등록은 그대로 남아 있음 (파기도 삭제도 아님)', afterRm.there && !afterRm.disposed && afterRm.n === 5, afterRm);
    ok('뺀 것을 알리고, 등록이 남아 있다고 안내함', /등록은 그대로/.test((await toasts(page)).join(' ')) && /장비 등록은 그대로 남아 있습니다/.test(await page.innerText('.wz-eqmore')), (await toasts(page)).join(' '));
    await shot3(page, '82_이번_점검에서_빼기.png');
    await page.click('#wz-eqall'); await page.waitForTimeout(500);
    ok('[고르지 않은 장비도 보기]를 누르면 뺀 장비가 체크 없이 다시 보임', (await page.$eval(`[data-e="${mk.eq.SEL1}"]`, (x) => x.checked)) === false && (await page.$eval(`[data-e="${mk.eq.SEL2}"]`, (x) => x.checked)) === true);

    section('점검 시작: 점검 회사 고르기 · 직접 적기 (2026-12-10 "점검회사를 선택하거나 기입할 수 있게")');
    await page.click('#wz-next'); await page.waitForTimeout(1500);
    const vo = await page.$$eval('#wz-vd option', (o) => o.map((x) => x.textContent.trim()));
    ok('4단계에 [점검 회사] 칸: 고객 기본 · 자사 · 직접 적기', vo.length >= 3 && /^고객 기본을 따름/.test(vo[0]) && /^자사/.test(vo[1]) && vo[vo.length - 1] === '＋ 직접 적기…' && (await page.$eval('#wz-vdn', (x) => x.hidden)) === true, vo);
    await page.selectOption('#wz-vd', 'new'); await page.waitForTimeout(200);
    ok('[직접 적기]를 고르면 회사 이름 적는 칸이 나옴', (await page.$eval('#wz-vdn', (x) => x.hidden)) === false);
    await page.fill('#wz-vdn', '화면점검회사'); await shot3(page, '83_점검_회사_직접_적기.png');
    await page.click('#wz-prev'); await page.waitForTimeout(700); await page.click('#wz-next'); await page.waitForTimeout(1200);
    ok('앞 단계에 다녀와도 적은 회사 이름이 그대로', (await page.$eval('#wz-vd', (x) => x.value)) === 'new' && (await page.$eval('#wz-vdn', (x) => x.value)) === '화면점검회사');
    await page.click('#wz-next'); await page.waitForTimeout(600); if (await page.$('#ha-skip')) await page.click('#ha-skip');
    await page.waitForFunction(() => /^#\/report\/\d+/.test(location.hash), null, { timeout: 20000 }).catch(() => {}); await page.waitForTimeout(1500);
    const rvd = await page.evaluate(async () => { const id = +location.hash.split('/')[2]; if (!id) return null; const r = await api('reports/' + id); const V = await api('vendors'); return { v: r.vendor, eqs: r.equipments.map((e) => e.name), listed: V.vendors.some((x) => x.name === '화면점검회사') }; });
    ok('만든 점검 건에 적은 회사가 제출 회사로 들어가고 목록에도 올라감', rvd && rvd.v.name === '화면점검회사' && rvd.v.other === true && rvd.listed, rvd);
    ok('뺀 장비는 점검 건에 들어가지 않음 (SEL2 만)', rvd && rvd.eqs.join(',') === 'SEL2', rvd && rvd.eqs);
    ok('보고서 화면의 제출 회사 칸에도 그 회사가 보이고 [직접 적기]가 있음', /화면점검회사/.test(await text(page)) && (await page.$$eval('#vd-sel option', (o) => o.map((x) => x.value))).includes('new'));

    section('장비 완전 삭제는 장비 등록 현황에서만 (2026-12-10 "파기는 장비등록현황에서만… 완전 삭제도")');
    const delme = await page.evaluate(async (m) => (await api(`customers/${m.c}/equipment`, { method: 'POST', body: { name: 'DELME', vendor: 'NetApp', model: 'FAS2720' } })).id, mk);
    await go(page, '#/customers/' + mk.c); await page.waitForTimeout(900);
    ok('장비 등록 현황의 장비 줄에 [파기]와 [완전 삭제]가 함께 있음', (await page.$(`[data-dsp="${delme}"]`)) !== null && (await page.$(`[data-req="${delme}"]`)) !== null);
    await page.click(`[data-req="${mk.eq.SEL2}"]`); await page.waitForTimeout(700);
    ok('보고서에 들어간 장비는 완전 삭제를 막고 파기로 안내함', (await page.$('#pg-why')) !== null && /보고서 \d+건/.test(await page.innerText('#pg-why')) && /파기/.test(await page.innerText('#pg-why')) && (await page.$('#pg-go')) === null);
    await shot3(page, '84_완전_삭제_막힘.png'); await page.click('.modal [data-close]'); await page.waitForTimeout(300);
    await page.click(`[data-req="${delme}"]`); await page.waitForTimeout(700);
    ok('완전 삭제 창: 되돌릴 수 없다고 알리고, 이름을 적기 전에는 버튼이 눌리지 않음', /되돌릴 수 없습니다/.test(await page.innerText('.modal')) && (await page.$eval('#pg-go', (x) => x.disabled)) === true);
    await page.fill('#pg-n', 'DELME'); await page.waitForTimeout(150); await shot3(page, '85_완전_삭제_확인.png');
    ok('장비 이름을 똑같이 적으면 버튼이 눌림', (await page.$eval('#pg-go', (x) => x.disabled)) === false);
    await page.click('#pg-go'); await page.waitForTimeout(1200);
    ok('완전 삭제하면 목록과 등록에서 사라짐', (await page.$(`[data-req="${delme}"]`)) === null && await page.evaluate(async (a) => !(await api('customers/' + a.c + '?disposed=1')).equipment.some((x) => x.id === a.id), { c: mk.c, id: delme }));

    section('장비·로그 보관함: 고객 찾기 · 장비 지원 기록 출력 (2026-12-10)');
    await page.evaluate(() => { window.MRS_NO_PRINT = true; }); await go(page, '#/logs/' + mk.c); await page.waitForTimeout(900);
    ok('보관함의 장비 줄에는 [삭제]가 없음 (수정만)', (await page.$('[data-lrm]')) === null && (await page.$('[data-led]')) !== null && !/>삭제</.test(await page.innerHTML('.arch-eq')));
    ok('고객 찾기 칸이 고르는 목록 옆에 있음', (await page.$('#lc-q')) !== null && (await page.$('#lc')) !== null && (await page.$eval('#lc-res', (x) => x.hidden)) === true);
    await page.fill('#lc-q', '화면'); await page.waitForTimeout(300);
    const hit = await page.$$eval('#lc-res [data-lcp]', (b) => b.map((x) => x.textContent.trim()));
    ok('이름 일부를 적으면 맞는 고객이 아래에 나옴', hit.length >= 1 && hit.every((x) => /화면/.test(x)), hit); await shot3(page, '86_보관함_고객_찾기.png');
    await page.click('#lc-res [data-lcp]'); await page.waitForTimeout(1200);
    ok('누르면 그 고객의 보관함으로 바뀜', (await page.evaluate(() => location.hash)) === '#/logs/' + info.customer && (await page.$eval('#lc', (x) => x.value)) === String(info.customer));
    await go(page, '#/logs/' + mk.c); await page.waitForTimeout(900);
    await page.click(`[data-eqprt="${mk.eq.SEL2}"]`); await page.waitForTimeout(900);
    const pm = await page.$$eval('.modal [data-pm]', (b) => b.map((x) => x.textContent.trim()));
    ok('장비 줄의 [지원 기록]을 누르면 일·월·년·기간·전체를 고르는 창', pm.join(',') === '일,월,년,기간,전체' && (await page.$('#ep-m')) !== null && /지원 기록 \d+건/.test(await page.innerText('#ep-n')), pm);
    await page.click('.modal [data-pm="day"]'); await page.waitForTimeout(500); const hasD = (await page.$('#ep-d')) !== null;
    await page.click('.modal [data-pm="year"]'); await page.waitForTimeout(500); const hasY = (await page.$('#ep-y')) !== null;
    await page.click('.modal [data-pm="range"]'); await page.waitForTimeout(500); const hasR = (await page.$('#ep-f')) !== null && (await page.$('#ep-t')) !== null;
    ok('일은 날짜, 년은 연도, 기간은 시작·끝 날짜 칸이 나오고 엑셀 주소에도 그 장비와 기간이 들어감', hasD && hasY && hasR && new RegExp(`equipment_id=${mk.eq.SEL2}.*from=\\d{4}-01-01.*to=`).test(await page.getAttribute('#ep-xl', 'href')), await page.getAttribute('#ep-xl', 'href'));
    await shot3(page, '87_장비_지원_기록_출력.png');
    await page.click('.modal [data-pm="all"]'); await page.waitForTimeout(500); await page.click('#ep-go'); await page.waitForTimeout(1500);
    const prDoc = async () => page.evaluate(() => { const f = document.querySelector('#mrs-print'); if (!f) return null; const d = f.contentDocument; return { h1: d.querySelector('h1').textContent, meta: d.querySelector('.pr-meta').textContent, sub: (d.querySelector('.pr-sub') || {}).textContent || '', rows: d.querySelectorAll('table.pr tbody tr').length, btn: d.querySelectorAll('button, input, select, textarea').length, text: d.body.innerText.length, body: d.body.innerText.slice(0, 600) }; });
    const p1 = await prDoc();
    ok('출력 문서: 제목에 장비 이름, 조건·출력 일시·출력한 사람·내부용, 그 장비의 기록 표', p1 && /장비 지원 기록 · SEL2/.test(p1.h1) && /묶음고객/.test(p1.sub) && /전체 기간/.test(p1.sub) && /출력 \d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(p1.meta) && /내부용/.test(p1.meta) && p1.rows >= 1, p1);
    await page.click('.modal [data-close]'); await page.waitForTimeout(300);

    section('작업 일지 각 메뉴의 출력 (2026-12-10 "각메뉴별로 출력이 필요한 곳은 출력을 지원")');
    await page.evaluate((m) => { S.wlF = { customer_id: m.c }; }, mk); await go(page, '#/worklog'); await page.waitForTimeout(900);
    await page.click('#wf-print'); await page.waitForTimeout(1500); const p2 = await prDoc();
    ok('기록 조회 출력: 지금 조건(고객)이 적히고 기록 표가 나옴', p2 && p2.h1 === '작업 일지 기록' && /고객 묶음고객/.test(p2.sub) && p2.rows >= 1 && /모두 \d+건/.test(p2.body), p2);
    await page.evaluate(() => { S.wlF = null; }); await go(page, '#/wlstats'); await page.waitForTimeout(900);
    await page.click('#ws-print'); await page.waitForTimeout(1800); const p3 = await prDoc();
    ok('통계 출력: 기간이 적히고, 접힌 표까지 펼쳐서, 버튼·입력 칸 없이', p3 && p3.h1 === '작업 일지 통계' && /\d{4}-\d{2}-\d{2} ~ \d{4}-\d{2}-\d{2}/.test(p3.sub) && p3.btn === 0 && /고객 › 사이트 › 장비/.test(p3.body + (await page.evaluate(() => document.querySelector('#mrs-print').contentDocument.body.innerText))) && await page.evaluate(() => [...document.querySelector('#mrs-print').contentDocument.querySelectorAll('details')].every((d) => d.open)), p3);
    await page.evaluate(() => { S.incTab = 'open'; S.incKind = ''; S.incEq = null; S.incUnread = false; S.incC = ''; S.incSite = ''; }); await go(page, '#/incidents'); await page.waitForTimeout(900);
    await page.click('#inc-print'); await page.waitForTimeout(1500); const p4 = await prDoc();
    ok('지원 건 목록 출력: 진행 중 · 모든 분류 · 건수가 적히고 목록이 들어감', p4 && p4.h1 === '지원 건 목록' && /진행 중 · 모든 분류 · \d+건/.test(p4.sub) && p4.btn === 0 && p4.text > 100, p4);
    await go(page, '#/overdue'); await page.waitForTimeout(900); await page.click('#od-print'); await page.waitForTimeout(1500); const p5 = await prDoc();
    ok('미해결 출력: 제목과 미해결 건 내용', p5 && p5.h1 === '미해결 장애 및 작업' && p5.btn === 0 && p5.text > 60, p5);
    await go(page, `#/incident/${info.incident}`); await page.waitForTimeout(900); await page.click('#in-print'); await page.waitForTimeout(1800); const p6 = await prDoc();
    ok('지원 건 상세 출력: 건 제목·고객·접수 일시와 진행 기록', p6 && /^지원 건 · /.test(p6.h1) && /접수 \d{4}-\d{2}-\d{2}/.test(p6.sub) && p6.btn === 0 && p6.text > 100, p6);
    ok('출력 버튼을 눌러도 화면은 그대로 (출력용 틀은 보이지 않음)', await page.evaluate(() => { const f = document.querySelector('#mrs-print'), r = f.getBoundingClientRect(); return r.width === 0 && r.height === 0 && getComputedStyle(f).visibility === 'hidden'; }) && (await page.$('#in-print')) !== null);

    section('휴대폰 폭(390)에서도 열림');
    const m = await newPage({ width: 390, height: 844 });
    for (const h of ['dashboard', 'wlnew', `incident/${info.incident}`, 'overdue', 'reports', 'worklog', 'wlstats', 'incidents']) {
      const before = m.errs.length; await go(m.page, '#/' + h);
      const wide = await m.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      ok(`[${h}] 휴대폰 폭에서 오류 없고 옆으로 밀리지 않음`, m.errs.length === before && wide <= 2, m.errs.slice(before).join(' / ') || '넘침 ' + wide + 'px');
    }

    section('고객 전용 양식: 원본 그대로 채우기 (2026-12-11 "양식대로 그대로 만들어")');
    await go(page, '#/templates'); await page.click('#fm-new'); await page.waitForTimeout(300);
    const fc = await page.evaluate(() => ({ o: document.querySelector('.modal #fo')?.checked, t: document.querySelector('.modal').innerText.replace(/\s+/g, ' '), ai: document.querySelector('.modal #fa-box')?.hidden }));
    ok('양식 만들기 창: 기본이 [올린 양식 파일 그대로 쓰기], AI 재현 칸은 [다시 그리기]를 골라야 보임', fc.o === true && /올린 양식 파일 그대로 쓰기/.test(fc.t) && /MRS 모양으로 다시 그리기/.test(fc.t), fc);
    await page.click('.modal [data-close]'); await page.waitForTimeout(200);
    await go(page, '#/templates/' + info.fillform); await page.waitForSelector('.ffill .ff-t', { timeout: 8000 }).catch(() => {});
    const fp = await page.evaluate(() => { const b = document.querySelector('.ffill'); if (!b) return null; const rows = [...b.querySelectorAll('.ff-t tbody tr')].map((r) => [r.children[1].innerText.trim(), (r.querySelector('input[data-fv]') || {}).value || '']); return { t: b.innerText.replace(/\s+/g, ' '), on: b.querySelector('input[name="ff-mode"][value="original"]').checked, rows, rules: b.querySelectorAll('.ff-rule').length, pv: !!b.querySelector('#ff-pv') }; });
    ok('양식 화면에 [원본 그대로 채우기]가 켜진 채로 보이고, 원본 글 옆에 넣을 값이 나옴 (견본고객사 → 고객명)', !!fp && fp.on && /켜짐/.test(fp.t) && fp.rows.some((r) => r[0] === '견본고객사' && r[1] === '{{customer_name}}') && fp.rules === 1 && fp.pv, fp);
    await page.selectOption('.ffill select[data-fa="s1.t0.r0.c1"]', 'blank'); await page.click('#ff-save'); await page.waitForTimeout(600);
    const fs2 = await page.evaluate(() => document.querySelector('.ffill select[data-fa="s1.t0.r0.c1"]').value);
    ok('칸마다 [원본 글 그대로 · 값 넣기 · 빈칸으로]를 고르고 저장하면 그대로 남음', fs2 === 'blank' && (await toasts(page)).some((t) => /채울 칸을 저장/.test(t)), [fs2, await toasts(page)]);
    await page.check('.ffill input[name="ff-mode"][value="rebuild"]'); await page.waitForTimeout(600);
    ok('[MRS 모양으로 다시 그리기]로 바꾸면 꺼짐으로 표시', /꺼짐/.test(await text(page, '.ffill')) && !(await page.$('.ffill .ff-t')));
    await page.check('.ffill input[name="ff-mode"][value="original"]'); await page.waitForTimeout(600);

    section('PDF 양식도 그대로 (2026-12-11 "어떠한 형태의 고객양식을 넣어도 그대로 생성", "원본그림으로 하면 안되고")');
    await go(page, '#/templates'); await page.click('#fm-new'); await page.waitForTimeout(300);
    await page.setInputFiles('.modal #ff', { name: '고객양식.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') }); await page.waitForTimeout(200);
    const pc = await page.evaluate(() => ({ o: document.querySelector('.modal #fo').checked, dis: document.querySelector('.modal #fo').disabled, ai: document.querySelector('.modal #fa-box').hidden, t: document.querySelector('.modal').innerText.replace(/\s+/g, ' ') }));
    ok('양식 만들기 창: PDF 를 넣어도 [올린 양식 파일 그대로 쓰기]가 그대로 골라져 있고, 그림으로 깔지 않는다고 알려 줌', pc.o === true && pc.dis === false && pc.ai === true && /PDF 는 표·글·선을 읽어 같은 모양의 PPT·엑셀·PDF 로 다시 만듭니다\(그림으로 깔지 않음\)/.test(pc.t), pc);
    await page.setInputFiles('.modal #ff', { name: '사진양식.png', mimeType: 'image/png', buffer: Buffer.from('x') }); await page.waitForTimeout(200);
    ok('사진 양식은 예전처럼 [다시 그리기]만 됨', await page.evaluate(() => document.querySelector('.modal #fo').disabled && document.querySelector('.modal #fr').checked));
    await page.click('.modal [data-close]'); await page.waitForTimeout(200);
    await go(page, '#/templates/' + info.pdfform); await page.waitForSelector('.ffill .ff-t', { timeout: 8000 }).catch(() => {});
    const pf = await page.evaluate(() => { const b = document.querySelector('.ffill'); if (!b) return null; const rows = [...b.querySelectorAll('.ff-t tbody tr')].map((r) => [r.children[0].innerText.trim(), r.children[1].innerText.trim(), (r.querySelector('input[data-fv]') || {}).value || '', (r.querySelector('.ff-say') || {}).innerText || '']); return { t: b.innerText.replace(/\s+/g, ' ').slice(0, 400), on: b.querySelector('input[name="ff-mode"][value="original"]').checked, rows, rules: [...b.querySelectorAll('.ff-rule select')].map((x) => x.value), pp: !!b.querySelector('#ff-pv-pptx'), px: !!b.querySelector('#ff-pv-xlsx') }; });
    ok('PDF 양식 화면: [원본 그대로 채우기]가 켜져 있고 PPT·엑셀·PDF 세 가지로 나온다고 알려 주며 PPT·엑셀 미리보기 단추가 있음', !!pf && pf.on && /PDF 양식은 같은 모양의 PPT·엑셀·PDF 세 가지로 나옵니다/.test(pf.t) && pf.pp && pf.px, pf && pf.t);
    ok('PDF 에서 읽은 칸 옆에 넣을 값이 보임 (모델·시리얼·작성 시 입력 칸), 목록 표는 점검 이력·AGGR·작성 시 입력 표', !!pf && pf.rows.some((r) => r[1] === 'PDMODEL-A' && r[2] === '{{eq1_model}}') && pf.rows.some((r) => r[1] === 'SN700001' && r[2] === '{{eq1_serial}}') && pf.rows.some((r) => r[1] === '1.7 GHz' && r[2] === '{{eq.in.cpu}}') && ['history', 'aggr', 'extra'].every((k) => pf.rules.includes(k)), pf && [pf.rows.slice(0, 6), pf.rules]);
    await page.click('#ff-save'); await page.waitForTimeout(600);
    ok('PDF 양식도 채울 칸을 저장할 수 있음', (await toasts(page)).some((t) => /채울 칸을 저장/.test(t)), await toasts(page));

    section('① 로그 값으로 고객 양식 채우기 (2026-12-11 "값은 로그나 성능로그등의 자료에서 감지하여 채울수 있도록")');
    await go(page, '#/report/' + info.lvreport); await page.waitForSelector('#fx-card', { timeout: 8000 }).catch(() => {});
    const lc = await page.evaluate(() => { const c = document.querySelector('#fx-card'); if (!c) return null; const v = (k) => (c.querySelector(`[data-fin="${k}"]`) || {}).value;
      const lab = (k) => { const i = c.querySelector(`[data-fin="${k}"]`); return i ? i.parentElement.querySelector('label').innerText : ''; };
      return { t: c.innerText.replace(/\s+/g, ' '), cpu: v('cpu_util'), lat: v('latency'), lcpu: lab('cpu_util'), llat: lab('latency'), net: (c.querySelector('textarea[data-fx]') || {}).value || '' }; });
    ok('보고서 화면 [작성 시 입력]: 로그에서 읽은 칸에는 값과 [로그] 표시, 로그에 없는 칸은 빈칸에 표시 없음, Network 표에 로그 줄', !!lc && lc.cpu === '23% (최대 25%)' && /로그/.test(lc.lcpu) && lc.lat === '' && !/로그/.test(lc.llat) && /172\.16\.1\.81\/24/.test(lc.net) && /로그에서 읽은 값/.test(lc.t), lc);

    section('③ 하드웨어 사양·LUN 현황 포함 항목 (2026-12-11 "진행해줘")');
    await go(page, '#/report/' + info.lvreport); await page.waitForSelector('#inc-edit', { timeout: 8000 }).catch(() => {}); await page.click('#inc-edit').catch(() => {}); await page.waitForSelector('.inc-c[value="hw"]', { timeout: 8000 }).catch(() => {});
    const hl = await page.evaluate(() => ['hw', 'lun'].map((k) => { const x = document.querySelector(`.inc-c[value="${k}"]`); return x ? [x.dataset.l, x.checked, x.disabled] : null; }));
    ok('보고서 화면 포함 항목에 [하드웨어 사양]·[LUN 현황]이 보이고 로그에 있어 켜져 있음', JSON.stringify(hl) === JSON.stringify([['하드웨어 사양', true, false], ['LUN 현황', true, false]]), hl);
    await page.keyboard.press('Escape').catch(() => {}); await page.waitForTimeout(300);

    section('원본 모양 양식 그림 (2026-12-11 "그대로 만든거냐", "미리보기에는 원본 데이타가 없는 빈칸으로")');
    await go(page, '#/templates'); await page.waitForSelector(`[data-big="${info.pdfform}"]`, { timeout: 8000 }).catch(() => {});
    const oi = await page.evaluate((id) => { const b = document.querySelector(`[data-big="${id}"]`); const im = b && b.querySelector('.fth-orig img'); return im ? { src: im.getAttribute('src'), ok: im.complete && im.naturalWidth > 0 } : null; }, info.pdfform);
    ok('양식 목록: PDF 양식 그림은 원본 모양(쪽 그림)으로 나옴', !!oi && /forms%2F|forms\/\d+\/page|page&n=1/.test(oi.src) && oi.ok, oi);
    await page.click(`[data-big="${info.pdfform}"]`).catch(() => {}); await page.waitForSelector('#fpv-pages img', { timeout: 8000 }).catch(() => {});
    const bi = await page.evaluate(() => ({ n: document.querySelectorAll('#fpv-pages img').length, t: (document.querySelector('.modal') || document.body).innerText }));
    ok('크게 보기: 원본 모양 쪽 그림과 [빈 양식] 안내', bi.n >= 1 && /값 칸은 비워서/.test(bi.t), bi.n);
    await page.keyboard.press('Escape').catch(() => {}); await page.waitForTimeout(300);

    section('② 스캔·사진 양식도 원본 모양 그대로 (2026-12-11 "원본그림으로 하면 안되고")');
    await go(page, '#/templates/' + info.visionform); await page.waitForSelector('.ffill .ff-vis', { timeout: 8000 }).catch(() => {});
    const vf = await page.evaluate(() => { const b = document.querySelector('.ffill'); if (!b) return null; const h = b.querySelector('.ff-vis'); return { t: b.innerText.replace(/\s+/g, ' ').slice(0, 300), h: h ? h.innerText.replace(/\s+/g, ' ') : '', on: (b.querySelector('input[name="ff-mode"][value="original"]') || {}).checked, re: !!b.querySelector('#ff-vis'), pp: !!b.querySelector('#ff-pv-pptx'), rows: b.querySelectorAll('.ff-t tbody tr').length }; });
    ok('사진 양식 화면: AI 가 읽은 배치라고 알리고 읽지 못한 곳을 보여 줌, 원본 그대로 켜짐, PPT·엑셀·PDF 세 가지, 키가 없으면 [다시 읽기] 단추 없음', !!vf && vf.on && /AI 가 스캔·사진 1쪽을 보고 표·글·선의 자리를 읽어 만든 배치/.test(vf.h) && /원본 그림은 깔지 않습니다/.test(vf.h) && /1쪽 아래 손글씨 메모/.test(vf.h) && /사진 양식은 같은 모양의 PPT·엑셀·PDF 세 가지로 나옵니다/.test(vf.t) && vf.pp && !vf.re && vf.rows > 3, vf);

    section('MRS 기존 디자인 변형본 (2026-12-11 "원본모양 그대로는 유지하고 MRS기존 디자인으로 변형을 추가", "둘다 양식선택에서 보이게")');
    await go(page, '#/templates'); await page.click('#fm-new'); await page.waitForTimeout(300);
    await page.setInputFiles('.modal #ff', { name: '고객양식.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') }); await page.waitForTimeout(200);
    const vc = await page.evaluate(() => ({ box: !document.querySelector('.modal #fv-box').hidden, on: document.querySelector('.modal #fv').checked, t: document.querySelector('.modal #fv-box').innerText.replace(/\s+/g, ' ') }));
    await page.check('.modal #fr'); await page.waitForTimeout(150); const vh = await page.evaluate(() => document.querySelector('.modal #fv-box').hidden);
    ok('양식 만들기 창: [원본 모양 그대로]는 그대로 두고 [MRS 기존 디자인 변형본도 추가]를 체크로 고름 (기본은 체크 안 함, 다시 그리기를 고르면 숨김)', vc.box && !vc.on && /MRS 기존 디자인 변형본도 추가/.test(vc.t) && /두 양식 모두 양식 선택에 보이고/.test(vc.t) && vh, vc);
    await page.click('.modal [data-close]'); await page.waitForTimeout(200);
    await go(page, '#/templates/' + info.pdfform); await page.waitForSelector('#fe-var', { timeout: 8000 }).catch(() => {});
    await page.click('#fe-var'); await page.waitForSelector('.fvar .ai-chat', { timeout: 15000 }).catch(() => {}); await page.waitForTimeout(400);
    const vv = await page.evaluate(() => { const b = document.querySelector('.fvar'); return b ? { t: b.innerText.replace(/\s+/g, ' '), link: !!b.querySelector('a[href^="#/templates/"]'), hash: location.hash } : null; });
    ok('[＋ 변형본 만들기]: 변형본 화면으로 가서 원본 모양 양식 링크와 AI 의견 칸(키가 없으면 그 까닭)을 보여 줌', !!vv && /MRS 디자인 변형본/.test(vv.t) && /AI 의견/.test(vv.t) && /AI 키가 없어/.test(vv.t) && vv.link && vv.hash !== '#/templates/' + info.pdfform, vv);
    await go(page, '#/templates'); await page.waitForTimeout(500);
    const vl = await page.evaluate(() => [...document.querySelectorAll('.fcard .fmeta')].map((x) => x.innerText.replace(/\s+/g, ' ')).filter((t) => /화면 PDF 양식/.test(t)));
    ok('양식 목록에 원본 모양 양식과 변형본이 둘 다 보이고 [원본 모양]·[MRS 디자인 변형본] 표시', vl.some((t) => /원본 모양/.test(t) && !/변형본/.test(t)) && vl.some((t) => /화면 PDF 양식 \(MRS 디자인\)/.test(t) && /MRS 디자인 변형본/.test(t)), vl);

    section('보고서 화면 ②③⑥ · 고객 양식 전체 미리보기 (2026-12-11 23:33 요청 1·2·4·5)');
    { const rid = await page.evaluate(async (inf) => { const r = await api('reports', { method: 'POST', body: { customer_id: inf.customer, report_type: 'regular', equipment_ids: [inf.equipment] } });
        return r.id; }, info);
      await go(page, '#/report/' + rid); await page.waitForSelector('.pair .dx', { timeout: 8000 }).catch(() => {}); await page.waitForTimeout(400);
      const geo = (sel) => page.evaluate((s) => { const e = document.querySelector(s); if (!e) return null; const b = e.getBoundingClientRect(); return { top: Math.round(b.top + scrollY), h: Math.round(b.height), mid: Math.round(b.top + scrollY + b.height / 2) }; }, sel);
      let ai = await geo('#sec-2 > .empty'), dx = await geo('.pair .dx'), ed = await geo('.pair .dx-ed');
      ok('AI 조언 받기 전 빈칸이 옆 진단 의견 칸(서식 줄 포함)과 같은 높이', ai && dx && Math.abs(ai.h - dx.h) <= 2, { ai, dx });
      ok('진단 의견 편집 칸 높이 272px (예전 420px 에서 30% 낮춤)', ed && Math.abs(ed.h - 272) <= 2, ed);
      let ab = await geo('#ai-btn'), gb = await geo('#diag-save'), ck = await geo('#diag-ok'), sv = await geo('#diag-save');
      ok('2026-12-16 ③ 에는 [보고서 생성] 대신 [저장]만, 옆 [AI 진단 조언 받기] 버튼과 같은 높이', ab && gb && Math.abs(ab.top - gb.top) <= 2 && !(await page.$('#sec-3 #gen-btn')), { ab, gb });
      ok('확정 체크와 [저장] 버튼이 한 줄', ck && sv && Math.abs(ck.mid - sv.mid) <= 6, { ck, sv });
      const gerr = await page.evaluate(async (id) => { try { await api(`reports/${id}/ai-advice`, { method: 'POST', body: {} }); const x = await api('reports/' + id); await api(`reports/${id}/diagnosis`, { method: 'PUT', body: { diagnosis: x.ai_advice, reviewed: true } }); await api(`reports/${id}/generate`, { method: 'POST', body: {} }); return ''; } catch (e) { return e.message; } }, rid);
      ok('AI 조언 → 진단 확정 → 검토본 생성 (화면 시험 준비)', gerr === '', gerr);
      await go(page, '#/reports'); await go(page, '#/report/' + rid); await page.waitForSelector('#sec-final', { timeout: 8000 }).catch(() => {}); await page.waitForTimeout(400);
      ai = await geo('#sec-2 .ai-box'); dx = await geo('.pair .dx'); ab = await geo('#ai-btn'); gb = await geo('#diag-save');
      ok('AI 조언을 받은 뒤에도 조언 칸 = 진단 의견 칸 높이, 두 버튼 같은 높이', ai && dx && Math.abs(ai.h - dx.h) <= 2 && ab && gb && Math.abs(ab.top - gb.top) <= 2, { ai, dx, ab, gb });
      const fin = await page.evaluate(() => ({ h3: (document.querySelector('#sec-final') || {}).innerText || '', s5: document.querySelector('#sec-5 h3').innerText, s6: document.querySelector('#sec-6 h3').innerText, body: document.querySelector('#view').innerText, fh: Math.round(document.querySelector('#final').getBoundingClientRect().height), flow: [...document.querySelectorAll('.flow .n')].map((x) => x.innerText.replace(/\s+/g, ' ').trim()) }));
      ok('"엔지니어 최종 Comment" → ⑤ 엔지니어 의견 (필수) 제목, 육안 점검은 ④, 서명·발송은 ⑦ (2026-12-16 번호)', /^⑤ 엔지니어 의견\s*필수$/.test(fin.h3.trim()) && /^④ 육안 점검 최종 선택/.test(fin.s5) && /^⑦ /.test(fin.s6) && !/최종 Comment/.test(fin.body), [fin.h3, fin.s5, fin.s6]);
      ok('엔지니어 의견 칸 높이 108px (예전 90px 에서 20% 높게)', Math.abs(fin.fh - 108) <= 2, fin.fh);
      ok('진행 단계 줄: 4 육안 점검 · 5 엔지니어 의견 · 6 최종 확정·보고서 생성 (2026-12-16)', fin.flow.some((t) => /4\s*육안 점검/.test(t)) && fin.flow.some((t) => /5\s*엔지니어 의견/.test(t)) && fin.flow.some((t) => /6\s*최종 확정·보고서 생성/.test(t)) && !fin.flow.some((t) => /^\S*\s*보고서 생성$/.test(t)), fin.flow);
      await page.click('.flow [data-flowgo="sec-final"]'); await page.waitForTimeout(700);
      ok('단계 줄의 [엔지니어 의견]을 누르면 그 칸으로 감', await page.evaluate(() => { const b = document.querySelector('#sec-final').getBoundingClientRect(); return b.top >= -5 && b.top < innerHeight; }));
      await shot3(page, '90_엔지니어_의견_6단계.png');
      const vid = await page.evaluate(async (pf) => { const L = await api('forms'); const v = (L.forms || L).find((f) => f.variant_of === pf); if (v) formThumbBig(v); return v ? v.id : 0; }, info.pdfform);
      await page.waitForSelector('#fpv-pdf iframe', { timeout: 15000 }).catch(() => {});
      const pv = await page.evaluate(() => { const f = document.querySelector('#fpv-pdf iframe'); return f ? { src: f.src.slice(0, 5), open: !document.querySelector('#fpv-open').hidden } : null; });
      ok('MRS 모양 양식 크게 보기: 줄인 그림 한 장이 아니라 양식 전체(모든 쪽) PDF 를 창 안에서 보여 줌', vid > 0 && pv && pv.src === 'blob:' && pv.open, pv);
      await page.click('.modal [data-close]').catch(() => {}); await page.waitForTimeout(200);
      await page.evaluate(async (pf) => { const L = await api('forms'); formThumbBig((L.forms || L).find((f) => f.id === pf)); }, info.pdfform); await page.waitForTimeout(1500);
      const op = await page.evaluate(() => ({ n: document.querySelectorAll('#fpv-pages img').length, t: (document.querySelector('#fpv-n') || {}).innerText }));
      ok('원본 모양 양식 크게 보기: 모든 쪽을 이어서 보여 주고 전체 쪽 수를 알려 줌', op.n >= 2 && +op.t === op.n, op);
      await page.click('.modal [data-close]').catch(() => {}); await page.waitForTimeout(200);
      // 2026-12-11 "처음시작할때 점검이력이 없는 것에 과거이력을 넣으려고 하면 에러가 난다" (요청한 기능을 찾을 수 없습니다)
      const nc = await page.evaluate(async () => { const c = await api('customers', { method: 'POST', body: { name: '대장없는고객', address: '서울' } }); const full = await api('customers/' + c.id); historyDialog(full, {}); return c.id; });
      await page.waitForTimeout(900);
      const hb = await page.evaluate(() => { const b = document.querySelector('#hx-add'); return b ? getComputedStyle(b).display !== 'none' : false; });
      ok('사이트(대장)가 없는 고객도 [＋ 과거 이력 넣기]가 보임', hb);
      await page.click('#hx-add'); await page.waitForSelector('.modal [data-k=date]', { timeout: 5000 }).catch(() => {});
      await page.fill('.modal:last-of-type [data-k=date]', '2026-11-12'); await page.fill('.modal:last-of-type [data-k=engineer]', '이동구'); await page.fill('.modal:last-of-type [data-k=note]', '첫 과거 이력');
      await page.click('.modal:last-of-type #fm-save'); await page.waitForTimeout(1200);
      const nh = await page.evaluate(async (cid) => { const st = await api(`customers/${cid}/sites`); return { sites: st.map((x) => x.name), rows: st.length ? (await api(`sites/${st[0].id}/history`)).rows.map((r) => r.note) : [], err: [...document.querySelectorAll('.toast')].map((t) => t.innerText).filter((t) => /찾을 수 없습니다/.test(t)) }; }, nc);
      ok('대장이 없는 고객에서 과거 이력 저장: "요청한 기능을 찾을 수 없습니다" 없이 \'기본\' 대장을 만들고 저장됨', nh.err.length === 0 && nh.sites.join() === '기본' && nh.rows.includes('첫 과거 이력'), nh);
      await page.evaluate(() => document.querySelectorAll('.modal').forEach((x) => x.remove())); await page.waitForTimeout(200);
      ok('hidden 속성이 붙은 버튼은 화면에서 숨겨짐 (.btn 모양이 숨김을 덮지 않음)', await page.evaluate(() => { const b = document.createElement('button'); b.className = 'btn'; b.hidden = true; document.body.appendChild(b); const d = getComputedStyle(b).display; b.remove(); return d === 'none'; })); }

    section('③ 은 [저장]만, 보고서는 ⑥ 최종 확정 때 (2026-12-16 "AI조언 다음 저장만 하고 최종 엔지니어 의견 넣고 확정할때 보고서 생성")');
    { const rid = await page.evaluate(async (inf) => { const r = await api('reports', { method: 'POST', body: { customer_id: inf.customer, report_type: 'regular', equipment_ids: [inf.equipment] } });
        await api(`reports/${r.id}/ai-advice`, { method: 'POST', body: {} }); return r.id; }, info);
      await go(page, '#/reports'); await go(page, '#/report/' + rid); await page.waitForSelector('#diag-save', { timeout: 8000 }).catch(() => {}); await page.waitForTimeout(300);
      const b0 = await page.evaluate(() => ({ gen3: !!document.querySelector('#sec-3 #gen-btn'), t3: document.querySelector('#sec-3').innerText, fin: (document.querySelector('#fin-btn') || {}).innerText || '', five: !!document.querySelector('#sec-5 .seg button') }));
      ok('2026-12-16 ③ 진단 의견 칸에 [보고서 생성] 버튼이 없고 [저장]과 다음 할 일 안내만', !b0.gen3 && !/보고서 생성 \(PPT/.test(b0.t3) && /⑥ \[최종 확정\]을 누르면 보고서/.test(b0.t3), b0);
      ok('2026-12-16 ④ 육안 점검 칸이 처음부터 열려 있고 맨 끝 버튼은 [최종 확정 · 보고서 생성]', b0.five && /최종 확정 · 보고서 생성/.test(b0.fin), b0);
      { const mt = await page.evaluate(() => [...document.querySelectorAll('#modal-root .modal')].map((m) => m.innerText.slice(0, 200))); if (mt.length) console.log('    (참고: 열려 있던 창)', JSON.stringify(mt)); }
      await page.evaluate(() => document.querySelectorAll('#modal-root > *').forEach((x) => x.remove()));
      await page.check('#diag-ok'); await page.evaluate(() => document.querySelectorAll('.toast').forEach((t) => t.remove())); await page.click('#diag-save'); await page.waitForTimeout(1500);
      const b1 = await page.evaluate(async (id) => { const r = await api('reports/' + id); const t = document.querySelector('#sec-5').getBoundingClientRect().top; return { st: r.status, rv: r.diagnosis_reviewed, files: r.files.length, near5: t > -40 && t < innerHeight / 2, cur: (document.querySelector('.flow .n.cur') || {}).innerText || '' }; }, rid);
      ok('2026-12-16 ③ [저장]: 진단 의견만 확정·저장, 파일은 안 만듦(작성 중), 화면은 ④ 육안 점검으로 내려가고 진행 단계는 "4 육안 점검"', b1.st === 'draft' && b1.rv === true && b1.files === 0 && b1.near5 && /4\s*육안 점검/.test(b1.cur), b1);
      await page.$$eval('[data-allok]', (bs) => bs.forEach((b) => b.click())); await page.fill('#final', '임시 저장한 의견'); await page.click('#fin-save'); await page.waitForTimeout(1200);
      const b2 = await page.evaluate(async (id) => { const r = await api('reports/' + id); return { st: r.status, fc: r.final_comment, files: r.files.length, miss: r.missing, cur: (document.querySelector('.flow .n.cur') || {}).innerText || '' }; }, rid);
      ok('2026-12-16 ⑥ [저장]: 육안 점검·엔지니어 의견만 저장(파일 없음), 진행 단계는 "6 최종 확정·보고서 생성"', b2.st === 'draft' && b2.fc === '임시 저장한 의견' && b2.files === 0 && !b2.miss.length && /6\s*최종 확정/.test(b2.cur), b2);
      if (process.env.UI_SHOTS) { await page.evaluate(() => document.querySelectorAll('.toast').forEach((t) => t.remove()));
        for (const [sel, nm] of [['.flow', '96_진행단계.png'], ['.pair', '97_AI조언_진단의견_저장만.png'], ['#sec-fin', '98_최종확정_보고서생성.png']]) { const el = await page.$(sel); if (el) await el.screenshot({ path: path.join(process.env.UI_SHOTS, nm) }); } }
      await shot3(page, '95_보고서생성_최종확정으로.png'); }

    section('최종 확정 뒤 맨 위 메일 보내기 (2026-12-15 "최종 확정하면 맨위 화면으로 이동하여 메일을 보낼수 있는 화면으로")');
    { const rid = await page.evaluate(async (inf) => { const r = await api('reports', { method: 'POST', body: { customer_id: inf.customer, report_type: 'regular', equipment_ids: [inf.equipment] } });
        await api(`reports/${r.id}/ai-advice`, { method: 'POST', body: {} }); const x = await api('reports/' + r.id); await api(`reports/${r.id}/diagnosis`, { method: 'PUT', body: { diagnosis: x.ai_advice, reviewed: true } }); return r.id; }, info); // 2026-12-16: 검토본 없이 바로 최종 확정
      await go(page, '#/reports'); await go(page, '#/report/' + rid); await page.waitForSelector('#fin-btn', { timeout: 8000 }).catch(() => {});
      await page.$$eval('[data-allok]', (bs) => bs.forEach((b) => b.click())); await page.fill('#final', '화면 시험 최종 의견');
      await page.evaluate(() => document.querySelector('#fin-btn').scrollIntoView()); const y0 = await page.evaluate(() => scrollY);
      await page.evaluate(() => { document.querySelectorAll('.toast').forEach((t) => t.remove()); document.querySelector('#fin-btn').click(); }); // 알림 글이 버튼을 가리지 않게
      for (let i = 0; i < 6; i++) { await page.waitForTimeout(900); const cf = await page.$('.modal #cf-ok'); if (cf) { await page.click('.modal [data-close]').catch(() => {}); continue; } if (await page.$('.modal #go')) break; }
      await page.waitForTimeout(900);
      const st = await page.evaluate(() => ({ y: Math.round(scrollY), bar: (document.querySelector('#fin-next') || {}).innerText || '', mail: !!document.querySelector('.modal #go'), mailH: (document.querySelector('.modal h3') || {}).innerText || '' }));
      ok('최종 확정하면 화면 맨 위로 올라가고, 맨 위에 "최종본이 완성되었습니다 · ✉️ 메일 보내기" 칸', y0 > 300 && st.y < 40 && /최종본이 완성되었습니다/.test(st.bar) && /메일 보내기/.test(st.bar), { y0, ...st });
      { const fz = await page.evaluate(async (id) => { const r = await api('reports/' + id); return { st: r.status, f: r.files.map((x) => x.format).sort().join() }; }, rid);
        ok('2026-12-16 검토본을 만들지 않고 [최종 확정 · 보고서 생성]을 누르면 그때 PPT·엑셀·PDF 가 만들어지고 완료', fz.st === 'completed' && fz.f === 'pdf,pptx,xlsx', fz); }
      ok('최종 확정 뒤 메일 보내기 창이 바로 열림', st.mail && /메일 발송/.test(st.mailH), st);
      await shot3(page, '96_최종확정_맨위_메일.png').catch(() => {});
      await page.evaluate(() => document.querySelectorAll('.modal-bg').forEach((x) => x.remove())); await page.waitForTimeout(200);
      await page.evaluate(() => { document.querySelectorAll('.toast').forEach((t) => t.remove()); document.querySelector('#fin-mail').click(); }); await page.waitForTimeout(500);
      ok('맨 위 [✉️ 메일 보내기]를 누르면 메일 보내기 창', !!(await page.$('.modal #go')));
      await page.evaluate(() => document.querySelectorAll('.modal-bg').forEach((x) => x.remove()));
    }

    section('진단 항목에 실제 에러 내용 (2026-12-15 "로그 에러 내용이 뭔지 잘 모르겠다.. 설명이 있어야 구분 가능")');
    await go(page, '#/report/' + info.evreport); await page.waitForSelector('.ev-line', { timeout: 8000 }).catch(() => {});
    const evs = await page.evaluate(() => [...document.querySelectorAll('.finding')].map((f) => ({ t: (f.querySelector('b') || {}).innerText || '', line: (f.querySelector('.ev-line') || {}).innerText || '', box: !!f.querySelector('details.ev-box'), open: !!f.querySelector('details.ev-box[open]') })));
    const er = evs.find((x) => /^ERROR 이벤트 5건/.test(x.t)) || {};
    ok('ERROR 이벤트 항목 아래에 이벤트 이름·한글 뜻·건수 한 줄이 바로 보임', /wafl\.vol\.full 4건: 볼륨이 가득 차 쓰기 요청을 처리하지 못함 \//.test(er.line) && /secd\.dns\.srv\.lookup\.failed/.test(er.line), evs);
    ok('EMERGENCY/ALERT·헬스 알림 항목에도 한 줄 요약, [로그 근거 보기]는 처음에 접혀 있음', evs.filter((x) => /EMERGENCY|헬스 알림|^ERROR/.test(x.t)).every((x) => x.line && x.box && !x.open) && evs.filter((x) => /EMERGENCY|헬스 알림|^ERROR/.test(x.t)).length === 3, evs);
    await shot3(page, '97_진단항목_한줄요약.png').catch(() => {});
    await page.evaluate(() => { const f = [...document.querySelectorAll('.finding')].find((x) => /^ERROR 이벤트/.test(x.querySelector('b').innerText)); f.querySelector('details.ev-box summary').click(); f.scrollIntoView({ block: 'start' }); window.scrollBy(0, -60); }); await page.waitForTimeout(300);
    const eo = await page.evaluate(() => { const f = [...document.querySelectorAll('.finding')].find((x) => /^ERROR 이벤트/.test(x.querySelector('b').innerText)); const d = f.querySelector('details.ev-box'); return { open: d.open, txt: d.innerText.replace(/\s+/g, ' ') }; });
    ok('[로그 근거 보기]를 누르면 이름별 건수·처음~마지막 시각·노드·대표 메시지(원문)·NetApp 설명', eo.open && /wafl\.vol\.full ERROR 4건 · 2026-12-10 09:00:00 ~ 2026-12-13 09:00:00 · UIE-01, UIE-02/.test(eo.txt) && /Insufficient space on volume data01/.test(eo.txt) && /NetApp 설명 \(원문\)/.test(eo.txt), eo.txt.slice(0, 400));
    await shot3(page, '98_로그근거_펼침_ERROR.png').catch(() => {});
    await page.evaluate(() => { const f = [...document.querySelectorAll('.finding')].find((x) => /헬스 알림/.test(x.querySelector('b').innerText)); f.querySelector('details.ev-box summary').click(); f.scrollIntoView({ block: 'start' }); window.scrollBy(0, -60); }); await page.waitForTimeout(300);
    const ho = await page.evaluate(() => { const f = [...document.querySelectorAll('.finding')].find((x) => /헬스 알림/.test(x.querySelector('b').innerText)); return f.querySelector('details.ev-box').innerText.replace(/\s+/g, ' '); });
    ok('헬스 알림 근거: 알림 ID·대상·원인·설명·조치', /DualPathToDiskShelf_Alert/.test(ho) && /원인: Connection_establishment_error/.test(ho) && /조치: 1\. Connect disk shelf 2/.test(ho), ho.slice(0, 300));
    await shot3(page, '99_로그근거_펼침_헬스알림.png').catch(() => {});
    section('잘리거나 뒤섞인 로그 보정 표시 (2026-12-15 "로그가 중간에 잘리거나 명령어 출력이 뒤섞이거나 … 무시하도록")');
    {
      await go(page, '#/logs/' + info.repaircust);
      await page.evaluate((id) => logDetail(id), info.repairlog); await page.waitForTimeout(700);
      const rb = await page.evaluate(() => { const d = document.querySelector('.modal .repair-box'); if (!d) return null; d.open = true; return d.innerText.replace(/\s+/g, ' '); });
      ok('로그 상세 창에 "🛠 로그 보정" 칸: 옮긴 출력·나눈 줄·뺀 줄이 하나씩 보임', !!rb && /로그 보정/.test(rb) && /옮겨 읽음/.test(rb) && /빼고 읽음/.test(rb) && /줄을 나눠 읽음/.test(rb), rb);
      await shot3(page, '100_로그보정_로그상세.png').catch(() => {});
      await page.evaluate(() => document.querySelectorAll('.modal-bg').forEach((x) => x.remove()));
    }

    section('MRS 수집기(윈도우 프로그램) 안내와 연결된 수집기 목록 (2026-12-15 "netappinspecter를 오프라인시 로그 수집을 위한 수집기 안에 기능으로 구현")');
    {
      await go(page, '#/collect');
      await page.waitForSelector('#col-app h3', { timeout: 8000 }).catch(() => {});
      const ct = await page.evaluate(() => (document.querySelector('#col-app') || {}).innerText || '');
      ok('오프라인 수집함 맨 아래에 MRS 수집기 칸: 자동 올리기·자동 등록 안내와 연결된 수집기 목록', /MRS 수집기/.test(ct) && /자동 등록/.test(ct) && /연결된 수집기/.test(ct), ct.slice(0, 300));
      await shot3(page, '101_오프라인수집함_MRS수집기.png').catch(() => {});
    }

    section('센터(사이트)별 장비 배분 (2026-12-17 "한사이트에 지역별로 센터가 있을 수 있다. 전체유지보수 대상장비를 센터별(사이트)로 배분")');
    {
      await go(page, '#/sitesplit'); await page.waitForSelector('.sp-c', { timeout: 8000 }).catch(() => {});
      const st = await page.evaluate(() => ({ title: document.querySelector('#page-title').innerText, help: (document.querySelector('.sp-help') || {}).innerText || '', cust: document.querySelectorAll('.sp-c').length,
        on: !!document.querySelector('.sp-c.on'), sites: [...document.querySelectorAll('.sp-s')].map((x) => x.innerText.replace(/\s+/g, ' ')), rows: document.querySelectorAll('.sp-t tbody tr[data-e]').length }));
      ok('메뉴 [센터(사이트)별 장비 배분]: 안내·고객 목록·고른 고객의 센터 카드(전체·센터 미지정)·장비 표', st.title === '센터(사이트)별 장비 배분' && /유지보수 대상장비 전체/.test(st.help) && st.cust > 0 && st.on && /^전체/.test(st.sites[0] || '') && /센터 미지정/.test(st.sites[st.sites.length - 1] || ''), st);
      await page.uncheck('#sp-mo').catch(() => {}); await page.waitForTimeout(200);
      await page.click('#sp-addsite'); await page.waitForSelector('.modal input', { timeout: 4000 });
      await page.fill('.modal input', 'UI 시험 센터'); await page.click('.modal .actions .btn.primary'); await page.waitForTimeout(900);
      const s2 = await page.evaluate(() => ({ on: (document.querySelector('.sp-s.on') || {}).innerText || '', t: [...document.querySelectorAll('.toast')].map((x) => x.innerText).join(' ') }));
      ok('[＋ 센터 등록] → 기존 사이트 등록과 같은 사이트가 생기고 그 센터 카드가 골라짐', /UI 시험 센터/.test(s2.on) && /등록했습니다/.test(s2.t), s2);
      await page.click('.sp-s[data-site="all"]'); await page.waitForTimeout(200);
      const n0 = await page.evaluate(() => document.querySelectorAll('.sp-t tbody tr[data-e]').length);
      ok('장비 표에 장비가 보임', n0 > 0, n0);
      const eid = await page.evaluate(() => document.querySelector('.sp-c[data-e]') ? document.querySelector('.sp-c[data-e]').dataset.e : document.querySelector('.sp-t .sp-c').dataset.e);
      await page.click(`.sp-t .sp-c[data-e="${eid}"]`);
      ok('장비를 체크하면 선택 수가 바뀜', (await page.innerText('#sp-n')).trim() === '1');
      const to = await page.evaluate(() => [...document.querySelectorAll('#sp-to option')].find((o) => o.innerText === 'UI 시험 센터').value); await page.selectOption('#sp-to', to);
      await page.click('#sp-move'); await page.waitForTimeout(900);
      const s3 = await page.evaluate((eid) => ({ t: [...document.querySelectorAll('.toast')].map((x) => x.innerText).join(' '), sel: (document.querySelector(`.sp-one[data-e="${eid}"]`) || {}).selectedOptions?.[0]?.innerText || '' }), eid);
      ok("[이 센터로 옮기기] → '1대를 …(으)로 옮겼습니다', 장비 줄의 센터가 바뀜", /1대를 'UI 시험 센터'/.test(s3.t) && s3.sel === 'UI 시험 센터', s3);
      await page.selectOption(`.sp-one[data-e="${eid}"]`, '0'); await page.waitForTimeout(900);
      ok('줄의 센터 칸에서 한 대씩 바꿀 수 있음 (센터 미지정으로)', await page.evaluate((eid) => document.querySelector(`.sp-one[data-e="${eid}"]`).value === '0', eid));
      await shot3(page, '102_센터별장비배분.png').catch(() => {});
      await go(page, '#/customers'); ok('고객 현황에 [센터별 장비 배분] 버튼', await page.evaluate(() => !!document.querySelector('a[href="#/sitesplit"].btn')));
    }

    section('사용 기록 모니터링 (2026-12-19 "클릭위치마다 로그를남겨 데이타를 누적한다... 관리자만 볼수 있도록... 일/주/월/년간을 모니터링... 파일을 db에 보관하고 다운로드")');
    {
      await page.evaluate(() => CLK.flush()); await page.waitForTimeout(1200);
      const hid = await page.evaluate(() => { const r = S.me.role; const out = {}; for (const x of ['manager', 'engineer', 'viewer']) { S.me.role = x; out[x] = navHtml().includes('#/usage'); } S.me.role = r; out.admin = navHtml().includes('#/usage'); return out; });
      ok('메뉴 [사용 기록 모니터링]은 관리자에게만 보임 (팀장·엔지니어·조회자에게는 없음)', hid.admin && !hid.manager && !hid.engineer && !hid.viewer, hid);
      await go(page, '#/usage'); await page.waitForSelector('.us-chart rect', { timeout: 8000 }).catch(() => {});
      const st = await page.evaluate(() => ({ title: document.querySelector('#page-title').innerText, tabs: [...document.querySelectorAll('[data-ut]')].map((b) => b.innerText), kpi: [...document.querySelectorAll('.us-k')].map((k) => k.innerText.replace(/\s+/g, ' ')),
        bars: document.querySelectorAll('.us-chart rect').length, per: [...document.querySelectorAll('[data-per]')].map((b) => b.innerText), pages: document.querySelectorAll('.us-list li').length, heat: document.querySelectorAll('.us-heat i').length, map: !!document.querySelector('#us-map') }));
      ok('모니터링 화면: 탭 3개(모니터링·클릭 원본·보관 파일 · 설정), 일·주·월·년, 지표 5개, 주 막대 7개, 화면별 목록, 요일×시간 7×24, 클릭 위치 지도', st.title === '사용 기록 모니터링' && st.tabs.join('|') === '모니터링|클릭 원본|보관 파일 · 설정' && st.per.join('') === '일주월년' && st.kpi.length === 5 && st.bars === 7 && st.pages > 0 && st.heat === 168 && st.map, st);
      const n0 = await page.evaluate(() => +document.querySelector('.us-k [data-count]').dataset.count);
      ok('지금까지 이 시험에서 누른 클릭이 쌓여 있음 (화면이 몇 초마다 보냄)', n0 > 20, n0);
      await shot3(page, '103_사용기록_모니터링_주.png').catch(() => {});
      for (const [k, want] of [['day', 24], ['month', new Date(new Date().getFullYear(), new Date().getMonth() + 1, 0).getDate()], ['year', 12]]) {
        await page.click(`[data-per="${k}"]`); await page.waitForTimeout(900);
        const b = await page.evaluate(() => document.querySelectorAll('.us-chart rect').length); ok(`[${k === 'day' ? '일' : k === 'month' ? '월' : '년'}] 막대 ${want}개`, b === want, b);
      }
      const r1 = await page.innerText('.us-range'); await page.click('#us-prev'); await page.waitForTimeout(900); const r2 = await page.innerText('.us-range');
      ok('◀ 앞 기간으로 옮김 (년 → 작년)', r1 !== r2 && +r2.slice(0, 4) === +r1.slice(0, 4) - 1, [r1, r2]);
      await page.click('#us-today'); await page.click('[data-per="week"]'); await page.waitForTimeout(900);
      await page.click('.us-pg'); await page.waitForTimeout(900);
      ok('화면 이름을 누르면 그 화면만 보기', (await page.evaluate(() => document.querySelector('#us-page').value)) !== '', await page.evaluate(() => document.querySelector('#us-page').value));
      await page.selectOption('#us-page', ''); await page.waitForTimeout(900);
      await page.click('[data-ut="raw"]'); await page.waitForSelector('#ur-q', { timeout: 6000 });
      await page.click('#ur-q'); await page.fill('#ur-q', '비밀값XYZ'); await page.click('#ur-go'); await page.waitForTimeout(800);
      await page.evaluate(() => CLK.flush()); await page.waitForTimeout(1200);
      const leak = await page.evaluate(async () => { const r = await api('usage/raw?q=' + encodeURIComponent('XYZ')); return r.total; });
      const inp = await page.evaluate(async () => (await api('usage/raw?q=' + encodeURIComponent('입력칸'))).rows.map((r) => r.target));
      ok('입력칸에 적은 값은 기록에 남지 않고 칸 이름만 남음', leak === 0 && inp.some((t) => /누른 곳·화면·사용자 찾기/.test(t)), [leak, inp.slice(0, 3)]);
      await page.fill('#ur-q', '센터 등록'); await page.click('#ur-go'); await page.waitForTimeout(900);
      const raw = await page.evaluate(() => [...document.querySelectorAll('#us-body tbody tr')].map((t) => t.innerText.replace(/\s+/g, ' ')));
      ok('클릭 원본: 앞에서 누른 [＋ 센터 등록]이 시각·사용자·화면·위치와 함께 보임', raw.some((t) => /센터 등록/.test(t) && /센터\(사이트\)별 장비 배분/.test(t) && /\d+,\d+/.test(t)), raw.slice(0, 3));
      await shot3(page, '104_사용기록_클릭원본.png').catch(() => {});
      await page.click('[data-ut="files"]'); await page.waitForSelector('#uf-make', { timeout: 6000 });
      await page.click('#uf-make'); await page.waitForTimeout(1500);
      const fl = await page.evaluate(() => ({ rows: [...document.querySelectorAll('#us-body tbody tr')].map((t) => t.innerText.replace(/\s+/g, ' ')), href: (document.querySelector('#us-body a[href*="usage/files/"]') || {}).href || '' }));
      ok('[파일 만들어 DB 에 보관] → 목록에 엑셀 파일과 내려받기 단추', fl.rows.some((t) => /MRS사용기록_.*\.xlsx/.test(t) && /직접/.test(t)) && /download/.test(fl.href), fl);
      const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 10000 }), page.click('#us-body a[href*="usage/files/"]')]);
      const dlb = require('fs').readFileSync(await dl.path()); // (이 시험 브라우저는 모든 내려받기 이름을 'download' 로 보여 줌 — 파일 이름 머리는 e2e 시험이 확인)
      ok('내려받기 → 엑셀(xlsx, zip 꼴) 파일이 받아짐', dlb.length > 1000 && dlb.slice(0, 2).toString() === 'PK', dlb.length);
      await shot3(page, '105_사용기록_보관파일_설정.png').catch(() => {});
      await page.click('[data-ut="mon"]'); await page.waitForTimeout(900);
    }

    section('QR 로 점검 건 보기 · 스캔 올리면 QR 자동 인식 (2026-12-19 "핸드폰 카메라로 qr을 찍으면 파일을 보거나 다운로드… 스캔을 해서 올리면 해당 고객 점검 했던 해당일시를 인지" · 답 "휴대폰 로그인 필수,서명본 그리고 무료판독기")');
    {
      const Q = await new Promise((res) => { let buf = ''; const on = (d) => { buf += d; const i = buf.indexOf('\n'); if (i >= 0) { site.stdout.off('data', on); try { res(JSON.parse(buf.slice(0, i))); } catch (e) { res({ err: buf }); } } }; site.stdout.on('data', on); site.stdin.write('qr\n'); }), F = Q.files || {};
      ok('시험 준비: 확정한 서명 확인 보고서와 그 PDF 로 만든 스캔 파일(사진·JPEG PDF·Flate PDF)', Q.no && F.png && F.jpgpdf && F.flatepdf && F.digital, Q);
      const asFile = (f) => [{ name: path.basename(f), mimeType: /\.pdf$/i.test(f) ? 'application/pdf' : 'image/png', buffer: require('fs').readFileSync(f) }]; // 한글 경로를 그대로 주면 이 시험 브라우저가 파일을 안 넣음
      const tryScan = async (file) => {
        await go(page, '#/dashboard'); await page.waitForSelector('#dash-scan2', { state: 'attached', timeout: 8000 });
        await page.setInputFiles('#dash-scan2', asFile(file));
        await page.waitForSelector('.modal', { timeout: 20000 });
        const t = (await page.innerText('.modal')).replace(/\s+/g, ' ');
        const def = await page.evaluate(() => (document.querySelector('.modal [name=sc-k]:checked') || {}).value || '');
        return { t, def };
      };
      const close = async () => { await page.evaluate(() => document.querySelectorAll('.modal-bg').forEach((m) => m.remove())); };
      for (const [k, nm] of [['png', '사진(PNG) 속 QR'], ['jpgpdf', '스캐너식 PDF(JPEG 그림) 속 QR'], ['flatepdf', '흑백 PDF(Flate 그림) 속 QR'], ['digital', 'MRS 가 만든 PDF 그대로']]) {
        const r = await tryScan(F[k]);
        ok(`${nm} → 확인 창: 고객·보고서 번호·점검일, 기본은 종이 서명본`, /스캔 등록 확인/.test(r.t) && r.t.includes('화면QR고객') && r.t.includes(Q.no) && r.t.includes(Q.date) && r.def === 'sign', [r.def, r.t.slice(0, 300)]);
        if (k === 'png') { ok('사진은 브라우저 판독기(jsQR)로 읽었다고 표시', /스캔 속 QR에서 찾았습니다/.test(r.t), r.t.slice(0, 120)); await page.waitForTimeout(700); await shot3(page, '110_QR_스캔등록_확인창.png').catch(() => {}); }
        await close();
      }
      { const r = await page.evaluate(async () => { const b = await (await fetch('assets/vendor/jsqr/jsQR.js')).text(); return b.length > 100000 && typeof window.jsQR === 'function'; }); ok('무료 판독기(jsQR)는 스캔을 올릴 때 불러옴 (윈도우 크롬에 내장 판독기 없어도 됨)', r); }
      await go(page, '#/dashboard'); await page.setInputFiles('#dash-scan2', asFile(F.blank)); await page.waitForSelector('.modal', { timeout: 20000 });
      const pk = (await page.innerText('.modal')).replace(/\s+/g, ' ');
      ok('QR 이 없는 사진 → 직접 고르기 창 (고객 → 점검 건)', /어느 고객 · 점검 건의 스캔인가요/.test(pk) && /찾지 못했습니다/.test(pk), pk.slice(0, 200));
      await page.selectOption('#sp-c', String(Q.customer)); await page.waitForSelector('[name=sp-r]', { timeout: 8000 });
      const pr = (await page.innerText('#sp-r')).replace(/\s+/g, ' ');
      ok('고객을 고르면 그 고객의 점검 건과 등록 방법이 나옴', pr.includes(Q.no) && /고객 스캔 파일로 보관/.test(pr), pr.slice(0, 200));
      await shot3(page, '111_QR_못읽으면_직접고르기.png').catch(() => {}); await close();
      // 확인 창 [종이 서명본으로 올리기] → 보고서 화면의 원래 [종이 서명본 올리기] 창에 파일이 들어가 있음 → 올리면 서명 완료
      await tryScan(F.png); await page.click('#sc-go'); await page.waitForSelector('#sp-go', { timeout: 15000 });
      const sp = (await page.innerText('.modal')).replace(/\s+/g, ' ');
      ok('[종이 서명본으로 올리기] → 그 점검 건 화면의 종이 서명본 창, 파일이 이미 들어가 있음', (await page.evaluate(() => location.hash)) === '#/report/' + Q.report && /종이 서명본 올리기/.test(sp) && sp.includes('서명본사진.png'), sp.slice(0, 200));
      await page.uncheck('#sp-send'); await page.click('#sp-go'); await page.waitForTimeout(2500);
      const st = await page.evaluate(async (id) => (await api('reports/' + id)).sign_status, Q.report);
      ok('올리면 서명 완료 (원래 길·규칙 그대로)', st === 'done', st);
      // 휴대폰: 카메라로 찍은 주소를 로그인 없이 열면 → 로그인 → 그 점검 건 파일 화면
      const mctx = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, timezoneId: 'Asia/Seoul', locale: 'ko-KR', serviceWorkers: 'block' });
      await mctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, (r) => r.abort()); const mp = await mctx.newPage(); const merr = []; mp.on('pageerror', (e) => merr.push(e.message));
      await mp.goto(info.base + '#/qr/' + Q.no); await mp.waitForSelector('#lg-u', { timeout: 15000 });
      ok('휴대폰으로 QR 주소를 열면 먼저 로그인 화면 (로그인 필수)', (await mp.$('.qr-page')) === null);
      await mp.fill('#lg-u', 'admin'); await mp.fill('#lg-p', info.pw); await mp.click('#login-form button');
      await mp.waitForSelector('.qr-page', { timeout: 15000 }); await mp.waitForTimeout(500);
      const mt = (await mp.innerText('.qr-page')).replace(/\s+/g, ' ');
      const links = await mp.$$eval('.qr-file a', (a) => a.map((x) => x.innerText.trim()));
      ok('로그인하면 바로 그 점검 건: 고객·보고서 번호·점검일·파일(보기·내려받기)', mt.includes('화면QR고객') && mt.includes(Q.no) && mt.includes(Q.date) && links.filter((x) => x === '내려받기').length >= 3 && links.includes('보기') && /종이 스캔/.test(mt), [links, mt.slice(0, 300)]);
      const wide = await mp.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1 && [...document.querySelectorAll('.qr-file')].every((f) => f.getBoundingClientRect().right <= f.closest('.card').getBoundingClientRect().right + 1));
      ok('휴대폰 폭에서 옆으로 넘치지 않음 (파일 줄이 카드 안에 들어감)', wide);
      if (process.env.UI_SHOTS) await mp.screenshot({ path: path.join(process.env.UI_SHOTS, '112_휴대폰_QR로연_점검건.png'), fullPage: true });
      const href = await mp.$eval('.qr-file a[download]', (a) => a.href); const st2 = await mp.evaluate(async (u) => (await fetch(u)).status, href);
      ok('휴대폰에서 [내려받기] 주소가 열림', st2 === 200, st2);
      ok('휴대폰 화면 스크립트 오류 없음', merr.length === 0, merr.join(' / '));
      await mctx.close();
    }

    section('계절 · 명절 테마 (2026-12-20 "1월~12월, 구정(전7일부터), 추석(전7일부터), 크리스마스(전7일부터), 창립기념일 11월2일(1일전)… 자동으로 바뀌도록")');
    {
      const keyOf = await page.evaluate(() => Object.fromEntries(['2026-12-17', '2026-12-18', '2026-12-25', '2026-12-26', '2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03', '2027-01-30', '2027-01-31', '2027-02-08', '2027-02-09', '2026-09-17', '2026-09-18', '2026-09-26', '2026-09-27', '2033-01-23', '2033-01-24', '2033-02-01', '2033-02-02', '2026-03-15', '2026-07-01', '2035-02-01', '2025-10-07', '2025-10-08', '2050-01-15', '2050-01-24', '2050-01-25'].map((d) => [d, seasonKeyFor(d)])));
      const want = { '2026-12-17': 'm12', '2026-12-18': 'xmas', '2026-12-25': 'xmas', '2026-12-26': 'm12', '2026-10-31': 'm10', '2026-11-01': 'found', '2026-11-02': 'found', '2026-11-03': 'm11', '2027-01-30': 'm1', '2027-01-31': 'seol', '2027-02-08': 'seol', '2027-02-09': 'm2', '2026-09-17': 'm9', '2026-09-18': 'chuseok', '2026-09-26': 'chuseok', '2026-09-27': 'm9', '2033-01-23': 'm1', '2033-01-24': 'seol', '2033-02-01': 'seol', '2033-02-02': 'm2', '2026-03-15': 'm3', '2026-07-01': 'm7', '2035-02-01': 'seol', '2025-10-07': 'chuseok', '2025-10-08': 'm10', '2050-01-15': 'm1', '2050-01-24': 'seol', '2050-01-25': 'm1' };
      ok('날짜별 테마 (2.6.0 PMS 와 같게): 크리스마스 12/18~25, 창립 11/1~2, 설·추석 7일 전~다음 날(2025~2050), 그 밖은 월', JSON.stringify(keyOf) === JSON.stringify(want), keyOf);
      const dd = await page.evaluate(() => ['2026-12-18', '2026-12-22', '2026-12-24', '2026-12-25', '2027-09-14', '2027-09-15', '2027-09-16', '2026-11-01', '2026-11-02', '2026-12-10'].map(seasonDday));
      ok('D-day: "크리스마스 D-7·D-3", "내일은 크리스마스입니다", "오늘은 크리스마스입니다", 추석 전날·당일·다음 날, 창립 하루 전·당일, 평소엔 없음', JSON.stringify(dd) === JSON.stringify(['크리스마스 D-7', '크리스마스 D-3', '내일은 크리스마스입니다', '오늘은 크리스마스입니다', '내일은 추석입니다', '오늘은 추석입니다', '추석 다음 날입니다', '내일은 창립기념일입니다', '오늘은 창립기념일입니다', '']), dd);
      ok('한국 시각 기준: 미국 시각으로 12/17 오전 10:30(= 한국 12/18 00:30)이면 크리스마스', await page.evaluate(() => seasonKeyFor(seasonToday(Date.parse('2026-12-17T15:30:00Z')))) === 'xmas');
      // 날이 바뀌면 다시 열지 않아도 저절로: 한국 시각 12/17 23:55 에 열어 둔 대시보드가 12/18 이 되면 크리스마스로
      const sctx = await browser.newContext({ viewport: { width: 1400, height: 900 }, timezoneId: 'America/New_York', locale: 'ko-KR', serviceWorkers: 'block' });
      await sctx.route(/^https?:\/\/(?!127\.0\.0\.1)/, (r) => r.abort()); const sp = await sctx.newPage(); const serr = []; sp.on('pageerror', (e) => serr.push(e.message));
      await sp.clock.install({ time: new Date('2026-12-17T23:50:00+09:00') });
      await sp.goto(info.base); await sp.waitForSelector('#lg-u');
      ok('로그인 화면에도 테마 (12/17 = 12월 겨울 띠)', (await sp.$eval('.login', (e) => e.classList.contains('ssn-on'))) && /12월/.test(await sp.innerText('.ssn-ribbon')));
      await sp.fill('#lg-u', 'admin'); await sp.fill('#lg-p', info.pw); await sp.click('#login-form button');
      await sp.waitForSelector('.ssn-banner', { timeout: 15000 });
      const b1 = await sp.$eval('.ssn-banner', (e) => e.dataset.ssn);
      await sp.clock.runFor(12 * 60e3); await sp.waitForTimeout(800);
      const b2 = await sp.$eval('.ssn-banner', (e) => e.dataset.ssn).catch(() => '');
      const bt = (await sp.innerText('.ssn-banner')).replace(/\s+/g, ' ');
      ok('띠: 오른쪽 위 큰 월 숫자 "12 DECEMBER", 이달의 업무 한 줄, D-day "크리스마스 D-7", 전구 줄', /12 DECEMBER/.test(bt) && /이달의 업무\s*연간 점검 보고서 정리/.test(bt) && /크리스마스 D-7/.test(bt) && (await sp.$('.ssn-banner .ssn-lights')) !== null, bt);
      ok('대시보드 맨 위 띠가 자정을 넘기면 새로 고치지 않아도 바뀜 (m12 → xmas), 위 흰 띠 아래 색 줄도', b1 === 'm12' && b2 === 'xmas' && (await sp.evaluate(() => document.documentElement.dataset.season)) === 'xmas', [b1, b2]);
      const lay = await sp.evaluate(() => { const b = document.querySelector('.ssn-banner').getBoundingClientRect(), h = document.querySelector('.dash-head').getBoundingClientRect(); return b.height <= 150 && h.top >= b.bottom; });
      ok('띠는 높이 150px 이하, 업무 단추 줄 위에 있음 (업무 화면을 가리지 않음)', lay);
      await sp.click('#season-btn'); await sp.waitForSelector('.ssn-pick');
      ok('설정 창: 16가지 테마 둘러보기 + 기간(크리스마스 12/18 ~ 12/25)', (await sp.$$('.ssn-pick [data-pick]')).length === 16 && /12\/18 ~ 12\/25/.test(await sp.innerText('.ssn-pick')));
      await sp.click('[data-pick="chuseok"]'); await sp.waitForTimeout(300);
      ok('둘러보기를 누르면 띠가 그 테마로 (미리보기 표시)', (await sp.$eval('.ssn-banner', (e) => e.dataset.ssn)) === 'chuseok' && /미리보기/.test(await sp.innerText('.ssn-banner')));
      if (process.env.UI_SHOTS) await sp.screenshot({ path: path.join(process.env.UI_SHOTS, '120_계절테마_설정창.png') });
      await sp.click('#ssn-today'); await sp.uncheck('#ssn-on'); await sp.waitForTimeout(300);
      ok('끄면 띠·색 줄이 사라지고, 새로 열어도 꺼진 채 (이 PC 에 저장)', (await sp.$('.ssn-banner')) === null && !(await sp.evaluate(() => document.documentElement.dataset.season)));
      await sp.click('.modal [data-close]'); await sp.reload(); await sp.waitForSelector('.dash-head', { timeout: 15000 });
      ok('새로 고친 뒤에도 꺼져 있고 [테마] 단추로 다시 켤 수 있음', (await sp.$('.ssn-banner')) === null && (await sp.$('#season-btn')) !== null);
      await sp.click('#season-btn'); await sp.check('#ssn-on'); await sp.waitForTimeout(300);
      ok('다시 켜면 오늘 테마 띠가 돌아옴', (await sp.$eval('.ssn-banner', (e) => e.dataset.ssn).catch(() => '')) === 'xmas');
      ok('테마 화면 스크립트 오류 없음', serr.length === 0, serr.join(' / '));
      await sctx.close();
    }

    ok('시험 내내 스크립트 오류·서버 오류 없음', errs.length === 0 && m.errs.length === 0, errs.concat(m.errs).join(' / '));
  } catch (e) { fail++; console.log('  FAIL 시험이 중간에 멈춤: ' + e.message); }
  console.log(`\n${n} 개 중 ${n - fail} 개 통과` + (fail ? `, ${fail} 개 실패` : ''));
  await done(fail ? 1 : 0);
})();
