'use strict';
/*
 * PGR-WORKSPACE v4.0.6 — Leave Request and Travel Request (views 'leave' and 'travel', component <og-workflow kind="leave|travel">)
 * and Administration → Leave & Travel approvers (view 'wf-admin', component <og-wf-admin>).
 * Servers: leave/api.php · travel/api.php (one shared handler, app/wf_api.php) · workflow_admin.php. The screens only SHOW what the server
 * says the person may do (detail.can); every action is checked again on the server. Nothing here prints by itself: the print buttons open
 * leave/print.php or travel/print.php in a new tab, where the person chooses Print or Save as PDF.
 * Signatures: an uploaded signature is an IMAGE printed on the form. It is never described as a digital (P12) signature.
 */
/* v4.14.0 - Travel "Someone else" (one employee of any office travels; the request goes to that office's Department Head and shows in that
 * employee's list); one approval covers the next steps the same person holds (merge_next); Administration lists one row per office with
 * Leave and Travel ticks and the office's approvers (office_save / office_remove). */
(() => {
const API = {leave:'leave/api.php', travel:'travel/api.php'};
const ADMIN = 'workflow_admin.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const TAG = {draft:'received', submitted:'for_approval', pending_approval:'for_approval', approved:'completed', returned:'returned', declined:'declined', cancelled:'cancelled', cancel_pending:'warn'};
const CHAIN = {leave:['hr', 'head', 'governor'], travel:['head', 'pbo', 'governor']};
const GROUPS = [['all', 'All'], ['draft', 'Drafts'], ['active', 'In progress'], ['returned', 'Returned'], ['approved', 'Approved'], ['closed', 'Closed']];
const DETAIL_LABEL = {within_philippines:'Within the Philippines', abroad:'Abroad', in_hospital:'In hospital', outpatient:'Out-patient', masters:'Completion of Master’s degree', bar_board:'BAR / Board examination review', monetization:'Monetization of leave credits', terminal:'Terminal leave'};
const DECISION = {
  leave:{
    certify:{label:'Certify credits and forward', help:'Check the balance, set how the days are charged, and send the request to the Department Head.', cls:'primary'},
    approve:{label:'Approve', cls:'primary'}, decline:{label:'Disapprove', cls:'danger'}, return:{label:'Return for correction', cls:''},
    back_to_hr:{label:'Send back to HR to certify again', cls:''},
  },
  travel:{approve:{label:'Approve', cls:'primary'}, decline:{label:'Disapprove', cls:'danger'}, return:{label:'Return for correction', cls:''}, insufficient:{label:'Insufficient funds', cls:'danger'}},
};
// v4.1.0 leave credits: the yearly types (days a year), CSC MC 14 s.1999 Table III (earned with half days without pay) and Table IV (minutes as days), the leave-card events
const YEARLY_DAYS = {'Mandatory/Forced Leave':'5.000', 'Special Privilege Leave':'3.000', 'Wellness Leave':'5.000', 'Solo Parent Leave':'7.000'};
const YEARLY_TYPES = Object.keys(YEARLY_DAYS);
const CSC_LWOP = [1250, 1229, 1208, 1188, 1167, 1146, 1125, 1104, 1083, 1063, 1042, 1021, 1000, 979, 958, 938, 917, 896, 875, 854, 833, 813, 792, 771, 750, 729, 708, 687, 667, 646, 625,
  604, 583, 562, 542, 521, 500, 479, 458, 437, 417, 396, 375, 354, 333, 312, 292, 271, 250, 229, 208, 187, 167, 146, 125, 104, 83, 62, 42, 21, 0];
const CSC_MIN = [0, 2, 4, 6, 8, 10, 12, 15, 17, 19, 21, 23, 25, 27, 29, 31, 33, 35, 37, 40, 42, 44, 46, 48, 50, 52, 54, 56, 58, 60, 62,
  65, 67, 69, 71, 73, 75, 77, 79, 81, 83, 85, 87, 90, 92, 94, 96, 98, 100, 102, 104, 106, 108, 110, 112, 115, 117, 119, 121, 123, 125];
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const monthLabel = m => { const x = String(m || '').match(/^(\d{4})-(\d{2})$/); return x ? MONTHS[+x[2] - 1] + ' ' + x[1] : ''; };
const daysAhead = (from, today) => Math.round((new Date(from + 'T00:00:00') - new Date(today + 'T00:00:00')) / 86400000);
const CANCEL_DECISION = {approve_cancel:{label:'Approve the cancellation', cls:'primary'}, decline_cancel:{label:'Keep the approval', cls:''}};
const REMOVAL_DECISION = {approve_cancel:{label:'Approve removal', cls:'primary'}, decline_cancel:{label:'Decline removal', cls:''}};   // v4.3.0
const pad = n => String(n).padStart(2, '0');
const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : ([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16)));
const units = v => { const n = Math.round(parseFloat(String(v === '' || v == null ? 0 : v).replace(/,/g, '')) * 1000); return Number.isFinite(n) ? n : 0; };
const dec3 = n => (n / 1000).toFixed(3);
const num = v => { const t = String(v == null ? '' : v); return t === '' ? '' : (/\./.test(t) ? t.replace(/0+$/, '').replace(/\.$/, '') : t); };
/** v4.1.1 — the Travel Order's date range and purpose phrase, written the way the server prints them (app/wf_to_doc.php). */
const toDates = (a, b) => {
  const x = String(a || '').match(/^(\d{4})-(\d{2})-(\d{2})$/), y = String(b || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (!x || !y) return '';
  const M = i => MONTHS[+i - 1], d1 = +x[3], d2 = +y[3];
  if (a === b) return M(x[2]) + ' ' + d1 + ', ' + x[1];
  if (x[1] === y[1] && x[2] === y[2]) return M(x[2]) + ' ' + d1 + '-' + d2 + ', ' + x[1];
  if (x[1] === y[1]) return M(x[2]) + ' ' + d1 + ' to ' + M(y[2]) + ' ' + d2 + ', ' + x[1];
  return M(x[2]) + ' ' + d1 + ', ' + x[1] + ' to ' + M(y[2]) + ' ' + d2 + ', ' + y[1];
};
const toPurpose = v => {
  let p = String(v || '').replace(/\s+/g, ' ').trim().replace(/^to\s+/i, '').replace(/[\s.;,]+$/, '');
  if (!p) return '';
  const w = p.split(' ')[0];
  return (w.length >= 2 && w === w.toUpperCase() && /[A-Z]/.test(w)) ? p : p.charAt(0).toLowerCase() + p.slice(1);
};
const date = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : ''; };
const range = (a, b) => !a ? '' : (a === b || !b ? date(a) : date(a) + ' – ' + date(b));
const when = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return ''; const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]));
  return d.toLocaleString('en-PH', {timeZone:'Asia/Manila', month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit'}); };
const money = v => Number(v || 0).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
const weekdays = (a, b) => { if (!a || !b || b < a) return 0; let n = 0; for (let d = new Date(a + 'T00:00:00'), e = new Date(b + 'T00:00:00'); d <= e; d.setDate(d.getDate() + 1)) { const w = d.getDay(); if (w !== 0 && w !== 6) n++; } return n; };

async function http(url, csrf, {method = 'GET', params = {}, body = null, raw = null} = {}) {
  const headers = {Accept:'application/json', 'X-CSRF-Token':csrf};
  const opts = {method, credentials:'same-origin', cache:'no-store', headers};
  if (raw !== null) { headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
  else if (method !== 'GET') { headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({csrf, ...body, action:params.action}); }
  const res = await fetch(url + '?' + new URLSearchParams(method === 'GET' || raw !== null ? params : {action:params.action}), opts);
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Object.assign(Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.'), {status:res.status});
  const j = await res.json();
  if (!res.ok || !j.success) throw Object.assign(Error(j.message || j.error || 'Request failed.'), {status:res.status});
  return j;
}

const TEMPLATE = `
<div class="wf" :class="'wf-'+kind">
  <!-- ======================================================= LIST / DASHBOARD -->
  <section v-if="screen==='home'">
    <div class="page-head"><div><div class="page-icon"><og-icon :name="creditsOnly?'wallet':(kind==='leave'?'calendar':'send')"></og-icon></div>
      <h1>{{creditsOnly?'Leave Credits':mode==='approve'?(kind==='leave'?'Leave requests to decide':'Travel requests to decide'):(kind==='leave'?'Leave Request':'Travel Request')}}</h1>
      <p v-if="creditsOnly">Every employee's leave balance and leave card. Each month's credits (+1.25 Vacation and +1.25 Sick Leave) and the yearly credits are added automatically. HR enters opening balances and corrections here; every change needs a reason and is kept on the leave card.</p>
      <p v-else-if="kind==='leave'">File an application for leave and follow it through <strong>HR Manager → Department Head → Governor</strong>. The approved form can be printed from here.</p>
      <p v-else>Request authority to travel and follow it through <strong>Department Head → Budget Officer → Governor</strong>. The Travel Order can be printed once the Governor approves.</p></div>
      <div class="page-actions"><a class="btn" v-if="init&&init.can_administer" href="#wf-admin" @click.prevent="$emit('go','wf-admin')"><og-icon name="shield" class="sm"></og-icon>Approver assignments</a>
        <button class="btn primary" v-if="mode!=='approve'" @click="newForm" :disabled="!init"><og-icon name="plus" class="sm"></og-icon>New {{kind}} request</button></div></div>
    <p class="wf-seq small muted" v-if="!creditsOnly"><strong>Approval sequence:</strong> {{sequence}}</p>
    <div class="callout warn" v-if="creditsOnly&&init&&!init.can_manage_credits"><og-icon name="alert"></og-icon><div>Only the HR Manager or HR staff assigned in Administration can use Leave Credits.</div></div>
    <div class="callout warn" v-if="problem"><og-icon name="alert"></og-icon><div>{{problem}}</div></div>
    <p class="small muted" v-if="mode!=='approve'&&isApprover&&init.approver.waiting">{{init.approver.waiting}} {{kind}} {{init.approver.waiting===1?'request is':'requests are'}} waiting for your decision in <a href="#wf-approvals" class="link" @click.prevent="$emit('go','wf-approvals')">Approvals</a>.</p>
    <div class="db-bar"><div class="db-tabs" role="tablist">
      <button class="db-tab" role="tab" v-if="mode!=='approve'" :aria-selected="tab==='mine'" :class="{on:tab==='mine'}" @click="setTab('mine')">My requests</button>
      <button class="db-tab" role="tab" v-if="mode==='approve'&&isApprover&&!creditsOnly" :aria-selected="tab==='queue'" :class="{on:tab==='queue'}" @click="setTab('queue')">To decide<span class="count-badge" v-if="init&&init.approver.waiting">{{init.approver.waiting}}</span></button>
      <button class="db-tab" role="tab" v-if="creditsOnly&&init&&init.can_manage_credits" :aria-selected="tab==='balances'" :class="{on:tab==='balances'}" @click="setTab('balances')">Balances</button>
      <button class="db-tab" role="tab" v-if="creditsOnly&&init&&init.can_manage_credits" :aria-selected="tab==='nobal'" :class="{on:tab==='nobal'}" @click="setTab('nobal')">No balance yet<span class="count-badge" v-if="nob.total">{{nob.total}}</span></button>
      <button class="db-tab" role="tab" v-if="mode!=='approve'" :aria-selected="tab==='signature'" :class="{on:tab==='signature'}" @click="setTab('signature')">My eSignature</button></div></div>

    <!-- my requests -->
    <template v-if="tab==='mine'">
      <section class="wf-credits" v-if="kind==='leave'&&init&&init.my_credits" aria-labelledby="wf-cr-h">
        <div class="wf-cr-head"><h2 id="wf-cr-h">My leave credits</h2>
          <p class="small muted" v-if="!init.credits">HR has not entered your leave balance yet. Each leave type’s rule is shown below.</p>
          <p class="small muted" v-else>Choose a leave type to see its leave card: every credit and every day used.</p></div>
        <div class="wf-cr-earned">
          <button type="button" class="wf-cr-big" v-for="c in credEarned" :key="c.type" @click="openCard(c.type)" :title="c.rule">
            <span class="wf-cr-name">{{c.type}}</span>
            <span class="wf-cr-fig"><b>{{c.available===null?'—':num(c.available)}}</b><span> days</span></span>
            <span class="small muted">{{c.earned_through?'Earned through '+monthLabel(c.earned_through):'Earns 1.25 days a month'}}</span></button>
        </div>
        <div class="wf-cr-subhead"><h3>This year ({{credYear}})</h3><span class="small muted">Unused days lapse on 31 December.</span></div>
        <div class="wf-cr-year">
          <button type="button" class="wf-cr-pool" v-for="c in credYearly" :key="c.type" @click="openCard(c.type)" :title="c.rule">
            <span class="wf-cr-name">{{c.type}}</span>
            <template v-if="c.available!==null"><span class="wf-pips" aria-hidden="true"><i v-for="(p,i) in pips(c)" :key="i" :class="p"></i></span>
              <span class="small"><b>{{num(c.available)}}</b> of {{num(c.total)}} days left</span></template>
            <span class="small muted" v-else>{{c.eligible?'Shown once HR enters your balance':'For solo parents with an updated Solo Parent ID'}}</span></button>
        </div>
        <details class="wf-cr-more" :open="credEvents.some(c=>c.available!==null)"><summary class="wf-cr-subhead"><h3>Other leave types, granted by HR when you need them</h3><span class="small muted">{{credEvents.length}} types, such as maternity, paternity and study leave. File the leave with its proof; HR grants the days.</span></summary>
        <ul class="wf-cr-events">
          <li v-for="c in credEvents" :key="c.type"><button type="button" @click="openCard(c.type)">
            <span class="wf-cr-name">{{c.type}}</span><span class="small muted">{{c.rule}}</span>
            <span class="wf-cr-grant small" v-if="c.available!==null"><b>{{num(c.available)}}</b> days granted</span></button></li>
        </ul></details>
      </section>
      <div class="wf-sum" role="group" aria-label="My requests by status">
        <button v-for="g in GROUPS" :key="g[0]" class="wf-sum-i" :class="{on:list.group===g[0]}" @click="list.group=g[0];loadList(1)"><b>{{counts[g[0]]||0}}</b><span>{{g[1]}}</span></button>
      </div>
      <div class="db-tools wf-tools"><input type="search" v-model="list.q" @input="soon" placeholder="Search my requests…" aria-label="Search my requests"></div>
      <div class="db-count">{{list.busy?'Loading…':list.total+' request'+(list.total===1?'':'s')}}</div>
      <div class="wf-list">
        <button class="wf-row" v-for="r in list.rows" :key="r.id" @click="open(r.id)">
          <span class="wf-row-main"><span class="wf-row-top"><b>{{r.ref}}</b><span class="tag dot" :class="tagOf(r.status)">{{r.status_label}}</span><span class="tag warn" v-if="r.legacy">Old portal</span><span class="tag" v-if="r.travellers>1">Group · {{r.travellers}} travellers</span><span class="tag received" v-if="r.mine===false">You travel</span></span>
            <span class="wf-row-sum">{{r.summary}}</span>
            <span class="small faint">{{range(r.date_from,r.date_to)}}<template v-if="r.waiting_for"> · Waiting for {{r.waiting_for}}</template></span>
            <span class="wf-note" v-if="r.note"><b>{{r.note.by}}<template v-if="r.note.designation">, {{r.note.designation}}</template>:</b> {{r.note.remarks}}</span></span>
          <span class="small faint wf-row-when">{{when(r.updated_at)}}</span><og-icon name="right" class="sm faint"></og-icon></button>
      </div>
      <p class="empty" v-if="!list.busy&&!list.rows.length">{{list.group==='all'&&!list.q?'You have no '+kind+' requests yet. Choose “New '+kind+' request” to file one.':'Nothing matches.'}}</p>
      <div class="pager" v-if="list.total>list.page_size"><button class="btn sm" :disabled="list.page<=1" @click="loadList(list.page-1)">Previous</button><span class="small">Page {{list.page}} of {{Math.ceil(list.total/list.page_size)}}</span><button class="btn sm" :disabled="list.page*list.page_size>=list.total" @click="loadList(list.page+1)">Next</button></div>
    </template>

    <!-- the approver's queue -->
    <template v-if="tab==='queue'">
      <p class="small muted wf-lead">Requests waiting for <em>your</em> decision now, oldest first. A request appears here only while it is at your step.</p>
      <div class="wf-list">
        <template v-for="blk in queueBlocks" :key="blk.type==='trip'?'t:'+blk.key:'r:'+blk.row.id">
          <section class="wf-trip" v-if="blk.type==='trip'" :aria-label="'Same trip: '+blk.label">
            <div class="wf-trip-head"><div class="wf-trip-title"><b>{{blk.label}}</b><span class="small muted"> — {{blk.rows.length}} requests, {{blk.travellers}} travellers</span>
                <span class="small faint wf-trip-hint">Tick the requests that go together, the main one first: its purpose is printed on the Travel Order.</span></div>
              <button type="button" class="btn sm primary" :disabled="tickedIn(blk).length<2" @click="openTogether(blk)">Approve together</button></div>
            <div class="wf-trip-row" v-for="r in blk.rows" :key="r.id">
              <label class="wf-trip-tick"><input type="checkbox" :checked="tickedIn(blk).includes(r.id)" @change="toggleTick(blk, r.id)" :aria-label="'Approve '+r.ref+' together'"><span class="wf-trip-main" v-if="tickedIn(blk)[0]===r.id">main</span></label>
              <button class="wf-row" @click="open(r.id)">
                <span class="wf-row-main"><span class="wf-row-top"><b>{{r.ref}}</b><span class="tag for_approval">{{r.step}}</span><span class="tag" v-if="r.travellers>1">{{r.travellers}} travellers</span></span>
                  <span class="wf-row-sum">{{r.applicant}}<template v-if="r.filed_by"> (filed by {{r.filed_by}})</template> · {{r.summary}}</span><span class="small faint">{{r.office}} · {{range(r.date_from,r.date_to)}}</span></span>
                <span class="small faint wf-row-when">since {{when(r.since)}}</span><og-icon name="right" class="sm faint"></og-icon></button></div>
          </section>
          <button class="wf-row" v-else @click="open(blk.row.id)">
            <span class="wf-row-main"><span class="wf-row-top"><b>{{blk.row.ref}}</b><span class="tag for_approval">{{blk.row.step}}</span><span class="tag" v-if="blk.row.travellers>1">{{blk.row.travellers}} travellers</span></span>
              <span class="wf-row-sum">{{blk.row.applicant}}<template v-if="blk.row.filed_by"> (filed by {{blk.row.filed_by}})</template> · {{blk.row.summary}}</span><span class="small faint">{{blk.row.office}} · {{range(blk.row.date_from,blk.row.date_to)}}</span></span>
            <span class="small faint wf-row-when">since {{when(blk.row.since)}}</span><og-icon name="right" class="sm faint"></og-icon></button>
        </template>
      </div>
      <p class="empty" v-if="!queue.busy&&!queue.rows.length">Nothing is waiting for your decision.</p>
    </template>

    <!-- leave balances (HR Manager / HR staff) -->
    <template v-if="tab==='balances'">
      <p class="small muted wf-lead" v-if="posting&&posting.automatic&&!posting.due">Monthly credits are added automatically. Every balance with an earned-through month is up to date through <b>{{monthLabel(posting.last_month)}}</b>; the next month is added on its first day.</p>
      <div class="callout wf-post-banner" v-if="posting&&posting.due"><og-icon name="calendar"></og-icon><div>
        <span v-if="posting.partial">Posting {{posting.due_label}} credits stopped after {{posting.partial.posted}} of {{posting.partial.total}} employees.</span>
        <span v-else><b>{{posting.due_label}}</b> credits are not posted yet: +1.25 Vacation and +1.25 Sick Leave for each employee.</span>
        <button type="button" class="btn sm primary" @click="openPosting">{{posting.partial?'Continue posting':'Post '+posting.due_label}}</button></div></div>
      <div class="callout warn" v-if="posting&&posting.missing"><og-icon name="alert"></og-icon><div><b>{{posting.missing}} balance{{posting.missing===1?' has':'s have'}} no “Earnings included up to” month yet</b>, so {{posting.missing===1?'it is':'they are'}} not posted monthly. Choose Edit on each row marked “Not set” and enter the last month already included in the figures.</div></div>
      <div class="callout" v-if="posting&&posting.year&&posting.year.first"><og-icon name="alert"></og-icon><div>The {{posting.year.year}} yearly credits (Forced 5, Special Privilege 3, Wellness 5, and Solo Parent 7 for those marked) were posted at full value when this update was installed. Correct anyone who already used some of them this year: choose Edit, change the figure and give the reason.</div></div>
      <p class="small muted wf-lead" v-if="posting&&posting.year&&!posting.year.done">Yearly credits for {{posting.year.year}} (Forced, Special Privilege, Wellness, Solo Parent): {{posting.year.remaining}} balance{{posting.year.remaining===1?'':'s'}} still to post. They are added automatically within a few minutes.
        <button type="button" class="link small" @click="finishYear" :disabled="yearBusy">{{yearBusy?'Posting…':'Post them now'}}</button></p>
      <div class="callout warn" v-if="bal.waiting.length"><og-icon name="alert"></og-icon><div><b>{{bal.waiting.length}} request{{bal.waiting.length===1?'':'s'}} waiting for HR have no balance on file:</b>
        <span v-for="w in bal.waiting" :key="w.request_id"> <a href="#" @click.prevent="open(w.request_id)">{{w.name}}</a><button type="button" class="link small" @click="editBalance({employee_id:w.employee_id,name:w.name})"> (enter balance)</button>;</span></div></div>
      <div class="db-tools wf-tools"><input type="search" v-model="bal.q" @input="balSoon" placeholder="Search by name or office…" aria-label="Search balances"><button class="btn sm primary" @click="editBalance(null)"><og-icon name="plus" class="sm"></og-icon>Add or update a balance</button></div>
      <p class="small muted wf-lead">A missing balance is never treated as zero: HR must enter it before a request can be certified. Every change needs a reason and is kept with its before-and-after values.</p>
      <div class="table-wrap"><table class="db wf-bal"><thead><tr><th>Employee</th><th>Office</th><th class="right">Vacation</th><th class="right">Sick</th><th class="right" title="Mandatory/Forced Leave, this year">Forced</th><th class="right" title="Special Privilege Leave, this year">SPL</th><th class="right" title="Wellness Leave, this year">Wellness</th><th class="right" title="Solo Parent Leave, this year">Solo Parent</th><th>Earned through</th><th></th></tr></thead>
        <tbody><tr v-for="r in bal.rows" :key="r.employee_id" class="static"><td>{{r.name}}</td><td>{{r.office}}</td><td class="right num">{{num(r.vacation)}}</td><td class="right num">{{num(r.sick)}}</td>
          <td class="right num" v-for="k in ['fl','spl','wl','solo']" :key="k">{{r[k]===null?'—':num(r[k])}}</td><td>{{r.earned_through?monthLabel(r.earned_through):'Not set'}}</td>
          <td class="right nowrap"><button class="btn sm ghost" @click="openCard('Vacation Leave', r.employee_id, r.name)">Leave card</button> <button class="btn sm" @click="editBalance(r)">Edit</button></td></tr></tbody></table></div>
      <p class="small faint" v-if="bal.rows.length">A dash means this year’s credit is not posted yet for that employee.</p>
      <p class="empty" v-if="!bal.busy&&!bal.rows.length">No balances on file{{bal.q?' for this search':''}}.</p>
    </template>
    <template v-if="tab==='nobal'">
      <div class="db-tools wf-tools"><input type="search" v-model="nob.q" @input="nobSoon" placeholder="Search by name or office" aria-label="Search employees without a balance"></div>
      <p class="small muted wf-lead">Active employees with no leave balance on file. Nothing is added to them each month until HR enters their opening balance and the month it is earned through.</p>
      <div class="table-wrap"><table class="db"><thead><tr><th>Employee</th><th>Office</th><th>Position</th><th></th></tr></thead>
        <tbody><tr v-for="r in nob.rows" :key="r.employee_id" class="static"><td>{{r.name}}</td><td>{{r.office}}</td><td>{{r.position}}</td>
          <td class="right"><button class="btn sm primary" @click="editBalance({employee_id:r.employee_id,name:r.name})">Add balance</button></td></tr></tbody></table></div>
      <div class="db-tools" v-if="nob.total>nob.page_size"><button class="btn sm" :disabled="nob.page<=1||nob.busy" @click="loadNoBal(nob.page-1)">Previous</button>
        <span class="small muted">Page {{nob.page}} of {{Math.ceil(nob.total/nob.page_size)}}</span>
        <button class="btn sm" :disabled="nob.page*nob.page_size>=nob.total||nob.busy" @click="loadNoBal(nob.page+1)">Next</button></div>
      <p class="empty" v-if="!nob.busy&&!nob.rows.length">{{nob.q?'Nobody found for this search.':'Every active employee has a balance on file.'}}</p>
    </template>

    <!-- my eSignature -->
    <template v-if="tab==='signature'&&init">
      <div class="wf-card wf-sig">
        <h2>My eSignature image</h2>
        <p class="small muted">An image of your signature that can be printed on the forms you sign as an approver or applicant. <strong>It is an image only — not a digital (P12) signature</strong> — and it does not make a document digitally signed. If you do not use one, leave the space and sign by hand on the printed form.</p>
        <div class="wf-sig-now" v-if="init.signature.has"><img :src="kind+'/file.php?id='+init.signature.id+'&v='+sigStamp" alt="Your current signature image"><div class="small faint">{{init.signature.file_name}} · added {{when(init.signature.at)}}</div></div>
        <p class="small faint" v-else>You have not added a signature image.</p>
        <div class="wf-sig-actions"><label class="btn"><og-icon name="upload" class="sm"></og-icon>{{init.signature.has?'Replace image':'Add image'}}<input type="file" accept="image/png,image/jpeg" hidden @change="pickSignature"></label>
          <button class="btn" v-if="init.signature.has" @click="removeSignature" :disabled="busy">Remove</button><span class="small faint">PNG or JPEG, up to {{Math.round(init.limits.signature_bytes/1048576)}} MB. A transparent PNG of your signature on white looks best.</span></div>
        <div class="callout warn" v-if="sigError"><og-icon name="alert"></og-icon><div>{{sigError}}</div></div>
      </div>
    </template>
  </section>

  <!-- ======================================================= DETAIL -->
  <section v-else-if="screen==='detail'">
    <div class="wf-back"><button class="btn ghost sm" @click="closeDetail"><og-icon name="left" class="sm"></og-icon>{{kind==='leave'?'Leave Request':'Travel Request'}}</button></div>
    <p class="empty" v-if="!d&&!detailError">Loading…</p>
    <div class="callout warn" v-if="detailError"><og-icon name="alert"></og-icon><div>{{detailError}}</div></div>
    <template v-if="d">
      <div class="page-head wf-dhead"><div><h1>{{d.ref}} <span class="tag dot" :class="tagOf(d.status)">{{d.status_label}}</span></h1>
        <p><template v-if="(!d.mine||d.filed_by)&&d.owner"><b>{{d.owner.name}}</b> · {{d.owner.position}}<template v-if="d.owner.department"> · {{d.owner.department}}</template> · </template><template v-if="d.filed_by">Filed by <b>{{d.filed_by.name}}</b> - </template>{{summary}}<template v-if="d.waiting_for"> · Waiting for <b>{{d.waiting_for}}</b></template></p>
        <p class="small faint">Version of the request: revision {{d.revision}}<template v-if="d.submitted_at"> · submitted {{when(d.submitted_at)}}</template></p></div>
        <div class="page-actions wf-actions">
          <button class="btn primary" v-if="d.can.edit" @click="editForm"><og-icon name="edit" class="sm"></og-icon>{{d.status==='returned'?'Correct and resubmit':'Edit'}}</button>
          <button class="btn primary" v-if="d.can.submit&&d.status==='draft'" @click="submitDraft" :disabled="busy">Submit</button>
          <button class="btn" v-if="d.can.recall" @click="ask('recall')">Withdraw to edit</button>
          <button class="btn" v-if="d.can.cancel" @click="ask('cancel')">{{d.status==='approved'?'Request cancellation':'Cancel request'}}</button>
          <button class="btn" v-if="d.can.withdraw_cancel" @click="ask('withdraw_cancel')">Withdraw cancellation request</button>
          <template v-for="x in d.can.decisions" :key="x"><button class="btn" :class="decisionOf(x).cls" @click="openDecision(x)">{{decisionOf(x).label}}</button></template>
          <a class="btn" :class="{primary:d.can.print_final&&kind==='leave'}" :href="printUrl('request')" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>{{kind==='leave'?(d.can.print_final?'Print approved form':'Preview form'):(d.status==='approved'?'Travel Request form':'Preview form')}}</a>
          <template v-if="kind==='travel'&&itHas"><button type="button" class="btn" v-if="itCanSign" @click="itSignOpen"><og-icon name="printer" class="sm"></og-icon>Itinerary of Travel</button>
          <a class="btn" v-else :href="printUrl('itinerary')" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>Itinerary of Travel</a></template>
          <a class="btn primary" v-if="kind==='travel'&&d.order&&d.order.status==='issued'" :href="printUrl('order')" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>{{d.order.printed_no?'Print / Download Travel Order':'Print Travel Order'}}</a>
        </div></div>
      <div class="callout warn" v-for="(why,k) in (d.can.blocked||{})" :key="k"><og-icon name="alert"></og-icon><div>{{why}}</div></div>
      <div class="callout warn" v-if="(d.can.route_problems||[]).length&&(d.can.submit||d.can.edit)"><og-icon name="alert"></og-icon><div><b>This request cannot be submitted yet.</b> <span v-for="p in d.can.route_problems" :key="p">{{p}} </span></div></div>
      <div class="callout warn" v-if="d.legacy"><og-icon name="alert"></og-icon><div>This request was filed in the old portal and has not been approved by the new sequence. {{d.mine?'Withdraw it and file it again here.':'It cannot be decided here.'}}</div></div>
      <ol class="wf-steps" :aria-label="'Approval steps'">
        <li class="done"><span class="wf-dot"></span><b>Applicant</b><small>{{d.status==='draft'?'Not submitted':'Submitted'}}</small></li>
        <li v-for="s in steps" :key="s.key" :class="s.state"><span class="wf-dot"></span><b>{{s.label}}</b><small>{{s.text}}</small></li>
      </ol>
      <div class="wf-cq"><!-- v4.9.11: Request details in columns, the itinerary full width (workflow.css) -->
      <div class="wf-grid" :class="{'wf-grid-itin':kind==='travel'&&itHas}">
        <div class="wf-card"><h2>Request</h2>
          <dl class="wf-kv wf-kv-req"><div class="wf-kv-i" v-for="r in rows" :key="r[0]"><dt>{{r[0]}}</dt><dd>{{r[1]}}</dd></div></dl></div>
        <div class="wf-card wf-it-view" v-if="kind==='travel'&&itHas"><h2>Itinerary of Travel</h2>
          <div class="table-wrap"><table class="db wf-it-table"><thead><tr><th>Date</th><th>Places to be visited</th><th>Departure</th><th>Arrival</th><th>Means</th><th class="right">Transportation</th><th class="right">Incidental</th><th class="right">Meals</th><th class="right">Lodging</th><th class="right">Total</th></tr></thead>
            <tbody><tr v-for="(x,i) in itViewRows" :key="i" :class="{dstart:i===0||x.date!==itViewRows[i-1].date}">
              <td class="nowrap"><b v-if="i===0||x.date!==itViewRows[i-1].date">{{itShort(x.date)}}</b></td><td>{{x.place}}</td><td class="nowrap">{{itTime(x.dep)}}</td><td class="nowrap">{{itTime(x.arr)}}</td><td>{{x.mode}}</td>
              <td class="right num">{{itAmt(itC(x.transport))}}</td><td class="right num">{{itAmt(itC(x.incidental))}}</td><td class="right num">{{itAmt(itC(x.meals))}}</td><td class="right num">{{itAmt(itC(x.lodging))}}</td><td class="right num"><b>{{itAmt(itRowC(x))}}</b></td></tr></tbody>
            <tfoot><tr><th colspan="9" class="right">Per traveller</th><th class="right num">{{money(d.payload.itinerary.per_person)}}</th></tr>
              <tr v-if="(d.payload.itinerary.travellers||1)>1"><th colspan="9" class="right">&times; {{d.payload.itinerary.travellers}} travellers = amount requested</th><th class="right num">{{money(d.payload.amount)}}</th></tr></tfoot></table></div>
          <p class="small muted">Official station: {{d.payload.itinerary.station||'-'}}<template v-for="(p,k) in (d.payload.itinerary.people||{})" :key="k"><template v-if="p.sg||p.residence"> &middot; {{k==='me'?(d.owner?d.owner.name:'Applicant'):(tv.names[k]||'Traveller')}}: {{[p.sg,p.residence].filter(Boolean).join(', ')}}</template></template></p></div>
        <div class="wf-card wf-tv-card" v-if="kind==='travel'&&d.travel_mode==='group'"><h2>{{d.payload.for_other?'Traveller':'Travellers'}} <span class="small faint" v-if="!d.payload.for_other">{{(d.travellers||[]).filter(t=>!t.removed_at).length}}</span></h2>
          <p class="small muted" v-if="d.payload.for_other" data-wf="for-other">Filed by {{d.filed_by?d.filed_by.name:'another employee'}} for this employee<template v-if="d.request_office">. It goes to the Department Head of {{d.request_office}}</template>.</p>
          <ol class="wf-tv-sel"><li v-for="t in d.travellers" :key="t.employee_id" :class="{removed:!!t.removed_at}"><span class="wf-tv-name">{{t.name}}</span><span class="small faint">{{t.position}}<template v-if="t.removed_at"> · removed {{date(t.removed_at)}}</template></span><span class="tag warn" v-if="!t.removed_at&&(d.removal||[]).some(x=>x.employee_id===t.employee_id)">to be removed</span>
            <button type="button" class="btn sm ghost" v-if="d.can.remove_traveller&&!t.removed_at" @click="askRemove(t)">Remove traveller</button></li></ol>
          <p class="small muted" v-if="d.is_traveller">You travel on this request. {{d.filed_by?d.filed_by.name:(d.owner?d.owner.name:'The filer')}} filed it and is the one who can change it.</p></div>
        <div class="wf-card" v-if="(d.payload.warnings||[]).length"><h2>Filing notes</h2>
          <ul class="wf-warn-list small"><li v-for="w in d.payload.warnings" :key="w">{{w}}</li></ul><p class="small muted">{{kind==='leave'?'Noted when the request was submitted. They do not stop it: HR decides.':'Noted when the request was submitted. They do not stop it.'}}</p></div>
        <div class="wf-card" v-if="kind==='leave'&&cert"><h2>HR certification of leave credits</h2>
          <p class="small muted">As of {{date(cert.as_of)}} · certified {{when(cert.certified_at)}} by {{cert.certifier&&cert.certifier.full_name}}</p>
          <table class="db wf-cert"><thead><tr><th></th><th class="right">Vacation</th><th class="right">Sick</th></tr></thead><tbody>
            <tr><th>Total earned</th><td class="right num">{{num(cert.vacation)}}</td><td class="right num">{{num(cert.sick)}}</td></tr>
            <tr><th>Less this application</th><td class="right num">{{num(cert.vacation_deduction)}}</td><td class="right num">{{num(cert.sick_deduction)}}</td></tr>
            <tr><th>Balance</th><td class="right num">{{num(cert.vacation_after)}}</td><td class="right num">{{num(cert.sick_after)}}</td></tr></tbody></table>
          <p class="small" v-for="x in (cert.additional_deductions||[])" :key="x.credit_id">{{x.name}} {{x.reference}}: {{num(x.before)}} − {{num(x.days)}} = {{num(x.after)}}</p>
          <p class="small">Days with pay: <b>{{num(cert.days_with_pay)}}</b> · without pay: <b>{{num(cert.days_without_pay)}}</b><template v-if="cert.other_action"> · {{cert.other_action}}</template></p>
          <p class="small muted" v-if="cert.remarks">HR remarks: {{cert.remarks}}</p></div>
        <div class="wf-card" v-else-if="kind==='leave'&&d.credits&&d.mine"><h2>My leave balance</h2>
          <p class="small">Vacation <b>{{num(d.credits.vacation)}}</b> · Sick <b>{{num(d.credits.sick)}}</b> · as of {{date(d.credits.as_of)}} (entered by HR)</p></div>
        <div class="wf-card" v-if="kind==='travel'&&(d.budget_reviews||[]).length"><h2>Budget Officer’s review</h2>
          <div class="wf-bud" v-for="b in d.budget_reviews" :key="b.revision"><p><span class="tag" :class="b.result==='approved'?'completed':'declined'">{{b.result==='approved'?'Funds available':b.result==='insufficient'?'Insufficient funds':b.result}}</span> <span class="small faint">submission {{b.revision}} · {{b.by}}<template v-if="b.designation">, {{b.designation}}</template> · {{when(b.at)}}</span></p>
            <p class="small">Requested PHP {{money(b.requested)}}<template v-if="b.available!==null"> · available PHP {{money(b.available)}}</template><template v-if="b.fund_source"> · {{b.fund_source}}</template><template v-if="b.reference"> · ref. {{b.reference}}</template></p>
            <p class="small muted" v-if="b.remarks">{{b.remarks}}</p></div></div>
        <div class="wf-card" v-if="kind==='travel'&&d.order"><h2>Travel Order</h2>
          <p><b>Travel Order No. {{d.order.number_label}}</b> <span class="tag" :class="d.order.status==='issued'?'completed':'cancelled'">{{d.order.status==='issued'?'Issued':'Voided'}}</span><span class="small faint" v-if="d.order.custom_no"> &middot; automatic no. {{d.order.auto_no}}</span></p>
          <p class="small muted">Issued {{d.order.printed_no&&d.order.issued_on?date(d.order.issued_on):when(d.order.issued_at)}} on the Governor’s approval. {{orderSignNote(d.order)}}</p>
          <div class="wf-mailline small" v-if="d.order.printed_no&&d.order.status==='issued'" role="status"><og-icon name="mail" class="sm"></og-icon><span>{{mailLine(d.order)}}</span>
            <button type="button" class="btn sm" v-if="d.order.can_send" @click="sendAgain" :disabled="sending">{{sending?'Sending…':'Send again'}}</button></div>
          <p class="small wf-sendnote" v-if="sendNote" :class="{'warn-text':sendBad}" role="status">{{sendNote}}</p>
          <p class="small" v-if="d.order.status==='voided'">Voided {{when(d.order.voided_at)}} — {{d.order.void_reason}}. The number is kept and not reused.</p>
          <ul class="wf-to-hist small" v-if="(d.orders||[]).length>1"><li v-for="o in d.orders" :key="o.printed_no"><b>{{o.printed_no}}</b> <span class="tag" :class="o.status==='issued'?'completed':'cancelled'">{{o.status==='issued'?'Issued':'Voided'}}</span> <span class="faint">{{date(o.issued_on)}}</span><template v-if="o.replaced_by"> · Replaced by {{o.replaced_by}}</template><span class="faint" v-if="o.void_reason"> — {{o.void_reason}}</span></li></ul></div>
        <div class="wf-card"><h2>Attachments</h2>
          <ul class="wf-files" v-if="d.files.length"><li v-for="f in d.files" :key="f.id"><og-icon name="paperclip" class="sm"></og-icon><a :href="kind+'/file.php?id='+f.id" target="_blank" rel="noopener">{{f.file_name}}</a><span class="small faint">{{fileKind(f.kind)}} · {{Math.max(1,Math.round(f.byte_size/1024))}} KB</span></li></ul>
          <p class="small faint" v-else>No attachments.</p></div>
        <div class="wf-card wf-wide"><h2>History</h2>
          <ol class="wf-hist"><li v-for="a in d.actions.slice().reverse()" :key="a.id"><div class="wf-hist-top"><b>{{a.label}}</b><span class="small faint">{{a.actor}}<template v-if="a.designation">, {{a.designation}}</template> · {{when(a.at)}}<template v-if="a.revision"> · rev. {{a.revision}}</template></span></div>
            <div class="small" v-if="a.remarks">“{{a.remarks}}”</div><div class="small faint" v-if="a.signature">Signed with an eSignature image</div></li></ol></div>
      </div>
      </div>
    </template>
  </section>

  <!-- ======================================================= FORM -->
  <section v-else-if="screen==='form'&&f&&init">
    <div class="wf-back"><button class="btn ghost sm" @click="cancelForm"><og-icon name="left" class="sm"></og-icon>Back</button></div>
    <div class="page-head"><div><h1>{{f.id?(d&&d.status==='returned'?'Correct':'Edit'):'New'}} {{kind}} request</h1>
      <p v-if="d&&d.status==='returned'">This request was returned. Change what was asked, then submit it again — it starts the approval steps over.</p>
      <p v-else>Save a draft any time. A submitted request is locked until it is decided or you withdraw it.</p></div></div>
    <div class="callout warn" v-if="problem"><og-icon name="alert"></og-icon><div>{{problem}}</div></div>
    <div class="callout warn" v-if="formError" role="alert"><og-icon name="alert"></og-icon><div>{{formError}}</div></div>
    <form class="wf-form" @submit.prevent="submitForm" novalidate>
      <div class="wf-card" v-if="kind==='travel'&&f.travel_mode==='other'" data-wf="applicant-other"><h2>Applicant</h2>
        <dl class="wf-kv" v-if="ot.pick"><dt>Name</dt><dd>{{ot.pick.name}}</dd><dt>Office</dt><dd>{{ot.pick.office||'-'}}</dd><dt>Position</dt><dd>{{ot.pick.position||'-'}}</dd><dt>Filed by</dt><dd>{{init.me.name}}</dd></dl>
        <p class="small muted" v-else>Choose the employee under Travellers. They become the applicant; you are shown as the one who filed it.</p></div>
      <div class="wf-card" v-else><h2>Applicant</h2>
        <dl class="wf-kv"><dt>Name</dt><dd>{{init.me.last_name}}, {{init.me.first_name}} {{init.me.middle_name}}</dd><dt>Office</dt><dd>{{init.me.department||init.me.office}}</dd><dt>Position</dt><dd>{{init.me.position||'—'}}</dd></dl>
        <p class="small faint">From your PGR-WORKSPACE and HRMIS record. To change it, update your profile or ask HR.</p></div>

      <template v-if="kind==='leave'">
        <div class="wf-card"><h2>Type of leave</h2>
          <div class="wf-checks"><label class="check" v-for="t in init.leave_types" :key="t"><input type="checkbox" :value="t" v-model="f.leave_types"> {{t}}</label></div>
          <label class="field" v-if="f.leave_types.includes('Others')"><span>Specify the other leave *</span><input v-model="f.other_leave" maxlength="150"></label>
          <ul class="wf-avail small" v-if="f.leave_types.length"><li v-for="t in f.leave_types" :key="t">{{t}}: <b>{{availText(t)}}</b></li></ul></div>
        <div class="wf-card"><h2>Details of leave</h2>
          <div class="wf-two">
            <div><b class="small">Vacation / Special Privilege</b>
              <label class="check"><input type="checkbox" value="within_philippines" v-model="f.details"> Within the Philippines</label><input v-model="f.within_location" maxlength="150" placeholder="Where" aria-label="Within the Philippines: where">
              <label class="check"><input type="checkbox" value="abroad" v-model="f.details"> Abroad</label><input v-model="f.abroad_location" maxlength="150" placeholder="Where" aria-label="Abroad: where"></div>
            <div><b class="small">Sick leave</b>
              <label class="check"><input type="checkbox" value="in_hospital" v-model="f.details"> In hospital</label><input v-model="f.hospital_illness" maxlength="150" placeholder="Illness" aria-label="In hospital: illness">
              <label class="check"><input type="checkbox" value="outpatient" v-model="f.details"> Out-patient</label><input v-model="f.outpatient_illness" maxlength="150" placeholder="Illness" aria-label="Out-patient: illness"></div>
            <div><b class="small">Special leave benefits for women</b><input v-model="f.women_illness" maxlength="150" placeholder="Illness" aria-label="Special leave benefits for women: illness">
              <b class="small">Study leave</b><label class="check"><input type="checkbox" value="masters" v-model="f.details"> Completion of Master’s degree</label><label class="check"><input type="checkbox" value="bar_board" v-model="f.details"> BAR / Board examination review</label></div>
            <div><b class="small">Other purpose</b><label class="check"><input type="checkbox" value="monetization" v-model="f.details"> Monetization of leave credits</label><label class="check"><input type="checkbox" value="terminal" v-model="f.details"> Terminal leave</label></div>
          </div></div>
        <div class="wf-card"><h2>Dates</h2>
          <div class="form-grid">
            <label class="field"><span>From *</span><input type="date" v-model="f.date_from" @change="suggestDays" required></label>
            <label class="field"><span>To *</span><input type="date" v-model="f.date_to" :min="f.date_from" @change="suggestDays" required></label>
            <label class="field"><span>Working days applied for *</span><input v-model="f.working_days" inputmode="decimal" @input="daysTouched=true" placeholder="e.g. 3 or 0.5"><span class="hint" v-if="suggested">{{suggested}} weekday{{suggested===1?'':'s'}} in this range. Adjust for holidays or half-days.</span></label>
            <label class="field"><span>Contact number</span><input v-model="f.contact" maxlength="80"></label>
            <label class="field"><span>Monthly salary <span class="hint">optional</span></span><input v-model="f.salary" inputmode="decimal" maxlength="30"></label>
            <label class="check"><input type="checkbox" v-model="f.commutation"> Request commutation of leave credits</label>
          </div></div>
      </template>

      <template v-else>
        <div class="wf-card wf-tv" data-wf="travellers"><h2>Travellers</h2>
          <div class="wf-tv-mode" role="radiogroup" aria-label="Who travels">
            <label class="check"><input type="radio" value="self" v-model="f.travel_mode"> Just me</label>
            <label class="check"><input type="radio" value="group" v-model="f.travel_mode" @change="tvLoad(true)"> Several employees of my office</label>
            <label class="check"><input type="radio" value="other" v-model="f.travel_mode" data-wf="mode-other"> Someone else</label></div>
          <template v-if="f.travel_mode==='other'">
            <p class="small muted">Choose the employee who travels. The request goes to the Department Head of that employee's office and shows in their own Travel Request list, so they can follow it. You stay the one who filed it: only you can edit, withdraw or cancel it.</p>
            <div class="wf-ot-chosen" v-if="ot.pick" data-wf="ot-chosen"><span class="wf-tv-name">{{ot.pick.name}}</span><span class="small faint">{{ot.pick.position}}<template v-if="ot.pick.office"> &middot; {{ot.pick.office}}</template></span>
              <button type="button" class="btn sm" @click="otClear">Change</button></div>
            <p class="small warn-text" v-if="ot.pick&&!ot.pick.office" role="alert" data-wf="ot-no-office">{{ot.pick.name}} has no office on record, so the request would have no Department Head and cannot be submitted. Ask Users &amp; Access Rights to set the office, or choose someone else.</p>
            <div class="wf-tv-pick" v-else>
              <input type="search" v-model="ot.q" @input="otSearch" placeholder="Type at least 2 letters of the name" aria-label="Search for the employee who travels" data-wf="ot-search">
              <p class="small warn-text" v-if="ot.error" role="alert">{{ot.error}}</p>
              <ul class="wf-tv-list" v-if="ot.hits.length"><li v-for="p in ot.hits" :key="p.hrmis_id"><button type="button" class="wf-ot-hit" @click="otPick(p)"><span class="wf-tv-name">{{p.name}}</span><span class="small faint">{{p.position}}<template v-if="p.office"> &middot; {{p.office}}</template></span></button></li></ul>
              <p class="small faint" v-else-if="ot.busy">Searching&hellip;</p>
              <p class="small faint" v-else-if="ot.q.trim().length>=2&&ot.done">Nobody matches. Check the spelling, or search by surname.</p></div>
          </template>
          <template v-if="f.travel_mode==='group'">
            <div class="callout warn" v-if="tv.error" role="alert"><og-icon name="alert"></og-icon><div>{{tv.error}}</div></div>
            <p class="small muted" v-if="tv.office" data-wf="tv-office"><template v-if="tv.source==='hrmis'">These are the people of your office, {{tv.office}}<template v-if="tv.sub"> and its sub-office</template>, taken from HRMIS. Other offices file their own request; the Governor’s office can approve the same trip together.</template><template v-else>These are the people whose last sign-in to PGR-WORKSPACE, DMTS or the employee portal was with your office, {{tv.office}}. Anyone who has never signed in to one of these is not listed yet. Other offices file their own request; the Governor’s office can approve the same trip together.</template></p>
            <label class="check wf-tv-self"><input type="checkbox" v-model="f.self_travels"> I am also travelling</label>
            <div class="wf-tv-pick" v-if="tv.people.length">
              <input type="search" v-model="tv.q" placeholder="Search by name or position" aria-label="Search the people of your office">
              <ul class="wf-tv-list">
                <li v-for="p in tvHits" :key="p.hrmis_id"><label class="check"><input type="checkbox" :checked="f.travellers.includes(p.hrmis_id)" @change="tvToggle(p.hrmis_id)"><span class="wf-tv-name">{{p.name}}</span><span class="small faint">{{p.position}} <span class="tag" v-if="tvTag(p)">{{tvTag(p)}}</span></span></label></li>
                <li class="small faint wf-tv-none" v-if="!tvHits.length">Nobody matches “{{tv.q}}”.</li>
              </ul></div>
            <p class="small faint" v-else-if="tv.busy">Loading the people of your office…</p>
            <div class="wf-tv-chosen">
              <div class="wf-tv-chead"><h3>Travelling</h3><span class="wf-tv-count" :class="{bad:tvCount<2||tvCount>60}">{{tvCount}} traveller{{tvCount===1?'':'s'}}</span></div>
              <ol class="wf-tv-sel">
                <li v-if="f.self_travels"><span class="wf-tv-name">{{init.me.name}}</span><span class="small faint">you</span></li>
                <li v-for="p in tvChosen" :key="p.hrmis_id"><span class="wf-tv-name">{{p.name}}</span><span class="small faint">{{p.position}} <span class="tag" v-if="tvTag(p)">{{tvTag(p)}}</span></span><button type="button" class="btn sm ghost" @click="tvToggle(p.hrmis_id)" :aria-label="'Remove '+p.name">Remove</button></li>
              </ol>
              <p class="small muted">Between 2 and 60 travellers. The amount requested below is the total for the group.</p></div>
            <ul class="wf-warn-list small" v-if="tvWarnings.length"><li v-for="w in tvWarnings" :key="w">{{w}}</li></ul>
          </template></div>
        <div class="wf-card"><h2>Trip</h2>
          <div class="form-grid">
            <label class="field"><span>Departure date *</span><input type="date" v-model="f.date_from" :min="init.today" required></label>
            <label class="field"><span>Return date *</span><input type="date" v-model="f.date_to" :min="f.date_from&&f.date_from>init.today?f.date_from:init.today" required></label>
            <label class="field span-2"><span>Title of the conference, meeting or activity *</span><input v-model="f.title_activity" maxlength="220"></label>
            <template v-if="placesOk">
              <fieldset class="wf-place span-2" v-for="side in ['from','to']" :key="side"><legend>{{side==='from'?'Travelling from':'Destination'}} *</legend>
                <label class="check wf-place-abroad" v-if="side==='to'"><input type="checkbox" v-model="f.to_abroad"> Outside the Philippines</label>
                <div class="wf-place-row" v-if="side==='from'||!f.to_abroad">
                  <label class="field"><span>Province</span><select v-model="f[side+'_province_code']" @change="placeChanged(side,'province')"><option value="">Choose a province</option><option v-for="o in places.provinces||[]" :key="o.code" :value="o.code">{{o.name}}</option></select></label>
                  <label class="field"><span>City / Municipality</span><select v-model="f[side+'_citymun_code']" @change="placeChanged(side,'city')" :disabled="!f[side+'_province_code']"><option value="">Choose a city or municipality</option><option v-for="o in places.cities[f[side+'_province_code']]||[]" :key="o.code" :value="o.code">{{o.name}}</option></select></label>
                  <label class="field"><span>Barangay <span class="hint">optional</span></span><select v-model="f[side+'_brgy_code']" :disabled="!f[side+'_citymun_code']"><option value="">No barangay</option><option v-for="o in places.barangays[f[side+'_citymun_code']]||[]" :key="o.code" :value="o.code">{{o.name}}</option></select></label>
                </div>
                <div class="wf-place-row two" v-else>
                  <label class="field"><span>Country *</span><input v-model="f.to_country" maxlength="80" placeholder="e.g. Japan"></label>
                  <label class="field"><span>City *</span><input v-model="f.to_city" maxlength="80" placeholder="e.g. Tokyo"></label>
                </div>
                <p class="wf-place-reads small" v-if="placeText(side)">Reads on the Travel Order as <b>{{placeText(side)}}</b></p>
              </fieldset>
            </template>
            <template v-else>
              <p class="small muted span-2">The address lists cannot be read right now. Type the places.</p>
              <label class="field"><span>Travelling from *</span><input v-model="f.travel_from" maxlength="180" placeholder="e.g. Romblon, Romblon"></label>
              <label class="field"><span>Destination *</span><input v-model="f.travel_to" maxlength="180" placeholder="e.g. Quezon City, Metro Manila"></label>
            </template>
            <label class="field span-2"><span>Reason for travel *</span><textarea v-model="f.reason_for_travel" rows="2" maxlength="350"></textarea></label>
            <label class="field span-2"><span>Purpose (completes “…, to ___”) *</span><textarea v-model="f.purpose" rows="2" maxlength="350" placeholder="attend the Regional Development Council meeting"></textarea></label>
            <div class="wf-to-preview span-2" v-if="orderSentence" aria-live="polite"><span class="small muted">On the Travel Order</span><p>{{orderSentence}}</p></div>
            <label class="field"><span>Contact number</span><input v-model="f.contact" maxlength="80"></label>
          </div></div>
        <div class="wf-card wf-it" data-wf="itinerary"><h2>Itinerary of Travel <span class="small faint">needed when expenses are requested</span></h2>
          <p class="small muted">One row per entry, as on the Itinerary of Travel. A row on a new date starts with incidental {{money(itCfg.dte.incidental)}}, meals {{money(itCfg.dte.meals)}} and lodging {{money(itCfg.dte.lodging)}} (no lodging on the day of return); change them as needed. The total is the amount requested<template v-if="itCount>1"> for each of the {{itCount}} travellers</template>. Leave it empty when no expense is charged.</p>
          <div class="callout warn" v-if="itLegacy" role="status"><og-icon name="alert"></og-icon><div>This draft asked for PHP {{money(d.payload.amount)}} before the itinerary was added to the form. Enter the itinerary: the amount requested now comes from its total.</div></div>
          <p class="small muted" v-if="!itDates.length">Choose the departure and return dates first.</p>
          <template v-else>
            <div class="form-grid"><label class="field"><span>Official station</span><input v-model="f.itinerary.station" maxlength="150" placeholder="e.g. Romblon, Romblon"></label></div>
            <div class="table-wrap"><table class="db wf-it-people"><thead><tr><th>Traveller</th><th>Monthly salary (salary grade)</th><th>Residence <span class="hint">if not the official station</span></th></tr></thead>
              <tbody><template v-for="p in itPeople" :key="p.key"><tr v-if="f.itinerary.people[p.key]"><td><b>{{p.name}}</b><span class="small faint" v-if="p.position"> &middot; {{p.position}}</span></td>
                <td><input v-model="f.itinerary.people[p.key].sg" maxlength="20" placeholder="e.g. SG 16" :aria-label="'Salary grade of '+p.name"></td>
                <td><input v-model="f.itinerary.people[p.key].residence" maxlength="150" :placeholder="f.itinerary.station||'Residence'" :aria-label="'Residence of '+p.name"></td></tr></template></tbody></table></div>
            <div class="table-wrap wf-it-wrap"><table class="wf-it-grid">
              <colgroup><col class="w-date"><col class="w-place"><col class="w-time"><col class="w-time"><col class="w-mode"><col class="w-amt"><col class="w-amt"><col class="w-amt"><col class="w-amt"><col class="w-tot"><col class="w-x"></colgroup>
              <thead><tr><th rowspan="2">Date</th><th rowspan="2">Places to be visited (Destination)</th><th colspan="2">Time</th><th rowspan="2">Means of transportation</th><th colspan="5">Allowable expenses (PHP)</th><th rowspan="2"><span class="sr-only">Remove</span></th></tr>
                <tr><th>Departure</th><th>Arrival</th><th>Transportation</th><th>Incidental</th><th>Meals</th><th>Lodging</th><th>Total</th></tr></thead>
              <tbody><tr v-for="(r,ri) in f.itinerary.rows" :key="r.k" :class="{dstart:ri===0||r.date!==f.itinerary.rows[ri-1].date, out:!!r.date&&!itInRange(r.date)}">
                <td><select v-model="r.date" :aria-label="'Date, row '+(ri+1)"><option value="">Date</option><option v-for="s in itDates" :key="s" :value="s">{{itShort(s)}}</option><option v-if="r.date&&!itInRange(r.date)" :value="r.date">{{itShort(r.date)}} (outside the dates)</option></select></td>
                <td><input v-model="r.place" maxlength="160" placeholder="e.g. Residence to Romblon Port" :aria-label="'Places to be visited, row '+(ri+1)"></td>
                <td><input type="time" v-model="r.dep" :aria-label="'Departure, row '+(ri+1)"></td>
                <td><input type="time" v-model="r.arr" :aria-label="'Arrival, row '+(ri+1)"></td>
                <td><select v-model="r.mode" :aria-label="'Means of transportation, row '+(ri+1)"><option value="">Choose</option><option v-for="m in itModes" :key="m" :value="m">{{m}}</option></select></td>
                <td><input class="num" v-model="r.transport" inputmode="decimal" maxlength="12" placeholder="0.00" :aria-label="'Transportation, row '+(ri+1)"></td>
                <td><input class="num" v-model="r.incidental" inputmode="decimal" maxlength="12" placeholder="0.00" :aria-label="'Incidental expenses, row '+(ri+1)"></td>
                <td><input class="num" v-model="r.meals" inputmode="decimal" maxlength="12" placeholder="0.00" :aria-label="'Meal allowance, row '+(ri+1)"></td>
                <td><input class="num" v-model="r.lodging" inputmode="decimal" maxlength="12" placeholder="0.00" :aria-label="'Lodging, row '+(ri+1)"></td>
                <td class="num wf-it-rtot">{{itAmt(itRowC(r))}}</td>
                <td><button type="button" class="btn sm ghost wf-it-x" @click="f.itinerary.rows.splice(ri,1)" :aria-label="'Remove row '+(ri+1)" title="Remove this row">&times;</button></td></tr>
                <tr v-if="!f.itinerary.rows.length"><td colspan="11" class="small muted">No rows yet. Add a row to start the itinerary.</td></tr></tbody>
              <tfoot><tr><th colspan="9" class="right">Total per traveller</th><td class="num"><b>{{money(itPerC/100)}}</b></td><td></td></tr></tfoot>
            </table></div>
            <div class="wf-it-tools">
              <button type="button" class="btn sm" @click="itAddRow(false)" :disabled="f.itinerary.rows.length>=itMaxRows"><og-icon name="plus" class="sm"></og-icon>Add a row</button>
              <button type="button" class="btn sm ghost" @click="itAddRow(true)" :disabled="f.itinerary.rows.length>=itMaxRows||!itNextDate">Add a row for the next day<template v-if="itNextDate"> ({{itShort(itNextDate)}})</template></button>
              <button type="button" class="btn sm ghost" @click="itReuseOpen"><og-icon name="repeat" class="sm"></og-icon>Reuse a previous itinerary</button>
              <p class="small warn-text" v-if="itOutside">Some rows are outside the travel dates. Change their date or remove them.</p>
            </div>
            <div class="callout warn" v-if="itWarnings.length" role="status"><og-icon name="alert"></og-icon><div><b>Above the rate of {{itBasis}}</b>
              <ul class="wf-warn-list"><li v-for="w in itWarnings" :key="w">{{w}}</li></ul><span class="small">You can still submit. The approvers see these notes.</span></div></div>
            <div class="wf-it-sum"><span>Per traveller <b>PHP {{money(itPerC/100)}}</b></span><span v-if="itCount>1">&times; {{itCount}} travellers</span><span class="wf-it-grand">Amount requested <b>PHP {{money(itTotalC/100)}}</b></span></div>
          </template>
        </div>
        <div class="wf-card"><h2>Expenses</h2>
          <p class="small muted">The amount requested is the total of the itinerary above. The Budget Officer checks the fund before the request reaches the Governor.</p>
          <div class="form-grid">
            <div class="field"><span>Amount requested (PHP)</span><output class="wf-it-amount" aria-live="polite">{{itTotalC?money(itTotalC/100):'No expense charged'}}</output><span class="hint">From the itinerary</span></div>
            <label class="field" v-if="fund.offices.length"><span>Source of fund <span class="hint">required with an amount</span></span>
              <select v-model="f.source_of_fund_key" @change="fundNote=''"><option value="">— choose the office that pays —</option><option v-for="o in fund.offices" :key="o.key" :value="o.key">{{o.name}} ({{o.ab}})</option></select></label>
            <template v-else>
              <label class="field"><span>Source of fund <span class="hint">required with an amount</span></span><input v-model="f.source_of_fund_office_name" maxlength="200" placeholder="Fund or office that pays"></label>
              <label class="field"><span>Abbreviation <span class="hint">optional</span></span><input v-model="f.source_of_fund_office_ab" maxlength="100"></label>
              <p class="small muted span-2" v-if="fund.loaded">The office list cannot be read right now; type the office.</p>
            </template>
            <p class="wf-note wf-fund-note span-2" v-if="fundNote&&fund.offices.length" role="status">{{fundNote}}</p>
          </div></div>
      </template>

      <div class="wf-card"><h2>Attachments <span class="small faint">optional</span></h2>
        <p class="small muted">{{kind==='leave'?'A medical certificate or other supporting document':'An itinerary, invitation or another office’s travel order'}} — PDF, PNG or JPEG, up to {{Math.round(init.limits.support_bytes/1048576)}} MB each, {{init.limits.max_files}} files. They are locked once you submit.</p>
        <ul class="wf-files" v-if="files.length"><li v-for="x in files" :key="x.id"><og-icon name="paperclip" class="sm"></og-icon><a :href="kind+'/file.php?id='+x.id" target="_blank" rel="noopener">{{x.file_name}}</a><span class="small faint">{{fileKind(x.kind)}} · {{Math.max(1,Math.round(x.byte_size/1024))}} KB</span>
          <button type="button" class="btn ghost sm" @click="removeFile(x)" :disabled="busy">Remove</button></li></ul>
        <div class="wf-up" v-for="u in ups" :key="u.key"><span>{{u.name}}</span><span class="wf-bar"><i :style="{width:u.pct+'%'}"></i></span><span class="small" :class="{'warn-text':u.err}">{{u.err||(u.pct+'%')}}</span></div>
        <div class="wf-up-pick"><select v-if="kind==='travel'" v-model="upKind" aria-label="Kind of attachment"><option value="itinerary">Itinerary / invitation</option><option value="support">Other supporting document</option><option value="travel_order">Another office’s travel order</option></select>
          <label class="btn"><og-icon name="upload" class="sm"></og-icon>Add a file<input type="file" accept="application/pdf,image/png,image/jpeg" multiple hidden @change="pickFiles"></label></div>
      </div>

      <div class="callout warn" v-if="formWarnings.length" role="status"><og-icon name="alert"></og-icon><div><b>Before you submit</b>
        <ul class="wf-warn-list"><li v-for="w in formWarnings" :key="w">{{w}}</li></ul><span class="small">You can still submit. HR sees these notes when checking your credits.</span></div></div>
      <p class="wf-delivery small" v-if="kind==='travel'&&init&&init.delivery"><og-icon name="mail" class="sm"></og-icon><span>{{deliveryNote}}</span></p>
      <div class="wf-formbar"><button type="button" class="btn" @click="cancelForm">Cancel</button><span class="grow"></span>
        <button type="button" class="btn" @click="saveDraft" :disabled="busy">{{busy?'Saving…':'Save draft'}}</button>
        <button class="btn primary" :disabled="busy||!!problem">Submit for approval</button></div>
    </form>
  </section>

  <!-- ======================================================= MODALS -->
  <div class="modal-backdrop" v-if="itReuse" @mousedown.self="itReuse=null" @keydown.esc.prevent.stop="itReuse=null">
    <div class="modal wide" role="dialog" aria-modal="true" aria-label="Reuse a previous itinerary">
      <div class="modal-head"><h2>Reuse a previous itinerary</h2><button class="btn icon ghost" @click="itReuse=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <p class="small muted">Choose one of your earlier travel requests. Its rows are copied into this itinerary and moved to the new dates: the first day of that trip becomes {{itShort(f.date_from)}}. You can change anything afterwards.</p>
        <div class="callout warn" v-if="itReuse.error" role="alert"><og-icon name="alert"></og-icon><div>{{itReuse.error}}</div></div>
        <p class="small faint" v-if="itReuse.busy">Loading your earlier itineraries...</p>
        <p class="small muted" v-else-if="!itReuse.error&&!itReuseRows.length">You have no earlier travel request with an itinerary yet.</p>
        <template v-else>
          <input type="search" v-model="itReuse.q" placeholder="Search by title, destination or reference" aria-label="Search earlier itineraries" class="wf-it-reuse-q">
          <ul class="wf-it-reuse-list">
            <li v-for="x in itReuseHits" :key="x.id"><label class="check"><input type="radio" name="it-reuse" :value="x.id" v-model="itReuse.pick">
              <span><b>{{x.title||'Official travel'}}</b><span class="small faint"> &middot; {{x.ref}} &middot; {{x.to}} &middot; {{range(x.date_from,x.date_to)}} &middot; {{x.rows.length}} row{{x.rows.length===1?'':'s'}} &middot; PHP {{money(x.per_person)}}</span></span></label></li>
            <li class="small faint" v-if="!itReuseHits.length">Nothing matches.</li>
          </ul>
          <div class="table-wrap wf-it-reuse-prev" v-if="itReusePick"><table class="db wf-it-table"><thead><tr><th>New date</th><th>Places to be visited</th><th>Departure</th><th>Arrival</th><th>Means</th><th class="right">Total</th></tr></thead>
            <tbody><tr v-for="(r,i) in itReuseMapped" :key="i" :class="{dstart:i===0||r.date!==itReuseMapped[i-1].date}"><td class="nowrap"><span :class="{'warn-text':r.date&&!itInRange(r.date)}">{{itShort(r.date)}}</span></td><td>{{r.place}}</td><td class="nowrap">{{itTime(r.dep)}}</td><td class="nowrap">{{itTime(r.arr)}}</td><td>{{r.mode}}</td><td class="right num">{{itAmt(itRowC(r))}}</td></tr></tbody></table></div>
          <p class="small warn-text" v-if="itReuseOutside">{{itReuseOutside}} row{{itReuseOutside===1?' falls':'s fall'}} after your return date ({{itShort(f.date_to)}}). They are copied and marked: change their date or remove them.</p>
          <div class="wf-it-reuse-mode" v-if="f.itinerary.rows.some(r=>r.place||r.mode||itRowC(r))">
            <label class="check"><input type="radio" value="replace" v-model="itReuse.mode"> Replace the rows already entered</label>
            <label class="check"><input type="radio" value="add" v-model="itReuse.mode"> Add after the rows already entered</label></div>
        </template>
        <div class="modal-foot"><button type="button" class="btn" @click="itReuse=null">Cancel</button><button type="button" class="btn primary" :disabled="!itReusePick" @click="itReuseApply">Use this itinerary</button></div>
      </div>
    </div>
  </div>
  <div class="modal-backdrop" v-if="itSign" @mousedown.self="itSign=null" @keydown.esc.prevent.stop="itSign=null">
    <div class="modal mid" role="dialog" aria-modal="true" aria-label="Sign the Itinerary of Travel">
      <div class="modal-head"><h2>Sign the Itinerary of Travel</h2><button class="btn icon ghost" @click="itSign=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="itSignGo" novalidate>
        <p class="small">Your digital certificate (P12) is on file. Enter its password to sign the itinerary digitally on your line (<b>{{itSignRole}}</b>)<template v-if="init.signature.has"> with your eSignature image</template>. The PDF opens in a new tab, ready to print.</p>
        <label class="field"><span>Certificate password</span><input type="password" v-model="itSign.pw" autocomplete="off" maxlength="256" ref="itPw" autofocus></label>
        <p class="small faint">The password is used once to open your certificate. It is not stored. Wrong passwords are counted; after several, wait 15 minutes.</p>
        <div class="modal-foot"><a class="btn ghost" :href="printUrl('itinerary')" target="_blank" rel="noopener" @click="itSign=null">Print without digital signature</a><span class="grow"></span>
          <button type="button" class="btn" @click="itSign=null">Cancel</button><button class="btn primary" :disabled="!itSign.pw">Sign and open PDF</button></div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" v-if="dec" @mousedown.self="dec=null" @keydown.esc.prevent.stop="dec=null">
    <div class="modal mid" role="dialog" aria-modal="true" :aria-label="dec.title">
      <div class="modal-head"><h2>{{dec.title}}</h2><button class="btn icon ghost" @click="dec=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="sendDecision" novalidate>
        <div class="callout warn" v-if="dec.error" role="alert"><og-icon name="alert"></og-icon><div>{{dec.error}}</div></div>
        <p class="small muted" v-if="dec.help">{{dec.help}}</p>
        <div class="callout teal" v-if="dec.merge.length" role="note" data-wf="merge-note"><og-icon name="check"></og-icon><div>You are also the {{dec.merge.map(s=>stageName(s)).join(' and the ')}} for this request. <b>This one approval also approves it at {{dec.merge.length>1?'those steps':'that step'}}.</b> Each step is recorded on its own in the history and on the form.</div></div>
        <template v-if="dec.key==='certify'">
          <div class="callout warn" v-if="!d.credits"><og-icon name="alert"></og-icon><div>There is no leave balance on file for this employee. Enter it under <b>Leave balances</b> first — a missing balance is not treated as zero.</div></div>
          <template v-else>
            <div class="callout warn" v-if="(d.payload.warnings||[]).length"><og-icon name="alert"></og-icon><div><b>Filing notes</b><ul class="wf-warn-list small"><li v-for="w in d.payload.warnings" :key="w">{{w}}</li></ul></div></div>
            <p class="small">Balance as of {{date(d.credits.as_of)}}: Vacation <b>{{num(d.credits.vacation)}}</b> · Sick <b>{{num(d.credits.sick)}}</b>. Days applied for: <b>{{num(d.payload.working_days)}}</b> ({{(d.payload.leave_types||[]).join(', ')}}).</p>
            <div class="form-grid">
              <label class="field"><span>Charge to Vacation Leave (days)</span><input v-model="dec.vl" inputmode="decimal"></label>
              <label class="field"><span>Charge to Sick Leave (days)</span><input v-model="dec.sl" inputmode="decimal"></label>
            </div>
            <div class="field" v-if="eligibleExtra.length"><span>Charge to another leave credit</span>
              <div class="wf-extra" v-for="c in eligibleExtra" :key="c.id"><span>{{c.name}} <span class="small faint">{{c.reference}} · {{num(c.balance)}} left<template v-if="c.virtual"> (this year’s credit, posted when you certify)</template></span></span><input v-model="dec.extra[c.id]" inputmode="decimal" placeholder="days" :aria-label="'Days charged to '+c.name"></div></div>
            <p class="small"><b>Days with pay {{num(dec3(paid))}} · without pay {{num(dec3(unpaid))}}</b> <span class="warn-text" v-if="unpaid<0">— more days charged than applied for.</span></p>
            <label class="field"><span>Other action or conditions <span class="hint">optional</span></span><input v-model="dec.other_action" maxlength="150"></label>
          </template>
        </template>
        <template v-if="dec.key==='approve'&&kind==='travel'&&(d.stage==='pbo'||dec.merge.includes('pbo'))||dec.key==='insufficient'">
          <div class="form-grid">
            <label class="field"><span>Fund checked {{dec.key==='approve'?'*':''}}</span><input v-model="dec.fund_source" maxlength="200"></label>
            <label class="field"><span>Available balance (PHP) {{dec.key==='approve'&&requested>0?'*':''}}</span><input v-model="dec.available_balance" inputmode="decimal"></label>
            <label class="field"><span>Budget reference <span class="hint">optional</span></span><input v-model="dec.budget_reference" maxlength="100"></label>
          </div>
          <p class="small muted">Requested: PHP {{money(requested)}}. The request cannot go to the Governor without an approved budget check.</p>
        </template>
        <label class="field" v-if="dec.key==='approve'&&kind==='travel'&&(d.stage==='governor'||dec.merge.includes('governor'))"><span>Travel Order No. <span class="hint">optional</span></span><input v-model="dec.order_no" maxlength="40" placeholder="e.g. 12-001-A"><span class="hint">Printed and signed on the Travel Order. Leave blank to use the automatic number.</span></label>
        <label class="field" v-if="dec.remarksLabel"><span>{{dec.remarksLabel}}</span><textarea v-model="dec.remarks" rows="3" maxlength="1500" :required="dec.remarksRequired" autofocus></textarea></label>
        <div class="field" v-if="dec.sign">
          <label class="check" v-if="init.signature.has"><input type="checkbox" v-model="dec.use_esig"> Print my eSignature image on the form <span class="small faint">(an image, not a digital signature)</span></label>
          <p class="small faint" v-else>You have no eSignature image: the signature space stays empty for you to sign by hand on the printed form. You can add an image under “My eSignature”.</p></div>
        <div class="modal-foot"><button type="button" class="btn" @click="dec=null">Close</button><button class="btn" :class="dec.cls||'primary'" :disabled="dec.busy||(dec.key==='certify'&&!d.credits)">{{dec.busy?'Working…':dec.button}}</button></div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" v-if="bf" @mousedown.self="bf=null" @keydown.esc.prevent.stop="bf=null">
    <div class="modal wide" role="dialog" aria-modal="true" aria-label="Leave balance">
      <div class="modal-head"><h2>Leave balance{{bf.name?' — '+bf.name:''}}</h2><button class="btn icon ghost" @click="bf=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="saveBalance" novalidate>
        <div class="callout warn" v-if="bf.error" role="alert"><og-icon name="alert"></og-icon><div>{{bf.error}}</div></div>
        <div class="field" v-if="!bf.employee_id&&!bf.person_key"><span>Employee *</span>
          <div class="jo-pick"><input v-model="bf.q" @input="bfSoon" placeholder="Type at least 2 letters of the name" autocomplete="off" aria-label="Find the employee">
            <div class="jo-hits" v-if="bf.hits.length"><button type="button" v-for="p in bf.hits" :key="p.key" @click="pickPerson(p)"><strong>{{p.label}}</strong><span class="small faint"> · {{p.position}}<template v-if="!p.account"> · has not signed in yet</template></span></button></div></div>
          <span class="small faint">Every active employee in HRMIS can be chosen, also those who have not signed in to PGR-WORKSPACE yet.</span></div>
        <p class="small" v-if="bf.person_key">Selected: <b>{{bf.name}}</b> <button type="button" class="link small" @click="bf.person_key='';bf.name=''">Choose someone else</button></p>
        <fieldset class="wf-bf-group"><legend>Earned every month</legend>
          <div class="form-grid">
            <label class="field"><span>Vacation Leave (days) *</span><input v-model="bf.vacation" inputmode="decimal"></label>
            <label class="field"><span>Sick Leave (days) *</span><input v-model="bf.sick" inputmode="decimal"></label>
            <label class="field"><span>Earnings included up to *</span><input type="month" v-model="bf.earned_through" :max="bf.last_month" placeholder="YYYY-MM"><span class="hint">The last month whose 1.25 days are already in these figures. Later months are added automatically on the first day of the next month.</span></label>
            <label class="field"><span>Balance as of *</span><input type="date" v-model="bf.as_of"></label>
          </div></fieldset>
        <fieldset class="wf-bf-group"><legend>This year ({{bf.year}})</legend>
          <p class="small muted">Unused days lapse on 31 December. Next year’s credits are posted automatically in January.</p>
          <div class="form-grid">
            <label class="field" v-for="t in YEARLY_TYPES" :key="t"><span>{{t}} (days)</span><input v-model="bf.yearly[t]" inputmode="decimal" :disabled="t==='Solo Parent Leave'&&!bf.solo_parent_until" :placeholder="t==='Solo Parent Leave'&&!bf.solo_parent_until?'Needs the Solo Parent ID date':''"></label>
            <label class="field"><span>Solo Parent ID valid until <span class="hint">solo parents only</span></span><input type="date" v-model="bf.solo_parent_until" @change="soloChanged"></label>
          </div></fieldset>
        <fieldset class="wf-bf-group"><legend>Granted per event</legend>
          <div class="wf-chips"><button type="button" class="btn sm" v-for="t in eventTypes" :key="t.type" @click="addExtra(t.type)"><og-icon name="plus" class="sm"></og-icon>{{t.type}}<template v-if="t.suggested"> ({{t.suggested}})</template></button></div>
          <div class="wf-extra-row" v-for="(r,i) in bfRows" :key="r.key">
            <select v-model="r.type" :disabled="!!r.id" :aria-label="'Leave type '+(i+1)"><option v-for="t in (r.id?credit_types:eventTypes)" :key="t.type" :value="t.type">{{t.type}}</option></select>
            <input v-if="r.type==='Others'" v-model="r.name" :disabled="!!r.id" placeholder="Name" maxlength="100" :aria-label="'Name of credit '+(i+1)">
            <input v-model="r.reference" :disabled="!!r.id||scopeOf(r.type)==='annual'" :placeholder="scopeOf(r.type)==='annual'?'(the year)':'Delivery date, case or grant no.'" maxlength="100" :aria-label="'Reference '+(i+1)">
            <input type="date" v-model="r.valid_from" :disabled="!!r.id" :aria-label="'Valid from '+(i+1)"><input type="date" v-model="r.valid_to" :disabled="!!r.id" :aria-label="'Valid until '+(i+1)">
            <input v-model="r.balance" inputmode="decimal" placeholder="days" :aria-label="'Days '+(i+1)">
            <button type="button" class="btn icon ghost sm" v-if="!r.id" @click="removeExtra(r)" aria-label="Remove row"><og-icon name="close" class="sm"></og-icon></button><span v-else class="small faint">kept</span></div>
          <p class="small faint" v-if="!bfRows.length">No grants yet. Use a button above when HR grants Maternity, Paternity or another leave.</p>
          <span class="small faint">An existing grant cannot be removed: set an unused balance to zero and give the reason.</span></fieldset>
        <label class="field"><span>Reason for this entry or change *</span><textarea v-model="bf.remarks" rows="2" maxlength="500"></textarea><span class="hint">Shown on the leave card next to every figure you change.</span></label>
        <p class="small" v-if="bf.employee_id"><button type="button" class="link small" @click="openCard('Vacation Leave', bf.employee_id, bf.name)">Open {{bf.name||'this employee'}}’s leave card</button></p>
        <div class="modal-foot"><button type="button" class="btn" @click="bf=null">Cancel</button><button class="btn primary" :disabled="bf.busy">{{bf.busy?'Saving…':'Save balance'}}</button></div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" v-if="lc" @mousedown.self="lc=null" @keydown.esc.prevent.stop="lc=null">
    <div class="modal mid" role="dialog" aria-modal="true" :aria-label="'Leave card: '+lc.type">
      <div class="modal-head"><h2>{{lc.type}}<span class="small muted" v-if="lc.name"> — {{lc.name}}</span></h2><button class="btn icon ghost" @click="lc=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <label class="field wf-lc-type" v-if="lc.person"><span>Leave type</span><select v-model="lc.type" @change="loadCard(1)"><option v-for="t in cardTypes" :key="t" :value="t">{{t}}</option></select></label>
        <p class="small muted" v-if="ruleOf(lc.type)">{{ruleOf(lc.type)}}</p>
        <div class="callout warn" v-if="lc.error" role="alert"><og-icon name="alert"></og-icon><div>{{lc.error}}</div></div>
        <div class="table-wrap" v-if="lc.rows.length"><table class="db wf-card-tbl"><thead><tr><th>Date</th><th>What happened</th><th class="right">Days</th><th class="right">Balance</th><th>By</th></tr></thead>
          <tbody><tr v-for="r in lc.rows" :key="r.id" class="static"><td class="nowrap">{{when(r.at)}}</td><td>{{eventLabel(r)}}<div class="small muted" v-if="r.note&&r.note!==eventLabel(r)">{{r.note}}</div></td>
            <td class="right num" :class="r.days.charAt(0)==='-'?'wf-minus':'wf-plus'">{{signed(r.days)}}</td><td class="right num">{{num(r.balance)}}</td><td class="small">{{r.by}}</td></tr></tbody></table></div>
        <p class="empty" v-else-if="!lc.busy&&!lc.error">Nothing on this leave card yet.</p>
        <p class="empty" v-if="lc.busy">Loading…</p>
        <div class="pager" v-if="lc.total>lc.page_size"><button class="btn sm" :disabled="lc.page<=1" @click="loadCard(lc.page-1)">Newer</button><span class="small">Page {{lc.page}} of {{Math.ceil(lc.total/lc.page_size)}}</span><button class="btn sm" :disabled="lc.page*lc.page_size>=lc.total" @click="loadCard(lc.page+1)">Older</button></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn" @click="lc=null">Close</button></div>
    </div>
  </div>

  <div class="modal-backdrop" v-if="pm" @mousedown.self="!pm.busy&&(pm=null)" @keydown.esc.prevent.stop="!pm.busy&&(pm=null)">
    <div class="modal wide" role="dialog" aria-modal="true" :aria-label="'Post '+pm.label+' credits'">
      <div class="modal-head"><h2>Post {{pm.label}} credits</h2><button class="btn icon ghost" @click="pm=null" :disabled="pm.busy" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <div class="callout warn" v-if="pm.error" role="alert"><og-icon name="alert"></og-icon><div>{{pm.error}}</div></div>
        <p class="small">Everyone listed earns <b>1.25 days of Vacation Leave and 1.25 days of Sick Leave</b> for {{pm.label}}. Enter exceptions only: days without pay, in half days (CSC Table III), and minutes of tardiness or undertime (CSC Table IV, taken from Vacation Leave). Saved exceptions are kept until the month is posted, also for another HR officer.</p>
        <p class="small warn-text" v-if="pm.missing">{{pm.missing}} balance{{pm.missing===1?' has':'s have'}} no “earnings included up to” month and {{pm.missing===1?'is':'are'}} left out until HR sets it.</p>
        <div class="db-tools wf-tools"><input type="search" v-model="pm.q" @input="pmSoon" placeholder="Find an employee or office…" aria-label="Find an employee or office" :disabled="pm.busy"><span class="small muted">{{pm.due}} due · {{pmCount}} exception{{pmCount===1?'':'s'}} entered</span></div>
        <div class="table-wrap"><table class="db wf-post"><thead><tr><th>Employee</th><th>Office</th><th class="right">Vacation</th><th class="right">Sick</th><th>Days without pay</th><th>Tardiness (minutes)</th><th class="right">Earns</th></tr></thead>
          <tbody><tr v-for="r in pm.rows" :key="r.employee_id" class="static"><td>{{r.name}}</td><td>{{r.office}}</td><td class="right num">{{num(r.vacation)}}</td><td class="right num">{{num(r.sick)}}</td>
            <td><input v-model="pm.adj[r.employee_id].lwop_days" inputmode="decimal" placeholder="0" :disabled="r.self||pm.busy" :aria-label="'Days without pay: '+r.name" :title="r.self?'Another HR officer enters your exceptions':''"></td>
            <td><input v-model="pm.adj[r.employee_id].minutes" inputmode="numeric" placeholder="0" :disabled="r.self||pm.busy" :aria-label="'Tardiness or undertime minutes: '+r.name"></td>
            <td class="right num small">{{earns(r.employee_id)}}<div class="faint" v-if="pm.adj[r.employee_id].by&&(pm.adj[r.employee_id].s_l||pm.adj[r.employee_id].s_m)">saved by {{pm.adj[r.employee_id].by}}</div></td></tr></tbody></table></div>
        <p class="empty" v-if="!pm.rows.length&&!pm.loading">Nobody matches.</p>
        <div class="pager" v-if="pm.matches>pm.page_size"><button class="btn sm" :disabled="pm.page<=1||pm.busy" @click="loadPosting(pm.page-1)">Previous</button><span class="small">Page {{pm.page}} of {{Math.ceil(pm.matches/pm.page_size)}}</span><button class="btn sm" :disabled="pm.page*pm.page_size>=pm.matches||pm.busy" @click="loadPosting(pm.page+1)">Next</button></div>
        <div class="wf-up" v-if="pm.busy||pm.posted"><span>Posted {{pm.posted}} of {{pm.total}}</span><span class="wf-bar"><i :style="{width:pmPct+'%'}"></i></span></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn" @click="pm=null" :disabled="pm.busy">Close</button><button type="button" class="btn" @click="saveOnly" :disabled="pm.busy||pm.loading">Save exceptions</button><button type="button" class="btn primary" @click="postAll" :disabled="pm.busy||pm.loading">{{pm.busy?'Posting…':'Post '+pm.label}}</button></div>
    </div>
  </div>

  <div class="modal-backdrop" v-if="tg" @mousedown.self="tg=null" @keydown.esc.prevent.stop="tg=null">
    <div class="modal mid" role="dialog" aria-modal="true" aria-label="Approve together">
      <div class="modal-head"><h2>Approve together</h2><button class="btn icon ghost" @click="tg=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="sendTogether" novalidate>
        <div class="callout warn" v-if="tg.error" role="alert"><og-icon name="alert"></og-icon><div>{{tg.error}}</div></div>
        <p>One Travel Order with one number for <b>{{tg.ids.length}} requests</b> and <b>{{tg.total}} travellers</b>. It prints the purpose of {{tg.mainRef}}, the first one you ticked:</p>
        <blockquote class="wf-tg-quote">{{tg.sentence}}</blockquote>
        <p class="small muted">Every request is checked as if approved alone; if one cannot be approved, none is. The order is emailed once to every traveller and filer.</p>
        <label class="field"><span>Travel Order No. <span class="hint">optional</span></span><input v-model="tg.order_no" maxlength="40" placeholder="e.g. 12-001-A"><span class="hint">Printed and signed on the one Travel Order. Leave blank for the automatic number.</span></label>
        <label class="field"><span>Remarks (optional)</span><textarea v-model="tg.remarks" rows="3" maxlength="1500"></textarea></label>
        <div class="field">
          <label class="check" v-if="init.signature.has"><input type="checkbox" v-model="tg.use_esig"> Print my eSignature image on the form <span class="small faint">(an image, not a digital signature)</span></label>
          <p class="small faint" v-else>You have no eSignature image: the signature space stays empty for you to sign by hand on the printed form.</p></div>
        <div class="modal-foot"><button type="button" class="btn" @click="tg=null">Close</button><button class="btn primary" :disabled="tg.busy">{{tg.busy?'Working…':'Approve together'}}</button></div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" v-if="act" @mousedown.self="act=null" @keydown.esc.prevent.stop="act=null">
    <div class="modal mid" role="dialog" aria-modal="true" :aria-label="act.title">
      <div class="modal-head"><h2>{{act.title}}</h2><button class="btn icon ghost" @click="act=null" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="sendAct" novalidate>
        <div class="callout warn" v-if="act.error" role="alert"><og-icon name="alert"></og-icon><div>{{act.error}}</div></div>
        <p class="small muted">{{act.help}}</p>
        <label class="field" v-if="act.remarks"><span>{{act.remarks}}</span><textarea v-model="act.text" rows="3" maxlength="1500" autofocus></textarea></label>
        <div class="modal-foot"><button type="button" class="btn" @click="act=null">Close</button><button class="btn" :class="act.cls||'primary'" :disabled="act.busy">{{act.busy?'Working…':act.button}}</button></div>
      </form>
    </div>
  </div>
</div>`;

const component = {
  props: {kind:{type:String, required:true}, csrf:{type:String, default:''}, openId:{type:Number, default:0}, mode:{type:String, default:'file'}, startTab:{type:String, default:'queue'}},   // v4.7.2: mode 'approve' = the Approvals module
  emits: ['toast', 'fail', 'go', 'changed', 'consumed'],
  data() {
    return {GROUPS, init:null, screen:'home', tab:'mine', busy:false, counts:{}, list:{rows:[], total:0, page:1, page_size:15, group:'all', q:'', busy:false}, queue:{rows:[], busy:false},
      bal:{rows:[], q:'', busy:false, waiting:[]}, nob:{rows:[], total:0, page:1, page_size:20, q:'', busy:false}, nobTimer:null, d:null, detailError:'', f:null, formError:'', files:[], ups:[], upKind:'itinerary', daysTouched:false, suggested:0,
      dec:null, bf:null, act:null, sigError:'', sigStamp:Date.now(), credit_types:[], timer:null, balTimer:null, bfTimer:null, serial:0,
      lc:null, pm:null, pmTimer:null, yearBusy:false, YEARLY_TYPES,
      places:{provinces:null, cities:{}, barangays:{}}, sending:false, sendNote:'', sendBad:false,
      fund:{offices:[], source:'', loaded:false}, fundNote:'',
      tv:{people:[], office:'', source:'', sub:false, q:'', busy:false, error:'', key:'', names:{}}, ot:{q:'', hits:[], busy:false, done:false, error:'', pick:null, seq:0}, tick:{key:'', ids:[]}, tg:null, itSign:null, itReuse:null};   // v4.3.0: the travellers of a group request; the Governor's ticks   // v4.2.0: the offices offered as Source of fund (loaded once per page)
  },
  computed: {
    creditsOnly() { return this.mode === 'approve' && this.startTab === 'balances'; },   // v5.5.0: the Leave Credits card (HR): balances only
    sequence() { const l = (this.init && this.init.labels.stages) || {}; return CHAIN[this.kind].map(x => l[x] || x).join(' → '); },   // always shown (the page heading's own sentence is hidden in compact mode)
    isApprover() { return !!(this.init && this.init.approver.stages.length); },
    placesOk() { return !!(this.init && this.init.places_ok); },
    /** v4.1.1: the Travel Order's first sentence, as it will be printed. */
    orderSentence() {
      const f = this.f; if (!f || this.kind !== 'travel') return '';
      const to = this.placesOk ? this.placeText('to') : (f.to_abroad ? [f.to_city, f.to_country].map(x => (x || '').trim()).filter(Boolean).join(', ') : (f.travel_to || '').trim());
      const dates = toDates(f.date_from, f.date_to), purpose = toPurpose(f.purpose || '');
      if (!to || !dates || !purpose) return '';
      return 'You are hereby authorized to travel to ' + to + ' on ' + dates + ', to ' + purpose + '.';
    },
    deliveryNote() {
      const v = this.init && this.init.delivery; if (!v) return '';
      if (this.f && this.f.travel_mode === 'group' && v.mail_on) return 'The Travel Order will be emailed to every traveller with an email address in HRMIS, and to you, when the Governor approves.';   // v4.3.0
      if (!v.email) return 'HRMIS has no email address for you. The Travel Order will still be here to print.';
      if (!v.mail_on) return 'Email is switched off. The Travel Order will be here to print.';
      return 'Your Travel Order will be emailed to ' + v.email + ' when the Governor approves.';
    },
    problem() { const p = this.init && this.init.route_problems; return p && p.length ? 'You cannot submit yet: ' + p.join(' ') : ''; },
    summary() { const p = this.d && this.d.payload || {}; if (this.kind === 'leave') { return ((p.leave_types || []).join(', ') || 'Leave') + ' · ' + num(p.working_days || '0') + ' day(s) · ' + range(this.d.date_from, this.d.date_to); } return (p.title_activity || 'Official travel') + (p.travel_to ? ' · ' + p.travel_to : '') + ' · ' + range(this.d.date_from, this.d.date_to); },
    cert() { return this.d && this.d.certification && Object.keys(this.d.certification).length ? this.d.certification : null; },
    requested() { return this.d ? Number((this.d.payload || {}).amount || 0) : 0; },
    rows() {
      const p = this.d.payload || {}, r = [];
      const add = (k, v) => { if (v !== undefined && v !== null && String(v).trim() !== '') r.push([k, String(v)]); };
      if (this.d.owner) add('Applicant', this.d.owner.name + (this.d.owner.position ? ' · ' + this.d.owner.position : ''));
      if (this.d.filed_by) add('Filed by', this.d.filed_by.name + (this.d.filed_by.position ? ', ' + this.d.filed_by.position : ''));   // v4.14.1: Someone else
      if (this.kind === 'leave') {
        add('Type of leave', (p.leave_types || []).join(', ')); add('Other leave', p.other_leave);
        add('Inclusive dates', range(this.d.date_from, this.d.date_to)); add('Working days applied for', num(p.working_days));
        add('Details', (p.details || []).map(x => DETAIL_LABEL[x] || x).join('; '));
        add('Within the Philippines', p.within_location); add('Abroad', p.abroad_location); add('In hospital (illness)', p.hospital_illness); add('Out-patient (illness)', p.outpatient_illness); add('Special leave for women (illness)', p.women_illness);
        add('Commutation', p.commutation ? 'Requested' : 'Not requested'); add('Contact number', p.contact); add('Monthly salary', p.salary ? 'PHP ' + money(p.salary) : '');
        if (p.recommendation) add('Department Head’s recommendation', p.recommendation === 'approve' ? 'For approval' : 'For disapproval');
      } else {
        add('Title of activity', p.title_activity); add('Travelling from', p.travel_from); add('Destination', p.travel_to); add('Inclusive dates', range(this.d.date_from, this.d.date_to));
        add('Reason for travel', p.reason_for_travel); add('Purpose', p.purpose); add('Contact number', p.contact);
        add('Amount requested', Number(p.amount || 0) > 0 ? 'PHP ' + money(p.amount) : 'No expense charged'); add('Source of fund', p.source_of_fund_office_name);
        if (p.head) add('Approved by Department Head', p.head.name + (p.head.designation ? ', ' + p.head.designation : ''));
        if (p.budget) add('Funds checked', 'PHP ' + money(p.budget.balance) + ' available · ' + (p.budget.name || '') + ' · ' + date(p.budget.date));
      }
      add('Filed', date(p.filing_date));
      return r;
    },
    steps() {
      const d = this.d, chain = CHAIN[this.kind], labels = (this.init && this.init.labels.stages) || {};
      const active = ['submitted', 'pending_approval', 'cancel_pending'].includes(d.status);
      const idx = chain.indexOf(d.status === 'cancel_pending' ? 'governor' : d.stage);
      return chain.map((s, i) => {
        let state = 'todo', text = '';
        if (d.status === 'approved') { state = 'done'; text = 'Done'; }
        else if (active) {
          if (i < idx) { state = 'done'; text = 'Done'; }
          else if (i === idx) { state = 'now'; text = d.status === 'cancel_pending' ? 'Reviewing the cancellation' : 'Waiting'; }
          else text = 'Not reached';
        }
        return {key:s, label:labels[s] || s, state, text};
      });
    },
    eligibleExtra() {
      if (!this.d || !this.d.credits || !this.d.payload) return [];
      const p = this.d.payload, from = this.d.date_from, to = this.d.date_to, cr = this.d.credits, types = p.leave_types || [];
      const list = (cr.additional || []).filter(c => types.includes(c.type) && (c.type !== 'Others' || String(c.name).trim().toLowerCase() === String(p.other_leave || '').trim().toLowerCase()) && from >= c.valid_from && (!c.valid_to || to <= c.valid_to));
      // v4.1.0: a yearly credit of the request's year that is not posted yet for this employee (this year or later) is posted when HR certifies
      const y = String(from).slice(0, 4), today = this.init ? this.init.today : '';
      if (y >= String(today).slice(0, 4) && String(to).slice(0, 4) === y) for (const t of types) {
        if (!YEARLY_TYPES.includes(t) || (cr.additional || []).some(c => c.type === t && c.scope === 'annual' && String(c.reference) === y)) continue;
        if (t === 'Solo Parent Leave' && !(cr.solo_parent_until && cr.solo_parent_until >= y + '-01-01')) continue;
        list.push({id:'yearly:' + t, type:t, name:t, reference:y, balance:YEARLY_DAYS[t], virtual:true});
      }
      return list;
    },
    credEarned() { return ((this.init && this.init.my_credits) || []).filter(c => c.kind === 'earned'); },
    credYearly() { return ((this.init && this.init.my_credits) || []).filter(c => c.kind === 'yearly'); },
    credEvents() { return ((this.init && this.init.my_credits) || []).filter(c => c.kind === 'event'); },
    credYear() { const y = this.credYearly[0]; return (y && y.year) || String(this.init ? this.init.today : '').slice(0, 4); },
    posting() { return (this.init && this.init.posting) || null; },
    eventTypes() { return this.credit_types.filter(t => t.scope !== 'annual'); },
    cardTypes() { return ((this.init && this.init.leave_rules) || []).map(r => r.type).concat(['Others']); },
    bfRows() { const b = this.bf; if (!b) return []; return b.additional.filter(r => !(r.id && r.scope === 'annual' && YEARLY_TYPES.includes(r.type) && String(r.reference) === b.year)); },   // this year's yearly rows have their own textboxes
    pmCount() { const m = this.pm; return m ? Object.values(m.adj).filter(a => units(a.lwop_days) > 0 || (parseInt(a.minutes || '0', 10) || 0) > 0).length : 0; },
    pmPct() { const m = this.pm; return m && m.total ? Math.min(100, Math.round(m.posted * 100 / m.total)) : 0; },
    /** The CSC filing rules this application does not meet (the server keeps the same notes with the request for HR); they never block. */
    formWarnings() {
      const f = this.f, i = this.init;
      if (!f || this.kind !== 'leave' || !i || !f.date_from || !/^\d{4}-\d{2}-\d{2}$/.test(f.date_from)) return [];
      const t = f.leave_types || [], has = x => t.includes(x), ahead = daysAhead(f.date_from, i.today), days = units(f.working_days), c = i.credits, w = [];
      if (has('Vacation Leave') && ahead < 5) w.push('Vacation Leave should be filed at least 5 days before it starts (CSC). HR decides whether to allow it.');
      if (has('Special Privilege Leave') && ahead < 7) w.push('Special Privilege Leave should be filed at least 1 week ahead, except in emergencies.');
      if (has('Wellness Leave') && days > 3000) w.push('Wellness Leave may be taken for at most 3 days in a row.');
      if (has('Wellness Leave') && ahead < 5) w.push('Wellness Leave should be filed at least 5 days ahead, except in emergencies.');
      if (has('Solo Parent Leave') && !(c && c.solo_parent_until && c.solo_parent_until >= f.date_from)) w.push('Solo Parent Leave needs an updated Solo Parent ID on file with HR for these dates.');
      if (has('Solo Parent Leave') && ahead < 5) w.push('Solo Parent Leave should be filed 5 days ahead when possible.');
      if (has('Sick Leave') && days > 5000 && !this.files.some(x => x.kind === 'support')) w.push('Sick Leave of more than 5 days needs a medical certificate: attach it to this request.');
      if (has('Maternity Leave') && ahead < 30) w.push('Maternity Leave should be filed 30 days ahead whenever possible.');
      if (t.length === 1 && c) {
        const r = (i.my_credits || []).find(x => x.type === t[0]);
        if (r && r.available !== null) { let a = units(r.available); if (t[0] === 'Sick Leave') a += units(c.vacation);
          if (days > a) w.push('You asked for ' + num(dec3(days)) + ' days of ' + t[0] + ' but ' + num(dec3(a)) + ' ' + (t[0] === 'Sick Leave' ? 'Sick and Vacation Leave days are' : 'are') + ' available: the extra days may be without pay.'); }
      }
      return w;
    },
    paid() { const x = this.dec; if (!x || x.key !== 'certify') return 0; return units(x.vl) + units(x.sl) + Object.values(x.extra).reduce((a, v) => a + units(v), 0); },
    unpaid() { return this.d && this.d.payload ? units(this.d.payload.working_days) - this.paid : 0; },
    /* v4.8.1: the Itinerary of Travel (one row per entry) */
    itCfg() { return (this.init && this.init.itinerary) || {modes:[], dte:{daily:'2200.00', lodging:'1100.00', meals:'660.00', incidental:'440.00', basis:'EO No. 77, s. 2019'}, max_rows:150}; },
    itModes() { return this.itCfg.modes; },
    itMaxRows() { return this.itCfg.max_rows || 150; },
    itBasis() { return this.itCfg.dte.basis; },
    itDates() {
      const f = this.f; if (!f || this.kind !== 'travel' || !f.date_from || !f.date_to || f.date_to < f.date_from) return [];
      const out = []; for (let d = new Date(f.date_from + 'T00:00:00Z'); out.length < 62; d.setUTCDate(d.getUTCDate() + 1)) { const s = d.toISOString().slice(0, 10); if (s > f.date_to) break; out.push(s); }
      return out;
    },
    itNextDate() { const f = this.f; if (!f || !f.itinerary) return ''; const rows = f.itinerary.rows, last = rows.length ? rows[rows.length - 1].date : ''; if (!last) return this.itDates[0] || ''; const i = this.itDates.indexOf(last); return i >= 0 && i + 1 < this.itDates.length ? this.itDates[i + 1] : ''; },
    itOutside() { const f = this.f; return !!(f && f.itinerary && f.itinerary.rows.some(r => r.date && !this.itInRange(r.date))); },
    itPeople() {
      const f = this.f; if (!f || this.kind !== 'travel') return [];
      const me = {key:'me', name:(this.init && this.init.me.name) || 'Me', position:(this.init && this.init.me.position) || ''};
      if (f.travel_mode === 'other') return this.ot.pick ? [{key:String(this.ot.pick.hrmis_id), name:this.ot.pick.name, position:this.ot.pick.position || ''}] : [];   // v4.14.0
      if (f.travel_mode !== 'group') return [me];
      return (f.self_travels ? [me] : []).concat(this.tvChosen.map(p => ({key:String(p.hrmis_id), name:p.name, position:p.position || ''})));
    },
    itPeopleKey() { return this.itPeople.map(p => p.key).join('|'); },
    itCount() { return this.f && this.f.travel_mode === 'group' ? Math.max(1, this.tvCount) : 1; },   // Someone else: one traveller
    itPerC() { return this.f && this.f.itinerary ? this.f.itinerary.rows.reduce((a, r) => a + this.itRowC(r), 0) : 0; },
    itTotalC() { return this.itPerC * this.itCount; },
    itLegacy() { const p = this.d && this.d.payload; return !!(this.f && this.f.id && p && Number(p.amount || 0) > 0 && !this.itRowsOf(p.itinerary).length && !this.itPerC); },
    itWarnings() {
      const f = this.f; if (!f || !f.itinerary) return [];
      const r = this.itCfg.dte, parts = {incidental:'incidental expenses', meals:'meal allowance', lodging:'lodging'}, by = {}, w = [];
      for (const row of f.itinerary.rows) { if (!row.date) continue; const s = by[row.date] = by[row.date] || {incidental:0, meals:0, lodging:0}; for (const k in parts) s[k] += this.itC(row[k]); }
      for (const date of Object.keys(by).sort()) {
        const back = date === f.date_to && f.date_to !== f.date_from;
        for (const k in parts) {
          const v = by[date][k], cap = back && k === 'lodging' ? 0 : this.itC(r[k]);
          if (v > cap) w.push(cap === 0 ? this.itShort(date) + ': lodging is claimed on the day of return (' + r.basis + ' allows only meals and incidental expenses on that day).'
            : this.itShort(date) + ': ' + parts[k] + ' PHP ' + money(v / 100) + ' is above PHP ' + money(cap / 100) + ' a day.');
        }
      }
      return w;
    },
    itHas() { return !!(this.d && this.d.payload && this.itRowsOf(this.d.payload.itinerary).length); },
    itReuseRows() { return this.itReuse ? (this.itReuse.rows || []).filter(x => !this.f || x.id !== this.f.id) : []; },
    itReuseHits() { const q = this.itReuse ? this.itReuse.q.trim().toLowerCase() : ''; return this.itReuseRows.filter(x => !q || (x.title + ' ' + x.to + ' ' + x.ref).toLowerCase().includes(q)); },
    itReusePick() { return this.itReuse && this.itReuse.pick ? this.itReuseRows.find(x => x.id === this.itReuse.pick) || null : null; },
    /** The picked trip's rows moved to the new dates (same day offset from the first day). */
    itReuseMapped() {
      const x = this.itReusePick; if (!x || !this.f || !this.f.date_from) return [];
      const day = s => Math.round(Date.parse(s + 'T00:00:00Z') / 86400000), shift = day(this.f.date_from) - day(x.date_from);
      return x.rows.map(r => ({...r, date:r.date ? new Date((day(r.date) + shift) * 86400000).toISOString().slice(0, 10) : ''}));
    },
    itReuseOutside() { return this.itReuseMapped.filter(r => r.date && !this.itInRange(r.date)).length; },
    itViewRows() { return this.itHas ? this.itRowsOf(this.d.payload.itinerary) : []; },
    /* v4.8.2: who can sign the itinerary with their P12: the filer, a head of office, the Governor (the server checks the exact line) */
    itCanSign() { const i = this.init; if (!i || !i.certificate || !this.d) return false; return !!(this.d.mine || (i.approver.stages || []).includes('governor') || (i.approver.headOf || []).length); },
    itSignRole() { const i = this.init; if (this.d && this.d.mine) return 'Prepared by'; if (i && (i.approver.stages || []).includes('governor') && !(i.approver.headOf || []).length) return 'Approved by'; return 'I certify / Approved by'; },
    /* v4.3.0: group travel */
    tvHits() { const q = this.tv.q.trim().toLowerCase(); return this.tv.people.filter(p => !p.me && (!q || (p.name + ' ' + p.position).toLowerCase().includes(q))); },
    tvChosen() { if (!this.f) return []; const by = {}; for (const p of this.tv.people) by[p.hrmis_id] = p; return (this.f.travellers || []).map(h => by[h] || {hrmis_id:h, name:this.tv.names[h] || h, position:'', busy:[]}); },
    tvCount() { return this.f ? (this.f.travellers || []).length + (this.f.self_travels ? 1 : 0) : 0; },
    tvWarnings() {
      if (!this.f || this.f.travel_mode !== 'group') return [];
      const me = this.tv.people.find(p => p.me), list = (this.f.self_travels && me ? [me] : []).concat(this.tvChosen);
      return list.flatMap(p => (p.busy || []).map(b => p.name + ' is also on ' + b.ref + ' (' + b.dates + ')'));
    },
    queueBlocks() {   // requests at the Governor step for the same trip (two or more) are shown together
      const by = {}; for (const r of this.queue.rows) if (r.group_key) (by[r.group_key] = by[r.group_key] || []).push(r);
      const out = [], seen = new Set();
      for (const r of this.queue.rows) {
        const g = r.group_key ? by[r.group_key] : null;
        if (g && g.length > 1) { if (seen.has(r.group_key)) continue; seen.add(r.group_key); out.push({type:'trip', key:r.group_key, label:r.group_label, rows:g, travellers:g.reduce((n, x) => n + (x.travellers || 1), 0)}); }
        else out.push({type:'row', row:r});
      }
      return out;
    },
  },
  watch: {
    openId: {immediate:true, handler(id) { if (id > 0) { this.$emit('consumed'); if (this.mode === 'approve') this.fromInbox = true; this.$nextTick(() => this.open(id)); } }},
    kind() { this.reset(); this.start(); },
    'f.date_from'() { if (this.f && this.f.travel_mode === 'group') this.tvLoad(false); this.itSync(); },
    'f.date_to'() { if (this.f && this.f.travel_mode === 'group') this.tvLoad(false); this.itSync(); },
    itPeopleKey() { this.itSyncPeople(); },
  },
  created() { this.start(); },
  methods: {
    date, range, when, money, num, dec3, monthLabel,
    /* ------------------------------------------------------------- v4.8.1: the Itinerary of Travel (one row per entry) */
    itC(v) { const t = String(v == null ? '' : v).replace(/[,\s]/g, ''); if (!/^\d+(\.\d{0,2})?$/.test(t)) return 0; const [a, b = ''] = t.split('.'); return Number(a) * 100 + Number((b + '00').slice(0, 2)); },
    itRowC(r) { return this.itC(r.transport) + this.itC(r.incidental) + this.itC(r.meals) + this.itC(r.lodging); },
    itKey() { return 'k' + Math.random().toString(36).slice(2, 10); },
    itRow(x = {}) { const z = v => Number(v || 0) > 0 ? String(v) : ''; return {k:this.itKey(), date:x.date || '', place:x.place || '', dep:x.dep || '', arr:x.arr || '', mode:x.mode || '', transport:z(x.transport), incidental:z(x.incidental), meals:z(x.meals), lodging:z(x.lodging)}; },
    /** The stored rows (a v4.8.0 draft kept days of legs: read as rows, the daily expenses on the day's last row). */
    itRowsOf(it) {
      if (!it || typeof it !== 'object') return [];
      if (Array.isArray(it.rows)) return it.rows;
      const out = [];
      for (const d of (it.days || [])) { const legs = (d.legs && d.legs.length) ? d.legs : [{}], x = d.dte || {};
        legs.forEach((l, i) => { const last = i === legs.length - 1; out.push({date:d.date, place:(l.from && l.to) ? l.from + ' to ' + l.to : (l.from || l.to || ''), dep:l.dep || '', arr:l.arr || '', mode:l.mode || '', transport:l.fare || '', incidental:last ? x.incidental : '', meals:last ? x.meals : '', lodging:last ? x.lodging : ''}); }); }
      return out;
    },
    itClone(it) {
      const x = it && typeof it === 'object' ? it : {};
      const people = {}; for (const [k, p] of Object.entries(x.people || {})) people[k] = {sg:(p && p.sg) || '', residence:(p && p.residence) || ''};
      return {station:x.station || 'Romblon, Romblon', people, rows:this.itRowsOf(x).map(r => this.itRow(r))};
    },
    /** What is sent: no row keys, only the current travellers. */
    itOut() {
      const it = this.f.itinerary, people = {};
      for (const p of this.itPeople) if (it.people[p.key]) people[p.key] = {sg:it.people[p.key].sg, residence:it.people[p.key].residence};
      return {station:it.station, people, rows:it.rows.map(r => ({date:r.date, place:r.place, dep:r.dep, arr:r.arr, mode:r.mode, transport:r.transport, incidental:r.incidental, meals:r.meals, lodging:r.lodging}))};
    },
    /** The first row appears once the dates are chosen; rows are never removed by a change of dates (they are marked instead). */
    itSync() {
      const f = this.f; if (!f || this.kind !== 'travel') return;
      if (!f.itinerary) f.itinerary = this.itClone(null);
      if (!f.itinerary.rows.length && this.itDates.length) f.itinerary.rows.push(this.itRow({date:this.itDates[0], ...this.itDefaults(this.itDates[0])}));
      this.itSyncPeople();
    },
    itSyncPeople() { const f = this.f; if (!f || !f.itinerary) return; for (const p of this.itPeople) if (!f.itinerary.people[p.key]) f.itinerary.people[p.key] = {sg:'', residence:''}; },
    /** The daily expenses a new row starts with: the rate on the first row of a date, nothing on further rows of that date; no lodging on the day of return. */
    itDefaults(date) {
      const f = this.f, r = this.itCfg.dte;
      if (!date || (f.itinerary && f.itinerary.rows.some(x => x.date === date && (this.itC(x.incidental) || this.itC(x.meals) || this.itC(x.lodging))))) return {};
      return {incidental:r.incidental, meals:r.meals, lodging:this.itReturnDay(date) ? '' : r.lodging};
    },
    itAddRow(nextDay) {
      const rows = this.f.itinerary.rows; if (rows.length >= this.itMaxRows) return;
      const date = nextDay ? this.itNextDate : (rows.length ? rows[rows.length - 1].date : (this.itDates[0] || ''));
      if (nextDay && !date) return;
      rows.push(this.itRow({date, ...this.itDefaults(date)}));
    },
    itInRange(s) { return !!this.f && s >= this.f.date_from && s <= this.f.date_to; },
    itShort(s) { const d = new Date(s + 'T00:00:00Z'); return isNaN(d) ? '' : d.toLocaleDateString('en-PH', {timeZone:'UTC', month:'short', day:'numeric'}); },
    itReturnDay(s) { const f = this.f; return !!f && s === f.date_to && f.date_to !== f.date_from; },
    itTime(t) { const m = String(t || '').match(/^(\d{2}):(\d{2})$/); if (!m) return ''; const h = +m[1]; return ((h % 12) || 12) + ':' + m[2] + (h < 12 ? ' AM' : ' PM'); },
    itAmt(c) { return c > 0 ? money(c / 100) : ''; },
    async itReuseOpen() {
      this.itReuse = {busy:true, rows:[], error:'', q:'', pick:0, mode:'replace'};
      try { const r = await this.call('itineraries', {quiet:true}); if (this.itReuse) { this.itReuse.rows = r.rows || []; const first = this.itReuseRows[0]; if (first) this.itReuse.pick = first.id; } }
      catch (e) { if (this.itReuse) this.itReuse.error = e.message; } finally { if (this.itReuse) this.itReuse.busy = false; }
    },
    itReuseApply() {
      const x = this.itReusePick, it = this.f && this.f.itinerary; if (!x || !it) return;
      const used = it.rows.some(r => r.place || r.mode || this.itRowC(r));
      const rows = this.itReuseMapped.map(r => this.itRow(r));
      it.rows = (used && this.itReuse.mode === 'add' ? it.rows.concat(rows) : rows).slice(0, this.itMaxRows);
      if (x.station && (!used || this.itReuse.mode === 'replace' || !it.station)) it.station = x.station;
      const me = it.people.me; if (me) { if (!me.sg && x.me.sg) me.sg = x.me.sg; if (!me.residence && x.me.residence) me.residence = x.me.residence; }
      const out = this.itReuseOutside;
      this.itReuse = null;
      this.$emit('toast', 'Itinerary of ' + x.ref + ' copied' + (out ? ': ' + out + ' row(s) fall after your return date.' : '. Check the times and amounts before you submit.'));
    },
    itSignOpen() { this.itSign = {pw:''}; this.$nextTick(() => this.$refs.itPw && this.$refs.itPw.focus()); },
    /** Posts the password to travel/itinerary_pdf.php in a new tab (the signed PDF, or the reason it was not made). */
    itSignGo() {
      if (!this.itSign || !this.itSign.pw || !this.d) return;
      const form = document.createElement('form');
      form.method = 'POST'; form.action = 'travel/itinerary_pdf.php'; form.target = '_blank'; form.style.display = 'none';
      for (const [k, v] of [['csrf', this.csrf], ['id', String(this.d.id)], ['password', this.itSign.pw]]) { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; form.appendChild(i); }
      document.body.appendChild(form); form.submit(); form.remove();
      this.itSign = null;
    },
    signed(v) { const t = num(v); return t.charAt(0) === '-' ? '−' + t.slice(1) : '+' + t; },
    /** One mark per day of a yearly credit: filled for days left, half for a half day, empty for days used (none above 10 days). */
    pips(c) { const tot = units(c.total) / 1000, av = units(c.available) / 1000; if (!(tot > 0) || tot > 10) return []; const o = []; for (let k = 0; k < Math.ceil(tot); k++) o.push(av >= k + 1 ? 'on' : (av > k ? 'half' : 'off')); return o; },
    ruleOf(t) { const r = ((this.init && this.init.leave_rules) || []).find(x => x.type === t); return r ? r.rule : ''; },
    availText(t) {
      const r = ((this.init && this.init.my_credits) || []).find(x => x.type === t);
      if (!r) return 'as granted by HR';
      if (r.available !== null) return num(r.available) + ' days available';
      if (r.kind === 'event') return 'granted by HR when you file';
      if (!r.eligible) return 'needs an updated Solo Parent ID on file with HR';
      return this.init.credits ? 'none' : 'HR has not entered your balance yet';
    },
    eventLabel(r) {
      const ref = r.request_ref ? ' (' + r.request_ref + ')' : '';
      return {opening:'Opening balance', earned:'Earned' + (r.period ? ' for ' + monthLabel(r.period) : ''), tardiness:'Tardiness or undertime' + (r.period ? ' in ' + monthLabel(r.period) : ''), yearly:'Yearly credit for ' + (r.period || r.reference),
        lapsed:'Lapsed: not used in ' + r.reference, granted:'Granted by HR', adjusted:'Corrected by HR', used:'Leave used' + ref, restored:'Given back: cancellation approved' + ref}[r.event] || r.event;
    },
    /* ------------------------------------------------------------- v4.1.0 the leave card (your own, or HR: anyone's) */
    openCard(type, person = '', name = '') { this.lc = {type, person, name, rows:[], total:0, page:1, page_size:50, busy:false, error:''}; this.loadCard(1); },
    async loadCard(page) {
      const c = this.lc; if (!c) return; c.busy = true; c.error = '';
      try { const r = await this.call('ledger', {params:{type:c.type, page, ...(c.person ? {person:c.person} : {})}, quiet:true}); if (this.lc !== c) return; Object.assign(c, {rows:r.rows, total:r.total, page:r.page, page_size:r.page_size}); }
      catch (e) { c.error = e.message; } finally { c.busy = false; }
    },
    /* ------------------------------------------------------------- v4.1.0 monthly posting (HR) */
    async openPosting() {
      const p = this.posting; if (!p || !p.due) return;
      this.pm = {period:p.due, label:p.due_label, q:'', rows:[], adj:{}, page:1, page_size:20, matches:0, due:0, total:0, posted:0, missing:0, busy:false, loading:true, error:''};
      await this.loadPosting(1);
    },
    async loadPosting(page) {
      const m = this.pm; if (!m) return; m.loading = true; m.error = '';
      try {
        const r = await this.call('post_preview', {params:{period:m.period, q:m.q.trim(), page}, quiet:true}); if (this.pm !== m) return;
        for (const x of r.rows) if (!m.adj[x.employee_id]) { const l = x.lwop_days && x.lwop_days !== '0' ? x.lwop_days : '', mi = x.minutes ? String(x.minutes) : ''; m.adj[x.employee_id] = {lwop_days:l, minutes:mi, s_l:l, s_m:mi, by:x.exception_by || ''}; }
        Object.assign(m, {rows:r.rows, page:r.page, page_size:r.page_size, matches:r.matches, due:r.due_total, missing:r.missing_month});
        if (!m.total) { m.total = r.due_total + r.posted_total; m.posted = r.posted_total; }
      } catch (e) { m.error = e.message; } finally { m.loading = false; }
    },
    pmSoon() { clearTimeout(this.pmTimer); this.pmTimer = setTimeout(() => this.loadPosting(1), 300); },
    earns(id) {
      const a = this.pm && this.pm.adj[id]; if (!a) return '+1.25';
      const u = units(a.lwop_days), m = parseInt(a.minutes || '0', 10) || 0;
      if (u < 0 || u > 30000 || u % 500 !== 0) return 'half days, 0 to 30';
      let t = '+' + num(dec3(CSC_LWOP[u / 500]));
      if (m > 0 && m <= 9999) t += ' −' + num(dec3(Math.floor(m / 60) * 125 + CSC_MIN[m % 60])) + ' VL';
      return t;
    },
    /** The exceptions typed or changed since they were last saved go to the server first (100 at a time), so another HR officer or a later visit keeps them. */
    async saveExceptions() {
      const m = this.pm; const dirty = Object.entries(m.adj).filter(([, a]) => String(a.lwop_days).trim() !== a.s_l || String(a.minutes).trim() !== a.s_m);
      for (let i = 0; i < dirty.length; i += 100) {
        const part = dirty.slice(i, i + 100);
        await this.call('post_exceptions', {method:'POST', body:{period:m.period, exceptions:part.map(([employee_id, a]) => ({employee_id, lwop_days:String(a.lwop_days).trim() || '0', minutes:String(a.minutes).trim() || '0'}))}, quiet:true});
        for (const [, a] of part) { a.s_l = String(a.lwop_days).trim(); a.s_m = String(a.minutes).trim(); a.by = (this.init.me || {}).name || a.by; }
      }
      return dirty.length;
    },
    async saveOnly() { const m = this.pm; m.error = ''; m.busy = true; try { const n = await this.saveExceptions(); this.$emit('toast', n ? 'Exceptions saved. They are applied when the month is posted.' : 'Nothing new to save.'); } catch (e) { m.error = e.message; } finally { m.busy = false; } },
    async postAll() {
      const m = this.pm; m.error = ''; m.busy = true;
      try {
        await this.saveExceptions();
        for (let guard = 0; guard < 500; guard++) {
          const r = await this.call('post_run', {method:'POST', body:{period:m.period}, quiet:true});
          m.posted += r.posted;
          if (r.done) { this.$emit('toast', r.label + ' credits posted.'); this.pm = null; break; }
          if (!r.posted) throw Error('Nothing more could be posted. Reload the page and look at the balances.');
        }
        this.loadBalances(1); await this.refreshInit();
      } catch (e) { m.error = e.message; } finally { m.busy = false; }
    },
    async finishYear() {
      this.yearBusy = true;
      try { for (let g = 0; g < 200; g++) { const i = await this.call('init', {quiet:true}); this.init = i; if (!i.posting || !i.posting.year || i.posting.year.done) break; } this.loadBalances(1); }
      catch (e) { this.$emit('fail', e); } finally { this.yearBusy = false; }
    },
    tagOf(s) { return TAG[s] || 'received'; },
    decisionOf(x) {
      const d = this.d || {};
      if (d.status === 'cancel_pending') return (d.payload && d.payload.removal ? REMOVAL_DECISION : CANCEL_DECISION)[x] || {label:x, cls:''};   // v4.3.0: a removal of a traveller
      const base = (DECISION[this.kind] || {})[x] || {label:x, cls:''};
      const stage = d.stage;
      const merge = d.can && (x === 'approve' || x === 'certify') ? (d.can.merge_next || []) : [];   // v4.14.0: this person also holds the next step(s)
      if (merge.includes('governor') && x === 'approve') return {label:this.kind === 'travel' ? 'Approve and issue Travel Order' : 'Approve (also as Provincial Governor)', cls:'primary'};
      if (merge.includes('pbo') && x === 'approve') return {label:'Approve and record the budget check', cls:'primary'};
      if (this.kind === 'leave' && stage === 'head') { if (x === 'approve') return {label:'Recommend approval', cls:'primary'}; if (x === 'decline') return {label:'Recommend disapproval', cls:'danger'}; }
      if (this.kind === 'leave' && stage === 'governor' && x === 'decline') return {label:'Disapprove', cls:'danger'};
      if (this.kind === 'travel' && stage === 'head' && x === 'approve') return {label:'Approve and forward to the Budget Officer', cls:'primary'};
      if (this.kind === 'travel' && stage === 'pbo' && x === 'approve') return {label:'Funds available — approve', cls:'primary'};
      if (this.kind === 'travel' && stage === 'governor' && x === 'approve') return {label:'Approve and issue Travel Order', cls:'primary'};
      return base;
    },
    fileKind(k) { return {support:'Supporting document', itinerary:'Itinerary', travel_order:'Travel order of another office'}[k] || k; },
    signatureNote(s) { return s === 'image' ? 'Signed with an eSignature image of the Governor (an image, not a digital signature).' : s === 'wet' ? 'Signed by hand on the printed copy.' : 'No signature was applied in PGR-WORKSPACE: the Governor signs the printed copy by hand.'; },
    scopeOf(t) { const c = this.credit_types.find(x => x.type === t); return c ? c.scope : 'manual'; },
    printUrl(doc) { return this.kind + '/print.php?id=' + this.d.id + (this.kind === 'travel' ? '&doc=' + doc : ''); },
    api(action, o = {}) { return http(API[this.kind], this.csrf, {...o, params:{action, ...(o.params || {})}}); },
    async call(action, o = {}) { try { const j = await this.api(action, o); if (j.message && !o.quiet) this.$emit('toast', j.message); return j.data; } catch (e) { if (e.status === 401 || e.status === 419 || e.status === 403) this.$emit('fail', e); throw e; } },
    reset() { this.init = null; this.screen = 'home'; this.tab = 'mine'; this.d = null; this.f = null; this.dec = null; this.bf = null; this.act = null; this.list.rows = []; this.list.group = 'all'; this.list.q = ''; },
    async start() {
      try {
        this.init = await this.call('init', {quiet:true}); this.counts = this.init.counts; this.credit_types = this.init.credit_types || [];
        if (this.mode === 'approve') this.setTab(this.startTab === 'balances' && this.init.can_manage_credits ? 'balances' : 'queue');   // v4.7.2
        if (this.creditsOnly && this.init.can_manage_credits) this.loadNoBal(1);   // v5.5.0: the count on the No balance yet tab
      else if (this.screen === 'home') await this.loadList(1);
      } catch (e) { this.$emit('fail', e); }
    },
    async refreshInit() { try { const i = await this.call('init', {quiet:true}); this.init = i; this.counts = i.counts; this.$emit('changed'); } catch (e) { /* keep what is shown */ } },
    setTab(t) { this.tab = t; if (t === 'queue') this.loadQueue(); if (t === 'balances') this.loadBalances(); if (t === 'nobal') this.loadNoBal(1); if (t === 'mine') this.loadList(this.list.page); },
    soon() { clearTimeout(this.timer); this.timer = setTimeout(() => this.loadList(1), 300); },
    async loadList(page) {
      const s = ++this.serial; this.list.busy = true;
      try { const r = await this.call('list', {params:{group:this.list.group, q:this.list.q.trim(), page}, quiet:true}); if (s !== this.serial) return; Object.assign(this.list, {rows:r.rows, total:r.total, page:r.page, page_size:r.page_size}); this.counts = r.counts; }
      catch (e) { this.$emit('fail', e); } finally { if (s === this.serial) this.list.busy = false; }
    },
    async loadQueue() { this.queue.busy = true; try { this.queue.rows = (await this.call('queue', {quiet:true})).rows; } catch (e) { this.$emit('fail', e); } finally { this.queue.busy = false; } },
    async loadBalances(page = 1) {
      this.bal.busy = true;
      try { const r = await this.call('credits', {params:{q:this.bal.q.trim(), page}, quiet:true}); this.bal.rows = r.rows; this.bal.waiting = r.waiting_without_balance || []; } catch (e) { this.$emit('fail', e); } finally { this.bal.busy = false; }
    },
    balSoon() { clearTimeout(this.balTimer); this.balTimer = setTimeout(() => this.loadBalances(1), 300); },
    async loadNoBal(page = 1) {   // v5.5.0: active employees with no balance on file (HR)
      const n = this.nob; n.busy = true;
      try { const r = await this.call('no_balance', {params:{q:n.q.trim(), page}, quiet:true}); Object.assign(n, {rows:r.rows, total:r.total, page:r.page, page_size:r.page_size}); }
      catch (e) { this.$emit('fail', e); } finally { n.busy = false; }
    },
    nobSoon() { clearTimeout(this.nobTimer); this.nobTimer = setTimeout(() => this.loadNoBal(1), 300); },
    /* ------------------------------------------------------------- detail */
    async open(id) {
      this.screen = 'detail'; this.d = null; this.detailError = ''; this.dec = null; this.act = null; this.sendNote = ''; this.sendBad = false;
      history.replaceState(null, '', this.mode === 'approve' ? '#apv-' + this.kind : '#' + this.kind + '/' + id);
      try { this.d = await this.call('detail', {params:{id}, quiet:true}); }
      catch (e) { this.detailError = e.status === 404 ? 'This request does not exist, or it is not yours to see.' : e.message; }
    },
    async reload() { if (!this.d) return; try { this.d = await this.call('detail', {params:{id:this.d.id}, quiet:true}); } catch (e) { this.detailError = e.message; } this.refreshInit(); },
    closeDetail() { if (this.mode === 'approve' && this.fromInbox) { this.fromInbox = false; this.$emit('changed'); this.$emit('go', 'wf-approvals'); return; }   // v4.7.2: back to the Approvals inbox it was opened from
    this.screen = 'home'; this.d = null; history.replaceState(null, '', '#' + (this.mode === 'approve' ? 'apv-' : '') + this.kind); this.loadList(this.list.page); if (this.tab === 'queue') this.loadQueue(); this.refreshInit(); },
    /* ------------------------------------------------------------- form */
    blank() {
      return this.kind === 'leave'
        ? {id:0, version:0, client_key:uuid(), date_from:'', date_to:'', working_days:'', contact:'', salary:'', leave_types:[], details:[], within_location:'', abroad_location:'', hospital_illness:'', outpatient_illness:'', women_illness:'', other_leave:'', commutation:false}
        : {id:0, version:0, client_key:uuid(), date_from:'', date_to:'', reason_for_travel:'', title_activity:'', travel_from:'Romblon, Romblon', travel_to:'', purpose:'', contact:'', amount:'', source_of_fund_key:'', source_of_fund_office_id:null, source_of_fund_office_name:'', source_of_fund_office_ab:'',
           from_province_code:'', from_citymun_code:'', from_brgy_code:'', to_province_code:'', to_citymun_code:'', to_brgy_code:'', to_abroad:false, to_country:'', to_city:'',
           travel_mode:'self', self_travels:true, travellers:[], other:'', itinerary:this.itClone(null)};   // v4.8.1: the itinerary
    },
    newForm() { this.ot = {q:'', hits:[], busy:false, done:false, error:'', pick:null, seq:0}; this.f = this.blank(); this.files = []; this.ups = []; this.formError = ''; this.daysTouched = false; this.suggested = 0; this.d = null; this.screen = 'form'; history.replaceState(null, '', '#' + this.kind); this.placesPrime(true); this.fundPrime(); this.itSync(); },
    editForm() {
      this.ot = {q:'', hits:[], busy:false, done:false, error:'', pick:null, seq:0};   // v4.14.0: tvFrom fills it for Someone else
      const p = this.d.payload || {}, b = this.blank();
      for (const k of Object.keys(b)) if (p[k] !== undefined && p[k] !== null) b[k] = Array.isArray(p[k]) ? p[k].slice() : p[k];
      b.id = this.d.id; b.version = this.d.version; b.date_from = this.d.date_from; b.date_to = this.d.date_to; b.client_key = uuid();
      if (this.kind === 'leave') { b.working_days = num(p.working_days); b.salary = p.salary ? num(p.salary) : ''; b.commutation = !!p.commutation; }
      else { b.amount = Number(p.amount || 0) > 0 ? String(p.amount) : ''; this.tvFrom(b, p); b.itinerary = this.itClone(p.itinerary); }
      this.f = b; this.files = (this.d.files || []).slice(); this.ups = []; this.formError = ''; this.daysTouched = true; this.suggested = 0; this.screen = 'form';
      this.placesPrime(false); this.fundPrime(); if (b.travel_mode === 'group') this.tvLoad(true); this.$nextTick(() => this.itSync());
    },
    /* ------------------------------------------------------------- v4.2.0: Source of fund from the office list */
    async fundLoad() {
      if (this.fund.loaded) return;
      try { const r = await this.call('fund_offices', {quiet:true}); this.fund = {offices:Array.isArray(r.offices) ? r.offices : [], source:r.source || 'none', loaded:true}; }
      catch (e) { this.fund = {offices:[], source:'none', loaded:true}; }
    },
    /** The office of the list a request's stored fields name: its key, else its MasterList id, else exactly ONE office with the typed abbreviation (or, without one, the typed name) — the server's rule (wf_fund_typed_match). */
    fundMatch(p) {
      const list = this.fund.offices, norm = v => String(v || '').trim().replace(/\s+/g, ' ').toLowerCase();
      if (p.source_of_fund_key) { const k = list.find(x => x.key === p.source_of_fund_key); if (k) return k; }
      const id = Number(p.source_of_fund_office_id || 0); if (id) { const m = list.find(x => x.id === id); if (m) return m; }
      const ab = norm(p.source_of_fund_office_ab), name = norm(p.source_of_fund_office_name);
      if (!ab && !name) return null;
      const hits = list.filter(x => ab ? x.ab.toLowerCase() === ab : x.name.toLowerCase() === name);
      return hits.length === 1 ? hits[0] : null;
    },
    async fundPrime() {
      if (this.kind !== 'travel' || !this.f) return;
      this.fundNote = '';
      await this.fundLoad();
      const f = this.f, list = this.fund.offices;
      if (!f) return;
      if (!list.length) { f.source_of_fund_key = ''; return; }   // typed: the stored name and abbreviation stay in their fields
      const o = this.fundMatch(f);
      f.source_of_fund_key = o ? o.key : '';
      const typed = String(f.source_of_fund_office_name || '').trim();
      if (!o && typed) this.fundNote = 'Earlier you typed: ' + typed + ' — choose the office from the list.';
    },
    /* ------------------------------------------------------------- v4.1.1: the travel form's place lists (loaded as they are chosen, kept for the visit) */
    async loadPlaces(level, code = '') {
      const store = level === 'provinces' ? null : this.places[level];
      if (level === 'provinces' ? this.places.provinces : (!code || store[code])) return;
      try { const r = await this.call('places', {params:{level, code}, quiet:true}); if (level === 'provinces') this.places.provinces = r.rows; else store[code] = r.rows; }
      catch (e) { this.formError = e.message; }
    },
    async placesPrime(fresh) {
      if (this.kind !== 'travel' || !this.placesOk || !this.f) return;
      await this.loadPlaces('provinces');
      const f = this.f;
      if (fresh && !f.from_province_code) {   // a new request starts from Romblon, Romblon
        const rp = (this.places.provinces || []).find(o => o.name === 'Romblon');
        if (rp) { f.from_province_code = rp.code; await this.loadPlaces('cities', rp.code); const rc = (this.places.cities[rp.code] || []).find(o => o.name === 'Romblon'); if (rc) { f.from_citymun_code = rc.code; this.loadPlaces('barangays', rc.code); } }
      }
      for (const side of ['from', 'to']) { if (f[side + '_province_code']) await this.loadPlaces('cities', f[side + '_province_code']); if (f[side + '_citymun_code']) this.loadPlaces('barangays', f[side + '_citymun_code']); }
    },
    placeChanged(side, part) {
      const f = this.f;
      if (part === 'province') { f[side + '_citymun_code'] = ''; f[side + '_brgy_code'] = ''; this.loadPlaces('cities', f[side + '_province_code']); }
      else { f[side + '_brgy_code'] = ''; this.loadPlaces('barangays', f[side + '_citymun_code']); }
    },
    placeName(list, code) { const o = (list || []).find(x => x.code === code); return o ? o.name : ''; },
    /** The place as the Travel Order prints it (the server checks and writes it the same way). */
    placeText(side) {
      const f = this.f; if (!f) return '';
      if (side === 'to' && f.to_abroad) return [f.to_city, f.to_country].map(x => (x || '').trim().replace(/\s+/g, ' ')).filter(Boolean).join(', ');
      const prov = this.placeName(this.places.provinces, f[side + '_province_code']), city = this.placeName(this.places.cities[f[side + '_province_code']], f[side + '_citymun_code']);
      if (!prov || !city) return '';
      const brgy = this.placeName(this.places.barangays[f[side + '_citymun_code']], f[side + '_brgy_code']);
      return (brgy ? 'Brgy. ' + brgy + ', ' : '') + city + ', ' + (/^NCR\b/i.test(prov) ? 'Metro Manila' : prov);
    },
    /* ------------------------------------------------------------- v4.1.1: the Travel Order card */
    orderSignNote(o) {
      if (!o.printed_no) return this.signatureNote(o.signature_state);
      if (o.pdf_signed === true) return 'Digitally signed with the Governor’s PNPKI certificate.';
      if (o.pdf_signed === false) return o.signature_state === 'image' ? 'Carries the approver’s signature picture (not a digital signature).' : 'Not signed in PGR-WORKSPACE: sign the printed copy by hand.';
      return '';
    },
    mailLine(o) {
      const e = o.email; if (!e) return 'The Travel Order has not been emailed yet.';
      const many = (o.people || 1) > 1;   // v4.3.0: one message to everyone on the order, in BCC
      switch (e.result) {
        case 'sent': if (many) return e.detail ? 'Emailed on ' + when(e.at) + ': ' + e.detail + '.' : 'Emailed to the travellers on ' + when(e.at) + '.';
          return e.to ? 'Emailed to ' + e.to + ' on ' + when(e.at) + '.' : 'Emailed to the applicant on ' + when(e.at) + '.';
        case 'failed': return 'Not sent — ' + (e.detail || 'the mail server did not accept it.');
        case 'no_email': return many ? 'Nobody on this Travel Order has an email address in HRMIS.' : 'HRMIS has no email address for this employee.';
        case 'off': return 'Email is switched off.';
        case 'sending': return 'Sending…';
        default: return 'Sending was interrupted.';
      }
    },
    async sendAgain() {
      if (!this.d) return;
      this.sending = true; this.sendNote = ''; this.sendBad = false;
      try { const j = await this.api('order_send', {method:'POST', body:{id:this.d.id}}); this.sendNote = j.message || ''; this.sendBad = !!(j.data && j.data.result !== 'sent'); await this.reload(); }
      catch (e) { if (e.status === 401 || e.status === 419 || e.status === 403) this.$emit('fail', e); this.sendNote = e.message; this.sendBad = true; }
      finally { this.sending = false; }
    },
    cancelForm() { if (this.f.id) { this.open(this.f.id); } else { this.screen = 'home'; this.f = null; this.loadList(1); } },
    suggestDays() { this.suggested = weekdays(this.f.date_from, this.f.date_to); if (!this.daysTouched && this.suggested) this.f.working_days = String(this.suggested); },
    payload(submit) {
      const f = {...this.f, leave_types:(this.f.leave_types || []).slice(), details:(this.f.details || []).slice()};
      if (this.kind === 'travel' && !f.amount) f.amount = '0';
      // v4.2.0: while the form shows the office list, the chosen key alone decides (earlier typed text is never sent back to be matched again)
      if (this.kind === 'travel' && this.fund.offices.length) { f.source_of_fund_office_name = ''; f.source_of_fund_office_ab = ''; f.source_of_fund_office_code = ''; f.source_of_fund_office_id = null; }
      if (this.kind === 'travel') f.travellers = f.travel_mode === 'group' ? (f.travellers || []).slice() : (f.travel_mode === 'other' && this.ot.pick ? [String(this.ot.pick.hrmis_id)] : []);   // v4.3.0; v4.14.0 Someone else
      if (this.kind === 'travel') { f.itinerary = this.itOut(); f.amount = (this.itTotalC / 100).toFixed(2); }   // v4.8.1: the server takes the amount from the itinerary
      return {...f, submit};
    },
    async persist(submit) {
      const r = await this.call('save', {method:'POST', body:this.payload(submit), quiet:!submit});
      this.f.id = r.id; this.f.version = r.version; return r;
    },
    async saveDraft() {
      this.busy = true; this.formError = '';
      try { const r = await this.persist(false); this.$emit('toast', 'Draft saved.'); await this.syncFiles(); return r; }
      catch (e) { this.formError = e.message; return null; } finally { this.busy = false; }
    },
    async submitForm() {
      this.busy = true; this.formError = '';
      try { const r = await this.persist(true); this.f = null; this.refreshInit(); await this.open(r.id); }
      catch (e) { this.formError = e.message; window.scrollTo({top:0}); } finally { this.busy = false; }
    },
    async submitDraft() {
      if (this.kind === 'travel') {   // v4.2.0: a draft whose typed Source of fund is not one office of the list is opened to choose it (instead of being refused)
        await this.fundLoad(); const p = this.d.payload || {};
        if (this.fund.offices.length && String(p.source_of_fund_office_name || '').trim() && !this.fundMatch(p)) { this.editForm(); return; }
      }
      this.busy = true;
      try { await this.call('save', {method:'POST', body:{...this.blankFrom(this.d), submit:true}}); await this.reload(); }
      catch (e) { this.$emit('fail', e); await this.reload(); } finally { this.busy = false; }
    },
    blankFrom(d) { const p = d.payload || {}, b = this.blank(); for (const k of Object.keys(b)) if (p[k] !== undefined && p[k] !== null) b[k] = p[k]; b.id = d.id; b.version = d.version; b.date_from = d.date_from; b.date_to = d.date_to;
      if (this.kind === 'leave') { b.working_days = num(p.working_days); b.salary = p.salary ? num(p.salary) : ''; } else { b.amount = String(p.amount || '0'); this.tvFrom(b, p); } return b; },
    /** v4.3.0: the payload keeps the travellers as records (the filer first when travelling); the form sends HRMIS ids of the others. */
    tvFrom(b, p) {
      const mine = String((this.init && this.init.me.id) || '').replace(/^U:/, '');
      b.travel_mode = p.travel_mode === 'group' ? (p.for_other ? 'other' : 'group') : 'self'; b.self_travels = p.self_travels !== false;
      if (p.for_other) {   // v4.14.0: Someone else - the one traveller is the chosen employee
        const t = (p.travellers || [])[0];
        this.ot = {q:'', hits:[], busy:false, done:false, error:'', pick:t ? {hrmis_id:String(t.hrmis_id || ''), name:t.full_name || '', position:t.position || '', office:t.office_ab || ''} : null, seq:0};
        b.travellers = []; if (t && t.hrmis_id) this.tv.names[t.hrmis_id] = t.full_name; return;
      }
      b.travellers = (p.travellers || []).map(t => String(t.hrmis_id || '')).filter(h => h && h !== mine);
      for (const t of (p.travellers || [])) if (t.hrmis_id) this.tv.names[t.hrmis_id] = t.full_name;
    },
    async syncFiles() { if (!this.f || !this.f.id) return; try { const x = await this.call('detail', {params:{id:this.f.id}, quiet:true}); this.files = x.files; this.f.version = x.version; } catch (e) { /* the list is refreshed on the next save */ } },
    /* ------------------------------------------------------------- attachments (raw parts of at most 48 KB) */
    async pickFiles(e) {
      const picked = [...(e.target.files || [])]; e.target.value = '';
      if (!picked.length) return;
      if (!this.f.id) { const r = await this.saveDraft(); if (!r) return; }
      for (const file of picked) await this.sendFile(file, this.kind === 'leave' ? 'support' : this.upKind);
      await this.syncFiles();
    },
    async sendFile(file, kind) {
      const u = {key:uuid(), name:file.name, pct:0, err:''}; this.ups.push(u);
      const limit = this.init.limits.support_bytes;
      if (!/^(application\/pdf|image\/png|image\/jpeg)$/.test(file.type)) { u.err = 'PDF, PNG or JPEG only'; return; }
      if (file.size > limit) { u.err = 'larger than ' + Math.round(limit / 1048576) + ' MB'; return; }
      if (this.files.length >= this.init.limits.max_files) { u.err = 'too many files'; return; }
      await this.uploadParts(file, {kind, request_id:this.f.id}, u);
    },
    async uploadParts(file, base, u) {
      const part = this.init.limits.part_bytes, total = Math.max(1, Math.ceil(file.size / part)), key = uuid();
      try {
        for (let i = 0; i < total; i++) {
          await http(API[this.kind], this.csrf, {method:'POST', params:{action:'file_part', ...base, uploadId:key, index:i, total, name:file.name.slice(0, 200)}, raw:file.slice(i * part, (i + 1) * part)});
          u.pct = Math.round((i + 1) * 100 / total);
        }
        this.ups = this.ups.filter(x => x !== u);
      } catch (e) { u.err = e.message; throw e; }
    },
    async removeFile(x) {
      this.busy = true;
      try { await this.call('file_delete', {method:'POST', body:{file_id:x.id}}); await this.syncFiles(); } catch (e) { this.formError = e.message; } finally { this.busy = false; }
    },
    /* ------------------------------------------------------------- my eSignature */
    async pickSignature(e) {
      const file = (e.target.files || [])[0]; e.target.value = ''; if (!file) return; this.sigError = '';
      if (!/^image\/(png|jpeg)$/.test(file.type)) { this.sigError = 'Choose a PNG or JPEG image.'; return; }
      if (file.size > this.init.limits.signature_bytes) { this.sigError = 'The image is larger than ' + Math.round(this.init.limits.signature_bytes / 1048576) + ' MB.'; return; }
      const u = {key:uuid(), name:file.name, pct:0, err:''}; this.busy = true;
      try { await this.uploadParts(file, {kind:'signature'}, u); this.init.signature = await this.call('signature', {quiet:true}); this.sigStamp = Date.now(); this.$emit('toast', 'Your eSignature image was saved.'); }
      catch (err) { this.sigError = err.message; } finally { this.busy = false; }
    },
    async removeSignature() { this.busy = true; try { this.init.signature = await this.call('signature_delete', {method:'POST', body:{}}); } catch (e) { this.sigError = e.message; } finally { this.busy = false; } },
    /* ------------------------------------------------------------- v4.3.0: a request for several employees */
    async tvLoad(force) {
      if (!this.f) return;
      const key = (this.f.date_from || '') + '|' + (this.f.date_to || '');
      if (!force && this.tv.key === key) return;
      this.tv.busy = true; this.tv.error = '';
      try { const r = await this.call('people_for_travel', {params:{date_from:this.f.date_from || '', date_to:this.f.date_to || '', id:this.f.id || 0}, quiet:true}); this.tv.people = r.people || []; this.tv.office = r.office || ''; this.tv.source = r.source || ''; this.tv.sub = !!r.sub; this.tv.key = key; }
      catch (e) { this.tv.error = e.message; } finally { this.tv.busy = false; }
    },
    stageName(s) { return ((this.init && this.init.labels && this.init.labels.stages) || {})[s] || s; },   // v4.14.0
    /* v4.14.0: Someone else - search any office (at least 2 letters; the newest answer wins) */
    otSearch() {
      const o = this.ot, q = o.q.trim(); clearTimeout(this._otTimer); o.error = ''; o.done = false;
      if (q.length < 2) { o.hits = []; o.busy = false; return; }
      o.busy = true;
      this._otTimer = setTimeout(async () => {
        const seq = ++o.seq;
        try { const r = await this.call('people_any', {params:{q}, quiet:true}); if (seq === o.seq) { o.hits = r.people || []; o.done = true; } }
        catch (e) { if (seq === o.seq) { o.error = e.message; o.hits = []; } } finally { if (seq === o.seq) o.busy = false; }
      }, 250);
    },
    otPick(p) { this.ot.pick = {hrmis_id:String(p.hrmis_id), name:p.name, position:p.position || '', office:p.office || ''}; this.ot.hits = []; this.ot.q = ''; this.tv.names[p.hrmis_id] = p.name; this.$nextTick(() => this.itSync()); },
    otClear() { this.ot.pick = null; this.$nextTick(() => { const i = this.$el.querySelector && this.$el.querySelector('[data-wf="ot-search"]'); if (i) i.focus(); this.itSync(); }); },
    tvTag(p) { return p.office_tag && p.office_tag !== this.tv.office ? p.office_tag : ''; },   // v4.5.0: the office a person is listed under, shown only when it is not the filer's own office
    tvToggle(h) { const l = this.f.travellers, i = l.indexOf(h); if (i >= 0) l.splice(i, 1); else l.push(h); },
    tickedIn(blk) { return this.tick.key === blk.key ? this.tick.ids : []; },
    toggleTick(blk, id) {
      if (this.tick.key !== blk.key) this.tick = {key:blk.key, ids:[]};
      const i = this.tick.ids.indexOf(id); if (i >= 0) this.tick.ids.splice(i, 1); else this.tick.ids.push(id);
    },
    openTogether(blk) {
      const ids = this.tickedIn(blk).slice(), rows = ids.map(id => blk.rows.find(r => r.id === id)).filter(Boolean);
      if (rows.length < 2) return;
      this.tg = {ids, rows, main:ids[0], mainRef:rows[0].ref, sentence:rows[0].sentence, total:rows.reduce((n, r) => n + (r.travellers || 1), 0), remarks:'', use_esig:!!(this.init && this.init.signature.has), order_no:'', error:'', busy:false};
    },
    async sendTogether() {
      const x = this.tg; x.busy = true; x.error = '';
      const versions = {}; for (const r of x.rows) versions[r.id] = r.version;
      try { await this.call('decide_together', {method:'POST', body:{ids:x.ids, versions, main:x.main, remarks:x.remarks.trim(), use_esig:!!(x.use_esig && this.init.signature.has), order_no:(x.order_no || '').trim()}}); this.tg = null; this.tick = {key:'', ids:[]}; await this.loadQueue(); this.refreshInit(); }
      catch (e) { x.error = e.message; if (e.status === 409 || e.status === 404) this.loadQueue(); } finally { x.busy = false; }
    },
    askRemove(t) {
      this.act = {what:'remove_traveller', employee_id:t.employee_id, title:'Remove ' + t.name, help:'The Governor’s office decides. When it approves, this Travel Order is voided and a new one with a new number is issued for everyone else; ' + t.name + ' is no longer on it.',
        button:'Ask to remove', remarks:'Reason *', required:true, text:'', error:'', busy:false};
    },
    /* ------------------------------------------------------------- the person's own actions */
    ask(what) {
      const approved = this.d.status === 'approved';
      const T = {
        recall:{title:'Withdraw to edit', help:'The request leaves the approval steps and becomes a draft again. Nothing already decided is kept: every step starts over when you submit it again.', button:'Withdraw', remarks:'Reason for withdrawing *', required:true},
        cancel:{title:approved ? 'Request cancellation' : 'Cancel this request', help:approved ? 'The Governor decides on the cancellation. A leave request gets its credits back, and a Travel Order is voided, only when the Governor approves it.' : 'The request is closed and cannot be reopened. File a new one if needed.', button:approved ? 'Request cancellation' : 'Cancel request', remarks:'Reason for cancelling *', required:true, cls:'danger'},
        withdraw_cancel:{title:'Withdraw the cancellation request', help:'The approval stays as it was.', button:'Withdraw it', remarks:'', required:false},
      }[what];
      this.act = {...T, what, text:'', error:'', busy:false};
    },
    async sendAct() {
      const a = this.act; a.error = '';
      if (a.required && !a.text.trim()) { a.error = 'Write the reason first.'; return; }
      a.busy = true;
      try { await this.call(a.what, {method:'POST', body:{id:this.d.id, version:this.d.version, remarks:a.text.trim(), ...(a.employee_id ? {employee_id:a.employee_id} : {})}}); this.act = null; await this.reload(); }
      catch (e) { a.error = e.message; if (e.status === 409) this.reload(); } finally { a.busy = false; }
    },
    /* ------------------------------------------------------------- an approver's decision */
    openDecision(key) {
      const x = this.decisionOf(key), cancel = this.d.status === 'cancel_pending';
      const needsRemarks = !['certify', 'approve'].includes(key);
      const dec = {key, title:x.label, button:x.label, cls:x.cls, help:x.help || '', remarks:'', remarksLabel:needsRemarks ? 'Remarks * (the applicant will read this)' : 'Remarks (optional)', remarksRequired:needsRemarks, sign:!['return', 'back_to_hr', 'decline_cancel'].includes(key),
        use_esig:!!(this.init && this.init.signature.has), vl:'', sl:'', extra:{}, other_action:'', fund_source:'', available_balance:'', budget_reference:'', order_no:'', error:'', busy:false,
        merge:['approve', 'certify'].includes(key) && !cancel ? ((this.d.can && this.d.can.merge_next) || []).slice() : []};   // v4.14.0: the next steps this person also holds
      if (key === 'certify' && this.d.credits) {   // v4.1.0: charged by type — the leave's own credit first, then Sick Leave, then Vacation Leave (which may also cover sickness, CSC Sec. 56); the rest is without pay
        const types = this.d.payload.leave_types || []; let left = units(this.d.payload.working_days);
        const take = bal => { const n = Math.max(0, Math.min(left, bal)); left -= n; return n; };
        for (const c of this.eligibleExtra) { const n = take(units(c.balance)); if (n) dec.extra[c.id] = num(dec3(n)); }
        if (types.includes('Sick Leave')) { const n = take(units(this.d.credits.sick)); if (n) dec.sl = num(dec3(n)); }
        if (types.some(t => ['Vacation Leave', 'Mandatory/Forced Leave', 'Sick Leave'].includes(t))) { const n = take(units(this.d.credits.vacation)); if (n) dec.vl = num(dec3(n)); }
      }
      if (this.kind === 'travel' && (this.d.stage === 'pbo' || dec.merge.includes('pbo'))) { dec.fund_source = (this.d.payload || {}).source_of_fund_office_name || ''; }
      if (cancel) { dec.remarksLabel = 'Remarks * '; dec.remarksRequired = true; }
      const who = (this.d.removal || []).map(x => x.name).join(', ') || 'The traveller';   // final review I1: name who is taken off
      if (cancel && this.d.payload && this.d.payload.removal) dec.help = key === 'approve_cancel' ? who + ' is taken off the request. The Travel Order is voided and a new one with a new number is issued for everyone else, and emailed to them.' : who + ' stays on the request and the Travel Order stays as it is.';
      else dec.help = {approve_cancel:'The leave credits are returned once, or the Travel Order is voided and re-issued for the other requests it covered.', decline_cancel:'The request stays approved.', back_to_hr:'The leave balance changed after HR certified this request. HR certifies it again and it returns to you.',
        certify:'Check the balance and say how the days are charged. The certification is attached to the request and printed in section 7.A of the form.', return:'The applicant corrects it and submits again; every step is repeated.'}[key] || dec.help;
      if (this.kind === 'leave' && this.d.stage === 'head' && key === 'decline') dec.help = 'This is your recommendation on the form (7.B). The Provincial Governor makes the final decision.';
      if (this.kind === 'leave' && this.d.stage === 'head' && key === 'approve') dec.help = 'This is your recommendation on the form (7.B). The request goes to the Provincial Governor for the final decision.';
      this.dec = dec;
    },
    async sendDecision() {
      const x = this.dec; x.busy = true; x.error = '';
      const body = {id:this.d.id, version:this.d.version, decision:x.key, remarks:x.remarks.trim(), use_esig:!!(x.sign && x.use_esig && this.init.signature.has)};
      if (x.remarksRequired && !body.remarks) { x.error = 'Write your remarks first.'; x.busy = false; return; }
      if (x.key === 'certify') {
        const extra = Object.entries(x.extra).filter(([, v]) => units(v) > 0).map(([id, v]) => ({credit_id:id, days:dec3(units(v))}));
        if (this.unpaid < 0) { x.error = 'More days are charged than were applied for.'; x.busy = false; return; }
        Object.assign(body, {vacation_deduction:dec3(units(x.vl)), sick_deduction:dec3(units(x.sl)), additional_deductions:extra, days_with_pay:dec3(this.paid), days_without_pay:dec3(this.unpaid), other_action:x.other_action});
      }
      if (this.kind === 'travel' && (this.d.stage === 'pbo' || (x.key === 'approve' && x.merge.includes('pbo')))) Object.assign(body, {fund_source:x.fund_source, available_balance:x.available_balance, budget_reference:x.budget_reference});
      if (this.kind === 'travel' && x.key === 'approve' && x.merge.includes('pbo')) body.merge_budget = true;   // v4.14.0: the budget check is filled in, so the Budget step is approved too
      if (this.kind === 'travel' && (this.d.stage === 'governor' || x.merge.includes('governor')) && x.key === 'approve') body.order_no = (x.order_no || '').trim();
      try { await this.call('decide', {method:'POST', body}); this.dec = null; await this.reload(); }
      catch (e) { x.error = e.message; if (e.status === 409 || e.status === 404) this.reload(); } finally { x.busy = false; }
    },
    /* ------------------------------------------------------------- leave balances (HR) */
    async editBalance(r) {
      const year = String(this.init.today).slice(0, 4), last = (this.posting && this.posting.last_month) || '';
      this.bf = {employee_id:'', person_key:'', name:'', q:'', hits:[], vacation:'', sick:'', as_of:this.init.today, earned_through:last, last_month:last, solo_parent_until:'', year, yearly:{}, remarks:'', additional:[], version:0, error:'', busy:false};
      const bf = this.bf;
      for (const t of YEARLY_TYPES) bf.yearly[t] = t === 'Solo Parent Leave' ? '' : num(YEARLY_DAYS[t]);
      if (!r || !r.employee_id) return;
      bf.employee_id = r.employee_id; bf.name = r.name;
      try {
        const x = await this.call('credit', {params:{person:r.employee_id}, quiet:true}); if (this.bf !== bf) return;
        this.credit_types = x.credit_types || this.credit_types;
        if (x.last_month) { bf.last_month = x.last_month; if (!bf.earned_through) bf.earned_through = x.last_month; }
        if (x.credit) {
          const c = x.credit;
          Object.assign(bf, {vacation:num(c.vacation), sick:num(c.sick), version:c.version, earned_through:c.earned_through || bf.earned_through, solo_parent_until:c.solo_parent_until || '', year:c.this_year || year});
          bf.additional = (c.additional || []).map(a => ({...a, balance:num(a.balance), key:uuid()}));
          for (const t of YEARLY_TYPES) { const y = (c.year || {})[t]; bf.yearly[t] = y ? num(y.balance) : (t !== 'Solo Parent Leave' ? num(YEARLY_DAYS[t]) : (bf.solo_parent_until >= bf.year + '-01-01' ? num(YEARLY_DAYS[t]) : '')); }
        }
      } catch (e) { bf.error = e.message; }
    },
    /** An employee chosen in the search: one who already has a balance opens it; otherwise a new balance is entered for them (by HRMIS id). */
    async pickPerson(p) {
      const b = this.bf; b.q = ''; b.hits = [];
      try { const x = await this.call('credit', {params:{person:p.id}, quiet:true}); if (x.credit) { await this.editBalance({employee_id:p.id, name:p.full_name}); return; } } catch (e) { /* no Leave and Travel record yet */ }
      if (this.bf === b) { b.person_key = p.key; b.name = p.full_name; }
    },
    soloChanged() { const b = this.bf; if (!b.solo_parent_until) b.yearly['Solo Parent Leave'] = ''; else if (b.solo_parent_until >= b.year + '-01-01' && !b.yearly['Solo Parent Leave']) b.yearly['Solo Parent Leave'] = num(YEARLY_DAYS['Solo Parent Leave']); },
    addExtra(type) { const t = this.credit_types.find(x => x.type === type) || this.eventTypes[0] || {}; this.bf.additional.push({key:uuid(), id:'', type:t.type || '', name:'', reference:'', scope:t.scope || 'manual', valid_from:this.init.today, valid_to:'', balance:t.suggested || ''}); },
    removeExtra(r) { const i = this.bf.additional.indexOf(r); if (i >= 0) this.bf.additional.splice(i, 1); },
    bfSoon() { clearTimeout(this.bfTimer); const q = this.bf.q.trim(); if (q.length < 2) { this.bf.hits = []; return; } this.bfTimer = setTimeout(async () => { try { const h = await this.call('credit_people', {params:{q}, quiet:true}); if (this.bf && this.bf.q.trim() === q) this.bf.hits = h; } catch (e) { if (this.bf) this.bf.hits = []; } }, 250); },
    async saveBalance() {
      const b = this.bf; b.busy = true; b.error = '';
      try {
        if (!b.employee_id && !b.person_key) throw Error('Choose the employee.');
        const yearly = {}; for (const t of YEARLY_TYPES) { const v = String(b.yearly[t] == null ? '' : b.yearly[t]).trim(); if (v !== '') yearly[t] = v; }
        const body = {vacation:b.vacation, sick:b.sick, as_of:b.as_of, earned_through:b.earned_through, solo_parent_until:b.solo_parent_until || '', yearly, remarks:b.remarks,
          additional:b.additional.map(a => ({id:a.id || '', type:a.type, name:a.name, reference:a.reference, valid_from:a.valid_from, valid_to:a.valid_to, balance:a.balance}))};
        if (b.employee_id) { body.employee_id = b.employee_id; if (b.version) body.version = b.version; } else body.person_key = b.person_key;
        await this.call('credit_save', {method:'POST', body}); this.bf = null; this.loadBalances(1); if (this.creditsOnly) this.loadNoBal(this.nob.page); this.refreshInit();
      } catch (e) { b.error = e.message; } finally { b.busy = false; }
    },
  },
  template: TEMPLATE,
};

/* ============================================================================== Administration → Leave & Travel approvers (the signatories of Leave and Travel requests) */
// v4.0.8: every field of the two forms is a list — Office, For, person, designation, alternate, reason. Nothing is typed (except the dates of a temporary assignment).
const WF_ALT_REASONS = ['Officer-in-Charge (OIC) while the holder is away', 'Acting while the holder is on leave', 'Acting while the holder is on official travel', 'Acting until a new holder is appointed'];
const ADMIN_TEMPLATE = `
<div class="wf wf-admin">
  <div class="page-head"><div><div class="page-icon"><og-icon name="shield"></og-icon></div><h1>Leave &amp; Travel approvers</h1>
    <p>The signatories of Leave and Travel requests: who certifies, recommends, checks the funds and decides. These are assignments, not job titles: nobody decides a request because of an administrator role, and an administrator who is not assigned here cannot decide one. Every change is recorded.</p></div></div>
  <div class="callout warn" v-if="error"><og-icon name="alert"></og-icon><div>{{error}}</div></div>
  <div v-if="o">
    <div class="wf-card wf-start" data-wf="start">
      <div class="wf-card-head"><h2>Assign signatories</h2></div>
      <p class="small muted">Choose from the lists — nothing is typed. The people are all active employees in HRMIS. Someone who has not signed in to PGR-WORKSPACE yet can be chosen: the assignment takes effect when they sign in for the first time, and they are not notified before then, so ask them to sign in once. Employees whose PGR-WORKSPACE account is archived or may not sign in are not listed.</p>
      <div class="btn-row">
        <button type="button" class="btn primary" data-wf="add-role" @click="editRole(null)"><og-icon name="plus" class="sm"></og-icon>Add HR, Budget Officer or Governor</button>
        <button type="button" class="btn primary" data-wf="add-head" @click="editOffice(null)"><og-icon name="plus" class="sm"></og-icon>Add a Department Head</button>
      </div>
      <p class="small warn-text" v-if="optErr" role="alert">{{optErr}} <button type="button" class="link small" @click="loadOptions">Try again</button></p>
    </div>

    <div class="wf-card" v-if="o.issues.length" data-wf="issues"><h2>Needs attention</h2>
      <ul class="wf-issues" v-if="otherIssues.length"><li v-for="(i,k) in otherIssues" :key="k" :class="i.level"><og-icon name="alert" class="sm"></og-icon><span class="grow">{{i.text}}</span>
        <button type="button" class="btn sm" v-if="i.action==='role'" @click="editRole(null, i.role)">Assign</button></li></ul>
      <template v-for="g in headGroups" :key="g.key">
        <div class="wf-miss" v-if="g.offices.length" :data-miss="g.key">
          <h3>{{g.title}} <span class="small muted">({{g.offices.length}})</span></h3>
          <p class="small muted">{{g.note}}</p>
          <div class="wf-chips"><button type="button" class="wf-chip" v-for="c in (showAll ? g.offices : g.offices.slice(0, 12))" :key="c" @click="assignOffice(c, g.kind)" :title="officeName(c)"><b>{{c}}</b><span>{{existingHead(c, g.kind) ? 'Edit' : 'Assign'}}</span></button>
            <button type="button" class="link small" v-if="g.offices.length > 12" @click="showAll = !showAll">{{showAll ? 'Show fewer' : 'Show all ' + g.offices.length}}</button></div>
        </div>
      </template>
    </div>
    <div class="wf-card" v-if="o.stuck.length"><h2>Requests with nobody to act</h2>
      <p class="small muted">These requests wait for a step that currently has no assigned approver. After assigning someone, refresh the request so the new approver is told. This never approves or skips anything.</p>
      <div class="wf-extra" v-for="s in o.stuck" :key="s.id"><span><b>{{s.ref}}</b> · {{s.applicant}} · waiting for {{s.step}}</span><button class="btn sm" @click="refresh(s)" :disabled="busy">Refresh approver</button></div></div>

    <div class="wf-card" data-wf="roles"><div class="wf-card-head"><h2>HR, Budget Officer and Governor</h2><button class="btn sm primary" @click="editRole(null)"><og-icon name="plus" class="sm"></og-icon>Add</button></div>
      <div class="table-wrap"><table class="db"><thead><tr><th>Role</th><th>Person</th><th>Holder</th><th>Designation</th><th>Effective</th><th></th></tr></thead><tbody>
        <tr v-for="r in o.roles" :key="r.id" class="static" :class="{faded:!r.in_effect}"><td>{{o.role_labels[r.role]||r.role}}</td><td>{{r.name}}<div class="small faint">{{r.position}}</div></td><td>{{r.holder==='primary'?'Primary':'Alternate'}}<div class="small faint" v-if="r.reason">{{r.reason}}</div></td><td>{{r.designation||'—'}}</td>
          <td class="small"><span v-if="r.from||r.to">{{r.from||'…'}} → {{r.to||'…'}}</span><span v-else>No end date</span><div class="faint" v-if="!r.in_effect">Not in effect now: {{stateNote(r)}}</div></td>
          <td class="right"><button class="btn sm" @click="editRole(r)">Edit</button> <button class="btn sm" @click="removeRole(r)">Remove</button></td></tr>
        <tr class="static" v-if="!o.roles.length"><td colspan="6" class="empty">Nobody is assigned yet. Use Add.</td></tr></tbody></table></div>
      <p class="small muted">HR Manager certifies leave credits and decides at the first leave step. HR staff only enter leave balances. The Provincial Budget Officer checks funds for travel. The Governor makes the final decision. An alternate (for example an Officer-in-Charge) needs a reason and ideally dates.</p></div>

    <div class="wf-card" data-wf="heads"><div class="wf-card-head"><h2>Department Heads and approvers</h2><button class="btn sm primary" data-wf="add-office" @click="editOffice(null)"><og-icon name="plus" class="sm"></og-icon>Add</button></div>
      <div class="table-wrap"><table class="db wf-heads"><thead><tr><th>Office</th><th>Department Head</th><th>Also approves for the head</th><th class="wf-tick">Leave</th><th class="wf-tick">Travel</th><th></th></tr></thead><tbody>
        <tr v-for="h in o.office_rows" :key="h.key" class="static" :class="{faded:h.name&&!h.in_effect}" :data-office="h.office">
          <td><b>{{h.office}}</b><div class="small faint" v-if="officeName(h.office)!==h.office">{{officeName(h.office)}}</div></td>
          <td><template v-if="h.name">{{h.name}}<div class="small faint">{{h.designation}}</div>
              <div class="small wf-also" v-if="h.also.length">Also {{h.also.join(' and ')}}: one approval covers both steps.</div>
              <div class="small faint" v-if="!h.in_effect">Not in effect now: {{stateNote(h)}}</div></template>
            <span class="faint" v-else>No Department Head</span></td>
          <td><ul class="wf-apv" v-if="h.approvers.length||h.alternate"><li v-for="a in h.approvers" :key="a.id" :class="{faded:!a.person_active||!a.active}">{{a.name}} <span class="small faint">{{apvKinds(a)}}</span></li><li v-if="h.alternate">{{h.alternate}} <span class="small faint">alternate</span></li></ul><span class="faint" v-else>&mdash;</span></td>
          <td class="wf-tick"><input type="checkbox" :checked="h.leave" :disabled="busy||!h.name" @change="toggleKind(h,'leave',$event)" :aria-label="'Leave requests of '+h.office+(h.name?' ('+h.name+')':'')"></td>
          <td class="wf-tick"><input type="checkbox" :checked="h.travel" :disabled="busy||!h.name" @change="toggleKind(h,'travel',$event)" :aria-label="'Travel requests of '+h.office+(h.name?' ('+h.name+')':'')"></td>
          <td class="right nowrap"><button class="btn sm" @click="editOffice(h)">Edit</button> <button class="btn sm" @click="removeOffice(h)">Remove</button></td></tr>
        <tr class="static" v-if="!o.office_rows.length"><td colspan="6" class="empty">No Department Head is assigned yet. Use Add, or Assign in Needs attention.</td></tr></tbody></table></div>
      <p class="small muted">The Department Head is found from the applicant's own office. The ticks say which requests the head decides. Anyone listed under &ldquo;Also approves for the head&rdquo; may decide those requests too (for example when the head rarely uses PGR-WORKSPACE); the history and the printed form name the person who did. Nobody decides their own request, or a trip they travel on. A request whose office has nobody who may act cannot be submitted: it is never approved automatically.</p></div>
  </div>
  <p class="empty" v-else-if="!error">Loading…</p>

  <div class="modal-backdrop" v-if="m" @mousedown.self="closeDialog" @keydown="dialogKey">
    <div class="modal" ref="dlg" tabindex="-1" role="dialog" aria-modal="true" :aria-label="m.title" :data-wf-dialog="m.type">
      <div class="modal-head"><h2>{{m.title}}</h2><button type="button" class="btn icon ghost" @click="closeDialog" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" v-if="m.type==='office'" @submit.prevent="saveOffice" novalidate data-wf="office-form">
        <div class="callout warn" v-if="m.error" role="alert"><og-icon name="alert"></og-icon><div>{{m.error}}</div></div>
        <div class="callout warn" v-if="optErr" role="alert"><og-icon name="alert"></og-icon><div>{{optErr}} <button type="button" class="link" @click="loadOptions">Try again</button></div></div>
        <div class="callout warn" v-if="m.stale" role="status"><og-icon name="alert"></og-icon><div><b>This assignment is not in effect now.</b> {{m.stale}}</div></div>
        <label class="field"><span>Office *</span>
          <select v-model="m.office" :disabled="m.locked" data-wf="office" @change="autoDesignation(false)"><option value="" disabled>Choose the office&hellip;</option>
            <option v-for="x in officeList()" :key="x.code" :value="x.code">{{x.code}}{{x.name&&x.name!==x.code?' - '+x.name:''}}{{m.locked?'':officeNote(x.code)}}</option></select></label>
        <p class="small faint" v-if="!m.locked&&offState==='loading'">Reading the full office list&hellip;</p>
        <p class="small warn-text" v-else-if="!m.locked&&offState==='failed'">Only the offices already known are shown: the full office list could not be read just now. <button type="button" class="link small" @click="loadOffices(true)">Try again</button></p>
        <label class="field"><span>Department Head *</span>
          <og-office-picker data-wf="person" :model-value="m.personId==null?'':String(m.personId)" @update:model-value="v=>m.personId=pidOf(v)" @change="autoDesignation(false)" :options="headOptions(m)" :allow-empty="false" :limit="300" noun="person" search-placeholder="Type a name or position" :placeholder="people.length?'Choose the person...':(optBusy?'Loading the list...':'The list is empty')" aria-label="Department Head"></og-office-picker></label>
        <div class="wf-notes" role="status" aria-live="polite">
          <p class="small warn-text" v-if="peopleSource==='accounts'">HRMIS could not be read just now, so only people who have already signed in to PGR-WORKSPACE are listed. <button type="button" class="link small" @click="loadOptions()">Try again</button></p>
          <p class="small faint" v-if="chosen(m.personId)&&!chosen(m.personId).account">{{chosen(m.personId).name}} has not signed in to PGR-WORKSPACE yet. The assignment is saved now and takes effect when they sign in for the first time; ask them to sign in once.</p></div>
        <fieldset class="wf-kinds" data-wf="kinds"><legend>Decides *</legend>
          <label class="check"><input type="checkbox" v-model="m.leave" data-wf="kind-leave"> Leave requests</label>
          <label class="check"><input type="checkbox" v-model="m.travel" data-wf="kind-travel"> Travel requests</label></fieldset>
        <p class="small warn-text" v-for="t in takenNotes(m)" :key="t">{{t}}</p>
        <label class="field"><span>Designation * <span class="hint">printed on the form</span></span>
          <select v-model="m.designation" data-wf="designation"><option value="">Choose the designation&hellip;</option><option v-for="d in designationChoices(m)" :key="d" :value="d">{{d}}</option></select></label>
        <div class="field" data-wf="approvers"><span>Also approves for the head <span class="hint">any one of them may decide at the Department Head step</span></span>
          <ul class="wf-apv-edit" v-if="m.apv.length"><li v-for="(a,i) in m.apv" :key="a.key"><span class="grow"><b>{{a.name}}</b> <span class="small faint">{{a.position}}</span></span>
            <label class="check"><input type="checkbox" v-model="a.leave" :aria-label="'Leave requests: '+a.name"> Leave</label><label class="check"><input type="checkbox" v-model="a.travel" :aria-label="'Travel requests: '+a.name"> Travel</label>
            <button type="button" class="btn sm ghost" @click="m.apv.splice(i,1)" :aria-label="'Remove '+a.name">Remove</button></li></ul>
          <p class="small faint" v-else>Nobody yet. Add the people the head asks to approve for them, for example a division chief or an administrative officer.</p>
          <og-office-picker v-if="o.approvers_ready" data-wf="apv-add" model-value="" @update:model-value="addApprover" :options="apvOptions(m)" :limit="300" noun="person" search-placeholder="Type a name or position" placeholder="Add an approver..." aria-label="Add an approver"></og-office-picker>
          <p class="small warn-text" v-else>Adding approvers needs the v4.14.0 database update (database/074). Ask IT to run it.</p></div>
        <div class="form-grid"><label class="field"><span>Effective from</span><input type="date" v-model="m.from"></label><label class="field"><span>Until</span><input type="date" v-model="m.to"></label></div>
        <div class="modal-foot"><button type="button" class="btn" @click="closeDialog">Cancel</button><button class="btn primary" :disabled="m.busy">{{m.busy?'Saving...':'Save'}}</button></div>
      </form>
      <form class="modal-body" v-else @submit.prevent="save" novalidate>
        <div class="callout warn" v-if="m.error" role="alert"><og-icon name="alert"></og-icon><div>{{m.error}}</div></div>
        <div class="callout warn" v-if="optErr" role="alert" data-wf="opt-error"><og-icon name="alert"></og-icon><div>{{optErr}} <button type="button" class="link" @click="loadOptions">Try again</button></div></div>
        <div class="callout warn" v-if="m.stale" role="status" data-wf="stale"><og-icon name="alert"></og-icon><div><b>This assignment is not in effect now.</b> {{m.stale}}
          <div v-if="m.type==='head'"><button type="button" class="link" data-wf="replace" @click="replaceHead(m.source)">Remove it and choose a different Department Head</button></div></div></div>
        <template v-if="m.type==='role'">
          <label class="field"><span>Role *</span><select v-model="m.role" :disabled="!!m.id" @change="autoDesignation(false)"><option v-for="(l,k) in o.role_labels" :key="k" :value="k">{{l}}</option></select></label>
          <label class="field"><span>Holder *</span><select v-model="m.holder"><option value="primary">Primary</option><option value="alternate">Alternate (acting / Officer-in-Charge)</option></select></label>
          <label class="field" v-if="m.holder==='alternate'"><span>Reason * <span class="hint">recorded as the delegation</span></span>
            <select v-model="m.reasonPick"><option value="" disabled>Choose the reason…</option><option v-for="x in reasons" :key="x" :value="x">{{x}}</option><option value="__other">Other (write it)</option></select></label>
          <label class="field" v-if="m.holder==='alternate'&&m.reasonPick==='__other'"><span>Reason *</span><input v-model="m.reason" maxlength="300" placeholder="Why this person acts"></label>
        </template>
        <template v-else>
          <label class="field"><span>Office *</span>
            <select v-model="m.office" :disabled="!!m.id" data-wf="office" @change="autoDesignation(false)"><option value="" disabled>Choose the office…</option>
              <option v-for="x in officeOptions(m)" :key="x.code" :value="x.code" :disabled="x.taken">{{x.code}}{{x.name&&x.name!==x.code?' — '+x.name:''}}{{x.note}}</option></select></label>
          <p class="small faint" v-if="!m.id&&offState==='loading'" data-wf="offices-loading">Reading the full office list…</p>
          <p class="small warn-text" v-else-if="!m.id&&offState==='failed'" data-wf="offices-failed">Only the offices already known are shown: the full office list could not be read just now. <button type="button" class="link small" @click="loadOffices(true)">Try again</button></p>
          <label class="field"><span>For *</span><select v-model="m.kind" :disabled="!!m.id" data-wf="kind"><option v-if="!m.id" value="both">Leave and Travel requests</option><option value="leave">Leave requests</option><option value="travel">Travel requests</option></select></label>
        </template>
        <label class="field" v-if="!m.id"><span>{{m.type==='role'?'Person *':'Department Head *'}}</span>
          <og-office-picker data-wf="person" :model-value="m.personId==null?'':String(m.personId)" @update:model-value="v=>m.personId=pidOf(v)" @change="autoDesignation(false)" :options="personOptions(m.type==='head'?m.office:'', m.altId)" :allow-empty="false" :limit="300" noun="person" search-placeholder="Type a name or position" :placeholder="people.length?'Choose the person…':(optBusy?'Loading the list…':'The list is empty')" :aria-label="m.type==='role'?'Person':'Department Head'"></og-office-picker></label>
        <div class="field" v-else><span>{{m.type==='role'?'Person':'Department Head'}}</span><span class="small" data-wf="person-now">Now: <b>{{m.personName}}</b> <span class="faint">(to change the person, remove this assignment and add a new one)</span></span></div>
        <div class="wf-notes" role="status" aria-live="polite" data-wf="person-notes">
          <p class="small warn-text" v-if="peopleSource==='accounts'" data-wf="people-fallback">HRMIS could not be read just now, so only people who have already signed in to PGR-WORKSPACE are listed. <button type="button" class="link small" @click="loadOptions()">Try again</button></p>
          <p class="small faint" v-else-if="!peopleComplete" data-wf="people-cut">The list is cut at 5,000 employees: someone who is not in it cannot be chosen here.</p>
          <p class="small faint" v-if="peopleSource==='hrmis'&&peopleHidden>0" data-wf="people-hidden">{{peopleHidden}} {{peopleHidden===1?'employee is':'employees are'}} not listed: their PGR-WORKSPACE account cannot sign in, their Leave and Travel access is switched off, or their HRMIS username is already used by someone else. Check Users &amp; Access Rights.</p>
          <p class="small faint" v-if="!m.id&&chosen(m.personId)&&!chosen(m.personId).account" data-wf="person-new">{{chosen(m.personId).name}} has not signed in to PGR-WORKSPACE yet. The assignment is saved now and takes effect when they sign in for the first time; they are not notified before then, so ask them to sign in once.</p>
        </div>
        <label class="field" v-if="m.type==='head'"><span>Alternate <span class="hint">acts when the head is the applicant or unavailable</span></span>
          <og-office-picker data-wf="alternate" :model-value="m.altId==null?'':String(m.altId)" @update:model-value="v=>m.altId=pidOf(v)" :options="altOptions(m)" :limit="300" noun="person" search-placeholder="Type a name or position" placeholder="None" aria-label="Alternate"></og-office-picker></label>
        <div class="wf-notes" role="status" aria-live="polite" data-wf="alternate-notes"><p class="small faint" v-if="m.type==='head'&&chosen(m.altId)&&!chosen(m.altId).account" data-wf="alternate-new">{{chosen(m.altId).name}} has not signed in to PGR-WORKSPACE yet: they can act as the alternate after signing in once, and are not notified before then.</p></div>
        <label class="field"><span>Designation <span v-if="m.type==='head'">*</span> <span class="hint">printed on the form</span></span>
          <select v-model="m.designation" data-wf="designation"><option value="">{{m.type==='head'?'Choose the designation…':'— none (the role name is used) —'}}</option><option v-for="d in designationChoices(m)" :key="d" :value="d">{{d}}</option></select></label>
        <div class="form-grid"><label class="field"><span>Effective from</span><input type="date" v-model="m.from"></label><label class="field"><span>Until</span><input type="date" v-model="m.to"></label></div>
        <div class="modal-foot"><button type="button" class="btn" @click="closeDialog">Cancel</button><button class="btn primary" :disabled="m.busy">{{m.busy?'Saving…':'Save'}}</button></div>
      </form>
    </div>
  </div>
</div>`;

const adminComponent = {
  props: {csrf:{type:String, default:''}},
  emits: ['toast', 'fail', 'go'],
  data() { return {o:null, error:'', busy:false, m:null, people:[], peopleSource:'', peopleComplete:true, peopleHidden:0, desig:{standard:[], positions:[]}, offices:[], optErr:'', optBusy:false, optsP:null, offState:'', opener:null, showAll:false, reasons:WF_ALT_REASONS}; },
  created() { this.load(); this.loadOptions(); },
  computed: {
    otherIssues() { return this.o ? this.o.issues.filter(i => i.action !== 'head') : []; },
    /** Offices that have no Department Head in effect, grouped so a long list stays short: both Leave and Travel missing / only one of them. */
    headGroups() {
      const by = {}; for (const i of (this.o ? this.o.issues : [])) if (i.action === 'head') (by[i.office] ||= {})[i.kind] = true;
      const both = [], leave = [], travel = [];
      for (const [office, k] of Object.entries(by)) { if (k.leave && k.travel) both.push(office); else if (k.leave) leave.push(office); else travel.push(office); }
      const s = a => a.sort((x, y) => x.localeCompare(y, undefined, {numeric:true, sensitivity:'base'}));
      return [{key:'both', kind:'both', offices:s(both), title:'Offices with no Department Head for Leave and Travel', note:'Press an office to choose its Department Head — the same person is assigned for both. An office that still has an assignment that is not in effect opens that assignment instead.'},
              {key:'leave', kind:'leave', offices:s(leave), title:'Offices with no Department Head for Leave', note:'Their employees cannot submit leave requests.'},
              {key:'travel', kind:'travel', offices:s(travel), title:'Offices with no Department Head for Travel', note:'Their employees cannot submit travel requests.'}];
    },
  },
  methods: {
    async call(action, o = {}) { const j = await http(ADMIN, this.csrf, {...o, params:{action, ...(o.params || {})}}); if (j.message && !o.quiet) this.$emit('toast', j.message); return j.data; },
    async load() { try { this.o = await this.call('overview', {quiet:true}); this.error = ''; } catch (e) { this.error = e.message; if (e.status === 401 || e.status === 419) this.$emit('fail', e); } },
    /** The people and designations the forms offer (one quick request). The dialogs wait for it; it never reads MasterList. */
    loadOptions() {
      this.optBusy = true; this.optErr = '';
      const run = (async () => {
        try { const x = await this.call('options', {quiet:true}); this.people = Object.freeze(((x && x.people) || []).map(p => Object.freeze(p))); this.peopleSource = (x && x.people_source) || ''; this.peopleComplete = !x || x.people_complete !== false || x.people_source === 'accounts'; this.peopleHidden = (x && x.people_hidden) || 0; this.desig = (x && x.designations) || this.desig; }
        catch (e) { this.optErr = 'The lists of people and designations could not be loaded: ' + e.message; if (e.status === 401 || e.status === 419) this.$emit('fail', e); }
        finally { this.optBusy = false; }
      })();
      this.optsP = run; return run;
    },
    /** The full office list (it also reads MasterList, which can be slow) is asked for only when a Department Head form is opened, and never waited for: the quick list is shown meanwhile. */
    async loadOffices(force) {
      if (this.offState === 'loading' || (this.offState === 'ok' && !force)) return;
      this.offState = 'loading';
      try {
        const x = await this.call('offices', {quiet:true});
        const list = Array.isArray(x) ? x : ((x && x.offices) || []);
        if (list.length) this.offices = list;
        this.offState = Array.isArray(x) || (x && x.complete) ? 'ok' : 'failed';
      } catch (e) { this.offState = 'failed'; if (e.status === 401 || e.status === 419) this.$emit('fail', e); }
    },
    officeList() { const base = this.offices.length ? this.offices : ((this.o && this.o.offices) || []); const seen = new Set(base.map(x => String(x.code).toUpperCase())); const extra = (this.o ? this.o.heads : []).map(h => String(h.office).toUpperCase()).filter((c, i, a) => !seen.has(c) && a.indexOf(c) === i).map(c => ({code:c, name:c})); return base.concat(extra); },
    officeName(code) { const x = this.officeList().find(y => String(y.code).toUpperCase() === String(code || '').toUpperCase()); return x ? x.name : code; },
    /** The assignment (any state) an office already has for a request type. The database keeps one per office and type, whether it is in effect or not. */
    existingHead(office, kind) {
      const c = String(office || '').toUpperCase(), kinds = kind === 'both' ? ['leave', 'travel'] : [kind];
      return (this.o && this.o.heads || []).find(h => String(h.office).toUpperCase() === c && kinds.includes(h.kind)) || null;
    },
    /** Offices for the dropdown. For a new assignment an office that already has a record for the chosen type is shown but cannot be chosen: an assignment that is in effect is edited from the table; one that is not in effect is opened from Needs attention. */
    officeOptions(m) {
      return this.officeList().map(x => {
        const rec = m.id ? null : this.existingHead(x.code, m.kind);
        const note = !rec ? '' : '  (' + (m.kind === 'both' ? (rec.kind === 'leave' ? 'Leave' : 'Travel') + ': ' : '') + (rec.state === 'in_effect' ? 'already has a Department Head' : 'has an assignment that is not in effect — edit it') + ')';
        return {...x, taken:!!rec, note};
      });
    },
    /** The people for the searchable picker (assets/office-picker.js): the same groups as before, name first, position as the second line. Kept until the list or the filter changes, so typing elsewhere in the form does not rebuild 5,000 rows. */
personOptions(office, except) {
  const k = office + '|' + except;
  if (this._po && this._po.src === this.people && this._po.k === k) return this._po.v;
  const v = [];
  for (const g of this.peopleGroups(office, except)) for (const p of g.rows) v.push({value:String(p.id), tag:'', name:p.label || p.name, sub:p.position || '', group:g.label});
  this._po = {src:this.people, k, v};
  return v;
},
altOptions(m) {
  const cur = m.altUnknown ? [{value:'__unknown', tag:'', name:'Now: ' + (m.altName || ''), sub:'not in the list now', group:'Current alternate'}] : [];
  return cur.concat(this.personOptions(m.office, m.personId));
},
/** A value chosen in the picker (always text) back to the id as the list holds it. */
pidOf(v) { if (!v) return ''; const p = this.people.find(x => String(x.id) === v); return p ? p.id : v; },
personLabel(p) { return (p.label || p.name) + (p.position ? ' — ' + p.position : ''); },
    /** The person chosen in a list (by HRMIS id), or null. */
    chosen(id) { return id && id !== '__unknown' ? (this.people.find(p => p.id === id) || null) : null; },
    /** The list in two groups: the people whose PGR-WORKSPACE login office is the chosen office (only people who have signed in have one), then every other employee, in the order the server sent (surname). A person already chosen in the other field is left out. */
    peopleGroups(office, except) {
      const rows = except ? this.people.filter(p => p.id !== except) : this.people;
      const here = office ? rows.filter(p => p.office === office) : [];
      const rest = here.length ? rows.filter(p => p.office !== office) : rows;
      const out = []; if (here.length) out.push({label:'Office ' + office + ' (this office)', rows:here});
      if (rest.length) out.push({label:here.length ? 'All other employees' : 'All employees', rows:rest});
      return out;
    },
    /** The person's own position first, then the designation an existing assignment already has, then the standard ones and every position in use. */
    designationChoices(m) {
      const out = [], seen = new Set(), add = v => { v = String(v || '').trim(); if (v && !seen.has(v.toLowerCase())) { seen.add(v.toLowerCase()); out.push(v); } };
      const p = this.people.find(x => x.id === m.personId); if (p) add(p.position);
      add(m.designation0); add(m.designation);
      (this.desig.standard || []).forEach(add); (this.desig.positions || []).forEach(add);
      return out;
    },
    /** Fills the designation for a new assignment (the Governor is always "Provincial Governor"; otherwise the person's position) — only while it is empty or still the value filled before. */
    autoDesignation(force) {
      const m = this.m; if (!m || m.id) return;
      const p = this.people.find(x => x.id === m.personId);
      const want = m.type === 'role' && m.role === 'governor' ? 'Provincial Governor' : (p && p.position) || (m.type === 'head' ? 'Department Head' : '');
      if (force || m.designation === '' || m.designation === m.auto) { m.designation = want; m.auto = want; }
    },
    /** Why an assignment is not in effect, in words. */
    stateNote(x) {
      switch (x.state) {
        case 'off': return 'switched off';
        case 'ended': return 'it ended on ' + (x.to || 'an earlier date');
        case 'scheduled': return 'it starts on ' + (x.from || 'a later date');
        case 'person_inactive': return 'the person’s account is not active';
        default: return 'not in effect';
      }
    },
    staleText(x) {
      switch (x.state) {
        case 'off': return 'It is switched off. Saving it switches it on again.';
        case 'ended': return 'It ended on ' + (x.to || 'an earlier date') + '. Change or clear the “Until” date and save to bring it back.';
        case 'scheduled': return 'It starts on ' + (x.from || 'a later date') + '; until then it is not used.';
        case 'person_inactive': return x.name + '’s account is not active, so this person cannot act on requests. ' + (x.role === undefined ? 'Choose a different Department Head.' : 'Add another person for this role, then remove this one.');
        default: return '';
      }
    },
    /** Opens a dialog, moves the focus into it, and remembers what to give the focus back to. */
    openDialog(m, opener) {
      if (!this.m) this.opener = opener || document.activeElement;
      this.m = m;
      this.$nextTick(() => { const b = this.$refs.dlg; if (!b) return; const f = b.querySelector('select:not([disabled]), input:not([disabled])'); (f || b).focus(); });
    },
    closeDialog() { if (!this.m) return; this.m = null; this.$nextTick(() => this.restoreFocus()); },
    restoreFocus() {
      const o = this.opener; this.opener = null;
      const t = o && o.isConnected && typeof o.focus === 'function' ? o : (this.$el && this.$el.querySelector ? this.$el.querySelector('[data-wf="add-head"]') : null);
      if (t) t.focus();
    },
    /** Esc closes; Tab stays inside the dialog. */
    dialogKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); this.closeDialog(); return; }
      if (e.key !== 'Tab') return;
      const box = this.$refs.dlg; if (!box) return;
      const f = [...box.querySelectorAll('button:not([disabled]), select:not([disabled]), input:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])')].filter(x => x.offsetParent !== null);
      if (!f.length) { e.preventDefault(); box.focus(); return; }
      const a = document.activeElement, inside = box.contains(a);
      if (e.shiftKey && (!inside || a === f[0] || a === box)) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && (!inside || a === f[f.length - 1])) { e.preventDefault(); f[0].focus(); }
    },
    async editRole(r, role) {
      const opener = document.activeElement;
      await this.optsP;   // the people list is what the form is made of
      const reason = r ? (r.reason || '') : '';
      this.openDialog({type:'role', title:r ? 'Edit assignment' : 'Add an assignment', id:r ? r.id : 0, version:r ? r.version : 0, role:r ? r.role : (role || 'hr_manager'), holder:r ? r.holder : 'primary', reason, reasonPick:reason === '' ? '' : (WF_ALT_REASONS.includes(reason) ? reason : '__other'),
        designation:r ? (r.designation || '') : '', designation0:r ? (r.designation || '') : '', auto:'', from:r ? (r.from || '') : '', to:r ? (r.to || '') : '', personId:r ? (r.person_key || '') : '', personName:r ? r.name : '',
        stale:r && r.state && r.state !== 'in_effect' ? this.staleText(r) : '', source:r || null, error:'', busy:false}, opener);
      if (!r) this.autoDesignation(true);
    },
    async editHead(h, office, kind) {
      const opener = document.activeElement;
      this.loadOffices();   // not awaited: the quick list shows meanwhile
      await this.optsP;
      const alt = h && h.alternate_person_key ? this.people.find(p => p.id === h.alternate_person_key) : null;
      this.openDialog({type:'head', title:h ? 'Edit Department Head' : 'Add a Department Head', id:h ? h.id : 0, version:h ? h.version : 0, office:h ? h.office : (office || ''), kind:h ? h.kind : (kind || 'both'),
        designation:h ? (h.designation || '') : '', designation0:h ? (h.designation || '') : '', auto:'', from:h ? (h.from || '') : '', to:h ? (h.to || '') : '',
        personId:h ? (h.person_key || '') : '', personName:h ? h.name : '', altId:alt ? alt.id : (h && h.alternate_id ? '__unknown' : ''), altName:h ? (h.alternate || '') : '', altUnknown:!!(h && h.alternate_id && !alt),
        stale:h && h.state && h.state !== 'in_effect' ? this.staleText(h) : '', source:h || null, error:'', busy:false}, opener);
      if (!h) this.autoDesignation(true);
    },
    /** The chip of an office: the office has no head in effect. When the database already keeps an assignment for it (switched off, ended, not started, or its person inactive) that one is opened; otherwise a new one is started. */
    assignOffice(office, kind) { return this.editOffice(null, office, kind); },   // v4.14.0: the office's row (opened when it already has a head), else a new one
    /** An assignment that is not in effect: remove it (recorded) and choose a new Department Head for the same office and request type. */
    async replaceHead(h) {
      if (!h || !this.m) return;
      if (!confirm('Remove the ' + (h.kind === 'leave' ? 'Leave' : 'Travel') + ' assignment of ' + h.name + ' for ' + h.office + ' and choose a new Department Head? The removal is recorded.')) return;
      const m = this.m; m.busy = true; m.error = '';
      try {
        await this.call('head_remove', {method:'POST', body:{id:h.id, version:h.version}});
        await this.load();
        await this.editHead(null, h.office, h.kind);
      } catch (e) { m.error = e.message; if (this.m === m) await this.load(); } finally { m.busy = false; }
    },
    async save() {
      const m = this.m; m.busy = true; m.error = '';
      try {
        const base = {from:m.from || null, to:m.to || null, designation:m.designation};
        if (m.type === 'role') {
          const reason = m.reasonPick === '__other' ? m.reason : m.reasonPick;
          const body = {...base, id:m.id || undefined, version:m.version || undefined, role:m.role, holder:m.holder, reason:m.holder === 'alternate' ? reason : ''};
          if (!m.id) { if (!m.personId) throw Error('Choose the person from the list.'); body.person_key = m.personId; }
          await this.call('role_save', {method:'POST', body});
        } else {
          if (!m.id) { if (!m.office) throw Error('Choose the office from the list.'); if (!m.personId) throw Error('Choose the Department Head from the list.'); }
          if (!m.designation) throw Error('Choose the designation from the list.');
          const body = {...base, id:m.id || undefined, version:m.version || undefined, kind:m.kind, office:m.office};
          if (!m.id) body.person_key = m.personId;
          if (!(m.altUnknown && m.altId === '__unknown')) body.alternate_person_key = m.altId || '';   // an alternate who is no longer in the list stays as it is until another one is chosen
          await this.call('head_save', {method:'POST', body});
        }
        await this.load(); this.closeDialog();
      } catch (e) { m.error = e.message; if (e.status === 401 || e.status === 419) this.$emit('fail', e); } finally { m.busy = false; }
    },
    /* ------------------------------------------------------------- v4.14.0: one row per office, Leave and Travel ticks, approvers */
    apvKinds(a) { return a.leave && a.travel ? 'Leave and Travel' : (a.leave ? 'Leave only' : 'Travel only'); },
    /** The other row of the same office that already holds a request type (a split office), or null. */
    otherRow(office, kind, exceptKey) { return ((this.o && this.o.office_rows) || []).find(r => r.office === String(office || '').toUpperCase() && r.key !== exceptKey && r[kind]) || null; },
    officeNote(code) { const rows = ((this.o && this.o.office_rows) || []).filter(r => r.office === String(code).toUpperCase() && r.name); return rows.length ? '  (has a Department Head - opens it)' : ''; },
    takenNotes(m) {
      const out = [];
      for (const k of ['leave', 'travel']) { if (!m[k] || (m.recs && m.recs[k])) continue; const r = this.otherRow(m.office, k, m.key); if (r) out.push('Saving makes this person the head for ' + (k === 'leave' ? 'Leave' : 'Travel') + ' requests of ' + r.office + ' instead of ' + r.name + '.'); }
      return out;
    },
    headOptions(m) { return this.personOptions(m.office, ''); },
    apvOptions(m) { const taken = new Set(m.apv.map(a => String(a.key)).concat(m.personId ? [String(m.personId)] : [])); return this.personOptions(m.office, '').filter(x => !taken.has(x.value)); },
    addApprover(v) {
      const m = this.m; if (!m || !v) return;
      const p = this.chosen(this.pidOf(v)); if (!p || m.apv.some(a => String(a.key) === String(p.id))) return;
      m.apv.push({key:p.id, name:p.name, position:p.position || '', leave:m.leave || !m.travel, travel:m.travel});
    },
    async editOffice(h, office, kind) {
      const opener = document.activeElement;
      this.loadOffices();
      await this.optsP;
      if (!h && office) { const ex = ((this.o && this.o.office_rows) || []).find(r => r.office === String(office).toUpperCase() && r.name); if (ex) h = ex; }
      const recs = h ? h.recs : {};
      this.openDialog({type:'office', title:h && h.name ? 'Edit Department Head of ' + h.office : 'Add a Department Head', key:h ? h.key : '', locked:!!(h && h.name), office:h ? h.office : (office || ''), recs,
        leave:h && h.name ? !!h.leave : (kind ? kind !== 'travel' : true), travel:h && h.name ? !!h.travel : (kind ? kind !== 'leave' : true),
        personId:h ? (h.person_key || '') : '', personKey0:h ? (h.person_key || '') : '', personName:h ? h.name : '', designation:h ? (h.designation || '') : '', designation0:h ? (h.designation || '') : '', auto:'',
        from:h ? (h.from || '') : '', to:h ? (h.to || '') : '', active:h ? h.active !== false : true,
        apv:(h ? h.approvers : []).filter(a => a.person_key).map(a => ({key:a.person_key, name:a.name, position:a.position || '', leave:!!a.leave, travel:!!a.travel})),
        stale:h && h.name && h.state && h.state !== 'in_effect' ? this.staleText(h) : '', error:'', busy:false}, opener);
      if (!h || !h.name) this.autoDesignation(true);
    },
    officeBody(m) {
      const body = {office:m.office, leave:!!m.leave, travel:!!m.travel, recs:m.recs || {}, designation:m.designation, from:m.from || null, to:m.to || null, active:m.active !== false};
      if (m.personId && m.personId !== m.personKey0) body.person_key = m.personId;
      if (this.o.approvers_ready) body.approvers = m.apv.map(a => ({person_key:String(a.key), leave:!!a.leave, travel:!!a.travel}));
      return body;
    },
    async saveOffice() {
      const m = this.m; m.busy = true; m.error = '';
      try {
        if (!m.office) throw Error('Choose the office from the list.');
        if (!m.personId) throw Error('Choose the Department Head from the list.');
        if (!m.leave && !m.travel) throw Error('Tick Leave, Travel or both. To take the Department Head off both, use Remove.');
        if (!m.designation) throw Error('Choose the designation from the list.');
        const none = m.apv.find(a => !a.leave && !a.travel); if (none) throw Error('Tick Leave, Travel or both for ' + none.name + ', or remove them.');
        await this.call('office_save', {method:'POST', body:this.officeBody(m)});
        await this.load(); this.closeDialog();
      } catch (e) { m.error = e.message; if (e.status === 401 || e.status === 419) this.$emit('fail', e); if (e.status === 409) this.load(); } finally { m.busy = false; }
    },
    /** A tick in the table: the row's head starts or stops deciding that request type (everything else stays). */
    async toggleKind(h, kind, ev) {
      const on = ev.target.checked, label = kind === 'leave' ? 'Leave' : 'Travel';
      const want = {leave:kind === 'leave' ? on : h.leave, travel:kind === 'travel' ? on : h.travel};
      if (!want.leave && !want.travel) { ev.target.checked = true; this.$emit('toast', 'A Department Head decides Leave, Travel or both. To take ' + h.name + ' off ' + h.office + ', use Remove.'); return; }
      const other = on ? this.otherRow(h.office, kind, h.key) : null;
      const ask = on ? (other ? 'Make ' + h.name + ' the head for ' + label + ' requests of ' + h.office + ' instead of ' + other.name + '?' : '') : 'Stop ' + h.name + ' deciding ' + label + ' requests of ' + h.office + '? Until another head is ticked for ' + label + ', its employees cannot submit ' + label.toLowerCase() + ' requests.';
      if (ask && !confirm(ask)) { ev.target.checked = !on; return; }
      this.busy = true;
      try { await this.call('office_save', {method:'POST', body:{office:h.office, leave:want.leave, travel:want.travel, recs:h.recs, designation:h.designation, from:h.from || null, to:h.to || null, active:h.active !== false}}); await this.load(); }
      catch (e) { ev.target.checked = !on; this.$emit('fail', e); await this.load(); } finally { this.busy = false; }
    },
    async removeOffice(h) {
      const what = h.name ? h.name + ' as Department Head of ' + h.office + ' (' + [h.leave && 'Leave', h.travel && 'Travel'].filter(Boolean).join(' and ') + ')' : 'the approvers of ' + h.office;
      if (!confirm('Remove ' + what + '? ' + (h.approvers.length ? 'When the office has no Department Head left, its approvers are removed too. ' : '') + 'The removal is recorded.')) return;
      this.busy = true;
      try {
        await this.call('office_remove', {method:'POST', body:{office:h.office, recs:h.recs}});   // with no head left the office's approvers go too
        await this.load();
      } catch (e) { this.$emit('fail', e); } finally { this.busy = false; }
    },
    async removeRole(r) { if (!confirm('Remove ' + r.name + ' as ' + (this.o.role_labels[r.role] || r.role) + '? Requests waiting at that step will need another assignment.')) return; try { await this.call('role_remove', {method:'POST', body:{id:r.id, version:r.version}}); await this.load(); } catch (e) { this.$emit('fail', e); } },
    async removeHead(h) { if (!confirm('Remove ' + h.name + ' as Department Head of ' + h.office + ' (' + h.kind + ')?')) return; try { await this.call('head_remove', {method:'POST', body:{id:h.id, version:h.version}}); await this.load(); } catch (e) { this.$emit('fail', e); } },
    async refresh(s) { this.busy = true; try { await this.call('refresh', {method:'POST', body:{id:s.id}}); await this.load(); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
  },
  template: ADMIN_TEMPLATE,
};

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-workflow', component); app.component('og-wf-admin', adminComponent); });
})();
