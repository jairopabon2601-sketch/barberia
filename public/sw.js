/*
 * Service worker básico de la barbería.
 *  - Los archivos versionados de /build/assets y los íconos se guardan (cache primero).
 *  - Las páginas NUNCA se guardan (tienen datos del personal y de clientes): siempre van a la red y,
 *    si no hay internet, se muestra /offline.html.
 *  - Livewire, la API y todo lo que no sea GET del mismo sitio pasan directo, sin tocar.
 * Al cambiar este archivo, sube VERSION para renovar la caché.
 */
const VERSION = 'v1';
const STATIC_CACHE = `barberia-static-${VERSION}`;
const OFFLINE_URL = '/offline.html';
const PRECACHE = [OFFLINE_URL, '/icons/icon-192.png', '/icons/icon-512.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(STATIC_CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k.startsWith('barberia-') && k !== STATIC_CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return; // no intervenir
    }

    // Páginas: red siempre; sin internet, pantalla "sin conexión".
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
        return;
    }

    // Archivos estáticos versionados: cache primero.
    if (url.pathname.startsWith('/build/assets/') || url.pathname.startsWith('/icons/')) {
        event.respondWith(
            caches.match(request).then((cached) => cached || fetch(request).then((response) => {
                if (response.ok) {
                    const copy = response.clone();
                    caches.open(STATIC_CACHE).then((cache) => cache.put(request, copy));
                }
                return response;
            }))
        );
    }
    // Todo lo demás (Livewire, API, enlaces firmados...) pasa directo a la red.
});
