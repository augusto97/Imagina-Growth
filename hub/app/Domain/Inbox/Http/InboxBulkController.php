<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\BulkChats;
use App\Domain\Inbox\Actions\UndoBulkChats;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Outcomes\ChatOutcome;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\LaterRefused;
use App\Domain\Inbox\Support\LaterTimes;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Varios chats a la vez (0.88.0, docs/diseno/equipo-en-orden.md §2): `Actions\BulkChats` y su «Deshacer».
 */
final class InboxBulkController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * POST inbox/bulk {action, conversations[≤50], seen?, key?} y lo de cada acción: `user_id` o `team_id` (assign), `labels_add` y
     * `labels_remove` (labels), `preset` o `at` (snooze), `outcome` (close: cómo terminaron, uno para todos), `quick_reply_id` (quick_reply:
     * una que no lleva mensaje). Devuelve `{done, skipped: [{reason, count}], missing: [{text, count}], undo, queued, until?}`.
     */
    public function store(Request $request, BulkChats $bulk): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate([
            'action' => ['required', Rule::in(BulkChats::ACTIONS)],
            'conversations' => ['required', 'array', 'min:1', 'max:'.BulkChats::MAX],
            'conversations.*' => ['string', 'max:40'],
            'seen' => ['sometimes', 'array', 'max:'.BulkChats::MAX],
            'seen.*' => ['nullable', 'string', 'max:40'],
            'key' => ['sometimes', 'nullable', 'uuid'],
            'user_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'team_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'labels_add' => ['sometimes', 'array', 'max:10'],
            'labels_add.*' => ['string', 'max:32'],
            'labels_remove' => ['sometimes', 'array', 'max:20'],
            'labels_remove.*' => ['string', 'max:64'],
            'preset' => ['nullable', Rule::in(LaterTimes::PRESETS)],
            'at' => ['nullable', 'string', 'max:20'],
            'outcome' => ['nullable', 'string', 'max:24'],
            'quick_reply_id' => ['required_if:action,quick_reply', 'nullable', 'string', 'max:40'],
        ]);
        $workspace = $this->current->get();
        $extra = [];
        try {
            $with = match ($data['action']) {
                'assign' => $this->assignee($request, $data),
                'labels' => self::labels($data),
                'snooze' => ['until' => LaterTimes::resolve($workspace, $data['preset'] ?? null, $data['at'] ?? null)],
                'close' => ['outcome' => ChatOutcome::chosenForMany(self::ids($data['conversations']), $data['outcome'] ?? null)],
                'quick_reply' => self::steps((string) $data['quick_reply_id']),
                default => [],
            };
            if (isset($with['until'])) {
                $extra['until'] = $with['until']->utc()->toIso8601String();
            }
            if ($data['action'] === 'give_back' && ! AgentSettings::current($workspace->id)->enabled) {
                return response()->json(['message' => __('El agente con IA está apagado. Préndelo y vuelve a intentar.')], 422);
            }
            $with['seen'] = array_map(fn ($id): ?string => PrefixedId::decode(User::ID_PREFIX, $id), (array) ($data['seen'] ?? []));
            $result = $bulk->handle($workspace, InboxAccess::userId($request), InboxAccess::seesAll(), $data['action'], array_values($data['conversations']), $with, $data['key'] ?? null);
        } catch (LaterRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('Todavía estamos en eso. Espera unos segundos y mira la lista.')], 409);
        }

        return response()->json($result + $extra);
    }

    /** POST inbox/bulk/undo {token}: devuelve cada chat a como estaba, menos los que alguien ya cambió. `{undone, kept}`. */
    public function undo(Request $request, UndoBulkChats $undo): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['token' => ['required', 'uuid']]);
        try {
            $result = $undo->handle($this->current->get(), InboxAccess::userId($request), $data['token']);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('Todavía estamos en eso. Espera unos segundos y mira la lista.')], 409);
        }
        if ($result === null) {
            return response()->json(['message' => __('Ya no se puede deshacer: pasaron más de 2 minutos. Cámbialos a mano.')], 409);
        }

        return response()->json($result);
    }

    /**
     * A una persona (null los suelta) o a un equipo. Dárselos a otra persona es de quien ve todos los chats, como en cada chat.
     *
     * @param  array<string, mixed>  $data
     * @return array{user: string|null}|array{team: InboxTeam}
     */
    private function assignee(Request $request, array $data): array
    {
        if (isset($data['team_id'])) {
            return ['team' => InboxTeam::findByPublicId((string) $data['team_id'])
                ?? throw ValidationException::withMessages(['team_id' => __('Ese equipo ya no existe. Actualiza la página y elige otro.')])];
        }
        if (! array_key_exists('user_id', $data)) {
            throw ValidationException::withMessages(['user_id' => __('Elige a quién le pasas los chats.')]);
        }
        $user = PrefixedId::decode(User::ID_PREFIX, $data['user_id']);
        if ($user !== null && $user !== InboxAccess::userId($request) && ! InboxAccess::seesAll()) {
            abort(403);
        }
        if ($data['user_id'] !== null && ($user === null || ! in_array($user, AssignConversation::agents($this->current->id()), true))) {
            throw ValidationException::withMessages(['user_id' => __('Esa persona no atiende la bandeja de este espacio de trabajo.')]);
        }

        return ['user' => $user];
    }

    /**
     * @param  array<array-key, string>  $conversations  ids públicos
     * @return list<string>
     */
    private static function ids(array $conversations): array
    {
        return array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(Conversation::ID_PREFIX, $id), $conversations)));
    }

    /** @return array{steps: list<array<string, mixed>>, team: InboxTeam|null} */
    private static function steps(string $replyId): array
    {
        $reply = QuickReply::findByPublicId($replyId)
            ?? throw ValidationException::withMessages(['quick_reply_id' => __('Esa respuesta rápida ya no existe. Actualiza la página y elige otra.')]);
        if ($reply->hasMessage()) {
            throw ValidationException::withMessages(['quick_reply_id' => __('Esa respuesta lleva un mensaje: elige a quién enviárselo.')]);
        }

        return ['steps' => $reply->steps ?? [], 'team' => QuickReplySteps::team($reply->steps ?? [])];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{add: list<string>, remove: list<string>}
     */
    private static function labels(array $data): array
    {
        $with = ['add' => array_values((array) ($data['labels_add'] ?? [])), 'remove' => array_values((array) ($data['labels_remove'] ?? []))];
        if ($with['add'] === [] && $with['remove'] === []) {
            throw ValidationException::withMessages(['labels_add' => __('Elige qué etiqueta poner o quitar.')]);
        }

        return $with;
    }
}
