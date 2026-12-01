/* Paramètres → Portefeuilles : « Mise à jour portefeuille ».
   1. le fichier est lu dans le navigateur (Excel ou CSV) ;
   2. le serveur propose le commercial de chaque colonne (aperçu, rien n'est modifié) ;
   3. l'administrateur vérifie / corrige puis applique. */
import { readSpreadsheetFile } from './lib/xlsx-reader.js';

const cfg = window.PORTEFEUILLE || {};
const input = document.getElementById('pfFile');
const status = document.getElementById('pfStatus');
const panel = document.getElementById('pfPreview');
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));
const nf = (n) => Number(n || 0).toLocaleString('fr-FR');
let columns = [];

const cellText = (v) => String(v ?? '').trim();
function pdvNumber(v) {
  let d = cellText(v).replace(/\D/g, '');
  if (d.length === 11 && d.startsWith('223')) d = d.slice(3);
  return d.length === 8 ? d : '';
}

/* Format « deux colonnes » : une colonne PDV et une colonne Commercial */
function tabular(rows) {
  const head = (rows[0] || []).map((c) => cellText(c).toLowerCase());
  const iPdv = head.findIndex((h) => /pdv|point de vente|numero|numéro/.test(h) && !/commercial/.test(h));
  const iCom = head.findIndex((h) => /commercial|agent|\bci\b|superviseur|nom/.test(h));
  if (iPdv < 0 || iCom < 0 || iPdv === iCom) return null;
  const groups = new Map();
  for (let r = 1; r < rows.length; r++) {
    const row = rows[r] || [];
    const pdv = pdvNumber(row[iPdv]);
    const com = cellText(row[iCom]);
    if (!pdv || !com) continue;
    if (!groups.has(com)) groups.set(com, []);
    groups.get(com).push(pdv);
  }
  return [...groups].map(([header, pdvs]) => ({ header, pdvs }));
}

/* Format « large » : chaque colonne = un commercial, les cellules = ses PDV */
function wide(rows) {
  const head = rows[0] || [];
  const out = [];
  head.forEach((h, c) => {
    const header = cellText(h);
    if (!header) return;
    const pdvs = [];
    for (let r = 1; r < rows.length; r++) {
      const n = pdvNumber((rows[r] || [])[c]);
      if (n) pdvs.push(n);
    }
    if (pdvs.length) out.push({ header, pdvs });
  });
  return out;
}

async function post(url, body) {
  const res = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
    body: JSON.stringify(body),
  });
  const j = await res.json().catch(() => ({}));
  if (!res.ok || !j.ok) throw new Error(j.error || j.message || `Erreur serveur (${res.status}).`);
  return j;
}

function renderPreview(p) {
  const options = (selected) => p.commerciaux
    .map((c) => `<option value="${c.id}" ${String(selected) === String(c.id) ? 'selected' : ''}>${esc(c.label)}</option>`).join('');

  const rows = p.columns.map((col) => {
    const sel = col.match ? col.match.id : 'new';
    const reason = col.match ? `<span class="pf-ok">✓ ${esc(col.match.reason)}</span>` : '<span class="pf-new">Nouveau commercial proposé</span>';
    return `<tr>
      <td><strong>${esc(col.header)}</strong><span class="cell-sub">${reason}</span></td>
      <td><select data-col="${col.index}" class="pf-map">
        <option value="new" ${sel === 'new' ? 'selected' : ''}>➕ Créer « ${esc(col.name || col.header)} »</option>
        <option value="ignore">Ignorer cette colonne</option>
        <optgroup label="Commerciaux existants">${options(sel)}</optgroup>
      </select></td>
      <td class="num">${nf(col.pdv_count)}</td>
      <td class="num">${col.new_pdvs ? nf(col.new_pdvs) : '—'}</td>
      <td class="num">${col.moves ? `<strong>${nf(col.moves)}</strong>` : '—'}</td>
      <td class="num">${col.conflicts ? `<span class="pf-warn">${nf(col.conflicts)}</span>` : '—'}</td>
    </tr>`;
  }).join('');

  const conflicts = p.conflictCount
    ? `<div class="pf-alert">⚠ ${nf(p.conflictCount)} PDV figurent chez plusieurs commerciaux : ils entrent dans l'annuaire mais <strong>gardent leur commercial actuel</strong> (à corriger dans le fichier ou à la main).
        <ul>${p.conflicts.map((c) => `<li>${esc(c.pdv)} : ${c.columns.map(esc).join(' / ')}</li>`).join('')}${p.conflictCount > p.conflicts.length ? '<li>…</li>' : ''}</ul></div>`
    : '';

  panel.innerHTML = `
    <div class="pf-preview-head">
      <div><strong>Aperçu de la mise à jour</strong><span class="hint" style="margin:0">${nf(p.columns.length)} commercial(aux) · ${nf(p.totalPdv)} PDV dans le fichier · rien n'est encore modifié</span></div>
    </div>
    <div class="table-wrap"><table>
      <thead><tr><th>Colonne du fichier</th><th>Commercial</th><th class="num">PDV</th><th class="num">Nouveaux PDV</th><th class="num">Changent de commercial</th><th class="num">Conflits</th></tr></thead>
      <tbody>${rows}</tbody>
    </table></div>
    ${conflicts}
    <label class="checkbox-row" style="margin-top:10px"><input type="checkbox" id="pfDetach"> Retirer des portefeuilles concernés les PDV <strong>absents</strong> du fichier</label>
    <div class="form-actions">
      <button type="button" class="btn btn-primary btn-sm" id="pfApply">Appliquer le portefeuille</button>
      <button type="button" class="btn btn-sm" id="pfCancel">Annuler</button>
    </div>`;
  panel.hidden = false;
  panel.scrollIntoView({ behavior: 'smooth', block: 'start' });

  panel.querySelector('#pfCancel').addEventListener('click', () => { panel.hidden = true; panel.innerHTML = ''; status.textContent = ''; });
  panel.querySelector('#pfApply').addEventListener('click', apply);
}

async function apply() {
  const mappings = {};
  panel.querySelectorAll('.pf-map').forEach((s) => { mappings[s.dataset.col] = s.value; });
  const detach = panel.querySelector('#pfDetach').checked;
  const active = Object.values(mappings).filter((v) => v !== 'ignore').length;
  const created = Object.values(mappings).filter((v) => v === 'new').length;
  if (!active) { alert('Toutes les colonnes sont ignorées : rien à appliquer.'); return; }
  if (!confirm(`Appliquer le portefeuille ?\n\n• ${active} colonne(s) prise(s) en compte\n• ${created} nouveau(x) commercial(aux) créé(s)${detach ? '\n• les PDV absents du fichier seront retirés des portefeuilles concernés' : ''}`)) return;

  const btn = panel.querySelector('#pfApply');
  btn.disabled = true;
  btn.textContent = 'Application…';
  try {
    const j = await post(cfg.applyUrl, { columns, mappings, detach_absent: detach });
    const s = j.summary;
    status.textContent = `Portefeuille mis à jour : ${nf(s.pdv_mis_a_jour)} PDV réaffecté(s), ${nf(s.pdv_crees)} PDV créé(s), ${nf(s.pdv_inchanges)} inchangé(s)`
      + (s.pdv_reactives ? `, ${nf(s.pdv_reactives)} réactivé(s)` : '')
      + (s.pdv_detaches ? `, ${nf(s.pdv_detaches)} retiré(s)` : '')
      + (s.commerciaux_crees ? `, ${nf(s.commerciaux_crees)} commercial(aux) créé(s)` : '')
      + (s.conflits_ignores ? `, ${nf(s.conflits_ignores)} conflit(s) non traité(s)` : '') + '. Rechargement…';
    if (window.showToast) window.showToast('Portefeuille mis à jour.');
    setTimeout(() => window.location.reload(), 1600);
  } catch (e) {
    alert(`Mise à jour impossible : ${e.message}`);
    btn.disabled = false;
    btn.textContent = 'Appliquer le portefeuille';
  }
}

input?.addEventListener('change', async () => {
  const file = input.files[0];
  if (!file) return;
  status.textContent = 'Lecture du fichier…';
  panel.hidden = true;
  try {
    const wb = await readSpreadsheetFile(file);
    columns = [];
    for (const sheet of wb.sheets || []) {
      const rows = sheet.rows || [];
      if (rows.length < 2) continue;
      columns.push(...(tabular(rows) || wide(rows)));
    }
    // Même commercial sur plusieurs feuilles : on regroupe
    const merged = new Map();
    columns.forEach((c) => { merged.set(c.header, [...(merged.get(c.header) || []), ...c.pdvs]); });
    columns = [...merged].map(([header, pdvs]) => ({ header, pdvs: [...new Set(pdvs)] }));
    if (!columns.length) throw new Error('aucune colonne de commercial avec des numéros de PDV (8 chiffres) trouvée.');

    status.textContent = 'Analyse…';
    const p = await post(cfg.previewUrl, { columns });
    status.textContent = `${file.name} analysé.`;
    renderPreview(p);
  } catch (e) {
    status.textContent = `Fichier non lisible : ${e.message}`;
  } finally {
    input.value = '';
  }
});
