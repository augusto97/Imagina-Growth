<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Messaging\Comments\Support\CommentProducts;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reúne lo que la IA puede usar para responder un comentario (0.86.0, docs/diseno/comentarios-ia.md §5):
 *
 * - siempre: el texto de la publicación (sin correos ni teléfonos, `PiiScrubber`), las indicaciones de la cuenta y el nombre
 *   del negocio;
 * - con `use_knowledge`, lo mismo que ya sabe el agente del chat: su ficha con el horario de «Tu negocio», los trozos de la
 *   biblioteca y los productos de la tienda que responden al comentario junto con la publicación, y los avisos del momento
 *   («Hoy cerramos a las 3», 0.93.0), que mandan sobre lo demás.
 *
 * Una búsqueda que falla no frena la respuesta: se sigue con lo demás.
 */
final class CommentKnowledge
{
    public const CHUNKS = 4;

    public const PRODUCTS = 3;

    /** Hasta cuántas letras de cada trozo de la biblioteca. */
    private const CHUNK_MAX = 900;

    public function __construct(private readonly KnowledgeRetriever $library, private readonly CommentProducts $products) {}

    public function gather(CommentCase $case): CommentFacts
    {
        $workspace = Workspace::query()->findOrFail($case->workspaceId);
        $agent = AgentSettings::current($case->workspaceId);
        $post = (string) PiiScrubber::scrub(mb_substr($case->post, 0, 2000));
        $instructions = $case->settings['instructions'];
        $business = trim(BusinessProfile::for($workspace)['name']) ?: (string) $workspace->name;
        $base = [$post, $instructions, $business];
        $sources = [CommentFacts::POST => ['kind' => 'post', 'name' => null], CommentFacts::INSTRUCTIONS => ['kind' => 'instructions', 'name' => null]];
        $profile = $found = $known = [];
        if ($case->style['use_knowledge']) {
            foreach (PromptBuilder::profileParts($workspace, $agent) as $key => $text) {
                $code = 'F'.(count($profile) + 1);
                $sources[$code] = ['kind' => 'profile', 'name' => PromptBuilder::PROFILE_LABELS[$key]];
                $profile[] = "[{$code}] {$sources[$code]['name']}:\n{$text}";
                $known[] = $text;
            }
        }
        foreach ($case->style['use_knowledge'] ? AgentMoments::forReply($workspace) : [] as $i => $moment) {
            $code = 'A'.($i + 1);
            $sources[$code] = ['kind' => 'moment', 'name' => $moment['text']];
            $known[] = $moment['text'];
            $found[] = "[{$code}] Lo que pasa ahora en el negocio (vale hasta {$moment['until']} y manda sobre lo demás que sabes): {$moment['text']}";
        }
        // Un comentario sin palabras («😍») no pregunta nada: no hace falta buscar.
        if ($case->style['use_knowledge'] && CommentReplies::text($case->comment) !== '') {
            foreach ($this->attempt('library', fn () => $this->library->search($case->workspaceId, trim($case->comment.' '.mb_substr($post, 0, 300)), self::CHUNKS)) as $i => $hit) {
                $code = 'B'.($i + 1);
                $sources[$code] = ['kind' => 'library', 'name' => $hit->sourceTitle];
                $known[] = $text = trim($hit->heading.' '.mb_substr($hit->text, 0, self::CHUNK_MAX));
                $found[] = "[{$code}] {$hit->sourceTitle}: {$text}";
            }
            foreach ($this->attempt('products', fn () => $this->products->find($case->workspaceId, $case->comment, $post, self::PRODUCTS)) as $i => $product) {
                $code = 'P'.($i + 1);
                $sources[$code] = ['kind' => 'product', 'name' => $product['name']];
                $known[] = $product['text'];
                $found[] = "[{$code}] Producto: {$product['text']}";
            }
        }
        $voice = $agent->exists ? PromptBuilder::voice($agent) : null;

        return new CommentFacts($business, $post, $instructions, $base, [...$base, ...$known], implode("\n\n", $profile), implode("\n\n", $found),
            $voice !== null ? "Habla como en el chat del negocio: {$voice['tone']}. {$voice['emojis']}" : null, $sources, LinkGuard::ownHosts($case->workspaceId));
    }

    /**
     * @template T
     *
     * @param  Closure(): list<T>  $find
     * @return list<T>
     */
    private function attempt(string $what, Closure $find): array
    {
        try {
            return $find();
        } catch (Throwable $e) {
            Log::warning('igr.messaging.comment_ai_search_failed', ['what' => $what, 'error' => $e::class]);

            return [];
        }
    }
}
