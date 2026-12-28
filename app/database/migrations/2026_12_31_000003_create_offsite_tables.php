<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Copie hors site « à la volée » (partage SMB, fichiers chiffrés avant envoi).
 *  - offsite_files : le REGISTRE de ce qui doit partir / est parti (une ligne par fichier) : file d'attente persistante ET preuve de ce qui existe à destination.
 *  - offsite_state : état de la liaison et des vérifications (clé/valeur), lu par le panneau.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offsite_files', function (Blueprint $t) {
            $t->id();
            $t->string('root', 8);                          // vol (/mnt/nvr) | dump (exports de la base) | cfg (configuration et clés)
            $t->string('path', 190);                        // relatif à la racine
            $t->string('kind', 10);                         // event | segment | dump | cfg
            $t->unsignedTinyInteger('prio')->default(2);    // 1 événements, 2 verrouillés / base / configuration, 3 rattrapage
            $t->string('state', 10)->default('pending');    // pending | done | failed | skipped
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->dateTime('next_try_at', 3)->nullable();
            $t->string('last_error', 40)->nullable();
            $t->unsignedBigInteger('size')->nullable();     // taille du fichier en clair
            $t->char('sha256', 64)->nullable();             // empreinte du clair (vérifiée à la relecture)
            $t->string('remote_path', 250)->nullable();
            $t->unsignedBigInteger('remote_size')->nullable();
            $t->dateTime('queued_at', 3);
            $t->dateTime('uploaded_at', 3)->nullable();
            $t->dateTime('verified_at', 3)->nullable();
            $t->unique(['root', 'path']);
            $t->index(['state', 'next_try_at', 'prio']);
            $t->index('uploaded_at');
        });
        Schema::create('offsite_state', function (Blueprint $t) {
            $t->string('k', 40)->primary();
            $t->text('v')->nullable();
            $t->dateTime('updated_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offsite_state');
        Schema::dropIfExists('offsite_files');
    }
};
