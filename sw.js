/* Service worker: shows the phone / browser notification when the server sends one (even if the app is closed) and opens the right page on tap */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('push', e => {
  let d = {}; try { d = e.data ? e.data.json() : {}; } catch (x) { d = {title: 'Bhakti Food Zone', body: e.data ? e.data.text() : ''}; }
  e.waitUntil(self.registration.showNotification(d.title || 'Bhakti Food Zone', {body: d.body || '', icon: d.icon || undefined, badge: d.icon || undefined, tag: d.tag || undefined, renotify: true, requireInteraction: true, vibrate: (d.tag || '').indexOf('oms-alarm') === 0 ? [500, 200, 500, 200, 500, 200, 500, 200, 500] : undefined, data: {url: d.url || './'}}));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = (e.notification.data && e.notification.data.url) || './';
  e.waitUntil(self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(list => {
    for (const c of list) { if (c.url.split('?')[0] === new URL(url, self.location).href.split('?')[0] && 'focus' in c) { c.navigate(url); return c.focus(); } }
    return self.clients.openWindow(url);
  }));
});
