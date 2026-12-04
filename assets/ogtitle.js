/* PGR-WORKSPACE v3.73 — tab title alert. While the tab is in the background (or the window has no focus) and there is something unread in Chats,
 * the title blinks between "(2) New Message" (or "(2) Buzz!") and the normal title. The "(N)" stays in the title until everything is read.
 * Nothing is sent anywhere; the text never contains a name or message text. */
(function () {
  if (window.ogTitle) return;
  const el = document.querySelector('title') || document.head.appendChild(document.createElement('title'));
  let base = document.title, unread = 0, label = 'New Message', timer = null, phase = 0, mine = '';
  const away = () => document.hidden || !document.hasFocus();
  const put = t => { mine = t; if (document.title !== t) document.title = t; };
  function render() {
    if (unread <= 0) { stop(); put(base); return; }
    if (away()) { start(); put(phase ? '(' + unread + ') ' + label : base); }
    else { stop(); put('(' + unread + ') ' + base); }
  }
  function start() { if (!timer) timer = setInterval(() => { phase = phase ? 0 : 1; render(); }, 1000); }
  function stop() { if (timer) { clearInterval(timer); timer = null; } phase = 0; }
  try { new MutationObserver(() => { if (document.title === mine) return; base = document.title.replace(/^\(\d+\)\s*/, ''); render(); }).observe(el, {childList: true, characterData: true, subtree: true}); } catch (e) {}
  ['visibilitychange', 'focus', 'blur'].forEach(ev => (ev === 'visibilitychange' ? document : window).addEventListener(ev, () => { phase = 0; render(); }));
  window.ogTitle = {
    /* total unread messages from Chats (0 clears the alert) */
    sync(n) { n = Math.max(0, Number(n) || 0); if (n === unread) return; if (n > unread) label = label === 'Buzz!' && Date.now() - (this._b || 0) < 60000 ? label : 'New Message'; unread = n; render(); },
    /* kind of the newest arrival: 'buzz' or 'message' */
    note(kind) { if (kind === 'buzz') { label = 'Buzz!'; this._b = Date.now(); } else if (Date.now() - (this._b || 0) > 60000) label = 'New Message'; render(); },
    clear() { unread = 0; render(); },
  };
})();
