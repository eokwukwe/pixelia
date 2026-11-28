<?php

namespace App\Http\Controllers;

use App\Actions\AddDemoCredits;
use App\Http\Requests\StoreDemoCreditRequest;
use App\Http\Resources\CreditActivityResource;
use App\Services\CreditAmount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class CreditController extends Controller
{
    public function index(Request $request, CreditAmount $creditAmount): InertiaResponse
    {
        $user = $request->user();

        $creditAccount = $user->creditAccount;
        $balanceSubunits = $creditAccount?->balance_subunits ?? 0;
        $reservedSubunits = $creditAccount?->reserved_subunits ?? 0;
        $availableCreditSubunits = $balanceSubunits - $reservedSubunits;

        $creditSummary = [
            'balance' => $creditAmount->fromSubunits($balanceSubunits),
            'reserved' => $creditAmount->fromSubunits($reservedSubunits),
            'available' => $creditAmount->fromSubunits($availableCreditSubunits),
        ];

        $hasActiveGenerations = $user->generations()
            ->active()
            ->exists();

        $creditActivityEntries = $creditAccount?->entries()
            ->with('generation:id,prompt')
            ->latest('id')
            ->limit(20)
            ->get() ?? collect();

        return Inertia::render('Credits', [
            'hasActiveGenerations' => $hasActiveGenerations,
            'credits' => $creditSummary,
            'creditActivity' => CreditActivityResource::collection($creditActivityEntries),
        ]);
    }

    public function storeDemoTopUp(
        StoreDemoCreditRequest $request,
        AddDemoCredits $addDemoCredits
    ): RedirectResponse {
        $addDemoCredits->execute(
            $request->user(),
            (int) $request->validated('amount'),
            $request->validated('idempotency_key'),
        );

        return back();
    }
}
