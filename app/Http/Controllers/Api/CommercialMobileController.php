<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccesMobile;
use App\Models\AuditLog;
use App\Models\Demande;
use App\Models\Pdv;
use App\Services\CaisseService;
use App\Services\ControleOperateurService;
use App\Services\DemandeSmsService;
use App\Services\OrangeSmsClient;
use App\Support\Caisse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * API de l'application mobile SYDRACI des commerciaux.
 *
 *  POST /api/commercial/activation            {telephone}                     → envoie un code à 6 chiffres par SMS à ce numéro
 *  POST /api/commercial/activation/confirmer  {telephone, code, pin, appareil?} → {jeton, session, commercial, …} (PIN choisi)
 *  POST /api/commercial/connexion   Bearer <jeton du téléphone>, {pin}  → {session, commercial, tete_de_pont, portefeuille}
 *  GET  /api/commercial/moi         Bearer <session>                     → même profil (portefeuille à jour)
 *  POST /api/commercial/demandes    Bearer <session>, {type, pdv_numero, montant, nom_contact?, client_id, cree_le?, petit_montant_confirme?}
 *  GET  /api/commercial/demandes    Bearer <session>, ?date=AAAA-MM-JJ   → demandes du commercial ce jour-là (statuts à jour)
 *  GET  /api/commercial/reporting   Bearer <session>, ?du=&au=           → totaux de la période et contrôle avec le relevé Orange
 *  GET  /api/commercial/version     aucune                               → dernière version publiée de l'application (mise à jour)
 *  POST /api/commercial/deconnexion Bearer <session>
 *
 * Toutes les réponses sont en JSON {ok: bool, ...} ; les messages d'erreur sont en français, affichables tels quels.
 */
class CommercialMobileController extends Controller
{
    private const BLOQUE = 'Application bloquée après 3 codes faux : appelez votre tête de pont pour la débloquer.';

    /** Étape 1 de l'activation : le commercial tape son numéro, la caisse lui envoie un code par SMS. */
    public function activation(Request $request, OrangeSmsClient $sms): JsonResponse
    {
        $numero = self::numero8((string) $request->input('telephone', ''));
        if (!preg_match('/^[5-9]\d{7}$/', $numero)) {
            return $this->erreur('Numéro invalide : 8 chiffres, par exemple 91 96 84 66.', 422);
        }
        $acces = AccesMobile::parTelephone($numero);
        if (!$acces || !$this->actif($acces)) {
            return $this->erreur('Ce numéro privé n’a pas accès à l’application : vérifiez-le ou demandez l’accès à votre tête de pont.', 404);
        }
        if ($acces->estBloque()) {
            return $this->erreur(self::BLOQUE, 423);
        }
        if ($acces->code_envoye_le && $acces->code_envoye_le->gt(now()->subMinute())) {
            return $this->erreur('Un code vient d’être envoyé : attendez une minute avant d’en demander un autre.', 429);
        }
        if (!OrangeSmsClient::estActif() || !$sms->estConfigure()) {
            return $this->erreur('Envoi des SMS indisponible : appelez votre tête de pont.', 503);
        }
        $code = $acces->nouveauCode();
        try {
            $sms->send($numero, "SYDRACI : votre code d'activation est {$code} (valable " . AccesMobile::CODE_MINUTES . ' min). Ne le donnez à personne.');
        } catch (\Throwable $e) {
            $acces->forceFill(['code_hash' => null, 'code_expire_le' => null, 'code_envoye_le' => null])->save();
            report($e);
            return $this->erreur('Le SMS n’a pas pu être envoyé : réessayez dans quelques minutes.', 503);
        }
        AuditLog::record(null, 'mobile.code', 'acces_mobile', $acces->id, "Code d'activation envoyé par SMS au {$numero} ({$acces->commercial?->nom})", [], $acces->tete_de_pont_id);
        return response()->json(['ok' => true, 'message' => 'Code envoyé par SMS au ' . trim(chunk_split($numero, 2, ' ')) . '.', 'minutes' => AccesMobile::CODE_MINUTES]);
    }

    /** Étape 2 : code reçu par SMS + code PIN choisi par le commercial → jeton du téléphone et session. */
    public function confirmerActivation(Request $request): JsonResponse
    {
        $numero = self::numero8((string) $request->input('telephone', ''));
        $code = (string) $request->input('code', '');
        $pin = (string) $request->input('pin', '');
        $acces = preg_match('/^[5-9]\d{7}$/', $numero) ? AccesMobile::parTelephone($numero) : null;
        if (!$acces || !$this->actif($acces)) {
            return $this->erreur('Ce numéro privé n’a pas accès à l’application : vérifiez-le ou demandez l’accès à votre tête de pont.', 404);
        }
        if ($acces->estBloque()) {
            return $this->erreur(self::BLOQUE, 423);
        }
        if (!preg_match('/^\d{6}$/', $code)) {
            return $this->erreur('Le code reçu par SMS a 6 chiffres.', 422);
        }
        if (!preg_match('/^\d{4}$/', $pin)) {
            return $this->erreur('Le code PIN a 4 chiffres.', 422);
        }
        if (!AccesMobile::pinValide($pin)) {
            return response()->json(['ok' => false, 'code' => 'pin_simple', 'error' => 'Code PIN trop simple (1234, 0000…) : choisissez-en un autre.'], 422);
        }
        $verdict = $acces->verifierCode($code);
        if ($verdict === 'expire') {
            return response()->json(['ok' => false, 'code' => 'code_expire', 'error' => 'Code expiré ou trop d’essais : demandez un nouveau code.'], 422);
        }
        if ($verdict === 'faux') {
            $r = $acces->essaisCodeRestants();
            return response()->json(['ok' => false, 'code' => 'code_faux', 'error' => "Code SMS incorrect : {$r} essai" . ($r > 1 ? 's' : '') . ' restant' . ($r > 1 ? 's' : '') . '.', 'essais_restants' => $r], 422);
        }
        $appareil = mb_substr(self::nettoyer((string) $request->input('appareil', '')), 0, 100);
        [$jeton, $session] = $acces->activer($pin, $appareil);
        AuditLog::record(null, 'mobile.activer', 'acces_mobile', $acces->id, "Application mobile activée par {$acces->commercial?->nom} ({$numero})" . ($appareil !== '' ? " sur {$appareil}" : ''), [], $acces->tete_de_pont_id);
        return response()->json(['ok' => true, 'jeton' => $jeton, 'session' => $session, 'expire_le' => $acces->session_expire_le->toIso8601String()] + $this->profil($acces));
    }

    public function connexion(Request $request): JsonResponse
    {
        $acces = AccesMobile::parJeton((string) $request->bearerToken());
        if (!$acces || !$this->actif($acces)) {
            return response()->json(['ok' => false, 'code' => 'activation', 'error' => 'Téléphone non reconnu : activez l’application avec votre numéro.'], 401);
        }
        if ($acces->estBloque()) {
            return $this->erreur(self::BLOQUE, 423);
        }
        $pin = (string) $request->input('pin', '');
        if (!preg_match('/^\d{4}$/', $pin)) {
            return $this->erreur('Le code PIN a 4 chiffres.', 422);
        }
        if ($request->filled('appareil')) {
            $acces->forceFill(['appareil' => mb_substr(self::nettoyer((string) $request->input('appareil')), 0, 100)]);
        }
        $session = $acces->ouvrirSession($pin);
        if ($session === null) {
            $acces->refresh();
            if ($acces->estBloque()) {
                AuditLog::record(null, 'mobile.bloque', 'acces_mobile', $acces->id, "Application mobile de {$acces->commercial?->nom} bloquée après 3 codes PIN faux", [], $acces->tete_de_pont_id);
                return $this->erreur(self::BLOQUE, 423);
            }
            $r = $acces->essaisRestants();
            return response()->json(['ok' => false, 'error' => "Code incorrect : {$r} essai" . ($r > 1 ? 's' : '') . ' restant' . ($r > 1 ? 's' : '') . '.', 'essais_restants' => $r], 422);
        }
        return response()->json(['ok' => true, 'session' => $session, 'expire_le' => $acces->session_expire_le->toIso8601String()] + $this->profil($acces));
    }

    public function moi(Request $request): JsonResponse
    {
        $acces = $this->session($request);
        return $acces ? response()->json(['ok' => true] + $this->profil($acces)) : $this->sessionExpiree();
    }

    public function deconnexion(Request $request): JsonResponse
    {
        if ($acces = $this->session($request)) {
            $acces->forceFill(['session_hash' => null, 'session_expire_le' => null])->save();
        }
        return response()->json(['ok' => true]);
    }

    public function index(Request $request): JsonResponse
    {
        $acces = $this->session($request);
        if (!$acces) {
            return $this->sessionExpiree();
        }
        $date = (string) $request->query('date', CaisseService::today());
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->erreur('Date invalide.', 422);
        }
        $liste = Demande::where('commercial_id', $acces->commercial_id)->where('journee', $date)
            ->orderByDesc('heure')->orderByDesc('id')->get();
        return response()->json(['ok' => true, 'date' => $date, 'demandes' => $liste->map->pourApi()->values()]);
    }

    /**
     * Reporting Orange du commercial : ses demandes d'une période (31 jours au plus) et leur contrôle
     * avec le relevé de l'opérateur importé par l'administrateur (conforme, écart, absente, pas encore contrôlée).
     */
    public function reporting(Request $request): JsonResponse
    {
        $acces = $this->session($request);
        if (!$acces) {
            return $this->sessionExpiree();
        }
        $au = (string) $request->query('au', CaisseService::today());
        $du = (string) $request->query('du', substr($au, 0, 8) . '01');
        foreach ([$du, $au] as $date) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $this->erreur('Date invalide.', 422);
            }
        }
        if ($du > $au) {
            return $this->erreur('La date de début est après la date de fin.', 422);
        }
        if (Carbon::parse($du)->diffInDays(Carbon::parse($au)) > 30) {
            return $this->erreur('Période trop longue : 31 jours au plus.', 422);
        }

        $liste = Demande::where('commercial_id', $acces->commercial_id)->whereBetween('journee', [$du, $au])
            ->orderBy('journee')->orderBy('heure')->orderBy('id')->get();
        $retenues = $liste->where('statut', '!=', 'rejetee');

        $types = [];
        foreach (array_keys(Demande::TYPES) as $type) {
            $t = $liste->where('type', $type);
            $types[$type] = [
                'nombre' => $t->where('statut', '!=', 'rejetee')->count(),
                'montant' => (int) $t->where('statut', '!=', 'rejetee')->sum('montant'),
                'valide' => (int) $t->where('statut', 'validee')->sum('montant'),
                'en_attente' => $t->where('statut', 'en_attente')->count(),
                'rejetees' => $t->where('statut', 'rejetee')->count(),
            ];
        }

        // Seuls les envois UV et les retours figurent au relevé de l'opérateur (le versement se fait en espèces)
        $controlables = $retenues->whereIn('type', ['achat', 'retrait']);
        $controle = ['conforme' => 0, 'ecart' => 0, 'absente' => 0, 'non_controle' => 0];
        foreach ($controlables as $d) {
            $controle[isset(ControleOperateurService::STATUTS[$d->controle_statut ?? '']) ? $d->controle_statut : 'non_controle']++;
        }

        $jours = $retenues->groupBy(fn (Demande $d) => $d->journee->format('Y-m-d'))->map(fn ($j, $date) => [
            'date' => $date,
            'achat' => (int) $j->where('type', 'achat')->sum('montant'),
            'retrait' => (int) $j->where('type', 'retrait')->sum('montant'),
            'versement' => (int) $j->where('type', 'versement')->sum('montant'),
            'conformes' => $j->where('controle_statut', 'conforme')->count(),
            'anomalies' => $j->whereIn('controle_statut', ['ecart', 'absente'])->count(),
            'non_controlees' => $j->whereIn('type', ['achat', 'retrait'])->whereNull('controle_statut')->count(),
        ])->sortByDesc('date')->values();

        return response()->json([
            'ok' => true, 'du' => $du, 'au' => $au,
            'types' => $types,
            'controle' => $controle,
            'anomalies' => $controlables->whereIn('controle_statut', ['ecart', 'absente'])->values()->map->pourApi(),
            'jours' => $jours,
        ]);
    }

    /**
     * Dernière version de l'application publiée dans la caisse (menu « Mise à jour » de l'application).
     * Numéro lu dans SydraciCommercial.json, écrit avec l'APK par la tâche Gradle « publierCaisse » ;
     * l'empreinte SHA-256 permet au téléphone de vérifier le fichier téléchargé avant de l'installer.
     */
    public function version(): JsonResponse
    {
        $apk = public_path('telechargements/SydraciCommercial.apk');
        $info = public_path('telechargements/SydraciCommercial.json');
        $json = is_file($info) ? json_decode((string) file_get_contents($info), true) : null;
        if (!is_file($apk) || !is_array($json) || !isset($json['version_code'], $json['version_name'])) {
            return $this->erreur('Aucune version de l’application n’est publiée dans la caisse pour le moment.', 404);
        }
        return response()->json([
            'ok' => true,
            'version_code' => (int) $json['version_code'],
            'version_name' => (string) $json['version_name'],
            'notes' => (string) ($json['notes'] ?? ''),
            'taille' => filesize($apk),
            'sha256' => hash_file('sha256', $apk),
            'url' => route('app-sydraci'),
        ])->header('Cache-Control', 'no-cache');
    }

    public function store(Request $request, DemandeSmsService $sms): JsonResponse
    {
        $acces = $this->session($request);
        if (!$acces) {
            return $this->sessionExpiree();
        }
        $request->merge([
            'pdv_numero' => self::numero8((string) $request->input('pdv_numero', '')),
            'nom_contact' => mb_substr(trim((string) self::nettoyer((string) $request->input('nom_contact', ''))), 0, 120),
        ]);
        $v = Validator::make($request->all(), [
            'type' => ['required', 'in:achat,retrait,versement'],
            'pdv_numero' => ['exclude_if:type,versement', 'required', 'regex:/^[5-9]\d{7}$/'],
            'montant' => ['required', 'integer', 'min:100', 'max:100000000'],
            'nom_contact' => ['nullable', 'string', 'max:120'],
            'client_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'cree_le' => ['nullable', 'date'],
            'petit_montant_confirme' => ['nullable', 'boolean'],
        ], [
            'type.*' => 'Choisissez « Envoi UV », « Retour » ou « Versement ».',
            'pdv_numero.*' => 'Numéro du PDV invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9.',
            'montant.required' => 'Indiquez le montant.',
            'montant.integer' => 'Le montant doit être un nombre entier de francs.',
            'montant.min' => 'Montant trop petit.',
            'montant.max' => 'Montant trop grand (100 millions au plus).',
            'client_id.*' => 'Identifiant de demande manquant : mettez l’application à jour.',
        ]);
        if ($v->fails()) {
            return response()->json(['ok' => false, 'error' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $d = $v->validated();

        // Garde-fou « montant en milliers » de la caisse : 1 300 au lieu de 1 300 000
        if ($d['montant'] <= Caisse::PETIT_MONTANT_MAX && empty($d['petit_montant_confirme'])) {
            return response()->json([
                'ok' => false, 'code' => 'petit_montant',
                'error' => 'Montant très petit (' . number_format($d['montant'], 0, ',', ' ') . ' F) : confirmez qu’il ne s’agit pas de milliers.',
            ], 422);
        }

        // Un renvoi (réseau coupé avant la réponse) ne crée pas de deuxième demande
        $existante = Demande::where('commercial_id', $acces->commercial_id)->where('client_id', $d['client_id'])->first();
        if ($existante) {
            return response()->json(['ok' => true, 'doublon' => true, 'demande' => $existante->pourApi()], 200);
        }

        // Heure de saisie sur le téléphone (demande gardée hors connexion), bornée : ni future, ni de plus de 3 jours
        $quand = now();
        if (!empty($d['cree_le'])) {
            $t = Carbon::parse($d['cree_le'])->setTimezone(config('app.timezone'));
            if ($t->lte(now()->addMinutes(5)) && $t->gte(now()->subDays(3))) {
                $quand = $t->min(now());
            }
        }
        $journee = $quand->format('Y-m-d');

        try {
            $demande = DB::transaction(function () use ($acces, $d, $quand, $journee) {
                return Demande::create([
                    'tete_de_pont_id' => $acces->tete_de_pont_id,
                    'commercial_id' => $acces->commercial_id,
                    'acces_mobile_id' => $acces->id,
                    'journee' => $journee,
                    'heure' => $quand->format('H:i'),
                    'type' => $d['type'],
                    'pdv_numero' => $d['type'] === 'versement' ? '' : $d['pdv_numero'], // versement : espèces remises à la tête de pont, sans PDV
                    'nom_contact' => $d['type'] === 'versement' ? '' : ($d['nom_contact'] ?? ''),
                    'montant' => (int) $d['montant'],
                    'reference' => Demande::prochaineReference($acces->tete_de_pont_id, $journee, $d['type']),
                    'client_id' => $d['client_id'],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $existante = Demande::where('commercial_id', $acces->commercial_id)->where('client_id', $d['client_id'])->first();
            if ($existante) {
                return response()->json(['ok' => true, 'doublon' => true, 'demande' => $existante->pourApi()], 200);
            }
            return $this->erreur('Envoi simultané : réessayez.', 409);
        }

        $c = $acces->commercial;
        AuditLog::record(null, 'demande.creer', 'demande', $demande->id,
            "Demande {$demande->reference} de {$c?->nom} (application mobile) : " . Demande::TYPES[$demande->type] . ' de ' . number_format($demande->montant, 0, ',', ' ') . ' F' . ($demande->pdv_numero !== '' ? " pour le PDV {$demande->pdv_numero}" : ''),
            ['acces_mobile_id' => $acces->id], $acces->tete_de_pont_id);

        // SMS à la tête de pont après la réponse : le commercial n'attend pas l'API Orange
        $id = $demande->id;
        dispatch(function () use ($id) {
            if ($dem = Demande::with('teteDePont', 'commercial')->find($id)) {
                app(DemandeSmsService::class)->envoyer($dem);
            }
        })->afterResponse();

        return response()->json(['ok' => true, 'doublon' => false, 'demande' => $demande->pourApi()], 201);
    }

    // ------------------------------------------------------------------

    private function profil(AccesMobile $acces): array
    {
        $acces->loadMissing('commercial', 'teteDePont');
        $portefeuille = Pdv::where('commercial_id', $acces->commercial_id)->where('actif', true)
            ->orderBy('numero')->get(['numero', 'responsable'])
            ->map(fn ($p) => ['numero' => $p->numero, 'nom' => (string) $p->responsable])->values();
        return [
            'commercial' => ['nom' => $acces->commercial?->nom, 'numero' => $acces->commercial?->numero, 'telephone' => $acces->commercial?->telephone],
            'tete_de_pont' => ['nom' => $acces->teteDePont?->nom, 'numero' => $acces->teteDePont?->numero],
            'portefeuille' => $portefeuille,
            'petit_montant_max' => Caisse::PETIT_MONTANT_MAX,
        ];
    }

    private function session(Request $request): ?AccesMobile
    {
        $acces = AccesMobile::parSession((string) $request->bearerToken());
        if (!$acces || !$this->actif($acces) || $acces->estBloque()) {
            return null;
        }
        $acces->toucher();
        return $acces;
    }

    private function actif(AccesMobile $acces): bool
    {
        $acces->loadMissing('commercial', 'teteDePont');
        return $acces->actif && $acces->commercial?->actif && $acces->teteDePont?->actif;
    }

    private function sessionExpiree(): JsonResponse
    {
        return response()->json(['ok' => false, 'code' => 'session', 'error' => 'Session expirée : entrez à nouveau votre code PIN.'], 401);
    }

    private function erreur(string $message, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $message], $status);
    }

    /** « +223 94 95 22 21 », « 0022394952221 » → « 94952221 ». */
    public static function numero8(string $brut): string
    {
        $d = (string) preg_replace('/\D/', '', $brut);
        if (str_starts_with($d, '00223')) {
            $d = substr($d, 5);
        } elseif (strlen($d) === 11 && str_starts_with($d, '223')) {
            $d = substr($d, 3);
        }
        return $d;
    }

    private static function nettoyer(string $v): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($v, 'UTF-8'));
    }
}
