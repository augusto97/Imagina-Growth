<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Addresses\RelocateSite;
use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Queries\ConnectOptions;
use App\Domain\Sites\Sales\SiteSales;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteKeys;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Crea una web con la línea de código (0.95.0, docs/diseno/en-cualquier-web.md §2). Queda `pending` hasta que alguien la vea funcionar (`SeeWebLine`).
 *
 * Una dirección que este negocio ya conoce no se repite: la conectada se queda como está; la que se desconectó o se quitó vuelve con la misma clave,
 * así que el código que siga pegado sirve; y una que tenía el plugin y ya no llega (cambió WordPress por Shopify) es la misma, con sus pedidos y sus
 * clientes. El candado va en la fila del negocio: dos personas que conectan la misma a la vez terminan en una sola.
 */
final class ConnectWeb
{
    public const ADDED = 'added';

    public const KNOWN = 'known';

    public const RESTORED = 'restored';

    public const SWITCHED = 'switched';

    public function __construct(private readonly RecordAuditLog $audit, private readonly RelocateSite $relocate, private readonly SiteSales $sales) {}

    /** @return array{0: Site, 1: self::ADDED|self::KNOWN|self::RESTORED|self::SWITCHED} */
    public function handle(Workspace $workspace, WebAddress $address, string $platform, string $via = WebInstall::CODE): array
    {
        $url = StoreAddress::parse($address->url);
        if ($url === null) {
            throw new \InvalidArgumentException('address');
        }

        return DB::transaction(function () use ($workspace, $url, $platform, $via): array {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $site = ConnectOptions::known($url);
            if ($site !== null && ($site->install === SiteCapabilities::SCRIPT ? $site->answers() : ! self::canSwitch($site))) {
                return [$site, self::KNOWN];
            }
            $what = $site === null ? self::ADDED : ($site->install === SiteCapabilities::SCRIPT ? self::RESTORED : self::SWITCHED);
            $site ??= new Site(['workspace_id' => $workspace->id, 'name' => WebAddress::labelOf($url->url), 'public_key' => SiteKeys::publicKey(), 'timezone' => $workspace->timezone, 'currency' => $workspace->currency]);
            $site->forceFill([
                'platform' => $platform, 'install' => SiteCapabilities::SCRIPT, 'status' => Site::STATUS_PENDING, 'connected_at' => null, 'script_seen_at' => null, 'removed_at' => null, 'alerts' => null,
                'url' => $url->url, 'host' => SiteKeys::host($url->url) ?? $url->host, 'address_auto' => null,
            ] + self::WITHOUT_PLUGIN);
            $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
            // Lo que se sabía de la línea era de antes; el enlace que ya tenga alguien para ponerla sigue sirviendo.
            WebInstall::for($site)->forceFill(['via' => $via, 'html_seen_at' => null, 'html_page' => null, 'checked_at' => null, 'last_check' => null, 'missing_since' => null, 'misses' => 0, 'fails' => 0, 'next_check_at' => null])->save();
            $this->audit->handle('site.web_'.$what, $site, ['host' => $site->host, 'platform' => $platform], $workspace->id, $workspace->account_id);
            $this->sales->include($site);

            return [$site, $what];
        });
    }

    /** ¿Se puede pasar del plugin a la línea? Solo si el plugin ya no llega: la quitaron, la desconectaron o lleva un día callada. */
    public static function canSwitch(Site $site): bool
    {
        return $site->install === SiteCapabilities::PLUGIN && (! $site->isActive() || $site->removed_at !== null
            || ($site->last_seen_at ?? $site->connected_at)?->lessThan(now()->subHours(SiteHealth::SERVER_SILENT_HOURS)));
    }

    /** Lo que solo tiene una web con el plugin. */
    private const WITHOUT_PLUGIN = [
        'rest_url' => null, 'secret' => null, 'secret_rotated_at' => null, 'previous_secret' => null, 'previous_secret_expires_at' => null, 'pending_secret' => null, 'pending_secret_at' => null,
        'plugin_version' => null, 'wp_version' => null, 'wc_version' => null, 'php_version' => null, 'capabilities' => null, 'health' => null, 'backfill_state' => null,
    ];
}
