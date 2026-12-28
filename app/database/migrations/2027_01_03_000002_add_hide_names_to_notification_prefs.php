<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_prefs', fn (Blueprint $t) => $t->boolean('hide_names')->default(false));      // masquer les noms de personnes sur l'écran de verrouillage
    }

    public function down(): void
    {
        Schema::table('notification_prefs', fn (Blueprint $t) => $t->dropColumn('hide_names'));
    }
};
