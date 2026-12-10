<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional bot rating/review: one row per prompt sent to an applicant after a session ends
 * (ticket resolved by an officer, or a served bot session that went idle).
 *
 * conversations.review_sessions counts ended sessions (prompt every N), and
 * conversations.review_counted_at marks the last session already counted (no double counting).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete()->cascadeOnUpdate();
            $table->string('whatsapp_number', 25)->nullable()->index();
            $table->foreignId('service_ticket_id')->nullable()->constrained('service_tickets')->nullOnDelete();
            $table->enum('trigger', ['ticket', 'session']);
            $table->enum('status', ['Menunggu', 'Dinilai', 'Selesai', 'Dilewati', 'Diabaikan'])->default('Menunggu');
            $table->unsignedTinyInteger('rating')->nullable()->index();
            $table->text('comment')->nullable();
            $table->unsignedInteger('session_no')->default(0);
            $table->dateTime('prompted_at');
            $table->dateTime('expires_at');
            $table->dateTime('rated_at')->nullable()->index();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedInteger('review_sessions')->default(0);
            $table->dateTime('review_counted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['review_sessions', 'review_counted_at']);
        });

        Schema::dropIfExists('bot_reviews');
    }
};
