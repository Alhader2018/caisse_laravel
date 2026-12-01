<?php

namespace App\Http\Controllers;

use App\Models\Operation;
use App\Models\TeteDePont;
use App\Services\CaisseService;
use App\Services\ReportService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;

class SaisieController extends Controller
{
    public function index(Request $request, CaisseService $caisse, ReportService $reports)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $session = $tdp ? $caisse->openSession($tdp->id) : null;

        $editing = null;
        if ($request->filled('edit')) {
            $editing = Operation::with('session')->find((int) $request->query('edit'));
            if (!$editing || !$user->canAccessTdp((int) $editing->tete_de_pont_id)) {
                return redirect()->route('saisie')->with('error', 'Opération introuvable.');
            }
            if (!$editing->session?->isOpen()) {
                return redirect()->route('journal')->with('error', 'Opération verrouillée : sa session est clôturée. Saisissez une opération de correction.');
            }
            if ($user->isAgent() && $editing->statut !== 'en_attente') {
                return redirect()->route('journal')->with('error', 'Opération déjà traitée par la tête de pont : modification impossible.');
            }
        }

        $ops = $session
            ? $session->operations()->with(['createdBy', 'pdv'])->orderByDesc('id')->get()
            : collect();

        $summary = $session ? $caisse->summary($session, $ops) : null;
        $available = $session ? $caisse->available($session, $user->isAgent(), $editing?->id) : null;

        // Préremplissage (ex. depuis le rapprochement opérateur)
        $prefill = $editing ? [
            'tile' => Caisse::tileKey($editing->type_op, $editing->reglement),
            'pdv_numero' => $editing->pdv_numero, 'montant' => $editing->montant, 'compte_libelle' => $editing->compte_libelle,
            'heure' => $editing->heure, 'reference_op' => $editing->reference_op, 'commentaire' => $editing->commentaire,
        ] : [
            'tile' => Caisse::tileKey((string) $request->query('type_op', 'achat_uv'), (string) $request->query('reglement', 'especes')),
            'pdv_numero' => Caisse::digits($request->query('pdv')), 'montant' => Caisse::parseMontant($request->query('montant')),
            'compte_libelle' => (string) $request->query('compte', ''), 'heure' => (string) $request->query('heure', ''),
            'reference_op' => (string) $request->query('ref', ''), 'commentaire' => (string) $request->query('commentaire', ''),
        ];
        if (old('tile')) {
            $prefill['tile'] = (string) old('tile');
        } elseif (session('last_tile') && !$editing && !$request->has('type_op')) {
            $prefill['tile'] = (string) session('last_tile');
        }

        // Types d'opération autorisés à l'agent par sa tête de pont (Paramètres › Écran de saisie).
        // En modification, le type d'origine reste affiché (il peut être conservé) ; sinon, une tuile non autorisée
        // (dernière utilisée, préremplissage depuis un SMS…) est remplacée par la première tuile autorisée.
        $tuiles = $user->tuilesSaisie();
        if (!in_array($prefill['tile'], $tuiles, true)) {
            $origine = $editing ? Caisse::tileKey($editing->type_op, $editing->reglement) : null;
            if ($origine && $prefill['tile'] === $origine) {
                $tuiles[] = $origine;
            } else {
                $prefill['tile'] = $tuiles[0];
            }
        }

        $otherTdps =TeteDePont::where('actif', true)->when($tdp, fn ($q) => $q->whereKeyNot($tdp->id))->orderBy('nom')->get();

        return view('saisie.index', [
            'tdp' => $tdp,
            'session' => $session,
            'stale' => $caisse->isStale($session),
            'todaySession' => $tdp ? $caisse->sessionForDay($tdp->id, CaisseService::today()) : null,
            'ops' => $ops,
            'summary' => $summary,
            'available' => $available,
            'editing' => $editing,
            'prefill' => $prefill,
            'tuiles' => $tuiles,
            // Interface simplifiée choisie par la tête de pont ; une modification garde l'interface complète
            // (motif, heure, référence…)
            'interfaceSimple' => $tdp?->saisieSimple() && !$editing,
            'otherTdps' => $otherTdps,
            'clientData' => [
                'tiles' => Caisse::TILES,
                'available' => $available,
                'isAgent' => $user->isAgent(),
                'editingId' => $editing?->id,
                'editingMontant' => $editing?->montant,
                'editingPdv' => $editing?->pdv_numero,
                'montantEleve' => Caisse::montantEleve(),
                'petitMontant' => [Caisse::PETIT_MONTANT_MIN, Caisse::PETIT_MONTANT_MAX],
                'dayOps' => $ops->where('statut', '<>', 'annulee')->map(fn ($o) => [
                    'id' => $o->id, 'type_op' => $o->type_op, 'reglement' => $o->reglement,
                    'pdv_numero' => (string) $o->pdv_numero, 'montant' => $o->montant, 'heure' => $o->heure,
                ])->values(),
                'debts' => $tdp ? $reports->debtIndex($user->isScoped() ? $tdp->id : null) : [],
                'tdpNumbers' => TeteDePont::where('numero', '<>', '')->get(['id', 'nom', 'numero'])->map(fn ($t) => ['id' => $t->id, 'nom' => $t->nom, 'numero' => $t->numero])->values(),
                'pdvLookupUrl' => route('pdvs.lookup'),
            ],
        ]);
    }
}
