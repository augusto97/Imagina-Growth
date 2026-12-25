<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Jobs\DetectBrandKitJob;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * La línea de código se vio en una de las direcciones de la web (0.95.0): en una visita (`WebVisits`, `BrowserIngestController`) o escrita en la
 * página (`CheckWebLine`, con `visit: false`). La primera vez la conecta; hasta entonces la web está `pending` y en las pantallas falta pegar el
 * código. Después solo se anota la hora de la visita, como mucho cada diez minutos: verla escrita no es una visita y lo guarda `web_installs`. Una
 * web que alguien desconectó no vuelve sola porque el código siga en la página.
 */
final class SeeWebLine
{
    private const EVERY_MINUTES = 10;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  bool  $visit  alguien la abrió; si no, se vio escrita en la página
     * @return bool si con esto quedó conectada
     */
    public function handle(Site $site, bool $visit = true): bool
    {
        if ($site->install !== SiteCapabilities::SCRIPT || ! $site->answers()) {
            return false;
        }
        if ($site->isActive()) {
            if (! $visit) {
                return false;
            }
            if ($site->script_seen_at === null || $site->script_seen_at->lessThan(now()->subMinutes(self::EVERY_MINUTES))) {
                $this->write($site, Site::STATUS_CONNECTED, ['script_seen_at' => now()]);
            }

            return false;
        }
        // Muchas visitas a la vez: la conecta una sola.
        if (! $this->write($site, Site::STATUS_PENDING, ['status' => Site::STATUS_CONNECTED, 'connected_at' => now(), 'script_seen_at' => $visit ? now() : null, 'updated_at' => now()])) {
            return false;
        }
        $workspace = Workspace::query()->findOrFail($site->workspace_id);
        $this->audit->handle('site.connected', $site, ['host' => $site->host, 'install' => $site->install], $workspace->id, $workspace->account_id);
        if (DetectBrandKitJob::shouldRunOnConnect($workspace)) {
            DetectBrandKitJob::dispatch($workspace->id, $site->id);
        }

        return true;
    }

    /** @param  array<string, mixed>  $values */
    private function write(Site $site, string $from, array $values): bool
    {
        $changed = DB::table('sites')->where('id', $site->id)->where('workspace_id', $site->workspace_id)->where('install', SiteCapabilities::SCRIPT)
            ->when($from === Site::STATUS_PENDING, fn ($q) => $q->where('status', $from))->update($values) === 1;
        if ($changed) {
            $site->forceFill(array_diff_key($values, ['updated_at' => true]))->syncOriginal();
        }

        return $changed;
    }
}
