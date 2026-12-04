'use strict';
/* PGR-WORKSPACE v4.9.0 - the sign-in code step of index.php. */
(() => {
    const form = document.getElementById('otpForm');
    if (!form) return;
    const code = document.getElementById('otpCode'), go = document.getElementById('otpGo'), error = document.getElementById('otpError'), note = document.getElementById('otpNote');
    const csrf = form.querySelector('input[name="csrf"]').value, next = (document.getElementById('next') || {}).value || '';
    async function post(action, extra = {}) {
        const body = new FormData();
        body.set('csrf', csrf); body.set('action', action); body.set('next', next);
        for (const [k, v] of Object.entries(extra)) body.set(k, v);
        const response = await fetch('otp.php', {method:'POST', body, credentials:'same-origin', headers:{Accept:'application/json'}});
        if (!(response.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of an answer. Reload this page.');
        const data = await response.json();
        if (!response.ok || !data.success) throw Object.assign(Error(data.message || 'Please try again.'), {status:response.status});
        return data;
    }
    const appUrl = (n, standalone) => {   // v4.9.1: PGR-WORKSPACE opens at the site's own address ("./#travel", never "dashboard.php")
        n = n || '';
        if (/^#[A-Za-z0-9\/_-]{1,80}$/.test(n)) return './' + n;
        const d = n.match(/^dashboard\.php(#[A-Za-z0-9\/_-]{0,80})?$/); if (d) return './' + (d[1] || '');
        if (/^mobile\.php(#[A-Za-z0-9\/_-]{0,80})?$/.test(n)) return n;
        return standalone ? 'mobile.php#work' : './';
    };
    const goTo = target => {
        const standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        window.location.assign(appUrl(target === './' ? (location.hash || '') : target, standalone));
    };
    code.addEventListener('input', () => { code.value = code.value.replace(/\D/g, '').slice(0, 6); if (code.value.length === 6) form.requestSubmit(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (go.disabled) return;
        if (!/^\d{6}$/.test(code.value)) { error.textContent = 'Enter the 6-digit code from the email.'; code.focus(); return; }
        go.disabled = true; go.textContent = 'Checking...'; error.textContent = '';
        try { const data = await post('verify', {code:code.value}); goTo((data.data && data.data.redirect) || next); }
        catch (failure) {
            error.textContent = failure.message; code.value = ''; code.focus();
            if (failure.status === 401) setTimeout(() => window.location.assign('./'), 1500);
            go.disabled = false; go.textContent = 'Verify and continue';
        }
    });
    document.getElementById('otpResend').addEventListener('click', async event => {
        const button = event.currentTarget; button.disabled = true; error.textContent = ''; note.textContent = 'Sending a new code...';
        try { const data = await post('send'); if (data.data && data.data.redirect) { goTo(data.data.redirect); return; } note.textContent = 'A new code was sent to ' + ((data.data && data.data.to) || 'your email') + '. The earlier code no longer works.'; code.focus(); }
        catch (failure) { note.textContent = ''; error.textContent = failure.message; if (failure.status === 401) setTimeout(() => window.location.assign('./'), 1500); }
        finally { setTimeout(() => { button.disabled = false; }, 15000); }
    });
    document.getElementById('otpCancel').addEventListener('click', async () => {
        try { await post('cancel'); } catch (failure) { /* signed out anyway below */ }
        window.location.assign('./');
    });
})();
