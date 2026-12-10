@extends('layouts.app')
@section('title', 'Portefeuilles')
@section('content')
@php $isAdmin = auth()->user()->isAdmin(); @endphp
<section class="tab-panel">
    @include('partials.settings-tabs')

    <div class="pf-stats">
        <div class="pf-stat"><span>Commerciaux actifs</span><strong>{{ $stats['commerciaux'] }}</strong></div>
        <div class="pf-stat"><span>PDV rattachés</span><strong>{{ number_format($stats['rattaches'], 0, ',', ' ') }}</strong></div>
        <div class="pf-stat {{ $orphansCount ? 'pf-stat-warn' : '' }}"><span>PDV sans commercial</span><strong>{{ number_format($orphansCount, 0, ',', ' ') }}</strong></div>
    </div>

    <div class="pf-grid">
        {{-- Ajout / modification d'un commercial --}}
        <form method="post" action="{{ route('admin.portefeuilles.commercial') }}" class="pf-card">
            @csrf
            <h3>{{ $editing ? 'Modifier le commercial' : 'Nouveau commercial' }}</h3>
            @if ($editing)<input type="hidden" name="id" value="{{ $editing->id }}">@endif
            <div class="field"><label for="cNom">Nom et prénom</label><input id="cNom" name="nom" type="text" maxlength="160" required placeholder="Ex. Moussa Traoré" value="{{ old('nom', $editing?->nom) }}"></div>
            <div class="form-grid-2">
                <div class="field"><label for="cNum">Numéro CI (8 chiffres)</label><input id="cNum" name="numero" type="text" inputmode="numeric" maxlength="11" placeholder="Facultatif" value="{{ old('numero', $editing?->numero ? fpdv($editing->numero) : '') }}"></div>
                <div class="field"><label for="cTel">Numéro privé (connexion à l’application)</label><input id="cTel" name="telephone" type="text" inputmode="tel" maxlength="40" placeholder="Facultatif" value="{{ old('telephone', $editing?->telephone) }}"></div>
            </div>
            <label class="checkbox-row" style="margin-top:8px"><input type="hidden" name="actif" value="0"><input type="checkbox" name="actif" value="1" @checked(old('actif', $editing?->actif ?? true))> Commercial actif</label>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
                @if ($editing)<a class="btn btn-sm" href="{{ route('admin.portefeuilles') }}">Nouveau</a>@endif
            </div>
        </form>

        {{-- Mise à jour portefeuille (import) --}}
        <div class="pf-card">
            <h3>Mise à jour portefeuille</h3>
            @if ($isAdmin)
                <p class="hint" style="margin:0 0 8px">Fichier Excel ou CSV : <strong>une colonne par commercial</strong> (nom, éventuellement suivi de son numéro), et en dessous les numéros des PDV de son portefeuille. Le format « deux colonnes » (PDV · Commercial) est aussi accepté.</p>
                <label class="btn btn-sm" style="cursor:pointer">
                    Choisir le fichier du portefeuille…
                    <input id="pfFile" type="file" accept=".xlsx,.csv,.tsv,.txt" style="display:none">
                </label>
                <span id="pfStatus" class="hint" style="margin:0 0 0 8px" role="status"></span>
            @else
                <p class="hint" style="margin:0">La mise à jour du portefeuille par fichier est réservée à l'administrateur. Vous pouvez rattacher ou retirer des PDV un par un ci-dessous.</p>
            @endif
        </div>
    </div>

    @if ($isAdmin)
        <div id="pfPreview" class="pf-preview" hidden></div>
    @endif

    <form method="get" action="{{ route('admin.portefeuilles') }}" class="field" style="margin:14px 0 8px">
        <input name="q" type="search" value="{{ $q }}" placeholder="Rechercher un commercial, un numéro de PDV ou un responsable…">
    </form>

    <div class="pf-list">
        @forelse ($commerciaux as $c)
            <details class="pf-item {{ $c->actif ? '' : 'pf-inactive' }}" @if ($openId === $c->id || ($q !== '' && $commerciaux->count() <= 3)) open @endif>
                <summary>
                    <span class="pf-name">{{ $c->nom }}</span>
                    @if ($c->numero)<span class="pf-num">{{ fpdv($c->numero) }}</span>@endif
                    @if ($c->telephone)<span class="pf-num">☎ {{ $c->telephone }}</span>@endif
                    @unless ($c->actif)<span class="badge badge-muted">Inactif</span>@endunless
                    <span class="pf-count">{{ $c->pdvs_count }} PDV</span>
                </summary>
                <div class="pf-body">
                    <div class="pf-body-actions">
                        <form method="post" action="{{ route('admin.portefeuilles.attach', $c) }}" class="pf-attach">
                            @csrf
                            <input name="numero" type="text" inputmode="numeric" maxlength="11" placeholder="N° PDV à rattacher" required>
                            <button type="submit" class="btn btn-sm btn-primary">Rattacher</button>
                        </form>
                        <a class="btn btn-sm" href="{{ route('admin.portefeuilles', ['edit' => $c->id]) }}">Modifier le commercial</a>
                    </div>
                    @if ($c->pdvs->isEmpty())
                        <p class="hint" style="margin:6px 0 0">Aucun PDV dans ce portefeuille.</p>
                    @else
                        <div class="pf-pdvs">
                            @foreach ($c->pdvs as $p)
                                <div class="pf-pdv {{ $p->actif ? '' : 'pf-inactive' }}">
                                    <div><strong>{{ fpdv($p->numero) }}</strong><span>{{ $p->responsable ?: '—' }}</span></div>
                                    <form method="post" action="{{ route('admin.portefeuilles.detach', $p) }}" onsubmit="return confirm('Retirer le PDV {{ fpdv($p->numero) }} du portefeuille de {{ addslashes($c->nom) }} ?')">
                                        @csrf<button type="submit" class="pf-remove" title="Retirer du portefeuille" aria-label="Retirer {{ fpdv($p->numero) }}">×</button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </details>
        @empty
            <div class="vcards-empty"><strong>{{ $q !== '' ? 'Aucun résultat.' : 'Aucun commercial pour le moment.' }}</strong>
                @if ($q === '')<span class="hint" style="margin:0">Ajoutez un commercial ci-dessus ou importez le fichier du portefeuille.</span>@endif
            </div>
        @endforelse

        @if ($orphansCount && $q === '')
            <details class="pf-item pf-orphans">
                <summary>
                    <span class="pf-name">PDV sans commercial</span>
                    <span class="pf-count">{{ number_format($orphansCount, 0, ',', ' ') }} PDV</span>
                </summary>
                <div class="pf-body">
                    <div class="pf-pdvs">
                        @foreach ($orphans as $p)
                            <div class="pf-pdv"><div><strong>{{ fpdv($p->numero) }}</strong><span>{{ $p->responsable ?: '—' }}</span></div></div>
                        @endforeach
                    </div>
                    @if ($orphansCount > $orphans->count())<p class="hint">… et {{ $orphansCount - $orphans->count() }} autres.</p>@endif
                </div>
            </details>
        @endif
    </div>
</section>
@endsection

@if ($isAdmin)
@push('scripts')
<script>
window.PORTEFEUILLE = {
  previewUrl: @json(route('admin.portefeuilles.preview')),
  applyUrl: @json(route('admin.portefeuilles.apply')),
};
</script>
<script type="module" src="{{ asset('js/portefeuille-import.js') }}?v=2"></script>
@endpush
@endif
