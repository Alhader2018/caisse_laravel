<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Réglages généraux de l'application, clé → valeur (nom de la société, logo…).
 * Lus une seule fois par requête.
 */
class Parametre extends Model
{
    protected $table = 'parametres';
    protected $primaryKey = 'cle';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['cle', 'valeur'];

    public static function lire(string $cle, ?string $defaut = null): ?string
    {
        $attrs = request()->attributes;
        if (!$attrs->has('parametres')) {
            // Avant la migration (premier déploiement), l'application doit continuer de s'afficher
            $attrs->set('parametres', Schema::hasTable('parametres') ? static::query()->pluck('valeur', 'cle')->all() : []);
        }
        return $attrs->get('parametres')[$cle] ?? $defaut;
    }

    public static function ecrire(string $cle, ?string $valeur): void
    {
        if ($valeur === null || $valeur === '') {
            static::whereKey($cle)->delete();
        } else {
            static::updateOrCreate(['cle' => $cle], ['valeur' => $valeur]);
        }
        request()->attributes->remove('parametres');
    }
}
