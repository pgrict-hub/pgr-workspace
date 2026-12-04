/*
 * PGR-WORKSPACE — installable app + phone notifications, shared by the desktop workspace (og.js) and the phone app (mobile.js).
 * Nothing here stores records: it registers the service worker, turns this device's notifications on/off,
 * and asks the server to send waiting notifications right after a saved action.
 */
(function () {
  'use strict';
  const API = 'notify/api.php';
  const csrf = () => (document.querySelector('meta[name="og-csrf"]') || {}).content || '';
  const ub64 = s => { const p = '='.repeat((4 - s.length % 4) % 4), b = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(b, c => c.charCodeAt(0)); };
  let regPromise = null;

  /* Phone app lock: every OG request tells the server how long ago the person last touched the screen (X-OG-Idle),
     so background refreshes never keep a phone unlocked. A 423 answer means "locked": pages listen for 'og-locked'. */
  let lastUse = Date.now();
  ['pointerdown', 'keydown', 'touchstart', 'wheel', 'input'].forEach(ev => window.addEventListener(ev, () => { lastUse = Date.now(); }, {capture:true, passive:true}));
  const idleSeconds = () => Math.max(0, Math.round((Date.now() - lastUse) / 1000));
  const nativeFetch = window.fetch.bind(window);
  window.fetch = function (input, init) {
    try {
      if (typeof input === 'string' && !/^[a-z]+:\/\//i.test(input)) {
        init = Object.assign({}, init);
        const h = new Headers(init.headers || {}); h.set('X-OG-Idle', String(idleSeconds())); init.headers = h;
      }
    } catch (e) {}
    return nativeFetch(input, init).then(res => { if (res.status === 423) { try { window.dispatchEvent(new CustomEvent('og-locked')); } catch (e) {} } return res; });
  };

  async function post(body) {
    const res = await fetch(API, {method:'POST', credentials:'same-origin', cache:'no-store',
      headers:{'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-Token':csrf()},
      body:JSON.stringify({...body, csrf:csrf()})});
    let out = {}; try { out = await res.json(); } catch (e) { out = {}; }
    if (!res.ok || !out.success) { const e = Error(out.message || 'The server could not complete this.'); e.status = res.status; throw e; }
    return out;
  }
  async function get(params) {
    const res = await fetch(API + '?' + new URLSearchParams(params), {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}});
    let out = {}; try { out = await res.json(); } catch (e) { out = {}; }
    if (!res.ok || !out.success) { const e = Error(out.message || 'The server could not complete this.'); e.status = res.status; throw e; }
    return out.data;
  }

  const OGPush = {
    /** What this browser can do. iPhone: only inside the Home-Screen app (iOS 16.4+). */
    support() {
      const ios = /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
      const secure = window.isSecureContext;
      const sw = 'serviceWorker' in navigator, push = 'PushManager' in window && 'Notification' in window;
      return {ios, standalone, secure, sw, push, ok: secure && sw && push,
        reason: !secure ? 'Notifications need OG to be opened over HTTPS (https://…). Ask IT to add a certificate to the OG website.'
          : ios && !standalone ? 'On iPhone, add OG to your Home Screen first (Share → Add to Home Screen), open it from there, then turn notifications on.'
          : !sw || !push ? 'This browser cannot receive notifications. Use Chrome on Android, or Safari on iPhone (iOS 16.4 or later) from the Home Screen.' : ''};
    },
    register() {
      if (!('serviceWorker' in navigator) || !window.isSecureContext) return Promise.resolve(null);
      if (!regPromise) regPromise = navigator.serviceWorker.register('sw.php', {scope:'./'}).catch(() => null);
      return regPromise;
    },
    async subscription() {
      const reg = await this.register(); if (!reg || !reg.pushManager) return null;
      try { return await reg.pushManager.getSubscription(); } catch (e) { return null; }
    },
    status() { return get({action:'status'}); },
    /** sha-256 of this device's endpoint (the server keeps the same), so the device list can say "this device". */
    async thisDevice() {
      const sub = await this.subscription(); if (!sub || !window.crypto || !crypto.subtle) return '';
      const h = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(sub.endpoint));
      return Array.from(new Uint8Array(h), b => b.toString(16).padStart(2, '0')).join('');
    },
    /** Full state for a settings screen: server status + whether this device is on. */
    async state() {
      const [st, mine] = await Promise.all([this.status(), this.thisDevice()]);
      const granted = 'Notification' in window && Notification.permission === 'granted';
      return {...st, thisDevice:mine, on:!!(mine && granted && st.devices.some(d => d.EndpointHash === mine))};
    },
    /** Turn on for this device. Must be called from a tap (browsers ask permission only then). */
    async enable(vapidKey) {
      const s = this.support(); if (!s.ok) throw Error(s.reason);
      const perm = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
      if (perm !== 'granted') throw Error(perm === 'denied' ? 'Notifications are blocked for OG in this browser. Allow them in the browser or phone settings (Site settings → Notifications), then try again.' : 'Notifications were not allowed.');
      const reg = await this.register(); if (!reg) throw Error('The app could not be set up in this browser.');
      await navigator.serviceWorker.ready;
      let sub = await reg.pushManager.getSubscription();
      const key = ub64(vapidKey);
      if (sub && sub.options && sub.options.applicationServerKey) {                      // made with another server key → replace
        const old = new Uint8Array(sub.options.applicationServerKey);
        if (old.length !== key.length || old.some((b, i) => b !== key[i])) { try { await sub.unsubscribe(); } catch (e) {} sub = null; }
      }
      if (!sub) sub = await reg.pushManager.subscribe({userVisibleOnly:true, applicationServerKey:key});
      return post({action:'subscribe', subscription:sub.toJSON()});
    },
    /** Turn off for this device (the server first, then the browser). */
    async disable() {
      const sub = await this.subscription();
      const out = await post({action:'unsubscribe', endpoint:sub ? sub.endpoint : ''});
      if (sub) { try { await sub.unsubscribe(); } catch (e) {} }
      return out;
    },
    /** Before signing out: this device stops getting the person's notifications. Never blocks sign-out. */
    async beforeLogout() {
      try { const sub = await this.subscription(); if (sub) await post({action:'unsubscribe', endpoint:sub.endpoint}); } catch (e) {}
      try { if ('clearAppBadge' in navigator) await navigator.clearAppBadge(); } catch (e) {}
    },
    /** After the server confirmed a saved action: send what is waiting. Fire-and-forget; failures are silent. */
    flush() {
      clearTimeout(this._t);
      this._t = setTimeout(() => { post({action:'flush'}).catch(() => {}); }, 300);
    },
    /** Browser replaced the subscription (sw.php tells us): save the new one if notifications were on. */
    async resubscribe() {
      try { if (Notification.permission !== 'granted') return; const st = await this.status(); await this.enable(st.vapidKey); } catch (e) {}
    },
    post, get, idleSeconds, markUse() { lastUse = Date.now(); },
  };
  window.OGPush = OGPush;

  /* ------------------------------------------------------------------------------------------------------------------
   * Install PGR-WORKSPACE. Browsers decide whether an install prompt exists: Chrome/Edge/Samsung on Android hand the page
   * a 'beforeinstallprompt' event (used once per event); iPhone/iPad never do — there the person uses Share → Add to
   * Home Screen. So: prompt when the browser offers one, otherwise show the right steps for that browser.
   * ------------------------------------------------------------------------------------------------------------------ */
  let deferred = null, installedHere = false;
  const ua = navigator.userAgent || '';
  const listeners = new Set();
  const changed = () => listeners.forEach(fn => { try { fn(OGInstall.state()); } catch (e) {} });
  window.addEventListener('beforeinstallprompt', e => { e.preventDefault(); deferred = e; changed(); });
  window.addEventListener('appinstalled', () => { deferred = null; installedHere = true; try { localStorage.setItem('og.installed', String(Date.now())); } catch (e) {} changed(); });
  const standaloneMq = window.matchMedia ? window.matchMedia('(display-mode: standalone)') : null;
  if (standaloneMq && standaloneMq.addEventListener) standaloneMq.addEventListener('change', changed);
  const OGInstall = {
    standalone() { return !!((standaloneMq && standaloneMq.matches) || navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: fullscreen)').matches)); },
    platform() {
      const ios = /iP(hone|ad|od)/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      if (/FBAN|FBAV|FB_IAB|Instagram|Line\/|MicroMessenger|; wv\)/.test(ua)) return ios ? 'ios-inapp' : 'android-inapp';
      if (ios) return /CriOS/.test(ua) ? 'ios-chrome' : /EdgiOS/.test(ua) ? 'ios-edge' : /FxiOS/.test(ua) ? 'ios-firefox' : 'ios-safari';
      if (/Android/.test(ua)) return /SamsungBrowser/.test(ua) ? 'samsung' : /Firefox/.test(ua) ? 'android-firefox' : /EdgA/.test(ua) ? 'android-edge' : /OPR\/|Opera/.test(ua) ? 'android-opera' : 'android-chrome';
      return /Edg\//.test(ua) ? 'desktop-edge' : /Chrome\//.test(ua) ? 'desktop-chrome' : 'desktop-other';
    },
    /** Show the menu item: a phone or tablet browser, not already running as the installed app. */
    visible() { return !this.standalone() && (/Android|iP(hone|ad|od)/.test(ua) || (navigator.maxTouchPoints > 1 && /Macintosh/.test(ua)) || (window.matchMedia && window.matchMedia('(pointer: coarse)').matches)); },
    state() {
      let hint = installedHere; try { hint = hint || !!localStorage.getItem('og.installed'); } catch (e) {}
      return {standalone:this.standalone(), visible:this.visible(), canPrompt:!!deferred, platform:this.platform(), installedHint:hint, https:window.isSecureContext};
    },
    onChange(fn) { listeners.add(fn); return () => listeners.delete(fn); },
    /** 'accepted' | 'dismissed' | 'unavailable' (then show steps). Must be called from a tap. */
    async prompt() {
      if (!deferred) return 'unavailable';
      const ev = deferred; deferred = null;            // a prompt can be shown only once
      try { await ev.prompt(); const c = await ev.userChoice; changed(); return c && c.outcome === 'accepted' ? 'accepted' : 'dismissed'; }
      catch (e) { changed(); return 'unavailable'; }
    },
    /** Steps for browsers without a prompt (and for iPhone, where only the Share menu can add apps). */
    steps(platform) {
      const S = {
        'ios-safari': {title:'Add PGR-WORKSPACE to your Home Screen', steps:['Tap the Share button (square with an arrow) in the Safari toolbar.', 'Scroll down and tap “Add to Home Screen”.', 'Keep the name “PGR-WORKSPACE” and tap “Add”.', 'Open PGR-WORKSPACE from the new Home Screen icon.'], note:'iPhone and iPad do not let a website show an install pop-up; adding it from the Share menu is the only way. Phone notifications work only in the Home Screen app (iOS 16.4 or later).'},
        'ios-chrome': {title:'Add PGR-WORKSPACE to your Home Screen', steps:['Tap the Share button in Chrome’s address bar (or ⋯ → Share).', 'Tap “Add to Home Screen”.', 'Keep the name “PGR-WORKSPACE” and tap “Add”.'], note:'Needs iOS 16.4 or later. If “Add to Home Screen” is missing, open this page in Safari and use Share → Add to Home Screen.'},
        'ios-edge': {title:'Add PGR-WORKSPACE to your Home Screen', steps:['Tap ⋯ at the bottom, then Share.', 'Tap “Add to Home Screen”, then “Add”.'], note:'Needs iOS 16.4 or later. If the option is missing, use Safari.'},
        'ios-firefox': {title:'Add PGR-WORKSPACE to your Home Screen', steps:['Tap the menu ☰, then Share.', 'Tap “Add to Home Screen”, then “Add”.'], note:'If the option is missing, open this page in Safari and use Share → Add to Home Screen.'},
        'ios-inapp': {title:'Open in Safari first', steps:['This page is open inside another app (Messenger, Facebook…), which cannot add apps.', 'Tap ⋯ or the compass icon and choose “Open in Safari” (or copy the link into Safari).', 'In Safari: Share → Add to Home Screen → Add.'], note:''},
        'android-inapp': {title:'Open in Chrome first', steps:['This page is open inside another app (Messenger, Facebook…), which cannot install apps.', 'Tap ⋮ and choose “Open in Chrome” (or open the link in Chrome).', 'In Chrome: ⋮ → Install app (or Add to Home screen).'], note:''},
        'android-chrome': {title:'Install PGR-WORKSPACE', steps:['Tap the ⋮ menu at the top right of Chrome.', 'Tap “Install app” (or “Add to Home screen”, then “Install”).', 'Open PGR-WORKSPACE from your Home Screen or app drawer.'], note:'If the install pop-up was closed earlier, Chrome may wait before offering it again — the ⋮ menu always works.'},
        'android-edge': {title:'Install PGR-WORKSPACE', steps:['Tap ⋯ at the bottom of Edge.', 'Tap “Add to phone” (or “Install app”).'], note:''},
        'samsung': {title:'Install PGR-WORKSPACE', steps:['Tap the menu ☰ at the bottom right of Samsung Internet.', 'Tap “Add page to”, then “Home screen” (or the install icon in the address bar, if shown).'], note:''},
        'android-firefox': {title:'Install PGR-WORKSPACE', steps:['Tap the ⋮ menu.', 'Tap “Install” (or “Add to Home screen”).'], note:''},
        'android-opera': {title:'Install PGR-WORKSPACE', steps:['Tap the ⋮ menu.', 'Tap “Add to…”, then “Home screen”.'], note:''},
        'desktop-chrome': {title:'Install PGR-WORKSPACE', steps:['Click the install icon at the right end of the address bar, or ⋮ → Cast, save and share → Install page as app.'], note:''},
        'desktop-edge': {title:'Install PGR-WORKSPACE', steps:['Click ⋯ → Apps → Install this site as an app.'], note:''},
        'desktop-other': {title:'Install PGR-WORKSPACE', steps:['Use your browser’s menu to add this site to the Home Screen or install it as an app.'], note:''},
      };
      const out = S[platform || this.platform()] || S['desktop-other'];
      if (!window.isSecureContext) out.note = (out.note ? out.note + ' ' : '') + 'This address is not HTTPS, so the browser will add only a shortcut (no app window, no notifications) until IT adds HTTPS to the OG site.';
      return out;
    },
  };
  window.OGInstall = OGInstall;
  if ('serviceWorker' in navigator) navigator.serviceWorker.addEventListener('message', e => { if (e.data && e.data.type === 'og-resubscribe') OGPush.resubscribe(); });
})();
