<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Report and block for guest content (wishes, spray messages), as App Store
 * Guideline 1.2 requires for apps with user-generated content.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wishes', function (Blueprint $table) {
            $table->string('sender_key', 64)->nullable()->index();
            $table->boolean('is_hidden')->default(false);
        });

        Schema::create('content_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('content_type', 20);
            $table->unsignedBigInteger('content_id');
            $table->string('reason', 20);
            $table->string('details', 500)->nullable();
            $table->text('excerpt')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamps();
            $table->index(['content_type', 'content_id']);
        });

        Schema::create('content_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('sender_key', 64);
            $table->string('label', 80)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'sender_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_blocks');
        Schema::dropIfExists('content_reports');
        Schema::table('wishes', function (Blueprint $table) {
            $table->dropColumn(['sender_key', 'is_hidden']);
        });
    }
};
