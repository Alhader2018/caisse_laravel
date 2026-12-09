@php
    $u = auth()->user();
    // Paramètres regroupés en trois blocs ; chacun ne voit que ce que son rôle permet.
    $groupes = array_filter([
        'Réseau' => array_filter([
            $u->isAdmin() ? ['admin.societe', 'Société'] : null,
            $u->isAdmin() ? ['admin.tdps', 'Têtes de pont'] : null,
            $u->isAdmin() ? ['admin.pdvs', 'Annuaire PDV'] : null,
            $u->isAdmin() ? ['admin.portefeuilles', 'Portefeuilles'] : null,
            $u->canManage() ? ['admin.agents', 'Écran de saisie'] : null,
            $u->canManage() ? ['admin.ticket', 'Ticket de caisse'] : null,
            $u->canManage() ? ['admin.relais', 'Relais SMS'] : null,
            $u->canManage() ? ['admin.app-commerciaux', 'App commerciaux'] : null,
            $u->isAdmin() ? ['admin.sms-orange', 'SMS Orange'] : null,
        ]),
        'Comptes' => array_filter([
            $u->isAdmin() ? ['admin.users', 'Utilisateurs'] : null,
            ['account.simplifier', 'Mon menu'],
            ['account.password', 'Mon mot de passe'],
        ]),
        'Système' => array_filter([
            $u->isAdmin() ? ['admin.audit', 'Traces / Audit'] : null,
            $u->isAdmin() ? ['admin.sauvegardes', 'Sauvegardes'] : null,
            $u->isAdmin() ? ['admin.formation', 'Données de formation'] : null,
        ]),
    ]);
@endphp
<div class="section-header">
    <div>
        <h2>Paramètres du registre</h2>
        <p class="hint" style="margin:2px 0 0">{{ $u->isAdmin() ? 'Réseau (têtes de pont, PDV, saisie, SMS), comptes utilisateurs, et système (traces, sauvegardes).' : 'Réglages de votre tête de pont et de votre compte.' }}</p>
    </div>
</div>
<div class="settings-groups no-print">
    @foreach ($groupes as $titre => $onglets)
        <div class="settings-group">
            @if (count($groupes) > 1)<span class="settings-group-titre">{{ $titre }}</span>@endif
            <div class="tabs-row" style="margin:0">
                @foreach ($onglets as [$route, $libelle])
                    <a class="tab-btn {{ request()->routeIs($route . '*') ? 'active' : '' }}" href="{{ route($route) }}">{{ $libelle }}</a>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
<style>
    .settings-groups { display:flex; flex-wrap:wrap; gap:6px 18px; margin:0 0 14px; align-items:flex-end; }
    .settings-group { display:flex; flex-direction:column; gap:3px; }
    .settings-group-titre { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); }
</style>
