<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('login', 64)->nullable()->unique()->after('id');
            $t->string('source', 10)->default('local')->after('login');      // local | ldap
            $t->string('role', 10)->default('viewer')->after('source');       // admin | user | viewer
            $t->text('totp_secret')->nullable();                              // chiffré (Crypto)
            $t->timestamp('totp_enabled_at')->nullable();
            $t->unsignedBigInteger('totp_last_counter')->nullable();          // anti-rejeu
            $t->timestamp('disabled_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->string('email')->nullable()->change();
        });

        Schema::create('audit_log', function (Blueprint $t) {
            $t->id();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('login', 64)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('action', 64)->index();
            $t->string('detail', 255)->nullable();   // jamais de secret, de mot de passe ni de code
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
    }
};
