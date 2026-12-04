'use strict';
/*
 * v3.44: staff picker + dashboard boxes. v3.42: Monitoring > Staff Performance (component <og-dmts-monitor>). Super Admin only; read-only.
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
  data() { return {sum: null, busy: false, error: '', detail: null, cur: null, page: 1, more: false, total: 0, sel: null, q: '', filt: 'all'}; },
  mounted() { this.loadSummary(); },
  computed: {
    staff() { return this.sum ? this.sum.staff : []; },
    // v3.46: highest overdue rate first (then most overdue documents); staff without an account last
    sorted() {
      const k = s => !s.linked ? -2 : (this.m(s, 'overdueRate') === null ? -1 : this.m(s, 'overdueRate'));
      return [...this.staff].sort((a, b) => k(b) - k(a) || (this.m(b, 'overdueCount') || 0) - (this.m(a, 'overdueCount') || 0) || String(a.name).localeCompare(String(b.name)));
    },
    attention() { return this.staff.filter(s => this.needs(s)); },
    noAcct() { return this.staff.filter(s => !s.linked); },
    shown() {
      const q = this.q.trim().toLowerCase();
      let l = this.sorted.filter(s => this.filt === 'need' ? this.needs(s) : this.filt === 'none' ? !s.linked : true);
      if (q) l = l.filter(s => (s.name + ' ' + s.position).toLowerCase().includes(q));
      return l;
    },
    S() { return this.staff.find(s => s.id === this.sel) || null; },
    boxes() { return [
      ['processing', 'My Documents · Processing'], ['created_released', 'Created · Released, pending receipt'],
      ['incoming', 'My Actions · Incoming'], ['pending', 'My Actions · Pending'],
      ['released_pending', 'My Actions · Released, pending receipt'], ['transferred', 'Transferred · awaiting acceptance']]; },
  },
  methods: {
    async api(action, params = {}) {
      const res = await fetch(API + '?' + new URLSearchParams({action, ...params}), {credentials: 'same-origin', headers: {Accept: 'application/json'}});
      const json = await res.json().catch(() => ({}));
      if (!res.ok || !json.success) throw Error(json.error || json.message || 'Request failed.');
      return json.data;
    },
    async loadSummary() {
      this.busy = true; this.error = '';
      try {
        this.sum = await this.api('monitor_staff');
        const first = this.sorted[0];
        if (first) this.pick(first);
      } catch (e) { this.error = e.message; }
      finally { this.busy = false; }
    },
    pick(s) { this.sel = s.id; this.detail = null; this.cur = null; if (s.linked) this.open(s, 'pending'); },
    async open(s, key, page = 1) {
      this.busy = true; this.error = '';
      try {
        const d = await this.api('monitor_list', {user: s.id, bucket: key, page, pageSize: 25});
        this.cur = {s, key};
        this.detail = d; this.page = d.page; this.more = d.more; this.total = d.total;
      } catch (e) { this.error = e.message; }
      finally { this.busy = false; }
    },
    openDoc(code) { try { sessionStorage.setItem('og-open-doc', code); } catch {} window.dispatchEvent(new CustomEvent('og-open-doc', {detail: code})); },
    closeDetail() { this.detail = null; this.cur = null; },
    cnt(s, k) { return s.linked && s.counts && s.counts[k] !== undefined ? s.counts[k] : '—'; },
    m(s, k) { return s.measures ? s.measures[k] : null; },
    low(s) { return !!(s.measures && s.measures.lowSample); },
    needs(s) { const r = this.m(s, 'redRate'), o = this.m(s, 'overdueRate'); return !!s.linked && !this.low(s) && ((r || 0) >= 20 || (o || 0) >= 50); },
    badge(s) {
      if (!s.linked) return {t: 'n/a', c: 'n'};
      const o = this.m(s, 'overdueRate');
      if (o === null) return {t: '—', c: 'n'};
      return {t: o + '%' + (this.low(s) ? ' ⚠' : ''), c: o > 0 ? 'r' : 'g'};
    },
    ini(n) { return String(n || '?').split(/\s+/).filter(Boolean).map(w => w[0]).filter((c, i, a) => i === 0 || i === a.length - 1).join('').toUpperCase(); },
    ageCls(r) { const d = (r.heldMinutes || 0) / 1440; return d >= 15 ? 'r' : d >= 3 ? 'o' : 'g'; },
    age(r) { if (r.heldMinutes === undefined || r.heldMinutes === null) return ''; const d = r.heldMinutes / 1440; return d >= 1 ? Math.floor(d) + ' d' : Math.max(1, Math.round(r.heldMinutes / 60)) + ' h'; },
    st(code) { return STATUS[code] || code || '—'; },
    money, days, hours, pct,
  },
  template: `
  <section class="dm-mon">
    <div class="dm-mon-head">
      <h1>Monitoring · Staff Performance</h1>
      <p class="small muted" v-if="sum">{{sum.department || 'Your department'}} · live counts · transfers: last {{sum.periodDays}} days · ⚠ = fewer than {{sum.lowSample}} documents (a rate on a small sample can mislead)</p>
    </div>
    <p class="small warn" v-if="error" role="alert">{{error}}</p>
    <p class="muted" v-if="busy && !sum">Loading…</p>
    <p class="empty" v-if="sum && !staff.length">No active staff in your department yet.</p>
    <div class="dm-mon-grid" v-if="sum && staff.length">
      <aside class="dm-mon-pick">
        <input type="search" v-model="q" placeholder="Search staff…" aria-label="Search staff">
        <div class="dm-mon-seg">
          <button :class="{on:filt==='all'}" @click="filt='all'">All {{staff.length}}</button>
          <button :class="{on:filt==='need'}" @click="filt='need'">Needs attention {{attention.length}}</button>
          <button :class="{on:filt==='none'}" @click="filt='none'" v-if="noAcct.length">No account {{noAcct.length}}</button>
        </div>
        <div class="dm-mon-people">
          <button v-for="s in shown" :key="s.id" class="dm-mon-who" :class="{on:s.id===sel}" @click="pick(s)" :title="s.name">
            <span class="dm-mon-av">{{ini(s.name)}}</span>
            <span class="dm-mon-wm"><b>{{s.name}}</b><small>{{s.linked ? s.position : 'No DMTS account'}}</small></span>
            <span class="dm-mon-dot" :class="badge(s).c" title="Overdue rate (3+ days in our office)">{{badge(s).t}}</span>
          </button>
          <p class="small faint" v-if="!shown.length">No match.</p>
        </div>
      </aside>
      <main class="dm-mon-main" v-if="S">
        <div class="dm-mon-card dm-mon-hd">
          <span class="dm-mon-av lg">{{ini(S.name)}}</span>
          <div><h2>{{S.name}}</h2><p class="small muted">{{S.position || '—'}}<template v-if="S.linked"> · {{m(S,'heldDocs')}} document(s) held</template><template v-if="S.dmtsUser"> · DMTS: {{S.dmtsUser}}</template></p></div>
          <span class="dm-mon-tag" v-if="needs(S)">Needs attention</span>
          <span class="dm-mon-tag low" v-else-if="S.linked && low(S)">⚠ Small sample</span>
        </div>
        <div class="dm-mon-card dm-mon-none" v-if="!S.linked">{{S.note || 'No DMTS account yet, so there is nothing to monitor.'}}</div>
        <template v-else>
          <p class="dm-mon-sec">Documents · click a box to see the list</p>
          <div class="dm-mon-boxes">
            <button v-for="b in boxes" :key="b[0]" class="dm-mon-box" :class="{on:cur&&cur.key===b[0]}" @click="open(S, b[0])">
              <span class="l">{{b[1]}}</span>
              <span class="n">{{b[0]==='transferred' ? cnt(S,'transferred') : cnt(S, b[0])}}</span>
              <span class="s" v-if="b[0]==='pending' && m(S,'heldDocs')">{{m(S,'redCount')}} red · {{m(S,'overdueCount')}} overdue</span>
            </button>
          </div>
          <p class="dm-mon-sec">Performance</p>
          <div class="dm-mon-boxes">
            <div class="dm-mon-box static"><span class="l">Overdue rate (3+ days)</span><span class="n o">{{pct(m(S,'overdueRate'))}}</span>
              <span class="dm-mon-bar"><i class="o" :style="{width:(m(S,'overdueRate')||0)+'%'}"></i></span><span class="s">{{m(S,'overdueCount')}} of {{m(S,'heldDocs')}} held</span></div>
            <div class="dm-mon-box static"><span class="l">Red rate (15+ days)</span><span class="n r">{{pct(m(S,'redRate'))}}</span>
              <span class="dm-mon-bar"><i class="r" :style="{width:(m(S,'redRate')||0)+'%'}"></i></span><span class="s">{{m(S,'redCount')}} of {{m(S,'heldDocs')}} held</span></div>
            <div class="dm-mon-box static"><span class="l">Avg days held</span><span class="n">{{days(m(S,'avgDaysHeld'))}}</span><span class="s">Overdue after 3 d</span></div>
            <div class="dm-mon-box static"><span class="l">Avg days waiting for receipt</span><span class="n">{{days(m(S,'avgDaysWaiting'))}}</span><span class="s">{{m(S,'waitingDocs')}} released, not yet received</span></div>
            <div class="dm-mon-box static"><span class="l">Transfers accepted</span><span class="n g">{{pct(m(S,'acceptRate'))}}</span><span class="s">{{m(S,'transfersSent')}} sent · {{m(S,'transfersCancelled')}} cancelled · avg {{hours(m(S,'avgHoursToAccept'))}} to accept</span></div>
          </div>
          <section class="dm-mon-card dm-mon-detail" v-if="detail">
            <div class="dm-mon-dhead"><h3>{{detail.label}}</h3><span class="small muted">{{total}} document(s)<template v-if="cur && cur.key==='pending'"> · oldest first</template></span><button class="btn sm" @click="closeDetail">Close</button></div>
            <div class="dm-mon-doc" v-for="r in detail.rows" :key="r.kind + r.id">
              <button type="button" class="dm-mon-code" @click="openDoc(r.code)" :title="'Open ' + r.code + ' · details and route'">{{r.code}}</button>
              <div class="p">{{r.purpose || '—'}}<small>{{r.type}}<template v-if="r.payee"> · {{r.payee}}</template><template v-if="r.amount"> · {{money(r.amount)}}</template></small></div>
              <div class="w small">{{st(r.status)}}<small>{{r.office}}<span v-if="r.dest"> → {{r.dest}}</span></small></div>
              <span class="dm-mon-age" :class="ageCls(r)" v-if="age(r)" :title="'Since ' + r.at">{{age(r)}}</span><span class="small faint" v-else>{{r.at}}</span>
            </div>
            <p class="empty" v-if="!detail.rows.length">Nothing here.</p>
            <div class="dm-mon-pager" v-if="page > 1 || more">
              <button class="btn sm" :disabled="busy || page <= 1" @click="open(cur.s, cur.key, page - 1)">Previous</button>
              <span class="small muted">Page {{page}}</span>
              <button class="btn sm" :disabled="busy || !more" @click="open(cur.s, cur.key, page + 1)">Next</button>
            </div>
          </section>
          <p class="small muted" v-else-if="busy">Loading list…</p>
        </template>
      </main>
    </div>
  </section>`,
};

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-dmts-monitor', component));
})();
