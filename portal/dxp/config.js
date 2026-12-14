/*
 * DATANEX 통합 첫 화면 설정
 * ------------------------------------------------------------
 * 이 파일만 고치면 됩니다. (메모장으로 열어 고친 뒤 FTP 로 다시 올리기)
 *  - url   : 눌렀을 때 들어갈 주소. 같은 서버면 "/pms/" 처럼 앞에 / 로 시작,
 *            다른 서버면 "https://..." 전체 주소.
 *  - show  : false 로 두면 그 시스템 카드를 감춥니다.
 *  - 순서   : 아래 목록 순서대로 화면에 나옵니다. 키보드 1·2·3 도 이 순서입니다.
 */
window.PORTAL_CONFIG = {
  company: "DATANEX",
  title: "DATANEX 통합 관리",
  systems: [
    {
      key: "pms",
      show: true,
      name: "PMS",
      full: "Parts Management System",
      ko: "파트관리시스템",
      desc: "파트 입출고 · 재고 · 반납 · 벤더 RMA",
      url: "/pms/",
      color: "#1969A5",
      color2: "#2f8fd8"
    },
    {
      key: "mrs",
      show: true,
      name: "MRS",
      full: "Maintenance Report System",
      ko: "유지보수 리포트 시스템",
      desc: "정기·특별 점검 보고서 · 작업계획서 · 로그 분석",
      url: "/mrs/",
      color: "#5b4fd6",
      color2: "#7d72e6"
    },
    {
      key: "cms",
      show: true,
      name: "CMS",
      full: "Customer Management System",
      ko: "고객관리시스템",
      desc: "고객 · 계약 · 담당자 관리",
      url: "/cms/",
      color: "#0f8a74",
      color2: "#25a88f"
    }
  ]
};
