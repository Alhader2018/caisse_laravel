<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Réglages généraux de l'application (nom de la société, logo…), clé → valeur
        Schema::create('parametres', function (Blueprint $table) {
            $table->string('cle', 60)->primary();
            $table->longText('valeur')->nullable();
            $table->timestamps();
        });

        Schema::table('tetes_de_pont', function (Blueprint $table) {
            // Mise en page du ticket de caisse (logo, en-tête, lignes affichées…), JSON
            $table->json('ticket_mise_en_page')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            $table->dropColumn('ticket_mise_en_page');
        });
        Schema::dropIfExists('parametres');
    }
};
