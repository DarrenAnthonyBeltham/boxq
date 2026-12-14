<?php

namespace Tests\Unit;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Policies\PurchaseOrderPolicy;
use App\Services\CashFlowForecastCalculator;
use App\Services\PaymentService;
use Carbon\Carbon;
use ReflectionMethod;
use Tests\TestCase;

class QcRegressionTest extends TestCase
{
    public function test_cash_flow_forecast_normalizes_mixed_currencies_to_usd_while_keeping_native_totals(): void
    {
        $calc = new CashFlowForecastCalculator;
        $asOf = Carbon::create(2026, 12, 14);

        $result = $calc->calculate([
            ['due_date' => '2026-12-16', 'amount' => 15500000, 'currency' => 'IDR', 'source' => 'scheduled_payment'],
            ['due_date' => '2026-12-17', 'amount' => 500, 'currency' => 'USD', 'source' => 'open_invoice'],
            ['due_date' => '2026-12-10', 'amount' => 3100000, 'currency' => 'IDR', 'source' => 'open_invoice'],
        ], $asOf, 15500.0);

        $this->assertSame('USD', $result['display_currency']);
        $this->assertSame(15500.0, $result['usd_idr_rate']);
        // 3,100,000 IDR / 15,500 = 200 USD overdue
        $this->assertSame(200.0, $result['buckets']['overdue']);
        // 15,500,000 IDR (= 1,000 USD) + 500 USD = 1,500 USD next 7 days
        $this->assertSame(1500.0, $result['buckets']['next_7_days']);
        $this->assertSame(1700.0, $result['total_scheduled_outflow']);
        // Native currency totals remain untouched
        $this->assertSame(18600000.0, $result['by_currency']['IDR']['total']);
        $this->assertSame(500.0, $result['by_currency']['USD']['total']);
        // First week series matches normalized next_7_days bucket
        $this->assertSame(1500.0, $result['weekly_series'][0]['amount']);
    }

    public function test_users_mentionable_route_is_declared_before_wildcard_user_route(): void
    {
        $routesFile = dirname(__DIR__, 2).'/routes/api.php';
        $contents = file_get_contents($routesFile);
        $this->assertIsString($contents);

        $mentionablePos = strpos($contents, "'/users/mentionable'");
        $wildcardPos = strpos($contents, "'/users/{user}'");

        $this->assertNotFalse($mentionablePos, 'Expected /users/mentionable route to exist.');
        $this->assertNotFalse($wildcardPos, 'Expected /users/{user} route to exist.');
        $this->assertLessThan(
            $wildcardPos,
            $mentionablePos,
            '/users/mentionable must be registered before /users/{user} to avoid route shadowing.'
        );
    }

    public function test_payment_service_initiate_accepts_existing_payment_for_batch_execution(): void
    {
        $method = new ReflectionMethod(PaymentService::class, 'initiate');
        $byName = [];
        foreach ($method->getParameters() as $param) {
            $byName[$param->getName()] = $param;
        }

        $this->assertArrayHasKey('existingPayment', $byName);
        $this->assertTrue($byName['existingPayment']->isOptional());
        $this->assertNull($byName['existingPayment']->getDefaultValue());
    }

    public function test_purchase_order_policy_allows_delegated_department_manager_to_view(): void
    {
        $policy = new PurchaseOrderPolicy;

        $manager = new class extends User
        {
            public function delegatedDepartments(): array
            {
                return ['Marketing'];
            }
        };
        $manager->role = 'manager';
        $manager->department = 'Engineering';

        $po = new PurchaseOrder;
        $po->department = 'Marketing';

        $otherPo = new PurchaseOrder;
        $otherPo->department = 'HR';

        $this->assertTrue($policy->view($manager, $po));
        $this->assertFalse($policy->view($manager, $otherPo));
    }
}
