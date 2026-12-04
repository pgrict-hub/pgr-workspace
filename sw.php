<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — service worker (makes the app installable, shows phone notifications).
 * Served by PHP from the OG folder, so it covers the whole OG app (scope = this folder).
 *
 * Caching rule: the phone keeps ONLY the static app frame listed by og_pwa_shell() (styles, scripts, icons, the offline
 * page). Pages, API answers, records, documents, prints and exports always come from the server and are never stored.
 */
require_once __DIR__.'/app/pwa.php';
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
$shell = og_pwa_shell();
$version = substr(md5(implode('|', $shell)), 0, 12);
?>
'use strict';
const VERSION = 'og-shell-<?= $version ?>';
const SHELL = <?= json_encode($shell, JSON_UNESCAPED_SLASHES) ?>;
const BASE = new URL('./', self.location).href;
const SHELL_URLS = new Set(SHELL.map(p => new URL(p, BASE).href));

self.addEventListener('install', event => {
  event.waitUntil(caches.open(VERSION).then(c => c.addAll(SHELL.map(p => new Request(p, {cache:'reload', credentials:'same-origin'})))).then(() => self.skipWaiting()));
});
self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k.startsWith('og-') && k !== VERSION).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});

self.addEventListener('fetch', event => {
  const req = event.request;
  if (req.method !== 'GET') return;                                   // actions always go straight to the server
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (SHELL_URLS.has(url.href)) {                                     // versioned static file: from the phone, else the server
    event.respondWith(caches.match(req).then(hit => hit || fetch(req)));
    return;
  }
  if (req.mode === 'navigate') {                                      // pages: always the server; offline page when there is no network
    event.respondWith(fetch(req).catch(() => caches.match(new URL('offline.html', BASE).href, {ignoreSearch:true})));
  }
  // everything else (APIs, files, prints, exports): not touched, never stored
});

/* ---------------------------------------------------------------- notifications */
self.addEventListener('push', event => {
  let d = {};
  try { d = event.data ? event.data.json() : {}; } catch (e) { d = {}; }
  const title = d.title || 'PGR-WORKSPACE';
  // Sound: the phone plays its normal notification sound when its settings allow (OG cannot pick or force a sound).
  // Android: Chrome's notification channel (sound/vibration on by default; silent mode and Do Not Disturb apply).
  // iPhone: Settings → Notifications → PGR-WORKSPACE → Sounds; silent switch and Focus apply. 'vibrate' is ignored there.
  const opts = {
    body: d.body || 'You have something new in PGR-WORKSPACE',            // generic words only (set by the server)
    tag: d.tag || 'og', renotify: !d.silent, silent: !!d.silent,          // same kind replaces the older one; quiet hours (v3.29): no sound, no vibration
    requireInteraction: !!d.stay, timestamp: Date.now(),                  // a buzz stays until tapped
    icon: 'assets/icons/icon-192.png', badge: 'assets/icons/badge-96.png',
    data: {url: d.url || 'mobile.php#alerts'},
  };
  if (!d.silent) opts.vibrate = Array.isArray(d.vibrate) ? d.vibrate : [180, 90, 180];   // a buzz vibrates longer
  const tellOpenApp = self.clients.matchAll({type:'window', includeUncontrolled:true})   // open app: refresh the Alerts count (and the optional in-app sound)
    .then(ws => ws.forEach(w => w.postMessage({type:'og-push', t:d.t || '', badge:typeof d.badge === 'number' ? d.badge : null})));
  event.waitUntil(Promise.all([
    tellOpenApp,
    self.registration.showNotification(title, opts),
    (self.navigator && 'setAppBadge' in self.navigator && typeof d.badge === 'number') ? (d.badge ? self.navigator.setAppBadge(d.badge) : self.navigator.clearAppBadge()).catch(() => {}) : null,
  ]));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  // v3.29: no OG notifications left in the tray → clear the app icon badge (the open app sets the exact count again)
  try { if (self.navigator && 'clearAppBadge' in self.navigator) self.registration.getNotifications().then(left => { if (!left.length) self.navigator.clearAppBadge().catch(() => {}); }).catch(() => {}); } catch (e) {}
  const target = new URL((event.notification.data && event.notification.data.url) || 'mobile.php#alerts', BASE).href;
  event.waitUntil((async () => {
    const wins = await self.clients.matchAll({type:'window', includeUncontrolled:true});
    for (const w of wins) {
      if (w.url.startsWith(BASE) && /mobile\.php/.test(w.url) && 'focus' in w) { await w.focus(); w.postMessage({type:'og-open', url:target}); return; }
    }
    if (self.clients.openWindow) await self.clients.openWindow(target);   // mobile.php asks for sign-in first if needed
  })());
});

/* The browser replaced the subscription: tell an open app to save the new one (it needs the signed-in session). */
self.addEventListener('pushsubscriptionchange', event => {
  event.waitUntil(self.clients.matchAll({type:'window'}).then(ws => ws.forEach(w => w.postMessage({type:'og-resubscribe'}))));
});
