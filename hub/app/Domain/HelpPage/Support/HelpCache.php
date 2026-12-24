<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\HelpPage\Models\HelpFeedback;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lo que pinta la página de ayuda, en caché (0.91.0): la lista de lo que está a la vista, sus palabras para el buscador y cada respuesta ya
 * pintada. Lleva una versión por negocio que cambia al guardar algo que se ve ahí (observadores en `HelpPage\ModuleServiceProvider`): lo que se
 * publica, se corrige o se quita se ve en la visita siguiente. Si la caché no responde, se arma en el momento. Se guarda como texto JSON
 * (`cache.serializable_classes` es false).
 *
 * @phpstan-import-type Entry from HelpSearch
 * @phpstan-import-type Toc from HelpMarkdown
 *
 * @phpstan-type Row array{ref: string, slug: string, title: string, topic: string|null, lead: string, words: int}
 * @phpstan-type Answer array{ref: string, slug: string, kind: string, title: string, topic: string|null, html: string, toc: Toc, plain: string, lead: string}
 */
final class HelpCache
{
    public const TTL = 600;

    /** Cuánto cuenta un «Sí me sirvió» para el orden. */
    private const VOTES_DAYS = 90;

    /** Al terminar la transacción: antes, otra visita podría armarla con lo de antes y la versión nueva. */
    public static function bump(string $workspaceId): void
    {
        DB::afterCommit(function () use ($workspaceId): void {
            try {
                Cache::forever(self::versionKey($workspaceId), (string) Str::ulid());
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Lo que está a la vista: primero las políticas y después lo que más ha servido.
     *
     * @return list<Row>
     */
    public static function rows(Workspace $workspace): array
    {
        return self::remember($workspace, 'rows', function () use ($workspace): array {
            $votes = HelpFeedback::query()->where('kind', HelpFeedback::YES)->where('day', '>=', now()->subDays(self::VOTES_DAYS)->toDateString())
                ->groupBy('ref')->selectRaw('ref, sum(times) as n')->pluck('n', 'ref');
            $items = array_values(array_filter(HelpItems::all($workspace, true), fn (HelpItem $i): bool => $i->visible()));
            usort($items, fn (HelpItem $a, HelpItem $b): int => [$a->kind !== 'profile', -(int) ($votes[$a->ref] ?? 0)] <=> [$b->kind !== 'profile', -(int) ($votes[$b->ref] ?? 0)]
                ?: strnatcasecmp(Str::ascii($a->title), Str::ascii($b->title)));

            return array_map(fn (HelpItem $i): array => ['ref' => $i->ref, 'slug' => (string) $i->slug, 'title' => $i->title, 'topic' => $i->topic, 'lead' => HelpMarkdown::lead($i->body, 170), 'words' => KnowledgeText::wordCount($i->body)], $items);
        });
    }

    /** @return list<Entry> lo que está a la vista, con sus palabras, para el buscador */
    public static function entries(Workspace $workspace): array
    {
        return self::remember($workspace, 'entries', fn (): array => self::index($workspace, array_filter(HelpItems::all($workspace, true), fn (HelpItem $i): bool => $i->visible())));
    }

    /** @return list<Entry> todo lo que sabe el agente, esté a la vista o no: para no anotar como hueco algo que ya sabe */
    public static function known(Workspace $workspace): array
    {
        return self::remember($workspace, 'known', fn (): array => self::index($workspace, HelpItems::all($workspace)));
    }

    /** @return Answer|null la respuesta de esa dirección, ya pintada, si está a la vista. Su `slug` es la de ahora: la que llegó puede ser una de antes */
    public static function answer(Workspace $workspace, string $slug): ?array
    {
        $row = null;
        $policy = HelpItems::policyAt($slug);
        foreach (self::rows($workspace) as $candidate) {
            if ($candidate['slug'] === $slug || $candidate['ref'] === $policy) {
                $row = $candidate;
                break;
            }
        }
        if ($row === null) {
            return null;
        }

        return self::remember($workspace, 'answer:'.$row['slug'], function () use ($workspace, $row): ?array {
            $item = HelpItems::find($workspace, $row['ref']);
            if ($item === null || ! $item->visible()) {
                return null;
            }

            [$plain, $lead] = HelpMarkdown::texts($item->body, 155);

            return ['ref' => $item->ref, 'slug' => (string) $item->slug, 'kind' => $item->kind, 'title' => $item->title, 'topic' => $item->topic,
                ...HelpMarkdown::render($item->body, $item->title), 'plain' => $plain, 'lead' => $lead];
        });
    }

    /**
     * @param  iterable<HelpItem>  $items
     * @return list<Entry>
     */
    private static function index(Workspace $workspace, iterable $items): array
    {
        $topics = HelpSettings::topics($workspace);
        $out = [];
        foreach ($items as $item) {
            $out[] = HelpSearch::entry($item, $item->topic !== null ? $topics[$item->topic] ?? null : null);
        }

        return $out;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    private static function remember(Workspace $workspace, string $name, Closure $build): mixed
    {
        // Los temas van en la clave: la vista previa los trae sin guardar y no puede dejar los suyos para los demás.
        $topics = substr(sha1(serialize(HelpSettings::topics($workspace))), 0, 10);
        try {
            $key = 'ws:'.$workspace->id.':help:'.(Cache::get(self::versionKey($workspace->id)) ?: '0').':'.app()->getLocale().':'.$topics.':'.$name;
            $hit = Cache::get($key);
        } catch (Throwable) {
            return $build();
        }
        $stored = is_string($hit) ? json_decode($hit, true) : null;
        if (is_array($stored)) {
            return $stored; // @phpstan-ignore return.type (lo que guardó esta misma función)
        }
        $value = $build();
        try {
            if ($value !== null) {
                Cache::put($key, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), self::TTL);
            }
        } catch (Throwable) {
            // Sin caché, la próxima visita la arma otra vez.
        }

        return $value;
    }

    private static function versionKey(string $workspaceId): string
    {
        return 'ws:'.$workspaceId.':help:version';
    }
}
