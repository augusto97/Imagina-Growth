<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Jobs;

use App\Domain\Intelligence\Ai\Keys\Actions\SyncAiModelPrices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Trae la lista de precios fuera de la petición (0.71.0) cuando un negocio conecta una clave y la lista no está o es
 * vieja (`stale`), para no esperar a la vuelta diaria de `igr:ai:prices`.
 */
final class SyncAiModelPricesJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Días tras los que la lista se considera vieja. */
    public const STALE_DAYS = 3;

    public int $tries = 2;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public static function stale(): bool
    {
        $last = DB::table('ai_model_prices')->max('synced_at');

        return $last === null || now()->subDays(self::STALE_DAYS)->greaterThan((string) $last);
    }

    public function handle(SyncAiModelPrices $sync): void
    {
        $sync->handle();
    }
}
