<?php

namespace Tests\Unit;

use App\Models\Contract;
use App\Models\Vendor;
use App\Services\ContractPricingService;
use App\Services\RfqComparisonEvaluator;
use App\Services\VendorComplianceEvaluator;
use App\Services\VendorScorecardCalculator;
use Carbon\Carbon;
use Tests\TestCase;

class VendorAndSourcingTest extends TestCase
{
    public function test_vendor_compliance_evaluator_handles_compliant_expiring_incomplete_and_expired(): void
    {
        $eval = new VendorComplianceEvaluator;
        $asOf = Carbon::create(2026, 12, 14);

        // Incomplete (only NPWP)
        $incomplete = $eval->evaluate([
            ['type' => 'npwp', 'status' => 'verified'],
        ], $asOf);
        $this->assertSame(Vendor::COMPLIANCE_INCOMPLETE, $incomplete['compliance_status']);
        $this->assertContains('siup_or_nib', $incomplete['missing_required']);
        $this->assertContains('bank_letter', $incomplete['missing_required']);

        // Expiring soon (SIUP expires in 10 days)
        $expiring = $eval->evaluate([
            ['type' => 'npwp', 'status' => 'verified'],
            ['type' => 'siup', 'status' => 'verified', 'expires_at' => '2026-12-24'],
            ['type' => 'bank_letter', 'status' => 'verified'],
        ], $asOf);
        $this->assertSame(Vendor::COMPLIANCE_EXPIRING_SOON, $expiring['compliance_status']);
        $this->assertCount(1, $expiring['expiring_soon_documents']);

        // Non-compliant (expired NIB)
        $expired = $eval->evaluate([
            ['type' => 'npwp', 'status' => 'verified'],
            ['type' => 'nib', 'status' => 'verified', 'expires_at' => '2026-12-01'],
            ['type' => 'bank_letter', 'status' => 'verified'],
        ], $asOf);
        $this->assertSame(Vendor::COMPLIANCE_NON_COMPLIANT, $expired['compliance_status']);
        $this->assertCount(1, $expired['expired_documents']);

        // Fully compliant
        $compliant = $eval->evaluate([
            ['type' => 'npwp', 'status' => 'verified'],
            ['type' => 'nib', 'status' => 'verified', 'expires_at' => '2027-06-01'],
            ['type' => 'bank_letter', 'status' => 'verified'],
        ], $asOf);
        $this->assertSame(Vendor::COMPLIANCE_COMPLIANT, $compliant['compliance_status']);
    }

    public function test_vendor_scorecard_calculator_ranks_high_vs_low_performers(): void
    {
        $calc = new VendorScorecardCalculator;

        $strong = $calc->calculate([
            'total_pos' => 20,
            'otif_pos' => 19,
            'accepted_qty' => 98,
            'total_received_qty' => 100,
            'avg_price_variance_pct' => 0.5,
            'avg_response_hours' => 12,
            'dispute_count' => 0,
        ]);

        $this->assertSame('A', $strong['grade']);
        $this->assertGreaterThan(95.0, $strong['overall_score']);

        $weak = $calc->calculate([
            'total_pos' => 10,
            'otif_pos' => 5,
            'accepted_qty' => 75,
            'total_received_qty' => 100,
            'avg_price_variance_pct' => 8.0,
            'avg_response_hours' => 72,
            'dispute_count' => 3,
        ]);

        $this->assertSame('D', $weak['grade']);
        $this->assertLessThan(70.0, $weak['overall_score']);
    }

    public function test_rfq_comparison_evaluator_ranks_quotes_and_computes_savings(): void
    {
        $comp = new RfqComparisonEvaluator;

        $rfqItems = [
            ['line_id' => 'line_0', 'name' => 'MacBook Pro', 'qty' => 10, 'baseline_unit_price' => 2000.0],
        ];

        $quotes = [
            [
                'id' => 'q1',
                'vendor_id' => 'v1',
                'vendor_name' => 'Alpha Corp',
                'total_amount' => 18500.0,
                'lead_time_days' => 10,
                'vendor_quality_score' => 90.0,
                'items' => [['rfq_line_id' => 'line_0', 'qty' => 10, 'unit_price' => 1850.0]],
            ],
            [
                'id' => 'q2',
                'vendor_id' => 'v2',
                'vendor_name' => 'Beta Supply',
                'total_amount' => 17000.0,
                'lead_time_days' => 5,
                'vendor_quality_score' => 92.0,
                'items' => [['rfq_line_id' => 'line_0', 'qty' => 10, 'unit_price' => 1700.0]],
            ],
        ];

        $result = $comp->compare($rfqItems, $quotes);

        $this->assertSame(20000.0, $result['baseline_total']);
        $this->assertSame(17000.0, $result['lowest_quote_total']);
        $this->assertSame(3000.0, $result['potential_savings']);
        $this->assertSame('v2', $result['ranked_quotes'][0]['vendor_id']);
        $this->assertTrue($result['ranked_quotes'][0]['is_lowest_price']);
        $this->assertSame(15.0, $result['ranked_quotes'][0]['savings_pct']);
    }

    public function test_contract_pricing_enforces_agreed_rates_and_flags_violations(): void
    {
        $service = new ContractPricingService;

        $activeContract = new Contract([
            'contract_number' => 'CTR-2026-0001',
            'vendor_id' => 'v1',
            'vendor_name' => 'Acme Tech',
            'status' => Contract::STATUS_ACTIVE,
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->addMonths(6),
            'enforce_prices' => true,
            'agreed_prices' => [
                [
                    'sku' => 'LAP-01',
                    'product_name' => 'ThinkPad X1',
                    'agreed_unit_price' => 1500.0,
                    'baseline_unit_price' => 1800.0,
                    'min_qty' => 1,
                ],
            ],
        ]);

        $eval = $service->evaluateItems(
            [['sku' => 'LAP-01', 'name' => 'ThinkPad X1', 'qty' => 4, 'price' => 1650.0]],
            null,
            [$activeContract]
        );

        $this->assertTrue($eval['has_violations']);
        $this->assertSame(1200.0, $eval['total_potential_savings']);
        $this->assertTrue($eval['lines'][0]['violation']);

        $blockedVendor = new Vendor(['status' => Vendor::STATUS_BLOCKED, 'is_active' => false]);
        $this->assertFalse($blockedVendor->canReceivePurchaseOrder());
    }
}
