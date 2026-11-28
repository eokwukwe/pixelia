<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pixelforge_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 128)->unique();
            $table->uuid('generation_id')->nullable();
            $table->string('pixelforge_generation_id', 128)->nullable();
            $table->string('event_type', 100);
            $table->timestampTz('received_at');
            $table->timestampsTz();

            $table->foreign('generation_id')
                ->references('id')
                ->on('generations')
                ->nullOnDelete();

            $table->index('pixelforge_generation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pixelforge_events');
    }
};
