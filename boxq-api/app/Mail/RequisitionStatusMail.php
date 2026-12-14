<?php

namespace App\Mail;

use App\Models\Requisition;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RequisitionStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    public Requisition $requisition;

    public string $title;

    public string $body;

    public ?string $url;

    public function __construct(Requisition $requisition, string $title, string $body, ?string $url = null)
    {
        $this->requisition = $requisition;
        $this->title = $title;
        $this->body = $body;
        $this->url = $url;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.status');
    }
}
