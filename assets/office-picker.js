/*! OG office picker (v1.0, 27 Nov 2026): searchable destination-office dropdown for the workspace.
 *  <og-office-picker v-model="x" :options="[{value,tag,name,group}]" placeholder="..." aria-label="..." @change="..."/>
 *  The abbreviation ("tag") is shown first, in bold; the box at the top of the list filters on every keystroke.
 *  The list is rendered inline (not teleported) so the modal focus trap in og.js never takes focus away from the search box. */
(function () {
  'use strict';
  var css = [
    '.opk{position:relative;display:block;width:100%}',
    '.opk-trigger{display:flex;align-items:center;gap:8px;width:100%;min-height:var(--tap,36px);padding:5px 9px;text-align:left;font:inherit;font-size:14px;color:var(--text);background:var(--surface);border:1px solid var(--border-strong);border-radius:var(--radius);cursor:pointer;transition:border-color .12s,box-shadow .12s}',
    '.opk-trigger:hover{border-color:var(--accent-line)}',
    '.opk-trigger:focus-visible,.opk.is-open .opk-trigger{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px var(--accent-line)}',
    '.opk-value{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
    '.opk-placeholder{color:var(--text-3)}',
    '.opk-caret{flex:0 0 auto;width:7px;height:7px;border-right:2px solid var(--text-3);border-bottom:2px solid var(--text-3);transform:rotate(45deg) translateY(-2px)}',
    '.opk-tag{font-weight:700;color:var(--navy-700,var(--accent));white-space:nowrap}',
    '.opk-name{color:var(--text)}',
    '.opk-sub{color:var(--text-3);font-size:13px;margin-left:6px}',
    '.opk-panel{position:fixed;z-index:85;display:flex;flex-direction:column;background:var(--surface);border:1px solid var(--border-strong);border-radius:var(--radius-lg,10px);box-shadow:0 14px 36px rgba(14,28,58,.22);overflow:hidden;font-size:14px;font-weight:400;text-align:left}',
    '.opk-searchrow{flex:0 0 auto;padding:8px;border-bottom:1px solid var(--border);background:var(--panel,var(--hover))}',
    '.opk-panel .opk-search{min-height:34px}',
    '.opk-list{flex:1 1 auto;margin:0;padding:4px 0;list-style:none;overflow-y:auto;overscroll-behavior:contain}',
    '.opk-group{padding:8px 12px 3px;font-size:12px;font-weight:600;color:var(--text-3)}',
    '.opk-item{display:grid;grid-template-columns:minmax(84px,150px) 1fr;column-gap:10px;align-items:baseline;padding:7px 12px;cursor:pointer;color:var(--text)}',
    '.opk-item.is-solo{grid-template-columns:1fr}',
    '.opk-item.is-active{background:var(--accent-soft,var(--hover))}',
    '.opk-item.is-selected{box-shadow:inset 3px 0 0 var(--accent)}',
    '.opk-item .opk-tag,.opk-item .opk-name{overflow-wrap:anywhere}',
    '.opk-hit{background:#fff0a3;color:inherit;border-radius:2px}',
    '.opk-empty{padding:14px 12px;color:var(--text-2)}',
    '.opk-foot{flex:0 0 auto;padding:5px 12px;border-top:1px solid var(--border);font-size:12px;color:var(--text-3)}',
    '@media (max-width:600px){.opk-item{grid-template-columns:1fr;row-gap:1px}}'
  ].join('\n');
  if (!document.getElementById('og-opk-style')) {
    var st = document.createElement('style'); st.id = 'og-opk-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st);
  }

  var seq = 0;
  function norm(s) { return String(s == null ? '' : s).toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim(); }

  var component = {
    name: 'og-office-picker',
    props: {
      modelValue: { type: String, default: '' },
      options: { type: Array, default: function () { return []; } },
      placeholder: { type: String, default: 'Select an office' },
      ariaLabel: { type: String, default: 'Office' },
      disabled: { type: Boolean, default: false },
      allowEmpty: { type: Boolean, default: true },   // false: the placeholder row ("Floating...") is not a choice
      limit: { type: Number, default: 0 },             // >0: at most this many rows are drawn (long lists such as every HRMIS employee); typing narrows them
      noun: { type: String, default: 'office' },        // used in the footer and the "no match" line
      searchPlaceholder: { type: String, default: 'Type an office or abbreviation' }
    },
    emits: ['update:modelValue', 'change'],
    data: function () { return { open: false, q: '', active: -1, pos: {}, uid: 'ogopk' + (++seq) }; },
    computed: {
      current: function () {
        var v = this.modelValue == null ? '' : String(this.modelValue);
        if (v === '') return null;
        for (var i = 0; i < this.options.length; i++) if (String(this.options[i].value) === v) return this.options[i];
        return null;
      },
      tokens: function () { var n = norm(this.q); return n ? n.split(' ') : []; },
      /** Rows to show: group headings + options normally; ranked matches only while searching. */
      rows: function () { var all = this.all, lim = this.limit; if (!lim) return all; var out = [], n = 0; for (var i = 0; i < all.length && n < lim; i++) { out.push(all[i]); if (all[i].kind === 'opt' && !all[i].placeholder) n++; } return out; },
      matchCount: function () { var n = 0; for (var i = 0; i < this.all.length; i++) if (this.all[i].kind === 'opt' && !this.all[i].placeholder) n++; return n; },
      all: function () {
        var opts = this.options, out = [], i, o, t;
        if (!this.tokens.length) {
          if (this.allowEmpty) out.push({ kind: 'opt', value: '', tag: '', name: this.placeholder, placeholder: true });
          var last = null;
          for (i = 0; i < opts.length; i++) {
            o = opts[i];
            if (o.group && o.group !== last) { out.push({ kind: 'group', label: o.group }); last = o.group; }
            out.push({ kind: 'opt', value: String(o.value), tag: o.tag || '', name: o.name, sub: o.sub || '', group: o.group });
          }
          return out;
        }
        var q = norm(this.q), scored = [], seen = {};
        for (i = 0; i < opts.length; i++) {
          o = opts[i];
          if (seen[String(o.value)]) continue;   // an office listed under "Frequent" and again under "Offices" is one result
          seen[String(o.value)] = 1;
          var hay = norm((o.tag || '') + ' ' + o.name + ' ' + (o.sub || '')), ok = true;
          for (t = 0; t < this.tokens.length; t++) if (hay.indexOf(this.tokens[t]) === -1) { ok = false; break; }
          if (!ok) continue;
          var nt = norm(o.tag), nn = norm(o.name);
          var s = nt === q ? 0 : nt.indexOf(this.tokens[0]) === 0 ? 1 : nn.indexOf(this.tokens[0]) === 0 ? 2 : 3;
          scored.push({ s: s, n: i, r: { kind: 'opt', value: String(o.value), tag: o.tag || '', name: o.name, sub: o.sub || '', group: o.group } });
        }
        scored.sort(function (a, b) { return a.s - b.s || a.n - b.n; });
        return scored.map(function (x) { return x.r; });
      },
      plural: function () { return this.noun === 'person' ? 'people' : this.noun + 's'; },
      optCount: function () { var n = 0; for (var i = 0; i < this.rows.length; i++) if (this.rows[i].kind === 'opt' && !this.rows[i].placeholder) n++; return n; }
    },
    watch: {
      q: function () { this.active = this.firstOpt(); },
      options: function () { if (this.open) this.$nextTick(this.place); }
    },
    methods: {
      /** Splits text into {t, hit} pieces so matches can be marked without v-html. */
      parts: function (text) {
        text = String(text == null ? '' : text);
        if (!this.tokens.length) return [{ t: text, hit: false }];
        var low = text.toLowerCase(), spans = [], i, from, at;
        for (i = 0; i < this.tokens.length; i++) { from = 0; while ((at = low.indexOf(this.tokens[i], from)) !== -1) { spans.push([at, at + this.tokens[i].length]); from = at + this.tokens[i].length; } }
        if (!spans.length) return [{ t: text, hit: false }];
        spans.sort(function (a, b) { return a[0] - b[0]; });
        var m = [spans[0]];
        for (i = 1; i < spans.length; i++) { var l = m[m.length - 1]; if (spans[i][0] <= l[1]) l[1] = Math.max(l[1], spans[i][1]); else m.push(spans[i]); }
        var out = [], pos = 0;
        for (i = 0; i < m.length; i++) { if (m[i][0] > pos) out.push({ t: text.slice(pos, m[i][0]), hit: false }); out.push({ t: text.slice(m[i][0], m[i][1]), hit: true }); pos = m[i][1]; }
        if (pos < text.length) out.push({ t: text.slice(pos), hit: false });
        return out;
      },
      firstOpt: function () {
        var cur = this.current ? String(this.current.value) : '';
        if (!this.tokens.length) { for (var j = 0; j < this.rows.length; j++) if (this.rows[j].kind === 'opt' && this.rows[j].value === cur) return j; }
        for (var i = 0; i < this.rows.length; i++) if (this.rows[i].kind === 'opt') return i;
        return -1;
      },
      toggle: function () { this.open ? this.close(true) : this.show(); },
      show: function () {
        if (this.disabled || this.open) return;
        this.q = ''; this.open = true; this.active = this.firstOpt();
        document.addEventListener('mousedown', this.outside, true);
        window.addEventListener('resize', this.place);
        window.addEventListener('scroll', this.onScroll, true);
        var self = this;
        this.$nextTick(function () { self.place(); if (self.$refs.search) self.$refs.search.focus(); self.reveal(); });
      },
      close: function (refocus) {
        if (!this.open) return;
        this.open = false;
        document.removeEventListener('mousedown', this.outside, true);
        window.removeEventListener('resize', this.place);
        window.removeEventListener('scroll', this.onScroll, true);
        if (refocus && this.$refs.trigger) this.$refs.trigger.focus();
      },
      outside: function (e) { if (this.$refs.root && !this.$refs.root.contains(e.target)) this.close(false); },
      onScroll: function (e) { if (this.$refs.panel && this.$refs.panel.contains(e.target)) return; this.place(); },
      /** Fixed position under the trigger (above when short of room); corrects itself if an ancestor offsets fixed positioning. */
      place: function () {
        var t = this.$refs.trigger, p = this.$refs.panel;
        if (!t || !p) return;
        var r = t.getBoundingClientRect(), vh = window.innerHeight, vw = window.innerWidth;
        var width = Math.max(r.width, Math.min(480, vw - 16));
        var left = Math.min(Math.max(8, r.left), Math.max(8, vw - width - 8));
        var below = vh - r.bottom - 12, above = r.top - 12, useAbove = below < 240 && above > below;
        var room = Math.max(170, Math.min(useAbove ? above : below, 460));
        var s = p.style;
        s.width = width + 'px'; s.left = left + 'px'; s.maxHeight = room + 'px'; s.right = 'auto';
        if (useAbove) { s.top = 'auto'; s.bottom = (vh - r.top + 4) + 'px'; } else { s.bottom = 'auto'; s.top = (r.bottom + 4) + 'px'; }
        var l = this.$refs.list; if (l) l.style.maxHeight = Math.max(110, room - 86) + 'px';
        var pr = p.getBoundingClientRect(), wantTop = useAbove ? (r.top - 4 - pr.height) : (r.bottom + 4);
        var dx = pr.left - left, dy = pr.top - wantTop;
        if (Math.abs(dx) > 1 || Math.abs(dy) > 1) {   // an ancestor with a transform makes "fixed" relative to itself
          s.left = (left - dx) + 'px';
          if (useAbove) s.bottom = ((vh - r.top + 4) + dy) + 'px'; else s.top = ((r.bottom + 4) - dy) + 'px';
        }
      },
      reveal: function () {
        var l = this.$refs.list; if (!l) return;
        var el = l.querySelector('.opk-item.is-active'); if (!el) return;
        var top = el.offsetTop, bottom = top + el.offsetHeight;
        if (top < l.scrollTop) l.scrollTop = Math.max(0, top - 26); else if (bottom > l.scrollTop + l.clientHeight) l.scrollTop = bottom - l.clientHeight + 6;
      },
      move: function (step) {
        var n = this.rows.length; if (!n) return;
        var k = this.active, tries = 0;
        do { k += step; if (k < 0) k = n - 1; if (k >= n) k = 0; tries++; } while (tries <= n && this.rows[k].kind !== 'opt');
        this.active = k; var self = this; this.$nextTick(function () { self.reveal(); });
      },
      onKey: function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); this.move(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); this.move(-1); }
        else if (e.key === 'Enter') { e.preventDefault(); if (this.active >= 0) this.choose(this.rows[this.active]); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); this.close(true); }   // closes the list only, not the dialog behind it
        else if (e.key === 'Tab') { this.close(false); }
      },
      choose: function (row) {
        if (!row || row.kind !== 'opt') return;
        var changed = row.value !== (this.modelValue == null ? '' : String(this.modelValue));
        this.close(true);
        if (changed) { this.$emit('update:modelValue', row.value); this.$emit('change', row.value); }
      }
    },
    beforeUnmount: function () {
      document.removeEventListener('mousedown', this.outside, true);
      window.removeEventListener('resize', this.place);
      window.removeEventListener('scroll', this.onScroll, true);
    },
    template: '' +
      '<span class="opk" ref="root" :class="{\'is-open\':open}">' +
        '<button type="button" class="opk-trigger" ref="trigger" :disabled="disabled" aria-haspopup="listbox" :aria-expanded="open?\'true\':\'false\'" :aria-label="ariaLabel" @click="toggle" @keydown.down.prevent="show" @keydown.up.prevent="show">' +
          '<span v-if="current" class="opk-value"><span v-if="current.tag" class="opk-tag">({{current.tag}})</span> <span class="opk-name">{{current.name}}</span><span v-if="current.sub" class="opk-sub">{{current.sub}}</span></span>' +
          '<span v-else class="opk-value opk-placeholder">{{placeholder}}</span>' +
          '<span class="opk-caret" aria-hidden="true"></span>' +
        '</button>' +
        '<span v-if="open" class="opk-panel" ref="panel" role="presentation">' +
          '<span class="opk-searchrow"><input type="text" class="opk-search" ref="search" v-model="q" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="true" :aria-controls="uid+\'-l\'" :aria-activedescendant="active>=0?uid+\'-o\'+active:null" :placeholder="searchPlaceholder" :aria-label="\'Search \'+plural" @keydown="onKey"></span>' +
          '<ul class="opk-list" ref="list" :id="uid+\'-l\'" role="listbox" @click.prevent @mousedown.prevent>' +
            '<template v-for="(r,i) in rows" :key="i">' +
              '<li v-if="r.kind===\'group\'" class="opk-group" role="presentation">{{r.label}}</li>' +
              '<li v-else :id="uid+\'-o\'+i" class="opk-item" role="option" :class="{\'is-active\':i===active,\'is-selected\':r.value===(modelValue==null?\'\':String(modelValue)),\'is-solo\':!r.tag}" :aria-selected="r.value===(modelValue==null?\'\':String(modelValue))?\'true\':\'false\'" @click="choose(r)" @mousemove="active=i">' +
                '<span v-if="r.tag" class="opk-tag">(<template v-for="(p,k) in parts(r.tag)" :key="k"><mark v-if="p.hit" class="opk-hit">{{p.t}}</mark><template v-else>{{p.t}}</template></template>)</span>' +
                '<span class="opk-name"><template v-for="(p,k) in parts(r.name)" :key="k"><mark v-if="p.hit" class="opk-hit">{{p.t}}</mark><template v-else>{{p.t}}</template></template><span v-if="r.sub" class="opk-sub"><template v-for="(p,k) in parts(r.sub)" :key="k"><mark v-if="p.hit" class="opk-hit">{{p.t}}</mark><template v-else>{{p.t}}</template></template></span></span>' +
              '</li>' +
            '</template>' +
            '<li v-if="!optCount && tokens.length" class="opk-empty" role="presentation">No {{noun}} matches “{{q.trim()}}”. Try another part of the name.</li>' +
          '</ul>' +
          '<span class="opk-foot" aria-live="polite">{{tokens.length ? matchCount + \' \' + (matchCount===1 ? noun + \' matches\' : plural + \' match\') + (optCount<matchCount?\', showing the first \'+optCount+\'. Keep typing to narrow it.\':\'\') : (optCount<matchCount ? \'Showing \'+optCount+\' of \'+matchCount+\'. Type a name to find anyone.\' : \'Type to search. Arrow keys and Enter to choose.\')}}</span>' +
        '</span>' +
      '</span>'
  };

  (window.OG_PLUGINS = window.OG_PLUGINS || []).push(function (app) { app.component('og-office-picker', component); });
})();
