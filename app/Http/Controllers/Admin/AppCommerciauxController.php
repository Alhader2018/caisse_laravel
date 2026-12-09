<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\CommercialMobileController;
use App\Http\Controllers\Controller;
use App\Models\AccesMobile;
use App\Models\AuditLog;
use App\Models\Commercial;
use App\Models\TeteDePont;
use App\Services\OrangeSmsClient;
use App\Support\Context;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Paramètres › App commerciaux : accès des commerciaux à l'application mobile SYDRACI.
 * Admin (tête de pont choisie en haut) ou tête de pont (la sienne).
 *
 * Donner l'accès = choisir le commercial et le numéro de téléphone qui recevra le code d'activation par SMS.
 * Le commercial installe l'application, tape ce numéro, reçoit un code à 6 chiffres puis choisit lui-même son code PIN.
 * Réinitialiser (PIN oublié, application bloquée, nouveau téléphone) : le commercial refait l'activation par SMS.
 */
class AppCommerciauxController extends Controller
{
    public const APK = 'telechargements/SydraciCommercial.apk';

    /** Téléchargement public de l'APK (lien court /app-sydraci), avec le bon type pour Android. */
    public function telecharger(): BinaryFileResponse
    {
        $apk = public_path(self::APK);
        abort_unless(is_file($apk), 404, 'Application pas encore disponible.');
        return response()->download($apk, 'SydraciCommercial.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index(Request $request): View
    {
        $tdp = $this->tdp($request);
        $acces = AccesMobile::with('commercial', 'teteDePont')->get()->keyBy('commercial_id');
        $commerciaux = Commercial::where('actif', true)->orderBy('nom')->get();
        $apk = public_path(self::APK);

        return view('admin.app-commerciaux', [
            'tdp' => $tdp,
            'commerciaux' => $commerciaux,
            'acces' => $acces,
            'apkUrl' => is_file($apk) ? route('app-sydraci') : null,
            'apkInfo' => is_file($apk) ? ['taille' => round(filesize($apk) / 1048576, 1), 'date' => date('d/m/Y', filemtime($apk))] : null,
            'smsPret' => OrangeSmsClient::estActif() && app(OrangeSmsClient::class)->estConfigure(),
        ]);
    }

    /** Donner l'accès (ou changer le numéro d'un accès existant, ce qui oblige à refaire l'activation). */
    public function store(Request $request): RedirectResponse
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $request->merge(['telephone' => CommercialMobileController::numero8((string) $request->input('telephone', ''))]);
        $data = $request->validate([
            'commercial_id' => ['required', 'integer', Rule::exists('commerciaux', 'id')->where('actif', true)],
            'telephone' => ['required', 'regex:/^[5-9]\d{7}$/'],
        ], [
            'commercial_id.*' => 'Choisissez un commercial.',
            'telephone.*' => 'Numéro de téléphone invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9.',
        ]);

        $existant = AccesMobile::with('teteDePont')->where('commercial_id', $data['commercial_id'])->first();
        if ($existant && $existant->tete_de_pont_id !== $tdp->id) {
            return back()->withInput()->with('error', "Ce commercial a déjà accès à l'application pour la tête de pont « {$existant->teteDePont?->nom} ». Retirez cet accès d'abord.");
        }
        $autre = AccesMobile::with('commercial')->where('telephone', $data['telephone'])
            ->when($existant, fn ($q) => $q->where('id', '!=', $existant->id))->first();
        if ($autre) {
            return back()->withInput()->with('error', "Le numéro {$data['telephone']} est déjà celui de {$autre->commercial?->nom} : un numéro par commercial.");
        }

        $acces = $existant ?? new AccesMobile(['commercial_id' => $data['commercial_id'], 'tete_de_pont_id' => $tdp->id]);
        $change = !$existant || $existant->telephone !== $data['telephone'];
        $acces->fill(['telephone' => $data['telephone'], 'actif' => true])->save();
        if ($change && $existant) {
            $acces->reinitialiser(); // nouveau numéro : l'ancien téléphone ne marche plus
        }
        $acces->loadMissing('commercial');
        $nom = $acces->commercial?->nom;
        AuditLog::record($request->user(), 'mobile.acces', 'acces_mobile', $acces->id, "Accès à l'application mobile donné à {$nom} (numéro {$data['telephone']}, {$tdp->label()})", [], $tdp->id);
        return redirect()->route('admin.app-commerciaux')->with('success',
            "Accès donné à {$nom}. Il installe l'application, tape son numéro " . trim(chunk_split($data['telephone'], 2, ' ')) . ', reçoit un code par SMS et choisit son code PIN.');
    }

    /** PIN oublié, application bloquée après 3 codes faux, téléphone perdu ou changé : nouvelle activation par SMS. */
    public function reinitialiser(Request $request, AccesMobile $acces): RedirectResponse
    {
        $this->verifierAcces($request, $acces);
        $acces->reinitialiser();
        $nom = $acces->commercial?->nom;
        AuditLog::record($request->user(), 'mobile.reinitialiser', 'acces_mobile', $acces->id, "Application mobile de {$nom} réinitialisée (nouvelle activation par SMS)", [], $acces->tete_de_pont_id);
        return redirect()->route('admin.app-commerciaux')->with('success',
            "Accès de {$nom} réinitialisé : il ouvre l'application, tape son numéro, reçoit un nouveau code par SMS et choisit un nouveau code PIN.");
    }

    public function destroy(Request $request, AccesMobile $acces): RedirectResponse
    {
        $this->verifierAcces($request, $acces);
        $nom = $acces->commercial?->nom;
        AuditLog::record($request->user(), 'mobile.retrait', 'acces_mobile', $acces->id, "Accès à l'application mobile retiré à {$nom}", [], $acces->tete_de_pont_id);
        $acces->delete(); // ses demandes sont conservées
        return redirect()->route('admin.app-commerciaux')->with('success', "Accès de {$nom} retiré : son téléphone ne peut plus envoyer de demandes.");
    }

    private function tdp(Request $request): ?TeteDePont
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_if($tdp && !$user->canAccessTdp($tdp->id), 403);
        return $tdp;
    }

    private function verifierAcces(Request $request, AccesMobile $acces): void
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp && $acces->tete_de_pont_id === $tdp->id, 404);
    }
}
