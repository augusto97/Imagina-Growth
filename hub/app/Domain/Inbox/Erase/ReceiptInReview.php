<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Erase;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Templates\Liquid\TemplateFilters;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * El comprobante de un pago por revisar no se borra (0.88.0, docs/diseno/equipo-en-orden.md §8.2): es con lo que el negocio comprueba que
 * le pagaron. **La** regla de cuándo sí:
 *
 * - `hold`: ese cliente tiene por pagar un pedido, un cobro o el saldo de una cita por lo que dice el comprobante (o no se alcanza a leer
 *   cuánto dice). Primero se confirma o se cancela ese pago.
 * - `check`: no hay nada registrado que lo espere (muchos negocios cobran por transferencia sin anotarlo) o el monto no coincide. Se puede,
 *   si la persona dice que ya lo revisó. También cuando la IA no llegó a leer la foto y ese cliente tiene algo por pagar.
 * - `free`: no es un comprobante, ya se confirmó con él o ya entró un pago por ese valor.
 */
final class ReceiptInReview
{
    public const FREE = 'free';

    public const CHECK = 'check';

    public const HOLD = 'hold';

    /** Un comprobante paga algo de antes, o lo que se anota enseguida. */
    private const BEFORE_DAYS = 60;

    private const AFTER_DAYS = 2;

    /** @return array{state: 'free'|'check'|'hold', text: string|null} `text`: qué pago es y cómo se resuelve */
    public static function of(Message $message, Conversation $chat, Workspace $workspace): array
    {
        $payload = (array) $message->payload;
        $vision = is_array($payload['vision'] ?? null) ? $payload['vision'] : [];
        $read = ($vision['status'] ?? null) === 'done';
        $isReceipt = $read && ($vision['kind'] ?? null) === 'payment_receipt';
        if (($read && ! $isReceipt) || ! in_array(ErasedFile::kind($payload), ['image', 'document'], true) || ($isReceipt && self::confirmed($message, $chat))) {
            return ['state' => self::FREE, 'text' => null];
        }
        $at = CarbonImmutable::instance($message->created_at ?? now());
        $people = $chat->contact_id !== null && ($contact = Contact::query()->find($chat->contact_id)) !== null ? ExportContactData::contactIds($contact) : [];
        $due = $people !== [] ? self::due($people, $at, $workspace) : [];
        if (! $isReceipt) {
            return $due === [] ? ['state' => self::FREE, 'text' => null]
                : ['state' => self::CHECK, 'text' => __('Este cliente tiene por pagar :what. Si es el comprobante, revisa el pago antes de borrarlo.', ['what' => $due[0]['what']])];
        }
        $receipt = is_array($vision['receipt'] ?? null) ? $vision['receipt'] : [];
        $amount = is_numeric($receipt['amount'] ?? null) && (float) $receipt['amount'] > 0 ? (float) $receipt['amount'] : null;
        foreach ($due as $d) {
            if ($amount === null || abs($d['amount'] - $amount) < 1) {
                return ['state' => self::HOLD, 'text' => __('Es el comprobante de un pago por revisar: :what. :how y después bórralo.', ['what' => $d['what'], 'how' => $d['how']])];
            }
        }
        if ($amount !== null && $people !== [] && self::paid($people, $at, $amount)) {
            return ['state' => self::FREE, 'text' => null];
        }

        return ['state' => self::CHECK, 'text' => $due !== []
            ? __('Es un comprobante de pago. Este cliente tiene por pagar :what, por otro valor.', ['what' => $due[0]['what']])
            : __('Es un comprobante de pago. Asegúrate de haberlo revisado: después no se puede recuperar.')];
    }

    /** Alguien confirmó un pago con ese mensaje (`ConfirmChatPayment`). */
    private static function confirmed(Message $message, Conversation $chat): bool
    {
        return ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'payment_confirmed')->where('data->receipt', $message->publicId())->exists();
    }

    /**
     * Lo que esas personas tienen por pagar alrededor de esa fecha: pedidos en espera, cobros sin pagar (o pagados a medias) y saldos de citas.
     *
     * @param  list<string>  $people
     * @return list<array{amount: float, what: string, how: string}>
     */
    private static function due(array $people, CarbonImmutable $at, Workspace $workspace): array
    {
        $around = [$at->subDays(self::BEFORE_DAYS), $at->addDays(self::AFTER_DAYS)];
        $money = fn (string|float|null $amount, ?string $currency): string => TemplateFilters::money((float) $amount, $currency ?: $workspace->currency, $workspace->locale ?: 'es-CO');
        $out = [];
        $orders = Order::query()->whereIn('contact_id', $people)->where('is_paid', false)->whereIn('status', ChatPayments::STATUSES)->whereBetween('created_at', $around)->orderByDesc('created_at')->limit(20)->get();
        foreach ($orders->filter(ChatPayments::confirmable(...)) as $o) {
            $out[] = ['amount' => (float) $o->total, 'what' => (string) __('el pedido #:number, por :amount', ['number' => $o->number, 'amount' => $money($o->total, $o->currency)]),
                'how' => (string) __('Confirma el pago o cancela el pedido')];
        }
        $links = PaymentLink::query()->whereIn('contact_id', $people)->whereBetween('created_at', $around)
            ->where(fn (Builder $q) => $q->where(fn (Builder $w) => PaymentLink::live($w))->orWhereNotNull('review_reason'))->orderByDesc('created_at')->limit(20)->get();
        foreach ($links as $l) {
            $concept = is_string($l->concept) && trim($l->concept) !== '' ? ' «'.trim($l->concept).'»' : '';
            $out[] = ['amount' => (float) $l->amount, 'what' => (string) __('el cobro:concept, por :amount', ['concept' => $concept, 'amount' => $money($l->amount, $l->currency)]),
                'how' => (string) __('Resuélvelo en Cobros')];
        }
        $appointments = Appointment::query()->whereIn('contact_id', $people)->where('balance_due', '>', 0)->where('ends_at', '>=', $around[0])->limit(20)->get();
        foreach ($appointments->filter(BalanceBook::chargeable(...)) as $a) {
            $out[] = ['amount' => (float) $a->balance_due, 'what' => (string) __('el saldo de su cita, por :amount', ['amount' => $money($a->balance_due, $a->getAttribute('currency'))]),
                'how' => (string) __('Anota ese pago en la cita')];
        }

        return $out;
    }

    /**
     * ¿Ya entró un pago por ese valor después de que mandó el comprobante?
     *
     * @param  list<string>  $people
     */
    private static function paid(array $people, CarbonImmutable $at, float $amount): bool
    {
        // Unos minutos antes también: lo confirma la pasarela mientras el cliente toma la foto.
        $since = $at->subDay();

        return Order::query()->whereIn('contact_id', $people)->where('is_paid', true)->where('paid_at', '>=', $since)->whereBetween('total', [$amount - 0.99, $amount + 0.99])->exists()
            || PaymentLink::query()->whereIn('contact_id', $people)->where('status', 'paid')->whereNull('review_reason')->where('paid_at', '>=', $since)
                ->whereBetween('paid_amount', [$amount - 0.99, $amount + 0.99])->exists();
    }
}
