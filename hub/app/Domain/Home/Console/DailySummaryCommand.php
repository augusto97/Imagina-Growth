<?php

declare(strict_types=1);

namespace App\Domain\Home\Console;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Home\Support\DailySummary;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * El resumen de cada mañana de las conversaciones (0.15.0). Corre cada hora: a cada espacio de trabajo con chats en las
 * últimas 24 horas (o chats esperando) le toca entre las 7:00 y las 11:00 de su zona, una vez al día por persona.
 */
final class DailySummaryCommand extends Command
{
    protected $signature = 'igr:home:daily-summary {--now= : fecha y hora ISO para pruebas}';

    protected $description = 'Envía a dueños y administradores el resumen de la mañana de sus conversaciones (según «Mis avisos»).';

    public function handle(DailySummary $summary, Entitlements $entitlements): int
    {
        $now = is_string($this->option('now')) ? CarbonImmutable::parse($this->option('now')) : CarbonImmutable::now();
        $since = $now->subDay();
        $ids = DB::table('conversations')
            ->where(fn ($q) => $q->where('last_message_at', '>=', $since)
                ->orWhere(fn ($q) => $q->where('status', '!=', 'closed')->where(fn ($q) => $q->whereNotNull('awaiting_since')->orWhere('ai_hold', 'handoff'))))
            ->distinct()->pluck('workspace_id')->all();
        $sent = 0;
        foreach (Workspace::query()->whereIn('id', $ids)->get() as $workspace) {
            if (! $entitlements->allows($workspace, 'inbox')) {
                continue;
            }
            try {
                $sent += $summary->handle($workspace, $now);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->info("Resúmenes enviados: {$sent}");

        return self::SUCCESS;
    }
}
