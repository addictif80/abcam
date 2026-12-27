<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Historique du réglage du seuil de détection par l'IA (qui a changé quoi, quand, sur quelle base). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_tuning', function (Blueprint $t) {
            $t->id();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->unsignedBigInteger('camera_id')->index();
            $t->string('action', 12);                           // lower | raise | revert | mask
            $t->string('status', 12)->default('applied');       // applied | pending | dismissed
            $t->string('by', 12)->default('auto');              // auto | user
            $t->unsignedTinyInteger('from_sens')->nullable();
            $t->unsignedTinyInteger('to_sens')->nullable();
            $t->unsignedTinyInteger('false_rate')->nullable();  // % de fausses alertes sur la base de la décision
            $t->unsignedInteger('judged')->default(0);
            $t->boolean('checked')->default(false);             // garde-fou « événements réels » déjà évalué
            $t->string('detail', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_tuning');
    }
};
