<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Outcomes;

use App\Domain\Commerce\Models\Order;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Services\Leads\Jobs\WinLeadFromOrder;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lo que dicen los datos de cómo termina un chat (0.88.0, docs/diseno/equipo-en-orden.md §4), sin preguntarle a la IA:
 *
 * - pagó un pedido o un enlace **que salió de este chat** → Vendido;
 * - se le mandó un enlace, un carrito o una cotización y no ha pagado → Cotizado;
 * - lo último es nuestro y lleva un día sin responder → No respondió.
 *
 * Solo cuenta lo de esta vez: desde que se cerró por última vez (lo que pagó con el chat cerrado y escribió para contarlo, también) y
 * hasta 30 días atrás. Es una propuesta: ninguna venta sale de aquí.
 */
final class OutcomeFacts
{
    public const PAID = 'paid';

    public const QUOTED = 'quoted';

    public const SILENT = 'silent';

    /** Más atrás no es de esta vez. */
    private const MAX_DAYS = 30;

    /** Sin responder, desde lo primero nuestro que quedó sin respuesta. */
    private const SILENT_HOURS = 24;

    /** Los mensajes nuestros en los que se busca un enlace para comprar o pagar. */
    private const LOOK_BACK = 200;

    /**
     * Lo que proponen los datos, si el negocio ofrece ese resultado.
     *
     * @return array{0: string|null, 1: string|null} el resultado y por qué
     */
    public static function propose(Workspace $workspace, Conversation $c): array
    {
        [$key, $why] = self::read($c);
        $key = CloseOutcomes::offered($workspace, $key);

        return [$key, $key !== null ? $why : null];
    }

    /** Desde cuándo cuenta lo que pasó en el chat para decir cómo termina esta vez. */
    public static function since(Conversation $c): CarbonImmutable
    {
        $from = $c->status === 'closed' ? $c->opened_at : ($c->outcome_at ?? $c->opened_at);
        $floor = CarbonImmutable::now()->subDays(self::MAX_DAYS);

        return $from === null || $floor->greaterThan($from) ? $floor : CarbonImmutable::instance($from);
    }

    /** Cuando cierra la IA: si pagó, eso manda; si no, el que ella eligió de la lista y, si no eligió, lo que digan los datos. */
    public static function whenAiCloses(Workspace $workspace, Conversation $c, ?string $chosen): ?string
    {
        [$key, $why] = self::propose($workspace, $c);

        return $why === self::PAID ? $key : (CloseOutcomes::offered($workspace, $chosen) ?? $key);
    }

    /** El cierre por inactividad: dejó de responder, salvo que haya pagado algo que salió de este chat. */
    public static function whenIdle(Workspace $workspace, Conversation $c): ?string
    {
        return CloseOutcomes::offered($workspace, self::hasPaid($c, self::since($c), self::sells($c)) ? CloseOutcomes::SOLD : CloseOutcomes::NO_REPLY);
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function read(Conversation $c): array
    {
        $since = self::since($c);
        $sells = self::sells($c);

        return match (true) {
            self::hasPaid($c, $since, $sells) => [CloseOutcomes::SOLD, self::PAID],
            self::isQuoted($c, $since, $sells) => [CloseOutcomes::QUOTED, self::QUOTED],
            self::isSilent($c) => [CloseOutcomes::NO_REPLY, self::SILENT],
            default => [null, null],
        };
    }

    /**
     * Los enlaces para comprar o pagar que salieron por el chat (`payload.sell`, `SendInboxMessage`): el pedido pendiente o el cobro.
     *
     * @return list<array{order: string|null, link: string|null}>
     */
    private static function sells(Conversation $c): array
    {
        // El contenido va cifrado: la marca se busca al leerlo.
        $rows = Message::query()->where('conversation_id', $c->id)->where('created_at', '>=', self::since($c))->where('direction', 'out')->whereNotIn('status', Undelivered::STATUSES)
            ->orderByDesc('created_at')->limit(self::LOOK_BACK)->get(['id', 'payload']);
        $out = [];
        foreach ($rows as $m) {
            $sell = ((array) $m->payload)['sell'] ?? null;
            if (is_array($sell)) {
                $out[] = ['order' => is_string($sell['order'] ?? null) ? $sell['order'] : null, 'link' => is_string($sell['link'] ?? null) ? $sell['link'] : null];
            }
        }

        return $out;
    }

    /** @param list<array{order: string|null, link: string|null}> $sells */
    private static function hasPaid(Conversation $c, CarbonInterface $since, array $sells): bool
    {
        if (PaymentLink::query()->where('contact_id', $c->contact_id)->where('conversation_id', $c->id)->where('status', 'paid')->where('paid_at', '>=', $since)->exists()) {
            return true;
        }
        $sent = array_values(array_filter(array_column($sells, 'order')));
        $orders = Order::query()->where(fn ($q) => $q->where('contact_id', $c->contact_id)->orWhereIn('id', $sent))
            ->where('is_paid', true)->whereNotIn('status', WinLeadFromOrder::NOT_SALES)->where('paid_at', '>=', $since)->orderByDesc('paid_at')->limit(50)->get(['id', 'attributed_message_id']);
        if ($orders->isNotEmpty()) {
            $ids = array_map('strval', $orders->modelKeys());
            $credited = array_values(array_filter($orders->pluck('attributed_message_id')->all()));
            $carts = DB::table('ai_agent_turns')->where('workspace_id', $c->workspace_id)->where('conversation_id', $c->id)->where('is_test', false)->whereNotNull('cart_id')->where('created_at', '>=', $since)->pluck('cart_id')->all();
            if (array_intersect($sent, $ids) !== []
                || ($credited !== [] && Message::query()->whereIn('id', $credited)->where('conversation_id', $c->id)->exists())
                || ($carts !== [] && DB::table('carts')->where('workspace_id', $c->workspace_id)->whereIn('id', $carts)->where(fn ($q) => $q->whereIn('order_id', $ids)->orWhereIn('recovered_order_id', $ids))->exists())) {
                return true;
            }
        }

        // «Confirmar pago» (0.32.0): alguien del equipo revisó el comprobante en este chat.
        return ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'payment_confirmed')->where('created_at', '>=', $since)->exists();
    }

    /** @param list<array{order: string|null, link: string|null}> $sells */
    private static function isQuoted(Conversation $c, CarbonInterface $since, array $sells): bool
    {
        // Un cobro que el equipo anuló o que se devolvió no es una cotización.
        $links = array_values(array_filter(array_column($sells, 'link')));
        $off = $links === [] ? [] : array_map('strval', PaymentLink::query()->whereIn('id', $links)->whereIn('status', ['cancelled', 'refunded'])->pluck('id')->all());
        if (array_filter($sells, fn (array $s): bool => $s['link'] === null || ! in_array($s['link'], $off, true)) !== []) {
            return true;
        }

        return PaymentLink::query()->where('contact_id', $c->contact_id)->where('conversation_id', $c->id)->whereIn('status', ['pending', 'expired'])->where('created_at', '>=', $since)->exists()
            || Quote::query()->where('contact_id', $c->contact_id)->where('created_at', '>=', $since)->exists();
    }

    private static function isSilent(Conversation $c): bool
    {
        if ($c->awaiting_since !== null) {
            return false; // el que no ha respondido es el negocio
        }
        $said = fn () => Undelivered::said(Message::query()->where('conversation_id', $c->id));
        $heard = $said()->where('direction', 'in')->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'created_at']);
        $ours = $said()->where('direction', 'out')->when($heard?->created_at !== null, fn ($q) => $q->where('created_at', '>', $heard?->created_at))->orderBy('created_at')->first(['id', 'created_at']);

        return $ours?->created_at !== null && $ours->created_at->lessThanOrEqualTo(now()->subHours(self::SILENT_HOURS));
    }
}
