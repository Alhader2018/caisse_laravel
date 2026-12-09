<?php

namespace App\Providers;

use App\Models\Demande;
use App\Models\Operation;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Route;
use Illuminate\Database\QueryException;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CaisseService::class);
    }

    public function boot(): void
    {
        Paginator::defaultView('partials.pagination');
        Paginator::defaultSimpleView('partials.pagination');

        // Relais SMS : 300 requêtes/min par jeton (un téléphone qui vide sa file après une coupure
        // ne doit pas être freiné, ni gêner les autres téléphones partageant la même IP opérateur).
        RateLimiter::for('sms-relais', function (Request $request) {
            $jeton = (string) $request->bearerToken();
            return Limit::perMinute(300)->by($jeton !== '' ? 'jeton:' . hash('sha256', $jeton) : 'ip:' . $request->ip());
        });

        // Application mobile des commerciaux : 10 essais de code PIN par minute et par téléphone
        // (le blocage après 3 codes faux est géré par la caisse), 120 requêtes par minute ensuite.
        RateLimiter::for('commercial-connexion', function (Request $request) {
            $jeton = (string) $request->bearerToken();
            return Limit::perMinute(10)->by($jeton !== '' ? 'cm:' . hash('sha256', $jeton) : 'cm-ip:' . $request->ip());
        });
        // Activation par SMS : 10 demandes par minute et par adresse IP, 6 par heure et par numéro.
        RateLimiter::for('commercial-activation', function (Request $request) {
            $numero = preg_replace('/\D/', '', (string) $request->input('telephone', ''));
            return [
                Limit::perMinute(10)->by('ca-ip:' . $request->ip()),
                Limit::perHour(10)->by('ca-num:' . substr((string) $numero, -8) . ':' . $request->path()),
            ];
        });
        RateLimiter::for('commercial-mobile', function (Request $request) {
            $jeton = (string) $request->bearerToken();
            return Limit::perMinute(120)->by($jeton !== '' ? 'cms:' . hash('sha256', $jeton) : 'cms-ip:' . $request->ip());
        });

        // Données communes à toutes les pages connectées : contexte, onglets, état de la session.
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();
            if (!$user) {
                return;
            }
            $tdp = Context::tdp($user);
            $open = $tdp ? app(CaisseService::class)->openSession($tdp->id) : null;
            $todaySession = $tdp ? app(CaisseService::class)->sessionForDay($tdp->id, CaisseService::today()) : null;
            $pending = $open && $user->canManage()
                ? Operation::where('session_caisse_id', $open->id)->where('statut', 'en_attente')->count()
                : 0;
            // Table absente (migration pas encore lancée sur le serveur) : badge à 0 plutôt qu'une page en erreur
            try {
                $demandesEnAttente = $tdp && $user->canManage()
                    ? Demande::where('tete_de_pont_id', $tdp->id)->where('statut', 'en_attente')->count()
                    : 0;
            } catch (QueryException) {
                $demandesEnAttente = 0;
            }

            // Onglets choisis dans Paramètres › Mon menu ; l'onglet de la page affichée reste visible
            // (page ouverte par un lien) pour que l'utilisateur sache où il se trouve.
            $visibles = $user->ongletsVisibles();
            $tabs = [];
            foreach (Caisse::tabsForRole($user->role) as $key) {
                $courant = request()->routeIs($key, $key . '.*');
                if (!in_array($key, $visibles, true) && !$courant) {
                    continue;
                }
                // Cache de routes d'une ancienne version : onglet masqué au lieu de « Route [...] not defined »
                if (!Route::has($key)) {
                    continue;
                }
                $tabs[] = ['route' => $key, 'label' => Caisse::ONGLETS[$key], 'count' => match ($key) { 'validation' => $pending, 'demandes' => $demandesEnAttente, default => 0 }];
            }

            $view->with([
                'authUser' => $user,
                'ctxTdps' => Context::tdps($user),
                'ctxTdp' => $tdp,
                'ctxJournee' => Context::journee($user),
                'ctxOpen' => $open,
                'ctxStale' => app(CaisseService::class)->isStale($open),
                'ctxTodaySession' => $todaySession,
                'navTabs' => $tabs,
                'roleTabs' => Caisse::tabsForRole($user->role),
            ]);
        });
    }
}
