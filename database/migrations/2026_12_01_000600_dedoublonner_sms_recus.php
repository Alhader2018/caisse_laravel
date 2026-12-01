<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doublons de « SMS reçus » : certains téléphones signalent deux fois le même SMS, et l'application Relais SMS
 * lui donnait deux identifiants, donc deux empreintes. On garde le premier enregistré de chaque SMS (même tête
 * de pont, même expéditeur, même texte, même seconde), on supprime les autres, puis on recalcule l'empreinte de
 * tous les SMS sans l'identifiant du téléphone (nouvelle règle de SmsRecu::empreinte).
 */
return new class extends Migration
{
    public function up(): void
    {
        $vus = [];
        $aSupprimer = [];
        $aRecalculer = [];

        DB::table('sms_recus')->orderBy('id')->select(['id', 'tete_de_pont_id', 'expediteur', 'message', 'recu_le', 'empreinte'])
            ->chunkById(1000, function ($lot) use (&$vus, &$aSupprimer, &$aRecalculer) {
                foreach ($lot as $sms) {
                    $recuLe = substr((string) $sms->recu_le, 0, 19); // « AAAA-MM-JJ HH:MM:SS », sans conversion de fuseau
                    $base = $sms->expediteur . '|' . $sms->message . '|' . $recuLe;
                    if ($sms->tete_de_pont_id) {
                        $base = $sms->tete_de_pont_id . '|' . $base;
                    }
                    $empreinte = hash('sha256', $base);
                    if (isset($vus[$empreinte])) {
                        $aSupprimer[] = $sms->id;
                    } else {
                        $vus[$empreinte] = true;
                        if ($sms->empreinte !== $empreinte) {
                            $aRecalculer[$sms->id] = $empreinte;
                        }
                    }
                }
            });

        DB::transaction(function () use ($aSupprimer, $aRecalculer) {
            foreach (array_chunk($aSupprimer, 500) as $ids) {
                DB::table('sms_recus')->whereIn('id', $ids)->delete();
            }
            // En deux temps pour ne jamais heurter l'index unique (une ancienne empreinte = une nouvelle d'un autre SMS)
            foreach ($aRecalculer as $id => $empreinte) {
                DB::table('sms_recus')->where('id', $id)->update(['empreinte' => 'tmp' . substr(hash('sha256', 'tmp' . $id), 3)]);
            }
            foreach ($aRecalculer as $id => $empreinte) {
                DB::table('sms_recus')->where('id', $id)->update(['empreinte' => $empreinte]);
            }
        });
    }

    public function down(): void
    {
        // Les doublons supprimés ne peuvent pas être recréés.
    }
};
