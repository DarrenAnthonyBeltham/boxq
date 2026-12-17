<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FulfillmentWorkflowTest extends TestCase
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
        AuditLog::query()->delete();
        Notification::query()->delete();
    }

    private function createUser(string $role, string $email, string $department = 'Finance'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'password' => 'password123',
            'role' => $role,
            'department' => $role === User::ROLE_VENDOR ? 'External Vendor' : $department,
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

    public function test_full_fulfillment_lifecycle_from_po_creation_to_vendor_shipping_and_partial_to_full_grn(): void
    {
        $finance = $this->createUser(User::ROLE_FINANCE, 'fin-fulfill@example.com');
        $employee = $this->createUser(User::ROLE_EMPLOYEE, 'emp-fulfill@example.com', 'Engineering');
        $vendorUser = $this->createUser(User::ROLE_VENDOR, 'ship@acme.test');

        $finToken = $this->tokenFor($finance);
        $empToken = $this->tokenFor($employee);
        $vendorToken = $this->tokenFor($vendorUser);

        $vendor = Vendor::create([
            'name' => 'Acme Logistics',
            'email' => 'ship@acme.test',
            'tax_id' => 'NPWP-555',
            'payment_terms' => 'Net 30',
            'address' => 'Jakarta',
            'status' => Vendor::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $req = Requisition::create([
            'user_id' => (string) $employee->getKey(),
            'requester' => $employee->name,
            'department' => 'Engineering',
            'justification' => 'New monitors for engineering pods',
            'items' => [['name' => '4K Monitor', 'price' => 500, 'qty' => 4]],
            'subtotal' => 2000,
            'has_tax' => false,
            'tax_amount' => 0,
            'total_price' => 2000,
            'total_price_usd' => 2000,
            'currency' => 'USD',
            'exchange_rate' => 15500,
            'cost_centers' => [['department' => 'Engineering', 'percentage' => 100]],
            'status' => Requisition::STATUS_APPROVED,
            'approval_stage' => 'Completed',
            'amount_paid' => 0,
        ]);

        // 1. Finance creates PO -> fulfillment_status starts as Pending
        $poRes = $this->asToken($finToken)
            ->postJson('/api/purchase-orders', [
                'requisition_id' => (string) $req->getKey(),
                'vendor_id' => (string) $vendor->getKey(),
            ]);

        $poRes->assertStatus(201)
            ->assertJsonPath('fulfillment_status', PurchaseOrder::FULFILLMENT_PENDING);

        $poId = (string) $poRes->json('id');

        // 2. Vendor downloads PO PDF and acknowledges PO -> fulfillment_status = Acknowledged
        $this->asToken($vendorToken)
            ->get("/api/vendor-portal/purchase-orders/{$poId}/pdf")
            ->assertStatus(200);

        $this->asToken($vendorToken)
            ->postJson("/api/vendor-portal/purchase-orders/{$poId}/acknowledge", [
                'signer_name' => 'Budi Santoso',
                'signer_title' => 'Operations Lead',
            ])
            ->assertStatus(200)
            ->assertJsonPath('fulfillment_status', PurchaseOrder::FULFILLMENT_ACKNOWLEDGED);

        // 3. Vendor marks Preparing
        $this->asToken($vendorToken)
            ->postJson("/api/vendor-portal/purchase-orders/{$poId}/fulfillment", [
                'fulfillment_status' => 'Preparing',
                'expected_delivery_date' => '2026-12-25',
                'fulfillment_notes' => 'Packing 4 units in warehouse.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('fulfillment_status', PurchaseOrder::FULFILLMENT_PREPARING)
            ->assertJsonPath('expected_delivery_date', '2026-12-25');

        // 4. Marking Shipped without tracking fails validation (422)
        $this->asToken($vendorToken)
            ->postJson("/api/vendor-portal/purchase-orders/{$poId}/fulfillment", [
                'fulfillment_status' => 'Shipped',
            ])
            ->assertStatus(422);

        // 5. Vendor marks Shipped with carrier and tracking number
        $this->asToken($vendorToken)
            ->postJson("/api/vendor-portal/purchase-orders/{$poId}/fulfillment", [
                'fulfillment_status' => 'Shipped',
                'shipping_carrier' => 'JNE Cargo',
                'tracking_number' => 'JNE-998877',
                'expected_delivery_date' => '2026-12-26',
                'fulfillment_notes' => 'Dispatched from Jakarta hub.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('fulfillment_status', PurchaseOrder::FULFILLMENT_SHIPPED)
            ->assertJsonPath('shipping_carrier', 'JNE Cargo')
            ->assertJsonPath('tracking_number', 'JNE-998877');

        // Requisition is synced with shipping tracking
        $this->asToken($empToken)
            ->getJson('/api/requisitions/'.$req->getKey())
            ->assertStatus(200)
            ->assertJsonPath('fulfillment_status', Requisition::FULFILLMENT_SHIPPED)
            ->assertJsonPath('tracking_number', 'JNE-998877');

        // Filter POs by fulfillment_status
        $this->asToken($finToken)
            ->getJson('/api/purchase-orders?fulfillment_status=Shipped')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // 6. Partial GRN (2 of 4 units) -> Partially Delivered
        $this->asToken($empToken)
            ->postJson('/api/grn', [
                'requisition_id' => (string) $req->getKey(),
                'items' => [
                    ['line_id' => 'line_0', 'name' => '4K Monitor', 'received_qty' => 2, 'rejected_qty' => 0, 'damaged_qty' => 0],
                ],
            ])
            ->assertStatus(201);

        $this->asToken($finToken)
            ->getJson("/api/purchase-orders/{$poId}")
            ->assertStatus(200)
            ->assertJsonPath('fulfillment_status', PurchaseOrder::FULFILLMENT_PARTIALLY_DELIVERED);

        // 7. Remaining GRN (2 of 4 units) -> Delivered
        $this->asToken($empToken)
            ->postJson('/api/grn', [
                'requisition_id' => (string) $req->getKey(),
                'items' => [
                    ['line_id' => 'line_0', 'name' => '4K Monitor', 'received_qty' => 2, 'rejected_qty' => 0, 'damaged_qty' => 0],
                ],
            ])
            ->assertStatus(201);

        $this->asToken($finToken)
            ->getJson("/api/purchase-orders/{$poId}")
            ->assertStatus(200)
            ->assertJsonPath('fulfillment_status', PurchaseOrder::FULFILLMENT_DELIVERED)
            ->assertJsonPath('status', PurchaseOrder::STATUS_RECEIVED);
    }
}
