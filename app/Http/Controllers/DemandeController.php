<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Commercial;
use App\Models\Demande;
use App\Models\Pdv;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use App\Support\XlsxWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Page « Demandes » : demandes d'achat UV et de retrait envoyées par les commerciaux depuis l'application mobile.
 * Filtre par date, commercial, type et numéro ; totaux par commercial ; tableau des numéros chargés ou retirés
 * (colonnes Achat et Retrait). La tête de pont (ou l'admin) valide ou rejette ; les autres rôles consultent.
 */
class DemandeController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_if($tdp && !$user->canAccessTdp($tdp->id), 403);
        $f = $this->filtres($request);

        $base = Demande::query()->where('tete_de_pont_id', $tdp?->id ?? 0)->where('journee', $f['date']);
        $filtrer = function (Builder $q) use ($f, $base) {
            if ($f['type'] !== '') {
                $q->where('type', $f['type']);
            }
            if ($f['q'] !== '') {
                $q->where('pdv_numero', 'like', '%' . $f['q'] . '%');
            }
            return $q;
        };

        // Par commercial : sans le filtre « commercial », pour comparer les commerciaux entre eux
        $parCommercial = $filtrer((clone $base))->with('commercial')->get()
            ->groupBy('commercial_id')
            ->map(function ($l) {
                $ok = $l->where('statut', '!=', 'rejetee');
                return [
                    'commercial' => $l->first()->commercial,
                    'nombre' => $l->count(),
                    'achat' => (int) $ok->where('type', 'achat')->sum('montant'),
                    'retrait' => (int) $ok->where('type', 'retrait')->sum('montant'),
                    'versement' => (int) $ok->where('type', 'versement')->sum('montant'),
                    'en_attente' => $l->where('statut', 'en_attente')->count(),
                ];
            })
            ->sortByDesc(fn ($g) => $g['achat'] + $g['retrait'] + $g['versement'])->values();

        $q = $filtrer(clone $base);
        if ($f['commercial'] > 0) {
            $q->where('commercial_id', $f['commercial']);
        }
        $liste = $q->with('commercial', 'traitePar')->orderByDesc('heure')->orderByDesc('id')->get();
        $valides = $liste->where('statut', '!=', 'rejetee');

        // PDV hors du portefeuille du commercial demandeur : signalé (erreur de numéro possible)
        $portefeuilles = Pdv::whereIn('numero', $liste->pluck('pdv_numero')->unique())->pluck('commercial_id', 'numero');

        return view('demandes.index', [
            'tdp' => $tdp,
            'f' => $f,
            'liste' => $liste,
            'parCommercial' => $parCommercial,
            'totaux' => [
                'nombre' => $liste->count(),
                'achat' => (int) $valides->where('type', 'achat')->sum('montant'),
                'retrait' => (int) $valides->where('type', 'retrait')->sum('montant'),
                'versement' => (int) $valides->where('type', 'versement')->sum('montant'),
                'en_attente' => $liste->where('statut', 'en_attente')->count(),
            ],
            'portefeuilles' => $portefeuilles,
            'commerciaux' => Commercial::whereIn('id', Demande::where('tete_de_pont_id', $tdp?->id ?? 0)->select('commercial_id')->distinct())->orderBy('nom')->get(),
            'peutTraiter' => $user->canManage(),
            'estAujourdhui' => $f['date'] === CaisseService::today(),
        ]);
    }

    public function valider(Request $request, Demande $demande)
    {
        $this->verifier($request, $demande);
        $demande->forceFill(['statut' => 'validee', 'traite_par' => $request->user()->id, 'traite_le' => now(), 'motif_rejet' => null])->save();
        AuditLog::record($request->user(), 'demande.valider', 'demande', $demande->id, "Demande {$demande->reference} validée ({$demande->commercial?->nom}, " . Demande::TYPES[$demande->type] . ' ' . fcfa($demande->montant) . ($demande->pdv_numero !== '' ? ", PDV {$demande->pdv_numero}" : '') . ')', [], $demande->tete_de_pont_id);
        return back()->with('success', "Demande {$demande->reference} validée.");
    }

    public function rejeter(Request $request, Demande $demande)
    {
        $this->verifier($request, $demande);
        $motif = trim((string) $request->validate(['motif' => ['nullable', 'string', 'max:200']])['motif'] ?? '');
        $demande->forceFill(['statut' => 'rejetee', 'traite_par' => $request->user()->id, 'traite_le' => now(), 'motif_rejet' => $motif !== '' ? $motif : null])->save();
        AuditLog::record($request->user(), 'demande.rejeter', 'demande', $demande->id, "Demande {$demande->reference} rejetée" . ($motif !== '' ? " : {$motif}" : ''), [], $demande->tete_de_pont_id);
        return back()->with('success', "Demande {$demande->reference} rejetée.");
    }

    /** Export Excel des demandes du jour affichées (mêmes filtres que la page). */
    public function export(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_unless($tdp && $user->canAccessTdp($tdp->id), 403);
        $f = $this->filtres($request);
        $q = Demande::with('commercial')->where('tete_de_pont_id', $tdp->id)->where('journee', $f['date']);
        if ($f['type'] !== '') {
            $q->where('type', $f['type']);
        }
        if ($f['q'] !== '') {
            $q->where('pdv_numero', 'like', '%' . $f['q'] . '%');
        }
        if ($f['commercial'] > 0) {
            $q->where('commercial_id', $f['commercial']);
        }
        $liste = $q->orderBy('heure')->orderBy('id')->get();
        $titres = ['Date', 'Heure', 'Numéro PDV', 'Nom du contact', 'Commercial', 'N° commercial', 'Achat', 'Retrait', 'Versement', 'Référence', 'Statut', 'SMS'];
        $lignes = $liste->map(fn (Demande $d) => [
            $d->journee->format('d/m/Y'), $d->heure, $d->pdv_numero, $d->nom_contact, (string) $d->commercial?->nom, (string) $d->commercial?->numero,
            $d->type === 'achat' ? $d->montant : '', $d->type === 'retrait' ? $d->montant : '', $d->type === 'versement' ? $d->montant : '', $d->reference,
            Demande::STATUTS[$d->statut]['label'] ?? $d->statut, Demande::SMS_STATUTS[$d->sms_statut] ?? $d->sms_statut,
        ]);
        $nom = 'demandes-' . $f['date'];
        if (!XlsxWriter::disponible()) {
            return response()->streamDownload(function () use ($titres, $lignes) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                Caisse::csv($out, $titres);
                foreach ($lignes as $l) {
                    Caisse::csv($out, $l);
                }
                fclose($out);
            }, $nom . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $x = (new XlsxWriter('Demandes'))->colonne('Date', 'texte', 12)->colonne('Heure', 'texte', 8)->colonne('Numéro PDV', 'texte', 14)
            ->colonne('Nom du contact', 'texte', 24)->colonne('Commercial', 'texte', 20)->colonne('N° commercial', 'texte', 14)
            ->colonne('Achat', 'nombre', 14)->colonne('Retrait', 'nombre', 14)->colonne('Versement', 'nombre', 14)->colonne('Référence', 'texte', 14)
            ->colonne('Statut', 'texte', 12)->colonne('SMS', 'texte', 18);
        foreach ($lignes as $l) {
            $x->ligne($l);
        }
        return response()->download($x->enregistrer(), $nom . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function filtres(Request $request): array
    {
        $date = (string) $request->query('date', '');
        return [
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : CaisseService::today(),
            'commercial' => (int) $request->query('commercial', 0),
            'type' => in_array($request->query('type'), ['achat', 'retrait', 'versement'], true) ? (string) $request->query('type') : '',
            'q' => substr((string) preg_replace('/\D/', '', (string) $request->query('q', '')), 0, 8),
        ];
    }

    private function verifier(Request $request, Demande $demande): void
    {
        $user = $request->user();
        abort_unless($user->canAccessTdp($demande->tete_de_pont_id), 404);
        $tdp = Context::tdp($user);
        abort_unless($tdp && $tdp->id === $demande->tete_de_pont_id, 404);
        if ($demande->statut !== 'en_attente') {
            abort(back()->with('error', "La demande {$demande->reference} a déjà été traitée."));
        }
    }
}
