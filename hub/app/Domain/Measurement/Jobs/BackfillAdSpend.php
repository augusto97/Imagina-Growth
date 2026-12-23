<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Jobs;

use App\Domain\Measurement\AdSpend\ImportAdSpend;
use App\Domain\Measurement\AdSpend\SpendHistory;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * La historia del gasto de una cuenta de anuncios (0.75.0): cada vuelta trae unos días, del más nuevo al más viejo, y
 * encola la siguiente con una pausa, para no pasar los límites de cada API. Si una falla, pide menos días y espera más;
 * después de las esperas deja el motivo y lo retoma la importación de la noche.
 */
final class BackfillAdSpend implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const PAUSE_SECONDS = 5;

    /** Esperas después de cada fallo seguido, en segundos. */
    private const WAITS = [300, 1800, 7200];

    /** Si el proceso se corta (el servidor se reinicia), la cadena sigue desde `spend_from` (0.84.0). */
    public int $tries = 3;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public function __construct(public string $workspaceIdValue, public string $destinationId, public int $days = SpendHistory::CHUNK, public int $failures = 0)
    {
        $this->onQueue('analytics');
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

    public function handle(SpendHistory $history, ImportAdSpend $import): void
    {
        // Dos guardados seguidos encolan dos cadenas: con el candado sigue una sola.
        $lock = Cache::lock(RedisKey::for($this->workspaceIdValue, 'adspend:'.$this->destinationId), $this->timeout);
        if (! $lock->get()) {
            return;
        }
        $next = null;
        try {
            $destination = AdDestination::query()->find($this->destinationId);
            if ($destination === null || ! $destination->isActive() || $destination->spend_filled_at !== null || ! $import->supports($destination)) {
                return;
            }
            $yesterday = CarbonImmutable::yesterday();
            $target = SpendHistory::target($destination, $yesterday);
            $to = $destination->spend_from?->subDay() ?? $yesterday;
            if ($to->greaterThanOrEqualTo($target)) {
                try {
                    $history->import($destination, $to->subDays($this->days - 1)->max($target), $to);
                } catch (Throwable) {
                    $next = isset(self::WAITS[$this->failures]) ? [self::WAITS[$this->failures], max(1, intdiv($this->days, 2)), $this->failures + 1] : null;

                    return;
                }
            }
            if ($destination->spend_from !== null && $destination->spend_from->greaterThan($target)) {
                $next = [self::PAUSE_SECONDS, $this->days, 0];
            } else {
                $destination->forceFill(['spend_filled_at' => now()])->save();
            }
        } finally {
            $lock->release();
            if ($next !== null) {
                self::dispatch($this->workspaceIdValue, $this->destinationId, $next[1], $next[2])->delay($next[0]);
            }
        }
    }
}
