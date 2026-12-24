<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Una respuesta del chat que no salió (0.84.0). Al escribirla, el chat deja de esperar; si después el proveedor la rechaza, el
 * cliente sigue esperando y nadie lo sabía. Si no salió nada más después de ella:
 *
 * - el chat vuelve a esperar desde cuando esperaba (lo guarda el evento `message`, `waiting`) y el tiempo máximo de respuesta
 *   sigue contando; en un chat cerrado, no;
 * - se le avisa a quien la escribió o, si fue la IA, a quien tiene el chat, con el motivo en palabras (`DeliveryProblem`). Si a
 *   la IA no le salen por la conexión (sin saldo, el permiso venció, otro asistente tiene el número…) lo dice el aviso de la
 *   conexión, no uno por chat;
 * - si era una pregunta de una acción del chat, la acción termina (`send_failed`) con su propio aviso.
 *
 * Lo que sale solo (la bienvenida, la ausencia, «¿Sigues ahí?», una automatización) no quita la espera: tampoco la devuelve.
 *
 * Corre en dos momentos, porque el envío puede fallar antes de que el chat anote el mensaje: cuando queda sin salir
 * (`ChatPulse::delivery`) y al terminar de anotarlo (`check`). Dos veces no cambia nada ni avisa dos veces.
 */
final class Undelivered
{
    /** Cómo queda un saliente que la persona no recibió. */
    public const STATUSES = ['failed', 'bounced', 'denied', 'skipped'];

    /** Los actores de lo que sale solo. */
    public const AUTOMATIC = ['auto', 'flow', 'system'];

    /** Cuántos mensajes hacia atrás se miran: una racha de fallas no es más larga. */
    private const LOOK_BACK = 25;

    public function __construct(private readonly EndChatTask $endTask) {}

    /**
     * Lo que se guarda en el evento `message` al quitar la espera del chat, para poder devolverla.
     *
     * @return array{waiting?: string}
     */
    public static function waited(?CarbonInterface $since): array
    {
        return $since === null ? [] : ['waiting' => $since->toIso8601String()];
    }

    /**
     * Solo lo que la persona pudo leer: lo que no salió no cuenta como dicho (lo que leen la IA y sus resúmenes). Tampoco el código con
     * que comprobó quién es en el chat de la web (0.90.0, `Message::asked`).
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public static function said(Builder $query): Builder
    {
        return $query->where('kind', '!=', MessageKind::Authentication->value)
            ->where(fn (Builder $q) => $q->where('direction', 'in')->orWhereNotIn('status', self::STATUSES));
    }

    /** Quien anotó el mensaje en el chat pregunta si ya falló mientras tanto. */
    public static function check(string $messageId): void
    {
        $message = Message::query()->whereKey($messageId)->whereIn('status', self::STATUSES)->first();
        if ($message !== null) {
            app(self::class)->handle($message);
        }
    }

    /** Corre con el espacio de trabajo activo. */
    public function handle(Message $message): void
    {
        if ($message->direction !== 'out' || ! in_array($message->status, self::STATUSES, true) || ! in_array($message->source_type, ChatPulse::LIVE_SOURCES, true)) {
            return;
        }
        $id = $message->conversation_id ?? $message->source_id;
        $chat = $id !== null ? Conversation::query()->find($id) : null;
        if ($chat === null) {
            return;
        }
        TeamQuestions::undelivered($chat, $message); // la respuesta del equipo que llevaba (0.87.0) le queda a una persona
        OrderChecks::undelivered($chat, $message); // y la novedad de un pedido que había quedado de avisar
        $streak = $this->streak($chat, $message);
        if ($streak === null) {
            return;
        }
        [$author, $since] = $streak;
        $task = $this->task($message);
        if ($task !== null && $task->status === 'running') {
            $this->endTask->handle($task, 'send_failed', conversation: $chat);
            $since ??= CarbonImmutable::now(); // ahora le toca a una persona
        }
        $this->wait($chat, $since);
        // Alguien del equipo se encargó antes de que saliera (`TeamStepsIn`): no es una falla.
        if ($task === null && $message->policy_reason !== PolicyDecision::TEAM_FIRST) {
            $this->notify($chat, $message, $author, $since);
        }
    }

    /**
     * Quién escribió ese mensaje y desde cuándo esperaba el cliente antes de los que no salieron, o null si no hay nada que
     * hacer: el chat no lo ha anotado, salió solo, o después de él salió otro (o va en camino: lo suyo lo decidirá).
     *
     * @return array{0: string, 1: CarbonImmutable|null}|null
     */
    private function streak(Conversation $chat, Message $message): ?array
    {
        $events = ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'message')->whereNotIn('actor', self::AUTOMATIC)
            ->orderByDesc('id')->limit(self::LOOK_BACK)->get(['id', 'actor', 'data', 'message_id']);
        $own = $events->firstWhere('message_id', $message->publicId());
        if ($own === null) {
            return null;
        }
        $ids = array_values(array_filter($events->map(fn (ConversationEvent $e): ?string => PrefixedId::decode(Message::ID_PREFIX, (string) $e->getAttribute('message_id')))->all()));
        $status = Message::query()->whereIn('id', $ids)->pluck('status', 'id');
        $since = null;
        foreach ($events as $event) {
            $state = $status[PrefixedId::decode(Message::ID_PREFIX, (string) $event->getAttribute('message_id'))] ?? null;
            if ($state !== null && ! in_array($state, self::STATUSES, true)) {
                if ($event->id > $own->id) {
                    return null;
                }
                break;
            }
            $waiting = $event->data['waiting'] ?? null;
            $since = is_string($waiting) ? CarbonImmutable::parse($waiting)->utc() : $since;
        }

        return [(string) $own->actor, $since];
    }

    /** El chat vuelve a esperar, sin pisar una espera que venga de antes. */
    private function wait(Conversation $chat, ?CarbonImmutable $since): void
    {
        if ($since === null) {
            return;
        }
        $changed = Conversation::query()->whereKey($chat->id)->where('status', '!=', 'closed')->whereNull('blocked_at')
            ->where(fn (Builder $q) => $q->whereNull('awaiting_since')->orWhere('awaiting_since', '>', $since))
            ->update(['awaiting_since' => $since, 'updated_at' => now()]);
        $chat->refresh();
        if ($changed === 1) {
            WatchResponseTime::schedule(Workspace::query()->findOrFail($chat->workspace_id), $chat, AgentSettings::current($chat->workspace_id));
        }
    }

    /** La acción del chat que preguntaba con ese mensaje (`ct:{acción}:{pregunta}`), o null. */
    private function task(Message $message): ?ChatTask
    {
        return preg_match('/^ct:([0-9A-Z]{26}):/', (string) $message->idempotency_key, $m) === 1 ? ChatTask::query()->find($m[1]) : null;
    }

    private function notify(Conversation $chat, Message $message, string $author, ?CarbonImmutable $since): void
    {
        $workspace = Workspace::query()->findOrFail($chat->workspace_id);
        $person = PrefixedId::isUlid($author) && TeamMembership::has($workspace->id, $author);
        if (! $person && (ChannelFault::fromCode((string) $message->provider, $message->error_code) !== null || $message->error_code === OtherAssistant::ERROR_CODE || $message->policy_reason === PolicyDecision::OTHER_ASSISTANT)) {
            return;
        }
        $users = $person ? [$author] : InboxAlerts::targets($workspace, $chat->assignee_id, $chat->team_id);
        if ($users === []) {
            return;
        }
        // Lo mandó a varios chats a la vez (0.88.0): un solo aviso, y ahí se ve a quién no le llegó.
        $send = $person ? BulkSend::ofMessage($message) : null;
        if ($send !== null) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.undelivered', group: 'conversations', title: __('No salió «:title» en todos los chats', ['title' => $send->reply['title']]),
                body: DeliveryProblem::of($message, ChannelAccount::query()->find($message->channel_account_id))['text'],
                path: 'bandeja?envio='.$send->publicId(), dedupe: 'inbox-bulk:'.$send->id.':undelivered', userIds: $users,
            ));

            return;
        }
        $name = ChatPreview::name($chat);
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.undelivered', group: 'conversations',
            title: $person ? __('No salió tu respuesta a :name', ['name' => $name])
                : ($author === 'ai' ? __('No salió la respuesta de la IA a :name', ['name' => $name]) : __('No salió una respuesta a :name', ['name' => $name])),
            body: DeliveryProblem::of($message, ChannelAccount::query()->find($message->channel_account_id))['text'],
            path: 'bandeja/'.$chat->publicId(),
            // Una vez por espera, aunque fallen varios seguidos, y otra si la vuelven a enviar y tampoco sale.
            dedupe: 'conversation:'.$chat->id.':undelivered:'.($since?->getTimestamp() ?? $message->id).':'.(int) (((array) $message->payload)['retries'] ?? 0),
            subjectType: 'conversation', subjectId: $chat->id, userIds: $users, contactId: $chat->contact_id,
        ));
    }
}
