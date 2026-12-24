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
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A alguien sin cuenta: le piden aprobar una o varias campañas (0.94.0), o el recordatorio del día antes. Sale por el correo de la plataforma
 * con la marca de la agencia y no por el del negocio: ahí lo vería como un cliente más. Si responde, le llega a quien la pidió.
 */
final class ApprovalMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use BrandedMail, Queueable, RetriesMail;

    /**
     * @param  list<array{title: string, line: string}>  $campaigns
     * @param  bool  $sends  tienen fecha: sin respuesta no salen (si no, solo se vence el enlace)
     */
    public function __construct(
        public string $title,
        public string $person,
        public string $asks,
        public string $business,
        public ?string $reply,
        public array $campaigns,
        public string $until,
        public bool $sends,
        public bool $again,
        public string $url,
        public BrandingData $brand,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), replyTo: $this->reply !== null && filter_var($this->reply, FILTER_VALIDATE_EMAIL) !== false ? [new Address($this->reply, $this->asks)] : [], subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(markdown: 'approvals.mail.ask');
    }
}
