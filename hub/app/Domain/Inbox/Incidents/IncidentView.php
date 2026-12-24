<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Los problemas por los que escriben varias personas, como los ve cada quien (0.93.0): la franja de la bandeja, «Ahora» y el enlace de un aviso. */
final class IncidentView
{
    /** Los que se muestran a la vez: con más, los más recientes. */
    private const MAX = 5;

    public function __construct(private readonly InboxQuery $query) {}

    /** @return list<array<string, mixed>> los abiertos, el de más personas primero */
    public function open(Workspace $workspace, string $userId, bool $seesAll): array
    {
        $incidents = ChatIncident::query()->open()->orderByDesc('people')->orderByDesc('started_at')->limit(self::MAX)->get()->all();
        $ids = array_values(array_map(fn (ChatIncident $i): string => $i->id, $incidents));
        $visible = $ids === [] ? [] : $this->visible($ids, $userId, $seesAll);
        $told = $ids !== [] && AgentMoments::told($workspace->id);
        $moments = $told ? self::moments($ids) : [];

        return array_values(array_map(fn (ChatIncident $i): array => $this->data($workspace, $i, $userId, $visible[$i->id] ?? 0, $told, $moments[$i->id] ?? null), $incidents));
    }

    /** @return array<string, mixed> */
    public function one(Workspace $workspace, ChatIncident $incident, string $userId, bool $seesAll): array
    {
        $told = AgentMoments::told($workspace->id);

        return $this->data($workspace, $incident, $userId, $this->visible([$incident->id], $userId, $seesAll)[$incident->id] ?? 0, $told, $told ? self::moments([$incident->id])[$incident->id] ?? null : null);
    }

    /**
     * @param  bool  $told  el agente está contestando: hay a quién decirle qué contestar
     * @return array<string, mixed>
     */
    private function data(Workspace $workspace, ChatIncident $i, string $userId, int $visible, bool $told, ?AgentMoment $moment): array
    {
        return [
            'id' => $i->publicId(), 'title' => $i->title(), 'name' => $i->name(), 'named' => $i->name !== null, 'failing' => $i->failing,
            'people' => $i->people, 'usual' => (int) round($i->usual), 'round' => $i->round,
            // Los que puede abrir quien mira: a quien solo atiende, los suyos y los de su cola.
            'chats' => $visible,
            'started_at' => $i->started_at->toIso8601String(), 'started' => IncidentNotices::when($workspace, CarbonImmutable::instance($i->started_at)),
            'ended_at' => $i->ended_at?->toIso8601String(), 'ended' => $i->ended_at !== null ? IncidentNotices::when($workspace, CarbonImmutable::instance($i->ended_at)) : null,
            'known' => $i->knows($userId),
            'moment' => $moment !== null ? ['id' => $moment->publicId(), 'text' => $moment->text, 'until' => AgentMoments::until($workspace, CarbonImmutable::instance($moment->ends_at))] : null,
            // Lo que se propone decir, para revisarlo antes: a los clientes y al agente (null si no está contestando o ya nadie escribe por esto).
            'say' => ['agent' => $told && $i->ended_at === null ? IncidentReplies::forAgent($i) : null, 'people' => IncidentReplies::forPeople($i)],
        ];
    }

    /**
     * De cada problema, cuántos chats puede abrir esa persona.
     *
     * @param  list<string>  $incidents
     * @return array<string, int>
     */
    private function visible(array $incidents, string $userId, bool $seesAll): array
    {
        $chats = $this->query->visible(Conversation::query(), $userId, $seesAll)->whereIn('id', DB::table('chat_incident_chats')->whereIn('incident_id', $incidents)->select('conversation_id'))->select('id');

        return DB::table('chat_incident_chats')->whereIn('incident_id', $incidents)->whereIn('conversation_id', $chats)->groupBy('incident_id')
            ->selectRaw('incident_id, COUNT(DISTINCT conversation_id) AS n')->pluck('n', 'incident_id')->map(fn (mixed $n): int => (int) $n)->all();
    }

    /**
     * Lo que el agente está contestando por cada problema: el aviso que le dejaron, si sigue puesto.
     *
     * @param  list<string>  $incidents
     * @return array<string, AgentMoment>
     */
    private static function moments(array $incidents): array
    {
        return AgentMoment::query()->whereIn('incident_id', $incidents)->live()->orderBy('ends_at')->get()->keyBy('incident_id')->all();
    }
}
