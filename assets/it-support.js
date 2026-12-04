'use strict';
/*
 * IT SUPPORT inside the Workspace shell (v4.7.1) - view 'it-support', component <og-it-support>.
 * IT Support is its own website (support folder). It is opened ONCE, in the background, as soon as the Workspace is ready:
 * the hidden frame posts the same one-time sign-in as the Home card (sso.php, to=it_support), and IT Support's dashboard loads
 * in it. From then on, opening IT Support only shows that frame - nothing loads, exactly like moving between Tracking screens.
 * Inside the Workspace, IT Support hides its own sidebar, top bar and brand (support/assets/embed.js) and sends its menu, badge
 * counts and current page here; the Workspace sidebar shows that menu and sends back the page to open.
 * Messages are only accepted from IT Support's origin and only from this frame.
 */
(() => {
const css = [
  '.its{display:block;min-height:420px}',
  '.its-frame{display:block;width:100%;height:100%;border:0;background:transparent;visibility:hidden}',
  '.its-frame.on{visibility:visible}'
].join('\n');
if (!document.getElementById('og-its-style')) { const st = document.createElement('style'); st.id = 'og-its-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st); }

const component = {
  name: 'og-it-support',
  props: { csrf: { type: String, default: '' }, url: { type: String, default: '' }, shown: { type: Boolean, default: false } },
  emits: ['state'],
  data() { return { ready: false, started: false, pad: '', box: {} }; },
  computed: { origin() { try { return new URL(this.url).origin; } catch (e) { return ''; } } },
  watch: { shown(v) { if (v) { this.start(); this.$nextTick(() => this.fit()); } } },
  mounted() {
    this._msg = e => this.onMessage(e);
    this._go = e => this.post({ its: 'go', hash: String(e.detail || '') });
    window.addEventListener('message', this._msg);
    window.addEventListener('its-go', this._go);
    this._fit = () => this.fit(); window.addEventListener('resize', this._fit); this.fit();
    // sign in in the background once the Workspace has settled; at once if IT Support is already the screen asked for
    this._t = setTimeout(() => this.start(), 0);
  },
  beforeUnmount() { clearTimeout(this._t); clearTimeout(this._fb); window.removeEventListener('message', this._msg); window.removeEventListener('its-go', this._go); window.removeEventListener('resize', this._fit); },
  methods: {
    start() {
      if (this.started || !this.$refs.form) return;
      this.started = true; this.$refs.form.submit();
      this._fb = setTimeout(() => { this.ready = true; }, 10000);   // sign-in did not finish (IT Support down, refused ticket): show whatever IT Support shows rather than a blank page
    },
    post(m) { const f = this.$refs.frame; if (f && f.contentWindow && this.origin) f.contentWindow.postMessage(m, this.origin); },
    /* the frame fills the page area edge to edge (the Workspace page padding is cancelled) and IT Support uses that same padding inside */
    fit() {
      const page = this.$el && this.$el.closest ? this.$el.closest('.page') : null;
      if (!page) return;
      const cs = getComputedStyle(page), t = cs.paddingTop, r = cs.paddingRight, b = cs.paddingBottom, l = cs.paddingLeft;
      const top = Math.round(page.getBoundingClientRect().top + window.scrollY) || 57;
      this.box = { margin: '-' + t + ' -' + r + ' -' + b + ' -' + l, height: 'calc(100vh - ' + top + 'px)' };
      const pad = [t, r, b, l].join(' ');
      if (pad !== this.pad) { this.pad = pad; this.post({ its: 'pad', pad }); }
    },
    onLoad() { this.fit(); this.post({ its: 'hello', pad: this.pad }); },
    onMessage(e) {
      const f = this.$refs.frame;
      if (!f || e.source !== f.contentWindow || e.origin !== this.origin || !e.data || e.data.its !== 'state') return;
      const d = e.data;
      if (d.ready) this.ready = true;
      this.$emit('state', { ready: !!d.ready, menu: Array.isArray(d.menu) ? d.menu : [], active: String(d.active || ''), title: String(d.title || '') });
    },
  },
  template: `<div class="its" :style="box">
    <iframe ref="frame" class="its-frame" :class="{on:ready}" name="itsFrame" title="IT Support" @load="onLoad"></iframe>
    <form ref="form" method="post" action="sso.php" target="itsFrame" hidden>
      <input type="hidden" name="csrf" :value="csrf"><input type="hidden" name="to" value="it_support"><input type="hidden" name="go" value="dashboard">
    </form>
  </div>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-it-support', component));
})();
