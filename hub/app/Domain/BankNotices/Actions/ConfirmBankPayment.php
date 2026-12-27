<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Actions;

use App\Domain\BankNotices\Matching\ExpectedPayment;
use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Matching\PaymentTargets;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\AutoConfirm;
use App\Domain\BankNotices\Support\BankPaymentRefused;
use App\Domain\Bookings\Balance\RecordBalancePayment;
use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Inbox\Actions\ConfirmChatPayment;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPaymentRefused;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\RecordLeadPayment;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * «Este pago es de…» (0.96.0, docs/diseno/correo-que-entra.md §5): una persona confirma de quién es un pago que avisó el banco, y pasa por la misma
 * puerta que si lo anotara a mano: el pedido con `ConfirmChatPayment`, un enlace con `SettlePaymentLink`, y el saldo de una cita, una cotización o
 * una venta con su «anotar un pago». La venta cuenta ahí, una vez; este pago solo guarda de dónde es.
 *
 * Dos personas a la vez lo confirman una vez, y si algo se corta a la mitad se puede repetir: el lugar queda apartado antes de abrir la puerta, y las
 * puertas reconocen el mismo pago (`key`).
 */
final class ConfirmBankPayment
{
    /** Cómo se confirma cuando no es el pago justo: es una parte y falta el resto, o se da por pagado así. */
    public const PART = 'part';

    public const WHOLE = 'whole';

    /** Ya estaba pagado: solo se anota que es de ahí. */
    public const ALREADY = 'already';

    /** @var array<int, string> */
    public const WAYS = [self::PART, self::WHOLE, self::ALREADY];

    public function __construct(
        private readonly ConfirmChatPayment $orders,
        private readonly SettlePaymentLink $links,
        private readonly RecordBalancePayment $balances,
        private readonly QuoteCharge $quotes,
        private readonly RecordLeadPayment $leads,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string  $id  el ID interno de lo que se pagó
     * @param  string|null  $userId  null si se confirma solo
     * @param  string|null  $as  uno de `WAYS`; null: el pago justo
     * @param  Conversation|null  $chat  donde queda la línea; null: el último de esa persona
     *
     * @throws BankPaymentRefused
     */
    public function handle(Workspace $workspace, BankPayment $payment, string $kind, string $id, ?string $userId, ?string $as = null, ?Conversation $chat = null): BankPayment
    {
        $as = in_array($as, self::WAYS, true) ? $as : null;
        try {
            return Cache::lock(self::lock($payment), 120)->block(15, fn (): BankPayment => $this->confirm($workspace, $payment, $kind, $id, $userId, $as, $chat));
        } catch (LockTimeoutException) {
            throw new BankPaymentRefused('busy', __('Alguien del equipo está confirmando este pago en este momento.'));
        }
    }

    public static function lock(BankPayment $payment): string
    {
        return RedisKey::for($payment->workspace_id, 'bankpay:'.$payment->id);
    }

    /** Con lo que las puertas reconocen que es el mismo pago. Uno que se soltó y se vuelve a confirmar es otro intento. */
    public static function key(BankPayment $payment): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'bank-payment:'.$payment->id.':'.($payment->undone_at?->getTimestamp() ?? 0))->toString();
    }

    private function confirm(Workspace $workspace, BankPayment $payment, string $kind, string $id, ?string $userId, ?string $as, ?Conversation $chat): BankPayment
    {
        $payment->refresh();
        $same = $payment->target_kind === $kind && $payment->target_id === $id;
        if ($payment->state === BankPayment::CONFIRMED && $same) {
            return $payment;
        }
        if (! $payment->isOpen() || $payment->amount === null || $payment->currency === null) {
            throw new BankPaymentRefused('taken', $payment->state === BankPayment::CONFIRMED ? __('Otra persona ya confirmó este pago en otra parte.') : __('Este pago ya no está por confirmar.'));
        }
        $target = PaymentTargets::find($workspace->id, $kind, $id, $payment->currency);
        if ($target === null || $target->currency !== $payment->currency) {
            throw new BankPaymentRefused('not_found', __('Eso ya no espera un pago. Búscalo otra vez.'), 404);
        }
        // Se cortó la vez pasada después de abrir la puerta: lo que esté pagado puede ser por este mismo pago.
        $resumed = $same;
        if ($target->paid && $as !== self::ALREADY && ! $resumed) {
            throw new BankPaymentRefused('paid', __('Ya está pagado. Si es este mismo pago, dilo y queda anotado ahí, sin contarse otra vez.'));
        }
        [$outcome, $counts] = $target->paid ? [$resumed ? BankPayment::PAID : BankPayment::ALREADY, null] : self::plan($target, $payment->amount, $as);
        $proposed = $userId === null ? $target->key() : PaymentMatcher::for($workspace->id, $payment)->match($payment)->proposed()?->of->key();
        $clear = $proposed === $target->key();
        $chat ??= self::chatOf($workspace, $target);

        // Se aparta antes: si algo falla después de contar la venta, repetirlo la reconoce en vez de contarla dos veces.
        $payment->forceFill(['target_kind' => $kind, 'target_id' => $id])->save();
        try {
            [$outcome, $record] = $counts !== null ? $this->door($workspace, $payment, $target, $counts, $outcome, $userId, $chat) : [$outcome, self::recorded($payment, $target)];
        } catch (Throwable $e) {
            $payment->forceFill(['target_kind' => null, 'target_id' => null])->save();
            throw self::refused($e);
        }
        $payment->forceFill(['state' => BankPayment::CONFIRMED, 'reason' => null, 'outcome' => $outcome, 'record_id' => $record, 'target_label' => mb_substr($target->label, 0, 160), 'contact_id' => $target->contactId, 'conversation_id' => $chat?->id,
            'was_clear' => $clear, 'auto' => $userId === null, 'resolved_by' => $userId, 'resolved_at' => now()])->save();
        $this->audit->handle($userId === null ? 'bank_payment.auto_confirmed' : 'bank_payment.confirmed', $payment,
            ['payment' => $payment->publicId(), 'target' => $target->kind, 'label' => $target->label, 'outcome' => $outcome, 'amount' => $payment->amount, 'currency' => $payment->currency, 'proposed' => $clear], $workspace->id, null, $userId);
        if ($proposed !== null && ! $clear) {
            AutoConfirm::corrected($workspace, $payment, false); // era de otra parte
        }
        $this->line($payment, $target, $chat, $userId);

        return $payment;
    }

    /**
     * Qué pasa con ese valor: cuánto se anota y si con eso queda pagado.
     *
     * @return array{0: string, 1: string|null} null: no pasa por ninguna puerta
     *
     * @throws BankPaymentRefused
     */
    private static function plan(ExpectedPayment $target, string $amount, ?string $as): array
    {
        if ($target->kind === ExpectedPayment::CONTACT) {
            return [BankPayment::NOTED, null];
        }
        if ($target->amount === null) {
            return [BankPayment::PAID, $amount];
        }
        $short = Decimal::sub($target->amount, $amount);
        if (in_array($target->kind, [ExpectedPayment::BALANCE, ExpectedPayment::QUOTE], true)) {
            // Estas cuentan solas lo que va quedando. Lo que sobre no se anota: es del cliente.
            return [BankPayment::PAID, (float) $short < 0 ? $target->amount : $amount];
        }
        if ((float) $short <= 0) {
            return [BankPayment::PAID, $amount];
        }

        return match ($as) {
            self::PART => [BankPayment::PART, null],
            self::WHOLE => [BankPayment::PAID, $amount],
            default => throw new BankPaymentRefused('short', __('Faltan :missing para completarlo. Di si es una parte o si lo das por pagado así.', ['missing' => OrderActions::money($short, $target->currency)]), 422),
        };
    }

    /**
     * @return array{0: string, 1: string|null} qué pasó y el cobro que quedó anotado
     */
    private function door(Workspace $workspace, BankPayment $payment, ExpectedPayment $target, string $amount, string $outcome, ?string $userId, ?Conversation $chat): array
    {
        $paidAt = CarbonImmutable::instance($payment->paid_at ?? $payment->sent_at);
        $note = (string) __('Aviso del banco');
        $key = self::key($payment);
        if ($target->kind === ExpectedPayment::ORDER) {
            $done = $this->orders->mark($workspace, Order::query()->where('workspace_id', $workspace->id)->findOrFail($target->id), $chat, self::orderNote($workspace, $payment, $userId), $userId, byBank: true);
            // La tienda ya lo tenía pagado: este pago es de ahí, pero no lo pagó ahora.
            if ($done['paid_before']) {
                throw new BankPaymentRefused('paid', __('Otra persona lo acaba de dar por pagado. Si es este mismo pago, dilo y queda anotado ahí.'));
            }

            return [$done['status'] === 'already' ? BankPayment::ALREADY : $outcome, null];
        }
        if ($target->kind === ExpectedPayment::LINK) {
            $link = PaymentLink::query()->where('workspace_id', $workspace->id)->findOrFail($target->id);
            // Con las partes que ya habían llegado.
            $total = $target->amount !== null ? Decimal::add($amount, Decimal::sub(Decimal::of($link->amount), $target->amount)) : $amount;
            if (! $this->links->byBank($link, 'bank:'.$payment->id, $total, $paidAt, $userId)) {
                throw new BankPaymentRefused('paid', __('Otra persona lo acaba de dar por pagado. Si es este mismo pago, dilo y queda anotado ahí.'));
            }

            return [$outcome, $link->id];
        }
        $link = match ($target->kind) {
            ExpectedPayment::BALANCE => $this->balances->handle($workspace, Appointment::query()->where('workspace_id', $workspace->id)->findOrFail($target->id), $amount, 'transfer', $note, $userId, $key, $paidAt),
            ExpectedPayment::QUOTE => $this->quotes->record(SalesQuote::query()->where('workspace_id', $workspace->id)->findOrFail($target->id), $amount, 'transfer', $note, $userId, $key, $paidAt),
            default => $this->lead($workspace, $payment, $target, $amount, $note, $userId, $key, $paidAt),
        };

        return [$outcome, $link->id];
    }

    private function lead(Workspace $workspace, BankPayment $payment, ExpectedPayment $target, string $amount, string $note, ?string $userId, string $key, CarbonImmutable $paidAt): PaymentLink
    {
        // Una venta lleva su valor en la moneda del negocio.
        if ($payment->currency !== strtoupper((string) ($workspace->currency ?: 'COP'))) {
            throw new BankPaymentRefused('currency', __('Llegó en :theirs y tus ventas van en :ours. Anótalo a nombre de la persona y registra el pago en su venta con el valor que corresponda.', ['theirs' => $payment->currency, 'ours' => $workspace->currency]), 422);
        }

        return $this->leads->handle($workspace, Lead::query()->where('workspace_id', $workspace->id)->findOrFail($target->id), $amount, 'transfer', $note, $userId, $key, null, $paidAt);
    }

    /** El cobro que quedó anotado por este pago una vez que se cortó a la mitad. */
    private static function recorded(BankPayment $payment, ExpectedPayment $target): ?string
    {
        $query = PaymentLink::query()->where('workspace_id', $payment->workspace_id)->where('status', 'paid');
        $id = $target->kind === ExpectedPayment::LINK
            ? $query->whereKey($target->id)->where('provider_payment_id', 'bank:'.$payment->id)->value('id')
            : $query->where(fn ($q) => $q->where('client_id', self::key($payment))->orWhere('external_id', self::key($payment)))->value('id');

        return is_string($id) ? $id : null;
    }

    private static function orderNote(Workspace $workspace, BankPayment $payment, ?string $userId): string
    {
        $when = CarbonImmutable::instance($payment->paid_at ?? $payment->sent_at)->setTimezone($workspace->timezone)->isoFormat('D MMM, HH:mm');
        $amount = OrderActions::money((string) $payment->amount, (string) $payment->currency);
        $name = $userId !== null ? (User::query()->find($userId)?->name ?: (string) __('el equipo')) : null;

        return $name !== null
            ? (string) __('Pago confirmado por :name con el aviso del banco: :amount, :when', ['name' => $name, 'amount' => $amount, 'when' => $when])
            : (string) __('Pago confirmado solo con el aviso del banco: :amount, :when', ['amount' => $amount, 'when' => $when]);
    }

    /** El último chat de esa persona, si tiene. */
    public static function chatOf(Workspace $workspace, ExpectedPayment $target): ?Conversation
    {
        $own = $target->conversationId !== null ? Conversation::query()->where('workspace_id', $workspace->id)->find($target->conversationId) : null;

        return $own ?? ($target->contactId !== null ? Conversation::query()->where('workspace_id', $workspace->id)->where('contact_id', $target->contactId)
            ->orderByRaw('last_message_at IS NULL')->orderByDesc('last_message_at')->orderByDesc('id')->first() : null);
    }

    /** La línea en la historia del chat. La del pedido y la del enlace ya las dejaron sus puertas. */
    private function line(BankPayment $payment, ExpectedPayment $target, ?Conversation $chat, ?string $userId): void
    {
        $said = $payment->outcome === BankPayment::PAID && in_array($target->kind, [ExpectedPayment::ORDER, ExpectedPayment::LINK], true);
        if ($chat === null || $said) {
            return;
        }
        ConversationEvent::record($payment->workspace_id, $chat->id, BankPayment::EVENT, $userId ?? 'system', ['status' => $payment->outcome, 'amount' => (string) $payment->amount,
            'currency' => (string) $payment->currency, 'concept' => $target->label]);
        event(new InboxUpdated($payment->workspace_id, $chat->publicId(), 'payment', $chat->assignee_id));
    }

    /** Lo que se le dice al cliente si quien confirma quiere avisarle. */
    public static function message(BankPayment $payment, ExpectedPayment $target): string
    {
        $amount = OrderActions::money((string) $payment->amount, (string) $payment->currency);
        $left = $target->amount !== null ? Decimal::sub($target->amount, (string) $payment->amount) : '0.00';

        return match (true) {
            (float) $left > 0 => (string) __('¡Recibimos tu pago de :amount! Quedan pendientes :left.', ['amount' => $amount, 'left' => OrderActions::money($left, $target->currency)]),
            $target->number !== null => ChatPayments::defaultMessage($target->number),
            default => (string) __('¡Recibimos tu pago de :amount! Gracias.', ['amount' => $amount]),
        };
    }

    private static function refused(Throwable $e): Throwable
    {
        return match (true) {
            $e instanceof ChatPaymentRefused => new BankPaymentRefused($e->reason, $e->getMessage(), $e->status),
            $e instanceof QuoteRefused => new BankPaymentRefused($e->reason, $e->getMessage()),
            $e instanceof BalanceNotPayable => new BankPaymentRefused($e->reason, $e->getMessage()),
            $e instanceof BookingBusy, $e instanceof LockTimeoutException => new BankPaymentRefused('busy', __('Alguien del equipo está con esto en este momento. Inténtalo de nuevo.')),
            $e instanceof ValidationException => new BankPaymentRefused('invalid', (string) (array_values($e->errors())[0][0] ?? $e->getMessage()), 422),
            default => $e,
        };
    }
}
