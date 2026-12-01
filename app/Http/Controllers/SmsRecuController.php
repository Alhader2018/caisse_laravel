<?php

namespace App\Http\Controllers;

use App\Models\SmsRecu;
use App\Models\TeteDePont;
use App\Support\Context;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * SMS de l'opérateur relayés depuis le téléphone de la tête de pont : consultation seule.
 * Chacun ne voit que les SMS de sa tête de pont (l'admin : celle choisie dans la barre du haut).
 */
class SmsRecuController extends Controller
{
    public function index(Request $request): View
    {
        $date = self::dateValide($request->query('date')) ?? now()->toDateString();
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 100));

        $user = $request->user();
        $tdpId = Context::tdpId($user);

        $query = SmsRecu::query()
            ->visiblesPour($user, $tdpId)
            ->whereBetween('recu_le', [$date . ' 00:00:00', $date . ' 23:59:59'])
            ->orderByDesc('recu_le')->orderByDesc('id');

        if ($q !== '') {
            // Insensible à la casse sur toutes les bases (LIKE est sensible à la casse sous PostgreSQL),
            // et % ou _ tapés par l'utilisateur sont cherchés tels quels (échappés avec « ! »).
            $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $chiffres = preg_replace('/\D+/', '', $q);
            $query->where(function ($w) use ($like, $q, $chiffres) {
                $w->whereRaw("LOWER(expediteur) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(message) LIKE ? ESCAPE '!'", [$like]);
                // « 25 000 », « 25.000 » ou « 25000 » : on compare aussi sans séparateurs
                if ($chiffres !== '' && preg_match('/^[\d\s.,]+$/', $q)) {
                    $w->orWhereRaw("REPLACE(REPLACE(REPLACE(message, ' ', ''), '.', ''), ',', '') LIKE ?", ['%' . $chiffres . '%']);
                }
            });
        }

        // Seuls les SMS des numéros de l'annuaire (PDV, commerciaux, têtes de pont) sont affichés ;
        // les autres sont comptés et restent consultables avec « Afficher aussi les autres expéditeurs ».
        $tous = $request->boolean('tous');
        $sms = $query->limit(5000)->get();
        [$annuaire, $autres] = $sms->partition(fn (SmsRecu $s) => $s->estDeLAnnuaire());
        $smsList = ($tous ? $sms : $annuaire)->take(500)->values();

        $dernier = SmsRecu::where('tete_de_pont_id', $tdpId ?? 0)->max('recu_le');
        $tdp = $tdpId ? TeteDePont::find($tdpId) : null;

        return view('sms.index', [
            'tdpNom' => $tdp?->nom ?? '',
            // Santé du relais : dernier contact de chaque téléphone (SMS ou signal de vie), pas le dernier SMS,
            // pour ne pas alerter à tort la nuit ou pendant une période calme
            'telephones' => $tdp ? $tdp->relaisTelephones()->orderBy('nom')->get() : collect(),
            'smsList' => $smsList,
            'tous' => $tous,
            'nbHorsAnnuaire' => $autres->count(),
            'date' => $date,
            'q' => $q,
            'dernier' => $dernier ? Carbon::parse($dernier) : null,
            'estAujourdhui' => $date === now()->toDateString(),
        ]);
    }

    /**
     * Alerte « nouveau SMS » sur toutes les pages : SMS visibles arrivés après l'identifiant `apres`
     * (mêmes droits que la page). Sans `apres`, ne renvoie que le dernier identifiant (point de départ).
     */
    public function nouveaux(Request $request): JsonResponse
    {
        $user = $request->user();
        $visibles = fn () => SmsRecu::query()->visiblesPour($user, Context::tdpId($user));
        $dernierId = (int) $visibles()->max('id');
        $apres = $request->query('apres');

        $sms = [];
        if (is_numeric($apres)) {
            $sms = $visibles()->where('id', '>', (int) $apres)->orderByDesc('id')->limit(200)->get()
                ->filter(fn (SmsRecu $s) => $s->estDeLAnnuaire())->take(20)->values()
                ->map(fn (SmsRecu $s) => [
                    'id' => $s->id,
                    'heure' => $s->recu_le->format('H:i'),
                    'expediteur' => $s->expediteur,
                    'extrait' => mb_strimwidth(preg_replace('/\s+/u', ' ', $s->message), 0, 140, '…'),
                ])->all();
        }

        return response()->json(['dernier_id' => $dernierId, 'sms' => $sms])->header('Cache-Control', 'no-store');
    }

    /** SMS du jour (texte complet) pour le panneau de la page Saisie : mêmes droits que la page SMS reçus. */
    public function jour(Request $request): JsonResponse
    {
        $user = $request->user();
        $date = now()->toDateString();
        $sms = SmsRecu::query()->visiblesPour($user, Context::tdpId($user))
            ->whereBetween('recu_le', [$date . ' 00:00:00', $date . ' 23:59:59'])
            ->orderByDesc('recu_le')->orderByDesc('id')->limit(2000)->get()
            ->filter(fn (SmsRecu $s) => $s->estDeLAnnuaire())->take(200)->values()
            ->map(fn (SmsRecu $s) => [
                'id' => $s->id,
                'heure' => $s->recu_le->format('H:i'),
                'expediteur' => $s->expediteur,
                'message' => $s->message,
                'recent' => $s->recu_le->gte(now()->subMinutes(10)),
            ]);
        return response()->json(['sms' => $sms])->header('Cache-Control', 'no-store');
    }

    /** Date AAAA-MM-JJ réellement existante (refuse 2026-02-30 ou 2026-13-01), sinon null. */
    private static function dateValide(mixed $date): ?string
    {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $d && $d->format('Y-m-d') === $date ? $date : null;
    }
}
