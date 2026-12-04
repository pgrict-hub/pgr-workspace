'use strict';
/*
 * v3.70 — "Assign follow-up": turns items from the Tracking System (tracking numbers) or Donations (requests) into tasks.
 * Component <og-followup>, mounted once in dashboard.php. Server: projects/api.php (fu_can, fu_preview, fu_create).
 *   window.ogFollowup.open(source, keys, context)   source = 'dmts' | 'donation'; keys = tracking numbers | request ids
 *   window.ogFollowupCan = {dmts, donation}          who may assign (event 'og-followup-ready' when known)
 * Items are grouped by the person holding them (the suggested person); each group becomes ONE task for that person,
 * each item a sub-task that opens it and ticks itself when the item moves.
 */
(() => {
const API = 'projects/api.php';
const csrf = () => { const m = document.querySelector('meta[name="og-csrf"]'); return m ? m.content : ''; };
const ini = n => String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase();

const TEMPLATE = `
<div v-if="open" class="modal-backdrop" @mousedown.self="close" @keydown.esc.prevent.stop="close">
  <div class="modal fu-modal" role="dialog" aria-modal="true" aria-labelledby="fu-title">
    <div class="modal-head"><h2 id="fu-title">Assign follow-up</h2><button class="btn icon ghost" @click="close" aria-label="Close"><og-icon name="close"></og-icon></button></div>
    <div class="modal-body">
      <p class="small muted fu-lead">{{context?context+' · ':''}}Each person gets one task. Every item is a sub-task that opens it, and ticks itself when the {{source==='dmts'?'document moves (received, released or completed)':'request moves to its next step'}}.</p>
      <div class="callout warn" v-if="error"><og-icon name="alert"></og-icon><div>{{error}}</div></div>
      <p class="muted" v-if="loading">Checking where each item is…</p>
      <section class="fu-group" v-for="g in groups" :key="g.key" :class="{skip:g.skip}">
        <header class="fu-ghead">
          <span class="avatar sm" :class="{q:!g.person}">{{g.skip?'–':g.person?ini(g.person.name):'?'}}</span>
          <div class="fu-gname"><strong>{{g.skip?'Not included':g.person?g.person.name:'Choose who follows these up'}}</strong>
            <span class="small faint" v-if="!g.skip">{{onCount(g)}} of {{g.items.length}} item{{g.items.length===1?'':'s'}}<template v-if="g.suggested&&g.person&&g.person.id===g.suggested.id"> · holds {{g.items.length===1?'it':'them'}} now</template></span></div>
          <div class="fu-pick" v-if="!g.skip"><input type="search" v-model="g.q" @input="search(g)" @focus="search(g)" @blur="blurPick(g)" :placeholder="g.person?'Change person…':'Type a name…'" :aria-label="'Who follows up '+(g.person?g.person.name+'’s items':'these items')" autocomplete="off">
            <div class="fu-hits" v-if="g.hits.length"><button type="button" v-for="p in g.hits" :key="p.id" @mousedown.prevent="setPerson(g,p)"><span class="avatar xs">{{ini(p.name)}}</span><span><b>{{p.name}}</b><small>{{p.position}}</small></span></button></div></div>
        </header>
        <label class="fu-item" v-for="i in g.items" :key="i.key" :class="{off:!i.on}">
          <input type="checkbox" v-model="i.on" :disabled="g.skip">
          <span class="fu-main"><span class="fu-line"><b class="num">{{i.code}}</b><span class="fu-label">{{i.label||'—'}}</span></span>
            <span class="small faint">{{i.where}}<template v-if="i.holder&&!g.skip"> · with {{i.holder}}</template></span>
            <span class="small fu-warn" v-if="i.why">{{i.why}}</span>
            <span class="small fu-warn" v-if="i.open.length">Already in {{i.open[0].person}}’s follow-up (due {{i.open[0].due}}). Left unticked so it is not assigned twice.</span></span>
        </label>
      </section>
      <div class="fu-row" v-if="!loading&&groups.length">
        <label class="field"><span>Due</span><input type="date" v-model="due" :min="today"></label>
        <label class="field fu-note"><span>Note to staff <span class="faint">· optional</span></span><input v-model="note" maxlength="1000" placeholder="e.g. Please call the offices about these today."></label>
      </div>
    </div>
    <div class="modal-foot"><span class="small muted fu-sum">{{summary}}</span><button class="btn" @click="close">Cancel</button>
      <button class="btn primary" :disabled="!ready||saving" @click="save">{{saving?'Assigning…':taskCount<=1?'Assign follow-up':'Assign '+taskCount+' follow-ups'}}</button></div>
  </div>
</div>`;

const component = {
  emits: ['toast', 'fail'],
  template: TEMPLATE,
  data: () => ({ open:false, source:'dmts', context:'', loading:false, saving:false, error:'', groups:[], due:'', today:'', note:'', timer:null }),
  computed: {
    picked(){ return this.groups.filter(g => !g.skip).map(g => ({g, keys:g.items.filter(i => i.on).map(i => i.key)})).filter(x => x.keys.length); },
    taskCount(){ return new Set(this.picked.map(x => x.g.person ? x.g.person.id : '?')).size; },
    ready(){ return this.picked.length > 0 && this.picked.every(x => x.g.person) && !!this.due; },
    summary(){ const n = this.picked.reduce((a, x) => a + x.keys.length, 0); const missing = this.picked.some(x => !x.g.person);
      return missing ? 'Choose a person for every group with ticked items.' : n ? n + ' item' + (n === 1 ? '' : 's') + ' → ' + this.taskCount + ' task' + (this.taskCount === 1 ? '' : 's') : 'Tick at least one item.'; },
  },
  mounted(){
    window.ogFollowup = { open:(source, keys, context) => this.start(source, keys, context), can:s => !!(window.ogFollowupCan || {})[s] };
    this.loadCan();
  },
  methods: {
    ini,
    async call(action, {method='GET', params={}, body=null} = {}){
      const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':csrf()}};
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:csrf(), ...body}); }
      const res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, ...params} : {}), opts);
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG.');
      const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.error || j.message || 'Request failed.'); e.status = res.status; throw e; }
      return {data:j.data, message:j.message};
    },
    async loadCan(){ let can = {dmts:false, donation:false};
      try { can = (await this.call('fu_can')).data || can; } catch (e) { /* no Projects access: the buttons stay hidden */ }
      window.ogFollowupCan = can; try { window.dispatchEvent(new CustomEvent('og-followup-ready', {detail:can})); } catch (e) {} },
    async start(source, keys, context){
      keys = Array.from(new Set((keys || []).map(String).filter(Boolean)));
      if (!keys.length) return;
      Object.assign(this, {open:true, source, context:context || '', loading:true, saving:false, error:'', groups:[], note:''});
      try {
        const d = (await this.call('fu_preview', {method:'POST', body:{source, keys}})).data;
        this.today = d.today; this.due = d.due;
        const by = new Map(), skip = [];
        for (const i of d.items) {
          const row = {...i, on:!i.terminal && i.found && !i.open.length};
          if (i.terminal || !i.found) { row.on = false; skip.push(row); continue; }
          const k = i.person ? 'p' + i.person.id : '?';
          if (!by.has(k)) by.set(k, {key:k, person:i.person, suggested:i.person, items:[], q:'', hits:[], skip:false});
          by.get(k).items.push(row);
        }
        const groups = Array.from(by.values()).sort((a, b) => (a.person ? 0 : 1) - (b.person ? 0 : 1) || b.items.length - a.items.length);
        if (skip.length) groups.push({key:'skip', person:null, items:skip, q:'', hits:[], skip:true});
        this.groups = groups;
      } catch (e) { this.error = e.message; }
      finally { this.loading = false; }
    },
    close(){ this.open = false; },
    onCount(g){ return g.items.filter(i => i.on).length; },
    search(g){ clearTimeout(this.timer); const q = g.q.trim();
      this.timer = setTimeout(async () => { try { const r = (await this.call('people', {params:{q}})).data; if (g.q.trim() === q) g.hits = (r || []).slice(0, 8); } catch (e) { g.hits = []; } }, q ? 220 : 0); },
    blurPick(g){ setTimeout(() => { g.hits = []; }, 150); },
    setPerson(g, p){ g.person = {id:p.id, name:p.name}; g.q = ''; g.hits = []; },
    async save(){
      if (!this.ready || this.saving) return; this.saving = true; this.error = '';
      try {
        const r = await this.call('fu_create', {method:'POST', body:{source:this.source, due:this.due, note:this.note, groups:this.picked.map(x => ({assignee:x.g.person.id, keys:x.keys}))}});
        this.open = false; this.$emit('toast', r.message + (r.data.skipped ? ' ' + r.data.skipped + ' item(s) were already completed and left out.' : ''));
      } catch (e) { this.error = e.message; }
      finally { this.saving = false; }
    },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-followup', component));
})();
