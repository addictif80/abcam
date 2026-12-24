<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cameras', function (Blueprint $t) {
            $t->unsignedSmallInteger('ptz_resume_s')->default(60);      // reprise de la patrouille après une commande manuelle
            $t->unsignedSmallInteger('ptz_rest_after_s')->default(0);   // retour au repos après inactivité (0 = jamais)
        });
        Schema::create('patrols', function (Blueprint $t) {
            $t->id();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->string('name', 40);
            $t->decimal('speed', 3, 2)->nullable();
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['camera_id', 'name']);
        });
        Schema::create('patrol_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('patrol_id')->constrained()->cascadeOnDelete();
            $t->foreignId('preset_id')->constrained('ptz_presets')->cascadeOnDelete();
            $t->unsignedTinyInteger('position');
            $t->unsignedSmallInteger('dwell_s');
        });
        Schema::create('patrol_windows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('patrol_id')->constrained()->cascadeOnDelete();
            $t->string('days', 13);          // « 1,2,3 » (1 = lundi … 7 = dimanche)
            $t->string('start_time', 5);     // HH:MM, heure locale (config nvr.timezone)
            $t->string('end_time', 5);       // plus petite que le début = plage de nuit
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patrol_windows');
        Schema::dropIfExists('patrol_steps');
        Schema::dropIfExists('patrols');
        Schema::table('cameras', function (Blueprint $t) {
            $t->dropColumn(['ptz_resume_s', 'ptz_rest_after_s']);
        });
    }
};
