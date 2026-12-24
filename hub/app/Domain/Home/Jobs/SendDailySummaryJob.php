<?php

declare(strict_types=1);

namespace App\Domain\Home\Jobs;

use App\Domain\Home\Morning\DailySummary;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * El resumen de la mañana de un negocio (0.89.0): `igr:home:daily-summary` encola uno por negocio, así uno lento o caído no atrasa a los
 * demás. No se reintenta: lo que no salió se intenta en la vuelta de la hora siguiente (`DailySummary`).
 */
final class SendDailySummaryJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    /** Si un trabajador muere con el candado puesto, se libera antes de la vuelta siguiente. */
    public int $uniqueFor = 3300;

    /** @param string|null $now fecha y hora ISO, para pruebas */
    public function __construct(public string $workspaceId, public ?string $now = null) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(DailySummary $summary): void
    {
        $workspace = Workspace::query()->where('status', 'active')->find($this->workspaceId);
        if ($workspace !== null) {
            $summary->handle($workspace, $this->now !== null ? CarbonImmutable::parse($this->now) : null);
        }
    }
}
