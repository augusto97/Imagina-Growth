<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Commerce\Models\Order;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué pasó con un enlace para comprar o pagar que salió por el chat (0.16.0): `sent` (enviado), `opened` (lo abrió:
 * clic en el enlace rastreado) o `paid` (el pedido quedó pagado: atribuido a ese mensaje o, si era el enlace de un pedido
 * pendiente, ese pedido). Los mensajes llevan la marca `payload.sell` (`kind`: cart | payment | pending_payment, y
 * `order` con el pedido pendiente). En lote: dos consultas para todo el chat.
 */
final class SellStatus
{
    public const STATES = ['sent', 'opened', 'paid'];

    public static function resolve(bool $clicked, bool $paid): string
    {
        return $paid ? 'paid' : ($clicked ? 'opened' : 'sent');
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return array<string, array{kind: string, status: string}> por id interno del mensaje
     */
    public static function forMessages(Collection $messages): array
    {
        $marked = $messages->filter(fn (Message $m) => $m->direction === 'out' && is_array(((array) $m->payload)['sell'] ?? null));
        if ($marked->isEmpty()) {
            return [];
        }
        $ids = $marked->pluck('id')->all();
        $clicked = array_flip(DB::table('tracked_links')->whereIn('message_id', $ids)->where('clicks', '>', 0)->pluck('message_id')->all());
        $paidByMessage = array_flip(Order::query()->whereIn('attributed_message_id', $ids)->where('is_paid', true)->pluck('attributed_message_id')->all());
        $orderIds = $marked->map(fn (Message $m) => ((array) $m->payload)['sell']['order'] ?? null)->filter(fn ($id) => is_string($id))->values()->all();
        $paidOrders = $orderIds === [] ? [] : array_flip(Order::query()->whereIn('id', $orderIds)->where('is_paid', true)->pluck('id')->all());

        $out = [];
        foreach ($marked as $m) {
            $sell = ((array) $m->payload)['sell'];
            $order = is_string($sell['order'] ?? null) ? $sell['order'] : null;
            $out[$m->id] = [
                'kind' => in_array($sell['kind'] ?? null, ['cart', 'payment', 'pending_payment'], true) ? (string) $sell['kind'] : 'cart',
                'status' => self::resolve(isset($clicked[$m->id]), isset($paidByMessage[$m->id]) || ($order !== null && isset($paidOrders[$order]))),
            ];
        }

        return $out;
    }
}
