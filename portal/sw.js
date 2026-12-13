/* DATANEX 통합 첫 화면 서비스 워커 1.2.0
   설치(바탕화면·홈 화면 아이콘)를 위한 것. 저장해 두지 않고 늘 서버에서 새로 받습니다. */
self.addEventListener("install", function () { self.skipWaiting(); });
self.addEventListener("activate", function (e) { e.waitUntil(self.clients.claim()); });
self.addEventListener("fetch", function () { /* 그대로 네트워크로 */ });
