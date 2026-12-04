/*
 * PGR-WORKSPACE v4.16.0 - three more tabs of a project (assets/projects_lists.js shows them):
 *   og-prj-timeline   the tasks as bars from their start date (optional) to their due date, by section; drag a bar to move it, drag its end to change the due date
 *   og-prj-dashboard  progress, overdue work, open tasks by section and by person, what is due in the coming weeks, what was completed each week
 *   og-prj-messages   a conversation for everyone in the project (projects/api.php: messages, message_post, message_delete)
 * Needs database script 077; before it the tabs are not offered.
 */
(() => {
const API = 'projects/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DAY = 864e5;
const ms = d => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d || '')); return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) : NaN; };
const iso = t => new Date(t).toISOString().slice(0, 10);
const add = (d, n) => iso(ms(d) + n * DAY);
const diff = (a, b) => Math.round((ms(b) - ms(a)) / DAY);
const fmt = d => { const x = new Date(ms(d)); return isNaN(x) ? '' : MON[x.getUTCMonth()] + ' ' + x.getUTCDate(); };
const ini = n => String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase();
const utc = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? new Date(Date.UTC(+m[1], m[2] - 1, +m[3], +m[4], +m[5])) : null; };
const stamp = v => { const d = utc(v); if (!d) return ''; const h = d.getHours(); return MON[d.getMonth()] + ' ' + d.getDate() + ', ' + ((h % 12) || 12) + ':' + String(d.getMinutes()).padStart(2, '0') + (h < 12 ? ' AM' : ' PM'); };
async function api(csrf, action, o = {}) {
  const method = o.method || 'GET';
  const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':csrf}};
  if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, ...(o.body || {})}); }
  const res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, ...(o.params || {})} : {}), opts);
  let j = {}; try { j = await res.json(); } catch {}
  if (!res.ok || !j.success) { const e = Error(j.error || j.message || 'Request failed.'); e.status = res.status; throw e; }
  return j;
}

/* ================================================================ Timeline */
const timeline = {
  props: {p:Object, groups:Array, canEdit:Function, paneId:Number},
  emits: ['open', 'dates', 'toast'],
  template: `
<div class="pv-tl">
  <div class="pv-tl-bar"><div class="pv-seg" role="group" aria-label="Zoom"><button type="button" :class="{on:zoom==='weeks'}" :aria-pressed="zoom==='weeks'" @click="setZoom('weeks')">Weeks</button><button type="button" :class="{on:zoom==='months'}" :aria-pressed="zoom==='months'" @click="setZoom('months')">Months</button></div>
    <button class="btn sm" @click="toToday">Today</button><span style="flex:1"></span>
    <span class="small muted">Drag a bar to move the task, or its right end to change the due date. Set a start date in the task to make it longer than a day.</span></div>
  <div class="pv-tl-scroll" ref="scroll">
    <div class="pv-tl-inner" :style="{width:(NAME_W+days.length*dw)+'px'}">
      <div class="pv-tl-head">
        <div class="pv-tl-corner">Task</div>
        <div class="pv-tl-scale" :style="{width:days.length*dw+'px'}">
          <div class="pv-tl-months"><span v-for="m in months" :key="m.key" :style="{left:m.left+'px',width:m.width+'px'}">{{m.label}}</span></div>
          <div class="pv-tl-days"><span v-for="(d,i) in days" :key="d.date" v-show="zoom==='weeks'||d.dow===1" :class="{we:d.dow===0||d.dow===6, today:d.date===p.today}" :style="{left:i*dw+'px',width:(zoom==='weeks'?dw:dw*7)+'px'}">{{zoom==='weeks'?d.n:fmtDate(d.date)}}</span></div>
        </div>
      </div>
      <div class="pv-tl-body">
        <div class="pv-tl-today" v-if="todayX!==null" :style="{left:(NAME_W+todayX)+'px'}" aria-hidden="true"></div>
        <template v-for="g in groups" :key="g.key">
          <div class="pv-tl-sec"><div class="pv-tl-name"><strong>{{g.name}}</strong><span class="small faint">{{g.tasks.length}}</span></div><div class="pv-tl-track" :style="trackStyle"></div></div>
          <div class="pv-tl-row" v-for="t in g.tasks" :key="t.id" :class="{on:paneId===t.id}">
            <button type="button" class="pv-tl-name pv-tl-task" @click="$emit('open',t.id)" :title="t.title"><span class="pv-dot" :class="t.status"></span><span class="pv-ell">{{t.title}}</span></button>
            <div class="pv-tl-track" :style="trackStyle">
              <button type="button" class="pv-bar" :class="[t.status, {nostart:!t.start, moving:drag&&drag.t.id===t.id, locked:!movable(t)}]" :style="barStyle(t)"
                @pointerdown="down($event,t,'move')" @click.prevent="clicked(t)" :aria-label="t.title+', '+(t.start?fmtDate(t.start)+' to ':'due ')+fmtDate(t.due)"
                :data-tip="t.title+' \\u00b7 '+(t.start?fmtDate(t.start)+' \\u2013 ':'due ')+fmtDate(t.due)+(t.assignee?' \\u00b7 '+t.assignee:'')">
                <span class="pv-bar-label">{{t.assignee?ini(t.assignee):''}}</span><span class="pv-bar-end" v-if="movable(t)" @pointerdown.stop="down($event,t,'end')" aria-hidden="true"></span></button>
              <span class="pv-bar-title" :style="{left:(barLeft(t)+barWidth(t)+6)+'px'}">{{t.title}}</span>
            </div>
          </div>
        </template>
        <p class="hm-empty" v-if="!groups.some(g=>g.tasks.length)">No tasks match. Clear the filters or add a task in the List.</p>
      </div>
    </div>
  </div>
</div>`,
  data: () => ({ zoom:'weeks', NAME_W:window.matchMedia && window.matchMedia('(max-width: 900px)').matches ? 170 : 260, drag:null, moved:false }),
  computed: {
    dw(){ return this.zoom === 'weeks' ? 34 : 9; },
    tasks(){ return this.groups.flatMap(g => g.tasks); },
    range(){ const today = this.p.today; let lo = today, hi = today;
      for (const t of this.tasks) { const s = t.start || t.due; if (s && s < lo) lo = s; if (t.due && t.due > hi) hi = t.due; }
      lo = add(lo, -7); hi = add(hi, this.zoom === 'weeks' ? 21 : 60);
      if (diff(lo, hi) > 540) lo = add(hi, -540);
      const dow = new Date(ms(lo)).getUTCDay(); lo = add(lo, -((dow + 6) % 7));   // start on a Monday
      return {lo, n:diff(lo, hi) + 1}; },
    days(){ const out = []; for (let i = 0; i < this.range.n; i++) { const d = add(this.range.lo, i), x = new Date(ms(d)); out.push({date:d, n:x.getUTCDate(), dow:x.getUTCDay()}); } return out; },
    months(){ const out = []; let cur = null;
      this.days.forEach((d, i) => { const k = d.date.slice(0, 7); if (!cur || cur.key !== k) { cur = {key:k, label:MON[+k.slice(5) - 1] + ' ' + k.slice(0, 4), left:i * this.dw, width:0}; out.push(cur); } cur.width += this.dw; });
      return out; },
    todayX(){ const i = diff(this.range.lo, this.p.today); return i >= 0 && i < this.range.n ? i * this.dw + this.dw / 2 : null; },
    trackStyle(){ return {width:this.range.n * this.dw + 'px', backgroundSize:(this.zoom === 'weeks' ? this.dw * 7 : this.dw * 7) + 'px 100%', backgroundPosition:'0 0'}; },
  },
  mounted(){ this.$nextTick(this.toToday); },
  beforeUnmount(){ this.stop(); },
  methods: {
    ini, fmtDate:fmt,
    setZoom(z){ this.zoom = z; this.$nextTick(this.toToday); },
    toToday(){ const el = this.$refs.scroll; if (el && this.todayX !== null) el.scrollLeft = Math.max(0, this.todayX - 240); },
    movable(t){ return t.status !== 'done' && !this.p.project.archived && this.canEdit(t); },
    shift(t){ return this.drag && this.drag.t.id === t.id ? this.drag.days : 0; },
    barLeft(t){ const s = t.start || t.due, k = this.drag && this.drag.t.id === t.id && this.drag.mode === 'move' ? this.drag.days : 0; return (diff(this.range.lo, s) + k) * this.dw; },
    barWidth(t){ const s = t.start || t.due, k = this.drag && this.drag.t.id === t.id && this.drag.mode === 'end' ? this.drag.days : 0; return Math.max(1, diff(s, t.due) + 1 + k) * this.dw - 2; },
    barStyle(t){ return {left:this.barLeft(t) + 'px', width:this.barWidth(t) + 'px'}; },
    down(e, t, mode){ if (e.button !== 0 || !this.movable(t)) return; e.preventDefault(); this.moved = false;
      this.drag = {t, mode, x:e.clientX, days:0};
      this._mv = ev => { const d = Math.round((ev.clientX - this.drag.x) / this.dw); if (Math.abs(ev.clientX - this.drag.x) > 4) this.moved = true;
        if (this.drag.mode === 'end') { const s = t.start || t.due; this.drag.days = Math.max(d, diff(t.due, s)); } else this.drag.days = d; };
      this._up = () => { const dr = this.drag; this.stop(); if (!dr || !dr.days) return;
        const due = add(t.due, dr.days), start = dr.mode === 'move' && t.start ? add(t.start, dr.days) : (t.start || '');
        if (due < this.p.today) { this.$emit('toast', 'A due date cannot be in the past. Drag it to today or later.'); return; }
        this.$emit('dates', t, start, due); };
      window.addEventListener('pointermove', this._mv); window.addEventListener('pointerup', this._up, {once:true}); },
    stop(){ if (this._mv) window.removeEventListener('pointermove', this._mv); if (this._up) window.removeEventListener('pointerup', this._up); this._mv = this._up = null; this.drag = null; },
    clicked(t){ if (this.moved) { this.moved = false; return; } this.$emit('open', t.id); },
  },
};

/* ================================================================ Dashboard */
const dashboard = {
  props: {p:Object},
  emits: ['open', 'tab'],
  template: `
<div class="pv-dash">
  <div class="pv-kpis">
    <button type="button" class="pj2-card pv-kpi" v-for="k in kpis" :key="k.key" @click="$emit('tab','list')" :data-tip="k.tip"><span class="small muted">{{k.label}}</span><span class="kpi-n" :class="k.cls">{{k.n}}</span></button>
  </div>
  <div class="pv-grid">
    <section class="pj2-card pv-chart"><h2>Tasks by completion status</h2>
      <div class="pv-stack" v-if="total" role="img" :aria-label="statusParts.map(s=>s.label+' '+s.n).join(', ')"><span v-for="s in statusParts" :key="s.key" v-show="s.n" :class="'pv-s-'+s.key" :style="{flexGrow:s.n}" :data-tip="s.label+': '+s.n+' ('+pct(s.n)+'%)'"></span></div>
      <ul class="pv-legend" v-if="total"><li v-for="s in statusParts" :key="s.key"><span class="pv-key" :class="'pv-s-'+s.key"></span>{{s.label}} <b>{{s.n}}</b> <span class="faint">{{pct(s.n)}}%</span></li></ul>
      <p class="hm-empty" v-else>No tasks yet.</p></section>
    <section class="pj2-card pv-chart"><h2>Due in the coming weeks</h2><p class="small muted">Tasks not yet done, by when they are due.</p>
      <div class="pv-cols" role="img" :aria-label="upcoming.map(u=>u.label+' '+u.n).join(', ')"><div class="pv-col" v-for="u in upcoming" :key="u.key" :data-tip="u.label+': '+u.n">
        <span class="pv-col-n">{{u.n}}</span><span class="pv-col-bar" :class="{bad:u.key==='over'}" :style="{height:colH(u.n,upMax)}"></span><span class="pv-col-l">{{u.label}}</span></div></div></section>
    <section class="pj2-card pv-chart"><h2>Open tasks by section</h2>
      <div class="pv-rows" v-if="bySection.length"><div class="pv-row" v-for="r in bySection" :key="r.name" :data-tip="r.name+': '+r.n+' open'+(r.late?', '+r.late+' overdue':'')"><span class="pv-row-l"><span class="pv-ell">{{r.name}}</span></span><span class="pv-row-t"><span :style="{width:barW(r.n,secMax)}"></span></span><span class="pv-row-n">{{r.n}}<span class="warn-text" v-if="r.late"> &middot; {{r.late}} late</span></span></div></div>
      <p class="hm-empty" v-else>Nothing open.</p></section>
    <section class="pj2-card pv-chart"><h2>Open tasks by person</h2>
      <div class="pv-rows" v-if="byPerson.length"><div class="pv-row" v-for="r in byPerson" :key="r.name" :data-tip="r.name+': '+r.n+' open'+(r.late?', '+r.late+' overdue':'')"><span class="pv-row-l"><span class="avatar xs">{{ini(r.name)}}</span><span class="pv-ell">{{r.name}}</span></span><span class="pv-row-t"><span :style="{width:barW(r.n,personMax)}"></span></span><span class="pv-row-n">{{r.n}}<span class="warn-text" v-if="r.late"> &middot; {{r.late}} late</span></span></div></div>
      <p class="hm-empty" v-else>Nobody has open tasks.</p></section>
    <section class="pj2-card pv-chart pv-wide"><h2>Completed each week</h2><p class="small muted">The last 8 weeks, Monday to Sunday.</p>
      <div class="pv-cols" role="img" :aria-label="weekly.map(u=>u.label+' '+u.n).join(', ')"><div class="pv-col" v-for="u in weekly" :key="u.key" :data-tip="'Week of '+u.label+': '+u.n+' completed'">
        <span class="pv-col-n">{{u.n}}</span><span class="pv-col-bar ok" :style="{height:colH(u.n,weekMax)}"></span><span class="pv-col-l">{{u.label}}</span></div></div></section>
    <section class="pj2-card pv-chart pv-wide" v-if="overdueList.length"><h2>Overdue</h2>
      <div class="hm-row hm-task" v-for="t in overdueList" :key="t.id" @click="$emit('open',t.id)"><span class="badge b-err">{{fmtDate(t.due)}}</span><div class="hm-main"><div class="hm-title" style="font-weight:500">{{t.title}}</div><div class="hm-sub">{{t.assignee}}</div></div></div></section>
  </div>
</div>`,
  computed: {
    today(){ return this.p.today; },
    open(){ return this.p.tasks.filter(t => t.status !== 'done'); },
    late(){ return this.open.filter(t => t.status === 'missed' || t.due < this.today); },
    total(){ return this.p.tasks.length; },
    done(){ return this.p.tasks.length - this.open.length; },
    kpis(){ return [{key:'done', label:'Completed tasks', n:this.done, cls:this.done ? 'ok' : '', tip:'Marked done'}, {key:'open', label:'Incomplete tasks', n:this.open.length, cls:'', tip:'Not yet done'},
      {key:'late', label:'Overdue tasks', n:this.late.length, cls:this.late.length ? 'bad' : '', tip:'Missed, or past the due date'}, {key:'total', label:'Total tasks', n:this.total, cls:'', tip:'Every task of the project except cancelled ones'}]; },
    statusParts(){ return [{key:'done', label:'Completed', n:this.done}, {key:'open', label:'Incomplete, on time', n:this.open.length - this.late.length}, {key:'late', label:'Overdue', n:this.late.length}]; },
    upcoming(){ const mon = add(this.today, -((new Date(ms(this.today)).getUTCDay() + 6) % 7)); const b = [{key:'over', label:'Overdue', n:0}];
      ['This week', 'Next week', 'In 2 weeks', 'In 3 weeks'].forEach((l, i) => b.push({key:'w' + i, label:l, n:0, from:add(mon, i * 7), to:add(mon, i * 7 + 6)})); b.push({key:'later', label:'Later', n:0});
      for (const t of this.open) { if (t.status === 'missed' || t.due < this.today) { b[0].n++; continue; } const w = b.find(x => x.from && t.due >= x.from && t.due <= x.to); (w || b[b.length - 1]).n++; }
      return b; },
    upMax(){ return Math.max(1, ...this.upcoming.map(u => u.n)); },
    bySection(){ const names = new Map((this.p.sections || []).map(s => [s.id, s.name])), m = new Map();
      for (const t of this.open) { const k = t.sectionId && names.has(t.sectionId) ? names.get(t.sectionId) : 'No section'; const r = m.get(k) || {name:k, n:0, late:0}; r.n++; if (t.status === 'missed' || t.due < this.today) r.late++; m.set(k, r); }
      const order = (this.p.sections || []).map(s => s.name).concat('No section'); return [...m.values()].sort((a, b) => order.indexOf(a.name) - order.indexOf(b.name)); },
    secMax(){ return Math.max(1, ...this.bySection.map(r => r.n)); },
    byPerson(){ const m = new Map();
      for (const t of this.open) for (const c of (t.collaborators && t.collaborators.length ? t.collaborators : [{id:t.assigneeId, name:t.assignee}])) { const r = m.get(c.id) || {name:c.name, n:0, late:0}; r.n++; if (t.status === 'missed' || t.due < this.today) r.late++; m.set(c.id, r); }
      const rows = [...m.values()].sort((a, b) => b.n - a.n || a.name.localeCompare(b.name));
      if (rows.length <= 8) return rows; const rest = rows.slice(7); return rows.slice(0, 7).concat([{name:rest.length + ' others', n:rest.reduce((s, r) => s + r.n, 0), late:rest.reduce((s, r) => s + r.late, 0)}]); },
    personMax(){ return Math.max(1, ...this.byPerson.map(r => r.n)); },
    weekly(){ const mon = add(this.today, -((new Date(ms(this.today)).getUTCDay() + 6) % 7)), out = [];
      for (let i = 7; i >= 0; i--) { const from = add(mon, -7 * i); out.push({key:from, label:fmt(from), from, to:add(from, 6), n:0}); }
      for (const t of this.p.tasks) { if (t.status !== 'done' || !t.completedAt) continue; const d = utc(t.completedAt); if (!d) continue;
        const day = iso(d.getTime() + 8 * 36e5); const w = out.find(x => day >= x.from && day <= x.to); if (w) w.n++; }   // completedAt is UTC; the week is counted in Manila time
      return out; },
    weekMax(){ return Math.max(1, ...this.weekly.map(u => u.n)); },
    overdueList(){ return this.late.slice().sort((a, b) => a.due.localeCompare(b.due)).slice(0, 8); },
  },
  methods: {
    ini, fmtDate:fmt,
    pct(n){ return this.total ? Math.round(n * 100 / this.total) : 0; },
    barW(n, max){ return Math.max(2, Math.round(n * 100 / max)) + '%'; },
    colH(n, max){ return n ? Math.max(4, Math.round(n * 120 / max)) + 'px' : '0px'; },
  },
};

/* ================================================================ Messages */
const messages = {
  props: {pid:Number, csrf:String, me:String, focus:String},
  emits: ['toast', 'fail', 'focused'],
  template: `
<div class="pv-msgs pj2-card">
  <div class="hm-card-head"><h2>Messages</h2><span class="small muted">Everyone in the project sees these and is notified of new ones.</span></div>
  <div class="pv-msg-list" ref="list" aria-live="polite">
    <p class="hm-empty" v-if="loading&&!rows.length">Loading&hellip;</p>
    <p class="hm-empty" v-else-if="!rows.length">No messages yet. Start the conversation: share an update, ask a question or agree on the next steps.</p>
    <article class="pv-msg" v-for="m in rows" :key="m.id" :id="m.anchor" :class="{mine:m.byId===me}">
      <span class="avatar sm">{{ini(m.by)}}</span>
      <div class="pv-msg-main"><div class="pv-msg-head"><strong>{{m.by}}</strong><span class="small faint">{{stamp(m.at)}}</span>
        <button v-if="m.canDelete" class="btn icon sm ghost pv-msg-del" @click="del(m)" :aria-label="'Remove message from '+stamp(m.at)" data-tip="Remove"><og-icon name="trash" class="sm"></og-icon></button></div>
        <div class="pv-msg-text">{{m.text}}</div></div>
    </article>
  </div>
  <form class="pv-msg-form" v-if="canPost" @submit.prevent="send">
    <label class="sr-only" for="pv-msg-in">Message</label>
    <textarea id="pv-msg-in" v-model="text" rows="3" maxlength="4000" placeholder="Write a message to the project" @keydown.ctrl.enter.prevent="send" @keydown.meta.enter.prevent="send"></textarea>
    <div class="pv-msg-foot"><span class="small faint">Ctrl+Enter to send<template v-if="text.length>3500"> &middot; {{4000-text.length}} left</template></span><button class="btn primary sm" :disabled="busy||!text.trim()"><og-icon name="send" class="sm"></og-icon>{{busy?'Sending\\u2026':'Send'}}</button></div>
  </form>
  <p class="small muted" v-else-if="!loading">This project is archived. Restore it to post again.</p>
</div>`,
  data: () => ({ rows:[], canPost:false, text:'', busy:false, loading:true }),
  watch: { pid(){ this.rows = []; this.load(); } },
  mounted(){ this.load(); this._t = setInterval(() => { if (!document.hidden && !this.busy) this.load(true); }, 30000); },
  beforeUnmount(){ clearInterval(this._t); },
  methods: {
    ini, stamp,
    async load(quiet){ if (!this.pid) return; this.loading = !quiet; const atEnd = this.atEnd();
      try { this.apply((await api(this.csrf, 'messages', {params:{id:this.pid}})).data, atEnd || !quiet); } catch (e) { if (!quiet) this.$emit('fail', e); } finally { this.loading = false; } },
    atEnd(){ const el = this.$refs.list; return !el || el.scrollHeight - el.scrollTop - el.clientHeight < 40; },
    apply(d, scroll){ this.rows = d.rows || []; this.canPost = !!d.canPost;
      this.$nextTick(() => { const el = this.$refs.list; if (!el) return;
        if (this.focus) { const m = document.getElementById(this.focus); if (m) { m.scrollIntoView({block:'center'}); m.classList.add('flash'); setTimeout(() => m.classList.remove('flash'), 2400); } this.$emit('focused'); }
        else if (scroll) el.scrollTop = el.scrollHeight; }); },
    async send(){ const t = this.text.trim(); if (!t || this.busy) return; this.busy = true;
      try { const j = await api(this.csrf, 'message_post', {method:'POST', body:{id:this.pid, text:t}}); this.text = ''; this.apply(j.data, true); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async del(m){ if (!confirm('Remove this message? It disappears for everyone in the project.')) return;
      try { const j = await api(this.csrf, 'message_delete', {method:'POST', body:{id:this.pid, messageId:m.id}}); this.apply(j.data, false); this.$emit('toast', j.message || 'Message removed.'); }
      catch (e) { this.$emit('fail', e); } },
  },
};

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-prj-timeline', timeline); app.component('og-prj-dashboard', dashboard); app.component('og-prj-messages', messages); });
})();
