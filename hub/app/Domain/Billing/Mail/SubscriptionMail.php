<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Data\BrandingData;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** El cobro automático empezó, terminó o no pudo cobrar (0.74.0), o está por cobrar (0.87.0, `UpcomingCharges`). */
final class SubscriptionMail extends Mailable
{
    use BrandedMail, Queueable;

    public const ACTIVATED = 'activated';

    public const FAILED = 'failed';

    public const ENDED = 'ended';

    public const UPCOMING = 'upcoming';

    public function __construct(
        public string $kind, public BillingSubscription $subscription, public string $accountName, public string $provider, public BrandingData $brand, public string $url,
        public ?BillingInvoice $invoice = null, public ?string $payUrl = null, public ?string $why = null, public ?CarbonImmutable $at = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: match ($this->kind) {
            self::FAILED => __('No pudimos cobrar tu plan'),
            self::ENDED => __('Tu cobro automático terminó'),
            self::UPCOMING => __('El :date se cobra tu plan', ['date' => $this->at?->settings(['locale' => 'es'])->isoFormat('D [de] MMMM')]),
            default => __('Tu cobro automático está activo'),
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.subscription');
    }
}
