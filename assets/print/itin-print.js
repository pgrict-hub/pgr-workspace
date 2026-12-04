/* PGR-WORKSPACE v4.8.0 — splits a long Itinerary of Travel over A4 pages before print.js checks the sheets.
 * Rows move to a continuation page; the total, the certification and the signatures always stay on the traveller's last page. */
(() => {
  'use strict';
  const bottomOf = sheet => sheet.getBoundingClientRect().bottom - parseFloat(getComputedStyle(sheet).paddingBottom);
  const overflows = sheet => sheet.querySelector('.itin-page').getBoundingClientRect().bottom > bottomOf(sheet) + 1;

  function continuation(sheet, n) {
    const next = sheet.cloneNode(true);
    next.classList.add('itin-continued');
    next.querySelector('.itin-foot')?.remove();
    next.querySelector('.itin-table tbody').replaceChildren();
    next.querySelector('.itin-agency')?.remove();
    const ref = next.querySelector('.print-reference');
    if (ref) ref.textContent = ref.textContent.replace(/ · page \d+$/, '').trim() + ' · page ' + n;
    const info = next.querySelector('.itin-info');
    info.querySelectorAll('tr:nth-child(n+3)').forEach(tr => tr.remove());   // keep the title row and the traveller row
    const note = document.createElement('p');
    note.className = 'itin-cont';
    note.textContent = 'Itinerary of Travel, continued (page ' + n + ').';
    info.before(note);
    return next;
  }

  function split(sheet, n) {
    if (!overflows(sheet)) return;
    const body = sheet.querySelector('.itin-table tbody'), foot = sheet.querySelector('.itin-foot');
    const next = continuation(sheet, n + 1);
    sheet.after(next);
    const nextBody = next.querySelector('.itin-table tbody');
    next.querySelector('.itin-page').append(foot);   // the total and the signatures go to the last page
    while (overflows(sheet) && body.rows.length > 1) nextBody.prepend(body.rows[body.rows.length - 1]);
    if (overflows(sheet)) throw new Error('An itinerary row is too long for an A4 page. Shorten it, then reload the print preview.');
    const first = nextBody.rows[0];
    if (first) { const c = first.querySelector('.c-date'); if (c && !c.textContent) c.textContent = (first.dataset.date || '') + ' (cont.)'; first.classList.add('day-start'); }
    else next.querySelector('.itin-table').remove();
    split(next, n + 1);
  }

  try { document.querySelectorAll('.itin-sheet').forEach(sheet => split(sheet, 1)); }
  catch (e) {
    const box = document.getElementById('printError'), button = document.getElementById('printButton');
    if (box) { box.hidden = false; box.textContent = e.message; }
    if (button) { button.disabled = true; button.textContent = 'Please reload the print preview'; button.id = 'printButtonBlocked'; }   // print.js then never enables it
  }
})();
