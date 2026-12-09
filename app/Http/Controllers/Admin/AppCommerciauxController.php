<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccesMobile;
use App\Models\AuditLog;
use App\Models\Commercial;
use App\Models\TeteDePont;
use App\Services\OrangeSmsClient;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Paramètres › App commerciaux : accès des commerciaux à l'application mobile SYDRACI.
 * Admin (tête de pont choisie en haut) ou tête de pont (la sienne).
 *
 * Ajouter un accès = choisir le commercial et son code PIN (4 chiffres) ; un fichier de configuration
 * (adresse + jeton du téléphone) est proposé une seule fois au téléchargement, à importer dans l'application.
 * Le PIN n'est montré qu'une fois ; seule son empreinte est gardée.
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

    public function index(Request $request, ?array $nouveau = null): View
    {
        $tdp = $this->tdp($request);
        $acces = AccesMobile::with('commercial', 'teteDePont')->get()->keyBy('commercial_id');
        $commerciaux = Commercial::where('actif', true)->orderBy('nom')->get();
        $apk = public_path(self::APK);

        return view('admin.app-commerciaux', [
            'tdp' => $tdp,
            'commerciaux' => $commerciaux,
            'acces' => $acces,
            'nouveau' => $nouveau,
            'apkUrl' => is_file($apk) ? route('app-sydraci') : null,
            'apkInfo' => is_file($apk) ? ['taille' => round(filesize($apk) / 1048576, 1), 'date' => date('d/m/Y', filemtime($apk))] : null,
            'smsPret' => OrangeSmsClient::estActif() && app(OrangeSmsClient::class)->estConfigure(),
        ]);
    }

    public function store(Request $request): View
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $data = $request->validate([
            'commercial_id' => ['required', 'integer', Rule::exists('commerciaux', 'id')->where('actif', true)],
            'pin' => ['nullable', 'string'],
        ], ['commercial_id.*' => 'Choisissez un commercial.']);
        $pin = $this->choisirPin($request);

        $existant = AccesMobile::with('teteDePont')->where('commercial_id', $data['commercial_id'])->first();
        if ($existant && $existant->tete_de_pont_id !== $tdp->id) {
            abort(back()->with('error', "Ce commercial a déjà accès à l'application pour la tête de pont « {$existant->teteDePont?->nom} ». Retirez cet accès d'abord."));
        }
        $acces = $existant ?? new AccesMobile(['commercial_id' => $data['commercial_id'], 'tete_de_pont_id' => $tdp->id]);
        $acces->actif = true;
        $jeton = $acces->genererJeton();
        $acces->definirPin($pin);

        AuditLog::record($request->user(), 'mobile.acces', 'acces_mobile', $acces->id, "Accès à l'application mobile donné à {$acces->commercial?->nom} ({$tdp->label()})", [], $tdp->id);
        return $this->index($request, $this->donneesFichier($acces, $jeton, $pin, (bool) $existant));
    }

    /** Nouveau code PIN (oublié, ou application bloquée après 3 codes faux). Le téléphone garde son fichier. */
    public function pin(Request $request, AccesMobile $acces): View
    {
        $this->verifierAcces($request, $acces);
        $pin = $this->choisirPin($request);
        $acces->definirPin($pin);
        AuditLog::record($request->user(), 'mobile.pin', 'acces_mobile', $acces->id, "Code PIN de l'application mobile réinitialisé pour {$acces->commercial?->nom}", [], $acces->tete_de_pont_id);
        return $this->index($request, ['acces' => $acces, 'pin' => $pin, 'jeton' => null]);
    }

    /** Nouveau fichier de configuration (téléphone perdu ou remplacé) : l'ancien téléphone ne peut plus rien envoyer. */
    public function fichier(Request $request, AccesMobile $acces): View
    {
        $this->verifierAcces($request, $acces);
        $jeton = $acces->genererJeton();
        AuditLog::record($request->user(), 'mobile.fichier', 'acces_mobile', $acces->id, "Nouveau fichier de configuration pour {$acces->commercial?->nom} (ancien téléphone désactivé)", [], $acces->tete_de_pont_id);
        return $this->index($request, $this->donneesFichier($acces, $jeton, null, true));
    }

    public function destroy(Request $request, AccesMobile $acces)
    {
        $this->verifierAcces($request, $acces);
        $nom = $acces->commercial?->nom;
        AuditLog::record($request->user(), 'mobile.retrait', 'acces_mobile', $acces->id, "Accès à l'application mobile retiré à {$nom}", [], $acces->tete_de_pont_id);
        $acces->delete(); // ses demandes sont conservées
        return redirect()->route('admin.app-commerciaux')->with('success', "Accès de {$nom} retiré : son téléphone ne peut plus envoyer de demandes.");
    }

    private function choisirPin(Request $request): string
    {
        $pin = trim((string) $request->input('pin', ''));
        if ($pin === '') {
            do {
                $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            } while (!AccesMobile::pinValide($pin));
            return $pin;
        }
        if (!AccesMobile::pinValide($pin)) {
            abort(back()->withInput()->with('error', 'Code PIN refusé : 4 chiffres, et pas un code trop simple (0000, 1111, 1234…). Laissez vide pour en tirer un au hasard.'));
        }
        return $pin;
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

    private function donneesFichier(AccesMobile $acces, string $jeton, ?string $pin, bool $remplace): array
    {
        $acces->loadMissing('commercial', 'teteDePont');
        return [
            'acces' => $acces,
            'pin' => $pin,
            'jeton' => $jeton,
            'remplace' => $remplace,
            'url' => url('/api/commercial'),
            'nomFichier' => 'sydraci-' . Str::slug((string) $acces->commercial?->nom) . '.json',
            'contenu' => json_encode($acces->configuration($jeton), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }
}
