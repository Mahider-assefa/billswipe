/* BillSwipe service worker.
   - Static assets work offline.
   - Pages and the API always go to the network (they hold private, live data).
   - If the network is down, people see the offline page instead of a browser error. */
const CACHE = 'billswipe-v1';
const PRECACHE = [
  'offline.html',
  'assets/app.css',
  'assets/app.js',
  'assets/fonts/anton-latin-400-normal.woff2',
  'assets/fonts/dm-sans-latin-400-normal.woff2',
  'assets/fonts/dm-sans-latin-500-normal.woff2',
  'assets/fonts/dm-sans-latin-700-normal.woff2',
  'assets/fonts/ibm-plex-mono-latin-400-normal.woff2',
  'assets/fonts/ibm-plex-mono-latin-600-normal.woff2',
  'assets/icons/icon-192.png',
  'assets/icons/icon-512.png'
];
const SCOPE = new URL(self.registration.scope);

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => cache.addAll(PRECACHE.map((p) => new Request(new URL(p, SCOPE), { cache: 'reload' }))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;
  const rel = url.pathname.slice(SCOPE.pathname.length);

  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(() => caches.match(new URL('offline.html', SCOPE).href))
    );
    return;
  }
  if (rel.startsWith('api/') || rel.startsWith('media/') || rel.startsWith('pay/')) return;

  if (rel.startsWith('assets/fonts/') || rel.startsWith('assets/icons/')) {
    event.respondWith(
      caches.match(req, { ignoreSearch: true }).then((hit) => hit || fetch(req).then((res) => {
        const copy = res.clone();
        caches.open(CACHE).then((c) => c.put(req, copy));
        return res;
      }))
    );
    return;
  }
  if (rel.startsWith('assets/')) {
    // Network first so updates arrive at once; cached copy when offline.
    event.respondWith(
      fetch(req).then((res) => {
        const copy = res.clone();
        caches.open(CACHE).then((c) => c.put(req, copy));
        return res;
      }).catch(() => caches.match(req, { ignoreSearch: true }))
    );
  }
});
