@extends('layouts.app')
@section('title', 'Sessions')
@section('content')
@php
    $canManage = auth()->user()->canManage();
    $canOpen = $canManage && !$open && !$todaySession;
    $fmtEcart = function ($v) {
        if ($v === null) return '<span class="cell-sub">—</span>';
        return '<strong style="color:' . ($v === 0 ? 'var(--ok)' : 'var(--danger)') . '">' . e($v === 0 ? '0 F' : fcfa($v, true)) . '</strong>';
    };
@endphp
<section class="tab-panel" data-tab-panel="sessions">
    <div class="section-header">
        <div>
            <h2>Sessions de caisse</h2>
            <p class="hint" style="margin:2px 0 0">Une seule session par jour : ouvrez-la le matin avec les soldes d'ouverture (espèces et UV), clôturez-la le soir pour calculer les écarts et imprimer la fiche.</p>
        </div>
        <form class="no-print" method="get" action="{{ route('sessions') }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <select name="scope" style="width:auto" onchange="this.form.submit()">
                <option value="all" @selected($scope === 'all')>Historique de cette tête de pont</option>
                <option value="day" @selected($scope === 'day')>Journée sélectionnée</option>
            </select>
            <button type="button" class="btn btn-sm" onclick="window.print()">Imprimer le tableau</button>
            @if ($canOpen)<button type="button" class="btn btn-sm btn-primary" data-open-dialog="openSessionModal">Ouvrir la session du jour</button>@endif
            @if ($canManage && $open)<button type="button" class="btn btn-sm btn-danger" data-open-dialog="closeSessionModal">Clôturer la journée</button>@endif
        </form>
    </div>

    @if ($open)
        <div class="session-action-card session-open-card no-print">
            <div class="session-open-head">
                <div>
                    <span class="badge badge-ok" style="margin-right:6px">Session ouverte</span>
                    <strong>Session du {{ $open->journeeIso() }}</strong>
                    <span class="hint" style="margin:0 0 0 8px">Ouverte à {{ $open->opened_at?->format('H:i') }}@if ($open->openedBy) par {{ $open->openedBy->nom }}@endif</span>
                    <div class="session-live-kpis" style="margin-top:8px">
                        <span>Théorique espèces : <strong>{{ fcfa($openSummary['theorique_esp']) }}</strong></span>
                        <span>Théorique UV : <strong>{{ fcfa($openSummary['theorique_uv']) }}</strong></span>
                        <span>Opérations : <strong>{{ $openSummary['ops_count'] }}</strong></span>
                        @if ($pendingCount > 0)<span>En attente : <strong style="color:var(--warning)">{{ $pendingCount }}</strong></span>@endif
                    </div>
                    @if ($open->journeeIso() !== $today)
                        <div class="field-helper error" style="margin-top:6px">Cette session date du {{ $open->journeeIso() }} et n'a pas été clôturée : clôturez-la pour ouvrir la journée du {{ $today }}.</div>
                    @endif
                </div>
                <div class="session-banner-actions">
                    <a class="btn btn-sm" href="{{ route('sessions.fiche', $open) }}" target="_blank" rel="noopener">Imprimer la fiche</a>
                    @if ($canManage)<button type="button" class="btn btn-sm btn-danger" data-open-dialog="closeSessionModal">Fermer la session</button>@endif
                </div>
            </div>
        </div>
    @elseif ($todaySession)
        <div class="funds-alert-banner no-print">
            <div>
                <strong>Journée du {{ $today }} clôturée</strong>
                <span class="funds-alert-sub">Une seule session par jour : la prochaine session pourra être ouverte demain.</span>
            </div>
            <a class="btn btn-sm" href="{{ route('sessions.fiche', $todaySession) }}" target="_blank" rel="noopener">Imprimer la fiche</a>
        </div>
    @endif

    <div class="table-wrap" style="margin-top:16px">
        <table>
            <thead>
            <tr>
                <th>Session</th>
                <th class="num">Ouv. espèces</th>
                <th class="num">Ouv. UV</th>
                <th class="num">Ferm. espèces</th>
                <th class="num">Ferm. UV</th>
                <th class="num">Écart espèces</th>
                <th class="num">Écart UV</th>
                <th class="no-print" style="text-align:right">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($history ?? [] as $s)
                @php
                    $sum = $summaries[$s->id];
                    $isOpen = $s->isOpen();
                    $theoEsp = $isOpen ? $sum['theorique_esp'] : $s->theorique_especes;
                    $theoUv = $isOpen ? $sum['theorique_uv'] : $s->theorique_uv;
                @endphp
                <tr>
                    <td>
                        <strong>Session du {{ $s->journeeIso() }}</strong>
                        <span class="badge {{ $isOpen ? 'badge-ok' : 'badge-muted' }}" style="margin-left:5px">{{ $isOpen ? 'Ouverte' : 'Fermée' }}</span>
                        <span class="cell-sub">{{ $s->opened_at?->format('H:i') }} → {{ $isOpen ? 'en cours' : $s->closed_at?->format('H:i') }}@if ($s->openedBy) · {{ $s->openedBy->nom }}@endif</span>
                        @if ($s->note)<span class="cell-sub">« {{ $s->note }} »</span>@endif
                    </td>
                    <td class="num">{{ fcfa($s->solde_ouv_especes) }}
                        @if ((int) $s->ecart_report_especes !== 0)<span class="cell-sub" style="color:var(--danger)" title="{{ $s->motif_report ?: 'Sans motif' }}">Report {{ fcfa($s->ecart_report_especes, true) }}</span>@endif</td>
                    <td class="num">{{ fcfa($s->solde_ouv_uv) }}
                        @if ((int) $s->ecart_report_uv !== 0)<span class="cell-sub" style="color:var(--danger)" title="{{ $s->motif_report ?: 'Sans motif' }}">Report {{ fcfa($s->ecart_report_uv, true) }}</span>@endif</td>
                    <td class="num">
                        @if ($s->solde_ferm_especes !== null)<strong>{{ fcfa($s->solde_ferm_especes) }}</strong>@else — @endif
                        <span class="cell-sub">Théo. {{ fcfa($theoEsp) }}</span>
                    </td>
                    <td class="num">
                        @if ($s->solde_ferm_uv !== null)<strong>{{ fcfa($s->solde_ferm_uv) }}</strong>@else — @endif
                        <span class="cell-sub">Théo. {{ fcfa($theoUv) }}</span>
                    </td>
                    <td class="num">{!! $fmtEcart($s->ecart_especes) !!}</td>
                    <td class="num">{!! $fmtEcart($s->ecart_uv) !!}</td>
                    <td class="cell-actions no-print">
                        @if ($isOpen && $canManage)<button type="button" class="btn btn-sm btn-danger" data-open-dialog="closeSessionModal">Fermer</button>@endif
                        <a class="btn-link" href="{{ route('sessions.fiche', $s) }}" target="_blank" rel="noopener">Imprimer</a>
                        @if ($s->id === $derniereId)
                            <details class="vider-session">
                                <summary class="btn btn-sm btn-danger">Vider la session</summary>
                                <form method="post" action="{{ route('sessions.vider', $s) }}">
                                    @csrf
                                    <p>
                                        Supprime définitivement les <strong>{{ $nbOpsDerniere }} opération(s)</strong> de la session du {{ $s->journeeIso() }}
                                        (validées, en attente, annulées) pour reprendre la saisie. Les soldes d'ouverture sont gardés
                                        @if (!$isOpen) et la session est <strong>rouverte</strong>@endif.
                                        Les <strong>SMS reçus ne sont pas touchés</strong>. Une sauvegarde complète est faite juste avant.
                                    </p>
                                    <label>Tapez <strong>SUPPRIMER</strong><input name="confirmation" type="text" autocomplete="off" required></label>
                                    <label>Votre mot de passe<input name="password" type="password" autocomplete="current-password" required></label>
                                    <button type="submit" class="btn btn-sm btn-danger">Supprimer les opérations de la session</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-cell">Aucune session enregistrée pour cette sélection.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($history){{ $history->links() }}@endif
</section>
<style>
    .vider-session { display:inline-block; margin-left:8px; text-align:left; }
    .vider-session > summary { list-style:none; display:inline-block; cursor:pointer; }
    .vider-session > summary::-webkit-details-marker { display:none; }
    .vider-session form { margin-top:8px; padding:10px 12px; border:2px solid var(--danger); border-radius:var(--radius-sm); background:var(--danger-soft); max-width:360px; white-space:normal; display:flex; flex-direction:column; gap:8px; font-size:13px; }
    .vider-session form p { margin:0; }
    .vider-session label { display:flex; flex-direction:column; gap:3px; font-weight:600; }
</style>

@if ($canOpen)
<dialog id="openSessionModal" class="modal modal-sm">
    <div class="modal-header">
        <h2>Ouvrir la session du jour</h2>
        <button type="button" class="btn btn-sm" data-close>Fermer</button>
    </div>
    <div class="modal-body">
        <form method="post" action="{{ route('sessions.open') }}" id="openSessionForm">
            @csrf
            <p class="hint" style="margin:0 0 10px">Session du <strong>{{ $today }}</strong> — comptez les espèces du tiroir et relevez le solde UV chez l'opérateur.</p>
            <div class="form-grid-2">
                <div class="field">
                    <label for="openSessionEsp">Solde ouverture espèces (F)</label>
                    <input id="openSessionEsp" name="solde_ouv_especes" type="text" inputmode="numeric" placeholder="0" required data-ref="{{ $prev?->solde_ferm_especes ?? '' }}"
                           value="{{ old('solde_ouv_especes', $prev?->solde_ferm_especes !== null ? number_format($prev->solde_ferm_especes, 0, ',', ' ') : '') }}">
                </div>
                <div class="field">
                    <label for="openSessionUv">Solde ouverture UV (F)</label>
                    <input id="openSessionUv" name="solde_ouv_uv" type="text" inputmode="numeric" placeholder="0" required data-ref="{{ $prev?->solde_ferm_uv ?? '' }}"
                           value="{{ old('solde_ouv_uv', $prev?->solde_ferm_uv !== null ? number_format($prev->solde_ferm_uv, 0, ',', ' ') : '') }}">
                </div>
            </div>
            @if ($prev)<p class="hint" style="margin:10px 0 0">Pré-rempli depuis la clôture du {{ $prev->journeeIso() }}.</p>@endif
            <div id="openSessionReportBox" class="report-gap-box hidden" role="status">
                <strong>Écart de report par rapport à la fermeture précédente</strong>
                <div id="openSessionReportEsp" class="field-helper"></div>
                <div id="openSessionReportUv" class="field-helper"></div>
                <div class="field" style="margin-top:8px">
                    <label for="openSessionMotifReport">Motif de l'écart (obligatoire)</label>
                    <input id="openSessionMotifReport" name="motif_report" type="text" maxlength="500" placeholder="Ex. Versement banque du soir, prélèvement autorisé par…" value="{{ old('motif_report') }}">
                </div>
            </div>
            <div class="form-actions" style="margin-top:16px">
                <button type="submit" class="btn btn-primary">Ouvrir la session</button>
                <button type="button" class="btn" data-close>Annuler</button>
            </div>
        </form>
    </div>
</dialog>
@endif

@if ($canManage && $open)
<dialog id="closeSessionModal" class="modal modal-sm">
    <div class="modal-header">
        <h2>Clôturer la journée</h2>
        <button type="button" class="btn btn-sm" data-close>Fermer</button>
    </div>
    <div class="modal-body">
        <div class="cancel-op-summary" style="margin-bottom:12px">
            <strong>Session du {{ $open->journeeIso() }}</strong>
            <div class="session-live-kpis" style="margin-top:6px">
                <span>Théo. espèces : <strong>{{ fcfa($openSummary['theorique_esp']) }}</strong></span>
                <span>Théo. UV : <strong>{{ fcfa($openSummary['theorique_uv']) }}</strong></span>
                <span>Opérations : <strong>{{ $openSummary['ops_count'] }}</strong></span>
            </div>
        </div>
        @if ($pendingCount > 0)
            <div class="settings-alert error" role="alert">Clôture impossible : {{ $pendingCount }} opération(s) en attente. <a href="{{ route('validation') }}">Validez-les ou annulez-les</a> d'abord.</div>
        @else
            <form method="post" action="{{ route('sessions.close', $open) }}" id="closeSessionForm">
                @csrf
                <input type="hidden" name="confirm" value="" id="closeConfirm">
                <div class="form-grid-2">
                    <div class="field">
                        <label for="closeSessionEsp">Solde fermeture espèces (F)</label>
                        <input id="closeSessionEsp" name="solde_ferm_especes" type="text" inputmode="numeric" placeholder="Espèces comptées" required data-theo="{{ $openSummary['theorique_esp'] }}" value="{{ old('solde_ferm_especes') }}">
                        <div class="field-helper muted" data-ecart-for="closeSessionEsp"></div>
                    </div>
                    <div class="field">
                        <label for="closeSessionUv">Solde fermeture UV (F)</label>
                        <input id="closeSessionUv" name="solde_ferm_uv" type="text" inputmode="numeric" placeholder="Solde UV opérateur" required data-theo="{{ $openSummary['theorique_uv'] }}" value="{{ old('solde_ferm_uv') }}">
                        <div class="field-helper muted" data-ecart-for="closeSessionUv"></div>
                    </div>
                </div>
                <div class="field" style="margin-top:12px">
                    <label for="closeSessionNote">Observation de fermeture <span class="hint" style="margin:0">(obligatoire s'il y a un écart)</span></label>
                    <input id="closeSessionNote" name="note" type="text" maxlength="1000" placeholder="Ex. RAS, écart expliqué…" value="{{ old('note') }}">
                </div>
                <div class="form-actions" style="margin-top:16px">
                    <button type="submit" class="btn btn-danger">Confirmer la fermeture</button>
                    <button type="button" class="btn" data-close>Annuler</button>
                </div>
            </form>
        @endif
    </div>
</dialog>
@endif
@endsection

@push('scripts')
<script>
(function () {
  var digits = function (s) { return String(s || '').replace(/\D/g, ''); };
  var fmt = function (n) { return Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };
  var fcfa = function (n, s) { return (n < 0 ? '−' : s && n > 0 ? '+' : '') + fmt(n) + ' F'; };
  var spaced = function (el) { var d = digits(el.value); el.value = d === '' ? '' : parseInt(d, 10).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };

  // Ouverture / fermeture des fenêtres
  document.querySelectorAll('[data-open-dialog]').forEach(function (b) {
    b.addEventListener('click', function () { var d = document.getElementById(b.dataset.openDialog); if (d) d.showModal(); });
  });
  document.querySelectorAll('dialog').forEach(function (d) {
    d.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { d.close(); }); });
    d.addEventListener('click', function (e) { if (e.target === d) d.close(); });
  });

  // Ouverture : écart de report
  var esp = document.getElementById('openSessionEsp');
  if (esp) {
    var uv = document.getElementById('openSessionUv');
    var box = document.getElementById('openSessionReportBox');
    var motif = document.getElementById('openSessionMotifReport');
    var line = function (el, lbl, out) {
      if (el.dataset.ref === '' || digits(el.value) === '') { out.textContent = ''; return 0; }
      var ref = parseInt(el.dataset.ref, 10), diff = parseInt(digits(el.value), 10) - ref;
      out.textContent = diff === 0 ? lbl + ' : aucun écart' : lbl + ' : ' + fcfa(diff, true) + ' (fermeture précédente comptée : ' + fcfa(ref) + ')';
      out.className = 'field-helper' + (diff ? ' error' : '');
      return diff;
    };
    var upd = function () {
      spaced(esp); spaced(uv);
      var a = line(esp, 'Espèces', document.getElementById('openSessionReportEsp'));
      var b = line(uv, 'UV', document.getElementById('openSessionReportUv'));
      var gap = a !== 0 || b !== 0;
      box.classList.toggle('hidden', !gap);
      motif.required = gap;
    };
    [esp, uv].forEach(function (el) { el.addEventListener('input', upd); });
    upd();
  }

  // Fermeture : écart en direct + confirmation
  var closeForm = document.getElementById('closeSessionForm');
  if (closeForm) {
    closeForm.querySelectorAll('input[data-theo]').forEach(function (el) {
      var help = closeForm.querySelector('[data-ecart-for="' + el.id + '"]');
      var upd = function () {
        spaced(el);
        var theo = parseInt(el.dataset.theo, 10), d = digits(el.value);
        if (d === '') { help.textContent = 'Théorique : ' + fcfa(theo); help.className = 'field-helper muted'; return; }
        var diff = parseInt(d, 10) - theo;
        help.textContent = diff === 0 ? 'Écart : 0 F (OK)' : 'Écart : ' + fcfa(diff, true);
        help.className = 'field-helper' + (diff ? ' error' : '');
      };
      el.addEventListener('input', upd);
      upd();
    });
    closeForm.addEventListener('submit', function (e) {
      var ok = window.confirm('Clôturer définitivement la journée ?\n\nUne seule session par jour : aucune saisie ni correction ne sera plus possible sur cette journée.');
      if (!ok) { e.preventDefault(); return; }
      document.getElementById('closeConfirm').value = '1';
    });
  }

  // Après un refus du serveur, rouvrir la fenêtre concernée avec les montants saisis
  @if (old('solde_ouv_especes') !== null)
    document.getElementById('openSessionModal')?.showModal();
  @elseif (old('solde_ferm_especes') !== null)
    document.getElementById('closeSessionModal')?.showModal();
  @endif
})();
</script>
@endpush
