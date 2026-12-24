<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Support\ConnectionAlerts;

/**
 * Cuándo una página de Facebook o una cuenta de LinkedIn deja de traer leads por algo que solo arregla una persona, y
 * cuándo vuelve (0.80.0). Al pasar a error se avisa una vez al equipo, con el mismo aviso de las conexiones; mientras siga en
 * error solo se actualiza el motivo, y sale el aviso si quedó pendiente (0.87.0). Debe correr dentro del contexto del espacio de trabajo.
 */
final class LeadSourceHealth
{
    public function __construct(private readonly ConnectionAlerts $alerts) {}

    public function broken(LeadAdSource $source, string $message): void
    {
        $message = mb_substr($message, 0, 500);
        // En la base y no en el modelo: varios leads que fallan a la vez dan un solo aviso, y una apagada a propósito sigue así.
        $first = LeadAdSource::query()->whereKey($source->id)->where('status', 'active')->update(['status' => 'error', 'last_error' => $message]) === 1;
        if (! $first) {
            LeadAdSource::query()->whereKey($source->id)->where('status', 'error')->update(['last_error' => $message]);
        }
        $source->refresh();
        if ($first || ($source->status === 'error' && $this->alerts->leadSourceHeld($source))) {
            $this->alerts->leadSource($source);
        }
    }

    public function working(LeadAdSource $source): void
    {
        if (LeadAdSource::query()->whereKey($source->id)->where('status', 'error')->update(['status' => 'active', 'last_error' => null]) === 1) {
            $source->refresh();
            $this->alerts->leadSourceHeld($source, working: true);
        }
    }
}
