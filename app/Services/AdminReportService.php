<?php

namespace App\Services;

use App\Services\Pixelforge\PixelforgeClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

final class AdminReportService
{
    public function __construct(
        private readonly CreditAmount $creditAmount,
        private readonly PixelforgeClient $pixelforge,
    ) {}

    /**
     * @return array{
     *     totals: array{user_charges: string, provider_costs: string, profit: string},
     *     rows: LengthAwarePaginator,
     *     reconciliation: array{available: bool, message: string|null, days: list<array{date: string, local_cost: string, provider_cost: string, difference: string}>}
     * }
     */
    public function build(CarbonImmutable $startOfRange, CarbonImmutable $endOfRange): array
    {
        $startDate = $startOfRange->toDateString();
        $endDate = $endOfRange->toDateString();
        $dateExpression = $this->completedDateExpression();
        $completedGenerations = $this->completedGenerations($startOfRange, $endOfRange);

        $reportTotals = (clone $completedGenerations)
            ->selectRaw($this->subunitsAggregate('generations.actual_user_charge', 'user_charge_subunits'))
            ->selectRaw($this->subunitsAggregate('generations.actual_provider_cost', 'provider_cost_subunits'))
            ->first();

        $reportRows = (clone $completedGenerations)
            ->selectRaw("{$dateExpression} as completed_date")
            ->addSelect('users.id as user_id', 'users.name as user_name', 'users.email as user_email')
            ->selectRaw($this->subunitsAggregate('generations.actual_user_charge', 'user_charge_subunits'))
            ->selectRaw($this->subunitsAggregate('generations.actual_provider_cost', 'provider_cost_subunits'))
            ->groupByRaw("{$dateExpression}, users.id, users.name, users.email")
            ->orderByDesc('completed_date')
            ->orderBy('users.name')
            ->paginate(25)
            ->withQueryString();

        $localProviderCostsByDate = (clone $completedGenerations)
            ->selectRaw("{$dateExpression} as completed_date")
            ->selectRaw($this->subunitsAggregate('generations.actual_provider_cost', 'provider_cost_subunits'))
            ->groupByRaw($dateExpression)
            ->get()
            ->keyBy('completed_date');

        $totalUserCharges = (int) $reportTotals->user_charge_subunits;
        $totalProviderCosts = (int) $reportTotals->provider_cost_subunits;

        return [
            'totals' => [
                'user_charges' => $this->creditAmount->fromSubunits($totalUserCharges),
                'provider_costs' => $this->creditAmount->fromSubunits($totalProviderCosts),
                'profit' => $this->creditAmount->fromSubunits($totalUserCharges - $totalProviderCosts),
            ],
            'rows' => $reportRows,
            'reconciliation' => $this->reconcileProviderUsage(
                $localProviderCostsByDate,
                $startOfRange,
                $endOfRange,
                $startDate,
                $endDate,
            ),
        ];
    }

    private function completedDateExpression(): string
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? "DATE(generations.completed_at AT TIME ZONE 'UTC')"
            : 'DATE(generations.completed_at)';
    }

    private function completedGenerations(CarbonImmutable $startOfRange, CarbonImmutable $endOfRange): Builder
    {
        return DB::table('generations')
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->where('generations.provider_status', 'succeeded')
            ->whereNotNull('generations.completed_at')
            ->where('generations.completed_at', '>=', $startOfRange)
            ->where('generations.completed_at', '<', $endOfRange->addDay());
    }

    private function subunitsAggregate(string $column, string $alias): string
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            return "CAST(COALESCE(SUM({$column}), 0) * 10000000000 AS BIGINT) as {$alias}";
        }

        return "CAST(COALESCE(SUM(ROUND({$column} * 10000000000)), 0) AS INTEGER) as {$alias}";
    }

    /** @return array{available: bool, message: string|null, days: list<array{date: string, local_cost: string, provider_cost: string, difference: string}>} */
    private function reconcileProviderUsage(
        Collection $localProviderCostsByDate,
        CarbonImmutable $startOfRange,
        CarbonImmutable $endOfRange,
        string $startDate,
        string $endDate,
    ): array {
        try {
            $providerUsageResponse = $this->pixelforge->usage($startDate, $endDate);
            $providerUsageByDate = $this->providerDailyUsage($providerUsageResponse, $startDate, $endDate);
            $days = [];
            $numberOfDays = (int) $startOfRange->diffInDays($endOfRange);

            for ($offset = $numberOfDays; $offset >= 0; $offset--) {
                $date = $endOfRange->subDays($offset)->toDateString();
                $localProviderCostRow = $localProviderCostsByDate->get($date);
                $localProviderCostSubunits = (int) ($localProviderCostRow->provider_cost_subunits ?? 0);
                $providerDailyUsage = $providerUsageByDate[$date];
                $providerCostSubunits = $this->creditAmount->toSubunits($providerDailyUsage['cost_usd']);

                $days[] = [
                    'date' => $date,
                    'local_cost' => $this->creditAmount->fromSubunits($localProviderCostSubunits),
                    'provider_cost' => $this->creditAmount->fromSubunits($providerCostSubunits),
                    'difference' => $this->creditAmount->fromSubunits($localProviderCostSubunits - $providerCostSubunits),
                ];
            }

            return [
                'available' => true,
                'message' => null,
                'days' => $days,
            ];
        } catch (ConnectionException|RequestException|InvalidArgumentException|LogicException|UnexpectedValueException $exception) {
            Log::warning('Pixelforge usage reconciliation is unavailable.', [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'exception' => $exception::class,
            ]);

            return [
                'available' => false,
                'message' => 'Pixelforge usage could not be loaded. The local report is still available.',
                'days' => [],
            ];
        }
    }

    /** @param array<string, mixed> $usageResponse @return array<string, array{cost_usd: string}> */
    private function providerDailyUsage(array $usageResponse, string $startDate, string $endDate): array
    {
        $dailyUsageRows = $usageResponse['data'] ?? null;

        if (! is_array($dailyUsageRows)) {
            throw new UnexpectedValueException('Pixelforge usage response is missing daily data.');
        }

        $usageByDate = [];

        foreach ($dailyUsageRows as $dailyUsageRow) {
            if (
                ! is_array($dailyUsageRow) ||
                ! is_string($dailyUsageRow['date'] ?? null) ||
                ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dailyUsageRow['date']) ||
                $dailyUsageRow['date'] < $startDate || $dailyUsageRow['date'] > $endDate ||
                ! is_string($dailyUsageRow['cost_usd'] ?? null) ||
                ! preg_match('/^\d+\.\d{9}$/D', $dailyUsageRow['cost_usd']) ||
                array_key_exists($dailyUsageRow['date'], $usageByDate)
            ) {
                throw new UnexpectedValueException('Pixelforge usage response contains an invalid daily row.');
            }

            $usageByDate[$dailyUsageRow['date']] = [
                'cost_usd' => $dailyUsageRow['cost_usd'],
            ];
        }

        $firstRequestedDay = CarbonImmutable::parse($startDate, 'UTC');
        $requestedDayCount = (int) $firstRequestedDay->diffInDays(CarbonImmutable::parse($endDate, 'UTC'));

        for ($offset = 0; $offset <= $requestedDayCount; $offset++) {
            $requestedDate = $firstRequestedDay->addDays($offset)->toDateString();

            if (! array_key_exists($requestedDate, $usageByDate)) {
                throw new UnexpectedValueException('Pixelforge usage response is missing a requested day.');
            }
        }

        return $usageByDate;
    }
}
