<?php

namespace App\Http\Controllers;

use App\Exceptions\CaisseException;
use App\Models\AuditLog;
use App\Models\SessionCaisse;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

class SessionController extends Controller
{
    public function __construct(private CaisseService $caisse)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $today = CaisseService::today();

        $open = $tdp ? $this->caisse->openSession($tdp->id) : null;
        $todaySession = $tdp ? $this->caisse->sessionForDay($tdp->id, $today) : null;
        $prev = $tdp ? $this->caisse->previousClosedSession($tdp->id, $today) : null;
        $openSummary = $open ? $this->caisse->summary($open) : null;
        $pendingCount = $open ? $open->operations()->where('statut', 'en_attente')->count() : 0;

        $scope = $request->query('scope') === 'day' ? 'day' : 'all';
        $history = $tdp
            ? SessionCaisse::with(['openedBy', 'closedBy'])->where('tete_de_pont_id', $tdp->id)
                ->when($scope === 'day', fn ($q) => $q->whereDate('journee', Context::journee($user)))
                ->orderByDesc('journee')->paginate(31)->withQueryString()
            : null;
        $summaries = [];
        foreach ($history ?? [] as $s) {
            $summaries[$s->id] = $this->caisse->summary($s);
        }

        // Seule la dernière session d'une tête de pont peut être vidée (administrateur)
        $derniereId = $tdp && $user->isAdmin()
            ? SessionCaisse::where('tete_de_pont_id', $tdp->id)->orderByDesc('journee')->value('id')
            : null;
        $nbOpsDerniere = $derniereId ? \App\Models\Operation::withTrashed()->where('session_caisse_id', $derniereId)->count() : 0;

        return view('sessions.index', compact('tdp', 'today', 'open', 'todaySession', 'prev', 'openSummary', 'pendingCount', 'history', 'summaries', 'scope', 'derniereId', 'nbOpsDerniere'));
    }

    public function open(Request $request)
    {
        $user = $request->user();
        $tdpId = Context::tdpId($user);
        if (!$tdpId) {
            throw new CaisseException('Aucune tête de pont sélectionnée.');
        }
        $esp = Caisse::parseMontant($request->input('solde_ouv_especes'));
        $uv = Caisse::parseMontant($request->input('solde_ouv_uv'));
        if ($esp === null || $uv === null) {
            throw new CaisseException("Saisissez les soldes d'ouverture espèces et UV (0 si vide).");
        }
        $s = $this->caisse->openSessionFor($user, $tdpId, $esp, $uv, $request->input('motif_report'));
        return redirect()->route('sessions')->with('success', "Session du {$s->journeeIso()} ouverte. Vous pouvez saisir les opérations.");
    }

    public function close(Request $request, SessionCaisse $session)
    {
        $esp = Caisse::parseMontant($request->input('solde_ferm_especes'));
        $uv = Caisse::parseMontant($request->input('solde_ferm_uv'));
        if ($esp === null || $uv === null) {
            throw new CaisseException('Saisissez les espèces comptées et le solde UV opérateur.');
        }
        if (!$request->boolean('confirm')) {
            throw new CaisseException('Cochez la confirmation : la clôture est définitive pour la journée.');
        }
        $s = $this->caisse->closeSession($request->user(), $session, $esp, $uv, $request->input('note'));
        return redirect()->route('sessions')->with('success', "Journée du {$s->journeeIso()} clôturée. Écart espèces : " . Caisse::formatF((int) $s->ecart_especes, true) . '.');
    }

    /**
     * Administrateur : vider une session (toutes ses opérations) pour reprendre la saisie. Confirmation par
     * le mot SUPPRIMER et le mot de passe ; sauvegarde complète de la base juste avant, sans laquelle rien
     * n'est supprimé. Les SMS reçus ne sont pas touchés.
     */
    public function vider(Request $request, SessionCaisse $session)
    {
        $request->validate([
            'confirmation' => ['required', 'string'],
            'password'     => ['required', 'string'],
        ], [
            'confirmation.required' => 'Tapez SUPPRIMER pour confirmer.',
            'password.required'     => 'Votre mot de passe est obligatoire.',
        ]);
        if (trim((string) $request->input('confirmation')) !== 'SUPPRIMER') {
            return back()->withErrors(['confirmation' => 'Tapez exactement SUPPRIMER (en majuscules) pour confirmer.']);
        }
        if (!Hash::check((string) $request->input('password'), $request->user()->password)) {
            return back()->withErrors(['password' => 'Mot de passe incorrect.']);
        }

        @set_time_limit(900);
        $code = Artisan::call('caisse:sauvegarde');
        $sortie = trim(Artisan::output());
        if ($code !== 0) {
            return back()->withErrors(['confirmation' => 'Sauvegarde préalable impossible, rien n\'a été supprimé. ' . $sortie]);
        }
        $sauvegarde = preg_match('/caisse_\d{8}_\d{6}\.\w+\.gz/', $sortie, $m) ? $m[0] : 'faite';

        $res = $this->caisse->viderSession($request->user(), $session);
        $session->loadMissing('teteDePont');
        $msg = "Session du {$session->journeeIso()} ({$session->teteDePont?->nom}) vidée : {$res['operations']} opération(s) supprimée(s)"
            . ($res['rouverte'] ? ', session rouverte' : '')
            . ($res['transferts_effaces'] ? ", {$res['transferts_effaces']} réception(s) en attente supprimée(s) chez l'autre tête de pont" : '')
            . ($res['transferts_conserves'] ? ", {$res['transferts_conserves']} transfert(s) déjà accepté(s) conservé(s) chez l'autre tête de pont" : '')
            . ". SMS conservés. Sauvegarde préalable : {$sauvegarde}.";
        AuditLog::record($request->user(), 'session.vider', 'session', $session->id, $msg, $res + ['sauvegarde' => $sauvegarde], (int) $session->tete_de_pont_id);

        return redirect()->route('sessions')->with('success', $msg);
    }

    public function fiche(Request $request, SessionCaisse $session)
    {
        abort_unless($request->user()->canAccessTdp((int) $session->tete_de_pont_id), 403);
        $session->load(['teteDePont', 'openedBy', 'closedBy']);
        $ops = $session->operations()->with('pdv')->where('statut', 'validee')->orderBy('heure')->orderBy('id')->get();
        $summary = $this->caisse->summary($session, $ops);
        return view('sessions.fiche', compact('session', 'ops', 'summary'));
    }
}
