<?php

namespace Tests\Feature;

use App\Models\Operation;
use App\Models\Pdv;
use App\Models\SessionCaisse;
use App\Models\TeteDePont;
use App\Models\User;
use App\Support\Caisse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CaisseTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private TeteDePont $t2;
    private User $admin;
    private User $tdp;
    private User $tdp2;
    private User $agent;
    private User $consult;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 08:00:00');
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '70000001', 'sheet_name' => 'T1']);
        $this->t2 = TeteDePont::create(['code' => 'T2', 'nom' => 'Marché', 'numero' => '70000002', 'sheet_name' => 'T2']);
        $this->admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->tdp2 = User::factory()->create(['username' => 'tdp2', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t2->id]);
        $this->agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $this->consult = User::factory()->create(['username' => 'consult', 'role' => 'consulter']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function open(User $u, int $esp, int $uv, ?string $motif = null)
    {
        return $this->actingAs($u)->post(route('sessions.open'), array_filter([
            'solde_ouv_especes' => (string) $esp, 'solde_ouv_uv' => (string) $uv, 'motif_report' => $motif,
        ], fn ($v) => $v !== null));
    }

    private function op(User $u, string $tile, int $montant, string $pdv = '76000001', array $extra = [])
    {
        // Par défaut le montant est confirmé (garde-fou « montant en milliers » testé à part)
        return $this->actingAs($u)->post(route('operations.store'), array_merge(['tile' => $tile, 'montant' => (string) $montant, 'pdv_numero' => $pdv, 'montant_confirme' => (string) $montant, 'pdv_nouveau_confirme' => $pdv], $extra));
    }

    private function sessionT1(): SessionCaisse
    {
        return SessionCaisse::where('tete_de_pont_id', $this->t1->id)->orderByDesc('id')->firstOrFail();
    }

    private function close(User $u, int $esp, int $uv, ?string $note = null)
    {
        return $this->actingAs($u)->post(route('sessions.close', $this->sessionT1()), array_filter([
            'solde_ferm_especes' => (string) $esp, 'solde_ferm_uv' => (string) $uv, 'note' => $note, 'confirm' => '1',
        ], fn ($v) => $v !== null));
    }

    /* ---------- Connexion ---------- */

    public function test_connexion_par_identifiant_et_compte_desactive_refuse(): void
    {
        $this->post(route('login.post'), ['username' => 'tdp', 'password' => 'password123'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->tdp);
        auth()->logout();

        $this->tdp->update(['actif' => false]);
        $this->post(route('login.post'), ['username' => 'tdp', 'password' => 'password123'])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->post(route('login.post'), ['username' => 'agent', 'password' => 'mauvais'])->assertSessionHasErrors('username');
    }

    /* ---------- Sessions ---------- */

    public function test_une_seule_session_par_jour(): void
    {
        $this->open($this->tdp, 100000, 1000000)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->close($this->tdp, 100000, 1000000);
        $this->open($this->tdp, 100000, 1000000)->assertSessionHas('error', fn ($m) => str_contains($m, 'Une seule session par jour'));
        $this->assertSame(1, SessionCaisse::count());
    }

    public function test_ecart_de_report_calcule_et_motif_obligatoire(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $this->close($this->tdp, 150000, 950000);

        Carbon::setTestNow('2026-11-30 08:00:00');
        $this->open($this->tdp, 120000, 950000)->assertSessionHas('error', fn ($m) => str_contains($m, "écart de report"));
        $this->assertSame(1, SessionCaisse::count());

        $this->open($this->tdp, 120000, 950000, 'Versement banque 30 000')->assertSessionMissing('error');
        $s = $this->sessionT1();
        $this->assertSame('2026-11-30', $s->journeeIso());
        $this->assertSame(-30000, $s->ecart_report_especes);
        $this->assertSame(0, $s->ecart_report_uv);
        $this->assertSame(150000, $s->report_ref_especes);
        $this->assertSame('Versement banque 30 000', $s->motif_report);
    }

    public function test_session_de_la_veille_non_cloturee_bloque_l_ouverture(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        Carbon::setTestNow('2026-11-30 08:00:00');
        $this->open($this->tdp, 100000, 1000000)->assertSessionHas('error', fn ($m) => str_contains($m, "n'a pas été clôturée"));
        // On peut toujours clôturer la session de la veille
        $this->close($this->tdp, 100000, 1000000)->assertSessionMissing('error');
        $this->open($this->tdp, 100000, 1000000)->assertSessionMissing('error');
    }

    public function test_agent_et_consultation_ne_peuvent_pas_ouvrir(): void
    {
        $this->open($this->agent, 1000, 1000)->assertForbidden();
        $this->open($this->consult, 1000, 1000)->assertForbidden();
    }

    /* ---------- Opérations ---------- */

    public function test_saisie_refusee_sans_session(): void
    {
        $this->op($this->tdp, 'achat_uv:especes', 50000)->assertSessionHas('error', fn ($m) => str_contains($m, 'Aucune session ouverte'));
        $this->op($this->agent, 'achat_uv:especes', 50000)->assertSessionHas('error');
        $this->assertSame(0, Operation::count());
    }

    public function test_agent_saisit_en_attente_et_la_tete_de_pont_valide(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->agent, 'achat_uv:credit', 200000)->assertSessionMissing('error');
        $op = Operation::firstOrFail();
        $this->assertSame('en_attente', $op->statut);

        // L'agent ne peut pas valider
        $this->actingAs($this->agent)->post(route('operations.validate', $op))->assertForbidden();
        // Une autre tête de pont non plus
        $this->actingAs($this->tdp2)->post(route('operations.validate', $op))->assertSessionHas('error');

        $this->actingAs($this->tdp)->post(route('operations.validate', $op))->assertSessionMissing('error');
        $this->assertSame('validee', $op->fresh()->statut);
        $this->assertSame($this->tdp->id, $op->fresh()->validated_by);

        // L'agent ne peut plus modifier ni supprimer une opération validée
        $this->actingAs($this->agent)->delete(route('operations.destroy', $op))->assertSessionHas('error');
        $this->actingAs($this->agent)->put(route('operations.update', $op), ['tile' => 'achat_uv:credit', 'montant' => '1000', 'pdv_numero' => '76000001'])->assertSessionHas('error');
        $this->assertSame(200000, $op->fresh()->montant);
    }

    public function test_logo_de_la_societe_et_mise_en_page_du_ticket(): void
    {
        // Petit logo PNG (noir sur blanc)
        $img = imagecreatetruecolor(120, 60);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 10, 10, 110, 50, imagecolorallocate($img, 0, 0, 0));
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        $fichier = \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.png', $png);

        // Réservé à l'administrateur
        $this->actingAs($this->tdp)->get(route('admin.societe'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.societe.update'), ['nom' => 'Sydraci Distribution', 'logo' => \Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('logo');
        $this->actingAs($this->admin)->post(route('admin.societe.update'), ['nom' => 'Sydraci Distribution', 'logo' => $fichier])
            ->assertRedirect(route('admin.societe'));
        $this->assertTrue(\App\Support\Societe::aUnLogo());

        // Logo servi à tous (page de connexion), affiché dans l'en-tête et sur la page de connexion
        auth()->logout();
        $this->get(route('societe.logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('login'))->assertSee('Sydraci Distribution')->assertSee('/logo?v=', false);
        $this->actingAs($this->tdp)->get(route('journal'))->assertSee('class="slim-logo"', false)->assertSee('Sydraci Distribution');

        // Ticket : logo + nom de la société (HTML), logo en image raster (ESC/POS)
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 200000, '76000001', ['commentaire' => 'Note visible', 'reference_op' => 'REF-42']);
        $op = Operation::firstOrFail();
        $this->actingAs($this->tdp)->get(route('operations.ticket', $op))->assertOk()
            ->assertSee('class="logo"', false)->assertSee('Sydraci Distribution')->assertSee('Note visible')->assertSee('REF-42');
        $bin = base64_decode($this->actingAs($this->tdp)->getJson(route('operations.ticket', [$op, 'format' => 'escpos']))->json('data'), true);
        $this->assertStringContainsString("\x1Dv0\x00", $bin);          // image raster
        $this->assertStringContainsString('SYDRACI DISTRIBUTION', $bin);

        // Mise en page : logo et lignes masqués, en-tête libre, montant normal
        $this->actingAs($this->tdp)->put(route('admin.ticket.update'), [
            'mp_present' => '1', 'mp_logo_taille' => '80', 'mp_montant' => 'normal', 'mp_entete' => "Marché de Médine\nTél. 70 00 00 00",
            'mp_nom_tdp' => '1', 'mp_code_numero' => '1',
        ])->assertRedirect();
        $mp = $this->t1->refresh()->ticketMiseEnPage();
        $this->assertFalse($mp['logo']);
        $this->assertFalse($mp['commentaire']);
        $this->assertSame(80, $mp['logo_taille']);
        $this->actingAs($this->tdp)->get(route('operations.ticket', $op))->assertOk()
            ->assertDontSee('class="logo"', false)->assertDontSee('Note visible')->assertDontSee('REF-42')
            ->assertSee('Marché de Médine')->assertSee('amount normal', false);
        $bin = base64_decode($this->actingAs($this->tdp)->getJson(route('operations.ticket', [$op, 'format' => 'escpos']))->json('data'), true);
        $this->assertStringNotContainsString("\x1Dv0\x00", $bin);
        $this->assertStringContainsString('Marche de Medine', $bin);

        // Ancien formulaire sans le bloc « Mise en page » : la mise en page est conservée
        $this->actingAs($this->tdp)->put(route('admin.ticket.update'), ['ticket_largeur' => '48'])->assertRedirect();
        $this->assertSame('normal', $this->t1->refresh()->ticketMiseEnPage()['montant']);

        // Aperçu dans la page de réglage : sans impression automatique ni boutons
        $this->actingAs($this->tdp)->get(route('admin.ticket'))->assertOk()->assertSee('Mise en page du ticket')->assertSee('apercu=1', false);
        $this->actingAs($this->tdp)->get(route('admin.ticket.test', ['apercu' => 1]))->assertOk()
            ->assertDontSee('window.print()', false)->assertSee("Ticket d'essai");

        // Suppression du logo
        $this->actingAs($this->admin)->post(route('admin.societe.update'), ['nom' => 'Sydraci Distribution', 'supprimer_logo' => '1']);
        $this->assertFalse(\App\Support\Societe::aUnLogo());
        $this->get(route('societe.logo'))->assertNotFound();
    }

    public function test_ticket_escpos_pour_l_agent_d_impression(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:credit', 200000, '76000001', ['commentaire' => "Note\x1B@ piégée"]);
        $op = Operation::firstOrFail();

        $this->actingAs($this->tdp)->put(route('admin.ticket.update'), ['ticket_largeur' => '32', 'ticket_tiroir' => '1'])->assertRedirect();
        $this->t1->refresh();
        $this->assertSame(32, $this->t1->ticket_largeur);
        $this->assertTrue($this->t1->ticket_tiroir);
        $this->actingAs($this->tdp)->put(route('admin.ticket.update'), ['ticket_largeur' => '50'])->assertSessionHasErrors('ticket_largeur');

        $j = $this->actingAs($this->tdp)->getJson(route('operations.ticket', [$op, 'format' => 'escpos']))->assertOk()->json();
        $bin = base64_decode($j['data'], true);
        $this->assertStringStartsWith("\x1B@", $bin);                  // initialisation
        $this->assertStringContainsString("\x1DV\x42\x00", $bin);      // coupe
        $this->assertStringEndsWith("\x1Bp\x00\x19\xFA", $bin);         // tiroir-caisse
        // Texte en ASCII pur (accents retirés) : s'imprime correctement sur toutes les imprimantes
        $text = preg_replace('/\x1B(@|[aE!].)|\x1D(!.|V..)|\x1Bp.../s', '', $bin);
        $this->assertMatchesRegularExpression('/^[\x0A\x20-\x7E]*$/', $text);
        $this->assertStringContainsString('No operation', $bin);
        $this->assertStringContainsString('Note@ piegee', $bin);     // commande ESC retirée, accents retirés
        // Libellé de l'opération en titre du ticket et en nom de document d'impression
        $this->assertStringContainsString('ACHAT (A CREDIT)', $bin);
        $this->assertSame('N° ' . $op->id . ' - Achat (à crédit)', $j['titre']);
        $this->assertStringContainsString('200 000 F', $bin);
        $this->assertStringNotContainsString("Note\x1B@", $bin);        // pas de commande glissée par une saisie
        foreach (explode("\n", $bin) as $line) {                        // aucune ligne plus large que le papier
            $plain = preg_replace('/\x1B(@|[taE!].)|\x1D(!.|V..)|\x1Bp.../s', '', $line);
            $this->assertLessThanOrEqual(32, strlen($plain), $plain);
        }

        // Nombre d'impressions : 2 exemplaires coupés séparément, tiroir ouvert une seule fois
        $this->actingAs($this->tdp)->put(route('admin.ticket.update'), ['ticket_largeur' => '32', 'ticket_tiroir' => '1', 'ticket_copies' => '2'])->assertRedirect();
        $this->assertSame(2, $this->t1->fresh()->ticket_copies);
        $this->actingAs($this->tdp)->put(route('admin.ticket.update'), ['ticket_copies' => '5'])->assertSessionHasErrors('ticket_copies');
        $j = $this->actingAs($this->tdp)->getJson(route('operations.ticket', [$op, 'format' => 'escpos']))->assertOk()->json();
        $bin = base64_decode($j['data'], true);
        $this->assertSame(2, $j['copies']);
        $this->assertSame(2, substr_count($bin, "\x1DV\x42\x00"));
        $this->assertSame(1, substr_count($bin, "\x1Bp\x00\x19\xFA"));
        $this->assertStringContainsString('Exemplaire 2/2', $bin);
        $this->actingAs($this->tdp)->get(route('operations.ticket', $op))->assertOk()
            ->assertSee('Exemplaire 2/2')->assertSee('ACHAT (À CRÉDIT)');

        // Une autre tête de pont n'y a pas accès ; ticket d'essai disponible
        $this->actingAs($this->tdp2)->getJson(route('operations.ticket', [$op, 'format' => 'escpos']))->assertForbidden();
        $this->actingAs($this->tdp)->getJson(route('admin.ticket.test', ['format' => 'escpos']))->assertOk()->assertJsonPath('ok', true);
    }

    public function test_soldes_insuffisants_refuses_y_compris_avec_les_attentes_de_l_agent(): void
    {
        $this->open($this->tdp, 100000, 300000);
        $this->op($this->tdp, 'depot_caisse:especes', 150000, '')->assertSessionHas('error', fn ($m) => str_contains($m, 'espèces insuffisant'));
        $this->op($this->tdp, 'achat_uv:especes', 400000)->assertSessionHas('error', fn ($m) => str_contains($m, "UV insuffisant"));

        // L'agent réserve 200 000 d'UV en attente : une 2e saisie de 200 000 dépasse le stock
        $this->op($this->agent, 'achat_uv:credit', 200000)->assertSessionMissing('error');
        $this->op($this->agent, 'achat_uv:credit', 200000)->assertSessionHas('error', fn ($m) => str_contains($m, 'UV insuffisant'));
        $this->assertSame(1, Operation::count());
    }

    public function test_numero_pdv_et_numero_de_tete_de_pont(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 1000, '7600')->assertSessionHas('error', fn ($m) => str_contains($m, '8 chiffres'));
        $this->op($this->tdp, 'achat_uv:especes', 1000, '70 00 00 02')->assertSessionHas('error', fn ($m) => str_contains($m, 'tête de pont'));
        $this->op($this->tdp, 'achat_uv:especes', 1000, '76 12 34 56')->assertSessionMissing('error');
        $this->assertDatabaseHas('pdvs', ['numero' => '76123456']);
    }

    public function test_suppression_qui_rendrait_la_caisse_negative_refusee(): void
    {
        $this->open($this->tdp, 0, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 100000);           // +100 000 espèces
        $this->op($this->tdp, 'depot_caisse:especes', 80000, '');    // −80 000 espèces
        $entree = Operation::where('type_op', 'achat_uv')->firstOrFail();
        // Une opération validée ne se supprime jamais : elle s'annule avec un motif
        $this->actingAs($this->tdp)->delete(route('operations.destroy', $entree))->assertSessionHas('error', fn ($m) => str_contains($m, 'Annuler'));
        $this->assertNull($entree->fresh()->deleted_at);
        // … et l'annulation est refusée si elle rendait la caisse négative
        $this->actingAs($this->tdp)->post(route('operations.cancel', $entree), ['motif' => 'Erreur'])->assertSessionHas('error', fn ($m) => str_contains($m, 'négatif'));
        $this->assertSame('validee', $entree->fresh()->statut);
    }

    public function test_envoi_uv_cree_la_reception_chez_la_tete_de_pont_destinataire(): void
    {
        $this->open($this->tdp, 0, 500000);
        $this->open($this->tdp2, 0, 0);
        $this->op($this->tdp, 'envoi_uv:banque', 200000, '', ['mirror' => '1', 'mirror_tdp_id' => (string) $this->t2->id])->assertSessionMissing('error');
        $envoi = Operation::where('tete_de_pont_id', $this->t1->id)->firstOrFail();
        $recu = Operation::where('tete_de_pont_id', $this->t2->id)->first();
        $this->assertNotNull($recu);
        $this->assertSame('appro_uv', $recu->type_op);
        $this->assertSame(200000, $recu->montant);
        // La réception attend l'accord du destinataire ; envoi et réception sont liés
        $this->assertSame('en_attente', $recu->statut);
        $this->assertSame($recu->id, $envoi->operation_liee_id);
        $this->assertSame($envoi->id, $recu->operation_liee_id);
        // La tête de pont expéditrice ne peut pas valider à la place du destinataire
        $this->actingAs($this->tdp)->post(route('operations.validate', $recu))->assertSessionHas('error');
        $this->actingAs($this->tdp2)->post(route('operations.validate', $recu))->assertSessionMissing('error');
        $this->assertSame('validee', $recu->fresh()->statut);
    }

    public function test_transfert_refuse_annule_l_envoi_et_inversement(): void
    {
        $this->open($this->tdp, 0, 500000);
        $this->open($this->tdp2, 0, 0);

        // Le destinataire refuse : l'envoi est annulé, l'UV revient à l'expéditeur
        $this->op($this->tdp, 'envoi_uv:banque', 200000, '', ['mirror_tdp_id' => (string) $this->t2->id]);
        $envoi = Operation::where('tete_de_pont_id', $this->t1->id)->firstOrFail();
        $this->actingAs($this->tdp2)->post(route('operations.cancel', $envoi->operation_liee_id), ['motif' => 'Rien reçu'])->assertSessionMissing('error');
        $this->assertSame('annulee', $envoi->fresh()->statut);
        $this->assertStringContainsString('refusé', $envoi->fresh()->motif_annulation);

        // L'expéditeur annule un transfert déjà accepté : la réception est annulée aussi
        $this->op($this->tdp, 'envoi_uv:banque', 100000, '', ['mirror_tdp_id' => (string) $this->t2->id]);
        $envoi2 = Operation::where('tete_de_pont_id', $this->t1->id)->latest('id')->firstOrFail();
        $this->actingAs($this->tdp2)->post(route('operations.validate', $envoi2->operation_liee_id));
        $this->actingAs($this->tdp)->post(route('operations.cancel', $envoi2), ['motif' => 'Mauvais destinataire'])->assertSessionMissing('error');
        $this->assertSame('annulee', Operation::find($envoi2->operation_liee_id)->statut);

        // Un transfert ne se modifie pas
        $this->op($this->tdp, 'envoi_uv:banque', 50000, '', ['mirror_tdp_id' => (string) $this->t2->id]);
        $envoi3 = Operation::where('tete_de_pont_id', $this->t1->id)->latest('id')->firstOrFail();
        $this->actingAs($this->tdp)->put(route('operations.update', $envoi3), ['tile' => 'envoi_uv:banque', 'montant' => '60000', 'motif_modification' => 'Erreur'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'ne se modifie pas'));

        // Destinataire sans session ouverte : transfert refusé, rien n'est écrit
        $this->actingAs($this->tdp2)->post(route('operations.cancel', $envoi3->operation_liee_id), ['motif' => 'Refus test']);
        $s2 = SessionCaisse::where('tete_de_pont_id', $this->t2->id)->firstOrFail();
        $this->actingAs($this->tdp2)->post(route('sessions.close', $s2), ['solde_ferm_especes' => '0', 'solde_ferm_uv' => '0', 'confirm' => '1'])->assertSessionMissing('error');
        $avant = Operation::count();
        $this->op($this->tdp, 'envoi_uv:banque', 10000, '', ['mirror_tdp_id' => (string) $this->t2->id])->assertSessionHas('error', fn ($m) => str_contains($m, 'session ouverte'));
        $this->assertSame($avant, Operation::count());
    }

    /* ---------- Clôture et verrouillage ---------- */

    public function test_cloture_bloquee_par_les_attentes_et_ecart_a_justifier(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $this->op($this->agent, 'achat_uv:especes', 10000, '76000002');
        $this->close($this->tdp, 150000, 950000)->assertSessionHas('error', fn ($m) => str_contains($m, 'en attente'));
        $this->assertTrue($this->sessionT1()->isOpen());

        $pending = Operation::where('statut', 'en_attente')->firstOrFail();
        $this->actingAs($this->tdp)->post(route('operations.cancel', $pending), ['motif' => ''])->assertSessionHas('error');
        $this->actingAs($this->tdp)->post(route('operations.cancel', $pending), ['motif' => 'Doublon'])->assertSessionMissing('error');

        // Écart de −5 000 espèces sans explication : refusé
        $this->close($this->tdp, 145000, 950000)->assertSessionHas('error', fn ($m) => str_contains($m, "expliquez l'écart"));
        $this->close($this->tdp, 145000, 950000, 'Billet de 5 000 manquant, signalé')->assertSessionMissing('error');

        $s = $this->sessionT1();
        $this->assertSame('fermee', $s->statut);
        $this->assertSame(150000, $s->theorique_especes);   // calculé par le serveur
        $this->assertSame(950000, $s->theorique_uv);
        $this->assertSame(-5000, $s->ecart_especes);
        $this->assertSame(0, $s->ecart_uv);
    }

    public function test_journee_cloturee_verrouillee(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $op = Operation::firstOrFail();
        $this->close($this->tdp, 150000, 950000);

        $this->actingAs($this->tdp)->put(route('operations.update', $op), ['tile' => 'achat_uv:especes', 'montant' => '10000', 'montant_confirme' => '10000', 'pdv_numero' => '76000001'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'verrouillée'));
        $this->actingAs($this->admin)->delete(route('operations.destroy', $op))->assertSessionHas('error');
        $this->actingAs($this->tdp)->post(route('operations.cancel', $op), ['motif' => 'Erreur'])->assertSessionHas('error');
        $this->op($this->tdp, 'achat_uv:especes', 1000)->assertSessionHas('error');
        $this->close($this->tdp, 1, 1)->assertSessionHas('error', fn ($m) => str_contains($m, 'déjà clôturée'));

        $this->assertSame(50000, $op->fresh()->montant);
        $this->assertSame('validee', $op->fresh()->statut);
        $this->assertSame(150000, $this->sessionT1()->solde_ferm_especes);
    }

    /* ---------- Rapports ---------- */

    public function test_dette_pdv(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:credit', 300000);
        $this->op($this->tdp, 'reglement_especes:especes', 100000);
        $this->op($this->tdp, 'retour_uv:reglement_dette', 50000);
        $this->op($this->tdp, 'annulation_uv:aucun', 20000);
        $this->op($this->tdp, 'achat_uv:especes', 40000);

        $rows = app(\App\Services\ReportService::class)->pdvAccounts($this->t1->id, null, null)['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(130000, $rows[0]['reste_du']); // 300 000 − 100 000 − 50 000 − 20 000

        $st = app(\App\Services\ReportService::class)->pdvStatement('76000001', $this->t1->id, null, null);
        $this->assertSame(130000, $st['closing']);
    }

    /* ---------- Pages et droits ---------- */

    public function test_simplifier_masque_les_onglets_du_menu_de_l_utilisateur(): void
    {
        $this->actingAs($this->tdp)->get(route('account.simplifier'))->assertOk()->assertSee('Enregistrer mon menu');

        // La tête de pont ne garde que Saisie et Comptes PDV
        $this->actingAs($this->tdp)->put(route('account.simplifier.update'), ['onglets' => ['saisie', 'pdv']])
            ->assertRedirect(route('account.simplifier'));
        $this->tdp->refresh();
        $this->assertSame(['saisie', 'pdv'], $this->tdp->ongletsVisibles());
        $this->assertSame('saisie', $this->tdp->routeAccueil()); // « Opérations » masqué → premier onglet affiché
        $this->actingAs($this->tdp)->get(route('home'))->assertRedirect(route('saisie'));

        $page = $this->actingAs($this->tdp)->get(route('journal'))->assertOk();
        $page->assertSee('data-tab="saisie"', false)->assertDontSee('data-tab="bilan"', false);
        // Page masquée toujours accessible ; son onglet s'affiche tant qu'on s'y trouve
        $this->actingAs($this->tdp)->get(route('bilan'))->assertOk()->assertSee('data-tab="bilan"', false);

        // Les autres utilisateurs ne sont pas concernés
        $this->actingAs($this->admin)->get(route('journal'))->assertSee('data-tab="bilan"', false);

        // Au moins un onglet ; pas d'onglet hors du rôle
        $this->actingAs($this->tdp)->put(route('account.simplifier.update'), ['onglets' => []])->assertSessionHasErrors('onglets');
        $this->actingAs($this->agent)->put(route('account.simplifier.update'), ['onglets' => ['saisie', 'tableau']])->assertSessionHasErrors('onglets.1');
    }

    public function test_tete_de_pont_choisit_les_types_d_operation_de_ses_agents(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $autreAgent = User::factory()->create(['username' => 'agent_t2', 'nom' => 'Agent T2', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t2->id]);

        // Page réservée à la tête de pont (et à l'admin) ; elle ne liste que ses agents
        $this->actingAs($this->tdp)->get(route('admin.agents'))->assertOk()->assertSee(route('admin.agents.update', $this->agent), false)
            ->assertDontSee(route('admin.agents.update', $autreAgent), false);
        $this->actingAs($this->agent)->get(route('admin.agents'))->assertForbidden();
        $this->actingAs($this->agent)->put(route('admin.agents.update', $this->agent), ['tuiles' => array_keys(Caisse::TILES)])->assertForbidden();
        $this->actingAs($this->tdp)->put(route('admin.agents.update', $autreAgent), ['tuiles' => ['achat_uv:especes']])->assertNotFound();
        $this->actingAs($this->tdp)->put(route('admin.agents.update', $this->tdp2), ['tuiles' => ['achat_uv:especes']])->assertNotFound();
        $this->actingAs($this->tdp)->put(route('admin.agents.update', $this->agent), ['tuiles' => []])->assertSessionHasErrors('tuiles');

        $this->actingAs($this->tdp)->put(route('admin.agents.update', $this->agent), ['tuiles' => ['reglement_especes:especes', 'achat_uv:credit']])
            ->assertRedirect(route('admin.agents'));
        $this->assertSame(['achat_uv:credit', 'reglement_especes:especes'], $this->agent->refresh()->tuilesSaisie());

        // Saisie de l'agent : seules les tuiles autorisées ; la première devient la tuile sélectionnée
        $page = $this->actingAs($this->agent)->get(route('saisie'))->assertOk();
        $page->assertSee('data-tile-key="achat_uv:credit"', false)->assertSee('data-tile-key="reglement_especes:especes"', false)
            ->assertDontSee('data-tile-key="achat_uv:especes"', false)->assertDontSee('data-tile-key="depot_caisse:especes"', false)
            ->assertSee('name="tile" id="tileInput" value="achat_uv:credit"', false);
        // Préremplissage (ex. depuis un SMS) vers un type non autorisé : non proposé
        $this->actingAs($this->agent)->get(route('saisie', ['type_op' => 'achat_uv', 'reglement' => 'especes']))
            ->assertDontSee('data-tile-key="achat_uv:especes"', false);

        // Type non autorisé refusé par le serveur
        $avant = Operation::count();
        $this->op($this->agent, 'achat_uv:especes', 50000)->assertSessionHas('error');
        $this->assertSame($avant, Operation::count());

        // Type autorisé : en attente dans l'onglet Validation de la tête de pont
        $this->op($this->agent, 'achat_uv:credit', 50000)->assertSessionHasNoErrors();
        $op = Operation::latest('id')->firstOrFail();
        $this->assertSame(['achat_uv', 'credit', 'en_attente'], [$op->type_op, $op->reglement, $op->statut]);
        $this->actingAs($this->tdp)->get(route('validation'))->assertOk()->assertSee(route('operations.validate', $op), false);

        // La tête de pont garde toutes les tuiles
        $this->actingAs($this->tdp)->get(route('saisie'))->assertSee('data-tile-key="depot_caisse:especes"', false);
        $this->actingAs($this->tdp)->post(route('operations.store'), ['tile' => 'depot_caisse:especes', 'montant' => '1000', 'montant_confirme' => '1000'])
            ->assertSessionHasNoErrors();
    }

    public function test_tete_de_pont_choisit_l_interface_de_saisie(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        // Interface complète par défaut
        $this->actingAs($this->agent)->get(route('saisie'))->assertOk()->assertSee('id="opForm"', false)->assertDontSee('id="simpleForm"', false);

        $this->actingAs($this->agent)->put(route('admin.agents.interface'), ['saisie_interface' => 'simple'])->assertForbidden();
        $this->actingAs($this->tdp)->put(route('admin.agents.interface'), ['saisie_interface' => 'autre'])->assertSessionHasErrors('saisie_interface');
        $this->actingAs($this->tdp)->put(route('admin.agents.interface'), ['saisie_interface' => 'simple'])->assertRedirect(route('admin.agents'));
        $this->assertSame('simple', $this->t1->refresh()->saisie_interface);

        // Agent et tête de pont : Téléphone, Type d'opération (types autorisés seulement), Montant, Valider
        $this->actingAs($this->tdp)->put(route('admin.agents.update', $this->agent), ['tuiles' => ['achat_uv:especes', 'depot_caisse:especes']])
            ->assertSessionHasNoErrors();
        $this->agent->refresh();
        $page = $this->actingAs($this->agent)->get(route('saisie'))->assertOk();
        $page->assertSee('id="simpleForm"', false)->assertDontSee('id="opForm"', false)
            ->assertSee('<option value="achat_uv:especes"', false)->assertSee('<option value="depot_caisse:especes"', false)
            ->assertDontSee('<option value="achat_uv:credit"', false)->assertSee('Valider');
        $this->actingAs($this->tdp)->get(route('saisie'))->assertSee('<option value="achat_uv:credit"', false);

        // Envoi depuis l'interface simplifiée : en attente chez la tête de pont
        $this->op($this->agent, 'achat_uv:especes', 50000)->assertSessionHasNoErrors();
        $this->assertSame('en_attente', Operation::latest('id')->firstOrFail()->statut);

        // Soldes et journal de la session sous le formulaire : achat espèces en bleu, retour en rouge
        $this->actingAs($this->tdp)->put(route('admin.agents.update', $this->agent), ['tuiles' => ['achat_uv:especes', 'retour_uv:especes']]);
        $this->agent->refresh();
        $this->op($this->agent, 'retour_uv:especes', 20000)->assertSessionHasNoErrors();
        $page = $this->actingAs($this->agent)->get(route('saisie'))->assertOk()
            ->assertSee('Solde espèces')->assertSee('Solde UV')->assertSee('Saisies en attente de validation comprises.')
            ->assertSee('class="sm-j-achat ', false)->assertSee('class="sm-j-retour ', false)
            ->assertSeeInOrder(['Retour (remboursé en espèces)', 'Achat (payé en espèces)']); // plus récent d'abord
        $this->assertStringContainsString('Achats espèces : <strong>' . fcfa(50000), $page->getContent());
        $this->assertStringContainsString('Retours : <strong>' . fcfa(20000), $page->getContent());

        // Modification : interface complète ; autre tête de pont : non concernée
        $op = Operation::latest('id')->firstOrFail();
        $this->actingAs($this->agent)->get(route('saisie', ['edit' => $op->id]))->assertSee('id="opForm"', false);
        $this->actingAs($this->tdp2)->get(route('saisie'))->assertDontSee('id="simpleForm"', false);
        $this->actingAs($this->tdp)->get(route('admin.agents'))->assertOk()->assertSee('Interface simplifiée');
    }

    public function test_chaque_profil_voit_ses_pages(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $s = $this->sessionT1();

        $pages = [
            'admin' => ['saisie', 'journal', 'validation', 'sessions', 'pdv', 'rapprochement', 'reclamations', 'bilan', 'tableau', 'admin.tdps', 'admin.users', 'admin.pdvs', 'admin.audit', 'account.password'],
            'tdp' => ['saisie', 'journal', 'validation', 'sessions', 'pdv', 'reclamations', 'bilan', 'rapprochement', 'admin.ticket', 'admin.agents', 'account.password', 'account.simplifier'],
            'agent' => ['saisie', 'journal'],
            'consult' => ['journal', 'sessions', 'pdv', 'reclamations', 'bilan', 'tableau'],
        ];
        $forbidden = [
            'tdp' => ['tableau', 'admin.users', 'admin.tdps', 'admin.audit', 'admin.pdvs', 'admin.portefeuilles', 'admin.sauvegardes'],
            'agent' => ['validation', 'sessions', 'pdv', 'bilan', 'admin.pdvs', 'reclamations'],
            'consult' => ['saisie', 'validation', 'admin.users'],
        ];
        $users = ['admin' => $this->admin, 'tdp' => $this->tdp, 'agent' => $this->agent, 'consult' => $this->consult];

        foreach ($pages as $who => $routes) {
            foreach ($routes as $r) {
                $this->actingAs($users[$who])->get(route($r))->assertOk();
            }
        }
        foreach ($forbidden as $who => $routes) {
            foreach ($routes as $r) {
                $this->actingAs($users[$who])->get(route($r))->assertForbidden();
            }
        }

        $this->actingAs($this->tdp)->get(route('sessions.fiche', $s))->assertOk()->assertSee('Fiche de session de caisse');
        $this->actingAs($this->tdp)->get(route('pdv.statement', '76000001'))->assertOk();
        $this->actingAs($this->tdp)->get(route('journal', ['export' => 'csv']))->assertOk();
        $this->actingAs($this->tdp2)->get(route('sessions.fiche', $s))->assertForbidden();
        $this->actingAs($this->admin)->withSession(['ctx_tdp_id' => $this->t1->id])->getJson(route('rapprochement.operations'))->assertOk()->assertJsonCount(1, 'operations');
        $this->actingAs($this->agent)->get(route('home'))->assertRedirect(route('saisie'));
    }

    public function test_parametres_groupes_et_rapprochement_ouvert_a_la_tete_de_pont(): void
    {
        // Paramètres en trois blocs pour l'admin ; la tête de pont ne voit que ses réglages
        $this->actingAs($this->admin)->get(route('account.simplifier'))->assertOk()
            ->assertSeeInOrder(['Réseau', 'Écran de saisie', 'Comptes', 'Mon menu', 'Système', 'Sauvegardes']);
        $this->actingAs($this->tdp)->get(route('account.simplifier'))->assertOk()
            ->assertSee('Écran de saisie')->assertDontSee('Sauvegardes')->assertDontSee('Utilisateurs');
        $this->actingAs($this->agent)->get(route('account.simplifier'))->assertOk()->assertDontSee('Écran de saisie');

        // Menu allégé : SMS reçus, Journal, Rapprochement et Réclamations sont dans Paramètres › Suivi (selon les droits)
        $this->actingAs($this->tdp)->get(route('journal'))->assertOk()->assertSee('Validation')
            ->assertDontSee('data-tab="rapprochement"', false)->assertDontSee('data-tab="journal"', false)
            ->assertDontSee('data-tab="sms"', false)->assertDontSee('data-tab="reclamations"', false)
            ->assertDontSee('Paramètres du registre')
            ->assertSeeInOrder(['Suivi', 'SMS reçus', 'Journal', 'Rapprochement', 'Réclamations']);
        $this->actingAs($this->tdp)->get(route('account.simplifier'))->assertSee('Paramètres du registre')->assertSee(route('rapprochement'));
        $this->actingAs($this->agent)->get(route('account.password'))->assertOk()
            ->assertSee(route('sms'))->assertSee(route('journal'))->assertDontSee(route('rapprochement'))->assertDontSee(route('reclamations'));
        foreach (['sms', 'rapprochement', 'reclamations'] as $page) {
            $this->actingAs($this->tdp)->get(route($page))->assertOk()->assertSee('settings-groups', false);
        }
        // Rapprochement limité à SA tête de pont
        $this->open($this->tdp2, 0, 500000);
        $this->op($this->tdp2, 'achat_uv:especes', 50000, '76000001');
        $this->actingAs($this->tdp)->withSession(['ctx_tdp_id' => $this->t2->id])
            ->getJson(route('rapprochement.operations'))->assertOk()
            ->assertJsonPath('tdp.id', $this->t1->id)->assertJsonCount(0, 'operations');
        $this->actingAs($this->agent)->get(route('rapprochement'))->assertForbidden();
    }

    public function test_rapprochement_fournit_les_sms_du_jour(): void
    {
        Pdv::create(['numero' => '78953962', 'actif' => true]);
        $sms = fn (string $exp, string $msg, string $quand, ?int $tdp = null) => \App\Models\SmsRecu::create([
            'tete_de_pont_id' => $tdp ?? $this->t1->id, 'expediteur' => $exp, 'message' => $msg, 'recu_le' => $quand, 'empreinte' => hash('sha256', $exp . $msg . $quand . $tdp),
        ]);
        $sms('+22378953962', 'Retour 500.000 78953962', '2026-11-29 12:27:10');
        $sms('+22399999999', 'Numero hors annuaire', '2026-11-29 12:00:00');
        $sms('+22378953962', 'Autre journee', '2026-11-28 12:00:00');
        $sms('+22378953962', 'Autre tete de pont', '2026-11-29 12:00:00', $this->t2->id);

        $this->actingAs($this->admin)->withSession(['ctx_tdp_id' => $this->t1->id])
            ->getJson(route('rapprochement.operations', ['journee' => '2026-11-29']))->assertOk()
            ->assertJsonCount(1, 'sms')
            ->assertJsonPath('sms.0.heure', '12:27:10')
            ->assertJsonPath('sms.0.message', 'Retour 500.000 78953962')
            ->assertJsonPath('tdpNumeros', ['70000001', '70000002']);
        $this->actingAs($this->admin)->get(route('rapprochement'))->assertOk()
            ->assertSee('js/sms-analyse.js', false)->assertSee('SMS ↔ relevé')->assertSee('.xls,.xlsx', false);

        // Audit des retours PDV : SMS de toute la période du relevé (plusieurs jours), avec leur date
        $this->actingAs($this->admin)->withSession(['ctx_tdp_id' => $this->t1->id])
            ->getJson(route('rapprochement.sms', ['du' => '2026-11-28', 'au' => '2026-11-29']))->assertOk()
            ->assertJsonCount(2, 'sms')
            ->assertJsonPath('sms.0.date', '2026-11-28')->assertJsonPath('sms.0.message', 'Autre journee')
            ->assertJsonPath('sms.1.date', '2026-11-29');
        $this->actingAs($this->tdp)->get(route('rapprochement'))->assertSee('Audit retours PDV')->assertSee('rapprochement\/sms.json', false);
        $this->actingAs($this->agent)->getJson(route('rapprochement.sms'))->assertForbidden();
    }

    public function test_montant_en_milliers_doit_etre_confirme(): void
    {
        $this->open($this->tdp, 100000, 5000000);

        // « Retour 1300 » : 1 300 F sans confirmation → refusé, rien n'est enregistré
        $this->op($this->agent, 'achat_uv:especes', 1300, '76000001', ['montant_confirme' => ''])
            ->assertSessionHas('error', fn ($m) => str_contains($m, "ne s'agit-il pas de") && str_contains($m, '× 1 000'));
        // Confirmation d'un autre montant que celui saisi → refusé aussi
        $this->op($this->agent, 'achat_uv:especes', 1300, '76000001', ['montant_confirme' => '1000'])->assertSessionHas('error');
        $this->assertSame(0, Operation::count());

        // Montant confirmé explicitement → accepté
        $this->op($this->agent, 'achat_uv:especes', 1300, '76000001', ['montant_confirme' => '1300'])->assertSessionMissing('error');
        // Montant normal → aucune confirmation demandée
        $this->op($this->agent, 'achat_uv:especes', 1300000, '76000002', ['montant_confirme' => ''])->assertSessionMissing('error');
        $this->assertSame(2, Operation::count());

        // La tête de pont voit l'alerte sur la carte à valider
        $this->actingAs($this->tdp)->get(route('validation'))->assertOk()->assertSee('Montant inhabituellement petit');
    }

    public function test_session_de_la_veille_non_cloturee_bloque_la_saisie(): void
    {
        $this->open($this->tdp, 1000000, 5000000);                       // session du 29/11
        $this->op($this->agent, 'achat_uv:especes', 100000)->assertSessionMissing('error');
        $pending = Operation::firstOrFail();

        // 30/11 à 02:00 : encore avant l'heure de bascule (04:00) → saisie acceptée
        Carbon::setTestNow('2026-11-30 02:00:00');
        $this->op($this->tdp, 'achat_uv:especes', 200000)->assertSessionMissing('error');

        // 30/11 à 05:00 : la session du 29/11 aurait dû être clôturée → saisie bloquée pour tous
        Carbon::setTestNow('2026-11-30 05:00:00');
        $this->op($this->tdp, 'achat_uv:especes', 300000)->assertSessionHas('error', fn ($m) => str_contains($m, 'Saisie bloquée'));
        $this->op($this->agent, 'achat_uv:especes', 300000)->assertSessionHas('error', fn ($m) => str_contains($m, 'Saisie bloquée'));
        $this->assertSame(2, Operation::count());
        $this->actingAs($this->tdp)->get(route('saisie'))->assertOk()->assertSee('non clôturée');

        // La tête de pont peut toujours valider, clôturer, puis ouvrir la journée : la saisie reprend
        $this->actingAs($this->tdp)->post(route('operations.validate', $pending))->assertSessionMissing('error');
        $this->close($this->tdp, 1300000, 4700000)->assertSessionMissing('error');
        $this->open($this->tdp, 1300000, 4700000)->assertSessionMissing('error');
        $this->op($this->tdp, 'achat_uv:especes', 300000)->assertSessionMissing('error');
        $this->assertSame('2026-11-30', Operation::latest('id')->first()->journeeIso());
    }

    public function test_sauvegarde_de_la_base_et_telechargement_reserve_a_l_admin(): void
    {
        $dir = sys_get_temp_dir() . '/caisse_test_sauvegardes_' . uniqid();
        config(['caisse.sauvegarde.dossier' => $dir]);

        $this->artisan('caisse:sauvegarde')->assertSuccessful();
        $files = glob("{$dir}/caisse_*.gz");
        $this->assertCount(1, $files);
        $this->assertGreaterThan(100, filesize($files[0]));
        $nom = basename($files[0]);

        $this->actingAs($this->admin)->get(route('admin.sauvegardes'))->assertOk()->assertSee($nom);
        $this->actingAs($this->admin)->get(route('admin.sauvegardes.download', $nom))->assertOk();
        $this->actingAs($this->tdp)->get(route('admin.sauvegardes'))->assertForbidden();
        $this->actingAs($this->tdp)->get(route('admin.sauvegardes.download', $nom))->assertForbidden();
        // Nom de fichier détourné (« ../ ») : refusé
        $this->actingAs($this->admin)->get('/admin/sauvegardes/..%2F..%2F.env')->assertNotFound();

        array_map('unlink', glob("{$dir}/*") ?: []);
        @unlink("{$dir}/.htaccess");
        @rmdir($dir);
    }

    public function test_securite_entetes_et_export_csv_sans_formule(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000, '76000001', ['commentaire' => '=HYPERLINK("http://pirate")']);

        $page = $this->actingAs($this->tdp)->get(route('journal'));
        $page->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff');

        $csv = $this->actingAs($this->tdp)->get(route('journal', ['export' => 'csv']))->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(';=HYPERLINK', $csv);
    }

    /* ---------- Corrections de l'audit des rôles et de la saisie ---------- */

    public function test_agent_ne_touche_qu_a_ses_propres_saisies(): void
    {
        $this->open($this->tdp, 1000000, 5000000);
        $agentB = User::factory()->create(['username' => 'agentb', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $this->op($this->agent, 'achat_uv:especes', 100000);
        $op = Operation::firstOrFail();

        $this->actingAs($agentB)->put(route('operations.update', $op), ['tile' => 'achat_uv:especes', 'montant' => '900000', 'montant_confirme' => '900000', 'pdv_numero' => '76000001'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'propres saisies'));
        $this->actingAs($agentB)->delete(route('operations.destroy', $op))->assertSessionHas('error', fn ($m) => str_contains($m, 'propres saisies'));
        $this->assertSame(100000, $op->fresh()->montant);
        // L'auteur, lui, peut supprimer sa saisie en attente
        $this->actingAs($this->agent)->delete(route('operations.destroy', $op))->assertSessionMissing('error');
        $this->assertSame(0, Operation::count());
    }

    public function test_modification_d_une_operation_validee_exige_un_motif(): void
    {
        $this->open($this->tdp, 1000000, 5000000);
        $this->op($this->tdp, 'achat_uv:especes', 100000);
        $op = Operation::firstOrFail();
        $data = ['tile' => 'achat_uv:especes', 'montant' => '50000', 'montant_confirme' => '50000', 'pdv_numero' => '76000001'];

        $this->actingAs($this->tdp)->put(route('operations.update', $op), $data)->assertSessionHas('error', fn ($m) => str_contains($m, 'Motif obligatoire'));
        $this->assertSame(100000, $op->fresh()->montant);
        $this->actingAs($this->tdp)->put(route('operations.update', $op), $data + ['motif_modification' => 'Erreur constatée avec le PDV'])->assertSessionMissing('error');
        $this->assertSame(50000, $op->fresh()->montant);
        $this->assertSame('Erreur constatée avec le PDV', $op->fresh()->motif_modification);
    }

    public function test_reference_operateur_unique(): void
    {
        $this->open($this->tdp, 1000000, 5000000);
        $this->op($this->agent, 'achat_uv:especes', 100000, '76000001', ['reference_op' => 'PP261126.1745.A61672'])->assertSessionMissing('error');
        $this->op($this->tdp, 'achat_uv:especes', 100000, '76000001', ['reference_op' => 'pp261126.1745.a61672'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Doublon'));
        $this->assertSame(1, Operation::count());
        // Une fois l'opération annulée, la référence peut être réutilisée
        $this->actingAs($this->tdp)->post(route('operations.cancel', Operation::firstOrFail()), ['motif' => 'Erreur de PDV']);
        $this->op($this->tdp, 'achat_uv:especes', 100000, '76000001', ['reference_op' => 'PP261126.1745.A61672'])->assertSessionMissing('error');
    }

    public function test_paiement_de_dette_plafonne_a_la_dette_due(): void
    {
        $this->open($this->tdp, 1000000, 5000000);
        $this->op($this->tdp, 'reglement_especes:especes', 300000, '76000077')->assertSessionHas('error', fn ($m) => str_contains($m, 'aucune dette'));
        $this->op($this->tdp, 'achat_uv:credit', 500000, '76000077')->assertSessionMissing('error');
        $this->op($this->tdp, 'reglement_especes:especes', 600000, '76000077')->assertSessionHas('error', fn ($m) => str_contains($m, 'ne doit que'));
        $this->op($this->agent, 'reglement_especes:especes', 300000, '76000077')->assertSessionMissing('error');   // en attente
        // Les paiements en attente sont déduits : il ne reste que 200 000 F à encaisser
        $this->op($this->agent, 'reglement_especes:especes', 300000, '76000077')->assertSessionHas('error', fn ($m) => str_contains($m, 'ne doit que'));
        $this->op($this->tdp, 'reglement_especes:especes', 200000, '76000077')->assertSessionMissing('error');
    }

    public function test_montant_tres_eleve_et_nouveau_pdv_a_confirmer(): void
    {
        $this->open($this->tdp, 1000000, 5000000);
        $this->op($this->tdp, 'appro_uv:banque', 500000000, '', ['montant_confirme' => ''])->assertSessionHas('error', fn ($m) => str_contains($m, 'très élevé'));
        $this->op($this->tdp, 'appro_uv:banque', 500000000, '')->assertSessionMissing('error');

        Pdv::create(['numero' => '76000001', 'actif' => true]);
        $this->op($this->agent, 'achat_uv:especes', 100000, '76000002', ['pdv_nouveau_confirme' => ''])->assertSessionHas('error', fn ($m) => str_contains($m, "n'est pas dans l'annuaire"));
        $this->assertNull(Pdv::find('76000002'));
        $this->op($this->agent, 'achat_uv:especes', 100000, '76000001', ['pdv_nouveau_confirme' => ''])->assertSessionMissing('error');
        $this->op($this->agent, 'achat_uv:especes', 100000, '76000002')->assertSessionMissing('error');
        $this->assertNotNull(Pdv::find('76000002'));
    }

    public function test_tete_de_pont_desactivee(): void
    {
        $this->open($this->tdp, 1000000, 5000000);
        $this->t1->update(['actif' => false]);
        // Les comptes rattachés sont déconnectés, l'admin ne peut plus saisir dessus
        $this->actingAs($this->agent)->get(route('saisie'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($this->admin)->withSession(['ctx_tdp_id' => $this->t1->id])
            ->post(route('operations.store'), ['tile' => 'achat_uv:especes', 'montant' => '100000', 'pdv_numero' => '76000001', 'pdv_nouveau_confirme' => '76000001'])
            ->assertSessionHas('error');
        $this->assertSame(0, Operation::count());
    }

    public function test_saisies_importantes_validees_par_leur_auteur_signalees(): void
    {
        $this->open($this->tdp, 1000000, 10000000);
        $this->op($this->tdp, 'achat_uv:credit', 6000000, '76000001');
        $this->op($this->tdp, 'achat_uv:credit', 100000, '76000002');
        $page = $this->actingAs($this->admin)->get(route('tableau'))->assertOk();
        $page->assertSee('Saisies validées par leur auteur');
        // Seule l'opération au-dessus du seuil (5 M F) est signalée
        $page->assertViewHas('autoValidees', fn ($ops) => $ops->count() === 1 && $ops->first()->pdv_numero === '76000001');
    }

    public function test_admin_vide_une_session_sans_toucher_aux_sms(): void
    {
        $dir = sys_get_temp_dir() . '/caisse_test_vider_' . uniqid();
        config(['caisse.sauvegarde.dossier' => $dir]);

        $this->open($this->tdp, 100000, 1000000);
        $this->open($this->tdp2, 0, 0);
        $this->op($this->tdp, 'achat_uv:especes', 50000, '76000001');
        $this->op($this->agent, 'achat_uv:especes', 30000, '76000002'); // en attente
        $this->op($this->tdp, 'envoi_uv:banque', 200000, '', ['mirror_tdp_id' => (string) $this->t2->id]); // réception en attente chez T2
        $s = $this->sessionT1();
        \App\Models\Reclamation::create(['numero_dossier' => 'REC-V-1', 'tete_de_pont_id' => $this->t1->id, 'journee' => '2026-11-29',
            'operation_id' => Operation::where('session_caisse_id', $s->id)->value('id')]);
        \App\Models\SmsRecu::create(['tete_de_pont_id' => $this->t1->id, 'expediteur' => '+22376000001', 'message' => 'Retour 50.000',
            'recu_le' => '2026-11-29 07:30:00', 'empreinte' => str_repeat('a', 64)]);
        $this->assertSame(3, Operation::where('session_caisse_id', $s->id)->count());
        $this->assertSame(1, Operation::where('tete_de_pont_id', $this->t2->id)->count());

        // Réservé à l'administrateur ; confirmation et mot de passe exigés
        $this->actingAs($this->tdp)->post(route('sessions.vider', $s), ['confirmation' => 'SUPPRIMER', 'password' => 'password123'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('sessions.vider', $s), ['confirmation' => 'oui', 'password' => 'password123'])->assertSessionHasErrors('confirmation');
        $this->actingAs($this->admin)->post(route('sessions.vider', $s), ['confirmation' => 'SUPPRIMER', 'password' => 'faux'])->assertSessionHasErrors('password');
        $this->assertSame(3, Operation::where('session_caisse_id', $s->id)->count());

        // Session clôturée puis vidée : opérations supprimées, session rouverte, SMS intacts
        $this->actingAs($this->tdp)->post(route('operations.validate', Operation::where('statut', 'en_attente')->where('tete_de_pont_id', $this->t1->id)->firstOrFail()));
        $this->close($this->tdp, 130000, 770000, 'test');
        $this->assertFalse($s->fresh()->isOpen());
        $this->actingAs($this->admin)->withSession(['ctx_tdp_id' => $this->t1->id])->get(route('sessions'))->assertSee('Vider la session');
        $this->actingAs($this->tdp)->get(route('sessions'))->assertDontSee('Vider la session');

        $this->actingAs($this->admin)->post(route('sessions.vider', $s), ['confirmation' => 'SUPPRIMER', 'password' => 'password123'])
            ->assertRedirect(route('sessions'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(0, Operation::withTrashed()->where('session_caisse_id', $s->id)->count());
        $this->assertSame(0, Operation::withTrashed()->where('tete_de_pont_id', $this->t2->id)->count()); // réception en attente effacée
        $s->refresh();
        $this->assertTrue($s->isOpen());
        $this->assertNull($s->solde_ferm_especes);
        $this->assertSame(100000, (int) $s->solde_ouv_especes);
        $this->assertSame(1, \App\Models\SmsRecu::count());
        $this->assertNull(\App\Models\Reclamation::first()->operation_id);
        $this->assertSame('session.vider', \App\Models\AuditLog::latest('id')->value('action'));
        $this->assertCount(1, glob("{$dir}/caisse_*.gz"));

        // La saisie reprend sur la même session
        $this->op($this->tdp, 'achat_uv:especes', 40000, '76000001')->assertSessionHasNoErrors();
        $this->assertSame(1, Operation::where('session_caisse_id', $s->id)->count());

        // Seule la dernière session peut être vidée
        $suivante = new SessionCaisse();
        $suivante->forceFill(['tete_de_pont_id' => $this->t1->id, 'journee' => '2026-11-30', 'statut' => 'fermee'])->save();
        $this->actingAs($this->admin)->post(route('sessions.vider', $s), ['confirmation' => 'SUPPRIMER', 'password' => 'password123'])
            ->assertSessionHas('error');
        $this->assertSame(1, Operation::where('session_caisse_id', $s->id)->count());

        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
    }

    public function test_purge_des_donnees_de_formation(): void
    {
        $dir = sys_get_temp_dir() . '/caisse_test_formation_' . uniqid();
        config(['caisse.sauvegarde.dossier' => $dir]);

        // Données d'essai : sessions, opérations (dont transfert lié et opération supprimée), réclamation, PDV auto, traces
        $this->open($this->tdp, 0, 500000);
        $this->open($this->tdp2, 0, 0);
        $this->op($this->tdp, 'achat_uv:especes', 50000, '76000099');
        $this->op($this->tdp, 'envoi_uv:banque', 200000, '', ['mirror_tdp_id' => (string) $this->t2->id]);
        Operation::where('pdv_numero', '76000099')->firstOrFail()->delete();
        \App\Models\Reclamation::create(['numero_dossier' => 'REC-TEST-1', 'tete_de_pont_id' => $this->t1->id, 'journee' => '2026-11-29']);
        \App\Models\AuditLog::record($this->tdp, 'test.action', 'test', 1, 'Trace de formation');
        $commercial = \App\Models\Commercial::create(['nom' => 'Awa', 'numero' => '71000001']);
        Pdv::create(['numero' => '76000500', 'responsable' => 'Boutique Awa', 'actif' => true]);
        Pdv::create(['numero' => '76000501', 'commercial_id' => $commercial->id, 'actif' => true]);
        $this->t1->update(['ticket_pied' => 'Merci']);
        $this->assertTrue(Pdv::whereKey('76000099')->exists());
        $this->assertGreaterThan(0, Operation::withTrashed()->count());

        // Réservé à l'administrateur
        foreach ([$this->tdp, $this->agent, $this->consult] as $u) {
            $this->actingAs($u)->get(route('admin.formation'))->assertForbidden();
            $this->actingAs($u)->post(route('admin.formation.purge'), ['confirmation' => 'SUPPRIMER', 'password' => 'password123'])->assertForbidden();
        }
        $this->actingAs($this->admin)->get(route('admin.formation'))->assertOk()->assertSee('Données de formation');

        // Mauvais mot de confirmation ou mauvais mot de passe : rien n'est supprimé
        $this->actingAs($this->admin)->post(route('admin.formation.purge'), ['confirmation' => 'supprimer', 'password' => 'password123'])->assertSessionHasErrors('confirmation');
        $this->actingAs($this->admin)->post(route('admin.formation.purge'), ['confirmation' => 'SUPPRIMER', 'password' => 'faux'])->assertSessionHasErrors('password');
        $this->assertGreaterThan(0, Operation::withTrashed()->count());
        $this->assertSame([], glob("{$dir}/caisse_*.gz") ?: []);

        $this->actingAs($this->admin)->post(route('admin.formation.purge'), ['confirmation' => 'SUPPRIMER', 'password' => 'password123'])
            ->assertRedirect(route('admin.formation'))->assertSessionHasNoErrors()->assertSessionHas('success');

        // Supprimé
        $this->assertSame(0, Operation::withTrashed()->count());
        $this->assertSame(0, SessionCaisse::count());
        $this->assertSame(0, \App\Models\Reclamation::count());
        $this->assertFalse(Pdv::whereKey('76000099')->exists());
        $this->assertSame(['formation.purge'], \App\Models\AuditLog::pluck('action')->all());
        // Conservé
        $this->assertSame(5, User::count());
        $this->assertSame(2, TeteDePont::count());
        $this->assertSame('Merci', $this->t1->fresh()->ticket_pied);
        $this->assertTrue(Pdv::whereKey('76000500')->exists());
        $this->assertSame($commercial->id, Pdv::find('76000501')->commercial_id);
        // Sauvegarde faite juste avant
        $this->assertCount(1, glob("{$dir}/caisse_*.gz"));

        // On peut repartir en réel tout de suite
        $this->open($this->tdp, 0, 0)->assertSessionMissing('error');
        $this->assertSame(1, SessionCaisse::count());

        array_map('unlink', glob("{$dir}/*") ?: []);
        @unlink("{$dir}/.htaccess");
        @rmdir($dir);
    }

    public function test_commande_creation_admin(): void
    {
        $this->artisan('caisse:admin', ['username' => 'patron', 'nom' => 'Le Patron'])->assertSuccessful();
        $u = User::where('username', 'patron')->firstOrFail();
        $this->assertSame('admin', $u->role);
        $this->artisan('caisse:admin', ['username' => 'patron', 'nom' => 'Le Patron'])->assertFailed();
        $this->artisan('caisse:admin', ['username' => 'patron', 'nom' => 'Le Patron', '--reset' => true])->assertSuccessful();
    }
}
