<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#000000">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="csrf-refresh-url" content="{{ route('csrf.refresh') }}">
    <title>@yield('title', 'Caisse UV') · Caisse UV de la tête de pont</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('icons/icon.svg') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=42">
    @php $modeIntegre = request()->boolean('embed'); @endphp
    @if ($modeIntegre)
        {{-- Page affichée dans une fenêtre d'une autre page (ex. Saisie depuis « SMS reçus ») : sans en-tête ni menus --}}
        <style>
            .mode-integre .orange-header-band { display: none !important; }
            .mode-integre .app-content-wrap { padding-top: 8px; }
            .mode-integre .tab-surface { box-shadow: none; border: 0; }
        </style>
    @endif
</head>
<body class="{{ $modeIntegre ? 'mode-integre' : '' }}" data-succes="{{ session('success') ? '1' : '0' }}">
<div class="app-shell">

    <!-- En-tête noir style Orange (barre utilitaire + navigation) -->
    <div class="orange-header-band no-print">
        <div class="orange-header-inner">
            <header id="slimTopbar" class="slim-topbar">
                <form class="slim-left" method="post" action="{{ route('context.update') }}">
                    @csrf
                    @php($logoSociete = \App\Support\Societe::logoUrl())
                    <span class="slim-brand">
                        @if ($logoSociete)<img class="slim-logo" src="{{ $logoSociete }}" alt="">@endif
                        {{ \App\Support\Societe::nom() ?: 'Caisse UV' }}
                    </span>
                    <span class="slim-sep">|</span>
                    @unless ($authUser->isAgent())
                        <input class="slim-control" type="date" name="journee" value="{{ $ctxJournee }}" onchange="this.form.submit()" aria-label="Journée" title="Journée">
                    @endunless
                    @if ($authUser->isScoped())
                        <span class="slim-control" title="Tête de pont">{{ $ctxTdp?->nom ?? 'Aucune tête de pont' }}</span>
                    @else
                        <select class="slim-control" name="tdp_id" onchange="this.form.submit()" aria-label="Tête de pont" title="Tête de pont">
                            @forelse ($ctxTdps as $t)
                                <option value="{{ $t->id }}" @selected($ctxTdp?->id === $t->id)>{{ $t->nom }}</option>
                            @empty
                                <option value="">Aucune tête de pont</option>
                            @endforelse
                        </select>
                    @endif
                    @if ($ctxOpen && $ctxStale)
                        <a class="slim-session-pill stale" href="{{ $authUser->isAgent() ? route('saisie') : route('sessions') }}" title="Session d'un jour précédent non clôturée">Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }} · À clôturer</a>
                    @elseif ($ctxOpen)
                        <a class="slim-session-pill open" href="{{ $authUser->isAgent() ? route('saisie') : route('sessions') }}" title="Gérer les sessions">Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }} · Ouverte</a>
                    @elseif ($ctxTodaySession)
                        <span class="slim-session-pill closed">Journée clôturée</span>
                    @else
                        <span class="slim-session-pill closed">Aucune session</span>
                    @endif
                </form>

                <div class="slim-right">
                    <span class="slim-user">{{ $authUser->nom }} · {{ $authUser->roleLabel() }}</span>
                    <span class="slim-sep">|</span>
                    @if ($authUser->isAdmin())
                        <a class="slim-btn" href="{{ route('admin.tdps') }}">Paramètres</a>
                    @elseif ($authUser->canManage())
                        <a class="slim-btn" href="{{ route('admin.ticket') }}">Paramètres</a>
                    @else
                        <a class="slim-btn" href="{{ route('account.password') }}">Paramètres</a>
                    @endif
                    <button type="button" class="slim-btn" onclick="window.print()">Imprimer</button>
                    <form class="inline-form" method="post" action="{{ route('logout') }}">@csrf<button type="submit" class="slim-btn">Quitter</button></form>
                </div>
            </header>

            <nav class="main-tabs" role="tablist">
                <div class="orange-brand-square" title="Caisse UV"><span>UV</span><i aria-hidden="true"></i></div>
                @foreach ($navTabs as $tab)
                    <a class="main-tab {{ request()->routeIs($tab['route'], $tab['route'].'.*') ? 'active' : '' }}" href="{{ route($tab['route']) }}" role="tab" data-tab="{{ $tab['route'] }}">
                        {{ $tab['label'] }}
                        @if ($tab['count'] > 0)<span class="nav-count-badge">{{ $tab['count'] }}</span>@endif
                    </a>
                @endforeach
                <button id="toggleTopbarBtn" type="button" class="topbar-toggle-btn" title="Masquer / afficher la barre du haut" aria-expanded="true">▲ Masquer</button>
            </nav>
        </div>
    </div>

    <div class="app-content-wrap">
        <div class="print-only" style="margin-bottom:12px;font-size:13px;border-bottom:2px solid #000000;padding-bottom:8px">
            @yield('title') · {{ $ctxTdp?->label() }} · Journée {{ $ctxJournee }} · Imprimé le {{ now()->format('d/m/Y H:i') }}
        </div>
        @if ($ctxOpen && $ctxStale)
            <div class="stale-session-bar no-print" role="alert">
                <div>
                    <strong>Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m/Y') }} non clôturée — saisie bloquée</strong>
                    <span>
                        @if ($authUser->canManage())
                            Validez ou annulez les opérations en attente, clôturez cette session, puis ouvrez celle du jour.
                        @else
                            La tête de pont doit clôturer cette session et ouvrir celle du jour avant toute nouvelle saisie.
                        @endif
                    </span>
                </div>
                @if ($authUser->canManage())<a class="btn btn-sm" href="{{ route('sessions') }}">Clôturer la session →</a>@endif
            </div>
        @endif
        @include('partials.flash')
        <div class="tab-surface">
            @yield('content')
        </div>
    </div>
</div>

<div id="toast" class="toast" role="status" aria-live="polite"></div>

<script>
(function () {
  // Masquer / afficher la barre utilitaire du haut (préférence de l'appareil)
  var bar = document.getElementById('slimTopbar');
  var btn = document.getElementById('toggleTopbarBtn');
  function apply(hidden) {
    bar.classList.toggle('hidden', hidden);
    btn.classList.toggle('collapsed', hidden);
    btn.setAttribute('aria-expanded', hidden ? 'false' : 'true');
    btn.textContent = hidden ? '▼ Barre' : '▲ Masquer';
  }
  var saved = false;
  try { saved = localStorage.getItem('caisse_hide_topbar') === '1'; } catch (e) {}
  apply(saved);
  btn.addEventListener('click', function () {
    var next = !bar.classList.contains('hidden');
    try { localStorage.setItem('caisse_hide_topbar', next ? '1' : '0'); } catch (e) {}
    apply(next);
  });

  // Message de confirmation (toast), comme dans l'application d'origine
  window.showToast = function (msg, type) {
    var el = document.getElementById('toast');
    el.textContent = msg;
    el.className = 'toast show ' + (type === 'error' ? 'error' : '');
    clearTimeout(window.__toastTimer);
    window.__toastTimer = setTimeout(function () { el.className = 'toast'; }, 3600);
  };
  @if (session('success'))
    window.showToast(@json(session('success')));
    @if ($modeIntegre)
      // Fenêtre de saisie ouverte depuis une autre page : on prévient la page parente (même site uniquement)
      try { window.parent.postMessage({ type: 'caisse-saisie-ok', message: @json(session('success')) }, window.location.origin); } catch (e) {}
    @endif
  @endif
})();
</script>
@stack('scripts')
<script src="{{ asset('js/jeton.js') }}?v=1"></script>
@if (!$modeIntegre && \App\Support\Caisse::accesSms($authUser->role))
    {{-- Alerte rouge « Nouveau SMS » sur toutes les pages (agent, tête de pont, admin) --}}
    <script src="{{ asset('js/sms-alerte.js') }}?v=1" data-url="{{ route('sms.nouveaux') }}" data-page="{{ route('sms') }}"
            data-user="{{ $authUser->id }}" data-sur-page-sms="{{ request()->routeIs('sms') ? '1' : '0' }}"></script>
@endif
</body>
</html>
