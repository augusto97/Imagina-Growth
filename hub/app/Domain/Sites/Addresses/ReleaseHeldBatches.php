<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Jobs\RefreshSiteConfig;
use App\Domain\Sites\Jobs\SendSiteOrder;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Ingest\IngestStream;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Aplica lo que llegó desde la otra dirección (0.84.0): los lotes entran a la ingesta en su orden y se borran. Se puede
 * repetir (el `event_id` descarta lo que ya entró). Al terminar, la tienda lee sus ajustes en la dirección nueva y revisa su
 * catálogo, y si algo se borró antes sin aplicar, vuelve a mandar lo de esas fechas.
 */
final class ReleaseHeldBatches implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Segundos por corrida: con mucho guardado sigue en otra, sin ocupar la cola. */
    private const BUDGET = 40;

    public int $tries = 5;

    public int $timeout = 110;

    /** @param  string|null  $from  desde qué día se borró algo sin aplicar (AAAA-MM-DD) */
    public function __construct(public string $workspaceIdValue, public string $addressId, public ?string $from = null)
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(IngestStream $stream, CurrentWorkspace $current): void
    {
        $address = SiteAddress::query()->find($this->addressId);
        $site = $address !== null ? Site::query()->find($address->site_id) : null;
        if ($address === null || $site === null || ! in_array($address->status, [SiteAddress::CURRENT, SiteAddress::ALLOWED], true)) {
            return; // Cambió la respuesta antes de aplicarlo.
        }
        $wsChId = (int) $current->get()->ch_id;
        $deadline = microtime(true) + self::BUDGET;
        while (true) {
            if (microtime(true) > $deadline || $stream->backlogged($wsChId, false)) {
                self::dispatch($this->workspaceIdValue, $this->addressId, $this->from)->delay(now()->addSeconds(15));

                return;
            }
            $batch = DB::table('site_held_batches')->where('workspace_id', $this->workspaceIdValue)->where('address_id', $address->id)->orderBy('id')->first();
            if ($batch === null) {
                break;
            }
            $stream->push($site, $wsChId, SiteAddresses::unpack((string) $batch->payload));
            DB::table('site_held_batches')->where('id', $batch->id)->delete();
        }
        SiteAddress::query()->whereKey($address->id)->update(['held_events' => 0, 'held_bytes' => 0]);
        RefreshSiteConfig::dispatch($site->workspace_id, $site->id);
        SendSiteOrder::dispatch($site->workspace_id, $site->id, $this->from !== null ? 'backfill.start' : 'catalog.resync', $this->from !== null ? ['from' => $this->from] : []);
    }
}
