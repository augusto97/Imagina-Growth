<?php

declare(strict_types=1);

namespace App\Domain\Sites\Console;

use App\Domain\Sites\Jobs\RefreshSiteConfig;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteConfig;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Encender los puntos, el saldo o las recomendaciones se ve en la tienda en minutos, no al otro día (0.78.0). Cada dos
 * minutos compara lo que el plugin leyó con lo que hoy le respondería el hub (`SiteConfig`) y, si no es lo mismo, le avisa
 * con `config.refresh`. Por comparación y no por cada pantalla que guarda: también cuenta un cambio de plan o de píxel.
 *
 * De cada cambio se avisa una vez (`told`): si la tienda no contesta, `RefreshSiteConfig` reintenta y la lectura diaria lo
 * toma igual. A un plugin que no conoce el comando no se le manda nada.
 */
final class PushSiteConfigCommand extends Command
{
    /** Avisos por pasada: al actualizar el hub cambia la respuesta de todos a la vez y se reparte en varias. */
    private const PER_RUN = 100;

    protected $signature = 'igr:sites:push-config';

    protected $description = 'Avisa a las tiendas cuyos ajustes cambiaron para que los lean ya';

    public function handle(SiteConfig $config, CurrentWorkspace $current): int
    {
        $told = 0;
        $sites = Site::withoutWorkspaceScope()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('id')->get()
            ->filter(fn (Site $s) => $s->can(SiteCapabilities::COMMANDS) && $s->commandsUrl() !== null && ! PluginRelease::behind($s, PluginRelease::CONFIG_REFRESH))
            ->groupBy('workspace_id');
        foreach (Workspace::query()->whereIn('id', $sites->keys()->all())->get() as $workspace) {
            foreach ($sites->get($workspace->id, []) as $site) {
                if ($told >= self::PER_RUN) {
                    break 2;
                }
                try {
                    $told += $current->run($workspace, fn (): int => $this->tell($site, SiteConfig::hash($config->for($site, $workspace)))) ? 1 : 0;
                } catch (Throwable $e) {
                    report($e);
                    Log::warning('igr.sites.push_config_failed', ['site' => $site->id, 'error' => Pii::error($e, 300)]);
                }
            }
        }
        $this->info("Tiendas avisadas: {$told}");

        return self::SUCCESS;
    }

    private function tell(Site $site, string $hash): int
    {
        if (in_array($hash, SiteConfig::seen($site), true)) {
            return 0;
        }
        SiteConfig::remember($site, 'told', $hash);
        RefreshSiteConfig::dispatch($site->workspace_id, $site->id);

        return 1;
    }
}
