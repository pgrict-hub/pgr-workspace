'use strict';
/*
 * v4.11.2: the three panels sit above the service cards (moved in the markup, so keyboard and screen reader order match the screen).
 * v4.11.1: the service cards are in four sections, in this order: My Work, Employee Services, Office Services, More
 *   (og.js svcCards sets each card's group and place; a card it does not list goes to the end of More).
 * v4.10.0: the Announcements feed (assets/feed.js) is the right column; the portal is the left one (.pt-left).
 * Home — the portal (v4.0.7). There is no side menu: the cards are the menu.
 * One screen: a short welcome row, birthdays when shown, three compact panels —
 * Needs your action · This week (with My priorities as a tab) · Projects, then the service cards (My Work, Employee Services, Office Services, More). Details stay in each module; every panel shows
 * a limited number of rows, the total, and a way to see the rest. Data: the shell's feed (og.js: Donations, Facility
 * Scheduler, Job Orders, Projects, Tracking System, Leave and Travel), projects/api.php?action=home and birthdays/api.php.
 */
(() => {
const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const KIND = {ar:['m-donations','gift'], fb:['m-facilities','calendar'], jo:['m-joborders','briefcase'], dm:['m-documents','file'], tk:['m-tasks','check'], leave:['m-leave','calendar'], travel:['m-travel','send']};
const FRESH_MS = 20000;   // coming back to Home within 20 s, with nothing saved meanwhile, shows what was loaded (og.js: window.__ogPostAt is the time of the last save anywhere)
const cache = {h:null, hAt:0, bd:null, bdAt:0};   // lives as long as the page: Home is rebuilt each time you return to it, the data need not be
const fresh = at => !!at && Date.now() - at < FRESH_MS && (window.__ogPostAt || 0) < at;
const ROWS = 4;      // rows a panel shows before "View all"
const PEOPLE = 6;    // birthday people shown before "+N more"
const TEMPLATE = `
<div class="pt pt-has-feed">
<div class="pt-left">
  <header class="pt-hello">
    <div class="pt-hello-t"><h1>{{greeting}}, {{firstName}}</h1><div class="pt-date">{{longToday}}</div></div>
    <div class="pt-chips" aria-label="At a glance">
      <button class="pt-chip" :class="{hot:items.length}" @click="showAll=true;$nextTick(focusActions)"><b>{{items.length}}</b> need{{items.length===1?'s':''}} your action</button>
      <button class="pt-chip" v-if="msg&&msg.available" @click="$emit('go','chat')"><b>{{msg.unread||0}}</b> unread chat{{msg.unread===1?'':'s'}}</button>
      <span class="pt-chip plain" v-if="h"><b>{{h.doneWeek}}</b> task{{h.doneWeek===1?'':'s'}} done this week</span>
    </div>
  </header>

  <section class="bd pt-bd" v-if="bd&&bd.available&&(bd.people.length||bd.me.celebrant)" aria-label="Birthdays today">
    <div class="pt-bd-top">
      <div class="bd-me" v-if="bd.me.celebrant"><strong>Happy Birthday, {{bd.me.first||firstName}}! 🎂</strong><span v-if="!bd.me.hidden"> Everyone at the Governor’s Office greets you today.</span></div>
      <div class="bd-head" v-else><h2>Birthdays today 🎉</h2><small>Say happy birthday when you see them.</small></div>
      <button class="bd-link" v-if="bd.me.celebrant&&!bd.me.hidden" @click="bdHide(true)">Hide my birthday greeting</button>
    </div>
    <div class="bd-list" v-if="bd.people.length">
      <span class="bd-p" :class="{mine:p.me}" v-for="p in shownPeople" :key="p.id||p.name" :title="p.dept||null">
        <span class="bd-av"><img v-if="p.photo" :src="'photo.php?u='+p.id+'&v='+p.photo" alt=""><template v-else>{{bdInit(p.name)}}</template></span>
        <span class="bd-t"><b>{{p.name}}</b><small v-if="p.dept">{{p.dept}}</small></span>
      </span>
      <button class="bd-link" v-if="bd.people.length>PEOPLE" @click="bdAll=!bdAll">{{bdAll?'Show fewer':'+'+(bd.people.length-PEOPLE)+' more'}}</button>
    </div>
    <div class="bd-foot" v-if="bd.me.celebrant&&bd.me.hidden">Your birthday greeting is hidden, so nobody else sees your name. <button class="bd-link" @click="bdHide(false)">Show it again</button></div>
  </section>
  <p class="bd-setup" v-else-if="bd&&bd.setup">Birthday greeting is not working yet: {{bd.setup}}</p>

  <div class="pt-panels">
    <section class="pt-panel pt-actions" aria-labelledby="pt-act" ref="actions">
      <div class="pt-panel-head"><h2 id="pt-act">Needs your action</h2><span class="badge b-err" v-if="items.length">{{items.length}}</span></div>
      <div class="pt-row" v-for="it in shownItems" :key="it.key">
        <span class="pt-ic" :class="kindCls(it)"><og-icon :name="kindIcon(it)" class="sm"></og-icon></span>
        <div class="pt-main"><div class="pt-title">{{it.who}}<span class="pt-what" v-if="clean(it.what)"> · {{clean(it.what)}}</span></div><div class="pt-sub" :class="{warn:it.urgent}">{{it.sub}}</div></div>
        <span class="pt-amt num" v-if="it.amount">{{it.amount}}</span>
        <button v-if="it.actions&&it.actions[0]" class="btn sm" :class="it.urgent?'primary':'tonal'" @click="it.actions[0].run()">{{it.actions[0].label}}</button>
      </div>
      <p class="pt-empty" v-if="!items.length">Nothing needs you right now.</p>
      <button class="btn text sm pt-more" v-if="items.length>ROWS" @click="showAll=!showAll" :aria-expanded="showAll">{{showAll?'Show fewer':'View all '+items.length}}</button>
    </section>

    <section class="pt-panel pt-week" aria-labelledby="pt-wk">
      <div class="pt-panel-head"><h2 id="pt-wk">{{wtab==='week'?'This week':'My priorities'}}</h2>
        <div class="db-tabs pt-tabs" role="tablist" aria-label="This week or My priorities">
          <button class="db-tab" role="tab" :aria-selected="wtab==='week'" :class="{on:wtab==='week'}" @click="wtab='week'">This week</button>
          <button class="db-tab" role="tab" v-if="tk&&tk.available" :aria-selected="wtab==='pri'" :class="{on:wtab==='pri'}" @click="wtab='pri'">My priorities<template v-if="h&&h.overdue.length"> ({{h.overdue.length}})</template></button>
        </div></div>
      <template v-if="wtab==='week'">
        <div class="pt-kpis" v-if="h||(dm&&dm.available)">
          <div v-if="h"><div class="pt-kpi-n">{{h.onTimeRate===null?'—':h.onTimeRate+'%'}}</div><div class="pt-sub">Tasks on time</div></div>
          <div v-if="dm&&dm.available"><div class="pt-kpi-n" :class="{bad:(dm.counts.overdue||0)>0}">{{dm.counts.overdue==null?'—':dm.counts.overdue}}</div><div class="pt-sub">Documents overdue</div></div>
          <div v-if="h"><div class="pt-kpi-n" :class="{bad:h.missedWeek>0}">{{h.missedWeek}}</div><div class="pt-sub">Tasks missed</div></div>
        </div>
        <div class="pt-bars" v-if="h&&h.days.length" aria-label="Tasks completed per day">
          <div class="pt-bar" v-for="(d,i) in h.days" :key="d.day" :title="d.n+' completed'"><span :style="{height:barH(d.n)+'px'}" :class="{future:d.day>h.today}"></span><small>{{DAYS[i]}}</small></div>
        </div>
        <p class="pt-sub" v-if="h&&h.days.length">Tasks completed per day</p>
        <p class="pt-empty" v-if="!h&&!(dm&&dm.available)&&!(tk&&tk.available)">No weekly figures are available for your account.</p>
        <p class="pt-empty" v-else-if="tk&&tk.available&&!h&&!hErr">Loading…</p>
        <p class="pt-empty pt-err" role="alert" v-else-if="tk&&tk.available&&!h">{{hErr}} <button class="btn text sm" @click="load(true)">Try again</button></p>
      </template>
      <template v-else>
        <div class="pt-subtabs" role="tablist" aria-label="Priorities"><button v-for="t in tabs" :key="t[0]" role="tab" :aria-selected="tab===t[0]" :class="{on:tab===t[0]}" @click="tab=t[0]">{{t[1]}}</button></div>
        <button class="pt-row pt-add" @click="$emit('new-task')"><og-icon name="plus" class="sm"></og-icon>Add a task…</button>
        <div class="pt-row pt-task" v-for="t in shownPriorities" :key="t.id" @click="paneId=t.id" role="button" tabindex="0" @keydown.enter="paneId=t.id">
          <span class="tk-check" :class="{done:t.status==='done'}"><og-icon name="check" v-if="t.status==='done'"></og-icon></span>
          <div class="pt-main"><div class="pt-title">{{t.title}}</div><div class="pt-sub">{{t.recurring?'Recurring':(t.projectId?projectName(t.projectId):'From '+t.assigner)}}</div></div>
          <span class="badge" :class="dueCls(t)">{{dueLabel(t)}}</span>
        </div>
        <p class="pt-empty" v-if="h&&!priorities.length">{{tab==='overdue'?'Nothing overdue. Well done.':tab==='completed'?'Nothing completed yet this week.':'Nothing coming up.'}}</p>
        <p class="pt-empty" v-if="!h&&!hErr">Loading…</p>
        <p class="pt-empty pt-err" role="alert" v-if="!h&&hErr">{{hErr}} <button class="btn text sm" @click="load(true)">Try again</button></p>
        <button class="btn text sm pt-more" v-if="priorities.length>ROWS" @click="$emit('go','prj-mine')">View all {{priorities.length}} in My tasks</button>
      </template>
    </section>

    <section class="pt-panel pt-projects" aria-labelledby="pt-proj" v-if="tk&&tk.available">
      <div class="pt-panel-head"><h2 id="pt-proj">Projects</h2><span class="badge b-n" v-if="h&&h.projects.length">{{h.projects.length}}</span><span class="grow"></span><button class="btn outlined sm" @click="$emit('new-project')"><og-icon name="plus" class="sm"></og-icon>Create project</button></div>
      <button class="pt-proj" v-for="p in shownProjects" :key="p.id" @click="openProject(p.id)">
        <span class="pt-proj-ic" :class="'c-'+p.color"><og-icon name="board" class="sm"></og-icon></span>
        <span class="pt-main"><span class="pt-title">{{p.name}}</span><span class="pt-sub">{{p.missed?p.missed+' missed':p.dueSoon?p.dueSoon+' due this week':'On track'}}</span>
          <span class="hm-progress"><span :class="'c-'+p.color" :style="{width:pct(p)+'%'}"></span></span></span>
      </button>
      <p class="pt-empty" v-if="h&&!h.projects.length">No projects yet.</p>
      <p class="pt-empty" v-if="!h&&!hErr">Loading…</p>
      <p class="pt-empty pt-err" role="alert" v-if="!h&&hErr">{{hErr}} <button class="btn text sm" @click="load(true)">Try again</button></p>
      <button class="btn text sm pt-more" v-if="h&&h.projects.length>ROWS" @click="$emit('go','prj-projects')">View all {{h.projects.length}} projects</button>
    </section>
  </div>

  <section class="pt-svc" aria-labelledby="pt-svc-h">
    <h2 id="pt-svc-h" class="sr-only">Services</h2>
    <div class="pt-svc-group" v-for="g in groups" :key="g.key" :data-group="g.key">
      <h3 class="pt-svc-gh" v-if="groups.length>1">{{g.label}}</h3>
      <div class="pt-svc-grid">
        <template v-for="c in g.cards" :key="c.key">
          <a v-if="c.kind==='external'||(c.kind==='handoff'&&!c.post)" class="pt-svc-card" :href="c.url" rel="noopener noreferrer" :data-svc="c.key">
            <span class="pt-svc-ic"><og-icon :name="c.icon"></og-icon></span>
            <span class="pt-svc-t"><span class="pt-svc-label">{{c.label}}</span><span class="pt-svc-desc">{{c.desc}}</span></span>
            <og-icon name="external" class="sm pt-svc-x"></og-icon><span class="sr-only">Opens another system in this tab</span>
          </a>
          <!-- DMTS / OG Workspace: a real form, so it works even before the script loads. sso.php signs the person in over there with a one-time ticket and opens that system's dashboard. -->
          <form v-else-if="c.kind==='handoff'" class="pt-svc-form" method="post" action="sso.php" @submit="c.key==='it_support' ? embed(c, $event) : opening(c, $event)">
            <input type="hidden" name="csrf" :value="csrf"><input type="hidden" name="to" :value="c.to"><input type="hidden" name="go" value="dashboard">
            <button type="submit" class="pt-svc-card" :data-svc="c.key" :aria-busy="busy===c.key?'true':null">
              <span class="pt-svc-ic"><og-icon :name="c.icon"></og-icon></span>
              <span class="pt-svc-t"><span class="pt-svc-label">{{c.label}}</span><span class="pt-svc-desc">{{busy===c.key?'Opening and signing you in…':c.desc}}</span></span>
              <og-icon name="external" class="sm pt-svc-x"></og-icon><span class="sr-only">Opens another system in this tab, already signed in</span>
            </button>
          </form>
          <button v-else type="button" class="pt-svc-card" :data-svc="c.key" @click="$emit('open-service', c)">
            <span class="pt-svc-ic"><og-icon :name="c.icon"></og-icon></span>
            <span class="pt-svc-t"><span class="pt-svc-label">{{c.label}}</span><span class="pt-svc-desc">{{c.desc}}</span></span>
            <span class="count-badge" v-if="c.count">{{c.count}}<span class="sr-only"> waiting for you</span></span>
          </button>
        </template>
      </div>
    </div>
  </section>
</div>
  <aside class="pt-feed-col"><og-memo-card :csrf="csrf" @go="v=>$emit('go',v)" @fail="e=>$emit('fail',e)"></og-memo-card><og-feed :csrf="csrf" :user="user" @toast="m=>$emit('toast',m)" @fail="e=>$emit('fail',e)"></og-feed></aside>
  <og-task-pane v-if="paneId" :id="paneId" :csrf="csrf" :today="h?h.today:''" :members="[]" @close="paneId=0" @changed="load(true)" @toast="m=>$emit('toast',m)" @fail="e=>$emit('fail',e)"></og-task-pane>
</div>`;
const component = {
  props: {items:Array, user:Object, tk:Object, dm:Object, msg:Object, csrf:String, greeting:String, firstName:String, cards:{type:Array, default:() => []}, wfLoaded:Boolean},
  emits: ['go', 'toast', 'fail', 'new-task', 'new-project', 'open-service'],
  template: TEMPLATE,
  data: () => ({ busy:'', bd:null, bdAll:false, h:null, hErr:'', tab:'upcoming', wtab:'week', showAll:false, paneId:0, DAYS, ROWS, PEOPLE, tabs:[['upcoming','Upcoming'], ['overdue','Overdue'], ['completed','Completed']] }),
  computed: {
    /** v4.11.1: the cards, in og.js svcCards' order, under four headings in this order; an empty section is hidden (a heading is shown only when there is more than one section). */
    groups(){ const G = [['work', 'My Work'], ['employee', 'Employee Services'], ['office', 'Office Services'], ['more', 'More']]; return G.map(([k, label]) => ({key:k, label, cards:this.cards.filter(c => (c.group || 'more') === k)})).filter(g => g.cards.length); },
    longToday(){ return new Date().toLocaleDateString('en-PH', {weekday:'long', month:'long', day:'numeric', timeZone:'Asia/Manila'}); },
    shownItems(){ return this.showAll ? this.items : this.items.slice(0, ROWS); },
    shownPeople(){ return this.bdAll ? this.bd.people : this.bd.people.slice(0, PEOPLE); },
    priorities(){ return this.h ? (this.h[this.tab] || []) : []; },
    shownPriorities(){ return this.priorities.slice(0, ROWS); },
    shownProjects(){ return this.h ? this.h.projects.slice(0, ROWS) : []; },
  },
  mounted(){ if (cache.h) this.h = cache.h; if (cache.bd) this.bd = cache.bd; this.load(); this.bdLoad(); window.addEventListener('pageshow', this.reset); },
  unmounted(){ window.removeEventListener('pageshow', this.reset); },
  methods: {
    /** Pressing DMTS / OG Workspace: the browser posts the form; this only shows that something is happening (and forgets it when the person comes back with Back). */
    embed(c, e){ if (e && e.preventDefault) e.preventDefault(); this.$emit('open-service', Object.assign({}, c, {kind:'internal', view:'it-support'})); },   // IT Support opens inside the Workspace (assets/it-support.js); without this script the form still posts to sso.php
    opening(c, e){ if (this.busy === c.key) { if (e && e.preventDefault) e.preventDefault(); return; } this.busy = c.key; setTimeout(() => { if (this.busy === c.key) this.busy = ''; }, 15000); },   // a second press while the first is opening does nothing
    reset(){ this.busy = ''; },
    focusActions(){ const el = this.$refs.actions; if (el && el.scrollIntoView) el.scrollIntoView({block:'nearest', behavior:'smooth'}); },
    /** Your tasks for the Week / Priorities / Projects panels. Shows what it has at once; a failure is shown in the panels with Try again (it used to stay on "Loading…"). */
    async load(force){ if (!this.tk || !this.tk.available) return;
      if (force !== true && cache.h && fresh(cache.hAt)) return;
      this.hErr = '';
      try { const r = await fetch('projects/api.php?action=home', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json();
        if (j.success) { const d = j.data || {}; ['days', 'upcoming', 'overdue', 'completed', 'projects'].forEach(k => { if (!Array.isArray(d[k])) d[k] = []; }); d.doneWeek = d.doneWeek || 0; d.missedWeek = d.missedWeek || 0; if (d.onTimeRate === undefined) d.onTimeRate = null; this.h = d; cache.h = d; cache.hAt = Date.now(); }
        else this.hErr = j.message || 'Your tasks could not be loaded.'; }
      catch (e) { this.hErr = (e && e.message && !/failed to fetch|network|load failed|json/i.test(e.message)) ? e.message : 'Your tasks could not be loaded. Check the connection.'; } },
    async bdLoad(){ if (cache.bd && fresh(cache.bdAt)) return; try { const r = await fetch('birthdays/api.php?action=today', {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); const j = await r.json(); if (j.success) { this.bd = j.data; cache.bd = j.data; cache.bdAt = Date.now(); } } catch (e) { /* the greeting is optional: never in the way */ } },
    async bdHide(on){ try { const r = await fetch('birthdays/api.php', {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json', Accept:'application/json'}, body:JSON.stringify({action:'hide', hidden:on, csrf:this.csrf})}); const j = await r.json(); if (!j.success) throw new Error(j.error || j.message || 'Could not save.'); this.bd = j.data; cache.bd = j.data; cache.bdAt = Date.now(); this.$emit('toast', j.message); } catch (e) { this.$emit('fail', e); } },
    bdInit(n){ return String(n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
    clean(v){ return String(v || '').replace(/^[\s·•\-–—]+/, '').trim(); },
    kindCls(it){ return (KIND[it.kind] || ['m-other'])[0]; }, kindIcon(it){ return it.icon || (KIND[it.kind] || [0, 'bell'])[1]; },
    projectName(id){ const p = this.h && this.h.projects.find(x => x.id === id); return p ? p.name : 'Project'; },
    dueLabel(t){ if (t.status === 'done') return 'Done'; if (t.status === 'missed') { const n = Math.round((new Date(this.h.today) - new Date(t.due)) / 864e5); return n === 1 ? '1 day late' : n + ' days late'; }
      if (t.due === this.h.today) return 'Today'; const d = new Date(t.due + 'T00:00:00'), n = Math.round((d - new Date(this.h.today + 'T00:00:00')) / 864e5);
      return n === 1 ? 'Tomorrow' : n < 7 ? d.toLocaleDateString('en-PH', {weekday:'short'}) : MON[d.getMonth()] + ' ' + d.getDate(); },
    dueCls(t){ return t.status === 'missed' ? 'b-err' : t.status === 'done' ? 'b-ok' : t.due === this.h.today ? 'b-ok' : 'b-n'; },
    barH(n){ const max = Math.max(1, ...this.h.days.map(d => d.n)); return 4 + Math.round(n / max * 44); },
    pct(p){ const n = p.done + p.open + p.missed; return n ? Math.round(p.done * 100 / n) : 0; },
    openProject(id){ sessionStorage.setItem('og-project', String(id)); this.$emit('go', 'prj-project'); },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-home', component));
})();
