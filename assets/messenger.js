'use strict';
/*
 * PGR-WORKSPACE v4.0 · Chats (phase 3) — the Chats page (component <og-messenger>, view "chat") and the ONE chat poller
 * of the page (window.wsChatPoll). Brought back from the DMTS Workspace (assets/ws/js/messenger.js), which was itself a
 * port of this file (v3.62), with the PGR-WORKSPACE specifics kept: delivered receipts, phone vibration, photos
 * (photo.php), the Office's wording. Server: messenger/api.php. Times are stored in UTC and shown in Manila time
 * whatever the browser's time zone. A list or search that could not be loaded shows the error and Retry — never an
 * empty list.
 *
 * window.wsChatPoll — one poller for the whole page (badge + Chats page + chat boxes + typing + calls + online people),
 * instead of the separate timers of v3.x:
 *   - one request at a time (a tick that comes while one is in flight is skipped and runs right after it);
 *   - polling budget (visible page): 3 s while a chat is in use on screen (open conversation, focused chat box, typing —
 *     20 s after the last action); 5 s otherwise when calls are on (incoming calls are found within 5 s), 10 s without
 *     calls; ~1 s while a call rings or is being connected (also while an incoming call rings on this page); 4 s during
 *     a connected call (heartbeat + signals). Hidden tab: the leader keeps a slow 15 s check for incoming calls while
 *     signed in (60 s for desktop chat notifications, else paused); a call in progress keeps its 1 s / 4 s budget.
 *     Incoming calls in a hidden or suspended tab are best effort (browsers slow or freeze background timers).
 *     One request at once when the tab is shown again;
 *   - errors back off exponentially (10 s, 20 s, 40 s … up to 5 minutes; at most 4 s during a call) and recover on the
 *     first success; the error is reported to subscribers (the badge keeps the last known number, never 0);
 *     401/419 stop polling (session ended); an answer for another account (signed in again as someone else in
 *     another tab) stops it too (status 401, stopped 'account');
 *   - browser tabs agree on one leader (localStorage lease + BroadcastChannel, storage events as fallback): only the
 *     leader polls the badge and incoming calls; it broadcasts {unread, buzz, calls}. Other tabs poll only their own
 *     open chats (10 s, visible) and their own call (the tab that owns a call keeps its call budget).
 *   - storage and channel names are namespaced by application folder (e.g. "/OG/") AND the signed-in user id:
 *     "pgr-chat:/OG/:7:…". Two copies on one site or two accounts in one browser never share state; when another
 *     account signs in, the previous account's chat state is cleared; stop({forget:true}) (sign-out) clears this one's.
 *   API: wsChatPoll() → Promise of the latest state, no request (for a badge timer) · 'ws-chat-unread' window event
 *        {unread, buzz} after every successful poll · identify(userId) · subscribe(fn) → unsubscribe ·
 *        register(key, consumer) → unregister · refresh() → Promise (poll now) · fast([ms]) · notify() (after a write in
 *        this tab) · setUnread(n) · state() · stats() · start() · stop({forget}) · store(name, session) → {get(), set(v), del()}
 *   consumer = {convs():[{id,after,since}], active():bool, visible():bool, hiddenOk():bool, watch():int,
 *               lsig():string|undefined, online():bool (wants the ids of the people online), calls():{id, after, tab}|null,
 *               callPhase():{phase:'ring'|'setup'|'live'|'', owned:bool}, onData(d), onError(e)}
 */
(() => {
if (window.wsChatPoll) return;
const API = 'messenger/api.php';
const FAST = 3000, SLOW = 10000, HIDDEN = 60000, MAX_BACKOFF = 300000, LEASE = 12000, BEAT = 4000, TIMEOUT = 25000, FAST_FOR = 20000;
const CALL_IDLE = 5000, CALL_HIDDEN = 15000, CALL_RING = 1000, CALL_LIVE = 4000, CALL_BACKOFF = 4000, CALL_TIMEOUT = 8000;
/* the application instance: this page's folder ("/OG/"), so two copies on one site never share chat state */
const APP = (location.pathname || '/').replace(/[^/]*$/, '') || '/';
const ROOT = 'pgr-chat:' + APP + ':';
const WHO = ROOT + 'who';
/* names used by v3.x (not namespaced): removed once, they may hold another account's drafts */
const LEGACY_LOCAL = ['ws-chat-poll-leader', 'ws-chat-poll-msg', 'og-mx-drafts-v1', 'og-mx-info', 'og-mx-desk'], LEGACY_SESSION = ['og-chatdock-v1'];
const tabId = Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
const box = s => { try { return s === 'session' ? window.sessionStorage : window.localStorage; } catch (e) { return null; } };
const raw = {
  get(k, s){ try { const b = box(s); return b ? b.getItem(k) : null; } catch (e) { return null; } },
  set(k, v, s){ try { const b = box(s); if (b) b.setItem(k, v); return !!b; } catch (e) { return false; } },
  del(k, s){ try { const b = box(s); if (b) b.removeItem(k); } catch (e) {} },
  purge(prefix){ ['local', 'session'].forEach(s => { try { const b = box(s); if (!b) return; const ks = []; for (let i = 0; i < b.length; i++) { const k = b.key(i); if (k && k.startsWith(prefix)) ks.push(k); } ks.forEach(k => b.removeItem(k)); } catch (e) {} }); },
};
const consumers = new Map(), subs = new Set();
const st = {uid:0, unread:null, buzz:null, calls:null, top:0, error:'', status:0, at:0, leader:false, running:false, stopped:'', inFlight:false, requests:0, errors:0, interval:0};
let timer = null, dueAt = 0, beat = null, again = false, waiters = [], ctl = null, fastUntil = 0, chan = null, wired = false;

const ns = () => st.uid ? ROOT + st.uid + ':' : '';
const LEAD = () => ns() + 'poll-leader', MSGKEY = () => ns() + 'poll-msg';
const hidden = () => !!document.hidden;
function readLease(){ if (!st.uid) return null; try { return JSON.parse(raw.get(LEAD()) || 'null'); } catch (e) { return null; } }
function claim(){ st.leader = true; if (st.uid) raw.set(LEAD(), JSON.stringify({id:tabId, ts:Date.now(), vis:!hidden()})); }
/* leader = the lease is mine, free, stale, or held by a hidden tab while this one is shown (no storage or user not
   known yet: this tab leads for itself) */
function checkLeader(){
  if (!st.uid) { st.leader = true; return true; }
  const r = readLease();
  if (!r || !r.id || r.id === tabId || Date.now() - (+r.ts || 0) > LEASE || (r.vis === false && !hidden())) claim();
  else st.leader = false;
  return st.leader;
}
function post(m){ if (!st.uid) return; m.from = tabId; m.t = Date.now(); m.uid = st.uid; if (chan) { try { chan.postMessage(m); return; } catch (e) {} } raw.set(MSGKEY(), JSON.stringify(m)); }
function onMsg(m){
  if (!m || m.from === tabId || m.uid !== st.uid) return;
  if (m.type === 'state' && !st.leader) { st.unread = m.unread; st.buzz = m.buzz || null; st.top = Math.max(st.top, +m.top || 0); st.error = m.error || ''; st.status = m.status || 0; st.at = m.at || Date.now(); if (m.calls !== undefined) st.calls = m.calls; emit(); }
  else if (m.type === 'poke' && st.leader) schedule(0);
}
function snapshot(){ return {unread:st.unread, buzz:st.buzz, calls:st.calls, top:st.top, error:st.error, status:st.status, at:st.at, leader:st.leader, stopped:st.stopped, uid:st.uid}; }
function emit(){ const s = snapshot(); subs.forEach(fn => { try { fn(s); } catch (e) { console.error(e); } });
  /* the workspace page also listens for this event (badge + buzz banner); never sent with an error, so the badge is never zeroed by one */
  if (typeof s.unread === 'number' && !s.error) { try { window.dispatchEvent(new CustomEvent('ws-chat-unread', {detail:{unread:s.unread, buzz:s.buzz}})); } catch (e) {} } }
function list(){ return [...consumers.values()]; }
function some(name){ return list().some(c => { try { return !!(c[name] && c[name]()); } catch (e) { return false; } }); }
/* calls: what the consumers want ({id, after, tab} of the call this tab owns, or discovery only), and the call phase */
function callWant(){ for (const c of list()) { let v = null; try { v = c.calls && c.calls(); } catch (e) {} if (v && typeof v === 'object') return v; } return null; }
function callPhase(){
  let best = '', rank = {'':0, live:1, setup:2, ring:2};
  for (const c of list()) { let v = null; try { v = c.callPhase && c.callPhase(); } catch (e) {}
    if (!v || !v.phase || (!v.owned && !st.leader)) continue;                       // another tab's call: the leader follows it
    if ((rank[v.phase] || 0) > (rank[best] || 0)) best = v.phase; }
  return best;
}
function interval(){
  const phase = callPhase(), w = callWant();
  let base;
  if (phase === 'ring' || phase === 'setup') base = CALL_RING;
  else {
    const chat = (!hidden() && (Date.now() < fastUntil || some('active'))) ? FAST : 0;
    if (phase === 'live') base = chat ? Math.min(chat, CALL_LIVE) : CALL_LIVE;
    else if (hidden()) base = !st.leader ? 0 : (w ? CALL_HIDDEN : (some('hiddenOk') ? HIDDEN : 0));   // 0 = paused until shown again
    else if (!st.leader) base = (convsNow().length || some('online')) ? SLOW : 0;             // the badge and incoming calls come from the leader
    else base = chat || (w ? CALL_IDLE : SLOW);
  }
  if (!base) return 0;
  if (st.errors) { const b = Math.min(MAX_BACKOFF, 5000 * Math.pow(2, st.errors)); return phase ? Math.min(b, CALL_BACKOFF) : Math.max(base, b); }
  return base;
}
function convsNow(){
  const out = [], seen = new Map();
  for (const c of list()) { let v = []; try { v = (c.convs && c.convs()) || []; } catch (e) {}
    for (const x of v) { if (!x || !(+x.id > 0)) continue; const k = +x.id;
      if (!seen.has(k)) { seen.set(k, out.length); out.push({id:k, after:+x.after || 0, since:String(x.since || '')}); }
      else { const o = out[seen.get(k)]; if ((+x.after || 0) < o.after) { o.after = +x.after || 0; o.since = String(x.since || ''); } } } }
  return out.slice(0, 8);
}
function schedule(ms){ clearTimeout(timer); timer = null; if (!st.running || st.stopped) return; dueAt = Date.now() + ms; timer = setTimeout(tick, ms); }
function plan(){ const ms = interval(); st.interval = ms; if (ms > 0) schedule(ms); else { clearTimeout(timer); timer = null; dueAt = 0; } }
async function parse(res){
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE.'); e.status = res.status; throw e; }
  const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.message || 'Request failed.'); e.status = res.status; throw e; }
  return j.data;
}
async function tick(){
  timer = null; dueAt = 0;
  if (!st.running || st.stopped) return;
  if (st.inFlight) { again = true; return; }                                           // never two requests at once
  checkLeader();
  const convs = convsNow(), cs = list(), w = waiters, cw = callWant(), phase = callPhase();
  const ownCall = !!(cw && +cw.id > 0);
  const calls = cw && (st.leader || ownCall);
  if (!w.length && interval() === 0) { plan(); return; }
  waiters = [];
  const p = {action:'poll', c:JSON.stringify(convs), watch:String(Math.max(0, ...cs.map(c => { try { return +(c.watch && c.watch()) || 0; } catch (e) { return 0; } }))), vis:!hidden() && some('visible') ? '1' : '0'};
  for (const c of cs) { let s; try { s = c.lsig && c.lsig(); } catch (e) {} if (typeof s === 'string') { p.lsig = s; break; } }
  if (!hidden() && some('online')) p.po = '1';   // the people panel / the Directory is open: who is online now
  if (calls) { p.cw = '1'; if (ownCall) { p.cc = String(+cw.id); p.cs = String(+cw.after || 0); } if (cw.tab) p.ct = String(cw.tab); }
  st.inFlight = true; st.requests++;
  ctl = new AbortController(); const to = setTimeout(() => ctl && ctl.abort(), phase ? CALL_TIMEOUT : TIMEOUT);
  try {
    const res = await fetch(API + '?' + new URLSearchParams(p), {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}, signal:ctl.signal});
    const d = await parse(res);
    if (d.uid && st.uid && +d.uid !== st.uid) {                                        // another account signed in in this browser
      const e = Error('You signed in to PGR-WORKSPACE as someone else in another tab. Reload this page.'); e.status = 401; e.account = true; throw e; }
    if (d.uid && !st.uid) api.identify(+d.uid);
    st.errors = 0; st.error = ''; st.status = 0; st.unread = d.unread; st.buzz = d.buzz || null; st.top = Math.max(st.top, +d.top || 0); st.at = Date.now();
    if (d.calls && st.leader) st.calls = {available:!!d.calls.available, message:d.calls.message || '', active:d.calls.active || null};
    for (const c of cs) { try { c.onData && c.onData(d); } catch (e) { console.error(e); } }
    if (st.leader) post({type:'state', unread:d.unread, buzz:d.buzz || null, top:d.top, at:st.at, calls:d.calls ? st.calls : undefined});
    emit();
  } catch (e) {
    if (!st.running) return;
    st.errors++; st.status = e.status || 0;
    st.error = e.name === 'AbortError' ? 'Chats did not answer in time.' : (e.message || 'Chats could not be reached.');
    if (e.name === 'TypeError') st.error = 'Chats could not be reached. Check your connection.';
    if (st.status === 401 || st.status === 419) st.stopped = e.account ? 'account' : 'session';   // signed out: stop; the page asks to sign in
    for (const c of cs) { try { c.onError && c.onError(e); } catch (x) {} }
    if (st.leader && !e.account) post({type:'state', unread:st.unread, buzz:null, top:st.top, error:st.error, status:st.status, at:Date.now()});
    emit();
  } finally {
    clearTimeout(to); ctl = null; st.inFlight = false;
    w.forEach(f => { try { f(); } catch (e) {} });
    if (st.running && !st.stopped) { if (st.leader) claim(); if (again) { again = false; schedule(0); } else plan(); }
  }
}
function openChannel(){
  if (chan) { try { chan.close(); } catch (e) {} chan = null; }
  if (!st.uid) return;
  try { chan = new BroadcastChannel('pgr-chat-poll:' + APP + ':' + st.uid); chan.onmessage = e => onMsg(e.data); } catch (e) { chan = null; }
}
function wire(){
  if (wired) return; wired = true;
  openChannel();
  window.addEventListener('storage', e => {
    if (!st.uid || !e.key) return;
    if (e.key === MSGKEY() && e.newValue) { try { onMsg(JSON.parse(e.newValue)); } catch (x) {} }
    else if (e.key === LEAD() && st.running) { const was = st.leader; checkLeader(); if (!was && st.leader) schedule(0); }
  });
  document.addEventListener('visibilitychange', () => { if (!st.running) return; if (!hidden()) { claim(); schedule(0); } else { if (st.leader) claim(); plan(); } });
  window.addEventListener('focus', () => { if (st.running && !hidden() && !st.leader) { claim(); schedule(0); } });
  window.addEventListener('pagehide', () => { const r = readLease(); if (r && r.id === tabId) raw.del(LEAD()); });
}
/* window.wsChatPoll() — for the workspace page's badge timer: the latest state WITHOUT a request of its own
   ({unread, buzz, error…}; unread is null while unknown or after an error, never a made-up 0). */
const api = function wsChatPoll(){ if (!st.running) api.start(); return st.at || st.error ? Promise.resolve(snapshot()) : api.refresh().then(snapshot); };
Object.assign(api, {
  /** The user this page belongs to. Another account's chat state in this browser (same application) is cleared. */
  identify(uid){
    uid = +uid || 0; if (uid <= 0 || uid === st.uid) return st.uid;
    if (st.uid) { const r = readLease(); if (r && r.id === tabId) raw.del(LEAD()); }
    const prev = +(raw.get(WHO) || 0);
    if (prev !== uid) {
      if (prev > 0) raw.purge(ROOT + prev + ':');
      LEGACY_LOCAL.forEach(k => raw.del(k)); LEGACY_SESSION.forEach(k => raw.del(k, 'session'));
      raw.set(WHO, String(uid));
    }
    st.uid = uid; st.leader = false;
    if (wired) openChannel();
    if (st.running) { checkLeader(); if (!st.inFlight) schedule(0); }
    return uid;
  },
  /** Namespaced storage for chat state of this user (null-safe: does nothing until the user is known). */
  store(name, session){ const where = session ? 'session' : 'local';
    return { get(){ return st.uid ? raw.get(ns() + name, where) : null; }, set(v){ if (st.uid) raw.set(ns() + name, String(v), where); }, del(){ if (st.uid) raw.del(ns() + name, where); } }; },
  start(){ if (st.running) return; st.running = true; st.stopped = ''; wire(); checkLeader();
    clearInterval(beat); beat = setInterval(() => { if (!st.running) return; const was = st.leader; if (was && st.uid) { const r = readLease(); if (r && r.id !== tabId && !(r.vis === false && !hidden())) st.leader = false; else claim(); } else checkLeader();
      if (!was && st.leader && !st.inFlight) schedule(0); }, BEAT);
    schedule(0); },
  /** Stops polling. {forget:true} (sign-out): also clears this account's chat state in this browser (drafts, boxes, lease). */
  stop(o){ st.running = false; clearTimeout(timer); timer = null; clearInterval(beat); beat = null; if (ctl) ctl.abort(); const r = readLease(); if (r && r.id === tabId) raw.del(LEAD()); st.leader = false;
    if (o && o.forget) { if (st.uid) { raw.purge(ns()); raw.del(WHO); } st.unread = null; st.buzz = null; st.calls = null; st.stopped = 'signed-out'; if (chan) { try { chan.close(); } catch (e) {} chan = null; } } },
  /** fn(state) now and after every poll (or leader broadcast): {unread, buzz, calls, top, error, status, at, leader, stopped, uid} */
  subscribe(fn){ subs.add(fn); try { fn(snapshot()); } catch (e) {} api.start(); return () => subs.delete(fn); },
  register(key, consumer){ consumers.set(key, consumer); if (!st.running) api.start(); else if (!timer && !st.inFlight && !st.stopped) schedule(0); return () => { if (consumers.get(key) === consumer) consumers.delete(key); }; },
  /** poll now (or right after the request in flight); resolves when that poll has finished (successfully or not) */
  refresh(){ return new Promise(resolve => { waiters.push(resolve); if (!st.running) api.start(); if (hidden() === false && !st.leader) claim(); if (st.stopped && st.stopped !== 'account' && st.stopped !== 'signed-out') { st.stopped = ''; st.errors = 0; } if (st.stopped) { waiters = waiters.filter(f => f !== resolve); resolve(); return; } if (st.inFlight) again = true; else schedule(0); }); },
  /** the person is using a chat: 3 s polling for the next 20 s, and this tab takes the lead */
  fast(ms){ fastUntil = Math.max(fastUntil, Date.now() + (ms || FAST_FOR)); if (!st.running) return; if (!st.leader && !hidden()) claim(); if (!st.inFlight && !st.errors && (!timer || dueAt - Date.now() > FAST)) schedule(FAST); },
  /** a call changed phase (rings, answered, connected …): re-plan now so the call budget applies at once */
  replan(){ if (!st.running || st.stopped || st.inFlight) return; const ms = interval(); if (ms > 0 && (!timer || dueAt - Date.now() > ms)) schedule(Math.min(ms, 250)); },
  /** after a write in this tab (sent, read …): the leader refreshes the badge for every tab */
  notify(){ if (st.leader) { if (st.inFlight) again = true; else schedule(0); } else post({type:'poke'}); },
  setUnread(n){ if (typeof n === 'number') { st.unread = n; emit(); } },
  state: snapshot,
  stats(){ return {requests:st.requests, leader:st.leader, inFlight:st.inFlight, errors:st.errors, interval:st.interval, running:st.running, stopped:st.stopped, uid:st.uid, app:APP, consumers:[...consumers.keys()]}; },
});
window.wsChatPoll = api;
})();

(() => {
const API = 'messenger/api.php';
const FILE_URL = 'messenger/file.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'], WD = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
const pad = n => String(n).padStart(2, '0');
const utc = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):?(\d{2})?/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0))) : null; };
/* Manila time (UTC+8, no daylight saving) whatever the browser's time zone: read the shifted date with getUTC*(). */
const MNL = d => new Date(d.getTime() + 8 * 36e5);
const time = d => { const m = MNL(d), h = m.getUTCHours(); return (h % 12 || 12) + ':' + pad(m.getUTCMinutes()) + (h < 12 ? ' AM' : ' PM'); };
const dkey = d => { const m = MNL(d); return m.getUTCFullYear() + '-' + m.getUTCMonth() + '-' + m.getUTCDate(); };
const LINK = /\bhttps?:\/\/[^\s<>"']+[^\s<>"'.,;:!?)\]]/gi;
/* chat state kept in the browser is namespaced per copy of the app and per signed-in user (window.wsChatPoll.store):
   drafts (text only), the Details panel, the desktop-notification and vibration switches, the upload part size */
const S = name => window.wsChatPoll.store(name);
function loadDrafts(){ try { const v = JSON.parse(S('drafts').get() || '{}'); return v && typeof v === 'object' && !Array.isArray(v) ? v : {}; } catch (e) { return {}; } }
/* what the Chats page shows, kept in memory while the page stays open: the shell mounts and unmounts the Chats view
   often; coming back shows the same list and conversation at once (no flicker), and the shared poll brings changes */
const memo = {uid:0, rows:null, sig:'', at:0, photos:null, cur:null, curAt:0, files:null, people:null, peopleAt:0, side:'chats'};
/* messages being sent, or that failed: they outlive the Chats view (a send that fails after the person moved to another
   page is shown with Retry when Chats opens again, and the page says so at once) — one list per user */
const outboxStore = Vue.reactive({uid:0, items:[]});
function outboxFor(uid){ if (outboxStore.uid !== uid) { outboxStore.uid = uid; outboxStore.items = []; } return outboxStore.items; }
/* calls (assets/calls.js): the shared state of the call manager, and why a call button is not available */
const callUi = () => window.wsCallUi || (window.wsCallUi = Vue.reactive({ready:false, available:false, reason:'', hasMic:true, hasCam:true, phase:'idle', conversationId:0, elsewhere:false}));
window.wsCallWhy = window.wsCallWhy || function (info, kind) {
  const ui = callUi();
  if (!ui.ready) return 'Calls are not available on this page.';
  if (!ui.available) return ui.reason || 'Calls are not available right now.';
  if (info && info.blocked) return 'This person cannot use Chats right now, so they cannot be called.';
  if (ui.elsewhere) return 'You are in a call in another tab or on another device.';
  if (ui.phase !== 'idle' && ui.phase !== 'ended') return info && ui.conversationId === info.id ? 'You are already in this call.' : 'You are already in a call. End it first.';
  // v4.0.4: no guess about the microphone / camera here — browsers may list no device before a permission. The click
  // asks the browser; a missing microphone is reported then, and a video call without a camera starts as a voice call.
  return '';
};
/* a call-history entry as this person reads it: initiator, voice / video, outcome, duration when it connected */
window.wsCallWords = window.wsCallWords || function (call, callerName) {
  const dur = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'), first = String(callerName || '').trim().split(/\s+/)[0] || 'They';
  const who = call.mine ? 'You called' : first + ' called', mine = call.mine;
  const outcome = {completed:dur(call.seconds || 0), lost:dur(call.seconds || 0) + ', connection lost', missed:mine ? 'No answer' : 'Missed call', cancelled:mine ? 'Cancelled' : 'Missed call',
    busy:mine ? 'Busy (in another call)' : 'Missed call (you were in another call)', declined:mine ? 'Declined' : 'You declined', failed:'Could not connect',
    nomedia:mine ? 'Could not connect (their microphone was not available)' : 'Could not connect (your microphone was not available)', removed:'Ended'}[call.reason] || 'Ended';
  return {title:call.video ? 'Video call' : 'Voice call', line:who + ' · ' + outcome, missed:!mine && ['missed', 'cancelled', 'busy'].includes(call.reason)};
};
const JUMBO = t => { t = String(t || '').trim(); if (!t || t.length > 24 || !/^(?:\p{Extended_Pictographic}|\p{Emoji_Modifier}|‍|️|\s)+$/u.test(t)) return false; const n = (t.match(/\p{Extended_Pictographic}/gu) || []).length; return n > 0 && n <= 3; };
const EMOJI = ['😀','😂','😊','🙂','😉','😍','🥰','😎','🤔','😅','😮','😢','😭','😡','😴','🤗','👍','👎','👏','🙏','💪','🙌','👌','✌️','🤝','👋','✅','❌','⚠️','❤️','🔥','🎉','💯','⭐','📌','📎','📄','📅','⏰','☕'];
const newId = () => Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
const uuid = () => { if (crypto.randomUUID) return crypto.randomUUID(); const h = [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join(''); return `${h.slice(0,8)}-${h.slice(8,12)}-4${h.slice(13,16)}-${h.slice(16,20)}-${h.slice(20)}`; };
const QUIET = ['typing', 'prefs', 'presence', 'file_part', 'file_thumb', 'file_discard'];
const EMPTY = () => ({id:0, info:{members:[]}, msgs:[], more:false, typing:[], since:'', loadingOlder:false, pins:[]});
const EXT_OK = /\.(jpe?g|png|gif|webp|pdf|docx|xlsx|pptx|txt|csv)$/i;
const fmtSize = n => n < 1024 ? n + ' B' : n < 1048576 ? (n / 1024).toFixed(n < 10240 ? 1 : 0) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
const FILE_ICON = {pdf:'📄', docx:'📝', xlsx:'📊', pptx:'📽️', txt:'📃', csv:'📃'};
/* Buzz: three short tones and a short screen shake (once per 2.5 s across calls, so a buzz seen twice rings once). */
window.ogBuzz = window.ogBuzz || function () {
  const now = Date.now(); if (now - (window.__ogBuzzAt || 0) < 2500) return; window.__ogBuzzAt = now;
  try {
    const AC = window.AudioContext || window.webkitAudioContext; const ctx = window.__ogAudio || (window.__ogAudio = AC ? new AC() : null);
    if (ctx) { if (ctx.state === 'suspended') ctx.resume(); [0, .22, .44].forEach((t, i) => { const o = ctx.createOscillator(), g = ctx.createGain(); o.type = 'square'; o.frequency.value = i % 2 ? 660 : 880;
      g.gain.setValueAtTime(.0001, ctx.currentTime + t); g.gain.exponentialRampToValueAtTime(.18, ctx.currentTime + t + .02); g.gain.exponentialRampToValueAtTime(.0001, ctx.currentTime + t + .18);
      o.connect(g).connect(ctx.destination); o.start(ctx.currentTime + t); o.stop(ctx.currentTime + t + .2); }); }
  } catch (e) {}
  try { navigator.vibrate && navigator.vibrate([400, 120, 400, 120, 600]); } catch (e) {}
  try { if (!matchMedia('(prefers-reduced-motion: reduce)').matches) { document.body.classList.add('og-buzzing'); setTimeout(() => document.body.classList.remove('og-buzzing'), 700); } } catch (e) {}
};
/* v3.73: short vibration for a new message (where the device supports it: Android Chrome / installed app). Off when the person turned it off or prefers reduced motion. */
window.ogVibe = window.ogVibe || function (kind) {
  try { if (!navigator.vibrate || localStorage.getItem('og-mx-vibe') === '0' || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    navigator.vibrate(kind === 'mention' ? [200, 80, 200] : [140, 70, 140]); } catch (e) {}
};
/* a small JPEG preview of a photo, made in the browser (no server image library needed): up to 320 px, under 60 KB */
async function makeThumb(file){
  try {
    const bmp = await createImageBitmap(file);
    for (const side of [320, 240, 160]) {   // smaller again when a busy photo does not fit in 60 KB
      const k = Math.min(1, side / Math.max(bmp.width, bmp.height));
      const c = document.createElement('canvas'); c.width = Math.max(1, Math.round(bmp.width * k)); c.height = Math.max(1, Math.round(bmp.height * k));
      const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(bmp, 0, 0, c.width, c.height);
      for (const q of [.8, .65, .5]) { const b = await new Promise(r => c.toBlob(r, 'image/jpeg', q)); if (b && b.size <= 60 * 1024) { bmp.close && bmp.close(); return b; } }
    }
    bmp.close && bmp.close();
  } catch (e) {}
  return null;
}

const TEMPLATE = `
<section class="mx" :class="{'with-info':info.open&&cur.id, 'mx-focused':focus}">
  <!-- left: chats or people -->
  <aside class="mx-list">
    <div class="mx-head"><h1>Chats</h1><div class="btn-row"><button class="btn outlined sm" @click="openNew('group')"><og-icon name="users" class="sm"></og-icon>New group</button></div></div>
    <div class="mx-seg" role="tablist" aria-label="Chats or people"><button role="tab" :aria-selected="side==='chats'" :class="{on:side==='chats'}" @click="showSide('chats')">Chats</button><button role="tab" :aria-selected="side==='people'" :class="{on:side==='people'}" @click="showSide('people')">People<span class="mx-seg-n" v-if="onlineCount" :title="onlineCount+' online now'">{{onlineCount}}</span></button></div>
    <template v-if="side==='chats'">
    <div class="mx-search-wrap"><og-icon name="search" class="sm"></og-icon><input type="search" class="mx-search" v-model="list.q" maxlength="100" @input="listSoon" @keydown.enter="peopleHits[0]&&!list.rows.length&&startWith(peopleHits[0])" placeholder="Search chats or people" aria-label="Search chats, messages or people"></div>
    <div class="callout warn mx-err" v-if="list.error" role="alert"><og-icon name="alert"></og-icon><div class="small">{{list.error}} <button class="link" @click="retryList">Retry</button></div></div>
    <div class="callout warn mx-err" v-else-if="syncError&&list.loaded" role="status"><og-icon name="alert"></og-icon><div class="small">Not up to date: {{syncError}} <button class="link" @click="retrySync">Retry now</button></div></div>
    <div class="callout warn mx-err" v-if="search.error" role="alert"><og-icon name="alert"></og-icon><div class="small">Search failed: {{search.error}} <button class="link" @click="listSoon">Retry</button></div></div>
    <div class="callout mx-err mx-setup" v-if="setupNote" role="status"><og-icon name="alert"></og-icon><div class="small">{{setupNote}}</div></div>
    <div class="mx-group-label" v-if="list.q.trim().length>=2&&list.rows.length">Chats</div>
    <div class="mx-results" v-if="found.length"><div class="mx-group-label">Messages</div>
      <button class="mx-conv" v-for="f in found" :key="'f'+f.id" @click="openConv(f.conversation, f.id)"><span class="avatar">{{ini(f.name)}}</span><span class="mx-conv-main"><strong>{{f.name}}</strong><span class="mx-last">{{f.text}}</span></span></button></div>
    <button class="mx-conv" v-for="c in list.rows" :key="c.id" :class="{on:cur.id===c.id, unread:c.unread>0}" @click="openConv(c.id)">
      <span class="avatar" :class="{group:c.kind==='group','has-on':isOn(c)}">{{c.kind==='group'?'👥':ini(c.title)}}<img v-if="c.kind!=='group'&&ph(c.otherId)" :src="photo(c.otherId)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="isOn(c)" title="Online now"></i></span>
      <span class="mx-conv-name" :title="c.title">{{c.title||'—'}}</span>
      <span class="mx-conv-time">{{when(c.at)}}</span>
      <span class="mx-last" v-if="draftOf(c.id)"><em class="mx-draft">Draft:</em> {{draftOf(c.id)}}</span><span class="mx-last" v-else>{{c.lastSystem?'':c.lastMine?'You: ':(c.kind==='group'&&c.lastSender?first(c.lastSender)+': ':'')}}{{c.last}}</span>
      <span class="mx-side"><og-icon name="pin" class="sm faint" v-if="c.pinned"></og-icon><og-icon name="ban" class="sm faint" v-if="c.muted" title="Muted"></og-icon><span class="mx-unread" v-if="c.unread">{{c.unread>9?'9+':c.unread}}</span></span>
    </button>
    <template v-if="list.q.trim().length>=2&&peopleHits.length">
      <div class="mx-group-label">People — start a chat</div>
      <div class="mx-person-hit" v-for="p in peopleHits" :key="'p'+p.id">
        <span class="avatar" :class="{'has-on':online[p.id]}">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="online[p.id]" title="Online now"></i></span>
        <span class="mx-conv-name" :title="p.name">{{p.name}}</span>
        <span class="mx-last">{{p.position}}<template v-if="p.department"> · {{p.department}}</template></span>
        <button class="btn tonal sm" @click="startWith(p)">Message</button>
      </div>
    </template>
    <p class="empty left small" v-if="list.busy&&!list.loaded">Loading chats…</p>
    <p class="empty left small" v-if="list.loaded&&!list.busy&&!list.error&&!list.rows.length&&!list.q">No chats yet. Type a name in the search box, or open People to see who is online.</p>
    <p class="empty left small" v-if="list.q.trim().length>=2&&!list.rows.length&&!peopleHits.length&&!found.length&&!list.busy&&!search.busy&&!search.error&&!list.error">No one found for “{{list.q.trim()}}”.</p>
    </template>
    <!-- people: everyone who can use Chats, online now first -->
    <template v-else>
    <div class="mx-search-wrap"><og-icon name="search" class="sm"></og-icon><input type="search" class="mx-search" v-model="people.q" maxlength="100" placeholder="Search people" aria-label="Search people"></div>
    <div class="callout warn mx-err" v-if="people.error" role="alert"><og-icon name="alert"></og-icon><div class="small">{{people.error}} <button class="link" @click="loadPeople()">Retry</button></div></div>
    <div class="callout mx-err mx-setup" v-else-if="people.loaded&&!people.available" role="status"><og-icon name="alert"></og-icon><div class="small">Online / Offline needs the database update 042. Everyone is listed under Offline until IT runs it.</div></div>
    <div class="callout mx-err mx-setup" v-else-if="people.loaded&&people.hidden" role="status"><og-icon name="alert"></og-icon><div class="small">Your active status is hidden, so the list cannot show who is online. Turn on “Show when I'm active” in a chat's Details.</div></div>
    <p class="empty left small" v-if="people.busy&&!people.loaded">Loading people…</p>
    <template v-if="people.loaded">
      <div class="mx-group-label mx-group-on"><i class="on-dot-inline"></i>Online now <span class="faint">· {{peopleOn.length}}</span></div>
      <p class="empty left small" v-if="!peopleOn.length">{{people.q.trim()?'No one online matches.':'No one else is online right now.'}}</p>
      <div class="mx-person-hit" v-for="p in peopleOn" :key="'on'+p.id">
        <span class="avatar has-on">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"><i class="on-dot" title="Online now"></i></span>
        <span class="mx-conv-name" :title="p.name">{{p.name}}</span>
        <span class="mx-last">{{p.position}}<template v-if="p.department"> · {{p.department}}</template></span>
        <span class="mx-person-acts"><button class="btn tonal sm" @click="startWith(p)" :aria-label="'Message '+p.name">Message</button><button class="btn icon ghost sm" v-if="calls.ready&&calls.available" :class="{'cm-off':!!personCallWhy()}" @click="callPerson(p,'voice')" :title="'Voice call '+p.name" :aria-label="'Voice call '+p.name"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg></button></span>
      </div>
      <div class="mx-group-label">Offline <span class="faint">· {{peopleOff.length}}</span></div>
      <p class="empty left small" v-if="!peopleOff.length">{{people.q.trim()?'No one offline matches.':'Everyone is online.'}}</p>
      <div class="mx-person-hit mx-person-off" v-for="p in peopleOff" :key="'off'+p.id">
        <span class="avatar">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"></span>
        <span class="mx-conv-name" :title="p.name">{{p.name}}</span>
        <span class="mx-last">{{p.position}}<template v-if="p.department"> · {{p.department}}</template></span>
        <span class="mx-person-acts"><button class="btn tonal sm" @click="startWith(p)" :aria-label="'Message '+p.name">Message</button></span>
      </div>
      <div class="small faint mx-people-note">Online = PGR-WORKSPACE open on screen in the last 90 seconds. Only yes / no is shown — never a time, never a history.</div>
    </template>
    </template>
  </aside>

  <!-- chat -->
  <div class="mx-chat" v-if="cur.id" @dragover.prevent="dragOver=true" @dragleave="dragOver=false" @drop.prevent="dropFiles">
    <div class="mx-chat-head"><span class="avatar" :class="{group:cur.info.kind==='group','has-on':cur.info.online}">{{cur.info.kind==='group'?'👥':ini(cur.info.title)}}<img v-if="cur.info.kind!=='group'&&ph(otherId)" :src="photo(otherId)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="cur.info.online" title="Online now"></i></span>
      <div class="grow mx-head-t"><strong :title="cur.info.title">{{cur.info.title}}</strong><div class="small faint" v-if="cur.typing.length||cur.info.kind==='group'||cur.info.online">{{cur.typing.length?cur.typing.map(first).join(', ')+' typing…':cur.info.kind==='group'?cur.info.members.length+' people':(cur.info.online?'Online now':'')}}</div></div>
      <template v-if="calls.ready&&calls.available&&cur.info.kind==='direct'">
        <button type="button" class="btn sm cm-call-btn cm-in-call" v-if="calls.conversationId===cur.id&&calls.phase!=='idle'&&calls.phase!=='ended'" @click="showCall"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg><span class="cm-call-t">Back to call</span></button>
        <template v-else>
        <button type="button" class="btn sm cm-call-btn" :class="{'cm-off':!!callWhy('voice')}" :aria-disabled="callWhy('voice')?'true':'false'" @click="startCall('voice')" :title="callWhy('voice')||'Voice call with '+cur.info.title" aria-label="Voice call" :aria-describedby="callWhy('voice')?'mx-why-voice':null"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg><span class="cm-call-t">Voice call</span></button>
        <button type="button" class="btn sm cm-call-btn" :class="{'cm-off':!!callWhy('video')}" :aria-disabled="callWhy('video')?'true':'false'" @click="startCall('video')" :title="callWhy('video')||'Video call with '+cur.info.title" aria-label="Video call" :aria-describedby="callWhy('video')?'mx-why-video':null"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="M15.5 10.5 21 7v10l-5.5-3.5"/></svg><span class="cm-call-t">Video call</span></button>
        <span id="mx-why-voice" class="cm-sr" v-if="callWhy('voice')">{{callWhy('voice')}}</span><span id="mx-why-video" class="cm-sr" v-if="callWhy('video')">{{callWhy('video')}}</span>
        </template>
      </template>
      <button class="btn sm mx-buzz-btn" v-if="!cur.info.blocked" @click="buzz" :disabled="buzzing" :title="cur.info.kind==='group'?'Buzz the group (sound)':'Buzz '+cur.info.title+' (sound)'"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/></svg><span class="mx-buzz-t">Buzz</span></button>
      <button class="btn icon ghost" @click="toggleFind" :aria-pressed="find.open" title="Search in conversation" aria-label="Search in conversation"><og-icon name="search"></og-icon></button>
      <button class="btn icon ghost mx-focus-btn" @click="toggleFocus" :aria-pressed="focus" :title="focus?'Leave Focus mode (Esc)':'Focus mode: this chat fills the window'" :aria-label="focus?'Leave Focus mode':'Focus mode'"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path v-if="!focus" d="M14 4h6v6M20 4l-7 7M10 20H4v-6M4 20l7-7"/><path v-else d="M4 10h6V4M10 10 3 3M20 14h-6v6M14 14l7 7"/></svg></button>
      <button class="btn icon ghost" @click="toggleInfo" :aria-pressed="info.open" title="Details" aria-label="Details"><og-icon name="menu"></og-icon></button></div>
    <div class="mx-find" v-if="find.open" @keydown.esc.stop.prevent="toggleFind">
      <div class="mx-find-row"><og-icon name="search" class="sm"></og-icon><input ref="findBox" type="search" v-model="find.q" maxlength="100" @input="findSoon" placeholder="Search in this conversation" aria-label="Search in this conversation"><button class="btn icon ghost sm" @click="toggleFind" aria-label="Close search"><og-icon name="close" class="sm"></og-icon></button></div>
      <div class="mx-find-list" v-if="find.q.trim().length>=2">
        <p class="small faint mx-find-note" v-if="find.busy">Searching…</p>
        <p class="small mx-find-note" v-else-if="find.error" role="alert">Search failed: {{find.error}} <button class="link" @click="findSoon">Retry</button></p>
        <p class="small faint mx-find-note" v-else-if="!find.hits.length">No messages found.</p>
        <button v-for="h in find.hits" :key="h.id" class="mx-find-hit" @click="jumpTo(h.id)"><span class="small faint">{{h.mine?'You':first(h.name)}} · {{when(h.at)}}</span><span class="mx-ellipsis">{{h.text}}</span></button>
      </div>
    </div>
    <div class="mx-pins" v-if="cur.pins&&cur.pins.length">
      <button class="mx-pins-bar" @click="pinsOpen=!pinsOpen" :aria-expanded="pinsOpen"><og-icon name="pin" class="sm"></og-icon><span class="grow mx-ellipsis"><strong>Pinned</strong> · {{cur.pins[0].name?first(cur.pins[0].name)+': ':''}}{{cur.pins[0].text}}</span><span class="small faint" v-if="cur.pins.length>1">{{cur.pins.length}} pinned</span></button>
      <div class="mx-pins-list" v-if="pinsOpen"><div class="mx-pin" v-for="p in cur.pins" :key="p.id"><button class="grow mx-pin-go" @click="jumpTo(p.id)"><strong>{{p.name}}</strong> <span class="small faint">{{when(p.at)}}</span><div class="mx-ellipsis">{{p.text}}</div></button><button class="btn ghost sm" v-if="canPin(p)" @click="pin(p.id,false)">Unpin</button></div></div>
    </div>
    <div class="mx-msgs" ref="msgs" @scroll="onScroll" role="log" aria-live="polite" aria-label="Messages">
      <button class="btn sm ghost mx-older" v-if="cur.more" @click="older" :disabled="cur.loadingOlder">Earlier messages</button>
      <template v-for="(m,i) in cur.msgs" :key="m.id">
        <div class="mx-day" v-if="i===0||dayOf(m.at)!==dayOf(cur.msgs[i-1].at)">{{dayLabel(m.at)}}</div>
        <div class="cm-entry" v-if="m.call" :class="{'cm-missed':callWords(m).missed, 'cm-out':m.call.mine}" :data-anchor="'m-'+m.id" role="group" :aria-label="callWords(m).title+'. '+callWords(m).line+'. '+stamp(m.call.started)">
          <span class="cm-entry-ic" aria-hidden="true"><svg v-if="m.call.video" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="M15.5 10.5 21 7v10l-5.5-3.5"/></svg><svg v-else viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg></span>
          <span class="cm-entry-t"><strong>{{callWords(m).title}}</strong><span>{{callWords(m).line}}</span><time :datetime="m.call.started" :title="stamp(m.call.started)">{{when(m.call.started)}}</time></span>
          <button type="button" class="btn sm cm-again" v-if="calls.ready&&cur.info.kind==='direct'&&!callWhy(m.call.video?'video':'voice')" @click="startCall(m.call.video?'video':'voice')">Call again</button>
        </div>
        <div class="mx-system" v-else-if="m.kind==='system'" :data-anchor="'m-'+m.id">{{m.text}}</div>
        <div class="mx-buzz" v-else-if="m.kind==='buzz'" :class="{fresh:m.fresh}" :data-anchor="'m-'+m.id">🔔 {{m.mine?'You buzzed':first(m.name)+' buzzed'}}{{cur.info.kind==='group'?' the group':m.mine?'':' you'}} · {{when(m.at)}}</div>
        <div v-else class="mx-msg" :class="{mine:m.mine, first:startsRun(i), last:endsRun(i)}" :id="'mx-'+m.id" :data-anchor="'m-'+m.id" tabindex="0" @keydown.self="msgKey($event,m)" :aria-label="(m.mine?'You':m.name)+': '+(m.deleted?'message removed':(m.text||(m.files.length+' attachments')))+'. Press R to reply, E to react.'">
          <span class="avatar sm" v-if="!m.mine&&endsRun(i)&&cur.info.kind==='group'">{{ini(m.name)}}<img v-if="ph(m.from)" :src="photo(m.from)" alt="" @error="$event.target.remove()"></span><span class="mx-av-gap" v-else-if="!m.mine&&cur.info.kind==='group'"></span>
          <div class="mx-col">
            <div class="mx-name small faint" v-if="!m.mine&&startsRun(i)&&cur.info.kind==='group'">{{first(m.name)}}</div>
            <button type="button" class="mx-quote" v-if="m.reply" @click="jumpTo(m.reply.id)" :title="'Go to the message from '+m.reply.name"><strong>{{m.reply.name}}</strong> {{m.reply.text}}</button>
            <div class="mx-row">
              <div class="mx-bubble" :class="{removed:m.deleted, jumbo:!m.deleted&&jumbo(m.text)&&!m.files.length, 'mx-has-files':m.files.length, 'mx-img-only':!m.deleted&&m.files.length&&!m.text&&m.files.every(f=>f.image)}" :title="stamp(m.at)">
                <template v-if="m.deleted"><em>{{m.mine?'You unsent a message':'Message removed'}}</em></template>
                <template v-else>
                  <div class="mx-files" v-if="m.files.length" :class="{'mx-files-img':m.files.every(f=>f.image)}">
                    <template v-for="f in m.files" :key="f.id">
                      <a v-if="f.image" class="mx-img" :href="fileUrl(f)" target="_blank" rel="noopener" :title="f.name+' · '+fmtSize(f.size)+' (opens in a new tab)'"><img :src="f.thumb?fileUrl(f,'t'):fileUrl(f)" :alt="f.name" loading="lazy" :style="imgStyle(f)"></a>
                      <a v-else class="mx-file" :href="fileUrl(f)+(f.ext==='pdf'?'':'&dl=1')" :target="f.ext==='pdf'?'_blank':null" rel="noopener" :download="f.ext==='pdf'?null:f.name" :title="f.name"><span class="mx-file-ic" aria-hidden="true">{{fileIcon(f)}}</span><span class="mx-file-t"><strong class="mx-ellipsis">{{f.name}}</strong><small>{{f.ext.toUpperCase()}} · {{fmtSize(f.size)}}</small></span></a>
                    </template>
                  </div>
                  <template v-if="m.text"><template v-for="(p,k) in parts(m.text)" :key="k"><a v-if="p.link" :href="p.t" target="_blank" rel="noopener noreferrer nofollow">{{p.t}}</a><b v-else-if="p.at" class="mx-at" :class="{me:p.me}">{{p.t}}</b><span v-else>{{p.t}}</span></template></template>
                  <span class="mx-edited" v-if="m.edited"> · edited</span></template>
              </div>
              <div class="mx-tools" v-if="!m.deleted">
                <button class="btn icon ghost sm" @click="pick=pick===m.id?0:m.id" title="React" aria-label="React">☺</button>
                <button class="btn icon ghost sm" v-if="!cur.info.blocked" @click="startReply(m)" title="Reply" aria-label="Reply"><og-icon name="left" class="sm"></og-icon></button>
                <button class="btn icon ghost sm" v-if="m.kind==='text'&&canPin({byId:0,from:m.from,id:m.id})" @click="pin(m.id,!isPinned(m.id))" :title="isPinned(m.id)?'Unpin':'Pin'" :aria-label="isPinned(m.id)?'Unpin':'Pin'"><og-icon name="pin" class="sm"></og-icon></button>
                <button class="btn icon ghost sm" v-if="m.canChange&&m.text" @click="startEdit(m)" title="Edit" aria-label="Edit"><og-icon name="edit" class="sm"></og-icon></button>
                <button class="btn icon ghost sm" v-if="m.canChange" @click="unsend(m)" title="Unsend" aria-label="Unsend"><og-icon name="trash" class="sm"></og-icon></button>
              </div>
            </div>
            <div class="mx-picker" v-if="pick===m.id"><button v-for="e in reactions" :key="e" @click="react(m,e)" :class="{on:myReaction(m)===e}">{{e}}</button></div>
            <button type="button" class="mx-reacts" v-if="m.reactions.length" @click.stop="whoFor=whoFor===m.id?0:m.id" :aria-expanded="whoFor===m.id" :aria-label="'Reactions: '+m.reactions.map(r=>r.emoji+' '+r.who.join(', ')).join('; ')"><span v-for="r in m.reactions" :key="r.emoji" :class="{mine:r.mine}">{{r.emoji}}<b v-if="r.n>1">{{r.n}}</b></span></button>
            <div class="cd-who mx-who" v-if="whoFor===m.id" @click.stop><div class="cd-who-h">Reactions</div><div class="cd-who-r" v-for="r in m.reactions" :key="r.emoji"><span class="cd-who-e">{{r.emoji}}</span><span class="cd-who-n">{{whoNames(r)}}</span><button type="button" v-if="r.mine" @click="react(m,'');whoFor=0">Remove</button></div></div>
            <div class="mx-seen small faint" v-if="m.mine&&seenText(m)"><button type="button" v-if="cur.info.kind==='group'&&seenText(m)!=='Sent'" class="mx-seen-btn" @click="seenFor=seenFor===m.id?0:m.id" :aria-expanded="seenFor===m.id">{{seenText(m)}}</button><template v-else>{{seenText(m)}}</template></div>
            <div class="mx-seen-list" v-if="seenFor===m.id"><div><strong>Seen</strong><span v-for="p in seenLists(m).seen" :key="p.id">{{p.name}}</span><em v-if="!seenLists(m).seen.length" class="faint">No one yet</em></div><div v-if="seenLists(m).delivered.length"><strong>Delivered</strong><span v-for="p in seenLists(m).delivered" :key="p.id">{{p.name}}</span></div><div><strong>Not yet</strong><span v-for="p in seenLists(m).not" :key="p.id">{{p.name}}</span><em v-if="!seenLists(m).not.length" class="faint">Everyone has seen it</em></div></div>
          </div>
        </div>
      </template>
      <div class="mx-msg mine first last mx-out" v-for="o in outboxHere" :key="o.cid" :class="o.state"><div class="mx-col">
        <div class="mx-row"><div class="mx-bubble" :class="{jumbo:jumbo(o.text)&&!o.files.length}"><span v-if="o.files.length" class="mx-out-files">📎 {{o.files.length===1?'1 file':o.files.length+' files'}}<br v-if="o.text"></span>{{o.text}}</div></div>
        <div class="mx-seen small faint" v-if="o.state==='sending'">Sending…</div>
        <div class="mx-fail small" v-else role="alert">Not sent<template v-if="o.err">: {{o.err}}</template>. <button type="button" class="mx-seen-btn" @click="retry(o)">Retry</button> · <button type="button" class="mx-seen-btn" @click="discard(o)">Discard</button></div></div></div>
      <div class="mx-typing" v-if="cur.typing.length"><span></span><span></span><span></span></div>
    </div>
    <button class="btn sm mx-new" v-if="newBelow" @click="toBottom(true)">↓ {{newCount>1?newCount+' new messages':'New message'}}</button>
    <div class="mx-drop" v-if="dragOver&&canAttach" aria-hidden="true">Drop files to attach</div>
    <div class="callout warn mx-blocked" v-if="cur.info.blocked" role="status"><og-icon name="alert"></og-icon><div class="small">This person cannot use Chats right now (the account is inactive, or Chats is turned off for it). You can read this chat, but not send messages.</div></div>
    <template v-else>
    <div class="mx-replying" v-if="reply||edit"><div class="grow"><strong>{{edit?'Editing your message':'Replying to '+reply.name}}</strong><div class="small faint mx-ellipsis">{{(edit||reply).text}}</div></div><button class="btn icon ghost sm" @click="cancelCompose" aria-label="Cancel"><og-icon name="close" class="sm"></og-icon></button></div>
    <div class="mx-mention" v-if="atList.length"><button v-for="(p,k) in atList" :key="p.id" :class="{on:k===atPick}" @mousedown.prevent="pickAt(p)"><span class="avatar sm">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"></span>{{p.name}}</button></div>
    <div class="mx-attach" v-if="files.length" role="list" aria-label="Files to send">
      <div class="mx-chip" v-for="f in files" :key="f.key" :class="'is-'+f.state" role="listitem">
        <img v-if="f.preview" :src="f.preview" alt="" class="mx-chip-img"><span v-else class="mx-chip-ic" aria-hidden="true">{{fileIcon(f)}}</span>
        <span class="mx-chip-t"><strong class="mx-ellipsis" :title="f.name">{{f.name}}</strong><small v-if="f.state==='uploading'">Uploading… {{f.pct}}%</small><small v-else-if="f.state==='failed'" class="mx-chip-err" role="alert">{{f.err||'Upload failed'}} · <button type="button" class="link" @click="uploadFile(f)">Retry</button></small><small v-else>{{fmtSize(f.size)}}</small></span>
        <span class="mx-chip-bar" v-if="f.state==='uploading'" :style="{width:f.pct+'%'}"></span>
        <button type="button" class="mx-chip-x" @click="removeFile(f)" :aria-label="'Remove '+f.name">×</button>
      </div>
    </div>
    <form class="mx-compose" @submit.prevent="submit">
      <input type="file" ref="fileIn" class="mx-file-in" multiple :accept="acceptList" @change="pickFiles" tabindex="-1" aria-hidden="true">
      <button v-if="canAttach&&!edit" type="button" class="btn icon ghost mx-attach-btn" @click="$refs.fileIn.click()" :title="'Attach '+(fileInfo.words||'files')+' (up to '+fileInfo.perMessage+', '+fmtSize(fileInfo.maxBytes)+' each)'" aria-label="Attach files"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5 12.5 20a5.5 5.5 0 0 1-7.8-7.8l9-9a3.5 3.5 0 0 1 5 5l-9 9a1.5 1.5 0 0 1-2.1-2.1l8.3-8.3"/></svg></button>
      <div class="cd-field mx-field"><textarea ref="box" v-model="text" rows="1" :maxlength="max" :placeholder="cur.info.kind==='group'?'Aa — type @ to mention someone':'Aa'" @keydown="atKeys" @keydown.esc="composeEsc" @keydown.up="upEdit" @keydown.enter.exact.prevent="atList.length?pickAt(atList[atPick]):submit()" @input="typed" @paste="pasteFiles" aria-label="Message"></textarea>
        <button type="button" class="cd-emo-btn" @click.stop="emo=!emo" :aria-expanded="emo" aria-label="Emoji" title="Emoji"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0"/><path d="M9 9.5h.01M15 9.5h.01" stroke-width="3"/></svg></button>
        <div class="cd-emo" v-if="emo" @click.stop role="dialog" aria-label="Emoji"><button type="button" v-for="e in emoji" :key="e" @click="addEmoji(e)">{{e}}</button></div></div>
      <button v-if="text.trim()||edit||filesReady.length" class="cd-send" :disabled="sending||uploading" :aria-label="uploading?'Wait for the upload':'Send'" :title="uploading?'Wait for the upload to finish':''"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M3.4 20.4 21 12 3.4 3.6 3.3 10l12.6 2-12.6 2z"/></svg></button>
      <button v-else type="button" class="cd-send cd-like" @click="like" aria-label="Send a like" title="Send a like"><svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M2 10h4v11H2zM8 21V10l5.2-7.4a1.9 1.9 0 0 1 3.4 1.5L15.4 9H20a2 2 0 0 1 2 2.3l-1.4 8A2 2 0 0 1 18.6 21z"/></svg></button>
    </form>
    <div class="small faint mx-hint">{{canAttach?'Text, links and files up to 8 MB (photos, PDF, Office, text).':'Text and links only.'}} Enter sends · Shift+Enter for a new line.</div>
    </template>
  </div>
  <div class="mx-chat mx-empty" v-else><og-icon name="mail"></og-icon><p>Choose a chat, or start a new one.<br><span class="small faint">Only PGR-WORKSPACE users. Nobody else can read your chats — administrators included.</span></p></div>

  <!-- details -->
  <aside class="mx-info" v-if="info.open&&cur.id">
    <button class="btn icon ghost sm mx-info-x" @click="toggleInfo" aria-label="Close details" title="Close"><og-icon name="close" class="sm"></og-icon></button>
    <div class="mx-info-top"><span class="avatar lg" :class="{group:cur.info.kind==='group'}">{{cur.info.kind==='group'?'👥':ini(cur.info.title)}}<img v-if="cur.info.kind!=='group'&&ph(otherId)" :src="photo(otherId)" alt="" @error="$event.target.remove()"></span><strong>{{cur.info.title}}</strong></div>
    <label class="check"><input type="checkbox" :checked="cur.info.muted" @change="flag('mute',$event.target.checked)"> Mute notifications</label>
    <label class="check"><input type="checkbox" :checked="cur.info.pinned" @change="flag('pin',$event.target.checked)"> Pin to the top</label>
    <label class="check" title="All chats. When off, the lock screen and desktop notifications show only “New message from …”."><input type="checkbox" :checked="!(msg&&msg.prefs?msg.prefs.hidePreview:true)" @change="savePrefs(!$event.target.checked)"> Show message text on the lock screen</label>
    <label class="check" title="A green dot while you have PGR-WORKSPACE open on screen. Nobody sees a time or history. Turn off and you also stop seeing other people's dots."><input type="checkbox" :checked="msg&&msg.prefs?msg.prefs.showPresence!==false:true" @change="savePresence($event.target.checked)"> Show when I'm active</label>
    <label class="check" v-if="canNotify" title="A system notification when a message arrives and this tab is in the background."><input type="checkbox" :checked="desktopOn" @change="setDesktop($event.target.checked)"> Desktop notifications</label>
    <label class="check" v-if="canVibrate" title="A short vibration when a message arrives (phones and tablets)."><input type="checkbox" :checked="vibeOn" @change="setVibe($event.target.checked)"> Vibrate on new messages</label>
    <template v-if="cur.info.kind==='group'">
      <div class="btn-row" v-if="cur.info.admin"><button class="btn sm" @click="rename">Rename</button><button class="btn sm" @click="openNew('add')">Add people</button></div>
      <h3>{{cur.info.members.length}} people</h3>
      <div class="mx-member" v-for="p in cur.info.members" :key="p.id"><span class="avatar sm" :class="{'has-on':online[p.id]}">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="online[p.id]" title="Online now"></i></span><span class="grow">{{p.name}}<span class="small faint" v-if="p.admin"> · admin</span><span class="small faint" v-if="p.active===false"> · inactive</span><div class="small faint">{{p.position}}</div></span>
        <template v-if="cur.info.admin&&p.id!==me.id"><button class="btn ghost sm" v-if="!p.admin" @click="groupChange('admin',{userId:p.id})">Make admin</button><button class="btn ghost sm" @click="groupChange('remove',{userId:p.id})">Remove</button></template></div>
      <button class="btn sm ghost danger-text" @click="leave">Leave group</button>
    </template>
    <div class="mx-calls-check" v-if="calls.ready">
      <h3>Calls on this computer</h3>
      <p class="small faint">Checks the connection, the browser, the server and opens your microphone and camera for a moment (the browser may ask first).</p>
      <button type="button" class="btn sm" @click="checkCalls" :disabled="check.busy">{{check.busy?'Checking…':'Check calls'}}</button>
      <p class="small" v-if="check.error" role="alert">{{check.error}}</p>
      <ul class="mx-check-list" v-if="check.rows.length" aria-live="polite"><li v-for="r in check.rows" :key="r.key" :class="r.ok===true?'ok':r.ok===false?'bad':'info'"><span class="mx-check-i" aria-hidden="true">{{r.ok===true?'✓':r.ok===false?'✕':'•'}}</span><span>{{r.text}}</span></li></ul>
    </div>
    <div class="small faint" style="margin-top:12px">The green dot is not recorded or reported, and is never used for attendance. Messages are kept. You can edit or unsend your own within {{editMinutes}} minutes; the original text is kept on record.</div>
  </aside>

  <!-- new chat / group / add people -->
  <div v-if="dlg.kind" class="modal-backdrop" @mousedown.self="dlg.kind=''" @keydown.esc.prevent.stop="dlg.kind=''">
    <div class="modal" role="dialog" aria-modal="true">
      <div class="modal-head"><h2>{{dlg.kind==='direct'?'New message':dlg.kind==='group'?'New group':'Add people'}}</h2><button class="btn icon ghost" @click="dlg.kind=''" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <div class="callout warn" v-if="dlg.error"><og-icon name="alert"></og-icon><div>{{dlg.error}}</div></div>
        <label class="field" v-if="dlg.kind==='group'"><span>Group name <span class="faint">· optional</span></span><input v-model="dlg.title" maxlength="120" placeholder="Leave blank to use the people’s names"></label>
        <div class="mx-chips" v-if="dlg.kind!=='direct'&&dlg.picked.length"><span v-for="p in dlg.picked" :key="p.id"><span class="avatar xs">{{ini(p.name)}}</span>{{p.name}} <button type="button" @click="dlg.picked=dlg.picked.filter(x=>x.id!==p.id)" :aria-label="'Remove '+p.name">×</button></span></div>
        <label class="mx-field-label" v-if="dlg.kind!=='direct'">People <span class="faint">· at least 2</span></label><input v-model="dlg.q" @input="peopleSoon" maxlength="100" placeholder="Type a name" autofocus style="width:100%">
        <p class="small" v-if="dlg.searchError" role="alert">Search failed: {{dlg.searchError}} <button class="link" @click="peopleSoon">Retry</button></p>
        <div class="mx-people"><button v-for="p in dlg.hits" :key="p.id" class="mx-person" @click="choose(p)"><span class="avatar sm" :class="{'has-on':online[p.id]}">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="online[p.id]"></i></span><span class="grow"><strong>{{p.name}}</strong><div class="small faint">{{p.position}}<template v-if="p.department"> · {{p.department}}</template></div></span></button></div>
      </div>
      <div class="modal-foot" v-if="dlg.kind!=='direct'"><button class="btn" @click="dlg.kind=''">Cancel</button><button class="btn primary" :disabled="busy||!dlg.picked.length||(dlg.kind==='group'&&dlg.picked.length<2)" @click="dlgSave">{{dlg.kind==='group'?'Create group':'Add'}}</button></div>
    </div>
  </div>
</section>`;

const component = {
  props: {view:String, msg:Object, csrf:String, me:Object},
  emits: ['toast', 'fail', 'unread'],
  template: TEMPLATE,
  data: () => ({ busy:false, list:{rows:[], q:'', busy:false, loaded:false, error:''}, listSig:'', listAt:0, found:[], listTimer:null, search:{busy:false, error:''}, syncError:'',
    cur:EMPTY(), pinsOpen:false, seenFor:0, text:'', reply:null, edit:null, sending:false, pick:0,
    info:{open:false}, desktopOn:false, vibeOn:true, canVibrate:typeof navigator !== 'undefined' && 'vibrate' in navigator,
    newBelow:false, newCount:0, emo:false, whoFor:0, drafts:{}, find:{open:false, q:'', hits:[], busy:false, error:''}, findT:null, lastTyped:0, readUpTo:0,
    dlg:{kind:'', q:'', hits:[], picked:[], title:'', error:'', searchError:''}, hitTimer:null, peopleHits:[], atQ:null, atPick:0, mentions:[], buzzing:false, photos:{},
    side:'chats', people:{rows:[], q:'', busy:false, loaded:false, error:'', available:true, hidden:false}, online:{}, peopleT:null,
    focus:false, files:[], dragOver:false, check:{busy:false, rows:[], error:''} }),
  computed: {
    calls(){ return callUi(); },
    emoji(){ return EMOJI; },
    reactions(){ return (this.msg && this.msg.reactions && this.msg.reactions.length) ? this.msg.reactions : ['👍','❤️','😂','😮','✅']; },
    editMinutes(){ return (this.msg && this.msg.editMinutes) || 15; }, max(){ return (this.msg && this.msg.max) || 4000; },
    otherId(){ const o = (this.cur.info.members || []).find(p => p.id !== this.me.id); return o ? o.id : (this.cur.info.otherId || 0); },
    /* sorted copy, longest first (so “@ANA REYES” wins over “@ANA”); never sort Vue's own list in place */
    memberNames(){ return (this.cur.info.members || []).map(p => String(p.name || '')).filter(Boolean).slice().sort((a, b) => b.length - a.length); },
    atList(){ if (this.atQ === null || this.cur.info.kind !== 'group') return []; const q = this.atQ.toLowerCase(); return (this.cur.info.members || []).filter(p => p.id !== this.me.id && p.active !== false && p.name.toLowerCase().includes(q)).slice(0, 6); },
    canNotify(){ return typeof Notification !== 'undefined' && Notification.permission !== 'denied'; },
    outbox(){ return outboxStore.uid === this.myId() ? outboxStore.items : []; },
    outboxHere(){ return this.outbox.filter(o => o.conv === this.cur.id); },
    features(){ return (this.msg && this.msg.features) || {}; },
    setupNote(){ const f = this.features; return (this.msg && this.msg.me && this.msg.me.admin && f.setup) ? f.setup : ''; },
    fileInfo(){ return (this.msg && this.msg.files) || {maxBytes:8 * 1024 * 1024, partBytes:48 * 1024, perMessage:5, types:[], words:''}; },
    canAttach(){ return !!this.features.attachments && !this.cur.info.blocked; },
    acceptList(){ return '.jpg,.jpeg,.png,.gif,.webp,.pdf,.docx,.xlsx,.pptx,.txt,.csv'; },
    filesReady(){ return this.files.filter(f => f.state === 'ready' && f.id); },
    uploading(){ return this.files.some(f => f.state === 'uploading'); },
    peopleFiltered(){ const q = this.people.q.trim().toLowerCase(); return this.people.rows.filter(p => !p.me && (!q || [p.name, p.position, p.department].join(' ').toLowerCase().includes(q))); },
    peopleOn(){ return this.peopleFiltered.filter(p => this.online[p.id]); },
    peopleOff(){ return this.peopleFiltered.filter(p => !this.online[p.id]); },
    onlineCount(){ return this.people.loaded ? this.people.rows.filter(p => !p.me && this.online[p.id]).length : 0; },
  },
  watch: { 'me.id'(){ this.identify(); } },
  created(){ this._ctl = {}; this._uid = 0; this.identify(); },
  mounted(){
    /* back on Chats (the shell switched views): the same list at once, then one shared poll brings what changed */
    const uid = this.myId(), fresh = uid > 0 && memo.uid === uid && memo.rows && Date.now() - memo.at < 600000;
    if (memo.uid !== uid) Object.assign(memo, {uid, rows:null, sig:'', at:0, photos:null, cur:null, curAt:0, files:null, people:null, peopleAt:0, side:'chats'});
    if (fresh) { this.list.rows = memo.rows; this.listSig = memo.sig; this.listAt = memo.at; this.list.loaded = true; if (memo.photos) this.photos = memo.photos; }
    else this.loadList();
    if (memo.uid === uid && memo.people && Date.now() - memo.peopleAt < 600000) { this.people.rows = memo.people.rows; this.people.loaded = true; this.people.available = memo.people.available; this.people.hidden = memo.people.hidden; this.online = memo.people.online || {}; }
    this.side = memo.uid === uid && memo.side ? memo.side : 'chats';
    if (this.side === 'people') this.loadPeople(true);
    /* the page is one consumer of the shared poller (no timers of its own) */
    this._unpoll = window.wsChatPoll.register('chats-page', {
      convs: () => this.cur.id && !this.cur.loading ? [{id:this.cur.id, after:this.lastId(), since:this.cur.since}] : [],
      active: () => !!this.cur.id,
      visible: () => true,
      online: () => this.side === 'people' || (this.info.open && this.cur.info.kind === 'group'),
      lsig: () => (this.list.q.trim() || !this.list.loaded) ? undefined : (Date.now() - this.listAt > 30000 ? '' : this.listSig),
      onData: d => this.applyPoll(d),
      onError: e => { this.syncError = e.message || 'Chats could not be reached.'; if (e.status === 401 || e.status === 419) this.$emit('fail', e); },
    });
    if (sessionStorage.getItem('og-new') === 'chat') { sessionStorage.removeItem('og-new'); this.$nextTick(() => this.openNew('direct')); }
    /* og-open-chat = "7" or "7#m-120" (a deep link to one message) */
    const withUser = +(sessionStorage.getItem('og-open-user') || 0); if (withUser > 0) { sessionStorage.removeItem('og-open-user'); this.startWith({id:withUser}); }   // the Directory's "Message" button
    const want = String(sessionStorage.getItem('og-open-chat') || ''); if (want) { sessionStorage.removeItem('og-open-chat'); const m = want.match(/^(\d+)(?:#m-(\d+))?$/); if (m) this.openConv(+m[1], +(m[2] || 0)); }
    else if (memo.uid === uid && memo.cur && memo.cur.id && Date.now() - memo.curAt < 600000) {   // the conversation that was open: as it was, the poll brings what changed
      this.cur = memo.cur; this.files = memo.files || []; this.text = this.drafts[this.cur.id] || ''; this.announce(this.cur.id); this.$nextTick(() => this.toBottom()); }
    /* one shared poll now only if the last answer is older than 5 s (switching views quickly never adds requests) */
    if (fresh && Date.now() - (window.wsChatPoll.state().at || 0) > 5000) window.wsChatPoll.refresh();
    this._onOpen = e => { const d = e.detail || {}; if (d.id) this.openConv(+d.id, +(d.message || 0)); }; window.addEventListener('og-chat-open', this._onOpen);
    this._docClick = e => { const c = s => e.target.closest && e.target.closest(s); if (!c('.mx-field')) this.emo = false; if (!c('.mx-who')) this.whoFor = 0; }; document.addEventListener('click', this._docClick);
    this._docKey = e => { if (e.key === 'Escape' && this.focus && !this.dlg.kind) { const a = document.activeElement; if (a && a.tagName === 'TEXTAREA' && (this.edit || this.reply || this.atList.length)) return; this.toggleFocus(); } }; document.addEventListener('keydown', this._docKey);
    window.wsChatOpenWith = id => this.startWith({id:+id});   // the Directory's "Message" button
  },
  beforeUnmount(){ this._gone = true; memo.cur = this.cur.id ? this.cur : null; memo.curAt = Date.now(); memo.files = this.files.length ? this.files : null; memo.side = this.side; if (this._unpoll) this._unpoll(); this._unpoll = null; Object.values(this._ctl).forEach(c => { try { c.abort(); } catch (e) {} }); clearTimeout(this.listTimer); clearTimeout(this.findT); clearTimeout(this.hitTimer); clearTimeout(this.peopleT);
    if (this.focus) { this.focus = false; document.body.classList.remove('mx-focus'); }
    window.removeEventListener('og-chat-open', this._onOpen); document.removeEventListener('click', this._docClick); document.removeEventListener('keydown', this._docKey); if (window.wsChatOpenWith) window.wsChatOpenWith = null; this.announce(0); },
  methods: {
    /* GET/POST to the Chats API. key = a name for requests that replace each other (searches): the older one is cancelled. raw = the body is bytes (file parts). */
    async call(action, {method='GET', params={}, body=null, key='', raw=null} = {}){
      const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      if (key) { if (this._ctl[key]) this._ctl[key].abort(); opts.signal = (this._ctl[key] = new AbortController()).signal; }
      if (raw !== null) { opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
      else if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      let res;
      try { res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, vis:document.hidden ? 0 : 1, ...params} : (raw !== null ? {action, ...params} : {action})), opts); }
      catch (e) { if (e.name === 'AbortError') throw e; throw Error('Chats could not be reached. Check your connection.'); }
      finally { if (key && this._ctl[key] && opts.signal === this._ctl[key].signal) delete this._ctl[key]; }
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) {
        // IIS request filtering answers a body over its limit with 404 (404.13) or 413 and an HTML page: for a raw upload that means "part too large"
        const tooBig = raw !== null && (res.status === 413 || res.status === 404);
        const e = Error(tooBig ? 'This part is too large for the server (HTTP ' + res.status + ').' : 'The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE.'); e.status = tooBig ? 413 : res.status; e.tooBig = tooBig; throw e; }
      const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.message || 'Request failed.'); e.status = res.status; e.json = true; throw e; }
      if (method === 'POST' && !QUIET.includes(action)) { window.wsChatPoll.notify(); try { window.OGPush && window.OGPush.flush && window.OGPush.flush(); } catch (e) {} }   // the badge of every tab follows a send / read …; queued phone notifications go out
      return j.data;
    },
    ph(id){ return !!(id && (this.photos[id] || (this.msg && this.msg.photos && this.msg.photos[id]))); },
    photo(id){ return 'photo.php?u=' + encodeURIComponent(id) + '&v=' + encodeURIComponent(this.photos[id] || ((this.msg && this.msg.photos) || {})[id] || 0); },
    lastId(){ const m = this.cur.msgs; return m.length ? m[m.length - 1].id : 0; },
    isOn(c){ return c.kind === 'direct' && (c.online || !!this.online[c.otherId]); },
    atKeys(e){ if (!this.atList.length) return; if (e.key === 'ArrowDown') { e.preventDefault(); this.atPick = (this.atPick + 1) % this.atList.length; } else if (e.key === 'ArrowUp') { e.preventDefault(); this.atPick = (this.atPick + this.atList.length - 1) % this.atList.length; } else if (e.key === 'Escape') this.atQ = null; },
    pickAt(p){ const box = this.$refs.box, pos = box ? box.selectionStart : this.text.length, before = this.text.slice(0, pos), at = before.lastIndexOf('@');
      this.text = before.slice(0, at) + '@' + p.name + ' ' + this.text.slice(pos); this.setDraft(this.cur.id, this.text); if (!this.mentions.includes(p.id)) this.mentions.push(p.id); this.atQ = null; this.atPick = 0;
      this.$nextTick(() => { if (box) { const c = at + p.name.length + 2; box.focus(); box.setSelectionRange(c, c); } }); },
    async buzz(){ if (this.buzzing || !this.cur.id) return; this.buzzing = true;
      try { await this.call('buzz', {method:'POST', body:{id:this.cur.id}}); this.$emit('toast', this.cur.info.kind === 'group' ? 'You buzzed the group.' : 'You buzzed ' + this.first(this.cur.info.title) + '.'); this.sync(); }
      catch (e) { this.$emit('fail', e); } finally { setTimeout(() => { this.buzzing = false; }, 3000); } },
    ini(n){ return String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
    first(n){ return String(n || '').trim().split(/\s+/)[0] || ''; },
    dayOf(v){ const d = utc(v); return d ? dkey(d) : ''; },
    dayLabel(v){ const d = utc(v); if (!d) return ''; const k = dkey(d); if (k === dkey(new Date())) return 'Today'; if (k === dkey(new Date(Date.now() - 864e5))) return 'Yesterday';
      const m = MNL(d), y = MNL(new Date()).getUTCFullYear(); return WD[m.getUTCDay()] + ', ' + MON[m.getUTCMonth()] + ' ' + m.getUTCDate() + (m.getUTCFullYear() !== y ? ', ' + m.getUTCFullYear() : ''); },
    when(v){ const d = utc(v); if (!d) return ''; if (dkey(d) === dkey(new Date())) return time(d); const m = MNL(d); return (Date.now() - d) / 864e5 < 6 ? WD[m.getUTCDay()] : MON[m.getUTCMonth()] + ' ' + m.getUTCDate(); },
    stamp(v){ const d = utc(v); if (!d) return ''; const m = MNL(d); return time(d) + ' · ' + MON[m.getUTCMonth()] + ' ' + m.getUTCDate() + ', ' + m.getUTCFullYear() + ' (Manila time)'; },
    parts(t){ const out = []; let last = 0; t = String(t); t.replace(LINK, (m, at) => { if (at > last) out.push(...this.atParts(t.slice(last, at))); out.push({t:m, link:true}); last = at + m.length; return m; }); if (last < t.length) out.push(...this.atParts(t.slice(last))); return out; },
    atParts(t){ const names = this.memberNames; if (!names.length || !t.includes('@')) return [{t}];
      const re = new RegExp('@(' + names.map(n => n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'g'); const out = []; let last = 0, m;
      while ((m = re.exec(t))) { if (m.index > last) out.push({t:t.slice(last, m.index)}); out.push({t:m[0], at:true, me:((this.cur.info.members || []).find(p => p.name === m[1]) || {}).id === this.me.id}); last = m.index + m[0].length; }
      if (last < t.length) out.push({t:t.slice(last)}); return out; },
    startsRun(i){ const a = this.cur.msgs[i], b = this.cur.msgs[i - 1]; return !b || b.kind === 'system' || b.from !== a.from || (utc(a.at) - utc(b.at)) > 300000; },
    endsRun(i){ const a = this.cur.msgs[i], b = this.cur.msgs[i + 1]; return !b || b.kind === 'system' || b.from !== a.from || (utc(b.at) - utc(a.at)) > 300000; },
    myReaction(m){ const r = m.reactions.find(x => x.mine); return r ? r.emoji : ''; },
    /* v3.73: Sent → Delivered (their page or app received it) → Seen */
    seenText(m){ const mine = this.cur.msgs.filter(x => x.mine && x.kind !== 'system' && !x.deleted); if (!mine.length || mine[mine.length - 1].id !== m.id) return '';
      const all = (this.cur.info.members || []).filter(p => p.id !== this.me.id), others = all.filter(p => p.lastRead >= m.id), total = all.length;
      if (!others.length) { const dl = all.filter(p => (p.delivered || 0) >= m.id).length; if (!dl) return 'Sent'; if (this.cur.info.kind === 'direct') return 'Delivered'; return dl >= total ? 'Delivered to everyone' : 'Delivered to ' + dl + ' of ' + total; }
      if (this.cur.info.kind === 'direct') return 'Seen';
      return others.length >= total ? 'Seen by everyone' : 'Seen by ' + others.length + ' of ' + total; },
    seenLists(m){ const ps = (this.cur.info.members || []).filter(p => p.id !== m.from); return {seen:ps.filter(p => p.lastRead >= m.id), delivered:ps.filter(p => p.lastRead < m.id && (p.delivered || 0) >= m.id), not:ps.filter(p => p.lastRead < m.id && (p.delivered || 0) < m.id)}; },
    /* search box: chats (title / text), messages and people — each request cancels the one before it */
    listSoon(){ clearTimeout(this.listTimer); this.search.error = ''; this.listTimer = setTimeout(async () => { const q = this.list.q.trim(); this.loadList();
      if (q.length < 2) { this.found = []; this.peopleHits = []; this.search.busy = false; ['search', 'people'].forEach(k => this._ctl[k] && this._ctl[k].abort()); return; }
      this.search.busy = true;
      try { const [found, people] = await Promise.all([this.call('search', {params:{q}, key:'search'}), this.call('people', {params:{q}, key:'people'})]);
        if (this.list.q.trim() !== q) return; this.found = found;
        const direct = new Set(this.list.rows.filter(c => c.kind === 'direct').map(c => c.otherId));   // people you already chat with show under Chats
        this.peopleHits = people.filter(p => !direct.has(p.id)).slice(0, 8); this.search.busy = false; }
      catch (e) { if (e.name === 'AbortError') return; this.search.busy = false; this.search.error = e.message; } }, 250); },
    async startWith(p){ try { const d = await this.call('direct', {method:'POST', body:{userId:p.id}}); this.list.q = ''; this.peopleHits = []; this.found = []; this.side = 'chats'; await this.loadList(true); this.openConv(d.id); } catch (e) { this.$emit('fail', e); } },
    /* People: "Call" starts a voice call with that person (their direct chat is opened first) */
    async callPerson(p, kind){ const why = window.wsCallWhy({id:0}, kind); if (why) { this.$emit('toast', why); return; }
      try { const d = await this.call('direct', {method:'POST', body:{userId:p.id}}); this.side = 'chats'; await this.loadList(true); await this.openConv(d.id); if (window.wsCalls) window.wsCalls.start(d.id, kind, {id:p.id, name:p.name}); } catch (e) { this.$emit('fail', e); } },
    personCallWhy(){ return window.wsCallWhy ? window.wsCallWhy({id:0}, 'voice') : 'Calls are not available on this page.'; },
    showSide(s){ this.side = s; memo.side = s; if (s === 'people') { this.loadPeople(this.people.loaded); window.wsChatPoll.refresh(); } },
    /* the people panel: everyone who can use Chats (names change rarely: loaded on open and every 2 minutes); who is online comes with every poll */
    async loadPeople(quiet){ clearTimeout(this.peopleT); if (!quiet) this.people.busy = true; this.people.error = '';
      try { const d = await this.call('people_status', {key:'people_status'}); this.people.rows = d.people || []; this.people.available = d.available !== false; this.people.hidden = !!d.hidden; this.people.loaded = true;
        const on = {}; (d.people || []).forEach(p => { if (p.online && !p.me) on[p.id] = true; }); this.online = on; if (d.photos) this.photos = {...this.photos, ...d.photos}; this.rememberPeople(); }
      catch (e) { if (e.name === 'AbortError') return; this.people.error = e.message || 'People could not be loaded.'; }
      finally { this.people.busy = false; if (!this._gone) this.peopleT = setTimeout(() => { if (this.side === 'people' && !document.hidden) this.loadPeople(true); }, 120000); } },
    rememberPeople(){ memo.people = {rows:this.people.rows, available:this.people.available, hidden:this.people.hidden, online:this.online}; memo.peopleAt = Date.now(); },
    /* the list: a search (q) is its own request; without q the shared poller keeps it fresh (it sends it only when it changed) */
    async loadList(quiet){ const q = this.list.q.trim(); if (!quiet || !this.list.loaded) this.list.busy = true;
      try { const d = await this.call('conversations', {params:{q}, key:'list'}); if (this.list.q.trim() !== q) return;
        this.list.rows = d.rows; this.list.loaded = true; this.list.error = ''; if (!q) { this.listAt = Date.now(); this.listSig = d.sig || ''; this.remember(); } if (d.photos) this.photos = d.photos; this.$emit('unread', d.unread); window.wsChatPoll.setUnread(d.unread); }
      catch (e) { if (e.name === 'AbortError') return; this.list.error = e.message || 'Chats could not be loaded.'; if (!quiet) this.$emit('fail', e); }
      finally { this.list.busy = false; } },
    retryList(){ this.list.error = ''; this.loadList(); },
    retrySync(){ this.syncError = ''; window.wsChatPoll.refresh(); },
    async openConv(id, anchor){
      this.reply = null; this.edit = null; this.text = ''; this.pick = 0; this.found = []; this.clearFiles();
      try { const d = await this.call('open', {params:{id}, key:'open'}); this.cur = {id, info:d.info, msgs:d.messages, more:d.more, typing:[], since:d.now, loadingOlder:false, pins:d.pins || []}; this.readUpTo = 0; this.pinsOpen = false; this.seenFor = 0;
        this.text = this.takeDraft(id) || this.drafts[id] || ''; this.find = {open:false, q:'', hits:[], busy:false, error:''}; this.newCount = 0; this.announce(id);
        const c = this.list.rows.find(x => x.id === id); if (c) c.unread = 0; this.$nextTick(() => { this.toBottom(); this.$refs.box && this.$refs.box.focus(); if (anchor) this.jumpTo(anchor); }); this.markRead(); window.wsChatPoll.fast(); }
      catch (e) { if (e.name !== 'AbortError') this.$emit('fail', e); }
    },
    /* tells the chat boxes (assets/chatdock.js) which conversation the full page shows, so they never show it twice */
    announce(id){ window.ogChatFullId = id || 0; try { window.dispatchEvent(new CustomEvent('og-chat-full', {detail:{id:id || 0}})); } catch (e) {} },
    takeDraft(id){ try { return (window.ogChatDock && window.ogChatDock.takeDraft) ? window.ogChatDock.takeDraft(id) : ''; } catch (e) { return ''; } },
    isPinned(id){ return (this.cur.pins || []).some(p => p.id === id); },
    /* group: its admins and the sender; 1-to-1: either person (the server checks again) */
    canPin(p){ if (this.cur.info.kind !== 'group' || this.cur.info.admin) return true; const m = this.cur.msgs.find(x => x.id === p.id); return !!(m ? m.mine : p.from === this.me.id); },
    async pin(mid, on){ try { const d = await this.call('pin', {method:'POST', body:{messageId:mid, on}}); this.cur.pins = d.pins; this.$emit('toast', on ? 'Pinned.' : 'Unpinned.'); this.sync(); } catch (e) { this.$emit('fail', e); } },
    async savePrefs(hide){ try { const d = await this.call('prefs', {method:'POST', body:{hidePreview:hide}}); if (this.msg) this.msg.prefs = d; this.$emit('toast', hide ? 'Notifications will show only who sent a message.' : 'Notifications will show the message text.'); } catch (e) { this.$emit('fail', e); } },
    /* scrolls to a message (loading earlier pages if needed, up to 10) and flashes it */
    async jumpTo(id){ for (let i = 0; i < 10 && this.cur.more && !this.cur.msgs.some(m => m.id === id) && this.cur.msgs.length && this.cur.msgs[0].id > id; i++) await this.older();
      this.$nextTick(() => { const el = this.$el.querySelector && this.$el.querySelector('[data-anchor="m-' + id + '"]'); if (!el) { this.$emit('toast', 'That message is no longer available.'); return; }
        el.scrollIntoView({block:'center', behavior:'smooth'}); el.classList.remove('og-flash'); void el.offsetWidth; el.classList.add('og-flash'); setTimeout(() => el.classList.remove('og-flash'), 2000); }); },
    async older(){ const C = this.cur; if (!C.msgs.length) return; C.loadingOlder = true; const box = this.$refs.msgs, h = box.scrollHeight;
      try { const d = await this.call('open', {params:{id:C.id, before:C.msgs[0].id}}); if (this.cur !== C) return; C.msgs = d.messages.concat(C.msgs); C.more = d.more; this.$nextTick(() => { box.scrollTop = box.scrollHeight - h; }); } catch (e) { this.$emit('fail', e); } finally { C.loadingOlder = false; } },
    atBottom(){ const b = this.$refs.msgs; return !b || b.scrollHeight - b.scrollTop - b.clientHeight < 80; },
    toBottom(smooth){ const b = this.$refs.msgs; if (b) { if (b.scrollTo) b.scrollTo({top:b.scrollHeight, behavior:smooth ? 'smooth' : 'auto'}); else b.scrollTop = b.scrollHeight; } this.newBelow = false; this.newCount = 0; },
    onScroll(){ if (this.atBottom()) { this.newBelow = false; this.newCount = 0; this.markRead(); } },
    jump(id){ this.jumpTo(id); },
    /* "poll now" through the shared poller (one request for the badge, this chat and the chat boxes) */
    sync(){ return window.wsChatPoll.refresh(); },
    /* the shared poller's answer: the list (when it changed), who is online, and the open conversation */
    applyPoll(d){
      this.syncError = '';
      if (d.list && !this.list.q.trim()) { this.list.rows = d.list.rows; this.listSig = d.list.sig; this.listAt = Date.now(); this.list.loaded = true; this.list.error = ''; if (d.list.photos) this.photos = d.list.photos; this.remember(); }
      if (Array.isArray(d.online)) { const on = {}; d.online.forEach(id => { on[id] = true; }); this.online = on; if (this.people.loaded) this.rememberPeople(); }
      this.$emit('unread', d.unread);
      const C = this.cur, id = C.id; if (!id) return;
      const s = (d.convs || {})[id]; if (!s) return;
      if (s.gone) { this.cur = EMPTY(); this.announce(0); this.info.open = false; this.clearFiles(); this.$emit('toast', 'You are no longer in that chat.'); this.loadList(true); return; }
      const bottom = this.atBottom();
      for (const m of s.changed || []) { const i = C.msgs.findIndex(x => x.id === m.id); if (i >= 0) C.msgs.splice(i, 1, m); }
      const add = (s.messages || []).filter(m => !C.msgs.some(x => x.id === m.id));
      if (add.some(m => m.kind === 'buzz' && !m.mine)) { add.forEach(m => { if (m.kind === 'buzz') m.fresh = true; }); window.ogBuzz(); }
      else if (add.some(m => !m.mine && m.kind === 'text')) window.ogVibe();
      if (add.length) { C.msgs.push(...add); if (bottom || add.every(m => m.mine)) this.$nextTick(() => this.toBottom(true)); else { this.newBelow = true; this.newCount += add.filter(m => !m.mine && m.kind !== 'system').length; } }
      C.typing = s.typing || []; if (s.now) C.since = s.now; if (s.online !== undefined && s.online !== null) C.info.online = s.online; if (s.pins) C.pins = s.pins;
      for (const x of s.seen || []) { const p = C.info.members.find(y => y.id === x.id); if (p) { p.lastRead = x.lastRead; p.delivered = x.delivered; } }
      if (add.some(m => m.kind === 'system' && !m.call)) this.refreshInfo();
      if (add.length && bottom) this.markRead();
    },
    /* a system message (someone added, removed, renamed …): reload the people of the chat once */
    async refreshInfo(){ const id = this.cur.id; try { const d = await this.call('info', {params:{id}}); if (this.cur.id === id) this.cur.info = d; } catch (e) {} },
    async markRead(){ const C = this.cur; if (!C.id || document.hidden) return; const last = this.lastId(); if (!last || last <= this.readUpTo) return; this.readUpTo = last;
      try { const d = await this.call('read', {method:'POST', body:{id:C.id, lastId:last}}); this.$emit('unread', d.unread); window.wsChatPoll.setUnread(d.unread); } catch (e) { this.readUpTo = 0; } },
    typed(){ this.setDraft(this.cur.id, this.text); window.wsChatPoll.fast(); const box = this.$refs.box; if (box && this.cur.info.kind === 'group') { const b = this.text.slice(0, box.selectionStart), m = b.match(/(?:^|\s)@([^@\n]{0,30})$/); this.atQ = m ? m[1] : null; this.atPick = 0; } else this.atQ = null;
      const now = Date.now(); if (this.edit || now - this.lastTyped < 3000 || !this.text.trim()) return; this.lastTyped = now; this.call('typing', {method:'POST', body:{id:this.cur.id}}).catch(() => {}); },
    cancelCompose(){ if (this.edit) this.text = ''; this.edit = null; this.reply = null; },
    startReply(m){ this.edit = null; this.reply = m; this.pick = 0; this.$refs.box && this.$refs.box.focus(); },
    startEdit(m){ this.reply = null; this.edit = m; this.text = m.text; this.pick = 0; this.$refs.box && this.$refs.box.focus(); },
    jumbo(t){ return JUMBO(t); },
    whoNames(r){ const me = (this.me || {}).full_name || (this.me || {}).name; return r.who.map(n => n === me ? 'You' : n).join(', '); },
    addEmoji(e){ const t = this.$refs.box, pos = t ? t.selectionStart : this.text.length, end = t ? t.selectionEnd : pos;
      this.text = this.text.slice(0, pos) + e + this.text.slice(end); this.setDraft(this.cur.id, this.text); this.$nextTick(() => { if (t) { t.focus(); t.setSelectionRange(pos + e.length, pos + e.length); } }); },
    like(){ this.emo = false; this.text = '👍'; this.submit(); },
    toggleInfo(){ this.info.open = !this.info.open; S('info').set(this.info.open ? '1' : '0'); if (this.info.open) window.wsChatPoll.refresh(); },
    /* Focus mode: the chat fills the window (sidebar and header hidden); Esc or the button leaves it */
    toggleFocus(){ this.focus = !this.focus; document.body.classList.toggle('mx-focus', this.focus); this.$nextTick(() => { this.toBottom(); this.$refs.box && this.$refs.box.focus(); }); },
    async checkCalls(){
      if (this.check.busy) return;
      if (!window.wsCalls || !window.wsCalls.check) { this.check.error = 'Calls are not available on this page.'; return; }
      this.check.busy = true; this.check.error = ''; this.check.rows = [];
      try { this.check.rows = await window.wsCalls.check(); } catch (e) { this.check.error = e.message || 'The check could not run.'; }
      finally { this.check.busy = false; }
    },
    async savePresence(on){ try { const d = await this.call('presence', {method:'POST', body:{show:on}}); if (this.msg) this.msg.prefs = d; this.$emit('toast', on ? 'Others can see when you are online.' : 'Your online dot is hidden, and you will not see others’.'); this.loadList(true); if (this.people.loaded) this.loadPeople(true); } catch (e) { this.$emit('fail', e); } },
    async setDesktop(on){ if (on) { let r = Notification.permission; if (r === 'default') r = await Notification.requestPermission(); if (r !== 'granted') { this.desktopOn = false; this.$emit('toast', 'Your browser blocked notifications for PGR-WORKSPACE. Allow them in the address bar, then try again.'); return; } }
      this.desktopOn = on; S('desk').set(on ? '1' : '0'); this.$emit('toast', on ? 'Desktop notifications are on.' : 'Desktop notifications are off.'); },
    setVibe(on){ this.vibeOn = on; try { localStorage.setItem('og-mx-vibe', on ? '1' : '0'); } catch (e) {} if (on) window.ogVibe(); this.$emit('toast', on ? 'Vibration is on.' : 'Vibration is off.'); },
    /* keyboard: on a focused message, R replies and E opens the reaction picker; in the box, Esc cancels a reply or edit and ↑ edits your last message */
    msgKey(e, m){ if (m.deleted || e.ctrlKey || e.metaKey || e.altKey) return; const k = e.key.toLowerCase(); if (k === 'r' && !this.cur.info.blocked) { e.preventDefault(); this.startReply(m); } else if (k === 'e') { e.preventDefault(); this.pick = this.pick === m.id ? 0 : m.id; } },
    composeEsc(e){ if (this.atList.length) return; if (this.edit || this.reply) { e.preventDefault(); this.cancelCompose(); } },
    upEdit(e){ if (this.text || this.edit || this.atList.length) return; const last = this.cur.msgs.slice().reverse().find(m => m.mine && m.canChange && !m.deleted && m.text); if (last) { e.preventDefault(); this.startEdit(last); } },
    draftOf(id){ const t = String(this.drafts[id] || '').replace(/\s+/g, ' ').trim(); return t.slice(0, 80); },
    setDraft(id, t){ if (!id) return; if (t && t.trim()) this.drafts[id] = String(t).slice(0, 4000); else delete this.drafts[id]; S('drafts').set(JSON.stringify(this.drafts)); },
    myId(){ return +((this.me || {}).id || 0); },
    /* this page's user: namespaces the chat state in the browser (another account's state is cleared) */
    identify(){ const id = this.myId(); if (!id || id === this._uid) return; this._uid = id; window.wsChatPoll.identify(id);
      this.drafts = loadDrafts(); this.info.open = S('info').get() === '1'; this.desktopOn = S('desk').get() === '1'; try { this.vibeOn = localStorage.getItem('og-mx-vibe') !== '0'; } catch (e) {} },
    remember(){ Object.assign(memo, {uid:this.myId(), rows:this.list.rows, sig:this.listSig, at:this.listAt, photos:this.photos}); },
    /* calls (assets/calls.js): buttons in a one-to-one chat; a button that cannot be used says why */
    callWhy(kind){ return window.wsCallWhy({id:this.cur.id, blocked:!!this.cur.info.blocked}, kind); },
    startCall(kind){ const why = this.callWhy(kind); if (why) { this.$emit('toast', why); return; } if (window.wsCalls) window.wsCalls.start(this.cur.id, kind, {id:this.otherId, name:this.cur.info.title}); },
    showCall(){ if (window.wsCalls && window.wsCalls.show) window.wsCalls.show(); },
    callWords(m){ return window.wsCallWords(m.call, m.name); },
    /* ------------------------------------------------------------ attachments (sent in small parts; see app/messenger.php) */
    fileUrl(f, t){ return FILE_URL + '?id=' + encodeURIComponent(f.id) + (t ? '&t=1' : ''); },
    fileIcon(f){ return FILE_ICON[f.ext || String(f.name || '').split('.').pop().toLowerCase()] || '📎'; },
    fmtSize(n){ return fmtSize(+n || 0); },
    imgStyle(f){ if (!f.w || !f.h) return null; const k = Math.min(1, 260 / Math.max(f.w, f.h)); return {width:Math.round(f.w * k) + 'px', aspectRatio:f.w + ' / ' + f.h}; },
    pickFiles(ev){ const list = [...(ev.target.files || [])]; ev.target.value = ''; this.addFiles(list); },
    dropFiles(ev){ this.dragOver = false; if (!this.canAttach) return; this.addFiles([...((ev.dataTransfer && ev.dataTransfer.files) || [])]); },
    pasteFiles(ev){ const items = [...((ev.clipboardData && ev.clipboardData.items) || [])].filter(i => i.kind === 'file'); if (!items.length || !this.canAttach) return; ev.preventDefault();
      this.addFiles(items.map(i => i.getAsFile()).filter(Boolean).map((f, i) => f.name && !/^image\.(png|jpe?g)$/i.test(f.name) ? f : new File([f], 'pasted-' + Date.now() + '-' + i + (f.type === 'image/png' ? '.png' : '.jpg'), {type:f.type}))); },
    addFiles(list){
      if (!this.canAttach) { this.$emit('toast', 'Attachments are not available in this chat.'); return; }
      if (this.edit) { this.$emit('toast', 'Finish editing first.'); return; }
      const info = this.fileInfo, room = info.perMessage - this.files.length;
      if (room <= 0) { this.$emit('toast', 'Up to ' + info.perMessage + ' files per message.'); return; }
      for (const file of list.slice(0, room)) {
        const f = Vue.reactive({key:newId(), name:file.name, size:file.size, mime:file.type || '', state:'uploading', pct:0, id:0, err:'', preview:'', ext:String(file.name).split('.').pop().toLowerCase(), _file:file});
        if (!EXT_OK.test(file.name)) { f.state = 'failed'; f.err = 'Only ' + (info.words || 'photos, PDF, Office and text files') + ' can be attached.'; }
        else if (file.size > info.maxBytes) { f.state = 'failed'; f.err = 'Larger than ' + fmtSize(info.maxBytes) + '.'; }
        else if (!file.size) { f.state = 'failed'; f.err = 'The file is empty.'; }
        if (/^image\//.test(file.type) && f.state !== 'failed') { try { f.preview = URL.createObjectURL(file); } catch (e) {} }
        this.files.push(f);
        if (f.state === 'uploading') this.uploadFile(f);
      }
      if (list.length > room) this.$emit('toast', 'Only ' + room + ' more file' + (room === 1 ? '' : 's') + ' could be added (up to ' + info.perMessage + ' per message).');
    },
    /* one file, in parts of 48 KB (the server's request limit is 64 KB). A 413 from something in front of PHP halves the part size, down to 16 KB. */
    async uploadFile(f){
      const file = f._file, cid = this.cur.id; if (!file || !cid) return;
      f.state = 'uploading'; f.pct = 0; f.err = '';
      const serverMax = Math.min(+this.fileInfo.partBytes || 48 * 1024, 60 * 1024), MIN = 16 * 1024;
      let size = Math.min(serverMax, +(S('uploadPart').get() || 0) || serverMax), done = null;
      try {
        for (;;) {
          const total = Math.max(1, Math.ceil(file.size / size)), id = uuid(); done = null;
          try {
            for (let i = 0; i < total; i++) {
              if (!this.files.includes(f)) return;   // removed while uploading
              done = await this.call('file_part', {method:'POST', params:{id:cid, uploadId:id, index:i, total, name:file.name}, raw:file.slice(i * size, (i + 1) * size)});
              f.pct = Math.round((i + 1) * 100 / total);
            }
            S('uploadPart').set(String(size));
            break;
          } catch (e) {
            if (!e.tooBig || size <= MIN) throw e.status === 413 && e.tooBig ? Error('The server refuses even small uploads. Please tell IT: a request-size limit in front of PHP is blocking uploads.') : e;
            size = Math.max(MIN, Math.floor(Math.min(size, file.size) / 2)); f.pct = 0;   // halve what was actually sent
          }
        }
        const sent = done && done.file; if (!sent) throw Error('The upload did not finish. Try again.');
        f.id = sent.id; f.name = sent.name; f.ext = sent.ext; f.size = sent.size;
        if (sent.image) { const t = await makeThumb(file); if (t) await this.call('file_thumb', {method:'POST', params:{fileId:sent.id}, raw:t}).catch(() => {}); }   // the preview goes up before the file is "ready" to send
        f.state = 'ready';
      } catch (e) { f.state = 'failed'; f.err = e.message || 'Upload failed'; if (e.status === 401 || e.status === 419) this.$emit('fail', e); }
    },
    removeFile(f){ this.files = this.files.filter(x => x !== f); if (f.preview) { try { URL.revokeObjectURL(f.preview); } catch (e) {} } if (f.id) this.call('file_discard', {method:'POST', body:{fileId:f.id}}).catch(() => {}); },
    clearFiles(){ this.files.forEach(f => { if (f.preview) { try { URL.revokeObjectURL(f.preview); } catch (e) {} } if (f.id && f.state === 'ready') this.call('file_discard', {method:'POST', body:{fileId:f.id}}).catch(() => {}); }); this.files = []; },
    /* Edit: waits for the server. New message: shows at once as "Sending…", turns into "Not sent · Retry" on failure; the same clientId is used on every retry, so it never posts twice. */
    async submit(){
      const text = this.text, ready = this.filesReady;
      if (this.sending) return;
      if (this.uploading) { this.$emit('toast', 'Wait for the upload to finish.'); return; }
      if (this.files.some(f => f.state === 'failed')) { this.$emit('toast', 'Remove or retry the file that could not be uploaded.'); return; }
      if (!text.trim() && !ready.length) return;
      if (this.edit) { this.sending = true;
        try { await this.call('edit', {method:'POST', body:{messageId:this.edit.id, text}}); this.edit = null; this.text = ''; this.setDraft(this.cur.id, ''); await this.sync(); }
        catch (e) { this.$emit('fail', e); } finally { this.sending = false; this.$nextTick(() => this.$refs.box && this.$refs.box.focus()); }
        return; }
      const members = this.cur.info.members || [];
      const o = {cid:newId(), conv:this.cur.id, text, files:ready.map(f => f.id), replyTo:this.reply ? this.reply.id : 0, mentions:this.mentions.filter(id => { const p = members.find(x => x.id === id); return p && text.includes('@' + p.name); }), state:'sending', err:''};
      const box = outboxFor(this.myId()); box.push(o); const ro = box[box.length - 1] /* the reactive copy */; this.text = ''; this.reply = null; this.mentions = []; this.atQ = null; this.setDraft(o.conv, '');
      this.files.forEach(f => { if (f.preview) { try { URL.revokeObjectURL(f.preview); } catch (e) {} } }); this.files = [];
      this.$nextTick(() => { this.toBottom(true); this.$refs.box && this.$refs.box.focus(); }); this.deliver(ro);
    },
    async deliver(o){ o.state = 'sending'; o.err = '';
      try { await this.call('send', {method:'POST', body:{id:o.conv, text:o.text, replyTo:o.replyTo, clientId:o.cid, mentions:o.mentions, files:o.files}});
        if (!this._gone && this.cur.id === o.conv) await this.sync(); outboxStore.items = outboxStore.items.filter(x => x !== o); try { window.dispatchEvent(new CustomEvent('og-chat-sent', {detail:{id:o.conv}})); } catch (e) {} }
      catch (e) { o.state = 'failed'; o.err = e.message;
        if (e.status === 401 || e.status === 419) { if (!this._gone) this.$emit('fail', e); }
        else if (this._gone) { try { window.dispatchEvent(new CustomEvent('ws-toast', {detail:'A chat message could not be sent (' + (e.message || 'error') + '). Open Chats to send it again.'})); } catch (x) {} } } },
    retry(o){ this.deliver(o); },
    discard(o){ outboxStore.items = outboxStore.items.filter(x => x !== o); if (!this.text.trim()) { this.text = o.text; this.setDraft(o.conv, o.text); } (o.files || []).forEach(id => this.call('file_discard', {method:'POST', body:{fileId:id}}).catch(() => {})); },
    toggleFind(){ this.find.open = !this.find.open; if (this.find.open) this.$nextTick(() => this.$refs.findBox && this.$refs.findBox.focus()); else { this.find.q = ''; this.find.hits = []; this.find.error = ''; } },
    findSoon(){ clearTimeout(this.findT); const q = this.find.q.trim(); this.find.error = ''; if (q.length < 2) { this.find.hits = []; this.find.busy = false; return; } this.find.busy = true;
      this.findT = setTimeout(async () => { try { const h = await this.call('search_in', {params:{id:this.cur.id, q}, key:'find'}); if (this.find.q.trim() === q) { this.find.hits = h; this.find.busy = false; } }
        catch (e) { if (e.name === 'AbortError') return; this.find.busy = false; this.find.error = e.message; } }, 250); },
    async unsend(m){ if (!confirm('Unsend this message for everyone? The original text stays on record.')) return; try { await this.call('unsend', {method:'POST', body:{messageId:m.id}}); this.sync(); } catch (e) { this.$emit('fail', e); } },
    async react(m, e){ this.pick = 0; if (e === this.myReaction(m)) e = ''; try { await this.call('react', {method:'POST', body:{messageId:m.id, emoji:e}}); this.sync(); } catch (x) { this.$emit('fail', x); } },
    async flag(f, on){ try { this.cur.info = await this.call('flag', {method:'POST', body:{id:this.cur.id, flag:f, on}}); this.loadList(true); } catch (e) { this.$emit('fail', e); } },
    async groupChange(what, extra){ try { const d = await this.call('group_change', {method:'POST', body:{id:this.cur.id, what, ...extra}}); if (d.left) { this.cur = EMPTY(); this.announce(0); this.info.open = false; this.clearFiles(); } else { this.cur.info = d; this.sync(); } this.loadList(true); } catch (e) { this.$emit('fail', e); } },
    rename(){ const t = prompt('Group name', this.cur.info.title); if (t && t.trim()) this.groupChange('rename', {title:t.trim().slice(0, 120)}); },
    leave(){ if (confirm('Leave this group? You will stop receiving its messages.')) this.groupChange('leave', {}); },
    openNew(kind){ this.dlg = {kind, q:'', hits:[], picked:[], title:'', error:'', searchError:''}; this.peopleSoon(); },
    peopleSoon(){ clearTimeout(this.hitTimer); const q = this.dlg.q.trim(); this.dlg.searchError = '';
      this.hitTimer = setTimeout(async () => { try { const ex = this.dlg.kind === 'add' ? (this.cur.info.members || []).map(p => p.id) : []; const hits = await this.call('people', {params:{q}, key:'dlg'}); if (this.dlg.q.trim() === q) this.dlg.hits = hits.filter(p => !ex.includes(p.id)); }
        catch (e) { if (e.name !== 'AbortError') this.dlg.searchError = e.message; } }, q ? 250 : 0); },
    async choose(p){ if (this.dlg.kind === 'direct') { try { const d = await this.call('direct', {method:'POST', body:{userId:p.id}}); this.dlg.kind = ''; await this.openConv(d.id); this.loadList(true); } catch (e) { this.dlg.error = e.message; } return; }
      if (!this.dlg.picked.some(x => x.id === p.id)) this.dlg.picked.push(p); this.dlg.q = ''; this.dlg.hits = []; },
    async dlgSave(){ this.busy = true; this.dlg.error = '';
      try { if (this.dlg.kind === 'group') { const d = await this.call('group', {method:'POST', body:{title:this.dlg.title, ids:this.dlg.picked.map(p => p.id)}}); this.dlg.kind = ''; await this.loadList(true); this.openConv(d.id); }
        else { this.cur.info = await this.call('group_change', {method:'POST', body:{id:this.cur.id, what:'add', ids:this.dlg.picked.map(p => p.id)}}); this.dlg.kind = ''; this.sync(); } }
      catch (e) { this.dlg.error = e.message; } finally { this.busy = false; } },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-messenger', component));
})();
