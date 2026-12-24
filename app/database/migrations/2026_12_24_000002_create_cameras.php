<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cameras', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('ip', 45)->unique();
            $t->string('mac', 17)->nullable()->unique();          // suivi des changements d'IP
            $t->string('model', 80)->nullable();
            $t->unsignedSmallInteger('rtsp_port')->default(554);
            $t->unsignedSmallInteger('onvif_port')->default(2020);
            $t->string('stream_main_path', 64)->default('stream1');
            $t->string('stream_sub_path', 64)->default('stream2');
            $t->text('credentials');                              // chiffré (Crypto), jamais exposé
            $t->boolean('enabled')->default(true);
            $t->string('status', 16)->default('unknown');         // unknown | online | offline | frozen
            $t->timestamp('last_seen_at')->nullable();
            $t->json('capabilities')->nullable();                 // PTZ, zoom, presets... (lus par ONVIF)
            $t->timestamps();
        });

        Schema::create('camera_user', function (Blueprint $t) {
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->boolean('can_view')->default(true);
            $t->boolean('can_ptz')->default(false);
            $t->boolean('can_export')->default(false);
            $t->primary(['camera_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('camera_user');
        Schema::dropIfExists('cameras');
    }
};
