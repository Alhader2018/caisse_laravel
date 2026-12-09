@extends('layouts.app')
@section('title', 'SMS Orange')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <p class="hint" style="margin:0 0 14px">
        À chaque demande d'achat UV ou de retrait envoyée par un commercial depuis l'application <strong>SYDRACI</strong>,
        la caisse prévient sa tête de pont par SMS grâce à l'<strong>API SMS Orange</strong>
        (identifiants du portail <em>developer.orange.com</em>, offre « SMS Mali »).
        Le numéro qui reçoit les SMS est celui de la fiche de chaque tête de pont.
    </p>

    <div class="kpi-grid" style="margin-bottom:14px">
        <article class="kpi-card"><div class="kpi-label">État</div>
            <div class="kpi-value" style="font-size:18px">
                @if (!$actif)<span class="badge badge-muted">Envoi coupé</span>
                @elseif ($configure)<span class="badge badge-ok">Prêt</span>
                @else<span class="badge badge-danger">À configurer</span>@endif
            </div>
            <div class="kpi-meta">{{ $depuisEnv ? 'identifiants lus dans le fichier .env' : 'réglages de cette page' }}</div></article>
        <article class="kpi-card"><div class="kpi-label">SMS envoyés</div><div class="kpi-value">{{ $stats['envoye'] }}</div><div class="kpi-meta">7 derniers jours</div></article>
        <article class="kpi-card"><div class="kpi-label">En échec</div><div class="kpi-value" style="{{ $stats['echec'] ? 'color:var(--danger)' : '' }}">{{ $stats['echec'] }}</div><div class="kpi-meta">renvoi auto. toutes les 5 min (24 h)</div></article>
        <article class="kpi-card"><div class="kpi-label">Non envoyés</div><div class="kpi-value">{{ $stats['desactive'] + $stats['a_envoyer'] }}</div><div class="kpi-meta">envoi coupé ou non configuré</div></article>
    </div>

    <form method="post" action="{{ route('admin.sms-orange.update') }}" class="so-form" autocomplete="off">
        @csrf
        @method('PUT')
        <label class="checkbox-row" style="margin-bottom:10px"><input type="checkbox" name="actif" value="1" @checked(old('actif', $actif))> <strong>Envoyer un SMS à la tête de pont à chaque demande</strong></label>

        <div class="so-grille">
            <div class="field">
                <label for="soClientId">Client ID</label>
                <input id="soClientId" name="client_id" type="text" maxlength="120" value="{{ old('client_id', $reglages['client_id']) }}" placeholder="Ex. AbCdEf123456">
            </div>
            <div class="field">
                <label for="soSecret">Client secret</label>
                <input id="soSecret" name="client_secret" type="password" maxlength="200" autocomplete="new-password"
                       placeholder="{{ $secretEnregistre ? '•••••••• enregistré (laisser vide pour le garder)' : 'À saisir' }}">
                @if ($secretIllisible)<span class="hint" style="margin:4px 0 0;color:var(--danger)">Le secret enregistré ne peut plus être lu (clé de l'application changée) : saisissez-le à nouveau.</span>@endif
                @if ($secretEnregistre && !$depuisEnv)<label class="checkbox-row" style="margin-top:6px"><input type="checkbox" name="effacer_secret" value="1"> Effacer le secret</label>@endif
            </div>
            <div class="field">
                <label for="soSender">Numéro expéditeur</label>
                <input id="soSender" name="sender_number" type="text" inputmode="numeric" maxlength="20" value="{{ old('sender_number', $reglages['sender_number']) }}" placeholder="Ex. 2230000">
                <span class="hint" style="margin:4px 0 0">Numéro fourni par Orange avec le contrat (sans « + »).</span>
            </div>
            <div class="field">
                <label for="soNom">Nom d'expéditeur (facultatif)</label>
                <input id="soNom" name="sender_name" type="text" maxlength="11" value="{{ old('sender_name', $reglages['sender_name']) }}" placeholder="Ex. SYDRACI">
                <span class="hint" style="margin:4px 0 0">11 caractères au plus, validé au préalable par Orange.</span>
            </div>
            <div class="field">
                <label for="soPays">Indicatif pays</label>
                <input id="soPays" name="country_code" type="text" inputmode="numeric" maxlength="4" value="{{ old('country_code', $reglages['country_code']) }}" placeholder="223">
            </div>
        </div>
        <p class="hint">Le secret est chiffré dans la base et n'est jamais réaffiché. Ces réglages remplacent ceux du fichier <code>.env</code>.</p>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
        </div>
    </form>

    <div class="so-actions">
        <form method="post" action="{{ route('admin.sms-orange.test') }}" class="so-test">
            @csrf
            <div class="field" style="margin:0">
                <label for="soTest">Envoyer un SMS de test au</label>
                <input id="soTest" name="numero" type="tel" maxlength="20" value="{{ old('numero', $numeroTest) }}" placeholder="Ex. 77 98 99 26">
            </div>
            <button type="submit" class="btn btn-sm" @disabled(!$configure)>Envoyer le test</button>
        </form>
        <form method="post" action="{{ route('admin.sms-orange.renvoyer') }}" onsubmit="return confirm('Renvoyer maintenant les SMS non envoyés des dernières 24 heures ?')">
            @csrf
            <button type="submit" class="btn btn-sm" @disabled(!$configure || !$actif)>Renvoyer les SMS non envoyés (24 h)</button>
        </form>
    </div>

    @if ($erreurs->isNotEmpty())
        <h3 style="margin:18px 0 6px;font-size:15px">Dernières erreurs</h3>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Date</th><th>Demande</th><th>Tête de pont</th><th>Erreur</th></tr></thead>
                <tbody>
                @foreach ($erreurs as $d)
                    <tr><td>{{ $d->created_at?->format('d/m H:i') }}</td><td>{{ $d->reference }}</td><td>{{ $d->teteDePont?->nom }}</td><td>{{ $d->sms_erreur }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
<style>
    .so-form { max-width:820px; }
    .so-grille { display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:10px 16px; }
    .so-actions { display:flex; flex-wrap:wrap; gap:12px 24px; align-items:flex-end; margin-top:18px; padding-top:14px; border-top:1px solid var(--border); }
    .so-test { display:flex; gap:8px; align-items:flex-end; }
</style>
@endsection
