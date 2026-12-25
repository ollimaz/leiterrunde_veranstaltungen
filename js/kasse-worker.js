/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Keeps the page of the till, its script and its styles on the laptop, so that
 * it opens without internet and with an expired login. Only these files: names
 * and sales are none of its business. CONFIG is put in front by the server; a
 * new version of the app changes it, and the browser then fetches everything again.
 */
/* global CONFIG */
const CACHE = 'leiterrunde-kasse-' + CONFIG.version;

self.addEventListener('install', (event) => event.waitUntil((async () => {
	const files = await Promise.all([CONFIG.page, ...CONFIG.assets].map(async (url) => {
		const res = await fetch(url, { cache: 'reload', credentials: 'same-origin' });
		// A redirect leads to the login page, which must not take the place of the till.
		if (!res.ok || res.redirected) throw new Error('Could not load ' + url);
		return [url, res];
	}));
	const cache = await caches.open(CACHE);
	await Promise.all(files.map(([url, res]) => cache.put(url, res)));
	await self.skipWaiting();
})()));

self.addEventListener('activate', (event) => event.waitUntil((async () => {
	for (const name of await caches.keys()) if (name.startsWith('leiterrunde-kasse-') && name !== CACHE) await caches.delete(name);
	await self.clients.claim();
})()));

self.addEventListener('fetch', (event) => {
	const url = new URL(event.request.url);
	if (event.request.method !== 'GET' || url.origin !== self.location.origin) return;
	const isPage = url.pathname === CONFIG.page;
	if (!isPage && !CONFIG.assets.includes(url.pathname + url.search)) return;
	event.respondWith((async () => {
		const cache = await caches.open(CACHE);
		return await cache.match(isPage ? CONFIG.page : event.request) || fetch(event.request);
	})());
});
