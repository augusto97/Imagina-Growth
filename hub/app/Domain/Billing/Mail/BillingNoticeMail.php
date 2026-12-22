<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Workspaces\Data\BrandingData;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Al cliente: su prueba está por terminar (`trial`), empezó la gracia (`grace`) o se pausaron los envíos (`suspended`).
 * `reason` es el motivo de `BillingStatus` (overdue, trial u overage).
 */
final class BillingNoticeMail extends Mailable
{
    use BrandedMail, Queueable;

    public function __construct(
        public string $accountName, public string $status, public string $reason, public ?CarbonImmutable $endsAt,
        public BrandingData $brand, public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: match ($this->status) {
            'suspended' => __('Pausamos el marketing de :account', ['account' => $this->accountName]),
            'trial' => __('La prueba de :account termina el :date', ['account' => $this->accountName, 'date' => $this->date()]),
            default => __(':account está en periodo de gracia', ['account' => $this->accountName]),
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.notice', with: ['date' => $this->date()]);
    }

    private function date(): string
    {
        return $this->endsAt?->settings(['locale' => 'es'])->isoFormat('D [de] MMMM') ?? '';
    }
}
