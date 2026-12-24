<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Outcomes\ClosedChats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un chat no cambia de manos por reglas más de tres veces en el día del negocio (0.93.0, docs/diseno/reglas-y-ritmo.md §2.2): dos reglas que se
 * lo devuelven no lo tienen dando vueltas mientras el cliente espera. **La única puerta** por la que una regla se lo quita a quien lo tiene:
 * las automatizaciones (`AssignAgentHandler`), «al que lleva mucho esperando, pásalo a otra persona» (`AssignConversation::reassignLate`) y la
 * regla del reparto que mira lo que dijo el cliente (`AssignConversation::bySaying`).
 *
 * A la tercera se queda donde está y le llega un aviso, uno por chat y por día, a quienes administran la bandeja, con las reglas que lo
 * pasaron. Darle dueño a un chat que no tenía ni persona ni equipo no cuenta, y lo que mueve una persona tampoco.
 */
final class RuleMoves
{
    public const MAX = 3;

    /** Cada vez que una regla lo pasa (`conversation_events.kind`). No se muestra en el chat: solo se cuenta. */
    public const EVENT = 'rule_move';

    /**
     * @template T
     *
     * @param  string  $rule  quién lo pasa: `ChatActor::flow`, `late` (pasó el tiempo máximo de respuesta) o `says` (lo que dijo el cliente)
     * @param  callable(Conversation): T  $move  lo pasa, por `AssignConversation`
     * @return array{0: bool, 1: T|null} si se pudo intentar, y lo que devolvió; `false`, si hoy ya lo pasaron las que son
     */
    public static function run(Conversation $chat, string $rule, callable $move): array
    {
        [$tried, $result, $count] = DB::transaction(function () use ($chat, $rule, $move): array {
            // Con la fila bloqueada: dos reglas en el mismo segundo se cuentan una después de la otra.
            $now = Conversation::query()->whereKey($chat->id)->lockForUpdate()->first(['assignee_id', 'team_id']);
            if ($now === null) {
                return [false, null, 0];
            }
            $before = ['assignee_id' => $now->assignee_id, 'team_id' => $now->team_id];
            $chat->forceFill($before)->syncOriginalAttributes(array_keys($before));
            $held = $before['assignee_id'] !== null || $before['team_id'] !== null;
            $count = $held ? self::today($chat)->count() : 0;
            if ($count >= self::MAX) {
                return [false, null, 0];
            }
            $result = $move($chat);
            if (! $held || ($chat->assignee_id === $before['assignee_id'] && $chat->team_id === $before['team_id'])) {
                return [true, $result, 0];
            }
            $flow = ChatActor::flowId($rule);
            ConversationEvent::record($chat->workspace_id, $chat->id, self::EVENT, $flow !== null ? $rule : 'system', $flow !== null ? [] : ['via' => $rule]);

            return [true, $result, $count + 1];
        });
        if ($count === self::MAX) {
            self::tell($chat);
        }

        return [$tried, $result];
    }

    /** @return Builder<ConversationEvent> las veces que lo han pasado hoy */
    private static function today(Conversation $chat): Builder
    {
        return ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', self::EVENT)
            ->where('created_at', '>=', self::day($chat)->utc());
    }

    private static function tell(Conversation $chat): void
    {
        $workspace = Workspace::query()->findOrFail($chat->workspace_id);
        $moves = self::today($chat)->orderBy('id')->get(['actor', 'data']);
        $flows = Flow::query()->whereIn('id', $moves->map(fn (ConversationEvent $e): ?string => PrefixedId::decode(Flow::ID_PREFIX, is_string($e->data['flow'] ?? null) ? $e->data['flow'] : null))->filter()->unique()->all())
            ->get(['id', 'name'])->mapWithKeys(fn (Flow $f): array => [$f->publicId() => $f->name]);
        $rules = array_values($moves->map(fn (ConversationEvent $e): string => match (true) {
            isset($e->data['flow']) => '«'.($flows[$e->data['flow']] ?? __('una automatización')).'»',
            ($e->data['via'] ?? null) === 'says' => (string) __('la regla del reparto por lo que dice el cliente'),
            default => (string) __('el tiempo máximo de respuesta'),
        })->unique()->all());
        $owner = $chat->assignee_id !== null ? User::query()->whereKey($chat->assignee_id)->first()?->name : null;
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.rule_moves', group: 'conversations', title: __('El chat de :name cambió de manos :max veces hoy', ['name' => ChatPreview::name($chat), 'max' => self::MAX]),
            body: __('Lo pasaron :rules.', ['rules' => self::list($rules)]).' '.($owner !== null ? __('Por hoy se queda con :name.', ['name' => $owner]) : __('Por hoy se queda donde está.')).' '.__('Míralo, y revisa si esas reglas se lo están devolviendo.'),
            path: 'bandeja/'.$chat->publicId(), dedupe: 'conversation:'.$chat->id.':rule-moves:'.self::day($chat)->toDateString(),
            subjectType: 'conversation', subjectId: $chat->id, userIds: AssignConversation::managers($workspace->id), contactId: $chat->contact_id, quoteChat: $chat->id,
        ));
    }

    /** @param  list<string>  $names */
    private static function list(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' '.__('y').' '.$last;
    }

    /** Cuándo empezó hoy, en la hora del negocio. */
    private static function day(Conversation $chat): CarbonImmutable
    {
        return CarbonImmutable::now(ClosedChats::timezone(Workspace::query()->findOrFail($chat->workspace_id)))->startOfDay();
    }
}
