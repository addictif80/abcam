<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $t) {
            $t->string('description', 200)->nullable();           // courte description renvoyée par l'IA (texte brut, jamais interprété)
            $t->json('labels')->nullable();                      // {"person":true,"vehicle":false,"animal":false,"package":false}
            $t->string('ai_status', 24)->nullable();             // null = pas d'IA ; pending | done | none | failed | skipped:<raison>
            $t->string('ai_model', 60)->nullable();
        });
        Schema::table('cameras', function (Blueprint $t) {
            $t->json('ai')->nullable();                           // {"enabled":false,"images":2,"min_interval_s":30,"suppress_none":false}
        });

        // Consommation par jour (heure locale du serveur) et par caméra.
        Schema::create('ai_usage', function (Blueprint $t) {
            $t->date('day');
            $t->unsignedBigInteger('camera_id');
            $t->unsignedInteger('requests')->default(0);         // analyses envoyées
            $t->unsignedInteger('images')->default(0);           // images envoyées
            $t->unsignedInteger('ok')->default(0);
            $t->unsignedInteger('none')->default(0);              // réponse valable mais aucun objet reconnu
            $t->unsignedInteger('failed')->default(0);
            $t->unsignedInteger('skipped')->default(0);          // quota, délai minimal, disjoncteur…
            $t->unsignedBigInteger('latency_ms')->default(0);    // somme (moyenne = latency_ms / (ok + none))
            $t->primary(['day', 'camera_id']);
        });

        // Journal des envois à un tiers (RGPD) : QUOI est parti, QUAND, POUR quelle caméra. Jamais le contenu des images.
        Schema::create('ai_log', function (Blueprint $t) {
            $t->id();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->unsignedBigInteger('camera_id')->index();
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('model', 60);
            $t->unsignedTinyInteger('images');
            $t->string('outcome', 40);                           // ok | none | failed:<code>
            $t->unsignedInteger('latency_ms')->nullable();
            $t->unsignedInteger('bytes')->default(0);            // volume d'images envoyé
        });

        // État de la liaison avec le fournisseur (disjoncteur, crédits restants annoncés, dernière erreur).
        Schema::create('ai_state', function (Blueprint $t) {
            $t->string('k', 40)->primary();
            $t->text('v')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_state');
        Schema::dropIfExists('ai_log');
        Schema::dropIfExists('ai_usage');
        Schema::table('cameras', fn (Blueprint $t) => $t->dropColumn('ai'));
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn(['description', 'labels', 'ai_status', 'ai_model']));
    }
};
