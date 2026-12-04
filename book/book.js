'use strict';
/* PGR Facilities Booking System — public page. No sign-in for the public facilities; PGR employees sign in with HRMIS
   for the facilities open only to employees. Times are Philippine local time, handled as plain text (no time-zone shifts). */
(() => {
const API = 'api.php';
const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const pad = n => String(n).padStart(2, '0');
const ymd = d => `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`;
const parse = s => { const m = String(s||'').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/); return m ? new Date(+m[1], +m[2]-1, +m[3], +(m[4]||0), +(m[5]||0)) : null; };
const time12 = d => { const h = d.getHours(), m = d.getMinutes(); return (h%12||12)+(m?':'+pad(m):'')+(h<12?' AM':' PM'); };
const shortDay = d => MONTHS[d.getMonth()].slice(0,3)+' '+d.getDate();
const uuid = () => { if (window.crypto?.randomUUID) try { return crypto.randomUUID(); } catch {}
  const b = crypto.getRandomValues(new Uint8Array(16)); b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
  const h = [...b].map(x => x.toString(16).padStart(2,'0')).join(''); return `${h.slice(0,8)}-${h.slice(8,12)}-${h.slice(12,16)}-${h.slice(16,20)}-${h.slice(20)}`; };
const store = { get(k){ try { return localStorage.getItem('pgrfb.'+k); } catch { return null; } }, set(k,v){ try { localStorage.setItem('pgrfb.'+k, v); } catch {} } };
/* Line icons (24 × 24, stroke) — facility types and page controls */
const ICONS = {
  hall:'M3 21h18 M5 21V10 M19 21V10 M9.5 21v-6h5v6 M2 10l10-6 10 6',
  court:'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M2 12h20 M12 2v20 M5.6 4.4c3.2 3.6 3.2 11.6 0 15.2 M18.4 4.4c-3.2 3.6-3.2 11.6 0 15.2',
  pavilion:'M2 20h20 M3 9l9-5 9 5 M5 9v11 M19 9v11 M9 20v-5h6v5 M3 9h18',
  conference:'M3 14h18 M6 14v6 M18 14v6 M7 10.5a2 2 0 1 0 0-4 2 2 0 0 0 0 4z M17 10.5a2 2 0 1 0 0-4 2 2 0 0 0 0 4z M12 9a2 2 0 1 0 0-4 2 2 0 0 0 0 4z',
  lobby:'M4 21V4h16v17 M2 21h20 M10 21v-5h4v5 M8 8h2 M14 8h2 M8 12h2 M14 12h2',
  room:'M5 21V3h11v18 M2 21h20 M13 12h.01 M16 6h3v15',
  lock:'M5 11h14v10H5z M8 11V7a4 4 0 0 1 8 0v4',
  user:'M20 21v-2a7 7 0 0 0-14 0v2 M17 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
  users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z M22 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',
  pin:'M12 22s-7-6.5-7-12a7 7 0 0 1 14 0c0 5.5-7 12-7 12z M12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
  calendar:'M3 5h18v16H3z M16 3v4 M8 3v4 M3 10h18',
  search:'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z M21 21l-4.35-4.35',
  globe:'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M2 12h20 M12 2a15 15 0 0 1 0 20 M12 2a15 15 0 0 0 0 20',
  badge:'M3 5h18v14H3z M7 15h5 M15 11.5a1.8 1.8 0 1 0 0-3.6 1.8 1.8 0 0 0 0 3.6z M13 15.5c.4-1.3 1.2-2 2-2s1.6.7 2 2 M7 9h4',
  mail:'M3 5h18v14H3z M3 7l9 6 9-6',
  chevron:'M9 18l6-6-6-6',
};
const blankForm = () => ({activityType:'', eventName:'', organization:'', start:'', end:'', attendees:'', contactNo:'', requestedBy:'', email:'', notes:'', website:''});

Vue.createApp({
  data: () => ({
    ready:false, fatal:'', init:{open:false, closedMessage:'', settings:{}, locations:{}, activities:{}, facilities:[], govActivities:[]},
    page:'book', facility:null, emp:null, login:{open:false, username:'', password:'', error:'', busy:false, facility:null},
    form:blankForm(), letter:null, error:'', sending:false, uploadPct:null, openedAt:Date.now(), client:uuid(),
    sentTo:'', verifyMsg:'', trackForm:{trackingNo:'', email:''}, t:null, key:'', justSent:false,
    changeKind:'', change:{newStart:'', newEnd:'', reason:''},
  }),
  computed: {
    publicFacs(){ return this.init.facilities.filter(f => (f.Audience || 'public') !== 'employees'); },
    empFacs(){ return this.init.facilities.filter(f => f.Audience === 'employees'); },
    isGov(){ return this.init.govActivities.includes(this.form.activityType); },
    clash(){
      const a = parse(this.form.start), b = parse(this.form.end);
      if (!a || !b) return '';
      if (b <= a) return 'The end must be later than the start.';
      if (this.form.start.slice(0,10) < this.init.firstDate) return 'The start date has already passed.';
      if (this.form.start.slice(0,16) <= (this.init.now || '')) return 'The start time has already passed. Choose a later time today or another day.';
      if ((b - a) > this.init.maxDays*86400000) return 'One request can cover at most '+this.init.maxDays+' days.';
      return '';   // v3.77: whether the time is free is never shown here; the Office checks it and the form answers generically
    },
    steps(){
      const t = this.t; if (!t) return [];
      const st = t.status, stop = ['declined','cancelled','lapsed','expired'].includes(st);
      const mk = (label, done, cur, sub='') => ({label, sub, cls: done ? 'done' : cur ? 'cur' : 'todo'});
      if (t.isGovernment) {
        const s = [mk('Received', true), mk('Under review', st!=='new', st==='new'), mk('Confirmed', st==='confirmed', false)];
        if (stop) s[st==='cancelled'?2:1] = {label:t.statusLabel, cls:'stop'};
        return s;
      }
      // Payment first: the Office checks the schedule and endorses it for payment; the requester pays; then the EA approves the use.
      const s = [mk('Received', true), mk('Endorsed for payment', ['awaiting_payment','paid','confirmed'].includes(st), st==='new'),
        mk('Payment', ['paid','confirmed'].includes(st), st==='awaiting_payment', st==='awaiting_payment'?'by '+t.payDue:''), mk('Approved', st==='confirmed', st==='paid')];
      if (st === 'declined') s[t.paid ? 3 : 1] = {label:'Not approved', cls:'stop'};
      if (st === 'lapsed') s[2] = {label:'Not paid', cls:'stop'};
      if (st === 'cancelled') s[3] = {label:'Cancelled', cls:'stop'};
      return s;
    },
    statusTone(){ return ({new:'hold', awaiting_payment:'pay', paid:'pay', confirmed:'ok', declined:'danger', cancelled:'danger', lapsed:'danger', expired:'danger'})[this.t?.status] || ''; },
  },
  watch: {
    'form.start'(v){ if (v && (!this.form.end || this.form.end <= v)) { const d = parse(v); d.setHours(d.getHours()+4); this.form.end = ymd(d)+'T'+pad(d.getHours())+':'+pad(d.getMinutes()); } },
  },
  methods: {
    async call(action, {method='GET', params={}, body=null, raw=null} = {}){
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json', 'X-CSRF-Token':this.init.csrf || ''}};
      let url = API;
      if (method === 'GET') url += '?'+new URLSearchParams({action, ...params});
      else if (raw) { url += '?'+new URLSearchParams({action, ...params}); opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
      else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, ...body}); }
      const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), raw ? 120000 : 30000); opts.signal = ctl.signal;
      try {
        const res = await fetch(url, opts);
        if (!(res.headers.get('Content-Type')||'').includes('application/json')) { const e = Error('The server is not answering properly (HTTP '+res.status+'). Please try again later.'); e.status = res.status; throw e; }
        const out = await res.json();
        if (!res.ok || !out.success) { const e = Error(out.message || out.error || 'Something went wrong. Please try again.'); e.status = res.status; throw e; }
        return out.data;
      } catch (e) { if (e.name === 'AbortError') throw Error('The server took too long to answer. Please try again.'); throw e; }
      finally { clearTimeout(timer); }
    },
    async load(){
      this.fatal = '';
      try {
        this.init = await this.call('init');
        this.emp = this.init.employee || null;
        this.ready = true; this.route();
      } catch (e) { this.fatal = e.message; }
    },
    route(){
      const h = decodeURIComponent(location.hash.slice(1)), parts = h.split('/');
      this.error = '';
      if (parts[0] === 'verify' && parts[1]) return this.verify(parts[1]);
      if (parts[0] === 'track' && parts[1] && parts[2]) return this.track({trackingNo:parts[1], key:parts[2]});
      if (parts[0] === 'track') { this.page = 'track'; return; }
      this.page = 'book';
    },
    goBook(){ history.replaceState(null, '', location.pathname); this.page = 'book'; this.error = ''; window.scrollTo({top:0}); },
    goTrack(){ history.replaceState(null, '', '#track'); this.page = 'track'; this.error = ''; this.t = null; window.scrollTo({top:0}); },
    /** Icon by kind of facility, from its name. */
    facIcon(f){ const n = String(f.Name || '').toLowerCase();
      return /court|gym/.test(n) ? 'court' : /lagoon|pavilion|park/.test(n) ? 'pavilion' : /conference|meeting/.test(n) ? 'conference' : /lobby/.test(n) ? 'lobby' : /room/.test(n) ? 'room' : 'hall'; },
    // ---- PGR employee sign-in (HRMIS)
    openLogin(f=null){ this.login = {open:true, username:'', password:'', error:'', busy:false, facility:f}; this.$nextTick(() => this.$refs.loginUser?.focus()); },
    closeLogin(){ if (!this.login.busy) this.login.open = false; },
    async doLogin(){
      if (this.login.busy) return; this.login.error = '';
      if (!this.login.username || !this.login.password) return this.login.error = 'Enter your HRMIS username and password.';
      this.login.busy = true;
      try {
        const d = await this.call('emp_login', {method:'POST', body:{username:this.login.username, password:this.login.password}});
        this.emp = d.employee; const next = this.login.facility; this.login = {open:false, username:'', password:'', error:'', busy:false, facility:null};
        await this.reloadFacilities();
        const nf = next && this.init.facilities.find(f => +f.Id === +next.Id);
        this.fillFromEmployee(); if (nf) this.pick(nf);
      } catch (e) { this.login.error = e.status === 419 ? 'The page was open too long. Reload it, then sign in again.' : e.message; this.login.password = ''; }
      finally { this.login.busy = false; }
    },
    async logout(){
      try { await this.call('emp_logout', {method:'POST', body:{}}); } catch {}
      this.emp = null; if (this.facility && this.facility.Audience === 'employees') { this.facility = null; }
      await this.reloadFacilities();
    },
    /** The list depends on the sign-in: employees-only facilities are sent only to a signed-in PGR employee. */
    async reloadFacilities(){
      try { const d = await this.call('init'); this.init.facilities = d.facilities; this.init.employeeOnly = d.employeeOnly; if (d.csrf) this.init.csrf = d.csrf; this.emp = d.employee || null; } catch {}
    },
    fillFromEmployee(){ if (!this.emp) return; if (!this.form.requestedBy) this.form.requestedBy = this.emp.name; if (!this.form.organization && this.emp.department) this.form.organization = this.emp.department; },
    pick(f){
      if (f.Audience === 'employees' && !this.emp) return this.openLogin(f);
      if (f.Audience === 'employees') this.fillFromEmployee();
      this.facility = f; this.$nextTick(() => document.getElementById('when')?.scrollIntoView({behavior:'smooth', block:'start'})); },
    pickLetter(e){ this.letter = e.target.files[0] || null; },
    async upload(file){
      if (file.size > this.init.maxFileBytes) throw Error('The letter is larger than 10 MB. Scan it at a lower resolution and try again.');
      const MIN = 16*1024; let size = Math.min(this.init.chunkBytes, Number(store.get('part')) || this.init.chunkBytes);
      this.uploadPct = 0;
      try {
        for (;;) {
          const total = Math.max(1, Math.ceil(file.size/size)), id = uuid();
          try {
            for (let i = 0; i < total; i++) {
              await this.call('chunk', {method:'POST', params:{client:this.client, uploadId:id, index:i, total, size:file.size, name:file.name}, raw:file.slice(i*size, (i+1)*size)});
              this.uploadPct = Math.round((i+1)*100/total);
            }
            store.set('part', String(size)); return id;
          } catch (e) { if (e.status !== 413 || size <= MIN) throw e; size = Math.max(MIN, Math.floor(Math.min(size, file.size)/2)); this.uploadPct = 0; }
        }
      } finally { this.uploadPct = null; }
    },
    async submit(){
      if (this.sending) return; this.error = '';
      const f = this.form;
      if (!f.activityType) return this.error = 'Choose the type of activity.';
      for (const [k, label] of [['eventName','name of the event'],['organization','name of the organization'],['start','start date and time'],['end','end date and time'],['contactNo','contact number'],['requestedBy','name of the person requesting'],['email','email address']])
        if (!String(f[k]).trim()) return this.error = 'Enter the '+label+'.';
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.email)) return this.error = 'Enter a valid email address.';
      if (this.clash) return this.error = this.clash;
      if (this.isGov && !this.letter) return this.error = 'Attach your letter request (PDF, JPG or PNG).';
      this.sending = true;
      try {
        const letterUploadId = this.isGov ? await this.upload(this.letter) : '';
        const d = await this.call('submit', {method:'POST', body:{...f, facilityId:this.facility.Id, client:this.client, letterUploadId, elapsed:Date.now()-this.openedAt}});
        this.form = blankForm(); this.letter = null; if (this.$refs.letter) this.$refs.letter.value = '';
        if (d.trackingNo) { this.justSent = true; this.sending = false; history.replaceState(null, '', '#track/'+encodeURIComponent(d.trackingNo)+'/'+d.key); await this.track({trackingNo:d.trackingNo, key:d.key}, true); }
        else { this.sentTo = d.email; this.page = 'sent'; window.scrollTo({top:0}); }
      } catch (e) { this.error = e.message; if (e.status === 401) { this.emp = null; this.openLogin(this.facility); } }
      finally { this.sending = false; }
    },
    async verify(token){
      this.page = 'verify'; this.verifyMsg = 'Confirming your email…'; this.error = '';
      try {
        const d = await this.call('verify', {method:'POST', body:{token}});
        this.justSent = !d.already;
        history.replaceState(null, '', '#track/'+encodeURIComponent(d.trackingNo)+'/'+d.key);
        await this.track({trackingNo:d.trackingNo, key:d.key}, true);
      } catch (e) { this.verifyMsg = 'We could not confirm this request.'; this.error = e.message; }
    },
    async track(q=null, keepFlag=false){
      if (this.sending) return; this.error = ''; this.sending = true;
      if (!keepFlag) this.justSent = false;
      const body = q || {trackingNo:this.trackForm.trackingNo.toUpperCase(), email:this.trackForm.email};
      try {
        this.t = await this.call('track', {method:'POST', body});
        this.changeKind = ''; this.page = 'status';
        history.replaceState(null, '', '#track/'+encodeURIComponent(this.t.trackingNo)+'/'+this.t.key);
        window.scrollTo({top:0});
      } catch (e) { this.error = e.message; if (this.page !== 'track') this.page = 'track'; }
      finally { this.sending = false; }
    },
    openChange(kind){ this.changeKind = kind; this.error = ''; this.change = {newStart:'', newEnd:'', reason:''}; },
    async sendChange(){
      if (this.sending) return; this.error = '';
      if (!this.change.reason.trim()) return this.error = 'Enter the reason.';
      if (this.changeKind === 'reschedule' && (!this.change.newStart || !this.change.newEnd)) return this.error = 'Enter the new start and end.';
      this.sending = true;
      try { this.t = await this.call('change', {method:'POST', body:{trackingNo:this.t.trackingNo, key:this.t.key, kind:this.changeKind, ...this.change}}); this.changeKind = ''; }
      catch (e) { this.error = e.message; } finally { this.sending = false; }
    },
    /** History times come from the server in UTC. */
    stamp(v){ const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return '';
      return new Intl.DateTimeFormat('en-PH',{timeZone:'Asia/Manila', month:'short', day:'numeric', hour:'numeric', minute:'2-digit'}).format(new Date(Date.UTC(+m[1], +m[2]-1, +m[3], +m[4], +m[5]))); },
  },
  mounted(){ this.load(); window.addEventListener('hashchange', () => { if (this.ready) this.route(); }); },
}).component('bk-icon', {props:['name'], computed:{d(){ return ICONS[this.name] || ICONS.hall; }}, template:'<svg class="bk-i" viewBox="0 0 24 24" aria-hidden="true"><path :d="d"></path></svg>'})
  .mount('#app');
})();
