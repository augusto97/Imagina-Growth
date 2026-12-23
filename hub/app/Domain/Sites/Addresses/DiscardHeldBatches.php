<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Models\SiteAddress;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Borra por tandas lo que mandó una copia de prueba (0.84.0). */
final class DiscardHeldBatches implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const CHUNK = 200;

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

    public function handle(): void
    {
        while (SiteAddress::query()->whereKey($this->addressId)->where('status', SiteAddress::COPY)->exists()) {
            if (DB::table('site_held_batches')->where('workspace_id', $this->workspaceIdValue)->where('address_id', $this->addressId)->limit(self::CHUNK)->delete() < self::CHUNK) {
                return;
            }
        }
    }
}
