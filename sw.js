// BitStream Service Worker - PWA Support
// The cache name follows the served plugin/sw.js version, so an update starts a fresh cache
// and `activate` deletes the old one.
const CACHE_NAME = 'bitstream-' + (typeof BITSTREAM_CACHE_VERSION !== 'undefined' ? BITSTREAM_CACHE_VERSION : 'v4');
// Upper bound for runtime-cached entries (precached files are never evicted).
const MAX_RUNTIME_ENTRIES = 80;

const siteUrl = typeof BITSTREAM_SITE_URL !== 'undefined' ? BITSTREAM_SITE_URL : '/bitstream/';
const FEED_PATH = (function() {
  try {
    return new URL(siteUrl, self.location.origin).pathname;
  } catch (e) {
    return '/bitstream/';
  }
})();

const SUB_PATH = (function() {
  try {
    const path = new URL(siteUrl, self.location.origin).pathname;
    const idx = path.lastIndexOf('bitstream/');
    if (idx !== -1) {
      return path.substring(0, idx);
    }
    return '/';
  } catch (e) {
    return '/';
  }
})();

const PLUGIN_PATH = (function() {
  if (typeof BITSTREAM_PLUGIN_URL !== 'undefined') {
    try {
      const p = new URL(BITSTREAM_PLUGIN_URL, self.location.origin).pathname;
      return p.endsWith('/') ? p : p + '/';
    } catch (e) {}
  }
  return SUB_PATH + 'wp-content/plugins/bitstream/';
})();

// Helper to check if request is for the main feed page
function isFeedPage(urlStr) {
  try {
    const requestUrl = new URL(urlStr);
    const feedUrl = new URL(siteUrl, self.location.origin);
    const reqPath = requestUrl.pathname.replace(/\/$/, '');
    const feedPath = feedUrl.pathname.replace(/\/$/, '');
    return reqPath === feedPath || reqPath === feedPath + '/index.php';
  } catch (e) {
    return false;
  }
}

// Store a runtime response, replacing older versions of the same file (?ver=…) and
// evicting the oldest runtime entries beyond MAX_RUNTIME_ENTRIES.
function putRuntime(request, response) {
  return caches.open(CACHE_NAME).then(cache => {
    const path = new URL(request.url).pathname;
    return cache.keys().then(keys => Promise.all(
      keys.filter(key => {
        const keyUrl = new URL(key.url);
        return keyUrl.pathname === path && key.url !== request.url;
      }).map(key => cache.delete(key))
    )).then(() => cache.put(request, response))
      .then(() => cache.keys())
      .then(keys => {
        const runtime = keys.filter(key => !PRECACHE_PATHS.has(new URL(key.url).pathname));
        const excess = runtime.length - MAX_RUNTIME_ENTRIES;
        return excess > 0 ? Promise.all(runtime.slice(0, excess).map(key => cache.delete(key))) : null;
      });
  }).catch(() => {/* quota or storage errors are not fatal */});
}

const ASSETS_TO_CACHE = [
  FEED_PATH,
  PLUGIN_PATH + 'assets/css/bitstream/base.css',
  PLUGIN_PATH + 'assets/css/bitstream/composer.css',
  PLUGIN_PATH + 'assets/css/bitstream/modals.css',
  PLUGIN_PATH + 'assets/css/bitstream/mobile-nav.css',
  PLUGIN_PATH + 'assets/css/bitstream/card-actions.css',
  PLUGIN_PATH + 'assets/css/bitstream/narrow-layout.css',
  PLUGIN_PATH + 'assets/css/bitstream/appearance.css',
  PLUGIN_PATH + 'assets/css/bitstream/settings.css',
  PLUGIN_PATH + 'assets/css/bitstream/rebit-mappings.css',
  PLUGIN_PATH + 'assets/css/bitstream/settings-common.css',
  PLUGIN_PATH + 'assets/css/bitstream/cropper.css',
  PLUGIN_PATH + 'assets/css/bitstream/mobile-composer.css',
  PLUGIN_PATH + 'assets/css/bitstream/gallery-lightbox.css',
  PLUGIN_PATH + 'assets/css/bitstream/share-image.css',
  PLUGIN_PATH + 'assets/css/bitstream/moods.css',
  PLUGIN_PATH + 'assets/css/bitstream/card-text.css',
  PLUGIN_PATH + 'assets/css/bitstream/emoji-picker.css',
  PLUGIN_PATH + 'assets/css/bitstream/cards.css',
  PLUGIN_PATH + 'assets/css/bitstream/toasts.css',
  PLUGIN_PATH + 'assets/js/bitstream.js',
  PLUGIN_PATH + 'manifest.json',
  PLUGIN_PATH + 'assets/images/logo_192.png',
  PLUGIN_PATH + 'assets/images/logo_512.png',
  PLUGIN_PATH + 'assets/images/bitstream.svg',
  PLUGIN_PATH + 'assets/images/logo_nightly_192.png',
  PLUGIN_PATH + 'assets/images/logo_nightly_512.png',
  PLUGIN_PATH + 'assets/images/bitstream-nightly.svg',
  PLUGIN_PATH + 'assets/images/new-bit-192.png',
  PLUGIN_PATH + 'assets/images/new-rebit-192.png'
];

const PRECACHE_PATHS = new Set(ASSETS_TO_CACHE);

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then(cache => {
        return Promise.all(
          ASSETS_TO_CACHE.map(url => {
            return cache.add(url).catch(err => {
              console.warn(`BitStream SW: Failed to cache ${url}:`, err);
            });
          })
        );
      })
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(cacheNames => {
      return Promise.all(
        cacheNames.map(cacheName => {
          // Clean up old cache versions
          if ((cacheName.startsWith('bitstream-') || cacheName.startsWith('bitstream-feed-')) && cacheName !== CACHE_NAME) {
            return caches.delete(cacheName);
          }
        })
      );
    })
      // Navigation preload: the page request starts while the worker is still starting up.
      .then(() => self.registration.navigationPreload ? self.registration.navigationPreload.enable().catch(() => {}) : null)
      .then(() => self.clients.claim())
  );
});

// How long opening the feed waits for the network before showing the saved copy (when there
// is one): on a weak connection the app shows the feed instead of a blank screen.
const NAVIGATION_TIMEOUT_MS = 4000;

// The site's accent for the offline page, read from the feed's <meta name="theme-color"> each
// time the feed loads and kept in its own small cache. It is not printed into this script: a
// colour change would then count as a new service worker and reinstall it in every browser.
// The cache name has no "bitstream-" prefix, so updates and the logout purge keep it (it holds
// nothing private), and the offline page keeps the colour exactly when the feed copy is gone.
const THEME_CACHE = 'bs-offline-theme';
const THEME_KEY = 'theme.json';

function rememberTheme(response) {
  return response.text().then(html => {
    const meta = html.match(/<meta[^>]+name=["']theme-color["'][^>]*>/i);
    const color = meta && meta[0].match(/content=["'](#[0-9a-f]{6}|#[0-9a-f]{3})["']/i);
    if (!color) return null;
    return caches.open(THEME_CACHE).then(cache => cache.put(THEME_KEY, new Response(JSON.stringify({ accent: color[1] }), {
      headers: { 'Content-Type': 'application/json' }
    })));
  }).catch(() => {});
}

// '#fff' or '#111', whichever reads better on the colour (as BitStream_Colors::contrast_color()).
function contrastText(hex) {
  let h = hex.slice(1);
  if (h.length === 3) h = h.split('').map(c => c + c).join('');
  const lum = [0, 2, 4].map(i => {
    const x = parseInt(h.substr(i, 2), 16) / 255;
    return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4);
  });
  const l = 0.2126 * lum[0] + 0.7152 * lum[1] + 0.0722 * lum[2];
  return (1.05 / (l + 0.05)) >= ((l + 0.05) / 0.0555) ? '#fff' : '#111';
}

function offlinePage() {
  return caches.open(THEME_CACHE)
    .then(cache => cache.match(THEME_KEY))
    .then(saved => saved ? saved.json() : null)
    .catch(() => null)
    .then(theme => {
      const accent = theme && /^#[0-9a-f]{3,6}$/i.test(theme.accent) ? theme.accent : '#fff';
      const text = accent === '#fff' ? '#111' : contrastText(accent);
      return new Response(
        '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="' + (theme ? accent : '#000') + '"><title>BitStream</title><style>body{font-family:system-ui,-apple-system,sans-serif;background:#000;color:#e5e5ea;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;padding:20px;text-align:center;box-sizing:border-box}h1{font-size:1.4rem;margin:0 0 0.5rem 0;color:#fff}p{color:#98989f;font-size:0.95rem;line-height:1.5;margin:0 0 1.5rem 0}button{background:' + accent + ';color:' + text + ';border:none;padding:12px 28px;border-radius:12px;font-size:1rem;font-weight:600;cursor:pointer}</style></head><body><div><h1>Cannot Connect to BitStream</h1><p>Please check your connection and try again.</p><button onclick="window.location.reload()">Retry</button></div></body></html>',
        {
          status: 503,
          statusText: 'Service Unavailable',
          headers: { 'Content-Type': 'text/html; charset=utf-8' }
        }
      );
    });
}

// The page from the network, using the preloaded response when the browser started one.
function networkNavigation(event) {
  return Promise.resolve(event.preloadResponse)
    .catch(() => null)
    .then(preloaded => preloaded || fetch(event.request));
}

self.addEventListener('fetch', event => {
  // Log share target requests for debugging
  if (event.request.url.includes('/bitstream/new-bit/') || event.request.url.includes('/bitstream/new-rebit/')) {
    console.log('BitStream SW: Share target request detected:', event.request.method, event.request.url);
  }
  
  // Intercept POST requests to share target to show upload progress
  if (event.request.method === 'POST' && 
      (event.request.url.includes('/bitstream/new-bit/') || 
       event.request.url.endsWith('/bitstream/new-bit') || 
       event.request.url.includes('/bitstream/new-bit?'))) {
    console.log('BitStream SW: Intercepting share target POST to show progress');
    event.respondWith(handleShareTargetPost(event.request));
    return;
  }
  
  // Don't intercept other POST requests - let them pass through to the server
  if (event.request.method === 'POST') {
    console.log('BitStream SW: Allowing POST request to pass through:', event.request.url);
    return;
  }

  // Network-first for the feed (fresh HTML and nonces), falling back to the saved copy when
  // offline or when the network is too slow.
  if (event.request.mode === 'navigate' && isFeedPage(event.request.url)) {
    const network = networkNavigation(event).then(response => {
      if (response && response.status === 200 && response.type === 'basic') {
        const responseToCache = response.clone();
        const responseForTheme = response.clone();
        event.waitUntil(caches.open(CACHE_NAME).then(cache => cache.put(FEED_PATH, responseToCache)).catch(() => {}));
        event.waitUntil(rememberTheme(responseForTheme));
      }
      return response;
    });
    // Keep the worker alive until the network answers, even after the saved copy was shown.
    event.waitUntil(network.catch(() => {}));

    event.respondWith(
      caches.match(FEED_PATH).then(cachedFeed => {
        if (!cachedFeed) {
          return network.catch(offlinePage);
        }
        // Only the plain feed (e.g. opening the app) may show the saved copy early: a link to a
        // bit, a filter or the page after posting (?highlight_bit=) must wait for the real page.
        const params = [...new URL(event.request.url).searchParams.keys()];
        if (params.some(key => key !== 'pwa')) {
          return network.catch(() => cachedFeed);
        }
        let timer;
        const slow = new Promise(resolve => { timer = setTimeout(() => resolve(cachedFeed), NAVIGATION_TIMEOUT_MS); });
        return Promise.race([network.catch(() => cachedFeed), slow]).finally(() => clearTimeout(timer));
      })
    );
    return;
  }

  // Other pages in scope: let the network answer, through the preloaded response if any.
  if (event.request.mode === 'navigate' && event.preloadResponse) {
    event.respondWith(networkNavigation(event));
    return;
  }

  // Static assets: only same-origin BitStream plugin files and WordPress core (wp-includes)
  // CSS/JS/fonts are cached (stale-while-revalidate). Other plugins' and themes' files and
  // cross-origin requests are left to the browser's HTTP cache.
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.origin !== self.location.origin) {
    return;
  }

  const isPluginAsset = url.pathname.startsWith(PLUGIN_PATH);
  const isCoreAsset = url.pathname.startsWith(SUB_PATH + 'wp-includes/');
  const isStaticFile = /\.(?:css|js|woff2?|ttf|otf|eot|png|svg|webp|jpe?g|gif)$/i.test(url.pathname);

  if ((isPluginAsset || isCoreAsset) && isStaticFile) {
    event.respondWith(
      caches.match(event.request).then(cachedResponse => {
        const network = fetch(event.request).then(networkResponse => {
          if (networkResponse && networkResponse.status === 200 && networkResponse.type === 'basic') {
            putRuntime(event.request, networkResponse.clone());
          }
          return networkResponse;
        });

        if (cachedResponse) {
          network.catch(() => {/* offline: keep serving the cached copy */});
          return cachedResponse;
        }

        return network;
      }).catch(() => Response.error())
    );
    return;
  }

  // Let other requests pass through normally
});

// Handle share target POST requests by saving payload to IndexedDB and redirecting
async function handleShareTargetPost(request) {
  try {
    const reqUrl = request.url;
    const reqMethod = request.method;
    const contentType = request.headers.get('content-type') || '';
    const contentLength = request.headers.get('content-length') || '';

    console.log('BitStream SW: handleShareTargetPost processing share target POST', {
      url: reqUrl,
      method: reqMethod,
      contentType: contentType,
      contentLength: contentLength
    });

    let formData = null;
    let parseError = null;

    // Clone request before reading formData so original request remains untouched for network fallback
    try {
      const reqClone = request.clone();
      formData = await reqClone.formData();
    } catch (err) {
      parseError = err.message || String(err);
      console.warn('BitStream SW: reqClone.formData() failed, trying request directly:', err);
      try {
        formData = await request.formData();
      } catch (directErr) {
        parseError = directErr.message || String(directErr);
      }
    }
    
    // Extract text/media values
    const title = (formData && typeof formData.get === 'function' ? formData.get('title') : '') || '';
    const text = (formData && typeof formData.get === 'function' ? formData.get('text') : '') || '';
    const url = (formData && typeof formData.get === 'function' ? formData.get('url') : '') || '';
    
    // Collect all candidate files from any field
    const fileCandidates = [];
    const pushCandidate = (item) => {
      if (!item) return;
      // Plain text strings are not files
      if (typeof item === 'string') return;
      // Blobs, Files, or file-like objects in Chromium
      if (typeof item === 'object') {
        if (!fileCandidates.includes(item)) {
          fileCandidates.push(item);
        }
      }
    };

    const debugInfo = {
      url: reqUrl,
      method: reqMethod,
      contentType: contentType,
      contentLength: contentLength,
      parseError: parseError,
      entryCount: 0,
      keys: [],
      fieldSummaries: []
    };

    if (formData && typeof formData.entries === 'function') {
      try {
        for (const [key, val] of formData.entries()) {
          debugInfo.entryCount++;
          debugInfo.keys.push(key);
          const isStr = typeof val === 'string';
          debugInfo.fieldSummaries.push({
            key: key,
            isString: isStr,
            type: typeof val,
            valType: val ? val.type : undefined,
            valName: val ? val.name : undefined,
            valSize: val ? val.size : undefined
          });

          if (!isStr) {
            pushCandidate(val);
          }
        }
      } catch (entriesErr) {
        debugInfo.entriesError = entriesErr.message || String(entriesErr);
      }

      const fieldNames = ['media', 'media[]', 'files', 'files[]', 'file', 'video', 'videos', 'image', 'images', 'attachment', 'attachments'];
      for (const name of fieldNames) {
        try {
          const list = formData.getAll(name);
          if (Array.isArray(list)) {
            list.forEach(pushCandidate);
          }
        } catch (_) {}
      }
    }

    // NETWORK FALLBACK:
    // If local Service Worker formData has 0 files, forward the untouched POST request directly to the server.
    // The server's BitStream_Share_Target::handle_media_share() processes $_FILES, uploads the media attachment to WordPress,
    // and redirects to the composer feed with media_ids.
    if (fileCandidates.length === 0) {
      console.log('BitStream SW: No files found in local formData. Forwarding POST request to network server for server-side processing...', {
        contentType,
        contentLength,
        reqUrl
      });
      try {
        const netResponse = await fetch(request);
        console.log('BitStream SW: Network share response received:', netResponse.status, netResponse.url, netResponse.redirected);
        if (netResponse.redirected && netResponse.url) {
          return Response.redirect(netResponse.url, 303);
        }
        if (netResponse.status >= 300 && netResponse.status < 400) {
          const loc = netResponse.headers.get('Location');
          if (loc) return Response.redirect(loc, 303);
        }
        return netResponse;
      } catch (netErr) {
        console.warn('BitStream SW: Network share fallback failed (possibly offline):', netErr);
        debugInfo.netFallbackError = netErr.message || String(netErr);
      }
    }

    const mediaFiles = [];
    for (const file of fileCandidates) {
      let detachedBlob = null;
      try {
        if (typeof file.slice === 'function') {
          detachedBlob = (typeof file.size === 'number' && file.size > 0)
            ? file.slice(0, file.size, file.type || 'video/mp4')
            : file.slice();
        }
      } catch (_) {}

      const effectiveBlob = detachedBlob || file;

      mediaFiles.push({
        blob: effectiveBlob,
        file: file,
        name: file.name || ('shared-video-' + Date.now() + '.mp4'),
        type: file.type || (effectiveBlob && effectiveBlob.type) || 'video/mp4',
        size: typeof file.size === 'number' ? file.size : 0,
        lastModified: file.lastModified || Date.now()
      });
    }

    console.log('BitStream SW: Collected media files for share:', mediaFiles.length, debugInfo);
    
    const sharedId = 'share-' + Date.now() + '-' + Math.random().toString(36).slice(2, 9);
    
    // Save to IndexedDB with robust completion handling and immediate db.close()
    await new Promise((resolve, reject) => {
      try {
        const dbRequest = indexedDB.open('bitstream-pwa-share-db', 2);
        dbRequest.onupgradeneeded = (event) => {
          try {
            const db = event.target.result;
            if (!db.objectStoreNames.contains('shared-payloads')) {
              db.createObjectStore('shared-payloads');
            }
          } catch (upgradeErr) {
            reject(upgradeErr);
          }
        };
        dbRequest.onblocked = () => {
          console.warn('BitStream SW: DB open blocked, falling back to unversioned open');
          try {
            const fallbackReq = indexedDB.open('bitstream-pwa-share-db');
            fallbackReq.onsuccess = (ev) => doSave(ev.target.result);
            fallbackReq.onerror = (ev) => reject(ev.target.error || fallbackReq.error);
          } catch (fbErr) {
            reject(fbErr);
          }
        };
        dbRequest.onerror = (event) => reject(event.target.error || dbRequest.error);
        dbRequest.onsuccess = (event) => doSave(event.target.result);

        function doSave(db) {
          try {
            db.onversionchange = () => { try { db.close(); } catch (_) {} };
            if (!db.objectStoreNames.contains('shared-payloads')) {
              try { db.close(); } catch (_) {}
              reject(new Error('shared-payloads store missing'));
              return;
            }
            const transaction = db.transaction('shared-payloads', 'readwrite');
            const store = transaction.objectStore('shared-payloads');
            store.clear();
            
            const payload = {
              title: title,
              text: text,
              url: url,
              mediaFiles: mediaFiles,
              debugInfo: debugInfo,
              timestamp: Date.now()
            };
            
            try {
              store.put(payload, sharedId);
            } catch (putErr) {
              console.warn('BitStream SW: store.put with raw handles failed, trying blob-only payload', putErr);
              const safeMediaFiles = mediaFiles.map(mf => ({
                blob: mf.blob,
                name: mf.name,
                type: mf.type,
                size: mf.size,
                lastModified: mf.lastModified
              }));
              payload.mediaFiles = safeMediaFiles;
              store.put(payload, sharedId);
            }

            transaction.oncomplete = () => {
              try { db.close(); } catch (_) {}
              resolve();
            };
            transaction.onerror = (e) => {
              try { db.close(); } catch (_) {}
              reject(e.target.error || transaction.error);
            };
            transaction.onabort = (e) => {
              try { db.close(); } catch (_) {}
              reject(e.target.error || transaction.error);
            };
          } catch (txErr) {
            try { db.close(); } catch (_) {}
            reject(txErr);
          }
        }
      } catch (openErr) {
        reject(openErr);
      }
    });
    
    // Redirect directly to the feed page with share parameters
    const targetPath = (typeof FEED_PATH !== 'undefined' && FEED_PATH) ? FEED_PATH : '/bitstream/';
    const redirectUrl = new URL(targetPath, self.location.origin);
    redirectUrl.search = `?composer_tab=bit&share_target=1&shared_id=${sharedId}`;
    
    console.log('BitStream SW: Stored share payload, redirecting to:', redirectUrl.toString());
    return Response.redirect(redirectUrl.toString(), 303);
  } catch (error) {
    console.error('BitStream SW: Share target handling error:', error);
    // Redirect to composer with error indicator rather than crashing
    const targetPath = (typeof FEED_PATH !== 'undefined' && FEED_PATH) ? FEED_PATH : '/bitstream/';
    const redirectUrl = new URL(targetPath, self.location.origin);
    redirectUrl.search = `?composer_tab=bit&share_error=${encodeURIComponent(error.message || 'storage_failed')}`;
    return Response.redirect(redirectUrl.toString(), 303);
  }
}

// Push notification listener (payload-free style)
self.addEventListener('push', event => {
  const ajaxUrl = typeof BITSTREAM_AJAX_URL !== 'undefined' ? BITSTREAM_AJAX_URL : '/wp-admin/admin-ajax.php';
  
  // Branding comes from BitStream_PWA_Manager::branding(), printed above this file.
  const fallbackLogo = PLUGIN_PATH + 'assets/images/' + (typeof BITSTREAM_BRAND_LOGO !== 'undefined' ? BITSTREAM_BRAND_LOGO : 'logo_192.png');
  const fallbackTitle = 'New ' + (typeof BITSTREAM_BRAND_NAME !== 'undefined' ? BITSTREAM_BRAND_NAME : 'BitStream') + ' Post';

  // Encrypted pushes carry the bit's ID; older payload-free pushes fall back to the latest bit.
  let postId = 0;
  try {
    const payload = event.data ? event.data.json() : null;
    postId = payload && payload.post_id ? parseInt(payload.post_id, 10) || 0 : 0;
  } catch (e) {
    postId = 0;
  }
  const notificationUrl = `${ajaxUrl}?action=bitstream_get_latest_notification` + (postId ? `&post_id=${postId}` : '');

  event.waitUntil(
    fetch(notificationUrl)
      .then(response => response.json())
      .then(data => {
        const title = data.title || fallbackTitle;
        const options = {
          body: data.body || 'A new bit has been posted!',
          icon: data.icon || fallbackLogo,
          badge: data.badge || fallbackLogo,
          image: data.image || undefined,
          tag: postId ? 'bitstream-bit-' + postId : undefined,
          data: {
            url: data.url || siteUrl
          }
        };
        return self.registration.showNotification(title, options);
      })
      .catch(err => {
        console.error('BitStream SW: Push fetch failed:', err);
        return self.registration.showNotification(fallbackTitle, {
          body: 'A new post is available on BitStream.',
          icon: fallbackLogo,
          badge: fallbackLogo,
          data: {
            url: siteUrl
          }
        });
      })
  );
});

// Handle notification click to navigate/focus
self.addEventListener('notificationclick', event => {
  event.notification.close();
  let targetUrl = event.notification.data && event.notification.data.url ? event.notification.data.url : siteUrl;
  
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true })
      .then(windowClients => {
        for (let i = 0; i < windowClients.length; i++) {
          const client = windowClients[i];
          if (client.url.includes(FEED_PATH) && 'focus' in client) {
            if ('navigate' in client) {
              client.navigate(targetUrl);
            }
            return client.focus();
          }
        }
        if (self.clients.openWindow) {
          return self.clients.openWindow(targetUrl);
        }
      })
  );
});
