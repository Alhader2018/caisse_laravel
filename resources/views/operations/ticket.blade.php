@php
    $essai = $essai ?? false;
    $statut = ['validee' => 'VALIDÉE', 'en_attente' => 'EN ATTENTE', 'annulee' => 'ANNULÉE'][$op->statut] ?? strtoupper((string) $op->statut);
    $valide = $op->validated_at ?? $op->updated_at ?? now();
    // Mise en page choisie dans Paramètres › Ticket de caisse ; logo et nom de la société dans Paramètres › Société
    $mp = $tdp ? $tdp->ticketMiseEnPage() : \App\Models\TeteDePont::TICKET_MISE_EN_PAGE;
    $logoUrl = $mp['logo'] ? \App\Support\Societe::logoUrl() : null;
    $nomSociete = $mp['nom_societe'] ? \App\Support\Societe::nom() : '';
    $entete = array_filter(array_map('trim', preg_split('/\R/', (string) $mp['entete'])));
@endphp
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- Nom du document d'impression : numéro + libellé de l'opération --}}
    <title>{{ $essai ? 'Essai' : 'N° ' . $op->id }} - {{ $op->fullLabel() }} · Caisse UV</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; color: #000; }
        body { font-family: "Arial", "Helvetica", sans-serif; font-size: 12.5px; line-height: 1.35; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .ticket { width: 72mm; margin: 0 auto; padding: 3mm 0 6mm; }
        .c { text-align: center; }
        .b { font-weight: 700; }
        .tdp { font-size: 15px; font-weight: 800; text-transform: uppercase; }
        .muted { font-size: 11px; }
        .title { margin: 4px 0; padding: 3px 0; font-size: 13px; font-weight: 800; letter-spacing: .04em; border-top: 1px solid #000; border-bottom: 1px solid #000; }
        .sep { border-top: 1px dashed #000; margin: 6px 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .row > span:first-child { white-space: nowrap; }
        .row > span:last-child { text-align: right; font-weight: 700; word-break: break-word; }
        .amount-label { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; }
        .amount { font-size: 24px; font-weight: 800; letter-spacing: .01em; }
        .amount.normal { font-size: 16px; }
        .logo { display: block; margin: 0 auto 4px; max-height: 40mm; object-fit: contain; filter: grayscale(1) contrast(1.4); }
        .societe { font-size: 14px; font-weight: 800; text-transform: uppercase; }
        .entete { font-size: 11px; }
        .status { display: inline-block; margin-top: 4px; padding: 2px 8px; border: 2px solid #000; font-weight: 800; font-size: 13px; }
        .status.annulee { text-decoration: line-through; }
        .foot { margin-top: 8px; font-size: 11px; }
        .actions { width: 72mm; margin: 10px auto; display: flex; gap: 8px; }
        .actions button { flex: 1; height: 40px; font-size: 14px; font-weight: 700; border: 1px solid #000; background: #ff7900; cursor: pointer; }
        .actions button.sec { background: #fff; }
        .title .kind { display: block; font-size: 11px; font-weight: 400; letter-spacing: 0; }
        .ticket + .ticket { break-before: page; page-break-before: always; }
        @media print { .actions { display: none; } }
        @media screen { body { background: #eee; } .ticket { background: #fff; padding: 4mm 3mm 6mm; margin-top: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.15); width: 80mm; } }
    </style>
</head>
<body>
@php $copies = \App\Support\EscPosTicket::copies($tdp); @endphp
@for ($num = 1; $num <= $copies; $num++)
<div class="ticket">
    @if ($logoUrl)<img class="logo" src="{{ $logoUrl }}" alt="" style="width: {{ (int) $mp['logo_taille'] }}%">@endif
    @if ($nomSociete !== '')<div class="c societe">{{ $nomSociete }}</div>@endif
    @if ($mp['nom_tdp'])<div class="c tdp">{{ $tdp?->nom ?? 'Caisse UV' }}</div>@endif
    @if ($mp['code_numero'])
        <div class="c muted">
            {{ $tdp?->code }}@if ($tdp?->numero) · N° {{ fpdv($tdp->numero) }}@endif
        </div>
    @endif
    @foreach ($entete as $ligne)<div class="c entete">{{ $ligne }}</div>@endforeach

    <div class="c title">{{ mb_strtoupper($op->fullLabel()) }}<span class="kind">{{ $essai ? "Ticket d'essai" : 'Ticket de validation' }}</span></div>

    <div class="row"><span>N° opération</span><span>{{ $essai ? '—' : str_pad((string) $op->id, 6, '0', STR_PAD_LEFT) }}</span></div>
    <div class="row"><span>Journée</span><span>{{ $op->journee?->format('d/m/Y') }}</span></div>
    <div class="row"><span>Heure saisie</span><span>{{ $op->heure ?: '—' }}</span></div>
    <div class="row"><span>Validée le</span><span>{{ $valide->format('d/m/Y H:i') }}</span></div>

    <div class="sep"></div>

    @if ($op->pdv_numero)
        <div class="row"><span>PDV</span><span>{{ fpdv($op->pdv_numero) }}</span></div>
        @if ($mp['responsable'] && $op->pdv?->responsable)<div class="row"><span>Responsable</span><span>{{ $op->pdv->responsable }}</span></div>@endif
    @else
        <div class="row"><span>Compte</span><span>{{ $op->compte_libelle ?: '—' }}</span></div>
    @endif
    <div class="row"><span>Règlement</span><span>{{ $op->reglementLabel() }}</span></div>
    @if ($mp['reference'] && $op->reference_op)<div class="row"><span>Réf. opérateur</span><span>{{ $op->reference_op }}</span></div>@endif

    <div class="sep"></div>

    <div class="c">
        <div class="amount-label">Montant</div>
        <div class="amount {{ $mp['montant'] === 'normal' ? 'normal' : '' }}">{{ fcfa($op->montant) }}</div>
        <div class="status {{ $op->statut }}">{{ $statut }}</div>
        @if ($op->statut === 'annulee' && $op->motif_annulation)<div class="muted" style="margin-top:3px">Motif : {{ $op->motif_annulation }}</div>@endif
    </div>

    <div class="sep"></div>

    @if ($mp['operateurs'] && $op->createdBy)<div class="row"><span>Saisi par</span><span>{{ $op->createdBy->nom }}</span></div>@endif
    @if ($mp['operateurs'] && $op->validatedBy)<div class="row"><span>Validé par</span><span>{{ $op->validatedBy->nom }}</span></div>@endif
    @if ($mp['commentaire'] && $op->commentaire)<div class="muted" style="margin-top:3px">{{ $op->commentaire }}</div>@endif

    <div class="c foot">
        @if ($tdp?->ticket_pied)<div class="b">{{ $tdp->ticket_pied }}</div>@endif
        @if ($mp['date_impression'])<div>Caisse UV · imprimé le {{ now()->format('d/m/Y H:i') }}</div>@endif
        @if ($copies > 1)<div>Exemplaire {{ $num }}/{{ $copies }}</div>@endif
    </div>
</div>
@endfor

@unless ($apercu ?? false)
<div class="actions">
    <button type="button" onclick="window.print()">Imprimer</button>
    <button type="button" class="sec" onclick="window.close()">Fermer</button>
</div>
@endunless

@if ($auto)
<script>
  // Ouvert seul (nouvel onglet) : impression immédiate puis fermeture.
  // Chargé dans un cadre invisible par la page Validation : c'est elle qui lance l'impression.
  if (window.self === window.top) {
    window.addEventListener('load', function () {
      setTimeout(function () { window.print(); }, 150);
    });
    window.addEventListener('afterprint', function () { setTimeout(function () { window.close(); }, 300); });
  }
</script>
@endif
</body>
</html>
