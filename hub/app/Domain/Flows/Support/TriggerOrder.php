<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Flows\Actions\FinishRun;
use App\Domain\Flows\Engine\FlowEngine;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Cache;

/**
 * Una automatización que empezó por un pedido termina si ese pedido se cancela, falla, se reembolsa completo o se borra en la
 * tienda (0.78.0): nadie quiere «tu pedido sigue reservado» de uno que ya canceló. Se mira al llegar el aviso (`stopRuns`),
 * al retomar una espera (`FlowEngine`), antes de armar cada mensaje (`SendHandler`) y antes de mandarlo (`SendMessageJob`).
 *
 * Cuenta lo que pasó después de empezar: la automatización de «Pedido cancelado» sí sigue si el pedido está cancelado, y
 * termina si luego lo borran.
 */
final class TriggerOrder
{
    public const REASON = 'order_closed';

    /** Del que todavía puede pagarse al que ya no existe. */
    private const RANK = ['failed' => 1, 'cancelled' => 2, 'refunded' => 2, 'trash' => 3];

    private const CLOSING = ['order.cancelled', 'order.failed', 'order.refunded', 'order.status_changed'];

    /** ¿El pedido por el que empezó este recorrido ya no va? */
    public static function closed(FlowRun $run): bool
    {
        $context = (array) ($run->context ?? []);
        $trigger = (string) ($context['trigger'] ?? '');
        $props = (array) ($context['props'] ?? []);
        $id = $props['order']['order_id'] ?? $props['order_id'] ?? null;
        if ($run->isTest() || ! is_scalar($id) || (! str_starts_with($trigger, 'order.') && ! str_starts_with($trigger, 'shipment.'))) {
            return false;
        }
        // El propio recorrido esperaba que se cancelara para escribir de eso.
        if (in_array($context['last_event']['event'] ?? null, self::CLOSING, true)) {
            return false;
        }
        $status = (string) Order::query()->where('contact_id', $run->contact_id)->when($run->siteId() !== null, fn ($q) => $q->where('site_id', $run->siteId()))
            ->where('external_id', (string) $id)->orderByDesc('created_at')->value('status');
        // Un pago rechazado sigue esperando: el enlace del recordatorio sirve para reintentar (0.75.0).
        if ($status === 'failed' && $trigger === 'order.payment_pending') {
            return false;
        }
        $started = match ($trigger) {
            'order.failed' => 1,
            'order.cancelled', 'order.refunded' => 2,
            'order.status_changed' => self::RANK[(string) ($props['to'] ?? '')] ?? 0,
            default => 0,
        };

        return (self::RANK[$status] ?? 0) > $started;
    }

    /**
     * Lo mismo justo antes de escribir. A quien acaba de responder se le contesta igual: «Cancelamos tu pedido» sale después
     * de que la persona pidió cancelarlo.
     */
    public static function silences(FlowRun $run): bool
    {
        return (($run->context ?? [])['last_event']['event'] ?? null) !== 'message.replied' && self::closed($run);
    }

    /** ¿Este mensaje, que esperaba en la fila, es de una automatización de un pedido que ya no va? */
    public static function silencesMessage(Message $message): bool
    {
        $run = PurchaseSinceTrigger::run($message);

        return $run !== null && self::silences($run);
    }

    /**
     * El aviso de que un pedido se cerró: terminan los recorridos de ese pedido que estaban esperando. Los que van corriendo
     * (el que acaba de cancelarlo porque la persona lo pidió) siguen y se miran al escribir. Con un pago fallido no se cierra
     * aquí: la persona suele reintentar enseguida.
     *
     * @param  array<string, mixed>  $props
     */
    public static function stopRuns(string $contactId, string $event, array $props): void
    {
        $status = match ($event) {
            'order.cancelled' => 'cancelled',
            'order.refunded' => 'refunded',
            'order.status_changed' => (string) ($props['to'] ?? ''),
            default => '',
        };
        $orderId = $props['order']['order_id'] ?? $props['order_id'] ?? null;
        if ((self::RANK[$status] ?? 0) < 2 || ! is_scalar($orderId)) {
            return;
        }
        foreach (FlowRun::query()->where('contact_id', $contactId)->where('status', FlowRun::WAITING)->orderBy('id')->get() as $run) {
            $own = (array) (($run->context ?? [])['props'] ?? []);
            $id = $own['order']['order_id'] ?? $own['order_id'] ?? null;
            // El que espera justo este evento lo despierta FlowSignals.
            if (! is_scalar($id) || (string) $id !== (string) $orderId || $run->waiting_for === $event || ! self::closed($run)) {
                continue;
            }
            $lock = Cache::lock(FlowEngine::lockKey($run->id), 30);
            $lock->block(10);
            try {
                $run->refresh();
                if ($run->status === FlowRun::WAITING) {
                    app(FinishRun::class)->handle($run, FlowRun::EXITED, self::REASON);
                }
            } finally {
                $lock->release();
            }
        }
    }
}
