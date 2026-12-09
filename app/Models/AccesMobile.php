<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;

/**
 * Accès d'un commercial à l'application mobile SYDRACI.
 *  - la tête de pont donne l'accès en indiquant le numéro de téléphone du commercial ;
 *  - activation (première fois, ou après réinitialisation) : le commercial tape son numéro, reçoit un code à 6 chiffres
 *    par SMS (10 min, 3 essais), puis choisit son code PIN ; le téléphone reçoit alors son jeton ;
 *  - à chaque ouverture, le commercial tape son code PIN à 4 chiffres ; la caisse rend un jeton de session (12 h) ;
 *  - 3 codes PIN faux de suite bloquent l'accès jusqu'à ce que la tête de pont le réinitialise (nouvelle activation par SMS).
 */
class AccesMobile extends Model
{
    public const ECHECS_MAX = 3;
    public const SESSION_HEURES = 12;
    public const CODE_MINUTES = 10;
    public const CODE_ECHECS_MAX = 3;

    protected $table = 'acces_mobiles';

    protected $fillable = ['commercial_id', 'tete_de_pont_id', 'telephone', 'appareil', 'actif'];

    protected $hidden = ['jeton_hash', 'pin_hash', 'session_hash', 'code_hash'];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
            'bloque_le' => 'datetime',
            'session_expire_le' => 'datetime',
            'dernier_contact_le' => 'datetime',
            'code_expire_le' => 'datetime',
            'code_envoye_le' => 'datetime',
            'active_le' => 'datetime',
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

    public static function parJeton(string $jeton): ?self
    {
        return $jeton === '' ? null : self::where('jeton_hash', hash('sha256', $jeton))->where('actif', true)->first();
    }

    public static function parSession(string $session): ?self
    {
        if ($session === '') {
            return null;
        }
        $acces = self::where('session_hash', hash('sha256', $session))->where('actif', true)->first();
        return $acces && $acces->session_expire_le?->isFuture() ? $acces : null;
    }

    public static function parTelephone(string $numero8): ?self
    {
        return $numero8 === '' ? null : self::where('telephone', $numero8)->where('actif', true)->first();
    }

    public function estActive(): bool
    {
        return $this->jeton_hash !== null && $this->pin_hash !== null;
    }

    /** Tire un code d'activation à 6 chiffres (rendu en clair pour le SMS, gardé haché). */
    public function nouveauCode(): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->forceFill([
            'code_hash' => Hash::make($code),
            'code_expire_le' => now()->addMinutes(self::CODE_MINUTES),
            'code_echecs' => 0,
            'code_envoye_le' => now(),
        ])->save();
        return $code;
    }

    /** Vérifie le code SMS : 'ok', 'expire' (absent, périmé ou 3 essais faux) ou 'faux'. */
    public function verifierCode(string $code): string
    {
        if (!$this->code_hash || !$this->code_expire_le?->isFuture()) {
            return 'expire';
        }
        if (!Hash::check($code, $this->code_hash)) {
            $echecs = $this->code_echecs + 1;
            $fini = $echecs >= self::CODE_ECHECS_MAX;
            $this->forceFill(['code_echecs' => $echecs] + ($fini ? ['code_hash' => null, 'code_expire_le' => null] : []))->save();
            return $fini ? 'expire' : 'faux';
        }
        return 'ok';
    }

    public function essaisCodeRestants(): int
    {
        return max(0, self::CODE_ECHECS_MAX - $this->code_echecs);
    }

    /** Activation réussie : nouveau jeton pour ce téléphone (l'ancien ne marche plus), PIN choisi, session ouverte. */
    public function activer(string $pin, string $appareil): array
    {
        $jeton = $this->genererJeton();
        $this->forceFill(['code_hash' => null, 'code_expire_le' => null, 'code_echecs' => 0, 'active_le' => now(), 'appareil' => $appareil])->save();
        $this->definirPin($pin);
        return [$jeton, $this->ouvrirSession($pin)];
    }

    /** Tête de pont : oubli du PIN, blocage, nouveau téléphone. Le commercial refait l'activation par SMS. */
    public function reinitialiser(): void
    {
        $this->forceFill([
            'jeton_hash' => null, 'pin_hash' => null, 'pin_echecs' => 0, 'bloque_le' => null,
            'session_hash' => null, 'session_expire_le' => null,
            'code_hash' => null, 'code_expire_le' => null, 'code_echecs' => 0, 'active_le' => null,
        ])->save();
    }

    /** Nouveau jeton de téléphone : l'ancien cesse aussitôt de fonctionner. */
    public function genererJeton(): string
    {
        $jeton = bin2hex(random_bytes(32));
        $this->forceFill(['jeton_hash' => hash('sha256', $jeton), 'session_hash' => null, 'session_expire_le' => null])->save();
        return $jeton;
    }

    /** Définit le PIN (4 chiffres) et débloque l'accès. */
    public function definirPin(string $pin): void
    {
        $this->forceFill(['pin_hash' => Hash::make($pin), 'pin_echecs' => 0, 'bloque_le' => null, 'session_hash' => null, 'session_expire_le' => null])->save();
    }

    public static function pinValide(string $pin): bool
    {
        return (bool) preg_match('/^\d{4}$/', $pin) && !in_array($pin, ['0000', '1111', '2222', '3333', '4444', '5555', '6666', '7777', '8888', '9999', '1234', '4321'], true);
    }

    public function estBloque(): bool
    {
        return $this->bloque_le !== null;
    }

    /** Vérifie le PIN ; rend le jeton de session en clair, ou null (et compte l'échec). */
    public function ouvrirSession(string $pin): ?string
    {
        if ($this->estBloque() || !$this->pin_hash) {
            return null;
        }
        if (!Hash::check($pin, $this->pin_hash)) {
            $echecs = $this->pin_echecs + 1;
            $this->forceFill(['pin_echecs' => $echecs, 'bloque_le' => $echecs >= self::ECHECS_MAX ? now() : null])->save();
            return null;
        }
        $session = bin2hex(random_bytes(32));
        $this->forceFill([
            'pin_echecs' => 0,
            'session_hash' => hash('sha256', $session),
            'session_expire_le' => now()->addHours(self::SESSION_HEURES),
            'dernier_contact_le' => now(),
        ])->save();
        return $session;
    }

    public function essaisRestants(): int
    {
        return max(0, self::ECHECS_MAX - $this->pin_echecs);
    }

    public function toucher(): void
    {
        if (!$this->dernier_contact_le || $this->dernier_contact_le->lt(now()->subMinute())) {
            $this->forceFill(['dernier_contact_le' => now()])->saveQuietly();
        }
    }
}
