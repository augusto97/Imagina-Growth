<?php

declare(strict_types=1);

namespace App\Domain\Sites\Jobs;

use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Un formulario del sitio repartió todos los cupones del día (0.84.0): se le avisa al dueño una vez, fuera de la visita. */
final class AlertCouponCap implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public string $workspaceIdValue, public string $siteId, public string $widget, public string $widgetPublicId, public int $cap)
    {
        $this->onQueue('default');
    }

    public static function once(Site $site, string $widget, string $widgetPublicId, int $cap): void
    {
        if (Cache::add(RedisKey::for($site->workspace_id, 'coupon_cap:'.$widgetPublicId), 1, 86400)) {
            self::dispatch($site->workspace_id, $site->id, $widget, $widgetPublicId, $cap);
        }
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

    public function handle(CurrentWorkspace $current, SiteAlerts $alerts): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site !== null) {
            $alerts->couponCap($current->get(), $site, $this->widget, $this->widgetPublicId, $this->cap);
        }
    }
}
