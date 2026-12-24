<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Workspaces\Data\BrandingData;
use App\Support\Queue\RetriesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A alguien de la agencia que pidió una aprobación para un cliente: qué respondió, o que la campaña no salió (0.94.0, `TellRequester`). */
final class RequesterMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use BrandedMail, Queueable, RetriesMail;

    public function __construct(public string $title, public string $body, public string $client, public string $url, public BrandingData $brand) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(markdown: 'approvals.mail.requester');
    }
}
