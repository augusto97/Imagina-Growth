<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Health\HubOutage;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Le pregunta al dueño qué es la dirección nueva (0.84.0): aviso en la app y correo, fuera de la petición del plugin. Si ya se
 * sabe que la tienda se mudó (`MoveEvidence`), no se pregunta: se sigue en la nueva y se le cuenta.
 */
final class AskAboutSiteAddress implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $workspaceIdValue, public string $addressId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SiteAlerts $alerts, CurrentWorkspace $current, MoveEvidence $evidence, DecideSiteAddress $decide): void
    {
        $address = SiteAddress::query()->find($this->addressId);
        $site = $address !== null && $address->status === SiteAddress::PENDING ? Site::query()->find($address->site_id) : null;
        if ($address === null || $site === null || ! $site->isActive()) {
            return;
        }
        /** @var Workspace $workspace */
        $workspace = $current->get();
        $reason = $evidence->reason($workspace, $site, $address, HubOutage::settling());
        if ($reason === null || ! $decide->auto($workspace, $site, $address, $reason)) {
            $alerts->address($workspace, $site, $address);
        }
    }
}
