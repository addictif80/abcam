<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statistiques : des CUMULS (jamais d'image ni de vidéo) conservés bien plus longtemps que les événements eux-mêmes, qui suivent la rétention (7 jours).
 *  - stats_daily : détections par jour (heure locale du serveur), heure, caméra et type ; durées ; verdicts de l'IA.
 *  - usage_daily : minutes de visionnage par jour, personne, caméra et usage (direct / relecture).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stats_daily', function (Blueprint $t) {
            $t->date('day');
            $t->unsignedBigInteger('camera_id');
            $t->string('type', 16);
            $t->unsignedTinyInteger('hour');
            $t->unsignedInteger('events')->default(0);
            $t->unsignedInteger('duration_s')->default(0);
            $t->unsignedInteger('conf_sum')->default(0);       // somme des confiances (moyenne = conf_sum / events)
            $t->unsignedInteger('ai_done')->default(0);        // l'IA a reconnu quelque chose
            $t->unsignedInteger('ai_none')->default(0);        // l'IA n'a rien reconnu (probable fausse alerte)
            $t->unsignedInteger('ai_failed')->default(0);
            $t->primary(['day', 'camera_id', 'type', 'hour']);
        });
        Schema::create('usage_daily', function (Blueprint $t) {
            $t->date('day');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('camera_id');
            $t->string('kind', 12);                            // live | playback
            $t->unsignedInteger('minutes')->default(0);
            $t->primary(['day', 'user_id', 'camera_id', 'kind']);
            $t->index(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_daily');
        Schema::dropIfExists('stats_daily');
    }
};
