'use strict';
/* PGR-WORKSPACE v4.9.3 - Forgot password on the sign-in page: username + HRMIS email, then the emailed code signs the person in. See app/forgot.php. */
(() => {
    const $ = id => document.getElementById(id);
    const loginBox = $('loginBox'), box = $('forgotBox'), ask = $('forgotForm'), codeForm = $('forgotCodeForm');
    if (!loginBox || !box || !ask || !codeForm) return;
    const csrf = (document.querySelector('#loginForm input[name="csrf"]') || {}).value || '';
    const next = ($('next') || {}).value || '';
    let who = {username:'', email:''};
    async function post(action, extra = {}) {
        const body = new FormData();
        body.set('csrf', csrf); body.set('action', action); body.set('next', next);
        for (const [k, v] of Object.entries(extra)) body.set(k, v);
        const response = await fetch('forgot.php', {method:'POST', body, credentials:'same-origin', headers:{Accept:'application/json'}});
        if (!(response.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of an answer. Reload this page.');
        const data = await response.json();
        if (!response.ok || !data.success) throw Object.assign(Error(data.message || 'Please try again.'), {status:response.status});
        return data;
    }
    const appUrl = (n, standalone) => {
        n = n || '';
        if (/^#[A-Za-z0-9\/_-]{1,80}$/.test(n)) return './' + n;
        const d = n.match(/^dashboard\.php(#[A-Za-z0-9\/_-]{0,80})?$/); if (d) return './' + (d[1] || '');
        if (/^mobile\.php(#[A-Za-z0-9\/_-]{0,80})?$/.test(n)) return n;
        return standalone ? 'mobile.php#work' : './';
    };
    const show = forgot => {
        loginBox.hidden = forgot; box.hidden = !forgot;
        if (forgot) { ask.hidden = false; codeForm.hidden = true; $('fpError').textContent = ''; const u = document.querySelector('#loginForm input[name="username"]'); if (u && u.value && !$('fpUser').value) $('fpUser').value = u.value; ($('fpUser').value ? $('fpEmail') : $('fpUser')).focus(); }
        else { const p = $('password'); if (p) p.focus(); }
    };
    $('forgotOpen').addEventListener('click', () => show(true));
    $('forgotBack').addEventListener('click', async () => { show(false); try { await post('cancel'); } catch (e) { /* nothing to cancel */ } });

    async function send(button, errorEl) {
        button.disabled = true; errorEl.textContent = '';
        try {
            const data = await post('send', who);
            $('fpSent').textContent = data.message;
            ask.hidden = true; codeForm.hidden = false; $('fpCodeError').textContent = ''; $('fpCode').value = ''; $('fpCode').focus();
            return true;
        } catch (failure) { errorEl.textContent = failure.message; return false; }
    }
    ask.addEventListener('submit', async event => {
        event.preventDefault();
        const button = $('fpSend'); if (button.disabled) return;
        who = {username:$('fpUser').value.trim(), email:$('fpEmail').value.trim()};
        if (!who.username) { $('fpError').textContent = 'Enter your HRMIS username.'; $('fpUser').focus(); return; }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(who.email)) { $('fpError').textContent = 'Enter a valid email address.'; $('fpEmail').focus(); return; }
        button.textContent = 'Sending...';
        await send(button, $('fpError'));
        button.disabled = false; button.textContent = 'Email me a code';
    });
    const code = $('fpCode'), go = $('fpGo');
    code.addEventListener('input', () => { code.value = code.value.replace(/\D/g, '').slice(0, 6); if (code.value.length === 6) codeForm.requestSubmit(); });
    codeForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (go.disabled) return;
        if (!/^\d{6}$/.test(code.value)) { $('fpCodeError').textContent = 'Enter the 6-digit code from the email.'; code.focus(); return; }
        go.disabled = true; go.textContent = 'Checking...'; $('fpCodeError').textContent = '';
        try {
            const data = await post('verify', {code:code.value});
            const standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
            const target = (data.data && data.data.redirect) || next;
            window.location.assign(appUrl(target === './' ? (location.hash || '') : target, standalone));
        } catch (failure) {
            $('fpCodeError').textContent = failure.message; code.value = ''; code.focus();
            if (failure.status === 410 || failure.status === 429) { codeForm.hidden = true; ask.hidden = false; $('fpError').textContent = failure.message; }
            go.disabled = false; go.textContent = 'Verify and sign in';
        }
    });
    $('fpResend').addEventListener('click', async event => {
        const button = event.currentTarget;
        await send(button, $('fpCodeError'));
        setTimeout(() => { button.disabled = false; }, 15000);
    });
})();
