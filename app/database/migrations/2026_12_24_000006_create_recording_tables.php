<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cameras', function (Blueprint $t) {
            $t->string('record_mode', 10)->default('off');              // off | continuous | event | schedule
            $t->boolean('record_audio')->default(false);                // PCM A-law → AAC si activé
            $t->unsignedSmallInteger('pre_roll_s')->default(5);         // clips d'événement : secondes avant
            $t->unsignedSmallInteger('post_roll_s')->default(15);       // ... et après
            $t->json('record_schedule')->nullable();                    // planning hebdomadaire (mode schedule)
            $t->json('detect')->nullable();                             // détection de mouvement : zones, sensibilité
        });

        // Segments MP4 d'une minute (fragmentés, vidéo non réencodée). Heures en UTC.
        Schema::create('segments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->dateTime('start_at', 3);
            $t->dateTime('end_at', 3);
            $t->string('path', 190)->unique();                          // relatif au volume : rec/cam<ID>/<AAAAMMJJTHHMMSSZ>.mp4
            $t->unsignedBigInteger('size')->default(0);
            $t->boolean('has_audio')->default(false);
            $t->boolean('locked')->default(false);                      // jamais purgé
            $t->timestamp('created_at')->useCurrent();
            $t->index(['camera_id', 'start_at']);
            $t->index(['locked', 'start_at']);
        });

        // Événements (mouvement dès la phase 2 ; l'IA de la phase 5 les enrichit).
        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->dateTime('started_at', 3);
            $t->dateTime('ended_at', 3)->nullable();
            $t->string('type', 16)->default('motion');                  // motion | person | vehicle | animal | package
            $t->unsignedTinyInteger('confidence')->nullable();          // 0-100
            $t->string('source', 8)->default('motion');                 // motion | ai
            $t->json('bbox')->nullable();                               // cadre normalisé [x, y, l, h], seulement si fiable
            $t->string('image_path', 190)->nullable();
            $t->string('thumb_path', 190)->nullable();
            $t->string('clip_path', 190)->nullable();
            $t->json('ai')->nullable();                                 // réponse validée du fournisseur IA
            $t->boolean('locked')->default(false);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['camera_id', 'started_at']);
            $t->index(['locked', 'started_at']);
        });

        Schema::create('bookmarks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->dateTime('at', 3);
            $t->string('label', 80);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['camera_id', 'at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookmarks');
        Schema::dropIfExists('events');
        Schema::dropIfExists('segments');
        Schema::table('cameras', function (Blueprint $t) {
            $t->dropColumn(['record_mode', 'record_audio', 'pre_roll_s', 'post_roll_s', 'record_schedule', 'detect']);
        });
    }
};
