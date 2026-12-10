<?php

use App\Http\Controllers\Api\CommercialMobileController;
use App\Http\Controllers\Api\SmsRelaisController;
use Illuminate\Support\Facades\Route;

// Relais des SMS de l'opérateur depuis le téléphone de chaque tête de pont (jeton Bearer).
// Limite comptée par jeton (voir AppServiceProvider) : plusieurs téléphones derrière la même IP
// de l'opérateur mobile ne se bloquent pas entre eux.
Route::middleware('throttle:sms-relais')->group(function () {
    Route::post('/sms-relais', [SmsRelaisController::class, 'store'])->name('api.sms-relais');
    Route::post('/sms-relais/ping', [SmsRelaisController::class, 'ping'])->name('api.sms-relais.ping');
});

// Application mobile SYDRACI des commerciaux : demandes d'achat UV et de retrait.
// Activation (une fois par téléphone) : numéro → code par SMS → code PIN choisi. Ensuite : jeton du téléphone + PIN → session (12 h).
Route::prefix('commercial')->name('api.commercial.')->group(function () {
    Route::middleware('throttle:commercial-activation')->group(function () {
        Route::post('/activation', [CommercialMobileController::class, 'activation'])->name('activation');
        Route::post('/activation/confirmer', [CommercialMobileController::class, 'confirmerActivation'])->name('activation.confirmer');
    });
    Route::post('/connexion', [CommercialMobileController::class, 'connexion'])->middleware('throttle:commercial-connexion')->name('connexion');
    Route::middleware('throttle:commercial-mobile')->group(function () {
        Route::get('/moi', [CommercialMobileController::class, 'moi'])->name('moi');
        Route::post('/deconnexion', [CommercialMobileController::class, 'deconnexion'])->name('deconnexion');
        Route::get('/demandes', [CommercialMobileController::class, 'index'])->name('demandes.index');
        Route::post('/demandes', [CommercialMobileController::class, 'store'])->name('demandes.store');
        Route::get('/reporting', [CommercialMobileController::class, 'reporting'])->name('reporting');
        // Menu « Mise à jour » : sans session (une application ancienne ou bloquée doit pouvoir se mettre à jour)
        Route::get('/version', [CommercialMobileController::class, 'version'])->name('version');
    });
});
