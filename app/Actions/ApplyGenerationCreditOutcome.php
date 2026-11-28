<?php

namespace App\Actions;

use App\Enums\GenerationSubmissionState;
use App\Enums\PixelforgeGenerationStatus;
use App\Models\CreditAccount;
use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditAmount;
use Illuminate\Support\Facades\DB;

class ApplyGenerationCreditOutcome
{
    public function __construct(private readonly CreditAmount $amounts) {}

    public function execute(Generation $generation): void
    {
        DB::transaction(function () use ($generation): void {
            $lockedGeneration = Generation::query()->lockForUpdate()->find($generation->id);

            if (! $lockedGeneration) {
                return;
            }

            $generationSucceeded = $lockedGeneration->provider_status === PixelforgeGenerationStatus::Succeeded;
            $generationFailed = $lockedGeneration->provider_status === PixelforgeGenerationStatus::Failed
                || $lockedGeneration->submission_state === GenerationSubmissionState::Rejected;

            if (! $generationSucceeded && ! $generationFailed) {
                return;
            }

            $user = User::query()->lockForUpdate()->findOrFail($lockedGeneration->user_id);
            $creditAccount = CreditAccount::query()->firstOrCreate(['user_id' => $user->id]);
            $creditAccount = CreditAccount::query()->lockForUpdate()->findOrFail($creditAccount->id);
            $outstandingReservationSubunits = max(0, (int) CreditLedgerEntry::query()
                ->where('generation_id', $lockedGeneration->id)
                ->sum('reserved_change_subunits'));

            if ($generationSucceeded) {
                $chargeAlreadyRecorded = CreditLedgerEntry::query()
                    ->where('generation_id', $lockedGeneration->id)
                    ->where('entry_type', 'generation_charge')
                    ->exists();

                if (! $chargeAlreadyRecorded) {
                    $chargeSubunits = $this->amounts->toSubunits((string) $lockedGeneration->actual_user_charge);
                    $creditAccount->balance_subunits -= $chargeSubunits;
                    $creditAccount->reserved_subunits -= $outstandingReservationSubunits;
                    $creditAccount->save();

                    CreditLedgerEntry::query()->create([
                        'credit_account_id' => $creditAccount->id,
                        'generation_id' => $lockedGeneration->id,
                        'entry_type' => 'generation_charge',
                        'idempotency_key' => 'generation:'.$lockedGeneration->id.':charge',
                        'balance_change_subunits' => -$chargeSubunits,
                        'reserved_change_subunits' => -$outstandingReservationSubunits,
                        'balance_after_subunits' => $creditAccount->balance_subunits,
                        'reserved_after_subunits' => $creditAccount->reserved_subunits,
                    ]);

                    return;
                }
            }

            if ($generationFailed && $outstandingReservationSubunits > 0) {
                $reservationReleaseAlreadyRecorded = CreditLedgerEntry::query()
                    ->where('generation_id', $lockedGeneration->id)
                    ->where('entry_type', 'reservation_release')
                    ->exists();

                if ($reservationReleaseAlreadyRecorded) {
                    return;
                }

                $creditAccount->reserved_subunits -= $outstandingReservationSubunits;
                $creditAccount->save();

                CreditLedgerEntry::query()->create([
                    'credit_account_id' => $creditAccount->id,
                    'generation_id' => $lockedGeneration->id,
                    'entry_type' => 'reservation_release',
                    'idempotency_key' => 'generation:'.$lockedGeneration->id.':release',
                    'balance_change_subunits' => 0,
                    'reserved_change_subunits' => -$outstandingReservationSubunits,
                    'balance_after_subunits' => $creditAccount->balance_subunits,
                    'reserved_after_subunits' => $creditAccount->reserved_subunits,
                ]);
            }
        });
    }
}
