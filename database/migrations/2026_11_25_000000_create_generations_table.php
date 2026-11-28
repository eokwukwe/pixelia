<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('pixelforge_id', 128)->nullable()->unique();
            $table->string('submission_state', 32);
            $table->string('provider_status', 32)->nullable();

            $table->text('prompt');
            $table->string('size', 16);
            $table->string('quality', 16);
            $table->jsonb('reference_images');
            $table->jsonb('estimate_usage');

            $table->decimal('estimate_rate_input_text', 10, 2);
            $table->decimal('estimate_rate_input_image', 10, 2);
            $table->decimal('estimate_rate_output', 10, 2);
            $table->decimal('estimate_rate_reasoning', 10, 2);

            $table->decimal('provider_rate_input_text', 10, 2)->nullable();
            $table->decimal('provider_rate_input_image', 10, 2)->nullable();
            $table->decimal('provider_rate_output', 10, 2)->nullable();
            $table->decimal('provider_rate_reasoning', 10, 2)->nullable();

            $table->decimal('estimated_provider_cost', 18, 9);
            $table->decimal('estimated_user_charge', 18, 10);

            $table->unsignedBigInteger('input_text_tokens')->nullable();
            $table->unsignedBigInteger('input_image_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->unsignedBigInteger('reasoning_tokens')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();

            $table->decimal('actual_provider_cost', 18, 9)->nullable();
            $table->decimal('actual_user_charge', 18, 10)->nullable();

            $table->text('image_url')->nullable();
            $table->timestampTz('image_url_expires_at')->nullable();
            $table->string('failure_code', 128)->nullable();
            $table->text('failure_message')->nullable();

            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'created_at']);
            $table->index(['submission_state', 'updated_at']);
            $table->index(['provider_status', 'updated_at']);
            $table->index('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
