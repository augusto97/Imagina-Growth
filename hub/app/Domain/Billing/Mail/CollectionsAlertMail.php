<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Platform\Support\PlatformPanel;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso interno al equipo de la plataforma: los cobros necesitan que alguien los mire (0.74.1). */
final class CollectionsAlertMail extends Mailable
{
    use Queueable;

    /** La pasarela no acepta las llaves: nadie puede pagar. */
    public const KEYS = 'keys';

    /** Hay suscripciones activas sin el cobro que les tocaba. */
    public const MISSING = 'missing';

    /** Hay cuentas en prueba sin fecha de fin: no se facturan ni se cortan solas (0.81.0). */
    public const TRIALS = 'trials';

    /** @param list<string> $accounts */
    public function __construct(public string $kind, public string $provider, public array $accounts = []) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->kind) {
            self::KEYS => __(':provider dejó de aceptar tus llaves', ['provider' => $this->provider]),
            self::TRIALS => __('Hay clientes en prueba sin fecha de fin'),
            default => __('Hay cobros automáticos que no llegaron'),
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.collections-alert', with: ['url' => match ($this->kind) {
            self::KEYS => PlatformPanel::url('ajustes', 'payments'),
            self::TRIALS => PlatformPanel::url('accounts'),
            default => PlatformPanel::url('cobros'),
        }]);
    }
}
