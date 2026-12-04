/*
 * PGR-WORKSPACE — phone app (mobile.php). Its own screens and workflow for a small touch screen, on the same OG
 * sign-in, roles, APIs and audit history as the desktop workspace.
 *
 * Rules kept here:
 *  - Records, lists and documents live in memory only. Every request is sent with cache:'no-store'; nothing is written
 *    to localStorage/IndexedDB/Cache Storage (the only thing kept is which tab you were on, and the text-size choice).
 *  - An action shows "Saved" only after the server answered success. A lost connection shows "Checking…" and re-reads
 *    the record from the server; Donations actions carry a command id, so trying again can never apply twice.
 *  - The buttons offered come from the server ("allowed"), and the server checks every action again.
 */
(function () {
  'use strict';
  const {createApp, nextTick} = Vue;
  const CSRF = () => (document.querySelector('meta[name="og-csrf"]') || {}).content || '';
  const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  const pesoFmt = new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'});
  const peso = c => c === null || c === undefined || c === '' ? '—' : pesoFmt.format(Number(c) / 100);
  const parse = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/); return m ? new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0)) : null; };
  const utc = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0))) : null; };
  const time12 = d => { let h = d.getHours(); const m = d.getMinutes(), ap = h < 12 ? 'AM' : 'PM'; h = h % 12 || 12; return h + (m ? ':' + String(m).padStart(2, '0') : '') + ' ' + ap; };
  const day = v => { const d = parse(v); return d ? MONTHS[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() : '—'; };
  const local = v => { const d = parse(v); return d ? MONTHS[d.getMonth()] + ' ' + d.getDate() + ', ' + time12(d) : '—'; };
  const stamp = v => { const d = utc(v); return d ? new Intl.DateTimeFormat('en-PH', {timeZone:'Asia/Manila', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}).format(d) : '—'; };
  const ago = v => { const d = utc(v); if (!d) return ''; const s = (Date.now() - d) / 1000; if (s < 60) return 'just now'; if (s < 3600) return Math.floor(s / 60) + ' min ago'; if (s < 86400) return Math.floor(s / 3600) + ' h ago'; return stamp(v); };
  const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
  const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => { const r = crypto.getRandomValues(new Uint8Array(1))[0] & 15; return (c === 'x' ? r : (r & 3) | 8).toString(16); }));
  const centsFromInput = v => { const s = String(v ?? '').replace(/[₱,\s]/g, ''); if (!/^\d+(\.\d{1,2})?$/.test(s)) return null; return Math.round(Number(s) * 100); };
  const keep = {get(k) { try { return localStorage.getItem('og.m.' + k); } catch (e) { return null; } }, set(k, v) { try { localStorage.setItem('og.m.' + k, v); } catch (e) {} }};
  const MOD = {ar:'Donations', fb:'Facility Scheduler', jo:'Job Orders', dm:'Document tracking'};
  const API = {ar:'assistance/api.php', fb:'facilities/api.php', jo:'joborders/api.php'};
  const BASIS = {in_person:'In person', phone_call:'Phone call', text_message:'Text / chat message', written_note:'Written note'};
  /* Service icons (two-tone, blue): one hidden sprite, used as <svg><use href="#i-…"/></svg>. */
  const SPRITE = `<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute" aria-hidden="true"><defs><symbol id="i-gift" viewBox="0 0 48 48"><rect x="7" y="20" width="34" height="22" rx="3" fill="#DCE4F2"/><path d="M7 20h34v22H7z M4 13h40v7H4z M24 13v29 M24 13s-3-8-9-8a4 4 0 0 0 0 8z M24 13s3-8 9-8a4 4 0 0 1 0 8z" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/></symbol><symbol id="i-approve" viewBox="0 0 48 48"><rect x="9" y="5" width="26" height="34" rx="3" fill="#DCE4F2"/><path d="M9 5h26v34H9z M15 14h14 M15 20h14 M15 26h8" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/><circle cx="34" cy="34" r="9" fill="#24457F"/><path d="M29.5 34l3 3 6-6" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></symbol><symbol id="i-wallet" viewBox="0 0 48 48"><rect x="5" y="12" width="36" height="26" rx="4" fill="#DCE4F2"/><path d="M5 16a4 4 0 0 1 4-4h28v-4H11a6 6 0 0 0-6 6v20a4 4 0 0 0 4 4h32V16H9a4 4 0 0 1-4-4" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><rect x="30" y="22" width="13" height="9" rx="3" fill="#fff" stroke="#24457F" stroke-width="2.4"/><circle cx="35" cy="26.5" r="1.8" fill="#24457F"/></symbol><symbol id="i-chart" viewBox="0 0 48 48"><rect x="6" y="6" width="36" height="36" rx="6" fill="#DCE4F2"/><path d="M6 6h36v36H6z" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M12 32l8-9 6 5 10-12" fill="none" stroke="#24457F" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"/><circle cx="36" cy="16" r="3" fill="#24457F"/></symbol><symbol id="i-cal" viewBox="0 0 48 48"><rect x="6" y="9" width="36" height="32" rx="4" fill="#DCE4F2"/><path d="M6 9h36v32H6z M6 18h36 M15 5v8 M33 5v8" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/><rect x="12" y="23" width="6" height="5" rx="1" fill="#24457F"/><rect x="21" y="23" width="6" height="5" rx="1" fill="#8FA7D2"/><rect x="30" y="23" width="6" height="5" rx="1" fill="#8FA7D2"/><rect x="12" y="31" width="6" height="5" rx="1" fill="#8FA7D2"/><rect x="21" y="31" width="6" height="5" rx="1" fill="#24457F"/></symbol><symbol id="i-building" viewBox="0 0 48 48"><path d="M8 18h32v20H8z" fill="#DCE4F2"/><path d="M4 18 24 6l20 12z M8 18v20 M40 18v20 M4 42h40 M14 23v12 M21 23v12 M27 23v12 M34 23v12" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/></symbol><symbol id="i-inbox" viewBox="0 0 48 48"><path d="M6 26h11l3 5h8l3-5h11v12H6z" fill="#DCE4F2"/><path d="M6 26 12 10h24l6 16v12H6z M6 26h11l3 5h8l3-5h11" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M24 8v10 M20 14l4 4 4-4" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol><symbol id="i-chat" viewBox="0 0 48 48"><path d="M8 10h32a3 3 0 0 1 3 3v17a3 3 0 0 1-3 3H22l-9 7v-7H8a3 3 0 0 1-3-3V13a3 3 0 0 1 3-3z" fill="#DCE4F2" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M14 19h20 M14 25h13" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/></symbol><symbol id="i-pay" viewBox="0 0 48 48"><rect x="8" y="6" width="26" height="36" rx="3" fill="#DCE4F2"/><path d="M8 6h26v36l-4-3-4 3-4-3-4 3-4-3-6 3z" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M14 16h14 M14 23h10" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/><circle cx="35" cy="33" r="8" fill="#24457F"/><path d="M35 29v4l3 2" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round"/></symbol><symbol id="i-jo" viewBox="0 0 48 48"><rect x="8" y="5" width="30" height="38" rx="3" fill="#DCE4F2"/><path d="M8 5h22l8 8v30H8z M30 5v8h8" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><circle cx="19" cy="20" r="4" fill="#24457F"/><path d="M13 30a6 6 0 0 1 12 0" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/><path d="M14 36h18 M28 20h4 M28 25h4" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/></symbol><symbol id="i-dtr" viewBox="0 0 48 48"><circle cx="22" cy="24" r="16" fill="#DCE4F2"/><circle cx="22" cy="24" r="16" fill="none" stroke="#24457F" stroke-width="2.4"/><path d="M22 14v10l7 4" fill="none" stroke="#24457F" stroke-width="2.6" stroke-linecap="round"/><circle cx="36" cy="35" r="8" fill="#24457F"/><path d="M32 35l3 3 5-5" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol><symbol id="i-people" viewBox="0 0 48 48"><circle cx="18" cy="16" r="7" fill="#DCE4F2" stroke="#24457F" stroke-width="2.4"/><path d="M5 40a13 13 0 0 1 26 0z" fill="#DCE4F2" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><circle cx="33" cy="18" r="5.5" fill="none" stroke="#24457F" stroke-width="2.4"/><path d="M33 28a10 10 0 0 1 10 10" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/></symbol><symbol id="i-users" viewBox="0 0 48 48"><path d="M24 4 40 10v12c0 10-7 17-16 21C15 39 8 32 8 22V10z" fill="#DCE4F2" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><circle cx="24" cy="20" r="5" fill="#24457F"/><path d="M15 33a9 9 0 0 1 18 0" fill="#24457F"/></symbol><symbol id="i-new" viewBox="0 0 48 48"><rect x="8" y="5" width="28" height="38" rx="3" fill="#DCE4F2"/><path d="M8 5h20l8 8v30H8z M28 5v8h8" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><circle cx="34" cy="34" r="9" fill="#24457F"/><path d="M34 29v10 M29 34h10" stroke="#fff" stroke-width="2.6" stroke-linecap="round"/></symbol><symbol id="i-list" viewBox="0 0 48 48"><rect x="6" y="6" width="36" height="36" rx="6" fill="#DCE4F2"/><path d="M6 6h36v36H6z" fill="none" stroke="#24457F" stroke-width="2.4"/><path d="M14 16h4 M22 16h12 M14 24h4 M22 24h12 M14 32h4 M22 32h12" stroke="#24457F" stroke-width="2.6" stroke-linecap="round"/></symbol><symbol id="i-box" viewBox="0 0 48 48"><path d="M6 16 24 7l18 9v18l-18 9-18-9z" fill="#DCE4F2"/><path d="M6 16 24 7l18 9v18l-18 9-18-9z M6 16l18 9 18-9 M24 25v18" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/></symbol><symbol id="i-flag" viewBox="0 0 48 48"><path d="M10 7h26l-5 8 5 8H10z" fill="#DCE4F2"/><path d="M10 43V7h26l-5 8 5 8H10" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/><circle cx="35" cy="35" r="8" fill="#24457F"/><path d="M31 35l3 3 5-5" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol><symbol id="i-sign" viewBox="0 0 48 48"><rect x="8" y="5" width="28" height="38" rx="3" fill="#DCE4F2"/><path d="M8 5h20l8 8v30H8z" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M13 33c4-8 6 3 9-3s4 2 7-1" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/><path d="M13 16h14 M13 22h10" stroke="#24457F" stroke-width="2.4" stroke-linecap="round"/></symbol><symbol id="i-gear" viewBox="0 0 48 48"><circle cx="24" cy="24" r="15" fill="#DCE4F2"/><path d="M24 6v6 M24 36v6 M6 24h6 M36 24h6 M11 11l4 4 M33 33l4 4 M11 37l4-4 M33 15l4-4" stroke="#24457F" stroke-width="2.6" stroke-linecap="round"/><circle cx="24" cy="24" r="10" fill="none" stroke="#24457F" stroke-width="2.4"/><circle cx="24" cy="24" r="4" fill="#24457F"/></symbol><symbol id="i-history" viewBox="0 0 48 48"><circle cx="24" cy="24" r="17" fill="#DCE4F2"/><path d="M7 24a17 17 0 1 0 5-12 M7 8v8h8 M24 15v10l6 4" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol><symbol id="i-send" viewBox="0 0 48 48"><path d="M6 22 42 6 30 42l-6-14z" fill="#DCE4F2"/><path d="M6 22 42 6 30 42l-6-14z M24 28 42 6" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/></symbol>
<symbol id="i-return" viewBox="0 0 48 48"><rect x="8" y="5" width="28" height="38" rx="3" fill="#DCE4F2"/><path d="M8 5h20l8 8v30H8z" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><circle cx="34" cy="34" r="9" fill="#e07a1f"/><path d="M38 34h-7 M33 31l-3 3 3 3" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-done" viewBox="0 0 48 48"><circle cx="24" cy="24" r="17" fill="#DCE4F2"/><circle cx="24" cy="24" r="17" fill="none" stroke="#24457F" stroke-width="2.4"/><path d="M16 24.5l5.5 5.5L33 18.5" fill="none" stroke="#24457F" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-swap" viewBox="0 0 48 48"><rect x="6" y="9" width="36" height="32" rx="4" fill="#DCE4F2"/><path d="M6 9h36v32H6z" fill="none" stroke="#24457F" stroke-width="2.4"/><path d="M14 20h18l-4-4 M34 30H16l4 4" fill="none" stroke="#24457F" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-desk" viewBox="0 0 48 48"><rect x="4" y="8" width="40" height="26" rx="3" fill="#DCE4F2"/><path d="M4 8h40v26H4z M16 42h16 M24 34v8" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-route" viewBox="0 0 48 48"><rect x="6" y="8" width="22" height="30" rx="3" fill="#DCE4F2"/><path d="M6 8h16l6 6v24H6z M11 18h12 M11 24h12 M11 30h7" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/><circle cx="36" cy="33" r="9" fill="#24457F"/><path d="M32 33h8 M37 29.5l3.5 3.5-3.5 3.5" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-doc-in" viewBox="0 0 48 48"><path d="M6 24h11l3 5h8l3-5h11v14H6z" fill="#DCE4F2"/><path d="M6 24 11 10h26l5 14v14H6z M6 24h11l3 5h8l3-5h11" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M24 4v14 M19 13l5 5 5-5" fill="none" stroke="#24457F" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-doc-out" viewBox="0 0 48 48"><path d="M6 24h11l3 5h8l3-5h11v14H6z" fill="#DCE4F2"/><path d="M6 24 11 10h26l5 14v14H6z M6 24h11l3 5h8l3-5h11" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round"/><path d="M24 19V5 M19 10l5-5 5 5" fill="none" stroke="#24457F" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></symbol>
<symbol id="i-float" viewBox="0 0 48 48"><circle cx="24" cy="24" r="17" fill="#DCE4F2"/><circle cx="24" cy="24" r="17" fill="none" stroke="#24457F" stroke-width="2.4" stroke-dasharray="5 4"/><rect x="16" y="15" width="16" height="19" rx="2" fill="#fff" stroke="#24457F" stroke-width="2.4"/><path d="M20 21h8 M20 26h6" stroke="#24457F" stroke-width="2.2" stroke-linecap="round"/></symbol>
<symbol id="i-office" viewBox="0 0 48 48"><rect x="8" y="8" width="24" height="32" rx="2" fill="#DCE4F2"/><path d="M8 8h24v32H8z M32 18h8v22h-8 M14 15h4 M22 15h4 M14 22h4 M22 22h4 M14 29h4 M22 29h4 M18 40v-5h4v5" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/></symbol>
<symbol id="i-scan" viewBox="0 0 48 48"><rect x="12" y="12" width="24" height="24" rx="2" fill="#DCE4F2"/><path d="M6 15V8a2 2 0 0 1 2-2h7 M33 6h7a2 2 0 0 1 2 2v7 M42 33v7a2 2 0 0 1-2 2h-7 M15 42H8a2 2 0 0 1-2-2v-7" fill="none" stroke="#24457F" stroke-width="2.6" stroke-linecap="round"/><path d="M16 16h6v6h-6z M26 16h6v6h-6z M16 26h6v6h-6z M27 27h2v2h-2z M30 30h2v2h-2z" fill="#24457F"/></symbol>
<symbol id="i-hourglass" viewBox="0 0 48 48"><path d="M14 6h20v8l-7 10 7 10v8H14v-8l7-10-7-10z" fill="#DCE4F2"/><path d="M12 6h24 M12 42h24 M14 6v8l7 10-7 10v8 M34 6v8l-7 10 7 10v8" fill="none" stroke="#24457F" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/><path d="M18 38h12l-6-6z" fill="#24457F"/></symbol></defs></svg>`;
  const ICONS = {
    work:'M4 7h16v13H4z M9 7V4h6v3 M4 12h16', search:'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z M21 21l-4.3-4.3', grid:'M4 4h7v7H4z M13 4h7v7h-7z M4 13h7v7H4z M13 13h7v7h-7z',
    bell:'M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9 M13.7 21a2 2 0 0 1-3.4 0', back:'M15 18l-6-6 6-6', close:'M18 6 6 18 M6 6l12 12', chev:'M9 18l6-6-6-6',
    gift:'M20 12v9H4v-9 M2 7h20v5H2z M12 22V7 M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z',
    cal:'M3 5h18v16H3z M16 3v4 M8 3v4 M3 10h18', file:'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z M14 2v6h6', check:'M20 6 9 17l-5-5',
    alert:'M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z M12 9v4 M12 17h.01', refresh:'M23 4v6h-6 M1 20v-6h6 M3.5 9a9 9 0 0 1 14.9-3.4L23 10 M1 14l4.6 4.4A9 9 0 0 0 20.5 15',
    out:'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4 M16 17l5-5-5-5 M21 12H9', desk:'M2 4h20v12H2z M8 20h8 M12 16v4', phone:'M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z M11 18h2',
    share:'M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8 M16 6l-4-4-4 4 M12 2v13', plus:'M12 5v14 M5 12h14', clip:'M21.4 11.1l-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5',
    lock:'M5 11h14v10H5z M8 11V7a4 4 0 0 1 8 0v4',
    home:'M3 11 12 4l9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
    download:'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4 M7 10l5 5 5-5 M12 15V3',
    user:'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2 M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z', list:'M8 6h13 M8 12h13 M8 18h13 M3 6h.01 M3 12h.01 M3 18h.01',
    route:'M4 4h10l4 4v12H4z M8 11h6 M8 15h4', scan:'M3 7V4a1 1 0 0 1 1-1h3 M17 3h3a1 1 0 0 1 1 1v3 M21 17v3a1 1 0 0 1-1 1h-3 M7 21H4a1 1 0 0 1-1-1v-3 M7 12h10',
    printer:'M6 9V2h12v7 M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2 M6 14h12v8H6z', zin:'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z M21 21l-4.3-4.3 M11 8v6 M8 11h6', zout:'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z M21 21l-4.3-4.3 M8 11h6',
    edit:'M12 20h9 M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z', send:'M22 2 11 13 M22 2l-7 20-4-9-9-4z', inbox:'M22 12h-6l-2 3h-4l-2-3H2 M5.5 5.1 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.8 4H7.2a2 2 0 0 0-1.7 1.1z',
  };

  /* --------------------------------------------------------------------------------------------- transport */
  /**
   * v3.29: every request says it comes from the phone app (X-OG-App: phone) — the server then keeps this remembered phone
   * signed in (30 days from last use). If the server signed the phone back in with a new session (419), the page takes the
   * new security token once and repeats the request.
   */
  async function call(url, opt = {}) {
    try { return await call1(url, opt); }
    catch (e) {
      if (e.status !== 419 || opt._retried) throw e;
      try { const r = await fetch('api.php?action=csrf', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-OG-App':'phone'}}); const j = await r.json();
        if (!j.success || !j.data || !j.data.csrf) throw e; const m = document.querySelector('meta[name="og-csrf"]'); if (m) m.content = j.data.csrf; } catch (x) { throw e; }
      return call1(url, {...opt, _retried:true});
    }
  }
  async function call1(url, {method = 'GET', params = null, body = null, raw = null, timeout = 30000} = {}) {
    const ctl = new AbortController(), t = setTimeout(() => ctl.abort(), timeout);
    const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':CSRF(), 'X-OG-App':'phone'}, signal:ctl.signal};
    if (params) url += (url.includes('?') ? '&' : '?') + new URLSearchParams(params);
    if (raw !== null) { opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
    else if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({...body, csrf:CSRF()}); }
    let res;
    try { res = await fetch(url, opts); }
    catch (e) { const err = Error(method === 'GET' ? 'No connection. Check your signal and try again.' : 'The connection dropped before the server answered.'); err.network = true; throw err; }
    finally { clearTimeout(t); }
    let out = null;
    try { out = await res.json(); } catch (e) { out = null; }
    if (!out) { const err = Error('The server answered with a page instead of data (HTTP ' + res.status + ').'); err.status = res.status; err.network = res.status >= 500 || res.status === 0; throw err; }
    if (!res.ok || !out.success) { const err = Error(out.message || out.error || 'The request could not be completed.'); err.status = res.status; throw err; }
    return {data:out.data, message:out.message || ''};
  }
  const get = (url, params) => call(url, {params}).then(r => r.data);
  /**
   * v3.29 — opening a notification at the exact spot: waits (up to 10 s, while the screen loads) for the element marked
   * data-anchor="<anchor>" (c-<comment> s-<sub-task> a-<activity> m-<message> r-<route step>), scrolls it into view and
   * highlights it for a moment (class og-flash). Every screen only has to render data-anchor on its items.
   */
  const ogmFocus = window.ogmFocus = function (anchor) {
    if (!anchor || !/^[A-Za-z0-9_-]{1,48}$/.test(anchor)) return;
    const until = Date.now() + 10000;
    const tick = () => {
      const el = [...document.querySelectorAll('[data-anchor="' + anchor + '"]')].find(e => e.getClientRects().length);
      if (!el) { if (Date.now() < until) setTimeout(tick, 150); return; }
      el.scrollIntoView({block:'center', behavior:'smooth'}); el.classList.remove('og-flash'); void el.offsetWidth; el.classList.add('og-flash');
      setTimeout(() => el.classList.remove('og-flash'), 2400);
    };
    setTimeout(tick, 150);
  };
  /**
   * Sends a file in parts small enough for the server (the same way the desktop does: raw parts, no PHP temp files);
   * halves the part size if something in front of PHP answers 413. Returns the upload id. Nothing is kept on the phone.
   */
  async function uploadParts(api, file, {chunk = 1536 * 1024, max = 15 * 1024 * 1024, types = null, onPct = () => {}} = {}) {
    if (types && !types.includes(file.type)) throw Error('Only PDF, JPG and PNG files are accepted.');
    if (file.size > max) throw Error('The file is larger than ' + Math.round(max / 1048576) + ' MB. Take the photo or scan at a lower resolution.');
    const MIN = 16 * 1024; let size = Math.min(chunk, Number(keep.get('uploadPart')) || chunk);
    for (;;) {
      const total = Math.max(1, Math.ceil(file.size / size)), id = uuid();
      try {
        for (let i = 0; i < total; i++) {
          await call(api, {method:'POST', params:{action:'chunk', uploadId:id, index:i, total, size:file.size, name:file.name}, raw:file.slice(i * size, (i + 1) * size), timeout:120000});
          onPct(Math.round((i + 1) * 100 / total));
        }
        keep.set('uploadPart', String(size));
        return id;
      } catch (e) {
        if (e.status !== 413 || size <= MIN) throw e.status === 413 ? Error('The server refuses even small uploads (HTTP 413). Ask IT to check the request-size limit in front of PHP.') : e;
        size = Math.max(MIN, Math.floor(Math.min(size, file.size) / 2)); onPct(0);
      }
    }
  }
  /** DMTS stores local (Manila) times. */
  const dmAge = v => { const d = parse(v); if (!d) return ''; const m = Math.max(0, (Date.now() - d) / 60000); if (m < 1) return 'just now'; if (m < 60) return Math.floor(m) + ' min ago'; if (m < 1440) return Math.floor(m / 60) + ' h ago'; if (m < 10080) return Math.floor(m / 1440) + ' d ago'; return MONTHS[d.getMonth()] + ' ' + d.getDate(); };
  const minutesLabel = m => { m = Number(m) || 0; const d = Math.floor(m / 1440), h = Math.floor(m % 1440 / 60), mi = Math.floor(m % 60); return [d ? d + 'd' : '', h ? h + 'h' : '', (mi || (!d && !h)) ? mi + 'm' : ''].filter(Boolean).join(' '); };
  const pesos = n => n === null || n === undefined || n === '' ? '' : pesoFmt.format(Number(n));
  const WEEKDAYS = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

  /* --------------------------------------------------------------------------------------------- documents (memory only) */
  let pdfjsReady = null;
  function loadPdfJs() {
    if (!window.OG_PDFJS) return Promise.resolve(null);
    if (!pdfjsReady) pdfjsReady = new Promise(resolve => {
      const s = document.createElement('script'); s.src = window.OG_PDFJS.lib;
      s.onload = () => { try { window.pdfjsLib.GlobalWorkerOptions.workerSrc = window.OG_PDFJS.worker; resolve(window.pdfjsLib); } catch (e) { resolve(null); } };
      s.onerror = () => resolve(null); document.head.appendChild(s);
    });
    return pdfjsReady;
  }
  const isAndroid = /Android/i.test(navigator.userAgent);
  const DM_TABS = {
    my:{created:'Created', processing:'Processing', completed:'Completed', transferred:'Transferred'},
    office:{created:'Created', processing:'Processing', completed:'Completed'},
    queue:{incoming:'Incoming', pending:'Pending', released:'Released'},
    act:{incoming:'Incoming', pending:'Pending', released:'Released', transferred:'Transferred'}};
  const DM_AREA = {my:'My documents', office:'Office documents', queue:'Office queue', handled:'Handled by me', act:'My actions'};
  const DM_ACT_TONE = {overdue:'tone-red', followup:'tone-yellow'};
  const DM_REPORTS = {aging:'Aging report', transit:'In-transit report', created:'Most created'};
  /* v3.31: page tabs (top row; value = list filter) and filter chips (left, under the tabs) */
  const DM_PAGE_TABS = {'my:transferred':[['', 'All'], ['accepted', 'Accepted'], ['pending', 'Pending Acceptance']], 'act:transferred':[['', 'All'], ['accepted', 'Accepted'], ['pending', 'Pending Acceptance']],'act:released':[['pending', 'Pending Receipt'], ['confirmed', 'Receipt Confirmed']],'my:created':[['', 'All'], ['in_office', 'In Office'], ['released', 'Released']], 'office:created':[['', 'All'], ['in_office', 'In Office'], ['released', 'Released']],
    'my:processing':[['', 'All'], ['followup', 'Needs Follow-Up']], 'office:processing':[['', 'All'], ['followup', 'Needs Follow-Up']], 'queue:incoming':[['', 'Addressed to us'], ['floating', 'Floating']], 'act:pending':[['', 'All'], ['overdue', 'Overdue'], ['followup', 'Follow-Up']], 'act:released':[['pending', 'Pending Receipt'], ['confirmed', 'Receipt Confirmed'], ['history', 'Transaction History']], 'queue:pending':[['', 'All'], ['overdue', 'Overdue'], ['followups', 'Follow-ups'], ['red', 'Red alerts']],
    'queue:released':[['pending', 'Pending Receipt'], ['confirmed', 'Receipt Confirmed']]};
  const DM_TONE = {pending:'tone-red', 'released-pending':'tone-red', red:'tone-red', followup:'tone-red', confirmed:'tone-green', 'released-confirmed':'tone-green', overdue:'tone-orange', followups:'tone-yellow'};
  const DM_CHIPS = {released:[['released-pending', 'Pending Receipt'], ['released-confirmed', 'Receipt Confirmed']], };
  const TK_WHEN = {mine:[['updates','Updates'],['open','To do'],['waiting','Waiting'],['done','Completed']], monitoring:[['updates','Updates'],['open','Not done'],['overdue','Missed'],['waiting','Waiting'],['done','Done']], assigned:[['updates','Updates'],['open','Not done'],['overdue','Missed'],['waiting','Waiting'],['done','Done']], team:[['updates','Updates'],['open','Not done'],['overdue','Missed'],['waiting','Waiting'],['done','Done']]};
  const TK_UPD = {mine:'updatesMine', assigned:'updatesAssigned', monitoring:'updatesMonitoring', team:'updatesTeam'};
  const TK_SCOPE = {mine:'My tasks', assigned:'Assigned by me', team:'My division', monitoring:'Monitoring'};
  const TK_DOW = [['1','Mon'],['2','Tue'],['3','Wed'],['4','Thu'],['5','Fri'],['6','Sat'],['7','Sun']];
  const MX_LINK = /\bhttps?:\/\/[^\s<>"']+[^\s<>"'.,;:!?)\]]/gi;
  const mxUtc = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):?(\d{2})?/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0))) : null; };
  function phoneBuzz() {
    try { const AC = window.AudioContext || window.webkitAudioContext; const ctx = window.__ogAudio || (window.__ogAudio = AC ? new AC() : null);
      if (ctx) { if (ctx.state === 'suspended') ctx.resume(); [0, .22, .44].forEach((t, i) => { const o = ctx.createOscillator(), g = ctx.createGain(); o.type = 'square'; o.frequency.value = i % 2 ? 660 : 880;
        g.gain.setValueAtTime(.0001, ctx.currentTime + t); g.gain.exponentialRampToValueAtTime(.2, ctx.currentTime + t + .02); g.gain.exponentialRampToValueAtTime(.0001, ctx.currentTime + t + .18);
        o.connect(g).connect(ctx.destination); o.start(ctx.currentTime + t); o.stop(ctx.currentTime + t + .2); }); } } catch (e) {}
    try { navigator.vibrate && navigator.vibrate([400, 120, 400, 120, 600]); } catch (e) {}
    try { if (!matchMedia('(prefers-reduced-motion: reduce)').matches) { document.body.classList.add('og-buzzing'); setTimeout(() => document.body.classList.remove('og-buzzing'), 700); } } catch (e) {}
  }
  let jsqrReady = null;
  function loadJsQR() {
    if (window.jsQR) return Promise.resolve(window.jsQR);
    if (!window.OG_JSQR) return Promise.resolve(null);
    if (!jsqrReady) jsqrReady = new Promise(resolve => { const s = document.createElement('script'); s.src = window.OG_JSQR; s.onload = () => resolve(window.jsQR || null); s.onerror = () => resolve(null); document.head.appendChild(s); });
    return jsqrReady;
  }

  /* PDF pages are drawn only when they come near the screen and released when they are far away, so a long scanned
     letter never holds every page in memory at once (low-end Android phones run out otherwise). One page draws at a time. */
  let pdfView = null;
  const PDF_MAX_PX = 2400;                        // widest canvas ever drawn (zoomed pages are re-drawn up to this)
  function pdfViewOpen(box, pdf, doc) {
    pdfViewClose();
    const v = pdfView = {pdf, doc, box, pages:[], queue:Promise.resolve(), observer:null, baseWidth:Math.min(box.clientWidth || window.innerWidth, 900)};
    return pdf.getPage(1).then(first => {
      const vp1 = first.getViewport({scale:1}), aspect = vp1.height / vp1.width;
      for (let i = 1; i <= pdf.numPages; i++) {
        const wrap = document.createElement('div'); wrap.className = 'm-pdf-page'; wrap.style.aspectRatio = '1 / ' + aspect.toFixed(4);
        wrap.setAttribute('aria-label', 'Page ' + i + ' of ' + pdf.numPages); wrap.dataset.page = String(i);
        const label = document.createElement('span'); label.className = 'm-pdf-num'; label.textContent = i + ' / ' + pdf.numPages; wrap.appendChild(label);
        box.appendChild(wrap); v.pages.push({n:i, wrap, canvas:null, drawnAt:0, near:false});
      }
      v.observer = new IntersectionObserver(entries => {
        for (const e of entries) {
          const pg = v.pages[Number(e.target.dataset.page) - 1]; if (!pg) continue;
          pg.near = e.isIntersecting;
          if (pg.near) pdfDraw(v, pg); else pdfRelease(pg);
        }
      }, {rootMargin:'150% 0px'});
      v.pages.forEach(pg => v.observer.observe(pg.wrap));
    });
  }
  function pdfDraw(v, pg) {
    const zoom = (v.doc && v.doc.zoom) || 1;
    if (pg.canvas && pg.drawnAt === zoom) return;
    v.queue = v.queue.then(async () => {
      if (pdfView !== v || !pg.near) return;
      const z = (v.doc && v.doc.zoom) || 1;
      if (pg.canvas && pg.drawnAt === z) return;
      const page = await v.pdf.getPage(pg.n);
      const vp0 = page.getViewport({scale:1}), ratio = Math.min(window.devicePixelRatio || 1, 2);
      const px = Math.min(PDF_MAX_PX, v.baseWidth * ratio * z), vp = page.getViewport({scale:px / vp0.width});
      const c = document.createElement('canvas'); c.width = Math.floor(vp.width); c.height = Math.floor(vp.height);
      await page.render({canvasContext:c.getContext('2d', {alpha:false}), viewport:vp}).promise;
      page.cleanup();
      if (pdfView !== v || !pg.near) { c.width = c.height = 0; return; }
      pg.wrap.style.aspectRatio = vp0.width.toFixed(2) + ' / ' + vp0.height.toFixed(2);
      if (pg.canvas) { pg.canvas.width = pg.canvas.height = 0; pg.canvas.remove(); }
      pg.wrap.prepend(c); pg.canvas = c; pg.drawnAt = z;
    }).catch(() => {});
  }
  function pdfRelease(pg) { if (pg.canvas) { pg.canvas.width = pg.canvas.height = 0; pg.canvas.remove(); pg.canvas = null; pg.drawnAt = 0; } }
  function pdfRezoom() { const v = pdfView; if (v) v.pages.forEach(pg => { if (pg.near) pdfDraw(v, pg); }); }
  function pdfViewClose() {
    const v = pdfView; pdfView = null; if (!v) return;
    if (v.observer) v.observer.disconnect();
    v.pages.forEach(pdfRelease);
    try { v.pdf.destroy(); } catch (e) {}
  }

  /* --------------------------------------------------------------------------------------------- app */
  const app = createApp({
    data: () => ({
      boot:'loading', bootError:'', bootOffline:false, signedOut:false, me:null, route:{name:'work', a:'', b:''}, tab:'work', history:0,
      work:{busy:false, error:'', sections:[], none:false, at:null},
      bd:null, home:{counts:{}, recent:[], filter:'mine'}, modSheet:'', newSheet:false, svcQ:'', pendingAct:null,
      cards:{list:[], sso:{}}, apvM:{leave:false, travel:false, hr:false, waiting:0},   // v4.9.6: the desktop Home cards (api.php?action=services) and Leave / Travel approver flags
      budget:{year:new Date().getFullYear(), filter:'unreleased', data:null, busy:false, error:''},
      cal:{mode:'month', date:'', sel:'', events:[], facilities:[], fac:'', busy:false, error:'', serial:0},
      dm:{state:'', me:null, error:'', at:0},
      dml:{queue:'', label:'', rows:[], total:0, page:1, more:false, busy:false, error:'', q:'', timer:null, pick:false, picked:[], area:'', tab:'', filter:''},
      pf:{mod:'', byModule:{}, devices:[], devBusy:'', devError:'', hist:[], histPage:1, histMore:false, histBusy:false, quiet:{on:true, from:'21:00', to:'06:00'}, quietBusy:false, quietNote:'', quietError:'', newVer:false, verAt:0},
      mx:{state:'', unread:0, reactions:['👍','❤️','😂','😮','😢','🙏'], editMinutes:15, prefs:{hidePreview:true}, photos:{}, buzz:null, buzzing:false}, mxAt:null, mxMentions:[], photoBusy:false,
      mxl:{rows:[], q:'', busy:false}, mxc:{id:0, info:{members:[]}, msgs:[], more:false, typing:[], since:'', sel:0, text:'', reply:null, edit:null, sending:false, readUpTo:0, pins:[], pinsOpen:false, failed:null},
      mxWant:'', mxSeenBox:null, mxTouch:null,
      mxn:{kind:'direct', q:'', hits:[], picked:[], title:'', busy:false, error:''}, mxTimer:null, mxListTimer:null, mxTypedAt:0, mxPoll:null,
      tk:{state:'', me:null, counts:{}, statuses:{}, rules:{}, today:'', divisions:[]},
      tkl:{scope:'mine', when:'today', rows:[], total:0, page:1, more:false, busy:false, q:'', error:'', timer:null},
      tkd:{id:0, data:null, busy:false, text:'', sub:''}, tkx:{anchor:'', hist:false, files:[], at:[], waitOpen:false, waitNote:'', ups:false}, pjs:{rows:[], busy:false}, pv:{id:0, data:null, tab:'list', busy:false, add:{}, closed:{}, done:false}, tkn:{}, tkHits:[], tkc:{from:'', to:'', data:null, busy:false},
      TK_DOW,
      dmc:{}, dmm:{rows:[], page:1, more:false, busy:false, q:'', id:0, cur:{}, msgs:[], text:'', sending:false, loading:false, people:[], pq:'', to:null, code:'', first:''}, dmmTimer:null,
      dmd:{code:'', data:null, busy:false, error:''}, dmNotice:null, dmQ:'', dmOffices:null,
      dmS:{q:'', rows:[], total:0, page:1, more:false, busy:false, error:'', timer:null}, dmLk:null, dmJr:{code:'', data:null}, dmIns:{tab:'board', period:90, init:null, cache:{}, busy:false, error:''}, dmApi:null, dmn:null, dmPay:{q:'', period:365, exact:false, data:null, busy:false, error:'', timer:null},
        dmRep:{kind:'', tab:'', from:'', to:'', data:null, busy:false, error:''}, dmAdm:{tab:'dashboard', stats:null, rows:[], total:0, more:false, page:1, q:'', filter:'', kind:'admin', offices:null, idx:null, busy:false, error:''}, dmSlip:{text:'', busy:false, error:''},
      td:{member:false, data:null, busy:false, error:''},
      scan:{on:false, error:'', note:''}, fbInit:null, joSettings:null,
      search:{q:'', busy:false, groups:[], error:'', timer:null, serial:0},
      list:{module:'', tab:'', label:'', rows:[], total:0, page:1, more:false, busy:false, error:'', q:'', timer:null, pick:false, picked:[]},
      alerts:{rows:[], busy:false, error:'', unread:0},
      rec:{module:'', id:0, data:null, busy:false, error:'', tab:'summary'},
      dtr:{period:'', rows:[], busy:false, error:'', q:'', show:'missing', picked:[], dtr:0, ar:0, total:0},
      sheet:null, // {title, kind, step:'form'|'review'|'saving'|'done'|'checking'|'error', fields, values, error, message, run, review, command}
      doc:null,   // {title, state:'loading'|'pdf'|'image'|'frame'|'nopdf'|'error', url, pages, error}
      notif:{loaded:false, busy:'', error:'', note:'', on:false, vapidKey:'', devices:[], prefs:[], support:{}, thisDevice:'', https:true},
      curtain:false, signedOutMsg:'',
      arInit:null, toastMsg:'', toastT:null, online:navigator.onLine, textBig:keep.get('text') === 'big',
      standalone:window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true,
      install:{visible:false, canPrompt:false, installedHint:false}, info:null,
      actv:{mod:'', rows:[], busy:false, error:'', page:1, more:false},
      users:{q:'', rows:[], total:0, page:1, busy:false, error:'', timer:null, status:''},
      ued:{data:null, form:null, busy:false, error:''},
      sound:{on:keep.get('sound') === '1'},
      arTrack:{busy:false, error:''}, printPick:{docs:[], voucher:''}, joRemarks:'',
    }),
    computed: {
      mods() { return (this.me && this.me.modules) || {}; },
      initials() { const n = (this.me?.user?.name || '').split(/\s+/).filter(Boolean); return ((n[0] || '?')[0] + (n.length > 1 ? n[n.length - 1][0] : '')).toUpperCase(); },
      isIos() { return /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); },
      R() { return this.rec.data || {}; },
      title() {
        const r = this.route.name;
        if (r === 'list') return this.list.label || 'List';
        if (r === 'rec') return this.rec.module === 'ar' ? (this.R.request?.ReferenceNo || 'Donation') : this.rec.module === 'fb' ? (this.R.request?.TrackingNo || 'Booking') : (this.R.Number || 'Job order');
        if (r === 'user') return this.ued.data ? this.ued.data.full_name : 'User';
        if (r === 'dmq') return this.dml.label || 'Documents';
        if (r === 'dt') return this.route.a || 'Document';
        if (r === 'mxl') return 'Chats';
        if (r === 'mxc') return this.mxc.info.title || 'Chat';
        if (r === 'mxi') return 'Details';
        if (r === 'mxn') return this.mxn.kind === 'group' ? 'New group' : this.mxn.kind === 'add' ? 'Add people' : 'New message';
        if (r === 'tkl') return TK_SCOPE[this.tkl.scope] || 'Tasks';
        if (r === 'pjl') return 'All projects';
        if (r === 'pjv') return (this.pv.data && this.pv.data.project.name) || 'Project';
        if (r === 'tkd') return 'Task';
        if (r === 'tkn') return 'New task';
        if (r === 'tkc') return 'Compliance';
        if (r === 'dmsg') return 'Messages';
        if (r === 'dmsgn') return 'New message';
        if (r === 'dmnew') return 'New document';
        if (r === 'dmpay') return 'Payee lookup';
        if (r === 'dmslip') return 'Slips';
        if (r === 'dmts') return this.route.a === 'dash' ? 'Tracking Dashboard' : 'Track Document';
        if (r === 'dmrep') return this.dmRepLabel() || (this.route.a === 'reports' ? 'Reports' : 'Analytics');
        if (r === 'dmadm') return 'Administration';
        if (r === 'dmsgt') return this.dmm.cur.name || 'Message';
        return {work:'My work', search:'Search', modules:'Modules', alerts:'Alerts', me:'Me', dtr:'DTR & AR', activity:'Activity', users:'Users & access', services:'All services', budget:'Budget & vouchers', calendar:'Facility schedule', dmts:'Document tracking', today:'Today', dmins:'Document insights'}[r] || 'PGR-WORKSPACE';
      },
      isRoot() { return ['work', 'search', 'services', 'alerts', 'me'].includes(this.route.name); },
      /* ---------------- Home (GCash-style): welcome card, service icons, then the feed */
      greeting() { const h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'; },
      todayLabel() { return new Intl.DateTimeFormat('en-PH', {weekday:'short', month:'short', day:'numeric'}).format(new Date()); },
      firstName() { const n = (this.me?.user?.name || '').trim().split(/\s+/)[0] || ''; return n ? n[0].toUpperCase() + n.slice(1).toLowerCase() : ''; },
      needTotal() { return this.work.sections.reduce((t, s) => t + (+s.total || 0), 0) + this.dmIncoming + (this.tkOk ? (+this.tk.counts.today || 0) + (+this.tk.counts.overdue || 0) : 0); },
      mxMemberNames() { return (this.mxc.info.members || []).map(p => String(p.name || '')).filter(Boolean).slice().sort((a, b) => b.length - a.length); },
      dmOk() { return this.dm.state === 'ok' && !!this.dm.me; },
      tkOk() { return this.tk.state === 'ok'; },
      tkWhen() { return TK_WHEN[this.tkl.scope] || []; },
      /* My tasks (To do): Overdue · Today · Upcoming (7 days) · Later — the same tasks, grouped by when they are due */
      tkGroups() {
        if (this.tkl.scope !== 'mine' || this.tkl.when !== 'open') return [{key:'all', name:'', rows:this.tkl.rows}];
        const today = this.tk.today, week = new Date(new Date(today + 'T00:00:00').getTime() + 7 * 864e5).toISOString().slice(0, 10);
        const g = [{key:'over', name:'Overdue', rows:[]}, {key:'today', name:'Today', rows:[]}, {key:'soon', name:'Upcoming', rows:[]}, {key:'later', name:'Later', rows:[]}];
        for (const t of this.tkl.rows) g[t.status === 'missed' || t.due < today ? 0 : t.due === today ? 1 : t.due <= week ? 2 : 3].rows.push(t);
        return g.filter(x => x.rows.length);
      },
      pjGroups() {
        const d = this.pv.data; if (!d) return [];
        const tasks = d.tasks.filter(t => this.pv.done || t.status !== 'done');
        const out = d.sections.map(s => ({key:'s' + s.id, id:s.id, name:s.name, tasks:tasks.filter(t => t.sectionId === s.id)}));
        const none = tasks.filter(t => !t.sectionId || !d.sections.some(x => x.id === t.sectionId));
        if (none.length || !out.length) out.unshift({key:'s0', id:0, name:'No section', tasks:none});
        return out;
      },
      tkT() { return this.tkd.data; },
      dmIncoming() { return this.dmOk ? (+this.dm.me.counts.incoming || 0) : 0; },
      needChips() {
        const by = {ar:0, fb:0, jo:0}; this.work.sections.forEach(s => { by[s.module] = (by[s.module] || 0) + (+s.total || 0); });
        return [['ar', by.ar, by.ar === 1 ? 'donation' : 'donations'], ['fb', by.fb, by.fb === 1 ? 'booking' : 'bookings'], ['jo', by.jo, by.jo === 1 ? 'job order item' : 'job order items'],
          ['dm', this.dmIncoming, this.dmIncoming === 1 ? 'incoming document' : 'incoming documents']].filter(x => x[1] > 0);
      },
      canCreate() { const m = this.mods; return !!((m.ar && (m.ar.roles.includes('staff') || m.ar.admin)) || (m.fb && (m.fb.roles.some(r => ['staff','suboffice'].includes(r)) || m.fb.admin)) || (m.jo && (m.jo.roles.includes('staff') || m.jo.admin))); },
      createOptions() {
        const m = this.mods, o = [];
        if (m.ar && (m.ar.roles.includes('staff') || m.ar.admin)) o.push({label:'New donation request', sub:'Record a letter received', icon:'i-new', desk:'new-request'});
        if (m.fb && (m.fb.roles.some(r => ['staff','suboffice'].includes(r)) || m.fb.admin)) o.push({label:'Record a facility booking', sub:'Request received at the office', icon:'i-cal', desk:'fb-calendar'});
        if (m.jo && (m.jo.roles.includes('staff') || m.jo.admin)) o.push({label:'New job order', sub:'Draft orders for one or more people', icon:'i-jo', desk:'jo-orders'});
        return o;
      },
      /** Every service the person may open, grouped by module — the phone version of the desktop menu. */
      svcGroups() {
        if (!this.me) return [];
        const has = (m, k) => (this.me.lists[m] || []).some(x => x.key === k), c = this.home.counts, M = this.mods, G = [];
        const it = (o) => o;
        if (M.ar) { const staff = M.ar.roles.includes('staff') || M.ar.admin;
          G.push({key:'ar', label:'Donations', icon:'i-gift', cls:'h-ar', items:[
            staff && it({id:'ar-new', label:'New request', icon:'i-new', desk:'new-request'}),
            has('ar','all') && it({id:'ar-all', label:'All requests', icon:'i-list', route:'list/ar/all'}),
            has('ar','for_approval') && it({id:'ar-appr', label:'For approval', icon:'i-approve', route:'list/ar/for_approval', badge:c['ar.for_approval']}),
            has('ar','received') && it({id:'ar-send', label:'To send', icon:'i-send', route:'list/ar/received', badge:c['ar.received']}),
            has('ar','returned') && it({id:'ar-ret', label:'Returned', icon:'i-return', route:'list/ar/returned', badge:c['ar.returned']}),
            has('ar','approved') && it({id:'ar-ok', label:'Approved', icon:'i-flag', route:'list/ar/approved', badge:c['ar.approved']}),
            has('ar','processing') && it({id:'ar-proc', label:'Processing', icon:'i-box', route:'list/ar/processing', badge:c['ar.processing']}),
            has('ar','completed') && it({id:'ar-done', label:'Completed', icon:'i-done', route:'list/ar/completed'}),
            it({id:'ar-budget', label:'Budget', icon:'i-wallet', route:'budget'}),
            it({id:'ar-act', label:'Activity', icon:'i-chart', route:'activity/ar'}),
          ].filter(Boolean)}); }
        if (M.fb) { const staff = M.fb.roles.some(r => ['staff','suboffice'].includes(r)) || M.fb.admin;
          G.push({key:'fb', label:'Facility Scheduler', short:'Facilities', icon:'i-building', cls:'h-fb', items:[
            it({id:'fb-cal', label:'Calendar', icon:'i-cal', route:'calendar'}),
            has('fb','new') && it({id:'fb-new', label:'New requests', short:'Bookings', icon:'i-inbox', route:'list/fb/new', badge:c['fb.new']}),
            has('fb','payment') && it({id:'fb-pay', label:'Awaiting payment', short:'Payments', icon:'i-pay', route:'list/fb/payment', badge:c['fb.payment']}),
            has('fb','approval') && it({id:'fb-appr', label:'For approval', icon:'i-approve', route:'list/fb/approval', badge:c['fb.approval']}),
            has('fb','changes') && it({id:'fb-chg', label:'Cancel / move', icon:'i-swap', route:'list/fb/changes', badge:c['fb.changes']}),
            has('fb','confirmed') && it({id:'fb-up', label:'Upcoming', icon:'i-flag', route:'list/fb/confirmed'}),
            has('fb','past') && it({id:'fb-past', label:'Past', icon:'i-history', route:'list/fb/past'}),
            staff && it({id:'fb-rec', label:'Record booking', icon:'i-new', desk:'fb-calendar'}),
            it({id:'fb-act', label:'Activity', icon:'i-chart', route:'activity/fb'}),
          ].filter(Boolean)}); }
        if (M.jo) {
          G.push({key:'jo', label:'Job Orders', icon:'i-jo', cls:'h-jo', items:[
            has('jo','active') && it({id:'jo-active', label:'Active orders', icon:'i-jo', route:'list/jo/active'}),
            has('jo','approval') && it({id:'jo-appr', label:'For approval', icon:'i-approve', route:'list/jo/approval', badge:c['jo.approval']}),
            has('jo','drafts') && it({id:'jo-drafts', label:'Drafts', icon:'i-new', route:'list/jo/drafts', badge:c['jo.drafts']}),
            has('jo','approved') && it({id:'jo-ok', label:'Approved', icon:'i-sign', route:'list/jo/approved'}),
            has('jo','ending') && it({id:'jo-end', label:'Ending soon', icon:'i-hourglass', route:'list/jo/ending', badge:c['jo.ending']}),
            this.canDtr && it({id:'jo-dtr', label:'DTR & AR', icon:'i-dtr', route:'dtr', badge:c['jo.dtr']}),
            it({id:'jo-act', label:'Activity', icon:'i-chart', route:'activity/jo'}),
          ].filter(Boolean)}); }
        if (this.mx.state === 'ok') G.unshift({key:'mx', label:'Chats', icon:'i-chat', cls:'h-mx', items:[
            {id:'mx-chats', label:'Chats', icon:'i-chat', route:'chat', badge:this.mx.unread},
            {id:'mx-new', label:'New message', icon:'i-new', route:'chat/new'},
            {id:'mx-group', label:'New group', icon:'i-people', route:'chat/group'}]});
        if (this.tkOk) { const t = this.tk.counts || {}, me = this.tk.me || {};
          G.unshift({key:'tk', label:'Projects', icon:'i-done', cls:'h-tk', items:[
            {id:'prj-mine', label:'My tasks', icon:'i-done', route:'tk', badge:(+t.today || 0) + (+t.overdue || 0)},
            {id:'prj-upd', label:'Task updates', short:'Updates', icon:'i-inbox', route:'tk/l/' + (+t.updatesMine || !(+t.updates) ? 'mine' : +t.updatesAssigned ? 'assigned' : +t.updatesMonitoring ? 'monitoring' : 'team') + '/updates', badge:t.updates},
            {id:'prj-new', label:'New task', icon:'i-new', route:'tk/new'},
            {id:'prj-assigned', label:'Assigned by me', icon:'i-send', route:'tk/l/assigned/' + (+t.updatesAssigned ? 'updates' : 'open'), badge:(+t.assignedMissed || 0) + (+t.updatesAssigned || 0)},
            ...((me.head || me.super) ? [{id:'prj-team', label:'My division', icon:'i-people', route:'tk/l/team/' + (+t.updatesTeam ? 'updates' : 'open'), badge:(+t.teamMissed || 0) + (+t.updatesTeam || 0)}] : []),
            {id:'prj-projects', label:'All projects', icon:'i-list', route:'pj'},
            {id:'prj-mon', label:'Monitoring', icon:'i-people', route:'tk/l/monitoring/' + (+t.updatesMonitoring ? 'updates' : 'open'), badge:(+t.monitoring || 0) + (+t.updatesMonitoring || 0)},
            {id:'prj-comp', label:'Compliance', icon:'i-chart', route:'tk/comp'}]}); }
        if (this.dmOk) { const n = this.dm.me.counts;
          G.push({key:'dm', label:'Tracking System', short:'Tracking', icon:'i-route', cls:'h-dm', items:[
            {id:'dm-create', label:'Create Document', icon:'i-list', route:'dmnew'},
            {id:'dm-track', label:'Track Document', icon:'i-scan', route:'dmts/track'},
            {id:'dm-msg', label:'Messages', icon:'i-chat', route:'dmsg', badge:this.dmc.unread},
            {id:'dm-my-c', label:'My Documents · Created', icon:'i-list', route:'dl/my/created'},
            {id:'dm-my-p', label:'My Documents · Processing', icon:'i-list', route:'dl/my/processing', badge:this.dmc.myProcessing},
            {id:'dm-my-x', label:'My Documents · Completed', icon:'i-list', route:'dl/my/completed'},
            {id:'dm-my-t', label:'My Documents · Transferred', icon:'i-doc-out', route:'dl/my/transferred', badge:this.dmc.myTransferPending},
            {id:'dm-office-c', label:this.dmOfficeDocs() + ' · Created', icon:'i-list', route:'dl/office/created'},
            {id:'dm-office-p', label:this.dmOfficeDocs() + ' · Processing', icon:'i-list', route:'dl/office/processing', badge:this.dmc.officeProcessing},
            {id:'dm-office-x', label:this.dmOfficeDocs() + ' · Completed', icon:'i-list', route:'dl/office/completed'},
            {id:'dm-in', label:'Action Requests · Incoming (alert: 48 working hours)', icon:'i-doc-in', route:'dl/queue/incoming', badge:(+(this.dmc.incoming || 0)) || n.incoming},
            {id:'dm-pend', label:'Action Requests · Pending', icon:'i-office', route:'dl/queue/pending', badge:this.dmc.pending},
            {id:'dm-rel', label:'Action Requests · Released (alert: 48 working hours)', icon:'i-doc-out', route:'dl/queue/released', badge:this.dmc.awaiting},
            {id:'dm-act-i', label:'My Actions · Incoming', icon:'i-doc-in', route:'dl/act/incoming', badge:this.dmc.transferIncoming},
            {id:'dm-act-p', label:'My Actions · Pending', icon:'i-office', route:'dl/act/pending', badge:this.dmc.myPending},
            {id:'dm-act-x', label:'My Actions · Released', icon:'i-doc-out', route:'dl/act/released'},
            {id:'dm-act-t', label:'My Actions · Transferred', icon:'i-doc-out', route:'dl/act/transferred'},
            {id:'dm-ins', label:'Insights', icon:'i-chart', route:'dmins'}]}); }   // v3.29: every DMTS user, as on the web (own office; the server limits the tabs)
        if (this.isSA()) G.push({key:'og', label:'Administration', icon:'i-users', cls:'h-og', items:[
          this.adminCan('users') && {id:'og-users', label:'Users & Access Rights', icon:'i-users', route:'users'},
          this.adminCan('audit') && {id:'og-sign', label:'Sign-in history', icon:'i-history', route:'activity/og'},
          {id:'og-desk', label:'Full workspace', icon:'i-desk', desk:''},
        ].filter(Boolean)});
        // v4.9.6: every system and work app of the desktop Home, from the same server list (module rights, OG Workspace account, Administration gate).
        // Screens the phone has itself (Projects, Chats, Tracking, Today) open here; the others open the full workspace (desk) or the other system.
        const L = this.cards.list || [], hasCard = k => L.some(c => c.key === k);
        const W = [
          {id:'w-dtr', label:'My DTR', icon:'i-dtr', desk:'dtr'},
          hasCard('meet') && {id:'w-meet', label:'Meetings', icon:'i-users', desk:'meetings'},   // v5.4.1: video meetings (opens the Meetings screen of the workspace)
          hasCard('leave') && {id:'w-leave', label:'Leave Request', short:'Leave', icon:'i-cal', desk:'leave'},
          hasCard('travel') && {id:'w-travel', label:'Travel Request', short:'Travel', icon:'i-send', desk:'travel'},
          (this.apvM.leave || this.apvM.travel || this.apvM.hr) && {id:'w-apv', label:'Approvals', icon:'i-approve', desk:'wf-approvals', badge:this.apvM.waiting},
          hasCard('today') && (this.td.member ? {id:'w-today', label:'Today', icon:'i-cal', route:'today'} : {id:'w-today', label:'Today', icon:'i-cal', desk:'today'}),
          hasCard('projects') && !this.tkOk && {id:'w-prj', label:'Projects', icon:'i-done', desk:'prj-mine'},
          hasCard('directory') && {id:'w-dir', label:'Directory', icon:'i-users', desk:'directory'},
          hasCard('profile') && {id:'w-prof', label:'My Profile', icon:'i-people', desk:'profile'},
        ].filter(Boolean);
        if (L.length) G.unshift({key:'wk', label:'My work', icon:'i-dtr', cls:'h-og', items:W});
        const SYS = {attendance:['Attendance Certificate', 'i-sign'], tracking:['Tracking System', 'i-route'], pto_cheque:['PTO Cheque Inquiry', 'i-wallet'], it_support:['IT Support', 'i-chat'],
          id:['ID Request', 'i-flag'], og:['OG Workspace', 'i-office'], pto_sms:['PTO SMS', 'i-inbox'], dmts:['DMTS', 'i-route'], admin:['Administration', 'i-gear']};
        const S = L.filter(c => SYS[c.key] && !(c.key === 'tracking' && this.dmOk) && !(c.key === 'admin' && this.isSA())).map(c => {
          const o = {id:'s-' + c.key, label:SYS[c.key][0], icon:SYS[c.key][1]};
          if (c.key === 'it_support') return {...o, desk:'it-support'};   // IT Support opens inside the workspace (as on the desktop)
          if (c.kind === 'internal') return {...o, desk:c.view || ''};
          if (c.kind === 'handoff') return c.post ? {...o, sso:c.to || c.key} : {...o, url:c.url};
          return {...o, url:c.url};
        }).filter(o => o.desk !== undefined || o.sso || o.url);
        if (S.length) { const at = G.findIndex(g => g.key === 'og'); G.splice(at < 0 ? G.length : at, 0, {key:'sy', label:'Systems', icon:'i-route', cls:'h-og', items:S}); }
        return G;
      },
      /** Up to 12 icons on Home: each module's own icon (opens its services) and its most used pages. */
      homeGrid() {
        const G = this.svcGroups, by = k => G.find(g => g.key === k), out = [];
        const pick = (g, id, short) => { const x = g && g.items.find(i => i.id === id); if (x) out.push(short ? {...x, label:x.short || x.label} : x); };
        const tile = (g, label) => { if (g) out.push({id:'mod-'+g.key, label:label || g.label, icon:g.icon, sheet:g.key, }); };
        const ar = by('ar'), fb = by('fb'), jo = by('jo'), og = by('og'), dm = by('dm'), tk = by('tk'), M = this.mods;
        if (this.td.member) out.push({id:'today', label:'Today', icon:'i-cal', route:'today'});
        const mxg = by('mx'); if (mxg) pick(mxg, 'mx-chats');
        { const w0 = by('wk'); if (w0) pick(w0, 'w-meet'); }   // v5.4.1: Meetings on Home
        if (tk) { pick(tk, 'prj-mine'); if (+(this.tk.counts || {}).updates) pick(tk, 'prj-upd', true); pick(tk, 'prj-new'); }
        if (ar) { tile(ar); pick(ar, M.ar.roles.includes('approver') ? 'ar-appr' : 'ar-send'); pick(ar, 'ar-proc'); pick(ar, 'ar-budget'); }
        if (dm) { tile(dm, 'Tracking'); pick(dm, 'dm-in'); pick(dm, 'dm-pend'); pick(dm, 'dm-track'); }
        if (fb) { pick(fb, 'fb-cal'); pick(fb, M.fb.roles.includes('approver') && !M.fb.roles.includes('staff') ? 'fb-appr' : 'fb-new', true); pick(fb, 'fb-pay', true); tile(fb, 'Facilities'); }
        if (jo) { tile(jo); pick(jo, M.jo.roles.includes('approver') ? 'jo-appr' : 'jo-drafts'); pick(jo, this.canDtr ? 'jo-dtr' : 'jo-ok'); pick(jo, 'jo-end'); }
        if (og) pick(og, 'og-users');
        const wk = by('wk'), sy = by('sy');   // v4.9.6
        if (wk) { pick(wk, 'w-dtr'); if (+this.apvM.waiting) pick(wk, 'w-apv'); pick(wk, 'w-leave', true); pick(wk, 'w-travel', true); }
        if (sy) tile(sy, 'Systems');
        if (G.length === 1) G[0].items.forEach(i => { if (out.length < 8 && !out.some(o => o.id === i.id)) out.push(i); });
        return out.slice(0, 12);
      },
      svcFiltered() {
        const q = this.svcQ.trim().toLowerCase();
        return this.svcGroups.map(g => ({...g, items:g.items.filter(i => !q || (i.label + ' ' + g.label).toLowerCase().includes(q))})).filter(g => g.items.length);
      },
      sheetGroup() { return this.svcGroups.find(g => g.key === this.modSheet) || null; },
      /** The feed under the icons: what needs me first, then recent items. */
      feedAll() {
        const WHY = {'ar.for_approval':'waiting for your approval', 'ar.returned':'returned for correction', 'ar.received':'to send for approval', 'ar.approved':'approved · needs a voucher',
          'fb.approval':'waiting for approval', 'fb.changes':'asks to cancel or move', 'fb.new':'new request', 'fb.payment':'awaiting payment', 'jo.approval':'waiting for approval', 'jo.drafts':'draft'};
        const ACT = {'ar.for_approval':['Review', ''], 'ar.returned':['Open to fix', ''], 'ar.received':['Send for approval', 'submit'], 'ar.approved':['Open', ''],
          'fb.approval':['Approve', 'approve'], 'fb.changes':['Decide', ''], 'fb.new':['Endorse for payment', 'endorse'], 'fb.payment':['Record payment', 'payment'],
          'jo.approval':['Approve', 'approve'], 'jo.drafts':['Send for approval', 'submit']};
        const mine = [];
        for (const s of this.work.sections) {
          const k = s.module + '.' + s.key;
          if (s.key === 'dtr') { mine.push({key:'dtr', module:'jo', group:true, title:'DTR & accomplishment reports', what:'this month', sub:s.note || '', steps:[], primary:{label:'Open DTR & AR', route:'dtr'}, mine:true}); continue; }
          if (s.module === 'jo' && s.key === 'approval' && s.total > 1) {
            mine.push({key:'joappr', module:'jo', group:true, title:s.total + ' job orders', what:'waiting for approval', sub:s.rows.slice(0, 3).map(r => r.title).join(', ') + (s.total > 3 ? ' and ' + (s.total - 3) + ' more' : ''),
              steps:[{state:'done'}, {state:'next', label:'Approval'}, {state:'todo'}], primary:{label:'Review ' + s.total, route:'list/jo/approval'}, mine:true}); continue; }
          s.rows.slice(0, 4).forEach(r => {
            let a = ACT[k] || ['Open', ''];
            if (k === 'fb.new' && r.gov) a = ['Review', ''];
            mine.push({...r, key:r.module + r.id, what:WHY[k] || r.statusLabel, mine:true, primary:{label:a[0], act:a[1]}, secondary:r.module === 'ar' ? {label:'Letter', tab:'docs'} : null});
          });
          if (s.total > 4) mine.push({key:'more' + k, module:s.module, group:true, title:'+' + (s.total - 4) + ' more', what:WHY[k] || '', sub:s.title, steps:[], primary:{label:'See all ' + s.total, route:'list/' + s.module + '/' + s.key}, mine:true});
        }
        if (this.dmIncoming) mine.unshift({key:'dmin', module:'dm', group:true, title:this.dmIncoming + ' document' + (this.dmIncoming === 1 ? '' : 's'), what:'sent to ' + this.dm.me.office + ' (DMTS)',
          sub:'Receive them when they reach the office', steps:[], primary:{label:'Open incoming', route:'dmts/q/incoming'}, mine:true});
        const seen = new Set(mine.map(x => x.module + x.id));
        const recent = this.home.recent.filter(r => !seen.has(r.module + r.id)).map(r => ({...r, key:'r' + r.module + r.id, what:r.statusLabel, mine:false, primary:{label:'Open', act:''}}));
        return {mine, all:mine.concat(recent)};
      },
      feedItems() {
        const f = this.home.filter, A = this.feedAll;
        if (f === 'mine') return A.mine;
        if (f === 'all') return A.all;
        return A.all.filter(x => x.module === f);
      },
      feedPills() {
        const p = [['mine', 'Needs me' + (this.feedAll.mine.length ? ' · ' + this.needTotal : '')], ['all', 'Everything']];
        if (this.mods.ar) p.push(['ar', 'Donations']); if (this.mods.fb) p.push(['fb', 'Facilities']); if (this.mods.jo) p.push(['jo', 'Job orders']); if (this.dmIncoming) p.push(['dm', 'Documents']);
        return p;
      },
      recActions() {
        const al = (this.R.allowed || []), m = this.rec.module, out = [];
        if (m === 'ar') {
          const A = {submit:['Send for approval', 'primary'], approve:['Approve', 'primary'], return:['Return', ''], decline:['Decline', 'danger'], release:['Mark released', 'primary'],
            complete:['Close request', ''], retract:['Retract release', 'danger'], cancel:['Cancel request', 'danger']};
          for (const k of Object.keys(A)) if (al.includes(k)) out.push({key:k, label:A[k][0], cls:A[k][1]});
        } else if (m === 'fb') {
          const A = {endorse:['Endorse for payment', 'primary'], approve:['Approve', 'primary'], payment:['Record payment', 'primary'], extend:['Extend deadline', ''], decline:['Decline', 'danger'], cancel:[this.R.request?.Kind === 'block' ? 'Remove block' : 'Cancel booking', 'danger']};
          for (const k of Object.keys(A)) if (al.includes(k)) out.push({key:k, label:A[k][0], cls:A[k][1]});
        } else if (m === 'jo') {
          const A = {approve:['Approve', 'primary'], return:['Return to draft', ''], submit:['Send for approval', 'primary']};
          for (const k of Object.keys(A)) if (al.includes(k)) out.push({key:k, label:A[k][0], cls:A[k][1]});
          // the same buttons as the desktop order panel (the server checks each one again)
          const R = this.R, M = this.mods.jo || {roles:[]}, staff = M.roles.includes('staff') || M.admin, appr = M.roles.includes('approver') || M.admin;
          if (R.Status === 'draft' && staff) out.push({key:'delete', label:'Delete draft', cls:'danger'});
          if (R.Status === 'signed' && (staff || appr)) {
            if (staff) out.push({key:'renew', label:'Draft renewal', cls:out.some(a => a.cls === 'primary') ? '' : 'primary'});
            if (R.SignatureMode === 'pending' && this.joSettings?.has_cert && (appr || M.admin)) out.push({key:'sign', label:'Sign now', cls:''});
            if (!R.HasPdf && !R.IsImported) out.push({key:'pdf', label:'Generate PDF', cls:''});
            out.push({key:'end', label:'End early', cls:''});
            out.push({key:'cancelOrder', label:'Cancel order', cls:'danger'});
          }
        }
        return out;
      },
      primaryActions() { return this.recActions.filter(a => a.cls === 'primary').slice(0, 1); },
      moreActions() { const p = this.primaryActions[0]; return this.recActions.filter(a => a !== p); },
      recTabs() {
        const m = this.rec.module, R = this.R;
        if (m === 'ar') {
          const later = ['approved', 'processing', 'completed'].includes(R.request?.Status);
          return [['summary', 'Summary'], ...(this.arDmtsOn && (later || R.request?.DmtsTrackingNo) ? [['track', 'DMTS track']] : []),
            ['docs', 'Documents' + (R.attachments?.length ? ' · ' + R.attachments.length : '')], ['vouchers', 'Vouchers' + (this.activeVouchers.length ? ' · ' + this.activeVouchers.length : '')],
            ...(later ? [['print', 'Print forms']] : []), ['history', 'History']];
        }
        if (m === 'fb') return [['summary', 'Summary'], ['docs', 'Files' + (R.attachments?.length ? ' · ' + R.attachments.length : '')], ['mail', 'Emails' + (R.mail?.length ? ' · ' + R.mail.length : '')], ['history', 'History']];
        return [['summary', 'Summary'], ['person', 'Person'], ['remarks', 'Remarks'], ['history', 'History']];
      },
      activeVouchers() { return (this.R.vouchers || []).filter(v => v.Status === 'issued'); },
      arDmtsOn() { return !!((this.arInit && this.arInit.dmts && this.arInit.dmts.enabled) || (this.R.dmts && this.R.dmts.enabled)); },
      arDmts() { const d = this.R.dmts; return (d && d.live && !d.live.error) ? d.live : null; },
      arDmtsError() { const d = this.R.dmts; return d && d.live && d.live.error ? d.live.error : ''; },
      arStaff() { const a = this.mods.ar; return !!a && a.roles.includes('staff'); },
      arCanUpload() { const a = this.mods.ar; return !!a && (a.roles.includes('staff') || a.roles.includes('approver')); },
      /** 0 Created · 1 In process · 2 Cheque · 3 Completed — the stages of the DMTS tracking page. */
      arStage() {
        const r = this.R.request || {}, L = this.arDmts, st = String(L ? L.status : r.DmtsStatus || '').toUpperCase(), cheque = L ? (L.cheque || '') : String(r.DmtsCheque || '');
        const vs = this.activeVouchers;
        if (st === 'COMPLETED' || /released/i.test(cheque) || (vs.length && vs.every(v => v.ReleasedOn))) return 3;
        return (L ? L.chequeNo : r.DmtsCheque) ? 2 : 1;
      },
      fbCanWork() { const f = this.mods.fb; return !!f && (f.roles.some(r => ['staff', 'suboffice', 'approver'].includes(r)) || f.admin); },
      fbCanActivity() {
        const P = this.R.request, f = this.mods.fb; if (!P || !f || P.Kind !== 'request') return false;
        const manage = f.roles.includes('staff') || f.admin || (f.roles.includes('suboffice') && P.Location === 'suboffice');
        return (f.roles.includes('approver') || manage) && ['unverified', 'new', 'awaiting_payment', 'paid', 'confirmed'].includes(P.Status);
      },
      joCanWork() { const j = this.mods.jo; return !!j && (j.roles.includes('staff') || j.roles.includes('approver') || j.admin); },
      /* ---------------- facility schedule: month (default), week, day */
      calTitle() {
        const C = this.cal, d = parse(C.date || today()); if (!d) return '';
        if (C.mode === 'month') return new Intl.DateTimeFormat('en-PH', {month:'long', year:'numeric'}).format(d);
        if (C.mode === 'day') return new Intl.DateTimeFormat('en-PH', {weekday:'long', month:'long', day:'numeric'}).format(d);
        const s = this.calWeekStart(d), e = new Date(s); e.setDate(e.getDate() + 6);
        return MONTHS[s.getMonth()] + ' ' + s.getDate() + ' – ' + (e.getMonth() !== s.getMonth() ? MONTHS[e.getMonth()] + ' ' : '') + e.getDate() + ', ' + e.getFullYear();
      },
      calEvents() { const f = this.cal.fac; return this.cal.events.filter(e => !f || String(e.FacilityId) === String(f)); },
      calGrid() {
        const d = parse(this.cal.date || today()), first = new Date(d.getFullYear(), d.getMonth(), 1), s = new Date(first); s.setDate(1 - first.getDay());
        const out = [];
        for (let i = 0; i < 42; i++) { const x = new Date(s); x.setDate(s.getDate() + i); const key = this.ymd(x);
          out.push({key, n:x.getDate(), out:x.getMonth() !== d.getMonth(), today:key === today(), sel:key === this.cal.sel, ev:this.dayEv(key)}); }
        return out;
      },
      calWeek() {
        const s = this.calWeekStart(parse(this.cal.date || today())), out = [];
        for (let i = 0; i < 7; i++) { const x = new Date(s); x.setDate(s.getDate() + i); const key = this.ymd(x);
          out.push({key, label:WEEKDAYS[x.getDay()] + ' ' + MONTHS[x.getMonth()] + ' ' + x.getDate(), today:key === today(), ev:this.dayEv(key)}); }
        return out;
      },
      /** Day view: hour lines and event blocks laid out side by side where they overlap. */
      calDay() {
        const key = this.cal.date || today(), d = parse(key), all = this.dayEv(key), allDay = all.filter(e => parse(e.StartAt) <= d && (parse(e.EndAt) - d) >= 86400000), ev = all.filter(e => !allDay.includes(e));
        let lo = 7, hi = 19;
        ev.forEach(e => { const a = parse(e.StartAt), b = parse(e.EndAt); const sa = a < d ? 0 : a.getHours(), sb = (b - d) >= 86400000 ? 24 : b.getHours() + (b.getMinutes() ? 1 : 0); lo = Math.min(lo, sa); hi = Math.max(hi, sb); });
        const start = new Date(d); start.setHours(lo); const span = (hi - lo) * 60, H = 56;
        const items = ev.map(e => { const a = Math.max(parse(e.StartAt), start), b = Math.min(parse(e.EndAt), new Date(start.getTime() + span * 60000));
          return {e, top:(a - start) / 60000 / 60 * H, h:Math.max(28, (b - a) / 60000 / 60 * H - 2), a, b}; }).sort((x, y) => x.a - y.a || y.b - x.b);
        const cols = []; items.forEach(it => { let c = cols.findIndex(end => end <= it.a); if (c < 0) { c = cols.length; cols.push(0); } cols[c] = it.b; it.col = c; });
        items.forEach(it => { it.cols = Math.max(1, cols.length); });
        const hours = []; for (let h = lo; h < hi; h++) hours.push({h, label:(h % 12 || 12) + (h < 12 ? ' AM' : ' PM')});
        return {hours, items, height:(hi - lo) * H, allDay};
      },
      selDayEv() { return this.dayEv(this.cal.sel || this.cal.date || today()); },
      selDayLabel() { const d = parse(this.cal.sel || today()); return d ? new Intl.DateTimeFormat('en-PH', {weekday:'long', month:'long', day:'numeric'}).format(d) : ''; },
      /* ---------------- DMTS */
      dmTiles() { return [['incoming', 'i-doc-in', 'Incoming', 'sent to your office'], ['received', 'i-office', 'In my office', 'received here'], ['outgoing', 'i-doc-out', 'Outgoing', 'sent by your office'],
        ['floating', 'i-float', 'Floating', 'any office can receive'], ['my', 'i-list', 'My documents', 'created by you']]; },
      arHistory() { const L = this.arDmts; return L && L.history ? L.history.map(h => ({action:String(h.action || '').toUpperCase(), office:h.office_ab || '', dest:h.destination_office || '', by:h.entered_by_name || '', remarks:h.remarks || '', at:h.entered_at, minutes:h.duration_minutes, live:false})) : []; },
      arChequeLine() { const L = this.arDmts; return L ? [L.chequeNo ? 'Cheque ' + L.chequeNo : '', L.cheque].filter(Boolean).join(' · ') : (this.R.request?.DmtsCheque || ''); },
      dmPickMode() { const L = this.dml;
        if (['incoming', 'floating'].includes(L.queue)) return 'receive';
        if (L.queue === 'received') return 'send';
        if (L.area === 'queue' && L.tab === 'incoming') return 'receive';
        if (L.area === 'queue' && L.tab === 'pending' && L.filter !== 'followups') return 'send';
        if ((L.area === 'my' || L.area === 'office') && L.tab === 'created' && L.filter === 'in_office') return 'send';
        return ''; },
      dmCanPick() { return !!this.dmPickMode; },
      dmTabs() { const L = this.dml; return L.area ? (DM_PAGE_TABS[L.area + ':' + L.tab] || []) : []; },
      dmFilters() { const L = this.dml, f = String(L.filter);
        if ((L.area === 'my' || L.area === 'office') && L.tab === 'created' && (f === 'released' || f.startsWith('released-'))) return DM_CHIPS.released;
        return []; },
      dmUnread() { return +(this.dmc.unread || 0); },
      scanSupported() { return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia) && ('BarcodeDetector' in window || !!window.OG_JSQR); },   // Android: built-in detector · iPhone: bundled jsQR
      pendingChanges() { return (this.R.changes || []).filter(c => c.Status === 'pending'); },
      dtrRows() {
        const q = this.dtr.q.trim().toUpperCase();
        return this.dtr.rows.filter(r => (this.dtr.show === 'all' || (this.dtr.show === 'missing' ? (!r.DtrAt || !r.ArAt) : (r.DtrAt && r.ArAt)))
          && (!q || (r.FullName || '').toUpperCase().includes(q) || (r.OfficeCode || '').toUpperCase().includes(q)));
      },
      canDtr() { return !!this.mods.jo && (this.mods.jo.roles.includes('staff') || this.mods.jo.admin); },
      joCanApprove() { return !!this.mods.jo && (this.mods.jo.roles.includes('approver') || this.mods.jo.admin); },
    },
    methods: {
      peso, day, local, stamp, ago,
      icon(n) { return ICONS[n] || ICONS.file; },
      modIcon(m) { return {ar:'gift', fb:'cal', jo:'file', dm:'route'}[m] || 'file'; },
      toast(m) { clearTimeout(this.toastT); this.toastMsg = m; this.toastT = setTimeout(() => { this.toastMsg = ''; }, 3800); },
      fail(e, where) {
        if (e && (e.status === 401 || e.status === 419)) { this.signedOut = true; return; }
        if (where) where.error = e.message;
      },
      tone(s) {
        return ({for_approval:'blue', approval:'blue', new:'blue', received:'gray', returned:'orange', approved:'green', processing:'purple', completed:'teal', declined:'red', cancelled:'gray',
          awaiting_payment:'orange', paid:'purple', confirmed:'green', lapsed:'red', expired:'gray', unverified:'gray', draft:'gray', signed:'green', ended:'gray'})[s] || 'gray';
      },

      /* ---------------- routing: #work #search #modules #alerts #me #list/<m>/<tab> #ar/<id> #fb/<id> #jo/<id> #dtr #n/<id> */
      parse(h) {
        h = (h || '').replace(/^#/, '');
        let m;
        if ((m = h.match(/^(ar|fb|jo)\/(\d+)$/))) return {name:'rec', a:m[1], b:m[2]};
        if ((m = h.match(/^list\/(ar|fb|jo)\/([a-z_]+)$/))) return {name:'list', a:m[1], b:m[2]};
        if ((m = h.match(/^n\/(\d+)$/))) return {name:'n', a:m[1], b:''};
        if ((m = h.match(/^user\/(\d+)$/))) return {name:'user', a:m[1], b:''};
        if (h === 'dmts/dash') return {name:'work', a:'', b:''};   // v3.59: the Tracking Dashboard moved to Home
        if (h === 'dmts' || h === 'dmts/track') return {name:'dmts', a:'track', b:''};   // v3.29: Track a document (first tab) · Tracking dashboard
        if (h === 'today' || h === 'dmins') return {name:h, a:'', b:''};
        if ((m = h.match(/^dmts\/q\/(incoming|received|outgoing|floating|my)$/))) return {name:'dmq', a:m[1], b:''};
        if (h === 'chat') return {name:'mxl', a:'', b:''};
        if (h === 'chat/new') return {name:'mxn', a:'direct', b:''};
        if (h === 'chat/group') return {name:'mxn', a:'group', b:''};
        if ((m = h.match(/^chat\/(\d{1,10})\/info$/))) return {name:'mxi', a:m[1], b:''};
        if ((m = h.match(/^chat\/(\d{1,10})\/add$/))) return {name:'mxn', a:'add', b:m[1]};
        if ((m = h.match(/^chat\/(\d{1,10})$/))) return {name:'mxc', a:m[1], b:''};
        if (h === 'tk') return {name:'tkl', a:'mine', b:'open'};
        if (h === 'pj') return {name:'pjl', a:'', b:''};
        if ((m = h.match(/^pj\/(\d{1,10})(?:\/(list|board|overview))?$/))) return {name:'pjv', a:m[1], b:m[2] || 'list'};
        if (h === 'tk/new') return {name:'tkn', a:'', b:''};
        if (h === 'tk/comp') return {name:'tkc', a:'', b:''};
        if ((m = h.match(/^tk\/l\/(mine|assigned|team|monitoring)\/(updates|today|upcoming|overdue|done|open|waiting|any)$/))) return {name:'tkl', a:m[1], b:m[2]};
        if ((m = h.match(/^tk\/(\d{1,10})(?:\/([csa]-\d{1,12}))?$/))) return {name:'tkd', a:m[1], b:m[2] || ''};
        if ((m = h.match(/^dl\/(my|office|queue|handled|act)\/([a-z_]{2,20})$/))) return {name:'dmq', a:'x:' + m[1] + ':' + m[2], b:''};
        if (h === 'dmnew' || h === 'dmpay' || h === 'dmslip') return {name:h, a:'', b:''};
        if ((m = h.match(/^dmrep\/(analytics|reports)(?:\/([a-z_]{2,20}))?$/))) return {name:'dmrep', a:m[1], b:m[2] || ''};
        if ((m = h.match(/^dmadm(?:\/([a-z]{2,20}))?$/))) return {name:'dmadm', a:m[1] || 'dashboard', b:''};
        if (h === 'dmsg') return {name:'dmsg', a:'', b:''};
        if (h === 'dmsg/new') return {name:'dmsgn', a:'', b:''};
        if ((m = h.match(/^dmsg\/(\d{1,12})$/))) return {name:'dmsgt', a:m[1], b:''};
        if ((m = h.match(/^dt\/([A-Za-z0-9_-]{1,100})$/))) return {name:'dt', a:m[1], b:''};
        if (h === 'modules' || h === 'services') return {name:'services', a:'', b:''};
        if (h === 'budget' || h === 'calendar') return {name:h, a:'', b:''};
        if ((m = h.match(/^activity(?:\/(ar|fb|jo|og))?$/))) return {name:'activity', a:m[1] || '', b:''};
        if (['work', 'search', 'modules', 'alerts', 'me', 'dtr', 'users'].includes(h)) return {name:h, a:'', b:''};
        return {name:'work', a:'', b:''};
      },
      /** Notification routes (set by the server) → phone screens. */
      fromServerRoute(r) {
        const tkA = String(r || '').match(/^(?:tk|prj)\/(\d{1,10})#([csa]-\d{1,12})$/); if (tkA) return 'tk/' + tkA[1] + '/' + tkA[2];   // a task: the anchor opens the right section first (tk/<id> is the spelling stored before v4.6.0, prj/<id> the new one)
        r = String(r || '').replace(/#.*$/, '');   // "#anchor" is handled by openNotification (ogmFocus)
        const map = {'home':'work', 'prj-mine':'tk', 'prj-team':'tk/l/team/overdue', 'prj-assigned':'tk/l/assigned/overdue', 'prj-monitoring':'tk/l/monitoring/open', 'tk-mine':'tk', 'tk-team':'tk/l/team/overdue', 'tk-assigned':'tk/l/assigned/overdue', 'tk-monitoring':'tk/l/monitoring/open', 'jo-approval':'list/jo/approval', 'jo-approved':'list/jo/approved', 'jo-ending':'list/jo/ending', 'jo-dtr':'dtr', 'ar-list/processing':'list/ar/processing', 'ar-list/approved':'list/ar/approved', me:'me', alerts:'alerts', 'dm-queue':'dmts', 'dm-insights':'dmins', today:'today'};
        if (/^msg\/\d+$/.test(r)) return 'chat/' + r.slice(4);
        if (/^dm\/[A-Za-z0-9_-]{1,100}$/.test(r)) return 'dt/' + r.slice(3);
        if (/^prj\/\d+$/.test(r)) return 'tk/' + r.slice(4);
        if (/^(?:tk|prj)-project:\d+$/.test(r)) return 'pj/' + r.split(':')[1];
        return map[r] || r;
      },
      go(h, replace = false) {
        h = '#' + String(h).replace(/^#/, '');
        if (location.hash === h) { this.enter(this.parse(h)); return; }
        if (replace) { history.replaceState(null, '', h); this.enter(this.parse(h)); }
        else { this.history++; location.hash = h; }
      },
      back() { if (this.history > 0) { this.history--; history.back(); } else this.go(this.tab, true); },
      async enter(r) {
        this.sheet = null; this.closeDoc(); this.stopScan();
        if (r.name === 'n') { await this.openNotification(r.a); return; }
        this.route = r; try { window.dispatchEvent(new CustomEvent('og-m-route', {detail:{name:r.name, a:r.a}})); } catch (e) {}
        if (this.isRoot) { this.tab = r.name; keep.set('tab', r.name); }
        window.scrollTo(0, 0);
        if (r.name === 'work' || r.name === 'services') this.loadWork();
        if (r.name === 'budget') this.loadBudget();
        if (r.name === 'calendar') this.loadCal();
        if (r.name === 'alerts') this.loadAlerts();
        if (r.name === 'me') { this.loadNotif(); this.pfLoadMe(); }
        if (r.name === 'search') nextTick(() => this.$refs.searchBox?.focus());
        if (r.name === 'list') this.openList(r.a, r.b);
        if (r.name === 'rec') this.openRecord(r.a, +r.b);
        if (r.name === 'dtr') this.loadDtr();
        if (r.name === 'activity') this.loadActivity(r.a);
        if (r.name === 'users') this.loadUsers(1);
        if (r.name === 'user') this.openUser(+r.a);
        if (r.name === 'dmts') { this.loadDm(true); this.dmQ = ''; }
        if (r.name === 'dmq') this.openDmList(r.a, 1);
        if (r.name === 'dt') this.openDmDoc(r.a);
        if (r.name === 'today') this.tdLoad(false);
        if (r.name === 'dmins') this.dmInsLoad();
        if (r.name === 'dmnew') this.dmNewOpen();
        if (r.name === 'dmpay') this.dmPayOpen();
        if (r.name === 'dmslip') this.dmSlip.error = '';
        if (r.name === 'dmrep') this.dmRepOpen(r.a, r.b);
        if (r.name === 'dmadm') this.dmAdmOpen(r.a);
        this.dmLk = null;
        clearInterval(this.mxTimer); this.mxTimer = null; clearInterval(this.mxListTimer); this.mxListTimer = null;
        if (r.name === 'mxl') { this.mxLoadList(); this.mxListTimer = setInterval(() => { if (!document.hidden) this.mxLoadList(true); }, 10000); }
        if (r.name === 'mxc') { this.mxOpen(+r.a); this.mxTimer = setInterval(() => { if (!document.hidden) this.mxSync(); }, 2500); }
        if (r.name === 'mxi') this.mxInfo(+r.a);
        if (r.name === 'mxn') Object.assign(this.mxn, {kind:r.a, conv:+r.b || 0, q:'', hits:[], picked:[], title:'', busy:false, error:''}) && this.mxPeople();
        if (r.name === 'tkl') this.loadTkList(r.a, r.b, 1);
        if (r.name === 'pjl') this.pjLoadList();
        if (r.name === 'pjv') { this.pv.tab = r.b; if (this.pv.id !== +r.a || !this.pv.data) this.pjLoad(+r.a); }
        if (r.name === 'tkd') this.openTkTask(+r.a, r.b); else if (this.tkx.files.length) this.tkDropFiles();   // unposted attachments are discarded on the server
        if (r.name === 'tkn') this.newTkForm();
        if (r.name === 'tkc') this.loadTkComp();
        if (r.name === 'dmsg') this.loadPhoneChats(1);
        if (r.name === 'dmsgt') this.openPhoneThread(+r.a);
        if (r.name === 'dmsgn') Object.assign(this.dmm, {people:[], pq:'', to:null, first:'', code:this.dmm.code || ''});
        clearInterval(this.dmmTimer); this.dmmTimer = null;
        if (r.name === 'dmsgt') this.dmmTimer = setInterval(() => { if (!document.hidden) this.pollPhoneThread(); }, 4000);
        if (r.name === 'rec' && r.a === 'ar' && !this.arInit && this.mods.ar) get(API.ar, {action:'init'}).then(d => { this.arInit = d; this.arPrintDefaults(); }).catch(() => {});
        if (r.name === 'rec' && r.a === 'jo' && !this.joSettings && this.mods.jo) get(API.jo, {action:'settings'}).then(d => { this.joSettings = d; }).catch(() => {});
        if (r.name === 'rec' && r.a === 'fb' && !this.fbInit && this.mods.fb) get(API.fb, {action:'init'}).then(d => { this.fbInit = d; }).catch(() => {});
      },
      async openNotification(id) {
        try {
          const d = await get('notify/api.php', {action:'open', id});
          this.loadUnread();
          const target = this.fromServerRoute(d.route), hash = String(d.route || '').indexOf('#');
          history.replaceState(null, '', '#' + target); await this.enter(this.parse('#' + target));
          if (hash > 0) { this.mxWant = String(d.route).slice(hash + 1); ogmFocus(this.mxWant); }   // the exact comment / message / route step, highlighted
        } catch (e) {
          if (e.status === 401 || e.status === 419) { this.signedOut = true; return; }
          history.replaceState(null, '', '#alerts'); this.enter(this.parse('#alerts')); this.toast(e.message);
        }
      },

      /* ---------------- data */
      /* v3.29: no app lock code any more. The app opens straight in; the remembered-phone cookie keeps this phone signed in.
         A real 401 (signed out, phone forgotten/signed out elsewhere) shows the "Sign in" screen. */
      init() { return this.loadApp(); },
      /* ---------------- v3.29 platform (pf): new-version banner, app icon badge, alert filters, phones, history, quiet hours */
      async pfCheckVersion(force = false) {
        if (!window.OG_VERSION || this.pf.newVer) return;
        if (!force && Date.now() - this.pf.verAt < 60000) return; this.pf.verAt = Date.now();
        try { const d = await get('api.php', {action:'version'}); if (d && d.v && String(d.v) !== String(window.OG_VERSION)) this.pf.newVer = true; } catch (e) {}
      },
      async pfRefresh() {
        try { const reg = 'serviceWorker' in navigator ? await navigator.serviceWorker.getRegistration() : null; if (reg) await Promise.race([reg.update(), new Promise(r => setTimeout(r, 2500))]); } catch (e) {}
        location.reload();
      },
      pfBadge() { this.badge((+this.alerts.unread || 0) + (+this.mx.unread || 0)); },
      /** v4.4.0: "OPAD Documents" — the documents of the person's own office (the list was named after the OG before). */
      dmOfficeDocs() { const m = (this.dm && this.dm.me) || {}; return (m.officeLabel || m.office || 'Office') + ' Documents'; },
      pfMods() { const off = (this.me && this.me.rights && this.me.rights.ogOnly) || []; return [['', 'All'], ['projects', 'Projects'], ['documents', 'Documents'], ['facilities', 'Facilities'], ['donations', 'Donations'], ['joborders', 'Job Orders'], ['account', 'Account']].filter(f => !off.includes(f[0])); },   // v4.4.0: not the OG Workspace's own modules
      pfModCount(k) { const b = this.pf.byModule || {}; return k ? (+b[k] || 0) : Object.values(b).reduce((s, n) => s + (+n || 0), 0); },
      pfFilter(k) { if (this.pf.mod === k) return; this.pf.mod = k; this.alerts.rows = []; this.loadAlerts(); },
      async pfLoadMe() {
        get('api.php', {action:'devices'}).then(d => { this.pf.devices = d.devices || []; this.pf.devError = ''; }).catch(e => { this.pf.devError = e.message; });
        get('api.php', {action:'quiet'}).then(q => { this.pf.quiet = {on:!!q.on, from:q.from || '21:00', to:q.to || '06:00'}; }).catch(() => {});
        this.pfHistory(1);
      },
      async pfHistory(page) {
        const P = this.pf; if (P.histBusy) return; P.histBusy = true;
        try { const d = await get('api.php', {action:'my_history', page}); P.hist = page === 1 ? d.rows : P.hist.concat(d.rows); P.histPage = d.page; P.histMore = !!d.more; }
        catch (e) { this.fail(e); } finally { P.histBusy = false; }
      },
      async pfSignOutDevice(d) {
        if (d.thisDevice) return this.signOut();   // this phone: the normal sign-out (forgets the phone too)
        if (this.pf.devBusy || !confirm('Sign out “' + d.label + '”? It will need the HRMIS password again.')) return;
        this.pf.devBusy = 'd' + d.id;
        try { const r = await call('api.php', {method:'POST', body:{action:'device_signout', id:d.id}}); this.pf.devices = r.data.devices || []; this.toast(r.message); this.pfHistory(1); }
        catch (e) { this.fail(e); if (e.status !== 401) this.toast(e.message); } finally { this.pf.devBusy = ''; }
      },
      async pfSignOutAll() {
        if (this.pf.devBusy || !confirm('Sign out ALL your phones, including this one? Each will need the HRMIS password again.')) return;
        this.pf.devBusy = 'all';
        try { const r = await call('api.php', {method:'POST', body:{action:'devices_signout_all'}}); this.toast(r.message); }
        catch (e) { this.pf.devBusy = ''; if (e.status !== 401) this.toast(e.message); return; }
        this.pf.devBusy = ''; this.signOut();
      },
      async pfSaveQuiet() {
        const P = this.pf; if (P.quietBusy) return; P.quietBusy = true; P.quietNote = ''; P.quietError = '';
        try { const r = await call('api.php', {method:'POST', body:{action:'quiet_save', on:P.quiet.on ? 1 : 0, from:P.quiet.from, to:P.quiet.to}}); if (r.data) P.quiet = {on:!!r.data.on, from:r.data.from, to:r.data.to}; P.quietNote = r.message || 'Quiet hours saved.'; }
        catch (e) { this.fail(e); P.quietError = e.message; } finally { P.quietBusy = false; }
      },
      async loadApp() {
        try {
          this.me = await get('mobile/api.php', {action:'me'});
          this.alerts.unread = this.me.unread;
          this.boot = 'ready'; try { window.dispatchEvent(new CustomEvent('og-m-ready', {detail:{me:this.me}})); } catch (e) {}
          document.getElementById('m-app')?.removeAttribute('aria-busy');
          const h = location.hash || '#' + (keep.get('tab') || 'work');
          history.replaceState(null, '', h); this.enter(this.parse(h));
          if (this.me.modules.ar) get(API.ar, {action:'init'}).then(d => { this.arInit = d; this.arPrintDefaults(); }).catch(() => {});
          if (this.me.dmts) this.loadDm(true);
          this.loadTk(); this.mxLoad(); this.tdMe(); this.pfBadge(); this.pfCheckVersion(true); this.loadCards();
        } catch (e) { if (e.status === 401 || e.status === 419) { this.signedOut = true; this.signedOutMsg = e.message; } else { this.boot = 'error'; this.bootError = e.message; this.bootOffline = !!e.network || !navigator.onLine; } }
      },
      async loadUnread(chime = false) {
        try { const d = await get('notify/api.php', {action:'status'}); const before = this.alerts.unread; this.alerts.unread = d.unread; this.pfBadge(); if (chime && d.unread > before) this.chime(false); } catch (e) {}
      },
      badge(n) { try { if ('setAppBadge' in navigator) { n ? navigator.setAppBadge(n) : navigator.clearAppBadge(); } } catch (e) {} },
      async loadWork() {
        const w = this.work; w.busy = true; w.error = '';
        try { const d = await get('mobile/api.php', {action:'work'}); w.sections = d.sections; w.none = d.none; w.at = new Date(); this.home.counts = d.counts || {}; this.home.recent = d.recent || []; }
        catch (e) { this.fail(e, w); } finally { w.busy = false; }
        this.loadUnread(); this.loadDm(); this.loadBd();
      },
      async loadBd() { try { this.bd = await get('birthdays/api.php', {action:'today'}); } catch (e) { /* optional: never in the way */ } },
      async bdHide(on) { try { const r = await call('birthdays/api.php', {method:'POST', body:{action:'hide', hidden:on}}); this.bd = r.data; this.toast(r.message || 'Saved.'); } catch (e) { this.fail(e); } },
      bdInit(n) { return String(n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
      onSearch() {
        const s = this.search; clearTimeout(s.timer);
        s.timer = setTimeout(async () => {
          const serial = ++s.serial, q = s.q.trim();
          if (q.length < 2) { s.groups = []; s.busy = false; return; }
          s.busy = true; s.error = '';
          try { const d = await get('mobile/api.php', {action:'search', q}); if (serial === s.serial) s.groups = d.groups; }
          catch (e) { if (serial === s.serial) this.fail(e, s); } finally { if (serial === s.serial) s.busy = false; }
        }, 300);
      },
      async openList(module, tab, page = 1) {
        const L = this.list;
        if (page === 1) Object.assign(L, {module, tab, rows:[], total:0, more:false, error:'', pick:false, picked:[]});
        if (L.module !== module || L.tab !== tab) { L.q = ''; }
        const found = (this.me?.lists?.[module] || []).find(x => x.key === tab); L.label = found ? found.label : (MOD[module] || 'List');
        L.busy = true;
        try {
          const d = await get('mobile/api.php', {action:'list', module, tab, page, q:L.q});
          if (L.module !== module || L.tab !== tab) return;
          L.rows = page === 1 ? d.rows : L.rows.concat(d.rows); L.total = d.total; L.page = page; L.more = d.more;
        } catch (e) { this.fail(e, L); } finally { L.busy = false; }
      },
      onListSearch() { const L = this.list; clearTimeout(L.timer); L.timer = setTimeout(() => this.openList(L.module, L.tab, 1), 350); },
      open(row) { this.go(row.module + '/' + row.id); },
      async openRecord(module, id, keepTab = false) {
        const r = this.rec;
        if (!keepTab || r.module !== module || r.id !== id) Object.assign(r, {module, id, data:null, tab:'summary'});
        r.busy = true; r.error = '';
        try {
          const d = await get(API[module], {action:'detail', id});
          if (r.module !== module || r.id !== id) return;
          const fresh = !r.data; r.data = d;
          if (module === 'ar' && fresh) { this.printPick = {docs:[], voucher:''}; this.arPrintDefaults(); }
          if (module === 'jo') this.joRemarks = d.Remarks || '';
          if (module === 'ar') this.arTrack.error = '';
          const pa = this.pendingAct; this.pendingAct = null;      // came from a feed button: go straight to that step (still reviewed and confirmed)
          if (pa && pa.module === module && pa.id === id) { if (pa.tab) r.tab = pa.tab; if (pa.act && (d.allowed || []).includes(pa.act)) nextTick(() => this.act(pa.act)); }
        }
        catch (e) { this.fail(e, r); } finally { r.busy = false; }
      },
      reloadRecord() { return this.openRecord(this.rec.module, this.rec.id, true); },
      async loadAlerts() {
        const a = this.alerts; a.busy = true; a.error = '';
        const mod = this.pf.mod;
        try { const d = await get('notify/api.php', mod ? {action:'alerts', module:mod} : {action:'alerts'}); if (mod !== this.pf.mod) return; a.rows = d.rows; a.unread = d.unread; this.pf.byModule = d.byModule || {}; }
        catch (e) { this.fail(e, a); } finally { a.busy = false; }
      },
      async readAll() {   // v3.29: respects the filter chip (only that module is marked read)
        const mod = this.pf.mod;
        try { const out = await window.OGPush.post(mod ? {action:'read_all', module:mod} : {action:'read_all'});
          this.alerts.rows.forEach(r => { r.ReadAt = r.ReadAt || 'now'; });
          const u = out && out.data && typeof out.data.unread === 'number' ? out.data.unread : (mod ? Math.max(0, this.alerts.unread - this.pfModCount(mod)) : 0);
          if (mod) this.pf.byModule = {...this.pf.byModule, [mod]:0}; else this.pf.byModule = {};
          this.alerts.unread = u;
        } catch (e) { this.toast(e.message); } },
      alertIcon(t) { return t.startsWith('ar_') ? 'gift' : t.startsWith('fb_') ? 'cal' : t.startsWith('jo_') ? 'file' : 'bell'; },
      openAlert(a) { this.go('n/' + a.Id); },

      /* ---------------- DTR & AR quick marking (JO staff) */
      async loadDtr() {
        const t = this.dtr; t.busy = true; t.error = ''; if (!t.period) t.period = today().slice(0, 7);
        try { const d = await get(API.jo, {action:'compliance', period:t.period}); t.rows = d.rows; t.dtr = d.dtr; t.ar = d.ar; t.total = d.total; t.picked = t.picked.filter(id => d.rows.some(r => r.Id === id)); }
        catch (e) { this.fail(e, t); } finally { t.busy = false; }
      },
      dtrToggle(id) { const p = this.dtr.picked, i = p.indexOf(id); if (i >= 0) p.splice(i, 1); else p.push(id); },
      dtrMark(docs, on) {
        const ids = this.dtr.picked.slice(); if (!ids.length) return;
        const what = docs.length === 2 ? 'DTR and accomplishment report' : docs[0] === 'dtr' ? 'DTR' : 'Accomplishment report';
        this.openSheet({title:(on ? 'Mark received: ' : 'Remove mark: ') + what, fields:on ? [{k:'day', label:'Date received', type:'date', max:today(), req:true}] : [], values:{day:today()},
          review:() => [[on ? 'Mark received' : 'Remove the mark', what], ['For', ids.length + ' personnel'], ...(on ? [['Date received', day(this.sheet.values.day)]] : [])],
          run:v => call(API.jo, {method:'POST', body:{action:'compliance_bulk', ids, docs, on, day:on ? v.day : ''}}),
          after:() => { this.dtr.picked = []; return this.loadDtr(); }, verify:() => this.loadDtr()});
      },

      /* ---------------- actions: form → review → saving → saved (only after the server confirms) */
      openSheet(s) {
        this.sheet = Object.assign({step:(s.fields || []).length ? 'form' : 'review', error:'', message:'', values:{}, fields:[], command:uuid(), pct:null}, s);
      },
      sheetReview() {
        const s = this.sheet; s.error = '';
        for (const f of s.fields) {
          if (f.show && !f.show(s.values)) continue;
          const v = s.values[f.k];
          if (f.req && (v === undefined || v === null || String(v).trim() === '')) { s.error = (f.label || 'This') + ' is required.'; return; }
          if (f.type === 'money' && v !== '' && v !== undefined && centsFromInput(v) === null) { s.error = 'Enter ' + f.label.toLowerCase() + ' in pesos, e.g. 5000 or 5,000.00.'; return; }
        }
        if (s.check) { const m = s.check(s.values); if (m) { s.error = m; return; } }
        if (s.beforeReview) {   // v3.29: optional async check before the review step (DMTS unusual route); the review shows its result
          s.checking = true;
          Promise.resolve().then(() => s.beforeReview(s.values)).then(m => { if (this.sheet !== s) return; s.checking = false; if (m) { s.error = m; return; } s.step = 'review'; })
            .catch(e => { if (this.sheet === s) { s.checking = false; s.error = e.message || 'The check could not be done. Try again.'; } });
          return;
        }
        s.step = 'review';
      },
      async sheetConfirm() {
        const s = this.sheet; if (!s || s.step === 'saving') return;
        s.step = 'saving'; s.error = '';
        try {
          const out = await s.run(s.values, s.command);
          s.message = out.message || 'Saved.'; s.step = 'done';
          window.OGPush?.flush();
          await (s.after ? s.after(out) : this.reloadRecord());
        } catch (e) {
          if (e.status === 401 || e.status === 419) { this.sheet = null; this.signedOut = true; return; }
          if (e.network) {                     // the server may or may not have saved it: look, never assume
            s.step = 'checking';
            try { await (s.verify ? s.verify() : this.reloadRecord()); s.step = 'unsure'; }
            catch (e2) { s.step = 'offline'; }
            return;
          }
          s.error = e.message; s.step = s.fields.length ? 'form' : 'review';
        }
      },
      closeSheet() { if (this.sheet && this.sheet.step === 'saving') return; this.sheet = null; },
      sheetVisible(f) { return !f.show || f.show(this.sheet.values); },

      act(key) {
        const m = this.rec.module, R = this.R;
        if (m === 'ar') return this.actAr(key, R);
        if (m === 'fb') return this.actFb(key, R);
        if (m === 'jo') return this.actJo(key, R);
      },
      actAr(key, R) {
        const r = R.request, base = {id:r.Id, version:r.VersionNo};
        const post = (action, body) => (v, command) => call(API.ar, {method:'POST', body:{action, command, ...base, ...body(v)}});
        const govLike = /governor/i.test(this.me.user.position || '');
        const basis = (this.arInit && this.arInit.decisionBasis) || BASIS;
        const head = [['Request', r.ReferenceNo + ' · ' + r.Applicant]];
        const S = {
          submit:{title:'Send for approval', review:() => [...head, ['Goes to', 'the approver (Governor / EA)']], run:post('submit', () => ({}))},
          approve:{title:'Approve request', fields:[
              {k:'amount', label:'Approved amount (₱)', type:'money', req:true},
              {k:'note', label:'Note / instructions (optional)', type:'textarea'},
              {k:'onBehalf', label:'Approving for the Governor (on instruction)', type:'check'},
              {k:'basis', label:'How was the instruction given?', type:'select', options:basis, req:true, show:v => v.onBehalf}],
            values:{amount:((Number(r.RequestedCents) || 0) / 100).toFixed(2), note:'', onBehalf:!govLike, basis:''},
            review:v => [...head, ['Requested', peso(r.RequestedCents)], ['Approve', peso(centsFromInput(v.amount))], ...(v.onBehalf ? [['For the Governor, via', basis[v.basis] || '']] : []), ...(v.note ? [['Note', v.note]] : [])],
            run:post('approve', v => ({amount:v.amount, note:v.note, onBehalf:!!v.onBehalf, basis:v.onBehalf ? v.basis : ''}))},
          return:{title:'Return for correction', fields:[{k:'note', label:'What needs to be corrected?', type:'textarea', req:true}], values:{note:''},
            review:v => [...head, ['Back to', 'OG staff'], ['Correction', v.note]], run:post('return', v => ({note:v.note, amount:'', onBehalf:false, basis:''}))},
          decline:{title:'Decline request', danger:true, fields:[{k:'note', label:'Reason for declining', type:'textarea', req:true}], values:{note:''},
            review:v => [...head, ['Decline', 'This closes the request.'], ['Reason', v.note]], run:post('decline', v => ({note:v.note, amount:'', onBehalf:false, basis:''}))},
          release:(() => {
            const open = this.activeVouchers.filter(v => !v.ReleasedOn);
            return {title:'Mark voucher released', fields:[
                {k:'ids', label:'Voucher', type:'multi', options:Object.fromEntries(open.map(v => [v.Id, (v.VoucherNo || 'No number') + ' · ' + peso(v.AmountCents)])), req:true},
                {k:'releasedOn', label:'Date released', type:'date', max:today(), req:true}],
              values:{ids:open.length === 1 ? [open[0].Id] : [], releasedOn:today()},
              check:v => v.ids.length ? '' : 'Choose the voucher that was released.',
              review:v => [...head, ['Vouchers', open.filter(x => v.ids.includes(x.Id)).map(x => (x.VoucherNo || '—') + ' ' + peso(x.AmountCents)).join(', ')], ['Released on', day(v.releasedOn)]],
              run:(v, command) => call(API.ar, {method:'POST', body:{action:'mark_released', command, voucherIds:v.ids.map(Number), releasedOn:v.releasedOn}})};
          })(),
          complete:{title:'Close request', fields:[{k:'note', label:'Closing note (optional)', type:'textarea'}], values:{note:''},
            review:v => [...head, ['Close', 'All vouchers are released; the request moves to Completed.']], run:post('complete', v => ({note:v.note}))},
          retract:(() => {
            const rel = this.activeVouchers.filter(v => v.ReleasedOn), total = rel.reduce((s, v) => s + Number(v.AmountCents), 0);
            return {title:'Retract release', danger:true, fields:[{k:'reason', label:'Why is the release being retracted?', type:'textarea', req:true}], values:{reason:''},
              review:v => [...head, ['Remove release mark from', rel.length + ' voucher' + (rel.length === 1 ? '' : 's') + ' · ' + peso(total)], ['Then', 'Back to Processing (not released). The budget does not change.'], ['Reason', v.reason]],
              run:(v, command) => call(API.ar, {method:'POST', body:{action:'unrelease', command, voucherIds:rel.map(x => x.Id), reason:v.reason}})};
          })(),
          cancel:{title:'Cancel request', danger:true, fields:[{k:'reason', label:'Reason for cancelling', type:'textarea', req:true}], values:{reason:''},
            review:v => [...head, ['Cancel', 'The request is closed as cancelled.'], ['Reason', v.reason]], run:post('cancel', v => ({reason:v.reason}))},
        };
        if (S[key]) this.openSheet(S[key]);
      },
      fixRelease(v, mode) {
        const r = this.R.request, head = [['Request', r.ReferenceNo], ['Voucher', (v.VoucherNo || '—') + ' · ' + peso(v.AmountCents) + ' · released ' + day(v.ReleasedOn)]];
        if (mode === 'undo') this.openSheet({title:'Undo release', danger:true, fields:[{k:'reason', label:'Why is this being corrected?', type:'textarea', req:true}], values:{reason:''},
          review:x => [...head, ['Change', 'Remove the release mark (Super Admin correction, kept in history)'], ['Reason', x.reason]],
          run:(x, command) => call(API.ar, {method:'POST', body:{action:'unrelease', command, voucherIds:[v.Id], reason:x.reason}})});
        else this.openSheet({title:'Change release date', fields:[{k:'releasedOn', label:'Correct release date', type:'date', max:today(), req:true}, {k:'reason', label:'Why is this being corrected?', type:'textarea', req:true}],
          values:{releasedOn:String(v.ReleasedOn || '').slice(0, 10), reason:''},
          review:x => [...head, ['New date', day(x.releasedOn)], ['Reason', x.reason]],
          run:(x, command) => call(API.ar, {method:'POST', body:{action:'release_date', command, voucherId:v.Id, releasedOn:x.releasedOn, reason:x.reason}})});
      },
      actFb(key, R) {
        const P = R.request, base = {id:P.Id, version:P.VersionNo};
        const post = (action, body) => v => call(API.fb, {method:'POST', body:{action, ...base, ...body(v)}});
        const head = [['Booking', (P.TrackingNo || '') + ' · ' + P.EventName], ['Facility', P.FacilityName + ' · ' + P.When]];
        const S = {
          endorse:{title:'Endorse for payment', fields:[{k:'amount', label:'Amount to pay (₱)', type:'money', req:true}, {k:'note', label:'Note (optional)', type:'textarea'}], values:{amount:'', note:''},
            review:v => [...head, ['Amount to pay', peso(centsFromInput(v.amount))], ['Then', 'The requester is told to pay at the Treasurer\'s Office.']], run:post('endorse', v => ({amount:v.amount, note:v.note}))},
          approve:{title:'Approve use of the facility', fields:[{k:'note', label:'Note (optional)', type:'textarea'}], values:{note:''},
            review:v => [...head, ...(R.clashes?.length ? [['Warning', R.clashes.length + ' other booking(s) overlap this time']] : []), ['Then', 'The booking is confirmed and the requester is told.']], run:post('approve', v => ({note:v.note}))},
          decline:{title:'Decline request', danger:true, fields:[{k:'note', label:'Reason (sent to the requester)', type:'textarea', req:true}], values:{note:''},
            review:v => [...head, ['Reason', v.note]], run:post('decline', v => ({note:v.note}))},
          payment:{title:'Record payment', fields:[{k:'orNo', label:'OR number', type:'text', req:true}, {k:'orDate', label:'OR date', type:'date', max:today(), req:true},
              {k:'amountPaid', label:'Amount paid (₱)', type:'money', req:true}, {k:'acceptShort', label:'Accept a smaller amount than endorsed', type:'check', show:v => centsFromInput(v.amountPaid) !== null && centsFromInput(v.amountPaid) < Number(P.AmountCents)},
              {k:'note', label:'Note (optional)', type:'textarea'}],
            values:{orNo:'', orDate:today(), amountPaid:P.AmountCents !== null ? (Number(P.AmountCents) / 100).toFixed(2) : '', acceptShort:false, note:''},
            review:v => [...head, ['OR', v.orNo + ' · ' + day(v.orDate)], ['Amount paid', peso(centsFromInput(v.amountPaid)) + (P.AmountCents !== null ? ' (endorsed ' + peso(P.AmountCents) + ')' : '')]],
            run:post('record_payment', v => ({orNo:v.orNo, orDate:v.orDate, amountPaid:v.amountPaid, acceptShort:!!v.acceptShort, note:v.note}))},
          extend:{title:'Extend payment deadline', fields:[{k:'due', label:'New deadline', type:'datetime-local', req:true}], values:{due:String(P.PayDueAt || '').slice(0, 16).replace(' ', 'T')},
            review:v => [...head, ['Pay by', local(v.due.replace('T', ' '))]], run:post('extend_payment', v => ({due:v.due}))},
          cancel:{title:P.Kind === 'block' ? 'Remove block' : 'Cancel booking', danger:true, fields:[{k:'reason', label:'Reason' + (P.Kind === 'request' ? ' (sent to the requester)' : ''), type:'textarea', req:true}], values:{reason:''},
            review:v => [...head, ['Reason', v.reason]], run:post('cancel', v => ({reason:v.reason}))},
        };
        if (S[key]) this.openSheet(S[key]);
      },
      decideChange(c, decision) {
        const P = this.R.request;
        this.openSheet({title:(decision === 'approve' ? 'Approve ' : 'Decline ') + (c.Kind === 'cancel' ? 'cancellation' : 'reschedule'), danger:decision === 'decline',
          fields:[{k:'note', label:decision === 'decline' ? 'Reason (sent to the requester)' : 'Note (optional)', type:'textarea', req:decision === 'decline'}], values:{note:''},
          review:v => [['Booking', (P.TrackingNo || '') + ' · ' + P.EventName], ['Asked', c.Kind === 'cancel' ? 'Cancel the booking' : 'Move to ' + local(c.NewStartAt) + ' – ' + local(c.NewEndAt)], ['Decision', decision === 'approve' ? 'Approve' : 'Decline'], ...(v.note ? [['Note', v.note]] : [])],
          run:v => call(API.fb, {method:'POST', body:{action:'decide_change', changeId:c.Id, decision, note:v.note}})});
      },
      actJo(key, R) {
        const head = [['Job order', R.Number + ' · ' + R.FullName], ['Position', R.Position + ' · ' + (R.OfficeName || R.OfficeCode)], ['Period', day(R.EffectiveFrom) + ' – ' + day(R.EffectiveTo)]];
        const post = (action, body = {}, timeout = 30000) => call(API.jo, {method:'POST', body:{action, id:R.Id, ...body}, timeout});
        const S = {
          delete:{title:'Delete draft', danger:true, review:() => [...head, ['Delete', 'The draft is removed. This cannot be undone.']], run:() => post('order_delete'),
            after:out => { this.toast(out.message || 'Draft deleted.'); this.go('list/jo/drafts', true); }},
          renew:{title:'Draft a renewal', review:() => [...head, ['Creates', 'A new draft for the next period, for the same person. Check it, then send it for approval.']], run:() => post('order_renew'),
            after:out => { this.toast(out.message || 'Renewal drafted.'); if (out.data && out.data.Id) this.go('jo/' + out.data.Id, true); else return this.reloadRecord(); }},
          sign:{title:'Sign now', review:() => [...head, ['Signs', 'with the Governor\'s certificate on file']], run:() => post('order_pdf', {}, 90000)},
          pdf:{title:'Generate PDF', review:() => [...head, ['Creates', 'the order document (PDF)']], run:() => post('order_pdf', {}, 90000)},
          end:{title:'End the order early', fields:[{k:'endDate', label:'Last day of service', type:'date', req:true}, {k:'note', label:'Reason (kept in the confidential remarks)', type:'textarea', req:true}],
            values:{endDate:today(), note:''}, check:v => v.endDate < String(R.EffectiveFrom).slice(0, 10) || v.endDate > String(R.EffectiveTo).slice(0, 10) ? 'The last day must be within the order\'s period.' : '',
            review:v => [...head, ['Last day', day(v.endDate)], ['Reason', v.note]], run:v => post('order_end', {endDate:v.endDate, note:v.note})},
          cancelOrder:{title:'Cancel this order', danger:true, fields:[{k:'note', label:'Reason (kept in the confidential remarks)', type:'textarea', req:true}], values:{note:''},
            review:v => [...head, ['Cancel', 'The order keeps its control number and is marked cancelled.'], ['Reason', v.note]], run:v => post('order_cancel', {note:v.note})},
          approve:{title:'Approve job order', review:() => [...head, ['Then', 'Numbered and signed with the Governor\'s certificate (if on file).']],
            run:() => call(API.jo, {method:'POST', body:{action:'order_approve', ids:[R.Id], orderDates:{}}, timeout:90000})},
          return:{title:'Return to draft', fields:[{k:'note', label:'What needs to be corrected?', type:'textarea', req:true}], values:{note:''},
            review:v => [...head, ['Correction', v.note]], run:v => call(API.jo, {method:'POST', body:{action:'order_return', id:R.Id, note:v.note}})},
          submit:{title:'Send for approval', review:() => [...head], run:() => call(API.jo, {method:'POST', body:{action:'order_submit', ids:[R.Id]}})},
        };
        if (S[key]) this.openSheet(S[key]);
      },
      /** For approval list: approve several job orders at once. */
      joApproveMany() {
        const L = this.list, ids = L.picked.slice(); if (!ids.length) return;
        const names = L.rows.filter(r => ids.includes(r.id)).map(r => r.title);
        this.openSheet({title:'Approve ' + ids.length + ' job order' + (ids.length === 1 ? '' : 's'),
          review:() => [['Approve', names.slice(0, 6).join(', ') + (names.length > 6 ? ' and ' + (names.length - 6) + ' more' : '')], ['Then', 'Numbered and signed with the Governor\'s certificate (if on file).']],
          run:() => call(API.jo, {method:'POST', body:{action:'order_approve', ids, orderDates:{}}, timeout:120000}),
          after:() => { L.picked = []; L.pick = false; return this.openList(L.module, L.tab, 1); }, verify:() => this.openList(L.module, L.tab, 1)});
      },
      listToggle(id) { const p = this.list.picked, i = p.indexOf(id); if (i >= 0) p.splice(i, 1); else p.push(id); },

      /* ---------------- document viewer: fetched into memory, shown, and dropped on close */
      async openDoc(title, url, mime) {
        this.closeDoc();
        this.doc = {title, state:'loading', url:'', pages:0, error:'', zoom:1};
        const d = this.doc;   // the reactive copy (compared below to drop answers for a viewer already closed)
        try {
          const res = await fetch(url, {credentials:'same-origin', cache:'no-store'});
          if (res.status === 401 || res.status === 419) { this.doc = null; this.signedOut = true; return; }
          if (!res.ok) throw Error((await res.text()).slice(0, 200) || 'The file could not be opened.');
          const type = (res.headers.get('Content-Type') || mime || '').split(';')[0];
          const blob = await res.blob();
          if (this.doc !== d) return;
          if (type.startsWith('image/')) { d.url = URL.createObjectURL(blob); d.state = 'image'; return; }
          if (type === 'application/pdf') {
            const lib = await loadPdfJs();
            if (lib) {
              const pdf = await lib.getDocument({data:new Uint8Array(await blob.arrayBuffer()), isEvalSupported:false,
                standardFontDataUrl:(window.OG_PDFJS && window.OG_PDFJS.fonts) || undefined}).promise;
              if (this.doc !== d) { pdf.destroy(); return; }
              d.state = 'pdf'; d.pages = pdf.numPages; await nextTick();
              if (this.doc !== d || !this.$refs.pdfBox) { pdf.destroy(); return; }
              await pdfViewOpen(this.$refs.pdfBox, pdf, d);
              return;
            }
            if (isAndroid) { d.state = 'nopdf'; return; }               // Android Chrome cannot show a PDF inside a page
            d.url = URL.createObjectURL(blob); d.state = 'frame'; return;  // iPhone/iPad and desktop show it in place
          }
          throw Error('This kind of file cannot be shown on the phone.');
        } catch (e) { if (this.doc === d) { d.state = 'error'; d.error = e.message; } }
      },
      closeDoc() {
        if (!this.doc) return;
        if (this.doc.url && this.doc.url.startsWith('blob:')) URL.revokeObjectURL(this.doc.url);
        pdfViewClose();
        if (this.$refs.pdfBox) this.$refs.pdfBox.innerHTML = '';
        this.doc = null;
      },
      arFile(a) { this.openDoc(a.OriginalName, 'assistance/file.php?view=1&id=' + a.Id, a.MimeType); },
      fbFile(a) { this.openDoc(a.OriginalName, 'facilities/file.php?view=1&id=' + a.Id, a.MimeType); },
      joPdf() { this.openDoc(this.R.Number + ' · ' + this.R.FullName, 'joborders/file.php?kind=pdf&view=1&id=' + this.R.Id, 'application/pdf'); },
      channel(c) { return ({walk_in:'Walk-in', email:'Email', mail:'Mail / courier', dmts:'DMTS', phone:'Phone', online:'Online', referral:'Referral'})[c] || String(c || '').replace(/_/g, ' '); },
      catLabel(c) { return ({letter:'Request letter', supporting:'Supporting document', voucher:'Voucher', receipt:'Receipt', other:'Other'})[c] || (c ? c[0].toUpperCase() + c.slice(1) : 'File'); },
      size(b) { b = Number(b) || 0; return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; },

      /* ---------------- Me: notifications, install, sign out */
      async loadNotif() {
        const n = this.notif; n.error = ''; n.support = window.OGPush ? OGPush.support() : {ok:false, reason:'Reload the app.'};
        if (!window.OGPush) return;
        try { const st = await OGPush.state(); Object.assign(n, {loaded:true, vapidKey:st.vapidKey, devices:st.devices, prefs:st.prefs, on:st.on, thisDevice:st.thisDevice, https:st.https}); }
        catch (e) { n.loaded = true; this.fail(e, n); }
      },
      async notifToggle() {
        const n = this.notif; if (n.busy) return; n.busy = 'toggle'; n.error = ''; n.note = '';
        try { const out = n.on ? await OGPush.disable() : await OGPush.enable(n.vapidKey); n.note = out.message || ''; await this.loadNotif(); }
        catch (e) { this.fail(e, n); } finally { n.busy = ''; }
      },
      async notifPref(p) {
        const n = this.notif; if (n.busy) return; n.busy = 'prefs'; const was = p.on; p.on = !p.on;
        try { const out = await OGPush.post({action:'prefs', prefs:{[p.type]:p.on}}); n.prefs = out.data.prefs; } catch (e) { p.on = was; this.fail(e, n); } finally { n.busy = ''; }
      },
      async notifTest() { const n = this.notif; if (n.busy) return; n.busy = 'test'; n.note = ''; n.error = ''; try { const o = await OGPush.post({action:'test'}); n.note = o.message; } catch (e) { this.fail(e, n); } finally { n.busy = ''; } },
      async notifRemove(d) { const n = this.notif; if (n.busy) return; n.busy = 'remove'; try { await OGPush.post({action:'device_remove', id:d.Id}); await this.loadNotif(); } catch (e) { this.fail(e, n); } finally { n.busy = ''; } },
      /** Install PGR-WORKSPACE: the browser's prompt when it offers one; otherwise the steps for this browser (always on iPhone). */
      async installTap() {
        if (!window.OGInstall) return;
        const st = OGInstall.state();
        if (st.canPrompt) {
          const r = await OGInstall.prompt();
          if (r === 'accepted') { this.toast('Installing PGR-WORKSPACE… Open it from your Home Screen.'); return; }
          if (r === 'dismissed') { this.toast('Not installed. You can install it any time from Modules or Me.'); return; }
        }
        this.info = {...OGInstall.steps(st.platform), installed:st.installedHint};
      },
      setText(big) { this.textBig = big; keep.set('text', big ? 'big' : 'std'); document.documentElement.classList.toggle('m-big', big); },
      async signOut() {
        if (this.notif.busy === 'out') return; this.notif.busy = 'out';
        try { await window.OGPush?.beforeLogout(); await call('api.php', {method:'POST', body:{action:'logout'}}); } catch (e) {}
        this.badge(0); location.replace('index.php?next=' + encodeURIComponent('mobile.php#work'));
      },
      signInAgain() { location.replace('index.php?next=' + encodeURIComponent('mobile.php' + (location.hash || '#work').replace(/[^A-Za-z0-9#\/_-]/g, '').slice(0, 81))); },
      desktopLink() {
        const r = this.route, D = 'dashboard.php?desktop=1';
        if (r.name === 'rec' && r.a === 'ar') return D + '#r/' + r.b;
        if (r.name === 'rec' && r.a === 'fb') return D + '#fb-bookings';
        if (r.name === 'rec' && r.a === 'jo') return D + '#jo-orders';
        if (r.name === 'dtr') return D + '#jo-dtr';
        if (r.name === 'users' || r.name === 'user') return D + '#users';
        return D;
      },
      /* ---------------- Activity: what was done, per module the person has (and sign-ins for Super Admins) */
      actTabs() {
        const t = [];
        if (this.mods.ar) t.push(['ar', 'Donations']);
        if (this.mods.fb) t.push(['fb', 'Facilities']);
        if (this.mods.jo) t.push(['jo', 'Job Orders']);
        if (this.me && this.me.user.role === 'super_admin') t.push(['og', 'Sign-ins & access']);
        return t;
      },
      actTab(m) { window.history.replaceState(null, '', '#activity/' + m); this.loadActivity(m); },
      async loadActivity(mod, page = 1) {
        const A = this.actv, tabs = this.actTabs();
        if (!mod || !tabs.some(t => t[0] === mod)) mod = tabs.length ? tabs[0][0] : '';
        if (page === 1) Object.assign(A, {mod, rows:[], error:'', more:false});
        if (!mod) return;
        A.busy = true;
        try {
          const url = {ar:API.ar, fb:API.fb, jo:API.jo, og:'api.php'}[mod];
          const d = await get(url, {action:mod === 'og' ? 'audit' : 'activity', page});
          if (A.mod !== mod) return;
          const rows = (d.rows || []).map(r => mod === 'og'
            ? {key:'og' + r.id, title:this.auditLabel(r.action), sub:(r.actor_name || 'System') + (r.target_name && r.target_name !== r.actor_name ? ' → ' + r.target_name : ''), at:r.created_at}
            : {key:mod + (r.Id || r.CreatedAt + r.Summary), title:r.Summary || r.ActionName, sub:[r.ActorName, r.ReferenceNo || r.TrackingNo || r.ControlNo || r.TempNo, r.FullName || r.EventName].filter(Boolean).join(' · '), at:r.CreatedAt,
               open:mod === 'ar' && r.RequestId ? 'ar/' + r.RequestId : mod === 'fb' && r.RequestId ? 'fb/' + r.RequestId : mod === 'jo' && r.OrderId ? 'jo/' + r.OrderId : ''});
          A.rows = page === 1 ? rows : A.rows.concat(rows); A.page = page;
          A.more = mod === 'ar' ? rows.length === 50 : mod === 'og' ? (d.total || 0) > page * 25 : false;
        } catch (e) { this.fail(e, A); } finally { A.busy = false; }
      },
      auditLabel(a) {
        return ({cert_uploaded:'Digital certificate added in My Profile',cert_removed:'Digital certificate removed',cert_failed:'Digital certificate refused (wrong password, expired or not the owner)',signature_removed:'E-signature image removed by an administrator',sso_handoff:'Opened DMTS, IT Support or the OG Workspace from PGR-WORKSPACE',sso_refused:'Hand-over to DMTS, IT Support or the OG Workspace refused',sign_in:'Signed in', account_created:'Account created at the first sign-in', account_reactivated:'Account made active again at sign-in', user_added:'User added', user_updated:'Access updated', user_archived:'Account archived', user_restored:'Account restored', profile_synced:'Employee details updated',
          assistance_access_updated:'Donations access updated', facilities_access_updated:'Facility Scheduler access updated', joborders_access_updated:'Job Orders access updated',
          phone_pin_set:'Phone app code created (older version)', phone_pin_reset:'Phone app code reset (older version)', phone_pin_lockout:'Phone signed out after wrong codes (older version)', push_enabled:'Phone notifications turned on', push_disabled:'Phone notifications turned off',
          super_admin_initialized:'Initial Super Admin activated'})[a] || String(a || '').replace(/_/g, ' ');
      },

      /* ---------------- Users & access (Super Admin): find a person, change roles and sign-in */
      initialsOf(n) { const w = String(n || '?').trim().split(/\s+/).filter(Boolean); return ((w[0] || '?')[0] + (w.length > 1 ? w[w.length - 1][0] : '')).toUpperCase(); },
      /** v4.0: Administration = active, allowed to sign in, Super User AND Administration ticked (decided by the server). */
      isSA() { return !!this.me && (this.me.rights ? !!this.me.rights.administration : this.me.user.role === 'super_admin'); },
      adminCan(r) { return this.isSA() && (!this.me.rights || (this.me.rights.adminRights || []).includes(r)); },
      /** Tap on a service icon: open the module's services, a phone screen, or the full workspace for desk-only pages. */
      openSvc(it) {
        if (it.sheet) { this.modSheet = it.sheet; return; }
        this.modSheet = ''; this.newSheet = false;
        if (it.url) { window.open(it.url, '_blank', 'noopener'); return; }   // v4.9.6: a system with its own sign-in (ID Request, PTO SMS)
        if (it.sso) { const f = document.createElement('form'); f.method = 'post'; f.action = 'sso.php'; f.hidden = true;   // v4.9.6: one-time sign-in, as the desktop card
          [['csrf', CSRF()], ['to', it.sso], ['go', 'dashboard']].forEach(([n, v]) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); });
          document.body.appendChild(f); f.submit(); return; }
        if (it.desk !== undefined) { location.href = 'dashboard.php?desktop=1' + (it.desk ? '#' + it.desk : ''); return; }
        this.go(it.route);
      },
      /** v4.9.6: the desktop Home cards and whether this person approves Leave / Travel (each module answers for itself; off = no). */
      async loadCards() {
        try { const d = await get('api.php', {action:'services'}); if (d && Array.isArray(d.cards)) this.cards = {list:d.cards, sso:d.sso || {}}; } catch (e) { return; }
        const a = {leave:false, travel:false, hr:false, waiting:0};
        await Promise.all(['leave', 'travel'].filter(k => this.cards.list.some(c => c.key === k)).map(async k => {
          try { const d = await get(k + '/api.php', {action:'init'}); if (d && d.approver) { if ((d.approver.stages || []).length) a[k] = true; a.waiting += +d.approver.waiting || 0; } if (k === 'leave' && d && d.can_manage_credits) a.hr = true; } catch (e) { /* off for this person */ }
        }));
        this.apvM = a;
      },
      feedGo(it, which) {
        const b = which === 'secondary' ? it.secondary : it.primary;
        if (b.route) return this.go(b.route);
        this.pendingAct = {module:it.module, id:+it.id, act:b.act || '', tab:b.tab || ''};
        this.go(it.module + '/' + it.id);
      },
      /* ---------------- Budget & vouchers (Donations): read-only on the phone; marking releases is done in the request */
      async loadBudget() {
        const B = this.budget; B.busy = true; B.error = '';
        try { B.data = await get(API.ar, {action:'budget', year:B.year, voucherStatus:B.filter}); } catch (e) { this.fail(e, B); } finally { B.busy = false; }
      },
      setBudgetFilter(f) { this.budget.filter = f; this.loadBudget(); },
      pct(a, b) { a = +a || 0; b = +b || 0; return b > 0 ? Math.max(0, Math.min(100, Math.round(a * 100 / b))) : 0; },
      /* ---------------- Facility schedule: Month (default) · Week · Day, from the same calendar API as the desktop */
      ymd(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); },
      calWeekStart(d) { const s = new Date(d.getFullYear(), d.getMonth(), d.getDate()); s.setDate(s.getDate() - s.getDay()); return s; },
      dayEv(key) { const d = parse(key); if (!d) return []; const n = new Date(d); n.setDate(n.getDate() + 1); return this.calEvents.filter(e => parse(e.StartAt) < n && parse(e.EndAt) > d); },
      async loadCal() {
        const C = this.cal; if (!C.date) C.date = today(); if (!C.sel) C.sel = C.date;
        const d = parse(C.date); let s, n;
        if (C.mode === 'month') { const first = new Date(d.getFullYear(), d.getMonth(), 1); s = new Date(first); s.setDate(1 - first.getDay()); n = 42; }
        else if (C.mode === 'week') { s = this.calWeekStart(d); n = 7; }
        else { s = new Date(d); n = 1; }
        const t = new Date(s); t.setDate(s.getDate() + n);
        const serial = ++C.serial; C.busy = true; C.error = '';
        try { const r = await get(API.fb, {action:'calendar', from:this.ymd(s), to:this.ymd(t)}); if (serial !== C.serial) return; C.events = r.events || []; C.facilities = r.facilities || []; }
        catch (e) { if (serial === C.serial) this.fail(e, C); } finally { if (serial === C.serial) C.busy = false; }
      },
      calSetMode(m) { const C = this.cal; if (C.mode === m) return; C.mode = m; if (m !== 'month') C.date = C.sel || C.date; this.loadCal(); },
      calShift(n) {
        const C = this.cal, d = parse(C.date || today());
        if (C.mode === 'month') { d.setMonth(d.getMonth() + n, 1); C.date = this.ymd(d); const t = today(); C.sel = t.slice(0, 7) === C.date.slice(0, 7) ? t : C.date; }
        else { d.setDate(d.getDate() + (C.mode === 'week' ? 7 : 1) * n); C.date = this.ymd(d); C.sel = C.date; }
        this.loadCal();
      },
      calToday() { this.cal.date = today(); this.cal.sel = today(); this.loadCal(); },
      calPick(day) { this.cal.sel = day.key; if (day.out) { this.cal.date = day.key; this.loadCal(); } },
      calOpenDay(key) { this.cal.date = key; this.cal.sel = key; this.cal.mode = 'day'; this.loadCal(); window.scrollTo(0, 0); },
      calTone(e) { return e.Kind === 'block' ? 'gray' : ({confirmed:'green', new:'blue', awaiting_payment:'orange', paid:'purple'})[e.Status] || 'gray'; },
      calChip(e) { return e.Kind === 'block' ? 'Blocked' : ({confirmed:'Confirmed', new:'New', awaiting_payment:'To pay', paid:'Paid'})[e.Status] || e.StatusLabel; },
      calOpen(e) { if (e.Kind !== 'block') this.go('fb/' + e.Id); },
      timeRange(e) { const a = parse(e.StartAt), b = parse(e.EndAt); const t = d => { let h = d.getHours(); const m = d.getMinutes(), ap = h < 12 ? 'AM' : 'PM'; h = h % 12 || 12; return h + (m ? ':' + String(m).padStart(2, '0') : '') + ' ' + ap; }; return a && b ? t(a) + ' – ' + t(b) : ''; },
      onUsersSearch() { const U = this.users; clearTimeout(U.timer); U.timer = setTimeout(() => this.loadUsers(1), 350); },
      async loadUsers(page = 1) {
        const U = this.users; if (!this.adminCan('users')) { U.error = 'Only an administrator with Users & Access Rights manages users.'; return; }
        U.busy = true; U.error = '';
        try { const d = await get('api.php', {action:'users', q:U.q.trim(), status:U.status, page}); U.rows = page === 1 ? d.rows : U.rows.concat(d.rows); U.total = d.total; U.page = d.page; }
        catch (e) { this.fail(e, U); } finally { U.busy = false; }
      },
      roleLabels() {
        return {ar:{staff:'Staff', approver:'Approver', viewer:'Viewer'}, fb:{staff:'PGR Capitol staff', suboffice:'Sub-Office manager', approver:'Approver (EA)', viewer:'Viewer'}, jo:{staff:'JO staff', approver:'Approver', viewer:'Viewer'}};
      },
      userRoles(u) {
        const L = this.roleLabels(), out = [];
        (u.assistance_roles || []).forEach(r => L.ar[r] && out.push('Donations ' + L.ar[r].toLowerCase()));
        (u.facilities_roles || []).forEach(r => L.fb[r] && out.push('Facilities ' + L.fb[r].toLowerCase()));
        (u.joborders_roles || []).forEach(r => L.jo[r] && out.push('JO ' + L.jo[r].toLowerCase()));
        return out.join(' · ') || 'No module roles';
      },
      async openUser(id) {
        const E = this.ued; Object.assign(E, {data:null, form:null, busy:true, error:''});
        try {
          let u = this.users.rows.find(x => +x.id === id);
          if (!u) { const d = await get('api.php', {action:'user', id}); u = d.user || d; }
          E.data = u;
          E.form = {status:u.status === 'archived' ? 'inactive' : u.status, login_allowed:!!u.login_allowed,
            assistance_roles:[...(u.assistance_roles || [])], facilities_roles:[...(u.facilities_roles || [])], joborders_roles:[...(u.joborders_roles || [])]};
        } catch (e) { this.fail(e, E); } finally { E.busy = false; }
      },
      toggleRole(list, r) { const i = list.indexOf(r); if (i >= 0) list.splice(i, 1); else list.push(r); },
      saveUser() {
        const u = this.ued.data, f = this.ued.form, L = this.roleLabels();
        const names = (arr, m) => arr.map(r => L[m][r]).filter(Boolean).join(', ') || 'none';
        this.openSheet({title:'Save access for ' + u.full_name,
          review:() => [['Access rights', u.admin_access ? 'Super User · Administration (unchanged)' : u.is_super_user ? 'Super User (unchanged)' : 'User (unchanged)'], ['Status', f.status === 'active' ? 'Active' : 'Inactive'],
            ...(u.assistance_available === false ? [] : [['Donations', names(f.assistance_roles, 'ar')]]), ...(u.facilities_available === false ? [] : [['Facilities', names(f.facilities_roles, 'fb')]]),
            ...(u.joborders_available === false ? [] : [['Job Orders', names(f.joborders_roles, 'jo')]]),
            ...(f.status !== 'active' ? [['Note', 'They are left out of people lists and their phone notifications stop until they sign in again (then Active, as an ordinary user).']] : [])],
          run:() => call('api.php', {method:'POST', body:{action:'save_user', id:u.id, version:u.version, hrmis_id:u.hrmis_id, status:f.status, contact:u.contact || '', notes:u.notes || '',
            ...(u.assistance_available === false ? {} : {assistance_roles:f.assistance_roles}), ...(u.facilities_available === false ? {} : {facilities_roles:f.facilities_roles}), ...(u.joborders_available === false ? {} : {joborders_roles:f.joborders_roles})}}),
          after:async out => { this.ued.data = out.data; this.users.rows = this.users.rows.map(x => +x.id === +out.data.id ? out.data : x); await this.openUser(+out.data.id); },
          verify:() => this.openUser(+u.id)});
      },

      /* ---------------- optional in-app sound (only while OG is open on screen; system notifications use the phone's own sound) */
      setSound(on) {
        this.sound.on = on; keep.set('sound', on ? '1' : '0');
        if (on) this.chime(true);   // a tap unlocks audio on iPhone, and lets the person hear it
      },
      chime(test) {
        if (!this.sound.on || (!test && document.hidden)) return;
        try {
          if (navigator.audioSession) navigator.audioSession.type = 'ambient';   // iPhone (Safari 17+): follows the silent switch
          const A = window.AudioContext || window.webkitAudioContext; if (!A) return;
          const ctx = this._ac || (this._ac = new A()); if (ctx.state === 'suspended') ctx.resume();
          const t = ctx.currentTime;
          [[880, 0], [1320, .14]].forEach(([f, d]) => { const o = ctx.createOscillator(), g = ctx.createGain(); o.type = 'sine'; o.frequency.value = f;
            g.gain.setValueAtTime(0.0001, t + d); g.gain.exponentialRampToValueAtTime(0.18, t + d + .02); g.gain.exponentialRampToValueAtTime(0.0001, t + d + .28);
            o.connect(g).connect(ctx.destination); o.start(t + d); o.stop(t + d + .3); });
        } catch (e) {}
      },
      onPushWhileOpen(d) {
        if (d.t === 'buzz' || d.t === 'message') { get('messenger/api.php', {action:'unread'}).then(u => { this.mx.unread = u.unread; this.mxOnBuzz(u.buzz); }).catch(() => {}); if (d.t === 'buzz') return; }
        if (typeof d.badge === 'number') { this.alerts.unread = d.badge; } else this.loadUnread();
        this.chime(false);
        if (this.boot === 'ready' && !document.hidden) { if (this.route.name === 'work') this.loadWork(); if (this.route.name === 'alerts') this.loadAlerts(); }
      },

      /* ---------------- DMTS: document tracking (same queues and steps as DMTS; the server re-checks everything) */
      async loadDm(force = false) {
        const D = this.dm; if (!this.me || !this.me.dmts) return;
        if (!force && D.at && Date.now() - D.at < 60000) return;
        if (!D.state) D.state = 'loading';
        try { D.me = await get('mobile/dmts.php', {action:'me'}); D.state = 'ok'; D.error = ''; D.at = Date.now(); get('dmts/api.php', {action:'counts'}).then(c => { this.dmc = c || {}; }).catch(() => {}); this.dmApiLoad(); }
        catch (e) {
          if (e.status === 401 || e.status === 419) { this.signedOut = true; return; }
          D.error = e.message; D.at = Date.now();
          if (e.status === 403 || e.status === 409) { D.state = 'none'; D.me = null; } else if (!D.me) D.state = 'error';
        }
      },
      async openDmList(queue, page = 1) {
        const L = this.dml;
        if (String(queue).startsWith('x:')) {
          const [, area, tab] = queue.split(':');
          if (page === 1) { if (L.queue !== queue) { L.q = ''; L.filter = this.dmDefaultFilter(area, tab); } Object.assign(L, {queue, area, tab, rows:[], total:0, more:false, error:'', pick:area === 'queue' && tab === 'incoming', picked:[], tabCounts:{}}); }
          L.label = (DM_AREA[area] || 'Documents') + ' · ' + (this.dmTabNames(area)[tab] || '');
          if (!this.dm.me) this.loadDm(true);
          L.busy = true;
          try { const d = await get('dmts/api.php', {action:'list', area, tab, filter:L.filter, q:L.q, page, counts:1}); if (L.queue !== queue) return;
            L.rows = page === 1 ? d.rows : L.rows.concat(d.rows); L.total = d.total; L.page = d.page; L.more = d.more; L.tabCounts = d.tabCounts || {}; }
          catch (e) { this.fail(e, L); } finally { L.busy = false; }
          return;
        }
        L.area = ''; L.tab = '';
        if (page === 1) { if (L.queue !== queue) L.q = ''; Object.assign(L, {queue, rows:[], total:0, more:false, error:'', pick:false, picked:[]}); }
        L.label = {incoming:'Incoming documents', received:'In my office', outgoing:'Outgoing', floating:'Floating documents', my:'My documents'}[queue];
        if (!this.dm.me) this.loadDm(true);
        L.busy = true;
        try { const d = await get('mobile/dmts.php', {action:'list', queue, page, q:L.q}); if (L.queue !== queue) return; L.rows = page === 1 ? d.rows : L.rows.concat(d.rows); L.total = d.total; L.page = page; L.more = d.more; }
        catch (e) { this.fail(e, L); } finally { L.busy = false; }
      },
      onDmSearch() { const L = this.dml; clearTimeout(L.timer); L.timer = setTimeout(() => this.openDmList(L.queue, 1), 350); },
      dmToggle(code) { const p = this.dml.picked, i = p.indexOf(code); if (i >= 0) p.splice(i, 1); else if (p.length < 50) p.push(code); else this.toast('Up to 50 documents at a time.'); },
      async openDmDoc(code) {
        const D = this.dmd; if (D.code !== code) D.data = null; D.code = code; D.busy = true; D.error = '';
        if (!this.dm.me) this.loadDm(true);
        if (!this.dmOffices) get('mobile/dmts.php', {action:'offices'}).then(o => { this.dmOffices = o; }).catch(() => {});   // v3.30: office names for the journey
        if (this.dmJr.code !== code) this.dmJr = {code, data:null};
        get('dmts/insights.php', {action:'journey', code}).then(j => { if (this.dmJr.code === code) this.dmJr.data = j; }).catch(() => {});   // journey fails quietly
        try { const d = await get('mobile/dmts.php', {action:'track', code}); if (D.code === code) D.data = d; } catch (e) { if (D.code === code) this.fail(e, D); } finally { D.busy = false; }
      },
      /** A typed or scanned value → tracking number (QR codes of DMTS slips may hold the tracking page address). */
      dmCode(t) { t = String(t || '').trim(); const m = t.match(/[?&](?:tracking|code|tracking_number)=([^&#\s]+)/i); if (m) { try { t = decodeURIComponent(m[1]); } catch (e) { t = m[1]; } } return t.replace(/[^A-Za-z0-9_-]/g, '').toUpperCase().slice(0, 100); },
      dmTrackGo() { const c = this.dmCode(this.dmQ); if (!c) { this.toast('Type or scan a tracking number.'); return; } this.go('dt/' + c); },
      /** Same wording as the DMTS tracking page. */
      dmAction(h, i, list) {
        const a = h.action;
        if ((a === 'IN' || a === 'RECEIVE' || a === 'CREATE' || a === 'CREATED') && list && i === list.length - 1) return 'Created at ' + (h.office || '—');
        if (a === 'IN' || a === 'RECEIVE') return 'Received at ' + (h.office || '—');
        if (a === 'OUT' || a === 'OUTGOING') return h.dest ? 'Sent to ' + h.dest : 'Released for any office to receive';
        if (a === 'COMPLETE' || a === 'COMPLETED') return 'Completed at ' + (h.office || '—');
        if (a === 'REMARK') return 'Remark';
        if (a === 'CANCEL' || a === 'CANCELLED') return 'Cancelled';
        const ship = {SHIP_TAG:'Tagged for shipping', SHIP_ADD:'Added to a waybill', SHIPPED:'Shipped', SHIP_ISSUE:'Not received on arrival', SHIP_UNTAG:'Removed from shipping'}[a];   // v4.6.3: Ship Document
        if (ship) return ship + (a === 'SHIPPED' && h.dest ? ' to ' + h.dest : '');
        return a.charAt(0) + a.slice(1).toLowerCase();
      },
      dmHereNow(h, i, d) { return i === 0 && ['IN', 'RECEIVE'].includes(h.action) && !d.done; },
      dmStatus(s) { return ({IN_OFFICE:'In office', IN_TRANSIT:'In transit', FLOATING:'Floating', RECEIVED:'Received', CREATED:'Created', CREATE:'Created', COMPLETED:'Completed', COMPLETE:'Completed', CANCELLED:'Cancelled', DELETED:'Deleted', OUTGOING:'Sent', SHIPPED:'Shipped'})[String(s || '').toUpperCase()] || String(s || '').replace(/_/g, ' ').toLowerCase(); },
      dmTone(s) { return ({IN_OFFICE:'green', RECEIVED:'green', IN_TRANSIT:'blue', FLOATING:'orange', CREATED:'gray', CREATE:'gray', COMPLETED:'teal', COMPLETE:'teal', CANCELLED:'red', SHIPPED:'blue'})[String(s || '').toUpperCase()] || 'gray'; },
      ageCls(min) { const d = (Number(min) || 0) / 1440; return d <= 3 ? 'ok' : d <= 7 ? 'warn' : 'bad'; },
      dmAge, minutesLabel, pesos,
      dmWhere(r) {
        const q = this.dml.queue;
        if (q === 'incoming') return 'from ' + (r.from || '—') + ' · ' + dmAge(r.at);
        if (q === 'outgoing') return 'to ' + (r.dest || 'any office') + ' · ' + dmAge(r.at) + (r.office ? ' · now at ' + r.office : r.status === 'IN_TRANSIT' ? ' · not yet received' : '');
        if (q === 'floating') return 'released by ' + (r.from || '—') + ' · ' + dmAge(r.at);
        if (q === 'received') return 'received ' + dmAge(r.at);
        return (r.office ? 'at ' + r.office : this.dmStatus(r.status)) + ' · created ' + dmAge(r.createdAt);
      },
      async dmAfter() {
        const r = this.route.name;
        this.loadDm(true);
        if (r === 'dmq') await this.openDmList(this.dml.queue, 1);
        if (r === 'dt') await this.openDmDoc(this.dmd.code);
      },
      /* ---- v3.30 Document story (journey at a glance) and a clear confirmation after each action the server confirmed */
      dmOffName(ab) { const k = String(ab || '').replace(/^[ms]:/, '').replace(/^sub:/, ''); if (!k) return 'any office (floating)'; const O = this.dmOffices || {main:[], sub:[]}; const o = [...(O.main || []), ...(O.sub || [])].find(x => x.ab === k); return o ? o.name : k; },
      dmNowTime() { const d = new Date(), h = d.getHours(); return (h % 12 || 12) + ':' + String(d.getMinutes()).padStart(2, '0') + (h < 12 ? ' AM' : ' PM'); },
      dmNoticeFrom(kind, out) {
        const R = (out && out.data) || out || {}, done = R.done || [], failed = R.failed || []; if (!done.length) return;
        out = R;
        const n = done.length, M = this.dm.me || {};
        const title = kind === 'send' ? (n === 1 ? 'Successfully transmitted to ' : n + ' documents successfully transmitted to ') + this.dmOffName(out.dest)
          : (n === 1 ? 'Successfully received at ' : n + ' documents successfully received at ') + (M.display || '');
        this.dmNotice = {tone: failed.length ? 'warn' : 'ok', title: failed.length ? title + ' — ' + failed.length + ' not done' : title,
          detail: this.dmNowTime() + ' • Received by: ' + (kind === 'send' ? 'Pending' : (M.name || M.display || '')), codes: done.map(x => x.code), failed: failed.map(x => x.message)};
      },
      /** The journey as steps, oldest first: Created → Sent to … → Received → Routed to … → Received → Currently with … */
      dmStory(D) {
        if (!D || !D.history || !D.history.length) return [];
        const steps = []; let sent = 0;
        for (const h of D.history.slice().reverse()) {
          const a = h.action, base = {sub:h.office || '', at:h.at};
          if (a === 'CREATE' || a === 'CREATED') steps.push({...base, label:'Created', kind:'done'});
          else if (a === 'OUT' || a === 'OUTGOING') { sent++; steps.push({...base, label:(sent === 1 ? 'Sent to ' : 'Routed to ') + this.dmOffName(h.dest), kind:'done'}); }
          else if (a === 'IN' || a === 'RECEIVE') steps.push({...base, label:'Received', kind:'done'});
          else if (a === 'COMPLETE' || a === 'COMPLETED') steps.push({...base, label:'Completed', kind:'done'});
          else if (a === 'CANCEL' || a === 'CANCELLED') steps.push({...base, label:'Cancelled', kind:'bad'});
          else if (a === 'REJECT' || a === 'REJECTED') steps.push({...base, label:'Rejected', kind:'bad'});
          else if (a === 'SHIPPED') steps.push({...base, label:'Shipped to ' + (h.dest || 'another branch'), kind:'done'});   // v4.6.3: Ship Document (the other shipping lines stay in the full route)
          else if (a === 'SHIP_ISSUE') steps.push({...base, label:'Not received on arrival', kind:'bad'});
        }
        if (D.done) return steps;
        if (D.status === 'IN_TRANSIT') steps.push({label:'In transit to ' + this.dmOffName(D.dest), sub:'Received by: Pending', kind:'now'});
        else if (D.status === 'SHIPPED') steps.push({label:'Shipped to ' + (D.ship && D.ship.dest ? D.ship.dest : this.dmOffName(D.dest)), sub:'Under waybill ' + (D.ship && D.ship.waybill ? D.ship.waybill : '') + ' · the branch receives it through Ship Document', kind:'now'});
        else if (D.office) steps.push({label:'Currently with ' + this.dmOffName(D.office), sub:D.here ? 'In your office' : '', kind:'now'});
        else steps.push({label:'Floating', sub:'Any office can receive it', kind:'now'});
        return steps;
      },
      dmReceive(codes, doc = null) {
        const M = this.dm.me || {};
        this.openSheet({title:'Receive ' + (codes.length === 1 ? codes[0] : codes.length + ' documents'),
          review:() => [['Receive', codes.join(', ')], ['At', M.display + (M.officeName && M.officeName !== M.display ? ' · ' + M.officeName : '')],
            ...(doc && doc.office && !doc.here ? [['Note', 'DMTS shows it at ' + doc.office + '. Receive it only if your office has the paper now.']] : []),
            ...(doc && doc.status === 'IN_TRANSIT' && !doc.toMe && doc.dest ? [['Note', 'It was sent to ' + doc.dest + ', not to your office.']] : []),
            ['Do this', 'only when the paper is in your hands. DMTS records you as the receiver.']],
          run:() => call('mobile/dmts.php', {method:'POST', body:{action:'receive', codes}, timeout:60000}),
          after:out => { this.dmNoticeFrom('receive', out); this.dml.picked = []; this.dml.pick = false; return this.dmAfter(); }, verify:() => this.dmAfter()});
      },
      dmDestLabel(v) {
        if (!v) return 'Floating — any office can receive it';
        const O = this.dmOffices || {main:[], sub:[]}, ab = v.slice(2), sub = v.startsWith('s:');
        const o = (sub ? O.sub : O.main).find(x => x.ab === ab);
        return o ? o.name + (sub ? ' (Sub Office)' : ' (' + o.ab + ')') : ab;
      },
      async dmSend(codes) {
        try { if (!this.dmOffices) this.dmOffices = await get('mobile/dmts.php', {action:'offices'}); } catch (e) { this.toast(e.message); return; }
        const M = this.dm.me || {};
        // v4.4.0: any office (the v3.29 "usual next office" check is gone)
        this.openSheet({title:'Send ' + (codes.length === 1 ? codes[0] : codes.length + ' documents'), fields:[{k:'dest', label:'Send to', type:'office'}], values:{dest:''},
          review:v => [['Send', codes.join(', ')], ['From', M.display], ['To', this.dmDestLabel(v.dest)], ['Then', v.dest ? 'It shows as in transit until that office receives it.' : 'Any office can receive it.']],
          run:v => call('mobile/dmts.php', {method:'POST', body:{action:'send', codes, dest:v.dest.slice(2), sub:v.dest.startsWith('s:') ? 1 : 0}, timeout:60000}),
          after:out => { this.dmNoticeFrom('send', out); this.dml.picked = []; this.dml.pick = false; return this.dmAfter(); }, verify:() => this.dmAfter()});
      },
      dmRemark(d) {
        this.openSheet({title:'Add a remark', fields:[{k:'text', label:'Remark (shown in the DMTS history)', type:'textarea', req:true}], values:{text:''},
          review:v => [['Document', d.code], ['Remark', v.text]], run:v => call('mobile/dmts.php', {method:'POST', body:{action:'remark', code:d.code, text:v.text}}),
          after:() => this.dmAfter(), verify:() => this.dmAfter()});
      },
      dmComplete(d) {
        this.openSheet({title:'Mark completed', fields:[{k:'note', label:'Completion note (optional)', type:'textarea'}], values:{note:''},
          review:v => [['Document', d.code + ' · ' + d.type], ['Complete', 'The document leaves every list. This cannot be undone here.'], ...(v.note ? [['Note', v.note]] : [])],
          run:v => call('mobile/dmts.php', {method:'POST', body:{action:'complete', code:d.code, note:v.note}}), after:() => this.dmAfter(), verify:() => this.dmAfter()});
      },
      dmHomeUrl() { const u = (this.dm.me && this.dm.me.trackUrl) || ''; return u.split('track.php')[0]; },
      dmEmpty(q) { return ({incoming:'Nothing is on its way to your office.', received:'No documents are waiting in your office.', outgoing:'Nothing sent by your office is still open.', floating:'No floating documents from your office.', my:'You have not created DMTS documents.'})[q] || 'Nothing here.'; },
      /** Automatic texts ("Sent from …", "Received at …") repeat the line above them; remarks typed by people are shown. */
      dmShowRemark(h) { const r = String(h.remarks || '').trim(); return r !== '' && (['REMARK', 'COMPLETE', 'COMPLETED', 'CANCEL', 'CANCELLED'].includes(h.action) || !/^(Sent from |Received at |Created from OG)/.test(r)); },
      /* ---------------- Chats (Messenger: PGR-WORKSPACE users, text and links only) */
      async mxLoad() { const vv = window.visualViewport;
        if (vv && !this._mxVv) { this._mxVv = 1; let lastH = vv.height; const keep = () => { if (this.route.name !== 'mxc') return; if (window.scrollY) window.scrollTo(0, 0);
            const b = this.$refs.mxMsgs; if (b && vv.height < lastH && b.scrollHeight - b.scrollTop - b.clientHeight < 160 + (lastH - vv.height)) b.scrollTop = b.scrollHeight; lastH = vv.height; };
          vv.addEventListener('resize', keep); vv.addEventListener('scroll', keep); }
        try { const d = await get('messenger/api.php', {action:'init'}); Object.assign(this.mx, {state:'ok', unread:d.unread, reactions:d.reactions, editMinutes:d.editMinutes, prefs:d.prefs, photos:d.photos || {}}); this.mxOnBuzz(d.buzz);
          if (!this.mxPoll) this.mxPoll = setInterval(async () => { if (document.hidden || this.mx.state !== 'ok') return; try { const u = await get('messenger/api.php', {action:'unread'}); this.mx.unread = u.unread; this.mxOnBuzz(u.buzz); } catch (e) {} }, 15000); }
        catch (e) { this.mx.state = 'none'; } },
      mxOnBuzz(b) { if (!b) return; let seen = 0; try { seen = Number(localStorage.getItem('og-buzz-seen') || 0); } catch (e) {} if (b.id <= seen) return;
        try { localStorage.setItem('og-buzz-seen', String(b.id)); } catch (e) {} if (this.route.name === 'mxc' && this.mxc.id === b.conversation) return; this.mx.buzz = b; phoneBuzz(); clearTimeout(this._mxbT); this._mxbT = setTimeout(() => { this.mx.buzz = null; }, 30000); },
      mxPhoto(id) { const v = (this.mx.photos || {})[id]; return v ? 'photo.php?u=' + id + '&v=' + encodeURIComponent(v) : ''; },
      mxOwnPhoto(id) { return /^\d+$/.test(String((this.mx.photos || {})[id] || '')); },   // a picture added here (an HRMIS one is 'h…')
      async mxBuzz() { const C = this.mxc; if (this.mx.buzzing || !C.id) return; this.mx.buzzing = true;
        try { await call('messenger/api.php', {method:'POST', body:{action:'buzz', id:C.id}}); this.toast(C.info.kind === 'group' ? 'You buzzed the group.' : 'You buzzed ' + this.mxFirst(C.info.title) + '.'); this.mxSync(); }
        catch (e) { this.toast(e.message); } finally { setTimeout(() => { this.mx.buzzing = false; }, 3000); } },
      mxAtList() { if (this.mxAt === null || this.mxc.info.kind !== 'group') return []; const q = this.mxAt.toLowerCase(), my = (this.me.user || {}).id;
        return (this.mxc.info.members || []).filter(p => p.id !== my && p.name.toLowerCase().includes(q)).slice(0, 5); },
      mxPickAt(p) { const C = this.mxc, at = C.text.lastIndexOf('@'); C.text = C.text.slice(0, at) + '@' + p.name + ' '; if (!this.mxMentions.includes(p.id)) this.mxMentions.push(p.id); this.mxAt = null; },
      mxAtParts(t) { const names = this.mxMemberNames; if (!names.length || !t.includes('@')) return [{t}];
        const re = new RegExp('@(' + names.map(n => n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'g'); const out = []; let last = 0, m, my = (this.me.user || {}).name;
        while ((m = re.exec(t))) { if (m.index > last) out.push({t:t.slice(last, m.index)}); out.push({t:m[0], at:true, me:((this.mxc.info.members || []).find(p => p.name === m[1]) || {}).id === (this.me.user || {}).id}); last = m.index + m[0].length; }
        if (last < t.length) out.push({t:t.slice(last)}); return out; },
      async mePhoto(ev) { const f = ev.target.files[0]; ev.target.value = ''; if (!f) return; this.photoBusy = true;
        try { const img = await new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => no(Error('That photo could not be read. Try another one.')); i.src = URL.createObjectURL(f); });
          const side = Math.min(img.naturalWidth, img.naturalHeight), c = document.createElement('canvas'); c.width = c.height = 256;
          c.getContext('2d').drawImage(img, (img.naturalWidth - side) / 2, (img.naturalHeight - side) / 2, side, side, 0, 0, 256, 256); URL.revokeObjectURL(img.src);
          const blob = await new Promise(ok => c.toBlob(ok, 'image/jpeg', .85));
          const r = await call('photo.php?action=save', {method:'POST', raw:blob}); this.mx.photos = {...(this.mx.photos || {}), [this.me.user.id]:r.data.version}; this.toast('Profile picture saved.'); }
        catch (e) { this.toast(e.message); } finally { this.photoBusy = false; } },
      async meRemovePhoto() { if (!confirm('Remove your profile picture?')) return; this.photoBusy = true;
        try { const r = await call('photo.php?action=remove', {method:'POST', raw:new Blob([])}); const p = {...(this.mx.photos || {})}, v = r && r.data ? r.data.version : null;   // v4.0.4: the HRMIS picture comes back
          if (v) p[this.me.user.id] = v; else delete p[this.me.user.id]; this.mx.photos = p; this.toast(v ? 'Your picture was removed. Your HRMIS picture is shown.' : 'Profile picture removed.'); }
        catch (e) { this.toast(e.message); } finally { this.photoBusy = false; } },
      mxParts(t) { const out = []; let last = 0; t = String(t || ''); t.replace(MX_LINK, (m, at) => { if (at > last) out.push(...this.mxAtParts(t.slice(last, at))); out.push({t:m, link:true}); last = at + m.length; return m; }); if (last < t.length) out.push(...this.mxAtParts(t.slice(last))); return out; },
      mxWhen(v) { const d = mxUtc(v); if (!d) return ''; const h = d.getHours(), t = (h % 12 || 12) + ':' + String(d.getMinutes()).padStart(2, '0') + (h < 12 ? ' AM' : ' PM');
        return d.toDateString() === new Date().toDateString() ? t : (Date.now() - d) / 864e5 < 6 ? d.toLocaleDateString('en-PH', {weekday:'short'}) : d.toLocaleDateString('en-PH', {month:'short', day:'numeric'}); },
      mxDay(v) { const d = mxUtc(v); return d ? d.toDateString() : ''; },
      mxDayLabel(v) { const d = mxUtc(v); if (!d) return ''; const y = new Date(Date.now() - 864e5); return d.toDateString() === new Date().toDateString() ? 'Today' : d.toDateString() === y.toDateString() ? 'Yesterday' : d.toLocaleDateString('en-PH', {weekday:'short', month:'short', day:'numeric'}); },
      mxFirst(n) { return String(n || '').trim().split(/\s+/)[0] || ''; },
      async mxLoadList(quiet) { const L = this.mxl; if (!quiet) L.busy = true;
        try { const d = await get('messenger/api.php', {action:'conversations', q:L.q}); L.rows = d.rows; this.mx.unread = d.unread; if (d.photos) this.mx.photos = d.photos; } catch (e) { if (!quiet) this.toast(e.message); } finally { L.busy = false; } },
      mxSearch() { clearTimeout(this._mxqT); this._mxqT = setTimeout(() => this.mxLoadList(), 350); },
      async mxOpen(id) { const C = this.mxc;
        if (C.id !== id) Object.assign(C, {id, info:{members:[], title:(this.mxl.rows.find(x => x.id === id) || {}).title || ''}, msgs:[], more:false, typing:[], sel:0, text:'', reply:null, edit:null, readUpTo:0, pins:[], pinsOpen:false, failed:null});
        const want = /^m-\d+$/.test(this.mxWant) ? +this.mxWant.slice(2) : 0; this.mxWant = '';
        try { const d = await get('messenger/api.php', {action:'open', id}); if (C.id !== id) return; Object.assign(C, {info:d.info, msgs:d.messages, more:d.more, since:d.now, pins:d.pins || []});
          if (want) { for (let n = 0; n < 40 && C.more && C.msgs.length && !C.msgs.some(m => m.id === want) && C.msgs[0].id > want; n++) await this.mxOlder(); nextTick(() => ogmFocus('m-' + want)); }
          else nextTick(() => this.mxBottom()); this.mxRead(); this.mxGrow(); }
        catch (e) { this.toast(e.message); } },
      async mxOlder() { const C = this.mxc, id = C.id; if (!C.msgs.length) return; try { const d = await get('messenger/api.php', {action:'open', id, before:C.msgs[0].id}); if (C.id !== id) return; C.msgs = d.messages.filter(m => !C.msgs.some(x => x.id === m.id)).concat(C.msgs); C.more = d.more; } catch (e) { this.toast(e.message); } },
      /* v3.29 chat: jump to a message (reply quote, pinned strip), loading older pages until it is on screen */
      async mxJump(mid) { const C = this.mxc; if (!mid) return; C.pinsOpen = false;
        for (let n = 0; n < 40 && C.more && C.msgs.length && !C.msgs.some(m => m.id === mid) && C.msgs[0].id > mid; n++) await this.mxOlder();
        if (!C.msgs.some(m => m.id === mid)) { this.toast('That message is no longer available.'); return; } nextTick(() => ogmFocus('m-' + mid)); },
      mxGrow() { nextTick(() => { const t = this.$refs.mxText; if (!t) return; t.style.height = ''; if (!t.value) return; t.style.height = 'auto'; t.style.height = Math.min(Math.max(t.scrollHeight + 2, 46), 132) + 'px'; }); },
      async mxPin(m, on) { this.mxc.sel = 0;
        try { this.mxc.pins = (await call('messenger/api.php', {method:'POST', body:{action:'pin', messageId:m.id, on}})).data.pins || []; this.toast(on ? 'Message pinned.' : 'Message unpinned.'); this.mxSync(); } catch (e) { this.toast(e.message); } },
      mxPinned(m) { return this.mxc.pins.some(p => p.id === m.id); },
      mxCanPin(m) { const C = this.mxc; if (m.deleted || m.kind === 'system' || m.kind === 'buzz') return false; return C.info.kind !== 'group' || !!C.info.admin || !!m.mine; },
      async mxSeenWho(m) { this.mxSeenBox = {busy:true, seen:[], notSeen:[], total:0};
        try { const d = await get('messenger/api.php', {action:'seen', messageId:m.id}); this.mxSeenBox = {busy:false, seen:d.seen || [], notSeen:d.notSeen || [], total:d.total || 0}; } catch (e) { this.mxSeenBox = null; this.toast(e.message); } },
      mxTs(e, m) { const t = e.touches[0]; this.mxTouch = {id:m.id, x:t.clientX, y:t.clientY, dx:0, at:Date.now()}; clearTimeout(this._mxLp); this._mxLp = setTimeout(() => { if (this.mxTouch && this.mxTouch.id === m.id && Math.abs(this.mxTouch.dx) < 10) { this.mxTouch = null; this.mxSelect(m); if (navigator.vibrate) try { navigator.vibrate(15); } catch (x) {} } }, 500); },
      mxTm(e) { const T = this.mxTouch; if (!T) return; const t = e.touches[0]; T.dx = t.clientX - T.x; if (Math.abs(t.clientY - T.y) > 12) { this.mxTouch = null; clearTimeout(this._mxLp); } },
      mxTe(m) { const T = this.mxTouch; clearTimeout(this._mxLp); this.mxTouch = null; if (T && T.id === m.id && T.dx > 60 && !m.deleted && m.kind !== 'system' && m.kind !== 'buzz') this.mxReply(m); },
      mxSwipe(m) { const T = this.mxTouch; return T && T.id === m.id && T.dx > 0 ? 'transform:translateX(' + Math.min(T.dx, 70) + 'px)' : ''; },
      mxBottom() { const b = this.$refs.mxMsgs; if (b) b.scrollTop = b.scrollHeight; window.scrollTo(0, document.body.scrollHeight); },
      async mxSync() { const C = this.mxc, id = C.id; if (!id || this.route.name !== 'mxc') return;
        const after = C.msgs.length ? C.msgs[C.msgs.length - 1].id : 0;
        try { const d = await get('messenger/api.php', {action:'sync', id, after, since:C.since}); if (C.id !== id) return;
          for (const m of d.changed) { const i = C.msgs.findIndex(x => x.id === m.id); if (i >= 0) C.msgs.splice(i, 1, m); }
          const add = d.messages.filter(m => !C.msgs.some(x => x.id === m.id)); if (add.some(m => m.kind === 'buzz' && !m.mine)) { add.forEach(m => { if (m.kind === 'buzz') m.fresh = true; }); phoneBuzz(); } if (add.length) { C.msgs.push(...add); nextTick(() => this.mxBottom()); this.mxRead(); }
          C.typing = d.typing; if (d.now) C.since = d.now; if (d.pins) C.pins = d.pins; for (const s2 of d.seen) { const p = C.info.members.find(x => x.id === s2.id); if (p) { p.lastRead = s2.lastRead; p.delivered = s2.delivered; } } } catch (e) {} },
      async mxRead() { const C = this.mxc, last = C.msgs.length ? C.msgs[C.msgs.length - 1].id : 0; if (!last || last <= C.readUpTo || document.hidden) return; C.readUpTo = last;
        try { const r = await call('messenger/api.php', {method:'POST', body:{action:'read', id:C.id, lastId:last}}); this.mx.unread = r.data.unread; } catch (e) {} },
      mxTyped() { if (this.mxc.info.kind === 'group') { const m = this.mxc.text.match(/(?:^|\s)@([^@\n]{0,30})$/); this.mxAt = m ? m[1] : null; } else this.mxAt = null;
        const now = Date.now(); if (this.mxc.edit || now - this.mxTypedAt < 3000 || !this.mxc.text.trim()) return; this.mxTypedAt = now; call('messenger/api.php', {method:'POST', body:{action:'typing', id:this.mxc.id}}).catch(() => {}); },
      mxSeen(m) { const C = this.mxc, mine = C.msgs.filter(x => x.mine && x.kind !== 'system' && !x.deleted); if (!mine.length || mine[mine.length - 1].id !== m.id) return '';
        const o = (C.info.members || []).filter(p => p.lastRead >= m.id && p.id !== (this.me.user || {}).id); if (!o.length) { const oth = (C.info.members || []).filter(p => p.id !== (this.me.user || {}).id), dl = oth.filter(p => (p.delivered || 0) >= m.id).length; if (!dl) return 'Sent'; if (C.info.kind === 'direct') return 'Delivered'; return dl >= oth.length ? 'Delivered to everyone' : 'Delivered to ' + dl + ' of ' + oth.length; }
        if (C.info.kind === 'direct') return 'Seen'; const all = (C.info.members || []).filter(p => p.id !== (this.me.user || {}).id).length;
        return o.length >= all ? 'Seen by everyone' : 'Seen by ' + o.length + ' of ' + all; },
      mxSelect(m) { if (m.deleted || m.kind === 'system') return; this.mxc.sel = this.mxc.sel === m.id ? 0 : m.id; },
      mxSelMsg() { return this.mxc.msgs.find(x => x.id === this.mxc.sel) || null; },
      floatSettings() { if (window.ogFloat) window.ogFloat.settings(); },
      mxResync() { return this.mxSync(); },   // v3.29: "since" is always the server's own clock (the last reply's "now"), never the phone's
      async mxSend() { const C = this.mxc, text = C.text; if (!text.trim() || C.sending) return; C.sending = true;
        try { if (C.edit) { await call('messenger/api.php', {method:'POST', body:{action:'edit', messageId:C.edit.id, text}}); C.edit = null; C.text = ''; await this.mxResync(); }
          else { const reply = C.reply, replyTo = reply ? reply.id : 0, F = C.failed, ment = this.mxMentions.slice();
            // v3.29: a retry of the same text reuses the same clientId, so the server never stores it twice
            const clientId = F && F.conv === C.id && F.text === text && F.replyTo === replyTo ? F.clientId : Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
            C.failed = {conv:C.id, text, replyTo, clientId}; C.text = ''; C.reply = null; this.mxGrow();
            const mentions = ment.filter(id => { const p = (C.info.members || []).find(x => x.id === id); return p && text.includes('@' + p.name); }); this.mxMentions = []; this.mxAt = null;
            try { await call('messenger/api.php', {method:'POST', body:{action:'send', id:C.id, text, replyTo, clientId, mentions}}); }
            catch (e) { if (!C.text) { C.text = text; C.reply = reply; this.mxMentions = ment; this.mxGrow(); } throw e; }
            C.failed = null; await this.mxSync(); } }
        catch (e) { this.toast(e.message); if (C.edit && !C.text) C.text = text; } finally { C.sending = false; } },
      async mxReact(m, e) { const mine = (m.reactions.find(x => x.mine) || {}).emoji; this.mxc.sel = 0;
        try { await call('messenger/api.php', {method:'POST', body:{action:'react', messageId:m.id, emoji:e === mine ? '' : e}}); await this.mxResync(); } catch (x) { this.toast(x.message); } },
      mxReply(m) { this.mxc.edit = null; this.mxc.reply = m; this.mxc.sel = 0; },
      mxEdit(m) { this.mxc.reply = null; this.mxc.edit = m; this.mxc.text = m.text; this.mxc.sel = 0; },
      mxCancel() { if (this.mxc.edit) this.mxc.text = ''; this.mxc.edit = null; this.mxc.reply = null; },
      async mxUnsend(m) { this.mxc.sel = 0; if (!confirm('Unsend this message for everyone?')) return; try { await call('messenger/api.php', {method:'POST', body:{action:'unsend', messageId:m.id}}); await this.mxResync(); } catch (e) { this.toast(e.message); } },
      async mxInfo(id) { try { this.mxc.info = await get('messenger/api.php', {action:'info', id}); if (this.mxc.id !== id) this.mxc.id = id; } catch (e) { this.toast(e.message); } },
      async mxFlag(f, on) { try { this.mxc.info = (await call('messenger/api.php', {method:'POST', body:{action:'flag', id:this.mxc.id, flag:f, on}})).data; } catch (e) { this.toast(e.message); } },
      async mxGroup(what, extra = {}) { try { const r = await call('messenger/api.php', {method:'POST', body:{action:'group_change', id:this.mxc.id, what, ...extra}}); if (r.data.left) { this.go('chat', true); return; } this.mxc.info = r.data; } catch (e) { this.toast(e.message); } },
      mxRename() { const t = prompt('Group name', this.mxc.info.title); if (t && t.trim()) this.mxGroup('rename', {title:t.trim()}); },
      mxLeave() { if (confirm('Leave this group? You will stop receiving its messages.')) this.mxGroup('leave'); },
      mxPeople() { const N = this.mxn; clearTimeout(this._mxpT); this._mxpT = setTimeout(async () => { try { const ex = N.kind === 'add' ? (this.mxc.info.members || []).map(p => p.id) : [];
        N.hits = (await get('messenger/api.php', {action:'people', q:N.q.trim()})).filter(p => !ex.includes(p.id) && !N.picked.some(x => x.id === p.id)); } catch (e) { N.hits = []; } }, 250); },
      async mxChoose(p) { const N = this.mxn;
        if (N.kind === 'direct') { try { const r = await call('messenger/api.php', {method:'POST', body:{action:'direct', userId:p.id}}); this.go('chat/' + r.data.id, true); } catch (e) { N.error = e.message; } return; }
        if (!N.picked.some(x => x.id === p.id)) N.picked.push(p); N.hits = N.hits.filter(x => x.id !== p.id); },   // v3.21: the list stays, keep picking
      async mxSaveNew() { const N = this.mxn; if (N.busy) return; N.busy = true; N.error = '';
        try { if (N.kind === 'group') { const r = await call('messenger/api.php', {method:'POST', body:{action:'group', title:N.title, ids:N.picked.map(p => p.id)}}); this.go('chat/' + r.data.id, true); }
          else { await call('messenger/api.php', {method:'POST', body:{action:'group_change', id:N.conv, what:'add', ids:N.picked.map(p => p.id)}}); this.go('chat/' + N.conv + '/info', true); } }
        catch (e) { N.error = e.message; } finally { N.busy = false; } },
      async mxPrefs(hide) { try { this.mx.prefs = (await call('messenger/api.php', {method:'POST', body:{action:'prefs', hidePreview:hide}})).data; } catch (e) { this.toast(e.message); } },
      /* ---------------- Projects */
      async pjLoadList() { this.pjs.busy = true; try { this.pjs.rows = (await get('projects/api.php', {action:'projects'})).rows; } catch (e) { this.toast(e.message); } finally { this.pjs.busy = false; } },
      async pjLoad(id) { const P = this.pv; P.id = id; P.busy = true; try { P.data = await get('projects/api.php', {action:'project', id}); } catch (e) { this.toast(e.message); if (e.status === 403 || e.status === 404) this.go('pj', true); } finally { P.busy = false; } },
      pjPct(p) { const n = p.done + p.open + p.missed; return n ? Math.round(p.done * 100 / n) : 0; },
      async pjQuickAdd(g) { const P = this.pv, title = (P.add[g.key] || '').trim(); if (!title) return; P.add = {...P.add, [g.key]:''};
        try { const r = await call('projects/api.php', {method:'POST', body:{action:'quick_add', id:P.id, sectionId:g.id || 0, title}}); this.toast('Added — set the Responsible person and due date.'); await this.pjLoad(P.id); if (r.data && r.data.id) this.go('tk/' + r.data.id); }
        catch (e) { this.toast(e.message); } },
      async pjToggleDone(t) { if (t.status !== 'done' && t.subTotal > t.subDone && !confirm((t.subTotal - t.subDone) + ' sub-task(s) not done yet. Complete the task and tick them too?')) return;
        try { await call('projects/api.php', {method:'POST', body:{action:t.status === 'done' ? 'reopen' : 'done', id:t.id}}); try { navigator.vibrate && navigator.vibrate(30); } catch (e) {} this.pjLoad(this.pv.id); this.tkRefresh(); } catch (e) { this.toast(e.message); } },
      async tkPatch(field, value) { const D = this.tkd; if (D.busy) return; D.busy = true;
        try { D.data = (await call('projects/api.php', {method:'POST', body:{action:'patch', id:D.id, field, value, version:(D.data || {}).version}})).data; this.toast('Saved.'); if (this.pv.data && D.data.project && D.data.project.id === this.pv.id) this.pjLoad(this.pv.id); }
        catch (e) { this.toast(e.message); this.openTkTask(D.id); } finally { D.busy = false; } },
      /* ---------------- Projects and tasks */
      async loadTk() { try { const d = await get('projects/api.php', {action:'init'}); Object.assign(this.tk, d, {state:'ok'}); } catch (e) { this.tk.state = 'none'; } },
      async tkRefresh() { try { this.tk.counts = await get('projects/api.php', {action:'counts'}); } catch (e) {} },
      async loadTkList(scope, when, page) {
        const L = this.tkl; if (page === 1) { if (L.scope !== scope) L.q = ''; Object.assign(L, {scope, when, rows:[], total:0, more:false, error:''}); }
        L.busy = true;
        try { const d = when === 'updates' ? await get('projects/api.php', {action:'updates', scope, page}) : await get('projects/api.php', {action:'list', scope, when, q:L.q, page}); if (L.scope !== scope || L.when !== when) return; L.rows = page === 1 ? d.rows : L.rows.concat(d.rows); L.total = d.total; L.page = d.page; L.more = d.more;
          if (d.counts) this.tk.counts = {...this.tk.counts, ...d.counts}; }
        catch (e) { this.fail(e, L); } finally { L.busy = false; }
      },
      tkSearch() { const L = this.tkl; clearTimeout(L.timer); L.timer = setTimeout(() => this.loadTkList(L.scope, L.when, 1), 350); },
      tkDue(t) { if (t.status === 'done') return 'Done'; const today = this.tk.today, d = t.due; if (d === today) return 'Today' + (t.dueTime ? ' ' + t.dueTime : '');
        const x = new Date(d + 'T00:00:00'), n = Math.round((x - new Date(today + 'T00:00:00')) / 864e5); if (n === 1) return 'Tomorrow'; if (n === -1) return 'Yesterday';
        return x.toLocaleDateString('en-PH', {month:'short', day:'numeric'}); },
      tkTone(t) { return t.status === 'missed' ? 'red' : t.status === 'done' ? (t.late ? 'orange' : 'green') : t.due === this.tk.today ? 'blue' : ''; },
      tkLabel(t) { return t.status === 'done' && t.late ? 'Done late' : (this.tk.statuses[t.status] || t.status); },
      async tkQuickDone(t) { if (t.subTotal > t.subDone && !confirm((t.subTotal - t.subDone) + ' sub-task(s) not done yet. Mark the task done and tick them too?')) return; try { await call('projects/api.php', {method:'POST', body:{action:'done', id:t.id, version:t.version}}); try { navigator.vibrate && navigator.vibrate(30); } catch (e) {} this.toast('Done.'); this.loadTkList(this.tkl.scope, this.tkl.when, 1); this.tkRefresh(); } catch (e) { this.toast(e.message); if (e.status === 409) this.loadTkList(this.tkl.scope, this.tkl.when, 1); } },
      async openTkTask(id, anchor = '') { const D = this.tkd, X = this.tkx; if (D.id !== id) { D.data = null; this.tkDropFiles(); } D.id = id; D.busy = true; D.text = '';
        Object.assign(X, {anchor:anchor || '', hist:/^a-/.test(anchor || ''), at:[], waitOpen:false, waitNote:''});
        try { D.data = (await get('projects/api.php', {action:'task', id})); this.tkRefresh();   // opening it marks it seen on the server
          if (anchor) { if (/^a-/.test(anchor) && !D.data.activity.some(a => a.anchor === anchor)) X.hist = false; nextTick(() => ogmFocus(anchor)); } }
        catch (e) { this.toast(e.message); } finally { D.busy = false; } },
      /* v3.29 — Updates tab: tap = open the task at the exact comment / sub-task / history line, and mark it seen */
      tkOpenUpdate(t) { const a = (t.update && t.update.anchor) || '';
        if (t.unseen) { t.unseen = false; call('projects/api.php', {method:'POST', body:{action:'seen', id:t.id}}).then(r => { if (r.data) this.tk.counts = {...this.tk.counts, ...r.data}; }).catch(() => {}); }
        this.go('tk/' + t.id + (/^[csa]-\d+$/.test(a) ? '/' + a : '')); },
      async tkSeenAll() { try { const r = await call('projects/api.php', {method:'POST', body:{action:'seen', scope:this.tkl.scope}}); if (r.data) this.tk.counts = {...this.tk.counts, ...r.data}; this.tkl.rows.forEach(t => { t.unseen = false; }); } catch (e) { this.toast(e.message); } },
      tkUpdN(scope) { return +(this.tk.counts || {})[TK_UPD[scope]] || 0; },
      /** 409 = someone changed it (or it is closed): show the server’s words and reload the task. */
      tkConflict(e) { this.toast(e.message); if (e.status === 409 || e.status === 404 || e.status === 403) this.openTkTask(this.tkd.id); },
      /* @mentions: the word after "@" before the cursor → suggestions from the task’s mentionable people */
      tkMentionScan(ev) { const X = this.tkx, D = this.tkd, el = ev.target, pos = el.selectionStart || 0, before = D.text.slice(0, pos), m = before.match(/(^|\s)@([^\s@]{0,30}(?: [^\s@]{0,30})?)$/);
        if (!m || !D.data) { X.at = []; return; } const q = m[2].toLowerCase();
        X.at = (D.data.mentionable || []).filter(p => !q || p.name.toLowerCase().includes(q)).slice(0, 6); X.atFrom = pos - m[2].length - 1; X.atTo = pos; },
      tkMentionPick(p) { const X = this.tkx, D = this.tkd; D.text = D.text.slice(0, X.atFrom) + '@' + p.name + ' ' + D.text.slice(X.atTo); X.at = [];
        nextTick(() => { const el = this.$refs.tkBox; if (el) { const c = X.atFrom + p.name.length + 2; el.focus(); try { el.setSelectionRange(c, c); } catch (e) {} } }); },
      /** Comment text cut into plain parts and @mentions (rendered as text, never as HTML). */
      tkParts(c) { const text = String(c.text || ''), names = (c.mentions || []).map(x => '@' + x.name).filter(n => n.length > 1).sort((a, b) => b.length - a.length);
        if (!names.length) return [{t:text}]; const out = []; let i = 0, buf = '';
        while (i < text.length) { const n = text[i] === '@' && names.find(x => text.startsWith(x, i)); if (n) { if (buf) out.push({t:buf}); buf = ''; out.push({t:n, m:true}); i += n.length; } else buf += text[i++]; }
        if (buf) out.push({t:buf}); return out; },
      /* attachments: raw parts of 256 KB to file_part; chips while uploading; nothing is kept on the phone */
      tkPickFiles(ev) { const files = [...(ev.target.files || [])]; ev.target.value = ''; const L = (this.tkd.data || {}).fileLimits || {}, per = +L.perComment || 5;
        for (const f of files) { if (this.tkx.files.length >= per) { this.toast('At most ' + per + ' files per comment.'); break; } this.tkUpload(f); } },
      async tkUpload(f) { const D = this.tkd, L = (D.data || {}).fileLimits || {}, size = +L.partBytes || 262144, max = +L.maxBytes || 10485760, types = L.types || ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
        const chip = Vue.reactive({key:uuid(), name:f.name, pct:0, id:0, error:'', image:/^image\//.test(f.type), task:D.id}); this.tkx.files.push(chip);
        if (f.type && !types.includes(f.type)) { chip.error = 'Only photos (JPG, PNG, WEBP) and PDF files.'; return; }
        if (f.size > max) { chip.error = 'Larger than ' + Math.round(max / 1048576) + ' MB.'; return; }
        const total = Math.max(1, Math.ceil(f.size / size)), up = uuid();
        try { for (let i = 0; i < total; i++) { if (chip.gone) return;
            const r = await call('projects/api.php', {method:'POST', params:{action:'file_part', id:chip.task, uploadId:up, index:i, total, name:f.name.slice(0, 200)}, raw:f.slice(i * size, (i + 1) * size), timeout:120000});
            chip.pct = Math.round((i + 1) * 100 / total); if (r.data && r.data.file) { chip.id = r.data.file.id; chip.name = r.data.file.name || chip.name; } }
          if (chip.gone && chip.id) this.tkDiscard(chip.id); else if (!chip.id) chip.error = 'The upload did not finish.'; }
        catch (e) { chip.error = e.message; } },
      tkDiscard(id) { call('projects/api.php', {method:'POST', body:{action:'file_discard', fileId:id}}).catch(() => {}); },
      tkRemoveFile(c) { c.gone = true; if (c.id) this.tkDiscard(c.id); this.tkx.files = this.tkx.files.filter(x => x !== c); },
      tkDropFiles() { (this.tkx.files || []).forEach(c => { c.gone = true; if (c.id) this.tkDiscard(c.id); }); this.tkx.files = []; },
      tkSize(n) { n = +n || 0; return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; },
      /* waiting for someone else */
      async tkWait() { const D = this.tkd, X = this.tkx, note = (X.waitNote || '').trim(); if (!note) { this.toast('Write who or what you are waiting for.'); return; } if (D.busy) return; D.busy = true;
        try { const r = await call('projects/api.php', {method:'POST', body:{action:'waiting', id:D.id, note}}); if (r.data && r.data.id) D.data = r.data; else await this.openTkTask(D.id); X.waitOpen = false; X.waitNote = ''; this.toast(r.message || 'Marked as waiting.'); this.tkRefresh(); }
        catch (e) { this.tkConflict(e); } finally { D.busy = false; } },
      async tkResume() { const D = this.tkd; if (D.busy) return; D.busy = true;
        try { const r = await call('projects/api.php', {method:'POST', body:{action:'resume', id:D.id}}); if (r.data && r.data.id) D.data = r.data; else await this.openTkTask(D.id); this.toast(r.message || 'Resumed.'); this.tkRefresh(); }
        catch (e) { this.tkConflict(e); } finally { D.busy = false; } },
      async tkSubToggle(x) { const D = this.tkd; if (D.busy) return; D.busy = true;
        try { D.data = (await call('projects/api.php', {method:'POST', body:{action:'subtask_toggle', subtaskId:x.id, done:!x.done}})).data; try { navigator.vibrate && navigator.vibrate(20); } catch (e) {} } catch (e) { this.toast(e.message); } finally { D.busy = false; } },
      async tkSubAdd() { const D = this.tkd, title = (D.sub || '').trim(); if (!title || D.busy) return; D.busy = true;
        try { D.data = (await call('projects/api.php', {method:'POST', body:{action:'subtask_add', id:D.id, title}})).data; D.sub = ''; } catch (e) { this.toast(e.message); } finally { D.busy = false; } },
      async tkSubDelete(x) { const D = this.tkd; if (D.busy || !confirm('Remove “' + x.title + '”?')) return; D.busy = true;
        try { D.data = (await call('projects/api.php', {method:'POST', body:{action:'subtask_delete', subtaskId:x.id}})).data; } catch (e) { this.toast(e.message); } finally { D.busy = false; } },
      async tkAct(action) { const D = this.tkd; if (D.busy) return;
        if (action === 'done' && D.data) { const open = D.data.subtasks.filter(x => !x.done).length; if (open && !confirm(open + ' sub-task(s) not done yet. Mark the task done and tick them too?')) return; }
        D.busy = true;
        try { const body = {action, id:D.id}; if (['done', 'reopen', 'cancel'].includes(action) && D.data) body.version = D.data.version;
          const r = await call('projects/api.php', {method:'POST', body}); D.data = r.data; if (r.message) this.toast(r.message); this.tkRefresh(); } catch (e) { this.tkConflict(e); } finally { D.busy = false; } },
      async tkComment() { const D = this.tkd, X = this.tkx, text = D.text.trim(); if (D.busy) return;
        if (X.files.some(c => !c.id && !c.error)) { this.toast('Wait for the files to finish uploading.'); return; }
        const files = X.files.filter(c => c.id).map(c => c.id); if (!text && !files.length) return; D.busy = true;
        try { D.data = (await call('projects/api.php', {method:'POST', body:{action:'comment', id:D.id, text, files}})).data; D.text = ''; X.files = []; X.at = []; } catch (e) { this.toast(e.message); } finally { D.busy = false; } },
      newTkForm() { const now = new Date(); this.tkHits = []; this.tkn = {title:'', people:[], q:'', repeat:'', due:this.tk.today, dueTime:'', priority:2, notes:'', link:'', weekdays:['1'], dayOfMonth:now.getDate(), month:now.getMonth() + 1, start:this.tk.today, end:'', busy:false, error:'', mode:'shared', subtasks:[]}; },
      tkPeopleSoon() { const N = this.tkn; clearTimeout(this._tkpT); const q = (N.q || '').trim(); if (q.length < 2) { this.tkHits = []; return; }
        this._tkpT = setTimeout(async () => { try { this.tkHits = await get('projects/api.php', {action:'people', q}); } catch (e) { this.tkHits = []; } }, 250); },
      tkAddPerson(p) { const N = this.tkn; if (!N.people.some(x => x.id === p.id)) N.people.push(p); N.q = ''; this.tkHits = []; },
      tkToggleDay(d) { const w = this.tkn.weekdays, i = w.indexOf(d); if (i >= 0) w.splice(i, 1); else w.push(d); },
      async tkCreate() {
        const N = this.tkn; if (N.busy) return; N.error = '';
        if (!N.title.trim()) { N.error = 'Write what needs to be done.'; return; } if (!N.people.length) { N.error = 'Choose who will do it.'; return; }
        N.busy = true;
        try { const r = await call('projects/api.php', {method:'POST', body:{action:'create', title:N.title, assignees:N.people.map(p => p.id), repeat:N.repeat, due:N.due, dueTime:N.dueTime, priority:N.priority,
            notes:N.notes, link:N.link, weekdays:N.weekdays, dayOfMonth:N.dayOfMonth, month:N.month, start:N.start, end:N.end, mode:N.mode, subtasks:N.subtasks.filter(x => x.title.trim())}});
          this.toast(r.message || 'Task assigned.'); this.tkRefresh(); this.go(N.people.some(p => p.id === (this.tk.me || {}).hid) && N.people.length === 1 ? 'tk' : 'tk/l/assigned/open', true); }
        catch (e) { N.error = e.message; } finally { N.busy = false; }
      },
      async loadTkComp() { const C = this.tkc; C.busy = true;
        try { const d = await get('projects/api.php', {action:'compliance', from:C.from, to:C.to}); C.data = d; C.from = d.from; C.to = d.to; } catch (e) { this.toast(e.message); } finally { C.busy = false; } },
      tkStamp(v) { return this.utcStamp(v); },
      /* v3.29 documents (prefix dm) and Today (prefix td) */
      dmCount(k) { const v = this.dmc[k] !== undefined && this.dmc[k] !== null ? this.dmc[k] : ((this.dm.me && this.dm.me.counts) || {})[k]; return +v || 0; },
      onDmS() { const S = this.dmS; clearTimeout(S.timer); S.busy = S.q.trim().length >= 3; S.timer = setTimeout(() => this.dmSearchRun(1), 300); },
      async dmSearchRun(page = 1) {
        const S = this.dmS, q = S.q.trim(); S.error = '';
        if (q.length < 3) { S.rows = []; S.total = 0; S.more = false; return; }
        S.busy = true;
        try { const d = await get('mobile/dmts.php', {action:'search', q, page}); if (S.q.trim() !== q) return; S.rows = page === 1 ? d.rows : S.rows.concat(d.rows); S.total = d.total; S.page = d.page || page; S.more = d.more; }
        catch (e) { this.fail(e, S); } finally { S.busy = false; }
      },
      /** A scanned routing slip → what this office can do with it now (receive / send / view). */
      async dmScanned(raw) {
        const code = this.dmCode(raw); if (!code) return;
        this.dmLk = {code, busy:true};
        try { this.dmLk = {...(await get('mobile/dmts.php', {action:'lookup', code})), busy:false}; }
        catch (e) { this.dmLk = {code, busy:false, found:false, action:'none', message:e.message}; }
      },
      dmLkDo(a) { const L = this.dmLk; if (!L) return; this.dmLk = null;
        if (a === 'receive') this.dmReceive([L.code], L); else if (a === 'send') this.dmSend([L.code]); else this.go('dt/' + L.code); },
      async dmWatch(D) {
        if (D._wbusy) return; D._wbusy = true;
        try { const r = await call('mobile/dmts.php', {method:'POST', body:{action:D.watched ? 'unwatch' : 'watch', code:D.code}}); D.watched = !!(r.data && r.data.watched); this.toast(r.message || (D.watched ? 'Watching.' : 'No longer watching.'));
          if (r.data && r.data.count !== undefined) this.dmc = {...this.dmc, watching:r.data.count}; }
        catch (e) { this.toast(e.message); } finally { D._wbusy = false; }
      },
      dmRemindGo(D) {
        this.openSheet({title:'Remind ' + (D.remindTo || 'the office'), review:() => [['Document', D.code], ['Remind', D.remindTo || '—'], ['How', 'The people of that office who use OG get a notification to receive it. Once a day per document.']],
          run:() => call('mobile/dmts.php', {method:'POST', body:{action:'remind', code:D.code}}), after:() => this.dmAfter(), verify:() => this.dmAfter()});
      },
      dmJrHops(j) { return (j && j.hops) || []; },
      async tdMe() { try { const d = await get('today/api.php', {action:'me'}); this.td.member = !!(d && d.member); } catch (e) { this.td.member = false; } },
      async tdLoad(fresh) {
        const T = this.td; T.busy = true; T.error = '';
        try { T.data = await get('today/api.php', fresh ? {action:'today', fresh:1} : {action:'today'}); T.member = true; }
        catch (e) { this.fail(e, T); } finally { T.busy = false; }
      },
      tdTaskGroups() { const t = (this.td.data && this.td.data.tasks) || {}; return [['overdue', 'Overdue'], ['today', 'Due today'], ['missed', 'Missed'], ['waiting', 'Waiting']].map(([k, l]) => ({k, l, g:t[k] || {count:0, rows:[]}})).filter(x => x.g.count); },
      async dmInsLoad() {
        const I = this.dmIns; I.error = '';
        if (!I.init) { try { I.init = await get('dmts/insights.php', {action:'init'}); } catch (e) { I.error = e.message; I.init = {tabs:{}, periods:[30, 90, 180, 365]}; } }
        if (!(I.init.tabs || {})[I.tab] && I.tab !== 'board') I.tab = 'board';
        await this.dmInsTabLoad(false);
      },
      /** v3.29 Insights: the same tabs as the desktop (dmts/insights.php); the server decides which tabs this person may open. */
      dmInsTabList() { const T = (this.dmIns.init && this.dmIns.init.tabs) || {board:'Turnaround', money:'Money in process', unusual:'Longer than usual'};
        return Object.entries(T).filter(x => x[0] !== 'journey'); },
      dmInsTitle() { const T = (this.dmIns.init && this.dmIns.init.tabs) || {}; return (T[this.dmIns.tab] || 'Insights') + ' · last ' + this.dmIns.period + ' days · your office'; },
      dmInsCur() { return this.dmIns.cache[this.dmIns.tab + '|' + this.dmIns.period] || null; },
      async dmInsTabLoad(force = true) {
        const I = this.dmIns, tab = I.tab, key = tab + '|' + I.period;
        if (!force && I.cache[key]) return;
        I.busy = true; I.error = '';
        try { const d = await get('dmts/insights.php', {action:tab, period:I.period}); if (I.tab === tab && I.period === +key.split('|')[1]) I.cache = {...I.cache, [key]:d}; }
        catch (e) { if (I.tab === tab) I.error = e.message; }
        finally { I.busy = false; }
      },
      dmInsSet(t) { if (t === 'payee') { this.go('dmpay'); return; } this.dmIns.tab = t; this.dmInsTabLoad(false); },
      dmInsPeriod(p) { this.dmIns.period = p; this.dmInsTabLoad(false); },
      /** Rows of one Insights tab as {t: title, m: [label, value][], link: tracking no.}. */
      dmInsItems(d, tab) {
        const rows = (d && d.rows) || [], P = v => (v === null || v === undefined || v === '') ? '—' : v;
        if (tab === 'board') return rows.map(r => ({t:P(r.office), m:[['Handled', P(r.holds)], ['Open', P(r.open)], ['Median', P(r.medianDays) + ' d'], ['Average', P(r.avgDays) + ' d'], ['Longest', P(r.maxDays) + ' d']]}));
        if (tab === 'money') return rows.map(r => ({t:P(r.loc), m:[['State', ({office:'In office', transit:'In transit', floating:'Floating'})[r.state] || P(r.state)], ['Docs', P(r.docs)], ['Amount', pesos(r.amount || 0)]]}));
        if (tab === 'unusual') return rows.map(r => ({t:P(r.code), link:r.code, m:[['Type', P(r.type)], ['At', P(r.office)], ['Days', P(r.days)], ['Usually', P(r.usualDays)]]}));
        if (tab === 'persons') return rows.map(r => ({t:P(r.name), m:[['Office', P(r.office)], ['Documents', P(r.docs)], ['Holds', P(r.holds)], ['Median', P(r.medianDays) + ' d'], ['Average', P(r.avgDays) + ' d'], ['Longest', P(r.maxDays) + ' d'], ['Open', P(r.open)]]}));
        if (tab === 'bounced') return rows.map(r => ({t:P(r.code), link:r.code, m:[['Type', P(r.type)], ['Office', P(r.office)], ['Received', P(r.receipts) + ' times'], ['Now at', P(r.now)]]}));
        if (tab === 'workload') return rows.map(r => ({t:P(r.name), m:[['Received', P(r.received)], ['Released', P(r.released)], ['Average hours', P(r.avgHours)], ['Holding', P(r.holding)]]}));
        if (tab === 'digest') return ((d && d.offices) || []).map(r => ({t:P(r.name || r.office), m:[['Received', P(r.received)], ['Released', P(r.released)], ['Pending', P(r.pending)], ['Waiting', pesos(r.amountWaiting || 0)]]}));
        return [];
      },
      /** Payee lookup (dmts/insights.php payee): documents of a payee with totals. */
      dmPayOpen() { const P = this.dmPay; if (P.q.trim().length >= 2 && !P.data) this.dmPaySearch(); },
      dmPaySoon() { const P = this.dmPay; clearTimeout(P.timer); P.timer = setTimeout(() => this.dmPaySearch(), 400); },
      async dmPaySearch() {
        const P = this.dmPay, q = String(P.q || '').trim(); clearTimeout(P.timer);
        if (q.length < 2) { P.data = null; P.error = q ? 'Type at least 2 letters of the payee’s name.' : ''; return; }
        P.busy = true; P.error = '';
        try { const d = await get('dmts/insights.php', {action:'payee', q, period:P.period, exact:P.exact ? 1 : 0}); if (this.dmPay.q.trim() === q) P.data = d; }
        catch (e) { P.data = null; P.error = e.message; }
        finally { P.busy = false; }
      },
      /** Analytics and Reports (dmts/api.php analytics / report). Same tabs as the desktop: reports for administrators, Created for everyone. */
      dmRepTabs(kind) { const A = this.dmApi || {};
        if (kind === 'analytics') return Object.entries(A.analytics || {});
        if (kind === 'reports') return Object.entries(A.admin ? DM_REPORTS : {created:DM_REPORTS.created});
        return []; },
      dmRepLabel() { const t = this.dmRepTabs(this.dmRep.kind).find(x => x[0] === this.dmRep.tab); return t ? t[1] : ''; },
      dmRepDated() { return this.dmRep.kind === 'analytics' ? ['visits', 'followups', 'completed'].includes(this.dmRep.tab) : this.dmRep.tab === 'created'; },
      async dmRepOpen(kind, tab) {
        const R = this.dmRep; if (!this.dmApi) await this.dmApiLoad();
        const list = this.dmRepTabs(kind); if (!list.length) { R.kind = kind; R.error = 'Nothing to show here for your account.'; R.data = null; return; }
        const t = list.some(x => x[0] === tab) ? tab : list[0][0];
        if (!R.from || !R.to) { const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
          R.to = iso(new Date()); R.from = iso(new Date(Date.now() - 29 * 86400000)); }
        Object.assign(R, {kind, tab:t, data:null, error:''});
        await this.dmRepLoad();
      },
      async dmRepLoad() {
        const R = this.dmRep, kind = R.kind, tab = R.tab; if (!tab) return;
        R.busy = true; R.error = '';
        try {
          const dates = this.dmRepDated() ? {from:R.from, to:R.to} : {};
          const d = kind === 'analytics' ? await get('dmts/api.php', {action:'analytics', tab, ...dates}) : await get('dmts/api.php', {action:'report', kind:tab, ...dates});
          if (this.dmRep.kind === kind && this.dmRep.tab === tab) this.dmRep.data = d;
        } catch (e) { if (this.dmRep.tab === tab) this.dmRep.error = e.message; }
        finally { this.dmRep.busy = false; }
      },
      /** Columns → rows as {t, m, link} (the first column is the title; a "code" column links to the document). */
      dmRepItems(cols, rows) {
        if (!cols || !cols.length) return [];
        return (rows || []).map(r => ({t:String(r[cols[0][0]] ?? '—') || '—', link:cols[0][0] === 'code' ? String(r.code || '') : '', m:cols.slice(1).map(c => [c[1], r[c[0]] === null || r[c[0]] === undefined || r[c[0]] === '' ? '—' : r[c[0]]])}));
      },
      /** Administration (DMTS administrators only; the server checks again). */
      async dmAdmOpen(tab) {
        const A = this.dmAdm; if (!this.dmApi) await this.dmApiLoad();
        if (!(this.dmApi && this.dmApi.admin)) { A.tab = tab; A.error = 'Only DMTS administrators can open this.'; return; }
        const t = ['dashboard', 'users', 'offices', 'audit', 'indexes'].includes(tab) ? tab : 'dashboard';
        Object.assign(A, {tab:t, error:'', rows:[], total:0, more:false, page:1});
        await this.dmAdmLoad(1);
      },
      async dmAdmLoad(page = 1) {
        const A = this.dmAdm, t = A.tab; A.busy = true; A.error = ''; A.page = page;
        try {
          let d = null;
          if (t === 'dashboard') d = {stats: await get('dmts/api.php', {action:'admin_stats'})};
          else if (t === 'users') d = await get('dmts/api.php', {action:'admin_users', q:A.q, filter:A.filter, page});
          else if (t === 'offices') d = {offices: await get('dmts/api.php', {action:'admin_offices'})};
          else if (t === 'audit') d = await get('dmts/api.php', {action:'admin_audit', kind:A.kind, q:A.q, page});
          else if (t === 'indexes') d = {idx: await get('dmts/api.php', {action:'admin_indexes'})};
          if (!d || A.tab !== t) return;
          if (d.stats) A.stats = d.stats; if (d.offices) A.offices = d.offices; if (d.idx) A.idx = d.idx;
          if (d.rows) { A.rows = page === 1 ? d.rows : A.rows.concat(d.rows); A.total = d.total; A.more = d.more; }
        } catch (e) { if (A.tab === t) A.error = e.message; }
        finally { A.busy = false; }
      },
      dmAdmStatList() { const s = this.dmAdm.stats || {};
        return [['Active users', s.users_active], ['Administrators', s.admins], ['Created today', s.created_today], ['Created this month', s.created_month], ['In transit', s.in_transit], ['Floating', s.floating], ['Completed this month', s.completed_month]]; },
      /** Save office, department, position and roles (the same fields as the desktop; the change is logged by the server). */
      dmAdmEdit(u) {
        const O = this.dmAdm.offices || {main:[], sub:[]}, opts = {};
        for (const o of O.main) opts[o.ab] = o.ab + ' — ' + o.name;
        if (u.office && !opts[u.office]) opts[u.office] = u.office;
        this.openSheet({title:'DMTS user · ' + u.name, fields:[
            {k:'office', label:'Office', type:'select', options:opts, req:true}, {k:'department', label:'Department', type:'text'}, {k:'position', label:'Position', type:'text'},
            {k:'admin', label:'DMTS administrator', type:'check'}, {k:'active', label:'Active (can sign in to DMTS)', type:'check'}],
          values:{office:u.office, department:u.department, position:u.position, admin:!!u.admin, active:!!u.active},
          review:v => [['User', u.name + ' · ' + u.username], ['Office', opts[v.office] || v.office || '—'], ['Department', v.department || '—'], ['Position', v.position || '—'],
            ['Administrator', v.admin ? 'Yes' : 'No'], ['Active', v.active ? 'Yes' : 'No'], ['Note', 'Sign-in uses HRMIS, so there is no password here. The change is recorded in DMTS’s audit log.']],
          run:v => call('dmts/api.php', {method:'POST', body:{action:'admin_user_save', id:u.id, office:v.office, department:v.department, position:v.position, admin:!!v.admin, active:!!v.active}}),
          after:() => this.dmAdmLoad(1), verify:() => this.dmAdmLoad(1)});
      },
      /** Slips: the codes typed here, plus the documents of my office that are ready for release. Printing is the DMTS slip page. */
      dmSlipCodes() { return [...new Set(String(this.dmSlip.text || '').split(/[\s,]+/).map(x => this.dmCode(x)).filter(x => x))].slice(0, 50); },
      dmSlipUrl() { const c = this.dmSlipCodes(); return c.length ? 'dmts/slip.php?codes=' + encodeURIComponent(c.join(',')) : ''; },
      async dmSlipAdd() {
        const S = this.dmSlip; S.busy = true; S.error = '';
        try { const d = await get('dmts/api.php', {action:'list', area:'my', tab:'for_release', pageSize:50}); const have = new Set(this.dmSlipCodes());
          const add = (d.rows || []).map(r => r.code).filter(c => !have.has(c));
          S.text = (S.text.trim() ? S.text.trim() + '\n' : '') + add.join('\n'); if (!add.length) this.toast('No more documents ready for release.'); }
        catch (e) { S.error = e.message; } finally { S.busy = false; }
      },
      /** New document (dmts/api.php create, after the files are uploaded). Success is shown only when the server answers. */
      dmNewInit(kind) { return {kind:kind || 'pr', f:{amount:'', purpose:'', travel_from_date:'', travel_to_date:'', reason_for_travel:'', reason_other:'', title_activity:'', from_citymun_desc:'', to_citymun_desc:'', fundId:'', payee:'', payee_id:'', document_type:'', document_number:'', document_title:'', requested_action:'', deadline_date:'', contact_person:'', contact_number:'', description:'', remarks:''}, files:{}, hits:[], busy:false, error:'', created:''}; },
      dmNewOpen() { if (!this.dmn) this.dmn = this.dmNewInit('pr'); if (!this.dmApi) this.dmApiLoad(); },
      dmNewFiles(kind) { return kind === 'pr' ? [['ppmp', 'PPMP'], ['market_scoping', 'Market scoping'], ['pr', 'Purchase Request (file)']] : kind === 'travel' ? [['itinerary', 'Itinerary'], ['travel_order', 'Travel order']] : []; },
      dmNewPick(key, ev) { const N = this.dmn, f = ev.target.files[0]; ev.target.value = ''; if (!f) return;
        if (f.size > ((this.dmApi && this.dmApi.fileMax) || 5242880)) { N.error = f.name + ' is larger than 5 MB (DMTS limit).'; return; }
        if (!['application/pdf', 'image/jpeg', 'image/png'].includes(f.type)) { N.error = f.name + ' must be a PDF, JPG or PNG file.'; return; }
        N.error = ''; N.files = {...N.files, [key]:f}; },
      dmNewPayeeSoon() { const N = this.dmn; N.f.payee_id = ''; clearTimeout(this._dmnT); const q = String(N.f.payee || '').trim(); if (q.length < 2) { N.hits = []; return; }
        this._dmnT = setTimeout(async () => { try { const h = await get('dmts/api.php', {action:'payees', q}); if (this.dmn === N) N.hits = h || []; } catch (e) { N.hits = []; } }, 250); },
      dmNewPickPayee(h) { const N = this.dmn; N.f.payee = h.name; N.f.payee_id = String(h.id || ''); N.hits = []; },
      dmNewCheck() {
        const N = this.dmn, f = N.f, k = N.kind;
        if (k === 'pr') { for (const x of this.dmNewFiles('pr')) if (!N.files[x[0]]) return 'Attach all three files: PPMP, market scoping and the Purchase Request.'; return ''; }
        if (k === 'travel') {
          if (!f.travel_from_date || !f.travel_to_date) return 'Enter the travel dates.';
          if (f.travel_from_date > f.travel_to_date) return 'The travel from date must be before the travel to date.';
          if (!f.reason_for_travel) return 'Choose the reason for travel.';
          if (f.reason_for_travel === 'Other' && !String(f.reason_other).trim()) return 'Type the other reason for travel.';
          if (!String(f.title_activity).trim()) return 'Type the title of the conference, meeting or activity.';
          if (!String(f.amount).trim()) return 'Enter the amount.';
          if (!String(f.payee).trim()) return 'Enter the payee.';
          return '';
        }
        if (!String(f.document_type).trim()) return 'Enter the document type.';
        if (!String(f.document_title).trim()) return 'Enter the title.';
        return '';
      },
      dmNewReview() {
        const N = this.dmn; N.error = ''; const m = this.dmNewCheck(); if (m) { N.error = m; return; }
        const k = N.kind, f = N.f, names = this.dmNewFiles(k).map(x => N.files[x[0]] ? x[1] + ': ' + N.files[x[0]].name : '').filter(Boolean);
        const title = {pr:'Purchase Request', travel:'Travel reimbursement', other:'document'}[k];
        this.openSheet({title:'Create ' + title,
          review:() => k === 'travel'
            ? [['Type', 'Travel reimbursement'], ['Dates', f.travel_from_date + ' to ' + f.travel_to_date], ['Reason', f.reason_for_travel === 'Other' ? f.reason_other : f.reason_for_travel], ['Activity', f.title_activity],
              ['Payee', f.payee], ['Amount', pesos(+f.amount || 0)], ['Files', names.join(', ') || 'None'], ['Created in', (this.dmApi && this.dmApi.display) || '—']]
            : k === 'pr'
              ? [['Type', 'Purchase Request'], ['Amount', f.amount ? pesos(+f.amount || 0) : '—'], ['Purpose', f.purpose || '—'], ['Files', names.join(', ')], ['Created in', (this.dmApi && this.dmApi.display) || '—']]
              : [['Type', f.document_type], ['Title', f.document_title], ['Number', f.document_number || '—'], ['Created in', (this.dmApi && this.dmApi.display) || '—']],
          run:() => this.dmNewRun(), after:out => this.dmNewDone(out), verify:() => this.loadDm(true)});
      },
      async dmNewRun() {
        const N = this.dmn, k = N.kind, f = N.f, F = this.dmApi || {}, ids = {};
        for (const x of this.dmNewFiles(k)) { const file = N.files[x[0]]; if (!file) continue;
          ids[x[0]] = (await call('dmts/api.php', {method:'POST', params:{action:'upload', name:file.name}, raw:file, timeout:120000})).data.uploadId; }
        const body = {action:'create', kind:k, ...f, files:ids};
        if (k === 'travel') { const o = (F.funds || []).find(x => String(x.id) === String(f.fundId));
          Object.assign(body, {source_of_fund_office_id:o ? o.id : '', source_of_fund_office_name:o ? o.name : '', source_of_fund_office_ab:o ? o.ab : '', source_of_fund_office_code:o ? o.code : ''}); }
        return call('dmts/api.php', {method:'POST', body, timeout:120000});
      },
      dmNewDone(out) { const k = this.dmn ? this.dmn.kind : 'pr'; this.dmn = {...this.dmNewInit(k), created:String((out.data && out.data.code) || '')}; this.loadDm(true); },
      /** Follow-up to the current receiver (dmts/api.php followup_target, then followup). */
      dmCanFollow(D) { return !!D && !D.done && !D.here && !!(D.can && D.can.followup) && ['IN_OFFICE', 'RECEIVED', 'CREATED'].includes(String(D.status || '').toUpperCase()); },
      /* v3.36: transfers. Holder: Transfer… from Created / Received. Co-worker: Accept this document in Incoming. Sender: Cancel while pending. */
      dmCanTransferRow(r) { const L = this.dml, me = this.dm.me; return !r.transfer && !r.completed && ['IN_OFFICE', 'RECEIVED', 'CREATED'].includes(r.status) && !!me && r.office === me.display && ((L.area === 'act' && L.tab === 'pending') || (L.area === 'my' && L.tab === 'created')); },
      dmRowActions(r) {
        const L = this.dml, t = r.transfer;
        if (t && L.area === 'act' && L.tab === 'incoming' && t.status === 'PENDING') return [{label:'Accept this document', run:x => this.dmAccept(x)}];
        if (t && L.tab === 'transferred' && t.status === 'PENDING') return [{label:'Cancel transfer', run:x => this.dmCancelTransfer(x)}];
        if (this.dmCanTransferRow(r)) return [{label:'Transfer…', run:x => this.dmTransferSheet(x)}];
        return []; },
      dmPickMatches(f) { const q = String(this.sheet.values[f.k + '_q'] || '').trim().toLowerCase(); return Object.entries(f.options || {}).filter(([v, l]) => !q || String(l).toLowerCase().includes(q)).slice(0, 50); },
      async dmTransferSheet(r) {
        let people; try { people = await get('dmts/api.php', {action:'coworkers'}); } catch (e) { this.toast(e.message); return; }
        const opts = {}; for (const p of (people || [])) opts[p.id] = p.name;
        if (!Object.keys(opts).length) { this.toast('No co-workers in your department to transfer to.'); return; }
        this.openSheet({title:'Transfer ' + r.code, fields:[{k:'toId', label:'Transfer to (a co-worker in our department)', type:'search', options:opts, req:true}], values:{toId:'', toId_q:''},
          review:v => [['Document', r.code], ['To', opts[v.toId] || '—'], ['Note', 'It stays with you until they accept it.']],
          run:v => call('dmts/api.php', {method:'POST', body:{action:'transfer', code:r.code, toId:v.toId}}),
          after:() => this.dmAfter(), verify:() => this.dmAfter()});
      },
      async dmAccept(r) { try { const d = await call('dmts/api.php', {method:'POST', body:{action:'transfer_accept', id:r.transfer.id}}); this.toast(d.message || 'Accepted.'); } catch (e) { this.toast(e.message); } this.dmAfter(); },
      async dmCancelTransfer(r) { try { const d = await call('dmts/api.php', {method:'POST', body:{action:'transfer_cancel', id:r.transfer.id}}); this.toast(d.message || 'Cancelled.'); } catch (e) { this.toast(e.message); } this.dmAfter(); },
      async dmFollowUp(code) {
        let T; try { T = await get('dmts/api.php', {action:'followup_target', code}); } catch (e) { this.toast(e.message); return; }
        const days = +T.agingDays || 0;
        this.openSheet({title:'Follow up ' + code, fields:[{k:'message', label:'Message (optional; DMTS adds the reminder text)', type:'textarea'}], values:{message:''},
          review:v => [['Document', code], ['To', T.holder + ' · ' + T.holderOffice], ['Held', days + ' day' + (days === 1 ? '' : 's') + ' since receipt'], ['Message', v.message || '—']],
          run:v => call('dmts/api.php', {method:'POST', body:{action:'followup', code, receiptId:T.receiptId, message:v.message || ''}}),
          after:() => this.dmAfter(), verify:() => this.dmAfter()});
      },
      dmTabNames(area) {
        const base = DM_TABS[area] || {}, A = this.dmApi;
        const srv = A && ({queue:A.queueTabs, handled:A.handledTabs, my:A.myTabs, office:A.states})[area];
        if (!srv) return base;
        const out = {}; for (const k of Object.keys(base)) if (k in srv) out[k] = srv[k];
        for (const k of Object.keys(srv)) if (!(k in out)) out[k] = srv[k];
        return out;
      },
      async dmApiLoad() { try { this.dmApi = await get('dmts/api.php', {action:'init'}); } catch (e) { /* the phone keeps its own names */ } },
      dmGoTab(t) { this.dmSetFilter(t); },
      dmTone(k) { if (this.dml.area === 'act' && DM_ACT_TONE[k]) return DM_ACT_TONE[k]; return DM_TONE[k] || ''; },
      dmBadge(k) { const tc = this.dml.tabCounts || {}; return Object.prototype.hasOwnProperty.call(tc, k) ? tc[k] : null; },
      dmSetFilter(f) { this.dml.filter = f; this.openDmList(this.dml.queue, 1); },
      dmFilterOn(k) { const f = String(this.dml.filter); return f === k || (k === 'released' && f.startsWith('released')); },
      dmDefaultFilter(area, tab) { return (area === 'queue' || area === 'act') && tab === 'released' ? 'pending' : ''; },
      utcStamp(v) { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return ''; const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]));
        const h = d.getHours(), t = (h % 12 || 12) + ':' + String(d.getMinutes()).padStart(2, '0') + (h < 12 ? ' AM' : ' PM');
        return d.toDateString() === new Date().toDateString() ? t : d.toLocaleDateString('en-PH', {month:'short', day:'numeric'}) + ' · ' + t; },
      dmInitials(n) { return String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
      async loadPhoneChats(page) {
        const M = this.dmm; M.busy = true;
        try { const d = await get('dmts/api.php', {action:'conversations', page, q:M.q}); M.rows = page === 1 ? d.rows : M.rows.concat(d.rows); M.page = d.page; M.more = d.more; this.dmc = {...this.dmc, unread:d.unread}; }
        catch (e) { this.fail(e, M); } finally { M.busy = false; }
      },
      async openPhoneThread(id) {
        const M = this.dmm; M.id = id; M.msgs = []; M.loading = true; M.text = '';
        const c = M.rows.find(x => x.id === id); M.cur = c || {name:'', office:'', code:''};
        try { const d = await get('dmts/api.php', {action:'messages', id}); if (M.id !== id) return; M.msgs = d.rows;
          if (!c && d.rows.length) { const o = d.rows.find(m => !m.mine); M.cur = {name:o ? o.from : '', office:o ? o.office : '', code:''}; }
          if (c) c.unread = 0; nextTick(() => { const b = this.$refs.dmBubbles; if (b) b.scrollTop = b.scrollHeight; }); get('dmts/api.php', {action:'unread'}).then(u => { this.dmc = {...this.dmc, unread:u.unread}; }).catch(() => {}); }
        catch (e) { this.toast(e.message); } finally { M.loading = false; }
      },
      async pollPhoneThread() {
        const M = this.dmm; if (!M.id || this.route.name !== 'dmsgt') return;
        const last = M.msgs.length ? M.msgs[M.msgs.length - 1].id : 0;
        try { const d = await get('dmts/api.php', {action:'messages', id:M.id, after:last}); const add = d.rows.filter(m => !M.msgs.some(x => x.id === m.id));
          if (add.length) { M.msgs = M.msgs.concat(add); nextTick(() => { const b = this.$refs.dmBubbles; if (b) b.scrollTop = b.scrollHeight; }); } } catch (e) {}
      },
      async sendPhoneMessage() {
        const M = this.dmm, text = M.text.trim(); if (!text || M.sending) return; M.sending = true;
        try { await call('dmts/api.php', {method:'POST', body:{action:'message_send', id:M.id, text}}); M.text = ''; await this.pollPhoneThread(); }
        catch (e) { this.toast(e.message); } finally { M.sending = false; }
      },
      dmPeopleSoon() { const M = this.dmm; clearTimeout(this._dmpT); const q = M.pq.trim(); if (q.length < 2) { M.people = []; return; }
        this._dmpT = setTimeout(async () => { try { M.people = await get('dmts/api.php', {action:'people', q}); } catch (e) { M.people = []; } }, 250); },
      async startPhoneConversation() {
        const M = this.dmm; if (!M.to || !M.first.trim() || M.sending) return; M.sending = true;
        try { const r = await call('dmts/api.php', {method:'POST', body:{action:'conversation_start', to:M.to.id, code:M.code.trim(), text:M.first}}); M.code = ''; M.first = '';
          await this.loadPhoneChats(1); this.go('dmsg/' + r.data.id); }
        catch (e) { this.toast(e.message); } finally { M.sending = false; }
      },
      dmChatSearch() { clearTimeout(this._dmqT); this._dmqT = setTimeout(() => this.loadPhoneChats(1), 350); },
      dmMessageAbout(code) { this.dmm.code = code || ''; this.go('dmsg/new'); },
      dmPickAll() { const L = this.dml; L.picked = L.picked.length ? [] : L.rows.slice(0, 50).map(r => r.code); },
      /* QR / barcode scanning with the phone camera (Android: built-in detector; iPhone: bundled jsQR; needs HTTPS). Frames are read in memory only. */
      async startScan() {
        if (!this.scanSupported) { this.toast('This phone cannot scan inside OG. Type the tracking number instead.'); return; }
        this.scan = {on:true, error:'', note:'Point the camera at the QR code or barcode of the tracking slip.'};
        await nextTick();
        try {
          const stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}, audio:false});
          if (!this.scan.on) { stream.getTracks().forEach(t => t.stop()); return; }
          this._stream = stream;
          const v = this.$refs.scanVideo; v.srcObject = stream; await v.play();
          let detect;
          if ('BarcodeDetector' in window) {
            const ok = await BarcodeDetector.getSupportedFormats(), want = ['qr_code', 'code_128', 'code_39', 'ean_13'].filter(f => ok.includes(f));
            const det = new BarcodeDetector(want.length ? {formats:want} : undefined);
            detect = async () => { const f = await det.detect(v); return f && f.length ? f[0].rawValue : ''; };
          } else {
            // iPhone / iPad: no built-in detector — decode QR frames with the bundled jsQR (frames stay in memory)
            const jsQR = await loadJsQR(); if (!jsQR) throw Error('jsqr');
            const c = document.createElement('canvas'), g = c.getContext('2d', {willReadFrequently:true});
            detect = async () => {
              if (!v.videoWidth) return '';
              const w = Math.min(640, v.videoWidth), h = Math.round(v.videoHeight * w / v.videoWidth); c.width = w; c.height = h;
              g.drawImage(v, 0, 0, w, h); const img = g.getImageData(0, 0, w, h);
              const r = jsQR(img.data, w, h, {inversionAttempts:'dontInvert'}); return r ? r.data : '';
            };
            this.scan.note = 'Point the camera at the QR code of the tracking slip.';
          }
          const loop = async () => {
            if (!this.scan.on) return;
            try {
              const raw = await detect();
              const code = raw ? this.dmCode(raw) : '';
              if (code) { this.stopScan(); try { navigator.vibrate && navigator.vibrate(60); } catch (e) {} this.dmScanned(code); return; }
            } catch (e) {}
            this._scanT = setTimeout(loop, 250);
          };
          loop();
        } catch (e) {
          this.scan.error = e && e.name === 'NotAllowedError' ? 'The camera was not allowed. Allow the camera for PGR-WORKSPACE in the phone settings, or type the number.'
            : location.protocol !== 'https:' ? 'The camera works only when OG is opened over HTTPS. Type the number instead.' : 'The camera could not be opened. Type the number instead.';
        }
      },
      stopScan() { clearTimeout(this._scanT); if (this._stream) { this._stream.getTracks().forEach(t => t.stop()); this._stream = null; } if (this.scan.on) this.scan.on = false; },

      /* ---------------- Donations: the desktop's record tools on the phone */
      async arTrackRefresh() {
        const T = this.arTrack, id = this.rec.id; if (T.busy) return; T.busy = true; T.error = '';
        try {
          const d = await get(API.ar, {action:'dmts_track', id});
          if (this.rec.id !== id || !this.rec.data) return;
          this.rec.data.dmts = {...(this.rec.data.dmts || {}), enabled:true, live:d.live, trackUrl:d.trackUrl};
          if (d.request) Object.assign(this.rec.data.request, {DmtsOffice:d.request.DmtsOffice, DmtsStatus:d.request.DmtsStatus, DmtsCheque:d.request.DmtsCheque});
          if (d.live && d.live.autoReleased) { this.toast('PTO released the cheque — the voucher is now marked released.'); this.reloadRecord(); }
        } catch (e) { this.fail(e, T); } finally { T.busy = false; }
      },
      arIssueCode() {
        const r = this.R.request;
        this.openSheet({title:'Issue DMTS tracking code', review:() => [['Request', r.ReferenceNo + ' · ' + r.Applicant], ['Creates', 'One DMTS tracking code (OG-DNT-…) for this request, at your DMTS office.']],
          run:() => call(API.ar, {method:'POST', body:{action:'dmts_link', command:uuid(), id:r.Id}})});
      },
      arTrackingNo() {
        const r = this.R.request;
        this.openSheet({title:'Tracking no.', fields:[{k:'no', label:'Tracking no. (from the letter or another office)', type:'text'}], values:{no:r.ExternalTrackingNo || ''},
          review:v => [['Request', r.ReferenceNo], ['Tracking no.', v.no.trim() || '— (removed)']],
          run:(v, command) => call(API.ar, {method:'POST', body:{action:'tracking', command, id:r.Id, version:r.VersionNo, trackingNo:v.no.trim()}})});
      },
      arUpload() {
        const r = this.R.request, I = this.arInit || {};
        this.openSheet({title:'Add a file', fields:[{k:'category', label:'What is this file?', type:'select', options:{support:'Supporting document', signed_copy:'Signed form (scanned)', letter:'Request letter', other:'Other'}, req:true},
            {k:'file', label:'File (PDF, JPG or PNG, up to ' + Math.round((I.maxFileBytes || 15728640) / 1048576) + ' MB) — take a photo or choose a file', type:'file', accept:'application/pdf,image/jpeg,image/png', req:true}],
          values:{category:'support', file:null},
          review:v => [['Request', r.ReferenceNo + ' · ' + r.Applicant], ['File', v.file ? v.file.name + ' · ' + this.size(v.file.size) : ''], ['Kind', {support:'Supporting document', signed_copy:'Signed form (scanned)', letter:'Request letter', other:'Other'}[v.category]]],
          run:async (v, command) => {
            const uploadId = await uploadParts(API.ar, v.file, {chunk:I.chunkBytes || 1536 * 1024, max:I.maxFileBytes || 15728640, types:['application/pdf', 'image/jpeg', 'image/png'], onPct:p => { if (this.sheet) this.sheet.pct = p; }});
            return call(API.ar, {method:'POST', body:{action:'upload', command, id:r.Id, category:v.category, uploadId}});
          }});
      },
      arIssueVoucher() {
        const r = this.R.request, issued = this.activeVouchers.reduce((t, v) => t + Number(v.AmountCents), 0), left = Math.max(0, Number(r.ApprovedCents) - issued), kind = r.AssistanceType === 'in_kind';
        this.openSheet({title:'Issue voucher', fields:[
            {k:'amount', label:'Amount (₱) — ' + peso(left) + ' left of the approved amount', type:'money', req:true},
            {k:'issuedOn', label:'Date issued', type:'date', max:today(), req:true},
            {k:'payee', label:'Payee', type:'text', req:!kind, show:() => !kind},
            {k:'voucherNo', label:'DV no. (optional — can be added later)', type:'text'},
            {k:'notes', label:'Notes (optional)', type:'textarea'}],
          values:{amount:(left / 100).toFixed(2), issuedOn:today(), payee:kind ? '' : (r.Payee || r.Applicant), voucherNo:'', notes:''},
          check:v => centsFromInput(v.amount) > left ? 'That is more than the ' + peso(left) + ' left of the approved amount.' : '',
          review:v => [['Request', r.ReferenceNo + ' · ' + r.Applicant], ['Amount', peso(centsFromInput(v.amount))], ['Date issued', day(v.issuedOn)], ...(kind ? [] : [['Payee', v.payee]]), ...(v.voucherNo ? [['DV no.', v.voucherNo]] : []),
            ['Budget', 'Deducted from the ' + (v.issuedOn || '').slice(0, 4) + ' budget'], ...(this.arDmtsOn && !r.DmtsTrackingNo ? [['DMTS', 'A tracking code is created automatically']] : [])],
          run:(v, command) => call(API.ar, {method:'POST', body:{action:'issue_voucher', command, id:r.Id, version:r.VersionNo, amount:v.amount, issuedOn:v.issuedOn, payee:kind ? '' : v.payee, voucherNo:v.voucherNo, notes:v.notes}}),
          after:out => {
            const dm = out.data && out.data.dmts;
            if (this.sheet && dm && dm.state === 'ok') this.sheet.message += dm.existing ? ' Noted in DMTS ' + dm.code + '.' : ' Tracking code ' + dm.code + ' created in DMTS.';
            if (this.sheet && dm && dm.state === 'failed') this.sheet.message += ' The DMTS tracking code was not created: ' + dm.message;
            return this.reloadRecord();
          }});
      },
      arEditVoucher(v) {
        this.openSheet({title:'Voucher details', fields:[{k:'voucherNo', label:'DV no.', type:'text'}, {k:'notes', label:'Notes', type:'textarea'}], values:{voucherNo:v.VoucherNo || '', notes:v.Notes || ''},
          review:x => [['Voucher', peso(v.AmountCents) + ' · issued ' + day(v.IssuedOn)], ['DV no.', x.voucherNo || '—'], ['Notes', x.notes || '—']],
          run:(x, command) => call(API.ar, {method:'POST', body:{action:'update_voucher', command, voucherId:v.Id, voucherNo:x.voucherNo, notes:x.notes}})});
      },
      arCancelVoucher(v) {
        this.openSheet({title:'Cancel voucher', danger:true, fields:[{k:'reason', label:'Reason (e.g., not processed, wrong amount)', type:'textarea', req:true}], values:{reason:''},
          review:x => [['Voucher', (v.VoucherNo || 'No DV no.') + ' · ' + peso(v.AmountCents)], ['Then', peso(v.AmountCents) + ' goes back to the budget.'], ['Reason', x.reason]],
          run:(x, command) => call(API.ar, {method:'POST', body:{action:'cancel_voucher', command, voucherId:v.Id, reason:x.reason}})});
      },
      arPrintOpen() {
        const P = this.printPick; if (!P.docs.length) { this.toast('Choose at least one form.'); return; }
        const q = new URLSearchParams({id:this.R.request.Id, docs:P.docs.join(',')}); if (P.voucher) q.set('voucher', P.voucher);
        this.openPage(P.docs.length === 1 ? (this.arInit?.documents?.[P.docs[0]] || 'Form') : P.docs.length + ' forms', 'assistance/print.php?' + q);
      },
      /** The forms the desktop ticks by default for this kind of request. */
      arPrintDefaults() {
        const r = this.rec.module === 'ar' && this.rec.data && this.rec.data.request, I = this.arInit;
        if (r && I && I.defaultDocuments && !this.printPick.docs.length) this.printPick.docs = [...(I.defaultDocuments[r.AssistanceType] || [])];
      },
      arSlip() { this.openPage('Tracking slip · ' + this.R.request.DmtsTrackingNo, 'assistance/slip.php?id=' + this.R.request.Id); },
      dmOpenCode(code) { if (this.dmOk) this.go('dt/' + code); else if (this.R.dmts && this.R.dmts.trackUrl) window.open(this.R.dmts.trackUrl + encodeURIComponent(code), '_blank', 'noopener'); },

      /* ---------------- Facility Scheduler: activity type, files, emails, permit */
      fbActivity() {
        const P = this.R.request, acts = (this.fbInit && this.fbInit.activities) || {};
        this.openSheet({title:'Type of activity', fields:[{k:'activityType', label:'Type of activity', type:'select', options:acts, req:true}, {k:'note', label:'Note (optional)', type:'textarea'}],
          values:{activityType:P.ActivityType || '', note:''},
          review:v => [['Booking', (P.TrackingNo || '') + ' · ' + P.EventName], ['From', P.ActivityLabel || '—'], ['To', acts[v.activityType] || v.activityType], ...((this.fbInit?.govActivities || []).includes(v.activityType) !== (+P.IsGovernment === 1) ? [['Note', 'This changes whether a fee is charged (government functions are free).']] : [])],
          run:v => call(API.fb, {method:'POST', body:{action:'set_activity', id:P.Id, version:P.VersionNo, activityType:v.activityType, note:v.note}})});
      },
      fbAttach() {
        const P = this.R.request, I = this.fbInit || {};
        this.openSheet({title:'Add a file', fields:[{k:'file', label:'Letter / permit form scan (PDF, JPG or PNG, up to ' + Math.round((I.maxFileBytes || 10485760) / 1048576) + ' MB)', type:'file', accept:'application/pdf,image/jpeg,image/png', req:true}], values:{file:null},
          review:v => [['Booking', (P.TrackingNo || '') + ' · ' + P.EventName], ['File', v.file ? v.file.name + ' · ' + this.size(v.file.size) : '']],
          run:async v => { const uploadId = await uploadParts(API.fb, v.file, {chunk:I.chunkBytes || 1048576, max:I.maxFileBytes || 10485760, types:['application/pdf', 'image/jpeg', 'image/png'], onPct:p => { if (this.sheet) this.sheet.pct = p; }});
            return call(API.fb, {method:'POST', body:{action:'attach', id:P.Id, uploadId}}); }});
      },
      fbResend() {
        const P = this.R.request;
        this.openSheet({title:'Resend latest email', review:() => [['Booking', (P.TrackingNo || '') + ' · ' + P.EventName], ['To', P.Email]], run:() => call(API.fb, {method:'POST', body:{action:'resend', id:P.Id}})});
      },
      fbPermit() { const P = this.R.request; this.openPage((['awaiting_payment', 'paid'].includes(P.Status) ? 'Booking slip · ' : 'Permit · ') + P.TrackingNo, 'facilities/permit.php?id=' + P.Id); },

      /* ---------------- Job Orders: remarks */
      joSaveRemarks() {
        const R = this.R, text = this.joRemarks.trim();
        this.openSheet({title:'Save remarks', review:() => [['Job order', R.Number + ' · ' + R.FullName], ['Remarks', text || '— (cleared)']],
          run:() => call(API.jo, {method:'POST', body:{action:'order_remarks', id:R.Id, remarks:text}})});
      },

      /* ---------------- printable pages (forms, slips, permits): shown in place, printed with the phone's own print */
      openPage(title, url) { this.closeDoc(); this.doc = {title, state:'page', url, pages:0, error:'', zoom:1}; },
      docPrint() {
        const f = this.$refs.pageFrame;
        try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { this.toast('This phone cannot print from inside OG. Print it from the full workspace on a computer.'); }
      },
      docZoom(step) { const d = this.doc; if (!d) return; const Z = [1, 1.5, 2, 3]; const i = Math.max(0, Math.min(Z.length - 1, Z.indexOf(d.zoom) + step)); d.zoom = Z[i]; if (d.state === 'pdf') nextTick(pdfRezoom); },

      joWording(R) {
        return 'In the exigency and to the best interest of public service, ' + R.FullName + ' is hereby hired as ' + R.Position + ' on a Job Order status and is directed to report to the '
          + ((R.OfficeName || R.OfficeCode || '…') + (R.Station ? ' - ' + R.Station : '')) + ' effective ' + day(R.EffectiveFrom) + ' to ' + day(R.EffectiveTo) + ', charged to the ' + (R.FundName || R.FundOffice || '…') + ' funds.';
      },
    },
    watch: {
      'alerts.unread'() { this.pfBadge(); },   // v3.29: app icon badge = unread alerts + unread chats
      'mx.unread'() { this.pfBadge(); },
    },
    mounted() {
      document.documentElement.classList.toggle('m-big', this.textBig);
      // A fixed-fit app screen: no pinch or double-tap zoom (iPhone ignores the viewport setting, so stop its gestures too).
      // Documents have their own zoom buttons; "Larger text" in Me makes all text bigger.
      ['gesturestart', 'gesturechange', 'gestureend'].forEach(t => document.addEventListener(t, e => e.preventDefault(), {passive:false}));
      document.addEventListener('touchmove', e => { if (e.touches && e.touches.length > 1) e.preventDefault(); }, {passive:false});
      window.addEventListener('hashchange', () => { if (this.boot === 'ready') this.enter(this.parse(location.hash)); });
      window.addEventListener('online', () => { this.online = true; });
      window.addEventListener('offline', () => { this.online = false; });
      if (window.OGInstall) { const sync = s => { this.install = {visible:s.visible, canPrompt:s.canPrompt, installedHint:s.installedHint}; this.standalone = s.standalone; }; sync(OGInstall.state()); OGInstall.onChange(sync); }
      // the on-screen keyboard: keep the action sheet inside the visible area and the focused field in view
      const vv = window.visualViewport;
      if (vv) { const fit = () => document.documentElement.style.setProperty('--vvh', vv.height + 'px'); vv.addEventListener('resize', fit); fit(); }
      document.addEventListener('focusin', e => { if (e.target.matches && e.target.matches('.m-sheet input, .m-sheet textarea, .m-sheet select, .m-form-page input, .m-form-page textarea, .m-form-page select')) setTimeout(() => e.target.scrollIntoView({block:'center', behavior:'smooth'}), 300); });
      document.addEventListener('visibilitychange', () => {
        if (document.hidden) { this.curtain = true; return; }             // cover the screen in the app switcher
        this.curtain = false;
        if (this.boot === 'ready') { if (this.route.name === 'work') this.loadWork(); else this.loadUnread(); this.pfCheckVersion(); }
      });
      window.addEventListener('pagehide', () => { this.curtain = true; });
      window.addEventListener('pageshow', () => { this.curtain = false; });
      setInterval(() => { if (this.boot === 'ready' && !document.hidden) this.pfCheckVersion(true); }, 600000);   // v3.29: new-version banner (every 10 min)
      setInterval(() => { if (this.boot === 'ready' && !document.hidden) this.loadUnread(true); }, 60000);   // Alerts count while open (also without push)
      // v3.29: the Projects counts (Updates tab, red numbers, home tile) refresh while the app is open; Projects is retried if it did not load
      setInterval(() => { if (this.boot === 'ready' && !document.hidden) { if (this.tk.state === 'ok') this.tkRefresh(); else this.loadTk(); } }, 60000);
      document.addEventListener('visibilitychange', () => { if (!document.hidden && this.boot === 'ready') { if (this.tk.state === 'ok') this.tkRefresh(); else this.loadTk(); } });
      if ('serviceWorker' in navigator) navigator.serviceWorker.addEventListener('message', e => {
        if (e.data && e.data.type === 'og-open' && e.data.url) { const h = String(e.data.url).split('#')[1]; if (h) this.go(h); }
        if (e.data && e.data.type === 'og-push') this.onPushWhileOpen(e.data);
      });
      window.OGPush?.register();
      if (!document.getElementById('og-sprite')) { const d = document.createElement('div'); d.id = 'og-sprite'; d.setAttribute('aria-hidden', 'true'); d.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden'; d.innerHTML = SPRITE; document.body.appendChild(d); }
      this.init();
    },
    template: `
<div class="m-app" :class="{'m-sheet-open':sheet||doc||info||modSheet||newSheet, 'h-is-home':route.name==='work'&&boot==='ready', 'x-mode':route.name==='mxc'&&boot==='ready'}">
  <!-- signed out / boot -->
  <div v-if="signedOut" class="m-boot-view"><img src="assets/icons/icon-192.png" alt=""><h1>PGR-WORKSPACE</h1><h2>You are signed out</h2><p>{{signedOutMsg||'Sign in again to continue. Nothing from OG is kept on this phone.'}}</p><button class="m-boot-btn" @click="signInAgain">Sign in</button></div>
  <div v-else-if="boot==='loading'" class="m-boot-view" role="status" aria-live="polite"><img src="assets/icons/icon-192.png" alt=""><h1>PGR-WORKSPACE</h1><div class="m-boot-spin" aria-hidden="true"></div><p>Opening your workspace…</p></div>
  <div v-else-if="boot==='error'" class="m-boot-view" role="alert"><img src="assets/icons/icon-192.png" alt=""><h1>PGR-WORKSPACE</h1>
    <p>{{bootOffline?'PGR-WORKSPACE cannot be reached. Check your Wi-Fi or mobile data, then try again.':bootError}}</p>
    <button class="m-boot-btn" @click="boot='loading';init()">Try again</button></div>

  <template v-else>
  <header class="m-top h-top" v-if="route.name==='work'">
    <img src="assets/icons/icon-192.png" alt="" class="h-seal">
    <h1>Hello, {{firstName}}!</h1>
    <button class="m-icon-btn h-bell" @click="go('alerts')" aria-label="Alerts"><svg viewBox="0 0 24 24"><path :d="icon('bell')"/></svg><span class="m-badge" v-if="alerts.unread">{{alerts.unread>99?'99+':alerts.unread}}</span></button>
    <button class="m-avatar" @click="go('me')" aria-label="Me">{{initials}}<img v-if="me&&me.user&&mxPhoto(me.user.id)" :src="mxPhoto(me.user.id)" alt="" @error="$event.target.remove()"></button>
  </header>
  <header class="m-top" v-else>
    <button v-if="!isRoot" class="m-icon-btn" @click="back" aria-label="Back"><svg viewBox="0 0 24 24"><path :d="icon('back')"/></svg></button>
    <img v-else src="assets/icons/icon-192.png" alt="" class="m-logo">
    <h1>{{title}}</h1>
    <button v-if="route.name==='rec'" class="m-icon-btn" @click="reloadRecord" :disabled="rec.busy" aria-label="Refresh"><svg viewBox="0 0 24 24" :class="{'m-rot':rec.busy}"><path :d="icon('refresh')"/></svg></button>
    <button class="m-avatar" @click="go('me')" aria-label="Me">{{initials}}<img v-if="me&&me.user&&mxPhoto(me.user.id)" :src="mxPhoto(me.user.id)" alt="" @error="$event.target.remove()"></button>
  </header>
  <div class="m-offline" v-if="!online" role="status">You are offline. OG needs a connection; nothing is saved on the phone.</div>
  <button class="pf-newver" v-if="pf.newVer" @click="pfRefresh" role="status">A new version is available — <b>Tap to refresh</b></button>

  <main class="m-main">
  <!-- ======================================================= MY WORK -->
  <div class="x-buzz-banner" v-if="mx.buzz" @click="go('chat/'+mx.buzz.conversation);mx.buzz=null" role="alert">🔔 <b>{{mx.buzz.from}}</b> buzzed {{mx.buzz.group?'the group':'you'}} — tap to open</div>
  <section v-if="route.name==='work'" class="h-home">
    <div class="m-err" v-if="work.error" role="alert">{{work.error}} <button class="m-link" @click="loadWork">Try again</button></div>
    <section class="h-welcome" aria-label="Welcome">
      <div class="h-k">{{greeting}} · {{todayLabel}}</div>
      <template v-if="work.none"><div class="h-big"><small>Welcome to PGR-WORKSPACE</small></div><p class="h-note">Your tasks, documents and requests appear here.</p></template>
      <template v-else-if="work.at&&!needTotal"><div class="h-big">All clear <small>· nothing needs you right now</small></div></template>
      <template v-else><div class="h-big"><span>{{work.at?needTotal:'…'}}</span> <small>{{needTotal===1?'item needs':'items need'}} you today</small></div></template>
      <div class="h-row"><div class="h-chips"><button class="h-chip" v-for="c in needChips" :key="c[0]" @click="home.filter=c[0];$refs.feed&&$refs.feed.scrollIntoView({behavior:'smooth'})">{{c[1]}} {{c[2]}}</button></div>
        <button class="h-cta" v-if="canCreate" @click="newSheet=true"><svg viewBox="0 0 24 24"><path :d="icon('plus')"/></svg>New</button></div>
    </section>
    <section class="bd bd-m" v-if="bd&&bd.available&&(bd.people.length||bd.me.celebrant)" aria-label="Birthdays today">
      <div class="bd-me" v-if="bd.me.celebrant"><strong>Happy Birthday, {{bd.me.first||firstName}}! 🎂</strong><span v-if="!bd.me.hidden">Everyone at the Governor’s Office greets you today.</span></div>
      <div class="bd-head" v-else><h2>Birthdays today 🎉</h2></div>
      <div class="bd-list" v-if="bd.people.length">
        <span class="bd-p" :class="{mine:p.me}" v-for="p in bd.people" :key="p.id||p.name">
          <span class="bd-av"><img v-if="p.photo" :src="'photo.php?u='+p.id+'&v='+p.photo" alt=""><template v-else>{{bdInit(p.name)}}</template></span>
          <span class="bd-t"><b>{{p.name}}</b><small v-if="p.dept">{{p.dept}}</small></span>
        </span>
      </div>
      <div class="bd-foot" v-if="bd.me.celebrant&&!bd.me.hidden"><button class="bd-link" @click="bdHide(true)">Hide my birthday greeting</button></div>
      <div class="bd-foot" v-else-if="bd.me.celebrant">Your birthday greeting is hidden, so nobody else sees your name. <button class="bd-link" @click="bdHide(false)">Show it again</button></div>
    </section>
    <nav class="h-services" aria-label="Services" v-if="homeGrid.length">
      <template v-for="it in homeGrid" :key="it.id"><button class="h-svc" @click="openSvc(it)"><span class="h-ic"><svg><use :href="'#'+it.icon"/></svg><span class="h-badge" v-if="it.badge">{{it.badge>99?'99+':it.badge}}</span><span class="h-desk" v-if="it.desk!==undefined" title="Opens the full workspace"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg></span></span><span class="h-lbl">{{it.label}}</span></button></template>
    </nav>
    <button class="h-viewall" v-if="svcGroups.length" @click="go('services')">View All Services</button>
    <!-- v3.59: the former Tracking Dashboard -->
    <section class="h-docs" v-if="dmOk" aria-label="Documents">
      <div class="h-feed-head"><h2>Documents <small>· {{dm.me.display}}</small></h2><button class="m-icon-btn" @click="loadDm(true)" aria-label="Refresh document counts"><svg viewBox="0 0 24 24"><path :d="icon('refresh')"/></svg></button></div>
      <div class="d-tiles">
        <button v-for="q in dmTiles" :key="q[0]" class="d-tile" :class="{hot:q[0]==='incoming'&&dm.me.counts.incoming}" @click="go('dmts/q/'+q[0])">
          <span class="h-ic"><svg><use :href="'#'+q[1]"/></svg></span><b>{{dm.me.counts[q[0]]}}</b><span>{{q[2]}}</span><small>{{q[3]}}</small></button>
      </div>
      <div class="dm-quick"><button class="m-btn" @click="go('dmts/track')">Track</button><button class="m-btn" v-if="scanSupported" @click="startScan">Scan</button><button class="m-btn" @click="go('dmnew')">New document</button></div>
    </section>
    <section class="h-feed" ref="feed" aria-label="Your feed">
      <div class="h-feed-head"><h2>Your feed</h2><button class="m-icon-btn" @click="loadWork" :disabled="work.busy" aria-label="Refresh"><svg viewBox="0 0 24 24" :class="{'m-rot':work.busy}"><path :d="icon('refresh')"/></svg></button></div>
      <p class="h-feed-sub">What needs you first, then what others did<span v-if="work.at"> · updated {{work.at.toLocaleTimeString([], {hour:'numeric', minute:'2-digit'})}}</span></p>
      <div class="h-pills" role="tablist"><button v-for="p in feedPills" :key="p[0]" role="tab" :aria-selected="home.filter===p[0]" :class="{on:home.filter===p[0]}" @click="home.filter=p[0]">{{p[1]}}</button></div>
      <div v-if="work.busy&&!work.at" class="m-skel"><i></i><i></i><i></i></div>
      <article v-for="it in feedItems" :key="it.key" class="h-post" :class="{mine:it.mine}">
        <div class="h-post-top" @click="it.group?feedGo(it):go(it.module+'/'+it.id)">
          <span class="h-mod" :class="'m-mod-'+it.module"><svg viewBox="0 0 24 24"><path :d="icon(modIcon(it.module))"/></svg></span>
          <span class="h-w"><span class="h-ti">{{it.title}} <em v-if="it.what">· {{it.what}}</em></span><span class="h-su" :class="{n:!it.mine}">{{[it.ref, it.sub].filter(Boolean).join(' · ')}}</span></span>
          <span class="h-amt" v-if="it.amt">{{it.amt}}</span>
        </div>
        <span class="m-steps h-steps" v-if="it.steps&&it.steps.length"><i v-for="(st,k) in it.steps" :key="k" :class="st.state"><b v-if="st.state==='next'">{{st.label}}</b></i></span>
        <div class="h-acts"><button class="m-btn" :class="it.mine?'primary':''" @click="feedGo(it)">{{it.primary.label}}</button><button class="m-btn" v-if="it.secondary" @click="feedGo(it,'secondary')">{{it.secondary.label}}</button></div>
      </article>
      <div class="m-empty" v-if="work.at&&!feedItems.length"><svg viewBox="0 0 24 24"><path :d="icon('check')"/></svg><strong>{{home.filter==='mine'?'Nothing needs you right now':'Nothing to show yet'}}</strong><p>New items appear here and in Alerts.</p></div>
    </section>
  </section>

  <!-- ======================================================= SEARCH -->
  <section v-else-if="route.name==='search'">
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input ref="searchBox" type="search" v-model="search.q" @input="onSearch" placeholder="Reference no., name, event, voucher no." enterkeyhint="search" autocomplete="off"></div>
    <div class="m-err" v-if="search.error">{{search.error}}</div>
    <p class="m-hint" v-if="search.q.trim().length<2">Type at least 2 letters. Searches the modules you have access to.</p>
    <div v-if="search.busy" class="m-skel"><i></i><i></i></div>
    <p class="m-hint" v-else-if="search.q.trim().length>=2 && !search.groups.length">No matches.</p>
    <article v-for="g in search.groups" :key="g.module" class="m-section">
      <div class="m-group-title"><span class="m-mod sm" :class="'m-mod-'+g.module"><svg viewBox="0 0 24 24"><path :d="icon(modIcon(g.module))"/></svg></span>{{g.title}}</div>
      <button v-for="r in g.rows" :key="r.id" class="m-row" @click="open(r)">
        <span class="m-row-main"><span class="m-row-title">{{r.title}}</span><span class="m-row-sub">{{r.ref}}<template v-if="r.sub"> · {{r.sub}}</template><template v-if="r.amt"> · {{r.amt}}</template></span></span>
        <span class="m-chip" :class="tone(r.status)">{{r.statusLabel}}</span>
      </button>
    </article>
  </section>

  <!-- ======================================================= MODULES -->
  <section v-else-if="route.name==='services'" class="h-all">
    <button class="m-row m-install m-solo" v-if="install.visible" @click="installTap"><svg viewBox="0 0 24 24" class="m-ficon"><path :d="icon('download')"/></svg><span class="m-row-main"><span class="m-row-title">Install PGR-WORKSPACE</span><span class="m-row-sub">Open it from your Home Screen, with notifications</span></span><svg viewBox="0 0 24 24" class="m-chev"><path :d="icon('chev')"/></svg></button>
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="svcQ" placeholder="Find a service" enterkeyhint="search"></div>
    <section class="h-group" v-for="g in svcFiltered" :key="g.key">
      <div class="h-gh"><span class="h-mod" :class="'m-mod-'+(['og','wk','sy'].includes(g.key)?'og':g.key)"><svg viewBox="0 0 24 24"><path :d="icon(g.key==='og'?'user':g.key==='wk'?'check':g.key==='sy'?'grid':modIcon(g.key))"/></svg></span>{{g.label}}<small v-if="g.items.some(i=>i.badge)">{{g.items.reduce((t,i)=>t+(+i.badge||0),0)}} waiting</small></div>
      <div class="h-services sm"><template v-for="it in g.items" :key="it.id"><button class="h-svc" @click="openSvc(it)"><span class="h-ic"><svg><use :href="'#'+it.icon"/></svg><span class="h-badge" v-if="it.badge">{{it.badge>99?'99+':it.badge}}</span><span class="h-desk" v-if="it.desk!==undefined" title="Opens the full workspace"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg></span></span><span class="h-lbl">{{it.label}}</span></button></template></div>
    </section>
    <p class="m-hint" v-if="!svcFiltered.length">{{svcQ?'No service matches “'+svcQ+'”.':'You have no module roles yet.'}}</p>
    <section class="h-group" v-if="!svcQ.trim()">
      <div class="h-gh"><span class="h-mod m-mod-og"><svg viewBox="0 0 24 24"><path :d="icon('list')"/></svg></span>Workspace</div>
      <div class="h-services sm">
        <button class="h-svc" v-if="actTabs().length" @click="go('activity')"><span class="h-ic"><svg><use href="#i-history"/></svg></span><span class="h-lbl">Activity</span></button>
        <button class="h-svc" @click="go('alerts')"><span class="h-ic"><svg><use href="#i-inbox"/></svg><span class="h-badge" v-if="alerts.unread">{{alerts.unread}}</span></span><span class="h-lbl">Alerts</span></button>
        <button class="h-svc" @click="go('me')"><span class="h-ic"><svg><use href="#i-people"/></svg></span><span class="h-lbl">Me</span></button>
        <button class="h-svc" @click="openSvc({desk:''})"><span class="h-ic"><svg><use href="#i-desk"/></svg></span><span class="h-lbl">Full workspace</span></button>
      </div>
    </section>
    <p class="m-hint">Icons with <svg viewBox="0 0 24 24" class="m-inline"><path :d="icon('desk')"/></svg> open the full workspace (new requests, imports, settings).</p>
  </section>

  <!-- ======================================================= BUDGET -->
  <section v-else-if="route.name==='budget'">
    <div class="m-err" v-if="budget.error">{{budget.error}}</div>
    <div v-if="budget.busy&&!budget.data" class="m-skel"><i></i><i></i></div>
    <template v-if="budget.data">
      <div class="h-budget" v-if="budget.data.position">
        <div class="h-k">Budget {{budget.data.year}} · remaining</div>
        <div class="h-money">{{peso(budget.data.position.RemainingCents)}}</div>
        <div class="h-bar"><span class="rel" :style="{width:pct(budget.data.position.ReleasedCents,budget.data.position.TotalCents)+'%'}"></span><span class="iss" :style="{width:pct(budget.data.position.IssuedCents-budget.data.position.ReleasedCents,budget.data.position.TotalCents)+'%'}"></span></div>
        <div class="h-legend"><span><i class="rel"></i>Released {{peso(budget.data.position.ReleasedCents)}}</span><span><i class="iss"></i>Issued, not released {{peso(budget.data.position.IssuedCents-budget.data.position.ReleasedCents)}}</span><span>Total {{peso(budget.data.position.TotalCents)}}</span><span v-if="budget.data.pending">Approved, not yet vouchered {{peso(budget.data.pending)}}</span></div>
      </div>
      <div class="m-warn" v-else>No budget has been entered for {{budget.data.year}} yet (full workspace → Budget & vouchers).</div>
      <div class="m-seg"><button v-for="f in [['unreleased','Not released'],['released','Released'],['all','All']]" :key="f[0]" :class="{on:budget.filter===f[0]}" @click="setBudgetFilter(f[0])">{{f[1]}}</button></div>
      <button v-for="v in budget.data.vouchers.slice(0,200)" :key="v.Id" class="m-row" @click="go('ar/'+v.RequestId)">
        <span class="m-row-main"><span class="m-row-title">{{v.Applicant}}</span><span class="m-row-sub">{{v.VoucherNo||'No DV no.'}} · {{v.ReferenceNo}} · issued {{day(v.IssuedOn)}}</span></span>
        <span class="h-vamt"><b>{{peso(v.AmountCents)}}</b><small :class="v.Status!=='issued'?'':v.ReleasedOn?'ok':'warn'">{{v.Status!=='issued'?'Cancelled':v.ReleasedOn?'Released '+day(v.ReleasedOn):'Not released'}}</small></span>
      </button>
      <p class="m-hint" v-if="!budget.data.vouchers.length">No vouchers here.</p>
      <p class="m-hint">To mark a voucher released, open its request → Vouchers.</p>
    </template>
  </section>

  <!-- ======================================================= FACILITY SCHEDULE: Month (default) · Week · Day -->
  <section v-else-if="route.name==='calendar'" class="c-cal">
    <div class="m-seg c-modes" role="tablist" aria-label="View"><button v-for="m in [['month','Month'],['week','Week'],['day','Day']]" :key="m[0]" role="tab" :aria-selected="cal.mode===m[0]" :class="{on:cal.mode===m[0]}" @click="calSetMode(m[0])">{{m[1]}}</button></div>
    <div class="c-nav"><button class="m-icon-btn" @click="calShift(-1)" :aria-label="'Previous '+cal.mode"><svg viewBox="0 0 24 24"><path :d="icon('back')"/></svg></button>
      <h2>{{calTitle}}</h2>
      <button class="m-icon-btn" @click="calShift(1)" :aria-label="'Next '+cal.mode"><svg viewBox="0 0 24 24"><path :d="icon('chev')"/></svg></button>
      <button class="m-btn sm" @click="calToday">Today</button></div>
    <select class="c-fac" v-model="cal.fac" v-if="cal.facilities.length>1" aria-label="Facility"><option value="">All facilities</option><option v-for="f in cal.facilities" :key="f.Id" :value="String(f.Id)">{{f.Name}}</option></select>
    <div class="m-err" v-if="cal.error">{{cal.error}}</div>
    <div class="c-busy" v-if="cal.busy" role="status">Loading…</div>

    <!-- month -->
    <template v-if="cal.mode==='month'">
      <div class="c-month" role="grid" :aria-label="calTitle">
        <div class="c-wd" v-for="(w,i) in ['S','M','T','W','T','F','S']" :key="'w'+i" aria-hidden="true">{{w}}</div>
        <button v-for="d in calGrid" :key="d.key" class="c-day" :class="{out:d.out, today:d.today, sel:d.sel, has:d.ev.length}" @click="calPick(d)" :aria-label="d.key+(d.ev.length?', '+d.ev.length+' booking'+(d.ev.length===1?'':'s'):'')" role="gridcell" :aria-selected="d.sel">
          <span class="c-n">{{d.n}}</span>
          <span class="c-dots"><i v-for="(e,i) in d.ev.slice(0,3)" :key="i" :class="calTone(e)"></i></span>
          <span class="c-cnt" v-if="d.ev.length>3">+{{d.ev.length-3}}</span>
        </button>
      </div>
      <div class="c-legend"><span><i class="green"></i>Confirmed</span><span><i class="blue"></i>New</span><span><i class="orange"></i>Awaiting payment</span><span><i class="purple"></i>Paid</span><span><i class="gray"></i>Blocked</span></div>
      <div class="c-agenda">
        <div class="c-ah"><b>{{selDayLabel}}</b><button class="m-link" @click="calOpenDay(cal.sel||cal.date)">Day view</button></div>
        <p class="m-hint" v-if="!selDayEv.length">Free — no bookings{{cal.fac?' for this facility':''}}.</p>
        <component :is="e.Kind==='block'?'div':'button'" v-for="e in selDayEv" :key="e.Id" class="m-row c-ev" :class="'t-'+calTone(e)" @click="calOpen(e)">
          <span class="c-time">{{timeRange(e)}}</span>
          <span class="m-row-main"><span class="m-row-title">{{e.Kind==='block'?'Blocked: ':''}}{{e.EventName}}</span><span class="m-row-sub">{{e.FacilityName}}<template v-if="e.TrackingNo"> · {{e.TrackingNo}}</template></span></span>
          <span class="m-chip" :class="calTone(e)">{{calChip(e)}}</span>
        </component>
      </div>
    </template>

    <!-- week -->
    <template v-else-if="cal.mode==='week'">
      <div class="c-wk" v-for="d in calWeek" :key="d.key" :class="{today:d.today}">
        <button class="c-wk-h" @click="calOpenDay(d.key)"><b>{{d.today?'Today · ':''}}{{d.label}}</b><small>{{d.ev.length?d.ev.length+' booking'+(d.ev.length===1?'':'s'):'free'}}</small><svg viewBox="0 0 24 24"><path :d="icon('chev')"/></svg></button>
        <component :is="e.Kind==='block'?'div':'button'" v-for="e in d.ev" :key="e.Id+d.key" class="m-row c-ev" :class="'t-'+calTone(e)" @click="calOpen(e)">
          <span class="c-time">{{timeRange(e)}}</span>
          <span class="m-row-main"><span class="m-row-title">{{e.Kind==='block'?'Blocked: ':''}}{{e.EventName}}</span><span class="m-row-sub">{{e.FacilityName}}<template v-if="e.TrackingNo"> · {{e.TrackingNo}}</template></span></span>
          <span class="m-chip" :class="calTone(e)">{{calChip(e)}}</span>
        </component>
      </div>
    </template>

    <!-- day -->
    <template v-else>
      <div class="c-allday" v-for="e in calDay.allDay" :key="'a'+e.Id" :class="'t-'+calTone(e)" @click="calOpen(e)">All day · {{e.EventName}} · {{e.FacilityName}}</div>
      <p class="m-hint" v-if="!calDay.items.length&&!calDay.allDay.length">Free — no bookings{{cal.fac?' for this facility':''}} on this day.</p>
      <div class="c-tl" :style="{height:calDay.height+'px'}">
        <div class="c-hr" v-for="(h,i) in calDay.hours" :key="h.h" :style="{top:(i*56)+'px'}"><span>{{h.label}}</span></div>
        <button v-for="it in calDay.items" :key="it.e.Id" class="c-blk" :class="'t-'+calTone(it.e)" :style="{top:it.top+'px', height:it.h+'px', left:'calc(56px + (100% - 60px) * '+(it.col/it.cols)+')', width:'calc((100% - 60px) / '+it.cols+' - 4px)'}" @click="calOpen(it.e)">
          <b>{{it.e.Kind==='block'?'Blocked: ':''}}{{it.e.EventName}}</b><small>{{timeRange(it.e)}} · {{it.e.FacilityName}}</small>
        </button>
      </div>
    </template>
  </section>

  <!-- ======================================================= DMTS: document tracking -->
  <section v-else-if="route.name==='dmts'" class="d-home">
    <div class="m-err" v-if="dm.state==='error'" role="alert">{{dm.error}} <button class="m-link" @click="loadDm(true)">Try again</button></div>
    <div class="m-warn" v-else-if="dm.state==='none'">{{dm.error}}</div>
    <div v-if="dm.state==='loading'&&!dm.me" class="m-skel"><i></i><i></i></div>
    <template v-if="dm.me">
      <template v-if="route.a!=='dash'">
        <form class="dm-sbar dm-hero" role="search" @submit.prevent="dmSearchRun(1)"><label class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dmS.q" @input="onDmS" placeholder="Search tracking no., payee, purpose, office or person" autocapitalize="characters" autocorrect="off" spellcheck="false" enterkeyhint="search" autocomplete="off" aria-label="Search all DMTS documents"></label>
          <button type="submit" class="m-btn primary dm-go" :disabled="dmS.busy">Search</button>
          <button type="button" class="m-btn dm-scan" v-if="scanSupported" @click="startScan" aria-label="Scan a tracking slip with the camera"><svg viewBox="0 0 24 24"><path :d="icon('scan')"/></svg></button></form>
        <div class="dm-searching" v-if="dmS.busy" role="status" aria-live="polite"><div class="dm-searching-bar"><i></i></div><span>Searching Document Management Tracking System…</span></div>
        <p class="m-hint dm-hint" v-if="dmS.q.trim().length<3">Results appear as you type, from 3 characters. Every word must match somewhere. Examples: OG-P-261007-014 (tracking no.), supplies (purpose), an office name, a payee. Full details are shown to every DMTS user.</p>
        <div class="m-err" v-if="dmS.error">{{dmS.error}}</div>
        <div class="m-bar" v-else-if="dmS.q.trim().length>=3"><span>{{dmS.busy&&!dmS.rows.length?'Searching…':dmS.total+' found'}}</span></div>
        <button class="m-row d-row" v-for="r in dmS.rows" :key="'t'+r.kind+r.id+r.code" @click="go('dt/'+r.code)">
          <span class="m-row-main"><span class="m-row-title"><span class="d-code">{{r.code}}</span><em class="dm-exact" v-if="r.exact">exact</em></span>
            <span class="m-row-sub">{{r.type}}<template v-if="!r.restricted&&r.payee"> · {{r.payee}}</template><template v-if="!r.restricted&&r.amount!==null&&r.amount!==undefined"> · {{pesos(r.amount)}}</template></span>
            <span class="dm-hidden" v-if="r.restricted">Details hidden — your office is not on this route</span><span class="d-purpose" v-else-if="r.purpose">{{r.purpose}}</span>
            <span class="d-where">{{r.office?'at '+r.office:dmStatus(r.status)}}<template v-if="r.sinceMinutes"> · {{minutesLabel(r.sinceMinutes)}}</template></span>
            <span class="dm-move" v-if="r.move">{{r.move}}</span></span>
          <span class="m-chip" :class="dmTone(r.status)">{{dmStatus(r.status)}}</span>
        </button>
        <button class="m-more" v-if="dmS.more" @click="dmSearchRun(dmS.page+1)" :disabled="dmS.busy">{{dmS.busy?'Loading…':'Load more'}}</button>
      </template>
      <template v-else>
      <section class="d-office"><span class="h-ic"><svg><use href="#i-office"/></svg></span><div><small>Your DMTS office</small><b>{{dm.me.display}}</b><span v-if="dm.me.officeName&&dm.me.officeName!==dm.me.display">{{dm.me.officeName}}</span></div>
        <button class="m-icon-btn" @click="loadDm(true)" aria-label="Refresh counts"><svg viewBox="0 0 24 24"><path :d="icon('refresh')"/></svg></button></section>
      <form class="d-track" @submit.prevent="dmTrackGo"><label class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input v-model="dmQ" placeholder="Tracking no." autocapitalize="characters" autocorrect="off" spellcheck="false" enterkeyhint="go" autocomplete="off" aria-label="Tracking number"></label><button class="m-btn primary" type="submit">Track</button></form>
      <div class="dm-quick"><button class="m-btn" @click="go('dmnew')">New document</button><button class="m-btn" @click="go('dmpay')">Payee lookup</button><button class="m-btn" @click="go('dmrep/analytics')">Analytics</button><button class="m-btn" @click="go('dmrep/reports')">Reports</button><button class="m-btn" @click="go('dmslip')">Slips</button><button class="m-btn" v-if="dm.me.admin||td.member" @click="go('dmins')">Insights</button><button class="m-btn" v-if="dm.me.accountAdmin" @click="go('dmadm')">Tracking accounts</button></div>
      <button class="m-btn wide ghost d-scanbtn" v-if="scanSupported" @click="startScan"><svg viewBox="0 0 24 24"><path :d="icon('scan')"/></svg>Scan a tracking slip</button>
      <div class="d-tiles">
        <button v-for="q in dmTiles" :key="q[0]" class="d-tile" :class="{hot:q[0]==='incoming'&&dm.me.counts.incoming}" @click="go('dmts/q/'+q[0])">
          <span class="h-ic"><svg><use :href="'#'+q[1]"/></svg></span><b>{{dm.me.counts[q[0]]}}</b><span>{{q[2]}}</span><small>{{q[3]}}</small></button>
      </div>
      <p class="m-hint">The same lists and steps as DMTS. Receiving, sending, remarks and completion are written to DMTS under your name, exactly as in DMTS. Creating documents, follow-ups and slips use the same DMTS steps as the desktop.</p>
      <a class="m-desk" v-if="dm.me.trackUrl" :href="dmHomeUrl()" target="_blank" rel="noopener"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg>Open DMTS</a>
      </template>
    </template>
  </section>

  <section v-else-if="route.name==='dmq'">
    <div class="m-seg m-seg-scroll d-tabs" v-if="dmTabs.length"><button v-for="t in dmTabs" :key="t[0]" :class="[{on:dmFilterOn(t[0])}, dmTone(t[0])]" @click="dmGoTab(t[0])">{{t[1]}}<span class="n-pill" :class="dmTone(t[0])" v-if="dmBadge(t[0]) !== null">{{dmBadge(t[0])}}</span></button></div>
    <div class="d-filters d-chips-left" v-if="dmFilters.length"><button v-for="f in dmFilters" :key="f[0]" class="m-chip" :class="[{blue:dml.filter===f[0]}, dmTone(f[0])]" @click="dmSetFilter(f[0])">{{f[1]}}<span class="n-pill" :class="dmTone(f[0])" v-if="dmBadge(f[0]) !== null">{{dmBadge(f[0])}}</span></button></div>
    <template>
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dml.q" @input="onDmSearch" placeholder="Tracking no., type, payee, purpose" enterkeyhint="search" autocomplete="off"></div>
    <div class="m-bar"><span>{{dml.busy&&!dml.rows.length?'Loading…':dml.total+' document'+(dml.total===1?'':'s')}}<template v-if="dm.me"> · {{dm.me.display}}</template></span>
      <button class="m-link" v-if="dmCanPick&&dml.rows.length" @click="dml.pick=!dml.pick;dml.picked=[]">{{dml.pick?'Cancel':(dmPickMode==='send'?'Select to send':'Select to receive')}}</button></div>
    <div class="m-err" v-if="dml.error">{{dml.error}}</div>
    <template v-for="r in dml.rows" :key="r.kind+r.id">
      <div v-if="dml.pick" class="m-row m-pick d-row" :class="{on:dml.picked.includes(r.code)}" @click="dmToggle(r.code)" role="checkbox" :aria-checked="dml.picked.includes(r.code)" tabindex="0">
        <span class="m-box"><svg viewBox="0 0 24 24"><path :d="icon('check')"/></svg></span>
        <span class="m-row-main"><span class="m-row-title"><span class="d-code">{{r.code}}</span></span><span class="m-row-sub">{{r.type}}<template v-if="r.payee"> · {{r.payee}}</template></span><span class="d-where">{{dmWhere(r)}}</span></span>
      </div>
      <button v-else class="m-row d-row" @click="go('dt/'+r.code)">
        <span class="m-row-main"><span class="m-row-title"><span class="d-code">{{r.code}}</span><em class="d-kind" v-if="r.kind==='office_document'">Other doc</em></span>
          <span class="m-row-sub" v-if="r.followup">{{r.from}} · {{r.fromOffice}} · {{utcStamp(r.at)}}</span>
          <span class="m-row-sub" v-else>{{r.type}}<template v-if="r.payee"> · {{r.payee}}</template><template v-if="r.amount!==null&&r.amount!==undefined"> · {{pesos(r.amount)}}</template></span>
          <span class="d-purpose" v-if="r.followup">{{r.message}}</span><span class="d-purpose" v-else-if="r.purpose">{{r.purpose}}</span><span class="d-where" v-if="!r.followup">{{dmWhere(r)}}</span>
          <span class="dm-hidden" v-if="r.restricted">Details hidden — your office is not on this route</span>
          <span class="dm-move" v-if="r.move">{{r.move}}</span><span class="dm-warn" v-if="r.warn">{{r.warn}}</span></span>
        <span class="m-chip" v-if="r.followup" :class="dmTone(r.pending?'IN_TRANSIT':'COMPLETED')">{{r.pending?'Still here':'Moved on'}}</span>
        <span class="m-chip" v-else :class="dmTone(r.status)">{{dmStatus(r.status)}}</span>
      </button>
      <button class="m-btn dm-fu" v-if="!dml.pick&&dml.area==='my'&&dml.tab==='processing'" @click="dmFollowUp(r.code)">Follow up</button>
      <button class="m-btn dm-fu" v-for="a in (dml.pick ? [] : dmRowActions(r))" :key="a.label" @click="a.run(r)">{{a.label}}</button>
    </template>
    <button class="m-more" v-if="dml.more" @click="openDmList(dml.queue,dml.page+1)" :disabled="dml.busy">{{dml.busy?'Loading…':'Load more'}}</button>
    <p class="m-hint" v-if="!dml.busy&&!dml.rows.length&&!dml.error">{{dml.area?'Nothing here.':dmEmpty(dml.queue)}}</p>
    <div class="m-dock" v-if="dml.pick">
      <button class="m-btn ghost" @click="dmPickAll">{{dml.picked.length?'Clear':'All'}}</button>
      <button class="m-btn primary wide" v-if="dmPickMode==='receive'" :disabled="!dml.picked.length" @click="dmReceive(dml.picked.slice())">Receive {{dml.picked.length||''}}</button>
      <button class="m-btn primary wide" v-else :disabled="!dml.picked.length" @click="dmSend(dml.picked.slice())">Send {{dml.picked.length||''}}…</button>
    </div>
    </template>
  </section>
  <section v-else-if="route.name==='mxl'">
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="mxl.q" @input="mxSearch" placeholder="Search chats" enterkeyhint="search" autocomplete="off"></div>
    <div class="x-new"><button class="m-btn primary" @click="go('chat/new')">✎ New message</button><button class="m-btn" @click="go('chat/group')">👥 New group</button><button class="m-btn" @click="floatSettings">🔔 Alerts</button></div>
    <button class="m-row x-conv" v-for="c in mxl.rows" :key="c.id" :class="{unread:c.unread>0}" @click="go('chat/'+c.id)">
      <span class="d-ava">{{c.kind==='group'?'👥':dmInitials(c.title)}}<img v-if="c.kind!=='group'&&mxPhoto(c.otherId)" :src="mxPhoto(c.otherId)" alt="" @error="$event.target.remove()"></span>
      <span class="m-row-main"><span class="m-row-title">{{c.title||'—'}}<em class="x-mute" v-if="c.muted">muted</em></span><span class="m-row-sub">{{c.lastSystem?'':c.lastMine?'You: ':(c.kind==='group'&&c.lastSender?mxFirst(c.lastSender)+': ':'')}}{{c.last}}</span></span>
      <span class="d-conv-side"><small>{{mxWhen(c.at)}}</small><b v-if="c.unread" class="d-unread">{{c.unread}}</b></span>
    </button>
    <p class="m-hint" v-if="!mxl.busy&&!mxl.rows.length">No chats yet. Start one with “+ Message”. Only PGR-WORKSPACE users; nobody else can read your chats.</p>
  </section>
  <section v-else-if="route.name==='mxc'" class="x-chat">
    <div class="x-head"><button class="x-head-info" @click="go('chat/'+mxc.id+'/info')">{{mxc.typing.length?mxc.typing.map(mxFirst).join(', ')+' typing…':mxc.info.kind==='group'?(mxc.info.members||[]).length+' people · details':'Details'}}</button>
      <button class="x-buzz-btn" @click="mxBuzz" :disabled="mx.buzzing">🔔 Buzz</button></div>
    <div class="mx-pins" v-if="mxc.pins.length"><button class="mx-pins-bar" @click="mxc.pins.length===1?mxJump(mxc.pins[0].id):(mxc.pinsOpen=!mxc.pinsOpen)" :aria-expanded="mxc.pinsOpen">📌 <b>Pinned</b><span>{{mxc.pins.length===1?mxc.pins[0].text:mxc.pins.length+' messages'}}</span></button>
      <div class="mx-pins-list" v-if="mxc.pinsOpen&&mxc.pins.length>1"><button v-for="p in mxc.pins" :key="p.id" @click="mxJump(p.id)"><b>{{mxFirst(p.name)}}</b> {{p.text}}</button></div></div>
    <div class="x-msgs" ref="mxMsgs">
      <button class="m-more" v-if="mxc.more" @click="mxOlder">Earlier messages</button>
      <template v-for="(m,i) in mxc.msgs" :key="m.id">
        <div class="x-day" v-if="i===0||mxDay(m.at)!==mxDay(mxc.msgs[i-1].at)">{{mxDayLabel(m.at)}}</div>
        <div class="x-system" v-if="m.kind==='system'" :data-anchor="'m-'+m.id">{{m.text}}</div>
        <div class="x-buzz" v-else-if="m.kind==='buzz'" :data-anchor="'m-'+m.id" :class="{fresh:m.fresh}">🔔 {{m.mine?'You buzzed':mxFirst(m.name)+' buzzed'}}{{mxc.info.kind==='group'?' the group':m.mine?'':' you'}}</div>
        <div v-else class="x-msg" :class="{mine:m.mine, sel:mxc.sel===m.id}" :data-anchor="'m-'+m.id">
          <div class="x-name" v-if="!m.mine&&mxc.info.kind==='group'&&(i===0||mxc.msgs[i-1].from!==m.from)">{{mxFirst(m.name)}}</div>
          <button class="x-quote mx-quote" v-if="m.reply" @click="mxJump(m.reply.id)" aria-label="Show the original message"><b>{{m.reply.name}}</b> {{m.reply.text}}</button>
          <div class="x-bubble" :class="{removed:m.deleted}" :style="mxSwipe(m)" @click="mxSelect(m)" @contextmenu.prevent="mxSelect(m)" @touchstart.passive="mxTs($event,m)" @touchmove.passive="mxTm($event)" @touchend="mxTe(m)" @touchcancel="mxTouch=null"><span class="mx-pin-ic" v-if="mxPinned(m)">📌 </span><template v-if="m.deleted"><em>{{m.mine?'You unsent a message':'Message removed'}}</em></template>
            <template v-else><template v-if="m.files&&m.files.length"><a v-for="f in m.files" :key="f.id" class="x-file" :href="'messenger/file.php?id='+f.id+(f.image||f.ext==='pdf'?'':'&dl=1')" target="_blank" rel="noopener" @click.stop>{{f.image?'📷':'📎'}} {{f.name}}</a><br v-if="m.text"></template><template v-for="(p,k) in mxParts(m.text)" :key="k"><a v-if="p.link" :href="p.t" target="_blank" rel="noopener noreferrer nofollow" @click.stop>{{p.t}}</a><b v-else-if="p.at" class="x-at" :class="{mine:p.me}">{{p.t}}</b><span v-else>{{p.t}}</span></template><small v-if="m.edited"> · edited</small></template></div>
          <div class="x-reacts" v-if="m.reactions.length"><span v-for="r in m.reactions" :key="r.emoji" :class="{mine:r.mine}">{{r.emoji}}<b v-if="r.n>1">{{r.n}}</b></span></div>
          <div class="x-time" v-if="mxc.sel===m.id||i===mxc.msgs.length-1||(m.mine&&mxSeen(m))">{{mxWhen(m.at)}}<template v-if="m.mine&&mxSeen(m)"> · <button v-if="mxc.info.kind==='group'&&mxSeen(m)!=='Sent'" class="mx-seen" @click="mxSeenWho(m)">{{mxSeen(m)}}</button><template v-else>{{mxSeen(m)}}</template></template></div>
        </div>
      </template>
      <div class="x-typing" v-if="mxc.typing.length"><span></span><span></span><span></span></div>
    </div>
<div class="x-foot">
    <div class="x-actions" v-if="mxSelMsg()">
      <div class="x-emojis"><button v-for="e in mx.reactions" :key="e" @click="mxReact(mxSelMsg(),e)">{{e}}</button></div>
      <div class="x-acts"><button class="m-btn ghost" @click="mxReply(mxSelMsg())">Reply</button><button class="m-btn ghost" v-if="mxCanPin(mxSelMsg())" @click="mxPin(mxSelMsg(),!mxPinned(mxSelMsg()))">{{mxPinned(mxSelMsg())?'Unpin':'Pin'}}</button><button class="m-btn ghost" v-if="mxSelMsg().canChange" @click="mxEdit(mxSelMsg())">Edit</button><button class="m-btn ghost" v-if="mxSelMsg().canChange" @click="mxUnsend(mxSelMsg())">Unsend</button><button class="m-btn ghost" @click="mxc.sel=0">Close</button></div>
    </div>
    <div class="x-replying" v-if="mxc.reply||mxc.edit"><span class="mx-replying-t"><b>{{mxc.edit?'Editing':'Replying to '+mxc.reply.name}}</b><br>{{(mxc.edit||mxc.reply).text.slice(0,80)}}</span><button class="m-link" @click="mxCancel">Cancel</button></div>
    <div class="x-mention" v-if="mxAtList().length"><button v-for="p in mxAtList()" :key="p.id" @click="mxPickAt(p)"><span class="d-ava sm">{{dmInitials(p.name)}}<img v-if="mxPhoto(p.id)" :src="mxPhoto(p.id)" alt="" @error="$event.target.remove()"></span>{{p.name}}</button></div>
    <form class="d-compose x-compose" @submit.prevent="mxSend"><textarea ref="mxText" v-model="mxc.text" rows="1" maxlength="4000" :placeholder="mxc.info.kind==='group'?'Message · type @ to mention':'Message'" @input="mxGrow();mxTyped()" aria-label="Message"></textarea><button class="m-btn primary x-send" :disabled="!mxc.text.trim()||mxc.sending" aria-label="Send"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11.5 21 3l-8.5 18-2.2-7.3z" fill="currentColor"/></svg></button></form>
    </div>
    <div class="mx-seen-bg" v-if="mxSeenBox" @click.self="mxSeenBox=null"><div class="mx-seen-sheet" role="dialog" aria-label="Seen by">
      <h3>Seen by {{mxSeenBox.seen.length}} of {{mxSeenBox.total}}</h3><p class="m-hint" v-if="mxSeenBox.busy">Loading…</p>
      <template v-else><h4 v-if="mxSeenBox.seen.length">Seen</h4><div class="mx-seen-row" v-for="p in mxSeenBox.seen" :key="'s'+p.id">✓ {{p.name}}</div>
      <h4 v-if="mxSeenBox.notSeen.length">Not yet</h4><div class="mx-seen-row off" v-for="p in mxSeenBox.notSeen" :key="'n'+p.id">{{p.name}}</div></template>
      <button class="m-btn wide" @click="mxSeenBox=null">Close</button></div></div>
  </section>
  <section v-else-if="route.name==='mxi'">
    <div class="m-card x-info"><span class="d-ava lg">{{mxc.info.kind==='group'?'👥':dmInitials(mxc.info.title)}}<img v-if="mxc.info.kind!=='group'&&mxPhoto((mxc.info.members||[]).filter(x=>x.id!==(me.user||{}).id).map(x=>x.id)[0])" :src="mxPhoto((mxc.info.members||[]).filter(x=>x.id!==(me.user||{}).id).map(x=>x.id)[0])" alt="" @error="$event.target.remove()"></span><h2>{{mxc.info.title}}</h2></div>
    <label class="m-card x-toggle"><span>Mute notifications</span><input type="checkbox" :checked="mxc.info.muted" @change="mxFlag('mute',$event.target.checked)"></label>
    <label class="m-card x-toggle"><span>Pin to the top</span><input type="checkbox" :checked="mxc.info.pinned" @change="mxFlag('pin',$event.target.checked)"></label>
    <label class="m-card x-toggle"><span>Show message text on the lock screen<br><small>All chats · off: only “New message from …”</small></span><input type="checkbox" :checked="!mx.prefs.hidePreview" @change="mxPrefs(!$event.target.checked)"></label>
    <template v-if="mxc.info.kind==='group'">
      <div class="t-actions" v-if="mxc.info.admin"><button class="m-btn ghost" @click="mxRename">Rename</button><button class="m-btn ghost" @click="go('chat/'+mxc.id+'/add')">Add people</button></div>
      <h3 class="t-h">{{(mxc.info.members||[]).length}} people</h3>
      <div class="m-row" v-for="p in mxc.info.members" :key="p.id"><span class="d-ava">{{dmInitials(p.name)}}<img v-if="mxPhoto(p.id)" :src="mxPhoto(p.id)" alt="" @error="$event.target.remove()"></span><span class="m-row-main"><span class="m-row-title">{{p.name}}<em class="x-mute" v-if="p.admin">admin</em></span><span class="m-row-sub">{{p.position}}</span></span>
        <button class="m-link" v-if="mxc.info.admin&&!p.admin" @click="mxGroup('remove',{userId:p.id})">Remove</button></div>
      <button class="m-btn wide ghost" @click="mxLeave">Leave group</button>
    </template>
    <p class="m-hint">Messages are kept. You can edit or unsend your own within {{mx.editMinutes}} minutes. Nobody else can read your chats.</p>
  </section>
  <section v-else-if="route.name==='mxn'">
    <div class="m-err" v-if="mxn.error">{{mxn.error}}</div>
    <label class="m-field" v-if="mxn.kind==='group'"><span>Group name · optional</span><input v-model="mxn.title" maxlength="120" placeholder="Leave blank to name it after the people"></label>
    <div class="x-chips" v-if="mxn.kind!=='direct'&&mxn.picked.length"><span v-for="p in mxn.picked" :key="p.id">{{p.name}} <button @click="mxn.picked=mxn.picked.filter(x=>x.id!==p.id)" aria-label="Remove">×</button></span></div>
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="mxn.q" @input="mxPeople" @focus="mxPeople" placeholder="Search PGR-WORKSPACE users" autocomplete="off"></div>
    <button class="m-row" v-for="p in mxn.hits" :key="p.id" @click="mxChoose(p)"><span class="d-ava">{{dmInitials(p.name)}}<img v-if="mxPhoto(p.id)" :src="mxPhoto(p.id)" alt="" @error="$event.target.remove()"></span><span class="m-row-main"><span class="m-row-title">{{p.name}}</span><span class="m-row-sub">{{p.position}}<template v-if="p.department"> · {{p.department}}</template></span></span></button>
    <button class="m-btn primary wide" v-if="mxn.kind!=='direct'" :disabled="mxn.busy||!mxn.picked.length||(mxn.kind==='group'&&mxn.picked.length<2)" @click="mxSaveNew">{{mxn.kind==='group'?(mxn.picked.length<2?'Pick at least 2 people':'Create group ('+(mxn.picked.length+1)+' people)'):'Add'}}</button>
  </section>
  <section v-else-if="route.name==='pjl'">
    <p class="m-hint" v-if="pjs.busy&&!pjs.rows.length">Loading…</p>
    <button class="m-card pj-card-m" v-for="p in pjs.rows" :key="p.id" @click="go('pj/'+p.id)">
      <span class="pj-ic" :class="'c-'+p.color">{{dmInitials(p.name)}}</span>
      <span class="m-row-main"><span class="m-row-title">{{p.name}}</span><span class="m-row-sub">{{p.responsible||'—'}} · {{p.members}} people<template v-if="p.missed"> · <b class="t-red">{{p.missed}} missed</b></template></span>
        <span class="t-bar"><span :style="{width:pjPct(p)+'%'}"></span></span><span class="m-row-sub">{{p.done}} of {{p.done+p.open+p.missed}} done<template v-if="p.dueSoon"> · {{p.dueSoon}} due this week</template></span></span></button>
    <p class="m-hint" v-if="!pjs.busy&&!pjs.rows.length">No projects yet. Projects are created on a computer (Projects → All projects → New project).</p>
  </section>
  <section v-else-if="route.name==='pjv'">
    <p class="m-hint" v-if="!pv.data">Loading…</p>
    <template v-if="pv.data">
      <div class="m-seg"><button v-for="t in [['list','List'],['board','Board'],['overview','Overview']]" :key="t[0]" :class="{on:pv.tab===t[0]}" @click="go('pj/'+pv.id+'/'+t[0], true)">{{t[1]}}</button></div>
      <template v-if="pv.tab==='list'">
        <label class="t-showdone"><input type="checkbox" v-model="pv.done"> Show completed</label>
        <div v-for="g in pjGroups" :key="g.key" class="pj-sec-m">
          <button class="t-group pj-sec-btn" @click="pv.closed={...pv.closed,[g.key]:!pv.closed[g.key]}">{{pv.closed[g.key]?'▸':'▾'}} {{g.name}} <small>{{g.tasks.length}}</small></button>
          <template v-if="!pv.closed[g.key]">
            <div class="m-row t-row" v-for="t in g.tasks" :key="t.id" :class="'s-'+t.status" @click="go('tk/'+t.id)" role="button" tabindex="0">
              <button class="t-check" :class="{on:t.status==='done'}" @click.stop="pjToggleDone(t)" :aria-label="(t.status==='done'?'Reopen: ':'Complete: ')+t.title">{{t.status==='done'?'✓':''}}</button>
              <span class="m-row-main"><span class="m-row-title">{{t.title}}<em class="t-prio" v-if="t.priority===1">High</em></span><span class="m-row-sub">{{mxFirst(t.assignee)}}<template v-if="t.subTotal"> · ✓ {{t.subDone}}/{{t.subTotal}}</template><template v-if="t.comments"> · 💬 {{t.comments}}</template></span></span>
              <span class="m-chip" :class="tkTone(t)">{{t.status==='done'?'Done':tkDue(t)}}</span></div>
            <form class="t-sub-add" v-if="!pv.data.project.archived" @submit.prevent="pjQuickAdd(g)"><input v-model="pv.add[g.key]" :placeholder="'+ Add a task to '+g.name" maxlength="300"><button class="m-btn primary" :disabled="!(pv.add[g.key]||'').trim()">Add</button></form>
          </template>
        </div>
      </template>
      <div class="pj-board-m" v-if="pv.tab==='board'">
        <div class="pj-col-m" v-for="g in pjGroups" :key="g.key">
          <div class="pj-col-head-m"><b>{{g.name}}</b><small>{{g.tasks.length}}</small></div>
          <button class="m-card pj-card-board" v-for="t in g.tasks" :key="t.id" :class="'s-'+t.status" @click="go('tk/'+t.id)">
            <span class="m-row-title">{{t.title}}</span><span class="m-row-sub">{{mxFirst(t.assignee)}} · <span :class="{'t-red':t.status==='missed'}">{{t.status==='done'?'Done':tkDue(t)}}</span><template v-if="t.subTotal"> · ✓ {{t.subDone}}/{{t.subTotal}}</template></span></button>
          <form class="t-sub-add" v-if="!pv.data.project.archived" @submit.prevent="pjQuickAdd(g)"><input v-model="pv.add[g.key]" placeholder="+ Add" maxlength="300"></form>
        </div>
        <p class="m-hint">Swipe sideways for more sections. To move a task, open it and change its Section.</p>
      </div>
      <template v-if="pv.tab==='overview'">
        <p class="m-card t-notes" v-if="pv.data.project.description">{{pv.data.project.description}}</p>
        <div class="t-kpis"><div><b>{{pv.data.project.open}}</b><span>To do</span></div><div class="bad"><b>{{pv.data.project.missed}}</b><span>Missed</span></div><div><b>{{pv.data.project.dueSoon}}</b><span>This week</span></div><div><b>{{pv.data.project.done}}</b><span>Done</span></div></div>
        <h3 class="t-h">People</h3>
        <div class="m-row" v-for="m in pv.data.members" :key="m.id"><span class="d-ava">{{dmInitials(m.name)}}<img v-if="mxPhoto(m.id)" :src="mxPhoto(m.id)" alt="" @error="$event.target.remove()"></span><span class="m-row-main"><span class="m-row-title">{{m.name}}</span><span class="m-row-sub">{{({responsible:'Responsible',monitor:'Monitor',member:'Member'})[m.role]}}<template v-for="w in pv.data.people.filter(x=>x.id===m.id)" :key="w.id"> · {{w.open}} to do<template v-if="w.missed"> · <b class="t-red">{{w.missed}} missed</b></template></template></span></span></div>
        <h3 class="t-h">Recent activity</h3>
        <div class="m-row-sub t-act" v-for="(a,i) in pv.data.activity.slice(0,10)" :key="i" @click="go('tk/'+a.task)">{{a.who}} — {{a.what}} · <u>{{a.title}}</u></div>
      </template>
    </template>
  </section>
  <section v-else-if="route.name==='tkl'">
    <div class="m-seg m-seg-scroll d-tabs"><button v-for="w in tkWhen" :key="w[0]" :class="{on:tkl.when===w[0]}" @click="go('tk/l/'+tkl.scope+'/'+w[0], true)">{{w[1]}}<span class="tk-red" v-if="w[0]==='updates'&&tkUpdN(tkl.scope)">{{tkUpdN(tkl.scope)>99?'99+':tkUpdN(tkl.scope)}}</span><template v-if="tkl.scope==='mine'&&w[0]==='today'&&tk.counts.today"> {{tk.counts.today}}</template><template v-if="tkl.scope==='mine'&&w[0]==='overdue'&&tk.counts.overdue"> {{tk.counts.overdue}}</template></button></div>
    <div class="m-search" v-if="tkl.when!=='updates'"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="tkl.q" @input="tkSearch" placeholder="Search tasks or people" enterkeyhint="search" autocomplete="off"></div>
    <div class="m-bar"><span>{{tkl.busy&&!tkl.rows.length?'Loading…':tkl.when==='updates'?(tkl.total+' task'+(tkl.total===1?'':'s')+' with news'):tkl.total+' task'+(tkl.total===1?'':'s')}}</span><button class="m-link" v-if="tkl.when==='updates'&&tkUpdN(tkl.scope)" @click="tkSeenAll">Mark all seen</button><button class="m-link" v-else @click="go('tk/new')">+ New task</button></div>
    <div class="m-err" v-if="tkl.error">{{tkl.error}}</div>
    <template v-if="tkl.when==='updates'">
      <div class="m-row t-row tk-upd" v-for="t in tkl.rows" :key="'u'+t.id" :class="['s-'+t.status,{unseen:t.unseen}]" @click="tkOpenUpdate(t)" role="button" tabindex="0">
        <span class="tk-dot" :class="{on:t.unseen}" aria-hidden="true"></span>
        <span class="m-row-main"><span class="m-row-title">{{t.title}}<em class="tk-wait" v-if="t.waiting">Waiting</em></span>
          <span class="m-row-sub tk-upd-line" v-if="t.update"><b>{{t.update.who||'Someone'}}</b> · {{t.update.what}} · {{tkStamp(t.update.at)}}</span>
          <span class="m-row-sub" v-if="t.newCount>1&&t.unseen">{{t.newCount}} new</span></span>
        <span class="m-chip" :class="tkTone(t)">{{t.status==='open'||t.status==='missed'?tkDue(t):tkLabel(t)}}</span>
      </div>
    </template>
    <template v-for="g in (tkl.when==='updates'?[]:tkGroups)" :key="g.key">
      <h3 class="t-group" v-if="g.name">{{g.name}} <small>{{g.rows.length}}</small></h3>
    <div class="m-row t-row" v-for="t in g.rows" :key="t.id" :class="'s-'+t.status" @click="go('tk/'+t.id)" role="button" tabindex="0">
        <button class="t-check" v-if="tkl.scope==='mine'&&(t.status==='open'||t.status==='missed')" @click.stop="tkQuickDone(t)" :aria-label="'Mark done: '+t.title"></button>
        <span class="t-check on" v-else-if="t.status==='done'">✓</span><span class="t-check off" v-else></span>
        <span class="m-row-main"><span class="m-row-title">{{t.title}}<em class="t-prio" v-if="t.priority===1">High</em><em class="tk-wait" v-if="t.waiting">Waiting</em></span>
          <span class="m-row-sub">{{tkl.scope==='mine'?'from '+t.assigner:t.assignee}}<template v-if="t.people&&t.people.length>1"> · {{t.people.length-1}} monitoring</template><template v-if="t.subTotal"> · ✓ {{t.subDone}}/{{t.subTotal}}</template><template v-if="t.mySubtasks"> · {{t.mySubtasks}} for you</template><template v-if="t.recurring"> · repeats</template></span></span>
        <span class="m-chip" :class="tkTone(t)">{{t.status==='open'||t.status==='missed'?tkDue(t):tkLabel(t)}}</span>
      </div>
      </template>
    <button class="m-more" v-if="tkl.more" @click="loadTkList(tkl.scope,tkl.when,tkl.page+1)" :disabled="tkl.busy">Load more</button>
    <p class="m-hint" v-if="!tkl.busy&&!tkl.rows.length&&!tkl.error">{{tkl.when==='updates'?'No new activity from others in the last 30 days.':tkl.when==='waiting'?'No task is waiting for someone else.':tkl.scope==='mine'?({today:'Nothing due today.',upcoming:'Nothing coming up.',overdue:'No missed tasks. Well done.',done:'Nothing done yet.'})[tkl.when]||'No tasks here.':'No tasks here.'}}</p>
  </section>
  <section v-else-if="route.name==='tkd'">
    <p class="m-hint" v-if="tkd.busy&&!tkT">Loading…</p>
    <template v-if="tkT">
      <div class="m-card">
        <div class="t-chips"><span class="m-chip" :class="tkTone(tkT)">{{tkLabel(tkT)}}</span><span class="m-chip red" v-if="tkT.priority===1">High priority</span><span class="m-chip" v-if="tkT.recurrence">{{tkT.recurrence.label}}</span><span class="m-chip tk-wait-chip" v-if="tkT.waiting">Waiting</span></div>
        <h2 class="t-title">{{tkT.title}}</h2>
        <div class="tk-waitbox" v-if="tkT.waiting"><b>Waiting for:</b> {{tkT.waiting.note}}<small>{{tkT.waiting.by}}<template v-if="tkT.waiting.since"> · {{tkStamp(tkT.waiting.since)}}</template></small></div>
        <div class="t-prop"><span>Collaborators</span><b>{{(tkT.collaborators&&tkT.collaborators.length?tkT.collaborators.map(x=>x.name).join(', '):(tkT.responsible||{}).name||tkT.assignee)}}</b></div>
        <div class="t-prop" v-if="tkT.monitors&&tkT.monitors.length"><span>Monitors</span><b>{{tkT.monitors.map(x=>x.name).join(', ')}}</b></div>
        <div class="t-prop" v-if="tkT.project"><span>Project</span><button class="m-link" @click="go('pj/'+tkT.project.id)">{{tkT.project.name}} ›</button></div>
        <div class="t-prop"><span>Assigned by</span><b>{{tkT.assigner}}</b></div>
        <div class="t-prop"><span>Due</span><b v-if="!tkT.can.edit">{{new Date(tkT.due+'T00:00:00').toLocaleDateString('en-PH',{weekday:'short',month:'short',day:'numeric'})}}<template v-if="tkT.dueTime"> · {{tkT.dueTime}}</template></b>
          <input v-else type="date" class="t-edit" :value="tkT.due" @change="tkPatch('due', $event.target.value)" aria-label="Due date"></div>
        <div class="t-prop" v-if="tkT.can.edit"><span>Priority</span><select class="t-edit" :value="tkT.priority" @change="tkPatch('priority', $event.target.value)" aria-label="Priority"><option :value="1">High</option><option :value="2">Normal</option><option :value="3">Low</option></select></div>
        <div class="t-prop" v-if="tkT.project&&(tkT.can.edit||tkT.inCharge)"><span>Section</span><select class="t-edit" :value="tkT.sectionId||''" @change="tkPatch('section', $event.target.value)" aria-label="Section"><option value="">No section</option><option v-for="sx in tkT.sections" :key="sx.id" :value="sx.id">{{sx.name}}</option></select></div>
        <div class="t-prop" v-if="tkT.completedAt"><span>Done</span><b>{{tkStamp(tkT.completedAt)}}</b></div>
        <p class="t-notes" v-if="tkT.notes">{{tkT.notes}}</p>
        <a class="m-btn wide ghost" v-if="tkT.link" :href="tkT.link" target="_blank" rel="noopener noreferrer">Open link</a>
      </div>
      <template v-if="tkT.subtasks.length||tkT.can.addSubtask">
        <h3 class="t-h">Sub-tasks <small v-if="tkT.subtasks.length">{{tkT.subtasks.filter(x=>x.done).length}} of {{tkT.subtasks.length}} done</small></h3>
        <div class="m-card t-subs">
          <div class="t-sub" v-for="x in tkT.subtasks" :key="x.id" :class="{done:x.done}" :data-anchor="x.anchor||('s-'+x.id)">
            <button class="t-check" :class="{on:x.done}" :disabled="!x.canTick||tkd.busy" @click="tkSubToggle(x)" :aria-label="(x.done?'Not done: ':'Done: ')+x.title">{{x.done?'✓':''}}</button>
            <span class="m-row-main"><span class="m-row-title">{{x.title}}</span><span class="m-row-sub"><template v-if="x.assignee">{{x.assignee}}</template><template v-if="x.due"> · {{new Date(x.due+'T00:00:00').toLocaleDateString('en-PH',{month:'short',day:'numeric'})}}</template><template v-if="x.done&&x.doneBy"> · {{x.doneBy}}</template></span></span>
            <button class="m-link" v-if="x.canDelete" @click="tkSubDelete(x)" aria-label="Remove">×</button>
          </div>
          <form class="t-sub-add" v-if="tkT.can.addSubtask" @submit.prevent="tkSubAdd"><input v-model="tkd.sub" maxlength="300" placeholder="Add a sub-task"><button class="m-btn primary" :disabled="!(tkd.sub||'').trim()||tkd.busy">Add</button></form>
        </div>
      </template>
      <button class="m-btn primary wide" v-if="tkT.can.complete" :disabled="tkd.busy" @click="tkAct('done')">Mark done</button>
      <div class="t-actions"><button class="m-btn ghost" v-if="tkT.can.reopen" :disabled="tkd.busy" @click="tkAct('reopen')">Reopen</button>
        <button class="m-btn ghost" v-if="tkT.can.stopRepeat" :disabled="tkd.busy" @click="tkAct('stop_repeat')">Stop repeating</button>
        <button class="m-btn ghost" v-if="tkT.can.wait&&!tkx.waitOpen" :disabled="tkd.busy" @click="tkx.waitOpen=true">Waiting for…</button>
        <button class="m-btn ghost" v-if="tkT.can.resume" :disabled="tkd.busy" @click="tkResume">Resume</button>
        <button class="m-btn ghost" v-if="tkT.can.cancel" :disabled="tkd.busy" @click="tkAct('cancel')">Cancel task</button></div>
      <form class="m-card tk-waitform" v-if="tkx.waitOpen&&tkT.can.wait" @submit.prevent="tkWait">
        <label class="m-field"><span>Who or what are you waiting for?</span><textarea v-model="tkx.waitNote" rows="2" maxlength="300" placeholder="e.g. Signed request from the Budget Office"></textarea></label>
        <div class="t-actions"><button type="button" class="m-btn ghost" @click="tkx.waitOpen=false;tkx.waitNote=''">Back</button><button class="m-btn primary" :disabled="!tkx.waitNote.trim()||tkd.busy">Mark as waiting</button></div></form>
      <h3 class="t-h">Comments</h3>
      <div class="d-bubble" v-for="c in tkT.comments" :key="c.id" :class="c.mine?'mine':'theirs'" :data-anchor="c.anchor||('c-'+c.id)"><div><b v-if="!c.mine">{{c.who}}<br></b><template v-for="(p,pi) in tkParts(c)" :key="pi"><span v-if="p.m" class="tk-at">{{p.t}}</span><template v-else>{{p.t}}</template></template></div>
        <div class="tk-files" v-if="c.files&&c.files.length"><template v-for="f in c.files" :key="f.id"><a v-if="f.image" class="tk-thumb" :href="f.url" target="_blank" rel="noopener"><img :src="f.url" :alt="f.name" loading="lazy"></a>
          <a v-else class="tk-file" :href="f.url+'&dl=1'" rel="noopener"><span class="tk-file-ic">{{/pdf/i.test(f.mime||f.name)?'PDF':'FILE'}}</span><span class="m-row-main"><span class="m-row-title">{{f.name}}</span><span class="m-row-sub">{{tkSize(f.size)}} · Download</span></span></a></template></div>
        <small>{{tkStamp(c.at)}}</small></div>
      <p class="m-hint" v-if="!tkT.comments.length">No comments yet.</p>
      <div class="tk-chips" v-if="tkx.files.length"><span class="tk-chip" v-for="c in tkx.files" :key="c.key" :class="{bad:c.error,ok:c.id}"><span class="tk-chip-n">{{c.name}}</span><small>{{c.error||(c.id?'Ready':c.pct+'%')}}</small><button type="button" @click="tkRemoveFile(c)" :aria-label="'Remove '+c.name">×</button></span></div>
      <div class="tk-at-list" v-if="tkx.at.length"><button type="button" class="m-row" v-for="p in tkx.at" :key="p.id" @mousedown.prevent @click="tkMentionPick(p)"><span class="d-ava">{{dmInitials(p.name)}}</span><span class="m-row-main"><span class="m-row-title">{{p.name}}</span><span class="m-row-sub">{{p.role}}</span></span></button></div>
      <form class="d-compose tk-compose" @submit.prevent="tkComment">
        <label class="tk-clip" v-if="tkT.can.attach!==false" aria-label="Attach a photo or PDF"><input type="file" accept="image/jpeg,image/png,image/webp,application/pdf,image/*" multiple @change="tkPickFiles">📎</label>
        <textarea ref="tkBox" v-model="tkd.text" rows="1" maxlength="2000" placeholder="Comment — type @ to mention" aria-label="Comment" @input="tkMentionScan" @click="tkMentionScan"></textarea><button class="m-btn primary" :disabled="(!tkd.text.trim()&&!tkx.files.some(c=>c.id))||tkd.busy">Send</button></form>
      <details class="t-hist" :open="tkx.hist" @toggle="tkx.hist=$event.target.open"><summary>History</summary><div class="m-row-sub" v-for="(a,i) in tkT.activity" :key="a.id||i" :data-anchor="a.anchor||(a.id?'a-'+a.id:null)">{{tkStamp(a.at)}} · {{a.who}} — {{a.what}}</div></details>
    </template>
  </section>
  <section v-else-if="route.name==='tkn'">
    <div class="m-err" v-if="tkn.error">{{tkn.error}}</div>
    <label class="m-field"><span>What needs to be done</span><input v-model="tkn.title" maxlength="300" autocomplete="off"></label>
    <div class="m-field"><span>Who will do it</span>
      <div class="m-card d-to" v-for="p in tkn.people" :key="p.id"><span class="d-ava">{{dmInitials(p.name)}}</span><span class="m-row-main"><span class="m-row-title">{{p.name}}</span><span class="m-row-sub">{{p.position}}<template v-if="p.canSignIn===false"> · no OG access yet</template></span></span><button class="m-link" @click="tkn.people=tkn.people.filter(x=>x.id!==p.id)">Remove</button></div>
      <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="tkn.q" @input="tkPeopleSoon" placeholder="Type a name" autocomplete="off"></div>
      <button class="m-row" v-for="p in tkHits" :key="p.id" @click="tkAddPerson(p)"><span class="d-ava">{{dmInitials(p.name)}}</span><span class="m-row-main"><span class="m-row-title">{{p.name}}</span><span class="m-row-sub">{{p.position}}</span></span></button>
      <button class="m-link" v-if="tk.me&&tk.me.hid&&!tkn.people.some(p=>p.id===tk.me.hid)" @click="tkAddPerson({id:tk.me.hid,name:tk.me.name+' (me)',position:'',canSignIn:true})">+ Myself</button></div>
    <div class="t-mode" v-if="tkn.people.length>1"><button :class="{on:tkn.mode==='shared'}" @click="tkn.mode='shared'"><b>One shared task</b><small>All {{tkn.people.length}} are collaborators</small></button><button :class="{on:tkn.mode==='each'}" @click="tkn.mode='each'"><b>One task each</b><small>{{tkn.people.length}} separate tasks</small></button></div>
    <div class="m-seg"><button :class="{on:!tkn.repeat}" @click="tkn.repeat=''">One time</button><button :class="{on:!!tkn.repeat}" @click="tkn.repeat=tkn.repeat||'daily'">Repeats</button></div>
    <label class="m-field" v-if="!tkn.repeat"><span>Due date</span><input type="date" v-model="tkn.due" :min="tk.today"></label>
    <template v-else>
      <label class="m-field"><span>Repeats</span><select v-model="tkn.repeat"><option v-for="(l,k) in tk.rules" :key="k" :value="k">{{l}}</option></select></label>
      <div class="t-days" v-if="tkn.repeat==='weekly'"><button v-for="d in TK_DOW" :key="d[0]" :class="{on:tkn.weekdays.includes(d[0])}" @click="tkToggleDay(d[0])">{{d[1]}}</button></div>
      <label class="m-field" v-if="tkn.repeat==='yearly'"><span>Month</span><select v-model.number="tkn.month"><option v-for="m in 12" :key="m" :value="m">{{new Date(2026,m-1,1).toLocaleDateString('en-PH',{month:'long'})}}</option></select></label>
      <label class="m-field" v-if="tkn.repeat==='monthly'||tkn.repeat==='yearly'"><span>Day of the month</span><input type="number" min="1" max="31" v-model.number="tkn.dayOfMonth"></label>
      <label class="m-field"><span>Starting</span><input type="date" v-model="tkn.start" :min="tk.today"></label>
      <label class="m-field"><span>Until (optional)</span><input type="date" v-model="tkn.end"></label>
    </template>
    <label class="m-field"><span>Time (optional)</span><input type="time" v-model="tkn.dueTime"></label>
    <label class="m-field"><span>Priority</span><select v-model.number="tkn.priority"><option :value="1">High</option><option :value="2">Normal</option><option :value="3">Low</option></select></label>
    <div class="m-field"><span>Sub-tasks (optional{{tkn.repeat?' — repeat with every occurrence':''}})</span>
      <div class="t-sub-edit" v-for="(x,i) in tkn.subtasks" :key="i"><input v-model="x.title" maxlength="300" :placeholder="'Sub-task '+(i+1)">
        <select v-model="x.assignee"><option value="">Anyone</option><option v-for="pp in tkn.people" :key="pp.id" :value="pp.id">{{mxFirst(pp.name)}}</option></select>
        <button class="m-link" @click="tkn.subtasks.splice(i,1)" aria-label="Remove">×</button></div>
      <button class="m-link" @click="tkn.subtasks.push({title:'',assignee:'',due:''})">+ Add a sub-task</button></div>
    <label class="m-field"><span>Details (optional)</span><textarea v-model="tkn.notes" rows="3" maxlength="4000"></textarea></label>
    <label class="m-field"><span>Link (optional — no uploads)</span><input v-model="tkn.link" placeholder="https://…" inputmode="url"></label>
    <p class="m-hint">Not done by the end of its due day = missed; you and the division head are alerted.</p>
    <button class="m-btn primary wide" :disabled="tkn.busy" @click="tkCreate">{{tkn.busy?'Assigning…':tkn.people.length>1&&tkn.mode==='each'?'Assign '+tkn.people.length+' tasks':'Assign'}}</button>
  </section>
  <section v-else-if="route.name==='tkc'">
    <div class="t-range"><label>From <input type="date" v-model="tkc.from" @change="loadTkComp"></label><label>To <input type="date" v-model="tkc.to" @change="loadTkComp"></label></div>
    <p class="m-hint" v-if="tkc.busy&&!tkc.data">Computing…</p>
    <template v-if="tkc.data">
      <div class="t-kpis"><div><b>{{tkc.data.total.rate===null?'—':tkc.data.total.rate+'%'}}</b><span>On time</span></div><div><b>{{tkc.data.total.late}}</b><span>Late</span></div><div class="bad"><b>{{tkc.data.total.missed}}</b><span>Missed</span></div><div><b>{{tkc.data.total.pending}}</b><span>To do</span></div></div>
      <p class="m-hint">For {{tkc.data.scope}} · rate = on time ÷ (on time + late + missed)</p>
      <div class="m-card t-person" v-for="p in tkc.data.people" :key="p.id"><div class="t-person-top"><b>{{p.name}}</b><span>{{p.rate===null?'nothing due':p.rate+'%'}}</span></div>
        <div class="t-bar"><span :style="{width:(p.rate||0)+'%'}" :class="{low:p.rate!==null&&p.rate<70}"></span></div>
        <div class="m-row-sub">{{p.ontime}} on time · {{p.late}} late · {{p.missed}} missed · {{p.pending}} to do</div></div>
      <p class="m-hint" v-if="!tkc.data.people.length">No tasks were due in this period.</p>
    </template>
  </section>
  <section v-else-if="route.name==='dmsg'">
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dmm.q" @input="dmChatSearch" placeholder="People, documents, messages" enterkeyhint="search" autocomplete="off"></div>
    <div class="m-bar"><span>{{dmm.busy&&!dmm.rows.length?'Loading…':'Conversations'}}</span><button class="m-link" @click="dmm.code='';go('dmsg/new')">+ New message</button></div>
    <button class="m-row d-conv" v-for="c in dmm.rows" :key="c.id" :class="{unread:c.unread>0}" @click="go('dmsg/'+c.id)">
      <span class="d-ava">{{dmInitials(c.name)}}</span>
      <span class="m-row-main"><span class="m-row-title">{{c.name||'—'}}<em class="d-kind" v-if="c.code">{{c.code}}</em></span><span class="m-row-sub">{{c.lastMine?'You: ':''}}{{c.last}}</span></span>
      <span class="d-conv-side"><small>{{utcStamp(c.at)}}</small><b v-if="c.unread" class="d-unread">{{c.unread}}</b></span>
    </button>
    <button class="m-more" v-if="dmm.more" @click="loadPhoneChats(dmm.page+1)" :disabled="dmm.busy">Load more</button>
    <p class="m-hint" v-if="!dmm.busy&&!dmm.rows.length">No conversations yet. Follow-ups and messages about documents appear here.</p>
  </section>
  <section v-else-if="route.name==='dmsgt'" class="d-chat">
    <button class="d-chat-doc" v-if="dmm.cur.code" @click="go('dt/'+dmm.cur.code)">About {{dmm.cur.code}} ›</button>
    <div class="d-bubbles" ref="dmBubbles">
      <div v-for="m in dmm.msgs" :key="m.id" class="d-bubble" :class="m.mine?'mine':'theirs'"><div>{{m.text}}</div><small>{{utcStamp(m.at)}}</small></div>
      <p class="m-hint" v-if="dmm.loading">Loading…</p>
    </div>
    <form class="d-compose" @submit.prevent="sendPhoneMessage"><textarea v-model="dmm.text" rows="1" maxlength="2000" placeholder="Message" aria-label="Message"></textarea>
      <button class="m-btn primary" :disabled="!dmm.text.trim()||dmm.sending" aria-label="Send">Send</button></form>
  </section>
  <section v-else-if="route.name==='dmsgn'">
    <p class="m-hint">To anyone with a DMTS account — every office that signs in to DMTS with HRMIS.</p>
    <div class="m-card d-to" v-if="dmm.to"><span class="d-ava">{{dmInitials(dmm.to.name)}}</span><span class="m-row-main"><span class="m-row-title">{{dmm.to.name}}</span><span class="m-row-sub">{{dmm.to.office}}</span></span><button class="m-link" @click="dmm.to=null">Change</button></div>
    <template v-else>
      <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dmm.pq" @input="dmPeopleSoon" placeholder="Name or office" autocomplete="off"></div>
      <button class="m-row" v-for="p in dmm.people" :key="p.id" @click="dmm.to=p;dmm.people=[]"><span class="d-ava">{{dmInitials(p.name)}}</span><span class="m-row-main"><span class="m-row-title">{{p.name}}</span><span class="m-row-sub">{{p.office}}</span></span></button>
    </template>
    <label class="m-field"><span>About document (optional)</span><input v-model="dmm.code" placeholder="Tracking number" autocomplete="off"></label>
    <label class="m-field"><span>Message</span><textarea v-model="dmm.first" rows="4" maxlength="2000"></textarea></label>
    <button class="m-btn primary wide" :disabled="!dmm.to||!dmm.first.trim()||dmm.sending" @click="startPhoneConversation">{{dmm.sending?'Sending…':'Send'}}</button>
  </section>

  <section v-else-if="route.name==='dt'" class="m-rec d-doc">
    <div class="m-err" v-if="dmd.error" role="alert">{{dmd.error}} <button class="m-link" @click="openDmDoc(dmd.code)">Try again</button></div>
    <div v-if="dmd.busy&&!dmd.data" class="m-skel"><i></i><i></i><i></i></div>
    <template v-for="D in (dmd.data?[dmd.data]:[])" :key="D.code">
      <div class="dm-notice" :class="dmNotice.tone" v-if="dmNotice&&dmNotice.codes.indexOf(D.code)>-1" role="status"><b>✓ {{dmNotice.title}}</b><span>{{dmNotice.detail}}</span><span v-for="m in dmNotice.failed" :key="m">{{m}}</span><button class="m-link" @click="dmNotice=null">Dismiss</button></div>
      <div class="m-rec-head">
        <span class="m-chip" :class="dmTone(D.status)">{{dmStatus(D.status)}}</span> <span class="m-chip gray" v-if="D.kind==='office_document'">Other document</span> <span class="m-chip red" v-if="D.rejected">Rejected</span>
        <h2 class="d-code">{{D.code}}</h2>
        <button class="dm-star" :class="{on:D.watched}" @click="dmWatch(D)" :aria-pressed="!!D.watched" :aria-label="D.watched?'Stop watching':'Watch this document'">{{D.watched?'★':'☆'}}<small>{{D.watched?'Watching':'Watch'}}</small></button>
        <p>{{D.type}}<template v-if="D.payee"> · {{D.payee}}</template></p>
        <div class="m-amounts" v-if="D.amount!==null"><div><small>Amount</small><b>{{pesos(D.amount)}}</b></div></div>
      </div>
      <div class="d-now" :class="{here:D.here, tome:D.toMe, done:D.done}">
        <template v-if="D.done">Completed<template v-if="D.completedAt"> · {{local(D.completedAt)}}</template></template>
        <template v-else-if="D.here">In your office · {{D.office}}</template>
<template v-else-if="D.office">Currently with {{dmOffName(D.office)}}</template>
        <template v-else-if="D.status==='IN_TRANSIT'">On the way to {{D.dest||'—'}}<b v-if="D.toMe"> · your office — receive it when it arrives</b></template>
        <template v-else-if="D.status==='FLOATING'">Floating — any office can receive it</template>
        <template v-else>{{dmStatus(D.status)}}</template>
      </div>
      <ol class="d-steps"><li v-for="(st,i) in D.steps" :key="i" :class="i<D.step||(D.done&&i===D.step)?'done':i===D.step?'now':''"><i></i><span>{{st}}</span><small v-if="i===1&&D.step===1&&D.office">at {{D.office}}</small><small v-if="st==='Cheque'&&D.cheque">{{D.cheque}}</small></li></ol>
      <div class="m-card"><dl class="m-dl">
        <template v-if="D.purpose"><dt>{{D.kind==='ticket'?'Purpose':'Title'}}</dt><dd class="m-pre">{{D.purpose}}</dd></template>
        <template v-for="r in D.refs" :key="r[0]"><dt>{{r[0]}}</dt><dd class="m-pre">{{r[1]}}</dd></template>
        <dt>Created</dt><dd>{{local(D.createdAt)}}</dd>
      </dl></div>
      <div class="dm-note" v-if="D.restricted">Details hidden — your office is not on this route. Only the status and where it is are shown.</div>
      <div class="dm-move dm-box" v-if="D.move">{{D.move}}</div>
      <div class="dm-warn dm-box" v-if="D.warn">{{D.warn}}</div>
      <div class="dm-remind" v-if="D.reminder||(D.can&&D.can.remind)||D.remindWhy">
        <p v-if="D.reminder">Reminder sent to {{D.reminder.to}} by {{D.reminder.by}} · {{local(D.reminder.at)}}<template v-if="D.reminder.people"> · {{D.reminder.people}} notified</template></p>
        <button class="m-btn" v-if="D.can&&D.can.remind" @click="dmRemindGo(D)">Remind {{D.remindTo||'the office'}}</button>
        <p class="m-small" v-else-if="D.remindWhy&&!D.reminder">{{D.remindWhy}}</p>
      </div>
      <template v-for="J in (dmJr.code===D.code&&dmJr.data&&dmJrHops(dmJr.data).length?[dmJr.data]:[])" :key="'j'+D.code">
        <h2 class="m-h2">Journey</h2>
        <div class="m-card dm-jr">
          <p class="dm-jr-pos" v-if="J.position&&J.expected&&J.expected.path">Step {{J.position.step}} of {{J.position.of}}: {{J.expected.path.join(' → ')}}</p>
          <p class="m-small" v-if="J.text">{{J.text}}</p>
          <ol class="dm-hops"><li v-for="(h,k) in J.hops" :key="k" :class="{open:h.open}"><b>{{h.office}}</b><span>{{h.open?'so far ':''}}{{minutesLabel(h.minutes)}}</span></li></ol>
          <p class="m-small" v-if="J.totalDays!==undefined&&J.totalDays!==null">{{J.totalDays}} day{{J.totalDays==1?'':'s'}} in all<template v-if="J.usual&&J.usual.days"> · usually {{J.usual.days}} days<b v-if="J.usual.late"> · longer than usual</b></template></p>
        </div>
      </template>
      <h2 class="m-h2">Route</h2>
      <div class="m-card"><ol class="d-tl">
        <li v-for="(h,i) in D.history" :key="i" :data-anchor="h.id?'r-'+h.id:null" :class="['a-'+h.action.toLowerCase(), dmHereNow(h,i,D)?'now':'']">
          <div class="d-tl-t"><b>{{dmAction(h,i,D.history)}}</b><span class="m-chip teal" v-if="dmHereNow(h,i,D)">Here now</span></div>
          <div class="d-tl-route" v-if="h.action==='OUTGOING'||h.action==='OUT'">{{h.office||'—'}} → {{h.dest||'Floating'}}</div>
          <div class="d-tl-m"><span v-if="h.by">{{h.by}}</span><span>{{local(h.at)}}</span><span class="d-age" :class="ageCls(h.minutes)" v-if="h.minutes>0" title="Time at this office">{{minutesLabel(h.minutes)}}{{h.live?' so far':''}}</span></div>
          <div class="d-tl-r" v-if="dmShowRemark(h)">{{h.remarks}}</div>
        </li>
      </ol><p class="m-hint" v-if="!D.history.length">No route yet.</p></div>
      <a class="m-desk" :href="'dmts/slip.php?codes='+encodeURIComponent(D.code)" target="_blank" rel="noopener"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg>Print slip</a>
      <a class="m-desk" v-if="dm.me&&dm.me.trackUrl" :href="dm.me.trackUrl+encodeURIComponent(D.code)" target="_blank" rel="noopener"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg>Open in DMTS</a>
      <div class="m-dock" v-if="D.can.receive||D.can.send||D.can.remark||D.can.complete||dmCanFollow(D)">
        <button class="m-btn primary" v-if="D.can.receive" @click="dmReceive([D.code], D)">Receive</button>
        <button class="m-btn primary" v-if="D.can.send" @click="dmSend([D.code])">Send…</button>
        <button class="m-btn" v-if="D.can.remark" @click="dmRemark(D)">Remark</button>
        <button class="m-btn" v-if="dmCanFollow(D)" @click="dmFollowUp(D.code)">Follow up</button>
        <button class="m-btn" v-if="D.can.complete" @click="dmComplete(D)">Complete</button>
      </div>
    </template>
  </section>

  <!-- ======================================================= TODAY (Governor / EA management list) -->
  <section v-else-if="route.name==='today'" class="td-page">
    <div class="m-bar"><span>{{td.data?td.data.date:''}}</span><button class="m-btn" @click="tdLoad(true)" :disabled="td.busy">{{td.busy?'Loading…':'Refresh'}}</button></div>
    <div class="m-err" v-if="td.error" role="alert">{{td.error}}</div>
    <div v-if="td.busy&&!td.data" class="m-skel"><i></i><i></i><i></i></div>
    <template v-for="T in (td.data?[td.data]:[])" :key="'td'">
      <h2 class="m-h2">Urgent tasks</h2>
      <p class="m-hint" v-if="!T.tasks||!T.tasks.available">Tasks are not available.</p>
      <p class="m-hint" v-else-if="!tdTaskGroups().length">No overdue, due-today, missed or waiting tasks.</p>
      <div class="m-card td-grp" v-for="x in tdTaskGroups()" :key="x.k">
        <div class="td-gh"><b>{{x.l}}</b><span class="td-n">{{x.g.count}}</span></div>
        <button class="m-row td-row" v-for="t in x.g.rows" :key="x.k+t.id" @click="go('tk/'+t.id)">
          <span class="m-row-main"><span class="m-row-title">{{t.title}}</span><span class="m-row-sub">{{t.assignee}}<template v-if="t.due"> · due {{t.due}}</template><template v-if="t.project"> · {{t.project}}</template></span>
            <span class="dm-warn" v-if="t.waiting">Waiting: {{t.waiting.note}}</span></span></button>
      </div>
      <template v-if="T.documents&&T.documents.available">
        <h2 class="m-h2">Documents<template v-if="T.documents.offices"> · {{T.documents.offices.join(', ')}}</template></h2>
        <div class="td-stats"><div><b>{{T.documents.held}}</b><small>in office</small></div><div><b>{{T.documents.expected&&T.documents.expected.incoming!==null?T.documents.expected.incoming:'—'}}</b><small>expected today</small></div><div><b>{{T.documents.expected&&T.documents.expected.sentToday!==null?T.documents.expected.sentToday:'—'}}</b><small>sent today</small></div></div>
        <div class="m-card"><div class="td-gh"><b>Oldest in office</b></div>
          <button class="m-row td-row" v-for="r in T.documents.oldest" :key="'o'+r.code" @click="go('dt/'+r.code)"><span class="m-row-main"><span class="m-row-title"><span class="d-code">{{r.code}}</span></span><span class="m-row-sub">{{r.type}}<template v-if="r.holder"> · {{r.holder}}</template></span></span><span class="d-age bad">{{minutesLabel(r.minutes)}}</span></button>
          <p class="m-hint" v-if="!T.documents.oldest.length">Nothing held.</p></div>
        <div class="m-card"><div class="td-gh"><b>Money waiting</b><span class="td-amt">{{pesos(T.documents.moneyTotal||0)}} · {{T.documents.moneyDocs||0}} docs</span></div>
          <button class="m-row td-row" v-for="r in T.documents.money" :key="'m'+r.code" @click="go('dt/'+r.code)"><span class="m-row-main"><span class="m-row-title"><span class="d-code">{{r.code}}</span> · {{pesos(r.amount)}}</span><span class="m-row-sub">{{r.payee}}<template v-if="r.where"> · {{r.where}}</template></span></span></button></div>
      </template>
      <div class="m-warn" v-else-if="T.documents&&T.documents.error">{{T.documents.error}}</div>
    </template>
  </section>

  <!-- ======================================================= DOCUMENT INSIGHTS (read-only, light) -->
  <!-- ======================================================= DMTS v3.29 parity: new document, payee, analytics, reports, administration, slips -->
  <section v-else-if="route.name==='dmnew'" class="dm-new">
    <div class="m-err" v-if="dmn&&dmn.error" role="alert">{{dmn.error}}</div>
    <div class="m-card dm-box" v-if="dmn&&dmn.created"><b>Created: {{dmn.created}}</b><p class="m-small">It is now in {{(dmApi&&dmApi.display)||'your office'}}, ready to send.</p><button class="m-btn primary wide" @click="go('dt/'+dmn.created)">Open it</button></div>
    <form v-if="dmn" class="m-form" @submit.prevent="dmNewReview">
      <div class="m-seg m-seg-scroll d-tabs"><button type="button" v-for="k in [['pr','Purchase Request'],['travel','Travel reimbursement'],['other','Other document']]" :key="k[0]" :class="{on:dmn.kind===k[0]}" @click="dmn.kind=k[0];dmn.files={};dmn.error=''">{{k[1]}}</button></div>
      <template v-if="dmn.kind==='pr'">
        <label class="m-field"><span>Amount <i>optional</i></span><input v-model="dmn.f.amount" inputmode="decimal" placeholder="0.00" autocomplete="off"></label>
        <label class="m-field"><span>Purpose</span><textarea v-model="dmn.f.purpose" rows="3"></textarea></label>
        <div class="m-field"><span>Files: all three are required · PDF, JPG or PNG · up to 5 MB each</span>
          <label class="m-btn dm-file" v-for="f in dmNewFiles('pr')" :key="f[0]" :class="{ok:dmn.files[f[0]]}"><span>{{f[1]}}</span><small>{{dmn.files[f[0]]?dmn.files[f[0]].name:'Choose a file'}}</small><input type="file" accept="application/pdf,image/jpeg,image/png" hidden @change="dmNewPick(f[0],$event)"></label></div>
      </template>
      <template v-if="dmn.kind==='travel'">
        <div class="dm-dates"><label class="m-field"><span>Travel from date</span><input type="date" v-model="dmn.f.travel_from_date"></label><label class="m-field"><span>Travel to date</span><input type="date" v-model="dmn.f.travel_to_date"></label></div>
        <label class="m-field"><span>Reason for travel</span><select v-model="dmn.f.reason_for_travel"><option value="" disabled>Choose…</option><option v-for="r in ((dmApi&&dmApi.reasons)||[])" :key="r" :value="r">{{r}}</option></select></label>
        <label class="m-field" v-if="dmn.f.reason_for_travel==='Other'"><span>Other reason</span><input v-model="dmn.f.reason_other" autocomplete="off"></label>
        <label class="m-field"><span>Title of conference, meeting or activity</span><input v-model="dmn.f.title_activity" autocomplete="off"></label>
        <div class="dm-dates"><label class="m-field"><span>Travel from</span><input v-model="dmn.f.from_citymun_desc" placeholder="City / municipality" autocomplete="off"></label><label class="m-field"><span>Travel to</span><input v-model="dmn.f.to_citymun_desc" placeholder="City / municipality" autocomplete="off"></label></div>
        <label class="m-field"><span>Source of fund</span><select v-model="dmn.f.fundId"><option value="">—</option><option v-for="o in ((dmApi&&dmApi.funds)||[])" :key="o.id" :value="o.id">{{o.name}}<template v-if="o.ab"> ({{o.ab}})</template></option></select></label>
        <label class="m-field"><span>Amount</span><input v-model="dmn.f.amount" inputmode="decimal" placeholder="0.00" autocomplete="off"></label>
        <div class="m-field"><span>Payee · pick an employee, or type a name</span>
          <input v-model="dmn.f.payee" @input="dmNewPayeeSoon" placeholder="Type at least 2 letters" autocomplete="off">
          <div class="dm-hits" v-if="dmn.hits.length"><button type="button" class="m-row" v-for="h in dmn.hits" :key="h.id" @click="dmNewPickPayee(h)"><span class="m-row-main"><span class="m-row-title">{{h.name}}</span></span></button></div></div>
        <label class="m-field"><span>Purpose / description</span><textarea v-model="dmn.f.purpose" rows="2"></textarea></label>
        <div class="m-field"><span>Optional files · PDF, JPG or PNG · up to 5 MB each</span>
          <label class="m-btn dm-file" v-for="f in dmNewFiles('travel')" :key="f[0]" :class="{ok:dmn.files[f[0]]}"><span>{{f[1]}}</span><small>{{dmn.files[f[0]]?dmn.files[f[0]].name:'Choose a file'}}</small><input type="file" accept="application/pdf,image/jpeg,image/png" hidden @change="dmNewPick(f[0],$event)"></label></div>
      </template>
      <template v-if="dmn.kind==='other'">
        <label class="m-field"><span>Document type</span><input v-model="dmn.f.document_type" list="dm-doc-types" placeholder="Letter, Memorandum, Request…" autocomplete="off"><datalist id="dm-doc-types"><option v-for="t in ['Letter','Memorandum','Request','Report','Endorsement','Invitation','Certification','Resolution','Ordinance','Contract']" :key="t" :value="t"></option></datalist></label>
        <label class="m-field"><span>Document no. <i>optional</i></span><input v-model="dmn.f.document_number" autocomplete="off"></label>
        <label class="m-field"><span>Title</span><input v-model="dmn.f.document_title" autocomplete="off"></label>
        <label class="m-field"><span>Requested action</span><input v-model="dmn.f.requested_action" placeholder="For signature, For approval, For information…" autocomplete="off"></label>
        <label class="m-field"><span>Deadline</span><input type="date" v-model="dmn.f.deadline_date"></label>
        <label class="m-field"><span>Contact person</span><input v-model="dmn.f.contact_person" autocomplete="off"></label>
        <label class="m-field"><span>Contact number</span><input v-model="dmn.f.contact_number" inputmode="tel" autocomplete="off"></label>
        <label class="m-field"><span>Description</span><textarea v-model="dmn.f.description" rows="2"></textarea></label>
        <label class="m-field"><span>Remarks <i>written on the first route line</i></span><input v-model="dmn.f.remarks" autocomplete="off"></label>
      </template>
      <button class="m-btn primary wide" type="submit">Review</button>
      <p class="m-small">Nothing is created until you confirm on the next screen.</p>
    </form>
  </section>

  <section v-else-if="route.name==='dmpay'" class="dm-pay">
    <form class="dm-sbar" @submit.prevent="dmPaySearch"><label class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dmPay.q" @input="dmPaySoon" placeholder="Payee name" enterkeyhint="search" autocomplete="off" aria-label="Payee name"></label></form>
    <div class="d-filters"><button type="button" v-for="p in [30,90,180,365]" :key="p" class="m-chip" :class="{blue:dmPay.period===p}" @click="dmPay.period=p;dmPaySearch()">Last {{p}} days</button><button type="button" class="m-chip" :class="{blue:dmPay.exact}" @click="dmPay.exact=!dmPay.exact;dmPaySearch()">Exact name</button></div>
    <p class="m-hint" v-if="!dmPay.data&&!dmPay.busy&&!dmPay.error">Type at least 2 letters of the payee’s name. Only documents whose route includes your office are listed, unless you are a DMTS administrator.</p>
    <div class="m-err" v-if="dmPay.error" role="alert">{{dmPay.error}}</div>
    <div class="m-skel" v-if="dmPay.busy&&!dmPay.data"><i></i><i></i></div>
    <template v-if="dmPay.data">
      <div class="td-stats"><div><b>{{dmPay.data.totals.docs||0}}</b><small>documents</small></div><div><b>{{pesos(dmPay.data.totals.amount||0)}}</b><small>total</small></div><div><b>{{pesos(dmPay.data.totals.open||0)}}</b><small>open</small></div><div><b>{{pesos(dmPay.data.totals.done||0)}}</b><small>completed</small></div></div>
      <p class="m-hint" v-if="dmPay.data.note">{{dmPay.data.note}}</p>
      <template v-if="dmPay.data.payees.length"><h2 class="m-h2">Payees</h2>
        <div class="m-card"><div class="m-row dm-ins-row" v-for="(p,i) in dmPay.data.payees" :key="'p'+i"><span class="m-row-main"><span class="m-row-title">{{p.name}}</span></span><b>{{p.docs}} docs</b></div></div></template>
      <h2 class="m-h2">Documents</h2>
      <div class="m-card"><button class="m-row d-row" v-for="r in dmPay.data.rows" :key="r.kind+r.code" @click="go('dt/'+r.code)"><span class="m-row-main"><span class="m-row-title"><span class="d-code">{{r.code}}</span></span><span class="m-row-sub">{{r.type}}<template v-if="r.payee"> · {{r.payee}}</template><template v-if="r.amount!==null&&r.amount!==undefined"> · {{pesos(r.amount)}}</template></span><span class="d-purpose" v-if="r.purpose">{{r.purpose}}</span><span class="d-where">{{r.where}}</span></span><span class="m-chip" :class="dmTone(r.status)">{{dmStatus(r.status)}}</span></button></div>
      <p class="m-hint" v-if="!dmPay.data.rows.length">No documents for this payee in the period.</p>
    </template>
  </section>

  <section v-else-if="route.name==='dmslip'" class="dm-slip">
    <p class="m-hint">Tracking slips with a QR code, the same as DMTS slips. Type or scan tracking numbers (one per line), or add the documents of your office that are ready for release.</p>
    <label class="m-field"><span>Tracking numbers</span><textarea v-model="dmSlip.text" rows="6" placeholder="OG-P-261007-014" autocapitalize="characters" autocorrect="off" spellcheck="false"></textarea></label>
    <div class="dm-quick"><button class="m-btn" :disabled="dmSlip.busy" @click="dmSlipAdd">{{dmSlip.busy?'Loading…':'Add my documents for release'}}</button><button class="m-btn ghost" @click="dmSlip.text=''">Clear</button></div>
    <div class="m-err" v-if="dmSlip.error" role="alert">{{dmSlip.error}}</div>
    <a class="m-btn primary wide" v-if="dmSlipCodes().length" :href="dmSlipUrl()" target="_blank" rel="noopener">Print {{dmSlipCodes().length}} slip{{dmSlipCodes().length===1?'':'s'}}</a>
  </section>

  <section v-else-if="route.name==='dmrep'" class="dm-rep">
    <div class="m-seg m-seg-scroll d-tabs" v-if="dmRepTabs(dmRep.kind).length"><button v-for="t in dmRepTabs(dmRep.kind)" :key="t[0]" :class="{on:dmRep.tab===t[0]}" @click="go('dmrep/'+dmRep.kind+'/'+t[0])">{{t[1]}}</button></div>
    <div class="dm-dates" v-if="dmRepDated()"><label class="m-field"><span>From</span><input type="date" v-model="dmRep.from" @change="dmRepLoad"></label><label class="m-field"><span>To</span><input type="date" v-model="dmRep.to" @change="dmRepLoad"></label></div>
    <div class="m-err" v-if="dmRep.error" role="alert">{{dmRep.error}}</div>
    <div class="m-skel" v-if="dmRep.busy&&!dmRep.data"><i></i><i></i></div>
    <template v-if="dmRep.data">
      <h2 class="m-h2">{{dmRepLabel()}}</h2>
      <p class="m-hint" v-if="dmRep.data.note">{{dmRep.data.note}}</p>
      <div class="m-card"><div class="m-row dm-ins-row" v-for="(it,i) in dmRepItems(dmRep.data.columns, dmRep.data.rows)" :key="'r'+i"><span class="m-row-main"><span class="m-row-title">{{it.t}}</span><span class="m-row-sub"><span class="dm-kv" v-for="x in it.m" :key="x[0]">{{x[0]}} <b>{{x[1]}}</b></span></span></span></div></div>
      <p class="m-hint" v-if="!dmRep.data.rows||!dmRep.data.rows.length">Nothing in this period.</p>
      <template v-if="dmRep.data.detail&&dmRep.data.detail.length"><h2 class="m-h2">Documents</h2>
        <div class="m-card"><button class="m-row d-row" v-for="(it,i) in dmRepItems(dmRep.data.detailColumns, dmRep.data.detail)" :key="'d'+i" @click="go('dt/'+it.link)"><span class="m-row-main"><span class="m-row-title"><span class="d-code">{{it.t}}</span></span><span class="m-row-sub"><span class="dm-kv" v-for="x in it.m" :key="x[0]">{{x[0]}} <b>{{x[1]}}</b></span></span></span></button></div></template>
    </template>
  </section>

  <section v-else-if="route.name==='dmadm'" class="dm-adm">
    <div class="m-seg m-seg-scroll d-tabs"><button v-for="t in [['dashboard','Dashboard'],['users','Users'],['offices','Offices'],['audit','Audit log'],['indexes','Indexing']]" :key="t[0]" :class="{on:dmAdm.tab===t[0]}" @click="go('dmadm/'+t[0])">{{t[1]}}</button></div>
    <div class="m-err" v-if="dmAdm.error" role="alert">{{dmAdm.error}}</div>
    <div class="m-skel" v-if="dmAdm.busy&&!dmAdm.stats&&!dmAdm.rows.length&&!dmAdm.offices&&!dmAdm.idx"><i></i><i></i></div>
    <template v-if="dmAdm.tab==='dashboard'&&dmAdm.stats">
      <div class="td-stats"><div v-for="s in dmAdmStatList()" :key="s[0]"><b>{{s[1]||0}}</b><small>{{s[0]}}</small></div></div></template>
    <template v-if="dmAdm.tab==='users'">
      <form class="dm-sbar" @submit.prevent="dmAdmLoad(1)"><label class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dmAdm.q" placeholder="Name, username, office" enterkeyhint="search" autocomplete="off" aria-label="Search users"></label></form>
      <div class="d-filters"><button type="button" v-for="f in [['','All'],['active','Active'],['inactive','Inactive'],['admins','Administrators']]" :key="f[0]" class="m-chip" :class="{blue:dmAdm.filter===f[0]}" @click="dmAdm.filter=f[0];dmAdmLoad(1)">{{f[1]}}</button></div>
      <div class="m-card"><button class="m-row d-row" v-for="u in dmAdm.rows" :key="u.id" @click="dmAdmEdit(u)"><span class="m-row-main"><span class="m-row-title">{{u.name}}</span><span class="m-row-sub">{{u.username}} · {{u.office}}<template v-if="u.department"> · {{u.department}}</template></span><span class="m-row-sub" v-if="u.position">{{u.position}}<template v-if="u.sub"> · Sub office {{u.sub}}</template></span></span><span class="m-chip" :class="u.active?'green':'gray'">{{u.active?'Active':'Inactive'}}</span><span class="m-chip teal" v-if="u.admin">Admin</span></button></div>
      <p class="m-hint" v-if="!dmAdm.busy&&!dmAdm.rows.length">No users match.</p>
      <button class="m-more" v-if="dmAdm.more" @click="dmAdmLoad(dmAdm.page+1)" :disabled="dmAdm.busy">{{dmAdm.busy?'Loading…':'Load more'}}</button>
    </template>
    <template v-if="dmAdm.tab==='offices'&&dmAdm.offices">
      <h2 class="m-h2">Offices</h2>
      <div class="m-card"><div class="m-row dm-ins-row" v-for="o in dmAdm.offices.main" :key="'m'+o.ab"><span class="m-row-main"><span class="m-row-title">{{o.name}}</span><span class="m-row-sub">{{o.ab}} · {{o.users}} users</span></span><span class="m-chip" :class="o.active?'green':'gray'">{{o.active?'Active':'Inactive'}}</span></div></div>
      <h2 class="m-h2">Sub-offices</h2>
      <div class="m-card"><div class="m-row dm-ins-row" v-for="o in dmAdm.offices.sub" :key="'s'+o.ab"><span class="m-row-main"><span class="m-row-title">{{o.name}}</span><span class="m-row-sub">{{o.ab}}<template v-if="o.type"> · {{o.type}}</template> · {{o.users}} users</span></span><span class="m-chip" :class="o.active?'green':'gray'">{{o.active?'Active':'Inactive'}}</span></div>
        <p class="m-hint" v-if="!dmAdm.offices.sub.length">No sub-offices.</p></div>
    </template>
    <template v-if="dmAdm.tab==='audit'">
      <div class="d-filters"><button type="button" class="m-chip" :class="{blue:dmAdm.kind==='admin'}" @click="dmAdm.kind='admin';dmAdmLoad(1)">Administration</button><button type="button" class="m-chip" :class="{blue:dmAdm.kind==='logins'}" @click="dmAdm.kind='logins';dmAdmLoad(1)">Sign-ins</button></div>
      <form class="dm-sbar" @submit.prevent="dmAdmLoad(1)"><label class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dmAdm.q" placeholder="Search the log" enterkeyhint="search" autocomplete="off" aria-label="Search the log"></label></form>
      <div class="m-card"><div class="m-row dm-ins-row" v-for="(a,i) in dmAdm.rows" :key="i"><span class="m-row-main"><span class="m-row-title">{{a.what||(a.ok?'Signed in':'Sign-in failed')}}<template v-if="a.target"> · {{a.target}}</template></span><span class="m-row-sub">{{a.who}} · {{a.at}}<template v-if="a.ip"> · {{a.ip}}</template></span><span class="dm-hidden" v-if="a.details">{{a.details}}</span></span></div></div>
      <p class="m-hint" v-if="!dmAdm.busy&&!dmAdm.rows.length">Nothing in the log.</p>
      <button class="m-more" v-if="dmAdm.more" @click="dmAdmLoad(dmAdm.page+1)" :disabled="dmAdm.busy">{{dmAdm.busy?'Loading…':'Load more'}}</button>
    </template>
    <template v-if="dmAdm.tab==='indexes'&&dmAdm.idx">
      <p class="m-hint">{{dmAdm.idx.present}} of {{dmAdm.idx.indexes.length}} recommended indexes are in place.</p>
      <div class="m-card"><div class="m-row dm-ins-row" v-for="x in dmAdm.idx.indexes" :key="x.name"><span class="m-row-main"><span class="m-row-title">{{x.name}}</span></span><span class="m-chip" :class="x.present?'green':'orange'">{{x.present?'In place':'Missing'}}</span></div></div>
      <h2 class="m-h2">Table sizes</h2>
      <div class="m-card"><div class="m-row dm-ins-row" v-for="t in dmAdm.idx.tables" :key="t.table"><span class="m-row-main"><span class="m-row-title">{{t.table}}</span></span><b>{{t.rows}}</b></div></div>
    </template>
  </section>

  <section v-else-if="route.name==='dmins'" class="dm-ins">
    <div class="m-seg m-seg-scroll d-tabs"><button v-for="t in dmInsTabList()" :key="t[0]" :class="{on:dmIns.tab===t[0]}" @click="dmInsSet(t[0])">{{t[1]}}</button></div>
    <div class="d-filters"><button type="button" v-for="p in ((dmIns.init&&dmIns.init.periods)||[30,90,180,365])" :key="p" class="m-chip" :class="{blue:dmIns.period===p}" @click="dmInsPeriod(p)">Last {{p}} days</button></div>
    <div class="m-bar"><span>{{dmInsTitle()}}</span><button class="m-btn" @click="dmInsTabLoad(true)" :disabled="dmIns.busy">{{dmIns.busy?'Loading…':'Refresh'}}</button></div>
    <div class="m-err" v-if="dmIns.error" role="alert">{{dmIns.error}}</div>
    <div class="m-skel" v-if="dmIns.busy&&!dmInsCur()"><i></i><i></i></div>
    <template v-if="dmIns.tab==='money'&&dmInsCur()"><div class="td-stats"><div><b>{{pesos(dmInsCur().total||0)}}</b><small>{{dmInsCur().docs||0}} documents</small></div></div></template>
    <div class="m-card" v-if="dmInsCur()"><template v-for="(it,i) in dmInsItems(dmInsCur(), dmIns.tab)" :key="dmIns.tab+i">
      <button v-if="it.link" class="m-row d-row" @click="go('dt/'+it.link)"><span class="m-row-main"><span class="m-row-title"><span class="d-code">{{it.t}}</span></span><span class="m-row-sub"><span class="dm-kv" v-for="x in it.m" :key="x[0]">{{x[0]}} <b>{{x[1]}}</b></span></span></span></button>
      <div v-else class="m-row dm-ins-row"><span class="m-row-main"><span class="m-row-title">{{it.t}}</span><span class="m-row-sub"><span class="dm-kv" v-for="x in it.m" :key="x[0]">{{x[0]}} <b>{{x[1]}}</b></span></span></span></div>
    </template></div>
    <p class="m-hint" v-if="dmInsCur()&&!dmInsItems(dmInsCur(), dmIns.tab).length">Nothing here for this period.</p>
    <p class="m-hint" v-if="dmInsCur()&&dmInsCur().note">{{dmInsCur().note}}</p>
    <p class="m-hint">Journey: open a document and tap Journey on its screen. For a payee, use Payee lookup.</p>
  </section>

  <!-- ======================================================= ALERTS -->
  <section v-else-if="route.name==='alerts'">
    <div class="pf-chips" role="tablist" aria-label="Filter alerts"><button v-for="c in pfMods()" :key="c[0]" role="tab" class="pf-chip" :class="{on:pf.mod===c[0]}" :aria-selected="pf.mod===c[0]" @click="pfFilter(c[0])">{{c[1]}}<b class="pf-pill" v-if="pfModCount(c[0])">{{pfModCount(c[0])>99?'99+':pfModCount(c[0])}}</b></button></div>
    <div class="m-bar"><span>{{pfModCount(pf.mod) ? pfModCount(pf.mod)+' unread' : 'All read'}}</span><button class="m-link" v-if="pfModCount(pf.mod)" @click="readAll">Mark all as read</button></div>
    <div class="m-err" v-if="alerts.error">{{alerts.error}}</div>
    <div v-if="alerts.busy && !alerts.rows.length" class="m-skel"><i></i><i></i><i></i></div>
    <div v-else-if="!alerts.rows.length&&pf.mod" class="m-empty"><svg viewBox="0 0 24 24"><path :d="icon('bell')"/></svg><strong>No alerts here</strong><p>Nothing from {{(pfMods().find(c=>c[0]===pf.mod)||[])[1]}} yet.</p></div>
    <div v-else-if="!alerts.rows.length" class="m-empty"><svg viewBox="0 0 24 24"><path :d="icon('bell')"/></svg><strong>No alerts yet</strong><p>Turn on notifications in Me to be told even when OG is closed.</p><button class="m-btn" @click="go('me')">Notification settings</button></div>
    <button v-for="a in alerts.rows" :key="a.Id" class="m-row m-alert" :class="{unread:!a.ReadAt}" @click="openAlert(a)">
      <span class="m-mod sm" :class="'m-mod-'+(a.Module==='donations'?'ar':a.Module==='facilities'?'fb':a.Module==='joborders'?'jo':'og')"><svg viewBox="0 0 24 24"><path :d="icon(alertIcon(a.EventType))"/></svg></span>
      <span class="m-row-main"><span class="m-row-title">{{a.Body}}</span><span class="m-row-sub">{{ago(a.CreatedAt)}}</span></span>
    </button>
  </section>

  <!-- ======================================================= ME -->
  <section v-else-if="route.name==='me'" class="m-me">
    <div class="m-card m-profile"><span class="m-avatar lg">{{initials}}<img v-if="mxPhoto(me.user.id)" :src="mxPhoto(me.user.id)" alt="" @error="$event.target.remove()"></span><div><strong>{{me.user.name}}</strong><small>{{me.user.position||'—'}}<template v-if="me.user.department"> · {{me.user.department}}</template></small></div></div>
    <div class="x-photo-row" v-if="mx.state==='ok'"><label class="m-btn" :class="{disabled:photoBusy}">{{photoBusy?'Saving…':mxOwnPhoto(me.user.id)?'Change profile picture':'Add your own picture'}}<input type="file" accept="image/*" hidden @change="mePhoto" :disabled="photoBusy"></label>
      <button class="m-btn ghost" v-if="mxOwnPhoto(me.user.id)" @click="meRemovePhoto" :disabled="photoBusy">Remove</button></div>
    <label class="m-card x-toggle mx-lock" v-if="mx.state==='ok'"><span>Show message text on the lock screen<br><small>Off: chat alerts only say “New message from …”</small></span><input type="checkbox" :checked="!mx.prefs.hidePreview" @change="mxPrefs(!$event.target.checked)"></label>

    <h2 class="m-h2">Notifications on this phone</h2>
    <div class="m-card">
      <p class="m-small">You are told when something needs you, even when OG is closed. Work notices show only the kind of item — never names or amounts. Chat notices show only who sent the message — the text too only if you turn that on below. A buzz rings and vibrates.</p>
      <div class="m-warn" v-if="notif.support.reason">{{notif.support.reason}}</div>
      <div class="m-err" v-if="notif.error" role="alert">{{notif.error}}</div>
      <div class="m-ok" v-if="notif.note" role="status">{{notif.note}}</div>
      <label class="m-switch" v-if="notif.loaded"><span>Notifications</span><input type="checkbox" role="switch" :checked="notif.on" :disabled="!!notif.busy||(!notif.on&&!notif.support.ok)" @change="notifToggle"><i></i></label>
      <button class="m-btn wide ghost" v-if="notif.devices.length" @click="notifTest" :disabled="!!notif.busy">{{notif.busy==='test'?'Sending…':'Send me a test'}}</button>
      <details class="m-more-info"><summary>Sound and vibration</summary>
        <p v-if="isIos">iPhone plays its normal notification sound when <b>Settings → Notifications → PGR-WORKSPACE → Sounds</b> is on. The silent switch and Focus (Do Not Disturb) silence it. OG cannot choose or force a sound.</p>
        <p v-else>Android plays its normal notification sound and vibrates, as set in <b>Settings → Notifications</b> (for PGR-WORKSPACE or the browser). Silent mode and Do Not Disturb are respected. OG cannot choose or force a sound.</p>
      </details>
      <label class="m-switch"><span>Chime while OG is open<small>Plays a short sound in the app when a new alert arrives while OG is on screen. Uses media volume{{isIos?'; muted by the silent switch':''}}. Off by default.</small></span><input type="checkbox" role="switch" :checked="sound.on" @change="setSound(!sound.on)"><i></i></label>
    </div>
    <template v-if="notif.prefs.length">
      <h2 class="m-h2">Tell me about</h2>
      <div class="m-card m-list">
        <label class="m-switch" v-for="p in notif.prefs" :key="p.type"><span>{{p.label}}</span><input type="checkbox" role="switch" :checked="p.on" :disabled="!!notif.busy" @change="notifPref(p)"><i></i></label>
      </div>
    </template>
    <template v-if="notif.devices.length">
      <h2 class="m-h2">Devices getting notifications</h2>
      <div class="m-card m-list">
        <div class="m-device" v-for="d in notif.devices" :key="d.Id"><svg viewBox="0 0 24 24"><path :d="icon('phone')"/></svg><span><strong>{{d.Platform||'Device'}}</strong><em v-if="d.EndpointHash===notif.thisDevice">This phone</em><small>Since {{day(d.CreatedAt)}}<template v-if="d.FailCount>0"> · last delivery failed</template></small></span>
          <button class="m-link danger" v-if="d.EndpointHash!==notif.thisDevice" @click="notifRemove(d)" :disabled="!!notif.busy">Remove</button></div>
      </div>
    </template>

    <h2 class="m-h2">App</h2>
    <div class="m-card m-list">
      <button class="m-row m-install" v-if="install.visible" @click="installTap"><svg viewBox="0 0 24 24" class="m-ficon"><path :d="icon('download')"/></svg><span class="m-row-main"><span class="m-row-title">Install PGR-WORKSPACE</span><span class="m-row-sub">{{install.canPrompt?'Adds it to your Home Screen as an app':'Shows how to add it to your Home Screen'}}</span></span><svg viewBox="0 0 24 24" class="m-chev"><path :d="icon('chev')"/></svg></button>
      <label class="m-switch"><span>Larger text</span><input type="checkbox" role="switch" :checked="textBig" @change="setText(!textBig)"><i></i></label>
      <a class="m-row" href="dashboard.php?desktop=1"><span class="m-row-main"><span class="m-row-title">Open the full workspace</span><span class="m-row-sub">Desktop layout, all settings</span></span><svg viewBox="0 0 24 24" class="m-chev"><path :d="icon('chev')"/></svg></a>
    </div>
    <h2 class="m-h2">Quiet hours</h2>
    <div class="m-card pf-quiet">
      <p class="m-small">During quiet hours notifications still arrive, but without sound or vibration.</p>
      <div class="m-err" v-if="pf.quietError" role="alert">{{pf.quietError}}</div>
      <div class="m-ok" v-if="pf.quietNote" role="status">{{pf.quietNote}}</div>
      <label class="m-switch"><span>Quiet hours</span><input type="checkbox" role="switch" :checked="pf.quiet.on" @change="pf.quiet.on=!pf.quiet.on;pf.quietNote=''"><i></i></label>
      <div class="pf-times"><label class="m-field"><span>From</span><input type="time" v-model="pf.quiet.from" :disabled="!pf.quiet.on" @input="pf.quietNote=''"></label><label class="m-field"><span>To</span><input type="time" v-model="pf.quiet.to" :disabled="!pf.quiet.on" @input="pf.quietNote=''"></label></div>
      <button class="m-btn wide" @click="pfSaveQuiet" :disabled="pf.quietBusy||(pf.quiet.on&&(!pf.quiet.from||!pf.quiet.to))">{{pf.quietBusy?'Saving…':'Save quiet hours'}}</button>
    </div>

    <h2 class="m-h2">Signed-in phones</h2>
    <div class="m-card m-list pf-devs">
      <div class="m-err" v-if="pf.devError" role="alert">{{pf.devError}}</div>
      <p class="m-small" v-if="!pf.devices.length&&!pf.devError">No remembered phones.</p>
      <div class="pf-dev" v-for="d in pf.devices" :key="d.id"><svg viewBox="0 0 24 24"><path :d="icon('phone')"/></svg>
        <span class="pf-dev-main"><strong>{{d.label||'Phone'}}</strong><em v-if="d.thisDevice" class="pf-this">This phone</em><small>Last used {{d.lastUsedAt?ago(d.lastUsedAt):'—'}} · since {{day(d.createdAt)}}</small></span>
        <button class="m-link danger pf-out" @click="pfSignOutDevice(d)" :disabled="!!pf.devBusy||notif.busy==='out'">{{pf.devBusy==='d'+d.id?'…':'Sign out'}}</button></div>
      <button class="m-btn wide danger-ghost" v-if="pf.devices.length" @click="pfSignOutAll" :disabled="!!pf.devBusy">{{pf.devBusy==='all'?'Signing out…':'Sign out all phones'}}</button>
    </div>

    <h2 class="m-h2">Where my account was used</h2>
    <div class="m-card m-list pf-hist">
      <p class="m-small" v-if="!pf.hist.length&&!pf.histBusy">Nothing recorded yet.</p>
      <div class="pf-h" v-for="h in pf.hist" :key="h.id"><span class="pf-h-main"><span>{{h.what}}</span><small>{{stamp(h.at)}}<template v-if="h.ip"> · {{h.ip}}</template></small></span></div>
      <button class="m-more" v-if="pf.histMore" @click="pfHistory(pf.histPage+1)" :disabled="pf.histBusy">{{pf.histBusy?'Loading…':'More'}}</button>
    </div>

    <button class="m-btn wide danger-ghost" @click="signOut" :disabled="notif.busy==='out'"><svg viewBox="0 0 24 24"><path :d="icon('out')"/></svg>{{notif.busy==='out'?'Signing out…':'Sign out'}}</button>
    <p class="m-hint">Signing out forgets this phone and stops its notifications.</p>
  </section>

  <!-- ======================================================= ACTIVITY -->
  <section v-else-if="route.name==='activity'">
    <div class="m-seg m-seg-scroll" role="tablist"><button v-for="t in actTabs()" :key="t[0]" role="tab" :aria-selected="actv.mod===t[0]" :class="{on:actv.mod===t[0]}" @click="actTab(t[0])">{{t[1]}}</button></div>
    <div class="m-err" v-if="actv.error">{{actv.error}}</div>
    <div v-if="actv.busy&&!actv.rows.length" class="m-skel"><i></i><i></i><i></i></div>
    <div class="m-card m-list" v-if="actv.rows.length">
      <component :is="r.open?'button':'div'" v-for="r in actv.rows" :key="r.key" class="m-row m-act" @click="r.open&&go(r.open)">
        <span class="m-row-main"><span class="m-row-title m-wrap">{{r.title}}</span><span class="m-row-sub">{{r.sub}}</span></span><span class="m-when">{{ago(r.at)}}</span>
      </component>
    </div>
    <p class="m-hint" v-if="!actv.busy&&!actv.rows.length&&!actv.error">Nothing recorded yet.</p>
    <button class="m-more" v-if="actv.more" @click="loadActivity(actv.mod, actv.page+1)" :disabled="actv.busy">{{actv.busy?'Loading…':'Load more'}}</button>
  </section>

  <!-- ======================================================= USERS (Super Admin) -->
  <section v-else-if="route.name==='users'">
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="users.q" @input="onUsersSearch" placeholder="Name, username or office" enterkeyhint="search"></div>
    <div class="m-seg"><button :class="{on:users.status===''}" @click="users.status='';loadUsers(1)">Current</button><button :class="{on:users.status==='inactive'}" @click="users.status='inactive';loadUsers(1)">Inactive</button><button :class="{on:users.status==='archived'}" @click="users.status='archived';loadUsers(1)">Archived</button></div>
    <div class="m-err" v-if="users.error">{{users.error}}</div>
    <div class="m-bar"><span>{{users.busy&&!users.rows.length?'Loading…':users.total+' account'+(users.total===1?'':'s')}}</span></div>
    <button v-for="u in users.rows" :key="u.id" class="m-row" @click="go('user/'+u.id)">
      <span class="m-avatar sm">{{initialsOf(u.full_name)}}</span>
      <span class="m-row-main"><span class="m-row-title">{{u.full_name}}</span><span class="m-row-sub">{{u.role==='super_admin'?'Super Admin · ':''}}{{userRoles(u)}}</span></span>
      <span class="m-chip" :class="u.status==='active'?'green':'gray'">{{u.status==='active'?'Active':u.status==='archived'?'Archived':'Inactive'}}</span>
    </button>
    <button class="m-more" v-if="users.rows.length<users.total" @click="loadUsers(users.page+1)" :disabled="users.busy">{{users.busy?'Loading…':'Load more'}}</button>
    <a class="m-btn wide ghost" :href="desktopLink()"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg>Add or archive users in the full workspace</a>
  </section>

  <section v-else-if="route.name==='user'" class="m-form-page">
    <div class="m-err" v-if="ued.error" role="alert">{{ued.error}}</div>
    <div v-if="ued.busy&&!ued.data" class="m-skel"><i></i><i></i></div>
    <template v-if="ued.data&&ued.form">
      <div class="m-card m-profile"><span class="m-avatar lg">{{initialsOf(ued.data.full_name)}}</span><div><strong>{{ued.data.full_name}}</strong><small>{{ued.data.username}} · {{ued.data.department||'No department'}}<template v-if="ued.data.position"> · {{ued.data.position}}</template></small></div></div>
      <div class="m-warn" v-if="ued.data.status==='archived'">This account is archived. Restore it in the full workspace before changing it.</div>
      <template v-else>
        <div class="m-warn" v-if="+ued.data.id===+me.user.id">This is your own account: your access rights and status cannot be changed by you.</div>
        <h2 class="m-h2">PGR-WORKSPACE access</h2>
        <div class="m-card m-list">
          <div class="m-field-row"><span>Access rights</span><span class="m-small">{{ued.data.admin_access?'Super User · Administration':ued.data.is_super_user?'Super User':'User'}} — change Super User, Administration and module access in the full workspace.</span></div>
          <div class="m-field-row"><span>Status</span><div class="m-seg sm"><button :disabled="+ued.data.id===+me.user.id" :class="{on:ued.form.status==='active'}" @click="ued.form.status='active'">Active</button><button :disabled="+ued.data.id===+me.user.id" :class="{on:ued.form.status==='inactive'}" @click="ued.form.status='inactive'">Inactive</button></div></div>
          <p class="m-small">Everyone with an HRMIS account can sign in. Inactive leaves the person out of people lists and notifications until they sign in again.</p>
        </div>
        <template v-for="m in [['ar','assistance','Donations'],['fb','facilities','Facility Scheduler'],['jo','joborders','Job Orders']].filter(m => ued.data[m[1]+'_available']!==false)" :key="m[0]">
          <h2 class="m-h2">{{m[2]}}</h2>
          <div class="m-card m-list" v-if="ued.data[m[1]+'_available']!==false">
            <label class="m-check m-role" v-for="(lab,r) in roleLabels()[m[0]]" :key="r"><input type="checkbox" :checked="ued.form[m[1]+'_roles'].includes(r)" @change="toggleRole(ued.form[m[1]+'_roles'], r)"><span>{{lab}}</span></label>
            <p class="m-small" v-if="!ued.form[m[1]+'_roles'].length">No access to {{m[2]}}.</p>
          </div>
          <p class="m-hint" v-else>{{m[2]}} is not installed.</p>
        </template>
        <button class="m-btn primary wide" @click="saveUser">Review and save</button>

      </template>
      <a class="m-desk" :href="desktopLink()"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg>Open Users & access in the full workspace</a>
    </template>
  </section>

  <!-- ======================================================= LIST -->
  <section v-else-if="route.name==='list'">
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="list.q" @input="onListSearch" :placeholder="'Search '+(list.label||'').toLowerCase()" enterkeyhint="search"></div>
    <div class="m-bar"><span>{{list.busy&&!list.rows.length?'Loading…':list.total+' item'+(list.total===1?'':'s')}}</span>
      <button class="m-link" v-if="list.module==='jo'&&list.tab==='approval'&&joCanApprove&&list.rows.length" @click="list.pick=!list.pick;list.picked=[]">{{list.pick?'Cancel':'Select'}}</button></div>
    <div class="m-err" v-if="list.error">{{list.error}}</div>
    <template v-for="r in list.rows" :key="r.id">
      <div v-if="list.pick" class="m-row m-pick" :class="{on:list.picked.includes(r.id)}" @click="listToggle(r.id)" role="checkbox" :aria-checked="list.picked.includes(r.id)" tabindex="0">
        <span class="m-box"><svg viewBox="0 0 24 24"><path :d="icon('check')"/></svg></span>
        <span class="m-row-main"><span class="m-row-title">{{r.title}}</span><span class="m-row-sub">{{r.ref}} · {{r.sub}}</span></span>
      </div>
      <button v-else class="m-row" @click="open(r)">
        <span class="m-row-main"><span class="m-row-title">{{r.title}}</span><span class="m-row-sub">{{r.ref}}<template v-if="r.sub"> · {{r.sub}}</template><template v-if="r.amt"> · {{r.amt}}</template></span><span class="m-steps" v-if="r.steps&&r.steps.length" aria-label="Progress"><i v-for="(st,k) in r.steps" :key="k" :class="st.state" :title="st.label"><b v-if="st.state==='next'">{{st.label}}</b></i></span><span class="d-where" v-if="r.track">DMTS {{r.track.code}} · {{r.track.label}}<template v-if="r.track.office"> at {{r.track.office}}</template><template v-if="r.track.cheque&&r.track.stage===2"> · {{r.track.cheque}}</template></span></span>
        <span class="m-chip" :class="r.flag?'red':tone(r.status)">{{r.flag||r.statusLabel}}</span>
      </button>
    </template>
    <button class="m-more" v-if="list.more" @click="openList(list.module,list.tab,list.page+1)" :disabled="list.busy">{{list.busy?'Loading…':'Load more'}}</button>
    <p class="m-hint" v-if="!list.busy&&!list.rows.length&&!list.error">Nothing here.</p>
    <div class="m-dock" v-if="list.pick"><button class="m-btn primary wide" :disabled="!list.picked.length" @click="joApproveMany">Approve {{list.picked.length||''}} selected</button></div>
  </section>

  <!-- ======================================================= DTR -->
  <section v-else-if="route.name==='dtr'">
    <div class="m-bar"><input type="month" v-model="dtr.period" @change="loadDtr" class="m-month" aria-label="Month"><span>DTR {{dtr.dtr}}/{{dtr.total}} · AR {{dtr.ar}}/{{dtr.total}}</span></div>
    <div class="m-search"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg><input type="search" v-model="dtr.q" placeholder="Name or office"></div>
    <div class="m-seg"><button :class="{on:dtr.show==='missing'}" @click="dtr.show='missing'">Missing</button><button :class="{on:dtr.show==='done'}" @click="dtr.show='done'">Complete</button><button :class="{on:dtr.show==='all'}" @click="dtr.show='all'">All</button></div>
    <div class="m-err" v-if="dtr.error">{{dtr.error}}</div>
    <div v-if="dtr.busy&&!dtr.rows.length" class="m-skel"><i></i><i></i><i></i></div>
    <div v-for="r in dtrRows" :key="r.Id" class="m-row m-pick" :class="{on:dtr.picked.includes(r.Id)}" @click="canDtr&&dtrToggle(r.Id)" role="checkbox" :aria-checked="dtr.picked.includes(r.Id)" tabindex="0">
      <span class="m-box" v-if="canDtr"><svg viewBox="0 0 24 24"><path :d="icon('check')"/></svg></span>
      <span class="m-row-main"><span class="m-row-title">{{r.FullName}}</span><span class="m-row-sub">{{r.OfficeCode}} · {{r.Position}}</span></span>
      <span class="m-dtr"><b :class="r.DtrAt?'ok':''">DTR</b><b :class="r.ArAt?'ok':''">AR</b></span>
    </div>
    <p class="m-hint" v-if="!dtr.busy&&!dtrRows.length">No one in this view.</p>
    <div class="m-dock" v-if="canDtr&&dtr.picked.length">
      <span class="m-dock-n">{{dtr.picked.length}} selected</span>
      <button class="m-btn primary" @click="dtrMark(['dtr','ar'],true)">DTR + AR</button>
      <button class="m-btn" @click="dtrMark(['dtr'],true)">DTR</button><button class="m-btn" @click="dtrMark(['ar'],true)">AR</button>
      <button class="m-btn ghost" @click="dtrMark(['dtr','ar'],false)" aria-label="Remove marks">Undo</button>
    </div>
  </section>

  <!-- ======================================================= RECORD -->
  <section v-else-if="route.name==='rec'" class="m-rec">
    <div class="m-err" v-if="rec.error" role="alert">{{rec.error}} <button class="m-link" @click="reloadRecord">Try again</button></div>
    <div v-if="rec.busy&&!rec.data" class="m-skel"><i></i><i></i><i></i></div>
    <template v-if="rec.data">
      <!-- header -->
      <div class="m-rec-head" v-if="rec.module==='ar'">
        <span class="m-chip" :class="tone(R.request.Status)">{{({received:'Received',for_approval:'For approval',returned:'Returned',approved:'Approved',processing:'Processing',completed:'Completed',declined:'Declined',cancelled:'Cancelled'})[R.request.Status]||R.request.Status}}</span>
        <h2>{{R.request.Applicant}}</h2>
        <p>{{R.request.Municipality}} · {{R.request.AssistanceType==='in_kind'?'In-kind':'Financial'}} · {{R.request.BeneficiaryType}}</p>
        <div class="m-amounts"><div><small>Requested</small><b>{{peso(R.request.RequestedCents)}}</b></div><div v-if="R.request.ApprovedCents!==null"><small>Approved</small><b>{{peso(R.request.ApprovedCents)}}</b></div></div>
      </div>
      <div class="m-rec-head" v-else-if="rec.module==='fb'">
        <span class="m-chip" :class="tone(R.request.Status)">{{R.request.StatusLabel}}</span>
        <h2>{{R.request.EventName}}</h2>
        <p>{{R.request.FacilityName}} · {{R.request.When}}</p>
        <div class="m-amounts" v-if="R.request.AmountCents!==null"><div><small>To pay</small><b>{{peso(R.request.AmountCents)}}</b></div><div v-if="R.request.PaidCents"><small>Paid</small><b>{{peso(R.request.PaidCents)}}</b></div></div>
      </div>
      <div class="m-rec-head" v-else>
        <span class="m-chip" :class="tone(R.Status)">{{R.StatusLabel}}</span>
        <h2>{{R.FullName}}</h2>
        <p>{{R.Position}} · {{R.OfficeName||R.OfficeCode}}<template v-if="R.Station"> – {{R.Station}}</template></p>
      </div>

      <nav class="m-tabs" role="tablist"><button v-for="t in recTabs" :key="t[0]" role="tab" :aria-selected="rec.tab===t[0]" :class="{on:rec.tab===t[0]}" @click="rec.tab=t[0]">{{t[1]}}</button></nav>

      <!-- Donations -->
      <template v-if="rec.module==='ar'">
        <div v-if="rec.tab==='summary'" class="m-card">
          <div class="m-warn" v-if="R.request.Status==='returned'&&R.request.DecisionNote"><b>Returned:</b> {{R.request.DecisionNote}}</div>
          <div class="m-warn" v-if="R.repeats&&R.repeats.length">{{R.request.Applicant}} has {{R.repeats.length}} other request{{R.repeats.length===1?'':'s'}} this year.</div>
          <dl class="m-dl">
            <dt>Reference</dt><dd>{{R.request.ReferenceNo}}</dd>
            <dt>Tracking no.</dt><dd>{{R.request.ExternalTrackingNo||'—'}} <button class="m-link" v-if="arStaff&&!['declined','cancelled'].includes(R.request.Status)" @click="arTrackingNo">{{R.request.ExternalTrackingNo?'Edit':'Add'}}</button></dd>
            <template v-if="R.request.DmtsTrackingNo"><dt>DMTS</dt><dd><button class="m-link" @click="rec.tab='track'">{{R.request.DmtsTrackingNo}} · {{['Created','In process','Cheque','Completed'][arStage]}}<template v-if="arStage<3&&(arDmts?arDmts.office:R.request.DmtsOffice)"> at {{arDmts?arDmts.office:R.request.DmtsOffice}}</template></button></dd></template>
            <dt>Purpose</dt><dd class="m-pre">{{R.request.Purpose||'—'}}</dd>
            <template v-if="R.items&&R.items.length"><dt>Items</dt><dd><div v-for="it in R.items" :key="it.Id">{{it.Qty}} {{it.Unit}} · {{it.Description}}</div></dd></template>
            <dt>Received</dt><dd>{{stamp(R.request.ReceivedAt)}} · {{channel(R.request.Channel)}}</dd>
            <template v-if="R.request.EventDate"><dt>Event date</dt><dd>{{day(R.request.EventDate)}}</dd></template>
            <dt>Contact</dt><dd>{{R.request.ContactName||'—'}}<template v-if="R.request.ContactNo"> · <a :href="'tel:'+R.request.ContactNo">{{R.request.ContactNo}}</a></template></dd>
            <template v-if="R.request.DecidedAt"><dt>Decision</dt><dd>{{R.request.DecidedByName}} · {{stamp(R.request.DecidedAt)}}<div v-if="R.request.DecisionNote" class="m-pre">{{R.request.DecisionNote}}</div></dd></template>
            <template v-if="R.budget"><dt>Budget left</dt><dd>{{peso(R.budget.RemainingCents)}}</dd></template>
          </dl>
        </div>
        <div v-else-if="rec.tab==='track'">
          <template v-if="R.request.DmtsTrackingNo">
            <div class="m-card d-arhead">
              <div><small>DMTS tracking no.</small><button class="d-code m-link" @click="dmOpenCode(R.request.DmtsTrackingNo)">{{R.request.DmtsTrackingNo}}</button></div>
              <div class="m-btnrow"><button class="m-btn sm" @click="arTrackRefresh" :disabled="arTrack.busy"><svg viewBox="0 0 24 24" :class="{'m-rot':arTrack.busy}"><path :d="icon('refresh')"/></svg>{{arTrack.busy?'Checking…':'Refresh'}}</button><button class="m-btn sm ghost" @click="arSlip"><svg viewBox="0 0 24 24"><path :d="icon('printer')"/></svg>Slip</button></div>
            </div>
            <ol class="d-steps"><li v-for="(st,i) in ['Created','In process','Cheque','Completed']" :key="i" :class="i<arStage||(arStage===3&&i===3)?'done':i===arStage?'now':''"><i></i><span>{{st}}</span>
              <small v-if="i===1&&arStage===1&&(arDmts?arDmts.office:R.request.DmtsOffice)">at {{arDmts?arDmts.office:R.request.DmtsOffice}}</small>
              <small v-if="i===2&&arChequeLine">{{arChequeLine}}</small></li></ol>
            <div class="m-warn" v-if="arTrack.error||arDmtsError">{{arTrack.error||arDmtsError}} Last seen by OG: {{R.request.DmtsOffice||'—'}}<template v-if="R.request.DmtsStatus"> · {{dmStatus(R.request.DmtsStatus)}}</template>.</div>
            <p class="m-small" v-if="(R.vouchers||[]).some(v=>v.ReleasedBy==='dmts')">Released automatically from DMTS / PTO.</p>
            <div class="m-card" v-if="arHistory.length"><ol class="d-tl">
        <li v-for="(h,i) in arHistory" :key="i" :class="['a-'+h.action.toLowerCase(), dmHereNow(h,i,{done:arStage>=3})?'now':'']">
          <div class="d-tl-t"><b>{{dmAction(h,i,arHistory)}}</b><span class="m-chip teal" v-if="dmHereNow(h,i,{done:arStage>=3})">Here now</span></div>
          <div class="d-tl-route" v-if="h.action==='OUTGOING'||h.action==='OUT'">{{h.office||'—'}} → {{h.dest||'Floating'}}</div>
          <div class="d-tl-m"><span v-if="h.by">{{h.by}}</span><span>{{local(h.at)}}</span><span class="d-age" :class="ageCls(h.minutes)" v-if="h.minutes>0" title="Time at this office">{{minutesLabel(h.minutes)}}{{h.live?' so far':''}}</span></div>
          <div class="d-tl-r" v-if="dmShowRemark(h)">{{h.remarks}}</div>
        </li>
      </ol></div>
            <p class="m-hint" v-else-if="!arTrack.busy">No DMTS history yet.</p>
          </template>
          <div class="m-card" v-else>
            <p class="m-small">No DMTS tracking code yet<template v-if="R.request.DmtsError"> — {{R.request.DmtsError}}</template><template v-else> — it is made automatically with the first voucher.</template></p>
            <button class="m-btn primary wide" v-if="arStaff&&['approved','processing','completed'].includes(R.request.Status)" @click="arIssueCode">Issue tracking code</button>
          </div>
        </div>
        <div v-else-if="rec.tab==='print'" class="m-card">
          <p class="m-small">Choose the forms. They open here, ready to print for wet signature (numbers are left blank).</p>
          <p class="m-hint" v-if="!arInit">Loading the list of forms…</p>
          <label class="m-check" v-for="(label,key) in (arInit&&arInit.documents)||{}" :key="key"><input type="checkbox" :value="key" v-model="printPick.docs"><span>{{label}}</span></label>
          <label class="m-field" v-if="activeVouchers.length"><span>{{R.request.AssistanceType==='in_kind'?'Amount on ObR / DV':'Amount and payee on ObR / DV'}}</span>
            <select v-model="printPick.voucher"><option value="">Approved amount — {{peso(R.request.ApprovedCents)}}</option><option v-for="v in activeVouchers" :key="v.Id" :value="String(v.Id)">Voucher {{peso(v.AmountCents)}}{{v.Payee?' · '+v.Payee:''}}</option></select></label>
          <button class="m-btn primary wide" :disabled="!printPick.docs.length" @click="arPrintOpen"><svg viewBox="0 0 24 24"><path :d="icon('printer')"/></svg>Open {{printPick.docs.length}} form{{printPick.docs.length===1?'':'s'}}</button>
          <button class="m-btn wide ghost" v-if="R.request.DmtsTrackingNo" @click="arSlip">Tracking slip · {{R.request.DmtsTrackingNo}}</button>
          <p class="m-hint">Changing what the forms say (particulars, signatories) is done in the full workspace.</p>
        </div>
        <div v-else-if="rec.tab==='docs'" class="m-card m-list">
          <p class="m-hint" v-if="!R.attachments.length">No files attached.</p>
          <button v-for="a in R.attachments" :key="a.Id" class="m-row" @click="arFile(a)"><svg viewBox="0 0 24 24" class="m-ficon"><path :d="icon('clip')"/></svg><span class="m-row-main"><span class="m-row-title">{{catLabel(a.Category)}}</span><span class="m-row-sub">{{a.OriginalName}} · {{size(a.SizeBytes)}}</span></span></button>
          <button class="m-btn wide ghost" v-if="arCanUpload&&!['declined','cancelled'].includes(R.request.Status)" @click="arUpload"><svg viewBox="0 0 24 24"><path :d="icon('clip')"/></svg>Add a file or photo</button>
        </div>
        <div v-else-if="rec.tab==='vouchers'" class="m-card m-list">
          <p class="m-hint" v-if="!(R.vouchers||[]).length">No vouchers yet.</p>
          <div v-for="v in R.vouchers" :key="v.Id" class="m-voucher" :class="{off:v.Status!=='issued'}">
            <div class="m-voucher-top"><b>{{v.VoucherNo||'No number yet'}}</b><b>{{peso(v.AmountCents)}}</b></div>
            <small>Issued {{day(v.IssuedOn)}}<template v-if="v.Payee"> · {{v.Payee}}</template></small>
            <small v-if="v.Status!=='issued'">Cancelled<template v-if="v.CancelReason">: {{v.CancelReason}}</template></small>
            <small v-else-if="v.ReleasedOn" class="ok">Released {{day(v.ReleasedOn)}}<template v-if="v.ReleasedBy"> · {{v.ReleasedBy}}</template></small>
            <small v-else class="warn">Not released</small>
            <small v-if="v.Notes">{{v.Notes}}</small>
            <div class="m-btnrow" v-if="v.Status==='issued'&&v.ReleasedOn&&R.allowed.includes('fix_release')"><button class="m-btn sm ghost" @click="fixRelease(v,'date')">Change date</button><button class="m-btn sm danger-ghost" @click="fixRelease(v,'undo')">Undo release</button></div>
            <div class="m-btnrow" v-if="v.Status==='issued'&&arStaff"><button class="m-btn sm ghost" @click="arEditVoucher(v)"><svg viewBox="0 0 24 24"><path :d="icon('edit')"/></svg>{{v.VoucherNo?'Edit DV no.':'Add DV no.'}}</button><button class="m-btn sm danger-ghost" v-if="!v.ReleasedOn" @click="arCancelVoucher(v)">Cancel voucher</button></div>
          </div>
          <button v-if="R.allowed.includes('issue')" class="m-btn wide primary" @click="arIssueVoucher"><svg viewBox="0 0 24 24"><path :d="icon('plus')"/></svg>Issue voucher</button>
        </div>
        <div v-else class="m-card"><ol class="m-tl"><li v-for="h in R.activity" :key="h.Id"><b>{{h.Summary||h.ActionName}}</b><small>{{h.ActorName}} · {{stamp(h.CreatedAt)}}</small></li></ol></div>
      </template>

      <!-- Facilities -->
      <template v-else-if="rec.module==='fb'">
        <div v-if="rec.tab==='summary'">
          <div class="m-warn" v-if="R.clashes&&R.clashes.length"><b>Schedule clash:</b> {{R.clashes.map(c=>c.EventName+' ('+c.When+')').join('; ')}}</div>
          <div class="m-card m-change" v-for="c in pendingChanges" :key="c.Id">
            <b>{{c.Kind==='cancel'?'Cancellation requested':'Reschedule requested'}}</b>
            <small v-if="c.Kind==='reschedule'">New: {{local(c.NewStartAt)}} – {{local(c.NewEndAt)}}</small><small>Reason: {{c.Reason}}</small>
            <div class="m-btnrow" v-if="R.allowed.includes('decide_change')"><button class="m-btn sm primary" @click="decideChange(c,'approve')">Approve</button><button class="m-btn sm" @click="decideChange(c,'decline')">Decline</button></div>
          </div>
          <div class="m-card"><dl class="m-dl">
            <dt>Tracking no.</dt><dd>{{R.request.TrackingNo||'—'}}</dd>
            <dt>Activity</dt><dd>{{R.request.ActivityLabel}}<template v-if="+R.request.IsGovernment===1"> · government (no fee)</template> <button class="m-link" v-if="fbCanActivity&&fbInit" @click="fbActivity">Change</button></dd>
            <dt>Organization</dt><dd>{{R.request.Organization||'—'}}</dd>
            <dt>Requested by</dt><dd>{{R.request.RequestedBy||'—'}}<template v-if="R.request.ContactNo"> · <a :href="'tel:'+R.request.ContactNo">{{R.request.ContactNo}}</a></template></dd>
            <template v-if="R.request.Email"><dt>Email</dt><dd>{{R.request.Email}}</dd></template>
            <template v-if="R.request.Attendees"><dt>Attendees</dt><dd>{{R.request.Attendees}}<template v-if="R.request.Capacity"> (capacity {{R.request.Capacity}})</template></dd></template>
            <template v-if="R.request.Status==='awaiting_payment'"><dt>Pay by</dt><dd>{{local(R.request.PayDueAt)}}</dd></template>
            <template v-if="R.request.OrNo"><dt>OR</dt><dd>{{R.request.OrNo}} · {{day(R.request.OrDate)}}</dd></template>
            <template v-if="R.request.Notes"><dt>Notes</dt><dd class="m-pre">{{R.request.Notes}}</dd></template>
            <template v-if="R.request.DecidedAt"><dt>Decision</dt><dd>{{R.request.DecidedByName}} · {{stamp(R.request.DecidedAt)}}<div v-if="R.request.DecisionNote" class="m-pre">{{R.request.DecisionNote}}</div></dd></template>
          </dl></div>
          <button class="m-btn wide ghost" v-if="R.request.Kind==='request'&&R.request.TrackingNo" @click="fbPermit"><svg viewBox="0 0 24 24"><path :d="icon('printer')"/></svg>{{['awaiting_payment','paid'].includes(R.request.Status)?'Booking slip':'Permit'}}</button>
        </div>
        <div v-else-if="rec.tab==='docs'" class="m-card m-list">
          <p class="m-hint" v-if="!R.attachments.length">No files attached.</p>
          <button v-for="a in R.attachments" :key="a.Id" class="m-row" @click="fbFile(a)"><svg viewBox="0 0 24 24" class="m-ficon"><path :d="icon('clip')"/></svg><span class="m-row-main"><span class="m-row-title">{{a.OriginalName}}</span><span class="m-row-sub">{{size(a.SizeBytes)}} · {{stamp(a.CreatedAt)}}</span></span></button>
          <button class="m-btn wide ghost" v-if="fbCanWork&&R.request.Kind==='request'" @click="fbAttach"><svg viewBox="0 0 24 24"><path :d="icon('clip')"/></svg>Add a file or photo</button>
        </div>
        <div v-else-if="rec.tab==='mail'" class="m-card m-list">
          <p class="m-hint" v-if="!(R.mail||[]).length">No emails.</p>
          <div v-for="(m,i) in R.mail" :key="i" class="m-row m-act"><span class="m-row-main"><span class="m-row-title m-wrap">{{m.Subject}}</span><span class="m-row-sub">{{m.ToAddress}} · {{stamp(m.CreatedAt)}}<template v-if="m.Error"> · {{m.Error}}</template></span></span><span class="m-chip" :class="m.Status==='sent'?'green':m.Status==='failed'?'red':'gray'">{{m.Status}}</span></div>
          <button class="m-btn wide ghost" v-if="fbCanWork&&R.request.Email" @click="fbResend"><svg viewBox="0 0 24 24"><path :d="icon('send')"/></svg>Resend latest email</button>
        </div>
        <div v-else class="m-card"><ol class="m-tl"><li v-for="(h,i) in R.activity" :key="i"><b>{{h.Summary||h.ActionName}}</b><small>{{h.ActorName}} · {{stamp(h.CreatedAt)}}</small></li></ol></div>
      </template>

      <!-- Job Orders -->
      <template v-else>
        <div v-if="rec.tab==='summary'">
          <div class="m-card"><dl class="m-dl">
            <dt>Number</dt><dd>{{R.Number}}<template v-if="!R.ControlNo"> · temporary until approved</template></dd>
            <template v-if="R.OrderDate"><dt>Date of order</dt><dd>{{day(R.OrderDate)}}</dd></template>
            <dt>Period</dt><dd>{{day(R.EffectiveFrom)}} – {{day(R.EffectiveTo)}}</dd>
            <template v-if="R.ReportTo"><dt>Report to</dt><dd>{{R.ReportTo}}</dd></template>
            <dt>Charged to</dt><dd>{{R.FundName||R.FundOffice||'—'}}<template v-if="R.FundCode"> ({{R.FundCode}})</template></dd>
            <template v-if="R.previous"><dt>Renewal of</dt><dd><button class="m-link" @click="go('jo/'+R.previous.Id)">{{R.previous.ControlNo}}</button> · {{day(R.previous.EffectiveFrom)}} – {{day(R.previous.EffectiveTo)}}</dd></template>
            <template v-if="R.renewedBy"><dt>Renewed by</dt><dd><button class="m-link" @click="go('jo/'+R.renewedBy.Id)">{{R.renewedBy.ControlNo||R.renewedBy.TempNo}}</button></dd></template>
            <template v-if="R.CreatedByName"><dt>Drafted by</dt><dd>{{R.CreatedByName}} · {{stamp(R.CreatedAt)}}</dd></template>
            <template v-if="R.ApprovedAt"><dt>Approved</dt><dd>{{R.ApprovedByName}} · {{stamp(R.ApprovedAt)}}</dd></template>
            <template v-if="R.SignedAt"><dt>Signed</dt><dd>{{stamp(R.SignedAt)}}</dd></template>
            <template v-else-if="R.Status==='signed'&&R.SignatureMode==='pending'"><dt>Signature</dt><dd>Pending — no certificate was on file</dd></template>
            <template v-if="R.EndedAt"><dt>{{R.Status==='cancelled'?'Cancelled':'Ended'}}</dt><dd>{{R.EndedByName}} · {{stamp(R.EndedAt)}}</dd></template>
          </dl></div>
          <div class="m-card m-quote" v-if="!R.HasPdf"><small>Wording of the order</small><p>{{joWording(R)}}</p></div>
          <button class="m-btn wide ghost" v-if="R.HasPdf" @click="joPdf"><svg viewBox="0 0 24 24"><path :d="icon('file')"/></svg>View the signed order</button>
        </div>
        <div v-else-if="rec.tab==='person'" class="m-card"><dl class="m-dl" v-if="R.person">
            <dt>Name</dt><dd>{{R.person.FullName}}</dd>
            <dt>Mobile</dt><dd><a v-if="R.person.Mobile" :href="'tel:'+R.person.Mobile">{{R.person.Mobile}}</a><template v-else>—</template></dd>
            <template v-if="R.person.Email"><dt>Email</dt><dd>{{R.person.Email}}</dd></template>
            <dt>Address</dt><dd>{{[R.person.StreetAddress,R.person.AddressText].filter(Boolean).join(', ')||'—'}}</dd>
            <dt>Bank</dt><dd>{{R.person.HasBank?(R.person.BankName||'Bank')+' •••• '+R.person.BankLast4:'—'}}</dd>
            <dt>Government IDs</dt><dd>TIN {{R.person.Tin||'—'}} · PhilHealth {{R.person.PhilHealth||'—'}} · Pag-IBIG {{R.person.PagIbig||'—'}} · SSS {{R.person.Sss||'—'}}</dd>
            <dt>Emergency</dt><dd>{{R.person.EmergencyName||'—'}}<template v-if="R.person.EmergencyContact"> · {{R.person.EmergencyContact}}</template></dd>
          </dl><p class="m-hint">Full bank numbers, photos and ID scans open in the full workspace.</p></div>
        <div v-else-if="rec.tab==='remarks'" class="m-card">
          <p class="m-small">Confidential remarks — seen only by Job Orders staff and approvers. Reasons for ending or cancelling are added here.</p>
          <textarea class="m-area" v-model="joRemarks" rows="6" maxlength="1000" :readonly="!joCanWork" aria-label="Remarks"></textarea>
          <button class="m-btn primary wide" v-if="joCanWork" :disabled="joRemarks.trim()===(R.Remarks||'').trim()" @click="joSaveRemarks">Review and save</button>
        </div>
        <div v-else class="m-card"><ol class="m-tl"><li v-for="h in R.history.slice().reverse()" :key="h.Id"><b>{{h.Summary||h.ActionName}}</b><small>{{h.ActorName}} · {{stamp(h.CreatedAt)}}</small></li></ol></div>
      </template>

      <a class="m-desk" :href="desktopLink()"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg>Open in the full workspace</a>

      <div class="m-dock" v-if="recActions.length">
        <button v-for="a in primaryActions" :key="a.key" class="m-btn primary" @click="act(a.key)">{{a.label}}</button>
        <button v-for="a in moreActions.slice(0, primaryActions.length?2:3)" :key="a.key" class="m-btn" :class="a.cls==='danger'?'danger-ghost':''" @click="act(a.key)">{{a.label}}</button>
        <details class="m-more-acts" v-if="moreActions.length>(primaryActions.length?2:3)"><summary class="m-btn" aria-label="More actions">⋯</summary>
          <div><button v-for="a in moreActions.slice(primaryActions.length?2:3)" :key="a.key" class="m-btn wide" :class="a.cls==='danger'?'danger-ghost':''" @click="act(a.key)">{{a.label}}</button></div></details>
      </div>
    </template>
  </section>
  </main>

  <nav class="m-tabbar h-tabbar" v-if="isRoot" aria-label="Main">
    <button :class="{on:tab==='work'}" @click="go('work')"><svg viewBox="0 0 24 24"><path :d="icon('home')"/></svg>Home</button>
    <button :class="{on:tab==='alerts'}" @click="go('alerts')"><svg viewBox="0 0 24 24"><path :d="icon('bell')"/></svg>Alerts<span class="m-badge" v-if="alerts.unread">{{alerts.unread>99?'99+':alerts.unread}}</span></button>
    <button class="h-fab-wrap" :class="{on:tab==='search'}" @click="go('search')" aria-label="Search"><span class="h-fab"><svg viewBox="0 0 24 24"><path :d="icon('search')"/></svg></span>Search</button>
    <button :class="{on:tab==='services'}" @click="go('services')"><svg viewBox="0 0 24 24"><path :d="icon('grid')"/></svg>Services</button>
    <button :class="{on:tab==='me'}" @click="go('me')"><svg viewBox="0 0 24 24"><path :d="icon('user')"/></svg>Me</button>
  </nav>

  <!-- ======================================================= MODULE SERVICES (tap a module icon) -->
  <div class="m-scrim" v-if="modSheet||newSheet" @click="modSheet='';newSheet=false"></div>
  <div class="m-sheet h-sheet" v-if="sheetGroup" role="dialog" aria-modal="true" :aria-label="sheetGroup.label">
    <div class="m-grab"></div>
    <div class="m-sheet-head"><h3><span class="h-mod" :class="'m-mod-'+sheetGroup.key"><svg viewBox="0 0 24 24"><path :d="icon(modIcon(sheetGroup.key))"/></svg></span>{{sheetGroup.label}}</h3><button class="m-icon-btn" @click="modSheet=''" aria-label="Close"><svg viewBox="0 0 24 24"><path :d="icon('close')"/></svg></button></div>
    <p class="h-sheet-sub" v-if="mods[sheetGroup.key]">{{mods[sheetGroup.key].roles.map(r=>r[0].toUpperCase()+r.slice(1)).join(' · ')}}{{mods[sheetGroup.key].admin?' · Super Admin':''}}</p>
    <div class="h-services"><template v-for="it in sheetGroup.items" :key="it.id"><button class="h-svc" @click="openSvc(it)"><span class="h-ic"><svg><use :href="'#'+it.icon"/></svg><span class="h-badge" v-if="it.badge">{{it.badge>99?'99+':it.badge}}</span><span class="h-desk" v-if="it.desk!==undefined" title="Opens the full workspace"><svg viewBox="0 0 24 24"><path :d="icon('desk')"/></svg></span></span><span class="h-lbl">{{it.label}}</span></button></template></div>
    <p class="h-sheet-note" v-if="sheetGroup.items.some(i=>i.desk!==undefined)"><svg viewBox="0 0 24 24" class="m-inline"><path :d="icon('desk')"/></svg> opens the full workspace</p>
  </div>
  <div class="m-sheet h-sheet" v-if="newSheet" role="dialog" aria-modal="true" aria-label="New">
    <div class="m-grab"></div>
    <div class="m-sheet-head"><h3>New</h3><button class="m-icon-btn" @click="newSheet=false" aria-label="Close"><svg viewBox="0 0 24 24"><path :d="icon('close')"/></svg></button></div>
    <button class="m-row" v-for="o in createOptions" :key="o.desk" @click="openSvc(o)"><span class="h-ic sm"><svg><use :href="'#'+o.icon"/></svg></span><span class="m-row-main"><span class="m-row-title">{{o.label}}</span><span class="m-row-sub">{{o.sub}} · opens the full workspace</span></span><svg viewBox="0 0 24 24" class="m-chev"><path :d="icon('chev')"/></svg></button>
  </div>

  <!-- ======================================================= ACTION SHEET -->
  <div class="m-scrim" v-if="sheet" @click="closeSheet"></div>
  <div class="m-sheet" v-if="sheet" role="dialog" aria-modal="true" :aria-label="sheet.title">
    <div class="m-grab"></div>
    <div class="m-sheet-head"><h3>{{sheet.title}}</h3><button class="m-icon-btn" @click="closeSheet" :disabled="sheet.step==='saving'" aria-label="Close"><svg viewBox="0 0 24 24"><path :d="icon('close')"/></svg></button></div>
    <div class="m-steps" v-if="sheet.fields.length && ['form','review'].includes(sheet.step)"><span :class="{on:sheet.step==='form'}">1 Details</span><span :class="{on:sheet.step==='review'}">2 Review</span></div>
    <div class="m-err" v-if="sheet.error" role="alert">{{sheet.error}}</div>

    <form v-if="sheet.step==='form'" @submit.prevent="sheetReview" class="m-form">
      <template v-for="f in sheet.fields" :key="f.k">
        <label v-if="sheetVisible(f) && f.type==='check'" class="m-check"><input type="checkbox" v-model="sheet.values[f.k]"><span>{{f.label}}</span></label>
        <fieldset v-else-if="sheetVisible(f) && f.type==='multi'" class="m-field"><legend>{{f.label}}</legend>
          <label v-for="(lab,val) in f.options" :key="val" class="m-check"><input type="checkbox" :value="+val" v-model="sheet.values[f.k]"><span>{{lab}}</span></label></fieldset>
        <label v-else-if="sheetVisible(f)" class="m-field"><span>{{f.label}}</span>
          <textarea v-if="f.type==='textarea'" v-model="sheet.values[f.k]" rows="3" maxlength="1000"></textarea>
          <select v-else-if="f.type==='select'" v-model="sheet.values[f.k]"><option value="">Choose…</option><option v-for="(lab,val) in f.options" :key="val" :value="val">{{lab}}</option></select>
          <div v-else-if="f.type==='search'" class="dm-pick-wrap"><input type="search" v-model="sheet.values[f.k+'_q']" placeholder="Type a name…" autocomplete="off"><div class="dm-pick-list"><button type="button" class="m-btn dm-pick" v-for="([val,lab]) in dmPickMatches(f)" :key="val" :class="{on:String(sheet.values[f.k])===String(val)}" @click="sheet.values[f.k]=val">{{lab}}</button><p class="m-hint" v-if="!dmPickMatches(f).length">No match.</p></div></div>
          <select v-else-if="f.type==='office'" v-model="sheet.values[f.k]">
            <option value="">Floating (any office can receive)</option>
            <optgroup label="Frequently used" v-if="dmOffices&&dmOffices.frequent.length"><option v-for="ab in dmOffices.frequent" :key="'f'+ab" :value="'m:'+ab">{{dmDestLabel('m:'+ab)}}</option></optgroup>
            <optgroup label="Offices" v-if="dmOffices"><option v-for="o in dmOffices.main" :key="'m'+o.ab" :value="'m:'+o.ab">{{o.name}} ({{o.ab}})</option></optgroup>
            <optgroup label="Sub-offices" v-if="dmOffices&&dmOffices.sub.length"><option v-for="o in dmOffices.sub" :key="'s'+o.ab" :value="'s:'+o.ab">{{o.name}} (Sub Office)</option></optgroup>
          </select>
          <input v-else-if="f.type==='file'" type="file" :accept="f.accept" @change="e=>{sheet.values[f.k]=e.target.files[0]||null}">
          <input v-else-if="f.type==='money'" v-model="sheet.values[f.k]" inputmode="decimal" autocomplete="off">
          <input v-else :type="f.type" v-model="sheet.values[f.k]" :max="f.max" autocomplete="off">
        </label>
      </template>
      <button class="m-btn primary wide" type="submit">Review</button>
    </form>

    <div v-else-if="sheet.step==='review'">
      <dl class="m-dl m-review"><template v-for="(r,i) in sheet.review(sheet.values)" :key="i"><dt>{{r[0]}}</dt><dd>{{r[1]}}</dd></template></dl>
      <p class="m-small">Nothing changes until the server confirms.</p>
      <div class="m-btnrow"><button class="m-btn" v-if="sheet.fields.length" @click="sheet.step='form'">Edit</button>
        <button class="m-btn wide" :class="sheet.danger?'danger':'primary'" @click="sheetConfirm">Confirm</button></div>
    </div>
    <div v-else-if="sheet.step==='saving'" class="m-state"><div class="m-spin"></div><b>{{sheet.pct!==null&&sheet.pct<100?'Uploading '+sheet.pct+'%…':'Saving…'}}</b><small>Waiting for the server. Keep this screen open.</small></div>
    <div v-else-if="sheet.step==='done'" class="m-state ok"><svg viewBox="0 0 24 24"><path :d="icon('check')"/></svg><b>Saved</b><small>{{sheet.message}}</small><button class="m-btn primary wide" @click="sheet=null">Done</button></div>
    <div v-else-if="sheet.step==='checking'" class="m-state"><div class="m-spin"></div><b>Checking…</b><small>The connection dropped. Reading the record again to see whether it was saved.</small></div>
    <div v-else-if="sheet.step==='unsure'" class="m-state warn"><svg viewBox="0 0 24 24"><path :d="icon('alert')"/></svg><b>Not confirmed</b>
      <small>The server did not answer in time. The screen behind now shows the current record — check whether the change is there before trying again.</small>
      <div class="m-btnrow"><button class="m-btn" @click="sheet=null">Close and check</button><button class="m-btn primary" @click="sheetConfirm">Try again</button></div></div>
    <div v-else-if="sheet.step==='offline'" class="m-state warn"><svg viewBox="0 0 24 24"><path :d="icon('alert')"/></svg><b>No connection</b>
      <small>We could not reach the server to check. When you are back online, open the record again to see whether the change was saved.</small><button class="m-btn wide" @click="sheet=null">Close</button></div>
  </div>

  <!-- ======================================================= INSTALL STEPS -->
  <div class="m-scrim" v-if="info" @click="info=null"></div>
  <div class="m-sheet m-info" v-if="info" role="dialog" aria-modal="true" :aria-label="info.title">
    <div class="m-grab"></div>
    <div class="m-sheet-head"><h3>{{info.title}}</h3><button class="m-icon-btn" @click="info=null" aria-label="Close"><svg viewBox="0 0 24 24"><path :d="icon('close')"/></svg></button></div>
    <p v-if="info.installed">PGR-WORKSPACE looks already installed on this phone — open it from your Home Screen. To add it again:</p>
    <ol><li v-for="(s,i) in info.steps" :key="i">{{s}}</li></ol>
    <p v-if="info.note">{{info.note}}</p>
    <button class="m-btn primary wide" @click="info=null">OK</button>
  </div>

  <!-- ======================================================= DOCUMENT VIEWER (memory only) -->
  <div class="m-doc" v-if="doc" role="dialog" aria-modal="true" :aria-label="doc.title">
    <header><button class="m-icon-btn" @click="closeDoc" aria-label="Close"><svg viewBox="0 0 24 24"><path :d="icon('close')"/></svg></button><h3>{{doc.title}}</h3>
      <template v-if="doc.state==='pdf'||doc.state==='image'"><button class="m-icon-btn" @click="docZoom(-1)" :disabled="doc.zoom<=1" aria-label="Zoom out"><svg viewBox="0 0 24 24"><path :d="icon('zout')"/></svg></button><button class="m-icon-btn" @click="docZoom(1)" :disabled="doc.zoom>=3" aria-label="Zoom in"><svg viewBox="0 0 24 24"><path :d="icon('zin')"/></svg></button></template>
      <button class="m-btn sm primary" v-if="doc.state==='page'" @click="docPrint"><svg viewBox="0 0 24 24"><path :d="icon('printer')"/></svg>Print</button></header>
    <div class="m-doc-body" :class="{zoomed:doc.zoom>1}">
      <div v-if="doc.state==='loading'" class="m-state"><div class="m-spin"></div><small>Opening…</small></div>
      <img v-else-if="doc.state==='image'" :src="doc.url" alt="" :style="{width:(doc.zoom*100)+'%', maxWidth:'none'}">
      <iframe v-else-if="doc.state==='page'" ref="pageFrame" :src="doc.url" :title="doc.title" class="m-page"></iframe>
      <iframe v-else-if="doc.state==='frame'" :src="doc.url" title="Document"></iframe>
      <div v-else-if="doc.state==='nopdf'" class="m-state warn"><svg viewBox="0 0 24 24"><path :d="icon('file')"/></svg><b>The PDF viewer did not load</b>
        <small>Android needs OG's built-in PDF viewer, which IT has not added yet (see setup_check.php). Open this record on a computer, or ask IT to add it. The file was not saved on this phone.</small></div>
      <div v-else-if="doc.state==='error'" class="m-state warn"><svg viewBox="0 0 24 24"><path :d="icon('alert')"/></svg><b>Could not open</b><small>{{doc.error}}</small></div>
      <div ref="pdfBox" class="m-pdf" v-show="doc.state==='pdf'" :style="{width:((doc.zoom||1)*100)+'%'}"></div>
    </div>
  </div>

  <!-- ======================================================= SCANNER (camera frames stay in memory) -->
  <div class="dm-lk" v-if="dmLk" role="dialog" aria-modal="true" aria-label="Scanned document" @click.self="dmLk=null">
    <div class="dm-lk-card"><h3 class="d-code">{{dmLk.code}}</h3>
      <p v-if="dmLk.busy">Checking…</p>
      <template v-else><p class="m-small" v-if="dmLk.type">{{dmLk.type}}<template v-if="!dmLk.restricted&&dmLk.payee"> · {{dmLk.payee}}</template></p><p>{{dmLk.message}}</p><p class="dm-move" v-if="dmLk.move">{{dmLk.move}}</p>
        <button class="m-btn primary wide" v-if="dmLk.action==='receive'" @click="dmLkDo('receive')">Receive here</button>
        <button class="m-btn primary wide" v-if="dmLk.action==='send'" @click="dmLkDo('send')">Send…</button>
        <button class="m-btn wide" v-if="dmLk.found" @click="dmLkDo('view')">View</button></template>
      <button class="m-btn ghost wide" @click="dmLk=null">Close</button></div>
  </div>
  <div class="d-scanner" v-if="scan.on" role="dialog" aria-modal="true" aria-label="Scan a tracking slip">
    <video ref="scanVideo" playsinline muted></video>
    <div class="d-frame" aria-hidden="true"></div>
    <p :class="{err:scan.error}">{{scan.error||scan.note}}</p>
    <button class="m-btn wide" @click="stopScan">Close</button>
  </div>

  <div class="m-toast" v-if="toastMsg" role="status">{{toastMsg}}</div>
  </template>
  <div class="m-curtain" v-if="curtain&&!signedOut" aria-hidden="true"><img src="assets/icons/icon-192.png" alt="" width="64" height="64"></div>
</div>`,
  });
  app.mount('#m-app');
})();
