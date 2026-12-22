<?php

declare(strict_types=1);

namespace App\Domain\Billing\Mail;

use App\Domain\Billing\Usage\UsageAlerts;
use App\Domain\Workspaces\Data\BrandingData;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class UsageAlertMail extends Mailable
{
    use BrandedMail, Queueable;

    public function __construct(
        public string $workspaceName, public string $metric, public int $value, public int $limit, public int $threshold,
        public BrandingData $brand, public string $url,
        // Solo el cupo de IA (`metric = ai_cost_usd`, 0.77.0): `value` es el porcentaje usado y `agent` qué pasa con el agente al
        // acabarse (`stops` se detiene, `own` sigue con la clave del negocio, `off` está apagado).
        public string $agent = 'off', public bool $canBringKey = false,
    ) {}

    public function envelope(): Envelope
    {
        if ($this->metric === UsageAlerts::AI) {
            return new Envelope(from: $this->brandFrom($this->brand), subject: $this->threshold >= 100
                ? __('Se acabó el cupo de IA de :workspace este mes', ['workspace' => $this->workspaceName])
                : __(':workspace ya usó el :pct % de su cupo de IA del mes', ['workspace' => $this->workspaceName, 'pct' => $this->threshold]));
        }
        if ($this->metric === UsageAlerts::OWN_AI) {
            return new Envelope(from: $this->brandFrom($this->brand), subject: $this->threshold >= 100
                ? __('La clave de IA de :workspace llegó a su tope del mes', ['workspace' => $this->workspaceName])
                : __('La clave de IA de :workspace ya pasó el :pct % de su tope del mes', ['workspace' => $this->workspaceName, 'pct' => $this->threshold]));
        }
        $subject = $this->threshold >= 100
            ? __(':workspace llegó al 100 % de :metric de su plan', ['workspace' => $this->workspaceName, 'metric' => __('billing.metric.'.$this->metric)])
            : __(':workspace va en el :pct % de :metric de su plan', ['workspace' => $this->workspaceName, 'pct' => $this->threshold, 'metric' => __('billing.metric.'.$this->metric)]);

        return new Envelope(from: $this->brandFrom($this->brand), subject: $subject);
    }

    public function content(): Content
    {
        return new Content(markdown: 'billing.mail.usage-alert');
    }
}
