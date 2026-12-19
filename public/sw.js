/* Service Worker: hält die App-Dateien offline bereit und zeigt Benachrichtigungen. Fahrplandaten werden nie zwischengespeichert. */
const CACHE = 'mobility-shell-1.8';
const SHELL = [
  './', 'index.html', 'app.css', 'app.js', 'manifest.webmanifest',
  'app-icons/icon.svg', 'app-icons/icon-192.png', 'app-icons/icon-512.png', 'app-icons/favicon-32.png',
  'fonts/inter-latin-400-normal.woff2', 'fonts/inter-latin-600-normal.woff2',
  'fonts/inter-latin-700-normal.woff2', 'fonts/inter-latin-800-normal.woff2',
];
self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin) return;
  if (url.pathname.endsWith('api.php') || url.pathname.includes('admin') || url.pathname.endsWith('install.php') || url.pathname.includes('/fahrt')) return;
  // Erst Netz (damit Updates sofort ankommen), offline aus dem Speicher
  e.respondWith(
    fetch(e.request).then(res => {
      if (res.ok) { const copy = res.clone(); caches.open(CACHE).then(c => c.put(e.request, copy)); }
      return res;
    }).catch(() => caches.match(e.request).then(r => r || caches.match('index.html')))
  );
});

// ---------- Benachrichtigungen ----------
self.addEventListener('push', e => {
  let m = {};
  try { m = e.data ? e.data.json() : {}; } catch { m = { title: 'Mobility', body: e.data ? e.data.text() : '' }; }
  const opts = {
    body: m.body || '',
    tag: m.tag || undefined,
    renotify: !!m.tag && !m.silent,
    silent: !!m.silent,
    icon: 'app-icons/icon-192.png',
    badge: 'app-icons/icon-192.png',
    data: { key: m.key || '', url: m.url || './', device: m.device || '' },
  };
  if (!m.silent && Array.isArray(m.vibrate)) opts.vibrate = m.vibrate;
  if (Array.isArray(m.actions)) opts.actions = m.actions.slice(0, 2);
  e.waitUntil(self.registration.showNotification(m.title || 'Mobility', opts));
});

self.addEventListener('notificationclick', e => {
  const n = e.notification;
  const d = n.data || {};
  n.close();
  if (e.action === 'mute') {
    // „Bin nicht im Zug“: für diese Fahrt keine Aussteige-Hinweise mehr
    e.waitUntil(fetch('api.php?a=push.mute', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Mobility': '1' },
      body: JSON.stringify({ device: d.device, key: d.key }),
    }).catch(() => {}));
    return;
  }
  e.waitUntil((async () => {
    const list = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const own = list.find(c => new URL(c.url).origin === location.origin);
    if (own) {
      await own.focus();
      own.postMessage({ type: 'openTrip', key: d.key });
      return;
    }
    await self.clients.openWindow(new URL(d.url || './', self.registration.scope).href);
  })());
});
