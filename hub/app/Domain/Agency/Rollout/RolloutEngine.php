<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Jobs\RolloutClientJob;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Pii\Pii;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Llevar una mejora a varios clientes, uno por uno y en segundo plano (0.94.0, docs/diseno/para-la-agencia.md §2). Si uno falla, los demás siguen;
 * si el proceso muere a la mitad, `ResumeRolloutsCommand` lo retoma donde iba; y dos personas llevándola a la vez no la aplican dos veces.
 */
final class RolloutEngine
{
    /** Clientes en un mismo envío. */
    public const MAX = 200;

    public const TRIES = 3;

    /** Minutos sin moverse para darlo por interrumpido. */
    public const STUCK = 5;

    /** Lo que se le deja a un cliente antes de soltar su turno. */
    private const TURN = 180;

    public function __construct(
        private readonly TemplateVersions $versions,
        private readonly RolloutWorker $worker,
        private readonly ClientGates $gates,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  list<array{workspace: Workspace, unit: string, action: string}>  $picks
     *
     * @throws ValidationException
     */
    public function start(AgencyTemplate $template, array $picks, bool $publish, User $user): AgencyRollout
    {
        try {
            return Cache::lock('agency:rollout:template:'.$template->id, 30)->block(10, fn (): AgencyRollout => $this->open($template, $picks, $publish, $user));
        } catch (LockTimeoutException) {
            throw RolloutWorker::because('already_running');
        }
    }

    /** @param list<array{workspace: Workspace, unit: string, action: string}> $picks */
    private function open(AgencyTemplate $template, array $picks, bool $publish, User $user): AgencyRollout
    {
        $version = $this->versions->current($template);
        $units = TemplateUnits::of($version->payload);
        $busy = Row::query()->whereIn('rollout_id', AgencyRollout::query()->where('template_id', $template->id)->select('id'))->whereNotNull('doing')->get(['rollout_id', 'workspace_id', 'unit'])
            ->mapWithKeys(fn (Row $row): array => [$row->workspace_id.'|'.$row->unit => $row->rollout_id])->all();
        $rows = [];
        $running = null;
        foreach ($picks as $pick) {
            $key = $pick['workspace']->id.'|'.$pick['unit'];
            if (isset($busy[$key])) {
                $running = $busy[$key]; // ya se la está llevando otra persona

                continue;
            }
            if (isset($units[$pick['unit']])) {
                $rows[$key] = ['workspace_id' => $pick['workspace']->id, 'unit' => $pick['unit'], 'kind' => (string) $units[$pick['unit']]['kind'], 'action' => $pick['action']];
            }
        }
        if ($rows === []) {
            return $running !== null ? AgencyRollout::query()->findOrFail($running) : throw RolloutWorker::because('choose');
        }
        $clients = array_values(array_unique(array_column($rows, 'workspace_id')));
        if (count($clients) > self::MAX) {
            throw RolloutWorker::because('too_many', ['max' => self::MAX]);
        }

        return DB::transaction(function () use ($template, $version, $rows, $clients, $publish, $user): AgencyRollout {
            $rollout = AgencyRollout::query()->create(['account_id' => $template->account_id, 'template_id' => $template->id, 'name' => $template->name, 'kind' => $template->kind,
                'version' => $version->number, 'publish' => $publish, 'summary' => TemplateUnits::summary($version->changes ?? []), 'created_by' => $user->id]);
            foreach ($rows as $row) {
                Row::query()->create($row + ['rollout_id' => $rollout->id, 'doing' => Row::APPLY, 'asked_by' => $user->id]);
            }
            $this->audit->handle('agency.rollout_started', $template, ['name' => $template->name, 'clients' => count($clients)], null, (string) $template->account_id, $user->id);
            foreach ($clients as $id) {
                RolloutClientJob::dispatch($rollout->id, $id)->afterCommit();
            }

            return $rollout;
        });
    }

    /**
     * Publica lo que llegó como borrador. Sin decir en cuáles, solo donde nadie había cambiado nada.
     *
     * @param  list<string>|null  $workspaces  los ULID
     * @return int en cuántos clientes
     */
    public function publish(AgencyRollout $rollout, ?array $workspaces, User $user): int
    {
        $rows = $this->rows($rollout, $workspaces)->filter(fn (Row $row): bool => in_array($row->status, [Row::DRAFT, Row::WAITING], true)
            && ($workspaces !== null || ($row->action === Row::UPDATE && ($row->after['own'] ?? false) !== true)));

        return $this->queue($rollout, $rows, ['doing' => Row::PUBLISH, 'error' => null], $user);
    }

    /**
     * Otra vez, solo donde falló.
     *
     * @param  list<string>|null  $workspaces
     */
    public function retry(AgencyRollout $rollout, ?array $workspaces, User $user): int
    {
        return $this->queue($rollout, $this->rows($rollout, $workspaces)->where('status', Row::FAILED), ['status' => Row::PENDING, 'doing' => Row::APPLY, 'error' => null], $user);
    }

    /**
     * Vuelve a lo de antes en uno o en todos. `$force`: aunque la hayan vuelto a cambiar o la hayan prendido.
     *
     * @param  list<string>|null  $workspaces
     */
    public function undo(AgencyRollout $rollout, ?array $workspaces, User $user, bool $force = false): int
    {
        $rows = $this->rows($rollout, $workspaces)->filter(fn (Row $row): bool => $row->canUndo());
        if ($rows->isEmpty() && $workspaces !== null) {
            throw $this->rows($rollout, $workspaces)->contains(fn (Row $row): bool => in_array($row->status, Row::APPLIED, true) && $row->applied_at?->lte(now()->subDays(AgencyRollout::UNDO_DAYS)))
                ? RolloutWorker::because('too_late', ['days' => AgencyRollout::UNDO_DAYS]) : RolloutWorker::because('nothing_to_undo');
        }

        return $this->queue($rollout, $rows, ['doing' => Row::UNDO, 'forced' => $force, 'ask' => null, 'error' => null], $user);
    }

    /**
     * Las que no están en la cola, solo de clientes que siguen siendo de la agencia.
     *
     * @param  list<string>|null  $workspaces
     * @return Collection<int, Row>
     */
    private function rows(AgencyRollout $rollout, ?array $workspaces): Collection
    {
        return Row::query()->where('rollout_id', $rollout->id)->whereNull('doing')->when($workspaces !== null, fn ($q) => $q->whereIn('workspace_id', $workspaces))
            ->whereIn('workspace_id', Workspace::query()->where('account_id', $rollout->account_id)->select('id'))->orderBy('id')->get()->toBase();
    }

    /**
     * @param  Collection<int, Row>  $rows
     * @param  array<string, mixed>  $values
     */
    private function queue(AgencyRollout $rollout, Collection $rows, array $values, User $user): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }
        // Si otra persona lo pidió hace un segundo, esa fila ya está en la cola: aquí no entra dos veces.
        $done = Row::query()->whereKey($rows->pluck('id')->all())->whereNull('doing')->update($values + ['attempts' => 0, 'asked_by' => $user->id]);
        $clients = array_values(array_unique($rows->pluck('workspace_id')->all()));
        foreach ($done > 0 ? $clients : [] as $id) {
            RolloutClientJob::dispatch($rollout->id, $id);
        }

        return $done > 0 ? count($clients) : 0;
    }

    /**
     * Lo que haya en la cola para un cliente. Falso si otra mejora está entrando en este momento a ese cliente: hay que volver en un rato.
     */
    public function work(string $rolloutId, string $workspaceId): bool
    {
        $rollout = AgencyRollout::query()->find($rolloutId);
        if ($rollout === null) {
            return true;
        }
        $turn = Cache::lock('agency:rollout:client:'.$workspaceId, self::TURN);
        if (! $turn->get()) {
            return false;
        }
        try {
            $workspace = Workspace::query()->find($workspaceId);
            foreach (Row::query()->where('rollout_id', $rollout->id)->where('workspace_id', $workspaceId)->whereNotNull('doing')->orderBy('id')->get() as $row) {
                $this->one($rollout, $row, $workspace);
            }
        } finally {
            $turn->release();
        }

        return true;
    }

    private function one(AgencyRollout $rollout, Row $row, ?Workspace $workspace): void
    {
        if ($workspace === null || (string) $workspace->account_id !== $rollout->account_id || WorkspaceClosure::isClosed($workspace)) {
            $this->fail($row, (string) __('agency_rollout.errors.not_client'), Row::SKIPPED);

            return;
        }
        $user = User::query()->find($row->asked_by ?? $rollout->created_by);
        if ($user === null) {
            $this->fail($row, (string) __('agency_rollout.errors.interrupted'));

            return;
        }
        if ($row->attempts >= self::TRIES) {
            $this->fail($row, (string) __('agency_rollout.errors.interrupted'));

            return;
        }
        $row->increment('attempts');
        try {
            if ($row->doing === Row::UNDO) {
                $this->worker->undo($row, $rollout->template_id, $workspace, $user);

                return;
            }
            $template = $rollout->template_id === null ? null : AgencyTemplate::query()->find($rollout->template_id);
            $version = $template === null ? null : $this->versions->find($template, $rollout->version);
            $new = $version === null ? null : (TemplateUnits::of($version->payload)[$row->unit] ?? null);
            if ($version === null || $new === null) {
                throw RolloutWorker::because('template_gone');
            }
            if ($row->doing === Row::APPLY) {
                $why = $this->gates->load(collect([$workspace]))->why($workspace, $new, $row->action !== Row::ADD);
                if ($why !== null) {
                    throw ValidationException::withMessages(['piece' => $why]);
                }
                $this->worker->apply($row, $version, $new, $workspace, $user);
                if (! $rollout->publish || $row->status !== Row::DRAFT || $row->action !== Row::UPDATE || ($row->after['own'] ?? false) === true) {
                    return;
                }
                $row->forceFill(['doing' => Row::PUBLISH])->save();
            }
            $this->worker->publish($row, $version, $new, $workspace, $user);
        } catch (Throwable $e) {
            $this->fail($row, $this->why($e, $rollout, $workspace));
        }
    }

    /** Qué pasó, en palabras. Lo que no se esperaba queda en los registros, sin datos de nadie. */
    private function why(Throwable $e, AgencyRollout $rollout, Workspace $workspace): string
    {
        if ($e instanceof InvalidFlow) {
            $e = $e->toValidationException();
        }
        if ($e instanceof ValidationException) {
            return RolloutWorker::words($e);
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 404) {
            return (string) __('agency_rollout.errors.piece_gone');
        }
        // El mensaje de una consulta trae lo que se iba a guardar: se deja solo lo que dijo la base.
        $said = $e instanceof QueryException ? (string) $e->getPrevious()?->getMessage() : $e->getMessage();
        Log::error('igr.agency.rollout_failed', ['rollout' => $rollout->id, 'workspace' => $workspace->id, 'error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine(), 'message' => Pii::mask(mb_substr($said, 0, 300))]);

        return (string) __('agency_rollout.errors.unexpected');
    }

    /** Vuelve a leer la fila: lo que se alcanzó a poner en ella se deshizo con la transacción. */
    public function fail(Row $row, string $why, string $status = Row::FAILED): void
    {
        $fresh = Row::query()->find($row->id);
        $fresh?->forceFill(['status' => $fresh->status === Row::PENDING ? $status : $fresh->status, 'doing' => null, 'forced' => false, 'error' => mb_substr($why, 0, 500)])->save();
    }

    /**
     * Lo que se quedó a la mitad (el proceso murió): se retoma, y a la tercera se dice que se interrumpió.
     *
     * @return int cuántos clientes se retomaron
     */
    public function resume(?AgencyRollout $rollout = null): int
    {
        $stuck = Row::query()->whereNotNull('doing')->where('updated_at', '<', now()->subMinutes(self::STUCK))->when($rollout !== null, fn ($q) => $q->where('rollout_id', $rollout?->id))
            ->orderBy('updated_at')->limit(self::MAX)->get();
        $again = [];
        foreach ($stuck as $row) {
            if ($row->attempts >= self::TRIES) {
                $this->fail($row, (string) __('agency_rollout.errors.interrupted'));

                continue;
            }
            $row->touch();
            $again[$row->rollout_id.'|'.$row->workspace_id] = [$row->rollout_id, $row->workspace_id];
        }
        foreach ($again as [$id, $workspaceId]) {
            RolloutClientJob::dispatch($id, $workspaceId);
        }

        return count($again);
    }
}
