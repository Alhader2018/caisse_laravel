/* Rapprochement : lecture locale du fichier opérateur et comparaison avec le journal validé. */
import { readSpreadsheetFile } from './lib/xlsx-reader.js';
import { detectSheetStructure, extractOperatorRows, isOrangeReleve, parseOrangeReleve, pickBestSheetIndex, reconcileOperations, reconcileSms } from './lib/reconcile.js';

const C = window.RAPPRO;
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const fmt = (n) => Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
const formatF = (n, opts = {}) => (n < 0 ? '−' : opts.signed && n > 0 ? '+' : '') + fmt(n) + ' F';
const digits8 = (s) => String(s || '').replace(/\D/g, '').slice(-8);
const LABELS = { achat_uv: 'Achat', retour_uv: 'Retour', annulation_uv: 'Retour doublon', appro_uv: "Réception d'UV", envoi_uv: "Envoi d'UV" };
const REGLEMENT_FOR = { achat_uv: 'especes', retour_uv: 'especes', appro_uv: 'banque', annulation_uv: 'aucun', envoi_uv: 'banque' };

const state = { wb: null, sheetIdx: 0, structure: null, journal: null, tdp: null, res: null, tab: 'missing_journal',
  sms: [], tdpNumeros: new Set(), pdvs: new Set(), orange: null, resSms: null, smsParOperation: new Map() };
const fmtPdv = (d) => String(d || '').replace(/(\d{2})(?=\d)/g, '$1 ');
const isoVersFr = (iso) => String(iso || '').split('-').reverse().join('/');

function link(base, params) {
  const u = new URL(base, window.location.origin);
  Object.entries(params).forEach(([k, v]) => { if (v !== null && v !== undefined && v !== '') u.searchParams.set(k, v); });
  return u.toString();
}
function toast(msg, type) { if (window.showToast) window.showToast(msg, type); }

async function loadJournal() {
  if (state.journal) return;
  const r = await fetch(C.opsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
  if (!r.ok) throw new Error('impossible de charger le journal (connexion ?)');
  const j = await r.json();
  state.journal = j.operations || [];
  state.tdp = j.tdp;
  state.sms = j.sms || [];
  state.tdpNumeros = new Set((j.tdpNumeros || []).map((n) => digits8(n)));
  // Annuaire PDV : sert à proposer « Achat / Retour » (PDV) ou « Envoi / Réception d'UV » (autre compte)
  try {
    const a = await fetch(C.pdvLookupUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (a.ok) state.pdvs = new Set(Object.keys(await a.json()));
  } catch (e) { /* sans annuaire : types par défaut */ }
}

async function handleOperatorFile(file) {
  try {
    await loadJournal();
    const wb = await readSpreadsheetFile(file);
    if (!wb.sheets || wb.sheets.length === 0) throw new Error('Aucun onglet lisible trouvé dans ce fichier.');
    state.wb = wb;
    $('sheetSelect').innerHTML = wb.sheets.map((s, i) => `<option value="${i}">${esc(s.name)} (${s.rows.length} lignes)</option>`).join('');
    state.sheetIdx = Math.max(0, pickBestSheetIndex(wb.sheets, state.tdp));
    $('sheetSelect').value = String(state.sheetIdx);
    $('reconcileWorkspace').classList.remove('hidden');
    prepareSheetAndReconcile();
    toast(`Fichier « ${file.name} » analysé localement.`);
  } catch (err) {
    toast(`Erreur lecture fichier : ${err.message}`, 'error');
  }
}

function prepareSheetAndReconcile() {
  const sheet = state.wb.sheets[state.sheetIdx];
  if (!sheet) return;
  // Relevé Orange Money : lecture dédiée (colonnes connues), sans choix de colonnes
  state.orange = isOrangeReleve(sheet.rows) ? parseOrangeReleve(sheet.rows, { pdvs: state.pdvs, tdpNumeros: state.tdpNumeros }) : null;
  $('colControls').classList.toggle('hidden', !!state.orange);
  renderReleveInfo();
  if (state.orange) { runCurrentReconciliation(); return; }
  state.structure = detectSheetStructure(sheet.rows);
  const opts = '<option value="-1">— Aucune —</option>' + state.structure.headers.map((h, i) => `<option value="${i}">${esc(h)}</option>`).join('');
  [['colRefSelect', 'ref'], ['colPdvSelect', 'pdv'], ['colMontantSelect', 'montant']].forEach(([id, k]) => {
    $(id).innerHTML = opts;
    $(id).value = String(state.structure.mapping[k]);
  });
  majResumeColonnes();
  runCurrentReconciliation();
}

/** « Colonnes détectées : … (modifier) » ; le choix s'ouvre de lui-même s'il manque le PDV ou le montant. */
function majResumeColonnes() {
  const m = state.structure.mapping;
  const h = state.structure.headers;
  const nom = (i) => (i >= 0 ? h[i] : null);
  const montant = nom(m.montant) || [nom(m.debit), nom(m.credit)].filter(Boolean).join(' / ') || null;
  const manque = m.pdv < 0 || !montant;
  $('colResume').textContent = manque
    ? '⚠ Colonnes à choisir : le PDV ou le montant n\'a pas été trouvé'
    : `Colonnes détectées : PDV « ${nom(m.pdv)} », montant « ${montant} »${m.ref >= 0 ? `, référence « ${nom(m.ref)} »` : ''} — modifier`;
  $('colControls').open = manque;
}

/** Résumé du relevé Orange : compte, période, soldes UV, lignes ignorées, cohérence avec la tête de pont et la journée. */
function renderReleveInfo() {
  const box = $('releveInfo');
  const o = state.orange;
  if (!o) { box.classList.add('hidden'); box.innerHTML = ''; return; }
  const i = o.info;
  const alertes = [];
  if (state.tdp && state.tdp.numero && i.compte && digits8(state.tdp.numero) !== i.compte) {
    alertes.push(`Le relevé est celui du compte ${fmtPdv(i.compte)}, pas celui de ${esc(state.tdp.nom)} (${fmtPdv(digits8(state.tdp.numero))}).`);
  }
  const journee = isoVersFr(C.journee);
  if (i.dates.length && !i.dates.includes(journee)) alertes.push(`Le relevé porte sur le ${esc(i.dates.join(', '))}, la journée choisie est le ${esc(journee)}.`);
  const ign = i.ignorees;
  box.innerHTML = `
    <strong>Relevé Orange Money reconnu</strong> · compte ${esc(fmtPdv(i.compte) || '—')} · ${esc(i.debut || '?')} → ${esc(i.fin || '?')}
    <span class="cell-sub">${o.rows.length} transaction(s) UV réussie(s) gardée(s) · ignorées : ${ign.echecs} échouée(s), ${ign.commissions} ligne(s) de commission, ${ign.autresWallets} sur le wallet Commission</span>
    ${i.soldeInitial !== null ? `<span class="cell-sub">Solde UV (wallet Normal) : ${formatF(i.soldeInitial)} au début → <strong>${formatF(i.soldeFinal ?? 0)}</strong> en fin de période</span>` : ''}
    ${alertes.map((a) => `<span class="cell-sub" style="color:var(--danger);font-weight:600">⚠ ${a}</span>`).join('')}`;
  box.classList.remove('hidden');
}

/** Propositions lues dans les SMS du jour (numéro + montant), comme le panneau « SMS du jour » de la Saisie. */
function smsPropositions() {
  if (!window.SmsAnalyse) return [];
  const out = [];
  for (const s of state.sms) {
    const props = window.SmsAnalyse.analyser({ expediteur: s.expediteur, message: s.message, heure: s.heure.slice(0, 5) });
    if (!props.length) out.push({ smsId: s.id, heure: s.heure, expediteur: s.expediteur, message: s.message, pdv: '', montant: null });
    props.forEach((p) => out.push({ smsId: s.id, heure: s.heure, expediteur: s.expediteur, message: s.message, pdv: p.pdv, montant: p.montant, retour: p.tile === 'retour_uv:especes' }));
  }
  return out;
}

function runCurrentReconciliation() {
  const sheet = state.wb.sheets[state.sheetIdx];
  const rows = state.orange ? state.orange.rows : extractOperatorRows(sheet.rows, state.structure.headerIdx, state.structure.mapping);
  const res = reconcileOperations(rows, state.journal);
  state.res = res;
  state.resSms = reconcileSms(smsPropositions(), rows);
  state.smsParOperation = new Map([...state.resSms.confirmes, ...state.resSms.milliers].map((m) => [m.operator, m.sms]));
  const rs = state.resSms;
  const smsAvecMontant = rs.confirmes.length + rs.milliers.length + rs.introuvables.length;

  $('reconcileSummary').innerHTML = `
    <div class="rec-stat"><div class="lbl">Rapprochées</div><div class="val" style="color:var(--ok)">${res.counts.matched}</div></div>
    <div class="rec-stat"><div class="lbl">Manquantes journal</div><div class="val" style="color:${res.counts.missingInJournal > 0 ? 'var(--danger)' : 'var(--ok)'}">${res.counts.missingInJournal}</div></div>
    <div class="rec-stat"><div class="lbl">Écarts montant</div><div class="val" style="color:${res.counts.mismatches > 0 ? 'var(--warning)' : 'var(--ok)'}">${res.counts.mismatches}</div></div>
    <div class="rec-stat"><div class="lbl">Absentes opérateur (UV)</div><div class="val" style="color:${res.counts.missingInOperator > 0 ? 'var(--warning)' : 'var(--ok)'}">${res.counts.missingInOperator}</div></div>
    <div class="rec-stat"><div class="lbl">SMS confirmés par l'opérateur</div><div class="val" style="color:var(--ok)">${rs.confirmes.length} / ${smsAvecMontant}</div></div>
    <div class="rec-stat"><div class="lbl">SMS sans transaction</div><div class="val" style="color:${rs.introuvables.length + rs.milliers.length > 0 ? 'var(--danger)' : 'var(--ok)'}">${rs.introuvables.length + rs.milliers.length}</div></div>`;

  const tabCounts = { missing_journal: res.counts.missingInJournal, mismatches: res.counts.mismatches, missing_operator: res.counts.missingInOperator, matched: res.counts.matched,
    sms: smsAvecMontant, recus_sans_sms: rs.recusSansSms.length };
  document.querySelectorAll('#reconcileTabs [data-rec-tab]').forEach((b) => {
    b.textContent = b.textContent.replace(/\s*\(\d+\)$/, '') + ` (${tabCounts[b.dataset.recTab] ?? 0})`;
  });
  renderReconcileTable();
}

function smsCell(sms) {
  return sms ? `<span class="badge badge-ok">SMS ${esc(sms.heure.slice(0, 5))}</span><span class="cell-sub">${esc(sms.message.slice(0, 60))}</span>` : '<span class="hint" style="margin:0">—</span>';
}

function renderReconcileTable() {
  const res = state.res;
  if (!res) return;
  const thead = $('reconcileHead');
  const tbody = $('reconcileBody');
  const empty = (n, msg) => `<tr><td colspan="${n}" class="empty-cell">${msg}</td></tr>`;

  if (state.tab === 'missing_journal') {
    thead.innerHTML = '<tr><th>Heure</th><th>PDV (opérateur)</th><th class="num">Montant</th><th>Réf.</th><th>Libellé</th><th>SMS du PDV</th><th style="text-align:right">Action</th></tr>';
    tbody.innerHTML = res.missingInJournal.length === 0 ? empty(7, 'Aucune opération opérateur manquante dans le journal.') :
      res.missingInJournal.map((r) => {
        const type = r.suggestedTypeOp || 'achat_uv';
        const add = link(C.saisieUrl, { type_op: type, reglement: REGLEMENT_FOR[type] || 'especes', pdv: digits8(r.pdv), montant: r.montant, heure: r.heure, ref: r.reference, commentaire: r.typeText ? `Rapprochement : ${r.typeText}` : '' });
        const claim = link(C.reclamationUrl, { pdv: digits8(r.pdv), categorie: 'autre', operateur: r.montant, ref: r.reference, description: `Opération opérateur (${r.heure || '—'}) absente du journal : ${r.typeText || formatF(r.montant)}` });
        return `<tr>
          <td>${esc(r.heure || '—')}</td>
          <td><strong>${esc(r.pdv || '—')}</strong></td>
          <td class="num"><strong>${formatF(r.montant)}</strong></td>
          <td><code>${esc(r.reference || '—')}</code></td>
          <td>${esc(r.typeText || '—')}${r.horsAnnuaire ? '<span class="cell-sub">Hors annuaire</span>' : ''}</td>
          <td>${smsCell(state.smsParOperation.get(r))}</td>
          <td class="cell-actions"><a class="btn btn-sm btn-primary" href="${esc(add)}">Ajouter</a> <a class="btn btn-sm" href="${esc(claim)}">Réclamer</a></td>
        </tr>`;
      }).join('');
    return;
  }

  if (state.tab === 'mismatches') {
    const all = [...res.amountMismatches.map((m) => ({ kind: 'amount', ...m })), ...(res.nearPdvMatches || []).map((m) => ({ kind: 'near_pdv', ...m }))];
    thead.innerHTML = '<tr><th>Anomalie / Réf.</th><th>PDV</th><th class="num">Opérateur</th><th class="num">Journal</th><th class="num">Écart</th><th style="text-align:right">Action</th></tr>';
    tbody.innerHTML = all.length === 0 ? empty(6, 'Aucun écart ni anomalie détecté.') :
      all.map((m) => {
        const claim = link(C.reclamationUrl, { operation_id: m.journal.id, pdv: digits8(m.operator.pdv || m.journal.pdv_numero), categorie: m.kind === 'near_pdv' ? 'erreur_numero_pdv' : 'ecart_montant', declare: m.journal.montant, operateur: m.operator.montant, ref: m.operator.reference || m.journal.reference_op, description: m.note || `Écart constaté entre journal (${formatF(m.journal.montant)}) et opérateur (${formatF(m.operator.montant)})` });
        return `<tr>
          <td><span class="badge ${m.kind === 'near_pdv' ? 'badge-warn' : 'badge-danger'}">${esc(m.note || 'Écart')}</span><span class="cell-sub"><code>${esc(m.operator.reference || '—')}</code></span></td>
          <td><strong>${esc(m.operator.pdv || m.journal.pdv_numero || '—')}</strong>${m.kind === 'near_pdv' ? `<span class="cell-sub">Journal : ${esc(m.journal.pdv_numero)}</span>` : ''}</td>
          <td class="num">${formatF(m.operator.montant)}</td>
          <td class="num">${formatF(m.journal.montant)}</td>
          <td class="num"><strong style="color:var(--danger)">${m.kind === 'near_pdv' ? 'N° PDV' : formatF(m.diff, { signed: true })}</strong></td>
          <td class="cell-actions"><a class="btn btn-sm" href="${esc(claim)}">Réclamer</a></td>
        </tr>`;
      }).join('');
    return;
  }

  if (state.tab === 'missing_operator') {
    thead.innerHTML = '<tr><th>Heure</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Réf.</th><th style="text-align:right">Action</th></tr>';
    tbody.innerHTML = res.missingInOperator.length === 0 ? empty(6, 'Toutes les opérations UV du journal figurent dans le fichier opérateur.') :
      res.missingInOperator.map((j) => {
        const claim = link(C.reclamationUrl, { operation_id: j.id, pdv: j.pdv_numero, categorie: 'retour_non_confirme', declare: j.montant, operateur: 0, ref: j.reference_op, description: `${LABELS[j.type_op] || j.type_op} de ${formatF(j.montant)} non confirmé dans le relevé opérateur (${j.heure || '—'}).` });
        return `<tr>
          <td>${esc(j.heure || '—')}</td>
          <td>${esc(LABELS[j.type_op] || j.label || j.type_op)}</td>
          <td><strong>${esc(j.pdv_numero ? j.pdv_numero.replace(/(\d{2})(?=\d)/g, '$1 ') : j.compte_libelle || '—')}</strong></td>
          <td class="num">${formatF(j.montant)}</td>
          <td><code>${esc(j.reference_op || '—')}</code></td>
          <td class="cell-actions"><a class="btn btn-sm btn-primary" href="${esc(claim)}">Réclamer</a></td>
        </tr>`;
      }).join('');
    return;
  }

  if (state.tab === 'sms') {
    const rs = state.resSms;
    const lignes = [
      ...rs.introuvables.map((p) => ({ p, etat: 'introuvable' })),
      ...rs.milliers.map((m) => ({ p: m.sms, op: m.operator, etat: 'milliers', ecart: m.ecartMin })),
      ...rs.confirmes.map((m) => ({ p: m.sms, op: m.operator, etat: 'confirme', ecart: m.ecartMin })),
    ];
    thead.innerHTML = '<tr><th>SMS</th><th>Lu dans le SMS</th><th>Relevé opérateur</th><th>Résultat</th><th style="text-align:right">Action</th></tr>';
    const note = rs.sansMontant.length ? `<tr><td colspan="5" class="hint" style="padding:8px">${rs.sansMontant.length} SMS sans numéro ou montant exploitable ne sont pas rapprochés.</td></tr>` : '';
    tbody.innerHTML = (lignes.length === 0 ? empty(5, state.sms.length ? 'Aucun SMS avec un numéro et un montant pour cette journée.' : 'Aucun SMS reçu pour cette journée.') :
      lignes.map(({ p, op, etat, ecart }) => {
        const badge = etat === 'confirme' ? `<span class="badge badge-ok">Confirmé${ecart ? ` (${ecart} min d'écart)` : ''}</span>`
          : etat === 'milliers' ? `<span class="badge badge-warn">Montant × 1 000 dans le relevé</span>`
          : `<span class="badge badge-danger">Aucune transaction dans le relevé</span>`;
        const claim = link(C.reclamationUrl, { pdv: p.pdv, categorie: 'retour_non_confirme', declare: p.montant, operateur: op ? op.montant : 0, ref: op ? op.reference : '',
          description: `SMS de ${p.expediteur} à ${p.heure} (« ${p.message.slice(0, 120)} ») : ${op ? `relevé ${formatF(op.montant)}` : 'aucune transaction correspondante dans le relevé opérateur'}.` });
        return `<tr>
          <td><strong>${esc(p.heure.slice(0, 5))}</strong> · ${esc(p.expediteur)}<span class="cell-sub">${esc(p.message.slice(0, 140))}</span></td>
          <td>${p.retour ? 'Retour · ' : ''}<strong>${esc(fmtPdv(p.pdv))}</strong> · ${formatF(p.montant)}</td>
          <td>${op ? `${esc(op.heure)} · ${esc(op.sens === 'credit' ? 'Réception' : op.sens === 'debit' ? 'Envoi' : '')} ${formatF(op.montant)}<span class="cell-sub"><code>${esc(op.reference || '—')}</code></span>` : '—'}</td>
          <td>${badge}</td>
          <td class="cell-actions">${etat === 'confirme' ? '' : `<a class="btn btn-sm" href="${esc(claim)}">Réclamer</a>`}</td>
        </tr>`;
      }).join('')) + note;
    return;
  }

  if (state.tab === 'recus_sans_sms') {
    const list = state.resSms.recusSansSms;
    thead.innerHTML = '<tr><th>Heure</th><th>Correspondant</th><th class="num">Montant reçu</th><th>Réf.</th></tr>';
    tbody.innerHTML = list.length === 0 ? empty(4, 'Chaque réception d\'UV du relevé a son SMS.') :
      list.map((r) => `<tr>
        <td>${esc(r.heure || '—')}</td>
        <td><strong>${esc(fmtPdv(r.pdv) || '—')}</strong>${r.horsAnnuaire ? '<span class="cell-sub">Hors annuaire</span>' : ''}</td>
        <td class="num">${formatF(r.montant)}</td>
        <td><code>${esc(r.reference || '—')}</code></td>
      </tr>`).join('');
    return;
  }

  thead.innerHTML = '<tr><th>Heure</th><th>PDV</th><th class="num">Montant</th><th>Réf.</th><th>Correspondance</th></tr>';
  tbody.innerHTML = res.matched.length === 0 ? empty(5, 'Aucune correspondance trouvée.') :
    res.matched.map((m) => `<tr>
      <td>${esc(m.journal.heure || m.operator.heure || '—')}</td>
      <td><strong>${esc(m.journal.pdv_numero || m.operator.pdv || '—')}</strong></td>
      <td class="num">${formatF(m.operator.montant)}</td>
      <td><code>${esc(m.operator.reference || m.journal.reference_op || '—')}</code></td>
      <td><span class="badge badge-ok">${esc(m.matchBy)}</span></td>
    </tr>`).join('');
}

/* ---------- Événements ---------- */
const dropzone = $('reconcileDropzone');
const fileInput = $('operatorFileInput');
$('pickOperatorFileBtn').addEventListener('click', () => fileInput.click());
fileInput.addEventListener('change', () => { if (fileInput.files[0]) handleOperatorFile(fileInput.files[0]); });
dropzone.addEventListener('dragover', (e) => { e.preventDefault(); dropzone.classList.add('dragover'); });
dropzone.addEventListener('dragleave', () => dropzone.classList.remove('dragover'));
dropzone.addEventListener('drop', (e) => { e.preventDefault(); dropzone.classList.remove('dragover'); if (e.dataTransfer.files[0]) handleOperatorFile(e.dataTransfer.files[0]); });
$('sheetSelect').addEventListener('change', (e) => { state.sheetIdx = Number(e.target.value) || 0; prepareSheetAndReconcile(); });
[['colRefSelect', 'ref'], ['colPdvSelect', 'pdv'], ['colMontantSelect', 'montant']].forEach(([id, k]) =>
  $(id).addEventListener('change', () => {
    if (!state.structure) return;
    state.structure.mapping[k] = Number($(id).value);
    majResumeColonnes();
    $('colControls').open = true; // l'utilisateur est en train de corriger : on garde le choix ouvert
    runCurrentReconciliation();
  }));
document.querySelectorAll('#reconcileTabs [data-rec-tab]').forEach((btn) => btn.addEventListener('click', () => {
  state.tab = btn.dataset.recTab;
  document.querySelectorAll('#reconcileTabs [data-rec-tab]').forEach((b) => b.classList.toggle('active', b === btn));
  renderReconcileTable();
}));
$('clearReconcileBtn').addEventListener('click', () => {
  state.wb = null; state.res = null; state.orange = null; state.resSms = null; fileInput.value = '';
  $('reconcileWorkspace').classList.add('hidden');
});
