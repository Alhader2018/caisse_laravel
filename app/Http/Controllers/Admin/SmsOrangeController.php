<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Demande;
use App\Models\Parametre;
use App\Services\DemandeSmsService;
use App\Services\OrangeSmsClient;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Paramètres › SMS Orange (administrateur) : identifiants de l'API Orange SMS utilisés pour prévenir
 * la tête de pont à chaque demande d'un commercial. Remplacent ceux du fichier .env ; le secret est
 * chiffré en base (APP_KEY) et n'est jamais réaffiché.
 */
class SmsOrangeController extends Controller
{
    public function index(Request $request)
    {
        $depuis = now()->subDays(7);
        $base = fn () => Demande::where('created_at', '>=', $depuis);
        return view('admin.sms-orange', [
            'reglages' => [
                'client_id' => OrangeSmsClient::reglage('client_id'),
                'sender_number' => OrangeSmsClient::reglage('sender_number'),
                'sender_name' => OrangeSmsClient::reglage('sender_name'),
                'country_code' => OrangeSmsClient::reglage('country_code') ?: '223',
            ],
            'secretEnregistre' => OrangeSmsClient::reglage('client_secret') !== '',
            'secretIllisible' => Parametre::lire('orange_sms_client_secret') !== null && OrangeSmsClient::reglage('client_secret') === '',
            'depuisEnv' => Parametre::lire('orange_sms_client_id') === null && (string) config('services.orange_sms.client_id') !== '',
            'actif' => OrangeSmsClient::estActif(),
            'numeroTest' => (string) Context::tdp($request->user())?->numero,
            'configure' => app(OrangeSmsClient::class)->estConfigure(),
            'stats' => [
                'envoye' => $base()->where('sms_statut', 'envoye')->count(),
                'echec' => $base()->where('sms_statut', 'echec')->count(),
                'a_envoyer' => $base()->where('sms_statut', 'a_envoyer')->count(),
                'desactive' => $base()->where('sms_statut', 'desactive')->count(),
            ],
            'erreurs' => $base()->whereIn('sms_statut', ['echec', 'desactive'])->whereNotNull('sms_erreur')
                ->with('teteDePont:id,nom')->latest('id')->limit(5)->get(['id', 'reference', 'tete_de_pont_id', 'sms_erreur', 'created_at']),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._-]*$/'],
            'client_secret' => ['nullable', 'string', 'max:200'],
            'sender_number' => ['nullable', 'string', 'max:20', 'regex:/^\+?\d{4,15}$/'],
            'sender_name' => ['nullable', 'string', 'max:11', 'regex:/^[A-Za-z0-9 ]*$/'],
            'country_code' => ['nullable', 'regex:/^\d{1,4}$/'],
        ], [
            'client_id.regex' => 'Client ID invalide (lettres, chiffres, point, tiret).',
            'sender_number.regex' => 'Numéro expéditeur invalide : chiffres uniquement, ex. 2230000.',
            'sender_name.max' => 'Nom d’expéditeur : 11 caractères au plus (règle Orange).',
            'sender_name.regex' => 'Nom d’expéditeur : lettres, chiffres et espaces uniquement.',
            'country_code.regex' => 'Indicatif pays invalide (ex. 223).',
        ]);

        Parametre::ecrire('orange_sms_actif', $request->boolean('actif') ? '1' : '0');
        Parametre::ecrire('orange_sms_client_id', trim((string) ($data['client_id'] ?? '')));
        Parametre::ecrire('orange_sms_sender_number', ltrim(trim((string) ($data['sender_number'] ?? '')), '+'));
        Parametre::ecrire('orange_sms_sender_name', trim((string) ($data['sender_name'] ?? '')));
        Parametre::ecrire('orange_sms_country_code', trim((string) ($data['country_code'] ?? '')));
        // Secret : champ vide = on garde l'actuel ; case « effacer » pour le retirer
        $secret = trim((string) ($data['client_secret'] ?? ''));
        if ($secret !== '') {
            Parametre::ecrire('orange_sms_client_secret', Crypt::encryptString($secret));
        } elseif ($request->boolean('effacer_secret')) {
            Parametre::ecrire('orange_sms_client_secret', null);
        }
        OrangeSmsClient::oublierJeton();

        AuditLog::record($request->user(), 'sms_orange.update', 'parametres', 'sms_orange',
            'Réglages SMS Orange enregistrés (envoi ' . ($request->boolean('actif') ? 'activé' : 'coupé') . ', expéditeur '
            . (OrangeSmsClient::reglage('sender_number') ?: '—') . ($secret !== '' ? ', nouveau secret' : '') . ')');

        return redirect()->route('admin.sms-orange')->with('success', 'Réglages SMS Orange enregistrés.');
    }

    public function test(Request $request, OrangeSmsClient $client)
    {
        $data = $request->validate(['numero' => ['required', 'string', 'max:20']], ['numero.required' => 'Indiquez le numéro qui recevra le SMS de test.']);
        if (!$client->estConfigure()) {
            return back()->withInput()->with('error', 'Renseignez d’abord le Client ID, le secret et le numéro expéditeur, puis enregistrez.');
        }
        try {
            $client->send($data['numero'], 'SYDRACI : SMS de test de la caisse (' . now()->format('d/m H:i') . '). La configuration Orange SMS fonctionne.');
        } catch (Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
        AuditLog::record($request->user(), 'sms_orange.test', 'parametres', 'sms_orange', 'SMS de test envoyé au ' . $data['numero']);
        return back()->withInput()->with('success', 'SMS de test envoyé au ' . $data['numero'] . '.');
    }

    public function renvoyer(Request $request, DemandeSmsService $sms)
    {
        // Les SMS coupés ou sans configuration repartent aussi, maintenant que les réglages sont faits
        Demande::where('created_at', '>=', now()->subDay())->whereIn('sms_statut', ['desactive', 'echec'])
            ->update(['sms_statut' => 'echec', 'sms_essais' => 0]);
        $n = 0;
        Demande::with('teteDePont', 'commercial')->where('created_at', '>=', now()->subDay())
            ->where('sms_statut', 'echec')->orderBy('id')->limit(100)->get()
            ->each(function (Demande $d) use ($sms, &$n) {
                $sms->envoyer($d);
                $n += $d->sms_statut === 'envoye' ? 1 : 0;
            });
        AuditLog::record($request->user(), 'sms_orange.renvoyer', 'parametres', 'sms_orange', "{$n} SMS de demandes renvoyés");
        return back()->with('success', $n > 0 ? "{$n} SMS renvoyé(s) aux têtes de pont." : 'Aucun SMS n’a pu partir : voir les erreurs ci-dessous.');
    }
}
