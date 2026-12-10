<?php

namespace Tests\Feature;

use App\Models\AccesMobile;
use App\Models\Commercial;
use App\Models\Demande;
use App\Models\Pdv;
use App\Models\TeteDePont;
use App\Models\User;
use App\Services\DemandeSmsService;
use App\Services\OrangeSmsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Application mobile des commerciaux : accès (activation par SMS + PIN), API des demandes, SMS Orange à la tête de pont,
 * page « Demandes » (filtres, totaux par commercial, validation).
 */
class AppCommercialTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private TeteDePont $t2;
    private User $tdp;
    private User $tdp2;
    private User $agent;
    private Commercial $badji;
    private Commercial $djibo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:15:00');
        config(['services.orange_sms' => ['client_id' => '', 'client_secret' => '', 'sender_number' => '', 'sender_name' => '', 'country_code' => '223', 'verify' => null]]);
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '77989926', 'sheet_name' => 'T1']);
        $this->t2 = TeteDePont::create(['code' => 'T2', 'nom' => 'Marché', 'numero' => '70000002', 'sheet_name' => 'T2']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->tdp2 = User::factory()->create(['username' => 'tdp2', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t2->id]);
        $this->agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $this->badji = Commercial::create(['nom' => 'Badji', 'numero' => '91968466', 'telephone' => '91968466']);
        $this->djibo = Commercial::create(['nom' => 'Djibo', 'numero' => '91969920']);
        Pdv::create(['numero' => '94952221', 'responsable' => 'Boutique Awa', 'commercial_id' => $this->badji->id]);
        Pdv::create(['numero' => '90966439', 'responsable' => 'Kiosque Moussa', 'commercial_id' => $this->djibo->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** SMS « envoyés » pendant le test, sans appeler l'API Orange : [numéro, message]. */
    private array $smsCaptures = [];

    private function capturerSms(): void
    {
        $test = $this;
        $this->app->instance(OrangeSmsClient::class, new class($test) extends OrangeSmsClient {
            public function __construct(private $test) {}
            public function estConfigure(): bool { return true; }
            public function send(string $recipient, string $message): array { $this->test->noterSms($recipient, $message); return []; }
        });
    }

    public function noterSms(string $numero, string $message): void
    {
        $this->smsCaptures[] = [$numero, $message];
    }

    private function relacherSms(): void
    {
        $this->app->forgetInstance(OrangeSmsClient::class);
    }

    /** Code d'activation du dernier SMS envoyé à ce numéro. */
    private function dernierCode(string $numero): string
    {
        foreach (array_reverse($this->smsCaptures) as [$n, $m]) {
            if ($n === $numero && preg_match('/code d\'activation est (\d{6})/', $m, $x)) {
                return $x[1];
            }
        }
        $this->fail("Aucun code envoyé au {$numero}.");
    }

    private function activer(string $telephone, string $pin = '2580')
    {
        AccesMobile::query()->update(['code_envoye_le' => null]); // un code par minute et par numéro : le délai est testé à part
        $this->capturerSms();
        $this->postJson('/api/commercial/activation', ['telephone' => $telephone])->assertOk();
        $r = $this->postJson('/api/commercial/activation/confirmer', ['telephone' => $telephone, 'code' => $this->dernierCode(substr(preg_replace('/\D/', '', $telephone), -8)), 'pin' => $pin, 'appareil' => 'Tecno Spark']);
        $this->relacherSms();
        return $r;
    }

    /** Accès donné par la page Paramètres › App commerciaux, puis activé par SMS ; rend [accès, jeton du téléphone, PIN]. */
    private function donnerAcces(Commercial $c, string $pin = '2580', ?User $par = null, ?string $telephone = null): array
    {
        $telephone ??= $c->telephone ?: $c->numero;
        $this->actingAs($par ?? $this->tdp)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $c->id, 'telephone' => $telephone])
            ->assertRedirect(route('admin.app-commerciaux'))->assertSessionHas('success');
        $jeton = $this->activer($telephone, $pin)->assertOk()->json('jeton');
        return [AccesMobile::where('commercial_id', $c->id)->firstOrFail(), $jeton, $pin];
    }

    private function connexion(string $jeton, string $pin)
    {
        return $this->postJson('/api/commercial/connexion', ['pin' => $pin, 'appareil' => 'Tecno Spark'], ['Authorization' => 'Bearer ' . $jeton]);
    }

    private function ouvrirSession(Commercial $c): string
    {
        [, $jeton, $pin] = $this->donnerAcces($c);
        return $this->connexion($jeton, $pin)->assertOk()->json('session');
    }

    private function demande(string $session, array $extra = [])
    {
        return $this->postJson('/api/commercial/demandes', array_merge([
            'type' => 'retrait', 'pdv_numero' => '+223 94 95 22 21', 'montant' => 1500000,
            'nom_contact' => 'Boutique Awa', 'client_id' => 'c-' . bin2hex(random_bytes(6)),
        ], $extra), ['Authorization' => 'Bearer ' . $session]);
    }

    public function test_connexion_par_pin_rend_le_profil_et_le_portefeuille(): void
    {
        [$acces, $jeton, $pin] = $this->donnerAcces($this->badji);
        $this->assertNotSame($pin, $acces->pin_hash);
        $this->assertNotSame($jeton, $acces->jeton_hash);

        $r = $this->connexion($jeton, $pin)->assertOk()->assertJson(['ok' => true, 'commercial' => ['nom' => 'Badji'], 'tete_de_pont' => ['numero' => '77989926']]);
        $this->assertSame([['numero' => '94952221', 'nom' => 'Boutique Awa']], $r->json('portefeuille'));
        $this->assertSame('Tecno Spark', $acces->fresh()->appareil);

        $this->getJson('/api/commercial/moi', ['Authorization' => 'Bearer ' . $r->json('session')])->assertOk()->assertJsonPath('commercial.nom', 'Badji');
        // Le jeton du téléphone n'ouvre pas l'API sans PIN
        $this->getJson('/api/commercial/moi', ['Authorization' => 'Bearer ' . $jeton])->assertStatus(401)->assertJsonPath('code', 'session');
        $this->connexion('jeton-inconnu', $pin)->assertStatus(401);
    }

    public function test_activation_par_sms_puis_pin_choisi_par_le_commercial(): void
    {
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $this->badji->id, 'telephone' => '+223 91 96 84 66'])->assertRedirect();
        $acces = AccesMobile::firstOrFail();
        $this->assertSame('91968466', $acces->telephone);
        $this->assertFalse($acces->estActive());
        $this->actingAs($this->tdp)->get(route('admin.app-commerciaux'))->assertSee("En attente d'activation", false);

        // Numéro inconnu ; SMS non configuré
        $this->postJson('/api/commercial/activation', ['telephone' => '70112233'])->assertNotFound();
        $this->postJson('/api/commercial/activation', ['telephone' => '91968466'])->assertStatus(503);

        $this->capturerSms();
        $this->postJson('/api/commercial/activation', ['telephone' => '91 96 84 66'])->assertOk()->assertJsonPath('message', 'Code envoyé par SMS au 91 96 84 66.');
        $this->postJson('/api/commercial/activation', ['telephone' => '91968466'])->assertStatus(429); // un code par minute
        $code = $this->dernierCode('91968466');
        $this->assertNotSame($code, $acces->fresh()->code_hash);

        $faux = $code === '000000' ? '000001' : '000000';
        $confirmer = fn (string $c, string $pin = '2580') => $this->postJson('/api/commercial/activation/confirmer', ['telephone' => '91968466', 'code' => $c, 'pin' => $pin]);
        $confirmer($code, '1234')->assertStatus(422)->assertJsonPath('code', 'pin_simple'); // PIN refusé avant de compter un essai
        $confirmer($faux)->assertStatus(422)->assertJsonPath('code', 'code_faux')->assertJsonPath('essais_restants', 2);
        $r = $confirmer($code)->assertOk()->assertJsonPath('commercial.nom', 'Badji');
        $this->assertTrue($acces->fresh()->estActive());
        $confirmer($code)->assertStatus(422)->assertJsonPath('code', 'code_expire'); // code à usage unique

        // Ensuite : jeton du téléphone + PIN choisi
        $this->getJson('/api/commercial/moi', ['Authorization' => 'Bearer ' . $r->json('session')])->assertOk();
        $this->connexion($r->json('jeton'), '2580')->assertOk();
        $this->relacherSms();
    }

    public function test_code_sms_expire_ou_trois_essais_faux(): void
    {
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $this->badji->id, 'telephone' => '91968466']);
        $this->capturerSms();
        $this->postJson('/api/commercial/activation', ['telephone' => '91968466'])->assertOk();
        $code = $this->dernierCode('91968466');
        $faux = $code === '000000' ? '000001' : '000000';
        $confirmer = fn (string $c) => $this->postJson('/api/commercial/activation/confirmer', ['telephone' => '91968466', 'code' => $c, 'pin' => '2580']);
        $confirmer($faux)->assertJsonPath('essais_restants', 2);
        $confirmer($faux)->assertJsonPath('essais_restants', 1);
        $confirmer($faux)->assertJsonPath('code', 'code_expire');
        $confirmer($code)->assertJsonPath('code', 'code_expire'); // il faut un nouveau code

        Carbon::setTestNow('2026-12-09 10:17:00');
        $this->postJson('/api/commercial/activation', ['telephone' => '91968466'])->assertOk();
        $code = $this->dernierCode('91968466');
        Carbon::setTestNow('2026-12-09 10:28:00'); // plus de 10 min
        $confirmer($code)->assertJsonPath('code', 'code_expire');
        $this->relacherSms();
    }

    public function test_trois_codes_faux_bloquent_jusqu_a_la_reinitialisation(): void
    {
        [$acces, $jeton, $pin] = $this->donnerAcces($this->badji);
        $this->connexion($jeton, '1111')->assertStatus(422)->assertJsonPath('essais_restants', 2)->assertJsonPath('error', 'Code incorrect : 2 essais restants.');
        $this->connexion($jeton, '1112')->assertStatus(422)->assertJsonPath('essais_restants', 1);
        $this->connexion($jeton, '1113')->assertStatus(423);
        $this->connexion($jeton, $pin)->assertStatus(423); // bon code, mais bloqué
        $this->capturerSms();
        $this->postJson('/api/commercial/activation', ['telephone' => '91968466'])->assertStatus(423); // pas de contournement par SMS
        $this->relacherSms();
        $this->actingAs($this->tdp)->get(route('admin.app-commerciaux'))->assertSee('Bloqué');

        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.reinitialiser', $acces))->assertRedirect()->assertSessionHas('success');
        $this->connexion($jeton, $pin)->assertStatus(401)->assertJsonPath('code', 'activation'); // ancien téléphone à réactiver
        $nouveau = $this->activer('91968466', '7391')->assertOk()->json('jeton');
        $this->connexion($nouveau, '7391')->assertOk();
    }

    public function test_numero_obligatoire_et_unique(): void
    {
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $this->badji->id, 'telephone' => '1234'])->assertSessionHasErrors('telephone');
        $this->assertSame(0, AccesMobile::count());
        $this->donnerAcces($this->badji);
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $this->djibo->id, 'telephone' => '91968466'])->assertSessionHas('error');
        $this->assertSame(1, AccesMobile::count());
    }

    public function test_demande_enregistree_avec_reference_et_renvoi_sans_doublon(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $r = $this->demande($s, ['client_id' => 'abc-1'])->assertCreated()->assertJson(['ok' => true, 'doublon' => false]);
        $this->assertSame('R0912-0001', $r->json('demande.reference'));
        $this->assertSame('94952221', $r->json('demande.pdv_numero')); // +223 retiré
        $this->assertSame('en_attente', $r->json('demande.statut'));

        $this->demande($s, ['client_id' => 'abc-1'])->assertOk()->assertJson(['doublon' => true]);
        $this->assertSame(1, Demande::count());

        $this->demande($s, ['type' => 'achat', 'pdv_numero' => '0022390966439', 'montant' => 2000000])->assertCreated()->assertJsonPath('demande.reference', 'A0912-0002');
        $d = Demande::firstWhere('reference', 'R0912-0001');
        $this->assertSame($this->t1->id, $d->tete_de_pont_id);
        $this->assertSame('10:15', $d->heure);

        $liste = $this->getJson('/api/commercial/demandes?date=2026-12-09', ['Authorization' => 'Bearer ' . $s])->assertOk();
        $this->assertCount(2, $liste->json('demandes'));
    }

    public function test_demande_refusee_si_numero_ou_montant_invalide_et_petit_montant_a_confirmer(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s, ['pdv_numero' => '1234567'])->assertStatus(422)->assertJsonPath('error', 'Numéro du PDV invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9.');
        $this->demande($s, ['type' => 'depot'])->assertStatus(422);
        $this->demande($s, ['montant' => 1500])->assertStatus(422)->assertJsonPath('code', 'petit_montant');
        $this->demande($s, ['montant' => 1500, 'petit_montant_confirme' => true])->assertCreated();
        $this->assertSame(1, Demande::count());
    }

    public function test_demande_saisie_hors_connexion_garde_son_heure(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s, ['cree_le' => '2026-12-08T17:40:00+00:00'])->assertCreated()->assertJsonPath('demande.journee', '2026-12-08')->assertJsonPath('demande.heure', '17:40');
        // Date future ou trop ancienne : heure d'arrivée
        $this->demande($s, ['cree_le' => '2026-11-20T08:00:00+00:00'])->assertCreated()->assertJsonPath('demande.journee', '2026-12-09');
    }

    public function test_sms_orange_envoye_a_la_tete_de_pont(): void
    {
        config(['services.orange_sms.client_id' => 'id', 'services.orange_sms.client_secret' => 'secret', 'services.orange_sms.sender_number' => '+22370000000']);
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'api.orange.com/smsmessaging/*' => Http::response(['outboundSMSMessageRequest' => ['resourceURL' => 'x']], 201),
        ]);
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s)->assertCreated();

        $d = Demande::firstOrFail();
        $this->assertSame('envoye', $d->sms_statut);
        Http::assertSent(function ($req) {
            if (!str_contains($req->url(), 'smsmessaging')) {
                return false;
            }
            $m = $req['outboundSMSMessageRequest'];
            return $m['address'] === 'tel:+22377989926'
                && str_contains($m['outboundSMSTextMessage']['message'], "SYDRACI RETRAIT\nPDV 94952221 (Boutique Awa)\nMontant 1 500 000 F\nCI Badji 91968466");
        });
    }

    public function test_sms_en_echec_renvoye_par_la_commande(): void
    {
        config(['services.orange_sms.client_id' => 'id', 'services.orange_sms.client_secret' => 'secret', 'services.orange_sms.sender_number' => '22370000000']);
        Http::fakeSequence('api.orange.com/smsmessaging/*')->push([], 503)->push(['ok' => 1], 201);
        Http::fake(['api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'tok'])]);
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s)->assertCreated();
        $this->assertSame('echec', Demande::first()->sms_statut);

        Carbon::setTestNow('2026-12-09 10:20:00');
        $this->assertSame(1, app(DemandeSmsService::class)->renvoyerEnAttente());
        $this->assertSame('envoye', Demande::first()->sms_statut);
        $this->assertSame(2, Demande::first()->sms_essais);
    }

    public function test_sans_configuration_orange_le_sms_est_desactive(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s)->assertCreated();
        $this->assertSame('desactive', Demande::first()->sms_statut);
    }

    public function test_la_tete_de_pont_choisit_le_numero_ou_coupe_les_sms_des_demandes(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $this->capturerSms();
        $this->smsCaptures = [];

        // Par défaut : SMS au numéro de la tête de pont ; la page l'indique
        $this->actingAs($this->tdp)->get(route('admin.app-commerciaux'))->assertOk()
            ->assertSee('Recevoir un SMS à chaque demande')->assertSee('un SMS est envoyé au 77 98 99 26', false);
        $this->demande($s)->assertCreated();
        $this->assertSame('77989926', $this->smsCaptures[0][0] ?? null);

        // Autre numéro choisi par la tête de pont
        $this->actingAs($this->tdp)->put(route('admin.app-commerciaux.sms-demandes'), ['sms_actif' => '1', 'sms_numero' => '+223 66 12 34 56'])
            ->assertRedirect(route('admin.app-commerciaux'))->assertSessionHas('success', 'Un SMS sera envoyé au 66 12 34 56 à chaque demande.');
        $this->demande($s, ['montant' => 200000])->assertCreated();
        $this->assertSame('66123456', end($this->smsCaptures)[0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'demandes.sms']);

        // Numéro invalide refusé
        $this->actingAs($this->tdp)->put(route('admin.app-commerciaux.sms-demandes'), ['sms_actif' => '1', 'sms_numero' => '1234'])
            ->assertSessionHasErrors('sms_numero');

        // SMS coupé : la demande est enregistrée, aucun SMS
        $n = count($this->smsCaptures);
        $this->actingAs($this->tdp)->put(route('admin.app-commerciaux.sms-demandes'), ['sms_actif' => '0', 'sms_numero' => '66123456'])
            ->assertSessionHas('success');
        $this->demande($s, ['montant' => 300000])->assertCreated();
        $this->assertCount($n, $this->smsCaptures);
        $d = Demande::where('montant', 300000)->firstOrFail();
        $this->assertSame('desactive', $d->sms_statut);
        $this->assertStringContainsString('coupé par la tête de pont', $d->sms_erreur);

        // Réglage propre à chaque tête de pont : T2 reçoit toujours ses SMS
        $this->assertTrue(DemandeSmsService::actifPour($this->t2));
        $this->assertSame('70000002', DemandeSmsService::numeroPour($this->t2));
        $this->relacherSms();
    }

    public function test_versement_sans_pdv_valide_par_la_tete_de_pont(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $this->capturerSms();
        $this->smsCaptures = [];

        $r = $this->demande($s, ['type' => 'versement', 'pdv_numero' => '', 'nom_contact' => 'ignoré', 'montant' => 2000000])->assertCreated()
            ->assertJsonPath('demande.type', 'versement')->assertJsonPath('demande.pdv_numero', '');
        $this->assertSame('V0912-0001', $r->json('demande.reference'));
        $this->assertStringStartsWith("SYDRACI VERSEMENT\nMontant 2 000 000 F\nCI Badji 91968466", $this->smsCaptures[0][1] ?? '');

        // Un PDV n'est pas exigé pour un versement, mais l'est toujours pour un retour
        $this->demande($s, ['type' => 'retrait', 'pdv_numero' => ''])->assertStatus(422);
        $this->demande($s, ['type' => 'autre'])->assertStatus(422)->assertJsonPath('error', 'Choisissez « Envoi UV », « Retour » ou « Versement ».');

        $this->actingAs($this->tdp)->get(route('demandes', ['date' => '2026-12-09']))->assertOk()
            ->assertSee('Versements')->assertSee('espèces remises à la tête de pont')->assertSee(fcfa(2000000), false);
        $this->actingAs($this->tdp)->get(route('demandes', ['date' => '2026-12-09', 'type' => 'versement']))->assertOk()->assertSee('V0912-0001');
        $d = Demande::firstOrFail();
        $this->actingAs($this->tdp)->post(route('demandes.valider', $d))->assertSessionHas('success');
        $this->assertSame('validee', $d->fresh()->statut);
        $this->actingAs($this->tdp)->get(route('demandes.export', ['date' => '2026-12-09']))->assertOk();
        $this->relacherSms();
    }

    public function test_page_demandes_filtre_par_date_commercial_et_type(): void
    {
        $sb = $this->ouvrirSession($this->badji);
        $sd = $this->ouvrirSession($this->djibo);
        $this->demande($sb, ['type' => 'retrait', 'montant' => 1500000]);
        $this->demande($sb, ['type' => 'achat', 'montant' => 2000000, 'pdv_numero' => '90966439', 'nom_contact' => '']);
        $this->demande($sd, ['type' => 'retrait', 'montant' => 5000000, 'pdv_numero' => '90966439', 'nom_contact' => 'Kiosque Moussa']);

        $page = $this->actingAs($this->tdp)->get(route('demandes'))->assertOk();
        $page->assertSee('Demandes des commerciaux')->assertSee('94 95 22 21')->assertSee('Boutique Awa')
            ->assertSee('Badji')->assertSee('Djibo')->assertSee('Numéros chargés, retirés et versements')
            ->assertSee('PDV d’un autre commercial'); // 90966439 est dans le portefeuille de Djibo
        $this->assertSame(['nombre' => 3, 'achat' => 2000000, 'retrait' => 6500000, 'versement' => 0, 'en_attente' => 3], $page->viewData('totaux'));

        $p2 = $this->actingAs($this->tdp)->get(route('demandes', ['commercial' => $this->badji->id]))->assertOk();
        $this->assertCount(2, $p2->viewData('liste'));
        $this->assertCount(2, $p2->viewData('parCommercial')); // le tableau par commercial garde tout le monde

        $p3 = $this->actingAs($this->tdp)->get(route('demandes', ['type' => 'achat']))->assertOk();
        $this->assertCount(1, $p3->viewData('liste'));

        $p4 = $this->actingAs($this->tdp)->get(route('demandes', ['date' => '2026-12-08']))->assertOk();
        $this->assertCount(0, $p4->viewData('liste'));

        // Autre tête de pont : ne voit rien
        $this->assertCount(0, $this->actingAs($this->tdp2)->get(route('demandes'))->viewData('liste'));
        // L'agent consulte sans pouvoir valider
        $this->actingAs($this->agent)->get(route('demandes'))->assertOk()->assertDontSee('>Valider<', false);
    }

    public function test_tete_de_pont_valide_ou_rejette_et_le_commercial_voit_le_statut(): void
    {
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s, ['client_id' => 'v1']);
        $this->demande($s, ['client_id' => 'v2', 'montant' => 300000]);
        [$d1, $d2] = Demande::orderBy('id')->get()->all();

        $this->actingAs($this->agent)->post(route('demandes.valider', $d1))->assertForbidden();
        $this->actingAs($this->tdp2)->post(route('demandes.valider', $d1))->assertNotFound();
        $this->actingAs($this->tdp)->post(route('demandes.valider', $d1))->assertSessionHas('success');
        $this->actingAs($this->tdp)->post(route('demandes.rejeter', $d2), ['motif' => 'Doublon'])->assertSessionHas('success');
        $this->actingAs($this->tdp)->post(route('demandes.valider', $d2))->assertSessionHas('error'); // déjà traitée

        $l = collect($this->getJson('/api/commercial/demandes', ['Authorization' => 'Bearer ' . $s])->json('demandes'))->keyBy('client_id');
        $this->assertSame('validee', $l['v1']['statut']);
        $this->assertSame('rejetee', $l['v2']['statut']);
        $this->assertSame('Doublon', $l['v2']['motif_rejet']);

        // Les rejetées ne comptent pas dans les totaux
        $page = $this->actingAs($this->tdp)->get(route('demandes'));
        $this->assertSame(1500000, $page->viewData('totaux')['retrait']);
    }

    public function test_nouveau_numero_ou_nouveau_telephone_coupe_l_ancien(): void
    {
        [$acces, $jeton, $pin] = $this->donnerAcces($this->badji);
        $session = $this->connexion($jeton, $pin)->json('session');

        // Le même numéro réactivé sur un autre téléphone : l'ancien est coupé
        $autre = $this->activer('91968466', '8642')->assertOk()->json('jeton');
        $this->connexion($jeton, $pin)->assertStatus(401);
        $this->demande($session)->assertStatus(401); // la session de l'ancien téléphone est fermée aussi
        $this->connexion($autre, '8642')->assertOk();

        // Numéro changé par la tête de pont : nouvelle activation obligatoire, l'ancien numéro ne reçoit plus de code
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $this->badji->id, 'telephone' => '65001122'])->assertRedirect();
        $this->connexion($autre, '8642')->assertStatus(401);
        $this->postJson('/api/commercial/activation', ['telephone' => '91968466'])->assertNotFound();
        $this->activer('65001122')->assertOk();

        $this->actingAs($this->tdp2)->delete(route('admin.app-commerciaux.destroy', $acces))->assertNotFound();
        $this->actingAs($this->tdp2)->post(route('admin.app-commerciaux.reinitialiser', $acces))->assertNotFound();
        $this->actingAs($this->tdp)->delete(route('admin.app-commerciaux.destroy', $acces))->assertRedirect(route('admin.app-commerciaux'));
        $this->assertSame(0, AccesMobile::count());
    }

    public function test_ajouter_et_modifier_un_commercial_avec_numero_ci_et_numero_prive(): void
    {
        // Ajout manuel : numéro CI et numéro privé ; la connexion se fait avec le numéro privé
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.ajouter'), ['nom' => 'Moussa Traoré', 'numero' => '91 99 10 38', 'telephone' => '+223 76 12 34 56'])
            ->assertRedirect(route('admin.app-commerciaux'))->assertSessionHas('success');
        $c = Commercial::where('nom', 'Moussa Traoré')->firstOrFail();
        $this->assertSame(['91991038', '76123456'], [$c->numero, $c->numeroPrive()]);
        $acces = AccesMobile::where('commercial_id', $c->id)->firstOrFail();
        $this->assertSame(['76123456', $this->t1->id], [$acces->telephone, $acces->tete_de_pont_id]);
        $this->actingAs($this->tdp)->get(route('admin.app-commerciaux'))->assertSee('Moussa Traoré')->assertSee('91 99 10 38')->assertSee('76 12 34 56');

        $this->capturerSms();
        $this->postJson('/api/commercial/activation', ['telephone' => '91991038'])->assertNotFound(); // pas avec le numéro CI
        $this->relacherSms();
        $jeton = $this->activer('76123456')->assertOk()->assertJsonPath('commercial.numero', '91991038')->json('jeton');

        // Doublons refusés : numéro CI ou numéro privé d'un autre commercial
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.ajouter'), ['nom' => 'Autre', 'numero' => '91991038', 'telephone' => '65000001'])->assertSessionHas('error');
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.ajouter'), ['nom' => 'Autre', 'numero' => '65000002', 'telephone' => '76123456'])->assertSessionHas('error');
        $this->actingAs($this->tdp)->post(route('admin.app-commerciaux.ajouter'), ['nom' => '', 'numero' => '123', 'telephone' => ''])->assertSessionHasErrors(['nom', 'numero', 'telephone']);

        // Modifier le nom et le numéro CI : le téléphone reste activé
        $this->actingAs($this->tdp)->put(route('admin.app-commerciaux.modifier', $acces), ['nom' => 'Moussa Traoré Fils', 'numero' => '91991039', 'telephone' => '76123456'])
            ->assertRedirect()->assertSessionHas('success', 'Commercial Moussa Traoré Fils modifié.');
        $this->assertSame('91991039', $c->fresh()->numero);
        $this->connexion($jeton, '2580')->assertOk();

        // Nouveau numéro privé : l'ancien téléphone est coupé, activation avec le nouveau numéro
        $this->actingAs($this->tdp)->put(route('admin.app-commerciaux.modifier', $acces), ['nom' => 'Moussa Traoré Fils', 'numero' => '91991039', 'telephone' => '66554433'])->assertRedirect();
        $this->assertSame('66554433', $acces->fresh()->telephone);
        $this->connexion($jeton, '2580')->assertStatus(401);
        $this->activer('66554433')->assertOk();

        // Une autre tête de pont ne peut pas le modifier
        $this->actingAs($this->tdp2)->put(route('admin.app-commerciaux.modifier', $acces), ['nom' => 'X', 'numero' => '91991039', 'telephone' => '66554433'])->assertNotFound();
    }

    public function test_numero_prive_modifie_dans_les_portefeuilles_suit_l_acces(): void
    {
        [$acces, $jeton] = $this->donnerAcces($this->badji);
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->actingAs($admin)->post(route('admin.portefeuilles.commercial'), ['id' => $this->badji->id, 'nom' => 'Badji', 'numero' => '91968466', 'telephone' => '70 11 22 33'])->assertRedirect();
        $this->assertSame('70112233', $acces->fresh()->telephone);
        $this->connexion($jeton, '2580')->assertStatus(401); // nouvelle activation avec le nouveau numéro privé
        $this->actingAs($admin)->post(route('admin.portefeuilles.commercial'), ['id' => $this->djibo->id, 'nom' => 'Djibo', 'numero' => '91969920', 'telephone' => '70112233'])->assertSessionHas('error');
    }

    public function test_un_commercial_rattache_a_une_seule_tete_de_pont(): void
    {
        $this->donnerAcces($this->badji);
        $this->actingAs($this->tdp2)->post(route('admin.app-commerciaux.store'), ['commercial_id' => $this->badji->id, 'telephone' => '91968466'])->assertSessionHas('error');
        $this->actingAs($this->agent)->get(route('admin.app-commerciaux'))->assertForbidden();
    }

    public function test_parametrage_sms_orange_dans_la_caisse(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->actingAs($this->tdp)->get(route('admin.sms-orange'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.sms-orange'))->assertOk()->assertSee('À configurer');

        $this->actingAs($admin)->put(route('admin.sms-orange.update'), [
            'actif' => '1', 'client_id' => 'monId', 'client_secret' => 'super-secret', 'sender_number' => '+2230000', 'sender_name' => 'SYDRACI', 'country_code' => '223',
        ])->assertRedirect(route('admin.sms-orange'));
        $brut = \App\Models\Parametre::find('orange_sms_client_secret')->valeur;
        $this->assertNotSame('super-secret', $brut); // chiffré en base
        $this->assertSame('2230000', \App\Models\Parametre::find('orange_sms_sender_number')->valeur);
        $page = $this->actingAs($admin)->get(route('admin.sms-orange'))->assertOk()->assertSee('Prêt');
        $this->assertStringNotContainsString('super-secret', $page->getContent());

        // Secret vide à l'enregistrement suivant : l'ancien est gardé
        $this->actingAs($admin)->put(route('admin.sms-orange.update'), ['actif' => '1', 'client_id' => 'monId', 'sender_number' => '2230000', 'sender_name' => 'SYDRACI'])->assertRedirect();
        $this->assertSame($brut, \App\Models\Parametre::find('orange_sms_client_secret')->valeur);

        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'tok']),
            'api.orange.com/smsmessaging/*' => Http::response(['ok' => 1], 201),
        ]);
        $this->actingAs($admin)->post(route('admin.sms-orange.test'), ['numero' => '77 98 99 26'])->assertSessionHas('success');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth') && $r->hasHeader('Authorization', 'Basic ' . base64_encode('monId:super-secret')));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'tel%3A%2B2230000/requests') && $r['outboundSMSMessageRequest']['senderName'] === 'SYDRACI'
            && $r['outboundSMSMessageRequest']['address'] === 'tel:+22377989926');

        // Demande d'un commercial : SMS envoyé avec les réglages de la page
        $s = $this->ouvrirSession($this->badji);
        $this->demande($s)->assertCreated();
        $this->assertSame('envoye', Demande::firstOrFail()->sms_statut);

        // Envoi coupé : la demande est enregistrée, le SMS est « désactivé », puis renvoyé une fois réactivé
        $this->actingAs($admin)->put(route('admin.sms-orange.update'), ['client_id' => 'monId', 'sender_number' => '2230000'])->assertRedirect();
        $d = Demande::create([
            'tete_de_pont_id' => $this->t1->id, 'commercial_id' => $this->badji->id, 'journee' => '2026-12-09', 'heure' => '10:15',
            'type' => 'achat', 'pdv_numero' => '94952221', 'montant' => 500000, 'reference' => 'A0912-0099', 'client_id' => 'coupe-1',
        ]);
        app(DemandeSmsService::class)->envoyer($d);
        $this->assertSame('desactive', $d->fresh()->sms_statut);
        $this->assertSame('Envoi des SMS coupé dans Paramètres › SMS Orange.', $d->fresh()->sms_erreur);
        $this->actingAs($admin)->put(route('admin.sms-orange.update'), ['actif' => '1', 'client_id' => 'monId', 'sender_number' => '2230000'])->assertRedirect();
        $this->actingAs($admin)->post(route('admin.sms-orange.renvoyer'))->assertSessionHas('success', '1 SMS renvoyé(s) aux têtes de pont.');
        $this->assertSame('envoye', $d->fresh()->sms_statut);

        $this->actingAs($admin)->put(route('admin.sms-orange.update'), ['actif' => '1', 'sender_name' => 'NOM BEAUCOUP TROP LONG'])->assertSessionHasErrors('sender_name');
    }

    public function test_apk_telechargeable_par_lien_public(): void
    {
        $rep = $this->get('/app-sydraci')->assertOk(); // sans connexion : lien envoyé au commercial
        $this->assertSame('application/vnd.android.package-archive', $rep->headers->get('Content-Type'));
        $this->assertStringContainsString('SydraciCommercial.apk', (string) $rep->headers->get('Content-Disposition'));
        $this->actingAs($this->tdp)->get(route('admin.app-commerciaux'))->assertOk()
            ->assertSee('Télécharger l\'application (APK)', false)->assertSee(route('app-sydraci'));
    }

    public function test_version_publiee_pour_la_mise_a_jour_de_l_application(): void
    {
        $apk = public_path('telechargements/SydraciCommercial.apk');
        $info = json_decode((string) file_get_contents(public_path('telechargements/SydraciCommercial.json')), true);

        // Sans session : une application ancienne ou bloquée peut toujours se mettre à jour
        $this->getJson('/api/commercial/version')->assertOk()
            ->assertJson([
                'ok' => true,
                'version_code' => $info['version_code'],
                'version_name' => $info['version_name'],
                'taille' => filesize($apk),
                'sha256' => hash_file('sha256', $apk),
                'url' => route('app-sydraci'),
            ]);
    }

    public function test_reporting_orange_du_commercial_sur_une_periode(): void
    {
        $session = $this->ouvrirSession($this->badji);
        $auth = ['Authorization' => 'Bearer ' . $session];

        Carbon::setTestNow('2026-12-08 09:00:00');
        $this->demande($session, ['type' => 'achat', 'montant' => 2000000])->assertCreated();
        $this->demande($session, ['type' => 'retrait', 'montant' => 500000])->assertCreated();
        Carbon::setTestNow('2026-12-09 10:15:00');
        $this->demande($session, ['type' => 'achat', 'montant' => 1000000])->assertCreated();
        $this->demande($session, ['type' => 'versement', 'montant' => 300000])->assertCreated();
        $this->demande($session, ['type' => 'achat', 'montant' => 700000])->assertCreated();

        // Contrôle avec le relevé Orange (importé par l'administrateur) : conforme, écart, absente ; une rejetée
        $d = Demande::orderBy('id')->get();
        $d[0]->forceFill(['statut' => 'validee', 'controle_statut' => 'conforme', 'montant_operateur' => 2000000])->save();
        $d[1]->forceFill(['statut' => 'validee', 'controle_statut' => 'ecart', 'montant_operateur' => 50000])->save();
        $d[2]->forceFill(['controle_statut' => 'absente'])->save();
        $d[4]->forceFill(['statut' => 'rejetee', 'motif_rejet' => 'Doublon'])->save();
        // Demande d'un autre commercial : jamais visible
        $autre = $this->ouvrirSession($this->djibo);
        $this->demande($autre, ['pdv_numero' => '90966439'])->assertCreated();

        $r = $this->getJson('/api/commercial/reporting?du=2026-12-01&au=2026-12-09', $auth)->assertOk()->json();
        $this->assertSame(['nombre' => 2, 'montant' => 3000000, 'valide' => 2000000, 'en_attente' => 1, 'rejetees' => 1], $r['types']['achat']);
        $this->assertSame(500000, $r['types']['retrait']['montant']);
        $this->assertSame(300000, $r['types']['versement']['montant']);
        $this->assertSame(['conforme' => 1, 'ecart' => 1, 'absente' => 1, 'non_controle' => 0], $r['controle']);
        $this->assertSame(['ecart', 'absente'], array_column($r['anomalies'], 'controle_statut'));
        $this->assertSame(50000, $r['anomalies'][0]['montant_operateur']);
        $this->assertSame('Écart de montant', $r['anomalies'][0]['controle_libelle']);
        $this->assertSame(['2026-12-09', '2026-12-08'], array_column($r['jours'], 'date'));
        $this->assertSame(1, $r['jours'][0]['anomalies']);

        // Par défaut : du 1er du mois à aujourd'hui ; contrôles de dates
        $this->getJson('/api/commercial/reporting', $auth)->assertOk()->assertJson(['du' => '2026-12-01', 'au' => '2026-12-09']);
        $this->getJson('/api/commercial/reporting?du=2026-12-09&au=2026-12-01', $auth)->assertStatus(422);
        $this->getJson('/api/commercial/reporting?du=2026-10-01&au=2026-12-09', $auth)->assertStatus(422)->assertJson(['error' => 'Période trop longue : 31 jours au plus.']);
        $this->getJson('/api/commercial/reporting?du=2026-02-30', $auth)->assertStatus(422);
        $this->getJson('/api/commercial/reporting')->assertStatus(401);
    }
}
