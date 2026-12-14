<?php

namespace Tests\Unit;

use App\Models\Budget;
use App\Models\Vendor;
use App\Services\BudgetEvaluator;
use PHPUnit\Framework\TestCase;

class BudgetEvaluatorTest extends TestCase
{
    public function test_hard_block_compares_against_remaining_not_full_limit(): void
    {
        $evaluator = new BudgetEvaluator;

        // Limit = 1000, Committed = 400, Spent = 300 -> Remaining = 300
        // Requesting 350 is <= 1000 (full limit), but > 300 (remaining): MUST hard block!
        $result = $evaluator->evaluate(
            effectiveLimit: 1000.0,
            committed: 400.0,
            spent: 300.0,
            requestedUsd: 350.0,
            softThresholdPct: 80.0,
            hardThresholdPct: 100.0,
            enforcementMode: Budget::ENFORCEMENT_HARD_BLOCK
        );

        $this->assertSame(300.0, $result['remaining']);
        $this->assertTrue($result['hard_block']);
        $this->assertTrue($result['over_budget']);
        $this->assertSame('hard_block', $result['status']);
    }

    public function test_soft_warning_triggers_at_80_percent_without_blocking(): void
    {
        $evaluator = new BudgetEvaluator;

        // Limit = 1000, Used = 650, Requested = 200 -> Projected = 850 (85% >= 80%, <= 100%)
        $result = $evaluator->evaluate(
            effectiveLimit: 1000.0,
            committed: 400.0,
            spent: 250.0,
            requestedUsd: 200.0,
            softThresholdPct: 80.0,
            hardThresholdPct: 100.0,
            enforcementMode: Budget::ENFORCEMENT_HARD_BLOCK
        );

        $this->assertFalse($result['hard_block']);
        $this->assertFalse($result['over_budget']);
        $this->assertTrue($result['soft_warning']);
        $this->assertSame(85.0, $result['projected_utilization_pct']);
        $this->assertSame('soft_warning', $result['status']);
    }

    public function test_warn_only_mode_allows_over_budget_without_hard_block(): void
    {
        $evaluator = new BudgetEvaluator;

        $result = $evaluator->evaluate(
            effectiveLimit: 1000.0,
            committed: 800.0,
            spent: 100.0,
            requestedUsd: 250.0,
            softThresholdPct: 80.0,
            hardThresholdPct: 100.0,
            enforcementMode: Budget::ENFORCEMENT_WARN_ONLY
        );

        $this->assertFalse($result['hard_block']);
        $this->assertTrue($result['over_budget']);
        $this->assertTrue($result['soft_warning']);
        $this->assertSame('over_budget', $result['status']);
    }

    public function test_effective_limit_combines_allocated_rollover_and_reallocations(): void
    {
        $budget = new Budget([
            'allocated_amount' => 5000,
            'rollover_amount' => 750,
            'reallocated_in' => 500,
            'reallocated_out' => 250,
        ]);

        $this->assertSame(6000.0, $budget->effectiveLimit());
    }

    public function test_vendor_tax_id_normalization_strips_formatting(): void
    {
        $this->assertSame('012345678901000', Vendor::normalizeTaxId('01.234.567.8-901.000'));
        $this->assertSame('NPWP12345', Vendor::normalizeTaxId(' npwp-12345 '));
        $this->assertNull(Vendor::normalizeTaxId('N/A'));
        $this->assertNull(Vendor::normalizeTaxId(''));
    }
}
