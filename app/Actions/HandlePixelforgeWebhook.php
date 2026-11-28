<?php

namespace App\Actions;

use App\Models\Generation;
use App\Models\PixelforgeEvent;
use App\Services\Pixelforge\PixelforgeGenerationStateMapper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class HandlePixelforgeWebhook
{
    public function __construct(
        private readonly PixelforgeGenerationStateMapper $stateMapper,
        private readonly ApplyGenerationCreditOutcome $applyCreditOutcome,
    ) {}

    /** @param array<string, mixed> $event */
    public function execute(array $event): void
    {
        $eventId = $event['id'] ?? null;
        $eventType = $event['type'] ?? null;

        if (! is_string($eventId) || $eventId === '' || ! is_string($eventType) || $eventType === '') {
            throw new InvalidArgumentException('Pixelforge event is missing its ID or type.');
        }

        $providerGeneration = data_get($event, 'data.object');

        if ($eventType === 'ping') {
            $providerGeneration = null;
        } elseif (str_starts_with($eventType, 'generation.') && ! is_array($providerGeneration)) {
            throw new InvalidArgumentException('Pixelforge generation event is missing its generation object.');
        }

        $providerGenerationId = is_array($providerGeneration) && is_string($providerGeneration['id'] ?? null)
            ? $providerGeneration['id']
            : null;

        DB::transaction(function () use ($eventId, $eventType, $providerGeneration, $providerGenerationId): void {
            $now = now();
            $insertedEventCount = DB::table('pixelforge_events')->insertOrIgnore([
                'event_id' => $eventId,
                'generation_id' => null,
                'pixelforge_generation_id' => $providerGenerationId,
                'event_type' => $eventType,
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (! is_array($providerGeneration)) {
                return;
            }

            $previouslyLinkedGenerationId = null;

            if ($insertedEventCount === 0) {
                $previouslyLinkedGenerationId = PixelforgeEvent::query()
                    ->where('event_id', $eventId)
                    ->value('generation_id');
            }

            if ($previouslyLinkedGenerationId !== null) {
                return;
            }

            $generation = $this->findGeneration($providerGeneration, $providerGenerationId);

            if (! $generation) {
                return;
            }

            PixelforgeEvent::query()
                ->where('event_id', $eventId)
                ->update(['generation_id' => $generation->id]);

            $generation->fill($this->stateMapper->attributes($generation, $providerGeneration));
            $generation->save();

            $this->applyCreditOutcome->execute($generation);
        });
    }

    /** @param array<string, mixed> $providerGeneration */
    private function findGeneration(array $providerGeneration, ?string $providerGenerationId): ?Generation
    {
        $localGenerationId = data_get($providerGeneration, 'metadata.local_generation_id')
            ?? data_get($providerGeneration, 'metadata.generation_id');

        if (! is_string($providerGenerationId) || $providerGenerationId === '') {
            throw new InvalidArgumentException('Pixelforge generation event is missing its generation ID.');
        }

        $localGenerationId = is_string($localGenerationId) && Str::isUuid($localGenerationId)
            ? $localGenerationId
            : null;

        return Generation::query()
            ->when(is_string($localGenerationId), fn ($query) => $query->whereKey($localGenerationId))
            ->when(
                is_string($providerGenerationId),
                fn ($query) => $query->orWhere('pixelforge_id', $providerGenerationId),
            )
            ->lockForUpdate()
            ->first();
    }
}
