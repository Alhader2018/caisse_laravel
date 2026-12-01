@extends('layouts.app')
@section('title', 'Mon menu')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')
    <form method="post" action="{{ route('account.simplifier.update') }}">
        @csrf @method('PUT')
        <p class="hint" style="margin:0 0 12px">
            Cochez les onglets à garder dans <strong>votre</strong> menu ; décochez ceux dont vous ne vous servez pas.
            Ce réglage ne concerne que votre compte et ne retire aucun droit : une page masquée reste accessible par un lien.
        </p>
        @php $coches = old('onglets', $visibles); @endphp
        <div style="display:flex;flex-direction:column;gap:10px">
            @foreach ($onglets as $cle)
                <label class="checkbox-row">
                    <input type="checkbox" name="onglets[]" value="{{ $cle }}" @checked(in_array($cle, $coches, true))>
                    {{ \App\Support\Caisse::ONGLETS[$cle] }}
                </label>
            @endforeach
        </div>
        <p class="hint" style="margin:12px 0 0">
            Page d'accueil à la connexion : <strong>{{ \App\Support\Caisse::ONGLETS[$accueil] }}</strong>
            (si son onglet est masqué, la caisse ouvre le premier onglet affiché).
        </p>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary btn-sm">Enregistrer mon menu</button>
            <button type="button" class="btn btn-sm" onclick="this.form.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = true; })">Tout cocher</button>
        </div>
    </form>
</section>
@endsection
