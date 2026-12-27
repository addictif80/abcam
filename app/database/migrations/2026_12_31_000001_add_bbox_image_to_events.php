<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Copie de l'image d'événement AVEC le cadre rouge incrusté (pour les notifications, qui affichent l'image seule). L'original reste intact.
        Schema::table('events', fn (Blueprint $t) => $t->string('bbox_image_path', 190)->nullable());
    }

    public function down(): void
    {
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn('bbox_image_path'));
    }
};
