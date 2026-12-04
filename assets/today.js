'use strict';
/*
 * TODAY — view 'today', component <og-today>. Server: today/api.php.
 * v4.0: everyone sees their own day first (personal: my tasks, my documents, waiting for my decision). The office-wide
 * management view (v3.29) follows only for the management list; administrators with Workspace settings manage that list.
 */
(() => {
const API = 'today/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DAYS = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const toDate = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null; };
const short = v => { const d = toDate(v); return d ? MON[d.getMonth()] + ' ' + d.getDate() : '—'; };
const peso = v => v === null || v === undefined ? '—' : '₱' + Number(v).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
const pesoShort = v => { v = Number(v || 0); return v >= 1e6 ? '₱' + (v / 1e6).toFixed(v >= 1e7 ? 1 : 2) + 'M' : v >= 1e3 ? '₱' + Math.round(v / 1e3).toLocaleString('en-PH') + 'K' : peso(v); };
const days = d => d === null || d === undefined ? '—' : d < 1 ? Math.max(1, Math.round(d * 24)) + ' h' : Math.round(d) + ' day' + (Math.round(d) === 1 ? '' : 's');

const component = {
  props: {csrf:String, view:String},
  emits: ['go', 'toast', 'fail'],
  data(){ return {d:null, busy:false, error:'', taskTab:'overdue', myTab:'overdue', set:null, setBusy:false, q:'', found:[], timer:null}; },
  watch: { view:{immediate:true, handler(v){ if (v === 'today') this.load(); }} },
  computed: {
    dateLabel(){ const d = toDate(this.d && this.d.date); return d ? DAYS[d.getDay()] + ', ' + MON[d.getMonth()] + ' ' + d.getDate() : ''; },
    taskTabs(){ const t = (this.d && this.d.tasks) || {}; return [['overdue','Overdue'],['today','Due today'],['missed','Missed'],['waiting','Waiting']].filter(x => t[x[0]]); },
    me(){ return (this.d && this.d.personal) || null; },
    myTasks(){ return (this.me && this.me.tasks) || {}; },
    myTabs(){ const t = this.myTasks; return [['overdue','Overdue'],['today','Due today'],['missed','Missed']].filter(x => t[x[0]]); },
    myDocs(){ return (this.me && this.me.documents) || {}; },
    myApprovals(){ return (this.me && this.me.approvals) || []; },
    docs(){ return (this.d && this.d.documents) || {}; },
  },
  methods: {
    short, peso, pesoShort, days,
    num(v){ return v === null || v === undefined ? '—' : v; },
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
    async load(fresh){ this.busy = true; this.error = '';
      try { this.d = await this.call('today', {params:fresh ? {fresh:1} : {}});
        const first = this.taskTabs.find(x => this.d.tasks[x[0]].count); if (first) this.taskTab = first[0];
        const mine = this.myTabs.find(x => this.myTasks[x[0]].count); if (mine) this.myTab = mine[0]; }
      catch (e) { this.error = e.message; } finally { this.busy = false; } },
    openTask(id){ try { sessionStorage.setItem('og-open-task', String(id)); } catch (e) {} this.$emit('go', 'prj-mine'); },
    openDoc(code){ try { sessionStorage.setItem('og-open-doc', code); } catch (e) {} window.dispatchEvent(new CustomEvent('og-open-doc', {detail:code})); },   // v3.59: opens on Today
    insights(tab){ try { sessionStorage.setItem('og-insights-tab', tab); } catch (e) {} this.$emit('go', 'dm-insights'); },
    expected(){ try { sessionStorage.setItem('og-dm-tab', 'expected'); } catch (e) {} this.$emit('go', 'dm-queue-incoming'); },
    where(r){ return r.state === 'transit' ? 'on the way to ' + r.where : r.state === 'floating' ? 'floating (not sent to an office)' : 'at ' + r.where; },
    async openSettings(){ this.setBusy = true; try { const s = await this.call('settings'); this.set = {...s, offices:s.digestOffices.join(', '), useDefault:s.default}; } catch (e) { this.$emit('fail', e); } finally { this.setBusy = false; } },
    search(){ clearTimeout(this.timer); this.timer = setTimeout(async () => { try { this.found = this.q.trim().length < 2 ? [] : await this.call('people', {params:{q:this.q}}); } catch (e) { this.found = []; } }, 250); },
    add(p){ if (!this.set.management.some(x => x.id === p.id)) this.set.management.push({...p, active:true}); this.set.useDefault = false; this.q = ''; this.found = []; },
    remove(p){ this.set.management = this.set.management.filter(x => x.id !== p.id); this.set.useDefault = false; },
    async save(){ this.setBusy = true;
      try { await this.call('settings_save', {method:'POST', body:{management:this.set.management.map(x => x.id), useDefault:this.set.useDefault, digestOffices:this.set.offices.split(/[,\s]+/).filter(Boolean)}}); this.set = null; this.load(true); }
      catch (e) { this.$emit('fail', e); } finally { this.setBusy = false; } },
  },
  template: `<section class="og-today" v-if="view==='today'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="calendar"></og-icon></div><h1>Today</h1><p>{{dateLabel}} — {{d&&d.member?'your day first, then what needs the office’s attention':'your tasks, your documents and what waits for your decision'}}.</p></div>
      <div class="page-actions"><button class="btn" @click="load(true)" :disabled="busy"><og-icon name="repeat" class="sm"></og-icon>Refresh</button>
        <button class="btn icon" v-if="d&&d.super" @click="openSettings" title="Who sees Today and the weekly digest" aria-label="Today settings"><og-icon name="edit"></og-icon></button></div></div>
    <div class="callout warn" v-if="error"><og-icon name="alert"></og-icon><div class="small">{{error}}</div></div>
    <div v-if="busy&&!d" class="empty">Loading…</div>
    <template v-if="d">
      <template v-if="me">
      <div class="kpis today-kpis">
        <button class="kpi" v-for="t in myTabs" :key="'m'+t[0]" :class="{hot:myTasks[t[0]].count&&t[0]!=='today', on:myTab===t[0]}" @click="myTab=t[0]"><div class="kpi-label">My tasks · {{t[1]}}</div><div class="kpi-value">{{myTasks[t[0]].count}}</div></button>
        <button class="kpi" v-if="myDocs.available" @click="$emit('go','dm-queue-incoming')"><div class="kpi-label">Coming to my office</div><div class="kpi-value">{{num(myDocs.counts.incoming)}}</div><div class="kpi-note">{{myDocs.office}}</div></button>
        <button class="kpi" v-if="myDocs.available" @click="$emit('go','dm-act-pending')" :class="{hot:myDocs.counts.mine}"><div class="kpi-label">Documents I hold</div><div class="kpi-value">{{num(myDocs.counts.mine)}}</div><div class="kpi-note" v-if="myDocs.counts.transfers">{{myDocs.counts.transfers}} handed to me</div></button>
        <button class="kpi" v-for="a in myApprovals" :key="a.module" :class="{hot:a.count}" @click="$emit('go',a.view)"><div class="kpi-label">{{a.label}}</div><div class="kpi-value">{{a.count}}</div></button>
      </div>
      <div class="today-grid">
        <div class="card">
          <div class="section-head"><h2>My tasks</h2><button class="link small" @click="$emit('go','prj-mine')">All my tasks</button></div>
          <p class="empty left" v-if="myTasks.off">Projects is turned off for your account.</p>
          <div class="callout warn" v-else-if="myTasks.error"><og-icon name="alert"></og-icon><div class="small">{{myTasks.error}}</div></div>
          <p class="empty left" v-else-if="!myTasks.available">Projects is not set up yet.</p>
          <template v-else>
            <div class="db-tabs"><button class="db-tab" v-for="t in myTabs" :key="t[0]" :class="{on:myTab===t[0]}" @click="myTab=t[0]">{{t[1]}} <span class="count-badge soft" v-if="myTasks[t[0]].count">{{myTasks[t[0]].count}}</span></button></div>
            <ul class="today-list"><li v-for="t in myTasks[myTab].rows" :key="t.id" @click="openTask(t.id)">
              <div><strong>{{t.title}}</strong><div class="small muted">from {{t.assigner}}<template v-if="t.project"> · {{t.project}}</template></div></div>
              <span class="tag" :class="t.status==='missed'?'declined':(myTab==='overdue'?'warn':'plain')">{{t.status==='missed'?'Missed':'Due'}} {{short(t.due)}}<template v-if="t.dueTime"> {{t.dueTime}}</template></span></li></ul>
            <p class="empty left" v-if="!myTasks[myTab].rows.length">Nothing here.</p>
            <p class="small muted" v-else-if="myTasks[myTab].count>myTasks[myTab].rows.length">and {{myTasks[myTab].count-myTasks[myTab].rows.length}} more</p>
          </template>
        </div>
        <div class="card">
          <div class="section-head"><h2>My documents</h2><button class="link small" v-if="myDocs.available" @click="$emit('go','dm-act-pending')">My Actions</button></div>
          <p class="empty left" v-if="myDocs.off">The Tracking System is turned off for your account.</p>
          <div class="callout warn" v-else-if="myDocs.error"><og-icon name="alert"></og-icon><div class="small">{{myDocs.error}}</div></div>
          <p class="empty left" v-else-if="!myDocs.available">The Tracking System is not linked.</p>
          <ul class="today-list" v-else>
            <li @click="$emit('go','dm-queue-incoming')"><div><strong>Coming to {{myDocs.office}}</strong><div class="small muted">released to your office, not received yet</div></div><span class="tag plain">{{num(myDocs.counts.incoming)}}</span></li>
            <li @click="$emit('go','dm-queue-pending')"><div><strong>In {{myDocs.office}}</strong><div class="small muted">received and still there<template v-if="myDocs.counts.overdue"> · {{myDocs.counts.overdue}} for 3 days or more</template></div></div><span class="tag" :class="myDocs.counts.overdue?'warn':'plain'">{{num(myDocs.counts.pending)}}</span></li>
            <li @click="$emit('go','dm-act-pending')"><div><strong>Held by me</strong><div class="small muted">documents you received and still hold</div></div><span class="tag plain">{{num(myDocs.counts.mine)}}</span></li>
            <li @click="$emit('go','dm-my-processing')"><div><strong>My documents in other offices</strong><div class="small muted">created by you, being processed elsewhere</div></div><span class="tag plain">{{num(myDocs.counts.processing)}}</span></li>
            <li v-if="myDocs.counts.transfers" @click="$emit('go','dm-act-incoming')"><div><strong>Handed to me</strong><div class="small muted">transfers waiting for you to accept</div></div><span class="tag warn">{{myDocs.counts.transfers}}</span></li>
          </ul>
        </div>
        <div class="card">
          <div class="section-head"><h2>Waiting for my decision</h2></div>
          <ul class="today-list" v-if="myApprovals.length"><li v-for="a in myApprovals" :key="a.module" @click="$emit('go',a.view)"><div><strong>{{a.label}}</strong></div><span class="tag" :class="a.count?'warn':'plain'">{{a.count}}</span></li></ul>
          <p class="empty left" v-else>Nothing is assigned to you for a decision.</p>
        </div>
      </div>
      </template>
      <div class="today-docs"><slot></slot></div><!-- the Tracking Dashboard of your own office -->
      <template v-if="d.member">
      <h2 class="today-section">Office of the Governor — management view</h2>
      <div class="kpis today-kpis">
        <button class="kpi" v-for="t in taskTabs" :key="t[0]" :class="{hot:d.tasks[t[0]].count, on:taskTab===t[0]}" @click="taskTab=t[0]"><div class="kpi-label">Tasks · {{t[1]}}</div><div class="kpi-value">{{d.tasks[t[0]].count}}</div></button>
        <button class="kpi" v-if="docs.available" @click="expected"><div class="kpi-label">Documents expected</div><div class="kpi-value">{{docs.expected&&docs.expected.incoming!==null?docs.expected.incoming:'—'}}</div><div class="kpi-note">on the way to {{docs.offices.join(', ')}}</div></button>
        <button class="kpi" v-if="docs.available" @click="insights('money')"><div class="kpi-label">Money waiting in documents</div><div class="kpi-value">{{pesoShort(docs.moneyTotal)}}</div><div class="kpi-note">{{docs.moneyDocs}} documents</div></button>
      </div>
      <div class="today-grid">
        <div class="card">
          <div class="section-head"><h2>Urgent tasks</h2><button class="link small" @click="$emit('go','prj-monitoring')">Monitoring</button></div>
          <div class="callout warn" v-if="d.tasks.error"><og-icon name="alert"></og-icon><div class="small">{{d.tasks.error}}</div></div>
          <p class="empty left" v-else-if="!d.tasks.available">Projects is not set up yet.</p>
          <template v-else>
            <div class="db-tabs"><button class="db-tab" v-for="t in taskTabs" :key="t[0]" :class="{on:taskTab===t[0]}" @click="taskTab=t[0]">{{t[1]}} <span class="count-badge soft" v-if="d.tasks[t[0]].count">{{d.tasks[t[0]].count}}</span></button></div>
            <ul class="today-list"><li v-for="t in d.tasks[taskTab].rows" :key="t.id" @click="openTask(t.id)" :data-anchor="'t-'+t.id">
              <div><strong>{{t.title}}</strong><div class="small muted">{{t.assignee}}<template v-if="t.project"> · {{t.project}}</template><template v-if="t.waiting"> · waiting for: {{t.waiting.note}}</template></div></div>
              <span class="tag" :class="t.status==='missed'?'declined':(taskTab==='overdue'?'warn':'plain')">{{t.status==='missed'?'Missed':'Due'}} {{short(t.due)}}<template v-if="t.dueTime"> {{t.dueTime}}</template></span></li></ul>
            <p class="empty left" v-if="!d.tasks[taskTab].rows.length">Nothing here.</p>
            <p class="small muted" v-else-if="d.tasks[taskTab].count>d.tasks[taskTab].rows.length">and {{d.tasks[taskTab].count-d.tasks[taskTab].rows.length}} more</p>
          </template>
        </div>
        <div class="card">
          <div class="section-head"><h2>Oldest in the Governor’s office</h2><button class="link small" @click="insights('digest')">Weekly digest</button></div>
          <div class="callout warn" v-if="docs.error"><og-icon name="alert"></og-icon><div class="small">{{docs.error}}</div></div>
          <p class="empty left" v-else-if="!docs.available">DMTS is not linked.</p>
          <template v-else>
            <p class="small muted">{{docs.held}} document{{docs.held===1?'':'s'}} held now at {{docs.offices.join(', ')}}.</p>
            <ul class="today-list"><li v-for="r in docs.oldest" :key="r.code" @click="openDoc(r.code)"><div><span class="track-code">{{r.code}}</span> {{r.type}}<div class="small muted ellipsis">{{r.purpose}}<template v-if="r.holder"> · received by {{r.holder}}</template></div></div><span class="tag warn">{{days(r.days)}}</span></li></ul>
            <p class="empty left" v-if="!docs.oldest.length">Nothing is waiting in the office.</p>
          </template>
        </div>
        <div class="card" v-if="docs.available">
          <div class="section-head"><h2>Money waiting in documents</h2><button class="link small" @click="insights('money')">Money in process</button></div>
          <ul class="today-list"><li v-for="r in docs.money" :key="r.code" @click="openDoc(r.code)"><div><strong>{{peso(r.amount)}}</strong> <span class="small">{{r.type}}</span><div class="small muted">{{where(r)}}<template v-if="r.payee"> · {{r.payee}}</template></div></div><span class="track-code small">{{r.code}}</span></li></ul>
          <p class="empty left" v-if="!docs.money.length">No amounts waiting.</p>
        </div>
        <div class="card">
          <div class="section-head"><h2>Quick links</h2></div>
          <div class="today-links">
            <button class="btn" @click="expected"><og-icon name="inbox" class="sm"></og-icon>Documents expected</button>
            <button class="btn" @click="insights('unusual')"><og-icon name="clock" class="sm"></og-icon>Taking longer than usual</button>
            <button class="btn" @click="insights('board')"><og-icon name="board" class="sm"></og-icon>Turnaround by office</button>
            <button class="btn" @click="insights('digest')"><og-icon name="printer" class="sm"></og-icon>Weekly digest</button>
            <button class="btn" @click="$emit('go','prj-monitoring')"><og-icon name="users" class="sm"></og-icon>Tasks monitoring</button>
            <button class="btn" @click="$emit('go','chat')"><og-icon name="mail" class="sm"></og-icon>Chats</button>
          </div>
        </div>
      </div>
      </template>
    </template>

    <div class="modal-backdrop" v-if="set" @click.self="set=null">
      <div class="modal" role="dialog" aria-modal="true" aria-labelledby="today-set-title">
        <div class="modal-head"><div><h2 id="today-set-title">Today settings</h2><div class="sub">Who sees Today and receives the Monday digest, and which DMTS office is the Governor’s.</div></div><button class="btn icon ghost" @click="set=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
        <div class="modal-body">
          <label class="check"><input type="checkbox" v-model="set.useDefault"> Every administrator (default)</label>
          <div class="dmi-chips" v-if="!set.useDefault"><span class="chip" v-for="p in set.management" :key="p.id">{{p.name}}<button class="chip-x" @click="remove(p)" :aria-label="'Remove '+p.name">×</button></span><span class="small muted" v-if="!set.management.length">Nobody yet — nobody sees the office-wide view or gets the digest.</span></div>
          <div v-if="!set.useDefault" class="today-add"><input type="search" v-model="q" @input="search" placeholder="Add a person…" aria-label="Add a person">
            <ul class="today-found" v-if="found.length"><li v-for="p in found" :key="p.id"><button class="link" @click="add(p)">{{p.name}}</button> <span class="small muted">{{p.role==='super_admin'?'Administrator':''}}</span></li></ul></div>
          <label class="field" style="margin-top:14px"><span>Governor’s DMTS office(s) — abbreviations, comma separated</span><input v-model="set.offices" :placeholder="set.defaultDigestOffices.join(', ')"></label>
        </div>
        <div class="modal-foot"><button class="btn" @click="set=null">Cancel</button><button class="btn primary" @click="save" :disabled="setBusy">Save</button></div>
      </div>
    </div>
  </section>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-today', component));
})();
