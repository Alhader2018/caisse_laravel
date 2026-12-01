<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Paramètres › Simplifier (agent de saisie) : types d'opération (tuiles de saisie) masqués sur son écran de Saisie
            $table->json('tuiles_masquees')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tuiles_masquees');
        });
    }
};
