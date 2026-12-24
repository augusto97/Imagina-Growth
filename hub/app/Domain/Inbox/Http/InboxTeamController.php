<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Equipos de la bandeja (0.39.0, modulos.md M11): verlos (`ws.useInbox`), crearlos y cambiarlos (`ws.manageInbox`) y
 * pasar un chat a un equipo (quien puede abrir el chat).
 */
final class InboxTeamController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET inbox/teams: los equipos con sus miembros (nombre, en qué anda cada uno y chats abiertos). */
    public function index(Request $request, InboxPresence $presence): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->id();
        $teams = InboxTeam::query()->orderBy('name')->limit(InboxTeam::MAX_PER_WORKSPACE)->get();
        $agents = AssignConversation::agents($ws);
        $ids = array_values(array_unique(array_merge([], ...array_map(fn (InboxTeam $t) => $t->members(), $teams->all()))));
        $names = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $open = AssignConversation::openCounts($ws, array_values(array_intersect($ids, $agents)));
        // Los que esperan en su cola, con la regla de siempre (0.88.0, `WaitingChats`): el mismo número de «Ahora».
        $queued = WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $ws)->whereNull('assignee_id'), WaitingChats::inboxCutoff($ws), WaitingChats::asking([$ws]))
            ->whereIn('team_id', $teams->modelKeys())->groupBy('team_id')->selectRaw('team_id, COUNT(*) AS n')->pluck('n', 'team_id')->all();
        $me = (string) $request->user()?->getAuthIdentifier();
        $people = $presence->people($ws, array_values(array_intersect($ids, $agents)));

        return response()->json(['data' => $teams->map(fn (InboxTeam $t): array => [
            'id' => $t->publicId(),
            'name' => $t->name,
            'method' => $t->method,
            'mine' => in_array($me, $t->members(), true),
            'waiting' => (int) ($queued[$t->id] ?? 0),
            // Quien salió del espacio de trabajo o ya no atiende la bandeja no aparece.
            'members' => array_values(array_map(fn (string $u): array => [
                'id' => PrefixedId::encode(User::ID_PREFIX, $u), 'name' => (string) ($names[$u] ?? ''), 'open' => (int) ($open[$u] ?? 0),
            ] + $people[$u], array_values(array_intersect($t->members(), $agents)))),
        ])->values()->all(), 'max' => InboxTeam::MAX_PER_WORKSPACE]);
    }

    /** POST inbox/teams {name, members[], method} */
    public function store(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        if (InboxTeam::query()->count() >= InboxTeam::MAX_PER_WORKSPACE) {
            throw ValidationException::withMessages(['name' => __('Puedes tener hasta :max equipos.', ['max' => InboxTeam::MAX_PER_WORKSPACE])]);
        }
        $team = new InboxTeam;
        $this->fill($request, $team);
        $audit->handle('inbox.team_saved', $team, ['name' => $team->name, 'members' => count($team->members()), 'method' => $team->method, 'created' => true],
            $this->current->id(), null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['id' => $team->publicId()], 201);
    }

    /** PUT inbox/teams/{id} {name, members[], method} */
    public function update(Request $request, string $team, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = $this->findTeam($team);
        $this->fill($request, $model);
        $audit->handle('inbox.team_saved', $model, ['name' => $model->name, 'members' => count($model->members()), 'method' => $model->method],
            $this->current->id(), null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['id' => $model->publicId()]);
    }

    /**
     * DELETE inbox/teams/{id}: los chats del equipo quedan sin equipo (los que esperaban en su cola, en «Sin asignar») y
     * las reglas que lo usaban se quitan.
     */
    public function destroy(Request $request, string $team, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = $this->findTeam($team);
        $ws = $this->current->get();
        DB::transaction(function () use ($model, $ws): void {
            Conversation::query()->where('team_id', $model->id)->update(['team_id' => null]);
            $publicId = $model->publicId();
            $rules = array_values(array_filter(InboxRouting::rules($ws), fn (array $r): bool => ($r['to']['team'] ?? null) !== $publicId));
            $settings = (array) ($ws->settings ?? []);
            $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['rules' => $rules]);
            $ws->forceFill(['settings' => $settings])->save();
            $model->delete();
        });
        $audit->handle('inbox.team_deleted', $model, ['name' => $model->name], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['ok' => true]);
    }

    /** POST inbox/conversations/{id}/team {team_id: itm_…|null}: pasa el chat a un equipo (o lo saca del suyo). */
    public function assignTeam(Request $request, string $conversation, InboxAccess $access, AssignConversation $assign, InboxQuery $query): JsonResponse
    {
        $c = $access->find($request, $conversation);
        $data = $request->validate(['team_id' => ['present', 'nullable', 'string', 'max:40']]);
        $team = $data['team_id'] !== null ? $this->findTeam((string) $data['team_id']) : null;
        try {
            $assign->toTeam($c, $team, InboxAccess::userId($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $c->refresh();
        // Un agente que pasó el chat y ya no lo ve (quedó con otra persona) vuelve a la lista.
        $visible = ChatAccess::scope(Conversation::query()->whereKey($c->id), InboxAccess::userId($request), InboxAccess::seesAll())->exists();

        return response()->json($visible ? $query->detail($c) : ['id' => $c->publicId(), 'gone' => true]);
    }

    private function fill(Request $request, InboxTeam $team): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.InboxTeam::NAME_MAX],
            'members' => ['present', 'array', 'max:100'],
            'members.*' => ['string', 'max:40'],
            'method' => ['required', Rule::in(InboxTeam::METHODS)],
        ]);
        $name = trim((string) $data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Ponle un nombre al equipo.')]);
        }
        $taken = InboxTeam::query()->where('name', $name)->when($team->exists, fn ($q) => $q->whereKeyNot($team->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => __('Ya tienes un equipo con ese nombre.')]);
        }
        $agents = AssignConversation::agents($this->current->id());
        $members = [];
        foreach ((array) $data['members'] as $i => $raw) {
            $user = PrefixedId::decode(User::ID_PREFIX, (string) $raw);
            if ($user === null || ! in_array($user, $agents, true)) {
                throw ValidationException::withMessages(["members.{$i}" => __('Esa persona no atiende la bandeja.')]);
            }
            $members[] = $user;
        }
        $team->fill(['name' => $name, 'member_ids' => array_values(array_unique($members)), 'method' => (string) $data['method']])->save();
    }

    private function findTeam(string $publicId): InboxTeam
    {
        $team = InboxTeam::findByPublicId($publicId);
        abort_if($team === null, 404);

        return $team;
    }
}
