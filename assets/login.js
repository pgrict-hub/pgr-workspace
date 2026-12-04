'use strict';
const appUrl = (n, standalone) => {   // v4.9.1: PGR-WORKSPACE opens at the site's own address ("./#travel", never "dashboard.php")
    n = n || '';
    if (/^#[A-Za-z0-9\/_-]{1,80}$/.test(n)) return './' + n;
    const d = n.match(/^dashboard\.php(#[A-Za-z0-9\/_-]{0,80})?$/); if (d) return './' + (d[1] || '');
    if (/^mobile\.php(#[A-Za-z0-9\/_-]{0,80})?$/.test(n)) return n;
    return standalone ? 'mobile.php#work' : './';
};
const password = document.getElementById('password');
document.getElementById('showPassword').addEventListener('click', event => {
    const show = password.type === 'password';
    password.type = show ? 'text' : 'password';
    event.currentTarget.textContent = show ? 'Hide' : 'Show';
    event.currentTarget.setAttribute('aria-pressed', String(show));
    event.currentTarget.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
});
document.getElementById('loginForm').addEventListener('submit', async event => {
    event.preventDefault();
    const button = document.getElementById('signIn'), error = document.getElementById('loginError');
    if (button.disabled) return;
    button.disabled = true; button.textContent = 'Signing in…'; error.textContent = '';
    const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 45000);
    try {
        const response = await fetch('login.php', {method:'POST', body:new FormData(event.target), credentials:'same-origin', headers:{Accept:'application/json'}, signal:controller.signal});
        if (!(response.headers.get('Content-Type') || '').includes('application/json')) throw Error('The server returned a page instead of a login response. Check that this address opens the OG folder.');
        const data = await response.json();
        if (!response.ok || !data.success) throw Error(data.message || 'Unable to sign in.');
        if (data.data && data.data.otp) {   // v4.9.0: the emailed sign-in code comes next (the same page shows it)
            const back = (document.getElementById('next') || {}).value || '';
            window.location.assign('./' + (back ? '?next=' + encodeURIComponent(back) : ''));
            return;
        }
        // back to the screen that asked for sign-in (only OG's own pages); the installed phone app opens its phone screens
        // branded loading view while the workspace opens
        const boot = document.createElement('div'); boot.className = 'og-boot'; boot.setAttribute('role', 'status');
        boot.innerHTML = '<img src="assets/icons/icon-192.png" alt=""><h1>PGR-WORKSPACE</h1><div class="og-spin" aria-hidden="true"></div><p>Opening your workspace…</p>';
        document.body.appendChild(boot);
        const next = (document.getElementById('next') || {}).value || (location.hash || '');
        const standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        window.location.assign(appUrl(next, standalone));
    } catch (failure) {
        error.textContent = failure.name === 'AbortError' ? 'Sign-in took too long. Please try again.' : failure.message;
        button.disabled = false; button.textContent = 'Continue';
    } finally { clearTimeout(timer); }
});
