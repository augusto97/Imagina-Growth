<?php

declare(strict_types=1);

namespace App\Domain\Agency\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Workspaces\Data\BrandingData;
use App\Support\Queue\RetriesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Al dueño de una agencia: a quién le toca cobrarle hoy y cuánto (0.94.0, `TellCharges`). Uno solo con todos los de ese día, a su propio correo: a
 * uno compartido lo leerían los demás de la agencia.
 */
final class ChargesDueMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use BrandedMail, Queueable, RetriesMail;

    /** @param  non-empty-list<array{name: string, amount: string}>  $lines */
    public function __construct(
        public string $title,
        public array $lines,
        public string $url,
        public string $agency,
        public BrandingData $brand,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(markdown: 'agency.mail.charges-due');
    }
}
