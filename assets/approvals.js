'use strict';
/*
 * APPROVALS (v4.7.2) - view 'approvals', component <og-approvals>: one inbox of the Leave and Travel requests waiting for THIS
 * person's decision, oldest first. It only reads the lists the Leave / Travel servers already give an approver (action 'queue',
 * the same rule every decision is checked against); deciding still happens in the request's own screen (assets/workflow.js,
 * mode "approve"), which this inbox opens. Nothing here can approve anything by itself.
 */
(() => {
const API = {leave:'leave/api.php', travel:'travel/api.php'};
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const date = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : ''; };
const range = (a, b) => !a ? '' : (a === b || !b ? date(a) : date(a) + ' - ' + date(b));
const when = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return ''; const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]));
  return d.toLocaleString('en-PH', {timeZone:'Asia/Manila', month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit'}); };

const css = [
  '.apv-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 12px}',
  '.apv-tools input[type=search]{flex:1 1 240px;max-width:360px}',
  '.apv-tools select{width:auto;min-width:150px}',
  '.apv-kind{display:inline-block;font-size:12px;font-weight:600;padding:1px 8px;border-radius:999px;border:1px solid var(--border-strong);color:var(--text-2);background:var(--surface)}',
  '.apv-kind.leave{color:var(--navy-700,var(--accent));border-color:var(--accent-line);background:var(--accent-soft)}',
  '.apv-note{margin:0 0 12px}'
].join('\n');
if (!document.getElementById('og-apv-style')) { const st = document.createElement('style'); st.id = 'og-apv-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st); }

const component = {
  name: 'og-approvals',
  props: {csrf:{type:String, default:''}, kinds:{type:Array, default:() => ['leave', 'travel']}},
  emits: ['open', 'go', 'fail', 'counted'],
  data() { return {rows:[], busy:false, errors:{}, loaded:false, q:'', type:'', step:''}; },
  computed: {
    steps() { return [...new Set(this.rows.map(r => r.step).filter(Boolean))].sort(); },
    shown() {
      const q = this.q.trim().toLowerCase();
      return this.rows.filter(r => (!this.type || r.kind === this.type) && (!this.step || r.step === this.step)
        && (!q || [r.ref, r.applicant, r.office, r.summary, r.step].join(' ').toLowerCase().includes(q)));
    },
    countOf() { const c = {leave:0, travel:0}; for (const r of this.rows) c[r.kind] = (c[r.kind] || 0) + 1; return c; },
    trips() { return this.rows.filter(r => r.kind === 'travel' && r.group_key).length; },
  },
  mounted() { this.load(); this._t = setInterval(() => { if (document.visibilityState === 'visible') this.load(true); }, 60000); },
  beforeUnmount() { clearInterval(this._t); },
  methods: {
    range, when,
    async get(kind) {
      const res = await fetch(API[kind] + '?' + new URLSearchParams({action:'queue'}), {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}});
      const j = (res.headers.get('Content-Type') || '').includes('application/json') ? await res.json() : null;
      if (!res.ok || !j || !j.success) throw Object.assign(Error((j && (j.message || j.error)) || ('HTTP ' + res.status)), {status:res.status});
      return (j.data && j.data.rows) || [];
    },
    /* both lists at once; one that cannot be read is reported, the other still shows */
    async load(quiet) {
      if (this.busy) return; this.busy = !quiet;
      const errors = {}, all = [];
      await Promise.all(this.kinds.map(async k => {
        try { (await this.get(k)).forEach(r => all.push({...r, kind:k})); }
        catch (e) { if (e.status === 401 || e.status === 419) this.$emit('fail', e); else if (e.status !== 403) errors[k] = e.message; }
      }));
      all.sort((a, b) => String(a.since).localeCompare(String(b.since)) || a.id - b.id);
      this.rows = all; this.errors = errors; this.loaded = true; this.busy = false;
      this.$emit('counted', all.length);
    },
    open(r) { this.$emit('open', {kind:r.kind, id:r.id}); },
  },
  template: `<section class="apv">
  <div class="page-head"><div><div class="page-icon"><og-icon name="check"></og-icon></div><h1>To decide</h1>
    <p>Leave and travel requests waiting for your decision now, oldest first. A request appears here only while it is at your step.</p></div>
    <div class="page-actions"><button class="btn" @click="load()" :disabled="busy"><og-icon name="repeat" class="sm"></og-icon>Refresh</button></div></div>
  <div class="callout warn apv-note" v-for="(m,k) in errors" :key="k"><og-icon name="alert"></og-icon><div>The {{k}} requests could not be loaded: {{m}}</div></div>
  <p class="small muted apv-note" v-if="trips>1">Several travel requests for the same trip are waiting for the Governor. To approve them under one Travel Order, open <a href="#apv-travel" class="link" @click.prevent="$emit('go','apv-travel')">Travel requests</a>.</p>
  <div class="apv-tools" v-if="rows.length">
    <input type="search" v-model="q" placeholder="Search by name, reference or office" aria-label="Search the requests to decide">
    <select v-model="type" aria-label="Type of request"><option value="">Leave and travel ({{rows.length}})</option><option value="leave" v-if="kinds.includes('leave')">Leave ({{countOf.leave}})</option><option value="travel" v-if="kinds.includes('travel')">Travel ({{countOf.travel}})</option></select>
    <select v-model="step" v-if="steps.length>1" aria-label="Step"><option value="">Every step</option><option v-for="s in steps" :key="s" :value="s">{{s}}</option></select>
  </div>
  <div class="wf-list">
    <button class="wf-row" v-for="r in shown" :key="r.kind+r.id" @click="open(r)">
      <span class="wf-row-main"><span class="wf-row-top"><span class="apv-kind" :class="r.kind">{{r.kind==='leave'?'Leave':'Travel'}}</span><b>{{r.ref}}</b><span class="tag for_approval">{{r.step}}</span><span class="tag" v-if="r.travellers>1">{{r.travellers}} travellers</span></span>
        <span class="wf-row-sum">{{r.applicant}} - {{r.summary}}</span><span class="small faint">{{r.office}} - {{range(r.date_from,r.date_to)}}</span></span>
      <span class="small faint wf-row-when">since {{when(r.since)}}</span><og-icon name="right" class="sm faint"></og-icon></button>
  </div>
  <p class="empty" v-if="loaded&&!busy&&!rows.length">Nothing is waiting for your decision.</p>
  <p class="empty" v-else-if="loaded&&rows.length&&!shown.length">No request matches this search.</p>
  <p class="small faint" v-if="!loaded">Loading the requests waiting for you.</p>
</section>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-approvals', component));
})();
