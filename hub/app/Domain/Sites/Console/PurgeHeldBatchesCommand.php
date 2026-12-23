<?php

declare(strict_types=1);

namespace App\Domain\Sites\Console;

use App\Domain\Sites\Models\SiteAddress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Borra lo que llegó desde otra dirección y nadie respondió en `igr.ingest.held_days` días (0.84.0): lleva datos de clientes y
 * no se queda para siempre. La dirección recuerda cuánto se borró y desde cuándo: si después resulta que la tienda se mudó, se
 * le vuelve a pedir (`DecideSiteAddress`). Cada noche.
 */
final class PurgeHeldBatchesCommand extends Command
{
    private const CHUNK = 200;

    protected $signature = 'igr:sites:purge-held';

    protected $description = 'Borra los datos guardados de otras direcciones que nadie respondió a tiempo';

    public function handle(): int
    {
        $limit = now()->subDays(max(1, (int) config('igr.ingest.held_days')));
        $deleted = 0;
        do {
            $rows = DB::table('site_held_batches')->where('created_at', '<', $limit)->orderBy('id')->limit(self::CHUNK)->get(['id', 'address_id', 'events', 'bytes', 'created_at']);
            foreach ($rows->groupBy('address_id') as $addressId => $batches) {
                DB::transaction(function () use ($addressId, $batches): void {
                    $address = SiteAddress::withoutWorkspaceScope()->lockForUpdate()->find($addressId);
                    DB::table('site_held_batches')->whereIn('id', $batches->pluck('id'))->delete();
                    $address?->forceFill([
                        'held_events' => max(0, $address->held_events - (int) $batches->sum('events')),
                        'held_bytes' => max(0, $address->held_bytes - (int) $batches->sum('bytes')),
                        'lost_events' => $address->lost_events + (int) $batches->sum('events'),
                        'lost_from' => $address->lost_from ?? $batches->min('created_at'),
                    ])->save();
                });
            }
            $deleted += $rows->count();
        } while ($rows->count() === self::CHUNK);
        $this->info("Lotes vencidos: {$deleted}");

        return self::SUCCESS;
    }
}
