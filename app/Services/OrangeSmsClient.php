<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envoi de SMS par l'API Orange SMS (api.orange.com), repris du projet « SMS Manager » (App\Services\OrangeSmsClient) :
 * jeton OAuth2 « client_credentials » gardé 55 min en cache, puis POST outbound/requests.
 * Configuration : ORANGE_CLIENT_ID, ORANGE_CLIENT_SECRET, ORANGE_SENDER_NUMBER, ORANGE_SENDER_NAME (fichier .env).
 */
class OrangeSmsClient
{
    public function estConfigure(): bool
    {
        return (string) config('services.orange_sms.client_id') !== ''
            && (string) config('services.orange_sms.client_secret') !== ''
            && ltrim((string) config('services.orange_sms.sender_number'), '+') !== '';
    }

    public function send(string $recipient, string $message): array
    {
        if (!$this->estConfigure()) {
            throw new RuntimeException('La configuration Orange SMS est incomplète.');
        }
        $sender = ltrim((string) config('services.orange_sms.sender_number'), '+');
        $request = [
            'address' => 'tel:' . self::toE164($recipient),
            'senderAddress' => 'tel:+' . $sender,
            'outboundSMSTextMessage' => ['message' => $message],
        ];
        if ((string) config('services.orange_sms.sender_name') !== '') {
            $request['senderName'] = config('services.orange_sms.sender_name');
        }
        $response = Http::withOptions($this->options())->withToken($this->accessToken())->acceptJson()
            ->withHeaders(['X-Orange-Client-ID' => config('services.orange_sms.client_id')])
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
        $cc = ltrim((string) config('services.orange_sms.country_code', '223'), '+');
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
                ->withBasicAuth(config('services.orange_sms.client_id'), config('services.orange_sms.client_secret'))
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
            throw new RuntimeException("Échec Orange SMS pendant l'{$operation} (HTTP {$response->status()}).");
        }
    }
}
