@extends('layouts.app')
@section('title', 'Rapprochement opérateur')
@section('content')
@include('partials.settings-tabs', ['compact' => true])
<section class="tab-panel" data-tab-panel="reconcile">
    <div class="section-header">
        <h2>Rapprochement avec l'opérateur</h2>
    </div>
    <p class="hint">Relevé Orange Money (« Relevé de vos opérations », .xls / .csv) ou extraction « Ops du jour » (.xlsx) · {{ $tdp?->label() }} · journée du <strong>{{ $journee }}</strong>
        · comparé au journal validé <strong>et aux SMS reçus</strong> ce jour-là</p>

    <div id="reconcileDropzone" class="dropzone">
        <input id="operatorFileInput" type="file" accept=".xls,.xlsx,.csv,.tsv,.txt">
        <p style="margin:0 0 10px;font-weight:600">Chargez le relevé de l'opérateur. Il reste sur cet appareil : seul le résultat s'affiche ici.</p>
        <button id="pickOperatorFileBtn" type="button" class="btn btn-primary btn-sm">Choisir le relevé opérateur (.xls / .xlsx / .csv)</button>
    </div>

    <div id="reconcileWorkspace" class="hidden" style="margin-top:16px">
        <div class="inline-controls">
            <div class="field" style="min-width:220px"><label for="sheetSelect">Onglet du classeur</label><select id="sheetSelect"></select></div>
            {{-- Choix des colonnes : replié quand la détection est complète, ouvert s'il manque une colonne --}}
            <details id="colControls" class="col-controls">
                <summary id="colResume">Colonnes du fichier</summary>
                <div class="inline-controls" style="margin-top:6px">
                    <div class="field"><label for="colRefSelect">Col. Référence</label><select id="colRefSelect"></select></div>
                    <div class="field"><label for="colPdvSelect">Col. PDV</label><select id="colPdvSelect"></select></div>
                    <div class="field"><label for="colMontantSelect">Col. Montant</label><select id="colMontantSelect"></select></div>
                </div>
            </details>
            <button id="clearReconcileBtn" type="button" class="btn btn-sm">Fermer le fichier</button>
        </div>

        <div id="releveInfo" class="hidden" style="margin:10px 0;padding:10px 12px;border:1px solid var(--border);border-radius:var(--radius-sm)"></div>

        <div id="reconcileSummary" class="reconcile-summary"></div>

        <div id="reconcileTabs" class="tabs-row">
            <button type="button" class="tab-btn active" data-rec-tab="missing_journal">Manquantes dans le journal</button>
            <button type="button" class="tab-btn" data-rec-tab="mismatches">Écarts / anomalies</button>
            <button type="button" class="tab-btn" data-rec-tab="missing_operator">Absentes chez l'opérateur</button>
            <button type="button" class="tab-btn" data-rec-tab="matched">Rapprochées</button>
            <button type="button" class="tab-btn" data-rec-tab="sms">SMS ↔ relevé</button>
            <button type="button" class="tab-btn" data-rec-tab="recus_sans_sms">Réceptions sans SMS</button>
            <button type="button" class="tab-btn tab-audit" data-rec-tab="audit">Audit retours PDV</button>
        </div>

        {{-- Audit des retours par PDV : chiffres clés, filtres et export (rempli par rapprochement.js) --}}
        <div id="auditBox" class="hidden" style="margin-bottom:10px"></div>

        <div class="table-wrap">
            <table>
                <thead id="reconcileHead"></thead>
                <tbody id="reconcileBody"></tbody>
            </table>
        </div>
    </div>
</section>
<style>
    .col-controls { align-self:center; }
    .col-controls > summary { cursor:pointer; font-size:14px; color:var(--text-muted); }
    .col-controls[open] > summary { color:var(--text); font-weight:600; }
    .tab-audit { font-weight:700; }
    .audit-carte { text-align:left; font:inherit; cursor:pointer; border:1px solid var(--border); background:var(--surface); }
    .audit-carte.actif { outline:2px solid var(--primary); }
    .audit-detail { margin:6px 0 0; padding-left:16px; font-size:13px; }
    .audit-detail li { margin-bottom:4px; }
</style>
@endsection

@push('scripts')
<script>
window.RAPPRO = {
  opsUrl: @json(route('rapprochement.operations', ['journee' => $journee])),
  saisieUrl: @json(route('saisie')),
  reclamationUrl: @json(route('reclamations')),
  pdvLookupUrl: @json(route('pdvs.lookup')),
  smsUrl: @json(route('rapprochement.sms')),
  journee: @json($journee),
};
</script>
<script src="{{ asset('js/sms-analyse.js') }}?v=1"></script>
<script type="module" src="{{ asset('js/rapprochement.js') }}?v=33"></script>
@endpush
