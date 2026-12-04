'use strict';
/*
 * MY DTR (v4.7.3) - view 'dtr', component <og-dtr>: the signed-in employee's own daily time record, one month at a time
 * (this month first). Read only: the punches come from the biometrics (OPAD-DTR) through dtr/api.php, which decides whose record
 * it is from the session alone. Days covered by an approved Leave or Travel request, and holidays, are labelled. Viewing only (no printing).
 */
(() => {
const API = 'dtr/api.php';
const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const DOW = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const SLOT_LABEL = {am_in:'AM in', am_out:'AM out', pm_in:'PM in', pm_out:'PM out', ot_in:'Overtime in', ot_out:'Overtime out', night_in:'Night in', night_out:'Night out'};
/* "13:05" -> "1:05 PM" */
const t12 = v => { if (!v) return ''; const [h, m] = v.split(':').map(Number); return ((h % 12) || 12) + ':' + String(m).padStart(2, '0') + (h < 12 ? ' AM' : ' PM'); };

const css = [
  '.dtr-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 14px}',
  '.dtr-bar select{width:auto;min-width:0}',
  '.dtr-bar .dtr-sp{flex:1 1 auto}',
  '.dtr-sum{display:flex;flex-wrap:wrap;gap:8px 18px;margin:0 0 12px;font-size:13px;color:var(--text-2)}',
  '.dtr-sum b{color:var(--text);font-size:15px;margin-right:4px}',
  '.dtr-wrap{border:1px solid var(--border);border-radius:var(--radius-lg,10px);overflow:auto;background:var(--surface)}',
  '.dtr-t{width:100%;border-collapse:collapse;font-size:14px;font-variant-numeric:tabular-nums}',
  '.dtr-t th{position:sticky;top:0;background:var(--panel,var(--hover));text-align:left;font-weight:600;font-size:12.5px;color:var(--text-2);padding:8px 10px;border-bottom:1px solid var(--border);white-space:nowrap}',
  '.dtr-t td{padding:7px 10px;border-bottom:1px solid var(--border);white-space:nowrap;vertical-align:top}',
  '.dtr-t tr:last-child td{border-bottom:0}',
  '.dtr-t td.dtr-day{font-weight:600;color:var(--text)}',
  '.dtr-t td.dtr-day span{font-weight:400;color:var(--text-3);margin-left:6px}',
  '.dtr-t td.dtr-none{color:var(--text-3)}',
  '.dtr-t tr.dtr-we td{background:var(--hover)}',
  '.dtr-t tr.dtr-today td{box-shadow:inset 0 1px 0 var(--accent),inset 0 -1px 0 var(--accent)}',
  '.dtr-t tr.dtr-future td{color:var(--text-3)}',
  '.dtr-t td.dtr-note{white-space:normal;min-width:180px;color:var(--text-2);font-size:13px}',
  '.dtr-tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:12px;font-weight:600;margin:0 4px 2px 0;border:1px solid var(--border-strong);background:var(--surface)}',
  '.dtr-tag.leave{color:var(--navy-700,var(--accent));border-color:var(--accent-line);background:var(--accent-soft)}',
  '.dtr-tag.travel{color:#1E6B4A;border-color:#B7DCC8;background:#E9F5EE}',
  '.dtr-tag.warn{color:#8F5600;border-color:#F0D29A;background:#FBEFD9}',
  '.dtr-tag.hol{color:#9B2C2C;border-color:#F2C2C2;background:#FCEBEB}',
  '.dtr-tag.sw{color:var(--text-2);border-style:dashed}',
  '.dtr-tag small{font-weight:400;margin-left:4px;opacity:.85}',
  '.dtr-foot{margin:10px 0 0;font-size:12.5px;color:var(--text-3)}'
].join('\n');
if (!document.getElementById('og-dtr-style')) { const st = document.createElement('style'); st.id = 'og-dtr-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st); }

const component = {
  name: 'og-dtr',
  props: {csrf:{type:String, default:''}},
  emits: ['fail'],
  data() { const n = new Date(); const ph = new Date(n.toLocaleString('en-US', {timeZone:'Asia/Manila'}));
    return {year:ph.getFullYear(), month:ph.getMonth() + 1, nowY:ph.getFullYear(), nowM:ph.getMonth() + 1, d:null, busy:false, error:'', serial:0}; },
  computed: {
    MONTHS() { return MONTHS; },
    years() { const out = []; for (let y = this.nowY; y >= ((this.d && this.d.first_year) || 2021); y--) out.push(y); return out; },
    monthsOf() { return MONTHS.map((n, i) => ({n, v:i + 1})).filter(x => this.year < this.nowY || x.v <= this.nowM); },
    title() { return MONTHS[this.month - 1] + ' ' + this.year; },
    canPrev() { return !(this.year === ((this.d && this.d.first_year) || 2021) && this.month === 1); },
    canNext() { return this.year < this.nowY || (this.year === this.nowY && this.month < this.nowM); },
    days() { return (this.d && this.d.days) || []; },
    showOt() { return this.days.some(x => x.ot_in || x.ot_out); },
    showNight() { return this.days.some(x => x.night_in || x.night_out); },
    today() { return (this.d && this.d.today) || ''; },
    stats() {
      let complete = 0, partial = 0, away = 0, hol = 0, none = 0;
      for (const x of this.days) {
        const n = ['am_in','am_out','pm_in','pm_out'].filter(k => x[k]).length;
        if (x.away.length) away++;
        if (this.off(x)) hol++;
        if (n === 4) complete++; else if (n > 0 && !this.off(x)) partial++;
        if (this.noRecord(x, n)) none++;   // v4.9.7
      }
      return {complete, partial, away, hol, none};
    },
    holidayNote() {
      if (!this.d) return '';
      return this.d.holiday_basis === 'proclamation'
        ? 'Holidays follow ' + this.d.holiday_source + '.'
        : 'Holidays shown for ' + this.d.year + ' are only the ones fixed by law; one-time declarations of that year (such as Chinese New Year, Black Saturday, Eid or election days) are not included.';
    },
  },
  mounted() { this.load(); },
  methods: {
    t12,
    dow(x) { return DOW[x.dow]; },
    dayNo(x) { return +x.date.slice(8); },
    future(x) { return this.today && x.date > this.today; },
    /* v4.9.7: a working day already past (not today) with no entry at all, no leave / travel and no holiday */
    noRecord(x, n) { return n === 0 && x.dow <= 5 && !x.away.length && !this.off(x) && !!this.today && x.date < this.today; },
    /* a regular holiday or a special (non-working) day; a special WORKING day is shown but is a normal working day */
    off(x) { return !!(x.holiday && x.holiday.type !== 'special_working'); },
    holType(h) { return {regular:'Regular holiday', special:'Special non-working day', special_working:'Special working day'}[h.type] || 'Holiday'; },
    /* what the notes column says: holiday, then leave / travel, then an incomplete day, then touches not shown in the columns */
    notes(x) {
      const out = [];
      if (x.holiday) out.push({cls:x.holiday.type === 'special_working' ? 'sw' : 'hol', text:x.holiday.name, sub:this.holType(x.holiday), title:this.holType(x.holiday) + ' - ' + x.holiday.source});
      x.away.forEach(a => out.push({cls:a.kind, text:a.label, title:a.ref}));
      const n = ['am_in','am_out','pm_in','pm_out'].filter(k => x[k]).length;
      if (!x.away.length && !this.off(x) && !this.future(x)) {
        if (n > 0 && n < 4) out.push({cls:'warn', text:'Incomplete', title:'Some of the four AM / PM entries are missing'});
        else if (this.noRecord(x, n)) out.push({cls:'warn', text:'No time record', title:'No biometric entry this working day. If you were at work, ask HR to correct it.'});
      }
      if (x.extra.length) out.push({cls:'', text:x.extra.length === 1 ? '1 more touch' : x.extra.length + ' more touches', title:x.extra.map(e => SLOT_LABEL[e.slot] + ' ' + t12(e.t)).join(', ')});
      return out;
    },
    go(dy, dm) {
      let y = this.year, m = this.month + dm; y += dy;
      if (m < 1) { m = 12; y--; } if (m > 12) { m = 1; y++; }
      if (y > this.nowY || (y === this.nowY && m > this.nowM)) return;
      this.year = y; this.month = m; this.load();
    },
    pickYear() { if (this.year === this.nowY && this.month > this.nowM) this.month = this.nowM; this.load(); },
    async load() {
      const s = ++this.serial; this.busy = true; this.error = '';
      try {
        const res = await fetch(API + '?' + new URLSearchParams({action:'month', year:this.year, month:this.month}), {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json', 'X-CSRF-Token':this.csrf}});
        const j = (res.headers.get('Content-Type') || '').includes('application/json') ? await res.json() : null;
        if (s !== this.serial) return;
        if (!res.ok || !j || !j.success) { const e = Object.assign(Error((j && (j.message || j.error)) || ('The DTR could not be loaded (HTTP ' + res.status + ').')), {status:res.status}); if (res.status === 401 || res.status === 419) this.$emit('fail', e); throw e; }
        this.d = j.data;
      } catch (e) { if (s === this.serial) this.error = e.message; }
      finally { if (s === this.serial) this.busy = false; }
    },

  },
  template: `<section class="dtr">
  <div class="page-head"><div><div class="page-icon"><og-icon name="clock"></og-icon></div><h1>My DTR</h1>
    <p>Your daily time record from the biometrics, one month at a time. Days covered by an approved leave or travel request are labelled.</p></div></div>

  <div class="dtr-bar">
    <button class="btn icon" @click="go(0,-1)" :disabled="!canPrev||busy" aria-label="Previous month" title="Previous month"><og-icon name="left"></og-icon></button>
    <select v-model.number="month" @change="load" aria-label="Month" :disabled="busy"><option v-for="x in monthsOf" :key="x.v" :value="x.v">{{x.n}}</option></select>
    <select v-model.number="year" @change="pickYear" aria-label="Year" :disabled="busy"><option v-for="y in years" :key="y" :value="y">{{y}}</option></select>
    <button class="btn icon" @click="go(0,1)" :disabled="!canNext||busy" aria-label="Next month" title="Next month"><og-icon name="right"></og-icon></button>
    <button class="btn sm ghost" v-if="year!==nowY||month!==nowM" @click="year=nowY;month=nowM;load()">This month</button>
    <span class="dtr-sp"></span><span class="small muted" v-if="busy">Loading {{title}}...</span>
  </div>

  <div class="callout warn" v-if="error"><og-icon name="alert"></og-icon><div>{{error}} <button class="link" @click="load">Try again</button></div></div>
  <div class="callout warn" v-else-if="d&&!d.linked"><og-icon name="alert"></og-icon><div>Your biometric record is not linked to your account yet, so your DTR cannot be shown. Ask HR to link your Personal Data Sheet to your HRMIS login.</div></div>

  <template v-else-if="d">
    <div class="dtr-sum" aria-live="polite">
      <span><b>{{stats.complete}}</b>complete {{stats.complete===1?'day':'days'}}</span>
      <span><b>{{stats.partial}}</b>incomplete</span>
      <span v-if="stats.none"><b>{{stats.none}}</b>without a time record</span>
      <span v-if="stats.away"><b>{{stats.away}}</b>on leave or official travel</span>
      <span v-if="stats.hol"><b>{{stats.hol}}</b>{{stats.hol===1?'holiday':'holidays'}}</span>
    </div>
    <div class="dtr-wrap"><table class="dtr-t">
      <thead><tr><th>Day</th><th>AM in</th><th>AM out</th><th>PM in</th><th>PM out</th><th v-if="showOt">Overtime</th><th v-if="showNight">Night</th><th>Notes</th></tr></thead>
      <tbody><tr v-for="x in days" :key="x.date" :class="{'dtr-we':x.dow>5||off(x),'dtr-today':x.date===today,'dtr-future':future(x)}">
        <td class="dtr-day">{{dayNo(x)}}<span>{{dow(x)}}</span></td>
        <td v-for="k in ['am_in','am_out','pm_in','pm_out']" :key="k" :class="{'dtr-none':!x[k]}">{{x[k]?t12(x[k]):'-'}}</td>
        <td v-if="showOt" :class="{'dtr-none':!x.ot_in&&!x.ot_out}">{{x.ot_in||x.ot_out?(t12(x.ot_in)||'?')+' - '+(t12(x.ot_out)||'?'):'-'}}</td>
        <td v-if="showNight" :class="{'dtr-none':!x.night_in&&!x.night_out}">{{x.night_in||x.night_out?(t12(x.night_in)||'?')+' - '+(t12(x.night_out)||'?'):'-'}}</td>
        <td class="dtr-note"><span v-for="(n,i) in notes(x)" :key="i" class="dtr-tag" :class="n.cls" :title="n.title">{{n.text}}<small v-if="n.sub">{{n.sub}}</small></span><template v-if="!notes(x).length&&x.dow>5">Weekend</template></td>
      </tr></tbody>
    </table></div>
    <p class="dtr-foot">{{holidayNote}} Times are as recorded by the biometrics. Late and undertime are not computed here; HR computes them from the office hours. If a time is wrong, ask HR to correct it at the source.</p>

  </template>
  <p class="small faint" v-else-if="busy">Loading your DTR...</p>
</section>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-dtr', component));
})();
