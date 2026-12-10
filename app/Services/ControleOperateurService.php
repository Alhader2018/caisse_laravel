<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Demande;
use App\Models\Pdv;
use App\Models\Reclamation;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contrôle du lendemain : les demandes des commerciaux d'une journée sont comparées au relevé de l'opérateur
 * (fichier Excel importé par l'administrateur, lu dans le navigateur ; seules les transactions arrivent ici).
 *
 *  - conforme : même PDV, même sens (achat = débit, retrait = crédit), même montant ;
 *  - ecart    : même PDV et même sens, montant différent ;
 *  - absente  : aucune transaction de ce PDV dans ce sens.
 * Une demande validée en écart ou absente ouvre une réclamation au nom du commercial (une seule, même si l'on réimporte).
 */
class ControleOperateurService
{
    public const STATUTS = [
        'conforme' => ['label' => 'Conforme', 'badge' => 'ok'],
        'ecart' => ['label' => 'Écart de montant', 'badge' => 'danger'],
        'absente' => ['label' => 'Absente du relevé', 'badge' => 'danger'],
    ];

    /**
     * Rapprochement pur (sans base) : chaque transaction ne sert qu'une fois ; à égalité, la plus proche dans le temps.
     *
     * @param  Collection<int, Demande>  $demandes
     * @param  array<int, array{pdv:string, montant:int, type:string, heure:string, reference:string}>  $lignes
     * @return array{resultats: array<int, array{statut:string, ligne:?array}>, restantes: array<int, array>}
     */
    public static function rapprocher(Collection $demandes, array $lignes): array
    {
        $utilisees = [];
        $resultats = [];
        $ordre = $demandes->sortBy(fn (Demande $d) => $d->heure . '-' . str_pad((string) $d->id, 10, '0', STR_PAD_LEFT))->values();

        $chercher = function (Demande $d, bool $memeMontant) use ($lignes, &$utilisees): ?int {
            $meilleur = null;
            $distance = PHP_INT_MAX;
            foreach ($lignes as $i => $l) {
                if (isset($utilisees[$i]) || $l['pdv'] !== $d->pdv_numero || $l['type'] !== $d->type) {
                    continue;
                }
                if ($memeMontant !== ($l['montant'] === (int) $d->montant)) {
                    continue;
                }
                $e = self::ecartMinutes($d->heure, $l['heure']);
                if ($e < $distance) {
                    [$meilleur, $distance] = [$i, $e];
                }
            }
            return $meilleur;
        };

        // 1. Montant identique d'abord (pour toutes les demandes), 2. puis même PDV et même sens : écart
        foreach ([true, false] as $memeMontant) {
            foreach ($ordre as $d) {
                if (isset($resultats[$d->id])) {
                    continue;
                }
                $i = $chercher($d, $memeMontant);
                if ($i !== null) {
                    $utilisees[$i] = true;
                    $resultats[$d->id] = ['statut' => $memeMontant ? 'conforme' : 'ecart', 'ligne' => $lignes[$i]];
                }
            }
        }
        foreach ($ordre as $d) {
            $resultats[$d->id] ??= ['statut' => 'absente', 'ligne' => null];
        }

        $restantes = array_values(array_filter($lignes, fn ($l, $i) => !isset($utilisees[$i]), ARRAY_FILTER_USE_BOTH));
        return ['resultats' => $resultats, 'restantes' => $restantes];
    }

    /** Applique le rapprochement à la journée : enregistre le contrôle sur chaque demande et ouvre les réclamations. */
    public function appliquer(TeteDePont $tdp, string $journee, array $lignes, User $par, string $fichier = ''): array
    {
        return DB::transaction(function () use ($tdp, $journee, $lignes, $par, $fichier) {
            $demandes = Demande::with('commercial', 'reclamation')->where('tete_de_pont_id', $tdp->id)
                ->where('journee', $journee)->where('statut', '!=', 'rejetee')->whereIn('type', ['achat', 'retrait'])->lockForUpdate()->get();
            ['resultats' => $resultats, 'restantes' => $restantes] = self::rapprocher($demandes, $lignes);

            $compte = ['conforme' => 0, 'ecart' => 0, 'absente' => 0, 'reclamations' => 0];
            foreach ($demandes as $d) {
                $r = $resultats[$d->id];
                $compte[$r['statut']]++;
                $d->forceFill([
                    'controle_statut' => $r['statut'],
                    'montant_operateur' => $r['ligne']['montant'] ?? null,
                    'reference_operateur' => $r['ligne'] ? mb_substr($r['ligne']['reference'], 0, 120) : null,
                    'heure_operateur' => $r['ligne']['heure'] ?? null,
                    'controle_le' => now(),
                    'controle_par' => $par->id,
                ]);
                $rec = $d->reclamation;
                if ($r['statut'] === 'conforme') {
                    // Réimport corrigé : la réclamation ouverte par un contrôle précédent est close
                    if ($rec && $rec->isActive()) {
                        $rec->forceFill(['statut' => 'resolue', 'resolution_note' => 'Conforme au relevé opérateur réimporté le ' . now()->format('d/m/Y H:i') . '.', 'resolved_by' => $par->id, 'resolved_at' => now()])->save();
                    }
                } elseif ($d->statut === 'validee' && !($rec && $rec->isActive())) {
                    $rec = $this->ouvrirReclamation($tdp, $d, $r, $par);
                    $d->reclamation_id = $rec->id;
                    $compte['reclamations']++;
                }
                $d->save();
            }

            // Transactions du relevé sur des PDV des commerciaux, sans demande : à vérifier (opération hors application ?)
            $pdvCommerciaux = Pdv::whereIn('numero', array_unique(array_column($restantes, 'pdv')))->whereNotNull('commercial_id')
                ->with('commercial')->get()->keyBy('numero');
            $sansDemande = array_values(array_map(fn ($l) => $l + ['commercial' => $pdvCommerciaux[$l['pdv']]->commercial?->nom],
                array_filter($restantes, fn ($l) => isset($pdvCommerciaux[$l['pdv']]))));

            AuditLog::record($par, 'demande.controle', 'tete_de_pont', $tdp->id,
                "Contrôle opérateur des demandes du {$journee} ({$tdp->nom})" . ($fichier !== '' ? " · fichier {$fichier}" : '')
                . " : {$compte['conforme']} conforme(s), {$compte['ecart']} écart(s), {$compte['absente']} absente(s), {$compte['reclamations']} réclamation(s) ouverte(s)",
                ['lignes' => count($lignes)], $tdp->id);

            return $compte + ['demandes' => $demandes->count(), 'lignes' => count($lignes), 'sans_demande' => $sansDemande];
        });
    }

    private function ouvrirReclamation(TeteDePont $tdp, Demande $d, array $r, User $par): Reclamation
    {
        $operateur = (int) ($r['ligne']['montant'] ?? 0);
        $type = Demande::TYPES[$d->type];
        $nom = (string) $d->commercial?->nom;
        $description = $r['statut'] === 'ecart'
            ? "Demande {$d->reference} de {$nom} (application) : {$type} de " . fcfa($d->montant) . ' déclaré, ' . fcfa($operateur) . ' au relevé opérateur.'
            : "Demande {$d->reference} de {$nom} (application) : {$type} de " . fcfa($d->montant) . " introuvable dans le relevé opérateur du {$d->journee->format('d/m/Y')}.";
        $rec = Reclamation::create([
            'numero_dossier' => 'REC-' . str_replace('-', '', $d->journee->format('Y-m-d')) . '-' . strtoupper(Str::random(4)),
            'tete_de_pont_id' => $tdp->id,
            'journee' => $d->journee->format('Y-m-d'),
            'pdv_numero' => $d->pdv_numero,
            'contact_nom' => mb_substr($nom !== '' ? "CI {$nom}" : $d->nom_contact, 0, 160),
            'categorie' => $r['statut'] === 'ecart' ? 'ecart_montant' : ($d->type === 'retrait' ? 'retour_non_confirme' : 'autre'),
            'montant_declare' => (int) $d->montant,
            'montant_operateur' => $operateur,
            'ecart' => (int) $d->montant - $operateur,
            'reference_op' => mb_substr((string) ($r['ligne']['reference'] ?? $d->reference), 0, 120),
            'description' => $description,
            'statut' => 'ouverte',
            'created_by' => $par->id,
        ]);
        AuditLog::record($par, 'reclamation.create', 'reclamation', $rec->id, "Réclamation {$rec->numero_dossier} ouverte par le contrôle opérateur : {$description}", [], $tdp->id);
        return $rec;
    }

    private static function ecartMinutes(string $a, string $b): int
    {
        $m = fn (string $h) => preg_match('/^(\d{1,2}):(\d{2})/', $h, $x) ? (int) $x[1] * 60 + (int) $x[2] : null;
        $ma = $m($a);
        $mb = $m($b);
        return ($ma === null || $mb === null) ? 10_000 : abs($ma - $mb);
    }
}
