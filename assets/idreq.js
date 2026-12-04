'use strict';
/*
 * ID REQUEST (v4.9.9) - view 'idreq', component <og-idreq>: the ID Request admin inside PGR-WORKSPACE.
 * Staff (HRMIS access level admin, as in the ID Request admin): dashboard counts, the list, one request in full, status
 * changes (On-Process makes the HRMIS sign-up account; Ready for Pickup emails the employee) and delete.
 * Everyone else: "My ID requests". Server: idreq/api.php (app/idreq.php).
 */
(() => {
const API = 'idreq/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const day = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : ''; };
const dayTime = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return day(v); const h = +m[4]; return day(v) + ', ' + ((h % 12) || 12) + ':' + m[5] + (h < 12 ? ' AM' : ' PM'); };
const STATUSES = [
  {s:'Pending', cls:'warn', what:'Waiting to be checked.'},
  {s:'On-Process', cls:'info', what:'Being made. Also creates the employee\'s HRMIS sign-up account (inactive, pending HR approval) if it has none yet.'},
  {s:'Ready for Pickup', cls:'ok', what:'Emails the employee that the ID can be claimed at the IT Office.'},
  {s:'Printed', cls:'', what:'The ID was printed and released.'},
  {s:'Rejected', cls:'danger', what:'Not accepted. Write the reason; the employee sees it.'},
];
const CLS = Object.fromEntries(STATUSES.map(x => [x.s, x.cls]));
const MINE_TEXT = {
  'Pending':'Received. The IT Office will check it soon.',
  'On-Process':'Your ID is being made.',
  'Ready for Pickup':'Your ID is ready. Claim it at the IT Office, Capitol Building, 8:00 AM to 5:00 PM on weekdays. Bring a valid government ID.',
  'Printed':'Your ID was printed and released.',
  'Rejected':'Your request was not accepted. See the reason below and send a new request.',
};

const css = [
  '.idr{max-width:1180px}',
  '.idr .kpis{grid-template-columns:repeat(5,minmax(0,1fr));margin:4px 0 18px}',
  '.idr .kpi{cursor:pointer;font:inherit;color:inherit}',
  '.idr .kpi:hover{background:var(--hover)}',
  '.idr .kpi.on{border-color:var(--accent);box-shadow:inset 0 0 0 1px var(--accent)}',
  '.idr .kpi:focus-visible{outline:2px solid var(--focus);outline-offset:2px}',
  '.idr .kpi-note.warn{color:var(--warn)} .idr .kpi-note.bad{color:var(--danger)}',
  '.idr-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px 10px;margin:0 0 12px}',
  '.idr-search{position:relative;flex:1 1 280px;max-width:440px}',
  '.idr-search input{width:100%;min-height:38px;padding:0 60px 0 34px;border:1px solid var(--border-strong);border-radius:8px;background:var(--surface);font:inherit;font-size:14px}',
  '.idr-search input:focus{outline:2px solid var(--focus);outline-offset:1px;border-color:var(--accent)}',
  '.idr-search input::-webkit-search-cancel-button{-webkit-appearance:none;appearance:none}',
  '.idr-search .og-icon{position:absolute;left:10px;top:50%;transform:translateY(-50%);color:var(--text-3);width:16px;height:16px}',
  '.idr-search button{position:absolute;right:5px;top:50%;transform:translateY(-50%);border:0;background:none;color:var(--text-3);font-size:13px;padding:5px 8px;border-radius:4px;cursor:pointer}',
  '.idr-search button:hover{background:var(--hover);color:var(--text)}',
  '.idr-bar select{width:auto;flex:0 0 auto;min-height:38px;border:1px solid var(--border-strong);border-radius:8px;background:var(--surface);padding:0 10px;font:inherit;font-size:14px}',
  '.idr-sp{flex:1}',
  '.idr-filter{font-size:13px;color:var(--text-2);margin:0 0 10px}',
  '.idr-filter button{margin-left:6px}',
  '.idr-wrap{border:1px solid var(--border);border-radius:var(--radius-lg,12px);background:var(--surface);overflow:auto}',
  '.idr-t{width:100%;border-collapse:collapse;font-size:14px}',
  '.idr-t th{background:var(--panel);text-align:left;font-weight:600;font-size:12.5px;color:var(--text-2);padding:9px 12px;border-bottom:1px solid var(--border);white-space:nowrap}',
  '.idr-t td{padding:10px 12px;border-bottom:1px solid var(--border);vertical-align:middle}',
  '.idr-t tbody tr{cursor:pointer}',
  '.idr-t tbody tr:hover td{background:var(--hover)}',
  '.idr-t tr:last-child td{border-bottom:0}',
  '.idr-no{font-variant-numeric:tabular-nums;color:var(--text-2);white-space:nowrap}',
  '.idr-who{display:flex;align-items:center;gap:10px;min-width:220px}',
  '.idr-who img,.idr-who .idr-ph{width:34px;height:34px;border-radius:50%;object-fit:cover;background:var(--navy-50,#EEF2F9);flex-shrink:0;display:grid;place-items:center;color:var(--navy-700,#1B3566);font-size:12px;font-weight:600}',
  '.idr-who b{display:block;font-weight:600}',
  '.idr-who a,.idr-who button.idr-name{border:0;background:none;padding:0;font:inherit;font-weight:600;color:var(--text);text-align:left;cursor:pointer}',
  '.idr-who button.idr-name:hover{color:var(--accent);text-decoration:underline}',
  '.idr-sub{display:block;font-size:12.5px;color:var(--text-3)}',
  '.idr-age{font-variant-numeric:tabular-nums;white-space:nowrap}',
  '.idr-age.a1{color:var(--warn);font-weight:600} .idr-age.a2{color:#B54708;font-weight:600} .idr-age.a3{color:var(--danger);font-weight:700}',
  '.idr-date{white-space:nowrap;color:var(--text-2)}',
  '.idr-pager{display:flex;align-items:center;gap:8px;margin:12px 0 0;font-size:13px;color:var(--text-2)}',
  '.idr-empty{padding:40px 16px;text-align:center;color:var(--text-2)}',
  '.idr-empty h3{margin:0 0 4px;font-size:16px;color:var(--text)}',
  '.idr-head{display:flex;flex-wrap:wrap;align-items:flex-start;gap:12px 16px;margin:0 0 18px}',
  '.idr-head h1{margin:0;font-size:24px}',
  '.idr-head h1:focus{outline:none}',
  '.idr-head .idr-meta{font-size:13px;color:var(--text-2);margin-top:4px}',
  '.idr-head .idr-acts{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap}',
  '.idr-back{margin:0 0 12px}',
  '.idr-grid{display:grid;grid-template-columns:300px minmax(0,1fr);gap:16px;align-items:start}',
  '.idr-card{border:1px solid var(--border);border-radius:var(--radius-lg,12px);background:var(--surface);padding:16px;margin-bottom:16px}',
  '.idr-card h2{font-size:15px;margin:0 0 12px}',
  '.idr-photo{display:block;width:100%;aspect-ratio:4/5;object-fit:cover;border-radius:10px;background:var(--panel)}',
  '.idr-sig{display:block;width:100%;max-height:110px;object-fit:contain;background:#fff;border:1px solid var(--border);border-radius:8px}',
  '.idr-none{font-size:13px;color:var(--text-3);padding:18px 0;text-align:center;background:var(--panel);border-radius:8px}',
  '.idr-big{margin-top:8px;padding:12px;border-radius:10px;background:var(--navy-50,#EEF2F9);text-align:center}',
  '.idr-big b{display:block;font-size:20px;font-family:var(--f-head);color:var(--navy-800,#142850)}',
  '.idr-big span{font-size:12px;color:var(--text-2)}',
  '.idr-dl{display:grid;grid-template-columns:150px minmax(0,1fr);gap:7px 14px;margin:0;font-size:14px}',
  '.idr-dl dt{color:var(--text-2)} .idr-dl dd{margin:0;overflow-wrap:anywhere}',
  '.idr-dl dd.idr-blank{color:var(--text-3)}',
  '.idr-two{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}',
  '.idr-remark{margin:0 0 16px;padding:12px 14px;border-radius:10px;border:1px solid var(--border);background:var(--panel);font-size:14px;white-space:pre-wrap}',
  '.idr-remark b{display:block;font-size:12.5px;color:var(--text-2);margin-bottom:2px;white-space:normal}',
  '.idr-pw{font-family:var(--f-mono,monospace);background:var(--panel);padding:2px 6px;border-radius:4px}',
  '.idr-opts{display:grid;gap:8px;margin:0 0 14px}',
  '.idr-opt{display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border:1px solid var(--border);border-radius:10px;cursor:pointer}',
  '.idr-opt:hover{background:var(--hover)} .idr-opt.on{border-color:var(--accent);background:var(--accent-soft,#EEF2F9)}',
  '.idr-opt input{margin-top:3px} .idr-opt b{display:block;font-weight:600} .idr-opt small{color:var(--text-2);font-size:12.5px}',
  '.idr-opt.cur{opacity:.6}',
  '.idr-f label{display:block;font-weight:600;font-size:13.5px;margin:0 0 6px}',
  '.idr-f textarea,.idr-f input{width:100%;border:1px solid var(--border-strong);border-radius:8px;padding:8px 10px;font:inherit;font-size:14px;background:var(--surface)}',
  '.idr-f textarea{min-height:84px;resize:vertical}',
  '.idr-f .hint{font-size:12.5px;color:var(--text-3);margin-top:4px}',
  '.idr-err{color:var(--danger);font-size:13.5px;margin:10px 0 0}',
  '.idr-mine{display:grid;gap:12px;max-width:760px}',
  '.idr-mine .idr-card{margin:0}',
  '.idr-mine-top{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;margin-bottom:6px}',
  '.idr-mine-top b{font-size:15px}',
  '.idr-mine p{margin:4px 0 0;font-size:14px;color:var(--text-2)}',
  '@media (max-width:1100px){.idr .kpis{grid-template-columns:repeat(3,minmax(0,1fr))}}',
  '@media (max-width:860px){.idr-grid{grid-template-columns:1fr}.idr-grid>div:first-child{display:grid;grid-template-columns:1fr 1fr;gap:12px}.idr-grid>div:first-child .idr-card{margin:0}}',
  '@media (max-width:640px){.idr .kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.idr-two{grid-template-columns:1fr}.idr-dl{grid-template-columns:1fr;gap:0}.idr-dl dd{margin-bottom:8px}',
  '.idr .kpi{padding:10px 12px}.idr .kpi .kpi-value{font-size:20px}.idr-blank-note{display:none}.idr-t td.idr-c-st,.idr-t td.idr-age{display:inline-block;margin:4px 10px 0 0}.idr-t td.idr-no{display:none}.idr-t thead{display:none}.idr-t tr{display:block;padding:10px 12px;border-bottom:1px solid var(--border)}.idr-t td{display:block;border:0;padding:2px 0}.idr-t td.idr-c-type,.idr-t td.idr-c-date{display:none}.idr-grid>div:first-child{grid-template-columns:1fr}}',
].join('\n');
if (!document.getElementById('og-idr-style')) { const st = document.createElement('style'); st.id = 'og-idr-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st); }

async function call(params, body, csrf) {
  const opt = {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}};
  if (body) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(Object.assign({csrf}, body)); }
  const res = await fetch(API + (params ? '?' + new URLSearchParams(params) : ''), opt);
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Object.assign(Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.'), {status:res.status});
  const j = await res.json();
  if (!res.ok || !j.success) throw Object.assign(Error(j.message || 'That did not work. Try again.'), {status:res.status});
  return {data:j.data, message:j.message};
}

const component = {
  name: 'og-idreq',
  props: {csrf:{type:String, default:''}},
  emits: ['fail', 'toast'],
  data: () => ({
    ready:false, staff:false, error:'',
    counts:null, filter:'', q:'', sort:'newest', page:1, list:null, busy:false, serial:0, timer:0,
    open:null, openBusy:false, pw:null,
    dlg:'', next:'', remarks:'', saving:false, dlgErr:'', confirm:'',
    mine:null,
  }),
  computed: {
    statuses: () => STATUSES,
    rows() { return (this.list && this.list.rows) || []; },
    filterLabel() { return this.filter === 'overdue' ? 'Pending for more than 14 days' : this.filter; },
    retryHrmis() { return !!this.open && this.open.status === 'On-Process' && this.next === 'On-Process' && !this.open.hrmis.created; },
    canSave() { return !this.saving && this.next && (this.next !== this.open.status || this.remarks.trim() !== (this.open.remarks || '') || this.retryHrmis) && (this.next !== 'Rejected' || this.remarks.trim()); },
  },
  async mounted() {
    try { this.staff = !!(await call({action:'me'})).data.staff; }
    catch (e) { this.error = e.message; if (e.status === 401) this.$emit('fail', e); }
    this.ready = true;
    if (this.staff) { this.loadCounts(); this.load(); } else if (!this.error) this.loadMine();
  },
  unmounted() { clearTimeout(this.timer); },
  methods: {
    day, dayTime,
    cls(s) { return CLS[s] ?? ''; },
    initials(n) { return String(n || '').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase(); },
    file(id, kind) { return API + '?' + new URLSearchParams({action:'file', id, kind}); },
    age(r) { if (r.status !== 'Pending') return ''; return r.days > 21 ? 'a3' : r.days > 14 ? 'a2' : r.days > 7 ? 'a1' : ''; },
    ageText(r) { return r.days === 0 ? 'Today' : r.days === 1 ? '1 day' : r.days + ' days'; },
    fail(e) { if (e.status === 401) this.$emit('fail', e); return e.message; },
    async loadCounts() { try { this.counts = (await call({action:'counts'})).data; } catch (e) { this.fail(e); } },
    async load() {
      const n = ++this.serial; this.busy = true; this.error = '';
      try { const d = (await call({action:'list', status:this.filter, q:this.q.trim(), sort:this.sort, page:this.page})).data; if (n === this.serial) { this.list = d; this.page = d.page; } }
      catch (e) { if (n === this.serial) this.error = this.fail(e); }
      finally { if (n === this.serial) this.busy = false; }
    },
    setFilter(f) { this.filter = this.filter === f ? '' : f; this.page = 1; this.load(); },
    typed() { clearTimeout(this.timer); this.timer = setTimeout(() => { this.page = 1; this.load(); }, 350); },
    clearQ() { this.q = ''; this.page = 1; this.load(); this.$refs.q && this.$refs.q.focus(); },
    go(p) { this.page = p; this.load(); const el = this.$el && this.$el.querySelector('.idr-wrap'); if (el) el.scrollIntoView({block:'nearest'}); },
    async view(id) {
      this.openBusy = true; this.pw = null; this.error = '';
      try { this.open = (await call({action:'view', id})).data; window.scrollTo({top:0}); this.$nextTick(() => { const h = this.$el.querySelector('.idr-head h1'); if (h) h.focus(); }); }
      catch (e) { this.error = this.fail(e); }
      finally { this.openBusy = false; }
    },
    back() { const id = this.open && this.open.id; this.open = null; this.pw = null; this.$nextTick(() => { const b = this.$el.querySelector('[data-row="' + id + '"] .idr-name'); if (b) b.focus(); }); },
    async showPw() {
      try { this.pw = (await call(null, {action:'password', id:this.open.id}, this.csrf)).data; }
      catch (e) { this.$emit('toast', this.fail(e)); }
    },
    openDlg(kind) { this.dlg = kind; this.dlgErr = ''; this.saving = false; this.next = this.open.status; this.remarks = this.open.remarks || ''; this.confirm = '';
      this.$nextTick(() => { const el = this.$el.querySelector('.modal input, .modal textarea'); if (el) el.focus(); }); },
    closeDlg() { if (!this.saving) this.dlg = ''; },
    async saveStatus() {
      if (!this.canSave) return;
      this.saving = true; this.dlgErr = '';
      try {
        const r = await call(null, {action:'status', id:this.open.id, status:this.next, expect:this.open.status, remarks:this.remarks}, this.csrf);
        const o = r.data; let msg = r.message;
        if (o.hrmis === 'created') msg += ' The HRMIS sign-up account was created.';
        else if (o.hrmis === 'failed') msg += ' The HRMIS sign-up account could not be created; setting On-Process again will retry it.';
        else if (o.hrmis === 'off') msg += ' (HRMIS account step is off on this copy.)';
        if (o.mail === 'sent') msg += ' The employee was emailed.';
        else if (o.mail && o.mail !== 'sent') msg += ' The email was not sent: ' + String(o.mail_error || 'no email address').replace(/\.+$/, '') + '.';
        this.saving = false; this.dlg = '';
        this.$emit('toast', msg);
        await this.view(this.open.id); this.loadCounts(); this.load();
      } catch (e) {
        this.saving = false; this.dlgErr = this.fail(e);
        if (e.status === 409) { this.view(this.open.id); }
      }
    },
    async del() {
      if (this.confirm.trim() !== String(this.open.id) || this.saving) return;
      this.saving = true; this.dlgErr = '';
      try {
        const r = await call(null, {action:'delete', id:this.open.id, confirm:this.confirm.trim()}, this.csrf);
        this.saving = false; this.dlg = ''; this.open = null;
        this.$emit('toast', 'Request #' + r.data.deleted + ' deleted.');
        this.loadCounts(); this.load();
      } catch (e) { this.saving = false; this.dlgErr = this.fail(e); }
    },
    async loadMine() {
      try { this.mine = (await call({action:'mine'})).data; } catch (e) { this.error = this.fail(e); }
    },
    mineText(s) { return MINE_TEXT[s] || ''; },
    filled(o) { return Object.entries(o || {}); },
  },
  template: `
<section class="idr" data-idr>
  <div class="page-head" v-if="!open"><div><div class="page-icon"><og-icon name="idcard"></og-icon></div><h1>{{staff||!ready?'ID Request':'My ID requests'}}</h1>
    <p v-if="staff">Employee ID requests sent through id.romblon.com.ph. Check each one, move it along, and the employee is told when the ID is ready.</p>
    <p v-else-if="ready">Your requests for a Provincial Government ID and where they are.</p></div>
    <div class="page-actions" v-if="ready&&!staff"><a class="btn primary" href="https://id.romblon.com.ph/" target="_blank" rel="noopener"><og-icon name="plus"></og-icon>Request an ID</a></div>
  </div>

  <div class="callout warn" v-if="error&&!open"><og-icon name="alert"></og-icon><div>{{error}} <button class="link" @click="staff?load():loadMine()">Try again</button></div></div>
  <p class="small muted" v-if="!ready">Loading...</p>

  <!-- ===================== STAFF: dashboard + list ===================== -->
  <template v-if="staff&&!open">
    <div class="kpis" v-if="counts" role="group" aria-label="Requests by status">
      <button type="button" class="kpi" v-for="x in statuses" :key="x.s" :class="{on:filter===x.s}" :aria-pressed="filter===x.s?'true':'false'" @click="setFilter(x.s)">
        <div class="kpi-label">{{x.s}}</div><div class="kpi-value">{{(counts.by[x.s]||0).toLocaleString()}}</div>
        <div class="kpi-note" v-if="x.s==='Pending'&&(counts.urgent||counts.critical)" :class="counts.critical?'bad':'warn'">{{counts.urgent+counts.critical}} waiting over 14 days</div>
        <div class="kpi-note" v-else-if="x.s==='Pending'">{{counts.week}} new this week</div>
        <div class="kpi-note idr-blank-note" v-else>&nbsp;</div>
      </button>
    </div>

    <div class="idr-bar">
      <form class="idr-search" role="search" @submit.prevent="page=1;load()">
        <og-icon name="search"></og-icon>
        <label class="sr-only" for="idr-q">Search requests</label>
        <input id="idr-q" ref="q" type="search" v-model="q" @input="typed" placeholder="Name, email, office, employee or request no." autocomplete="off" maxlength="100">
        <button type="button" v-if="q" @click="clearQ" aria-label="Clear the search">Clear</button>
      </form>
      <button type="button" class="btn sm" :class="{tonal:filter==='overdue'}" @click="setFilter('overdue')" :aria-pressed="filter==='overdue'?'true':'false'" title="Pending for more than 14 days">Overdue</button>
      <span class="idr-sp"></span>
      <label class="sr-only" for="idr-sort">Order</label>
      <select id="idr-sort" v-model="sort" @change="page=1;load()"><option value="newest">Newest first</option><option value="oldest">Oldest first</option></select>
    </div>
    <p class="idr-filter" v-if="filter||q.trim()">
      Showing <b>{{list?list.total.toLocaleString():'...'}}</b> {{filter?'"'+filterLabel+'"':''}} {{q.trim()?'matching "'+q.trim()+'"':''}}
      <button type="button" class="btn text sm" @click="filter='';q='';page=1;load()">Show all</button></p>

    <div class="idr-wrap" aria-live="polite" :aria-busy="busy?'true':'false'">
      <table class="idr-t" v-if="rows.length">
        <thead><tr><th>No.</th><th>Employee</th><th>Office and position</th><th>Type</th><th>Status</th><th>Waiting</th><th>Sent</th></tr></thead>
        <tbody><tr v-for="r in rows" :key="r.id" :data-row="r.id" @click="view(r.id)">
          <td class="idr-no">#{{r.id}}</td>
          <td><div class="idr-who"><img v-if="r.photo" :src="file(r.id,'photo')" alt="" loading="lazy"><span v-else class="idr-ph">{{initials(r.name)}}</span>
            <div><button type="button" class="idr-name" @click.stop="view(r.id)">{{r.name}}</button><span class="idr-sub">{{r.email}}</span></div></div></td>
          <td>{{r.office||r.department}}<span class="idr-sub">{{r.position}}</span></td>
          <td class="idr-c-type">{{r.type}}</td>
          <td class="idr-c-st"><span class="tag" :class="cls(r.status)">{{r.status}}</span></td>
          <td class="idr-age" :class="age(r)"><template v-if="r.status==='Pending'">{{ageText(r)}}</template><span v-else class="idr-sub">-</span></td>
          <td class="idr-date idr-c-date">{{day(r.created)}}</td>
        </tr></tbody>
      </table>
      <div class="idr-empty" v-else-if="list&&!busy"><h3>No requests here</h3><p v-if="filter||q.trim()">Nothing matches. Clear the search or choose another status.</p><p v-else>New requests from id.romblon.com.ph appear here.</p></div>
      <div class="idr-empty" v-else-if="busy">Loading requests...</div>
    </div>
    <div class="idr-pager" v-if="list&&list.pages>1">
      <button type="button" class="btn sm" :disabled="page<=1||busy" @click="go(page-1)">Previous</button>
      <span>Page {{page}} of {{list.pages}} \u00b7 {{list.total.toLocaleString()}} requests</span>
      <button type="button" class="btn sm" :disabled="page>=list.pages||busy" @click="go(page+1)">Next</button>
    </div>
  </template>

  <!-- ===================== STAFF: one request ===================== -->
  <template v-if="staff&&open">
    <button type="button" class="btn text sm idr-back" @click="back"><og-icon name="left"></og-icon>All requests</button>
    <div class="idr-head">
      <div><h1 tabindex="-1">{{open.name}}</h1>
        <div class="idr-meta">Request #{{open.id}} \u00b7 sent {{dayTime(open.created)}}<template v-if="open.updated&&open.updated!==open.created"> \u00b7 updated {{dayTime(open.updated)}}</template></div>
        <div style="margin-top:8px"><span class="tag" :class="cls(open.status)">{{open.status}}</span>
          <span class="idr-sub" style="display:inline;margin-left:8px" v-if="open.status==='Pending'">waiting {{ageText(open)}}</span></div></div>
      <div class="idr-acts">
        <button type="button" class="btn primary" @click="openDlg('status')">Change status</button>
        <button type="button" class="btn danger" @click="openDlg('delete')">Delete</button>
      </div>
    </div>
    <div class="idr-remark" v-if="open.remarks"><b>Remarks</b>{{open.remarks}}</div>

    <div class="idr-grid">
      <div>
        <div class="idr-card"><h2>Photo</h2><img v-if="open.files.photo" class="idr-photo" :src="file(open.id,'photo')" :alt="'Photo of '+open.name"><div v-else class="idr-none">No photo</div>
          <div class="idr-big"><b>{{open.big.text}}</b><span>Name on the big ID ({{open.big.options.join(', ')}})</span></div></div>
        <div class="idr-card"><h2>Signature</h2><img v-if="open.files.signature" class="idr-sig" :src="file(open.id,'signature')" :alt="'Signature of '+open.name"><div v-else class="idr-none">No signature</div></div>
        <div class="idr-card"><h2>Contract</h2><a v-if="open.files.contract" class="btn sm" :href="file(open.id,'contract')" target="_blank" rel="noopener"><og-icon name="file"></og-icon>Open the contract</a><div v-else class="idr-none">No contract uploaded</div></div>
      </div>
      <div>
        <div class="idr-card"><h2>Personal details</h2>
          <dl class="idr-dl"><template v-for="[k,v] in filled(open.personal)" :key="k"><dt>{{k}}</dt><dd :class="{'idr-blank':!v}">{{v||'Not given'}}</dd></template></dl></div>
        <div class="idr-two">
          <div class="idr-card"><h2>Contact</h2><dl class="idr-dl"><template v-for="[k,v] in filled(open.contact)" :key="k"><dt>{{k}}</dt><dd :class="{'idr-blank':!v}">{{v||'Not given'}}</dd></template></dl></div>
          <div class="idr-card"><h2>Work</h2><dl class="idr-dl"><template v-for="[k,v] in filled(open.work)" :key="k"><dt>{{k}}</dt><dd :class="{'idr-blank':!v}">{{v||'Not given'}}</dd></template></dl></div>
          <div class="idr-card"><h2>Government numbers</h2><dl class="idr-dl"><template v-for="[k,v] in filled(open.gov)" :key="k"><dt>{{k}}</dt><dd :class="{'idr-blank':!v}">{{v||'Not given'}}</dd></template></dl></div>
          <div class="idr-card"><h2>In case of emergency</h2><dl class="idr-dl"><template v-for="[k,v] in filled(open.emergency)" :key="k"><dt>{{k}}</dt><dd :class="{'idr-blank':!v}">{{v||'Not given'}}</dd></template></dl></div>
        </div>
        <div class="idr-card"><h2>HRMIS account</h2>
          <dl class="idr-dl" v-if="open.hrmis.username||open.hrmis.created">
            <dt>Username</dt><dd>{{open.hrmis.username||'Not recorded'}}</dd>
            <dt>Account status</dt><dd>{{open.hrmis.status||'Not recorded'}}</dd>
            <template v-if="open.hrmis.password"><dt>First password</dt><dd><span class="idr-pw" v-if="pw">{{pw.password}}</span><button v-else type="button" class="btn text sm" @click="showPw">Show password</button>
              <span class="idr-sub" v-if="!pw">Each look is recorded in the activity log.</span></dd></template>
          </dl>
          <p class="small muted" v-else style="margin:0">No HRMIS account yet. Setting the status to On-Process creates the sign-up account (inactive until HR approves it).</p>
        </div>
        <p class="small faint" v-if="open.sent_from">Sent from {{open.sent_from}}.</p>
      </div>
    </div>

    <div class="modal-backdrop" v-if="dlg==='status'" @mousedown.self="closeDlg" @keydown.esc.prevent.stop="closeDlg">
      <div class="modal" role="dialog" aria-modal="true" aria-labelledby="idr-st-title">
        <div class="modal-head"><div><h2 id="idr-st-title">Change status</h2><div class="sub">Request #{{open.id}} \u00b7 {{open.name}}</div></div><button type="button" class="btn icon ghost" @click="closeDlg" aria-label="Close"><og-icon name="close"></og-icon></button></div>
        <div class="modal-body">
          <div class="idr-opts" role="radiogroup" aria-label="New status">
            <label class="idr-opt" v-for="x in statuses" :key="x.s" :class="{on:next===x.s}">
              <input type="radio" name="idr-next" :value="x.s" v-model="next">
              <span><b>{{x.s}}<template v-if="x.s===open.status"> (now)</template></b><small>{{x.s==='On-Process'&&open.hrmis.created?'Being made. The HRMIS account already exists.':x.what}}</small></span>
            </label>
          </div>
          <div class="idr-f"><label for="idr-rm">Remarks{{next==='Rejected'?' (required)':''}}</label>
            <textarea id="idr-rm" v-model="remarks" maxlength="1000" :placeholder="next==='Rejected'?'Why the request was not accepted':'Optional note'"></textarea>
            <div class="hint">{{next==='Rejected'?'The employee sees this reason.':'Up to 1,000 characters.'}}</div></div>
          <p class="idr-err" v-if="dlgErr" role="alert">{{dlgErr}}</p>
        </div>
        <div class="modal-foot"><button type="button" class="btn" @click="closeDlg" :disabled="saving">Cancel</button>
          <button type="button" class="btn primary" @click="saveStatus" :disabled="!canSave">{{saving?'Saving...':next&&next!==open.status?'Set to '+next:retryHrmis&&remarks.trim()===(open.remarks||'')?'Create the HRMIS account':'Save remarks'}}</button></div>
      </div>
    </div>

    <div class="modal-backdrop" v-if="dlg==='delete'" @mousedown.self="closeDlg" @keydown.esc.prevent.stop="closeDlg">
      <div class="modal" role="alertdialog" aria-modal="true" aria-labelledby="idr-del-title" aria-describedby="idr-del-desc">
        <div class="modal-head"><div><h2 id="idr-del-title">Delete request #{{open.id}}?</h2></div><button type="button" class="btn icon ghost" @click="closeDlg" aria-label="Close"><og-icon name="close"></og-icon></button></div>
        <div class="modal-body">
          <p id="idr-del-desc" style="margin-top:0">This removes {{open.name}}'s request, photo, signature and contract for good. It cannot be undone. An HRMIS account already made for it stays in HRMIS.</p>
          <div class="idr-f"><label for="idr-cf">Type {{open.id}} to confirm</label><input id="idr-cf" v-model="confirm" inputmode="numeric" autocomplete="off" @keydown.enter.prevent="del"></div>
          <p class="idr-err" v-if="dlgErr" role="alert">{{dlgErr}}</p>
        </div>
        <div class="modal-foot"><button type="button" class="btn" @click="closeDlg" :disabled="saving">Cancel</button>
          <button type="button" class="btn danger" @click="del" :disabled="confirm.trim()!==String(open.id)||saving">{{saving?'Deleting...':'Delete request'}}</button></div>
      </div>
    </div>
  </template>

  <!-- ===================== EVERYONE ELSE: my requests ===================== -->
  <template v-if="ready&&!staff&&mine">
    <div class="idr-mine" v-if="mine.rows.length">
      <div class="idr-card" v-for="r in mine.rows" :key="r.id">
        <div class="idr-mine-top"><b>Request #{{r.id}}</b><span class="tag" :class="cls(r.status)">{{r.status}}</span><span class="idr-sub">sent {{day(r.created)}}</span></div>
        <p>{{mineText(r.status)}}</p>
        <div class="idr-remark" v-if="r.remarks" style="margin:10px 0 0"><b>{{r.status==='Rejected'?'Reason':'Note from the IT Office'}}</b>{{r.remarks}}</div>
        <p class="idr-sub" v-if="r.position||r.department" style="margin-top:8px">{{[r.position,r.department].filter(Boolean).join(', ')}}</p>
      </div>
    </div>
    <div class="idr-card idr-empty" v-else style="max-width:760px"><h3>No ID requests found for you</h3>
      <p>Requests are matched to your HRMIS account or the email address in HRMIS. To request an ID, use the button above.</p></div>
  </template>
</section>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-idreq', component));
})();
