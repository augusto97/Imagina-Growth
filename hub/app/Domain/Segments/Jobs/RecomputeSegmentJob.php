<?php

declare(strict_types=1);

namespace App\Domain\Segments\Jobs;

use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Segments\Support\DependencyIndex;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Recálculo completo de un segmento (al guardarlo, a pedido o cada noche). Hay un solo trabajo por segmento: quien necesita
 * decir si los que entran ahora cuentan para las automatizaciones (guardar el segmento, el final de una importación) lo pide
 * con `request`, y el que ya estaba esperando o corriendo lo cumple (0.84.0). Antes ese pedido se perdía: el que esperaba metía
 * a todos los importados y el que corría dejaba el grupo con las condiciones viejas hasta la noche.
 */
final class RecomputeSegmentJob implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public string $workspaceIdValue, public string $segmentId, public bool $emit = true)
    {
        $this->onQueue('analytics'); // hub/CLAUDE.md §15: recálculo completo, pesado
    }

    /** @param  bool  $emit  los que entran o salen ahora avisan a las automatizaciones */
    public static function request(string $workspaceId, string $segmentId, bool $emit): void
    {
        DB::afterCommit(function () use ($workspaceId, $segmentId, $emit): void {
            Cache::put(self::askKey($workspaceId, $segmentId), ($emit ? 'emit:' : 'quiet:').Str::random(12), 3600);
            self::dispatch($workspaceId, $segmentId, $emit);
        });
    }

    private static function askKey(string $workspaceId, string $segmentId): string
    {
        return 'igr-segment-ask:'.$workspaceId.':'.$segmentId;
    }

    public function uniqueId(): string
    {
        return $this->segmentId;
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

    public function handle(RecomputeSegment $recompute): void
    {
        $segment = Segment::query()->find($this->segmentId);
        if ($segment === null) {
            return;
        }
        $wasComputed = $segment->last_computed_at !== null;
        $key = self::askKey($this->workspaceIdValue, $this->segmentId);
        $asked = false;
        // Un pedido que llega mientras se calcula se hace enseguida, con las condiciones de ahora.
        for ($i = 0; $i < 3; $i++) {
            $ask = Cache::get($key);
            $asked = $asked || $ask !== null;
            $recompute->handle($i === 0 ? $segment : $segment->refresh(), is_string($ask) ? str_starts_with($ask, 'emit:') : $this->emit);
            if (Cache::get($key) === $ask) {
                Cache::forget($key);
                break;
            }
        }
        // Los grupos que dependen de este quedan al día sin arrancar sus automatizaciones: nadie lo pidió para ellos. El cálculo de
        // la noche los habría metido a todos de golpe.
        foreach ($asked ? SegmentUsage::dependents($segment) : [] as $dependent) {
            self::request($this->workspaceIdValue, $dependent->id, false);
        }
        if (! $wasComputed) {
            DependencyIndex::forget($this->workspaceIdValue); // ya cuenta para el tiempo real
        }
    }
}
