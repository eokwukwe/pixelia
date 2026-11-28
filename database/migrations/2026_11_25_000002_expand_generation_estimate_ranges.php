<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generations', function (Blueprint $table): void {
            $table->renameColumn('estimated_provider_cost', 'estimated_provider_cost_min');
            $table->renameColumn('estimated_user_charge', 'estimated_user_charge_min');
            $table->decimal('estimated_provider_cost_max', 18, 9);
            $table->decimal('estimated_user_charge_max', 18, 10);
        });
    }

    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table): void {
            $table->dropColumn([
                'estimated_provider_cost_max',
                'estimated_user_charge_max',
            ]);
        });

        Schema::table('generations', function (Blueprint $table): void {
            $table->renameColumn('estimated_provider_cost_min', 'estimated_provider_cost');
            $table->renameColumn('estimated_user_charge_min', 'estimated_user_charge');
        });
    }
};
