<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Platform\Support\PlatformPanel;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso interno al equipo de la plataforma: un pago que hay que mirar (0.74.0). */
final class PaymentReviewMail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $accountName, public string $reason, public string $provider, public string $amount, public string $currency, public string $reference, public ?string $number,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Revisa un pago de :account', ['account' => $this->accountName]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.payment-review', with: ['url' => PlatformPanel::url('cobros')]);
    }
}
