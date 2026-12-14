<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Services\ThreeWayMatchEvaluator;
use Tests\TestCase;

class ThreeWayMatchEvaluatorTest extends TestCase
{
    public function test_exact_three_way_match_returns_matched(): void
    {
        $evaluator = new ThreeWayMatchEvaluator;

        $poLines = [
            ['line_id' => 'line_0', 'name' => 'Laptop', 'qty' => 5, 'unit_price' => 1000.0],
        ];
        $grnAccepted = ['line_0' => 5.0];
        $invoiceLines = [
            ['po_line_id' => 'line_0', 'name' => 'Laptop', 'qty' => 5, 'unit_price' => 1000.0],
        ];

        $report = $evaluator->evaluate($poLines, $grnAccepted, $invoiceLines, 5000.0, 5000.0);

        $this->assertSame(Invoice::MATCH_MATCHED, $report['match_status']);
        $this->assertSame(0.0, $report['total_variance']);
        $this->assertSame('matched', $report['lines'][0]['status']);
    }

    public function test_price_within_tolerance_returns_matched_with_tolerance(): void
    {
        $evaluator = new ThreeWayMatchEvaluator;

        $poLines = [
            ['line_id' => 'line_0', 'name' => 'Monitor', 'qty' => 2, 'unit_price' => 500.0],
        ];
        $grnAccepted = ['line_0' => 2.0];
        // +1% unit price variance (within 2% default tolerance)
        $invoiceLines = [
            ['po_line_id' => 'line_0', 'name' => 'Monitor', 'qty' => 2, 'unit_price' => 505.0],
        ];

        $report = $evaluator->evaluate($poLines, $grnAccepted, $invoiceLines, 1000.0, 1010.0, [
            'price_tolerance_pct' => 2.0,
            'qty_tolerance_pct' => 0.0,
            'amount_tolerance' => 20.0,
        ]);

        $this->assertSame(Invoice::MATCH_TOLERANCE, $report['match_status']);
        $this->assertSame('tolerance', $report['lines'][0]['status']);
    }

    public function test_invoiced_qty_exceeding_grn_accepted_qty_triggers_exception(): void
    {
        $evaluator = new ThreeWayMatchEvaluator;

        $poLines = [
            ['line_id' => 'line_0', 'name' => 'Chair', 'qty' => 10, 'unit_price' => 200.0],
        ];
        // Partial GRN accepted only 6 (4 still open or damaged)
        $grnAccepted = ['line_0' => 6.0];
        $invoiceLines = [
            ['po_line_id' => 'line_0', 'name' => 'Chair', 'qty' => 10, 'unit_price' => 200.0],
        ];

        $report = $evaluator->evaluate($poLines, $grnAccepted, $invoiceLines, 2000.0, 2000.0);

        $this->assertSame(Invoice::MATCH_EXCEPTION, $report['match_status']);
        $this->assertSame('exception', $report['lines'][0]['status']);
        $this->assertSame(4.0, $report['lines'][0]['qty_variance']);
    }

    public function test_duplicate_flag_forces_exception_even_when_lines_match(): void
    {
        $evaluator = new ThreeWayMatchEvaluator;

        $poLines = [['line_id' => 'line_0', 'name' => 'Desk', 'qty' => 1, 'unit_price' => 400.0]];
        $grnAccepted = ['line_0' => 1.0];
        $invoiceLines = [['po_line_id' => 'line_0', 'name' => 'Desk', 'qty' => 1, 'unit_price' => 400.0]];

        $report = $evaluator->evaluate($poLines, $grnAccepted, $invoiceLines, 400.0, 400.0, [], [
            ['type' => 'duplicate_invoice_number', 'message' => 'Duplicate invoice number'],
        ]);

        $this->assertSame(Invoice::MATCH_EXCEPTION, $report['match_status']);
        $this->assertCount(1, $report['duplicate_flags']);
    }

    public function test_invoice_number_normalization_and_po_state_transitions(): void
    {
        $this->assertSame('INV2026001', Invoice::normalizeNumber(' inv-2026/001 '));

        $po = new PurchaseOrder(['status' => PurchaseOrder::STATUS_SENT]);
        $this->assertTrue($po->canTransitionTo(PurchaseOrder::STATUS_ACKNOWLEDGED));
        $this->assertTrue($po->canTransitionTo(PurchaseOrder::STATUS_CANCELLED));
        $this->assertFalse($po->canTransitionTo(PurchaseOrder::STATUS_CLOSED));

        $closed = new PurchaseOrder(['status' => PurchaseOrder::STATUS_CLOSED]);
        $this->assertFalse($closed->canTransitionTo(PurchaseOrder::STATUS_CANCELLED));
    }
}
