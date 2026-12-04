'use strict';
/*
 * PGR-WORKSPACE v4.9.2 - My Profile: Change password.
 *   <og-profile-password>  Changes the person's own HRMIS password (the one for PGR-WORKSPACE, the employee portal and DMTS) through
 *                          password.php. The passwords are sent once and cleared from this page at once; nothing is kept in the browser.
 */
(() => {
const TEMPLATE = `
<section class="section sig-box" aria-labelledby="pw-h" data-pw="profile">
<div class="section-head"><h2 id="pw-h">Change password</h2></div>
<p class="small muted">This is your HRMIS password. It is the same for PGR-WORKSPACE, the employee portal and DMTS, so a change here applies to all of them. Other browsers and phones where you are signed in will ask for a new emailed sign-in code.</p>
<form class="sig-cert-form" @submit.prevent="save" autocomplete="on" novalidate>
<input type="text" name="username" autocomplete="username" :value="user&&user.username" hidden readonly>
<label class="field"><span>Current password</span>
<input :type="show?'text':'password'" v-model="current" autocomplete="current-password" maxlength="200" required :disabled="busy" ref="first"></label>
<label class="field"><span>New password</span>
<input :type="show?'text':'password'" v-model="next" autocomplete="new-password" maxlength="200" required :disabled="busy">
<span class="hint">At least 3 characters. A longer password with letters, numbers and a symbol is harder to guess.</span></label>
<label class="field"><span>New password again</span>
<input :type="show?'text':'password'" v-model="again" autocomplete="new-password" maxlength="200" required :disabled="busy">
<span class="hint" v-if="again&&next!==again">The new passwords do not match yet.</span></label>
<label class="check small"><input type="checkbox" v-model="show"><span>Show the passwords while I type</span></label>
<div class="callout warn small" v-if="error" role="alert" data-pw-error><og-icon name="alert"></og-icon><div>{{error}}</div></div>
<div class="callout teal small" v-if="done" role="status" data-pw-done><og-icon name="check"></og-icon><div>{{done}}</div></div>
<div class="btn-row"><button class="btn sm primary" type="submit" :disabled="busy||!ready">{{busy?'Changing.':'Change password'}}</button></div>
</form>
</section>`;
const component = {
  props: {csrf:String, user:Object},
  emits: ['toast'],
  template: TEMPLATE,
  data: () => ({current:'', next:'', again:'', show:false, busy:false, error:'', done:''}),
  computed: {
    ready(){ return this.current !== '' && this.next.length >= 3 && this.next === this.again; },
  },
  unmounted(){ this.clear(); },
  methods: {
    clear(){ this.current = ''; this.next = ''; this.again = ''; this.show = false; },
    check(){
      if (!this.current) return 'Enter your current password.';
      if (this.next.length < 3) return 'The new password must be at least 3 characters.';
      if (this.next !== this.again) return 'The new passwords do not match.';
      if (this.next === this.current) return 'The new password is the same as the current one.';
      return '';
    },
    async save(){
      this.error = ''; this.done = '';
      const problem = this.check(); if (problem) { this.error = problem; return; }
      this.busy = true;
      const body = JSON.stringify({csrf:this.csrf, current:this.current, new:this.next, confirm:this.again});
      try {
        const res = await fetch('password.php', {method:'POST', credentials:'same-origin', cache:'no-store',
          headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-Token':this.csrf}, body});
        if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.');
        const j = await res.json();
        if (!res.ok || !j.success) throw Error(j.message || 'The password was not changed.');
        this.clear();
        this.done = j.message || 'Password changed.';
        this.$emit('toast', 'Password changed.');
      } catch (e) {
        this.error = e.message || 'The password was not changed.';
        this.current = '';
      } finally { this.busy = false; }
    },
  },
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => { app.component('og-profile-password', component); });
})();
