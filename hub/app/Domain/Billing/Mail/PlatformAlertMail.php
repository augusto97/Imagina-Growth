<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Platform\Support\PlatformPanel;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso a quienes administran la plataforma: algo del servidor tiene un problema, o ya se resolvió (0.77.0, `PlatformAlerts`). */
final class PlatformAlertMail extends Mailable
{
    use Queueable;

    public function __construct(public string $key, public bool $solved, public string $title, public string $detail, public string $tab = 'doctor', public string $section = '') {}

    public function envelope(): Envelope
    {
        $app = PlatformBrandStore::name();

        return new Envelope(subject: $this->solved ? __('Resuelto en :app: :title', ['app' => $app, 'title' => $this->solvedTitle()]) : __('Revisa :app: :title', ['app' => $app, 'title' => $this->title]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.platform-alert', with: ['heading' => $this->solved ? $this->solvedTitle() : $this->title, 'url' => PlatformPanel::url($this->tab, $this->section)]);
    }

    private function solvedTitle(): string
    {
        return match ($this->key) {
            'backups' => __('Las copias de seguridad están al día'),
            'horizon' => __('Las colas están corriendo otra vez'),
            'scheduler' => __('Las tareas programadas están corriendo otra vez'),
            'database' => __('La base de datos responde otra vez'),
            'clickhouse' => __('La base de los eventos responde otra vez'),
            'ingest' => __('Los datos de los sitios entran al día'),
            'tasks' => __('Las tareas que fallaban ya salen bien'),
            'sheets' => __('Google Sheets ya está activo'),
            'mail' => __('Los correos de los negocios vuelven a entrar'),
            default => __('Las colas están al día'),
        };
    }
}
