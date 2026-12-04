'use strict';
/*
 * Office Memos (v4.15.0) - the Home card (og-memo-card, top of Home's right column, above Announcements) and the Memos page (og-memos, view 'memos').
 * Everyone sees the memos addressed to them (all employees, or their office), opens the signed PDF and presses "I have read this".
 * People with the module right "Post office memos" post memos in the name of their own office, correct the details, withdraw them
 * and see who has read them (Read report, printable and as CSV). Data: memos/api.php and memos/file.php (app/memos.php).
 * Text is shown as text (Vue escapes it), never as HTML.
 */
(() => {
const API = 'memos/api.php';
const DOT = '\u00b7';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16); }));
async function call(csrf, action, {method = 'GET', params = {}, body = null, raw = null} = {}) {
  const headers = {Accept:'application/json', 'X-CSRF-Token':csrf || ''};
  const opts = {method, credentials:'same-origin', cache:'no-store', headers};
  let q = {action, ...params};
  if (raw !== null) { headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
  else if (method !== 'GET') { headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({csrf, action, ...body}); q = {action}; }
  let res; try { res = await fetch(API + '?' + new URLSearchParams(q), opts); } catch (e) { throw new Error('The server did not answer. Check the connection.'); }
  let j = null; try { j = await res.json(); } catch (e) { /* not JSON */ }
  if (!j) throw new Error(res.status === 413 ? 'The file is too large.' : 'The server did not answer (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.');
  if (!j.success) throw Object.assign(new Error(j.message || 'That did not work.'), {status:res.status});
  return j;
}
const day = s => { if (!s) return ''; const [y, m, d] = s.split('-').map(Number); return MON[m - 1] + ' ' + d + ', ' + y; };
const shortDay = s => { if (!s) return ''; const [y, m, d] = s.split('-').map(Number); return MON[m - 1] + ' ' + d + (y !== new Date().getFullYear() ? ', ' + y : ''); };
const when = iso => { const t = Date.parse(iso); return t ? new Date(t).toLocaleString('en-PH', {month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit', timeZone:'Asia/Manila'}) : ''; };
const size = n => n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
const fileUrl = (f, dl) => 'memos/file.php?id=' + encodeURIComponent(f.id) + (dl ? '&dl=1' : '');
const label = m => m.typeLabel + ' No. ' + m.no;

/* ================================================================ Home card */
const CARD = `
<section class="pt-panel mm-card" aria-labelledby="mm-card-h" v-if="d&&d.available&&(d.items.length||d.canPost)">
  <div class="pt-panel-head"><h2 id="mm-card-h">Office issuances</h2><span class="badge b-err" v-if="d.unreadCount" :title="d.unreadCount+' not yet marked as read'">{{d.unreadCount}}<span class="sr-only"> unread</span></span>
    <span class="grow"></span><button class="btn text sm" @click="$emit('go','memos')">View all</button></div>
  <button class="pt-row mm-row" v-for="m in d.items" :key="m.id" @click="open(m)" :class="{unread:m.unread}">
    <span class="mm-dot" :class="{on:m.unread}" aria-hidden="true"></span>
    <span class="pt-main"><span class="pt-title mm-subj">{{m.subject}}</span>
      <span class="pt-sub">{{m.typeLabel}} No. {{m.no}} ${DOT} {{m.office}} ${DOT} {{shortDay(m.issuedOn)}}<template v-if="m.unread"><span class="sr-only">, not yet read</span></template></span></span>
    <og-icon v-if="m.pinned" name="pin" class="sm mm-pin" title="Pinned"></og-icon>
  </button>
  <p class="pt-empty" v-if="!d.items.length">No issuances for your office yet.</p>
</section>
<p class="pt-empty pt-err mm-card-err" role="alert" v-else-if="err">{{err}} <button class="btn text sm" @click="load">Try again</button></p>`;
const card = {
  props: {csrf:String},
  emits: ['go', 'fail'],
  template: CARD,
  data: () => ({d:null, err:''}),
  mounted(){ this.load(); window.addEventListener('og-memos-changed', this.load); },
  unmounted(){ window.removeEventListener('og-memos-changed', this.load); },
  methods: {
    shortDay,
    async load(){ this.err = ''; try { this.d = (await call(this.csrf, 'card')).data; } catch (e) { this.d = null; this.err = 'Office issuances could not be loaded.'; } },
    open(m){ sessionStorage.setItem('og-memo', String(m.id)); this.$emit('go', 'memos'); },
  },
};

/* ================================================================ Memos page */
const PAGE = `
<div class="mm-page" :class="{'has-detail':!!cur}">
  <div class="mm-list-col">
    <div class="mm-head">
      <div><h1 class="mm-h1">Office issuances</h1><p class="small muted">Official issuances addressed to you or your office. Open the PDF, then press <b>I have read this</b>.</p></div>
      <button v-if="L&&L.canPost" class="btn primary" @click="startPost"><og-icon name="plus" class="sm"></og-icon>Post issuance</button>
    </div>
    <p class="mm-setup" role="alert" v-if="L&&!L.available">Office issuances are not set up yet. Ask IT to run database script 076.</p>
    <form class="mm-filters" v-if="L&&L.available" @submit.prevent="load(1)" role="search">
      <label class="mm-search"><span class="sr-only">Search issuances</span><og-icon name="search" class="sm"></og-icon><input type="search" v-model.trim="f.q" placeholder="Number, subject or signatory" maxlength="100" @search="load(1)"></label>
      <label><span class="sr-only">Type</span><select v-model="f.type" @change="load(1)"><option value="">All types</option><option v-for="t in L.types" :key="t.key" :value="t.key">{{t.label}}</option></select></label>
      <label><span class="sr-only">Year</span><select v-model="f.year" @change="load(1)"><option value="">All years</option><option v-for="y in L.years" :key="y" :value="String(y)">{{y}}</option></select></label>
      <label><span class="sr-only">Issuing office</span><select v-model="f.office" @change="load(1)"><option value="">All offices</option><option v-for="o in L.issuers" :key="o" :value="o">{{o}}</option></select></label>
      <label class="mm-check"><input type="checkbox" v-model="f.unread" @change="load(1)"> Unread only</label>
    </form>
    <div class="mm-list" v-if="L&&L.available" aria-live="polite" :aria-busy="busy?'true':null">
      <button class="mm-item" v-for="m in L.items" :key="m.id" @click="openMemo(m.id)" :class="{on:cur&&cur.id===m.id, unread:m.unread, expired:m.expired}" :aria-current="cur&&cur.id===m.id?'true':null">
        <span class="mm-dot" :class="{on:m.unread}" aria-hidden="true"></span>
        <span class="mm-item-main"><span class="mm-item-top"><b>{{m.typeLabel}} No. {{m.no}}</b><og-icon v-if="m.pinned" name="pin" class="sm mm-pin"></og-icon></span>
          <span class="mm-item-subj">{{m.subject}}</span>
          <span class="small muted">{{m.office}} ${DOT} {{day(m.issuedOn)}}<template v-if="m.dueOn"> ${DOT} Deadline {{day(m.dueOn)}}</template><template v-if="m.unread"> ${DOT} <span class="mm-unread-t">Not yet read</span></template></span></span>
      </button>
      <div class="mm-empty" v-if="!L.items.length&&!busy">
        <p v-if="anyFilter">No issuances match these filters. <button class="btn text sm" @click="clearFilters">Clear filters</button></p>
        <p v-else>No issuances for your office yet. New issuances will show here and on Home.</p>
      </div>
      <div class="mm-pager" v-if="L.total>L.pageSize">
        <button class="btn sm" :disabled="L.page<=1||busy" @click="load(L.page-1)">Previous</button>
        <span class="small muted">{{(L.page-1)*L.pageSize+1}}-{{Math.min(L.total,L.page*L.pageSize)}} of {{L.total}}</span>
        <button class="btn sm" :disabled="L.page*L.pageSize>=L.total||busy" @click="load(L.page+1)">Next</button>
      </div>
    </div>
    <p class="pt-err" role="alert" v-if="listErr">{{listErr}} <button class="btn text sm" @click="load()">Try again</button></p>
  </div>

  <article class="mm-detail" v-if="cur" aria-labelledby="mm-d-h" ref="detail" tabindex="-1">
    <div class="mm-d-top">
      <button class="btn text sm mm-back" @click="closeMemo"><og-icon name="left" class="sm"></og-icon>All issuances</button>
      <div class="mm-d-actions" v-if="cur.canManage">
        <button class="btn sm outlined" @click="openReport">Read report</button>
        <button class="btn sm" @click="startEdit">Correct details</button>
        <button class="btn sm danger-text" @click="confirmWithdraw=true">Withdraw issuance</button>
      </div>
    </div>
    <p class="mm-d-kind">{{cur.typeLabel}} No. {{cur.no}}</p>
    <h2 id="mm-d-h" class="mm-d-subj">{{cur.subject}}</h2>
    <dl class="mm-facts">
      <div><dt>Issued by</dt><dd>{{cur.office}}</dd></div>
      <div><dt>Signed by</dt><dd>{{cur.signedBy}}</dd></div>
      <div><dt>Date issued</dt><dd>{{day(cur.issuedOn)}}</dd></div>
      <div v-if="cur.effectiveOn"><dt>Effective</dt><dd>{{day(cur.effectiveOn)}}</dd></div>
      <div v-if="cur.dueOn"><dt>Deadline</dt><dd class="mm-due">{{day(cur.dueOn)}}</dd></div>
      <div><dt>For</dt><dd>{{cur.forAll?'All employees':cur.targets.join(', ')}}</dd></div>
    </dl>
    <p class="mm-summary" v-if="cur.summary">{{cur.summary}}</p>
    <div class="mm-read">
      <p v-if="cur.readAt" class="mm-read-done"><og-icon name="check" class="sm"></og-icon>You marked this as read on {{when(cur.readAt)}}.</p>
      <button v-else class="btn primary" :disabled="busy" @click="markRead"><og-icon name="check" class="sm"></og-icon>I have read this</button>
    </div>
    <div class="mm-file" v-if="cur.file">
      <div class="mm-file-row"><og-icon name="file"></og-icon><span class="mm-file-n">{{cur.file.name}}<small class="muted"> ${DOT} {{size(cur.file.size)}}</small></span>
        <a class="btn sm" :href="fileUrl(cur.file)" target="_blank" rel="noopener">Open PDF</a>
        <a class="btn sm" :href="fileUrl(cur.file,true)" download><og-icon name="download" class="sm"></og-icon>Download PDF</a></div>
      <iframe v-if="wide" class="mm-pdf" :src="fileUrl(cur.file)" :title="'PDF of '+cur.typeLabel+' No. '+cur.no"></iframe>
    </div>
    <p class="small muted mm-posted">Posted {{when(cur.postedAt)}} by {{cur.postedBy}}<template v-if="cur.updatedAt">. Details corrected {{when(cur.updatedAt)}}</template>.</p>
  </article>
  <div class="mm-detail mm-detail-empty" v-else-if="wide&&L&&L.available&&L.items.length"><p class="muted">Choose an issuance to read it.</p></div>

  <!-- Post issuance / Correct details -->
  <div class="modal-backdrop" v-if="form" @click.self="closeForm">
    <form class="modal mm-form" role="dialog" aria-modal="true" aria-labelledby="mm-f-h" @submit.prevent="saveForm">
      <div class="modal-head"><div><h2 id="mm-f-h">{{form.id?'Correct issuance details':'Post issuance'}}</h2>
        <div class="sub" v-if="!form.id">Issued in the name of {{meta.myOffice}}. Type, number, who it is for and the PDF cannot be changed after posting.</div>
        <div class="sub" v-else>{{label(cur)}}. To change the type, number, who it is for or the PDF, withdraw this issuance and post it again.</div></div>
        <button type="button" class="btn ghost icon" @click="closeForm" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <div class="mm-grid" v-if="!form.id">
          <label class="field">Type<select v-model="form.type" required><option v-for="t in meta.types" :key="t.key" :value="t.key">{{t.label}}</option></select></label>
          <label class="field">Number<input v-model.trim="form.no" required maxlength="60" placeholder="As printed, e.g. 2026-112"></label>
        </div>
        <label class="field">Subject<input v-model="form.subject" required minlength="3" maxlength="300"></label>
        <label class="field">Short summary <small class="muted">(optional)</small><textarea v-model="form.summary" maxlength="1000" rows="3" placeholder="What employees need to know or do"></textarea></label>
        <div class="mm-grid">
          <label class="field">Signed by<input v-model="form.signedBy" required minlength="2" maxlength="150" placeholder="Name and position"></label>
          <label class="field">Date issued<input type="date" v-model="form.issuedOn" required :max="meta.today"></label>
          <label class="field">Effective <small class="muted">(optional)</small><input type="date" v-model="form.effectiveOn"></label>
          <label class="field">Deadline <small class="muted">(optional)</small><input type="date" v-model="form.dueOn"></label>
          <label class="field">Take it off Home on <small class="muted">(optional)</small><input type="date" v-model="form.expiresOn" :min="form.issuedOn"></label>
          <label class="field mm-check mm-pin-opt"><span><input type="checkbox" v-model="form.pinned"> Pin to the top of Home</span></label>
        </div>
        <fieldset class="mm-aud" v-if="!form.id"><legend>For</legend>
          <label class="mm-check"><input type="radio" :value="true" v-model="form.forAll"> All employees</label>
          <label class="mm-check"><input type="radio" :value="false" v-model="form.forAll"> Selected offices</label>
          <div class="mm-offices" v-if="!form.forAll">
            <input type="search" v-model.trim="offQ" placeholder="Find an office" aria-label="Find an office">
            <div class="mm-off-list" role="group" aria-label="Offices">
              <label class="mm-check" v-for="o in shownOffices" :key="o.ab"><input type="checkbox" :value="o.ab" v-model="form.offices"> <b>{{o.ab}}</b> <span class="muted" v-if="o.name!==o.ab">{{o.name}}</span></label>
            </div>
            <p class="small muted">{{form.offices.length}} office{{form.offices.length===1?'':'s'}} chosen<template v-if="form.offices.length">: {{form.offices.join(', ')}}</template></p>
          </div>
        </fieldset>
        <div class="mm-upload" v-if="!form.id">
          <span class="field-l">Signed issuance (PDF, up to {{Math.round(meta.fileLimit/1048576)}} MB)</span>
          <div v-if="form.file" class="mm-file-row"><og-icon name="file"></og-icon><span class="mm-file-n">{{form.file.name}}<small class="muted"> ${DOT} {{size(form.file.size)}}</small></span>
            <a class="btn sm" :href="fileUrl(form.file)" target="_blank" rel="noopener">Check it</a><button type="button" class="btn sm" @click="form.file=null">Choose another</button></div>
          <div v-else-if="up" class="mm-progress" role="progressbar" :aria-valuenow="up.pct" aria-valuemin="0" aria-valuemax="100"><span :style="{width:up.pct+'%'}"></span><small>Uploading {{up.name}}... {{up.pct}}%</small></div>
          <label v-else class="btn outlined mm-pick"><og-icon name="upload" class="sm"></og-icon>Choose PDF<input type="file" accept="application/pdf,.pdf" class="sr-only" @change="pickFile"></label>
        </div>
        <p class="mm-form-err" role="alert" v-if="formErr">{{formErr}}</p>
      </div>
      <div class="modal-foot"><button type="button" class="btn" @click="closeForm">Cancel</button>
        <button type="submit" class="btn primary" :disabled="busy||!!up||(!form.id&&!form.file)">{{busy?'Saving...':form.id?'Save corrections':'Post issuance'}}</button></div>
    </form>
  </div>

  <!-- Withdraw -->
  <div class="modal-backdrop" v-if="confirmWithdraw&&cur" @click.self="confirmWithdraw=false">
    <div class="modal" role="alertdialog" aria-modal="true" aria-labelledby="mm-w-h">
      <div class="modal-head"><div><h2 id="mm-w-h">Withdraw {{label(cur)}}?</h2></div></div>
      <div class="modal-body"><p>Employees will no longer see it, on Home or in Office issuances. Who has read it stays on record. To fix a wrong number or PDF, post it again after withdrawing.</p></div>
      <div class="modal-foot"><button class="btn" @click="confirmWithdraw=false">Keep issuance</button><button class="btn danger" :disabled="busy" @click="withdraw">Withdraw issuance</button></div>
    </div>
  </div>

  <!-- Read report -->
  <div class="modal-backdrop mm-report-wrap" v-if="report" @click.self="report=null">
    <div class="modal mm-report" role="dialog" aria-modal="true" aria-labelledby="mm-r-h">
      <div class="modal-head"><div><h2 id="mm-r-h">Who has read it</h2><div class="sub">{{report.memo.typeLabel}} No. {{report.memo.no}} ${DOT} {{report.memo.subject}}</div></div>
        <button type="button" class="btn ghost icon mm-noprint" @click="report=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <p class="mm-r-sum"><b>{{report.read}}</b> of <b>{{report.addressed}}</b> people it is addressed to have read it ({{pct(report.read,report.addressed)}}%).<template v-if="report.readOutside"> {{report.readOutside}} other {{report.readOutside===1?'person':'people'}} also marked it as read.</template></p>
        <div class="mm-noprint mm-r-tools"><label class="mm-check"><input type="checkbox" v-model="onlyUnread"> Show only people who have not read it</label>
          <span class="grow"></span><button class="btn sm" @click="csv">Download CSV</button><button class="btn sm" @click="print">Print</button></div>
        <section v-for="g in report.offices" :key="g.office" class="mm-r-office">
          <h3>{{g.office}} <span class="muted small">{{g.read}} of {{g.addressed}} read</span></h3>
          <table class="mm-r-table"><thead><tr><th scope="col">Name</th><th scope="col">Read on</th></tr></thead>
            <tbody><tr v-for="p in (onlyUnread?g.people.filter(x=>!x.readAt):g.people)" :key="p.id" :class="{unread:!p.readAt}"><td>{{p.name}}</td><td>{{p.readAt?when(p.readAt):'Not yet'}}</td></tr></tbody></table>
        </section>
        <p v-if="!report.offices.length" class="muted">Nobody with an active account is in the offices this issuance is for.</p>
      </div>
    </div>
  </div>
</div>`;
const page = {
  props: {csrf:String, user:Object},
  emits: ['toast', 'fail'],
  template: PAGE,
  data: () => ({L:null, f:{q:'', type:'', year:'', office:'', unread:false}, busy:false, listErr:'', cur:null, wide:true, meta:{types:[], offices:[], myOffice:'', partBytes:49152, fileLimit:10485760, today:''},
    form:null, formErr:'', up:null, offQ:'', confirmWithdraw:false, report:null, onlyUnread:false}),
  computed: {
    anyFilter(){ return !!(this.f.q || this.f.type || this.f.year || this.f.office || this.f.unread); },
    shownOffices(){ const q = this.offQ.toUpperCase(); return this.meta.offices.filter(o => !q || o.ab.includes(q) || o.name.toUpperCase().includes(q) || this.form.offices.includes(o.ab)); },
  },
  mounted(){
    this.mq = window.matchMedia('(min-width: 900px)'); this.wide = this.mq.matches; this.onMq = e => { this.wide = e.matches; }; this.mq.addEventListener('change', this.onMq);
    window.addEventListener('og-open-memo', this.fromStorage); window.addEventListener('keydown', this.onKey);
    this.load(1).then(this.fromStorage);
  },
  unmounted(){ this.mq.removeEventListener('change', this.onMq); window.removeEventListener('og-open-memo', this.fromStorage); window.removeEventListener('keydown', this.onKey); },
  watch: {
    form(v, o){ if (v && !o) this.focusModal(); else if (!v && o) this.focusBack(); },
    report(v, o){ if (v && !o) this.focusModal(); else if (!v && o) this.focusBack(); },
    confirmWithdraw(v){ if (v) this.focusModal(); else this.focusBack(); },
  },
  methods: {
    day, when, size, fileUrl, label,
    pct(a, b){ return b ? Math.round(a * 100 / b) : 0; },
    /** A dialog opened: focus its first field (or button), so the keyboard and Escape work inside it. */
    focusModal(){ this.$nextTick(() => { const all = this.$el.querySelectorAll('.modal'); const m = all[all.length - 1]; if (!m) return;
      const el = m.querySelector('input:not([type=hidden]):not(.sr-only):not([type=radio]), select, textarea, .modal-foot .btn, button'); if (el) el.focus(); }); },
    focusBack(){ this.$nextTick(() => { if (document.activeElement && document.activeElement !== document.body && this.$el.contains(document.activeElement)) return; const el = this.$refs.detail; if (el) el.focus({preventScroll:true}); }); },
    /** Escape closes the dialog on top (the withdraw question, the read report, then the form). */
    onKey(e){ if (e.key !== 'Escape') return; if (this.confirmWithdraw) { this.confirmWithdraw = false; e.preventDefault(); } else if (this.report) { this.report = null; e.preventDefault(); } else if (this.form) { this.closeForm(); e.preventDefault(); } },
    fromStorage(){ const id = sessionStorage.getItem('og-memo'); if (id) { sessionStorage.removeItem('og-memo'); this.openMemo(+id); } },
    async load(p){ this.busy = true; this.listErr = '';
      const params = {page:p || (this.L && this.L.page) || 1}; for (const k of ['q', 'type', 'year', 'office']) if (this.f[k]) params[k] = this.f[k]; if (this.f.unread) params.unread = 1;
      try { this.L = (await call(this.csrf, 'list', {params})).data; } catch (e) { this.listErr = e.message; } finally { this.busy = false; } },
    clearFilters(){ this.f = {q:'', type:'', year:'', office:'', unread:false}; this.load(1); },
    async openMemo(id){ this.busy = true;
      try { this.cur = (await call(this.csrf, 'get', {params:{id}})).data; this.$nextTick(() => { const el = this.$refs.detail; if (el) { el.focus({preventScroll:true}); if (!this.wide) el.scrollIntoView({block:'start'}); } }); }
      catch (e) { this.$emit('fail', e.status === 404 ? new Error('This issuance is not available to you. It may have been withdrawn.') : e); } finally { this.busy = false; } },
    closeMemo(){ this.cur = null; },
    async markRead(){ this.busy = true;
      try { const j = await call(this.csrf, 'read', {method:'POST', body:{id:this.cur.id}}); this.cur.readAt = j.data.readAt;
        const row = this.L && this.L.items.find(x => x.id === this.cur.id); if (row) row.unread = false; window.dispatchEvent(new Event('og-memos-changed')); this.$emit('toast', 'Marked as read.'); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async loadMeta(){ this.meta = (await call(this.csrf, 'offices')).data; },
    async startPost(){ this.formErr = ''; this.offQ = '';
      try { await this.loadMeta(); } catch (e) { this.$emit('fail', e); return; }
      this.form = {id:0, type:'memorandum', no:'', subject:'', summary:'', signedBy:'', issuedOn:this.meta.today, effectiveOn:'', dueOn:'', expiresOn:'', pinned:false, forAll:true, offices:[], file:null}; },
    startEdit(){ const c = this.cur; this.formErr = '';
      this.form = {id:c.id, subject:c.subject, summary:c.summary, signedBy:c.signedBy, issuedOn:c.issuedOn, effectiveOn:c.effectiveOn || '', dueOn:c.dueOn || '', expiresOn:c.expiresOn || '', pinned:c.pinned};
      if (!this.meta.today) this.meta.today = new Date().toLocaleDateString('en-CA', {timeZone:'Asia/Manila'}); },
    closeForm(){ if (this.busy || this.up) return; this.form = null; },
    async pickFile(e){ const file = (e.target.files || [])[0]; e.target.value = ''; if (!file) return; this.formErr = '';
      if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') { this.formErr = 'Choose a PDF file. Scan or save the signed issuance as PDF.'; return; }
      if (file.size > this.meta.fileLimit) { this.formErr = 'The PDF is larger than ' + Math.round(this.meta.fileLimit / 1048576) + ' MB. Save it with a smaller size and try again.'; return; }
      const part = this.meta.partBytes, total = Math.max(1, Math.ceil(file.size / part)), key = uuid();
      this.up = {name:file.name, pct:0};
      try { let res = null;
        for (let i = 0; i < total; i++) {
          res = await call(this.csrf, 'file_part', {method:'POST', params:{uploadId:key, index:i, total, name:file.name.slice(0, 200)}, raw:file.slice(i * part, (i + 1) * part)});
          this.up.pct = Math.round((i + 1) * 100 / total); }
        this.form.file = res.data.file; }
      catch (err) { this.formErr = err.message; } finally { this.up = null; } },
    async saveForm(){ const F = this.form; this.formErr = '';
      if (!F.id && !F.forAll && !F.offices.length) { this.formErr = 'Choose at least one office, or address the issuance to all employees.'; return; }
      const body = {subject:F.subject, summary:F.summary, signedBy:F.signedBy, issuedOn:F.issuedOn, effectiveOn:F.effectiveOn, dueOn:F.dueOn, expiresOn:F.expiresOn, pinned:F.pinned};
      this.busy = true;
      try {
        let j;
        if (F.id) j = await call(this.csrf, 'update', {method:'POST', body:{id:F.id, ...body}});
        else j = await call(this.csrf, 'create', {method:'POST', body:{...body, type:F.type, no:F.no, forAll:F.forAll, offices:F.forAll ? [] : F.offices, fileId:F.file.id}});
        this.form = null; this.cur = j.data; this.$emit('toast', j.message || 'Saved.'); window.dispatchEvent(new Event('og-memos-changed')); await this.load(F.id ? undefined : 1); }
      catch (e) { this.formErr = e.message; } finally { this.busy = false; } },
    async withdraw(){ this.busy = true;
      try { const j = await call(this.csrf, 'withdraw', {method:'POST', body:{id:this.cur.id}}); this.confirmWithdraw = false; this.cur = null; this.$emit('toast', j.message); window.dispatchEvent(new Event('og-memos-changed')); await this.load(); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async openReport(){ this.onlyUnread = false; try { this.report = (await call(this.csrf, 'report', {params:{id:this.cur.id}})).data; } catch (e) { this.$emit('fail', e); } },
    csv(){ const R = this.report, q = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
      const rows = [['Office', 'Name', 'Read', 'Read on']];
      for (const g of R.offices) for (const p of g.people) rows.push([g.office, p.name, p.readAt ? 'Yes' : 'No', p.readAt ? when(p.readAt) : '']);
      const blob = new Blob(['\ufeff' + rows.map(r => r.map(q).join(',')).join('\r\n')], {type:'text/csv;charset=utf-8'});
      const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = ('read report ' + R.memo.typeLabel + ' ' + R.memo.no).replace(/[^\w .-]+/g, '_') + '.csv';
      document.body.appendChild(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000); },
    print(){ document.body.classList.add('mm-printing'); const off = () => { document.body.classList.remove('mm-printing'); window.removeEventListener('afterprint', off); }; window.addEventListener('afterprint', off); window.print(); },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-memo-card', card); app.component('og-memos', page); });
})();
