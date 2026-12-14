<?php

namespace App\Mail;

use App\Models\ScheduledReport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ScheduledReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public readonly ScheduledReport $schedule,
        public readonly array $summary,
        private readonly string $attachmentContent,
        private readonly string $attachmentFilename,
        private readonly string $attachmentMime
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[BoxQ Report] {$this->schedule->name} (".ucfirst((string) $this->schedule->frequency).')'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.scheduled-report',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->attachmentContent, $this->attachmentFilename)
                ->withMime($this->attachmentMime),
        ];
    }
}
