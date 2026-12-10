@extends('layouts.app')
@section('title', 'Demandes')
@section('content')
@use('App\Models\Demande')
@php
    $frDate = \Illuminate\Support\Carbon::parse($f['date'])->locale('fr')->isoFormat('dddd D MMMM YYYY');
    $lien = fn (array $extra) => route('demandes', array_filter(array_merge(['date' => $f['date'], 'commercial' => $f['commercial'] ?: null, 'type' => $f['type'] ?: null, 'q' => $f['q'] ?: null], $extra), fn ($v) => $v !== null && $v !== ''));
    $nomCommercial = $f['commercial'] ? optional($commerciaux->firstWhere('id', $f['commercial']))->nom : null;
@endphp
<style>
    .dm-filtres { display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; margin-bottom:14px; }
    .dm-filtres label { display:flex; flex-direction:column; gap:4px; font-size:13px; font-weight:700; margin:0; }
    .dm-filtres input, .dm-filtres select { width:auto; min-width:150px; }
    .dm-achat { color:var(--danger); }
    .dm-retrait { color:var(--ok); }
    .dm-versement { color:var(--primary); }
    .dm-table td.num, .dm-table th.num { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .dm-table tfoot td { font-weight:700; border-top:2px solid var(--border-strong); }
    .dm-num { font-weight:700; font-variant-numeric:tabular-nums; white-space:nowrap; }
    .dm-ci-ligne { cursor:pointer; }
    .dm-ci-ligne.actif td { background:var(--primary-soft); }
    .dm-actions { display:flex; gap:6px; flex-wrap:wrap; }
    .dm-actions form { margin:0; }
    .dm-rejet { display:flex; gap:4px; }
    .dm-rejet input { width:130px; min-height:32px; padding:2px 8px; font-size:13px; }
    @media (max-width:700px) { .dm-filtres input, .dm-filtres select { min-width:0; width:100%; } .dm-filtres label { flex:1 1 140px; } }
</style>
<section class="tab-panel" data-tab-panel="demandes">
    <div class="section-header">
        <div>
            <h2>Demandes des commerciaux <span class="badge badge-muted" style="margin-left:6px">{{ $totaux['nombre'] }}</span></h2>
            <p class="hint" style="margin:2px 0 0">Achats UV, retraits et versements envoyés depuis l'application mobile SYDRACI · {{ $tdp?->nom ?? 'aucune tête de pont' }} · {{ $frDate }}</p>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-sm" href="{{ $lien([]) }}">Actualiser</a>
            @if (auth()->user()->isAdmin())
                <a class="btn btn-sm" href="{{ route('admin.controle-operateur', ['date' => $estAujourdhui ? null : $f['date']]) }}">Contrôle opérateur</a>
            @endif
            <a class="btn btn-sm" href="{{ route('demandes.export', array_filter(['date' => $f['date'], 'commercial' => $f['commercial'] ?: null, 'type' => $f['type'] ?: null, 'q' => $f['q'] ?: null])) }}">⬇ Excel</a>
        </div>
    </div>

    <form method="get" action="{{ route('demandes') }}" class="dm-filtres no-print">
        <label>Date<input type="date" name="date" value="{{ $f['date'] }}" max="{{ now()->toDateString() }}" onchange="this.form.submit()"></label>
        <label>Commercial (CI)
            <select name="commercial" onchange="this.form.submit()">
                <option value="">Tous</option>
                @foreach ($commerciaux as $c)
                    <option value="{{ $c->id }}" @selected($f['commercial'] === $c->id)>{{ $c->nom }}{{ $c->numero ? ' · ' . fpdv($c->numero) : '' }}</option>
                @endforeach
            </select>
        </label>
        <label>Type
            <select name="type" onchange="this.form.submit()">
                <option value="">Tous</option>
                <option value="achat" @selected($f['type'] === 'achat')>Achat UV</option>
                <option value="retrait" @selected($f['type'] === 'retrait')>Retrait</option>
                <option value="versement" @selected($f['type'] === 'versement')>Versement</option>
            </select>
        </label>
        <label>Numéro<input type="search" name="q" value="{{ $f['q'] }}" inputmode="numeric" placeholder="PDV" style="min-width:120px"></label>
        <button type="submit" class="btn btn-sm btn-primary">Filtrer</button>
        @if ($f['commercial'] || $f['type'] || $f['q'] || !$estAujourdhui)
            <a class="btn btn-sm" href="{{ route('demandes') }}">Aujourd'hui, sans filtre</a>
        @endif
    </form>

    <div class="kpi-grid" style="margin-bottom:14px">
        <article class="kpi-card"><div class="kpi-label">Demandes</div><div class="kpi-value">{{ $totaux['nombre'] }}</div><div class="kpi-meta">{{ $nomCommercial ? $nomCommercial : 'tous les commerciaux' }}</div></article>
        <article class="kpi-card"><div class="kpi-label">Achats UV</div><div class="kpi-value dm-achat">{{ fcfa($totaux['achat']) }}</div><div class="kpi-meta">hors demandes rejetées</div></article>
        <article class="kpi-card"><div class="kpi-label">Retraits</div><div class="kpi-value dm-retrait">{{ fcfa($totaux['retrait']) }}</div><div class="kpi-meta">hors demandes rejetées</div></article>
        <article class="kpi-card"><div class="kpi-label">Versements</div><div class="kpi-value dm-versement">{{ fcfa($totaux['versement']) }}</div><div class="kpi-meta">espèces remises, hors rejetées</div></article>
        <article class="kpi-card"><div class="kpi-label">En attente</div><div class="kpi-value">{{ $totaux['en_attente'] }}</div><div class="kpi-meta">{{ $peutTraiter ? 'à valider ou rejeter' : 'traitées par la tête de pont' }}</div></article>
    </div>

    <h3 style="margin:18px 0 8px">Par commercial</h3>
    <div class="table-wrap">
        <table class="dm-table">
            <thead><tr><th>Commercial</th><th class="num">Demandes</th><th class="num">Achat</th><th class="num">Retrait</th><th class="num">Retrait − achat</th><th class="num">Versement</th><th class="num">En attente</th></tr></thead>
            <tbody>
            @forelse ($parCommercial as $g)
                @php $cid = $g['commercial']?->id; $actif = $f['commercial'] === $cid; @endphp
                <tr class="dm-ci-ligne {{ $actif ? 'actif' : '' }}" onclick="location.href='{{ $lien(['commercial' => $actif ? null : $cid]) }}'">
                    <td><a href="{{ $lien(['commercial' => $actif ? null : $cid]) }}" style="color:inherit;text-decoration:none"><strong>{{ $g['commercial']?->nom }}</strong></a> <span class="cell-sub" style="display:inline">{{ fpdv($g['commercial']?->numero) }}</span></td>
                    <td class="num">{{ $g['nombre'] }}</td>
                    <td class="num dm-achat">{{ $g['achat'] ? fcfa($g['achat']) : '' }}</td>
                    <td class="num dm-retrait">{{ $g['retrait'] ? fcfa($g['retrait']) : '' }}</td>
                    <td class="num">{{ fcfa($g['retrait'] - $g['achat'], true) }}</td>
                    <td class="num dm-versement">{{ $g['versement'] ? fcfa($g['versement']) : '' }}</td>
                    <td class="num">{{ $g['en_attente'] ?: '' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty-cell">Aucune demande pour ces filtres.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($parCommercial->isNotEmpty())<p class="hint no-print" style="margin:6px 0 0">Cliquez sur un commercial pour ne voir que ses demandes ; cliquez à nouveau pour les revoir toutes.</p>@endif

    <h3 style="margin:22px 0 8px">Numéros chargés, retirés et versements{{ $nomCommercial ? ' · ' . $nomCommercial : '' }}</h3>
    <div class="table-wrap">
        <table class="dm-table">
            <thead><tr><th>Heure</th><th>Numéro</th><th>CI demandeur</th><th class="num">Achat</th><th class="num">Retrait</th><th class="num">Versement</th><th>Référence / SMS</th><th>Statut</th>@if ($peutTraiter)<th class="no-print">Action</th>@endif</tr></thead>
            <tbody>
            @forelse ($liste as $d)
                @php
                    $st = Demande::STATUTS[$d->statut] ?? ['label' => $d->statut, 'badge' => 'muted'];
                    $pf = $portefeuilles[$d->pdv_numero] ?? null;
                    $hors = $d->type !== 'versement' && $pf !== $d->commercial_id;
                @endphp
                <tr>
                    <td>{{ $d->heure }}</td>
                    <td>
                        @if ($d->type === 'versement')<span class="dm-num">Versement</span><span class="cell-sub">espèces remises à la tête de pont</span>@else<span class="dm-num">{{ fpdv($d->pdv_numero) }}</span>@endif
                        @if ($d->nom_contact !== '')<span class="cell-sub">{{ $d->nom_contact }}</span>@endif
                        @if ($hors)<span class="cell-sub" style="color:var(--warning)">{{ $pf ? 'PDV d’un autre commercial' : 'Hors annuaire' }}</span>@endif
                    </td>
                    <td>{{ $d->commercial?->nom }} <span class="cell-sub" style="display:inline">{{ fpdv($d->commercial?->numero) }}</span></td>
                    <td class="num dm-achat">{{ $d->type === 'achat' ? fcfa($d->montant) : '' }}</td>
                    <td class="num dm-retrait">{{ $d->type === 'retrait' ? fcfa($d->montant) : '' }}</td>
                    <td class="num dm-versement">{{ $d->type === 'versement' ? fcfa($d->montant) : '' }}</td>
                    <td><code>{{ $d->reference }}</code>
                        <span class="cell-sub" style="{{ $d->sms_statut === 'echec' ? 'color:var(--danger)' : '' }}" title="{{ $d->sms_erreur }}">{{ Demande::SMS_STATUTS[$d->sms_statut] ?? $d->sms_statut }}{{ $d->sms_envoye_le ? ' à ' . $d->sms_envoye_le->format('H:i') : '' }}</span>
                    </td>
                    <td><span class="badge badge-{{ $st['badge'] }}">{{ $st['label'] }}</span>
                        @if ($d->statut !== 'en_attente' && $d->traitePar)<span class="cell-sub">par {{ $d->traitePar->nom }} à {{ $d->traite_le?->format('H:i') }}</span>@endif
                        @if ($d->motif_rejet)<span class="cell-sub">{{ $d->motif_rejet }}</span>@endif
                        @if ($d->controle_statut)
                            @php $ct = \App\Services\ControleOperateurService::STATUTS[$d->controle_statut] ?? null; @endphp
                            @if ($ct)<span class="cell-sub" style="color:var(--{{ $d->controle_statut === 'conforme' ? 'ok' : 'danger' }})">Opérateur : {{ $ct['label'] }}</span>@endif
                        @endif
                    </td>
                    @if ($peutTraiter)
                        <td class="no-print">
                            @if ($d->statut === 'en_attente')
                                <div class="dm-actions">
                                    <form method="post" action="{{ route('demandes.valider', $d) }}">@csrf<button type="submit" class="btn btn-sm btn-primary">Valider</button></form>
                                    <form method="post" action="{{ route('demandes.rejeter', $d) }}" class="dm-rejet">@csrf
                                        <input name="motif" placeholder="Motif (facultatif)" maxlength="200" aria-label="Motif du rejet">
                                        <button type="submit" class="btn btn-sm">Rejeter</button>
                                    </form>
                                </div>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutTraiter ? 9 : 8 }}" class="empty-cell">Aucune demande pour ces filtres. Les demandes arrivent ici dès qu'un commercial les envoie depuis l'application.</td></tr>
            @endforelse
            </tbody>
            @if ($liste->isNotEmpty())
                <tfoot><tr><td colspan="3">Total (hors rejetées)</td><td class="num dm-achat">{{ fcfa($totaux['achat']) }}</td><td class="num dm-retrait">{{ fcfa($totaux['retrait']) }}</td><td class="num dm-versement">{{ fcfa($totaux['versement']) }}</td><td colspan="{{ $peutTraiter ? 3 : 2 }}">Retrait − achat : {{ fcfa($totaux['retrait'] - $totaux['achat'], true) }}</td></tr></tfoot>
            @endif
        </table>
    </div>
</section>
@if ($estAujourdhui)
<script>
    // Page du jour : rechargée toutes les 60 s quand elle est visible et qu'aucun champ n'est en cours de saisie
    setInterval(function () {
        var a = document.activeElement;
        if (document.visibilityState === 'visible' && !(a && (a.tagName === 'INPUT' || a.tagName === 'SELECT'))) { location.reload(); }
    }, 60000);
</script>
@endif
@endsection
