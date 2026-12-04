'use strict';
/*
 * DMTS Insights (v3.29) — desktop view 'dm-insights' (component <og-dmts-insights>) and the embeddable
 * <og-dm-journey :code="trackingNo"> (a document's hops, time per office and the expected remaining path).
 * Server: dmts/insights.php (read-only). Amounts/payees are filtered server-side by the same privacy rule as search.
 */
(() => {
const API = 'dmts/insights.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const pad = n => String(n).padStart(2, '0');
const toDate = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T]?(\d{2})?:?(\d{2})?/); return m ? new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0)) : null; };
const stamp = v => { const d = toDate(v); if (!d) return '—'; const h = d.getHours(); return MON[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() + ' · ' + (h % 12 || 12) + ':' + pad(d.getMinutes()) + (h < 12 ? ' AM' : ' PM'); };
const short = v => { const d = toDate(v); return d ? MON[d.getMonth()] + ' ' + d.getDate() : '—'; };
const peso = v => v === null || v === undefined ? '—' : '₱' + Number(v).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
const pesoShort = v => { v = Number(v || 0); return v >= 1e6 ? '₱' + (v / 1e6).toFixed(v >= 1e7 ? 1 : 2) + 'M' : v >= 1e3 ? '₱' + Math.round(v / 1e3).toLocaleString('en-PH') + 'K' : peso(v); };
const days = d => d === null || d === undefined ? '—' : d < 1 ? Math.max(1, Math.round(d * 24)) + ' h' : (Math.round(d * 10) / 10) + ' d';

async function get(action, params = {}){
  const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), 90000);
  try {
    const res = await fetch(API + '?' + new URLSearchParams({action, ...params}), {credentials:'same-origin', headers:{Accept:'application/json'}, signal:ctl.signal});
    if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG and try again.');
    const json = await res.json();
    if (!res.ok || !json.success) { const e = Error(json.error || json.message || 'Request failed.'); e.status = res.status; throw e; }
    return json.data;
  } catch (e) { if (e.name === 'AbortError') throw Error('DMTS took too long to answer. Try a shorter period.'); throw e; } finally { clearTimeout(timer); }
}
function openDoc(vm, code){ try { sessionStorage.setItem('og-open-doc', code); } catch (e) {} vm.$emit('go', 'dm-track'); }

/* ======================================================================= <og-dm-journey :code> */
const journey = {
  props: {code:String, compact:Boolean},
  data(){ return {j:null, busy:false, error:''}; },
  watch: {code:{immediate:true, handler(){ this.load(); }}},
  computed: {
    maxMin(){ return Math.max(1, ...((this.j && this.j.hops) || []).map(h => h.minutes)); },
  },
  methods: {
    days, short, stamp,
    async load(){ this.j = null; this.error = ''; if (!this.code) return; this.busy = true;
      try { this.j = await get('journey', {code:this.code}); } catch (e) { this.error = e.message; } finally { this.busy = false; } },
    w(h){ return Math.max(6, Math.round(100 * Math.sqrt(h.minutes / this.maxMin))) + '%'; },
  },
  template: `<div class="dmi-journey" :class="{compact}">
    <div v-if="busy" class="small muted">Drawing the route…</div>
    <div v-else-if="error" class="small muted">{{error}}</div>
    <template v-else-if="j">
      <div class="dmi-j-head"><strong>{{j.text || (j.done ? 'Completed' : j.current ? 'At ' + j.current : j.inTransitTo ? 'In transit to ' + j.inTransitTo : j.status)}}</strong>
        <span class="small muted">{{j.hops.length}} office{{j.hops.length===1?'':'s'}} · {{days(j.totalDays)}} held in total</span></div>
      <ol class="dmi-hops">
        <template v-for="(h,i) in j.hops" :key="i">
          <li v-if="h.transitMinutes" class="dmi-transit" :title="'In transit ' + days(h.transitMinutes/1440)">→ {{days(h.transitMinutes/1440)}}</li>
          <li class="dmi-hop" :class="{open:h.open, late:h.open&&j.usual&&j.usual.late}" :title="h.office + ': received ' + stamp(h.in) + (h.holder ? ' by ' + h.holder : '') + (h.out ? ', released ' + stamp(h.out) + (h.releaser ? ' by ' + h.releaser : '') : ' — still there')">
            <span class="dmi-hop-office">{{h.office}}</span><span class="dmi-hop-bar"><span :style="{width:w(h)}"></span></span>
            <span class="dmi-hop-time">{{days(h.days)}}<template v-if="h.open"> so far</template></span>
            <span class="dmi-hop-who small muted" v-if="!compact&&h.holder">{{h.holder}}<template v-if="h.releaser&&h.releaser!==h.holder"> · released by {{h.releaser}}</template></span>
          </li>
        </template>
        <li v-if="j.inTransitTo" class="dmi-transit now">→ on the way to {{j.inTransitTo}}</li>
        <template v-if="j.position&&!j.done"><li v-for="(o,i) in j.position.remaining" :key="'x'+i" class="dmi-hop expected" title="Usual next office"><span class="dmi-hop-office">{{o}}</span><span class="dmi-hop-time small">expected</span></li></template>
      </ol>
      <p class="small muted" v-if="j.usual">Usual time at {{j.current}} for a {{j.type}}: {{days(j.usual.days)}}<template v-if="j.usual.basis==='type'"> (any office)</template>.<strong v-if="j.usual.late"> This one is taking longer than usual.</strong></p>
      <p class="small muted" v-if="j.expected">Usual path from {{j.expected.samples}} completed {{j.type}} documents (last 180 days; {{Math.round(j.expected.share*100)}}% followed it): {{j.expected.path.join(' → ')}}</p>
      <p class="small muted" v-else-if="!compact">No usual path yet — fewer than 5 completed {{j.type}} documents in the last 180 days.</p>
    </template>
  </div>`,
};

/* ======================================================================= <og-dmts-insights> */
const component = {
  props: {view:String, dm:Object, csrf:String},
  emits: ['go', 'toast', 'fail'],
  data(){ return {me:null, tab:'board', office:'', period:90, busy:false, error:'', data:null, open:{}, drill:null,
    payee:{q:'', exact:false, period:365}, code:'', codeShown:'', week:'', personSort:'medianDays'}; },
  computed: {
    tabs(){ return (this.me && this.me.tabs) || {}; },
    periodTabs(){ return ['board','persons','bounced','money','workload'].includes(this.tab); },
    officeTabs(){ return !['payee','journey','digest'].includes(this.tab); },
    persons(){ const r = ((this.data && this.data.rows) || []).slice(); const k = this.personSort; return r.sort((a, b) => (b[k] || 0) - (a[k] || 0)); },
    weeks(){ const out = []; const d = new Date(); d.setDate(d.getDate() - ((d.getDay() + 6) % 7) - 7);
      for (let i = 0; i < 8; i++) { const x = new Date(d); x.setDate(d.getDate() - 7 * i); out.push({key:isoWeek(x), label:'Week of ' + MON[x.getMonth()] + ' ' + x.getDate()}); } return out; },
  },
  watch: {
    view:{ immediate:true, handler(v){ if (v === 'dm-insights') this.start(); } },
  },
  methods: {
    stamp, short, peso, pesoShort, days,
    async start(){
      let want = ''; try { want = sessionStorage.getItem('og-insights-tab') || ''; sessionStorage.removeItem('og-insights-tab'); } catch (e) {}
      try { const c = sessionStorage.getItem('og-journey-code'); if (c) { sessionStorage.removeItem('og-journey-code'); this.code = this.codeShown = c; want = 'journey'; } } catch (e) {}
      if (!this.me) { try { this.me = await get('init', {office:this.office}); } catch (e) { this.error = e.message; return; } }
      if (want && this.tabs[want]) this.tab = want;
      if (!this.tabs[this.tab]) this.tab = Object.keys(this.tabs)[0];
      this.load();
    },
    setTab(k){ this.tab = k; this.drill = null; this.open = {}; this.load(); },
    async refreshScope(){ try { this.me = await get('init', {office:this.office}); } catch (e) { this.error = e.message; } this.drill = null; this.load(); },
    async load(){
      this.data = null; this.error = ''; this.drill = null;
      if (this.tab === 'payee' || this.tab === 'journey') return;
      this.busy = true;
      try {
        const p = {office:this.office, period:this.period};
        this.data = await get(this.tab === 'board' ? 'board' : this.tab, this.tab === 'digest' ? (this.week ? {week:this.week} : {}) : p);
      } catch (e) { this.error = e.message; } finally { this.busy = false; }
    },
    async showDrill(title, action, params){
      this.drill = {title, rows:[], busy:true, error:'', action};
      try { const d = await get(action, {office:this.office, period:this.period, ...params}); this.drill.rows = d.rows; this.drill.limit = d.limit; }
      catch (e) { this.drill.error = e.message; } finally { this.drill.busy = false; this.$nextTick(() => { const el = this.$refs.drill; if (el && el.scrollIntoView) el.scrollIntoView({behavior:'smooth', block:'start'}); }); }
    },
    async searchPayee(name){
      if (name) { this.payee.q = name; this.payee.exact = true; }
      if ((this.payee.q || '').trim().length < 2) { this.error = 'Type at least 2 letters of the payee.'; return; }
      this.busy = true; this.error = ''; this.data = null;
      try { this.data = await get('payee', {q:this.payee.q, exact:this.payee.exact ? 1 : 0, period:this.payee.period}); } catch (e) { this.error = e.message; } finally { this.busy = false; }
    },
    showJourney(){ this.codeShown = (this.code || '').trim(); },
    openDoc(code){ openDoc(this, code); },
    goExpected(){ try { sessionStorage.setItem('og-dm-tab', 'expected'); } catch (e) {} this.$emit('go', 'dm-queue-incoming'); },
    print(){ window.print(); },
    stateLabel(s){ return {office:'At', transit:'In transit to', floating:''}[s] || ''; },
  },
  template: `<section class="dmi" v-if="view==='dm-insights'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="board"></og-icon></div><h1>Insights</h1>
      <p>Where documents wait, for how long, and why — from the DMTS route. {{me ? 'Documents of: ' + me.officeLabel + '.' : ''}} Heavy figures refresh every 10 minutes.</p></div>
      <div class="page-actions" v-if="tab==='digest'&&data"><button class="btn" @click="print"><og-icon name="printer" class="sm"></og-icon>Print</button></div></div>
    <div class="callout" v-if="me&&me.expected&&me.expected.incoming" ><og-icon name="inbox"></og-icon><div class="small"><strong>{{me.expected.incoming}} document{{me.expected.incoming===1?'':'s'}} on the way to your office</strong><template v-if="me.expected.sentToday"> ({{me.expected.sentToday}} sent today)</template>. <button class="link" @click="goExpected">Open the expected list</button></div></div>
    <div class="db-bar dmi-noprint">
      <div class="db-tabs" role="tablist"><button class="db-tab" v-for="(label,k) in tabs" :key="k" :class="{on:tab===k}" @click="setTab(k)">{{label}}</button></div>
      <div class="db-tools">
        <select v-if="me&&me.admin&&officeTabs" v-model="office" @change="refreshScope" aria-label="Office"><option value="">{{me.hasDmts ? 'My office' : 'All offices'}}</option><option value="*">All offices</option><option v-for="o in me.offices" :key="o.office" :value="o.office">{{o.office}}</option></select>
        <select v-if="periodTabs" v-model.number="period" @change="load" aria-label="Period"><option v-for="p in (me?me.periods:[30,90,180,365])" :key="p" :value="p">Last {{p}} days</option></select>
        <select v-if="tab==='digest'" v-model="week" @change="load" aria-label="Week"><option value="">Last week</option><option v-for="w in weeks.slice(1)" :key="w.key" :value="w.key">{{w.label}}</option></select>
      </div>
    </div>
    <div class="callout warn" v-if="error"><og-icon name="alert"></og-icon><div class="small">{{error}}</div></div>
    <div v-if="busy" class="empty">Computing… a long period can take a few seconds.</div>

    <!-- 1. turnaround -->
    <template v-else-if="tab==='board'&&data">
      <p class="small muted">{{data.note}}<template v-if="data.computedAt"> · as of {{stamp(data.computedAt)}}</template></p>
      <div class="table-wrap"><table class="db"><thead><tr><th>Office</th><th class="right">Holds</th><th class="right" title="The middle hold — shown first">Median</th><th class="right">Average</th><th class="right">Longest</th><th class="right">Still there</th></tr></thead>
        <tbody><template v-for="r in data.rows" :key="r.office">
          <tr @click="open[r.office]=!open[r.office]" :class="{on:open[r.office]}"><td><strong>{{r.office}}</strong> <span class="small muted">{{r.types.length}} type{{r.types.length===1?'':'s'}} ▾</span></td>
            <td class="right num"><button class="link" @click.stop="showDrill(r.office + ' — all documents','holds',{at:r.office})">{{r.holds}}</button></td><td class="right num"><strong>{{days(r.medianDays)}}</strong></td><td class="right num">{{days(r.avgDays)}}</td><td class="right num">{{days(r.maxDays)}}</td><td class="right num">{{r.open||''}}</td></tr>
          <tr v-if="open[r.office]" v-for="t in r.types" :key="r.office+t.type" class="dmi-sub" @click="showDrill(r.office + ' — ' + t.type,'holds',{at:r.office,type:t.type})">
            <td>{{t.type}}</td><td class="right num">{{t.holds}}</td><td class="right num"><strong>{{days(t.medianDays)}}</strong></td><td class="right num">{{days(t.avgDays)}}</td><td class="right num">{{days(t.maxDays)}}</td><td class="right num">{{t.open||''}}</td></tr>
        </template></tbody></table></div>
      <p class="empty" v-if="!data.rows.length">No documents moved in this period.</p>
    </template>

    <!-- 1b. by person -->
    <template v-else-if="tab==='persons'&&data">
      <p class="small muted">{{data.note}}</p>
      <div class="table-wrap"><table class="db"><thead><tr><th>Person (received it)</th><th>Office</th><th class="right"><button class="link" @click="personSort='docs'">Documents</button></th>
        <th class="right"><button class="link" @click="personSort='medianDays'">Median hold</button></th><th class="right"><button class="link" @click="personSort='avgDays'">Average hold</button></th><th class="right"><button class="link" @click="personSort='maxDays'">Longest</button></th><th class="right">Holding now</th></tr></thead>
        <tbody><tr v-for="r in persons" :key="r.id+r.office" @click="showDrill(r.name + ' (' + r.office + ')','holds',{holder:r.id, at:r.office})">
          <td><strong>{{r.name}}</strong></td><td>{{r.office}}</td><td class="right num">{{r.docs}}</td><td class="right num"><strong>{{days(r.medianDays)}}</strong></td><td class="right num">{{days(r.avgDays)}}</td><td class="right num">{{days(r.maxDays)}}</td><td class="right num">{{r.open||''}}</td></tr></tbody></table></div>
      <p class="empty" v-if="!data.rows.length">No one held these documents in this period.</p>
    </template>

    <!-- 2. longer than usual -->
    <template v-else-if="tab==='unusual'&&data">
      <p class="small muted">{{data.note}}</p>
      <div class="dmi-cards">
        <div class="card dmi-card" v-for="r in data.rows" :key="r.code" @click="openDoc(r.code)">
          <div class="dmi-card-top"><span class="track-code">{{r.code}}</span><span class="tag warn">{{r.times}}× usual</span></div>
          <div class="dmi-sentence">{{r.sentence}}</div>
          <div class="small muted">{{r.type}} · at {{r.office}} since {{stamp(r.since)}}<template v-if="r.holder"> · received by {{r.holder}}</template><template v-if="r.amount"> · {{peso(r.amount)}}</template></div>
        </div>
      </div>
      <p class="empty" v-if="!data.rows.length">Nothing is taking longer than usual right now.</p>
    </template>

    <!-- 3. bounced -->
    <template v-else-if="tab==='bounced'&&data">
      <p class="small muted">{{data.note}}</p>
      <div class="dmi-chips" v-if="data.types.length"><span class="chip" v-for="t in data.types" :key="t.type"><strong>{{t.type}}</strong>&nbsp;{{t.docs}} doc{{t.docs===1?'':'s'}}, {{t.returns}} return{{t.returns===1?'':'s'}}<template v-if="t.from.length"> · mostly from {{t.from.map(f=>f.office).join(', ')}}</template></span></div>
      <div class="card dmi-bounce" v-for="r in data.rows" :key="r.code+r.office">
        <div class="dmi-card-top"><button class="link track-code" @click="openDoc(r.code)">{{r.code}}</button><span>{{r.type}}</span><span class="tag warn">received {{r.receipts}}× by {{r.office}}</span><span class="small muted">now: {{r.now}}</span><span class="small" v-if="r.amount">{{peso(r.amount)}}</span></div>
        <ol class="dmi-returns"><li v-for="(x,i) in r.returns" :key="i"><strong>Returned {{stamp(x.at)}}</strong><template v-if="x.from"> from {{x.from}}<template v-if="x.sentBy"> (sent by {{x.sentBy}})</template></template><template v-if="x.by">, received by {{x.by}}</template>
          <ul v-if="x.remarks.length"><li v-for="(m,k) in x.remarks" :key="k" class="small">“{{m.text}}” — {{m.by || m.office}}, {{short(m.at)}}</li></ul><div v-else class="small muted">No remarks written.</div></li></ol>
      </div>
      <p class="empty" v-if="!data.rows.length">No document came back to this office more than once in this period.</p>
    </template>

    <!-- 4. payee -->
    <template v-else-if="tab==='payee'">
      <form class="dmi-search" @submit.prevent="payee.exact=false;searchPayee()"><input type="search" v-model="payee.q" placeholder="Payee — supplier, municipality, employee…" aria-label="Payee">
        <select v-model.number="payee.period" aria-label="Period"><option v-for="p in [90,180,365]" :key="p" :value="p">Last {{p}} days</option></select><button class="btn primary">Search</button></form>
      <template v-if="data">
        <p class="small muted">{{data.note}} Up to {{data.limit}} documents.</p>
        <div class="dmi-chips" v-if="data.payees.length>1"><button class="chip" v-for="p in data.payees" :key="p.name" :class="{on:data.exact&&data.q===p.name}" @click="searchPayee(p.name)">{{p.name}} ({{p.docs}})</button></div>
        <div class="kpis"><div class="kpi"><div class="kpi-label">Documents</div><div class="kpi-value">{{data.totals.docs}}</div></div>
          <div class="kpi"><div class="kpi-label">Total amount</div><div class="kpi-value">{{pesoShort(data.totals.amount)}}</div><div class="kpi-note">{{peso(data.totals.amount)}}</div></div>
          <div class="kpi"><div class="kpi-label">Still in process</div><div class="kpi-value">{{pesoShort(data.totals.open)}}</div><div class="kpi-note">{{peso(data.totals.open)}}</div></div>
          <div class="kpi"><div class="kpi-label">Completed</div><div class="kpi-value">{{pesoShort(data.totals.done)}}</div><div class="kpi-note">{{peso(data.totals.done)}}</div></div></div>
        <div class="table-wrap"><table class="db"><thead><tr><th>Tracking no.</th><th>Type</th><th>Payee</th><th class="right">Amount</th><th>Where / status</th><th>Created</th></tr></thead>
          <tbody><tr v-for="r in data.rows" :key="r.code" @click="openDoc(r.code)"><td><span class="track-code">{{r.code}}</span></td><td>{{r.type}}<div class="small muted ellipsis">{{r.purpose}}</div></td><td>{{r.payee}}</td><td class="right num">{{peso(r.amount)}}</td><td>{{r.where}}</td><td>{{short(r.createdAt)}}</td></tr></tbody></table></div>
        <p class="empty" v-if="!data.rows.length">No documents for this payee that your office may see.</p>
      </template>
    </template>

    <!-- 5. money in process -->
    <template v-else-if="tab==='money'&&data">
      <p class="small muted">{{data.note}}</p>
      <div class="kpis"><div class="kpi"><div class="kpi-label">Waiting in documents</div><div class="kpi-value">{{pesoShort(data.total)}}</div><div class="kpi-note">{{peso(data.total)}}</div></div><div class="kpi"><div class="kpi-label">Documents</div><div class="kpi-value">{{data.docs}}</div></div></div>
      <div class="table-wrap"><table class="db"><thead><tr><th>Where</th><th class="right">Documents</th><th class="right">Amount</th><th>By type</th></tr></thead>
        <tbody><tr v-for="r in data.rows" :key="r.state+r.loc" @click="showDrill((stateLabel(r.state) + ' ' + r.loc).trim(),'money_list',{state:r.state, loc:r.loc})">
          <td><span class="small muted">{{stateLabel(r.state)}}</span> <strong>{{r.loc}}</strong></td><td class="right num">{{r.docs}}</td><td class="right num">{{peso(r.amount)}}</td>
          <td><button class="chip" v-for="t in r.types.slice(0,4)" :key="t.type" @click.stop="showDrill((stateLabel(r.state) + ' ' + r.loc).trim() + ' — ' + t.type,'money_list',{state:r.state, loc:r.loc, type:t.type})">{{t.type}} {{pesoShort(t.amount)}}</button></td></tr></tbody></table></div>
      <p class="empty" v-if="!data.rows.length">No money waiting in open documents.</p>
    </template>

    <!-- 6. journey -->
    <template v-else-if="tab==='journey'">
      <form class="dmi-search" @submit.prevent="showJourney"><input type="search" v-model="code" placeholder="Tracking no." aria-label="Tracking number"><button class="btn primary">Show the journey</button></form>
      <div class="card" v-if="codeShown"><og-dm-journey :code="codeShown"></og-dm-journey></div>
    </template>

    <!-- 8. weekly digest (printable) -->
    <template v-else-if="tab==='digest'&&data">
      <div class="dmi-digest">
        <h2 class="dmi-print-only">Weekly document digest</h2>
        <p class="small muted">Week {{data.week}}: {{short(data.from)}} – {{short(data.to)}} · prepared {{stamp(data.computedAt)}}</p>
        <div class="card" v-for="o in data.offices" :key="o.office">
          <div class="section-head"><h2>{{o.name}} ({{o.office}})</h2></div>
          <div class="kpis"><div class="kpi"><div class="kpi-label">Received last week</div><div class="kpi-value">{{o.received}}</div></div><div class="kpi"><div class="kpi-label">Released last week</div><div class="kpi-value">{{o.released}}</div></div>
            <div class="kpi"><div class="kpi-label">Pending now</div><div class="kpi-value">{{o.pending}}</div><div class="kpi-note" v-if="o.expected&&o.expected.incoming">{{o.expected.incoming}} on the way</div></div>
            <div class="kpi"><div class="kpi-label">Amount waiting</div><div class="kpi-value">{{pesoShort(o.amountWaiting)}}</div><div class="kpi-note">{{peso(o.amountWaiting)}}</div></div></div>
          <div class="dmi-two">
            <div><h3>Oldest in the office</h3><table class="db"><tbody><tr v-for="r in o.oldest" :key="r.code" @click="openDoc(r.code)"><td><span class="track-code">{{r.code}}</span><div class="small muted">{{r.type}}</div></td><td class="right num">{{days(r.days)}}</td></tr></tbody></table><p class="empty left" v-if="!o.oldest.length">Nothing pending.</p></div>
            <div><h3>Biggest amounts waiting</h3><table class="db"><tbody><tr v-for="r in o.biggest" :key="r.code" @click="openDoc(r.code)"><td><span class="track-code">{{r.code}}</span><div class="small muted">{{r.type}}<template v-if="r.payee"> · {{r.payee}}</template></div></td><td class="right num">{{peso(r.amount)}}</td></tr></tbody></table><p class="empty left" v-if="!o.biggest.length">No amounts waiting.</p></div>
          </div>
        </div>
      </div>
    </template>

    <!-- 9. staff workload -->
    <template v-else-if="tab==='workload'&&data">
      <p class="small muted">{{data.note}} Visible to office heads only.</p>
      <div class="table-wrap"><table class="db"><thead><tr><th>Staff</th><th class="right">Received</th><th class="right">Released</th><th class="right">Average handling</th><th class="right">Longest</th><th class="right">Holding now</th></tr></thead>
        <tbody><tr v-for="r in data.rows" :key="r.id" @click="showDrill(r.name,'holds',{holder:r.id})"><td><strong>{{r.name}}</strong></td><td class="right num">{{r.received}}</td><td class="right num">{{r.released}}</td>
          <td class="right num">{{r.avgHours===null?'—':days(r.avgHours/24)}}</td><td class="right num">{{days(r.maxDays)}}</td><td class="right num">{{r.holding||''}}</td></tr></tbody></table></div>
      <p class="empty" v-if="!data.rows.length">No receipts or releases in this period.</p>
    </template>

    <!-- the documents behind a number -->
    <div class="card dmi-drill" v-if="drill" ref="drill">
      <div class="section-head"><h2>{{drill.title}}</h2><button class="btn icon ghost" @click="drill=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div v-if="drill.busy" class="empty">Loading…</div><div class="callout warn" v-else-if="drill.error"><og-icon name="alert"></og-icon><div class="small">{{drill.error}}</div></div>
      <div class="table-wrap" v-else-if="drill.action==='holds'"><table class="db"><thead><tr><th>Tracking no.</th><th>Type</th><th>Office</th><th>Received by</th><th>Released by</th><th>Received</th><th>Released</th><th class="right">Held</th></tr></thead>
        <tbody><tr v-for="(r,i) in drill.rows" :key="i" @click="openDoc(r.code)"><td><span class="track-code">{{r.code}}</span></td><td>{{r.type}}</td><td>{{r.office}}</td><td>{{r.holder||'—'}}</td><td>{{r.releaser||(r.open?'still there':'—')}}</td>
          <td>{{stamp(r.in)}}</td><td>{{r.out?stamp(r.out):'—'}}</td><td class="right num"><strong>{{days(r.days)}}</strong></td></tr></tbody></table></div>
      <div class="table-wrap" v-else><table class="db"><thead><tr><th>Tracking no.</th><th>Type</th><th>Payee</th><th class="right">Amount</th><th>Where</th><th>Since</th></tr></thead>
        <tbody><tr v-for="(r,i) in drill.rows" :key="i" @click="openDoc(r.code)"><td><span class="track-code">{{r.code}}</span></td><td>{{r.type}}</td><td>{{r.payee}}</td><td class="right num">{{peso(r.amount)}}</td><td>{{r.where}}</td><td>{{short(r.since)}}</td></tr></tbody></table></div>
      <p class="small muted" v-if="!drill.busy&&drill.rows.length>=drill.limit">Showing the first {{drill.limit}}.</p>
      <p class="empty" v-if="!drill.busy&&!drill.error&&!drill.rows.length">No documents.</p>
    </div>
  </section>`,
};
function isoWeek(d){ const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())); const day = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - day);
  const y = new Date(Date.UTC(t.getUTCFullYear(), 0, 1)); return t.getUTCFullYear() + '-W' + pad(Math.ceil(((t - y) / 86400000 + 1) / 7)); }

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-dmts-insights', component); app.component('og-dm-journey', journey); });
})();
