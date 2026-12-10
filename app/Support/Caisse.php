<?php

namespace App\Support;

/**
 * Règles métier pures de la caisse UV (aucun accès base).
 * Source unique des effets de chaque opération sur les espèces, le stock UV et la dette PDV.
 */
final class Caisse
{
    public const TYPES = [
        'achat_uv', 'retour_uv', 'annulation_uv', 'reglement_especes',
        'appro_uv', 'envoi_uv', 'depot_caisse', 'apport_caisse',
    ];

    public const REGLEMENTS = ['especes', 'credit', 'reglement_dette', 'banque', 'aucun'];

    public const ROLES = [
        'admin'        => 'Administrateur',
        'tete_de_pont' => 'Tête de pont',
        'agent_saisie' => 'Agent de saisie',
        'consulter'    => 'Consultation',
    ];

    public const OP_STATUTS = [
        'en_attente' => ['label' => 'En attente', 'badge' => 'warn'],
        'validee'    => ['label' => 'Validée', 'badge' => 'ok'],
        'annulee'    => ['label' => 'Annulée', 'badge' => 'danger'],
    ];

    public const REC_CATEGORIES = [
        'retour_non_confirme' => "Retour non confirmé chez l'opérateur",
        'ecart_montant'       => 'Écart de montant (milliers / saisie / opérateur)',
        'erreur_numero_pdv'   => 'Erreur de numéro PDV (1 chiffre / mauvais compte)',
        'doublon'             => 'Doublon / envoi en double',
        'transfert_tdp'       => 'Transfert tête de pont classé en PDV',
        'autre'               => 'Autre réclamation',
    ];

    public const REC_STATUTS = [
        'ouverte'  => ['label' => 'Ouverte', 'badge' => 'danger'],
        'en_cours' => ['label' => 'En cours', 'badge' => 'warn'],
        'resolue'  => ['label' => 'Résolue', 'badge' => 'ok'],
        'rejetee'  => ['label' => 'Rejetée', 'badge' => 'muted'],
    ];

    public const MOTIFS_ANNULATION = [
        'Doublon', 'Erreur de montant', 'Mauvais PDV', 'Opération non reçue', 'Annulée par le PDV',
    ];

    public const QUICK_AMOUNTS = [100000, 200000, 250000, 300000, 500000, 700000, 1000000, 1500000, 2000000, 3000000, 5000000, 10000000];

    /**
     * Garde-fou « montant en milliers » : les agents écrivent souvent 1300 pour 1 300 000 F.
     * Entre ces bornes, le montant doit être confirmé explicitement à la saisie
     * (audit du registre manuel 25–27/11 : 76 retours repris en milliers, 135 M F oubliés).
     */
    public const PETIT_MONTANT_MIN = 100;
    public const PETIT_MONTANT_MAX = 25000;

    /**
     * Écrit une ligne CSV (séparateur « ; ») en neutralisant l'injection de formules :
     * un texte commençant par = + - @ serait exécuté par Excel à l'ouverture.
     */
    public static function csv($out, array $row): void
    {
        $safe = array_map(function ($v) {
            if (is_string($v) && $v !== '' && !is_numeric($v) && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                return "'" . $v;
            }
            return $v;
        }, $row);
        fputcsv($out, $safe, ';');
    }

    /** Au-delà de ce montant (20 M F par défaut, CAISSE_MONTANT_ELEVE), une confirmation est exigée. */
    public static function montantEleve(): int
    {
        return max(1, (int) config('caisse.montant_eleve', 20_000_000));
    }

    public static function isMontantEleve(?int $montant): bool
    {
        return $montant !== null && $montant >= self::montantEleve();
    }

    public static function isPetitMontant(?int $montant): bool
    {
        return $montant !== null && $montant >= self::PETIT_MONTANT_MIN && $montant <= self::PETIT_MONTANT_MAX;
    }

    /**
     * Les 10 tuiles de saisie (2 rangées de 5).
     */
    public const TILES = [
        'achat_uv:especes' => ['row' => 1, 'title' => 'Achat', 'subtitle' => 'payé en espèces', 'accent' => 'green', 'type_op' => 'achat_uv', 'reglement' => 'especes', 'needs_pdv' => true,
            'description' => 'Le PDV achète des UV et paie immédiatement en espèces.',
            'impacts' => [['Caisse +', 'up'], ['Stock UV −', 'down'], ['Dette PDV : inchangée', 'neutral']]],
        'achat_uv:credit' => ['row' => 1, 'title' => 'Achat', 'subtitle' => 'à crédit', 'accent' => 'green', 'type_op' => 'achat_uv', 'reglement' => 'credit', 'needs_pdv' => true,
            'description' => 'Le PDV reçoit des UV sans payer immédiatement (crédit accordé).',
            'impacts' => [['Caisse : inchangée', 'neutral'], ['Stock UV −', 'down'], ['Dette PDV +', 'warn']]],
        'retour_uv:especes' => ['row' => 1, 'title' => 'Retour', 'subtitle' => 'remboursé en espèces', 'accent' => 'red', 'type_op' => 'retour_uv', 'reglement' => 'especes', 'needs_pdv' => true,
            'description' => "Le PDV renvoie des UV à la tête de pont qui lui verse l'équivalent en espèces.",
            'impacts' => [['Caisse −', 'down'], ['Stock UV +', 'up'], ['Dette PDV : inchangée', 'neutral']]],
        'retour_uv:reglement_dette' => ['row' => 1, 'title' => 'Retour', 'subtitle' => 'paiement en UV', 'accent' => 'none', 'type_op' => 'retour_uv', 'reglement' => 'reglement_dette', 'needs_pdv' => true,
            'description' => 'Le PDV renvoie des UV pour rembourser une dette précédente.',
            'impacts' => [['Caisse : inchangée', 'neutral'], ['Stock UV +', 'up'], ['Dette PDV −', 'up']]],
        'annulation_uv:aucun' => ['row' => 1, 'title' => 'Retour', 'subtitle' => 'annule un doublon', 'accent' => 'none', 'type_op' => 'annulation_uv', 'reglement' => 'aucun', 'needs_pdv' => true,
            'description' => "Annule un envoi d'UV parti en double ou renversé par l'opérateur.",
            'impacts' => [['Caisse : inchangée', 'neutral'], ['Stock UV +', 'up'], ['Dette PDV −', 'up']]],
        'reglement_especes:especes' => ['row' => 2, 'title' => 'Dette encaissée', 'subtitle' => '', 'accent' => 'none', 'type_op' => 'reglement_especes', 'reglement' => 'especes', 'needs_pdv' => true,
            'description' => 'Le PDV paie en espèces pour solder tout ou partie de sa dette.',
            'impacts' => [['Caisse +', 'up'], ['Stock UV : inchangé', 'neutral'], ['Dette PDV −', 'up']]],
        'appro_uv:banque' => ['row' => 2, 'title' => "Réception d'UV", 'subtitle' => '', 'accent' => 'none', 'type_op' => 'appro_uv', 'reglement' => 'banque', 'needs_pdv' => false,
            'compte_label' => 'Origine / compte', 'compte_placeholder' => 'Ex. Opérateur, TDP-02…', 'default_compte' => 'Opérateur / Autre TDP',
            'description' => "Approvisionnement du stock d'UV reçu de l'opérateur, la banque ou une autre tête de pont.",
            'impacts' => [['Caisse : inchangée', 'neutral'], ['Stock UV +', 'up']]],
        'envoi_uv:banque' => ['row' => 2, 'title' => "Envoi d'UV", 'subtitle' => '', 'accent' => 'none', 'type_op' => 'envoi_uv', 'reglement' => 'banque', 'needs_pdv' => false,
            'compte_label' => 'Destination / compte', 'compte_placeholder' => 'Ex. TDP-02, Opérateur…', 'default_compte' => 'Autre TDP / Opérateur',
            'description' => "Transfert d'UV sortant vers une autre tête de pont ou l'opérateur (hors vente PDV).",
            'impacts' => [['Caisse : inchangée', 'neutral'], ['Stock UV −', 'down']]],
        'depot_caisse:especes' => ['row' => 2, 'title' => 'Sortie de caisse', 'subtitle' => '', 'accent' => 'none', 'type_op' => 'depot_caisse', 'reglement' => 'especes', 'needs_pdv' => false,
            'compte_label' => 'Compte / motif', 'compte_placeholder' => 'Ex. Versement banque, frais…', 'default_compte' => 'Banque / Versement',
            'description' => 'Espèces sorties du tiroir (versement banque, remise caisse centrale, frais).',
            'impacts' => [['Caisse −', 'down'], ['Stock UV : inchangé', 'neutral']]],
        'apport_caisse:especes' => ['row' => 2, 'title' => 'Entrée de caisse', 'subtitle' => '', 'accent' => 'none', 'type_op' => 'apport_caisse', 'reglement' => 'especes', 'needs_pdv' => false,
            'compte_label' => 'Origine / compte', 'compte_placeholder' => 'Ex. Retrait banque, caisse centrale…', 'default_compte' => 'Banque / Apport',
            'description' => 'Espèces ajoutées dans la caisse en cours de journée (retrait banque, apport).',
            'impacts' => [['Caisse +', 'up'], ['Stock UV : inchangé', 'neutral']]],
    ];

    public const SHORT_LABELS = [
        'achat_uv' => 'Achat', 'retour_uv' => 'Retour', 'annulation_uv' => 'Retour doublon',
        'reglement_especes' => 'Dette encaissée', 'appro_uv' => "Réception d'UV", 'envoi_uv' => "Envoi d'UV",
        'depot_caisse' => 'Sortie de caisse', 'apport_caisse' => 'Entrée de caisse',
    ];

    /** Types d'opérations qui font bouger le compte UV chez l'opérateur (rapprochement). */
    public const UV_TYPES = ['achat_uv', 'retour_uv', 'annulation_uv', 'appro_uv', 'envoi_uv'];

    public static function tileKey(string $type, string $reglement): string
    {
        $key = "{$type}:{$reglement}";
        if (isset(self::TILES[$key])) {
            return $key;
        }
        foreach (self::TILES as $k => $t) {
            if ($t['type_op'] === $type) {
                return $k;
            }
        }
        return 'achat_uv:especes';
    }

    public static function isValidCombination(string $type, string $reglement): bool
    {
        return isset(self::TILES["{$type}:{$reglement}"]);
    }

    public static function needsPdv(string $type): bool
    {
        return in_array($type, ['achat_uv', 'retour_uv', 'annulation_uv', 'reglement_especes'], true);
    }

    public static function shortLabel(string $type): string
    {
        return self::SHORT_LABELS[$type] ?? $type;
    }

    public static function fullLabel(string $type, string $reglement): string
    {
        $t = self::TILES[self::tileKey($type, $reglement)];
        return $t['subtitle'] !== '' ? "{$t['title']} ({$t['subtitle']})" : $t['title'];
    }

    public static function reglementLabel(string $type, string $reglement): string
    {
        return match (true) {
            $type === 'achat_uv' && $reglement === 'especes' => 'Payé en espèces',
            $type === 'achat_uv' && $reglement === 'credit' => 'À crédit',
            $type === 'retour_uv' && $reglement === 'especes' => 'Remboursé en espèces',
            $type === 'retour_uv' && $reglement === 'reglement_dette' => 'Paiement en UV',
            $type === 'annulation_uv' => 'Annule un doublon',
            in_array($type, ['appro_uv', 'envoi_uv'], true) => 'UV / Transfert',
            default => 'Espèces',
        };
    }

    public static function reglementBadge(string $type, string $reglement): string
    {
        return match (true) {
            $reglement === 'credit' => 'warn',
            $type === 'annulation_uv' => 'danger',
            $reglement === 'reglement_dette' => 'info',
            default => 'ok',
        };
    }

    /**
     * Effet d'une opération : [delta espèces, delta UV, crédit accordé].
     *
     * @return array{0:int,1:int,2:int}
     */
    public static function deltas(string $type, string $reglement, int $montant): array
    {
        $m = max(0, $montant);
        $caisse = 0;
        $uv = 0;
        $credit = 0;
        switch ($type) {
            case 'achat_uv':
                $uv = -$m;
                if ($reglement === 'especes') {
                    $caisse = $m;
                } elseif ($reglement === 'credit') {
                    $credit = $m;
                }
                break;
            case 'retour_uv':
                $uv = $m;
                if ($reglement === 'especes') {
                    $caisse = -$m;
                }
                break;
            case 'reglement_especes':
            case 'apport_caisse':
                $caisse = $m;
                break;
            case 'annulation_uv':
            case 'appro_uv':
                $uv = $m;
                break;
            case 'envoi_uv':
                $uv = -$m;
                break;
            case 'depot_caisse':
                $caisse = -$m;
                break;
        }
        return [$caisse, $uv, $credit];
    }

    public static function formatF(int|float|null $value, bool $signed = false): string
    {
        $n = (int) round((float) ($value ?? 0));
        $abs = number_format(abs($n), 0, ',', "\u{202F}");
        if ($n < 0) {
            return "−{$abs} F";
        }
        if ($signed && $n > 0) {
            return "+{$abs} F";
        }
        return "{$abs} F";
    }

    public static function formatPdv(?string $raw): string
    {
        $d = self::digits($raw);
        return trim(preg_replace('/(\d{2})(?=\d)/', '$1 ', $d) ?? $d);
    }

    public static function digits(?string $raw, int $max = 8): string
    {
        return substr(preg_replace('/\D/', '', (string) $raw) ?? '', 0, $max);
    }

    public static function parseMontant(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $clean = preg_replace('/[^\d]/', '', (string) $raw) ?? '';
        return $clean === '' ? null : (int) $clean;
    }

    public static function roleLabel(?string $role): string
    {
        return self::ROLES[$role] ?? ($role ?: 'Utilisateur');
    }

    /** Libellés des onglets du menu principal. */
    public const ONGLETS = [
        'saisie' => 'Saisie', 'sms' => 'SMS reçus', 'demandes' => 'Demandes', 'journal' => 'Journal', 'validation' => 'Validation', 'sessions' => 'Sessions',
        'pdv' => 'Comptes PDV', 'rapprochement' => 'Rapprochement', 'reclamations' => 'Réclamations',
        'bilan' => 'Bilan', 'tableau' => 'Tableau de bord',
    ];

    /**
     * Onglets visibles par rôle (ordre de la barre de navigation).
     * SMS reçus, Journal, Rapprochement et Réclamations n'y sont plus : menu allégé, ces pages sont
     * dans Paramètres › Suivi (voir partials/settings-tabs).
     */
    public static function tabsForRole(?string $role): array
    {
        return match ($role) {
            'agent_saisie' => ['saisie', 'demandes'],
            'consulter'    => ['bilan', 'tableau', 'demandes', 'pdv', 'sessions'],
            'tete_de_pont' => ['validation', 'demandes', 'sessions', 'saisie', 'pdv', 'bilan'],
            default        => ['saisie', 'demandes', 'validation', 'sessions', 'pdv', 'bilan', 'tableau'],
        };
    }

    /** Accès aux SMS reçus (page, alerte des nouveaux SMS, panneau « SMS du jour » de la saisie) : mêmes rôles que la route. */
    public static function accesSms(?string $role): bool
    {
        return in_array('sms', array_column(self::pagesSuivi($role), 0), true);
    }

    /** Pages de suivi rangées dans Paramètres › Suivi, selon les droits des routes (rôles autorisés). */
    public static function pagesSuivi(?string $role): array
    {
        $pages = [
            'sms' => ['SMS reçus', ['admin', 'tete_de_pont', 'agent_saisie']],
            'journal' => ['Journal', ['admin', 'tete_de_pont', 'agent_saisie', 'consulter']],
            'rapprochement' => ['Rapprochement', ['admin', 'tete_de_pont']],
            'reclamations' => ['Réclamations', ['admin', 'tete_de_pont', 'consulter']],
        ];
        $visibles = [];
        foreach ($pages as $route => [$libelle, $roles]) {
            if (in_array($role, $roles, true)) {
                $visibles[] = [$route, $libelle];
            }
        }
        return $visibles;
    }

    public static function defaultRouteForRole(?string $role): string
    {
        return match ($role) {
            'agent_saisie' => 'saisie',
            'consulter'    => 'bilan',
            'tete_de_pont' => 'validation',
            default        => 'saisie',
        };
    }
}
