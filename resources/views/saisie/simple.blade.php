{{--
    Interface de Saisie simplifiée (choisie par la tête de pont dans Paramètres › Écran de saisie) :
    Téléphone, Type d'opération (liste déroulante), Montant et un bouton vert « Valider ».
    Mêmes règles que l'interface complète : types autorisés à l'agent, confirmation des montants inhabituels
    et des numéros absents de l'annuaire, envoi unique du formulaire.
--}}
@php
    $typesPdv = collect($tiles)->filter(fn ($t) => $t['needs_pdv'])->keys()->all();
@endphp
<section class="tab-panel" data-tab-panel="saisie">
    <div class="saisie-simple no-print">
        @if (!$session)
            <div class="funds-alert-banner">
                <div>
                    @if ($todaySession ?? false)
                        <strong>Journée clôturée</strong>
                        <span class="funds-alert-sub">La session du jour est fermée. Aucune saisie possible jusqu'au lendemain.</span>
                    @elseif ($user->isAgent())
                        <strong>Session non ouverte</strong>
                        <span class="funds-alert-sub">Votre tête de pont n'a pas encore ouvert la session du jour.</span>
                    @else
                        <strong>Aucune session ouverte</strong>
                        <span class="funds-alert-sub">Ouvrez la session du jour avant de saisir une opération.</span>
                    @endif
                </div>
                @if ($user->isAgent())
                    <a class="btn btn-sm btn-primary" href="{{ route('saisie') }}">Actualiser</a>
                @elseif (!($todaySession ?? false))
                    <a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir une session →</a>
                @endif
            </div>
        @endif

        <form id="simpleForm" method="post" action="{{ route('operations.store') }}" autocomplete="off"
              data-lookup="{{ route('pdvs.lookup') }}" data-types-pdv='@json($typesPdv)'
              data-petit='@json([\App\Support\Caisse::PETIT_MONTANT_MIN, \App\Support\Caisse::PETIT_MONTANT_MAX])'
              data-eleve="{{ \App\Support\Caisse::montantEleve() }}">
            @csrf
            <input type="hidden" name="cle_envoi" value="{{ \Illuminate\Support\Str::uuid() }}">
            @if (request()->boolean('embed'))<input type="hidden" name="embed" value="1">@endif
            <input type="hidden" name="montant_confirme" id="smMontantConfirme" value="">
            <input type="hidden" name="pdv_nouveau_confirme" id="smPdvConfirme" value="">
            {{-- Informations venues d'un préremplissage (SMS, rapprochement) : conservées sans être affichées --}}
            @foreach (['heure', 'reference_op', 'commentaire', 'compte_libelle'] as $champ)
                @if (old($champ, $prefill[$champ] ?? ''))<input type="hidden" name="{{ $champ }}" value="{{ old($champ, $prefill[$champ]) }}">@endif
            @endforeach

            <fieldset @disabled($locked)>
                <div class="sm-champ" id="smTelWrap">
                    <label for="smTel">Téléphone</label>
                    <input id="smTel" name="pdv_numero" type="text" inputmode="numeric" maxlength="11" placeholder="7x xx xx xx"
                           value="{{ old('pdv_numero', $prefill['pdv_numero'] ? fpdv($prefill['pdv_numero']) : '') }}">
                    <div id="smTelInfo" class="sm-info"></div>
                </div>

                <div class="sm-champ">
                    <label for="smType">Type d'opération</label>
                    <select id="smType" name="tile" required>
                        @foreach ($tuiles as $cle)
                            @php $t = $tiles[$cle]; @endphp
                            <option value="{{ $cle }}" @selected($cle === $sel)>{{ $t['title'] }}@if ($t['subtitle'] !== '') — {{ $t['subtitle'] }}@endif</option>
                        @endforeach
                    </select>
                </div>

                <div class="sm-champ">
                    <label for="smMontant">Montant (F)</label>
                    <input id="smMontant" name="montant" type="text" inputmode="numeric" placeholder="0" required
                           value="{{ old('montant', $prefill['montant'] ? number_format($prefill['montant'], 0, ',', ' ') : '') }}">
                </div>

                <button id="smValider" type="submit" class="sm-valider">Valider</button>
                @if ($user->isAgent())
                    <p class="hint" style="margin:8px 0 0;text-align:center">L'opération est envoyée à la tête de pont pour validation.</p>
                @endif
            </fieldset>
        </form>
    </div>
</section>

<style>
    .saisie-simple { max-width:480px; margin:0 auto; }
    .saisie-simple fieldset { border:0; padding:0; margin:0; min-width:0; display:flex; flex-direction:column; gap:16px; }
    .sm-champ { display:flex; flex-direction:column; gap:6px; }
    .sm-champ.hidden { display:none; }
    .sm-champ label { font-weight:700; font-size:16px; }
    .sm-champ input, .sm-champ select { height:58px; font-size:24px; font-weight:700; padding:0 14px; border:2px solid var(--border-strong); border-radius:8px; background:var(--surface); color:var(--text); width:100%; box-sizing:border-box; font-family:inherit; }
    .sm-champ select { font-size:20px; }
    .sm-champ input:focus, .sm-champ select:focus { outline:3px solid var(--primary); outline-offset:1px; }
    .sm-info { font-size:14px; min-height:18px; color:var(--text-muted); }
    .sm-info.ok { color:var(--ok); font-weight:600; }
    .sm-info.attention { color:var(--warning, #b45309); font-weight:600; }
    .sm-valider { height:62px; border:0; border-radius:8px; background:var(--ok); color:#fff; font-size:22px; font-weight:800; cursor:pointer; font-family:inherit; }
    .sm-valider:hover { filter:brightness(1.08); }
    .sm-valider:disabled, fieldset:disabled .sm-valider { opacity:.5; cursor:not-allowed; }
</style>

@push('scripts')
<script>
(function () {
  var form = document.getElementById('simpleForm');
  if (!form) return;
  var tel = document.getElementById('smTel'), telWrap = document.getElementById('smTelWrap'), info = document.getElementById('smTelInfo');
  var type = document.getElementById('smType'), montant = document.getElementById('smMontant'), btn = document.getElementById('smValider');
  var typesPdv = JSON.parse(form.dataset.typesPdv), petit = JSON.parse(form.dataset.petit), eleve = parseInt(form.dataset.eleve, 10);
  var annuaire = null;

  function chiffres(v) { return String(v || '').replace(/\D/g, ''); }
  function fmt(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' '); }
  function besoinTel() { return typesPdv.indexOf(type.value) !== -1; }

  function majTel() {
    var b = besoinTel();
    telWrap.classList.toggle('hidden', !b);
    tel.required = b;
    tel.disabled = !b;
    majInfo();
  }
  function majInfo() {
    var n = chiffres(tel.value);
    info.className = 'sm-info';
    if (n.length !== 8) { info.textContent = n.length ? n.length + ' / 8 chiffres' : ''; return; }
    if (!annuaire) { info.textContent = ''; return; }
    if (Object.prototype.hasOwnProperty.call(annuaire, n)) {
      info.textContent = '✓ ' + (annuaire[n] || 'PDV connu');
      info.className = 'sm-info ok';
    } else {
      info.textContent = "Numéro absent de l'annuaire : vous devrez confirmer qu'il s'agit d'un nouveau PDV.";
      info.className = 'sm-info attention';
    }
  }

  fetch(form.dataset.lookup, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) { annuaire = d || null; majInfo(); })
    .catch(function () {});

  tel.addEventListener('input', function () {
    var n = chiffres(tel.value).slice(0, 8);
    tel.value = n.replace(/(\d{2})(?=\d)/g, '$1 ');
    majInfo();
  });
  montant.addEventListener('input', function () {
    var n = chiffres(montant.value);
    montant.value = n ? fmt(parseInt(n, 10)) : '';
  });
  type.addEventListener('change', majTel);
  majTel();

  form.addEventListener('submit', function (e) {
    var m = parseInt(chiffres(montant.value), 10) || 0;
    if (m <= 0) { e.preventDefault(); montant.focus(); return; }
    var n = chiffres(tel.value);
    if (besoinTel() && n.length !== 8) { e.preventDefault(); alert('Le téléphone doit contenir 8 chiffres.'); tel.focus(); return; }

    // Garde-fous identiques à l'interface complète (le serveur les vérifie aussi)
    if (m >= petit[0] && m <= petit[1]) {
      if (!confirm('Montant de ' + fmt(m) + ' F : ne s\'agit-il pas de ' + fmt(m * 1000) + ' F ?\n\nOK = le montant ' + fmt(m) + ' F est exact\nAnnuler = corriger')) { e.preventDefault(); montant.focus(); return; }
      document.getElementById('smMontantConfirme').value = m;
    } else if (m >= eleve) {
      if (!confirm('Montant très élevé : ' + fmt(m) + ' F.\nVérifiez le nombre de zéros.\n\nOK = le montant est exact')) { e.preventDefault(); montant.focus(); return; }
      document.getElementById('smMontantConfirme').value = m;
    }
    if (besoinTel() && annuaire && !Object.prototype.hasOwnProperty.call(annuaire, n)) {
      if (!confirm('Le numéro ' + tel.value + " n'est pas dans l'annuaire.\n\nOK = c'est bien un nouveau PDV\nAnnuler = corriger le numéro")) { e.preventDefault(); tel.focus(); return; }
      document.getElementById('smPdvConfirme').value = n;
    }
    // Un seul envoi (double appui, connexion lente)
    btn.disabled = true;
    btn.textContent = 'Envoi…';
  });
})();
</script>
@endpush
