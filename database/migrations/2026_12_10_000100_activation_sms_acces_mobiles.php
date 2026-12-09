<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Activation de l'application par SMS (plus de fichier de configuration) : le commercial tape son numéro,
        // reçoit un code à 6 chiffres, puis choisit son code PIN. Le code SMS n'est gardé que sous forme d'empreinte.
        Schema::table('acces_mobiles', function (Blueprint $table) {
            $table->string('telephone', 8)->nullable()->index();
            $table->string('code_hash', 255)->nullable();
            $table->timestamp('code_expire_le')->nullable();
            $table->unsignedTinyInteger('code_echecs')->default(0);
            $table->timestamp('code_envoye_le')->nullable();
            $table->timestamp('active_le')->nullable();
        });

        // Accès existants : numéro du commercial repris (les téléphones déjà configurés continuent avec leur PIN).
        $pris = [];
        foreach (DB::table('acces_mobiles')->join('commerciaux', 'commerciaux.id', '=', 'acces_mobiles.commercial_id')
            ->select('acces_mobiles.id', 'commerciaux.telephone', 'commerciaux.numero')->orderBy('acces_mobiles.id')->get() as $a) {
            foreach ([$a->telephone, $a->numero] as $brut) {
                $n = substr((string) preg_replace('/\D/', '', (string) $brut), -8);
                if (preg_match('/^[5-9]\d{7}$/', $n) && !isset($pris[$n])) {
                    $pris[$n] = true;
                    DB::table('acces_mobiles')->where('id', $a->id)->update(['telephone' => $n]);
                    break;
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('acces_mobiles', function (Blueprint $table) {
            $table->dropIndex(['telephone']);
            $table->dropColumn(['telephone', 'code_hash', 'code_expire_le', 'code_echecs', 'code_envoye_le', 'active_le']);
        });
    }
};
