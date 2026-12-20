/* MRS 화면 · 계절·명절 테마 (MRS 2.5.0, 2.6.0 에서 PMS 테마와 같게)
   사용자 요청 2026-12-20 "메인화면을 1월~12월, 구정(전7일부터), 추석(전7일부터), 크리스마스(전7일부터), 창립기념일 11월2일(1일전)에
   축하와 기념, 해당월을 상징하는 화면 디자인으로 해주고 자동으로 바뀌도록 해줘".
   - 날짜는 보는 PC 의 시간대와 상관없이 한국 시각(UTC+9)으로 셉니다. 10분마다 다시 보고, 날이 바뀌어 테마가 달라지면 저절로 바꿉니다.
   - 2.6.0 (사용자 2026-12-20 "PMS 에서 … 만든것 처럼 똑같이 만들어"): 기간·장식·문구·오른쪽 위 큰 월 숫자·월별 업무 안내 한 줄·D-day·설/추석 2025~2050 을 PMS 와 같게.
   - 명절·기념일이 월 테마보다 먼저입니다: 크리스마스 12/18~12/25, 창립기념일 11/1~11/2, 설·추석은 당일 7일 전부터 다음 날까지.
   - 대시보드 맨 위 띠, 로그인 화면 배경·띠, 위쪽 흰 띠 아래 가는 색 줄에만 씁니다. 업무 화면(표·입력칸)에는 손대지 않습니다.
   - 외부 그림·CDN 없이 SVG 와 CSS 로만 그립니다. 끄기는 이 PC(브라우저)마다 저장합니다(localStorage "mrs-season-off").
   index.php 가 assets/js/ 의 파일을 정해진 순서로 부릅니다. 모든 파일이 이름(함수·상수)을 함께 씁니다. */
"use strict";

/* 설(음력 1/1)·추석(음력 8/15) 양력 날짜 [설, 추석], 2025~2050 — 한국천문연구원 음력 자료 기준으로 계산해 넣은 값.
   기간은 당일 7일 전 ~ 당일 다음 날 (PMS 와 같음). 2051년부터는 이 표에 한 줄씩 더하면 됩니다. 표에 없는 해에는 월 테마만 나옵니다. */
const SEASON_LUNAR = {
  2025: ["2025-01-29", "2025-10-06"],
  2026: ["2026-02-17", "2026-09-25"],
  2027: ["2027-02-07", "2027-09-15"],
  2028: ["2028-01-27", "2028-10-03"],
  2029: ["2029-02-13", "2029-09-22"],
  2030: ["2030-02-03", "2030-09-12"],
  2031: ["2031-01-23", "2031-10-01"],
  2032: ["2032-02-11", "2032-09-19"],
  2033: ["2033-01-31", "2033-09-08"],
  2034: ["2034-02-19", "2034-09-27"],
  2035: ["2035-02-08", "2035-09-16"],
  2036: ["2036-01-28", "2036-10-04"],
  2037: ["2037-02-15", "2037-09-24"],
  2038: ["2038-02-04", "2038-09-13"],
  2039: ["2039-01-24", "2039-10-02"],
  2040: ["2040-02-12", "2040-09-21"],
  2041: ["2041-02-01", "2041-09-10"],
  2042: ["2042-01-22", "2042-09-28"],
  2043: ["2043-02-10", "2043-09-17"],
  2044: ["2044-01-30", "2044-10-05"],
  2045: ["2045-02-17", "2045-09-25"],
  2046: ["2046-02-06", "2046-09-15"],
  2047: ["2047-01-26", "2047-10-04"],
  2048: ["2048-02-14", "2048-09-22"],
  2049: ["2049-02-02", "2049-09-11"],
  2050: ["2050-01-23", "2050-09-30"],
};
const SEASON_PRE_DAYS = 7, SEASON_POST_DAYS = 1; // 설·추석: 7일 전 ~ 다음 날 (크리스마스도 7일 전부터)

// 한국 시각의 오늘 'YYYY-MM-DD'
function seasonToday(now) { const d = new Date((now === undefined ? Date.now() : +now) + 9 * 3600e3); return d.toISOString().slice(0, 10); }
function seasonAddDays(ymd, n) { const d = new Date(ymd + "T00:00:00Z"); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
// 오늘(한국 시각 'YYYY-MM-DD')에 맞는 테마 이름: 명절·기념일 → 월 (m1 ~ m12)
function seasonKeyFor(ymd) {
  const y = +ymd.slice(0, 4), md = ymd.slice(5);
  if (md >= "12-18" && md <= "12-25") return "xmas";
  if (md >= "11-01" && md <= "11-02") return "found";
  const d = seasonLunarDay(ymd); if (d) return d[0];
  return "m" + (+ymd.slice(5, 7));
}
// 오늘이 설·추석 기간이면 [이름, 당일]
function seasonLunarDay(ymd) {
  const y = +ymd.slice(0, 4);
  for (const yy of [y - 1, y, y + 1]) { const L = SEASON_LUNAR[yy]; if (!L) continue;
    for (const [i, k] of [[0, "seol"], [1, "chuseok"]]) if (ymd >= seasonAddDays(L[i], -SEASON_PRE_DAYS) && ymd <= seasonAddDays(L[i], SEASON_POST_DAYS)) return [k, L[i]]; }
  return null;
}
const SEASON_DAY_NAME = { seol: "설날", chuseok: "추석", xmas: "크리스마스", found: "창립기념일" };
// D-day 한 줄: "설날 D-3" / "내일은 추석입니다" / "오늘은 크리스마스입니다" / (설·추석 다음 날) "설날 다음 날입니다"
function seasonDday(ymd) {
  const k = seasonKeyFor(ymd), nm = SEASON_DAY_NAME[k]; if (!nm) return "";
  const day = k === "xmas" ? ymd.slice(0, 4) + "-12-25" : k === "found" ? ymd.slice(0, 4) + "-11-02" : seasonLunarDay(ymd)[1];
  const n = Math.round((Date.parse(day) - Date.parse(ymd)) / 864e5);
  return n > 1 ? `${nm} D-${n}` : n === 1 ? `내일은 ${nm}입니다` : n === 0 ? `오늘은 ${nm}입니다` : `${nm} 다음 날입니다`;
}
const SEASON_MONTH_EN = ["JANUARY", "FEBRUARY", "MARCH", "APRIL", "MAY", "JUNE", "JULY", "AUGUST", "SEPTEMBER", "OCTOBER", "NOVEMBER", "DECEMBER"];
/* 월별 업무 안내 한 줄 — PMS 는 부품 관리 문구(6월 "보관 파트 습도 확인", 11월 "연말 재고 실사 계획")라 MRS 유지보수 점검에 맞게 바꿈 */
const SEASON_TODO = ["연간 정기점검 일정 확정 · 고객 통보", "설 연휴 전후 장비 상태 · 원격 점검 확인", "1분기 정기점검 보고서 마감 확인", "펌웨어 · OS 권고 버전 검토",
  "워런티 · 유지보수 계약 만료 장비 확인", "장마철 기계실 습도 · 전원(UPS) 경고 확인", "상반기 점검 결과 정리 · 하반기 계획", "휴가철 비상 연락망 · 원격 지원 체계 확인",
  "추석 연휴 전 디스크 · 스페어 상태 확인", "3분기 정기점검 보고서 마감 확인", "연말 유지보수 계약 갱신 준비", "연간 점검 보고서 정리 · 연말 장애 대비"];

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
    m6: `<path d="M40 40a16 16 0 0 1 30-8 13 13 0 0 1 24 6 11 11 0 0 1-2 22H46a10 10 0 0 1-6-20Z" fill="#7d8ea6"/><path d="M104 26a14 14 0 0 1 26-6 11 11 0 0 1 20 6 9 9 0 0 1-2 18h-40a8 8 0 0 1-4-18Z" fill="#95a5bb"/>
      ${Array.from({ length: 14 }, (_, i) => `<path class="ssn-drop" style="animation-delay:${(i * -.23).toFixed(2)}s" d="M${44 + i * 8} ${62 + (i % 3) * 4}l-3 9" stroke="#4dabf7" stroke-width="2" stroke-linecap="round"/>`).join("")}
      <g transform="translate(150 70)"><path d="M-26 8A26 22 0 0 1 26 8C20 4 14 4 8.7 8 4 4-4 4-8.7 8-14 4-20 4-26 8Z" fill="#f06595"/><path d="M0-14V24a5 5 0 0 1-10 0" stroke="#5a3b2b" stroke-width="2.5" fill="none" stroke-linecap="round"/></g>
      <path d="M0 120V108C40 104 80 110 120 106S180 104 200 108V120Z" fill="#74c0fc" opacity=".55"/>`,
    m7: `<circle cx="160" cy="30" r="18" fill="#ffd43b"/><circle cx="160" cy="30" r="26" fill="none" stroke="rgba(255,212,59,.45)" stroke-width="4"/>
      <path d="M70 76 70 34 96 74ZM66 76 66 40 46 74Z" fill="#fff"/><path d="M40 78H104L94 90H50Z" fill="#e8590c"/>
      <g class="ssn-wave"><path d="M-40 94C-20 86 0 102 20 94S60 86 80 94 120 102 140 94 180 86 200 94 240 102 260 94V120H-40Z" fill="#4dabf7"/></g><g class="ssn-wave b"><path d="M-40 104C-20 96 0 112 20 104S60 96 80 104 120 112 140 104 180 96 200 104 240 112 260 104V120H-40Z" fill="#1c7ed6"/></g>`,
    m8: `${[[60, 44, 30, "#ff6b6b"], [130, 32, 26, "#ffd43b"], [170, 66, 20, "#4dabf7"], [96, 78, 18, "#cc5de8"]].map(([x, y, r, c], j) => `<g class="ssn-burst" style="animation-delay:${j * -.7}s;transform-origin:${x}px ${y}px">${Array.from({ length: 12 }, (_, i) => { const a = i * 30 * Math.PI / 180; return `<path d="M${(x + Math.cos(a) * r * .35).toFixed(1)} ${(y + Math.sin(a) * r * .35).toFixed(1)}L${(x + Math.cos(a) * r).toFixed(1)} ${(y + Math.sin(a) * r).toFixed(1)}" stroke="${c}" stroke-width="2.4" stroke-linecap="round"/><circle cx="${(x + Math.cos(a) * r * 1.12).toFixed(1)}" cy="${(y + Math.sin(a) * r * 1.12).toFixed(1)}" r="1.6" fill="${c}"/>`; }).join("")}</g>`).join("")}
      <path d="M0 120V104l14-6 10 6 12-10 10 8 16-14 12 12 14-6 12 8 20-12 14 10 16-8 12 8 14-6 14 8V120Z" fill="#0b1a33"/>`,
    m9: `<path d="M0 120V100C60 92 140 96 200 104V120Z" fill="#c9a86a"/>
      ${[[40, 100, 50, "#ff8fab"], [78, 104, 36, "#fff"], [120, 102, 54, "#f06595"], [160, 104, 40, "#ffc9de"]].map(([x, y, h, c]) => `<g class="ssn-sway" style="transform-origin:${x}px ${y}px"><path d="M${x} ${y}C${x + 4} ${y - h / 2} ${x - 4} ${y - h * .7} ${x} ${y - h}" stroke="#5c940d" stroke-width="2" fill="none"/>${Array.from({ length: 8 }, (_, i) => `<ellipse cx="${x}" cy="${y - h - 9}" rx="4" ry="9" fill="${c}" transform="rotate(${i * 45} ${x} ${y - h})"/>`).join("")}<circle cx="${x}" cy="${y - h}" r="4" fill="#fcc419"/></g>`).join("")}
      <g class="ssn-fly"><path d="M150 22h26" stroke="#5c3d2e" stroke-width="3" stroke-linecap="round"/><ellipse cx="158" cy="16" rx="8" ry="4" fill="rgba(200,230,255,.85)"/><ellipse cx="158" cy="28" rx="8" ry="4" fill="rgba(200,230,255,.85)"/><ellipse cx="166" cy="15" rx="7" ry="3.5" fill="rgba(200,230,255,.7)"/><ellipse cx="166" cy="29" rx="7" ry="3.5" fill="rgba(200,230,255,.7)"/></g>`,
    m10: `${maple(60, 56, 2.1, "#e8590c", -12)}${maple(124, 44, 1.7, "#d9480f", 18)}${maple(160, 86, 1.4, "#f59f00", -30)}${maple(96, 96, 1.1, "#c92a2a", 40)}${maple(30, 100, .9, "#f76707", 10)}`,
    m11: `${ginkgo(70, 70, 1.9, "#fab005", -20)}${ginkgo(124, 60, 1.6, "#fcc419", 24)}${ginkgo(164, 92, 1.2, "#f08c00", -40)}${ginkgo(100, 104, 1, "#ffd43b", 60)}${ginkgo(34, 104, .9, "#e67700", 10)}
      <path d="M0 120C40 112 80 116 120 112S180 112 200 108V120Z" fill="#c08a3e" opacity=".55"/>`,
    m12: `<circle cx="166" cy="26" r="14" fill="#fff9db"/><circle cx="172" cy="22" r="12" fill="#1b2f4c"/>
      <path d="M0 120V96C50 88 120 92 200 98V120Z" fill="#fff"/>${tree(50, 82, 1, "#2f6b4f")}${snowcap(50, 82, 1)}${tree(96, 88, .8, "#265c44")}${snowcap(96, 88, .8)}${tree(136, 84, 1.1, "#2f6b4f")}${snowcap(136, 84, 1.1)}`,
    seol: `<circle cx="118" cy="56" r="44" fill="rgba(255,107,107,.18)"/><circle cx="118" cy="56" r="32" fill="#e03131"/>
      ${["#e03131", "#fcc419", "#2b8a3e", "#1f4e9a", "#f783ac", "#fff"].map((c, i) => `<path d="M0 ${96 + i * 5}C50 ${86 + i * 5} 120 ${102 + i * 5} 200 ${90 + i * 5}V${96 + i * 5 + 6}C120 ${108 + i * 5} 50 ${92 + i * 5} 0 ${102 + i * 5}Z" fill="${c}"/>`).join("")}
      ${[[30, 26], [62, 50], [176, 22], [186, 66], [150, 14], [20, 70]].map(([x, y], i) => `<path class="ssn-twk" style="animation-delay:${i * -.4}s" d="M${x} ${y - 7}L${x + 2} ${y - 2} ${x + 7} ${y} ${x + 2} ${y + 2} ${x} ${y + 7} ${x - 2} ${y + 2} ${x - 7} ${y} ${x - 2} ${y - 2}Z" fill="#fcc419"/>`).join("")}`,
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
    found: `<defs><radialGradient id="sfg" cx=".35" cy=".3" r=".8"><stop offset="0" stop-color="#fff3bf"/><stop offset=".55" stop-color="#fcc419"/><stop offset="1" stop-color="#e67700"/></radialGradient></defs>
      ${[[30, 30, 10], [176, 24, 8], [160, 96, 12], [44, 96, 7], [186, 62, 6], [16, 64, 5]].map(([x, y, r], i) => `<circle class="ssn-twk" style="animation-delay:${i * -.5}s" cx="${x}" cy="${y}" r="${r}" fill="rgba(252,196,25,.45)" stroke="#f59f00" stroke-width="1"/>`).join("")}
      <circle cx="100" cy="60" r="46" fill="none" stroke="#fcc419" stroke-width="2" opacity=".6"/><circle cx="100" cy="60" r="40" fill="url(#sfg)"/><circle cx="100" cy="60" r="33" fill="none" stroke="#fff8db" stroke-width="1.5" stroke-dasharray="2 3"/>
      <text x="100" y="56" text-anchor="middle" font-size="10.5" font-weight="800" fill="#7a4a00" font-family="Pretendard, sans-serif" letter-spacing="1.5">DATANEX</text><text x="100" y="72" text-anchor="middle" font-size="9" font-weight="700" fill="#7a4a00" font-family="Pretendard, sans-serif">11 · 02</text>`,
  };
})();

/* 테마 글·색. bg: 띠 배경, ink: 띠 글자색, line: 위 흰 띠 아래 가는 줄 색, fx: 떨어지는 작은 것(눈·꽃잎·낙엽·색종이·빗방울·반짝임) */
const SEASONS = {
  m1: { tag: "1월 · 일출", title: "새해 첫 달, 힘찬 출발", bg: "linear-gradient(120deg,#0d2238 0%,#1f4a78 55%,#f08c4a 130%)", ink: "#fff", line: "#f08c4a,#ffd27a,#1f4a78", fx: "sparkle" },
  m2: { tag: "2월 · 매화", title: "매화가 먼저 봄을 알립니다", bg: "linear-gradient(120deg,#fff5f7 0%,#ffe3ea 60%,#fcd3de 100%)", ink: "#7a1f3d", line: "#f7b7c9,#e0577d,#fff0f4", fx: "petal" },
  m3: { tag: "3월 · 새싹", title: "새싹처럼 새롭게", bg: "linear-gradient(120deg,#f4fce3 0%,#e9fac8 60%,#d8f5a2 100%)", ink: "#2b5f1e", line: "#8cc96a,#ffd43b,#5fae4b", fx: "leaf-green" },
  m4: { tag: "4월 · 벚꽃", title: "벚꽃 피는 계절", bg: "linear-gradient(120deg,#fff0f6 0%,#ffdeeb 55%,#e7f5ff 100%)", ink: "#8a1c4a", line: "#ffb3c6,#ff7aa2,#ffd1dc", fx: "petal" },
  m5: { tag: "5월 · 가정의 달", title: "감사의 마음을 전하는 5월", bg: "linear-gradient(120deg,#fff4e6 0%,#ebfbee 100%)", ink: "#8a2433", line: "#e8384f,#ff6b81,#5fae4b", fx: "petal-red" },
  m6: { tag: "6월 · 장맛비", title: "장맛비 내리는 6월", bg: "linear-gradient(180deg,#d7e0ea 0%,#e9eef4 100%)", ink: "#23364d", line: "#7d8ea6,#4dabf7,#f06595", fx: "rain" },
  m7: { tag: "7월 · 바다", title: "시원한 바다처럼", bg: "linear-gradient(180deg,#d0ebff 0%,#a5d8ff 100%)", ink: "#0b3d66", line: "#4dabf7,#1c7ed6,#ffd43b", fx: "bubble" },
  m8: { tag: "8월 · 불꽃놀이", title: "여름밤을 밝히는 불꽃놀이", bg: "linear-gradient(180deg,#0b1a33 0%,#1d2f5c 100%)", ink: "#fff", line: "#ff6b6b,#ffd43b,#4dabf7,#cc5de8", fx: "sparkle-gold" },
  m9: { tag: "9월 · 가을 하늘", title: "높고 맑은 가을 하늘", bg: "linear-gradient(180deg,#bfe3ff 0%,#e7f5ff 70%,#fff4e6 100%)", ink: "#1c3d5a", line: "#74c0fc,#f06595,#ffd8a8", fx: "petal" },
  m10: { tag: "10월 · 단풍", title: "곱게 물드는 가을", bg: "linear-gradient(120deg,#fff4e6 0%,#ffe8cc 60%,#ffd8a8 100%)", ink: "#7a2e0b", line: "#e8590c,#f59f00,#c92a2a", fx: "leaf" },
  m11: { tag: "11월 · 은행잎", title: "은행잎 지는 늦가을", bg: "linear-gradient(120deg,#fff9db 0%,#fff3bf 60%,#f3d9a4 100%)", ink: "#6b4a00", line: "#fab005,#e67700,#c08a3e", fx: "ginkgo" },
  m12: { tag: "12월 · 첫눈", title: "첫눈 내리는 12월", bg: "linear-gradient(180deg,#1b2f4c 0%,#34557d 100%)", ink: "#fff", line: "#74c0fc,#e7f5ff,#34557d", fx: "snow" },
  seol: { tag: "설날", title: "새해 복 많이 받으세요.", bg: "linear-gradient(120deg,#fff5f5 0%,#ffe3e3 45%,#fff3bf 100%)", ink: "#9c1c2c", line: "#e03131,#fcc419,#2b8a3e,#1f4e9a,#f783ac", fx: "sparkle-gold", deco: "band" },
  chuseok: { tag: "추석 · 한가위", title: "풍성하고 넉넉한 한가위 되세요.", bg: "linear-gradient(180deg,#1c2b4a 0%,#2f4870 100%)", ink: "#fff8e1", line: "#fff3bf,#f76707,#2b4c3f", fx: "star" },
  xmas: { tag: "크리스마스", title: "Merry Christmas.", bg: "linear-gradient(120deg,#0f3d2e 0%,#1f6b4a 60%,#a51d2d 140%)", ink: "#fff", line: "#e03131,#2b8a3e,#ffd43b", fx: "snow", deco: "lights" },
  found: { tag: "창립기념일 · 11월 2일", title: "DATANEX 창립을 축하합니다", bg: "linear-gradient(120deg,#fffdf3 0%,#fff3bf 55%,#ffe8a3 100%)", ink: "#5c3d00", line: "#fcc419,#f59f00,#ff8787,#74c0fc", fx: "confetti" },
};
const SEASON_EVENT_MONTH = { seol: 2, chuseok: 9, xmas: 12, found: 11 }; // 둘러보기에서 명절을 고를 때 보여 줄 달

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
// 띠 위쪽 장식: 크리스마스 전구 줄, 설 색동 띠
function seasonDeco(t) {
  if (t.deco === "lights") return `<div class="ssn-lights" aria-hidden="true">${Array.from({ length: 40 }, (_, i) => `<i style="--c:${["#ff6b6b", "#ffd43b", "#69db7c", "#4dabf7"][i % 4]};animation-delay:${(i % 4) * -.35}s"></i>`).join("")}</div>`;
  if (t.deco === "band") return '<div class="ssn-band" aria-hidden="true"></div>';
  return "";
}
// 오른쪽 위 큰 월 숫자 (예: 04 APRIL) — 오늘 달. 둘러보기에서는 고른 테마의 달
function seasonMonth(k) { const m = /^m\d+$/.test(k) && SSN.preview ? +k.slice(1) : SSN.preview ? SEASON_EVENT_MONTH[k] : +seasonToday().slice(5, 7); return m; }
// 대시보드 맨 위 띠
function seasonBannerHtml() {
  if (SSN.off()) return "";
  const k = SSN.key(), t = SEASONS[k]; if (!t) return "";
  const m = seasonMonth(k), dd = SSN.preview ? "" : seasonDday(seasonToday());
  return `<section class="ssn-banner ssn-${k}" style="--ssn-bg:${t.bg};--ssn-ink:${t.ink}" data-ssn="${k}" aria-label="${esc(t.tag)} 테마">
    ${seasonFx(t.fx, 14)}${seasonDeco(t)}
    <div class="ssn-txt"><span class="row" style="gap:6px"><span class="ssn-tag">${esc(t.tag)}${SSN.preview ? " · 미리보기" : ""}</span>${dd ? `<span class="ssn-dday">${esc(dd)}</span>` : ""}</span><b class="ssn-title">${esc(t.title)}</b><span class="ssn-todo"><i>이달의 업무</i>${esc(SEASON_TODO[m - 1])}</span></div>
    ${seasonArt(k)}
    <div class="ssn-month" aria-label="${m}월"><b>${String(m).padStart(2, "0")}</b><span>${SEASON_MONTH_EN[m - 1]}</span></div>
    <button class="ssn-set" type="button" data-ssn-set title="계절·명절 테마 설정 (끄기 · 둘러보기)" aria-label="계절·명절 테마 설정">⋯</button>
  </section>`;
}
// 로그인 화면: 배경 색·떨어지는 것·큰 월 숫자, 카드 위 작은 띠(D-day)
function seasonLoginHtml() {
  if (SSN.off()) return { bg: "", ribbon: "" };
  const k = SSN.key(), t = SEASONS[k]; if (!t) return { bg: "", ribbon: "" };
  const m = seasonMonth(k), dd = SSN.preview ? "" : seasonDday(seasonToday());
  return { k, bg: `<div class="ssn-login-bg ssn-${k}" style="--ssn-bg:${t.bg};--ssn-ink:${t.ink}" aria-hidden="true">${seasonFx(t.fx, 26)}${seasonDeco(t)}<svg class="ssn-login-art" viewBox="0 0 200 120" aria-hidden="true">${SSN_ART[k] || ""}</svg><div class="ssn-month"><b>${String(m).padStart(2, "0")}</b><span>${SEASON_MONTH_EN[m - 1]}</span></div></div>`,
    ribbon: `<div class="ssn-ribbon ssn-${k}" style="--ssn-bg:${t.bg};--ssn-ink:${t.ink}"><svg viewBox="0 0 200 120" aria-hidden="true">${SSN_ART[k] || ""}</svg><span><small>${esc(t.tag)}${dd ? " · " + esc(dd) : ""}</small><b>${esc(t.title)}</b></span></div>` };
}
// 위 흰 띠 아래 가는 색 줄 + <html data-season> (모든 화면, 가독성에 영향 없는 3px)
function seasonApply() {
  const off = SSN.off(), k = off ? "" : SSN.key(), root = document.documentElement;
  if (k) { root.dataset.season = k; root.style.setProperty("--ssn-line", `linear-gradient(90deg,${SEASONS[k].line})`); }
  else { delete root.dataset.season; root.style.removeProperty("--ssn-line"); }
  SSN.cur = k ? k + "|" + seasonToday() : "";
}
// 날이 바뀌어 테마가 달라지면 저절로 다시 그림 (10분마다 확인 · 창을 다시 볼 때도 확인)
function seasonTick() {
  const want = SSN.off() ? "" : SSN.key() + "|" + seasonToday(); if (want === SSN.cur) return; // 날이 바뀌면 D-day·월 숫자도 다시
  seasonApply();
  if (!S.me) { if ($("#login-form") && !$("#lg-o")) renderLogin(); return; }
  const b = $(".ssn-banner"); if (b || want) { const nb = document.createElement("div"); nb.innerHTML = seasonBannerHtml(); if (b) b.replaceWith(...nb.childNodes); else if ($("#view")?.dataset.r === "dashboard") route(); }
}
setInterval(seasonTick, 10 * 60e3);
document.addEventListener("visibilitychange", () => { if (!document.hidden) seasonTick(); });
// 띠의 [⋯]: 켜기·끄기, 테마 둘러보기 (관리자가 아니어도 이 PC 에서만 바뀝니다)
document.addEventListener("click", (e) => { if (e.target.closest("[data-ssn-set]")) seasonDialog(); });
function seasonDialog() {
  const today = seasonToday(), k0 = seasonKeyFor(today), y = +today.slice(0, 4), L = SEASON_LUNAR[y] || [];
  const rng = (d) => { const a = seasonAddDays(d, -SEASON_PRE_DAYS), b = seasonAddDays(d, SEASON_POST_DAYS); return `${+a.slice(5, 7)}/${+a.slice(8)} ~ ${+b.slice(5, 7)}/${+b.slice(8)}`; };
  const when = { xmas: "12/18 ~ 12/25", found: "11/1 ~ 11/2", seol: L[0] ? rng(L[0]) : "", chuseok: L[1] ? rng(L[1]) : "" };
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
