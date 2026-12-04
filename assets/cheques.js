'use strict';
/*
 * PTO CHEQUE INQUIRY (v4.9.4) - view 'cheques', component <og-cheques>: the PTO Online Cheque Inquiry search inside PGR-WORKSPACE.
 * Cheques of the last 15 days by cheque number, payee or particulars; a payee opens every cheque of that payee. Read only
 * (cheques/api.php calls PTO's own search). Only the search: the PTO page's sign-in and its search log stay on the PTO page.
 */
(() => {
const API = 'cheques/api.php';
const MON = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const day = v => { const m = String(v || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? MON[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] : (v || ''); };
const STATUS = {'ON PROCESS':'proc', 'FOR RELEASING':'rel', 'CHECK RELEASED':'done', 'TRANSMITTED':'sent'};

const css = [
  '.chq{max-width:1040px}',
  '.chq-lead{margin:0 0 14px;color:var(--text-2);font-size:14px;max-width:70ch}',
  '.chq-search{position:relative;max-width:560px;margin:0 0 8px}',
  '.chq-search input{width:100%;min-height:46px;padding:0 64px 0 14px;font-size:16px;border:1px solid var(--border-strong);border-radius:var(--radius,8px);background:var(--surface)}',
  '.chq-search input:focus{outline:2px solid var(--accent);outline-offset:1px;border-color:var(--accent)}',
  '.chq-search button{position:absolute;right:6px;top:50%;transform:translateY(-50%);border:0;background:none;color:var(--text-3);font-size:13px;padding:6px 8px;cursor:pointer;border-radius:4px}',
  '.chq-search button:hover{background:var(--hover);color:var(--text)}',
  '.chq-search input::-webkit-search-cancel-button{-webkit-appearance:none;appearance:none}',   /* v4.9.7: one clear button, not two */
  '.chq-hint{font-size:12.5px;color:var(--text-3);margin:0 0 16px}',
  '.chq-msg{font-size:14px;color:var(--text-2);margin:6px 0 12px}',
  '.chq-msg.err{color:var(--danger)}',
  '.chq-head{display:flex;flex-wrap:wrap;align-items:baseline;gap:6px 14px;margin:4px 0 10px}',
  '.chq-head h2{margin:0;font-size:17px}',
  '.chq-head .chq-n{font-size:13px;color:var(--text-3)}',
  '.chq-back{border:1px solid var(--border-strong);background:var(--surface);border-radius:var(--radius,8px);padding:5px 12px;font-size:13px;cursor:pointer}',
  '.chq-back:hover{background:var(--hover)}',
  '.chq-wrap{border:1px solid var(--border);border-radius:var(--radius-lg,10px);overflow:auto;background:var(--surface)}',
  '.chq-t{width:100%;border-collapse:collapse;font-size:14px}',
  '.chq-t th{background:var(--panel,var(--hover));text-align:left;font-weight:600;font-size:12.5px;color:var(--text-2);padding:8px 12px;border-bottom:1px solid var(--border);white-space:nowrap}',
  '.chq-t td{padding:9px 12px;border-bottom:1px solid var(--border);vertical-align:top}',
  '.chq-t tr:last-child td{border-bottom:0}',
  '.chq-t td.chq-no{font-variant-numeric:tabular-nums;font-weight:600;white-space:nowrap}',
  '.chq-t td.chq-date{white-space:nowrap;color:var(--text-2)}',
  '.chq-payee{border:0;background:none;padding:0;font:inherit;color:var(--accent);text-align:left;cursor:pointer;text-decoration:underline;text-underline-offset:2px}',
  '.chq-payee:hover{color:var(--accent-hover)}',
  '.chq-st{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap;border:1px solid var(--border-strong);background:var(--surface);color:var(--text-2)}',
  '.chq-st.proc{color:#8F5600;border-color:#F0D29A;background:#FBEFD9}',
  '.chq-st.rel{color:var(--navy-700,var(--accent));border-color:var(--accent-line);background:var(--accent-soft)}',
  '.chq-st.done{color:#1E6B4A;border-color:#B7DCC8;background:#E9F5EE}',
  '.chq-st.sent{color:#4B4F9A;border-color:#CACCF0;background:#F0F0FB}',
  '.chq-foot{margin:10px 0 0;font-size:12.5px;color:var(--text-3)}',
  '@media (max-width:640px){.chq-t thead{display:none}.chq-t tr{display:block;padding:8px 12px;border-bottom:1px solid var(--border)}.chq-t td{display:block;border:0;padding:2px 0}.chq-t td.chq-no{font-size:15px}}'
].join('\n');
if (!document.getElementById('og-chq-style')) { const st = document.createElement('style'); st.id = 'og-chq-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st); }

async function get(params) {
  const res = await fetch(API + '?' + new URLSearchParams(params), {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}});
  if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Object.assign(Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload PGR-WORKSPACE and try again.'), {status:res.status});
  const j = await res.json();
  if (!res.ok || !j.success) throw Object.assign(Error(j.message || 'The search did not work. Try again.'), {status:res.status});
  return j.data;
}

const component = {
  name: 'og-cheques',
  emits: ['fail'],
  data: () => ({q:'', found:null, payee:'', list:null, busy:false, error:'', serial:0, timer:0}),
  computed: {
    shown() { return this.payee ? this.list : this.found; },
    rows() { return (this.shown && this.shown.rows) || []; },
  },
  mounted() { this.$nextTick(() => this.$refs.q && this.$refs.q.focus()); },
  unmounted() { clearTimeout(this.timer); },
  methods: {
    day,
    cls(s) { return STATUS[s] || ''; },
    typed() { clearTimeout(this.timer); this.timer = setTimeout(() => this.search(), 350); },
    now() { clearTimeout(this.timer); this.search(); },
    clear() { clearTimeout(this.timer); this.q = ''; this.found = null; this.payee = ''; this.list = null; this.error = ''; this.busy = false; this.serial++; this.$refs.q && this.$refs.q.focus(); },
    async search() {
      const q = this.q.trim(); this.payee = ''; this.list = null; this.error = '';
      if (q.length < 2) { this.found = null; this.busy = false; this.serial++; return; }
      const n = ++this.serial; this.busy = true;
      try { const d = await get({action:'search', q}); if (n === this.serial) this.found = Object.assign(d, {q}); }
      catch (e) { if (n === this.serial) { this.found = null; this.error = e.message; if (e.status === 401) this.$emit('fail', e); } }
      finally { if (n === this.serial) this.busy = false; }
    },
    async openPayee(name) {
      const n = ++this.serial; this.payee = name; this.list = null; this.error = ''; this.busy = true;
      try { const d = await get({action:'payee', name}); if (n === this.serial) this.list = d; }
      catch (e) { if (n === this.serial) { this.error = e.message; if (e.status === 401) this.$emit('fail', e); } }
      finally { if (n === this.serial) this.busy = false; }
    },
    back() { this.serial++; this.payee = ''; this.list = null; this.error = ''; this.busy = false; },
  },
  template: `
<section class="chq" data-chq>
  <div class="page-head"><div><div class="page-icon"><og-icon name="coins"></og-icon></div><h1>PTO Cheque Inquiry</h1></div></div>
  <p class="chq-lead">Check where a cheque from the Provincial Treasurer's Office is: on process, for releasing, released or transmitted. Cheques of the last 15 days are shown.</p>
  <form class="chq-search" role="search" @submit.prevent="now">
    <label class="sr-only" for="chq-q">Cheque number, payee or particulars</label>
    <input id="chq-q" ref="q" type="search" v-model="q" @input="typed" placeholder="Cheque number, payee or particulars" autocomplete="off" maxlength="100" enterkeyhint="search">
    <button type="button" v-if="q" @click="clear" aria-label="Clear the search">Clear</button>
  </form>
  <p class="chq-hint">For example a cheque number, a payee's name, or "salary".</p>

  <p class="chq-msg err" v-if="error" role="alert">{{error}}</p>
  <p class="chq-msg" v-else-if="busy" role="status">Searching...</p>

  <div class="chq-head" v-if="payee&&list"><button type="button" class="chq-back" @click="back" v-if="found">Back to results</button><h2>Cheques for {{payee}}</h2><span class="chq-n">{{rows.length}} in the last 15 days</span></div>
  <template v-else-if="!payee&&found&&!busy">
    <div class="chq-head"><h2>{{rows.length ? rows.length + (found.more ? '+' : '') + (rows.length === 1 ? ' cheque' : ' cheques') + ' found' : 'No cheques found'}}</h2><span class="chq-n" v-if="rows.length">Select a payee to see all of their cheques.</span></div>
    <p class="chq-msg" v-if="!rows.length">Nothing matches "{{found.q}}" in the last 15 days. Check the spelling, or try the cheque number.</p>
  </template>

  <div class="chq-wrap" v-if="rows.length&&!busy" aria-live="polite">
    <table class="chq-t">
      <thead><tr><th>Cheque no.</th><th>Payee</th><th>Particulars</th><th>Date</th><th>Status</th></tr></thead>
      <tbody><tr v-for="(c,i) in rows" :key="c.no+'|'+i">
        <td class="chq-no">{{c.no}}</td>
        <td><button type="button" class="chq-payee" v-if="!payee" @click="openPayee(c.payee)" :title="'All cheques for '+c.payee">{{c.payee}}</button><template v-else>{{c.payee}}</template></td>
        <td>{{c.particulars}}</td>
        <td class="chq-date">{{day(c.date)}}</td>
        <td><span class="chq-st" :class="cls(c.status)">{{c.label}}</span></td>
      </tr></tbody>
    </table>
  </div>
  <p class="chq-foot" v-if="shown&&shown.more&&!busy">Only the first 100 are shown. Type more of the name or the cheque number to narrow the list.</p>
  <p class="chq-foot">From the Provincial Treasurer's Office records. For questions about a cheque, contact the PTO.</p>
</section>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-cheques', component));
})();
