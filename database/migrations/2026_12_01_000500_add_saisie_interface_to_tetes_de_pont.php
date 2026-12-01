<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            // Écran de Saisie de la tête de pont : « complete » (tuiles, montants rapides…) ou « simple »
            // (téléphone, type d'opération, montant, bouton Valider)
            $table->string('saisie_interface', 20)->default('complete');
        });
    }

    public function down(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            $table->dropColumn('saisie_interface');
        });
    }
};
