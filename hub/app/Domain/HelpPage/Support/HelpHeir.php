<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Knowledge\Models\KnowledgeSource;
use Illuminate\Support\Facades\DB;

/**
 * Cambiar una respuesta por otra es corregirla (0.91.0): si la que se borra estaba en la página de ayuda, la que queda en su lugar toma su dirección
 * y su tema, y el enlace que alguien ya compartió sigue sirviendo. Si la nueva trae algo que parece interno o salió de un chat, espera a que alguien
 * la lea, como todas.
 *
 * Se usa en dos tiempos: `leaving` antes de borrar y `take` después.
 *
 * @phpstan-type Place array{public_at: string, public_slug: string, public_topic: string|null}
 */
final class HelpHeir
{
    /** @return Place|null lo que deja una fuente que se va a borrar; null si no estaba en la página */
    public static function leaving(KnowledgeSource $source): ?array
    {
        return $source->public_at !== null && $source->public_slug !== null
            ? ['public_at' => $source->public_at->toDateTimeString(), 'public_slug' => $source->public_slug, 'public_topic' => $source->public_topic] : null;
    }

    /**
     * La primera que se fue le deja su lugar a la que queda, si esa no tenía uno.
     *
     * @param  list<Place|null>  $places
     */
    public static function take(array $places, ?KnowledgeSource $heir): void
    {
        $place = array_values(array_filter($places))[0] ?? null;
        if ($place === null || $heir === null || $heir->public_at !== null || ! in_array($heir->kind, ['faq', 'text'], true)) {
            return;
        }
        // Sin tocar su fecha de cambio. La que ya tuvo dirección conserva la suya.
        DB::table('knowledge_sources')->where('workspace_id', $heir->workspace_id)->where('id', $heir->id)
            ->update(['public_slug' => $heir->public_slug ?? $place['public_slug']] + $place);
        HelpCache::bump($heir->workspace_id);
    }
}
