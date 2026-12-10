<?php

namespace App\Models;

use App\Support\Caisse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Commercial (CI). Deux numéros :
 *  - numero    : son numéro CI (compte distributeur), repris dans les SMS envoyés à la tête de pont ;
 *  - telephone : son numéro privé, qui reçoit le code d'activation : c'est avec lui qu'il se connecte à l'application.
 */
class Commercial extends Model
{
    protected $table = 'commerciaux';

    protected static function booted(): void
    {
        // Numéro privé changé : l'accès à l'application suit, et le téléphone doit refaire l'activation par SMS
        static::saved(function (Commercial $c) {
            if (!$c->wasChanged('telephone')) {
                return;
            }
            $acces = AccesMobile::where('commercial_id', $c->id)->first();
            $n = $c->numeroPrive();
            if ($acces && $acces->telephone !== ($n !== '' ? $n : null)) {
                $acces->forceFill(['telephone' => $n !== '' ? $n : null])->save();
                $acces->reinitialiser();
            }
        });
    }

    /** Numéro privé sur 8 chiffres (« +223 91 96 84 66 » → « 91968466 »), vide s'il n'en a pas de valide. */
    public function numeroPrive(): string
    {
        $n = substr((string) preg_replace('/\D/', '', (string) $this->telephone), -8);
        return preg_match('/^[5-9]\d{7}$/', $n) ? $n : '';
    }

    /** Autre commercial ayant déjà ce numéro privé (un numéro de connexion par commercial). */
    public static function avecNumeroPrive(string $n8, ?int $sauf = null): ?self
    {
        if ($n8 === '') {
            return null;
        }
        return self::where('id', '!=', $sauf ?? 0)->where('telephone', '!=', '')->get(['id', 'nom', 'telephone'])
            ->first(fn (Commercial $c) => $c->numeroPrive() === $n8);
    }

    protected $fillable = ['nom', 'numero', 'telephone', 'actif'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    /** PDV du portefeuille de ce commercial */
    public function pdvs(): HasMany
    {
        return $this->hasMany(Pdv::class, 'commercial_id')->orderBy('numero');
    }

    public function label(): string
    {
        return $this->nom . ($this->numero ? ' · ' . Caisse::formatPdv($this->numero) : '');
    }
}
