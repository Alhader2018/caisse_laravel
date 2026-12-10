<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Demande;
use App\Services\ControleOperateurService;
use App\Support\Context;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Demandes › Contrôle opérateur (administrateur uniquement) : le lendemain, l'admin importe le relevé Excel
 * de l'opérateur ; le fichier est lu dans le navigateur, seules les transactions (PDV, montant, sens, heure,
 * référence) sont envoyées ici et comparées aux demandes des commerciaux de la journée.
 */
class ControleOperateurController extends Controller
{
    public function index(Request $request): View
    {
        $tdp = Context::tdp($request->user());
        $journee = $this->journee((string) $request->query('date', ''));
        $liste = Demande::with('commercial', 'reclamation')->where('tete_de_pont_id', $tdp?->id ?? 0)
            ->where('journee', $journee)->whereIn('type', ['achat', 'retrait'])->orderBy('heure')->orderBy('id')->get(); // les versements (espèces) ne sont pas sur le relevé opérateur
        $comptees = $liste->where('statut', '!=', 'rejetee');

        return view('demandes.controle', [
            'tdp' => $tdp,
            'journee' => $journee,
            'liste' => $liste,
            'controle' => $comptees->whereNotNull('controle_statut')->sortByDesc('controle_le')->first(),
            'compte' => collect(['conforme', 'ecart', 'absente'])->mapWithKeys(fn ($s) => [$s => $comptees->where('controle_statut', $s)->count()]),
            'totaux' => [
                'achat' => (int) $comptees->where('type', 'achat')->sum('montant'),
                'retrait' => (int) $comptees->where('type', 'retrait')->sum('montant'),
                'achat_op' => (int) $comptees->where('type', 'achat')->sum('montant_operateur'),
                'retrait_op' => (int) $comptees->where('type', 'retrait')->sum('montant_operateur'),
            ],
        ]);
    }

    public function importer(Request $request, ControleOperateurService $service): JsonResponse
    {
        $tdp = Context::tdp($request->user());
        if (!$tdp) {
            return response()->json(['ok' => false, 'error' => 'Choisissez d’abord la tête de pont en haut de la page.'], 422);
        }
        $v = Validator::make($request->all(), [
            'journee' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fichier' => ['nullable', 'string', 'max:200'],
            'lignes' => ['present', 'array', 'max:20000'],
            'lignes.*.pdv' => ['required', 'string', 'max:20'],
            'lignes.*.montant' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'lignes.*.type' => ['required', 'in:achat,retrait'],
            'lignes.*.heure' => ['nullable', 'string', 'max:8'],
            'lignes.*.reference' => ['nullable', 'string', 'max:120'],
        ], [
            'journee.*' => 'Journée invalide.',
            'lignes.max' => 'Fichier trop grand : 20 000 transactions au plus.',
            'lignes.*' => 'Transactions du fichier illisibles : vérifiez qu’il s’agit bien du relevé de l’opérateur.',
        ]);
        if ($v->fails()) {
            return response()->json(['ok' => false, 'error' => $v->errors()->first()], 422);
        }
        $d = $v->validated();
        $lignes = array_map(fn ($l) => [
            'pdv' => substr((string) preg_replace('/\D/', '', $l['pdv']), -8),
            'montant' => (int) $l['montant'],
            'type' => $l['type'],
            'heure' => preg_match('/^\d{1,2}:\d{2}/', (string) ($l['heure'] ?? ''), $m) ? str_pad($m[0], 5, '0', STR_PAD_LEFT) : '',
            'reference' => trim((string) ($l['reference'] ?? '')),
        ], $d['lignes']);

        $r = $service->appliquer($tdp, $d['journee'], $lignes, $request->user(), (string) ($d['fichier'] ?? ''));
        $request->session()->flash('controle_sans_demande', $r['sans_demande']);
        $request->session()->flash('success', "Contrôle du " . Carbon::parse($d['journee'])->format('d/m/Y') . " : {$r['conforme']} conforme(s), {$r['ecart']} écart(s), {$r['absente']} absente(s)"
            . ($r['reclamations'] ? ", {$r['reclamations']} réclamation(s) ouverte(s)." : '.'));
        return response()->json(['ok' => true] + $r);
    }

    /** Par défaut : la veille (le relevé de l'opérateur arrive le lendemain). */
    private function journee(string $v): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) && $v <= now()->toDateString() ? $v : now()->subDay()->toDateString();
    }
}
