<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitations par e-mail pour des comptes de l'annuaire LDAP EXISTANTS (l'annuaire n'est jamais modifié). Le lien n'authentifie personne : il ne sert qu'à appliquer des droits par caméra
 * préparés à l'avance, quand le compte invité se connecte avec son mot de passe habituel. Le jeton n'est jamais stocké (empreinte SHA-256 d'un secret de 256 bits).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $t) {
            $t->id();
            $t->string('email', 254);
            $t->string('login', 64);
            $t->string('name', 120)->nullable();
            $t->char('token_hash', 64)->unique();
            $t->json('rights');                                  // [{camera_id, ptz, export}] : la vue est toujours donnée avec la caméra
            $t->unsignedBigInteger('invited_by')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('expires_at');
            $t->dateTime('last_sent_at')->nullable();
            $t->unsignedTinyInteger('sends')->default(1);
            $t->dateTime('used_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->index(['login', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
