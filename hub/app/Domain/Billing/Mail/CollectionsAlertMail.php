<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso interno al equipo de la plataforma: los cobros en línea necesitan que alguien los mire (0.74.1). */
final class CollectionsAlertMail extends Mailable
{
    use Queueable;

    /** La pasarela no acepta las llaves: nadie puede pagar. */
    public const KEYS = 'keys';

    /** Hay suscripciones activas sin el cobro que les tocaba. */
    public const MISSING = 'missing';

    /** @param list<string> $accounts */
    public function __construct(public string $kind, public string $provider, public array $accounts = []) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->kind === self::KEYS
            ? __(':provider dejó de aceptar tus llaves', ['provider' => $this->provider])
            : __('Hay cobros automáticos que no llegaron'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.collections-alert');
    }
}
