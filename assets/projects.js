'use strict';
/* Projects — the task lists, desktop screens (component <og-tasks>, and <og-task-updates> — the Updates tab also used by My tasks). Server: projects/api.php.
   Views: prj-mine · prj-assigned · prj-team · prj-monitoring · prj-compliance · prj-settings */
(() => {
const API = 'projects/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DOW = [['1','Mon'],['2','Tue'],['3','Wed'],['4','Thu'],['5','Fri'],['6','Sat'],['7','Sun']];
const pad = n => String(n).padStart(2, '0');
const PRIO = {1:'High', 2:'Normal', 3:'Low'};
const SCOPES = {'prj-mine':'mine', 'prj-assigned':'assigned', 'prj-team':'team', 'prj-monitoring':'monitoring'};
const UPD_KEY = {mine:'updatesMine', assigned:'updatesAssigned', team:'updatesTeam', monitoring:'updatesMonitoring', any:'updates'};
const WHEN = {mine:[['open','To do'],['done','Completed']], assigned:[['open','Not done'],['overdue','Missed'],['done','Done'],['any','All']], team:[['open','Not done'],['overdue','Missed'],['done','Done'],['any','All']], monitoring:[['open','Not done'],['overdue','Missed'],['done','Done']]};

const TEMPLATE = `
<div class="tk">
  <section v-if="scope">
    <div class="page-head"><div><div class="page-icon"><og-icon :name="scope==='mine'?'check':scope==='assigned'?'send':'users'"></og-icon></div>
      <h1>{{scope==='mine'?'My tasks':scope==='assigned'?'Assigned by me':scope==='monitoring'?'Monitoring':'My division'}}</h1>
      <p>{{scope==='mine'?'Tasks you are Responsible for, and sub-tasks given to you. A task not done by the end of its due day is counted as missed.':scope==='assigned'?'Tasks you gave to others, and how they are going.':scope==='monitoring'?'Tasks you oversee — as a task Monitor, or as Monitor / Responsible of their project.':'Tasks of the people in the division(s) you head.'}}</p></div>
      <div class="page-actions"><button class="btn primary" @click="openNew()"><og-icon name="plus" class="sm"></og-icon>New task</button></div></div>
    <div class="db-bar">
      <div class="db-tabs" role="tablist"><button class="db-tab" role="tab" :aria-selected="list.when==='updates'" :class="{on:list.when==='updates'}" @click="list.when='updates'" data-tip="What other people did on these tasks">Updates<span class="tk-red-badge" v-if="updBadge">{{updBadge}}</span></button>
        <button class="db-tab" role="tab" v-for="w in WHEN[scope]" :key="w[0]" :aria-selected="list.when===w[0]" :class="{on:list.when===w[0]}" @click="list.when=w[0];load(1)">{{w[1]}}<span class="count-badge" v-if="badge(w[0])">{{badge(w[0])}}</span></button></div>
      <div class="db-tools" v-if="list.when!=='updates'"><select v-if="scope==='team'&&tk.divisions.length>1" v-model="list.division" @change="load(1)"><option value="">All my divisions</option><option v-for="d in tk.divisions" :key="d.id" :value="d.id">{{d.name}}</option></select>
        <input type="search" v-model="list.q" @input="soon" placeholder="Search tasks or people…" aria-label="Search"></div></div>
    <og-task-updates v-if="list.when==='updates'" :scope="scope" :csrf="csrf" :today="tk.today" :counts="tk.counts" @open="openTask" @counts="c=>$emit('counts',c)" @fail="e=>$emit('fail',e)"></og-task-updates>
    <template v-else>
    <div class="db-count">{{list.busy?'Loading…':list.total+' task'+(list.total===1?'':'s')}}</div>
    <div class="tk-list">
      <template v-for="g in groups" :key="g.key"><h3 class="tk-group" v-if="g.name">{{g.name}} <span class="small faint">{{g.rows.length}}</span></h3>
      <div class="tk-row" v-for="t in g.rows" :key="t.id" :class="['s-'+t.status,{on:panel.id===t.id}]" @click="openTask(t.id)">
        <button class="tk-check" v-if="scope==='mine'&&(t.status==='open'||t.status==='missed')" @click.stop="quickDone(t)" :title="'Mark done: '+t.title" :aria-label="'Mark done: '+t.title"></button>
        <span class="tk-check done" v-else-if="t.status==='done'"><og-icon name="check"></og-icon></span>
        <span class="tk-check off" v-else></span>
        <div class="grow"><div class="tk-title">{{t.title}}<span class="tk-prio" v-if="t.priority===1">High</span><og-icon name="repeat" class="sm faint" v-if="t.recurring" title="Repeats"></og-icon><og-icon name="link" class="sm faint" v-if="t.link"></og-icon></div>
          <div class="small faint">{{scope==='mine'?'from '+t.assigner:t.assignee}}<template v-if="t.people.length>1"> · {{t.people.length-1}} monitor{{t.people.length>2?'s':''}}</template><template v-if="t.mySubtasks"> · {{t.mySubtasks}} sub-task{{t.mySubtasks===1?'':'s'}} for you</template><template v-if="t.comments"> · {{t.comments}} comment{{t.comments===1?'':'s'}}</template></div></div>
        <span class="tk-progress" v-if="t.subTotal" :title="t.subDone+' of '+t.subTotal+' sub-tasks done'"><span :style="{width:Math.round(t.subDone*100/t.subTotal)+'%'}"></span><b>{{t.subDone}}/{{t.subTotal}}</b></span>
        <span class="tk-due" :class="{late:t.status==='missed'||(t.status==='open'&&t.due<tk.today), today:t.status==='open'&&t.due===tk.today}">{{dueLabel(t)}}</span>
        <span class="tag warn tk-wait-chip" v-if="t.waiting" :data-tip="'Waiting for: '+t.waiting.note">Waiting</span>
        <span class="tag dot" :class="tagCls(t)">{{t.status==='done'&&t.late?'Done late':tk.statuses[t.status]}}</span>
      </div>
      </template>
    </div>
    <p class="empty" v-if="!list.busy&&!list.rows.length">{{emptyText}}</p>
    <div class="pager" v-if="list.more||list.page>1"><button class="btn sm" :disabled="list.page<=1" @click="load(list.page-1)">Previous</button><span class="small">Page {{list.page}}</span><button class="btn sm" :disabled="!list.more" @click="load(list.page+1)">Next</button></div>
    </template>
  </section>

  <!-- ======================================================== COMPLIANCE -->
  <section v-if="view==='prj-compliance'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="board"></og-icon></div><h1>Compliance</h1>
      <p>Done on time, done late and missed — for {{comp.data?comp.data.scope:'…'}}. Rate = on time ÷ (on time + late + missed).</p></div></div>
    <div class="db-bar"><div class="db-tools" style="margin-left:0"><label class="small">From <input type="date" v-model="comp.from" @change="loadComp"></label><label class="small">To <input type="date" v-model="comp.to" @change="loadComp"></label>
      <select v-if="tk.divisions.length" v-model="comp.division" @change="loadComp"><option value="">{{tk.me.super?'Everyone':'All my divisions'}}</option><option v-for="d in tk.divisions" :key="d.id" :value="d.id">{{d.name}}</option></select></div></div>
    <div v-if="comp.busy" class="empty">Computing…</div>
    <template v-else-if="comp.data">
      <div class="dm-action-grid"><div class="dm-action" v-for="k in [['rate','On-time rate'],['ontime','On time'],['late','Done late'],['missed','Missed'],['pending','Still to do']]" :key="k[0]" :class="{hot:k[0]==='missed'&&comp.data.total.missed}">
        <span class="dm-action-n num">{{k[0]==='rate'?(comp.data.total.rate===null?'—':comp.data.total.rate+'%'):comp.data.total[k[0]]}}</span><span class="dm-action-label">{{k[1]}}</span></div></div>
      <h3>By person</h3>
      <div class="table-wrap"><table class="db"><thead><tr><th>Person</th><th class="right">Tasks</th><th class="right">On time</th><th class="right">Late</th><th class="right">Missed</th><th class="right">To do</th><th class="right" data-tip="Waiting for someone else (still counted if missed)">Waiting</th><th style="width:30%">On-time rate</th></tr></thead>
        <tbody><tr v-for="p in comp.data.people" :key="p.id" class="static"><td>{{p.name}}</td><td class="right num">{{p.total}}</td><td class="right num">{{p.ontime}}</td><td class="right num">{{p.late}}</td><td class="right num" :class="{'warn-text':p.missed}">{{p.missed}}</td><td class="right num">{{p.pending}}</td><td class="right num">{{p.waiting||0}}</td>
          <td><div class="tk-rate" v-if="p.rate!==null"><span :style="{width:p.rate+'%'}" :class="{low:p.rate<70}"></span><b>{{p.rate}}%</b></div><span class="small faint" v-else>nothing due yet</span></td></tr></tbody></table></div>
      <p class="empty" v-if="!comp.data.people.length">No tasks were due in this period.</p>
      <template v-if="comp.data.recurring.length"><h3 style="margin-top:16px">Recurring tasks</h3>
        <div class="table-wrap"><table class="db"><thead><tr><th>Task</th><th>Person</th><th class="right">Due</th><th class="right">On time</th><th class="right">Late</th><th class="right">Missed</th><th class="right">Rate</th></tr></thead>
          <tbody><tr v-for="r in comp.data.recurring" :key="r.id" class="static"><td>{{r.title}}</td><td class="small">{{r.name}}</td><td class="right num">{{r.ontime+r.late+r.missed}}</td><td class="right num">{{r.ontime}}</td><td class="right num">{{r.late}}</td><td class="right num" :class="{'warn-text':r.missed}">{{r.missed}}</td><td class="right num">{{r.rate===null?'—':r.rate+'%'}}</td></tr></tbody></table></div></template>
    </template>
  </section>

  <!-- ======================================================== SETTINGS (Super Admin) -->
  <section v-if="view==='prj-settings'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="edit"></og-icon></div><h1>Projects · Settings</h1><p>Who counts as Office of the Governor staff, and the divisions with their heads (they are alerted when a task is missed).</p></div></div>
    <div class="tk-set-card"><div class="tk-set-pad"><h2>Who can use Projects</h2>
      <p class="small muted" style="margin:4px 0 0">Everyone the OG admins gave access in <strong>Users</strong> — any department. A person needs their OG account linked to HRMIS to be given tasks.</p></div></div>
    <div class="tk-set-card"><div class="tk-set-pad"><h2>Permanent deletion</h2>
      <p class="small muted" style="margin:4px 0 10px">Super Admins can always delete tasks and projects permanently. Add the people who may also do it — for example the Governor's EA. Everyone else can only cancel tasks.</p>
      <div class="tk-div-people" style="margin-bottom:10px"><span class="badge b-nav" v-for="p in set.del" :key="p.id" style="height:28px">{{p.name}} <button class="link" style="margin-left:4px" @click="set.del=set.del.filter(x=>x.id!==p.id)" :aria-label="'Remove '+p.name" data-tip="Remove">×</button></span>
        <span class="small faint" v-if="!set.del.length">Only Super Admins.</span></div>
      <div class="tk-set-line"><div class="jo-pick" style="flex:1"><input v-model="set.delQ" @input="delSoon" placeholder="Add a person (type a name)" autocomplete="off" aria-label="Add a person who can delete permanently">
          <div class="jo-hits" v-if="set.delHits.length"><button v-for="p in set.delHits" :key="p.id" @click="set.del.push({id:p.id,name:p.name});set.delQ='';set.delHits=[]">{{p.name}} <span class="small faint">· {{p.position}}<template v-if="p.department"> · {{p.department}}</template></span></button></div></div>
        <button class="btn primary" :disabled="busy" @click="delSave">Save</button></div></div></div>
    <div class="tk-set-card"><div class="tk-set-head"><h2>Divisions</h2><span class="badge b-n">{{set.divisions.length}}</span><span style="flex:1"></span><button class="btn sm primary" @click="editDivision()"><og-icon name="plus" class="sm"></og-icon>Add division</button></div>
      <div class="tk-div-row" v-for="d in set.divisions" :key="d.id">
        <div><div class="tk-div-name">{{d.name}} <span class="badge b-n" v-if="!d.active">Inactive</span></div><div class="small muted">{{d.members.length}} {{d.members.length===1?'person':'people'}}</div></div>
        <div class="tk-div-people"><span class="badge" v-for="m in d.members" :key="m.id" :class="m.head?'b-nav':'b-n'">{{m.head?'★ ':''}}{{m.name}}<template v-if="m.head"> — head</template></span></div>
        <button class="btn sm" @click="editDivision(d)">Edit</button></div>
      <p class="empty left small" style="padding:14px 20px;margin:0" v-if="!set.divisions.length">No divisions yet. Add them so division heads are alerted about missed tasks.</p></div>
  </section>

  <!-- the same task detail pane as in Projects (assets/projects_lists.js) -->
  <og-task-pane v-if="panel.id" :id="panel.id" :csrf="csrf" :today="tk.today" :members="[]" :me-name="tk.me&&tk.me.name" :me-id="tk.me&&tk.me.hid" @close="closeTask" @changed="list.when!=='updates'&&load(list.page);refreshCounts()" @seen="refreshCounts" @toast="m=>$emit('toast',m)" @fail="e=>$emit('fail',e)"></og-task-pane>

  <!-- ======================================================== MODALS -->
  <div v-if="modal" class="modal-backdrop" @mousedown.self="closeModal" @keydown.esc.prevent.stop="closeModal">
    <div class="modal" :class="{mid:modal!=='division'}" role="dialog" aria-modal="true">
      <div class="modal-head"><h2>{{modal==='new'?'New task':modal==='edit'?'Edit task':modal==='people'?'People in charge':'Division'}}</h2><button class="btn icon ghost" @click="closeModal" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="submit">
        <div class="callout warn" v-if="modalError"><og-icon name="alert"></og-icon><div>{{modalError}}</div></div>
        <template v-if="modal==='new'||modal==='edit'">
          <label class="field"><span>What needs to be done</span><input v-model="form.title" maxlength="300" required autofocus></label>
          <div class="field" v-if="modal==='new'"><span>Collaborators <span class="hint">the people doing it — several people share one task (anyone with PGR-WORKSPACE access)</span></span>
            <div class="jo-picked" v-for="p in form.people" :key="p.id"><strong>{{p.name}}</strong><span class="small faint">{{p.position}}</span><span class="small warn-text" v-if="!p.canSignIn">· no OG access yet</span><button type="button" class="btn ghost sm" @click="form.people=form.people.filter(x=>x.id!==p.id)">Remove</button></div>
            <div class="jo-pick"><input v-model="form.q" @input="peopleSoon" placeholder="Type a name" autocomplete="off">
              <div class="jo-hits" v-if="hits.length"><button type="button" v-for="p in hits" :key="p.id" @click="addPerson(p)"><strong>{{p.name}}</strong><span class="small faint"> · {{p.position}}</span></button></div></div>
            <button type="button" class="link small" v-if="!form.people.some(p=>p.id===tk.me.hid)&&tk.me.hid" @click="addMe">+ Assign to myself</button></div>
          <label class="check" v-if="modal==='new'&&form.people.length>1"><input type="checkbox" v-model="form.eachOwn"> Give each person their own task instead ({{form.people.length}} tasks)</label>
          <div class="field" v-if="modal==='new'"><span>Monitors <span class="hint">optional — oversee the work, are told when it is missed</span></span>
            <div class="jo-picked" v-for="p in form.monitors" :key="p.id"><strong>{{p.name}}</strong><button type="button" class="btn ghost sm" @click="form.monitors=form.monitors.filter(x=>x.id!==p.id)">Remove</button></div>
            <div class="jo-pick"><input v-model="form.mq" @input="monSoon" placeholder="Add a monitor" autocomplete="off"><div class="jo-hits" v-if="monHits.length"><button type="button" v-for="p in monHits" :key="p.id" @click="form.monitors.push(p);form.mq='';monHits=[]">{{p.name}}</button></div></div></div>
          <div class="pills" v-if="modal==='new'" style="margin:8px 0"><button type="button" class="pill-btn" :class="{on:!form.repeat}" @click="form.repeat=''">One time</button><button type="button" class="pill-btn" :class="{on:!!form.repeat}" @click="form.repeat=form.repeat||'daily'">Repeats</button></div>
          <div class="form-grid">
            <label class="field" v-if="!form.repeat"><span>Due date</span><input type="date" v-model="form.due" :min="modal==='new'?tk.today:''" required></label>
            <template v-else>
              <label class="field"><span>Repeats</span><select v-model="form.repeat"><option v-for="(l,k) in tk.rules" :key="k" :value="k">{{l}}</option></select></label>
              <div class="field" v-if="form.repeat==='weekly'"><span>On</span><div class="tk-days"><label v-for="d in DOW" :key="d[0]" :class="{on:form.weekdays.includes(d[0])}"><input type="checkbox" :value="d[0]" v-model="form.weekdays" hidden>{{d[1]}}</label></div></div>
              <label class="field" v-if="form.repeat==='yearly'"><span>Month</span><select v-model.number="form.month"><option v-for="(m,i) in MON" :key="i" :value="i+1">{{m}}</option></select></label>
              <label class="field" v-if="form.repeat==='monthly'||form.repeat==='yearly'"><span>Day</span><input type="number" min="1" max="31" v-model.number="form.dayOfMonth"><span class="hint" v-if="form.dayOfMonth>28">Shorter months use their last day.</span></label>
              <label class="field"><span>Starting</span><input type="date" v-model="form.start" :min="tk.today"></label>
              <label class="field"><span>Until <span class="hint">optional</span></span><input type="date" v-model="form.end" :min="form.start||tk.today"></label>
            </template>
            <label class="field"><span>Time <span class="hint">optional</span></span><input type="time" v-model="form.dueTime"></label>
            <label class="field"><span>Priority</span><select v-model.number="form.priority"><option :value="1">High</option><option :value="2">Normal</option><option :value="3">Low</option></select></label>
          </div>
          <div class="field" v-if="modal==='new'"><span>Sub-tasks <span class="hint">optional — a checklist under the task{{form.repeat?'; repeats with every occurrence':''}}</span></span>
            <div class="tk-sub-edit" v-for="(x,i) in form.subtasks" :key="i">
              <input v-model="x.title" maxlength="300" :placeholder="'Sub-task '+(i+1)">
              <select v-model="x.assignee"><option value="">Anyone in charge</option><option v-for="p in form.people" :key="p.id" :value="p.id">{{p.name}}</option></select>
              <input type="date" v-model="x.due" v-if="!form.repeat" :min="tk.today" :max="form.due||''">
              <button type="button" class="btn icon ghost sm" @click="form.subtasks.splice(i,1)" aria-label="Remove sub-task"><og-icon name="close" class="sm"></og-icon></button></div>
            <button type="button" class="link small" @click="form.subtasks.push({title:'',assignee:'',due:''})">+ Add a sub-task</button></div>
          <label class="field"><span>Details <span class="hint">optional</span></span><textarea v-model="form.notes" rows="3" maxlength="4000"></textarea></label>
          <label class="field"><span>Link <span class="hint">optional — a shared document or folder; no uploads</span></span><input v-model="form.link" placeholder="https://…"></label>
          <p class="small muted" v-if="modal==='new'">If it is not done by the end of its due day it becomes <strong>missed</strong>, and you and the person's division head are alerted.</p>
        </template>
        <template v-if="modal==='people'">
          <p class="small muted">Everyone listed is in charge of “{{T&&T.title}}” and can mark it done. Removing someone keeps their sub-tasks.</p>
          <div class="jo-picked" v-for="p in form.people" :key="p.id"><strong>{{p.name}}</strong><button type="button" class="btn ghost sm" :disabled="form.people.length===1" @click="form.people=form.people.filter(x=>x.id!==p.id)">Remove</button></div>
          <div class="jo-pick"><input v-model="form.q" @input="peopleSoon" placeholder="Add a person" autocomplete="off">
            <div class="jo-hits" v-if="hits.length"><button type="button" v-for="p in hits" :key="p.id" @click="addPerson(p)"><strong>{{p.name}}</strong><span class="small faint"> · {{p.position}}</span></button></div></div>
        </template>
        <template v-if="modal==='division'">
          <label class="field"><span>Division name</span><input v-model="form.name" required></label>
          <label class="check" v-if="form.id"><input type="checkbox" v-model="form.active"> Active</label>
          <div class="field"><span>People <span class="hint">tick the head(s)</span></span>
            <div class="tk-member" v-for="m in form.members" :key="m.id"><span class="grow">{{m.name}}</span><label class="check small"><input type="checkbox" v-model="m.head"> Head</label><button type="button" class="btn ghost sm" @click="form.members=form.members.filter(x=>x.id!==m.id)">Remove</button></div>
            <div class="jo-pick"><input v-model="form.q" @input="peopleSoon" placeholder="Add a person" autocomplete="off">
              <div class="jo-hits" v-if="hits.length"><button type="button" v-for="p in hits" :key="p.id" @click="addMember(p)"><strong>{{p.name}}</strong><span class="small faint"> · {{p.position}}</span></button></div></div></div>
        </template>
        <div class="modal-foot" style="margin:6px -20px -16px">
          <button type="button" class="btn ghost" v-if="modal==='division'&&form.id" @click="deleteDivision" :disabled="busy">Remove division</button><span style="flex:1"></span>
          <button type="button" class="btn" @click="closeModal" :disabled="busy">Cancel</button><button class="btn primary" :disabled="busy">{{busy?'Saving…':modal==='new'?(form.people&&form.people.length>1&&form.eachOwn?'Assign '+form.people.length+' tasks':'Assign'):'Save'}}</button></div>
      </form>
    </div>
  </div>
</div>`;

const component = {
  props: {view:String, tk:Object, csrf:String},
  emits: ['toast', 'fail', 'counts', 'go'],
  template: TEMPLATE,
  data: () => ({ WHEN, DOW, MON, busy:false,
    list:{when:'today', q:'', division:'', rows:[], total:0, page:1, more:false, busy:false}, serial:0, timer:null,
    panel:{id:0, data:null, busy:false, text:''}, sub:{title:'', assignee:'', due:''}, monHits:[], monTimer:null, modal:'', form:{}, modalError:'', hits:[], hitTimer:null,
    comp:{from:'', to:'', division:'', data:null, busy:false}, set:{departments:'', divisions:[], del:[], delQ:'', delHits:[]} }),
  computed: {
    scope(){ return SCOPES[this.view] || ''; },
    T(){ return this.panel.data; },
    /* My tasks · To do: Overdue · Today · Upcoming (7 days) · Later — grouped by when they are due */
    groups(){ if (this.scope !== 'mine' || this.list.when !== 'open') return [{key:'all', name:'', rows:this.list.rows}];
      const today = this.tk.today, week = new Date(new Date(today + 'T00:00:00').getTime() + 7 * 864e5).toISOString().slice(0, 10);
      const g = [{key:'over', name:'Overdue', rows:[]}, {key:'today', name:'Today', rows:[]}, {key:'soon', name:'Upcoming', rows:[]}, {key:'later', name:'Later', rows:[]}];
      for (const t of this.list.rows) g[t.status === 'missed' || t.due < today ? 0 : t.due === today ? 1 : t.due <= week ? 2 : 3].rows.push(t);
      return g.filter(x => x.rows.length); },
    updBadge(){ return (this.tk.counts || {})[UPD_KEY[this.scope]] || 0; },
    emptyText(){ const w = this.list.when; return this.scope === 'mine' ? ({open:'Nothing to do. New tasks given to you appear here.', done:'Nothing completed yet.'})[w] : 'No tasks here.'; },
  },
  watch: { view:{ immediate:true, handler(v){ const take = k => { if (sessionStorage.getItem('og-new') === k) { sessionStorage.removeItem('og-new'); return true; } return false; };
    if (v === 'prj-mine' || v === 'prj-assigned') { if (take('task')) this.$nextTick(() => this.openNew()); }
    if (SCOPES[v]) { const ot = Number(sessionStorage.getItem('og-open-task') || 0); if (ot) { sessionStorage.removeItem('og-open-task'); this.$nextTick(() => this.openTask(ot)); } }
     if (this.scope) { this.list.when = WHEN[this.scope][0][0]; this.list.q = ''; this.list.division = ''; this.load(1); } if (v === 'prj-compliance') this.loadComp(); if (v === 'prj-settings') this.loadSettings(); } } },
  /* a deep link while this list is already open (app: sessionStorage og-open-task / og-open-anchor, then window event 'og-open-task') */
  mounted(){ this._openTask = () => { if (!this.scope) return; const ot = Number(sessionStorage.getItem('og-open-task') || 0); if (ot) { sessionStorage.removeItem('og-open-task'); this.openTask(ot); } }; window.addEventListener('og-open-task', this._openTask); },
  beforeUnmount(){ window.removeEventListener('og-open-task', this._openTask); },
  methods: {
    async call(action, {method='GET', params={}, body=null, quiet=false} = {}){
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      const res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, ...params} : {}), opts);
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG and try again.');
      const j = await res.json();
      if (!res.ok || !j.success) { const e = Error(j.error || j.message || 'Request failed.'); e.status = res.status; throw e; }
      if (j.message && !quiet) this.$emit('toast', j.message);
      return j.data;
    },
    badge(w){ const c = this.tk.counts || {}; if (w === 'waiting') return 0; if (this.scope === 'mine') return w === 'open' ? (c.today || 0) + (c.overdue || 0) : 0; if (this.scope === 'assigned') return w === 'overdue' ? c.assignedMissed || 0 : 0; if (this.scope === 'team') return w === 'overdue' ? c.teamMissed || 0 : 0; return 0; },
    tagCls(t){ return {open:'received', done:t.late ? 'returned' : 'completed', missed:'cancelled', cancelled:''}[t.status] || ''; },
    dueLabel(t){ if (t.status === 'done') return 'Done ' + this.shortUtc(t.completedAt); const d = t.due, today = this.tk.today;
      if (d === today) return 'Today' + (t.dueTime ? ' · ' + t.dueTime : ''); const x = new Date(d + 'T00:00:00'), y = new Date(today + 'T00:00:00'), n = Math.round((x - y) / 864e5);
      if (n === 1) return 'Tomorrow'; if (n === -1) return 'Yesterday'; return MON[x.getMonth()] + ' ' + x.getDate() + (x.getFullYear() !== y.getFullYear() ? ', ' + x.getFullYear() : ''); },
    longDate(d){ const x = new Date(d + 'T00:00:00'); return x.toLocaleDateString('en-PH', {weekday:'long', month:'long', day:'numeric', year:'numeric'}); },
    utc(v){ const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])) : null; },
    stampUtc(v){ const d = this.utc(v); if (!d) return '—'; const h = d.getHours(); return MON[d.getMonth()] + ' ' + d.getDate() + ' · ' + (h % 12 || 12) + ':' + pad(d.getMinutes()) + (h < 12 ? ' AM' : ' PM'); },
    shortUtc(v){ const d = this.utc(v); return d ? MON[d.getMonth()] + ' ' + d.getDate() : ''; },
    soon(){ clearTimeout(this.timer); this.timer = setTimeout(() => this.load(1), 300); },
    async load(page){
      const s = ++this.serial; this.list.busy = true;
      try { const d = await this.call('list', {params:{scope:this.scope, when:this.list.when, q:this.list.q, division:this.list.division, page}}); if (s !== this.serial) return; Object.assign(this.list, {rows:d.rows, total:d.total, page:d.page, more:d.more}); }
      catch (e) { if (s === this.serial) { this.list.rows = []; this.list.total = 0; this.$emit('fail', e); } } finally { if (s === this.serial) this.list.busy = false; }
    },
    async refreshCounts(){ try { this.$emit('counts', await this.call('counts')); } catch {} },
    async quickDone(t){ if (t.subTotal > t.subDone && !confirm((t.subTotal - t.subDone) + ' sub-task' + (t.subTotal - t.subDone === 1 ? ' is' : 's are') + ' not done yet. Mark the task done and tick them too?')) return; try { await this.call('done', {method:'POST', body:{id:t.id}}); this.load(this.list.page); this.refreshCounts(); } catch (e) { this.$emit('fail', e); } },
    async openTask(id){ if (this.panel.id === id) { this.panel = {id:0, data:null, busy:false, text:''}; await this.$nextTick(); } this.panel = {id, data:null, busy:false, text:''}; return;
      this.panel = {id, data:this.panel.id === id ? this.panel.data : null, busy:true, text:''}; document.body.style.overflow = 'hidden';
      try { const d = await this.call('task', {params:{id}}); if (this.panel.id === id) this.panel.data = d; } catch (e) { this.$emit('fail', e); this.closeTask(); } finally { this.panel.busy = false; } },
    closeTask(){ this.panel = {id:0, data:null, busy:false, text:''}; if (!this.modal) document.body.style.overflow = ''; },
    async act(action){ if (this.busy) return;
      if (action === 'done' && this.T) { const open = this.T.subtasks.filter(x => !x.done).length; if (open && !confirm(open + ' sub-task' + (open === 1 ? ' is' : 's are') + ' not done yet. Mark the task done and tick ' + (open === 1 ? 'it' : 'them') + ' too?')) return; }
      this.busy = true;
      try { this.panel.data = await this.call(action, {method:'POST', body:{id:this.panel.id}}); this.load(this.list.page); this.refreshCounts(); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async comment(){ const text = this.panel.text.trim(); if (!text || this.busy) return; this.busy = true;
      try { this.panel.data = await this.call('comment', {method:'POST', body:{id:this.panel.id, text}, quiet:true}); this.panel.text = ''; } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    openNew(){ this.hits = []; this.openModal('new', {title:'', people:[], q:'', repeat:'', due:this.tk.today, dueTime:'', priority:2, notes:'', link:'', weekdays:['1'], dayOfMonth:new Date().getDate(), month:new Date().getMonth() + 1, start:this.tk.today, end:'', mode:'shared', eachOwn:false, subtasks:[], monitors:[], mq:''}); },
    monSoon(){ clearTimeout(this.monTimer); const q = (this.form.mq || '').trim(); if (q.length < 2) { this.monHits = []; return; } this.monTimer = setTimeout(async () => { try { this.monHits = (await this.call('people', {params:{q}})).filter(p => !this.form.monitors.some(m => m.id === p.id)); } catch { this.monHits = []; } }, 250); },
    peopleLabel(t){ const n = t.people.map(p => p.name); return n.length <= 2 ? n.join(' & ') : n[0] + ' +' + (n.length - 1); },
    dueShort(d){ const x = new Date(d + 'T00:00:00'); return MON[x.getMonth()] + ' ' + x.getDate(); },
    editPeople(){ this.hits = []; this.openModal('people', {id:this.T.id, people:this.T.people.map(p => ({...p})), q:''}); },
    async addSub(){ if (this.busy) return; this.busy = true;
      try { this.panel.data = await this.call('subtask_add', {method:'POST', body:{id:this.panel.id, title:this.sub.title, assignee:this.sub.assignee, due:this.sub.due}, quiet:true}); this.sub = {title:'', assignee:'', due:''}; this.load(this.list.page); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async toggleSub(x, done){ this.busy = true; try { this.panel.data = await this.call('subtask_toggle', {method:'POST', body:{subtaskId:x.id, done}, quiet:true}); this.load(this.list.page); } catch (e) { this.$emit('fail', e); this.openTask(this.panel.id); } finally { this.busy = false; } },
    async deleteSub(x){ if (!confirm('Remove the sub-task “' + x.title + '”?')) return; this.busy = true; try { this.panel.data = await this.call('subtask_delete', {method:'POST', body:{subtaskId:x.id}}); this.load(this.list.page); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    editTask(){ const T = this.T; this.openModal('edit', {id:T.id, title:T.title, due:T.due, dueTime:T.dueTime, priority:T.priority, notes:T.notes, link:T.link, repeat:''}); },
    addMe(){ this.form.people.push({id:this.tk.me.hid, name:this.tk.me.name + ' (me)', position:'', canSignIn:true}); },
    addPerson(p){ if (!this.form.people.some(x => x.id === p.id)) this.form.people.push(p); this.form.q = ''; this.hits = []; },
    addMember(p){ if (!this.form.members.some(x => x.id === p.id)) this.form.members.push({id:p.id, name:p.name, head:false}); this.form.q = ''; this.hits = []; },
    peopleSoon(){ clearTimeout(this.hitTimer); const q = (this.form.q || '').trim(); if (q.length < 2) { this.hits = []; return; }
      this.hitTimer = setTimeout(async () => { try { this.hits = await this.call('people', {params:{q}}); } catch { this.hits = []; } }, 250); },
    openModal(kind, form){ this.modal = kind; this.form = form; this.modalError = ''; document.body.style.overflow = 'hidden'; },
    closeModal(){ if (this.busy) return; this.modal = ''; this.form = {}; this.hits = []; if (!this.panel.id) document.body.style.overflow = ''; },
    async submit(){
      if (this.busy) return; this.busy = true; this.modalError = ''; const f = this.form;
      try {
        if (this.modal === 'new') {
          await this.call('create', {method:'POST', body:{title:f.title, assignees:f.people.map(p => p.id), repeat:f.repeat, due:f.due, dueTime:f.dueTime, priority:f.priority, notes:f.notes, link:f.link,
            weekdays:f.weekdays, dayOfMonth:f.dayOfMonth, month:f.month, start:f.start, end:f.end, mode:f.eachOwn ? 'each' : 'shared', monitors:(f.monitors || []).map(p => p.id), subtasks:f.subtasks.filter(x => x.title.trim())}});
          this.modal = ''; this.load(1); this.refreshCounts();
        } else if (this.modal === 'edit') { this.panel.data = await this.call('update', {method:'POST', body:{...f}}); this.modal = ''; this.load(this.list.page); this.refreshCounts(); }
        else if (this.modal === 'people') { this.panel.data = await this.call('people_save', {method:'POST', body:{id:f.id, people:f.people.map(p => p.id)}}); this.modal = ''; this.load(this.list.page); }
        else if (this.modal === 'division') { this.set.divisions = await this.call('division_save', {method:'POST', body:{id:f.id, name:f.name, active:f.active, members:f.members}}); this.modal = ''; }
        if (!this.modal && !this.panel.id) document.body.style.overflow = '';
      } catch (e) { this.modalError = e.message; } finally { this.busy = false; }
    },
    async loadComp(){ this.comp.busy = true;
      try { const d = await this.call('compliance', {params:{from:this.comp.from, to:this.comp.to, division:this.comp.division}}); this.comp.data = d; this.comp.from = d.from; this.comp.to = d.to; }
      catch (e) { this.$emit('fail', e); } finally { this.comp.busy = false; } },
    async loadSettings(){ this.set.departments = this.tk.departments || ''; this.set.del = (this.tk.deletePeople || []).map(p => ({...p})); try { this.set.divisions = await this.call('divisions'); } catch (e) { this.$emit('fail', e); } },
    delSoon(){ clearTimeout(this.delTimer); const q = (this.set.delQ || '').trim(); if (q.length < 2) { this.set.delHits = []; return; }
      this.delTimer = setTimeout(async () => { try { this.set.delHits = (await this.call('people', {params:{q}})).filter(p => !this.set.del.some(x => x.id === p.id)); } catch { this.set.delHits = []; } }, 250); },
    async delSave(){ this.busy = true; try { this.set.del = await this.call('delete_people_save', {method:'POST', body:{people:this.set.del.map(p => p.id)}}); this.tk.deletePeople = this.set.del; this.$emit('toast', 'Saved — ' + (this.set.del.length ? this.set.del.map(p => p.name).join(', ') + ' can delete permanently.' : 'only Super Admins can delete permanently.')); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async saveSettings(){ this.busy = true; try { await this.call('settings_save', {method:'POST', body:{departments:this.set.departments}}); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    editDivision(d){ this.hits = []; this.openModal('division', d ? {id:d.id, name:d.name, active:d.active, members:d.members.map(m => ({...m})), q:''} : {id:0, name:'', active:true, members:[], q:''}); },
    async deleteDivision(){ if (!confirm('Remove this division? Its people stay in HRMIS; only the grouping is removed.')) return; this.busy = true;
      try { this.set.divisions = await this.call('division_delete', {method:'POST', body:{id:this.form.id}}); this.modal = ''; document.body.style.overflow = ''; } catch (e) { this.modalError = e.message; } finally { this.busy = false; } },
  },
};

/* =================================================================== Updates (v3.29): what other people did on my tasks */
const UPDATES = `
<div class="tk-upd">
  <div class="tk-upd-bar"><span class="small muted">{{intro}}</span><span style="flex:1"></span>
    <label class="check small"><input type="checkbox" v-model="onlyNew" @change="load(1)"> Only new</label>
    <button class="btn sm" :disabled="busy||!unseenHere" @click="markAll" data-tip="Mark every update in this list as seen">Mark all as seen</button></div>
  <div class="tk-upd-list">
    <button type="button" class="tk-upd-row" v-for="r in rows" :key="r.id" :class="{unseen:r.unseen}" @click="open(r)" :aria-label="(r.unseen?'New: ':'')+r.title">
      <span class="tk-upd-dot" :class="{on:r.unseen}" aria-hidden="true"></span>
      <span class="avatar sm" aria-hidden="true">{{ini(r.update&&r.update.who)}}</span>
      <span class="tk-upd-main"><span class="tk-upd-title">{{r.title}}<span class="tag warn tk-wait-chip" v-if="r.waiting">Waiting</span><span class="tag dot" :class="tagCls(r)">{{label(r)}}</span></span>
        <span class="tk-upd-what" v-if="r.update"><strong>{{r.update.who}}</strong> · {{kindLabel(r.update.kind)}}<template v-if="r.update.what"> — {{r.update.what}}</template></span></span>
      <span class="tk-upd-side"><span class="tk-upd-at">{{ago(r.update&&r.update.at)}}</span><span class="tk-red-badge" v-if="r.unseen&&r.newCount>1" :data-tip="r.newCount+' new updates'">{{r.newCount}}</span></span>
    </button>
  </div>
  <p class="empty" v-if="!busy&&!rows.length">{{onlyNew?'Nothing new. You are up to date.':'No updates from other people in the last 30 days.'}}</p>
  <p class="empty" v-if="busy&&!rows.length">Loading…</p>
  <div class="pager" v-if="more||page>1"><button class="btn sm" :disabled="page<=1" @click="load(page-1)">Previous</button><span class="small">Page {{page}}</span><button class="btn sm" :disabled="!more" @click="load(page+1)">Next</button></div>
</div>`;
const KIND = {comment:'commented', done:'marked it done', reopened:'reopened it', missed:'missed', cancelled:'cancelled it', waiting:'is waiting', resumed:'resumed it', created:'assigned it',
  subtask_added:'added a sub-task', subtask_done:'ticked a sub-task', subtask_undone:'unticked a sub-task', subtask_removed:'removed a sub-task', due_changed:'changed the due date', edited:'edited it',
  collaborators:'changed the collaborators', monitors:'changed the monitors', reassigned:'changed who is responsible', moved:'moved it', recurring_stopped:'stopped the repeat'};
const updates = {
  props: {scope:String, csrf:String, today:String, counts:Object},
  emits: ['open', 'counts', 'fail'],
  template: UPDATES,
  data: () => ({ rows:[], page:1, more:false, busy:false, onlyNew:false, serial:0 }),
  computed: {
    intro(){ return {mine:'What others did on the tasks you work on', assigned:'What your people did on the tasks you gave', monitoring:'What happened on the tasks you oversee', team:'What happened on your division’s tasks', any:'Everything new on your tasks'}[this.scope] || ''; },
    unseenHere(){ return this.rows.some(r => r.unseen) || ((this.counts || {})[UPD_KEY[this.scope]] || 0) > 0; },
  },
  watch: { scope:{ immediate:true, handler(){ this.load(1); } }, counts(c, o){ if (c && o && (c[UPD_KEY[this.scope]] || 0) > (o[UPD_KEY[this.scope]] || 0)) this.load(this.page); } },
  methods: {
    ini(n){ return String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
    kindLabel(k){ return KIND[k] || (String(k || '').startsWith('field_') ? 'changed it' : 'updated it'); },
    tagCls(t){ return {open:'received', done:t.late ? 'returned' : 'completed', missed:'cancelled', cancelled:''}[t.status] || ''; },
    label(t){ return t.status === 'done' ? (t.late ? 'Done late' : 'Done') : ({open:'To do', missed:'Missed', cancelled:'Cancelled'})[t.status] || t.status; },
    ago(v){ const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return ''; const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])), s = (Date.now() - d) / 1000;
      if (s < 60) return 'just now'; if (s < 3600) return Math.floor(s / 60) + ' min ago'; if (s < 86400) return Math.floor(s / 3600) + ' h ago'; if (s < 7 * 86400) return Math.floor(s / 86400) + ' d ago';
      return MON[d.getMonth()] + ' ' + d.getDate(); },
    async call(action, {method = 'GET', params = {}, body = null} = {}){
      const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      const res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, ...params} : {}), opts);
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG and try again.');
      const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.error || j.message || 'Request failed.'); e.status = res.status; throw e; } return j.data; },
    async load(page){ const s = ++this.serial; this.busy = true;
      try { const d = await this.call('updates', {params:{scope:this.scope, page, unseen:this.onlyNew ? 1 : ''}}); if (s !== this.serial) return;
        this.rows = d.rows; this.page = d.page; this.more = d.more; if (d.counts) this.$emit('counts', {...(this.counts || {}), ...d.counts}); }
      catch (e) { if (s === this.serial) this.$emit('fail', e); } finally { if (s === this.serial) this.busy = false; } },
    open(r){ try { if (r.update && r.update.anchor) sessionStorage.setItem('og-open-anchor', r.update.anchor); } catch {} r.unseen = false; this.$emit('open', r.id); },
    async markAll(){ this.busy = true; try { const c = await this.call('seen', {method:'POST', body:{scope:this.scope}}); this.$emit('counts', c); this.rows.forEach(r => { r.unseen = false; }); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-tasks', component); app.component('og-task-updates', updates); });
})();
