'use strict';
window.CAAttendance = {
    data() { return {busy: false, error: '', markup: '', current: 'attendance/index.php', controller: null}; },
    template: '<div class="ca-shell"><p v-if="error" class="callout warn" role="alert">{{error}}</p><p v-if="busy" role="status">Loading…</p><div ref="content" :aria-busy="busy" v-html="markup" @click="navigate" @submit="submit"></div></div>',
    mounted() { this.load(this.current); },
    beforeUnmount() { if (this.controller) this.controller.abort(); },
    methods: {
        async load(url, options = {}) {
            if (this.busy) return;
            this.busy = true;
            this.error = '';
            this.controller = new AbortController();
            try {
                let response = await fetch(url, {...options, headers: {'X-CA-Shell': '1'}, credentials: 'same-origin', signal: this.controller.signal});
                if (response.headers.get('content-type')?.includes('application/json')) {
                    const result = await response.json();
                    if (!response.ok || !Number.isSafeInteger(result.saved_event) || result.saved_event < 1) {
                        throw new Error('The event save returned an unexpected response. Reload the event list before retrying.');
                    }
                    const savedUrl = new URL(response.url);
                    savedUrl.search = '?event=' + result.saved_event;
                    response = await fetch(savedUrl.href, {headers: {'X-CA-Shell': '1'}, credentials: 'same-origin', signal: this.controller.signal});
                }
                const document = new DOMParser().parseFromString(await response.text(), 'text/html');
                const main = document.querySelector('main[data-ca-module]');
                const login = document.querySelector('#loginForm');
                if (response.status === 401 || login) {
                    throw new Error('Your session has ended. Reload Workspace to sign in.');
                }
                if (response.status === 413 || response.status === 404 && document.body.textContent.includes('404.13')) {
                    throw new Error('The server rejected the upload size. Apply the attendance IIS and PHP upload settings, then retry with combined files up to 5 MB.');
                }
                if (!main || !response.ok) {
                    const detail = document.querySelector('main[data-ca-module] .error');
                    throw new Error(detail?.textContent.trim() || 'Certificate of Attendance could not load (HTTP ' + response.status + '). Your entries have been kept. Check the server response before retrying.');
                }
                this.current = response.url;
                main.querySelectorAll('script').forEach(script => script.remove());
                main.querySelectorAll('a[href], form[action]').forEach(element => {
                    const attribute = element.tagName === 'A' ? 'href' : 'action';
                    element.setAttribute(attribute, new URL(element.getAttribute(attribute), response.url).href);
                });
                this.markup = main.innerHTML;
                await this.$nextTick();
                this.$refs.content.querySelectorAll('button, a.button').forEach(button => button.classList.add('btn'));
                window.caBind(this.$refs.content);
            } catch (error) {
                if (error.name !== 'AbortError') this.error = error.message;
            } finally { this.busy = false; }
        },
        navigate(event) {
            const link = event.target.closest('a[href]');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey) return;
            const target = new URL(link.href);
            if (target.origin === location.origin && target.pathname.endsWith('/attendance/index.php')) {
                event.preventDefault();
                this.load(target.href);
            }
        },
        submit(event) {
            const form = event.target;
            if (event.defaultPrevented || form.id === 'certificate-form') return;
            event.preventDefault();
            if (this.busy) return;
            const data = new FormData(form);
            for (const [name, value] of [...data.entries()]) {
                if (value instanceof File && value.size === 0 && !value.name) data.delete(name);
            }
            const uploadBytes = [...data.values()].reduce((total, value) => total + (value instanceof File ? value.size : 0), 0);
            if (uploadBytes > 5 * 1024 * 1024) {
                this.error = 'The selected files exceed the combined 5 MB upload limit. Choose smaller files.';
                return;
            }
            if (event.submitter?.name) data.set(event.submitter.name, event.submitter.value);
            this.load(this.current, {method: 'POST', body: data});
        }
    }
};
