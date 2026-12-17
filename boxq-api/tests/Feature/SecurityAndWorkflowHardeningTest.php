<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\PersonalAccessToken;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CleansMongoCollections;
use Tests\TestCase;

class SecurityAndWorkflowHardeningTest extends TestCase
{
    use CleansMongoCollections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanCollections();
    }

    protected function tearDown(): void
    {
        $this->cleanCollections();
        parent::tearDown();
    }

    private function createUser(string $role, string $email, string $department = 'Engineering'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
            'department' => $department,
            'is_active' => true,
        ]);
    }

    private function tokenFor(User $user, array $abilities = ['*']): string
    {
        $plain = $user->generateTokenString();
        /** @var PersonalAccessToken $token */
        $token = $user->tokens()->create([
            'name' => 'api',
            'token' => hash('sha256', $plain),
            'abilities' => $abilities,
            'expires_at' => now()->addYear(),
        ]);

        return $token->getKey().'|'.$plain;
    }

    private function asToken(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_scoped_v1_api_key_cannot_access_internal_spa_endpoints(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin-iso@boxq.test', 'IT');
        $v1Read = $this->tokenFor($admin, ['v1:read']);

        $this->asToken($v1Read)->getJson('/api/v1/requisitions')->assertOk();
        $this->asToken($v1Read)->getJson('/api/users')->assertForbidden();
        $this->asToken($v1Read)->getJson('/api/requisitions')->assertForbidden();
    }

    public function test_vendor_is_blocked_from_internal_ai_mentions_entities_and_permissions(): void
    {
        $vendorUser = $this->createUser(User::ROLE_VENDOR, 'ext@vendor.test', 'External Vendor');
        $tok = $this->tokenFor($vendorUser);

        $this->asToken($tok)->postJson('/api/ai/vendor-recommendations', ['items' => ['Laptop']])->assertForbidden();
        $this->asToken($tok)->getJson('/api/users/mentionable')->assertForbidden();
        $this->asToken($tok)->getJson('/api/entities')->assertForbidden();
        $this->asToken($tok)->getJson('/api/security/permissions')->assertForbidden();
    }

    public function test_two_factor_disable_requires_password_and_sso_exchange_code_is_single_use(): void
    {
        $user = $this->createUser(User::ROLE_FINANCE, 'sec@boxq.test', 'Finance');
        $tok = $this->tokenFor($user);

        // Missing password/code rejected
        $this->asToken($tok)->postJson('/api/security/2fa/disable', [])->assertStatus(422);
        // Valid password succeeds
        $this->asToken($tok)->postJson('/api/security/2fa/disable', ['password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('two_factor_enabled', false);

        // SSO exchange code works once and expires
        $code = str_repeat('a', 32);
        Cache::put('sso_exchange:'.$code, [
            'token' => $tok,
            'user_id' => (string) $user->getKey(),
            'provider' => 'google',
        ], now()->addSeconds(60));

        $this->postJson('/api/auth/sso/exchange', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('token', $tok);

        $this->postJson('/api/auth/sso/exchange', ['code' => $code])->assertStatus(422);
    }

    public function test_analytics_created_date_basis_does_not_crash_and_invalid_date_returns_422(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'ana@boxq.test', 'IT');
        $tok = $this->tokenFor($admin);

        $this->asToken($tok)->getJson('/api/analytics/dashboard?date_basis=created')->assertOk();
        $this->asToken($tok)->getJson('/api/analytics/dashboard?date_from=not-a-date')->assertStatus(422);
    }

    public function test_grn_duplicate_line_id_cannot_over_receive_and_cumulative_invoicing_triggers_exception(): void
    {
        $finance = $this->createUser(User::ROLE_FINANCE, 'grn-fin@boxq.test', 'Finance');
        $tok = $this->tokenFor($finance);

        $vendor = Vendor::create([
            'name' => 'Delta Parts',
            'email' => 'delta@vendor.test',
            'tax_id' => 'NPWP-999',
            'payment_terms' => 'Net 30',
            'address' => 'Jakarta',
            'status' => Vendor::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $req = Requisition::create([
            'user_id' => (string) $finance->getKey(),
            'requester' => $finance->name,
            'department' => 'Finance',
            'justification' => 'Test parts',
            'items' => [['name' => 'Switch', 'price' => 100, 'qty' => 5]],
            'subtotal' => 500,
            'has_tax' => false,
            'tax_amount' => 0,
            'total_price' => 500,
            'total_price_usd' => 500,
            'currency' => 'USD',
            'exchange_rate' => 15500,
            'cost_centers' => [['department' => 'Finance', 'percentage' => 100]],
            'status' => Requisition::STATUS_APPROVED,
            'approval_stage' => 'Completed',
            'amount_paid' => 0,
        ]);

        $this->asToken($tok)->postJson('/api/purchase-orders', [
            'requisition_id' => (string) $req->getKey(),
            'vendor_id' => (string) $vendor->getKey(),
        ])->assertCreated();

        // Duplicate line_id attempting 4 + 4 = 8 > 5 must be rejected
        $this->asToken($tok)->postJson('/api/grn', [
            'requisition_id' => (string) $req->getKey(),
            'items' => [
                ['line_id' => 'line_0', 'name' => 'Switch', 'received_qty' => 4, 'rejected_qty' => 0, 'damaged_qty' => 0],
                ['line_id' => 'line_0', 'name' => 'Switch', 'received_qty' => 4, 'rejected_qty' => 0, 'damaged_qty' => 0],
            ],
        ])->assertStatus(422);

        // Legitimate full GRN of 5 succeeds
        $this->asToken($tok)->postJson('/api/grn', [
            'requisition_id' => (string) $req->getKey(),
            'items' => [
                ['line_id' => 'line_0', 'name' => 'Switch', 'received_qty' => 5, 'rejected_qty' => 0, 'damaged_qty' => 0],
            ],
        ])->assertCreated();

        // First invoice for all 5 matches cleanly
        $this->asToken($tok)->postJson('/api/invoices', [
            'requisition_id' => (string) $req->getKey(),
            'invoice_number' => 'INV-CUM-1',
            'total_amount' => 500,
            'items' => [['po_line_id' => 'line_0', 'name' => 'Switch', 'qty' => 5, 'unit_price' => 100]],
        ])->assertCreated()->assertJsonPath('match_status', Invoice::MATCH_MATCHED);

        // Second invoice for another 5 must trigger exception (cumulative 10 > 5)
        $this->asToken($tok)->postJson('/api/invoices', [
            'requisition_id' => (string) $req->getKey(),
            'invoice_number' => 'INV-CUM-2',
            'total_amount' => 500,
            'items' => [['po_line_id' => 'line_0', 'name' => 'Switch', 'qty' => 5, 'unit_price' => 100]],
        ])->assertCreated()->assertJsonPath('match_status', Invoice::MATCH_EXCEPTION);
    }
}
