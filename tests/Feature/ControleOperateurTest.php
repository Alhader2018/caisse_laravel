<?php

namespace Tests\Feature;

use App\Models\Commercial;
use App\Models\Demande;
use App\Models\Pdv;
use App\Models\Reclamation;
use App\Models\TeteDePont;
use App\Models\User;
use App\Services\ControleOperateurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Contrôle du lendemain : l'administrateur importe le relevé de l'opérateur ; chaque demande des commerciaux
 * est déclarée conforme, en écart ou absente, et les demandes validées en défaut ouvrent une réclamation.
 */
class ControleOperateurTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private User $admin;
    private User $tdp;
    private Commercial $badji;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '77989926', 'sheet_name' => 'T1']);
        $this->admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->badji = Commercial::create(['nom' => 'Badji', 'numero' => '91968466']);
        Pdv::create(['numero' => '94952221', 'responsable' => 'Boutique Awa', 'commercial_id' => $this->badji->id]);
        Pdv::create(['numero' => '90966439', 'responsable' => 'Kiosque Moussa', 'commercial_id' => $this->badji->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function demande(string $ref, string $type, string $pdv, int $montant, string $heure, string $statut = 'validee'): Demande
    {
        return Demande::create([
            'tete_de_pont_id' => $this->t1->id, 'commercial_id' => $this->badji->id, 'journee' => '2026-12-09', 'heure' => $heure,
            'type' => $type, 'pdv_numero' => $pdv, 'montant' => $montant, 'reference' => $ref, 'client_id' => 'c-' . $ref, 'statut' => $statut,
        ]);
    }

    private function importer(array $lignes, ?User $par = null)
    {
        return $this->actingAs($par ?? $this->admin)->postJson(route('admin.controle-operateur.importer'), [
            'journee' => '2026-12-09', 'fichier' => 'releve.xlsx', 'lignes' => $lignes,
        ]);
    }

    public function test_seul_l_admin_peut_importer(): void
    {
        $this->actingAs($this->tdp)->get(route('admin.controle-operateur'))->assertForbidden();
        $this->importer([], $this->tdp)->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.controle-operateur'))->assertOk()
            ->assertSee('Importer le fichier opérateur')->assertSee('mercredi 9 décembre 2026'); // la veille par défaut
        $this->actingAs($this->tdp)->get(route('demandes'))->assertDontSee('Contrôle opérateur');
        $this->actingAs($this->admin)->get(route('demandes'))->assertSee('Contrôle opérateur');
    }

    public function test_conforme_ecart_absente_et_reclamations(): void
    {
        $ok = $this->demande('A0912-0001', 'achat', '94952221', 1_000_000, '10:05');
        $ecart = $this->demande('R0912-0002', 'retrait', '90966439', 100_000, '11:20');
        $absente = $this->demande('R0912-0003', 'retrait', '94952221', 500_000, '12:00');
        $attente = $this->demande('A0912-0004', 'achat', '90966439', 300_000, '13:00', 'en_attente');
        $rejetee = $this->demande('A0912-0005', 'achat', '94952221', 50_000, '14:00', 'rejetee');

        $this->importer([
            ['pdv' => '94952221', 'montant' => 1_000_000, 'type' => 'achat', 'heure' => '10:06', 'reference' => 'MP261209.1006.A1'],
            ['pdv' => '90966439', 'montant' => 1_000_000, 'type' => 'retrait', 'heure' => '11:21', 'reference' => 'MP261209.1121.B2'],
            ['pdv' => '94952221', 'montant' => 500_000, 'type' => 'achat', 'heure' => '12:01', 'reference' => 'MP-sens-inverse'], // mauvais sens
            ['pdv' => '90966439', 'montant' => 250_000, 'type' => 'achat', 'heure' => '15:00', 'reference' => 'MP-sans-demande'],
            ['pdv' => '70000001', 'montant' => 9_000, 'type' => 'achat', 'heure' => '16:00', 'reference' => 'MP-autre-client'],
        ])->assertOk()->assertJson(['ok' => true, 'conforme' => 1, 'ecart' => 2, 'absente' => 1, 'reclamations' => 2]);

        $this->assertSame('conforme', $ok->fresh()->controle_statut);
        $this->assertSame('MP261209.1006.A1', $ok->fresh()->reference_operateur);
        $e = $ecart->fresh();
        $this->assertSame(['ecart', 1_000_000], [$e->controle_statut, $e->montant_operateur]);
        $this->assertSame('absente', $absente->fresh()->controle_statut);
        $this->assertSame('ecart', $attente->fresh()->controle_statut); // même PDV, même sens, autre montant
        $this->assertNull($rejetee->fresh()->controle_statut);

        // Réclamations : seulement pour les demandes validées en défaut
        $rec = Reclamation::findOrFail($e->reclamation_id);
        $this->assertSame(['ecart_montant', 100_000, 1_000_000, -900_000, 'ouverte'], [$rec->categorie, $rec->montant_declare, $rec->montant_operateur, $rec->ecart, $rec->statut]);
        $this->assertStringContainsString('R0912-0002 de Badji', $rec->description);
        $this->assertSame('retour_non_confirme', Reclamation::findOrFail($absente->fresh()->reclamation_id)->categorie);
        $this->assertNull($attente->fresh()->reclamation_id);
        $this->assertSame(2, Reclamation::count());

        // Page : bilan, statuts et transactions de PDV des commerciaux sans demande (pas celles des autres clients)
        $page = $this->actingAs($this->admin)->get(route('admin.controle-operateur', ['date' => '2026-12-09']))->assertOk()
            ->assertSee('Écart de montant')->assertSee('Absente du relevé')->assertSee('Conforme')->assertSee('MP-sens-inverse');
        $this->assertStringNotContainsString('MP-autre-client', $page->getContent());
        $this->actingAs($this->admin)->get(route('demandes', ['date' => '2026-12-09']))->assertSee('Opérateur : Écart de montant');

        // Réimport corrigé : pas de réclamation en double, celle devenue conforme est close
        $this->importer([
            ['pdv' => '94952221', 'montant' => 1_000_000, 'type' => 'achat', 'heure' => '10:06', 'reference' => 'MP261209.1006.A1'],
            ['pdv' => '90966439', 'montant' => 100_000, 'type' => 'retrait', 'heure' => '11:21', 'reference' => 'MP261209.1121.B2'],
        ])->assertOk()->assertJson(['conforme' => 2, 'ecart' => 0, 'absente' => 2, 'reclamations' => 0]);
        $this->assertSame(2, Reclamation::count());
        $this->assertSame('resolue', $rec->fresh()->statut);
    }

    public function test_rapprochement_prend_la_transaction_la_plus_proche_et_ne_la_sert_qu_une_fois(): void
    {
        $a = $this->demande('A1', 'achat', '94952221', 200_000, '09:00');
        $b = $this->demande('A2', 'achat', '94952221', 200_000, '16:00');
        $r = ControleOperateurService::rapprocher(collect([$a, $b]), [
            ['pdv' => '94952221', 'montant' => 200_000, 'type' => 'achat', 'heure' => '15:58', 'reference' => 'soir'],
            ['pdv' => '94952221', 'montant' => 200_000, 'type' => 'achat', 'heure' => '09:02', 'reference' => 'matin'],
        ]);
        $this->assertSame('matin', $r['resultats'][$a->id]['ligne']['reference']);
        $this->assertSame('soir', $r['resultats'][$b->id]['ligne']['reference']);
        $this->assertSame([], $r['restantes']);
    }

    public function test_fichier_invalide_refuse(): void
    {
        $this->importer([['pdv' => '94952221', 'montant' => -5, 'type' => 'achat']])->assertStatus(422)->assertJsonPath('ok', false);
        $this->actingAs($this->admin)->postJson(route('admin.controle-operateur.importer'), ['journee' => '2026-12-11', 'lignes' => []])->assertStatus(422);
    }
}
