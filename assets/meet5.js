/*
 * PGR-WORKSPACE v5.0.0 - Meetings for up to 100 people (screen). Vue 3 (global build) + livekit-client 2.x (UMD, assets/vendor).
 * One script for two pages: meet5.php (employees, window.M5.mode = 'employee') and join.php (guests, mode = 'guest').
 * The server (app/meet5.php) decides who may enter and hands out join tickets; this screen never gets admin rights.
 * Chat, raised hands and reactions are LiveKit data messages: shown as text only (never as HTML), never stored.
 */
(() => {
'use strict';
const { createApp, markRaw, nextTick } = Vue;
const LK = window.LivekitClient;
const CFG = window.M5 || {};
const PER_PAGE = 16, BEAT_MS = 15000, WAIT_MS = 3000, CHAT_MAX = 1000;
const EMOJI = ['👍', '👏', '❤️', '😂', '😮'];
const ROLE_LABEL = { host: 'Host', cohost: 'Co-host', guest: 'Guest', employee: '' };

const ICONS = {
  mic: '<path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/>',
  micOff: '<path d="M3 3l18 18M9 9v3a3 3 0 0 0 5.1 2.1M15 9.3V6a3 3 0 0 0-5.7-1.3"/><path d="M19 11a7 7 0 0 1-1.2 3.9M5 11a7 7 0 0 0 11 5.7M12 18v3"/>',
  cam: '<rect x="3" y="6" width="13" height="12" rx="2"/><path d="M16 10l5-3v10l-5-3z"/>',
  camOff: '<path d="M3 3l18 18M16 16H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h1m4 0h4a2 2 0 0 1 2 2v4l5-3v8"/>',
  screen: '<rect x="3" y="4" width="18" height="13" rx="2"/><path d="M8 21h8M12 17v4M9 10l3-3 3 3M12 7v6"/>',
  hand: '<path d="M8 13V5.5a1.5 1.5 0 0 1 3 0V12m0-7V4a1.5 1.5 0 0 1 3 0v8m0-6.5a1.5 1.5 0 0 1 3 0V14a7 7 0 0 1-7 7h-.5a6 6 0 0 1-4.6-2.2L3.5 15a1.5 1.5 0 0 1 2.3-2l2.2 2"/>',
  smile: '<circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01"/>',
  chat: '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.5A8 8 0 1 1 21 12z"/>',
  people: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><circle cx="17" cy="9" r="2.5"/><path d="M17 14a5 5 0 0 1 4.5 5"/>',
  link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
  close: '<path d="M6 6l12 12M18 6L6 18"/>',
  cal: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',   // v5.4.0
  expand: '<path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/>',   // v5.2.0: full screen
  shrink: '<path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/>',
  lock: '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
  phone: '<path d="M3 15.5c5-4 13-4 18 0l-2.5 3-3.5-1.5v-2.5a12 12 0 0 0-6 0V17L5.5 18.5z"/>',
};

/* One video element bound to one LiveKit track: attached when shown, detached when hidden. */
const VideoEl = {
  props: { track: Object },
  template: '<video playsinline muted autoplay></video>',
  mounted() { this.bind(this.track); },
  watch: { track(n, o) { if (o) o.detach(this.$el); this.bind(n); } },
  beforeUnmount() { if (this.track) this.track.detach(this.$el); },
  methods: { bind(t) { if (t) t.attach(this.$el); } },
};
const Icon = { props: { n: String }, template: '<svg class="m5-ic" viewBox="0 0 24 24" aria-hidden="true" v-html="path"></svg>', computed: { path() { return ICONS[this.n] || ''; } } };

const initials = (name) => (String(name || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('') || '?').toUpperCase();
const manila = (s) => {
  if (!s) return '';
  const d = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(s) ? s : String(s).replace(' ', 'T') + 'Z');
  return isNaN(d) ? '' : d.toLocaleString('en-PH', { timeZone: 'Asia/Manila', dateStyle: 'medium', timeStyle: 'short' });
};
const clock = (d) => d.toLocaleTimeString('en-PH', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit' });

const TEMPLATE = `
<div v-if="screen==='room'" class="m5-room">
  <div class="m5-main">
    <div v-if="stage" class="m5-stage"><video-el :track="stage.track"></video-el><span class="m5-tile-name">{{stage.name}} is presenting</span></div>
    <div class="m5-grid" :class="{'with-stage':stage, few:pageTiles.length<=3}">
      <div v-for="t in pageTiles" :key="t.ident" class="m5-tile" :class="{speaking:t.speaking, self:t.local}">
        <video-el v-if="t.cam" :track="t.cam"></video-el>
        <div v-else class="m5-avatar" aria-hidden="true">{{t.initials}}</div>
        <span class="m5-tile-name">{{t.name}}<template v-if="t.local"> (you)</template><template v-if="roleLabel(t.role)"> · {{roleLabel(t.role)}}</template></span>
        <span class="m5-tile-icons">
          <span v-if="hands[t.ident]" class="m5-hand" title="Hand raised"><icon n="hand"></icon><span class="sr-only">Hand raised</span></span>
          <span v-if="t.micOff" title="Microphone off"><icon n="micOff"></icon><span class="sr-only">Microphone off</span></span>
        </span>
        <span v-for="r in reactsFor(t.ident)" :key="r.id" class="m5-react" aria-hidden="true">{{r.e}}</span>
      </div>
    </div>
    <div class="m5-pager" v-if="pages>1">
      <button class="m5-btn sm" :disabled="page<=0" @click="page--">Previous</button>
      <span>Page {{page+1}} of {{pages}}</span>
      <button class="m5-btn sm" :disabled="page>=pages-1" @click="page++">Next</button>
    </div>
  </div>

  <aside v-if="panel" class="m5-side" :aria-label="panel==='chat'?'Chat':'People'">
    <div class="m5-side-head"><h2>{{panel==='chat'?'Chat':'People ('+tiles.length+')'}}</h2>
      <button class="m5-btn sm" @click="panel=''" aria-label="Close panel" title="Close"><icon n="close"></icon></button></div>
    <template v-if="panel==='chat'">
      <div class="m5-side-body" ref="chatBox">
        <p v-if="!chat.length" class="m5-item-sub">Messages are seen only by people in the meeting now. They are not saved.</p>
        <div v-for="m in chat" :key="m.id" class="m5-chat-msg"><span class="m5-chat-who">{{m.who}}</span><span class="m5-chat-time">{{m.at}}</span><div class="m5-chat-text">{{m.text}}</div></div>
      </div>
      <form class="m5-chat-form" @submit.prevent="sendChat">
        <textarea v-model="chatText" rows="2" :maxlength="CHAT_MAX" placeholder="Send a message to everyone" aria-label="Message" @keydown.enter.exact.prevent="sendChat"></textarea>
        <button class="m5-btn primary sm" :disabled="!chatText.trim()">Send</button>
      </form>
    </template>
    <div v-else class="m5-side-body">
      <div v-if="canManage" class="m5-lobby">
        <h3>Waiting to join ({{lobby.length}})</h3>
        <p v-if="!lobby.length" class="m5-item-sub">Nobody is waiting.</p>
        <div v-for="w in lobby" :key="w.ident" class="m5-person"><span class="m5-person-name">{{w.name}}</span><span v-if="w.guest" class="m5-role guest">Guest</span>
          <button class="m5-btn sm primary" @click="decide(w,'admit')">Admit</button><button class="m5-btn sm" @click="decide(w,'deny')">Deny</button></div>
        <button v-if="lobby.length>1" class="m5-btn sm" @click="admitAll">Admit all</button>
        <label class="m5-check" style="margin-top:8px"><input type="checkbox" :checked="locked" @change="setLock($event.target.checked)"> Lock the meeting (nobody new can join)</label>
      </div>
      <div v-for="t in sortedPeople" :key="t.ident" class="m5-person">
        <span class="m5-person-name">{{t.name}}<template v-if="t.local"> (you)</template></span>
        <span v-if="roleLabel(t.role)" class="m5-role" :class="t.role">{{roleLabel(t.role)}}</span>
        <span v-if="hands[t.ident]" class="m5-hand" title="Hand raised"><icon n="hand"></icon></span>
        <span :title="t.micOff?'Microphone off':'Microphone on'"><icon :n="t.micOff?'micOff':'mic'"></icon></span>
        <template v-if="canManage && !t.local && t.role!=='host'">
          <button v-if="!t.micOff" class="m5-btn sm" @click="hostAct('mute',t)" :aria-label="'Mute '+t.name">Mute</button>
          <button v-if="role==='host' && /^u\\d+-/.test(t.ident)" class="m5-btn sm" @click="toggleCohost(t)">{{t.role==='cohost'?'Remove co-host':'Make co-host'}}</button>
          <button class="m5-btn sm danger" @click="hostAct('remove',t)" :aria-label="'Remove '+t.name">Remove</button>
        </template>
      </div>
    </div>
  </aside>

  <div class="m5-bar" role="toolbar" aria-label="Meeting controls">
    <span class="m5-bar-info">{{title}} · {{nowText}}</span>
    <button class="m5-rb" :class="{off:!mic}" :aria-pressed="mic" :aria-label="mic?'Turn off microphone':'Turn on microphone'" :title="mic?'Turn off microphone':'Turn on microphone'" @click="toggleMic"><icon :n="mic?'mic':'micOff'"></icon></button>
    <button class="m5-rb" :class="{off:!cam}" :aria-pressed="cam" :aria-label="cam?'Turn off camera':'Turn on camera'" :title="cam?'Turn off camera':'Turn on camera'" @click="toggleCam"><icon :n="cam?'cam':'camOff'"></icon></button>
    <button class="m5-rb" :class="{on:sharing}" :aria-pressed="sharing" :aria-label="sharing?'Stop presenting':'Present your screen'" :title="sharing?'Stop presenting':'Present your screen'" @click="toggleShare"><icon n="screen"></icon></button>
    <button class="m5-rb" :class="{on:hands[ident]}" :aria-pressed="!!hands[ident]" :aria-label="hands[ident]?'Lower hand':'Raise hand'" :title="hands[ident]?'Lower hand':'Raise hand'" @click="toggleHand"><icon n="hand"></icon></button>
    <span style="position:relative"><button class="m5-rb" :aria-expanded="reactOpen" aria-label="Send a reaction" title="Send a reaction" @click="reactOpen=!reactOpen"><icon n="smile"></icon></button>
      <span v-if="reactOpen" class="m5-pop"><button v-for="e in EMOJI" :key="e" @click="react(e)" :aria-label="'React '+e">{{e}}</button></span></span>
    <button class="m5-rb" :class="{on:panel==='chat'}" :aria-pressed="panel==='chat'" aria-label="Chat" title="Chat" @click="openPanel('chat')"><icon n="chat"></icon><span v-if="unread" class="m5-badge">{{unread>9?'9+':unread}}</span></button>
    <button class="m5-rb" :class="{on:panel==='people'}" :aria-pressed="panel==='people'" aria-label="People" title="People" @click="openPanel('people')"><icon n="people"></icon><span v-if="canManage && lobby.length" class="m5-badge">{{lobby.length}}</span></button>
    <button class="m5-rb" aria-label="Copy invite link" title="Copy invite link" @click="copyLink(code)"><icon n="link"></icon></button>
    <button v-if="fsOk" class="m5-rb" :class="{on:full}" :aria-pressed="full" :aria-label="full?'Exit full screen':'Full screen'" :title="full?'Exit full screen (Esc)':'Full screen'" @click="toggleFull"><icon :n="full?'shrink':'expand'"></icon></button>
<button class="m5-rb leave" @click="leave()">Leave</button>
    <button v-if="role==='host'" class="m5-rb leave" @click="endAll">End for all</button>
  </div>
</div>

<div v-else class="m5-wrap">
  <div class="m5-top"><a v-if="mode==='employee' && !embed" href="./">‹ Back to Workspace</a><h1>Meetings</h1></div>

  <div v-if="screen==='loading'" class="m5-center"><div class="m5-spinner"></div></div>

  <template v-else-if="screen==='home'">
    <div v-if="created" class="m5-card m5-done" style="margin-bottom:16px">
      <h2>{{created.title}} is ready</h2>
      <p v-if="created.dates">{{created.dates === 1 ? 'Scheduled.' : 'Scheduled for ' + created.dates + ' dates.'}} <template v-if="created.invited">Invitations are going out to {{created.invited}} {{created.invited === 1 ? 'person' : 'people'}}.</template></p>
      <p v-else>Share this link. People outside PGR can use it to ask to join.</p>
      <div class="m5-link-box"><input readonly :value="linkFor(created.code)" aria-label="Invite link" @focus="$event.target.select()"><button class="m5-btn" @click="copyLink(created.code)">Copy link</button></div>
      <p v-if="!created.dates" style="margin-top:12px"><button class="m5-btn primary" @click="joinCode(created.code)">Join now</button></p>
    </div>
    <div class="m5-actions-row">
      <button class="m5-btn primary" @click="openSchedule(null)"><icon n="cal"></icon>Schedule a meeting</button>
    </div>
    <div class="m5-cols">
      <form class="m5-card" @submit.prevent="create">
        <h2>Start a meeting now</h2><p>Up to 100 people. It stays open for 24 hours.</p>
        <label class="m5-field"><span>Title</span><input v-model="form.title" maxlength="120" placeholder="e.g. Quick check-in"></label>
        <label class="m5-field"><span>Passcode for guests (optional)</span><input v-model="form.passcode" maxlength="32" autocomplete="off"></label>
        <label class="m5-check"><input type="checkbox" v-model="form.guests"> Allow guests from outside PGR</label>
        <label class="m5-check" style="margin-top:8px"><input type="checkbox" v-model="form.autoAdmit"> Let people join without waiting</label>
        <p style="margin-top:12px"><button class="m5-btn primary" :disabled="busy">Start meeting</button></p>
      </form>
      <form class="m5-card" @submit.prevent="joinCode(codeIn)">
        <h2>Join with a code</h2><p>Type the code you were given, like ABCD-EFGH-JKMN.</p>
        <label class="m5-field"><span>Meeting code</span><input v-model="codeIn" maxlength="20" autocomplete="off" required></label>
        <button class="m5-btn primary" :disabled="busy">Join</button>
      </form>
    </div>
    <div class="m5-card" style="margin-top:16px">
      <h2>Upcoming</h2>
      <p v-if="!rooms.length" class="m5-item-sub">Nothing scheduled. Meetings you host or are invited to appear here.</p>
      <section v-for="g in upcomingGroups" :key="g.label" class="m5-day">
        <h3 class="m5-day-label">{{g.label}}</h3>
        <ul class="m5-list"><li v-for="r in g.items" :key="r.code + (r.occurrenceId || '')" class="m5-item">
          <div class="m5-item-main"><div class="m5-item-title">{{r.title}}</div>
            <div class="m5-item-sub">{{r.scheduled ? r.when : 'Open now'}}<template v-if="r.repeat"> · {{r.repeat}}</template></div>
            <div class="m5-item-sub">{{r.code}}<template v-if="!r.host"> · host: {{r.hostName}}</template><template v-if="r.here"> · {{r.here}} in the meeting</template><template v-if="r.passcode"> · passcode</template><template v-if="!r.guests"> · employees only</template><template v-if="!r.autoAdmit"> · waiting room</template></div></div>
          <div class="m5-item-actions">
            <button class="m5-btn sm" @click="copyInvite(r)">Copy invitation</button>
            <button v-if="r.host && r.scheduled" class="m5-btn sm" @click="openSchedule(r)">Edit</button>
            <button v-if="r.host && r.scheduled" class="m5-btn sm" @click="cancelFor = r">Cancel</button>
            <button class="m5-btn sm primary" :disabled="busy || !r.canJoin" :title="r.canJoin ? '' : 'Opens 15 minutes before it starts'" @click="joinCode(r.code)">Join</button>
          </div>
          <div v-if="cancelFor === r" class="m5-confirm" role="group" :aria-label="'Cancel ' + r.title">
            <p>Cancel <strong>{{r.title}}</strong>? Everyone invited gets an email and the date leaves their calendar.</p>
            <button v-if="r.repeat" class="m5-btn sm danger" :disabled="busy" @click="cancelMeeting(r, true)">Cancel this date ({{r.when}})</button>
            <button class="m5-btn sm danger" :disabled="busy" @click="cancelMeeting(r, false)">{{r.repeat ? 'Cancel all dates' : 'Cancel the meeting'}}</button>
            <button class="m5-btn sm" @click="cancelFor = null">Keep it</button>
          </div>
        </li></ul>
      </section>
    </div>
  </template>

  <form v-else-if="screen==='schedule'" class="m5-card m5-sched" @submit.prevent="saveSchedule">
    <h2>{{sched.code ? 'Edit meeting' : 'Schedule a meeting'}}</h2>
    <fieldset v-if="sched.code && sched.repeatKindStart > 0 && sched.occurrence" class="m5-scope">
      <legend>Change</legend>
      <label class="m5-check"><input type="radio" value="S" v-model="sched.scope" @change="scopeChanged"> All dates</label>
      <label class="m5-check"><input type="radio" value="O" v-model="sched.scope" @change="scopeChanged"> Only {{sched.occurrence.when}}</label>
    </fieldset>
    <label class="m5-field"><span>Title</span><input v-model="sched.title" maxlength="120" required placeholder="e.g. Provincial Development Council"></label>
    <div class="m5-row3">
      <label class="m5-field"><span>Date</span><input type="date" v-model="sched.date" required></label>
      <label class="m5-field"><span>Start</span><input type="time" v-model="sched.time" required></label>
      <label class="m5-field"><span>Duration</span><select v-model.number="sched.duration"><option v-for="d in DURATIONS" :key="d" :value="d">{{durText(d)}}</option></select></label>
    </div>
    <template v-if="sched.scope === 'S'">
      <label class="m5-field"><span>Repeat</span><select v-model.number="sched.repeat.kind"><option :value="0">Does not repeat</option><option :value="1">Every day</option><option :value="2">Every week</option><option :value="3">Every month</option></select></label>
      <div v-if="sched.repeat.kind === 2" class="m5-days" role="group" aria-label="Days of the week">
        <button v-for="d in WEEKDAYS" :key="d.bit" type="button" class="m5-day-btn" :aria-pressed="(sched.repeat.days & d.bit) ? 'true' : 'false'" @click="sched.repeat.days ^= d.bit">{{d.short}}</button>
      </div>
      <label v-if="sched.repeat.kind === 3" class="m5-field"><span>Day of the month</span><input type="number" min="1" max="31" v-model.number="sched.repeat.monthDay"></label>
      <div v-if="sched.repeat.kind > 0" class="m5-ends">
        <span class="m5-ends-label">Ends</span>
        <label class="m5-check"><input type="radio" value="count" v-model="sched.repeat.ends"> after <input type="number" min="1" max="50" v-model.number="sched.repeat.count" class="m5-num" aria-label="Number of times"> times</label>
        <label class="m5-check"><input type="radio" value="until" v-model="sched.repeat.ends"> on <input type="date" v-model="sched.repeat.until" class="m5-date" aria-label="Last date"></label>
      </div>
      <p v-if="ruleText" class="m5-item-sub">{{ruleText}}. At most 50 dates, within one year.</p>
    </template>
    <label class="m5-field"><span>Agenda (optional)</span><textarea v-model="sched.agenda" rows="3" maxlength="2000"></textarea></label>
    <div class="m5-row2">
      <label class="m5-field"><span>Passcode for guests (optional)</span><input v-model="sched.passcode" maxlength="32" autocomplete="off" @input="sched.passcodeChanged = true"></label>
      <div>
        <label class="m5-check"><input type="checkbox" v-model="sched.guests"> Allow guests from outside PGR</label>
        <label class="m5-check" style="margin-top:8px"><input type="checkbox" v-model="sched.autoAdmit"> Let people join without waiting</label>
      </div>
    </div>

    <h3 class="m5-sub-h">Invite people</h3>
    <label class="m5-field"><span>Employees</span><input v-model="peopleQ" @input="searchPeople" placeholder="Type a name or an office" autocomplete="off" aria-describedby="m5-people-hint"></label>
    <p id="m5-people-hint" class="m5-item-sub">They get an email from their HRMIS address and see the meeting in Workspace.</p>
    <ul v-if="people.length" class="m5-pick" aria-label="Employees found">
      <li v-for="p in people" :key="p.id"><button type="button" class="m5-pick-btn" @click="addPerson(p)"><strong>{{p.name}}</strong> <span>{{p.office}}<template v-if="p.position"> · {{p.position}}</template></span></button></li>
    </ul>
    <div v-if="sched.employees.length" class="m5-chips">
      <span v-for="p in sched.employees" :key="p.id" class="m5-chip">{{p.name}}<template v-if="p.hasEmail === false"> (no email on file)</template>
        <button type="button" :aria-label="'Remove ' + p.name" @click="removePerson(p)">×</button></span>
    </div>
    <label class="m5-field"><span>People outside PGR (email addresses)</span><textarea v-model="sched.outside" rows="2" placeholder="name@example.com, other@example.com"></textarea></label>
    <p class="m5-item-sub">They get the guest link<template v-if="sched.passcode"> and the passcode</template>.</p>

    <div v-if="sched.invitees.length" class="m5-inv">
      <h3 class="m5-sub-h">Invitations sent</h3>
      <ul class="m5-list"><li v-for="i in sched.invitees" :key="i.id" class="m5-item">
        <div class="m5-item-main"><div class="m5-item-title">{{i.name}}</div><div class="m5-item-sub">{{i.email}} · {{statusText(i)}}</div></div>
        <div class="m5-item-actions"><button type="button" class="m5-btn sm" :disabled="busy" @click="resend(i)">Resend</button></div>
      </li></ul>
    </div>

    <p class="m5-form-actions">
      <button type="button" class="m5-btn" @click="goHome">Back</button>
      <button class="m5-btn primary" :disabled="busy">{{sched.code ? 'Save changes' : 'Schedule meeting'}}</button>
    </p>
  </form>

  <div v-else-if="screen==='guest'" class="m5-card" style="max-width:480px;margin:0 auto">
    <h2>{{info.title || 'Meeting'}}</h2>
    <p v-if="info.startsAt">Starts {{fmt(info.startsAt)}}<template v-if="!info.open && !info.ended"> Â· you can join from 15 minutes before</template></p>
    <div v-if="info.ended" class="m5-msg warn">This meeting has ended.</div>
    <div v-else-if="!info.guests" class="m5-msg warn">This meeting is for PGR employees only. Sign in to PGR-WORKSPACE to join.</div>
    <form v-else @submit.prevent="knock">
      <label class="m5-field"><span>Your name</span><input v-model="gname" maxlength="60" autocomplete="name" required></label>
      <label v-if="info.passcode" class="m5-field"><span>Passcode</span><input v-model="gpass" maxlength="32" autocomplete="off" required></label>
      <p class="m5-item-sub">The host will see your name and decide whether to let you in.</p>
      <button class="m5-btn primary" :disabled="busy">Ask to join</button>
    </form>
  </div>

  <div v-else-if="screen==='waiting'" class="m5-center">
    <div class="m5-spinner"></div>
    <h2>{{waitText}}</h2>
    <p>{{title}}</p>
    <button class="m5-btn" @click="leave('You left the meeting.')">Cancel</button>
  </div>

  <div v-else-if="screen==='prejoin'" class="m5-pre">
    <div><div class="m5-pre-video"><video-el v-if="preTrack" :track="preTrack"></video-el><div v-else class="m5-pre-off"><span class="m5-avatar">{{initials(myName)}}</span></div></div>
      <div class="m5-pre-tools">
        <button class="m5-btn" :aria-pressed="preMic" @click="preMic=!preMic"><icon :n="preMic?'mic':'micOff'"></icon>{{preMic?'Microphone on':'Microphone off'}}</button>
        <button class="m5-btn" :aria-pressed="preCam" @click="togglePreCam"><icon :n="preCam?'cam':'camOff'"></icon>{{preCam?'Camera on':'Camera off'}}</button>
      </div></div>
    <div class="m5-card"><h2>{{title}}</h2><p>You are joining as <strong>{{myName}}</strong>.</p>
      <p v-if="deviceError" class="m5-msg warn">{{deviceError}}</p>
      <button class="m5-btn primary" :disabled="busy" @click="enter">Join now</button></div>
  </div>

  <div v-else-if="screen==='ended'" class="m5-center">
    <h2>{{endedText}}</h2>
    <p v-if="mode==='employee'"><button class="m5-btn primary" @click="goHome">Back to Meetings</button></p>
    <p v-else>You can close this page.</p>
  </div>
</div>
<div v-if="toast" class="m5-toast" role="status">{{toast}}</div>`;

createApp({
  components: { VideoEl, Icon },
  template: TEMPLATE,
  data: () => ({
    mode: CFG.mode === 'guest' ? 'guest' : 'employee', embed: !!CFG.embed, full: false, fsOk: !!(document.fullscreenEnabled || document.webkitFullscreenEnabled), screen: 'loading', busy: false, toast: '', toastTimer: 0,
    rooms: [], form: { title: '', passcode: '', guests: true, autoAdmit: true }, created: null, codeIn: '',
    sched: null, people: [], peopleQ: '', cancelFor: null, DURATIONS: [15, 30, 45, 60, 90, 120, 180, 240],   // v5.4.0
    WEEKDAYS: [{ bit: 1, short: 'Mon', name: 'Monday' }, { bit: 2, short: 'Tue', name: 'Tuesday' }, { bit: 4, short: 'Wed', name: 'Wednesday' }, { bit: 8, short: 'Thu', name: 'Thursday' }, { bit: 16, short: 'Fri', name: 'Friday' }, { bit: 32, short: 'Sat', name: 'Saturday' }, { bit: 64, short: 'Sun', name: 'Sunday' }],
    info: {}, gname: '', gpass: '', secret: '',
    code: '', ident: '', role: '', title: '', locked: false, lobby: [], waitText: '', endedText: '',
    preMic: true, preCam: true, preTrack: null, deviceError: '',
    tiles: [], page: 0, hands: {}, reacts: [], reactOpen: false, lastSpoke: {},
    chat: [], chatText: '', unread: 0, panel: '', mic: false, cam: false, sharing: false, nowText: '',
    EMOJI, CHAT_MAX,
  }),
  computed: {
    canManage() { return this.role === 'host' || this.role === 'cohost'; },
    ruleText() {   // v5.4.0: the same words as the server (meet5_sched.php m5s_rule_text)
      const s = this.sched; if (!s || !s.repeat || !s.repeat.kind) return '';
      const names = this.WEEKDAYS.filter(d => s.repeat.days & d.bit).map(d => d.name);
      let t = s.repeat.kind === 1 ? 'Every day' : s.repeat.kind === 2 ? 'Every ' + (names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1] : (names[0] || 'week')) : 'Every month on day ' + s.repeat.monthDay;
      if (s.repeat.ends === 'until' && s.repeat.until) t += ', until ' + s.repeat.until; else if (s.repeat.ends === 'count') t += ', ' + s.repeat.count + ' times';
      return t;
    },
    upcomingGroups() {   // v5.4.0: Today / Tomorrow / date (Manila)
      const key = (d) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }).format(d);
      const fmt = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', weekday: 'short', month: 'short', day: 'numeric' });
      const today = key(new Date()), tomorrow = key(new Date(Date.now() + 86400000)), groups = [];
      const at = (r) => r.scheduled ? (this.toDate(r.startsAt) || 0).valueOf() : 0;   // open-now meetings first, then by start
      for (const r of [...this.rooms].sort((a, b) => at(a) - at(b))) {
        const d = this.toDate(r.startsAt || r.createdAt); const k = d ? key(d) : '';
        const label = !r.scheduled ? 'Open now' : k === today ? 'Today' : k === tomorrow ? 'Tomorrow' : (d ? fmt.format(d) : '');
        let g = groups.find(x => x.label === label); if (!g) groups.push(g = { label, items: [] }); g.items.push(r);
      }
      return groups;
    },
    myName() { return this.mode === 'employee' ? (CFG.me || 'You') : (this.gname || 'Guest'); },
    stage() {
      for (const t of this.tiles) if (t.screen) return { track: t.screen, name: t.local ? 'You' : t.name };
      return null;
    },
    ordered() {
      const ls = this.lastSpoke;
      return [...this.tiles].sort((a, b) => (b.local - a.local) || ((ls[b.ident] || 0) - (ls[a.ident] || 0)) || a.name.localeCompare(b.name));
    },
    pages() { return Math.max(1, Math.ceil(this.tiles.length / PER_PAGE)); },
    pageTiles() { const p = Math.min(this.page, this.pages - 1); return this.ordered.slice(p * PER_PAGE, p * PER_PAGE + PER_PAGE); },
    sortedPeople() { const rank = { host: 0, cohost: 1, employee: 2, guest: 3 }; return [...this.tiles].sort((a, b) => (rank[a.role] - rank[b.role]) || a.name.localeCompare(b.name)); },
  },
  methods: {
    initials, fmt: manila,
    roleLabel(r) { return ROLE_LABEL[r] || ''; },
    say(msg) { this.toast = msg; clearTimeout(this.toastTimer); this.toastTimer = setTimeout(() => { this.toast = ''; }, 4000); },
    linkFor(code) { return location.origin + (CFG.base || '/') + 'join.php?c=' + encodeURIComponent(code); },
    async copyLink(code) {
      const l = this.linkFor(code);
      try { await navigator.clipboard.writeText(l); this.say('Invite link copied.'); } catch { this.say(l); }
    },

    /* ---------------- server */
    async api(a, body = {}) {
      const guest = this.mode === 'guest';
      const res = await fetch((CFG.base || '/') + (guest ? 'meet5_guest_api.php' : 'meet5_api.php'), {
        method: 'POST', credentials: guest ? 'omit' : 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(guest ? { a, ...body } : { a, csrf: CFG.csrf, ...body }) });
      let j = null; try { j = await res.json(); } catch { /* not JSON */ }
      if (!res.ok || !j || !j.success) { const e = new Error((j && j.message) || 'The meeting server did not answer. Try again.'); e.status = res.status; throw e; }
      return j.data;
    },
    async loadRooms() {
      const res = await fetch((CFG.base || '/') + 'meet5_api.php', { credentials: 'same-origin' });
      const j = await res.json().catch(() => null);
      if (!res.ok || !j || !j.success) throw new Error((j && j.message) || 'Meetings could not be loaded.');
      this.rooms = j.data.rooms || [];
    },
    /** Asks the server where this person stands (and keeps their place). Guests: status; employees: beat. */
    async poll() { return this.mode === 'guest' ? this.api('status', { code: this.code, ident: this.ident, secret: this.secret }) : this.api('beat', { code: this.code, ident: this.ident }); },
    apply(ans) {
      this.code = ans.code; this.ident = ans.ident; this.role = ans.role; this.title = ans.title; this.locked = !!ans.locked;
      if (Array.isArray(ans.lobby)) this.lobby = ans.lobby;
    },

    /* ---------------- employees: home */
    async create() {
      this.busy = true;
      try {
        this.created = await this.api('create', { title: this.form.title, passcode: this.form.passcode, noGuests: !this.form.guests, autoAdmit: !!this.form.autoAdmit });
        this.form = { title: '', passcode: '', guests: true, autoAdmit: true };
        await this.loadRooms();
      } catch (e) { this.say(e.message); } finally { this.busy = false; }
    },
    async joinCode(code) {
      if (!code) return;
      this.busy = true;
      try {
        const ans = await this.api('join', { code });
        this.apply(ans);
        history.replaceState(null, '', '?c=' + encodeURIComponent(ans.code));
        const r = this.rooms.find(x => x.code === ans.code);
        if (r && r.here > 25) { this.preMic = false; this.preCam = false; }
        this.route(ans);
      } catch (e) { this.say(e.message); } finally { this.busy = false; }
    },
    goHome() { history.replaceState(null, '', location.pathname); this.created = null; this.cancelFor = null; this.screen = 'home'; this.loadRooms().catch(e => this.say(e.message)); },

    /* ---------------- v5.4.0: scheduling, invitations */
    toDate(s) { if (!s) return null; const t = String(s).replace(' ', 'T'); return new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(t) ? t : t + 'Z'); },
    durText(m) { return m < 60 ? m + ' minutes' : (m % 60 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : (m / 60) + (m === 60 ? ' hour' : ' hours')); },
    blankSched() {
      const n = new Date(Date.now() + 60 * 60 * 1000);
      const p = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(n);
      const g = (t) => (p.find(x => x.type === t) || {}).value || '';
      return { code: '', scope: 'S', occurrence: null, repeatKindStart: 0, title: '', date: g('year') + '-' + g('month') + '-' + g('day'), time: g('hour') + ':00', duration: 60,
        repeat: { kind: 0, days: 0, monthDay: Number(g('day')) || 1, ends: 'count', count: 10, until: '' }, agenda: '', passcode: '', passcodeChanged: false,
        guests: true, autoAdmit: true, employees: [], outside: '', invitees: [] };
    },
    async openSchedule(r) {
      this.cancelFor = null; this.people = []; this.peopleQ = '';
      if (!r) { this.sched = this.blankSched(); this.screen = 'schedule'; return; }
      this.busy = true;
      try {
        const d = await this.api('detail', { code: r.code });
        const s = this.blankSched();
        Object.assign(s, { code: d.code, title: d.title, agenda: d.agenda || '', duration: d.duration, guests: !!d.guests, autoAdmit: !!d.autoAdmit,
          date: d.date || s.date, time: d.time || s.time, passcode: d.passcodeText || '', invitees: d.invitees || [], repeatKindStart: d.repeat.kind });
        s.repeat = { kind: d.repeat.kind, days: d.repeat.days || 0, monthDay: d.repeat.monthDay || s.repeat.monthDay, ends: d.repeat.until ? 'until' : 'count', count: d.repeat.count || 10, until: d.repeat.until || '' };
        const emp = {}; const out = [];
        for (const i of s.invitees) { if (i.outside) out.push(i.email); else if (i.userId) emp[i.userId] = { id: i.userId, name: i.name, hasEmail: true }; }
        s.employees = Object.values(emp); s.outside = out.join(', ');
        if (r.occurrenceId && d.repeat.kind > 0) {
          const o = (d.dates || []).find(x => x.id === r.occurrenceId);
          if (o) { const l = this.manila(o.start); s.occurrence = { id: o.id, when: o.text, date: l.date, time: l.time }; }
        }
        s.anchor = { date: s.date, time: s.time }; this.sched = s; this.screen = 'schedule';
      } catch (e) { this.say(e.message); } finally { this.busy = false; }
    },
    /** UTC 'Y-m-d H:i:s' -> Manila date and time for the form */
    manila(utc) {
      const p = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(this.toDate(utc));
      const g = (t) => (p.find(x => x.type === t) || {}).value || '';
      return { date: g('year') + '-' + g('month') + '-' + g('day'), time: g('hour') + ':' + g('minute') };
    },
    /** Only this date: the form shows (and changes) that date's own day and time; all dates: the series' first date */
    scopeChanged() {
      const s = this.sched, src = s.scope === 'O' ? s.occurrence : s.anchor;
      if (src) { s.date = src.date; s.time = src.time; }
    },
    schedPayload() {
      const s = this.sched;
      const outside = s.outside.split(/[\s,;]+/).map(x => x.trim()).filter(Boolean);
      const bad = outside.find(x => !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(x));
      if (bad) throw new Error('Check this email address: ' + bad);
      let date = s.date, time = s.time;
      if (s.scope === 'O' && s.occurrence) { /* one date: the form's date and time are that date's new time */ }
      return { code: s.code || undefined, scope: s.scope, occurrenceId: s.scope === 'O' && s.occurrence ? s.occurrence.id : undefined,
        title: s.title.trim(), date, time, duration: s.duration, agenda: s.agenda,
        repeat: { kind: s.repeat.kind, days: s.repeat.days, monthDay: s.repeat.monthDay, until: s.repeat.kind > 0 && s.repeat.ends === 'until' ? s.repeat.until : '', count: s.repeat.ends === 'count' ? s.repeat.count : 0 },
        passcode: s.passcode, passcodeChanged: !s.code || s.passcodeChanged, guests: s.guests, autoAdmit: s.autoAdmit,
        invitees: [...s.employees.map(p => ({ userId: p.id })), ...outside.map(e => ({ email: e }))] };
    },
    async saveSchedule() {
      if (this.sched.repeat.kind === 2 && !this.sched.repeat.days && this.sched.scope === 'S') { this.say('Choose at least one day of the week.'); return; }
      this.busy = true;
      try {
        const body = this.schedPayload();
        if (this.sched.code) {
          const r = await this.api('update', body);
          this.say(r.changed.length || r.added || r.removed ? 'Saved. Everyone invited gets the update.' : 'Saved. Nothing had changed.');
          this.created = null;
        } else {
          this.created = await this.api('schedule', body);
        }
        this.sched = this.blankSched(); this.screen = 'home'; await this.loadRooms();
      } catch (e) { this.say(e.message); } finally { this.busy = false; }
    },
    async cancelMeeting(r, oneDate) {
      this.busy = true;
      try {
        await this.api('cancel', { code: r.code, occurrenceId: oneDate ? r.occurrenceId : undefined });
        this.cancelFor = null; this.say(oneDate ? 'That date was cancelled. Everyone invited gets an email.' : 'The meeting was cancelled. Everyone invited gets an email.');
        await this.loadRooms();
      } catch (e) { this.say(e.message); } finally { this.busy = false; }
    },
    searchPeople() {
      clearTimeout(this.peopleTimer);
      const q = this.peopleQ.trim();
      if (q.length < 2) { this.people = []; return; }
      this.peopleTimer = setTimeout(async () => {
        try { const d = await this.api('people', { q }); if (this.peopleQ.trim() === q) this.people = (d.people || []).filter(p => !this.sched.employees.some(x => x.id === p.id)); }
        catch (e) { this.say(e.message); }
      }, 300);
    },
    addPerson(p) {
      if (!this.sched.employees.some(x => x.id === p.id)) this.sched.employees.push({ id: p.id, name: p.name, hasEmail: p.hasEmail });
      this.people = this.people.filter(x => x.id !== p.id);
    },
    removePerson(p) { this.sched.employees = this.sched.employees.filter(x => x.id !== p.id); },
    statusText(i) { return ({ sent: 'invitation sent', waiting: 'invitation going out', sending: 'invitation going out', failed: 'not delivered: ' + (i.error || 'try Resend'), none: 'no email yet' })[i.status] || i.status; },
    async resend(i) {
      this.busy = true;
      try { await this.api('resend', { code: this.sched.code, inviteeId: i.id }); i.status = 'waiting'; this.say('The invitation is going out again to ' + i.email + '.'); }
      catch (e) { this.say(e.message); } finally { this.busy = false; }
    },
    workspaceLink(code) { return location.origin + (CFG.base || '/') + '#meetings/' + encodeURIComponent(code); },
    async copyInvite(r) {
      let pass = '';
      if (r.host && r.passcode) { try { pass = (await this.api('detail', { code: r.code })).passcodeText || ''; } catch { /* without it */ } }
      const lines = [CFG.me + ' invites you to a meeting on PGR-WORKSPACE.', '', 'Meeting: ' + r.title];
      if (r.scheduled) lines.push('When: ' + r.when);
      if (r.repeat) lines.push('Repeats: ' + r.repeat);
      lines.push('Meeting code: ' + r.code, '', 'Employees (signed in to Workspace): ' + this.workspaceLink(r.code));
      if (r.guests) { lines.push('Guests: ' + this.linkFor(r.code)); if (pass) lines.push('Passcode: ' + pass); }
      const t = lines.join('\n');
      try { await navigator.clipboard.writeText(t); this.say('Invitation copied.'); } catch { this.say('Copy did not work in this browser.'); }
    },

    /* ---------------- guests */
    async knock() {
      this.busy = true;
      try {
        const ans = await this.api('knock', { code: this.info.code, name: this.gname.trim(), passcode: this.gpass });
        this.code = this.info.code; this.ident = ans.ident; this.secret = ans.secret; this.title = ans.title;
        try { sessionStorage.setItem('m5g-' + this.code, JSON.stringify({ ident: ans.ident, secret: ans.secret, name: this.gname.trim() })); } catch { /* private mode */ }
        this.route({ state: 'waiting' });
      } catch (e) { this.say(e.message); } finally { this.busy = false; }
    },

    /* ---------------- lobby (waiting) */
    route(ans) {
      if (ans.state === 'admitted') return this.toPrejoin();
      if (ans.state === 'waiting' || ans.state === 'full') {
        this.waitText = ans.state === 'full' ? 'The meeting is full. You will get in when someone leaves.' : 'Waiting for the host to let you in';
        this.screen = 'waiting'; this.startWait(); return;
      }
      this.end(ans.state === 'denied' ? 'The host did not let you in.' : ans.state === 'removed' ? 'You were removed from the meeting.' : 'You left the meeting.');
    },
    startWait() {
      clearInterval(this.waitTimer);
      this.waitTimer = setInterval(async () => {
        try { const ans = await this.poll(); this.apply(ans); if (ans.state !== 'waiting' && ans.state !== 'full') { clearInterval(this.waitTimer); this.route(ans); } else this.waitText = ans.state === 'full' ? 'The meeting is full. You will get in when someone leaves.' : 'Waiting for the host to let you in'; }
        catch (e) { if (e.status === 410 || e.status === 404) { clearInterval(this.waitTimer); this.end(e.message); } }
      }, WAIT_MS);
    },

    /* ---------------- before entering */
    async toPrejoin() {
      clearInterval(this.waitTimer);
      this.screen = 'prejoin';
      if (this.preCam) await this.startPreview();
    },
    async startPreview() {
      this.deviceError = '';
      try { this.preTrack = markRaw(await LK.createLocalVideoTrack({ resolution: LK.VideoPresets.h540.resolution })); }
      catch { this.preCam = false; this.deviceError = 'The camera could not be opened. Check that no other app is using it and that this site may use the camera.'; }
    },
    stopPreview() { if (this.preTrack) { this.preTrack.stop(); this.preTrack = null; } },
    async togglePreCam() { this.preCam = !this.preCam; if (this.preCam) await this.startPreview(); else this.stopPreview(); },

    /* ---------------- the meeting */
    async enter() {
      this.goFull();   // v5.2.0: like Zoom, the meeting opens in full screen (browsers allow it only during the Join click)
      this.busy = true;
      try {
        const ans = await this.poll();   // a fresh ticket
        this.apply(ans);
        if (ans.state !== 'admitted' || !ans.token) { this.route(ans); return; }
        this.stopPreview();
        const room = markRaw(new LK.Room({ adaptiveStream: true, dynacast: true, videoCaptureDefaults: { resolution: LK.VideoPresets.h540.resolution } }));
        this.room = room;
        this.wire(room);
        await room.connect(ans.url, ans.token);
        try { await room.startAudio(); } catch { /* the page asks for a tap if the browser blocks sound */ }
        this.screen = 'room';
        this.refresh();
        await this.setMic(this.preMic); await this.setCam(this.preCam);
        this.beatTimer = setInterval(() => this.beat(), BEAT_MS);
        this.clockTimer = setInterval(() => { this.nowText = clock(new Date()); }, 30000); this.nowText = clock(new Date());
      } catch (e) { this.say(e.message || 'Could not connect to the meeting.'); } finally { this.busy = false; }
    },
    wire(room) {
      const E = LK.RoomEvent, again = () => this.refresh();
      [E.ParticipantConnected, E.ParticipantDisconnected, E.TrackSubscribed, E.TrackUnsubscribed, E.TrackMuted, E.TrackUnmuted,
        E.LocalTrackPublished, E.LocalTrackUnpublished, E.ParticipantMetadataChanged, E.ParticipantNameChanged, E.Reconnected].forEach(ev => room.on(ev, again));
      room.on(E.ActiveSpeakersChanged, (list) => { const now = Date.now(); for (const p of list) this.lastSpoke[p.identity] = now; this.refresh(); });
      room.on(E.ParticipantConnected, (p) => { if (this.hands[this.ident]) this.send({ t: 'hand', up: true }, [p.identity]); });
      room.on(E.ParticipantDisconnected, (p) => { delete this.hands[p.identity]; });
      room.on(E.DataReceived, (payload, p) => this.onData(payload, p));
      room.on(E.Disconnected, (reason) => {
        const R = LK.DisconnectReason || {};
        if (this.leaving) return;
        this.end(reason === R.ROOM_DELETED ? 'The host ended the meeting.' : reason === R.PARTICIPANT_REMOVED ? 'You were removed from the meeting.'
          : reason === R.DUPLICATE_IDENTITY ? 'You joined this meeting from another tab or device.' : 'You were disconnected from the meeting.');
      });
      // v5.0.1: play remote audio (microphones, shared-tab sound). The tiles are muted <video> elements, so audio needs its own <audio> elements.
      let box = document.getElementById('m5-audio');
      if (!box) { box = document.createElement('div'); box.id = 'm5-audio'; box.style.display = 'none'; document.body.appendChild(box); }
      const unlock = () => { room.startAudio().catch(() => {}); };
      room.on(E.TrackSubscribed, (track) => { if (track.kind === LK.Track.Kind.Audio) { box.appendChild(track.attach()); unlock(); } });
      room.on(E.TrackUnsubscribed, (track) => { if (track.kind === LK.Track.Kind.Audio) track.detach().forEach(el => el.remove()); });
      room.on(E.AudioPlaybackStatusChanged, () => {
        if (!room.canPlaybackAudio) { this.say('Tap anywhere on the page to turn the sound on.'); document.addEventListener('click', unlock, { once: true }); }
      });
      room.on(E.Disconnected, () => { box.textContent = ''; });
      room.on(E.MediaDevicesError, () => this.say('The camera or microphone could not be used.'));
    },
    /** The tiles, rebuilt from LiveKit's participants (plain objects; tracks kept raw). */
    refresh() {
      const room = this.room; if (!room) return;
      const S = LK.Track.Source, out = [];
      for (const p of [room.localParticipant, ...room.remoteParticipants.values()]) {
        const camPub = p.getTrackPublication(S.Camera), scrPub = p.getTrackPublication(S.ScreenShare), micPub = p.getTrackPublication(S.Microphone);
        let role = 'employee'; try { role = JSON.parse(p.metadata || '{}').role || 'employee'; } catch { /* no metadata */ }
        if (p === room.localParticipant) role = this.role || role;
        const name = p.name || p.identity;
        out.push({ ident: p.identity, name, initials: initials(name), role, local: p === room.localParticipant,
          cam: camPub && camPub.track && !camPub.isMuted ? markRaw(camPub.track) : null,
          screen: scrPub && scrPub.track && !scrPub.isMuted ? markRaw(scrPub.track) : null,
          micOff: !micPub || micPub.isMuted, speaking: p.isSpeaking });
      }
      this.tiles = out;
      const lp = room.localParticipant;
      this.mic = lp.isMicrophoneEnabled; this.cam = lp.isCameraEnabled; this.sharing = lp.isScreenShareEnabled;
      if (this.page > this.pages - 1) this.page = this.pages - 1;
    },
    async setMic(on) { try { await this.room.localParticipant.setMicrophoneEnabled(on); } catch { this.say('The microphone could not be opened. Check the browser permission.'); } this.refresh(); },
    async setCam(on) { try { await this.room.localParticipant.setCameraEnabled(on); } catch { this.say('The camera could not be opened. Check the browser permission.'); } this.refresh(); },
    toggleMic() { return this.setMic(!this.mic); },
    toggleCam() { return this.setCam(!this.cam); },
    async toggleShare() {
      try { await this.room.localParticipant.setScreenShareEnabled(!this.sharing, { audio: true }); }
      catch (e) { if (e && e.name !== 'NotAllowedError') this.say('Your screen could not be shared.'); }
      this.refresh();
    },

    /* ---------------- data messages: chat, hands, reactions */
    send(obj, to) {
      if (!this.room) return;
      const opts = { reliable: true }; if (to) opts.destinationIdentities = to;
      this.room.localParticipant.publishData(new TextEncoder().encode(JSON.stringify(obj)), opts).catch(() => this.say('Your message was not sent.'));
    },
    onData(payload, p) {
      let m; try { m = JSON.parse(new TextDecoder().decode(payload)); } catch { return; }
      if (!m || typeof m !== 'object' || !p) return;
      if (m.t === 'chat' && typeof m.text === 'string') this.addChat(p.name || p.identity, m.text);
      else if (m.t === 'hand') { if (m.up === true) this.hands[p.identity] = true; else delete this.hands[p.identity]; }
      else if (m.t === 'react' && EMOJI.includes(m.e)) this.showReact(p.identity, m.e);
    },
    addChat(who, text) {
      text = String(text).slice(0, CHAT_MAX); if (!text.trim()) return;
      this.chat.push({ id: Date.now() + Math.random(), who: String(who).slice(0, 80), text, at: clock(new Date()) });
      if (this.chat.length > 500) this.chat.splice(0, this.chat.length - 500);
      if (this.panel !== 'chat') this.unread++;
      else nextTick(() => { const b = this.$refs.chatBox; if (b) b.scrollTop = b.scrollHeight; });
    },
    sendChat() {
      const text = this.chatText.trim().slice(0, CHAT_MAX); if (!text) return;
      this.send({ t: 'chat', text }); this.addChat('You', text); this.chatText = '';
    },
    toggleHand() { const up = !this.hands[this.ident]; if (up) this.hands[this.ident] = true; else delete this.hands[this.ident]; this.send({ t: 'hand', up }); },
    react(e) { this.reactOpen = false; this.send({ t: 'react', e }); this.showReact(this.ident, e); },
    showReact(ident, e) {
      const r = { id: Date.now() + Math.random(), ident, e }; this.reacts.push(r);
      setTimeout(() => { this.reacts = this.reacts.filter(x => x.id !== r.id); }, 4000);
    },
    reactsFor(ident) { return this.reacts.filter(r => r.ident === ident); },
    openPanel(p) { this.panel = this.panel === p ? '' : p; if (this.panel === 'chat') { this.unread = 0; nextTick(() => { const b = this.$refs.chatBox; if (b) b.scrollTop = b.scrollHeight; }); } },

    /* ---------------- host and co-hosts */
    async beat() {
      try {
        const ans = await this.poll(); this.apply(ans);
        if (ans.state === 'removed') { this.end('You were removed from the meeting.'); if (this.room) { this.leaving = true; this.room.disconnect(); } }
        this.refresh();
      } catch (e) { if (e.status === 410) this.end('The host ended the meeting.'); }
    },
    async decide(w, a) { try { const d = await this.api(a, { code: this.code, ident: w.ident }); this.lobby = d.lobby || []; } catch (e) { this.say(e.message); } },
    async admitAll() { for (const w of [...this.lobby]) { try { const d = await this.api('admit', { code: this.code, ident: w.ident }); this.lobby = d.lobby || []; } catch (e) { this.say(e.message); break; } } },
    async setLock(on) { try { const d = await this.api('lock', { code: this.code, locked: on }); this.locked = d.locked; this.say(on ? 'Meeting locked. Nobody new can join.' : 'Meeting unlocked.'); } catch (e) { this.say(e.message); } },
    async hostAct(a, t) {
      if (a === 'remove' && !confirm('Remove ' + t.name + ' from the meeting? They cannot join again.')) return;
      try { await this.api(a, { code: this.code, ident: t.ident }); this.say(a === 'remove' ? t.name + ' was removed.' : t.name + ' was muted.'); } catch (e) { this.say(e.message); }
    },
    async toggleCohost(t) {
      const m = /^u(\d+)-/.exec(t.ident); if (!m) return;
      const on = t.role !== 'cohost';
      try { await this.api('cohost', { code: this.code, userId: Number(m[1]), on }); this.say(on ? t.name + ' is now a co-host. It applies when they next refresh their place (within 15 seconds).' : t.name + ' is no longer a co-host.'); } catch (e) { this.say(e.message); }
    },
    async endAll() {
      if (!confirm('End the meeting for everyone?')) return;
      try { await this.api('end', { code: this.code }); } catch (e) { this.say(e.message); return; }
      this.leaving = true; if (this.room) this.room.disconnect(); this.end('You ended the meeting.');
    },

    /* ---------------- leaving */
    async leave(text) {
      this.leaving = true;
      try { if (this.ident) await this.api('leave', this.mode === 'guest' ? { code: this.code, ident: this.ident, secret: this.secret } : { code: this.code, ident: this.ident }); } catch { /* already gone */ }
      if (this.room) this.room.disconnect();
      this.end(text || 'You left the meeting.');
    },
    /* v5.2.0: full screen of this page (inside the Workspace: of the Meetings frame, which fills the screen) */
    goFull() { const el = document.documentElement, fn = el.requestFullscreen || el.webkitRequestFullscreen; if (!this.fsOk || !fn || this.isFull()) return; try { const p = fn.call(el); if (p && p.catch) p.catch(() => {}); } catch { /* not allowed now: the button still works */ } },
    exitFull() { const fn = document.exitFullscreen || document.webkitExitFullscreen; if (!this.isFull() || !fn) return; try { const p = fn.call(document); if (p && p.catch) p.catch(() => {}); } catch { /* ignore */ } },
    isFull() { return !!(document.fullscreenElement || document.webkitFullscreenElement); },
    toggleFull() { if (this.isFull()) this.exitFull(); else this.goFull(); },
    end(text) {
      clearInterval(this.waitTimer); clearInterval(this.beatTimer); clearInterval(this.clockTimer);
      this.stopPreview(); this.room = null; this.tiles = []; this.hands = {}; this.panel = '';
      if (this.mode === 'guest') { try { sessionStorage.removeItem('m5g-' + this.code); } catch { /* ignore */ } }
      this.exitFull();
      this.endedText = text; this.screen = 'ended';
    },
  },
  async mounted() {
    window.addEventListener('pagehide', () => { if (this.room) { this.leaving = true; this.room.disconnect(); } });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') this.reactOpen = false; });
    const fsSync = () => { this.full = this.isFull(); }; document.addEventListener('fullscreenchange', fsSync); document.addEventListener('webkitfullscreenchange', fsSync);
    try {
      if (this.mode === 'guest') {
        if (!CFG.code) { this.end('This meeting link is not complete. Ask for the link again.'); return; }
        this.info = await this.api('info', { code: CFG.code });
        this.title = this.info.title;
        let saved = null; try { saved = JSON.parse(sessionStorage.getItem('m5g-' + this.info.code) || 'null'); } catch { /* ignore */ }
        if (saved && !this.info.ended && saved.ident && saved.secret) {
          this.code = this.info.code; this.ident = saved.ident; this.secret = saved.secret; this.gname = saved.name || '';
          try { const ans = await this.poll(); this.apply(ans); this.route(ans); return; } catch { try { sessionStorage.removeItem('m5g-' + this.info.code); } catch { /* ignore */ } }
        }
        this.screen = 'guest';
      } else {
        await this.loadRooms();
        if (CFG.code) await this.joinCode(CFG.code);
        if (this.screen === 'loading') this.screen = 'home';
      }
    } catch (e) { this.end(e.message || 'Meetings could not be loaded.'); }
  },
}).mount('#m5-app');
})();
