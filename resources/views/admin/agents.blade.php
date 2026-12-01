@extends('layouts.app')
@section('title', 'Écran de saisie')
@section('content')
@use('App\Support\Caisse')
<section class="tab-panel">
    @include('partials.settings-tabs')

    @if (!$tdp)
        <p class="hint">Choisissez d'abord une tête de pont dans la barre du haut.</p>
    @else
        @php $choix = old('saisie_interface', $tdp->saisie_interface ?: 'complete'); @endphp
        <form method="post" action="{{ route('admin.agents.interface') }}" style="margin-bottom:26px;padding-bottom:20px;border-bottom:2px solid var(--border)">
            @csrf @method('PUT')
            <h3 style="margin:0 0 4px">Écran de Saisie</h3>
            <p class="hint" style="margin:0 0 12px">S'applique à toutes les personnes qui saisissent sur <strong>{{ $tdp->label() }}</strong> (vous et vos agents).</p>
            <div class="interface-choix">
                <label class="interface-carte">
                    <input type="radio" name="saisie_interface" value="complete" @checked($choix === 'complete')>
                    <span class="interface-titre">Interface complète <span class="hint" style="font-weight:400">(actuelle)</span></span>
                    <span class="hint" style="margin:0">Tuiles d'opération, explication des effets, montants rapides, heure, référence, commentaire, panneau « SMS du jour ».</span>
                    <span class="interface-apercu" aria-hidden="true">
                        <span class="ia-tuiles"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></span>
                        <span class="ia-champ"></span><span class="ia-champ"></span>
                        <span class="ia-tuiles ia-petites"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                        <span class="ia-bouton orange"></span>
                    </span>
                </label>
                <label class="interface-carte">
                    <input type="radio" name="saisie_interface" value="simple" @checked($choix === 'simple')>
                    <span class="interface-titre">Interface simplifiée</span>
                    <span class="hint" style="margin:0">Trois champs seulement : <strong>Téléphone</strong>, <strong>Type d'opération</strong> (liste déroulante) et <strong>Montant</strong>, puis un bouton vert <strong>Valider</strong>.</span>
                    <span class="interface-apercu" aria-hidden="true">
                        <span class="ia-libelle">Téléphone</span><span class="ia-champ"></span>
                        <span class="ia-libelle">Type d'opération ▾</span><span class="ia-champ"></span>
                        <span class="ia-libelle">Montant</span><span class="ia-champ"></span>
                        <span class="ia-bouton vert"></span>
                    </span>
                </label>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary btn-sm">Enregistrer l'écran de Saisie</button>
            </div>
        </form>

        <h3 style="margin:0 0 4px">Types d'opération autorisés par agent</h3>
        <p class="hint" style="margin:0 0 14px">
            Choisissez, pour chaque agent de <strong>{{ $tdp->label() }}</strong>, les types d'opération qu'il peut saisir.
            Ses saisies arrivent dans votre onglet <strong>Validation</strong> pour validation ; les types décochés
            n'apparaissent pas sur son écran de Saisie et lui sont refusés.
        </p>

        @forelse ($agents as $agent)
            @php $permis = old('agent_id') == $agent->id ? old('tuiles', []) : $agent->tuilesSaisie(); @endphp
            <form method="post" action="{{ route('admin.agents.update', $agent) }}" style="margin-bottom:22px;padding-bottom:18px;border-bottom:1px solid var(--border)">
                @csrf @method('PUT')
                <input type="hidden" name="agent_id" value="{{ $agent->id }}">
                <h3 style="margin:0 0 8px">{{ $agent->nom }} <span class="hint" style="font-weight:400">· {{ $agent->username }}@unless ($agent->actif) · compte désactivé @endunless</span></h3>
                <div style="display:flex;flex-direction:column;gap:8px">
                    @foreach (Caisse::TILES as $cle => $t)
                        <label class="checkbox-row">
                            <input type="checkbox" name="tuiles[]" value="{{ $cle }}" @checked(in_array($cle, $permis, true))>
                            <span>{{ $t['title'] }}@if ($t['subtitle'] !== '') — {{ $t['subtitle'] }}@endif
                                <span class="hint" style="font-weight:400;margin:0"> · {{ $t['description'] }}</span></span>
                        </label>
                    @endforeach
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-primary btn-sm">Enregistrer pour {{ $agent->nom }}</button>
                    <button type="button" class="btn btn-sm" onclick="this.form.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = true; })">Tout cocher</button>
                </div>
            </form>
        @empty
            <p class="hint">Aucun agent de saisie n'est rattaché à cette tête de pont.</p>
        @endforelse
    @endif
</section>
<style>
    .interface-choix { display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:12px; max-width:820px; }
    .interface-carte { display:flex; flex-direction:column; gap:6px; border:2px solid var(--border); border-radius:var(--radius); padding:12px 14px; cursor:pointer; }
    .interface-carte:has(input:checked) { border-color:var(--primary); background:var(--primary-soft); }
    .interface-titre { font-weight:700; font-size:15px; }
    .interface-apercu { display:flex; flex-direction:column; gap:4px; margin-top:6px; padding:8px; border-radius:6px; background:var(--surface); border:1px solid var(--border); }
    .ia-tuiles { display:grid; grid-template-columns:repeat(5, 1fr); gap:3px; }
    .ia-tuiles i { height:12px; border-radius:2px; background:var(--border); }
    .ia-petites i { height:7px; }
    .ia-champ { height:12px; border-radius:3px; border:1px solid var(--border-strong); opacity:.35; }
    .ia-libelle { font-size:11px; color:var(--text-muted); }
    .ia-bouton { height:14px; border-radius:3px; margin-top:2px; }
    .ia-bouton.orange { background:var(--primary); }
    .ia-bouton.vert { background:var(--ok); }
</style>
@endsection
