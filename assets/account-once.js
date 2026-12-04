'use strict';
/*
 * PGR-WORKSPACE v4.11.0 - one-time account check after a password sign-in (account_once.php, app/account_once.php).
 * Plain script (no Vue) so it works the same on the desktop and phone screens. Asks once; it cannot be closed without saving.
 * Saving the same password / email counts as done. Passwords are sent once and cleared from the page at once.
 */
(() => {
  const csrf = () => (document.querySelector('meta[name="og-csrf"]') || {}).content || '';
  const el = (tag, attrs = {}, kids = []) => {
    const n = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
      if (k === 'text') n.textContent = v; else if (v === true) n.setAttribute(k, ''); else if (v !== false && v != null) n.setAttribute(k, v);
    }
    for (const c of [].concat(kids)) if (c) n.appendChild(c);
    return n;
  };
  const STYLE = `
.ao-back{position:fixed;inset:0;z-index:2147483000;background:var(--scrim-dark,rgba(20,30,45,.45));display:grid;place-items:center;padding:16px;overflow-y:auto}
.ao-box{width:min(460px,100%);background:var(--surface,#fff);color:var(--text,#1f2a37);border-radius:10px;box-shadow:var(--shadow,0 9px 24px rgba(20,30,45,.2));font:14px/1.45 var(--font,system-ui,sans-serif);outline:none}
.ao-head{padding:18px 20px 6px}.ao-head h2{margin:0;font-size:18px;font-weight:600}.ao-head p{margin:6px 0 0;color:var(--text-2,#4b5768);font-size:13px}
.ao-body{padding:8px 20px 4px;display:grid;gap:12px}
.ao-f{display:grid;gap:4px;font-weight:500;font-size:13px}.ao-f input{box-sizing:border-box;width:100%;height:40px;margin:0;font:inherit;font-weight:400;padding:0 10px;border:1px solid var(--border-input,#8090a3);border-radius:var(--radius,5px);background:var(--surface,#fff);color:inherit}
.ao-check input{width:16px;height:16px;margin:0}
.ao-f input:focus-visible{outline:2px solid var(--accent,#1a5fb4);outline-offset:1px}.ao-f input[readonly]{background:var(--bg-2,#f4f6f9);color:var(--text-2,#4b5768)}
.ao-hint{font-weight:400;color:var(--text-3,#596577);font-size:12px}.ao-check{display:flex;gap:8px;align-items:center;font-size:13px}
.ao-msg{padding:8px 10px;border-radius:var(--radius,5px);font-size:13px}.ao-msg.err{background:#fdecea;color:var(--danger,#c4402f)}.ao-msg.ok{background:#e7f5ef;color:#1d6b4a}
.ao-foot{display:flex;flex-wrap:wrap-reverse;justify-content:space-between;align-items:center;gap:12px;padding:14px 20px 18px}.ao-foot button{white-space:nowrap}.ao-acts{margin-left:auto}
.ao-btn{font:inherit;font-weight:600;border-radius:var(--radius,5px);padding:9px 16px;min-height:40px;cursor:pointer;border:1px solid var(--accent,#1a5fb4);background:var(--accent,#1a5fb4);color:var(--on-accent,#fff)}
.ao-btn:disabled{opacity:.6;cursor:default}.ao-btn.ao-sec{background:var(--surface,#fff);color:var(--text,#1f2a37);border-color:var(--border-input,#8090a3)}.ao-acts{display:flex;gap:8px}.ao-link{font:inherit;font-size:13px;background:none;border:0;color:var(--text-2,#4b5768);text-decoration:underline;cursor:pointer;padding:6px 0}
@media (prefers-reduced-motion:no-preference){.ao-box{animation:ao-in .16s ease-out}}@keyframes ao-in{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}`;

  async function call(method, body) {
    const opt = {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}};
    if (body) { opt.headers['Content-Type'] = 'application/json'; opt.headers['X-CSRF-Token'] = csrf(); opt.body = JSON.stringify(body); }
    const res = await fetch('account_once.php', opt);
    if (!(res.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of data (HTTP ' + res.status + '). Reload and try again.');
    const j = await res.json();
    if (!res.ok || !j.success) throw Error(j.message || 'Your account could not be saved.');
    return j;
  }

  function open(s) {
    if (document.querySelector('.ao-back')) return;
    document.head.appendChild(el('style', {text: STYLE}));
    const before = document.activeElement;
    const field = (label, input, hint) => el('label', {class:'ao-f'}, [el('span', {text: label}), input, hint ? el('span', {class:'ao-hint', text: hint}) : null]);
    const pw = attrs => el('input', Object.assign({type:'password', maxlength:'200', autocomplete:'new-password'}, attrs));
    const user = el('input', {type:'text', value: s.username, readonly: !s.username_editable, maxlength:'50', autocomplete:'username', autocapitalize:'none', spellcheck:'false'});
    const email = el('input', {type:'email', value: s.email || '', maxlength:'100', autocomplete:'email', readonly: !s.email_editable, placeholder: s.email_editable ? 'name@example.com' : 'None on record'});
    const current = pw({autocomplete:'current-password', required: true});
    const next = pw({}), again = pw({});
    const show = el('input', {type:'checkbox'});
    const msg = el('div', {class:'ao-msg', role:'alert', hidden: true});
    const save = el('button', {class:'ao-btn', type:'submit', text:'Save and continue'});
    const out = el('button', {class:'ao-link', type:'button', text:'Sign out'});
    const skip = el('button', {class:'ao-btn ao-sec', type:'button', text:'Skip'});
    const emailHint = s.email_editable
      ? (s.email_required ? 'Required. Your sign-in codes are sent here.' : 'Your sign-in codes are sent here. Change it if it is wrong.')
      : 'Your sign-in codes are sent here. To change it, contact the ICT office.';
    const form = el('form', {novalidate: true}, [
      el('div', {class:'ao-head'}, [el('h2', {id:'ao-t', text:'Check your account'}),
        el('p', {text:'Please check this once. Your username, password and email are the same for PGR-WORKSPACE, the employee portal, DMTS and GAD. Choose Skip to keep everything as it is.'})]),
      el('div', {class:'ao-body'}, [
        field('Username', user, s.username_editable ? 'Change it only if you want a new one. 3 to 50 characters: letters, numbers, dot, underscore or hyphen. It also changes in DMTS and GAD.' : 'Your HRMIS username stays the same.'),
        field('Email address', email, emailHint),
        field('Current password', current, null),
        field('New password', next, 'Optional. Leave blank to keep your current password. At least ' + (s.min_password || 3) + ' characters.'),
        field('New password again', again, null),
        el('label', {class:'ao-check'}, [show, el('span', {text:'Show the passwords while I type'})]),
        msg]),
      el('div', {class:'ao-foot'}, [out, el('div', {class:'ao-acts'}, [skip, save])])]);
    const box = el('div', {class:'ao-box', role:'dialog', 'aria-modal':'true', 'aria-labelledby':'ao-t', tabindex:'-1'}, [form]);
    const back = el('div', {class:'ao-back'}, [box]);
    document.body.appendChild(back);
    const prevOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden';
    (s.email_required ? email : current).focus();

    show.addEventListener('change', () => { for (const i of [current, next, again]) i.type = show.checked ? 'text' : 'password'; });
    back.addEventListener('keydown', e => {   // keep the keyboard inside the dialog; Escape does not close it (it must be saved)
      if (e.key === 'Escape') { e.preventDefault(); return; }
      if (e.key !== 'Tab') return;
      const f = [...box.querySelectorAll('input:not([disabled]),button:not([disabled])')].filter(n => !n.readOnly || n.type === 'checkbox');
      if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    const say = (text, ok) => { msg.hidden = !text; msg.textContent = text || ''; msg.className = 'ao-msg ' + (ok ? 'ok' : 'err'); msg.setAttribute('role', ok ? 'status' : 'alert'); };
    const busy = on => { for (const n of [user, email, current, next, again, show, save, out, skip]) n.disabled = on; save.textContent = on ? 'Saving...' : 'Save and continue'; };
    const close = () => { back.remove(); document.body.style.overflow = prevOverflow; if (before && before.focus) before.focus(); };
    skip.addEventListener('click', async () => {   // nothing changes; it is not shown again
      say(''); busy(true);
      try { current.value = next.value = again.value = ''; await call('POST', {csrf: csrf(), skip: true}); close(); }
      catch (err) { say(err.message); busy(false); }
    });

    form.addEventListener('submit', async e => {
      e.preventDefault(); say('');
      const uname = user.value.trim();
      if (s.username_editable && uname !== s.username && !/^[A-Za-z0-9._-]{3,50}$/.test(uname)) { say('A username has 3 to 50 characters: letters, numbers, dot, underscore or hyphen.'); user.focus(); return; }
      if (s.email_editable && !email.value.trim() && s.email_required) { say('Enter your email address.'); email.focus(); return; }
      if (s.email_editable && email.value.trim() && !email.checkValidity()) { say('Enter a valid email address.'); email.focus(); return; }
      if (!current.value) { say('Enter your current password.'); current.focus(); return; }
      if (next.value || again.value) {
        if (next.value.length < (s.min_password || 3)) { say('The new password must be at least ' + (s.min_password || 3) + ' characters.'); next.focus(); return; }
        if (next.value !== again.value) { say('The new passwords do not match.'); again.focus(); return; }
      }
      busy(true);
      try {
        const j = await call('POST', {csrf: csrf(), current: current.value, new: next.value, confirm: again.value, email: s.email_editable ? email.value.trim() : '', username: s.username_editable ? uname : ''});
        current.value = next.value = again.value = '';
        say(j.message || 'Saved.', true); save.textContent = 'Saved';
        setTimeout(close, j.data && j.data.username_changed ? 4000 : 1400);   // a new username: time to read the sign-in note
      } catch (err) {
        current.value = ''; say(err.message); busy(false); current.focus();
      }
    });
    out.addEventListener('click', async () => {
      busy(true);
      try { await fetch('api.php', {method:'POST', credentials:'same-origin', headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-Token': csrf()}, body: JSON.stringify({action:'logout', csrf: csrf()})}); } catch (e) {}
      window.location.assign('./');
    });
  }

  async function start() {
    try { const j = await call('GET'); if (j.data && j.data.due) open(j.data); } catch (e) { /* never blocks the workspace */ }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
