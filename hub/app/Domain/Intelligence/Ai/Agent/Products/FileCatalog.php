<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Products;

use App\Domain\Commerce\Feed\Support\FeedAge;
use App\Domain\Commerce\Feed\Support\FeedDate;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;

/**
 * Los productos que salen de un archivo, en las palabras del agente (0.95.0, docs/inteligencia.md §6.33): no están en vivo, así que cada consulta dice
 * de cuándo es el dato (`as_of`) y qué hacer con eso, según su edad (`FeedAge`). De hoy, solo importa si preguntan si hay o van a pagar; de más de un
 * día, se dice; de más de tres, ni el precio ni las existencias se dan como seguros (`StaleCatalog` lo asegura).
 *
 * Las instrucciones (`buying`, `dates`) no llevan ninguna fecha: son las mismas todo el día y se quedan en la caché.
 */
final class FileCatalog
{
    /** @return array{as_of: string, note: string}|array{} lo que acompaña a los productos; nada con una tienda en vivo */
    public static function about(AgentRun $run): array
    {
        $feed = $run->productFile();
        if ($feed === null) {
            return [];
        }
        $from = FeedDate::from($feed->data_at, $run->workspace);
        $confirm = $run->asksTeam !== null ? ' Confirmarlo es preguntárselo al equipo con ask_team.' : '';

        return ['as_of' => FeedDate::when($feed->data_at, $run->workspace), 'note' => match (FeedAge::of($feed->data_at)) {
            FeedAge::FRESH => "Son del catálogo de la tienda, no en vivo. Solo si preguntan si hay, o si va a comprar o pagar, dilo así: «según nuestro catálogo {$from}…», y ofrece confirmarlo.{$confirm} En lo demás no menciones la fecha.",
            FeedAge::OLD => "Son del catálogo {$from}, no en vivo. Al dar un precio o decir si hay, di de cuándo es: «según nuestro catálogo {$from}…». Una vez en el chat, no en cada mensaje. Si va a comprar o pagar, ofrece confirmarlo.{$confirm}",
            default => "Son del catálogo {$from} y pueden haber cambiado: ni el precio ni si hay son seguros. Di que es lo último que tienes y de cuándo es, y "
                .($run->asksTeam !== null ? 'confírmalo de una vez con ask_team: dile que le cuentas por aquí.' : 'comparte el enlace del producto para que vea el de hoy.'),
        }];
    }

    /** Cómo se compra ahí. `$charges`: puede dejar un cobro listo para que alguien lo mande. */
    public static function buying(bool $charges): string
    {
        return 'Para comprar, comparte el enlace del producto (url): ahí lo compra en la tienda. No armas carritos. '
            .($charges ? 'Si prefiere pagarte por aquí, usa '.ProductChargeTools::NAME.' cuando ya sepas qué quiere y cuántos: el cobro queda listo y una persona del equipo lo revisa antes de mandarlo, así que no digas que ya va el enlace de pago.'
                : 'Tampoco cobras: si quiere comprarlo de otra forma, pásala al equipo (ready_to_buy) con lo que quiere.');
    }

    public static function dates(bool $asks): string
    {
        return 'Los productos salen del catálogo de la tienda, que se actualiza cada tanto: no están en vivo, y cada consulta trae as_of (de cuándo es) y note (qué hacer con eso). '
            .'Di la fecha solo cuando importa: si preguntan si hay, si el dato no es de hoy o si va a comprar o pagar; no en cada mensaje. Por ejemplo: «Según nuestro catálogo de hoy sí hay en talla M. ¿Te lo confirmo?». '
            .($asks ? 'Confirmarlo es preguntárselo al equipo con ask_team. ' : '')
            .'Si dice «sin dato», no sabes si hay: no digas que está disponible. Un producto sin precio no lo tiene en el catálogo: dilo y no lo calcules.';
    }
}
