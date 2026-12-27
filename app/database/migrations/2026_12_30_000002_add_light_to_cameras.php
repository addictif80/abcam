<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cameras', fn (Blueprint $t) => $t->json('light')->nullable());          // {"enabled":false} : pilotage lumière / sirène Tapo, désactivé par défaut
    }

    public function down(): void
    {
        Schema::table('cameras', fn (Blueprint $t) => $t->dropColumn('light'));
    }
};
