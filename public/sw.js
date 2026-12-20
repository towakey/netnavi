// NETNAVIをインストール可能にするための最小Service Worker。
// 認証が必要なアプリなのでキャッシュは一切せず、全リクエストをネットワークへ素通しする。
self.addEventListener('install', (event) => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', () => {
    // respondWithを呼ばないのでブラウザの通常通りネットワークへ行く
});
