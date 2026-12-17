<?php

namespace App\Services;

use App\Mail\BudgetThresholdAlertMail;
use App\Models\Budget;
use App\Models\BudgetReservation;
use App\Models\BudgetTransfer;
use App\Models\Notification;
use App\Models\Requisition;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class BudgetService
{
    public function __construct(private readonly BudgetEvaluator $evaluator) {}

    public function periodKeyFor(string $periodType = Budget::PERIOD_MONTHLY, ?Carbon $at = null): string
    {
        $date = $at ? $at->copy() : now();

        return match ($periodType) {
            Budget::PERIOD_QUARTERLY => $date->year.'-Q'.$date->quarter,
            Budget::PERIOD_ANNUAL => (string) $date->year,
            default => $date->format('Y-m'),
        };
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function periodBounds(string $periodType = Budget::PERIOD_MONTHLY, ?string $periodKey = null): array
    {
        $key = $periodKey ?: $this->periodKeyFor($periodType);

        if ($periodType === Budget::PERIOD_ANNUAL && preg_match('/^(\d{4})$/', $key, $m)) {
            $start = Carbon::create((int) $m[1], 1, 1)->startOfDay();

            return [$start, $start->copy()->endOfYear()];
        }

        if ($periodType === Budget::PERIOD_QUARTERLY && preg_match('/^(\d{4})-Q([1-4])$/', $key, $m)) {
            $month = (((int) $m[2]) - 1) * 3 + 1;
            $start = Carbon::create((int) $m[1], $month, 1)->startOfDay();

            return [$start, $start->copy()->endOfQuarter()];
        }

        if (preg_match('/^(\d{4})-(\d{2})$/', $key, $m)) {
            $start = Carbon::create((int) $m[1], (int) $m[2], 1)->startOfDay();

            return [$start, $start->copy()->endOfMonth()];
        }

        $now = now();

        return [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()];
    }

    public function findApplicableBudget(
        string $department,
        ?string $category = null,
        ?string $periodKey = null,
        string $periodType = Budget::PERIOD_MONTHLY
    ): ?Budget {
        $resolvedPeriodKey = $periodKey ?: $this->periodKeyFor($periodType);

        if ($category !== null && $category !== '') {
            $specific = Budget::query()
                ->where('department', $department)
                ->where('category', $category)
                ->where('period_type', $periodType)
                ->where('period_key', $resolvedPeriodKey)
                ->first();

            if ($specific) {
                return $specific;
            }

            $specificLegacy = Budget::query()
                ->where('department', $department)
                ->where('category', $category)
                ->where(function ($q) use ($periodType) {
                    $q->where('period_type', $periodType)->orWhereNull('period_type');
                })
                ->whereNull('period_key')
                ->first();

            if ($specificLegacy) {
                return $specificLegacy;
            }
        }

        $periodDept = Budget::query()
            ->where('department', $department)
            ->whereNull('category')
            ->where('period_type', $periodType)
            ->where('period_key', $resolvedPeriodKey)
            ->first();

        if ($periodDept) {
            return $periodDept;
        }

        return Budget::query()
            ->where('department', $department)
            ->where(function ($q) {
                $q->whereNull('category')->orWhere('category', '');
            })
            ->where(function ($q) use ($periodType) {
                $q->where('period_type', $periodType)->orWhereNull('period_type');
            })
            ->where(function ($q) {
                $q->whereNull('period_key')->orWhere('period_key', '');
            })
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(
        string $department,
        ?string $category = null,
        ?string $periodKey = null,
        string $periodType = Budget::PERIOD_MONTHLY
    ): array {
        $budget = $this->findApplicableBudget($department, $category, $periodKey, $periodType);

        if (! $budget) {
            $eval = $this->evaluator->evaluate(0.0, 0.0, 0.0, 0.0);

            return [
                ...$eval,
                'budget_id' => null,
                'department' => $department,
                'category' => $category,
                'period_type' => $periodType,
                'period_key' => $periodKey ?: $this->periodKeyFor($periodType),
                'allocated_amount' => 0.0,
                'rollover_amount' => 0.0,
                'reallocated_in' => 0.0,
                'reallocated_out' => 0.0,
            ];
        }

        return $this->snapshotForBudget($budget);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshotForBudget(Budget $budget): array
    {
        $periodType = $budget->period_type ?: Budget::PERIOD_MONTHLY;
        $periodKey = $budget->period_key ?: $this->periodKeyFor($periodType);
        [$committed, $spent] = $this->calculateCommittedAndSpent($budget, $periodType, $periodKey);

        $eval = $this->evaluator->evaluate(
            $budget->effectiveLimit(),
            $committed,
            $spent,
            0.0,
            $budget->softThresholdPct(),
            $budget->hardThresholdPct(),
            $budget->enforcementMode()
        );

        return [
            ...$eval,
            'budget_id' => (string) $budget->getKey(),
            'department' => $budget->department,
            'category' => $budget->category,
            'period_type' => $periodType,
            'period_key' => $periodKey,
            'currency' => $budget->currency ?: 'USD',
            'allocated_amount' => $budget->baseAllocatedAmount(),
            'rollover_amount' => round((float) ($budget->rollover_amount ?? 0.0), 2),
            'reallocated_in' => round((float) ($budget->reallocated_in ?? 0.0), 2),
            'reallocated_out' => round((float) ($budget->reallocated_out ?? 0.0), 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function check(
        string $department,
        float $requestedUsd,
        ?string $category = null,
        ?string $periodKey = null,
        string $periodType = Budget::PERIOD_MONTHLY
    ): array {
        $budget = $this->findApplicableBudget($department, $category, $periodKey, $periodType);

        if (! $budget) {
            return $this->evaluator->evaluate(0.0, 0.0, 0.0, $requestedUsd);
        }

        $bPeriodType = $budget->period_type ?: Budget::PERIOD_MONTHLY;
        $bPeriodKey = $budget->period_key ?: $this->periodKeyFor($bPeriodType);
        [$committed, $spent] = $this->calculateCommittedAndSpent($budget, $bPeriodType, $bPeriodKey);

        $eval = $this->evaluator->evaluate(
            $budget->effectiveLimit(),
            $committed,
            $spent,
            $requestedUsd,
            $budget->softThresholdPct(),
            $budget->hardThresholdPct(),
            $budget->enforcementMode()
        );

        return [
            ...$eval,
            'budget_id' => (string) $budget->getKey(),
            'period_key' => $bPeriodKey,
        ];
    }

    public function reserve(Requisition $requisition): ?BudgetReservation
    {
        $budget = $this->findApplicableBudget(
            (string) $requisition->department,
            $requisition->category
        );

        if (! $budget) {
            return null;
        }

        $periodType = $budget->period_type ?: Budget::PERIOD_MONTHLY;
        $periodKey = $budget->period_key ?: $this->periodKeyFor($periodType);

        $reservation = BudgetReservation::updateOrCreate(
            ['requisition_id' => (string) $requisition->getKey()],
            [
                'budget_id' => (string) $budget->getKey(),
                'department' => (string) $requisition->department,
                'category' => $requisition->category ?: null,
                'period_key' => $periodKey,
                'amount_usd' => $requisition->baseAmountUsd(),
                'status' => BudgetReservation::STATUS_COMMITTED,
                'committed_at' => now(),
                'released_at' => null,
            ]
        );

        $this->checkAndNotifyThreshold($budget);

        return $reservation;
    }

    public function consume(Requisition $requisition): void
    {
        $reservation = BudgetReservation::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->first();

        if (! $reservation) {
            $reservation = $this->reserve($requisition);
        }

        if ($reservation) {
            $reservation->status = BudgetReservation::STATUS_CONSUMED;
            $reservation->consumed_at = now();
            $reservation->save();

            if ($budget = Budget::query()->find($reservation->budget_id)) {
                $this->checkAndNotifyThreshold($budget);
            }
        }
    }

    public function checkAndNotifyThreshold(Budget $budget): ?string
    {
        $snapshot = $this->snapshotForBudget($budget);
        if (($snapshot['limit'] ?? 0) <= 0) {
            return null;
        }

        $utilization = (float) ($snapshot['utilization_pct'] ?? 0);
        $level = null;

        if ($utilization >= $budget->hardThresholdPct() && ! $budget->hard_alert_sent_at) {
            $level = 'hard';
            $budget->hard_alert_sent_at = now();
            $budget->save();
        } elseif ($utilization >= $budget->softThresholdPct() && ! $budget->soft_alert_sent_at) {
            $level = 'soft';
            $budget->soft_alert_sent_at = now();
            $budget->save();
        }

        if ($level === null) {
            return null;
        }

        $scope = $budget->category ? "{$budget->department} / {$budget->category}" : (string) $budget->department;
        $title = $level === 'hard'
            ? "Budget Limit Reached: {$scope}"
            : "Budget Soft Threshold Alert: {$scope}";
        $message = "{$scope} ({$snapshot['period_key']}) reached {$utilization}% utilization (\$".number_format((float) $snapshot['remaining'], 2).' remaining).';

        $recipients = User::query()
            ->where('is_active', '!=', false)
            ->where(function ($q) use ($budget) {
                $q->whereIn('role', [User::ROLE_ADMIN, User::ROLE_FINANCE])
                    ->orWhere(function ($m) use ($budget) {
                        $m->where('role', User::ROLE_MANAGER)
                            ->where('department', $budget->department);
                    });
            })
            ->get();

        foreach ($recipients as $recipient) {
            Notification::create([
                'user_id' => (string) $recipient->getKey(),
                'title' => $title,
                'message' => $message,
                'type' => $level === 'hard' ? 'danger' : 'warning',
                'link' => '/admin/budgets',
                'is_read' => false,
            ]);

            if ($recipient->email) {
                try {
                    Mail::to($recipient->email)->queue(new BudgetThresholdAlertMail($budget, $level, $snapshot));
                } catch (Throwable $e) {
                    Log::warning('Failed to queue budget threshold alert email.', ['error' => $e->getMessage()]);
                }
            }
        }

        return $level;
    }

    public function release(Requisition $requisition): void
    {
        BudgetReservation::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', BudgetReservation::STATUS_COMMITTED)
            ->update([
                'status' => BudgetReservation::STATUS_RELEASED,
                'released_at' => now(),
            ]);
    }

    public function reallocate(Budget $from, Budget $to, float $amountUsd, User $actor, string $reason): BudgetTransfer
    {
        $amount = round($amountUsd, 2);

        if ($amount <= 0) {
            throw new DomainException('Reallocation amount must be greater than zero.');
        }

        if ((string) $from->getKey() === (string) $to->getKey()) {
            throw new DomainException('Source and destination budgets must be different.');
        }

        $ids = [(string) $from->getKey(), (string) $to->getKey()];
        sort($ids);

        return \Illuminate\Support\Facades\Cache::lock('boxq:budget:reallocate:'.implode(':', $ids), 15)->block(5, function () use ($from, $to, $amount, $actor, $reason) {
            $from->refresh();
            $to->refresh();

            $fromSnapshot = $this->snapshotForBudget($from);

            if ($amount > $fromSnapshot['remaining']) {
                throw new DomainException(
                    'Insufficient remaining budget to reallocate. Available: $'.number_format($fromSnapshot['remaining'], 2)
                );
            }

            $fromCurr = strtoupper((string) ($from->currency ?: 'USD'));
            $toCurr = strtoupper((string) ($to->currency ?: 'USD'));
            $fxRate = max(1.0, (float) config('boxq.currency.default_idr_rate', 15500));
            $creditAmount = match (true) {
                $fromCurr === $toCurr => $amount,
                $fromCurr === 'USD' && $toCurr === 'IDR' => round($amount * $fxRate, 2),
                $fromCurr === 'IDR' && $toCurr === 'USD' => round($amount / $fxRate, 2),
                default => $amount,
            };

            $from->reallocated_out = round((float) ($from->reallocated_out ?? 0.0) + $amount, 2);
            $from->save();

            $to->reallocated_in = round((float) ($to->reallocated_in ?? 0.0) + $creditAmount, 2);
            $to->save();

            return BudgetTransfer::create([
                'from_budget_id' => (string) $from->getKey(),
                'to_budget_id' => (string) $to->getKey(),
                'from_department' => $from->department,
                'to_department' => $to->department,
                'from_period_key' => $from->period_key,
                'to_period_key' => $to->period_key,
                'amount_usd' => $fromCurr === 'IDR' ? round($amount / $fxRate, 2) : $amount,
                'type' => BudgetTransfer::TYPE_REALLOCATION,
                'reason' => strip_tags($reason),
                'approved_by' => (string) $actor->getKey(),
                'approved_by_name' => $actor->name,
            ]);
        });
    }

    /**
     * Roll over unspent positive balance from one period to the next.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rolloverPeriod(
        string $fromPeriodKey,
        string $toPeriodKey,
        string $periodType,
        float $capPct,
        User $actor
    ): array {
        $capRatio = max(0.0, min(100.0, $capPct)) / 100.0;
        $sources = Budget::query()
            ->where('period_type', $periodType)
            ->where('period_key', $fromPeriodKey)
            ->get();

        $results = [];

        foreach ($sources as $source) {
            $alreadyRolled = BudgetTransfer::query()
                ->where('type', BudgetTransfer::TYPE_ROLLOVER)
                ->where('from_budget_id', (string) $source->getKey())
                ->where('from_period_key', $fromPeriodKey)
                ->where('to_period_key', $toPeriodKey)
                ->exists();

            if ($alreadyRolled) {
                continue;
            }

            $snapshot = $this->snapshotForBudget($source);
            $maxRollover = round($source->baseAllocatedAmount() * $capRatio, 2);
            $rollover = round(min($snapshot['remaining'], $maxRollover), 2);

            if ($rollover <= 0) {
                continue;
            }

            $target = Budget::query()
                ->where('department', $source->department)
                ->where('category', $source->category)
                ->where('period_type', $periodType)
                ->where('period_key', $toPeriodKey)
                ->first();

            if (! $target) {
                $target = Budget::create([
                    'department' => $source->department,
                    'category' => $source->category,
                    'period_type' => $periodType,
                    'period_key' => $toPeriodKey,
                    'currency' => $source->currency ?: 'USD',
                    'monthly_limit' => $source->baseAllocatedAmount(),
                    'allocated_amount' => $source->baseAllocatedAmount(),
                    'rollover_amount' => $rollover,
                    'reallocated_in' => 0,
                    'reallocated_out' => 0,
                    'soft_threshold_pct' => $source->softThresholdPct(),
                    'hard_threshold_pct' => $source->hardThresholdPct(),
                    'enforcement_mode' => $source->enforcementMode(),
                ]);
            } else {
                $target->rollover_amount = round((float) ($target->rollover_amount ?? 0.0) + $rollover, 2);
                $target->save();
            }

            BudgetTransfer::create([
                'from_budget_id' => (string) $source->getKey(),
                'to_budget_id' => (string) $target->getKey(),
                'from_department' => $source->department,
                'to_department' => $target->department,
                'from_period_key' => $fromPeriodKey,
                'to_period_key' => $toPeriodKey,
                'amount_usd' => $rollover,
                'type' => BudgetTransfer::TYPE_ROLLOVER,
                'reason' => "Period rollover {$fromPeriodKey} -> {$toPeriodKey} (cap {$capPct}%)",
                'approved_by' => (string) $actor->getKey(),
                'approved_by_name' => $actor->name,
            ]);

            $results[] = [
                'department' => $source->department,
                'category' => $source->category,
                'rolled_over_usd' => $rollover,
                'target_budget_id' => (string) $target->getKey(),
            ];
        }

        return $results;
    }

    public function spentThisMonth(string $department): float
    {
        $snapshot = $this->snapshot($department);

        return round((float) $snapshot['spent'] + (float) $snapshot['committed'], 2);
    }

    /**
     * Calculate committed (pending/approved/open) and actual spent (paid/reconciled) USD
     * combining explicit BudgetReservation records with any legacy unreserved requisitions.
     *
     * @return array{0: float, 1: float}
     */
    private function calculateCommittedAndSpent(Budget $budget, string $periodType, string $periodKey): array
    {
        [$start, $end] = $this->periodBounds($periodType, $periodKey);

        $reservations = BudgetReservation::query()
            ->where('budget_id', (string) $budget->getKey())
            ->where('period_key', $periodKey)
            ->whereIn('status', [BudgetReservation::STATUS_COMMITTED, BudgetReservation::STATUS_CONSUMED])
            ->get();

        $reservedReqIds = $reservations->pluck('requisition_id')->filter()->values()->all();
        $committed = (float) $reservations
            ->where('status', BudgetReservation::STATUS_COMMITTED)
            ->sum('amount_usd');
        $spent = (float) $reservations
            ->where('status', BudgetReservation::STATUS_CONSUMED)
            ->sum('amount_usd');

        // Exclude any requisition already reserved on ANY budget in this period to prevent dept/category double-counting
        $allPeriodReservedReqIds = BudgetReservation::query()
            ->where('period_key', $periodKey)
            ->whereIn('status', [BudgetReservation::STATUS_COMMITTED, BudgetReservation::STATUS_CONSUMED])
            ->pluck('requisition_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $excludeIds = array_values(array_unique(array_merge($reservedReqIds, $allPeriodReservedReqIds)));

        // Include legacy requisitions in the period that predate BudgetReservation records.
        $legacyQuery = Requisition::query()
            ->where('department', $budget->department)
            ->whereIn('status', array_merge(Requisition::COMMITTED_STATUSES, Requisition::ACTUAL_SPENT_STATUSES))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end);

        if ($budget->category) {
            $legacyQuery->where('category', $budget->category);
        }

        if ($excludeIds !== []) {
            $legacyQuery->whereNotIn('_id', $excludeIds);
        }

        $legacyReqs = $legacyQuery->get(['status', 'total_price', 'currency', 'exchange_rate', 'total_price_usd']);

        foreach ($legacyReqs as $req) {
            if (in_array($req->status, Requisition::ACTUAL_SPENT_STATUSES, true)) {
                $spent += $req->baseAmountUsd();
            } else {
                $committed += $req->baseAmountUsd();
            }
        }

        return [round($committed, 2), round($spent, 2)];
    }
}
