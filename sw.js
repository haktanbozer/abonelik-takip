const CACHE_NAME = 'abonelik-takip-v3';
const STATIC_ASSETS = [
    './dist/style.css',
    './assets/app.js',
    './assets/vendor/sweetalert2.all.min.js',
    './offline.html',
    './manifest.json',
    './icons/favicon.png',
    './icons/icon-192x192.png',
    './icons/icon-512x512.png'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => {
            return cache.addAll(STATIC_ASSETS);
        })
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => {
            return Promise.all(
                keys.map((key) => {
                    if (key !== CACHE_NAME) {
                        return caches.delete(key);
                    }
                })
            );
        })
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    if (event.request.method !== 'GET') return;

    event.respondWith(
        fetch(event.request).catch(() => {
            return caches.match(event.request, { ignoreSearch: true }).then((response) => {
                if (response) return response;
                if ((event.request.headers.get('accept') || '').includes('text/html')) {
                    return caches.match('./offline.html');
                }
                return Response.error();
            });
        })
    );
});
