<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality;

use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonInterface;
use Collator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * «Métricas → Calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7): cómo atiende cada persona, para ayudarle. Una por persona del equipo que
 * tenga notas en el periodo, **en orden alfabético y sin puestos**. Su promedio y sus temas salen desde `QualityRules::MIN_CHATS` chats.
 *
 * Quien administra la bandeja ve a todos; cada persona, lo suyo si el dueño lo prendió (`ScoreSight`), y siempre los comentarios que le
 * dejaron. Las que no son de nadie (las atendió la IA) no salen aquí: están en «Desempeño» del agente.
 */
final class TeamQuality
{
    public const PAGE = 20;

    /** Los temas de cada persona que se muestran por lado. */
    private const TOPICS = 3;

    /** Un tema con un chat no dice nada bueno todavía; uno malo sí es algo que mirar. */
    private const TOPIC_CHATS = 2;

    private const GOOD = 4.0;

    private const WEAK = 3.5;

    public function __construct(private readonly ScoreCards $cards) {}

    /** @return array<string, mixed> */
    public function overview(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, string $userId, bool $canChange): array
    {
        $sight = ScoreSight::for($workspace, $userId);
        $people = $sight->manages || $sight->own ? $this->people($workspace, $from, $to, $sight) : ['cards' => [], 'without' => []];
        $asked = $sight->manages ? ConversationScore::query()->where('recheck', 'asked')->orderBy('recheck_at')->limit(self::PAGE)->get()->all() : [];
        $mine = fn (): Builder => ConversationScore::query()->where('user_id', $userId)->whereNotNull('comment');

        return [
            'manages' => $sight->manages, 'people_see' => $sight->own, 'can_change' => $canChange, 'min_chats' => QualityRules::MIN_CHATS,
            'scoring' => AgentSettings::current($workspace->id)->qualityRules()['score_chats'],
            // Las de antes de la 0.88.0, mientras se sabe de quién son (`igr:quality:people`).
            'pending' => $sight->manages ? ConversationScore::query()->whereNull('people_at')->count() : 0,
            'people' => $people['cards'], 'without' => $people['without'],
            'rechecks' => $this->cards->rows($workspace, array_values($asked), $userId),
            'comments' => ['total' => $mine()->count(), 'open' => $mine()->whereNull('replied_at')->count()],
        ];
    }

    /**
     * Los chats calificados de una persona, lo último primero.
     *
     * @param  array{topic?: string|null, low?: bool, before?: string|null}  $filters  `topic`: ID interno
     * @return array{data: list<array<string, mixed>>, next_before: string|null}
     */
    public function chats(Workspace $workspace, string $personId, CarbonInterface $from, CarbonInterface $to, string $userId, array $filters = []): array
    {
        return $this->page($workspace, ConversationScore::query()->where('user_id', $personId)->where('scored_at', '>=', $from)->where('scored_at', '<', $to)
            ->when(isset($filters['topic']), fn (Builder $q) => $q->where('topic_id', $filters['topic'] ?? null))
            ->when($filters['low'] ?? false, fn (Builder $q) => $q->where('score', '<=', ConversationScore::LOW)), 'scored_at', $filters['before'] ?? null, $userId);
    }

    /**
     * Los comentarios que le dejaron a esta persona, lo último primero.
     *
     * @return array{data: list<array<string, mixed>>, next_before: string|null}
     */
    public function comments(Workspace $workspace, string $userId, ?string $before = null): array
    {
        return $this->page($workspace, ConversationScore::query()->where('user_id', $userId)->whereNotNull('comment'), 'commented_at', $before, $userId);
    }

    /**
     * @param  Builder<ConversationScore>  $query
     * @return array{data: list<array<string, mixed>>, next_before: string|null}
     */
    private function page(Workspace $workspace, Builder $query, string $column, ?string $before, string $userId): array
    {
        $cursor = InboxCursor::decode($before, ConversationScore::ID_PREFIX);
        if ($cursor !== null) {
            InboxCursor::after($query, $cursor, $column);
        }
        $rows = InboxCursor::order($query, $column)->limit(self::PAGE + 1)->get();
        $shown = $rows->take(self::PAGE);
        $last = $shown->last();
        $at = $last?->getAttribute($column);

        return ['data' => $this->cards->rows($workspace, array_values($shown->all()), $userId),
            'next_before' => $rows->count() > self::PAGE && $last !== null ? InboxCursor::encode($at instanceof CarbonInterface ? $at : null, $last->publicId()) : null];
    }

    /**
     * @return array{cards: list<array<string, mixed>>, without: list<array{id: string, name: string}>} `without`: quienes atienden y no tienen notas en el periodo
     */
    private function people(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ScoreSight $sight): array
    {
        $base = fn () => ConversationScore::query()->where('scored_at', '>=', $from)->where('scored_at', '<', $to)->whereNotNull('user_id')
            ->when(! $sight->manages, fn (Builder $q) => $q->where('user_id', $sight->me))->toBase();
        $counted = 'COUNT(DISTINCT CASE WHEN excluded_at IS NULL THEN conversation_id END) AS chats, AVG(CASE WHEN excluded_at IS NULL THEN score END) AS average,
            SUM(excluded_at IS NULL AND score <= '.ConversationScore::LOW.') AS low';
        $totals = $base()->selectRaw("user_id, {$counted}, SUM(excluded_at IS NOT NULL) AS excluded")->groupBy('user_id')->get()->keyBy('user_id');
        $topics = $base()->selectRaw("user_id, topic_id, {$counted}")->whereNotNull('topic_id')->groupBy('user_id', 'topic_id')->get()->groupBy('user_id');
        $names = ConversationTopic::query()->whereIn('id', $topics->flatten(1)->pluck('topic_id')->unique()->values()->all())->pluck('name', 'id')->all();
        $cards = $without = [];
        foreach ($workspace->users()->get(['users.id', 'users.name']) as $user) {
            /** @var User $user */
            $t = $totals->get($user->id);
            if ($t === null) {
                if ($sight->manages && WorkspaceRole::tryFrom((string) $user->pivot?->getAttribute('role'))?->can('useInbox') === true) {
                    $without[] = ['id' => $user->publicId(), 'name' => (string) $user->name];
                }

                continue;
            }
            $enough = (int) $t->chats >= QualityRules::MIN_CHATS;
            /** @var Collection<int, stdClass> $about */
            $about = $enough ? $topics->get($user->id, collect())->filter(fn (stdClass $r): bool => isset($names[$r->topic_id]) && (int) $r->chats > 0) : collect();
            $shown = fn (stdClass $r): array => ['id' => PrefixedId::encode(ConversationTopic::ID_PREFIX, (string) $r->topic_id), 'name' => (string) $names[$r->topic_id],
                'chats' => (int) $r->chats, 'average' => round((float) $r->average, 2), 'low' => (int) $r->low];
            $cards[] = [
                'id' => $user->publicId(), 'name' => (string) $user->name, 'me' => $user->id === $sight->me,
                'chats' => (int) $t->chats, 'average' => $enough ? round((float) $t->average, 2) : null, 'low' => (int) $t->low, 'excluded' => (int) $t->excluded,
                'good' => $about->filter(fn (stdClass $r): bool => (int) $r->low === 0 && (int) $r->chats >= self::TOPIC_CHATS && (float) $r->average >= self::GOOD)
                    ->sortBy([['average', 'desc'], ['chats', 'desc']])->take(self::TOPICS)->map($shown)->values()->all(),
                'help' => $about->filter(fn (stdClass $r): bool => (int) $r->low > 0 || ((int) $r->chats >= self::TOPIC_CHATS && (float) $r->average < self::WEAK))
                    ->sortBy([['low', 'desc'], ['average', 'asc']])->take(self::TOPICS)->map($shown)->values()->all(),
            ];
        }
        $order = new Collator('es');
        $byName = fn (array $a, array $b): int => (int) $order->compare($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']);
        usort($cards, $byName);
        usort($without, $byName);

        return ['cards' => $cards, 'without' => $without];
    }
}
