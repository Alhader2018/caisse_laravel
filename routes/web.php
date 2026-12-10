<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\AgentsSaisieController;
use App\Http\Controllers\Admin\AppCommerciauxController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\FormationController;
use App\Http\Controllers\Admin\PdvController;
use App\Http\Controllers\Admin\PortefeuilleController;
use App\Http\Controllers\Admin\RelaisController;
use App\Http\Controllers\Admin\SauvegardeController;
use App\Http\Controllers\Admin\SmsOrangeController;
use App\Http\Controllers\Admin\ControleOperateurController;
use App\Http\Controllers\Admin\SocieteController;
use App\Http\Controllers\Admin\TdpController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BilanController;
use App\Http\Controllers\ContextController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemandeController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\PdvAccountController;
use App\Http\Controllers\RapprochementController;
use App\Http\Controllers\ReclamationController;
use App\Http\Controllers\SaisieController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SmsRecuController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\ValidationController;
use App\Support\Caisse;
use Illuminate\Support\Facades\Route;

// Renouvelle le jeton de sécurité des formulaires d'une page restée ouverte longtemps (évite l'erreur 419).
Route::get('/jeton', fn () => response()->json(['token' => csrf_token()])
    ->header('Cache-Control', 'no-store'))->name('csrf.refresh');

// Logo de la société (en-tête, page de connexion, tickets) : public, mis en cache par version
Route::get('/logo', [SocieteController::class, 'logo'])->name('societe.logo');

// Application SYDRACI des commerciaux : lien public à envoyer par WhatsApp (l'APK seul ne donne aucun accès :
// il faut encore le fichier de configuration et le code PIN remis par la tête de pont)
Route::get('/app-sydraci', [AppCommerciauxController::class, 'telecharger'])->middleware('throttle:30,1')->name('app-sydraci');

Route::middleware('guest')->group(function () {
    Route::get('/connexion', [AuthController::class, 'show'])->name('login');
    Route::post('/connexion', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login.post');
});

Route::middleware(['auth', 'role'])->group(function () {
    Route::get('/', fn () => redirect()->route(auth()->user()->routeAccueil()))->name('home');
    Route::post('/deconnexion', [AuthController::class, 'logout'])->name('logout');
    Route::post('/contexte', [ContextController::class, 'update'])->name('context.update');

    Route::get('/compte/mot-de-passe', [AccountController::class, 'edit'])->name('account.password');
    Route::put('/compte/mot-de-passe', [AccountController::class, 'update'])->name('account.password.update');

    // Paramètres › Simplifier : chaque utilisateur choisit les onglets affichés dans son menu
    Route::get('/compte/simplifier', [AccountController::class, 'simplifier'])->name('account.simplifier');
    Route::put('/compte/simplifier', [AccountController::class, 'updateSimplifier'])->name('account.simplifier.update');

    Route::get('/pdvs.json', [PdvController::class, 'lookup'])->name('pdvs.lookup');

    // Saisie (agent, tête de pont, admin)
    Route::middleware('role:admin,tete_de_pont,agent_saisie')->group(function () {
        Route::get('/saisie', [SaisieController::class, 'index'])->name('saisie');
        Route::post('/operations', [OperationController::class, 'store'])->name('operations.store');
        Route::put('/operations/{operation}', [OperationController::class, 'update'])->name('operations.update');
        Route::delete('/operations/{operation}', [OperationController::class, 'destroy'])->name('operations.destroy');

        // SMS de l'opérateur relayés depuis le téléphone de la tête de pont (lecture seule)
        Route::get('/sms-recus', [SmsRecuController::class, 'index'])->name('sms');
        Route::get('/sms-recus/nouveaux.json', [SmsRecuController::class, 'nouveaux'])->name('sms.nouveaux');
        Route::get('/sms-recus/jour.json', [SmsRecuController::class, 'jour'])->name('sms.jour');
        Route::get('/sms-recus/export', [SmsRecuController::class, 'export'])->middleware('throttle:20,1')->name('sms.export');
    });

    Route::get('/journal', [JournalController::class, 'index'])->name('journal');

    // Demandes d'achat UV et de retrait envoyées par les commerciaux depuis l'application mobile
    Route::get('/demandes', [DemandeController::class, 'index'])->name('demandes');
    Route::get('/demandes/export', [DemandeController::class, 'export'])->middleware('throttle:20,1')->name('demandes.export');
    Route::middleware('role:admin,tete_de_pont')->group(function () {
        Route::post('/demandes/{demande}/valider', [DemandeController::class, 'valider'])->name('demandes.valider');
        Route::post('/demandes/{demande}/rejeter', [DemandeController::class, 'rejeter'])->name('demandes.rejeter');
    });

    // Tête de pont et admin : validation, sessions, rapprochement
    Route::middleware('role:admin,tete_de_pont')->group(function () {
        Route::get('/validation', [ValidationController::class, 'index'])->name('validation');
        Route::post('/operations/{operation}/valider', [OperationController::class, 'validateOp'])->name('operations.validate');
        Route::post('/operations/{operation}/annuler', [OperationController::class, 'cancel'])->name('operations.cancel');
        Route::get('/operations/{operation}/ticket', [TicketController::class, 'show'])->name('operations.ticket');

        Route::post('/sessions/ouvrir', [SessionController::class, 'open'])->name('sessions.open');
        Route::post('/sessions/{session}/cloturer', [SessionController::class, 'close'])->name('sessions.close');
    });

    Route::middleware('role:admin,tete_de_pont,consulter')->group(function () {
        Route::get('/sessions', [SessionController::class, 'index'])->name('sessions');
        Route::get('/sessions/{session}/fiche', [SessionController::class, 'fiche'])->name('sessions.fiche');
        Route::get('/pdv', [PdvAccountController::class, 'index'])->name('pdv');
        Route::get('/pdv/{numero}/releve', [PdvAccountController::class, 'statement'])->name('pdv.statement');
        Route::get('/reclamations', [ReclamationController::class, 'index'])->name('reclamations');
        Route::get('/reclamations/{reclamation}/fiche', [ReclamationController::class, 'fiche'])->name('reclamations.fiche');
        Route::get('/bilan', [BilanController::class, 'index'])->name('bilan');
    });

    Route::middleware('role:admin,tete_de_pont')->group(function () {
        Route::post('/reclamations', [ReclamationController::class, 'store'])->name('reclamations.store');
        Route::put('/reclamations/{reclamation}', [ReclamationController::class, 'update'])->name('reclamations.update');
    });

    Route::middleware('role:admin')->group(function () {
        // Vider une session (ses opérations) pour reprendre la saisie ; les SMS ne sont pas touchés
        Route::post('/sessions/{session}/vider', [SessionController::class, 'vider'])->middleware('throttle:6,1')->name('sessions.vider');
    });

    // Rapprochement avec le relevé opérateur : l'admin (tête de pont choisie en haut) ou la tête de pont, pour SA journée
    Route::middleware('role:admin,tete_de_pont')->group(function () {
        Route::get('/rapprochement', [RapprochementController::class, 'index'])->name('rapprochement');
        Route::get('/rapprochement/operations.json', [RapprochementController::class, 'operations'])->name('rapprochement.operations');
        Route::get('/rapprochement/sms.json', [RapprochementController::class, 'sms'])->name('rapprochement.sms');
    });

    Route::middleware('role:admin,consulter')->group(function () {
        Route::get('/tableau-de-bord', [DashboardController::class, 'index'])->name('tableau');
    });

    // Administration
    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/societe', [SocieteController::class, 'index'])->name('societe');
        Route::post('/societe', [SocieteController::class, 'update'])->name('societe.update');

        Route::get('/tetes-de-pont', [TdpController::class, 'index'])->name('tdps');
        Route::post('/tetes-de-pont', [TdpController::class, 'store'])->name('tdps.store');
        Route::put('/tetes-de-pont/{tdp}', [TdpController::class, 'update'])->name('tdps.update');

        Route::get('/utilisateurs', [UserController::class, 'index'])->name('users');
        Route::post('/utilisateurs', [UserController::class, 'store'])->name('users.store');
        Route::put('/utilisateurs/{user}', [UserController::class, 'update'])->name('users.update');

        // API SMS Orange : SMS envoyés aux têtes de pont pour les demandes des commerciaux
        Route::get('/sms-orange', [SmsOrangeController::class, 'index'])->name('sms-orange');
        Route::put('/sms-orange', [SmsOrangeController::class, 'update'])->name('sms-orange.update');
        Route::post('/sms-orange/test', [SmsOrangeController::class, 'test'])->middleware('throttle:5,1')->name('sms-orange.test');
        Route::post('/sms-orange/renvoyer', [SmsOrangeController::class, 'renvoyer'])->middleware('throttle:3,1')->name('sms-orange.renvoyer');

        Route::get('/journal-audit', [AuditController::class, 'index'])->name('audit');

        // Contrôle du lendemain : relevé Excel de l'opérateur comparé aux demandes des commerciaux
        Route::get('/controle-operateur', [ControleOperateurController::class, 'index'])->name('controle-operateur');
        Route::post('/controle-operateur', [ControleOperateurController::class, 'importer'])->middleware('throttle:10,1')->name('controle-operateur.importer');

        // Sauvegardes de la base
        Route::get('/sauvegardes', [SauvegardeController::class, 'index'])->name('sauvegardes');
        Route::post('/sauvegardes', [SauvegardeController::class, 'store'])->middleware('throttle:6,1')->name('sauvegardes.store');
        Route::get('/sauvegardes/{nom}', [SauvegardeController::class, 'download'])->where('nom', 'caisse_[0-9_]+\.(sql|sqlite|jsonl)\.gz')->name('sauvegardes.download');

        // Données de formation : purge des saisies d'essai avant le passage en réel
        Route::get('/donnees-formation', [FormationController::class, 'index'])->name('formation');
        Route::post('/donnees-formation/purge', [FormationController::class, 'purge'])->middleware('throttle:3,1')->name('formation.purge');

        // Annuaire PDV et portefeuilles : données communes à toutes les têtes de pont → administrateur uniquement
        Route::get('/pdvs', [PdvController::class, 'index'])->name('pdvs');
        Route::post('/pdvs', [PdvController::class, 'store'])->name('pdvs.store');
        Route::post('/pdvs/import', [PdvController::class, 'import'])->name('pdvs.import');
        Route::get('/portefeuilles', [PortefeuilleController::class, 'index'])->name('portefeuilles');
        Route::post('/portefeuilles/commerciaux', [PortefeuilleController::class, 'storeCommercial'])->name('portefeuilles.commercial');
        Route::post('/portefeuilles/commerciaux/{commercial}/pdv', [PortefeuilleController::class, 'attach'])->name('portefeuilles.attach');
        Route::post('/portefeuilles/pdv/{pdv}/retirer', [PortefeuilleController::class, 'detach'])->name('portefeuilles.detach');
        Route::post('/portefeuilles/import/apercu', [PortefeuilleController::class, 'preview'])->name('portefeuilles.preview');
        Route::post('/portefeuilles/import/appliquer', [PortefeuilleController::class, 'apply'])->name('portefeuilles.apply');
    });

    // Tête de pont : uniquement les réglages de SA tête de pont (ticket) — le mot de passe est ouvert à tous
    Route::middleware('role:admin,tete_de_pont')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/ticket', [TicketController::class, 'settings'])->name('ticket');
        Route::put('/ticket', [TicketController::class, 'updateSettings'])->name('ticket.update');
        Route::get('/ticket/essai', [TicketController::class, 'test'])->name('ticket.test');

        // Types d'opération que chaque agent de saisie de la tête de pont peut saisir
        Route::get('/agents-saisie', [AgentsSaisieController::class, 'index'])->name('agents');
        Route::put('/agents-saisie/interface', [AgentsSaisieController::class, 'updateInterface'])->name('agents.interface');
        Route::put('/agents-saisie/{agent}', [AgentsSaisieController::class, 'update'])->name('agents.update');

        // Téléphones « Relais SMS » de la tête de pont (fichier de configuration à importer dans l'application)
        Route::get('/relais-sms', [RelaisController::class, 'index'])->name('relais');
        Route::post('/relais-sms', [RelaisController::class, 'store'])->middleware('throttle:20,1')->name('relais.store');
        Route::put('/relais-sms/{telephone}', [RelaisController::class, 'update'])->name('relais.update');
        Route::post('/relais-sms/{telephone}/fichier', [RelaisController::class, 'fichier'])->middleware('throttle:20,1')->name('relais.fichier');
        Route::delete('/relais-sms/{telephone}', [RelaisController::class, 'destroy'])->name('relais.destroy');
        Route::post('/relais-sms/{telephone}/autoriser', [RelaisController::class, 'autoriser'])->name('relais.autoriser');

        // Application mobile des commerciaux : accès (code PIN + fichier de configuration du téléphone)
        Route::get('/app-commerciaux', [AppCommerciauxController::class, 'index'])->name('app-commerciaux');
        Route::post('/app-commerciaux', [AppCommerciauxController::class, 'store'])->middleware('throttle:20,1')->name('app-commerciaux.store');
        Route::post('/app-commerciaux/commercial', [AppCommerciauxController::class, 'ajouter'])->middleware('throttle:20,1')->name('app-commerciaux.ajouter');
        Route::put('/app-commerciaux/sms-demandes', [AppCommerciauxController::class, 'smsDemandes'])->middleware('throttle:20,1')->name('app-commerciaux.sms-demandes');
        Route::put('/app-commerciaux/{acces}/commercial', [AppCommerciauxController::class, 'modifier'])->middleware('throttle:20,1')->name('app-commerciaux.modifier');
        Route::post('/app-commerciaux/{acces}/reinitialiser', [AppCommerciauxController::class, 'reinitialiser'])->middleware('throttle:20,1')->name('app-commerciaux.reinitialiser');
        Route::delete('/app-commerciaux/{acces}', [AppCommerciauxController::class, 'destroy'])->name('app-commerciaux.destroy');
    });
});
