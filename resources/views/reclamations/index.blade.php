@extends('layouts.app')
@section('title', 'Réclamations')
@section('content')
@include('partials.settings-tabs', ['compact' => true])
@use('App\Support\Caisse')
@php
    $f = $editing ? [
        'pdv_numero' => $editing->pdv_numero, 'contact_nom' => $editing->contact_nom, 'categorie' => $editing->categorie,
        'montant_declare' => $editing->montant_declare, 'montant_operateur' => $editing->montant_operateur,
        'reference_op' => $editing->reference_op, 'description' => $editing->description, 'operation_id' => $editing->operation_id,
        'statut' => $editing->statut, 'resolution_note' => $editing->resolution_note,
    ] : $prefill + ['statut' => 'ouverte', 'resolution_note' => ''];
    $cat = old('categorie', $f['categorie'] ?: 'retour_non_confirme');
    $pills = ['retour_non_confirme' => 'Retour non confirmé', 'ecart_montant' => 'Écart de montant', 'erreur_numero_pdv' => 'Erreur n° PDV', 'doublon' => 'Doublon', 'transfert_tdp' => 'Transfert TDP', 'autre' => 'Autre'];
    $fmtNum = fn ($v) => $v ? number_format((int) $v, 0, ',', ' ') : '';
    $qs = fn (array $extra) => route('reclamations', array_merge(request()->only(['filtre', 'q']), $extra));
@endphp
<section class="tab-panel" data-tab-panel="reclamations">
    <div class="section-header">
        <div>
            <h2>Réclamations <span class="badge badge-muted" style="margin-left:6px">{{ $activeCount }} ouverte{{ $activeCount > 1 ? 's' : '' }} · {{ fcfa($activeEcart) }}</span></h2>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-sm" href="{{ $qs(['export' => 'csv']) }}">Exporter CSV</a>
        </div>
    </div>

    @if ($canEdit)
        <div class="session-action-card no-print" style="margin-bottom:16px">
            <form method="post" action="{{ $editing ? route('reclamations.update', $editing) : route('reclamations.store') }}" id="reclamationForm">
                @csrf
                @if ($editing) @method('PUT') @endif
                <input type="hidden" name="operation_id" value="{{ $f['operation_id'] }}">
                <input type="hidden" id="recCategorie" name="categorie" value="{{ $cat }}">
                @if ($editing)<p class="hint" style="margin:0 0 8px">Modification du dossier <strong>{{ $editing->numero_dossier }}</strong></p>@endif

                <div class="motif-presets" style="margin-bottom:12px">
                    @foreach ($pills as $k => $lbl)
                        <button type="button" class="motif-chip {{ $cat === $k ? 'active' : '' }}" data-rec-cat="{{ $k }}">{{ $lbl }}</button>
                    @endforeach
                </div>

                <div class="form-grid-3">
                    <div class="field">
                        <label for="recPdv">N° PDV (8 chiffres)</label>
                        <input id="recPdv" name="pdv_numero" type="text" inputmode="numeric" maxlength="11" placeholder="7x xx xx xx" value="{{ old('pdv_numero', $f['pdv_numero'] ? fpdv($f['pdv_numero']) : '') }}">
                    </div>
                    <div class="field">
                        <label for="recMontantDeclare">Montant en litige (F)</label>
                        <input id="recMontantDeclare" name="montant_declare" type="text" inputmode="numeric" placeholder="0" required value="{{ old('montant_declare', $fmtNum($f['montant_declare'])) }}">
                    </div>
                    <div class="field">
                        <label for="recDesc">Explication courte</label>
                        <input id="recDesc" name="description" type="text" placeholder="Ex. Retour absent du relevé opérateur" required value="{{ old('description', $f['description']) }}">
                    </div>
                </div>

                <details class="extra-details" style="margin-top:10px" {{ $editing || $f['montant_operateur'] || $f['reference_op'] || $f['contact_nom'] ? 'open' : '' }}>
                    <summary>Détails facultatifs (contact, montant opérateur, référence, statut)</summary>
                    <div class="extra-body">
                        <div class="form-grid-3">
                            <div class="field">
                                <label for="recContact">Contact / Responsable</label>
                                <input id="recContact" name="contact_nom" type="text" placeholder="Ex. Mamadou, Bakary…" value="{{ old('contact_nom', $f['contact_nom']) }}">
                            </div>
                            <div class="field">
                                <label for="recMontantOp">Montant opérateur (F)</label>
                                <input id="recMontantOp" name="montant_operateur" type="text" inputmode="numeric" placeholder="0" value="{{ old('montant_operateur', $fmtNum($f['montant_operateur'])) }}">
                            </div>
                            <div class="field">
                                <label for="recRefOp">Référence opérateur</label>
                                <input id="recRefOp" name="reference_op" type="text" placeholder="Ex. PP261126.1745.A61672" value="{{ old('reference_op', $f['reference_op']) }}">
                            </div>
                        </div>
                        <div class="form-grid-2" style="margin-top:10px">
                            <div class="field">
                                <label for="recStatut">Statut</label>
                                <select id="recStatut" name="statut">
                                    @foreach (Caisse::REC_STATUTS as $k => $s)<option value="{{ $k }}" @selected(old('statut', $f['statut']) === $k)>{{ $s['label'] }}</option>@endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label for="recResolutionNote">Note de résolution</label>
                                <input id="recResolutionNote" name="resolution_note" type="text" placeholder="Décision / justificatif" value="{{ old('resolution_note', $f['resolution_note']) }}">
                            </div>
                        </div>
                    </div>
                </details>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">{{ $editing ? 'Enregistrer les modifications' : 'Enregistrer la réclamation' }}</button>
                    <a class="btn" href="{{ route('reclamations') }}">Effacer</a>
                    <span id="recEcartLive" class="hint" style="margin:0;font-weight:700"></span>
                </div>
            </form>
        </div>
    @endif

    <form method="get" action="{{ route('reclamations') }}" class="val-toolbar no-print">
        <input type="hidden" name="filtre" value="{{ $filtre }}">
        <div class="tabs-row" style="margin:0">
            @foreach (['actives' => 'Ouvertes', 'resolues' => 'Résolues', 'toutes' => 'Toutes'] as $k => $lbl)
                <a class="tab-btn {{ $filtre === $k ? 'active' : '' }}" href="{{ route('reclamations', ['filtre' => $k, 'q' => request('q')]) }}">{{ $lbl }}</a>
            @endforeach
        </div>
        <input name="q" type="search" value="{{ request('q') }}" placeholder="Filtrer (PDV, motif, réf…)" style="max-width:240px">
    </form>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Date / PDV</th>
                <th>Réclamation</th>
                <th class="num">Montant / Écart</th>
                <th>Statut</th>
                <th class="no-print" style="text-align:right">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($list as $r)
                @php $st = Caisse::REC_STATUTS[$r->statut] ?? ['label' => $r->statut, 'badge' => 'muted']; @endphp
                <tr>
                    <td>
                        <strong>{{ $r->pdv_numero ? fpdv($r->pdv_numero) : '—' }}</strong>
                        <span class="cell-sub">{{ $r->journee->format('Y-m-d') }}@if ($r->contact_nom) · {{ $r->contact_nom }}@endif</span>
                        <span class="cell-sub">{{ $r->numero_dossier }}</span>
                    </td>
                    <td>
                        <strong>{{ Caisse::REC_CATEGORIES[$r->categorie] ?? $r->categorie }}</strong>
                        @if ($r->description)<span class="cell-sub">{{ $r->description }}</span>@endif
                        @if ($r->reference_op)<span class="cell-sub">Réf. <code>{{ $r->reference_op }}</code></span>@endif
                        @if ($r->resolution_note)<span class="cell-sub" style="color:var(--ok)">{{ $r->resolution_note }}</span>@endif
                    </td>
                    <td class="num">
                        <strong style="color:{{ $r->ecart !== 0 ? 'var(--danger)' : 'var(--ok)' }}">{{ fcfa($r->ecart) }}</strong>
                        @if ($r->montant_operateur > 0)<span class="cell-sub">Opé. {{ fcfa($r->montant_operateur) }}</span>@endif
                    </td>
                    <td><span class="badge badge-{{ $st['badge'] }}">{{ $st['label'] }}</span></td>
                    <td class="cell-actions no-print">
                        @if ($canEdit && $r->isActive())
                            <button type="button" class="btn-link" data-resolve="{{ route('reclamations.update', $r) }}" data-title="{{ $r->numero_dossier }}">Résoudre</button>
                        @endif
                        @if ($canEdit)<a class="btn-link" href="{{ route('reclamations', ['edit' => $r->id, 'filtre' => $filtre]) }}">Modifier</a>@endif
                        <a class="btn-link" href="{{ route('reclamations.fiche', $r) }}" target="_blank" rel="noopener">Imprimer</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-cell">Aucune réclamation dans cette vue.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

@if ($canEdit)
<dialog id="resolveModal" class="modal modal-compact">
    <div class="modal-header">
        <h2 id="resolveTitle">Résoudre la réclamation</h2>
        <button type="button" class="btn btn-sm" data-close>Fermer</button>
    </div>
    <div class="modal-body">
        <form method="post" id="resolveForm">
            @csrf @method('PUT')
            <input type="hidden" name="statut" value="resolue">
            <div class="field">
                <label for="resolveNote">Note de résolution (obligatoire)</label>
                <input id="resolveNote" name="resolution_note" type="text" placeholder="Décision / justificatif" required minlength="3">
            </div>
            <div class="cancel-modal-actions">
                <button type="submit" class="btn btn-primary" style="height:46px">Marquer comme résolue</button>
                <button type="button" class="btn-clear-main" style="height:46px" data-close>Retour</button>
            </div>
        </form>
    </div>
</dialog>
@endif
@endsection

@push('scripts')
<script>
(function () {
  var hidden = document.getElementById('recCategorie');
  document.querySelectorAll('[data-rec-cat]').forEach(function (b) {
    b.addEventListener('click', function () {
      hidden.value = b.dataset.recCat;
      document.querySelectorAll('[data-rec-cat]').forEach(function (x) { x.classList.toggle('active', x === b); });
    });
  });

  var digits = function (s) { return String(s || '').replace(/\D/g, ''); };
  var fmt = function (n) { return Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };
  var dec = document.getElementById('recMontantDeclare');
  var opr = document.getElementById('recMontantOp');
  var live = document.getElementById('recEcartLive');
  var pdv = document.getElementById('recPdv');
  var spaced = function (el) { var d = digits(el.value); el.value = d === '' ? '' : parseInt(d, 10).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };
  var upd = function () {
    if (!dec) return;
    [dec, opr].forEach(spaced);
    var a = parseInt(digits(dec.value) || '0', 10), b = parseInt(digits(opr.value) || '0', 10);
    live.textContent = (a || b) ? 'Écart : ' + (a - b < 0 ? '−' : a - b > 0 ? '+' : '') + fmt(a - b) + ' F' : '';
  };
  if (dec) { [dec, opr].forEach(function (el) { el.addEventListener('input', upd); }); upd(); }
  if (pdv) pdv.addEventListener('input', function () { pdv.value = digits(pdv.value).slice(0, 8).replace(/(\d{2})(?=\d)/g, '$1 '); });

  var dlg = document.getElementById('resolveModal');
  if (dlg) {
    document.querySelectorAll('[data-resolve]').forEach(function (b) {
      b.addEventListener('click', function () {
        document.getElementById('resolveForm').action = b.dataset.resolve;
        document.getElementById('resolveTitle').textContent = 'Résoudre ' + b.dataset.title;
        document.getElementById('resolveNote').value = '';
        dlg.showModal();
      });
    });
    dlg.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
  }
})();
</script>
@endpush
