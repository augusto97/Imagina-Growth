<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lo que una persona decide sobre una mejora (0.89.0, docs/diseno/se-mantiene-solo.md §4). Nada se aplica solo: siempre hay alguien que dijo
 * que sí.
 *
 * - `apply`: publica el cambio. Quien va por la mitad termina con la versión que tenía. Si Meta tiene que aprobar un mensaje nuevo, lo manda a
 *   revisión y queda esperando; `finish` lo publica cuando lo apruebe.
 * - `draft`: «Ver y ajustar», el cambio queda en el borrador. Cuando se publique, cuenta como aplicada (`DraftedSuggestion`).
 * - `dismiss`: «No, gracias», no se vuelve a proponer. Si estaba en el borrador, se descarta el borrador con el mensaje que se creó para ella.
 * - `revert`: vuelve a la versión de antes. `keep`: deja el asunto nuevo. `close`: ya vio cómo le fue.
 *
 * Si la automatización cambió desde que se propuso, el cambio ya no vale: se dice y no se toca nada.
 */
final class DecideSuggestion
{
    public function __construct(
        private readonly NewMessages $messages,
        private readonly SaveFlow $save,
        private readonly PublishFlow $publish,
        private readonly TriggerIndex $index,
        private readonly RecordAuditLog $audit,
    ) {}

    /** @throws InvalidFlow */
    public function apply(Workspace $workspace, FlowSuggestion $suggestion, ?string $userId): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::OPEN], function (FlowSuggestion $suggestion) use ($workspace, $userId): void {
            $flow = $this->unchanged($suggestion);
            $this->withMessages($workspace, $suggestion, $userId, function (array $graph, bool $pending) use ($flow, $suggestion, $userId): void {
                $suggestion->fill(['decided_at' => now(), 'decided_by' => $userId]);
                if (! $pending) {
                    $this->go($flow, $suggestion, $graph, $userId);

                    return;
                }
                $suggestion->fill(['status' => FlowSuggestion::WAITING, 'change' => ['graph' => $graph, 'marks' => $suggestion->change['marks'], 'templates' => []]])->save();
                $this->log('flow.suggestion_waiting', $flow, $suggestion, $userId);
            });
        });
    }

    /**
     * Una que esperaba a Meta: se publica si ya aprobó el mensaje. Si lo rechazó, o si alguien cambió la automatización mientras tanto, queda
     * dicho (`problem`) y no se publica.
     */
    public function finish(Workspace $workspace, FlowSuggestion $suggestion): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::WAITING], function (FlowSuggestion $suggestion) use ($workspace): void {
            $flow = $suggestion->flow();
            if ($flow === null || $flow->status === Flow::ARCHIVED) {
                $suggestion->fill(['status' => FlowSuggestion::EXPIRED])->save();

                return;
            }
            if (! $flow->isActive()) {
                return; // en pausa: se retoma cuando la enciendan
            }
            if ($flow->current_version_id !== $suggestion->base_version_id || $flow->draftVersion() !== null) {
                $suggestion->fill(['status' => FlowSuggestion::EXPIRED, 'problem' => __('La automatización cambió mientras Meta revisaba el mensaje, así que esta mejora no se publicó.')])->save();

                return;
            }
            $check = WaitingForMeta::check($workspace->id, $suggestion->change['graph']);
            if ($check['blocked'] !== [] || $check['pending'] !== []) {
                $problem = isset($check['blocked'][0]) ? mb_substr($check['blocked'][0], 0, 500) : null;
                if ($suggestion->problem !== $problem) {
                    $suggestion->fill(['problem' => $problem])->save();
                }

                return;
            }
            try {
                $this->go($flow, $suggestion, $suggestion->change['graph'], $suggestion->decided_by);
            } catch (InvalidFlow $e) {
                $suggestion->fill(['status' => FlowSuggestion::EXPIRED, 'problem' => mb_substr($e->getMessage(), 0, 500)])->save();
            }
        });
    }

    /** @throws InvalidFlow */
    public function draft(Workspace $workspace, FlowSuggestion $suggestion, ?string $userId): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::OPEN], function (FlowSuggestion $suggestion) use ($workspace, $userId): void {
            $flow = $this->unchanged($suggestion);
            $this->withMessages($workspace, $suggestion, $userId, function (array $graph, bool $pending, array $created) use ($flow, $suggestion, $userId): void {
                $draft = $this->save->saveDraft($flow, $graph);
                $suggestion->fill(['status' => FlowSuggestion::DRAFTED, 'applied_version_id' => $draft->id, 'change' => ['created' => $created] + $suggestion->change, 'decided_at' => now(), 'decided_by' => $userId])->save();
                $this->log('flow.suggestion_drafted', $flow, $suggestion, $userId);
            });
        });
    }

    /** @throws InvalidFlow */
    public function dismiss(FlowSuggestion $suggestion, ?string $userId): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::OPEN, FlowSuggestion::WAITING, FlowSuggestion::DRAFTED], function (FlowSuggestion $suggestion) use ($userId): void {
            if ($suggestion->status === FlowSuggestion::DRAFTED) {
                self::dropDraft($suggestion);
            }
            $suggestion->fill(['status' => FlowSuggestion::DISMISSED, 'applied_version_id' => null, 'problem' => null, 'decided_at' => now(), 'decided_by' => $userId])->save();
            $this->log('flow.suggestion_dismissed', $suggestion->flow(), $suggestion, $userId);
        });
    }

    /** @throws InvalidFlow */
    public function revert(FlowSuggestion $suggestion, ?string $userId): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::APPLIED], function (FlowSuggestion $suggestion) use ($userId): void {
            $flow = $this->unchanged($suggestion);
            $base = FlowVersion::query()->findOrFail($suggestion->base_version_id);
            $this->put($flow, (array) $base->graph, $userId);
            $suggestion->fill(['status' => FlowSuggestion::REVERTED, 'decided_at' => now(), 'decided_by' => $userId, 'closed_at' => now()])->save();
            $this->log('flow.suggestion_reverted', $flow, $suggestion, $userId);
        });
    }

    /**
     * «Dejar el asunto nuevo»: el correo de siempre pasa a llevarlo, sin la prueba.
     *
     * @throws InvalidFlow
     */
    public function keep(FlowSuggestion $suggestion, ?string $userId): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::APPLIED], function (FlowSuggestion $suggestion) use ($userId): void {
            $flow = $this->unchanged($suggestion);
            $new = FlowVersion::query()->findOrFail((string) $suggestion->applied_version_id)->parsed()->node((string) $suggestion->fact('b'));
            $edit = new GraphEdit(FlowVersion::query()->findOrFail($suggestion->base_version_id)->parsed());
            $edit->configure((string) $suggestion->fact('a'), ['template_id' => $new['config']['template_id'] ?? null, 'template_key' => null]);
            $version = $this->put($flow, $edit->graph()->toArray(), $userId);
            $suggestion->fill(['applied_version_id' => $version->id, 'closed_at' => now(), 'decided_at' => now(), 'decided_by' => $userId])->save();
            $this->log('flow.suggestion_kept', $flow, $suggestion, $userId);
        });
    }

    /**
     * Ya vio cómo le fue, o por qué no se publicó.
     *
     * @throws InvalidFlow
     */
    public function close(FlowSuggestion $suggestion): FlowSuggestion
    {
        return $this->once($suggestion, [FlowSuggestion::APPLIED, FlowSuggestion::EXPIRED], function (FlowSuggestion $suggestion): void {
            $suggestion->fill(['closed_at' => now()])->save();
        });
    }

    /**
     * Con los mensajes que faltaban ya creados. Primero se habla con Meta; lo demás queda todo o nada.
     *
     * @param  callable(array<string, mixed>, bool, list<string>): void  $do  recibe el recorrido, si Meta todavía está revisando algo y los mensajes creados
     *
     * @throws InvalidFlow
     */
    private function withMessages(Workspace $workspace, FlowSuggestion $suggestion, ?string $userId, callable $do): void
    {
        $this->messages->install($workspace, $suggestion->change, $userId);
        DB::transaction(function () use ($workspace, $suggestion, $userId, $do): void {
            $ready = $this->messages->create($workspace, $suggestion->change, $userId);
            $do($ready['graph'], $ready['pending'] !== [], $ready['created']);
        });
        $this->index->forget($workspace->id);
    }

    /** @param  array<string, mixed>  $graph */
    private function go(Flow $flow, FlowSuggestion $suggestion, array $graph, ?string $userId): void
    {
        $version = $this->put($flow, $graph, $userId);
        $suggestion->fill(['status' => FlowSuggestion::APPLIED, 'applied_version_id' => $version->id, 'applied_at' => now(), 'problem' => null])->save();
        $this->log('flow.suggestion_applied', $flow, $suggestion, $userId);
    }

    /**
     * Guarda el borrador y lo publica: las dos cosas o ninguna.
     *
     * @param  array<string, mixed>  $graph
     *
     * @throws InvalidFlow
     */
    private function put(Flow $flow, array $graph, ?string $userId): FlowVersion
    {
        $version = DB::transaction(function () use ($flow, $graph, $userId): FlowVersion {
            $this->save->saveDraft($flow, $graph);

            return $this->publish->handle($flow->refresh(), $userId)['version'];
        });
        $this->index->forget($flow->workspace_id);

        return $version;
    }

    /** El borrador de «Ver y ajustar», que antes no existía, se va entero. Sus pruebas quedan con la versión que envía. */
    private static function dropDraft(FlowSuggestion $suggestion): void
    {
        DB::transaction(function () use ($suggestion): void {
            $draft = FlowVersion::query()->where('flow_id', $suggestion->flow_id)->whereNull('published_at')->find($suggestion->applied_version_id);
            if ($draft !== null) {
                FlowRun::query()->where('flow_version_id', $draft->id)->update(['flow_version_id' => $suggestion->flow()->current_version_id ?? $suggestion->base_version_id]);
                $draft->delete();
            }
            NewMessages::discard($suggestion->workspace_id, $suggestion->change['created'] ?? []);
        });
    }

    /** Por qué no se puede aplicar, o volver a como estaba, en este momento; null si se puede. */
    public static function blocker(FlowSuggestion $suggestion, ?Flow $flow): ?string
    {
        $applied = $suggestion->status === FlowSuggestion::APPLIED;

        return match (true) {
            $flow === null || $flow->current_version_id !== ($applied ? $suggestion->applied_version_id : $suggestion->base_version_id) => $applied
                ? (string) __('Cambiaste la automatización después de aplicar esta mejora. Ábrela y elige la versión que quieres en «Versiones».')
                : (string) __('La automatización cambió desde que te propusimos esta mejora, así que ya no aplica.'),
            $flow->draftVersion() !== null => (string) __('Esta automatización tiene cambios sin publicar. Publícalos y vuelve a intentarlo.'),
            ! $applied && ! $flow->isActive() => (string) __('Esta automatización está apagada. Enciéndela para aplicar la mejora.'),
            default => null,
        };
    }

    /**
     * La automatización, si sigue como se propuso (o como quedó al aplicarla) y sin nada a medias.
     *
     * @throws InvalidFlow
     */
    private function unchanged(FlowSuggestion $suggestion): Flow
    {
        $flow = $suggestion->flow();
        $why = self::blocker($suggestion, $flow);
        if ($suggestion->status === FlowSuggestion::OPEN && $flow?->current_version_id !== $suggestion->base_version_id) {
            $suggestion->fill(['status' => FlowSuggestion::EXPIRED])->save();
        }

        return $flow !== null && $why === null ? $flow : throw new InvalidFlow(['suggestion' => (string) $why]);
    }

    /**
     * Una decisión a la vez, sobre lo que hay ahora: dos clics o dos personas no la aplican dos veces.
     *
     * @param  list<string>  $from  los estados desde los que se puede
     * @param  callable(FlowSuggestion): void  $do
     *
     * @throws InvalidFlow
     */
    private function once(FlowSuggestion $suggestion, array $from, callable $do): FlowSuggestion
    {
        try {
            return Cache::lock(RedisKey::for($suggestion->workspace_id, "flow-suggestion:{$suggestion->id}"), 60)->block(10, function () use ($suggestion, $from, $do): FlowSuggestion {
                $suggestion->refresh();
                if (! in_array($suggestion->status, $from, true)) {
                    throw new InvalidFlow(['suggestion' => __('Alguien de tu equipo ya decidió sobre esta mejora.')]);
                }
                $do($suggestion);

                return $suggestion;
            });
        } catch (LockTimeoutException) {
            throw new InvalidFlow(['suggestion' => __('Esta mejora se está aplicando en este momento. Espera unos segundos.')]);
        }
    }

    private function log(string $action, ?Flow $flow, FlowSuggestion $suggestion, ?string $userId): void
    {
        $this->audit->handle($action, $flow, ['suggestion' => SuggestionText::title($suggestion->rule)], workspaceId: $suggestion->workspace_id, userId: $userId);
    }
}
