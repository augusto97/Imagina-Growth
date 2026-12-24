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
 * A alguien de una agencia: qué se les cayó a sus clientes, o qué ya volvió (0.87.0, `DeliverAgencyAlerts`). Un solo correo con todos, cada
 * cliente con lo suyo y su enlace. Sale por el correo de la plataforma con la marca de la agencia.
 */
final class AgencyAlertMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use BrandedMail, Queueable, RetriesMail;

    /**
     * @param  bool  $down  se cayó; en false, ya volvió
     * @param  non-empty-list<array{name: string, lines: non-empty-list<array{what: string, detail: string|null}>, links: array<string, string>}>  $clients  `AlertWords::mail`
     * @param  string  $url  con un solo cliente, a lo suyo; con varios, a la lista de clientes
     * @param  string  $place  lo que dice el botón
     */
    public function __construct(
        public bool $down,
        public string $title,
        public array $clients,
        public string $url,
        public string $place,
        public string $agency,
        public BrandingData $brand,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(markdown: 'agency.mail.client-alert');
    }
}
