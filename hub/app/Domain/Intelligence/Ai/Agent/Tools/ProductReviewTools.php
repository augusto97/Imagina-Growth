<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Reviews\Support\ProductReviews;

/**
 * Lo que dicen las reseñas publicadas (0.87.0, inteligencia.md §6.7): `read_reviews`, con los datos de `ProductReviews`. Solo existe si
 * la web tiene alguna publicada y la habilidad «Contar lo que dicen las reseñas» está prendida; con ella, `search_products` y
 * `get_product` traen además la calificación de cada producto. `ReviewClaims` revisa después lo que la respuesta dice de ellas.
 *
 * No confundir con `ReviewTools`, el revisor de temas delicados.
 */
final class ProductReviewTools
{
    public const NAME = 'read_reviews';

    private const ABOUT_MAX = 200;

    /** @return list<AiTool> */
    public static function for(AgentRun $run): array
    {
        $site = $run->site;
        if ($site === null || ! $run->settings->allowsTool(self::NAME) || ! ProductReviews::any($run->workspace, $site)) {
            return [];
        }

        return [new AiTool(self::NAME,
            'Lo que dicen las reseñas publicadas de un producto: su calificación, cuántas son, lo que más gusta, lo que critican y frases de quienes lo compraron. Úsala cuando pregunten qué tal es, si es bueno, si vale la pena, cómo talla, si dura o qué opinan los demás. '
                .'Con product_id null, lo que opinan del negocio en general («¿son confiables?», «¿qué tal atienden?»). Son opiniones de otras personas, no datos del producto.',
            ['type' => 'object', 'properties' => (object) [
                'product_id' => ['type' => ['string', 'null'], 'description' => 'El product_id del producto (de search_products o de la página que está mirando). null: el negocio en general'],
                'about' => ['type' => ['string', 'null'], 'description' => 'Lo que quiere saber, en palabras sueltas y con otras formas de decirlo: «talla horma ajustado pequeño», «dura resistente rompió calidad». null: una idea general'],
            ], 'required' => ['product_id', 'about'], 'additionalProperties' => false],
            function (array $in) use ($run, $site): array {
                $id = trim((string) ($in['product_id'] ?? ''));

                return ProductReviews::about($run->workspace, $site, $id !== '' ? $id : null, mb_substr(trim((string) ($in['about'] ?? '')), 0, self::ABOUT_MAX));
            })];
    }
}
