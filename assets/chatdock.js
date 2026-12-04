'use strict';
/*
 * PGR-WORKSPACE v4.0 · Chats (phase 3) — chat boxes (desktop): pop-up chats docked at the bottom-right. Component
 * <og-chat-dock>, mounted ONCE in dashboard.php outside the views, so boxes stay open while the person moves between
 * pages. Brought back from the Tracking System workspace port (assets/ws/js/chatdock.js) with the PGR-WORKSPACE
 * specifics kept (delivered receipts, vibration, tab title notes). Server: messenger/api.php (open, send, read, typing,
 * react, buzz). The boxes have NO timer of their own: they are one consumer of the shared poller window.wsChatPoll
 * (assets/messenger.js), which brings new messages, typing and "fresh" chats for every box in one request.
 * Attachments sent from the Chats page are shown here (photos, file chips); the boxes send text only.
 * Messages are never stored in the browser: sessionStorage keeps only which boxes are open / minimised, unsent drafts
 * and the newest message id seen. Times are shown in Manila time.
 *
 * PUBLIC API (for og.js, messenger.js, other modules):
 *   window.ogChatDock.open(conversationId, {message, focus})  → true when a box was opened (wide desktop),
 *        false when the screen is narrow (< 700px) or the dock is not ready — then open the full Chats page instead.
 *   window.ogChatDock.close(conversationId)
 *   window.ogChatDock.enabled()                               → true when boxes can be shown now
 *   window.ogChatDock.takeDraft(conversationId)               → the unsent text of that box ('' if none); closes the box
 *   window event 'og-chat-box'  {detail:{id, message}}        → same as open() (for code that loads before the dock)
 *   window event 'og-chat-full' {detail:{id}}                 → sent by messenger.js: the full Chats page shows this
 *        conversation (0 = none), so its box is closed (its draft moves to the page)
 *   emits to dashboard: 'full' (id) open the full Chats page · 'unread' (n) · 'toast' · 'fail'
 */
(() => {
const API = 'messenger/api.php';
const FILE_URL = 'messenger/file.php';
/* which boxes are open / minimised and their unsent drafts: sessionStorage, namespaced per copy of the app and per
   signed-in user by window.wsChatPoll.store (another account's boxes are never shown) */
const KEY = 'dock';
const QUIET = ['typing'];
const BOX_W = 300, GAP = 10, HEADS_W = 64, NARROW = 700, MAX_BOXES = 8;
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'], WD = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
const pad = n => String(n).padStart(2, '0');
const utc = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):?(\d{2})?/); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0))) : null; };
/* Manila time (UTC+8, no daylight saving) whatever the browser's time zone: read the shifted date with getUTC*(). */
const MNL = d => new Date(d.getTime() + 8 * 36e5);
const time = d => { const m = MNL(d), h = m.getUTCHours(); return (h % 12 || 12) + ':' + pad(m.getUTCMinutes()) + (h < 12 ? ' AM' : ' PM'); };
const dkey = d => { const m = MNL(d); return m.getUTCFullYear() + '-' + m.getUTCMonth() + '-' + m.getUTCDate(); };
const LINK = /\bhttps?:\/\/[^\s<>"']+[^\s<>"'.,;:!?)\]]/gi;
const JUMBO = t => { t = String(t || '').trim(); if (!t || t.length > 24 || !/^(?:\p{Extended_Pictographic}|\p{Emoji_Modifier}|\u200d|\ufe0f|\s)+$/u.test(t)) return false; const n = (t.match(/\p{Extended_Pictographic}/gu) || []).length; return n > 0 && n <= 3; };
const EMOJI = ['😀','😂','😊','🙂','😉','😍','🥰','😎','🤔','😅','😮','😢','😭','😡','😴','🤗','👍','👎','👏','🙏','💪','🙌','👌','✌️','🤝','👋','✅','❌','⚠️','❤️','🔥','🎉','💯','⭐','📌','📎','📄','📅','⏰','☕'];
const newId = () => Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
const csrf = () => { const m = document.querySelector('meta[name="og-csrf"]'); return m ? m.content : ''; };
const fmtSize = n => n < 1024 ? n + ' B' : n < 1048576 ? (n / 1024).toFixed(n < 10240 ? 1 : 0) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
const FILE_ICON = {pdf:'📄', docx:'📝', xlsx:'📊', pptx:'📽️', txt:'📃', csv:'📃'};
const store = {
  get(){ try { const v = JSON.parse(window.wsChatPoll.store(KEY, true).get() || 'null'); return v && typeof v === 'object' ? v : null; } catch (e) { return null; } },
  set(v){ try { window.wsChatPoll.store(KEY, true).set(JSON.stringify(v)); } catch (e) {} },
};
const callUi = () => window.wsCallUi || (window.wsCallUi = Vue.reactive({ready:false, available:false, reason:'', hasMic:true, hasCam:true, phase:'idle', conversationId:0, elsewhere:false}));
const PHONE = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>';
const CAMERA = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="M15.5 10.5 21 7v10l-5.5-3.5"/></svg>';

const TEMPLATE = `
<div class="cd" v-if="wide" :class="{'has-heads':bubbles.length||more.length}">
  <section v-if="compose.open" class="cd-box cd-new" role="dialog" aria-label="New message" @keydown.esc.stop.prevent="closeCompose">
    <header class="cd-head"><strong class="cd-newt">New message</strong><button class="cd-btn" @click="closeCompose" aria-label="Close new message">×</button></header>
    <label class="cd-to"><span>To:</span><input :ref="el=>setRef('t',0,el)" v-model="compose.q" @input="toSoon" @keydown.down.prevent="toMove(1)" @keydown.up.prevent="toMove(-1)" @keydown.enter.prevent="toPick(compose.hits[compose.sel])" placeholder="Type a name" autocomplete="off" aria-label="To"></label>
    <div class="cd-people" role="listbox" aria-label="People">
      <button v-for="(p,k) in compose.hits" :key="p.id" class="cd-person" role="option" :aria-selected="k===compose.sel" :class="{on:k===compose.sel}" @click="toPick(p)" @mousemove="compose.sel=k">
        <span class="avatar">{{ini(p.name)}}<img v-if="ph(p.id)" :src="photo(p.id)" alt="" @error="$event.target.remove()"></span>
        <span class="cd-pop-t"><strong>{{p.name}}</strong><span>{{p.position}}<template v-if="p.department"> · {{p.department}}</template></span></span></button>
      <p class="cd-note" v-if="compose.busy&&!compose.hits.length">Loading…</p><p class="cd-note" v-else-if="compose.error" role="alert">{{compose.error}} <button type="button" class="link" @click="toSoon(0)">Retry</button></p><p class="cd-note" v-else-if="!compose.hits.length">No one found.</p>
    </div>
  </section>
  <section v-for="b in shown" :key="b.id" class="cd-box" :class="{min:b.min, focus:focusId===b.id}" role="region" :aria-label="'Chat with '+(b.title||'…')"
    @keydown.esc.stop.prevent="close(b.id)" @focusin="focusId=b.id;fast()" @focusout="focusId=focusId===b.id?0:focusId" @mousedown="b.min||markRead(b)">
    <header class="cd-head" @click.self="toggle(b)">
      <span class="avatar sm" :class="{group:b.kind==='group','has-on':b.online}" @click="toggle(b)">{{b.kind==='group'?'👥':ini(b.title)}}<img v-if="b.kind!=='group'&&ph(b.otherId)" :src="photo(b.otherId)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="b.online" title="Active now"></i></span>
      <button class="cd-title" @click="toggle(b)" :aria-expanded="!b.min" :title="b.min?'Open':'Minimise'"><strong>{{b.title||'Loading…'}}</strong>
        <span class="cd-sub" v-if="subText(b)">{{subText(b)}}</span></button>
      <span class="cd-badge" v-if="b.min&&b.unread" :aria-label="b.unread+' unread'">{{b.unread>9?'9+':b.unread}}</span>
      <template v-if="!b.min&&b.kind==='direct'&&calls.ready&&calls.available">
        <button type="button" class="cd-btn cm-cd-btn cm-in-call" v-if="calls.conversationId===b.id&&calls.phase!=='idle'&&calls.phase!=='ended'" @click="showCall" title="Back to the call" aria-label="Back to the call">${PHONE}</button>
        <template v-else>
        <button type="button" class="cd-btn cm-cd-btn" :class="{'cm-off':!!callWhy(b,'voice')}" :aria-disabled="callWhy(b,'voice')?'true':'false'" @click="startCall(b,'voice')" :title="callWhy(b,'voice')||'Voice call'" aria-label="Voice call">${PHONE}</button>
        <button type="button" class="cd-btn cm-cd-btn" :class="{'cm-off':!!callWhy(b,'video')}" :aria-disabled="callWhy(b,'video')?'true':'false'" @click="startCall(b,'video')" :title="callWhy(b,'video')||'Video call'" aria-label="Video call">${CAMERA}</button>
        </template>
      </template>
      <button class="cd-btn cd-buzz" v-if="!b.min&&!b.blocked" @click="buzz(b)" :disabled="b.buzzing" :title="b.kind==='group'?'Buzz the group':'Buzz'" aria-label="Buzz"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/></svg></button>
      <button class="cd-btn" @click="toggle(b)" :title="b.min?'Open':'Minimise'" :aria-label="b.min?'Open chat':'Minimise chat'"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="b.min?'M6 15l6-6 6 6':'M5 12h14'"/></svg></button>
      <button class="cd-btn" @click="full(b)" title="Open in Chats" aria-label="Open in the Chats page"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 4h6v6M20 4l-8 8M10 20H4v-6M4 20l8-8"/></svg></button>
      <button class="cd-btn" @click="close(b.id)" title="Close" aria-label="Close chat"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
    </header>
    <template v-if="!b.min">
      <div class="cd-pin" v-if="b.pins.length"><button class="mx-ellipsis" @click="jump(b,b.pins[0].id)">📌 {{b.pins[0].text}}</button></div>
      <div class="cd-msgs" :ref="el=>setRef('m',b.id,el)" @scroll="onScroll(b)" aria-live="polite">
        <p class="cd-note" v-if="b.error" role="alert">{{b.error}} <button type="button" class="link" @click="load(b)">Retry</button></p>
        <p class="cd-note" v-else-if="b.loading">Loading…</p>
        <button class="btn sm ghost cd-older" v-if="b.more" @click="older(b)">Earlier messages</button>
        <template v-for="(m,i) in b.msgs" :key="m.id">
          <div class="cd-day" v-if="i===0||day(m.at)!==day(b.msgs[i-1].at)">{{dayLabel(m.at)}}</div>
          <div class="cm-entry cm-entry-sm" v-if="m.call" :class="{'cm-missed':callWords(m).missed, 'cm-out':m.call.mine}" :data-anchor="'m-'+m.id" role="group" :aria-label="callWords(m).title+'. '+callWords(m).line">
            <span class="cm-entry-t"><strong>{{callWords(m).title}}</strong><span>{{callWords(m).line}}</span></span>
            <button type="button" class="cm-again-sm" v-if="calls.ready&&b.kind==='direct'&&!callWhy(b,m.call.video?'video':'voice')" @click="startCall(b,m.call.video?'video':'voice')">Call again</button>
          </div>
          <div class="cd-sys" v-else-if="m.kind==='system'" :data-anchor="'m-'+m.id">{{m.text}}</div>
          <div class="cd-sys" v-else-if="m.kind==='buzz'" :data-anchor="'m-'+m.id">🔔 {{m.mine?'You buzzed':first(m.name)+' buzzed'}}{{b.kind==='group'?' the group':m.mine?'':' you'}}</div>
          <div v-else class="cd-msg" :class="{mine:m.mine}" :data-anchor="'m-'+m.id">
            <div class="cd-name" v-if="!m.mine&&b.kind==='group'&&(i===0||b.msgs[i-1].from!==m.from)">{{first(m.name)}}</div>
            <button type="button" class="cd-quote" v-if="m.reply" @click="jump(b,m.reply.id)"><strong>{{first(m.reply.name)}}</strong> {{m.reply.text}}</button>
            <div class="cd-row">
              <div class="cd-bubble" :class="{removed:m.deleted, jumbo:!m.deleted&&jumbo(m.text)&&!(m.files||[]).length, 'cd-has-files':(m.files||[]).length}" :title="stamp(m.at)"><em v-if="m.deleted">{{m.mine?'You unsent a message':'Message removed'}}</em><template v-else>
                <div class="cd-files" v-if="(m.files||[]).length"><template v-for="f in m.files" :key="f.id"><a v-if="f.image" class="cd-img" :href="fileUrl(f)" target="_blank" rel="noopener" :title="f.name"><img :src="f.thumb?fileUrl(f,'t'):fileUrl(f)" :alt="f.name" loading="lazy"></a><a v-else class="cd-file" :href="fileUrl(f)+(f.ext==='pdf'?'':'&dl=1')" :target="f.ext==='pdf'?'_blank':null" rel="noopener" :download="f.ext==='pdf'?null:f.name" :title="f.name"><span aria-hidden="true">{{FILE_ICON[f.ext]||'📎'}}</span><span class="cd-file-t"><strong>{{f.name}}</strong><small>{{f.ext.toUpperCase()}} · {{fmtSize(f.size)}}</small></span></a></template></div>
                <template v-for="(p,k) in parts(m.text)" :key="k"><a v-if="p.link" :href="p.t" target="_blank" rel="noopener noreferrer nofollow">{{p.t}}</a><span v-else>{{p.t}}</span></template><span class="cd-edited" v-if="m.edited"> · edited</span></template></div>
              <span class="cd-tools" v-if="!m.deleted"><button @click="b.pick=b.pick===m.id?0:m.id" aria-label="React" title="React">☺</button><button v-if="!b.blocked" @click="startReply(b,m)" aria-label="Reply" title="Reply">↩</button></span>
            </div>
            <div class="cd-picker" v-if="b.pick===m.id"><button v-for="e in reactions" :key="e" @click="react(b,m,e)" :class="{on:mine(m)===e}">{{e}}</button></div>
            <button type="button" class="cd-reacts" v-if="m.reactions.length" @click.stop="b.whoFor=b.whoFor===m.id?0:m.id" :aria-expanded="b.whoFor===m.id" :aria-label="'Reactions: '+m.reactions.map(r=>r.emoji+' '+r.who.join(', ')).join('; ')"><span v-for="r in m.reactions" :key="r.emoji" :class="{mine:r.mine}">{{r.emoji}}<b v-if="r.n>1">{{r.n}}</b></span></button>
            <div class="cd-who" v-if="b.whoFor===m.id" @click.stop><div class="cd-who-h">Reactions</div><div class="cd-who-r" v-for="r in m.reactions" :key="r.emoji"><span class="cd-who-e">{{r.emoji}}</span><span class="cd-who-n">{{whoNames(r)}}</span><button type="button" v-if="r.mine" @click="react(b,m,'');b.whoFor=0">Remove</button></div></div>
            <div class="cd-seen" v-if="m.mine&&seen(b,m)">{{seen(b,m)}}</div>
          </div>
        </template>
        <div class="cd-msg mine cd-out" v-for="o in b.outbox" :key="o.cid" :class="o.state"><div class="cd-row"><div class="cd-bubble" :class="{jumbo:jumbo(o.text)}">{{o.text}}</div></div>
          <div class="cd-seen" v-if="o.state==='sending'">Sending…</div>
          <div class="cd-fail" v-else role="alert">Not sent · <button type="button" @click="retry(b,o)">Retry</button> · <button type="button" @click="discard(b,o)">Discard</button></div></div>
      </div>
      <p class="cd-note cd-blocked" v-if="b.blocked" role="status">This person cannot use Chats right now. You can read, but not send.</p>
      <template v-else>
      <div class="cd-reply" v-if="b.reply"><span class="grow mx-ellipsis">Replying to <strong>{{first(b.reply.name)}}</strong>: {{b.reply.text}}</span><button class="cd-btn" @click="b.reply=null" aria-label="Cancel reply">×</button></div>
      <form class="cd-compose" @submit.prevent="send(b)">
        <div class="cd-field"><textarea :ref="el=>setRef('t',b.id,el)" v-model="b.draft" rows="1" :maxlength="max" placeholder="Aa" :aria-label="'Message '+(b.title||'')" @keydown.enter.exact.prevent="send(b)" @keydown.esc="b.emo&&($event.stopPropagation(),b.emo=false)" @input="typed(b)"></textarea>
          <button type="button" class="cd-emo-btn" @click.stop="b.emo=!b.emo" :aria-expanded="b.emo" aria-label="Emoji" title="Emoji"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0"/><path d="M9 9.5h.01M15 9.5h.01" stroke-width="3"/></svg></button>
          <div class="cd-emo" v-if="b.emo" @click.stop role="dialog" aria-label="Emoji"><button type="button" v-for="e in emoji" :key="e" @click="addEmoji(b,e)">{{e}}</button></div></div>
        <button v-if="b.draft.trim()" class="cd-send" aria-label="Send"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M3.4 20.4 21 12 3.4 3.6 3.3 10l12.6 2-12.6 2z"/></svg></button>
        <button v-else type="button" class="cd-send cd-like" @click="like(b)" aria-label="Send a like" title="Send a like"><svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M2 10h4v11H2zM8 21V10l5.2-7.4a1.9 1.9 0 0 1 3.4 1.5L15.4 9H20a2 2 0 0 1 2 2.3l-1.4 8A2 2 0 0 1 18.6 21z"/></svg></button>
      </form>
      </template>
    </template>
  </section>
  <button class="cd-fab" @click="toggleCompose" :class="{on:compose.open}" title="New message" aria-label="New message"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L11 15l-4 1 1-4z"/></svg></button>
  <div class="cd-heads" v-if="bubbles.length||more.length" role="list" aria-label="Minimised chats">
    <div class="cd-bwrap" v-for="b in bubbles" :key="b.id" role="listitem">
      <button class="cd-headbtn" @click="promote(b.id)" :aria-label="'Open chat with '+b.title+(b.unread?', '+b.unread+' unread':'')">
        <span class="avatar" :class="{group:b.kind==='group','has-on':b.online}">{{b.kind==='group'?'👥':ini(b.title)}}<img v-if="b.kind!=='group'&&ph(b.otherId)" :src="photo(b.otherId)" alt="" @error="$event.target.remove()"><i class="on-dot" v-if="b.online"></i></span>
        <span class="cd-badge" v-if="b.unread">{{b.unread>9?'9+':b.unread}}</span>
      </button>
      <button class="cd-x" @click.stop="close(b.id)" :aria-label="'Close chat with '+b.title">×</button>
      <div class="cd-peek" aria-hidden="true"><strong>{{b.title}}</strong><span>{{peek(b)}}</span></div>
    </div>
    <div class="cd-bwrap cd-bwrap-more" v-if="more.length">
      <button class="cd-headbtn cd-more" @click="moreOpen=!moreOpen" :aria-expanded="moreOpen" :aria-label="more.length+' more chats'+(moreUnread?', '+moreUnread+' unread':'')">+{{more.length}}<span class="cd-badge" v-if="moreUnread">{{moreUnread>9?'9+':moreUnread}}</span></button>
      <div class="cd-pop" v-if="moreOpen" @keydown.esc.stop="moreOpen=false">
        <button v-for="b in more" :key="b.id" class="cd-pop-row" @click="promote(b.id);moreOpen=false"><span class="avatar sm" :class="{group:b.kind==='group'}">{{b.kind==='group'?'👥':ini(b.title)}}</span><span class="cd-pop-t"><strong>{{b.title}}</strong><span>{{peek(b)}}</span></span><span class="cd-badge" v-if="b.unread">{{b.unread>9?'9+':b.unread}}</span></button>
      </div>
    </div>
  </div>
</div>`;

const component = {
  props: {view:String, msg:Object, me:Object},
  emits: ['full', 'unread', 'toast', 'fail'],
  template: TEMPLATE,
  data: () => ({ list:[], width:window.innerWidth, height:window.innerHeight, moreOpen:false, compose:{open:false, q:'', hits:[], sel:0, busy:false, error:''}, toT:null, fullId:window.ogChatFullId || 0, focusId:0, mark:0, lastTyped:0 }),
  computed: {
    calls(){ return callUi(); },
    FILE_ICON(){ return FILE_ICON; },
    wide(){ return this.width >= NARROW; },
    cap(){ return Math.max(1, Math.floor((this.width - 24 - HEADS_W + GAP) / (BOX_W + GAP))); },
    live(){ return this.list.filter(b => !(this.view === 'chat' && this.fullId === b.id)); },
    /* expanded boxes that fit across the screen; everything else (minimised or no room) is a bubble in the right-hand stack */
    shown(){ return this.live.filter(b => !b.min).slice(0, Math.max(0, this.cap - (this.compose.open ? 1 : 0))); },
    others(){ return this.live.filter(b => !this.shown.includes(b)); },
    maxBubbles(){ return Math.max(2, Math.floor((this.height - 124) / 62)); },
    bubbles(){ return this.others.length > this.maxBubbles ? this.others.slice(0, this.maxBubbles - 1) : this.others; },
    more(){ return this.others.length > this.maxBubbles ? this.others.slice(this.maxBubbles - 1) : []; },
    moreUnread(){ return this.more.reduce((n, b) => n + (b.unread || 0), 0); },
    emoji(){ return EMOJI; },
    reactions(){ return (this.msg && this.msg.reactions && this.msg.reactions.length) ? this.msg.reactions : ['👍','❤️','😂','😮','✅']; },
    max(){ return (this.msg && this.msg.max) || 4000; },
  },
  watch: {
    view(v){ if (v === 'chat' && this.fullId) this.close(this.fullId); },
    'me.id'(id){ if (+id > 0) window.wsChatPoll.identify(+id); },
  },
  created(){ this._el = {m:new Map(), t:new Map()}; this._ctl = {}; if (this.me && +this.me.id > 0) window.wsChatPoll.identify(+this.me.id); },
  mounted(){
    const api = {
      open: (id, o = {}) => this.open(+id, o), close: id => this.close(+id), enabled: () => this.wide,
      takeDraft: id => { const b = this.find(+id); const t = b ? b.draft : ''; if (b) this.close(b.id); return t; },
    };
    window.ogChatDock = api;
    this._resize = () => { this.width = window.innerWidth; this.height = window.innerHeight; };
    this._doc = e => { const c = s => e.target.closest && e.target.closest(s); if (this.moreOpen && !c('.cd-bwrap-more')) this.moreOpen = false; if (!c('.cd-field')) this.list.forEach(b => { b.emo = false; }); if (!c('.cd-who')) this.list.forEach(b => { b.whoFor = 0; }); }; document.addEventListener('click', this._doc);
    this._box = e => { const d = e.detail || {}; if (d.id && !this.open(+d.id, {message:+(d.message || 0)})) this.$emit('full', +d.id); };
    this._full = e => { this.fullId = +((e.detail || {}).id || 0); if (this.fullId && this.view === 'chat') this.close(this.fullId); };
    window.addEventListener('resize', this._resize); window.addEventListener('og-chat-box', this._box); window.addEventListener('og-chat-full', this._full);
    const s = store.get();
    if (s) { this.mark = +s.mark || 0; (Array.isArray(s.boxes) ? s.boxes : []).slice(0, MAX_BOXES).forEach(x => { if (+x.id > 0) { const b = this.blank(+x.id); b.min = !!x.min; b.draft = String(x.draft || '').slice(0, 4000); this.list.push(b); this.load(this.list[this.list.length - 1]); } }); }
    this._sent = e => { const id = +((e.detail || {}).id || 0); if (id) this.addMin(id); };
    window.addEventListener('og-chat-sent', this._sent);
    this.floatUnread();
    /* one consumer of the shared poller (no timer here): new messages, typing and read positions of every box, and
       "fresh" chats (a bubble pops; a desktop notification when the tab is in the background and they are switched on) */
    this._unpoll = window.wsChatPoll.register('chat-dock', {
      convs: () => (!this.wide || document.hidden) ? [] : this.list.filter(b => !b.loading && !b.error).slice(0, MAX_BOXES).map(b => ({id:b.id, after:b.msgs.length ? b.msgs[b.msgs.length - 1].id : 0, since:b.since})),
      active: () => !!this.focusId || this.compose.open,
      visible: () => this.wide && this.list.some(b => !b.min),
      hiddenOk: () => this.deskOn(),
      watch: () => this.wide ? this.mark : 0,
      onData: d => this.applyPoll(d),
    });
  },
  beforeUnmount(){ if (this._unpoll) this._unpoll(); Object.values(this._ctl).forEach(c => { try { c.abort(); } catch (e) {} }); document.removeEventListener('click', this._doc); window.removeEventListener('resize', this._resize); window.removeEventListener('og-chat-sent', this._sent); window.removeEventListener('og-chat-box', this._box); window.removeEventListener('og-chat-full', this._full); if (window.ogChatDock && window.ogChatDock.open) window.ogChatDock = null; },
  methods: {
    /* key = a name for requests that replace each other (people search): the older one is cancelled */
    async call(action, {method='GET', params={}, body=null, key=''} = {}){
      const opts = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':csrf()}};
      if (key) { if (this._ctl[key]) this._ctl[key].abort(); opts.signal = (this._ctl[key] = new AbortController()).signal; }
      if (method !== 'GET') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({action, csrf:csrf(), ...body}); }
      let res;
      try { res = await fetch(API + '?' + new URLSearchParams(method === 'GET' ? {action, vis:document.hidden ? 0 : 1, ...params} : {action}), opts); }
      catch (e) { if (e.name === 'AbortError') throw e; throw Error('Chats could not be reached. Check your connection.'); }
      if (!(res.headers.get('Content-Type') || '').includes('application/json')) { const e = Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE.'); e.status = res.status; throw e; }
      const j = await res.json(); if (!res.ok || !j.success) { const e = Error(j.message || 'Request failed.'); e.status = res.status; throw e; }
      if (method === 'POST' && !QUIET.includes(action)) { window.wsChatPoll.notify(); try { window.OGPush && window.OGPush.flush && window.OGPush.flush(); } catch (e) {} }
      return j.data;
    },
    blank(id){ return {id, title:'', kind:'direct', members:[], otherId:0, position:'', msgs:[], more:false, since:'', typing:[], pins:[], online:false, blocked:false, emo:false, whoFor:0, min:false, unread:0, draft:'', reply:null, pick:0, sending:false, buzzing:false, loading:true, error:'', outbox:[], readUpTo:0}; },
    setRef(k, id, el){ if (el) this._el[k].set(id, el); else this._el[k].delete(id); },
    find(id){ return this.list.find(b => b.id === id); },
    save(){ store.set({mark:this.mark, boxes:this.list.map(b => ({id:b.id, min:b.min, draft:b.draft}))}); },
    /* ------------------------------------------------------------ open / close */
    open(id, o = {}){
      if (!id || !this.wide) return false;
      if (this.view === 'chat' && this.fullId === id) { try { window.dispatchEvent(new CustomEvent('og-chat-open', {detail:{id, message:o.message || 0}})); } catch (e) {} return true; }
      let b = this.find(id);
      if (b) { this.list.splice(this.list.indexOf(b), 1); this.list.unshift(b); if (o.focus !== false) b.min = false; }
      else { this.list.unshift(this.blank(id)); b = this.list[0]; /* the reactive copy */ if (this.list.length > MAX_BOXES) this.list.splice(MAX_BOXES); this.load(b, o.message); }
      this.save();
      if (o.focus !== false) { this.$nextTick(() => { this.focusBox(b.id); this.markRead(b); }); this.fast(); }
      if (o.message && !b.loading) this.jump(b, o.message);
      return true;
    },
    /* a new message arrived: pop the box without taking the keyboard away from what the person is doing */
    pop(id){
      if (!this.wide || (this.view === 'chat' && this.fullId === id)) return;
      let b = this.find(id); if (b) return;
      this.list.unshift(this.blank(id)); b = this.list[0]; b.min = true; /* a new message never opens a box by itself: it arrives as a bubble with a badge */ if (this.list.length > MAX_BOXES) this.list.splice(MAX_BOXES); this.load(b, 0, true); this.save();
    },
    /* v3.67: a chat with unread messages, or one you just replied to in the Chats page, floats as a bubble (never opens by itself) */
    addMin(id){ if (!this.wide || this.find(id)) return; this.list.push(this.blank(id)); const b = this.list[this.list.length - 1]; b.min = true; if (this.list.length > MAX_BOXES) this.list.splice(0, this.list.length - MAX_BOXES); this.load(b, 0, true); this.save(); },
    async floatUnread(){ try { const d = await this.call('conversations'); (d.rows || []).filter(r => r.unread > 0 && !r.muted).slice(0, MAX_BOXES).reverse().forEach(r => this.addMin(r.id)); } catch (e) {} },
    close(id){ const i = this.list.findIndex(b => b.id === id); if (i < 0) return; const had = this.focusId === id; this.list.splice(i, 1); this._el.m.delete(id); this._el.t.delete(id); this.save();
      if (had) { this.focusId = 0; this.$nextTick(() => { const n = this.shown.find(b => !b.min); if (n) this.focusBox(n.id); }); } },
    toggle(b){ b.min = !b.min; this.save(); if (!b.min) { b.unread = 0; this.$nextTick(() => { this.bottom(b); this.focusBox(b.id); this.markRead(b); }); } },
    promote(id){ const b = this.find(id); if (!b) return; this.list.splice(this.list.indexOf(b), 1); this.list.unshift(b); b.min = false; b.unread = 0; this.save(); this.$nextTick(() => { this.bottom(b); this.focusBox(id); this.markRead(b); }); },
    full(b){ const id = b.id, anchor = 0; try { sessionStorage.setItem('og-open-chat', String(id)); } catch (e) {}
      if (this.view === 'chat') { try { window.dispatchEvent(new CustomEvent('og-chat-open', {detail:{id, message:anchor}})); } catch (e) {} } else this.$emit('full', id); },
    /* ------------------------------------------------------------ new message (round button at the bottom right) */
    toggleCompose(){ if (this.compose.open) return this.closeCompose(); this.compose = {open:true, q:'', hits:[], sel:0, busy:true, error:''}; this.moreOpen = false; this.toSoon(0); this.$nextTick(() => this.focusBox(0)); },
    closeCompose(){ this.compose.open = false; clearTimeout(this.toT); if (this._ctl.people) this._ctl.people.abort(); },
    toSoon(ms){ clearTimeout(this.toT); const q = this.compose.q.trim(); this.compose.busy = true; this.compose.error = '';
      this.toT = setTimeout(async () => { try { const h = await this.call('people', {params:{q}, key:'people'}); if (this.compose.open && this.compose.q.trim() === q) { this.compose.hits = h; this.compose.sel = 0; this.compose.busy = false; } }
        catch (e) { if (e.name === 'AbortError') return; this.compose.busy = false; this.compose.error = 'Search failed: ' + e.message; } }, typeof ms === 'number' ? ms : 220); },
    toMove(d){ const n = this.compose.hits.length; if (n) { this.compose.sel = (this.compose.sel + d + n) % n; this.$nextTick(() => { const el = this.$el.querySelector && this.$el.querySelector('.cd-person.on'); el && el.scrollIntoView && el.scrollIntoView({block:'nearest'}); }); } },
    async toPick(p){ if (!p) return; try { const d = await this.call('direct', {method:'POST', body:{userId:p.id}}); this.closeCompose(); if (!this.open(d.id)) this.$emit('full', d.id); } catch (e) { this.$emit('fail', e); } },
    focusBox(id){ const t = this._el.t.get(id); if (t && t.focus) t.focus(); },
    /* ------------------------------------------------------------ data */
    async load(b, anchor, popped){
      b.loading = true; b.error = '';
      try { const d = await this.call('open', {params:{id:b.id}}); if (!this.find(b.id)) return;
        const I = d.info || {}; b.title = I.title || 'Chat'; b.kind = I.kind || 'direct'; b.members = I.members || [];
        const o = b.members.find(p => p.id !== (this.me || {}).id) || {}; b.otherId = b.kind === 'direct' ? (o.id || 0) : 0; b.position = o.position || '';
        b.online = !!I.online; b.blocked = !!I.blocked; b.msgs = d.messages || []; b.more = !!d.more; b.since = d.now; b.pins = d.pins || []; b.loading = false;
        const last = b.msgs.length ? b.msgs[b.msgs.length - 1].id : 0; if (last > this.mark) { this.mark = last; this.save(); }
        if (popped) { const meId = (this.me || {}).id; const lr = (b.members.find(p => p.id === meId) || {}).lastRead || 0; b.unread = b.msgs.filter(m => !m.mine && m.id > lr && m.kind !== 'system').length; }
        this.$nextTick(() => { this.bottom(b); if (anchor) this.jump(b, anchor); });
      } catch (e) { if (e.status === 404) { this.close(b.id); return; } b.loading = false; b.error = e.message || 'This chat could not be loaded.'; }
    },
    /* a box is in use: the shared poller asks every 3 s for the next 20 s */
    fast(){ window.wsChatPoll.fast(); },
    /* the shared poller's answer (one request for every box, the Chats page and the badge) */
    applyPoll(d){
      const convs = d.convs || {};
      for (const id of Object.keys(convs)) { const b = this.find(+id); if (b) this.apply(b, convs[id]); }
      if (this.mark && this.wide) for (const f of (d.fresh || []).slice().reverse()) {
        const b = this.find(f.id);
        if (!b) this.pop(f.id);
        this.alert(f, b);
      }
      if (d.top > this.mark) { this.mark = d.top; this.save(); }
      this.$emit('unread', d.unread);
    },
    /* "poll now" (after a send, reaction, buzz): resolves when the shared poller has answered */
    pull(){ return window.wsChatPoll.refresh(); },
    apply(b, d){
      if (d.gone) { this.close(b.id); return; }
      const el = this._el.m.get(b.id), atBottom = !el || el.scrollHeight - el.scrollTop - el.clientHeight < 60;
      for (const m of d.changed || []) { const i = b.msgs.findIndex(x => x.id === m.id); if (i >= 0) b.msgs.splice(i, 1, m); }
      const add = (d.messages || []).filter(m => !b.msgs.some(x => x.id === m.id));
      if (add.length) {
        b.msgs.push(...add);
        const theirs = add.filter(m => !m.mine && m.kind !== 'system');   // call entries are system messages: the call manager already rang
        if (add.some(m => m.kind === 'buzz' && !m.mine) && window.ogBuzz) window.ogBuzz();
        else if (add.some(m => !m.mine && m.kind === 'text') && window.ogVibe) window.ogVibe();
        if (b.min || !this.isVisible(b)) b.unread += theirs.length;
        else if (atBottom) { this.$nextTick(() => this.bottom(b, true)); if (this.focusId === b.id) this.markRead(b); else b.unread += theirs.length; }
        const last = add[add.length - 1].id; if (last > this.mark) this.mark = last;
      }
      if (d.online !== undefined && d.online !== null) b.online = d.online; b.typing = d.typing || []; b.since = d.now || b.since; if (d.pins) b.pins = d.pins;
      for (const s of d.seen || []) { const p = b.members.find(x => x.id === s.id); if (p) { p.lastRead = s.lastRead; p.delivered = s.delivered; } }
    },
    deskOn(){ try { return window.wsChatPoll.store('desk').get() === '1' && typeof Notification !== 'undefined' && Notification.permission === 'granted'; } catch (e) { return false; } },
    /* calls (assets/ws/js/calls.js): voice / video buttons of a one-to-one box; a button that cannot be used says why */
    callWhy(b, kind){ return window.wsCallWhy ? window.wsCallWhy({id:b.id, blocked:!!b.blocked}, kind) : 'Calls are not available on this page.'; },
    startCall(b, kind){ const why = this.callWhy(b, kind); if (why) { this.$emit('toast', why); return; } if (window.wsCalls) window.wsCalls.start(b.id, kind, {id:b.otherId, name:b.title}); },
    showCall(){ if (window.wsCalls && window.wsCalls.show) window.wsCalls.show(); },
    callWords(m){ return window.wsCallWords ? window.wsCallWords(m.call, m.name) : {title:m.text, line:'', missed:false}; },
    /* a message arrived: a system notification when this tab is in the background; otherwise a short toast when it is not already on screen */
    alert(f, b){
      const hide = !(this.msg && this.msg.prefs && this.msg.prefs.hidePreview === false), who = this.first(f.from), onScreen = b && !b.min && this.shown.includes(b);
      if (window.ogTitle) window.ogTitle.note(f.buzz ? 'buzz' : 'message');
      if (document.hidden) { if (!this.deskOn()) return;
        try { const n = new Notification(hide ? 'PGR-WORKSPACE' : (f.kind === 'group' && f.title ? f.title : f.from), {body:hide ? 'New message from ' + f.from : f.buzz ? 'Buzzed you' : (f.kind === 'group' ? who + ': ' : '') + f.text, tag:'og-chat-' + f.id});
          n.onclick = () => { try { window.focus(); } catch (e) {} this.open(f.id, {message:f.message}) || this.$emit('full', f.id); n.close(); }; } catch (e) {}
        return; }
      if (onScreen || (this.view === 'chat' && this.fullId === f.id)) return;
      this.$emit('toast', f.buzz ? '🔔 ' + f.from + ' buzzed you' : '💬 ' + (f.kind === 'group' && f.title ? f.title + ' · ' : '') + who + ': ' + (f.text || 'sent a message'));
    },
    jumbo(t){ return JUMBO(t); },
    whoNames(r){ const me = (this.me || {}).full_name || (this.me || {}).name; return r.who.map(n => n === me ? 'You' : n).join(', '); },
    addEmoji(b, e){ const t = this._el.t.get(b.id), pos = t ? t.selectionStart : b.draft.length, end = t ? t.selectionEnd : pos;
      b.draft = b.draft.slice(0, pos) + e + b.draft.slice(end); this.save(); this.$nextTick(() => { if (t) { t.focus(); t.setSelectionRange(pos + e.length, pos + e.length); } }); },
    like(b){ b.emo = false; b.draft = '👍'; this.send(b); },
    subText(b){ return b.typing.length ? b.typing.map(this.first).join(', ') + ' typing…' : b.kind === 'group' ? b.members.length + ' people' : (b.online ? 'Active now' : ''); },
    peek(b){ const m = b.msgs.slice().reverse().find(x => x.kind !== 'system'); if (b.loading && !m) return 'Loading…'; if (!m) return 'No messages yet'; const t = m.kind === 'buzz' ? '🔔 Buzz' : m.deleted ? 'Message removed' : String(m.text || '').replace(/\s+/g, ' ').slice(0, 70); return (m.mine ? 'You: ' : b.kind === 'group' ? this.first(m.name) + ': ' : '') + t; },
    isVisible(b){ return this.shown.includes(b); },
    async markRead(b){ if (!b || b.min || document.hidden) return; const last = b.msgs.length ? b.msgs[b.msgs.length - 1].id : 0; b.unread = 0; if (!last || last <= b.readUpTo) return; b.readUpTo = last;
      try { const d = await this.call('read', {method:'POST', body:{id:b.id, lastId:last}}); this.$emit('unread', d.unread); window.wsChatPoll.setUnread(d.unread); } catch (e) { b.readUpTo = 0; } },
    async older(b){ if (!b.msgs.length) return; const el = this._el.m.get(b.id), h = el ? el.scrollHeight : 0;
      try { const d = await this.call('open', {params:{id:b.id, before:b.msgs[0].id}}); if (!this.find(b.id)) return; b.msgs = d.messages.concat(b.msgs); b.more = d.more; this.$nextTick(() => { if (el) el.scrollTop = el.scrollHeight - h; }); } catch (e) { this.$emit('fail', e); } },
    onScroll(b){ const el = this._el.m.get(b.id); if (el && el.scrollHeight - el.scrollTop - el.clientHeight < 60 && this.focusId === b.id) this.markRead(b); },
    bottom(b, smooth){ const el = this._el.m.get(b.id); if (!el) return; if (el.scrollTo) el.scrollTo({top:el.scrollHeight, behavior:smooth ? 'smooth' : 'auto'}); else el.scrollTop = el.scrollHeight; },
    async jump(b, id){
      for (let i = 0; i < 10 && b.more && b.msgs.length && b.msgs[0].id > id; i++) await this.older(b);
      this.$nextTick(() => { const box = this._el.m.get(b.id); const el = box && box.querySelector('[data-anchor="m-' + id + '"]'); if (!el) return;
        el.scrollIntoView({block:'center', behavior:'smooth'}); el.classList.remove('og-flash'); void el.offsetWidth; el.classList.add('og-flash'); setTimeout(() => el.classList.remove('og-flash'), 2000); });
    },
    /* ------------------------------------------------------------ actions */
    typed(b){ this.fast(); this.save(); const now = Date.now(); if (now - this.lastTyped < 3000 || !b.draft.trim()) return; this.lastTyped = now; this.call('typing', {method:'POST', body:{id:b.id}}).catch(() => {}); },
    startReply(b, m){ b.reply = m; b.pick = 0; this.$nextTick(() => this.focusBox(b.id)); },
    /* shows the message at once as "Sending…"; on failure it stays with Retry. The same clientId is used on every retry, so it never posts twice. */
    send(b){
      const text = b.draft; if (!text.trim()) return; this.fast();
      const o = {cid:newId(), text, replyTo:b.reply ? b.reply.id : 0, state:'sending'};
      b.outbox.push(o); const ro = b.outbox[b.outbox.length - 1] /* the reactive copy */; b.draft = ''; b.reply = null; this.save();
      this.$nextTick(() => { this.bottom(b, true); this.focusBox(b.id); }); this.deliver(b, ro);
    },
    async deliver(b, o){ o.state = 'sending';
      try { await this.call('send', {method:'POST', body:{id:b.id, text:o.text, replyTo:o.replyTo, clientId:o.cid}}); await this.pull(); b.outbox = b.outbox.filter(x => x !== o); this.$nextTick(() => this.bottom(b, true)); }
      catch (e) { o.state = 'failed'; if (e.status === 401 || e.status === 419 || e.status === 409) this.$emit('fail', e); } },
    retry(b, o){ this.deliver(b, o); },
    discard(b, o){ b.outbox = b.outbox.filter(x => x !== o); if (!b.draft.trim()) { b.draft = o.text; this.save(); } },
    async react(b, m, e){ b.pick = 0; if (e === this.mine(m)) e = ''; try { await this.call('react', {method:'POST', body:{messageId:m.id, emoji:e}}); this.pull(); } catch (x) { this.$emit('fail', x); } },
    async buzz(b){ if (b.buzzing) return; b.buzzing = true; try { await this.call('buzz', {method:'POST', body:{id:b.id}}); this.pull(); } catch (e) { this.$emit('fail', e); } finally { setTimeout(() => { b.buzzing = false; }, 3000); } },
    /* ------------------------------------------------------------ display helpers */
    mine(m){ const r = m.reactions.find(x => x.mine); return r ? r.emoji : ''; },
    seen(b, m){ const mineMsgs = b.msgs.filter(x => x.mine && x.kind === 'text' && !x.deleted); if (!mineMsgs.length || mineMsgs[mineMsgs.length - 1].id !== m.id) return '';
      const others = b.members.filter(p => p.id !== (this.me || {}).id); const s = others.filter(p => p.lastRead >= m.id).length;
      if (!s) { const dl = others.filter(p => (p.delivered || 0) >= m.id).length; if (!dl) return 'Sent'; if (b.kind === 'direct') return 'Delivered'; return dl >= others.length ? 'Delivered to everyone' : 'Delivered to ' + dl + ' of ' + others.length; }
      if (b.kind === 'direct') return 'Seen'; return s >= others.length ? 'Seen by everyone' : 'Seen by ' + s + ' of ' + others.length; },
    fileUrl(f, t){ return FILE_URL + '?id=' + encodeURIComponent(f.id) + (t ? '&t=1' : ''); },
    fmtSize(n){ return fmtSize(+n || 0); },
    ph(id){ return !!(id && this.msg && this.msg.photos && this.msg.photos[id]); },
    photo(id){ return 'photo.php?u=' + encodeURIComponent(id) + '&v=' + encodeURIComponent(((this.msg && this.msg.photos) || {})[id] || 0); },
    ini(n){ return String(n || '?').trim().split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase(); },
    first(n){ return String(n || '').trim().split(/\s+/)[0] || ''; },
    day(v){ const d = utc(v); return d ? dkey(d) : ''; },
    dayLabel(v){ const d = utc(v); if (!d) return ''; const k = dkey(d); if (k === dkey(new Date())) return 'Today'; if (k === dkey(new Date(Date.now() - 864e5))) return 'Yesterday'; const m = MNL(d); return WD[m.getUTCDay()] + ', ' + MON[m.getUTCMonth()] + ' ' + m.getUTCDate(); },
    stamp(v){ const d = utc(v); if (!d) return ''; const m = MNL(d); return time(d) + ' · ' + MON[m.getUTCMonth()] + ' ' + m.getUTCDate() + ', ' + m.getUTCFullYear(); },
    parts(t){ const out = []; let last = 0; t = String(t); t.replace(LINK, (m, at) => { if (at > last) out.push({t:t.slice(last, at)}); out.push({t:m, link:true}); last = at + m.length; return m; }); if (last < t.length) out.push({t:t.slice(last)}); return out; },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-chat-dock', component));
})();
