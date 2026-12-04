'use strict';
/*
 * v4.6.3: Ship Document (component <og-dmts-ship>, view dm-ship) — documents carried between branches by a liaison officer under a waybill; dmts1's module, the same tables.
 * Server: dmts/api.php actions ship_* (app/dmts_ship.php). Tabs: Prepare shipment (tag what the office holds) · Pack & ship (the liaison scans into a waybill, then marks it shipped)
 * · Receive shipment (the destination branch confirms each document) · Waybills. Documents open in the Tracking System's own panel (window event og-open-doc);
 * the panel's waybill link comes here through sessionStorage 'og-ship-waybill'.
 */
(() => {
const API = 'dmts/api.php';
const STATE = {FOR_SHIPPING:'For Shipping', ADDED:'Packed', SHIPPED:'Shipped', RECEIVED:'Received', DAMAGED:'Received, damaged', MISSING:'Missing', OTHER:'Discrepancy', CANCELLED:'Removed'};
const STATE_TONE = {FOR_SHIPPING:'tagged', ADDED:'packed', SHIPPED:'shipped', RECEIVED:'ok', DAMAGED:'warn', MISSING:'bad', OTHER:'bad', CANCELLED:'gray'};
const WB_STATUS = {PACKING:'Being packed', SHIPPED:'Shipped', RECEIVED_ISSUES:'With discrepancy', RECEIVED:'Received'};
const WB_TONE = {PACKING:'packed', SHIPPED:'shipped', RECEIVED_ISSUES:'bad', RECEIVED:'ok'};
const RESULTS = [['RECEIVED', 'Received'], ['DAMAGED', 'Damaged'], ['MISSING', 'Missing'], ['OTHER', 'Other']];
const FILTERS = [['', 'All'], ['packing', 'Being packed'], ['shipped', 'Shipped'], ['issues', 'With discrepancy'], ['received', 'Received']];
const money = n => n === null || n === undefined || n === '' ? '' : '₱' + Number(n).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');

const component = {
  props: ['csrf'],
  emits: ['toast', 'fail'],
  data() { return {tab: 'prepare', init: null, error: '', busy: false, notice: null, confirm: null,
    prep: {q: '', docs: [], tagged: [], picked: [], dest: '', liaison: null, lq: '', people: [], note: '', loading: false},
    pack: {code: '', package: 'Envelope', items: [], waybills: [], recent: [], log: [], loading: false},
    recv: {waybills: [], loading: false},
    list: {filter: '', q: '', page: 1, rows: [], total: 0, pages: 1, loading: false},
    wb: null, marks: {}, remarks: '', wbBusy: false}; },
  computed: {
    destOptions() { return this.init ? this.init.branches.filter(b => b.key !== this.init.branch) : []; },
    canTag() { return !this.busy && this.prep.picked.length > 0 && this.prep.picked.length <= (this.init ? this.init.max : 50) && !!this.prep.dest && !!this.prep.liaison; },
    tagLabel() { const n = this.prep.picked.length; return 'Tag ' + (n ? plural(n, 'document') : 'documents') + ' for shipping'; },
    allPicked() { return this.prep.docs.length > 0 && this.prep.docs.every(d => this.prep.picked.includes(d.code)); },
    packGroups() { const g = {}; for (const it of this.pack.items.filter(i => i.state === 'FOR_SHIPPING')) (g[it.destName] = g[it.destName] || []).push(it); return Object.entries(g); },
    openItems() { return this.wb ? this.wb.items.filter(i => ['SHIPPED', 'MISSING', 'OTHER'].includes(i.state)) : []; },
    doneItems() { return this.wb ? this.wb.items.filter(i => !['SHIPPED', 'MISSING', 'OTHER'].includes(i.state)) : []; },
    changed() { return this.openItems.filter(i => { const m = this.marks[i.id]; return m && m.result && (m.result !== i.state || (m.note || '').trim() !== i.resultNote); }); },
    unmarked() { return this.openItems.filter(i => i.state === 'SHIPPED' && !(this.marks[i.id] || {}).result).length; },
    noteMissing() { return this.openItems.some(i => { const m = this.marks[i.id]; return m && m.result === 'OTHER' && !(m.note || '').trim(); }); },
    canSave() { return !!(this.wb && this.wb.canReceive) && !this.wbBusy && this.changed.length > 0 && this.unmarked === 0 && !this.noteMissing; },
  },
  mounted() {
    this._wbEv = () => this.openPendingWaybill();
    window.addEventListener('og-ship-waybill', this._wbEv);
    this.load();
  },
  beforeUnmount() { window.removeEventListener('og-ship-waybill', this._wbEv); clearTimeout(this._pq); clearTimeout(this._lq); },
  methods: {
    async call(action, {method = 'GET', params = {}, body = null, quiet = false} = {}) {
      const opts = {method, credentials: 'same-origin', headers: {Accept: 'application/json', 'X-CSRF-Token': this.csrf}};
      const url = API + '?' + new URLSearchParams(method === 'GET' ? {action, ...params} : {});
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf: this.csrf, ...body}); }
      const res = await fetch(url, opts);
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload and try again.'); e.status = res.status; throw e; }
      const json = await res.json();
      if (!res.ok || !json.success) { const e = Error(json.error || json.message || 'Request failed.'); e.status = res.status; throw e; }
      if (json.message && !quiet) this.$emit('toast', json.message);
      return json.data;
    },
    fail(e) { if (e.status === 401 || e.status === 419) this.$emit('fail', e); this.error = e.message; },
    async load() {
      this.error = '';
      try { this.init = await this.call('ship_init'); } catch (e) { this.fail(e); return; }
      if (!this.openPendingWaybill()) this.loadTab();
    },
    async counts() { try { this.init = await this.call('ship_init'); } catch { /* the badges stay as they were */ } },
    setTab(t) { this.tab = t; this.wb = null; this.notice = null; this.error = ''; this.loadTab(); },
    loadTab() { return {prepare: this.loadPrep, pack: this.loadPack, receive: this.loadRecv, waybills: this.loadList}[this.tab].call(this); },

    /* ---------------------------------------------------------------- 1 · prepare */
    async loadPrep() {
      this.prep.loading = true;
      try { const d = await this.call('ship_holdable', {params: {q: this.prep.q}}); this.prep.docs = d.docs; this.prep.tagged = d.tagged; this.prep.picked = this.prep.picked.filter(c => d.docs.some(x => x.code === c)); }
      catch (e) { this.fail(e); } finally { this.prep.loading = false; }
    },
    prepSearchSoon() { clearTimeout(this._pq); this._pq = setTimeout(() => this.loadPrep(), 350); },
    pickAll(on) { this.prep.picked = on ? this.prep.docs.map(d => d.code) : []; },
    peopleSoon() {
      clearTimeout(this._lq);
      const q = this.prep.lq.trim();
      if (q.length < 2) { this.prep.people = []; return; }
      this._lq = setTimeout(async () => { try { this.prep.people = await this.call('ship_people', {params: {q}}); } catch (e) { this.fail(e); } }, 300);
    },
    chooseLiaison(p) { this.prep.liaison = p; this.prep.people = []; this.prep.lq = ''; },
    async tag() {
      if (!this.canTag) return;
      this.busy = true; this.error = ''; this.notice = null;
      try {
        const r = await this.call('ship_tag', {method: 'POST', body: {codes: this.prep.picked, liaison: this.prep.liaison.id, dest: this.prep.dest, note: this.prep.note}, quiet: true});
        this.notice = {tone: r.failed.length ? 'warn' : 'ok', title: plural(r.done.length, 'document') + ' tagged For Shipping to ' + r.destName,
          detail: 'Liaison officer ' + r.liaison + ' will find ' + (r.done.length === 1 ? 'it' : 'them') + ' under Pack & ship.', failed: r.failed.map(f => f.message)};
        this.prep.picked = []; this.prep.note = '';
        await Promise.all([this.loadPrep(), this.counts()]);
      } catch (e) { this.fail(e); } finally { this.busy = false; }
    },
    async untag(it) {
      this.busy = true; this.error = '';
      try { await this.call('ship_untag', {method: 'POST', body: {id: it.id}}); await Promise.all([this.loadTab(), this.counts()]); }
      catch (e) { this.fail(e); } finally { this.busy = false; }
    },

    /* ---------------------------------------------------------------- 2 · pack & ship */
    async loadPack() {
      this.pack.loading = true;
      try { const d = await this.call('ship_liaison'); this.pack.items = d.items; this.pack.waybills = d.waybills; this.pack.recent = d.recent; }
      catch (e) { this.fail(e); } finally { this.pack.loading = false; }
      this.$nextTick(() => this.$refs.scanBox && this.$refs.scanBox.focus());
    },
    async scan() {
      const code = this.pack.code.trim().toUpperCase();
      if (!code || this.busy) return;
      this.busy = true; this.pack.code = '';
      const time = new Date().toLocaleTimeString('en-PH', {hour: 'numeric', minute: '2-digit'});
      try {
        const r = await this.call('ship_scan', {method: 'POST', body: {code, package: this.pack.package}, quiet: true});
        this.pack.log.unshift({code, ok: true, time, message: r.already ? 'Already in ' + r.waybill.no : 'Added to ' + r.waybill.no + ' · ' + r.waybill.destName});
        await Promise.all([this.loadPack(), this.counts()]);
      } catch (e) { this.pack.log.unshift({code, ok: false, time, message: e.message}); if (e.status === 401 || e.status === 419) this.$emit('fail', e); }
      finally { this.busy = false; this.$nextTick(() => this.$refs.scanBox && this.$refs.scanBox.focus()); }
    },
    itemsOf(w) { return this.pack.items.filter(i => i.waybillId === w.id && i.state === 'ADDED'); },
    async unpack(it) {
      this.busy = true; this.error = '';
      try { await this.call('ship_unpack', {method: 'POST', body: {id: it.id}}); await this.loadPack(); }
      catch (e) { this.fail(e); } finally { this.busy = false; }
    },
    async setPackage(w, p) {
      try { await this.call('ship_package', {method: 'POST', body: {id: w.id, package: p}}); w.package = p; }
      catch (e) { this.fail(e); }
    },
    askShip(w) {
      this.confirm = {title: 'Mark ' + w.no + ' shipped?', label: 'Mark shipped', run: () => this.ship(w),
        text: plural(w.count, 'document') + ' leave ' + (this.init ? this.init.office : 'the office') + ' for ' + w.destName + '. Each becomes Shipped, and normal routing waits until ' + w.destName + ' receives it through Receive shipment.'};
    },
    async ship(w) {
      this.busy = true; this.error = '';
      try { await this.call('ship_ship', {method: 'POST', body: {id: w.id}}); this.confirm = null; await Promise.all([this.loadPack(), this.counts()]); }
      catch (e) { this.confirm = null; this.fail(e); } finally { this.busy = false; }
    },

    /* ---------------------------------------------------------------- 3 · receive, and one waybill */
    async loadRecv() {
      this.recv.loading = true;
      try { this.recv.waybills = (await this.call('ship_incoming')).waybills; }
      catch (e) { this.fail(e); } finally { this.recv.loading = false; }
    },
    async openWb(w) {
      this.wbBusy = true; this.error = '';
      try { this.setWb(await this.call('ship_waybill', {params: {id: w.id}})); }
      catch (e) { this.fail(e); } finally { this.wbBusy = false; }
      this.$nextTick(() => { const el = this.$el.querySelector && this.$el.querySelector('.dm-ship-detail'); if (el && el.scrollIntoView) el.scrollIntoView({behavior: 'smooth', block: 'start'}); });
    },
    setWb(d) {
      this.wb = d; this.remarks = '';
      const m = {};
      for (const i of d.items) if (['SHIPPED', 'MISSING', 'OTHER'].includes(i.state)) m[i.id] = {result: i.state === 'SHIPPED' ? '' : i.state, note: i.state === 'SHIPPED' ? '' : i.resultNote};
      this.marks = m;
    },
    mark(i, result) { this.marks[i.id] = {...(this.marks[i.id] || {note: ''}), result}; },
    markAllReceived() { for (const i of this.openItems) if (i.state === 'SHIPPED' && !(this.marks[i.id] || {}).result) this.mark(i, 'RECEIVED'); },
    async saveResults() {
      if (!this.canSave) return;
      this.wbBusy = true; this.error = ''; this.notice = null;
      const results = this.changed.map(i => ({id: i.id, result: this.marks[i.id].result, note: (this.marks[i.id].note || '').trim()}));
      try {
        const r = await this.call('ship_receive', {method: 'POST', body: {id: this.wb.waybill.id, results, remarks: this.remarks}, quiet: true});
        const t = r.tally;
        this.notice = {tone: r.status === 'RECEIVED' ? 'ok' : 'warn', title: r.no + (r.status === 'RECEIVED' ? ' is fully received' : ' still has documents to confirm'),
          detail: t.RECEIVED + ' received, ' + t.DAMAGED + ' damaged, ' + t.MISSING + ' missing, ' + t.OTHER + ' other.' + (t.RECEIVED + t.DAMAGED ? ' Received documents are now in ' + r.office + ' and route normally.' : ''),
          failed: (r.moved || []).map(m => m.code + ' was moved outside Ship Document (' + m.now + '): its result is recorded, the document was not changed.')};
        this.setWb(r);
        await Promise.all([this.tab === 'receive' ? this.loadRecv() : this.loadList(), this.counts()]);
      } catch (e) { this.fail(e); } finally { this.wbBusy = false; }
    },
    openPendingWaybill() {
      let id = '';
      try { id = sessionStorage.getItem('og-ship-waybill') || ''; sessionStorage.removeItem('og-ship-waybill'); } catch { /* storage off */ }
      if (!/^\d+$/.test(id)) return false;
      this.tab = 'waybills'; this.loadList(); this.openWb({id: +id});
      return true;
    },

    /* ---------------------------------------------------------------- 4 · waybills */
    async loadList(page = 1) {
      this.list.loading = true;
      try { const d = await this.call('ship_waybills', {params: {filter: this.list.filter, q: this.list.q, page}}); Object.assign(this.list, {rows: d.rows, total: d.total, page: d.page, pages: d.pages}); }
      catch (e) { this.fail(e); } finally { this.list.loading = false; }
    },
    setFilter(f) { this.list.filter = f; this.loadList(1); },
    listSearchSoon() { clearTimeout(this._lq); this._lq = setTimeout(() => this.loadList(1), 400); },

    openDoc(code) { try { sessionStorage.setItem('og-open-doc', code); } catch { /* storage off */ } window.dispatchEvent(new CustomEvent('og-open-doc', {detail: code})); },
    when(at) { if (!at) return ''; const d = new Date(String(at).replace(' ', 'T')); return isNaN(d) ? String(at) : d.toLocaleString('en-PH', {month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'}); },
    money, plural,
  },
  template: `
  <section class="dm-ship">
    <div class="page-head"><div><div class="page-icon"><og-icon name="ship"></og-icon></div><h1>Ship Document</h1>
      <p>Send documents to another branch with a liaison officer, under a waybill.<template v-if="init"> Your branch: <b>{{init.branchName}}</b>.</template></p></div></div>
    <div class="db-bar">
      <div class="db-tabs" role="tablist" aria-label="Ship Document">
        <button class="db-tab" role="tab" :aria-selected="tab==='prepare'" :class="{on:tab==='prepare'}" @click="setTab('prepare')">Prepare shipment</button>
        <button class="db-tab" role="tab" :aria-selected="tab==='pack'" :class="{on:tab==='pack'}" @click="setTab('pack')">Pack &amp; ship<span class="n-pill" v-if="init&&init.liaisonCount">{{init.liaisonCount}}</span></button>
        <button class="db-tab" role="tab" :aria-selected="tab==='receive'" :class="{on:tab==='receive'}" @click="setTab('receive')">Receive shipment<span class="n-pill" v-if="init&&init.incomingCount">{{init.incomingCount}}</span></button>
        <button class="db-tab" role="tab" :aria-selected="tab==='waybills'" :class="{on:tab==='waybills'}" @click="setTab('waybills')">Waybills</button>
      </div>
      <div class="db-tools dm-ship-branch small muted" v-if="init">Your branch: <b>{{init.branchName}}</b></div>
    </div>
    <div class="callout warn" v-if="error" role="alert"><og-icon name="alert"></og-icon><div>{{error}}</div></div>
    <div class="dm-notice" :class="notice.tone" v-if="notice" role="status"><og-icon name="check"></og-icon><div class="grow"><b>{{notice.title}}</b><span>{{notice.detail}}</span><span class="dm-notice-fail" v-for="m in notice.failed" :key="m">{{m}}</span></div><button class="btn text sm" @click="notice=null">Dismiss</button></div>

    <!-- ======================================================== 1 · Prepare shipment -->
    <template v-if="tab==='prepare'">
      <div class="card dm-ship-card">
        <div class="dm-cscan-row"><span class="dm-cscan-label">Destination branch</span>
          <div><select v-model="prep.dest" aria-label="Destination branch"><option value="">Choose the branch…</option><option v-for="b in destOptions" :key="b.key" :value="b.key">{{b.name}}</option></select></div></div>
        <div class="dm-cscan-row"><span class="dm-cscan-label">Liaison officer</span>
          <div class="dm-ship-liaison">
            <div class="dm-ship-chosen" v-if="prep.liaison"><b>{{prep.liaison.name}}</b><span class="small muted">{{prep.liaison.office}}</span><button class="btn text sm" @click="prep.liaison=null">Change</button></div>
            <template v-else>
              <input type="search" v-model="prep.lq" @input="peopleSoon" placeholder="Type a name, username or office" aria-label="Liaison officer" autocomplete="off">
              <div class="dm-ship-people" v-if="prep.people.length"><button type="button" v-for="p in prep.people" :key="p.id" @click="chooseLiaison(p)"><b>{{p.name}}</b><span class="small muted">{{p.office}}{{p.me?' · you':''}}</span></button></div>
              <div class="small muted">Any active Tracking System user, in any office. The documents appear in their Pack &amp; ship.</div>
            </template>
          </div></div>
        <div class="dm-cscan-row"><span class="dm-cscan-label">Note</span>
          <div><input v-model="prep.note" maxlength="400" placeholder="Optional — for the liaison and the receiving branch" aria-label="Note"></div></div>
      </div>
      <div class="card dm-ship-card dm-ship-docs">
        <div class="dm-cscan-head"><strong>Documents in {{init?init.office:'your office'}}</strong><span class="small muted">held now and not in shipping</span><span style="flex:1"></span>
          <input type="search" class="dm-ship-find" v-model="prep.q" @input="prepSearchSoon" placeholder="Tracking no., purpose, payee" aria-label="Search documents"></div>
        <label class="check small dm-ship-all" v-if="prep.docs.length"><input type="checkbox" :checked="allPicked" @change="pickAll($event.target.checked)"> Select all {{prep.docs.length}}</label>
        <label class="dm-ship-row pick" v-for="d in prep.docs" :key="d.kind+d.id" :class="{on:prep.picked.includes(d.code)}">
          <input type="checkbox" :value="d.code" v-model="prep.picked" :aria-label="'Select '+d.code">
          <span class="dm-ship-what"><span class="track-code num">{{d.code}}</span><span class="small muted">{{d.type}}</span></span>
          <span class="dm-ship-desc">{{d.purpose||'—'}}<small v-if="d.payee">{{d.payee}}</small></span>
          <span class="dm-ship-amt num">{{money(d.amount)}}</span>
        </label>
        <p class="empty left small" v-if="!prep.loading&&!prep.docs.length">{{prep.q?'No document matches.':'Nothing to ship: documents appear here once your office receives them.'}}</p>
        <div class="dm-cscan-foot"><span class="small muted" v-if="init&&prep.picked.length>init.max">Tag up to {{init.max}} at a time.</span><span style="flex:1"></span>
          <button class="btn primary" :disabled="!canTag" @click="tag">{{busy?'Tagging…':tagLabel}}</button></div>
      </div>
      <div class="card dm-ship-card dm-ship-tagged">
        <div class="dm-cscan-head"><strong>Tagged by {{init?init.office:'your office'}}</strong><span class="small muted">waiting for the liaison officer</span></div>
        <div class="dm-ship-row" v-for="it in prep.tagged" :key="it.id">
          <span class="dm-ship-what"><button type="button" class="track-code num dm-ship-code" @click="openDoc(it.code)">{{it.code}}</button><span class="dm-ship-st" :class="'t-'+STATE_TONE[it.state]">{{STATE[it.state]}}</span></span>
          <span class="dm-ship-desc">To {{it.destName}}<small>Liaison officer {{it.liaison}}<template v-if="it.waybill"> · {{it.waybill}}</template></small><small class="dm-ship-moved" v-if="it.moved">moved outside Ship Document ({{it.moved}})</small></span>
          <span class="dm-ship-act"><button class="btn sm" v-if="it.state==='FOR_SHIPPING'" :disabled="busy" @click="untag(it)">Remove</button></span>
        </div>
        <p class="empty left small" v-if="!prep.tagged.length">Nothing tagged yet.</p>
      </div>
    </template>

    <!-- ======================================================== 2 · Pack & ship -->
    <template v-if="tab==='pack'">
      <div class="card dm-ship-card">
        <form class="dm-cscan-input" @submit.prevent="scan">
          <select v-model="pack.package" aria-label="Package for a new waybill"><option v-for="p in (init?init.packages:['Envelope'])" :key="p" :value="p">{{p}}</option></select>
          <input ref="scanBox" v-model="pack.code" placeholder="Scan or type a tracking number tagged to you, then Enter" autocomplete="off" aria-label="Tracking number">
          <button class="btn primary" :disabled="!pack.code.trim()||busy">Add to waybill</button></form>
        <p class="small muted">Each document goes into the open waybill for its destination. A new waybill takes the package chosen here.</p>
        <div class="dm-cscan-log" v-if="pack.log.length">
          <div class="dm-cscan-item" v-for="(x,i) in pack.log" :key="i" :class="x.ok?'ok':'bad'"><span class="dm-cscan-ic">{{x.ok?'✓':'×'}}</span><span class="track-code num">{{x.code}}</span><span class="dm-cscan-msg" :title="x.message">{{x.message}}</span><span class="small faint">{{x.time}}</span></div>
        </div>
      </div>
      <div class="dm-ship-slips" v-if="pack.waybills.length">
        <article class="dm-wb" v-for="w in pack.waybills" :key="w.id" :class="'st-'+WB_TONE[w.status]">
          <header class="dm-wb-top"><span class="dm-wb-no num">{{w.no}}</span><span class="dm-ship-st" :class="'t-'+WB_TONE[w.status]">{{WB_STATUS[w.status]}}</span></header>
          <div class="dm-wb-route"><span class="dm-wb-end"><small>From</small><b>{{w.originName}}</b></span><span class="dm-wb-sea" aria-hidden="true"><og-icon name="ship"></og-icon></span><span class="dm-wb-end to"><small>To</small><b>{{w.destName}}</b></span></div>
          <dl class="dm-wb-meta"><div><dt>Liaison officer</dt><dd>{{w.liaison}}</dd></div><div><dt>Package</dt><dd><select :value="w.package" @change="setPackage(w,$event.target.value)" :aria-label="'Package of '+w.no"><option v-for="p in (init?init.packages:[w.package])" :key="p" :value="p">{{p}}</option></select></dd></div><div><dt>Documents</dt><dd class="num">{{w.count}}</dd></div></dl>
          <div class="dm-wb-items">
            <div class="dm-ship-row" v-for="it in itemsOf(w)" :key="it.id"><span class="dm-ship-what"><button type="button" class="track-code num dm-ship-code" @click="openDoc(it.code)">{{it.code}}</button></span>
              <span class="dm-ship-desc">{{it.purpose||it.type}}<small>From {{it.taggedOffice}}</small><small class="dm-ship-moved" v-if="it.moved">moved outside Ship Document ({{it.moved}})</small></span>
              <span class="dm-ship-act"><button class="btn text sm" :disabled="busy" @click="unpack(it)">Take out</button></span></div>
          </div>
          <footer class="dm-wb-foot"><button class="btn primary" :disabled="busy||!w.count" @click="askShip(w)"><og-icon name="ship" class="sm"></og-icon>Mark shipped</button></footer>
        </article>
      </div>
      <div class="card dm-ship-card dm-ship-mine">
        <div class="dm-cscan-head"><strong>Tagged to you</strong><span class="small muted">scan each one into its waybill</span></div>
        <template v-for="[dest, list] in packGroups" :key="dest">
          <div class="dm-ship-group">To {{dest}}</div>
          <div class="dm-ship-row" v-for="it in list" :key="it.id"><span class="dm-ship-what"><button type="button" class="track-code num dm-ship-code" @click="openDoc(it.code)">{{it.code}}</button></span>
            <span class="dm-ship-desc">{{it.purpose||it.type}}<small>Tagged by {{it.taggedOffice}} · {{when(it.taggedAt)}}</small><small class="dm-ship-moved" v-if="it.moved">moved outside Ship Document ({{it.moved}})</small></span>
            <span class="dm-ship-act"><button class="btn text sm" :disabled="busy" @click="untag(it)">Remove</button></span></div>
        </template>
        <p class="empty left small" v-if="!pack.loading&&!packGroups.length">No document is waiting for you. When an office tags one to you as liaison officer, it appears here.</p>
      </div>
      <div class="card dm-ship-card" v-if="pack.recent.length">
        <div class="dm-cscan-head"><strong>Your recent waybills</strong></div>
        <div class="dm-ship-row dm-click" v-for="w in pack.recent" :key="w.id" @click="tab='waybills';loadList();openWb(w)"><span class="dm-ship-what"><span class="num dm-ship-wbno">{{w.no}}</span></span>
          <span class="dm-ship-desc">To {{w.destName}}<small>{{plural(w.count,'document')}} · left {{when(w.shippedAt)}}</small></span><span class="dm-ship-st" :class="'t-'+WB_TONE[w.status]">{{WB_STATUS[w.status]}}</span></div>
      </div>
    </template>

    <!-- ======================================================== 3 · Receive shipment -->
    <template v-if="tab==='receive'">
      <p class="small muted dm-ship-lead" v-if="init">Waybills on their way to {{init.branchName}}. Open one and confirm each document as it is handed over.</p>
      <div class="dm-ship-slips">
        <article class="dm-wb dm-click" v-for="w in recv.waybills" :key="w.id" :class="['st-'+WB_TONE[w.status], {on:wb&&wb.waybill.id===w.id}]" tabindex="0" @click="openWb(w)" @keydown.enter="openWb(w)">
          <header class="dm-wb-top"><span class="dm-wb-no num">{{w.no}}</span><span class="dm-ship-st" :class="'t-'+WB_TONE[w.status]">{{WB_STATUS[w.status]}}</span></header>
          <div class="dm-wb-route"><span class="dm-wb-end"><small>From</small><b>{{w.originName}}</b></span><span class="dm-wb-sea" aria-hidden="true"><og-icon name="ship"></og-icon></span><span class="dm-wb-end to"><small>To</small><b>{{w.destName}}</b></span></div>
          <dl class="dm-wb-meta"><div><dt>Liaison officer</dt><dd>{{w.liaison}}</dd></div><div><dt>Package</dt><dd>{{w.package}}</dd></div><div><dt>Documents</dt><dd class="num">{{w.count}}</dd></div><div><dt>Left</dt><dd>{{when(w.shippedAt)}}</dd></div></dl>
        </article>
      </div>
      <p class="empty left small" v-if="!recv.loading&&!recv.waybills.length">No waybill is on its way to your branch.</p>
    </template>

    <!-- ======================================================== 4 · Waybills -->
    <template v-if="tab==='waybills'">
      <div class="dm-ship-bar">
        <div class="filter-chips dm-chips-left"><button class="chip" v-for="f in FILTERS" :key="f[0]" :class="{on:list.filter===f[0]}" @click="setFilter(f[0])">{{f[1]}}</button></div>
        <input type="search" class="dm-ship-find" v-model="list.q" @input="listSearchSoon" placeholder="Waybill, liaison or tracking no." aria-label="Search waybills">
      </div>
      <div class="card dm-ship-card dm-ship-wbl">
        <div class="db-count">{{list.loading?'Loading…':plural(list.total,'waybill')}}</div>
        <div class="dm-ship-row dm-click" v-for="w in list.rows" :key="w.id" :class="{on:wb&&wb.waybill.id===w.id}" tabindex="0" @click="openWb(w)" @keydown.enter="openWb(w)">
          <span class="dm-ship-what"><span class="num dm-ship-wbno">{{w.no}}</span><span class="small muted">{{plural(w.count,'document')}}</span></span>
          <span class="dm-ship-desc">{{w.originName}} to {{w.destName}}<small>Liaison officer {{w.liaison}} · {{w.shippedAt?'left '+when(w.shippedAt):'made '+when(w.createdAt)}}</small></span>
          <span class="dm-ship-st" :class="'t-'+WB_TONE[w.status]">{{WB_STATUS[w.status]}}</span></div>
        <p class="empty left small" v-if="!list.loading&&!list.rows.length">No waybill matches.</p>
        <div class="dm-cscan-foot" v-if="list.pages>1"><button class="btn sm" :disabled="list.loading||list.page<=1" @click="loadList(list.page-1)">Previous</button>
          <span class="small muted">Page {{list.page}} of {{list.pages}}</span><button class="btn sm" :disabled="list.loading||list.page>=list.pages" @click="loadList(list.page+1)">Next</button></div>
      </div>
    </template>

    <!-- ======================================================== one waybill (Receive shipment and Waybills) -->
    <section class="card dm-ship-card dm-ship-detail" v-if="wb&&(tab==='receive'||tab==='waybills')" aria-label="Waybill">
      <div class="dm-cscan-head"><strong class="num">{{wb.waybill.no}}</strong><span class="dm-ship-st" :class="'t-'+WB_TONE[wb.waybill.status]">{{WB_STATUS[wb.waybill.status]}}</span><span style="flex:1"></span><button class="btn text sm" @click="wb=null">Close</button></div>
      <p class="small muted">{{wb.waybill.originName}} to {{wb.waybill.destName}} · liaison officer {{wb.waybill.liaison}} · {{wb.waybill.package}}<template v-if="wb.waybill.shippedAt"> · left {{when(wb.waybill.shippedAt)}}</template><template v-if="wb.waybill.receivedAt"> · first checked {{when(wb.waybill.receivedAt)}} by {{wb.waybill.receivedBy}}</template></p>
      <div class="dm-ship-recv" v-if="openItems.length">
        <div class="dm-ship-group">{{wb.canReceive?'Confirm each document':'Not yet confirmed'}}<button class="btn text sm" v-if="wb.canReceive&&unmarked" @click="markAllReceived">Mark the rest received</button></div>
        <div class="dm-ship-row recv" v-for="it in openItems" :key="it.id">
          <span class="dm-ship-what"><button type="button" class="track-code num dm-ship-code" @click="openDoc(it.code)">{{it.code}}</button><span class="small muted">{{it.type}}</span></span>
          <span class="dm-ship-desc">{{it.purpose||'—'}}<small>From {{it.taggedOffice}}</small><small class="dm-ship-moved" v-if="it.moved">moved outside Ship Document ({{it.moved}}) — your result is recorded, the document is not changed</small></span>
          <span class="dm-ship-res" v-if="wb.canReceive">
            <span class="dm-ship-seg" role="radiogroup" :aria-label="'Result for '+it.code"><button type="button" role="radio" v-for="r in RESULTS" :key="r[0]" :aria-checked="(marks[it.id]||{}).result===r[0]" :class="['r-'+r[0].toLowerCase(), {on:(marks[it.id]||{}).result===r[0]}]" @click="mark(it,r[0])">{{r[1]}}</button></span>
            <input v-if="['DAMAGED','MISSING','OTHER'].includes((marks[it.id]||{}).result)" v-model="marks[it.id].note" maxlength="400" :placeholder="(marks[it.id]||{}).result==='OTHER'?'Describe the discrepancy (required)':'Note (optional)'" :aria-label="'Note for '+it.code">
          </span>
          <span class="dm-ship-st" v-else :class="'t-'+STATE_TONE[it.state]">{{STATE[it.state]}}</span>
        </div>
        <template v-if="wb.canReceive">
          <textarea v-model="remarks" rows="2" maxlength="1000" placeholder="Remarks on this delivery (optional)" aria-label="Remarks"></textarea>
          <div class="dm-cscan-foot"><span class="small muted" v-if="unmarked">{{plural(unmarked,'document')}} without a result.</span><span class="small muted" v-else-if="noteMissing">Describe each discrepancy marked Other.</span><span style="flex:1"></span>
            <button class="btn primary" :disabled="!canSave" @click="saveResults">{{wbBusy?'Saving…':'Save results'}}</button></div>
        </template>
      </div>
      <div class="dm-ship-row" v-for="it in doneItems" :key="it.id">
        <span class="dm-ship-what"><button type="button" class="track-code num dm-ship-code" @click="openDoc(it.code)">{{it.code}}</button></span>
        <span class="dm-ship-desc">{{it.purpose||it.type}}<small>From {{it.taggedOffice}}<template v-if="it.resultBy"> · checked by {{it.resultBy}} {{when(it.resultAt)}}</template></small><small v-if="it.resultNote">{{it.resultNote}}</small></span>
        <span class="dm-ship-st" :class="'t-'+STATE_TONE[it.state]">{{STATE[it.state]}}</span></div>
      <pre class="dm-ship-log small" v-if="wb.waybill.remarks">{{wb.waybill.remarks}}</pre>
      <div class="dm-cscan-foot" v-if="wb.canShip"><span style="flex:1"></span><button class="btn primary" :disabled="busy" @click="askShip(wb.waybill)"><og-icon name="ship" class="sm"></og-icon>Mark shipped</button></div>
    </section>

    <div v-if="confirm" class="modal-backdrop" @mousedown.self="confirm=null" @keydown.esc.prevent.stop="confirm=null">
      <div class="modal" role="dialog" aria-modal="true" :aria-label="confirm.title">
        <div class="modal-head"><div><h2>{{confirm.title}}</h2></div><button class="btn icon ghost" @click="confirm=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
        <div class="modal-body"><p>{{confirm.text}}</p>
          <div class="modal-foot" style="margin:6px -20px -16px"><button type="button" class="btn" @click="confirm=null" :disabled="busy">Cancel</button><button type="button" class="btn primary" :disabled="busy" @click="confirm.run()">{{busy?'Working…':confirm.label}}</button></div></div>
      </div>
    </div>
  </section>`,
};
component.data = (orig => function () { return {...orig.call(this), STATE, STATE_TONE, WB_STATUS, WB_TONE, RESULTS, FILTERS}; })(component.data);

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-dmts-ship', component));
})();
