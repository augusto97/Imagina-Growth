<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners\Own;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCharges;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Payments\Models\PaymentAccount;

/**
 * El cobro de un producto de una tienda que no está en vivo (0.95.0, `Products\ProductChargeTools`): siempre lo manda una persona, que ve el precio
 * del catálogo y de cuándo es, y puede cambiar qué se cobra y cuánto. De ahí en adelante es un cobro como los demás (`ChargeRunner`).
 */
final class ProductChargeRunner extends OwnRunner
{
    public function __construct(private readonly ChargeRunner $charge) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::PRODUCT_CHARGE);
    }

    /**
     * @param  non-empty-list<array{name: string, options: string, quantity: int, price: string, sure: bool}>  $lines  `sure`: el catálogo dice si hay
     * @param  string  $asOf  de cuándo es el catálogo (`FeedDate::when`)
     * @return array{concept: string, amount: string, kind: string, currency: string, catalog: string}
     */
    public static function data(array $lines, string $total, string $currency, string $asOf): array
    {
        $priced = array_map(fn (array $l): string => __(':what a :price', ['what' => self::line($l['name'], $l['options'], $l['quantity']), 'price' => OrderActions::money($l['price'], $currency)]), $lines);
        $unknown = array_map(fn (array $l): string => $l['name'], array_filter($lines, fn (array $l): bool => ! $l['sure']));

        return ['concept' => self::concept($lines), 'amount' => $total, 'kind' => 'payment', 'currency' => $currency,
            'catalog' => implode("\n", [...$priced, __('Visto en la tienda :when', ['when' => $asOf]), ...($unknown !== [] ? [__('No dice si hay :what', ['what' => implode(', ', array_unique($unknown))])] : [])])];
    }

    public function values(AgentAction $action, array $input): array
    {
        return $this->charge->values($action, $input);
    }

    public function system(AgentAction $action): string
    {
        return $this->charge->system($action);
    }

    public function summary(ActionCall $call): string
    {
        return $this->charge->summary($call);
    }

    public function fields(ActionCall $call): array
    {
        return [...$this->charge->fields($call), self::field('catalog', (string) __('En el catálogo'), self::str($call, 'catalog'))];
    }

    public function cannot(ActionCall $call): ?string
    {
        $account = PaymentAccount::preferred();

        return $account !== null && $account->currency !== self::str($call, 'currency')
            ? (string) __('Tu cuenta ahora cobra en :now y este cobro está en :was. Dile que no y mándale el enlace del producto.', ['now' => $account->currency, 'was' => self::str($call, 'currency')])
            : $this->charge->cannot($call);
    }

    public function run(ActionCall $call): ActionOutcome
    {
        return ($why = $this->cannot($call)) !== null ? ActionOutcome::failed('refused', 0, why: $why) : $this->charge->run($call);
    }

    /**
     * «Tenis urbanos (40, Negro) × 2 + Gorra clásica», o el primero y cuántos más si no cabe: es lo que la persona lee al pagar.
     *
     * @param  non-empty-list<array{name: string, options: string, quantity: int, price: string, sure: bool}>  $lines
     */
    private static function concept(array $lines): string
    {
        $all = implode(' + ', array_map(fn (array $l): string => self::line($l['name'], $l['options'], $l['quantity']), $lines));
        if (mb_strlen($all) <= AgentCharges::CONCEPT_MAX) {
            return $all;
        }
        $more = count($lines) - 1;
        $tail = $more > 0 ? ' '.trans_choice('y :count producto más|y :count productos más', $more, ['count' => $more]) : '';
        [$first, $room] = [$lines[0], AgentCharges::CONCEPT_MAX - mb_strlen($tail)];
        // Se recorta el nombre; la talla y cuántos son, no.
        $rest = mb_substr(self::line('', $first['options'], $first['quantity']), 0, $room - 20);

        return mb_strimwidth($first['name'], 0, $room - mb_strlen($rest), '…').$rest.$tail;
    }

    private static function line(string $name, string $options, int $quantity): string
    {
        return $name.($options !== '' ? " ({$options})" : '').($quantity > 1 ? " × {$quantity}" : '');
    }
}
