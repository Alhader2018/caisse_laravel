<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#000000">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="csrf-refresh-url" content="{{ route('csrf.refresh') }}">
    <title>Connexion · Caisse UV de la tête de pont</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('icons/icon.svg') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=41">
</head>
<body>
<section class="auth-screen">
    <div class="auth-card">
        @php($logoSociete = \App\Support\Societe::logoUrl())
        <div class="auth-logo">
            @if ($logoSociete)
                <img src="{{ $logoSociete }}" alt="{{ \App\Support\Societe::nom() ?: 'Logo' }}" style="object-fit:contain;background:#fff">
            @else
                <img src="{{ asset('icons/icon.svg') }}" alt="Caisse UV">
            @endif
            <div>
                <h1>{{ \App\Support\Societe::nom() ?: 'Caisse UV de la tête de pont' }}</h1>
                @if (\App\Support\Societe::nom())<p style="margin:0;font-weight:600">Caisse UV de la tête de pont</p>@endif
                <p>Registre partagé · Connexion internet requise</p>
            </div>
        </div>

        @if ($errors->any())
            <div class="auth-error">{{ $errors->first() }}</div>
        @endif

        <form method="post" action="{{ route('login.post') }}">
            @csrf
            <div class="field" style="margin-bottom:12px">
                <label for="loginUsername">Identifiant</label>
                <input id="loginUsername" name="username" type="text" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" placeholder="ex. admin, tdp ou agent" required autofocus>
            </div>
            <div class="field" style="margin-bottom:12px">
                <label for="loginPassword">Mot de passe</label>
                <input id="loginPassword" name="password" type="password" autocomplete="current-password" required>
            </div>
            <p class="hint" style="margin:0 0 14px">Sur un appareil partagé, pensez à cliquer sur « Quitter » en fin de journée.</p>
            <button type="submit" class="btn btn-primary" style="width:100%;height:44px">Se connecter au registre partagé</button>
        </form>
        <p class="hint" style="margin-top:12px;text-align:center">Chaque saisie est enregistrée directement sur le serveur.</p>
    </div>
</section>
<script src="{{ asset('js/jeton.js') }}?v=1"></script>
</body>
</html>
