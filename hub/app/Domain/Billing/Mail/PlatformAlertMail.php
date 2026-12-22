<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso a quienes administran la plataforma: copias, colas u Horizon con un problema, o ya resuelto (0.77.0, `PlatformAlerts`). */
final class PlatformAlertMail extends Mailable
{
    use Queueable;

    public function __construct(public string $key, public bool $solved, public string $title, public string $detail) {}

    public function envelope(): Envelope
    {
        $app = (string) config('app.name');

        return new Envelope(subject: $this->solved ? __('Resuelto en :app: :title', ['app' => $app, 'title' => $this->solvedTitle()]) : __('Revisa :app: :title', ['app' => $app, 'title' => $this->title]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.platform-alert', with: ['heading' => $this->solved ? $this->solvedTitle() : $this->title, 'url' => (string) config('app.url')]);
    }

    private function solvedTitle(): string
    {
        return match ($this->key) {
            'backups' => __('Las copias de seguridad están al día'),
            'horizon' => __('Las colas están corriendo otra vez'),
            default => __('Las colas están al día'),
        };
    }
}
