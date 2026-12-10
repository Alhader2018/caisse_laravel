<?php

namespace App\Models;

use App\Services\ControleOperateurService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Demande d'achat UV, de retrait ou de versement (espèces remises à la tête de pont, sans PDV)
 * faite par un commercial depuis l'application mobile.
 * Elle arrive « en attente » sur la page Demandes ; la tête de pont la valide ou la rejette.
 * Un SMS au format fixe est envoyé en même temps au numéro de la tête de pont (API Orange SMS).
 */
class Demande extends Model
{
    public const TYPES = ['achat' => 'Achat UV', 'retrait' => 'Retrait', 'versement' => 'Versement'];

    public const STATUTS = [
        'en_attente' => ['label' => 'En attente', 'badge' => 'warn'],
        'validee' => ['label' => 'Validée', 'badge' => 'ok'],
        'rejetee' => ['label' => 'Rejetée', 'badge' => 'danger'],
    ];

    public const SMS_STATUTS = [
        'a_envoyer' => 'SMS en cours d’envoi',
        'envoye' => 'SMS envoyé',
        'echec' => 'SMS non envoyé',
        'desactive' => 'SMS désactivé',
    ];

    protected $table = 'demandes';

    protected $guarded = ['id'];

    /** Valeurs par défaut aussi sur le modèle : la réponse de création les contient sans relire la base. */
    protected $attributes = [
        'statut' => 'en_attente',
        'sms_statut' => 'a_envoyer',
        'sms_essais' => 0,
        'nom_contact' => '',
    ];

    protected function casts(): array
    {
        return [
            'journee' => 'date:Y-m-d',
            'montant' => 'integer',
            'traite_le' => 'datetime',
            'sms_envoye_le' => 'datetime',
            'montant_operateur' => 'integer',
            'controle_le' => 'datetime',
        ];
    }

    public function commercial(): BelongsTo
    {
        return $this->belongsTo(Commercial::class);
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function reclamation(): BelongsTo
    {
        return $this->belongsTo(Reclamation::class);
    }

    public function traitePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traite_par');
    }

    /** Référence lisible : A0912-0001 (achat) / R0912-0001 (retrait) / V0912-0001 (versement), numérotée par jour et par tête de pont. */
    public static function prochaineReference(int $tdpId, string $journee, string $type): string
    {
        $n = self::where('tete_de_pont_id', $tdpId)->where('journee', $journee)->count() + 1;
        $prefixe = (['achat' => 'A', 'versement' => 'V'][$type] ?? 'R') . substr($journee, 8, 2) . substr($journee, 5, 2) . '-';
        do {
            $ref = $prefixe . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $n++;
        } while (self::where('tete_de_pont_id', $tdpId)->where('reference', $ref)->exists());
        return $ref;
    }

    /** Texte du SMS envoyé à la tête de pont : format fixe, montant toujours complet. */
    public function texteSms(): string
    {
        $this->loadMissing('commercial');
        $c = $this->commercial;
        return implode("\n", array_filter([
            'SYDRACI ' . (['achat' => 'ACHAT UV', 'versement' => 'VERSEMENT'][$this->type] ?? 'RETRAIT'),
            $this->pdv_numero !== '' ? 'PDV ' . $this->pdv_numero . ($this->nom_contact !== '' ? ' (' . $this->nom_contact . ')' : '') : null,
            'Montant ' . number_format($this->montant, 0, ',', ' ') . ' F',
            'CI ' . ($c?->nom ?? '') . ($c?->numero ? ' ' . $c->numero : ''),
            $this->journee->format('d/m') . ' ' . $this->heure . ' Ref ' . $this->reference,
        ]));
    }

    public function pourApi(): array
    {
        return [
            'reference' => $this->reference,
            'client_id' => $this->client_id,
            'type' => $this->type,
            'pdv_numero' => $this->pdv_numero,
            'nom_contact' => $this->nom_contact,
            'montant' => $this->montant,
            'journee' => $this->journee->format('Y-m-d'),
            'heure' => $this->heure,
            'statut' => $this->statut,
            'statut_libelle' => self::STATUTS[$this->statut]['label'] ?? $this->statut,
            'motif_rejet' => $this->motif_rejet,
            'sms_statut' => $this->sms_statut,
            // Contrôle avec le relevé Orange : null tant que l'administrateur n'a pas importé le relevé de la journée
            'controle_statut' => $this->controle_statut,
            'controle_libelle' => $this->controle_statut
                ? (ControleOperateurService::STATUTS[$this->controle_statut]['label'] ?? $this->controle_statut) : null,
            'montant_operateur' => $this->montant_operateur,
        ];
    }
}
