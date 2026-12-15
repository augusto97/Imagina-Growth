<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Reviews\Jobs\SyncProductQaToSite;
use App\Domain\Reviews\Models\ProductQuestion;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Preguntas y respuestas de la ficha del producto (0.56.0, modulos.md M15). Nacen del chat («Guardar como pregunta de un
 * producto») o a mano en Reseñas → Preguntas, y las publicadas:
 *
 * - van a la ficha con el comando `product.qa.set` (la lista completa del producto, api-connector.md §6) por
 *   `SyncProductQaToSite`, una vez por producto aunque cambien varias seguidas;
 * - el plugin las muestra solo si `product_qa` de /v1/s/config está encendido (`enabledFor`);
 * - el agente con IA las lee cuando habla de un producto (`forAgent`, en `search_products` y `get_product`).
 */
final class ProductQa
{
    /** Lo que acepta el comando: hasta 30 por producto, la pregunta hasta 300 caracteres y la respuesta hasta 1.000. */
    public const MAX_ITEMS = 30;

    public const MAX_QUESTION = 300;

    public const MAX_ANSWER = 1000;

    /** ¿La ficha muestra las preguntas? Reseñas en el plan y la función encendida en los ajustes (por defecto, sí). */
    public static function enabledFor(Workspace $workspace): bool
    {
        return app(Entitlements::class)->allows($workspace, 'reviews') && ReviewSettings::for($workspace)['qa']['enabled'];
    }

    /** Texto plano para la ficha: sin HTML ni caracteres de control, sin espacios de sobra y cortado a `$max`. */
    public static function plain(string $text, int $max): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', str_replace("\r\n", "\n", $text));
        $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);

        return trim(mb_substr(trim($text), 0, $max));
    }

    /**
     * La lista publicada de un producto, en su orden, tal como va al comando.
     *
     * @return list<array{id: string, q: string, a: string}>
     */
    public static function published(string $productId): array
    {
        return array_values(ProductQuestion::query()->where('product_id', $productId)->where('status', 'published')
            ->whereNotNull('answer')->where('answer', '!=', '')
            ->orderBy('position')->orderBy('created_at')->limit(self::MAX_ITEMS)->get()
            ->map(fn (ProductQuestion $q) => [
                'id' => $q->publicId(),
                'q' => self::plain($q->question, self::MAX_QUESTION),
                'a' => self::plain((string) $q->answer, self::MAX_ANSWER),
            ])->all());
    }

    /**
     * Las preguntas publicadas de unos productos del sitio para el agente, por `external_id` (el `product_id` de las
     * herramientas). Vacío si la función está apagada.
     *
     * @param  list<string>  $externalIds
     * @return array<string, list<array{pregunta: string, respuesta: string}>>
     */
    public static function forAgent(Workspace $workspace, Site $site, array $externalIds, int $perProduct): array
    {
        if ($externalIds === [] || ! self::enabledFor($workspace)) {
            return [];
        }
        $rows = DB::table('product_questions as q')
            ->join('products as p', 'p.id', '=', 'q.product_id')
            ->where('q.workspace_id', $workspace->id)->where('p.workspace_id', $workspace->id)->where('p.site_id', $site->id)
            ->whereIn('p.external_id', array_slice($externalIds, 0, 20))
            ->where('q.status', 'published')->whereNotNull('q.answer')->where('q.answer', '!=', '')
            ->orderBy('q.position')->orderBy('q.created_at')
            ->get(['p.external_id', 'q.question', 'q.answer']);
        $out = [];
        foreach ($rows as $row) {
            $key = (string) $row->external_id;
            if (count($out[$key] ?? []) < $perProduct) {
                $out[$key][] = ['pregunta' => (string) $row->question, 'respuesta' => (string) $row->answer];
            }
        }

        return $out;
    }

    /** Algo cambió en la lista publicada del producto: la ficha se pone al día (una vez, aunque sean varios cambios). */
    public static function changed(string $workspaceId, string $productId): void
    {
        SyncProductQaToSite::dispatch($workspaceId, $productId)->afterCommit();
    }

    /**
     * El sitio pasó a un plugin que entiende `product.qa.set` (0.1.19): se le mandan las listas que ya estaban
     * publicadas. Se llama al guardar el sitio (latido o /v1/s/config).
     */
    public static function pluginUpdated(Site $site): void
    {
        if (! $site->wasChanged('plugin_version')) {
            return;
        }
        $before = $site->getOriginal('plugin_version');
        $now = $site->getAttribute('plugin_version');
        if (! PluginRelease::older(is_string($before) ? $before : null, PluginRelease::PRODUCT_QA) || PluginRelease::older(is_string($now) ? $now : null, PluginRelease::PRODUCT_QA)) {
            return;
        }
        $products = DB::table('product_questions')->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)
            ->where('status', 'published')->distinct()->limit(5000)->pluck('product_id');
        foreach ($products as $productId) {
            self::changed((string) $site->workspace_id, (string) $productId);
        }
    }
}
