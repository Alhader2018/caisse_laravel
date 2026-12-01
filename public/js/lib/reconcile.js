/**
 * Rapprochement local entre l'extraction opérateur (.xlsx / .csv) et le Journal du jour
 */

function normText(s) {
  return String(s || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .trim();
}

function normRef(s) {
  return String(s || '')
    .toUpperCase()
    .replace(/[^A-Z0-9]/g, '');
}

function normPdv(s) {
  return String(s || '')
    .replace(/\s+/g, '')
    .replace(/^(\+225|\+221|\+237|\+228|\+229|\+226|\+223|00)/, '')
    .replace(/[^\dA-Za-z]/g, '')
    .toUpperCase();
}

function parseExcelAmount(raw) {
  if (raw === null || raw === undefined || raw === '') return 0;
  const cleaned = String(raw)
    .replace(/\u00A0|\u202F|\s/g, '')
    .replace(/fcfa|xof|xaf|f$/i, '')
    .replace(/,/g, '.');
  const n = parseFloat(cleaned);
  return Number.isNaN(n) ? 0 : Math.round(n);
}

function parseExcelTime(raw) {
  if (!raw) return '';
  const s = String(raw).trim();
  const m = /(\d{1,2}):(\d{2})/.exec(s);
  if (m) return `${m[1].padStart(2, '0')}:${m[2]}`;
  // Nombre décimal Excel (fraction de jour ou date+heure)
  const num = parseFloat(s);
  if (!Number.isNaN(num) && num > 0) {
    const frac = num - Math.floor(num);
    if (frac > 0) {
      const mins = Math.round(frac * 24 * 60);
      const hh = Math.floor(mins / 60) % 24;
      const mm = mins % 60;
      return `${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}`;
    }
  }
  return '';
}

/**
 * Trouve l'onglet correspondant le mieux à la tête de pont active.
 */
export function pickBestSheetIndex(sheets, tdp) {
  if (!sheets || sheets.length === 0) return -1;
  if (!tdp) return 0;

  const targets = [tdp.sheet_name, tdp.code, tdp.nom]
    .filter(Boolean)
    .map(normText);

  for (let i = 0; i < sheets.length; i++) {
    const sn = normText(sheets[i].name);
    if (targets.includes(sn)) return i;
  }
  for (let i = 0; i < sheets.length; i++) {
    const sn = normText(sheets[i].name);
    if (targets.some((t) => t && (sn.includes(t) || t.includes(sn)))) return i;
  }
  return 0;
}

const HEADER_HINTS = {
  ref: ['ref', 'reference', 'id trans', 'transaction', 'txid', 'code op', 'n° op', 'num op'],
  pdv: ['pdv', 'destinataire', 'beneficiaire', 'compte', 'msisdn', 'numero', 'agent', 'client', 'contrepartie', 'expediteur'],
  montant: ['montant', 'amount', 'valeur', 'somme', 'uv'],
  debit: ['debit', 'sortie', 'envoi', 'envoye'],
  credit: ['credit', 'entree', 'recu', 'retour'],
  heure: ['heure', 'date', 'time', 'horodatage'],
  type: ['type', 'operation', 'libelle', 'service', 'nature', 'sens'],
  statut: ['statut', 'status', 'etat'],
};

function scoreHeaderRow(row) {
  let score = 0;
  for (const cell of row) {
    const c = normText(cell);
    if (!c) continue;
    for (const keywords of Object.values(HEADER_HINTS)) {
      if (keywords.some((k) => c.includes(k))) {
        score++;
        break;
      }
    }
  }
  return score;
}

export function detectSheetStructure(rows) {
  let headerIdx = 0;
  let bestScore = -1;
  const maxScan = Math.min(rows.length, 40);
  for (let i = 0; i < maxScan; i++) {
    const sc = scoreHeaderRow(rows[i]);
    if (sc > bestScore) {
      bestScore = sc;
      headerIdx = i;
    }
  }

  const headers = (rows[headerIdx] || []).map((h, idx) => h || `Col ${idx + 1}`);
  const mapping = {
    ref: -1,
    pdv: -1,
    montant: -1,
    debit: -1,
    credit: -1,
    heure: -1,
    type: -1,
    statut: -1,
  };

  headers.forEach((h, idx) => {
    const nh = normText(h);
    for (const [key, keywords] of Object.entries(HEADER_HINTS)) {
      if (mapping[key] === -1 && keywords.some((k) => nh.includes(k))) {
        mapping[key] = idx;
      }
    }
  });

  return { headerIdx, headers, mapping };
}

export function extractOperatorRows(rows, headerIdx, mapping) {
  const out = [];
  for (let i = headerIdx + 1; i < rows.length; i++) {
    const r = rows[i];
    if (!r || r.every((c) => !c)) continue;

    // Ignore les lignes de total
    const firstNonEmpty = normText(r.find((c) => c) || '');
    if (firstNonEmpty.startsWith('total') || firstNonEmpty.startsWith('sous-total') || firstNonEmpty.startsWith('solde')) continue;

    // Ignore les lignes échouées / annulées si colonne statut présente
    const statut = mapping.statut >= 0 ? normText(r[mapping.statut]) : '';
    if (statut && (statut.includes('echou') || statut.includes('echec') || statut.includes('fail') || statut.includes('rejet'))) {
      continue;
    }

    let montant = 0;
    let inferredDirection = 'achat_uv'; // sortie UV par défaut
    if (mapping.montant >= 0) {
      montant = Math.abs(parseExcelAmount(r[mapping.montant]));
      const signed = parseExcelAmount(r[mapping.montant]);
      if (signed > 0 && normText(r[mapping.type] || '').includes('retour')) {
        inferredDirection = 'retour_uv';
      }
    } else {
      const deb = mapping.debit >= 0 ? Math.abs(parseExcelAmount(r[mapping.debit])) : 0;
      const cred = mapping.credit >= 0 ? Math.abs(parseExcelAmount(r[mapping.credit])) : 0;
      if (deb > 0) {
        montant = deb;
        inferredDirection = 'achat_uv';
      } else if (cred > 0) {
        montant = cred;
        inferredDirection = 'retour_uv';
      }
    }

    if (montant <= 0) continue;

    const typeText = mapping.type >= 0 ? String(r[mapping.type] || '') : '';
    const nt = normText(typeText);
    if (nt.includes('retour') || nt.includes('appro') || nt.includes('retrait') || nt.includes('credit') || nt.includes('recu')) {
      inferredDirection = nt.includes('appro') ? 'appro_uv' : 'retour_uv';
    } else if (nt.includes('annul') || nt.includes('doublon') || nt.includes('revers')) {
      inferredDirection = 'annulation_uv';
    }

    out.push({
      rowNumber: i + 1,
      reference: mapping.ref >= 0 ? String(r[mapping.ref] || '').trim() : '',
      pdv: mapping.pdv >= 0 ? String(r[mapping.pdv] || '').trim() : '',
      montant,
      heure: mapping.heure >= 0 ? parseExcelTime(r[mapping.heure]) : '',
      typeText,
      suggestedTypeOp: inferredDirection,
    });
  }
  return out;
}

/* ==================== Relevé Orange Money (« Relevé de vos opérations ») ==================== */

const cellTxt = (v) => String(v ?? '').trim();

/** Colonnes de la ligne d'en-tête « N° | Date | Heure | Référence | … | Débit | Crédit » d'un relevé Orange Money. */
function orangeHeader(row) {
  const n = (row || []).map((c) => normText(c));
  if (n[0] !== 'n°' && n[0] !== 'no' && n[0] !== 'n') return null;
  const idx = (pred, from = 0) => n.findIndex((c, i) => i >= from && pred(c));
  const date = idx((c) => c === 'date');
  const heure = idx((c) => c === 'heure');
  const ref = idx((c) => c.startsWith('reference'));
  const debit = idx((c) => c === 'debit');
  const credit = idx((c) => c === 'credit');
  if (date < 0 || heure < 0 || ref < 0 || debit < 0 || credit < 0) return null;
  const compteAgent = idx((c) => c.startsWith('n° de compte'));
  const compteCorresp = compteAgent >= 0 ? idx((c) => c.startsWith('n° de compte'), compteAgent + 1) : -1;
  return {
    date, heure, ref, debit, credit,
    service: idx((c) => c === 'service'),
    statut: idx((c) => c === 'statut'),
    walletAgent: idx((c) => c === 'wallet'),
    compteAgent,
    compteCorresp,
  };
}

/** Vrai si le fichier est un relevé Orange Money (en-tête « Relevé de vos opérations » ou colonnes caractéristiques). */
export function isOrangeReleve(rows) {
  const max = Math.min(rows.length, 60);
  for (let i = 0; i < max; i++) {
    if (normText(cellTxt((rows[i] || [])[0])).startsWith('releve de vos operations')) return true;
    if (orangeHeader(rows[i])) return true;
  }
  return false;
}

/**
 * Lit un relevé Orange Money : seules les transactions RÉUSSIES du wallet « Normal » (les UV) sont gardées.
 * Ignorés : transactions échouées, commissions, wallet Commission, totaux, soldes.
 * Débit = UV envoyées par la tête de pont au correspondant ; Crédit = UV reçues du correspondant.
 *
 * @param rows lignes du fichier
 * @param opts {pdvs: Set<string>, tdpNumeros: Set<string>} annuaire, pour proposer le type d'opération
 */
export function parseOrangeReleve(rows, opts = {}) {
  const pdvs = opts.pdvs || new Set();
  const tdpNumeros = opts.tdpNumeros || new Set();
  const info = {
    compte: '', debut: '', fin: '', soldeInitial: null, soldeFinal: null,
    ignorees: { echecs: 0, commissions: 0, autresWallets: 0 },
    dates: new Set(),
  };
  const out = [];
  let h = null;
  let sectionWallet = '';

  rows.forEach((r, i) => {
    const c0 = normText(cellTxt((r || [])[0]));
    const val3 = cellTxt((r || [])[3]);
    if (c0.startsWith('compte orange money')) info.compte = (val3.match(/\d{8}/) || [''])[0];
    if (c0.startsWith('debut de periode')) info.debut = val3;
    if (c0.startsWith('fin de periode')) info.fin = val3;

    const header = orangeHeader(r);
    if (header) { h = header; return; }
    if (!h) return;

    // Ligne de section (« Transactions réussies · Wallet Normal · … · Solde initial · 5 695 091.00 »)
    const libSection = normText(cellTxt(r[h.ref]));
    if (!c0 && libSection.startsWith('transactions')) {
      sectionWallet = normText(cellTxt(r[h.service])).replace(/^wallet\s*/, '');
      const reussies = libSection.includes('reussi');
      if (reussies && sectionWallet === 'normal' && normText(cellTxt(r[h.compteCorresp])).startsWith('solde initial')) {
        info.soldeInitial = parseExcelAmount(r[h.credit]) - parseExcelAmount(r[h.debit]);
      }
      return;
    }
    if (c0 === 'solde') {
      if (sectionWallet === 'normal' && normText(cellTxt(r[h.compteCorresp])).startsWith('solde final')) {
        info.soldeFinal = parseExcelAmount(r[h.credit]) - parseExcelAmount(r[h.debit]);
      }
      return;
    }
    if (c0.startsWith('total') || !/^\d[\d\s  ]*$/.test(cellTxt(r[0]))) return;

    const service = normText(cellTxt(r[h.service]));
    if (service.startsWith('commission')) { info.ignorees.commissions++; return; }
    const statut = normText(cellTxt(r[h.statut]));
    if (!statut.startsWith('succes')) { info.ignorees.echecs++; return; }
    const wallet = normText(cellTxt(r[h.walletAgent])) || sectionWallet;
    if (wallet !== 'normal') { info.ignorees.autresWallets++; return; }

    const debit = parseExcelAmount(r[h.debit]);
    const credit = parseExcelAmount(r[h.credit]);
    const montant = debit > 0 ? debit : credit;
    if (montant <= 0) return;
    const pdv = cellTxt(r[h.compteCorresp]).replace(/\D/g, '').slice(-8);
    const sens = debit > 0 ? 'debit' : 'credit';
    const connu = pdvs.has(pdv);
    const tdp = tdpNumeros.has(pdv);
    let suggestedTypeOp;
    if (sens === 'debit') suggestedTypeOp = tdp || (!connu && pdvs.size) ? 'envoi_uv' : 'achat_uv';
    else suggestedTypeOp = tdp || (!connu && pdvs.size) ? 'appro_uv' : 'retour_uv';

    const heureSec = (cellTxt(r[h.heure]).match(/\d{1,2}:\d{2}(:\d{2})?/) || [''])[0];
    const date = cellTxt(r[h.date]);
    if (date) info.dates.add(date);
    out.push({
      rowNumber: i + 1,
      reference: cellTxt(r[h.ref]),
      pdv,
      montant,
      heure: heureSec.slice(0, 5),
      heureSec,
      date,
      sens,
      horsAnnuaire: !connu && !tdp,
      typeText: `${sens === 'debit' ? 'Envoi' : 'Réception'} ${cellTxt(r[h.service]) || ''}`.trim(),
      suggestedTypeOp,
    });
  });

  info.dates = [...info.dates];
  return { rows: out, info };
}

/* ==================== Rapprochement SMS ↔ relevé opérateur ==================== */

const enSecondes = (hhmmss) => {
  const m = /(\d{1,2}):(\d{2})(?::(\d{2}))?/.exec(String(hhmmss || ''));
  return m ? Number(m[1]) * 3600 + Number(m[2]) * 60 + Number(m[3] || 0) : null;
};

/**
 * Chaque proposition lue dans un SMS (numéro + montant) est cherchée dans le relevé : même numéro, même montant
 * (ou ×1 000, oubli fréquent des « mils »), transaction la plus proche dans le temps. Une transaction ne sert qu'une fois.
 *
 * @param smsProps [{smsId, heure, expediteur, message, pdv, montant, retour}]
 * @param operatorRows lignes du relevé (parseOrangeReleve ou extractOperatorRows)
 * @return {{confirmes, milliers, introuvables, sansMontant, recusSansSms}}
 */
export function reconcileSms(smsProps, operatorRows) {
  const used = new Set();
  const confirmes = [];
  const milliers = [];
  const introuvables = [];
  const sansMontant = [];

  const chercher = (p, montant) => {
    const tSms = enSecondes(p.heure);
    let best = null;
    operatorRows.forEach((r, idx) => {
      if (used.has(idx) || normPdv(r.pdv).slice(-8) !== p.pdv || r.montant !== montant) return;
      // « Retour » annoncé par SMS = UV reçues par la tête de pont (crédit)
      if (p.retour && r.sens && r.sens !== 'credit') return;
      const tOp = enSecondes(r.heureSec || r.heure);
      const ecart = tSms !== null && tOp !== null ? Math.abs(tOp - tSms) : 86400;
      if (!best || ecart < best.ecart) best = { idx, r, ecart };
    });
    return best;
  };

  for (const p of smsProps) {
    if (!p.pdv || !p.montant) { sansMontant.push(p); continue; }
    const exact = chercher(p, p.montant);
    if (exact) {
      used.add(exact.idx);
      confirmes.push({ sms: p, operator: exact.r, ecartMin: Math.round(exact.ecart / 60) });
      continue;
    }
    const x1000 = p.montant < 1000000 ? chercher(p, p.montant * 1000) : null;
    if (x1000) {
      used.add(x1000.idx);
      milliers.push({ sms: p, operator: x1000.r, ecartMin: Math.round(x1000.ecart / 60) });
      continue;
    }
    introuvables.push(p);
  }

  // Réceptions d'UV (crédits) sans SMS du PDV : souvent normal, mais utile pour repérer un retour non annoncé
  const recusSansSms = operatorRows.filter((r, idx) => !used.has(idx) && r.sens === 'credit');
  return { confirmes, milliers, introuvables, sansMontant, recusSansSms };
}

/* ==================== Audit des retours par PDV (SMS ↔ relevé opérateur uniquement) ==================== */

/** Jour (« 30/11/2026 » ou « 2026-11-30 ») + heure → secondes depuis 1970, ou null. */
function horodatage(date, heure) {
  const d = String(date || '').trim();
  let j = null;
  let m = /^(\d{4})-(\d{2})-(\d{2})/.exec(d);
  if (m) j = Date.UTC(+m[1], +m[2] - 1, +m[3]);
  else if ((m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})/.exec(d))) j = Date.UTC(+m[3], +m[2] - 1, +m[1]);
  const s = enSecondes(heure);
  return j === null || s === null ? null : j / 1000 + s;
}

export const AUDIT_STATUTS = {
  annonce_non_recu: 'Retour annoncé, absent du relevé',
  milliers: 'Montant écrit en milliers',
  sans_retour: 'UV reçues, aucun retour',
  non_annonce: 'Retour sans SMS',
  concordant: 'Concordant',
};

/**
 * Pour chaque PDV : UV envoyées par la tête de pont (débits du relevé), UV rendues (crédits du relevé)
 * et retours annoncés par SMS. Chaque SMS de retour est cherché dans le relevé : même PDV, même montant
 * (ou × 1 000 : « Retour 50 » pour 50 000), réception d'UV la plus proche dans le temps (48 h au plus).
 * Un SMS sans le mot « retour » compte comme retour seulement s'il correspond à une réception du relevé
 * (sinon c'est souvent une demande d'UV). Aucune donnée de la caisse n'est utilisée.
 *
 * @param smsProps [{smsId, date:'AAAA-MM-JJ', heure, expediteur, message, pdv, montant, retour}]
 * @param operatorRows lignes de parseOrangeReleve (date « JJ/MM/AAAA », heureSec, pdv, montant, sens)
 * @param opts {pdvs: Set<string>} PDV de l'annuaire (vide = tous les numéros), {exclus: Set<string>} têtes de pont, compte du relevé
 */
export function auditRetoursPdv(smsProps, operatorRows, opts = {}) {
  const pdvs = opts.pdvs || new Set();
  const exclus = opts.exclus || new Set();
  const estPdv = (n) => !!n && !exclus.has(n) && (pdvs.size === 0 || pdvs.has(n));
  const FENETRE = 48 * 3600;

  const ops = [];
  const horsPdv = { nb: 0, envoye: 0, recu: 0, numeros: new Set() };
  operatorRows.forEach((r) => {
    const pdv = normPdv(r.pdv).slice(-8);
    if (!estPdv(pdv)) {
      if (pdv && !exclus.has(pdv)) {
        horsPdv.nb++; horsPdv.numeros.add(pdv);
        if (r.sens === 'debit') horsPdv.envoye += r.montant; else horsPdv.recu += r.montant;
      }
      return;
    }
    ops.push({ ...r, pdv, t: horodatage(r.date, r.heureSec || r.heure) });
  });

  const fiches = new Map();
  const fiche = (pdv) => {
    if (!fiches.has(pdv)) {
      fiches.set(pdv, { pdv, envoye: 0, nbEnvois: 0, recu: 0, nbRetours: 0, annonce: 0, sms: [], retoursSansSms: [] });
    }
    return fiches.get(pdv);
  };
  ops.forEach((o) => {
    const f = fiche(o.pdv);
    if (o.sens === 'debit') { f.envoye += o.montant; f.nbEnvois++; } else { f.recu += o.montant; f.nbRetours++; }
  });

  const used = new Set();
  const chercher = (p, montant) => {
    let best = null;
    ops.forEach((o, idx) => {
      if (used.has(idx) || o.sens !== 'credit' || o.pdv !== p.pdv || o.montant !== montant) return;
      const ecart = p.t !== null && o.t !== null ? Math.abs(o.t - p.t) : 0;
      if (ecart > FENETRE) return;
      if (!best || ecart < best.ecart) best = { idx, o, ecart };
    });
    return best;
  };

  const candidats = smsProps
    .filter((p) => p.pdv && p.montant && estPdv(p.pdv))
    .map((p) => ({ ...p, t: horodatage(p.date, p.heure) }))
    // SMS « retour » d'abord (ils ont priorité sur les transactions), puis dans l'ordre d'arrivée
    .sort((a, b) => (b.retour ? 1 : 0) - (a.retour ? 1 : 0) || (a.t ?? 0) - (b.t ?? 0));
  let smsIgnores = 0;

  for (const p of candidats) {
    let m = chercher(p, p.montant);
    let etat = 'confirme';
    if (!m && p.montant < 1000000) { m = chercher(p, p.montant * 1000); etat = 'milliers'; }
    if (!m) {
      if (!p.retour) { smsIgnores++; continue; }      // demande d'UV ou autre message, pas un retour
      etat = 'introuvable';
    } else {
      used.add(m.idx);
    }
    const f = fiche(p.pdv);
    f.annonce += p.montant;
    f.sms.push({ sms: p, etat, operation: m ? m.o : null, ecartMin: m ? Math.round(m.ecart / 60) : null,
      oublie: etat === 'milliers' ? m.o.montant - p.montant : 0 });
  }
  ops.forEach((o, idx) => { if (o.sens === 'credit' && !used.has(idx)) fiche(o.pdv).retoursSansSms.push(o); });

  const lignes = [...fiches.values()].map((f) => {
    const introuvables = f.sms.filter((s) => s.etat === 'introuvable');
    const milliers = f.sms.filter((s) => s.etat === 'milliers');
    let statut = 'concordant';
    if (introuvables.length) statut = 'annonce_non_recu';
    else if (milliers.length) statut = 'milliers';
    else if (f.envoye > 0 && f.recu === 0) statut = 'sans_retour';
    else if (f.retoursSansSms.length) statut = 'non_annonce';
    return {
      ...f,
      statut,
      solde: f.envoye - f.recu,                                   // UV envoyées non rendues sur la période
      nonRecu: introuvables.reduce((s, x) => s + x.sms.montant, 0),
      oublieMilliers: milliers.reduce((s, x) => s + x.oublie, 0),
      sansSms: f.retoursSansSms.reduce((s, o) => s + o.montant, 0),
    };
  });
  const ordre = Object.keys(AUDIT_STATUTS);
  lignes.sort((a, b) => ordre.indexOf(a.statut) - ordre.indexOf(b.statut) || b.solde - a.solde);

  const somme = (k, statut) => lignes.filter((l) => !statut || l.statut === statut).reduce((s, l) => s + l[k], 0);
  const nb = Object.fromEntries(ordre.map((k) => [k, lignes.filter((l) => l.statut === k).length]));
  return {
    lignes,
    totaux: {
      pdv: lignes.length, nb,
      envoye: somme('envoye'), recu: somme('recu'),
      nonRecu: somme('nonRecu'), oublieMilliers: somme('oublieMilliers'), sansSms: somme('sansSms'),
      envoyeSansRetour: somme('envoye', 'sans_retour'),
      smsRetour: lignes.reduce((s, l) => s + l.sms.length, 0), smsIgnores,
    },
    horsPdv: { ...horsPdv, numeros: [...horsPdv.numeros] },
  };
}

const UV_OP_TYPES = new Set(['achat_uv', 'retour_uv', 'annulation_uv', 'appro_uv', 'envoi_uv']);

function hammingDistance8(a, b) {
  const da = String(a || '').replace(/\D/g, '');
  const db = String(b || '').replace(/\D/g, '');
  if (da.length !== 8 || db.length !== 8) return 99;
  let diff = 0;
  for (let i = 0; i < 8; i++) {
    if (da[i] !== db[i]) diff++;
  }
  return diff;
}

/**
 * Compare les opérations opérateur aux opérations UV validées du journal du jour.
 * Détecte : correspondances exactes, oublis ×1000, erreurs de 1 chiffre sur n° PDV, et cumuls.
 */
export function reconcileOperations(operatorRows, journalOps) {
  const activeJournal = journalOps.filter(
    (op) => !op.deleted_at && (op.statut || 'validee') === 'validee'
  );
  const uvJournal = activeJournal.filter((op) => UV_OP_TYPES.has(op.type_op));
  const cashOnlyJournal = activeJournal.filter((op) => !UV_OP_TYPES.has(op.type_op));

  const usedJournalIds = new Set();
  const usedOperatorIdx = new Set();

  const matched = [];
  const amountMismatches = [];
  const nearPdvMatches = [];

  // Passe 1 : correspondance exacte sur la référence opérateur
  operatorRows.forEach((opRow, idx) => {
    const rOp = normRef(opRow.reference);
    if (!rOp) return;

    const jMatch = uvJournal.find(
      (j) => !usedJournalIds.has(j.id) && normRef(j.reference_op) === rOp
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      if (Number(jMatch.montant) === opRow.montant) {
        matched.push({ operator: opRow, journal: jMatch, matchBy: 'Référence' });
      } else {
        const isThousandsError = Number(jMatch.montant) * 1000 === opRow.montant;
        amountMismatches.push({
          operator: opRow,
          journal: jMatch,
          diff: opRow.montant - Number(jMatch.montant),
          note: isThousandsError ? 'Oubli × 1 000 probable' : 'Écart de montant',
        });
      }
    }
  });

  // Passe 2 : correspondance sur (PDV + Montant)
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    const pOp = normPdv(opRow.pdv);
    if (!pOp) return;

    const jMatch = uvJournal.find(
      (j) =>
        !usedJournalIds.has(j.id) &&
        normPdv(j.pdv_numero) === pOp &&
        Number(j.montant) === opRow.montant
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      matched.push({ operator: opRow, journal: jMatch, matchBy: 'PDV + Montant' });
    }
  });

  // Passe 2b : détecte oubli ×1000 sur même PDV (ex: 1 300 saisi vs 1 300 000 opérateur)
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    const pOp = normPdv(opRow.pdv);
    if (!pOp) return;

    const jMatch = uvJournal.find(
      (j) =>
        !usedJournalIds.has(j.id) &&
        normPdv(j.pdv_numero) === pOp &&
        Number(j.montant) * 1000 === opRow.montant
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      amountMismatches.push({
        operator: opRow,
        journal: jMatch,
        diff: opRow.montant - Number(jMatch.montant),
        note: 'Oubli × 1 000 probable',
      });
    }
  });

  // Passe 3 : erreur probable d'un seul chiffre sur le n° PDV (ex: 78955442 vs 78955443) avec même montant
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    const jMatch = uvJournal.find(
      (j) =>
        !usedJournalIds.has(j.id) &&
        Number(j.montant) === opRow.montant &&
        hammingDistance8(j.pdv_numero, opRow.pdv) === 1
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      nearPdvMatches.push({
        operator: opRow,
        journal: jMatch,
        note: `1 chiffre d'écart : journal ${jMatch.pdv_numero} vs opérateur ${opRow.pdv}`,
      });
    }
  });

  // Passe 4 : cumul de 2 opérations opérateur pour un même PDV (ex: 180 000 + 1 620 000 = 1 800 000)
  for (const j of uvJournal) {
    if (usedJournalIds.has(j.id)) continue;
    const pJ = normPdv(j.pdv_numero);
    if (!pJ) continue;
    const candidates = operatorRows
      .map((r, idx) => ({ r, idx }))
      .filter(({ r, idx }) => !usedOperatorIdx.has(idx) && normPdv(r.pdv) === pJ);

    let foundPair = null;
    for (let a = 0; a < candidates.length && !foundPair; a++) {
      for (let b = a + 1; b < candidates.length; b++) {
        if (candidates[a].r.montant + candidates[b].r.montant === Number(j.montant)) {
          foundPair = [candidates[a], candidates[b]];
          break;
        }
      }
    }
    if (foundPair) {
      usedJournalIds.add(j.id);
      usedOperatorIdx.add(foundPair[0].idx);
      usedOperatorIdx.add(foundPair[1].idx);
      matched.push({
        operator: {
          ...foundPair[0].r,
          montant: Number(j.montant),
          reference: `${foundPair[0].r.reference || '?'} + ${foundPair[1].r.reference || '?'}`,
        },
        journal: j,
        matchBy: `Cumul (${foundPair[0].r.montant} + ${foundPair[1].r.montant})`,
      });
    }
  }

  // Passe 5 : correspondance de secours sur montant exact si aucun PDV côté opérateur
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    if (normPdv(opRow.pdv)) return;
    const jMatch = uvJournal.find(
      (j) => !usedJournalIds.has(j.id) && Number(j.montant) === opRow.montant
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      matched.push({ operator: opRow, journal: jMatch, matchBy: 'Montant' });
    }
  });

  const missingInJournal = operatorRows.filter((_, idx) => !usedOperatorIdx.has(idx));
  const missingInOperator = uvJournal.filter((j) => !usedJournalIds.has(j.id));

  const totalOperator = operatorRows.reduce((s, r) => s + r.montant, 0);
  const totalJournalUv = uvJournal.reduce((s, j) => s + Number(j.montant || 0), 0);

  return {
    matched,
    amountMismatches,
    nearPdvMatches,
    missingInJournal,
    missingInOperator,
    cashOnlyJournal,
    counts: {
      operatorTotal: operatorRows.length,
      journalUvTotal: uvJournal.length,
      matched: matched.length,
      mismatches: amountMismatches.length + nearPdvMatches.length,
      missingInJournal: missingInJournal.length,
      missingInOperator: missingInOperator.length,
    },
    totals: {
      operator: totalOperator,
      journalUv: totalJournalUv,
      ecart: totalOperator - totalJournalUv,
    },
  };
}
