<?php

use App\Models\RecurringRequisition;
use App\Models\Requisition;
use App\Models\ScheduledReport;
use App\Models\User;
use App\Services\ApprovalSlaService;
use App\Services\RequisitionCalculator;
use App\Services\RequisitionWorkflowService;
use App\Services\ScheduledReportDispatcher;
use App\Services\VendorComplianceService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('boxq:check-vendor-kyc-expiry {--days=30}', function (VendorComplianceService $compliance) {
    $days = (int) $this->option('days');
    $alerts = $compliance->processExpiryReminders($days);
    $this->info('Checked vendor KYC expiry (within '.$days.' days): '.count($alerts).' vendor(s) alerted.');
})->purpose('Check vendor KYC documents for upcoming or past expirations and send reminders');

Schedule::command('boxq:check-vendor-kyc-expiry --days=30')->dailyAt('08:00');

Artisan::command('boxq:check-approval-slas', function (ApprovalSlaService $slas) {
    $result = $slas->processEscalations();
    $this->info("Checked {$result['checked']} pending approvals: {$result['reminded']} reminded, {$result['escalated']} escalated.");
})->purpose('Send approval SLA reminders and escalate overdue approval stages');

Schedule::command('boxq:check-approval-slas')->hourly();

Artisan::command('boxq:run-scheduled-reports', function (ScheduledReportDispatcher $dispatcher) {
    $due = ScheduledReport::query()
        ->where('is_active', true)
        ->where('next_run_at', '<=', now())
        ->get();

    $sentCount = 0;
    foreach ($due as $schedule) {
        $result = $dispatcher->dispatch($schedule);
        $sentCount += $result['sent_to'];
    }

    $this->info('Processed '.$due->count().' due scheduled analytics report(s), delivered '.$sentCount.' email(s).');
})->purpose('Dispatch due scheduled analytics email reports with PDF/CSV/Excel attachments');

Schedule::command('boxq:run-scheduled-reports')->hourly();

Artisan::command('boxq:process-recurring-requisitions', function (RequisitionCalculator $calc, RequisitionWorkflowService $workflow, \App\Services\BudgetService $budgets) {
    $due = RecurringRequisition::query()
        ->where('is_active', true)
        ->where('next_run_at', '<=', now())
        ->get();

    foreach ($due as $rec) {
        $payload = (array) ($rec->payload ?? []);
        $items = (array) ($payload['items'] ?? []);
        $currency = (string) ($payload['currency'] ?? 'USD');
        $hasTax = (bool) ($payload['has_tax'] ?? true);
        $totals = $calc->calculate($items, $hasTax, $currency);

        $budgetBlocked = false;
        $budgetStatus = 'ok';
        $isOverBudget = false;
        if ($rec->auto_submit) {
            $check = $budgets->check((string) $rec->department, (float) $totals['total_price_usd'], $rec->category);
            $budgetBlocked = ! empty($check['is_hard_blocked']);
            $budgetStatus = (string) ($check['status'] ?? 'ok');
            $isOverBudget = ! empty($check['is_over_budget']);
        }

        $shouldSubmit = $rec->auto_submit && ! $budgetBlocked;

        $req = Requisition::create([
            'user_id' => (string) $rec->user_id,
            'requester' => $rec->user_name,
            'department' => $rec->department,
            'category' => $rec->category,
            'justification' => (string) ($payload['justification'] ?? "Recurring: {$rec->name}"),
            'items' => $items,
            'subtotal' => $totals['subtotal'],
            'has_tax' => $hasTax,
            'tax_amount' => $totals['tax_amount'],
            'total_price' => $totals['total_price'],
            'total_price_usd' => $totals['total_price_usd'],
            'currency' => $currency,
            'exchange_rate' => $totals['exchange_rate'],
            'cost_centers' => (array) ($payload['cost_centers'] ?? [['department' => $rec->department, 'percentage' => 100]]),
            'status' => $shouldSubmit ? Requisition::STATUS_PENDING : Requisition::STATUS_DRAFT,
            'is_over_budget' => $isOverBudget,
            'budget_status' => $budgetStatus,
            'reason' => $budgetBlocked ? 'Saved as Draft: exceeds remaining department budget.' : null,
            'amount_paid' => 0,
        ]);

        if ($shouldSubmit && ($user = User::query()->find($rec->user_id))) {
            $budgets->reserve($req, $user);
            $workflow->initialize($req, $user);
        } elseif ($budgetBlocked) {
            \App\Models\Notification::create([
                'user_id' => (string) $rec->user_id,
                'title' => "Recurring Requisition Held as Draft: {$rec->name}",
                'message' => 'Auto-submission was held because it exceeds your remaining department budget.',
                'type' => 'warning',
                'link' => '/requisition/'.$req->getKey(),
                'is_read' => false,
            ]);
        }

        $rec->last_run_at = now();
        $rec->next_run_at = match ($rec->frequency) {
            'weekly' => now()->addWeek(),
            'quarterly' => now()->addMonths(3),
            default => now()->addMonth(),
        };
        $rec->save();
    }

    $this->info('Processed '.$due->count().' due recurring requisition(s).');
})->purpose('Generate draft or submitted requisitions from due recurring schedules');

Schedule::command('boxq:process-recurring-requisitions')->dailyAt('07:00');
