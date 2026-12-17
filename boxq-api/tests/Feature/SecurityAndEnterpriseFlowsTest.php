<?php

namespace Tests\Feature;

use App\Mail\BudgetThresholdAlertMail;
use App\Mail\ScheduledReportMail;
use App\Models\ApprovalRule;
use App\Models\Budget;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\Requisition;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\ScheduledReport;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TotpService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CleansMongoCollections;
use Tests\TestCase;

class SecurityAndEnterpriseFlowsTest extends TestCase
{
    use CleansMongoCollections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanCollections();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->cleanCollections();
        parent::tearDown();
    }

    private function createUser(string $role, string $email, string $department = 'Engineering', array $extra = []): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
            'department' => $department,
            'is_active' => true,
            'preferences' => ['email_on_status' => false, 'email_on_new' => true],
            ...$extra,
        ]);
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function tokenFor(User $user, array $abilities = ['*']): string
    {
        $plain = $user->generateTokenString();
        /** @var PersonalAccessToken $token */
        $token = $user->tokens()->create([
            'name' => 'api',
            'token' => hash('sha256', $plain),
            'abilities' => $abilities,
            'expires_at' => now()->addHour(),
        ]);

        return $token->getKey().'|'.$plain;
    }

    private function asToken(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_two_factor_is_enforced_at_login_with_totp_and_one_time_recovery_codes(): void
    {
        $totp = new TotpService;
        $secret = $totp->generateSecret();
        $recovery = 'ABCD-EFGH';

        $this->createUser(User::ROLE_FINANCE, '2fa@boxq.test', 'Finance', [
            'two_factor_enabled' => true,
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => [Hash::make($recovery)],
        ]);

        // 1. Login without TOTP returns challenge instead of token
        $step1 = $this->postJson('/api/login', [
            'email' => '2fa@boxq.test',
            'password' => 'password123',
        ]);
        $step1->assertOk()
            ->assertJsonPath('requires_two_factor', true)
            ->assertJsonMissingPath('token');

        $challenge = (string) $step1->json('challenge_token');
        $this->assertNotEmpty($challenge);

        // 2. Wrong TOTP code rejected
        $this->postJson('/api/login/2fa', [
            'challenge_token' => $challenge,
            'totp_code' => '000000',
        ])->assertStatus(422);

        // 3. Valid TOTP completes login
        $validCode = $totp->currentCode($secret);
        $this->postJson('/api/login/2fa', [
            'challenge_token' => $challenge,
            'totp_code' => $validCode,
        ])->assertOk()->assertJsonStructure(['token', 'user']);

        // 4. Recovery code works once and is consumed
        $this->postJson('/api/login', [
            'email' => '2fa@boxq.test',
            'password' => 'password123',
            'recovery_code' => $recovery,
        ])->assertOk()->assertJsonStructure(['token', 'user']);

        $this->postJson('/api/login', [
            'email' => '2fa@boxq.test',
            'password' => 'password123',
            'recovery_code' => $recovery,
        ])->assertStatus(422);
    }

    public function test_rfq_and_contract_endpoints_enforce_role_authorization(): void
    {
        $employee = $this->createUser(User::ROLE_EMPLOYEE, 'emp@boxq.test');
        $manager = $this->createUser(User::ROLE_MANAGER, 'mgr@boxq.test');
        $finance = $this->createUser(User::ROLE_FINANCE, 'fin@boxq.test', 'Finance');

        $vendor = Vendor::create([
            'name' => 'Alpha Vendor',
            'email' => 'alpha@vendor.test',
            'tax_id' => '99887766',
            'tax_id_normalized' => '99887766',
            'payment_terms' => 'Net 30',
            'status' => Vendor::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $rfq = Rfq::create([
            'rfq_number' => 'RFQ-TEST-1',
            'title' => 'Server Rack',
            'department' => 'Engineering',
            'currency' => 'USD',
            'status' => Rfq::STATUS_OPEN,
            'items' => [['line_id' => 'rfq_0', 'name' => 'Rack', 'qty' => 1, 'baseline_unit_price' => 1000]],
        ]);
        $quote = RfqQuote::create([
            'rfq_id' => (string) $rfq->getKey(),
            'vendor_id' => (string) $vendor->getKey(),
            'vendor_name' => $vendor->name,
            'currency' => 'USD',
            'total_amount' => 900,
            'status' => 'submitted',
            'items' => [['rfq_line_id' => 'rfq_0', 'name' => 'Rack', 'qty' => 1, 'unit_price' => 900, 'line_total' => 900]],
        ]);

        // Employee blocked from RFQs & Contracts
        $empToken = $this->tokenFor($employee);
        $this->asToken($empToken)->getJson('/api/rfqs')->assertForbidden();
        $this->asToken($empToken)->getJson('/api/rfqs/'.$rfq->getKey())->assertForbidden();
        $this->asToken($empToken)->postJson('/api/rfqs/'.$rfq->getKey().'/publish')->assertForbidden();
        $this->asToken($empToken)->getJson('/api/contracts')->assertForbidden();
        $this->asToken($empToken)->getJson('/api/savings')->assertForbidden();

        // Manager can view RFQ but cannot award
        $mgrToken = $this->tokenFor($manager);
        $this->asToken($mgrToken)->getJson('/api/rfqs/'.$rfq->getKey())->assertOk();
        $this->asToken($mgrToken)->postJson('/api/rfqs/'.$rfq->getKey().'/award/'.$quote->getKey())->assertForbidden();

        // Finance can award & view contracts
        $finToken = $this->tokenFor($finance);
        $this->asToken($finToken)->getJson('/api/contracts')->assertOk();
        $this->asToken($finToken)->postJson('/api/rfqs/'.$rfq->getKey().'/award/'.$quote->getKey())->assertOk();
    }

    public function test_api_v1_enforces_read_and_write_token_abilities(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@boxq.test', 'IT');
        $readOnlyToken = $this->tokenFor($admin, ['v1:read']);
        $writeOnlyToken = $this->tokenFor($admin, ['v1:write']);

        $this->asToken($readOnlyToken)->getJson('/api/v1/requisitions')->assertOk();
        $this->asToken($readOnlyToken)->postJson('/api/v1/vendors', [
            'name' => 'Blocked Write',
            'email' => 'w@vendor.test',
            'tax_id' => '112233',
            'payment_terms' => 'Net 30',
            'address' => 'Test St',
        ])->assertForbidden();

        $this->asToken($writeOnlyToken)->getJson('/api/v1/requisitions')->assertForbidden();
    }

    public function test_custom_first_stage_notifies_configured_stage_approvers_and_budget_alert_fires(): void
    {
        $employee = $this->createUser(User::ROLE_EMPLOYEE, 'req@boxq.test', 'IT');
        $itManager = $this->createUser(User::ROLE_MANAGER, 'itmgr@boxq.test', 'IT');
        $vp = $this->createUser(User::ROLE_VP, 'vp@boxq.test', 'Operations');
        $finance = $this->createUser(User::ROLE_FINANCE, 'fin@boxq.test', 'Finance');

        Budget::create([
            'department' => 'IT',
            'period_type' => 'monthly',
            'period_key' => now()->format('Y-m'),
            'currency' => 'USD',
            'monthly_limit' => 2000,
            'allocated_amount' => 2000,
            'soft_threshold_pct' => 80,
            'hard_threshold_pct' => 100,
            'enforcement_mode' => 'hard_block',
        ]);

        ApprovalRule::create([
            'name' => 'Custom IT Security Review',
            'priority' => 1,
            'is_active' => true,
            'auto_approve' => false,
            'conditions' => [
                'departments' => ['IT'],
                'categories' => ['*'],
                'currencies' => ['*'],
                'min_amount_usd' => 100,
                'max_amount_usd' => null,
                'over_budget_only' => false,
            ],
            'stages' => [[
                'stage_key' => 'custom_vp',
                'name' => 'IT Security Review',
                'mode' => 'serial',
                'quorum' => 'any',
                'quorum_count' => 1,
                'sla_hours' => 12,
                'approvers' => [['type' => 'role', 'value' => 'vp']],
            ]],
        ]);

        $token = $this->tokenFor($employee);
        $this->asToken($token)->postJson('/api/requisitions', [
            'justification' => 'Zero-trust hardware keys for IT engineering team.',
            'currency' => 'USD',
            'has_tax' => false,
            'status' => 'Pending',
            'items' => [['name' => 'YubiKey 5C Pack', 'price' => 1700, 'qty' => 1]],
            'cost_centers' => [['department' => 'IT', 'percentage' => 100]],
        ])->assertCreated();

        // VP received custom first-stage notification, NOT the IT manager
        $this->assertTrue(
            Notification::query()
                ->where('user_id', (string) $vp->getKey())
                ->where('title', 'Action Required: IT Security Review Approval')
                ->exists()
        );
        $this->assertFalse(
            Notification::query()
                ->where('user_id', (string) $itManager->getKey())
                ->where('title', 'Action Required: IT Security Review Approval')
                ->exists()
        );

        // Soft budget threshold (1700 / 2000 = 85% >= 80%) dispatched notification & mail
        Mail::assertQueued(BudgetThresholdAlertMail::class);
        $this->assertTrue(
            Notification::query()
                ->where('user_id', (string) $finance->getKey())
                ->where('title', 'like', 'Budget Soft Threshold Alert%')
                ->exists()
        );
    }

    public function test_overdue_sla_endpoint_and_scheduled_report_dispatch(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN, 'admin@boxq.test', 'IT');
        $vp = $this->createUser(User::ROLE_VP, 'vp@boxq.test', 'Operations');

        Requisition::create([
            'user_id' => (string) $admin->getKey(),
            'requester' => $admin->name,
            'department' => 'IT',
            'currency' => 'USD',
            'total_price' => 6000,
            'total_price_usd' => 6000,
            'status' => Requisition::STATUS_PENDING,
            'approval_stage' => 'VP',
            'approval_workflow' => [
                'current_step_index' => 0,
                'steps' => [[
                    'index' => 0,
                    'name' => 'VP',
                    'status' => 'pending',
                    'sla_hours' => 24,
                    'sla_due_at' => now()->subHours(30)->toISOString(),
                    'approvers' => [['type' => 'role', 'value' => 'vp']],
                    'eligible_approver_ids' => [(string) $vp->getKey()],
                ]],
            ],
        ]);

        $token = $this->tokenFor($admin);
        $this->asToken($token)->getJson('/api/approvals/overdue')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->artisan('boxq:check-approval-slas')->assertSuccessful();
        $this->assertTrue(Notification::query()->where('title', 'like', 'SLA Reminder%')->exists());

        ScheduledReport::create([
            'user_id' => (string) $admin->getKey(),
            'name' => 'Daily Spend CSV',
            'report_type' => 'dashboard',
            'format' => 'csv',
            'frequency' => 'daily',
            'recipients' => ['cfo@boxq.test'],
            'filters' => [],
            'is_active' => true,
            'next_run_at' => now()->subHour(),
        ]);

        $this->artisan('boxq:run-scheduled-reports')->assertSuccessful();
        Mail::assertSent(ScheduledReportMail::class);
    }

    public function test_sso_redirect_and_callback_authenticate_existing_user(): void
    {
        config([
            'services.google.client_id' => 'test-google-client',
            'services.google.client_secret' => 'test-google-secret',
        ]);

        $this->createUser(User::ROLE_FINANCE, 'sso-user@boxq.test', 'Finance');

        $redirectRes = $this->getJson('/api/auth/sso/google/redirect')->assertOk();
        $state = (string) $redirectRes->json('state');
        $this->assertStringContainsString('accounts.google.com', (string) $redirectRes->json('url'));

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-access-token'], 200),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'sub' => 'google-sub-123',
                'email' => 'sso-user@boxq.test',
                'email_verified' => true,
                'name' => 'SSO Finance User',
            ], 200),
        ]);

        $this->postJson('/api/auth/sso/google/callback', [
            'state' => $state,
            'code' => 'auth-code-xyz',
        ])->assertOk()->assertJsonStructure(['token', 'user', 'provider']);
    }
}
