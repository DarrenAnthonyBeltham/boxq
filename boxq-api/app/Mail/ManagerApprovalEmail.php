<?php

namespace App\Mail;

use App\Models\Requisition;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ManagerApprovalEmail extends Mailable
{
    use Queueable, SerializesModels;

    public Requisition $requisition;

    public ?User $approver;

    public string $approveLink;

    public string $rejectLink;

    public function __construct(Requisition $requisition, ?User $approver = null)
    {
        $this->requisition = $requisition;
        $this->approver = $approver;

        $baseUrl = rtrim((string) config('app.url'), '/');
        $id = (string) $requisition->getKey();
        $token = (string) $requisition->approval_token;

        $this->approveLink = "{$baseUrl}/api/requisitions/{$id}/email-approval?token={$token}&action=approve";
        $this->rejectLink = "{$baseUrl}/api/requisitions/{$id}/email-approval?token={$token}&action=reject";
    }

    public function envelope(): Envelope
    {
        $stage = $this->requisition->approval_stage ?: 'Manager';
        $reference = substr((string) $this->requisition->getKey(), -6);

        return new Envelope(
            subject: "Action Required: {$stage} Approval for Requisition #{$reference}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.approval',
        );
    }
}
