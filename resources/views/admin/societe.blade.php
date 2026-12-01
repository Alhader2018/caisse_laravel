@extends('layouts.app')
@section('title', 'Société')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <form method="post" action="{{ route('admin.societe.update') }}" enctype="multipart/form-data" class="societe-form">
        @csrf
        <p class="hint" style="margin:0 0 14px">
            Le nom et le logo de la société apparaissent dans l'en-tête de l'application, sur la page de connexion
            et sur les tickets de caisse de toutes les têtes de pont (la mise en page du ticket se règle dans « Ticket de caisse »).
        </p>

        <div class="field" style="max-width:480px">
            <label for="societeNom">Nom de la société</label>
            <input id="societeNom" name="nom" type="text" maxlength="120" placeholder="Ex. SYDRACI DISTRIBUTION" value="{{ old('nom', $nom) }}">
        </div>

        <div class="societe-logo">
            <div class="societe-logo-apercu" id="logoApercu">
                @if ($logoUrl)
                    <img src="{{ $logoUrl }}" alt="Logo actuel">
                @else
                    <span class="hint" style="margin:0">Aucun logo</span>
                @endif
            </div>
            <div class="field" style="flex:1;min-width:240px">
                <label for="societeLogo">{{ $logoUrl ? 'Remplacer le logo' : 'Logo' }}</label>
                <input id="societeLogo" name="logo" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
                <span class="hint" style="margin:4px 0 0">PNG, JPG, GIF ou WebP · {{ $maxKo }} Ko au maximum.
                    Pour le ticket, un logo simple et contrasté (noir sur fond blanc ou transparent) s'imprime le mieux : l'imprimante ticket n'imprime qu'en noir.</span>
                @if ($logoUrl)
                    <label class="checkbox-row" style="margin-top:8px"><input type="checkbox" name="supprimer_logo" value="1"> Supprimer le logo</label>
                @endif
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
            <a class="btn btn-sm" href="{{ route('admin.ticket') }}">Mise en page du ticket →</a>
        </div>
    </form>
</section>
<style>
    .societe-logo { display:flex; flex-wrap:wrap; gap:16px; align-items:flex-start; margin-top:14px; }
    .societe-logo-apercu { width:180px; height:120px; border:1px dashed var(--border); border-radius:var(--radius-sm); display:flex; align-items:center; justify-content:center; background:#fff; padding:8px; }
    .societe-logo-apercu img { max-width:100%; max-height:100%; object-fit:contain; }
</style>
<script>
(function () {
  // Aperçu immédiat du logo choisi, avant l'enregistrement
  var input = document.getElementById('societeLogo');
  var box = document.getElementById('logoApercu');
  input.addEventListener('change', function () {
    var f = input.files[0];
    if (!f) return;
    var img = document.createElement('img');
    img.alt = 'Nouveau logo';
    img.src = URL.createObjectURL(f);
    box.innerHTML = '';
    box.appendChild(img);
  });
})();
</script>
@endsection
