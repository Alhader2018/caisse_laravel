/* Import de l'annuaire PDV : lecture locale du fichier (Excel ou CSV), envoi des seules données valides.
   Format « une ligne par PDV » : colonnes numéro, responsable, téléphone.
   Un fichier « une colonne par commercial » est reconnu et renvoyé vers Portefeuilles (import unique, avec aperçu). */
import { readSpreadsheetFile } from './lib/xlsx-reader.js';

const input = document.getElementById('pdvImport');
const out = document.getElementById('pdvImportResult');
const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
const cfg = window.PDV_IMPORT || {};
const nf = (n) => Number(n || 0).toLocaleString('fr-FR');

const cellText = (v) => String(v ?? '').trim();
function pdvNumber(v) {
  let d = cellText(v).replace(/\D/g, '');
  if (d.length === 11 && d.startsWith('223')) d = d.slice(3);
  return d.length === 8 ? d : '';
}
const estNumerique = (v) => /^[\d\s.+()-]+$/.test(cellText(v));

/* Format « une colonne par commercial » : au moins 2 en-têtes avec des lettres, et sous chacun
   uniquement des numéros (pas de colonne de noms comme dans le format « une ligne par PDV »). */
function colonnesCommerciaux(rows) {
  const head = rows[0] || [];
  const cols = [];
  let invalides = 0;
  for (let c = 0; c < head.length; c++) {
    const header = cellText(head[c]);
    const valeurs = rows.slice(1).map((r) => cellText((r || [])[c])).filter((v) => v !== '');
    if (!header && valeurs.length === 0) continue;
    if (!/\p{L}/u.test(header)) return null;
    if (valeurs.some((v) => !estNumerique(v))) return null;
    const pdvs = [];
    for (const v of valeurs) {
      const n = pdvNumber(v);
      if (n) pdvs.push(n); else invalides++;
    }
    cols.push({ header, pdvs });
  }
  return cols.length >= 2 ? { cols, invalides } : null;
}

async function post(url, body) {
  const res = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
    body: JSON.stringify(body),
  });
  const j = await res.json().catch(() => ({}));
  if (!res.ok || !j.ok) throw new Error(j.error || `Erreur serveur (${res.status}).`);
  return j;
}

/* Fichier « une colonne par commercial » : un seul import, avec aperçu, dans Paramètres › Portefeuilles. */
function orienterVersPortefeuilles({ cols }) {
  const total = cols.reduce((s, c) => s + c.pdvs.length, 0);
  out.innerHTML = '';
  out.append(`Fichier « une colonne par commercial » (${cols.length} commerciaux, ${nf(total)} numéros) : il s'importe dans `);
  const a = document.createElement('a');
  a.href = cfg.portefeuillesUrl;
  a.textContent = 'Portefeuilles › Mise à jour portefeuille';
  out.append(a, ', avec un aperçu avant d\'appliquer (annuaire et commerciaux mis à jour ensemble).');
}

async function importerLignes(rows) {
  const first = rows[0].map((c) => String(c || '').toLowerCase());
  const hasHeader = first.some((c) => /pdv|num|resp|nom|tel/.test(c));
  let colNum = first.findIndex((c) => c.includes('pdv') || c.includes('num'));
  let colResp = first.findIndex((c) => c.includes('resp') || c.includes('nom') || c.includes('gerant'));
  let colTel = first.findIndex((c) => c.includes('tel') || c.includes('phone') || c.includes('contact'));
  if (colNum < 0) colNum = 0;
  if (colResp < 0) colResp = 1;
  if (colTel < 0) colTel = 2;

  const items = [];
  let skipped = 0;
  for (let i = hasHeader ? 1 : 0; i < rows.length; i++) {
    const r = rows[i] || [];
    const d = String(r[colNum] || '').replace(/\D/g, '');
    if (!d) continue;
    if (d.length !== 8) { skipped++; continue; }
    items.push({ numero: d, responsable: String(r[colResp] || '').trim(), telephone: String(r[colTel] || '').trim() });
  }
  if (items.length === 0) throw new Error('Aucun numéro PDV valide (8 chiffres) trouvé.');

  out.textContent = `Envoi de ${items.length} PDV…`;
  const j = await post(cfg.lignesUrl, { items });
  const ign = skipped + (j.skipped || 0);
  out.textContent = `${j.imported} PDV importé(s)` + (ign ? `, ${ign} ligne(s) ignorée(s) (8 chiffres requis).` : '.') + ' Rechargement…';
}

input?.addEventListener('change', async () => {
  const file = input.files[0];
  if (!file) return;
  out.textContent = 'Lecture du fichier…';
  try {
    const wb = await readSpreadsheetFile(file);
    const rows = wb.sheets?.[0]?.rows || [];
    if (rows.length === 0) throw new Error('Fichier vide.');
    const large = colonnesCommerciaux(rows);
    if (large) { orienterVersPortefeuilles(large); return; }
    await importerLignes(rows);
    setTimeout(() => window.location.reload(), 2500);
  } catch (e) {
    out.textContent = `Import impossible : ${e.message}`;
  } finally {
    input.value = '';
  }
});
