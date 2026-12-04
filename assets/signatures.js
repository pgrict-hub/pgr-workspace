'use strict';
/*
 * PGR-WORKSPACE v4.0.7 — e-signature image and digital certificate.
 *   <og-profile-sign>   My Profile: add / replace / remove the e-signature image (printed on Leave and Travel forms) and add / remove the
 *                       digital certificate (.p12 / .pfx). The file is checked on the server with the password typed here; the password is
 *                       sent once, never stored, and cleared from this page at once. Endpoint: myspace/api.php.
 *   <og-signatories>    Administration → Signatory Management: who has a signature image or a certificate, validity, removal with a reason.
 *                       Endpoint: signatory_admin.php. It never shows or downloads a signature or a certificate.
 */
(() => {
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : ([1e7]+-1e3+-4e3+-8e3+-1e11).replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16)));
const day = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : ''; };
const when = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); if (!m) return day(v); const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]));
  return d.toLocaleString('en-PH', {timeZone:'Asia/Manila', month:'short', day:'numeric', year:'numeric', hour:'numeric', minute:'2-digit'}); };
const b64 = buf => { let s = ''; const a = new Uint8Array(buf); for (let i = 0; i < a.length; i += 8192) s += String.fromCharCode.apply(null, a.subarray(i, i + 8192)); return btoa(s); };
const STATE = {valid:['completed', 'Valid'], soon:['returned', 'Expires soon'], expired:['cancelled', 'Expired']};

async function http(url, csrf, {method = 'GET', params = {}, body = null, raw = null} = {}) {
  const headers = {Accept:'application/json', 'X-CSRF-Token':csrf};
  const opts = {method, credentials:'same-origin', cache:'no-store', headers};
  let q = params;
  if (raw !== null) { headers['Content-Type'] = 'application/octet-stream'; opts.body = raw; }
  else if (method !== 'GET') { headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({csrf, ...body, action:params.action}); q = {action:params.action}; }
  const res = await fetch(url + '?' + new URLSearchParams(q), opts);
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Object.assign(Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.'), {status:res.status});
  const j = await res.json();
  if (!res.ok || !j.success) throw Object.assign(Error(j.message || j.error || 'Request failed.'), {status:res.status});
  return j;
}

/* ====================================================================================== My Profile */
const PROFILE_TEMPLATE = `
<section class="section sig-box" aria-labelledby="sig-h" data-sig="profile">
  <div class="section-head"><h2 id="sig-h">My e-signature and certificate</h2></div>
  <p class="small muted" v-if="!loaded&&!failed">Loading…</p>
  <p class="small muted" v-if="failed">{{failed}} <button class="btn text sm" @click="load">Try again</button></p>
  <template v-if="loaded">
    <!-- E-signature image -->
    <div class="sig-part" data-sig="image">
      <h3>E-signature image</h3>
      <p class="small muted">A picture of your signature that is printed on the Leave and Travel forms you file or sign as an approver. <strong>It is an image only — it does not make a document digitally signed.</strong> Without one you sign by hand on the printed form.</p>
      <template v-if="sig.available">
        <div class="wf-sig-now" v-if="sig.has"><img :src="'myspace/file.php?id='+sig.id+'&v='+stamp" alt="Your current e-signature image"><div class="small faint">{{sig.file_name}} · added {{when(sig.at)}}</div></div>
        <p class="small faint" v-else>You have not added an e-signature image.</p>
        <div class="wf-sig-actions">
          <label class="btn sm sig-file" :class="{disabled:!!busy}"><og-icon name="upload" class="sm"></og-icon>{{sig.has?'Replace image':'Add image'}}<input type="file" accept="image/png,image/jpeg" class="sr-only" @change="pickImage" :disabled="!!busy" data-sig-file="image"></label>
          <button class="btn sm ghost" v-if="sig.has" :disabled="!!busy" @click="removeImage">Remove</button>
          <span class="small faint">PNG or JPEG, up to {{Math.round(sig.limits.bytes/1048576)}} MB. A transparent PNG, or dark ink on white, looks best.</span>
        </div>
        <div class="callout warn small" v-if="imageError" role="alert"><og-icon name="alert"></og-icon><div>{{imageError}}</div></div>
      </template>
      <div class="callout warn small" v-else><og-icon name="alert"></og-icon><div>{{sig.reason||'The e-signature image is not available for your account yet.'}}</div></div>
    </div>

    <!-- Digital certificate -->
    <div class="sig-part" data-sig="certificate">
      <h3>Digital certificate (.p12 / .pfx)</h3>
      <p class="small muted">Your personal PNPKI or other digital certificate, exported with its private key. It is checked once — the password, the validity dates and that your name is on it — and then kept <strong>sealed</strong> in PGR-WORKSPACE. <strong>Your password is never stored</strong>, and nobody, including administrators, can see, download or use the file. Signing documents with it is <strong>not switched on yet</strong>; when it is, you will be asked for the password each time you sign.</p>
      <div class="callout warn small" v-if="!cert.installed"><og-icon name="alert"></og-icon><div>{{cert.message}}</div></div>
      <template v-else>
        <dl class="dl sig-cert" v-if="cert.has&&cert.certificate" data-sig="cert-on-file">
          <dt>Issued to</dt><dd>{{cert.certificate.subject}}</dd>
          <dt>Issued by</dt><dd>{{cert.certificate.issuer||'—'}}</dd>
          <dt>Valid</dt><dd>{{day(cert.certificate.validFrom)}} to {{day(cert.certificate.validTo)}} <span class="tag dot" :class="state(cert.certificate)[0]">{{state(cert.certificate)[1]}}</span><span class="small muted" v-if="cert.certificate.state==='soon'"> · {{cert.certificate.daysLeft}} day{{cert.certificate.daysLeft===1?'':'s'}} left</span></dd>
          <dt>Fingerprint</dt><dd class="small">{{cert.certificate.fingerprint}}</dd>
          <dt>File</dt><dd class="small">{{cert.certificate.file}} · added {{when(cert.certificate.at)}}</dd>
        </dl>
        <p class="small faint" v-else>No certificate on file.</p>
        <form class="sig-cert-form" @submit.prevent="saveCert" autocomplete="off" novalidate>
          <label class="field"><span>Certificate file</span>
            <input type="file" accept=".p12,.pfx" @change="pickCert" :disabled="!!busy" data-sig-file="cert" ref="certFile">
            <span class="hint" v-if="file">{{file.name}} · {{Math.max(1,Math.round(file.size/1024))}} KB</span>
            <span class="hint" v-else>A .p12 or .pfx file up to {{Math.round(cert.max_bytes/1024)}} KB.</span></label>
          <label class="field"><span>Password of the file</span>
            <input :type="showPw?'text':'password'" v-model="password" maxlength="256" autocomplete="new-password" spellcheck="false" autocapitalize="off" :disabled="!!busy" data-sig-pw>
            <span class="hint"><label class="check"><input type="checkbox" v-model="showPw"><span>Show the password while I type</span></label></span></label>
          <div class="callout warn small" v-if="certError" role="alert" data-sig-error><og-icon name="alert"></og-icon><div>{{certError}}</div></div>
          <div class="btn-row"><button class="btn sm primary" type="submit" :disabled="!!busy||!file">{{busy==='cert'?'Checking…':cert.has?'Check and replace the certificate':'Check and add the certificate'}}</button>
            <button class="btn sm ghost danger" type="button" v-if="cert.has" :disabled="!!busy" @click="removeCert">Remove my certificate</button></div>
        </form>
      </template>
    </div>
  </template>
</section>`;
const profile = {
  props: {csrf:String, user:Object},
  emits: ['toast', 'fail'],
  template: PROFILE_TEMPLATE,
  /* busy is '' / 'image' / 'cert': the templates test !!busy because Vue treats :disabled="''" as disabled */
  data: () => ({loaded:false, failed:'', busy:'', sig:{available:false, has:false, limits:{bytes:2097152, part_bytes:49152}}, cert:{installed:true, has:false, max_bytes:36864}, stamp:0, imageError:'', certError:'', file:null, password:'', showPw:false}),
  mounted(){ this.load(); },
  unmounted(){ this.password = ''; },
  methods: {
    day, when,
    state(c){ return STATE[c.state] || STATE.valid; },
    async load(){ this.failed = '';
      try { const j = await http('myspace/api.php', this.csrf, {params:{action:'init'}}); this.sig = j.data.signature; this.cert = j.data.certificate; this.loaded = true; }
      catch (e) { this.failed = e.message; } },
    async pickImage(e){
      const file = (e.target.files || [])[0]; e.target.value = ''; if (!file) return; this.imageError = '';
      if (!/^image\/(png|jpeg)$/.test(file.type)) { this.imageError = 'Choose a PNG or JPEG image.'; return; }
      if (file.size > this.sig.limits.bytes) { this.imageError = 'The image is larger than ' + Math.round(this.sig.limits.bytes / 1048576) + ' MB.'; return; }
      this.busy = 'image';
      try {
        const part = this.sig.limits.part_bytes, total = Math.max(1, Math.ceil(file.size / part)), key = uuid();
        for (let i = 0; i < total; i++) await http('myspace/api.php', this.csrf, {method:'POST', params:{action:'signature_part', kind:'signature', uploadId:key, index:i, total, name:file.name.slice(0, 200)}, raw:file.slice(i * part, (i + 1) * part)});
        const j = await http('myspace/api.php', this.csrf, {params:{action:'init'}}); this.sig = j.data.signature; this.stamp = Date.now();
        this.$emit('toast', 'Your e-signature image was saved.');
      } catch (err) { this.imageError = err.message; } finally { this.busy = ''; }
    },
    async removeImage(){
      if (this.busy || !confirm('Remove your e-signature image? Forms you file or sign from now on will have an empty space to sign by hand.')) return; this.busy = 'image';
      try { const j = await http('myspace/api.php', this.csrf, {method:'POST', params:{action:'signature_delete'}, body:{}}); this.sig = j.data; this.stamp = Date.now(); this.$emit('toast', j.message); }
      catch (err) { this.imageError = err.message; } finally { this.busy = ''; }
    },
    pickCert(e){
      const file = (e.target.files || [])[0]; this.certError = ''; this.file = null; if (!file) return;
      if (!/\.(p12|pfx)$/i.test(file.name)) { this.certError = 'Choose a .p12 or .pfx file.'; e.target.value = ''; return; }
      if (file.size > this.cert.max_bytes) { this.certError = 'The file is larger than ' + Math.round(this.cert.max_bytes / 1024) + ' KB. A certificate file is normally under 10 KB; export it again without the extra certificates in the chain.'; e.target.value = ''; return; }
      this.file = file;
    },
    async saveCert(){
      if (this.busy || !this.file) return; this.certError = ''; this.busy = 'cert';
      const pw = this.password; this.password = '';   // the field is cleared at once; the password lives only in this request
      try {
        const data = b64(await this.file.arrayBuffer());
        const j = await http('myspace/api.php', this.csrf, {method:'POST', params:{action:'cert_upload'}, body:{name:this.file.name, data, password:pw}});
        this.cert = j.data; this.file = null; if (this.$refs.certFile) this.$refs.certFile.value = ''; this.$emit('toast', j.message);
      } catch (err) { this.certError = err.message; } finally { this.busy = ''; }
    },
    async removeCert(){
      if (this.busy || !confirm('Remove your digital certificate from PGR-WORKSPACE? You can add it again with its password.')) return; this.busy = 'cert';
      try { const j = await http('myspace/api.php', this.csrf, {method:'POST', params:{action:'cert_remove'}, body:{}}); this.cert = j.data; this.$emit('toast', j.message); }
      catch (err) { this.certError = err.message; } finally { this.busy = ''; }
    },
  },
};

/* ====================================================================================== Administration → Signatory Management */
const ADMIN_TEMPLATE = `
<div class="sig-admin" data-sig="admin">
  <div class="page-head"><div><div class="page-icon"><og-icon name="idcard"></og-icon></div><h1>Signatory Management</h1>
    <p>Who has an e-signature image or a digital certificate, and when a certificate expires. You can remove one. You can never see, download or use a signature or a certificate. Each person adds their own in My Profile.</p></div>
    <button class="btn" @click="load(page)" :disabled="busy">Refresh</button></div>
  <div class="callout warn small" v-if="data&&data.setup" role="status"><og-icon name="alert"></og-icon><div>{{data.setup}}</div></div>
  <div class="callout warn small" v-if="data&&data.signatureError" role="alert"><og-icon name="alert"></og-icon><div>E-signature images could not be listed just now: {{data.signatureError}} The people below may have an image that is not shown; Refresh to try again.</div></div>
  <div class="callout warn small" v-else-if="data&&!data.installed.signature" role="status"><og-icon name="alert"></og-icon><div>{{data.signatureSetup}}</div></div>
  <div class="alert small" v-if="error" role="alert">{{error}}</div>
  <div class="section sig-places top" v-if="places&&places.length" data-sig="places">
    <div class="section-head"><h2>Choose who signs</h2></div>
    <p class="small muted">The names printed under signature lines are chosen inside each part of PGR-WORKSPACE, not on this page. Open the one you need: for Leave and Travel requests, add the HR Manager, Department Heads, Budget Officer and Governor under Leave &amp; Travel approvers. This page only shows who has a signature image or certificate on file.</p>
    <div class="adm-grid"><button type="button" class="adm-tile" v-for="p in places" :key="p.key" @click="$emit('go', p.view)"><og-icon :name="p.icon"></og-icon><span><strong>{{p.label}}</strong><span class="small muted">{{p.note}}</span></span></button></div>
  </div>
  <div class="sig-chips" v-if="data" aria-label="Summary">
    <span class="pt-chip plain"><b>{{data.counts.signatures}}</b> e-signature image{{data.counts.signatures===1?'':'s'}}</span>
    <span class="pt-chip plain"><b>{{data.counts.certificates}}</b> certificate{{data.counts.certificates===1?'':'s'}}</span>
    <button class="pt-chip" :class="{hot:data.counts.soon}" @click="setFilter('attention')"><b>{{data.counts.soon}}</b> expiring within 60 days</button>
    <button class="pt-chip" :class="{hot:data.counts.expired}" @click="setFilter('attention')"><b>{{data.counts.expired}}</b> expired</button>
  </div>
  <form class="filters" @submit.prevent="load(1)">
    <label class="field"><span>Search</span><input type="search" v-model.trim="q" placeholder="Name, position or office" maxlength="100"></label>
    <label class="field"><span>Show</span><select v-model="filter" @change="load(1)"><option value="">Everyone with a signature or certificate</option><option value="signature">With an e-signature image</option><option value="certificate">With a certificate</option><option value="attention">Certificates that expire soon or have expired</option></select></label>
    <button class="btn" :disabled="busy">Apply</button>
  </form>
  <div class="db-count" v-if="data">{{busy?'Loading…':data.total+' '+(data.total===1?'person':'people')}}</div>
  <div class="table-wrap" v-if="data"><table class="db">
    <thead><tr><th>Person</th><th>E-signature image</th><th>Digital certificate</th><th></th></tr></thead>
    <tbody>
      <tr v-for="r in data.rows" :key="r.key" class="static">
        <td class="title-cell">{{r.name}}<span class="sub">{{r.position||'—'}}<template v-if="r.office"> · {{r.office}}</template></span><span class="tag plain" v-if="!r.active">Not an active account</span></td>
        <td data-label="E-signature image"><template v-if="r.signature"><span class="tag dot completed">On file</span><div class="small faint">added {{when(r.signature.at)}}</div></template><span class="small faint" v-else>—</span></td>
        <td data-label="Digital certificate"><template v-if="r.certificate"><span class="tag dot" :class="state(r.certificate)[0]">{{state(r.certificate)[1]}}</span>
            <div class="small">{{r.certificate.subject}}</div><div class="small faint">valid to {{day(r.certificate.validTo)}} · {{r.certificate.issuer||'issuer not named'}}</div></template><span class="small faint" v-else>—</span></td>
        <td class="right"><button class="btn sm danger-out" v-if="r.signature" @click="openAsk('signature', r, $event)">Remove image</button>
          <button class="btn sm danger-out" v-if="r.certificate" @click="openAsk('certificate', r, $event)">Remove certificate</button></td>
      </tr>
      <tr class="static" v-if="!data.rows.length&&!busy"><td colspan="4" class="empty">Nobody matches. People add their own e-signature image and certificate in My Profile.</td></tr>
    </tbody>
  </table></div>
  <div class="pager" v-if="data&&data.total>25"><span>Page {{data.page}} of {{Math.max(1,Math.ceil(data.total/25))}}</span><div class="btn-row"><button class="btn sm" :disabled="data.page<=1||busy" @click="load(data.page-1)">Previous</button><button class="btn sm" :disabled="data.page*25>=data.total||busy" @click="load(data.page+1)">Next</button></div></div>

  <div class="modal-backdrop" v-if="ask" @click.self="closeAsk" @keydown.esc.prevent.stop="closeAsk" @keydown.tab="trap">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="sig-ask-h" ref="dlg">
      <div class="modal-head"><div><h2 id="sig-ask-h">{{ask.what==='signature'?'Remove the e-signature image':'Remove the certificate'}}</h2><div class="sub">{{ask.row.name}}</div></div><button class="btn icon ghost" @click="closeAsk" aria-label="Close"><og-icon name="close"></og-icon></button></div>
      <div class="modal-body">
        <p class="small muted" v-if="ask.what==='signature'">The picture is removed from their profile. Forms they file or sign from now on have an empty space to sign by hand; forms already printed are not changed.</p>
        <p class="small muted" v-else>The sealed file is deleted. The person can add their certificate again in My Profile with its password.</p>
        <div class="alert small" v-if="askError" role="alert">{{askError}}</div>
      </div>
      <div class="modal-foot"><button class="btn" @click="closeAsk">Cancel</button><button class="btn danger" :disabled="busy" @click="remove">{{busy?'Removing…':'Remove'}}</button></div>
    </div>
  </div>
</div>`;
const admin = {
  props: {csrf:String, places:{type:Array, default:() => []}},
  emits: ['toast', 'fail', 'go'],
  template: ADMIN_TEMPLATE,
  data: () => ({data:null, busy:false, error:'', q:'', filter:'', page:1, ask:null, askError:''}),
  mounted(){ this.seq = 0; this.opener = null; this.load(1); },
  methods: {
    day, when,
    state(c){ return STATE[c.state] || STATE.valid; },
    setFilter(f){ this.filter = f; this.load(1); },
    /** The remove dialog: focus goes to the reason, Tab stays inside, Esc closes, and focus returns to the button that opened it. */
    openAsk(what, row, ev){ this.opener = (ev && ev.currentTarget) || document.activeElement; this.askError = ''; this.ask = {what, row, reason:''}; this.$nextTick(() => { const t = this.$refs.dlg && this.$refs.dlg.querySelector('.modal-foot .btn'); if (t) t.focus(); }); },
    closeAsk(){ if (this.busy === 'remove') return; this.ask = null; const o = this.opener; this.opener = null; this.$nextTick(() => { if (o && o.isConnected && o.focus) o.focus(); }); },
    trap(e){ const d = this.$refs.dlg; if (!d) return; const f = Array.from(d.querySelectorAll('button:not([disabled]), textarea, input, select, [href], [tabindex]:not([tabindex="-1"])')).filter(x => x.offsetParent !== null); if (!f.length) return;
      const first = f[0], last = f[f.length - 1]; if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); } },
    /** Several loads can overlap (typing a search, pressing Next, Refresh): only the newest answer is used, so an older, slower one never replaces it. */
    async load(page){ const n = ++this.seq; this.busy = true; this.error = '';
      try { const j = await http('signatory_admin.php', this.csrf, {params:{action:'overview', q:this.q, filter:this.filter, page:page || 1}}); if (n !== this.seq) return; this.data = j.data; this.page = j.data.page; }
      catch (e) { if (n === this.seq) this.error = e.message; } finally { if (n === this.seq) this.busy = false; } },
    async remove(){
      const a = this.ask; if (!a || this.busy) return; ++this.seq; this.busy = 'remove'; this.askError = '';   // (a list load still on its way is dropped: the answer below is newer)
      try {
        const body = a.what === 'signature' ? {key:a.row.key, reason:a.reason} : {user_id:a.row.userId, reason:a.reason};
        const j = await http('signatory_admin.php', this.csrf, {method:'POST', params:{action:a.what === 'signature' ? 'remove_signature' : 'remove_certificate'}, body:{...body, q:this.q, filter:this.filter, page:this.page}});
        this.data = j.data; this.page = j.data.page; this.busy = false; this.closeAsk(); this.$emit('toast', j.message);
      } catch (e) { this.askError = e.message; } finally { this.busy = false; }
    },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-profile-sign', profile); app.component('og-signatories', admin); });
})();
