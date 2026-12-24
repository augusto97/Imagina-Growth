<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\ChatSnapshot;
use App\Domain\Inbox\Support\LaterTimes;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Hace en un chat lo que dice «Y además» de una respuesta rápida (0.88.0, docs/diseno/equipo-en-orden.md §2.3), por las mismas puertas que a
 * mano: etiquetas y cierre (`UpdateConversation`), a quién pasa (`AssignConversation`), posponer (`SnoozeChat`) y la etapa del embudo
 * (`ChangeLeadStage`). No mira si quien la usa podría pasarle el chat a otra persona: la hizo quien administra la bandeja.
 *
 * Cada paso va aparte: uno que ya no se puede no impide los demás, y se dice por qué (`missing`).
 */
final class RunQuickReplySteps
{
    /** Lo que dura el recuerdo de que ya corrieron para un envío. */
    private const REMEMBER_SECONDS = 86400;

    public function __construct(
        private readonly UpdateConversation $update,
        private readonly AssignConversation $assign,
        private readonly SnoozeChat $snooze,
        private readonly ChangeLeadStage $stages,
        private readonly UndoBulkChats $undo,
    ) {}

    /**
     * Después de un envío con una respuesta rápida: si el mensaje salió, corre sus pasos **una vez** por envío (`client_id`), aunque la
     * petición se repita. Es la única puerta para «mandar y además»: quien programe un mensaje para más tarde, o lo retenga un momento
     * antes de soltarlo, la llama cuando el mensaje sale de verdad.
     *
     * @param  string|null  $replyId  el id público de la respuesta (`qr_…`); null si no se usó una o quitaron los pasos esa vez
     * @param  string  $status  cómo quedó el envío (`DispatchResult`)
     * @return array{done: list<string>, missing: list<string>, undo: string|null}|null null si no había nada que hacer
     */
    public function afterSend(Workspace $workspace, Conversation $conversation, ?string $replyId, string $clientId, string $status, string $actor): ?array
    {
        $steps = in_array($status, [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true) ? QuickReply::findByPublicId($replyId)->steps ?? [] : [];
        if ($steps === []) {
            return null;
        }
        try {
            return $this->once($workspace, $conversation, $steps, $clientId, $actor);
        } catch (Throwable $e) {
            // El mensaje ya salió: se dice lo que faltó en vez de responder que falló.
            report($e);

            return ['done' => [], 'missing' => [(string) __('No pudimos hacer lo que sigue después del mensaje: hazlo a mano')], 'undo' => null];
        }
    }

    /**
     * Los pasos de una respuesta en un chat, una vez por `$key`. Los de una que no lleva mensaje corren así, de una.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{done: list<string>, missing: list<string>, undo: string|null}
     */
    public function once(Workspace $workspace, Conversation $conversation, array $steps, string $key, string $actor): array
    {
        $key = RedisKey::for($workspace->id, 'inbox:reply-steps:'.$conversation->id.':'.$key);

        return Cache::lock($key.':lock', 60)->block(15, function () use ($key, $workspace, $conversation, $steps, $actor): array {
            $before = Cache::get($key);
            if (is_array($before)) {
                return $before;
            }
            if (in_array('close', array_column($steps, 'type'), true)) {
                // Cerrar saca antes lo que alguien acaba de escribir y todavía podía deshacer (`HeldSends`): aquí, sin tener el chat bloqueado.
                HeldSends::flush($conversation, $actor, everyone: true);
            }
            [$result, $change] = DB::transaction(function () use ($workspace, $conversation, $steps, $actor): array {
                $c = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                $before = ChatSnapshot::before($c);
                $result = $this->handle(new QuickReplySteps($workspace), $c, $steps, $actor);

                return [$result, ChatSnapshot::change($c, $before, $result['lead'])];
            });
            InboxNow::forget($workspace->id);
            $result = ['done' => $result['done'], 'missing' => $result['missing'], 'undo' => $this->undo->remember($workspace, $actor, $change !== null ? [$conversation->id => $change] : [])];
            Cache::put($key, $result, self::REMEMBER_SECONDS);

            return $result;
        });
    }

    /**
     * Los pasos en un chat, dentro de la transacción de quien llama y con su fila bloqueada.
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  AssignConversation|null  $many  si son varios chats a la vez, la que los mueve sin avisar cada vez (`quietly`): tampoco se
     *                                         pregunta «¿Cómo te atendimos?» al cerrar, y lo que falta se dice sin nombres, para poder contarlo
     * @return array{done: list<string>, missing: list<string>, lead: string|null} `lead`: el que cambió de etapa
     */
    public function handle(QuickReplySteps $rules, Conversation $c, array $steps, string $actor, ?AssignConversation $many = null): array
    {
        [$done, $missing, $lead] = [[], [], null];
        foreach ($steps as $step) {
            $why = $rules->problem($step);
            if ($why === null) {
                try {
                    // Un punto de control por paso: si uno falla a la mitad, lo de los otros queda.
                    $lead = DB::transaction(fn (): ?string => $this->run($rules, $c, $step, $actor, $many)) ?? $lead;
                    $done[] = $rules->text($step);

                    continue;
                } catch (InvalidArgumentException $e) {
                    $why = rtrim($e->getMessage(), '.');
                } catch (Throwable $e) {
                    report($e);
                    $why = (string) __('No se pudo: :step', ['step' => $rules->text($step)]);
                }
                $c->refresh();
            }
            $missing[] = $why;
        }

        return ['done' => $done, 'missing' => $missing, 'lead' => $lead];
    }

    /**
     * @param  array<string, mixed>  $step
     * @return string|null el lead que cambió de etapa
     *
     * @throws InvalidArgumentException con lo que falta, en palabras
     */
    private function run(QuickReplySteps $rules, Conversation $c, array $step, string $actor, ?AssignConversation $many): ?string
    {
        $assign = $many ?? $this->assign;
        switch ($step['type']) {
            case 'labels':
                try {
                    $this->update->changeLabels($c, $step['add'], $step['remove'], $actor);
                } catch (InvalidArgumentException) {
                    throw new InvalidArgumentException(__('El chat ya tiene 10 etiquetas, el máximo'));
                }

                return null;
            case 'stage':
                return $this->stage($rules, $c, $step, $actor, $many !== null);
            case 'assign':
                isset($step['team']) ? $assign->toTeam($c, InboxTeam::findByPublicId((string) $step['team']), $actor)
                    : $assign->assign($c, PrefixedId::decode(User::ID_PREFIX, (string) $step['user']), $actor);

                return null;
            case 'snooze':
                $this->snooze->handle($c, LaterTimes::soon($rules->workspace, (string) $step['preset']), $actor);

                return null;
            default:
                $this->update->status($c, 'closed', $actor, outcome: $step['outcome'] ?? null, survey: $many === null);

                return null;
        }
    }

    /** @param  array<string, mixed>  $step */
    private function stage(QuickReplySteps $rules, Conversation $c, array $step, string $actor, bool $many): ?string
    {
        $lead = UpdateLeadBrief::openLead($c->contact_id);
        $funnel = $lead !== null ? Pipelines::for($lead) : null;
        if ($lead === null || $funnel === null || $funnel->publicId() !== $step['pipeline']) {
            $wanted = $rules->funnelName($step);
            throw new InvalidArgumentException(match (true) {
                $many => __('No está en el embudo :funnel', ['funnel' => $wanted]),
                $funnel === null => __(':name no está en el embudo :funnel', ['name' => ChatPreview::name($c), 'funnel' => $wanted]),
                default => __(':name está en otro embudo: :funnel', ['name' => ChatPreview::name($c), 'funnel' => $funnel->name]),
            });
        }
        if ($lead->stage === $step['stage']) {
            return null;
        }
        try {
            $this->stages->handle($rules->workspace, $lead, (string) $step['stage'], 'user', $actor);
        } catch (ValidationException $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }

        return $lead->id;
    }
}
