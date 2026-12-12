/* Service Worker para Mis sitios - Modo Offline (GitHub Pages + iOS Safari PWA) */
const SHELL_CACHE = 'mis-sitios-shell-v12';
const CDN_CACHE = 'mis-sitios-cdn-v5';
const TILES_CACHE = 'mis-sitios-tiles-v9';
const MAX_CACHED_TILES = 400;

const APP_SHELL_URLS = [
    './',
    './index.html',
    './manifest.json',
    './icon.png'
];

const CDN_URLS = [
    'https://cdn.tailwindcss.com',
    'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css',
    'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js',
    'https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.css',
    'https://unpkg.com/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js'
];

const CDN_HOSTS = [
    'cdn.tailwindcss.com',
    'unpkg.com',
    'cdn.jsdelivr.net'
];

const TILE_HOSTS = [
    'tile.openstreetmap.org',
    'basemaps.cartocdn.com',
    'server.arcgisonline.com'
];

const API_HOSTS = [
    'nominatim.openstreetmap.org',
    'api.open-meteo.com',
    'archive-api.open-meteo.com',
    'api.open-elevation.com'
];

function hostMatches(hostname, list) {
    return list.some(function (h) {
        return hostname === h || hostname.endsWith('.' + h);
    });
}

async function cacheCdnUrl(cache, url) {
    try {
        const res = await fetch(url, { mode: 'cors', redirect: 'follow' });
        if (res && (res.ok || res.type === 'opaque')) {
            await cache.put(url, res.clone());
            return;
        }
    } catch (e) {}
    try {
        const req = new Request(url, { mode: 'no-cors', redirect: 'follow' });
        const res2 = await fetch(req);
        if (res2) await cache.put(url, res2.clone());
    } catch (e2) {}
}

async function trimCache(cacheName, maxEntries) {
    try {
        const cache = await caches.open(cacheName);
        const keys = await cache.keys();
        if (keys.length > maxEntries) {
            const overflow = keys.length - maxEntries;
            for (let i = 0; i < overflow; i++) {
                await cache.delete(keys[i]);
            }
        }
    } catch (e) {}
}

function fetchWithTimeout(request, timeoutMs) {
    return new Promise(function (resolve, reject) {
        const timer = setTimeout(function () {
            reject(new Error('network-timeout'));
        }, timeoutMs);
        fetch(request).then(function (res) {
            clearTimeout(timer);
            resolve(res);
        }, function (err) {
            clearTimeout(timer);
            reject(err);
        });
    });
}

self.addEventListener('install', function (event) {
    event.waitUntil((async function () {
        const shellCache = await caches.open(SHELL_CACHE);
        await Promise.allSettled(APP_SHELL_URLS.map(function (u) {
            return shellCache.add(u);
        }));
        const cdnCache = await caches.open(CDN_CACHE);
        await Promise.allSettled(CDN_URLS.map(function (u) {
            return cacheCdnUrl(cdnCache, u);
        }));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', function (event) {
    const keep = [SHELL_CACHE, CDN_CACHE, TILES_CACHE];
    event.waitUntil((async function () {
        const names = await caches.keys();
        await Promise.all(names.map(function (name) {
            if (keep.indexOf(name) === -1) return caches.delete(name);
            return Promise.resolve();
        }));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', function (event) {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);

    // 0. Backend PHP propio (api.php): nunca cachear en SW; las fotos usan caché HTTP del navegador
    if (url.origin === self.location.origin && (url.pathname.endsWith('/api.php') || url.pathname === '/api.php')) {
        return;
    }

    // 1. APIs dinámicas (geocodificación, altitud, clima): siempre red directa
    if (hostMatches(url.hostname, API_HOSTS)) {
        return;
    }

    // 2. Navegación HTML principal: red con límite de 2.5s -> respaldo inmediato desde caché
    if (req.mode === 'navigate' || (url.origin === self.location.origin && (url.pathname.endsWith('/') || url.pathname.endsWith('/index.html')))) {
        event.respondWith((async function () {
            const cache = await caches.open(SHELL_CACHE);
            try {
                const netRes = await fetchWithTimeout(req, 2500);
                if (netRes && netRes.ok) {
                    cache.put('./index.html', netRes.clone());
                    cache.put('./', netRes.clone());
                    return netRes;
                }
            } catch (e) {}
            const cached = (await cache.match(req)) || (await cache.match('./index.html')) || (await cache.match('./'));
            if (cached) return cached;
            return fetch(req);
        })());
        return;
    }

    // 3. Librerías CDN (Tailwind, Leaflet, MarkerCluster): caché primero + guardado en red
    if (hostMatches(url.hostname, CDN_HOSTS)) {
        event.respondWith((async function () {
            const cache = await caches.open(CDN_CACHE);
            const cached = await cache.match(req, { ignoreSearch: false });
            if (cached) return cached;
            try {
                const netRes = await fetch(req);
                if (netRes && (netRes.ok || netRes.type === 'opaque')) {
                    cache.put(req, netRes.clone());
                }
                return netRes;
            } catch (e) {
                const fallback = await cache.match(req.url);
                if (fallback) return fallback;
                return new Response('', { status: 503, statusText: 'Offline' });
            }
        })());
        return;
    }

    // 4. Mosaicos de mapa (OSM / Esri): caché primero para zonas ya visitadas offline + refresco en segundo plano
    if (hostMatches(url.hostname, TILE_HOSTS)) {
        event.respondWith((async function () {
            const cache = await caches.open(TILES_CACHE);
            const cached = await cache.match(req);
            const networkPromise = fetch(req).then(function (netRes) {
                if (netRes && (netRes.ok || netRes.type === 'opaque')) {
                    cache.put(req, netRes.clone()).then(function () {
                        trimCache(TILES_CACHE, MAX_CACHED_TILES);
                    });
                }
                return netRes;
            }).catch(function () { return null; });

            if (cached) {
                event.waitUntil(networkPromise);
                return cached;
            }
            const netRes = await networkPromise;
            if (netRes) return netRes;
            return new Response('', { status: 504, statusText: 'Offline Tile' });
        })());
        return;
    }

    // 5. Otros recursos propios (manifest.json, iconos): caché primero
    if (url.origin === self.location.origin) {
        event.respondWith((async function () {
            const cache = await caches.open(SHELL_CACHE);
            const cached = await cache.match(req);
            if (cached) return cached;
            try {
                const netRes = await fetch(req);
                if (netRes && netRes.ok) cache.put(req, netRes.clone());
                return netRes;
            } catch (e) {
                return new Response('', { status: 503, statusText: 'Offline' });
            }
        })());
    }
});
