'use strict';
/*
 * MEETINGS inside the Workspace shell (v5.1.0) - view 'meetings', component <og-meetings>.
 * Meetings (meet5.php, LiveKit) is shown in a frame that fills the page area under the Workspace header and next to its sidebar,
 * like IT Support. The frame is opened the first time the screen is shown and then KEPT, so a meeting in progress keeps running
 * (camera, microphone, sound) while the person opens other Workspace screens, and coming back shows the meeting as it was.
 * meet5.php?embed=1 drops its own "Back to Workspace" link and takes the Workspace page padding and typeface.
 * Guest links (join.php) and links to meet5.php?c=CODE still open the page on its own.
 */
(() => {
const css = [
  '.mtg{display:block;min-height:420px}',
  '.mtg-frame{display:block;width:100%;height:100%;border:0;background:transparent}'
].join('\n');
if (!document.getElementById('og-mtg-style')) { const st = document.createElement('style'); st.id = 'og-mtg-style'; st.appendChild(document.createTextNode(css)); document.head.appendChild(st); }

const component = {
  name: 'og-meetings',
  props: { shown: { type: Boolean, default: false } },
  data() { return { src: '', box: {} }; },
  watch: { shown(v) { if (v) { this.start(); this.$nextTick(() => this.fit()); } } },
  mounted() {
    this._fit = () => this.fit(); window.addEventListener('resize', this._fit);
    if (this.shown) { this.start(); this.$nextTick(() => this.fit()); }
  },
  beforeUnmount() { window.removeEventListener('resize', this._fit); },
  methods: {
    /* load the page once, the first time the screen is opened; a meeting code in the address (#meetings?c=CODE) is passed on */
    start() {
      if (this.src) return;
      const m = /(?:[?&]c=|^#meetings\/)([A-Za-z0-9-]{1,40})/.exec(String(location.hash || ''));
      const code = window.OG_MEET_CODE || (m ? m[1] : ''); window.OG_MEET_CODE = '';   // v5.4.0: og.js keeps the code of #meetings/CODE
      this.src = 'meet5.php?embed=1' + (code ? '&c=' + encodeURIComponent(code) : '');
    },
    /* the frame fills the page area edge to edge (the Workspace page padding is cancelled); the page inside uses that padding itself */
    fit() {
      const page = this.$el && this.$el.closest ? this.$el.closest('.page') : null;
      if (!page) return;
      const cs = getComputedStyle(page), t = cs.paddingTop, r = cs.paddingRight, b = cs.paddingBottom, l = cs.paddingLeft;
      const top = Math.round(page.getBoundingClientRect().top + window.scrollY) || 57;
      const vh = (window.CSS && CSS.supports && CSS.supports('height', '100dvh')) ? '100dvh' : '100vh';   // v5.4.1: phones - the visible height, not the height under the address bar
      this.box = { margin: '-' + t + ' -' + r + ' -' + b + ' -' + l, height: 'calc(' + vh + ' - ' + top + 'px)' };
    },
  },
  template: `<div class="mtg" :style="box">
    <iframe v-if="src" class="mtg-frame" :src="src" title="Meetings" allow="camera; microphone; display-capture; fullscreen; autoplay; clipboard-write" allowfullscreen></iframe>
  </div>`,
};
(window.OG_PLUGINS = window.OG_PLUGINS || []).push(app => app.component('og-meetings', component));
})();
