@extends('layouts.app')
@section('title', 'Contrôle opérateur')
@section('content')
@use('App\Models\Demande')
@use('App\Services\ControleOperateurService')
@php
    $frDate = \Illuminate\Support\Carbon::parse($journee)->locale('fr')->isoFormat('dddd D MMMM YYYY');
    $sansDemande = session('controle_sans_demande', []);
    $achats = $liste->where('type', 'achat')->where('statut', '!=', 'rejetee')->count();
    $retraits = $liste->where('type', 'retrait')->where('statut', '!=', 'rejetee')->count();
@endphp
<style>
    .co-import { display:flex; gap:16px; align-items:center; flex-wrap:wrap; padding:16px 18px; border:1px solid var(--border); border-radius:var(--radius); background:var(--surface); margin-bottom:16px; }
    .co-import > div { flex:1 1 320px; }
    .co-import input[type=file] { display:none; }
    .co-kpis { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:12px; margin-bottom:16px; }
    .co-table td.num, .co-table th.num { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .co-achat { color:#B35300; font-weight:700; }
    .co-retour { color:#0156A7; font-weight:700; }
    .co-table tfoot td, .co-table tfoot th { font-weight:700; border-top:2px solid var(--primary); background:var(--bg, #F3F6FB); }
    @media (max-width:700px) { .co-kpis { grid-template-columns:repeat(2, minmax(0, 1fr)); } }
</style>
<section class="tab-panel">
    <div class="section-header">
        <div>
            <h2>Contrôle opérateur des demandes</h2>
            <p class="hint" style="margin:2px 0 0">{{ $tdp?->nom ?? 'Aucune tête de pont sélectionnée' }} · {{ $frDate }} · réservé à l'administrateur</p>
        </div>
        <form method="get" action="{{ route('admin.controle-operateur') }}" class="no-print" style="display:flex;gap:8px;align-items:flex-end">
            <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:700;margin:0">Journée contrôlée
                <input type="date" name="date" value="{{ $journee }}" max="{{ now()->toDateString() }}" onchange="this.form.submit()">
            </label>
            <a class="btn btn-sm" href="{{ route('demandes', ['date' => $journee]) }}">Voir les demandes</a>
        </form>
    </div>

    @if ($tdp)
    <div class="co-import no-print" id="coImport">
        <div>
            <strong>Importer le relevé Excel de l'opérateur du {{ \Illuminate\Support\Carbon::parse($journee)->format('d/m/Y') }}</strong>
            <p class="hint" style="margin:4px 0 0">Relevé Orange Money (.xls / .xlsx / .csv). Le fichier est lu sur cet ordinateur ; seules les transactions sont comparées aux demandes
                (même PDV, même sens, même montant). Un écart ou une demande absente du relevé ouvre une réclamation au nom du commercial. Vous pouvez réimporter : les résultats sont remplacés.</p>
            <p id="coEtat" class="hint" style="margin:6px 0 0;font-weight:700" role="status"></p>
        </div>
        <input type="file" id="coFichier" accept=".xls,.xlsx,.csv,.tsv,.txt">
        <button type="button" class="btn btn-primary" id="coChoisir">Importer le fichier opérateur</button>
    </div>
    @endif

    <div class="co-kpis">
        <article class="kpi-card"><div class="kpi-label">Demandes contrôlées</div><div class="kpi-value">{{ $compte->sum() }} / {{ $achats + $retraits }}</div><div class="kpi-meta">{{ $controle ? 'import du ' . $controle->controle_le->format('d/m H:i') : 'aucun import' }}</div></article>
        <article class="kpi-card"><div class="kpi-label">Conformes</div><div class="kpi-value" style="color:var(--ok)">{{ $compte['conforme'] }}</div><div class="kpi-meta">même montant au relevé</div></article>
        <article class="kpi-card"><div class="kpi-label">Écarts de montant</div><div class="kpi-value" style="color:var(--danger)">{{ $compte['ecart'] }}</div><div class="kpi-meta">réclamation ouverte si validée</div></article>
        <article class="kpi-card"><div class="kpi-label">Absentes du relevé</div><div class="kpi-value" style="color:var(--danger)">{{ $compte['absente'] }}</div><div class="kpi-meta">aucune transaction trouvée</div></article>
    </div>

    <div class="table-wrap">
        <table class="co-table">
            <thead><tr><th>Heure</th><th>Réf.</th><th>Commercial</th><th>PDV</th><th class="num">Achat UV</th><th class="num">Retour</th><th class="num">Relevé opérateur</th><th>Contrôle</th></tr></thead>
            <tbody>
            @forelse ($liste as $d)
                @php $c = ControleOperateurService::STATUTS[$d->controle_statut] ?? null; @endphp
                <tr @if ($d->statut === 'rejetee') style="opacity:.55" @endif>
                    <td>{{ $d->heure }}</td>
                    <td><code>{{ $d->reference }}</code></td>
                    <td><strong>{{ $d->commercial?->nom }}</strong> <span class="cell-sub" style="display:inline">{{ fpdv($d->commercial?->numero) }}</span></td>
                    <td>{{ fpdv($d->pdv_numero) }}@if ($d->nom_contact !== '')<span class="cell-sub">{{ $d->nom_contact }}</span>@endif</td>
                    <td class="num co-achat">{{ $d->type === 'achat' ? fcfa($d->montant) : '' }}</td>
                    <td class="num co-retour">{{ $d->type === 'retrait' ? fcfa($d->montant) : '' }}</td>
                    <td class="num">{{ $d->montant_operateur !== null ? fcfa($d->montant_operateur) : '' }}@if ($d->heure_operateur)<span class="cell-sub">à {{ $d->heure_operateur }}</span>@endif</td>
                    <td>
                        @if ($d->statut === 'rejetee')<span class="badge badge-muted">Rejetée (non contrôlée)</span>
                        @elseif ($c)<span class="badge badge-{{ $c['badge'] }}">{{ $c['label'] }}</span>
                            @if ($d->controle_statut === 'ecart')<span class="cell-sub">{{ fcfa($d->montant - $d->montant_operateur, true) }}</span>@endif
                        @else<span class="badge badge-muted">Pas encore contrôlée</span>@endif
                        @if ($d->statut === 'en_attente')<span class="cell-sub">demande non validée</span>@endif
                        @if ($d->reclamation)<span class="cell-sub"><a href="{{ route('reclamations') }}">{{ $d->reclamation->numero_dossier }}</a> · {{ \App\Support\Caisse::REC_STATUTS[$d->reclamation->statut]['label'] ?? $d->reclamation->statut }}</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-cell">Aucune demande des commerciaux ce jour-là.</td></tr>
            @endforelse
            </tbody>
            @if ($liste->isNotEmpty())
                <tfoot>
                    <tr><th scope="row">Bilan</th><td>{{ $achats + $retraits }} demandes</td><td>{{ $achats }} achats · {{ $retraits }} retours</td><td></td>
                        <td class="num co-achat">{{ fcfa($totaux['achat']) }}</td><td class="num co-retour">{{ fcfa($totaux['retrait']) }}</td>
                        <td class="num">{{ $controle ? fcfa($totaux['achat_op'] + $totaux['retrait_op']) : '' }}</td><td>hors rejetées</td></tr>
                </tfoot>
            @endif
        </table>
    </div>

    @if (!empty($sansDemande))
        <h3 style="margin:22px 0 8px">Transactions du relevé sur des PDV des commerciaux, sans demande ({{ count($sansDemande) }})</h3>
        <p class="hint" style="margin:0 0 8px">Opérations faites sans passer par l'application, ou numéro mal saisi par le commercial : à vérifier.</p>
        <div class="table-wrap">
            <table class="co-table">
                <thead><tr><th>Heure</th><th>Référence opérateur</th><th>Commercial du PDV</th><th>PDV</th><th class="num">Achat UV</th><th class="num">Retour</th></tr></thead>
                <tbody>
                @foreach ($sansDemande as $l)
                    <tr><td>{{ $l['heure'] }}</td><td><code>{{ $l['reference'] }}</code></td><td>{{ $l['commercial'] }}</td><td>{{ fpdv($l['pdv']) }}</td>
                        <td class="num co-achat">{{ $l['type'] === 'achat' ? fcfa($l['montant']) : '' }}</td><td class="num co-retour">{{ $l['type'] === 'retrait' ? fcfa($l['montant']) : '' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection

@push('scripts')
<script>
window.CONTROLE = {
  url: @json(route('admin.controle-operateur.importer')),
  journee: @json($journee),
};
</script>
<script type="module" src="{{ asset('js/controle-operateur.js') }}?v=1"></script>
@endpush
