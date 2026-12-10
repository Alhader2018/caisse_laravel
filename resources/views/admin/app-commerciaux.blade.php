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
    .am-blocs { display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:14px; margin-top:14px; }
    .am-bloc { border:1px solid var(--border); border-radius:var(--radius-sm); padding:12px 14px; }
    .am-bloc h4 { margin:0 0 8px; }
    .am-edit td { background:var(--primary-soft); }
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
            <li>Ci-dessous, ajoutez le commercial avec ses <strong>deux numéros</strong> : son <strong>numéro CI</strong> (repris dans les SMS de demande)
                et son <strong>numéro privé</strong>, qui reçoit le code par SMS et sert à la connexion.</li>
            <li>À la première ouverture, le commercial tape son numéro privé, reçoit un <strong>code d'activation par SMS</strong> et choisit lui-même son <strong>code PIN</strong> à 4 chiffres.
                Ensuite, seul le code PIN est demandé. Après 3 codes faux, l'application se bloque : revenez ici et cliquez sur « Réinitialiser » (de même pour un PIN oublié ou un nouveau téléphone).</li>
            <li>Ses demandes d'achat UV et de retrait arrivent dans l'onglet <a href="{{ route('demandes') }}">Demandes</a>@if ($smsDemandesActif), et un SMS est envoyé au {{ fpdv($smsDemandesNumero ?: $tdp->numero) }}@else ; aucun SMS n'est envoyé (réglage ci-dessous)@endif (API Orange SMS{{ $smsPret ? '' : ' : non configurée ou coupée, aucun SMS ne part' }}@if (!$smsPret && auth()->user()->isAdmin()) — <a href="{{ route('admin.sms-orange') }}">Paramètres › SMS Orange</a>@endif).</li>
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
        <div class="am-bloc" style="margin-top:14px">
            <h4>SMS à la tête de pont après chaque demande</h4>
            <form method="post" action="{{ route('admin.app-commerciaux.sms-demandes') }}" class="am-form">
                @csrf @method('PUT')
                <label style="flex-direction:row;align-items:center;gap:6px"><input type="hidden" name="sms_actif" value="0"><input type="checkbox" name="sms_actif" value="1" @checked(old('sms_actif', $smsDemandesActif ? '1' : '0') === '1')> Recevoir un SMS à chaque demande</label>
                <label>Numéro qui reçoit les SMS<input name="sms_numero" value="{{ old('sms_numero', $smsDemandesNumero) }}" inputmode="tel" maxlength="20" placeholder="{{ $tdp->numero ? fpdv($tdp->numero) : '76 12 34 56' }}" style="width:170px" autocomplete="off"></label>
                <button type="submit" class="btn">Enregistrer</button>
            </form>
            <p class="hint" style="margin:6px 0 0">Laissez le numéro vide pour utiliser celui de la tête de pont{{ $tdp->numero ? ' (' . fpdv($tdp->numero) . ')' : '' }}. Le SMS indique le type (achat UV ou retrait), le PDV, le montant et le commercial.</p>
        </div>
        <div class="am-blocs">
            <div class="am-bloc">
                <h4>Nouveau commercial</h4>
                <form method="post" action="{{ route('admin.app-commerciaux.ajouter') }}" class="am-form">
                    @csrf
                    <label>Nom et prénom<input name="nom" value="{{ old('nom') }}" maxlength="160" required placeholder="Ex. Moussa Traoré" style="width:200px"></label>
                    <label>Numéro CI<input name="numero" value="{{ old('numero') }}" inputmode="tel" maxlength="20" required placeholder="91 96 84 66" style="width:140px" autocomplete="off"></label>
                    <label>Numéro privé (connexion)<input name="telephone" value="{{ old('telephone') }}" inputmode="tel" maxlength="20" required placeholder="76 12 34 56" style="width:160px" autocomplete="off"></label>
                    <button type="submit" class="btn btn-primary">Ajouter et donner l'accès</button>
                </form>
            </div>
            <div class="am-bloc">
                <h4>Commercial déjà enregistré</h4>
                <form method="post" action="{{ route('admin.app-commerciaux.store') }}" class="am-form">
                    @csrf
                    <label>Commercial
                        <select name="commercial_id" required onchange="var o=this.options[this.selectedIndex];document.getElementById('amTel').value=o.dataset.tel||''">
                            <option value="">Choisir…</option>
                            @foreach ($commerciaux as $c)
                                @php $a = $acces[$c->id] ?? null; @endphp
                                <option value="{{ $c->id }}" data-tel="{{ $c->numeroPrive() }}" @selected(old('commercial_id') == $c->id) @disabled($a && $a->tete_de_pont_id !== $tdp->id)>{{ $c->nom }}{{ $c->numero ? ' · CI ' . fpdv($c->numero) : '' }}{{ $a ? ($a->tete_de_pont_id === $tdp->id ? ' (a déjà un accès)' : ' (accès chez ' . $a->teteDePont?->nom . ')') : '' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Numéro privé (connexion)<input name="telephone" id="amTel" value="{{ old('commercial_id') ? old('telephone') : '' }}" inputmode="tel" maxlength="20" placeholder="76 12 34 56" required style="width:160px" autocomplete="off"></label>
                    <button type="submit" class="btn">Donner l'accès</button>
                </form>
            </div>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Commercial</th><th>Numéro CI</th><th>Numéro privé (connexion)</th><th>Téléphone</th><th>État</th><th>Dernier contact</th><th style="text-align:right">Actions</th></tr></thead>
            <tbody>
            @php $miens = $acces->where('tete_de_pont_id', $tdp->id)->sortBy(fn ($a) => $a->commercial?->nom); @endphp
            @forelse ($miens as $a)
                <tr>
                    <td><strong>{{ $a->commercial?->nom }}</strong></td>
                    <td>{{ $a->commercial?->numero ? fpdv($a->commercial->numero) : '—' }}</td>
                    <td>{{ $a->telephone ? fpdv($a->telephone) : '—' }}</td>
                    <td>{{ $a->appareil ?: '—' }}</td>
                    <td>
                        @if ($a->estBloque())<span class="badge badge-danger">Bloqué (3 codes faux)</span>
                        @elseif (!$a->estActive())<span class="badge badge-muted">En attente d'activation</span>
                        @else<span class="badge badge-ok">Actif</span>@endif
                    </td>
                    <td>{{ $a->dernier_contact_le ? $a->dernier_contact_le->locale('fr')->diffForHumans() : 'jamais connecté' }}</td>
                    <td style="text-align:right;white-space:nowrap">
                        <button type="button" class="btn-link" aria-expanded="false"
                                onclick="var r=this.closest('tr').nextElementSibling;r.hidden=!r.hidden;this.setAttribute('aria-expanded',String(!r.hidden))">Modifier</button>
                        <form method="post" action="{{ route('admin.app-commerciaux.reinitialiser', $a) }}" class="inline-form"
                              onsubmit="return confirm('Réinitialiser l\'application de {{ addslashes((string) $a->commercial?->nom) }} ? Il devra refaire l\'activation par SMS et choisir un nouveau code PIN.')">@csrf<button type="submit" class="btn-link">Réinitialiser</button></form>
                        <form method="post" action="{{ route('admin.app-commerciaux.destroy', $a) }}" class="inline-form"
                              onsubmit="return confirm('Retirer l\'accès de {{ addslashes((string) $a->commercial?->nom) }} ? Ses demandes déjà envoyées sont conservées.')">@csrf @method('DELETE')<button type="submit" class="btn-link danger">Retirer</button></form>
                    </td>
                </tr>
                <tr class="am-edit" hidden>
                    <td colspan="7">
                        <form method="post" action="{{ route('admin.app-commerciaux.modifier', $a) }}" class="am-form">
                            @csrf @method('PUT')
                            <label>Nom et prénom<input name="nom" value="{{ $a->commercial?->nom }}" maxlength="160" required style="width:200px"></label>
                            <label>Numéro CI<input name="numero" value="{{ $a->commercial?->numero }}" inputmode="tel" maxlength="20" required style="width:140px" autocomplete="off"></label>
                            <label>Numéro privé (connexion)<input name="telephone" value="{{ $a->telephone ?: $a->commercial?->numeroPrive() }}" inputmode="tel" maxlength="20" required style="width:160px" autocomplete="off"></label>
                            <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
                            <span class="hint" style="margin:0">Changer le numéro privé oblige à refaire l'activation par SMS.</span>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty-cell">Aucun commercial n'a encore accès à l'application pour {{ $tdp->nom }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif
</section>
@endsection
