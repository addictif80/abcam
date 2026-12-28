<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reconnaissance de visages LOCALE (désactivée par défaut). Données biométriques : empreintes (128 nombres) et petites vignettes, rien d'autre ; supprimées avec la personne.
 *  - persons       : une personne = un groupe de visages semblables. `name` NULL = anonyme (supprimée au bout de 7 jours sans être nommée).
 *  - face_samples  : au plus 12 images (empreinte + vignette) par personne.
 *  - face_sightings: un passage = une personne vue sur un événement (un par couple personne/événement).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('persons', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60)->nullable();
            $t->unsignedBigInteger('named_by')->nullable();
            $t->dateTime('named_at')->nullable();
            $t->dateTime('first_seen_at', 3);
            $t->dateTime('last_seen_at', 3);
            $t->binary('centroid');
            $t->dateTime('created_at', 3)->nullable();
            $t->dateTime('updated_at', 3)->nullable();
            $t->index(['name', 'last_seen_at']);
        });
        Schema::create('face_samples', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('person_id')->index();
            $t->unsignedBigInteger('camera_id')->nullable();
            $t->unsignedBigInteger('event_id')->nullable()->index();
            $t->binary('embedding');
            $t->float('quality')->default(0);
            $t->string('path', 120)->default('');
            $t->dateTime('created_at', 3)->nullable();
        });
        Schema::create('face_sightings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('person_id');
            $t->unsignedBigInteger('event_id');
            $t->unsignedBigInteger('camera_id')->nullable();
            $t->dateTime('seen_at', 3);
            $t->float('score')->default(0);
            $t->unique(['person_id', 'event_id']);
            $t->index(['person_id', 'seen_at']);
            $t->index('event_id');
        });
        Schema::table('events', fn (Blueprint $t) => $t->string('faces_status', 10)->nullable());   // pending | done | none | skipped
        Schema::table('cameras', fn (Blueprint $t) => $t->json('faces')->nullable());              // {"enabled":false,"ack_at":…,"ack_by":…}
    }

    public function down(): void
    {
        Schema::table('cameras', fn (Blueprint $t) => $t->dropColumn('faces'));
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn('faces_status'));
        Schema::dropIfExists('face_sightings');
        Schema::dropIfExists('face_samples');
        Schema::dropIfExists('persons');
    }
};
