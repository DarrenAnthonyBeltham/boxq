<?php

namespace App\Services;

use App\Mail\ManagerApprovalEmail;
use App\Mail\RequisitionStatusMail;
use App\Models\Notification;
use App\Models\Requisition;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class RequisitionNotifier
{
    public function submitted(Requisition $requisition, User $requester, ?Collection $resolvedApprovers = null): void
    {
        $link = $this->link($requisition);

        foreach ($this->admins() as $admin) {
            $this->notify(
                $admin,
                'New Requisition Created',
                "{$requester->name} ({$requester->department}) requested {$requisition->currency} ".number_format((float) $requisition->total_price),
                'info',
                $link
            );
        }

        if ($requisition->status === Requisition::STATUS_APPROVED) {
            foreach ($this->financeUsers() as $financeUser) {
                $this->notify(
                    $financeUser,
                    'Auto-Approved Request',
                    "A request from {$requester->department} was auto-approved and needs PO processing.",
                    'success',
                    $link,
                    true,
                    new RequisitionStatusMail($requisition, 'Request auto-approved', 'A request was auto-approved and is ready for processing.', $this->frontendLink($requisition))
                );
            }

            return;
        }

        if ($resolvedApprovers !== null) {
            $this->notifyUsersForStage($requisition, (string) ($requisition->approval_stage ?: 'Approval'), $resolvedApprovers);

            return;
        }

        $this->notifyApprovers($requisition, $requisition->approval_stage);
    }

    public function stageAdvanced(Requisition $requisition, string $stage): void
    {
        $this->notifyApprovers($requisition, $stage);
    }

    public function approved(Requisition $requisition): void
    {
        $link = $this->link($requisition);

        if ($requester = $this->user($requisition->user_id)) {
            $this->notify(
                $requester,
                'Request Approved!',
                'Your requisition has been fully approved.',
                'success',
                $link,
                $requester->notificationPreference('email_on_status', true),
                new RequisitionStatusMail($requisition, 'Requisition approved', 'Your purchase requisition has been fully approved.', $this->frontendLink($requisition))
            );
        }

        foreach ($this->financeUsers() as $financeUser) {
            $this->notify(
                $financeUser,
                'Ready for Processing',
                "Request from {$requisition->department} is approved and needs PO/Payment.",
                'info',
                $link,
                true,
                new RequisitionStatusMail($requisition, 'Requisition ready for processing', 'An approved requisition is ready for PO and payment processing.', $this->frontendLink($requisition))
            );
        }
    }

    public function rejected(Requisition $requisition): void
    {
        if (! $requester = $this->user($requisition->user_id)) {
            return;
        }

        $this->notify(
            $requester,
            'Requisition Rejected',
            'Your request was rejected. Reason: '.($requisition->reason ?: 'No reason provided.'),
            'danger',
            $this->link($requisition),
            $requester->notificationPreference('email_on_status', true),
            new RequisitionStatusMail($requisition, 'Requisition rejected', 'Your purchase requisition was rejected. Reason: '.($requisition->reason ?: 'No reason provided.'), $this->frontendLink($requisition))
        );
    }

    public function paymentInitiated(Requisition $requisition): void
    {
        if (! $requester = $this->user($requisition->user_id)) {
            return;
        }

        $this->notify(
            $requester,
            'Payment Initiated',
            'Funds are currently being transferred to the vendor.',
            'info',
            $this->link($requisition),
            $requester->notificationPreference('email_on_status', true),
            new RequisitionStatusMail($requisition, 'Payment initiated', 'A bank transfer to the vendor has been initiated.', $this->frontendLink($requisition))
        );
    }

    public function paymentFailed(Requisition $requisition, string $reason): void
    {
        if (! $requester = $this->user($requisition->user_id)) {
            return;
        }

        $this->notify(
            $requester,
            'Payment Failed',
            'The vendor transfer failed: '.$reason,
            'danger',
            $this->link($requisition),
            $requester->notificationPreference('email_on_status', true),
            new RequisitionStatusMail($requisition, 'Payment failed', 'The vendor transfer failed: '.$reason, $this->frontendLink($requisition))
        );
    }

    public function paid(Requisition $requisition): void
    {
        if ($requester = $this->user($requisition->user_id)) {
            $this->notify(
                $requester,
                'Payment Completed',
                'The vendor payment has been confirmed by the bank.',
                'success',
                $this->link($requisition),
                $requester->notificationPreference('email_on_status', true),
                new RequisitionStatusMail($requisition, 'Payment completed', 'The vendor payment has been confirmed.', $this->frontendLink($requisition))
            );
        }

        foreach ($this->financeUsers() as $financeUser) {
            $this->notify(
                $financeUser,
                'Payment Confirmed',
                "A payment for {$requisition->department} has been confirmed and may be reconciled.",
                'success',
                $this->link($requisition)
            );
        }
    }

    public function reconciled(Requisition $requisition): void
    {
        if (! $requester = $this->user($requisition->user_id)) {
            return;
        }

        $this->notify(
            $requester,
            'Requisition Fully Reconciled',
            'Your request lifecycle is complete and reconciled.',
            'success',
            $this->link($requisition),
            $requester->notificationPreference('email_on_status', true),
            new RequisitionStatusMail($requisition, 'Requisition reconciled', 'Your purchase requisition has been reconciled.', $this->frontendLink($requisition))
        );
    }

    public function invoiceUploaded(Requisition $requisition, string $uploadedBy): void
    {
        foreach ($this->financeUsers() as $financeUser) {
            $this->notify(
                $financeUser,
                'Vendor Invoice Received',
                "{$uploadedBy} uploaded an invoice for requisition #".substr((string) $requisition->getKey(), -6),
                'info',
                $this->link($requisition)
            );
        }
    }

    private function notifyApprovers(Requisition $requisition, ?string $stage): void
    {
        $approvers = match ($stage) {
            'VP' => $this->vpUsers()->isNotEmpty() ? $this->vpUsers() : $this->admins(),
            'Finance Director' => $this->financeUsers(),
            default => $this->managersFor($requisition->department),
        };

        if ($approvers->isEmpty()) {
            $this->sendFallbackApproval($requisition);

            return;
        }

        foreach ($approvers as $approver) {
            $this->notify(
                $approver,
                "Action Required: {$stage} Approval",
                "A request from {$requisition->requester} requires your review.",
                'warning',
                $this->link($requisition),
                $approver->notificationPreference('email_on_new', true),
                new ManagerApprovalEmail($requisition, $approver)
            );
        }
    }

    private function sendFallbackApproval(Requisition $requisition): void
    {
        $fallback = (string) config('boxq.notifications.fallback_approver');

        if ($fallback === '') {
            Log::warning('Requisition is awaiting approval but no approvers were found.', [
                'requisition_id' => (string) $requisition->getKey(),
                'department' => $requisition->department,
                'stage' => $requisition->approval_stage,
            ]);

            return;
        }

        try {
            Mail::to($fallback)->queue(new ManagerApprovalEmail($requisition));
        } catch (Throwable $exception) {
            Log::error('Failed to send fallback approval email.', [
                'error' => $exception->getMessage(),
                'requisition_id' => (string) $requisition->getKey(),
            ]);
        }
    }

    private function notify(
        User $user,
        string $title,
        string $message,
        string $type,
        string $link,
        bool $sendEmail = false,
        ?Mailable $mail = null
    ): void {
        Notification::create([
            'user_id' => (string) $user->getKey(),
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'link' => $link,
            'is_read' => false,
        ]);

        if (! $sendEmail || ! $mail || ! $user->email) {
            return;
        }

        try {
            Mail::to($user->email)->queue($mail);
        } catch (Throwable $exception) {
            Log::error('Failed to queue notification email.', [
                'error' => $exception->getMessage(),
                'user_id' => (string) $user->getKey(),
                'title' => $title,
            ]);
        }
    }

    private function managersFor(string $department): Collection
    {
        $managers = User::query()
            ->where('role', User::ROLE_MANAGER)
            ->where('department', $department)
            ->where('is_active', '!=', false)
            ->get();

        $delegateIds = User::query()
            ->where('role', User::ROLE_MANAGER)
            ->where('department', $department)
            ->whereNotNull('delegated_to_id')
            ->whereNotNull('delegation_start')
            ->where('delegation_start', '<=', now()->toDateString())
            ->where('delegation_end', '>=', now()->toDateString())
            ->pluck('delegated_to_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($delegateIds !== []) {
            $delegates = User::query()
                ->whereIn('_id', $delegateIds)
                ->where('is_active', '!=', false)
                ->get();

            $managers = $managers->merge($delegates);
        }

        return $managers->unique(fn (User $user) => (string) $user->getKey())->values();
    }

    public function notifyUsersForStage(Requisition $requisition, string $stageName, Collection $approvers): void
    {
        if ($approvers->isEmpty()) {
            $this->sendFallbackApproval($requisition);

            return;
        }

        foreach ($approvers as $approver) {
            $this->notify(
                $approver,
                "Action Required: {$stageName} Approval",
                "A request from {$requisition->requester} requires your review.",
                'warning',
                $this->link($requisition),
                $approver->notificationPreference('email_on_new', true),
                new ManagerApprovalEmail($requisition, $approver)
            );
        }
    }

    private function vpUsers(): Collection
    {
        return User::query()
            ->where(function ($query) {
                $query->where('role', User::ROLE_VP)
                    ->orWhere('permissions', 'approvals.vp');
            })
            ->where('is_active', '!=', false)
            ->get();
    }

    private function admins(): Collection
    {
        return User::query()
            ->where('role', User::ROLE_ADMIN)
            ->where('is_active', '!=', false)
            ->get();
    }

    private function financeUsers(): Collection
    {
        return User::query()
            ->where('role', User::ROLE_FINANCE)
            ->where('is_active', '!=', false)
            ->get();
    }

    private function user(mixed $id): ?User
    {
        return $id ? User::query()->find($id) : null;
    }

    private function link(Requisition $requisition): string
    {
        return '/requisition/'.(string) $requisition->getKey();
    }

    private function frontendLink(Requisition $requisition): string
    {
        return rtrim((string) config('boxq.frontend_url'), '/').$this->link($requisition);
    }
}
