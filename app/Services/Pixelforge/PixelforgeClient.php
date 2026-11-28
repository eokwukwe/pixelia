<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

final class PixelforgeClient
{
    /** @return array<string, mixed> */
    public function pricing(): array
    {
        return Cache::remember('pixelforge.pricing', now()->addMinutes(5), function (): array {
            return $this->json($this->request()->get('pricing')->throw());
        });
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createGeneration(array $payload, string $idempotencyKey): array
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 255) {
            throw new InvalidArgumentException('Pixelforge idempotency keys must contain between one and 255 characters.');
        }

        return $this->json(
            $this->authenticatedRequest()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post('generations', $payload)
                ->throw(),
        );
    }

    /** @return array<string, mixed> */
    public function generation(string $id): array
    {
        if (! preg_match('/^gen_[A-Za-z0-9]+$/D', $id)) {
            throw new InvalidArgumentException('Pixelforge generation ID is invalid.');
        }

        return $this->json(
            $this->authenticatedRequest()
                ->get('generations/'.rawurlencode($id))
                ->throw(),
        );
    }

    /** @return array<string, mixed> */
    public function usage(string $startDate, string $endDate): array
    {
        $cacheKey = 'pixelforge.usage.'.hash('sha256', $startDate.'|'.$endDate);

        return Cache::remember($cacheKey, now()->addMinute(), fn (): array => $this->json(
            $this->authenticatedRequest()
                ->get('usage', ['start_date' => $startDate, 'end_date' => $endDate])
                ->throw(),
        ));
    }

    private function authenticatedRequest(): PendingRequest
    {
        $apiKey = config('services.pixelforge.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            throw new LogicException('PIXELFORGE_API_KEY is not configured.');
        }

        return $this->request()->withToken($apiKey);
    }

    private function request(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.pixelforge.base_url'), '/');

        if ($baseUrl === '') {
            throw new LogicException('PIXELFORGE_BASE_URL is not configured.');
        }

        return Http::baseUrl($baseUrl.'/')
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = $response->json();

        if (! is_array($data)) {
            throw new UnexpectedValueException('Pixelforge returned an invalid JSON object.');
        }

        return $data;
    }
}
