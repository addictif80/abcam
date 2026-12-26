<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('groups_checked_at')->nullable();            // dernière relecture des groupes LDAP (session coupée si l'accès est retiré)
        });

        // Code à usage unique envoyé par e-mail : on ne garde que son empreinte (HMAC), jamais le code.
        Schema::create('login_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();     // un seul défi actif par personne
            $t->char('code_hash', 64);
            $t->dateTime('expires_at');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->unsignedTinyInteger('sends')->default(1);
            $t->dateTime('last_sent_at');
            $t->dateTime('used_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('recovery_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('code_hash', 64);
            $t->dateTime('used_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index('user_id');
        });

        // Appareils : connexion persistante (sélecteur + validateur haché, tourné à chaque usage) et « appareil de confiance » (2FA e-mail sautée).
        Schema::create('user_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('selector', 24)->unique();
            $t->char('validator_hash', 64);
            $t->string('label', 120);                                   // « Chrome sur Android » : déduit de l'User-Agent, affiché pour reconnaître l'appareil
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->dateTime('last_used_at');
            $t->dateTime('persist_until')->nullable();                  // connexion persistante : glissante, 90 jours d'inactivité au plus
            $t->dateTime('trusted_until')->nullable();                  // appareil de confiance : 30 jours
            $t->dateTime('revoked_at')->nullable();
            $t->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_devices');
        Schema::dropIfExists('recovery_codes');
        Schema::dropIfExists('login_codes');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('groups_checked_at'));
    }
};
