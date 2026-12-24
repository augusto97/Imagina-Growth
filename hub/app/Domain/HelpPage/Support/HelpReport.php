<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\HelpPage\Models\HelpFeedback;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que el negocio lee de su página de ayuda (0.91.0): qué buscaron y no encontraron, y qué tan útil es cada respuesta. Una búsqueda sale de la
 * lista sola cuando ya encuentra algo, y dice si el agente ya lo sabe: entonces basta con mostrarlo. Corre dentro del contexto del espacio de trabajo.
 *
 * @phpstan-type Miss array{id: string, query: string, times: int, last_at: string|null, known: array{id: string, title: string}|null}
 * @phpstan-type Votes array{yes: int, no: int, wanted: list<string>}
 */
final class HelpReport
{
    public const DAYS = 60;

    private const MISSES = 50;

    /** @return list<Miss> de la que más se repite a la que menos */
    public static function missed(Workspace $workspace): array
    {
        $rows = HelpFeedback::query()->where('kind', HelpFeedback::SEARCH)->whereNull('done_at')->where('day', '>=', now()->subDays(self::DAYS)->toDateString())->orderByDesc('last_at')->get();
        $visible = HelpCache::entries($workspace);
        $known = $rows->isEmpty() ? [] : HelpCache::known($workspace);
        $out = [];
        foreach ($rows->groupBy('query_hash') as $hash => $same) {
            $query = (string) $same->first()?->query;
            if ($query === '' || HelpSearch::find($visible, $query) !== []) {
                continue;
            }
            $entry = HelpSearch::covers($known, $query);
            $out[] = ['id' => (string) $hash, 'query' => $query, 'times' => (int) $same->sum('times'), 'last_at' => $same->first()?->last_at?->toIso8601String(),
                'known' => $entry !== null ? ['id' => $entry['ref'], 'title' => $entry['title']] : null];
        }
        usort($out, fn (array $a, array $b): int => [$b['times'], $b['last_at']] <=> [$a['times'], $a['last_at']]);

        return array_slice($out, 0, self::MISSES);
    }

    /** Ya no sale en la lista, tampoco si la vuelven a buscar. */
    public static function done(string $id): bool
    {
        return HelpFeedback::query()->where('kind', HelpFeedback::SEARCH)->where('query_hash', $id)->update(['done_at' => now()]) > 0;
    }

    /** @return array<string, Votes> por respuesta: a cuántas personas les sirvió, a cuántas no y qué les faltó */
    public static function votes(): array
    {
        $out = [];
        foreach (HelpFeedback::query()->whereIn('kind', [HelpFeedback::YES, HelpFeedback::NO])->where('day', '>=', now()->subDays(self::DAYS)->toDateString())->orderByDesc('last_at')->get() as $row) {
            $out[$row->ref] ??= ['yes' => 0, 'no' => 0, 'wanted' => []];
            $out[$row->ref][$row->kind === HelpFeedback::YES ? 'yes' : 'no'] += $row->times;
            if ($row->kind === HelpFeedback::NO && $row->query !== null && count($out[$row->ref]['wanted']) < 5 && ! in_array($row->query, $out[$row->ref]['wanted'], true)) {
                $out[$row->ref]['wanted'][] = $row->query;
            }
        }

        return $out;
    }

    /** La misma búsqueda, en palabras: para contestarla. */
    public static function query(string $id): ?string
    {
        return HelpFeedback::query()->where('kind', HelpFeedback::SEARCH)->where('query_hash', $id)->orderByDesc('last_at')->first()?->query;
    }
}
