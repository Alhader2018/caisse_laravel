@extends('layouts.app')
@section('title', 'App commerciaux')
@section('content')
@include('partials.settings-tabs')
<style>
    .am-fichier { border:2px solid var(--primary); background:var(--primary-soft); border-radius:var(--radius); padding:14px 16px; margin-bottom:16px; }
    .am-pin { font-size:34px; font-weight:800; letter-spacing:.3em; font-variant-numeric:tabular-nums; }
    .am-form { display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; }
    .am-form label { display:flex; flex-direction:column; gap:4px; font-size:13px; font-weight:700; margin:0; }
    .am-etapes li { margin:4px 0; }
    .am-apk { display:flex; flex-wrap:wrap; gap:8px 14px; align-items:center; margin:10px 0 4px; padding:10px 12px; border:1px dashed var(--border); border-radius:var(--radius-sm); }
    .am-lien { display:flex; gap:6px; align-items:center; flex-wrap:wrap; font-size:13px; }
    .am-lien input { width:260px; font-size:13px; padding:4px 8px; }
</style>
<section class="tab-panel">
    @if (!$tdp)
        <p class="hint">Aucune tête de pont sélectionnée.</p>
    @else
    @if ($nouveau)
        <div class="am-fichier no-print" role="status">
            <strong style="font-size:16px">{{ $nouveau['acces']->commercial?->nom }} : {{ $nouveau['jeton'] ? ($nouveau['remplace'] ? 'nouveau fichier de configuration' : 'accès créé') : 'nouveau code PIN' }}</strong>
            @if ($nouveau['pin'])
                <p style="margin:8px 0 2px">Code PIN à donner au commercial (affiché une seule fois) :</p>
                <div class="am-pin">{{ $nouveau['pin'] }}</div>
            @endif
            @if ($nouveau['jeton'])
                @if ($nouveau['remplace'])<p style="margin:6px 0;color:var(--danger)">L'ancien fichier ne fonctionne plus : importez ce nouveau fichier dans le téléphone.</p>@endif
                <p style="margin:8px 0">
                    Téléchargez le fichier, envoyez-le sur le téléphone du commercial (WhatsApp, câble USB…), puis dans l'application
                    <strong>SYDRACI</strong> touchez <strong>« Importer le fichier de configuration »</strong>.
                    <strong>Ce fichier ne sera plus proposé</strong> et il contient la clé du téléphone : supprimez-le une fois importé.
                </p>
                <a class="btn btn-primary" download="{{ $nouveau['nomFichier'] }}" href="data:application/json;base64,{{ base64_encode($nouveau['contenu']) }}">Télécharger le fichier de configuration</a>
                <details style="margin-top:10px">
                    <summary>Saisie manuelle (sans fichier)</summary>
                    <p style="margin:6px 0">Adresse : <code>{{ $nouveau['url'] }}</code></p>
                    <p style="margin:6px 0">Jeton : <code>{{ $nouveau['jeton'] }}</code></p>
                </details>
            @endif
        </div>
    @endif

    <div class="session-action-card" style="margin-bottom:16px">
        <h3 style="margin:0 0 8px">Application mobile des commerciaux ({{ $tdp->nom }})</h3>
        <ol class="am-etapes">
            <li>Installez l'application <strong>SYDRACI</strong> sur le téléphone du commercial (lien ci-dessous, à ouvrir depuis le téléphone ;
                si Android demande l'autorisation « Installer des applications inconnues », l'accepter pour le navigateur ou WhatsApp).</li>
            <li>Ci-dessous, donnez l'accès au commercial : un <strong>code PIN</strong> et un <strong>fichier de configuration</strong> sont créés.</li>
            <li>Dans l'application, importez le fichier, puis le commercial entre son code PIN. Après 3 codes faux, l'application se bloque : revenez ici et cliquez sur « Nouveau PIN ».</li>
            <li>Ses demandes d'achat UV et de retrait arrivent dans l'onglet <a href="{{ route('demandes') }}">Demandes</a>, et un SMS est envoyé au {{ fpdv($tdp->numero) }} (API Orange SMS{{ $smsPret ? '' : ' : non configurée ou coupée, aucun SMS ne part' }}@if (!$smsPret && auth()->user()->isAdmin()) — <a href="{{ route('admin.sms-orange') }}">Paramètres › SMS Orange</a>@endif).</li>
        </ol>
        @if ($apkUrl)
            <div class="am-apk">
                <a class="btn btn-primary btn-sm" href="{{ $apkUrl }}" download>⬇ Télécharger l'application (APK)</a>
                <span class="hint" style="margin:0">{{ str_replace('.', ',', $apkInfo['taille']) }} Mo · mise à jour du {{ $apkInfo['date'] }}</span>
                <span class="am-lien">Lien à envoyer au commercial :
                    <input type="text" readonly value="{{ $apkUrl }}" id="amLienApk" onclick="this.select()">
                    <button type="button" class="btn btn-sm" onclick="var c=document.getElementById('amLienApk');c.select();navigator.clipboard&&navigator.clipboard.writeText(c.value);this.textContent='Copié ✓'">Copier</button>
                </span>
            </div>
        @else
            <p class="hint">Fichier APK absent du serveur (<code>public/{{ \App\Http\Controllers\Admin\AppCommerciauxController::APK }}</code>).</p>
        @endif
        <form method="post" action="{{ route('admin.app-commerciaux.store') }}" class="am-form" style="margin-top:12px">
            @csrf
            <label>Commercial
                <select name="commercial_id" required>
                    <option value="">Choisir…</option>
                    @foreach ($commerciaux as $c)
                        @php $a = $acces[$c->id] ?? null; @endphp
                        <option value="{{ $c->id }}" @disabled($a && $a->tete_de_pont_id !== $tdp->id)>{{ $c->nom }}{{ $c->numero ? ' · ' . fpdv($c->numero) : '' }}{{ $a ? ($a->tete_de_pont_id === $tdp->id ? ' (a déjà un accès)' : ' (accès chez ' . $a->teteDePont?->nom . ')') : '' }}</option>
                    @endforeach
                </select>
            </label>
            <label>Code PIN (4 chiffres)<input name="pin" inputmode="numeric" maxlength="4" pattern="\d{4}" placeholder="vide = au hasard" style="width:150px" autocomplete="off"></label>
            <button type="submit" class="btn btn-primary">Donner l'accès</button>
        </form>
    </div>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Commercial</th><th>Téléphone</th><th>État</th><th>Dernier contact</th><th style="text-align:right">Actions</th></tr></thead>
            <tbody>
            @php $miens = $acces->where('tete_de_pont_id', $tdp->id)->sortBy(fn ($a) => $a->commercial?->nom); @endphp
            @forelse ($miens as $a)
                <tr>
                    <td><strong>{{ $a->commercial?->nom }}</strong> <span class="cell-sub" style="display:inline">{{ fpdv($a->commercial?->numero) }}</span></td>
                    <td>{{ $a->appareil ?: '—' }}</td>
                    <td>
                        @if ($a->estBloque())<span class="badge badge-danger">Bloqué (3 codes faux)</span>
                        @elseif (!$a->pin_hash)<span class="badge badge-muted">Sans PIN</span>
                        @else<span class="badge badge-ok">Actif</span>@endif
                    </td>
                    <td>{{ $a->dernier_contact_le ? $a->dernier_contact_le->locale('fr')->diffForHumans() : 'jamais connecté' }}</td>
                    <td style="text-align:right;white-space:nowrap">
                        <form method="post" action="{{ route('admin.app-commerciaux.pin', $a) }}" class="inline-form">@csrf<button type="submit" class="btn-link">Nouveau PIN</button></form>
                        <form method="post" action="{{ route('admin.app-commerciaux.fichier', $a) }}" class="inline-form"
                              onsubmit="return confirm('Créer un nouveau fichier de configuration pour {{ addslashes((string) $a->commercial?->nom) }} ? L\'ancien téléphone ne pourra plus envoyer de demandes.')">@csrf<button type="submit" class="btn-link">Nouveau fichier</button></form>
                        <form method="post" action="{{ route('admin.app-commerciaux.destroy', $a) }}" class="inline-form"
                              onsubmit="return confirm('Retirer l\'accès de {{ addslashes((string) $a->commercial?->nom) }} ? Ses demandes déjà envoyées sont conservées.')">@csrf @method('DELETE')<button type="submit" class="btn-link danger">Retirer</button></form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-cell">Aucun commercial n'a encore accès à l'application pour {{ $tdp->nom }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif
</section>
@endsection
