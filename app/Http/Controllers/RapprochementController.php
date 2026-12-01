<?php

namespace App\Http\Controllers;

use App\Models\Operation;
use App\Models\SmsRecu;
use App\Models\TeteDePont;
use App\Support\Context;
use Illuminate\Http\Request;

/**
 * Rapprochement avec l'extraction opérateur : le fichier .xlsx / .csv est lu
 * dans le navigateur (jamais envoyé au serveur) ; le serveur fournit le journal validé.
 */
class RapprochementController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        return view('rapprochement.index', [
            'tdp' => Context::tdp($user),
            'journee' => Context::journee($user),
        ]);
    }

    public function operations(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $journee = (string) $request->query('journee', Context::journee($user));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $journee)) {
            $journee = Context::journee($user);
        }
        $ops = Operation::where('tete_de_pont_id', $tdp?->id ?? 0)->whereDate('journee', $journee)
            ->where('statut', 'validee')->orderBy('heure')->get();

        // SMS de la journée (numéros de l'annuaire, comme la page « SMS reçus ») à rapprocher du relevé opérateur
        $sms = SmsRecu::where('tete_de_pont_id', $tdp?->id ?? 0)
            ->whereBetween('recu_le', [$journee . ' 00:00:00', $journee . ' 23:59:59'])
            ->orderBy('recu_le')->limit(3000)->get()
            ->filter(fn (SmsRecu $s) => $s->estDeLAnnuaire())
            ->map(fn (SmsRecu $s) => self::smsJson($s))
            ->values();

        return response()->json([
            'journee' => $journee,
            'tdp' => $tdp ? ['id' => $tdp->id, 'code' => $tdp->code, 'nom' => $tdp->nom, 'sheet_name' => $tdp->sheet_name, 'numero' => $tdp->numero] : null,
            'tdpNumeros' => TeteDePont::where('numero', '<>', '')->pluck('numero')->values(),
            'sms' => $sms,
            'operations' => $ops->map(fn (Operation $o) => [
                'id' => $o->id, 'heure' => $o->heure, 'type_op' => $o->type_op, 'reglement' => $o->reglement,
                'pdv_numero' => (string) $o->pdv_numero, 'compte_libelle' => $o->compte_libelle, 'montant' => $o->montant,
                'reference_op' => $o->reference_op, 'statut' => $o->statut, 'label' => $o->shortLabel(),
            ])->values(),
        ]);
    }

    /**
     * SMS des numéros de l'annuaire sur la période du relevé chargé (31 jours au plus) :
     * audit des retours PDV, fait uniquement à partir des SMS et du relevé de l'opérateur.
     */
    public function sms(Request $request)
    {
        $tdp = Context::tdp($request->user());
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
        $du = $date($request->query('du')) ?? now()->toDateString();
        $au = $date($request->query('au')) ?? $du;
        if ($au < $du) {
            [$du, $au] = [$au, $du];
        }
        $au = min($au, date('Y-m-d', strtotime($du . ' +30 days')));

        $sms = SmsRecu::where('tete_de_pont_id', $tdp?->id ?? 0)
            ->whereBetween('recu_le', [$du . ' 00:00:00', $au . ' 23:59:59'])
            ->orderBy('recu_le')->limit(20000)->get()
            ->filter(fn (SmsRecu $s) => $s->estDeLAnnuaire())
            ->map(fn (SmsRecu $s) => self::smsJson($s))
            ->values();

        return response()->json(['du' => $du, 'au' => $au, 'sms' => $sms]);
    }

    private static function smsJson(SmsRecu $s): array
    {
        return ['id' => $s->id, 'date' => $s->recu_le->format('Y-m-d'), 'heure' => $s->recu_le->format('H:i:s'),
            'expediteur' => $s->expediteur, 'message' => $s->message];
    }
}
