/* MRS 화면 · 계절·명절 테마 (MRS 2.5.0)
   사용자 요청 2026-12-20 "메인화면을 1월~12월, 구정(전7일부터), 추석(전7일부터), 크리스마스(전7일부터), 창립기념일 11월2일(1일전)에
   축하와 기념, 해당월을 상징하는 화면 디자인으로 해주고 자동으로 바뀌도록 해줘".
   - 날짜는 보는 PC 의 시간대와 상관없이 한국 시각(UTC+9)으로 셉니다. 10분마다 다시 보고, 날이 바뀌어 테마가 달라지면 저절로 바꿉니다.
   - 명절·기념일이 월 테마보다 먼저입니다: 크리스마스 12/18~12/25, 창립기념일 11/1~11/2, 설·추석은 당일 7일 전부터 연휴 마지막 날(대체공휴일 포함)까지.
   - 대시보드 맨 위 띠, 로그인 화면 배경·띠, 위쪽 흰 띠 아래 가는 색 줄에만 씁니다. 업무 화면(표·입력칸)에는 손대지 않습니다.
   - 외부 그림·CDN 없이 SVG 와 CSS 로만 그립니다. 끄기는 이 PC(브라우저)마다 저장합니다(localStorage "mrs-season-off").
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

/* 설·추석 양력 날짜 (한국천문연구원 음력 자료 기준, 2026~2035) — [당일, 연휴 마지막 날(대체공휴일 포함)].
   설날·추석 연휴가 일요일이나 다른 공휴일과 겹치면 연휴 다음 첫 평일이 대체공휴일입니다(관공서의 공휴일에 관한 규정 제3조).
   2036년부터는 이 표에 한 줄씩 더하면 됩니다. 표에 없는 해에는 설·추석 테마 없이 월 테마만 나옵니다. */
const SEASON_LUNAR = {
  2026: { seol: ["2026-02-17", "2026-02-18"], chuseok: ["2026-09-25", "2026-09-26"] },
  2027: { seol: ["2027-02-07", "2027-02-09"], chuseok: ["2027-09-15", "2027-09-16"] },
  2028: { seol: ["2028-01-27", "2028-01-28"], chuseok: ["2028-10-03", "2028-10-05"] },
  2029: { seol: ["2029-02-13", "2029-02-14"], chuseok: ["2029-09-22", "2029-09-24"] },
  2030: { seol: ["2030-02-03", "2030-02-05"], chuseok: ["2030-09-12", "2030-09-13"] },
  2031: { seol: ["2031-01-23", "2031-01-24"], chuseok: ["2031-10-01", "2031-10-02"] },
  2032: { seol: ["2032-02-11", "2032-02-12"], chuseok: ["2032-09-19", "2032-09-21"] },
  2033: { seol: ["2033-01-31", "2033-02-02"], chuseok: ["2033-09-08", "2033-09-09"] },
  2034: { seol: ["2034-02-19", "2034-02-21"], chuseok: ["2034-09-27", "2034-09-28"] },
  2035: { seol: ["2035-02-08", "2035-02-09"], chuseok: ["2035-09-16", "2035-09-18"] },
};
const SEASON_PRE_DAYS = 7; // 설·추석·크리스마스: 7일 전부터

// 한국 시각의 오늘 'YYYY-MM-DD'
function seasonToday(now) { const d = new Date((now === undefined ? Date.now() : +now) + 9 * 3600e3); return d.toISOString().slice(0, 10); }
function seasonAddDays(ymd, n) { const d = new Date(ymd + "T00:00:00Z"); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
// 오늘(한국 시각 'YYYY-MM-DD')에 맞는 테마 이름: 명절·기념일 → 월 (m1 ~ m12)
function seasonKeyFor(ymd) {
  const y = +ymd.slice(0, 4), md = ymd.slice(5);
  if (md >= "12-18" && md <= "12-25") return "xmas";
  if (md >= "11-01" && md <= "11-02") return "found";
  for (const yy of [y, y + 1]) { const L = SEASON_LUNAR[yy]; if (!L) continue;
    for (const k of ["seol", "chuseok"]) { const [day, end] = L[k]; if (ymd >= seasonAddDays(day, -SEASON_PRE_DAYS) && ymd <= end) return k; } }
  return "m" + (+ymd.slice(5, 7));
}

/* 테마 그림 (viewBox 0 0 200 120). 모두 손으로 그린 SVG 입니다 */
const SSN_ART = (() => {
  const flower = (x, y, r, c, core) => { let s = ""; for (let i = 0; i < 5; i++) { const a = i * 72 * Math.PI / 180; s += `<circle cx="${(x + Math.sin(a) * r).toFixed(1)}" cy="${(y - Math.cos(a) * r).toFixed(1)}" r="${r * .9}" fill="${c}"/>`; } return s + `<circle cx="${x}" cy="${y}" r="${r * .55}" fill="${core}"/>`; };
  const maple = (x, y, s, c, rot) => `<path transform="translate(${x} ${y}) rotate(${rot}) scale(${s})" fill="${c}" d="M0-20 4-9 12-13 9-3 19 0 9 4 12 13 2 8 1 20h-2L-2 8-12 13-9 4-19 0-9-3-12-13-4-9Z"/>`;
  const ginkgo = (x, y, s, c, rot) => `<g transform="translate(${x} ${y}) rotate(${rot}) scale(${s})"><path fill="${c}" d="M0 0C-14-6-20-18-16-26-8-30 8-30 16-26 20-18 14-6 0 0Z"/><path d="M0 0 0 9" stroke="${c}" stroke-width="2"/><path d="M0-27 0-15" stroke="rgba(255,255,255,.55)" stroke-width="1.4"/></g>`;
  const tree = (x, y, s, c) => `<g transform="translate(${x} ${y}) scale(${s})"><path fill="${c}" d="M0-44 14-22H7L20-4H9L24 14H-24L-9-4H-20L-7-22H-14Z"/><rect x="-3" y="14" width="6" height="8" fill="#6b4a2f"/></g>`;
  const snowcap = (x, y, s) => `<g transform="translate(${x} ${y}) scale(${s})" fill="#fff"><path d="M0-44 8-31-8-31Z"/><path d="M-8-22 8-22 11-18-11-18Z" opacity=".85"/><path d="M-13-4 13-4 16 0-16 0Z" opacity=".75"/></g>`;
  return {
    m1: `<defs><linearGradient id="s1g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffd27a"/><stop offset="1" stop-color="#ff8c42"/></linearGradient></defs>
      <g class="ssn-spin" style="transform-origin:100px 92px">${Array.from({ length: 12 }, (_, i) => `<path d="M100 92 ${(100 + Math.cos(i * 30 * Math.PI / 180) * 90).toFixed(1)} ${(92 - Math.sin(i * 30 * Math.PI / 180) * 90).toFixed(1)}" stroke="rgba(255,220,150,.35)" stroke-width="5"/>`).join("")}</g>
      <circle cx="100" cy="92" r="34" fill="url(#s1g)"/><path d="M0 120 0 96 30 74 55 92 82 66 118 94 146 70 178 90 200 80 200 120Z" fill="#17324f"/><path d="M0 120 0 104 40 90 80 106 120 92 160 106 200 96 200 120Z" fill="#0d2238"/>`,
    m2: `<path d="M8 112C40 92 60 80 92 58S150 26 196 14" stroke="#5a3b2b" stroke-width="5" fill="none" stroke-linecap="round"/><path d="M92 58C100 80 98 96 112 108M140 38C150 52 168 56 182 54" stroke="#5a3b2b" stroke-width="3" fill="none" stroke-linecap="round"/>
      ${flower(56, 82, 7, "#f7b7c9", "#d9466f")}${flower(100, 52, 8, "#fff0f4", "#e0577d")}${flower(140, 36, 7, "#f7b7c9", "#d9466f")}${flower(112, 104, 6, "#fff0f4", "#e0577d")}${flower(178, 50, 6, "#f7b7c9", "#d9466f")}${flower(172, 20, 5, "#fff0f4", "#e0577d")}`,
    m3: `<path d="M0 120 0 92C40 78 80 84 110 92S170 96 200 84V120Z" fill="#8cc96a"/><path d="M0 120 0 104C50 96 100 112 200 100V120Z" fill="#5fae4b"/>
      ${[[40, 88], [92, 90], [150, 92]].map(([x, y]) => `<g class="ssn-sway" style="transform-origin:${x}px ${y}px"><path d="M${x} ${y}V${y - 26}" stroke="#3f8a35" stroke-width="3"/><path d="M${x} ${y - 20}C${x - 18} ${y - 30} ${x - 22} ${y - 14} ${x} ${y - 14}Z" fill="#6cc04a"/><path d="M${x} ${y - 24}C${x + 18} ${y - 36} ${x + 24} ${y - 18} ${x} ${y - 18}Z" fill="#7ed957"/></g>`).join("")}
      ${[[118, 40], [128, 30], [140, 44], [170, 28], [182, 40], [64, 36], [74, 26]].map(([x, y]) => flower(x, y, 3.6, "#ffd43b", "#f08c00")).join("")}`,
    m4: `<path d="M200 6C160 20 120 26 70 50S20 90 0 96" stroke="#6b4a3a" stroke-width="5" fill="none" stroke-linecap="round"/><path d="M120 28C128 46 146 54 166 52M70 50C76 66 70 80 60 92" stroke="#6b4a3a" stroke-width="3" fill="none" stroke-linecap="round"/>
      ${[[150, 18, 9], [120, 28, 8], [96, 40, 9], [70, 50, 8], [44, 68, 7], [166, 52, 8], [62, 90, 7], [180, 10, 7], [138, 44, 6]].map(([x, y, r], i) => flower(x, y, r, i % 2 ? "#ffd1dc" : "#ffb3c6", "#ff7aa2")).join("")}`,
    m5: `<path d="M70 118C72 90 74 70 78 54M126 118C124 92 120 76 116 60" stroke="#3f8a35" stroke-width="4" fill="none"/><path d="M74 92C58 84 52 72 54 64 66 70 72 80 74 92ZM124 96C140 88 146 76 144 68 132 74 126 84 124 96Z" fill="#5fae4b"/>
      ${[[78, 44], [116, 50]].map(([x, y]) => `<g transform="translate(${x} ${y})"><path d="M-16 6C-20-6-14-18-4-16 0-24 10-22 12-14 22-16 24-2 16 8Z" fill="#e8384f"/><path d="M-12 4C-12-4-6-10 0-8 4-14 10-10 10-4 16-4 16 4 12 8Z" fill="#ff6b81"/><path d="M-12 8 12 8 8 18-8 18Z" fill="#3f8a35"/></g>`).join("")}
      <path d="M150 30l4 8 9 1-7 6 2 9-8-5-8 5 2-9-7-6 9-1Z" fill="#ffd43b"/>`,
    m6: `${[[56, 66, 26], [110, 54, 30], [158, 72, 22]].map(([x, y, r], j) => { let s = `<circle cx="${x}" cy="${y}" r="${r}" fill="${["#8fb3ff", "#b197fc", "#74c0fc"][j]}"/>`; for (let i = 0; i < 14; i++) { const a = i * 2.39, d = Math.sqrt(i / 14) * r * .85; s += flower(+(x + Math.cos(a) * d).toFixed(1), +(y + Math.sin(a) * d).toFixed(1), r * .13, ["#dbe4ff", "#e5dbff", "#d0ebff"][(i + j) % 3], ["#5c7cfa", "#845ef7", "#339af0"][j]); } return s; }).join("")}
      <path d="M30 104C50 86 70 96 80 108ZM124 102C140 82 168 90 176 106Z" fill="#40916c"/>`,
    m7: `<circle cx="160" cy="30" r="18" fill="#ffd43b"/><circle cx="160" cy="30" r="26" fill="none" stroke="rgba(255,212,59,.45)" stroke-width="4"/>
      <path d="M70 76 70 34 96 74ZM66 76 66 40 46 74Z" fill="#fff"/><path d="M40 78H104L94 90H50Z" fill="#e8590c"/>
      <g class="ssn-wave"><path d="M-40 94C-20 86 0 102 20 94S60 86 80 94 120 102 140 94 180 86 200 94 240 102 260 94V120H-40Z" fill="#4dabf7"/></g><g class="ssn-wave b"><path d="M-40 104C-20 96 0 112 20 104S60 96 80 104 120 112 140 104 180 96 200 104 240 112 260 104V120H-40Z" fill="#1c7ed6"/></g>`,
    m8: `<path d="M100 118V64" stroke="#2b8a3e" stroke-width="5"/><path d="M100 96C80 92 70 80 72 72 86 76 96 86 100 96ZM100 86C120 82 130 70 128 62 114 66 104 76 100 86Z" fill="#40c057"/>
      <g class="ssn-spin slow" style="transform-origin:100px 46px">${Array.from({ length: 16 }, (_, i) => `<ellipse cx="100" cy="18" rx="6" ry="14" fill="${i % 2 ? "#fcc419" : "#fab005"}" transform="rotate(${i * 22.5} 100 46)"/>`).join("")}</g>
      <circle cx="100" cy="46" r="15" fill="#7c4a1e"/><circle cx="100" cy="46" r="10" fill="#5c3613"/>
      <g transform="translate(160 84) scale(.6)"><path d="M0 60V8" stroke="#2b8a3e" stroke-width="5"/>${Array.from({ length: 12 }, (_, i) => `<ellipse cx="0" cy="-18" rx="6" ry="13" fill="#fcc419" transform="rotate(${i * 30})"/>`).join("")}<circle r="13" fill="#7c4a1e"/></g>`,
    m9: `<path d="M0 120V100C60 92 140 96 200 104V120Z" fill="#c9a86a"/>
      ${[[40, 100, 50, "#ff8fab"], [78, 104, 36, "#fff"], [120, 102, 54, "#f06595"], [160, 104, 40, "#ffc9de"]].map(([x, y, h, c]) => `<g class="ssn-sway" style="transform-origin:${x}px ${y}px"><path d="M${x} ${y}C${x + 4} ${y - h / 2} ${x - 4} ${y - h * .7} ${x} ${y - h}" stroke="#5c940d" stroke-width="2" fill="none"/>${Array.from({ length: 8 }, (_, i) => `<ellipse cx="${x}" cy="${y - h - 9}" rx="4" ry="9" fill="${c}" transform="rotate(${i * 45} ${x} ${y - h})"/>`).join("")}<circle cx="${x}" cy="${y - h}" r="4" fill="#fcc419"/></g>`).join("")}
      <g class="ssn-fly"><path d="M150 22h26" stroke="#5c3d2e" stroke-width="3" stroke-linecap="round"/><ellipse cx="158" cy="16" rx="8" ry="4" fill="rgba(200,230,255,.85)"/><ellipse cx="158" cy="28" rx="8" ry="4" fill="rgba(200,230,255,.85)"/><ellipse cx="166" cy="15" rx="7" ry="3.5" fill="rgba(200,230,255,.7)"/><ellipse cx="166" cy="29" rx="7" ry="3.5" fill="rgba(200,230,255,.7)"/></g>`,
    m10: `${maple(60, 56, 2.1, "#e8590c", -12)}${maple(124, 44, 1.7, "#d9480f", 18)}${maple(160, 86, 1.4, "#f59f00", -30)}${maple(96, 96, 1.1, "#c92a2a", 40)}${maple(30, 100, .9, "#f76707", 10)}`,
    m11: `${ginkgo(70, 70, 1.9, "#fab005", -20)}${ginkgo(124, 60, 1.6, "#fcc419", 24)}${ginkgo(164, 92, 1.2, "#f08c00", -40)}${ginkgo(100, 104, 1, "#ffd43b", 60)}${ginkgo(34, 104, .9, "#e67700", 10)}
      <path d="M0 120C40 112 80 116 120 112S180 112 200 108V120Z" fill="#c08a3e" opacity=".55"/>`,
    m12: `<circle cx="166" cy="26" r="14" fill="#fff9db"/><circle cx="172" cy="22" r="12" fill="#1b2f4c"/>
      <path d="M0 120V96C50 88 120 92 200 98V120Z" fill="#fff"/>${tree(50, 82, 1, "#2f6b4f")}${snowcap(50, 82, 1)}${tree(96, 88, .8, "#265c44")}${snowcap(96, 88, .8)}${tree(136, 84, 1.1, "#2f6b4f")}${snowcap(136, 84, 1.1)}`,
    seol: `<g class="ssn-sway" style="transform-origin:150px 10px"><path d="M150 27 120 80" stroke="#5a3b2b" stroke-width="1.2"/><rect x="136" y="8" width="28" height="36" rx="1.5" fill="#fff" stroke="#1f4e9a" stroke-width="2"/><path d="M143 8A7 7 0 0 0 157 8Z" fill="#1f4e9a"/><circle cx="150" cy="27" r="6" fill="none" stroke="#1f4e9a" stroke-width="1.5"/><path d="M136 44 164 8M136 8 164 44" stroke="#1f4e9a" stroke-width=".8" opacity=".5"/><path d="M142 44C140 56 146 62 142 74M158 44C160 56 154 62 158 74" stroke="#e03131" stroke-width="2" fill="none"/></g>
      <g transform="translate(78 70)"><path d="M-34-6C-40 30-26 44 0 44S40 30 34-6C26-14-26-14-34-6Z" fill="#d6336c"/><path d="M-30-8C-20-24 20-24 30-8-10-2 10-2-30-8Z" fill="#c2255c"/><path d="M-20-16C-10-10 10-10 20-16" stroke="#fcc419" stroke-width="4" fill="none"/>
      <circle cy="16" r="15" fill="#fcc419"/><text y="22" text-anchor="middle" font-size="18" font-weight="800" fill="#c2255c" font-family="serif">福</text><path d="M-6-20-12-34M6-20 12-34" stroke="#fcc419" stroke-width="3"/></g>
      ${[[30, 26], [120, 96], [182, 80], [16, 92]].map(([x, y]) => `<path class="ssn-twk" d="M${x} ${y - 6}L${x + 2} ${y - 2} ${x + 6} ${y} ${x + 2} ${y + 2} ${x} ${y + 6} ${x - 2} ${y + 2} ${x - 6} ${y} ${x - 2} ${y - 2}Z" fill="#fcc419"/>`).join("")}`,
    chuseok: `<circle cx="132" cy="48" r="38" fill="#fff3bf"/><circle cx="132" cy="48" r="43" fill="none" stroke="rgba(255,243,191,.22)" stroke-width="4"/>
      <g fill="#e9d8a6" opacity=".9"><path d="M114 58c-2-10 6-16 12-12 2-8 10-6 10 2 8 2 8 10 2 14-6 6-18 4-24-4Z" opacity=".5"/></g>
      <path d="M0 120V100C30 92 70 94 100 102S170 108 200 98V120Z" fill="#2b4c3f"/>
      ${[[40, 100, "#ffffff"], [62, 104, "#c3fae8"], [84, 102, "#ffd8e8"]].map(([x, y, c]) => `<path d="M${x - 11} ${y}C${x - 11} ${y - 14} ${x + 11} ${y - 14} ${x + 11} ${y}Z" fill="${c}" stroke="rgba(0,0,0,.08)"/>`).join("")}
      <g transform="translate(176 94)"><circle r="12" fill="#f76707"/><path d="M-6-11 0-6 6-11 0-14Z" fill="#2b8a3e"/></g>
      ${[[24, 22], [64, 14], [186, 18], [92, 34]].map(([x, y]) => `<circle class="ssn-twk" cx="${x}" cy="${y}" r="1.8" fill="#fff"/>`).join("")}`,
    xmas: `<path class="ssn-twk" d="M100 4 104 14 114 14 106 20 109 30 100 24 91 30 94 20 86 14 96 14Z" fill="#ffd43b"/>
      <path d="M100 18 128 54H116L142 86H124L152 112H48L76 86H58L84 54H72Z" fill="#2b8a3e"/><rect x="94" y="112" width="12" height="8" fill="#6b4a2f"/>
      <path d="M78 58C92 66 110 66 124 58M66 90C88 100 112 100 134 90" stroke="#ffd43b" stroke-width="2" fill="none"/>
      ${[[90, 46, "#e03131"], [112, 72, "#4dabf7"], [86, 80, "#fcc419"], [120, 100, "#e03131"], [74, 104, "#4dabf7"], [104, 94, "#fcc419"]].map(([x, y, c], i) => `<circle class="ssn-twk" style="animation-delay:${i * -.4}s" cx="${x}" cy="${y}" r="4" fill="${c}"/>`).join("")}
      <g transform="translate(160 96)"><rect x="-14" y="-12" width="28" height="24" rx="2" fill="#e03131"/><rect x="-3" y="-12" width="6" height="24" fill="#fcc419"/><path d="M0-12C-8-22-14-14 0-12 14-14 8-22 0-12" fill="#fcc419"/></g>
      <g transform="translate(36 102)"><rect x="-11" y="-9" width="22" height="18" rx="2" fill="#1971c2"/><rect x="-2" y="-9" width="4" height="18" fill="#fff"/></g>`,
    found: `<g transform="translate(100 70)"><rect x="-44" y="10" width="88" height="34" rx="6" fill="#1969a5"/><rect x="-34" y="-14" width="68" height="26" rx="6" fill="#2b86c9"/>
      <path d="M-44 18C-36 26-28 14-20 22S-4 14 4 22 20 14 28 22 40 14 44 18" stroke="#fff" stroke-width="4" fill="none"/><path d="M-34-6C-28 0-22-10-16-4S-4-10 2-4 14-10 20-4 30-10 34-6" stroke="#d0ebff" stroke-width="3" fill="none"/>
      ${[-20, 0, 20].map((x, i) => `<rect x="${x - 2.5}" y="-32" width="5" height="18" rx="2" fill="${["#ffd43b", "#ff8787", "#8ce99a"][i]}"/><ellipse class="ssn-flame" style="animation-delay:${i * -.3}s" cx="${x}" cy="-37" rx="3.5" ry="6" fill="#ff922b"/>`).join("")}</g>
      <text x="100" y="108" text-anchor="middle" font-size="11" font-weight="800" fill="#1969a5" font-family="Pretendard, sans-serif" letter-spacing="2">DATANEX</text>
      ${[[30, 30, "#ff6b6b"], [170, 26, "#4dabf7"], [44, 80, "#ffd43b"], [160, 76, "#69db7c"], [186, 50, "#cc5de8"], [16, 56, "#4dabf7"]].map(([x, y, c], i) => `<rect class="ssn-twk" style="animation-delay:${i * -.35}s" x="${x}" y="${y}" width="6" height="10" rx="1" fill="${c}" transform="rotate(${i * 37} ${x} ${y})"/>`).join("")}`,
  };
})();

/* 테마 글·색. bg: 띠 배경, ink: 띠 글자색, line: 위 흰 띠 아래 가는 줄 색, fx: 떨어지는 작은 것(눈·꽃잎·낙엽·색종이·빗방울·반짝임) */
const SEASONS = {
  m1: { tag: "1월 · 새해", title: "새해 첫 달, 힘찬 출발", msg: "올해도 고객 시스템의 안정을 함께 지켜 갑니다. 새해 복 많이 받으세요.", bg: "linear-gradient(120deg,#0d2238 0%,#1f4a78 55%,#f08c4a 130%)", ink: "#fff", line: "#f08c4a,#ffd27a,#1f4a78", fx: "sparkle" },
  m2: { tag: "2월 · 입춘", title: "매화가 먼저 봄을 알립니다", msg: "추위 끝에 피는 매화처럼, 꾸준한 점검이 장애를 앞서 막습니다.", bg: "linear-gradient(120deg,#fff5f7 0%,#ffe3ea 60%,#fcd3de 100%)", ink: "#7a1f3d", line: "#f7b7c9,#e0577d,#fff0f4", fx: "petal" },
  m3: { tag: "3월 · 새봄", title: "새싹처럼 새롭게", msg: "새 학기·새 분기, 장비 상태도 산뜻하게 점검해 보세요.", bg: "linear-gradient(120deg,#f4fce3 0%,#e9fac8 60%,#d8f5a2 100%)", ink: "#2b5f1e", line: "#8cc96a,#ffd43b,#5fae4b", fx: "sparkle" },
  m4: { tag: "4월 · 벚꽃", title: "벚꽃 피는 계절", msg: "봄바람처럼 가볍게, 점검은 꼼꼼하게.", bg: "linear-gradient(120deg,#fff0f6 0%,#ffdeeb 55%,#e7f5ff 100%)", ink: "#8a1c4a", line: "#ffb3c6,#ff7aa2,#ffd1dc", fx: "petal" },
  m5: { tag: "5월 · 가정의 달", title: "감사의 마음을 전하는 5월", msg: "고객과 동료, 가족에게 고마움을 전하는 달입니다.", bg: "linear-gradient(120deg,#fff4e6 0%,#ebfbee 100%)", ink: "#8a2433", line: "#e8384f,#ff6b81,#5fae4b", fx: "petal" },
  m6: { tag: "6월 · 초여름", title: "수국 피는 장마철", msg: "습도와 온도가 오르는 때입니다. 전원·냉각 경고를 한 번 더 살펴 주세요.", bg: "linear-gradient(120deg,#e7f5ff 0%,#e5dbff 100%)", ink: "#3b2a7a", line: "#8fb3ff,#b197fc,#74c0fc", fx: "rain" },
  m7: { tag: "7월 · 여름", title: "시원한 바다처럼", msg: "무더위에도 장비는 시원하게. 기계실 온도도 함께 챙겨 주세요.", bg: "linear-gradient(180deg,#d0ebff 0%,#a5d8ff 100%)", ink: "#0b3d66", line: "#4dabf7,#1c7ed6,#ffd43b", fx: "bubble" },
  m8: { tag: "8월 · 한여름", title: "해바라기처럼 밝게", msg: "휴가철에도 끊김 없는 운영, 든든하게 지켜 드립니다.", bg: "linear-gradient(120deg,#fff9db 0%,#ffec99 100%)", ink: "#6b4a00", line: "#fab005,#fcc419,#40c057", fx: "sparkle" },
  m9: { tag: "9월 · 가을 하늘", title: "높고 맑은 가을", msg: "코스모스 흔들리는 계절, 하반기 점검을 시작할 때입니다.", bg: "linear-gradient(180deg,#d0ebff 0%,#e7f5ff 70%,#fff4e6 100%)", ink: "#1c3d5a", line: "#ff8fab,#f06595,#74c0fc", fx: "petal" },
  m10: { tag: "10월 · 단풍", title: "곱게 물드는 가을", msg: "한 해의 결실을 거두는 달, 꼼꼼한 점검으로 마무리를 준비합니다.", bg: "linear-gradient(120deg,#fff4e6 0%,#ffe8cc 60%,#ffd8a8 100%)", ink: "#7a2e0b", line: "#e8590c,#f59f00,#c92a2a", fx: "leaf" },
  m11: { tag: "11월 · 늦가을", title: "은행잎 지는 늦가을", msg: "올해를 돌아보며 내년 계획을 세우는 달입니다.", bg: "linear-gradient(120deg,#fff9db 0%,#fff3bf 60%,#f3d9a4 100%)", ink: "#6b4a00", line: "#fab005,#e67700,#c08a3e", fx: "ginkgo" },
  m12: { tag: "12월 · 겨울", title: "한 해를 마무리하는 겨울", msg: "올 한 해도 수고 많으셨습니다. 연말 점검으로 깔끔하게 마무리해요.", bg: "linear-gradient(180deg,#1b2f4c 0%,#34557d 100%)", ink: "#fff", line: "#74c0fc,#e7f5ff,#34557d", fx: "snow" },
  seol: { tag: "설날", title: "새해 복 많이 받으세요", msg: "가족과 함께 따뜻하고 넉넉한 설 명절 보내세요. 연휴 동안에도 MRS 가 함께합니다.", bg: "linear-gradient(120deg,#fff5f5 0%,#ffe3e3 45%,#fff3bf 100%)", ink: "#9c1c2c", line: "#e03131,#fcc419,#1f4e9a,#2b8a3e", fx: "sparkle-gold" },
  chuseok: { tag: "추석 · 한가위", title: "풍성한 한가위 보내세요", msg: "보름달처럼 넉넉하고 둥근 명절 되시길 바랍니다. 더도 말고 덜도 말고 한가위만 같아라.", bg: "linear-gradient(180deg,#1c2b4a 0%,#2f4870 100%)", ink: "#fff8e1", line: "#fff3bf,#f76707,#2b4c3f", fx: "star" },
  xmas: { tag: "크리스마스", title: "Merry Christmas", msg: "즐거운 성탄절 보내세요. 올 한 해 함께해 주셔서 감사합니다.", bg: "linear-gradient(120deg,#0f3d2e 0%,#1f6b4a 60%,#a51d2d 140%)", ink: "#fff", line: "#e03131,#2b8a3e,#ffd43b", fx: "snow" },
  found: { tag: "창립기념일 · 11월 2일", title: "DATANEX 창립기념일을 축하합니다", msg: "함께 걸어온 모든 분께 감사드립니다. 앞으로도 고객의 시스템을 가장 든든하게 지키겠습니다.", bg: "linear-gradient(120deg,#e7f5ff 0%,#d0ebff 55%,#fff9db 100%)", ink: "#0b2e4f", line: "#1969a5,#ffd43b,#ff6b6b,#69db7c", fx: "confetti" },
};

const SSN = {
  off() { try { return localStorage.getItem("mrs-season-off") === "1"; } catch (_) { return false; } },
  preview: "", // [테마 둘러보기]에서 고른 테마 (새로 고치면 사라짐)
  key() { return SSN.preview || seasonKeyFor(seasonToday()); },
  cur: "",
};
// 떨어지는 작은 것들 (n 개). 모양은 CSS(.ssn-fx i.<종류>)가 정합니다
function seasonFx(fx, n) {
  let s = ""; for (let i = 0; i < n; i++) { const r = (k) => ((Math.sin((i + 1) * k) + 1) / 2); // 늘 같은 자리(화면을 다시 그려도 튀지 않게)
    s += `<i style="--x:${(r(12.9898) * 100).toFixed(1)}%;--d:${(-r(78.233) * 14).toFixed(2)}s;--t:${(8 + r(39.346) * 8).toFixed(2)}s;--s:${(.6 + r(11.135) * .8).toFixed(2)};--r:${Math.round(r(3.7) * 360)}deg;--c:${["#ff6b6b", "#4dabf7", "#ffd43b", "#69db7c", "#cc5de8"][i % 5]}"></i>`; }
  return `<div class="ssn-fx ${fx}" aria-hidden="true">${s}</div>`;
}
function seasonArt(k) { return `<svg class="ssn-art" viewBox="0 0 200 120" aria-hidden="true" focusable="false">${SSN_ART[k] || ""}</svg>`; }
// 대시보드 맨 위 띠
function seasonBannerHtml() {
  if (SSN.off()) return "";
  const k = SSN.key(), t = SEASONS[k]; if (!t) return "";
  return `<section class="ssn-banner ssn-${k}" style="--ssn-bg:${t.bg};--ssn-ink:${t.ink}" data-ssn="${k}" aria-label="${esc(t.tag)} 테마">
    ${seasonFx(t.fx, 14)}
    <div class="ssn-txt"><span class="ssn-tag">${esc(t.tag)}${SSN.preview ? " · 미리보기" : ""}</span><b class="ssn-title">${esc(t.title)}</b><span class="ssn-msg">${esc(t.msg)}</span></div>
    ${seasonArt(k)}
    <button class="ssn-set" type="button" data-ssn-set title="계절·명절 테마 설정 (끄기 · 둘러보기)" aria-label="계절·명절 테마 설정">⋯</button>
  </section>`;
}
// 로그인 화면: 배경 색·떨어지는 것, 카드 위 작은 띠
function seasonLoginHtml() {
  if (SSN.off()) return { bg: "", ribbon: "" };
  const k = SSN.key(), t = SEASONS[k]; if (!t) return { bg: "", ribbon: "" };
  return { k, bg: `<div class="ssn-login-bg ssn-${k}" style="--ssn-bg:${t.bg}" aria-hidden="true">${seasonFx(t.fx, 26)}<svg class="ssn-login-art" viewBox="0 0 200 120" aria-hidden="true">${SSN_ART[k] || ""}</svg></div>`,
    ribbon: `<div class="ssn-ribbon ssn-${k}" style="--ssn-bg:${t.bg};--ssn-ink:${t.ink}"><svg viewBox="0 0 200 120" aria-hidden="true">${SSN_ART[k] || ""}</svg><span><small>${esc(t.tag)}</small><b>${esc(t.title)}</b></span></div>` };
}
// 위 흰 띠 아래 가는 색 줄 + <html data-season> (모든 화면, 가독성에 영향 없는 3px)
function seasonApply() {
  const off = SSN.off(), k = off ? "" : SSN.key(), root = document.documentElement;
  if (k) { root.dataset.season = k; root.style.setProperty("--ssn-line", `linear-gradient(90deg,${SEASONS[k].line})`); }
  else { delete root.dataset.season; root.style.removeProperty("--ssn-line"); }
  SSN.cur = k;
}
// 날이 바뀌어 테마가 달라지면 저절로 다시 그림 (10분마다 확인 · 창을 다시 볼 때도 확인)
function seasonTick() {
  const want = SSN.off() ? "" : SSN.key(); if (want === SSN.cur) return;
  seasonApply();
  if (!S.me) { if ($("#login-form") && !$("#lg-o")) renderLogin(); return; }
  const b = $(".ssn-banner"); if (b || want) { const nb = document.createElement("div"); nb.innerHTML = seasonBannerHtml(); if (b) b.replaceWith(...nb.childNodes); else if ($("#view")?.dataset.r === "dashboard") route(); }
}
setInterval(seasonTick, 10 * 60e3);
document.addEventListener("visibilitychange", () => { if (!document.hidden) seasonTick(); });
// 띠의 [⋯]: 켜기·끄기, 테마 둘러보기 (관리자가 아니어도 이 PC 에서만 바뀝니다)
document.addEventListener("click", (e) => { if (e.target.closest("[data-ssn-set]")) seasonDialog(); });
function seasonDialog() {
  const today = seasonToday(), k0 = seasonKeyFor(today), y = +today.slice(0, 4), L = SEASON_LUNAR[y] || {};
  const rng = (a, b) => `${+a.slice(5, 7)}/${+a.slice(8)} ~ ${+b.slice(5, 7)}/${+b.slice(8)}`;
  const when = { xmas: "12/18 ~ 12/25", found: "11/1 ~ 11/2", seol: L.seol ? rng(seasonAddDays(L.seol[0], -SEASON_PRE_DAYS), L.seol[1]) : "", chuseok: L.chuseok ? rng(seasonAddDays(L.chuseok[0], -SEASON_PRE_DAYS), L.chuseok[1]) : "" };
  const keys = ["seol", "chuseok", "xmas", "found", ...Array.from({ length: 12 }, (_, i) => "m" + (i + 1))];
  const m = modal(`<h3>계절 · 명절 테마</h3>
    <p class="small muted" style="margin:4px 0 12px">대시보드 맨 위 띠와 로그인 화면이 한국 시각 날짜에 맞춰 저절로 바뀝니다. 명절·기념일이 월 테마보다 먼저입니다. 오늘(${today})은 <b>${esc(SEASONS[k0].tag)}</b> 테마입니다.</p>
    <label class="row" style="gap:8px;margin-bottom:12px"><input type="checkbox" id="ssn-on" ${SSN.off() ? "" : "checked"}> 이 PC 에서 계절 · 명절 테마 보기</label>
    <div class="small muted" style="margin-bottom:6px">둘러보기 (누르면 이 화면에서만 잠깐 바뀝니다. 새로 고치면 오늘 테마로 돌아옵니다)</div>
    <div class="ssn-pick">${keys.map((k) => `<button type="button" class="ssn-chip ssn-${k}${k === SSN.key() ? " on" : ""}" data-pick="${k}" style="--ssn-bg:${SEASONS[k].bg};--ssn-ink:${SEASONS[k].ink}"><svg viewBox="0 0 200 120" aria-hidden="true">${SSN_ART[k]}</svg><span>${esc(SEASONS[k].tag)}${when[k] ? `<small>${when[k]}</small>` : ""}</span></button>`).join("")}</div>
    <div class="actions"><button class="btn" id="ssn-today">오늘 테마로</button><button class="btn primary" data-close>닫기</button></div>`);
  const redraw = () => { seasonApply(); const b = $(".ssn-banner"), nb = document.createElement("div"); nb.innerHTML = seasonBannerHtml(); if (b) b.replaceWith(...nb.childNodes); else if ($("#view")?.dataset.r === "dashboard") route(); $$("[data-pick]", m).forEach((x) => x.classList.toggle("on", x.dataset.pick === SSN.key())); };
  $("#ssn-on", m).onchange = (e) => { try { e.target.checked ? localStorage.removeItem("mrs-season-off") : localStorage.setItem("mrs-season-off", "1"); } catch (_) {} redraw(); toast(e.target.checked ? "계절 · 명절 테마를 켰습니다." : "계절 · 명절 테마를 껐습니다. 이 창에서 다시 켤 수 있습니다.", "ok"); };
  $$("[data-pick]", m).forEach((b) => b.onclick = () => { SSN.preview = b.dataset.pick === k0 ? "" : b.dataset.pick; if (SSN.off()) { $("#ssn-on", m).checked = true; try { localStorage.removeItem("mrs-season-off"); } catch (_) {} } redraw(); });
  $("#ssn-today", m).onclick = () => { SSN.preview = ""; redraw(); };
}
