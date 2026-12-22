<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Workspaces\Data\BrandingData;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Storage;

/** «Recibimos tu pago» (0.74.0), con la factura pagada adjunta. */
final class PaymentReceivedMail extends Mailable
{
    use BrandedMail, Queueable;

    public function __construct(
        public BillingInvoice $invoice, public string $accountName, public BrandingData $brand, public string $url, public string $provider, public ?CarbonImmutable $nextCharge = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: __('Recibimos tu pago: factura :number', ['number' => $this->invoice->number]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.payment-received');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $path = $this->invoice->pdf_path;

        return $path !== null && Storage::disk('local')->exists($path)
            ? [Attachment::fromStorageDisk('local', $path)->as($this->invoice->number.'.pdf')->withMime('application/pdf')]
            : [];
    }
}
