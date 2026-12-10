@extends('layouts.app')
@section('title', 'Journal')
@section('content')
@include('partials.settings-tabs', ['compact' => true])
@php
    $user = auth()->user();
    $qs = fn (array $extra) => route('journal', array_merge(request()->except('page'), $extra));
    $multi = $from !== $to;
    $fr = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
@endphp
<section class="tab-panel" data-tab-panel="journal">
    <div class="section-header">
        <div>
            <h2>{{ $multi ? 'Journal de la période' : 'Journal du jour' }} <span class="badge badge-muted" style="margin-left:6px">{{ $rows->count() }}</span></h2>
            <p class="hint" style="margin:2px 0 0">Suivi de l'état de chaque opération (en attente, validée ou annulée) · {{ $multi ? 'du ' . $fr($from) . ' au ' . $fr($to) : 'journée du ' . $fr($from) }}</p>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <a class="btn btn-sm" href="{{ $qs([]) }}">Actualiser</a>
            <a class="btn btn-sm" href="{{ $qs(['export' => 'csv']) }}">Exporter CSV</a>
        </div>
    </div>

    @if ($sessionReportee)
        <div class="funds-alert-banner no-print" style="margin-bottom:12px">
            <div>
                <strong>Session du {{ \Illuminate\Support\Carbon::parse($from)->format('d/m') }} toujours ouverte</strong>
                <span class="funds-alert-sub">Aucune session n'est encore ouverte aujourd'hui : le journal présenté est celui de la session en cours (opérations datées du {{ $fr($from) }}).@if ($user->canManage()) Pensez à la clôturer.@endif</span>
            </div>
            @if ($user->canManage())<a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Sessions →</a>@endif
        </div>
    @endif

    <form method="get" action="{{ route('journal') }}" class="no-print">
        <input type="hidden" name="statut" value="{{ $statut }}">
        <div class="val-toolbar">
            <div class="tabs-row" style="margin:0">
                @foreach (['all' => 'Toutes', 'en_attente' => 'En attente', 'validee' => 'Validées', 'annulee' => 'Annulées'] as $k => $lbl)
                    <a class="tab-btn {{ $statut === $k ? 'active' : '' }}" href="{{ $qs(['statut' => $k]) }}">{{ $lbl }} ({{ $counts[$k] }})</a>
                @endforeach
            </div>
            <input name="q" type="search" value="{{ $q }}" placeholder="Filtrer PDV, montant, motif…" style="max-width:250px">
        </div>

        <div class="journal-datetime-bar">
            @unless ($user->isAgent())
                <label>Du <input name="from" type="date" value="{{ $from }}"></label>
                <label>au <input name="to" type="date" value="{{ $to }}"></label>
            @endunless
            <label>De <input name="h_from" type="time" value="{{ $hFrom }}"></label>
            <label>à <input name="h_to" type="time" value="{{ $hTo }}"></label>
            <button type="submit" class="btn btn-sm btn-primary">Filtrer</button>
            <a class="btn btn-sm" href="{{ route('journal') }}">Réinitialiser</a>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Heure</th>
                <th>État / Session</th>
                <th>Opération</th>
                <th>PDV / compte</th>
                <th class="num">Montant</th>
                <th>Règlement</th>
                <th>Réf.</th>
                <th class="no-print" style="text-align:right">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($rows as $op)
                @php
                    $locked = !$op->session?->isOpen();
                    $mine = (int) $op->created_by === $user->id;
                    // Mêmes règles que le serveur : un agent ne touche qu'à ses saisies en attente ; un transfert ne se modifie pas
                    $canModify = !$user->isConsulter() && !$locked && $op->statut !== 'annulee' && !$op->isTransfert()
                        && (!$user->isAgent() || ($op->statut === 'en_attente' && $mine));
                    // Suppression : seulement sa propre saisie encore en attente ; sinon annulation avec motif (Validation)
                    $canDelete = $canModify && $op->statut === 'en_attente' && $mine;
                    $canCancel = $user->canManage() && !$locked && $op->statut !== 'annulee';
                    $targetSub = $op->pdv?->responsable ?: $op->commentaire;
                    $transfertNote = null;
                    if ($op->isTransfert() && $op->liee) {
                        $autre = $op->liee->teteDePont?->nom ?? 'autre tête de pont';
                        $transfertNote = $op->type_op === 'envoi_uv'
                            ? 'Transfert vers ' . $autre . ' · ' . ['en_attente' => "en attente d'acceptation", 'validee' => 'accepté', 'annulee' => 'refusé / annulé'][$op->liee->statut]
                            : 'Transfert reçu de ' . $autre;
                    }
                @endphp
                <tr>
                    <td>@if ($multi)<strong>{{ $op->journeeIso() }}</strong><span class="cell-sub">{{ $op->heure ?: '—' }}</span>@else{{ $op->heure ?: '—' }}@endif</td>
                    <td>
                        @include('partials.op-statut', ['op' => $op])
                        @if ($op->session)<span class="cell-sub">{{ $op->session->journeeIso() }}{{ $locked ? ' · clôturée' : '' }}</span>@endif
                        @if ($op->validatedBy && $op->statut !== 'en_attente')<span class="cell-sub">{{ $op->validatedBy->nom }}</span>@endif
                    </td>
                    <td>
                        <strong>{{ $op->shortLabel() }}</strong>
                        @if ($op->motif_annulation)<span class="cell-sub">Motif annulation : {{ $op->motif_annulation }}</span>
                        @elseif ($op->commentaire && $op->pdv?->responsable)<span class="cell-sub">{{ $op->commentaire }}</span>@endif
                        @if ($transfertNote)<span class="cell-sub transfert-sub">⇄ {{ $transfertNote }}</span>@endif
                        @if ($op->motif_modification)<span class="cell-sub">Modifiée après validation : {{ $op->motif_modification }}</span>@endif
                    </td>
                    <td>
                        <strong>{{ $op->target() }}</strong>
                        @if ($targetSub)<span class="cell-sub">{{ $targetSub }}</span>@endif
                    </td>
                    <td class="num"><strong>{{ fcfa($op->montant) }}</strong></td>
                    <td><span class="badge badge-{{ \App\Support\Caisse::reglementBadge($op->type_op, $op->reglement) }}">{{ $op->reglementLabel() }}</span></td>
                    <td><code>{{ $op->reference_op ?: '—' }}</code></td>
                    <td class="cell-actions no-print">
                        @if ($canModify || $canCancel)
                            @if ($canModify)<a class="btn-link" href="{{ route('saisie', ['edit' => $op->id]) }}">Modifier</a>@endif
                            @if ($canDelete)
                                <form class="inline-form" method="post" action="{{ route('operations.destroy', $op) }}" onsubmit="return confirm('Supprimer votre saisie de {{ fcfa($op->montant) }} ?')">
                                    @csrf @method('DELETE')<button type="submit" class="btn-link danger">Suppr.</button>
                                </form>
                            @elseif ($canCancel)
                                <form class="inline-form" method="post" action="{{ route('operations.cancel', $op) }}" onsubmit="var m = prompt('Motif d\'annulation de cette opération de {{ fcfa($op->montant) }}{{ $op->isTransfert() ? ' (le transfert lié sera annulé aussi)' : '' }} :'); if (!m || m.trim().length < 3) return false; this.motif.value = m; return true;">
                                    @csrf<input type="hidden" name="motif" value=""><button type="submit" class="btn-link danger">Annuler…</button>
                                </form>
                            @endif
                        @elseif ($user->isConsulter())
                            <span class="cell-sub">Lecture</span>
                        @elseif ($locked)
                            <span class="cell-sub" title="Session clôturée : corrigez par une nouvelle opération dans la session ouverte">Verrouillée (session fermée)</span>
                        @else
                            <span class="cell-sub">Verrouillée</span>
                        @endif
                        @if ($user->canManage())
                            <a class="btn-link" href="{{ route('reclamations', ['operation_id' => $op->id, 'pdv' => $op->pdv_numero, 'contact' => $op->pdv?->responsable, 'declare' => $op->montant, 'ref' => $op->reference_op, 'description' => $op->shortLabel() . ' (' . $op->heure . ') · ' . ($op->commentaire ?: 'À vérifier')]) }}">Réclamer</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-cell">Aucune opération pour ces critères (date / heure / état).</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
