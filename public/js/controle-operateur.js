/**
 * Contrôle opérateur des demandes (administrateur) : le relevé est lu ici, dans le navigateur ;
 * seules les transactions de la journée (PDV, montant, sens, heure, référence) sont envoyées à la caisse.
 */
import { readSpreadsheetFile } from './lib/xlsx-reader.js?v=2';
import { detectSheetStructure, extractOperatorRows, isOrangeReleve, parseOrangeReleve } from './lib/reconcile.js?v=2';

const C = window.CONTROLE;
const $ = (id) => document.getElementById(id);
const etat = (t, erreur) => { const e = $('coEtat'); if (e) { e.textContent = t; e.style.color = erreur ? 'var(--danger)' : ''; } };
const isoVersFr = (iso) => iso.split('-').reverse().join('/');

/** Sens de la transaction vu de la tête de pont : débit = UV envoyées (achat UV), crédit = UV reçues (retour). */
const SENS = { achat_uv: 'achat', envoi_uv: 'achat', retour_uv: 'retrait', appro_uv: 'retrait' };

function lignesDuFichier(classeur) {
  let meilleures = [];
  for (const feuille of classeur.sheets) {
    let lignes;
    if (isOrangeReleve(feuille.rows)) {
      const { rows } = parseOrangeReleve(feuille.rows);
      // Relevé de plusieurs jours : on ne garde que la journée contrôlée
      const jour = isoVersFr(C.journee);
      lignes = rows.filter((r) => !r.date || String(r.date).startsWith(jour))
        .map((r) => ({ pdv: r.pdv, montant: Math.round(r.montant), type: r.sens === 'debit' ? 'achat' : 'retrait', heure: r.heure || '', reference: r.reference || '' }));
    } else {
      const s = detectSheetStructure(feuille.rows);
      if (!s || s.mapping.pdv < 0) continue;
      lignes = extractOperatorRows(feuille.rows, s.headerIdx, s.mapping)
        .filter((r) => SENS[r.suggestedTypeOp])
        .map((r) => ({ pdv: String(r.pdv).replace(/\D/g, '').slice(-8), montant: Math.round(r.montant), type: SENS[r.suggestedTypeOp], heure: r.heure || '', reference: r.reference || '' }));
    }
    lignes = lignes.filter((l) => /^\d{8}$/.test(l.pdv) && l.montant > 0);
    if (lignes.length > meilleures.length) meilleures = lignes;
  }
  return meilleures;
}

async function importer(fichier) {
  try {
    etat(`Lecture de « ${fichier.name} »…`);
    const classeur = await readSpreadsheetFile(fichier);
    const lignes = lignesDuFichier(classeur);
    if (lignes.length === 0) {
      etat(`Aucune transaction du ${isoVersFr(C.journee)} trouvée dans ce fichier : vérifiez la journée et le relevé.`, true);
      return;
    }
    etat(`${lignes.length} transaction(s) lue(s), comparaison avec les demandes…`);
    const jeton = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const r = await fetch(C.url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': jeton },
      body: JSON.stringify({ journee: C.journee, fichier: fichier.name, lignes }),
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok || !j.ok) { etat(j.error || j.message || `Erreur de la caisse (${r.status}).`, true); return; }
    window.location.reload();
  } catch (e) {
    etat(`Fichier illisible : ${e.message}`, true);
  }
}

const champ = $('coFichier');
$('coChoisir')?.addEventListener('click', () => champ.click());
champ?.addEventListener('change', () => { if (champ.files[0]) importer(champ.files[0]); champ.value = ''; });
const zone = $('coImport');
zone?.addEventListener('dragover', (e) => { e.preventDefault(); });
zone?.addEventListener('drop', (e) => { e.preventDefault(); if (e.dataTransfer.files[0]) importer(e.dataTransfer.files[0]); });
