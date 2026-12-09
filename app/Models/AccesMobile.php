<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;

/**
 * Accès d'un commercial à l'application mobile SYDRACI.
 *  - le téléphone est identifié par un jeton (fichier de configuration importé une fois) ;
 *  - à chaque ouverture, le commercial tape son code PIN à 4 chiffres ; la caisse rend un jeton de session (12 h) ;
 *  - 3 codes faux de suite bloquent l'accès jusqu'à ce que la tête de pont réinitialise le PIN.
 */
class AccesMobile extends Model
{
    public const ECHECS_MAX = 3;
    public const SESSION_HEURES = 12;

    protected $table = 'acces_mobiles';

    protected $fillable = ['commercial_id', 'tete_de_pont_id', 'appareil', 'actif'];

    protected $hidden = ['jeton_hash', 'pin_hash', 'session_hash'];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
            'bloque_le' => 'datetime',
            'session_expire_le' => 'datetime',
            'dernier_contact_le' => 'datetime',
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

    /** Nouveau jeton de téléphone (ajout, fichier perdu) : l'ancien cesse aussitôt de fonctionner. */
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

    /** Contenu du fichier de configuration à importer dans l'application (adresse + jeton du téléphone). */
    public function configuration(string $jeton): array
    {
        $this->loadMissing('commercial', 'teteDePont');
        return [
            'type' => 'sydraci-commercial-config',
            'version' => 1,
            'url' => url('/api/commercial'),
            'jeton' => $jeton,
            'commercial' => $this->commercial?->nom,
            'numero' => $this->commercial?->numero,
            'tete_de_pont' => $this->teteDePont?->nom,
        ];
    }
}
