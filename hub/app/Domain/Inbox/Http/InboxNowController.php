<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\TransferChats;
use App\Domain\Inbox\Models\ChatTransfer;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QueueWatch;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * La pestaña «Ahora» de Conversaciones (0.88.0, docs/diseno/equipo-en-orden.md §5): solo para quien atiende la bandeja y ve todos los
 * chats (dueño, administradores y marketing), que ya puede reasignar cualquiera de ellos.
 */
final class InboxNowController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET inbox/now: quién espera, quién atiende, los equipos y la IA. */
    public function show(Request $request, InboxNow $now): JsonResponse
    {
        self::authorize();

        return response()->json(['data' => $now->for($this->current->get(), InboxAccess::userId($request)) + ['can' => ['status' => Gate::allows('ws.manageInbox')]]]);
    }

    /** POST inbox/now/people/{usr_…}/hand-over {to?, only?}: sus chats a otra persona, o sin `to`, entre quienes están disponibles. */
    public function handOver(Request $request, string $user, TransferChats $transfers): JsonResponse
    {
        self::authorize();
        $data = $request->validate([
            'to' => ['nullable', 'string', 'regex:/^usr_[0-9A-Z]{26}$/'],
            'only' => ['nullable', Rule::in(['waiting'])],
        ]);
        $from = (string) PrefixedId::decode(User::ID_PREFIX, $user);
        $to = isset($data['to']) ? (string) PrefixedId::decode(User::ID_PREFIX, (string) $data['to']) : null;

        return $this->answer($transfers->ofPerson($this->current->get(), $from, $to, ($data['only'] ?? null) === 'waiting', InboxAccess::userId($request)), $transfers);
    }

    /** POST inbox/now/share {team?}: reparte los que esperan sin dueño, todos o los de la cola de un equipo. */
    public function share(Request $request, TransferChats $transfers): JsonResponse
    {
        self::authorize();
        $data = $request->validate(['team' => ['nullable', 'string', 'regex:/^itm_[0-9A-Z]{26}$/']]);
        $team = isset($data['team']) ? InboxTeam::findByPublicId((string) $data['team']) : null;
        abort_if(isset($data['team']) && $team === null, 404);

        return $this->answer($transfers->ofQueue($this->current->get(), $team, InboxAccess::userId($request)), $transfers);
    }

    /** POST inbox/now/transfers/{itr_…}/undo */
    public function undo(Request $request, string $transfer, TransferChats $transfers): JsonResponse
    {
        self::authorize();
        $row = ChatTransfer::findByPublicId($transfer);
        abort_if($row === null, 404);

        return $this->answer($transfers->undo($row, InboxAccess::userId($request)), $transfers);
    }

    /** PUT inbox/now/watch {on, chats?, minutes?}: «Avísame», de cada quien. */
    public function watch(Request $request): JsonResponse
    {
        self::authorize();
        $data = $request->validate([
            'on' => ['required', 'boolean'],
            'chats' => ['nullable', 'integer', 'min:1', 'max:'.QueueWatch::CHATS_MAX],
            'minutes' => ['nullable', 'integer', 'min:'.QueueWatch::MINUTES_MIN, 'max:'.QueueWatch::MINUTES_MAX],
        ]);
        $me = InboxAccess::userId($request);
        if (! $data['on']) {
            QueueWatch::query()->where('user_id', $me)->delete();

            return response()->json(['data' => ['on' => false, 'chats' => (int) ($data['chats'] ?? QueueWatch::CHATS), 'minutes' => (int) ($data['minutes'] ?? QueueWatch::MINUTES)]]);
        }
        // `notified_at` se conserva: cambiar el número no salta el descanso de una hora.
        $watch = QueueWatch::query()->updateOrCreate(['workspace_id' => $this->current->id(), 'user_id' => $me],
            ['chats' => (int) ($data['chats'] ?? QueueWatch::CHATS), 'minutes' => (int) ($data['minutes'] ?? QueueWatch::MINUTES)]);

        return response()->json(['data' => ['on' => true, 'chats' => $watch->chats, 'minutes' => $watch->minutes]]);
    }

    private static function authorize(): void
    {
        Gate::authorize('ws.useInbox');
        Gate::authorize('ws.viewAllContacts');
    }

    private function answer(ChatTransfer $transfer, TransferChats $transfers): JsonResponse
    {
        $names = User::query()->whereIn('id', array_filter([$transfer->from_user_id, $transfer->to_user_id, $transfer->requested_by]))->pluck('name', 'id')->all();
        $teams = $transfer->team_id !== null ? InboxTeam::query()->whereKey($transfer->team_id)->pluck('name', 'id')->all() : [];

        return response()->json(['data' => $transfers->summary($transfer, $names, $teams)], $transfer->working() ? 202 : 200);
    }
}
