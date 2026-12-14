<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsureTokenAbility;
use App\Models\Invoice;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\Ai\NlSpendQueryParser;
use App\Services\Ai\OcrLineMatcher;
use App\Services\ErpSyncService;
use App\Services\SsoService;
use App\Services\TotpService;
use App\Services\WebhookDispatcher;
use App\Support\PermissionRegistry;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\TestCase;

class EnterpriseAndAiTest extends TestCase
{
    public function test_totp_generates_verifies_and_formats_uri_and_recovery_codes(): void
    {
        $totp = new TotpService;
        $secret = $totp->generateSecret(32);

        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);

        $timestamp = 1760000000;
        $code = $totp->currentCode($secret, $timestamp);

        $this->assertSame(6, strlen($code));
        $this->assertTrue($totp->verifyCode($secret, $code, 1, $timestamp));
        $this->assertTrue($totp->verifyCode($secret, $code, 1, $timestamp + 30));
        $this->assertFalse($totp->verifyCode($secret, '000000', 0, $timestamp + 300));
        $this->assertFalse($totp->verifyCode($secret, '1234', 1, $timestamp));

        $uri = $totp->otpAuthUri('BoxQ', 'cfo@boxq.io', $secret);
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString("secret={$secret}", $uri);

        $recovery = $totp->generateRecoveryCodes(8);
        $this->assertCount(8, $recovery);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $recovery[0]);
    }

    public function test_permission_registry_and_user_granular_permissions(): void
    {
        $finance = new User(['role' => User::ROLE_FINANCE]);
        $this->assertTrue($finance->hasPermission('payments.execute_batch'));
        $this->assertTrue($finance->hasPermission('requisitions.view_sensitive'));
        $this->assertFalse($finance->hasPermission('entities.manage'));

        $vp = new User(['role' => User::ROLE_VP]);
        $this->assertTrue($vp->hasPermission('approvals.vp'));
        $this->assertTrue($vp->hasPermission('analytics.view'));
        $this->assertFalse($vp->hasPermission('budgets.manage'));

        $employeeWithCustom = new User([
            'role' => User::ROLE_EMPLOYEE,
            'permissions' => ['analytics.view'],
        ]);
        $this->assertTrue($employeeWithCustom->hasPermission('analytics.view'));
        $this->assertFalse($employeeWithCustom->hasPermission('audit.export'));

        $admin = new User(['role' => User::ROLE_ADMIN]);
        foreach (PermissionRegistry::ALL as $perm) {
            $this->assertTrue($admin->hasPermission($perm));
        }
    }

    public function test_webhook_dispatcher_signs_deterministically_and_formats_channels(): void
    {
        $dispatcher = new WebhookDispatcher;

        $sig1 = $dispatcher->signPayload('{"event":"po.sent"}', 'whsec_test_123', 1760000000);
        $sig2 = $dispatcher->signPayload('{"event":"po.sent"}', 'whsec_test_123', 1760000000);
        $sigDiff = $dispatcher->signPayload('{"event":"po.sent"}', 'whsec_other', 1760000000);

        $this->assertSame($sig1, $sig2);
        $this->assertSame(64, strlen($sig1));
        $this->assertNotSame($sig1, $sigDiff);

        $slack = $dispatcher->formatPayload('slack', 'po.acknowledged', ['summary' => 'PO-101 accepted']);
        $this->assertStringContainsString('po.acknowledged', $slack['text']);
        $this->assertArrayHasKey('blocks', $slack);

        $teams = $dispatcher->formatPayload('teams', 'payment.completed', ['summary' => 'Batch paid']);
        $this->assertSame('MessageCard', $teams['@type']);
        $this->assertStringContainsString('payment.completed', $teams['title']);

        $generic = $dispatcher->formatPayload('generic', 'invoice.matched', ['invoice_id' => 'inv_1']);
        $this->assertSame('invoice.matched', $generic['event']);
        $this->assertSame(['invoice_id' => 'inv_1'], $generic['data']);
    }

    public function test_erp_sync_maps_invoice_payloads_for_all_five_providers(): void
    {
        $erp = new ErpSyncService;
        $invoice = new Invoice([
            'invoice_number' => 'INV-2026-042',
            'vendor_id' => 'vnd_77',
            'vendor_name' => 'PT Nusantara Tech',
            'currency' => 'USD',
            'total_amount' => 4250.50,
            'issue_date' => Carbon::parse('2026-12-01'),
            'due_date' => Carbon::parse('2026-12-31'),
        ]);

        $xero = $erp->mapInvoicePayload('xero', $invoice);
        $this->assertSame('ACCPAY', $xero['Type']);
        $this->assertSame('INV-2026-042', $xero['InvoiceNumber']);
        $this->assertSame(4250.50, $xero['Total']);

        $qb = $erp->mapInvoicePayload('quickbooks', $invoice);
        $this->assertSame('INV-2026-042', $qb['DocNumber']);
        $this->assertSame('PT Nusantara Tech', $qb['VendorRef']['name']);

        $accurate = $erp->mapInvoicePayload('accurate', $invoice);
        $this->assertSame('01/12/2026', $accurate['transDate']);
        $this->assertSame('vnd_77', $accurate['vendorNo']);

        $odoo = $erp->mapInvoicePayload('odoo', $invoice);
        $this->assertSame('in_invoice', $odoo['move_type']);
        $this->assertSame(4250.50, $odoo['amount_total']);

        $sap = $erp->mapInvoicePayload('sap', $invoice);
        $this->assertSame('dDocument_Items', $sap['DocType']);
        $this->assertSame('INV-2026-042', $sap['NumAtCard']);
        $this->assertSame(4250.50, $sap['DocTotal']);
    }

    public function test_ocr_line_matcher_extracts_confidence_flags_and_matches_po_lines(): void
    {
        $matcher = new OcrLineMatcher;
        $mindeeFields = [
            'total_amount' => ['value' => 3200.0, 'confidence' => 0.72],
            'supplier_name' => ['value' => 'PT Cloud Indo', 'confidence' => 0.96],
            'invoice_number' => ['value' => 'INV-9981'],
            'line_items' => [
                'items' => [
                    [
                        'description' => 'MacBook Pro 14 M4',
                        'quantity' => 1,
                        'unit_price' => 2400.0,
                        'confidence' => 0.94,
                    ],
                    [
                        'description' => 'USB-C Dock Hub',
                        'quantity' => 2,
                        'unit_price' => 400.0,
                        'confidence' => 0.65,
                    ],
                ],
            ],
        ];

        $poLines = [
            ['line_id' => 'po_1', 'name' => 'MacBook Pro 14 M4 Laptop'],
            ['line_id' => 'po_2', 'name' => 'USB-C Dock Hub Adapter'],
        ];

        $result = $matcher->extractAndMatch($mindeeFields, $poLines);

        $this->assertSame(3200.0, $result['amount']);
        $this->assertSame(['amount'], $result['low_confidence_fields']);
        $this->assertCount(2, $result['line_items']);

        $this->assertFalse($result['line_items'][0]['needs_review']);
        $this->assertSame('po_1', $result['line_items'][0]['matched_po_line_id']);

        $this->assertTrue($result['line_items'][1]['needs_review']);
        $this->assertSame('po_2', $result['line_items'][1]['matched_po_line_id']);
    }

    public function test_nl_spend_query_parser_extracts_validated_schema(): void
    {
        $parser = new NlSpendQueryParser;
        $asOf = Carbon::parse('2026-12-14');

        $parsed = $parser->parse('show me IT spend above $10k this quarter in USD', $asOf);

        $this->assertSame(['IT'], $parsed['departments']);
        $this->assertSame(['USD'], $parsed['currencies']);
        $this->assertSame(10000.0, $parsed['min_amount_usd']);
        $this->assertNull($parsed['max_amount_usd']);
        $this->assertSame('this quarter', $parsed['period_label']);
        $this->assertSame('2026-10-01', $parsed['date_from']);
        $this->assertSame('2026-12-14', $parsed['date_to']);
        $this->assertSame('approved', $parsed['date_basis']);

        $paidQuery = $parser->parse('paid cloud spend under 2.5k last month in IDR', $asOf);
        $this->assertSame(['Cloud & SaaS'], $paidQuery['categories']);
        $this->assertSame(['IDR'], $paidQuery['currencies']);
        $this->assertSame(2500.0, $paidQuery['max_amount_usd']);
        $this->assertSame('paid', $paidQuery['date_basis']);
        $this->assertSame('2026-11-01', $paidQuery['date_from']);
        $this->assertSame('2026-11-30', $paidQuery['date_to']);
    }

    public function test_ensure_token_ability_middleware_blocks_insufficient_scope(): void
    {
        $middleware = new EnsureTokenAbility;

        $readToken = new PersonalAccessToken(['abilities' => ['v1:read']]);
        $user = new User(['role' => User::ROLE_ADMIN]);
        $user->withAccessToken($readToken);

        $request = Request::create('/api/v1/vendors', 'POST');
        $request->setUserResolver(fn () => $user);

        $denied = $middleware->handle($request, fn () => response()->json(['ok' => true]), 'v1:write');
        $this->assertSame(403, $denied->getStatusCode());

        $allowed = $middleware->handle($request, fn () => response()->json(['ok' => true]), 'v1:read');
        $this->assertSame(200, $allowed->getStatusCode());
    }

    public function test_sso_service_builds_redirect_url_when_configured_and_rejects_unconfigured(): void
    {
        $sso = new SsoService;
        config(['services.google.client_id' => '', 'services.google.client_secret' => '']);
        $this->assertFalse($sso->isConfigured('google'));

        config(['services.google.client_id' => 'gid_123', 'services.google.client_secret' => 'gsec_456']);
        $this->assertTrue($sso->isConfigured('google'));

        $redirect = $sso->buildRedirect('google');
        $this->assertSame('google', $redirect['provider']);
        $this->assertStringContainsString('accounts.google.com/o/oauth2/v2/auth', $redirect['url']);
        $this->assertStringContainsString('state='.$redirect['state'], $redirect['url']);
    }
}
