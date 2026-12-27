<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Support\StatusMoved;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * «Ausente si deja de responder» (0.88.0, docs/diseno/equipo-en-orden.md §6; apagado de fábrica, `ServiceLevel` `response.away`):
 * lo mira `WatchResponseTime` cada vez que un chat de alguien pasa el tiempo máximo. Queda «Ausente», y deja de recibir, quien está
 * «Disponible» y cumple **las dos cosas**:
 *
 * - `CHATS` chats distintos suyos pasaron el tiempo máximo sin que hiciera nada en la bandeja después del primero de ellos. Cuentan
 *   los que tuvo durante todo ese tiempo: uno que le acaban de pasar ya venía tarde.
 * - Lleva por lo menos ese mismo tiempo sin escribir, anotar, asignar ni cerrar nada, y no está en una llamada: quien atiende un
 *   solo cliente mientras se le acumulan otros tres está trabajando.
 *
 * El tiempo cuenta desde que quedó «Disponible»: quien acaba de volver del almuerzo tiene el suyo completo. Se le avisa a ella (vuelve
 * con un toque) y a quienes administran. Nunca con una sola persona atendiendo: no hay a quién más pasarle los chats.
 */
final class MarkAbsent
{
    public const CHATS = 3;

    /** Segundos de tolerancia: el chat se asigna un momento después de que el cliente escribe. */
    private const SLACK = 90;

    /** Lo que una persona hace a mano en un chat y queda en su historia con ella como autora. */
    private const DOES = ['message', 'note', 'status', 'assigned', 'unassigned', 'team', 'ai_mode', 'ai_instruction', 'label', 'scheduled', 'call',
        'payment_link', 'payment_confirmed', 'bank_payment', 'order_action', 'chat_task', 'chat_form', 'contact_details', 'contact_field', 'board', 'lead_stage', 'review_resolved'];

    public function __construct(private readonly InboxPresence $presence, private readonly SetInboxStatus $statuses) {}

    /** @param int $minutes el tiempo máximo de respuesta del negocio */
    public function handle(Workspace $workspace, string $userId, int $minutes): bool
    {
        $agents = AssignConversation::agents($workspace->id);
        if (count($agents) < 2 || ! in_array($userId, $agents, true) || ! $this->presence->isOnline($workspace->id, $userId)) {
            return false;
        }
        $row = InboxStatus::query()->where('user_id', $userId)->first();
        $now = CarbonImmutable::now();
        $idle = $now->subMinutes($minutes)->addSeconds(self::SLACK);
        $since = $this->availableSince($workspace->id, $userId, $row);
        if ($since === null || $since->greaterThan($idle)) {
            return false;
        }
        $third = $this->late($workspace->id, $userId, $since, $minutes)->get(self::CHATS - 1);
        if ($third === null || $this->didSomething($workspace->id, $userId, $third->lessThan($idle) ? $third : $idle)) {
            return false;
        }
        try {
            $this->statuses->handle($workspace->id, $userId, TeamStatus::ABSENT, null, null, TeamStatus::version($row));
        } catch (StatusMoved) {
            return false; // lo cambió mientras tanto: está
        }
        $this->tell($workspace, $userId, $now);

        return true;
    }

    /** Desde cuándo está «Disponible» sin interrupción: su estado o el comienzo de su tramo conectado, lo último. */
    private function availableSince(string $workspaceId, string $userId, ?InboxStatus $row): ?CarbonImmutable
    {
        $started = DB::table('inbox_presence_sessions')->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->whereNull('ended_at')->orderByDesc('id')->value('started_at');
        if ($started === null) {
            return null;
        }
        $started = CarbonImmutable::parse((string) $started);

        return $row?->since !== null && $row->since->greaterThan($started) ? $row->since : $started;
    }

    /**
     * Cuándo pasó del tiempo cada chat suyo, del más reciente al más viejo y uno por chat, sin contar los que le pasaron ya
     * empezada la espera.
     *
     * @return Collection<int, CarbonImmutable>
     */
    private function late(string $workspaceId, string $userId, CarbonImmutable $since, int $minutes): Collection
    {
        $public = PrefixedId::encode(User::ID_PREFIX, $userId);
        $late = DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'response_late')->where('created_at', '>=', $since)
            ->where('data->user', $public)->orderByDesc('created_at')->limit(30)->get(['conversation_id', 'created_at'])->unique('conversation_id');
        if ($late->count() < self::CHATS) {
            return new Collection;
        }
        $given = DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'assigned')->where('created_at', '>=', $since)
            ->whereIn('conversation_id', $late->pluck('conversation_id'))->orderByDesc('id')->get(['conversation_id', 'created_at'])->groupBy('conversation_id');

        return $late->filter(function (stdClass $event) use ($given, $minutes): bool {
            $at = CarbonImmutable::parse((string) $event->created_at);
            $last = ($given->get($event->conversation_id) ?? collect())->first(fn (stdClass $a) => (string) $a->created_at <= (string) $event->created_at);

            return $last === null || CarbonImmutable::parse((string) $last->created_at)->lessThanOrEqualTo($at->subMinutes($minutes)->addSeconds(self::SLACK));
        })->map(fn (stdClass $event): CarbonImmutable => CarbonImmutable::parse((string) $event->created_at))->values();
    }

    private function didSomething(string $workspaceId, string $userId, CarbonImmutable $since): bool
    {
        return ConversationEvent::query()->where('workspace_id', $workspaceId)->whereIn('kind', self::DOES)->where('created_at', '>=', $since)->where('actor', $userId)->exists()
            || Call::query()->where('workspace_id', $workspaceId)->where(fn ($q) => $q->where('answered_by', $userId)->orWhere('placed_by', $userId))
                ->where(fn ($q) => $q->where('status', Call::ANSWERED)->orWhere('ended_at', '>=', $since))->exists();
    }

    private function tell(Workspace $workspace, string $userId, CarbonImmutable $now): void
    {
        $dedupe = 'inbox-absent:'.$userId.':'.$now->getTimestamp();
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.marked_absent', group: 'conversations', title: (string) __('Quedaste en «Ausente»'),
            body: (string) __(':count de tus chats pasaron el tiempo máximo sin respuesta. No te llegan chats nuevos ni llamadas hasta que vuelvas a «Disponible».', ['count' => self::CHATS]),
            path: 'bandeja', dedupe: $dedupe, userIds: [$userId], pushActions: [['action' => 'back', 'title' => (string) __('Aquí estoy')]],
        ));
        $managers = array_values(DB::table('workspace_user')->where('workspace_id', $workspace->id)->where('user_id', '!=', $userId)->get(['user_id', 'role'])
            ->filter(fn (stdClass $m) => WorkspaceRole::tryFrom((string) $m->role)?->can('manageInbox') === true)->map(fn (stdClass $m): string => (string) $m->user_id)->all());
        if ($managers === []) {
            return;
        }
        $name = (string) User::query()->whereKey($userId)->value('name');
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.marked_absent', group: 'conversations', title: (string) __(':name quedó en «Ausente»', ['name' => $name]),
            body: (string) __(':count de sus chats pasaron el tiempo máximo sin respuesta y dejó de recibir. En «Ahora» puedes pasar sus chats a otra persona.', ['count' => self::CHATS]),
            path: 'bandeja?tab=ahora', dedupe: $dedupe.':team', userIds: $managers,
        ));
    }
}
