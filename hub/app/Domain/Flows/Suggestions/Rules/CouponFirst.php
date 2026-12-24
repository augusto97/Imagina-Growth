<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\GraphEdit;
use App\Domain\Flows\Suggestions\LibraryMessages;
use App\Domain\Flows\Suggestions\Proposal;
use App\Domain\Flows\Support\TriggerData;

/**
 * Regala el descuento: el cupón va en el primer mensaje de un carrito, un pago pendiente o un producto que miraron. Pasa al último: el primero
 * recuerda, sin descuento. Una bienvenida, un cumpleaños o un regreso no se tocan: ahí el regalo es el motivo del mensaje.
 */
final class CouponFirst implements SuggestionRule
{
    /** El recordatorio sin descuento de cada canal, según cómo empieza. */
    private const PLAIN = [
        'cart.abandoned' => [NodeTypes::SEND_EMAIL => 'abandoned_cart_1', NodeTypes::SEND_WHATSAPP => 'wa_abandoned_cart_1'],
        'checkout.started' => [NodeTypes::SEND_EMAIL => 'abandoned_checkout', NodeTypes::SEND_WHATSAPP => 'wa_abandoned_checkout'],
        'order.payment_pending' => [NodeTypes::SEND_EMAIL => 'payment_pending_1', NodeTypes::SEND_WHATSAPP => 'wa_payment_pending_1'],
        'product.viewed' => [NodeTypes::SEND_EMAIL => 'browse_abandonment'],
    ];

    public function key(): string
    {
        return 'coupon_first';
    }

    public function propose(FlowCase $case): ?Proposal
    {
        $plain = self::PLAIN[$case->event()] ?? null;
        $turns = $case->path?->turns() ?? [];
        $coupons = $case->graph->nodesOfType(NodeTypes::COUPON);
        if ($plain === null || count($turns) < 2 || count($coupons) !== 1 || $case->graph->next($coupons[0]['id'], 'failed') !== null) {
            return null;
        }
        $first = $turns[0];
        $last = $turns[count($turns) - 1];
        $entry = $this->entry($case, $last);
        if ($entry === null || ! $this->all($case, $first, true) || ! $this->comesBefore($case, $coupons[0]['id'], $first)) {
            return null;
        }
        foreach (array_slice($turns, 1, -1) as $middle) {
            if (! $this->all($case, $middle, false)) {
                return null;
            }
        }
        $edit = new GraphEdit($case->graph);
        if ($this->all($case, $last, true)) {
            // El último ya lo da: el primero pasa al recordatorio de la biblioteca, si no es uno que ya se manda después.
            foreach ($first as $node) {
                $key = $plain[$node['type']] ?? null;
                if ($key === null || $this->uses($case, $turns, $key) || LibraryMessages::state($case->workspace, $key) === LibraryMessages::BLOCKED
                    || TriggerData::missing(LibraryMessages::needs($key), (array) $case->flow->trigger, $case->graph, $node['id']) !== []) {
                    return null;
                }
                $edit->configure($node['id'], ['template_id' => null, 'template_key' => $key]);
            }
        } elseif ($this->all($case, $last, false) && array_column($first, 'type') === array_column($last, 'type')) {
            // El último no lo da: cambian de lugar los dos textos del negocio.
            foreach ($first as $i => $node) {
                $edit->configure($node['id'], self::text($last[$i]['config']));
                $edit->configure($last[$i]['id'], self::text($node['config']));
            }
        } else {
            return null;
        }
        $edit->move($coupons[0]['id'], $entry);
        $received = $case->received($first);
        if ($received['people'] < FlowCase::MIN_PEOPLE) {
            return null;
        }
        $config = $coupons[0]['config'];

        return new Proposal($this->key(), $case, $edit, [
            'people' => $received['people'],
            'discount' => CampaignCoupon::discount((string) ($config['kind'] ?? 'percent'), number_format((float) ($config['amount'] ?? 0), 2, '.', ''), (string) ($case->workspace->currency ?: 'COP')),
        ], $received['people'], 0.4);
    }

    /** @param  list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>  $nodes */
    private function all(FlowCase $case, array $nodes, bool $coupon): bool
    {
        foreach ($nodes as $node) {
            if (! in_array($node['type'], [NodeTypes::SEND_EMAIL, NodeTypes::SEND_WHATSAPP], true) || $case->template($node) === null || $case->showsCoupon($node) !== $coupon) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>>  $turns */
    private function uses(FlowCase $case, array $turns, string $key): bool
    {
        foreach (array_merge(...$turns) as $node) {
            if ($case->template($node)?->library_key === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Por dónde se llega al último mensaje: el mensaje o la división por canal que lo reparte. Null si se llega por varios lados.
     *
     * @param  list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>  $last
     */
    private function entry(FlowCase $case, array $last): ?string
    {
        $ids = array_column($last, 'id');
        $from = [];
        foreach ($case->graph->edges as $edge) {
            if (in_array($edge['to'], $ids, true) && ! in_array($edge['from'], $ids, true)) {
                $from[$edge['from']] = $edge['to'];
            }
        }
        if (count($from) !== 1) {
            return null;
        }
        $id = (string) array_key_first($from);

        return ($case->graph->node($id)['type'] ?? null) === NodeTypes::CHANNEL_SPLIT ? $id : $from[$id];
    }

    /** @param  list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>  $first */
    private function comesBefore(FlowCase $case, string $coupon, array $first): bool
    {
        $seen = [$coupon => true];
        for ($queue = [$coupon]; $queue !== [];) {
            foreach ($case->graph->outgoing((string) array_shift($queue)) as $edge) {
                if (! isset($seen[$edge['to']])) {
                    $seen[$edge['to']] = true;
                    $queue[] = $edge['to'];
                }
            }
        }

        return array_diff(array_column($first, 'id'), array_keys($seen)) === [];
    }

    /**
     * Lo que dice cuál es el mensaje; lo demás del paso (el tipo, el número) se queda donde está.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function text(array $config): array
    {
        return ['template_id' => $config['template_id'] ?? null, 'template_key' => $config['template_key'] ?? null];
    }
}
