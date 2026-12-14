<?php

namespace App\Mail;

use App\Models\Budget;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BudgetThresholdAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function __construct(
        public readonly Budget $budget,
        public readonly string $level,
        public readonly array $snapshot
    ) {}

    public function envelope(): Envelope
    {
        $tag = $this->level === 'hard' ? 'Budget Limit Reached' : 'Budget Soft Warning';
        $scope = $this->budget->category
            ? "{$this->budget->department} / {$this->budget->category}"
            : (string) $this->budget->department;

        return new Envelope(
            subject: "[BoxQ] {$tag}: {$scope} ({$this->snapshot['utilization_pct']}%)"
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.budget-threshold-alert',
        );
    }
}
