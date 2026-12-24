<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents\Brief;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Inbox\Incidents\IncidentGroups;
use App\Domain\Inbox\Incidents\IncidentNotices;
use App\Domain\Inbox\Incidents\IncidentWords;
use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Inbox\Incidents\ReviewIncidents;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Muchos escriben por lo mismo» en «Para hoy» (0.93.0, docs/diseno/reglas-y-ritmo.md §4): el problema de ahora, primero, porque hay gente
 * esperando. Quien dijo «Ya lo sé» no lo ve.
 *
 * Lo que «Lo que más te frena» diga de lo mismo no sale otra vez: los dos llevan la misma causa (`causes`) y gana este.
 */
final class IncidentSource implements BriefSource
{
    public function group(): string
    {
        return 'incidents';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        if (! $context->role->can('useInbox') || ! $context->strategies->module('inbox')) {
            return [];
        }
        $mine = array_filter(self::open($workspace, $context), fn (ChatIncident $i): bool => $context->userId === null || ! $i->knows($context->userId));
        $why = $mine !== [] && AgentMoments::told($workspace->id) ? 'brief.points.incident.why' : 'brief.points.incident.whyTeam';

        return array_values(array_map(fn (ChatIncident $i): BriefPoint => new BriefPoint(
            key: 'incident:'.$i->publicId(), group: $this->group(), urgency: BriefPoint::LOSING,
            title: $i->title(), why: IncidentNotices::since($workspace, $i).' '.__($why), action: __('brief.points.incident.action'),
            fix: ['kind' => 'link', 'to' => 'bandeja?problema='.$i->publicId(), 'payload' => ['cause' => self::cause($i)]], magnitude: (float) $i->people,
        ), $mine));
    }

    /**
     * De qué problema abierto habla ese texto, para que lo mismo no se diga dos veces (`fix.payload.cause`).
     *
     * @return list<string>
     */
    public static function causes(Workspace $workspace, BriefContext $context, string $text): array
    {
        $incidents = self::open($workspace, $context);
        $words = $incidents === [] ? [] : IncidentWords::of($text);

        return array_values(array_map(self::cause(...), array_filter($incidents, fn (ChatIncident $i): bool => IncidentGroups::belongs($words, $i->words))));
    }

    private static function cause(ChatIncident $incident): string
    {
        return 'incident:'.$incident->publicId();
    }

    /** @return list<ChatIncident> una vez por petición */
    private static function open(Workspace $workspace, BriefContext $context): array
    {
        return $context->strategies->remember('inbox.incidents', fn (): array => ReviewIncidents::on($workspace)
            ? array_values(ChatIncident::query()->open()->orderByDesc('people')->orderByDesc('started_at')->limit(5)->get()->all()) : []);
    }
}
