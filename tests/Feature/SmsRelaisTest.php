<?php

namespace Tests\Feature;

use App\Models\RelaisTelephone;
use App\Models\SmsRecu;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SmsRelaisTest extends TestCase
{
    use RefreshDatabase;

    private const JETON_GLOBAL = 'jeton-global-de-test-0123456789';

    private TeteDePont $t1;
    private TeteDePont $t2;
    private RelaisTelephone $tel1;
    private RelaisTelephone $tel2;
    private string $jeton1;
    private string $jeton2;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-30 10:00:00');
        config(['services.sms_relais.token' => self::JETON_GLOBAL]);
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '70000001', 'sheet_name' => 'T1']);
        $this->t2 = TeteDePont::create(['code' => 'T2', 'nom' => 'Marché', 'numero' => '70000002', 'sheet_name' => 'T2']);
        [$this->tel1, $this->jeton1] = $this->telephone($this->t1, 'Tecno Awa', "OrangeMoney\n70000000");
        [$this->tel2, $this->jeton2] = $this->telephone($this->t2, 'Itel Marché');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: RelaisTelephone, 1: string} */
    private function telephone(TeteDePont $tdp, string $nom, ?string $expediteurs = null): array
    {
        $tel = new RelaisTelephone(['tete_de_pont_id' => $tdp->id, 'nom' => $nom, 'expediteurs' => $expediteurs]);
        $jeton = $tel->genererJeton();
        return [$tel, $jeton];
    }

    private function envoyer(array $donnees, ?string $jeton)
    {
        $headers = $jeton === null ? [] : ['Authorization' => 'Bearer ' . $jeton];
        return $this->postJson('/api/sms-relais', $donnees, $headers);
    }

    private function ping(string $jeton)
    {
        return $this->postJson('/api/sms-relais/ping', [], ['Authorization' => 'Bearer ' . $jeton]);
    }

    private function sms(array $extra = []): array
    {
        return array_merge([
            // Numéro présent dans l'annuaire (tête de pont T2) : seuls ces SMS sont affichés dans « SMS reçus »
            'expediteur' => '+22370000002',
            'message' => 'Depot de 25 000 FCFA recu du 76000001.',
            'recu_le' => '2026-11-30T09:55:12+00:00',
            'appareil' => 'Tecno TDP',
        ], $extra);
    }

    /** Fichier de configuration proposé au téléchargement dans la réponse (lien data: base64). */
    private function fichierConfig($reponse): array
    {
        $this->assertSame(1, preg_match('#href="data:application/json;base64,([A-Za-z0-9+/=]+)"#', $reponse->getContent(), $m));
        return json_decode(base64_decode($m[1]), true);
    }

    public function test_api_rattache_le_sms_au_telephone_et_a_sa_tete_de_pont_et_ignore_le_doublon(): void
    {
        $this->envoyer($this->sms(), $this->jeton1)->assertStatus(201)->assertJson(['ok' => true, 'doublon' => false]);
        $this->envoyer($this->sms(['recu_le' => '2026-11-30T09:55:12Z']), $this->jeton1)->assertStatus(200)->assertJson(['doublon' => true]);
        // Le même texte reçu par une autre tête de pont n'est pas un doublon
        $this->envoyer($this->sms(), $this->jeton2)->assertStatus(201);
        $this->envoyer($this->sms(), self::JETON_GLOBAL)->assertStatus(201);

        $sms = SmsRecu::where('tete_de_pont_id', $this->t1->id)->sole();
        $this->assertSame($this->tel1->id, $sms->relais_telephone_id);
        $this->assertSame('2026-11-30 09:55:12', $sms->recu_le->format('Y-m-d H:i:s'));
        $this->assertSame(1, SmsRecu::where('tete_de_pont_id', $this->t2->id)->count());
        $this->assertSame(1, SmsRecu::whereNull('tete_de_pont_id')->count());
    }

    public function test_api_refuse_un_jeton_invalide_absent_remplace_ou_d_une_tete_de_pont_inactive(): void
    {
        $this->envoyer($this->sms(), 'mauvais')->assertStatus(401);
        $this->envoyer($this->sms(), null)->assertStatus(401);

        $ancien = $this->jeton1;
        $this->tel1->genererJeton();
        $this->envoyer($this->sms(), $ancien)->assertStatus(401);

        $this->t2->update(['actif' => false]);
        $this->envoyer($this->sms(), $this->jeton2)->assertStatus(401);

        config(['services.sms_relais.token' => '']);
        $this->envoyer($this->sms(), '')->assertStatus(401);
        $this->assertSame(0, SmsRecu::count());
    }

    public function test_api_valide_les_champs(): void
    {
        $this->envoyer($this->sms(['recu_le' => 'hier']), $this->jeton1)->assertStatus(422)->assertJsonValidationErrors('recu_le', 'errors');
        $this->envoyer($this->sms(['expediteur' => str_repeat('x', 51)]), $this->jeton1)->assertStatus(422);
        $this->envoyer($this->sms(['message' => '']), $this->jeton1)->assertStatus(422);
    }

    public function test_ping_transmet_les_reglages_geres_par_la_caisse(): void
    {
        $this->ping($this->jeton1)->assertOk()->assertExactJson([
            // Expéditeurs ajoutés à la main + numéros des têtes de pont (pas encore de PDV ni de commercial)
            'ok' => true, 'appareil' => 'Tecno Awa', 'tete_de_pont' => 'Principale', 'expediteurs' => ['OrangeMoney', '70000000', '70000001', '70000002'],
        ]);
        $this->ping(self::JETON_GLOBAL)->assertOk()->assertExactJson(['ok' => true]);
        $this->ping('faux')->assertStatus(401);
    }

    public function test_page_lecture_seule_du_jour_avec_recherche_et_cloisonnee_par_tete_de_pont(): void
    {
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);

        $this->envoyer($this->sms(), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'Retour de 7.500 FCFA vers 76000002', 'recu_le' => '2026-11-30T08:00:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'SMS de la veille', 'recu_le' => '2026-11-29T18:00:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'SMS de l autre tete de pont']), $this->jeton2);
        $this->envoyer($this->sms(['message' => 'SMS du jeton global']), self::JETON_GLOBAL);

        $page = $this->actingAs($agent)->get('/sms-recus')->assertOk()
            ->assertSee('SMS reçus')
            ->assertSee('Depot de 25 000 FCFA')
            ->assertSee('Retour de 7.500 FCFA')
            ->assertDontSee('SMS de la veille')
            ->assertDontSee('SMS de l autre tete de pont')
            ->assertDontSee('SMS du jeton global')
            ->assertSee('Dernier SMS reçu il y a 4 minutes')
            ->assertDontSee('<form method="post" action="' . url('/sms'), false);
        // Le plus récent en premier, et seul le SMS de moins de 10 min est surligné
        $html = $page->getContent();
        $this->assertLessThan(strpos($html, 'Retour de 7.500'), strpos($html, 'Depot de 25 000'));
        $this->assertSame(1, substr_count($html, 'sms-item recent'));

        // Recherche d'un montant avec ou sans séparateur, et d'un numéro
        $this->get('/sms-recus?q=7500')->assertSee('Retour de 7.500')->assertDontSee('Depot de 25 000');
        $this->get('/sms-recus?q=25000')->assertSee('Depot de 25 000')->assertDontSee('Retour de 7.500');
        $this->get('/sms-recus?q=76000002')->assertSee('Retour de 7.500')->assertDontSee('Depot de 25 000');
        $this->get('/sms-recus?date=2026-11-29')->assertSee('SMS de la veille')->assertDontSee('Depot de 25 000');

        // L'admin voit la tête de pont choisie dans la barre du haut, plus les SMS du jeton global
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->actingAs($admin)->withSession(['ctx_tdp_id' => $this->t2->id])->get('/sms-recus')
            ->assertSee('SMS de l autre tete de pont')->assertSee('SMS du jeton global')->assertSee('Jeton global')
            ->assertDontSee('Depot de 25 000');
    }

    public function test_alerte_basee_sur_le_dernier_contact_de_chaque_telephone_et_page_protegee(): void
    {
        $this->get('/sms-recus')->assertRedirect(route('login'));
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);

        // Jamais connecté : alerte
        $this->actingAs($tdp)->get('/sms-recus')->assertSee('badge-danger', false)->assertSee("« Tecno Awa » n'a encore jamais contacté");

        // Dernier SMS à 07:30 mais signal de vie récent (nuit / période calme) : pas d'alerte
        Carbon::setTestNow('2026-11-30 07:30:00');
        $this->envoyer($this->sms(['recu_le' => '2026-11-30T07:30:00Z']), $this->jeton1)->assertStatus(201);
        Carbon::setTestNow('2026-11-30 09:50:00');
        $this->ping($this->jeton1)->assertOk();
        $this->assertSame('2026-11-30 09:50:00', $this->tel1->fresh()->dernier_contact_le->format('Y-m-d H:i:s'));
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->actingAs($tdp)->get('/sms-recus')->assertOk()
            ->assertSee('Dernier SMS reçu il y a 2 heures')->assertSee('Tecno Awa : en ligne')
            ->assertDontSee('badge-danger', false)->assertDontSee('ne contacte plus');

        // Un second téléphone jamais connecté déclenche l'alerte pour lui seul
        $this->telephone($this->t1, 'Samsung secours');
        $this->actingAs($tdp)->get('/sms-recus')->assertSee("« Samsung secours » n'a encore jamais contacté")->assertDontSee('« Tecno Awa » ne contacte plus');

        // Plus aucun contact depuis plus de 2 h : alerte
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->actingAs($tdp)->get('/sms-recus')->assertSee('« Tecno Awa » ne contacte plus la caisse depuis plus de 2 h')->assertSee('Tecno Awa : injoignable');
    }

    public function test_api_nettoie_les_caracteres_de_controle_et_distingue_les_sms_identiques_par_leur_identifiant(): void
    {
        $this->envoyer($this->sms(['message' => "Depot\u{0000} de 1 000\u{0007} FCFA\nRef 42", 'expediteur' => "Orange\u{0000}"]), $this->jeton1)->assertStatus(201);
        $sms = SmsRecu::firstOrFail();
        $this->assertSame("Depot de 1 000 FCFA\nRef 42", $sms->message);
        $this->assertSame('Orange', $sms->expediteur);

        // Même SMS signalé deux fois par le téléphone (deux identifiants différents) : un seul enregistré
        $this->envoyer($this->sms(['id' => 'uuid-a']), $this->jeton1)->assertStatus(201);
        $this->envoyer($this->sms(['id' => 'uuid-b']), $this->jeton1)->assertStatus(200)->assertJson(['doublon' => true]);
        // Renvoi du même SMS (même identifiant) : doublon
        $this->envoyer($this->sms(['id' => 'uuid-a']), $this->jeton1)->assertStatus(200);
        // Même texte une seconde plus tard : un autre SMS
        $this->envoyer($this->sms(['id' => 'uuid-c', 'recu_le' => '2026-11-30T09:55:13+00:00']), $this->jeton1)->assertStatus(201);
        $this->assertSame(3, SmsRecu::count());
    }

    public function test_page_date_invalide_et_recherche_insensible_a_la_casse_et_aux_jokers(): void
    {
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $this->envoyer($this->sms(['expediteur' => 'OrangeMoney', 'message' => 'Depot ORANGE recu']), $this->jeton1);
        $this->envoyer($this->sms(['expediteur' => 'Autre', 'message' => 'Taux 100% garanti', 'recu_le' => '2026-11-30T09:00:00Z']), $this->jeton1);

        $this->actingAs($agent);
        // Expéditeurs hors annuaire : masqués par défaut, affichés avec « tous »
        $this->get('/sms-recus')->assertOk()->assertDontSee('Depot ORANGE recu')->assertSee("2 SMS d'autres expéditeurs masqué(s)", false);
        foreach (['2026-02-30', '2026-13-45', 'n-importe-quoi'] as $date) {
            $this->get('/sms-recus?tous=1&date=' . $date)->assertOk()->assertSee('Depot ORANGE recu');
        }
        $this->get('/sms-recus?tous=1&q=orange')->assertSee('Depot ORANGE recu')->assertDontSee('Taux 100')->assertSee('name="tous" value="1"', false);
        $this->get('/sms-recus?tous=1&q=ORANGEMONEY')->assertSee('Depot ORANGE recu');
        $this->get('/sms-recus?tous=1&q=%25')->assertSee('Taux 100% garanti')->assertDontSee('Depot ORANGE recu');
        $this->get('/sms-recus?tous=1&q=_')->assertSee('Aucun SMS ne correspond');
    }

    public function test_limite_de_debit_comptee_par_jeton(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->ping($this->jeton1)->assertOk();
        }
        $this->ping($this->jeton1)->assertStatus(429);
        // Un autre téléphone (même IP) n'est pas freiné
        $this->ping($this->jeton2)->assertOk();
    }

    public function test_purge_de_formation_supprime_les_sms_mais_garde_les_telephones(): void
    {
        $dir = sys_get_temp_dir() . '/caisse_test_sms_' . uniqid();
        config(['caisse.sauvegarde.dossier' => $dir]);
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->envoyer($this->sms(), $this->jeton1);
        $this->envoyer($this->sms(['expediteur' => 'TEST-RELAIS']), self::JETON_GLOBAL);

        $this->actingAs($admin)->get(route('admin.formation'))->assertSee('relayés par les téléphones');
        $this->actingAs($admin)->post(route('admin.formation.purge'), ['confirmation' => 'SUPPRIMER', 'password' => 'password123'])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, SmsRecu::count());
        $this->assertSame(2, RelaisTelephone::count());
        $this->envoyer($this->sms(), $this->jeton1)->assertStatus(201);
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
    }

    public function test_ajouter_un_telephone_telecharge_un_fichier_de_configuration_utilisable(): void
    {
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);

        $this->actingAs($tdp)->get(route('admin.relais'))->assertOk()
            ->assertSee('Comment installer un téléphone relais')->assertSee('Tecno Awa')->assertDontSee('Itel Marché');

        $reponse = $this->actingAs($tdp)->post(route('admin.relais.store'), ['nom' => 'Nokia caisse', 'expediteurs' => "OrangeMoney\n\n OrangeMoney ;Wave"])
            ->assertOk()->assertSee('Téléphone ajouté')->assertSessionMissing('nouveau');
        $config = $this->fichierConfig($reponse);
        $this->assertSame('relais-sms-config', $config['type']);
        $this->assertSame(url('/api/sms-relais'), $config['url']);
        $this->assertSame('Nokia caisse', $config['appareil']);
        $this->assertSame('Principale', $config['tete_de_pont']);
        // Expéditeurs saisis (dédoublonnés) + numéros connus de la caisse (ici les têtes de pont)
        $this->assertSame(['OrangeMoney', 'Wave', '70000001', '70000002'], $config['expediteurs']);
        $this->assertSame(64, strlen($config['jeton']));
        // Le jeton n'est stocké nulle part en clair
        $this->assertStringNotContainsString($config['jeton'], json_encode(session()->all()));
        $this->assertDatabaseMissing('relais_telephones', ['jeton_hash' => $config['jeton']]);

        // Le fichier fonctionne : SMS rattaché au nouveau téléphone
        $this->envoyer($this->sms(), $config['jeton'])->assertStatus(201);
        $nokia = RelaisTelephone::where('nom', 'Nokia caisse')->sole();
        $this->assertSame($nokia->id, SmsRecu::sole()->relais_telephone_id);

        // Le fichier n'est plus proposé ensuite
        $this->get(route('admin.relais'))->assertDontSee('data:application/json', false);
    }

    public function test_modifier_regenerer_et_retirer_un_telephone(): void
    {
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->actingAs($tdp);

        // Modification des expéditeurs : transmise au téléphone au prochain signal de vie
        $this->put(route('admin.relais.update', $this->tel1), ['nom' => 'Tecno Awa', 'expediteurs' => 'Wave'])->assertRedirect(route('admin.relais'));
        $this->ping($this->jeton1)->assertJson(['expediteurs' => ['Wave']]);

        // Nouveau fichier : l'ancien jeton cesse de fonctionner, le nouveau marche
        $config = $this->fichierConfig($this->post(route('admin.relais.fichier', $this->tel1))->assertOk()->assertSee("L'ancien fichier ne fonctionne plus", false));
        $this->ping($this->jeton1)->assertStatus(401);
        $this->ping($config['jeton'])->assertOk();

        // Retrait : plus aucun envoi possible, les SMS déjà reçus sont conservés
        $this->envoyer($this->sms(), $config['jeton'])->assertStatus(201);
        $this->delete(route('admin.relais.destroy', $this->tel1))->assertRedirect(route('admin.relais'));
        $this->envoyer($this->sms(['message' => 'apres retrait']), $config['jeton'])->assertStatus(401);
        $this->assertSame(1, SmsRecu::count());
        $this->assertNull(SmsRecu::sole()->relais_telephone_id);
        $this->assertSame(['relais.modif', 'relais.fichier', 'relais.retrait'], \App\Models\AuditLog::pluck('action')->all());
    }

    public function test_alerte_nouveaux_sms_sur_toutes_les_pages(): void
    {
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $consult = User::factory()->create(['username' => 'consult', 'role' => 'consulter']);

        // Script d'alerte présent sur les pages des rôles qui ont accès aux SMS (page rangée dans Paramètres › Suivi), pas pour la consultation
        $this->actingAs($agent)->get(route('saisie'))->assertOk()->assertSee('js/sms-alerte.js', false)->assertDontSee('data-tab="sms"', false);
        $this->actingAs($consult)->get(route('bilan'))->assertOk()->assertDontSee('js/sms-alerte.js', false);
        $this->actingAs($consult)->getJson(route('sms.nouveaux'))->assertForbidden();

        // Sans point de départ : seulement le dernier identifiant
        $this->actingAs($agent)->getJson(route('sms.nouveaux'))->assertOk()->assertExactJson(['dernier_id' => 0, 'sms' => []]);

        $this->envoyer($this->sms(['message' => "Depot de 5 000 FCFA\n<b>Ref</b> 1"]), $this->jeton1);
        $id1 = SmsRecu::max('id');
        $this->envoyer($this->sms(['message' => 'Autre TDP', 'recu_le' => '2026-11-30T09:58:00Z']), $this->jeton2);
        $this->envoyer($this->sms(['message' => 'Retour de 2 000 FCFA', 'recu_le' => '2026-11-30T09:59:30Z']), $this->jeton1);
        $id3 = SmsRecu::max('id');

        // Après un identifiant : les SMS plus récents de SA tête de pont, du plus récent au plus ancien
        $this->actingAs($agent)->getJson(route('sms.nouveaux', ['apres' => 0]))->assertOk()
            ->assertJsonPath('dernier_id', $id3)
            ->assertJsonCount(2, 'sms')
            ->assertJsonPath('sms.0.extrait', 'Retour de 2 000 FCFA')
            ->assertJsonPath('sms.0.heure', '09:59')
            ->assertJsonPath('sms.1.extrait', 'Depot de 5 000 FCFA <b>Ref</b> 1'); // texte brut (affiché en textContent)
        $this->actingAs($agent)->getJson(route('sms.nouveaux', ['apres' => $id1]))->assertJsonCount(1, 'sms');
        $this->actingAs($agent)->getJson(route('sms.nouveaux', ['apres' => $id3]))->assertJsonCount(0, 'sms');

        // Page SMS : chaque SMS porte son identifiant (mise en rouge des nouveaux)
        $this->actingAs($agent)->get('/sms-recus')->assertSee('data-id="' . $id3 . '"', false)->assertSee('data-sur-page-sms="1"', false);
    }

    public function test_rattrapage_des_dernieres_heures_sans_doublon(): void
    {
        // SMS relayé normalement à sa réception (identifiant aléatoire du téléphone)
        $this->envoyer($this->sms(['id' => 'uuid-recu']), $this->jeton1)->assertStatus(201);

        // Le même SMS relu dans la boîte de réception (heure du téléphone décalée de quelques secondes) : déjà reçu
        $this->envoyer($this->sms(['id' => 'inbox-41', 'rattrapage' => true, 'recu_le' => '2026-11-30T09:55:40Z']), $this->jeton1)
            ->assertStatus(200)->assertJson(['doublon' => true]);
        // Un SMS manqué (jamais relayé) est enregistré
        $this->envoyer($this->sms(['id' => 'inbox-42', 'rattrapage' => true, 'message' => 'Depot manque', 'recu_le' => '2026-11-30T07:10:00Z']), $this->jeton1)
            ->assertStatus(201);
        // Rattrapage relancé une seconde fois : rien de nouveau
        $this->envoyer($this->sms(['id' => 'inbox-42', 'rattrapage' => true, 'message' => 'Depot manque', 'recu_le' => '2026-11-30T07:10:00Z']), $this->jeton1)
            ->assertStatus(200);
        // Le même texte reçu par une autre tête de pont n'est pas un doublon
        $this->envoyer($this->sms(['id' => 'inbox-7', 'rattrapage' => true]), $this->jeton2)->assertStatus(201);

        $this->assertSame(2, SmsRecu::where('tete_de_pont_id', $this->t1->id)->count());
        $this->assertSame(1, SmsRecu::where('tete_de_pont_id', $this->t2->id)->count());
    }

    public function test_expediteurs_ignores_signales_puis_autorises_en_un_clic(): void
    {
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);

        // Le téléphone signale les expéditeurs écartés ; un numéro de particulier n'est jamais conservé
        $this->postJson('/api/sms-relais/ping', ['expediteurs_ignores' => [
            ['expediteur' => 'Orange Money', 'nombre' => 5, 'dernier' => '2026-11-30T09:40:00Z'],
            ['expediteur' => '1515', 'nombre' => 2, 'dernier' => '2026-11-30T09:00:00Z'],
            ['expediteur' => '+22376543210', 'nombre' => 9, 'dernier' => '2026-11-30T09:50:00Z'],
            ['expediteur' => 'OrangeMoney', 'nombre' => 1, 'dernier' => '2026-11-30T08:00:00Z'], // déjà autorisé (même nom)
            'n importe quoi',
        ]], ['Authorization' => 'Bearer ' . $this->jeton1])->assertOk();
        $this->tel1->refresh();
        $this->assertSame(['Orange Money', '1515', 'OrangeMoney'], array_column($this->tel1->expediteurs_ignores, 'expediteur'));
        // « OrangeMoney » est déjà autorisé ⇒ seul « 1515 » reste en attente (« Orange Money » = même nom que « OrangeMoney »)
        $this->assertSame(['1515'], array_column($this->tel1->ignoresEnAttente(), 'expediteur'));

        $this->actingAs($agent)->get('/sms-recus')->assertSee('« 1515 »', false)->assertSee('Prévenez la tête de pont');
        $this->actingAs($tdp)->get('/sms-recus')->assertSee('Autoriser cet expéditeur');
        $this->actingAs($tdp)->get(route('admin.relais'))->assertSee('Des SMS sont ignorés par le filtre')->assertSee('« 1515 »', false);

        // Autoriser : ajouté à la liste, transmis au téléphone au signal de vie suivant
        $this->actingAs($tdp)->post(route('admin.relais.autoriser', $this->tel1), ['expediteur' => '1515'])->assertRedirect(route('admin.relais'));
        $this->ping($this->jeton1)->assertJson(['expediteurs' => ['OrangeMoney', '70000000', '1515']]);
        $this->assertSame([], $this->tel1->fresh()->ignoresEnAttente());
        $this->actingAs($tdp)->get(route('admin.relais'))->assertDontSee('Des SMS sont ignorés par le filtre');

        // Téléphone « tous les SMS » : « Autoriser » ne crée pas de filtre
        $this->tel1->update(['expediteurs' => null, 'tous_les_sms' => true]);
        $this->actingAs($tdp)->post(route('admin.relais.autoriser', $this->tel1), ['expediteur' => 'Wave']);
        $this->assertNull($this->tel1->fresh()->expediteurs);
        $this->ping($this->jeton1)->assertJson(['expediteurs' => []]);

        // Une tête de pont ne peut pas autoriser sur le téléphone d'une autre
        $this->actingAs($tdp)->post(route('admin.relais.autoriser', $this->tel2), ['expediteur' => 'X'])->assertNotFound();
    }

    public function test_par_defaut_numeros_pdv_commerciaux_et_tetes_de_pont_acceptes(): void
    {
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        \App\Models\Pdv::create(['numero' => '76000001', 'telephone' => '+223 66 11 22 33', 'actif' => true]);
        \App\Models\Commercial::create(['nom' => 'Awa', 'numero' => '71000001', 'telephone' => '']);

        $this->actingAs($tdp)->get(route('admin.relais'))->assertSee('PDV, commerciaux et têtes de pont')->assertSee('(5 numéros');

        // Téléphone ajouté sans autre expéditeur : il accepte les numéros connus de la caisse
        $config = $this->fichierConfig($this->actingAs($tdp)->post(route('admin.relais.store'), ['nom' => 'Nouveau', 'expediteurs' => 'OrangeMoney']));
        $attendus = ['OrangeMoney', '66112233', '70000001', '70000002', '71000001', '76000001'];
        $this->assertSame($attendus, $config['expediteurs']);
        $this->ping($config['jeton'])->assertJson(['expediteurs' => $attendus]);

        // Un PDV ajouté ensuite est accepté au signal de vie suivant
        \App\Models\Pdv::create(['numero' => '79999999', 'actif' => true]);
        $this->assertContains('79999999', $this->ping($config['jeton'])->json('expediteurs'));

        // Côté caisse, même règle que le téléphone : numéro connu (avec ou sans indicatif), nom ajouté, sinon refusé
        $nouveau = RelaisTelephone::where('nom', 'Nouveau')->sole();
        $this->assertTrue($nouveau->expediteurAutorise('+22376000001'));
        $this->assertTrue($nouveau->expediteurAutorise('Orange Money'));
        $this->assertFalse($nouveau->expediteurAutorise('+22355555555'));
        $this->assertFalse($nouveau->expediteurAutorise('Promo'));

        // « Transmettre tous les SMS » : liste vide envoyée au téléphone (= aucun filtre)
        $this->actingAs($tdp)->put(route('admin.relais.update', $nouveau), ['nom' => 'Nouveau', 'expediteurs' => '', 'tous_les_sms' => '1']);
        $this->ping($config['jeton'])->assertJson(['expediteurs' => []]);
        $this->actingAs($tdp)->get(route('admin.relais'))->assertSee('Tous les SMS');
    }

    public function test_bouton_saisir_ouvre_la_saisie_avec_le_numero_de_l_expediteur(): void
    {
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        \App\Models\Pdv::create(['numero' => '76000001', 'actif' => true]);
        $this->envoyer($this->sms(['expediteur' => '+22376000001', 'message' => 'Envoi de 15 000 F']), $this->jeton1);
        $this->envoyer($this->sms(['expediteur' => 'OrangeMoney', 'message' => 'Depot recu', 'recu_le' => '2026-11-30T09:50:00Z']), $this->jeton1);

        // Page SMS : un bouton par SMS ; numéro de l'expéditeur sur 8 chiffres, vide pour un expéditeur nommé
        $html = $this->actingAs($agent)->get('/sms-recus?tous=1')->assertOk()->assertSee("Saisir l'opération", false)->getContent();
        $this->assertStringContainsString('data-pdv="76000001"', $html);
        $this->assertStringContainsString('data-pdv=""', $html);
        $this->assertStringContainsString('id="saisieModal"', $html);

        // Fenêtre : page Saisie sans en-tête, numéro prérempli, retour dans la fenêtre après enregistrement
        $saisie = $this->actingAs($agent)->get('/saisie?embed=1&pdv=76000001')->assertOk()
            ->assertSee('class="mode-integre"', false)
            ->assertSee('name="embed" value="1"', false)
            ->assertDontSee('js/sms-alerte.js', false)
            ->getContent();
        $this->assertMatchesRegularExpression('#id="pdvInput"[^>]*value="76 ?00 ?00 ?01"#', $saisie);
        $this->actingAs($agent)->get('/saisie')->assertDontSee('class="mode-integre"', false)->assertDontSee('name="embed"', false);

        $this->actingAs($tdp)->post(route('sessions.open'), ['solde_ouv_especes' => '0', 'solde_ouv_uv' => '500000']);
        $this->actingAs($agent)->post(route('operations.store'), [
            'tile' => 'achat_uv:especes', 'montant' => '50000', 'montant_confirme' => '50000',
            'pdv_numero' => '76000001', 'pdv_nouveau_confirme' => '76000001', 'embed' => '1',
        ])->assertRedirect(route('saisie', ['embed' => 1]));
        // La page parente (SMS reçus) est prévenue pour fermer la fenêtre
        $this->actingAs($agent)->get(route('saisie', ['embed' => 1]))->assertSee('caisse-saisie-ok', false);
        $this->assertSame(1, \App\Models\Operation::where('pdv_numero', '76000001')->count());
    }

    public function test_panneau_sms_du_jour_sur_la_page_saisie(): void
    {
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        \App\Models\Commercial::create(['nom' => 'Boulaye Coulibaly', 'numero' => '78976000', 'actif' => true]);
        $this->envoyer($this->sms(['expediteur' => '+22378976000', 'message' => 'Retour 280.000f 90967657', 'recu_le' => '2026-11-30T09:58:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'SMS de la veille', 'recu_le' => '2026-11-29T18:00:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'Autre tete de pont']), $this->jeton2);

        // Données du panneau : SMS du jour de SA tête de pont, texte complet, plus récent d'abord
        $this->actingAs($agent)->getJson(route('sms.jour'))->assertOk()
            ->assertJsonCount(1, 'sms')
            ->assertJsonPath('sms.0.message', 'Retour 280.000f 90967657')
            ->assertJsonPath('sms.0.heure', '09:58')
            ->assertJsonPath('sms.0.expediteur', '+22378976000')
            ->assertJsonPath('sms.0.recent', true);

        // Panneau affiché à côté du formulaire (pas en modification ni dans la fenêtre de la page SMS)
        $this->actingAs($agent)->get(route('saisie'))->assertOk()
            ->assertSee('id="smsPanneau"', false)->assertSee('js/sms-panneau.js', false)->assertSee('js/sms-analyse.js', false);
        $this->actingAs($agent)->get(route('saisie', ['embed' => 1]))->assertDontSee('id="smsPanneau"', false);

        // Proposition ouverte depuis la page SMS : saisie préremplie (type, PDV, montant, heure, référence)
        $html = $this->actingAs($agent)->get('/saisie?embed=1&type_op=retour_uv&reglement=especes&pdv=90967657&montant=280000&heure=09:58&ref=MP1')->getContent();
        $this->assertMatchesRegularExpression('#name="tile" id="tileInput" value="retour_uv:especes"#', $html);
        $this->assertMatchesRegularExpression('#id="pdvInput"[^>]*value="90 ?96 ?76 ?57"#', $html);
        $this->assertMatchesRegularExpression('#id="montantInput"[^>]*value="280 000"#', $html);
        $this->assertMatchesRegularExpression('#id="heureInput"[^>]*value="09:58"#', $html);
        $this->assertMatchesRegularExpression('#id="refInput"[^>]*value="MP1"#', $html);
        // Page SMS : données utilisées pour lire les opérations dans chaque SMS
        $this->actingAs($agent)->get('/sms-recus')->assertSee('data-expediteur="+22378976000"', false)->assertSee('js/sms-analyse.js', false);
    }

    public function test_droits_sur_les_telephones(): void
    {
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);

        // L'agent n'a pas accès aux réglages
        $this->actingAs($agent)->get(route('admin.relais'))->assertForbidden();
        $this->actingAs($agent)->post(route('admin.relais.store'), ['nom' => 'X'])->assertForbidden();

        // Une tête de pont ne touche pas aux téléphones d'une autre
        $this->actingAs($tdp)->delete(route('admin.relais.destroy', $this->tel2))->assertNotFound();
        $this->actingAs($tdp)->post(route('admin.relais.fichier', $this->tel2))->assertNotFound();
        $this->ping($this->jeton2)->assertOk();

        // L'admin gère la tête de pont choisie dans la barre du haut
        $this->actingAs($admin)->withSession(['ctx_tdp_id' => $this->t2->id])->get(route('admin.relais'))->assertSee('Itel Marché')->assertDontSee('Tecno Awa');
        $this->actingAs($admin)->withSession(['ctx_tdp_id' => $this->t2->id])->delete(route('admin.relais.destroy', $this->tel2))->assertRedirect();
        $this->ping($this->jeton2)->assertStatus(401);
    }

    public function test_seuls_les_sms_des_numeros_de_l_annuaire_sont_affiches(): void
    {
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        \App\Models\Pdv::create(['numero' => '75023009', 'actif' => true]);
        $this->envoyer($this->sms(['expediteur' => '+22375023009', 'message' => 'Retour 50.000 PDV connu', 'recu_le' => '2026-11-30T09:58:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['expediteur' => '+22399999999', 'message' => 'Numero inconnu', 'recu_le' => '2026-11-30T09:57:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['expediteur' => 'Promo', 'message' => 'Publicite', 'recu_le' => '2026-11-30T09:56:00Z']), $this->jeton1);

        $this->actingAs($agent)->get('/sms-recus')->assertOk()
            ->assertSee('Retour 50.000 PDV connu')->assertDontSee('Numero inconnu')->assertDontSee('Publicite')
            ->assertSee("2 SMS d'autres expéditeurs masqué(s)", false);
        $this->actingAs($agent)->get('/sms-recus?tous=1')->assertSee('Numero inconnu')->assertSee('Publicite');

        // Panneau « SMS du jour » et alerte « Nouveau SMS » : mêmes règles
        $this->actingAs($agent)->getJson(route('sms.jour'))->assertJsonCount(1, 'sms')->assertJsonPath('sms.0.message', 'Retour 50.000 PDV connu');
        $this->actingAs($agent)->getJson(route('sms.nouveaux', ['apres' => 0]))->assertJsonCount(1, 'sms');

        // Un numéro ajouté à l'annuaire fait apparaître ses SMS
        \App\Models\Pdv::create(['numero' => '99999999', 'actif' => true]);
        $this->actingAs($agent)->get('/sms-recus')->assertSee('Numero inconnu');
    }

    public function test_export_excel_des_sms(): void
    {
        $agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        \App\Models\Pdv::create(['numero' => '75023009', 'responsable' => 'Awa Traoré', 'actif' => true]);
        $this->envoyer($this->sms(['expediteur' => '+22375023009', 'message' => 'Retour 50.000 PDV connu & <ok>', 'recu_le' => '2026-11-30T09:58:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['expediteur' => '+22399999999', 'message' => 'Numero inconnu', 'recu_le' => '2026-11-30T09:57:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'SMS de la veille', 'recu_le' => '2026-11-29T09:00:00Z']), $this->jeton1);
        $this->envoyer($this->sms(['message' => 'Autre tete de pont']), $this->jeton2);

        $this->actingAs($agent)->get('/sms-recus')->assertSee(route('sms.export'), false);

        $lire = function (string $url) use ($agent) {
            $rep = $this->actingAs($agent)->get($url)->assertOk();
            $this->assertStringContainsString('.xlsx', $rep->headers->get('content-disposition'));
            $zip = new \ZipArchive();
            $zip->open($rep->baseResponse->getFile()->getPathname());
            $feuille = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertNotFalse(simplexml_load_string($feuille), 'XML de la feuille valide');
            return $feuille;
        };

        // Journée du 30 : SMS de l'annuaire seulement, avec le contact ; ni la veille, ni l'autre tête de pont
        $f = $lire('/sms-recus/export?du=2026-11-30&au=2026-11-30');
        $this->assertStringContainsString('Retour 50.000 PDV connu &amp; &lt;ok&gt;', $f);
        $this->assertStringContainsString('Awa Traoré', $f);
        $this->assertStringContainsString('+22375023009', $f);
        $this->assertStringNotContainsString('Numero inconnu', $f);
        $this->assertStringNotContainsString('SMS de la veille', $f);
        $this->assertStringNotContainsString('Autre tete de pont', $f);

        // Période de deux jours, numéros hors annuaire inclus, recherche appliquée
        $f = $lire('/sms-recus/export?du=2026-11-29&au=2026-11-30&tous=1');
        $this->assertStringContainsString('Numero inconnu', $f);
        $this->assertStringContainsString('SMS de la veille', $f);
        $f = $lire('/sms-recus/export?du=2026-11-29&au=2026-11-30&tous=1&q=inconnu');
        $this->assertStringContainsString('Numero inconnu', $f);
        $this->assertStringNotContainsString('SMS de la veille', $f);
    }

    public function test_import_annuaire_une_colonne_par_commercial(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $existant = \App\Models\Commercial::create(['nom' => 'Abdou Tolo', 'numero' => '75023009', 'actif' => true]);
        \App\Models\Pdv::create(['numero' => '77490108', 'actif' => false]);

        $colonnes = ['columns' => [
            ['header' => 'Abdou      TOLO   75023009', 'pdvs' => ['77490108', '70153342', '78959837']],
            ['header' => 'Abdoulaye                  DIA   70707027', 'pdvs' => ['94326196', '91994680', '70153342']],
            ['header' => 'KEBE MARCHE', 'pdvs' => ['94727876']],
        ]];
        // Import unique : Portefeuilles › Mise à jour portefeuille (aperçu, puis application)
        $this->actingAs($tdp)->postJson(route('admin.portefeuilles.preview'), $colonnes)->assertForbidden();
        $apercu = $this->actingAs($admin)->postJson(route('admin.portefeuilles.preview'), $colonnes)->assertOk()
            ->assertJsonPath('columns.0.match.id', $existant->id)   // reconnu par son numéro
            ->assertJsonPath('columns.1.match', null)
            ->assertJsonPath('conflictCount', 1);
        $this->assertSame(0, \App\Models\Pdv::whereKey('94326196')->count()); // l'aperçu ne modifie rien
        $mappings = ['mappings' => [$existant->id, 'new', 'new']];
        $this->actingAs($admin)->postJson(route('admin.portefeuilles.apply'), $colonnes + $mappings)->assertOk()
            ->assertJsonPath('summary.pdv_crees', 5)
            ->assertJsonPath('summary.commerciaux_crees', 2)
            ->assertJsonPath('summary.conflits_ignores', 1)
            ->assertJsonPath('summary.pdv_reactives', 1);

        // Commercial reconnu par son numéro ; les autres créés avec nom et numéro de l'en-tête
        $this->assertSame($existant->id, \App\Models\Pdv::find('78959837')->commercial_id);
        $this->assertTrue(\App\Models\Pdv::find('77490108')->actif);
        $dia = \App\Models\Commercial::where('numero', '70707027')->firstOrFail();
        $this->assertSame('Abdoulaye                  DIA', $dia->nom);
        $this->assertSame($dia->id, \App\Models\Pdv::find('94326196')->commercial_id);
        $this->assertSame('KEBE MARCHE', \App\Models\Pdv::find('94727876')->commercial->nom);
        // PDV sous deux commerciaux : dans l'annuaire, sans rattachement
        $this->assertNull(\App\Models\Pdv::find('70153342')->commercial_id);

        // Ré-import : tous les commerciaux sont reconnus
        $this->actingAs($admin)->postJson(route('admin.portefeuilles.preview'), $colonnes)
            ->assertJsonPath('columns.1.match.id', $dia->id)->assertJsonPath('columns.2.match.reason', 'Nom identique');
        // L'annuaire renvoie ce format vers Portefeuilles
        $this->actingAs($admin)->get(route('admin.pdvs'))->assertOk()->assertSee('Portefeuilles › Mise à jour portefeuille', false)
            ->assertDontSee('pdvs/import/colonnes', false);
    }

    public function test_migration_supprime_les_doublons_existants(): void
    {
        // Doublons enregistrés avec l'ancienne règle (identifiant du téléphone dans l'empreinte)
        $ligne = fn (string $id, ?int $tdp, string $message, string $recuLe) => [
            'tete_de_pont_id' => $tdp, 'expediteur' => '+22376000001', 'message' => $message, 'recu_le' => $recuLe,
            'empreinte' => hash('sha256', ($tdp ? $tdp . '|' : '') . '+22376000001|' . $message . '|' . $recuLe . '|' . $id),
            'created_at' => now(), 'updated_at' => now(),
        ];
        \Illuminate\Support\Facades\DB::table('sms_recus')->insert([
            $ligne('a', $this->t1->id, 'Retour 50.000', '2026-11-30 09:00:00'),
            $ligne('b', $this->t1->id, 'Retour 50.000', '2026-11-30 09:00:00'), // doublon
            $ligne('c', $this->t1->id, 'Retour 50.000', '2026-11-30 09:00:00'), // doublon
            $ligne('d', $this->t1->id, 'Retour 50.000', '2026-11-30 09:05:00'), // autre SMS (heure)
            $ligne('e', $this->t2->id, 'Retour 50.000', '2026-11-30 09:00:00'), // autre tête de pont
        ]);
        $premier = SmsRecu::orderBy('id')->first()->id;

        (require database_path('migrations/2026_12_01_000600_dedoublonner_sms_recus.php'))->up();

        $this->assertSame(3, SmsRecu::count());
        $this->assertTrue(SmsRecu::whereKey($premier)->exists()); // le premier enregistré est gardé
        // Empreintes recalculées : un nouvel envoi du même SMS est reconnu comme doublon
        $this->envoyer($this->sms(['expediteur' => '+22376000001', 'message' => 'Retour 50.000', 'recu_le' => '2026-11-30T09:00:00+00:00', 'id' => 'z']), $this->jeton1)
            ->assertStatus(200)->assertJson(['doublon' => true]);
        $this->assertSame(3, SmsRecu::count());
    }
}
