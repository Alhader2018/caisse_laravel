<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Commercial;
use App\Models\Pdv;
use App\Support\Caisse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Paramètres → Portefeuilles : commerciaux et PDV qu'ils suivent,
 * plus la « mise à jour portefeuille » par import Excel / CSV (aperçu puis application).
 */
class PortefeuilleController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $commerciaux = Commercial::withCount('pdvs')->with('pdvs')->orderByDesc('actif')->orderBy('nom')->get();

        if ($q !== '') {
            $needle = self::norm($q);
            $digits = Caisse::digits($q, 20);
            $commerciaux = $commerciaux->filter(function (Commercial $c) use ($needle, $digits) {
                if ($needle !== '' && str_contains(self::norm($c->nom), $needle)) {
                    return true;
                }
                if ($digits !== '' && (str_contains($c->numero, $digits) || $c->pdvs->contains(fn ($p) => str_contains($p->numero, $digits)))) {
                    return true;
                }
                return $c->pdvs->contains(fn ($p) => $needle !== '' && str_contains(self::norm($p->responsable), $needle));
            })->values();
        }

        $orphansQuery = Pdv::whereNull('commercial_id')->where('actif', true)->orderBy('numero');
        $editing = $request->filled('edit') ? Commercial::find((int) $request->query('edit')) : null;

        return view('admin.portefeuilles', [
            'commerciaux'  => $commerciaux,
            'q'            => $q,
            'editing'      => $editing,
            'orphansCount' => (clone $orphansQuery)->count(),
            'orphans'      => $orphansQuery->limit(300)->get(),
            'stats'        => [
                'commerciaux' => Commercial::where('actif', true)->count(),
                'rattaches'   => Pdv::whereNotNull('commercial_id')->count(),
                'total'       => Pdv::count(),
            ],
            'openId'       => (int) $request->query('ouvert', 0),
        ]);
    }

    public function storeCommercial(Request $request)
    {
        $data = $request->validate([
            'id'        => ['nullable', 'integer'],
            'nom'       => ['required', 'string', 'max:160'],
            'numero'    => ['nullable', 'string', 'max:20'],
            'telephone' => ['nullable', 'string', 'max:40'],
        ], ['nom.required' => 'Indiquez le nom du commercial.']);

        $numero = Caisse::digits($data['numero'] ?? '', 20);
        if ($numero !== '' && strlen($numero) !== 8) {
            return back()->withInput()->with('error', 'Le numéro du commercial doit contenir 8 chiffres (ou rester vide).');
        }
        $values = [
            'nom'       => trim($data['nom']),
            'numero'    => $numero,
            'telephone' => trim((string) ($data['telephone'] ?? '')),
            'actif'     => $request->boolean('actif', true),
        ];
        $prive = (new Commercial(['telephone' => $values['telephone']]))->numeroPrive();
        if ($autre = Commercial::avecNumeroPrive($prive, !empty($data['id']) ? (int) $data['id'] : null)) {
            return back()->withInput()->with('error', "Le numéro privé {$prive} est déjà celui de {$autre->nom} : il sert à la connexion à l'application, un numéro par commercial.");
        }
        $c = !empty($data['id']) ? Commercial::findOrFail((int) $data['id']) : new Commercial();
        $c->fill($values)->save(); // numéro privé changé : l'accès à l'application suit (Commercial::booted)

        AuditLog::record($request->user(), 'commercial.save', 'commercial', $c->id, "Commercial {$c->label()}" . ($c->actif ? '' : ' (désactivé)'));
        return redirect()->route('admin.portefeuilles', ['ouvert' => $c->id])->with('success', "Commercial « {$c->nom} » enregistré.");
    }

    /** Rattache un PDV (créé dans l'annuaire s'il n'existe pas) au portefeuille d'un commercial. */
    public function attach(Request $request, Commercial $commercial)
    {
        $numero = Caisse::digits((string) $request->input('numero'), 20);
        if (strlen($numero) !== 8) {
            return back()->with('error', 'Le numéro du PDV doit contenir exactement 8 chiffres.');
        }
        $pdv = Pdv::find($numero) ?? Pdv::create(['numero' => $numero, 'actif' => true]);
        $ancien = $pdv->commercial;
        $pdv->update(['commercial_id' => $commercial->id]);

        $msg = 'PDV ' . Caisse::formatPdv($numero) . " rattaché à {$commercial->nom}"
            . ($ancien && $ancien->id !== $commercial->id ? " (retiré de {$ancien->nom})" : '') . '.';
        AuditLog::record($request->user(), 'portefeuille.attach', 'pdv', $numero, $msg);
        return redirect()->route('admin.portefeuilles', ['ouvert' => $commercial->id])->with('success', $msg);
    }

    public function detach(Request $request, Pdv $pdv)
    {
        $ancien = $pdv->commercial;
        $pdv->update(['commercial_id' => null]);
        $msg = 'PDV ' . Caisse::formatPdv($pdv->numero) . ' retiré du portefeuille' . ($ancien ? " de {$ancien->nom}" : '') . '.';
        AuditLog::record($request->user(), 'portefeuille.detach', 'pdv', $pdv->numero, $msg);
        return redirect()->route('admin.portefeuilles', ['ouvert' => $ancien?->id])->with('success', $msg);
    }

    /* ==================== Mise à jour portefeuille (import) ==================== */

    /** Analyse du fichier (lu dans le navigateur) : rien n'est modifié. */
    public function preview(Request $request)
    {
        $columns = $this->columns($request);
        if (is_string($columns)) {
            return response()->json(['ok' => false, 'error' => $columns], 422);
        }
        $commerciaux = Commercial::orderBy('nom')->get();
        $current = Pdv::whereIn('numero', $columns->pluck('pdvs')->flatten()->unique()->values())->get()->keyBy('numero');
        $owners = $this->owners($columns);

        $out = $columns->map(function (array $col, int $i) use ($commerciaux, $current, $owners) {
            [$match, $reason] = $this->match($col['name'], $col['numero'], $commerciaux);
            $new = $moves = $same = 0;
            foreach ($col['pdvs'] as $num) {
                $pdv = $current->get($num);
                if (!$pdv) {
                    $new++;
                } elseif ($match && (int) $pdv->commercial_id === $match->id) {
                    $same++;
                } elseif ($pdv->commercial_id) {
                    $moves++;
                }
            }
            return [
                'index'     => $i,
                'header'    => $col['header'],
                'name'      => $col['name'],
                'numero'    => $col['numero'],
                'pdv_count' => count($col['pdvs']),
                'new_pdvs'  => $new,
                'moves'     => $moves,
                'same'      => $same,
                'conflicts' => count(array_filter($col['pdvs'], fn ($n) => count($owners[$n]) > 1)),
                'match'     => $match ? ['id' => $match->id, 'label' => $match->label(), 'reason' => $reason] : null,
            ];
        })->values();

        $conflicts = collect($owners)->filter(fn ($cols) => count($cols) > 1)
            ->map(fn ($cols, $num) => ['pdv' => Caisse::formatPdv((string) $num), 'columns' => array_map(fn ($i) => $columns[$i]['header'], $cols)])
            ->values();

        return response()->json([
            'ok'          => true,
            'columns'     => $out,
            'conflicts'   => $conflicts->take(50),
            'conflictCount' => $conflicts->count(),
            'commerciaux' => $commerciaux->map(fn ($c) => ['id' => $c->id, 'label' => $c->label() . ($c->actif ? '' : ' (inactif)')])->values(),
            'totalPdv'    => count($owners),
        ]);
    }

    /** Application : crée les commerciaux demandés, met à jour le commercial de chaque PDV. */
    public function apply(Request $request)
    {
        $columns = $this->columns($request);
        if (is_string($columns)) {
            return response()->json(['ok' => false, 'error' => $columns], 422);
        }
        $summary = $this->appliquer($columns, (array) $request->input('mappings', []), $request->boolean('detach_absent'));

        AuditLog::record($request->user(), 'portefeuille.import', 'portefeuille', 'import',
            "Mise à jour portefeuille : {$summary['pdv_mis_a_jour']} PDV réaffecté(s), {$summary['pdv_crees']} créé(s), {$summary['commerciaux_crees']} commercial(aux) créé(s)", $summary);

        return response()->json(['ok' => true, 'summary' => $summary]);
    }

    /**
     * Applique les rattachements colonne → commercial (« new » = à créer, « ignore » = colonne ignorée).
     * C'est aussi l'import de l'annuaire PDV (seul import du fichier « une colonne par commercial ») : tous les
     * numéros des colonnes prises en compte entrent dans l'annuaire et sont réactivés au besoin ; un PDV présent
     * sous plusieurs commerciaux y entre aussi, sans changer de commercial.
     */
    private function appliquer(Collection $columns, array $mappings, bool $detachAbsent): array
    {
        $owners = $this->owners($columns);
        $summary = ['commerciaux_crees' => 0, 'pdv_crees' => 0, 'pdv_mis_a_jour' => 0, 'pdv_inchanges' => 0, 'pdv_detaches' => 0, 'conflits_ignores' => 0, 'colonnes_ignorees' => 0, 'pdv_reactives' => 0];

        DB::transaction(function () use ($columns, $mappings, $detachAbsent, $owners, &$summary) {
            $target = []; // index de colonne => Commercial
            foreach ($columns as $i => $col) {
                $choice = (string) ($mappings[$i] ?? 'ignore');
                if ($choice === 'ignore' || $choice === '') {
                    $summary['colonnes_ignorees']++;
                    continue;
                }
                if ($choice === 'new') {
                    $target[$i] = Commercial::create(['nom' => mb_substr($col['name'] ?: $col['header'], 0, 160), 'numero' => $col['numero'], 'actif' => true]);
                    $summary['commerciaux_crees']++;
                } elseif ($c = Commercial::find((int) $choice)) {
                    $target[$i] = $c;
                } else {
                    $summary['colonnes_ignorees']++;
                }
            }

            $assigned = []; // commercial_id => [numéros du fichier]
            foreach ($owners as $num => $cols) {
                $active = array_values(array_filter($cols, fn ($i) => isset($target[$i])));
                if ($active === []) {
                    continue;
                }
                // Même PDV dans plusieurs colonnes de commerciaux différents : on ne tranche pas à l'aveugle
                $ids = array_unique(array_map(fn ($i) => $target[$i]->id, $active));
                if (count($ids) > 1) {
                    $summary['conflits_ignores']++;
                    if (!Pdv::whereKey((string) $num)->exists()) {
                        Pdv::create(['numero' => (string) $num, 'actif' => true]); // dans l'annuaire, sans commercial
                        $summary['pdv_crees']++;
                    }
                    continue;
                }
                $cid = $ids[0];
                $assigned[$cid][] = (string) $num;

                $pdv = Pdv::find((string) $num);
                if (!$pdv) {
                    Pdv::create(['numero' => (string) $num, 'commercial_id' => $cid, 'actif' => true]);
                    $summary['pdv_crees']++;
                } elseif ((int) $pdv->commercial_id === $cid) {
                    $summary['pdv_inchanges']++;
                } else {
                    $pdv->update(['commercial_id' => $cid]);
                    $summary['pdv_mis_a_jour']++;
                }
            }

            // PDV du fichier désactivés dans l'annuaire : de nouveau actifs
            $numeros = array_map('strval', array_keys(array_filter($owners, fn ($cols) => array_filter($cols, fn ($i) => isset($target[$i])) !== [])));
            foreach (array_chunk($numeros, 500) as $lot) {
                $summary['pdv_reactives'] += Pdv::whereIn('numero', $lot)->where('actif', false)->update(['actif' => true]);
            }

            if ($detachAbsent) {
                foreach (collect($target)->unique('id') as $c) {
                    $summary['pdv_detaches'] += Pdv::where('commercial_id', $c->id)
                        ->whereNotIn('numero', $assigned[$c->id] ?? [])
                        ->update(['commercial_id' => null]);
                }
            }
        });

        return $summary;
    }

    /* ==================== Utilitaires ==================== */

    /** Colonnes envoyées par le navigateur : [{header, pdvs:[...]}], nettoyées. */
    private function columns(Request $request): Collection|string
    {
        $raw = $request->input('columns');
        if (!is_array($raw) || $raw === []) {
            return 'Aucune colonne de commercial trouvée dans le fichier.';
        }
        if (count($raw) > 300) {
            return 'Fichier trop grand : 300 commerciaux maximum par import.';
        }
        $total = 0;
        $cols = collect($raw)->map(function ($c) use (&$total) {
            $header = mb_substr(trim((string) (is_array($c) ? ($c['header'] ?? '') : '')), 0, 200);
            $pdvs = collect(is_array($c) ? ($c['pdvs'] ?? []) : [])
                ->map(fn ($n) => self::pdvNumber((string) $n))->filter()->unique()->values()->all();
            $total += count($pdvs);
            [$name, $numero] = self::splitHeader($header);
            return ['header' => $header, 'name' => $name, 'numero' => $numero, 'pdvs' => $pdvs];
        })->filter(fn ($c) => $c['header'] !== '' && $c['pdvs'] !== [])->values();

        if ($cols->isEmpty()) {
            return 'Aucun numéro de PDV valide (8 chiffres) sous les noms des commerciaux.';
        }
        if ($total > 20000) {
            return 'Fichier trop grand : 20 000 PDV maximum par import.';
        }
        return $cols;
    }

    /** numéro PDV => [index des colonnes qui le contiennent] */
    private function owners(Collection $columns): array
    {
        $owners = [];
        foreach ($columns as $i => $col) {
            foreach ($col['pdvs'] as $n) {
                $owners[$n][] = $i;
            }
        }
        return $owners;
    }

    /** @return array{0: ?Commercial, 1: string} */
    private function match(string $name, string $numero, Collection $commerciaux): array
    {
        if ($numero !== '') {
            $byNum = $commerciaux->filter(fn ($c) => $c->numero === $numero || substr(Caisse::digits($c->telephone, 20), -8) === $numero);
            if ($byNum->count() === 1) {
                return [$byNum->first(), 'Numéro identique'];
            }
        }
        $n = self::norm($name);
        if ($n !== '') {
            $byName = $commerciaux->filter(fn ($c) => self::norm($c->nom) === $n);
            if ($byName->count() === 1) {
                return [$byName->first(), 'Nom identique'];
            }
        }
        return [null, ''];
    }

    /** « Moussa Traoré 70 12 34 56 » => ['Moussa Traoré', '70123456'] */
    private static function splitHeader(string $header): array
    {
        if (preg_match('/(\d(?:[\s().+\/-]*\d){7,14})\s*$/u', $header, $m, PREG_OFFSET_CAPTURE)) {
            $digits = preg_replace('/\D/', '', $m[1][0]);
            $name = trim(mb_substr($header, 0, mb_strlen(substr($header, 0, $m[1][1]))), " \t-–·:|/");
            return [$name !== '' ? $name : $header, substr($digits, -8)];
        }
        return [$header, ''];
    }

    private static function pdvNumber(string $raw): string
    {
        $d = preg_replace('/\D/', '', $raw) ?? '';
        if (strlen($d) === 11 && str_starts_with($d, '223')) {
            $d = substr($d, 3);
        }
        return strlen($d) === 8 ? $d : '';
    }

    private static function norm(?string $v): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $v))) ?? '';
    }
}
