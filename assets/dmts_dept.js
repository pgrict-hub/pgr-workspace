'use strict';
/*
 * v3.48: Monitoring > Department Performance (component <og-dmts-dept>). Super Admin of the Office of the Governor; read-only.
 * Server: dmts/api.php actions monitor_depts, monitor_dept, monitor_dept_list (app/dmts_dept_monitor.php).
 * Departments are checked one at a time (each is kept on the server for 10 minutes).
 */
(() => {
const API = 'dmts/api.php';
const STATUS = {IN_OFFICE:'In office', RECEIVED:'In office', CREATED:'Created', IN_TRANSIT:'In transit', FLOATING:'Floating', COMPLETED:'Completed', COMPLETE:'Completed', CANCELLED:'Cancelled'};
const money = n => n === null || n === undefined || n === '' ? '' : '₱' + Number(n).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const pct = n => n === null || n === undefined ? '—' : n + '%';
const days = n => n === null || n === undefined ? '—' : n + ' d';

const component = {
  props: ['csrf'],
  data() { return {deps: [], meta: null, busy: false, error: '', q: '', filt: 'all', sel: '', cur: null, curBusy: false,
    checking: false, stopAsked: false, done: 0, todo: 0, staff: null, list: null, bucket: 'pending', page: 1, listBusy: false}; },
  mounted() { this.load(); },
  beforeUnmount() { this.stopAsked = true; },
  computed: {
    sorted() {
      const k = d => d.stats && d.stats.overdueRate !== null ? d.stats.overdueRate : -1;
      return [...this.deps].sort((a, b) => k(b) - k(a) || String(a.name).localeCompare(String(b.name)));
    },
    shown() {
      const q = this.q.trim().toLowerCase();
      return this.sorted.filter(d => (this.filt !== 'need' || this.needs(d)) && (!q || (d.name + ' ' + d.ab).toLowerCase().includes(q)));
    },
    attention() { return this.deps.filter(d => this.needs(d)).length; },
    D() { return this.deps.find(d => d.ab === this.sel) || null; },
  },
  methods: {
    async api(action, params = {}) {
      const res = await fetch(API + '?' + new URLSearchParams({action, ...params}), {credentials: 'same-origin', headers: {Accept: 'application/json'}});
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json.success) throw Error(json.error || json.message || 'Request failed.');
      return json.data;
    },
    async load() {
      this.busy = true; this.error = '';
      try {
        const d = await this.api('monitor_depts');
        this.meta = d; this.deps = d.departments;
        const first = this.sorted.find(x => x.stats) || this.sorted[0];
        if (first) this.pick(first);
        this.checkAll();
      } catch (e) { this.error = e.message; }
      finally { this.busy = false; }
    },
    /** Check every department not checked yet, one at a time, so DMTS is never hit with many at once. */
    async checkAll() {
      if (this.checking) return;
      const todo = this.deps.filter(d => !d.stats);
      if (!todo.length) return;
      this.checking = true; this.stopAsked = false; this.done = 0; this.todo = todo.length;
      for (const d of todo) {
        if (this.stopAsked) break;
        try { const r = await this.api('monitor_dept', {office: d.ab}); this.apply(d, r); }
        catch (e) { d.failed = e.message; }
        this.done++;
      }
      this.checking = false;
    },
    stop() { this.stopAsked = true; },
    apply(d, r) { d.stats = r.totals; d.computedAt = r.computedAt; d.top = r.top; if (d.ab === this.sel) this.cur = r; },
    async pick(d, refresh = false) {
      this.sel = d.ab; this.staff = null; this.list = null;
      if (d.top && !refresh) { this.cur = {totals: d.stats, top: d.top, computedAt: d.computedAt}; return; }
      this.cur = null; this.curBusy = true; this.error = '';
      try { const r = await this.api('monitor_dept', refresh ? {office: d.ab, refresh: 1} : {office: d.ab}); this.apply(d, r); this.cur = r; }
      catch (e) { this.error = e.message; }
      finally { this.curBusy = false; }
    },
    async openStaff(s, bucket = 'pending', page = 1) {
      this.staff = s; this.bucket = bucket; this.listBusy = true; this.error = '';
      try { this.list = await this.api('monitor_dept_list', {office: this.sel, staff: s.id, bucket, page, pageSize: 25}); this.page = this.list.page; }
      catch (e) { this.error = e.message; }
      finally { this.listBusy = false; }
      this.$nextTick(() => { const el = this.$el.querySelector && this.$el.querySelector('.dm-dep-staff'); if (el && el.scrollIntoView) el.scrollIntoView({behavior: 'smooth', block: 'start'}); });
    },
    closeStaff() { this.staff = null; this.list = null; },
    openDoc(code) { try { sessionStorage.setItem('og-open-doc', code); } catch {} window.dispatchEvent(new CustomEvent('og-open-doc', {detail: code})); },
    needs(d) { return !!(d.stats && ((d.stats.redRate || 0) >= 20 || (d.stats.overdueRate || 0) >= 50)); },
    badge(d) {
      if (d.failed) return {t: '!', c: 'n', tip: d.failed};
      if (!d.stats) return {t: '…', c: 'n', tip: 'Not checked yet'};
      const o = d.stats.overdueRate;
      return o === null ? {t: '—', c: 'n', tip: 'No documents held'} : {t: o + '%', c: o >= 50 ? 'r' : o > 0 ? 'o' : 'g', tip: 'Overdue rate (3+ days held)'};
    },
    tone(r) { return r === null ? 'n' : r >= 50 ? 'r' : r > 0 ? 'o' : 'g'; },
    ago(at) { if (!at) return ''; const t = Date.parse(String(at).replace(' ', 'T')); if (isNaN(t)) return ''; const m = Math.max(0, Math.round((Date.now() - t) / 60000)); return m < 1 ? 'just now' : m + ' min ago'; },
    ageCls(r) { const d = (r.heldMinutes || 0) / 1440; return d >= 15 ? 'r' : d >= 3 ? 'o' : 'g'; },
    age(r) { if (r.heldMinutes === undefined || r.heldMinutes === null) return ''; const d = r.heldMinutes / 1440; return d >= 1 ? Math.floor(d) + ' d' : Math.max(1, Math.round(r.heldMinutes / 60)) + ' h'; },
    st(code) { return STATUS[code] || code || '—'; },
    money, pct, days,
  },
  template: `
  <section class="dm-mon dm-dep">
    <div class="dm-mon-head">
      <h1>Monitoring · Department Performance</h1>
      <p class="small muted">All departments in DMTS · Overdue = 3+ days held · Red = 15+ days · staff holding fewer than {{meta ? meta.lowSample : 5}} documents are not ranked · numbers are kept {{meta ? meta.ttlMinutes : 10}} minutes</p>
    </div>
    <p class="small warn" v-if="error" role="alert">{{error}}</p>
    <p class="muted" v-if="busy && !deps.length">Loading departments…</p>
    <p class="empty" v-if="meta && !deps.length">No departments with active DMTS users.</p>
    <div class="dm-mon-grid" v-if="deps.length">
      <aside class="dm-mon-pick">
        <input type="search" v-model="q" placeholder="Search department…" aria-label="Search department">
        <div class="dm-mon-seg">
          <button :class="{on:filt==='all'}" @click="filt='all'">All {{deps.length}}</button>
          <button :class="{on:filt==='need'}" @click="filt='need'">Needs attention {{attention}}</button>
        </div>
        <div class="dm-dep-check small muted" v-if="checking">Checking departments… {{done}} of {{todo}} <button class="link" @click="stop">Stop</button></div>
        <div class="dm-dep-check small muted" v-else-if="deps.some(d => !d.stats)"><button class="link" @click="checkAll">Check the rest</button></div>
        <div class="dm-mon-people">
          <button v-for="d in shown" :key="d.ab" class="dm-mon-who" :class="{on:d.ab===sel}" @click="pick(d)" :title="d.name">
            <span class="dm-dep-ab">{{d.ab}}</span>
            <span class="dm-mon-wm"><b>{{d.name}}</b><small>{{d.users}} staff<template v-if="d.stats"> · {{d.stats.held}} held</template></small></span>
            <span class="dm-mon-dot" :class="badge(d).c" :title="badge(d).tip">{{badge(d).t}}</span>
          </button>
          <p class="small faint" v-if="!shown.length">No match.</p>
        </div>
      </aside>
      <main class="dm-mon-main" v-if="D">
        <div class="dm-mon-card dm-mon-hd">
          <span class="dm-dep-ab lg">{{D.ab}}</span>
          <div><h2>{{D.name}}</h2><p class="small muted">{{D.users}} active DMTS staff<template v-if="cur"> · {{cur.totals.held}} documents held · updated {{ago(cur.computedAt)}}</template></p></div>
          <span class="dm-mon-tag" v-if="needs(D)">Needs attention</span>
          <button class="btn sm" :disabled="curBusy" @click="pick(D, true)">Refresh</button>
        </div>
        <p class="muted" v-if="curBusy">Checking every staff member of {{D.ab}}… this can take a minute for a big department.</p>
        <template v-if="cur && !curBusy">
          <p class="dm-mon-sec">Department summary</p>
          <div class="dm-mon-boxes">
            <div class="dm-mon-box static"><span class="l">Documents held</span><span class="n">{{cur.totals.held}}</span><span class="s">in this department now</span></div>
            <div class="dm-mon-box static"><span class="l">Overdue rate (3+ days)</span><span class="n o">{{pct(cur.totals.overdueRate)}}</span>
              <span class="dm-mon-bar"><i class="o" :style="{width:(cur.totals.overdueRate||0)+'%'}"></i></span><span class="s">{{cur.totals.overdue}} of {{cur.totals.held}}</span></div>
            <div class="dm-mon-box static"><span class="l">Red rate (15+ days)</span><span class="n r">{{pct(cur.totals.redRate)}}</span>
              <span class="dm-mon-bar"><i class="r" :style="{width:(cur.totals.redRate||0)+'%'}"></i></span><span class="s">{{cur.totals.red}} of {{cur.totals.held}}</span></div>
            <div class="dm-mon-box static"><span class="l">Avg days held</span><span class="n">{{days(cur.totals.avgDaysHeld)}}</span><span class="s">overdue after 3 d</span></div>
            <div class="dm-mon-box static"><span class="l">Released, not yet received</span><span class="n">{{cur.totals.waiting}}</span><span class="s">avg {{days(cur.totals.avgDaysWaiting)}} waiting</span></div>
          </div>
          <section class="dm-mon-card dm-dep-top">
            <h3>Top {{meta ? meta.top : 10}} · highest overdue rate</h3>
            <p class="small faint">{{cur.totals.ranked}} of {{cur.totals.staff}} staff ranked<template v-if="cur.totals.skipped"> · {{cur.totals.skipped}} without a usable DMTS account</template> · click a name to see their documents</p>
            <div class="dm-dep-row h"><span>#</span><span>Staff</span><span>Overdue rate</span><span class="num">Held</span><span class="num">Overdue</span><span class="num">Red</span><span class="num">Avg</span></div>
            <button class="dm-dep-row" v-for="(s,i) in cur.top" :key="s.id" :class="{on:staff&&staff.id===s.id}" @click="openStaff(s)">
              <span class="dm-dep-rk" :class="{t:i<3}">{{i+1}}</span>
              <span class="dm-dep-nm"><b>{{s.name}}</b><small>{{s.position || '—'}}<template v-if="s.username"> · DMTS: {{s.username}}</template></small><small class="dm-dep-nolink" v-if="s.username && s.ogLinked === false">Not the account linked to PGR-WORKSPACE</small></span>
              <span class="dm-dep-rate"><span class="dm-mon-dot" :class="tone(s.overdueRate)">{{pct(s.overdueRate)}}</span><span class="dm-mon-bar"><i class="r" :style="{width:(s.overdueRate||0)+'%'}"></i></span></span>
              <span class="num">{{s.held}}</span><span class="num">{{s.overdue}}</span><span class="num">{{s.red}}</span><span class="num">{{days(s.avgDaysHeld)}}</span>
            </button>
            <p class="empty" v-if="!cur.top.length">No one holds {{meta ? meta.lowSample : 5}} or more documents, so no one is ranked.</p>
          </section>
          <section class="dm-mon-card dm-mon-detail dm-dep-staff" v-if="staff">
            <div class="dm-mon-dhead"><h3>{{staff.name}}</h3>
              <div class="dm-mon-seg"><button :class="{on:bucket==='pending'}" @click="openStaff(staff,'pending')">Pending · oldest first</button><button :class="{on:bucket==='released_pending'}" @click="openStaff(staff,'released_pending')">Released, pending receipt</button></div>
              <button class="btn sm" @click="closeStaff">Close</button></div>
            <p class="small muted" v-if="listBusy">Loading…</p>
            <template v-else-if="list">
              <p class="small muted">{{list.total}} document(s)</p>
              <div class="dm-mon-doc" v-for="r in list.rows" :key="r.kind + r.id">
                <button type="button" class="dm-mon-code" @click="openDoc(r.code)" :title="'Open ' + r.code + ' · details and route'">{{r.code}}</button>
                <div class="p">{{r.purpose || '—'}}<small>{{r.type}}<template v-if="r.payee"> · {{r.payee}}</template><template v-if="r.amount"> · {{money(r.amount)}}</template></small></div>
                <div class="w small">{{st(r.status)}}<small>{{r.office}}<span v-if="r.dest"> → {{r.dest}}</span></small></div>
                <span class="dm-mon-age" :class="ageCls(r)" v-if="age(r)" :title="'Since ' + r.at">{{age(r)}}</span><span class="small faint" v-else>{{r.at}}</span>
              </div>
              <p class="empty" v-if="!list.rows.length">Nothing here.</p>
              <div class="dm-mon-pager" v-if="page > 1 || list.more">
                <button class="btn sm" :disabled="listBusy || page <= 1" @click="openStaff(staff, bucket, page - 1)">Previous</button>
                <span class="small muted">Page {{page}}</span>
                <button class="btn sm" :disabled="listBusy || !list.more" @click="openStaff(staff, bucket, page + 1)">Next</button>
              </div>
            </template>
          </section>
        </template>
      </main>
    </div>
  </section>`,
};

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-dmts-dept', component));
})();
