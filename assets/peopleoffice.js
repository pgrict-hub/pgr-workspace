'use strict';
/*
 * PGR-WORKSPACE v4.5.0 — Administration → People without an office.
 *   <og-people-office>  The active HRMIS employees the directory cannot place in one office: none found, two answers inside HRMIS, HRMIS and the Tracking System naming different offices, or an
 *                       office a Super User chose earlier that has left the office list. A Super User picks the office and saves it (it wins over every other source) or removes the choice.
 *                       Needs the "Users & Access Rights" right; the server checks it on every call (api.php: dir_report, dir_office_save). The report holds no username and no e-mail.
 */
(() => {
async function http(csrf, {method = 'GET', action, body = null} = {}) {
  const headers = {Accept:'application/json', 'X-CSRF-Token':csrf};
  const opts = {method, credentials:'same-origin', cache:'no-store', headers};
  if (method !== 'GET') { headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({csrf, ...body, action}); }
  const res = await fetch('api.php?' + new URLSearchParams({action}), opts);
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Object.assign(Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.'), {status:res.status});
  const j = await res.json();
  if (!res.ok || !j.success) throw Object.assign(Error(j.message || 'Request failed.'), {status:res.status});
  return j;
}

/** Where a person's office came from (the report's office_source). */
const SOURCE = {override:'Chosen by a Super User', hrmis:'HRMIS', signin:'Last sign-in', dmts:'Tracking System', portal:'Leave and Travel record'};
const same = (a, b) => String(a == null ? '' : a).trim().toUpperCase() === String(b == null ? '' : b).trim().toUpperCase();
/** The reasons the report lists a person (the server's rule): no office, two answers, HRMIS and the Tracking System differ, a chosen office that left the list. */
const listed = r => r.office_ab === '' || !!(r.flags.ambiguous || r.flags.mismatch || r.flags.stale);

const TEMPLATE = `
<section class="po-page" data-page="people-office">
  <div class="page-head"><div><div class="page-icon"><og-icon name="building"></og-icon></div><h1>People without an office</h1>
    <p>People HRMIS gives no office for, two answers for, or a different office than the Tracking System.</p></div>
    <button type="button" class="btn" data-po="refresh" :disabled="loading" @click="load">{{loading?'Loading…':'Refresh'}}</button></div>
  <p class="small muted" v-if="!loaded&&!failed">Loading…</p>
  <div class="callout warn" v-if="failed" role="alert" data-po="failed"><og-icon name="alert"></og-icon><div class="small">{{failed}} <button type="button" class="btn text sm" @click="load">Try again</button></div></div>
  <template v-if="loaded&&!failed">
    <div class="po-banners" v-if="hrmisBanner||dmtsBanner||tableBanner">
      <div class="callout warn" role="status" v-if="hrmisBanner" data-po="banner-hrmis"><og-icon name="alert"></og-icon><div class="small">{{hrmisBanner}}</div></div>
      <div class="callout warn" role="status" v-if="dmtsBanner" data-po="banner-dmts"><og-icon name="alert"></og-icon><div class="small">{{dmtsBanner}}</div></div>
      <div class="callout warn" role="status" v-if="tableBanner" data-po="banner-table"><og-icon name="alert"></og-icon><div class="small"><strong>Office choices cannot be saved yet.</strong> Run 057_pgr_directory_office.sql first.</div></div>
    </div>
    <div class="callout teal po-empty" v-if="!rows.length" data-po="empty"><og-icon name="check"></og-icon>
      <div><strong>Everyone has an office.</strong><p class="small muted">People appear here when HRMIS and the other lists give them no office or two answers, or when HRMIS and the Tracking System name different offices. Use Refresh to check again.</p></div></div>
    <template v-else>
      <p class="small muted po-rule" data-po="rule">Choose the right office for each person. Your choice wins over every other source until you remove it.</p>
      <form class="po-tools" @submit.prevent><label class="field"><span>Search</span><input type="search" v-model.trim="q" placeholder="Name, position, department or office" maxlength="100" autocomplete="off"></label></form>
      <div class="db-count" data-po="count">{{countText}}</div>
      <div class="po-nomatch" v-if="!shown.length" data-po="nomatch">Nobody matches “{{q}}”. <button type="button" class="btn text sm" @click="q=''">Clear the search</button></div>
      <div class="table-wrap" v-else><table class="db po-table">
        <thead><tr><th>Person</th><th>HRMIS department</th><th>Tracking System office</th><th>Office now</th><th>Your choice</th></tr></thead>
        <tbody>
          <tr v-for="r in shown" :key="r.hrmis_id" class="static po-row" :data-id="r.hrmis_id">
            <td class="title-cell po-who"><span class="po-name">{{r.name}}</span><span class="sub" v-if="r.position">{{r.position}}</span>
              <span class="po-why"><span class="pill" v-for="f in reasons(r)" :key="f.key" :class="f.cls" :data-flag="f.key">{{f.text}}</span></span></td>
            <td class="po-dept" data-label="HRMIS department"><template v-if="r.department">{{r.department}}</template><span class="small faint" v-else>None given</span></td>
            <td class="po-trk" data-label="Tracking System office"><template v-if="r.dmts_office">{{r.dmts_office}}</template><span class="small faint" v-else>{{r.flags.no_dmts_account&&cap.dmts!==false?'No Tracking System account':'None'}}</span></td>
            <td class="po-now" data-label="Office now"><strong class="po-ab" v-if="r.office_ab">{{r.office_ab}}</strong><span class="po-ab faint" v-else>None</span>
              <span class="pill" v-if="r.office_source" :class="{open:r.office_source==='override'}">{{sourceText(r.office_source)}}</span></td>
            <td class="po-pick" data-label="Your choice">
              <div class="po-pick-row">
                <select v-model="drafts[r.hrmis_id]" :aria-label="'Office for '+r.name" :disabled="!cap.override_table||!!busy[r.hrmis_id]">
                  <option value="" v-if="!r.override">Choose an office</option>
                  <option v-if="extra(r)" :value="extra(r)">{{extra(r)}} (no longer in the list)</option>
                  <optgroup label="Offices"><option v-for="o in main" :key="o.ab" :value="o.ab">{{o.name}} ({{o.ab}})</option></optgroup>
                  <optgroup label="Sub-offices" v-if="subs.length"><option v-for="o in subs" :key="o.ab" :value="o.ab">{{o.name}} ({{o.ab}})</option></optgroup>
                </select>
                <button type="button" class="btn primary" data-po="save" :disabled="!canSave(r)" @click="save(r)">{{busy[r.hrmis_id]==='save'?'Saving…':'Save'}}</button>
                <button type="button" class="btn" data-po="remove" v-if="r.override" :disabled="!cap.override_table||!!busy[r.hrmis_id]" @click="save(r, true)">{{busy[r.hrmis_id]==='remove'?'Removing…':'Remove choice'}}</button>
              </div>
              <p class="po-msg small" role="alert" v-if="msgs[r.hrmis_id]">{{msgs[r.hrmis_id]}}</p>
            </td>
          </tr>
        </tbody>
      </table></div>
    </template>
  </template>
</section>`;

const component = {
  props: {csrf:String},
  emits: ['toast', 'fail'],
  template: TEMPLATE,
  data(){ return {loaded:false, loading:false, failed:'', cap:{}, offices:[], rows:[], drafts:{}, busy:{}, msgs:{}, q:''}; },
  computed: {
    hrmisBanner(){ if (this.cap.hrmis_office !== false) return ''; const t = this.cap.unreadable || [];
      return t.length ? 'HRMIS cannot be read for: ' + t.join(', ') + '. Offices come from the last sign-in until it can.' : 'The office list cannot be read. Offices come from the last sign-in until it can.'; },
    dmtsBanner(){ return this.cap.dmts === false ? 'The Tracking System cannot be read. Its offices are not shown, and differences between HRMIS and the Tracking System cannot be found until it can.' : ''; },
    tableBanner(){ return this.cap.override_table === false; },
    /** The pick list: each office code once (a code can be both a main office and a sub-office; the person's office is the code), main offices first. */
    main(){ const seen = new Set(); return this.offices.filter(o => o.kind !== 'sub' && o.ab && !seen.has(o.ab.toUpperCase()) && seen.add(o.ab.toUpperCase())); },
    subs(){ const seen = new Set(this.main.map(o => o.ab.toUpperCase())); return this.offices.filter(o => o.kind === 'sub' && o.ab && !seen.has(o.ab.toUpperCase()) && seen.add(o.ab.toUpperCase())); },
    shown(){ const w = this.q.toLowerCase().split(/\s+/).filter(Boolean); if (!w.length) return this.rows;
      return this.rows.filter(r => { const hay = [r.name, r.position, r.department, r.dmts_office, r.office_ab].join(' ').toLowerCase(); return w.every(x => hay.includes(x)); }); },
    countText(){ const n = this.rows.length, k = this.shown.length, done = this.rows.filter(r => !listed(r)).length, who = n === 1 ? 'person' : 'people';
      return (k === n ? n + ' ' + who : k + ' of ' + n + ' ' + who) + (done ? ', ' + done + ' resolved just now' : ''); },
  },
  mounted(){ this.seq = 0; this.load(); },
  methods: {
    /** The pills of a row: every reason the person is listed, or Resolved once a choice has settled all of them. */
    reasons(r){ const out = [];
      if (r.office_ab === '') out.push({key:'none', text:'No office', cls:'closed'});
      if (r.flags.ambiguous) out.push({key:'ambiguous', text:'Two answers', cls:'closed'});
      if (r.flags.mismatch) out.push({key:'mismatch', text:'HRMIS and Tracking differ', cls:'closed'});
      if (r.flags.stale) out.push({key:'stale', text:'Office no longer in the list', cls:'closed'});
      return out.length ? out : [{key:'done', text:'Resolved', cls:'open'}]; },
    sourceText(s){ return SOURCE[s] || s; },
    inList(ab){ return this.main.some(o => same(o.ab, ab)) || this.subs.some(o => same(o.ab, ab)); },
    /** The office a choice already names, when it has left the list: the select still shows it (marked), so saving never silently changes it. */
    extra(r){ const ab = r.override || (r.flags.stale ? r.office_ab : ''); return ab && !this.inList(ab) ? ab : ''; },
    /** What the select starts on: the person's own choice (as the list spells it), else nothing chosen. */
    initial(r){ if (!r.override) return ''; const o = this.main.concat(this.subs).find(x => same(x.ab, r.override)); return o ? o.ab : r.override; },
    canSave(r){ const d = this.drafts[r.hrmis_id]; return !!this.cap.override_table && !this.busy[r.hrmis_id] && !!d && !same(d, r.override); },
    async load(){
      const n = ++this.seq; this.loading = true; this.failed = '';
      try { const d = (await http(this.csrf, {action:'dir_report'})).data; if (n !== this.seq) return;
        this.cap = d.capabilities || {}; this.offices = d.offices || []; this.rows = d.people || []; this.msgs = {}; this.busy = {};
        this.drafts = Object.fromEntries(this.rows.map(r => [r.hrmis_id, this.initial(r)])); this.loaded = true; }
      catch (e) { if (n === this.seq) { this.failed = e.message; this.loaded = false; if (e.status === 401 || e.status === 419) this.$emit('fail', e); } }
      finally { if (n === this.seq) this.loading = false; }
    },
    /** Save the chosen office, or (remove) take the choice back. The reply is the person's refreshed row: she stays on the page, marked Resolved when nothing else lists her, until the next Refresh. */
    async save(r, remove = false){
      const id = r.hrmis_id; if (!this.cap.override_table || this.busy[id] || (!remove && !this.canSave(r))) return;
      this.busy[id] = remove ? 'remove' : 'save'; this.msgs[id] = '';
      try { const j = await http(this.csrf, {method:'POST', action:'dir_office_save', body:{hrmisId:id, officeAb:remove ? '' : this.drafts[id]}});
        const i = this.rows.findIndex(x => x.hrmis_id === id); if (i >= 0 && j.data) this.rows[i] = j.data;
        this.drafts[id] = this.initial(j.data || r); this.$emit('toast', j.message || (remove ? 'Office choice removed.' : 'Office saved.')); }
      catch (e) { this.msgs[id] = 'Not saved. ' + e.message; if (e.status === 401 || e.status === 419) this.$emit('fail', e); }
      finally { this.busy[id] = ''; }
    },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-people-office', component); });
})();
