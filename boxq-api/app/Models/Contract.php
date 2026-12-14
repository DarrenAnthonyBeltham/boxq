<?php

namespace App\Models;

use Carbon\Carbon;
use MongoDB\Laravel\Eloquent\Model;

class Contract extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRING = 'expiring';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_TERMINATED = 'terminated';

    public const TYPES = ['msa', 'rate_card', 'blanket_po'];

    protected $connection = 'mongodb';

    protected $collection = 'contracts';

    protected $fillable = [
        'contract_number',
        'vendor_id',
        'vendor_name',
        'title',
        'type',
        'status',
        'starts_at',
        'ends_at',
        'auto_renew',
        'currency',
        'committed_spend_cap',
        'utilized_spend',
        'enforce_prices',
        'notes',
        'agreed_prices',
        'created_by',
    ];

    protected $casts = [
        'auto_renew' => 'boolean',
        'enforce_prices' => 'boolean',
        'committed_spend_cap' => 'float',
        'utilized_spend' => 'float',
        'starts_at' => 'date',
        'ends_at' => 'date',
    ];

    public function isActiveOn(?Carbon $date = null): bool
    {
        if (! in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_EXPIRING], true)) {
            return false;
        }

        $target = ($date ? $date->copy() : now())->startOfDay();

        if ($this->starts_at && $target->lt($this->starts_at->copy()->startOfDay())) {
            return false;
        }

        if ($this->ends_at && $target->gt($this->ends_at->copy()->endOfDay())) {
            return false;
        }

        return true;
    }

    /**
     * Find a matching agreed price line by SKU or normalized product name and quantity tier.
     *
     * @return array<string, mixed>|null
     */
    public function findAgreedPrice(?string $sku, ?string $productName, float $qty = 1.0): ?array
    {
        $normSku = $sku ? strtoupper(trim($sku)) : '';
        $normName = $productName ? strtolower(trim((string) preg_replace('/\s+/', ' ', $productName))) : '';

        foreach ((array) ($this->agreed_prices ?? []) as $line) {
            $lineSku = ! empty($line['sku']) ? strtoupper(trim((string) $line['sku'])) : '';
            $lineName = ! empty($line['product_name'])
                ? strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $line['product_name'])))
                : '';

            $matched = ($normSku !== '' && $lineSku !== '' && $normSku === $lineSku)
                || ($normName !== '' && $lineName !== '' && $normName === $lineName);

            if (! $matched) {
                continue;
            }

            $minQty = isset($line['min_qty']) && $line['min_qty'] !== '' ? (float) $line['min_qty'] : 0.0;
            $maxQty = isset($line['max_qty']) && $line['max_qty'] !== '' ? (float) $line['max_qty'] : null;

            if ($qty < $minQty) {
                continue;
            }
            if ($maxQty !== null && $qty > $maxQty) {
                continue;
            }

            return $line;
        }

        return null;
    }
}
