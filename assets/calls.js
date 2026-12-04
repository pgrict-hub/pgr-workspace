'use strict';
/*
 * PGR-WORKSPACE v4.0 · Calls (phase 3) — one-to-one voice calls with optional video between the two people of a DIRECT
 * chat (WebRTC in the browser; the server only relays the set-up messages and keeps the call record). Ported from the
 * Tracking System workspace (assets/ws/js/calls.js). Server: messenger/calls.php (actions) + the calls part of the
 * page's ONE poll (window.wsChatPoll, assets/messenger.js).
 *
 * <og-call-manager :me="user||{}" :msg="msg" :csrf="csrf" @toast @fail>   — mounted ONCE by dashboard.php, outside the
 *     views (like <og-chat-dock>), so a call goes on while the person moves between pages. It shows the incoming-call
 *     panel on any page, the call window (minimisable to a call bar, or full screen for video) and the outcome.
 * window.wsCalls = {start(conversationId, 'voice'|'video') → Promise<bool>, state(), show(), endAll(reason) → Promise,
 *     available()}   — the shell calls endAll('logout') before it signs out.
 * window.wsCallUi  — reactive state the call buttons of <og-messenger> / <og-chat-dock> read (ready, available, reason,
 *     hasMic, hasCam, phase, conversationId, elsewhere). hasMic / hasCam are false only when the browser shows its real
 *     device list (after a permission) and it has none: before a permission browsers may list nothing at all, so the
 *     buttons are never greyed out on a guess — the browser is asked when the person clicks, and its answer is shown.
 * window.wsCalls.check() — the "Check calls" list of Details: https, browser, page permission, server, microphone,
 *     camera (each opened for a moment and released).
 *
 * Rules kept here: the microphone / camera are asked for only after the person clicks Call or Accept; a voice call
 * never asks for the camera; switching a voice call to video needs a request by one person and "Allow" by the other,
 * and each person turns only their own camera on or off. On hang-up, sign-out, a failed set-up, page close / refresh
 * (pagehide + navigator.sendBeacon with the page token), every local track is stopped and the connection closed.
 * Full screen (video): the Fullscreen API on the call window; Esc or the button leaves it; a browser without the API
 * gets a window-filling panel instead.
 * Polling budget: see window.wsChatPoll (1 s while ringing / connecting, 4 s connected, 5 s idle visible, 15 s hidden).
 */
(() => {
const API = 'messenger/calls.php';
const TAB = 't' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);   // this page (tab): owns a call it starts or answers
const SETUP_MS = 30000, RECONNECT_MS = 20000, RESTART_MS = 3000, ENDED_MS = 7000, UPGRADE_MS = 30000, ICE_BATCH_MS = 150;
const ui = () => window.wsCallUi || (window.wsCallUi = Vue.reactive({ready:false, available:false, reason:'', hasMic:true, hasCam:true, phase:'idle', conversationId:0, elsewhere:false}));
const newId = () => 'c' + Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
const sleep = ms => new Promise(r => setTimeout(r, ms));
const first = n => String(n || '').trim().split(/\s+/)[0] || 'They';
const dur = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
const csrfMeta = () => { const m = document.querySelector('meta[name="og-csrf"]'); return m ? m.content : ''; };
/** The camera alone (the Calls check): the same wording as mediaError, about the camera. */
function camError(e){
  const n = e && e.name;
  if (n === 'NotAllowedError' || n === 'SecurityError' || n === 'PermissionDeniedError') return 'Permission to use the camera was denied. Allow it for PGR-WORKSPACE in the browser’s address bar. Voice calls still work.';
  if (n === 'NotFoundError' || n === 'DevicesNotFoundError' || n === 'OverconstrainedError') return 'No camera was found on this computer. A video call starts as a voice call.';
  if (n === 'NotReadableError' || n === 'TrackStartError' || n === 'AbortError') return 'The camera is in use by another program or could not start. A video call starts as a voice call.';
  return 'The camera could not be started. A video call starts as a voice call.';
}
/** May this page use a device at all? (a Permissions-Policy header from the server, or a page that embeds PGR-WORKSPACE) */
function policyAllows(feature){
  try { const pp = document.permissionsPolicy || document.featurePolicy; return !(pp && pp.allowsFeature) || pp.allowsFeature(feature); } catch (e) { return true; }
}
function mediaError(e, video){
  const n = e && e.name, dev = video ? 'microphone or camera' : 'microphone';
  if (n === 'NotAllowedError' || n === 'SecurityError' || n === 'PermissionDeniedError') return {code:'permission', text:'Permission to use the ' + dev + ' was denied. Allow it for PGR-WORKSPACE in the browser’s address bar, then try again.'};
  if (n === 'NotFoundError' || n === 'DevicesNotFoundError' || n === 'OverconstrainedError') return {code:'nodevice', text:'No ' + dev + ' was found on this computer. Connect one and try again.'};
  if (n === 'NotReadableError' || n === 'TrackStartError' || n === 'AbortError') return {code:'nodevice', text:'The ' + dev + ' is in use by another program or could not start.'};
  return {code:'nodevice', text:'The ' + dev + ' could not be started.'};
}
const PHONE = '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>';
const ICON = {
  phone:PHONE,
  end:'<path d="M3.5 13.5c4.7-4.2 12.3-4.2 17 0l-2.2 2.6-3.6-1.6v-2.6a12 12 0 0 0-5.4 0v2.6l-3.6 1.6z"/>',
  mic:'<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/>',
  micOff:'<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21M4 4l16 16"/>',
  cam:'<rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="M15.5 10.5 21 7v10l-5.5-3.5"/>',
  camOff:'<rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="M15.5 10.5 21 7v10l-5.5-3.5M3 3l18 18"/>',
  gear:'<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-2.9 1.2V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-2.9-1.2l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1A1.7 1.7 0 0 0 3.1 14H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.2-2.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 2.9-1.2V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 2.9 1.2l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1A1.7 1.7 0 0 0 20.9 10H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
  min:'<path d="M5 15l7-7 7 7" transform="rotate(180 12 12)"/>',
  max:'<path d="M14 4h6v6M20 4l-7 7M10 20H4v-6M4 20l7-7"/>',
  full:'<path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/>',
  unfull:'<path d="M9 4v5H4M20 9h-5V4M15 20v-5h5M4 15h5v5"/>',
};
const svg = (name, size) => '<svg viewBox="0 0 24 24" width="' + (size || 20) + '" height="' + (size || 20) + '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICON[name] + '</svg>';

const TEMPLATE = `
<div class="cm" v-if="phase!=='idle'" :class="['cm-at-'+phase, {'cm-min':min&&phase!=='incoming', 'cm-has-video':showStage&&remoteVideoOn, 'cm-full':full}]">
  <section v-if="phase==='incoming'" class="cm-ring" role="alertdialog" aria-modal="false" aria-labelledby="cm-ring-name" aria-describedby="cm-ring-what" tabindex="-1" ref="ringBox">
    <div class="cm-ring-who">
      <span class="cm-face" aria-hidden="true"><span class="cm-face-pulse"></span><span class="cm-face-img">{{ini(other.name)}}<img v-if="photoOk(other.id)" :src="photo(other.id)" alt="" @error="$event.target.remove()"></span></span>
      <div class="cm-ring-text"><h2 id="cm-ring-name">{{other.name}}</h2><p id="cm-ring-what">{{video?'Incoming video call':'Incoming voice call'}}</p></div>
    </div>
    <p class="cm-sound-note" v-if="soundBlocked">The browser blocked the ringtone. <button type="button" class="cm-sound" @click="enableSound">Enable sound</button></p>
    <div class="cm-ring-actions">
      <button type="button" class="cm-pill cm-decline" @click="decline" :disabled="busy">${svg('end', 18)}<span>Decline</span></button>
      <button type="button" class="cm-pill cm-accept" @click="accept" :disabled="busy">${svg('phone', 18)}<span>Accept</span></button>
    </div>
  </section>

  <section v-else class="cm-win" ref="win" role="region" :aria-label="(video?'Video call':'Voice call')+(other.name?' with '+other.name:'')" @keydown.esc="devOpen=false">
    <div class="cm-stage" v-show="showStage" :class="{'cm-has-banner':!ended&&(upgradeAsk==='other'||upgradeWait||soundBlocked)}">
      <video ref="remoteVideo" class="cm-remote" autoplay playsinline muted v-show="remoteVideoOn"></video>
      <div class="cm-who" v-show="!remoteVideoOn">
        <span class="cm-face cm-face-lg" aria-hidden="true"><span class="cm-face-pulse" v-if="phase==='outgoing'"></span><span class="cm-face-img">{{ini(other.name||'?')}}<img v-if="photoOk(other.id)" :src="photo(other.id)" alt="" @error="$event.target.remove()"></span></span>
        <strong class="cm-who-name">{{other.name||(ended?'Call':'Starting the call…')}}</strong>
        <span class="cm-who-flags" v-if="phase==='connected'&&(!remoteMic||(video&&!remoteCam))">{{!remoteMic?first(other.name)+' is muted':''}}{{!remoteMic&&video&&!remoteCam?' · ':''}}{{video&&!remoteCam?'camera off':''}}</span>
      </div>
      <video ref="localVideo" class="cm-local" autoplay playsinline muted v-show="cam&&!ended" aria-label="Your camera"></video>
      <p class="cm-status" :class="'cm-tone-'+tone" role="status" :aria-live="phase==='connected'?'off':'polite'">{{statusText}}</p>
      <div class="cm-banner" v-if="upgradeAsk==='other'&&!ended" role="alert"><span>{{first(other.name)}} asks to switch to video.</span><span class="cm-banner-act"><button type="button" class="cm-link" @click="answerVideo(false)">Not now</button><button type="button" class="cm-pill cm-accept cm-small" @click="answerVideo(true)">Allow video</button></span></div>
      <div class="cm-banner" v-else-if="upgradeWait&&!ended" role="status"><span>Waiting for {{first(other.name)}} to allow video…</span><span class="cm-banner-act"><button type="button" class="cm-link" @click="cancelAsk">Cancel</button></span></div>
      <p class="cm-sound-note cm-on-dark" v-if="soundBlocked&&!ended">The browser blocked the sound. <button type="button" class="cm-sound" @click="enableSound">Enable sound</button></p>
      <div class="cm-dev" v-if="devOpen&&!ended" role="dialog" aria-label="Microphone and camera">
        <label v-if="devices.mics.length"><span>Microphone</span><select :value="devices.mic" @change="pickMic($event.target.value)"><option v-for="d in devices.mics" :key="d.id" :value="d.id">{{d.label}}</option></select></label>
        <label v-if="video&&devices.cams.length"><span>Camera</span><select :value="devices.cam" @change="pickCam($event.target.value)"><option v-for="d in devices.cams" :key="d.id" :value="d.id">{{d.label}}</option></select></label>
        <button type="button" class="cm-link" @click="devOpen=false">Done</button>
      </div>
    </div>
    <div class="cm-bar">
      <span class="cm-bar-who" v-if="min||!showStage"><span class="cm-live-dot" v-if="phase==='connected'" aria-hidden="true"></span><strong>{{other.name||'Call'}}</strong><span class="cm-bar-time">{{statusText}}</span></span>
      <template v-if="!ended">
        <button type="button" class="cm-ctl" :class="{'cm-ctl-on':!mic}" v-if="hasLocal" @click="toggleMic" :aria-pressed="!mic" :aria-label="mic?'Mute microphone':'Unmute microphone'" :title="mic?'Mute':'Unmute'"><span v-html="mic?icon.mic:icon.micOff"></span></button>
        <button type="button" class="cm-ctl" :class="{'cm-ctl-on':cam}" v-if="hasLocal&&video" @click="toggleCam" :aria-pressed="cam" :aria-label="cam?'Turn camera off':'Turn camera on'" :title="cam?'Camera off':'Camera on'"><span v-html="cam?icon.cam:icon.camOff"></span></button>
        <button type="button" class="cm-ctl" v-else-if="hasLocal&&!video&&(phase==='connected'||phase==='reconnecting')" @click="askVideo" :disabled="upgradeWait||!uiState.hasCam" aria-label="Ask to switch to video" :title="uiState.hasCam?'Switch to video (asks '+first(other.name)+')':'No camera found'"><span v-html="icon.cam"></span></button>
        <button type="button" class="cm-ctl" v-if="hasLocal&&canPick&&!min" @click="openDevices" :aria-expanded="devOpen" aria-label="Choose microphone and camera" title="Microphone and camera"><span v-html="icon.gear"></span></button>
        <button type="button" class="cm-ctl" v-if="video&&!min" @click="toggleFull" :aria-pressed="full" :aria-label="full?'Leave full screen':'Full screen'" :title="full?'Leave full screen (Esc)':'Full screen'"><span v-html="full?icon.unfull:icon.full"></span></button>
        <button type="button" class="cm-ctl" v-if="!full" @click="toggleMin" :aria-label="min?'Show the call':'Minimise the call'" :title="min?'Show':'Minimise'"><span v-html="min?icon.max:icon.min"></span></button>
        <button type="button" class="cm-pill cm-decline cm-end" @click="hangUp" :aria-label="phase==='outgoing'||phase==='starting'?'Cancel the call':'End the call'"><span v-html="icon.end"></span><span>{{phase==='outgoing'||phase==='starting'?'Cancel':'End'}}</span></button>
      </template>
      <button type="button" class="cm-ctl cm-close" v-else @click="reset" aria-label="Close">Close</button>
    </div>
  </section>
  <audio ref="remoteAudio" autoplay></audio>
</div>`;

const component = {
  props: {me:Object, msg:Object, csrf:String},
  emits: ['toast', 'fail'],
  template: TEMPLATE,
  data: () => ({ phase:'idle', call:null, other:{id:0, name:''}, video:false, mic:true, cam:false, remoteMic:true, remoteCam:false, remoteVideoOn:false,
    min:false, connectedAt:0, now:Date.now(), outcome:'', tone:'', soundBlocked:false, upgradeAsk:null, upgradeWait:false, devOpen:false,
    devices:{mics:[], cams:[], mic:'', cam:''}, busy:false, hasLocal:false, full:false }),
  computed: {
    uiState(){ return ui(); },
    icon(){ return {mic:svg('mic'), micOff:svg('micOff'), cam:svg('cam'), camOff:svg('camOff'), gear:svg('gear'), min:svg('min'), max:svg('max'), end:svg('end'), full:svg('full'), unfull:svg('unfull')}; },
    ended(){ return this.phase === 'ended'; },
    showStage(){ return !this.min || this.phase === 'ended'; },
    seconds(){ return this.connectedAt ? Math.max(0, Math.floor((this.now - this.connectedAt) / 1000)) : 0; },
    canPick(){ return this.devices.mics.length > 1 || (this.video && this.devices.cams.length > 1); },
    statusText(){
      switch (this.phase) {
        case 'starting': return this.video ? 'Starting… allow the microphone and camera if the browser asks.' : 'Starting… allow the microphone if the browser asks.';
        case 'outgoing': return 'Calling…';
        case 'connecting': return 'Connecting…';
        case 'connected': return dur(this.seconds);
        case 'reconnecting': return 'Reconnecting…';
        case 'ended': return this.outcome;
      }
      return '';
    },
  },
  created(){
    this._pc = null; this._local = null; this._remote = null; this._own = false; this._polite = false; this._sigAfter = 0; this._chain = Promise.resolve();
    this._pcReady = Promise.resolve(null); this._pcOk = null; this._out = []; this._outBusy = false; this._ice = []; this._iceT = null; this._pendingIce = [];
    this._makingOffer = false; this._ignoreOffer = false; this._t = {}; this._ringI = null; this._fastUntil = 0; this._wantVideo = false; this._declined = new Set(); this._focusBack = null;
  },
  mounted(){
    const u = ui(); u.ready = true;
    if (this.me && +this.me.id > 0) window.wsChatPoll.identify(+this.me.id);
    this.checkSupport();
    /* one consumer of the page's shared poller: incoming calls (any page), and this tab's own call (state, set-up messages, heartbeat) */
    this._unpoll = window.wsChatPoll.register('calls', {
      calls: () => ui().available ? {id:this._own && this.call ? this.call.id : 0, after:this._sigAfter, tab:TAB} : null,
      callPhase: () => ({phase:this.pollPhase(), owned:this._own}),
      onData: d => this.onPoll(d),
      onError: e => this.onPollError(e),
    });
    this._unsub = window.wsChatPoll.subscribe(s => { if (s.calls && !s.leader) this.discover(s.calls); });   // other tabs: from the leader's poll
    this._hide = () => this.unload();
    window.addEventListener('pagehide', this._hide);
    /* an incoming call that arrived while this window was in the background takes the focus when the person comes back */
    this._winFocus = () => { if (this.phase !== 'incoming') return; const el = this.$refs.ringBox, a = document.activeElement; if (el && (!a || a === document.body)) el.focus({preventScroll:true}); };
    window.addEventListener('focus', this._winFocus);
    /* full screen left with Esc or by the browser: the button and the fallback class follow */
    this._fsChange = () => { if (!document.fullscreenElement && this.full && this._fsApi) { this.full = false; this._fsApi = false; this.$nextTick(() => this.attach()); } };
    document.addEventListener('fullscreenchange', this._fsChange);
    this._devs = () => this.enumerate();
    try { navigator.mediaDevices && navigator.mediaDevices.addEventListener && navigator.mediaDevices.addEventListener('devicechange', this._devs); } catch (e) {}
    window.wsCalls = {
      start: (id, kind, who) => this.start(id, kind, who),
      state: () => ({phase:this.phase, callId:this.call ? this.call.id : 0, conversationId:this.call ? this.call.conversationId : (this._conv || 0), kind:this.call ? this.call.kind : null,
        video:this.video, muted:!this.mic, camera:this.cam, minimized:this.min, seconds:this.seconds, other:{...this.other}, outcome:this.outcome}),
      show: () => { this.min = false; },
      endAll: why => this.endAll(why || 'logout'),
      available: () => !!ui().available,
      check: () => this.diagnose(),
    };
  },
  beforeUnmount(){
    if (this._unpoll) this._unpoll(); if (this._unsub) this._unsub();
    window.removeEventListener('pagehide', this._hide); window.removeEventListener('focus', this._winFocus); document.removeEventListener('fullscreenchange', this._fsChange); this.leaveFull();
    try { navigator.mediaDevices && navigator.mediaDevices.removeEventListener && navigator.mediaDevices.removeEventListener('devicechange', this._devs); } catch (e) {}
    this.unload();
    const u = ui(); u.ready = false; u.phase = 'idle'; u.conversationId = 0;
    if (window.wsCalls && window.wsCalls.start) window.wsCalls = null;
  },
  methods: {
    /* ------------------------------------------------------------ server */
    async api(action, {method = 'GET', params = {}, body = null, keepalive = false} = {}){
      const token = this.csrf || csrfMeta();
      const opts = {method, credentials:'same-origin', cache:'no-store', keepalive, headers:{Accept:'application/json', 'X-CSRF-Token':token}};
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:token, ...body}); }
      let res;
      try { res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, ...params} : {action}), opts); }
      catch (e) { const x = Error('Calls could not be reached. Check your connection.'); x.network = true; throw x; }
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE.'); e.status = res.status; throw e; }
      const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.message || 'Request failed.'); e.status = res.status; throw e; }
      return j.data;
    },
    /** What this browser / page can do, then what the server says (installed, switched on). */
    async checkSupport(){
      const u = ui();
      const local = !window.isSecureContext ? 'Calls need a secure connection (https://). Ask IT to open PGR-WORKSPACE over https.'
        : !(navigator.mediaDevices && navigator.mediaDevices.getUserMedia) ? 'This browser cannot use a microphone here. Use an up-to-date Chrome, Edge or Firefox.'
        : !window.RTCPeerConnection ? 'This browser cannot make calls. Use an up-to-date Chrome, Edge or Firefox.' : '';
      if (local) { u.available = false; u.reason = local; return; }
      this._localOk = true;
      this.enumerate();
      try { const d = await this.api('config'); u.available = !!d.available; u.reason = d.available ? '' : (d.message || 'Calls are not available.'); if (d.available) window.wsChatPoll.replan(); }
      catch (e) { u.available = false; u.reason = e.status === 401 || e.status === 419 ? 'Your PGR-WORKSPACE session has ended.' : (e.message || 'Calls are not available right now.'); }
    },
    /**
     * The "Check calls" list (Details): everything a call needs on this computer and on the server, in plain words.
     * The microphone and the camera are each opened for a moment and released (the browser may ask first). Rows:
     * {key, ok:true|false|null, text}; null = not checked / information.
     */
    async diagnose(){
      const rows = [], add = (key, ok, text) => rows.push({key, ok, text}), u = ui();
      const secure = !!window.isSecureContext;
      add('https', secure, secure ? 'Secure connection (https).' : 'This page is not on a secure connection. Browsers allow the microphone and camera only on https:// pages — ask IT to open PGR-WORKSPACE over https.');
      const gum = !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia), rtc = !!window.RTCPeerConnection;
      add('browser', gum && rtc, gum && rtc ? 'This browser can make calls.' : 'This browser cannot make calls here. Use an up-to-date Chrome, Edge or Firefox.');
      const pMic = policyAllows('microphone'), pCam = policyAllows('camera');
      if (!pMic || !pCam) add('policy', false, 'This page is not allowed to use the ' + (!pMic && !pCam ? 'microphone and camera' : !pMic ? 'microphone' : 'camera') + ' (a Permissions-Policy header from the web server, or a page that embeds PGR-WORKSPACE). Ask IT.');
      try { const d = await this.api('config'); add('server', !!d.available, d.available ? 'Calls are switched on' + (d.relay ? ', with a relay for calls across networks.' : ' (direct connections only: calls between networks need a TURN relay from IT).') : (d.message || 'Calls are switched off on the server.')); }
      catch (e) { add('server', false, e.message || 'The server could not be reached.'); }
      if (u.elsewhere) add('elsewhere', false, 'You are in a call in another tab or on another device. End it there first.');
      if ((this.phase !== 'idle' && this.phase !== 'ended') || u.elsewhere) { add('mic', null, 'A call is in progress, so the microphone and camera were not tested.'); return rows; }
      if (!secure || !gum) return rows;
      const tryOpen = async c => { const s = await navigator.mediaDevices.getUserMedia(c); const t = s.getTracks(); const label = t[0] ? t[0].label : ''; t.forEach(x => { try { x.stop(); } catch (e) {} }); return label; };
      try { const l = await tryOpen({audio:true}); add('mic', true, 'Microphone works' + (l ? ' (' + l + ').' : '.')); }
      catch (e) { add('mic', false, mediaError(e, false).text); }
      try { const l = await tryOpen({video:true}); add('cam', true, 'Camera works' + (l ? ' (' + l + ').' : '.')); }
      catch (e) { add('cam', false, camError(e)); }
      this.enumerate();
      return rows;
    },
    async enumerate(){
      try { if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return;
        const all = await navigator.mediaDevices.enumerateDevices(), mics = all.filter(d => d.kind === 'audioinput'), cams = all.filter(d => d.kind === 'videoinput');
        // Before the person allows a device, browsers may hide the list (it can come back empty although a microphone is
        // there): only a list with names (a permission was given) is trusted to say that a device is missing.
        const shown = all.some(d => d.label);
        const u = ui(); u.hasMic = !shown || mics.length > 0; u.hasCam = !shown || cams.length > 0;
        this.devices.mics = mics.filter(d => d.deviceId).map((d, i) => ({id:d.deviceId, label:d.label || 'Microphone ' + (i + 1)}));
        this.devices.cams = cams.filter(d => d.deviceId).map((d, i) => ({id:d.deviceId, label:d.label || 'Camera ' + (i + 1)}));
        const a = this._local && this._local.getAudioTracks()[0], v = this._local && this._local.getVideoTracks()[0];
        if (a && a.getSettings) this.devices.mic = a.getSettings().deviceId || this.devices.mic;
        if (v && v.getSettings) this.devices.cam = v.getSettings().deviceId || this.devices.cam;
      } catch (e) {}
    },
    /* ------------------------------------------------------------ the shared poll */
    pollPhase(){
      switch (this.phase) {
        case 'incoming': case 'outgoing': return 'ring';
        case 'connecting': case 'reconnecting': return 'setup';
        case 'connected': return Date.now() < this._fastUntil ? 'setup' : 'live';
      }
      return '';
    },
    fastFor(ms){ this._fastUntil = Math.max(this._fastUntil, Date.now() + ms); window.wsChatPoll.replan(); },
    setPhase(p){ this.phase = p; const u = ui(); u.phase = p; u.conversationId = this.call ? this.call.conversationId : (this._conv || 0); window.wsChatPoll.replan(); },
    onPoll(d){
      const c = d && d.calls; if (!c) return;
      const u = ui();
      if (this._localOk) { u.available = !!c.available; u.reason = c.available ? '' : (c.message || 'Calls are not available.'); }
      if (this._own && this.call && c.followed && c.followed.id === this.call.id) { this.follow(c.followed); (c.signals || []).forEach(s => this.queueSignal(s)); }
      this.discover(c);
    },
    onPollError(e){
      if ((e.status === 401 || e.status === 419) && this.phase !== 'idle' && this.phase !== 'ended') { this.cleanup(); this.finish('Your PGR-WORKSPACE session has ended, so the call ended.', 'warn'); }
    },
    /** Incoming calls and "answered on another tab" (from this tab's poll or the leader tab's). */
    discover(c){
      const a = c.active || null, u = ui();
      u.elsewhere = !!(a && a.elsewhere && !(this._own && this.call && this.call.id === a.id));
      if (this.phase === 'idle' || this.phase === 'ended') {
        if (a && a.role === 'callee' && a.state === 'ringing' && !this._declined.has(a.id)) this.ring(a);
        return;
      }
      if (this.phase !== 'incoming' || !this.call || this._own) return;
      if (!a || a.id !== this.call.id) { this.stopRing(); this.finish('Missed call from ' + this.other.name + '.', 'muted'); return; }
      if (a.state !== 'ringing') { this.stopRing(); this.finish('Answered on another tab or device.', 'muted'); return; }
      this.call = a;
    },
    /** The server's state of this tab's own call. */
    follow(f){
      if (!this.call || f.id !== this.call.id) return;
      this.call = f;
      if (f.state === 'ended') { this.cleanup(); this.finish(this.outcomeText(f), f.reason === 'completed' ? 'ok' : 'warn'); return; }
      if (this.phase === 'outgoing' && f.state !== 'ringing') { this.stopTone(); this.setPhase('connecting'); this.armSetup(); }
      this.upgradeAsk = f.upgrade || null;
      if (f.video && !this.video) { this.video = true; this.upgradeWait = false; clearTimeout(this._t.upgrade); if (this._wantVideo) { this._wantVideo = false; this.cameraOn(); } }
      else if (this.upgradeWait && !f.upgrade && !f.video) { this.upgradeWait = false; this._wantVideo = false; clearTimeout(this._t.upgrade); this.$emit('toast', first(this.other.name) + ' did not switch to video.'); }
      if (f.upgrade === 'other') this.fastFor(UPGRADE_MS);
    },
    outcomeText(c){
      const n = first(c.other ? c.other.name : this.other.name), mine = c.role === 'caller', s = c.seconds || 0;
      switch (c.reason) {
        case 'completed': return 'Call ended · ' + dur(s);
        case 'lost': return 'The connection was lost. The call ended after ' + dur(s) + '.';
        case 'declined': return mine ? n + ' declined the call.' : 'You declined the call.';
        case 'missed': return mine ? n + ' did not answer.' : 'Missed call from ' + n + '.';
        case 'cancelled': return mine ? 'Call cancelled.' : n + ' hung up.';
        case 'busy': return mine ? n + ' is in another call. Try again later.' : 'Missed call from ' + n + '.';
        case 'nomedia': return mine ? n + '’s microphone was not available, so the call could not start.' : 'Your microphone was not available, so the call could not start.';
        case 'removed': return 'The call ended: one of you can no longer use this chat.';
        default: return this.failText();
      }
    },
    failText(){ return 'The call could not connect. The two computers could not reach each other' + (this._relay ? '.' : ' directly; a TURN relay may be needed (ask IT, see app/calls_config.sample.php).'); },
    /* ------------------------------------------------------------ start / answer / end */
    async getMedia(video, fallbackToVoice){
      const audio = this.devices.mic ? {deviceId:{ideal:this.devices.mic}, echoCancellation:true, noiseSuppression:true} : {echoCancellation:true, noiseSuppression:true};
      const cam = video ? (this.devices.cam ? {deviceId:{ideal:this.devices.cam}, width:{ideal:640}, height:{ideal:360}} : {width:{ideal:640}, height:{ideal:360}}) : false;
      try { return await navigator.mediaDevices.getUserMedia({audio, video:cam}); }
      catch (e) {
        if (!video || !fallbackToVoice) throw e;
        // no camera (missing, in use, refused): voice only; when the microphone fails too, its own error is the one shown
        return await navigator.mediaDevices.getUserMedia({audio, video:false});
      }
    },
    async start(cid, kind, who){
      cid = +cid || 0; kind = kind === 'video' ? 'video' : 'voice';
      const why = window.wsCallWhy ? window.wsCallWhy({id:cid}, kind) : (ui().available ? '' : ui().reason);
      if (why) { this.$emit('toast', why); return false; }
      if (this.phase !== 'idle' && this.phase !== 'ended') { this.$emit('toast', 'You are already in a call. End it first.'); return false; }
      this.resetState(); this._conv = cid; this._focusBack = document.activeElement;
      if (who && +who.id > 0) this.other = {id:+who.id, name:String(who.name || '')};   // shown while the browser is asked for the microphone
      this.video = kind === 'video'; this.cam = this.video;
      this.setPhase('starting');
      let media = null;
      try { media = await this.getMedia(this.video, true); }
      catch (e) { if (this.phase === 'starting') { this.cleanup(); this.finish(mediaError(e, false).text, 'warn'); } return false; }
      // Cancelled (or signed out) while the browser asked for the microphone: nothing is placed, the device is released at once.
      if (this.phase !== 'starting') { media.getTracks().forEach(t => { try { t.stop(); } catch (e) {} }); return false; }
      if (this.video && !media.getVideoTracks().length) {   // a video call from a computer without a usable camera: a voice call
        kind = 'voice'; this.video = false; this.cam = false;
        this.$emit('toast', 'No camera is available on this computer, so this is a voice call.');
      }
      this._local = media; this.hasLocal = true;
      this.attach();
      const clientId = newId(); let d = null;
      for (let i = 0; i < 3 && !d; i++) {
        try { d = await this.api('invite', {method:'POST', body:{id:cid, kind, clientId, tab:TAB}}); }
        catch (e) { if (e.network && i < 2 && this.phase === 'starting') { await sleep(700 * (i + 1)); continue; } this.cleanup(); this.finish(e.message || 'The call could not be started.', 'warn'); if (e.status === 401 || e.status === 419) this.$emit('fail', e); return false; }
      }
      if (this.phase !== 'starting') { if (d.call && d.call.state !== 'ended') this.api('hangup', {method:'POST', body:{callId:d.call.id, reason:'hangup'}}).catch(() => {}); return false; }   // cancelled while it started
      if (d.incoming) { this.cleanup(); this.phase = 'idle'; ui().phase = 'idle'; this.ring(d.incoming); return false; }
      this.call = d.call; this.other = d.call.other;
      if (d.call.state === 'ended') { this.cleanup(); this.finish(this.outcomeText(d.call), 'warn'); window.wsChatPoll.notify(); return false; }
      this._own = true; this._polite = false; this._sigAfter = 0; this._relay = !!(d.ice && d.ice.relay);
      this.setPhase('outgoing'); this.ringback();
      this.createPeer(d.ice); this.attachLocal();
      this.enumerate();
      return true;
    },
    ring(a){
      if (this.phase !== 'idle' && this.phase !== 'ended') return;
      this.resetState(); this.call = a; this.other = a.other; this.video = !!a.video;
      this._focusBack = document.activeElement;
      this.setPhase('incoming'); this.startRing();
      this.$nextTick(() => { const el = this.$refs.ringBox; if (el && el.focus) el.focus({preventScroll:true}); });
    },
    async accept(){
      const c = this.call; if (!c || this.busy || this.phase !== 'incoming') return;
      this.busy = true; this.stopRing();
      let d;
      try { d = await this.api('accept', {method:'POST', body:{callId:c.id, tab:TAB}}); }
      catch (e) { this.busy = false; this.cleanup(); this.finish(e.message || 'The call could not be answered.', 'muted'); return; }
      this._own = true; this._polite = true; this.call = d.call; this.other = d.call.other; this.video = !!d.call.video; this._relay = !!(d.ice && d.ice.relay);
      this._pcReady = new Promise(r => { this._pcOk = r; });
      (d.signals || []).forEach(s => this.queueSignal(s));            // the caller's offer and candidates, processed once the connection exists
      this.setPhase('connecting'); this.armSetup();
      try { this._local = await this.getMedia(this.video, true); this.hasLocal = true; }
      catch (e) { const m = mediaError(e, false); this.busy = false; await this.end('nomedia', m.text); return; }
      if (this.video && !this._local.getVideoTracks().length) this.$emit('toast', 'Your camera is not available. The call goes on with voice only.');
      if (!this.call || this.phase === 'ended' || this.phase === 'idle') { this.cleanup(); this.busy = false; return; }
      this.cam = this._local.getVideoTracks().length > 0; this.remoteCam = this.video && c.kind === 'video';
      this.createPeer(d.ice); this.attach(); this.busy = false; this.enumerate();
      window.wsChatPoll.notify();
    },
    async decline(){
      const c = this.call; if (!c || this.busy) return;
      this.busy = true; this._declined.add(c.id); this.stopRing();
      try { await this.api('decline', {method:'POST', body:{callId:c.id}}); } catch (e) { if (e.status !== 409 && e.status !== 404) this.$emit('toast', e.message); }
      this.busy = false; this.cleanup(); this.finish('You declined the call.', 'muted'); window.wsChatPoll.notify();
    },
    hangUp(){ return this.end('hangup'); },
    /** Ends this tab's call (or a call that is starting): tells the server, stops every track, closes the connection. */
    async end(reason, text){
      const c = this.call, own = this._own, from = this.phase;
      this.cleanup();
      if (from === 'starting') { this.finish(text || 'Call cancelled.', 'muted'); return; }
      let out = null;
      if (c && own && c.state !== 'ended') { try { out = (await this.api('hangup', {method:'POST', body:{callId:c.id, tab:TAB, reason}})).call; } catch (e) { out = null; } }
      this.finish(text || (out ? this.outcomeText(out) : 'Call ended.'), reason === 'hangup' ? 'ok' : 'warn');
      window.wsChatPoll.notify();
    },
    async endAll(why){
      const c = this.call;
      if (c && this._own && this.phase !== 'ended') {
        this.cleanup();
        try { await this.api('hangup', {method:'POST', keepalive:true, body:{callId:c.id, tab:TAB, reason:why === 'logout' ? 'logout' : 'hangup'}}); } catch (e) {}
      } else if (c && this.phase === 'incoming') {                // ringing here: the caller is told at once (not after 30 s)
        this.stopRing(); this.cleanup();
        try { await this.api('decline', {method:'POST', keepalive:true, body:{callId:c.id}}); } catch (e) {}
      } else { this.stopRing(); this.cleanup(); }
      this.reset();
    },
    /* the page is going away (refresh, close, sign-out link): the call ends at once on the other side (beacon with the page token) */
    unload(){
      const c = this.call;
      if (c && this._own && this.phase !== 'ended' && this.phase !== 'idle') {
        try { navigator.sendBeacon(API, new URLSearchParams({action:'hangup', callId:String(c.id), tab:TAB, reason:'unload', csrf:this.csrf || csrfMeta()})); } catch (e) {}
      }
      this.cleanup();
    },
    finish(text, tone){
      this.stopRing(); this.stopTone();
      this._own = false; this.outcome = text || ''; this.tone = tone || ''; this.upgradeAsk = null; this.upgradeWait = false; this.devOpen = false; this.min = false; this.leaveFull();
      this.setPhase('ended');
      clearTimeout(this._t.ended); this._t.ended = setTimeout(() => { if (this.phase === 'ended') this.reset(); }, ENDED_MS);
    },
    reset(){
      clearTimeout(this._t.ended); this.cleanup();
      const back = this._focusBack; this._focusBack = null;
      this.call = null; this._conv = 0; this.outcome = ''; this.setPhase('idle');
      if (back && back.focus && document.contains(back)) { try { back.focus({preventScroll:true}); } catch (e) {} }
    },
    resetState(){
      clearTimeout(this._t.ended); this.cleanup();
      Object.assign(this, {call:null, other:{id:0, name:''}, video:false, mic:true, cam:false, remoteMic:true, remoteCam:false, remoteVideoOn:false, min:false, connectedAt:0,
        outcome:'', tone:'', soundBlocked:false, upgradeAsk:null, upgradeWait:false, devOpen:false, busy:false, hasLocal:false}); this.leaveFull();
      this._own = false; this._sigAfter = 0; this._relay = false; this._wantVideo = false; this._fastUntil = 0;
    },
    /** Stops every local track, closes the connection and every timer (safe to call twice). */
    cleanup(){
      Object.keys(this._t).forEach(k => { if (k !== 'ended') { clearTimeout(this._t[k]); clearInterval(this._t[k]); delete this._t[k]; } });
      this.stopRing(); this.stopTone();
      clearTimeout(this._iceT); this._iceT = null; this._ice = []; this._out = []; this._pendingIce = [];
      if (this._local) { this._local.getTracks().forEach(t => { try { t.stop(); } catch (e) {} }); this._local = null; }
      if (this._pc) { const pc = this._pc; this._pc = null; pc.onicecandidate = pc.ontrack = pc.onnegotiationneeded = pc.onconnectionstatechange = pc.oniceconnectionstatechange = null; try { pc.close(); } catch (e) {} }
      if (this._remote) { this._remote.getTracks().forEach(t => { try { t.stop(); } catch (e) {} }); this._remote = null; }
      if (this._pcOk) { this._pcOk(null); this._pcOk = null; } this._pcReady = Promise.resolve(null);
      this.hasLocal = false; this.cam = false; this.remoteVideoOn = false;
      ['remoteAudio', 'remoteVideo', 'localVideo'].forEach(r => { const el = this.$refs[r]; if (el) { try { el.srcObject = null; } catch (e) {} } });
    },
    /* ------------------------------------------------------------ the connection (perfect negotiation: the callee is "polite") */
    createPeer(ice){
      const pc = new RTCPeerConnection({iceServers:(ice && ice.iceServers) || [], iceTransportPolicy:(ice && ice.iceTransportPolicy) || 'all'});
      this._pc = pc; this._remote = new MediaStream();
      pc.onicecandidate = e => this.queueIce(e.candidate ? e.candidate.toJSON() : null);
      pc.ontrack = e => {
        if (this._remote && !this._remote.getTracks().includes(e.track)) this._remote.addTrack(e.track);
        e.track.onunmute = e.track.onmute = e.track.onended = () => this.updateRemoteVideo();
        this.updateRemoteVideo(); this.attach();
      };
      pc.onnegotiationneeded = async () => {
        if (this._pc !== pc) return;
        try { this._makingOffer = true; await pc.setLocalDescription(); if (pc.localDescription && pc.localDescription.type === 'offer') this.send('offer', {type:'offer', sdp:pc.localDescription.sdp}); }
        catch (e) { console.warn('PGR call: offer', e && e.name); } finally { this._makingOffer = false; }
      };
      pc.onconnectionstatechange = pc.oniceconnectionstatechange = () => this.onConn(pc);
      if (this._pcOk) { this._pcOk(pc); this._pcOk = null; } else this._pcReady = Promise.resolve(pc);
      return pc;
    },
    attachLocal(){ const pc = this._pc; if (!pc || !this._local || this._attached === pc) return; this._attached = pc; this._local.getTracks().forEach(t => pc.addTrack(t, this._local)); },
    queueSignal(s){
      if (!s || !(+s.id > this._sigAfter)) return;
      this._sigAfter = +s.id;
      this._chain = this._chain.then(() => this.onSignal(s)).catch(e => console.warn('PGR call: signal', e && e.name));
    },
    async onSignal(s){
      const pc = await this._pcReady; if (!pc || pc !== this._pc) return;
      if (s.kind === 'offer' || s.kind === 'answer') {
        const desc = s.payload || {};
        const collision = desc.type === 'offer' && (this._makingOffer || pc.signalingState !== 'stable');
        this._ignoreOffer = !this._polite && collision;
        if (this._ignoreOffer) return;
        await pc.setRemoteDescription(desc);
        for (const c of this._pendingIce.splice(0)) { try { await pc.addIceCandidate(c || undefined); } catch (e) {} }
        if (desc.type === 'offer') { this.attachLocal(); await pc.setLocalDescription(); this.send('answer', {type:'answer', sdp:pc.localDescription.sdp}); }
      } else if (s.kind === 'ice') {
        for (const c of (Array.isArray(s.payload) ? s.payload : [])) {
          if (!pc.remoteDescription) { this._pendingIce.push(c); continue; }
          try { await pc.addIceCandidate(c || undefined); } catch (e) { if (!this._ignoreOffer && c) console.warn('PGR call: a network candidate was refused'); }
        }
      } else if (s.kind === 'media') { this.remoteMic = !!(s.payload && s.payload.mic); this.remoteCam = !!(s.payload && s.payload.cam); this.updateRemoteVideo(); }
    },
    /* outgoing set-up messages: one at a time, in order (an answer always reaches the server before its candidates) */
    send(kind, payload){ this._out.push({kind, payload}); this.pump(); },
    async pump(){
      if (this._outBusy) return; this._outBusy = true;
      try {
        let tries = 0;
        while (this._out.length && this.call && this._own) {
          const m = this._out[0];
          try { await this.api('signal', {method:'POST', body:{callId:this.call.id, tab:TAB, kind:m.kind, payload:m.payload}}); this._out.shift(); tries = 0; }
          catch (e) { if (e.network && tries < 8) { tries++; await sleep(Math.min(4000, 500 * tries)); continue; } this._out.shift(); if (e.status === 409) window.wsChatPoll.refresh(); }
        }
      } finally { this._outBusy = false; }
    },
    queueIce(c){ this._ice.push(c); if (c === null) { this.flushIce(); return; } if (!this._iceT) this._iceT = setTimeout(() => this.flushIce(), ICE_BATCH_MS); },
    flushIce(){ clearTimeout(this._iceT); this._iceT = null; while (this._ice.length) this.send('ice', this._ice.splice(0, 30)); },
    sendMedia(){ if (this._own && this._pc) this.send('media', {mic:this.mic, cam:this.cam}); },
    onConn(pc){
      if (pc !== this._pc) return;
      const s = pc.connectionState || pc.iceConnectionState;
      if (s === 'connected' || s === 'completed') {
        clearTimeout(this._t.setup); clearTimeout(this._t.lost); clearTimeout(this._t.restart); delete this._t.lost; delete this._t.restart;
        if (this.phase !== 'connected') {
          const firstTime = !this.connectedAt;
          this.setPhase('connected');
          if (firstTime) { this.connectedAt = Date.now(); this.now = Date.now(); this._t.tick = setInterval(() => { this.now = Date.now(); }, 1000); this.reported(); this.sendMedia(); this.playAudio(); }
        }
      } else if (s === 'disconnected' || (s === 'failed' && this.connectedAt)) {
        if (this.phase === 'connected' || this.phase === 'reconnecting') {
          this.setPhase('reconnecting');
          if (!this._t.lost) this._t.lost = setTimeout(() => { if (this.phase === 'reconnecting') this.end('lost', 'The connection was lost and could not be restored.'); }, RECONNECT_MS);
          if (s === 'failed') this.restartIce(); else if (!this._t.restart) this._t.restart = setTimeout(() => { if (this.phase === 'reconnecting') this.restartIce(); }, RESTART_MS);
        }
      } else if (s === 'failed') this.end('failed', this.failText());
    },
    async reported(){ for (let i = 0; i < 3; i++) { try { await this.api('connected', {method:'POST', body:{callId:this.call.id, tab:TAB}}); return; } catch (e) { if (!e.network) return; await sleep(1000); } } },
    /* brief network loss: new ICE (fresh TURN credentials when a relay is configured), within RECONNECT_MS */
    async restartIce(){
      const pc = this._pc; if (!pc || !this.call) return;
      this.fastFor(10000);
      try { const d = await this.api('ice', {params:{callId:this.call.id, tab:TAB}}); if (d.ice && pc === this._pc) pc.setConfiguration({iceServers:d.ice.iceServers || [], iceTransportPolicy:d.ice.iceTransportPolicy || 'all'}); } catch (e) {}
      try { if (pc === this._pc && pc.restartIce) pc.restartIce(); } catch (e) {}
    },
    armSetup(){ clearTimeout(this._t.setup); this._t.setup = setTimeout(() => { if (this.phase === 'connecting') this.end('failed', this.failText()); }, SETUP_MS); },
    /* ------------------------------------------------------------ media controls (each person controls only their own) */
    toggleMic(){ this.mic = !this.mic; if (this._local) this._local.getAudioTracks().forEach(t => { t.enabled = this.mic; }); this.sendMedia(); },
    toggleCam(){ if (!this.video) return this.askVideo(); return this.cam ? this.cameraOff() : this.cameraOn(); },
    videoTransceiver(){ const pc = this._pc; return pc ? pc.getTransceivers().find(t => !t.stopped && t.receiver && t.receiver.track && t.receiver.track.kind === 'video') : null; },
    async cameraOn(){
      if (!this._local || !this._pc) return;
      try {
        const s = await navigator.mediaDevices.getUserMedia({video:this.devices.cam ? {deviceId:{ideal:this.devices.cam}, width:{ideal:640}, height:{ideal:360}} : {width:{ideal:640}, height:{ideal:360}}});
        const t = s.getVideoTracks()[0]; if (!this._local || !this._pc) { t.stop(); return; }
        this._local.getVideoTracks().forEach(x => { x.stop(); this._local.removeTrack(x); });
        this._local.addTrack(t);
        const tr = this.videoTransceiver();
        if (tr) { if (tr.direction === 'recvonly' || tr.direction === 'inactive') tr.direction = 'sendrecv'; await tr.sender.replaceTrack(t); }
        else this._pc.addTrack(t, this._local);
        this.cam = true; this.attach(); this.sendMedia(); this.fastFor(8000); this.enumerate();
      } catch (e) { this.$emit('toast', mediaError(e, true).text); }
    },
    async cameraOff(){
      if (!this._local) return;
      this._local.getVideoTracks().forEach(t => { t.stop(); this._local.removeTrack(t); });
      const tr = this.videoTransceiver(); if (tr && tr.sender.track) { try { await tr.sender.replaceTrack(null); } catch (e) {} }
      this.cam = false; this.attach(); this.sendMedia();
    },
    async pickMic(id){
      if (!this._local || !id) return; this.devices.mic = id;
      try { const s = await navigator.mediaDevices.getUserMedia({audio:{deviceId:{exact:id}, echoCancellation:true, noiseSuppression:true}}); const t = s.getAudioTracks()[0]; t.enabled = this.mic;
        const old = this._local.getAudioTracks(); const snd = this._pc && this._pc.getSenders().find(x => x.track && x.track.kind === 'audio');
        if (snd) await snd.replaceTrack(t); old.forEach(x => { x.stop(); this._local.removeTrack(x); }); this._local.addTrack(t); }
      catch (e) { this.$emit('toast', mediaError(e, false).text); }
    },
    async pickCam(id){ if (!id) return; this.devices.cam = id; if (this.cam) await this.cameraOn(); },
    openDevices(){ this.devOpen = !this.devOpen; if (this.devOpen) this.enumerate(); },
    toggleMin(){ this.min = !this.min; this.devOpen = false; this.$nextTick(() => this.attach()); },
    /* full screen for a video call: the Fullscreen API when the browser has it (Esc leaves), else a window-filling panel */
    async toggleFull(){
      if (this.full) { this.leaveFull(); return; }
      const el = this.$refs.win; this.min = false; this.devOpen = false;
      this._fsApi = false;
      if (el && el.requestFullscreen) { try { await el.requestFullscreen({navigationUI:'hide'}); this._fsApi = true; } catch (e) { this._fsApi = false; } }
      this.full = true; this.$nextTick(() => this.attach());
    },
    leaveFull(){ if (!this.full) return; this.full = false; if (this._fsApi && document.fullscreenElement && document.exitFullscreen) { try { const p = document.exitFullscreen(); if (p && p.catch) p.catch(() => {}); } catch (e) {} } this._fsApi = false; this.$nextTick(() => this.attach()); },
    /* voice → video: ask; the other person allows or not (server state "upgrade") */
    async askVideo(){
      if (!this.call || this.upgradeWait) return;
      if (!ui().hasCam) { this.$emit('toast', 'No camera was found on this computer.'); return; }
      try { const d = await this.api('upgrade', {method:'POST', body:{callId:this.call.id, tab:TAB, on:true}}); this.upgradeWait = true; this._wantVideo = true; this.follow(d.call);
        clearTimeout(this._t.upgrade); this._t.upgrade = setTimeout(() => { if (this.upgradeWait && !this.video) this.cancelAsk(); }, UPGRADE_MS); this.fastFor(UPGRADE_MS); }
      catch (e) { this.$emit('toast', e.message); }
    },
    async cancelAsk(){ if (!this.call) return; this.upgradeWait = false; this._wantVideo = false; clearTimeout(this._t.upgrade); try { await this.api('upgrade', {method:'POST', body:{callId:this.call.id, tab:TAB, on:false}}); } catch (e) {} },
    async answerVideo(ok){ if (!this.call) return; try { const d = await this.api('upgrade_answer', {method:'POST', body:{callId:this.call.id, tab:TAB, accept:ok}}); this.follow(d.call); } catch (e) { this.$emit('toast', e.message); } },
    /* ------------------------------------------------------------ screen */
    attach(){
      this.$nextTick(() => {
        const set = (r, s) => { const el = this.$refs[r]; if (el && el.srcObject !== s) { try { el.srcObject = s; } catch (e) {} } };
        set('localVideo', this.cam && this._local ? this._local : null);
        set('remoteVideo', this._remote && this._remote.getVideoTracks().length ? this._remote : null);
        set('remoteAudio', this._remote || null);
        this.playAudio();
      });
    },
    playAudio(){ const el = this.$refs.remoteAudio; if (!el || !el.srcObject) return; const p = el.play(); if (p && p.catch) p.catch(() => { if (this.phase !== 'ended') this.soundBlocked = true; }); },
    updateRemoteVideo(){ const v = this._remote ? this._remote.getVideoTracks().filter(t => t.readyState === 'live' && !t.muted) : []; this.remoteVideoOn = v.length > 0 && this.remoteCam; this.attach(); },
    ini(n){ return String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
    first(n){ return first(n); },
    photoOk(id){ return !!(id && this.msg && this.msg.photos && this.msg.photos[id]); },
    photo(id){ return 'photo.php?u=' + encodeURIComponent(id) + '&v=' + encodeURIComponent(((this.msg && this.msg.photos) || {})[id] || 0); },
    /* ------------------------------------------------------------ tones (WebAudio, made here: no sound files) */
    audio(){ const AC = window.AudioContext || window.webkitAudioContext; if (!AC) return null; try { return window.__ogAudio || (window.__ogAudio = new AC()); } catch (e) { return null; } },
    beep(ctx, f, at, len, g){ const o = ctx.createOscillator(), v = ctx.createGain(); o.type = 'sine'; o.frequency.value = f;
      v.gain.setValueAtTime(.0001, at); v.gain.exponentialRampToValueAtTime(g, at + .03); v.gain.setValueAtTime(g, at + len - .06); v.gain.exponentialRampToValueAtTime(.0001, at + len);
      o.connect(v).connect(ctx.destination); o.start(at); o.stop(at + len + .05); },
    pattern(kind){
      const ctx = this.audio(); if (!ctx || ctx.state !== 'running') return false;
      const play = () => { const t = ctx.currentTime + .02;
        if (kind === 'in') { this.beep(ctx, 784, t, .28, .16); this.beep(ctx, 659, t + .32, .28, .16); this.beep(ctx, 784, t + 1.1, .28, .16); this.beep(ctx, 659, t + 1.42, .28, .16); }
        else this.beep(ctx, 440, t, .9, .05); };
      play(); clearInterval(this._ringI); this._ringI = setInterval(play, kind === 'in' ? 3200 : 3500); return true;
    },
    startRing(){
      const ctx = this.audio(); if (!ctx) return;
      if (ctx.state === 'running') { this.pattern('in'); return; }
      try { const p = ctx.resume(); if (p && p.then) p.then(() => { if (this.phase === 'incoming' && ctx.state === 'running') { this.soundBlocked = false; this.pattern('in'); } }).catch(() => {}); } catch (e) {}
      this._t.blocked = setTimeout(() => { if (this.phase === 'incoming' && ctx.state !== 'running') this.soundBlocked = true; }, 500);
    },
    ringback(){ const ctx = this.audio(); if (ctx && ctx.state !== 'running') { try { ctx.resume(); } catch (e) {} } setTimeout(() => { if (this.phase === 'outgoing') this.pattern('out'); }, 60); },
    stopRing(){ clearInterval(this._ringI); this._ringI = null; },
    stopTone(){ clearInterval(this._ringI); this._ringI = null; },
    async enableSound(){ const ctx = this.audio(); try { if (ctx) await ctx.resume(); } catch (e) {} this.soundBlocked = false; if (this.phase === 'incoming') this.pattern('in'); this.playAudio(); },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-call-manager', component));
})();
