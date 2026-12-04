/*
 * PGR-WORKSPACE v4.12.0 - Meetings screen (meet.php): lobby, pre-join check, and the room (a WebRTC mesh of up to 20 people; video quality is lowered as the room fills, v4.12.1).
 * Video and audio go directly between browsers; the server (meet_api.php) only relays the short connection set-up messages and the chat.
 * Names and chat text are only ever put on the page with textContent (never as HTML).
 * Rule that avoids two people offering to each other: whoever joins LATER sends the offers, to everybody listed when they joined.
 */
(function () {
'use strict';
const API = 'meet_api.php';
const root = document.getElementById('mt-app');
const csrf = () => (document.querySelector('meta[name="og-csrf"]') || {}).content || '';
const sleep = ms => new Promise(r => setTimeout(r, ms));
const SVGNS = 'http://www.w3.org/2000/svg';
const ICONS = {
  mic:'<path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/>',
  micoff:'<path d="M3 3l18 18"/><path d="M9 9v3a3 3 0 0 0 5.1 2.1M15 9.3V6a3 3 0 0 0-5.7-1.3"/><path d="M19 11a7 7 0 0 1-1.1 3.8M5 11a7 7 0 0 0 11 5.7M12 18v3"/>',
  cam:'<rect x="3" y="6" width="13" height="12" rx="2"/><path d="M16 10l5-3v10l-5-3z"/>',
  camoff:'<path d="M3 3l18 18"/><path d="M16 11v-1l5-3v10M7 6h7a2 2 0 0 1 2 2v5M3 8v8a2 2 0 0 0 2 2h9"/>',
  screen:'<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
  chat:'<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/>',
  users:'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.6a3.5 3.5 0 0 1 0 6.8M21.5 20a6.5 6.5 0 0 0-4-6"/>',
  phone:'<path d="M3 15c5-5 13-5 18 0l-2.5 2.5-3-1.5v-2.5a11 11 0 0 0-7 0V16l-3 1.5z"/>',
  lock:'<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
  unlock:'<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 7.5-2"/>',
  copy:'<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
  back:'<path d="M15 5l-7 7 7 7"/>'
};
function icon(n) { const s = document.createElementNS(SVGNS, 'svg'); s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('class', 'mt-ic'); s.setAttribute('aria-hidden', 'true'); s.innerHTML = ICONS[n] || ''; return s; }
function h(tag, attrs, ...kids) {
  const e = document.createElement(tag);
  for (const k in (attrs || {})) {
    const v = attrs[k];
    if (v == null || v === false) continue;
    if (k === 'class') e.className = v; else if (k.startsWith('on')) e.addEventListener(k.slice(2), v); else if (k === 'text') e.textContent = v; else e.setAttribute(k, v === true ? '' : v);
  }
  for (const c of kids.flat()) { if (c == null || c === false) continue; e.append(c.nodeType ? c : document.createTextNode(String(c))); }
  return e;
}
async function api(body, opt) {
  const r = await fetch(API, {method:'POST', credentials:'same-origin', keepalive:!!(opt && opt.keepalive),
    headers:{'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-Token':csrf()}, body:JSON.stringify(Object.assign({}, body, {csrf:csrf()}))});
  let j = null; try { j = await r.json(); } catch (e) { /* not JSON */ }
  if (!r.ok || !j || !j.success) { const err = new Error((j && j.message) || 'The server could not be reached.'); err.status = r.status; throw err; }
  return j.data;
}
async function apiGet() {
  const r = await fetch(API, {credentials:'same-origin', headers:{'Accept':'application/json'}});
  let j = null; try { j = await r.json(); } catch (e) { /* not JSON */ }
  if (!r.ok || !j || !j.success) { const err = new Error((j && j.message) || 'The server could not be reached.'); err.status = r.status; throw err; }
  return j.data;
}
const linkFor = code => new URL('meet.php?c=' + encodeURIComponent(code), location.href).href;
function toast(text) {
  const t = h('div', {class:'mt-toast', role:'status', text}); document.body.append(t); setTimeout(() => t.remove(), 3500);
}
async function copy(text, ok) {
  try { await navigator.clipboard.writeText(text); toast(ok || 'Copied.'); }
  catch (e) { window.prompt('Copy this:', text); }
}
function show(node, cls) { document.body.className = cls; root.replaceChildren(node); }
const initial = n => (String(n || '?').trim().charAt(0) || '?').toUpperCase();

/* ======================================================================= camera and microphone */
async function getMedia() {
  const out = {mic:null, cam:null, problem:''};
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    out.problem = window.isSecureContext ? 'This browser cannot use a camera or microphone.' : 'The camera and microphone need a secure (https) page.'; return out;
  }
  const attempt = async c => { try { return await navigator.mediaDevices.getUserMedia(c); } catch (e) { out.err = e; return null; } };
  let s = await attempt({audio:{echoCancellation:true, noiseSuppression:true, autoGainControl:true}, video:{width:{ideal:640}, height:{ideal:360}, frameRate:{ideal:24, max:30}, facingMode:'user'}});
  if (!s) {
    if (out.err && out.err.name === 'NotAllowedError') s = new MediaStream();
    else { const a = await attempt({audio:true}), v = await attempt({video:{width:{ideal:640}, height:{ideal:360}}}); s = new MediaStream([].concat(a ? a.getAudioTracks() : [], v ? v.getVideoTracks() : [])); }
  }
  out.mic = s.getAudioTracks()[0] || null; out.cam = s.getVideoTracks()[0] || null;
  if (!out.mic || !out.cam) {
    const n = out.err && out.err.name;
    out.problem = n === 'NotAllowedError' ? 'Your browser blocked the camera and microphone. Click the lock icon next to the address, allow them, then reload this page.'
      : n === 'NotFoundError' || (!out.mic && !out.cam) ? 'No camera or microphone was found. You can still join and listen.'
      : !out.cam ? 'No camera was found. You can still join with your microphone.' : 'No microphone was found. You can still join with your camera.';
  }
  return out;
}
function stopMedia(m) { if (!m) return; for (const t of [m.mic, m.cam, m.screen]) if (t) try { t.stop(); } catch (e) { /* already stopped */ } }

/* ======================================================================= lobby */
async function lobby(err) {
  let info = {meetings:[], max:20, relay:false, stun:false};
  try { info = await apiGet(); } catch (e) { err = err || e.message; }
  const title = h('input', {id:'mt-title', maxlength:'120', placeholder:'For example: Budget review', autocomplete:'off'});
  const code = h('input', {id:'mt-code', maxlength:'20', placeholder:'ABCD-EFGH-JKMN', autocomplete:'off', spellcheck:'false', class:'mt-code'});
  const msg = h('div');
  const bad = t => msg.replaceChildren(h('p', {class:'mt-err', role:'alert', text:t}));
  if (err) bad(err);
  const startBtn = h('button', {class:'mt-btn primary', type:'button'}, 'Start a meeting');
  startBtn.addEventListener('click', async () => {
    startBtn.disabled = true;
    try { const r = await api({a:'create', title:title.value.trim()}); prejoin(r.code); }
    catch (e) { bad(e.message); startBtn.disabled = false; }
  });
  const joinBtn = h('button', {class:'mt-btn primary', type:'button'}, 'Join');
  const doJoin = () => { const c = code.value.trim(); if (!c) { bad('Enter the meeting code.'); return; } prejoin(c); };
  joinBtn.addEventListener('click', doJoin);
  code.addEventListener('keydown', e => { if (e.key === 'Enter') doJoin(); });
  title.addEventListener('keydown', e => { if (e.key === 'Enter') startBtn.click(); });
  const mine = info.meetings.length ? h('ul', {class:'mt-list'}, info.meetings.map(m => h('li', null,
    h('div', {class:'mt-grow'}, h('div', {class:'mt-t', text:m.title}), h('div', {class:'mt-s'}, h('span', {class:'mt-code', text:m.code}), ' - ', m.live ? m.live + ' in the room now' : 'empty')),
    h('button', {class:'mt-btn', type:'button', onclick:() => prejoin(m.code)}, 'Join'),
    h('button', {class:'mt-btn', type:'button', 'aria-label':'Copy the link of ' + m.title, onclick:() => copy(linkFor(m.code), 'Link copied.')}, icon('copy'))))) : h('p', {text:'You have no open meetings.'});
  const node = h('main', {class:'mt-lobby'},
    h('div', {class:'mt-top'}, h('a', {href:'./'}, icon('back'), 'PGR-WORKSPACE'), h('h1', {text:'Meetings'})),
    msg,
    h('div', {class:'mt-cols'},
      h('section', {class:'mt-card'}, h('h2', {text:'Start a meeting'}), h('p', {text:'You get a code and a link to send to colleagues. Up to ' + info.max + ' people can be in a room.'}),
        h('label', {class:'mt-field'}, h('span', {text:'Title (optional)'}), title), startBtn),
      h('section', {class:'mt-card'}, h('h2', {text:'Join with a code'}), h('p', {text:'Ask the host for the code or the link.'}),
        h('label', {class:'mt-field'}, h('span', {text:'Meeting code'}), code), joinBtn)),
    h('section', {class:'mt-card', style:'margin-top:16px'}, h('h2', {text:'Your open meetings'}), mine),
    !info.relay && !info.stun ? h('p', {class:'mt-note', text:'Meetings connect people whose computers can reach each other directly, such as inside the office network or over the VPN. From home or mobile data, IT needs to set up a relay server first.'}) : null);
  show(node, 'mt-lobby-page');
}

/* ======================================================================= before joining */
async function prejoin(rawCode, err) {
  const code = String(rawCode || '').trim();
  show(h('main', {class:'mt-lobby'}, h('div', {class:'mt-top'}, h('h1', {text:'Ready to join?'})), h('p', {class:'mt-note', role:'status', text:'Checking your camera and microphone. If your browser asks, choose Allow.'})), 'mt-lobby-page');
  // a permission question nobody answers must not freeze this page: after 10 seconds go on without camera and microphone
  let late = false;
  const pending = getMedia();
  const media = await Promise.race([pending, new Promise(r => setTimeout(() => r(null), 10000))]) || (late = true, {mic:null, cam:null, problem:'Your browser is still waiting for you to allow the camera and microphone. You can join now and listen, or allow them and reload this page.'});
  if (late) pending.then(stopMedia, () => {});
  const vid = h('video', {autoplay:true, playsinline:true, muted:true}); vid.muted = true;
  const ph = h('div', {class:'mt-ph', text:media.cam ? '' : 'Camera is off'});
  if (media.cam) vid.srcObject = new MediaStream([media.cam]);
  const msg = h('div');
  const bad = t => msg.replaceChildren(h('p', {class:'mt-err', role:'alert', text:t}));
  if (err) bad(err); else if (media.problem) msg.replaceChildren(h('p', {class:'mt-note', text:media.problem}));
  const micB = h('button', {class:'mt-btn', type:'button', disabled:!media.mic}), camB = h('button', {class:'mt-btn', type:'button', disabled:!media.cam});
  const paint = () => {
    micB.replaceChildren(icon(media.mic && media.mic.enabled ? 'mic' : 'micoff'), media.mic && media.mic.enabled ? 'Microphone on' : 'Microphone off');
    camB.replaceChildren(icon(media.cam && media.cam.enabled ? 'cam' : 'camoff'), media.cam && media.cam.enabled ? 'Camera on' : 'Camera off');
    ph.textContent = media.cam && media.cam.enabled ? '' : 'Camera is off'; vid.style.visibility = media.cam && media.cam.enabled ? 'visible' : 'hidden';
  };
  micB.addEventListener('click', () => { media.mic.enabled = !media.mic.enabled; paint(); });
  camB.addEventListener('click', () => { media.cam.enabled = !media.cam.enabled; paint(); });
  paint();
  const joinB = h('button', {class:'mt-btn primary', type:'button'}, 'Join now');
  joinB.addEventListener('click', async () => {
    joinB.disabled = true;
    try { const data = await api({a:'join', code}); room(data, media); }
    catch (e) { bad(e.message); joinB.disabled = false; }
  });
  const back = h('button', {class:'mt-btn', type:'button'}, 'Back');
  back.addEventListener('click', () => { stopMedia(media); lobby(); });
  const node = h('main', {class:'mt-lobby'},
    h('div', {class:'mt-top'}, h('a', {href:'./'}, icon('back'), 'PGR-WORKSPACE'), h('h1', {text:'Ready to join?'})),
    msg,
    h('div', {class:'mt-pre'},
      h('div', null, h('div', {class:'mt-prev'}, vid, ph), h('div', {class:'mt-prev-ctl'}, micB, camB)),
      h('section', {class:'mt-card'}, h('h2', {text:'Meeting'}), h('p', null, h('span', {class:'mt-code', text:code})),
        h('div', {class:'mt-prev-ctl'}, joinB, back))));
  show(node, 'mt-lobby-page');
}

/* ======================================================================= room */
function room(data, media) {
  const ME = 'me';
  const S = {code:data.meeting.code, title:data.meeting.title, host:!!data.meeting.host, hostUser:data.meeting.hostUser, locked:!!data.meeting.locked, max:data.meeting.max,
    peer:data.me.peer, user:data.me.user, name:data.me.name, ice:data.ice, mic:media.mic, cam:media.cam, screen:null,
    peers:new Map(), tiles:new Map(), pcs:new Map(), early:new Map(), since:0, chatSince:data.chatLast || 0,
    active:true, spot:null, manual:false, unread:0, panel:false, tab:'chat', wake:null};
  document.title = S.title + ' - Meetings';
  const bits = () => (S.mic && S.mic.enabled ? 1 : 0) | (S.cam && S.cam.enabled ? 2 : 0) | (S.screen ? 4 : 0);

  /* ---------- page ---------- */
  const grid = h('div', {class:'mt-grid n1'});
  const alone = h('div', {class:'mt-alone', text:'You are the only one here. Send the meeting link to a colleague.'});
  const banner = h('div', {class:'mt-status', hidden:true, role:'status'});
  const stage = h('div', {class:'mt-stage'}, grid, alone, banner);
  const codeChip = h('button', {class:'mt-chip', type:'button', 'aria-label':'Copy the meeting link'}, icon('copy'), h('span', {class:'mt-code', text:S.code}));
  codeChip.addEventListener('click', () => copy(linkFor(S.code), 'Meeting link copied.'));
  const countChip = h('button', {class:'mt-chip', type:'button'}, icon('users'), h('span', {text:'1'}));
  const lockChip = h('button', {class:'mt-chip', type:'button', hidden:!S.host});
  const endChip = h('button', {class:'mt-chip', type:'button', hidden:!S.host}, 'End for everyone');
  const bar = h('header', {class:'mt-bar'}, h('div', {class:'mt-title', text:S.title}), h('div', {class:'mt-grow'}), codeChip, countChip, lockChip, endChip);
  const msgs = h('div', {class:'mt-msgs', 'aria-live':'polite'});
  const chatIn = h('input', {type:'text', maxlength:'1000', placeholder:'Write a message', 'aria-label':'Chat message', autocomplete:'off'});
  const chatForm = h('form', {class:'mt-chat-form'}, chatIn, h('button', {class:'mt-chat-send', type:'submit'}, 'Send'));
  const chatPane = h('div', {class:'mt-pane'}, msgs, chatForm);
  const peopleList = h('ul', {class:'mt-people'});
  const peoplePane = h('div', {class:'mt-pane', hidden:true}, peopleList);
  const tabChat = h('button', {class:'mt-tab', type:'button', role:'tab', 'aria-selected':'true'}, 'Chat');
  const tabPeople = h('button', {class:'mt-tab', type:'button', role:'tab', 'aria-selected':'false'}, 'People');
  const side = h('aside', {class:'mt-side', hidden:true, 'aria-label':'Chat and people'}, h('div', {class:'mt-tabs', role:'tablist'}, tabChat, tabPeople), chatPane, peoplePane);
  const rb = (label, extra) => h('button', Object.assign({class:'mt-rb', type:'button', 'aria-label':label, title:label}, extra || {}));
  const micB = rb('Microphone'), camB = rb('Camera'), shareB = rb('Share your screen'), chatB = rb('Chat'), peopleB = rb('People');
  const badge = h('span', {class:'mt-badge', hidden:true}), chatIc = h('span', {style:'display:inline-flex'}); chatB.append(chatIc, badge);
  const name = (b, text) => { b.title = text; b.setAttribute('aria-label', text); };
  const leaveB = h('button', {class:'mt-rb leave', type:'button'}, icon('phone'), 'Leave');
  const ctl = h('footer', {class:'mt-ctl'}, micB, camB, shareB, chatB, peopleB, leaveB);
  const roomNode = h('div', {class:'mt-room'}, bar, h('div', {class:'mt-main'}, stage, side), ctl);
  show(roomNode, 'mt-room-page');

  function paintCtl() {
    const mOn = !!(S.mic && S.mic.enabled), cOn = !!(S.cam && S.cam.enabled);
    micB.replaceChildren(icon(mOn ? 'mic' : 'micoff')); micB.classList.toggle('off', !mOn); micB.disabled = !S.mic;
    micB.setAttribute('aria-pressed', String(mOn)); name(micB, !S.mic ? 'No microphone' : mOn ? 'Mute microphone' : 'Unmute microphone');
    camB.replaceChildren(icon(cOn ? 'cam' : 'camoff')); camB.classList.toggle('off', !cOn); camB.disabled = !S.cam;
    camB.setAttribute('aria-pressed', String(cOn)); name(camB, !S.cam ? 'No camera' : cOn ? 'Turn camera off' : 'Turn camera on');
    shareB.replaceChildren(icon('screen')); shareB.classList.toggle('on', !!S.screen); name(shareB, S.screen ? 'Stop sharing' : 'Share your screen');
    shareB.hidden = !(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia);
    chatIc.replaceChildren(icon('chat')); peopleB.replaceChildren(icon('users'));
    chatB.classList.toggle('on', S.panel && S.tab === 'chat'); peopleB.classList.toggle('on', S.panel && S.tab === 'people');
    lockChip.replaceChildren(icon(S.locked ? 'lock' : 'unlock'), S.locked ? 'Locked' : 'Lock');
    paintTile(ME);
  }
  const toastLocal = t => toast(t);

  /* ---------- tiles ---------- */
  function tile(id, name) {
    let t = S.tiles.get(id);
    const label = name || (id === ME ? S.name : 'Joining...');
    if (t) { if (name && t.name !== name) { t.name = name; t.nameEl.textContent = name; t.avB.textContent = initial(name); } return t; }
    const video = h('video', {autoplay:true, playsinline:true}); if (id === ME) video.muted = true;
    const nameEl = h('span', {text:id === ME ? label + ' (You)' : label});
    const micI = h('span', {hidden:true}, icon('micoff'));
    const avB = h('b', {text:initial(label)});
    const status = h('div', {class:'mt-status', hidden:true});
    const el = h('div', {class:'mt-tile' + (id === ME ? ' me' : ''), tabindex:'0', role:'button', 'aria-label':'Enlarge ' + label}, video, h('div', {class:'mt-av'}, avB), h('div', {class:'mt-label'}, micI, nameEl), status);
    const toggle = () => { S.spot = S.spot === id ? null : id; S.manual = true; layout(); };
    el.addEventListener('click', toggle);
    el.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    t = {id, name:id === ME ? S.name : (name || ''), el, video, nameEl, micI, avB, status, at:Date.now()};
    S.tiles.set(id, t);
    if (id === ME) grid.prepend(el); else grid.append(el);
    layout(); return t;
  }
  function paintTile(id) {
    const t = S.tiles.get(id); if (!t) return;
    const st = id === ME ? bits() : ((S.peers.get(id) || {}).state || 0);
    t.el.classList.toggle('share', !!(st & 4)); t.el.classList.toggle('nocam', !(st & 6)); t.micI.hidden = !!(st & 1);
  }
  function setStatus(t, text) { t.status.textContent = text; t.status.hidden = !text; }
  function layout() {
    const ids = [...S.tiles.keys()], n = Math.max(1, Math.min(6, ids.length));
    const many = ids.length > 6;   // v4.12.1: rooms of up to 20 people: a scrolling grid with more columns
    let spot = S.spot && S.tiles.has(S.spot) ? S.spot : null;
    if (!spot && !S.manual) for (const id of ids) { const st = id === ME ? bits() : ((S.peers.get(id) || {}).state || 0); if (st & 4) { spot = id; break; } }
    if (ids.length < 2) spot = null;
    grid.className = 'mt-grid n' + n + (many && !spot ? ' many' : '') + (spot ? ' spot' : '');
    grid.style.setProperty('--cols', String(ids.length <= 9 ? 3 : ids.length <= 16 ? 4 : 5));
    scheduleQuality();
    for (const t of S.tiles.values()) t.el.classList.toggle('spot', t.id === spot);
    alone.hidden = ids.length > 1;
    countChip.lastChild.textContent = String(ids.length);
    renderPeople();
  }
  /* ---------- video quality follows the size of the room ----------
     Every person sends their video separately to every other person, so a bigger room means more encoding and upload for each
     computer. The more people, the lower the resolution, frame rate and bitrate; sound is never reduced. */
  var TIERS = [   // var, not const: layout() can run before this line has run
    [5, 0, 1, 0], [9, 300000, 1.5, 20], [14, 150000, 2, 15], [99, 80000, 3, 10]];   // [others in the room, bitrate bps, scaleResolutionDownBy, maxFramerate]
  var qTimer = 0, qTier = 0;
  function scheduleQuality() { if (!qTimer) qTimer = setTimeout(() => { qTimer = 0; applyQuality(); }, 500); }
  async function applyQuality() {
    const others = S.pcs.size, i = TIERS.findIndex(t => others <= t[0]), tier = TIERS[i < 0 ? TIERS.length - 1 : i];
    if (S.active && i > qTier && i > 0) toastLocal('Large meeting: video quality is lowered automatically so everyone can stay connected.');
    qTier = i < 0 ? TIERS.length - 1 : i;
    const sharing = !!S.screen;
    for (const e of S.pcs.values()) for (const t of e.pc.getTransceivers()) {
      if (!t.sender || !t.sender.track || t.sender.track.kind !== 'video') continue;
      try {
        const p = t.sender.getParameters(); if (!p.encodings || !p.encodings.length) p.encodings = [{}];
        const enc = p.encodings[0];
        if (tier[1] === 0) { delete enc.maxBitrate; delete enc.maxFramerate; enc.scaleResolutionDownBy = 1; }
        else if (sharing) { enc.maxBitrate = tier[1] * 3; enc.maxFramerate = 8; enc.scaleResolutionDownBy = 1; }   // a shared screen must stay readable
        else { enc.maxBitrate = tier[1]; enc.maxFramerate = tier[3]; enc.scaleResolutionDownBy = tier[2]; }
        await t.sender.setParameters(p);
      } catch (err) { /* the browser refused for now; the next change tries again */ }
    }
  }
  function setLocalVideo() { const tr = S.screen || S.cam; const t = tile(ME); t.video.srcObject = tr ? new MediaStream([tr]) : null; paintTile(ME); layout(); }

  /* ---------- connections ---------- */
  function bindSenders(e) {
    for (const t of e.pc.getTransceivers()) {
      const k = t.receiver && t.receiver.track && t.receiver.track.kind;
      if (k === 'audio') { if (t.direction !== 'sendrecv') t.direction = 'sendrecv'; t.sender.replaceTrack(S.mic || null).catch(() => {}); }
      else if (k === 'video') { if (t.direction !== 'sendrecv') t.direction = 'sendrecv'; t.sender.replaceTrack(S.screen || S.cam || null).catch(() => {}); }
    }
  }
  function ensurePc(id, offerer) {
    let e = S.pcs.get(id); if (e) return e;
    const pc = new RTCPeerConnection(S.ice);
    e = {pc, id, offerer, pend:[], ice:[], timer:0, restarted:false, remote:new MediaStream()};
    S.pcs.set(id, e);
    const t = tile(id, (S.peers.get(id) || {}).name); setStatus(t, 'Connecting...');
    if (offerer) { pc.addTransceiver('audio', {direction:'sendrecv'}); pc.addTransceiver('video', {direction:'sendrecv'}); bindSenders(e); }
    pc.ontrack = ev => { if (!e.remote.getTracks().includes(ev.track)) e.remote.addTrack(ev.track); const tt = tile(id); tt.video.srcObject = e.remote; tt.video.play().catch(() => {}); };
    pc.onicecandidate = ev => { if (ev.candidate) { e.ice.push(ev.candidate.toJSON()); if (!e.timer) e.timer = setTimeout(() => flushIce(e), 250); } };
    pc.onconnectionstatechange = () => onState(e);
    return e;
  }
  function flushIce(e) {
    e.timer = 0; const list = e.ice.splice(0, 30);
    if (list.length) signal(e.id, 'ice', list);
    if (e.ice.length) e.timer = setTimeout(() => flushIce(e), 120);
  }
  function onState(e) {
    const t = S.tiles.get(e.id); if (!t) return; const st = e.pc.connectionState;
    if (st === 'connected') { setStatus(t, ''); scheduleQuality(); }
    else if (st === 'connecting' || st === 'new') setStatus(t, 'Connecting...');
    else if (st === 'disconnected') setStatus(t, 'Reconnecting...');
    else if (st === 'failed') {
      if (e.offerer && !e.restarted) { e.restarted = true; setStatus(t, 'Reconnecting...'); sendOffer(e, true); }
      else setStatus(t, 'Cannot connect. Your computers may not be able to reach each other directly.');
    }
  }
  function signal(to, kind, payload) {
    return api({a:'signal', code:S.code, peer:S.peer, to, kind, data:payload}).catch(err => { if (err.status === 410) dropPeer(to); else if (err.status !== 409) console.warn('signal', err.message); });
  }
  async function sendOffer(e, restart) {
    try { const o = await e.pc.createOffer(restart ? {iceRestart:true} : undefined); await e.pc.setLocalDescription(o); await signal(e.id, 'offer', {type:'offer', sdp:e.pc.localDescription.sdp}); }
    catch (err) { console.warn('offer', err); }
  }
  async function flushPend(e) { for (const c of e.pend.splice(0)) await e.pc.addIceCandidate(c).catch(() => {}); }
  async function handleSignal(s) {
    const id = s.from;
    try {
      if (s.kind === 'offer') {
        let e = S.pcs.get(id);
        if (e && e.offerer) { closePc(id); e = null; }
        if (!e) { e = ensurePc(id, false); const early = S.early.get(id); if (early) { e.pend.push(...early); S.early.delete(id); } }
        await e.pc.setRemoteDescription(s.data); bindSenders(e); await flushPend(e);
        const ans = await e.pc.createAnswer(); await e.pc.setLocalDescription(ans);
        await signal(id, 'answer', {type:'answer', sdp:e.pc.localDescription.sdp});
      } else if (s.kind === 'answer') {
        const e = S.pcs.get(id);
        if (e && e.pc.signalingState === 'have-local-offer') { await e.pc.setRemoteDescription(s.data); await flushPend(e); }
      } else if (s.kind === 'ice') {
        const e = S.pcs.get(id);
        for (const c of (Array.isArray(s.data) ? s.data : [])) {
          if (e && e.pc.remoteDescription) await e.pc.addIceCandidate(c).catch(() => {});
          else if (e) e.pend.push(c); else { const l = S.early.get(id) || []; l.push(c); S.early.set(id, l); }
        }
      }
    } catch (err) { console.warn('signal handling', s.kind, err); }
  }
  function closePc(id) { const e = S.pcs.get(id); if (!e) return; clearTimeout(e.timer); try { e.pc.close(); } catch (x) { /* closed */ } S.pcs.delete(id); S.early.delete(id); }
  function dropPeer(id) {
    closePc(id); const t = S.tiles.get(id); const p = S.peers.get(id);
    if (t) { t.el.remove(); S.tiles.delete(id); }
    S.peers.delete(id); if (S.spot === id) S.spot = null;
    if (p && S.active) toastLocal(p.name + ' left');
    layout();
  }
  function connectTo(list) {
    for (const p of list) { S.peers.set(p.peer, p); tile(p.peer, p.name); paintTile(p.peer); const e = ensurePc(p.peer, true); sendOffer(e, false); }
    layout();
  }

  /* ---------- polling ---------- */
  function applyPeers(list) {
    const ids = new Set(list.map(p => p.peer));
    for (const p of list) { S.peers.set(p.peer, p); tile(p.peer, p.name); paintTile(p.peer); }
    for (const id of [...S.tiles.keys()]) {
      if (id === ME || ids.has(id)) continue;
      const t = S.tiles.get(id);
      if (S.peers.has(id) || Date.now() - t.at > 15000) dropPeer(id);
    }
    layout();
  }
  function addMsg(m) {
    S.chatSince = Math.max(S.chatSince, m.id);
    const mine = m.user === S.user, d = new Date(m.at);
    const hhmm = isNaN(d) ? '' : d.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
    msgs.append(h('div', {class:'mt-msg' + (mine ? ' mine' : '')}, h('div', {class:'mt-who', text:(mine ? 'You' : m.name) + (hhmm ? ' - ' + hhmm : '')}), h('div', {class:'mt-body', text:m.text})));
    msgs.scrollTop = msgs.scrollHeight;
    if (!mine && !(S.panel && S.tab === 'chat')) { S.unread++; badge.textContent = String(S.unread); badge.hidden = false; }
  }
  async function applyPoll(r) {
    S.locked = !!r.locked; S.host = !!r.host; S.hostUser = r.hostUser; lockChip.hidden = endChip.hidden = !S.host;
    applyPeers(r.peers || []);
    for (const s of (r.signals || [])) { await handleSignal(s); S.since = Math.max(S.since, s.id); }
    for (const m of (r.chat || [])) addMsg(m);
    paintCtl();
  }
  async function rejoin() {
    try {
      const d = await api({a:'join', code:S.code});
      for (const id of [...S.pcs.keys()]) closePc(id);
      for (const id of [...S.tiles.keys()]) if (id !== ME) { S.tiles.get(id).el.remove(); S.tiles.delete(id); }
      S.peers.clear(); S.early.clear(); S.peer = d.me.peer; S.ice = d.ice; S.since = 0; S.host = !!d.meeting.host; S.hostUser = d.meeting.hostUser; S.locked = !!d.meeting.locked;
      connectTo(d.peers); toastLocal('You were reconnected.'); return true;
    } catch (err) { finish(err.message, err.status !== 410 && err.status !== 403); return false; }
  }
  async function loop() {
    let bad = 0;
    while (S.active) {
      const t0 = Date.now();
      try {
        const r = await api({a:'poll', code:S.code, peer:S.peer, since:S.since, chat:S.chatSince, state:bits()});
        bad = 0; banner.hidden = true;
        if (r.gone) { finish(r.message, r.reason !== 'ended' && r.reason !== 'removed'); return; }
        await applyPoll(r);
      } catch (err) {
        if (!S.active) return;
        if (err.status === 409) { if (await rejoin()) continue; return; }
        if (err.status === 404 || err.status === 410) { finish(err.message, false); return; }
        bad++; if (bad >= 3) { banner.textContent = 'Trying to reach the server...'; banner.hidden = false; }
        if (bad >= 60) { finish('You were disconnected from this meeting.', true); return; }
      }
      const fast = [...S.pcs.values()].some(p => p.pc.connectionState !== 'connected');
      await sleep(Math.max(150, (fast ? 600 : 1200) - (Date.now() - t0)));
    }
  }

  /* ---------- people and chat panels ---------- */
  function renderPeople() {
    const rows = [[ME, S.name + ' (You)', S.user, bits()]];
    for (const [id, p] of S.peers) rows.push([id, p.name, p.user, p.state]);
    peopleList.replaceChildren(...rows.map(([id, name, user, st]) => h('li', null,
      h('span', {class:'mt-grow', text:name}), user === S.hostUser ? h('span', {class:'mt-tag', text:'Host'}) : null,
      st & 1 ? null : icon('micoff'),
      S.host && id !== ME && user !== S.hostUser ? h('button', {type:'button', onclick:() => removePerson(id, name)}, 'Remove') : null)));
  }
  async function removePerson(id, name) {
    if (!window.confirm('Remove ' + name + ' from this meeting?')) return;
    try { await api({a:'remove', code:S.code, to:id}); dropPeer(id); } catch (err) { toastLocal(err.message); }
  }
  function openPanel(tab) {
    if (S.panel && S.tab === tab) S.panel = false; else { S.panel = true; S.tab = tab; }
    side.hidden = !S.panel; chatPane.hidden = S.tab !== 'chat'; peoplePane.hidden = S.tab !== 'people';
    tabChat.setAttribute('aria-selected', String(S.tab === 'chat')); tabPeople.setAttribute('aria-selected', String(S.tab === 'people'));
    if (S.panel && S.tab === 'chat') { S.unread = 0; badge.hidden = true; msgs.scrollTop = msgs.scrollHeight; chatIn.focus(); }
    paintCtl();
  }
  tabChat.addEventListener('click', () => { S.panel = false; openPanel('chat'); });
  tabPeople.addEventListener('click', () => { S.panel = false; openPanel('people'); });
  chatB.addEventListener('click', () => openPanel('chat'));
  peopleB.addEventListener('click', () => openPanel('people'));
  countChip.addEventListener('click', () => openPanel('people'));
  chatForm.addEventListener('submit', async e => {
    e.preventDefault(); const text = chatIn.value.trim(); if (!text) return;
    chatIn.value = '';
    try { await api({a:'chat', code:S.code, peer:S.peer, text}); } catch (err) { chatIn.value = text; toastLocal(err.message); }
  });

  /* ---------- controls ---------- */
  micB.addEventListener('click', () => { if (!S.mic) return; S.mic.enabled = !S.mic.enabled; paintCtl(); });
  camB.addEventListener('click', () => { if (!S.cam) return; S.cam.enabled = !S.cam.enabled; paintCtl(); });
  function setVideoSenders() {
    for (const e of S.pcs.values()) for (const t of e.pc.getTransceivers()) if (t.receiver.track && t.receiver.track.kind === 'video') t.sender.replaceTrack(S.screen || S.cam || null).catch(() => {});
  }
  function stopShare() { if (!S.screen) return; try { S.screen.stop(); } catch (x) { /* ended */ } S.screen = null; setVideoSenders(); setLocalVideo(); paintCtl(); }
  shareB.addEventListener('click', async () => {
    if (S.screen) { stopShare(); return; }
    try {
      const ds = await navigator.mediaDevices.getDisplayMedia({video:{frameRate:{ideal:15, max:30}}, audio:false});
      const tr = ds.getVideoTracks()[0]; if (!tr) return;
      try { tr.contentHint = 'detail'; } catch (x) { /* optional */ }
      tr.addEventListener('ended', stopShare); S.screen = tr; S.manual = false; setVideoSenders(); setLocalVideo(); paintCtl();
    } catch (err) { if (err.name !== 'NotAllowedError') toastLocal('Screen sharing could not start.'); }
  });
  lockChip.addEventListener('click', async () => {
    try { const r = await api({a:'lock', code:S.code, locked:!S.locked}); S.locked = !!r.locked; paintCtl(); toastLocal(S.locked ? 'Meeting locked. Nobody new can join.' : 'Meeting unlocked.'); }
    catch (err) { toastLocal(err.message); }
  });
  endChip.addEventListener('click', async () => {
    if (!window.confirm('End this meeting for everyone?')) return;
    try { await api({a:'end', code:S.code}); finish('You ended the meeting for everyone.', false); } catch (err) { toastLocal(err.message); }
  });
  leaveB.addEventListener('click', async () => { try { await api({a:'leave', code:S.code, peer:S.peer}); } catch (err) { /* the server drops a silent person after 20 s */ } finish('You left the meeting.', true); });
  window.addEventListener('pagehide', () => { if (S.active) api({a:'leave', code:S.code, peer:S.peer}, {keepalive:true}).catch(() => {}); });
  async function keepAwake() { try { if (navigator.wakeLock && S.active) S.wake = await navigator.wakeLock.request('screen'); } catch (x) { /* optional */ } }
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') keepAwake(); });

  function finish(message, canRejoin) {
    if (S.finished) return;
    S.active = false; S.finished = true;
    for (const id of [...S.pcs.keys()]) closePc(id);
    stopMedia({mic:S.mic, cam:S.cam, screen:S.screen});
    try { if (S.wake) S.wake.release(); } catch (x) { /* released */ }
    document.title = 'Meetings - PGR-WORKSPACE';
    const btns = [canRejoin ? h('button', {class:'mt-btn primary', type:'button', onclick:() => prejoin(S.code)}, 'Join again') : null, h('button', {class:'mt-btn', type:'button', onclick:() => lobby()}, 'Back to Meetings')];
    show(h('div', {class:'mt-end'}, h('section', {class:'mt-card'}, h('h2', {text:'Meeting'}), h('p', {text:message}), h('div', {class:'mt-prev-ctl', style:'justify-content:center'}, btns))), 'mt-room-page');
  }

  /* ---------- start ---------- */
  tile(ME, S.name); setLocalVideo(); paintCtl(); renderPeople();
  keepAwake();
  connectTo(data.peers || []);
  for (const m of (data.chat || [])) addMsg(m);
  S.unread = 0; badge.hidden = true;
  loop();
}

/* ======================================================================= start */
const wanted = new URLSearchParams(location.search).get('c');
if (!window.RTCPeerConnection) root.replaceChildren(h('p', {class:'mt-boot', text:'This browser cannot join meetings. Use an up-to-date Chrome, Edge or Firefox.'}));
else if (wanted) prejoin(wanted); else lobby();
})();
