<?php

namespace App\Actions;

use App\Models\CreditAccount;
use App\Models\CreditLedgerEntry;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReserveGenerationCredits
{
    public function __construct(private readonly CreditAmount $amounts) {}

    public function execute(User $user, Generation $generation, string $amount): void
    {
        $reservationSubunits = $this->amounts->toSubunits($amount);

        DB::transaction(function () use ($user, $generation, $reservationSubunits): void {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $creditAccount = CreditAccount::query()->firstOrCreate(['user_id' => $user->id]);
            $creditAccount = CreditAccount::query()->lockForUpdate()->findOrFail($creditAccount->id);
            $availableCreditSubunits = $creditAccount->balance_subunits - $creditAccount->reserved_subunits;

            if ($availableCreditSubunits < $reservationSubunits) {
                throw ValidationException::withMessages([
                    'credits' => 'Your available credits are too low for the maximum estimated charge. Add demo credits to continue.',
                ]);
            }

            $creditAccount->reserved_subunits += $reservationSubunits;
            $creditAccount->save();

            CreditLedgerEntry::query()->create([
                'credit_account_id' => $creditAccount->id,
                'generation_id' => $generation->id,
                'entry_type' => 'generation_reservation',
                'idempotency_key' => 'generation:'.$generation->id.':reservation',
                'balance_change_subunits' => 0,
                'reserved_change_subunits' => $reservationSubunits,
                'balance_after_subunits' => $creditAccount->balance_subunits,
                'reserved_after_subunits' => $creditAccount->reserved_subunits,
            ]);
        });
    }
}
