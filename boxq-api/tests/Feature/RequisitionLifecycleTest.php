<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\PersonalAccessToken;
use App\Models\Requisition;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CleansMongoCollections;
use Tests\TestCase;

class RequisitionLifecycleTest extends TestCase
{
    use CleansMongoCollections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanCollections();
        Http::fake([
            'api.exchangerate-api.com/*' => Http::response(['rates' => ['IDR' => 15500]], 200),
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanCollections();
        parent::tearDown();
    }

    private function createUser(string $role, string $department = 'Engineering', string $email = ''): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email ?: $role.'@example.com',
            'password' => 'password123',
            'role' => $role,
            'department' => $department,
            'is_active' => true,
            'preferences' => ['email_on_status' => false, 'email_on_new' => false],
        ]);
    }

    private function tokenFor(User $user): string
    {
        $plain = $user->generateTokenString();
        /** @var PersonalAccessToken $token */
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

    public function test_auto_approves_requisition_under_threshold_and_returns_unwrapped_detail(): void
    {
        $employee = $this->createUser(User::ROLE_EMPLOYEE);
        $token = $this->tokenFor($employee);

        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/requisitions', [
                'justification' => 'Urgent office keyboard replacement for team.',
                'currency' => 'USD',
                'has_tax' => false,
                'status' => 'Pending',
                'items' => [
                    ['name' => 'Keyboard', 'price' => 100, 'qty' => 2],
                ],
                'cost_centers' => [
                    ['department' => 'Engineering', 'percentage' => 100],
                ],
            ]);

        $create->assertStatus(201)
            ->assertJsonPath('status', Requisition::STATUS_APPROVED)
            ->assertJsonPath('approval_stage', 'Completed');

        $id = $create->json('id');

        $show = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/requisitions/'.$id);

        $show->assertStatus(200)
            ->assertJsonPath('id', $id)
            ->assertJsonPath('status', Requisition::STATUS_APPROVED);
        $this->assertArrayNotHasKey('data', $show->json());
    }

    public function test_budget_hard_block_rejects_request_exceeding_monthly_limit(): void
    {
        Budget::create(['department' => 'Engineering', 'monthly_limit' => 1000]);
        $employee = $this->createUser(User::ROLE_EMPLOYEE);
        $token = $this->tokenFor($employee);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/requisitions', [
                'justification' => 'High-spec server hardware for production cluster.',
                'currency' => 'USD',
                'has_tax' => false,
                'status' => 'Pending',
                'items' => [
                    ['name' => 'Server', 'price' => 1500, 'qty' => 1],
                ],
                'cost_centers' => [
                    ['department' => 'Engineering', 'percentage' => 100],
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'This request exceeds your remaining department budget.');
    }

    public function test_multi_stage_approval_from_manager_to_vp_to_finance_director(): void
    {
        $employee = $this->createUser(User::ROLE_EMPLOYEE, 'Engineering', 'emp@example.com');
        $manager = $this->createUser(User::ROLE_MANAGER, 'Engineering', 'mgr@example.com');
        $vp = $this->createUser(User::ROLE_VP, 'Operations', 'vp@example.com');
        $finance = $this->createUser(User::ROLE_FINANCE, 'Finance', 'fin@example.com');

        $empToken = $this->tokenFor($employee);
        $mgrToken = $this->tokenFor($manager);
        $vpToken = $this->tokenFor($vp);
        $finToken = $this->tokenFor($finance);

        $create = $this->withHeader('Authorization', 'Bearer '.$empToken)
            ->postJson('/api/requisitions', [
                'justification' => 'Annual cloud GPU cluster reservation for ML training.',
                'currency' => 'USD',
                'has_tax' => false,
                'status' => 'Pending',
                'items' => [
                    ['name' => 'GPU Node', 'price' => 6000, 'qty' => 1],
                ],
                'cost_centers' => [
                    ['department' => 'Engineering', 'percentage' => 100],
                ],
            ]);

        $create->assertStatus(201)
            ->assertJsonPath('status', Requisition::STATUS_PENDING)
            ->assertJsonPath('approval_stage', 'Manager');

        $id = $create->json('id');

        // Manager approves -> advances to VP
        $this->asToken($mgrToken)
            ->patchJson('/api/requisitions/'.$id.'/status', ['status' => 'Approved'])
            ->assertStatus(200)
            ->assertJsonPath('status', Requisition::STATUS_PENDING)
            ->assertJsonPath('approval_stage', 'VP');

        // VP approves -> advances to Finance Director
        $this->asToken($vpToken)
            ->patchJson('/api/requisitions/'.$id.'/status', ['status' => 'Approved'])
            ->assertStatus(200)
            ->assertJsonPath('status', Requisition::STATUS_PENDING)
            ->assertJsonPath('approval_stage', 'Finance Director');

        // Finance Director approves -> Completed
        $this->asToken($finToken)
            ->patchJson('/api/requisitions/'.$id.'/status', ['status' => 'Approved'])
            ->assertStatus(200)
            ->assertJsonPath('status', Requisition::STATUS_APPROVED)
            ->assertJsonPath('approval_stage', 'Completed');
    }

    public function test_employee_can_recall_pending_requisition_to_draft_and_cancel(): void
    {
        $employee = $this->createUser(User::ROLE_EMPLOYEE);
        $token = $this->tokenFor($employee);

        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/requisitions', [
                'justification' => 'Team ergonomic chairs for engineering office.',
                'currency' => 'USD',
                'has_tax' => false,
                'status' => 'Pending',
                'items' => [
                    ['name' => 'Ergonomic Chair', 'price' => 800, 'qty' => 1],
                ],
                'cost_centers' => [
                    ['department' => 'Engineering', 'percentage' => 100],
                ],
            ]);

        $id = $create->json('id');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/requisitions/'.$id.'/recall')
            ->assertStatus(200)
            ->assertJsonPath('status', Requisition::STATUS_DRAFT);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/requisitions/'.$id.'/cancel')
            ->assertStatus(200)
            ->assertJsonPath('status', Requisition::STATUS_CANCELLED);
    }
}
