<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generations', function (Blueprint $table): void {
            $table->timestampTz('reconciliation_attempted_at')->nullable();
            $table->index(['submission_state', 'reconciliation_attempted_at']);
            $table->index(['provider_status', 'reconciliation_attempted_at']);
        });
    }

    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table): void {
            $table->dropIndex(['submission_state', 'reconciliation_attempted_at']);
            $table->dropIndex(['provider_status', 'reconciliation_attempted_at']);
            $table->dropColumn('reconciliation_attempted_at');
        });
    }
};
