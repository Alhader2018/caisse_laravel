<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Contrôle du lendemain : chaque demande est comparée au relevé Excel de l'opérateur importé par l'admin.
        Schema::table('demandes', function (Blueprint $table) {
            $table->string('controle_statut', 10)->nullable(); // conforme | ecart | absente
            $table->bigInteger('montant_operateur')->nullable();
            $table->string('reference_operateur', 120)->nullable();
            $table->string('heure_operateur', 8)->nullable();
            $table->timestamp('controle_le')->nullable();
            $table->foreignId('controle_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reclamation_id')->nullable()->constrained('reclamations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('controle_par');
            $table->dropConstrainedForeignId('reclamation_id');
            $table->dropColumn(['controle_statut', 'montant_operateur', 'reference_operateur', 'heure_operateur', 'controle_le']);
        });
    }
};
