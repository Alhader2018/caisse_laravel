<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TeteDePont;
use App\Models\User;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Paramètres › Écran de saisie : la tête de pont (ou l'admin, tête de pont choisie en haut) décide,
 * pour chacun de ses agents, quels types d'opération il peut saisir et envoyer en validation
 * (onglet « Validation »). Les autres tuiles n'apparaissent pas sur l'écran de Saisie de l'agent
 * et le serveur refuse ces types pour lui.
 */
class AgentsSaisieController extends Controller
{
    public function index(Request $request): View
    {
        $tdp = $this->tdp($request);
        $agents = $tdp
            ? User::where('role', 'agent_saisie')->where('tete_de_pont_id', $tdp->id)->orderByDesc('actif')->orderBy('nom')->get()
            : collect();

        return view('admin.agents', ['tdp' => $tdp, 'agents' => $agents]);
    }

    /** Choix de l'écran de Saisie pour toute la tête de pont (elle-même et ses agents). */
    public function updateInterface(Request $request)
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404);
        $data = $request->validate([
            'saisie_interface' => ['required', Rule::in(array_keys(TeteDePont::INTERFACES_SAISIE))],
        ]);
        $tdp->update($data);
        $libelle = TeteDePont::INTERFACES_SAISIE[$data['saisie_interface']];
        AuditLog::record($request->user(), 'tdp.saisie_interface', 'tete_de_pont', $tdp->id, "Écran de Saisie de {$tdp->label()} : {$libelle}", [], $tdp->id);
        return redirect()->route('admin.agents')->with('success', "Écran de Saisie : {$libelle}.");
    }

    public function update(Request $request, User $agent)
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp && $agent->isAgent() && (int) $agent->tete_de_pont_id === $tdp->id, 404);

        $toutes = array_keys(Caisse::TILES);
        $data = $request->validate([
            'tuiles'   => ['required', 'array', 'min:1'],
            'tuiles.*' => ['string', Rule::in($toutes)],
        ], [
            'tuiles.required' => "Laissez au moins un type d'opération à l'agent.",
            'tuiles.min'      => "Laissez au moins un type d'opération à l'agent.",
        ]);
        $masquees = array_values(array_diff($toutes, $data['tuiles']));
        $agent->update(['tuiles_masquees' => $masquees ?: null]);

        $permis = array_map(fn ($k) => Caisse::TILES[$k]['title'] . (Caisse::TILES[$k]['subtitle'] !== '' ? ' (' . Caisse::TILES[$k]['subtitle'] . ')' : ''), $agent->tuilesSaisie());
        AuditLog::record($request->user(), 'agent.types_operation', 'user', $agent->id,
            "Types d'opération autorisés pour l'agent {$agent->nom} : " . ($masquees ? implode(', ', $permis) : 'tous'), [], $tdp->id);

        return redirect()->route('admin.agents')->with('success', $masquees
            ? "{$agent->nom} : " . count($permis) . " type(s) d'opération autorisé(s)."
            : "{$agent->nom} : tous les types d'opération sont autorisés.");
    }

    private function tdp(Request $request): ?TeteDePont
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_if($tdp && !$user->canAccessTdp($tdp->id), 403);
        return $tdp;
    }
}
