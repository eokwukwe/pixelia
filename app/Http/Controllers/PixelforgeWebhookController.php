<?php

namespace App\Http\Controllers;

use App\Actions\HandlePixelforgeWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use JsonException;

class PixelforgeWebhookController
{
    public function __construct(private readonly HandlePixelforgeWebhook $handleWebhook) {}

    public function __invoke(Request $request): Response
    {
        $rawBody = $request->getContent();

        abort_unless($this->hasValidSignature($request, $rawBody), 400, 'Invalid Pixelforge signature.');

        try {
            $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400, 'Invalid Pixelforge event payload.');
        }

        abort_unless(is_array($event) && ! array_is_list($event), 400, 'Invalid Pixelforge event payload.');

        try {
            $this->handleWebhook->execute($event);
        } catch (InvalidArgumentException $exception) {
            abort(400, $exception->getMessage());
        }

        return response()->noContent();
    }

    private function hasValidSignature(Request $request, string $rawBody): bool
    {
        $secret = config('services.pixelforge.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            abort(503, 'Pixelforge webhook secret is not configured.');
        }

        $parts = [];

        foreach (explode(',', (string) $request->header('Pixelforge-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === '' || $value === '' || array_key_exists($key, $parts)) {
                return false;
            }

            $parts[$key] = $value;
        }

        $timestamp = $parts['t'] ?? null;
        $signature = $parts['v1'] ?? null;

        if (
            ! is_string($timestamp) || ! preg_match('/^\d+$/D', $timestamp) ||
            ! is_string($signature) || ! preg_match('/^[a-f0-9]{64}$/D', $signature)
        ) {
            return false;
        }

        $timestampValue = filter_var($timestamp, FILTER_VALIDATE_INT);

        if ($timestampValue === false || abs(time() - $timestampValue) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        return hash_equals($expected, $signature);
    }
}
