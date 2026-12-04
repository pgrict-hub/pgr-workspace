'use strict';
// Searchable single-choice dropdown over the #signers checkboxes. The checkboxes stay in the
// form (hidden) so the server receives signer_id[] exactly as before.
window.caSignerPicker = function(list) {
    if (list.dataset.picker) return;
    list.dataset.picker = '1';
    const boxes = [...list.querySelectorAll('input[name="signer_id[]"]')];
    const people = boxes.map(box => {
        const span = box.closest('label').querySelector('span');
        const small = span.querySelector('small');
        const position = small ? small.textContent.trim() : '';
        const name = (small ? span.firstChild.textContent : span.textContent).trim();
        return {box, name, position, key: (name + ' ' + position).toLowerCase()};
    });
    const doc = list.ownerDocument;
    const make = (tag, cls, text) => { const el = doc.createElement(tag); if (cls) el.className = cls; if (text != null) el.textContent = text; return el; };
    const uid = 'ca-sp-' + Math.random().toString(36).slice(2, 8);
    const wrap = make('div', 'ca-pick');
    const button = make('button', 'ca-pick-btn');
    button.type = 'button';
    button.setAttribute('aria-haspopup', 'listbox');
    button.setAttribute('aria-expanded', 'false');
    const label = make('span', 'ca-pick-value');
    button.append(label, make('span', 'ca-pick-caret', '\u25BE'));
    const panel = make('div', 'ca-pick-panel');
    panel.hidden = true;
    const search = make('input', 'ca-pick-search');
    search.type = 'search';
    search.placeholder = 'Type a name or position';
    search.setAttribute('aria-label', 'Search signatories');
    search.setAttribute('aria-controls', uid);
    search.autocomplete = 'off';
    const ul = make('ul', 'ca-pick-list');
    ul.id = uid;
    ul.setAttribute('role', 'listbox');
    const count = make('p', 'ca-pick-count');
    panel.append(search, ul, count);
    wrap.append(button, panel);
    list.before(wrap);
    list.hidden = true;

    let rows = [], active = -1;
    const selected = () => people.find(p => p.box.checked);
    function paint() {
        const s = selected();
        label.textContent = s ? s.name + (s.position ? ' \u2014 ' + s.position : '') : 'Choose a signatory';
        label.classList.toggle('placeholder', !s);
    }
    function render() {
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        const hits = people.filter(p => words.every(w => p.key.includes(w)));
        ul.replaceChildren();
        rows = [];
        if (selected() && !words.length) rows.push({clear: true});
        hits.slice(0, 100).forEach(p => rows.push(p));
        rows.forEach((row, i) => {
            const li = make('li', 'ca-pick-opt');
            li.id = uid + '-' + i;
            li.setAttribute('role', 'option');
            if (row.clear) { li.classList.add('ca-pick-clear'); li.textContent = 'Clear selection'; }
            else {
                li.setAttribute('aria-selected', row.box.checked ? 'true' : 'false');
                li.append(make('strong', null, row.name));
                if (row.position) li.append(make('small', null, row.position));
            }
            li.addEventListener('mousedown', e => e.preventDefault());
            li.addEventListener('click', () => choose(i));
            ul.append(li);
        });
        if (!hits.length) ul.append(make('li', 'ca-pick-none', 'No signatory matches \u201C' + search.value.trim() + '\u201D.'));
        count.textContent = words.length ? hits.length + (hits.length === 1 ? ' match' : ' matches') + (hits.length > 100 ? ', showing the first 100' : '') : people.length + ' signatories';
        move(rows.length ? Math.max(0, rows.findIndex(r => r.box && r.box.checked)) : -1);
    }
    function move(i) {
        active = i;
        [...ul.children].forEach((li, n) => li.classList.toggle('active', n === i));
        const li = ul.children[i];
        if (li && li.id) { search.setAttribute('aria-activedescendant', li.id); li.scrollIntoView({block: 'nearest'}); }
        else search.removeAttribute('aria-activedescendant');
    }
    function choose(i) {
        const row = rows[i];
        if (!row) return;
        people.forEach(p => { p.box.checked = !row.clear && p === row; });
        if (!row.clear) row.box.dispatchEvent(new Event('change', {bubbles: true}));
        paint();
        close(true);
    }
    function open() {
        if (!panel.hidden) return;
        panel.hidden = false;
        button.setAttribute('aria-expanded', 'true');
        search.value = '';
        render();
        search.focus();
        doc.addEventListener('mousedown', outside, true);
    }
    function close(focus) {
        if (panel.hidden) return;
        panel.hidden = true;
        button.setAttribute('aria-expanded', 'false');
        doc.removeEventListener('mousedown', outside, true);
        if (focus) button.focus();
    }
    function outside(e) { if (!wrap.isConnected || !wrap.contains(e.target)) close(false); }
    button.addEventListener('click', () => panel.hidden ? open() : close(true));
    button.addEventListener('keydown', e => { if (e.key === 'ArrowDown') { e.preventDefault(); open(); } });
    search.addEventListener('input', render);
    search.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown') { e.preventDefault(); move(Math.min(rows.length - 1, active + 1)); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); move(Math.max(0, active - 1)); }
        else if (e.key === 'Enter') { e.preventDefault(); choose(active); }
        else if (e.key === 'Escape') { e.preventDefault(); close(true); }
        else if (e.key === 'Tab') close(false);
    });
    paint();
};
window.caBind = function(root) {

const form = root.querySelector('#certificate-form');
if (form) {
    const selectAll = root.querySelector('#select-all');
    const attendees = [...form.querySelectorAll('input[name="attendees[]"]')];
    const message = root.querySelector('#selection-message');
    const dialog = root.querySelector('#ca-sign-dialog');

    function updateSelection() {
        const selected = attendees.filter(attendee => attendee.checked).length;
        selectAll.checked = selected === attendees.length;
        selectAll.indeterminate = selected > 0 && selected < attendees.length;
        message.textContent = selected
            ? `${selected} attendee(s) selected. Maximum 250 per PDF.`
            : 'Select the attendees whose certificates you want to generate.';
    }

    selectAll.addEventListener('change', () => {
        attendees.forEach(attendee => { attendee.checked = selectAll.checked; });
        updateSelection();
    });
    attendees.forEach(attendee => attendee.addEventListener('change', updateSelection));
    updateSelection();

    // v4.8.2: the signatory with a P12 certificate is asked for its password before the PDF is made.
    function submitAs(mode, password) {
        const extra = [['mode', mode]].concat(password ? [['password', password]] : []).map(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = name; input.value = value;
            form.appendChild(input);
            return input;
        });
        form.submit();
        extra.forEach(input => { input.value = ''; input.remove(); });
    }
    if (dialog) {
        const pw = dialog.querySelector('#ca-sign-password'), err = dialog.querySelector('#ca-sign-error');
        const close = () => { pw.value = ''; err.hidden = true; dialog.close(); };
        dialog.querySelector('#ca-sign-go').addEventListener('click', () => {
            if (!pw.value) { err.textContent = 'Enter the certificate password, or continue without a digital signature.'; err.hidden = false; pw.focus(); return; }
            const mode = dialog.dataset.mode === 'download' ? 'sign' : 'sign-preview', value = pw.value;
            close(); submitAs(mode, value);
        });
        pw.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); dialog.querySelector('#ca-sign-go').click(); } });
        dialog.querySelector('#ca-sign-plain').addEventListener('click', () => { const mode = dialog.dataset.mode || 'preview'; close(); submitAs(mode, ''); });
        dialog.querySelector('#ca-sign-cancel').addEventListener('click', close);
        dialog.addEventListener('cancel', () => { pw.value = ''; err.hidden = true; });
    }

    form.addEventListener('submit', event => {
        const selected = attendees.filter(attendee => attendee.checked).length;
        if (!selected || selected > 250) {
            event.preventDefault();
            message.textContent = 'Select between 1 and 250 attendees per PDF.';
            selectAll.focus();
            return;
        }
        const mode = event.submitter?.value;
        if (dialog && form.dataset.p12 === '1' && (mode === 'preview' || mode === 'download')) {
            event.preventDefault();
            dialog.dataset.mode = mode;
            dialog.showModal();
            dialog.querySelector('#ca-sign-password').focus();
        }
    });
}

root.querySelectorAll('[data-confirm]').forEach(button => {
    button.addEventListener('click', event => {
        if (!window.confirm(button.dataset.confirm)) event.preventDefault();
    });
});

const signers = root.querySelector('#signers');
if (signers) {
    signers.addEventListener('change', event => {
        if (!event.target.checked) return;
        signers.querySelectorAll('input:checked').forEach(signer => {
            if (signer !== event.target) signer.checked = false;
        });
    });
    window.caSignerPicker(signers);
}



const search = root.querySelector('#ca-search');
if (search) {
    const rows = [...root.querySelectorAll('tr[data-search]')];
    const none = root.querySelector('#ca-noresult');
    search.addEventListener('input', () => {
        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
        let shown = 0;
        rows.forEach(row => {
            const hit = words.every(word => row.dataset.search.includes(word));
            row.hidden = !hit;
            if (hit) shown++;
        });
        if (none) none.hidden = shown > 0;
    });
}

};
window.caBind(document);
