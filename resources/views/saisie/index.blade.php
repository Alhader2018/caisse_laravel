@extends('layouts.app')
@section('title', 'Saisie')
@section('content')
@use('App\Support\Caisse')
@php
    $user = auth()->user();
    $tiles = Caisse::TILES;
    $tuilesAffichees = array_intersect_key($tiles, array_flip($tuiles));
    $sel = $prefill['tile'];
    $selTile = $tiles[$sel] ?? $tiles['achat_uv:especes'];
    // Session de la veille non clôturée : nouvelle saisie impossible (la modification d'une opération reste permise)
    $locked = !$session || ($stale && !$editing);
    $quickLabels = [100000 => '100 000', 200000 => '200 000', 250000 => '250 000', 300000 => '300 000', 500000 => '500 000', 700000 => '700 000',
        1000000 => '1 M', 1500000 => '1,5 M', 2000000 => '2 M', 3000000 => '3 M', 5000000 => '5 M', 10000000 => '10 M'];
@endphp

@php
    // Panneau « SMS du jour » à côté du formulaire (pas en modification, ni dans la fenêtre de la page SMS)
    $panneauSms = !$editing && !request()->boolean('embed') && in_array('sms', Caisse::tabsForRole($user->role), true);
@endphp
@if ($interfaceSimple)
    @include('saisie.simple')
@else
<section class="tab-panel" data-tab-panel="saisie">
    @if ($panneauSms)<div class="saisie-et-sms">@endif
    <div class="saisie-container no-print">

        @if (!$session)
            <div class="funds-alert-banner">
                <div>
                    @if ($todaySession ?? false)
                        <strong>Journée clôturée</strong>
                        <span class="funds-alert-sub">La session du jour est fermée (une seule session par jour). Aucune saisie possible jusqu'au lendemain.</span>
                    @elseif ($user->isAgent())
                        <strong>Aucun solde sur votre tête de pont</strong>
                        <span class="funds-alert-sub">Votre tête de pont n'a pas encore ouvert la session du jour. Saisie bloquée jusqu'à l'ouverture.</span>
                    @else
                        <strong>Aucune session ouverte</strong>
                        <span class="funds-alert-sub">Ouvrez la session du jour avec les soldes d'ouverture espèces et UV avant de saisir une opération.</span>
                    @endif
                </div>
                @if ($user->isAgent())
                    <a class="btn btn-sm btn-primary" href="{{ route('saisie') }}">Actualiser</a>
                @elseif (!($todaySession ?? false))
                    <a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir une session →</a>
                @endif
            </div>
        @endif

        @if ($editing)
            <div class="editing-banner">
                <span>Modification d'une opération existante ({{ $editing->shortLabel() }} · {{ fcfa($editing->montant) }})</span>
                <a class="btn btn-sm" href="{{ route('saisie') }}">Annuler</a>
            </div>
        @endif

        <form id="opForm" method="post" action="{{ $editing ? route('operations.update', $editing) : route('operations.store') }}" autocomplete="off">
            @csrf
            @if ($editing) @method('PUT') @endif
            <input type="hidden" name="tile" id="tileInput" value="{{ $sel }}">
            @unless ($editing)<input type="hidden" name="cle_envoi" value="{{ \Illuminate\Support\Str::uuid() }}">@endunless
            {{-- Saisie ouverte dans la fenêtre « Saisir » de la page SMS reçus : on y revient après l'enregistrement --}}
            @if (request()->boolean('embed'))<input type="hidden" name="embed" value="1">@endif
            {{-- Montant entre 100 et 25 000 F confirmé explicitement (garde-fou « montant en milliers ») --}}
            <input type="hidden" name="montant_confirme" id="montantConfirme" value="">
            {{-- Numéro de PDV absent de l'annuaire confirmé explicitement (évite les faux PDV) --}}
            <input type="hidden" name="pdv_nouveau_confirme" id="pdvNouveauConfirme" value="">

            @if ($editing && $editing->statut === 'validee')
                <div class="edit-motif-box">
                    <label for="motifModification"><strong>Motif de la modification (obligatoire)</strong> — cette opération est déjà validée et son ticket a pu être remis.</label>
                    <input id="motifModification" name="motif_modification" type="text" maxlength="1000" required minlength="3"
                           placeholder="Ex. erreur de montant constatée avec le PDV" value="{{ old('motif_modification') }}">
                </div>
            @endif

            <fieldset style="border:0;padding:0;margin:0;min-width:0" @disabled($locked)>
                @foreach ([1, 2] as $row)
                    @continue(!collect($tuilesAffichees)->contains('row', $row))
                    <div class="op-tiles-row">
                        @foreach ($tuilesAffichees as $key => $t)
                            @continue($t['row'] !== $row)
                            <button type="button" class="op-tile op-tile-row{{ $row }} {{ $key === $sel ? 'active' : '' }}" data-tile-key="{{ $key }}" data-accent="{{ $t['accent'] }}">
                                <span class="op-tile-title">{{ $t['title'] }}</span>
                                @if ($t['subtitle'] !== '')<span class="op-tile-sub">{{ $t['subtitle'] }}</span>@endif
                            </button>
                        @endforeach
                    </div>
                @endforeach

                <div class="op-explain-bar" aria-live="polite">
                    <span id="opExplainText" class="op-explain-text">{{ $selTile['description'] }}</span>
                    <span id="opExplainImpacts" class="op-explain-impacts">
                        @foreach ($selTile['impacts'] as [$lbl, $tone])<span class="impact-chip impact-{{ $tone }}">{{ $lbl }}</span>@endforeach
                    </span>
                </div>

                <div class="big-inputs-grid">
                    <div class="big-field {{ $selTile['needs_pdv'] ? '' : 'hidden' }}" id="pdvFieldWrap">
                        <label for="pdvInput">Numéro du PDV</label>
                        <input id="pdvInput" class="big-input" name="pdv_numero" type="text" inputmode="numeric" maxlength="11" placeholder="7x xx xx xx"
                               value="{{ old('pdv_numero', $prefill['pdv_numero'] ? fpdv($prefill['pdv_numero']) : '') }}">
                        <div id="pdvLookupHint" class="field-helper"></div>
                        <div id="pdvGuardBar" class="inline-guard hidden"></div>
                        <div id="pdvDebtAlert" class="inline-guard hidden"></div>
                    </div>

                    <div class="big-field {{ $selTile['needs_pdv'] ? 'hidden' : '' }}" id="compteFieldWrap">
                        <label id="compteLabel" for="compteInput">{{ $selTile['compte_label'] ?? 'Compte / origine' }}</label>
                        <select id="compteTdpSelect" name="mirror_tdp_id" class="big-input big-select {{ in_array($selTile['type_op'], ['envoi_uv', 'appro_uv'], true) ? '' : 'hidden' }}" aria-label="Tête de pont ou compte">
                            <option value="">Autre compte (opérateur, banque…)</option>
                            @foreach ($otherTdps as $o)<option value="{{ $o->id }}" data-label="{{ $o->label() }}">{{ $o->label() }}</option>@endforeach
                        </select>
                        <input id="compteInput" class="big-input" name="compte_libelle" type="text" placeholder="{{ $selTile['compte_placeholder'] ?? 'Opérateur / Banque' }}"
                               value="{{ old('compte_libelle', $prefill['compte_libelle']) }}">
                        @if (!$user->isAgent() && !$editing)
                            <div id="autoReceiveTdpWrap" class="transfert-note hidden">
                                <strong>Transfert vers <span data-dest></span></strong>
                                <span>La réception sera créée chez elle <strong>en attente</strong> : elle devra l'accepter. Si elle refuse, votre envoi est annulé automatiquement.</span>
                            </div>
                        @endif
                        <div id="compteHelper" class="field-helper muted">Opération hors PDV</div>
                    </div>

                    <div class="big-field">
                        <label for="montantInput">Montant (F)</label>
                        <input id="montantInput" class="big-input big-input-amount" name="montant" type="text" inputmode="numeric" placeholder="0" autocomplete="off" required
                               value="{{ old('montant', $prefill['montant'] ? number_format($prefill['montant'], 0, ',', ' ') : '') }}">
                        <div id="montantPreview" class="field-helper muted"></div>
                        <div id="thousandsGuard" class="inline-guard hidden"></div>
                    </div>
                </div>

                {{-- Chaque bouton AJOUTE son montant à celui déjà saisi (ex. +1 M puis +500 000 = 1 500 000) --}}
                <div class="quick-amounts">
                    @foreach (Caisse::QUICK_AMOUNTS as $a)
                        <button type="button" class="quick-amt-btn" data-quick-amt="{{ $a }}" title="Ajouter {{ number_format($a, 0, ',', ' ') }} F au montant">+{{ $quickLabels[$a] ?? number_format($a, 0, ',', ' ') }}</button>
                    @endforeach
                </div>
                <div class="quick-amounts-foot">
                    <span class="hint" style="margin:0">Les boutons s'additionnent : +1 M puis +500 000 = 1 500 000 F.</span>
                    <button type="button" id="montantResetBtn" class="btn-link">Montant à 0</button>
                </div>

                <div class="saisie-actions">
                    <button id="opSubmitBtn" type="submit" class="btn-save-main">{{ $editing ? 'Mettre à jour' : 'Enregistrer' }}</button>
                    <button id="opClearBtn" type="button" class="btn-clear-main">Effacer</button>
                </div>

                <details class="extra-details" {{ ($prefill['heure'] || $prefill['reference_op'] || $prefill['commentaire']) ? 'open' : '' }}>
                    <summary>Heure, référence opérateur, commentaire</summary>
                    <div class="extra-body">
                        <div class="form-grid-3">
                            <div class="field">
                                <label for="heureInput">Heure (vide = maintenant)</label>
                                <input id="heureInput" name="heure" type="time" value="{{ old('heure', $prefill['heure']) }}">
                            </div>
                            <div class="field">
                                <label for="refInput">Référence opérateur</label>
                                <input id="refInput" name="reference_op" type="text" maxlength="120" placeholder="Ex. PP261128.1432.A1234" value="{{ old('reference_op', $prefill['reference_op']) }}">
                            </div>
                            <div class="field">
                                <label for="commentaireInput">Commentaire</label>
                                <input id="commentaireInput" name="commentaire" type="text" maxlength="1000" placeholder="Note libre (facultatif)" value="{{ old('commentaire', $prefill['commentaire']) }}">
                            </div>
                        </div>
                    </div>
                </details>
            </fieldset>
        </form>
    </div>
    @if ($panneauSms)
        <aside id="smsPanneau" class="sms-panneau no-print" aria-label="SMS reçus aujourd'hui">
            <div class="sms-panneau-tete">
                <strong>SMS du jour <span id="smsPanneauNb" class="nav-count-badge" hidden></span></strong>
                <a class="btn-link" href="{{ route('sms') }}">Tous les SMS</a>
            </div>
            <label class="sms-panneau-filtre"><input type="checkbox" id="smsPanneauMasquer"> Masquer les SMS déjà saisis</label>
            <p class="hint" style="margin:4px 0 8px">Cliquez sur une proposition (→) pour remplir le formulaire, vérifiez, puis enregistrez.</p>
            <div id="smsPanneauListe" class="sms-panneau-liste"><div class="smsp-vide">Chargement…</div></div>
        </aside>
    </div>
    @endif
</section>

<style>
    .saisie-et-sms { display:grid; grid-template-columns:minmax(0, 860px) minmax(300px, 1fr); gap:16px; align-items:start; }
    @media (max-width: 1150px) { .saisie-et-sms { grid-template-columns:1fr; } }
    .sms-panneau { position:sticky; top:8px; max-height:calc(100vh - 16px); display:flex; flex-direction:column; border:1px solid var(--border); border-radius:var(--radius); background:var(--surface); padding:10px 12px; }
    @media (max-width: 1150px) { .sms-panneau { position:static; max-height:none; } }
    .sms-panneau-tete { display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:16px; }
    .sms-panneau-filtre { font-size:13px; display:flex; gap:6px; align-items:center; margin-top:6px; }
    .sms-panneau-liste { overflow:auto; display:flex; flex-direction:column; gap:8px; }
    .smsp-item { border:1px solid var(--border); border-radius:var(--radius-sm); padding:8px 10px; }
    .smsp-item.recent { border-left:4px solid #cd3c14; }
    .smsp-item.saisi { opacity:.6; }
    .smsp-tete { font-size:13px; color:var(--text-muted); display:flex; gap:6px; align-items:center; flex-wrap:wrap; }
    .smsp-tete strong { color:var(--text); font-size:15px; }
    .smsp-ok { background:var(--ok-soft); color:var(--ok); border-radius:999px; padding:1px 8px; font-size:12px; font-weight:700; }
    .smsp-texte { font-size:14px; white-space:pre-wrap; word-break:break-word; margin:4px 0; }
    .smsp-props { display:flex; flex-direction:column; gap:4px; }
    .smsp-prop { text-align:left; border:1px solid var(--primary); background:var(--primary-soft); color:var(--text); border-radius:6px; padding:6px 8px; font-size:14px; font-weight:600; cursor:pointer; }
    .smsp-prop:hover { background:var(--primary); color:#fff; }
    .smsp-prop.attention { border-color:var(--warning); background:var(--warning-soft); }
    .smsp-prop.actif { outline:3px solid var(--primary); }
    .smsp-prop.fait { border-color:var(--ok); background:var(--ok-soft); color:var(--ok); }
    .smsp-vide { color:var(--text-muted); font-size:14px; padding:12px 0; text-align:center; }
    .rempli-sms { animation:rempliSms 1.2s ease-out; }
    @keyframes rempliSms { 0% { box-shadow:0 0 0 4px var(--primary); } 100% { box-shadow:0 0 0 0 transparent; } }
</style>
@endif
@endsection

@unless ($interfaceSimple)
@push('scripts')
<script>window.SAISIE = @json($clientData);</script>
<script src="{{ asset('js/saisie.js') }}?v=36" defer></script>
@if ($panneauSms)
    <script src="{{ asset('js/sms-analyse.js') }}?v=1" defer></script>
    <script src="{{ asset('js/sms-panneau.js') }}?v=1" defer data-url="{{ route('sms.jour') }}" data-user="{{ $user->id }}"></script>
@endif
@endpush
@endunless
