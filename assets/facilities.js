'use strict';
/*
 * Facility Scheduler (formerly "PGR WorkSpaces") — staff screens inside PGR-WORKSPACE (calendar, requests, facilities, settings).
 * Registered as the <pgr-workspaces> component before og.js mounts the app. Server: facilities/api.php.
 * Booking times are Philippine local time and are shown as they are (no time-zone shift); record times (CreatedAt…) are UTC.
 */
(() => {
const API = 'facilities/api.php';
const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DAYS = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
const pad = n => String(n).padStart(2, '0');
const ymd = d => `${d.getFullYear()}-${pad(d.getMonth()+1)}-${pad(d.getDate())}`;
const parse = s => { const m = String(s||'').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/); return m ? new Date(+m[1], +m[2]-1, +m[3], +(m[4]||0), +(m[5]||0)) : null; };
const time12 = d => { const h = d.getHours(), m = d.getMinutes(); return (h%12||12)+(m?':'+pad(m):'')+(h<12?' AM':' PM'); };
const utc = v => { const m = String(v||'').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? new Date(Date.UTC(+m[1], +m[2]-1, +m[3], +m[4], +m[5])) : null; };
const stamp = v => { const d = utc(v); return d ? new Intl.DateTimeFormat('en-PH',{timeZone:'Asia/Manila', month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit'}).format(d) : '—'; };
const localStamp = v => { const d = parse(v); return d ? MONTHS[d.getMonth()]+' '+d.getDate()+', '+d.getFullYear()+', '+time12(d) : '—'; };
const peso = c => c === null || c === undefined || c === '' ? '—' : new Intl.NumberFormat('en-PH',{style:'currency',currency:'PHP'}).format(Number(c)/100);
const uuid = () => { if (window.crypto?.randomUUID) try { return crypto.randomUUID(); } catch {}
  const b = crypto.getRandomValues(new Uint8Array(16)); b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
  const h = [...b].map(x => x.toString(16).padStart(2,'0')).join(''); return `${h.slice(0,8)}-${h.slice(8,12)}-${h.slice(12,16)}-${h.slice(16,20)}-${h.slice(20)}`; };
const TONE = {new:'hold', awaiting_payment:'pay', paid:'pay', confirmed:'ok', block:'blk', declined:'bad', cancelled:'bad', lapsed:'bad', expired:'bad', unverified:'muted'};
const TABS = [['new','New requests'],['payment','Awaiting payment'],['approval','For approval (EA)'],['confirmed','Confirmed'],['changes','Changes & cancellations'],['past','Past'],['closed','Declined / cancelled'],['blocks','OG blocks'],['unverified','Email not yet confirmed']];

const TEMPLATE = `
<div class="fb">
  <!-- ======================================================== CALENDAR -->
  <section v-if="view==='fb-calendar'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="calendar"></og-icon></div><h1>Facility calendar <span class="pill" :class="publicOpen?'open':'closed'" :title="publicOpen?'The public can send requests online':'Online booking is closed to the public'">Public page: {{publicOpen?'Open':'Closed'}}</span></h1>
      <p>Every booking of {{locationText}}. <span class="fb-key"><span><i class="ok"></i>Confirmed</span><span><i class="pay"></i>Awaiting payment</span><span><i class="hold"></i>For approval (on hold)</span><span><i class="blk"></i>Blocked by OG</span></span></p></div>
      <div class="btn-row"><button class="btn" v-if="canWork" @click="openBlock()"><og-icon name="lock" class="sm"></og-icon>Block schedule</button><button class="btn primary" v-if="canWork" @click="openWalkIn()"><og-icon name="plus" class="sm"></og-icon>Record a request</button></div></div>
    <div class="fb-bar">
      <div class="btn-row"><button class="btn icon" @click="shift(-1)" aria-label="Previous"><og-icon name="left"></og-icon></button><button class="btn sm" @click="goToday">Today</button><button class="btn icon" @click="shift(1)" aria-label="Next"><og-icon name="right"></og-icon></button>
        <strong class="fb-when">{{calMode==='day'?dayLabel(calDate):monthLabel}}</strong></div>
      <div class="btn-row"><input type="date" v-model="calDate" @change="loadCal" aria-label="Go to date" class="fb-date">
        <select v-if="calMode==='month'" v-model="calFacility" aria-label="Facility"><option value="">All facilities</option><option v-for="f in activeFacilities" :key="f.Id" :value="f.Id">{{f.Name}}</option></select>
        <div class="segmented"><button :class="{on:calMode==='day'}" @click="setMode('day')">Day</button><button :class="{on:calMode==='month'}" @click="setMode('month')">Month</button></div></div>
    </div>
    <div class="fb-tl-wrap" v-if="calMode==='day'" :aria-busy="calBusy">
      <div class="fb-tl" :style="{gridTemplateColumns:'190px repeat('+hours.length+', minmax(38px,1fr))'}">
        <div class="hd fn">Facility</div><div class="hd" v-for="h in hours" :key="h">{{h%12||12}}{{h<12?'a':'p'}}</div>
        <template v-for="f in activeFacilities" :key="f.Id">
          <div class="fn">{{f.Name}}<small>{{locations[f.Location]}}<template v-if="f.Capacity"> · {{f.Capacity}} pax</template></small></div>
          <div class="lane" :style="{backgroundSize:'calc(100% / '+hours.length+') 100%'}" @dblclick="canWork&&openBlock(f)">
            <button v-for="e in dayEvents(f.Id)" :key="e.Id" class="ev" :class="tone(e)" :style="e.pos" @click="openPeek(e.Id)" :title="e.title">{{e.label}}</button>
          </div>
        </template>
      </div>
      <p class="empty" v-if="!activeFacilities.length">No facilities yet. Add them under Facilities.</p>
    </div>
    <div class="fb-month" v-else :aria-busy="calBusy">
      <div class="fb-legend" v-if="!calFacility" aria-label="Venue colours"><span v-for="f in activeFacilities" :key="f.id||f.Id"><i :style="{background:venueColor(f.id||f.Id)}"></i>{{f.name||f.Name}}</span></div>
      <div class="dow" v-for="d in DAYS" :key="d">{{d}}</div>
      <div v-for="c in monthCells" :key="c.date" class="cell" :class="{out:!c.inMonth, today:c.date===today}" @click="calDate=c.date;setMode('day')">
        <span class="n">{{c.day}}</span>
        <button v-for="e in c.events.slice(0,4)" :key="e.Id+c.date" class="chip fb-venue-chip" :class="tone(e)" :style="venueStyle(e.FacilityId)" @click.stop="openPeek(e.Id)" :title="e.FacilityName+' · '+e.title">{{e.short}}</button>
        <span class="more" v-if="c.events.length>4">+{{c.events.length-4}} more</span>
      </div>
    </div>
  </section>

  <!-- ======================================================== REQUEST LISTS -->
  <section v-else-if="['fb-new','fb-payment','fb-approval','fb-bookings'].includes(view)">
    <div class="page-head"><div><div class="page-icon"><og-icon :name="view==='fb-payment'?'coins':view==='fb-new'?'inbox':view==='fb-approval'?'check':'table'"></og-icon></div>
      <h1>{{view==='fb-new'?'New requests':view==='fb-payment'?'Awaiting payment':view==='fb-approval'?'For approval':'All bookings'}}</h1>
      <p v-if="view==='fb-new'">Requests from the booking page and walk-ins. Check the schedule, then <strong>endorse private events for payment</strong> and type the amount. Government functions go straight to the EA for approval.</p>
      <p v-else-if="view==='fb-payment'">Endorsed private events. When the requester has paid at the Treasurer's Office, record the Official Receipt and the amount paid — it then goes to the EA for approval. Unpaid bookings are released automatically after the deadline.</p>
      <p v-else-if="view==='fb-approval'">Paid private events and government functions waiting for the EA to approve the use of the facility.{{isApprover?'':' Only the approver (EA) decides.'}}</p>
      <p v-else>Every booking by stage.</p></div>
      <div class="btn-row"><button class="btn" @click="loadList(1)" :disabled="list.busy">Refresh</button><button class="btn primary" v-if="canWork" @click="openWalkIn()"><og-icon name="plus" class="sm"></og-icon>Record a request</button></div></div>
    <div class="db-bar" v-if="view==='fb-bookings'"><div class="db-tabs fb-tabs"><button v-for="t in TABS" :key="t[0]" class="db-tab" :class="{on:list.tab===t[0]}" @click="setTab(t[0])">{{t[1]}}<span class="count-badge soft" v-if="tabCount(t[0])">{{tabCount(t[0])}}</span></button></div></div>
    <form class="db-tools" @submit.prevent="loadList(1)" style="margin:10px 0">
      <input type="search" v-model="list.q" placeholder="Search tracking no., event, organization, name, email" maxlength="100" aria-label="Search">
      <select v-model="list.facilityId" @change="loadList(1)" aria-label="Facility"><option value="">All facilities</option><option v-for="f in facilities" :key="f.Id" :value="f.Id">{{f.Name}}</option></select>
      <button class="btn">Search</button>
    </form>
    <div class="db-count">{{list.busy?'Loading…':list.total+' booking'+(list.total===1?'':'s')}}</div>
    <div class="table-wrap"><table class="db">
      <thead><tr><th>Event</th><th>Facility</th><th>Schedule</th><th>Requested by</th><th>Status</th><th class="money" v-if="['payment','approval','confirmed','past','closed'].includes(list.tab)">Amount</th><th v-if="list.tab==='payment'">Pay by</th></tr></thead>
      <tbody>
        <tr v-for="r in list.rows" :key="r.Id" @click="openPeek(r.Id)">
          <td class="title-cell">{{r.EventName}}<span class="sub">{{r.TrackingNo||'No tracking no. yet'}} · {{r.Organization}}</span></td>
          <td>{{r.FacilityName}}<div class="small faint">{{r.LocationLabel}}</div></td>
          <td class="nowrap">{{r.When}}<div v-if="+r.Clashes" class="small fb-warn">Overlaps {{r.Clashes}} other booking{{+r.Clashes===1?'':'s'}}</div></td>
          <td>{{r.RequestedBy||'—'}}<div class="small faint">{{r.ContactNo}}</div></td>
          <td><span class="tag fb-tag" :class="tone(r)">{{r.StatusLabel}}</span><div class="small faint" v-if="+r.PendingChanges">Change requested</div><div class="small faint" v-if="+r.IsGovernment">Government function</div></td>
          <td class="money" v-if="['payment','approval','confirmed','past','closed'].includes(list.tab)">{{r.PaidCents!==null&&r.PaidCents!==undefined?peso(r.PaidCents):r.AmountCents!==null?peso(r.AmountCents):(+r.IsGovernment?'No payment':'—')}}<div class="small faint" v-if="r.OrNo">{{r.PaidCents!==null&&r.PaidCents!==undefined?'Paid · ':''}}OR {{r.OrNo}}</div></td>
          <td class="nowrap" v-if="list.tab==='payment'" :class="{'fb-warn':dueSoon(r.PayDueAt)}">{{localStamp(r.PayDueAt)}}</td>
        </tr>
        <tr class="static" v-if="!list.rows.length&&!list.busy"><td colspan="7" class="empty">Nothing here.</td></tr>
      </tbody>
    </table></div>
    <div class="pager"><span>Page {{list.page}} of {{Math.max(1,Math.ceil(list.total/list.pageSize))}}</span><div class="btn-row"><button class="btn sm" :disabled="list.page<=1||list.busy" @click="loadList(list.page-1)">Previous</button><button class="btn sm" :disabled="list.page*list.pageSize>=list.total||list.busy" @click="loadList(list.page+1)">Next</button></div></div>
  </section>

  <!-- ======================================================== FACILITIES -->
  <section v-else-if="view==='fb-facilities'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="pin"></og-icon></div><h1>Facilities</h1><p>What the public sees on the booking page. Closed facilities stay in the records but cannot be booked.</p></div>
      <div class="btn-row"><button class="btn primary" v-if="canWork" @click="openFacility()"><og-icon name="plus" class="sm"></og-icon>Add facility</button></div></div>
    <div v-for="(label,key) in locations" :key="key" class="section">
      <div class="section-head"><h2>{{label}}</h2></div>
      <div class="fb-facs">
        <div class="fb-fac" v-for="f in facilities.filter(x=>x.Location===key)" :key="f.Id" :class="{closed:!+f.IsActive}">
          <div class="ph"><img v-if="+f.HasPhoto" :src="'book/photo.php?id='+f.Id+'&v='+encodeURIComponent(f.UpdatedAt||'')" alt=""><og-icon v-else name="pin"></og-icon></div>
          <div class="b"><strong>{{f.Name}}</strong><span class="small muted">{{f.Capacity?'Up to '+f.Capacity+' persons':'Capacity not set'}}<template v-if="+f.BufferMinutes"> · {{f.BufferMinutes}} min set-up</template></span>
            <span class="small faint" v-if="f.Amenities">{{f.Amenities}}</span><span class="small" v-if="f.RateNote">{{f.RateNote}}</span>
            <span class="tag" v-if="!+f.IsActive">Closed for booking</span>
            <span class="tag" :class="f.Audience==='employees'?'':'teal'">{{f.Audience==='employees'?'PGR employees only · HRMIS sign-in':'Open to the public'}}</span>
            <div class="btn-row" style="margin-top:6px"><button class="btn sm" v-if="canManage(f)" @click="openFacility(f)">Edit</button><button class="btn sm ghost" v-if="canWork&&canManage(f)" @click="openBlock(f)">Block schedule</button></div></div>
        </div>
      </div>
    </div>
  </section>

  <!-- ======================================================== SETTINGS -->
  <section v-else-if="view==='fb-settings'">
    <div class="page-head"><div><div class="page-icon"><og-icon name="edit"></og-icon></div><h1>Facility Scheduler settings</h1><p>Signatory, payment rules and the notice on the public booking page.</p></div></div>
    <div class="callout" :class="fb.mailOn?'teal':'warn'"><og-icon :name="fb.mailOn?'mail':'alert'"></og-icon><div><strong>{{fb.mailOn?'Email is on.':'Email is off.'}}</strong>
      <div class="small">{{fb.mailOn?'Requesters receive confirmation links and updates from '+((fb.mail||{}).from||'the office mailbox')+'.':'Messages are only logged until email is set up and switched on.'}} <button class="link" @click="scrollToMail">{{isAdmin?'Email settings':'See email status'}}</button></div></div></div>
    <div class="callout" style="margin-top:10px"><og-icon name="link"></og-icon><div><strong>Public booking page</strong> <span class="pill" :class="publicOpen?'open':'closed'">{{publicOpen?'Open':'Closed'}}</span>
      <div class="small"><a class="link" :href="fb.bookingUrl" target="_blank" rel="noopener">{{fb.bookingUrl}}</a> — {{publicOpen?'share this link. No sign-in needed.':'the link opens, but shows that online booking is closed.'}}</div></div></div>
    <form @submit.prevent="saveSettings" class="fb-settings">
      <button type="button" class="switch" role="switch" :aria-checked="settings.public_open==='1'?'true':'false'" @click="togglePublic" :disabled="!canSettings||busy" style="margin-bottom:14px">
        <span class="sw-track" aria-hidden="true"></span>
        <span class="sw-text"><strong>Accept bookings from the public</strong>
          <span>{{settings.public_open==='1'?'Anyone with the link can check schedules and send a request.':'The page shows "online booking is closed". Tracking, confirmation links and change requests still work. Staff can still record bookings.'}}</span></span>
        <span class="sw-state">{{settings.public_open==='1'?'ON':'OFF'}}</span>
      </button>
      <div class="callout warn" v-if="settings.public_open!==fb.settings.public_open" style="margin-bottom:14px"><og-icon name="alert"></og-icon><div class="small">Not applied yet — press <strong>Save settings</strong> to {{settings.public_open==='1'?'open':'close'}} the public page.</div></div>
      <div class="form-grid">
        <label class="field">Approver's name (APPROVED on the permit)<input v-model="settings.approver_name" maxlength="200" required></label>
        <label class="field">Position<input v-model="settings.approver_title" maxlength="200" required></label>
        <label class="field">Hours to pay after approval<input type="number" min="1" max="720" v-model="settings.pay_hours" required><span class="hint">Unpaid bookings are released after this.</span></label>
        <label class="field">Where to pay<input v-model="settings.pay_where" maxlength="200"></label>
        <label class="field span-2">Office contact (at the bottom of emails and the tracking page)<input v-model="settings.office_contact" maxlength="300"></label>
        <label class="field span-2">Notice on the booking page<textarea v-model="settings.public_notice" maxlength="1000" rows="3"></textarea></label>
      </div>
      <div class="error-text" v-if="settingsError">{{settingsError}}</div>
      <div class="btn-row" style="margin-top:14px" v-if="canSettings"><button class="btn primary" :disabled="busy">{{busy?'Saving…':'Save settings'}}</button></div>
    </form>
    <div class="section" id="fb-email">
      <div class="section-head"><h2>Email</h2><span class="pill" :class="fb.mailOn?'open':'closed'">{{fb.mailOn?'On':'Off'}}</span></div>
      <p class="small muted">Booking emails (confirmation links, approvals, payment reminders, cancellations) go out from one mailbox. The same setup is used by every part of PGR-WORKSPACE that sends email.<template v-if="mailCfg.source==='connection'"> These settings currently come from connection.php; saving here takes over from it.</template></p>

      <template v-if="isAdmin">
        <button type="button" class="switch" role="switch" :aria-checked="mail.enabled?'true':'false'" @click="mail.enabled=!mail.enabled" :disabled="!!mailBusy" style="margin:6px 0 14px">
          <span class="sw-track" aria-hidden="true"></span>
          <span class="sw-text"><strong>Send emails</strong><span>{{mail.enabled?'Requesters get emails. Public requests must confirm their email address before staff see them.':'Nothing is sent; messages are only logged. Public requests skip the email confirmation step.'}}</span></span>
          <span class="sw-state">{{mail.enabled?'ON':'OFF'}}</span>
        </button>
        <div class="field"><span>Mailbox provider</span>
          <div class="pills" style="margin-top:4px"><button type="button" class="pill-btn" v-for="(p,k) in mailCfg.presets" :key="k" :class="{on:mail.preset===k}" @click="applyPreset(k)">{{p.label}}</button></div></div>
        <div class="form-grid" style="margin-top:12px">
          <label class="field">{{mail.preset==='gmail'?'Gmail address':'Username'}}<input v-model.trim="mail.username" autocomplete="off" :placeholder="mail.preset==='gmail'?'govromblon@gmail.com':''" @blur="mail.from||(mail.from=mail.username)"></label>
          <label class="field">{{mail.preset==='gmail'?'App password (16 letters)':'Password'}}<input v-model="mail.password" type="password" autocomplete="new-password" :placeholder="mailCfg.has_password?'saved — type only to replace':'xxxx xxxx xxxx xxxx'">
            <span class="hint" v-if="mail.preset==='gmail'">Not the normal Gmail password. <button type="button" class="link" @click="mailHelp=!mailHelp">How to get it</button></span></label>
          <label class="field">Sender address (From)<input v-model.trim="mail.from" type="email" placeholder="govromblon@gmail.com"><span class="hint" v-if="mail.preset==='gmail'">Gmail sends from the Gmail address itself.</span></label>
          <label class="field">Sender name<input v-model="mail.from_name" placeholder="Office of the Governor, Romblon"></label>
          <label class="field">Replies go to <span class="hint">optional</span><input v-model.trim="mail.reply_to" placeholder="same as the sender"></label>
          <label class="field">Copy every email to (BCC) <span class="hint">optional, for your records</span><input v-model.trim="mail.bcc" placeholder="e.g. records@…"></label>
        </div>
        <details style="margin-top:8px" :open="mail.preset==='other'"><summary class="small">Server details</summary>
          <div class="form-grid" style="margin-top:8px">
            <label class="field">Mail server<input v-model.trim="mail.host" placeholder="smtp.gmail.com"></label>
            <label class="field">Port<input type="number" v-model.number="mail.port" min="1" max="65535"></label>
            <label class="field">Security<select v-model="mail.secure"><option value="tls">STARTTLS (port 587)</option><option value="ssl">SSL/TLS (port 465)</option><option value="none">None (internal server only)</option></select></label>
          </div></details>

        <div class="callout teal" v-if="mailHelp" style="margin-top:12px"><og-icon name="mail"></og-icon><div class="small">
          <strong>Getting the App Password for govromblon@gmail.com</strong> (about 5 minutes, done once):
          <ol style="margin:6px 0 0;padding-left:18px">
            <li>On any computer, sign in to <strong>govromblon@gmail.com</strong> and open <a class="link" href="https://myaccount.google.com/security" target="_blank" rel="noopener">myaccount.google.com/security</a>.</li>
            <li>Under “How you sign in to Google”, open <strong>2-Step Verification</strong> and turn it on (it asks for a mobile number and sends a code). App passwords only exist once this is on.</li>
            <li>Open <a class="link" href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a> (or type “App passwords” in the search box at the top of the Google Account page).</li>
            <li>For the app name type <strong>PGR-WORKSPACE</strong> and press <strong>Create</strong>.</li>
            <li>Google shows a 16-letter password in four groups. Copy it and paste it in <strong>App password</strong> above — spaces don't matter. Google shows it only once; if lost, delete it there and create a new one.</li>
            <li>Press <strong>Save and send test</strong> below with your own address. When the test arrives, switch <strong>Send emails</strong> on and save.</li>
          </ol>
          <div style="margin-top:6px">Keep the account's own password private; the workspace never needs it. Changing the Gmail password later cancels all app passwords — then create a new one here. If “App passwords” says it is not available, 2-Step Verification is not on yet.</div></div></div>

        <div class="form-grid" style="margin-top:14px;align-items:end">
          <label class="field">Send a test to<input v-model.trim="testTo" type="email" placeholder="your own email address"></label>
          <div class="btn-row" style="margin:0"><button type="button" class="btn" :disabled="!!mailBusy||!testTo" @click="testMail">{{mailBusy==='test'?'Sending…':'Save and send test'}}</button>
            <button type="button" class="btn primary" :disabled="!!mailBusy" @click="saveMail">{{mailBusy==='save'?'Saving…':'Save email settings'}}</button></div>
        </div>
        <div class="callout" :class="mailResult.ok?'teal':'warn'" v-if="mailResult" style="margin-top:12px"><og-icon :name="mailResult.ok?'check':'alert'"></og-icon><div class="small"><strong>{{mailResult.title}}</strong><div v-if="mailResult.hint">{{mailResult.hint}}</div><div class="faint" v-if="mailResult.raw" style="margin-top:4px">Technical detail: {{mailResult.raw}}</div></div></div>
      </template>
      <div class="props" v-else>
        <div class="prop"><span class="k">Mailbox</span><span class="v">{{mailCfg.from||'—'}}</span></div>
        <div class="prop"><span class="k">Server</span><span class="v">{{mailCfg.host?mailCfg.host+':'+mailCfg.port:'—'}}</span></div>
        <p class="small muted">Only a Super Admin changes the email settings.</p>
      </div>

      <div class="section-head" style="margin-top:18px"><h3>Outbox</h3>
        <div class="btn-row" style="margin:0"><span class="small muted" v-if="outbox.week">Last 7 days: {{outbox.week.sent}} sent · {{outbox.week.failed}} failed · {{outbox.week.off}} logged while off</span>
          <button class="btn sm" v-if="isAdmin&&outbox.retryable" :disabled="!!mailBusy" @click="retryMail">Retry {{outbox.retryable}} failed</button><button class="btn sm" @click="loadOutbox">Refresh</button></div></div>
      <div class="table-wrap"><table class="db"><thead><tr><th>When</th><th>To</th><th>Subject</th><th>Booking</th><th>Status</th></tr></thead>
        <tbody><tr v-for="(m,i) in outbox.rows" :key="i" class="static" @click="m.RequestId&&openPeek(m.RequestId)">
          <td class="nowrap small">{{stamp(m.CreatedAt)}}</td><td class="small">{{m.ToAddress}}</td><td class="small">{{m.Subject}}</td><td class="small num">{{m.TrackingNo||'—'}}</td>
          <td><span class="tag" :class="m.Status==='sent'?'completed':m.Status==='failed'?'cancelled':''">{{m.Status==='sent'?'Sent':m.Status==='failed'?'Failed':'Logged (email off)'}}</span><div class="small faint" v-if="m.Status==='failed'&&m.Error" style="max-width:360px">{{m.Error}}</div></td></tr></tbody></table></div>
      <p class="empty" v-if="!outbox.rows.length">No emails yet.</p>
    </div>

    <div class="section"><div class="section-head"><h2>Recent activity</h2><button class="btn sm" @click="loadActivity">Refresh</button></div>
      <div class="list-row" v-for="(a,i) in activity" :key="i"><div class="grow"><div class="title">{{a.Summary}}</div><div class="sub">{{a.ActorName}} · {{stamp(a.CreatedAt)}}<template v-if="a.TrackingNo"> · {{a.TrackingNo}}</template></div></div>
        <button class="btn sm ghost" v-if="a.RequestId" @click="openPeek(a.RequestId)">Open</button></div>
      <p class="empty" v-if="!activity.length">No activity yet.</p></div>
  </section>

  <!-- ======================================================== PEEK -->
  <template v-if="peek.id">
  <div class="peek-scrim" @click="closePeek"></div>
  <aside class="peek" role="dialog" aria-modal="true" aria-label="Booking details" @keydown.esc="closePeek">
    <div class="peek-top"><button class="btn icon ghost" @click="closePeek" aria-label="Close"><og-icon name="close"></og-icon></button><span class="crumb">Facility Scheduler / {{P?(P.TrackingNo||'Booking'):'…'}}</span>
      <div style="flex:1"></div><a v-if="P&&P.Kind==='request'&&P.TrackingNo" class="btn sm" :href="'facilities/permit.php?id='+P.Id" target="_blank" rel="noopener"><og-icon name="printer" class="sm"></og-icon>{{['awaiting_payment','paid'].includes(P.Status)?'Booking slip':'Permit'}}</a></div>
    <div class="peek-body">
      <p class="empty" v-if="peek.busy&&!P">Loading…</p><div class="alert" v-if="peek.error">{{peek.error}}</div>
      <template v-if="P">
        <div class="ref"><span>{{P.TrackingNo||'No tracking no.'}}</span><span class="tag fb-tag" :class="tone(P)">{{P.StatusLabel}}</span><span v-if="+P.IsGovernment" class="tag teal">Government function</span><span v-if="P.Source==='staff'" class="tag">Walk-in</span></div>
        <h1>{{P.EventName}}</h1>
        <p class="muted">{{P.FacilityName}} · {{P.LocationLabel}}<br><strong>{{P.When}}</strong></p>

        <div class="callout warn" v-if="peek.data.clashes.length" style="margin-top:14px"><og-icon name="alert"></og-icon><div><strong>Overlaps other bookings</strong>
          <ul><li v-for="c in peek.data.clashes" :key="c.Id"><a class="link" href="#" @click.prevent="openPeek(c.Id)">{{c.TrackingNo||'OG block'}}</a> · {{c.EventName}} · {{c.When}} · {{c.StatusLabel}}</li></ul></div></div>
        <div class="callout warn" v-if="P.Capacity&&P.Attendees&&+P.Attendees>+P.Capacity" style="margin-top:10px"><og-icon name="users"></og-icon><div>{{P.Attendees}} persons expected; the facility's usual capacity is {{P.Capacity}}.</div></div>
        <div class="callout teal" v-if="P.Status==='awaiting_payment'" style="margin-top:10px"><og-icon name="coins"></og-icon><div>Endorsed for payment by {{P.CheckedByName||'staff'}}. Pay <strong>{{peso(P.AmountCents)}}</strong> at the Treasurer's Office by <strong>{{localStamp(P.PayDueAt)}}</strong>. The EA approves the use after payment.</div></div>
        <div class="callout teal" v-if="P.Status==='paid'" style="margin-top:10px"><og-icon name="receipt"></og-icon><div>Paid <strong>{{peso(P.PaidCents!==null?P.PaidCents:P.AmountCents)}}</strong> · OR No. {{P.OrNo}}<span v-if="P.PaidRecordedByName"> · recorded by {{P.PaidRecordedByName}}</span>. <strong>Waiting for the EA to approve the use.</strong></div></div>

        <div class="btn-row fb-actions" v-if="actions.length"><button v-for="a in actions" :key="a.key" class="btn" :class="a.cls" @click="a.run()"><og-icon :name="a.icon" class="sm"></og-icon>{{a.label}}</button></div>

        <div v-for="c in pendingChanges" :key="c.Id" class="callout fb-change"><og-icon :name="c.Kind==='cancel'?'ban':'calendar'"></og-icon>
          <div style="flex:1"><strong>{{c.Kind==='cancel'?'Cancellation requested':'Reschedule requested'}}</strong><div class="small" v-if="c.Kind==='reschedule'">New schedule: {{rangeText(c.NewStartAt,c.NewEndAt)}}</div>
            <div class="small muted">Reason: {{c.Reason}} · {{stamp(c.CreatedAt)}}</div>
            <div class="btn-row" style="margin-top:8px" v-if="isApprover"><button class="btn sm primary" @click="openModal('change',{changeId:c.Id,decision:'approve',kind:c.Kind,note:''})">Approve</button><button class="btn sm" @click="openModal('change',{changeId:c.Id,decision:'decline',kind:c.Kind,note:''})">Decline</button></div>
            <div class="small faint" v-else>Waiting for the approver (EA).</div></div></div>

        <div class="peek-tabs"><button :class="{on:peek.tab==='details'}" @click="peek.tab='details'">Details</button><button :class="{on:peek.tab==='files'}" @click="peek.tab='files'">Files ({{peek.data.attachments.length}})</button><button :class="{on:peek.tab==='activity'}" @click="peek.tab='activity'">Activity</button><button :class="{on:peek.tab==='mail'}" @click="peek.tab='mail'">Emails ({{peek.data.mail.length}})</button></div>
        <dl class="dl" v-if="peek.tab==='details'">
          <dt>Organization</dt><dd>{{P.Organization||'—'}}</dd>
          <dt>Type of activity</dt><dd>{{P.ActivityLabel}} <button class="link small" v-if="canEditActivity" @click="openModal('activity',{activityType:P.ActivityType,note:''})">Change</button></dd>
          <dt>Size of gathering</dt><dd>{{P.Attendees||'—'}}<span class="faint" v-if="P.Capacity"> (capacity {{P.Capacity}})</span></dd>
          <template v-if="P.Kind==='request'">
          <dt>Requested by</dt><dd>{{P.RequestedBy}}</dd>
          <dt>Contact number</dt><dd>{{P.ContactNo||'—'}}</dd>
          <dt>Email</dt><dd>{{P.Email||'—'}}</dd></template>
          <dt>Notes</dt><dd style="white-space:pre-wrap">{{P.Notes||'—'}}</dd>
          <dt>Received</dt><dd>{{stamp(P.CreatedAt)}}<span class="faint"> · {{P.Source==='staff'?'recorded by '+(P.CreatedByName||'staff'):P.Source==='employee'?'booking page · PGR employee signed in with HRMIS ('+(P.EmployeeUsername||'')+')':'booking page'}}</span></dd>
          <template v-if="P.DecidedByName"><dt>{{P.Kind==='block'?'Blocked by':'Decided by'}}</dt><dd>{{P.DecidedByName}} · {{stamp(P.DecidedAt)}}</dd></template>
          <template v-if="P.DecisionNote"><dt>Note</dt><dd>{{P.DecisionNote}}</dd></template>
          <template v-if="P.AmountCents!==null"><dt>Amount to pay</dt><dd>{{peso(P.AmountCents)}}<span class="faint" v-if="P.CheckedByName&&!+P.IsGovernment"> · endorsed by {{P.CheckedByName}}</span></dd></template>
          <template v-if="P.PaidCents!==null&&P.PaidCents!==undefined"><dt>Amount paid</dt><dd>{{peso(P.PaidCents)}}<span class="fb-warn" v-if="+P.PaidCents!==+P.AmountCents"> (endorsed {{peso(P.AmountCents)}})</span></dd></template>
          <template v-if="P.OrNo"><dt>Official Receipt</dt><dd>OR No. {{P.OrNo}} · {{P.OrDate}}<span v-if="P.PaymentNote" class="faint"> · {{P.PaymentNote}}</span></dd></template>
          <template v-if="+P.CancelledAfterPayment"><dt>Refund</dt><dd>Cancelled after payment — any refund is handled by the Treasurer's Office.</dd></template>
          <template v-if="peek.data.trackKey&&P.Email"><dt>Requester's page</dt><dd><a class="link" :href="fb.bookingUrl+'#track/'+encodeURIComponent(P.TrackingNo)+'/'+peek.data.trackKey" target="_blank" rel="noopener">Open tracking page</a></dd></template>
        </dl>
        <div v-else-if="peek.tab==='files'">
          <a class="file-row" v-for="f in peek.data.attachments" :key="f.Id" :href="'facilities/file.php?view=1&id='+f.Id" target="_blank" rel="noopener"><og-icon name="paperclip" class="sm"></og-icon><span class="grow">{{f.OriginalName}}</span><span class="small faint">{{Math.max(1,Math.round(f.SizeBytes/1024))}} KB · {{f.UploadedBy}}</span></a>
          <p class="empty left" v-if="!peek.data.attachments.length">No files.</p>
          <label class="btn sm" v-if="canWork&&P.Kind==='request'" style="margin-top:8px"><og-icon name="upload" class="sm"></og-icon>{{uploadPct!==null?'Uploading '+uploadPct+'%…':'Add file'}}<input type="file" accept="application/pdf,image/jpeg,image/png" @change="attach" hidden></label>
        </div>
        <div v-else-if="peek.tab==='activity'">
          <div class="list-row" v-for="(a,i) in peek.data.activity" :key="i"><div class="grow"><div class="title" style="white-space:normal">{{a.Summary}}</div><div class="sub">{{a.ActorName}} · {{stamp(a.CreatedAt)}}<template v-if="+a.IsPublic"> · shown to requester</template></div></div></div>
        </div>
        <div v-else>
          <div class="list-row" v-for="(m,i) in peek.data.mail" :key="i"><div class="grow"><div class="title">{{m.Subject}}</div><div class="sub">{{m.ToAddress}} · {{stamp(m.CreatedAt)}}<template v-if="m.Error"> · {{m.Error}}</template></div></div><span class="tag" :class="m.Status==='sent'?'completed':m.Status==='failed'?'declined':''">{{({sent:'Sent',failed:'Failed',off:'Logged only'})[m.Status]||m.Status}}</span></div>
          <p class="empty left" v-if="!peek.data.mail.length">No emails.</p>
          <button class="btn sm" v-if="canWork&&P.Email" @click="resend" :disabled="busy" style="margin-top:8px"><og-icon name="send" class="sm"></og-icon>Resend latest email</button>
        </div>
      </template>
    </div>
  </aside>
  </template>

  <!-- ======================================================== MODALS -->
  <div v-if="modal" class="modal-backdrop" @mousedown.self="closeModal" @keydown.esc.prevent.stop="closeModal">
  <form class="modal" :class="{mid:['walkin','facility'].includes(modal)}" role="dialog" aria-modal="true" @submit.prevent="submitModal">
    <div class="modal-head"><div><h2>{{modalTitle}}</h2><div class="sub" v-if="P&&['approve','endorse','decline','payment','extend','cancel','change'].includes(modal)">{{P.TrackingNo}} · {{P.EventName}}</div></div><button type="button" class="btn icon ghost" @click="closeModal" aria-label="Close"><og-icon name="close"></og-icon></button></div>
    <div class="modal-body">
      <template v-if="modal==='approve'">
        <div class="callout teal" v-if="+P.IsGovernment"><og-icon name="check"></og-icon><div>Government function: approval confirms the booking at once. No payment.</div></div>
        <div class="callout teal" v-else><og-icon name="receipt"></og-icon><div>Paid {{peso(P.PaidCents!==null?P.PaidCents:P.AmountCents)}} · OR No. {{P.OrNo}} ({{P.OrDate}}). Approving confirms the use of the facility and emails the permit.</div></div>
        <label class="field">Note <span class="hint">(optional, shown on the record)</span><textarea v-model="form.note" maxlength="1000" rows="2"></textarea></label>
      </template>
      <template v-else-if="modal==='endorse'">
        <p class="small muted">The schedule is available. The requester gets the booking slip by email and must pay within {{fb.settings.pay_hours}} hours, or the schedule is released. This is not yet the approval — the EA approves the use after payment.</p>
        <label class="field">Amount to pay (₱)<input type="text" inputmode="decimal" v-model="form.amount" required placeholder="0.00"><span class="hint" v-if="rateNote">Rate note: {{rateNote}}</span></label>
        <label class="field">Note <span class="hint">(optional, shown on the record)</span><textarea v-model="form.note" maxlength="1000" rows="2"></textarea></label>
      </template>
      <template v-else-if="modal==='decline'"><label class="field">Reason (sent to the requester)<textarea v-model="form.note" maxlength="1000" required></textarea></label></template>
      <template v-else-if="modal==='payment'">
        <div class="form-grid"><label class="field">OR number<input v-model="form.orNo" maxlength="40" required></label><label class="field">OR date<input type="date" v-model="form.orDate" :max="today" required></label>
          <label class="field span-2">Amount paid (₱)<input type="text" inputmode="decimal" v-model="form.amountPaid" required placeholder="0.00"><span class="hint">As shown on the Official Receipt. Endorsed amount: {{peso(P.AmountCents)}}.</span></label></div>
        <label class="check" v-if="amountShort"><input type="checkbox" v-model="form.acceptShort"> Accept a different amount (less than the endorsed {{peso(P.AmountCents)}})</label>
        <label class="field">Note <span class="hint">(optional)</span><input v-model="form.note" maxlength="300"></label>
        <p class="small muted">After you record it, the booking goes to the EA for approval of the use.</p>
        <p class="small muted" v-if="P.Status==='lapsed'">The deadline had passed; recording the payment puts the booking back if the time is still free.</p>
      </template>
      <template v-else-if="modal==='extend'"><label class="field">New payment deadline<input type="datetime-local" v-model="form.due" required></label></template>
      <template v-else-if="modal==='cancel'">
        <p class="small muted" v-if="P.OrNo&&modal==='cancel'">This booking was paid (OR No. {{P.OrNo}}). It will be marked as cancelled after payment; refunds are handled outside the system by the Treasurer's Office.</p>
        <label class="field">Reason {{P.Kind==='request'?'(sent to the requester)':''}}<textarea v-model="form.reason" maxlength="1000" required></textarea></label>
      </template>
      <template v-else-if="modal==='change'">
        <p class="small">{{form.decision==='approve'?(form.kind==='cancel'?'The booking will be cancelled.':'The booking moves to the new schedule if it is still free.'):'The booking stays as it is.'}}</p>
        <label class="field">Note {{form.decision==='decline'?'(sent to the requester)':'(optional)'}}<textarea v-model="form.note" maxlength="1000" :required="form.decision==='decline'"></textarea></label>
      </template>
      <template v-else-if="modal==='block'">
        <p class="small muted">For the Governor's or the Province's own events, maintenance, or anything that closes the facility. The public sees it only as "Not available".</p>
        <label class="field">Facility<select v-model="form.facilityId" required><option v-for="f in manageable" :key="f.Id" :value="f.Id">{{f.Name}}</option></select></label>
        <div class="form-grid"><label class="field">Start<input type="datetime-local" v-model="form.start" step="900" required></label><label class="field">End<input type="datetime-local" v-model="form.end" :min="form.start" step="900" required></label></div>
        <label class="field">Title<input v-model="form.title" maxlength="200" required placeholder="e.g., Provincial Development Council meeting"></label>
        <label class="field">Note <span class="hint">(optional)</span><textarea v-model="form.note" maxlength="1000" rows="2"></textarea></label>
      </template>
      <template v-else-if="modal==='walkin'">
        <p class="small muted">For requests received at the office on paper. A tracking number is given at once; the request then goes to the approver like any other.</p>
        <div class="form-grid">
          <label class="field span-2">Facility<select v-model="form.facilityId" required><option v-for="f in manageable.filter(x=>+x.IsActive)" :key="f.Id" :value="f.Id">{{f.Name}} · {{locations[f.Location]}}</option></select></label>
          <label class="field span-2">Type of activity<select v-model="form.activityType" required><option v-for="(l,k) in fb.activities" :key="k" :value="k">{{l}}</option></select></label>
          <label class="field span-2">Name of event<input v-model="form.eventName" maxlength="200" required></label>
          <label class="field span-2">Name of organization<input v-model="form.organization" maxlength="200" required></label>
          <label class="field">Start<input type="datetime-local" v-model="form.start" step="900" required></label>
          <label class="field">End<input type="datetime-local" v-model="form.end" :min="form.start" step="900" required></label>
          <label class="field">Size of gathering<input type="number" min="1" v-model="form.attendees"></label>
          <label class="field">Contact number<input v-model="form.contactNo" maxlength="40" required></label>
          <label class="field">Requested by<input v-model="form.requestedBy" maxlength="160" required></label>
          <label class="field">Email <span class="hint">(optional — for updates)</span><input type="email" v-model="form.email" maxlength="254"></label>
          <label class="field span-2">Notes<textarea v-model="form.notes" maxlength="1000" rows="2"></textarea></label>
          <label class="field span-2">Letter / permit form scan <span class="hint">(optional; PDF, JPG or PNG)</span><input type="file" accept="application/pdf,image/jpeg,image/png" @change="e=>form.file=e.target.files[0]||null"></label>
        </div>
      </template>
      <template v-else-if="modal==='activity'">
        <label class="field">Type of activity<select v-model="form.activityType" required><option v-for="(l,k) in fb.activities" :key="k" :value="k">{{l}}</option></select></label>
        <p class="small muted" v-if="activityRouteNote">{{activityRouteNote}}</p>
        <label class="field">Reason <span class="hint">(optional — shown in the history the requester sees)</span><input v-model="form.note" maxlength="500"></label>
      </template>
      <template v-else-if="modal==='facility'">
        <div class="form-grid">
          <label class="field span-2">Name<input v-model="form.name" maxlength="120" required></label>
          <label class="field">Location<select v-model="form.location" required><option v-for="(l,k) in locations" :key="k" :value="k" :disabled="!canManageLoc(k)">{{l}}</option></select></label>
          <label class="field">Capacity (persons)<input type="number" min="0" v-model="form.capacity"></label>
          <label class="field">Set-up / clean-up time (minutes)<input type="number" min="0" max="720" v-model="form.bufferMinutes"><span class="hint">Kept free before and after each booking.</span></label>
          <label class="field">Order on the page<input type="number" min="0" max="9999" v-model="form.sortOrder"></label>
          <label class="field span-2">Description<textarea v-model="form.description" maxlength="500" rows="2"></textarea></label>
          <label class="field span-2">Amenities<input v-model="form.amenities" maxlength="300" placeholder="e.g., LED wall, sound system, air-conditioned"></label>
          <label class="field span-2">Rate note (shown to the public)<input v-model="form.rateNote" maxlength="300" placeholder="e.g., Rates per Provincial Ordinance; confirmed upon approval"></label>
          <label class="field span-2">Photo <span class="hint">(JPG or PNG)</span><input type="file" accept="image/jpeg,image/png" @change="e=>form.file=e.target.files[0]||null"></label>
          <label class="check span-2" v-if="form.id&&+form.HasPhoto"><input type="checkbox" v-model="form.removePhoto"> Remove the current photo</label>
          <label class="field span-2">Who may book it on the booking page<select v-model="form.audience"><option v-for="(l,k) in audiences" :key="k" :value="k">{{l}}</option></select>
            <span class="hint">PGR employees only: the booking page asks for the HRMIS username and password before showing the schedule and taking a request.</span></label>
          <label class="check span-2"><input type="checkbox" v-model="form.isActive"> Open for booking</label>
        </div>
      </template>
      <div class="error-text" v-if="modalError" role="alert">{{modalError}}</div>
    </div>
    <div class="modal-foot"><button type="button" class="btn" @click="closeModal" :disabled="busy">Cancel</button>
      <button class="btn" :class="['decline','cancel'].includes(modal)||(modal==='change'&&form.decision==='decline')?'danger solid':'primary'" :disabled="busy">{{uploadPct!==null?'Uploading '+uploadPct+'%…':busy?'Saving…':modalSubmit}}</button></div>
  </form>
  </div>
</div>`;

const component = {
  props: {view:String, fb:Object, csrf:String},
  emits: ['toast', 'fail', 'counts'],
  template: TEMPLATE,
  data: () => ({
    TABS, DAYS, busy:false, uploadPct:null,
    calMode:'month', calDate:'', calFacility:'', cal:{facilities:[], events:[]}, calBusy:false, calSerial:0,
    list:{tab:'new', q:'', facilityId:'', rows:[], total:0, page:1, pageSize:50, busy:false, counts:{}}, listSerial:0,
    peek:{id:null, data:null, tab:'details', busy:false, error:''},
    modal:'', form:{}, modalError:'', settings:{}, settingsError:'', activity:[],
    mail:{}, mailBusy:'', mailResult:null, mailHelp:false, testTo:'', outbox:{rows:[], week:null, retryable:0},
  }),
  computed: {
    roles(){ return this.fb.roles || []; },
    isApprover(){ return this.roles.includes('approver'); },   // only the EA decides (a Super Admin needs the Approver role too)
    canWork(){ return ['staff','suboffice','approver','admin'].some(r => this.roles.includes(r)); },
    canSettings(){ return ['staff','approver','admin'].some(r => this.roles.includes(r)); },
    isAdmin(){ return this.roles.includes('admin'); },
    mailCfg(){ return this.fb.mail || {presets:{}}; },
    publicOpen(){ return (this.fb.settings || {}).public_open === '1'; },
    locations(){ return this.fb.locations || {}; },
    locationText(){ return Object.values(this.locations).join(' and '); },
    facilities(){ return this.fb.facilities || []; },
    activeFacilities(){ return this.facilities.filter(f => +f.IsActive); },
    manageable(){ return this.facilities.filter(f => this.canManage(f)); },
    today(){ return this.fb.today; },
    P(){ return this.peek.data?.request || null; },
    pendingChanges(){ return (this.peek.data?.changes || []).filter(c => c.Status === 'pending'); },
    rateNote(){ return this.P ? (this.facilities.find(f => +f.Id === +this.P.FacilityId)?.RateNote || '') : ''; },
    monthLabel(){ const d = parse(this.calDate); return d ? ['January','February','March','April','May','June','July','August','September','October','November','December'][d.getMonth()]+' '+d.getFullYear() : ''; },
    hours(){
      let lo = 6, hi = 22; const d = this.calDate;
      for (const e of this.cal.events) { const a = parse(e.StartAt), b = parse(e.EndAt);
        if (ymd(a) === d) lo = Math.min(lo, a.getHours()); if (ymd(b) === d) hi = Math.max(hi, b.getMinutes() ? b.getHours()+1 : b.getHours());
        if (ymd(a) < d) lo = Math.min(lo, 0); if (ymd(b) > d) hi = 24; }
      return Array.from({length:hi-lo}, (_, i) => lo+i);
    },
    monthCells(){
      const d = parse(this.calDate); if (!d) return [];
      const first = new Date(d.getFullYear(), d.getMonth(), 1), start = new Date(first.getFullYear(), first.getMonth(), 1-first.getDay()), out = [];
      for (let i = 0; i < 42; i++) {
        const day = new Date(start.getFullYear(), start.getMonth(), start.getDate()+i), key = ymd(day), next = new Date(day.getFullYear(), day.getMonth(), day.getDate()+1);
        const events = this.cal.events.filter(e => (!this.calFacility || +e.FacilityId === +this.calFacility) && parse(e.StartAt) < next && parse(e.EndAt) > day)
          .map(e => ({...e, short:(parse(e.StartAt) >= day ? time12(parse(e.StartAt)) : '…')+' '+(this.calFacility ? '' : e.FacilityName+' · ')+e.EventName, title:this.titleOf(e)}));
        out.push({date:key, day:day.getDate(), inMonth:day.getMonth()===d.getMonth(), events});
      }
      return out;
    },
    actions(){
      const P = this.P; if (!P || !this.canWork) return [];
      const a = [], manage = this.canManage(P), st = P.Status;
      const gov = +P.IsGovernment === 1;
      // Payment first: staff endorse private events for payment → staff record the payment → the EA approves the use.
      if (st === 'new' && !gov && manage) a.push({key:'endorse', label:'Endorse for payment', icon:'coins', cls:'primary', run:()=>this.openModal('endorse', {amount:'', note:''})});
      if (this.isApprover && ((st === 'new' && gov) || st === 'paid')) a.push({key:'approve', label:'Approve', icon:'check', cls:'primary', run:()=>this.openModal('approve', {note:''})});
      if (this.isApprover && ['new','awaiting_payment','paid'].includes(st)) a.push({key:'decline', label:'Decline', icon:'ban', cls:'', run:()=>this.openModal('decline', {note:''})});
      if ((st === 'awaiting_payment' || st === 'lapsed') && manage) a.push({key:'payment', label:'Record payment', icon:'receipt', cls:st==='awaiting_payment'?'primary':'', run:()=>this.openModal('payment', {orNo:'', orDate:this.today, amountPaid:P.AmountCents!==null?(Number(P.AmountCents)/100).toFixed(2):'', acceptShort:false, note:''})});
      if (st === 'awaiting_payment' && manage) a.push({key:'extend', label:'Extend deadline', icon:'clock', cls:'', run:()=>this.openModal('extend', {due:String(P.PayDueAt||'').slice(0,16).replace(' ','T')})});
      if (['new','awaiting_payment','paid','confirmed'].includes(st) && (manage || this.isApprover)) a.push({key:'cancel', label:P.Kind==='block'?'Remove block':'Cancel booking', icon:'trash', cls:'ghost danger', run:()=>this.openModal('cancel', {reason:''})});
      return a;
    },
    audiences(){ return this.fb.audiences || {public:'Open to the public', employees:'PGR employees only (HRMIS sign-in)'}; },
    /** Staff of the location or the approver may correct the type of activity while the booking is not closed. */
    canEditActivity(){ const P = this.P; return !!P && P.Kind === 'request' && (this.isApprover || this.canManage(P)) && ['unverified','new','awaiting_payment','paid','confirmed'].includes(P.Status); },
    activityRouteNote(){
      const P = this.P; if (!P || this.modal !== 'activity') return '';
      const gov = (this.fb.govActivities || []).includes(this.form.activityType), was = +P.IsGovernment === 1;
      if (gov === was) return '';
      if (gov && P.Status === 'awaiting_payment') return 'Government functions do not pay: the payment endorsement is removed and the request goes back to New requests for the EA to approve.';
      if (gov && P.Status === 'new') return 'Government function: no payment — the EA approves it directly.';
      if (!gov && P.Status === 'new') return 'Private event: endorse it for payment before the EA approves it.';
      return 'The booking keeps its current status and payment; only the type is corrected.';
    },
    amountShort(){ const v = Number(String(this.form.amountPaid||'').replace(/[₱,\s]/g,'')); return this.modal === 'payment' && this.P && v > 0 && Math.round(v*100) < Number(this.P.AmountCents); },
    modalTitle(){ return ({approve:'Approve use of the facility', endorse:'Endorse for payment', decline:'Decline request', payment:'Record payment', extend:'Extend payment deadline', cancel:this.P?.Kind==='block'?'Remove block':'Cancel booking',
      change:(this.form.decision==='approve'?'Approve ':'Decline ')+(this.form.kind==='cancel'?'cancellation':'reschedule'), block:'Block schedule', activity:'Change the type of activity', walkin:'Record a request received at the office', facility:this.form.id?'Edit facility':'Add facility'})[this.modal] || ''; },
    modalSubmit(){ return ({approve:'Approve', endorse:'Endorse for payment', decline:'Decline', payment:'Record payment', extend:'Save deadline', cancel:this.P?.Kind==='block'?'Remove block':'Cancel booking', change:this.form.decision==='approve'?'Approve':'Decline', block:'Block', walkin:'Record request', facility:'Save'})[this.modal] || 'Save'; },
  },
  watch: {
    view: { immediate:true, handler(v){ this.enter(v); } },
    'form.start'(v){ if (this.modal && ['block','walkin'].includes(this.modal) && v && (!this.form.end || this.form.end <= v)) { const d = parse(v); d.setHours(d.getHours()+4); this.form.end = ymd(d)+'T'+pad(d.getHours())+':'+pad(d.getMinutes()); } },
  },
  methods: {
    peso, stamp, localStamp,
    tone(e){ return e.Kind === 'block' ? 'blk' : (TONE[e.Status] || ''); },
    canManageLoc(loc){ return this.roles.includes('staff') || this.roles.includes('admin') || (this.roles.includes('suboffice') && loc === 'suboffice'); },
    canManage(f){ return this.canManageLoc(f.Location); },
    titleOf(e){ return (e.Kind==='block'?'Blocked: ':'')+e.EventName+' — '+e.FacilityName+', '+e.When+(e.TrackingNo?' ('+e.TrackingNo+')':'')+' · '+e.StatusLabel; },
    rangeText(a, b){ const x = parse(a), y = parse(b); if (!x || !y) return ''; return ymd(x) === ymd(y) ? MONTHS[x.getMonth()]+' '+x.getDate()+', '+time12(x)+' – '+time12(y) : MONTHS[x.getMonth()]+' '+x.getDate()+', '+time12(x)+' – '+MONTHS[y.getMonth()]+' '+y.getDate()+', '+time12(y); },
    dayLabel(v){ const d = parse(v); return d ? DAYS[d.getDay()]+', '+MONTHS[d.getMonth()]+' '+d.getDate()+', '+d.getFullYear() : ''; },
    dueSoon(v){ const d = parse(v); return d && (d - parse(this.fb.now)) < 6*3600000; },
    tabCount(t){ const c = this.list.counts || {}; return t === 'new' ? c.new : t === 'payment' ? c.payment : t === 'approval' ? c.approval : t === 'changes' ? c.changes : 0; },
    async call(action, {method='GET', params={}, body=null, raw=null} = {}){
      const opts = {method, credentials:'same-origin', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}};
      let url = API+'?'+new URLSearchParams(method === 'GET' || raw ? {action, ...params} : {});
      if (raw) { opts.headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
      else if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:this.csrf, ...body}); }
      const ctl = new AbortController(), timer = setTimeout(() => ctl.abort(), raw ? 120000 : 30000); opts.signal = ctl.signal;
      try {
        const res = await fetch(url, opts);
        if (!(res.headers.get('Content-Type')||'').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP '+res.status+'). Reload OG and try again.'); e.status = res.status; throw e; }
        const out = await res.json();
        if (!res.ok || !out.success) { const e = Error(out.message || 'The request could not be completed.'); e.status = res.status; if (res.status === 401 || res.status === 419) this.$emit('fail', e); throw e; }
        if (out.message && method === 'POST' && !raw) this.$emit('toast', out.message);
        if (method === 'POST' && !raw) window.OGPush?.flush();
        return out.data;
      } catch (e) { if (e.name === 'AbortError') throw Error(method === 'POST' ? 'The server took too long. Refresh to check whether it was saved.' : 'The request timed out. Please try again.'); throw e; }
      finally { clearTimeout(timer); }
    },
    async upload(file, types){
      if (!types.includes(file.type)) throw Error(types.length === 2 ? 'Use a JPG or PNG photo.' : 'Only PDF, JPG and PNG files are accepted.');
      if (file.size > this.fb.maxFileBytes) throw Error('The file is larger than 10 MB.');
      const MIN = 16*1024; let size = Math.min(this.fb.chunkBytes, Number(localStorage.getItem('og.uploadPart')) || this.fb.chunkBytes);
      this.uploadPct = 0;
      try { for (;;) {
        const total = Math.max(1, Math.ceil(file.size/size)), id = uuid();
        try { for (let i = 0; i < total; i++) { await this.call('chunk', {method:'POST', params:{uploadId:id, index:i, total, size:file.size, name:file.name}, raw:file.slice(i*size, (i+1)*size)}); this.uploadPct = Math.round((i+1)*100/total); } return id; }
        catch (e) { if (e.status !== 413 || size <= MIN) throw e; size = Math.max(MIN, Math.floor(Math.min(size, file.size)/2)); this.uploadPct = 0; }
      } } finally { this.uploadPct = null; }
    },
    enter(v){
      if (!this.calDate) this.calDate = this.fb.today;
      if (v === 'fb-calendar') this.loadCal();
      if (['fb-new','fb-payment','fb-approval'].includes(v)) { this.list.tab = {'fb-new':'new', 'fb-payment':'payment', 'fb-approval':'approval'}[v]; this.loadList(1); }
      if (v === 'fb-bookings') { if (['new','payment','approval'].includes(this.list.tab)) this.list.tab = 'confirmed'; this.loadList(1); }
      if (v === 'fb-settings') { this.settings = {...this.fb.settings}; this.settingsError = ''; this.loadActivity(); this.resetMailForm(); this.loadOutbox(); }
      if (v === 'fb-facilities') this.reloadFacilities();
    },
    refreshCurrent(){ this.enter(this.view); this.refreshCounts(); },
    async refreshCounts(){ try { const c = await this.call('counts'); this.$emit('counts', c); } catch {} },
    setMode(m){ this.calMode = m; this.loadCal(); },
    /** one colour per venue, in the order of the facilities list, so venues are told apart in the month */
    venueColor(id){ const P = ['#24457F','#0E6A86','#B45F06','#5B4B8A','#1E7A4C','#B3261E','#7A5C1E','#2F7E8C','#8A3B6B','#4E5D6C'];
      const i = this.activeFacilities.findIndex(f => Number(f.id || f.Id) === Number(id)); return P[(i < 0 ? Number(id) || 0 : i) % P.length]; },
    venueStyle(id){ const c = this.venueColor(id); return {background:c + '1A', color:c, borderLeft:'3px solid ' + c}; },
    goToday(){ this.calDate = this.today; this.loadCal(); },
    shift(n){ const d = parse(this.calDate); if (this.calMode === 'day') d.setDate(d.getDate()+n); else d.setMonth(d.getMonth()+n, 1); this.calDate = ymd(d); this.loadCal(); },
    async loadCal(){
      const d = parse(this.calDate) || parse(this.today); let from, to;
      if (this.calMode === 'day') { from = ymd(d); to = ymd(new Date(d.getFullYear(), d.getMonth(), d.getDate()+1)); }
      else { const first = new Date(d.getFullYear(), d.getMonth(), 1), s = new Date(first.getFullYear(), first.getMonth(), 1-first.getDay()); from = ymd(s); to = ymd(new Date(s.getFullYear(), s.getMonth(), s.getDate()+42)); }
      const serial = ++this.calSerial; this.calBusy = true;
      try { const r = await this.call('calendar', {params:{from, to}}); if (serial === this.calSerial) this.cal = r; }
      catch (e) { if (serial === this.calSerial) this.$emit('fail', e); } finally { if (serial === this.calSerial) this.calBusy = false; }
    },
    dayEvents(fid){
      const d = parse(this.calDate), lo = this.hours[0], span = this.hours.length;
      const s0 = new Date(d.getFullYear(), d.getMonth(), d.getDate(), lo), s1 = new Date(s0.getTime() + span*3600000);
      return this.cal.events.filter(e => +e.FacilityId === +fid && parse(e.StartAt) < s1 && parse(e.EndAt) > s0).map(e => {
        const a = Math.max(parse(e.StartAt), s0), b = Math.min(parse(e.EndAt), s1), total = s1 - s0;
        return {...e, title:this.titleOf(e), label:(e.Kind==='block'?'Blocked · ':'')+e.EventName+' · '+time12(parse(e.StartAt))+'–'+time12(parse(e.EndAt)),
          pos:{left:((a - s0)/total*100)+'%', width:'calc('+((b - a)/total*100)+'% - 2px)'}};
      });
    },
    setTab(t){ this.list.tab = t; this.loadList(1); },
    async loadList(page=1){
      const serial = ++this.listSerial; this.list.busy = true;
      try { const d = await this.call('list', {params:{tab:this.list.tab, q:this.list.q, facilityId:this.list.facilityId, page}}); if (serial !== this.listSerial) return;
        Object.assign(this.list, {rows:d.rows, total:d.total, page:d.page, pageSize:d.pageSize, counts:d.counts}); this.$emit('counts', d.counts); }
      catch (e) { if (serial === this.listSerial) this.$emit('fail', e); } finally { if (serial === this.listSerial) this.list.busy = false; }
    },
    async reloadFacilities(){ try { this.fb.facilities = await this.call('facilities'); } catch (e) { this.$emit('fail', e); } },
    async loadActivity(){ try { this.activity = (await this.call('activity')).rows; } catch (e) { this.$emit('fail', e); } },
    async openPeek(id, tab='details'){
      this.peek = {id, data:null, tab, busy:true, error:''}; document.body.style.overflow = 'hidden';
      try { const d = await this.call('detail', {params:{id}}); if (this.peek.id === id) this.peek.data = d; }
      catch (e) { if (this.peek.id === id) this.peek.error = e.message; } finally { if (this.peek.id === id) this.peek.busy = false; }
    },
    async reloadPeek(){ if (!this.peek.id) return; try { this.peek.data = await this.call('detail', {params:{id:this.peek.id}}); } catch (e) { this.peek.error = e.message; } },
    closePeek(){ this.peek = {id:null, data:null, tab:'details', busy:false, error:''}; if (!this.modal) document.body.style.overflow = ''; },
    openModal(kind, form){ this.modal = kind; this.form = form; this.modalError = ''; document.body.style.overflow = 'hidden'; },
    closeModal(){ if (this.busy) return; this.modal = ''; this.form = {}; if (!this.peek.id) document.body.style.overflow = ''; },
    openBlock(f=null){ const d = this.calMode === 'day' && this.calDate >= this.today ? this.calDate : this.today; this.openModal('block', {facilityId:(f||this.manageable[0]||{}).Id||'', start:d+'T08:00', end:d+'T17:00', title:'', note:''}); },
    openWalkIn(){ const t = parse(this.today); t.setDate(t.getDate()+1); const d = ymd(t);
      this.openModal('walkin', {facilityId:(this.manageable.find(f=>+f.IsActive)||{}).Id||'', activityType:'civic', eventName:'', organization:'', start:d+'T08:00', end:d+'T12:00', attendees:'', contactNo:'', requestedBy:'', email:'', notes:'', file:null}); },
    openFacility(f=null){ const loc = Object.keys(this.locations).find(k => this.canManageLoc(k)) || 'capitol';
      this.openModal('facility', f ? {id:f.Id, name:f.Name, location:f.Location, capacity:f.Capacity??'', bufferMinutes:f.BufferMinutes??0, sortOrder:f.SortOrder??100, description:f.Description||'', amenities:f.Amenities||'', rateNote:f.RateNote||'', isActive:!!+f.IsActive, HasPhoto:f.HasPhoto, removePhoto:false, file:null, audience:f.Audience||'public'}
        : {id:0, name:'', location:loc, capacity:'', bufferMinutes:0, sortOrder:100, description:'', amenities:'', rateNote:'', isActive:true, removePhoto:false, file:null, audience:'public'}); },
    async submitModal(){
      if (this.busy) return; this.busy = true; this.modalError = '';
      const f = this.form, P = this.P, base = P ? {id:P.Id, version:P.VersionNo} : {};
      try {
        switch (this.modal) {
          case 'approve': await this.call('approve', {method:'POST', body:{...base, note:f.note}}); break;
          case 'endorse': await this.call('endorse', {method:'POST', body:{...base, amount:f.amount, note:f.note}}); break;
          case 'decline': await this.call('decline', {method:'POST', body:{...base, note:f.note}}); break;
          case 'payment': await this.call('record_payment', {method:'POST', body:{...base, orNo:f.orNo, orDate:f.orDate, amountPaid:f.amountPaid, acceptShort:!!f.acceptShort, note:f.note}}); break;
          case 'activity': await this.call('set_activity', {method:'POST', body:{...base, activityType:f.activityType, note:f.note}}); break;
          case 'extend':  await this.call('extend_payment', {method:'POST', body:{...base, due:f.due}}); break;
          case 'cancel':  await this.call('cancel', {method:'POST', body:{...base, reason:f.reason}}); break;
          case 'change':  await this.call('decide_change', {method:'POST', body:{changeId:f.changeId, decision:f.decision, note:f.note}}); break;
          case 'block':   { const r = await this.call('block', {method:'POST', body:f}); this.busy = false; this.closeModal(); this.refreshCurrent(); this.openPeek(r.id); return; }
          case 'walkin':  { const {file, ...rest} = f; const uploadId = file ? await this.upload(file, ['application/pdf','image/jpeg','image/png']) : '';
            const r = await this.call('create', {method:'POST', body:{...rest, uploadId}}); this.busy = false; this.closeModal(); this.refreshCurrent(); this.openPeek(r.id); return; }
          case 'facility': { const {file, ...rest} = f; const photoUploadId = file ? await this.upload(file, ['image/jpeg','image/png']) : '';
            await this.call('facility_save', {method:'POST', body:{...rest, photoUploadId}}); await this.reloadFacilities(); break; }
        }
        this.busy = false; this.closeModal(); await this.reloadPeek(); this.refreshCurrent();
      } catch (e) { this.modalError = e.message; if (e.status === 409) this.reloadPeek(); }
      finally { this.busy = false; }
    },
    async attach(e){
      const file = e.target.files[0]; e.target.value = ''; if (!file || this.busy) return; this.busy = true;
      try { const uploadId = await this.upload(file, ['application/pdf','image/jpeg','image/png']); await this.call('attach', {method:'POST', body:{id:this.P.Id, uploadId}}); await this.reloadPeek(); }
      catch (err) { this.peek.error = err.message; } finally { this.busy = false; }
    },
    async resend(){ if (this.busy) return; this.busy = true; try { await this.call('resend', {method:'POST', body:{id:this.P.Id}}); await this.reloadPeek(); } catch (e) { this.peek.error = e.message; } finally { this.busy = false; } },
    togglePublic(){ if (!this.canSettings) return; this.settings.public_open = this.settings.public_open === '1' ? '0' : '1'; },
    resetMailForm(){
      const c = this.mailCfg;
      this.mail = {enabled:!!c.enabled && c.source !== 'none', preset:c.preset || 'gmail', host:c.host || 'smtp.gmail.com', port:c.port || 587, secure:c.secure || 'tls',
        username:c.username || (c.source === 'none' ? 'govromblon@gmail.com' : ''), password:'', from:c.from || (c.source === 'none' ? 'govromblon@gmail.com' : ''),
        from_name:c.from_name || 'Office of the Governor, Romblon', reply_to:c.reply_to || '', bcc:c.bcc || ''};
      this.mailResult = c.password_unreadable ? {ok:false, title:'The saved password can no longer be read.', hint:'connection.php changed since it was saved. Enter the app password again and save.'} : null;
      if (!this.testTo) this.testTo = '';
    },
    applyPreset(k){ const p = (this.mailCfg.presets || {})[k]; if (!p) return; this.mail.preset = k; if (k !== 'other') { this.mail.host = p.host; this.mail.port = p.port; this.mail.secure = p.secure; } if (k === 'gmail' && !this.mail.username) this.mail.username = 'govromblon@gmail.com'; if (!this.mail.from) this.mail.from = this.mail.username; },
    mailBody(){ const m = this.mail; return {enabled:m.enabled, host:m.host, port:m.port, secure:m.secure, username:m.username, password:m.password, from:m.from || m.username, from_name:m.from_name, reply_to:m.reply_to, bcc:m.bcc}; },
    async saveMail(){
      if (this.mailBusy) return; this.mailBusy = 'save'; this.mailResult = null;
      try { const m = await this.call('mail_save', {method:'POST', body:this.mailBody()}); this.fb.mail = m; this.fb.mailOn = m.on; this.resetMailForm(); this.mailResult = {ok:true, title:m.on ? 'Saved. Email is on.' : 'Saved. Email is off — switch “Send emails” on when the test works.'}; }
      catch (e) { this.mailResult = {ok:false, title:'Not saved.', hint:e.message}; } finally { this.mailBusy = ''; }
    },
    async testMail(){
      if (this.mailBusy) return; this.mailBusy = 'test'; this.mailResult = null;
      try {
        const r = await this.call('mail_test', {method:'POST', body:{to:this.testTo, settings:this.mailBody()}});
        if (r.mail) { this.fb.mail = r.mail; this.fb.mailOn = r.mail.on; }
        const keepEnabled = this.mail.enabled; this.resetMailForm(); this.mail.enabled = keepEnabled;
        this.mailResult = r.status === 'sent' ? {ok:true, title:'Test email sent to '+r.to+'.', hint:'Open that inbox (check Spam too). '+(this.fb.mailOn ? 'Email is on.' : 'If it arrived, switch “Send emails” on and press Save.')}
                                              : {ok:false, title:'The test email could not be sent.', hint:r.hint || 'See the technical detail below.', raw:r.error};
        this.loadOutbox();
      } catch (e) { this.mailResult = {ok:false, title:'The test could not run.', hint:e.message}; } finally { this.mailBusy = ''; }
    },
    async retryMail(){ if (this.mailBusy) return; this.mailBusy = 'retry'; try { const r = await this.call('mail_retry', {method:'POST', body:{}}); this.outbox = {rows:r.rows, week:r.week, retryable:r.retryable}; } catch (e) { this.$emit('fail', e); } finally { this.mailBusy = ''; } },
    async loadOutbox(){ try { const r = await this.call('outbox'); this.outbox = {rows:r.rows, week:r.week, retryable:r.retryable}; if (r.mail) { this.fb.mail = r.mail; this.fb.mailOn = r.mail.on; } } catch (e) { this.$emit('fail', e); } },
    scrollToMail(){ const el = document.getElementById('fb-email'); if (el) el.scrollIntoView({behavior:'smooth', block:'start'}); },
    async saveSettings(){
      if (this.busy) return; this.busy = true; this.settingsError = '';
      if (!this.settings.public_open) this.settings.public_open = '0';
      try { const s = await this.call('settings_save', {method:'POST', body:{settings:this.settings}}); this.fb.settings = s; this.settings = {...s}; }
      catch (e) { this.settingsError = e.message; } finally { this.busy = false; }
    },
  },
};

(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('pgr-workspaces', component));
})();
