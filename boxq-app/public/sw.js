const CACHE_NAME = 'boxq-shell-v2';
const STATIC_CACHE = 'boxq-static-v2';
const APP_SHELL = ['/', '/manifest.webmanifest'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(APP_SHELL)).catch(() => undefined)
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(
                keys
                    .filter((key) => key !== CACHE_NAME && key !== STATIC_CACHE)
                    .map((key) => caches.delete(key))
            )
        ).then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);

    // Never cache non-GET requests, API traffic, or cross-origin opaque responses blindly
    if (req.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/api/')) {
        return;
    }

    // CacheFirst for immutable hashed Vite static assets
    if (url.pathname.startsWith('/assets/')) {
        event.respondWith(
            caches.open(STATIC_CACHE).then(async (cache) => {
                const cached = await cache.match(req);
                if (cached) return cached;
                const response = await fetch(req);
                if (response.ok) {
                    cache.put(req, response.clone()).catch(() => undefined);
                }
                return response;
            })
        );
        return;
    }

    // NetworkFirst for HTML navigations & manifest
    if (req.mode === 'navigate' || url.pathname === '/manifest.webmanifest') {
        event.respondWith(
            fetch(req)
                .then((response) => {
                    if (response.ok) {
                        caches.open(CACHE_NAME).then((cache) => cache.put(req, response.clone())).catch(() => undefined);
                    }
                    return response;
                })
                .catch(() => caches.match(req))
        );
    }
});
