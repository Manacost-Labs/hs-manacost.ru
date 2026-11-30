const CACHE_NAME = 'hs-manacost-pwa-v1';
const PRECACHE_URLS = [
  '/offline.html',
  '/pwa-icons/icon-192.png',
  '/pwa-icons/icon-512.png'
];

// The admin and the login page never use the offline page. Keeping them off the worker means a
// page switch in wp-admin does not wait for the worker to start and relay the request.
const isAdminPath = (pathname) => pathname.startsWith('/wp-admin/') || pathname === '/wp-admin' || pathname === '/wp-login.php';

self.addEventListener('install', (event) => {
  // Static routing (Chrome 123+): these requests go straight to the network without starting the worker.
  if (typeof event.addRoutes === 'function' && typeof URLPattern === 'function') {
    event.waitUntil(event.addRoutes(['/wp-admin', '/wp-admin/*', '/wp-login.php'].map((pathname) => ({
      condition: { urlPattern: new URLPattern({ pathname }) },
      source: 'network'
    }))).catch(() => {}));
  }
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then((cache) => cache.addAll(PRECACHE_URLS))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((names) => Promise.all(
        names
          .filter((name) => name.startsWith('hs-manacost-pwa-') && name !== CACHE_NAME)
          .map((name) => caches.delete(name))
      ))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);

  if (request.method !== 'GET' || url.origin !== self.location.origin || isAdminPath(url.pathname)) {
    return;
  }

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(() => caches.match('/offline.html'))
    );
    return;
  }

  if (PRECACHE_URLS.includes(url.pathname)) {
    event.respondWith(caches.match(request).then((cached) => cached || fetch(request)));
  }
});
