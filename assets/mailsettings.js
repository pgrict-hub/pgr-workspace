'use strict';
/*
 * PGR-WORKSPACE v4.4.0 — Administration → Outgoing email.
 *   <og-mail-settings>  The one mailbox PGR-WORKSPACE sends from (Travel Orders and every other email). It was under Facility Scheduler →
 *                       Settings → Email; the Facility Scheduler is now used in the older OG Workspace, which keeps sharing these settings
 *                       (same database). Needs the "Workspace settings" right; the server checks it on every call (api.php: mail_settings,
 *                       mail_save, mail_test). The saved password is never sent to this page: the box stays empty and is used only to replace it.
 */
(() => {
async function http(csrf, {method = 'GET', action, body = null} = {}) {
  const headers = {Accept:'application/json', 'X-CSRF-Token':csrf};
  const opts = {method, credentials:'same-origin', cache:'no-store', headers};
  if (method !== 'GET') { headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify({csrf, ...body, action}); }
  const res = await fetch('api.php?' + new URLSearchParams({action}), opts);
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Object.assign(Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.'), {status:res.status});
  const j = await res.json();
  if (!res.ok || !j.success) throw Object.assign(Error(j.message || 'Request failed.'), {status:res.status});
  return j;
}

const TEMPLATE = `
<section class="mail-admin" data-page="mail-settings">
  <div class="page-head"><div><div class="page-icon"><og-icon name="mail"></og-icon></div><h1>Outgoing email</h1>
    <p>The mailbox PGR-WORKSPACE sends from: Travel Orders and every other email. The older OG Workspace uses the same settings.</p></div></div>
  <p class="small muted" v-if="!loaded&&!failed">Loading…</p>
  <div class="callout warn" v-if="failed" role="alert"><og-icon name="alert"></og-icon><div class="small">{{failed}} <button class="btn text sm" @click="load">Try again</button></div></div>
  <div class="section" v-if="loaded">
    <div class="section-head"><h2>Mailbox</h2><span class="pill" :class="cfg.on?'open':'closed'">{{cfg.on?'On':'Off'}}</span></div>
    <p class="small muted" v-if="cfg.source==='connection'">These settings come from connection.php now. Saving here takes over from it.</p>
    <div class="callout warn" v-if="cfg.password_unreadable" role="alert"><og-icon name="alert"></og-icon><div class="small"><strong>The saved password cannot be read on this server.</strong> Type the app password again and save.</div></div>
    <button type="button" class="switch" role="switch" :aria-checked="m.enabled?'true':'false'" @click="m.enabled=!m.enabled" :disabled="!!busy" style="margin:6px 0 14px">
      <span class="sw-track" aria-hidden="true"></span>
      <span class="sw-text"><strong>Send emails</strong><span>{{m.enabled?'Travel Orders and the other messages are emailed.':'Nothing is sent; messages are only logged.'}}</span></span>
      <span class="sw-state">{{m.enabled?'ON':'OFF'}}</span>
    </button>
    <div class="field"><span>Mailbox provider</span>
      <div class="pills" style="margin-top:4px"><button type="button" class="pill-btn" v-for="(p,k) in (cfg.presets||{})" :key="k" :class="{on:m.preset===k}" @click="preset(k)">{{p.label}}</button></div></div>
    <div class="form-grid" style="margin-top:12px">
      <label class="field">{{m.preset==='gmail'?'Gmail address':'Username'}}<input v-model.trim="m.username" autocomplete="off" @blur="m.from||(m.from=m.username)"></label>
      <label class="field">{{m.preset==='gmail'?'App password (16 letters)':'Password'}}<input v-model="m.password" type="password" autocomplete="new-password" :placeholder="cfg.has_password?'saved — type only to replace':''">
        <span class="hint" v-if="m.preset==='gmail'">Not the normal Gmail password: an App Password from myaccount.google.com/apppasswords (2-Step Verification must be on).</span></label>
      <label class="field">Sender address (From)<input v-model.trim="m.from" type="email"></label>
      <label class="field">Sender name<input v-model="m.from_name" maxlength="200"></label>
      <label class="field">Replies go to <span class="hint">optional</span><input v-model.trim="m.reply_to" placeholder="same as the sender" maxlength="400"></label>
      <label class="field">Copy every email to (BCC) <span class="hint">optional, for your records</span><input v-model.trim="m.bcc" maxlength="400"></label>
    </div>
    <details style="margin-top:8px" :open="m.preset==='other'"><summary class="small">Server details</summary>
      <div class="form-grid" style="margin-top:8px">
        <label class="field">Mail server<input v-model.trim="m.host" placeholder="smtp.gmail.com" maxlength="200"></label>
        <label class="field">Port<input type="number" v-model.number="m.port" min="1" max="65535"></label>
        <label class="field">Security<select v-model="m.secure"><option value="tls">STARTTLS (port 587)</option><option value="ssl">SSL/TLS (port 465)</option><option value="none">None (internal server only)</option></select></label>
      </div></details>
    <div class="form-grid" style="margin-top:14px;align-items:end">
      <label class="field">Send a test to<input v-model.trim="testTo" type="email" placeholder="your own email address"></label>
      <div class="btn-row" style="margin:0"><button type="button" class="btn" :disabled="!!busy||!testTo" @click="test">{{busy==='test'?'Sending…':'Save and send test'}}</button>
        <button type="button" class="btn primary" :disabled="!!busy" @click="save">{{busy==='save'?'Saving…':'Save email settings'}}</button></div>
    </div>
    <div class="callout" :class="result.ok?'teal':'warn'" v-if="result" style="margin-top:12px" role="status"><og-icon :name="result.ok?'check':'alert'"></og-icon><div class="small"><strong>{{result.title}}</strong><div v-if="result.hint">{{result.hint}}</div></div></div>
  </div>
</section>`;

const component = {
  props: {csrf:String},
  emits: ['toast', 'fail'],
  template: TEMPLATE,
  data(){ return {loaded:false, failed:'', cfg:{}, m:{}, busy:'', testTo:'', result:null}; },
  mounted(){ this.load(); },
  methods: {
    fill(c){ this.cfg = c || {}; const k = ['enabled','host','port','secure','username','from','from_name','reply_to','bcc','preset']; this.m = Object.fromEntries(k.map(x => [x, this.cfg[x] ?? ''])); this.m.enabled = !!this.cfg.enabled; this.m.password = ''; },
    async load(){ this.failed = ''; try { this.fill((await http(this.csrf, {action:'mail_settings'})).data); this.loaded = true; } catch (e) { this.failed = e.message; } },
    preset(k){ const p = (this.cfg.presets || {})[k]; if (!p) return; this.m.preset = k; if (k !== 'other') Object.assign(this.m, {host:p.host, port:p.port, secure:p.secure}); },
    body(){ const b = {...this.m}; delete b.preset; return b; },
    async save(){
      if (this.busy) return; this.busy = 'save'; this.result = null;
      try { const r = await http(this.csrf, {method:'POST', action:'mail_save', body:this.body()}); this.fill(r.data); this.result = {ok:true, title:r.message || 'Saved.'}; this.$emit('toast', r.message || 'Saved.'); }
      catch (e) { this.result = {ok:false, title:'Not saved.', hint:e.message}; } finally { this.busy = ''; }
    },
    async test(){
      if (this.busy) return; this.busy = 'test'; this.result = null;
      try { const r = await http(this.csrf, {method:'POST', action:'mail_test', body:{to:this.testTo, settings:this.body()}}); const d = r.data || {};
        if (d.mail) this.fill(d.mail);
        this.result = d.status === 'sent' ? {ok:true, title:r.message || 'Test email sent.'} : {ok:false, title:'The test email was not sent.', hint:d.hint || d.error || ''}; }
      catch (e) { this.result = {ok:false, title:'The test could not run.', hint:e.message}; } finally { this.busy = ''; }
    },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-mail-settings', component); });
})();
