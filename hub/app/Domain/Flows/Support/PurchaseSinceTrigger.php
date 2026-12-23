<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\Message;

/**
 * ¿La persona ya compró mientras este mensaje de una automatización esperaba en la fila? (0.75.0)
 *
 * El recorrido se detiene solo cuando compra, pero un mensaje que ya salió del recorrido (en la fila o aplazado por el
 * horario) llegaba igual: «Olvidaste tu carrito» a la mañana siguiente de haber comprado. El job de envío lo pregunta:
 *
 * - carrito o checkout abandonado: el recorrido ya cumplió su meta, su carrito ya tiene pedido, o la persona hizo un pedido
 *   después de entrar;
 * - pago pendiente: ese pedido ya no espera el pago (`orderClosed`). El motor lo mira también antes de armar el mensaje
 *   (`SendHandler`) y termina el recorrido.
 */
final class PurchaseSinceTrigger
{
    /** Pedidos que no cuentan como compra. */
    private const NOT_A_PURCHASE = ['cancelled', 'failed', 'refunded', 'trash'];

    /** El recorrido que mandó este mensaje (clave de SendHandler: `run:{run}:{nodo}:{intento}`), si lo mandó una automatización. */
    public static function run(Message $message): ?FlowRun
    {
        $id = self::runId($message);

        return $id !== null ? FlowRun::query()->find($id) : null;
    }

    public static function runId(Message $message): ?string
    {
        return $message->source_type === 'flow' && $message->idempotency_key !== null && preg_match('/^run:([0-9A-Z]{26}):/', $message->idempotency_key, $m) === 1 ? $m[1] : null;
    }

    public static function happened(Message $message): bool
    {
        $run = self::run($message);
        if ($run === null || $run->isTest()) {
            return false;
        }
        $context = (array) ($run->context ?? []);
        $props = (array) ($context['props'] ?? []);

        return match ($context['trigger'] ?? null) {
            'cart.abandoned', 'checkout.started' => $run->exit_reason === 'goal_reached' || self::cartClosed($props) || Order::query()->where('contact_id', $run->contact_id)
                ->where('created_at', '>=', $run->started_at)->whereNotIn('status', self::NOT_A_PURCHASE)->exists(),
            'order.payment_pending' => self::orderClosed($run),
            default => false,
        };
    }

    /** @param array<string, mixed> $props */
    private static function cartClosed(array $props): bool
    {
        $cart = is_string($props['cart_id'] ?? null) ? Cart::findByPublicId($props['cart_id']) : null;

        return $cart !== null && in_array($cart->status, ['recovered', 'converted'], true);
    }

    /**
     * ¿El pedido de un recorrido de «pago pendiente» ya no espera el pago? Lo pagaron, se canceló (WooCommerce lo hace a la
     * hora), es contraentrega o la persona hizo otro después: el recordatorio que vale es el del último. Uno fallido
     * sigue esperando: el enlace sirve para reintentar.
     */
    public static function orderClosed(FlowRun $run): bool
    {
        $context = (array) ($run->context ?? []);
        $props = (array) ($context['props'] ?? []);
        $id = $props['order']['order_id'] ?? $props['order_id'] ?? null;
        if (($context['trigger'] ?? null) !== 'order.payment_pending' || ! is_scalar($id)) {
            return false;
        }
        $order = Order::query()->where('contact_id', $run->contact_id)->when($run->siteId() !== null, fn ($q) => $q->where('site_id', $run->siteId()))
            ->where('external_id', (string) $id)->orderByDesc('created_at')->first();
        if ($order === null) {
            return false;
        }

        return $order->is_paid || (bool) $order->getAttribute('is_cod') || in_array($order->status, ['cancelled', 'refunded', 'trash'], true)
            || Order::query()->where('contact_id', $run->contact_id)->whereKeyNot($order->id)->where('created_at', '>', $order->created_at)
                ->whereNotIn('status', self::NOT_A_PURCHASE)->exists();
    }
}
