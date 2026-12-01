/**
 * Lecteur .xlsx (OOXML ZIP), .csv et .xls « tableau » (HTML ou XML Excel 2003, format des exports opérateur)
 * 100% local, sans dépendance externe (fonctionne hors ligne).
 */

export async function readSpreadsheetFile(file) {
  const name = (file.name || '').toLowerCase();
  const sheetName = file.name.replace(/\.[^.]+$/, '') || 'Feuille 1';
  if (name.endsWith('.csv') || name.endsWith('.txt') || name.endsWith('.tsv')) {
    const text = await file.text();
    return { fileName: file.name, sheets: [{ name: sheetName, rows: parseCsv(text) }] };
  }
  const buffer = await file.arrayBuffer();
  const b = new Uint8Array(buffer.slice(0, 8));
  if (b[0] === 0x50 && b[1] === 0x4b) {
    return parseXlsxBuffer(buffer, file.name); // ZIP : .xlsx
  }
  if (b[0] === 0xd0 && b[1] === 0xcf && b[2] === 0x11 && b[3] === 0xe0) {
    throw new Error('ancien format Excel binaire (.xls) : ouvrez-le dans Excel, « Enregistrer sous » → « Classeur Excel (.xlsx) » ou « CSV », puis importez ce fichier.');
  }
  // .xls qui est en réalité une page HTML ou un classeur XML (exports Orange Money et autres), ou du texte CSV
  const text = new TextDecoder('utf-8').decode(buffer).replace(/^﻿/, '');
  if (/^\s*</.test(text)) {
    const sheets = parseMarkupTables(text, sheetName);
    if (sheets.length) return { fileName: file.name, sheets };
    throw new Error('aucun tableau trouvé dans ce fichier.');
  }
  return { fileName: file.name, sheets: [{ name: sheetName, rows: parseCsv(text) }] };
}

/** Tableaux HTML (<table>) ou classeur XML Excel 2003 (<Workbook><Worksheet><Table><Row><Cell>). */
export function parseMarkupTables(text, defaultName = 'Feuille 1') {
  const sheets = [];
  if (/<Workbook[\s>]/i.test(text) && /<Worksheet[\s>]/i.test(text)) {
    const doc = new DOMParser().parseFromString(text, 'application/xml');
    const byTag = (el, tag) => Array.from(el.getElementsByTagName('*')).filter((n) => n.localName === tag);
    const attr = (el, nom) => el.getAttribute('ss:' + nom) ?? el.getAttribute(nom);
    byTag(doc, 'Worksheet').forEach((ws, i) => {
      const rows = byTag(ws, 'Row').map((row) => {
        const out = [];
        Array.from(row.children).filter((c) => c.localName === 'Cell').forEach((cell) => {
          const index = Number(attr(cell, 'Index'));
          if (index > 0) while (out.length < index - 1) out.push('');
          const data = Array.from(cell.children).find((c) => c.localName === 'Data');
          out.push((data ? data.textContent : cell.textContent || '').trim());
          for (let k = Number(attr(cell, 'MergeAcross')) || 0; k > 0; k--) out.push('');
        });
        return out;
      });
      sheets.push({ name: attr(ws, 'Name') || `${defaultName} ${i + 1}`, rows });
    });
    return sheets.filter((s) => s.rows.length);
  }
  const doc = new DOMParser().parseFromString(text, 'text/html');
  // Tableaux de premier niveau seulement (un tableau imbriqué est lu avec son parent)
  const tables = Array.from(doc.querySelectorAll('table')).filter((t) => !t.parentElement.closest('table'));
  tables.forEach((table, i) => {
    const rows = Array.from(table.rows).map((tr) => {
      const out = [];
      Array.from(tr.cells).forEach((td) => {
        out.push((td.textContent || '').replace(/\s+/g, ' ').trim());
        for (let k = (Number(td.getAttribute('colspan')) || 1) - 1; k > 0; k--) out.push('');
      });
      return out;
    });
    sheets.push({ name: tables.length > 1 ? `${defaultName} ${i + 1}` : defaultName, rows });
  });
  // Plusieurs tableaux (en-tête, puis sections) : on les met bout à bout dans une seule feuille
  if (sheets.length > 1) return [{ name: defaultName, rows: sheets.flatMap((s) => s.rows) }];
  return sheets.filter((s) => s.rows.length);
}

/* ==================== CSV / TSV ==================== */

export function parseCsv(text) {
  const clean = text.replace(/^\uFEFF/, '');
  const firstLine = clean.split(/\r?\n/, 1)[0] || '';
  const semiCount = (firstLine.match(/;/g) || []).length;
  const commaCount = (firstLine.match(/,/g) || []).length;
  const tabCount = (firstLine.match(/\t/g) || []).length;
  let delim = ',';
  if (tabCount > semiCount && tabCount > commaCount) delim = '\t';
  else if (semiCount >= commaCount && semiCount > 0) delim = ';';

  const rows = [];
  let row = [];
  let field = '';
  let inQuotes = false;

  for (let i = 0; i < clean.length; i++) {
    const ch = clean[i];
    if (inQuotes) {
      if (ch === '"') {
        if (clean[i + 1] === '"') {
          field += '"';
          i++;
        } else {
          inQuotes = false;
        }
      } else {
        field += ch;
      }
    } else if (ch === '"') {
      inQuotes = true;
    } else if (ch === delim) {
      row.push(field.trim());
      field = '';
    } else if (ch === '\n' || ch === '\r') {
      if (ch === '\r' && clean[i + 1] === '\n') i++;
      row.push(field.trim());
      if (row.some((c) => c !== '')) rows.push(row);
      row = [];
      field = '';
    } else {
      field += ch;
    }
  }
  row.push(field.trim());
  if (row.some((c) => c !== '')) rows.push(row);
  return rows;
}

/* ==================== XLSX (ZIP + XML) ==================== */

async function parseXlsxBuffer(arrayBuffer, fileName = 'classeur.xlsx') {
  const entries = await extractZipEntries(new Uint8Array(arrayBuffer));
  const decoder = new TextDecoder('utf-8');

  const getXml = (path) => {
    const norm = path.replace(/^\/+/, '');
    const bytes = entries.get(norm);
    if (!bytes) return null;
    const text = decoder.decode(bytes);
    return new DOMParser().parseFromString(text, 'application/xml');
  };

  // 1. Chaînes partagées
  const sharedStrings = [];
  const ssDoc = getXml('xl/sharedStrings.xml');
  if (ssDoc) {
    const siNodes = ssDoc.getElementsByTagName('si');
    for (let i = 0; i < siNodes.length; i++) {
      const tNodes = siNodes[i].getElementsByTagName('t');
      let acc = '';
      for (let j = 0; j < tNodes.length; j++) {
        acc += tNodes[j].textContent || '';
      }
      sharedStrings.push(acc);
    }
  }

  // 2. Relations du classeur
  const relMap = new Map();
  const relDoc = getXml('xl/_rels/workbook.xml.rels');
  if (relDoc) {
    const rels = relDoc.getElementsByTagName('Relationship');
    for (let i = 0; i < rels.length; i++) {
      const id = rels[i].getAttribute('Id');
      const target = rels[i].getAttribute('Target') || '';
      if (id) {
        const fullTarget = target.startsWith('/')
          ? target.replace(/^\/+/, '')
          : target.startsWith('xl/')
          ? target
          : `xl/${target.replace(/^\.\//, '')}`;
        relMap.set(id, fullTarget);
      }
    }
  }

  // 3. Liste des onglets
  const wbDoc = getXml('xl/workbook.xml');
  if (!wbDoc) {
    throw new Error('Fichier .xlsx invalide (xl/workbook.xml introuvable).');
  }

  const sheetNodes = wbDoc.getElementsByTagName('sheet');
  const sheets = [];

  for (let i = 0; i < sheetNodes.length; i++) {
    const s = sheetNodes[i];
    const name = s.getAttribute('name') || `Feuille ${i + 1}`;
    const rId =
      s.getAttribute('r:id') ||
      s.getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
    const target = (rId && relMap.get(rId)) || `xl/worksheets/sheet${i + 1}.xml`;
    const sheetDoc = getXml(target);
    if (!sheetDoc) continue;
    const rows = parseWorksheetXml(sheetDoc, sharedStrings);
    sheets.push({ name, rows });
  }

  return { fileName, sheets };
}

function colRefToIndex(ref) {
  const match = /^([A-Za-z]+)/.exec(ref || '');
  if (!match) return -1;
  const letters = match[1].toUpperCase();
  let idx = 0;
  for (let i = 0; i < letters.length; i++) {
    idx = idx * 26 + (letters.charCodeAt(i) - 64);
  }
  return idx - 1;
}

function parseWorksheetXml(doc, sharedStrings) {
  const rowNodes = doc.getElementsByTagName('row');
  const rows = [];

  for (let r = 0; r < rowNodes.length; r++) {
    const rowEl = rowNodes[r];
    const cells = rowEl.getElementsByTagName('c');
    const out = [];
    let nextCol = 0;

    for (let c = 0; c < cells.length; c++) {
      const cell = cells[c];
      const ref = cell.getAttribute('r');
      const colIdx = ref ? colRefToIndex(ref) : nextCol;
      const targetCol = colIdx >= 0 ? colIdx : nextCol;
      while (out.length < targetCol) out.push('');

      const type = cell.getAttribute('t') || '';
      let val = '';

      if (type === 's') {
        const vEl = cell.getElementsByTagName('v')[0];
        const idx = vEl ? parseInt(vEl.textContent || '', 10) : -1;
        val = idx >= 0 && idx < sharedStrings.length ? sharedStrings[idx] : '';
      } else if (type === 'inlineStr') {
        const tNodes = cell.getElementsByTagName('t');
        for (let j = 0; j < tNodes.length; j++) {
          val += tNodes[j].textContent || '';
        }
      } else {
        const vEl = cell.getElementsByTagName('v')[0];
        val = vEl ? vEl.textContent || '' : '';
      }

      out[targetCol] = String(val).trim();
      nextCol = targetCol + 1;
    }

    if (out.some((v) => v !== '')) {
      rows.push(out);
    }
  }

  return rows;
}

/* ==================== Extraction ZIP native (DecompressionStream) ==================== */

async function extractZipEntries(bytes) {
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);

  // Recherche de l'End of Central Directory (0x06054b50)
  let eocdOffset = -1;
  const minOffset = Math.max(0, bytes.length - 65557);
  for (let i = bytes.length - 22; i >= minOffset; i--) {
    if (view.getUint32(i, true) === 0x06054b50) {
      eocdOffset = i;
      break;
    }
  }
  if (eocdOffset < 0) {
    throw new Error('Fichier .xlsx non reconnu (signature ZIP introuvable).');
  }

  const totalEntries = view.getUint16(eocdOffset + 10, true);
  const cdOffset = view.getUint32(eocdOffset + 16, true);
  const decoder = new TextDecoder('utf-8');
  const entries = new Map();

  let ptr = cdOffset;
  for (let i = 0; i < totalEntries; i++) {
    if (ptr + 46 > bytes.length || view.getUint32(ptr, true) !== 0x02014b50) {
      break;
    }
    const method = view.getUint16(ptr + 10, true);
    const compSize = view.getUint32(ptr + 20, true);
    const nameLen = view.getUint16(ptr + 28, true);
    const extraLen = view.getUint16(ptr + 30, true);
    const commentLen = view.getUint16(ptr + 32, true);
    const localHeaderOffset = view.getUint32(ptr + 42, true);
    const entryName = decoder.decode(bytes.subarray(ptr + 46, ptr + 46 + nameLen));

    ptr += 46 + nameLen + extraLen + commentLen;

    // On n'extrait que les fichiers XML utiles du classeur Excel
    if (!entryName.startsWith('xl/') || entryName.endsWith('/')) {
      continue;
    }

    if (view.getUint32(localHeaderOffset, true) !== 0x04034b50) {
      continue;
    }
    const localNameLen = view.getUint16(localHeaderOffset + 26, true);
    const localExtraLen = view.getUint16(localHeaderOffset + 28, true);
    const dataStart = localHeaderOffset + 30 + localNameLen + localExtraLen;
    const compressed = bytes.subarray(dataStart, dataStart + compSize);

    if (method === 0) {
      entries.set(entryName, compressed);
    } else if (method === 8) {
      const inflated = await inflateRaw(compressed);
      entries.set(entryName, inflated);
    }
  }

  return entries;
}

async function inflateRaw(compressedBytes) {
  if (typeof DecompressionStream === 'undefined') {
    throw new Error(
      'Votre navigateur ne supporte pas la décompression native .xlsx. Exportez le fichier en .csv ou mettez à jour le navigateur.'
    );
  }
  const ds = new DecompressionStream('deflate-raw');
  const writer = ds.writable.getWriter();
  writer.write(compressedBytes);
  writer.close();

  const reader = ds.readable.getReader();
  const chunks = [];
  let total = 0;
  while (true) {
    const { done, value } = await reader.read();
    if (done) break;
    chunks.push(value);
    total += value.byteLength;
  }
  const merged = new Uint8Array(total);
  let offset = 0;
  for (const c of chunks) {
    merged.set(c, offset);
    offset += c.byteLength;
  }
  return merged;
}
