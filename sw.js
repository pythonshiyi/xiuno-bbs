/* Resonance · Service Worker — conservative offline shell
   - navigations: network-first, offline fallback
   - versioned theme assets / core static: cache-first
   - everything else: network only (dynamic routes, uploads) */
'use strict';

var VERSION = 'resonance-v1';
var OFFLINE = '/offline.html';
var PRECACHE = [OFFLINE];

self.addEventListener('install', function (e) {
	e.waitUntil(
		caches.open(VERSION)
			.then(function (c) { return c.addAll(PRECACHE); })
			.then(function () { return self.skipWaiting(); })
	);
});

self.addEventListener('activate', function (e) {
	e.waitUntil(
		caches.keys().then(function (keys) {
			return Promise.all(keys.filter(function (k) { return k !== VERSION; })
				.map(function (k) { return caches.delete(k); }));
		}).then(function () { return self.clients.claim(); })
	);
});

self.addEventListener('fetch', function (e) {
	var req = e.request;
	if (req.method !== 'GET') return;

	var url;
	try { url = new URL(req.url); } catch (err) { return; }
	if (url.origin !== self.location.origin) return;

	// navigations → network first, offline fallback
	if (req.mode === 'navigate') {
		e.respondWith(
			fetch(req).catch(function () { return caches.match(OFFLINE); })
		);
		return;
	}

	// versioned theme assets + core static → cache first
	if (/^\/(?:plugin\/theme_(?:resonance|cyberpunk)\/view|view\/(?:css|js|font|img))\//.test(url.pathname)) {
		e.respondWith(
			caches.open(VERSION).then(function (c) {
				return c.match(req).then(function (hit) {
					if (hit) return hit;
					return fetch(req).then(function (res) {
						if (res && res.status === 200 && (res.type === 'basic' || res.type === 'default')) {
							try { c.put(req, res.clone()); } catch (err) {}
						}
						return res;
					});
				});
			})
		);
		return;
	}
	// dynamic routes / uploads → network only (not cached)
});
