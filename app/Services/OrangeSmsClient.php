<?php

namespace App\Services;

use App\Models\Parametre;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envoi de SMS par l'API Orange SMS (api.orange.com), repris du projet « SMS Manager » (App\Services\OrangeSmsClient) :
 * jeton OAuth2 « client_credentials » gardé 55 min en cache, puis POST outbound/requests.
 * Configuration : Paramètres › SMS Orange (table parametres, secret chiffré avec APP_KEY) ;
 * à défaut, ORANGE_CLIENT_ID, ORANGE_CLIENT_SECRET, ORANGE_SENDER_NUMBER, ORANGE_SENDER_NAME du fichier .env.
 */
class OrangeSmsClient
{
    /** Clés des paramètres (préfixe orange_sms_) ; le secret est stocké chiffré. */
    public const CLES = ['client_id', 'client_secret', 'sender_number', 'sender_name', 'country_code'];

    /** Valeur d'un réglage : page Paramètres d'abord, puis .env. */
    public static function reglage(string $cle): string
    {
        $v = Parametre::lire('orange_sms_' . $cle);
        if ($v !== null && $v !== '') {
            if ($cle === 'client_secret') {
                try {
                    return Crypt::decryptString($v);
                } catch (DecryptException) {
                    return ''; // APP_KEY changée : le secret doit être ressaisi
                }
            }
            return $v;
        }
        return (string) config('services.orange_sms.' . $cle, $cle === 'country_code' ? '223' : '');
    }

    /** « 1 » par défaut : l'envoi peut être coupé dans Paramètres › SMS Orange sans effacer les identifiants. */
    public static function estActif(): bool
    {
        return Parametre::lire('orange_sms_actif', '1') === '1';
    }

    public function estConfigure(): bool
    {
        return self::reglage('client_id') !== ''
            && self::reglage('client_secret') !== ''
            && ltrim(self::reglage('sender_number'), '+') !== '';
    }

    /** Identifiants changés : le jeton OAuth en cache ne vaut plus. */
    public static function oublierJeton(): void
    {
        Cache::forget('orange_sms.access_token');
    }

    public function send(string $recipient, string $message): array
    {
        if (!$this->estConfigure()) {
            throw new RuntimeException('La configuration Orange SMS est incomplète.');
        }
        $sender = ltrim(self::reglage('sender_number'), '+');
        $request = [
            'address' => 'tel:' . self::toE164($recipient),
            'senderAddress' => 'tel:+' . $sender,
            'outboundSMSTextMessage' => ['message' => $message],
        ];
        if (self::reglage('sender_name') !== '') {
            $request['senderName'] = self::reglage('sender_name');
        }
        $response = Http::withOptions($this->options())->withToken($this->accessToken())->acceptJson()
            ->withHeaders(['X-Orange-Client-ID' => self::reglage('client_id')])
            ->post('https://api.orange.com/smsmessaging/v1/outbound/tel%3A%2B' . urlencode($sender) . '/requests', [
                'outboundSMSMessageRequest' => $request,
            ]);
        if ($response->status() === 401) {
            Cache::forget('orange_sms.access_token'); // jeton expiré ou révoqué : redemandé au prochain essai
        }
        $this->assertSuccessful($response, 'envoi');
        return $response->json() ?: [];
    }

    /** Numéro au format international : « 77 98 99 26 » → « +22377989926 ». */
    public static function toE164(string $value): string
    {
        $value = trim($value);
        $hasPlus = str_starts_with($value, '+');
        $digits = (string) preg_replace('/\D+/', '', $value);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hasPlus = true;
        }
        $cc = ltrim(self::reglage('country_code') ?: '223', '+');
        if (!$hasPlus && !str_starts_with($digits, $cc)) {
            $digits = $cc . ltrim($digits, '0');
        }
        if (!preg_match('/^[1-9]\d{7,14}$/', $digits)) {
            throw new RuntimeException('Le numéro de téléphone est invalide.');
        }
        return '+' . $digits;
    }

    private function accessToken(): string
    {
        return Cache::remember('orange_sms.access_token', 3300, function (): string {
            $response = Http::withOptions($this->options())
                ->withBasicAuth(self::reglage('client_id'), self::reglage('client_secret'))
                ->asForm()->post('https://api.orange.com/oauth/v3/token', ['grant_type' => 'client_credentials']);
            $this->assertSuccessful($response, 'authentification');
            return (string) $response->json('access_token');
        });
    }

    private function options(): array
    {
        $verify = config('services.orange_sms.verify');
        return ['verify' => $verify ?: true, 'timeout' => 30];
    }

    private function assertSuccessful(Response $response, string $operation): void
    {
        if (!$response->successful()) {
            $detail = (string) ($response->json('requestError.serviceException.text')
                ?? $response->json('requestError.policyException.text')
                ?? $response->json('error_description') ?? $response->json('message') ?? '');
            $aide = match (true) {
                $response->status() === 401 && $operation === 'authentification' => ' Identifiants (Client ID / secret) refusés par Orange.',
                $response->status() === 403 => ' Accès refusé : vérifiez le numéro expéditeur et le solde de SMS du contrat Orange.',
                default => '',
            };
            throw new RuntimeException("Échec Orange SMS pendant l'{$operation} (HTTP {$response->status()})." . $aide . ($detail !== '' ? ' ' . mb_substr($detail, 0, 150) : ''));
        }
    }
}
