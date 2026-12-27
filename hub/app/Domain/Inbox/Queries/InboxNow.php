<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\TransferChats;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QueueWatch;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * La pestaña «Ahora» de Conversaciones (0.88.0, docs/diseno/equipo-en-orden.md §5): quién espera, quién atiende y qué hace la IA en
 * este momento. Solo para quien ve todos los chats.
 *
 * - **La cifra y la lista dicen lo mismo.** Quién espera es `WaitingChats`, y cada número se abre en la lista con el mismo filtro
 *   (`InboxQuery::list`: `needs_person` con `waited`, `assignee`, `team` o `ai_alone`). Solo cuentan los chats de contactos del negocio.
 * - Cuatro consultas agrupadas sobre los chats abiertos, nunca una por persona; se recuerdan `REMEMBER_SECONDS` para todos los que
 *   tienen la pestaña abierta, y solo guardan números e identificadores: los nombres se leen al responder.
 * - Desde cuándo está alguien en pausa no va en ninguna parte (docs/cumplimiento.md §10.10): solo a qué hora dijo que volvía.
 */
final class InboxNow
{
    /** Cuántos de los que más llevan esperando se muestran; el resto, en la lista. */
    public const ROWS = 10;

    /** «Llevan más de…» sin un tiempo máximo de respuesta puesto en los ajustes. */
    public const MINUTES = 15;

    private const REMEMBER_SECONDS = 5;

    private const NONE = ['waiting' => 0, 'late' => 0, 'since' => null];

    public function __construct(private readonly InboxPresence $presence, private readonly AiAvailability $ai, private readonly TransferChats $transfers) {}

    /** @return array<string, mixed> */
    public function for(Workspace $workspace, string $viewerId): array
    {
        $agents = AssignConversation::agents($workspace->id);
        $minutes = self::minutes($workspace);
        $late = WaitingChats::lateBefore($workspace, $minutes);
        $n = Cache::remember(self::key($workspace->id), self::REMEMBER_SECONDS, fn (): array => $this->numbers($workspace->id, $late));
        $transfers = $this->transfers->recent($workspace->id);
        $teams = InboxTeam::query()->orderBy('name')->limit(InboxTeam::MAX_PER_WORKSPACE)->get();
        // Quien tiene chats y ya no atiende la bandeja también sale: esos chats no los mira nadie.
        $ids = array_values(array_unique([...$agents, ...array_map('strval', array_keys($n['open'])), ...array_map('strval', array_keys($n['people']))]));
        $names = User::query()->whereIn('id', [...$ids, ...$transfers->flatMap(fn ($t) => [$t->from_user_id, $t->to_user_id, $t->requested_by])->filter()->all()])->pluck('name', 'id')->all();
        $status = $this->presence->people($workspace->id, $agents);
        $online = array_values(array_filter($agents, fn (string $id): bool => $status[$id]['online']));
        $watch = QueueWatch::query()->where('user_id', $viewerId)->first();

        return [
            'at' => CarbonImmutable::now()->toIso8601String(),
            'minutes' => $minutes,
            'waiting' => $n['waiting'] + ['rows' => $this->rows($n['rows'], $names, $teams->pluck('name', 'id')->all(), $late)],
            'people' => array_map(fn (string $id): array => [
                'id' => PrefixedId::encode(User::ID_PREFIX, $id),
                'name' => (string) ($names[$id] ?? __('Alguien que ya no está')),
                'me' => $id === $viewerId,
                // null: ya no atiende la bandeja, pero sigue teniendo chats.
                'status' => null, 'back_at' => null, 'online' => false, 'version' => null,
                'open' => (int) ($n['open'][$id] ?? 0),
                ...($status[$id] ?? []),
                ...($n['people'][$id] ?? self::NONE),
            ], $ids),
            'max_open' => InboxRouting::options($workspace)['max_open'],
            // Sin dueño: todos, también los que esperan en la cola de un equipo.
            'ownerless' => $n['ownerless'],
            'teams' => $teams->map(fn (InboxTeam $team): array => [
                'id' => $team->publicId(), 'name' => $team->name,
                'online' => count(array_intersect($team->members(), $online)),
                ...($n['teams'][$team->id] ?? self::NONE),
            ])->values()->all(),
            'online' => count($online),
            'ai' => $this->ai($workspace, $n['ai_alone']),
            'transfers' => $transfers->map(fn ($t): array => $this->transfers->summary($t, $names, $teams->pluck('name', 'id')->all()))->values()->all(),
            'watch' => ['on' => $watch !== null, 'chats' => $watch !== null ? $watch->chats : QueueWatch::CHATS, 'minutes' => $watch !== null ? $watch->minutes : QueueWatch::MINUTES],
        ];
    }

    /** Desde cuántos minutos un cliente «lleva mucho»: el tiempo máximo de respuesta del negocio o, sin él, 15. */
    public static function minutes(Workspace $workspace): int
    {
        $response = ServiceLevel::of($workspace)['response'];

        return $response['enabled'] ? $response['minutes'] : self::MINUTES;
    }

    /** Lo que se recuerda deja de valer: se acaban de mover chats (`TransferChats`). */
    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::key($workspaceId));
    }

    private static function key(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'inbox:now');
    }

    /**
     * Los números de los chats abiertos, por persona y por equipo. Sin datos personales: se guarda en la caché.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $late  `WaitingChats::lateBefore`
     * @return array{waiting: array{total: int, late: int, since: string|null}, people: array<string, array{waiting: int, late: int, since: string|null}>, ownerless: array{waiting: int, late: int, since: string|null}, teams: array<string, array{waiting: int, late: int, since: string|null}>, open: array<string, int>, ai_alone: int, rows: list<array{id: string, contact: string, account: string, assignee: string|null, team: string|null, hold: string|null, asks: bool, since: string|null}>}
     */
    private function numbers(string $workspaceId, array $late): array
    {
        $cutoff = WaitingChats::inboxCutoff($workspaceId);
        $since = WaitingChats::sinceSql();
        $tooLong = WaitingChats::lateSql();
        $asking = WaitingChats::asking([$workspaceId]);
        $chats = fn (): QueryBuilder => DB::table('conversations')->where('conversations.workspace_id', $workspaceId);

        $all = self::NONE;
        $ownerless = self::NONE;
        $people = [];
        $teams = [];
        $groups = WaitingChats::waiting($chats(), $cutoff, $asking)->groupBy('assignee_id', 'team_id')
            ->selectRaw("assignee_id, team_id, COUNT(*) AS waiting, SUM({$tooLong}) AS late, MIN({$since}) AS since", $late)->get();
        foreach ($groups as $group) {
            $all = self::add($all, $group);
            if ($group->assignee_id !== null) {
                $people[(string) $group->assignee_id] = self::add($people[(string) $group->assignee_id] ?? self::NONE, $group);

                continue;
            }
            $ownerless = self::add($ownerless, $group);
            if ($group->team_id !== null) {
                $teams[(string) $group->team_id] = self::add($teams[(string) $group->team_id] ?? self::NONE, $group);
            }
        }

        return [
            'waiting' => ['total' => $all['waiting'], 'late' => $all['late'], 'since' => $all['since']],
            'people' => $people,
            'ownerless' => $ownerless,
            'teams' => $teams,
            'open' => AssignConversation::openCounts($workspaceId),
            'ai_alone' => ContactRelationship::onlyBusiness(WaitingChats::aiAlone($chats()->where('status', 'open'), $cutoff, $asking), 'conversations.contact_id')->count(),
            'rows' => $all['waiting'] === 0 ? [] : $this->longest(WaitingChats::waiting($chats(), $cutoff, $asking), $since, $asking),
        ];
    }

    /**
     * Los que más llevan. Lo que la IA le pregunta al equipo (0.87.0) no va antes, como en el Inicio: aquí se mira quién espera y desde
     * cuándo, en el mismo orden de la lista que se abre; la fila sí lo dice.
     *
     * @param  literal-string  $since
     * @param  list<string>|QueryBuilder  $asking
     * @return list<array{id: string, contact: string, account: string, assignee: string|null, team: string|null, hold: string|null, asks: bool, since: string|null}>
     */
    private function longest(QueryBuilder $waiting, string $since, array|QueryBuilder $asking): array
    {
        $rows = $waiting->orderByRaw("{$since} IS NULL")->orderByRaw($since)->orderBy('last_message_at')->orderBy('id')->limit(self::ROWS)
            ->selectRaw("id, contact_id, channel_account_id, assignee_id, team_id, ai_hold, {$since} AS since")->get();
        $asks = WaitingChats::askingAmong($asking, array_values($rows->map(fn (stdClass $r): string => (string) $r->id)->all()));

        return array_values($rows->map(fn (stdClass $r): array => ['id' => (string) $r->id, 'contact' => (string) $r->contact_id, 'account' => (string) $r->channel_account_id,
            'assignee' => $r->assignee_id, 'team' => $r->team_id, 'hold' => $r->ai_hold, 'asks' => in_array((string) $r->id, $asks, true), 'since' => self::iso($r->since)])->all());
    }

    /**
     * @param  array{waiting: int, late: int, since: string|null}  $sum
     * @return array{waiting: int, late: int, since: string|null}
     */
    private static function add(array $sum, stdClass $group): array
    {
        $since = self::iso($group->since);

        return ['waiting' => $sum['waiting'] + (int) $group->waiting, 'late' => $sum['late'] + (int) $group->late,
            'since' => $sum['since'] === null || $since === null ? $sum['since'] ?? $since : min($sum['since'], $since)];
    }

    private static function iso(?string $at): ?string
    {
        return $at !== null ? CarbonImmutable::parse($at, 'UTC')->toIso8601String() : null;
    }

    /**
     * @param  list<array{id: string, contact: string, account: string, assignee: string|null, team: string|null, hold: string|null, asks: bool, since: string|null}>  $rows
     * @param  array<string, string>  $names
     * @param  array<string, string>  $teams
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $late
     * @return list<array<string, mixed>>
     */
    private function rows(array $rows, array $names, array $teams, array $late): array
    {
        if ($rows === []) {
            return [];
        }
        $contacts = Contact::query()->whereIn('id', array_column($rows, 'contact'))->get()->keyBy('id');
        $channels = ChannelAccount::query()->whereIn('id', array_column($rows, 'account'))->get(['id', 'channel'])->keyBy('id');

        return array_map(function (array $r) use ($contacts, $channels, $names, $teams, $late): array {
            $contact = $contacts->get($r['contact']);
            $channel = $channels->get($r['account'])?->channel;

            return [
                'id' => PrefixedId::encode(Conversation::ID_PREFIX, $r['id']),
                'name' => $contact !== null ? InboxQuery::name($contact, $channel) : __('Sin nombre'),
                'channel' => $channel?->value,
                'since' => $r['since'],
                'late' => $r['since'] !== null && $late[$channel === Channel::Email ? 1 : 0]->greaterThanOrEqualTo($r['since']),
                'hold' => $r['hold'],
                'asks' => $r['asks'],
                'assignee' => $r['assignee'] !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $r['assignee']), 'name' => (string) ($names[$r['assignee']] ?? __('Alguien que ya no está'))] : null,
                'team' => $r['team'] !== null ? ($teams[$r['team']] ?? null) : null,
            ];
        }, $rows);
    }

    /**
     * Qué hace la IA: `state` es `auto` (responde), `assist` (sugiere), `off` (apagada) o `no_ai` (prendida sin poder responder, con el
     * `reason` de `AiAvailability`). `team_hours`: atiende solo fuera del horario y a esta hora responde el equipo.
     *
     * @return array{state: string, reason: string|null, team_hours: bool, alone: int}
     */
    private function ai(Workspace $workspace, int $alone): array
    {
        $settings = AgentSettings::current($workspace->id);
        $mode = $settings->enabled ? (string) $settings->default_mode : 'off';
        $reason = $mode === 'off' ? null : $this->ai->reason($workspace->id);

        return [
            'state' => $mode === 'off' ? 'off' : ($reason !== null ? 'no_ai' : $mode),
            'reason' => $reason,
            'team_hours' => $mode === 'auto' && $reason === null && $settings->attentionRules()['when'] === 'out_of_hours' && ! AgentAttention::outOfHours($workspace, $settings),
            'alone' => $mode === 'off' || $reason !== null ? 0 : $alone,
        ];
    }
}
