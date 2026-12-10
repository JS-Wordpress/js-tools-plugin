/* No private payload, API response or HTML is stored by this worker. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', function (event) { event.respondWith(fetch(event.request)); });
self.addEventListener('push', function (event) {
	// Ignore payload content: lock-screen notifications must never expose submitted answers.
	event.waitUntil(self.registration.showNotification(self.jsToolsNotification.title, {
		body: self.jsToolsNotification.body,
		tag: 'js-tools-inbox',
		data: {url: self.jsToolsNotification.url}
	}));
});
self.addEventListener('notificationclick', function (event) {
	event.notification.close();
	const destination = new URL(self.jsToolsNotification.url, self.location.origin).href;
	event.waitUntil(self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(async function (clients) {
		const scope = new URL(self.registration.scope);
		for (const client of clients) {
			const url = new URL(client.url);
			if (url.origin === scope.origin && url.pathname.startsWith(scope.pathname)) {
				await client.navigate(destination);
				return client.focus();
			}
		}
		return self.clients.openWindow(destination);
	}));
});
