<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Console;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Jobs\ProcessKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;

/**
 * Vuelve a leer las páginas web de la biblioteca una vez a la semana (0.78.0, inteligencia.md §6.8): antes solo se leían al
 * agregarlas y el agente seguía diciendo un precio viejo. El programador lo corre cada hora y a cada negocio le toca a las
 * 9 de la mañana (así el aviso no llega de madrugada). No usa IA. Las páginas van de a una cada 20 segundos, para no cargar
 * el sitio del cliente; la que no se pudo leer se intenta al otro día y mientras tanto vale lo que decía.
 */
final class RefreshWebPagesCommand extends Command
{
    protected $signature = 'igr:knowledge:refresh-web {--now : sin esperar la hora de cada negocio}';

    protected $description = 'Vuelve a leer las páginas web de la biblioteca del agente que llevan una semana sin leerse';

    private const EVERY_DAYS = 7;

    private const HOUR = 9;

    private const PER_RUN = 100;

    private const SPACING = 20;

    public function handle(): int
    {
        $due = fn () => KnowledgeSource::withoutWorkspaceScope()->where('kind', 'web')
            ->whereIn('status', [KnowledgeSource::STATUS_READY, KnowledgeSource::STATUS_FAILED])->where('synced_at', '<=', now()->subDays(self::EVERY_DAYS));
        $on = AgentSettings::withoutWorkspaceScope()->where('enabled', true)->pluck('workspace_id')->all();
        $ids = array_values(array_intersect($due()->distinct()->pluck('workspace_id')->all(), $on));
        $queued = 0;
        foreach (Workspace::query()->whereIn('id', $ids)->where('status', 'active')->get() as $workspace) {
            if (! $this->option('now') && (int) now()->setTimezone($workspace->timezone ?: 'America/Bogota')->format('G') !== self::HOUR) {
                continue;
            }
            $pages = $due()->where('workspace_id', $workspace->id)->orderBy('synced_at')->limit(self::PER_RUN)->pluck('id')->all();
            foreach ($pages as $i => $id) {
                dispatch(ProcessKnowledgeSource::again($workspace->id, (string) $id))->delay($i * self::SPACING);
                $queued++;
            }
        }
        $this->line("Páginas por releer: {$queued}");

        return self::SUCCESS;
    }
}
