// Service worker para Web Push. El frontend lo registra con navigator.serviceWorker.register('/sw.js').
self.addEventListener('push', (event) => {
    const data = event.data ? event.data.json() : {};

    event.waitUntil(
        self.registration.showNotification(data.title || 'Sweet Store', {
            body: data.body,
            tag: data.tag,
            renotify: !!data.renotify,
            data: data.data || {},
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            if (clients.length) return clients[0].focus();
            return self.clients.openWindow('/');
        }),
    );
});
