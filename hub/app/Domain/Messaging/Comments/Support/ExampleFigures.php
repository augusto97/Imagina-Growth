<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Commerce\Models\Product;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las cifras y los enlaces de los ejemplos que no están en lo que sabe el negocio (0.86.0): un ejemplo solo enseña el estilo,
 * así que la IA no va a dar ese precio. La página lo dice al lado, con el camino a «Conocimiento». Con una consulta a la
 * biblioteca y otra a los productos para todos los ejemplos, y solo si algo no estaba en la ficha.
 *
 * @phpstan-import-type Style from CommentStyle
 */
final class ExampleFigures
{
    private const FOUND_MAX = 60;

    public function __construct(private readonly NumberValidator $numbers) {}

    /**
     * @param  Style  $style
     * @param  list<string>  $instructions  las indicaciones de las cuentas
     * @return array<string, list<string>> ejemplo → lo que no se sabe
     */
    public function unknown(Workspace $workspace, array $style, array $instructions): array
    {
        $ownHosts = LinkGuard::ownHosts($workspace->id);
        $replies = array_column($style['examples'], 'reply', 'id');
        $missing = fn (array $facts): array => array_filter(array_map(
            fn (string $reply): array => [...$this->numbers->exact($reply, $facts)->unknown, ...LinkGuard::unknown($reply, $facts, $ownHosts)], $replies));
        if (! $style['use_knowledge']) {
            return $missing($instructions);
        }
        $facts = [...$instructions, ...array_values(PromptBuilder::profileParts($workspace, AgentSettings::current($workspace->id)))];
        $unknown = $missing($facts);

        return $unknown === [] ? [] : $missing([...$facts, ...$this->elsewhere($workspace, array_merge(...array_values($unknown)))]);
    }

    /**
     * Dónde están esas cifras y esos enlaces fuera de la ficha: los trozos de la biblioteca que los traen y los productos con ese
     * precio.
     *
     * @param  list<string>  $unknown
     * @return list<string>
     */
    private function elsewhere(Workspace $workspace, array $unknown): array
    {
        preg_match_all('/\d[\d.,]*\d|\d/', implode(' ', $unknown), $m);
        $figures = array_slice(array_values(array_unique($m[0])), 0, self::FOUND_MAX);
        $texts = [...$figures, ...array_filter($unknown, fn (string $u) => str_contains($u, '/'))];
        $chunks = KnowledgeChunk::query()->where('workspace_id', $workspace->id)->where(function ($q) use ($texts) {
            foreach ($texts as $text) {
                $q->orWhere('text', 'like', '%'.addcslashes($text, '%_\\').'%');
            }
        })->limit(self::FOUND_MAX)->pluck('text')->all();
        $prices = Product::query()->where('workspace_id', $workspace->id)->whereNull('deleted_at')->where('status', 'publish')
            ->whereIn('price', array_map(fn (string $n): float => NumberValidator::parse($n)[0], $figures))->distinct()->limit(self::FOUND_MAX)->pluck('price')->all();

        return [...array_values($chunks), ...array_map(fn ($price): string => Money::format((float) $price, $workspace->currency), array_values($prices))];
    }
}
