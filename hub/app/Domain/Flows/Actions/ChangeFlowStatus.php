<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\ThresholdEntry;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Flows\Watches\WatchList;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Activar, pausar o archivar. Pausar deja los runs donde van (al reactivar
 * siguen); archivar los termina con motivo `manual`.
 *
 * Al activar (0.78.0), qué hacer con lo que estaba quieto lo decide la persona: `$waiting` termina (`FINISH`) a quienes
 * quedaron a medias en la pausa, o solo a los que ya debían seguir hace días (`STALE`, las estrategias, que no preguntan);
 * `$onlyNew` deja por fuera a quienes ya cumplen el umbral. Lo que ya llevaba su tiempo «Cuando algo no pasa» (0.93.0) queda por fuera
 * siempre, salvo con `$onlyNew` en false.
 */
final class ChangeFlowStatus
{
    public const FINISH = 'finish';

    public const STALE = 'stale';

    /** Con `STALE`: un mensaje que debía salir hace más de estos días ya no viene al caso. */
    public const STALE_DAYS = 2;

    public function __construct(
        private readonly TriggerIndex $index,
        private readonly FinishRun $finish,
        private readonly RecordAuditLog $audit,
    ) {}

    /** @throws InvalidFlow */
    public function handle(Flow $flow, string $status, ?string $waiting = null, ?bool $onlyNew = null): Flow
    {
        if ($status === Flow::ACTIVE) {
            if ($flow->current_version_id === null) {
                throw new InvalidFlow(['status' => __('Publica la automatización antes de activarla.')]);
            }
            if (($flow->trigger['type'] ?? null) === null) {
                throw new InvalidFlow(['trigger' => __('Elige cuándo empieza antes de activarla.')]);
            }
            $missing = FlowChannels::connected()->missing($flow->currentVersion()?->graph);
            if ($missing !== []) {
                // Activo sin canal, cada envío salía denegado (`channel_unavailable`) sin que nadie lo notara.
                throw new InvalidFlow(['channel' => __('Conecta :channels en Conexiones antes de activarla.', ['channels' => implode(' y ', array_map(FlowChannels::name(...), $missing))])]);
            }
            $templates = $this->templateIssues($flow);
            if ($templates !== []) {
                // Una plantilla de WhatsApp que Meta no aprobó (o pausó después de publicar): cada envío fallaba (E4).
                throw new InvalidFlow($templates);
            }
            FlowPhrases::mustFit($flow, (array) $flow->trigger, (array) $flow->currentVersion()?->graph); // las diez ideas del negocio (0.93.0)
            if ($flow->status === Flow::PAUSED && $waiting !== null) {
                $this->finishRuns($flow, 'flow_paused', $waiting === self::STALE ? now()->subDays(self::STALE_DAYS) : null);
            }
            if ($onlyNew !== null) {
                $onlyNew ? ThresholdEntry::skipCurrent($flow) : ThresholdEntry::clear($flow);
            }
            $flow->forceFill(['status' => Flow::ACTIVE, 'activated_at' => $flow->activated_at ?? now(), 'resumed_at' => $flow->isActive() ? $flow->resumed_at ?? now() : now()])->save();
            if ($onlyNew === false) {
                WatchList::includeCurrent($flow); // «Cuando algo no pasa» (0.93.0): también lo que ya estaba así
            }
        } elseif ($status === Flow::PAUSED) {
            // La que esperaba a Meta para activarse no tiene nada publicado que pausar: vuelve a ser un borrador (0.84.0).
            $flow->forceFill(['status' => $flow->current_version_id === null ? Flow::DRAFT : Flow::PAUSED, 'waiting_since' => null, 'waiting_reason' => null])->save();
        } elseif ($status === Flow::ARCHIVED) {
            $flow->forceFill(['status' => Flow::ARCHIVED])->save();
            $this->finishRuns($flow, 'manual');
        }
        $this->index->forget($flow->workspace_id);
        $this->audit->handle(match ($status) {
            Flow::ACTIVE => 'flow.activated', Flow::PAUSED => 'flow.paused', default => 'flow.archived'
        }, $flow, [], $flow->workspace_id);

        return $flow;
    }

    /**
     * Recuperar una archivada (0.81.0): vuelve pausada, o como borrador si nunca se publicó. Nunca encendida: tampoco sigue
     * esperando a que Meta apruebe sus textos para activarse sola.
     *
     * @throws InvalidFlow
     */
    public function unarchive(Flow $flow): Flow
    {
        if ($flow->status !== Flow::ARCHIVED) {
            throw new InvalidFlow(['status' => __('Esta automatización no está archivada.')]);
        }
        $flow->forceFill(['status' => $flow->current_version_id !== null ? Flow::PAUSED : Flow::DRAFT, 'waiting_since' => null, 'waiting_reason' => null])->save();
        $this->index->forget($flow->workspace_id);
        $this->audit->handle('flow.unarchived', $flow, [], $flow->workspace_id);

        return $flow;
    }

    /** Termina los recorridos vivos del flujo; con `$overdueSince`, solo los que debían seguir antes de esa fecha. */
    private function finishRuns(Flow $flow, string $reason, ?CarbonInterface $overdueSince = null): void
    {
        FlowRun::query()->where('flow_id', $flow->id)->whereIn('status', FlowRun::LIVE)->when($overdueSince !== null, fn ($q) => $q->where('next_run_at', '<', $overdueSince))
            ->chunkById(200, function ($runs) use ($reason): void {
                foreach ($runs as $run) {
                    $this->finish->handle($run, FlowRun::EXITED, $reason);
                }
            });
    }

    /**
     * Las personas que quedaron a medias en la pausa y desde cuándo debía seguir la primera; null si no hay ninguna.
     *
     * @return array{people: int, since: string|null}|null
     */
    public static function waiting(Flow $flow): ?array
    {
        if ($flow->status !== Flow::PAUSED) {
            return null;
        }
        $row = DB::table('flow_runs')->where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)->whereIn('status', FlowRun::LIVE)
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->selectRaw('COUNT(*) AS n, MIN(next_run_at) AS since')->first();
        $people = (int) ($row->n ?? 0);
        $since = isset($row->since) ? CarbonImmutable::parse((string) $row->since, 'UTC') : null;

        return $people === 0 ? null : ['people' => $people, 'since' => $since?->isPast() ? $since->toIso8601String() : null];
    }

    /**
     * Las plantillas de WhatsApp de la versión publicada que no se pueden enviar, por nodo (`graph.nodes.{id}`), con
     * el motivo en palabras (TemplateRef::whatsappIssue). Al publicar, cada clave ya quedó fijada como ID.
     *
     * @return array<string, string>
     */
    private function templateIssues(Flow $flow): array
    {
        $graph = $flow->currentVersion()->graph ?? [];
        $issues = [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $type = (string) ($node['type'] ?? '');
            $config = (array) ($node['config'] ?? []);
            [$id, $key] = match (true) {
                $type === NodeTypes::SEND_WHATSAPP => [$config['template_id'] ?? null, $config['template_key'] ?? null],
                $type === NodeTypes::NOTIFY_TEAM && ($config['channel'] ?? 'email') === 'whatsapp' => [$config['template_id'] ?? null, $config['template_key'] ?? TemplateRef::TEAM_ALERT],
                in_array($type, [NodeTypes::LEAD_FOLLOWUP, NodeTypes::AI_REACTIVATE], true) => [$config['template_id'] ?? null, null],
                default => [null, null],
            };
            if ($id === null && $key === null) {
                continue;
            }
            $issue = TemplateRef::whatsappIssue($flow->workspace_id, $id, $key, $type === NodeTypes::SEND_WHATSAPP ? $config['channel_account_id'] ?? null : null);
            if ($issue !== null) {
                $issues['graph.nodes.'.(string) ($node['id'] ?? '')] = $issue;
            }
        }

        return $issues;
    }
}
