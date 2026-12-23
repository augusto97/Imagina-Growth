<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Predictions\Jobs;

use App\Domain\Intelligence\Predictions\Actions\RunPredictions;
use App\Domain\Intelligence\Predictions\Models\PredictionRun;
use App\Domain\Intelligence\Predictions\Support\MlClient;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Predicciones de un espacio de trabajo en la cola `analytics` (conexión `redis-long`, trabajo largo).
 *
 * Los pasos que fallan se repiten solos, a los 15 minutos, 1 hora y 4 horas (0.84.0, R17); si el valor futuro sigue sin
 * entrenarse, la corrida de cada noche lo intenta otra vez sin esperar al domingo. Cada tipo de corrida tiene su propio
 * candado: la de la noche en la cola ya no deja por fuera el entrenamiento.
 */
final class RunPredictionsJob implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Se repite solo si el proceso se corta (el servidor se reinicia); con un error espera a la noche siguiente (0.84.0). */
    public int $tries = 3;

    public int $maxExceptions = 1;

    public int $timeout = 1800;

    /** Minutos de espera antes de repetir los pasos que fallaron. */
    public const RETRY_MINUTES = [15, 60, 240];

    /** El candado no dura más que esto aunque el trabajo se pierda (la cola se vació). */
    public int $uniqueFor = 6 * 3600;

    public int $round = 1;

    /** @param list<string> $only */
    public function __construct(public string $workspaceIdValue, public bool $train = false, public array $only = [], int $round = 1)
    {
        $this->round = $round;
        $this->onConnection('redis-long');
        $this->onQueue('analytics');
    }

    public function uniqueId(): string
    {
        return 'predictions:'.$this->workspaceIdValue.':'.($this->train ? 'train' : 'nightly')
            .($this->only !== [] ? ':'.implode(',', $this->only) : '').($this->round > 1 ? ':'.$this->round : '');
    }

    /** La encola si no hay otra igual esperando o corriendo; false si ya se están calculando. */
    public static function start(string $workspaceId, bool $train): bool
    {
        $job = new self($workspaceId, $train);
        if (! (new UniqueLock(Cache::store()))->acquire($job)) {
            return false;
        }
        app(Dispatcher::class)->dispatch($job);

        return true;
    }

    /** @return 'train'|'nightly'|null la corrida completa que está en cola o en marcha */
    public static function running(string $workspaceId): ?string
    {
        foreach (['train' => true, 'nightly' => false] as $kind => $train) {
            $lock = Cache::lock(UniqueLock::getKey(new self($workspaceId, $train)));
            if ($lock instanceof Lock && $lock->isLocked()) {
                return $kind;
            }
        }

        return null;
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

    public function handle(RunPredictions $run, MlClient $ml): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        $pending = $this->only === [] && $ml->configured() && PredictionRun::latestOf($workspace->id, 'clv')?->status === 'failed';
        $train = $this->train || $pending;
        $failed = $this->failed($run->handle($workspace, $train, $this->only), $ml);
        $wait = self::RETRY_MINUTES[$this->round - 1] ?? null;
        if ($failed !== [] && $wait !== null) {
            self::dispatch($workspace->id, $train, $failed, $this->round + 1)->delay(now()->addMinutes($wait));
        }
    }

    /**
     * Los pasos que vale la pena repetir: el riesgo por reglas sale del mismo paso que la próxima compra, y sin el
     * servicio de predicciones instalado no hay nada que esperar.
     *
     * @param  array<string, string>  $result
     * @return list<string>
     */
    private function failed(array $result, MlClient $ml): array
    {
        $steps = array_map(fn (string $s) => $s === 'churn' ? 'edno' : $s, array_keys($result, 'failed', true));

        return array_values(array_unique(array_filter($steps, fn (string $s) => $s !== 'lifetime' || $ml->configured())));
    }
}
