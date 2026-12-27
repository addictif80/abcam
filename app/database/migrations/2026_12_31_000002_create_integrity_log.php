<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal d'intégrité des enregistrements : une ligne par fichier produit (empreinte SHA-256) ou supprimé, CHAÎNÉES par un code d'authentification (HMAC-SHA256)
 * dont la clé est hors base (/etc/nvr/integrity.key). Modifier, retirer ou réordonner une ligne casse la chaîne ; modifier un fichier change son empreinte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrity_log', function (Blueprint $t) {
            $t->id();
            $t->dateTime('created_at', 3);
            $t->string('kind', 12);                    // segment | clip | image | deleted
            $t->string('path', 190)->index();          // relatif au volume (rec/…, ev/…)
            $t->char('sha256', 64)->nullable();        // null pour « deleted »
            $t->unsignedBigInteger('size')->default(0);
            $t->char('prev_mac', 64);
            $t->char('mac', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integrity_log');
    }
};
