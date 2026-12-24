<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('layouts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 40);
            $t->unsignedTinyInteger('size');   // 1, 4, 6, 9 ou 16 cases par page
            $t->json('cells');                 // identifiants de caméras, dans l'ordre d'affichage
            $t->timestamps();
            $t->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('layouts');
    }
};
