<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\StatusMoved;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * El estado de cada persona que atiende (0.88.0, docs/diseno/equipo-en-orden.md §6): el propio, que vale para todos sus
 * aparatos, y el de otra persona (`ws.manageInbox`), para quien dejó la app en «Disponible» y se fue.
 */
final class InboxStatusController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET inbox/status: tu estado, si atiendes chats en este negocio (`agent`) y si lo haces con alguien más (`team`). */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $me = InboxAccess::userId($request);

        return response()->json(['data' => $this->mine(InboxStatus::query()->where('user_id', $me)->first(), $me)]);
    }

    /** PUT inbox/status {status, minutes? | at?, seen?} */
    public function update(Request $request, SetInboxStatus $set): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $me = InboxAccess::userId($request);
        if (! in_array($me, AssignConversation::agents($this->current->id()), true)) {
            throw ValidationException::withMessages(['status' => __('Tu usuario no recibe los chats de este negocio, así que aquí no tienes un estado.')]);
        }
        $data = $this->validated($request);
        try {
            $row = $set->handle($this->current->id(), $me, $data['status'], $this->backAt($data), $me, $data['seen']);
        } catch (StatusMoved $e) {
            return response()->json(['message' => __('Ya habías cambiado tu estado en otro dispositivo.'), 'data' => $this->mine($e->row, $me)], 409);
        }

        return response()->json(['data' => $this->mine($row, $me)]);
    }

    /** POST inbox/presence {available}: el latido de la app mientras la persona está «Disponible»; contesta con su estado. */
    public function heartbeat(Request $request, InboxPresence $presence): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['available' => ['required', 'boolean']]);
        $me = InboxAccess::userId($request);
        $presence->heartbeat($this->current->id(), $me, (bool) $data['available']);

        return response()->json(['ok' => true, 'data' => TeamStatus::mine(InboxStatus::query()->where('user_id', $me)->first())]);
    }

    /**
     * PUT inbox/people/{usr_…}/status {status, minutes? | at?, seen?}: alguien que administra cambia el de otra persona. `seen` es lo
     * que veía en su pantalla: si la persona lo cambió entre tanto, gana ella y se dice cómo quedó (409). A la persona se le avisa.
     */
    public function updateFor(Request $request, string $user, SetInboxStatus $set, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $workspace = $this->current->get();
        $me = InboxAccess::userId($request);
        $id = PrefixedId::decode(User::ID_PREFIX, $user);
        abort_if($id === null || ! in_array($id, AssignConversation::agents($workspace->id), true), 404);
        $person = User::query()->findOrFail($id);
        $data = $this->validated($request);
        try {
            $row = $set->handle($workspace->id, $id, $data['status'], $this->backAt($data), $me, $data['seen']);
        } catch (StatusMoved $e) {
            $now = $e->row !== null ? $e->row->status : TeamStatus::OFF;
            // «Vuelve a las 2:00 p. m.»: el punto de la hora ya cierra la frase.
            $back = $e->row?->back_at !== null && $e->row->back_at->isFuture() ? ' '.rtrim((string) __('Vuelve :when', ['when' => TeamStatus::clock($workspace, $e->row->back_at)]), '.').'.' : '';

            return response()->json(['message' => __(':name acaba de cambiar su estado a «:status».', ['name' => $person->name, 'status' => TeamStatus::label($now)]).$back], 409);
        }
        if ($id !== $me) {
            $audit->handle('inbox.status_changed', $person, ['name' => $person->name, 'status' => TeamStatus::label($row->status)], $workspace->id, null, $me);
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.status_changed', group: 'conversations',
                title: __(':name te puso en «:status»', ['name' => (string) $request->user()?->name, 'status' => TeamStatus::label($row->status)]),
                body: $row->status === TeamStatus::AVAILABLE
                    ? __('Con la app abierta te llegan chats nuevos y llamadas.')
                    : __('Mientras tanto no te llegan chats nuevos ni llamadas. Cuando estés, vuelve a «Disponible» en Conversaciones.'),
                path: 'bandeja', dedupe: 'inbox-status:'.$id.':'.TeamStatus::version($row), userIds: [$id],
            ));
        }

        return response()->json(['ok' => true]);
    }

    /** @return array{status: string, minutes: int|null, at: string|null, seen: string|null} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(TeamStatus::CHOICES)],
            'minutes' => ['nullable', 'integer', 'min:'.TeamStatus::MINUTES_MIN, 'max:'.(TeamStatus::HOURS_MAX * 60)],
            'at' => ['nullable', 'date_format:H:i'],
            'seen' => ['nullable', 'string', 'max:20'],
        ]);

        return ['status' => (string) $data['status'], 'minutes' => isset($data['minutes']) ? (int) $data['minutes'] : null,
            'at' => isset($data['at']) ? (string) $data['at'] : null, 'seen' => isset($data['seen']) ? (string) $data['seen'] : null];
    }

    /** @param array{status: string, minutes: int|null, at: string|null, seen: string|null} $data */
    private function backAt(array $data): ?CarbonImmutable
    {
        return TeamStatus::backAt($this->current->get(), $data['status'], $data['minutes'], $data['at']);
    }

    /** @return array<string, mixed> */
    private function mine(?InboxStatus $row, string $me): array
    {
        $agents = AssignConversation::agents($this->current->id());

        return TeamStatus::mine($row) + ['agent' => in_array($me, $agents, true), 'team' => count($agents) > 1];
    }
}
