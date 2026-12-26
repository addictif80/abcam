<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extraits exportés (assemblés par nvr-core, supprimés à l'expiration).
        Schema::create('exports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->dateTime('from_at', 3);
            $t->dateTime('to_at', 3);
            $t->string('status', 12)->default('pending');   // pending | running | done | failed
            $t->string('path', 120)->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('error', 190)->nullable();
            $t->dateTime('expires_at');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
            $t->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exports');
    }
};
