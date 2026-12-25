<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Products;

use App\Domain\Commerce\Feed\Support\FeedDate;
use App\Domain\Commerce\Feed\Support\FeedLookup;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\ProductChargeRunner;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPaymentLink;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Agent\Tools\ActionTools;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentAccount;
use App\Support\Money\Decimal;

/**
 * El cobro de lo que quiere comprar en una tienda que no está en vivo (0.95.0, docs/inteligencia.md §6.33). Con esos precios el agente **no cobra
 * solo**: deja listo qué, cuántos y cuánto, y una persona lo revisa en el chat y lo manda con un toque (`ProductChargeRunner`), con el mismo camino
 * de «Le pregunta a tu equipo». Si nadie lo puede revisar, o ese producto no se puede cobrar por aquí, queda lo de siempre: su enlace en la tienda.
 *
 * La cuenta la hace el código con lo que dice el catálogo: la IA solo dice cuáles y cuántos. `send_charge`, con la lista del dueño, no cambia.
 */
final class ProductChargeTools
{
    public const NAME = 'prepare_product_charge';

    /** Más de esto se arma con el equipo o en la tienda. */
    private const PRODUCTS_MAX = 5;

    private const QUANTITY_MAX = 100;

    public function __construct(private readonly ActionTools $actions) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        $account = $run->productFile() !== null && $run->organizing && $run->asksPermission !== null && ($run->isTest || ($run->conversation !== null && $run->contact !== null)) ? PaymentAccount::preferred() : null;
        if ($account === null) {
            return [];
        }

        return [new AiTool(self::NAME,
            'Deja listo el cobro de lo que la persona quiere comprar, con los precios del catálogo, para que alguien del equipo lo revise y se lo mande. '
                .'Úsala cuando ya dijo qué quiere (con su talla o color, si tiene) y cuántos, y prefiere pagarte por aquí en vez de comprarlo en la tienda. Todo lo que lleva va en el mismo cobro: si cambia algo, vuelve a usarla con todo. '
                .'El valor lo calcula el sistema: no lo cambies ni ofrezcas otro. No incluye el envío. No digas que ya va el enlace de pago ni que quedó pagado.',
            ['type' => 'object', 'properties' => (object) ['products' => ['type' => 'array', 'description' => 'Lo que va a comprar, máximo '.self::PRODUCTS_MAX, 'items' => ['type' => 'object', 'properties' => [
                'product_id' => ['type' => 'string', 'description' => 'El ID del producto o, si tiene tallas o colores, el de la variación que eligió (de get_product)'],
                'quantity' => ['type' => 'integer', 'description' => 'Cuántos'],
            ], 'required' => ['product_id', 'quantity'], 'additionalProperties' => false]]], 'required' => ['products'], 'additionalProperties' => false],
            fn (array $in): array => $this->prepare($run, $account, array_values(array_filter((array) ($in['products'] ?? []), 'is_array'))))];
    }

    /**
     * @param  list<array<string, mixed>>  $wanted
     * @return array<string, mixed>
     */
    private function prepare(AgentRun $run, PaymentAccount $account, array $wanted): array
    {
        if ($run->site === null || $wanted === [] || count($wanted) > self::PRODUCTS_MAX) {
            return ['ok' => false, 'note' => $wanted === [] ? 'Di qué productos y cuántos.' : 'Son demasiados productos para un cobro por aquí. Comparte los enlaces para que los compre en la tienda o pasa el chat al equipo (ready_to_buy) con lo que quiere.'];
        }
        [$lines, $links, $total] = [[], [], '0'];
        foreach ($wanted as $one) {
            $code = trim(is_scalar($one['product_id'] ?? null) ? (string) $one['product_id'] : '');
            $quantity = (int) ($one['quantity'] ?? 0);
            $product = $code !== '' ? (FeedLookup::answer($run->site, ['ids' => [$code], 'limit' => 1])['products'][0] ?? null) : null;
            if ($product === null) {
                return ['ok' => false, 'note' => "El producto «{$code}» no está en el catálogo. Búscalo otra vez con search_products."];
            }
            if ($quantity < 1 || $quantity > self::QUANTITY_MAX) {
                return ['ok' => false, 'note' => 'Pregunta cuántos quiere: entre 1 y '.self::QUANTITY_MAX.'. Si son más, pasa el chat al equipo (ready_to_buy).'];
            }
            $size = array_column($product['variations'], null, 'id')[$code] ?? null;
            if ($product['variations'] !== [] && $size === null) {
                return ['ok' => false, 'note' => 'Falta saber cuál quiere: pregúntale la opción y vuelve a usarla con el ID de esa variación.', 'variations' => array_values(array_filter($product['variations'], fn (array $v): bool => $v['stock_status'] !== 'outofstock'))];
            }
            $is = $size ?? $product;
            $links[] = ['name' => $product['name'], 'url' => (string) (($size['url'] ?? null) ?: $product['url'])];
            if ($is['stock_status'] === 'outofstock') {
                return ['ok' => false, 'note' => 'Según el catálogo está agotado: no dejes ese cobro. Dilo y ofrece otra opción.', 'name' => $product['name']];
            }
            if ($is['price'] === null || $product['currency'] !== $account->currency) {
                return $this->byLink($links, $is['price'] === null ? 'En el catálogo no tiene precio, así que no se puede cobrar por aquí.' : "Ese precio está en {$product['currency']} y aquí se cobra en {$account->currency}.");
            }
            $lines[] = ['name' => $product['name'], 'options' => implode(', ', $size['attributes'] ?? []), 'quantity' => $quantity, 'price' => $is['price'], 'sure' => $is['stock_status'] !== null];
            $total = Decimal::add($total, Decimal::mul($is['price'], (string) $quantity));
        }
        if ((float) $total > CreatePaymentLink::MAX_AMOUNT) {
            return ['ok' => false, 'note' => 'Es un valor demasiado alto para cobrarlo por aquí: pasa el chat al equipo (ready_to_buy) con lo que quiere.'];
        }
        $values = ProductChargeRunner::data($lines, $total, $account->currency, FeedDate::when($run->productFile()?->data_at, $run->workspace));
        // La misma cuenta que ya le aprobaron y no ha pagado: se le manda otra vez, sin volver a pedirla.
        $pending = ! $run->isTest && $run->contact !== null ? AgentPaymentLink::pending($run->contact, $account->id, 'payment', $values['concept'], Decimal::of($total)) : null;
        if ($pending !== null) {
            $run->charge = $pending;
            $run->requiredLink = (string) $pending->url;

            return ['ok' => true, 'concept' => $values['concept'], 'amount' => OrderActions::money($total, $account->currency), 'url' => (string) $pending->url, 'note' => 'El equipo ya le había mandado este cobro y no lo ha pagado: comparte el enlace tal cual con el concepto y el valor.'];
        }
        if ($run->asksPermission === 'live' && $run->handoffReason === null && TeamQuestions::blocked($run, $this->waiting($run)) !== null) {
            return $this->byLink($links, 'Ahora no hay quién revise el cobro.');
        }

        return $this->actions->own($run, OwnThings::action(OwnThings::PRODUCT_CHARGE, 'team'), $values) + ['as_of' => FeedDate::when($run->productFile()?->data_at, $run->workspace),
            'products' => array_map(fn (array $line, array $link): array => ['name' => $line['name'], 'options' => $line['options'], 'quantity' => $line['quantity'], 'price' => $line['price'], 'url' => $link['url']], $lines, $links),
            'total' => $total, 'currency' => $account->currency];
    }

    /** La que ya espera que alguien la revise en ese chat: la nueva toma su lugar. */
    private function waiting(AgentRun $run): ?string
    {
        foreach ($run->teamQuestions as $q) {
            if ($q->status === 'pending' && $q->isApproval() && OwnThings::keyOf((string) ($q->proposal['key'] ?? '')) === OwnThings::PRODUCT_CHARGE) {
                return $q->id;
            }
        }

        return null;
    }

    /**
     * Lo de siempre: que lo compre en la tienda.
     *
     * @param  non-empty-list<array{name: string, url: string}>  $links
     * @return array<string, mixed>
     */
    private function byLink(array $links, string $why): array
    {
        $links = array_values(array_filter($links, fn (array $l): bool => $l['url'] !== ''));

        return ['ok' => false, 'note' => $why.($links !== [] ? ' No dejaste ningún cobro: comparte el enlace para que lo compre en la tienda.' : ' No dejaste ningún cobro: pasa el chat al equipo (ready_to_buy) con lo que quiere.')] + ($links !== [] ? ['products' => $links] : []);
    }
}
