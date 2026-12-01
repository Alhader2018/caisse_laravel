<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RelaisTelephone;
use App\Models\SmsRecu;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Réception des SMS envoyés par l'application Android « Relais SMS ».
 * Authentification : en-tête « Authorization: Bearer <jeton> », avec
 *  - le jeton d'un téléphone (Paramètres › Relais SMS) : SMS rattaché à la tête de pont de ce téléphone ;
 *  - ou le jeton global SMS_RELAIS_TOKEN du .env : SMS sans tête de pont, visible par l'admin seul.
 */
class SmsRelaisController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $telephone = $this->authentifier($request);
        if ($telephone === false) {
            return $this->refus();
        }

        // Caractères de contrôle (octet nul, etc.) et UTF-8 invalide retirés : ils feraient échouer
        // l'enregistrement (PostgreSQL refuse \0) et bloqueraient ce SMS sur le téléphone.
        $request->merge([
            'expediteur' => self::nettoyer($request->input('expediteur')),
            'message' => self::nettoyer($request->input('message')),
            'appareil' => self::nettoyer($request->input('appareil')),
        ]);

        $validator = Validator::make($request->all(), [
            'expediteur' => ['required', 'string', 'max:50'],
            'message' => ['required', 'string', 'max:5000'],
            'recu_le' => ['required', 'date'],
            'appareil' => ['nullable', 'string', 'max:100'],
            'id' => ['nullable', 'string', 'max:64'],
            'rattrapage' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return response()->json(['ok' => false, 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();

        // Heure ramenée au fuseau de l'application (Africa/Bamako), à la seconde, pour une empreinte stable
        $recuLe = Carbon::parse($data['recu_le'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $expediteur = trim($data['expediteur']);
        $message = $data['message'];
        $tdpId = $telephone?->tete_de_pont_id;

        // Rattrapage (SMS des dernières heures ou d'une date précise, relus dans la boîte de réception du téléphone) :
        // le SMS a peut-être déjà été relayé à sa réception, avec un autre identifiant et une heure qui peut
        // différer de quelques secondes. Même texte, même tête de pont, à 2 minutes près = déjà reçu.
        if (!empty($data['rattrapage'])) {
            $t = Carbon::parse($recuLe);
            $existant = SmsRecu::query()
                ->where('tete_de_pont_id', $tdpId)
                ->where('message', $message)
                ->whereBetween('recu_le', [$t->copy()->subMinutes(2)->format('Y-m-d H:i:s'), $t->copy()->addMinutes(2)->format('Y-m-d H:i:s')])
                ->first();
            if ($existant) {
                return response()->json(['ok' => true, 'id' => $existant->id, 'doublon' => true], 200);
            }
        }

        // firstOrCreate passe par createOrFirst : deux envois simultanés du même SMS ne provoquent pas d'erreur
        $sms = SmsRecu::firstOrCreate(
            ['empreinte' => SmsRecu::empreinte($tdpId, $expediteur, $message, $recuLe)],
            ['tete_de_pont_id' => $tdpId, 'relais_telephone_id' => $telephone?->id, 'expediteur' => $expediteur, 'message' => $message, 'recu_le' => $recuLe, 'appareil' => $data['appareil'] ?? null],
        );

        return response()->json(
            ['ok' => true, 'id' => $sms->id, 'doublon' => !$sms->wasRecentlyCreated],
            $sms->wasRecentlyCreated ? 201 : 200,
        );
    }

    /**
     * Signal de vie envoyé régulièrement par le téléphone, même sans SMS (nuit, journée calme).
     * La réponse transmet au téléphone les réglages gérés depuis la caisse (expéditeurs autorisés, nom) :
     * une modification faite dans Paramètres › Relais SMS est appliquée sans toucher au téléphone.
     */
    public function ping(Request $request): JsonResponse
    {
        $telephone = $this->authentifier($request);
        if ($telephone === false) {
            return $this->refus();
        }
        if ($telephone === null) {
            return response()->json(['ok' => true]);
        }
        if ($request->has('expediteurs_ignores')) {
            $telephone->forceFill(['expediteurs_ignores' => self::ignores($request->input('expediteurs_ignores'))])->saveQuietly();
        }
        return response()->json([
            'ok' => true,
            'appareil' => $telephone->nom,
            'tete_de_pont' => $telephone->teteDePont?->nom,
            'expediteurs' => $telephone->listeEffective(), // vide = tous les SMS
        ]);
    }

    /**
     * Retourne le téléphone du jeton (null pour le jeton global), ou false si le jeton est refusé
     * (inconnu, téléphone retiré ou tête de pont désactivée). Met à jour le dernier contact du téléphone.
     */
    private function authentifier(Request $request): RelaisTelephone|null|false
    {
        $fourni = (string) $request->bearerToken();
        $telephone = RelaisTelephone::parJeton($fourni);
        if ($telephone && $telephone->teteDePont?->actif) {
            // Une écriture par minute au plus
            if (!$telephone->dernier_contact_le || $telephone->dernier_contact_le->lt(now()->subMinute())) {
                $telephone->forceFill(['dernier_contact_le' => now()])->saveQuietly();
            }
            return $telephone;
        }
        $global = (string) config('services.sms_relais.token');
        if ($global !== '' && $fourni !== '' && hash_equals($global, $fourni)) {
            return null;
        }
        return false;
    }

    /**
     * Expéditeurs ignorés signalés par le téléphone, assainis : 30 au plus, noms et codes courts seulement
     * (un numéro de téléphone de particulier n'est jamais conservé, même si le téléphone l'envoyait).
     */
    private static function ignores(mixed $brut): array
    {
        $resultat = [];
        foreach (array_slice(is_array($brut) ? $brut : [], 0, 30) as $i) {
            $exp = is_array($i) ? trim((string) self::nettoyer((string) ($i['expediteur'] ?? ''))) : '';
            $chiffres = preg_replace('/\D/', '', $exp);
            $deService = preg_match('/\p{L}/u', $exp) || (strlen($chiffres) >= 1 && strlen($chiffres) <= 6);
            if ($exp === '' || mb_strlen($exp) > 50 || !$deService) {
                continue;
            }
            try {
                $dernier = Carbon::parse((string) ($i['dernier'] ?? ''))->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                $dernier = null;
            }
            $resultat[] = ['expediteur' => $exp, 'nombre' => max(0, min(1000000, (int) ($i['nombre'] ?? 0))), 'dernier' => $dernier];
        }
        return $resultat;
    }

    private function refus(): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => 'Jeton invalide.'], 401);
    }

    private static function nettoyer(mixed $valeur): mixed
    {
        if (!is_string($valeur)) {
            return $valeur;
        }
        $valeur = mb_scrub($valeur, 'UTF-8');
        // Garde tabulations et retours à la ligne, retire les autres caractères de contrôle
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $valeur);
    }
}
