<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photo wall: guests add photos to any event page; the host can hide them,
 * switch uploads off, and show them on a big screen at the venue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $t) {
            $t->boolean('photos_enabled')->nullable();       // null: on, except burial pages
            $t->boolean('photos_public')->default(true);     // show the album on the event page
        });

        Schema::create('event_photos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->string('url', 500);
            $t->string('uploader_name', 60);
            $t->string('uploader_key', 64)->index();         // hashed device token, for the per-guest limit
            $t->unsignedSmallInteger('width')->nullable();
            $t->unsignedSmallInteger('height')->nullable();
            $t->boolean('hidden')->default(false);
            $t->timestamps();
            $t->index(['event_id', 'hidden', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_photos');
        Schema::table('events', function (Blueprint $t) {
            $t->dropColumn(['photos_enabled', 'photos_public']);
        });
    }
};
