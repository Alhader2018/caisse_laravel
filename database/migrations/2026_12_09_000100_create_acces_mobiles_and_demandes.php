<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Accès d'un commercial à l'application mobile SYDRACI : un téléphone (jeton) + un code PIN à 4 chiffres.
        // Jeton, PIN et session ne sont jamais gardés en clair : seulement leur empreinte.
        Schema::create('acces_mobiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commercial_id')->constrained('commerciaux')->cascadeOnDelete();
            $table->foreignId('tete_de_pont_id')->constrained('tetes_de_pont');
            $table->string('appareil', 100)->default('');
            $table->string('jeton_hash', 64)->nullable()->unique();
            $table->string('pin_hash', 255)->nullable();
            $table->unsignedTinyInteger('pin_echecs')->default(0);
            $table->timestamp('bloque_le')->nullable();
            $table->string('session_hash', 64)->nullable()->unique();
            $table->timestamp('session_expire_le')->nullable();
            $table->timestamp('dernier_contact_le')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique('commercial_id'); // un accès (un téléphone) par commercial
        });

        // Demandes d'achat UV ou de retrait envoyées par les commerciaux depuis l'application.
        Schema::create('demandes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tete_de_pont_id')->constrained('tetes_de_pont');
            $table->foreignId('commercial_id')->constrained('commerciaux');
            $table->foreignId('acces_mobile_id')->nullable()->constrained('acces_mobiles')->nullOnDelete();
            $table->date('journee')->index();
            $table->string('heure', 5)->default('');
            $table->string('type', 8); // achat | retrait
            $table->string('pdv_numero', 8)->index();
            $table->string('nom_contact', 120)->default('');
            $table->bigInteger('montant');
            $table->string('reference', 20);
            $table->string('client_id', 64); // identifiant créé par le téléphone : un renvoi ne crée pas de doublon
            $table->string('statut', 12)->default('en_attente'); // en_attente | validee | rejetee
            $table->text('motif_rejet')->nullable();
            $table->foreignId('traite_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('traite_le')->nullable();
            // SMS envoyé à la tête de pont par l'API Orange SMS
            $table->string('sms_statut', 12)->default('a_envoyer'); // a_envoyer | envoye | echec | desactive
            $table->unsignedTinyInteger('sms_essais')->default(0);
            $table->timestamp('sms_envoye_le')->nullable();
            $table->string('sms_erreur', 255)->nullable();
            $table->timestamps();
            $table->unique(['commercial_id', 'client_id']);
            $table->unique(['tete_de_pont_id', 'reference']);
            $table->index(['tete_de_pont_id', 'journee']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demandes');
        Schema::dropIfExists('acces_mobiles');
    }
};
