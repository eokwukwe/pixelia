<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generations', function (Blueprint $table): void {
            $table->unsignedSmallInteger('submission_attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->index(['submission_state', 'next_attempt_at']);
            $table->index(['provider_status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table): void {
            $table->dropIndex(['submission_state', 'next_attempt_at']);
            $table->dropIndex(['provider_status', 'next_attempt_at']);
            $table->dropColumn(['submission_attempts', 'next_attempt_at']);
        });
    }
};
