'use strict';
/*
 * DMTS inside PGR-WORKSPACE — desktop screens (component <og-dmts>). Server: dmts/api.php (same DMTS database as DMTS).
 * Views (v3.31): dm-track · dm-home · dm-my-created/-processing/-completed · dm-office-created/-processing/-completed · dm-queue-incoming/-pending/-released · dm-scan. Each sub-item is its own view (VIEWS below). Documents open in a side panel with their route and actions.
 * v3.29: My documents › Search (all of DMTS, details only where our office is on the route) and Watching; Handled by me;
 * Office queue › Expected today and Released by me; honest last-move lines; Remind <office>; watch star; deep links
 * (sessionStorage 'og-open-doc' / window event 'og-open-doc'; route rows carry data-anchor="r-<routeRowId>").
 * v4.0 phase 2: dm-all (All Offices) and the Super User block of the document panel — shown only for the delegated
 * document rights the server sends in init.su; every action is checked again on the server (dmts/api.php su_*).
 */
(() => {
const API = 'dmts/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const pad = n => String(n).padStart(2, '0');
const toDate = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T]?(\d{2})?:?(\d{2})?/); return m ? new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0)) : null; };
const stamp = v => { const d = toDate(v); if (!d) return '—'; const h = d.getHours(); return MON[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() + ' · ' + (h % 12 || 12) + ':' + pad(d.getMinutes()) + (h < 12 ? ' AM' : ' PM'); };
const short = v => { const d = toDate(v); return d ? MON[d.getMonth()] + ' ' + d.getDate() : '—'; };
const peso = v => v === null || v === undefined || v === '' ? '' : '₱' + Number(v).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
const held = m => m === null || m === undefined ? '' : m < 60 ? m + ' min' : m < 1440 ? Math.floor(m / 60) + ' h' : Math.floor(m / 1440) + ' day' + (Math.floor(m / 1440) === 1 ? '' : 's');
const STATUS = {IN_OFFICE:'In office', RECEIVED:'In office', CREATED:'Created', IN_TRANSIT:'In transit', FLOATING:'Floating', COMPLETED:'Completed', COMPLETE:'Completed', CANCELLED:'Cancelled', DELETED:'Deleted', REJECTED:'Rejected', SHIPPED:'Shipped'};
const STATUS_CLS = {IN_OFFICE:'approved', RECEIVED:'approved', CREATED:'received', IN_TRANSIT:'for_approval', FLOATING:'returned', COMPLETED:'completed', COMPLETE:'completed', CANCELLED:'cancelled', DELETED:'cancelled', SHIPPED:'for_approval'};
/* v4.0 phase 2: editable fields (labels for revisions) and Super User action names — the server's lists decide what can change */
const SU_FIELD = {payee:'Payee', purpose:'Purpose', amount:'Amount', pr_no:'PR no.', obr_no:'ObR no.', voucher_no:'DV no.', bac_no:'BAC no.', po_no:'PO no.', jev_no:'JEV no.',
  document_type:'Document type', document_number:'Document no.', document_title:'Title', requested_action:'Requested action', deadline_date:'Deadline', contact_person:'Contact person', contact_number:'Contact number', description:'Description'};
const SU_ACTION = {COMPLETE:'Marked completed', DELETE:'Deleted', EDIT:'Edited', CREATE:'Created for an office'};
const ACTION = {IN:'Received', RECEIVE:'Received', CREATE:'Created', CREATED:'Created', OUT:'Sent', OUTGOING:'Sent', COMPLETE:'Completed', COMPLETED:'Completed', REMARK:'Remark', CANCEL:'Cancelled', DELETE:'Deleted', REJECT:'Rejected',
  SHIP_TAG:'Tagged for shipping', SHIP_ADD:'Added to a waybill', SHIPPED:'Shipped', SHIP_ISSUE:'Not received on arrival', SHIP_UNTAG:'Removed from shipping'};   // v4.6.3: Ship Document
/* v3.31: every sidebar sub-item is a view: its area (my · office · queue) and the list tab it shows */
const VIEWS = {'dm-my-created':{area:'my', tab:'created'}, 'dm-my-processing':{area:'my', tab:'processing'}, 'dm-my-completed':{area:'my', tab:'completed'},
  'dm-office-created':{area:'office', tab:'created'}, 'dm-office-processing':{area:'office', tab:'processing'}, 'dm-office-completed':{area:'office', tab:'completed'},
  'dm-queue-incoming':{area:'queue', tab:'incoming'}, 'dm-queue-pending':{area:'queue', tab:'pending'}, 'dm-act-pending':{area:'act', tab:'pending'}, 'dm-queue-released':{area:'queue', tab:'released'},
  'dm-act-released':{area:'act', tab:'released'},
  'dm-my-transferred':{area:'my', tab:'transferred'}, 'dm-act-incoming':{area:'act', tab:'incoming'}, 'dm-act-transferred':{area:'act', tab:'transferred'}};
/* Page tabs (the row of tabs at the top of a page). Their value is the list filter. */
const PAGE_TABS = {'my:transferred':[['', 'All'], ['accepted', 'Accepted'], ['pending', 'Pending Acceptance']], 'act:transferred':[['', 'All'], ['accepted', 'Accepted'], ['pending', 'Pending Acceptance']],'act:released':[['pending', 'Pending Receipt'], ['confirmed', 'Receipt Confirmed']],'my:created':[['', 'All'], ['in_office', 'In Office'], ['released', 'Released']], 'office:created':[['', 'All'], ['in_office', 'In Office'], ['released', 'Released']], 'my:processing':[['', 'All'], ['followup', 'Needs Follow-Up']], 'office:processing':[['', 'All'], ['followup', 'Needs Follow-Up']],
  'queue:incoming':[['', 'Addressed to us'], ['floating', 'Floating']], 'act:pending':[['', 'All'], ['overdue', 'Overdue'], ['followup', 'Follow-Up']], 'act:released':[['pending', 'Pending Receipt'], ['confirmed', 'Receipt Confirmed'], ['history', 'Transaction History']], 'queue:pending':[['', 'All'], ['overdue', 'Overdue'], ['followups', 'Follow-ups'], ['red', 'Red alerts']],
  'queue:released':[['pending', 'Pending Receipt'], ['confirmed', 'Receipt Confirmed']]};
/* Filter chips, shown on the left under the tabs. */
const TONE = {pending:'tone-red', 'released-pending':'tone-red', red:'tone-red', followup:'tone-red', confirmed:'tone-green', 'released-confirmed':'tone-green', overdue:'tone-orange', followups:'tone-yellow'};
const CHIPS = {released:[['released-pending', 'Pending Receipt'], ['released-confirmed', 'Receipt Confirmed']]};
const TAB_LABEL = {created:'Created', processing:'Processing', completed:'Completed', incoming:'Incoming', pending:'Pending', released:'Released', received:'Received', transferred:'Transferred'};
/* v3.35: inside My Actions the colours differ: Overdue red, Follow-Up yellow */
const ACT_TONE = {overdue:'tone-red', followup:'tone-yellow'};
const ADMIN_TABS = [['dashboard','Admin dashboard'],['users','Users'],['offices','Offices & sub-offices'],['rule','Aging rule'],['transit','In-transit report'],['audit','Audit log'],['indexes','Indexing status']];
const REPORTS = {aging:'Aging report', transit:'In-transit report', created:'Most created'};
const HINT = {incoming:'Documents a co-worker transferred to me. Accept each one to take it over', transferred:'Documents I transferred to a co-worker in our department. Pending until they accept', received:'Documents from other departments that I received and that are still with me', created:'Documents I created (My Documents) or created by anyone in our office (the office documents list)', processing:'Moving through other offices (overdue = 3+ days since the last receipt)', completed:'Created documents that are complete',
  incoming:'Sent to our office, not yet received. Released and not received after 48 working hours (Mon–Fri 08:00–17:00) raises an alert.', pending:'Received and still in our office. Overdue = 3 days or more since receipt. Red alerts = more than 15 days in our office.',
  released:'Sent out by our office. Pending Receipt: the next office has not received it yet.', followups:'Follow-ups sent to me by other offices',
  waiting:'I released these and no office has received them yet', here:'I handled these and they are still in our office'};

const TEMPLATE = `
<div class="dm">
  <!-- ======================================================== HOME -->
  <!-- v3.29: Tracking System · Track a document (search all of DMTS; Scan = camera or typed/scanned code) -->
  <section v-if="view==='dm-track'" class="dm-track">
    <div class="page-head dm-track-head"><div><h1>Track Document</h1>
      <p>Search all of DMTS. Every DMTS user sees the full details of any document.</p></div></div>
    <form class="dm-track-bar" role="search" @submit.prevent="trkRun(true)">
      <og-icon name="search"></og-icon>
      <input ref="trkBox" type="search" v-model="trk.q" @input="trkSoon" placeholder="Search tracking no., payee, purpose, office or person" aria-label="Search Track Document (all of DMTS)" autocomplete="off" spellcheck="false" enterkeyhint="search">
      <button type="submit" class="btn primary dm-track-go" :disabled="trk.busy">Search</button>
      <button type="button" class="btn" :disabled="trk.cam" @click="trkScan" title="Scan a QR code or barcode with the camera"><og-icon name="inbox" class="sm"></og-icon>Scan</button>
    </form>
    <p class="small muted dm-track-hint">Results appear as you type, from 3 characters. Every word must match somewhere. Examples: OG-P-261007-014 (tracking no.), supplies (purpose), an office name, a payee. An exact tracking number opens the document.</p>
    <div class="dm-searching" v-if="trk.busy" role="status" aria-live="polite"><div class="dm-searching-bar"><i></i></div><span>Searching Document Management Tracking System…</span></div>
    <div class="dm-track-cam card" v-if="trk.cam"><video ref="trkVideo" playsinline muted></video>
      <div class="small">Point the camera at the code. <button class="btn text sm" @click="trkStopCam">Cancel</button></div></div>
    <div class="callout warn" v-if="trk.error"><og-icon name="alert"></og-icon><div class="small">{{trk.error}}</div></div>
    <div class="db-count" v-if="trk.searched">{{trk.busy?'Searching…':trk.total+' document'+(trk.total===1?'':'s')+' for “'+trk.searched+'”'}}</div>
    <div class="table-wrap" v-if="trk.rows.length"><table class="db dm-table">
      <colgroup><col style="width:44px"><col style="width:186px"><col><col style="width:116px"><col style="width:176px"><col style="width:112px"></colgroup>
      <thead><tr><th></th><th>Tracking no. · type</th><th>Purpose / title · payee</th><th>Where</th><th>Status</th><th>Last move</th></tr></thead>
      <tbody><tr v-for="r in trk.rows" :key="r.kind+r.id" @click="openDoc(r.code)" :class="{tracked:doc.code===r.code}">
        <td @click.stop><button type="button" class="dm-star" :class="{on:isWatched(r)}" @click="toggleWatch(r.code, r)" :aria-pressed="isWatched(r)" :aria-label="(isWatched(r)?'Stop watching ':'Watch ')+r.code" :title="isWatched(r)?'Watching — click to stop':'Watch: get notified when it moves'">{{isWatched(r)?'★':'☆'}}</button></td>
        <td><div class="track-code num dm-ell">{{r.code}}</div><div class="dm-sub dm-ell" :title="r.type">{{r.type||'—'}}</div></td>
        <td class="title-cell"><template v-if="r.restricted"><div class="dm-restricted small">Details hidden — not on this document’s route</div></template><template v-else><div class="dm-clamp2" :title="r.purpose">{{r.purpose||'—'}}</div><div class="dm-sub dm-ell" v-if="r.payee&&r.payee!=='—'" :title="r.payee">{{r.payee}}</div></template></td>
        <td class="small dm-where" :title="where(r)"><b>{{whereParts(r)[0]}}</b><template v-if="whereParts(r)[1]"> →<div class="dm-ell faint">{{whereParts(r)[1]}}</div></template></td>
        <td><span class="tag dot nowrap" :class="STATUS_CLS[r.status]">{{STATUS[r.status]||r.status||'—'}}</span></td>
        <td class="small"><div class="dm-move" v-if="r.move" :title="r.move">{{r.move}}</div><div class="dm-warn small" v-if="r.warn"><og-icon name="alert" class="sm"></og-icon>{{r.warn}}</div></td></tr></tbody></table></div>
    <p class="empty" v-if="!trk.busy&&trk.searched&&!trk.rows.length">No document matches “{{trk.searched}}”. Try fewer words, or the tracking number.</p>
    <p class="empty" v-if="!trk.searched">Type at least 3 characters — a tracking number, a payee, a purpose, an office or a person’s name.</p>
    <div class="dm-track-more" v-if="trk.more"><button class="btn" :disabled="trk.busy" @click="trkRun(false, trk.page+1)">Show more</button></div>
  </section>
  <section v-if="view==='dm-home'" :class="{'dm-embed':embed}">
    <div class="section-head dm-embed-head" v-if="embed"><h2><og-icon name="inbox" class="sm"></og-icon>Documents <span class="small muted">· {{me.display}}</span></h2>
      <span class="dm-embed-acts"><button class="btn sm" @click="go('dm-track')"><og-icon name="search" class="sm"></og-icon>Track</button><button class="btn sm" @click="go('dm-scan')"><og-icon name="inbox" class="sm"></og-icon>Scan</button><button class="btn sm primary" @click="openCreate()"><og-icon name="plus" class="sm"></og-icon>Create document</button></span></div>
    <div class="page-head" v-else><div><div class="page-icon"><og-icon name="inbox"></og-icon></div><h1>Tracking Dashboard</h1>
      <p>DMTS inside OG — {{me.display}}<template v-if="me.officeName&&me.officeName!==me.display"> · {{me.officeName}}</template>. Same documents, same tracking numbers, same route as DMTS.</p></div>
      <div class="page-actions"><button class="btn primary" @click="openCreate()"><og-icon name="plus" class="sm"></og-icon>Create document</button></div></div>
    <div class="dm-action-grid">
      <button class="dm-action" v-for="a in actionCards" :key="a.key" :class="{hot:a.n>0}" @click="go(a.view, a.tab, a.filter)">
        <span class="dm-action-n num">{{a.n===null?'—':a.n}}</span><span class="dm-action-label">{{a.label}}</span><span class="dm-action-sub">{{a.sub}}</span></button>
    </div>
    <div class="callout warn" v-if="countErrors"><og-icon name="alert"></og-icon><div class="small">Some counts could not be computed by DMTS in time (shown as —). Ask IT to run <code>database/010_dmts_recommended_indexes.sql</code> on PGR-DMTS, off-hours.</div></div>
    <div class="dm-home-cols">
      <div class="card"><div class="section-head"><h2>Expected incoming</h2><button class="link small" @click="go('dm-queue-incoming')">See all</button></div>
        <div class="dm-mini" v-for="r in homeIncoming" :key="r.kind+r.id" @click="openDoc(r.code)"><span class="track-code num">{{r.code}}</span><span class="grow">{{r.purpose||r.type}}<span class="small faint"> · from {{r.from||'—'}}</span></span><span class="small faint nowrap">{{short(r.at)}}</span></div>
        <p class="empty left small" v-if="!homeIncoming.length">Nothing on its way to {{me.display}}.</p></div>
      <div class="card"><div class="section-head"><h2>My documents — latest moves</h2><button class="link small" @click="go('dm-my-created')">See all</button></div>
        <div class="dm-mini" v-for="r in homeMine" :key="r.kind+r.id" @click="openDoc(r.code)"><span class="track-code num">{{r.code}}</span><span class="grow">{{r.purpose||r.type}}<span class="small faint"> · {{where(r)}}</span></span><span class="small faint nowrap">{{short(r.at)}}</span></div>
        <p class="empty left small" v-if="!homeMine.length">You have not created documents yet.</p></div>
    </div>
  </section>

  <!-- ======================================================== LISTS (My documents / All office documents / Office queue) -->
  <section v-if="area">
    <div class="page-head"><div><div class="page-icon"><og-icon :name="area==='queue'?'inbox':area==='my'?'user':area==='act'||area==='handled'?'check':'users'"></og-icon></div>
      <h1>{{headTitle}}</h1>
      <p>{{area==='my'?'Documents I created.':area==='office'?'Created by anyone in '+me.display+'.':area==='handled'?'Documents I received or released at any point — including ones other people created.':area==='act'?'Documents from other departments that I received.':'Documents routed to '+me.display+'.'}}</p></div>
      <div class="page-actions"><button class="btn primary" @click="openCreate()" v-if="area==='my'||area==='office'"><og-icon name="plus" class="sm"></og-icon>Create document</button><button class="btn primary" @click="go('dm-scan')" v-else-if="area==='queue'" data-tip="Receive or send documents by scanning one barcode after another"><og-icon name="inbox" class="sm"></og-icon>Scan Document</button></div></div>
    <div class="db-bar">
      <div class="db-tabs" role="tablist" v-if="pageTabs.length"><button class="db-tab" v-for="t in pageTabs" :key="t[0]" :class="[{on:filterOn(t[0])}, tone(t[0])]" @click="setFilter(t[0])">{{t[1]}}<span class="n-pill" :class="tone(t[0])" v-if="badge(t[0]) !== null">{{badge(t[0])}}</span></button></div>
      <div class="db-tools"><input type="search" v-model="list.q" @input="searchSoon" placeholder="Tracking no., type, payee, purpose…" aria-label="Search"></div>
    </div>
    <div class="dm-sub dm-sub-left">
      <span class="small muted">{{HINT[list.tab]}}</span>
      <div class="filter-chips dm-chips-left" v-if="chipsFor.length"><button class="chip" v-for="f in chipsFor" :key="f[0]" :class="[{on:list.filter===f[0]}, tone(f[0])]" @click="setFilter(f[0])"><og-icon v-if="f[0]==='overdue'" name="alert" class="sm"></og-icon>{{f[1]}}<span class="n-pill" :class="tone(f[0])" v-if="badge(f[0]) !== null">{{badge(f[0])}}</span></button></div>
    </div>
    <div class="bulk-bar" v-if="picked.length">
      <strong class="num">{{picked.length}} selected</strong>
      <button class="btn sm primary" v-if="canBulkReceive" :disabled="busy" @click="receive(picked)">{{'Receive at '+me.display}}</button>
      <button class="btn sm primary" v-if="canBulkSend" :disabled="busy" @click="openSend(picked)">Send…</button>
      <button class="btn sm" @click="printSlips(picked)"><og-icon name="printer" class="sm"></og-icon>Print slips</button>
      <button class="btn sm" v-if="fuCan" @click="assignFollowup(picked)" data-tip="Give these documents to the staff as a follow-up task"><og-icon name="check" class="sm"></og-icon>Assign follow-up…</button>
      <button class="btn sm ghost" @click="picked=[]">Clear</button>
    </div>
    <div class="db-count">{{list.busy?'Loading…':list.total+' document'+(list.total===1?'':'s')}}</div>
    <div class="table-wrap" v-if="!isFollowList"><table class="db dm-table">
      <colgroup><col v-if="canPick" style="width:40px"><col style="width:186px"><col><col style="width:116px"><col style="width:176px"><col style="width:112px"><col style="width:68px"></colgroup>
      <thead><tr><th class="check-col" v-if="canPick"><input type="checkbox" :checked="allPicked" @change="toggleAll" aria-label="Select all"></th><th>Tracking no. · type</th><th>Purpose / title · payee</th><th class="right">Amount</th><th>Where</th><th>Status</th><th>When</th></tr></thead>
      <tbody><tr v-for="r in list.rows" :key="r.kind+r.id" @click="openDoc(r.code)" :class="{tracked:doc.code===r.code}">
        <td class="check-col" v-if="canPick" @click.stop><input type="checkbox" :value="r.code" v-model="picked" :aria-label="'Select '+r.code"></td>
        <td><div class="dm-codeline"><span class="track-code num dm-ell">{{r.code}}</span></div><div class="dm-sub dm-ell" :title="r.type">{{r.type||'—'}}</div></td>
        <td class="title-cell"><template v-if="r.restricted"><div class="dm-restricted small">Details hidden — {{me.display}} is not on this document’s route</div></template><template v-else><div class="dm-clamp2" :title="r.purpose">{{r.purpose||'—'}}</div><div class="dm-sub dm-ell" v-if="r.payee&&r.payee!=='—'" :title="r.payee">{{r.payee}}</div></template>
          <div class="dm-move small" v-if="r.move" :title="r.move">{{r.move}}</div><div class="dm-warn small" v-if="r.warn"><og-icon name="alert" class="sm"></og-icon>{{r.warn}}</div><div class="dm-acts" v-if="rowActions(r).length"><button v-for="a in rowActions(r)" :key="a.label" type="button" class="btn sm" :class="a.cls" :disabled="busy" @click.stop="a.run(r)">{{a.label}}</button></div></td>
        <td class="right num nowrap">{{peso(r.amount)}}</td>
        <td class="small dm-where" :title="where(r)"><b>{{whereParts(r)[0]}}</b><template v-if="whereParts(r)[1]"> →<div class="dm-ell faint">{{whereParts(r)[1]}}</div></template><div class="faint" v-if="r.heldMinutes!==undefined&&r.heldMinutes!==null&&!r.completed">held {{held(r.heldMinutes)}}</div><div class="faint" v-else-if="r.sinceMinutes!==undefined&&r.sinceMinutes!==null&&!r.completed">{{held(r.sinceMinutes)}} since last move</div></td>
        <td><span class="tag dot nowrap" :class="STATUS_CLS[r.status]">{{STATUS[r.status]||r.status||'—'}}</span></td>
        <td class="small nowrap">{{short(r.at)}}</td></tr></tbody></table></div>
    <div class="table-wrap" v-else><table class="db dm-table">
      <colgroup><col style="width:186px"><col style="width:200px"><col><col style="width:160px"><col style="width:112px"></colgroup>
      <thead><tr><th>Tracking no.</th><th>From</th><th>Message</th><th>Sent</th><th>Still with us</th></tr></thead>
      <tbody><tr v-for="r in list.rows" :key="'f'+r.id" @click="openDoc(r.code)">
        <td class="nowrap"><span class="track-code num">{{r.code}}</span></td><td class="small"><div class="dm-ell" :title="r.from">{{r.from}}</div><div class="faint dm-ell">{{r.fromOffice}}</div></td>
        <td class="small"><div class="dm-clamp2" :title="r.message">{{r.message}}</div></td><td class="small nowrap">{{stamp(r.at)}}</td><td><span class="tag" :class="r.pending?'for_approval':'completed'">{{r.pending?'Yes':'Moved on'}}</span></td></tr></tbody></table></div>
    <p class="empty" v-if="!list.busy&&!list.rows.length">Nothing here.</p>
    <div class="callout warn" v-if="list.error"><og-icon name="alert"></og-icon><div class="small">{{list.error}}</div></div>
    <div class="pager" v-if="list.total>list.pageSize"><button class="btn sm" :disabled="list.page<=1" @click="load(list.page-1)">Previous</button><span class="small">Page {{list.page}} of {{Math.ceil(list.total/list.pageSize)}}</span><button class="btn sm" :disabled="!list.more" @click="load(list.page+1)">Next</button></div>
  </section>

  <!-- ======================================================== ALL OFFICES (v4.0 phase 2 · Super User document rights) -->
  <section v-if="view==='dm-all'" class="su-all">
    <div class="page-head"><div><div class="page-icon"><og-icon name="shield"></og-icon></div><h1>All Offices</h1>
      <p>Documents of every office, at every stage. You see this list because you hold Super User document rights. Every change you make here is recorded with your reason.</p></div>
      <div class="page-actions"><button class="btn primary" v-if="suCan('create_any')&&su.ready" @click="openCreate()"><og-icon name="plus" class="sm"></og-icon>Create for an office</button></div></div>
    <div class="callout warn" v-if="su.setup"><og-icon name="alert"></og-icon><div class="small">{{su.setup}} Viewing works; changes stay off until then.</div></div>
    <div class="db-bar">
      <div class="db-tabs" role="tablist" aria-label="Stage"><button class="db-tab" role="tab" v-for="(label,k) in su.tabs" :key="k" :aria-selected="all.tab===k" :class="{on:all.tab===k}" @click="setAllTab(k)">{{label}}</button></div>
      <div class="db-tools su-tools">
        <select v-model="all.office" @change="loadAll(1)" aria-label="Office"><option value="">Every office</option>
          <optgroup label="Offices"><option v-for="o in su.allOffices.main" :key="'m'+o.ab" :value="o.ab">{{o.name}} ({{o.ab}})</option></optgroup>
          <optgroup label="Sub-offices" v-if="su.allOffices.sub.length"><option v-for="o in su.allOffices.sub" :key="'s'+o.ab" :value="o.ab">{{o.name}} (SUB)</option></optgroup></select>
        <select v-model="all.kind" @change="loadAll(1)" aria-label="Kind of document"><option value="">Every kind</option><option v-for="(label,k) in su.kinds" :key="k" :value="k">{{label}}</option></select>
        <input type="search" v-if="suCan('search_all')" v-model="all.q" @input="allSoon" placeholder="Tracking no., payee, purpose, office, person…" aria-label="Search all offices">
      </div>
    </div>
    <p class="small muted su-hint" v-if="!suCan('search_all')">Searching by words across all offices needs the right “Search documents across all offices”. Use the stage, office and kind filters instead.</p>
    <div class="bulk-bar" v-if="all.picked.length">
      <strong class="num">{{all.picked.length}} selected</strong>
      <button class="btn sm" v-if="suCan('print_all')&&all.tab!=='removed'" @click="printSlips(all.picked)"><og-icon name="printer" class="sm"></og-icon>Print slips</button>
      <button class="btn sm primary" v-if="suCan('complete_all')&&su.ready&&!['completed','removed'].includes(all.tab)" :disabled="busy" @click="openSu('su-complete', all.picked)"><og-icon name="check" class="sm"></og-icon>Mark completed…</button>
      <button class="btn sm danger" v-if="suCan('delete_all')&&su.ready&&all.tab!=='removed'" :disabled="busy" @click="openSu('su-delete', all.picked)">Delete…</button>
      <button class="btn sm ghost" @click="all.picked=[]">Clear</button>
    </div>
    <div class="db-count">{{all.busy?'Loading…':all.total.toLocaleString()+' document'+(all.total===1?'':'s')}}</div>
    <div class="table-wrap" v-if="all.rows.length"><table class="db dm-table">
      <colgroup><col v-if="allCanPick" style="width:40px"><col style="width:186px"><col><col style="width:116px"><col style="width:176px"><col style="width:112px"><col style="width:68px"></colgroup>
      <thead><tr><th class="check-col" v-if="allCanPick"><input type="checkbox" :checked="allAllPicked" @change="toggleAllPicked" aria-label="Select all on this page"></th><th>Tracking no. · type</th><th>Purpose / title · payee</th><th class="right">Amount</th><th>Where</th><th>Status</th><th>When</th></tr></thead>
      <tbody><tr v-for="r in all.rows" :key="r.kind+r.id" @click="openDoc(r.code)" :class="{tracked:doc.code===r.code, 'su-removed':r.removed}">
        <td class="check-col" v-if="allCanPick" @click.stop><input type="checkbox" :value="r.code" v-model="all.picked" :aria-label="'Select '+r.code"></td>
        <td><div class="dm-codeline"><span class="track-code num dm-ell">{{r.code}}</span></div><div class="dm-sub dm-ell" :title="r.type">{{r.type||'—'}}</div></td>
        <td class="title-cell"><div class="dm-clamp2" :title="r.purpose">{{r.purpose||'—'}}</div><div class="dm-sub dm-ell" v-if="r.payee&&r.payee!=='—'" :title="r.payee">{{r.payee}}</div>
          <div class="dm-sub dm-ell su-creator" v-if="r.creator||r.creatorOffice">Created by {{r.creator||'—'}}<template v-if="r.creatorOffice"> of {{r.creatorOffice}}</template></div></td>
        <td class="right num nowrap">{{peso(r.amount)}}</td>
        <td class="small dm-where" :title="where(r)"><b>{{whereParts(r)[0]}}</b><template v-if="whereParts(r)[1]"> →<div class="dm-ell faint">{{whereParts(r)[1]}}</div></template><div class="faint" v-if="r.heldMinutes!==undefined&&r.heldMinutes!==null&&!r.completed&&!r.removed">held {{held(r.heldMinutes)}}</div></td>
        <td><span class="tag dot nowrap" :class="STATUS_CLS[r.status]">{{STATUS[r.status]||r.status||'—'}}</span></td>
        <td class="small nowrap">{{short(r.at)}}</td></tr></tbody></table></div>
    <p class="empty" v-if="!all.busy&&!all.rows.length&&!all.error">No document in this stage<template v-if="all.office"> for {{all.office}}</template>.</p>
    <div class="callout warn" v-if="all.error"><og-icon name="alert"></og-icon><div class="small">{{all.error}}</div></div>
    <div class="pager" v-if="all.total>all.pageSize"><button class="btn sm" :disabled="all.page<=1||all.busy" @click="loadAll(all.page-1)">Previous</button><span class="small">Page {{all.page}} of {{Math.ceil(all.total/all.pageSize)}}</span><button class="btn sm" :disabled="!all.more||all.busy" @click="loadAll(all.page+1)">Next</button></div>
  </section>

  <!-- ======================================================== SCAN TO RECEIVE -->
  <section v-if="view==='dm-scan'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="inbox"></og-icon></div><h1>Scan Document</h1>
      <p v-if="scan.mode==='transfer'">Scan the slips you want to hand over, choose the co-worker, then transfer them all in one go. Most scanners press Enter by themselves.</p>
      <p v-else>Scan one slip after another — each document is {{scan.mode==='send'?'sent':'received'}} the moment its barcode is read. Most scanners press Enter by themselves.</p></div></div>
    <div class="card dm-cscan">
      <div class="dm-cscan-row"><span class="dm-cscan-label">Action</span>
        <div class="dm-radios" role="radiogroup" aria-label="Action">
          <button type="button" role="radio" :aria-checked="scan.mode==='receive'" :class="{on:scan.mode==='receive'}" @click="setScanMode('receive')"><i></i>Receive at {{me.display}}</button>
          <button type="button" role="radio" :aria-checked="scan.mode==='send'" :class="{on:scan.mode==='send'}" @click="setScanMode('send')"><i></i>Send outgoing</button>
          <span class="dm-radios-break" role="separator" aria-hidden="true"></span>
          <span class="dm-radios-tag">Within your office</span>
          <button type="button" role="radio" :aria-checked="scan.mode==='transfer'" :class="{on:scan.mode==='transfer'}" @click="setScanMode('transfer')"><i></i>Transfer document</button></div></div>
      <div class="dm-cscan-row" v-if="scan.mode==='transfer'"><span class="dm-cscan-label">Transfer to</span>
        <div><select v-model="scan.to" aria-label="Co-worker" @change="focusScan"><option value="">Choose a co-worker in {{me.display}}…</option>
            <option v-for="p in scan.people" :key="p.id" :value="p.id">{{p.name}}</option></select>
          <div class="small muted">They accept the batch under My Actions &gt; Incoming. Stays selected for every scan until you change it.</div></div></div>
      <div class="dm-cscan-row" v-if="scan.mode==='send'"><span class="dm-cscan-label">Destination office</span>
        <div><og-office-picker v-model="scan.dest" :options="destOptions()" placeholder="Floating — any office can receive" aria-label="Destination office" @change="focusScan"></og-office-picker>
          <div class="small muted">Stays selected for every scan until you change it.</div></div></div>
      <form class="dm-cscan-input" @submit.prevent="scanOne">
        <input ref="scanBox" v-model="scan.code" placeholder="Scan or type a tracking number, then Enter" autocomplete="off" autofocus aria-label="Tracking number">
        <button class="btn primary" :disabled="!scan.code.trim()||scan.busy">{{scan.mode==='send'?'Send':scan.mode==='transfer'?'Add':'Receive'}}</button></form>
      <label class="check dm-cscan-open"><input type="checkbox" v-model="scan.openAfter"> Open each document after scanning <span class="small faint">· leave off for fast batches</span></label>
      <div class="dm-notice" :class="notice.tone" v-if="notice&&notice.source==='scan'" role="status"><og-icon name="check"></og-icon><div class="grow"><b>{{notice.title}}</b><span>{{notice.detail}}</span><span class="dm-notice-fail" v-for="m in notice.failed" :key="m">{{m}}</span></div><button class="btn text sm" @click="notice=null" aria-label="Dismiss">Dismiss</button></div>
      <div class="dm-cscan-log dm-cscan-queue" v-if="scan.mode==='transfer'">
        <div class="dm-cscan-head"><strong>Ready to transfer</strong><span class="badge b-ok" v-if="scan.queue.length">{{scan.queue.length}}</span>
          <span style="flex:1"></span><button class="btn text sm" v-if="scan.queue.length" @click="scan.queue=[]">Clear</button></div>
        <div class="dm-cscan-item ok" v-for="c in scan.queue" :key="c"><span class="dm-cscan-ic">✓</span><span class="track-code num">{{c}}</span><span class="dm-cscan-msg">Held by you · ready</span>
          <button class="btn text sm" @click="openDoc(c)">Open</button><button class="btn text sm" @click="unqueue(c)" :aria-label="'Remove '+c">Remove</button></div>
        <p class="empty left small" v-if="!scan.queue.length">Scanned documents wait here until you press Transfer. Only documents you are holding can be added.</p>
        <div class="dm-cscan-foot"><span class="small muted" v-if="!scan.to&&scan.queue.length">Choose a co-worker above.</span><span style="flex:1"></span>
          <button class="btn primary" :disabled="!scan.queue.length||!scan.to||scan.busy" @click="runTransfer">{{scan.busy?'Transferring…':'Transfer '+scan.queue.length+' document'+(scan.queue.length===1?'':'s')+(toName?' to '+toName:'')}}</button></div>
      </div>
      <div class="dm-cscan-log">
        <div class="dm-cscan-head"><strong>This session</strong><span class="badge b-ok" v-if="scanOk.length">{{scanOk.length}} {{scan.mode==='send'?'sent':scan.mode==='transfer'?'transferred':'received'}}</span><span class="badge b-err" v-if="scan.log.length-scanOk.length">{{scan.log.length-scanOk.length}} not done</span>
          <span style="flex:1"></span><label class="check small"><input type="checkbox" v-model="scan.sound"> Sound on each scan</label></div>
        <div class="dm-cscan-item" v-for="(x,i) in scan.log" :key="i" :class="x.ok?'ok':'bad'">
          <span class="dm-cscan-ic">{{x.ok?'✓':'×'}}</span><span class="track-code num">{{x.code}}</span><span class="dm-cscan-msg" :title="x.message">{{x.message}}</span><span class="small faint mono">{{x.time}}</span>
          <button class="btn text sm" @click="openDoc(x.code)">Open</button></div>
        <p class="empty left small" v-if="!scan.log.length">Scanned documents appear here, newest first.</p>
      </div>
      <div class="dm-cscan-foot" v-if="scan.log.length"><button class="btn text sm" @click="scan.log=[]">Clear the list</button><span style="flex:1"></span>
        <button class="btn sm" v-if="scanOk.length" @click="printSlips(scanOk.map(x=>x.code))"><og-icon name="printer" class="sm"></og-icon>Print slips for this session</button></div>
    </div>
  </section>

  <!-- ======================================================== MESSAGES (DMTS conversations) -->
  <section v-if="view==='dm-messages'" class="dm-chat">
    <div class="dm-chat-list">
      <div class="dm-chat-head"><h1>Messages</h1><button class="btn sm primary" @click="openNewMessage()"><og-icon name="plus" class="sm"></og-icon>New</button></div>
      <input type="search" v-model="chat.q" @input="chatSearchSoon" placeholder="Search people, documents, messages…" aria-label="Search messages">
      <button class="dm-conv" v-for="c in chat.rows" :key="c.id" :class="{on:chat.id===c.id, unread:c.unread>0}" @click="openThread(c)">
        <span class="avatar">{{initials(c.name)}}</span>
        <span class="dm-conv-main"><span class="dm-conv-top"><strong>{{c.name||'—'}}</strong><span class="small faint">{{when(c.at)}}</span></span>
          <span class="small faint">{{c.office}}<template v-if="c.code"> · {{c.code}}</template></span>
          <span class="dm-conv-last">{{c.lastMine?'You: ':''}}{{c.last}}</span></span>
        <span class="count-badge" v-if="c.unread">{{c.unread}}</span></button>
      <p class="empty left small" v-if="!chat.busy&&!chat.rows.length">No conversations yet. Follow-ups and messages about documents appear here.</p>
      <button class="btn sm ghost" v-if="chat.more" @click="loadChats(chat.page+1)">Older conversations</button>
    </div>
    <div class="dm-thread" v-if="chat.id">
      <div class="dm-thread-head"><span class="avatar">{{initials(chat.cur.name)}}</span><div class="grow"><strong>{{chat.cur.name}}</strong><div class="small faint">{{chat.cur.office}}</div></div>
        <button class="btn sm" v-if="chat.cur.code" @click="openDoc(chat.cur.code)"><og-icon name="file" class="sm"></og-icon>{{chat.cur.code}}</button></div>
      <div class="dm-bubbles" ref="bubbles">
        <template v-for="(m,i) in chat.msgs" :key="m.id">
          <div class="dm-day" v-if="i===0||dayOf(m.at)!==dayOf(chat.msgs[i-1].at)">{{dayLabel(m.at)}}</div>
          <div class="dm-bubble" :class="m.mine?'mine':'theirs'"><div class="dm-bubble-text">{{m.text}}</div><div class="dm-bubble-time">{{timeOf(m.at)}}</div></div>
        </template>
        <p class="empty small" v-if="chat.loading">Loading…</p>
      </div>
      <form class="dm-compose" @submit.prevent="sendMessage"><textarea v-model="chat.text" rows="1" maxlength="2000" placeholder="Write a message…" @keydown.enter.exact.prevent="sendMessage" aria-label="Message"></textarea>
        <button class="btn primary" :disabled="!chat.text.trim()||chat.sending"><og-icon name="send" class="sm"></og-icon></button></form>
    </div>
    <div class="dm-thread empty-thread" v-else><og-icon name="mail"></og-icon><p>Choose a conversation, or start a new one with anyone who uses DMTS.</p></div>
  </section>

  <!-- ======================================================== PRINT SLIPS -->
  <section v-if="view==='dm-slips'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="printer"></og-icon></div><h1>Print slips</h1>
      <p>Tracking slips with a QR code — the same content as DMTS slips, so any scanner reads them. Type or scan tracking numbers (one per line), or pick documents ready for release.</p></div></div>
    <div class="dm-slips">
      <textarea v-model="slips.text" rows="8" placeholder="OG-P-261007-014&#10;OG-T-261007-002" aria-label="Tracking numbers"></textarea>
      <div class="btn-row"><button class="btn primary" :disabled="!slipCodes.length" @click="printSlips(slipCodes)"><og-icon name="printer" class="sm"></og-icon>Print {{slipCodes.length}} slip{{slipCodes.length===1?'':'s'}}</button>
        <button class="btn" @click="fillForRelease" :disabled="slips.busy">Add my documents for release</button><button class="btn ghost" @click="slips.text=''">Clear</button></div>
    </div>
  </section>

  <!-- ======================================================== ANALYTICS / REPORTS -->
  <section v-if="view==='dm-analytics'||view==='dm-reports'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="board"></og-icon></div><h1>{{view==='dm-analytics'?'Analytics':'Reports'}}</h1>
      <p>{{view==='dm-analytics'?'How documents move across the Provincial Government — from the same DMTS data. Figures refresh every 10 minutes.':'The classic DMTS reports.'}}</p></div></div>
    <div class="db-bar">
      <div class="db-tabs" role="tablist"><button class="db-tab" v-for="(label,k) in repTabs" :key="k" :class="{on:rep.tab===k}" @click="rep.tab=k;loadRep()">{{label}}</button></div>
      <div class="db-tools" v-if="repDated"><label class="small">From <input type="date" v-model="rep.from" @change="loadRep"></label><label class="small">To <input type="date" v-model="rep.to" @change="loadRep"></label></div>
    </div>
    <p class="small muted" v-if="rep.data">{{rep.data.note}}<template v-if="rep.data.computedAt"> · as of {{stamp(rep.data.computedAt)}}</template></p>
    <div class="callout warn" v-if="rep.error"><og-icon name="alert"></og-icon><div class="small">{{rep.error}}</div></div>
    <div v-if="rep.busy" class="empty">Computing… large periods can take a few seconds.</div>
    <template v-else-if="rep.data">
      <div class="dm-bars" v-if="rep.data.series"><div class="dm-bar" v-for="p in rep.data.series" :key="p.d" :title="short(p.d)+': '+p.n"><span :style="{height:barH(p.n)}"></span><small v-if="rep.data.series.length<=31">{{p.d.slice(8)}}</small></div></div>
      <div class="table-wrap"><table class="db"><thead><tr><th v-for="c in rep.data.columns" :key="c[0]" :class="{right:c[2]==='num'}">{{c[1]}}</th></tr></thead>
        <tbody><tr v-for="(r,i) in rep.data.rows" :key="i" class="static"><td v-for="c in rep.data.columns" :key="c[0]" :class="{right:c[2]==='num',num:c[2]==='num'}">{{r[c[0]]}}</td></tr></tbody></table></div>
      <p class="empty" v-if="!rep.data.rows.length">No documents in this view.</p>
      <template v-if="rep.data.detail&&rep.data.detail.length"><h3 style="margin-top:16px">Documents ({{rep.data.detail.length}} shown, oldest first)</h3>
        <div class="table-wrap"><table class="db"><thead><tr><th v-for="c in rep.data.detailColumns" :key="c[0]" :class="{right:c[2]==='num'}">{{c[1]}}</th></tr></thead>
          <tbody><tr v-for="(r,i) in rep.data.detail" :key="i" @click="openDoc(r.code)"><td v-for="c in rep.data.detailColumns" :key="c[0]" :class="{right:c[2]==='num',num:c[2]==='num'}"><span :class="{'track-code':c[0]==='code'}">{{r[c[0]]}}</span></td></tr></tbody></table></div></template>
    </template>
  </section>

  <!-- ======================================================== ADMINISTRATION (DMTS admins) -->
  <section v-if="view==='dm-admin'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="shield"></og-icon></div><h1>Administration</h1><p>DMTS administration — for DMTS administrators. Changes are written to DMTS and to its audit log.</p></div></div>
    <div class="db-bar"><div class="db-tabs" role="tablist"><button class="db-tab" v-for="t in ADMIN_TABS" :key="t[0]" :class="{on:adm.tab===t[0]}" @click="setAdm(t[0])">{{t[1]}}</button></div>
      <div class="db-tools" v-if="adm.tab==='users'||adm.tab==='audit'"><input type="search" v-model="adm.q" @input="admSoon" placeholder="Search…" aria-label="Search"></div></div>
    <div class="callout warn" v-if="adm.error"><og-icon name="alert"></og-icon><div class="small">{{adm.error}}</div></div>
    <div v-if="adm.busy" class="empty">Loading…</div>
    <div class="dm-action-grid" v-else-if="adm.tab==='dashboard'&&adm.stats">
      <div class="dm-action" v-for="k in [['created_today','Created today'],['created_month','Created this month'],['completed_month','Completed this month'],['in_transit','In transit'],['floating','Floating'],['users_active','Active users'],['admins','Administrators']]" :key="k[0]">
        <span class="dm-action-n num">{{adm.stats[k[0]]}}</span><span class="dm-action-label">{{k[1]}}</span></div></div>
    <template v-else-if="adm.tab==='users'">
      <div class="filter-chips" style="margin:8px 0"><button class="chip" v-for="f in [['','Everyone'],['active','Active'],['inactive','Inactive'],['admins','Administrators']]" :key="f[0]" :class="{on:adm.filter===f[0]}" @click="adm.filter=f[0];loadAdm()">{{f[1]}}</button></div>
      <div class="table-wrap"><table class="db"><thead><tr><th>Name</th><th>Username</th><th>Office</th><th>Department / position</th><th>Role</th><th>Status</th></tr></thead>
        <tbody><tr v-for="u in adm.rows" :key="u.id" @click="editUser(u)"><td class="title-cell">{{u.name}}</td><td class="small">{{u.username}}</td><td>{{u.office}}<span class="small faint" v-if="u.sub"> · {{u.sub}} (sub)</span></td>
          <td class="small">{{u.department}}<div class="faint">{{u.position}}</div></td><td><span class="tag" v-if="u.admin">Administrator</span></td><td><span class="tag dot" :class="u.active?'completed':'cancelled'">{{u.active?'Active':'Inactive'}}</span></td></tr></tbody></table></div>
      <div class="pager" v-if="adm.total>50"><button class="btn sm" :disabled="adm.page<=1" @click="loadAdm(adm.page-1)">Previous</button><span class="small">Page {{adm.page}}</span><button class="btn sm" :disabled="!adm.more" @click="loadAdm(adm.page+1)">Next</button></div>
    </template>
    <template v-else-if="adm.tab==='offices'&&adm.offices">
      <p class="small muted">Shown as DMTS has them. DMTS itself has no screen to change offices; ask the DBA for changes so both systems stay the same.</p>
      <h3>Offices ({{adm.offices.main.length}})</h3>
      <div class="table-wrap"><table class="db"><thead><tr><th>Code</th><th>Office</th><th class="right">Active users</th><th>Status</th></tr></thead>
        <tbody><tr v-for="o in adm.offices.main" :key="'m'+o.ab" class="static"><td><strong>{{o.ab}}</strong></td><td>{{o.name}}</td><td class="right num">{{o.users}}</td><td><span class="tag dot" :class="o.active?'completed':'cancelled'">{{o.active?'Active':'Inactive'}}</span></td></tr></tbody></table></div>
      <h3 style="margin-top:14px">Sub-offices ({{adm.offices.sub.length}})</h3>
      <div class="table-wrap"><table class="db"><thead><tr><th>Code</th><th>Sub-office</th><th>Type</th><th class="right">Users</th><th>Status</th></tr></thead>
        <tbody><tr v-for="o in adm.offices.sub" :key="'s'+o.ab" class="static"><td><strong>{{o.ab}}</strong></td><td>{{o.name}}</td><td class="small">{{o.type}}</td><td class="right num">{{o.users}}</td><td><span class="tag dot" :class="o.active?'completed':'cancelled'">{{o.active?'Active':'Inactive'}}</span></td></tr></tbody></table></div>
    </template>
    <div class="card" v-else-if="adm.tab==='rule'" style="max-width:640px">
      <h2>Aging rule (as DMTS)</h2>
      <p>A document is <strong>overdue</strong> when it has stayed in an office for <strong>{{me.agingDays}} calendar days</strong> since that office received it. Weekends and holidays are counted, exactly as DMTS counts them.</p>
      <p>The same rule drives: <em>Overdue in our office</em>, <em>Needs follow-up</em> (held by another office {{me.agingDays}}+ days), the aging analytics, and DMTS's own reminder notices.</p>
      <p class="small muted">Kept identical to DMTS on purpose (decision of the Office). Changing it would make OG and DMTS disagree about which documents are late.</p>
    </div>
    <template v-else-if="adm.tab==='audit'">
      <div class="filter-chips" style="margin:8px 0"><button class="chip" :class="{on:adm.kind==='admin'}" @click="adm.kind='admin';loadAdm()">Administrator actions</button><button class="chip" :class="{on:adm.kind==='logins'}" @click="adm.kind='logins';loadAdm()">DMTS sign-ins</button></div>
      <div class="table-wrap"><table class="db"><thead><tr><th>When</th><th>{{adm.kind==='admin'?'Administrator':'Username'}}</th><th>{{adm.kind==='admin'?'Action':'Result'}}</th><th>Details</th><th>IP</th></tr></thead>
        <tbody><tr v-for="(r,i) in adm.rows" :key="i" class="static"><td class="small nowrap">{{stamp(r.at)}}</td><td>{{r.who}}</td>
          <td><template v-if="adm.kind==='admin'">{{r.what}}<div class="small faint">{{r.target}}</div></template><span v-else class="tag dot" :class="r.ok?'completed':'cancelled'">{{r.ok?'Signed in':'Failed'}}</span></td>
          <td class="small dm-msg">{{r.details}}<div class="faint" v-if="r.agent">{{r.agent}}</div></td><td class="small">{{r.ip}}</td></tr></tbody></table></div>
      <div class="pager" v-if="adm.total>50"><button class="btn sm" :disabled="adm.page<=1" @click="loadAdm(adm.page-1)">Previous</button><span class="small">Page {{adm.page}} of {{Math.ceil(adm.total/50)}}</span><button class="btn sm" :disabled="!adm.more" @click="loadAdm(adm.page+1)">Next</button></div>
    </template>
    <template v-else-if="adm.tab==='indexes'&&adm.idx">
      <div class="callout" :class="adm.idx.present===9?'teal':'warn'"><og-icon :name="adm.idx.present===9?'check':'alert'"></og-icon><div class="small"><strong>{{adm.idx.present}} of 9 supporting indexes present.</strong>
        <template v-if="adm.idx.present<9"> Without them the queues and counts time out at this volume. Ask IT to run <code>database/010_dmts_recommended_indexes.sql</code> on the DMTS database, off-hours.</template></div></div>
      <div class="dm-home-cols">
        <div class="table-wrap"><table class="db"><thead><tr><th>Index</th><th>Status</th></tr></thead><tbody><tr v-for="x in adm.idx.indexes" :key="x.name" class="static"><td class="small"><code>{{x.name}}</code></td><td><span class="tag dot" :class="x.present?'completed':'cancelled'">{{x.present?'Present':'Missing'}}</span></td></tr></tbody></table></div>
        <div class="table-wrap"><table class="db"><thead><tr><th>DMTS table</th><th class="right">Rows</th></tr></thead><tbody><tr v-for="t in adm.idx.tables" :key="t.table" class="static"><td>{{t.table}}</td><td class="right num">{{t.rows.toLocaleString()}}</td></tr></tbody></table></div>
      </div>
    </template>
    <template v-else-if="adm.tab==='transit'&&rep.data">
      <p class="small muted">{{rep.data.note}}</p>
      <div class="table-wrap"><table class="db"><thead><tr><th v-for="c in rep.data.detailColumns" :key="c[0]" :class="{right:c[2]==='num'}">{{c[1]}}</th></tr></thead>
        <tbody><tr v-for="(r,i) in rep.data.detail" :key="i" @click="openDoc(r.code)"><td v-for="c in rep.data.detailColumns" :key="c[0]" :class="{right:c[2]==='num',num:c[2]==='num'}"><span :class="{'track-code':c[0]==='code'}">{{r[c[0]]}}</span></td></tr></tbody></table></div>
      <p class="empty" v-if="!rep.data.detail.length">Nothing in transit.</p>
    </template>
  </section>

  <!-- ======================================================== DOCUMENT PANEL -->
  <template v-if="doc.code">
  <div class="peek-scrim" @click="closeDoc"></div>
  <aside class="peek" role="dialog" aria-modal="true" aria-label="Document" @keydown.esc="closeDoc">
    <div class="peek-top"><button class="btn icon ghost" @click="closeDoc" aria-label="Close"><og-icon name="close"></og-icon></button><span class="crumb">Documents / {{doc.code}}</span><div style="flex:1"></div>
      <button v-if="D" type="button" class="btn sm ghost dm-star-btn" :class="{on:D.watched}" :disabled="busy" @click="toggleWatch(D.code, D)" :aria-pressed="!!D.watched">{{D.watched?'★ Watching':'☆ Watch'}}</button>
      <a v-if="me.trackUrl" class="btn sm ghost" :href="me.trackUrl+encodeURIComponent(doc.code)" target="_blank" rel="noopener" title="Public tracking page"><og-icon name="link" class="sm"></og-icon></a></div>
    <div class="peek-body">
      <div v-if="doc.busy" class="empty">Reading DMTS…</div>
      <div class="callout warn" v-if="doc.error"><og-icon name="alert"></og-icon><div>{{doc.error}}</div></div>
      <template v-if="D">
        <div class="dm-notice" :class="notice.tone" v-if="notice&&notice.codes.includes(D.code)" role="status"><og-icon name="check"></og-icon><div class="grow"><b>{{notice.title}}</b><span>{{notice.detail}}</span><span class="dm-notice-fail" v-for="m in notice.failed" :key="m">{{m}}</span></div><button class="btn text sm" @click="notice=null" aria-label="Dismiss">Dismiss</button></div>
        <div class="dm-nowbar"><span class="dm-now-t">{{nowText(D)}}</span></div>
        <div class="peek-title"><span class="tag dot" :class="STATUS_CLS[D.status]">{{STATUS[D.status]||D.status}}</span><span class="tag" v-if="D.mine">Created by me</span><span class="tag returned" v-if="D.rejected">Rejected</span></div>
        <div class="callout dm-restricted-note" v-if="D.restricted"><og-icon name="lock"></og-icon><div class="small">{{me.display}} is not on this document’s route, so only its type, status, location and route are shown. Amount, payee, particulars, remarks and files stay with the offices that handled it.</div></div>
        <h2 class="peek-h">{{D.restricted?D.type:(D.purpose||D.type)}}</h2>
        <div class="muted"><span class="track-code num">{{D.code}}</span> · {{D.type}}<template v-if="D.amount!==null"> · {{peso(D.amount)}}</template></div>
        <ol class="steps dm-steps" v-if="D.steps" :class="{cancelled:/CANCEL/i.test(D.status||'')}"><li v-for="(s,i) in D.steps" :key="i" :class="/CANCEL/i.test(D.status||'')?(i<D.step?'done':'todo'):(i<D.step||D.done?'done':i===D.step?'next':'todo')"><span class="step-dot">{{i<D.step||D.done?'✓':''}}</span>{{s}}</li></ol>
        <div class="post-actions" style="padding:10px 0 4px" v-if="!monitorRO">
          <button class="btn pill primary" v-if="D.can.receive" :disabled="busy" @click="receive([D.code])"><og-icon name="inbox" class="sm"></og-icon>Receive at {{me.display}}</button>
          <button class="btn pill primary" v-if="D.can.send" :disabled="busy" @click="openSend([D.code])"><og-icon name="send" class="sm"></og-icon>Send…</button>
          <button class="btn pill" v-if="D.can.remark" :disabled="busy" @click="openModal('remark',{code:D.code,text:''})"><og-icon name="note" class="sm"></og-icon>Remark</button>
          <button class="btn pill" v-if="canFollowUp" :disabled="busy" @click="openFollowup"><og-icon name="mail" class="sm"></og-icon>Follow up</button>
          <button class="btn pill" v-if="fuCan&&!D.done" :disabled="busy" @click="assignFollowup([D.code])"><og-icon name="check" class="sm"></og-icon>Assign follow-up…</button>
          <p class="small dm-fu" v-if="D.followups&&D.followups.length" style="flex-basis:100%;margin:0"><og-icon name="check" class="sm"></og-icon> Follow-up task: {{D.followups.map(f=>f.person+' (due '+f.due+', by '+f.by+')').join('; ')}}</p>
          <button class="btn pill" v-if="D.can.complete" :disabled="busy" @click="openModal('complete',{code:D.code,note:''})"><og-icon name="check" class="sm"></og-icon>Mark completed</button>
          <p class="small muted" v-if="D.receiveWhy&&!D.done&&!D.here&&!D.can.receive&&!(D.ship&&D.receiveWhy===D.shipWhy)" style="flex-basis:100%;margin:0">{{D.receiveWhy}}</p>
          <button class="btn pill" v-if="!D.removed" @click="printSlips([D.code])"><og-icon name="printer" class="sm"></og-icon>Print slip</button>
          <button class="btn pill" @click="openNewMessage(D.code)"><og-icon name="mail" class="sm"></og-icon>Message</button>
        </div>
        <p class="small muted" v-if="!monitorRO&&D.completeWhy&&!D.can.complete&&!(D.su&&D.su.complete)&&!(D.ship&&D.completeWhy===D.shipWhy)">{{D.completeWhy}}</p>
        <!-- v4.6.3: Ship Document — this document's shipment (app/dmts_ship.php dsh_doc_info) -->
        <section class="dm-shipbox" v-if="D.ship" :class="{active:D.ship.active&&!D.ship.moved}" aria-label="Shipping">
          <div class="dm-shipbox-head"><og-icon name="ship" class="sm"></og-icon><strong>{{D.ship.label}}</strong>
            <button type="button" class="link num" v-if="D.ship.waybill" @click="openWaybill(D.ship.waybillId)">{{D.ship.waybill}}</button></div>
          <div class="small">{{D.ship.origin}} to {{D.ship.dest}} · liaison officer {{D.ship.liaison}} · tagged by {{D.ship.taggedOffice}}</div>
          <div class="small" v-if="D.ship.note">{{D.ship.note}}</div>
          <div class="small dm-shipbox-moved" v-if="D.ship.moved">Moved outside Ship Document ({{D.ship.moved}}). It routes normally.</div>
          <div class="small muted" v-else-if="D.shipWhy">{{D.shipWhy}}</div>
          <button class="btn sm" v-if="!monitorRO&&D.ship.canUntag" :disabled="busy" @click="shipUntag(D)">Remove from shipping</button>
        </section>
        <div class="callout warn su-gone" v-if="D.removed"><og-icon name="lock"></og-icon><div class="small">This document was deleted. You can open it because you may view documents across all offices. It is read-only; its record, route and files are kept.</div></div>
        <!-- v4.0 phase 2: Super User — actions across all offices (each needs its own right; the server checks it again) -->
        <section class="su-panel" v-if="!monitorRO&&suPanel(D)" aria-label="Super User actions">
          <div class="su-panel-head"><og-icon name="shield" class="sm"></og-icon><strong>Super User</strong><span class="small muted">Across all offices. Each action is recorded with your reason.</span></div>
          <div class="callout warn" v-if="D.su.setup"><og-icon name="alert"></og-icon><div class="small">{{D.su.setup}}</div></div>
          <div class="su-acts" v-if="D.su.edit||(D.su.complete&&!D.can.complete)||D.su.delete">
            <button class="btn sm" v-if="D.su.edit" :disabled="busy" @click="openSuEdit"><og-icon name="edit" class="sm"></og-icon>Edit details…</button>
            <button class="btn sm" v-if="D.su.complete&&!D.can.complete" :disabled="busy" @click="openSu('su-complete',[D.code])"><og-icon name="check" class="sm"></og-icon>Mark completed…</button>
            <button class="btn sm danger" v-if="D.su.delete" :disabled="busy" @click="openSu('su-delete',[D.code])">Delete…</button>
          </div>
          <p class="small muted su-why" v-for="w in suWhy(D)" :key="w">{{w}}</p>
          <details class="su-more" v-if="(D.su.revisions||[]).length"><summary>Revisions <span class="faint">({{D.su.revisions.length}})</span></summary>
            <div class="su-rev" v-for="r in D.su.revisions" :key="r.revision"><div><strong>Revision {{r.revision}}</strong> <span class="small faint">{{stamp(r.at)}} · {{r.by}}</span></div>
              <div class="small su-diff" v-for="k in revChanged(r)" :key="k"><span class="faint">{{SU_FIELD[k]||k}}</span> <del>{{r.before[k]||'—'}}</del> <ins>{{r.after[k]||'—'}}</ins></div>
              <div class="small muted">Reason: {{r.reason}}</div></div></details>
          <details class="su-more" v-if="(D.su.audit||[]).length"><summary>Super User actions on this document <span class="faint">({{D.su.audit.length}})</span></summary>
            <div class="su-rev" v-for="(a,i) in D.su.audit" :key="i"><div><strong>{{SU_ACTION[a.action]||a.action}}</strong> <span class="small faint">{{stamp(a.at)}} · {{a.by}}<template v-if="a.office"> of {{a.office}}</template></span></div>
              <div class="small">{{a.before}} → {{a.after}}</div><div class="small muted">Reason: {{a.reason}}</div></div></details>
        </section>
        <div class="dm-move-line" v-if="D.move"><og-icon name="send" class="sm"></og-icon><span>{{D.move}}</span></div>
        <div class="callout warn" v-if="D.warn"><og-icon name="alert"></og-icon><div class="small">{{D.warn}}</div></div>
        <div class="dm-remind" v-if="!monitorRO&&(D.can.remind||D.remindWhy)"><button class="btn sm" v-if="D.can.remind" :disabled="busy" @click="remind(D.code)"><og-icon name="bell" class="sm"></og-icon>Remind {{D.remindTo}}</button>
          <span class="small muted" v-if="D.remindWhy">{{D.reminder?'Reminder sent today by '+D.reminder.by+(D.reminder.at?' · '+timeOf(D.reminder.at):'')+'.':D.remindWhy}}</span></div>
        <div class="props">
          <div class="prop"><span class="k"><og-icon name="pin"></og-icon>Now at</span><span class="v">{{D.office||'— (in transit)'}}<template v-if="D.dest"> → {{D.dest}}</template></span></div>
          <div class="prop" v-if="D.payee"><span class="k"><og-icon name="user"></og-icon>{{D.kind==='ticket'?'Payee':'Contact'}}</span><span class="v">{{D.payee}}</span></div>
          <div class="prop"><span class="k"><og-icon name="clock"></og-icon>Created</span><span class="v">{{stamp(D.createdAt)}}</span></div>
          <div class="prop" v-for="r in D.refs" :key="r[0]"><span class="k"><og-icon name="tag"></og-icon>{{r[0]}}</span><span class="v">{{r[1]}}</span></div>
          <div class="prop" v-if="D.cheque"><span class="k"><og-icon name="coins"></og-icon>Cheque</span><span class="v">{{D.cheque}}</span></div>
          <div class="prop" v-if="D.attachments&&D.attachments.length"><span class="k"><og-icon name="paperclip"></og-icon>Files</span><span class="v"><a v-for="a in D.attachments" :key="a.src+a.id" class="link dm-file" :href="'dmts/file.php?src='+a.src+'&id='+a.id" target="_blank" rel="noopener">{{a.name}} <span class="faint small">({{a.type}})</span></a></span></div>
        </div>
        <h3 style="margin-top:14px">Route</h3>
        <div class="dm-route">
          <div class="dm-hop" v-for="(h,i) in D.history" :key="h.id||i" :data-anchor="h.id?'r-'+h.id:null" :class="'a-'+h.action.toLowerCase()">
            <span class="dm-hop-dot"></span>
            <div class="grow"><div><template v-if="i===D.history.length-1"><strong>Created</strong> <span class="muted">by {{h.office}}</span></template>
                <template v-else><strong>{{ACTION[h.action]||h.action}}</strong> <span class="muted">{{h.office}}<template v-if="h.dest"> → {{h.dest}}</template></span></template></div>
              <span class="dm-here" v-if="i===0&&['IN','RECEIVE'].includes(h.action)&&!D.done">Here now</span>
              <div class="small faint">{{stamp(h.at)}}<template v-if="h.by"> · {{h.by}}</template><template v-if="h.minutes!==null"> · {{h.live?'held so far':'held'}} {{held(h.minutes)}}</template></div>
              <div class="small dm-remark" v-if="h.remarks&&!/^(Sent from|Received at (?!Branch:))/.test(h.remarks)">{{h.remarks}}</div></div></div>
          <p class="empty left small" v-if="!D.history.length">No route yet.</p>
        </div>
      </template>
    </div>
  </aside>
  </template>

  <!-- ======================================================== MODALS -->
  <div v-if="modal" class="modal-backdrop" @mousedown.self="closeModal" @keydown.esc.prevent.stop="closeModal">
    <div class="modal" :class="{mid:modal==='create'}" role="dialog" aria-modal="true">
      <div class="modal-head"><div><h2>{{modalTitle}}</h2><div class="sub" v-if="modal==='create'">{{createOfficeLabel}}</div></div><button class="btn icon ghost" @click="closeModal" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="submitModal">
        <div class="callout warn" v-if="modalError"><og-icon name="alert"></og-icon><div>{{modalError}}</div></div>
        <div class="callout teal" v-if="created"><og-icon name="check"></og-icon><div><strong>Created: <span class="num">{{created.code}}</span></strong><div class="small">It is now in {{created.office||me.display}}, ready to send. <button type="button" class="link" @click="openCreated">Open it</button></div></div></div>

        <!-- create -->
        <template v-if="modal==='create'&&!created">
          <label class="field su-for" v-if="suCan('create_any')&&su.createFor&&su.ready"><span>Create for <span class="hint">Super User — create for an authorized office</span></span>
            <select v-model="form.office"><option value="">{{me.display}} (your office)</option>
              <optgroup label="Offices" v-if="su.createFor.main.length"><option v-for="o in su.createFor.main" :key="'m'+o.ab" :value="o.ab">{{o.name}} ({{o.ab}})</option></optgroup>
              <optgroup label="Sub-offices" v-if="su.createFor.sub.length"><option v-for="o in su.createFor.sub" :key="'s'+o.ab" :value="'sub:'+o.ab">{{o.name}} (SUB)</option></optgroup></select>
            <span class="small muted" v-if="form.office">The tracking number, the first route line and the current office will be {{createOfficeLabel}}. You stay recorded as the creator, and a route note and the audit say you created it for them.</span></label>
          <div class="pills" role="tablist" style="margin-bottom:12px">
            <button type="button" class="pill-btn" v-for="k in [['pr','Purchase Request'],['travel','Travel Reimbursement'],['other','Other Document']]" :key="k[0]" :class="{on:form.kind===k[0]}" @click="form.kind=k[0]">{{k[1]}}</button></div>

          <div class="form-grid" v-if="form.kind==='pr'">
            <label class="field"><span>Amount <span class="hint">optional</span></span><input v-model="form.amount" inputmode="decimal" placeholder="0.00"></label>
            <label class="field span-2"><span>Purpose</span><textarea v-model="form.purpose" rows="3"></textarea></label>
            <div class="field span-2"><span>Required files <span class="hint">PDF, JPG or PNG · up to 5 MB each (DMTS rule)</span></span>
              <div class="dm-files"><label class="dm-file-pick" v-for="f in [['ppmp','PPMP'],['market_scoping','Market scoping'],['pr','Purchase Request (file)']]" :key="f[0]" :class="{ok:files[f[0]]}">
                <og-icon :name="files[f[0]]?'check':'paperclip'"></og-icon><span><strong>{{f[1]}} *</strong><span class="small faint">{{files[f[0]]?files[f[0]].name:'Choose a file'}}</span></span>
                <input type="file" accept="application/pdf,image/jpeg,image/png" hidden @change="pickFile(f[0],$event)"></label></div></div>
          </div>

          <div class="form-grid" v-if="form.kind==='travel'">
            <label class="field"><span>Travel from date *</span><input type="date" v-model="form.travel_from_date" required></label>
            <label class="field"><span>Travel to date *</span><input type="date" v-model="form.travel_to_date" required></label>
            <label class="field"><span>Reason for travel *</span><select v-model="form.reason_for_travel" required><option value="" disabled>Select reason</option><option v-for="r in me.reasons" :key="r" :value="r">{{r}}</option></select></label>
            <label class="field" v-if="form.reason_for_travel==='Other'"><span>Other reason *</span><input v-model="form.reason_other" required></label>
            <label class="field span-2"><span>Title of conference / meeting / activity *</span><input v-model="form.title_activity" required></label>
            <label class="field"><span>Travel from</span><input v-model="form.from_citymun_desc" placeholder="City / municipality"></label>
            <label class="field"><span>Travel to</span><input v-model="form.to_citymun_desc" placeholder="City / municipality"></label>
            <label class="field"><span>Source of fund</span><select v-model="form.fundId"><option value="">—</option><option v-for="o in me.funds" :key="o.id" :value="o.id">{{o.name}}<template v-if="o.ab"> ({{o.ab}})</template></option></select></label>
            <label class="field"><span>Amount *</span><input v-model="form.amount" inputmode="decimal" required placeholder="0.00"></label>
            <div class="field span-2"><span>Payee * <span class="hint">pick an employee, or type a name</span></span>
              <div class="jo-pick"><input v-model="form.payee" @input="payeeSoon" required autocomplete="off" placeholder="Type at least 2 letters">
                <div class="jo-hits" v-if="payeeHits.length"><button type="button" v-for="h in payeeHits" :key="h.id" @click="form.payee=h.name;form.payee_id=h.id;payeeHits=[]">{{h.name}}</button></div></div></div>
            <label class="field span-2"><span>Purpose / description</span><textarea v-model="form.purpose" rows="2"></textarea></label>
            <div class="field span-2"><span>Optional files <span class="hint">PDF, JPG or PNG · up to 5 MB each</span></span>
              <div class="dm-files"><label class="dm-file-pick" v-for="f in [['itinerary','Itinerary'],['travel_order','Travel order']]" :key="f[0]" :class="{ok:files[f[0]]}">
                <og-icon :name="files[f[0]]?'check':'paperclip'"></og-icon><span><strong>{{f[1]}}</strong><span class="small faint">{{files[f[0]]?files[f[0]].name:'Choose a file'}}</span></span>
                <input type="file" accept="application/pdf,image/jpeg,image/png" hidden @change="pickFile(f[0],$event)"></label></div></div>
          </div>

          <div class="form-grid" v-if="form.kind==='other'">
            <label class="field"><span>Document type *</span><input v-model="form.document_type" list="dm-doc-types" required placeholder="Letter, Memorandum, Request…"><datalist id="dm-doc-types"><option v-for="t in ['Letter','Memorandum','Request','Report','Endorsement','Invitation','Certification','Resolution','Ordinance','Contract']" :key="t" :value="t"></option></datalist></label>
            <label class="field"><span>Document no. <span class="hint">optional</span></span><input v-model="form.document_number"></label>
            <label class="field span-2"><span>Title *</span><input v-model="form.document_title" required></label>
            <label class="field span-2"><span>Requested action</span><input v-model="form.requested_action" placeholder="For signature, For approval, For information…"></label>
            <label class="field"><span>Deadline</span><input type="date" v-model="form.deadline_date"></label>
            <label class="field"><span>Contact person</span><input v-model="form.contact_person"></label>
            <label class="field"><span>Contact number</span><input v-model="form.contact_number"></label>
            <label class="field span-2"><span>Description</span><textarea v-model="form.description" rows="2"></textarea></label>
            <label class="field span-2"><span>Remarks <span class="hint">written on the first route line</span></span><input v-model="form.remarks"></label>
          </div>
          <div class="small muted" v-if="uploadNote" style="margin-top:8px">{{uploadNote}}</div>
        </template>

        <!-- send -->
        <template v-if="modal==='send'">
          <p class="small muted">{{form.codes.length}} document{{form.codes.length===1?'':'s'}} · from {{me.display}}</p>
          <label class="field"><span>Send to</span><og-office-picker v-model="form.dest" :options="destOptions()" placeholder="Any office (floating)" aria-label="Send to"></og-office-picker></label>
        </template>
        <template v-if="modal==='transfer'">
          <p class="small muted">{{form.code}} · from {{me.display}}. It stays with you until they accept it.</p>
          <label class="field"><span>Transfer to <span class="hint">a co-worker in our department</span></span><input type="search" v-model="form.q" placeholder="Type a name…" autocomplete="off" :disabled="!form.people||!form.people.length"></label><div class="dm-pick-list" v-if="form.people&&form.people.length"><button type="button" v-for="p in transferMatches()" :key="p.id" class="btn sm" :class="{primary:String(form.toId)===String(p.id)}" @click="form.toId=p.id">{{p.name}}</button><p class="small faint" v-if="!transferMatches().length">No co-worker matches “{{form.q}}”.</p></div><p class="small faint" v-else>No co-workers found.</p>
        </template>
        <template v-if="modal==='newmsg'">
          <div class="field"><span>To <span class="hint">anyone with a DMTS account</span></span>
            <div class="jo-picked" v-if="form.to"><span class="avatar">{{initials(form.to.name)}}</span><strong>{{form.to.name}}</strong><span class="small faint">{{form.to.office}}</span><button type="button" class="btn ghost sm" @click="form.to=null">Change</button></div>
            <div class="jo-pick" v-else><input v-model="form.q" @input="peopleSoon" placeholder="Type a name or office" autofocus autocomplete="off">
              <div class="jo-hits" v-if="peopleHits.length"><button type="button" v-for="p in peopleHits" :key="p.id" @click="form.to=p;peopleHits=[]"><strong>{{p.name}}</strong><span class="small faint"> · {{p.office}}</span></button></div></div></div>
          <label class="field"><span>About document <span class="hint">optional tracking number</span></span><input v-model="form.code" placeholder="OG-P-…"></label>
          <label class="field"><span>Message</span><textarea v-model="form.text" rows="4" maxlength="2000" required></textarea></label>
        </template>
        <template v-if="modal==='user'">
          <p><strong>{{form.name}}</strong> <span class="small faint">· {{form.username}}</span></p>
          <div class="form-grid">
            <label class="field"><span>Office</span><select v-model="form.office"><option v-for="o in me.offices.main" :key="o.ab" :value="o.ab">{{o.ab}} — {{o.name}}</option><option v-if="form.office&&!me.offices.main.some(o=>o.ab===form.office)" :value="form.office">{{form.office}}</option></select></label>
            <label class="field"><span>Department</span><input v-model="form.department"></label>
            <label class="field span-2"><span>Position</span><input v-model="form.position"></label>
            <label class="check"><input type="checkbox" v-model="form.admin"> DMTS administrator</label>
            <label class="check"><input type="checkbox" v-model="form.active"> Active (can sign in to DMTS)</label>
          </div>
          <p class="small muted">Sign-in uses HRMIS, so there is no password here. The change is recorded in DMTS's audit log.</p>
        </template>
        <template v-if="modal==='su-complete'||modal==='su-delete'">
          <p class="small">{{modal==='su-delete'?'Delete':'Mark completed'}}: {{form.codes.length}} document{{form.codes.length===1?'':'s'}}</p>
          <div class="su-codes"><span class="track-code num" v-for="c in form.codes" :key="c">{{c}}</span></div>
          <p class="small muted" v-if="modal==='su-complete'">Each document is completed where it is now: floating, in transit or held by any office. No receive or send is recorded for it. If one of them cannot be completed, none is.</p>
          <p class="small muted" v-else>Deleted documents leave every office’s lists. Their record, route and files are kept, and the deletion appears in the document actions audit. If one of them cannot be deleted, none is.</p>
          <label class="field" v-if="modal==='su-complete'"><span>Reason <span class="hint">required · kept with each document’s record</span></span><textarea v-model="form.reason" rows="3" maxlength="1000" required></textarea></label>
          <label class="check" v-if="modal==='su-delete'"><input type="checkbox" v-model="form.confirm"> Remove {{form.codes.length===1?'this document':'these '+form.codes.length+' documents'}} from every office’s lists</label>
        </template>
        <template v-if="modal==='su-edit'">
          <p class="small muted">Correct the details of <span class="track-code num">{{form.code}}</span>. The tracking number, creator, office, status and route stay as they are. Saving makes a new numbered revision; the earlier values stay in the record.</p>
          <div class="form-grid">
            <label class="field" v-for="f in form.fields" :key="f.key" :class="{'span-2':f.type==='textarea', 'su-changed':form.values[f.key]!==f.value}"><span>{{f.label}}</span>
              <textarea v-if="f.type==='textarea'" v-model="form.values[f.key]" rows="2" :maxlength="f.max"></textarea>
              <input v-else-if="f.type==='date'" type="date" v-model="form.values[f.key]">
              <input v-else-if="f.type==='amount'" v-model="form.values[f.key]" inputmode="decimal" placeholder="0.00">
              <input v-else v-model="form.values[f.key]" :maxlength="f.max"></label>
          </div>
          <label class="field"><span>Reason for the correction <span class="hint">required</span></span><textarea v-model="form.reason" rows="2" maxlength="1000" required></textarea></label>
        </template>
        <template v-if="modal==='remark'"><label class="field"><span>Remark on {{form.code}}</span><textarea v-model="form.text" rows="4" maxlength="1000" required autofocus></textarea></label></template>
        <template v-if="modal==='complete'"><p class="small muted">Marks {{form.code}} completed in DMTS.</p><label class="field"><span>Notes <span class="hint">optional</span></span><textarea v-model="form.note" rows="3" maxlength="1000"></textarea></label></template>
        <template v-if="modal==='followup'">
          <div v-if="form.busy" class="empty">Finding the current receiver…</div>
          <template v-else-if="form.target"><p>To <strong>{{form.target.holder}}</strong> · {{form.target.holderOffice}}<br><span class="small muted">Held {{form.target.agingDays}} day{{form.target.agingDays===1?'':'s'}} since receipt ({{stamp(form.target.receivedAt)}}).</span></p>
            <label class="field"><span>Message <span class="hint">optional — DMTS adds the reminder text</span></span><textarea v-model="form.message" rows="3" maxlength="2000"></textarea></label></template>
        </template>

        <div class="modal-foot" style="margin:6px -20px -16px">
          <button type="button" class="btn" @click="closeModal" :disabled="busy">{{created?'Close':'Cancel'}}</button>
          <button v-if="modal==='create'&&created" type="button" class="btn primary" @click="createAnother">Create another</button>
          <button v-else class="btn primary" :disabled="busy||(modal==='followup'&&!form.target)||(modal==='newmsg'&&(!form.to||!String(form.text||'').trim()))||(modal==='transfer'&&!form.toId)||(modal==='su-delete'&&!form.confirm)||(modal==='su-edit'&&!suEdited)" :class="{danger:modal==='su-delete',solid:modal==='su-delete'}">{{busy?'Saving…':modalSubmit}}</button></div>
      </form>
    </div>
  </div>
</div>`;

const component = {
  props: {view:String, dm:Object, csrf:String, embed:Boolean},   // v3.59 embed: the document cards shown inside Home / Today
  emits: ['toast', 'fail', 'counts', 'go'],
  template: TEMPLATE,
  data: () => ({
    STATUS, STATUS_CLS, ACTION, HINT, ADMIN_TABS, busy:false,
    rep:{tab:'held', from:'', to:'', data:null, busy:false, error:''}, adm:{tab:'dashboard', q:'', filter:'', kind:'admin', rows:[], total:0, page:1, more:false, busy:false, error:'', stats:null, offices:null, idx:null}, admTimer:null,
    list:{tab:'all', filter:'', q:'', rows:[], total:0, page:1, pageSize:25, more:false, busy:false, error:'', searched:'', tabCounts:{}}, serial:0, timer:null, picked:[], watchMap:{}, fuCan:false,
    home:{incoming:[], mine:[]},
    doc:{code:'', data:null, busy:false, error:''},
    modal:'', form:{}, modalError:'', created:null, files:{}, uploadNote:'', payeeHits:[], payeeTimer:null,
    scan:{code:'', busy:false, log:[], openAfter:false, mode:'receive', dest:'', sound:true, queue:[], to:'', people:[]},
    notice:null, trk:{q:'', rows:[], total:0, page:1, more:false, busy:false, error:'', searched:'', serial:0, timer:null, cam:false, stream:null, scanTimer:null},
    chat:{rows:[], page:1, more:false, busy:false, q:'', id:0, cur:{}, msgs:[], text:'', sending:false, loading:false}, chatTimer:null, pollTimer:null, peopleHits:[], peopleTimer:null,
    slips:{text:'', busy:false},
    SU_FIELD, SU_ACTION, all:{tab:'open', office:'', kind:'', q:'', rows:[], total:0, page:1, pageSize:25, more:false, busy:false, error:'', picked:[]}, allSerial:0, allTimer:null,
  }),
  computed: {
    monitorRO(){ return String(this.view || '').startsWith('dm-monitor'); },   // v3.48: the document panel is view-only on the Monitoring pages
    toName(){ const p = this.scan.people.find(x => x.id === this.scan.to); return p ? p.name : ''; },
    scanOk(){ return this.scan.log.filter(x => x.ok); },
    me(){ return this.dm || {}; },
    counts(){ return this.me.counts || {}; },
    area(){ const v = VIEWS[this.view]; return v ? v.area : ''; },
    D(){ return this.doc.data; },
    pageTabs(){ return PAGE_TABS[this.area + ':' + this.list.tab] || []; },
    chipsFor(){ const t = this.list.tab, f = String(this.list.filter);
      if ((this.area === 'my' || this.area === 'office') && t === 'created' && (f === 'released' || f.startsWith('released-'))) return CHIPS.released;
      return []; },
    headTitle(){ return ({my:'My Documents', office:this.officeDocs, queue:'Action Requests', act:'My Actions'}[this.area] || '') + ' · ' + (TAB_LABEL[this.list.tab] || ''); },
    /** v4.4.0: "OPAD Documents" — the documents created in this person's own office (sub-office: "PTO Sub Office Documents"), as dmts2 names the list. */
    officeDocs(){ return (this.me.officeLabel || this.me.office || 'Office') + ' Documents'; },
    isFollowList(){ return this.area === 'queue' && this.list.tab === 'pending' && this.list.filter === 'followups'; },
    canPick(){ return (this.fuCan && !this.isFollowList && !!this.area) || (this.area === 'queue' && ['incoming', 'pending'].includes(this.list.tab) && !this.isFollowList) || ((this.area === 'my' || this.area === 'office') && this.list.tab === 'created' && this.list.filter === 'in_office'); },
    canBulkReceive(){ return this.area === 'queue' && this.list.tab === 'incoming'; },
    canBulkSend(){ return (this.area === 'queue' && this.list.tab === 'pending' && !this.isFollowList) || ((this.area === 'my' || this.area === 'office') && this.list.tab === 'created' && this.list.filter === 'in_office'); },
    allPicked(){ return this.list.rows.length > 0 && this.list.rows.every(r => this.picked.includes(r.code)); },
    homeIncoming(){ return this.home.incoming; }, homeMine(){ return this.home.mine; },
    countErrors(){ return Object.values(this.counts).some(v => v === null); },
    actionCards(){ const c = this.counts; return [
      {key:'in', n:c.incoming ?? null, label:'Incoming', sub:'Not yet received · alert after 48 working hours', view:'dm-queue-incoming'},
      {key:'pe', n:c.overdue ?? null, label:'Pending · overdue in our office', sub:'In our office 3+ days since receipt', view:'dm-queue-pending', filter:'overdue'},
      {key:'rl', n:c.awaiting ?? null, label:'Released · pending receipt', sub:'We sent · alert after 48 working hours', view:'dm-queue-released', filter:'pending'},
      {key:'fu', n:c.myFollowup ?? null, label:'My documents needing follow-up', sub:'Held elsewhere 3+ days', view:'dm-my-processing'},
      {key:'fm', n:c.followups ?? null, label:'Follow-ups for me', sub:'Still in our office', view:'dm-queue-pending', filter:'followups'}]; },
    repTabs(){ return this.view === 'dm-analytics' ? (this.me.analytics || {}) : (this.me.admin ? REPORTS : {created:REPORTS.created}); },
    repDated(){ return this.view === 'dm-reports' ? this.rep.tab === 'created' : ['visits','followups','completed'].includes(this.rep.tab); },
    slipCodes(){ return [...new Set(String(this.slips.text || '').split(/[\s,]+/).map(x => x.trim()).filter(x => /^[\w-]{1,100}$/.test(x)))].slice(0, 50); },
    canFollowUp(){ const D = this.D; return !!(D && !D.done && !D.here && D.can && D.can.followup && ['IN_OFFICE','RECEIVED','CREATED'].includes(D.status)); },
    /* v4.0 phase 2: the Super User part of init (empty when the person holds no document right) */
    su(){ const s = this.me.su || {}; return {rights:s.rights || [], tabs:s.tabs || {}, kinds:s.kinds || {}, allOffices:s.allOffices || {main:[], sub:[]}, createFor:s.createFor || null, ready:!!s.ready, setup:s.setup || ''}; },
    allCanPick(){ return ['print_all', 'complete_all', 'delete_all'].some(k => this.suCan(k)); },
    allAllPicked(){ return this.all.rows.length > 0 && this.all.rows.every(r => this.all.picked.includes(r.code)); },
    createOfficeLabel(){ const v = String(this.form.office || ''); if (!v) return this.me.display; const sub = v.startsWith('sub:'), ab = sub ? v.slice(4) : v;
      const o = ((this.su.createFor || {})[sub ? 'sub' : 'main'] || []).find(x => x.ab === ab); return (o ? o.name + ' ' : '') + '(' + ab + (sub ? ', sub-office' : '') + ')'; },
    suEdited(){ const f = this.form; return !!(f.fields && f.fields.some(x => f.values[x.key] !== x.value)); },
    modalTitle(){ return {'su-complete':'Mark completed (Super User)', 'su-delete':'Delete documents (Super User)', 'su-edit':'Edit details (Super User)', transfer:'Transfer document', user:'DMTS user', newmsg:'New message', create:'Create document', send:'Send documents', remark:'Add a remark', complete:'Mark completed', followup:'Follow up'}[this.modal] || ''; },
    modalSubmit(){ return {'su-complete':'Mark completed', 'su-delete':'Delete', 'su-edit':'Save revision', transfer:'Transfer', user:'Save', newmsg:'Send', create:'Create', send:'Send', remark:'Add remark', complete:'Mark completed', followup:'Send follow-up'}[this.modal] || 'Save'; },
  },
  watch: {
    view:{ immediate:true, handler(v){ if (sessionStorage.getItem('og-new') === 'document') { sessionStorage.removeItem('og-new'); this.$nextTick(() => this.openCreate()); } this.picked = []; if (this.area) { this.list = {...this.list, tab:VIEWS[v].tab, filter:this.defaultFilter(this.area, VIEWS[v].tab), q:'', rows:[], total:0, tabCounts:{}, page:1, pageSize:25, searched:''}; this.applyIntent(); this.load(1); } if (v === 'dm-home') this.loadHome(); if (v === 'dm-scan') this.$nextTick(() => this.$refs.scanBox && this.$refs.scanBox.focus()); if (v === 'dm-track') this.$nextTick(() => this.$refs.trkBox && this.$refs.trkBox.focus()); if (v !== 'dm-track') this.trkStopCam(); if (v === 'dm-messages') { this.loadChats(1); this.startPolling(); } else this.stopPolling(); if (v === 'dm-analytics' || v === 'dm-reports') { const k = Object.keys(this.repTabs); if (!k.includes(this.rep.tab)) this.rep.tab = k[0]; this.loadRep(); } if (v === 'dm-admin') this.loadAdm(); if (v === 'dm-all') { this.all.picked = []; this.loadAll(1); } } },
  },
  methods: {
    stamp, short, peso, held,
    /* ---- v4.0 phase 2: Super User document rights (All Offices list, panel actions). The server checks every right again. */
    suCan(k){ return this.su.rights.includes(k); },
    setAllTab(k){ this.all.tab = k; this.all.picked = []; this.loadAll(1); },
    allSoon(){ clearTimeout(this.allTimer); this.allTimer = setTimeout(() => this.loadAll(1), 350); },
    toggleAllPicked(){ this.all.picked = this.allAllPicked ? [] : this.all.rows.map(r => r.code); },
    async loadAll(page){
      const A = this.all, serial = ++this.allSerial; A.busy = true; A.error = '';
      try {
        const d = await this.call('list', {params:{area:'all', tab:A.tab, office:A.office, kind:A.kind, q:this.suCan('search_all') ? A.q : '', page, pageSize:A.pageSize}, quiet:true});
        if (serial !== this.allSerial) return; Object.assign(A, {rows:d.rows, total:d.total, page:d.page, more:d.more, pageSize:d.pageSize || A.pageSize});
        A.picked = A.picked.filter(c => d.rows.some(r => r.code === c)); }
      catch (e) { if (serial === this.allSerial) { A.rows = []; A.total = 0; A.error = e.message; } } finally { if (serial === this.allSerial) A.busy = false; }
    },
    openSu(kind, codes){ this.openModal(kind, {codes:[...codes], reason:'', confirm:false}); },
    openSuEdit(){ const D = this.D; if (!D || !D.su || !D.su.fields) return; const values = {}; D.su.fields.forEach(f => { values[f.key] = f.value; });
      this.openModal('su-edit', {code:D.code, fields:D.su.fields.map(f => ({...f})), values, snapshot:D.su.snapshot, reason:''}); },
    /** Is there anything Super User to show for this document? */
    suPanel(D){ const x = D && D.su; return !!(x && (x.setup || x.edit || x.delete || (x.complete && !D.can.complete) || this.suWhy(D).length || (x.revisions || []).length || (x.audit || []).length)); },
    suWhy(D){ const x = D && D.su; if (!x) return []; return [...new Set([x.editWhy, x.deleteWhy, x.completeWhy].filter(Boolean))]; },
    revChanged(r){ return Object.keys(r.after || {}).filter(k => String((r.before || {})[k] ?? '') !== String(r.after[k] ?? '')); },
    where(r){ if (r.completed) return 'Completed'; if (r.status === 'IN_TRANSIT') return (r.from ? r.from + ' → ' : '') + (r.dest || '—'); if (r.status === 'FLOATING') return 'Floating'; return r.office || '—'; },
    officeName(ab){ const o = (this.me.offices.main || []).find(x => x.ab === ab); return o ? o.name + ' (' + ab + ')' : ab; },
    /* Options for the searchable destination picker: abbreviation first, then the office name (see assets/office-picker.js). */
    destOptions(){ const O = this.me.offices || {}, main = O.main || [], out = [];
      (O.frequent || []).forEach(ab => { const o = main.find(x => x.ab === ab); out.push({ value: ab, tag: ab, name: o ? o.name : ab, group: 'Frequent' }); });
      main.forEach(o => out.push({ value: o.ab, tag: o.ab, name: o.name, group: 'Main offices' }));
      (O.sub || []).forEach(o => out.push({ value: 'sub:' + o.ab, tag: o.ab, name: o.name, group: 'Sub-offices' }));
      return out; },
    badge(k){ const tc = this.list.tabCounts || {}; return Object.prototype.hasOwnProperty.call(tc, k) ? tc[k] : null; },
    async call(action, {method='GET', params={}, body=null, raw=null, quiet=false, api=''} = {}){
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      const url = (api || API) + '?' + new URLSearchParams(method === 'GET' || raw ? {action, ...params} : {});
      if (raw) { opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
      else if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), raw ? 120000 : 60000); opts.signal = ctl.signal;
      try {
        const res = await fetch(url, opts);
        if (!(res.headers.get('Content-Type') || '').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload OG and try again.'); e.status = res.status; throw e; }
        const json = await res.json();
        if (!res.ok || !json.success) { const e = Error(json.error || json.message || 'Request failed.'); e.status = res.status; throw e; }
        if (json.message && !quiet) this.$emit('toast', json.message);
        return json.data;
      } catch (e) { if (e.name === 'AbortError') throw Error('DMTS took too long to answer. Try again.'); throw e; } finally { clearTimeout(timer); }
    },
    go(view, tab, filter){ this.intent = {tab, filter}; if (view === this.view) { this.applyIntent(); this.load(1); } else this.$emit('go', view); },
    applyIntent(){ const i = this.intent; this.intent = null; if (i && i.filter) this.list.filter = i.filter; },
    defaultFilter(area, tab){ return (area === 'queue' || area === 'act') && tab === 'released' ? 'pending' : ''; },
    tone(k){ if (this.area === 'act' && ACT_TONE[k]) return ACT_TONE[k]; return TONE[k] || ''; },
    /* v3.36: transfers. The holder transfers from Created or Received; the co-worker accepts from Incoming; the sender may cancel while pending. */
    canTransferRow(r){ return !r.transfer && !r.completed && ['IN_OFFICE', 'RECEIVED', 'CREATED'].includes(r.status) && r.office === this.me.display && ((this.area === 'act' && this.list.tab === 'pending') || (this.area === 'my' && this.list.tab === 'created')); },
    rowActions(r){
      if (r.transfer && this.list.tab === 'incoming' && r.transfer.status === 'PENDING') return [{label:'Accept this document', cls:'primary', run:this.acceptTransfer}];
      if (r.transfer && r.transfer.status === 'PENDING' && this.list.tab === 'transferred') return [{label:'Cancel transfer', cls:'', run:this.cancelTransfer}];
      if (this.canTransferRow(r)) return [{label:'Transfer…', cls:'', run:this.openTransfer}];
      return []; },
    transferMatches(){ const q = String(this.form.q || '').trim().toLowerCase(); return (this.form.people || []).filter(p => !q || String(p.name).toLowerCase().includes(q)).slice(0, 50); },
    openTransfer(r){ this.openModal('transfer', {code:r.code, toId:'', q:'', people:[]}); this.call('coworkers').then(p => { this.form.people = p; }).catch(e => { this.modalError = e.message; }); },
    async acceptTransfer(r){ if (this.busy) return; this.busy = true; try { await this.call('transfer_accept', {method:'POST', body:{id:r.transfer.id}}); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } this.after(); },
    async cancelTransfer(r){ if (this.busy) return; this.busy = true; try { await this.call('transfer_cancel', {method:'POST', body:{id:r.transfer.id}}); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } this.after(); },
    filterOn(k){ const f = String(this.list.filter); return f === k || (k === 'released' && f.startsWith('released')); },
    isWatched(r){ return !!(this.watchMap[r.code] ?? r.watched); },
    async toggleWatch(code, row){ if (this.busy) return; const on = !this.isWatched(row || {code}); this.busy = true;
      try { const d = await this.call(on ? 'watch' : 'unwatch', {method:'POST', body:{code}}); this.watchMap = {...this.watchMap, [code]:on}; if (row) row.watched = on;
        if (this.D && this.D.code === code) this.D.watched = on; this.$emit('counts', {...this.counts, watching:d.count}); }
      catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    async remind(code){ if (this.busy) return; this.busy = true; try { await this.call('remind', {method:'POST', body:{code}}); if (this.doc.code) this.openDoc(this.doc.code); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    /** Deep link (route dm/<tracking no.>): og.js stores the code in sessionStorage 'og-open-doc' and fires window event 'og-open-doc'. */
    openPending(ev){ let code = ev && ev.detail && typeof ev.detail === 'string' ? ev.detail : ''; try { code = code || sessionStorage.getItem('og-open-doc') || ''; sessionStorage.removeItem('og-open-doc'); } catch {}
      code = String(code).trim(); if (code && /^[\w-]{1,100}$/.test(code)) this.openDoc(code); },
    setFilter(f){ this.list.filter = f; this.picked = []; this.load(1); },
    searchSoon(){ clearTimeout(this.timer); this.timer = setTimeout(() => this.load(1), 300); },
    async load(page){
      if (!this.area) return;
      const serial = ++this.serial; this.list.busy = true; this.list.error = '';
      try {
        const d = await this.call('list', {params:{area:this.area, tab:this.list.tab, filter:this.list.filter, q:this.list.q, page, pageSize:this.list.pageSize, counts:1}});
        if (serial !== this.serial) return; Object.assign(this.list, {rows:d.rows, total:d.total, page:d.page, more:d.more, pageSize:d.pageSize || this.list.pageSize, tabCounts:d.tabCounts || {}}); }
      catch (e) { if (serial === this.serial) { this.list.rows = []; this.list.total = 0; this.list.error = e.message; } } finally { if (serial === this.serial) this.list.busy = false; }
    },
    async loadHome(){
      try { const [a, b] = await Promise.all([this.call('list', {params:{area:'queue', tab:'incoming', pageSize:10}}), this.call('list', {params:{area:'my', tab:'created', pageSize:10}})]);
        this.home = {incoming:a.rows.slice(0, 6), mine:b.rows.slice(0, 6)}; } catch (e) { this.$emit('fail', e); }
      this.refreshCounts();
    },
    async refreshCounts(){ try { this.$emit('counts', await this.call('counts')); } catch {} },
    barH(n){ const max = Math.max(1, ...(this.rep.data.series || []).map(p => p.n)); return Math.max(2, Math.round(n * 100 / max)) + '%'; },
    async loadRep(){
      const R = this.rep, serial = (this._repSerial = (this._repSerial || 0) + 1); R.busy = true; R.error = '';
      const isReport = this.view === 'dm-reports' || this.view === 'dm-admin';
      try { const d = await this.call(isReport ? 'report' : 'analytics', {params:{[isReport ? 'kind' : 'tab']:this.view === 'dm-admin' ? 'transit' : R.tab, from:R.from, to:R.to}});
        if (serial !== this._repSerial) return; R.data = d; if (d.from && !R.from) { R.from = d.from; R.to = d.to; } }
      catch (e) { if (serial === this._repSerial) { R.data = null; R.error = e.message; } } finally { if (serial === this._repSerial) R.busy = false; }
    },
    setAdm(t){ this.adm.tab = t; this.adm.q = ''; this.adm.page = 1; this.loadAdm(); },
    admSoon(){ clearTimeout(this.admTimer); this.admTimer = setTimeout(() => this.loadAdm(1), 300); },
    async loadAdm(page){
      const A = this.adm; A.busy = true; A.error = ''; if (page) A.page = page;
      try {
        if (A.tab === 'dashboard') A.stats = await this.call('admin_stats');
        else if (A.tab === 'users') { const d = await this.call('admin_users', {params:{q:A.q, filter:A.filter, page:A.page}}); Object.assign(A, {rows:d.rows, total:d.total, more:d.more}); }
        else if (A.tab === 'offices') A.offices = await this.call('admin_offices');
        else if (A.tab === 'audit') { const d = await this.call('admin_audit', {params:{kind:A.kind, q:A.q, page:A.page}}); Object.assign(A, {rows:d.rows, total:d.total, more:d.more}); }
        else if (A.tab === 'indexes') A.idx = await this.call('admin_indexes');
        else if (A.tab === 'transit') { this.rep.data = null; await this.loadRep(); }
      } catch (e) { A.error = e.message; } finally { A.busy = false; }
    },
    editUser(u){ this.openModal('user', {id:u.id, name:u.name, username:u.username, office:u.office, department:u.department, position:u.position, admin:u.admin, active:u.active}); },
    initials(n){ return String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
    utc(v){ const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])) : null; },
    dayOf(v){ const d = this.utc(v); return d ? d.toDateString() : ''; },
    dayLabel(v){ const d = this.utc(v); if (!d) return ''; const t = new Date(); const y = new Date(Date.now() - 864e5); return d.toDateString() === t.toDateString() ? 'Today' : d.toDateString() === y.toDateString() ? 'Yesterday' : MON[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear(); },
    timeOf(v){ const d = this.utc(v); if (!d) return ''; const h = d.getHours(); return (h % 12 || 12) + ':' + pad(d.getMinutes()) + (h < 12 ? ' AM' : ' PM'); },
    when(v){ const d = this.utc(v); if (!d) return ''; return d.toDateString() === new Date().toDateString() ? this.timeOf(v) : MON[d.getMonth()] + ' ' + d.getDate(); },
    chatSearchSoon(){ clearTimeout(this.chatTimer); this.chatTimer = setTimeout(() => this.loadChats(1), 300); },
    async loadChats(page, quiet){
      const C = this.chat; if (!quiet) C.busy = true;
      try { const d = await this.call('conversations', {params:{page, q:C.q}}); C.rows = page === 1 ? d.rows : C.rows.concat(d.rows); C.page = d.page; C.more = d.more;
        this.$emit('counts', {...this.counts, unread:d.unread}); } catch (e) { if (!quiet) this.$emit('fail', e); } finally { C.busy = false; }
    },
    async openThread(c){
      const C = this.chat; C.id = c.id; C.cur = c; C.msgs = []; C.loading = true; C.text = '';
      try { const d = await this.call('messages', {params:{id:c.id}}); if (C.id !== c.id) return; C.msgs = d.rows; c.unread = 0; this.scrollThread(); this.refreshCounts(); }
      catch (e) { this.$emit('fail', e); } finally { C.loading = false; }
    },
    scrollThread(){ this.$nextTick(() => { const b = this.$refs.bubbles; if (b) b.scrollTop = b.scrollHeight; }); },
    async pollThread(){
      const C = this.chat; if (!C.id || document.hidden) return;
      const last = C.msgs.length ? C.msgs[C.msgs.length - 1].id : 0;
      try { const d = await this.call('messages', {params:{id:C.id, after:last}, quiet:true}); if (d.rows.length && C.id) { C.msgs = C.msgs.concat(d.rows.filter(m => !C.msgs.some(x => x.id === m.id))); this.scrollThread(); } } catch {}
    },
    startPolling(){ this.stopPolling(); let n = 0; this.pollTimer = setInterval(() => { if (document.hidden) return; this.pollThread(); if (++n % 6 === 0) this.loadChats(1, true); }, 4000); },
    stopPolling(){ if (this.pollTimer) clearInterval(this.pollTimer); this.pollTimer = null; },
    async sendMessage(){
      const C = this.chat, text = C.text.trim(); if (!text || C.sending || !C.id) return; C.sending = true;
      try { await this.call('message_send', {method:'POST', body:{id:C.id, text}, quiet:true}); C.text = ''; await this.pollThread(); this.loadChats(1, true); }
      catch (e) { this.$emit('fail', e); } finally { C.sending = false; }
    },
    openNewMessage(code){ this.peopleHits = []; this.openModal('newmsg', {to:null, q:'', code:code || '', text:''}); },
    peopleSoon(){ clearTimeout(this.peopleTimer); const q = this.form.q.trim(); if (q.length < 2) { this.peopleHits = []; return; }
      this.peopleTimer = setTimeout(async () => { try { this.peopleHits = await this.call('people', {params:{q}}); } catch { this.peopleHits = []; } }, 250); },
    assignFollowup(codes){ if (window.ogFollowup && codes && codes.length) window.ogFollowup.open('dmts', codes.slice(), this.embed ? 'Documents' : this.headTitle || 'Documents'); },
    printSlips(codes){ if (!codes || !codes.length) return; window.open('dmts/slip.php?codes=' + encodeURIComponent(codes.slice(0, 50).join(',')), '_blank', 'noopener'); },
    async fillForRelease(){ this.slips.busy = true; try { const d = await this.call('list', {params:{area:'my', tab:'for_release', pageSize:50}}); const have = new Set(this.slipCodes);
        const add = d.rows.map(r => r.code).filter(c => !have.has(c)); this.slips.text = (this.slips.text.trim() ? this.slips.text.trim() + '\n' : '') + add.join('\n'); if (!add.length) this.$emit('toast', 'No more documents ready for release.'); }
      catch (e) { this.$emit('fail', e); } finally { this.slips.busy = false; } },
    toggleAll(){ this.picked = this.allPicked ? [] : this.list.rows.map(r => r.code); },
    async openDoc(code){ this.doc = {code, data:null, busy:true, error:''}; document.body.style.overflow = 'hidden';
      try { const d = await this.call('track', {params:{code}}); if (this.doc.code === code) this.doc.data = d; } catch (e) { if (this.doc.code === code) this.doc.error = e.message; } finally { if (this.doc.code === code) this.doc.busy = false; } },
    closeDoc(){ this.doc = {code:'', data:null, busy:false, error:''}; if (!this.modal) document.body.style.overflow = ''; },
    after(){ this.picked = []; this.refreshCounts(); if (this.area) this.load(this.list.page); if (this.view === 'dm-all') { this.all.picked = []; this.loadAll(this.all.page); } if (this.view === 'dm-home') this.loadHome(); if (this.doc.code) this.openDoc(this.doc.code); },
    /* ---- v3.30 Document story (journey at a glance) and a clear confirmation after each action the server confirmed */
    offName(ab){ const k = String(ab || '').replace(/^sub:/, ''); if (!k) return 'any office (floating)'; const O = this.me.offices || {}; const o = [...(O.main || []), ...(O.sub || [])].find(x => x.ab === k); return o ? o.name : k; },
    nowTime(){ const d = new Date(), h = d.getHours(); return (h % 12 || 12) + ':' + pad(d.getMinutes()) + (h < 12 ? ' AM' : ' PM'); },
    noticeFrom(kind, r){
      const done = (r && r.done) || [], failed = (r && r.failed) || []; if (!done.length) return;
      const n = done.length, time = this.nowTime(), who = kind === 'send' ? 'Pending' : (this.me.name || this.me.display);
      const title = kind === 'send'
        ? (n === 1 ? 'Successfully transmitted to ' : n + ' documents successfully transmitted to ') + this.offName(r.dest)
        : (n === 1 ? 'Successfully received at ' : n + ' documents successfully received at ') + this.me.display;
      this.notice = {tone: failed.length ? 'warn' : 'ok', title: failed.length ? title + ' — ' + failed.length + ' not done' : title,
        detail: time + ' • Received by: ' + who, codes: done.map(x => x.code), failed: failed.map(x => x.message), source: this.view === 'dm-scan' ? 'scan' : 'doc'};
    },
    /** Where the document is now, in one line for the top of the panel. */
    nowText(D){ if (!D) return ''; if (D.done) return 'Completed'; if (D.here) return 'In your office'; if (D.status === 'IN_TRANSIT') return 'In transit to ' + this.offName(D.dest);
      if (D.status === 'SHIPPED') return 'Shipped to ' + (D.ship && D.ship.dest ? D.ship.dest : D.dest || 'another branch') + ' under a waybill';   // v4.6.3
      if (D.office) return 'Currently with ' + this.offName(D.office); return 'Floating — any office can receive it'; },
    /** v4.6.3: Ship Document — take this document out of shipping (before it is packed), or open its waybill on the Ship Document page. */
    async shipUntag(D){ if (this.busy || !D.ship) return; this.busy = true; try { await this.call('ship_untag', {method:'POST', body:{id:D.ship.itemId}}); this.openDoc(D.code); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    openWaybill(id){ try { sessionStorage.setItem('og-ship-waybill', String(id)); } catch {} if (this.view === 'dm-ship') window.dispatchEvent(new Event('og-ship-waybill')); else this.$emit('go', 'dm-ship'); },
    async receive(codes){ if (this.busy) return; this.busy = true; try { const r = await this.call('receive', {method:'POST', body:{codes}}); this.noticeFrom('receive', r); this.after(); } catch (e) { this.$emit('fail', e); } finally { this.busy = false; } },
    openSend(codes){ this.openModal('send', {codes:[...codes], dest:''}); },
    async openFollowup(){ this.openModal('followup', {code:this.D.code, busy:true, target:null, message:''});
      try { this.form.target = await this.call('followup_target', {params:{code:this.D.code}}); } catch (e) { this.modalError = e.message; } finally { this.form.busy = false; } },
    setScanMode(m){ this.scan.mode = m; this.focusScan();
      if (m === 'transfer' && !this.scan.people.length) this.call('coworkers').then(p => { this.scan.people = p; }).catch(e => { this.scan.log.unshift({code:'—', ok:false, message:e.message, time:''}); }); },
    unqueue(c){ this.scan.queue = this.scan.queue.filter(x => x !== c); this.focusScan(); },
    /** v3.53 Transfer mode: a scan is only checked and queued; nothing moves until Transfer is pressed. */
    async queueOne(code){
      const d = new Date(), time = (d.getHours() % 12 || 12) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
      if (this.scan.queue.includes(code)) { this.scan.log.unshift({code, ok:false, message:'Already in the list.', time}); this.beep(false); return; }
      try { const r = await this.call('transfer_check', {method:'POST', body:{code}, quiet:true}); this.scan.queue.push(r.code || code); this.beep(true); }
      catch (e) { this.scan.log.unshift({code, ok:false, message:e.message, time}); this.beep(false); }
    },
    async runTransfer(){
      if (!this.scan.queue.length || !this.scan.to || this.scan.busy) return; this.scan.busy = true;
      const d = new Date(), time = (d.getHours() % 12 || 12) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
      try {
        const r = await this.call('transfer_batch', {method:'POST', body:{toId:this.scan.to, codes:this.scan.queue}, quiet:true});
        for (const x of r.done || []) this.scan.log.unshift({code:x.code, ok:true, message:x.message, time});
        for (const x of r.failed || []) this.scan.log.unshift({code:x.code, ok:false, message:x.message, time});
        const left = (r.failed || []).map(x => x.code); this.scan.queue = this.scan.queue.filter(c => left.includes(c));
        this.beep(!left.length); this.refreshCounts();
      } catch (e) { this.scan.log.unshift({code:'—', ok:false, message:e.message, time}); this.beep(false); }
      finally { this.scan.busy = false; this.focusScan(); }
    },
    focusScan(){ this.$nextTick(() => this.$refs.scanBox && this.$refs.scanBox.focus()); },
    beep(ok){ if (!this.scan.sound) return; try { const A = this._ac || (this._ac = new (window.AudioContext || window.webkitAudioContext)()), o = A.createOscillator(), g = A.createGain();
      o.frequency.value = ok ? 880 : 220; o.type = ok ? 'sine' : 'square'; g.gain.value = .08; o.connect(g); g.connect(A.destination); o.start(); o.stop(A.currentTime + (ok ? .12 : .3)); } catch {} },
    /** Continuous scan: each code is received (or sent) at once; the session log shows what happened. */
    async scanOne(){
      const code = this.scan.code.trim().toUpperCase(); if (!code || this.scan.busy) return;
      if (this.scan.mode === 'transfer') { this.scan.code = ''; this.scan.busy = true; try { await this.queueOne(code); } finally { this.scan.busy = false; this.focusScan(); } return; }
      this.scan.busy = true; this.scan.code = '';
      const d = new Date(), time = (d.getHours() % 12 || 12) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()), send = this.scan.mode === 'send';
      try {
        let r;
        if (send) { const sub = String(this.scan.dest).startsWith('sub:'), dest = sub ? this.scan.dest.slice(4) : this.scan.dest; r = await this.call('send', {method:'POST', body:{codes:[code], dest, sub}, quiet:true}); }
        else r = await this.call('receive', {method:'POST', body:{codes:[code]}, quiet:true});
        const bad = ((r && (r.failed || r.skipped)) || [])[0];
        if (bad) { this.scan.log.unshift({code, ok:false, message:bad.message || bad.reason || 'Not done.', time}); this.beep(false); }
        else { const to = this.scan.dest ? this.officeName(String(this.scan.dest).replace(/^sub:/, '')) : 'any office (floating)';
          this.scan.log.unshift({code, ok:true, message:(((r && r.done) || [])[0] || {}).message || (send ? 'Sent to ' + to + '.' : 'Received at ' + this.me.display + '.'), time});
          this.noticeFrom(send ? 'send' : 'receive', r); this.beep(true); this.refreshCounts(); if (this.scan.openAfter) this.openDoc(code); }
      } catch (e) { this.scan.log.unshift({code, ok:false, message:e.message, time}); this.beep(false); }
      finally { this.scan.busy = false; this.focusScan(); }
    },
    whereParts(r){ const w = String(this.where(r) || '—'), i = w.indexOf('→'); return i < 0 ? [w, ''] : [w.slice(0, i).trim(), w.slice(i + 1).trim()]; },
    openCreate(){ this.created = null; this.files = {}; this.uploadNote = ''; this.openModal('create', {kind:'pr', amount:'', purpose:'', travel_from_date:'', travel_to_date:'', reason_for_travel:'', reason_other:'', title_activity:'',
      from_citymun_desc:'', to_citymun_desc:'', fundId:'', payee:'', payee_id:'', document_type:'', document_number:'', document_title:'', requested_action:'', deadline_date:'', contact_person:'', contact_number:'', description:'', remarks:'', office:''}); },
    createAnother(){ const k = this.form.kind, o = this.form.office; this.openCreate(); this.form.kind = k; this.form.office = o || ''; },
    openCreated(){ const c = this.created.code; this.closeModal(); this.openDoc(c); },
    pickFile(key, ev){ const f = ev.target.files[0]; ev.target.value = ''; if (!f) return;
      if (f.size > (this.me.fileMax || 5242880)) { this.modalError = f.name + ' is larger than 5 MB (DMTS limit).'; return; }
      if (!['application/pdf','image/jpeg','image/png'].includes(f.type)) { this.modalError = f.name + ' must be a PDF, JPG or PNG file.'; return; }
      this.modalError = ''; this.files = {...this.files, [key]:f}; },
    payeeSoon(){ this.form.payee_id = ''; clearTimeout(this.payeeTimer); const q = this.form.payee.trim(); if (q.length < 2) { this.payeeHits = []; return; }
      this.payeeTimer = setTimeout(async () => { try { this.payeeHits = await this.call('payees', {params:{q}}); } catch { this.payeeHits = []; } }, 250); },
    openModal(kind, form){ this.modal = kind; this.form = form; this.modalError = ''; document.body.style.overflow = 'hidden'; },
    closeModal(){ if (this.busy) return; this.modal = ''; this.form = {}; this.created = null; this.payeeHits = []; if (!this.doc.code) document.body.style.overflow = ''; },
    /* ---- v3.29 Track a document: keyword search over all of DMTS; Scan reads a QR / barcode with the camera */
    trkSoon(){ clearTimeout(this.trk.timer); if (this.trk.q.trim().length < 3) { Object.assign(this.trk, {rows:[], total:0, more:false, searched:'', error:'', busy:false}); return; } Object.assign(this.trk, {busy:true}); this.trk.timer = setTimeout(() => this.trkRun(false), 300); },
    async trkRun(openExact, page = 1){
      clearTimeout(this.trk.timer);
      const q = this.trk.q.trim(); if (q.length < 3) { Object.assign(this.trk, {rows:[], total:0, more:false, searched:'', error:''}); return; }
      const serial = ++this.trk.serial; Object.assign(this.trk, {busy:true, error:''});
      try {
        const d = await this.call('search', {params:{q, page, pageSize:20}, quiet:true});
        if (serial !== this.trk.serial) return;
        Object.assign(this.trk, {rows:page > 1 ? [...this.trk.rows, ...d.rows] : d.rows, total:d.total, page:d.page, more:d.more, searched:q});
        if (openExact && page === 1 && d.rows.length && d.rows[0].exact) this.openDoc(d.rows[0].code);   // an exact tracking number opens the document
      } catch (e) { if (serial === this.trk.serial) Object.assign(this.trk, {error:e.message}); }
      finally { if (serial === this.trk.serial) this.trk.busy = false; }
    },
    /** The tracking number inside what a QR code says (plain text, or a link ending in ?code=… or the last path part). */
    trkCodeOf(raw){
      let s = String(raw || '').trim(); if (!s) return '';
      const m = s.match(/[?&](?:code|tn|track)=([^&#]+)/i);
      if (m) s = decodeURIComponent(m[1]); else if (/^https?:/i.test(s)) s = (s.split(/[?#]/)[0].split('/').filter(Boolean).pop() || '');
      s = s.trim();
      return /^[\w\-]{3,100}$/.test(s) ? s : '';
    },
    trkJsQR(){
      if (window.jsQR) return Promise.resolve(window.jsQR);
      if (!window.__ogJsqr) window.__ogJsqr = new Promise(res => { const s = document.createElement('script'); s.src = 'assets/jsqr.js'; s.onload = () => res(window.jsQR || null); s.onerror = () => res(null); document.head.appendChild(s); });
      return window.__ogJsqr;
    },
    async trkScan(){
      Object.assign(this.trk, {error:''});
      if (!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia)) { Object.assign(this.trk, {error:'The camera is not available in this browser here (it needs HTTPS). Type the tracking number, or use a barcode scanner in the box.'}); return; }
      try {
        const det = 'BarcodeDetector' in window ? new BarcodeDetector({formats:['qr_code', 'code_128', 'code_39']}) : null;
        const jsQR = det ? null : await this.trkJsQR();
        if (!det && !jsQR) { Object.assign(this.trk, {error:'The QR reader could not be loaded. Type the tracking number instead.'}); return; }
        const stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}, audio:false});
        Object.assign(this.trk, {cam:true, stream});
        await this.$nextTick();
        const v = this.$refs.trkVideo; if (!v) { this.trkStopCam(); return; }
        v.srcObject = stream; await v.play().catch(() => {});
        const cv = document.createElement('canvas'), cx = cv.getContext('2d', {willReadFrequently:true});
        const look = async () => {
          if (!this.trk.cam) return;
          let raw = '';
          try {
            if (v.readyState >= 2 && v.videoWidth) {
              if (det) { const hits = await det.detect(v); raw = hits[0] ? hits[0].rawValue : ''; }
              else { cv.width = v.videoWidth; cv.height = v.videoHeight; cx.drawImage(v, 0, 0); const img = cx.getImageData(0, 0, cv.width, cv.height); const r = jsQR(img.data, cv.width, cv.height, {inversionAttempts:'dontInvert'}); raw = r ? r.data : ''; }
            }
          } catch (e) { raw = ''; }
          const code = this.trkCodeOf(raw);
          if (code) { this.trkStopCam(); this.trk.q = code; this.trkRun(true); return; }
          this.trk.scanTimer = setTimeout(look, 250);
        };
        look();
      } catch (e) {
        this.trkStopCam();
        Object.assign(this.trk, {error: e && e.name === 'NotAllowedError' ? 'The camera permission was refused. Allow the camera for this site, or type the tracking number.' : 'The camera could not be started. Type the tracking number instead.'});
      }
    },
    trkStopCam(){ clearTimeout(this.trk.scanTimer); const s = this.trk.stream; if (s) s.getTracks().forEach(t => t.stop()); Object.assign(this.trk, {cam:false, stream:null, scanTimer:null}); },
    async submitModal(){
      if (this.busy) return; this.busy = true; this.modalError = ''; const f = this.form;
      try {
        if (this.modal === 'create') {
          const need = f.kind === 'pr' ? ['ppmp','market_scoping','pr'] : f.kind === 'travel' ? ['itinerary','travel_order'] : [];
          if (f.kind === 'pr') for (const k of need) if (!this.files[k]) throw Error('Attach all three files: PPMP, market scoping and the Purchase Request.');
          const ids = {};
          for (const k of need) { const file = this.files[k]; if (!file) continue; this.uploadNote = 'Uploading ' + file.name + '…';
            ids[k] = (await this.call('upload', {method:'POST', params:{name:file.name}, raw:file, quiet:true})).uploadId; }
          this.uploadNote = '';
          const body = {...f, files:ids}; if (!body.office) delete body.office;   // v4.0 phase 2: create for another office (Super User)
          if (f.kind === 'travel') { const o = (this.me.funds || []).find(x => String(x.id) === String(f.fundId)); Object.assign(body, {source_of_fund_office_id:o ? o.id : '', source_of_fund_office_name:o ? o.name : '', source_of_fund_office_ab:o ? o.ab : '', source_of_fund_office_code:o ? o.code : ''}); }
          this.created = await this.call('create', {method:'POST', body});
          this.refreshCounts(); if (this.area) this.load(1); if (this.view === 'dm-home') this.loadHome(); if (this.view === 'dm-all') this.loadAll(1);
        } else if (this.modal === 'send') {
          const sub = String(f.dest).startsWith('sub:'), dest = sub ? f.dest.slice(4) : f.dest;
          const sent = await this.call('send', {method:'POST', body:{codes:f.codes, dest, sub}}); this.noticeFrom('send', sent); this.modal = ''; this.after();   // v4.4.0: any office (no "usual route" check)
        } else if (this.modal === 'transfer') { await this.call('transfer', {method:'POST', body:{code:f.code, toId:f.toId}}); this.modal = ''; this.after(); }
        else if (this.modal === 'su-complete' || this.modal === 'su-delete') {
          const del = this.modal === 'su-delete'; if (del && !f.confirm) throw Error('Tick the box to confirm the deletion.');
          if (!del && String(f.reason || '').trim().length < 3) throw Error('Write the reason. It is kept with each document’s record.');
          await this.call(del ? 'su_delete' : 'su_complete', {method:'POST', body:{codes:f.codes, reason:f.reason.trim()}}); this.modal = ''; this.after(); }
        else if (this.modal === 'su-edit') {
          const fields = {}; for (const x of f.fields) if (f.values[x.key] !== x.value) fields[x.key] = f.values[x.key];
          if (!Object.keys(fields).length) throw Error('Change at least one detail.');
          if (String(f.reason || '').trim().length < 3) throw Error('Write the reason for the correction.');
          await this.call('su_edit', {method:'POST', body:{code:f.code, fields, reason:f.reason.trim(), snapshot:f.snapshot}}); this.modal = ''; this.after(); }
        else if (this.modal === 'remark') { await this.call('remark', {method:'POST', body:{code:f.code, text:f.text}}); this.modal = ''; this.after(); }
        else if (this.modal === 'complete') { await this.call('complete', {method:'POST', body:{code:f.code, note:f.note}}); this.modal = ''; this.after(); }
        else if (this.modal === 'user') { await this.call('admin_user_save', {method:'POST', body:{id:f.id, office:f.office, department:f.department, position:f.position, admin:f.admin, active:f.active}}); this.modal = ''; this.loadAdm(); }
        else if (this.modal === 'newmsg') { const r = await this.call('conversation_start', {method:'POST', body:{to:f.to.id, code:String(f.code || '').trim(), text:f.text}});
          this.modal = ''; if (this.view !== 'dm-messages') this.$emit('go', 'dm-messages'); else { await this.loadChats(1); const c = this.chat.rows.find(x => x.id === r.id); if (c) this.openThread(c); } }
        else if (this.modal === 'followup') { await this.call('followup', {method:'POST', body:{code:f.code, receiptId:f.target.receiptId, message:f.message}}); this.modal = ''; }
        if (!this.modal) { this.form = {}; if (!this.doc.code) document.body.style.overflow = ''; }
      } catch (e) { this.modalError = e.message; this.uploadNote = ''; } finally { this.busy = false; }
    },
  },
};
component.data = (orig => function(){ const d = orig(); d.intent = null; return d; })(component.data);
component.mounted = function(){ this._openDoc = ev => this.openPending(ev); window.addEventListener('og-open-doc', this._openDoc); this.openPending();
  this._fu = () => { this.fuCan = !!(window.ogFollowupCan || {}).dmts; }; this._fu(); window.addEventListener('og-followup-ready', this._fu); };
component.beforeUnmount = function(){ this.stopPolling(); this.trkStopCam(); window.removeEventListener('og-open-doc', this._openDoc); window.removeEventListener('og-followup-ready', this._fu); };
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-dmts', component));
})();
