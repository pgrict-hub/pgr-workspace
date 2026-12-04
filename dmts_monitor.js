'use strict';
/*
 * v3.42: Monitoring > Staff Performance (component <og-dmts-monitor>). Super Admin only; read-only.
 * Server: dmts/api.php actions monitor_staff and monitor_list (app/dmts_monitor.php).
 */
(() => {
const API = 'dmts/api.php';
const STATUS = {IN_OFFICE:'In office', RECEIVED:'In office', CREATED:'Created', IN_TRANSIT:'In transit', FLOATING:'Floating', COMPLETED:'Completed', COMPLETE:'Completed', CANCELLED:'Cancelled'};
const money = n => n === null || n === undefined || n === '' ? '—' : '₱' + Number(n).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const days = n => n === null || n === undefined ? '—' : n + ' d';
const hours = n => n === null || n === undefined ? '—' : n + ' h';
const pct = n => n === null || n === undefined ? '—' : n + '%';

const component = {
  props: ['csrf'],
  data() { return {sum: null, busy: false, error: '', detail: null, cur: null, page: 1, more: false, total: 0}; },
  mounted() { this.loadSummary(); },
  methods: {
    async api(action, params = {}) {
      const res = await fetch(API + '?' + new URLSearchParams({action, ...params}), {credentials: 'same-origin', headers: {Accept: 'application/json'}});
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json.success) throw Error(json.error || json.message || 'Request failed.');
      return json.data;
    },
    async loadSummary() {
      this.busy = true; this.error = '';
      try { this.sum = await this.api('monitor_staff'); }
      catch (e) { this.error = e.message; }
      finally { this.busy = false; }
    },
    async open(s, key, page = 1) {
      this.busy = true; this.error = '';
      try {
        const d = await this.api('monitor_list', {user: s.id, bucket: key, page, pageSize: 25});
        this.cur = {s, key};
        this.detail = d; this.page = d.page; this.more = d.more; this.total = d.total;
      } catch (e) { this.error = e.message; }
      finally { this.busy = false; }
    },
    closeDetail() { this.detail = null; this.cur = null; },
    cnt(s, k) { return s.linked && s.counts && s.counts[k] !== undefined ? s.counts[k] : '—'; },
    m(s, k) { return s.measures ? s.measures[k] : null; },
    low(s) { return !!(s.measures && s.measures.lowSample); },
    st(code) { return STATUS[code] || code || '—'; },
    money, days, hours, pct,
  },
  template: `
  <section class="dm-mon">
    <div class="dm-mon-head">
      <h1>Monitoring · Staff Performance</h1>
      <p class="small muted" v-if="sum">Staff in {{sum.department || 'your department'}}. Counts are live. Transfers cover the last {{sum.periodDays}} days. Rates are per document a staff member holds. Rows with fewer than {{sum.lowSample}} documents are flagged (⚠) because a rate on a small sample can mislead.</p>
    </div>
    <p class="small" v-if="error" role="alert">{{error}}</p>
    <p class="muted" v-if="busy && !sum">Loading…</p>
    <p class="empty" v-if="sum && !sum.staff.length">No active staff in your department yet.</p>
    <div class="dm-mon-wrap" v-if="sum && sum.staff.length">
      <table class="dm-table dm-mon-table">
        <thead><tr>
          <th>Staff</th>
          <th class="num">My Documents · Processing</th>
          <th class="num">Created · released, pending receipt</th>
          <th class="num">My Actions · Incoming</th>
          <th class="num">My Actions · Pending</th>
          <th class="num">Overdue rate (3+ days)</th>
          <th class="num">Red rate (15+ days)</th>
          <th class="num">Avg days held</th>
          <th class="num">Released, waiting for receipt</th>
          <th class="num">Avg days waiting</th>
          <th class="num">Transfers sent (90 d)</th>
          <th class="num">Accepted rate</th>
          <th class="num">Avg hours to accept</th>
        </tr></thead>
        <tbody>
          <template v-for="s in sum.staff" :key="s.id">
          <tr v-if="!s.linked" class="dm-mon-none">
            <td><b>{{s.name}}</b><div class="small faint" v-if="s.position">{{s.position}}</div></td>
            <td colspan="12" class="small faint">{{s.note}}</td>
          </tr>
          <tr v-else>
            <td><b>{{s.name}}</b><div class="small faint" v-if="s.position">{{s.position}}</div></td>
            <td class="num"><button class="link" v-if="s.linked" @click="open(s, 'processing')">{{cnt(s, 'processing')}}</button><span v-else>—</span></td>
            <td class="num"><button class="link" v-if="s.linked" @click="open(s, 'created_released')">{{cnt(s, 'created_released')}}</button><span v-else>—</span></td>
            <td class="num"><button class="link" v-if="s.linked" @click="open(s, 'incoming')">{{cnt(s, 'incoming')}}</button><span v-else>—</span></td>
            <td class="num"><button class="link" v-if="s.linked" @click="open(s, 'pending')">{{cnt(s, 'pending')}}</button><span v-else>—</span></td>
            <td class="num" :class="{warn: low(s)}">{{pct(m(s, 'overdueRate'))}}<span v-if="low(s)" title="Small sample"> ⚠</span></td>
            <td class="num" :class="{warn: low(s)}">{{pct(m(s, 'redRate'))}}<span v-if="low(s)" title="Small sample"> ⚠</span></td>
            <td class="num">{{days(m(s, 'avgDaysHeld'))}}</td>
            <td class="num"><button class="link" v-if="s.linked" @click="open(s, 'released_pending')">{{cnt(s, 'released_pending')}}</button><span v-else>—</span></td>
            <td class="num">{{days(m(s, 'avgDaysWaiting'))}}</td>
            <td class="num"><button class="link" v-if="s.linked" @click="open(s, 'transferred')">{{m(s, 'transfersSent') === null ? '—' : m(s, 'transfersSent')}}</button><span v-else>—</span></td>
            <td class="num">{{pct(m(s, 'acceptRate'))}}</td>
            <td class="num">{{hours(m(s, 'avgHoursToAccept'))}}</td>
          </tr>
          </template>
        </tbody>
      </table>
    </div>
    <section class="dm-mon-detail" v-if="detail">
      <div class="dm-mon-head">
        <h2>{{detail.label}}</h2>
        <span class="small muted">{{detail.staff.name}} · {{total}} document(s)</span>
        <button class="btn sm" @click="closeDetail">Close</button>
      </div>
      <div class="dm-mon-wrap">
        <table class="dm-table">
          <thead><tr><th>Tracking no.</th><th>Type</th><th>Payee</th><th>Purpose</th><th class="num">Amount</th><th>Status</th><th>Where</th><th>Since</th></tr></thead>
          <tbody>
            <tr v-for="r in detail.rows" :key="r.kind + r.id">
              <td>{{r.code}}</td><td>{{r.type}}</td><td>{{r.payee}}</td><td>{{r.purpose}}</td>
              <td class="num">{{money(r.amount)}}</td><td>{{st(r.status)}}</td>
              <td>{{r.office}}<span v-if="r.dest"> → {{r.dest}}</span></td><td>{{r.at}}</td>
            </tr>
            <tr v-if="!detail.rows.length"><td colspan="8" class="empty">Nothing here.</td></tr>
          </tbody>
        </table>
      </div>
      <div class="dm-mon-pager">
        <button class="btn sm" :disabled="busy || page <= 1" @click="open(cur.s, cur.key, page - 1)">Previous</button>
        <span class="small muted">Page {{page}}</span>
        <button class="btn sm" :disabled="busy || !more" @click="open(cur.s, cur.key, page + 1)">Next</button>
      </div>
    </section>
  </section>`,
};

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-dmts-monitor', component));
})();
