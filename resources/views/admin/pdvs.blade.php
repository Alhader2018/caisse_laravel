@extends('layouts.app')
@section('title', 'Annuaire PDV')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <form method="post" action="{{ route('admin.pdvs.store') }}" style="margin-bottom:14px">
        @csrf
        <div class="form-grid-3">
            <div class="field"><label for="pNumero">Numéro du PDV (8 chiffres)</label><input id="pNumero" name="numero" type="text" inputmode="numeric" maxlength="11" placeholder="Ex. 77 12 34 56" required value="{{ old('numero', $editing ? fpdv($editing->numero) : '') }}" @readonly($editing)></div>
            <div class="field"><label for="pResp">Responsable</label><input id="pResp" name="responsable" type="text" maxlength="160" placeholder="Ex. Moussa Coulibaly" value="{{ old('responsable', $editing?->responsable) }}"></div>
            <div class="field"><label for="pTel">Téléphone</label><input id="pTel" name="telephone" type="text" maxlength="40" placeholder="Facultatif (ex. 76 12 34 56)" value="{{ old('telephone', $editing?->telephone) }}"></div>
        </div>
        <div class="field" style="margin-top:8px"><label for="pNotes">Notes</label><input id="pNotes" name="notes" type="text" maxlength="1000" placeholder="Ex. Hamdallaye ACI, Kalaban Coura…" value="{{ old('notes', $editing?->notes) }}"></div>
        <div class="form-actions">
            <input type="hidden" name="actif" value="1">
            <button type="submit" class="btn btn-primary btn-sm">Enregistrer le PDV</button>
            @if ($editing)<a class="btn btn-sm" href="{{ route('admin.pdvs') }}">Nouveau</a>@endif
            <label class="btn btn-sm" style="cursor:pointer">
                Importer l'annuaire (Excel / CSV)
                <input id="pdvImport" type="file" accept=".xlsx,.xls,.csv,.tsv,.txt" style="display:none">
            </label>
            <span id="pdvImportResult" class="hint" style="margin:0" role="status"></span>
        </div>
        <p class="hint" style="margin:6px 0 0">
            Ici : fichier <strong>une ligne par PDV</strong> (numéro, responsable, téléphone).
            Fichier <strong>une colonne par commercial</strong> (nom et numéro du commercial en 1<sup>re</sup> ligne, ses PDV en dessous) :
            <a href="{{ route('admin.portefeuilles') }}">Portefeuilles › Mise à jour portefeuille</a> — annuaire et commerciaux mis à jour ensemble, après un aperçu.
            Les numéros de l'annuaire déterminent aussi les SMS affichés dans « SMS reçus ».
        </p>
    </form>

    <form method="get" action="{{ route('admin.pdvs') }}" class="field" style="margin-bottom:8px">
        <input name="q" type="search" value="{{ $q }}" placeholder="Rechercher un PDV ou responsable… ({{ $total }} PDV)">
    </form>
    <div class="table-wrap">
        <table>
            <thead><tr><th>PDV</th><th>Responsable</th><th>Téléphone</th><th>Commercial</th><th></th></tr></thead>
            <tbody>
            @forelse ($pdvs as $p)
                <tr>
                    <td><strong>{{ fpdv($p->numero) }}</strong>@if ($p->notes)<span class="cell-sub">{{ $p->notes }}</span>@endif</td>
                    <td>{{ $p->responsable ?: '—' }}</td>
                    <td>{{ $p->telephone ?: '—' }}</td>
                    <td>
                        @if ($p->commercial)
                            <a class="btn-link" href="{{ route('admin.portefeuilles', ['ouvert' => $p->commercial_id]) }}">{{ $p->commercial->nom }}</a>
                        @else
                            <span class="hint" style="margin:0">—</span>
                        @endif
                    </td>
                    <td class="cell-actions"><a class="btn-link" href="{{ route('admin.pdvs', ['edit' => $p->numero, 'q' => $q]) }}">Modifier</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-cell">Aucun PDV.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $pdvs->links() }}
</section>
@endsection

@push('scripts')
<script>window.PDV_IMPORT = @json(['lignesUrl' => route('admin.pdvs.import'), 'portefeuillesUrl' => route('admin.portefeuilles')]);</script>
<script type="module" src="{{ asset('js/pdv-import.js') }}?v=32"></script>
@endpush
