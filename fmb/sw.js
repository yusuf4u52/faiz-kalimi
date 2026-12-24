"use strict";

const prefix = "fmb-kalimi-cache-";
const cacheName = prefix + "3.0.0";
const publicAssets = new Map([
  ["/fmb/assets/img/logo-192x192.png", "image"],
  ["/fmb/assets/css/main.css", "style"],
  ["/fmb/assets/js/main.js", "script"],
  ["/fmb/assets/js/menu.js", "script"],
]);

self.addEventListener("install", event => event.waitUntil(self.skipWaiting()));
self.addEventListener("activate", event => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter(key => key.startsWith(prefix) && key !== cacheName)
      .map(key => caches.delete(key)));
    await self.clients.claim();
  })());
});

async function publicAsset(request) {
  const cache = await caches.open(cacheName);
  const hit = await cache.match(request);
  if (hit) return hit;
  const response = await fetch(request);
  const type = response.headers.get("Content-Type") || "";
  if (response.status === 200 && !response.redirected &&
      /^(image\/png|text\/css|(application|text)\/javascript)\b/i.test(type) &&
      !/private|no-store/i.test(response.headers.get("Cache-Control") || "")) {
    await cache.put(request, response.clone()).catch(() => {});
  }
  return response;
}

self.addEventListener("fetch", event => {
  const request = event.request;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || !url.pathname.startsWith("/fmb/") ||
      request.method !== "GET" || request.headers.has("range")) return;

  if (publicAssets.get(url.pathname) === request.destination &&
      (/^\?v=\d+$/.test(url.search) || (!url.search && request.destination === "image"))) {
    event.respondWith(publicAsset(request));
    return;
  }

  const network = fetch(request, { cache: "no-store" });
  event.respondWith(request.mode !== "navigate" ? network : network.catch(() =>
    new Response('<!doctype html><meta name="viewport" content="width=device-width"><title>FMB offline</title><h1>Offline</h1><p>Reconnect and refresh to see the current menu.</p>', {
      status: 503,
      headers: { "Content-Type": "text/html; charset=utf-8", "Cache-Control": "no-store" },
    })
  ));
});

// Workbox is optional (only used for Google Analytics offline buffering
// below). Wrapped so that a blocked/unreachable CDN can't throw during SW
// script evaluation and take down the whole service worker install.
try {
  importScripts(
    "https://storage.googleapis.com/workbox-cdn/releases/6.0.2/workbox-sw.js",
  );
  if (typeof workbox !== "undefined" && workbox.googleAnalytics) {
    workbox.googleAnalytics.initialize();
  }
} catch (e) {
  console.log("PWA: Workbox failed to load, continuing without it.", e.message);
}
