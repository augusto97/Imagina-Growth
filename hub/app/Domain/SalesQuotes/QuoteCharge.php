<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Exceptions\LinkNotCreated;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * **La única que cobra una cotización** (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): el anticipo, todo o lo que falta, lo que diga
 * `QuoteMoney`. La usan la página del cliente, el equipo y el agente; nadie más crea un cobro con `sales_quote_id`. Con enlace, `handle`; lo
 * que pagaron por fuera, `record`.
 *
 * - **Un solo enlace vigente.** Pedirlo otra vez devuelve el mismo. Si ya no es lo que toca cobrar (otra versión, lo opcional que marcó, un
 *   pago que entró), `tidy` lo cierra, también en la pasarela, y sale uno nuevo.
 * - **Va con su chat y su lead,** para que la venta cuente donde nació, y recuerda qué versión paga: pagar es aceptar esa, no la que siguió.
 * - El de una que no han aceptado se acaba con ella: nadie paga mañana el precio que venció hoy.
 */
final class QuoteCharge
{
    /** Cuántas horas sirve un enlace. */
    public const HOURS = 72;

    public function __construct(
        private readonly CreatePaymentLink $create,
        private readonly SettlePaymentLink $settle,
        private readonly QuoteDesk $desk,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  'quote'|'inbox'|'lead'|'ai'|'api'  $via  `quote`: lo pidió el cliente en su página
     * @param  int|null  $seen  la versión que la persona está viendo; null: la de ahora
     * @param  string|null  $returnUrl  a dónde vuelve después de pagar
     *
     * @throws QuoteRefused no se puede cobrar; `reason` dice por qué
     * @throws LinkNotCreated la pasarela no lo creó; el mensaje es para el equipo
     */
    public function handle(SalesQuote $quote, string $via, ?string $userId = null, ?int $seen = null, ?string $returnUrl = null): PaymentLink
    {
        // Uno a la vez: el segundo toque espera a que la pasarela le responda al primero y se lleva ese mismo enlace.
        return Cache::lock(self::lock($quote), 60)->block(30, function () use ($quote, $via, $userId, $seen, $returnUrl): PaymentLink {
            $q = SalesQuote::query()->with('items')->findOrFail($quote->id);
            $money = self::chargeable($q, $seen);
            $account = PaymentAccount::preferred();
            if ($account === null || ! $account->isActive()) {
                throw QuoteRefused::because('no_account');
            }
            if (strtoupper($account->currency) !== strtoupper($q->currency)) {
                throw QuoteRefused::because('currency');
            }
            $live = $money->pending;
            if ($live !== null && $live->payment_account_id === $account->id && $live->url !== null && self::current($live, $q, $money)) {
                return $live;
            }
            self::tidy($q, all: true);
            $contact = Contact::query()->findOrFail($q->contact_id);
            $until = now()->addHours(self::HOURS);

            return $this->create->handle($contact, $q->conversation_id !== null ? Conversation::query()->find($q->conversation_id) : null, $q->lead_id !== null ? Lead::query()->find($q->lead_id) : null, [
                'kind' => (string) $money->kind, 'concept' => self::concept($q, $money), 'amount' => $money->next, 'account_id' => $account->publicId(),
                'expires_at' => $q->status !== 'accepted' && $q->expires_at?->lt($until) ? $q->expires_at : $until,
                'sales_quote_id' => $q->id, 'sales_quote_version' => $q->version, 'return_url' => $returnUrl,
            ], $via, $userId);
        });
    }

    /**
     * Lo que pagó por fuera, en efectivo, por transferencia o con datáfono (0.92.0): cuenta igual que si lo hubiera pagado en línea y también
     * es aceptarla, aunque haya vencido. Se deshace como los de un lead (`RecordLeadPayment::undo`).
     *
     * @param  string  $method  uno de `PaymentTexts::MANUAL_METHODS`
     * @param  string  $clientId  el del formulario: repetirlo (dos toques, la red que falla) no anota otro pago
     * @param  string|null  $userId  null si lo confirmó sola la app (0.96.0)
     * @param  CarbonImmutable|null  $paidAt  cuándo pagó, si se sabe (0.96.0: lo dice el banco); si no, ahora
     *
     * @throws QuoteRefused
     * @throws ValidationException el valor no está bien
     */
    public function record(SalesQuote $quote, string $amount, string $method, ?string $note, ?string $userId, string $clientId, ?CarbonImmutable $paidAt = null): PaymentLink
    {
        return Cache::lock(self::lock($quote), 60)->block(30, function () use ($quote, $amount, $method, $note, $userId, $clientId, $paidAt): PaymentLink {
            $same = PaymentLink::query()->where('client_id', $clientId)->where('sales_quote_id', $quote->id)->first();
            if ($same !== null) {
                return $same;
            }
            $q = SalesQuote::query()->with('items')->findOrFail($quote->id);
            if (in_array($q->status, ['draft', 'cancelled'], true)) {
                throw QuoteRefused::because($q->status);
            }
            $money = QuoteMoney::of($q);
            if ($money->kind === null) {
                throw QuoteRefused::because('settled');
            }
            $amount = Decimal::of($amount);
            if ((float) $amount <= 0 || (float) $amount > (float) $money->left) {
                throw ValidationException::withMessages(['amount' => __('Falta :left por pagar: escribe ese valor o menos.', ['left' => OrderActions::money($money->left, $q->currency)])]);
            }
            $note = trim((string) $note);
            $link = PaymentLink::query()->create([
                'workspace_id' => $q->workspace_id, 'provider' => PaymentLink::MANUAL, 'contact_id' => $q->contact_id, 'lead_id' => $q->lead_id, 'conversation_id' => $q->conversation_id,
                'kind' => $money->kind, 'concept' => mb_substr(self::concept($q, $money), 0, 120), 'amount' => $amount, 'currency' => $q->currency, 'status' => 'pending',
                'created_via' => 'quote', 'created_by' => $userId, 'client_id' => $clientId, 'sales_quote_id' => $q->id, 'sales_quote_version' => $q->version,
                'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                // Nunca espera un pago: si algo se corta aquí, vence en la siguiente revisión en vez de quedar «pendiente».
                'expires_at' => now(),
            ]);
            try {
                $this->settle->handle($link, new GatewayPayment('manual:'.$link->id, 'approved', $amount, $q->currency, $method, $paidAt ?? now()->toImmutable()));
            } catch (Throwable $e) {
                if ($link->refresh()->status !== 'paid') {
                    $link->delete();
                }
                throw $e;
            }
            // Aquí mismo, para que la pantalla ya la muestre aceptada; si algo falla, lo hace `AcceptPaidQuote`.
            rescue(fn () => $this->desk->accept($q, QuoteAcceptance::payment($q->version)));
            $this->audit->handle('payments.recorded', $link, ['link' => $link->publicId(), 'quote' => $q->publicId(), 'number' => $q->number, 'amount' => $amount,
                'currency' => $link->currency, 'method' => $method], $q->workspace_id, null, $userId);

            return $link->refresh();
        });
    }

    /** Si ahora mismo se le puede cobrar: para mostrar o no el botón. Lo mismo que revisa `handle`, menos la cuenta de cobros. */
    public static function owes(SalesQuote $quote): bool
    {
        try {
            self::chargeable($quote, null);
        } catch (QuoteRefused) {
            return false;
        }

        return true;
    }

    /**
     * Cierra los enlaces que ya no son lo que toca cobrar, aquí y en la pasarela. El que ya se está pagando (un PSE en camino) sigue: si
     * entra, se registra igual.
     *
     * @param  bool  $all  todos los que no han pagado, aunque el valor sea el mismo
     */
    public static function tidy(SalesQuote $quote, bool $all = false): int
    {
        $links = PaymentLink::live(PaymentLink::query()->where('sales_quote_id', $quote->id))->whereNull('processing_at')->get();
        if ($links->isEmpty()) {
            return 0;
        }
        $money = ! $all && ($quote->status === 'accepted' || $quote->waiting()) ? QuoteMoney::of($quote) : null;
        $closed = 0;
        foreach ($links as $link) {
            if ($money !== null && self::current($link, $quote, $money)) {
                continue;
            }
            // Solo la fecha: si el pago está entrando en este momento, gana el pago.
            $link->forceFill(['expires_at' => now()])->save();
            CancelLinkAtGateway::for($quote->workspace_id, $link->id);
            $closed++;
        }

        return $closed;
    }

    /** ¿Cobra justo lo que toca ahora, de la versión de ahora? Aceptada ya no hay otra versión: basta el valor. */
    private static function current(PaymentLink $link, SalesQuote $quote, QuoteMoney $money): bool
    {
        return $link->kind === $money->kind && Decimal::equals($link->amount, $money->next)
            && ($quote->status === 'accepted' || $link->sales_quote_version === $quote->version);
    }

    /** @throws QuoteRefused */
    private static function chargeable(SalesQuote $q, ?int $seen): QuoteMoney
    {
        $state = $q->state();
        if (in_array($state, ['draft', 'cancelled', 'expired', 'declined'], true)) {
            throw QuoteRefused::because($state);
        }
        if ($seen !== null && $seen !== $q->version && $state !== 'accepted') {
            $was = QuoteContent::atVersion($q, $seen);
            throw QuoteRefused::because('changed', $was !== null ? QuoteContent::changes($was, QuoteContent::of($q)) : []);
        }
        $money = QuoteMoney::of($q);
        if ($money->pending?->processing_at !== null) {
            throw QuoteRefused::because('processing');
        }
        if ($money->kind === null) {
            throw QuoteRefused::because('settled');
        }

        return $money;
    }

    private static function lock(SalesQuote $quote): string
    {
        return RedisKey::for($quote->workspace_id, 'sales_quote:charge:'.$quote->id);
    }

    /** Lo que la persona lee en la pasarela y en el chat. */
    private static function concept(SalesQuote $q, QuoteMoney $money): string
    {
        $name = $q->title !== null && $q->title !== '' ? $q->title : (string) __('Cotización :number', ['number' => (string) $q->number]);

        return match (true) {
            $money->kind === 'deposit' => (string) __('Anticipo · :name', ['name' => $name]),
            Decimal::equals($money->paid, '0') => $name,
            default => (string) __('Saldo · :name', ['name' => $name]),
        };
    }
}
