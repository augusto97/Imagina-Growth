<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Summaries;

use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;

/**
 * «Lo que dicen los clientes» para la ficha del producto (0.34.0, revisión de módulos W10, inteligencia.md §6.6): el
 * resumen con IA de las reseñas publicadas, escrito para quien está pensando comprar. La IA solo redacta desde las
 * reseñas que recibe (sin nombres ni datos personales, con `PiiScrubber`) y toda cifra pasa por `NarrativeWriter`
 * (inteligencia.md §6.1). Sin IA, o si las cifras no cuadran dos veces, no hay resumen (null): en la ficha no se publica
 * una plantilla. Misma función de IA que el resumen del panel (`review_summary`), con su propio `system`.
 */
final class ShopperReviewSummary
{
    public const MAX_POINTS = 3;

    public const POINT_MAX = 90;

    public const TEXT_MAX = 400;

    public const REVIEWS_MAX = 60;

    public function __construct(private readonly NarrativeWriter $writer) {}

    /**
     * @param  list<array{rating: int, title: string|null, body: string|null}>  $reviews  las más recientes primero
     * @param  array<string, int>  $distribution  estrellas → reseñas
     * @return array{summary: string, positives: list<string>, negatives: list<string>}|null
     */
    public function write(string $workspaceId, array $reviews, int $count, ?float $average, array $distribution): ?array
    {
        $items = [];
        foreach (array_slice($reviews, 0, self::REVIEWS_MAX) as $r) {
            // Las escribió cualquiera: lo que le dé órdenes a la IA no llega (0.87.0).
            $r = ['rating' => $r['rating'], 'title' => UntrustedText::safe((string) $r['title']), 'body' => UntrustedText::safe((string) $r['body'])];
            $items[] = array_filter([
                'estrellas' => $r['rating'],
                'titulo' => trim($r['title']) !== '' ? PiiScrubber::scrub(mb_substr($r['title'], 0, 120)) : null,
                'texto' => trim($r['body']) !== '' ? PiiScrubber::scrub(mb_substr($r['body'], 0, 400)) : null,
            ], fn ($v) => $v !== null);
        }
        $facts = ['total_resenas' => $count, 'promedio' => $average, 'distribucion' => $distribution, 'resenas' => $items];
        $result = $this->writer->write(
            new AiRequest($workspaceId, 'review_summary', self::system(), [['role' => 'user', 'content' => "Reseñas publicadas del producto (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE)]], ReviewSummary::schema()),
            $facts,
            fn () => '',
            exact: true, // lo lee quien va a comprar
        );
        if (! $result->fromAi() || $result->json === null) {
            return null;
        }
        $summary = self::clip((string) ($result->json['resumen'] ?? ''), self::TEXT_MAX);
        if ($summary === '') {
            return null;
        }

        return [
            'summary' => $summary,
            'positives' => self::points($result->json['lo_bueno'] ?? []),
            'negatives' => self::points($result->json['lo_malo'] ?? []),
        ];
    }

    public static function system(): string
    {
        return 'Escribes «Lo que dicen los clientes» para la página de un producto de una tienda en línea: lo leen personas que están pensando comprarlo. '
            .'Español neutro, tono natural y honesto, en tercera persona («Los clientes destacan…»). '
            .'«resumen»: 1 o 2 frases con la opinión general. «lo_bueno»: hasta 3 puntos muy cortos (máximo 8 palabras) que se repiten en varias reseñas. '
            .'«lo_malo»: hasta 3 puntos muy cortos de lo que algunos clientes señalan como a tener en cuenta; vacío si ninguna crítica se repite. '
            .'Solo lo que dicen las reseñas: no inventes características, precios, envíos ni promesas, no invites a comprar y no exageres. '
            .'No cites nombres ni datos personales. Usa solo cifras de los datos (total, promedio o las de las reseñas).';
    }

    /** @return list<string> */
    private static function points(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $text = is_string($item) ? self::clip($item, self::POINT_MAX) : '';
            if ($text !== '' && ! in_array($text, $out, true)) {
                $out[] = $text;
            }
        }

        return array_slice($out, 0, self::MAX_POINTS);
    }

    private static function clip(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }
}
