<?php

declare(strict_types=1);

namespace App\Domain\Sites\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Workspaces\Data\BrandingData;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso a dueños y administradores sobre una tienda o un sitio conectado (0.84.0, `SiteAlerts`), con la marca del cliente. */
final class SiteAlertMail extends Mailable
{
    use BrandedMail, Queueable;

    /** @param  array<string, mixed>  $data */
    public function __construct(
        public string $workspaceName,
        public string $state,
        public string $host,
        public string $title,
        public array $data,
        public BrandingData $brand,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(markdown: 'sites.mail.alert');
    }
}
