"use strict";

const legacy = self.registration.scope === self.location.origin + "/fmb/";
const prefix = "kalimi-portal-static-";
const version = prefix + "1";
const assets = new Map([
  ["/assets/css/portal.css?v=1", "style"],
  ["/fmb/assets/css/main.css?v=1", "style"],
  ["/fmb/assets/img/bg-header.avif", "image"],
  ["/rsvp/assets/img/logo.avif", "image"],
  ["/assets/img/icon-192.png", "image"],
]);

self.addEventListener("install", event => event.waitUntil(self.skipWaiting()));
self.addEventListener("activate", event => event.waitUntil((async () => {
  if (!legacy) {
    const keys = await caches.keys();
    await Promise.all(keys.filter(key => key.startsWith("fmb-kalimi-cache-") ||
      (key.startsWith(prefix) && key !== version)).map(key => caches.delete(key)));
    await self.clients.claim();
  }
})()));

async function publicAsset(request) {
  const cache = await caches.open(version).catch(() => null);
  const hit = cache && await cache.match(request.url).catch(() => null);
  if (hit) return hit;
  const response = await fetch(request, { credentials: "omit" });
  const type = response.headers.get("Content-Type") || "";
  if (cache && response.status === 200 && !response.redirected &&
      /^(image\/(png|avif)|text\/css)\b/i.test(type) &&
      !/private|no-store/i.test(response.headers.get("Cache-Control") || "")) {
    await cache.put(request.url, response.clone()).catch(() => {});
  }
  return response;
}

self.addEventListener("fetch", event => {
  const request = event.request;
  if (request.method !== "GET" || request.headers.has("range")) return;
  const url = new URL(request.url);
  const path = url.pathname;
  if (url.origin !== self.location.origin ||
      (legacy && !path.startsWith("/fmb/")) ||
      !(path === "/" || path === "/index.php" || /^\/(fmb|jamaat|rsvp)\//.test(path) ||
        assets.has(path + url.search))) return;

  if (assets.get(path + url.search) === request.destination &&
      !request.headers.has("authorization")) {
    event.respondWith(publicAsset(request));
    return;
  }

  const network = fetch(request, { cache: "no-store" });
  event.respondWith(request.mode !== "navigate" ? network : network.catch(() =>
    new Response('<!doctype html><meta name="viewport" content="width=device-width"><title>Offline</title><h1>You are offline</h1><p>Reconnect and reload to access Kalimi Jamaat services.</p>', {
      status: 503,
      headers: { "Content-Type": "text/html; charset=utf-8", "Cache-Control": "no-store" },
    })
  ));
});
