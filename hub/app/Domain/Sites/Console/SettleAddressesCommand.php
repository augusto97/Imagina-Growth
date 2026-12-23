<?php

declare(strict_types=1);

namespace App\Domain\Sites\Console;

use App\Domain\Sites\Addresses\DecideSiteAddress;
use App\Domain\Sites\Addresses\MoveEvidence;
use App\Domain\Sites\Health\HubOutage;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Pasa a su dirección nueva las tiendas que se mudaron y cuyo dueño no ha respondido, solo cuando es seguro (0.84.0,
 * `MoveEvidence`). Cada 10 minutos; mira únicamente los sitios con otra dirección esperando respuesta.
 */
final class SettleAddressesCommand extends Command
{
    protected $signature = 'igr:sites:settle-addresses';

    protected $description = 'Sigue en su dirección nueva a las tiendas que ya no envían desde la de siempre';

    public function handle(MoveEvidence $evidence, DecideSiteAddress $decide, CurrentWorkspace $current): int
    {
        $settling = HubOutage::settling();
        $ids = SiteAddress::withoutWorkspaceScope()->where('status', SiteAddress::PENDING)->where('no_auto', false)->whereNull('former_at')
            ->where('last_seen_at', '>', now()->subHours(MoveEvidence::ALIVE_HOURS))->distinct()->pluck('site_id');
        $moved = 0;
        KeepGoing::each('igr:sites:settle-addresses', Site::withoutWorkspaceScope()->whereIn('id', $ids)->get(), function (Site $site) use ($evidence, $decide, $current, $settling, &$moved): void {
            $workspace = Workspace::query()->find($site->workspace_id);
            if ($workspace === null) {
                return;
            }
            $current->run($workspace, function () use ($workspace, $site, $evidence, $decide, $settling, &$moved): void {
                foreach (SiteAddress::query()->where('site_id', $site->id)->where('status', SiteAddress::PENDING)->get() as $address) {
                    $reason = $evidence->reason($workspace, $site, $address, $settling);
                    if ($reason !== null) {
                        $moved += (int) $decide->auto($workspace, $site, $address, $reason);

                        return;
                    }
                }
            });
        }, fn (Site $site): array => ['workspace' => $site->workspace_id, 'site' => $site->id]);
        $this->info("Sitios en su dirección nueva: {$moved}");

        return self::SUCCESS;
    }
}
