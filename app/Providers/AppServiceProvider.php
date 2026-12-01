<?php

namespace App\Providers;

use App\Models\Operation;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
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

            // Onglets choisis dans Paramètres › Mon menu ; l'onglet de la page affichée reste visible
            // (page ouverte par un lien) pour que l'utilisateur sache où il se trouve.
            $visibles = $user->ongletsVisibles();
            $tabs = [];
            foreach (Caisse::tabsForRole($user->role) as $key) {
                $courant = request()->routeIs($key, $key . '.*');
                if (!in_array($key, $visibles, true) && !$courant) {
                    continue;
                }
                $tabs[] = ['route' => $key, 'label' => Caisse::ONGLETS[$key], 'count' => $key === 'validation' ? $pending : 0];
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
