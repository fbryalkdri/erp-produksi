/* CONTOH PRODUKSI service worker: shows order notifications. A push arrives without text, so the worker asks the
   server for the signed-in user's newest notices and shows each one. */
const scopeUrl = new URL(self.registration.scope);
const latestUrl = new URL('notifikasi/terbaru', scopeUrl).href;
const icon = new URL('brand/apple-touch-icon.png', scopeUrl).href;
const badge = new URL('brand/favicon.png', scopeUrl).href;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        let notices = [];
        try {
            const response = await fetch(latestUrl, { credentials: 'include', headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (response.ok) notices = (await response.json()).notifications || [];
        } catch (error) { /* offline or signed out: fall back to a generic notice */ }
        if (notices.length === 0) {
            notices = [{ title: 'CONTOH PRODUKSI', body: 'Ada kabar order baru. Buka aplikasi untuk melihatnya.', url: scopeUrl.href }];
        }
        await Promise.all(notices.reverse().map((notice) => self.registration.showNotification(notice.title, {
            body: notice.body, icon, badge, tag: notice.url, renotify: true, data: { url: notice.url },
        })));
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = event.notification.data?.url || scopeUrl.href;
    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const open = windows.find((client) => client.url.startsWith(scopeUrl.origin));
        if (open) {
            await open.focus();
            return open.navigate(url);
        }
        return self.clients.openWindow(url);
    })());
});
