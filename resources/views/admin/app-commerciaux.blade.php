@extends('layouts.app')
@section('title', 'App commerciaux')
@section('content')
@include('partials.settings-tabs')
<style>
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
    <div class="session-action-card" style="margin-bottom:16px">
        <h3 style="margin:0 0 8px">Application mobile des commerciaux ({{ $tdp->nom }})</h3>
        <ol class="am-etapes">
            <li>Installez l'application <strong>SYDRACI</strong> sur le téléphone du commercial (lien ci-dessous, à ouvrir depuis le téléphone ;
                si Android demande l'autorisation « Installer des applications inconnues », l'accepter pour le navigateur ou WhatsApp).</li>
            <li>Ci-dessous, donnez l'accès au commercial avec <strong>son numéro de téléphone</strong> (celui qui recevra le code par SMS).</li>
            <li>À la première ouverture, le commercial tape ce numéro, reçoit un <strong>code d'activation par SMS</strong> et choisit lui-même son <strong>code PIN</strong> à 4 chiffres.
                Ensuite, seul le code PIN est demandé. Après 3 codes faux, l'application se bloque : revenez ici et cliquez sur « Réinitialiser » (de même pour un PIN oublié ou un nouveau téléphone).</li>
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
                <select name="commercial_id" required onchange="var o=this.options[this.selectedIndex];document.getElementById('amTel').value=o.dataset.tel||''">
                    <option value="">Choisir…</option>
                    @foreach ($commerciaux as $c)
                        @php $a = $acces[$c->id] ?? null; @endphp
                        <option value="{{ $c->id }}" data-tel="{{ $a?->telephone ?: ($c->telephone ?: $c->numero) }}" @selected(old('commercial_id') == $c->id) @disabled($a && $a->tete_de_pont_id !== $tdp->id)>{{ $c->nom }}{{ $c->numero ? ' · ' . fpdv($c->numero) : '' }}{{ $a ? ($a->tete_de_pont_id === $tdp->id ? ' (a déjà un accès)' : ' (accès chez ' . $a->teteDePont?->nom . ')') : '' }}</option>
                    @endforeach
                </select>
            </label>
            <label>Téléphone du commercial (reçoit le code SMS)<input name="telephone" id="amTel" value="{{ old('telephone') }}" inputmode="tel" maxlength="20" placeholder="91 96 84 66" required style="width:190px" autocomplete="off"></label>
            <button type="submit" class="btn btn-primary">Donner l'accès</button>
        </form>
    </div>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Commercial</th><th>Numéro (SMS)</th><th>Téléphone</th><th>État</th><th>Dernier contact</th><th style="text-align:right">Actions</th></tr></thead>
            <tbody>
            @php $miens = $acces->where('tete_de_pont_id', $tdp->id)->sortBy(fn ($a) => $a->commercial?->nom); @endphp
            @forelse ($miens as $a)
                <tr>
                    <td><strong>{{ $a->commercial?->nom }}</strong> <span class="cell-sub" style="display:inline">{{ fpdv($a->commercial?->numero) }}</span></td>
                    <td>{{ $a->telephone ? fpdv($a->telephone) : '—' }}</td>
                    <td>{{ $a->appareil ?: '—' }}</td>
                    <td>
                        @if ($a->estBloque())<span class="badge badge-danger">Bloqué (3 codes faux)</span>
                        @elseif (!$a->estActive())<span class="badge badge-muted">En attente d'activation</span>
                        @else<span class="badge badge-ok">Actif</span>@endif
                    </td>
                    <td>{{ $a->dernier_contact_le ? $a->dernier_contact_le->locale('fr')->diffForHumans() : 'jamais connecté' }}</td>
                    <td style="text-align:right;white-space:nowrap">
                        <form method="post" action="{{ route('admin.app-commerciaux.reinitialiser', $a) }}" class="inline-form"
                              onsubmit="return confirm('Réinitialiser l\'application de {{ addslashes((string) $a->commercial?->nom) }} ? Il devra refaire l\'activation par SMS et choisir un nouveau code PIN.')">@csrf<button type="submit" class="btn-link">Réinitialiser</button></form>
                        <form method="post" action="{{ route('admin.app-commerciaux.destroy', $a) }}" class="inline-form"
                              onsubmit="return confirm('Retirer l\'accès de {{ addslashes((string) $a->commercial?->nom) }} ? Ses demandes déjà envoyées sont conservées.')">@csrf @method('DELETE')<button type="submit" class="btn-link danger">Retirer</button></form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-cell">Aucun commercial n'a encore accès à l'application pour {{ $tdp->nom }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif
</section>
@endsection
