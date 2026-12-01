<?php

namespace App\Http\Controllers;

use App\Models\Commercial;
use App\Models\Pdv;
use App\Models\SmsRecu;
use App\Models\TeteDePont;
use App\Support\Caisse;
use App\Support\Context;
use App\Support\XlsxWriter;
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

        self::rechercher($query, $q);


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

    /**
     * Export Excel (.xlsx) des SMS reçus sur une période (92 jours au plus), avec les mêmes droits et filtres
     * que la page : recherche, et seuls les numéros de l'annuaire sauf « tous ». Le nom du contact
     * (responsable du PDV, commercial ou tête de pont) est ajouté quand le numéro est connu.
     */
    public function export(Request $request)
    {
        $du = self::dateValide($request->query('du')) ?? now()->toDateString();
        $au = self::dateValide($request->query('au')) ?? $du;
        if ($au < $du) {
            [$du, $au] = [$au, $du];
        }
        if (Carbon::parse($du)->diffInDays(Carbon::parse($au)) > 92) {
            $au = Carbon::parse($du)->addDays(92)->toDateString();   // 3 mois au plus par fichier
        }
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $tous = $request->boolean('tous');

        $user = $request->user();
        $tdpId = Context::tdpId($user);
        $query = SmsRecu::query()->visiblesPour($user, $tdpId)
            ->whereBetween('recu_le', [$du . ' 00:00:00', $au . ' 23:59:59'])
            ->with('teteDePont:id,nom');
        self::rechercher($query, $q);

        $contacts = self::contactsConnus();
        $nom = 'sms_recus_' . ($tdpId ? (TeteDePont::find($tdpId)?->code ?? 'tdp') . '_' : '') . $du . ($au !== $du ? '_' . $au : '');
        $nom = preg_replace('/[^A-Za-z0-9_.-]+/', '-', $nom);

        $lignes = function (callable $ecrire) use ($query, $tous, $contacts) {
            $n = 0;
            foreach ($query->lazyById(1000) as $sms) {
                if (!$tous && !$sms->estDeLAnnuaire()) {
                    continue;
                }
                $chiffres = preg_replace('/\D/', '', $sms->expediteur);
                $ecrire([
                    $sms->recu_le, $sms->expediteur,
                    strlen($chiffres) >= 8 ? ($contacts[substr($chiffres, -8)] ?? '') : '',
                    $sms->message, $sms->teteDePont?->nom ?? 'Jeton global', (string) $sms->appareil,
                ]);
                if (++$n >= 100000) {
                    break;
                }
            }
        };
        $titres = ['Reçu le', 'Expéditeur', 'Contact (annuaire)', 'Message', 'Tête de pont', 'Téléphone relais'];

        if (!XlsxWriter::disponible()) {
            // Serveur sans l'extension zip : CSV « ; » lisible par Excel
            return response()->streamDownload(function () use ($lignes, $titres) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                Caisse::csv($out, $titres);
                $lignes(function (array $l) use ($out) {
                    $l[0] = $l[0]->format('d/m/Y H:i:s');
                    Caisse::csv($out, $l);
                });
                fclose($out);
            }, $nom . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $xlsx = (new XlsxWriter('SMS reçus'))
            ->colonne($titres[0], 'date', 20)->colonne($titres[1], 'texte', 16)->colonne($titres[2], 'texte', 26)
            ->colonne($titres[3], 'long', 80)->colonne($titres[4], 'texte', 18)->colonne($titres[5], 'texte', 18);
        $lignes(fn (array $l) => $xlsx->ligne($l));

        return response()->download($xlsx->enregistrer(), $nom . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /** Recherche de la page SMS reçus : numéro, texte ou montant (avec ou sans séparateurs). */
    private static function rechercher($query, string $q): void
    {
        if ($q === '') {
            return;
        }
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

    /** @return array<string, string> 8 derniers chiffres du numéro → nom du contact (PDV, commercial, tête de pont) */
    private static function contactsConnus(): array
    {
        $index = [];
        $ajouter = function (?string $numero, string $nom) use (&$index) {
            $chiffres = preg_replace('/\D/', '', (string) $numero);
            if (strlen($chiffres) >= 8 && $nom !== '' && !isset($index[substr($chiffres, -8)])) {
                $index[substr($chiffres, -8)] = $nom;
            }
        };
        foreach (TeteDePont::query()->get(['nom', 'numero']) as $t) {
            $ajouter($t->numero, 'Tête de pont ' . $t->nom);
        }
        foreach (Commercial::query()->get(['nom', 'numero', 'telephone']) as $c) {
            $ajouter($c->numero, 'Commercial ' . $c->nom);
            $ajouter($c->telephone, 'Commercial ' . $c->nom);
        }
        foreach (Pdv::query()->get(['numero', 'responsable', 'telephone']) as $p) {
            $libelle = 'PDV ' . fpdv($p->numero) . ($p->responsable ? ' · ' . $p->responsable : '');
            $ajouter($p->numero, $libelle);
            $ajouter($p->telephone, $libelle);
        }
        return $index;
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
