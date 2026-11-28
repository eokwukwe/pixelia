<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->bigInteger('balance_subunits')->default(0);
            $table->unsignedBigInteger('reserved_subunits')->default(0);
            $table->timestampsTz();
        });

        Schema::create('credit_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('credit_account_id')->constrained()->restrictOnDelete();
            $table->uuid('generation_id')->nullable()->constrained('generations')->nullOnDelete();
            $table->string('entry_type', 32);
            $table->string('idempotency_key', 128)->unique();
            $table->bigInteger('balance_change_subunits');
            $table->bigInteger('reserved_change_subunits');
            $table->bigInteger('balance_after_subunits');
            $table->unsignedBigInteger('reserved_after_subunits');
            $table->timestampsTz();

            $table->index(['credit_account_id', 'created_at']);
            $table->unique(['generation_id', 'entry_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_ledger_entries');
        Schema::dropIfExists('credit_accounts');
    }
};
