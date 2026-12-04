'use strict';
/*
 * DIRECTORY (v3.73) — offices, officials, hospitals and agencies of Romblon with phone numbers and emails (view 'directory', component <og-directory>).
 * Server: directory/api.php. Everybody reads it; Super Admins add, change and remove entries.
 * v4.0 phase 3: the "Workspace people" list (PGR-WORKSPACE users, Online now first, with a Message button) and a green dot
 * on an entry whose head / person is a Workspace user who is online now. Who is online comes with the page's shared chat
 * poll (window.wsChatPoll, assets/messenger.js) while the Directory is open; only yes / no, never a time.
 */
(() => {
const API = 'directory/api.php';
const ORDER = ['provincial', 'council', 'hospital', 'national', 'mayor'];
const ROLES = ['Chairman', 'Vice Chairman', 'Member'];
const PAGE = 25;
const EMPTY = {id:0, cat:'provincial', section:'', name:'', sub:'', address:'', person:'', designation:'', landline:'', mobile:'', email:'', notes:'', seats:[]};
const list = v => String(v || '').split(/\s*\/\s*/).map(x => x.trim()).filter(Boolean);
const TITLES = /^(of|the|and|for|to|at|in|office|hon|dr|engr|atty|enp|ph\.?d\.?|md|jr\.?|sr\.?|mba|ii|iii)\.?,?$/i;
const initials = (n, person) => { const w = String(n || '').replace(/\(.*?\)/g, ' ').split(/\s+/).filter(x => /^[A-Za-z]/.test(x));
  if (person) { const k = w.filter(x => !TITLES.test(x) && !/^[A-Z]\.$/.test(x)); return ((k[0] || w[0] || '?')[0] + (k.length > 1 ? k[k.length - 1][0] : '')).toUpperCase(); }
  let k = w.filter(x => !TITLES.test(x) && !/^(provincial|municipal)$/i.test(x)); if (k.length < 2) k = w.filter(x => !TITLES.test(x));
  if (k.length === 1) return k[0].slice(0, 3).toUpperCase();
  return (k.slice(0, 3).map(x => x[0]).join('') || String(n || '?').slice(0, 2)).toUpperCase(); };
const dial = n => String(n).replace(/[^\d+]/g, '');
const norm = s => String(s || '').toLowerCase();
const csv = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';

const component = {
  props: {csrf:String, view:String},
  emits: ['go', 'toast', 'fail'],
  data(){ return {cform:null, by:'member', d:null, busy:false, error:'', cat:'provincial', section:'', q:'', sort:'listed', page:1, sel:0, sheet:false, form:null, saving:false, confirmDel:0, online:{}}; },
  watch: {
    view:{immediate:true, handler(v){ if (v === 'directory' && !this.d) this.load(); if (v === 'directory' && window.wsChatPoll && window.wsChatPoll.refresh && this.d) window.wsChatPoll.refresh(); }},
    cat(){ this.section = ''; this.page = 1; }, by(){ this.section = ''; this.page = 1; if (this._jump) return; this.sel = 0; this.$nextTick(() => { if (this.shown.length) this.sel = this.shown[0].id; }); }, section(){ this.page = 1; }, q(){ this.page = 1; }, sort(){ this.page = 1; },
  },
  computed: {
    rows(){ return (this.d && this.d.rows) || []; },
    cats(){ const n = {}; this.rows.forEach(r => { n[r.cat] = (n[r.cat] || 0) + 1; });
      return [['all', 'All', this.rows.length]].concat(ORDER.filter(c => n[c]).map(c => [c, this.d.categories[c] || c, n[c]])).concat(this.workplace.people.length ? [['people', 'Workspace people', this.workplace.people.length]] : []); },
    workplace(){ const w = (this.d && this.d.workplace) || {}; return {people:w.people || [], match:w.match || {}, presence:!!w.presence, hidden:!!w.hidden}; },
    peopleMode(){ return this.cat === 'people' && !this.searching; },
    peopleRows(){ const q = norm(this.q).trim(); return this.workplace.people.filter(p => !q || norm([p.name, p.position, p.department].join(' ')).includes(q)); },
    peopleOn(){ return this.peopleRows.filter(p => this.isOn(p.id)); },
    peopleOff(){ return this.peopleRows.filter(p => !this.isOn(p.id)); },
    onlineCount(){ return this.workplace.people.filter(p => this.isOn(p.id)).length; },
    committees(){ const d = this.d; if (!d) return [];
      return (d.committees || []).map(c => { const g = {Chairman:[], 'Vice Chairman':[], Member:[]};
        (d.seats || []).filter(t => t.committee === c.id).forEach(t => { const m = this.byId[t.entry]; if (m) g[t.role].push(m); });
        return {id:'c:' + c.id, cid:c.id, virtual:true, cat:'council', name:c.name, section:'Committee', group:g, count:g.Chairman.length + g['Vice Chairman'].length + g.Member.length,
          person:g.Chairman.map(x => x.name).join(', '), designation:'Chairman', notes:'', address:'', sub:'', landline:'', mobile:'', email:'', seats:[]}; }); },
    byId(){ const m = {}; ((this.d && this.d.rows) || []).forEach(r => { m[r.id] = r; }); return m; },
    councilRows(){ return this.rows.filter(r => r.cat === 'council'); },
    byCommittee(){ return this.cat === 'council' && this.by === 'committee' && !this.searching; },
    searching(){ return this.q.trim().length > 0; },
    scope(){ return this.searching || this.cat === 'all' ? this.rows : this.byCommittee ? this.committees : this.cat === 'people' ? [] : this.rows.filter(r => r.cat === this.cat); },
    sections(){ if (this.byCommittee) return []; const m = new Map(); this.scope.forEach(r => m.set(r.section, (m.get(r.section) || 0) + 1)); return [...m].filter(x => x[0]); },
    filtered(){ const terms = norm(this.q).split(/\s+/).filter(Boolean); let out = this.scope;
      if (this.section) out = out.filter(r => r.section === this.section);
      if (terms.length) out = out.filter(r => { const h = norm([r.name, r.sub, r.address, r.person, r.designation, r.landline, r.mobile, r.email, r.notes, r.section, (r.seats || []).map(t => t.c + ' ' + t.p).join(' ')].join(' ')); const digits = h.replace(/[^\d]/g, ''); return terms.every(t => h.includes(t) || (/^\d{4,}$/.test(t) && digits.includes(t))); });
      if (this.sort === 'name') out = [...out].sort((a, b) => a.name.localeCompare(b.name));
      return out; },
    pages(){ return Math.max(1, Math.ceil(this.filtered.length / PAGE)); },
    shown(){ const p = Math.min(this.page, this.pages); return this.filtered.slice((p - 1) * PAGE, p * PAGE); },
    cur(){ return this.rows.find(r => r.id === this.sel) || this.committees.find(r => r.id === this.sel) || null; },
    stats(){ const s = this.scope; if (this.peopleMode) return [
      {n:this.workplace.people.length, l:'PGR-WORKSPACE users', ic:'users'}, {n:this.onlineCount, l:'Online now', ic:'flag'},
      {n:Math.max(0, this.workplace.people.length - this.onlineCount), l:'Offline', ic:'board'}, {n:Object.keys(this.workplace.match).length, l:'Directory entries matched to a user', ic:'mail'}];
      if (this.cat === 'council' && !this.searching) return [
      {n:this.rows.filter(r => r.cat === 'council').length, l:'Members and representatives', ic:'users'}, {n:this.committees.length, l:'Committees', ic:'board'},
      {n:this.rows.filter(r => r.cat === 'council' && (r.seats || []).some(t => t.p === 'Chairman')).length, l:'Chair at least one committee', ic:'flag'}, {n:this.rows.filter(r => r.cat === 'council' && r.email).length, l:'With an email', ic:'mail'}];
      return [
      {n:s.length, l:this.searching ? 'Matches in all lists' : 'Listed', ic:'users'},
      {n:this.sections.length, l:this.sections.length === 1 ? 'Section' : 'Sections', ic:'board'},
      {n:s.filter(r => r.mobile || r.landline).length, l:'With a phone number', ic:'phone'},
      {n:s.filter(r => r.email).length, l:'With an email', ic:'mail'}]; },
    canEdit(){ return !!(this.d && this.d.canEdit); },
    updated(){ const m = String((this.d && this.d.updated) || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString('en-PH', {month:'long', day:'numeric', year:'numeric'}) : ''; },
  },
  mounted(){
    if (window.wsChatPoll && window.wsChatPoll.register) this._unpoll = window.wsChatPoll.register('directory', {
      visible: () => this.view === 'directory',
      online: () => this.view === 'directory' && !!this.d && (this.cat === 'people' || Object.keys(this.workplace.match).length > 0),
      onData: d => { if (Array.isArray(d.online)) this.setOnline(d.online); },
    });
  },
  beforeUnmount(){ if (this._unpoll) this._unpoll(); this._unpoll = null; },
  methods: {
    list, initials, dial,
    async call(action, {method='GET', params={}, body=null} = {}){
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      const res = await fetch(API + (method === 'GET' ? '?' + new URLSearchParams({action, ...params}) : ''), opts);
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG and try again.');
      const json = await res.json();
      if (!res.ok || !json.success) throw Error(json.error || json.message || 'Request failed.');
      if (json.message) this.$emit('toast', json.message);
      return json.data;
    },
    /* the online state of Workspace users: from the list, then refreshed by the shared chat poll while the Directory is open */
    isOn(id){ return !!this.online[id]; },
    dotFor(r){ const uid = this.workplace.match[String(r.id)]; return !!(uid && this.isOn(uid)); },
    message(p){ try { sessionStorage.setItem('og-open-user', String(p.id)); } catch (e) {} this.$emit('go', 'chat'); },
    setOnline(ids){ const on = {}; (ids || []).forEach(id => { on[id] = true; }); this.online = on; },
    async load(){ this.busy = true; this.error = '';
      try { const d = await this.call('list'); const on = {}; (((d.workplace || {}).people) || []).forEach(p => { if (p.online) on[p.id] = true; }); this.online = on; const nm = {}; d.committees.forEach(c => { nm[c.id] = c.name; }); const by = {}; d.rows.forEach(r => { r.seats = []; by[r.id] = r; });
        d.seats.forEach(t => { if (by[t.entry] && nm[t.committee]) by[t.entry].seats.push({id:t.id, cid:t.committee, c:nm[t.committee], p:t.role}); }); this.d = d; if (!this.sel && this.shown.length) this.sel = this.shown[0].id; } catch (e) { this.error = e.message; } finally { this.busy = false; } },
    pick(r){ this.sel = r.id; if (window.matchMedia && matchMedia('(max-width: 980px)').matches) this.sheet = true; },
    catName(c){ return (this.d && this.d.categories[c]) || c; },
    subline(r){ return r.virtual ? r.count + ' members' : r.cat === 'council' ? r.designation.replace(/^Sangguniang Panlalawigan /, '') : r.section; },
    seatSummary(r){ const n = p => (r.seats || []).filter(t => t.p === p).length; return [n('Chairman') && 'Chairman of ' + n('Chairman'), n('Vice Chairman') && 'Vice Chairman of ' + n('Vice Chairman'), n('Member') && 'Member of ' + n('Member')].filter(Boolean).join(' · '); },
    place(r){ return r.virtual ? 'Chairman: ' + (r.person || '—') : r.cat === 'council' ? (this.seatSummary(r) || r.notes || '—') : r.address || r.sub; },
    headOf(r){ return r.virtual ? '' : r.cat === 'council' ? '' : r.person; },
    vice(r){ return r.virtual ? r.group['Vice Chairman'].map(x => x.name).join(', ') : ''; },
    jump(m){ this._jump = this.by === 'member' ? 0 : m.id; this.by = 'member'; this.cat = 'council'; this.q = ''; this.$nextTick(() => { this._jump = 0; this.sel = m.id; const i = this.filtered.findIndex(r => r.id === m.id); if (i >= 0) this.page = Math.floor(i / PAGE) + 1; }); },
    addSeat(){ const used = new Set(this.form.seats.map(t => t.cid)); const c = this.d.committees.find(x => !used.has(x.id)); if (c) this.form.seats.push({cid:c.id, p:'Member'}); },
    addCommittee(){ this.cform = {id:0, name:'', members:[]}; },
    editCommittee(c){ const g = c.group; this.cform = {id:c.cid, name:c.name, members:[].concat(g.Chairman.map(m => ({entry:m.id, role:'Chairman'})), g['Vice Chairman'].map(m => ({entry:m.id, role:'Vice Chairman'})), g.Member.map(m => ({entry:m.id, role:'Member'})))}; },
    addMember(){ const used = new Set(this.cform.members.map(t => t.entry)); const m = this.councilRows.find(x => !used.has(x.id)); if (m) this.cform.members.push({entry:m.id, role:'Member'}); },
    async saveCommittee(){ const f = this.cform; this.saving = true;
      try { const r = await this.call('committee_save', {method:'POST', body:{id:f.id, name:f.name, members:f.members}}); this.cform = null; await this.load(); this.cat = 'council'; this.by = 'committee'; this.sel = 'c:' + r.id; this.$nextTick(() => { const i = this.filtered.findIndex(x => x.id === this.sel); if (i >= 0) this.page = Math.floor(i / PAGE) + 1; }); }
      catch (e) { this.$emit('fail', e); } finally { this.saving = false; } },
    async removeCommittee(c){ if (this.confirmDel !== c.id) { this.confirmDel = c.id; return; } this.confirmDel = 0;
      try { await this.call('committee_delete', {method:'POST', body:{id:c.cid}}); this.sel = 0; this.sheet = false; await this.load(); if (this.shown.length) this.sel = this.shown[0].id; } catch (e) { this.$emit('fail', e); } },
    async copy(text, what){ try { await navigator.clipboard.writeText(text); this.$emit('toast', (what || 'Copied') + ' copied.'); } catch (e) { this.$emit('toast', 'Could not copy. Select the text and press Ctrl+C.'); } },
    exportCsv(){ const head = ['Category', 'Section', 'Name', 'Location', 'Address', 'Head / person', 'Designation', 'Landline', 'Mobile', 'Email', 'Notes'];
      const lines = [head.map(csv).join(',')].concat(this.filtered.filter(r => !r.virtual).map(r => [this.catName(r.cat), r.section, r.name, r.sub, r.address, r.person, r.designation, r.landline, r.mobile, r.email, r.notes + ((r.seats || []).length ? (r.notes ? ' · ' : '') + r.seats.map(t => t.p + ': ' + t.c).join('; ') : '')].map(csv).join(',')));
      const blob = new Blob(['﻿' + lines.join('\r\n')], {type:'text/csv;charset=utf-8'}), a = document.createElement('a');
      a.href = URL.createObjectURL(blob); a.download = 'Romblon-Directory-' + new Date().toISOString().slice(0, 10) + '.csv'; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
      this.$emit('toast', 'Exported ' + this.filtered.length + ' entries.'); },
    add(){ this.form = {...EMPTY, cat:this.cat === 'all' ? 'provincial' : this.cat, section:this.section}; },
    edit(r){ this.form = {...r, seats:(r.seats || []).map(t => ({cid:t.cid, p:t.p}))}; },
    async save(){ const f = this.form; this.saving = true;
      try { const row = await this.call('save', {method:'POST', body:{...f, seats:f.cat === 'council' ? (f.seats || []).map(t => ({committee:t.cid, role:t.p})) : undefined}}); this.form = null; await this.load(); this.q = ''; if (this.cat !== 'all' && this.cat !== row.cat) this.cat = row.cat; this.$nextTick(() => { this.sel = row.id; if (this.section && this.section !== row.section) this.section = ''; this.$nextTick(() => { const i = this.filtered.findIndex(r => r.id === row.id); if (i >= 0) this.page = Math.floor(i / PAGE) + 1; }); }); }
      catch (e) { this.$emit('fail', e); } finally { this.saving = false; } },
    async remove(r){ if (this.confirmDel !== r.id) { this.confirmDel = r.id; return; } this.confirmDel = 0;
      try { await this.call('delete', {method:'POST', body:{id:r.id}}); this.sel = 0; this.sheet = false; await this.load(); if (!this.sel && this.shown.length) this.sel = this.shown[0].id; } catch (e) { this.$emit('fail', e); } },
  },
  template: `<section class="og-dir" v-if="view==='directory'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="users"></og-icon></div><div class="dir-eyebrow">Official registry</div><h1>Directory</h1>
        <p>Offices, officials, hospitals and agencies of Romblon<template v-if="updated"> · Updated {{updated}}</template></p></div>
      <div class="page-actions"><button class="btn" @click="exportCsv" :disabled="!filtered.length"><og-icon name="download" class="sm"></og-icon>Export</button>
        <button class="btn primary" v-if="canEdit" @click="add"><og-icon name="plus" class="sm"></og-icon>Add entry</button></div></div>
    <div class="callout warn" v-if="error"><og-icon name="alert"></og-icon><div class="small">{{error}}</div></div>
    <div v-if="busy&&!d" class="empty">Loading…</div>
    <template v-if="d">
      <div class="dir-tabs" role="tablist" aria-label="Directory lists"><button v-for="c in cats" :key="c[0]" role="tab" :aria-selected="cat===c[0]&&!searching" :class="{on:cat===c[0]&&!searching}" @click="q='';cat=c[0]">{{c[1]}}<span>{{c[2]}}</span></button></div>
      <div class="dir-stats"><div v-for="s in stats" :key="s.l"><span class="dir-stat-ic"><og-icon :name="s.ic"></og-icon></span><b>{{s.n}}</b><small>{{s.l}}</small></div></div>
      <div class="dir-tools">
        <label class="dir-search"><og-icon name="search" class="sm"></og-icon><input type="search" v-model="q" placeholder="Search name, head, position, address, number or email — in every list" aria-label="Search the directory"></label>
        <select v-model="section" v-if="sections.length>8" aria-label="Section"><option value="">All sections ({{scope.length}})</option><option v-for="s in sections" :key="s[0]" :value="s[0]">{{s[0]}} ({{s[1]}})</option></select>
        <select v-model="sort" aria-label="Order"><option value="listed">Listed order</option><option value="name">Name A–Z</option></select>
      </div>
      <div class="callout mx-setup dir-note" v-if="peopleMode&&workplace.hidden"><og-icon name="alert"></og-icon><div class="small">Your active status is hidden, so who is online cannot be shown. Turn on “Show when I'm active” in a chat's Details.</div></div>
      <div class="callout mx-setup dir-note" v-else-if="peopleMode&&!workplace.presence"><og-icon name="alert"></og-icon><div class="small">Online / Offline needs the Chats database update (042). Everyone is listed under Offline until IT runs it.</div></div>
      <div class="dir-seg" v-if="cat==='council'&&!searching" role="group" aria-label="Show the Sangguniang Panlalawigan"><button :class="{on:by==='member'}" :aria-pressed="by==='member'" @click="by='member'">By member</button><button :class="{on:by==='committee'}" :aria-pressed="by==='committee'" @click="by='committee'">By committee <span>{{committees.length}}</span></button></div>
      <button class="btn sm dir-addcom" v-if="canEdit&&cat==='council'&&by==='committee'&&!searching" @click="addCommittee"><og-icon name="plus" class="sm"></og-icon>Add committee</button>
      <div class="dir-chips" v-if="sections.length>1&&sections.length<=8"><button :class="{on:!section}" @click="section=''">All <span>{{scope.length}}</span></button><button v-for="s in sections" :key="s[0]" :class="{on:section===s[0]}" @click="section=s[0]">{{s[0]}} <span>{{s[1]}}</span></button></div>
      <div class="dir-people" v-if="peopleMode">
        <template v-for="g in [['Online now',peopleOn,true],['Offline',peopleOff,false]]" :key="g[0]">
          <h3 class="dir-people-h"><i class="on-dot-inline" v-if="g[2]"></i>{{g[0]}} <span class="small muted">· {{g[1].length}}</span></h3>
          <div class="empty" v-if="!g[1].length">{{g[2]?'No one is online right now.':'Everyone is online.'}}</div>
          <div class="dir-people-grid" v-else>
            <div class="dir-person" v-for="p in g[1]" :key="p.id" :class="{off:!g[2]}">
              <span class="dir-av c-provincial" :class="{'has-on':g[2]}">{{initials(p.name,true)}}<i class="on-dot" v-if="g[2]" title="Online now"></i></span>
              <span class="dir-person-t"><b>{{p.name}}<small v-if="p.me"> · you</small></b><small>{{[p.position,p.department].filter(Boolean).join(' · ')||'—'}}</small></span>
              <button type="button" class="btn sm tonal" v-if="!p.me" @click="message(p)" :aria-label="'Message '+p.name">Message</button>
            </div>
          </div>
        </template>
        <p class="small muted">Online = PGR-WORKSPACE open on screen in the last 90 seconds. Only yes / no is shown — never a time, never a history.</p>
      </div>
      <div class="dir-grid" v-else>
        <div class="dir-list">
          <div class="dir-count small muted">Showing {{filtered.length?((Math.min(page,pages)-1)*25+1)+'–'+((Math.min(page,pages)-1)*25+shown.length):0}} of {{filtered.length}}<template v-if="searching"> matching “{{q.trim()}}”</template> · Select a row to see the details</div>
          <div class="empty" v-if="!filtered.length">Nothing matches. Try fewer words, or part of a phone number.</div>
          <button type="button" class="dir-row" v-for="r in shown" :key="r.id" :class="{on:sel===r.id}" @click="pick(r)">
            <span class="dir-av" :class="['c-'+r.cat,{'has-on':dotFor(r)}]">{{r.virtual?r.count:initials(r.name)}}<i class="on-dot" v-if="dotFor(r)" title="Online now in PGR-WORKSPACE"></i></span>
            <span class="dir-main"><b>{{r.name}}</b><span class="dir-tag" v-if="subline(r)">{{subline(r)}}</span><span class="dir-tag alt" v-if="searching||cat==='all'">{{catName(r.cat)}}</span></span>
            <span class="dir-where">{{place(r)||'—'}}</span>
            <span class="dir-head"><template v-if="headOf(r)">{{headOf(r)}}<small>{{r.designation}}</small></template><small v-else>{{r.virtual?'Vice Chairman: '+(vice(r)||'—'):r.cat==='council'?(seatSummary(r)?r.notes:''):r.designation}}</small></span>
          </button>
          <div class="dir-pager" v-if="pages>1"><button class="btn sm" @click="page=Math.max(1,page-1)" :disabled="page<=1">Previous</button><span class="small muted">Page {{Math.min(page,pages)}} of {{pages}}</span><button class="btn sm" @click="page=Math.min(pages,page+1)" :disabled="page>=pages">Next</button></div>
        </div>
        <div class="dir-scrim" v-if="sheet" @click="sheet=false"></div>
        <aside class="dir-detail" :class="{open:sheet}" v-if="cur||sheet" aria-label="Details">
          <template v-if="cur">
            <button class="btn icon ghost dir-x" @click="sheet=false" aria-label="Close details"><og-icon name="close"></og-icon></button>
            <header class="dir-hero"><span class="dir-chip">{{catName(cur.cat)}}</span><h2>{{cur.name}}</h2><p>{{cur.section}}<template v-if="cur.sub"> · {{cur.sub}}</template></p></header>
            <div class="dir-body">
              <div class="dir-head-card" v-if="cur.person&&!cur.virtual"><span class="dir-av big" :class="['c-'+cur.cat,{'has-on':dotFor(cur)}]">{{initials(cur.person, true)}}<i class="on-dot" v-if="dotFor(cur)" title="Online now in PGR-WORKSPACE"></i></span><div><small>{{cur.cat==='council'?'Member':'Head of office'}}<template v-if="dotFor(cur)"> · <span class="dir-on">Online now</span></template></small><b>{{cur.person}}</b><span>{{cur.designation}}</span>
                <button type="button" class="btn sm tonal dir-msg" v-if="workplace.match[String(cur.id)]" @click="message({id:workplace.match[String(cur.id)]})">Message in Chats</button></div></div>
              <p class="dir-desig" v-else-if="cur.designation&&!cur.virtual">{{cur.designation}}</p>
              <div class="dir-acts" v-if="cur.mobile||cur.landline||cur.email">
                <a class="dir-act" v-if="list(cur.mobile)[0]||list(cur.landline)[0]" :href="'tel:'+dial(list(cur.mobile)[0]||list(cur.landline)[0])"><og-icon name="phone"></og-icon>Call</a>
                <a class="dir-act" v-if="cur.email" :href="'mailto:'+list(cur.email)[0]"><og-icon name="mail"></og-icon>Email</a>
                <button class="dir-act" type="button" @click="copy([cur.name,cur.person,cur.landline,cur.mobile,cur.email].filter(Boolean).join(' · '),'Contact')"><og-icon name="note"></og-icon>Copy all</button>
              </div>
              <h3 v-if="cur.address||cur.sub">Location</h3><p class="dir-addr" v-if="cur.address||cur.sub">{{cur.address||cur.sub}}</p>
              <template v-if="cur.landline||cur.mobile"><h3>Phone</h3>
                <div class="dir-line" v-for="n in list(cur.landline)" :key="'l'+n"><span>Office</span><a :href="'tel:'+dial(n)">{{n}}</a><button class="btn icon ghost sm" @click="copy(n,'Number')" aria-label="Copy number"><og-icon name="note" class="sm"></og-icon></button></div>
                <div class="dir-line" v-for="n in list(cur.mobile)" :key="'m'+n"><span>Mobile</span><a :href="'tel:'+dial(n)">{{n}}</a><button class="btn icon ghost sm" @click="copy(n,'Number')" aria-label="Copy number"><og-icon name="note" class="sm"></og-icon></button></div></template>
              <template v-if="cur.email"><h3>Email</h3><div class="dir-line" v-for="m in list(cur.email)" :key="m"><span>Email</span><a :href="'mailto:'+m">{{m}}</a><button class="btn icon ghost sm" @click="copy(m,'Email')" aria-label="Copy email"><og-icon name="note" class="sm"></og-icon></button></div></template>
              <template v-if="cur.notes"><h3>{{cur.cat==='council'?'Role':'Notes'}}</h3><p class="dir-notes">{{cur.notes}}</p></template>
              <template v-if="cur.cat==='council'&&!cur.virtual"><h3>Committees ({{cur.seats.length}})</h3>
                <div class="dir-lines" v-if="cur.seats.length"><div class="dir-lines-row" v-for="t in cur.seats" :key="t.id"><span>{{t.c.replace(/^Committee on /,'')}}</span><b :class="'r-'+t.p.split(' ')[0].toLowerCase()">{{t.p}}</b></div></div>
                <p class="small muted" v-else>No committee yet.</p></template>
              <template v-if="cur.virtual"><template v-for="role in ['Chairman','Vice Chairman','Member']" :key="role"><template v-if="cur.group[role].length"><h3>{{role==='Member'?'Members':role}} ({{cur.group[role].length}})</h3>
                <button type="button" class="dir-who" v-for="m in cur.group[role]" :key="m.id" @click="jump(m)"><span class="dir-av" :class="'c-council'">{{initials(m.name,true)}}</span><span>{{m.name}}<small>{{m.designation}}</small></span></button></template></template>
                <p class="small muted" v-if="!cur.count">No members yet.</p>
                <div class="dir-admin" v-if="canEdit"><button class="btn sm" @click="editCommittee(cur)"><og-icon name="edit" class="sm"></og-icon>Edit committee</button>
                  <button class="btn sm danger-out" @click="removeCommittee(cur)"><og-icon name="trash" class="sm"></og-icon>{{confirmDel===cur.id?'Tap again to remove':'Remove'}}</button></div></template>
              <p class="small muted" v-if="!cur.virtual&&!cur.landline&&!cur.mobile&&!cur.email&&!(cur.seats||[]).length">No phone number or email on file yet.</p>
              <div class="dir-admin" v-if="canEdit&&!cur.virtual"><button class="btn sm" @click="edit(cur)"><og-icon name="edit" class="sm"></og-icon>Edit</button>
                <button class="btn sm danger-out" @click="remove(cur)"><og-icon name="trash" class="sm"></og-icon>{{confirmDel===cur.id?'Tap again to remove':'Remove'}}</button></div>
            </div>
          </template>
        </aside>
      </div>
    </template>
    <div class="modal-backdrop" v-if="cform" @click.self="cform=null">
      <div class="modal" role="dialog" aria-modal="true" aria-labelledby="dir-cform-title">
        <div class="modal-head"><div><h2 id="dir-cform-title">{{cform.id?'Edit committee':'Add committee'}}</h2><div class="sub">One line per member. A committee has one Chairman and one Vice Chairman.</div></div><button class="btn icon ghost" @click="cform=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
        <form class="modal-body" @submit.prevent="saveCommittee">
          <label class="field"><span>Committee *</span><input v-model="cform.name" required maxlength="200" placeholder="Committee on …"></label>
          <div class="field dir-seat-edit"><span>Members</span>
            <div class="dir-seat-row" v-for="(t,i) in cform.members" :key="i"><select v-model="t.entry" :aria-label="'Member '+(i+1)"><option v-for="m in councilRows" :key="m.id" :value="m.id" :disabled="cform.members.some(x=>x!==t&&x.entry===m.id)">{{m.name}}</option></select><select v-model="t.role" :aria-label="'Role of member '+(i+1)"><option>Chairman</option><option>Vice Chairman</option><option>Member</option></select><button type="button" class="btn icon ghost sm" @click="cform.members.splice(i,1)" aria-label="Remove member"><og-icon name="close" class="sm"></og-icon></button></div>
            <div><button type="button" class="btn sm" @click="addMember" :disabled="cform.members.length>=councilRows.length"><og-icon name="plus" class="sm"></og-icon>Add member</button></div></div>
          <div class="modal-foot"><button type="button" class="btn" @click="cform=null">Cancel</button><button class="btn primary" :disabled="saving">{{saving?'Saving…':'Save'}}</button></div>
        </form>
      </div>
    </div>
    <div class="modal-backdrop" v-if="form" @click.self="form=null">
      <div class="modal" role="dialog" aria-modal="true" aria-labelledby="dir-form-title">
        <div class="modal-head"><div><h2 id="dir-form-title">{{form.id?'Edit entry':'Add entry'}}</h2><div class="sub">Shown to everyone who signs in to PGR-WORKSPACE. Separate several numbers or emails with “ / ”.</div></div><button class="btn icon ghost" @click="form=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
        <form class="modal-body dir-form" @submit.prevent="save">
          <label class="field"><span>List *</span><select v-model="form.cat"><option v-for="c in cats.slice(1)" :key="c[0]" :value="c[0]">{{c[1]}}</option></select></label>
          <label class="field"><span>Section</span><input v-model="form.section" maxlength="200" list="dir-sections" placeholder="e.g., Departments"></label>
          <datalist id="dir-sections"><option v-for="s in sections" :key="s[0]" :value="s[0]"></option></datalist>
          <label class="field span-2"><span>Office / name *</span><input v-model="form.name" required maxlength="250"></label>
          <label class="field"><span>Head / person</span><input v-model="form.person" maxlength="200"></label>
          <label class="field"><span>Designation</span><input v-model="form.designation" maxlength="250"></label>
          <label class="field span-2"><span>Address</span><input v-model="form.address" maxlength="300"></label>
          <label class="field"><span>Town / location</span><input v-model="form.sub" maxlength="200"></label>
          <label class="field"><span>Landline / hotline</span><input v-model="form.landline" maxlength="200" placeholder="(042) 712 1976"></label>
          <label class="field"><span>Mobile</span><input v-model="form.mobile" maxlength="200" placeholder="0917 123 4567"></label>
          <label class="field"><span>Email</span><input v-model="form.email" maxlength="400" placeholder="office@example.com"></label>
          <div class="field span-2 dir-seat-edit" v-if="form.cat==='council'"><span>Committees</span>
            <div class="dir-seat-row" v-for="(t,i) in form.seats" :key="i"><select v-model="t.cid" :aria-label="'Committee '+(i+1)"><option v-for="c in d.committees" :key="c.id" :value="c.id" :disabled="form.seats.some(x=>x!==t&&x.cid===c.id)">{{c.name}}</option></select><select v-model="t.p" :aria-label="'Role in committee '+(i+1)"><option>Chairman</option><option>Vice Chairman</option><option>Member</option></select><button type="button" class="btn icon ghost sm" @click="form.seats.splice(i,1)" aria-label="Remove committee"><og-icon name="close" class="sm"></og-icon></button></div>
            <div><button type="button" class="btn sm" @click="addSeat" :disabled="form.seats.length>=d.committees.length"><og-icon name="plus" class="sm"></og-icon>Add committee</button></div></div>
          <label class="field span-2"><span>Notes</span><input v-model="form.notes" maxlength="600"></label>
          <div class="modal-foot span-2"><button type="button" class="btn" @click="form=null">Cancel</button><button class="btn primary" :disabled="saving">{{saving?'Saving…':'Save'}}</button></div>
        </form>
      </div>
    </div>
  </section>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-directory', component));
})();
