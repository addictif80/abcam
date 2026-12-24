<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ptz_presets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->string('name', 40);
            $t->string('token', 64);                 // jeton de la position dans la caméra
            $t->boolean('is_rest')->default(false);  // position de repos (une seule par caméra)
            $t->boolean('has_thumb')->default(false);
            $t->timestamps();
            $t->unique(['camera_id', 'token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ptz_presets');
    }
};
