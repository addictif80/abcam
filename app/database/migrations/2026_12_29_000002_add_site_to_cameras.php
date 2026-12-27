<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cameras', fn (Blueprint $t) => $t->json('site')->nullable());          // {"x":-1..1,"z":-1..1,"rot":0..359} : position sur la vue d'ensemble 3D
    }

    public function down(): void
    {
        Schema::table('cameras', fn (Blueprint $t) => $t->dropColumn('site'));
    }
};
