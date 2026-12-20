/* MRS Service Worker — 화면 파일만 캐시(오프라인에서도 앱 실행), api 는 항상 네트워크 */
const CACHE = "mrs-shell-v2.6.0"; // 프로그램 버전 = 이 값 (주.부.수). 2026-12-18 사용자 지시로 1.0.153 다음을 2.0.0 으로: 화면 전면 변경=주, 기능 추가=부, 작은 수정=수
const JS = ["core", "season", "nav", "worklog", "incident", "auth", "dashboard", "wizard", "report", "reports", "customers", "sitesplit", "equipment", "logs", "forms", "users", "settings", "collect", "usage", "qrscan", "boot"]; // index.php 의 $JS 와 같은 목록 · 같은 순서
const SHELL = ["./", "assets/app.css", ...JS.map((n) => `assets/js/${n}.js`), "assets/icons/mrs-192.png", "assets/icons/mrs-512.png",
  "assets/img/logo_color.png", "manifest.webmanifest"];

self.addEventListener("install", (e) => {
  e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).catch(() => {}).then(() => self.skipWaiting()));
});
self.addEventListener("activate", (e) => {
  e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});
self.addEventListener("fetch", (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== "GET" || url.origin !== location.origin || url.pathname.includes("/api/") || url.pathname.endsWith("install.php") || url.pathname.includes("/vendor/")) return; // 7-Zip(WASM) 등 큰 파일은 캐시하지 않음
  e.respondWith(
    fetch(e.request).then((res) => {
      if (res.ok && res.type === "basic") { const copy = res.clone(); caches.open(CACHE).then((c) => c.put(e.request, copy)); }
      return res;
    }).catch(() => caches.match(e.request).then((hit) => hit || caches.match(e.request, { ignoreSearch: true }))) // 인터넷이 안 되면 마지막에 받은 판 그대로, 없으면 설치 때 받아 둔 것
  );
});
