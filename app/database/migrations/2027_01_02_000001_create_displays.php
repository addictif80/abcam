<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Écrans d'affichage (tablette, télévision) SANS compte ni connexion : appairage par un code court saisi par un super-administrateur, puis jeton long, révocable, en lecture seule,
 * limité aux caméras choisies. Le jeton n'est jamais stocké en clair (empreinte SHA-256 ; 256 bits aléatoires).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('displays', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->char('token_hash', 64)->unique();
            $t->json('camera_ids');
            $t->json('config');                              // size, rotate_s, allow_main, clock, names
            $t->string('networks', 200)->nullable();          // CIDR autorisés (optionnel), séparés par des virgules
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('last_seen_at')->nullable();
            $t->string('last_ip', 45)->nullable();
            $t->string('last_ua', 120)->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('display_pairings', function (Blueprint $t) {
            $t->id();
            $t->char('secret_hash', 64)->unique();            // le secret n'existe que dans l'écran qui attend
            $t->char('code', 8)->unique();
            $t->string('ip', 45)->nullable();
            $t->dateTime('expires_at');
            $t->unsignedBigInteger('display_id')->nullable();
            $t->text('token_enc')->nullable();                // jeton chiffré, livré UNE fois à l'écran puis la ligne est supprimée
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('display_pairings');
        Schema::dropIfExists('displays');
    }
};
