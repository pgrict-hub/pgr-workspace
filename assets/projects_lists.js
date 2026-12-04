'use strict';
/*
 * Projects (desktop) — components <og-projects> (views prj-projects, prj-project) and <og-task-pane> (the task detail
 * pane, also used by My Tasks). Server: projects/api.php. One task record everywhere: List, Board, Overview and My Tasks show
 * the same row; moving a card on the Board is the same change as changing its section in the List or the pane.
 */
(() => {
const API = 'projects/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const PRIO = {1:'High', 2:'Medium', 3:'Low'};   // v4.17.0: Normal is shown as Medium
const ROLE = {responsible:'Responsible', monitor:'Monitor', member:'Member', admin:'Super Admin'};
const STATUS = {on_track:'On track', at_risk:'At risk', off_track:'Off track'};
const STATUS_CLS = {on_track:'b-ok', at_risk:'b-warn', off_track:'b-err'};
const TABS = [['overview','Overview'], ['list','List'], ['board','Board'], ['timeline','Timeline'], ['dashboard','Dashboard'], ['calendar','Calendar'], ['messages','Messages'], ['files','Files']];   // v4.16.0: Timeline, Dashboard, Messages
const TABS_NEW = ['timeline', 'dashboard', 'messages'];   // need database script 077
const TAB_INFO = {board:['board','Cards in columns, one column per section'], timeline:['history','Tasks as bars from their start to their due date'], dashboard:['grid','Charts of progress, overdue work and who has what'],
  calendar:['calendar','Tasks on the day they are due'], messages:['sms','A conversation for everyone in the project'], files:['paperclip','Photos, PDFs and links from the tasks']};
const SORTS = {manual:['Manual order','menu'], due:['Due date','calendar'], collab:['Collaborators','user'], creator:['Created by','user'], created:['Created on','clock'], modified:['Last modified on','clock'],
  completed:['Completed on','check'], title:['Alphabetical','edit'], priority:['Priority','flag'], project:['Project','board']};
const QUICK = [['incomplete','Incomplete tasks','check'], ['completed','Completed tasks','check'], ['mine','Just my tasks','user'], ['week','Due this week','calendar'], ['next','Due next week','calendar'], ['missed','Missed','alert']];
const COLUMNS = [['collab','Assignee'], ['due','Due date'], ['priority','Priority'], ['health','Status'], ['project','Project']];
// v4.17.0: a task's Status (how it is going), separate from to do / done / missed
const HEALTH = {on_track:'On track', at_risk:'At risk', off_track:'Off track'};
// short display name: 'MA. HAZELLE F. GARCIA-MAGANTE' -> 'Hazelle Garcia-Magante'; 'JANNO GIBBS GARCIA TOLENTINO' -> 'Janno Tolentino'
const shortName = n => { const w = String(n || '').replace(/\b(MA|MA\.|JR\.?|SR\.?|III|II|IV)(?=\s|,|$)/gi, ' ').replace(/,/g, ' ').split(/\s+/).filter(x => x && !/^[A-Z]\.$/i.test(x));
  const cap = x => x.toLowerCase().replace(/(^|[-'])([a-z\u00e0-\u00ff])/g, (m, a, b) => a + b.toUpperCase()); return !w.length ? String(n || '') : w.length === 1 ? cap(w[0]) : cap(w[0]) + ' ' + cap(w[w.length - 1]); };
const TABS_ALL = {overview:'Overview', list:'List', board:'Board', timeline:'Timeline', dashboard:'Dashboard', calendar:'Calendar', messages:'Messages', files:'Files'};
const COLOR_NAMES = {blue:'Navy', teal:'Teal', purple:'Plum', orange:'Amber', red:'Red', green:'Green', gray:'Slate'};
const pad = n => String(n).padStart(2, '0');
const utc = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])) : null; };
const ini = n => String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase();
async function api(csrf, action, {method='GET', params={}, body=null} = {}) {
  const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':csrf}};
  if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf, ...body}); }
  const res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, ...params} : {}), opts);
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG.');
  const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.error || j.message || 'Request failed.'); e.status = res.status; throw e; }
  return {data:j.data, message:j.message || ''};
}
const dueLabel = (d, today) => { if (!d) return ''; if (d === today) return 'Today'; const x = new Date(d + 'T00:00:00'), y = new Date(today + 'T00:00:00'), n = Math.round((x - y) / 864e5);
  if (n === 1) return 'Tomorrow'; if (n === -1) return 'Yesterday'; return MON[x.getMonth()] + ' ' + x.getDate() + (x.getFullYear() !== y.getFullYear() ? ', ' + x.getFullYear() : ''); };
const stamp = v => { const d = utc(v); if (!d) return ''; const h = d.getHours(); return MON[d.getMonth()] + ' ' + d.getDate() + ' · ' + (h % 12 || 12) + ':' + pad(d.getMinutes()) + (h < 12 ? ' AM' : ' PM'); };

/* =================================================================== the task detail pane */
const PANE = `
<div class="peek-scrim" @click="$emit('close')"></div>
<aside class="peek tp" role="dialog" aria-modal="true" aria-label="Task details" @keydown.esc="$emit('close')">
  <div class="peek-top tp-top">
    <button class="btn sm" :class="T&&T.status==='done'?'tonal':''" v-if="T&&(T.can.complete||T.can.reopen)" :disabled="busy" @click="T.status==='done'?act('reopen'):act('done')" :data-tip="T.status==='done'?'Reopen this task':'Mark this task complete'">
      <og-icon name="check" class="sm"></og-icon>{{T.status==='done'?'Completed':'Mark complete'}}</button>
    <button class="btn sm" v-if="T&&T.can.wait" :disabled="busy" @click="waitFor" data-tip="Blocked by someone or something else? Say what it is waiting for">Waiting for…</button>
    <button class="btn sm tonal" v-if="T&&T.can.resume" :disabled="busy" @click="resume" data-tip="It is no longer waiting">Resume</button>
    <span style="flex:1"></span>
    <template v-if="T"><span class="tp-stack"><span class="avatar xs" v-for="c in T.collaborators.slice(0,4)" :key="c.id" :data-tip="c.name">{{ini(c.name)}}</span></span>
      <button class="btn icon sm tp-round" v-if="T.can.collaborators" @click="collabOpen=true;$nextTick(()=>{const e=$el.querySelector('.tp-collab-in');e&&e.focus()})" aria-label="Add collaborators" data-tip="Add collaborators"><og-icon name="plus" class="sm"></og-icon></button>
      <span class="tp-sep"></span>
      <button class="btn icon sm" @click="copyLink" aria-label="Copy a link to this task" data-tip="Copy task link"><og-icon name="link" class="sm"></og-icon></button>
      <span class="tp-more" v-if="T.can.cancel||T.can.stopRepeat||T.can.purge"><button class="btn icon sm" @click="moreOpen=!moreOpen" :aria-expanded="moreOpen" aria-label="More actions" data-tip="More actions"><og-icon name="menu" class="sm"></og-icon></button>
        <span class="mm-menu tp-more-menu" v-if="moreOpen" role="menu">
          <button role="menuitem" v-if="T.can.stopRepeat" @click="stopRepeat"><og-icon name="repeat" class="sm"></og-icon>Stop repeating</button>
          <button role="menuitem" v-if="T.can.cancel" @click="cancelTask"><og-icon name="ban" class="sm"></og-icon>Cancel task</button>
          <button role="menuitem" class="danger" v-if="T.can.purge" @click="purgeTask"><og-icon name="trash" class="sm"></og-icon>Delete permanently</button></span></span></template>
    <button class="btn icon sm" @click="$emit('close')" aria-label="Close" data-tip="Close details (Esc)"><og-icon name="close"></og-icon></button>
  </div>
  <div class="peek-body" v-if="T">
    <div class="tp-state"><span class="tag dot" :class="tagCls">{{stateLabel}}</span><span class="tag" v-if="T.recurrence">{{T.recurrence.label}}</span><span class="tag" v-if="T.monitoring&&!T.inCharge">You monitor this</span></div>
    <div class="tk-waiting" v-if="T.waiting"><og-icon name="clock" class="sm"></og-icon><div><strong>Waiting for:</strong> {{T.waiting.note}}<div class="small faint">{{T.waiting.by}} · {{stamp(T.waiting.since)}}<template v-if="T.status==='missed'||T.due<today"> · still counts as missed after the due date</template></div></div></div>
    <textarea class="tp-title" v-if="T.can.edit||T.can.rename" v-model="title" rows="1" maxlength="300" @blur="save('title', title)" @keydown.enter.prevent="$event.target.blur()" aria-label="Task title"></textarea>
    <h2 class="tp-title" v-else>{{T.title}}</h2>
    <div class="tp-fields">
      <span class="k">Collaborators</span>
      <span class="v tp-collab-v"><span class="tp-chip" v-for="c in T.collaborators" :key="c.id"><span class="avatar xs">{{ini(c.name)}}</span>{{c.name}}<button v-if="T.can.removeCollaborators&&T.collaborators.length>1" @click="removeCollab(c)" :aria-label="'Remove '+c.name" data-tip="Remove">×</button></span>
        <span class="tp-collab-add" v-if="T.can.collaborators"><button class="btn text sm" v-if="!collabOpen" @click="collabOpen=true"><og-icon name="plus" class="sm"></og-icon>Add</button>
          <span v-else class="jo-pick"><input class="tp-collab-in" v-model="q" @input="search" @keydown.esc="collabOpen=false;q='';hits=[]" placeholder="Type a name" autocomplete="off">
            <span class="jo-hits" v-if="hits.length"><button v-for="p in hits" :key="p.id" @click="addCollab(p)">{{p.name}} <span class="small faint">· {{p.position}}<template v-if="p.department"> · {{p.department}}</template></span></button></span></span></span></span>
      <template v-if="T.start!==false&&(T.can.edit||T.start)"><span class="k">Start date</span>
      <span class="v"><input v-if="T.can.edit" type="date" :value="T.start||''" :max="T.due" @change="save('start', $event.target.value)" aria-label="Start date"><template v-else>{{longDate(T.start)}}</template>
        <button class="btn text sm" v-if="T.can.edit&&T.start" @click="save('start', '')">Clear</button><span class="small faint" v-if="T.can.edit&&!T.start"> optional, for the Timeline</span></span></template>
      <span class="k">Due date</span>
      <span class="v"><input v-if="T.can.edit" type="date" :value="T.due" @change="save('due', $event.target.value)" aria-label="Due date"><template v-else>{{longDate(T.due)}}</template>
        <span class="small warn-text" v-if="T.status==='missed'"> · missed</span></span>
      <span class="k">Projects</span>
      <span class="v"><template v-if="T.project"><span class="badge b-nav"><span class="dot c-blue"></span>{{T.project.name}}</span>
          <select class="tp-section" :value="T.sectionId||''" :disabled="!(T.can.edit||T.inCharge)" @change="save('section', $event.target.value)" aria-label="Section"><option value="">No section</option><option v-for="s in T.sections" :key="s.id" :value="s.id">{{s.name}}</option></select></template>
        <select v-else-if="T.can.project&&projects&&projects.length" class="tp-section" @change="save('project', $event.target.value)" aria-label="Add to a project"><option value="">+ Add to project</option><option v-for="p in projects" :key="p.id" :value="p.id">{{p.name}}</option></select>
        <span class="faint small" v-else>Not in a project</span></span>
      <span class="k">Priority</span>
      <span class="v"><select :value="T.priority" :disabled="!(T.can.edit||T.can.rename)" @change="save('priority', $event.target.value)" aria-label="Priority" class="pj2-prio-box" :class="'p'+T.priority"><option :value="1">High</option><option :value="2">Medium</option><option :value="3">Low</option></select></span>
      <template v-if="T.health!==false&&T.health!==undefined"><span class="k">Status</span>
      <span class="v"><select :value="T.health||''" :disabled="!(T.can.edit||T.can.rename)||T.status==='done'||T.status==='cancelled'" @change="save('health', $event.target.value)" aria-label="Status" class="pj2-pill pj2-health" :class="'h-'+(T.health||'none')"><option value="">Not set</option><option value="on_track">On track</option><option value="at_risk">At risk</option><option value="off_track">Off track</option></select></span></template>
      <span class="k">Monitors</span>
      <span class="v"><span class="tp-chip" v-for="m in T.monitors" :key="m.id">{{m.name}}</span><span class="faint small" v-if="!T.monitors.length">None</span>
        <button class="link small" v-if="T.can.people" @click="editMon=!editMon">{{editMon?'Done':'Change'}}</button></span>
      <span class="k">Assigned by</span><span class="v">{{T.assigner}}</span>
      <template v-if="T.link||T.can.edit"><span class="k">Link</span><span class="v"><a v-if="T.link&&!editLink" class="link" :href="T.link" target="_blank" rel="noopener noreferrer">{{T.link}}</a>
        <button class="link small" v-if="T.can.edit&&!editLink" @click="editLink=true;link=T.link">{{T.link?'Change':'Add a link'}}</button>
        <input v-if="editLink" v-model="link" placeholder="https://…" @blur="editLink=false;save('link', link)" @keydown.enter.prevent="$event.target.blur()"></span></template>
    </div>
    <div class="tp-mon" v-if="editMon">
      <span class="tp-chip" v-for="m in mon" :key="m.id">{{m.name}} <button @click="mon=mon.filter(x=>x.id!==m.id)" aria-label="Remove">×</button></span>
      <div class="jo-pick"><input v-model="q" @input="search" placeholder="Add a monitor" autocomplete="off"><div class="jo-hits" v-if="hits.length"><button v-for="p in hits" :key="p.id" @click="mon.push(p);q='';hits=[]">{{p.name}}</button></div></div>
      <button class="btn sm primary" @click="saveMon" :disabled="busy">Save monitors</button></div>
    <h3>Description</h3>
    <textarea class="tp-desc" v-if="T.can.edit||T.inCharge" v-model="notes" rows="3" maxlength="4000" placeholder="What is expected, instructions, references…" @blur="notes!==T.notes&&save('notes', notes)"></textarea>
    <p class="tk-notes" v-else-if="T.notes">{{T.notes}}</p><p class="faint small" v-else>No description.</p>
    <h3>Sub-tasks <span class="small faint" v-if="T.subtasks.length">{{T.subtasks.filter(x=>x.done).length}} of {{T.subtasks.length}}</span></h3>
    <div class="tk-sub" v-for="x in T.subtasks" :key="x.id" :class="{done:x.done}" :data-anchor="'s-'+x.id">
      <input type="checkbox" :checked="x.done" :disabled="!x.canTick||busy" @change="sub('subtask_toggle', {subtaskId:x.id, done:$event.target.checked})" :aria-label="'Done: '+x.title">
      <div class="grow"><button type="button" v-if="x.route" class="tk-sub-title tk-sub-link" @click="openItem(x.route)" :title="'Open '+x.title">{{x.title}}</button><span v-else class="tk-sub-title">{{x.title}}</span>
        <div class="small faint"><template v-if="x.assignee">{{x.assignee}}</template><template v-if="x.due"> · {{dueLabel(x.due)}}</template></div>
        <div class="small tk-sub-auto" v-if="x.autoNote">✓ Done automatically · {{x.autoNote}}</div><div class="small faint" v-else-if="x.watching&&!x.done">Ticks itself when it moves</div></div>
      <button class="btn icon ghost sm" v-if="x.canDelete" @click="sub('subtask_delete', {subtaskId:x.id})" :aria-label="'Remove '+x.title"><og-icon name="close" class="sm"></og-icon></button></div>
    <form class="tk-sub-add" v-if="T.can.addSubtask" @submit.prevent="addSub"><input v-model="newSub.title" maxlength="300" placeholder="Add a sub-task" aria-label="New sub-task">
      <select v-model="newSub.assignee" aria-label="Who"><option value="">—</option><option v-for="p in choices" :key="p.id" :value="p.id">{{p.name}}</option></select>
      <input type="date" v-model="newSub.due" aria-label="Sub-task date"><button class="btn sm" :disabled="!newSub.title.trim()||busy">Add</button></form>
    <div class="db-tabs tp-tabs"><button class="db-tab" :class="{on:tab==='comments'}" @click="tab='comments'">Comments <span class="count-badge" v-if="T.comments.length">{{T.comments.length}}</span></button><button class="db-tab" :class="{on:tab==='activity'}" @click="tab='activity'">Activity</button></div>
    <template v-if="tab==='comments'">
      <div class="tk-comment" v-for="c in T.comments" :key="c.id" :class="{mine:c.mine}" :data-anchor="'c-'+c.id"><strong>{{c.who}}</strong> <span class="small faint">{{stamp(c.at)}}</span><div v-if="c.text"><template v-for="(p,i) in parts(c)" :key="i"><span v-if="p.m" class="tk-mention">{{p.t}}</span><template v-else>{{p.t}}</template></template></div>
        <div class="tk-files" v-if="c.files&&c.files.length"><a v-for="f in c.files" :key="f.id" :href="f.url" target="_blank" rel="noopener" class="tk-file" :class="{img:f.image}" :title="f.name+' · '+size(f.size)">
          <img v-if="f.image" :src="f.url" :alt="f.name" loading="lazy"><template v-else><og-icon name="file" class="sm"></og-icon><span>{{f.name}}</span><span class="faint">{{size(f.size)}}</span></template></a></div></div>
      <p class="faint small" v-if="!T.comments.length">No comments yet. Discuss the task here — type @ to alert someone on this task, and attach photos or PDFs.</p>
    </template>
    <div v-else class="tp-activity"><div class="small" v-for="a in T.activity" :key="a.id" :data-anchor="'a-'+a.id"><span class="faint">{{stamp(a.at)}}</span> · <strong>{{a.who}}</strong> — {{a.what}}</div></div>
  </div>
  <div class="peek-body" v-else><p class="empty">Loading…</p></div>
  <div class="tp-foot" v-if="T">
    <div class="tk-ups" v-if="ups.length"><span class="tk-up" v-for="u in ups" :key="u.key" :class="{err:u.err}"><og-icon :name="u.image?'image':'file'" class="sm"></og-icon><span class="tk-up-name">{{u.name}}</span>
        <span class="faint" v-if="u.err">{{u.err}}</span><span class="faint" v-else-if="!u.file">{{u.pct}}%</span><button type="button" @click="unpick(u)" :aria-label="'Remove '+u.name" data-tip="Remove">×</button></span></div>
    <form class="tp-compose" @submit.prevent="comment"><span class="avatar sm">{{meIni}}</span>
      <div class="tk-compose-box"><textarea ref="box" v-model="text" rows="2" maxlength="2000" placeholder="Ask a question or post an update… (@ to mention someone)" aria-label="Comment" @keydown="mentionKey" @input="mentionScan" @click="mentionScan" @blur="mentionLater"></textarea>
        <div class="tk-mention-pop" v-if="mention.list.length" role="listbox" aria-label="People on this task"><button type="button" v-for="(p,i) in mention.list" :key="p.id" role="option" :aria-selected="i===mention.i" :class="{on:i===mention.i}" @mousedown.prevent="mentionPick(p)">{{p.name}} <span class="small faint">· {{roleLabel(p.role)}}</span></button></div></div>
      <label class="btn icon sm tk-attach" data-tip="Attach photos or PDF (up to 5, 10 MB each)" :class="{disabled:ups.length>=5}"><og-icon name="paperclip" class="sm"></og-icon><input type="file" hidden multiple accept="image/jpeg,image/png,image/webp,application/pdf" @change="pick" :disabled="ups.length>=5" aria-label="Attach photos or PDF"></label>
      <button class="btn primary sm" :disabled="!canSend||busy">Comment</button></form>
    <div class="tp-collab"><span>Monitors</span><span class="avatar xs" v-for="m in T.monitors" :key="m.id" :title="m.name">{{ini(m.name)}}</span><button class="btn text sm" v-if="T.can.people" @click="editMon=true">+ Add</button><span style="flex:1"></span><span v-if="T.monitoring||T.inCharge">🔔 Following</span></div>
  </div>
</aside>`;
const pane = {
  props: {id:Number, csrf:String, members:Array, today:String, meName:String, meId:String, projects:Array},
  emits: ['close', 'changed', 'toast', 'fail', 'seen'],
  template: PANE,
  data: () => ({ moreOpen:false, collabOpen:false, T:null, busy:false, title:'', notes:'', link:'', editLink:false, editMon:false, mon:[], q:'', hits:[], timer:null, text:'', tab:'comments', newSub:{title:'', assignee:'', due:''}, PRIO, ups:[], mention:{list:[], i:0, from:-1}, upSerial:0 }),
  computed: {
    meIni(){ return ini(this.meName || (document.querySelector('.user-btn-name') || {}).textContent || '?'); },
    choices(){ const list = (this.members && this.members.length ? this.members : []).map(m => ({id:m.id, name:m.name}));
      if (this.T && !list.some(p => p.id === this.T.responsible.id)) list.unshift({id:this.T.responsible.id, name:this.T.responsible.name}); return list; },
    tagCls(){ return {open:'received', done:this.T.late ? 'returned' : 'completed', missed:'cancelled'}[this.T.status] || ''; },
    stateLabel(){ return (this.T.status === 'done' ? (this.T.late ? 'Done late' : 'Done') : this.T.status === 'missed' ? 'Missed' : this.T.status === 'cancelled' ? 'Cancelled' : 'To do') + (this.T.waiting ? ' · waiting' : ''); },
    canSend(){ return (this.text.trim() !== '' || this.ups.some(u => u.file)) && !this.ups.some(u => !u.file && !u.err); },
  },
  watch: { id:{ immediate:true, handler(){ this.load(); } } },
  methods: {
    openItem(r){ if (window.ogOpenRoute) window.ogOpenRoute(r); },
    stamp, ini, dueLabel(d){ return dueLabel(d, this.today); }, longDate(d){ return d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', {weekday:'short', month:'long', day:'numeric', year:'numeric'}) : '—'; },
    take(d){ this.T = d; this.title = d.title; this.notes = d.notes; this.mon = d.monitors.map(m => ({...m})); },
    async load(){ if (!this.id) return; const id = this.id;
      try { this.take((await api(this.csrf, 'task', {params:{id}})).data); this.$emit('seen', id); this.showAnchor(); } catch (e) { this.$emit('fail', e); this.$emit('close'); } },
    /** A deep link (notification, Updates): prj/<id>#c-12 (or tk/<id>#c-12, as stored before v4.6.0) · #s-4 · #a-90 — open the right tab, scroll to it and flash it. */
    showAnchor(){ let a = ''; try { a = sessionStorage.getItem('og-open-anchor') || ''; sessionStorage.removeItem('og-open-anchor'); } catch {}
      if (!/^[csa]-\d+$/.test(a)) return; this.tab = a[0] === 'a' ? 'activity' : 'comments';
      this.$nextTick(() => setTimeout(() => { const el = document.querySelector('.tp [data-anchor="' + a + '"]'); if (!el) return;
        el.scrollIntoView({block:'center', behavior:'smooth'}); el.classList.add('og-flash', 'tk-flash'); setTimeout(() => el.classList.remove('og-flash', 'tk-flash'), 2600); }, 60)); },
    size(n){ return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; },
    roleLabel(r){ return {responsible:'collaborator', monitor:'monitor', assigner:'assigned it', subtask:'has a sub-task', 'division head':'division head'}[r] || String(r || '').replace('project ', 'project '); },
    /** the comment text with @mentions marked (plain text only; no HTML) */
    parts(c){ const names = (c.mentions || []).map(m => '@' + m.name).sort((a, b) => b.length - a.length); if (!names.length) return [{t:c.text, m:false}];
      const out = []; let s = c.text, guard = 0;
      while (s && guard++ < 200) { let best = -1, nm = ''; for (const n of names) { const i = s.toLowerCase().indexOf(n.toLowerCase()); if (i >= 0 && (best < 0 || i < best)) { best = i; nm = n; } }
        if (best < 0) { out.push({t:s, m:false}); break; } if (best) out.push({t:s.slice(0, best), m:false}); out.push({t:s.slice(best, best + nm.length), m:true}); s = s.slice(best + nm.length); }
      return out; },
    /* @mentions: typing @ suggests the people on this task (the server checks again and only they are alerted) */
    mentionScan(){ const box = this.$refs.box; if (!box || !this.T) return; const upto = this.text.slice(0, box.selectionStart || 0), m = upto.match(/(^|\s)@([^@\n]{0,40})$/);
      if (!m) { this.mention = {list:[], i:0, from:-1}; return; } const q = m[2].toLowerCase().trim();
      const list = (this.T.mentionable || []).filter(p => p.id !== this.meId && p.name !== this.meName && (!q || p.name.toLowerCase().split(/\s+/).some(w => w.startsWith(q)) || p.name.toLowerCase().startsWith(q))).slice(0, 8);
      this.mention = {list, i:0, from:upto.length - m[2].length - 1}; },
    mentionKey(e){ if (e.ctrlKey && e.key === 'Enter') { e.preventDefault(); this.comment(); return; } const M = this.mention; if (!M.list.length) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); M.i = (M.i + 1) % M.list.length; } else if (e.key === 'ArrowUp') { e.preventDefault(); M.i = (M.i + M.list.length - 1) % M.list.length; }
      else if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); this.mentionPick(M.list[M.i]); } else if (e.key === 'Escape') { e.stopPropagation(); this.mention = {list:[], i:0, from:-1}; } },
    mentionPick(p){ const box = this.$refs.box, at = this.mention.from, end = box ? box.selectionStart : this.text.length; if (at < 0) return;
      this.text = this.text.slice(0, at) + '@' + p.name + ' ' + this.text.slice(end); this.mention = {list:[], i:0, from:-1};
      this.$nextTick(() => { if (box) { const c = at + p.name.length + 2; box.focus(); box.setSelectionRange(c, c); } }); },
    mentionLater(){ setTimeout(() => { this.mention = {list:[], i:0, from:-1}; }, 150); },
    /* attachments: photos (JPG/PNG/WebP) and PDFs, up to 5 per comment, 10 MB each, sent in 256 KB parts (no big requests) */
    pick(e){ const files = [...(e.target.files || [])]; e.target.value = '';
      for (const f of files) { if (this.ups.length >= 5) { this.$emit('toast', 'Up to 5 files per comment.'); break; }
        const u = {key:++this.upSerial, name:f.name, image:/^image\//.test(f.type), pct:0, file:null, err:''}; this.ups.push(u);
        if (!/^(image\/(jpeg|png|webp)|application\/pdf)$/.test(f.type)) { u.err = 'only photos or PDF'; continue; }
        if (f.size > 10 * 1048576) { u.err = 'larger than 10 MB'; continue; }
        this.send(u, f); } },
    async send(u, f){ const part = 256 * 1024, total = Math.max(1, Math.ceil(f.size / part)), key = crypto.randomUUID ? crypto.randomUUID() : ([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
      const taskId = this.id;
      try { for (let i = 0; i < total; i++) { if (!this.ups.includes(u)) return;
          const res = await fetch(API + '?' + new URLSearchParams({action:'file_part', id:taskId, uploadId:key, index:i, total, name:f.name}), {method:'POST', credentials:'same-origin', cache:'no-store',
            headers:{'Content-Type':'application/octet-stream', 'X-CSRF-Token':this.csrf, Accept:'application/json'}, body:f.slice(i * part, (i + 1) * part)});
          const j = await res.json().catch(() => ({})); if (!res.ok || !j.success) throw Error(j.message || 'upload failed');
          u.pct = Math.round((i + 1) * 100 / total); if (j.data && j.data.file) u.file = j.data.file; }
        if (!this.ups.includes(u) && u.file) api(this.csrf, 'file_discard', {method:'POST', body:{fileId:u.file.id}}).catch(() => {}); }
      catch (e) { u.err = e.message || 'upload failed'; } },
    unpick(u){ this.ups = this.ups.filter(x => x !== u); if (u.file) api(this.csrf, 'file_discard', {method:'POST', body:{fileId:u.file.id}}).catch(() => {}); },
    async waitFor(){ const note = prompt('What or who is “' + this.T.title + '” waiting for?\n\nThe person who assigned it and the supervisors are told. It still counts as missed if the due date passes.\n(up to 300 characters)', '');
      if (note === null) return; if (!note.trim()) { alert('Write what it is waiting for.'); return; } await this.post('waiting', {note:note.trim().slice(0, 300), version:this.T.version}, true); },
    async resume(){ await this.post('resume', {}, true); },
    async post(action, body, toast){ this.busy = true; try { const r = await api(this.csrf, action, {method:'POST', body:{id:this.id, ...body}}); if (r.data && r.data.id === this.id) this.take(r.data); if (toast && r.message) this.$emit('toast', r.message); this.$emit('changed'); return true; }
      catch (e) { this.$emit('fail', e); this.load(); return false; } finally { this.busy = false; } },
    save(field, value){ if (field === 'title' && value.trim() === this.T.title) return; return this.post('patch', {field, value}); },
    act(a){ if (a === 'done') { const open = this.T.subtasks.filter(x => !x.done).length; if (open && !confirm(open + ' sub-task(s) are not done yet. Mark the task complete and tick them too?')) return; } return this.post(a, {version:this.T.version}, true); },
    sub(action, body){ return this.post(action, body); },
    async addSub(){ if (await this.post('subtask_add', {title:this.newSub.title, assignee:this.newSub.assignee, due:this.newSub.due})) this.newSub = {title:'', assignee:'', due:''}; },
    async comment(){ if (!this.canSend || this.busy) return; const t = this.text.trim(), files = this.ups.filter(u => u.file).map(u => u.file.id);
      if (await this.post('comment', {text:t, files})) { this.text = ''; this.ups = []; this.tab = 'comments'; } },
    search(){ clearTimeout(this.timer); const q = this.q.trim(); if (q.length < 2) { this.hits = []; return; } this.timer = setTimeout(async () => { try { this.hits = (await api(this.csrf, 'people', {params:{q}})).data.filter(p => !this.mon.some(m => m.id === p.id) && !(this.collabOpen && this.T.collaborators.some(c => c.id === p.id))); } catch { this.hits = []; } }, 250); },
    async addCollab(p){ this.q = ''; this.hits = []; this.collabOpen = false; if (this.T.collaborators.some(c => c.id === p.id)) return;
      await this.post('collaborators_save', {people:this.T.collaborators.map(c => c.id).concat(p.id)}, true); },
    async removeCollab(c){ await this.post('collaborators_save', {people:this.T.collaborators.filter(x => x.id !== c.id).map(x => x.id)}, true); },
    async stopRepeat(){ this.moreOpen = false; if (!confirm('Stop repeating “' + this.T.title + '”? This task stays; no new ones will be created.')) return; await this.post('stop_repeat', {}, true); },
    async cancelTask(){ this.moreOpen = false;
      const note = prompt('Cancel “' + this.T.title + '”?\n\nIt disappears from everyone\'s lists and does not count in compliance; the record is kept.\nReason (optional):', '');
      if (note === null) return;
      const r = await this.post('cancel', {note}, false); if (r !== false) { this.$emit('toast', 'Task cancelled.'); this.$emit('changed'); this.$emit('close'); } },
    async purgeTask(){ this.moreOpen = false;
      if (!confirm('Delete “' + this.T.title + '” permanently?\n\nThe task, its sub-tasks, comments and history are removed for good' + (this.T.recurring ? ', and it stops repeating' : '') + '. This cannot be undone.')) return;
      try { await api(this.csrf, 'purge_task', {method:'POST', body:{id:this.id}}); this.$emit('toast', 'Task deleted permanently.'); this.$emit('changed'); this.$emit('close'); }
      catch (e) { this.$emit('fail', e); } },
    async copyLink(){ const t = 'PGR-WORKSPACE task #' + this.T.id + ': ' + this.T.title; try { await navigator.clipboard.writeText(t); this.$emit('toast', 'Copied: ' + t); } catch { this.$emit('toast', t); } },
    async saveMon(){ if (await this.post('people_save', {people:this.mon.map(m => m.id)}, true)) this.editMon = false; },
  },
};

/* =================================================================== projects */
const TEMPLATE = `
<div class="pj">
  <!-- all projects -->
  <section v-if="view==='prj-projects'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="board"></og-icon></div><h1>All projects</h1><p>Bodies of work with one Responsible person, Monitors who oversee, and the tasks to do.</p></div>
      <div class="page-actions"><button class="btn primary" @click="openProjectForm()"><og-icon name="plus" class="sm"></og-icon>New project</button></div></div>
    <div class="db-bar"><div class="db-tabs"><button class="db-tab" :class="{on:!archived}" @click="archived=false;loadProjects()">Active</button><button class="db-tab" :class="{on:archived}" @click="archived=true;loadProjects()">Archived</button></div></div>
    <div class="table-wrap"><table class="db"><thead><tr><th>Project</th><th>Responsible</th><th>Your role</th><th style="width:26%">Progress</th><th class="right">Missed</th><th class="right">Due in 7 days</th></tr></thead>
      <tbody><tr v-for="p in projects" :key="p.id" @click="openProject(p.id)"><td><span class="pj-dot" :class="'c-'+p.color"></span><strong>{{p.name}}</strong><div class="small faint" v-if="p.due">ends {{dueLabel(p.due)}}</div></td>
        <td>{{p.responsible||'—'}}</td><td class="small">{{ROLE[p.role]||'—'}}</td>
        <td><div class="tk-rate"><span :style="{width:pct(p)+'%'}"></span><b>{{p.done}} of {{p.done+p.open+p.missed}} done</b></div></td>
        <td class="right num" :class="{'warn-text':p.missed}">{{p.missed}}</td><td class="right num">{{p.dueSoon}}</td></tr></tbody></table></div>
    <p class="empty" v-if="!busy&&!projects.length">{{archived?'No archived projects.':'No projects yet. Create one to organise work into sections, with a List and a Board.'}}</p>
  </section>

  <!-- one project -->
  <section v-if="view==='prj-project'||view==='prj-mine'" class="pj2">
    <div class="pj2-head" v-if="P&&mine"><span class="avatar pj2-me">{{ini(meName)}}</span><div class="pj2-title"><div class="pj2-name"><h1>My tasks</h1></div>
        <div class="small muted">Tasks you work on — as a collaborator or with a sub-task — from every project.</div></div></div>
    <div class="pj2-head pj2-head-a" v-if="P&&!mine">
      <span class="pj-icon" :class="'c-'+P.project.color" aria-hidden="true">{{ini(P.project.name)}}</span>
      <div class="pj2-title"><div class="pj2-name"><h1>{{P.project.name}}</h1>
          <div class="pj2-menu-wrap"><button class="btn icon sm pj2-name-more" @click="openMenu('proj')" :aria-expanded="menu==='proj'" aria-label="Project details and actions" data-tip="Project details and actions"><og-icon name="down" class="sm"></og-icon></button>
            <div class="mm-menu pj2-menu pj2-proj-menu" v-if="menu==='proj'">
              <div class="pj2-proj-info"><div><span class="faint">Responsible</span> {{P.project.responsible||'—'}}</div><div v-if="monitors.length"><span class="faint">Monitors</span> {{monitors.map(m=>m.name).join(', ')}}</div>
                <div v-if="P.project.due"><span class="faint">Ends</span> {{dueLabel(P.project.due)}}</div><div><span class="faint">Your role</span> {{ROLE[P.myRole]||(P.manage?'Super Admin':'—')}}</div></div>
              <button v-if="P.manage" @click="menu='';openProjectForm(P)"><og-icon name="edit" class="sm"></og-icon>Edit project details</button>
              <button v-if="P.manage" @click="menu='';archive(!P.project.archived)"><og-icon name="download" class="sm"></og-icon>{{P.project.archived?'Restore project':'Archive project'}}</button>
              <button v-if="P.canPurge" class="danger" @click="menu='';purge={open:true,name:'',reason:'',busy:false}"><og-icon name="trash" class="sm"></og-icon>Delete project permanently</button></div></div>
          <div class="pj2-menu-wrap">
            <button class="pj2-status-btn" v-if="status" :class="'h-'+status.kind" @click="P.canStatus&&!P.project.archived?openMenu('status'):setTab('overview')" :data-tip="status.note||'Project status'"><span class="pj2-dot"></span>{{status.label}}</button>
            <button class="pj2-status-btn none" v-else-if="P.canStatus&&!P.project.archived" @click="openMenu('status')" data-tip="Post how the project is going"><span class="pj2-ring"></span>Set status</button>
            <form class="mm-menu pj2-pop pj2-status-pop" v-if="menu==='status'" @submit.prevent="postStatus().then(ok=>{if(ok)menu=''})">
              <div class="pj2-pop-head"><h3>Project status</h3><button type="button" class="btn text sm" @click="menu='';setTab('overview')">See all updates</button></div>
              <div class="pj2-seg" role="radiogroup" aria-label="Status"><button type="button" v-for="(l,k) in STATUS" :key="k" :class="[{on:st.kind===k},'h-'+k]" :aria-checked="st.kind===k" role="radio" @click="st.kind=k"><span class="pj2-dot"></span>{{l}}</button></div>
              <textarea v-model="st.note" rows="2" maxlength="1000" placeholder="What changed? (optional)" aria-label="Status note"></textarea>
              <div class="pj2-pop-foot"><button type="button" class="btn text sm" @click="menu=''">Cancel</button><button class="btn primary sm" :disabled="busy">Post status</button></div></form></div>
          <span class="badge b-n" v-if="P.project.archived">Archived</span></div></div>
      <div class="pj-avatars"><span class="avatar sm" v-for="m in P.members.slice(0,5)" :key="m.id" :data-tip="m.name+' · '+ROLE[m.role]">{{ini(m.name)}}</span><span class="avatar sm pj2-more-av" v-if="P.members.length>5" :data-tip="P.members.slice(5).map(m=>m.name).join(', ')">+{{P.members.length-5}}</span></div>
      <button class="btn primary sm pj2-share" v-if="P.manage" @click="openProjectForm(P)" data-tip="Add or remove people, change their roles"><og-icon name="users" class="sm"></og-icon>Share</button>
      <button class="btn sm pj2-customize" v-if="P.manage" @click="openProjectForm(P)" data-tip="Name, purpose, end date and colour"><og-icon name="grid" class="sm"></og-icon>Customize</button>
    </div>
    <div class="pj2-tabs" v-if="P" role="tablist"><button class="db-tab" v-for="t in tabsShown" :key="t[0]" role="tab" :aria-selected="tab===t[0]" :class="{on:tab===t[0]}" @click="setTab(t[0])">{{t[1]}}<span class="small faint" v-if="t[0]==='files'&&P.files.length"> {{P.files.length}}</span><span class="tk-red-badge" v-if="t[0]==='updates'&&updMine">{{updMine}}</span></button>
      <div class="pj2-menu-wrap pj2-tab-add" v-if="!mine&&P.views&&P.canTabs"><button class="btn icon sm" @click="openMenu('tabs')" :aria-expanded="menu==='tabs'" aria-label="Add or hide tabs" data-tip="Add or hide tabs"><og-icon name="plus" class="sm"></og-icon></button>
        <div class="mm-menu pj2-pop pj2-tabs-menu" v-if="menu==='tabs'"><div class="pj2-pop-head"><h3>Tabs of this project</h3></div><p class="small muted">Everyone in the project sees the same tabs. Overview and List are always shown.</p>
          <button type="button" class="pj2-tab-opt" v-for="(info,k) in TAB_INFO" :key="k" :aria-pressed="tabOn(k)" :disabled="busy" @click="toggleTab(k)"><og-icon :name="info[0]" class="sm"></og-icon><span><strong>{{TABS_ALL[k]}}</strong><span class="small muted">{{info[1]}}</span></span><og-icon name="check" class="sm pj2-tab-on" v-if="tabOn(k)"></og-icon></button></div></div></div>
    <div class="pj2-tool" v-if="P&&(tab==='list'||tab==='board'||tab==='calendar'||tab==='timeline')">
      <div class="pj2-menu-wrap pj2-split" v-if="!P.project.archived"><button class="btn sm" @click="addMenu=false;focusAdd(groups[0])" data-tip="Add a task (just type its name)"><og-icon name="plus" class="sm"></og-icon>Add task</button><button class="btn sm pj2-split-arrow" @click="addMenu=!addMenu" :aria-expanded="addMenu" aria-label="More ways to add" data-tip="More ways to add"><og-icon name="down" class="sm"></og-icon></button>
        <div class="mm-menu pj2-menu" v-if="addMenu"><button @click="addMenu=false;focusAdd(groups[0])">Task<span class="small faint" v-if="groups[0]"> · in “{{groups[0].name}}”</span></button><button v-if="P.manage&&!mine" @click="addMenu=false;addSection()">Section</button><button @click="addMenu=false;newTaskFull()">Task with all details…</button></div></div>
      <span style="flex:1"></span>
      <div class="pj2-menu-wrap"><button class="btn text sm" :class="{on:filterCount}" @click="openMenu('filter')" :aria-expanded="menu==='filter'" data-tip="Show only some tasks"><og-icon name="filter" class="sm"></og-icon>Filter<span class="badge b-nav" v-if="filterCount">{{filterCount}}</span></button>
        <div class="mm-menu pj2-pop" v-if="menu==='filter'"><div class="pj2-pop-head"><h3>Filters</h3><button class="btn text sm" @click="clearFilters">Clear</button></div>
          <div class="pj2-pop-label">Quick filters</div>
          <div class="pj2-chips"><button v-for="q in QUICK" :key="q[0]" class="pj2-chip" :class="{on:quick[q[0]]}" @click="toggleQuick(q[0])"><og-icon :name="q[2]" class="sm"></og-icon>{{q[1]}}</button></div>
          <div class="pj2-pop-label">Collaborator</div><select v-model="f.who"><option value="">Anyone</option><option v-for="m in people" :key="m.id" :value="m.id">{{m.name}}</option></select></div></div>
      <div class="pj2-menu-wrap"><button class="btn text sm" :class="{on:f.sort!=='manual'}" @click="openMenu('sort')" :aria-expanded="menu==='sort'" data-tip="Order the tasks"><og-icon name="sort" class="sm"></og-icon>Sort<span class="small faint" v-if="f.sort!=='manual'">: {{SORTS[f.sort][0]}}</span></button>
        <div class="mm-menu pj2-menu" v-if="menu==='sort'"><button v-for="(v,k) in SORTS" :key="k" v-show="k!=='project'||mine" :class="{on:f.sort===k}" @click="f.sort=k;menu=''"><og-icon :name="v[1]" class="sm"></og-icon>{{v[0]}}</button></div></div>
      <div class="pj2-menu-wrap"><button class="btn text sm" :class="{on:f.group!==defaultGroup}" @click="openMenu('group')" :aria-expanded="menu==='group'" data-tip="Group the tasks"><og-icon name="table" class="sm"></og-icon>Group</button>
        <div class="mm-menu pj2-pop" v-if="menu==='group'"><div class="pj2-pop-head"><h3>Groups</h3><button class="btn text sm" @click="f.group=defaultGroup">Clear</button></div>
          <div class="pj2-group-line"><span class="pj2-grip" aria-hidden="true">⋮⋮</span><select v-model="f.group" aria-label="Group by"><option v-for="(l,k) in groupChoices" :key="k" :value="k">{{l}}</option></select>
            <select disabled aria-label="Order"><option>{{f.group==='sections'?'Custom order':'Automatic order'}}</option></select></div></div></div>
      <span class="pj2-sep"></span>
      <button class="btn text sm" :class="{on:menu==='options'}" @click="openMenu('options')" data-tip="Columns, filters, sorts and groups of this view"><og-icon name="menu" class="sm"></og-icon>Options</button>
      <span class="pj2-search" v-if="searchOn"><input ref="search" v-model="f.q" placeholder="Search tasks" @keydown.esc="f.q='';searchOn=false" aria-label="Search tasks"></span>
      <button class="btn icon sm" @click="toggleSearch" :aria-pressed="searchOn" aria-label="Search tasks" data-tip="Search tasks"><og-icon name="search" class="sm"></og-icon></button>
    </div>
    <aside class="pj2-options" v-if="P&&menu==='options'" aria-label="View options">
      <div class="pj2-options-head"><h2>{{TABS_ALL[tab]||'List'}}</h2><button class="btn icon sm" @click="menu=''" aria-label="Close" data-tip="Close"><og-icon name="close" class="sm"></og-icon></button></div>
      <div class="pj2-options-body">
        <div class="pj2-pop-label">Show/hide columns</div>
        <label class="check" v-for="c in COLUMNS" :key="c[0]" v-show="c[0]!=='project'||mine"><input type="checkbox" :checked="!hidden[c[0]]" @change="hidden={...hidden,[c[0]]:!$event.target.checked}"> {{c[1]}}</label>
        <div class="pj2-pop-label">Filters</div><div class="small">{{filterSummary||'None'}}</div>
        <div class="pj2-pop-label">Sorts</div><div class="small">{{SORTS[f.sort][0]}}</div>
        <div class="pj2-pop-label">Groups</div><div class="small">{{groupChoices[f.group||defaultGroup]}}</div>
        <div class="pj2-pop-label">Subtasks</div><div class="small">Shown as a count; open a task to see them</div>
      </div>
    </aside>
    <div v-if="!P" class="empty">Loading…</div>
    <og-task-updates v-if="P&&mine&&tab==='updates'" scope="mine" :csrf="csrf" :today="today" :counts="tk.counts" @open="openTask" @counts="setCounts" @fail="e=>$emit('fail',e)"></og-task-updates>

    <!-- OVERVIEW -->
    <div class="pj2-overview" v-if="P&&tab==='overview'">
      <div class="pj2-col">
        <div class="pj2-card"><h2>Project purpose</h2><p class="pj-desc" v-if="P.project.description">{{P.project.description}}</p><p class="muted" v-else>No description yet.<template v-if="P.manage"> Add the purpose in Customize.</template></p></div>
        <div class="pj2-kpis"><div class="pj2-card" v-for="k in [['open','To do',''],['missed','Missed','bad'],['dueSoon','Due this week',''],['done','Done','ok']]" :key="k[0]"><div class="small muted">{{k[1]}}</div><div class="kpi-n" :class="P.project[k[0]]?k[2]:''">{{P.project[k[0]]}}</div></div></div>
        <div class="pj2-card"><div class="hm-card-head"><h2>Status updates</h2></div>
          <form class="pj2-status-form" v-if="P.canStatus&&!P.project.archived" @submit.prevent="postStatus">
            <div class="pj2-seg" role="radiogroup" aria-label="Status"><button type="button" v-for="(l,k) in STATUS" :key="k" :class="[{on:st.kind===k},STATUS_CLS[k]]" :aria-checked="st.kind===k" role="radio" @click="st.kind=k">{{l}}</button></div>
            <input v-model="st.note" maxlength="1000" placeholder="What changed? (optional)"><button class="btn primary sm" :disabled="busy">Post</button></form>
          <div class="hm-row" v-for="u in P.status" :key="u.id"><span class="badge" :class="STATUS_CLS[u.kind]">{{u.label}}</span><div class="hm-main"><div class="hm-title" style="font-weight:500">{{u.note||u.label}}</div><div class="hm-sub">{{u.by}} · {{stamp(u.at)}}</div></div></div>
          <p class="hm-empty" v-if="!P.status.length">No status updates yet.</p></div>
        <div class="pj2-card"><h2>Coming up</h2>
          <div class="hm-row hm-task" v-for="t in upcoming" :key="t.id" @click="openTask(t.id)"><span class="badge" :class="t.status==='missed'?'b-err':t.due===P.today?'b-ok':'b-n'">{{dueLabel(t.due)}}</span><div class="hm-main"><div class="hm-title" style="font-weight:500">{{t.title}}</div></div><span class="avatar sm" :title="t.assignee">{{ini(t.assignee)}}</span></div>
          <p class="hm-empty" v-if="!upcoming.length">Nothing due.</p></div>
        <div class="pj2-card"><h2>Recent activity</h2><div class="small pj-act" v-for="(a,i) in P.activity.slice(0,10)" :key="i"><span class="faint mono">{{stamp(a.at)}}</span> · <strong>{{a.who}}</strong> — {{a.what}} <button class="link small" @click="openAt(a.task, a.anchor)">{{a.title}}</button></div>
          <p class="hm-empty" v-if="!P.activity.length">No activity yet.</p></div>
      </div>
      <div class="pj2-col">
        <div class="pj2-card"><h2>People</h2><div class="hm-row" v-for="m in P.members" :key="m.id"><span class="avatar sm">{{ini(m.name)}}</span><div class="hm-main"><div class="hm-title" style="font-weight:500">{{m.name}}</div><div class="hm-sub">{{ROLE[m.role]}}</div></div>
          <span class="small" v-if="load(m.id)">{{load(m.id).open}} to do<span class="warn-text" v-if="load(m.id).missed"> · {{load(m.id).missed}} missed</span></span></div></div>
        <div class="pj2-card" v-if="P.project.due||P.project.createdAt"><h2>Key dates</h2><div class="hm-row"><span class="mono">{{shortDate(P.project.createdAt)}}</span><span class="hm-main">Project created by {{P.project.createdBy}}</span></div>
          <div class="hm-row" v-if="P.project.due"><span class="mono">{{shortDate(P.project.due)}}</span><span class="hm-main">Project ends</span></div></div>
      </div>
    </div>

    <!-- LIST -->
    <div class="pj2-list" v-if="P&&tab==='list'">
      <div class="pj2-grid pj2-th" :style="gridStyle"><span>Name</span><span v-if="!hidden.collab">Assignee</span><span v-if="!hidden.due">Due date</span><span v-if="!hidden.priority">Priority</span><span v-if="healthOn&&!hidden.health">Status</span><span v-if="mine&&!hidden.project">Project</span>
        <span class="pj2-th-add"><button class="btn icon sm" @click="openMenu('options')" aria-label="Show or hide columns" data-tip="Show or hide columns"><og-icon name="plus" class="sm"></og-icon></button></span></div>
      <div class="pj2-sec" v-for="s in groups" :key="s.key" :class="{dragover:overSec===s.key}" @dragover.prevent="overSec=s.key" @dragleave="overSec=''" @drop="dropOnSection(s, null)">
        <div class="pj2-sec-head" :draggable="canOrder(s)" @dragstart="dragSec=s" @dragend="dragSec=null;overSec=''">
          <span class="pj2-grip" v-if="canOrder(s)" data-tip="Drag to reorder sections" aria-hidden="true">⋮⋮</span><span class="pj2-grip" v-else></span>
          <button class="btn icon sm" @click="toggle(s.key)" :aria-expanded="!closed[s.key]" :aria-label="(closed[s.key]?'Open ':'Collapse ')+s.name"><og-icon name="down" class="sm" :style="{transform:closed[s.key]?'rotate(-90deg)':''}"></og-icon></button>
          <h3>{{s.name}}</h3><span class="pj2-sec-n" :data-tip="s.tasks.length+(s.tasks.length===1?' task':' tasks')">{{s.tasks.length}}</span><span style="flex:1"></span>
          <span class="pj2-sec-acts" v-if="P.manage&&s.id&&f.group==='sections'"><button class="btn text sm" @click="renameSection(s)">Rename</button><button class="btn text sm" @click="deleteSection(s)">Remove</button></span></div>
        <template v-if="!closed[s.key]">
          <div class="pj2-grid pj2-row" :style="gridStyle" v-for="t in s.tasks" :key="t.id" :class="{done:t.status==='done', on:paneId===t.id}" :draggable="canMove(t)&&editing!==t.id" @dragstart.stop="drag=t" @dragover.prevent @drop.stop="dropOn(s, t)">
            <span class="pj2-name-cell"><span class="pj2-rowgrip" v-if="canMove(t)" aria-hidden="true">⋮⋮</span>
              <button class="tk-check pj2-check" :class="{done:t.status==='done'}" @click.stop="toggleDone(t)" :aria-label="(t.status==='done'?'Reopen: ':'Complete: ')+t.title" :data-tip="t.status==='done'?'Reopen':'Mark complete'"><og-icon name="check"></og-icon></button>
              <input v-if="editing===t.id" class="pj2-rename" v-model="editText" @keydown.enter.prevent="saveRename(t)" @keydown.esc="editing=0" @blur="saveRename(t)" :aria-label="'Rename '+t.title" maxlength="300">
              <span v-else class="pj2-tname" :title="t.title" @click="startRename(t)">{{t.title}}</span>
              <span class="tag warn tk-wait-chip" v-if="t.waiting" :data-tip="'Waiting for: '+t.waiting.note">Waiting</span>
              <span class="pj2-meta" v-if="t.subTotal" :data-tip="t.subDone+' of '+t.subTotal+' sub-tasks done'">{{t.subTotal}} ⤷</span><span class="pj2-meta" v-if="t.comments" :data-tip="t.comments+' comments'">{{t.comments}} 💬</span>
              <button class="pj2-open" @click.stop="openTask(t.id)" :aria-label="'Details of '+t.title" data-tip="Open details">›</button></span>
            <span class="pj2-cell pj2-collab" v-if="!hidden.collab" @click="openTask(t.id)" :data-tip="(t.collaborators||[]).map(c=>c.name).join(', ')||'Add collaborators'">
              <template v-if="(t.collaborators||[]).length"><span class="pj2-stack"><span class="avatar xs" v-for="c in t.collaborators.slice(0,1)" :key="c.id">{{ini(c.name)}}</span></span><span class="pj2-collab-name">{{collabLabel(t)}}</span></template>
              <span class="pj2-dash" v-else aria-hidden="true"><og-icon name="user" class="sm"></og-icon></span></span>
            <span class="pj2-cell pj2-due" v-if="!hidden.due" @click.stop :class="{late:t.status==='missed',today:t.due===P.today&&t.status==='open',locked:!canEdit(t)}"><span class="pj2-due-txt">{{rangeLabel(t)}}</span>
              <input type="date" class="pj2-due-in" :value="t.due" :min="t.status==='open'||t.status==='missed'?P.today:null" :disabled="!canEdit(t)" @click="pick($event)" @change="patch(t,'due',$event.target.value)" :aria-label="'Due date of '+t.title+': '+rangeLabel(t)" :data-tip="canEdit(t)?'Change the due date':''"></span>
            <span class="pj2-cell" v-if="!hidden.priority" @click.stop><select :value="t.priority" :disabled="!(canEdit(t)||t.inCharge)" @change="patch(t,'priority',$event.target.value)" :aria-label="'Priority of '+t.title" class="pj2-pill pj2-prio-box" :class="'p'+t.priority"><option v-for="(l,k) in PRIO" :key="k" :value="+k">{{l}}</option></select></span>
            <span class="pj2-cell" v-if="healthOn&&!hidden.health" @click.stop><select :value="t.health||''" :disabled="!(canEdit(t)||t.inCharge)||t.status==='done'||t.status==='cancelled'" @change="patch(t,'health',$event.target.value)" :aria-label="'Status of '+t.title" class="pj2-pill pj2-health" :class="'h-'+(t.health||'none')"><option value="">{{(canEdit(t)||t.inCharge)&&t.status!=='done'?'Set status':''}}</option><option v-for="(l,k) in HEALTH" :key="k" :value="k">{{l}}</option></select></span>
            <span class="pj2-cell pj2-cell-end" aria-hidden="true"></span>
            <span class="pj2-cell" v-if="mine&&!hidden.project" @click.stop>
              <span class="badge b-nav pj2-proj" v-if="t.projectId&&P.projectNames[t.projectId]" :title="P.projectNames[t.projectId].name"><span class="dot" :class="'c-'+P.projectNames[t.projectId].color"></span>{{P.projectNames[t.projectId].name}}</span>
              <select v-else class="pj2-addproj" @change="patch(t,'project',$event.target.value)" :aria-label="'Add '+t.title+' to a project'"><option value="">+ Add to project</option><option v-for="p in P.myProjects" :key="p.id" :value="p.id">{{p.name}}</option></select></span>
          </div>
          <form class="pj2-add" v-if="!P.project.archived&&(f.group==='sections'||s===groups[0])" @submit.prevent="quickAdd(s)"><input :ref="'add-'+s.key" v-model="adding[s.key]" placeholder="Add task" maxlength="300" :aria-label="'Add a task to '+s.name+' (type its name, then press Enter)'"></form>
        </template>
      </div>
      <p class="hm-empty" style="padding:16px 64px" v-if="!groups.some(g=>g.tasks.length)">No tasks match. <button class="link" @click="clearFilters">Clear the filters</button></p>
      <button class="btn text sm pj2-add-sec" v-if="P.manage&&!P.project.archived&&!mine&&f.group==='sections'" @click="addSection"><og-icon name="plus" class="sm"></og-icon>Add section</button>
    </div>

    <!-- BOARD -->
    <div class="pj-board" v-if="P&&tab==='board'">
      <div class="pj-col" v-for="s in groups" :key="s.key" :class="{dragover:overSec===s.key}" @dragover.prevent="overSec=s.key" @dragleave="overSec=''" @drop="dropOnSection(s, null)">
        <div class="pj-col-head" :draggable="canOrder(s)" @dragstart="dragSec=s" @dragend="dragSec=null;overSec=''"><span class="pj2-grip" v-if="canOrder(s)" aria-hidden="true">⋮⋮</span><strong>{{s.name}}</strong><span class="small faint">{{s.tasks.length}}</span></div>
        <div class="pj-card" v-for="t in s.tasks" :key="t.id" :class="{done:t.status==='done', on:paneId===t.id}" :draggable="canMove(t)" @dragstart.stop="drag=t" @dragover.prevent @drop.stop="dropOn(s, t)" @click="openTask(t.id)" tabindex="0" @keydown.enter="openTask(t.id)">
          <div class="pj-card-title"><button class="tk-check sm" :class="{done:t.status==='done'}" @click.stop="toggleDone(t)" :aria-label="'Complete: '+t.title"><og-icon name="check" v-if="t.status==='done'"></og-icon></button>{{t.title}}</div>
          <div class="pj-card-meta"><span class="avatar xs" :title="t.assignee">{{ini(t.assignee)}}</span><span class="tk-due" :class="{late:t.status==='missed',today:t.due===P.today&&t.status==='open'}">{{dueLabel(t.due)}}</span>
            <span class="pj2-pill p1" v-if="t.priority===1">High</span><span class="pj2-pill" :class="'h-'+t.health" v-if="t.health">{{HEALTH[t.health]}}</span><span class="tag warn tk-wait-chip" v-if="t.waiting" :data-tip="'Waiting for: '+t.waiting.note">Waiting</span><span class="small faint" v-if="t.subTotal">✓ {{t.subDone}}/{{t.subTotal}}</span><span class="small faint" v-if="t.comments">💬 {{t.comments}}</span></div></div>
        <form class="pj-add" v-if="!P.project.archived" @submit.prevent="quickAdd(s)"><input v-model="adding[s.key]" placeholder="+ Add task" maxlength="300" :aria-label="'Add a task to '+s.name"></form>
      </div>
      <button class="btn text sm" style="align-self:flex-start" v-if="P.manage&&!P.project.archived" @click="addSection"><og-icon name="plus" class="sm"></og-icon>Add section</button>
    </div>

    <!-- CALENDAR -->
    <div class="pj2-cal" v-if="P&&tab==='calendar'">
      <div class="pj2-cal-head"><button class="btn sm" @click="calGo(0)">Today</button><button class="btn icon sm" @click="calGo(-1)" aria-label="Previous month"><og-icon name="left" class="sm"></og-icon></button><button class="btn icon sm" @click="calGo(1)" aria-label="Next month"><og-icon name="left" class="sm" style="transform:rotate(180deg)"></og-icon></button>
        <h2>{{calTitle}}</h2><span style="flex:1"></span><span class="small muted">Drag a task to another day to change its due date.</span></div>
      <div class="pj2-cal-grid"><div class="pj2-cal-dow" v-for="d in ['Mon','Tue','Wed','Thu','Fri','Sat','Sun']" :key="d">{{d}}</div>
        <div class="pj2-cal-day" v-for="c in calDays" :key="c.date" :class="{out:!c.inMonth, today:c.date===P.today, dragover:overDay===c.date}" @dragover.prevent="overDay=c.date" @dragleave="overDay=''" @drop="dropOnDay(c.date)">
          <span class="pj2-cal-n">{{c.n}}</span>
          <button class="pj2-cal-task" v-for="t in c.tasks" :key="t.id" :class="t.status" :draggable="canEdit(t)&&t.status!=='done'" @dragstart="drag=t" @click="openTask(t.id)" :title="t.title+' · '+t.assignee">{{t.title}}</button></div></div>
    </div>

    <!-- v4.16.0: TIMELINE, DASHBOARD, MESSAGES (assets/project_views.js) -->
    <og-prj-timeline v-if="P&&tab==='timeline'" :p="P" :groups="groups" :can-edit="canEdit" :pane-id="paneId" @open="openTask" @dates="patchDates" @toast="m=>$emit('toast',m)"></og-prj-timeline>
    <og-prj-dashboard v-if="P&&tab==='dashboard'" :p="P" @open="openTask" @tab="setTab"></og-prj-dashboard>
    <og-prj-messages v-if="P&&tab==='messages'" :pid="pid" :csrf="csrf" :me="me" :focus="msgAnchor" @focused="msgAnchor=''" @toast="m=>$emit('toast',m)" @fail="e=>$emit('fail',e)"></og-prj-messages>

    <!-- FILES -->
    <div class="pj2-card pj2-files" v-if="P&&tab==='files'">
      <div class="hm-card-head"><h2>Files and links</h2><span class="small muted">Photos and PDFs attached to comments, and links from the tasks and their comments.</span></div>
      <div class="hm-row" v-for="(f,i) in P.files" :key="i"><span class="hm-ic m-documents"><og-icon :name="f.file?'paperclip':'link'" class="sm"></og-icon></span>
        <div class="hm-main"><a class="hm-title" :href="f.url" target="_blank" rel="noopener noreferrer">{{f.file?f.file.name:f.url}}</a><div class="hm-sub">{{f.from==='upload'?'Attached to':f.from==='comment'?'In a comment on':'Link of'}} <button class="link small" @click="openTask(f.task)">{{f.title}}</button> · {{f.by}} · {{stamp(f.at)}}</div></div></div>
      <p class="hm-empty" v-if="!P.files.length">No files or links yet. Attach a photo or PDF to a comment, add a link to a task, or paste one in a comment.</p>
    </div>
  </section>

  <div v-if="purge.open&&P&&!mine" class="modal-backdrop" @mousedown.self="purge.open=false" @keydown.esc="purge.open=false">
    <div class="modal" role="dialog" aria-modal="true" aria-label="Delete project permanently" style="max-width:520px">
      <div class="modal-head"><h2>Delete “{{P.project.name}}” permanently?</h2><button class="btn icon ghost" @click="purge.open=false" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <div class="callout warn"><og-icon name="alert"></og-icon><div class="small">The project and <strong>all {{P.tasks.length}} of its tasks</strong> — with their sub-tasks, comments, history, sections, members and status updates — are removed for good. This cannot be undone. To keep the record instead, archive the project.</div></div>

      </div>
      <div class="modal-foot"><button class="btn ghost" @click="purge.open=false">Cancel</button>
        <button class="btn danger" :disabled="purge.busy" @click="purgeProject">{{purge.busy?'Deleting…':'Delete permanently'}}</button></div>
    </div>
  </div>
  <og-task-pane v-if="paneId" :id="paneId" :csrf="csrf" :members="P?P.members:[]" :projects="P&&P.myProjects?P.myProjects:[]" :me-name="meName" :me-id="me" :today="today" @close="paneId=0" @changed="refresh();refreshCounts()" @seen="refreshCounts" @toast="m=>$emit('toast',m)" @fail="e=>$emit('fail',e)"></og-task-pane>

  <!-- new / edit project -->
  <div v-if="form" class="modal-backdrop" @mousedown.self="form=null">
    <div class="modal mid" role="dialog" aria-modal="true"><div class="modal-head"><h2>{{form.id?'Edit project':'New project'}}</h2><button class="btn icon ghost" @click="form=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="saveProject">
        <div class="callout warn" v-if="formError"><og-icon name="alert"></og-icon><div>{{formError}}</div></div>
        <label class="field"><span>Project name</span><input v-model="form.name" maxlength="160" required></label>
        <label class="field"><span>Purpose / description <span class="hint">optional</span></span><textarea v-model="form.description" rows="3" maxlength="4000"></textarea></label>
        <div class="form-grid"><label class="field"><span>End date <span class="hint">optional</span></span><input type="date" v-model="form.due"></label>
          <div class="field"><span>Colour</span><div class="pj-colors"><button type="button" v-for="c in colors" :key="c" class="pj-color-opt" :class="{on:form.color===c}" @click="form.color=c" :aria-label="COLOR_NAMES[c]" :aria-pressed="form.color===c"><span :class="'c-'+c"></span>{{COLOR_NAMES[c]}}</button></div></div></div>
        <div class="field"><span>People</span>
          <div class="pj-person-row" v-for="m in form.members" :key="m.id"><span class="avatar">{{ini(m.name)}}</span><span class="pj-person-name" :title="m.name">{{m.name}}</span>
            <select v-model="m.role" :aria-label="'Role of '+m.name"><option value="responsible">Responsible</option><option value="monitor">Monitor</option><option value="member">Member</option></select>
            <button type="button" class="btn icon sm" @click="form.members=form.members.filter(x=>x.id!==m.id)" :aria-label="'Remove '+m.name"><og-icon name="close" class="sm"></og-icon></button></div>
          <div class="jo-pick"><input v-model="form.q" @input="search" placeholder="Add a person (Office of the Governor)" autocomplete="off">
            <div class="jo-hits" v-if="hits.length"><button type="button" v-for="p in hits" :key="p.id" @click="form.members.push({id:p.id,name:p.name,role:'member'});form.q='';hits=[]">{{p.name}} <span class="small faint">· {{p.position}}</span></button></div></div>
          <span class="hint">One Responsible person manages the project. Monitors oversee the work and are alerted about missed tasks. Members do the work.</span></div>
        <label class="field" v-if="!form.id"><span>Sections <span class="hint">one per line — workflow stages, phases or categories</span></span><textarea v-model="form.sections" rows="4"></textarea></label>
        <div class="modal-foot" style="margin:6px -20px -16px"><button type="button" class="btn" @click="form=null">Cancel</button><button class="btn primary" :disabled="busy">{{form.id?'Save':'Create project'}}</button></div>
      </form></div></div>
</div>`;
const component = {
  props: {view:String, tk:Object, csrf:String, me:String},
  emits: ['toast', 'fail', 'go'],
  template: TEMPLATE,
  data: () => ({ purge:{open:false, name:'', reason:'', busy:false}, ROLE, COLOR_NAMES, STATUS, STATUS_CLS, HEALTH, PRIO, TABS, SORTS, QUICK, COLUMNS, TABS_ALL, TAB_INFO, msgAnchor:'', menu:'', quick:{incomplete:true}, hidden:{}, editing:0, editText:'', searchOn:false, addMenu:false, filterOpen:false, sortOpen:false, dragSec:null, overSec:'', overDay:'', calMonth:null, st:{kind:'on_track', note:''}, projects:[], archived:false, busy:false, P:null, pid:0, tab:'list', f:{q:'', who:'', sort:'manual', done:false, group:''}, closed:{}, adding:{}, drag:null, paneId:0,
    form:null, formError:'', hits:[], timer:null, colors:['blue','teal','green','orange','red','purple','gray'] }),
  computed: {
    today(){ return (this.tk && this.tk.today) || new Date().toISOString().slice(0, 10); },
    mine(){ return this.view === 'prj-mine'; },
    meName(){ return (this.tk && this.tk.me && this.tk.me.name) || ''; },
    tabsShown(){ if (this.mine) return [['updates', 'Updates']].concat(TABS.filter(t => ['list', 'board', 'calendar', 'files'].includes(t[0])));
      const P = this.P, on = P && P.project.tabs; return TABS.filter(t => (P && P.views || !TABS_NEW.includes(t[0])) && (t[0] === 'overview' || t[0] === 'list' || !on || on.includes(t[0]))); },
    updMine(){ return ((this.tk && this.tk.counts) || {}).updatesMine || 0; },
    defaultGroup(){ return this.mine ? 'due' : 'sections'; },
    groupChoices(){ const c = this.mine ? {} : {sections:'Sections'}; Object.assign(c, {collab:'Collaborators', due:'Due date', priority:'Priority'}); if (this.mine) c.project = 'Project'; return c; },
    people(){ if (!this.P) return []; const m = new Map(); (this.P.members || []).forEach(x => m.set(x.id, x.name)); this.P.tasks.forEach(t => (t.collaborators || []).forEach(c => m.set(c.id, c.name)));
      return [...m].map(([id, name]) => ({id, name})).sort((a, b) => a.name.localeCompare(b.name)); },
    filterCount(){ return Object.keys(this.quick).filter(k => this.quick[k] && k !== 'incomplete').length + (this.f.who ? 1 : 0) + (this.f.q ? 1 : 0); },
    filterSummary(){ return QUICK.filter(q => this.quick[q[0]]).map(q => q[1]).concat(this.f.who ? ['Collaborator: ' + ((this.people.find(p => p.id === this.f.who) || {}).name || '')] : []).join(', '); },
    healthOn(){ return !!this.P && (this.mine ? (this.P.tasks || []).some(t => t.health !== false && t.health !== undefined) : !!this.P.health); },
    gridStyle(){ const cols = ['minmax(260px,1fr)']; if (!this.hidden.collab) cols.push('200px'); if (!this.hidden.due) cols.push('150px'); if (!this.hidden.priority) cols.push('120px'); if (this.healthOn && !this.hidden.health) cols.push('130px'); if (this.mine && !this.hidden.project) cols.push('190px'); cols.push('56px'); return {gridTemplateColumns:cols.join(' ')}; },
    /** the tasks after filters and search (one list for List, Board and Calendar) */
    visibleTasks(){
      if (!this.P) return [];
      const today = this.P.today, d0 = new Date(today + 'T00:00:00'), dow = (d0.getDay() + 6) % 7, iso = d => d.toISOString().slice(0, 10);
      const wkEnd = iso(new Date(d0.getTime() + (6 - dow) * 864e5 + 12 * 36e5)), nxStart = iso(new Date(d0.getTime() + (7 - dow) * 864e5 + 12 * 36e5)), nxEnd = iso(new Date(d0.getTime() + (13 - dow) * 864e5 + 12 * 36e5));
      const q = (this.f.q || '').trim().toLowerCase(), Q = this.quick, me = this.me;
      return this.P.tasks.filter(t => {
        if (Q.incomplete && !Q.completed && t.status === 'done') return false;
        if (Q.completed && !Q.incomplete && t.status !== 'done') return false;
        if (Q.mine && !(t.collaborators || []).some(c => c.id === me)) return false;
        if (Q.week && !(t.due >= today && t.due <= wkEnd)) return false;
        if (Q.next && !(t.due >= nxStart && t.due <= nxEnd)) return false;
        if (Q.missed && t.status !== 'missed') return false;
        if (this.f.who && !(t.collaborators || []).some(c => c.id === this.f.who)) return false;
        if (q && !(t.title.toLowerCase().includes(q) || (t.collaborators || []).some(c => c.name.toLowerCase().includes(q)))) return false;
        return true; });
    },
    groups(){
      if (!this.P) return [];
      const g = this.f.group || this.defaultGroup, s = this.f.sort, P = this.P;
      const key = {due:t => t.due, collab:t => ((t.collaborators || [])[0] || {}).name || '~', creator:t => t.assigner || '', created:t => t.createdAt || '', modified:t => t.updatedAt || '',
        completed:t => t.completedAt || '', title:t => t.title.toLowerCase(), priority:t => t.priority, project:t => ((P.projectNames || {})[t.projectId] || {}).name || '~'}[s];
      let tasks = this.visibleTasks.slice();
      if (key) tasks.sort((a, b) => { const x = key(a), y = key(b); const r = x < y ? -1 : x > y ? 1 : 0; return ['modified', 'completed', 'created'].includes(s) ? -r : r; });
      if (g === 'sections') {
        const out = P.sections.map(sec => ({key:'s' + sec.id, id:sec.id, name:sec.name, tasks:tasks.filter(t => t.sectionId === sec.id)}));
        const none = tasks.filter(t => !t.sectionId || !P.sections.some(x => x.id === t.sectionId));
        if (none.length || !out.length) out.unshift({key:'s0', id:0, name:'No section', tasks:none});
        return out;
      }
      const buckets = new Map(), put = (k, name, t) => { if (!buckets.has(k)) buckets.set(k, {key:g + ':' + k, id:0, name, tasks:[]}); buckets.get(k).tasks.push(t); };
      const today = P.today, wk = new Date(new Date(today + 'T00:00:00').getTime() + 7 * 864e5).toISOString().slice(0, 10);
      tasks.forEach(t => {
        if (g === 'due') { if (t.status === 'done') put('5', 'Completed', t); else if (t.status === 'missed' || t.due < today) put('1', 'Overdue', t); else if (t.due === today) put('2', 'Today', t); else if (t.due <= wk) put('3', 'Upcoming', t); else put('4', 'Later', t); }
        else if (g === 'priority') put(String(t.priority), PRIO[t.priority] || 'Medium', t);
        else if (g === 'project') { const pn = (P.projectNames || {})[t.projectId]; put(pn ? 'p' + t.projectId : 'zz', pn ? pn.name : 'No project', t); }
        else { const cs = t.collaborators || []; if (!cs.length) put('zz', 'No collaborator', t); cs.forEach(c => put(c.name, c.name, t)); }
      });
      const out = [...buckets.entries()].sort((a, b) => a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : 0).map(e => e[1]);
      return out.length ? out : [{key:g + ':none', id:0, name:g === 'due' ? 'Today' : 'Tasks', tasks:[]}];
    },
    status(){ return this.P && this.P.status && this.P.status[0] || null; },
    monitors(){ return this.P ? this.P.members.filter(m => m.role === 'monitor') : []; },
    calTitle(){ const d = this.calMonth || new Date(); return d.toLocaleDateString('en-PH', {month:'long', year:'numeric'}); },
    /* six weeks from the Monday on or before the 1st; each day carries the tasks due that day */
    calDays(){ if (!this.P) return []; const m = this.calMonth || new Date((this.P.today || '') + 'T00:00:00'), first = new Date(m.getFullYear(), m.getMonth(), 1);
      const start = new Date(first); start.setDate(1 - ((first.getDay() + 6) % 7)); const out = [];
      const tasks = this.visibleTasks, iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
      for (let i = 0; i < 42; i++) { const d = new Date(start); d.setDate(start.getDate() + i); const k = iso(d); out.push({date:k, n:d.getDate(), inMonth:d.getMonth() === first.getMonth(), tasks:tasks.filter(t => t.due === k)}); }
      return out; },
    upcoming(){ return this.P ? this.P.tasks.filter(t => t.status !== 'done').slice().sort((a, b) => a.due.localeCompare(b.due)).slice(0, 8) : []; },
  },
  mounted(){ this._openTask = () => { if (this.view !== 'prj-mine' && this.view !== 'prj-project') return; const ot = Number(sessionStorage.getItem('og-open-task') || 0); if (ot && this.P) { sessionStorage.removeItem('og-open-task'); this.openTask(ot); } };
    window.addEventListener('og-open-task', this._openTask);
    this._openProject = () => { const id = Number(sessionStorage.getItem('og-project') || 0); if (this.view === 'prj-project' && id) { if (id !== this.pid) this.P = null; this.loadProject(id); } };   // v4.16.0
    window.addEventListener('og-open-project', this._openProject);
    this._closeMenus = e => { if (!e.target.closest || !e.target.closest('.pj2-menu-wrap')) { this.addMenu = this.filterOpen = this.sortOpen = false; if (!e.target.closest('.pj2-options')) this.menu = ''; } }; document.addEventListener('mousedown', this._closeMenus); },
  beforeUnmount(){ document.removeEventListener('mousedown', this._closeMenus); window.removeEventListener('og-open-task', this._openTask); window.removeEventListener('og-open-project', this._openProject); },
  watch: { view:{ immediate:true, handler(v){ if (v === 'prj-projects') { this.loadProjects(); if (sessionStorage.getItem('og-new') === 'project') { sessionStorage.removeItem('og-new'); this.$nextTick(() => this.openProjectForm()); } } if (v === 'prj-mine') { this.P = null; this.tab = 'list'; this.f.group = 'due'; this.menu = ''; this.loadMine(); if (sessionStorage.getItem('og-new') === 'task') { sessionStorage.removeItem('og-new'); this.$nextTick(() => this.newTaskFull()); } return; }
      if (v === 'prj-project') { this.f.group = 'sections'; const id = this.pid || Number(sessionStorage.getItem('og-project') || 0); if (id) this.loadProject(id); else this.$emit('go', 'prj-projects'); } } } },
  methods: {
    ini, stamp, dueLabel(d){ return dueLabel(d, this.today); },
    pct(p){ const n = p.done + p.open + p.missed; return n ? Math.round(p.done * 100 / n) : 0; },
    load(id){ return this.P && this.P.people.find(x => x.id === id); },
    whoChoices(t){ const l = this.P.members.map(m => ({id:m.id, name:m.name})); if (!l.some(m => m.id === t.assigneeId)) l.unshift({id:t.assigneeId, name:t.assignee}); return l; },
    canMove(t){ return !!this.P && !this.mine && !this.P.project.archived && (this.f.group || 'sections') === 'sections' && (this.P.manage || t.inCharge || (t.collaborators || []).some(c => c.id === this.me) || t.assignerId === this.me) && (this.f.sort === 'manual' || this.tab !== 'list'); },
    async loadProjects(){ this.busy = true; try { this.projects = (await api(this.csrf, 'projects', {params:{archived:this.archived ? 1 : ''}})).data.rows; } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    openProject(id){ this.pid = id; sessionStorage.setItem('og-project', String(id)); this.P = null; this.tab = 'list'; if (this.view === 'prj-project') this.loadProject(id); else this.$emit('go', 'prj-project'); },
    async loadProject(id){ this.pid = id; try { const d = (await api(this.csrf, 'project', {params:{id}})).data; d.status = d.status || []; d.files = d.files || []; d.today = d.today || new Date(Date.now() + 8 * 36e5).toISOString().slice(0, 10); this.P = d;
        const an = sessionStorage.getItem('og-project-anchor'); if (an) { sessionStorage.removeItem('og-project-anchor'); if (/^m-\d+$/.test(an) && d.views) { this.msgAnchor = an; this.setTab('messages'); } }   // v4.16.0: a message notification
        const ot = Number(sessionStorage.getItem('og-open-task') || 0); if (ot) { sessionStorage.removeItem('og-open-task'); this.paneId = ot; } } catch (e) { this.$emit('fail', e); if (e.status === 404 || e.status === 403) { sessionStorage.removeItem('og-project'); this.$emit('go', 'prj-projects'); } } },
    refresh(){ if (this.view === 'prj-mine') return this.loadMine(); if (this.pid && this.view === 'prj-project') this.loadProject(this.pid); },
    async purgeProject(){ this.purge.busy = true;
      try { const r = await api(this.csrf, 'purge_project', {method:'POST', body:{id:this.pid}});
        this.purge.open = false; this.$emit('toast', 'Project deleted permanently' + (r.data && r.data.tasks ? ' with its ' + r.data.tasks + ' task(s).' : '.')); this.P = null; this.$emit('go', 'prj-projects'); }
      catch (e) { this.$emit('fail', e); } finally { this.purge.busy = false; } },
    openMenu(m){ this.menu = this.menu === m ? '' : m; this.addMenu = false; },
    toggleQuick(k){ const q = {...this.quick, [k]:!this.quick[k]}; if (k === 'completed' && q.completed) q.incomplete = false; if (k === 'incomplete' && q.incomplete) q.completed = false; this.quick = q; },
    clearFilters(){ this.quick = {incomplete:true}; this.f.who = ''; this.f.q = ''; this.searchOn = false; },
    toggleSearch(){ this.searchOn = !this.searchOn; if (!this.searchOn) this.f.q = ''; else this.$nextTick(() => this.$refs.search && this.$refs.search.focus()); },
    collabLabel(t){ const c = t.collaborators || []; if (!c.length) return ''; return shortName(c[0].name) + (c.length > 1 ? ' +' + (c.length - 1) : ''); },
    // v4.17.0: 'Today – Dec 7', 'Dec 4 – 8', 'Dec 30 – Jan 2', or the due date alone
    rangeLabel(t){ if (!t.due) return ''; const a = t.start && t.start < t.due ? t.start : ''; if (!a) return this.dueLabel(t.due);
      const A = this.dueLabel(a), x = new Date(a + 'T00:00:00'), y = new Date(t.due + 'T00:00:00'), same = x.getMonth() === y.getMonth() && x.getFullYear() === y.getFullYear() && /^[A-Z][a-z]{2} \d+$/.test(A);
      return A + ' – ' + (same ? String(y.getDate()) : this.dueLabel(t.due)); },
    pick(e){ try { if (e.target.showPicker) e.target.showPicker(); } catch {} },
    startRename(t){ if (!(this.canEdit(t) || t.inCharge)) { this.openTask(t.id); return; } this.editing = t.id; this.editText = t.title; this.$nextTick(() => { const el = this.$el.querySelector('.pj2-rename'); if (el) { el.focus(); el.select(); } }); },
    async saveRename(t){ if (this.editing !== t.id) return; const v = this.editText.trim(); this.editing = 0; if (!v || v === t.title) return; t.title = v; await this.patch(t, 'title', v); },
    async loadMine(){ try { const d = (await api(this.csrf, 'mine_view')).data;
        this.P = {mine:true, project:{id:0, name:'My tasks', color:'blue', archived:false, open:0, missed:0, done:0, dueSoon:0}, members:[], sections:[], tasks:d.tasks || [], people:[], activity:[], status:[], files:d.files || [],
          projectNames:d.projects || {}, myProjects:d.myProjects || [], manage:false, myRole:'', today:d.today || new Date(Date.now() + 8 * 36e5).toISOString().slice(0, 10)};
        const ot = Number(sessionStorage.getItem('og-open-task') || 0); if (ot) { sessionStorage.removeItem('og-open-task'); this.paneId = ot; } }
      catch (e) { this.$emit('fail', e); } },
    tabOn(k){ const on = this.P && this.P.project.tabs; return !on || on.includes(k); },
    async toggleTab(k){ const now = Object.keys(TAB_INFO).filter(x => this.tabOn(x)), next = this.tabOn(k) ? now.filter(x => x !== k) : now.concat(k);
      this.busy = true; const d = await this.post('project_tabs', {id:this.pid, tabs:next}); this.busy = false;
      if (!d) return; this.P = d; if (this.tabOn(k)) { this.menu = ''; this.setTab(k); } else if (!this.tabsShown.some(t => t[0] === this.tab)) this.setTab('list'); },
    /** Timeline drag: the new start and due dates, saved in an order the server accepts (a start never after its due date). */
    async patchDates(t, start, due){ const ch = [];
      if (due !== t.due) ch.push(['due', due]); if (start !== (t.start || '')) ch.push(['start', start]);
      if (ch.length === 2 && due < t.due) ch.reverse();
      for (const [f, v] of ch) { const r = await this.post('patch', {id:t.id, field:f, value:v}); if (r === null) return; }
      this.refresh(); },
    setTab(t){ this.tab = t; this.addMenu = this.filterOpen = this.sortOpen = false; if (t === 'calendar' && !this.calMonth) this.calMonth = new Date((this.P && this.P.today || '') + 'T00:00:00'); },
    shortDate(v){ const d = new Date(String(v || '').slice(0, 10) + 'T00:00:00'); return isNaN(d) ? '' : d.toLocaleDateString('en-PH', {month:'short', day:'numeric', year:'numeric'}); },
    canEdit(t){ return !!this.P && !this.P.project.archived && (this.P.manage || t.assignerId === this.me); },
    canOrder(sec){ return !!this.P && !this.mine && this.P.manage && !this.P.project.archived && !!sec.id && this.f.sort === 'manual' && (this.f.group || 'sections') === 'sections'; },
    focusAdd(g){ if (!g) return; this.closed = {...this.closed, [g.key]:false}; this.$nextTick(() => { const el = this.$refs['add-' + g.key]; (Array.isArray(el) ? el[0] : el)?.focus(); }); },
    newTaskFull(){ sessionStorage.setItem('og-new', 'task'); this.$emit('go', 'prj-assigned'); },
    /** A section (or a task) dropped on a section: sections are reordered; tasks move as before. */
    async dropOnSection(sec, before){ this.overSec = '';
      if (this.dragSec) { const from = this.dragSec; this.dragSec = null; if (!sec.id || from.id === sec.id) return;
        const ids = this.P.sections.map(x => x.id).filter(id => id !== from.id); ids.splice(ids.indexOf(sec.id), 0, from.id);
        this.P.sections = ids.map(id => this.P.sections.find(x => x.id === id));   // show it at once; the server confirms
        const d = await this.post('sections_order', {id:this.pid, ids}); if (d) this.P = d; return; }
      return this.dropOn(sec, before); },
    calGo(step){ if (!step) { this.calMonth = new Date(this.P.today + 'T00:00:00'); return; } const d = new Date(this.calMonth); d.setDate(1); d.setMonth(d.getMonth() + step); this.calMonth = d; },
    async dropOnDay(date){ this.overDay = ''; const t = this.drag; this.drag = null; if (!t || t.due === date) return;
      if (!this.canEdit(t)) { this.$emit('toast', 'Only the person who assigned it or the project\'s Responsible person can change its date.'); return; }
      t.due = date; await this.patch(t, 'due', date); },
    async postStatus(){ this.busy = true; const d = await this.post('project_status', {id:this.pid, kind:this.st.kind, note:this.st.note}, true); this.busy = false; if (d) { this.P = d; this.st.note = ''; } return !!d; },
    toggle(k){ this.closed = {...this.closed, [k]:!this.closed[k]}; },
    openTask(id){ if (this.paneId === id) { this.paneId = 0; this.$nextTick(() => { this.paneId = id; }); } else this.paneId = id; },
    openAt(id, anchor){ try { if (anchor) sessionStorage.setItem('og-open-anchor', anchor); } catch {} this.openTask(id); },
    setCounts(c){ if (this.tk && c) this.tk.counts = c; },
    async refreshCounts(){ try { this.setCounts((await api(this.csrf, 'counts')).data); } catch {} },
    async post(action, body, toast){ try { const r = await api(this.csrf, action, {method:'POST', body}); if (toast && r.message) this.$emit('toast', r.message); return r.data; } catch (e) { this.$emit('fail', e); this.refresh(); return null; } },
    async patch(t, field, value){ await this.post('patch', {id:t.id, field, value}); this.refresh(); },
    async toggleDone(t){ if (t.status !== 'done' && t.subTotal > t.subDone && !confirm((t.subTotal - t.subDone) + ' sub-task(s) are not done yet. Mark the task complete and tick them too?')) return;
      await this.post(t.status === 'done' ? 'reopen' : 'done', {id:t.id}, true); this.refresh(); },
    async dropOn(s, before){ const t = this.drag; this.drag = null; if (!t || (before && before.id === t.id)) return;
      if (!this.canMove(t)) { this.$emit('toast', 'You cannot move this task.'); return; }
      const sec = this.P.tasks.find(x => x.id === t.id); if (sec) { sec.sectionId = s.id || null; }   // show the move at once; the server confirms
      await this.post('move', {id:t.id, sectionId:s.id || 0, beforeId:before ? before.id : 0}); this.refresh(); },
    async quickAdd(s){ const title = (this.adding[s.key] || '').trim(); if (!title) return; this.adding = {...this.adding, [s.key]:''};
      if (this.mine) { const due = new Date(new Date(this.P.today + 'T00:00:00').getTime() + 7 * 864e5 + 12 * 36e5).toISOString().slice(0, 10);
        const r = await this.post('create', {title, assignees:[this.me], due, priority:2}); if (r) { this.$emit('toast', 'Added — due in a week; change it in the task.'); await this.loadMine(); if (r.id) this.paneId = r.id; } return; }
      const r = await this.post('quick_add', {id:this.pid, sectionId:s.id || 0, title}); if (r) { this.$emit('toast', 'Added — set the Responsible person and due date in the task.'); await this.loadProject(this.pid); if (r.id) this.paneId = r.id; } },
    async addSection(){ const n = prompt('Section name (e.g. For review, Procurement, This week)'); if (n && n.trim()) { const d = await this.post('section_save', {id:this.pid, name:n.trim()}); if (d) this.P = d; } },
    async renameSection(s){ const n = prompt('Rename section', s.name); if (n && n.trim() && n.trim() !== s.name) { const d = await this.post('section_save', {id:this.pid, sectionId:s.id, name:n.trim()}); if (d) this.P = d; } },
    async deleteSection(s){ if (!confirm('Remove the section “' + s.name + '”? Its tasks stay, under “No section”.')) return; const d = await this.post('section_delete', {id:this.pid, sectionId:s.id}, true); if (d) this.P = d; },
    async archive(on){ if (on && !confirm('Archive this project? Its tasks and history are kept; it moves to Archived.')) return; const d = await this.post('project_archive', {id:this.pid, archive:on}, true); if (d) this.P = d; },
    openProjectForm(P){ this.formError = ''; this.hits = [];
      this.form = P ? {id:P.project.id, name:P.project.name, description:P.project.description, due:P.project.due || '', color:P.project.color, members:P.members.map(m => ({...m})), q:''}
                    : {id:0, name:'', description:'', due:'', color:'blue', members:[{id:this.me, name:(this.tk.me || {}).name || 'Me', role:'responsible'}], q:'', sections:(this.tk.defaultSections || ['To do','In progress','For review','Done']).join('\n')}; },
    search(){ clearTimeout(this.timer); const q = this.form.q.trim(); if (q.length < 2) { this.hits = []; return; } this.timer = setTimeout(async () => { try { this.hits = (await api(this.csrf, 'people', {params:{q}})).data.filter(p => !this.form.members.some(m => m.id === p.id)); } catch { this.hits = []; } }, 250); },
    async saveProject(){ const f = this.form, resp = f.members.filter(m => m.role === 'responsible');
      if (resp.length !== 1) { this.formError = 'Choose exactly one Responsible person.'; return; } this.busy = true; this.formError = '';
      try { const r = await api(this.csrf, 'project_save', {method:'POST', body:{id:f.id, name:f.name, description:f.description, due:f.due, color:f.color, responsible:resp[0].id,
          members:f.members.filter(m => m.role !== 'responsible').map(m => ({id:m.id, role:m.role})), sections:f.id ? undefined : String(f.sections || '').split('\n').map(x => x.trim()).filter(Boolean)}});
        this.$emit('toast', r.message || 'Project saved.'); this.form = null; this.P = r.data; this.pid = r.data.project.id; sessionStorage.setItem('og-project', String(this.pid)); if (this.view !== 'prj-project') this.$emit('go', 'prj-project'); }
      catch (e) { this.formError = e.message; } finally { this.busy = false; } },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-task-pane', pane); app.component('og-projects', component); });
})();
