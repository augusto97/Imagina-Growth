<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Commerce\Models\Order;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué pasó con un enlace para comprar o pagar que salió por el chat (0.16.0): `sent` (enviado), `opened` (lo abrió:
 * clic en el enlace rastreado) o `paid` (el pedido quedó pagado: atribuido a ese mensaje o, si era el enlace de un pedido
 * pendiente, ese pedido; o el enlace de Mercado Pago o Wompi pagado, 0.51.0). Los mensajes llevan la marca
 * `payload.sell` (`kind`: cart | payment | pending_payment | charge, con `order` del pedido pendiente o `link` del enlace
 * de cobro). En lote: pocas consultas para todo el chat.
 *
 * Una cotización (0.92.0, `kind` quote con su `quote`) dice lo mismo de ella: enviada, la abrió, la aceptó (`accepted`) o la pagó. Trae su código
 * para abrirla desde la burbuja.
 */
final class SellStatus
{
    public const STATES = ['sent', 'opened', 'accepted', 'paid'];

    public static function resolve(bool $clicked, bool $paid): string
    {
        return $paid ? 'paid' : ($clicked ? 'opened' : 'sent');
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return array<string, array{kind: string, status: string, quote?: string}> por id interno del mensaje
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
        $linkIds = $marked->map(fn (Message $m) => ((array) $m->payload)['sell']['link'] ?? null)->filter(fn ($id) => is_string($id))->values()->all();
        $paidLinks = $linkIds === [] ? [] : array_flip(PaymentLink::query()->whereIn('id', $linkIds)->where('status', 'paid')->pluck('id')->all());

        $quotes = self::quotes($marked);
        $out = [];
        foreach ($marked as $m) {
            $sell = ((array) $m->payload)['sell'];
            if (($sell['kind'] ?? null) === 'quote') {
                if (($quote = $quotes[(string) ($sell['quote'] ?? '')] ?? null) !== null) {
                    $out[$m->id] = $quote;
                }

                continue;
            }
            $order = is_string($sell['order'] ?? null) ? $sell['order'] : null;
            $link = is_string($sell['link'] ?? null) ? $sell['link'] : null;
            $out[$m->id] = [
                'kind' => in_array($sell['kind'] ?? null, ['cart', 'payment', 'pending_payment', 'charge'], true) ? (string) $sell['kind'] : 'cart',
                'status' => self::resolve(
                    isset($clicked[$m->id]),
                    isset($paidByMessage[$m->id]) || ($order !== null && isset($paidOrders[$order])) || ($link !== null && isset($paidLinks[$link])),
                ),
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, Message>  $marked
     * @return array<string, array{kind: string, status: string, quote: string}> por id interno de la cotización
     */
    private static function quotes(Collection $marked): array
    {
        $ids = $marked->map(fn (Message $m) => ((array) $m->payload)['sell']['quote'] ?? null)->filter(fn ($id) => is_string($id))->unique()->values()->all();
        $quotes = $ids === [] ? collect() : SalesQuote::query()->whereIn('id', $ids)->get();
        $money = QuoteMoney::many($quotes->where('status', 'accepted'));

        return $quotes->mapWithKeys(fn (SalesQuote $q): array => [$q->id => ['kind' => 'quote', 'quote' => $q->publicId(), 'status' => match (true) {
            $q->status === 'accepted' => isset($money[$q->id]) && $money[$q->id]->kind === null ? 'paid' : 'accepted',
            default => $q->first_viewed_at !== null ? 'opened' : 'sent',
        }]])->all();
    }
}
