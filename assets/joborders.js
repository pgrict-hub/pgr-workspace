'use strict';
/*
 * Job Orders — staff screens inside PGR-WORKSPACE (orders, batch approval, persons, DTR & AR, settings, import).
 * Registered as the <og-joborders> component before og.js mounts the app. Server: joborders/api.php.
 */
(() => {
const API = 'joborders/api.php';
const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const pad = n => String(n).padStart(2, '0');
const longDate = v => { const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MONTHS[+m[2]-1]+' '+(+m[3])+', '+m[1] : (v || '—'); };
const shortStamp = v => { if (!v) return ''; const d = new Date(String(v).replace(' ', 'T')+(String(v).endsWith('Z')?'':'Z')); return isNaN(d) ? String(v) : MONTHS[d.getMonth()].slice(0,3)+' '+d.getDate(); };
const shortDate = v => { const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MONTHS[+m[2]-1].slice(0,3)+' '+(+m[3])+', '+m[1] : (v || '—'); };
const stamp = v => { if (!v) return '—'; const d = new Date(String(v).replace(' ', 'T')+(String(v).endsWith('Z')?'':'Z')); if (isNaN(d)) return String(v); const h = d.getHours(); return MONTHS[d.getMonth()].slice(0,3)+' '+d.getDate()+', '+d.getFullYear()+' · '+(h%12||12)+':'+pad(d.getMinutes())+(h<12?' AM':' PM'); };
const periodLabel = p => { const m = String(p||'').match(/^(\d{4})-(\d{2})$/); return m ? MONTHS[+m[2]-1]+' '+m[1] : p; };
const ini = n => String(n||'?').trim().split(/\s+/).filter(Boolean).slice(0,2).map(v => v[0]).join('').toUpperCase();
const TABS = [['all','All'],['drafts','Drafts'],['approval','For approval'],['approved','Approved'],['active','Active'],['ending','Ending in 30 days'],['ended','Ended / cancelled'],['unsigned','Signature pending']];
const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('');
const DTR_SHOW = [['all','Everyone','All'],['missing','Missing a document','Missing'],['missing_dtr','No DTR yet','No DTR'],['missing_ar','No acc. report yet','No AR'],['complete','Complete','Done']];
const LIST_BLANK = {q:'', surname:'', office:'', fund:'', position:'', year:'', status:'', sign:'', createdBy:'', dateField:'period', from:'', to:'', og:false, letter:''};
const STATUS_CLS = {draft:'', for_approval:'for_approval', signed:'completed', cancelled:'cancelled', ended:'returned'};

const TEMPLATE = `
<div class="jo">
  <!-- ======================================================== ORDERS -->
  <section v-if="view==='jo-orders'||view==='jo-approved'">
    <div class="page-head"><div v-if="view==='jo-approved'"><div class="page-icon"><og-icon name="printer"></og-icon></div><h1>Approved job orders</h1>
      <p>Approved and signed orders, ready to print — one at a time, or many in one go.</p></div>
      <div v-else><div class="page-icon"><og-icon name="file"></og-icon></div><h1>Job orders</h1>
      <p>Every job order of the Provincial Government, one control-number series per year. Drafts carry a temporary number until the Governor approves.</p></div>
      <div class="page-actions"><button class="btn" @click="exportList()" :disabled="!list.total" title="Download this list as a spreadsheet (opens in Excel)"><og-icon name="download" class="sm"></og-icon>Export</button>
        <button class="btn primary" v-if="isStaff" @click="openOrderForm()"><og-icon name="plus" class="sm"></og-icon>New job order</button></div></div>
    <div class="db-bar" v-if="view!=='jo-approved'">
      <div class="db-tabs" role="tablist"><button class="db-tab" v-for="t in TABS" :key="t[0]" :class="{on:list.tab===t[0]}" @click="setTab(t[0])">{{t[1]}}<span class="count-badge" v-if="tabCount(t[0])">{{tabCount(t[0])}}</span></button></div>
    </div>
    <!-- filters: the common ones in one row, the rest under "More filters" -->
    <div class="jo-filters">
      <input type="search" class="jo-f-search" v-model="list.q" @input="searchSoon" placeholder="Name, number, position, office…" aria-label="Search job orders">
      <input class="jo-f-sm" v-model="list.surname" @input="searchSoon" placeholder="Surname" aria-label="Surname starts with">
      <input class="jo-f-md" v-model="list.office" @input="searchSoon" list="jo-office-names" placeholder="Report to (office)" aria-label="Report to office">
      <select v-model="list.sort" @change="loadList(1)" aria-label="Sort"><option value="">Sort: {{sortLabel(defaultSort)}}</option><option v-for="o in sortOptions" :key="o[0]" :value="o[0]">Sort: {{o[1]}}</option></select>
      <button class="btn sm" :class="{on:list.more}" @click="list.more=!list.more" :aria-expanded="list.more"><og-icon name="search" class="sm"></og-icon>More filters<span class="count-badge" v-if="extraFilterCount">{{extraFilterCount}}</span></button>
      <button class="btn sm ghost" v-if="filterCount" @click="clearFilters">Clear filters</button>
    </div>
    <div class="jo-more" v-if="list.more">
      <label class="field"><span>Charged to (fund office)</span><input v-model="list.fund" @input="searchSoon" list="jo-office-names" placeholder="Any"></label>
      <label class="field"><span>Position</span><input v-model="list.position" @input="searchSoon" list="jo-positions-f" placeholder="Any"><datalist id="jo-positions-f"><option v-for="p in positions" :key="p" :value="p"></option></datalist></label>
      <label class="field"><span>Year</span><select v-model="list.year" @change="loadList(1)"><option value="">All years</option><option v-for="y in years" :key="y" :value="y">{{y}}</option></select></label>
      <label class="field" v-if="list.tab==='all'"><span>Status</span><select v-model="list.status" @change="loadList(1)"><option value="">Any</option><option v-for="(v,k) in statuses" :key="k" :value="k">{{v}}</option></select></label>
      <label class="field" v-if="['all','approved','active','ending','ended'].includes(list.tab)"><span>Signature</span><select v-model="list.sign" @change="loadList(1)"><option value="">Any</option><option v-for="(v,k) in signModes" :key="k" :value="k">{{v}}</option></select></label>
      <div class="field jo-f-dates"><span>Date</span><div class="jo-f-row"><select v-model="list.dateField" @change="list.from||list.to?loadList(1):null" aria-label="Which date"><option v-for="d in dateFields" :key="d[0]" :value="d[0]">{{d[1]}}</option></select>
        <input type="date" v-model="list.from" @change="loadList(1)" aria-label="From"><span class="small muted">to</span><input type="date" v-model="list.to" @change="loadList(1)" aria-label="To"></div>
        <div class="pills" style="margin-top:4px"><button type="button" class="pill-btn" v-for="q in dateQuick" :key="q[0]" @click="setDateRange(q)">{{q[0]}}</button></div></div>
      <label class="field" v-if="list.tab==='drafts'||list.tab==='approval'||list.tab==='all'"><span>Drafted by</span><input v-model="list.createdBy" @input="searchSoon" placeholder="Any"></label>
      <label class="check"><input type="checkbox" v-model="list.og" @change="loadList(1)"> OG-charged only</label>
      <label class="field"><span>Rows per page</span><select v-model.number="list.pageSize" @change="loadList(1)"><option :value="50">50</option><option :value="100">100</option><option :value="200">200</option><option :value="500">500</option></select></label>
      <div class="field span-all"><span>Surname starts with</span><div class="jo-letters"><button type="button" v-for="l in LETTERS" :key="l" :class="{on:list.letter===l}" @click="list.letter=list.letter===l?'':l;loadList(1)">{{l}}</button></div></div>
    </div>
    <div class="callout teal" v-if="list.tab==='approved'"><og-icon name="printer"></og-icon><div class="small">Approved orders, ready to print. <strong>Print</strong> opens the signed PDF of one order. Tick several (or none, for everything listed) and use <strong>Print</strong> above the list to get one PDF with one order per page — a print copy; each order's signed PDF stays as it is.</div></div>
    <div class="bulk-bar" v-if="selected.length||list.tab==='approved'">
      <strong class="num" v-if="selected.length">{{selected.length}} selected</strong>
      <button class="btn sm primary" v-if="isStaff&&list.tab==='drafts'&&selected.length" @click="submitSelected" :disabled="busy">Send for approval</button>
      <button class="btn sm primary" v-if="isApprover&&list.tab==='approval'&&selected.length" @click="openApproveModal(selectedRows)" :disabled="busy">Approve {{selected.length}}</button>
      <button class="btn sm" :class="{primary:list.tab==='approved'}" v-if="selected.length&&printableSelected.length" @click="printSelected" :disabled="busy"><og-icon name="printer" class="sm"></og-icon>Print {{printableSelected.length}} order{{printableSelected.length===1?'':'s'}}</button>
      <button class="btn sm" :class="{primary:list.tab==='approved'}" v-if="!selected.length&&list.tab==='approved'&&list.total" @click="printAll" :disabled="busy||list.total>500" :title="list.total>500?'Narrow the filters to 500 or fewer':''"><og-icon name="printer" class="sm"></og-icon>Print all {{list.total}} listed</button>
      <span class="small" v-if="!selected.length&&list.tab==='approved'&&list.total>500">Narrow the filters (date, office…) to 500 or fewer to print in one go.</span>
      <button class="btn sm" v-if="selected.length" @click="exportList(true)">Export selected</button>
      <button class="btn sm ghost" v-if="selected.length" @click="selected=[]">Clear</button>
    </div>
    <div class="db-count">{{list.busy?'Loading…':list.total+' job order'+(list.total===1?'':'s')}}<template v-if="filterCount&&!list.busy"> · filtered</template></div>
    <div class="table-wrap"><table class="db jo-list">
      <thead><tr>
        <th class="check-col"><input type="checkbox" :checked="allSelected" @change="toggleAll" aria-label="Select all on this page"></th>
        <th>Number</th><th>Name</th><th v-if="list.tab!=='approved'">Position</th><th>Report to</th><th>Period</th>
        <template v-if="list.tab==='approved'"><th>Approved</th><th>Signature</th></template><template v-else><th>Fund</th><th>Status</th></template><th></th></tr></thead>
      <tbody>
        <tr v-for="r in list.rows" :key="r.Id" @click="openPeek(r.Id)" :class="{tracked:peek.id===r.Id}">
          <td class="check-col" @click.stop><input type="checkbox" :value="r.Id" v-model="selected" :aria-label="'Select '+r.Number"></td>
          <td class="nowrap jc-no"><span class="track-code num">{{r.Number}}</span><div class="small faint" v-if="r.IsOgCharged">OG-charged</div></td>
          <td class="title-cell jc-name">{{r.FullName}}<span class="sub" v-if="list.tab==='approved'">{{r.Position}}</span></td>
          <td class="jc-pos" v-if="list.tab!=='approved'">{{r.Position}}</td>
          <td class="jc-office">{{r.OfficeCode}}<span class="small faint" v-if="r.Station"> · {{r.Station}}</span></td>
          <td class="nowrap num jc-period">{{shortDate(r.EffectiveFrom)}} – {{shortDate(r.EffectiveTo)}}</td>
          <template v-if="list.tab==='approved'">
            <td class="small jc-extra">{{stamp(r.ApprovedAt)}}<div class="faint">{{r.ApprovedByName}}</div></td>
            <td class="jc-status"><span class="tag" :class="r.SignatureMode==='digital'?'teal':''">{{r.SignatureMode==='digital'?'PNPKI':r.SignatureMode==='pending'?'Pending':(signModes[r.SignatureMode]||'—')}}</span><div class="small faint" v-if="r.Status==='ended'">ended early</div></td>
          </template>
          <template v-else>
            <td class="small jc-extra">{{r.FundCode}}<template v-if="r.FundName&&r.FundName!==r.FundOffice"> · {{r.FundName}}</template></td>
            <td class="jc-status"><span class="tag dot" :class="statusCls(r)">{{statusText(r)}}</span></td>
          </template>
          <td class="right nowrap jc-act" @click.stop>
            <a v-if="r.HasPdf&&list.tab==='approved'" class="btn sm" :href="'joborders/file.php?kind=pdf&view=1&id='+r.Id" target="_blank" rel="noopener" title="Open the signed PDF to print it"><og-icon name="printer" class="sm"></og-icon>Print</a>
            <a v-else-if="r.HasPdf" class="btn ghost sm" :href="'joborders/file.php?kind=pdf&view=1&id='+r.Id" target="_blank" rel="noopener" title="Open PDF"><og-icon name="file" class="sm"></og-icon></a>
            <a v-if="r.HasPdf&&list.tab==='approved'" class="btn ghost sm" :href="'joborders/file.php?kind=pdf&id='+r.Id" title="Download the signed PDF"><og-icon name="download" class="sm"></og-icon></a></td>
        </tr>
      </tbody></table></div>
    <p class="empty" v-if="!list.busy&&!list.rows.length">{{filterCount?'No job orders match the filters.':list.tab==='drafts'?'No drafts.':list.tab==='approval'?'Nothing waiting for approval.':list.tab==='approved'?'No approved orders yet.':'No job orders match.'}} <button class="link" v-if="filterCount" @click="clearFilters">Clear filters</button></p>
    <div class="pager" v-if="list.total>list.pageSize"><button class="btn sm" :disabled="list.page<=1" @click="loadList(list.page-1)">Previous</button><span class="small">Page {{list.page}} of {{Math.ceil(list.total/list.pageSize)}}</span><button class="btn sm" :disabled="list.page*list.pageSize>=list.total" @click="loadList(list.page+1)">Next</button></div>
  </section>

  <!-- ======================================================== FOR APPROVAL (Governor / EA) -->
  <section v-if="view==='jo-approval'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="check"></og-icon></div><h1>For the Governor's approval</h1>
      <p>Approving assigns the next control number, generates the order and signs it with the Governor's PNPKI certificate. Tick several to approve in one go.</p></div>
      <div class="page-actions" v-if="isApprover"><button class="btn primary" :disabled="!approvalView.length||busy" @click="openApproveModal(approvalView)">Approve {{approvalView.length===approval.rows.length?'all ':''}}{{approvalView.length}}</button></div></div>
    <div class="callout warn" v-if="!settings.has_cert"><og-icon name="alert"></og-icon><div><strong>No PNPKI certificate on file.</strong> Orders will be numbered and generated, with the digital signature pending. A Super Admin uploads the certificate in <button class="link" @click="$emit('go','jo-settings')">Settings</button>; pending orders are then signed in one click.</div></div>
    <div class="jo-filters">
      <input type="search" class="jo-f-search" v-model="approval.q" placeholder="Name, position, office, fund…" aria-label="Search">
      <input class="jo-f-sm" v-model="approval.surname" placeholder="Surname" aria-label="Surname starts with">
      <select v-model="approval.office" aria-label="Office"><option value="">All offices ({{approval.rows.length}})</option><option v-for="o in approvalOffices" :key="o[0]" :value="o[0]">{{o[0]}} ({{o[1]}})</option></select>
      <select v-model="approval.sort" aria-label="Sort"><option value="sent">Sort: oldest sent first</option><option value="surname">Sort: surname A–Z</option><option value="office">Sort: office</option><option value="start">Sort: start date</option></select>
      <input type="date" v-model="approval.from" aria-label="Starting from" title="Period starts on or after"><button class="btn sm ghost" v-if="approval.q||approval.surname||approval.office||approval.from" @click="Object.assign(approval,{q:'',surname:'',office:'',from:''})">Clear filters</button>
    </div>
    <div class="bulk-bar" v-if="selected.length&&isApprover"><strong class="num">{{selected.length}} selected</strong><button class="btn sm primary" @click="openApproveModal(selectedRows)" :disabled="busy">Approve {{selected.length}}</button><button class="btn sm ghost" @click="selected=[]">Clear</button></div>
    <div class="db-count">{{approval.busy?'Loading…':approvalView.length+' of '+approval.rows.length+' waiting'}}</div>
    <div class="table-wrap"><table class="db">
      <thead><tr><th class="check-col" v-if="isApprover"><input type="checkbox" :checked="allApprovalSelected" @change="toggleAllApproval" aria-label="Select all"></th><th>Temp. no.</th><th>Name</th><th>Position</th><th>Report to</th><th>Period</th><th>Order date</th><th>Fund</th><th>Sent</th><th></th></tr></thead>
      <tbody><tr v-for="r in approvalView" :key="r.Id" @click="openPeek(r.Id)">
        <td class="check-col" v-if="isApprover" @click.stop><input type="checkbox" :value="r.Id" v-model="selected"></td>
        <td class="nowrap num">{{r.TempNo}}</td><td class="title-cell">{{r.FullName}}<span class="sub" v-if="r.IsOgCharged">OG-charged</span></td><td>{{r.Position}}</td>
        <td>{{r.OfficeName}}<span class="small faint" v-if="r.Station"> · {{r.Station}}</span></td><td class="nowrap num">{{shortDate(r.EffectiveFrom)}} – {{shortDate(r.EffectiveTo)}}</td><td class="nowrap num">{{shortDate(r.OrderDate)}}</td>
        <td class="small">{{r.FundName}}</td><td class="small nowrap">{{stamp(r.SubmittedAt)}}<div class="faint">{{r.CreatedByName}}</div></td>
        <td class="right nowrap" @click.stop><button class="btn sm primary" v-if="isApprover" @click="openApproveModal([r])">Approve</button></td></tr></tbody></table></div>
    <p class="empty" v-if="!approval.busy&&!approvalView.length">{{approval.rows.length?'No order matches the filters.':'Nothing waiting for approval.'}}</p>
  </section>

  <!-- ======================================================== PERSONS -->
  <section v-if="view==='jo-persons'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="users"></og-icon></div><h1>Job order personnel</h1>
      <p>One profile per person across the years. OG-charged personnel carry the full profile — address, IDs, Landbank account (shown masked; every reveal is recorded).</p></div>
      <div class="page-actions"><button class="btn primary" v-if="isStaff" @click="openPersonForm()"><og-icon name="plus" class="sm"></og-icon>New person</button></div></div>
    <div class="db-bar"><div class="filter-chips">
        <button class="chip" :class="{on:persons.filter==='active'}" @click="setPersonFilter('active')">With an active order</button>
        <button class="chip" :class="{on:persons.filter==='og'}" @click="setPersonFilter('og')">OG-charged</button>
        <button class="chip" :class="{on:persons.filter==='bank'}" @click="setPersonFilter('bank')">OG-charged without bank account</button>
        <button class="chip" :class="{on:persons.filter===''}" @click="setPersonFilter('')">Everyone</button></div>
      <div class="db-tools"><input type="search" v-model="persons.q" @input="personsSoon" placeholder="Search a name…" aria-label="Search personnel"></div></div>
    <div class="db-count">{{persons.busy?'Loading…':persons.total+' person'+(persons.total===1?'':'s')}}</div>
    <div class="table-wrap"><table class="db">
      <thead><tr><th>Name</th><th>Latest order</th><th>Position</th><th>Office</th><th>Until</th><th>Mobile</th><th>Bank</th><th></th></tr></thead>
      <tbody><tr v-for="p in persons.rows" :key="p.Id" @click="openPerson(p.Id)" :class="{tracked:person.id===p.Id}">
        <td class="title-cell"><span class="avatar" style="display:inline-grid;margin-right:8px;vertical-align:middle">{{ini(p.FullName)}}</span>{{p.FullName}}<span class="sub" v-if="p.IsOgCharged">OG-charged</span></td>
        <td class="num nowrap">{{p.LastControlNo||'—'}}</td><td>{{p.LastPosition||'—'}}</td><td>{{p.LastOffice||'—'}}</td><td class="num nowrap" :class="{muted:p.LastEffectiveTo<today}">{{p.LastEffectiveTo?shortDate(p.LastEffectiveTo):'—'}}</td>
        <td class="num">{{p.Mobile||'—'}}</td><td class="num">{{p.HasBank?'•••• '+p.BankLast4:(p.IsOgCharged?'missing':'—')}}</td>
        <td class="right nowrap" @click.stop><button class="btn ghost sm" v-if="isStaff" @click="openPersonForm(p)">Edit</button></td></tr></tbody></table></div>
    <p class="empty" v-if="!persons.busy&&!persons.rows.length">No one matches.</p>
    <div class="pager" v-if="persons.total>persons.pageSize"><button class="btn sm" :disabled="persons.page<=1" @click="loadPersons(persons.page-1)">Previous</button><span class="small">Page {{persons.page}}</span><button class="btn sm" :disabled="persons.page*persons.pageSize>=persons.total" @click="loadPersons(persons.page+1)">Next</button></div>
  </section>

  <!-- ======================================================== DTR & AR -->
  <section v-if="view==='jo-dtr'" class="jo-dtr-page" :class="{compact:dtr.compact}">
    <div class="page-head"><div><div class="page-icon"><og-icon name="clock"></og-icon></div><h1>DTR &amp; accomplishment reports</h1>
      <p>Everyone with a job order in force during the month — all offices — is listed here. Tick the people whose papers came in and mark them in one go, or tap a single mark.</p></div>
      <div class="page-actions"><select v-model="dtr.period" @change="dtr.sel=[];loadDtr()" aria-label="Month"><option v-for="m in dtrMonths" :key="m" :value="m">{{periodLabel(m)}}</option></select>
        <button class="btn" :class="{icon:dtr.compact}" @click="dtrPrint" :disabled="!dtr.total" title="Print a checklist, grouped by office, with the filters below" aria-label="Print checklist"><og-icon name="printer" class="sm"></og-icon><span v-if="!dtr.compact">Checklist</span></button>
        <button class="btn" :class="{icon:dtr.compact}" @click="dtrExport" :disabled="!dtr.total" title="Download as a spreadsheet (opens in Excel)" aria-label="Export"><og-icon name="download" class="sm"></og-icon><span v-if="!dtr.compact">Export</span></button>
        <button class="btn" :class="{icon:dtr.compact}" @click="setDtrCompact(!dtr.compact)" :title="dtr.compact?'Show the summary panels':'Minimise the panels — more room for the list'" :aria-label="dtr.compact?'Show panels':'Minimise panels'"><og-icon :name="dtr.compact?'down':'sidebar'" class="sm"></og-icon><span v-if="!dtr.compact">Minimise panels</span></button></div></div>

    <!-- full panels (hidden when minimised) -->
    <template v-if="!dtr.compact">
      <div class="jo-progress jo-progress-3" v-if="dtr.total">
        <div><div class="rail-kicker">DTR received</div><div class="rail-big"><span class="num">{{dtr.dtrDone}}</span><span class="muted">of {{dtr.total}}</span></div><div class="rail-bar"><span :style="{width:pct(dtr.dtrDone,dtr.total)+'%'}"></span></div></div>
        <div><div class="rail-kicker">Accomplishment report received</div><div class="rail-big"><span class="num">{{dtr.arDone}}</span><span class="muted">of {{dtr.total}}</span></div><div class="rail-bar"><span :style="{width:pct(dtr.arDone,dtr.total)+'%'}"></span></div></div>
        <div><div class="rail-kicker">Complete (both)</div><div class="rail-big"><span class="num">{{dtrStats.both}}</span><span class="muted">of {{dtr.total}} · {{dtr.total-dtrStats.both}} still missing</span></div><div class="rail-bar"><span :style="{width:pct(dtrStats.both,dtr.total)+'%'}"></span></div></div>
      </div>
      <div class="jo-offices" v-if="dtr.offices&&dtr.total">
        <table class="db"><thead><tr><th>{{dtr.by==='fund'?'Charged to':'Office (report to)'}}</th><th class="right">Personnel</th><th class="right">DTR</th><th class="right">Acc. report</th><th>Complete</th></tr></thead>
          <tbody><tr v-for="g in dtrOfficeStats" :key="g.key" @click="dtr.office=dtr.office===g.key?'':g.key;dtr.limit=300" :class="{tracked:dtr.office===g.key}">
            <td class="title-cell">{{g.key}}</td><td class="right num">{{g.n}}</td><td class="right num" :class="{muted:g.dtr===g.n}">{{g.dtr}}</td><td class="right num" :class="{muted:g.ar===g.n}">{{g.ar}}</td>
            <td style="min-width:140px"><div class="rail-bar"><span :style="{width:pct(g.both,g.n)+'%'}"></span></div><span class="small faint">{{g.n-g.both?(g.n-g.both)+' missing':'all in'}}</span></td></tr></tbody></table>
      </div>
    </template>
    <!-- minimised: one slim line of progress -->
    <div class="jo-slim" v-else-if="dtr.total">
      <span><strong class="num">{{dtr.dtrDone}}/{{dtr.total}}</strong> DTR <i class="jo-mini"><b :style="{width:pct(dtr.dtrDone,dtr.total)+'%'}"></b></i></span>
      <span><strong class="num">{{dtr.arDone}}/{{dtr.total}}</strong> Acc. report <i class="jo-mini"><b :style="{width:pct(dtr.arDone,dtr.total)+'%'}"></b></i></span>
      <span><strong class="num">{{dtrStats.both}}</strong> complete · <strong class="num">{{dtr.total-dtrStats.both}}</strong> missing</span>
    </div>

    <!-- one sticky toolbar: what to show, search, office, sort; the rest under the ⋯ button -->
    <div class="jo-dtr-bar">
      <div class="jo-seg" role="group" aria-label="Show">
        <button v-for="c in DTR_SHOW" :key="c[0]" :class="{on:dtr.show===c[0]}" @click="dtr.show=c[0];dtr.limit=300" :title="c[1]">{{dtr.compact?c[2]:c[1]}} <span class="num">{{dtrStats[c[0]]}}</span></button>
      </div>
      <input type="search" class="jo-f-search" v-model="dtr.q" @input="dtr.limit=300" placeholder="Search name, order no., office…" aria-label="Search">
      <select v-model="dtr.office" @change="dtr.limit=300" aria-label="Office" class="jo-f-office"><option value="">All offices ({{dtrOfficeStats.length}})</option><option v-for="g in dtrOfficeStats" :key="g.key" :value="g.key">{{g.key}} ({{g.n-g.both}} missing of {{g.n}})</option></select>
      <select v-model="dtr.sort" aria-label="Sort"><option value="surname">Surname A–Z</option><option value="surname_desc">Surname Z–A</option><option value="office">Office, then surname</option><option value="number">Order number</option><option value="received">Recently received</option></select>
      <label class="jo-day" :class="{set:dtr.day}" title="Date received for the marks you make. Blank = today. Set an earlier date when encoding papers that came in before."><og-icon name="calendar" class="sm"></og-icon><input type="date" v-model="dtr.day" :max="today" aria-label="Date received"></label>
      <button class="btn icon sm" :class="{on:dtr.more}" @click="dtr.more=!dtr.more" title="More options" aria-label="More options" :aria-expanded="dtr.more"><og-icon name="menu" class="sm"></og-icon></button>
      <button class="btn sm ghost" v-if="dtr.q||dtr.office||dtr.og||dtr.show!=='all'" @click="Object.assign(dtr,{q:'',office:'',og:false,show:'all'})" title="Clear filters">Clear</button>
    </div>
    <div class="jo-more jo-dtr-more" v-if="dtr.more">
      <label class="check small"><input type="checkbox" v-model="dtr.group"> Group by office</label>
      <label class="field"><span>Office means</span><select v-model="dtr.by" @change="dtr.office=''"><option value="office">Report to</option><option value="fund">Charged to</option></select></label>
      <label class="check small"><input type="checkbox" v-model="dtr.og"> OG-charged only</label>
      <label class="check small"><input type="checkbox" v-model="dtr.offices" @change="dtr.offices&&dtr.compact&&setDtrCompact(false)"> Progress by office</label>
      <div class="btn-row" v-if="isStaff"><button class="btn sm" @click="openModal('dtrAdd',{period:dtr.period,personId:'',q:'',hits:[]})">Add a person</button>
        <button class="btn sm" @click="sweep" :disabled="busy" title="Adds anyone with a job order in force this month who is not on the list yet">Add everyone with an order</button></div>
    </div>
    <div class="bulk-bar jo-dtr-bulk" v-if="isStaff&&dtr.sel.length">
      <strong class="num">{{dtr.sel.length}} selected</strong>
      <button class="btn sm primary" :disabled="busy" @click="dtrBulk(['dtr'],true)">DTR received</button>
      <button class="btn sm primary" :disabled="busy" @click="dtrBulk(['ar'],true)">Acc. report received</button>
      <button class="btn sm primary" :disabled="busy" @click="dtrBulk(['dtr','ar'],true)">Both</button>
      <span class="small" v-if="dtr.day">dated {{shortDate(dtr.day)}}</span>
      <select class="jo-undo" @change="dtrUndo($event)" :disabled="busy" aria-label="Remove marks"><option value="">Remove marks…</option><option value="dtr">Remove DTR marks</option><option value="ar">Remove acc. report marks</option><option value="both">Remove both</option></select>
      <button class="btn sm ghost" @click="dtr.sel=[]">Clear</button>
    </div>
    <div class="db-count">{{dtr.busy&&!dtr.rows.length?'Loading…':dtrView.length+' of '+dtr.total+' personnel'}}<template v-if="dtrView.length>dtr.limit"> · showing {{dtr.limit}}</template><template v-if="isStaff&&!dtr.sel.length&&dtr.total"> · tick people, or a whole office, to mark them together</template></div>
    <div class="table-wrap"><table class="db jo-dtr">
      <thead><tr><th class="check-col" v-if="isStaff"><input type="checkbox" :checked="dtrAllSelected" @change="dtrToggleAll" aria-label="Select everyone listed"></th><th>Name</th><th>Order</th><th>Office</th><th>DTR</th><th>Acc. report</th><th>Note</th></tr></thead>
      <tbody v-for="g in dtrGroups" :key="g.key">
        <tr class="jo-group static" v-if="g.key!==null"><td class="check-col" v-if="isStaff"><input type="checkbox" :checked="g.rows.every(r=>dtr.sel.includes(r.Id))" @change="dtrToggleGroup(g)" :aria-label="'Select everyone in '+g.key"></td>
          <td :colspan="6"><strong>{{g.key}}</strong> <span class="small muted">· {{g.rows.length}} · DTR {{g.dtr}}/{{g.rows.length}} · AR {{g.ar}}/{{g.rows.length}}</span></td></tr>
        <tr v-for="c in g.rows" :key="c.Id" class="static" :class="{tracked:dtr.sel.includes(c.Id)}">
          <td class="check-col" v-if="isStaff"><input type="checkbox" :value="c.Id" v-model="dtr.sel" :aria-label="'Select '+c.FullName"></td>
          <td class="title-cell jc-name"><button class="link" @click="openPerson(c.PersonId)">{{c.FullName}}</button>
            <div class="small faint" v-if="c.Mobile||c.EarlierMissing||c.OrderStatus!=='signed'"><template v-if="c.Mobile">{{c.Mobile}}</template><span class="tag returned" v-if="c.EarlierMissing" title="Earlier months still missing a DTR or accomplishment report">{{c.EarlierMissing}} earlier month{{c.EarlierMissing===1?'':'s'}} missing</span><span class="tag" v-if="c.OrderStatus==='cancelled'">order cancelled</span><span class="tag" v-if="c.OrderStatus==='ended'">ended early</span></div></td>
          <td class="num nowrap jc-no">{{c.ControlNo||'—'}}<div class="small faint">{{c.Position}}</div></td>
          <td class="jc-office">{{c.OfficeCode}}<span class="small faint" v-if="c.Station"> · {{c.Station}}</span><div class="small faint" v-if="c.FundCode&&c.FundCode!==c.OfficeCode">charged to {{c.FundCode}}</div></td>
          <td class="jc-dtr"><button class="mark" :class="{on:c.DtrAt}" :disabled="!isStaff||busy" @click="mark(c,'dtr')" :title="c.DtrAt?'Received '+stamp(c.DtrAt)+' · '+c.DtrBy+' — tap to remove':'Tap when the DTR arrives'"><span class="step-dot" :class="c.DtrAt?'done':'todo'">{{c.DtrAt?'✓':''}}</span>{{c.DtrAt?shortStamp(c.DtrAt):'Not yet'}}</button></td>
          <td class="jc-ar"><button class="mark" :class="{on:c.ArAt}" :disabled="!isStaff||busy" @click="mark(c,'ar')" :title="c.ArAt?'Received '+stamp(c.ArAt)+' · '+c.ArBy+' — tap to remove':'Tap when the accomplishment report arrives'"><span class="step-dot" :class="c.ArAt?'done':'todo'">{{c.ArAt?'✓':''}}</span>{{c.ArAt?shortStamp(c.ArAt):'Not yet'}}</button></td>
          <td class="jc-note"><input class="jo-note" :value="c.Note" :readonly="!isStaff" @change="noteChange(c,$event.target.value)" placeholder="Note…" aria-label="Note"></td></tr></tbody></table></div>
    <div class="pager" v-if="dtrView.length>dtr.limit"><button class="btn sm" @click="dtr.limit+=300">Show {{Math.min(300,dtrView.length-dtr.limit)}} more</button><button class="btn sm ghost" @click="dtr.limit=dtrView.length">Show all {{dtrView.length}}</button></div>
    <p class="empty" v-if="!dtr.busy&&!dtrView.length">{{dtr.total?'No one matches the filters.':'No list for this month yet. '+(isStaff?'It opens by itself on the 1st, or open it now.':'')}} <button class="link" v-if="isStaff&&!dtr.total" @click="sweep">Open {{periodLabel(dtr.period)}}</button></p>
  </section>

  <!-- ======================================================== SETTINGS -->
  <section v-if="view==='jo-settings'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="edit"></og-icon></div><h1>Job Orders · Settings</h1><p>Signatory and letterhead, the Governor's PNPKI certificate, offices with their stations and funds, the spreadsheet import, and the monthly opener.</p></div></div>

    <div class="jo-settings-grid">
      <div class="card">
        <h2>Governor's PNPKI certificate</h2>
        <template v-if="settings.cert_info">
          <div class="props"><div class="prop"><span class="k">Certificate</span><span class="v"><strong>{{settings.cert_info.subject}}</strong><div class="small muted">{{settings.cert_info.org}}</div></span></div>
            <div class="prop"><span class="k">Issued by</span><span class="v">{{settings.cert_info.issuer}}</span></div>
            <div class="prop"><span class="k">Valid</span><span class="v num">{{longDate(settings.cert_info.validFrom)}} to <strong :class="{warn:certDaysLeft<60}">{{longDate(settings.cert_info.validTo)}}</strong><span class="small muted" v-if="certDaysLeft<60"> · {{certDaysLeft}} days left — renew soon</span></span></div>
            <div class="prop"><span class="k">Uploaded</span><span class="v small">{{settings.cert_info.uploadedAt}} by {{settings.cert_info.uploadedBy}}</span></div></div>
          <div class="btn-row"><button class="btn primary" v-if="isApprover||isAdmin" :disabled="busy||!counts.unsigned_pdf" @click="signPending">Sign {{counts.unsigned_pdf}} pending order{{counts.unsigned_pdf===1?'':'s'}}</button><button class="btn" v-if="isApprover||isAdmin" :disabled="busy" @click="signRepair" title="Re-signs earlier orders so they carry the visible PNPKI signature (and repairs any damaged signature). Same content.">Update signatures on earlier orders</button><button class="btn" v-if="isApprover||isAdmin" :disabled="busy" @click="signTest">Test the signature</button><button class="btn danger" v-if="isAdmin" :disabled="busy" @click="removeCert">Remove certificate</button></div>
          <div class="jo-sigtest" v-if="sigTest"><div class="small muted" v-if="sigTest.busy">Signing a sample order and checking it…</div>
            <div v-for="(c,i) in (sigTest.checks||[])" :key="i" class="jo-sigrow"><span class="jo-sigmark" :class="c[1]===true?'ok':c[1]===false?'bad':''">{{c[1]===true?'✓':c[1]===false?'✕':'•'}}</span><div><strong>{{c[0]}}</strong><div class="small">{{c[2]}}</div></div></div></div>
        </template>
        <template v-else>
          <p class="small muted">No certificate on file. Approved orders are numbered and generated; the digital signature stays pending until the certificate is uploaded, then <strong>Sign pending orders</strong> signs them all.</p>
          <div class="callout teal" v-if="counts.unsigned_pdf"><og-icon name="alert"></og-icon><div class="small">{{counts.unsigned_pdf}} signed order{{counts.unsigned_pdf===1?'':'s'}} waiting for the digital signature.</div></div>
        </template>
        <template v-if="isAdmin">
          <div class="form-grid" style="margin-top:12px">
            <label class="field"><span>Certificate file (.p12 / .pfx, or a PEM bundle)</span><input type="file" accept=".p12,.pfx,.pem,.crt,.key,application/x-pkcs12" @change="certFile=$event.target.files[0]||null"></label>
            <label class="field"><span>Certificate password</span><input type="password" v-model="certPass" autocomplete="off"></label>
          </div>
          <div class="btn-row"><button class="btn primary" :disabled="!certFile||busy" @click="uploadCert">{{settings.has_cert?'Replace certificate':'Upload certificate'}}</button></div>
          <p class="small muted">Stored encrypted with a key derived from connection.php; the password is never shown again. Approving an order signs it automatically — anyone with the Approver role can therefore produce a signed order, as the Office decided; each signing is logged with the certificate serial.</p>
        </template>
        <h3 style="margin-top:18px">Signature image</h3>
        <p class="small muted">The Governor's handwritten signature, shown beside "Digitally signed by" on every signed order. A photo or scan is fine (PNG or JPG): OG trims the margins, makes it small and puts it on white before uploading. {{settings.has_sign_image?'An image is on file.':'None uploaded yet.'}}</p>
        <div class="jo-sigpics" v-if="isAdmin&&(signCurrent||signPreview)">
          <figure v-if="signCurrent"><img :src="signCurrent" alt="Current signature"><figcaption class="small muted">On file</figcaption></figure>
          <figure v-if="signPreview"><img :src="signPreview" alt="New signature"><figcaption class="small muted">Will be uploaded{{signInfo?' · '+signInfo:''}}</figcaption></figure>
        </div>
        <div class="btn-row" v-if="isAdmin"><input type="file" accept="image/png,image/jpeg,image/webp,image/*" @change="pickSign">
          <button class="btn" :disabled="!signBlob||busy" @click="uploadSign">{{signPct!==null?'Uploading '+signPct+'%…':settings.has_sign_image?'Replace image':'Upload image'}}</button>
          <button class="btn ghost danger" v-if="settings.has_sign_image" :disabled="busy" @click="removeSign">Remove</button></div>
        <div class="error-text" v-if="signError">{{signError}}</div>
      </div>

      <div class="card">
        <h2>Signatory and letterhead</h2>
        <form @submit.prevent="saveSettings" class="form-grid">
          <label class="field"><span>Governor's name (as printed)</span><input v-model="settingsForm.governor_name" required></label>
          <label class="field"><span>Title</span><input v-model="settingsForm.governor_title" required></label>
          <label class="field"><span>Header line 1</span><input v-model="settingsForm.office_line1" required></label>
          <label class="field"><span>Header line 2</span><input v-model="settingsForm.office_line2" required></label>
          <label class="field span-2"><span>Footer line 1</span><input v-model="settingsForm.footer_line1" required></label>
          <label class="field span-2"><span>Footer line 2</span><input v-model="settingsForm.footer_line2" required></label>
          <label class="field"><span>Code of the Office of the Governor (for "OG-charged")</span><input v-model="settingsForm.og_office_code" required></label>
          <div class="field span-2"><span>Monthly opener for Task Scheduler</span>
            <div class="small muted" v-if="settings.cron_url"><code style="user-select:all">{{settings.cron_url}}</code><div>Run this address on the 1st of every month (the list also opens itself when anyone opens Job Orders in a new month).</div></div>
            <label class="check"><input type="checkbox" v-model="settingsForm.newCronKey"> {{settings.cron_url?'Generate a new key (the old address stops working)':'Generate the key for this address'}}</label></div>
          <div class="span-2 btn-row"><button class="btn primary" :disabled="busy||!isStaff">Save settings</button><span class="small danger-text" v-if="settingsError">{{settingsError}}</span></div>
        </form>
      </div>

      <div class="card span-2">
        <div class="section-head"><h2>Offices, stations and funds</h2><div class="btn-row"><button class="btn sm" v-if="isStaff" :disabled="busy" @click="syncOffices">Sync from MasterList</button><button class="btn sm" v-if="isStaff" @click="openModal('office',{id:0,code:'',name:'',active:true})">Add office</button></div></div>
        <p class="small muted">Official office names come from MasterList. Under each office keep the stations or units job orders report to (Provincial Guard, Sub Office, GHD…) and the specific funds (OG MOOE…). Both are editable lists; staff can still type something new on an order.</p>
        <div class="callout" :class="lookupOk('masterlist')?'teal':'warn'" v-if="jo.lookups"><og-icon :name="lookupOk('masterlist')?'check':'alert'"></og-icon><div class="small">
          <template v-if="lookupOk('masterlist')"><strong>MasterList is readable</strong> (through the {{jo.lookups.masterlist.via}}). “Sync from MasterList” loads the official office names.</template>
          <template v-else><strong>MasterList cannot be read yet.</strong> OG tried its own SQL login and Windows authentication (the way address_api.php connects). Ask IT to let this site's IIS application pool read <code>{{jo.lookups.masterlist.database}}.dbo.OfficeMainCat</code> — or run OG in the same application pool as DMTS. Meanwhile add offices by hand.<div class="faint" v-if="jo.lookups.masterlist.error" style="margin-top:4px">{{jo.lookups.masterlist.error}}</div></template>
          <div style="margin-top:4px" v-if="jo.lookups.psgc">Address lists (PSGC): {{lookupOk('psgc')?'readable through the '+jo.lookups.psgc.via:'not readable — addresses are typed as text'}}.</div></div></div>
        <div class="table-wrap"><table class="db">
          <thead><tr><th>Code</th><th>Office</th><th>Stations / units</th><th>Specific funds</th><th></th></tr></thead>
          <tbody><tr v-for="o in allOffices" :key="o.Id" class="static" :class="{muted:!o.IsActive}">
            <td class="nowrap"><strong>{{o.Code}}</strong></td><td>{{o.Name}}<div class="small faint" v-if="!o.IsActive">Hidden</div></td>
            <td><span class="chip" v-for="s in o.stations" :key="s.id">{{s.name}} <button v-if="isStaff" class="chip-x" @click="subDelete('station',s)" :aria-label="'Remove '+s.name">×</button></span> <button class="btn ghost sm" v-if="isStaff" @click="openModal('sub',{kind:'station',officeId:o.Id,officeName:o.Name,name:''})">+ station</button></td>
            <td><span class="chip" v-for="f in o.funds" :key="f.id">{{f.name}} <button v-if="isStaff" class="chip-x" @click="subDelete('fund',f)" :aria-label="'Remove '+f.name">×</button></span> <button class="btn ghost sm" v-if="isStaff" @click="openModal('sub',{kind:'fund',officeId:o.Id,officeName:o.Name,name:''})">+ fund</button></td>
            <td class="right nowrap"><button class="btn ghost sm" v-if="isStaff" @click="openModal('office',{id:o.Id,code:o.Code,name:o.Name,active:!!o.IsActive})">Edit</button></td></tr></tbody></table></div>
      </div>

      <div class="card span-2" v-if="isStaff">
        <h2>Import the JO Database spreadsheet</h2>
        <p class="small muted">Imports one year of the Excel database (sheets with CONTROL NUMBER · DATE ISSUED · WORK STARTED · UNTIL · NAME · OFFICE · FUND · REMARKS and the month columns). Imported orders are recorded as signed, without a PDF. Run it once per year, on an empty year.</p>
        <div class="form-grid">
          <label class="field"><span>Spreadsheet (.xlsx)</span><input type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" @change="importFile=$event.target.files[0]||null"></label>
          <label class="field"><span>Year of the spreadsheet</span><input type="number" v-model.number="importYear" min="2020" max="2100"></label>
        </div>
        <div class="btn-row"><button class="btn" :disabled="!importFile||busy" @click="importPreview">Check the file</button><button class="btn primary" v-if="importResult&&!importResult.created" :disabled="busy" @click="importCommit">Import {{importResult.rows}} job orders</button></div>
        <div class="callout" v-if="importResult" :class="importResult.created?'teal':''"><og-icon :name="importResult.created?'check':'table'"></og-icon><div class="small">
          <template v-if="importResult.created"><strong>Imported {{importResult.created}} job orders</strong>, {{importResult.persons}} persons, {{importResult.compliance}} DTR marks. The next control number is {{String(importResult.maxSeq+1).padStart(4,'0')}}-{{importResult.year}}.</template>
          <template v-else><strong>{{importResult.rows}} job orders</strong> ({{importResult.ogCharged}} OG-charged), highest number {{importResult.maxSeq}}, {{importResult.dtrMarks}} DTR marks. {{importResult.issueCount}} note{{importResult.issueCount===1?'':'s'}}.</template>
          <details v-if="importResult.issues&&importResult.issues.length" style="margin-top:6px"><summary>Notes ({{importResult.issueCount}})</summary><ul><li v-for="(i,n) in importResult.issues" :key="n">{{i}}</li></ul></details>
          <details v-if="importResult.unknownFunds&&Object.keys(importResult.unknownFunds).length" style="margin-top:6px"><summary>FUND values not matching an office code (kept as the fund text under OG)</summary><ul><li v-for="(n,k) in importResult.unknownFunds" :key="k">{{k}} × {{n}}</li></ul></details>
          <details v-if="importResult.stationsAsText&&Object.keys(importResult.stationsAsText).length" style="margin-top:6px"><summary>OFFICE values kept as station text under the fund office</summary><ul><li v-for="(n,k) in importResult.stationsAsText" :key="k">{{k}} × {{n}}</li></ul></details>
        </div></div>
      </div>
    </div>
  </section>

  <!-- ======================================================== ORDER PEEK -->
  <template v-if="peek.id">
  <div class="peek-scrim" @click="closePeek"></div>
  <aside class="peek" role="dialog" aria-modal="true" aria-label="Job order" @keydown.esc="closePeek">
    <div class="peek-top"><button class="btn icon ghost" @click="closePeek" aria-label="Close"><og-icon name="close"></og-icon></button><span class="crumb">Job Orders / {{O?O.Number:'…'}}</span><div style="flex:1"></div>
      <a v-if="O&&O.HasPdf" class="btn sm" :href="'joborders/file.php?kind=pdf&view=1&id='+O.Id" target="_blank" rel="noopener"><og-icon name="file" class="sm"></og-icon>Open PDF</a>
      <a v-if="O&&O.HasPdf" class="btn sm ghost" :href="'joborders/file.php?kind=pdf&id='+O.Id"><og-icon name="download" class="sm"></og-icon></a></div>
    <div class="peek-body">
      <div class="callout" v-if="peek.error"><og-icon name="alert"></og-icon><div>{{peek.error}}</div></div>
      <template v-if="O">
        <div class="peek-title"><span class="tag dot" :class="statusCls(O)">{{statusText(O)}}</span><span class="tag" v-if="O.Status==='signed'" :class="O.SignatureMode==='digital'?'teal':''">{{signModes[O.SignatureMode]||O.SignatureMode}}</span></div>
        <h2 class="peek-h">{{O.FullName}}</h2>
        <div class="muted">{{O.Position}} · {{O.ReportTo}}</div>
        <div class="post-actions" style="padding:12px 0 4px">
          <button class="btn pill" v-for="a in orderActions" :key="a.key" :class="a.cls" @click="a.run()" :disabled="busy"><og-icon :name="a.icon" class="sm"></og-icon>{{a.label}}</button></div>
        <div class="props">
          <div class="prop"><span class="k"><og-icon name="tag"></og-icon>Number</span><span class="v num"><strong>{{O.Number}}</strong><span class="small muted" v-if="!O.ControlNo"> · temporary until approved</span></span></div>
          <div class="prop"><span class="k"><og-icon name="calendar"></og-icon>Date of the order</span><span class="v">{{longDate(O.OrderDate)}}</span></div>
          <div class="prop"><span class="k"><og-icon name="clock"></og-icon>Period</span><span class="v">{{longDate(O.EffectiveFrom)}} to {{longDate(O.EffectiveTo)}}</span></div>
          <div class="prop"><span class="k"><og-icon name="pin"></og-icon>Report to</span><span class="v">{{O.ReportTo}}</span></div>
          <div class="prop"><span class="k"><og-icon name="coins"></og-icon>Charged to</span><span class="v">{{O.FundName}} <span class="small muted">({{O.FundCode}})</span></span></div>
          <div class="prop" v-if="O.previous"><span class="k"><og-icon name="repeat"></og-icon>Renewal of</span><span class="v"><button class="link num" @click="openPeek(O.previous.Id)">{{O.previous.ControlNo}}</button> <span class="small muted">{{shortDate(O.previous.EffectiveFrom)}} – {{shortDate(O.previous.EffectiveTo)}}</span></span></div>
          <div class="prop" v-if="O.renewedBy"><span class="k"><og-icon name="repeat"></og-icon>Renewed by</span><span class="v"><button class="link num" @click="openPeek(O.renewedBy.Id)">{{O.renewedBy.ControlNo||O.renewedBy.TempNo}}</button> <span class="small muted">{{statuses[O.renewedBy.Status]}}</span></span></div>
          <div class="prop"><span class="k"><og-icon name="user"></og-icon>Drafted by</span><span class="v">{{O.CreatedByName}} <span class="small muted">· {{stamp(O.CreatedAt)}}</span></span></div>
          <div class="prop" v-if="O.ApprovedAt"><span class="k"><og-icon name="check"></og-icon>Approved</span><span class="v">{{O.ApprovedByName}} <span class="small muted">· {{stamp(O.ApprovedAt)}}</span></span></div>
          <div class="prop" v-if="O.SignedAt"><span class="k"><og-icon name="shield"></og-icon>Signed</span><span class="v">{{stamp(O.SignedAt)}}<span class="small muted" v-if="O.SignCertSerial"> · certificate {{O.SignCertSerial}}</span></span></div>
          <div class="prop" v-if="O.EndedAt"><span class="k"><og-icon name="ban"></og-icon>{{O.Status==='cancelled'?'Cancelled':'Ended'}}</span><span class="v">{{O.EndedByName}} <span class="small muted">· {{stamp(O.EndedAt)}}</span></span></div>
        </div>
        <div class="peek-tabs"><button :class="{on:peek.tab==='person'}" @click="peek.tab='person'">Person</button><button :class="{on:peek.tab==='remarks'}" @click="peek.tab='remarks'" v-if="canWork">Confidential remarks</button><button :class="{on:peek.tab==='history'}" @click="peek.tab='history'">History</button></div>
        <div v-if="peek.tab==='person'">
          <div class="props"><div class="prop"><span class="k">Name</span><span class="v"><button class="link" @click="openPerson(O.PersonId)">{{O.person.FullName}}</button><span class="small muted" v-if="O.person.IsOgCharged"> · OG-charged</span></span></div>
            <div class="prop"><span class="k">Mobile</span><span class="v num">{{O.person.Mobile||'—'}}</span></div>
            <div class="prop"><span class="k">Address</span><span class="v">{{O.person.AddressText||'—'}}</span></div>
            <div class="prop"><span class="k">Bank</span><span class="v num">{{O.person.HasBank?O.person.BankName+' •••• '+O.person.BankLast4:'—'}}</span></div></div>
          <button class="btn sm" @click="openPerson(O.PersonId)">Open profile</button>
        </div>
        <div v-if="peek.tab==='remarks'&&canWork">
          <p class="small muted">Visible to JO staff, approvers and Super Admins only. Reasons for early ending, non-renewal or cancellation go here.</p>
          <textarea v-model="remarksDraft" rows="5" style="width:100%" :readonly="!isStaff&&!isApprover"></textarea>
          <div class="btn-row"><button class="btn sm primary" :disabled="busy||remarksDraft===(O.Remarks||'')" @click="saveRemarks">Save remarks</button></div>
        </div>
        <div v-if="peek.tab==='history'">
          <div class="feed-row" v-for="h in O.history" :key="h.Id"><span class="avatar">{{ini(h.ActorName)}}</span><div class="grow"><div><strong>{{h.ActorName}}</strong> <span class="muted">{{h.Summary}}</span></div><div class="small faint">{{stamp(h.CreatedAt)}}</div></div></div>
          <p class="empty left" v-if="!O.history.length">No history yet.</p>
        </div>
      </template>
    </div>
  </aside>
  </template>

  <!-- ======================================================== PERSON PEEK -->
  <template v-if="person.id">
  <div class="peek-scrim" @click="closePerson"></div>
  <aside class="peek" role="dialog" aria-modal="true" aria-label="Person" @keydown.esc="closePerson">
    <div class="peek-top"><button class="btn icon ghost" @click="closePerson" aria-label="Close"><og-icon name="close"></og-icon></button><span class="crumb">Job Orders / Personnel</span><div style="flex:1"></div><button class="btn sm" v-if="isStaff&&P" @click="openPersonForm(P)"><og-icon name="edit" class="sm"></og-icon>Edit profile</button></div>
    <div class="peek-body">
      <div class="callout" v-if="person.error"><og-icon name="alert"></og-icon><div>{{person.error}}</div></div>
      <template v-if="P">
        <div class="jo-person-head"><img v-if="P.HasPhoto" :src="'joborders/file.php?kind=photo&id='+P.Id+'&v='+P.Version" alt="" class="jo-photo"><span v-else class="avatar lg">{{ini(P.FullName)}}</span>
          <div><h2 class="peek-h">{{P.FullName}}</h2><div class="muted">{{P.Sex||''}}<template v-if="P.BirthDate"> · born {{longDate(P.BirthDate)}}</template><span class="tag teal" v-if="P.IsOgCharged" style="margin-left:8px">OG-charged</span></div></div></div>
        <div class="post-actions" style="padding:10px 0 4px" v-if="isStaff"><button class="btn pill primary" @click="openOrderForm(null,P)"><og-icon name="plus" class="sm"></og-icon>New job order</button></div>
        <div class="props">
          <div class="prop"><span class="k"><og-icon name="mail"></og-icon>Contact</span><span class="v">{{P.Mobile||'—'}}<template v-if="P.Email"> · {{P.Email}}</template></span></div>
          <div class="prop"><span class="k"><og-icon name="pin"></og-icon>Address</span><span class="v">{{[P.StreetAddress,P.AddressText].filter(Boolean).join(', ')||'—'}}</span></div>
          <div class="prop"><span class="k"><og-icon name="coins"></og-icon>{{P.BankName||'Bank'}} account</span><span class="v num"><template v-if="P.HasBank">{{revealed[P.Id]||('•••• •••• '+P.BankLast4)}} <button class="btn sm ghost" v-if="canSeeBank&&!revealed[P.Id]" :disabled="busy" @click="reveal(P.Id)">Reveal</button><span class="small muted" v-if="revealed[P.Id]"> · this view was recorded</span></template><template v-else>—</template></span></div>
          <div class="prop"><span class="k"><og-icon name="shield"></og-icon>Government IDs</span><span class="v small num">TIN {{P.Tin||'—'}} · PhilHealth {{P.PhilHealth||'—'}} · Pag-IBIG {{P.PagIbig||'—'}} · SSS {{P.Sss||'—'}}</span></div>
          <div class="prop"><span class="k"><og-icon name="alert"></og-icon>Emergency</span><span class="v">{{P.EmergencyName||'—'}}<template v-if="P.EmergencyContact"> · {{P.EmergencyContact}}</template></span></div>
          <div class="prop"><span class="k"><og-icon name="paperclip"></og-icon>ID scan</span><span class="v"><a v-if="P.HasIdScan" class="link" :href="'joborders/file.php?kind=idscan&id='+P.Id+'&v='+P.Version" target="_blank" rel="noopener">{{P.IdScanName||'Open'}}</a><span v-else>—</span></span></div>
          <div class="prop" v-if="P.Notes"><span class="k"><og-icon name="note"></og-icon>Notes</span><span class="v">{{P.Notes}}</span></div>
        </div>
        <div class="btn-row" v-if="isStaff"><label class="btn sm">Photo <input type="file" accept="image/*" hidden @change="personFile(P.Id,'photo',$event)"></label><label class="btn sm">ID scan <input type="file" accept="image/*,application/pdf" hidden @change="personFile(P.Id,'idscan',$event)"></label></div>
        <div class="peek-tabs"><button :class="{on:person.tab==='orders'}" @click="person.tab='orders'">Job orders ({{P.orders.length}})</button><button :class="{on:person.tab==='dtr'}" @click="person.tab='dtr'">DTR &amp; AR</button><button :class="{on:person.tab==='history'}" @click="person.tab='history'">History</button></div>
        <div v-if="person.tab==='orders'">
          <div class="feed-row" v-for="o in P.orders" :key="o.Id"><span class="track-code num" style="min-width:110px">{{o.Number}}</span><div class="grow"><div>{{o.Position}} · {{o.OfficeCode}}<span class="muted" v-if="o.Station"> · {{o.Station}}</span></div><div class="small faint num">{{shortDate(o.EffectiveFrom)}} – {{shortDate(o.EffectiveTo)}} · {{o.FundCode}}</div></div><span class="tag dot" :class="statusCls(o)">{{statusText(o)}}</span><button class="btn ghost sm" @click="openPeek(o.Id)">Open</button></div>
          <p class="empty left" v-if="!P.orders.length">No job orders yet.</p>
        </div>
        <div v-if="person.tab==='dtr'">
          <table class="db"><thead><tr><th>Month</th><th>DTR</th><th>Accomplishment report</th><th>Note</th></tr></thead>
            <tbody><tr v-for="c in P.compliance" :key="c.Period" class="static"><td>{{periodLabel(c.Period)}}</td><td :class="c.DtrAt?'':'muted'">{{c.DtrAt?stamp(c.DtrAt)+' · '+c.DtrBy:'—'}}</td><td :class="c.ArAt?'':'muted'">{{c.ArAt?stamp(c.ArAt)+' · '+c.ArBy:'—'}}</td><td class="small">{{c.Note}}</td></tr></tbody></table>
          <p class="empty left" v-if="!P.compliance.length">No months recorded.</p>
        </div>
        <div v-if="person.tab==='history'">
          <div class="feed-row" v-for="h in P.history" :key="h.Id"><span class="avatar">{{ini(h.ActorName)}}</span><div class="grow"><div><strong>{{h.ActorName}}</strong> <span class="muted">{{h.Summary}}</span></div><div class="small faint">{{stamp(h.CreatedAt)}}</div></div></div>
        </div>
      </template>
    </div>
  </aside>
  </template>

  <!-- ======================================================== MODALS -->
  <div v-if="modal" class="modal-backdrop" @mousedown.self="closeModal" @keydown.esc.prevent.stop="closeModal">
    <div class="modal" :class="{mid:modal==='order'||modal==='person'||modal==='approve'}" role="dialog" aria-modal="true">
      <div class="modal-head"><div><h2>{{modalTitle}}</h2><div class="sub" v-if="modal==='order'&&form.id&&form.personName">{{form.personName}}</div><div class="sub" v-else-if="modal==='order'&&form.persons&&form.persons.length>1">{{form.persons.length}} people · one job order each, same details</div></div><button class="btn icon ghost" @click="closeModal" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <form class="modal-body" @submit.prevent="submitModal">
        <div class="callout warn" v-if="modalError"><og-icon name="alert"></og-icon><div>{{modalError}}</div></div>

        <!-- order draft -->
        <template v-if="modal==='order'">
          <label class="check" v-if="!form.id&&String(modalError).startsWith('Already has')"><input type="checkbox" v-model="form.allowOverlap"> Create anyway (the dates overlap on purpose)</label>
          <div class="form-grid">
            <!-- editing a draft: one person · new: several people, one job order each -->
            <div class="field span-2" v-if="form.id"><span>Person</span>
              <div class="jo-pick" v-if="!form.personId"><input v-model="form.personQ" @input="personSearchSoon" placeholder="Type a name… (last name first works too)" autofocus>
                <div class="jo-hits" v-if="form.personHits.length"><button type="button" v-for="h in form.personHits" :key="h.Id" @click="pickPerson(h)"><strong>{{h.FullName}}</strong><span class="small muted"> · {{h.LastPosition||'no order yet'}}<template v-if="h.LastOffice"> · {{h.LastOffice}}</template></span></button></div></div>
              <div class="jo-picked" v-else><span class="avatar">{{ini(form.personName)}}</span><strong>{{form.personName}}</strong><button type="button" class="btn ghost sm" @click="form.personId='';form.personName=''">Change</button></div></div>
            <div class="field span-2" v-else><span>Names <span class="hint">add one or more — each gets its own job order with the details below</span></span>
              <div class="jo-names" v-if="form.persons.length">
                <span class="jo-name" v-for="(p,i) in form.persons" :key="p.key" :class="{fresh:!p.id}"><strong>{{p.name}}</strong><small v-if="!p.id">new · complete the profile later</small><button type="button" class="chip-x" @click="form.persons.splice(i,1)" :aria-label="'Remove '+p.name">×</button></span>
              </div>
              <div class="jo-pick"><input v-model="form.personQ" @input="personSearchSoon" @keydown.enter.prevent="addTypedName" :placeholder="form.persons.length?'Add another name…':'Type a name… (last name first works too)'" autofocus>
                <div class="jo-hits" v-if="form.personHits.length"><button type="button" v-for="h in form.personHits" :key="h.Id" @click="pickPerson(h)" :disabled="form.persons.some(p=>p.id===h.Id)"><strong>{{h.FullName}}</strong><span class="small muted"> · {{form.persons.some(p=>p.id===h.Id)?'already added':(h.LastPosition||'no order yet')}}<template v-if="h.LastOffice&&!form.persons.some(p=>p.id===h.Id)"> · {{h.LastOffice}}</template></span></button>
                  <button type="button" v-if="form.personQ.trim().length>=3" @click="addTypedName"><strong>Add “{{form.personQ.trim()}}” as a new person</strong><span class="small muted"> · basic profile now, complete it later in Personnel</span></button></div>
                <div class="small muted" v-else-if="form.personQ.trim().length>=3&&!form.searching">No one by that name yet. <button type="button" class="link" @click="addTypedName">Add “{{form.personQ.trim()}}” as a new person</button> · <button type="button" class="link" @click="newPersonFromOrder">or fill in the full profile now</button></div></div>
            </div>
            <div class="field"><span>Position <span class="hint" v-if="!form.id&&form.persons.length>1">same for everyone</span></span>
              <div class="pills" style="margin:2px 0 6px"><button type="button" class="pill-btn" v-for="p in ['Support Staff','Laborer']" :key="p" :class="{on:form.position===p}" @click="form.position=p">{{p}}</button></div>
              <input v-model="form.position" list="jo-positions" required placeholder="Or type another position…" aria-label="Position"><datalist id="jo-positions"><option v-for="p in positions" :key="p" :value="p"></option></datalist></div>
            <!-- typed by hand; suggestions come from the office list. The typed text is what prints. -->
            <label class="field"><span>Charged to (fund office)</span><input v-model="form.fundOfficeText" list="jo-office-names" required maxlength="200" placeholder="Type the office…">
              <span class="hint" :class="{'jo-unlinked':!fundMatch}">{{fundMatch?'Linked to '+fundMatch.Code+' — '+fundMatch.Name:(form.fundOfficeText.trim()?'Not linked to an office — prints as typed':'')}}</span></label>
            <label class="field"><span>Report to (office)</span><input v-model="form.officeText" list="jo-office-names" required maxlength="200" placeholder="Type the office…">
              <span class="hint" :class="{'jo-unlinked':!officeMatch}">{{officeMatch?'Linked to '+officeMatch.Code+' — '+officeMatch.Name:(form.officeText.trim()?'Not linked to an office — prints as typed':'')}}</span></label>
            <datalist id="jo-office-names"><option v-for="o in offices" :key="o.Id" :value="o.Name">{{o.Code}}</option></datalist>
            <label class="field"><span>Station / unit <span class="hint">optional</span></span><input v-model="form.station" list="jo-st" placeholder="Sub Office, Provincial Guard, GHD…"><datalist id="jo-st"><option v-for="s in stationsOf(officeMatch&&officeMatch.Id)" :key="s.id" :value="s.name"></option></datalist></label>
            <label class="field span-2"><span>Specific fund <span class="hint">optional — blank prints the fund office as typed</span></span><input v-model="form.fundName" list="jo-fd" :placeholder="fundOfficeName"><datalist id="jo-fd"><option v-for="f in fundsOf(fundMatch&&fundMatch.Id)" :key="f.id" :value="f.name"></option></datalist></label>
            <div class="field span-2"><span>Period</span><div class="pills" style="margin:4px 0 6px"><button type="button" class="pill-btn" v-for="q in quickPeriods" :key="q.label" :class="{on:form.effectiveFrom===q.from&&form.effectiveTo===q.to}" @click="setPeriod(q)">{{q.label}}</button></div>
              <div class="form-grid"><label class="field"><span>From</span><input type="date" v-model="form.effectiveFrom" required @change="syncOrderDate"></label><label class="field"><span>To</span><input type="date" v-model="form.effectiveTo" required></label></div></div>
            <label class="field"><span>Date of the order <span class="hint">printed on the order</span></span><input type="date" v-model="form.orderDate" required></label>
            <label class="field span-2"><span>Confidential remarks <span class="hint">optional, staff and approvers only</span></span><textarea v-model="form.remarks" rows="2"></textarea></label>
          </div>
          <div class="jo-preview"><div class="rail-kicker">Preview</div><p>In the exigency and to the best interest of public service, you are hereby hired as <strong>{{form.position||'…'}}</strong> on a Job Order status and is directed to report to the <strong>{{previewReportTo}}</strong> effective <strong>{{longDate(form.effectiveFrom)}}</strong> to <strong>{{longDate(form.effectiveTo)}}</strong>, charged to the <strong>{{form.fundName||fundOfficeName||'…'}}</strong> funds.</p></div>
        </template>

        <!-- approve batch -->
        <template v-if="modal==='approve'">
          <p class="small muted">Each order gets the next control number in the order listed, its PDF is generated{{settings.has_cert?' and signed with the Governor\\'s PNPKI certificate':' (digital signature pending until a certificate is uploaded)'}}. Change a date here if the order should carry a different date.</p>
          <div class="table-wrap"><table class="db"><thead><tr><th>Name</th><th>Position · report to</th><th>Period</th><th>Date of the order</th></tr></thead>
            <tbody><tr v-for="r in form.rows" :key="r.Id" class="static"><td class="title-cell">{{r.FullName}}<span class="sub">{{r.TempNo}}</span></td><td class="small">{{r.Position}} · {{r.OfficeCode}}<template v-if="r.Station"> · {{r.Station}}</template></td><td class="small num nowrap">{{shortDate(r.EffectiveFrom)}} – {{shortDate(r.EffectiveTo)}}</td><td><input type="date" v-model="form.dates[r.Id]" required></td></tr></tbody></table></div>
          <div class="callout teal" v-if="form.progress"><og-icon name="clock"></og-icon><div>{{form.progress}} Please keep this window open.</div></div>
          <label class="check"><input type="checkbox" v-model="form.sameDate" @change="applySameDate"> Use one date for all: <input type="date" v-model="form.allDate" @change="applySameDate" :disabled="!form.sameDate" style="width:auto;margin-left:6px"></label>
        </template>

        <!-- return / cancel / end -->
        <template v-if="modal==='return'"><label class="field"><span>Note to the staff <span class="hint">optional</span></span><textarea v-model="form.note" rows="3" autofocus></textarea></label></template>
        <template v-if="modal==='cancel'||modal==='end'">
          <p class="small muted">{{modal==='cancel'?'The order keeps its control number and is marked cancelled.':'The order ends before its period is over.'}} The reason stays in the confidential remarks.</p>
          <label class="field" v-if="modal==='end'"><span>Last day of service</span><input type="date" v-model="form.endDate" required></label>
          <label class="field"><span>Reason <span class="hint">confidential</span></span><textarea v-model="form.note" rows="3" required autofocus></textarea></label>
        </template>

        <!-- person profile -->
        <template v-if="modal==='person'">
          <div class="form-grid">
            <label class="field span-2"><span>Full name <span class="hint">as it should print on orders</span></span><input v-model="form.fullName" required autofocus @blur="splitName"></label>
            <label class="field"><span>Last name</span><input v-model="form.lastName"></label><label class="field"><span>First name</span><input v-model="form.firstName"></label>
            <label class="field"><span>Middle name</span><input v-model="form.middleName"></label><label class="field"><span>Suffix</span><input v-model="form.extName" placeholder="Jr., III"></label>
            <label class="field"><span>Sex</span><select v-model="form.sex"><option value="">—</option><option>Male</option><option>Female</option></select></label>
            <label class="field"><span>Birth date</span><input type="date" v-model="form.birthDate"></label>
            <label class="field"><span>Mobile</span><input v-model="form.mobile" inputmode="tel"></label><label class="field"><span>Email</span><input v-model="form.email" type="email"></label>
            <label class="check span-2"><input type="checkbox" v-model="form.isOgCharged"> <span><strong>OG-charged</strong> — keeps the full profile (address, IDs, Landbank account). Everyone with a job order is on the monthly DTR / accomplishment report list.</span></label>
            <div class="field span-2"><span>Address</span>
              <div class="form-grid" v-if="psgcOn">
                <select v-model="form.regionCode" @change="psgcLoad('provinces',form.regionCode);form.provCode='';form.cityMunCode='';form.brgyCode=''"><option value="">Region…</option><option v-for="r in psgc.regions" :key="r.code" :value="r.code">{{r.name}}</option></select>
                <select v-model="form.provCode" @change="psgcLoad('cities',form.provCode);form.cityMunCode='';form.brgyCode=''" :disabled="!form.regionCode"><option value="">Province…</option><option v-for="r in psgc.provinces" :key="r.code" :value="r.code">{{r.name}}</option></select>
                <select v-model="form.cityMunCode" @change="psgcLoad('barangays',form.cityMunCode);form.brgyCode=''" :disabled="!form.provCode"><option value="">City / municipality…</option><option v-for="r in psgc.cities" :key="r.code" :value="r.code">{{r.name}}</option></select>
                <select v-model="form.brgyCode" :disabled="!form.cityMunCode"><option value="">Barangay…</option><option v-for="r in psgc.barangays" :key="r.code" :value="r.code">{{r.name}}</option></select>
              </div>
              <input v-model="form.streetAddress" placeholder="House no., street, purok / sitio" style="margin-top:6px">
              <input v-model="form.addressText" placeholder="Barangay, municipality, province (typed)" style="margin-top:6px" v-if="!psgcOn"></div>
            <label class="field"><span>TIN</span><input v-model="form.tin" inputmode="numeric"></label><label class="field"><span>PhilHealth</span><input v-model="form.philHealth" inputmode="numeric"></label>
            <label class="field"><span>Pag-IBIG</span><input v-model="form.pagIbig" inputmode="numeric"></label><label class="field"><span>SSS</span><input v-model="form.sss" inputmode="numeric"></label>
            <label class="field"><span>Bank</span><input v-model="form.bankName" placeholder="Landbank"></label>
            <label class="field"><span>Account number <span class="hint">{{form.hasBank?'on file (ending '+form.bankLast4+') — type to replace':'digits only'}}</span></span><input v-model="form.bankAccount" inputmode="numeric" autocomplete="off" :placeholder="form.hasBank?'•••• •••• '+form.bankLast4:''"></label>
            <label class="check span-2" v-if="form.hasBank"><input type="checkbox" v-model="form.clearBank"> Remove the stored account number</label>
            <label class="field"><span>Emergency contact — name</span><input v-model="form.emergencyName"></label><label class="field"><span>Emergency contact — number</span><input v-model="form.emergencyContact"></label>
            <label class="field span-2"><span>Notes</span><textarea v-model="form.notes" rows="2"></textarea></label>
          </div>
        </template>

        <!-- office / station / fund -->
        <template v-if="modal==='office'"><div class="form-grid"><label class="field"><span>Code</span><input v-model="form.code" required autofocus placeholder="OG"></label><label class="field"><span>Office name</span><input v-model="form.name" required placeholder="Office of the Governor"></label><label class="check span-2"><input type="checkbox" v-model="form.active"> Shown in lists</label></div></template>
        <template v-if="modal==='sub'"><p class="small muted">Under <strong>{{form.officeName}}</strong>.</p><label class="field"><span>{{form.kind==='fund'?'Fund name (as printed, e.g. “OG MOOE”)':'Station or unit (e.g. “Sub Office”, “Provincial Guard”)'}}</span><input v-model="form.name" required autofocus></label></template>

        <!-- add to the month's list -->
        <template v-if="modal==='dtrAdd'"><p class="small muted">Add someone to the {{periodLabel(form.period)}} list (for example a person whose order was recorded late).</p>
          <div class="jo-pick" v-if="!form.personId"><input v-model="form.q" @input="dtrAddSearch" placeholder="Type a name…" autofocus><div class="jo-hits" v-if="form.hits.length"><button type="button" v-for="h in form.hits" :key="h.Id" @click="form.personId=h.Id;form.personName=h.FullName"><strong>{{h.FullName}}</strong></button></div></div>
          <div class="jo-picked" v-else><strong>{{form.personName}}</strong><button type="button" class="btn ghost sm" @click="form.personId=''">Change</button></div></template>

        <div class="modal-foot" style="margin:6px -20px -16px"><div class="left"><button type="button" class="btn danger ghost sm" v-if="modal==='order'&&form.id&&isStaff" :disabled="busy" @click="deleteDraft">Delete draft</button></div>
          <button type="button" class="btn" @click="closeModal" :disabled="busy">Cancel</button>
          <button class="btn primary" :class="{danger:modal==='cancel'}" :disabled="busy||(modal==='order'&&(form.id?!form.personId:!(form.persons.length||form.personQ.trim().length>=3)))||(modal==='dtrAdd'&&!form.personId)">{{modalSubmit}}</button></div>
      </form>
    </div>
  </div>
</div>`;

const component = {
  props: {view:String, jo:Object, csrf:String},
  emits: ['toast', 'fail', 'counts', 'go'],
  template: TEMPLATE,
  data: () => ({ sigTest:null, signBlob:null, signPreview:'', signInfo:'', signCurrent:'', signError:'', signPct:null,
    busy:false,
    TABS, LETTERS, DTR_SHOW,
    list:{tab:'all', ...LIST_BLANK, sort:'', more:false, rows:[], total:0, page:1, pageSize:50, busy:false}, listSerial:0, searchTimer:null, selected:[],
    approval:{rows:[], busy:false, q:'', surname:'', office:'', sort:'sent', from:''},
    persons:{q:'', filter:'active', rows:[], total:0, page:1, pageSize:50, busy:false}, personsTimer:null,
    dtr:{period:'', rows:[], total:0, dtrDone:0, arDone:0, months:[], q:'', office:'', show:'all', og:false, sort:'surname', group:true, by:'office', day:'', sel:[], offices:false, limit:300, busy:false, more:false, compact:(() => { try { return localStorage.getItem('og-jo-dtr-compact') !== '0'; } catch { return true; } })()}, dtrTimer:null,
    peek:{id:null, data:null, tab:'person', busy:false, error:''}, remarksDraft:'',
    person:{id:null, data:null, tab:'orders', busy:false, error:''}, revealed:{},
    modal:'', modalError:'', personTimer:null,
    settingsForm:{}, settingsError:'', certFile:null, certPass:'', signFile:null, importFile:null, importYear:new Date().getFullYear(), importResult:null,
    psgc:{regions:[], provinces:[], cities:[], barangays:[]},
  }),
  computed: {
    roles(){ return this.jo.roles || []; },
    isStaff(){ return ['staff','admin'].some(r => this.roles.includes(r)); },
    isApprover(){ return ['approver','admin'].some(r => this.roles.includes(r)); },
    isAdmin(){ return this.roles.includes('admin'); },
    canWork(){ return this.isStaff || this.isApprover; },
    canSeeBank(){ return this.isStaff || this.isApprover; },
    settings(){ return this.jo.settings || {}; },
    counts(){ return this.jo.counts || {}; },
    offices(){ return (this.jo.offices || []).filter(o => +o.IsActive); },
    allOffices(){ return this.jo.offices || []; },
    positions(){ return this.jo.positions || []; },
    statuses(){ return this.jo.statuses || {}; },
    signModes(){ return this.jo.signModes || {}; },
    years(){ return this.jo.years || []; },
    today(){ return this.jo.today || ''; },
    psgcOn(){ return !!this.jo.psgc; },
    form(){ return this.modalForm; },
    O(){ return this.peek.data; },
    P(){ return this.person.data; },
    listParams(){ const l = this.list; const p = {tab:l.tab, sort:l.sort, og:l.og ? '1' : ''}; Object.keys(LIST_BLANK).forEach(k => { if (k !== 'og' && l[k] !== '' && l[k] !== null) p[k] = l[k]; }); if (!l.from && !l.to) delete p.dateField; return p; },
    filterCount(){ const l = this.list; return Object.keys(LIST_BLANK).filter(k => k !== 'dateField' && (k === 'og' ? l.og : l[k] !== '')).length - ((l.from && l.to) ? 1 : 0); },
    extraFilterCount(){ const l = this.list; return ['fund','position','year','status','sign','createdBy','letter'].filter(k => l[k] !== '').length + (l.og ? 1 : 0) + ((l.from || l.to) ? 1 : 0); },
    dateFields(){
      const all = {period:'In force during', order:'Date of the order', start:'Start date', end:'End date', approved:'Approved on', sent:'Sent for approval on', created:'Drafted on'};
      const keys = {all:['period','order','approved','sent','created'], drafts:['period','order','created'], approval:['period','order','sent','created'], approved:['approved','order','period','start','end'], active:['period','order','start','end','approved'], ending:['end','period','order'], ended:['end','period','order','approved'], unsigned:['approved','order','period']}[this.list.tab] || ['period'];
      return keys.map(k => [k, all[k]]);
    },
    dateQuick(){ const t = this.today || new Date().toISOString().slice(0, 10), y = t.slice(0, 4), m = t.slice(0, 7); const q = Math.floor((+t.slice(5, 7) - 1) / 3);
      const qs = ['01-01','04-01','07-01','10-01'], qe = ['03-31','06-30','09-30','12-31']; const last = new Date(+y, +t.slice(5, 7), 0).getDate();
      return [['Today', t, t], ['This month', m+'-01', m+'-'+pad(last)], ['This quarter', y+'-'+qs[q], y+'-'+qe[q]], ['This year', y+'-01-01', y+'-12-31'], ['Any date', '', '']]; },
    defaultSort(){ return {approval:'submitted', ending:'ending', approved:'approved'}[this.list.tab] || 'number'; },
    sortOptions(){ const t = this.list.tab; const o = [['number','Number, newest first'],['number_asc','Number, oldest first'],['surname','Surname A–Z'],['surname_desc','Surname Z–A'],['office','Office (report to)'],['fund','Charged to'],['position','Position'],['date','Date of the order'],['start','Start date'],['ending','Ending soonest']];
      if (t === 'approved' || t === 'all' || t === 'active') o.push(['approved','Recently approved']); if (t === 'approval' || t === 'drafts') o.push(['submitted','Sent for approval']); return o.filter(x => x[0] !== this.defaultSort); },
    printableSelected(){ return this.list.rows.filter(r => this.selected.includes(r.Id) && r.ControlNo && (r.Status === 'signed' || r.Status === 'ended') && !r.IsImported); },
    approvalOffices(){ const m = {}; this.approval.rows.forEach(r => { const k = r.OfficeName || r.OfficeCode || '(no office)'; m[k] = (m[k] || 0) + 1; }); return Object.entries(m).sort((a, b) => a[0].localeCompare(b[0])); },
    approvalView(){
      const a = this.approval, q = a.q.trim().toUpperCase(), sn = a.surname.trim().toUpperCase();
      let rows = this.approval.rows.filter(r => (!a.office || (r.OfficeName || r.OfficeCode || '(no office)') === a.office) && (!a.from || r.EffectiveFrom >= a.from)
        && (!sn || String(r.LastName || '').toUpperCase().startsWith(sn) || String(r.FullName).toUpperCase().includes(' '+sn))
        && (!q || [r.FullName, r.TempNo, r.Position, r.OfficeName, r.Station, r.FundName, r.FundOffice, r.CreatedByName].join(' ').toUpperCase().includes(q)));
      const name = r => (r.LastName || '')+' '+r.FullName;
      if (a.sort === 'surname') rows = [...rows].sort((x, y) => name(x).localeCompare(name(y)));
      if (a.sort === 'office') rows = [...rows].sort((x, y) => String(x.OfficeName).localeCompare(String(y.OfficeName)) || name(x).localeCompare(name(y)));
      if (a.sort === 'start') rows = [...rows].sort((x, y) => String(x.EffectiveFrom).localeCompare(String(y.EffectiveFrom)) || name(x).localeCompare(name(y)));
      return rows;
    },
    // ---- DTR & AR (the whole month is loaded once; filtering, sorting and grouping happen here — app/joborders.php jo_compliance_filter does the same for print and export)
    dtrStats(){ const r = this.dtr.rows.filter(c => !this.dtr.og || c.IsOgCharged); const d = c => !!c.DtrAt, a = c => !!c.ArAt;
      return {all:r.length, missing:r.filter(c => !d(c) || !a(c)).length, missing_dtr:r.filter(c => !d(c)).length, missing_ar:r.filter(c => !a(c)).length, complete:r.filter(c => d(c) && a(c)).length, both:this.dtr.rows.filter(c => d(c) && a(c)).length}; },
    dtrOfficeStats(){ const m = {}; this.dtr.rows.forEach(c => { if (this.dtr.og && !c.IsOgCharged) return; const k = this.dtrGroupKey(c); const g = m[k] || (m[k] = {key:k, n:0, dtr:0, ar:0, both:0}); g.n++; if (c.DtrAt) g.dtr++; if (c.ArAt) g.ar++; if (c.DtrAt && c.ArAt) g.both++; });
      return Object.values(m).sort((a, b) => a.key.localeCompare(b.key)); },
    dtrView(){
      const d = this.dtr, q = d.q.trim().toUpperCase();
      let rows = d.rows.filter(c => {
        if (d.office && this.dtrGroupKey(c) !== d.office) return false;
        if (d.og && !c.IsOgCharged) return false;
        const a = !!c.DtrAt, b = !!c.ArAt;
        if (d.show === 'missing_dtr' && a) return false; if (d.show === 'missing_ar' && b) return false;
        if (d.show === 'missing' && a && b) return false; if (d.show === 'complete' && !(a && b)) return false;
        return !q || [c.FullName, c.ControlNo, c.OfficeName, c.OfficeCode, c.Station, c.Position, c.FundOffice, c.Note].join(' ').toUpperCase().includes(q);
      });
      const name = c => (c.LastName+' '+c.FullName).toUpperCase(), grp = d.group || d.sort === 'office';
      const cmp = {surname:(a, b) => name(a).localeCompare(name(b)), surname_desc:(a, b) => name(b).localeCompare(name(a)), office:(a, b) => name(a).localeCompare(name(b)),
        number:(a, b) => String(a.ControlNo || '').localeCompare(String(b.ControlNo || '')) || name(a).localeCompare(name(b)),
        received:(a, b) => String([b.DtrAt, b.ArAt].sort().pop() || '').localeCompare(String([a.DtrAt, a.ArAt].sort().pop() || '')) || name(a).localeCompare(name(b))}[d.sort] || ((a, b) => name(a).localeCompare(name(b)));
      return [...rows].sort((a, b) => (grp ? this.dtrGroupKey(a).toUpperCase().localeCompare(this.dtrGroupKey(b).toUpperCase()) : 0) || cmp(a, b));
    },
    dtrGroups(){
      const rows = this.dtrView.slice(0, this.dtr.limit);
      if (!this.dtr.group) return [{key:null, rows}];
      const out = []; let cur = null;
      rows.forEach(c => { const k = this.dtrGroupKey(c); if (!cur || cur.key !== k) { cur = {key:k, rows:[], dtr:0, ar:0}; out.push(cur); } cur.rows.push(c); if (c.DtrAt) cur.dtr++; if (c.ArAt) cur.ar++; });
      return out;
    },
    dtrAllSelected(){ return this.dtrView.length > 0 && this.dtrView.every(c => this.dtr.sel.includes(c.Id)); },
    selectedRows(){ const src = this.view === 'jo-approval' ? this.approval.rows : this.list.rows; return src.filter(r => this.selected.includes(r.Id)); },
    allSelected(){ return this.list.rows.length > 0 && this.list.rows.every(r => this.selected.includes(r.Id)); },
    allApprovalSelected(){ return this.approvalView.length > 0 && this.approvalView.every(r => this.selected.includes(r.Id)); },
    dtrMonths(){ const m = [...(this.dtr.months || [])]; const cur = this.counts.period || this.today.slice(0, 7); if (cur && !m.includes(cur)) m.unshift(cur); if (this.dtr.period && !m.includes(this.dtr.period)) m.push(this.dtr.period); return m; },
    certDaysLeft(){ const c = this.settings.cert_info; if (!c) return 9999; return Math.floor((new Date(c.validTo) - new Date()) / 86400000); },
    fundOfficeName(){ return (this.form.fundOfficeText || '').trim(); },
    previewReportTo(){ return ((this.form.officeText || '').trim() || '…')+(this.form.station ? ' - '+this.form.station : ''); },
    officeMatch(){ return this.matchOffice(this.form.officeText); },
    fundMatch(){ return this.matchOffice(this.form.fundOfficeText); },
    quickPeriods(){
      const y = (this.form.effectiveFrom || this.today || '2026').slice(0, 4), yn = +y;
      return [{label:'Q1', from:`${y}-01-01`, to:`${y}-03-31`}, {label:'Q2', from:`${y}-04-01`, to:`${y}-06-30`}, {label:'Q3', from:`${y}-07-01`, to:`${y}-09-30`}, {label:'Q4', from:`${y}-10-01`, to:`${y}-12-31`},
        {label:'1st half', from:`${y}-01-01`, to:`${y}-06-30`}, {label:'2nd half', from:`${y}-07-01`, to:`${y}-12-31`}, {label:'Whole year', from:`${y}-01-01`, to:`${y}-12-31`}, {label:`Q1 ${yn+1}`, from:`${yn+1}-01-01`, to:`${yn+1}-03-31`}];
    },
    orderActions(){
      const O = this.O; if (!O || !this.canWork) return [];
      const a = [];
      if (O.Status === 'draft' && this.isStaff) { a.push({key:'edit', label:'Edit', icon:'edit', cls:'', run:() => this.openOrderForm(O)}); a.push({key:'submit', label:'Send for approval', icon:'send', cls:'primary', run:() => this.submitOrders([O.Id])}); }
      if (O.Status === 'for_approval') { if (this.isApprover) a.push({key:'approve', label:'Approve', icon:'check', cls:'primary', run:() => this.openApproveModal([O])}); if (this.isStaff) a.push({key:'edit', label:'Edit', icon:'edit', cls:'', run:() => this.openOrderForm(O)}); if (this.isApprover) a.push({key:'return', label:'Return to draft', icon:'repeat', cls:'', run:() => this.openModal('return', {id:O.Id, note:''})}); }
      if (O.Status === 'signed') {
        if (this.isStaff) a.push({key:'renew', label:'Draft renewal', icon:'repeat', cls:'primary', run:() => this.renew(O.Id)});
        if (O.SignatureMode === 'pending' && this.settings.has_cert && (this.isApprover || this.isAdmin)) a.push({key:'sign', label:'Sign now', icon:'shield', cls:'', run:() => this.regen(O.Id)});
        if (!O.HasPdf && !O.IsImported) a.push({key:'pdf', label:'Generate PDF', icon:'file', cls:'', run:() => this.regen(O.Id)});
        a.push({key:'end', label:'End early', icon:'clock', cls:'', run:() => this.openModal('end', {id:O.Id, note:'', endDate:this.today})});
        a.push({key:'cancel', label:'Cancel order', icon:'ban', cls:'danger', run:() => this.openModal('cancel', {id:O.Id, note:''})});
      }
      return a;
    },
    modalTitle(){ return {order:this.form.id ? 'Edit job order' : 'New job order', approve:'Approve '+(this.form.rows || []).length+' job order'+((this.form.rows || []).length === 1 ? '' : 's'), return:'Return to draft', cancel:'Cancel this order', end:'End the order early', person:this.form.id ? 'Edit profile' : 'New person', office:this.form.id ? 'Edit office' : 'Add office', sub:this.form.kind === 'fund' ? 'Add a fund' : 'Add a station', dtrAdd:'Add to the month'}[this.modal] || ''; },
    modalSubmit(){ return {order:this.form.id ? 'Save' : ((this.form.persons || []).length > 1 ? 'Create '+this.form.persons.length+' drafts' : 'Save draft'), approve:'Approve'+(this.settings.has_cert ? ' and sign' : ''), return:'Return', cancel:'Cancel the order', end:'End the order', person:'Save profile', office:'Save', sub:'Add', dtrAdd:'Add'}[this.modal] || 'Save'; },
  },
  watch: {
    view:{ immediate:true, handler(v, old){ this.selected = []; if (v === 'jo-approved') { this.list.tab = 'approved'; this.loadList(1); } if (v === 'jo-orders') { if (old === 'jo-approved') this.list.tab = 'all'; this.loadList(1); } if (v === 'jo-approval') this.loadApproval(); if (v === 'jo-persons') this.loadPersons(1); if (v === 'jo-dtr') { if (!this.dtr.period) this.dtr.period = this.counts.period || this.today.slice(0, 7); this.loadDtr(); } if (v === 'jo-settings') { this.settingsForm = {...this.settings, newCronKey:false}; this.loadSignCurrent(); } } },
    'jo.settings': { handler(s){ if (this.view === 'jo-settings') this.settingsForm = {...s, newCronKey:false}; } },
    'peek.data'(d){ this.remarksDraft = d ? (d.Remarks || '') : ''; },
  },
  methods: {
    longDate, shortDate, shortStamp, stamp, periodLabel, ini,
    setDtrCompact(v){ this.dtr.compact = v; try { localStorage.setItem('og-jo-dtr-compact', v ? '1' : '0'); } catch {} },
    pct(a, b){ return b ? Math.round(a * 100 / b) : 0; },
    lookupOk(k){ return !!(this.jo.lookups && this.jo.lookups[k] && this.jo.lookups[k].ok); },
    statusCls(r){ return STATUS_CLS[r.Status] || ''; },
    statusText(r){ if (r.Status === 'signed') return r.Active ? 'Active' : 'Ended'; return this.statuses[r.Status] || r.Status; },
    stationsOf(id){ const o = this.offices.find(o => +o.Id === +id); return o ? o.stations : []; },
    fundsOf(id){ const o = this.offices.find(o => +o.Id === +id); return o ? o.funds : []; },
    tabCount(t){ const c = this.counts; return {drafts:c.drafts, approval:c.for_approval, ending:c.ending_soon, unsigned:c.unsigned_pdf}[t] || 0; },
    sortLabel(k){ return ({number:'Number, newest first', submitted:'Sent for approval', ending:'Ending soonest', approved:'Recently approved'})[k] || k; },
    dtrGroupKey(c){ const v = this.dtr.by === 'fund' ? (c.FundOffice || c.FundCode) : (c.OfficeName || c.OfficeCode); return String(v || '').trim() || '(no office)'; },
    /** Opens a print copy or a download in a new tab with a POST (the list of ticked orders can be long). */
    postTo(url, fields, newTab){
      const f = document.createElement('form'); f.method = 'post'; f.action = url; if (newTab) f.target = '_blank'; f.style.display = 'none';
      Object.entries({...fields, csrf:this.csrf}).forEach(([k, v]) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = Array.isArray(v) ? v.join(',') : String(v); f.appendChild(i); });
      document.body.appendChild(f); f.submit(); f.remove();
    },
    printSelected(){ const ids = this.printableSelected.map(r => r.Id); if (!ids.length) return; this.postTo('joborders/print.php', {kind:'orders', ids, sort:this.list.sort || this.defaultSort, tab:this.list.tab}, true); },
    printAll(){ if (this.list.total > 500) return; window.open('joborders/print.php?'+new URLSearchParams({kind:'orders', ...this.listParams}), '_blank', 'noopener'); },
    exportList(selectedOnly){
      if (selectedOnly) return this.postTo('joborders/export.php', {kind:'orders', ids:this.selected, sort:this.list.sort || this.defaultSort, tab:'all'}, false);
      window.location.href = 'joborders/export.php?'+new URLSearchParams({kind:'orders', ...this.listParams});
    },
    clearFilters(){ Object.assign(this.list, LIST_BLANK); this.loadList(1); },
    setDateRange(q){ this.list.from = q[1]; this.list.to = q[2]; this.loadList(1); },
    async call(action, {method='GET', params={}, body=null, raw=null, quiet=false} = {}){
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      const url = API+'?'+new URLSearchParams(method === 'GET' || raw ? {action, ...params} : {});
      if (raw) { opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
      else if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), raw ? 180000 : 60000); opts.signal = ctl.signal;
      try {
        const res = await fetch(url, opts);
        if (!(res.headers.get('Content-Type') || '').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP '+res.status+'). Reload OG and try again.'); e.status = res.status; throw e; }
        const json = await res.json();
        if (!res.ok || !json.success) { const e = Error(json.error || json.message || 'Request failed.'); e.status = res.status; throw e; }
        if (json.message && !quiet) this.$emit('toast', json.message);
        if (method === 'POST' && !raw) window.OGPush?.flush();
        if (json.data && json.data.counts) { this.$emit('counts', json.data.counts); }
        return json.data;
      } catch (e) { if (e.name === 'AbortError') throw Error('The server took too long. Try again.'); throw e; } finally { clearTimeout(timer); }
    },
    fail(e){ this.$emit('fail', e); },
    // ---------------- orders
    setTab(t){ this.list.tab = t; this.selected = []; if (this.list.sort && !this.sortOptions.some(o => o[0] === this.list.sort)) this.list.sort = ''; if (!this.dateFields.some(d => d[0] === this.list.dateField)) this.list.dateField = this.dateFields[0][0]; this.loadList(1); },
    searchSoon(){ clearTimeout(this.searchTimer); this.searchTimer = setTimeout(() => this.loadList(1), 250); },
    async loadList(page){
      const serial = ++this.listSerial; this.list.busy = true;
      try { const d = await this.call('list', {params:{...this.listParams, page, pageSize:this.list.pageSize}}); if (serial !== this.listSerial) return; Object.assign(this.list, {rows:d.rows, total:d.total, page:d.page}); }
      catch (e) { if (serial === this.listSerial) this.fail(e); } finally { if (serial === this.listSerial) this.list.busy = false; }
    },
    async loadApproval(){ this.approval.busy = true; try { const d = await this.call('list', {params:{tab:'approval', pageSize:500}}); this.approval.rows = d.rows; } catch (e) { this.fail(e); } finally { this.approval.busy = false; } },
    toggleAll(){ const ids = this.list.rows.map(r => r.Id); this.selected = this.allSelected ? this.selected.filter(id => !ids.includes(id)) : [...new Set([...this.selected, ...ids])]; },
    toggleAllApproval(){ this.selected = this.allApprovalSelected ? [] : this.approvalView.map(r => r.Id); },
    refreshLists(){ if (this.view === 'jo-orders' || this.view === 'jo-approved') this.loadList(this.list.page); if (this.view === 'jo-approval') this.loadApproval(); if (this.peek.id) this.openPeek(this.peek.id, true); if (this.person.id) this.openPerson(this.person.id, true); },
    async openPeek(id, quiet){
      if (!quiet) { this.peek = {id, data:null, tab:'person', busy:true, error:''}; document.body.style.overflow = 'hidden'; }
      try { this.peek.data = await this.call('detail', {params:{id}}); } catch (e) { this.peek.error = e.message; } finally { this.peek.busy = false; }
    },
    closePeek(){ this.peek = {id:null, data:null, tab:'person', busy:false, error:''}; if (!this.modal && !this.person.id) document.body.style.overflow = ''; },
    async submitOrders(ids){ if (this.busy) return; this.busy = true; try { await this.call('order_submit', {method:'POST', body:{ids}}); this.selected = []; this.refreshLists(); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    submitSelected(){ this.submitOrders(this.selected); },
    async renew(id){ if (this.busy) return; this.busy = true; try { const d = await this.call('order_renew', {method:'POST', body:{id}}); this.closePeek(); this.openOrderForm(d); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async regen(id){ if (this.busy) return; this.busy = true; try { await this.call('order_pdf', {method:'POST', body:{id}}); this.refreshLists(); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async saveRemarks(){ if (this.busy || !this.O) return; this.busy = true; try { this.peek.data = await this.call('order_remarks', {method:'POST', body:{id:this.O.Id, remarks:this.remarksDraft}}); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    openApproveModal(rows){ if (!rows.length) return; const dates = {}; rows.forEach(r => dates[r.Id] = r.OrderDate); this.openModal('approve', {rows, dates, sameDate:false, allDate:rows[0].OrderDate}); },
    applySameDate(){ if (this.form.sameDate && this.form.allDate) this.form.rows.forEach(r => this.form.dates[r.Id] = this.form.allDate); },
    // ---------------- order form
    openOrderForm(o, person){
      const f = o ? {id:o.Id, personId:o.PersonId, personName:o.FullName, persons:[], position:o.Position, officeText:o.OfficeName || '', station:o.Station, fundOfficeText:o.FundOffice || '', fundName:o.FundName === o.FundOffice ? '' : o.FundName, effectiveFrom:o.EffectiveFrom, effectiveTo:o.EffectiveTo, orderDate:o.OrderDate, remarks:o.Remarks || '', renewalOfId:o.RenewalOfId || ''}
        : {id:0, personId:'', personName:'', persons:person ? [{key:'p'+person.Id, id:person.Id, name:person.FullName}] : [], position:'', officeText:'', station:'', fundOfficeText:'', fundName:'', effectiveFrom:'', effectiveTo:'', orderDate:'', remarks:'', renewalOfId:''};
      if (!o) { const q = this.quickPeriodsFor(this.today); f.effectiveFrom = q.from; f.effectiveTo = q.to; f.orderDate = q.from; const og = this.offices.find(x => x.Code === (this.settings.og_office_code || 'OG')); if (og) { f.officeText = og.Name; f.fundOfficeText = og.Name; } }
      Object.assign(f, {personQ:'', personHits:[], searching:false, allowOverlap:false});
      this.openModal('order', f);
    },
    quickPeriodsFor(day){ const y = day.slice(0, 4), m = +day.slice(5, 7); const q = Math.floor((m - 1) / 3); const starts = ['01-01','04-01','07-01','10-01'], ends = ['03-31','06-30','09-30','12-31']; return {from:`${y}-${starts[q]}`, to:`${y}-${ends[q]}`}; },
    setPeriod(q){ this.form.effectiveFrom = q.from; this.form.effectiveTo = q.to; this.syncOrderDate(); },
    syncOrderDate(){ if (!this.form.id || !this.form.orderDate) this.form.orderDate = this.form.effectiveFrom; },
    personSearchSoon(){ clearTimeout(this.personTimer); const q = this.form.personQ.trim(); if (q.length < 2) { this.form.personHits = []; return; } this.form.searching = true; this.personTimer = setTimeout(async () => { try { const d = await this.call('persons', {params:{q, pageSize:10}}); if (this.modal === 'order') this.form.personHits = d.rows; } catch {} finally { if (this.modal === 'order') this.form.searching = false; } }, 250); },
    pickPerson(h){
      if (!this.form.position && h.LastPosition) this.form.position = h.LastPosition;
      if (this.form.id) { this.form.personId = h.Id; this.form.personName = h.FullName; this.form.personHits = []; return; }
      if (!this.form.persons.some(p => p.id === h.Id)) this.form.persons.push({key:'p'+h.Id, id:h.Id, name:h.FullName});
      this.form.personQ = ''; this.form.personHits = [];
    },
    /** A name not yet in Personnel: added to the batch; a basic profile is created when the drafts are saved. */
    addTypedName(){
      const name = this.form.personQ.trim().replace(/\s+/g, ' ');
      if (name.length < 3) return;
      const hit = this.form.personHits.find(h => h.FullName.toUpperCase() === name.toUpperCase());
      if (hit) return this.pickPerson(hit);
      if (!this.form.persons.some(p => !p.id && p.name.toUpperCase() === name.toUpperCase())) this.form.persons.push({key:'n'+Date.now()+Math.random(), id:0, name:name.toUpperCase()});
      this.form.personQ = ''; this.form.personHits = [];
    },
    /** Same rule as jo_match_office() in PHP: same name or code, or text starting with the code ("OG MOOE" → OG). */
    matchOffice(text){
      const t = String(text || '').trim().replace(/\s+/g, ' ').toUpperCase(); if (!t) return null;
      const list = this.offices;
      const exact = list.find(o => String(o.Name).trim().toUpperCase() === t || String(o.Code).trim().toUpperCase() === t); if (exact) return exact;
      const esc = c => c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      return [...list].sort((a, b) => String(b.Code).length - String(a.Code).length).find(o => { const c = String(o.Code || '').trim().toUpperCase(); return c && new RegExp('^'+esc(c)+'([\\s\\-–—:,(]|$)').test(t); }) || null;
    },
    newPersonFromOrder(){ const name = this.form.personQ.trim(); const keep = {...this.form}; this.pendingOrder = keep; this.openPersonForm(null, name); },
    deleteDraft(){ if (!confirm('Delete this draft? This cannot be undone.')) return; this.busy = true; this.call('order_delete', {method:'POST', body:{id:this.form.id}}).then(() => { this.modal = ''; this.form = {}; this.closePeek(); this.refreshLists(); }).catch(e => this.modalError = e.message).finally(() => this.busy = false); },
    // ---------------- persons
    setPersonFilter(f){ this.persons.filter = f; this.loadPersons(1); },
    personsSoon(){ clearTimeout(this.personsTimer); this.personsTimer = setTimeout(() => this.loadPersons(1), 250); },
    async loadPersons(page){ this.persons.busy = true; try { const d = await this.call('persons', {params:{q:this.persons.q, og:this.persons.filter === 'og' ? '1' : '', active:this.persons.filter === 'active' ? '1' : '', missing:this.persons.filter === 'bank' ? 'bank' : '', page, pageSize:this.persons.pageSize}}); Object.assign(this.persons, {rows:d.rows, total:d.total, page:d.page}); } catch (e) { this.fail(e); } finally { this.persons.busy = false; } },
    async openPerson(id, quiet){ if (!quiet) { this.person = {id, data:null, tab:'orders', busy:true, error:''}; document.body.style.overflow = 'hidden'; } try { this.person.data = await this.call('person', {params:{id}}); } catch (e) { this.person.error = e.message; } finally { this.person.busy = false; } },
    closePerson(){ this.person = {id:null, data:null, tab:'orders', busy:false, error:''}; if (!this.modal && !this.peek.id) document.body.style.overflow = ''; },
    openPersonForm(p, nameHint){
      const f = p ? {id:p.Id, fullName:p.FullName, lastName:p.LastName, firstName:p.FirstName, middleName:p.MiddleName, extName:p.ExtName, sex:p.Sex, birthDate:p.BirthDate, mobile:p.Mobile, email:p.Email, regionCode:p.RegionCode, provCode:p.ProvCode, cityMunCode:p.CityMunCode, brgyCode:p.BrgyCode, streetAddress:p.StreetAddress, addressText:p.AddressText,
          tin:p.Tin, philHealth:p.PhilHealth, pagIbig:p.PagIbig, sss:p.Sss, bankName:p.BankName, bankAccount:'', hasBank:p.HasBank, bankLast4:p.BankLast4, clearBank:false, emergencyName:p.EmergencyName, emergencyContact:p.EmergencyContact, isOgCharged:!!p.IsOgCharged, notes:p.Notes}
        : {id:0, fullName:nameHint || '', lastName:'', firstName:'', middleName:'', extName:'', sex:'', birthDate:'', mobile:'', email:'', regionCode:'', provCode:'', cityMunCode:'', brgyCode:'', streetAddress:'', addressText:'', tin:'', philHealth:'', pagIbig:'', sss:'', bankName:'Landbank', bankAccount:'', hasBank:false, bankLast4:'', clearBank:false, emergencyName:'', emergencyContact:'', isOgCharged:true, notes:''};
      this.openModal('person', f);
      if (this.psgcOn) { this.psgcLoad('regions', ''); if (f.regionCode) this.psgcLoad('provinces', f.regionCode); if (f.provCode) this.psgcLoad('cities', f.provCode); if (f.cityMunCode) this.psgcLoad('barangays', f.cityMunCode); }
      if (nameHint) this.$nextTick(() => this.splitName());
    },
    splitName(){ const f = this.form; if (!f.fullName || f.lastName) return; const t = f.fullName.trim().replace(/\s+/g, ' ').split(' '); if (t.length < 2) return; let ext = ''; if (/^(JR\.?|SR\.?|II|III|IV)$/i.test(t[t.length - 1])) ext = t.pop(); const last = t.pop(); let mid = ''; if (t.length > 1 && /^[A-Za-zÑñ]\.?$/.test(t[t.length - 1])) mid = t.pop(); Object.assign(f, {lastName:last, firstName:t.join(' '), middleName:mid, extName:ext}); },
    async psgcLoad(what, code){ try { const d = await this.call('psgc', {params:{what, code}}); this.psgc[what] = d; if (what === 'barangays' && this.modal === 'person') this.updateAddressText(); } catch {} },
    updateAddressText(){ const f = this.form; const n = (list, code) => (list.find(x => x.code === code) || {}).name || ''; const parts = [n(this.psgc.barangays, f.brgyCode), n(this.psgc.cities, f.cityMunCode), n(this.psgc.provinces, f.provCode)].filter(Boolean); if (parts.length) f.addressText = parts.join(', '); },
    async reveal(id){ this.busy = true; try { const d = await this.call('bank_reveal', {method:'POST', body:{id}}); this.revealed = {...this.revealed, [id]:d.account || '(empty)'}; } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async personFile(id, kind, ev){ const file = ev.target.files[0]; ev.target.value = ''; if (!file) return; this.busy = true; try { this.person.data = await this.call('person_file', {method:'POST', params:{id, kind, name:file.name}, raw:file}); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    // ---------------- DTR & AR
    async loadDtr(){ this.dtr.busy = true; try { const d = await this.call('compliance', {params:{period:this.dtr.period}}); Object.assign(this.dtr, {rows:d.rows, total:d.total, dtrDone:d.dtr, arDone:d.ar, months:d.months}); const ids = new Set(d.rows.map(r => r.Id)); this.dtr.sel = this.dtr.sel.filter(id => ids.has(id)); } catch (e) { this.fail(e); } finally { this.dtr.busy = false; } },
    dtrRecount(){ this.dtr.dtrDone = this.dtr.rows.filter(r => r.DtrAt).length; this.dtr.arDone = this.dtr.rows.filter(r => r.ArAt).length; },
    async mark(c, doc){ if (this.busy) return; this.busy = true; const on = doc === 'dtr' ? !c.DtrAt : !c.ArAt; try { const d = await this.call('compliance_mark', {method:'POST', body:{id:c.Id, doc, on, day:this.dtr.day || ''}, quiet:true}); Object.assign(c, d); this.dtrRecount(); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async noteChange(c, note){ try { const d = await this.call('compliance_mark', {method:'POST', body:{id:c.Id, doc:'note', on:false, note}, quiet:true}); Object.assign(c, d); } catch (e) { this.fail(e); } },
    async dtrBulk(docs, on){
      if (this.busy || !this.dtr.sel.length) return;
      if (!on && !confirm('Remove the '+(docs.length > 1 ? 'DTR and accomplishment report' : docs[0] === 'dtr' ? 'DTR' : 'accomplishment report')+' marks of '+this.dtr.sel.length+' people?')) return;
      this.busy = true;
      try { await this.call('compliance_bulk', {method:'POST', body:{ids:this.dtr.sel, docs, on, day:this.dtr.day || ''}}); this.dtr.sel = []; await this.loadDtr(); } catch (e) { this.fail(e); } finally { this.busy = false; }
    },
    dtrUndo(ev){ const v = ev.target.value; ev.target.value = ''; if (v) this.dtrBulk(v === 'both' ? ['dtr','ar'] : [v], false); },
    dtrToggleAll(){ const ids = this.dtrView.map(c => c.Id); this.dtr.sel = this.dtrAllSelected ? this.dtr.sel.filter(id => !ids.includes(id)) : [...new Set([...this.dtr.sel, ...ids])]; },
    dtrToggleGroup(g){ const ids = g.rows.map(c => c.Id); const all = ids.every(id => this.dtr.sel.includes(id)); this.dtr.sel = all ? this.dtr.sel.filter(id => !ids.includes(id)) : [...new Set([...this.dtr.sel, ...ids])]; },
    dtrParams(){ const d = this.dtr; return {period:d.period, q:d.q, office:d.office, show:d.show, og:d.og ? '1' : '', sort:d.sort, group:(d.group || d.sort === 'office') ? '1' : '', by:d.by}; },
    dtrPrint(){ window.open('joborders/print.php?'+new URLSearchParams({kind:'dtr', ...this.dtrParams()}), '_blank', 'noopener'); },
    dtrExport(){ window.location.href = 'joborders/export.php?'+new URLSearchParams({kind:'dtr', ...this.dtrParams()}); },
    async sweep(){ if (this.busy) return; this.busy = true; try { await this.call('sweep', {method:'POST', body:{period:this.dtr.period}}); this.loadDtr(); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    dtrAddSearch(){ clearTimeout(this.personTimer); const q = this.form.q.trim(); if (q.length < 2) { this.form.hits = []; return; } this.personTimer = setTimeout(async () => { try { const d = await this.call('persons', {params:{q, pageSize:10}}); if (this.modal === 'dtrAdd') this.form.hits = d.rows; } catch {} }, 250); },
    // ---------------- settings
    async saveSettings(){ if (this.busy) return; this.busy = true; this.settingsError = ''; try { const s = await this.call('settings_save', {method:'POST', body:{settings:this.settingsForm, newCronKey:!!this.settingsForm.newCronKey}}); this.jo.settings = s; this.settingsForm = {...s, newCronKey:false}; } catch (e) { this.settingsError = e.message; } finally { this.busy = false; } },
    async uploadCert(){ if (!this.certFile || this.busy) return; this.busy = true; try { const s = await this.call('cert_upload', {method:'POST', params:{password:this.certPass}, raw:this.certFile}); this.jo.settings = s; this.certFile = null; this.certPass = ''; } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async removeCert(){ if (!confirm('Remove the Governor\'s certificate from the workspace? New approvals will be left with the signature pending.')) return; this.busy = true; try { this.jo.settings = await this.call('cert_remove', {method:'POST', body:{}}); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    /** Prepares the signature picture in the browser: scale to at most 900 px wide, put on white, trim the empty margins. */
    async pickSign(ev){
      const file = ev.target.files[0]; this.signError = ''; this.signBlob = null; this.signPreview = ''; this.signInfo = '';
      if (!file) return;
      try {
        const url = URL.createObjectURL(file);
        const img = await new Promise((ok, bad) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => bad(Error('This file is not a picture the browser can open. Use PNG or JPG.')); i.src = url; });
        URL.revokeObjectURL(url);
        const scale = Math.min(1, 900 / img.naturalWidth), w = Math.max(1, Math.round(img.naturalWidth * scale)), h = Math.max(1, Math.round(img.naturalHeight * scale));
        const c = document.createElement('canvas'); c.width = w; c.height = h; const g = c.getContext('2d');
        g.fillStyle = '#fff'; g.fillRect(0, 0, w, h); g.drawImage(img, 0, 0, w, h);
        // paper → pure white (photos and scans are rarely white), so only the ink prints
        const data = g.getImageData(0, 0, w, h), px = data.data;
        for (let k = 0; k < px.length; k += 4) if (px[k] > 200 && px[k+1] > 200 && px[k+2] > 200) { px[k] = px[k+1] = px[k+2] = 255; }
        g.putImageData(data, 0, 0);
        let x0 = w, y0 = h, x1 = -1, y1 = -1;
        for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { const k = (y * w + x) * 4; if (px[k] < 200 || px[k+1] < 200 || px[k+2] < 200) { if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y; } }
        if (x1 < 0) throw Error('The picture looks blank. Use a picture with the signature in dark ink.');
        const pad = 8; x0 = Math.max(0, x0 - pad); y0 = Math.max(0, y0 - pad); x1 = Math.min(w - 1, x1 + pad); y1 = Math.min(h - 1, y1 + pad);
        const t = document.createElement('canvas'); t.width = x1 - x0 + 1; t.height = y1 - y0 + 1;
        t.getContext('2d').drawImage(c, x0, y0, t.width, t.height, 0, 0, t.width, t.height);
        this.signBlob = await new Promise(ok => t.toBlob(ok, 'image/png'));
        this.signPreview = t.toDataURL('image/png'); this.signInfo = t.width+'×'+t.height+' px, '+Math.max(1, Math.round(this.signBlob.size / 1024))+' KB';
      } catch (e) { this.signError = e.message; }
    },
    async loadSignCurrent(){ if (!this.isAdmin || !this.settings.has_sign_image) { this.signCurrent = ''; return; } try { this.signCurrent = (await this.call('sign_image_preview')).src || ''; } catch { this.signCurrent = ''; } },
    async removeSign(){ if (this.busy || !confirm('Remove the signature picture? Orders signed from now on show only the "Digitally signed by" text.')) return; this.busy = true;
      try { this.jo.settings = await this.call('sign_image_remove', {method:'POST', body:{}}); this.signCurrent = ''; } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async uploadSign(){
      if (!this.signBlob || this.busy) return; this.busy = true; this.signError = ''; this.signPct = 0;
      // small parts: this server refuses large request bodies
      const PART = 24 * 1024, total = Math.max(1, Math.ceil(this.signBlob.size / PART)), uploadId = (crypto.randomUUID ? crypto.randomUUID() : ([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16)));
      try {
        let last = null;
        for (let i = 0; i < total; i++) { last = await this.call('sign_image', {method:'POST', raw:this.signBlob.slice(i * PART, (i + 1) * PART), params:{uploadId, index:i, total}, quiet:i < total - 1}); this.signPct = Math.round((i + 1) * 100 / total); }
        this.jo.settings = last; this.signBlob = null; this.signPreview = ''; this.signInfo = ''; this.loadSignCurrent(); if (this.$el && this.$el.querySelector) { const f = this.$el.querySelector('input[accept^="image/png,image/jpeg"]'); if (f) f.value = ''; }
      } catch (e) { this.signError = e.message; } finally { this.busy = false; this.signPct = null; }
    },
    async signTest(){ if (this.busy) return; this.busy = true; this.sigTest = {busy:true, checks:[]}; try { this.sigTest = {busy:false, ...(await this.call('sign_test', {params:{}}))}; } catch (e) { this.sigTest = null; this.fail(e); } finally { this.busy = false; } },
    async signRepair(){ if (this.busy) return; this.busy = true; try { await this.call('sign_repair', {method:'POST', body:{}}); this.refreshLists(); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async signPending(){ if (this.busy) return; this.busy = true; try { await this.call('sign_pending', {method:'POST', body:{}}); this.refreshLists(); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async syncOffices(){ if (this.busy) return; this.busy = true; try { const d = await this.call('offices_sync', {method:'POST', body:{}}); this.jo.offices = d.offices; } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async subDelete(kind, item){ if (!confirm('Remove “'+item.name+'” from the list? Existing orders keep their text.')) return; this.busy = true; try { this.jo.offices = await this.call(kind+'_delete', {method:'POST', body:{id:item.id}}); } catch (e) { this.fail(e); } finally { this.busy = false; } },
    async importPreview(){ await this.runImport(false); },
    async importCommit(){ if (!confirm('Import '+this.importResult.rows+' job orders of '+this.importYear+'? Do this once, on an empty year.')) return; await this.runImport(true); },
    async runImport(commit){
      if (!this.importFile || this.busy) return; this.busy = true;
      try {
        if (!this.importUploadId || this.importUploadFile !== this.importFile) { const u = await this.call('upload', {method:'POST', params:{name:this.importFile.name}, raw:this.importFile}); this.importUploadId = u.uploadId; this.importUploadFile = this.importFile; }
        this.importResult = await this.call('import', {method:'POST', body:{uploadId:this.importUploadId, year:this.importYear, commit}});
        if (commit) { this.importUploadId = null; this.$emit('counts', this.importResult.counts || this.counts); this.refreshLists(); }
      } catch (e) { this.fail(e); if (String(e.message).includes('Upload')) this.importUploadId = null; } finally { this.busy = false; }
    },
    // ---------------- modals
    openModal(kind, form){ this.modal = kind; this.modalForm = form; this.modalError = ''; document.body.style.overflow = 'hidden'; },
    closeModal(){ if (this.busy) return; this.modal = ''; this.modalForm = {}; this.pendingOrder = null; if (!this.peek.id && !this.person.id) document.body.style.overflow = ''; },
    async submitModal(){
      if (this.busy) return; this.busy = true; this.modalError = '';
      const f = this.form;
      try {
        if (this.modal === 'order') {
          if (!f.id && f.personQ.trim().length >= 3) this.addTypedName();   // a name typed but not yet added
          if (!f.id && !f.persons.length) { this.modalError = 'Add at least one name.'; return; }
          const d = await this.call('order_save', {method:'POST', body:{id:f.id || 0, personId:f.personId, persons:f.id ? undefined : f.persons.map(p => p.id ? {id:p.id} : {name:p.name}), allowOverlap:!!f.allowOverlap,
            position:f.position, officeText:f.officeText, station:f.station, fundOfficeText:f.fundOfficeText, fundName:f.fundName, effectiveFrom:f.effectiveFrom, effectiveTo:f.effectiveTo, orderDate:f.orderDate, remarks:f.remarks, renewalOfId:f.renewalOfId || ''}});
          this.modal = ''; this.modalForm = {}; this.refreshLists(); if (d.Id) this.openPeek(d.Id);
        } else if (this.modal === 'approve') {
          // in chunks of 15 so a quarter-start batch of 800 never hits a request timeout; progress shows in the modal
          const ids = f.rows.map(r => r.Id); const approved = []; let signed = 0; const CH = 15;
          for (let i = 0; i < ids.length; i += CH) {
            this.modalError = ''; f.progress = 'Approving '+Math.min(i + CH, ids.length)+' of '+ids.length+'…';
            const part = ids.slice(i, i + CH), dates = {}; part.forEach(id => dates[id] = f.dates[id]);
            const r = await this.call('order_approve', {method:'POST', body:{ids:part, orderDates:dates}, quiet:ids.length > CH});
            approved.push(...r.approved); signed += r.signed;
          }
          if (ids.length > CH) this.$emit('toast', approved.length+' approved'+(approved.length ? ', numbered '+approved[0].controlNo+' to '+approved[approved.length - 1].controlNo : '')+(signed ? ' and signed' : '')+'.');
          this.modal = ''; this.modalForm = {}; this.selected = []; this.refreshLists();
          if (approved.length === 1) this.openPeek(approved[0].id);
        } else if (this.modal === 'return') { this.peek.data = await this.call('order_return', {method:'POST', body:{id:f.id, note:f.note}}); this.modal = ''; this.refreshLists(); }
        else if (this.modal === 'cancel') { this.peek.data = await this.call('order_cancel', {method:'POST', body:{id:f.id, note:f.note}}); this.modal = ''; this.refreshLists(); }
        else if (this.modal === 'end') { this.peek.data = await this.call('order_end', {method:'POST', body:{id:f.id, note:f.note, endDate:f.endDate}}); this.modal = ''; this.refreshLists(); }
        else if (this.modal === 'person') {
          const d = await this.call('person_save', {method:'POST', body:{...f}});
          this.modal = ''; this.modalForm = {};
          if (this.pendingOrder) { const keep = this.pendingOrder; this.pendingOrder = null;
            if (keep.id) this.openModal('order', {...keep, personId:d.Id, personName:d.FullName, personHits:[], personQ:''});
            else this.openModal('order', {...keep, persons:[...(keep.persons || []).filter(p => p.id !== d.Id), {key:'p'+d.Id, id:d.Id, name:d.FullName}], personHits:[], personQ:''}); }
          else { if (this.person.id === d.Id || !this.person.id) { this.person.data = d; if (!this.person.id) { this.person.id = d.Id; this.person.tab = 'orders'; document.body.style.overflow = 'hidden'; } } if (this.view === 'jo-persons') this.loadPersons(this.persons.page); }
        } else if (this.modal === 'office') { this.jo.offices = await this.call('office_save', {method:'POST', body:{id:f.id, code:f.code, name:f.name, active:f.active}}); this.modal = ''; }
        else if (this.modal === 'sub') { this.jo.offices = await this.call(f.kind+'_save', {method:'POST', body:{officeId:f.officeId, name:f.name}}); this.modal = ''; }
        else if (this.modal === 'dtrAdd') { await this.call('compliance_add', {method:'POST', body:{period:f.period, personId:f.personId}}); this.modal = ''; this.loadDtr(); }
        if (!this.modal) { this.modalForm = {}; if (!this.peek.id && !this.person.id) document.body.style.overflow = ''; }
      } catch (e) { this.modalError = e.message; this.$nextTick(() => document.querySelector('.modal-body')?.scrollTo({top:0, behavior:'smooth'})); } finally { this.busy = false; }
    },
  },
};
component.data = (orig => function(){ const d = orig(); d.modalForm = {}; d.pendingOrder = null; d.importUploadId = null; d.importUploadFile = null; return d; })(component.data);

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-joborders', component));
})();
