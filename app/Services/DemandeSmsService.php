<?php

namespace App\Services;

use App\Models\Demande;
use Throwable;

/**
 * Envoie à la tête de pont le SMS d'une demande (API Orange SMS) et note le résultat sur la demande.
 * Appelé juste après la réponse à l'application (le commercial n'attend pas Orange),
 * puis toutes les 5 minutes par « demandes:renvoyer-sms » pour les SMS en échec (5 essais au plus, 24 h).
 */
class DemandeSmsService
{
    public const ESSAIS_MAX = 5;

    public function __construct(private OrangeSmsClient $client) {}

    public function envoyer(Demande $demande): void
    {
        if ($demande->sms_statut === 'envoye') {
            return;
        }
        if (!OrangeSmsClient::estActif()) {
            $demande->forceFill(['sms_statut' => 'desactive', 'sms_erreur' => 'Envoi des SMS coupé dans Paramètres › SMS Orange.'])->save();
            return;
        }
        if (!$this->client->estConfigure()) {
            $demande->forceFill(['sms_statut' => 'desactive', 'sms_erreur' => 'API Orange SMS non configurée (Paramètres › SMS Orange).'])->save();
            return;
        }
        $numero = (string) $demande->teteDePont?->numero;
        if (strlen(preg_replace('/\D/', '', $numero)) < 8) {
            $demande->forceFill(['sms_statut' => 'echec', 'sms_erreur' => 'La tête de pont n’a pas de numéro de téléphone.'])->save();
            return;
        }
        try {
            $this->client->send($numero, $demande->texteSms());
            $demande->forceFill(['sms_statut' => 'envoye', 'sms_envoye_le' => now(), 'sms_erreur' => null, 'sms_essais' => $demande->sms_essais + 1])->save();
        } catch (Throwable $e) {
            $demande->forceFill(['sms_statut' => 'echec', 'sms_erreur' => mb_substr($e->getMessage(), 0, 250), 'sms_essais' => $demande->sms_essais + 1])->save();
            report($e);
        }
    }

    /** SMS à renvoyer : en échec ou jamais partis, de moins de 24 h, moins de 5 essais. */
    public function renvoyerEnAttente(): int
    {
        $n = 0;
        Demande::query()
            ->whereIn('sms_statut', ['a_envoyer', 'echec'])
            ->where('sms_essais', '<', self::ESSAIS_MAX)
            ->where('created_at', '>=', now()->subDay())
            ->where('created_at', '<=', now()->subMinute()) // laisse le premier envoi se faire
            ->orderBy('id')->limit(100)->get()
            ->each(function (Demande $d) use (&$n) {
                $this->envoyer($d);
                $n++;
            });
        return $n;
    }
}
