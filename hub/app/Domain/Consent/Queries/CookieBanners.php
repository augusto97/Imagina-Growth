<?php

declare(strict_types=1);

namespace App\Domain\Consent\Queries;

use App\Analytics\Ch;
use App\Domain\Consent\Support\ConsentMode;
use App\Domain\Consent\Support\CookieBanner;
use App\Domain\Consent\Support\OwnBanner;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * El consentimiento de cookies a la vista (0.84.0, auditoría S20 y mejora 4): qué aviso tiene cada sitio, si se puede leer y qué
 * parte de las páginas que se ven se mide.
 *
 * Quien no aceptó (o dijo que no) solo manda la página vista, sin identificador (cumplimiento.md §3.3): por eso «lo que se mide»
 * son las páginas vistas con identificador, de los últimos 30 días. No es cuántas personas aceptan: sin identificador no se
 * pueden contar personas.
 */
final class CookieBanners
{
    public const DAYS = 30;

    /** Con menos páginas vistas la cifra no dice nada. */
    public const MIN_VIEWS = 50;

    /** @return array{days: int, sites: list<array{id: string, host: string, banner: string|null, reads: string, mode: string, measured: float|null, own: bool, can_own: bool, old_plugin: bool}>} */
    public function handle(Workspace $workspace): array
    {
        $chosen = ConsentMode::chosen($workspace);
        $sites = Site::query()->listed()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('host')->get();
        $views = $sites->isEmpty() ? [] : $this->views($workspace);

        return ['days' => self::DAYS, 'sites' => array_values($sites->map(function (Site $site) use ($chosen, $views): array {
            $seen = $views[(int) $site->ch_id] ?? null;
            $about = CookieBanner::describe($site, $chosen);

            return ['id' => $site->publicId(), 'host' => $site->host] + $about + [
                'measured' => $seen !== null && $seen['views'] >= self::MIN_VIEWS ? round($seen['known'] / $seen['views'], 2) : null,
                // Nuestro aviso (0.95.0): en una web con la línea de código se enciende aquí; con el plugin, en su WordPress.
                'own' => OwnBanner::on($site), 'can_own' => $site->install === SiteCapabilities::SCRIPT,
                // Los de antes de la 0.1.30 reconocen menos avisos: «no vemos ninguno» puede ser eso.
                'old_plugin' => $about['reads'] === 'none' && PluginRelease::behind($site, PluginRelease::COOKIE_BANNERS),
            ];
        })->all())];
    }

    /** @return array<int, array{views: int, known: int}> por sitio (`ch_id`); vacío si no se puede saber ahora */
    private function views(Workspace $workspace): array
    {
        try {
            /** @var array<int, array{views: int, known: int}> */
            return Cache::remember('ws:'.$workspace->id.':consent:measured', 900, function () use ($workspace): array {
                $out = [];
                foreach (Ch::forWorkspace($workspace)->select(
                    "SELECT site_id, count() AS views, countIf(anonymous_id != '') AS known FROM events
                     WHERE workspace_id = {workspace_id:UInt32} AND event = 'page.viewed' AND source_type = 'browser' AND occurred_at >= {since:DateTime}
                     GROUP BY site_id",
                    ['since' => CarbonImmutable::now()->subDays(self::DAYS)->utc()->format('Y-m-d H:i:s')],
                ) as $row) {
                    $out[(int) $row['site_id']] = ['views' => (int) $row['views'], 'known' => (int) $row['known']];
                }

                return $out;
            });
        } catch (Throwable) {
            return []; // ClickHouse no responde: la lista sale igual, sin la cifra.
        }
    }
}
