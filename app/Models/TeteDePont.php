<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeteDePont extends Model
{
    protected $table = 'tetes_de_pont';

    protected $fillable = ['code', 'nom', 'numero', 'sheet_name', 'actif', 'ticket_auto', 'ticket_pied', 'ticket_largeur', 'ticket_tiroir', 'ticket_copies', 'saisie_interface'];

    /** Écrans de Saisie au choix de la tête de pont (Paramètres › Écran de saisie). */
    public const INTERFACES_SAISIE = [
        'complete' => 'Interface complète',
        'simple'   => 'Interface simplifiée',
    ];

    public function saisieSimple(): bool
    {
        return $this->saisie_interface === 'simple';
    }

    protected function casts(): array
    {
        return ['actif' => 'boolean', 'ticket_auto' => 'boolean', 'ticket_tiroir' => 'boolean', 'ticket_largeur' => 'integer', 'ticket_copies' => 'integer'];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(SessionCaisse::class);
    }

    /** Téléphones « Relais SMS » qui transmettent les SMS de l'opérateur reçus par cette tête de pont. */
    public function relaisTelephones(): HasMany
    {
        return $this->hasMany(RelaisTelephone::class);
    }

    public function label(): string
    {
        return "{$this->nom} ({$this->code})";
    }
}
