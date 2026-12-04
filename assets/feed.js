'use strict';
/*
 * Announcements feed (v4.10.0) - Home's right column (og-home puts <og-feed> there).
 * v4.13.0: hover (or long-press on a phone, or the Up arrow) on Like shows Like, Love, Haha, Sad, Angry on posts and on comments; comments have Reply (one level deep).
 * Everyone reads, likes and comments. People with the module right "Post announcements" (Users & Access Rights) see the
 * "What's on your mind" box: text, up to 4 photos, a background colour for short text-only posts, emojis and HRMIS employees to tag.
 * Data: announce/api.php and announce/photo.php (app/announce.php). Text is shown as text (Vue escapes it), never as HTML.
 */
(() => {
const EMOJI = [0x1F600,0x1F603,0x1F604,0x1F60A,0x1F642,0x1F609,0x1F60D,0x1F970,0x1F44F,0x1F64C,0x1F44D,0x1F64F,0x1F4AA,0x1F389,0x1F38A,0x1F382,0x1F381,0x1F3C6,0x1F947,0x2B50,
  0x2728,0x1F525,0x2764,0x1F499,0x1F49A,0x1F4E2,0x1F4E3,0x1F4C5,0x1F4CC,0x1F4CD,0x23F0,0x2705,0x26A0,0x2757,0x1F4DD,0x1F4C4,0x1F3DB,0x1F1F5,0x1F334,0x1F30A].map(c => String.fromCodePoint(c));
const FLAG_PH = String.fromCodePoint(0x1F1F5, 0x1F1ED);
const MAX_PHOTOS = 4, BG_MAX = 200, BODY_MAX = 2000;
const REACT_KEYS = ['like', 'love', 'haha', 'sad', 'angry'];   // the same list as ANN_REACTIONS in app/announce.php
const REACT = {like:{e:String.fromCodePoint(0x1F44D), l:'Like'}, love:{e:String.fromCodePoint(0x2764, 0xFE0F), l:'Love'}, haha:{e:String.fromCodePoint(0x1F604), l:'Haha'},
  sad:{e:String.fromCodePoint(0x1F622), l:'Sad'}, angry:{e:String.fromCodePoint(0x1F621), l:'Angry'}};
const json = async r => { let j = null; try { j = await r.json(); } catch (e) { /* not JSON */ } if (!j) throw new Error(r.status === 413 ? 'This photo is too large.' : 'The server did not answer. Check the connection.'); if (!j.success) throw new Error(j.message || 'That did not work.'); return j; };
const initials = n => String(n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(v => v[0]).join('').toUpperCase();
const ago = iso => { const t = Date.parse(iso); if (!t) return ''; const s = Math.max(0, (Date.now() - t) / 1000);
  if (s < 60) return 'Just now'; if (s < 3600) return Math.floor(s / 60) + ' min ago'; if (s < 86400) { const h = Math.floor(s / 3600); return h + (h === 1 ? ' hour ago' : ' hours ago'); }
  const d = new Date(t), opt = {month:'short', day:'numeric', hour:'numeric', minute:'2-digit', timeZone:'Asia/Manila'}; if (s > 300 * 86400) opt.year = 'numeric';
  return d.toLocaleString('en-PH', opt); };
const full = iso => { const t = Date.parse(iso); return t ? new Date(t).toLocaleString('en-PH', {dateStyle:'full', timeStyle:'short', timeZone:'Asia/Manila'}) : ''; };

/** A photo the person picked, made a JPEG of at most 1600 px on its longest side (this also drops location data). */
async function shrink(file){
  if (!/^image\/(jpeg|png|webp|gif|heic|heif)$/i.test(file.type || '')) throw new Error('Choose a JPG, PNG or WebP photo.');
  let src; try { src = await createImageBitmap(file, {imageOrientation:'from-image'}); } catch (e) { throw new Error('This photo could not be read. Choose another one.'); }
  const k = Math.min(1, 1600 / Math.max(src.width, src.height)), w = Math.max(1, Math.round(src.width * k)), h = Math.max(1, Math.round(src.height * k));
  const c = document.createElement('canvas'); c.width = w; c.height = h; const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, w, h); x.drawImage(src, 0, 0, w, h); if (src.close) src.close();
  const blob = await new Promise(res => c.toBlob(res, 'image/jpeg', 0.85));
  if (!blob) throw new Error('This photo could not be prepared. Choose another one.');
  return blob;
}

const TEMPLATE = `
<section class="af" aria-labelledby="af-h">
  <div class="af-head"><h2 id="af-h">Announcements</h2><span class="af-note" v-if="f&&f.posts.some(p=>p.pinned)">Pinned first</span></div>

  <div class="af-card af-start" v-if="f&&f.available&&f.canPost&&!f.readOnly">
    <div class="af-start-row">
      <span class="af-av sm"><img v-if="!noPic[user.id]" :src="pic(user.id)" alt="" @error="noPic[user.id]=true">{{initials(user.full_name)}}</span>
      <button type="button" class="af-start-btn" @click="openComposer()">What's on your mind, {{firstName}}?</button>
    </div>
    <div class="af-start-tools">
      <button type="button" @click="openComposer('photo')"><af-ic name="image" class="sm"></af-ic>Photo</button>
      <button type="button" @click="openComposer('color')"><span class="af-dot" aria-hidden="true"></span>Color</button>
      <button type="button" @click="openComposer('emoji')"><span aria-hidden="true">{{EMOJI[4]}}</span>Emoji</button>
      <button type="button" @click="openComposer('tag')"><af-ic name="users" class="sm"></af-ic>Tag</button>
    </div>
  </div>

  <p class="af-empty" v-if="loading&&!f">Loading announcements…</p>
  <p class="af-empty af-err" role="alert" v-else-if="err&&!f">{{err}} <button class="btn text sm" @click="load()">Try again</button></p>
  <p class="af-empty" v-else-if="f&&!f.available">{{f.setup||'Announcements are not available.'}}</p>
  <p class="af-empty" v-else-if="f&&!f.posts.length">No announcements yet.<template v-if="f.canPost&&!f.readOnly"> Share the first one.</template></p>

  <article class="af-card af-post" v-for="p in (f?f.posts:[])" :key="p.id" :aria-label="'Announcement from '+p.author.name">
    <header class="af-post-head">
      <span class="af-av"><img v-if="!noPic[p.author.id]" :src="pic(p.author.id)" alt="" @error="noPic[p.author.id]=true">{{initials(p.author.name)}}</span>
      <div class="af-who"><div class="af-name">{{p.author.name}}</div>
        <div class="af-meta"><template v-if="p.pinned"><af-ic name="pin" class="xs"></af-ic>Pinned · </template><time :datetime="p.at" :title="full(p.at)">{{ago(p.at)}}</time><template v-if="p.author.office"> · {{p.author.office}}</template></div></div>
      <div class="af-menu" v-if="p.canPin||p.canDelete">
        <button type="button" class="af-icon-btn" :aria-expanded="menu===p.id" :aria-label="'Options for this announcement'" @click="menu=menu===p.id?0:p.id;confirmDel=0"><af-ic name="more" class="sm"></af-ic></button>
        <div class="af-menu-list" v-if="menu===p.id" role="menu">
          <button type="button" role="menuitem" v-if="p.canPin" @click="pin(p)">{{p.pinned?'Unpin':'Pin to the top'}}</button>
          <button type="button" role="menuitem" class="danger" v-if="p.canDelete&&confirmDel!==p.id" @click="confirmDel=p.id">Remove…</button>
          <div class="af-confirm" v-if="confirmDel===p.id"><span>Remove this announcement for everyone?</span><span class="af-confirm-b"><button type="button" class="btn sm danger" @click="remove(p)">Remove</button><button type="button" class="btn text sm" @click="confirmDel=0">Keep</button></span></div>
        </div>
      </div>
    </header>
    <div class="af-bg" v-if="p.bg" :style="{background:color(p.bg)}">{{p.body}}</div>
    <div class="af-body" v-else-if="p.body">{{p.body}}</div>
    <p class="af-tags" v-if="p.tags.length">with <template v-for="(t,i) in p.tags" :key="t.id"><span class="af-tag" :title="t.office||null">{{t.name}}</span><template v-if="i<p.tags.length-2">, </template><template v-else-if="i===p.tags.length-2"> and </template></template></p>
    <div class="af-photos" v-if="p.photos.length" :class="'n'+Math.min(p.photos.length,4)">
      <a v-for="ph in p.photos" :key="ph.id" :href="'announce/photo.php?id='+ph.id" target="_blank" rel="noopener"><img :src="'announce/photo.php?id='+ph.id" :alt="'Photo '+(p.photos.indexOf(ph)+1)+' of '+p.photos.length" loading="lazy"></a>
    </div>
    <div class="af-counts" v-if="p.likes||p.comments"><span class="af-rsum" v-if="p.likes" :title="rtitle(p)"><span class="af-rstack" aria-hidden="true"><span v-for="k in rtop(p)" :key="k">{{REACT[k].e}}</span></span><span>{{p.likes}}</span><span class="sr-only"> {{rtitle(p)}}</span></span><span v-else></span><button type="button" class="af-link" v-if="p.comments" @click="toggleComments(p)">{{p.comments}} comment{{p.comments===1?'':'s'}}</button></div>
    <div class="af-actions">
      <span class="af-react-wrap" @pointerenter="hoverIn('p'+p.id,$event)" @pointerleave="hoverOut()" @keydown.esc="pickClose(true)">
        <button type="button" class="af-like" :class="rcls(p)" :aria-pressed="!!p.my" :aria-haspopup="f.reactReady?'true':null" :aria-expanded="f.reactReady?(pick==='p'+p.id):null" :disabled="f.readOnly||busy==='rp'+p.id" @click="tapLike(p,false)" @keydown.up.prevent="pickOpen('p'+p.id,true)" @pointerdown="pressStart('p'+p.id,$event)" @pointerup="pressEnd" @pointercancel="pressEnd" @contextmenu.prevent><template v-if="p.my"><span class="af-re" aria-hidden="true">{{REACT[p.my].e}}</span>{{REACT[p.my].l}}</template><template v-else><af-ic name="thumb" class="sm"></af-ic>Like</template></button>
        <div class="af-react-pop" v-if="f.reactReady&&pick==='p'+p.id" role="group" aria-label="Choose a reaction" :data-pick="'p'+p.id" @keydown.left.prevent="pickMove(-1,$event)" @keydown.right.prevent="pickMove(1,$event)"><button type="button" v-for="k in REACT_KEYS" :key="k" :data-l="REACT[k].l" :aria-label="REACT[k].l" :aria-pressed="p.my===k" @click="choose(p,false,k)"><span aria-hidden="true">{{REACT[k].e}}</span></button></div>
      </span>
      <button type="button" :aria-expanded="!!(cm[p.id]&&cm[p.id].open)" @click="toggleComments(p)"><af-ic name="chat" class="sm"></af-ic>Comment</button>
    </div>
    <div class="af-comments" v-if="cm[p.id]&&cm[p.id].open">
      <p class="af-empty" v-if="cm[p.id].loading">Loading comments…</p>
      <p class="af-empty af-err" role="alert" v-if="cm[p.id].err">{{cm[p.id].err}}</p>
      <template v-for="r in flat(p)" :key="r.c.id">
      <div class="af-c" :class="{reply:r.c.parent}">
        <span class="af-av xs"><img v-if="!noPic[r.c.author.id]" :src="pic(r.c.author.id)" alt="" @error="noPic[r.c.author.id]=true">{{initials(r.c.author.name)}}</span>
        <div class="af-c-b">
          <div class="af-c-wrap" :class="{hasr:r.c.likes}"><div class="af-c-bubble"><b>{{r.c.author.name}}</b><span class="af-c-text">{{r.c.body}}</span></div>
            <span class="af-c-react" v-if="r.c.likes" :title="rtitle(r.c)"><span class="af-rstack" aria-hidden="true"><span v-for="k in rtop(r.c)" :key="k">{{REACT[k].e}}</span></span><span v-if="r.c.likes>1">{{r.c.likes}}</span><span class="sr-only">{{rtitle(r.c)}}</span></span></div>
          <div class="af-c-meta"><time :datetime="r.c.at" :title="full(r.c.at)">{{ago(r.c.at)}}</time>
            <span class="af-react-wrap" v-if="f.reactReady" @pointerenter="hoverIn('c'+r.c.id,$event)" @pointerleave="hoverOut()" @keydown.esc="pickClose(true)">
              <button type="button" class="af-link af-rl" :class="rcls(r.c)" :aria-pressed="!!r.c.my" aria-haspopup="true" :aria-expanded="pick==='c'+r.c.id" :disabled="f.readOnly||busy==='rc'+r.c.id" @click="tapLike(r.c,true)" @keydown.up.prevent="pickOpen('c'+r.c.id,true)" @pointerdown="pressStart('c'+r.c.id,$event)" @pointerup="pressEnd" @pointercancel="pressEnd" @contextmenu.prevent>{{r.c.my?REACT[r.c.my].l:'Like'}}</button>
              <div class="af-react-pop" v-if="pick==='c'+r.c.id" role="group" aria-label="Choose a reaction" :data-pick="'c'+r.c.id" @keydown.left.prevent="pickMove(-1,$event)" @keydown.right.prevent="pickMove(1,$event)"><button type="button" v-for="k in REACT_KEYS" :key="k" :data-l="REACT[k].l" :aria-label="REACT[k].l" :aria-pressed="r.c.my===k" @click="choose(r.c,true,k)"><span aria-hidden="true">{{REACT[k].e}}</span></button></div>
            </span>
            <button type="button" class="af-link" v-if="f.reactReady&&!f.readOnly" @click="startReply(p,r)">Reply</button>
            <button type="button" class="af-link" v-if="r.c.canDelete" @click="removeComment(p,r.c)">Remove</button></div></div>
      </div>
      <form class="af-c-new af-c-reply" v-if="replyOpen(p,r)" @submit.prevent="sendReply(p)">
        <label class="sr-only" :for="'afr'+p.id">Write a reply</label>
        <textarea :id="'afr'+p.id" v-model="cm[p.id].replyText" rows="1" maxlength="1000" :placeholder="'Reply to '+first(cm[p.id].replyTo.author.name)+'...'" @keydown.enter.exact.prevent="sendReply(p)" @keydown.esc="cancelReply(p)"></textarea>
        <button type="submit" class="btn sm primary" :disabled="cm[p.id].replyBusy||!cm[p.id].replyText.trim()">Send</button>
        <button type="button" class="btn text sm" @click="cancelReply(p)">Cancel</button>
      </form>
      </template>
      <form class="af-c-new" v-if="!f.readOnly" @submit.prevent="comment(p)">
        <label class="sr-only" :for="'afc'+p.id">Write a comment</label>
        <textarea :id="'afc'+p.id" v-model="cm[p.id].text" rows="1" maxlength="1000" placeholder="Write a comment…" @keydown.enter.exact.prevent="comment(p)"></textarea>
        <button type="submit" class="btn sm primary" :disabled="cm[p.id].busy||!cm[p.id].text.trim()">Send</button>
      </form>
    </div>
  </article>

  <button type="button" class="btn outlined sm af-more" v-if="f&&f.more" :disabled="loading" @click="load(true)">{{loading?'Loading…':'Show older announcements'}}</button>

  <div class="af-scrim" v-if="c.open" @click.self="closeComposer()">
    <div class="af-dialog" role="dialog" aria-modal="true" aria-labelledby="af-dlg-h" @keydown.esc.stop="closeComposer()" ref="dlg">
      <div class="af-dlg-head"><span class="af-dlg-gap"></span><h2 id="af-dlg-h">Create post</h2><button type="button" class="af-icon-btn round" aria-label="Close" @click="closeComposer()"><af-ic name="close" class="sm"></af-ic></button></div>
      <div class="af-dlg-body">
        <div class="af-post-head"><span class="af-av"><img v-if="!noPic[user.id]" :src="pic(user.id)" alt="" @error="noPic[user.id]=true">{{initials(user.full_name)}}</span>
          <div class="af-who"><div class="af-name">{{user.full_name}}</div><div class="af-meta">Visible to all employees in PGR-WORKSPACE</div></div></div>
        <div class="af-edit" :class="{colored:bgOn}" :style="bgOn?{background:color(c.bg)}:null">
          <label class="sr-only" for="af-text">Announcement</label>
          <textarea id="af-text" ref="text" v-model="c.body" :maxlength="BODY_MAX" :placeholder="'What\\'s on your mind, '+firstName+'?'" :rows="bgOn?3:5"></textarea>
        </div>
        <div class="af-count" :class="{warn:c.body.length>BODY_MAX-100}" v-if="c.body.length>BODY_MAX-300">{{c.body.length}} / {{BODY_MAX}}</div>
        <p class="af-hint" v-if="c.bg&&!bgOn">The background colour shows on short text-only posts ({{BG_MAX}} characters or fewer, no photos).</p>

        <div class="af-row" v-if="c.panel==='color'||c.bg">
          <span class="af-row-l" id="af-bg-l">Background</span>
          <div class="af-swatches" role="radiogroup" aria-labelledby="af-bg-l">
            <button type="button" role="radio" class="af-sw none" :aria-checked="!c.bg" aria-label="No background" @click="c.bg=''"></button>
            <button type="button" role="radio" class="af-sw" v-for="(hex,k) in colors" :key="k" :aria-checked="c.bg===k" :aria-label="k" :style="{background:hex}" @click="c.bg=k"></button>
          </div>
        </div>
        <div class="af-row" v-if="c.tags.length">
          <span class="af-row-l">Tagged</span>
          <div class="af-chips"><span class="af-chip" v-for="t in c.tags" :key="t.id">{{t.name}}<button type="button" :aria-label="'Remove '+t.name" @click="c.tags=c.tags.filter(x=>x.id!==t.id)">×</button></span></div>
        </div>
        <div class="af-row" v-if="c.photos.length">
          <span class="af-row-l">Photos</span>
          <div class="af-thumbs">
            <span class="af-thumb" v-for="ph in c.photos" :key="ph.key"><img :src="ph.url" alt=""><span class="af-thumb-busy" v-if="ph.busy">Uploading…</span>
              <button type="button" class="af-thumb-x" :aria-label="'Remove this photo'" @click="dropPhoto(ph)">×</button></span>
            <button type="button" class="af-thumb add" v-if="c.photos.length<MAX_PHOTOS" @click="$refs.file.click()">Add</button>
          </div>
        </div>
        <input ref="file" type="file" accept="image/jpeg,image/png,image/webp" multiple hidden @change="pick">

        <div class="af-add">
          <span class="af-add-l">Add to your post</span>
          <div class="af-add-b">
            <button type="button" class="af-icon-btn" aria-label="Add photos" :disabled="c.photos.length>=MAX_PHOTOS" @click="$refs.file.click()"><af-ic name="image" class="sm af-green"></af-ic></button>
            <button type="button" class="af-icon-btn" aria-label="Background colour" :class="{on:c.panel==='color'}" @click="c.panel=c.panel==='color'?'':'color'"><span class="af-dot" aria-hidden="true"></span></button>
            <button type="button" class="af-icon-btn" aria-label="Add an emoji" :class="{on:c.panel==='emoji'}" @click="c.panel=c.panel==='emoji'?'':'emoji'"><span aria-hidden="true">{{EMOJI[4]}}</span></button>
            <button type="button" class="af-icon-btn" aria-label="Tag people" :class="{on:c.panel==='tag'}" @click="c.panel=c.panel==='tag'?'':'tag';$nextTick(()=>$refs.tagq&&$refs.tagq.focus())"><af-ic name="users" class="sm af-maroon"></af-ic></button>
          </div>
        </div>
        <div class="af-emoji" v-if="c.panel==='emoji'" role="group" aria-label="Emojis"><button type="button" v-for="e in EMOJI" :key="e" @click="addEmoji(e)">{{e}}</button><button type="button" @click="addEmoji(FLAG_PH)">{{FLAG_PH}}</button></div>
        <div class="af-tagbox" v-if="c.panel==='tag'">
          <label for="af-tagq" class="af-row-l">Tag employees from HRMIS</label>
          <input id="af-tagq" ref="tagq" type="search" v-model="c.tagQ" @input="tagSearch" placeholder="Type a name or office" autocomplete="off" maxlength="60">
          <p class="af-hint" v-if="c.tagBusy">Searching…</p>
          <p class="af-hint af-err" v-else-if="c.tagErr">{{c.tagErr}}</p>
          <p class="af-hint" v-else-if="c.tagQ.trim().length>=2&&!c.tagRes.length">Nobody found.</p>
          <button type="button" class="af-person" v-for="p in c.tagRes" :key="p.id" :disabled="c.tags.some(t=>t.id===p.id)||c.tags.length>=20" @click="addTag(p)">
            <span class="af-av xs">{{initials(p.name)}}</span><span><b>{{p.name}}</b><small v-if="p.office">{{p.office}}</small></span><span class="af-added" v-if="c.tags.some(t=>t.id===p.id)">Tagged</span></button>
        </div>
        <p class="af-err" role="alert" v-if="c.err">{{c.err}}</p>
        <button type="button" class="btn primary af-submit" :disabled="!canSubmit" @click="submit">{{c.busy?'Posting…':'Post announcement'}}</button>
      </div>
    </div>
  </div>
</section>`;

const ICON = {
  image:'M3 5h18v14H3z M8.5 10.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3 M21 15l-5-5L5 19',
  users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M16 3a4 4 0 0 1 0 8 M22 21v-2a4 4 0 0 0-3-3.87 M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
  more:'M5 12h.01 M12 12h.01 M19 12h.01',
  thumb:'M7 11v9H4v-9h3z M7 11l4-7c1.5 0 2.5 1 2.2 2.6L12.7 10H19a2 2 0 0 1 2 2.4l-1.2 6A2 2 0 0 1 17.8 20H7',
  chat:'M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z',
  pin:'M12 17v5 M8 3h8l-1 6 3 4H6l3-4-1-6z',
  close:'M6 6l12 12 M18 6L6 18',
};
const component = {
  props: {csrf:String, user:Object},
  emits: ['toast', 'fail'],
  template: TEMPLATE,
  data: () => ({ f:null, loading:false, err:'', busy:'', menu:0, confirmDel:0, cm:{}, noPic:{}, pick:'',
    c:{open:false, body:'', bg:'', panel:'', photos:[], tags:[], tagQ:'', tagRes:[], tagBusy:false, tagErr:'', err:'', busy:false},
    EMOJI, FLAG_PH, MAX_PHOTOS, BG_MAX, BODY_MAX, REACT, REACT_KEYS }),
  computed: {
    firstName(){ const n = String((this.user && this.user.full_name) || '').trim().split(/\s+/)[0] || ''; return n ? n.charAt(0) + n.slice(1).toLowerCase() : 'there'; },
    colors(){ return (this.f && this.f.colors) || {}; },
    bgOn(){ return !!this.c.bg && !this.c.photos.length && this.c.body.trim() !== '' && this.c.body.length <= BG_MAX; },
    canSubmit(){ return !this.c.busy && !this.c.photos.some(p => p.busy) && (this.c.body.trim() !== '' || this.c.photos.some(p => p.id)); },
  },
  mounted(){ this.load(); document.addEventListener('click', this.outside); },
  unmounted(){ clearTimeout(this._hv); clearTimeout(this._hc); clearTimeout(this._pt); document.removeEventListener('click', this.outside); this.c.photos.forEach(p => p.url && URL.revokeObjectURL(p.url)); },
  methods: {
    initials, ago, full,
    pic(id){ return 'photo.php?u=' + encodeURIComponent(id); },
    color(k){ return this.colors[k] || '#1F5FBF'; },
    outside(e){ if (this.menu && !(e.target.closest && e.target.closest('.af-menu'))) { this.menu = 0; this.confirmDel = 0; }
      if (this.pick && !(e.target.closest && e.target.closest('.af-react-wrap'))) this.pick = ''; },
    async get(q){ const r = await fetch('announce/api.php?' + q, {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}}); return (await json(r)).data; },
    async post(body){ const r = await fetch('announce/api.php', {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-Token':this.csrf}, body:JSON.stringify({...body, csrf:this.csrf})}); return json(r); },
    async load(older){
      if (this.loading) return; this.loading = true; this.err = '';
      try {
        const last = older && this.f ? this.f.posts.filter(p => !p.pinned).slice(-1)[0] : null;
        const d = await this.get('action=list' + (last ? '&before=' + last.id : ''));
        if (older && this.f) { this.f.posts.push(...d.posts.filter(p => !this.f.posts.some(x => x.id === p.id))); this.f.more = d.more; }
        else this.f = d;
      } catch (e) { this.err = e.message || 'Announcements could not be loaded.'; if (older) this.$emit('fail', e); }
      finally { this.loading = false; }
    },
    /* ---- the post box */
    openComposer(panel){ this.c.open = true; this.c.err = ''; this.c.panel = panel === 'photo' ? '' : (panel || '');
      this.$nextTick(() => { if (panel === 'photo') this.$refs.file.click(); else if (panel === 'tag' && this.$refs.tagq) this.$refs.tagq.focus(); else if (this.$refs.text) this.$refs.text.focus(); }); },
    closeComposer(force){
      if (!force && this.c.busy) return;
      if (!force && (this.c.body.trim() || this.c.photos.length || this.c.tags.length) && !window.confirm('Discard this post?')) return;
      this.c.photos.forEach(p => { if (p.url) URL.revokeObjectURL(p.url); if (p.id) this.post({action:'discard_photo', id:p.id}).catch(() => {}); });
      Object.assign(this.c, {open:false, body:'', bg:'', panel:'', photos:[], tags:[], tagQ:'', tagRes:[], tagErr:'', err:'', busy:false});
    },
    addEmoji(e){ const t = this.$refs.text; const s = t ? t.selectionStart : this.c.body.length, en = t ? t.selectionEnd : s;
      this.c.body = (this.c.body.slice(0, s) + e + this.c.body.slice(en)).slice(0, BODY_MAX);
      this.$nextTick(() => { if (t) { t.focus(); t.selectionStart = t.selectionEnd = s + e.length; } }); },
    async pick(ev){
      const files = Array.from(ev.target.files || []); ev.target.value = '';
      for (const file of files) {
        if (this.c.photos.length >= MAX_PHOTOS) { this.c.err = 'Add at most ' + MAX_PHOTOS + ' photos.'; break; }
        const ph = {key:Math.random().toString(36).slice(2), id:0, url:'', busy:true}; this.c.photos.push(ph);
        const item = this.c.photos[this.c.photos.length - 1];
        try {
          const blob = await shrink(file); item.url = URL.createObjectURL(blob);
          const r = await fetch('announce/photo.php', {method:'POST', credentials:'same-origin', headers:{'Content-Type':'image/jpeg', Accept:'application/json', 'X-CSRF-Token':this.csrf}, body:blob});
          const j = await json(r); item.id = j.data.id; item.busy = false;
          if (!this.c.open) this.post({action:'discard_photo', id:item.id}).catch(() => {});   // closed while it was uploading
        } catch (e) { this.c.photos = this.c.photos.filter(p => p !== item); if (item.url) URL.revokeObjectURL(item.url); this.c.err = e.message; }
      }
    },
    dropPhoto(ph){ this.c.photos = this.c.photos.filter(p => p !== ph); if (ph.url) URL.revokeObjectURL(ph.url); if (ph.id) this.post({action:'discard_photo', id:ph.id}).catch(() => {}); },
    tagSearch(){
      clearTimeout(this._tt); const q = this.c.tagQ.trim(); this.c.tagErr = '';
      if (q.length < 2) { this.c.tagRes = []; this.c.tagBusy = false; return; }
      this.c.tagBusy = true;
      this._tt = setTimeout(async () => {
        try { const res = await this.get('action=people&q=' + encodeURIComponent(q)); if (this.c.tagQ.trim() === q) this.c.tagRes = res; }
        catch (e) { this.c.tagErr = e.message; }
        finally { if (this.c.tagQ.trim() === q) this.c.tagBusy = false; }
      }, 300);
    },
    addTag(p){ if (!this.c.tags.some(t => t.id === p.id) && this.c.tags.length < 20) this.c.tags.push({id:p.id, name:p.name}); },
    async submit(){
      if (!this.canSubmit) return; this.c.busy = true; this.c.err = '';
      try {
        const j = await this.post({action:'create', body:this.c.body, bg:this.bgOn ? this.c.bg : '', photos:this.c.photos.filter(p => p.id).map(p => p.id), tags:this.c.tags.map(t => t.id)});
        this.c.photos.forEach(p => p.url && URL.revokeObjectURL(p.url)); this.c.photos = [];
        this.closeComposer(true);
        if (this.f) { const pins = this.f.posts.filter(p => p.pinned); this.f.posts = [...pins, j.data, ...this.f.posts.filter(p => !p.pinned)]; }
        this.$emit('toast', j.message || 'Announcement posted.');
      } catch (e) { this.c.err = e.message; this.c.busy = false; }
    },
    /* ---- reading and reacting */
    async like(p){ const on = !p.liked; this.busy = 'like' + p.id; p.liked = on; p.likes += on ? 1 : -1;
      try { const j = await this.post({action:'like', id:p.id, on}); p.likes = j.data.likes; p.liked = j.data.liked; }
      catch (e) { p.liked = !on; p.likes += on ? -1 : 1; this.$emit('fail', e); }
      finally { this.busy = ''; } },
    async pin(p){ this.menu = 0;
      try { const j = await this.post({action:'pin', id:p.id, on:!p.pinned}); this.$emit('toast', j.message); await this.reload(); } catch (e) { this.$emit('fail', e); } },
    async remove(p){ this.menu = 0; this.confirmDel = 0;
      try { const j = await this.post({action:'delete', id:p.id}); this.f.posts = this.f.posts.filter(x => x.id !== p.id); this.$emit('toast', j.message); } catch (e) { this.$emit('fail', e); } },
    async reload(){ this.f = null; await this.load(); },
    /* ---- reactions (v4.13.0): hover / long-press / Up arrow opens the picker; a tap on Like gives or takes back a plain like */
    hoverIn(key, e){ if (!this.f || !this.f.reactReady || this.f.readOnly || (e && e.pointerType && e.pointerType !== 'mouse')) return;
      clearTimeout(this._hc); clearTimeout(this._hv); this._hv = setTimeout(() => { this.pick = key; }, 350); },
    hoverOut(){ clearTimeout(this._hv); clearTimeout(this._hc); this._hc = setTimeout(() => { this.pick = ''; }, 300); },
    pressStart(key, e){ if (!this.f || !this.f.reactReady || this.f.readOnly || !e || e.pointerType === 'mouse') return; this._lp = false; clearTimeout(this._pt);
      this._pt = setTimeout(() => { this._lp = true; this.pick = key; }, 450); },
    pressEnd(){ clearTimeout(this._pt); },
    pickOpen(key, focus){ if (!this.f || !this.f.reactReady || this.f.readOnly) return; this._from = document.activeElement; this.pick = key;
      if (focus) this.$nextTick(() => { const b = document.querySelector('[data-pick="' + key + '"] button'); if (b) b.focus(); }); },
    pickClose(refocus){ const had = this.pick; this.pick = ''; if (refocus && had && this._from && this._from.focus) this._from.focus(); },
    pickMove(d, e){ const bs = Array.from(e.currentTarget.querySelectorAll('button')); const i = bs.indexOf(document.activeElement); if (bs.length) bs[(i + d + bs.length) % bs.length].focus(); },
    tapLike(o, isC){ if (this._lp) { this._lp = false; return; } clearTimeout(this._hv); this.pick = ''; this.react(o, isC, o.my ? null : 'like'); },
    choose(o, isC, kind){ this.pick = ''; this.react(o, isC, o.my === kind ? null : kind); if (this._from && this._from.focus) this._from.focus(); },
    async react(o, isC, kind){
      const bk = (isC ? 'rc' : 'rp') + o.id; if (this.busy === bk) return; this.busy = bk;
      const was = {my:o.my, likes:o.likes, liked:o.liked, reactions:Object.assign({}, o.reactions)};
      const by = Object.assign({}, o.reactions);
      if (o.my && by[o.my]) { by[o.my] -= 1; if (by[o.my] <= 0) delete by[o.my]; }
      if (kind) by[kind] = (by[kind] || 0) + 1;
      o.reactions = by; o.my = kind; o.likes = Object.values(by).reduce((a, n) => a + n, 0); o.liked = !!kind;
      try { const j = await this.post({action:isC ? 'comment_react' : 'react', id:o.id, reaction:kind || ''}); const d = j.data || {};
        o.reactions = d.reactions || {}; o.my = d.my || null; o.likes = d.likes || 0; o.liked = !!d.liked; }
      catch (e) { Object.assign(o, was); this.$emit('fail', e); }
      finally { if (this.busy === bk) this.busy = ''; }
    },
    rtop(o){ const r = o.reactions || {}; return REACT_KEYS.filter(k => r[k] > 0).sort((a, b) => r[b] - r[a]).slice(0, 3); },
    rtitle(o){ const r = o.reactions || {}; return REACT_KEYS.filter(k => r[k] > 0).map(k => REACT[k].l + ' ' + r[k]).join(', '); },
    rcls(o){ return o.my ? 'on r-' + o.my : ''; },
    first(n){ const w = String(n || '').trim().split(/\s+/)[0] || ''; return w ? w.charAt(0) + w.slice(1).toLowerCase() : 'this comment'; },
    /* ---- replies: top-level comments, each followed by its replies; `last` = the end of a thread (the reply box opens there) */
    flat(p){ const list = (this.cm[p.id] && this.cm[p.id].list) || []; const kids = {};
      list.forEach(c => { if (c.parent) (kids[c.parent] = kids[c.parent] || []).push(c); });
      const out = []; list.filter(c => !c.parent).forEach(t => { const rs = [t].concat(kids[t.id] || []); rs.forEach((c, i) => out.push({c, top:t.id, last:i === rs.length - 1})); });
      return out; },
    startReply(p, r){ const x = this.ensure(p); x.replyTop = r.top; x.replyTo = r.c; x.replyText = ''; this.pick = '';
      this.$nextTick(() => { const el = document.getElementById('afr' + p.id); if (el) el.focus(); }); },
    cancelReply(p){ const x = this.ensure(p); x.replyTo = null; x.replyTop = 0; x.replyText = ''; },
    replyOpen(p, r){ const x = this.cm[p.id]; return !!(x && x.replyTo && x.replyTop === r.top && r.last); },
    async sendReply(p){ const x = this.ensure(p); const body = x.replyText.trim(); if (!body || !x.replyTo || x.replyBusy) return; x.replyBusy = true;
      try { const j = await this.post({action:'comment', id:p.id, body, parent:x.replyTo.id}); x.list = j.data; p.comments = x.list.length; this.cancelReply(p); }
      catch (e) { this.$emit('fail', e); } finally { x.replyBusy = false; } },
    ensure(p){ if (!this.cm[p.id]) this.cm[p.id] = {open:false, list:[], text:'', busy:false, loading:false, err:'', replyTop:0, replyTo:null, replyText:'', replyBusy:false}; return this.cm[p.id]; },
    async toggleComments(p){ const x = this.ensure(p); x.open = !x.open; if (!x.open) return;
      x.loading = true; x.err = '';
      try { x.list = await this.get('action=comments&id=' + p.id); p.comments = x.list.length; } catch (e) { x.err = e.message; } finally { x.loading = false; }
      this.$nextTick(() => { const el = document.getElementById('afc' + p.id); if (el && !this.f.readOnly) el.focus(); }); },
    async comment(p){ const x = this.ensure(p); const body = x.text.trim(); if (!body || x.busy) return; x.busy = true;
      try { const j = await this.post({action:'comment', id:p.id, body}); x.list = j.data; x.text = ''; p.comments = x.list.length; } catch (e) { this.$emit('fail', e); } finally { x.busy = false; } },
    async removeComment(p, c){ const x = this.ensure(p); if (!window.confirm(x.list.some(y => y.parent === c.id) ? 'Remove this comment and its replies?' : 'Remove this comment?')) return;
      try { const j = await this.post({action:'comment_delete', id:c.id}); x.list = j.data; p.comments = x.list.length; this.$emit('toast', j.message); } catch (e) { this.$emit('fail', e); } },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => {
  app.component('af-ic', {props:['name'], computed:{d(){ return ICON[this.name] || ''; }}, template:'<svg class="og-icon" viewBox="0 0 24 24" aria-hidden="true"><path :d="d"></path></svg>'});
  app.component('og-feed', component);
});
})();
