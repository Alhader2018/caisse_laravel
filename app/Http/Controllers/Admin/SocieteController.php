<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Parametre;
use App\Support\Societe;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Paramètres › Société (administrateur) : nom et logo de la société, repris dans l'en-tête de l'application,
 * sur la page de connexion et sur les tickets de caisse de toutes les têtes de pont.
 */
class SocieteController extends Controller
{
    public function index()
    {
        return view('admin.societe', [
            'nom' => Societe::nom(),
            'logoUrl' => Societe::logoUrl(),
            'maxKo' => Societe::LOGO_MAX_KO,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'nom' => ['nullable', 'string', 'max:120'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,gif,webp', 'max:' . Societe::LOGO_MAX_KO],
        ], [
            'logo.mimes' => 'Le logo doit être une image PNG, JPG, GIF ou WebP.',
            'logo.max' => 'Le logo est trop lourd : ' . Societe::LOGO_MAX_KO . ' Ko au maximum.',
        ]);

        Parametre::ecrire('societe_nom', trim((string) ($data['nom'] ?? '')));
        $msg = 'Société enregistrée.';
        if ($request->hasFile('logo')) {
            Societe::enregistrerLogo($request->file('logo'));
            $msg = 'Logo et nom de la société enregistrés.';
        } elseif ($request->boolean('supprimer_logo')) {
            Societe::supprimerLogo();
            $msg = 'Logo supprimé.';
        }
        AuditLog::record($request->user(), 'societe.update', 'parametres', 'societe', $msg . ' Nom : ' . (Societe::nom() ?: '—'));

        return redirect()->route('admin.societe')->with('success', $msg);
    }

    /** Logo servi à tous (page de connexion comprise), gardé en cache tant que sa version ne change pas. */
    public function logo(): Response
    {
        $logo = Societe::logo();
        abort_unless($logo, 404);
        return response($logo['data'], 200, [
            'Content-Type' => $logo['mime'],
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
