/**
 * 极简 Service Worker - 离线缓存网页壳 (不缓存鉴权接口与受保护目标数据)
 */
const CACHE_NAME = '404-checker-v12';
const ASSETS = [
  './',
  './index.html',
  './css/style.css',
  './js/app.js',
  './manifest.json'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS);
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  const url = event.request.url;
  // 绝不拦截或缓存 gate.php 鉴权与目标数据接口，以及跨域探测请求
  if (
    !url.startsWith(self.location.origin) ||
    url.includes('/gate.php') ||
    url.includes('targets.json') ||
    url.includes('targets.local.json')
  ) {
    return;
  }

  event.respondWith(
    caches.match(event.request).then((cached) => {
      return cached || fetch(event.request);
    })
  );
});
