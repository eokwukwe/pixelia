<?php

namespace App\Actions;

use App\Models\CreditAccount;
use App\Models\CreditLedgerEntry;
use App\Models\User;
use App\Services\CreditAmount;
use Illuminate\Support\Facades\DB;

class AddDemoCredits
{
    public function __construct(private readonly CreditAmount $amounts) {}

    public function execute(User $user, int $dollars, string $idempotencyKey): CreditAccount
    {
        return DB::transaction(function () use ($user, $dollars, $idempotencyKey): CreditAccount {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $creditAccount = CreditAccount::query()->firstOrCreate(['user_id' => $user->id]);
            $creditAccount = CreditAccount::query()->lockForUpdate()->findOrFail($creditAccount->id);

            $topUpAlreadyApplied = CreditLedgerEntry::query()
                ->where('idempotency_key', $idempotencyKey)
                ->exists();

            if ($topUpAlreadyApplied) {
                return $creditAccount;
            }

            $topUpSubunits = $this->amounts->toSubunits((string) $dollars);
            $creditAccount->balance_subunits += $topUpSubunits;
            $creditAccount->save();

            CreditLedgerEntry::query()->create([
                'credit_account_id' => $creditAccount->id,
                'generation_id' => null,
                'entry_type' => 'demo_top_up',
                'idempotency_key' => $idempotencyKey,
                'balance_change_subunits' => $topUpSubunits,
                'reserved_change_subunits' => 0,
                'balance_after_subunits' => $creditAccount->balance_subunits,
                'reserved_after_subunits' => $creditAccount->reserved_subunits,
            ]);

            return $creditAccount;
        });
    }
}
