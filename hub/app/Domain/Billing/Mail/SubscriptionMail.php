<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Data\BrandingData;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** El cobro automático empezó, terminó o no pudo cobrar (0.74.0). */
final class SubscriptionMail extends Mailable
{
    use BrandedMail, Queueable;

    public const ACTIVATED = 'activated';

    public const FAILED = 'failed';

    public const ENDED = 'ended';

    public function __construct(
        public string $kind, public BillingSubscription $subscription, public string $accountName, public string $provider, public BrandingData $brand, public string $url,
        public ?BillingInvoice $invoice = null, public ?string $payUrl = null, public ?string $why = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: match ($this->kind) {
            self::FAILED => __('No pudimos cobrar tu plan'),
            self::ENDED => __('Tu cobro automático terminó'),
            default => __('Tu cobro automático está activo'),
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.subscription');
    }
}
