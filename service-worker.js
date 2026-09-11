const CACHE_NAME = "igarassu-noticias-v6";
const APP_SHELL = [
  "/igarassunoticias/",
  "/igarassunoticias/index.php",
  "/igarassunoticias/styles.css",
  "/igarassunoticias/logo.png",
  "/igarassunoticias/icons/icon-192.png",
  "/igarassunoticias/icons/icon-512.png",
  "/igarassunoticias/tiago.png",
  "/igarassunoticias/anunie.png",
  "/igarassunoticias/manifest.webmanifest"
];

self.addEventListener("install", (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(APP_SHELL))
  );
  self.skipWaiting();
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(
        keys
          .filter((key) => key !== CACHE_NAME)
          .map((key) => caches.delete(key))
      )
    )
  );
  self.clients.claim();
});

self.addEventListener("fetch", (event) => {
  const { request } = event;

  if (request.method !== "GET") {
    return;
  }

  if (request.mode === "navigate") {
    event.respondWith(
      fetch(request)
        .then((response) => {
          const copy = response.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
          return response;
        })
        .catch(async () => {
          const cached = await caches.match(request);
          return cached || caches.match("/igarassunoticias/index.php");
        })
    );
    return;
  }

  const url = new URL(request.url);
  const isFreshAsset =
    url.origin === self.location.origin &&
    /\.(css|js|webmanifest)$/i.test(url.pathname);

  if (isFreshAsset) {
    event.respondWith(
      fetch(request)
        .then((response) => {
          if (!response || response.status !== 200 || response.type !== "basic") {
            return response;
          }

          const copy = response.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
          return response;
        })
        .catch(() => caches.match(request))
    );
    return;
  }

  event.respondWith(
    caches.match(request).then((cached) => {
      if (cached) {
        return cached;
      }

      return fetch(request).then((response) => {
        if (!response || response.status !== 200 || response.type !== "basic") {
          return response;
        }

        const copy = response.clone();
        caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
        return response;
      });
    })
  );
});
