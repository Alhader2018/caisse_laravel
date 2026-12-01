<?php

namespace App\Models;

use App\Support\Caisse;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasFactory;

    protected $fillable = ['username', 'nom', 'password', 'role', 'tete_de_pont_id', 'actif', 'onglets_masques', 'tuiles_masquees'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password'        => 'hashed',
            'actif'           => 'boolean',
            'onglets_masques' => 'array',
            'tuiles_masquees' => 'array',
        ];
    }

    /**
     * Types d'opération (clés de Caisse::TILES) que l'utilisateur peut saisir. Pour un agent de saisie, la tête de pont
     * les choisit dans Paramètres › Écran de saisie ; les autres profils ont toutes les tuiles. Jamais vide.
     */
    public function tuilesSaisie(): array
    {
        $toutes = array_keys(Caisse::TILES);
        if (!$this->isAgent()) {
            return $toutes;
        }
        $visibles = array_values(array_diff($toutes, (array) ($this->tuiles_masquees ?? [])));
        return $visibles ?: $toutes;
    }

    /**
     * Onglets du menu principal affichés pour cet utilisateur : ceux de son rôle, moins ceux qu'il a masqués
     * dans Paramètres › Mon menu. Jamais vide : si tout est masqué, on garde les onglets du rôle.
     */
    public function ongletsVisibles(): array
    {
        $role = Caisse::tabsForRole($this->role);
        $visibles = array_values(array_diff($role, (array) ($this->onglets_masques ?? [])));
        return $visibles ?: $role;
    }

    /** Page d'accueil : celle du rôle si son onglet est affiché, sinon le premier onglet affiché. */
    public function routeAccueil(): string
    {
        $defaut = Caisse::defaultRouteForRole($this->role);
        $visibles = $this->ongletsVisibles();
        return in_array($defaut, $visibles, true) ? $defaut : $visibles[0];
    }

    public function teteDePont(): BelongsTo
    {
        return $this->belongsTo(TeteDePont::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isTdp(): bool
    {
        return $this->role === 'tete_de_pont';
    }

    public function isAgent(): bool
    {
        return $this->role === 'agent_saisie';
    }

    public function isConsulter(): bool
    {
        return $this->role === 'consulter';
    }

    /** Peut valider / ouvrir / clôturer (tête de pont ou admin). */
    public function canManage(): bool
    {
        return in_array($this->role, ['admin', 'tete_de_pont'], true);
    }

    /** Rôles limités à une seule tête de pont. */
    public function isScoped(): bool
    {
        return in_array($this->role, ['tete_de_pont', 'agent_saisie'], true);
    }

    public function canAccessTdp(int $tdpId): bool
    {
        return !$this->isScoped() || (int) $this->tete_de_pont_id === $tdpId;
    }

    public function roleLabel(): string
    {
        return Caisse::roleLabel($this->role);
    }
}
