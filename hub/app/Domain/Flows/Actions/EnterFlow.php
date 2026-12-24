<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\LiveRunHint;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Flows\Support\TriggerQuote;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Entrada de un contacto a un flujo (hub/CLAUDE.md §7, «Entrada»):
 *
 * 1. El flujo está activo y tiene una versión publicada.
 * 2. Política de reentrada: una vez, cada N días o siempre; nunca dos runs vivos
 *    del mismo flujo para el mismo contacto. Si empezó por una cita, un pedido, un
 *    envío o una suscripción, nunca dos por esa misma cosa (0.84.0, `RunSubject`); una
 *    cotización mandada por el chat sigue donde iba la de la etapa (0.92.0, `TriggerQuote`).
 * 3. Exclusión mutua: no entra si está vivo en un flujo excluyente.
 * 4. Sorteo del grupo de control (`holdout_pct`).
 * 5. `trigger_key` única por flujo: el mismo evento nunca crea dos runs.
 *
 * Emite flow.entered (salvo en las pruebas). Devuelve null si no entra. Quien mete a muchos de una vez los mete con `together`.
 */
final class EnterFlow
{
    private const LOCK_SECONDS = 10;

    /** @var list<array{event: string, properties: array<string, mixed>, contact_id: string|null, at?: CarbonInterface|null}>|null los `flow.entered` que salen juntos */
    private ?array $held = null;

    public function __construct(private readonly HubEvents $events) {}

    /**
     * Varias entradas seguidas (0.93.0): sus `flow.entered` salen juntos al final, en una sola escritura. Cada escritura suelta espera a la base
     * de los eventos casi una décima de segundo, y con cien personas eran diez.
     *
     * @template T
     *
     * @param  Closure(): T  $entries
     * @return T
     */
    public function together(Workspace $workspace, Closure $entries): mixed
    {
        $this->held = [];
        try {
            return $entries();
        } finally {
            $items = $this->held ?? [];
            $this->held = null;
            if ($items !== []) {
                try {
                    $this->events->emitMany($workspace, $items);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }

    /** @param array<string, mixed> $context */
    public function handle(Flow $flow, string $contactId, string $triggerKey, array $context, bool $test = false, ?FlowVersion $version = null): ?FlowRun
    {
        if (! $test && ! $flow->isActive()) {
            return null;
        }
        $version ??= $flow->currentVersion();
        $entry = $version?->parsed()->entry();
        if ($version === null || $entry === null) {
            return null;
        }
        $contact = Contact::query()->find($contactId);
        if ($contact === null) {
            return null;
        }
        if ($contact->getAttribute('merged_into_id') !== null) {
            $contactId = (string) $contact->getAttribute('merged_into_id');
        }

        $subject = RunSubject::ofContext($context);
        // Espera más de lo que dura el candado: el de un proceso que murió vence y esta persona entra (0.84.0; antes, a los 5 s se
        // perdía su entrada sin decirlo). Si Redis falla, el error sale: el trabajo de la cola lo vuelve a intentar.
        $lock = Cache::lock('flowenter:'.$flow->id.':'.$contactId, self::LOCK_SECONDS);
        $lock->block(self::LOCK_SECONDS + 2);
        try {
            if (! $test && ! $this->allowed($flow, $contactId, $subject)) {
                return null;
            }
            $holdout = ! $test && $flow->holdout_pct > 0 && random_int(1, 100) <= $flow->holdout_pct;
            try {
                $run = FlowRun::query()->create([
                    'workspace_id' => $flow->workspace_id,
                    'flow_id' => $flow->id,
                    'flow_version_id' => $version->id,
                    'contact_id' => $contactId,
                    'status' => FlowRun::ACTIVE,
                    'current_node_id' => $entry,
                    'next_run_at' => now(),
                    'context' => $context + ['_attempt' => [$entry => 1]],
                    'trigger_key' => mb_substr($triggerKey, 0, 190),
                    'is_holdout' => $holdout,
                    'started_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return null; // el mismo disparador ya creó su run
            }
            if (! $test) {
                LiveRunHint::mark($flow->workspace_id, $flow->id, $contactId, $subject);
            }
        } finally {
            $lock->release();
        }

        if (! $test && $subject !== null) {
            TriggerQuote::takeOver($flow, $run, $subject);
        }
        if (! $test) {
            FlowHealth::entered($flow, $triggerKey);
            $properties = array_filter([
                'flow_id' => $flow->publicId(),
                'flow_name' => mb_substr($flow->name, 0, 200),
                'version' => $version->version,
                'run_id' => $run->publicId(),
                'is_holdout' => $holdout,
                'trigger' => isset($context['trigger']) ? mb_substr((string) $context['trigger'], 0, 64) : null,
                'template_key' => $flow->template_key,
            ], fn ($v) => $v !== null);
            if ($this->held !== null) {
                $this->held[] = ['event' => 'flow.entered', 'properties' => $properties, 'contact_id' => $contactId, 'at' => now()];

                return $run;
            }
            $workspace = Workspace::query()->find($flow->workspace_id);
            if ($workspace !== null) {
                try {
                    $this->events->emit($workspace, 'flow.entered', $properties, $contactId);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $run;
    }

    private function allowed(Flow $flow, string $contactId, ?RunSubject $subject): bool
    {
        // Las pruebas y las salidas por el filtro de entrada no cuentan para la reentrada. Tampoco la que ya no hacía falta antes del primer
        // paso (0.93.0): le contestaron mientras entraba, y a esa persona no se le hizo nada.
        $previous = FlowRun::query()->where('flow_id', $flow->id)->where('contact_id', $contactId)
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->where(fn ($q) => $q->whereNull('exit_reason')->orWhereNotIn('exit_reason', ['filter', WatchedRun::REASON])
                ->orWhere(fn ($q) => $q->where('exit_reason', WatchedRun::REASON)->whereExists(fn ($s) => $s->selectRaw('1')->from('flow_run_steps')->whereColumn('flow_run_steps.run_id', 'flow_runs.id'))));
        // Con dos citas, dos pedidos o dos envíos a la vez, cada uno tiene su recorrido (0.84.0).
        foreach ((clone $previous)->whereIn('status', FlowRun::LIVE)->get(['id', 'context']) as $live) {
            if (RunSubject::clash($subject, RunSubject::ofRun($live)) && ! TriggerQuote::takesOver($subject, $live)) {
                LiveRunHint::mark($flow->workspace_id, $flow->id, $contactId, RunSubject::ofRun($live));

                return false;
            }
        }
        $policy = (array) ($flow->reentry_policy ?? ['mode' => 'once']);
        $mode = $policy['mode'] ?? 'once';
        if ($mode === 'once' && (clone $previous)->exists()) {
            return false;
        }
        if (TriggerQuote::oneEach($flow, $subject)) {
            if ((clone $previous)->get(['id', 'context'])->contains(fn (FlowRun $run): bool => $subject?->is(RunSubject::ofRun($run)) === true)) {
                return false;
            }
        } elseif ($mode === 'every_days' && (clone $previous)->where('started_at', '>=', now()->subDays(max(1, (int) ($policy['days'] ?? 30))))->exists()) {
            return false;
        }
        $exclusions = array_values(array_filter((array) ($flow->exclusions ?? []), 'is_string'));
        if ($exclusions !== [] && FlowRun::query()->whereIn('flow_id', $exclusions)->where('contact_id', $contactId)->whereIn('status', FlowRun::LIVE)->exists()) {
            return false;
        }

        return true;
    }
}
