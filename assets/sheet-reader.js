'use strict';
/*
 * Reads the first rows of an .xlsx (or .csv) file in the browser — no library, no server settings.
 * An .xlsx is a zip of XML files; modern browsers can unzip with DecompressionStream('deflate-raw').
 * window.OGSheet.read(file, preferredSheetName) → {sheet, headers:[...], rows:[{col:value,…, _row:n}]}
 */
(() => {
  const u16 = (b, o) => b[o] | (b[o + 1] << 8);
  const u32 = (b, o) => (b[o] | (b[o + 1] << 8) | (b[o + 2] << 16) | (b[o + 3] << 24)) >>> 0;
  async function unzip(buf) {
    const b = new Uint8Array(buf), files = {};
    let eocd = -1;
    for (let i = b.length - 22; i >= Math.max(0, b.length - 65557); i--) if (u32(b, i) === 0x06054b50) { eocd = i; break; }
    if (eocd < 0) throw Error('This is not a valid .xlsx file. Open it in Excel and save it again as "Excel Workbook (.xlsx)".');
    let p = u32(b, eocd + 16); const count = u16(b, eocd + 10);
    for (let n = 0; n < count; n++) {
      if (u32(b, p) !== 0x02014b50) break;
      const method = u16(b, p + 10), csize = u32(b, p + 20), nlen = u16(b, p + 28), elen = u16(b, p + 30), clen = u16(b, p + 32), off = u32(b, p + 42);
      const name = new TextDecoder().decode(b.subarray(p + 46, p + 46 + nlen));
      files[name] = {method, csize, off};
      p += 46 + nlen + elen + clen;
    }
    return {
      has: name => !!files[name],
      async text(name) {
        const f = files[name]; if (!f) return null;
        const start = f.off + 30 + u16(b, f.off + 26) + u16(b, f.off + 28);
        const data = b.subarray(start, start + f.csize);
        if (f.method === 0) return new TextDecoder().decode(data);
        if (f.method !== 8) throw Error('Unsupported compression in the .xlsx file.');
        if (typeof DecompressionStream === 'undefined') throw Error('This browser is too old to read .xlsx files. Use a current Chrome or Edge, or save the sheet as CSV (UTF-8) and import that.');
        const stream = new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
        return await new Response(stream).text();
      },
    };
  }
  const xml = s => new DOMParser().parseFromString(s, 'application/xml');
  const colIndex = ref => { let n = 0; for (const ch of ref.replace(/\d+/g, '')) n = n * 26 + ch.charCodeAt(0) - 64; return n - 1; };
  async function readXlsx(file, preferred) {
    const z = await unzip(await file.arrayBuffer());
    const wb = xml(await z.text('xl/workbook.xml') || '');
    const rels = xml(await z.text('xl/_rels/workbook.xml.rels') || '');
    const target = {}; for (const r of rels.getElementsByTagName('Relationship')) target[r.getAttribute('Id')] = r.getAttribute('Target');
    const sheets = [...wb.getElementsByTagName('sheet')].map(s => ({name:s.getAttribute('name'), path:(t => t.startsWith('/') ? t.slice(1) : 'xl/' + t.replace(/^\.\//, ''))(target[s.getAttribute('r:id')] || '')}));
    if (!sheets.length) throw Error('No sheets found in this file.');
    const sheet = sheets.find(s => s.name.trim().toLowerCase() === String(preferred || '').toLowerCase()) || sheets[0];
    const shared = [];
    const ss = await z.text('xl/sharedStrings.xml');
    if (ss) for (const si of xml(ss).getElementsByTagName('si')) shared.push([...si.getElementsByTagName('t')].map(t => t.textContent).join(''));
    const doc = xml(await z.text(sheet.path) || '');
    const grid = [];
    for (const row of doc.getElementsByTagName('row')) {
      const r = Number(row.getAttribute('r')), vals = [];
      for (const c of row.getElementsByTagName('c')) {
        const t = c.getAttribute('t'), v = c.getElementsByTagName('v')[0]?.textContent;
        let val = null;
        if (t === 's') val = shared[Number(v)] ?? '';
        else if (t === 'inlineStr') val = [...c.getElementsByTagName('t')].map(x => x.textContent).join('');
        else if (t === 'b') val = v === '1';
        else if (t === 'str' || t === 'e') val = v ?? '';
        else if (v !== undefined) val = Number(v);
        vals[colIndex(c.getAttribute('r'))] = val;
      }
      grid.push({r, vals});
    }
    return {sheet:sheet.name, grid};
  }
  function readCsv(text) {
    const out = []; let row = [], cell = '', q = false;
    for (let i = 0; i < text.length; i++) {
      const ch = text[i];
      if (q) { if (ch === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; } else cell += ch; }
      else if (ch === '"') q = true;
      else if (ch === ',') { row.push(cell); cell = ''; }
      else if (ch === '\n' || ch === '\r') { if (ch === '\r' && text[i + 1] === '\n') i++; row.push(cell); out.push(row); row = []; cell = ''; }
      else cell += ch;
    }
    if (cell !== '' || row.length) { row.push(cell); out.push(row); }
    return out.map((vals, i) => ({r:i + 1, vals:vals.map(v => v.replace(/^="(.*)"$/, '$1'))}));
  }
  async function read(file, preferred) {
    const isCsv = /\.csv$/i.test(file.name);
    const {sheet, grid} = isCsv ? {sheet:file.name, grid:readCsv((await file.text()).replace(/^﻿/, ''))} : await readXlsx(file, preferred);
    const headIdx = grid.findIndex(g => g.vals.filter(v => v !== null && v !== undefined && String(v).trim() !== '').length >= 3);
    if (headIdx < 0) throw Error('The sheet looks empty.');
    const headers = grid[headIdx].vals.map(v => String(v ?? '').trim());
    const rows = [];
    for (const g of grid.slice(headIdx + 1)) {
      if (!g.vals.some(v => v !== null && v !== undefined && String(v).trim() !== '')) continue;
      const o = {_row:g.r}; headers.forEach((h, i) => { if (h) o[h] = g.vals[i] ?? null; }); rows.push(o);
    }
    return {sheet, headers, rows};
  }
  window.OGSheet = {read};
})();
