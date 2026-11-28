<?php

namespace App\Http\Controllers;

use App\Actions\CreateGeneration;
use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use App\Http\Requests\GenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Services\CreditAmount;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\PricingCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

class GenerationController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $user = $request->user();

        $hasActiveGenerations = $user->generations()
            ->active()
            ->exists();

        $statusFilter = $request->query('status', 'all');
        $validStatusFilters = ['all', 'queued', 'processing', 'succeeded', 'failed'];

        if (! is_string($statusFilter) || ! in_array($statusFilter, $validStatusFilters, true)) {
            $statusFilter = 'all';
        }

        $generations = $user->generations();

        if ($statusFilter === 'queued') {
            $generations->where(function (Builder $query): void {
                $query->where('provider_status', PixelforgeGenerationStatus::Queued->value)
                    ->orWhere('submission_state', GenerationSubmissionState::Pending->value);
            });
        } elseif ($statusFilter === 'processing') {
            $generations->where('provider_status', PixelforgeGenerationStatus::Processing->value);
        } elseif ($statusFilter === 'succeeded') {
            $generations->where('provider_status', PixelforgeGenerationStatus::Succeeded->value);
        } elseif ($statusFilter === 'failed') {
            $generations->where(function (Builder $query): void {
                $query->where('provider_status', PixelforgeGenerationStatus::Failed->value)
                    ->orWhere('submission_state', GenerationSubmissionState::Rejected->value);
            });
        }

        $generationPaginator = $generations
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Dashboard', [
            'generations' => GenerationResource::collection($generationPaginator),
            'hasActiveGenerations' => $hasActiveGenerations,
            'statusFilter' => $statusFilter,
        ]);
    }

    public function create(Request $request, CreditAmount $creditAmount): InertiaResponse
    {
        $creditAccount = $request->user()->creditAccount;

        $availableCreditSubunits = ($creditAccount?->balance_subunits ?? 0) - ($creditAccount?->reserved_subunits ?? 0);

        $availableCredits = $creditAmount->fromSubunits($availableCreditSubunits);

        return Inertia::render('generations/Create', [
            'availableCredits' => $availableCredits,
        ]);
    }

    public function estimate(
        GenerationRequest $request,
        PixelforgeClient $pixelforge,
        PricingCalculator $calculator
    ): JsonResponse {
        $validatedInput = $request->validated();

        try {
            $estimate = $calculator->estimate(
                $validatedInput['prompt'],
                count($validatedInput['reference_images'] ?? []),
                $validatedInput['size'],
                $validatedInput['quality'],
                $pixelforge->pricing(),
            );
        } catch (ConnectionException|RequestException|InvalidArgumentException|LogicException|UnexpectedValueException $exception) {
            Log::warning('Pixelforge pricing is unavailable for a generation estimate.', [
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Pricing is temporarily unavailable. Please try again shortly.'], 503);
        }

        return response()->json($estimate);
    }

    public function store(GenerationRequest $request, CreateGeneration $createGeneration): RedirectResponse
    {
        try {
            $generation = $createGeneration->execute($request->user(), $request->validated());
        } catch (ConnectionException|RequestException|InvalidArgumentException|LogicException|UnexpectedValueException $exception) {
            Log::warning('Pixelforge pricing is unavailable for a generation submission.', [
                'user_id' => $request->user()->id,
                'exception' => $exception::class,
            ]);

            return back()->withErrors([
                'pricing' => 'Pricing is temporarily unavailable. Your credits were not reserved. Please try again shortly.',
            ]);
        }

        if ($generation->submission_state === GenerationSubmissionState::Rejected) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $generation->failure_message ?? 'Pixelforge rejected this generation.',
            ]);
        } elseif ($generation->submission_state === GenerationSubmissionState::OutcomeUnknown) {
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => 'We are checking Pixelforge for your generation. Please do not submit it again yet.',
            ]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Generation submitted.']);
        }

        return to_route('dashboard');
    }
}
