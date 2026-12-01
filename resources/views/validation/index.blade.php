@extends('layouts.app')
@section('title', 'Validation')
@section('content')
@use('App\Support\Caisse')
<section class="tab-panel" data-tab-panel="validation">
<div id="valLive" data-ticket-url="{{ session('ticket_url') }}">
    <div class="val-header val-header-compact">
        <div class="val-header-right no-print">
            <div class="val-balances-bar">
                <span class="val-bal-chip">Espèces dispo : <strong>{{ $available ? fcfa($available['especes']) : ($todaySession ? 'Journée clôturée' : 'Session fermée') }}</strong></span>
                <span class="val-bal-chip">UV dispo : <strong>{{ $available ? fcfa($available['uv']) : ($todaySession ? 'Journée clôturée' : 'Session fermée') }}</strong></span>
            </div>
            <a class="val-ticket-chip {{ $ticketAuto ? 'on' : '' }}" href="{{ route('admin.ticket') }}" title="Changer dans Paramètres → Ticket de caisse">🖨 Ticket auto : {{ $ticketAuto ? 'activé' : 'désactivé' }}</a>
            <span id="valRefreshStatus" class="val-refresh-status" aria-live="polite"></span>
            <a class="btn btn-sm" data-val-refresh href="{{ route('validation', ['filtre' => $filter]) }}">Actualiser</a>
        </div>
    </div>

    @if (!$session)
        <div class="funds-alert-banner no-print">
            <div>
                @if ($todaySession)
                    <strong>Journée clôturée</strong>
                    <span class="funds-alert-sub">La session du jour est fermée (une seule session par jour). Plus aucune validation possible sur cette journée.</span>
                @else
                    <strong>Session non ouverte</strong>
                    <span class="funds-alert-sub">Ouvrez d'abord une session dans « Sessions » pour pouvoir valider les opérations.</span>
                @endif
            </div>
            @unless ($todaySession)<a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir une session →</a>@endunless
        </div>
    @endif

    <div class="val-toolbar no-print">
        <div class="tabs-row" style="margin:0">
            @foreach (['en_attente' => 'En attente', 'validee' => 'Validées', 'annulee' => 'Annulées', 'all' => 'Toutes'] as $k => $lbl)
                <a data-val-filter class="tab-btn {{ $filter === $k ? 'active' : '' }}" href="{{ route('validation', ['filtre' => $k]) }}">{{ $lbl }}@if ($k !== 'all') ({{ $counts[$k] }})@endif</a>
            @endforeach
        </div>
        <div class="val-pending-total">Total en attente : <strong>{{ fcfa($pendingTotal) }}</strong></div>
    </div>

    <div class="vcards" data-pending-ids="{{ $list->where('statut', 'en_attente')->pluck('id')->implode(',') }}" data-pending-count="{{ $counts['en_attente'] }}">
        @forelse ($list as $i => $op)
            @php
                $meta = Caisse::OP_STATUTS[$op->statut] ?? ['label' => $op->statut, 'badge' => 'muted'];
                $pending = $op->statut === 'en_attente';
                $warn = $warnings[$op->id] ?? null;
                $petit = $pending ? ($petits[$op->id] ?? null) : null;
                $sub = array_filter([
                    $op->createdBy ? 'Saisi par ' . $op->createdBy->nom : null,
                    $op->reference_op ? 'Réf. ' . $op->reference_op : null,
                    $op->commentaire,
                ]);
                $reception = $op->isReceptionAAccepter();
                $transfertNote = null;
                if ($op->isTransfert() && $op->liee) {
                    $autre = $op->liee->teteDePont?->nom ?? 'autre tête de pont';
                    $transfertNote = $op->type_op === 'envoi_uv'
                        ? '⇄ Transfert vers ' . $autre . ' · ' . ['en_attente' => "en attente d'acceptation", 'validee' => 'accepté', 'annulee' => 'refusé / annulé'][$op->liee->statut]
                        : ($reception
                            ? "⇄ Transfert reçu de {$autre} : acceptez seulement après avoir vérifié l'arrivée de l'UV chez l'opérateur. Un refus annule l'envoi."
                            : '⇄ Transfert reçu de ' . $autre);
                }
            @endphp
            <article class="vcard vcard-{{ $op->statut }} {{ ($warn || $petit) ? 'vcard-warn' : '' }} {{ $op->isTransfert() ? 'vcard-transfert' : '' }}" data-op-id="{{ $op->id }}">
                <div class="vcard-main">
                    <div class="vcard-top">
                        <span class="val-order-num">#{{ $i + 1 }}</span>
                        <span class="vcard-time">{{ $op->heure ?: '—' }}</span>
                        <span class="vcard-type">{{ $op->shortLabel() }}</span>
                        <span class="badge badge-{{ Caisse::reglementBadge($op->type_op, $op->reglement) }}">{{ $op->reglementLabel() }}</span>
                    </div>
                    <div class="vcard-target">
                        <span class="val-pdv-number">{{ $op->target() }}</span>
                        @if ($op->pdv?->responsable)<span class="vcard-resp">{{ $op->pdv->responsable }}</span>@endif
                    </div>
                    @if ($sub)<div class="cell-sub">{{ implode(' · ', $sub) }}</div>@endif
                    @if ($op->motif_annulation)<div class="cell-sub">Motif annulation : {{ $op->motif_annulation }}</div>@endif
                    @if ($transfertNote)<div class="vcard-transfert-note">{{ $transfertNote }}</div>@endif
                    @if ($op->motif_modification)<div class="cell-sub">Modifiée après validation : {{ $op->motif_modification }}</div>@endif
                    @if ($petit)<div class="vcard-alert vcard-alert-small">⚠ {{ $petit }}</div>@endif
                    @if ($pending && $warn)<div class="vcard-alert">⚠ {{ $warn }}</div>@endif
                </div>

                <div class="vcard-amount"><span class="val-amount">{{ fcfa($op->montant) }}</span></div>

                <div class="vcard-actions no-print">
                    @if ($pending && $session)
                        <form class="inline-form" data-val-action data-validate method="post" action="{{ route('operations.validate', $op) }}">@csrf
                            <button type="submit" class="btn-val-ok btn-val-big">{{ $reception ? '✓ Accepter' : '✓ Valider' }}</button>
                        </form>
                        <button type="button" class="btn-val-cancel" data-cancel="{{ route('operations.cancel', $op) }}" data-summary="{{ $op->shortLabel() }} · {{ $op->target() }} · {{ fcfa($op->montant) }}{{ $reception ? ' — refus du transfert (l\'envoi sera annulé)' : '' }}">{{ $reception ? 'Refuser' : 'Annuler' }}</button>
                    @else
                        <div class="vcard-status">
                            <span class="badge badge-{{ $meta['badge'] }}">{{ $meta['label'] }}</span>
                            @if ($op->validatedBy)<span class="cell-sub">{{ $op->validatedBy->nom }}@if ($op->validated_at) · {{ $op->validated_at->format('H:i') }}@endif</span>@endif
                        </div>
                        @if ($op->statut === 'validee')
                            <a class="btn btn-sm vcard-ticket" data-ticket href="{{ route('operations.ticket', $op) }}" target="_blank" rel="noopener" title="Imprimer le ticket 80 mm">🖨 Ticket</a>
                            @if ($session)
                                {{-- Une opération validée ne se supprime pas : elle s'annule avec un motif --}}
                                <button type="button" class="btn btn-sm vcard-cancel-validated" data-cancel="{{ route('operations.cancel', $op) }}" data-summary="{{ $op->shortLabel() }} · {{ $op->target() }} · {{ fcfa($op->montant) }} (déjà validée{{ $op->isTransfert() ? ', le transfert lié sera annulé aussi' : '' }})" title="Annuler avec un motif">Annuler…</button>
                            @endif
                        @endif
                    @endif
                </div>
            </article>
        @empty
            <div class="vcards-empty">
                <strong>{{ $filter === 'en_attente' ? 'Rien à valider pour le moment ✓' : 'Aucune opération dans cette catégorie.' }}</strong>
                @if ($filter === 'en_attente')<span class="hint" style="margin:0">Les nouvelles saisies apparaissent ici automatiquement.</span>@endif
            </div>
        @endforelse
    </div>
</div>
</section>

<dialog id="cancelOpModal" class="modal modal-compact">
    <div class="modal-header">
        <h2>Motif d'annulation</h2>
        <button type="button" class="btn btn-sm" data-close>Fermer</button>
    </div>
    <div class="modal-body">
        <div id="cancelOpSummary" class="cancel-op-summary"></div>
        <p class="hint" style="margin-bottom:8px">Choisissez un motif rapide ou saisissez votre propre raison :</p>
        <div class="motif-presets">
            @foreach (['Erreur de numéro PDV', 'Erreur de montant', 'Doublon de saisie', 'Solde UV insuffisant', 'Espèces non reçues', 'Client a annulé', 'Transfert non confirmé opérateur', "Mauvais type d'opération"] as $m)
                <button type="button" class="motif-chip" data-motif="{{ $m }}">{{ $m }}</button>
            @endforeach
        </div>
        <form id="cancelOpForm" data-val-action method="post" style="margin-top:12px">
            @csrf
            <div class="field">
                <label for="cancelMotifInput">Motif d'annulation (obligatoire)</label>
                <input id="cancelMotifInput" name="motif" type="text" placeholder="Ex. Erreur de numéro PDV, doublon…" required minlength="3" autocomplete="off">
            </div>
            <div class="cancel-modal-actions">
                <button type="submit" class="btn-val-cancel-solid">Confirmer l'annulation</button>
                <button type="button" class="btn-clear-main" style="height:46px" data-close>Retour</button>
            </div>
        </form>
    </div>
</dialog>
@endsection

@push('scripts')
<script src="{{ asset('js/ticket-print.js') }}?v=1" defer></script>
<script src="{{ asset('js/validation.js') }}?v=5" defer></script>
@endpush
