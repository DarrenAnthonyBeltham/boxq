<?php

namespace App\Services;

use App\Mail\ManagerApprovalEmail;
use App\Models\Notification;
use App\Models\Requisition;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ApprovalSlaService
{
    public function __construct(private readonly ApprovalMatrixService $matrix) {}

    /**
     * List pending requisitions whose active approval stage has passed its SLA deadline.
     *
     * @return array<int, array<string, mixed>>
     */
    public function overdueRequisitions(?User $viewer = null, ?Carbon $asOf = null): array
    {
        $now = $asOf ? $asOf->copy() : now();

        $pending = Requisition::query()
            ->where('status', Requisition::STATUS_PENDING)
            ->orderBy('created_at')
            ->limit(250)
            ->get();

        $overdue = [];

        foreach ($pending as $req) {
            $step = $this->activeStep($req);
            if (! $step || empty($step['sla_due_at'])) {
                continue;
            }

            $dueAt = Carbon::parse($step['sla_due_at']);
            if ($dueAt->greaterThan($now)) {
                continue;
            }

            if ($viewer && ! $this->viewerCanSee($viewer, $req, $step)) {
                continue;
            }

            $hoursOverdue = round($dueAt->diffInMinutes($now) / 60, 1);

            $overdue[] = [
                'requisition_id' => (string) $req->getKey(),
                'requester' => $req->requester,
                'department' => $req->department,
                'category' => $req->category ?: 'General',
                'currency' => $req->currency,
                'total_price' => (float) $req->total_price,
                'total_price_usd' => $req->baseAmountUsd(),
                'stage_name' => (string) ($step['name'] ?? $req->approval_stage),
                'sla_hours' => (int) ($step['sla_hours'] ?? 24),
                'sla_due_at' => $dueAt->toISOString(),
                'hours_overdue' => $hoursOverdue,
                'reminded_at' => $step['sla_reminded_at'] ?? null,
                'escalated_at' => $step['sla_escalated_at'] ?? null,
                'eligible_approvers' => (array) ($step['eligible_approvers'] ?? []),
            ];
        }

        usort($overdue, fn ($a, $b) => $b['hours_overdue'] <=> $a['hours_overdue']);

        return $overdue;
    }

    /**
     * Send SLA reminder notifications to assigned approvers and escalate severely overdue stages (>= 24h) to Admins/VPs.
     *
     * @return array{checked: int, reminded: int, escalated: int}
     */
    public function processEscalations(?Carbon $asOf = null): array
    {
        $now = $asOf ? $asOf->copy() : now();
        $pending = Requisition::query()
            ->where('status', Requisition::STATUS_PENDING)
            ->limit(250)
            ->get();

        $reminded = 0;
        $escalated = 0;

        foreach ($pending as $req) {
            $workflow = $req->approval_workflow;
            if (! is_array($workflow) || ! isset($workflow['current_step_index'], $workflow['steps'][$workflow['current_step_index']])) {
                continue;
            }

            $idx = (int) $workflow['current_step_index'];
            $step = $workflow['steps'][$idx];

            if (empty($step['sla_due_at'])) {
                continue;
            }

            $dueAt = Carbon::parse($step['sla_due_at']);
            if ($dueAt->greaterThan($now)) {
                continue;
            }

            $hoursOverdue = round($dueAt->diffInMinutes($now) / 60, 1);
            $stageName = (string) ($step['name'] ?? $req->approval_stage);
            $dirty = false;

            if (empty($step['sla_reminded_at'])) {
                $approvers = $this->matrix->resolveApproversForStage($step, (string) $req->department, (string) $req->user_id);
                foreach ($approvers as $approver) {
                    $this->sendSlaNotification(
                        $approver,
                        "SLA Reminder: {$stageName} Approval Overdue",
                        "Requisition #{$this->shortId($req)} ({$req->department}) is {$hoursOverdue}h past its approval SLA.",
                        'warning',
                        $req
                    );
                }

                $workflow['steps'][$idx]['sla_reminded_at'] = $now->toISOString();
                $reminded++;
                $dirty = true;
            }

            if ($hoursOverdue >= 24.0 && empty($step['sla_escalated_at'])) {
                $escalationTargets = $this->escalationTargets();
                foreach ($escalationTargets as $target) {
                    $this->sendSlaNotification(
                        $target,
                        "SLA Escalation: {$stageName} Overdue ({$hoursOverdue}h)",
                        "Requisition #{$this->shortId($req)} ({$req->department}, \${$req->baseAmountUsd()}) has breached its SLA by {$hoursOverdue} hours.",
                        'danger',
                        $req
                    );
                }

                $workflow['steps'][$idx]['sla_escalated_at'] = $now->toISOString();
                $escalated++;
                $dirty = true;
            }

            if ($dirty) {
                $req->approval_workflow = $workflow;
                $req->save();
            }
        }

        return [
            'checked' => $pending->count(),
            'reminded' => $reminded,
            'escalated' => $escalated,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function activeStep(Requisition $requisition): ?array
    {
        $workflow = $requisition->approval_workflow;
        if (! is_array($workflow) || ! isset($workflow['current_step_index'], $workflow['steps'][$workflow['current_step_index']])) {
            return null;
        }

        return (array) $workflow['steps'][$workflow['current_step_index']];
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function viewerCanSee(User $viewer, Requisition $req, array $step): bool
    {
        if ($viewer->isAdmin() || $viewer->isFinance() || $viewer->isVp()) {
            return true;
        }

        $eligibleIds = array_map('strval', (array) ($step['eligible_approver_ids'] ?? []));
        if (in_array((string) $viewer->getKey(), $eligibleIds, true)) {
            return true;
        }

        if ($viewer->isManager() && ($req->department === $viewer->department || in_array($req->department, $viewer->delegatedDepartments(), true))) {
            return true;
        }

        return false;
    }

    private function sendSlaNotification(User $user, string $title, string $message, string $type, Requisition $req): void
    {
        Notification::create([
            'user_id' => (string) $user->getKey(),
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'link' => '/requisition/'.(string) $req->getKey(),
            'is_read' => false,
        ]);

        if ($user->email && $user->notificationPreference('email_on_new', true)) {
            try {
                Mail::to($user->email)->queue(new ManagerApprovalEmail($req, $user));
            } catch (Throwable $e) {
                Log::warning('Failed to queue SLA notification email.', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function escalationTargets(): Collection
    {
        return User::query()
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_VP])
            ->where('is_active', '!=', false)
            ->get();
    }

    private function shortId(Requisition $req): string
    {
        return strtoupper(substr((string) $req->getKey(), -6));
    }
}
