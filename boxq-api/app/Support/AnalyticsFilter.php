<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\UTCDateTime;
use Throwable;

class AnalyticsFilter
{
    public const BASIS_APPROVED = 'approved';

    public const BASIS_PO = 'po';

    public const BASIS_PAID = 'paid';

    public const BASIS_CREATED = 'created';

    /**
     * @param  array<int, string>  $departments
     * @param  array<int, string>  $vendors
     * @param  array<int, string>  $categories
     * @param  array<int, string>  $statuses
     * @param  array<int, string>  $currencies
     */
    public function __construct(
        public readonly Carbon $dateFrom,
        public readonly Carbon $dateTo,
        public readonly string $dateBasis = self::BASIS_APPROVED,
        public readonly string $compareMode = 'previous_period',
        public readonly array $departments = [],
        public readonly array $vendors = [],
        public readonly array $categories = [],
        public readonly array $statuses = [],
        public readonly array $currencies = [],
    ) {}

    public static function fromRequest(Request $request): self
    {
        $now = now();
        try {
            $dateFrom = $request->filled('date_from')
                ? Carbon::parse((string) $request->input('date_from'))->startOfDay()
                : $now->copy()->startOfMonth();
            $dateTo = $request->filled('date_to')
                ? Carbon::parse((string) $request->input('date_to'))->endOfDay()
                : $now->copy()->endOfDay();
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'date_from' => ['Invalid date_from or date_to format. Expected YYYY-MM-DD.'],
            ]);
        }

        if ($dateTo->lt($dateFrom)) {
            [$dateFrom, $dateTo] = [$dateTo->copy()->startOfDay(), $dateFrom->copy()->endOfDay()];
        }

        $basis = (string) $request->input('date_basis', self::BASIS_APPROVED);
        if (! in_array($basis, [self::BASIS_APPROVED, self::BASIS_PO, self::BASIS_PAID, self::BASIS_CREATED], true)) {
            $basis = self::BASIS_APPROVED;
        }

        $compareMode = (string) $request->input('compare_mode', 'previous_period');
        if (! in_array($compareMode, ['previous_period', 'previous_year', 'none'], true)) {
            $compareMode = 'previous_period';
        }

        return new self(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            dateBasis: $basis,
            compareMode: $compareMode,
            departments: self::parseList($request->input('departments') ?? $request->input('department')),
            vendors: self::parseList($request->input('vendors') ?? $request->input('vendor')),
            categories: self::parseList($request->input('categories') ?? $request->input('category')),
            statuses: self::parseList($request->input('statuses') ?? $request->input('status')),
            currencies: array_map('strtoupper', self::parseList($request->input('currencies') ?? $request->input('currency'))),
        );
    }

    /**
     * MongoDB $addFields expression computing the effective metric date field.
     *
     * @return array<string, mixed>
     */
    public function effectiveDateExpression(): array
    {
        return match ($this->dateBasis) {
            self::BASIS_PAID => ['$ifNull' => ['$paid_at', ['$ifNull' => ['$approved_at', '$created_at']]]],
            self::BASIS_PO => ['$ifNull' => ['$po_issued_at', ['$ifNull' => ['$approved_at', '$created_at']]]],
            self::BASIS_APPROVED => ['$ifNull' => ['$approved_at', '$created_at']],
            default => ['$ifNull' => ['$created_at', '$updated_at']],
        };
    }

    /**
     * Compute the comparison period window.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public function comparisonWindow(): ?array
    {
        if ($this->compareMode === 'none') {
            return null;
        }

        if ($this->compareMode === 'previous_year') {
            return [
                $this->dateFrom->copy()->subYear(),
                $this->dateTo->copy()->subYear(),
            ];
        }

        $spanDays = max(1, (int) $this->dateFrom->diffInDays($this->dateTo) + 1);

        return [
            $this->dateFrom->copy()->subDays($spanDays)->startOfDay(),
            $this->dateFrom->copy()->subDay()->endOfDay(),
        ];
    }

    /**
     * Build a MongoDB $match condition on `_metric_date` and dimension filters.
     *
     * @param  array<int, string>  $fallbackStatuses
     * @return array<string, mixed>
     */
    public function toMongoMatch(Carbon $from, Carbon $to, array $fallbackStatuses = []): array
    {
        $match = [
            'deleted_at' => null,
            '_metric_date' => [
                '$gte' => new UTCDateTime($from->getTimestampMs()),
                '$lte' => new UTCDateTime($to->getTimestampMs()),
            ],
        ];

        $effectiveStatuses = $this->statuses !== [] ? $this->statuses : $fallbackStatuses;
        if ($effectiveStatuses !== []) {
            $match['status'] = ['$in' => $effectiveStatuses];
        }
        if ($this->departments !== []) {
            $match['department'] = ['$in' => $this->departments];
        }
        if ($this->vendors !== []) {
            $match['vendor_account_name'] = ['$in' => $this->vendors];
        }
        if ($this->categories !== []) {
            $match['category'] = ['$in' => $this->categories];
        }
        if ($this->currencies !== []) {
            $match['currency'] = ['$in' => $this->currencies];
        }

        return $match;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date_from' => $this->dateFrom->toDateString(),
            'date_to' => $this->dateTo->toDateString(),
            'date_basis' => $this->dateBasis,
            'compare_mode' => $this->compareMode,
            'departments' => $this->departments,
            'vendors' => $this->vendors,
            'categories' => $this->categories,
            'statuses' => $this->statuses,
            'currencies' => $this->currencies,
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function parseList(mixed $input): array
    {
        if (is_array($input)) {
            return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $input), fn ($v) => $v !== ''));
        }

        if (is_string($input) && trim($input) !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $input)), fn ($v) => $v !== ''));
        }

        return [];
    }
}
