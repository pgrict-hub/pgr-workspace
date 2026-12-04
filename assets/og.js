'use strict';
/* PGR-WORKSPACE — single Vue app (no build step). Assistance Requests is part of the app, not an iframe. */
(() => {
const ICONS = {
  home:'M3 10.5 12 3l9 7.5 M5 9.5V21h14V9.5 M10 21v-6h4v6',
  file:'M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z M14 3v6h6 M8 13h8 M8 17h5',
  inbox:'M22 12h-6l-2 3h-4l-2-3H2 M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z',
  wallet:'M19 7V5a2 2 0 0 0-2-2H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2 M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4',
  history:'M3 12a9 9 0 1 0 2-5.65 M3 3v5h5 M12 7v5l3 2',
  printer:'M6 9V2h12v7 M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2 M6 14h12v8H6z',
  users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M16 3a4 4 0 0 1 0 8 M22 21v-2a4 4 0 0 0-3-3.87 M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
  user:'M20 21v-2a7 7 0 0 0-14 0v2 M17 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
  shield:'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
  search:'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z M21 21l-4.35-4.35',
  sidebar:'M3 3h18v18H3z M9 3v18',
  expand:'M15 3h6v6 M9 21H3v-6 M21 3l-7 7 M3 21l7-7',
  compress:'M4 14h6v6 M20 10h-6V4 M14 10l7-7 M3 21l7-7',
  briefcase:'M3 7h18v13H3z M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2 M3 13h18',
  menu:'M4 6h16 M4 12h16 M4 18h16',
  bell:'M6 16V11a6 6 0 0 1 12 0v5l2 2H4z M10 20a2 2 0 0 0 4 0',
  plus:'M12 5v14 M5 12h14',
  close:'M18 6 6 18 M6 6l12 12',
  phone:'M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z M11 18h2',
  down:'M6 9l6 6 6-6',
  logout:'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4 M16 17l5-5-5-5 M21 12H9',
  sparkle:'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z M19 15l.7 1.8 1.8.7-1.8.7L19 20l-.7-1.8-1.8-.7 1.8-.7z',
  receipt:'M5 2h14v20l-3-2-2 2-2-2-2 2-2-2-3 2z M9 7h6 M9 11h6 M9 15h4',
  clock:'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M12 6v6l4 2',
  alert:'M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z M12 9v4 M12 17h.01',
  table:'M3 3h18v18H3z M3 9h18 M3 15h18 M9 3v18',
  board:'M4 3h4v14H4z M10 3h4v9h-4z M16 3h4v18h-4z',
  calendar:'M3 5h18v16H3z M16 3v4 M8 3v4 M3 10h18',
  left:'M15 18l-6-6 6-6', right:'M9 18l6-6-6-6',
  check:'M20 6 9 17l-5-5',
  lock:'M5 11h14v10H5z M8 11V7a4 4 0 0 1 8 0v4',
  repeat:'M17 1l4 4-4 4 M3 11V9a4 4 0 0 1 4-4h14 M7 23l-4-4 4-4 M21 13v2a4 4 0 0 1-4 4H3',
  pin:'M12 22s-7-6.5-7-12a7 7 0 0 1 14 0c0 5.5-7 12-7 12z M12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
  tag:'M20.59 13.41 13.42 20.58a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z M7 7h.01',
  mail:'M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z M22 6l-10 7L2 6',
  coins:'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M15 9.5c-.5-1-1.6-1.5-3-1.5-1.7 0-3 .9-3 2s1.3 1.8 3 2 3 .9 3 2-1.3 2-3 2c-1.4 0-2.5-.5-3-1.5 M12 6v2 M12 16v2',
  note:'M4 4h16v12l-4 4H4z M16 20v-4h4 M8 9h8 M8 13h5',
  link:'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71 M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71',
  paperclip:'M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48',
  upload:'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4 M17 8l-5-5-5 5 M12 3v12',
  walk:'M3 21h18 M6 21V3h10v18 M13 12h.01',
  send:'M22 2 11 13 M22 2l-7 20-4-9-9-4z',
  edit:'M12 20h9 M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z',
  ban:'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M4.9 4.9l14.2 14.2',
  flag:'M4 22V4 M4 4h13l-2 4 2 4H4',
  download:'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4 M7 10l5 5 5-5 M12 15V3',
  gift:'M20 12v9H4v-9 M2 7h20v5H2z M12 21V7 M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z',
  trash:'M3 6h18 M8 6V4h8v2 M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6 M10 11v6 M14 11v6',
  idcard:'M3 5h18v14H3z M7 10a2 2 0 1 0 4 0 2 2 0 0 0-4 0z M6 16c.4-1.6 1.6-2.5 3-2.5s2.6.9 3 2.5 M14.5 9.5H18 M14.5 13H18',
  headset:'M4 14v-2a8 8 0 0 1 16 0v2 M4 14h3v5H5a1 1 0 0 1-1-1z M20 14h-3v5h2a1 1 0 0 0 1-1z M19 19a3 3 0 0 1-3 3h-2',
  sms:'M4 4h16v12H9l-5 4z M8 9h8 M8 12.5h5',
  grid:'M3 3h8v8H3z M13 3h8v8h-8z M3 13h8v8H3z M13 13h8v8h-8z',
  building:'M5 21V4a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v17 M15 9h3a1 1 0 0 1 1 1v11 M3 21h18 M9 7h2 M9 11h2 M9 15h2',
  external:'M14 4h6v6 M20 4l-9 9 M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5',
  ship:'M2 21c.6.5 1.2 1 2.5 1 2.5 0 2.5-2 5-2 1.3 0 1.9.5 2.5 1s1.2 1 2.5 1c2.5 0 2.5-2 5-2 1.3 0 1.9.5 2.5 1 M19.4 18A11.6 11.6 0 0 0 21 13l-9-4-9 4c0 1.8.4 3.5 1.2 5 M19 12V7a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v5 M12 9v4 M12 2v3',   // v4.6.3: Ship Document (documents cross between the islands' branches)
};
const STATUS = {received:'Received',for_approval:'For approval',returned:'Returned',approved:'Approved',processing:'Processing',completed:'Completed',declined:'Declined',cancelled:'Cancelled'};
const OPEN = ['received','for_approval','returned','approved','processing'];
const AR_ROLE = {staff:'Staff',approver:'Approver',viewer:'Viewer',admin:'Administrator'};
const FB_ROLE = {staff:'PGR Capitol staff',suboffice:'Sub-Office manager',approver:'Approver (EA)',viewer:'Viewer',admin:'Administrator'};
const JO_ROLE = {staff:'JO staff',approver:'Approver',viewer:'Viewer',admin:'Administrator'};
const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const TZ = 'Asia/Manila';
const auditLabels = {cert_uploaded:'Digital certificate added in My Profile',cert_removed:'Digital certificate removed',cert_failed:'Digital certificate refused (wrong password, expired or not the owner)',signature_removed:'E-signature image removed by an administrator',sso_handoff:'Opened DMTS, IT Support or the OG Workspace from PGR-WORKSPACE',sso_refused:'Hand-over to DMTS, IT Support or the OG Workspace refused',access_rights_updated:'Access rights changed',tracking_account_linked:'Tracking System account linked by an administrator',tracking_account_unlinked:'Tracking System account link removed',pgr_initial_administration:'Administration given by the PGR-WORKSPACE update (former Super Admin)',phone_pin_set:'Phone app PIN created',phone_pin_reset:'Phone app PIN reset (phones signed out)',phone_pin_lockout:'Phone signed out after wrong PINs',push_enabled:'Phone notifications turned on',push_disabled:'Phone notifications turned off',assistance_access_updated:'Donations access updated',facilities_access_updated:'Facility Scheduler access updated',sign_in:'Signed in',account_created:'Account created at the first sign-in',account_reactivated:'Account made active again at sign-in (ordinary user)',super_admin_initialized:'Initial Super Admin activated',user_added:'User added',user_updated:'Access updated',user_archived:'Account archived',user_restored:'Account restored',profile_synced:'Employee details updated'};

const titleCase = v => String(v || '').replace(/_/g,' ').replace(/\b\w/g, c => c.toUpperCase());
const roleLabel = v => ({super_admin:'Administrator',member:'User'})[v] || v;
const PRJ_NOTE = /^(tk|task|prj|project)/;   // v4.6.0: a stored notification (EventType or Module) of Projects, in any spelling it was written with: task_x / tasks (the older OG Workspace, and this shell while workspace_database is off) or project_x / projects
/* v4.0 — PGR-WORKSPACE access rights. View → module (null = always reachable). The server decides; this only hides screens. */
const VIEW_ALIAS = {'og-workspace':'home', 'og':'home', workspace:'home', signatory:'signatories', 'esignature':'profile', 'e-signature':'profile', 'my-profile':'profile', myprofile:'profile', 'my-space':'profile', administration:'admin', 'users-access':'users', 'access-rights':'users', 'leave-request':'leave', 'travel-request':'travel', 'wf-approvers':'wf-admin', 'tk-mine':'prj-mine', 'tk-projects':'prj-projects', 'tk-project':'prj-project', 'tk-monitoring':'prj-monitoring', 'tk-assigned':'prj-assigned', 'tk-team':'prj-team', 'tk-compliance':'prj-compliance', 'tk-settings':'prj-settings'};   // v4.6.0: Tasks became Projects; the old #tk-... links (bookmarks, stored notifications, the older OG Workspace) open the same screen for good
const VIEW_MODULE = v => v === 'attendance' ? 'attendance' : v === 'home' ? 'home' : v === 'today' ? 'today' : v === 'directory' ? 'directory' : v === 'chat' ? 'chats'
  : v === 'leave' ? 'leave' : v === 'travel' ? 'travel'   // v4.0.6: Leave Request / Travel Request (single screens opened from their Home cards)
  : v.startsWith('prj-') ? 'projects' : v.startsWith('fb-') ? 'facilities' : v.startsWith('jo-') ? 'joborders' : v === 'dm-admin' ? 'tracking' : v.startsWith('dm-') ? 'tracking'
  : ['profile','dtr','cheques','idreq','memos','it-support','meetings','wf-approvals','apv-leave','apv-travel','apv-balances','admin','users','people-office','activity','doc-audit','wf-admin','signatories','mail-settings'].includes(v) ? null : 'donations';
const ADMIN_VIEWS = {users:'users', 'people-office':'users', activity:'audit', 'doc-audit':'audit', 'dm-admin':'tracking', 'wf-admin':'workflow', signatories:'signatories', 'mail-settings':'settings'};   // v4.4.0: Outgoing email
/* v4.0 phase 2 — Super User document rights (labels only; the server checks every right on every call) */
const DOC_RIGHT_LABEL = {view_all:'View across all offices', search_all:'Search across all offices', create_any:'Create for an authorized office', edit_all:'Edit across all offices', delete_all:'Delete across all offices', print_all:'Print across all offices', complete_all:'Mark completed across all offices'};
const DOC_RIGHT_NEEDS = {search_all:['view_all'], create_any:['view_all'], edit_all:['view_all'], delete_all:['view_all'], print_all:['view_all'], complete_all:['view_all']};
const toDate = v => {
  if (!v) return null;
  let iso = String(v).trim().replace(' ','T').replace(/(\.\d{3})\d+/, '$1');
  if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) return null;
  if (!/(Z|[+-]\d{2}:?\d{2})$/i.test(iso)) iso += 'Z';   // DB datetimes are UTC
  const d = new Date(iso); return Number.isFinite(d.getTime()) ? d : null;
};
// DMTS stores Manila local time (GETDATE on the server): show it as is, without a time-zone shift.
const datetimeLocal = v => { const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return v || '';
  const d = new Date(Date.UTC(+m[1], +m[2]-1, +m[3], +m[4], +m[5])); return new Intl.DateTimeFormat('en-PH',{timeZone:'UTC',month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'}).format(d); };
const datetime = v => { const d = toDate(v); return d ? new Intl.DateTimeFormat('en-PH',{timeZone:TZ,month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'}).format(d) : (v || '—'); };
const shortDate = v => { const d = toDate(v); if (!d) return v ? dateLabel(v) : '—'; return new Intl.DateTimeFormat('en-PH',{timeZone:TZ,month:'short',day:'numeric'}).format(d); };
const dateLabel = v => { // date-only yyyy-mm-dd, no timezone shifting
  if (!v) return '—'; const m = String(v).match(/^(\d{4})-(\d{2})-(\d{2})/); if (!m) return v;
  const thisYear = String(manilaToday().slice(0,4)) === m[1];
  return MONTHS[+m[2]-1]+' '+(+m[3])+(thisYear?'':', '+m[1]);
};
const manilaToday = () => new Intl.DateTimeFormat('en-CA',{timeZone:TZ,year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
const manilaNowInput = () => { const p = new Intl.DateTimeFormat('en-CA',{timeZone:TZ,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(new Date()); const g = t => p.find(x=>x.type===t).value; return `${g('year')}-${g('month')}-${g('day')}T${g('hour')}:${g('minute')}`; };
const relTime = v => {
  const d = toDate(v); if (!d) return '';
  const s = (Date.now() - d.getTime())/1000;
  if (s < 60) return 'just now'; if (s < 3600) return Math.floor(s/60)+'m ago'; if (s < 86400) return Math.floor(s/3600)+'h ago';
  if (s < 172800) return 'yesterday'; if (s < 604800) return Math.floor(s/86400)+'d ago'; return shortDate(v);
};
const ageDays = v => { const d = toDate(v); return d ? Math.floor((Date.now() - d.getTime()) / 86400000) : 0; };
const fbStamp = v => { const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return ''; const d = new Date(+m[1], +m[2]-1, +m[3], +m[4], +m[5]); const h = d.getHours(); return MONTHS[d.getMonth()]+' '+d.getDate()+', '+(h%12||12)+(d.getMinutes()?':'+String(d.getMinutes()).padStart(2,'0'):'')+(h<12?' AM':' PM'); };
const ageLabel = v => {
  const d = toDate(v); if (!d) return '';
  const h = (Date.now() - d.getTime())/3600000;
  if (h < 1) return 'under an hour'; if (h < 24) return Math.floor(h)+' hour'+(Math.floor(h)===1?'':'s');
  const days = Math.floor(h/24); return days+' day'+(days===1?'':'s');
};
const pesoFmt = new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'});
const peso = c => pesoFmt.format(Number(c || 0)/100);
const pesoShort = c => {
  const p = Number(c || 0)/100;
  if (p >= 1e6) return '₱'+(p/1e6).toFixed(p >= 1e7 ? 1 : 2).replace(/\.?0+$/,'')+'M';
  if (p >= 1e5) return '₱'+Math.round(p/1e3)+'K';
  if (p >= 1e4) return '₱'+(p/1e3).toFixed(1).replace(/\.0$/,'')+'K';
  return '₱'+p.toLocaleString('en-PH',{maximumFractionDigits:0});
};
const pesoInputToCents = s => { const v = String(s || '').replace(/[₱,\s]/g,''); if (!/^\d+(\.\d{1,2})?$/.test(v)) return null; const [a,b=''] = v.split('.'); return Number(a)*100 + Number((b+'00').slice(0,2)); };
const centsToInput = c => (Number(c || 0)/100).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
const uuid = () => { // crypto.randomUUID needs HTTPS; getRandomValues works on plain-HTTP intranets too
  if (window.crypto?.randomUUID) try { return crypto.randomUUID(); } catch {}
  const b = crypto.getRandomValues(new Uint8Array(16)); b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
  const h = [...b].map(x => x.toString(16).padStart(2,'0')).join('');
  return `${h.slice(0,8)}-${h.slice(8,12)}-${h.slice(12,16)}-${h.slice(16,20)}-${h.slice(20)}`;
};
/**
 * v3.29 — "open the notification at the exact spot": waits (up to 10 s, while the screen loads) for the element marked
 * data-anchor="<anchor>", scrolls it into view and highlights it for a moment (class og-flash). Modules render the marks.
 */
window.ogFocus = function ogFocus(anchor){
  if (!anchor || !/^[A-Za-z0-9_-]{1,48}$/.test(anchor)) return;
  const until = Date.now() + 10000;
  const tick = () => {
    const el = [...document.querySelectorAll('[data-anchor="' + anchor + '"]')].find(e => e.offsetParent !== null || e.getClientRects().length);
    if (!el) { if (Date.now() < until) setTimeout(tick, 150); return; }
    el.scrollIntoView({block:'center', behavior:'smooth'}); el.classList.remove('og-flash'); void el.offsetWidth; el.classList.add('og-flash');
    setTimeout(() => el.classList.remove('og-flash'), 2400);
  };
  setTimeout(tick, 120);
};
const ogFocus = window.ogFocus;
const store = { get(k){ try { return localStorage.getItem('og.'+k); } catch { return null; } }, set(k,v){ try { localStorage.setItem('og.'+k, v); } catch {} } };
const describe = item => {
  try {
    const before = JSON.parse(item.before_json || 'null'), after = JSON.parse(item.after_json || 'null'), details = [];
    if (after?.reason) details.push(['Reason', after.reason]);
    if (after?.method) details.push(['Sign-in', after.method === 'portal_session' ? 'Employee portal' : 'HRMIS credentials']);
    if (after?.removed && typeof after.removed === 'object') {   // v4.0.4: what a returning account lost at sign-in
      const r = after.removed, parts = [];
      if (r.donations) parts.push('Donations: ' + r.donations.map(x => AR_ROLE[x] || x).join(', '));
      if (r.facilities) parts.push('Facility Scheduler: ' + r.facilities.map(x => FB_ROLE[x] || x).join(', '));
      if (r.joborders) parts.push('Job Orders: ' + r.joborders.map(x => JO_ROLE[x] || x).join(', '));
      if (r.management_list) parts.push('Today management list');
      if (parts.length) details.push(['Switched off at sign-in', parts.join(' · ')]);
    }
    const target = after?.user || after;
    const fields = {username:'Username',full_name:'Name',department:'Department',position:'Position',role:'Role',status:'Status',login_allowed:'Can sign in',contact:'Contact',notes:'Notes',assistance_roles:'Donations roles',facilities_roles:'Facility Scheduler roles',joborders_roles:'Job Orders roles',
      is_super_user:'Super User',admin_access:'Administration',super_user:'Super User',administration:'Administration',admin_rights:'Management rights',modules:'Module access',tracking_account:'Tracking System account'};
    if (target) Object.entries(fields).forEach(([key,label]) => {
      if (!Object.prototype.hasOwnProperty.call(target,key) || (before && JSON.stringify(before[key]) === JSON.stringify(target[key]))) return;
      const yesNo = v => v===true||v===1||v==='1'?'Yes':'No';
      const show = v => key === 'role' ? roleLabel(v) : ['login_allowed','is_super_user','admin_access','super_user','administration'].includes(key) ? yesNo(v)
        : key === 'modules' ? (v && typeof v === 'object' && Object.keys(v).length ? Object.entries(v).map(([m,a]) => m+': '+(a==='deny'?'off':'on')).join(', ') : 'Defaults')
        : key === 'admin_rights' ? ((v||[]).join(', ')||'None')
        : Array.isArray(v) ? (v.map(x=>(key==='facilities_roles'?FB_ROLE:key==='joborders_roles'?JO_ROLE:AR_ROLE)[x]||x).join(', ')||'None') : String(v ?? '—');
      details.push([label, before ? show(before[key])+' → '+show(target[key]) : show(target[key])]);
    });
    return details;
  } catch { return []; }
};

/* v4.0.7 — Home opens fast when you come back to it. The Home feeds (Donations, Facility Scheduler, Job Orders, Leave/Travel) were
 * re-requested on every return, about ten requests each time. They are now reused for HOME_FRESH_MS unless something was saved
 * anywhere in the portal in between: every module saves with its own fetch, so one small watcher notes the time of the last
 * non-GET request (window.__ogPostAt). A save always makes the next visit to Home reload; reading never does. */
const HOME_FRESH_MS = 20000;
if (typeof window.fetch === 'function' && !window.__ogFetchWatch) {
  window.__ogFetchWatch = true; window.__ogPostAt = 0;
  const realFetch = window.fetch;
  window.fetch = function(input, init){
    try { const m = String((init && init.method) || (input && typeof input === 'object' && input.method) || 'GET').toUpperCase(); if (m !== 'GET' && m !== 'HEAD') window.__ogPostAt = Date.now(); } catch (e) { /* watching must never break a request */ }
    return realFetch.apply(this, arguments);
  };
}

const app = Vue.createApp({
  data: () => ({
    arPicked:[], fuCan:{dmts:false, donation:false},   // v3.70: Assign follow-up (assets/followup.js)
    ready:false, error:'', sessionExpired:false, notice:'', noticeTimer:null, signingOut:false,
    user:{}, csrf:document.querySelector('meta[name="og-csrf"]').content,
    view:'home', collapsed:store.get('collapsed')==='1', roomy:store.get('roomy')==='1', drawer:false, width:window.innerWidth,
    prefs:{textSize:store.get('textSize')||'standard', font:store.get('font')||'atkinson'},
    install:{visible:false, canPrompt:false}, installDlg:null, installHidden:false,   // v4.9.5: installHidden = the Home banner was closed (kept 30 days on this device)
    phones:{loaded:false, list:[], days:30, busy:false, error:'', note:'', user:0}, myHist:{rows:[], page:1, more:false, busy:false}, pfTab:'details', otpSw:{loaded:false, on:true, until:null, forever:false, codeOff:false, mail:true, busy:false, hours:8, error:''}, imp:{on:false}, impQ:'', impRows:[], impErr:'', impBusy:false, impDone:false, impMore:false, impTimer:0,
    quiet:{on:true, from:'21:00', to:'06:00', busy:false, note:''}, newVersion:'', today:{member:false, super:false},
    rights:{installed:true, version:0, modules:{}, superUser:false, administration:false, adminRights:[], setup:''}, rightsBusy:false,
    services:{cards:[], sso:{dmts:false, og:false}, ogWorkspace:{shown:false, here:false}}, its:{ready:false, menu:[], active:'', title:''},   // v4.7.1: IT Support inside the Workspace shell (assets/it-support.js)   // v4.0.7: the portal's service cards (the server decides which this person sees)
    trkLink:{q:'', rows:[], busy:false, reason:'', error:'', open:false},
    notif:{loaded:false, busy:'', error:'', note:'', on:false, vapidKey:'', devices:[], prefs:[], support:{}, thisDevice:''},
    feedFilter:'mine', fbFeed:{new:[], payment:[], paid:[], loaded:false},
    inbox:{open:false, rows:[], unread:0, busy:false, filter:'', byModule:{}}, createOpen:false, lockOn:false,
    msg:{available:false, error:'', unread:0, reactions:[], editMinutes:15, max:4000, photos:{}, buzz:null}, photoBusy:false, myPhoto:{version:null, own:false, hrmis:false, hrmisReady:false},
    tk:{available:false, error:'', me:{}, counts:{}, statuses:{}, rules:{}, divisions:[], today:'', departments:''},
    dm:{available:false, error:'', status:0, counts:{}, offices:{main:[], sub:[], frequent:[]}, funds:[], reasons:[], states:{}, queueTabs:{}},
    jo:{available:false, installError:'', roles:[], settings:{}, offices:[], positions:[], statuses:{}, signModes:{}, counts:{}, years:[], today:'', psgc:false}, joFeed:{awaiting:[], drafts:[], loaded:false},
    stats:null, activity:[],
    ar:{available:false, error:'', roles:[], settings:{}, municipalities:[], beneficiaryTypes:[], documents:{}, defaultDocuments:{}, decisionBasis:{}, dmts:{enabled:false, trackUrl:''}, marketChecklist:{activities:[], params:[], considered:[]}, year:new Date().getFullYear()},
    overview:null,
    fb:{available:false, roles:[], counts:{new:0, endorse:0, payment:0, approval:0, changes:0}, facilities:[], locations:{}, activities:{}, settings:{}, today:'', now:''},
    dbView:store.get('dbView')||'table', filters:{q:'', status:'open', type:'', municipality:'', sort:'recent'},
    list:{rows:[], total:0, page:1, pageSize:50, busy:false}, listSerial:0, loadTimer:null,
    calMonth:null,
    approvals:{rows:[], busy:false}, drafts:{},
    budget:{year:new Date().getFullYear(), data:null, filter:'unreleased', q:'', selected:[]}, budgetTimer:null,
    arActivity:{rows:[], page:1},
    tab:{q:'', municipality:'', type:'', sort:'decided', dir:'asc', sortPick:'decided|asc', rows:[], total:0, page:1, pageSize:50, busy:false}, tabSerial:0, tabTimer:null,
    imp:{name:'', sheet:'', rows:[], problems:[], busy:false, pct:0, results:null, error:''},
    settingsForm:{},
    peek:{id:null, data:null, tab:'details', busy:false, error:''}, printDocs:[], printVoucher:'', dmtsRoute:false,
    fe:{kind:'OBR', payee:'', office:'', address:'', particulars:'', project:'', period:'', delivery:'', activities:[], other:'', results:[], amount:'', items:[], busy:false, error:'', snap:'', saved:''}, feSeq:0,
    modal:'', modalError:'', form:{}, saving:false, uploadPct:null, lastFocus:null, dragOver:false, filePreview:'', repeatHits:[],
    palette:{open:false, q:'', results:[], index:0, timer:null}, userMenu:false, track:{}, nav:'',
    // user administration
    ufilters:{q:'',role:'',status:''}, appliedFilters:{q:'',role:'',status:''}, rows:[], page:1, total:0, listBusy:false, userSerial:0,
    auditRows:[], auditPage:1, auditTotal:0, auditBusy:false, auditSerial:0,
    docAudit:{q:'', rows:[], total:0, page:1, busy:false, error:'', setup:'', serial:0},
    restoreMode:false, archiveReason:'',
    apv:{leave:false, travel:false, hr:false, waiting:0, loaded:false}, apvOpen:0,   // v4.7.2: the Approvals module (assets/approvals.js)
  wfOpen:0, wfFeed:{items:[], counts:{approvals:0, corrections:0}, loaded:false},   // v4.0.6: Leave / Travel (request to open, Home feed)
    directoryQuery:'', directorySelected:'', directoryPage:1, directoryTotal:0, directoryRows:[], directoryBusy:false, directoryMessage:'', directoryTimer:null, directorySerial:0, directoryController:null,
    historyRows:[], historyBusy:false, historyPage:1, historyTotal:0, historySerial:0,
  }),
  computed: {
    pfTabs(){ return [{id:'details', label:'Profile'}].concat(this.can('myspace') ? [{id:'signature', label:'E-signature'}] : [], [{id:'security', label:'Security'}, {id:'settings', label:'Preferences'}]); },   // v4.9.8: My Profile tabs
    createItems(){ const out = [];
      if (this.tk && this.tk.available) out.push({key:'task', label:'Task', icon:'check'}, {key:'project', label:'Project', icon:'board'});
      if (this.dm && this.dm.available) out.push({key:'document', label:'Document', icon:'file'});
      if (this.msg && this.msg.available) out.push({key:'chat', label:'Message', icon:'mail'});
      if (this.fb && this.fb.available && this.fbCanManage) out.push({key:'booking', label:'Facility booking', icon:'calendar'});
      return out; },
    /** The office as the HRMIS login reported it (v4.0.7: og_users.office_ab); 'DEFAULT' is the placeholder some accounts carry, not an office. */
    officeLabel(){ const o = String(this.user.office_ab || '').trim(); return o && o.toUpperCase() !== 'DEFAULT' ? o : ''; },
    isSuperAdmin(){ return this.user.role === 'super_admin'; },   // v4.0: the server derives role from the Administration gate
    isAdmin(){ return !!this.rights.administration; },
    /** v4.0.7 — the functions of the Administration module that open as their own pages (side menu of the module and the first tiles of its hub). */
    adminItems(){ return [['users','users','Users & Access Rights','Accounts, module access, Super User, Administration and the management rights.','users'],
        ['people-office','users','People without an office','People HRMIS gives no office, two answers or a different office than the Tracking System, and the office you choose for them.','building'],
        ['activity','audit','Sign-in history','Account changes and sign-ins of every user.','history'],
        ['signatories','signatories','Signatory Management','Who has an e-signature image or a digital certificate, when a certificate expires, and removal.','idcard'],
        ['wf-admin','workflow','Leave & Travel approvers','The signatories of Leave and Travel requests: add the HR Manager, Department Heads, Budget Officer and Governor here, from lists. (Administration alone gives no power to decide a request.)','check'],
        ['dm-admin','tracking','Tracking System accounts','DMTS accounts, offices, audit and index check (needs your DMTS administrator flag too).','inbox'],
        ['doc-audit','audit','Document actions audit','Every Super User complete, delete, edit and create-for-office action on Tracking System documents, with the reason.','file'],
        ['mail-settings','settings','Outgoing email','The mailbox PGR-WORKSPACE sends from: Travel Orders and every other email (shared with the older OG Workspace).','mail']]
      .filter(x => this.adminCan(x[1]) && (x[0] !== 'dm-admin' || (this.dm.available && this.dm.accountAdmin))).map(([view, right, label, note, icon]) => ({view, right, label, note, icon})); },
    /** Shortcuts shown on the Signatory Management page: the places where the names under signature lines are chosen (only those this person may open). */
    signatoryPlaces(){ const keys = ['wf-admin', 'forms', 'fb-settings', 'jo-settings']; return this.adminHub.flatMap(g => g.items).filter(t => t.view && keys.includes(t.key)); },
    /** The Administration hub: every administrative task found in PGR-WORKSPACE, DMTS and the older OG Workspace as one shortcut, in groups. A shortcut is shown only when this person may use it; the server decides again on every call. */
    adminHub(){
      const groups = [], A = this.adminItems, can = r => this.adminCan(r);
      const page = (view, label, note, icon) => ({key:view, label, note, icon, view});
      const ofItem = k => { const a = A.find(x => x.view === k); return a ? page(a.view, a.label, a.note, a.icon) : null; };
      const add = (title, note, items) => { items = items.filter(Boolean); if (items.length) groups.push({title, note, items}); };
      const dmAdmin = this.dm.available && !!this.dm.accountAdmin, sso = (this.services && this.services.sso) || {};
      const og = ((this.services && this.services.cards) || []).find(c => c.key === 'og');
      add('People and access', 'Who may sign in, what each person may open, and their signatures.', [ofItem('users'), ofItem('people-office'), ofItem('activity'), ofItem('signatories')]);
      add('Leave and Travel', 'Who decides the requests.', [ofItem('wf-admin')]);
      add('Tracking System (DMTS)', 'Accounts and the record of Super User document actions.', [ofItem('dm-admin'), ofItem('doc-audit'),
        can('tracking') && dmAdmin && sso.dmts ? {key:'dmts-admin', label:'DMTS administration', note:'Opens the full DMTS administrator dashboard (offices, users, categories), already signed in.', icon:'shield', sso:{to:'dmts', go:'admin'}} : null]);
      add('Workspace settings', 'Today, Directory, outgoing email and the installation check.', can('settings') ? [ofItem('mail-settings'),
        page('today', 'Today management list', 'Who sees the office-wide Today digest and for which offices (the settings are on the Today page).', 'clock'),
        page('directory', 'Directory entries', 'Add, edit and remove entries of the provincial Directory.', 'users'),
        {key:'setup', label:'Installation check', note:'Checks the server, the databases and each update script (opens its own page).', icon:'table', href:'setup_check.php'}] : []);
      add('Business modules', 'Settings and signatories of each module (needs the Business-module administrator right).', can('modules') ? [
        this.ar.available && this.canManage ? page('forms', 'Donations · Forms & signatories', 'Names printed under the signature lines of every generated form.', 'printer') : null,
        this.ar.available && this.canManage ? page('import', 'Donations · Import records', 'Bring earlier Donations records in from a spreadsheet.', 'upload') : null,
        this.fb.available ? page('fb-settings', 'Facility Scheduler · Settings', 'Signatory, payment rules and the notice on the public booking page.', 'calendar') : null,
        this.jo.available && this.joCanStaff ? page('jo-settings', 'Job Orders · Settings', 'Signatory and letterhead, the Governor’s PNPKI certificate and signature picture.', 'file') : null,
        this.tk.available && this.tk.me && this.tk.me.super ? page('prj-settings', 'Projects · Settings', 'Divisions, heads and the rules of Projects.', 'check') : null] : []);
      add('Monitoring and insights', 'How documents move across the Province.', can('monitoring') && this.dm.available ? [
        page('dm-monitor', 'Staff Performance', 'Documents handled per person and how long each step took.', 'board'),
        this.isOgSuper ? page('dm-monitor-dept', 'Department Performance', 'The Office of the Governor’s department view.', 'building') : null,
        page('dm-insights', 'Insights', 'Turnaround, longer than usual, bounced, payees and money in process.', 'flag')] : []);
      add('Older OG Workspace', 'Its own administration lives in that system.', og && og.role === 'super_admin' ? [
        og.post ? {key:'og-admin', label:'OG Workspace administration', note:'Opens the older OG Workspace already signed in; its administration menu is there for Super Admins.', icon:'grid', sso:{to:'og', go:'dashboard'}}
                : {key:'og-admin', label:'OG Workspace administration', note:'Opens the sign-in page of the older OG Workspace.', icon:'grid', href:og.url}] : []);
      return groups;
    },
    /** The operational module whose pages are open. Only then does the page have a side menu (the module's own pages + Back to Portal); Home and the single-screen pages have none. */
    contextModule(){ const m = this.moduleOf(this.view); return ['donations', 'facilities', 'joborders', 'dmts', 'projects', 'admin', 'attendance', 'myspace', 'today', 'directory', 'itsupport', 'meetings', 'approvals'].includes(m) ? m : ''; },
    hasSidebar(){ return this.contextModule !== ''; },
    /** v4.0.7 — Home has no side menu: its cards are the menu. The server lists the cards this person may have (module rights, OG Workspace account, Administration gate);
        this only hides a card whose module did not load for the account (e.g. Projects without an HRMIS link) and adds the number badges. */
    svcCards(){
      const live = {projects:this.tk.available, chats:this.msg.available, donations:this.ar.available, facilities:this.fb.available, joborders:this.jo.available, tracking:this.dm.available || !!this.dm.error};   // v4.4.0: a Tracking System that could not start keeps its card, which then says why
      const badge = {leave:() => this.wfCount('leave'), travel:() => this.wfCount('travel'), chats:() => this.msg.unread || 0, projects:() => this.tkBadge || 0, donations:() => this.donationsBadge || 0, facilities:() => this.fbBadge || 0, joborders:() => this.joBadge || 0, tracking:() => this.dmBadge || 0};
      // v4.11.1: Home shows four sections in a fixed order (home.js groups): My Work, Employee Services, Office Services, More.
      // The group and the place of each card come from SECTIONS, set AFTER Approvals and My DTR are added so they follow it too.
      // A card not listed (OG Workspace, for example) goes to the end of More, in the server's order, so that no card disappears.
      const SECTIONS = [['work', ['tracking', 'projects', 'approvals', 'meet']], ['employee', ['leave', 'leave_credits', 'travel', 'id', 'dtr', 'memos']],
        ['office', ['attendance', 'it_support', 'pto_cheque', 'pto_sms']], ['more', ['profile', 'today', 'directory', 'admin']]];
      const group = {}, rank = {};
      SECTIONS.forEach(([g, keys], gi) => keys.forEach((k, i) => { group[k] = g; rank[k] = gi * 100 + i; }));
      return (this.services.cards || [])
        .filter(c => c.kind !== 'internal' || !(c.key in live) || live[c.key])
        .filter(c => !(c.kind === 'internal' && (c.view === 'leave' || c.view === 'travel') && !this.can(c.view)))   // a right taken away while the page is open hides the card at once
        .map(c => ({...c, count:c.kind === 'internal' && badge[c.key] ? badge[c.key]() : 0}))
      .concat(this.apv.hr ? [{key:'leave_credits', label:'Leave Credits', desc:'Leave balances and leave cards of every employee (HR)', icon:'wallet', kind:'internal', view:'apv-balances', count:0}] : [])   // v5.5.0: HR Manager / HR staff only
      .concat(this.apv.leave || this.apv.travel || this.apv.hr ? [{key:'approvals', label:'Approvals', desc:'Leave and travel requests waiting for your decision', icon:'check', kind:'internal', view:'wf-approvals', count:this.apv.waiting}] : [])   // v4.7.2: approvers only
      .concat([{key:'dtr', label:'My DTR', desc:'Your daily time record from the biometrics', icon:'clock', kind:'internal', view:'dtr', count:0}])   // v4.7.3: everyone
      .concat([{key:'memos', label:'Office Issuances', desc:'Official issuances for you and your office', icon:'note', kind:'internal', view:'memos', count:0}])   // v4.15.0: everyone (the server shows only the memos addressed to the account)
        .map((c, i) => ({...c, group:group[c.key] || 'more', _at:rank[c.key] ?? 1000 + i}))
        .sort((a, b) => a._at - b._at)
        .map(({_at, ...c}) => c);
    },
    accessModules(){ return (this.form.access && this.form.access.modules) || []; },
    accessRights(){ return (this.form.access && this.form.access.adminRights) || []; },
    accessSelf(){ return !!this.form.id && this.form.id === this.user.id; },
    isOgSuper(){ return this.adminCan('monitoring') && /GOVERNOR/i.test(this.user.department || ''); },   // v4.0: Monitoring and insights right   // v3.48: Department Performance
    canStaff(){ return this.ar.roles.includes('staff'); },
    canApprove(){ return this.ar.roles.includes('approver'); },
    donationsBadge(){ return (this.canApprove ? this.waitingCount || 0 : 0) + ((this.overview && this.overview.counts.approved) || 0); },
    canManage(){ return this.ar.roles.includes('staff') || this.ar.roles.includes('admin'); },
    /** Correcting a release mark made by mistake (undo, or fix the date): Donations staff and Super Admins. */
    canFixRelease(){ return this.ar.roles.includes('staff') || this.ar.roles.includes('admin'); },
    budgetTickable(){ return (this.canStaff && this.budget.filter === 'unreleased') || (this.canFixRelease && this.budget.filter === 'released'); },
    isNarrow(){ return this.width < 1024; },
    firstName(){ return String(this.user.full_name || 'there').split(/\s+/)[0]; },
    initials(){ return String(this.user.full_name || 'OG').trim().split(/\s+/).slice(0,2).map(v=>v[0]).join('').toUpperCase(); },
    roleSummary(){ const r = this.ar.roles.filter(x=>x!=='admin').map(x=>AR_ROLE[x]); return r.length ? r.join(' · ') : roleLabel(this.user.role); },
    todayLabel(){ return new Intl.DateTimeFormat('en-PH',{timeZone:TZ,weekday:'short',month:'short',day:'numeric'}).format(new Date()); },
    longDate(){ return new Intl.DateTimeFormat('en-PH',{timeZone:TZ,weekday:'long',month:'long',day:'numeric',year:'numeric'}).format(new Date()); },
    greeting(){ const h = Number(new Intl.DateTimeFormat('en-US',{timeZone:TZ,hour:'numeric',hourCycle:'h23'}).format(new Date())); return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'; },
    homeAudienceLabel(){ return this.canApprove && !this.canStaff ? 'Here is what needs your decision' : this.canStaff ? 'Here is what is happening with assistance requests' : 'Office of the Governor'; },
    todayShort(){ return new Intl.DateTimeFormat('en-PH',{timeZone:TZ,month:'short',day:'numeric'}).format(new Date()); },
    /** v3.58: "Documents · Action Requests · Pending" → ['Documents','Action Requests','Pending']; the page name is last and shrinks last */
    crumbParts(){ return String(this.pageTitle || '').split(' · ').map(x => x.trim()).filter(Boolean); },
    /** v4.4.0: "OPAD Documents" — the documents of this person's own office in the Tracking System (the list was named after the OG before). */
    dmOfficeDocs(){ return ((this.dm && (this.dm.officeLabel || this.dm.office)) || 'Office') + ' Documents'; },
    pageTitle(){ return {memos:'Office Issuances', attendance:'Certificate of Attendance',signatories:'Administration · Signatory Management', today:'Today', directory:'Directory', meetings:'Meetings', dtr:'My DTR', cheques:'PTO Cheque Inquiry', idreq:'ID Request', 'wf-approvals':'Approvals · To decide', 'apv-leave':'Approvals · Leave requests', 'apv-travel':'Approvals · Travel requests', 'apv-balances':'Leave Credits', 'it-support':'IT Support'+(this.its.title?' · '+this.its.title:''), leave:'Leave Request', travel:'Travel Request', 'wf-admin':'Administration · Leave & Travel approvers','dm-insights':'Documents · Insights', 'dm-monitor':'Monitoring · Staff Performance','dm-monitor-dept':'Monitoring · Department Performance','dm-my-created':'Documents · My Documents · Created', 'dm-my-processing':'Documents · My Documents · Processing', 'dm-my-completed':'Documents · My Documents · Completed', 'dm-office-created':'Documents · '+this.dmOfficeDocs+' · Created', 'dm-office-processing':'Documents · '+this.dmOfficeDocs+' · Processing', 'dm-office-completed':'Documents · '+this.dmOfficeDocs+' · Completed', 'dm-queue-incoming':'Documents · Action Requests · Incoming', 'dm-queue-pending':'Documents · Action Requests · Pending', 'dm-queue-released':'Documents · Action Requests · Released', 'dm-act-pending':'Documents · My Actions · Pending', 'dm-act-received':'Documents · My Actions · Received', 'dm-act-released':'Documents · My Actions · Released', 'dm-my-transferred':'Documents · My Documents · Transferred', 'dm-act-incoming':'Documents · My Actions · Incoming', 'dm-act-transferred':'Documents · My Actions · Transferred','t-approved':'Approved','t-returned':'Returned','t-processing':'Processing','t-completed':'Completed',import:'Import records',home:'Home',requests:'Donations',approvals:'For approval',budget:'Budget & vouchers','ar-activity':'Activity',forms:'Forms & signatories','fb-calendar':'Facility Scheduler · Calendar','fb-new':'Facility Scheduler · New requests','fb-approval':'Facility Scheduler · For approval','fb-payment':'Facility Scheduler · Awaiting payment','fb-bookings':'Facility Scheduler · All bookings','fb-facilities':'Facility Scheduler · Facilities','fb-settings':'Facility Scheduler · Settings','chat':'Chats','prj-mine':'Projects · My tasks','prj-projects':'Projects · All projects','prj-project':'Projects · Project','prj-monitoring':'Projects · Monitoring','prj-assigned':'Projects · Assigned by me','prj-team':'Projects · My division','prj-compliance':'Projects · Compliance','prj-settings':'Projects · Settings','dm-home':'Tracking System · Tracking Dashboard','dm-track':'Tracking System · Track Document','dm-my':'Documents · My Documents','dm-office':'Documents · '+this.dmOfficeDocs,'dm-queue':'Documents · Action Requests','dm-scan':'Documents · Scan Document','dm-ship':'Documents · Ship Document','dm-messages':'Documents · Messages','dm-slips':'Documents · Print slips','dm-analytics':'Documents · Analytics','dm-reports':'Documents · Reports','dm-admin':'Administration · Tracking System accounts','doc-audit':'Administration · Document actions audit','dm-all':'Tracking System · All Offices','jo-orders':'Job Orders','jo-approval':'Job Orders · For approval','jo-approved':'Job Orders · Approved','jo-persons':'Job Orders · Personnel','jo-dtr':'Job Orders · DTR & AR','jo-settings':'Job Orders · Settings',users:'Administration · Users & Access Rights', 'mail-settings':'Administration · Outgoing email', 'people-office':'Administration · People without an office', admin:'Administration',activity:'Administration · Sign-in history',profile:'My Profile'}[this.view] || 'Home'; },
    // Approved / Processing / Completed tabs: columns, sort choices (key, label, direction) and wording.
    tabMeta(){
      const lead = [{key:'applicant',label:'Requesting party',sort:'applicant'},{key:'town',label:'Town / type',sort:'town'}];
      const common = [['applicant','Name A–Z','asc'],['applicant','Name Z–A','desc'],['town','Town A–Z','asc'],['reference','Reference no.','asc']];
      if (this.view === 't-approved') return {icon:'check', title:'Approved', status:'approved',
        desc:'Approved and waiting for a voucher. Issue the voucher and print the forms from the row.',
        cols:[...lead,{key:'approved',label:'Approved',sort:'approved',money:true},{key:'decided',label:'Approved on',sort:'decided'},{key:'event',label:'Event date',sort:'event'}],
        sorts:[['decided','Waiting longest','asc'],['decided','Newest approval','desc'],['event','Event date (soonest)','asc'],['approved','Amount (highest)','desc'],['approved','Amount (lowest)','asc'],...common],
        empty:'Nothing is waiting for a voucher.'};
      if (this.view === 't-returned') return {icon:'repeat', title:'Returned', status:'returned',
        desc:'Sent back by the approver for correction. Open a request, fix what is asked, and send it for approval again.',
        cols:[...lead,{key:'amount',label:'Requested',sort:'amount',money:true},{key:'decided',label:'Returned on',sort:'decided'},{key:'note',label:'What to fix'}],
        sorts:[['decided','Waiting longest','asc'],['decided','Newest return','desc'],['amount','Amount (highest)','desc'],['received','Received (oldest first)','asc'],...common],
        empty:'Nothing has been returned.'};
      if (this.view === 't-processing') return {icon:'clock', title:'Processing', status:'processing',
        desc:'Vouchers issued and documents moving. Mark released here once the Treasurer\'s list shows the payment.',
        cols:[...lead,{key:'vouchered',label:'Vouchered',sort:'vouchered',money:true},{key:'dv',label:'DV no.'},{key:'issued',label:'Issued',sort:'issued'},{key:'state',label:'Where it is (DMTS)'}],
        sorts:[['issued','Issued (oldest first)','asc'],['issued','Issued (newest first)','desc'],['vouchered','Amount (highest)','desc'],['vouchered','Amount (lowest)','asc'],['event','Event date','asc'],...common],
        empty:'No request is being processed.'};
      return {icon:'flag', title:'Completed', status:'completed',
        desc:'Released and closed requests.',
        cols:[...lead,{key:'vouchered',label:'Vouchered',sort:'vouchered',money:true},{key:'dv',label:'DV no.'},{key:'released',label:'Released',sort:'released'},{key:'received',label:'Received',sort:'received'}],
        sorts:[['released','Released (newest first)','desc'],['released','Released (oldest first)','asc'],['received','Received (newest first)','desc'],['vouchered','Amount (highest)','desc'],['vouchered','Amount (lowest)','asc'],...common],
        empty:'No completed request yet.'};
    },
    tabExportUrl(){ const t = this.tab; return 'assistance/export.php?'+new URLSearchParams({kind:'requests', status:this.tabMeta.status, q:t.q, type:t.type, municipality:t.municipality, sort:t.sort, dir:t.dir}); },
    trackSteps(){ return ['Created','In process','Cheque','Completed']; },
    thisYear(){ return Number(manilaToday().slice(0,4)); },
    todayISO(){ return manilaToday(); },
    waitingCount(){ return this.overview?.counts?.for_approval || 0; },
    summaryLines(){ if (!this.overview) return []; const s = this.overview.summary; return (this.canStaff ? s.staff : s.approver) || []; },
    monthLabels(){ return MONTHS; },
    currentMonthIndex(){ return Number(manilaToday().slice(5,7)) - 1; },
    monthlyValues(){ const v = Array(12).fill(0); (this.overview?.monthly || []).forEach(m => { v[m.m-1] = Number(m.cents); }); return v; },
    budgetMonthly(){ const v = Array(12).fill(0); (this.budget.data?.monthly || []).forEach(m => { v[m.m-1] = Number(m.cents); }); return v; },
    maxMuni(){ return Math.max(1, ...(this.overview?.municipalities || []).map(m => Number(m.issuedCents))); },
    /* ------------------------------------------------------------ home feed (Feed First + Checklist) */
    tkBadge(){ const c = this.tk.counts || {}; return (c.today || 0) + (c.overdue || 0); },
    dmBadge(){ const c = this.dm.counts || {}; return (c.incoming || 0) + (c.floating || 0) + (c.overdue || 0) + (c.followups || 0) + (c.unread || 0); },
    joCanStaff(){ return (this.jo.roles || []).some(r => ['staff','admin'].includes(r)); },
    joCanApprove(){ return (this.jo.roles || []).some(r => ['approver','admin'].includes(r)); },
    joBadge(){ const c = this.jo.counts || {}; return (this.joCanApprove ? (c.for_approval || 0) : 0) + (this.joCanStaff ? (c.drafts || 0) + (c.dtr_missing || 0) : 0); },
    fbCanDecide(){ return (this.fb.roles || []).includes('approver'); },
    fbCanManage(){ return (this.fb.roles || []).some(r => ['staff','suboffice','admin'].includes(r)); },
    /** Collapsed Facility Scheduler badge: what waits on me (staff: endorse + record payments · EA: approvals + change requests). */
    fbBadge(){ const c = this.fb.counts || {}; let n = 0; if (this.fbCanManage) n += (c.endorse || 0) + (c.payment || 0); if (this.fbCanDecide) n += (c.approval || 0) + (c.changes || 0); return n; },
    fbCanWork(){ return (this.fb.roles || []).some(r => ['staff','suboffice','approver','admin'].includes(r)); },
    feedItems(){
      const items = [];
      const o = this.overview;
      const step = (label, state) => ({label, state});
      const arSteps = (status, mineLabel) => {
        // Letter received → Approval (Governor) → Voucher (staff) → Released (Treasurer)
        const next = (l) => step(l, 'next'), done = (l) => step(l, 'done'), todo = (l) => step(l, 'todo');
        switch (status) {
          case 'received':     return [next(mineLabel || 'Send for approval · you'), todo('Approval · Governor'), todo('Issue voucher'), todo('Released')];
          case 'returned':     return [next('Returned · fix and resend · you'), todo('Approval · Governor'), todo('Issue voucher'), todo('Released')];
          case 'for_approval': return [done('Letter received'), next('Approval · Governor'), todo('Issue voucher'), todo('Released')];
          case 'approved':     return [done('Letter received'), done('Approved'), next('Issue voucher · you'), todo('Released')];
          case 'processing':   return [done('Letter received'), done('Approved'), done('Voucher issued'), next('Release · Treasurer')];
          default:             return [done('Letter received'), done('Approved'), done('Voucher issued'), done('Released')];
        }
      };
      const ini = name => String(name || '?').trim().split(/\s+/).slice(0,2).map(v => v[0]).join('').toUpperCase();
      const typeOf = r => this.typeLabel(r.AssistanceType);
      if (o) {
        const q = o.queue || {};
        // waiting for the Governor
        (o.waiting || []).forEach(r => items.push({
          key:'ar-w'+r.Id, kind:'ar', mine:this.canApprove, urgent:ageDays(r.SubmittedAt || r.StageAt) >= 3, time:r.SubmittedAt || r.StageAt,
          initials:ini(r.Applicant), avatarCls:'hold', who:r.Applicant, what:'· '+r.Municipality+' · sent for approval',
          sub:(this.canApprove ? 'Needs your decision · ' : 'Waiting for the Governor · ')+ageLabel(r.SubmittedAt || r.StageAt)+' · '+r.ReferenceNo+' · '+typeOf(r)+(r.RepeatCount > 0 ? ' · repeat ×'+(r.RepeatCount+1) : ''),
          amount:peso(r.RequestedCents), steps:arSteps('for_approval'),
          actions:this.canApprove ? [{label:'Review and decide', cls:'primary', run:() => this.go('approvals')}, {label:'Open', cls:'', run:() => this.openPeek(r.Id)}]
                                  : [{label:'Open letter', cls:'', run:() => this.openPeek(r.Id, 'letter')}],
          note:this.canApprove ? '' : 'Nothing for you to do yet',
        }));
        if (this.canStaff) {
          (q.received || []).forEach(r => items.push({
            key:'ar-r'+r.Id, kind:'ar', mine:true, time:r.ReceivedAt, urgent:ageDays(r.ReceivedAt) >= 3,
            initials:ini(r.Applicant), avatarCls:'gray', who:r.Applicant, what:'· '+r.Municipality+' · letter received',
            sub:'Received '+ageLabel(r.ReceivedAt)+' ago · '+r.ReferenceNo+' · '+typeOf(r), amount:peso(r.RequestedCents), steps:arSteps('received'),
            actions:[{label:'Send for approval', cls:'primary', run:() => this.openPeek(r.Id)}, {label:'Open letter', cls:'', run:() => this.openPeek(r.Id, 'letter')}],
          }));
          (q.returned || []).forEach(r => items.push({
            key:'ar-x'+r.Id, kind:'ar', mine:true, time:r.StageAt, urgent:true,
            initials:ini(r.Applicant), avatarCls:'warn', who:r.Applicant, what:'· returned by the approver',
            sub:'Returned '+ageLabel(r.StageAt)+' ago · '+r.ReferenceNo+' · needs correction', amount:peso(r.RequestedCents), steps:arSteps('returned'),
            actions:[{label:'Fix and resend', cls:'primary', run:() => this.openPeek(r.Id)}],
          }));
          (q.approved || []).forEach(r => items.push({
            key:'ar-a'+r.Id, kind:'ar', mine:true, time:r.DecidedAt,
            initials:ini(r.DecidedByName || 'EA'), avatarCls:'teal', who:r.DecidedByName || 'Approver', what:(r.DecisionOnBehalf ? 'approved for the Governor' : 'approved')+' · '+r.Applicant,
            sub:'Approved '+ageLabel(r.DecidedAt)+' ago · '+r.ReferenceNo+' · '+r.Municipality+' · '+typeOf(r), amount:peso(r.ApprovedCents), amountCls:'ok', steps:arSteps('approved'),
            actions:[{label:'Issue voucher', cls:'primary', run:() => this.rowIssue(r)}, {label:'Print forms', cls:'', run:() => this.openPeek(r.Id, 'print')}, {label:'Open', cls:'', run:() => this.openPeek(r.Id)}],
          }));
          (q.processing || []).forEach(r => items.push({
            key:'ar-p'+r.Id, kind:'ar', mine:false, time:r.StageAt,
            initials:ini(r.Applicant), avatarCls:'blue', who:r.Applicant, what:'· voucher issued'+(r.VoucherNos ? ' · DV '+r.VoucherNos : ''),
            sub:'Waiting for release by the Treasurer · '+r.ReferenceNo+(r.UnreleasedCount ? ' · '+r.UnreleasedCount+' not yet released' : ''), amount:peso(r.IssuedCents), steps:arSteps('processing'),
            actions:[{label:'Mark released', cls:'', run:() => this.rowRelease(r)}, {label:'Open', cls:'', run:() => this.openPeek(r.Id, 'vouchers')}],
          }));
        }
      }
      // Facility Scheduler
      if (this.fb.available) {
        // Payment first (Oct 5, 2026): private events — staff endorse for payment → requester pays → staff record OR → EA approves the use.
        const fbSteps = (st, gov) => {
          const d = l => step(l, 'done'), n = l => step(l, 'next'), t = l => step(l, 'todo');
          if (gov) return st === 'new' ? [d('Request received'), n('Approve · EA'), t('Confirmed')] : [d('Request received'), d('Approved'), d('Confirmed')];
          if (st === 'new') return [d('Request received'), n('Endorse for payment · staff'), t('Payment · Treasurer'), t('Approve · EA')];
          if (st === 'awaiting_payment') return [d('Request received'), d('Endorsed'), n('Payment · Treasurer'), t('Approve · EA')];
          if (st === 'paid') return [d('Request received'), d('Endorsed'), d('Paid'), n('Approve · EA')];
          return [d('Request received'), d('Endorsed'), d('Paid'), d('Approved')];
        };
        this.fbFeed.new.forEach(r => { const gov = +r.IsGovernment === 1, mine = gov ? this.fbCanDecide : this.fbCanManage; items.push({
          key:'fb-n'+r.Id, kind:'fb', mine, time:r.CreatedAt, urgent:ageDays(r.CreatedAt) >= 3,
          icon:'calendar', avatarCls:'sky', who:r.Organization || r.RequestedBy, what:'requested '+r.FacilityName,
          sub:r.When+' · '+r.TrackingNo+' · '+(r.ActivityLabel || '')+(r.PendingChanges > 0 ? ' · change requested' : ''),
          tag:'On hold', tagCls:'fb-tag hold', steps:fbSteps('new', gov),
          actions:mine ? [{label:gov ? 'Approve' : 'Endorse for payment', cls:'primary', run:() => this.go('fb-new')}, {label:'See calendar', cls:'', run:() => this.go('fb-calendar')}]
                       : [{label:'Open', cls:'', run:() => this.go('fb-new')}],
          note:mine ? '' : (gov ? 'Waiting for the Executive Assistant' : 'Waiting for the staff to endorse it for payment'),
        }); });
        this.fbFeed.payment.forEach(r => items.push({
          key:'fb-p'+r.Id, kind:'fb', mine:this.fbCanManage, time:r.EndorsedAt || r.CreatedAt,
          icon:'coins', avatarCls:'sky', who:r.Organization || r.RequestedBy, what:'endorsed for payment · '+r.FacilityName,
          sub:r.When+' · '+r.TrackingNo+(r.PayDueAt ? ' · pay by '+fbStamp(r.PayDueAt) : ''),
          amount:peso(r.AmountCents), amountCls:'blue', steps:fbSteps('awaiting_payment', false),
          actions:this.fbCanManage ? [{label:'Record payment', cls:'primary', run:() => this.go('fb-payment')}, {label:'Open', cls:'', run:() => this.go('fb-payment')}] : [{label:'Open', cls:'', run:() => this.go('fb-payment')}],
          note:this.fbCanManage ? '' : 'Waiting for the requester to pay at the Treasurer',
        }));
        this.fbFeed.paid.forEach(r => items.push({
          key:'fb-a'+r.Id, kind:'fb', mine:this.fbCanDecide, time:r.CreatedAt, urgent:ageDays(r.CreatedAt) >= 3,
          icon:'receipt', avatarCls:'sky', who:r.Organization || r.RequestedBy, what:'paid · '+r.FacilityName,
          sub:r.When+' · '+r.TrackingNo+(r.OrNo ? ' · OR '+r.OrNo : ''),
          amount:peso(r.PaidCents ?? r.AmountCents), amountCls:'blue', steps:fbSteps('paid', false),
          actions:this.fbCanDecide ? [{label:'Approve', cls:'primary', run:() => this.go('fb-approval')}, {label:'See calendar', cls:'', run:() => this.go('fb-calendar')}] : [{label:'Open', cls:'', run:() => this.go('fb-approval')}],
          note:this.fbCanDecide ? '' : 'Waiting for the Executive Assistant',
        }));
      }
      // Job Orders
      if (this.jo.available) {
        const joSteps = (st) => {
          const d = l => step(l, 'done'), n = l => step(l, 'next'), t = l => step(l, 'todo');
          if (st === 'draft') return [n('Send for approval · you'), t('Approval · Governor'), t('Numbered'), t('Signed')];
          if (st === 'for_approval') return [d('Drafted'), n('Approval · Governor'), t('Numbered'), t('Signed')];
          return [d('Drafted'), d('Approved'), d('Numbered'), d('Signed')];
        };
        this.joFeed.awaiting.forEach(r => items.push({
          key:'jo-a'+r.Id, kind:'jo', mine:this.joCanApprove, time:r.SubmittedAt, urgent:ageDays(r.SubmittedAt) >= 3,
          initials:ini(r.FullName), avatarCls:'hold', who:r.FullName, what:'· job order sent for approval',
          sub:(this.joCanApprove ? 'Needs the Governor\'s approval · ' : 'Waiting for the Governor · ')+r.TempNo+' · '+r.Position+' · '+r.OfficeCode+(r.Station ? ' · '+r.Station : '')+' · '+this.fmtDate(r.EffectiveFrom)+' – '+this.fmtDate(r.EffectiveTo),
          tag:r.FundCode, tagCls:'', steps:joSteps('for_approval'),
          actions:this.joCanApprove ? [{label:'Approve', cls:'primary', run:() => this.go('jo-approval')}, {label:'Open', cls:'', run:() => this.go('jo-approval')}] : [{label:'Open', cls:'', run:() => this.go('jo-orders')}],
          note:this.joCanApprove ? '' : 'Nothing for you to do yet',
        }));
        if (this.joCanStaff) this.joFeed.drafts.forEach(r => items.push({
          key:'jo-d'+r.Id, kind:'jo', mine:true, time:r.CreatedAt,
          initials:ini(r.FullName), avatarCls:'gray', who:r.FullName, what:'· job order drafted',
          sub:r.TempNo+' · '+r.Position+' · '+r.OfficeCode+(r.Station ? ' · '+r.Station : '')+' · drafted by '+r.CreatedByName, tag:r.FundCode, tagCls:'', steps:joSteps('draft'),
          actions:[{label:'Send for approval', cls:'primary', run:() => this.go('jo-orders')}],
        }));
        const c = this.jo.counts || {};
        if (c.dtr_total && this.joCanStaff) items.push({
          key:'jo-dtr'+c.period, kind:'jo', mine:(c.dtr_missing + c.ar_missing) > 0, time:c.period+'-01',
          icon:'clock', avatarCls:'sky', who:'DTR & accomplishment reports', what:'· '+this.periodLabel(c.period),
          sub:(c.dtr_total - c.dtr_missing)+' of '+c.dtr_total+' DTRs and '+(c.dtr_total - c.ar_missing)+' of '+c.dtr_total+' reports received',
          steps:[step('List opened', 'done'), step('DTRs · '+(c.dtr_total - c.dtr_missing)+'/'+c.dtr_total, c.dtr_missing ? 'next' : 'done'), step('Reports · '+(c.dtr_total - c.ar_missing)+'/'+c.dtr_total, c.ar_missing ? (c.dtr_missing ? 'todo' : 'next') : 'done'), step('Month complete', (c.dtr_missing + c.ar_missing) ? 'todo' : 'done')],
          actions:[{label:'Record arrivals', cls:'primary', run:() => this.go('jo-dtr')}],
        });
      }
      // Projects (the tasks): due today, missed (mine), missed by people I assigned or supervise
      if (this.tk.available) {
        const c = this.tk.counts || {};
        if (c.today) items.push({key:'prj-today', kind:'tk', mine:true, time:'', icon:'check', avatarCls:'teal', who:c.today + ' task' + (c.today === 1 ? '' : 's') + ' due today', what:'· in Projects',
          sub:'Not done by the end of today = missed', actions:[{label:'Open my tasks', cls:'primary', run:() => this.go('prj-mine')}]});
        if (c.overdue) items.push({key:'prj-missed', kind:'tk', mine:true, urgent:true, time:'', icon:'alert', avatarCls:'warn', who:c.overdue + ' missed task' + (c.overdue === 1 ? '' : 's'), what:'· yours',
          sub:'You can still mark them done (counted as late)', actions:[{label:'See missed tasks', cls:'primary', run:() => this.go('prj-mine')}]});
        const tm = (c.assignedMissed || 0) + (c.teamMissed || 0);
        if (tm) items.push({key:'prj-team', kind:'tk', mine:true, urgent:true, time:'', icon:'users', avatarCls:'hold', who:tm + ' missed task' + (tm === 1 ? '' : 's'), what:'· by people you assigned or supervise',
          sub:'Follow up with them', actions:[{label:'Open', cls:'primary', run:() => this.go(c.teamMissed ? 'prj-team' : 'prj-assigned')}]});
      }
      // Documents (DMTS): what is waiting on our office or on me
      if (this.dm.available) {
        const c = this.dm.counts || {}, st = (l, k) => step(l, k);
        const inc = (c.incoming || 0) + (c.floating || 0);
        if (inc) items.push({key:'dm-in', kind:'dm', mine:true, time:'', icon:'inbox', avatarCls:'sky', who:inc + ' document' + (inc === 1 ? '' : 's') + ' expected', what:'· on the way to ' + (this.dm.display || 'our office'),
          sub:'Receive them when the paper reaches the office' + (c.floating ? ' · ' + c.floating + ' floating' : ''), steps:[st('Sent', 'done'), st('Receive · us', 'next'), st('Act', 'todo'), st('Release', 'todo')],
          actions:[{label:'Open incoming', cls:'primary', run:() => this.go('dm-queue-incoming')}, {label:'Scan Document', cls:'', run:() => this.go('dm-scan')}]});
        if (c.overdue) items.push({key:'dm-ov', kind:'dm', mine:true, urgent:true, time:'', icon:'clock', avatarCls:'warn', who:c.overdue + ' document' + (c.overdue === 1 ? '' : 's') + ' overdue', what:'· in our office 3+ days since receipt',
          sub:'DMTS aging rule: 3 days since receipt', steps:[st('Received', 'done'), st('Act and release · us', 'next'), st('Next office', 'todo')], actions:[{label:'Open overdue', cls:'primary', run:() => this.go('dm-queue-pending')}]});
        if (c.followups) items.push({key:'dm-fu', kind:'dm', mine:true, time:'', icon:'mail', avatarCls:'hold', who:c.followups + ' follow-up' + (c.followups === 1 ? '' : 's') + ' for you', what:'· from other offices',
          sub:'The documents are still in our office', actions:[{label:'Open follow-ups', cls:'primary', run:() => this.go('dm-queue-pending')}]});
        if (c.unread) items.push({key:'dm-msg', kind:'dm', mine:true, time:'', icon:'mail', avatarCls:'teal', who:c.unread + ' unread message' + (c.unread === 1 ? '' : 's'), what:'· in Documents',
          sub:'DMTS conversations', actions:[{label:'Open messages', cls:'primary', run:() => this.go('dm-messages')}]});
      }
      // Leave / Travel (v4.0.6): requests waiting for my decision and my own returned requests. The server filters by role, module access and the approver assignment.
      (this.wfFeed.items || []).forEach(w => { const leave = w.kind === 'leave'; items.push({
        key:'wf-'+w.kind+w.id, kind:w.kind, mine:true, urgent:w.type === 'correction' || ageDays(w.since) >= 3, time:w.since || '', icon:leave ? 'calendar' : 'send', avatarCls:w.type === 'correction' ? 'warn' : 'teal',
        who:w.title, what:'', sub:w.sub || '', actions:[{label:w.type === 'approval' ? 'Review' : 'Correct', cls:'primary', run:() => this.go(w.kind, {id:+w.id})}] }); });
      // activity (Everything only)
      const activity = (o?.activity || []).map(a => ({
        key:'act'+a.Id, kind:'activity', mine:false, time:a.CreatedAt,
        initials:ini(a.ActorName), avatarCls:'gray', who:a.ActorName, what:this.lowerFirst(a.Summary), sub:relTime(a.CreatedAt),
        actions:a.RequestId ? [{label:'Open', cls:'sm', run:() => this.openPeek(a.RequestId)}] : [],
      }));
      let out;
      if (this.feedFilter === 'mine') out = items.filter(i => i.mine);
      else if (this.feedFilter === 'fb') out = items.filter(i => i.kind === 'fb');
      else if (this.feedFilter === 'jo') out = items.filter(i => i.kind === 'jo');
      else out = items.concat(activity);
      // yours first, then oldest waiting first
      return out.sort((a, b) => (b.mine - a.mine) || (b.urgent === true) - (a.urgent === true) || String(a.time || '').localeCompare(String(b.time || '')));
    },
    feedMineCount(){
      const o = this.overview; let n = 0;
      if (o) { if (this.canApprove) n += (o.counts?.for_approval || 0); if (this.canStaff) n += (o.counts?.received || 0) + (o.counts?.returned || 0) + (o.counts?.approved || 0); }
      if (this.fb.available) n += this.fbBadge - (this.fbCanDecide ? (this.fb.counts?.changes || 0) : 0);
      if (this.jo.available) { if (this.joCanApprove) n += (this.jo.counts?.for_approval || 0); if (this.joCanStaff) n += (this.jo.counts?.drafts || 0); }
      n += (this.wfFeed.items || []).length;   // Leave / Travel decisions and corrections
      return n;
    },
    feedSubtitle(){
      const l = this.lists;
      if (!this.overview) return this.longDate;
      return l.total ? l.total+' step'+(l.total === 1 ? '' : 's')+' left · '+this.feedMineCount+' '+(this.feedMineCount === 1 ? 'is' : 'are')+' yours' : 'All caught up. '+this.longDate;
    },
    lists(){
      const o = this.overview || {}; const c = o.counts || {}; const rows = [];
      if (this.canApprove) rows.push({label:'Decide (Governor)', n:c.for_approval || 0, mine:true, go:() => this.go('approvals')});
      if (this.canStaff) {
        rows.push({label:'Send for approval', n:c.received || 0, mine:true, go:() => this.go('requests', {status:'received'})});
        if (c.returned) rows.push({label:'Fix returned', n:c.returned, mine:true, go:() => this.go('t-returned')});
        rows.push({label:'Issue voucher', n:c.approved || 0, mine:true, go:() => this.go('t-approved')});
        if (!this.canApprove) rows.push({label:'Waiting on the Governor', n:c.for_approval || 0, mine:false, go:() => this.go('requests', {status:'for_approval'})});
      }
      rows.push({label:'Waiting on the Treasurer', n:o.unreleased?.count || 0, mine:false, go:() => this.go('t-processing')});
      if (this.fb.available) {
        const fc = this.fb.counts || {};
        rows.push({label:'Facility: endorse for payment', n:fc.endorse || 0, mine:this.fbCanManage, go:() => this.go('fb-new')});
        rows.push({label:'Facility: record payments', n:fc.payment || 0, mine:this.fbCanManage, go:() => this.go('fb-payment')});
        rows.push({label:'Facility approvals (EA)', n:fc.approval || 0, mine:this.fbCanDecide, go:() => this.go('fb-approval')});
      }
      if (this.jo.available) {
        const jc = this.jo.counts || {};
        if (this.joCanApprove) rows.push({label:'Job orders to approve', n:jc.for_approval || 0, mine:true, go:() => this.go('jo-approval')});
        if (this.joCanStaff) { rows.push({label:'JO drafts to send', n:jc.drafts || 0, mine:true, go:() => this.go('jo-orders')}); if (jc.dtr_missing) rows.push({label:'DTRs not yet received', n:jc.dtr_missing, mine:true, go:() => this.go('jo-dtr')}); if (!this.joCanApprove) rows.push({label:'JOs waiting on the Governor', n:jc.for_approval || 0, mine:false, go:() => this.go('jo-orders')}); }
      }
      const total = rows.reduce((s, r) => s + r.n, 0);
      const doneWeek = (o.week?.approved?.[0] || 0) + (o.week?.received?.[0] || 0);   // steps completed this week: letters recorded + approvals
      return {rows:rows.filter(r => r.n > 0 || r.mine), total, doneWeek, donePct:total + doneWeek > 0 ? Math.round(doneWeek * 100 / (total + doneWeek)) : 100};
    },
    queueGroups(){
      const q = this.overview?.queue || {received:[],returned:[],approved:[]};
      return [
        {key:'received', label:'New — send for approval', rows:q.received, note:r=>'received '+ageLabel(r.ReceivedAt)+' ago'},
        {key:'returned', label:'Returned — needs correction', rows:q.returned, note:r=>'returned '+ageLabel(r.StageAt)+' ago'},
        {key:'approved', label:'Approved — issue the voucher', rows:q.approved, note:r=>'approved '+ageLabel(r.DecidedAt)+' ago'},
      ];
    },
    statusChips(){
      const c = this.overview?.counts || {};
      const open = OPEN.reduce((s,k)=>s+(c[k]||0),0);
      return [{value:'open',label:'Open',count:open},{value:'',label:'All',count:null},...Object.keys(STATUS).map(k=>({value:k,label:STATUS[k],count:c[k]??0}))];
    },
    boardColumns(){ return ['received','for_approval','returned','approved','processing','completed'].map(s => ({status:s, rows:this.list.rows.filter(r=>r.Status===s)})); },
    calendarTitle(){ const [y,m] = this.calMonth || [this.thisYear, this.currentMonthIndex]; return new Intl.DateTimeFormat('en-PH',{month:'long',year:'numeric'}).format(new Date(y,m,1)); },
    calendarCells(){
      const [y,m] = this.calMonth || [this.thisYear, this.currentMonthIndex];
      const first = new Date(y,m,1), start = new Date(y,m,1-first.getDay()), cells = [], today = manilaToday();
      const byDate = {}; this.list.rows.forEach(r => { if (r.EventDate) (byDate[r.EventDate.slice(0,10)] ||= []).push(r); });
      for (let i = 0; i < 42; i++) {
        const d = new Date(start.getFullYear(), start.getMonth(), start.getDate()+i);
        const iso = `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
        if (i >= 35 && d.getMonth() !== m) break;
        cells.push({key:iso, day:d.getDate(), inMonth:d.getMonth()===m, today:iso===today, rows:byDate[iso]||[]});
      }
      return cells;
    },
    budgetYears(){ const ys = new Set([this.thisYear, this.thisYear+1, ...(this.budget.data?.years || [])]); return [...ys].sort((a,b)=>b-a); },
    voucherFilters(){ return [{value:'unreleased',label:'Not released'},{value:'released',label:'Released'},{value:'cancelled',label:'Cancelled'},{value:'all',label:'All'}]; },
    allSelected(){ const v = this.budget.data?.vouchers || []; return v.length > 0 && this.budget.selected.length === v.length; },
    signatoryFields(){ return [['governor','Governor'],['office_head','Head of office / Executive Assistant'],['budget','Budget Officer'],['accountant','Accountant'],['treasurer','Treasurer'],['gso','General Services Officer'],['market','Market scoping representative (Prepared by)']]; },
    impVoucherRows(){ return this.imp.rows.filter(r => r.status === 'Completed' && Number(r.approved) > 0); },
    impVoucherCount(){ return this.impVoucherRows.length; },
    impVoucherTotal(){ return this.impVoucherRows.reduce((s,r) => s + Math.round(Number(r.approved)*100), 0); },
    impMissingBudgetYears(){ const known = this.imp.budgetYears || []; return [...new Set(this.impVoucherRows.map(r => Number(String(r.date).slice(0,4))))].filter(y => y && !known.includes(y)); },
    impSummary(){ const c = {}; this.imp.rows.forEach(r => { c[r.status||'—'] = (c[r.status||'—']||0)+1; }); return Object.entries(c).map(([k,v]) => v+' '+k).join(' · '); },
    // peek
    P(){ return this.peek.data?.request || {}; },
    peekIssued(){ return (this.peek.data?.vouchers || []).filter(v=>v.Status==='issued').reduce((s,v)=>s+Number(v.AmountCents),0); },
    peekReleased(){ return (this.peek.data?.vouchers || []).filter(v=>v.Status==='issued'&&v.ReleasedOn).reduce((s,v)=>s+Number(v.AmountCents),0); },
    activeVouchers(){ return (this.peek.data?.vouchers || []).filter(v=>v.Status==='issued'); },
    letter(){ return (this.peek.data?.attachments || []).find(a=>a.Category==='letter'); },
    feKinds(){ return [['OBR','Obligation Request'],['DV','Disbursement Voucher'],['PR','Purchase Request'],['MARKET','Market Scoping']]; },
    // Unsaved changes = the editable values differ from what was loaded (no event bookkeeping, so checkboxes and selects behave normally).
    feDirty(){ return this.fe.snap !== '' && this.feSnapshot() !== this.fe.snap; },
    feItemsTotal(){ return this.fe.items.reduce((t,it) => t + this.feRowTotal(it), 0); },
    canIssue(){ return this.canStaff && ['approved','processing'].includes(this.P.Status) && this.peekIssued < Number(this.P.ApprovedCents); },
    peekTabs(){
      const t = [{key:'details',label:'Details'},{key:'letter',label:'Letter & files'}];
      if (['approved','processing','completed'].includes(this.P.Status) || (this.peek.data?.vouchers||[]).length) t.push({key:'vouchers',label:'Vouchers'+(this.activeVouchers.length?' · '+this.activeVouchers.length:'')});
      if (['approved','processing','completed'].includes(this.P.Status)) t.push({key:'print',label:'Print forms'});
      t.push({key:'history',label:'History'});
      return t;
    },
    peekActions(){
      const r = this.P, s = r.Status, a = [];
      if (!s) return a;
      if (this.canApprove && s === 'for_approval') {
        a.push({key:'approve',label:'Approve',icon:'check',cls:'primary',run:()=>this.openDecision('approve')});
        a.push({key:'return',label:'Return for correction',run:()=>this.openDecision('return')});
        a.push({key:'decline',label:'Decline',cls:'danger',run:()=>this.openDecision('decline')});
      }
      if (this.canStaff) {
        if (['received','returned'].includes(s)) a.push({key:'submit',label:s==='returned'?'Send again for approval':'Send for approval',icon:'send',cls:'primary',run:()=>this.simpleAction('submit')});
        if (['received','returned','for_approval'].includes(s)) a.push({key:'edit',label:'Edit details',icon:'edit',run:()=>this.openEdit()});
        if (this.canIssue) a.push({key:'issue',label:'Issue voucher',icon:'receipt',cls:s==='approved'?'primary':'',run:()=>this.openIssue()});
        if (['approved','processing','completed'].includes(s)) a.push({key:'print',label:'Print forms',icon:'printer',run:()=>{this.peek.tab='print';}});
        if (['approved','processing','completed'].includes(s) && this.ar.dmts?.enabled) {
          if (this.P.DmtsTrackingNo) a.push({key:'slip',label:'Print tracking code',icon:'link',run:()=>window.open(this.slipUrl,'_blank','noopener')});
          else if (this.canStaff) a.push({key:'dmts',label:'Issue tracking code',icon:'link',run:()=>this.createDmts()});
        }
        if (s === 'processing' && this.activeVouchers.length && this.activeVouchers.every(v=>v.ReleasedOn)) a.push({key:'complete',label:'Close request',icon:'flag',run:()=>this.openReason('complete')});
      }
      // a completed request whose release was marked by mistake: take the release back and return it to Processing
      if (this.canFixRelease && s === 'completed' && this.activeVouchers.some(v=>v.ReleasedOn)) a.push({key:'retract',label:'Retract release · back to Processing',icon:'repeat',cls:'ghost danger',run:()=>this.openRetract()});
      if ((this.canStaff || this.canApprove) && OPEN.includes(s) && !this.activeVouchers.length) a.push({key:'cancel',label:'Cancel request',icon:'ban',cls:'ghost danger',run:()=>this.openReason('cancel')});
      if (this.ar.roles.includes('admin')) a.push({key:'delete',label:'Delete',icon:'trash',cls:'ghost danger',run:()=>this.openModal('delete', {reason:'', confirm:''})});
      return a;
    },
    slipUrl(){ return 'assistance/slip.php?id='+this.P.Id; },
    printUrl(){ return 'assistance/print.php?'+new URLSearchParams({id:this.peek.id, docs:this.printDocs.join(','), ...(this.printVoucher?{voucher:this.printVoucher}:{})}); },
    itemsTotal(){ return (this.form.items || []).reduce((s,it)=>{ const c = pesoInputToCents(it.unitCost); return s + (c && it.qty ? c*Number(it.qty) : 0); },0); },
    // modal text
    modalSize(){ return this.modal === 'request' ? (this.form.id ? 'mid' : 'wide') : this.modal === 'user' ? 'mid' : ''; },
    modalTitle(){
      const f = this.form;
      return ({request:f.id?'Edit request':'New assistance request', decision:{approve:'Approve request',return:'Return for correction',decline:'Decline request'}[f.action],
        issue:'Issue voucher', delete:'Delete request', tracking:'Tracking no.', editVoucher:'Voucher details', released:'Mark as released', releaseDate:'Correct the release date', budget:f.hasBudget?'Adjust '+f.year+' budget':'Enter '+f.year+' budget',
        upload:'Add a file', reason:f.title, user:f.id?'Edit access':'Add an OG user', archive:this.restoreMode?'Restore account':'Archive account', history:'Account history'})[this.modal] || '';
    },
    modalSub(){ return ['decision','issue','reason','upload','editVoucher','tracking','delete'].includes(this.modal) && this.P.ReferenceNo ? this.P.ReferenceNo+' · '+this.P.Applicant : ''; },
    modalSubmit(){
      const f = this.form;
      return ({decision:{approve:'Approve '+(pesoInputToCents(f.amount)!==null?peso(pesoInputToCents(f.amount)):''),return:'Return to staff',decline:'Decline'}[f.action],
        issue:'Issue and deduct', delete:'Delete permanently', tracking:'Save', editVoucher:'Save', released:'Mark released', releaseDate:'Save date', budget:'Save budget', upload:'Upload', reason:f.submit, user:'Save access',
        archive:this.restoreMode?'Restore':'Archive'})[this.modal] || 'Save';
    },
    modalDanger(){ return this.modal==='delete' || (this.modal==='decision'&&this.form.action==='decline') || (this.modal==='reason'&&this.form.danger) || (this.modal==='archive'&&!this.restoreMode); },
    // palette
    paletteItems(){
      const q = this.palette.q.trim().toLowerCase();
      const pages = [
        {key:'p-home',label:'Home (Back to Portal)',icon:'home',run:()=>this.go('home')},
        {key:'p-dir',label:'Directory',icon:'users',sub:'Offices, officials, hospitals, agencies',run:()=>this.go('directory')},
        ...(this.can('today')?[{key:'p-today',label:'Today',icon:'clock',sub:'Your tasks, documents and approvals',run:()=>this.go('today')}]:[]),
        ...(this.msg.available?[{key:'p-chat',label:'Chats',icon:'mail',run:()=>this.go('chat')}]:[]),
        ...(this.tk.available?[{key:'p-projects',label:'Projects',icon:'check',run:()=>this.go('prj-mine')}]:[]),
        ...(this.fb.available?[{key:'p-fb',label:'Facility Scheduler',icon:'calendar',run:()=>this.go('fb-calendar')}]:[]),
        ...(this.jo.available?[{key:'p-jo',label:'Job Orders',icon:'file',run:()=>this.go('jo-orders')}]:[]),
        ...(this.dm.available?[{key:'p-trk',label:'Tracking Dashboard',icon:'inbox',sub:'The integrated Tracking System',run:()=>this.go('dm-home')}]:[]),
        ...(this.can('leave')?[{key:'p-leave',label:'Leave Request',icon:'calendar',sub:'File and follow your leave requests',run:()=>this.go('leave')}]:[]),
        ...(this.can('travel')?[{key:'p-travel',label:'Travel Request',icon:'send',sub:'File and follow your travel requests',run:()=>this.go('travel')}]:[]),
        ...(this.ar.available?[{key:'p-req',label:'Donations',icon:'gift',run:()=>this.go('requests')}]:[]),
        ...(this.canApprove?[{key:'p-appr',label:'For approval',icon:'inbox',run:()=>this.go('approvals')}]:[]),
        ...(this.ar.available?[{key:'p-tap',label:'Approved — waiting for voucher',icon:'check',run:()=>this.go('t-approved')},{key:'p-tpr',label:'Processing',icon:'clock',run:()=>this.go('t-processing')},{key:'p-tco',label:'Completed',icon:'flag',run:()=>this.go('t-completed')}]:[]),
        ...(this.ar.available?[{key:'p-bud',label:'Budget & vouchers',icon:'wallet',run:()=>this.go('budget')},{key:'p-act',label:'Activity',icon:'history',run:()=>this.go('ar-activity')}]:[]),
        ...(this.canManage?[{key:'p-forms',label:'Forms & signatories',icon:'printer',run:()=>this.go('forms')},{key:'p-imp',label:'Import records',icon:'upload',run:()=>this.go('import')}]:[]),
        ...(this.adminCan('users')?[{key:'p-users',label:'Users & Access Rights',icon:'users',run:()=>this.go('users')}]:[]),
        ...(this.isAdmin?[{key:'p-admin',label:'Administration',icon:'shield',run:()=>this.go('admin')}]:[]),
        {key:'p-prof',label:'My Profile',icon:'user',run:()=>this.go('profile')},
        ...(this.canStaff?[{key:'a-new',label:'New request',icon:'plus',sub:'Record a letter',run:()=>this.openCreate()}]:[]),
      ].filter(p => !q || p.label.toLowerCase().includes(q)).map(p => ({...p, group:'Pages'}));
      const hits = this.palette.results.map(r => ({key:'r'+r.Id, label:r.Applicant, sub:r.ReferenceNo+(r.ExternalTrackingNo?' · Trk '+r.ExternalTrackingNo:'')+' · '+r.Municipality+' · '+STATUS[r.Status], icon:'file', group:'Requests', run:()=>this.openPeek(r.Id)}));
      return [...hits, ...pages];
    },
  },
  watch: {
    printDocs(){ }, // reactive link for printUrl
    'msg.unread'(n, o){ if (window.ogTitle) window.ogTitle.sync(n); if (n > (o || 0) && window.ogVibe && (document.hidden || this.view !== 'chat')) window.ogVibe(); },
    collapsed(){ this.syncShell(); }, drawer(){ this.syncShell(); }, roomy(){ this.syncShell(); }, hasSidebar(){ this.syncShell(); },
  },
  methods: {
    async loadOtpSw(){ try { Object.assign(this.otpSw, await this.request('otp_switch_state'), {loaded:true, error:''}); } catch (e) { this.otpSw.error = e.message; } },   // v4.9.10
    impTyped(){ clearTimeout(this.impTimer); this.impTimer = setTimeout(() => this.impSearch(), 300); },   // v4.9.12
    async impSearch(){ this.impErr = ''; try { const d = await this.request('imp_search', {q:this.impQ.trim()}); this.impRows = d.rows; this.impMore = d.more; this.impDone = true; } catch (e) { this.impErr = e.message; this.impRows = []; } },
    async impStart(r){ if (this.impBusy||r.admin) return; this.impBusy = true; this.impErr = ''; try { await this.request('imp_start', {id:r.id}, 'POST'); location.assign('./'); } catch (e) { this.impBusy = false; this.impErr = e.message; } },
    async impStop(){ if (this.impBusy) return; this.impBusy = true; try { await this.request('imp_stop', {}, 'POST'); location.assign('./'); } catch (e) { this.impBusy = false; this.toast(e.message); } },
    otpUntil(){ if (!this.otpSw.until) return ''; const d = new Date(this.otpSw.until); return isNaN(d) ? '' : d.toLocaleString('en-PH', {month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}); },
    async setOtpSw(on){
      if (this.otpSw.busy) return; this.otpSw.busy = true; this.otpSw.error = '';
      try { Object.assign(this.otpSw, await this.request('otp_switch', {on, hours:this.otpSw.hours}, 'POST'), {loaded:true}); this.toast(on ? 'Emailed sign-in codes are on again.' : 'Emailed sign-in codes are off' + (this.otpSw.forever ? ' until you turn them on.' : ' until ' + this.otpUntil() + '.')); }
      catch (e) { this.otpSw.error = e.message; } finally { this.otpSw.busy = false; }
    },
    pfSet(id){ this.pfTab = id; const h = '#profile'+(id !== 'details' ? '/'+id : ''); if (this.view === 'profile' && location.hash !== h) history.replaceState(null, '', h); },
    pfTabMove(d){ const ids = this.pfTabs.map(x => x.id); const id = ids[(ids.indexOf(this.pfTab)+d+ids.length) % ids.length]; this.pfSet(id); this.$nextTick(() => { const b = document.getElementById('pf-tab-'+id); if (b) b.focus(); }); },
    titleCase, roleLabel, datetime, datetimeLocal, shortDate, dateLabel, relTime, ageLabel, peso, pesoShort,
    statusLabel: s => STATUS[s] || s,
    typeLabel: t => t === 'in_kind' ? 'In-kind' : 'Financial',
    arRoleLabel: r => AR_ROLE[r] || r,
    fbRoleLabel: r => FB_ROLE[r] || r,
    joRoleLabel: r => JO_ROLE[r] || r,
    /** Sidebar: each module shows its pages only when opened (one at a time). The module of the current page opens by itself. */
    moduleOf(v){ if(v === 'attendance') return 'attendance'; if (v === 'today' || v === 'directory' || v === 'meetings') return v; if (v === 'memos') return ''; return v === 'home' ? '' : v === 'it-support' ? 'itsupport' : v === 'wf-approvals' || v === 'apv-leave' || v === 'apv-travel' || v === 'apv-balances' ? 'approvals' : v === 'profile' || v === 'dtr' || v === 'cheques' || v === 'idreq' || v === 'leave' || v === 'travel' ? 'myspace' : v === 'chat' ? 'messenger' : v.startsWith('fb-') ? 'facilities' : v.startsWith('jo-') ? 'joborders' : ['users','people-office','activity','admin','dm-admin','doc-audit','wf-admin','signatories','mail-settings'].includes(v) ? 'admin' : v.startsWith('dm-') ? 'dmts' : v.startsWith('prj-') ? 'projects' : 'donations'; },
    /** v4.0 — may this account use the module? (server rights; an older server without rights = yes) */
    can(m){ const x = this.rights && this.rights.modules; return !m || !x || x[m] !== false; },
    /** v4.4.0: false for a module kept in the older OG Workspace (Donations, Facility Scheduler, Job Orders): its columns, role boxes and filters are not shown here. */
    modHere(m){ const x = (this.rights && this.rights.ogOnly) || []; return !m || !x.includes(m); },
    adminCan(r){ return !!this.rights.administration && (this.rights.adminRights || []).includes(r); },
    /** The first screen this account may open (Home, unless Home is turned off). */
    firstView(){ return ['home','today','chat','prj-mine','dm-my-created','requests','fb-calendar','jo-orders','directory'].find(v => this.allowed(v)) || 'profile'; },
    /** v4.0 — re-read the rights (after a 403, every 10 minutes, when the window comes back). Turned-off modules close at once. */
    async refreshRights(){
      if (this.rightsBusy || !this.ready) return; this.rightsBusy = true;
      try { const r = await fetch('api.php?action=rights', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json();
        if (!r.ok || !j.success) return;
        const old = this.rights; this.rights = j.data;
        const docChanged = JSON.stringify(old.docRights || []) !== JSON.stringify(j.data.docRights || []);   // v4.0 phase 2: Super User document rights
        if (old.version === j.data.version && old.administration === j.data.administration && JSON.stringify(old.modules) === JSON.stringify(j.data.modules) && JSON.stringify(old.adminRights) === JSON.stringify(j.data.adminRights) && !docChanged) return;
        this.loadServices();   // the Home cards follow the rights: a new module gets its card, a revoked one loses it
        if (docChanged && this.dm.available) await this.loadDm();
        if (!this.can('chats')) this.msg.available = false; else if (!this.msg.available) this.loadMsg();
        if (!this.can('projects')) this.tk.available = false; else if (!this.tk.available) this.loadTk();
        if (!this.can('tracking')) this.dm.available = false; else if (!this.dm.available) this.loadDm();
        if (!this.can('facilities')) this.fb.available = false; else if (!this.fb.available) this.loadFb();
        if (!this.can('joborders')) this.jo.available = false; else if (!this.jo.available) this.loadJo();
        if (!this.can('donations')) this.ar.available = false;
        else if (!this.ar.available) { try { Object.assign(this.ar, await this.arGet('init'), {available:true, error:''}); this.loadOverview(); } catch (e) {} }
        if (!this.allowed(this.view)) this.go(this.firstView());
      } catch (e) {} finally { this.rightsBusy = false; } },
    async loadServices(){ try { const d = await this.request('services'); if (d && Array.isArray(d.cards)) this.services = d; } catch (e) { /* the cards stay as they were */ } },
    toggleNav(m){ this.nav = this.nav === m ? '' : m; },
    /** An internal service card opens its screen. DMTS / OG Workspace cards are small forms (handled by the browser: they post to sso.php); the other systems are plain same-tab links. */
    /* v4.7.1: IT Support's own menu, shown in the Workspace sidebar; a press opens that IT Support page in the frame */
/* v4.7.2: who is an approver (asked of the Leave / Travel servers, which decide it), and how many requests wait for them */
async loadApv(){ const a = {leave:false, travel:false, hr:false, waiting:0, loaded:true};
  await Promise.all(['leave', 'travel'].filter(k => this.can(k)).map(async k => { try { const d = await this.call(k + '/api.php', {params:{action:'init'}});
    if (d && d.approver) { if ((d.approver.stages || []).length) a[k] = true; a.waiting += +d.approver.waiting || 0; } if (k === 'leave' && d && d.can_manage_credits) a.hr = true; } catch (e) { /* this module is off for the person */ } }));
  this.apv = a; },
apvOpenReq(r){ this.apvOpen = +r.id; this.go(r.kind === 'leave' ? 'apv-leave' : 'apv-travel'); },
itsGo(it){ this.go('it-support'); window.dispatchEvent(new CustomEvent('its-go', {detail:'#'+it.key+(it.query||'')})); },
itsIcon(n){ return ({chart:'table', chat:'mail', checkCircle:'check', eye:'search', fileText:'file', idCard:'idcard', log:'history', play:'send', profile:'user', question:'alert', settings:'shield', tasks:'check', ticket:'tag', undo:'repeat', userCheck:'user', x:'close'})[n] || n || 'headset'; },
openService(c){
      if (c && c.key === 'tracking' && !this.dm.available) { this.toast(this.dm.error || 'The Tracking System is still loading. Try again in a moment.'); return; }   // v4.4.0: the card stays (it replaced the DMTS card) and says why it cannot open
      if (c && c.kind === 'internal' && c.view) this.go(c.view); },
    fbFail(e){ if (e.status === 401 || e.status === 419) this.sessionExpired = true; this.error = e.message; },
    async loadFb(){ if (!this.can('facilities')) { this.fb.available = false; return; } try { const d = await this.call('facilities/api.php', {params:{action:'init'}}); Object.assign(this.fb, d, {available:true}); } catch (e) { this.fb.available = false; if (e.status !== 403 && e.status !== 503) this.error = e.message; } },
    async loadMsg(){ if (!this.can('chats')) { this.msg.available = false; return; } try { const d = await this.call('messenger/api.php', {params:{action:'init'}}); const b = d.buzz; delete d.buzz; Object.assign(this.msg, d, {available:true, error:''}); this.onBuzz(b);
        /* v4.0 phase 3: Chats has ONE poller for the whole page (window.wsChatPoll, assets/messenger.js): the badge and
           the buzz banner follow it instead of a second timer. Without it (older files), the 10 s unread check stays. */
        if (window.wsChatPoll && typeof window.wsChatPoll.subscribe === 'function') { window.wsChatPoll.identify(+((this.user || {}).id || 0)); if (!this._chatUnsub) this._chatUnsub = window.wsChatPoll.subscribe(s => this.onChatState(s));
          if (!this._chatShell) this._chatShell = window.wsChatPoll.register('shell', {visible: () => true});   // "online" = PGR-WORKSPACE open on screen (any page), not only Chats
        }
        else if (!this._msgT) this._msgT = setInterval(() => { if (!document.hidden && this.msg.available) this.loadMsgUnread(); }, 10000); }
      catch (e) { this.msg.available = false; this.msg.error = e.status === 503 ? e.message : ''; } },
    /** State pushed by window.wsChatPoll: the badge keeps the last known number (never zeroed by an error); 401/419 means the session ended. */
    onChatState(r){
      if (!r || typeof r !== 'object' || !this.msg.available) return;
      if (r.status === 401 || r.status === 419) { if (r.stopped === 'account') this.error = r.error || 'You signed in as someone else in another tab. Reload this page.'; else this.sessionExpired = true; return; }
      if (typeof r.unread === 'number') { this.msg.unread = r.unread; this.setBadge(); }
      this.onBuzz(r.buzz);
    },
    /* ---------------- Notification centre (desktop) — the same notifications as the phone's Alerts */
    async loadInbox(quiet){ if (!quiet) this.inbox.busy = true;
      try { const f = this.inbox.filter; const r = await fetch('notify/api.php?action=alerts' + (f ? '&module=' + encodeURIComponent(f) : ''), {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json();
        if (j.success && f === this.inbox.filter) { this.inbox.rows = j.data.rows || []; this.inbox.unread = j.data.unread || 0; this.inbox.byModule = j.data.byModule || {}; this.setBadge(); } } catch (e) {} finally { this.inbox.busy = false; } },
    inboxFilter(f){ this.inbox.filter = f; this.inbox.rows = []; this.loadInbox(); },
    /** Unread count on the installed app's icon (where the browser supports it). */
    setBadge(){ try { const n = (this.inbox.unread || 0) + (this.msg.unread || 0); if ('setAppBadge' in navigator) (n ? navigator.setAppBadge(n) : navigator.clearAppBadge()).catch(() => {}); } catch (e) {} },
    toggleInbox(){ this.createOpen = false; this.inbox.open = !this.inbox.open; if (this.inbox.open) this.loadInbox(); },
    async inboxReadAll(){ try { const f = this.inbox.filter; const d = await this.call('notify/api.php', {method:'POST', body:{action:'read_all', ...(f ? {module:f} : {})}}); this.inbox.rows.forEach(n => { n.ReadAt = n.ReadAt || 'now'; }); this.inbox.unread = d.unread || 0; if (f) this.inbox.byModule[f] = 0; else this.inbox.byModule = {}; this.setBadge(); } catch (e) { this.fbFail(e); } },
    inboxModule(n){ const m = String(n.Module || n.EventType || ''); return PRJ_NOTE.test(String(n.EventType || '')) || PRJ_NOTE.test(String(n.Module || '')) ? 'projects' : m.startsWith('ar') ? 'donations' : m.startsWith('fb') ? 'facilities' : m.startsWith('jo') ? 'joborders' : m.startsWith('dm') ? 'documents' : (m === 'leave' || m === 'travel') ? 'requests' : 'other'; },
    inboxIcon(n){ return {projects:'check', donations:'gift', facilities:'calendar', joborders:'briefcase', documents:'file', requests:'calendar'}[this.inboxModule(n)] || 'bell'; },
    inboxWhen(v){ const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return ''; const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])), s = (Date.now() - d) / 1000;
      if (s < 60) return 'just now'; if (s < 3600) return Math.floor(s / 60) + ' min ago'; if (s < 86400) return Math.floor(s / 3600) + ' h ago'; return d.toLocaleDateString('en-PH', {month:'short', day:'numeric'}); },
    async openInboxItem(n){
      try { const r = await fetch('notify/api.php?action=open&id=' + n.Id, {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json();
        if (!j.success) throw Object.assign(Error(j.message || 'This notification cannot be opened.'), {status:r.status});
        if (!n.ReadAt) { n.ReadAt = 'now'; this.inbox.unread = Math.max(0, this.inbox.unread - 1); } this.inbox.open = false; this.openRoute(j.data.route); }
      catch (e) { this.fbFail(e); } },
    /** A notification's route (shared with the phone) → the matching desktop screen. "route#anchor" also scrolls to that item and highlights it. */
    arFollowup(ids){ if (window.ogFollowup) window.ogFollowup.open('donation', ids, 'Donations'); },
    arPickAll(on){ const ids = this.list.rows.map(r => r.Id); this.arPicked = on ? Array.from(new Set(this.arPicked.concat(ids))) : this.arPicked.filter(id => !ids.includes(id)); },
    openRoute(r){ r = String(r || ''); let m; const hash = r.indexOf('#'); const anchor = hash > 0 ? r.slice(hash + 1) : ''; if (hash > 0) r = r.slice(0, hash);
      const focus = () => { if (anchor) ogFocus(anchor); };
      if ((m = r.match(/^(?:tk|prj)\/(\d+)$/))) { sessionStorage.setItem('og-open-task', m[1]); if (anchor) sessionStorage.setItem('og-open-anchor', anchor);   // tk/<id> is the spelling stored before v4.6.0 (and written by the older OG Workspace), prj/<id> the new one
        const to = this.view.startsWith('prj-') && this.view !== 'prj-project' && this.view !== 'prj-projects' ? this.view : 'prj-mine';
        if (this.view === to) window.dispatchEvent(new Event('og-open-task')); else this.go(to); return; }   // the task pane highlights og-open-anchor itself
      if ((m = r.match(/^(?:tk|prj)-project:(\d+)$/))) { sessionStorage.setItem('og-project', m[1]); if (anchor) sessionStorage.setItem('og-project-anchor', anchor); if (this.view === 'prj-project') window.dispatchEvent(new Event('og-open-project')); else this.go('prj-project'); focus(); return; }   // v4.16.0: #m-<id> = a project message
      if ((m = r.match(/^ar\/(\d+)$/))) { this.go('requests'); this.$nextTick(() => this.openPeek(+m[1])); return; }
      if ((m = r.match(/^(lv|tr)\/(\d+)$/))) { this.go(m[1] === 'lv' ? 'leave' : 'travel', {id:+m[2]}); return; }   // v4.0.6: a Leave / Travel notification opens that request (nothing is printed or approved by opening it)
      if ((m = r.match(/^memos\/(\d+)$/))) { sessionStorage.setItem('og-memo', m[1]); if (this.view === 'memos') window.dispatchEvent(new Event('og-open-memo')); else this.go('memos'); return; }   // v4.15.0: a new office memo
      if ((m = r.match(/^msg\/(\d+)$/))) { this.openChat(+m[1], anchor); return; }
      if ((m = r.match(/^dm\/(.+)$/))) { const code = m[1]; sessionStorage.setItem('og-open-doc', code); if (!this.view.startsWith('dm-') || this.view === 'dm-insights') this.go('dm-my-created');
        this.$nextTick(() => window.dispatchEvent(new CustomEvent('og-open-doc', {detail:code}))); focus(); return; }
      const map = {'prj-mine':'prj-mine', 'prj-team':'prj-team', 'prj-assigned':'prj-assigned', 'prj-monitoring':'prj-monitoring', 'tk-mine':'prj-mine', 'tk-team':'prj-team', 'tk-assigned':'prj-assigned', 'tk-monitoring':'prj-monitoring', 'ar-list/approved':'t-approved', 'ar-list/returned':'t-returned', 'ar-list/processing':'t-processing',
        'jo-approval':'jo-orders', 'jo-approved':'jo-orders', 'jo-ending':'jo-orders', 'jo-dtr':'jo-dtr', 'dm-queue':'dm-queue-incoming', 'dm-insights':'dm-insights', 'dm-ship':'dm-ship', today:'today', me:'profile'};
      if (map[r]) { this.go(map[r]); focus(); return; }
      if (/^jo\//.test(r)) return this.go('jo-orders');
      if (/^fb\//.test(r)) return this.go('fb-bookings');
      this.go('home'); },
    /** Opens a chat: in a pop-up chat box (Facebook-style dock) when there is room, else the full Chats page. */
    openChat(id, anchor){ const msgId = anchor && /^m-\d+$/.test(anchor) ? +anchor.slice(2) : 0;
      if (this.view !== 'chat' && window.ogChatDock && window.ogChatDock.open(+id, {message:msgId, focus:true})) return;
      sessionStorage.setItem('og-open-chat', String(id) + (msgId ? '#m-' + msgId : '')); if (this.view === 'chat') { this.view = 'home'; this.$nextTick(() => this.go('chat')); } else this.go('chat'); },
    /* ---------------- + Create (top bar) */
    /* v3.30: Tracking System › Create Document: opens My Documents with the same Create document form */
    createDocument(){ this.createOpen = false; this.inbox.open = false; sessionStorage.setItem('og-new', 'document');
      if (this.view === 'dm-my-created') { this.view = 'home'; this.$nextTick(() => this.go('dm-my-created')); } else this.go('dm-my-created'); },
    createNew(key){ this.createOpen = false; this.inbox.open = false; sessionStorage.setItem('og-new', key);
      const to = {task:'prj-assigned', project:'prj-projects', document:'dm-my-created', chat:'chat', booking:'fb-new'}[key];
      if (key === 'booking') sessionStorage.removeItem('og-new');
      if (this.view === to) { this.view = 'home'; this.$nextTick(() => this.go(to)); } else this.go(to); },
    async loadMsgUnread(){ try { const r = await fetch('messenger/api.php?action=unread', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json(); if (j.success) { this.msg.unread = j.data.unread; this.onBuzz(j.data.buzz); this.setBadge(); } } catch (e) {} },
    /** A buzz sent to me: ring once (sound, vibration, shake) and show a banner with "Open". */
    onBuzz(b){ if (!b) return; let seen = 0; try { seen = Number(localStorage.getItem('og-buzz-seen') || 0); } catch (e) {} if (b.id <= seen) return;
      try { localStorage.setItem('og-buzz-seen', String(b.id)); } catch (e) {} this.msg.buzz = b; if (window.ogTitle) window.ogTitle.note('buzz'); if (window.ogBuzz) window.ogBuzz(); clearTimeout(this._buzzT); this._buzzT = setTimeout(() => { this.msg.buzz = null; }, 30000); },
    openBuzz(){ const b = this.msg.buzz; this.msg.buzz = null; if (!b) return; this.openChat(b.conversation); },
    /* v4.0.5: the picture added in PGR-WORKSPACE, otherwise the HRMIS one (kept from the HRMIS sign-in); size 'l' = the larger picture (profile card) */
    photoUrl(id, size){ let v = (this.msg.photos || {})[id]; if (!v && this.user && +id === +this.user.id) v = this.myPhoto.version;
      return v ? 'photo.php?u=' + encodeURIComponent(id) + '&v=' + encodeURIComponent(v) + (size === 'l' ? '&s=l' : '') : ''; },
    setMyPhoto(version, own){ this.myPhoto = {...this.myPhoto, version:version || null, own:!!own}; const p = {...(this.msg.photos || {})}; if (version) p[this.user.id] = version; else delete p[this.user.id]; this.msg.photos = p; },
    async choosePhoto(ev){ const f = ev.target.files[0]; ev.target.value = ''; if (!f) return; if (!/^image\//.test(f.type)) { this.error = 'Choose a photo (JPG or PNG).'; return; }
      this.photoBusy = true;
      try {
        const img = await new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => no(Error('That photo could not be read. Try another one.')); i.src = URL.createObjectURL(f); });
        const side = Math.min(img.naturalWidth, img.naturalHeight), c = document.createElement('canvas'); c.width = c.height = 256;
        c.getContext('2d').drawImage(img, (img.naturalWidth - side) / 2, (img.naturalHeight - side) / 2, side, side, 0, 0, 256, 256); URL.revokeObjectURL(img.src);
        const blob = await new Promise(ok => c.toBlob(ok, 'image/jpeg', .85));
        const r = await fetch('photo.php?action=save', {method:'POST', credentials:'same-origin', headers:{'Content-Type':'image/jpeg', 'X-CSRF-Token':this.csrf, Accept:'application/json'}, body:blob});
        const j = await r.json(); if (!r.ok || !j.success) throw Error(j.message || j.error || 'The photo could not be saved.');
        this.setMyPhoto(j.data.version, true); this.toast(j.message || 'Profile picture saved.');
      } catch (e) { this.error = e.message; } finally { this.photoBusy = false; } },
    async removePhoto(){ if (!confirm(this.myPhoto.hrmis ? 'Remove your picture? Your HRMIS picture is shown again.' : 'Remove your profile picture?')) return; this.photoBusy = true;
      try { const r = await fetch('photo.php?action=remove', {method:'POST', credentials:'same-origin', headers:{'X-CSRF-Token':this.csrf, Accept:'application/json'}}); const j = await r.json(); if (!j.success) throw Error(j.message || 'Not removed.');
        this.setMyPhoto(j.data && j.data.version, false); this.toast(this.myPhoto.version ? 'Your picture was removed. Your HRMIS picture is shown.' : 'Profile picture removed.'); } catch (e) { this.error = e.message; } finally { this.photoBusy = false; } },
    async loadTk(){ if (!this.can('projects')) { this.tk.available = false; return; } try { const d = await this.call('projects/api.php', {params:{action:'init'}}); Object.assign(this.tk, d, {available:true, error:''}); } catch (e) { this.tk.available = false; this.tk.error = e.message || 'Projects could not be loaded.'; this.tk.status = e.status || 0; } },
    async loadDm(){
      if (!this.can('tracking')) { this.dm.available = false; return; }
      try { const d = await this.call('dmts/api.php', {params:{action:'init'}}); Object.assign(this.dm, d, {available:true, error:'', status:0}); this.loadDmCounts(); }
      catch (e) { this.dm.available = false; this.dm.error = e.message || 'Documents could not be loaded.'; this.dm.status = e.status || 0; }
    },
    /** The Documents counts can take a while on a large DMTS; they load after the page, with a longer wait, and never hide the module. */
    async loadDmCounts(){
      if (!this.dm.available || this._dmCounting) return; this._dmCounting = true;
      const ctl = new AbortController(), t = setTimeout(() => ctl.abort(), 120000);
      try { const r = await fetch('dmts/api.php?action=counts', {credentials:'same-origin', headers:{Accept:'application/json'}, signal:ctl.signal}); const j = await r.json(); if (r.ok && j.success) this.dm.counts = j.data; }
      catch (e) {} finally { clearTimeout(t); this._dmCounting = false; }
    },
    async loadJo(){ if (!this.can('joborders')) { this.jo.available = false; return; } try { const d = await this.call('joborders/api.php', {params:{action:'init'}}); Object.assign(this.jo, d, {available:true, installError:''}); } catch (e) { this.jo.available = false; this.jo.installError = e.status === 503 ? e.message : ''; if (e.status !== 403 && e.status !== 503) this.error = e.message; } },
    async loadJoFeed(){
      if (!this.jo.available) { this.joFeed = {awaiting:[], drafts:[], loaded:true}; return; }
      try { const d = await this.call('joborders/api.php', {params:{action:'feed'}}); this.joFeed = {awaiting:d.awaiting || [], drafts:d.drafts || [], loaded:true}; if (d.counts) this.jo.counts = d.counts; } catch { this.joFeed.loaded = true; }
    },
    async loadFbFeed(){
      if (!this.fb.available) { this.fbFeed = {new:[], payment:[], paid:[], loaded:true}; return; }
      try {
        const get = tab => this.call('facilities/api.php', {params:{action:'list', tab, pageSize:8}});
        const [n, p, a] = await Promise.all([get('new'), get('payment'), get('paid')]);
        this.fbFeed = {new:n.rows || [], payment:p.rows || [], paid:a.rows || [], loaded:true}; if (n.counts) this.fb.counts = n.counts;
      } catch { this.fbFeed.loaded = true; }
    },
    /** v4.0.6: Leave / Travel approvals waiting for me and my own returned requests (Home → Needs your action). Ids and routes only; the server filters by role and module access. */
    loadWfFeed(force){
      if (!this.can('leave') && !this.can('travel')) { this.wfFeed = {items:[], counts:{approvals:0, corrections:0}, loaded:true}; return Promise.resolve(); }
      if (this._wfP && !force) return this._wfP;   // the page start and the first move to Home ask in the same second: one request serves both
      const p = (async () => {
        try { const d = await this.call('api.php', {params:{action:'wf_feed'}}); this.wfFeed = {items:d.items || [], counts:d.counts || {approvals:0, corrections:0}, loaded:true, unavailable:d.unavailable || ''}; } catch { this.wfFeed.loaded = true; }
      })();
      this._wfP = p; p.finally(() => setTimeout(() => { if (this._wfP === p) this._wfP = null; }, 3000));
      return p;
    },
    wfChanged(){ this.loadWfFeed(true); this.loadApv(); },
    /** Home's data: reload when Home opens, unless it was loaded under HOME_FRESH_MS ago and nothing was saved since (see HOME_FRESH_MS). force = always. */
    refreshHome(force){
      const t = Date.now();
      if (!force && this._homeAt && t - this._homeAt < HOME_FRESH_MS && (window.__ogPostAt || 0) < this._homeAt) return;
      this._homeAt = t;
      this.loadOverview(); this.loadFbFeed(); this.loadJoFeed(); this.loadWfFeed(); this.loadApv(); if (this.isSuperAdmin) this.updateSummary();
    },
    wfCount(kind){ return (this.wfFeed.items || []).filter(i => i.kind === kind).length; },
    async fbCounts(){ if (!this.fb.available) return; try { this.fb.counts = await this.call('facilities/api.php', {params:{action:'counts'}}); } catch {} },
    fileCategory: c => ({letter:'Letter',support:'Supporting',signed_copy:'Signed copy',other:'Other'})[c] || c,
    fileSize: b => b > 1048576 ? (b/1048576).toFixed(1)+' MB' : Math.max(1, Math.round(b/1024))+' KB',
    pct: (a,b) => b > 0 ? Math.round(Math.max(0,a)*100/b) : 0,
    signed: n => (n > 0 ? '+' : '')+n,
    barWidth: (v,max) => Math.max(0.5, Number(v)*100/max)+'%',
    lowerFirst: s => s ? s.charAt(0).toLowerCase()+s.slice(1) : '',
    fmtDate: v => { const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MONTHS[+m[2]-1]+' '+(+m[3]) : (v || ''); },
    periodLabel: p => { const m = String(p||'').match(/^(\d{4})-(\d{2})$/); return m ? ['January','February','March','April','May','June','July','August','September','October','November','December'][+m[2]-1]+' '+m[1] : p; },
    pesoInput: s => { const c = pesoInputToCents(s); return c === null ? '' : peso(c); },
    defaultFor(key){ const out = []; for (const [t,list] of Object.entries(this.ar.defaultDocuments)) if (list.includes(key)) out.push(t==='in_kind'?'in-kind':'financial'); return out.join(' and ') || '—'; },
    exportUrl(kind){
      const p = kind === 'vouchers' ? {kind, year:this.budget.year, voucherStatus:this.budget.filter, q:this.budget.q}
        : {kind, q:this.filters.q, status:this.dbView === 'table' ? this.filters.status : '', type:this.filters.type, municipality:this.filters.municipality, sort:this.filters.sort};
      return 'assistance/export.php?'+new URLSearchParams(p);
    },
    // Particulars fill in automatically: "<payee> for the <purpose / event>" (payee blank = requesting party).
    // Same rule as ar_auto_particulars() in PHP. Editing the box by hand stops the automatic fill until it is reset or cleared.
    autoParticulars(f){
      const who = (f.assistanceType !== 'in_kind' && String(f.payee||'').trim()) || String(f.applicant||'').trim();   // in-kind: no payee
      let what = String(f.purpose||'').replace(/\s+/g,' ').trim().replace(/^for\s+/i,'');
      const det = what.match(/^(the|a|an|his|her|their|its|our|my|this|these|those)(\s.*)$/i);
      if (det) what = det[1].toLowerCase()+det[2]; else if (what) what = 'the '+what;
      return who && what ? who+' for '+what : (who || '');
    },
    syncParticulars(){ const f = this.form; if (f.particularsAuto !== false) { f.particulars = this.autoParticulars(f); f.particularsAuto = true; } },
    // Fixed opening words of the ObR / DV particulars (same wording as ar_particulars_prefix in PHP).
    particularsPrefix(type, form){
      const inKind = type === 'in_kind';
      if (form === 'DV') return inKind ? 'Payment for the purchase of in-kind assistance for' : 'Payment of financial assistance to';
      return inKind ? 'To obligate the amount for the purchase of in-kind assistance for' : 'To obligate the amount for financial assistance to';
    },
    toast(m){ clearTimeout(this.noticeTimer); this.notice = m; this.noticeTimer = setTimeout(()=>{ this.notice=''; }, 5000); },

    /* ------------------------------------------------------------ transport */
    async call(url, {method='GET', params={}, body=null, file=null, raw=null, signal=null} = {}){
      const controller = new AbortController(), stop = () => controller.abort();
      signal?.addEventListener('abort', stop, {once:true});
      const timer = setTimeout(stop, file ? 120000 : 30000);
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json','X-CSRF-Token':this.csrf}, signal:controller.signal};
      if (method === 'GET') url += '?'+new URLSearchParams(params);
      else if (raw !== null) { opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
      else if (file !== null) { const fd = new FormData(); fd.append('payload', JSON.stringify(body)); if (file) fd.append('file', file); opts.body = fd; }
      else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({...body, csrf:this.csrf}); }
      try {
        const res = await fetch(url, opts);
        if (!(res.headers.get('Content-Type') || '').includes('application/json')) {
          // Show what the server actually said, so the cause is visible without opening the server log.
          let said = ''; try { said = (await res.text()).replace(/<(script|style)[\s\S]*?<\/\1>/gi,' ').replace(/<[^>]+>/g,' ').replace(/&nbsp;/g,' ').replace(/\s+/g,' ').trim().slice(0, 300); } catch {}
          const pageErr = Error('The server returned a page instead of data (HTTP '+res.status+(res.statusText?' '+res.statusText:'')+').'+(said?' The server said: “'+said+'”':'')+' Reload OG and try again.');
          pageErr.status = res.status; throw pageErr;
        }
        const out = await res.json();
        if (!res.ok || !out.success) { if (res.status === 401 || res.status === 419) this.sessionExpired = true; if (res.status === 403) setTimeout(() => this.refreshRights(), 50); const e = Error(out.message || 'The request could not be completed.'); e.status = res.status; throw e; }
        if (out.message && method === 'POST') this.toast(out.message);
        if (method === 'POST' && raw === null && file === null && !/notify\/api\.php$/.test(url) && body?.action !== 'logout') window.OGPush?.flush();
        return out.data;
      } catch (e) {
        if (e.name === 'AbortError' && !signal?.aborted) throw Error(method === 'POST' ? 'The server took too long to answer. Refresh to check whether it was saved before trying again.' : 'The request timed out. Please try again.');
        throw e;
      } finally { clearTimeout(timer); signal?.removeEventListener('abort', stop); }
    },
    request(action, data={}, method='GET', signal=null){ return this.call('api.php', method==='GET' ? {params:{action,...data}, signal} : {method, body:{action,...data}}); },
    arGet(action, params={}){ return this.call('assistance/api.php', {params:{action,...params}}); },
    arPost(action, body={}, file=null){ return this.call('assistance/api.php', {method:'POST', body:{action, command:uuid(), ...body}, file}); },
    /** Sends a file in parts smaller than the server's upload limit (no php.ini / IIS changes needed). Returns the upload id. */
    async uploadFile(file){
      if (file.size > (Number(this.ar.maxFileBytes) || 15*1024*1024)) throw Error('The file is larger than 15 MB. Scan at a lower resolution and try again.');
      // Start from the size this computer last got through (or the server's PHP limit). If something in front of PHP
      // (IIS request limits, a proxy) answers 413 "too large", halve the part size and start again — down to 16 KB.
      const serverMax = Number(this.ar.chunkBytes) || 1536*1024, MIN = 16*1024;
      let size = Math.min(serverMax, Number(store.get('uploadPart')) || serverMax);
      this.uploadPct = 0;
      try {
        for (;;) {
          const total = Math.max(1, Math.ceil(file.size / size)), id = uuid();
          try {
            for (let i = 0; i < total; i++) {
              // Each part goes as raw bytes; details travel in the address. No PHP temporary upload files are involved.
              const qs = new URLSearchParams({action:'chunk', uploadId:id, index:i, total, size:file.size, name:file.name});
              await this.call('assistance/api.php?'+qs, {method:'POST', raw:file.slice(i*size, (i+1)*size)});
              this.uploadPct = Math.round((i+1)*100/total);
            }
            store.set('uploadPart', String(size));
            return id;
          } catch (e) {
            if (e.status !== 413 || size <= MIN) throw e.status === 413 ? Error('The server refuses even small uploads (HTTP 413). Please send this message to IT: a request-size limit in front of PHP is blocking uploads.') : e;
            size = Math.max(MIN, Math.floor(Math.min(size, file.size) / 2)); this.uploadPct = 0;   // halve what was actually sent
          }
        }
      } finally { setTimeout(() => { this.uploadPct = null; }, 300); }
    },

    /* ------------------------------------------------------------ startup / routing */
    async initialize(){
      this.error = '';
      try {
        const d = await this.request('bootstrap'); this.user = d.user; this.imp = d.imp || {on:false}; this.csrf = d.csrf; this.stats = d.dashboard.stats; this.activity = d.dashboard.activity; if (d.rights) this.rights = d.rights; if (d.services && Array.isArray(d.services.cards)) this.services = d.services;
        if (d.photo) this.myPhoto = {version:d.photo.version || null, own:!!d.photo.own, hrmis:!!d.photo.hrmis, hrmisReady:!!d.photo.hrmisReady};
        try {
          if (!this.can('donations')) throw Object.assign(Error(''), {status:403});
          const init = await this.arGet('init');
          Object.assign(this.ar, init, {available:true, error:''}); this.budget.year = init.year;
          await this.loadOverview();
        } catch (e) { this.ar.available = false; this.ar.error = e.status === 403 ? '' : e.message; }
        await Promise.all([this.loadFb(), this.loadJo(), this.loadDm(), this.loadTk(), this.loadMsg(), this.loadToday()]);
      this.loadInbox(true); if (!this._inboxT) this._inboxT = setInterval(() => { if (!document.hidden) this.loadInbox(true); }, 60000); this.loadFbFeed(); this.loadJoFeed(); this.loadWfFeed(); this.loadApv(); this._homeAt = Date.now();   /* v4.8.3: the Approvals card (approvers) also loads at start-up */   // the start-up requests above are Home's data: opening Home in a moment does not repeat them
        this.ready = true;
        this.fromHash();
        this.bootDone();
      } catch (e) { this.error = e.message; this.bootFail(e); }
    },
    /** Branded loading view (static in dashboard.php so it shows before the app starts). */
    bootDone(){ const b = document.getElementById('og-boot'); if (b) { b.style.transition = 'opacity .25s'; b.style.opacity = '0'; setTimeout(() => b.remove(), 260); } },
    bootFail(e){
      const b = document.getElementById('og-boot'); if (!b) return;
      const msg = document.getElementById('og-boot-msg'), act = document.getElementById('og-boot-act'), spin = b.querySelector('.og-spin');
      if (spin) spin.hidden = true; act.hidden = false; act.innerHTML = '';
      const btn = (label, cls, fn) => { const x = document.createElement('button'); x.type = 'button'; x.className = 'btn '+cls; x.textContent = label; x.addEventListener('click', fn); act.appendChild(x); };
      if (e && (e.status === 401 || e.status === 419)) { msg.textContent = 'Your session has ended. Sign in again to continue.'; btn('Sign in', '', () => { const h = (location.hash||'').replace(/[^A-Za-z0-9#\/_-]/g,'').slice(0,81); location.assign('./' + (h.length > 1 ? '?next=' + encodeURIComponent(h) : '')); }); return; }   /* v4.9.1: no page names in the address */
      const offline = !navigator.onLine || /fetch|network|load failed/i.test(e && e.message || '');
      msg.textContent = offline ? 'PGR-WORKSPACE cannot be reached. Check your connection (Wi-Fi or mobile data), then try again.' : (e && e.message || 'PGR-WORKSPACE could not start.');
      btn('Try again', '', () => { act.hidden = true; if (spin) spin.hidden = false; msg.textContent = 'Opening your workspace…'; this.initialize(); });
    },
    /** v4.9.5: close the Home install banner on this device for 30 days (the menu item and the top-bar button stay). */
    installBannerHide(){ this.installHidden = true; try { localStorage.setItem('og.installBannerHidden', String(Date.now())); } catch (e) {} },
    /** Install PGR-WORKSPACE (phone menu): the browser's own prompt when it offers one, otherwise the steps for this browser. */
    async installTap(){
      this.drawer = false;
      const st = OGInstall.state();
      if (st.canPrompt) {
        const r = await OGInstall.prompt();
        if (r === 'accepted') { this.toast('Installing PGR-WORKSPACE… Open it from your Home Screen.'); return; }
        if (r === 'dismissed') { this.toast('Not installed. You can install it any time from this menu.'); return; }
      }
      this.installDlg = {...OGInstall.steps(st.platform), installed:st.installedHint};
    },
    fromHash(){
      const h = location.hash.slice(1), m = h.match(/^r\/(\d+)(?:\/(\w+))?$/);
      if (m && this.ar.available) { this.go('requests', {}, true); this.openPeek(Number(m[1]), m[2] || 'details'); return; }
      { const lm = h.match(/^(leave|travel)(?:\/(\d+))?$/); if (lm) { this.go(lm[1], lm[2] ? {id:+lm[2]} : {}, true); return; } }   // v4.0.6
      { const mt = h.match(/^meetings(?:\/|\?c=)([A-Za-z0-9-]{1,40})$/); if (mt) { window.OG_MEET_CODE = mt[1]; this.go('meetings', {}, true); return; } }   // v5.4.0: a meeting link from an invitation (#meetings/CODE)
      if (h === 'new-request' && this.ar.available) { this.go('requests', {}, true); if (this.canStaff) this.openCreate(); return; }   // from the phone app's New button
      this.go(h || 'home', {}, true);
    },
    allowed(v){
      if (v === 'profile' || v === 'home') return true;   // My Profile: own account settings are always reachable. Home: the portal home page is the way to every other screen (v4.0.7 has no side menu on it), so it always opens
      const mod = VIEW_MODULE(v); if (mod && !this.can(mod)) return false;
      if (v === 'admin') return this.isAdmin;
      if (Object.prototype.hasOwnProperty.call(ADMIN_VIEWS, v)) return this.adminCan(ADMIN_VIEWS[v]) && (v !== 'dm-admin' || (this.dm.available && !!this.dm.accountAdmin));
      if (v === 'dm-monitor') return this.dm.available && this.adminCan('monitoring');
      if (v === 'dm-monitor-dept') return this.dm.available && this.isOgSuper;
      if (['home','directory','meetings','leave','travel','dtr','cheques','idreq','memos'].includes(v)) return true;   // v4.15.0: Office Memos (the server shows only the memos addressed to the account)
   // v4.9.9: ID Request (staff rights are checked by the server)   // v4.9.4: PTO Cheque Inquiry (a public search; everyone)   // v4.7.3: My DTR (the server shows only the person's own record)
if (v === 'wf-approvals' || v === 'apv-leave' || v === 'apv-travel' || v === 'apv-balances') {   // v4.7.2: approvers only (any Leave / Travel step, or HR for the balances); before the check has run the screen opens and shows what the server gives
  if (!this.apv.loaded) return this.can('leave') || this.can('travel');
  return v === 'apv-balances' ? this.apv.hr : v === 'apv-leave' ? this.apv.leave || this.apv.hr : v === 'apv-travel' ? this.apv.travel : this.apv.leave || this.apv.travel || this.apv.hr; }
if (v === 'it-support') return (this.services.cards || []).some(c => c.key === 'it_support');   // IT Support inside the Workspace (assets/it-support.js)   // Leave / Travel: the module right was checked above (VIEW_MODULE); the server checks every call
      if (v === 'attendance') return this.can('attendance');
      if (v === 'today') return true;   // v4.0: every account with Today sees its own day (the office view only for the management list)
      if (v === 'dm-insights') return this.dm.available;
      if (v === 'dm-all') return this.dm.available && this.dmSu('view_all');   // v4.0 phase 2: Super User — All Offices
      if (['requests','budget','ar-activity','t-approved','t-processing','t-completed','t-returned'].includes(v)) return this.ar.available;
      if (v === 'approvals') return this.canApprove;
      if (v === 'forms' || v === 'import') return this.canManage;
      if (['users','activity'].includes(v)) return false;   // handled above (Administration rights)
      if (v.startsWith('fb-')) return this.fb.available && ['fb-calendar','fb-new','fb-payment','fb-approval','fb-bookings','fb-facilities','fb-settings'].includes(v);
      if (v === 'chat') return this.msg.available;
      if (v.startsWith('prj-')) return this.tk.available && (['prj-mine','prj-assigned','prj-compliance','prj-projects','prj-project','prj-monitoring'].includes(v) || (v === 'prj-team' && (this.tk.me.head || this.tk.me.super)) || (v === 'prj-settings' && this.tk.me.super));
      if (v.startsWith('dm-')) return this.dm.available && ['dm-track','dm-home','dm-my-created','dm-my-processing','dm-my-completed','dm-office-created','dm-office-processing','dm-office-completed','dm-queue-incoming','dm-queue-pending','dm-queue-released','dm-act-received','dm-act-released','dm-my-transferred','dm-act-incoming','dm-act-pending','dm-act-transferred','dm-monitor','dm-monitor-dept','dm-scan','dm-ship','dm-messages','dm-slips','dm-analytics','dm-reports'].includes(v);
      if (v.startsWith('jo-')) return this.jo.available && (['jo-orders','jo-approval','jo-approved','jo-persons','jo-dtr'].includes(v) || (v === 'jo-settings' && this.joCanStaff));
      return false;
    },
    go(v, opts={}, fromHash=false){
      const pfRaw = String(v);   // v4.9.8: #esignature opens the E-signature tab of My Profile
      v = Object.prototype.hasOwnProperty.call(VIEW_ALIAS, v) ? VIEW_ALIAS[v] : v;   // v4.0 aliases (own keys only: a hand-typed #constructor or #toString is just an unknown screen)
      { const dl = String(v).match(/^(leave|travel)\/(\d+)$/); if (dl) { v = dl[1]; opts = {...opts, id:+dl[2]}; } }   // v4.0.6: #leave/12 opens that request
      { const pt = String(v).match(/^profile\/(details|signature|security|settings)$/); if (pt) { v = 'profile'; opts = {...opts, tab:pt[1]}; } }   // v4.9.8: #profile/security opens that tab
      if (!this.allowed(v)) v = this.allowed('home') ? 'home' : this.firstView();
      const sameScreen = this.view === v;   // opening a request inside Leave / Travel, or clicking the page you are on, adds no history entry (Back then goes to the previous screen)
      this.view = v; this.drawer = false; if (this.moduleOf(v)) this.nav = this.moduleOf(v);
      if (v === 'profile') { const ok = id => this.pfTabs.some(x => x.id === id); this.pfTab = ok(opts.tab) ? opts.tab : (/^e-?signature$/.test(pfRaw) && ok('signature')) ? 'signature' : (sameScreen && ok(this.pfTab)) ? this.pfTab : 'details'; }
      if (v === 'leave' || v === 'travel') this.wfOpen = opts.id ? +opts.id : 0;
      { const h = '#'+v+((v === 'leave' || v === 'travel') && opts.id ? '/'+(+opts.id) : '')+(v === 'profile' && this.pfTab !== 'details' ? '/'+this.pfTab : '');
        /* v4.0.6: moving to another screen adds a history entry, so the browser's Back/Forward walk Home → OG Workspace → Donations and back; refresh and deep links keep working (the hash is the screen). */
        if (fromHash || sameScreen) { if (!location.hash.startsWith('#r/') && location.hash !== h) history.replaceState(null, '', h); }
        else if (location.hash !== h) history.pushState(null, '', h); }
      if (v === 'home') this.refreshHome();
      if (v === 'admin' && this.adminCan('settings')) this.loadOtpSw();   // v4.9.10
      if (v.startsWith('jo-')) this.loadJo();
      if (v === 'profile') { this.loadNotif(); this.loadPhones(this.user.id); this.loadMyHistory(1); this.loadQuiet(); }
      if (v === 'requests') { if ('status' in opts) this.filters.status = opts.status; if ('municipality' in opts) this.filters.municipality = opts.municipality; this.loadRequests(1); }
      if (v === 'approvals') { this.loadApprovals(); this.loadOverview(); }
      if (v.startsWith('t-')) { const first = this.tabMeta.sorts[0]; Object.assign(this.tab, {rows:[], total:0, sort:first[0], dir:first[2], sortPick:first[0]+'|'+first[2]}); this.loadTab(1); this.loadOverview(); }
      if (v === 'budget') { if (opts.voucherStatus) this.budget.filter = opts.voucherStatus; this.budget.selected = []; this.loadBudget(); }
      if (v === 'ar-activity') this.loadArActivity(1);
      if (v === 'forms') this.loadSettings();
      if (v === 'users') this.loadUsers(1);
      if (v === 'admin') this.refreshRights();
      if (v === 'activity') this.loadAudit(1);
      if (v === 'doc-audit') this.loadDocAudit(1);
      window.scrollTo({top:0});
    },
    /** #app is the mount point, so its own :class is not reactive — keep its classes in step here. */
    syncShell(){ const el = document.getElementById('app'); if (!el) return; el.classList.toggle('collapsed', !!this.collapsed); el.classList.toggle('drawer', !!this.drawer); el.classList.toggle('compact', !this.roomy); el.classList.toggle('nosb', !this.hasSidebar); },
    toggleRoomy(){ this.roomy = !this.roomy; store.set('roomy', this.roomy ? '1' : '0'); },
    toggleSidebar(){ if (this.isNarrow) this.drawer = !this.drawer; else { this.collapsed = !this.collapsed; store.set('collapsed', this.collapsed ? '1' : '0'); } },
    /** Reading preferences (My profile) — stored per device, applied as attributes on <html> so tokens.css switches size/typeface. */
    setPref(key, value){
      this.prefs[key] = value; store.set(key, value);
      const d = document.documentElement;
      if (key === 'textSize') { if (value === 'comfortable') d.setAttribute('data-text', 'comfortable'); else d.removeAttribute('data-text'); }
      if (key === 'font') { if (value === 'segoe' || value === 'system') d.setAttribute('data-font', value); else d.removeAttribute('data-font'); }
    },
    /** v3.29 — signed-in phones (the phone app stays signed in on them for 30 days from last use). Mine, or a person's (Super Admin). */
    async loadPhones(id){
      this.phones = {loaded:false, list:[], days:30, busy:false, error:'', note:'', user:id};
      try { const d = await this.request('devices', id === this.user.id ? {} : {user:id}); if (this.phones.user !== id) return; Object.assign(this.phones, {list:d.devices, days:d.days, loaded:true}); }
      catch (e) { this.phones.loaded = true; this.phones.error = e.message; } },
    async signOutPhone(id, dev){ const p = this.phones; if (p.busy) return; p.busy = true; p.error = ''; p.note = '';
      try { const d = await this.call('api.php', {method:'POST', body:{action:'device_signout', id:dev.id, ...(id === this.user.id ? {} : {user:id})}}); p.list = d.devices; p.note = dev.label + ' was signed out.'; }
      catch (e) { p.error = e.message; } finally { p.busy = false; } },
    async signOutAllPhones(id){ const p = this.phones; if (p.busy) return; p.busy = true; p.error = ''; p.note = '';
      try { const d = await this.call('api.php', {method:'POST', body:{action:'devices_signout_all', ...(id === this.user.id ? {} : {user:id})}}); p.list = d.devices; p.note = d.signedOut ? d.signedOut + ' phone' + (d.signedOut === 1 ? ' was' : 's were') + ' signed out.' : 'No phone was signed in.'; }
      catch (e) { p.error = e.message; } finally { p.busy = false; } },
    async loadMyHistory(page){ const h = this.myHist; h.busy = true;
      try { const d = await this.request('my_history', {page}); h.rows = page > 1 ? h.rows.concat(d.rows) : d.rows; h.page = d.page; h.more = d.more; } catch (e) {} finally { h.busy = false; } },
    async loadQuiet(){ try { Object.assign(this.quiet, await this.request('quiet', {}), {note:''}); } catch (e) {} },
    async saveQuiet(){ const q = this.quiet; q.busy = true; q.note = '';
      try { Object.assign(q, await this.call('api.php', {method:'POST', body:{action:'quiet_save', on:q.on, from:q.from, to:q.to}})); q.note = 'Saved.'; } catch (e) { q.note = e.message; } finally { q.busy = false; } },
    async loadToday(){ try { Object.assign(this.today, await this.call('today/api.php', {params:{action:'me'}})); } catch (e) { this.today.member = false; } },
    /** New version on the server (OG_VERSION): offer "Refresh" so nobody keeps running old files after an update. */
    async checkVersion(){ try { const r = await fetch('api.php?action=version', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json();
        if (j.success && j.data && j.data.v && window.OG_VERSION && j.data.v !== window.OG_VERSION) this.newVersion = j.data.v; } catch (e) {} },
    refreshApp(){ location.reload(); },
    /** My profile → Notifications on this device (phone or computer). The server decides who gets what. */
    async loadNotif(){
      const n = this.notif; n.error = ''; n.support = window.OGPush ? OGPush.support() : {ok:false, reason:'Reload OG to use notifications.'};
      if (!window.OGPush) return;
      try { const st = await OGPush.state(); Object.assign(n, {loaded:true, vapidKey:st.vapidKey, devices:st.devices, prefs:st.prefs, on:st.on, thisDevice:st.thisDevice}); }
      catch (e) { n.loaded = true; n.error = e.message; }
    },
    async notifToggle(){
      const n = this.notif; if (n.busy) return; n.busy = 'toggle'; n.error = ''; n.note = '';
      try { const out = n.on ? await OGPush.disable() : await OGPush.enable(n.vapidKey); n.note = out.message || ''; await this.loadNotif(); }
      catch (e) { n.error = e.message; } finally { n.busy = ''; }
    },
    async notifPref(p){
      const n = this.notif; if (n.busy) return; n.busy = 'prefs'; n.error = ''; const was = p.on; p.on = !p.on;
      try { const out = await OGPush.post({action:'prefs', prefs:{[p.type]:p.on}}); n.prefs = out.data.prefs; }
      catch (e) { p.on = was; n.error = e.message; } finally { n.busy = ''; }
    },
    async notifTest(){
      const n = this.notif; if (n.busy) return; n.busy = 'test'; n.error = ''; n.note = '';
      try { const out = await OGPush.post({action:'test'}); n.note = out.message || 'Test sent.'; } catch (e) { n.error = e.message; } finally { n.busy = ''; }
    },
    async notifRemove(d){
      const n = this.notif; if (n.busy) return; n.busy = 'remove'; n.error = '';
      try { const out = await OGPush.post({action:'device_remove', id:d.Id}); n.devices = out.data.devices; await this.loadNotif(); } catch (e) { n.error = e.message; } finally { n.busy = ''; }
    },
    globalKeys(e){
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); this.openPalette(); }
      else if (e.key === 'Escape' && !this.modal && !this.palette.open && this.peek.id) this.closePeek();
    },

    /* ------------------------------------------------------------ loaders */
    async loadOverview(){ if (!this.ar.available) return; try { this.overview = await this.arGet('overview'); } catch (e) { this.error = e.message; } },
    async updateSummary(){ try { const d = await this.request('dashboard'); this.stats = d.stats; this.activity = d.activity; } catch (e) { this.error = e.message; } },
    setDbView(v){ this.dbView = v; store.set('dbView', v); this.loadRequests(1); },
    debouncedLoad(){ clearTimeout(this.loadTimer); this.loadTimer = setTimeout(()=>this.loadRequests(1), 300); },
    async loadRequests(page=1){
      const serial = ++this.listSerial; this.list.busy = true;
      const p = {q:this.filters.q, type:this.filters.type, municipality:this.filters.municipality, page};
      if (this.dbView === 'table') Object.assign(p, {status:this.filters.status, sort:this.filters.sort, pageSize:50});
      else if (this.dbView === 'board') Object.assign(p, {status:'', sort:'recent', pageSize:300});
      else { const cells = this.calendarCellsRange(); Object.assign(p, {status:'', sort:'event', pageSize:300, eventFrom:cells[0], eventTo:cells[1]}); }
      try { const d = await this.arGet('list', p); if (serial !== this.listSerial) return; this.list.rows = d.rows; this.list.total = d.total; this.list.page = d.page; this.list.pageSize = d.pageSize; }
      catch (e) { if (serial === this.listSerial) this.error = e.message; }
      finally { if (serial === this.listSerial) this.list.busy = false; }
    },
    calendarCellsRange(){ const [y,m] = this.calMonth || [this.thisYear, this.currentMonthIndex]; const f = d => `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`; const first = new Date(y,m,1); return [f(new Date(y,m,1-first.getDay())), f(new Date(y,m,1-first.getDay()+41))]; },
    shiftMonth(n){ const [y,m] = this.calMonth || [this.thisYear, this.currentMonthIndex]; const d = new Date(y, m+n, 1); this.calMonth = [d.getFullYear(), d.getMonth()]; this.loadRequests(1); },
    calendarToday(){ this.calMonth = null; this.loadRequests(1); },
    debouncedTab(){ clearTimeout(this.tabTimer); this.tabTimer = setTimeout(()=>this.loadTab(1), 300); },
    async loadTab(page=1){
      if (!this.view.startsWith('t-')) return;
      const serial = ++this.tabSerial, t = this.tab; t.busy = true;
      try {
        const d = await this.arGet('list', {status:this.tabMeta.status, q:t.q, type:t.type, municipality:t.municipality, sort:t.sort, dir:t.dir, page, pageSize:t.pageSize});
        if (serial !== this.tabSerial) return; t.rows = d.rows; t.total = d.total; t.page = d.page; t.pageSize = d.pageSize;
      } catch (e) { if (serial === this.tabSerial) this.error = e.message; }
      finally { if (serial === this.tabSerial) t.busy = false; }
    },
    pickSort(){ const [sort, dir] = this.tab.sortPick.split('|'); this.tab.sort = sort; this.tab.dir = dir; this.loadTab(1); },
    sortBy(key){
      const t = this.tab;
      if (t.sort === key) t.dir = t.dir === 'asc' ? 'desc' : 'asc';
      else { t.sort = key; t.dir = ['applicant','town','reference','event','decided','issued'].includes(key) ? 'asc' : 'desc'; }
      const pick = t.sort+'|'+t.dir; t.sortPick = this.tabMeta.sorts.some(o => o[0]+'|'+o[2] === pick) ? pick : t.sortPick;
      this.loadTab(1);
    },
    async rowIssue(r){ await this.openPeek(r.Id, 'vouchers'); if (this.P && this.P.Id === r.Id && this.canIssue) this.openIssue(); },
    /** Completed list: open the request and ask for the reason to retract its release (all released vouchers). */
    async rowRetract(r){ await this.openPeek(r.Id, 'vouchers'); if (this.P && this.P.Id === r.Id && this.P.Status === 'completed') this.openRetract(); },
    openRetract(){
      const vs = (this.peek.data?.vouchers || []).filter(v => v.Status === 'issued' && v.ReleasedOn); if (!vs.length) return;
      this.openReason('unrelease', {voucherIds:vs.map(v => v.Id), count:vs.length, total:vs.reduce((s, v) => s + Number(v.AmountCents), 0), retract:true});
    },
    async rowClose(r){ await this.openPeek(r.Id, 'vouchers'); if (this.P && this.P.Id === r.Id && this.P.Status === 'processing') this.openReason('complete'); },
    rowRelease(r){
      const ids = String(r.UnreleasedIds || '').split(',').map(Number).filter(Boolean);
      if (!ids.length) return;
      this.openModal('released', {ids, count:ids.length, total:Number(r.UnreleasedCents), releasedOn:manilaToday(), who:r.Applicant});
    },
    async loadApprovals(){
      this.approvals.busy = true;
      try { const d = await this.arGet('list', {status:'for_approval', sort:'oldest', pageSize:100}); d.rows.forEach(r => { if (!this.drafts[r.Id]) this.drafts[r.Id] = this.newDraft(r); }); this.approvals.rows = d.rows; }
      catch (e) { this.error = e.message; } finally { this.approvals.busy = false; }
    },
    newDraft(r){ return {amount:centsToInput(r.RequestedCents), note:'', onBehalf:!this.isGovernorLike(), basis:'', busy:false, error:''}; },
    draft(r){ return this.drafts[r.Id] || this.newDraft(r); },
    isGovernorLike(){ return /governor/i.test(this.user.position || ''); },
    async decide(r, action){
      const d = this.draft(r); d.error = '';
      if (action === 'approve' && pesoInputToCents(d.amount) === null) { d.error = 'Enter the approved amount in pesos.'; return; }
      if (action === 'approve' && d.onBehalf && !d.basis) { d.error = 'Choose how the Governor gave the instruction.'; return; }
      if (action !== 'approve' && !d.note.trim()) { d.error = action === 'return' ? 'Write in the note what needs to be corrected.' : 'Write the reason for declining in the note.'; return; }
      d.busy = true;
      try { await this.arPost(action, {id:r.Id, version:r.VersionNo, amount:d.amount, note:d.note, onBehalf:d.onBehalf, basis:d.basis}); delete this.drafts[r.Id]; await Promise.all([this.loadApprovals(), this.loadOverview()]); }
      catch (e) { d.error = e.message; } finally { d.busy = false; }
    },
    debouncedBudget(){ clearTimeout(this.budgetTimer); this.budgetTimer = setTimeout(()=>this.loadBudget(), 300); },
    async loadBudget(){ try { this.budget.data = await this.arGet('budget', {year:this.budget.year, voucherStatus:this.budget.filter, q:this.budget.q}); this.budget.selected = this.budget.selected.filter(id => this.budget.data.vouchers.some(v=>v.Id===id)); } catch (e) { this.error = e.message; } },
    toggleAll(e){ this.budget.selected = e.target.checked ? this.budget.data.vouchers.map(v=>v.Id) : []; },
    async loadArActivity(page){ try { this.arActivity = await this.arGet('activity', {page}); } catch (e) { this.error = e.message; } },
    async loadSettings(){ try { this.ar.settings = await this.arGet('settings'); this.settingsForm = {...this.ar.settings}; } catch (e) { this.error = e.message; } },
    async saveSettings(){ this.saving = true; try { await this.arPost('settings', {settings:this.settingsForm}); await this.loadSettings(); } catch (e) { this.error = e.message; } finally { this.saving = false; } },
    async afterChange(){
      const jobs = [this.loadOverview()];
      if (this.view === 'home') { jobs.push(this.loadFbFeed()); jobs.push(this.loadJoFeed()); }
      if (this.view === 'requests') jobs.push(this.loadRequests(this.list.page));
      if (this.view === 'approvals') jobs.push(this.loadApprovals());
      if (this.view === 'budget') jobs.push(this.loadBudget());
      if (this.view.startsWith('t-')) jobs.push(this.loadTab(this.tab.page));
      if (this.peek.id) jobs.push(this.refreshPeek());
      await Promise.all(jobs);
    },

    /* ------------------------------------------------------------ peek */
    async openPeek(id, tab='details'){
      this.palette.open = false;
      if (this.peek.id !== id) { this.peek = {id, data:null, tab, busy:true, error:''}; }
      else this.peek.tab = tab;
      history.replaceState(null, '', '#r/'+id);
      await this.refreshPeek();
      if (this.peek.data && !this.peekTabs.some(t=>t.key===this.peek.tab)) this.peek.tab = 'details';
    },
    async refreshPeek(){
      const id = this.peek.id; if (!id) return; this.peek.busy = true;
      try {
        const d = await this.arGet('detail', {id}); if (this.peek.id !== id) return;
        const fresh = !this.peek.data || this.peek.data.request.Id !== d.request.Id;
        this.peek.data = d; this.peek.error = '';
        if (fresh) { this.printDocs = [...(this.ar.defaultDocuments[d.request.AssistanceType] || [])]; this.printVoucher = ''; this.fe.kind = 'OBR'; this.fe.saved = ''; }
        if (fresh || !this.feDirty) this.loadFormEdit(this.fe.kind);
      } catch (e) { this.peek.error = e.message; } finally { this.peek.busy = false; }
    },
    /* ------------------------------------------------------------ form editor (Print tab) */
    loadFormEdit(kind){
      const d = this.peek.data; if (!d || !d.forms) return;
      const f = this.fe; f.kind = kind; f.error = '';
      if (kind === 'PR') {
        f.items = d.items.map(i => ({key:'i'+i.Id, id:i.Id, itemNo:i.ItemNo||'', unit:i.Unit, description:i.Description, qty:Number(i.Qty), unitCost:centsToInput(i.UnitCostCents)}));
        if (!f.items.length) f.items = [{key:'n'+(++this.feSeq), id:0, itemNo:'1', unit:'lot', description:(d.request.AssistanceType==='in_kind'?'In-kind assistance for ':'Financial assistance to ')+(d.request.AssistanceType==='in_kind'?d.request.Applicant:(d.request.Payee||d.request.Applicant)), qty:1, unitCost:centsToInput(d.request.ApprovedCents)}];
      } else {
        const v = d.forms[kind]; Object.assign(f, {payee:v.payee||'', address:v.address||'', particulars:v.particulars||'', office:v.office||'', project:v.project||'', period:v.period||'', delivery:v.delivery||'',
          activities:[...(v.activities||[])], other:v.other||'', results:(v.results||[]).map(x => ({...x}))});
        f.amount = centsToInput(d.request.ApprovedCents);
      }
      f.snap = this.feSnapshot();
    },
    feSnapshot(){ const f = this.fe; return JSON.stringify(f.kind === 'PR' ? f.items : [f.payee, f.office, f.address, f.particulars, f.project, f.period, f.delivery, f.activities, f.other, f.results, f.amount]); },
    switchFormEdit(kind){
      if (kind === this.fe.kind) return;
      if (this.feDirty && !confirm('Discard the unsaved changes on this form?')) return;
      this.fe.saved = ''; this.loadFormEdit(kind);
    },
    feEdited(field){ return (this.peek.data?.forms?.edited?.[this.fe.kind] || []).includes(field); },
    feRowTotal(it){ const c = pesoInputToCents(String(it.unitCost ?? '')); return (c || 0) * (Number(it.qty) || 0); },
    addFeRow(){ this.fe.items.push({key:'n'+(++this.feSeq), id:0, itemNo:String(this.fe.items.length+1), unit:'', description:'', qty:1, unitCost:this.canApprove?'':'0.00'}); },
    async saveFormEdit(){
      const f = this.fe, r = this.P; f.error = '';
      const body = {id:r.Id, version:r.VersionNo, form:f.kind};
      if (f.kind === 'PR') {
        for (const [i,it] of f.items.entries()) {
          if (!String(it.description).trim() || !String(it.unit).trim()) { f.error = 'Row '+(i+1)+' needs a unit and a description.'; return; }
          if (this.canApprove && (pesoInputToCents(String(it.unitCost||'0')) === null || !(Number(it.qty) >= 1))) { f.error = 'Check the quantity and unit cost on row '+(i+1)+'.'; return; }
        }
        body.items = f.items.map(it => ({id:it.id||0, itemNo:String(it.itemNo||'').trim(), unit:String(it.unit).trim(), description:String(it.description).trim(), qty:Number(it.qty), unitCost:it.unitCost}));
      } else {
        if (f.kind === 'MARKET') body.fields = {project:f.project.trim(), period:f.period.trim(), delivery:f.delivery.trim(), activities:[...f.activities].sort((a,b)=>a-b), other:f.other.trim(),
          results:f.results.map(x => ({considered:x.considered||'', recommendation:(x.recommendation||'').trim()}))};
        else body.fields = {...(this.P.AssistanceType === 'in_kind' ? {} : {payee:f.payee.trim()}), address:f.address.trim(), particulars:f.particulars.trim()};
        if (f.kind === 'OBR') body.fields.office = f.office.trim();
        if (this.canApprove) {
          const c = pesoInputToCents(f.amount); if (c === null || c <= 0) { f.error = 'Enter the amount in pesos.'; return; }
          if (c !== Number(r.ApprovedCents) && !confirm('Change the approved amount from '+peso(r.ApprovedCents)+' to '+peso(c)+'? This is recorded in the history.')) return;
          body.amount = f.amount;
        }
      }
      f.busy = true;
      try { await this.arPost('save_form', body); f.snap = this.feSnapshot(); f.saved = 'Saved — the next print uses these details.'; await this.afterChange(); }
      catch (e) { f.error = e.message; } finally { f.busy = false; }
    },
    /* ------------------------------------------------------------ DMTS */
    dmtsLive(){ const d = this.peek.data?.dmts; return (d && d.live) || null; },
    dmtsUrl(code){ return this.ar.dmts?.trackUrl ? this.ar.dmts.trackUrl+encodeURIComponent(code) : ''; },
    dmtsStatusLabel(s){ return ({IN_OFFICE:'In office', IN_TRANSIT:'In transit', OUTGOING:'Sent', COMPLETED:'Completed', CANCELLED:'Cancelled', 'NOT FOUND':'Not found in DMTS'})[s] || (s ? titleCase(String(s).replace(/_/g,' ').toLowerCase()) : ''); },
    // Same wording as the DMTS tracking page: Created / Received at / Sent to / Remark / Completed at
    dmtsAction(h, i=null, list=null){
      const a = String(h.action||'').toUpperCase();
      if ((a === 'IN' || a === 'RECEIVE') && list && i === list.length-1) return 'Created at '+h.office_ab;
      if (a === 'IN' || a === 'RECEIVE') return 'Received at '+h.office_ab;
      if (a === 'OUT' || a === 'OUTGOING') return h.destination_office ? 'Sent to '+h.destination_office : 'Released for any office to receive';
      if (a === 'COMPLETE') return 'Completed at '+h.office_ab;
      if (a === 'REMARK') return 'Remark';
      if (a === 'CANCEL' || a === 'CANCELLED') return 'Cancelled';
      return titleCase(a.toLowerCase());
    },
    dmtsHereNow(h, i, r){ const a = String(h.action||'').toUpperCase(); return i === 0 && (a === 'IN' || a === 'RECEIVE') && this.trackStage(r, this.track[r.Id]?.live) < 4; },
    ageClass(min){ const d = (Number(min)||0)/1440; return d <= 3 ? 'ok' : (d <= 7 ? 'warn' : 'danger'); },
    /* DMTS timeline in the Processing tab */
    // The timeline panel stays as wide as the visible table area (the table itself may scroll sideways on tablets).
    trackBoxStyle(){ const w = this.width && document.querySelector('.table-wrap'); return w ? {width:w.clientWidth+'px'} : {}; },
    trackOpen(r){ return !!(this.track[r.Id] && this.track[r.Id].open); },
    toggleTrack(r){
      const t = this.track[r.Id];
      if (t && t.open) { t.open = false; return; }
      this.track[r.Id] = {open:true, busy:false, live:t ? t.live : null, error:''};
      this.loadTrack(r);
    },
    async loadTrack(r){
      const t = this.track[r.Id]; t.busy = true; t.error = '';
      try {
        const d = await this.arGet('dmts_track', {id:r.Id});
        if (d.live && d.live.error) t.error = d.live.error; else t.live = d.live;
        if (d.request) Object.assign(r, {DmtsOffice:d.request.DmtsOffice, DmtsStatus:d.request.DmtsStatus, DmtsCheque:d.request.DmtsCheque});
        if (d.live && d.live.autoReleased) { this.toast('PTO released the cheque — the voucher is now marked released.'); this.loadTab(this.tab.page); this.loadOverview(); }
      } catch (e) { t.error = e.message; } finally { t.busy = false; }
    },
    // 0 Created · 1 In process · 2 Cheque · 3 Completed — same stages as the DMTS tracking page
    trackStage(r, live=null){
      const status = String(live ? live.status : r.DmtsStatus || '').toUpperCase();
      const cheque = live ? (live.cheque || '') : String(r.DmtsCheque || '');
      const chequeNo = live ? live.chequeNo : r.DmtsCheque;
      if (status === 'COMPLETED' || /released/i.test(cheque) || (r.VoucherCount > 0 && r.UnreleasedCount == 0)) return 4;
      if (chequeNo) return 2;
      return 1;
    },
    stepClass(stage, i){ return i < stage ? 'done' : (i === stage ? 'current' : 'todo'); },
    liveOffice(r){ const t = this.track[r.Id]; return (t && t.live && t.live.office) || r.DmtsOffice; },
    liveCheque(r){ const t = this.track[r.Id]; if (t && t.live) return [t.live.chequeNo ? 'Cheque '+t.live.chequeNo : '', t.live.cheque].filter(Boolean).join(' · '); return r.DmtsCheque || ''; },
    durationLabel(min){ min = Number(min)||0; const d = Math.floor(min/1440), h = Math.floor(min%1440/60), m = min%60; return [d?d+'d':'', h?h+'h':'', (m||(!d&&!h))?m+'m':''].filter(Boolean).join(' '); },
    async createDmts(){
      try { const out = await this.arPost('dmts_link', {id:this.P.Id}); this.toast('Tracking code '+out.code+' issued.'); await this.afterChange(); }
      catch (e) { this.error = e.message; }
    },
    closePeek(){ this.peek = {id:null, data:null, tab:'details', busy:false, error:''}; history.replaceState(null, '', '#'+this.view); },

    /* ------------------------------------------------------------ modals */
    openModal(kind, form={}){ this.lastFocus = document.activeElement; this.form = form; this.modal = kind; this.modalError = ''; document.body.style.overflow = 'hidden';
      this.$nextTick(() => { const m = document.querySelector('.modal'); (m?.querySelector('input:not([type=hidden]):not(.sr-only):not([disabled]),select,textarea') || m)?.focus(); }); },
    closeModal(){
      if (this.saving) return;
      this.modal = ''; this.modalError = ''; document.body.style.overflow = ''; this.dragOver = false; this.repeatHits = [];
      if (this.filePreview) { URL.revokeObjectURL(this.filePreview); this.filePreview = ''; }
      this.directorySerial++; this.historySerial++; clearTimeout(this.directoryTimer); this.directoryController?.abort();
      this.$nextTick(() => { if (this.lastFocus?.isConnected) this.lastFocus.focus(); });
    },
    trapFocus(e){
      const dialog = document.querySelector('.modal'); if (!dialog) return;
      const els = [...dialog.querySelectorAll('button:not([disabled]),input:not([disabled]):not(.sr-only),select:not([disabled]),textarea:not([disabled]),a[href],summary')].filter(el => el.getClientRects().length);
      if (!els.length) { e.preventDefault(); dialog.focus(); return; }
      const first = els[0], last = els[els.length-1];
      if (e.shiftKey && (document.activeElement === first || document.activeElement === dialog)) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && (document.activeElement === last || document.activeElement === dialog)) { e.preventDefault(); first.focus(); }
    },
    openCreate(){
      if (!this.canStaff) return;
      this.openModal('request', {id:null, channel:'walk_in', senderEmail:'', receivedAt:manilaNowInput(), assistanceType:'financial', applicant:'', municipality:'', beneficiaryType:'',
        contactName:'', contactNo:'', requested:'', eventDate:'', purpose:'', particulars:'', particularsAuto:true, trackingNo:'', payee:'', items:[{description:'',unit:'',qty:1,unitCost:''}], file:null, submitNow:true});
    },
    openEdit(){
      const r = this.P;
      const items = this.peek.data.items.map(i => ({description:i.Description, unit:i.Unit, qty:i.Qty, unitCost:Number(i.UnitCostCents) ? centsToInput(i.UnitCostCents) : ''}));
      this.openModal('request', {id:r.Id, version:r.VersionNo, channel:r.Channel, senderEmail:r.SenderEmail, assistanceType:r.AssistanceType, applicant:r.Applicant, municipality:r.Municipality,
        beneficiaryType:r.BeneficiaryType, contactName:r.ContactName, contactNo:r.ContactNo, requested:centsToInput(r.RequestedCents), eventDate:r.EventDate ? r.EventDate.slice(0,10) : '',
        purpose:r.Purpose, particulars:r.ParticularsText||'', particularsAuto:!r.ParticularsText||r.ParticularsText===this.autoParticulars({payee:r.Payee, applicant:r.Applicant, purpose:r.Purpose, assistanceType:r.AssistanceType}), trackingNo:r.ExternalTrackingNo, payee:r.Payee||'', items:items.length ? items : [{description:'',unit:'',qty:1,unitCost:''}]});
    },
    setFile(f){
      if (!f) return;
      if (!['application/pdf','image/jpeg','image/png'].includes(f.type)) { this.modalError = 'Only PDF, JPG and PNG files are accepted.'; return; }
      if (f.size > 15*1024*1024) { this.modalError = 'The file is larger than 15 MB. Scan at a lower resolution.'; return; }
      this.modalError = ''; if (this.filePreview) URL.revokeObjectURL(this.filePreview);
      this.form.file = f; this.filePreview = URL.createObjectURL(f);
    },
    pickFile(e){ this.setFile(e.target.files[0]); },
    dropFile(e){ this.dragOver = false; this.setFile(e.dataTransfer.files[0]); },
    clearFile(){ if (this.filePreview) URL.revokeObjectURL(this.filePreview); this.filePreview = ''; this.form.file = null; },
    async checkRepeats(){
      const name = this.form.applicant?.trim(); if (!name || name.length < 3) { this.repeatHits = []; return; }
      const year = (this.form.receivedAt || manilaToday()).slice(0,4);
      try { this.repeatHits = await this.arGet('repeats', {name, year, exclude:this.form.id || 0}); } catch { this.repeatHits = []; }
    },
    async saveRequest(){
      const f = this.form; this.modalError = '';
      if (pesoInputToCents(f.requested) === null) { this.modalError = 'Enter the amount requested in pesos (numbers only).'; return; }
      this.saving = true;
      const body = {id:f.id, version:f.version, channel:f.channel, senderEmail:f.senderEmail, receivedAt:f.receivedAt, assistanceType:f.assistanceType, applicant:f.applicant,
        municipality:f.municipality, beneficiaryType:f.beneficiaryType, contactName:f.contactName, contactNo:f.contactNo, requested:f.requested, eventDate:f.eventDate,
        purpose:f.purpose, particulars:((f.particulars||'').trim() || this.autoParticulars(f)), trackingNo:f.trackingNo, payee:f.assistanceType === 'in_kind' ? '' : (f.payee||'').trim(), submitNow:f.submitNow, items:f.assistanceType === 'in_kind' ? f.items.map(i => ({description:i.description, unit:i.unit, qty:Number(i.qty), unitCost:i.unitCost})) : []};
      try {
        if (!f.id && f.file) body.uploadId = await this.uploadFile(f.file);   // the letter is optional
        const out = f.id ? await this.arPost('update', body) : await this.arPost('create', body);
        this.saving = false; this.closeModal();
        if (!f.id) this.toast('Recorded as '+out.reference+(f.submitNow ? ' and sent for approval.' : '.'));
        await this.afterChange(); if (!f.id) this.openPeek(out.id);
      } catch (e) { this.modalError = e.message; } finally { this.saving = false; }
    },
    openDecision(action){ this.openModal('decision', {action, amount:centsToInput(this.P.RequestedCents), note:'', onBehalf:!this.isGovernorLike(), basis:''}); },
    openIssue(){ const left = Number(this.P.ApprovedCents) - this.peekIssued; this.openModal('issue', {amount:centsToInput(left), issuedOn:manilaToday(), payee:this.P.AssistanceType === 'in_kind' ? '' : (this.P.Payee || this.P.Applicant), voucherNo:'', notes:''}); },
    openTracking(){ this.openModal('tracking', {trackingNo:this.P.ExternalTrackingNo || ''}); },
    openEditVoucher(v){ this.openModal('editVoucher', {voucherId:v.Id, voucherNo:v.VoucherNo, notes:v.Notes}); },
    openCancelVoucher(v){ this.openReason('cancel_voucher', {voucherId:v.Id, amount:v.AmountCents}); },
    openUnrelease(v){ this.openReason('unrelease', {voucherIds:[v.Id], count:1, total:Number(v.AmountCents), released:v.ReleasedOn}); },
    openUnreleaseMany(){ const vs = this.budget.data.vouchers.filter(v => this.budget.selected.includes(v.Id) && v.ReleasedOn); if (!vs.length) return; this.openReason('unrelease', {voucherIds:vs.map(v => v.Id), count:vs.length, total:vs.reduce((s, v) => s + Number(v.AmountCents), 0)}); },
    openReleaseDate(v){ this.openModal('releaseDate', {voucherId:v.Id, amount:Number(v.AmountCents), who:v.Applicant || v.Payee || '', was:v.ReleasedOn, issuedOn:String(v.IssuedOn || '').slice(0, 10), releasedOn:String(v.ReleasedOn || '').slice(0, 10), reason:''}); },
    markOneReleased(v){ this.openModal('released', {ids:[v.Id], count:1, total:Number(v.AmountCents), releasedOn:manilaToday()}); },
    openMarkReleased(){ const vs = this.budget.data.vouchers.filter(v=>this.budget.selected.includes(v.Id)); this.openModal('released', {ids:vs.map(v=>v.Id), count:vs.length, total:vs.reduce((s,v)=>s+Number(v.AmountCents),0), releasedOn:manilaToday()}); },
    openUpload(){ this.openModal('upload', {category:'support', file:null}); },
    openBudget(kind){
      const year = this.view === 'budget' ? this.budget.year : (this.overview?.year || this.thisYear);
      const has = kind !== 'set' && !!(this.view === 'budget' ? this.budget.data?.position : this.overview?.budget);
      this.openModal('budget', {year, hasBudget:has, mode:has ? 'increase' : 'set', amount:'', reference:''});
    },
    openReason(action, extra={}){
      const cfg = {
        cancel:{title:'Cancel request', label:'Reason for cancelling', submit:'Cancel request', danger:true, intro:'The request will be closed. It can no longer be approved or vouchered.'},
        complete:{title:'Close request', label:'Closing note', submit:'Close request', intro:'All issued vouchers are released. Closing removes any approved amount that was not vouchered from the "pending" figure.'},
        cancel_voucher:{title:'Cancel voucher', label:'Reason (e.g., not processed, wrong amount)', submit:'Cancel voucher', danger:true, intro:'The amount of '+peso(extra.amount||0)+' goes back to the budget.'},
        unrelease:extra.retract ? {title:'Retract release', label:'Why is the release being retracted?', submit:'Retract · back to Processing', danger:true,
          intro:'The release mark on '+(extra.count > 1 ? 'all '+extra.count+' vouchers' : 'the voucher')+' of '+peso(extra.total || 0)+' is removed and the request goes back to Processing (Not released). The budget does not change. The retraction is kept in the request\'s history.'} :
          {title:(extra.count || 1) > 1 ? 'Undo release of '+extra.count+' vouchers' : 'Undo release mark', label:'Why is this being corrected?', submit:'Undo release', danger:true,
          intro:((extra.count || 1) > 1 ? extra.count+' vouchers totaling '+peso(extra.total || 0) : 'This voucher'+(extra.total ? ' of '+peso(extra.total) : ''))+' will go back to "Issued · not released" (for a release marked by mistake). The budget does not change. A closed request reopens to Processing. The correction is kept in the request\'s history.'},
      }[action];
      this.openModal('reason', {action, text:'', ...cfg, ...extra});
    },
    async simpleAction(action){ try { await this.arPost(action, {id:this.P.Id, version:this.P.VersionNo}); await this.afterChange(); } catch (e) { this.error = e.message; } },
    async submitModal(){
      const f = this.form, m = this.modal; this.modalError = '';
      if (m === 'user') return this.saveUser();
      if (m === 'archive') return this.archiveUser();
      this.saving = true;
      try {
        const base = {id:this.P.Id, version:this.P.VersionNo};
        if (m === 'decision') {
          if (f.action === 'approve' && pesoInputToCents(f.amount) === null) throw Error('Enter the approved amount in pesos.');
          await this.arPost(f.action, {...base, amount:f.amount, note:f.note, onBehalf:f.onBehalf, basis:f.basis});
        }
        else if (m === 'issue') {
          const out = await this.arPost('issue_voucher', {...base, amount:f.amount, issuedOn:f.issuedOn, payee:f.payee, voucherNo:f.voucherNo, notes:f.notes});
          const dm = out && out.dmts;
          if (dm && dm.state === 'ok') this.toast(dm.existing ? 'Voucher issued · noted in DMTS '+dm.code : 'Voucher issued · tracking code '+dm.code+' created in DMTS');
          else if (dm && dm.state === 'failed') this.toast('Voucher issued. The tracking code was not created: '+dm.message+' Use "Issue tracking code" to try again.');
        }
        else if (m === 'delete') { const ref = this.P.ReferenceNo; await this.arPost('delete', {id:this.P.Id}); this.saving = false; this.closeModal(); this.closePeek(); this.toast(ref+' deleted.'); await this.afterChange(); return; }
        else if (m === 'tracking') await this.arPost('tracking', {...base, trackingNo:(f.trackingNo||'').trim()});
        else if (m === 'editVoucher') await this.arPost('update_voucher', {voucherId:f.voucherId, voucherNo:f.voucherNo, notes:f.notes});
        else if (m === 'released') { await this.arPost('mark_released', {voucherIds:f.ids, releasedOn:f.releasedOn}); this.budget.selected = []; }
        else if (m === 'releaseDate') await this.arPost('release_date', {voucherId:f.voucherId, releasedOn:f.releasedOn, reason:f.reason});
        else if (m === 'budget') await this.arPost('budget', {year:f.year, mode:f.mode, amount:f.amount, reference:f.reference});
        else if (m === 'upload') { if (!f.file) throw Error('Choose a file.'); const uploadId = await this.uploadFile(f.file); await this.arPost('upload', {id:this.P.Id, category:f.category, uploadId}); }
        else if (m === 'reason') {
          if (f.action === 'cancel') await this.arPost('cancel', {...base, reason:f.text});
          else if (f.action === 'complete') await this.arPost('complete', {...base, note:f.text});
          else if (f.action === 'unrelease') { await this.arPost('unrelease', {voucherIds:f.voucherIds, reason:f.text}); this.budget.selected = []; }
          else await this.arPost(f.action, {voucherId:f.voucherId, reason:f.text});
        }
        this.saving = false; this.closeModal(); await this.afterChange();
      } catch (e) { this.modalError = e.message; } finally { this.saving = false; }
    },

    /* ------------------------------------------------------------ import */
    resetImport(){ this.imp = {name:'', sheet:'', rows:[], problems:[], busy:false, pct:0, results:null, error:''}; },
    async pickImport(file){
      this.resetImport(); if (!file) return;
      try {
        const {sheet, headers, rows} = await window.OGSheet.read(file, 'Import');
        const key = h => String(h).toLowerCase().replace(/[^a-z0-9]/g, '');
        const MAP = {sourcerow:'sourceRow', datereceived:'date', date:'date', receivedvia:'channel', requestingparty:'party', town:'town', municipality:'town',
          beneficiarycategory:'category', assistancetype:'type', purpose:'purpose', whatisrequestedtext:'requestedText', whatisrequested:'requestedText', contactperson:'contactName',
          contactno:'contactNo', payee:'payee', payeerecipient:'payee', recipient:'payee', amountrequestedphp:'requested', amountrequested:'requested', statusinog:'status', status:'status', amountapprovedphp:'approved', amountapproved:'approved',
          encodedby:'encodedBy', originalremarks:'remarks', notes:'notes'};
        const cols = {}; headers.forEach(h => { const k = MAP[key(h)]; if (k && !(k in cols)) cols[k] = h; });
        const missing = ['date','party','town','category','status'].filter(k => !cols[k]);
        if (missing.length) throw Error('This file does not have the OG import columns ('+missing.map(k => ({date:'Date received',party:'Requesting party',town:'Town',category:'Beneficiary category',status:'Status in OG'})[k]).join(', ')+'). Use the converted file, sheet “Import”.');
        const day = v => { if (v === null || v === '') return ''; if (typeof v === 'number') return new Date(Math.round((v - 25569) * 86400000)).toISOString().slice(0,10);
          const t = String(v).trim(); let m = t.match(/^(\d{4})-(\d{1,2})-(\d{1,2})/); if (m) return `${m[1]}-${m[2].padStart(2,'0')}-${m[3].padStart(2,'0')}`;
          m = t.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/); return m ? `${m[3]}-${m[1].padStart(2,'0')}-${m[2].padStart(2,'0')}` : t; };
        const money = v => { if (v === null || v === undefined || String(v).trim() === '') return ''; if (typeof v === 'number') return v.toFixed(2); const t = String(v).replace(/[₱,\s]/g,'').replace(/^P/i,''); return /^\d+(\.\d+)?$/.test(t) ? Number(t).toFixed(2) : String(v); };
        const str = v => v === null || v === undefined ? '' : (typeof v === 'number' ? String(v) : String(v).trim());
        const phone = v => typeof v === 'number' ? (String(Math.round(v)).length === 10 ? '0' + Math.round(v) : String(Math.round(v))) : str(v);
        const out = rows.map(r => { const g = k => cols[k] ? r[cols[k]] : null; return {
          sourceRow:str(g('sourceRow')) || String(r._row), date:day(g('date')), channel:str(g('channel')) || 'Walk-in', party:str(g('party')), town:str(g('town')), category:str(g('category')) || 'Other',
          type:str(g('type')) || 'Financial', purpose:str(g('purpose')), requestedText:str(g('requestedText')), contactName:str(g('contactName')), contactNo:phone(g('contactNo')), payee:str(g('payee')),
          requested:money(g('requested')), status:str(g('status')) || 'Received', approved:money(g('approved')), encodedBy:str(g('encodedBy')), remarks:str(g('remarks')), notes:str(g('notes'))}; })
          .filter(r => Object.entries(r).some(([k, v]) => !['sourceRow','channel','category','type','status'].includes(k) && v));
        const problems = [];
        const statuses = ['Received','For approval','Returned','Approved','Completed','Declined','Cancelled'];
        out.forEach(r => { const m = [];
          if (!/^\d{4}-\d{2}-\d{2}$/.test(r.date)) m.push('date received is missing or not a date');
          if (!r.party) m.push('requesting party is blank (and no purpose to use instead)');
          if (!this.ar.municipalities.includes(r.town)) m.push(r.town ? '"'+r.town+'" is not one of the towns' : 'town is blank');
          if (!this.ar.beneficiaryTypes.includes(r.category)) m.push('"'+r.category+'" is not a beneficiary category');
          if (!statuses.includes(r.status)) m.push('"'+r.status+'" is not a status');
          if (r.requested && !/^\d+(\.\d+)?$/.test(r.requested)) m.push('amount requested is not a number');
          if (r.approved && !/^\d+(\.\d+)?$/.test(r.approved)) m.push('amount approved is not a number');
          if (m.length) problems.push({row:r.sourceRow, message:m.join('; ')}); });
        if (!out.length) throw Error('No rows with data were found.');
        let years = []; try { years = (await this.arGet('budget', {year:this.thisYear})).years; const b = await Promise.all([...new Set(out.map(r => Number(r.date.slice(0,4))))].filter(Boolean).map(y => this.arGet('budget', {year:y}).then(d => d.position ? y : null))); years = b.filter(Boolean); } catch {}
        this.imp = {name:file.name, sheet, rows:out, problems, busy:false, pct:0, results:null, error:'', budgetYears:years};
      } catch (e) { this.imp.error = e.message; }
    },
    async runImport(){
      const rows = this.imp.rows; if (!rows.length || this.imp.busy) return;
      this.imp.busy = true; this.imp.pct = 0;
      const all = []; let batch = [], size = 0;
      const batches = []; rows.forEach(r => { const len = JSON.stringify(r).length; if (batch.length && (batch.length >= 50 || size + len > 22000)) { batches.push(batch); batch = []; size = 0; } batch.push(r); size += len; }); if (batch.length) batches.push(batch);
      try {
        for (let i = 0; i < batches.length; i++) {
          const out = await this.arPost('import', {fileName:this.imp.name, rows:batches[i]});
          all.push(...out.results); this.imp.pct = Math.round((i+1)*100/batches.length);
        }
      } catch (e) { all.push({row:'—', result:'error', message:'The import stopped: '+e.message+' Import the file again to continue; finished rows are skipped.'}); }
      const errors = all.filter(r => r.result === 'error');
      const esc = v => '"'+String(v).replace(/"/g,'""')+'"';
      const csv = '\uFEFF'+['"Row in file","Reason"', ...errors.map(e => esc(e.row)+','+esc(e.message))].join('\r\n');
      const byRow = {}; rows.forEach(r => { byRow[r.sourceRow] = r; });
      const deducted = all.filter(r => r.result === 'imported' && byRow[r.row] && byRow[r.row].status === 'Completed' && Number(byRow[r.row].approved) > 0).reduce((s,r) => s + Math.round(Number(byRow[r.row].approved)*100), 0);
      this.imp.results = {imported:all.filter(r => r.result === 'imported').length, skipped:all.filter(r => r.result === 'skipped').length, errors, deducted, errorCsv:URL.createObjectURL(new Blob([csv], {type:'text/csv'}))};
      this.imp.busy = false; this.toast('Import finished.'); await this.loadOverview();
    },

    /* ------------------------------------------------------------ palette */
    openPalette(){ this.palette = {open:true, q:'', results:[], index:0, timer:null}; this.$nextTick(()=>this.$refs.paletteInput?.focus()); },
    searchPalette(){
      this.palette.index = 0; clearTimeout(this.palette.timer);
      if (!this.ar.available || this.palette.q.trim().length < 2) { this.palette.results = []; return; }
      this.palette.timer = setTimeout(async () => { try { this.palette.results = await this.arGet('search', {q:this.palette.q}); } catch { this.palette.results = []; } }, 200);
    },
    runPalette(it){ if (!it) return; this.palette.open = false; it.run(); },

    /* ------------------------------------------------------------ users (Super Admin) */
    applyFilters(){ this.appliedFilters = {...this.ufilters}; this.loadUsers(1); },
    async loadUsers(page=1){
      const serial = ++this.userSerial; this.listBusy = true;
      try { const d = await this.request('users', {...this.appliedFilters, page}); if (serial !== this.userSerial) return; this.rows = d.rows; this.total = d.total; this.page = d.page; }
      catch (e) { if (serial === this.userSerial) this.error = e.message; } finally { if (serial === this.userSerial) this.listBusy = false; }
    },
    async loadAudit(page=1){
      const serial = ++this.auditSerial; this.auditBusy = true;
      try { const d = await this.request('audit', {page}); if (serial !== this.auditSerial) return; this.auditRows = d.rows; this.auditTotal = d.total; this.auditPage = d.page; }
      catch (e) { if (serial === this.auditSerial) this.error = e.message; } finally { if (serial === this.auditSerial) this.auditBusy = false; }
    },
    /** v4.0 — the access part of the editor form, from the server's detail (or the defaults for a new account). */
    accessForm(u){
      const a = u && u.access, mods = {}; (a && a.modules || []).forEach(m => { mods[m.key] = m.setting; });
      const d = u && u.docAccess;
      return {is_super_user:!!(u && u.is_super_user), admin_access:!!(u && u.admin_access), admin_rights:a ? a.adminRights.filter(r => r.granted).map(r => r.key) : [], module_access:mods, access:a || null, identity:(u && u.identity) || null,
        docAccess:d || null, doc_rights:d && u.is_super_user ? d.rights.filter(r => r.granted).map(r => r.key) : [], create_offices:d && d.offices ? d.offices.join(', ') : ''};
    },
    async editUser(row=null){
      const form = row ? {...row, assistance_roles:[...(row.assistance_roles || [])].filter(r=>AR_ROLE[r]), facilities_roles:[...(row.facilities_roles || [])].filter(r=>FB_ROLE[r]), joborders_roles:[...(row.joborders_roles || [])].filter(r=>JO_ROLE[r])} : {assistance_roles:[], assistance_available:true, facilities_roles:[], facilities_available:true, joborders_roles:[], id:null, hrmis_id:'', username:'', full_name:'', department:'', position:'', status:'active', login_allowed:true, contact:'', notes:''};
      Object.assign(form, this.accessForm(null));
      Object.assign(this, {directoryQuery:'', directorySelected:'', directoryPage:1, directoryTotal:0, directoryRows:[], directoryMessage:'', directoryBusy:false});
      this.trkLink = {q:'', rows:[], busy:false, reason:'', error:'', open:false};
      this.openModal('user', form); if (!row) this.loadDirectory(1); else if (this.adminCan('users') && form.id !== this.user.id) this.loadPhones(form.id);
      // the editor always works on the latest saved account (status, sign-in, roles, version), never on a stale list row
      if (row) { this.saving = true; try { const u = await this.request('user', {id:row.id}); if (this.modal === 'user' && this.form.id === u.id) Object.assign(this.form, u, {assistance_roles:(u.assistance_roles||[]).filter(r=>AR_ROLE[r]), facilities_roles:(u.facilities_roles||[]).filter(r=>FB_ROLE[r]), joborders_roles:(u.joborders_roles||[]).filter(r=>JO_ROLE[r])}, this.accessForm(u)); } catch (e) { this.modalError = e.message; } finally { this.saving = false; } }
      else this.loadAccessDefaults();
    },
    /** A new account starts with the defaults (shown from the catalogue the server sends with any account). */
    async loadAccessDefaults(){ try { const u = await this.request('user', {id:this.user.id}); if (this.modal === 'user' && !this.form.id && u.access) { const a = JSON.parse(JSON.stringify(u.access)); a.modules.forEach(m => { m.setting = 'default'; m.effective = m.default; m.source = 'Default ('+(m.default?'on':'off')+')'; m.roles = m.roles ? [] : null; }); a.adminRights.forEach(r => { r.granted = false; r.effective = false; }); a.superUser = false; a.administration = false; Object.assign(this.form, {access:a, module_access:{}});
        if (u.docAccess) { const d = JSON.parse(JSON.stringify(u.docAccess)); d.rights.forEach(r => { r.granted = false; r.effective = false; }); d.offices = null; Object.assign(this.form, {docAccess:d, doc_rights:[], create_offices:''}); } } } catch (e) {} },
    setSuperUser(on){ this.form.is_super_user = on; if (!on) { this.form.admin_access = false; this.form.admin_rights = []; this.form.doc_rights = []; } },
    /* v4.0 phase 2 — document rights in the editor. Every right except "view" needs "view"; unticking "view" unticks the rest. */
    docOn(k){ return (this.form.doc_rights || []).includes(k); },
    docNeedsMet(r){ return (r.needs || DOC_RIGHT_NEEDS[r.key] || []).every(k => this.docOn(k)); },
    toggleDocRight(k, on){ const s = new Set(this.form.doc_rights || []);
      if (on) { if (!this.form.is_super_user) return; (DOC_RIGHT_NEEDS[k] || []).forEach(n => s.add(n)); s.add(k); }
      else { s.delete(k); Object.keys(DOC_RIGHT_NEEDS).forEach(x => { if (DOC_RIGHT_NEEDS[x].includes(k)) s.delete(x); }); }
      this.form.doc_rights = Object.keys(DOC_RIGHT_LABEL).filter(x => s.has(x)); },
    docRightLabel(k){ return DOC_RIGHT_LABEL[k] || k; },
    suActionLabel(a){ return ({COMPLETE:'Marked completed', DELETE:'Deleted', EDIT:'Edited', CREATE:'Created for an office'})[a] || a; },
    dmSu(k){ return !!(this.dm && this.dm.available && this.dm.su && (this.dm.su.rights || []).includes(k)); },
    async loadDocAudit(page=1){
      const A = this.docAudit, serial = ++A.serial; A.busy = true; A.error = '';
      try { const d = await this.request('doc_audit', {page, q:A.q.trim()}); if (serial !== A.serial) return; Object.assign(A, {rows:d.rows, total:d.total, page:d.page, setup:d.setup || ''}); }
      catch (e) { if (serial === A.serial) { A.rows = []; A.error = e.message; } } finally { if (serial === A.serial) A.busy = false; }
    },
    setAdministration(on){ if (!this.form.is_super_user) { this.form.admin_access = false; return; } this.form.admin_access = on; if (!on) this.form.admin_rights = []; },
    toggleAdminRight(k, on){ const s = new Set(this.form.admin_rights || []); on ? s.add(k) : s.delete(k); this.form.admin_rights = [...s]; },
    moduleSetting(k){ return (this.form.module_access || {})[k] || 'default'; },
    setModule(k, v){ this.form.module_access = {...(this.form.module_access || {}), [k]:v}; },
    moduleResult(m){ const v = this.moduleSetting(m.key); const on = v === 'default' ? m.default : v === 'allow'; return this.form.status === 'active' ? on : false; },
    async identityCheck(){ if (!this.form.id || this.saving) return; this.saving = true; this.modalError = '';
      try { this.form.identity = await this.request('identity_check', {id:this.form.id}, 'POST'); } catch (e) { this.modalError = e.message; } finally { this.saving = false; } },
    async trkSearch(){ const L = this.trkLink; L.error = ''; if (L.q.trim().length < 2) { L.rows = []; return; } L.busy = true;
      try { L.rows = await this.request('tracking_accounts', {q:L.q.trim()}); } catch (e) { L.error = e.message; } finally { L.busy = false; } },
    async trkPin(acct){ const L = this.trkLink; if (!L.reason.trim()) { L.error = 'Write why this link is needed (it is kept in the account history).'; return; }
      if (acct && !confirm('Link the Tracking System account “'+acct.username+'” ('+acct.name+') to '+this.form.full_name+'? Their documents and actions in the Tracking System will be this account’s.')) return;
      this.saving = true; L.error = '';
      try { this.form.identity = await this.request('identity_pin', {id:this.form.id, trackingId:acct ? acct.id : null, reason:L.reason.trim()}, 'POST'); Object.assign(L, {open:false, rows:[], q:'', reason:''}); }
      catch (e) { L.error = e.message; } finally { this.saving = false; } },
    trkStatus(t){ return !t ? 'Not checked yet' : ({linked:'Linked (same HRMIS username)', pinned:'Linked by an administrator', unmapped:'No Tracking System account', ambiguous:'Needs an administrator: more than one match', unavailable:'Tracking System not reachable'})[t.status] || t.status; },
    clearDirectorySelection(){ this.directorySelected = ''; if (!this.form.id) Object.assign(this.form, {hrmis_id:'', username:'', full_name:'', department:'', position:''}); },
    searchDirectory(){ clearTimeout(this.directoryTimer); this.directoryController?.abort(); this.directorySerial++; this.directoryBusy = false; this.directoryRows = []; this.directoryMessage = ''; this.clearDirectorySelection(); this.directoryTimer = setTimeout(()=>this.loadDirectory(1), 300); },
    async loadDirectory(page=1){
      this.directoryController?.abort(); const serial = ++this.directorySerial; this.directoryBusy = true; this.modalError = ''; this.clearDirectorySelection();
      const controller = new AbortController(); this.directoryController = controller;
      try {
        const d = await this.request('directory', {q:this.directoryQuery.trim(), page}, 'GET', controller.signal);
        if (serial !== this.directorySerial || this.modal !== 'user') return;
        this.directoryRows = d.rows; this.directoryPage = d.page; this.directoryTotal = d.total; this.directoryMessage = d.total ? d.total+' HRMIS accounts found' : 'No matching HRMIS accounts';
      } catch (e) { if (serial === this.directorySerial && e.name !== 'AbortError') this.modalError = e.message; }
      finally { if (serial === this.directorySerial) this.directoryBusy = false; }
    },
    async choosePerson(){
      const p = this.directoryRows.find(r => r.hrmis_id === this.directorySelected);
      if (!p) { this.clearDirectorySelection(); return; }
      if (p.identity_conflict || p.existing_status === 'archived') return;
      if (p.existing_id) {
        this.saving = true;
        try { const u = await this.request('user', {id:p.existing_id}); this.form = {...u, assistance_roles:(u.assistance_roles||[]).filter(r=>AR_ROLE[r]), facilities_roles:(u.facilities_roles||[]).filter(r=>FB_ROLE[r]), joborders_roles:(u.joborders_roles||[]).filter(r=>JO_ROLE[r]), login_allowed:true, ...this.accessForm(u)}; }
        catch (e) { this.modalError = e.message; this.clearDirectorySelection(); } finally { this.saving = false; }
      } else Object.assign(this.form, {hrmis_id:p.hrmis_id, username:p.username, full_name:p.full_name, department:p.department, position:p.position, login_allowed:true});
    },
    async saveUser(){
      if (this.saving || !this.form.hrmis_id) return; this.saving = true; this.modalError = '';
      try {
        const f = this.form, body = {id:f.id, version:f.version, hrmis_id:f.hrmis_id, status:f.status, login_allowed:f.login_allowed, contact:f.contact || '', notes:f.notes || '',
          assistance_roles:f.assistance_roles, facilities_roles:f.facilities_roles, joborders_roles:f.joborders_roles};   // only these fields are sent (no mass assignment)
        if (f.access && f.access.installed !== false) Object.assign(body, {is_super_user:!!f.is_super_user, admin_access:!!(f.is_super_user && f.admin_access), admin_rights:f.is_super_user && f.admin_access ? (f.admin_rights || []) : [], module_access:f.module_access || {}});
        if (f.access && f.access.installed !== false && f.docAccess && f.docAccess.installed) { const dr = f.is_super_user ? (f.doc_rights || []) : [];   // v4.0 phase 2
          Object.assign(body, {doc_rights:dr, create_offices:dr.includes('create_any') ? String(f.create_offices || '').trim() : ''}); }
        if (f.assistance_available === false) delete body.assistance_roles; if (f.facilities_available === false) delete body.facilities_roles; if (f.joborders_available === false) delete body.joborders_roles;
        const saved = await this.request('save_user', body, 'POST');
        if (saved.id === this.user.id) { this.user = saved; this.refreshRights(); if (this.can('donations')) { try { Object.assign(this.ar, await this.arGet('init'), {available:true, error:''}); } catch { this.ar.available = false; } } await this.loadFb(); }
        this.saving = false; this.closeModal(); await Promise.all([this.loadUsers(this.page), this.updateSummary()]);
      } catch (e) { this.modalError = e.message; } finally { this.saving = false; }
    },
    async syncProfile(){
      if (this.saving) return; this.saving = true; this.modalError = '';
      try { const s = await this.request('sync_profile', {id:this.form.id, version:this.form.version}, 'POST'); ['username','full_name','department','position','version'].forEach(k => { this.form[k] = s[k]; }); if (s.id === this.user.id) this.user = s; await this.loadUsers(this.page); }
      catch (e) { this.modalError = e.message; } finally { this.saving = false; }
    },
    confirmArchive(row, restore){ this.restoreMode = restore; this.archiveReason = ''; this.openModal('archive', {...row}); },
    async archiveUser(){
      if (this.saving) return; this.saving = true; this.modalError = '';
      try { await this.request(this.restoreMode ? 'restore_user' : 'archive_user', {id:this.form.id, version:this.form.version, reason:this.archiveReason}, 'POST'); this.saving = false; this.closeModal(); await Promise.all([this.loadUsers(this.page), this.updateSummary()]); }
      catch (e) { this.modalError = e.message; } finally { this.saving = false; }
    },
    openHistory(row){ this.historyRows = []; this.historyTotal = 0; this.historyPage = 1; this.openModal('history', {...row}); this.loadHistory(1); },
    async loadHistory(page){
      const serial = ++this.historySerial; this.historyBusy = true;
      try { const d = await this.request('audit', {id:this.form.id, page}); if (serial !== this.historySerial) return; this.historyRows = d.rows; this.historyTotal = d.total; this.historyPage = d.page; }
      catch (e) { if (serial === this.historySerial) this.modalError = e.message; } finally { if (serial === this.historySerial) this.historyBusy = false; }
    },
    async logout(){
      if (this.signingOut) return; this.signingOut = true;
      try { try { await window.wsCalls?.endAll('logout'); } catch (e) {}   // v4.0 phase 3: a call in progress ends for the other person at once
        await window.OGPush?.beforeLogout(); await this.request('logout', {}, 'POST'); try { window.wsChatPoll?.stop({forget:true}); } catch (e) {} window.location.assign('./'); }
      catch (e) { this.error = e.message; this.signingOut = false; }
    },
  },
  mounted(){
    /* v4.0 phase 3: a chat message that could not be sent after the person left Chats (assets/messenger.js) */
    window.addEventListener('ws-toast', e => { if (e.detail) this.toast(String(e.detail)); });
    /* v3.70: follow-up tasks — other components open items by route; the buttons show only for people who may assign */
    window.ogOpenRoute = r => this.openRoute(r);
    { const fu = () => { this.fuCan = {dmts:false, donation:false, ...(window.ogFollowupCan || {})}; }; fu(); window.addEventListener('og-followup-ready', fu); }
    /* Tooltips (v3.26): anything with data-tip, and icon-only buttons with an aria-label, show a short dark label on hover or keyboard focus. */
    (() => { let tip = null, timer = 0, cur = null;
      const target = el => el && el.closest && el.closest('[data-tip], .btn.icon[aria-label], .mm-fab[aria-label], .mm-bell[aria-label]');
      const hide = () => { clearTimeout(timer); cur = null; if (tip) tip.hidden = true; };
      const show = el => { const text = el.getAttribute('data-tip') || el.getAttribute('aria-label'); if (!text) return;
        if (!tip) { tip = document.createElement('div'); tip.className = 'og-tip'; tip.setAttribute('role', 'tooltip'); document.body.appendChild(tip); }
        tip.textContent = text; tip.hidden = false; const r = el.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight;
        let top = r.bottom + 8, left = r.left + r.width / 2 - w / 2; if (top + h > innerHeight - 6) top = r.top - h - 8;
        tip.style.top = Math.max(6, top) + 'px'; tip.style.left = Math.min(innerWidth - w - 6, Math.max(6, left)) + 'px'; };
      const enter = e => { const el = target(e.target); if (!el || el === cur) return; hide(); cur = el; timer = setTimeout(() => cur === el && show(el), 380); };
      document.addEventListener('mouseover', enter); document.addEventListener('focusin', enter);
      document.addEventListener('mouseout', e => { const el = target(e.target); if (el && el === cur && !el.contains(e.relatedTarget)) hide(); });
      ['focusout', 'mousedown', 'keydown'].forEach(n => document.addEventListener(n, hide)); addEventListener('scroll', hide, true);
    })();
    this.syncShell();
    window.OGPush?.register();
    if (window.OGInstall) { const sync = s => { this.install = {visible:s.visible, canPrompt:s.canPrompt}; }; sync(OGInstall.state()); OGInstall.onChange(sync); }
    try { const h = +localStorage.getItem('og.installBannerHidden') || 0; this.installHidden = h > Date.now() - 30 * 86400000; } catch (e) { this.installHidden = false; }
    // v3.29: a newer OG on the server → "Refresh" banner (checked every 10 minutes and when the window comes back)
    setInterval(() => { if (!document.hidden) { this.checkVersion(); this.refreshRights(); } }, 600000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { this.checkVersion(); this.refreshRights(); } });
    this.initialize();
    window.addEventListener('resize', () => { this.width = window.innerWidth; if (!this.isNarrow) this.drawer = false; });
    document.addEventListener('keydown', this.globalKeys);
    window.addEventListener('click', () => { this.userMenu = false; });
    window.addEventListener('keydown', e => { if (e.key === 'Escape') this.userMenu = false; });
    window.addEventListener('hashchange', () => { if (this.ready && location.hash.slice(1) !== this.view && !location.hash.startsWith('#r/')) this.go(location.hash.slice(1) || 'home', {}, true); });   // Back/Forward and typed addresses: show that screen without adding another history entry
    setInterval(() => { if (!document.hidden && !this.modal && this.ready && this.ar.available) this.loadOverview(); if (!document.hidden && this.ready) this.fbCounts(); }, 90000);
  },
});

app.component('og-icon', {props:['name'], computed:{d(){ return ICONS[this.name] || ICONS.file; }}, template:'<svg class="og-icon" viewBox="0 0 24 24" aria-hidden="true"><path :d="d"></path></svg>'});

app.component('budget-meter', {
  props:['position','pending'],
  computed:{
    seg(){
      const p = this.position, total = Math.max(1, Number(p.TotalCents));
      const released = Number(p.ReleasedCents), issued = Number(p.IssuedCents) - released, remaining = Math.max(0, Number(p.RemainingCents));
      const pending = Math.min(Number(this.pending || 0), remaining), free = remaining - pending;
      const w = v => (v * 100 / total) + '%';
      return {released, issued, pending, free, over:Math.max(0, Number(this.pending || 0) - remaining), w:{released:w(released), issued:w(issued), pending:w(pending)}};
    },
  },
  methods:{peso},
  template:`<div>
    <div class="meter" role="img" :aria-label="'Budget: '+peso(seg.released)+' released, '+peso(seg.issued)+' issued not released, '+peso(seg.pending)+' approved not vouchered, '+peso(seg.free)+' free'">
      <span class="released" :style="{width:seg.w.released}" :title="'Released: '+peso(seg.released)"></span>
      <span class="issued" :style="{width:seg.w.issued}" :title="'Issued, not yet released: '+peso(seg.issued)"></span>
      <span class="pending" :style="{width:seg.w.pending}" :title="'Approved, no voucher yet: '+peso(seg.pending)"></span>
      <span class="rest" :title="'Free to approve: '+peso(seg.free)"></span>
    </div>
    <div class="legend">
      <div><span class="lg-label"><i class="swatch released"></i>Released</span><span class="lg-value">{{peso(seg.released)}}</span></div>
      <div><span class="lg-label"><i class="swatch issued"></i>Voucher issued, not released</span><span class="lg-value">{{peso(seg.issued)}}</span></div>
      <div><span class="lg-label"><i class="swatch pending"></i>Approved, no voucher yet</span><span class="lg-value">{{peso(pending||0)}}</span></div>
      <div><span class="lg-label"><i class="swatch rest"></i>Free to approve</span><span class="lg-value">{{peso(seg.free)}}</span></div>
    </div>
    <p class="small" style="color:var(--danger);margin-top:8px" v-if="seg.over>0">Approved amounts are {{peso(seg.over)}} more than the remaining budget.</p>
  </div>`,
});

app.component('bar-chart', {
  props:['values','labels','current','fmt'],
  data:()=>({hover:-1}),
  computed:{
    max(){ const m = Math.max(...this.values, 0); if (!m) return 100; const mag = Math.pow(10, Math.floor(Math.log10(m))); return Math.ceil(m / mag * 1.1) * mag; },
    bars(){ const W = 600, H = 170, pad = 36, bw = (W - pad) / this.values.length; return this.values.map((v,i) => ({i, x:pad + i*bw + bw*0.18, w:bw*0.64, h:Math.max(v>0?2:0, v/this.max*H), y:H - Math.max(v>0?2:0, v/this.max*H) + 10, cx:pad + i*bw + bw/2, v})); },
    grid(){ return [0, .5, 1].map(f => ({y:170 - f*170 + 10, label:this.fmt(this.max*f)})); },
    tip(){ if (this.hover < 0) return null; const b = this.bars[this.hover]; return {left:(b.cx/600*100)+'%', top:(b.y/200*100)+'%', text:this.labels[b.i]+': '+this.fmt(b.v)}; },
  },
  template:`<div class="chart" @mouseleave="hover=-1">
    <svg viewBox="0 0 600 200" role="img" :aria-label="labels.map((l,i)=>l+' '+fmt(values[i])).join(', ')">
      <g v-for="g in grid" :key="g.y"><line class="gridline" x1="36" :x2="600" :y1="g.y" :y2="g.y"></line><text class="axis" x="30" :y="g.y+4" text-anchor="end">{{g.label}}</text></g>
      <g v-for="b in bars" :key="b.i" @mouseenter="hover=b.i" @touchstart.passive="hover=b.i">
        <rect :x="b.x-6" y="0" :width="b.w+12" height="185" fill="transparent"></rect>
        <path :class="['bar',{future:b.i>current,hover:hover===b.i}]" :d="'M'+b.x+','+(b.y+b.h)+'V'+(b.y+Math.min(4,b.h))+'q0,-'+Math.min(4,b.h)+' '+Math.min(4,b.h)+',-'+Math.min(4,b.h)+'H'+(b.x+b.w-Math.min(4,b.h))+'q'+Math.min(4,b.h)+',0 '+Math.min(4,b.h)+','+Math.min(4,b.h)+'V'+(b.y+b.h)+'Z'" v-if="b.h>0"></path>
        <text class="axis" :x="b.cx" y="197" text-anchor="middle">{{labels[b.i]}}</text>
      </g>
    </svg>
    <div class="tip" v-if="tip" :style="{left:tip.left,top:tip.top}">{{tip.text}}</div>
  </div>`,
});

app.component('audit-timeline', {
  props:['rows'], methods:{actionLabel:v=>auditLabels[v]||titleCase(v), datetime, describe},
  template:`<ol class="timeline"><li v-for="item in rows" :key="item.id"><div><strong>{{actionLabel(item.action)}}</strong> <span class="muted">{{item.target_name||'PGR-WORKSPACE account'}} · by {{item.actor_name||'System'}}</span></div><div class="when">{{datetime(item.created_at)}}</div><details v-if="describe(item).length"><summary>View changes</summary><dl><template v-for="(e,i) in describe(item)" :key="i"><dt>{{e[0]}}</dt><dd>{{e[1]}}</dd></template></dl></details></li><li v-if="!rows.length" class="muted">No history to display.</li></ol>`,
});

(window.OG_PLUGINS || []).forEach(plugin => plugin(app));   // Facility Scheduler (assets/facilities.js)
app.component('og-attendance', window.CAAttendance);
app.mount('#app');
})();
