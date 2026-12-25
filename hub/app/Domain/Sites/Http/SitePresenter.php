<?php

declare(strict_types=1);

namespace App\Domain\Sites\Http;

use App\Domain\Sites\Addresses\SiteAddressView;
use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Web\WebSiteView;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Controllers\Spa\Concerns\Presenters;

/** Una web completa para su pantalla (0.95.0): la misma para `SiteController` y `WebSiteController`. Con la línea de código lleva `web`; sin ella, null. */
final class SitePresenter
{
    public function __construct(private readonly SiteHealth $health) {}

    /** @return array<string, mixed> */
    public function detail(Workspace $workspace, Site $site): array
    {
        $line = $site->install === SiteCapabilities::SCRIPT;

        return Presenters::site($site, detail: true) + [
            'health_status' => $this->health->forSite($workspace, $site),
            'addresses' => $line ? [] : SiteAddressView::for($site),
            'moved' => $line ? null : SiteAddressView::moved($site),
            'web' => $line ? WebSiteView::for($site) : null,
        ];
    }
}
