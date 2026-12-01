<?php

namespace App\Support;

use App\Models\Parametre;
use Illuminate\Http\UploadedFile;

/**
 * Identité de la société : nom et logo (Paramètres › Société), affichés dans l'en-tête de l'application,
 * sur la page de connexion et sur les tickets de caisse.
 * Le logo est gardé en base (il suit les sauvegardes et ne dépend d'aucun dossier accessible en écriture).
 */
final class Societe
{
    public const LOGO_MAX_KO = 1024;

    public static function nom(): string
    {
        return (string) Parametre::lire('societe_nom', '');
    }

    /** @return array{mime: string, data: string, version: string}|null data = octets de l'image */
    public static function logo(): ?array
    {
        $brut = Parametre::lire('societe_logo');
        $l = $brut ? json_decode($brut, true) : null;
        if (!is_array($l) || empty($l['data']) || empty($l['mime'])) {
            return null;
        }
        $data = base64_decode((string) $l['data'], true);
        return $data === false ? null : ['mime' => (string) $l['mime'], 'data' => $data, 'version' => (string) ($l['version'] ?? '1')];
    }

    public static function aUnLogo(): bool
    {
        return Parametre::lire('societe_logo') !== null;
    }

    /** Adresse du logo, versionnée : le navigateur le garde en cache jusqu'au prochain changement. */
    public static function logoUrl(): ?string
    {
        $brut = Parametre::lire('societe_logo');
        if (!$brut) {
            return null;
        }
        $version = json_decode($brut, true)['version'] ?? '1';
        return route('societe.logo', ['v' => $version]);
    }

    public static function enregistrerLogo(UploadedFile $fichier): void
    {
        $data = (string) file_get_contents($fichier->getRealPath());
        Parametre::ecrire('societe_logo', json_encode([
            'mime' => $fichier->getMimeType() ?: 'image/png',
            'data' => base64_encode($data),
            'version' => substr(sha1($data), 0, 12),
        ]));
    }

    public static function supprimerLogo(): void
    {
        Parametre::ecrire('societe_logo', null);
    }

    /**
     * Logo pour imprimante ticket : image raster noir et blanc (commande ESC/POS « GS v 0 »).
     * $points = largeur imprimable (576 pour 80 mm, 384 pour 58 mm) ; $pourcent = part de la largeur occupée.
     * Chaîne vide si pas de logo ou si l'extension GD est absente : le ticket s'imprime alors sans logo.
     */
    public static function logoEscPos(int $points, int $pourcent): string
    {
        $logo = self::logo();
        if (!$logo || !function_exists('imagecreatefromstring')) {
            return '';
        }
        $src = @imagecreatefromstring($logo['data']);
        if (!$src) {
            return '';
        }
        $w0 = imagesx($src);
        $h0 = imagesy($src);
        $largeur = max(8, intdiv((int) round($points * max(10, min(100, $pourcent)) / 100), 8) * 8);
        $hauteur = max(1, (int) round($h0 * $largeur / max(1, $w0)));
        if ($hauteur > 320) {                       // logo très haut : on limite la hauteur (papier et mémoire de l'imprimante)
            $largeur = max(8, intdiv((int) round($largeur * 320 / $hauteur), 8) * 8);
            $hauteur = 320;
        }

        // Fond blanc (transparence aplatie), puis redimensionnement
        $img = imagecreatetruecolor($largeur, $hauteur);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagecopyresampled($img, $src, 0, 0, 0, 0, $largeur, $hauteur, $w0, $h0);
        imagedestroy($src);

        $octetsParLigne = intdiv($largeur, 8);
        $bits = '';
        for ($y = 0; $y < $hauteur; $y++) {
            for ($x = 0; $x < $largeur; $x += 8) {
                $octet = 0;
                for ($b = 0; $b < 8; $b++) {
                    $rgb = imagecolorat($img, $x + $b, $y);
                    $lum = (($rgb >> 16) & 0xFF) * 0.299 + (($rgb >> 8) & 0xFF) * 0.587 + ($rgb & 0xFF) * 0.114;
                    if ($lum < 140) {               // point noir
                        $octet |= 0x80 >> $b;
                    }
                }
                $bits .= chr($octet);
            }
        }
        imagedestroy($img);

        return "\x1Dv0\x00" . chr($octetsParLigne & 0xFF) . chr($octetsParLigne >> 8) . chr($hauteur & 0xFF) . chr($hauteur >> 8) . $bits;
    }
}
