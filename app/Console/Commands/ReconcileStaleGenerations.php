<?php

namespace App\Console\Commands;

use App\Actions\ReconcileGeneration;
use App\Models\Generation;
use Illuminate\Console\Command;

class ReconcileStaleGenerations extends Command
{
    protected $signature = 'generations:reconcile';

    protected $description = 'Reconcile stale Pixelforge generations and uncertain submissions';

    public function handle(ReconcileGeneration $reconcileGeneration): int
    {
        $generationIds = Generation::query()
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNotNull('next_attempt_at')
                        ->where('next_attempt_at', '<=', now());
                })->orWhere(function ($query): void {
                    $query->whereNull('next_attempt_at')
                        ->where('updated_at', '<=', now()->subMinutes(2))
                        ->where(function ($query): void {
                            $query->whereNull('reconciliation_attempted_at')
                                ->orWhere('reconciliation_attempted_at', '<=', now()->subMinutes(2));
                        });
                });
            })
            ->active()
            ->orderBy('updated_at')
            ->limit(25)
            ->pluck('id');

        foreach ($generationIds as $generationId) {
            $reconcileGeneration->execute($generationId);
        }

        $this->components->info("Reconciled {$generationIds->count()} stale generation(s).");

        return self::SUCCESS;
    }
}
