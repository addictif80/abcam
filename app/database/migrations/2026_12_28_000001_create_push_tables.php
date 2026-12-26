<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un appareil abonné aux notifications. `auth` (secret partagé avec le navigateur) est chiffré ; l'adresse (endpoint) est un secret de fait : elle n'est jamais renvoyée.
        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('endpoint_hash', 64)->unique();
            $t->text('endpoint');
            $t->string('p256dh', 120);
            $t->text('auth');                                       // chiffré (Crypto)
            $t->string('label', 120);                               // « Chrome sur Android »
            $t->timestamp('created_at')->useCurrent();
            $t->dateTime('last_success_at')->nullable();
            $t->unsignedTinyInteger('failures')->default(0);
            $t->dateTime('expires_at')->nullable();                 // expirationTime annoncée par le navigateur
            $t->index('user_id');
        });

        Schema::create('notification_prefs', function (Blueprint $t) {
            $t->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(true);
            $t->char('quiet_start', 5)->nullable();                 // heures calmes (heure locale du serveur), ex. 22:00 → 07:00
            $t->char('quiet_end', 5)->nullable();
            $t->dateTime('paused_until')->nullable();               // pause temporaire (UTC)
            $t->boolean('with_image')->default(false);              // image dans la notification : option, via URL signée de courte durée
            $t->json('rules')->nullable();                          // {"<caméra>": ["person","vehicle",...]} ; absent = tous les types
            $t->timestamp('updated_at')->nullable();
        });

        // Regroupement anti-rafale : une fenêtre par (personne, caméra).
        Schema::create('notification_state', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->dateTime('window_until');
            $t->unsignedInteger('suppressed')->default(0);
            $t->unsignedBigInteger('last_event_id')->nullable();
            $t->primary(['user_id', 'camera_id']);
        });

        Schema::create('notification_log', function (Blueprint $t) {
            $t->id();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('event_id')->nullable();
            $t->unsignedBigInteger('camera_id')->nullable();
            $t->string('kind', 12);                                 // alert | summary | test
            $t->string('outcome', 24);                              // queued | skipped:<raison>
        });

        Schema::table('cameras', function (Blueprint $t) {
            $t->json('mode_profiles')->nullable();                  // réglages propres au mode Maison / Absent (voir HouseMode)
        });
    }

    public function down(): void
    {
        Schema::table('cameras', fn (Blueprint $t) => $t->dropColumn('mode_profiles'));
        Schema::dropIfExists('notification_log');
        Schema::dropIfExists('notification_state');
        Schema::dropIfExists('notification_prefs');
        Schema::dropIfExists('push_subscriptions');
    }
};
