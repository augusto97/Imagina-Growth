<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

/**
 * Los motivos que ya estaban escritos a mano (0.92.0, §4), agrupados: la app propone a qué motivo de la lista va cada texto (`LostWords`), una persona lo
 * acepta o lo cambia, y se puede deshacer. **El texto no se toca:** queda como detalle. Cada vez que se agrupa lleva un `lost_reason_batch`;
 * deshacerla solo le quita el motivo a los que siguen con el que les puso, no a los que alguien cambió después.
 */
final class LostGroups
{
    /** Textos distintos que se leen, y los que se muestran sin motivo propuesto. */
    public const TEXTS = 1000;

    public const REST = 60;

    /**
     * @return array{total: int, groups: list<array{key: string, label: string, count: int, texts: list<array{text: string, count: int}>}>,
     *               rest: list<array{text: string, count: int}>, rest_more: int, batches: list<array{id: string, count: int, at: string}>}
     */
    public static function propose(LostReasons $reasons): array
    {
        $groups = [];
        $rest = [];
        $total = 0;
        foreach (self::texts() as $t) {
            $total += $t['count'];
            $key = LostWords::guess($t['text'], $reasons);
            $item = ['text' => $t['text'], 'count' => $t['count']];
            $key !== null ? $groups[$key][] = $item : $rest[] = $item;
        }
        $out = [];
        foreach ($reasons->live() as $key => $label) {
            if (isset($groups[$key])) {
                $out[] = ['key' => $key, 'label' => $label, 'count' => array_sum(array_column($groups[$key], 'count')), 'texts' => $groups[$key]];
            }
        }
        usort($out, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return ['total' => $total, 'groups' => $out, 'rest' => array_slice($rest, 0, self::REST), 'rest_more' => max(0, count($rest) - self::REST), 'batches' => self::batches()];
    }

    /**
     * @param  list<array{key: string, texts: list<string>}>  $groups
     * @return int cuántos leads quedaron con motivo
     */
    public static function apply(array $groups): int
    {
        $wanted = [];
        foreach ($groups as $g) {
            foreach ($g['texts'] as $text) {
                $wanted[LostWords::plain($text)] = $g['key'];
            }
        }
        $raw = [];
        foreach (self::texts() as $t) {
            if (isset($wanted[$t['plain']])) {
                $raw[$wanted[$t['plain']]] = [...($raw[$wanted[$t['plain']]] ?? []), ...$t['raw']];
            }
        }
        $batch = strtoupper((string) Str::ulid());
        $changed = 0;
        foreach ($raw as $key => $texts) {
            foreach (array_chunk($texts, 200) as $chunk) {
                $changed += self::written()->whereIn('lost_reason', $chunk)->update(['lost_reason_key' => $key, 'lost_reason_batch' => $batch]);
            }
        }

        return $changed;
    }

    /** @return int cuántos leads volvieron a quedar solo con su texto */
    public static function undo(string $batch): int
    {
        return Lead::query()->where('lost_reason_batch', $batch)->update(['lost_reason_key' => null, 'lost_reason_batch' => null]);
    }

    /** ¿Hay textos escritos a mano que todavía no tienen un motivo de la lista? */
    public static function pending(): int
    {
        return self::written()->count();
    }

    /** @return Builder<Lead> los perdidos que solo tienen texto */
    private static function written(): Builder
    {
        return Lead::query()->whereNotNull('lost_at')->whereNull('lost_reason_key')->whereNotNull('lost_reason')->where('lost_reason', '!=', '');
    }

    /** @return list<array{plain: string, text: string, count: int, raw: list<string>}> cada texto distinto, sin contar mayúsculas, tildes ni signos; los más repetidos primero */
    private static function texts(): array
    {
        $rows = self::written()->toBase()->selectRaw('MIN(lost_reason) AS text, COUNT(*) AS n')->groupByRaw('CAST(lost_reason AS BINARY)')->orderByDesc('n')->orderBy('text')->limit(self::TEXTS)->get();
        $out = [];
        foreach ($rows as $r) {
            $text = trim((string) $r->text);
            $plain = LostWords::plain($text);
            if ($plain === '') {
                continue;
            }
            $out[$plain] ??= ['plain' => $plain, 'text' => $text, 'count' => 0, 'raw' => []];
            $out[$plain]['count'] += (int) $r->n;
            $out[$plain]['raw'][] = (string) $r->text;
            $out[$plain]['text'] = count($out[$plain]['raw']) > 1 && strcmp($text, $out[$plain]['text']) < 0 ? $text : $out[$plain]['text'];
        }
        usort($out, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return $out;
    }

    /** @return list<array{id: string, count: int, at: string}> las últimas veces que se agrupó, para deshacerlas */
    private static function batches(): array
    {
        return array_values(Lead::query()->whereNotNull('lost_reason_batch')->toBase()->selectRaw('lost_reason_batch AS id, COUNT(*) AS n')->groupBy('lost_reason_batch')->orderByDesc('id')->limit(5)->get()
            ->map(fn ($r) => ['id' => (string) $r->id, 'count' => (int) $r->n, 'at' => Ulid::fromString((string) $r->id)->getDateTime()->format(DATE_ATOM)])->all());
    }
}
