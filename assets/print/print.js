(() => {
  'use strict';
  const button = document.getElementById('printButton');
  const errorBox = document.getElementById('printError');
  const overflow = field => field.scrollHeight > field.clientHeight + 1 || field.scrollWidth > field.clientWidth + 1;
  const fits = page => {
    const last = page.lastElementChild;
    return !last || last.getBoundingClientRect().bottom <= page.getBoundingClientRect().bottom - parseFloat(getComputedStyle(page).paddingBottom) + 1;
  };

  function blockPrint(message) {
    button.disabled = true;
    button.textContent = 'Please reload the print preview';
    if (errorBox) { errorBox.hidden = false; errorBox.textContent = message; }
    document.body.classList.add('print-blocked');
  }

  function continuations(sheet, items) {
    let previous = sheet, page = null, count = 0;
    const makePage = () => {
      page = document.createElement('section');
      page.className = 'sheet continuation';
      const reference = document.createElement('div');
      reference.className = 'continuation-reference';
      reference.textContent = (sheet.querySelector('.print-reference')?.textContent || '').trim() + ' · Continuation ' + (++count);
      const title = document.createElement('h1');
      title.textContent = 'Continuation of request details';
      const note = document.createElement('p');
      note.className = 'continuation-note';
      note.textContent = 'Read together with the application form bearing the same request number.';
      page.append(reference, title, note);
      previous.after(page); previous = page;
      return page;
    };
    for (const item of items) {
      let text = item.value, continued = false;
      while (text.length) {
        if (!page) makePage();
        const entry = document.createElement('div'); entry.className = 'continuation-body';
        const heading = document.createElement('h2'); heading.textContent = item.label + (continued ? ' (continued)' : '');
        const body = document.createElement('p'); body.textContent = text;
        entry.append(heading, body); page.append(entry);
        if (fits(page)) break;
        // First try a fresh page, then divide only entries too long for a full page.
        if (page.querySelectorAll('.continuation-body').length > 1) { entry.remove(); makePage(); continue; }
        let low = 0, high = text.length;
        while (low < high) {
          const middle = Math.ceil((low + high) / 2);
          body.textContent = text.slice(0, middle);
          if (fits(page)) low = middle; else high = middle - 1;
        }
        if (!low) throw new Error('A continuation could not fit on A4. Please reload the print preview.');
        const space = text.lastIndexOf(' ', low - 1);
        const cut = space > low / 2 ? space + 1 : low;
        body.textContent = text.slice(0, cut);
        text = text.slice(cut); continued = true; makePage();
      }
    }
  }

  async function ready() {
    await Promise.all([...document.images].map(img => img.complete ? Promise.resolve() : new Promise(resolve => {
      img.addEventListener('load', resolve, {once:true}); img.addEventListener('error', resolve, {once:true});
    })));
    if (document.fonts) await document.fonts.ready;
    if ([...document.images].some(img => !img.naturalWidth)) {
      blockPrint('A form or signature image did not load. Reload this page before printing.'); return;
    }
    for (const sheet of [...document.querySelectorAll('.sheet')]) {
      const extra = [];
      for (const field of sheet.querySelectorAll('.field:not(.check), .leave-value')) {
        const native = field.classList.contains('leave-value');
        let size = parseFloat(getComputedStyle(field).fontSize);
        // Native leave values stay at least 9pt (except existing 8.5pt captions).
        // The travel template keeps its existing minimum and positioning.
        const minimum = native ? Math.min(size, 12) : 6;
        while (overflow(field) && size > minimum) {
          size = Math.max(minimum, size - .25); field.style.fontSize = size + 'px';
        }
        if (overflow(field)) {
          const label = field.dataset.label || 'Additional information', value = field.textContent;
          if (!extra.some(item => item.label === label && item.value === value)) extra.push({label, value});
          field.textContent = 'See continuation'; field.style.fontSize = native ? '9pt' : '6px';
        }
      }
      continuations(sheet, extra);
      if (sheet.classList.contains('leave-sheet')) {
        const content = sheet.querySelector('.leave-page');
        const end = sheet.getBoundingClientRect().bottom - parseFloat(getComputedStyle(sheet).paddingBottom);
        if (content.getBoundingClientRect().bottom > end + 1) throw new Error('The leave form exceeded one A4 page. Check that all three print update files were copied, then reload.');
      }
    }
    button.disabled = false; button.textContent = 'Print or save as PDF';
    button.addEventListener('click', () => window.print());
    document.documentElement.dataset.printReady = 'true';
  }
  ready().catch(error => blockPrint(error.message || 'The print preview could not be prepared. Please reload.'));
})();