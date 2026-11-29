<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PersonalAccessToken;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProcurementAndVendorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['boxq.attachments.disk' => 'local']);
        $this->cleanCollections();
    }

    protected function tearDown(): void
    {
        $this->cleanCollections();
        parent::tearDown();
    }

    private function cleanCollections(): void
    {
        User::query()->delete();
        PersonalAccessToken::query()->delete();
        Requisition::query()->delete();
        Vendor::query()->delete();
        PurchaseOrder::query()->delete();
        GoodsReceipt::query()->delete();
        Payment::query()->delete();
        AuditLog::query()->delete();
        Notification::query()->delete();
    }

    private function createUser(string $role, string $email): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
            'department' => $role === User::ROLE_VENDOR ? 'External Vendor' : 'Finance',
            'is_active' => true,
            'preferences' => ['email_on_status' => false, 'email_on_new' => false],
        ]);
    }

    private function tokenFor(User $user): string
    {
        $plain = $user->generateTokenString();
        $token = $user->tokens()->create([
            'name' => 'api',
            'token' => hash('sha256', $plain),
            'abilities' => ['*'],
            'expires_at' => now()->addMinutes(60),
        ]);

        return $token->getKey().'|'.$plain;
    }

    private function asToken(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_assign_vendor_generates_po_and_vendor_portal_allows_invoice_upload_including_after_payment_failed(): void
    {
        $finance = $this->createUser(User::ROLE_FINANCE, 'finance@example.com');
        $vendorUser = $this->createUser(User::ROLE_VENDOR, 'billing@acme.test');

        $finToken = $this->tokenFor($finance);
        $vendorToken = $this->tokenFor($vendorUser);

        $vendor = Vendor::create([
            'name' => 'Acme Supply Co',
            'email' => 'Billing@Acme.Test',
            'tax_id' => 'NPWP-12345',
            'payment_terms' => 'Net 30',
            'address' => '123 Supply St',
            'is_active' => true,
        ]);

        $requisition = Requisition::create([
            'user_id' => (string) $finance->getKey(),
            'requester' => $finance->name,
            'department' => 'Finance',
            'justification' => 'Office printer supplies',
            'items' => [['name' => 'Toner', 'price' => 1000000, 'qty' => 1]],
            'subtotal' => 1000000,
            'has_tax' => false,
            'tax_amount' => 0,
            'total_price' => 1000000,
            'total_price_usd' => 64.52,
            'currency' => 'IDR',
            'exchange_rate' => 15500,
            'cost_centers' => [['department' => 'Finance', 'percentage' => 100]],
            'status' => Requisition::STATUS_APPROVED,
            'approval_stage' => 'Completed',
            'amount_paid' => 0,
        ]);

        $assign = $this->withHeader('Authorization', 'Bearer '.$finToken)
            ->postJson('/api/requisitions/'.$requisition->getKey().'/assign-vendor', [
                'vendor_id' => (string) $vendor->getKey(),
                'vendor_account_name' => $vendor->name,
                'vendor_email' => $vendor->email,
                'vendor_address' => $vendor->address,
                'vendor_tax_id' => $vendor->tax_id,
                'vendor_payment_terms' => $vendor->payment_terms,
            ]);

        $assign->assertStatus(200)
            ->assertJsonPath('requisition.status', Requisition::STATUS_PO_CREATED);

        // Vendor sees order via case-insensitive email match
        $orders = $this->asToken($vendorToken)
            ->getJson('/api/vendor-portal/orders');

        $orders->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Confirm Goods Receipt
        $this->asToken($finToken)
            ->postJson('/api/grn', [
                'requisition_id' => (string) $requisition->getKey(),
                'delivery_notes' => 'Delivered in good condition',
            ])
            ->assertStatus(201);

        // Simulate failed payment and verify vendor can re-upload invoice
        $requisition->refresh();
        $requisition->status = Requisition::STATUS_PAYMENT_FAILED;
        $requisition->save();

        $upload = $this->asToken($vendorToken)
            ->post('/api/vendor-portal/orders/'.$requisition->getKey().'/invoice', [
                'invoice' => UploadedFile::fake()->create('invoice.pdf', 100, 'application/pdf'),
                'invoice_amount' => 1000000,
                'vendor_bank_code' => 'BCA',
                'vendor_account_number' => '1234567890',
                'vendor_account_name' => 'Acme Supply Co',
            ], ['Accept' => 'application/json']);

        $upload->assertStatus(200)
            ->assertJsonPath('invoice_amount', 1000000);

        $requisition->refresh();
        $this->assertSame('BCA', $requisition->vendor_bank_code);
    }

    public function test_xendit_payment_initiation_and_webhook_completion(): void
    {
        config([
            'boxq.payments.enabled' => true,
            'services.xendit.secret_key' => 'xnd_test_secret',
            'services.xendit.webhook_token' => 'webhook_secret_token',
            'services.xendit.base_url' => 'https://api.xendit.co',
        ]);

        Http::fake([
            'api.xendit.co/disbursements' => Http::response([
                'id' => 'disb_12345',
                'status' => 'PENDING',
            ], 200),
        ]);

        $finance = $this->createUser(User::ROLE_FINANCE, 'fin@example.com');
        $finToken = $this->tokenFor($finance);

        $requisition = Requisition::create([
            'user_id' => (string) $finance->getKey(),
            'requester' => $finance->name,
            'department' => 'Finance',
            'justification' => 'Software license renewal',
            'items' => [['name' => 'License', 'price' => 500000, 'qty' => 1]],
            'subtotal' => 500000,
            'has_tax' => false,
            'tax_amount' => 0,
            'total_price' => 500000,
            'total_price_usd' => 32.26,
            'currency' => 'IDR',
            'exchange_rate' => 15500,
            'cost_centers' => [['department' => 'Finance', 'percentage' => 100]],
            'status' => Requisition::STATUS_RECEIVED,
            'invoice_attachment' => 'invoices/sample.pdf',
            'invoice_amount' => 500000,
            'vendor_bank_code' => 'BCA',
            'vendor_account_number' => '9876543210',
            'vendor_account_name' => 'Software Vendor',
            'amount_paid' => 0,
        ]);

        $pay = $this->withHeader('Authorization', 'Bearer '.$finToken)
            ->patchJson('/api/requisitions/'.$requisition->getKey().'/status', [
                'status' => Requisition::STATUS_PROCESSING_PAYMENT,
                'payment_amount' => 500000,
            ]);

        $pay->assertStatus(200)
            ->assertJsonPath('status', Requisition::STATUS_PROCESSING_PAYMENT);

        $payment = Payment::query()->where('requisition_id', (string) $requisition->getKey())->firstOrFail();

        $webhook = $this->withHeader('x-callback-token', 'webhook_secret_token')
            ->postJson('/api/webhooks/xendit', [
                'external_id' => $payment->external_id,
                'status' => 'COMPLETED',
                'amount' => 500000,
            ]);

        $webhook->assertStatus(200)->assertJson(['success' => true]);

        $requisition->refresh();
        $this->assertSame(Requisition::STATUS_PAID, $requisition->status);
        $this->assertSame(500000.0, (float) $requisition->amount_paid);
    }
}
