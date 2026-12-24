<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\Bookings\Http\Public\BookingHoldPage;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * El dinero en la página de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): cuánto ha pagado, qué sigue y cómo. Las cuentas son
 * de `QuoteMoney` y el enlace lo crea `QuoteCharge`; esto solo lo dice. **Volver de la pasarela no es haber pagado:** lo que traiga la
 * dirección no cuenta, se le pregunta a la pasarela.
 */
final class QuotePayment
{
    /** Cada cuánto, como mucho, se le pregunta a la pasarela por el mismo enlace. */
    private const ASK_EVERY = 20;

    public function __construct(private readonly CheckPaymentLink $check) {}

    /**
     * @return array{kind: string|null, next: string, left: string|null, paid: string|null, free: bool, payments: list<string>, extra: list<string>, processing: bool, provider: string|null, by_hand: string|null, online: bool, waiting: bool}
     */
    public function view(Workspace $ws, SalesQuote $q, string $state): array
    {
        $money = QuoteMoney::of($q);
        $account = self::account($q);
        $cash = fn (string $v): string => QuoteTexts::money($v, $q->currency);
        $some = BigDecimal::of($money->paid)->isPositive();
        $byHand = QuoteSettings::for($ws)['pay_by_hand'];

        return [
            'kind' => $state === 'accepted' ? $money->kind : null,
            'next' => $cash($money->next),
            // Lo que queda después de lo que toca pagar ahora.
            'left' => Decimal::equals($money->left, $money->next) ? null : $cash((string) BigDecimal::of($money->left)->minus($money->next)),
            'paid' => $some ? $cash($money->paid) : null,
            'free' => BigDecimal::of($q->total)->isZero(),
            'payments' => $some ? self::payments($q, QuoteDesk::timezoneOf($ws)) : [],
            'extra' => array_values(PaymentLink::query()->where('sales_quote_id', $q->id)->where('review_reason', 'duplicate')->where('status', 'paid')->orderBy('id')->get()
                ->map(fn (PaymentLink $l): string => $cash((string) ($l->paid_amount ?? $l->amount)))->all()),
            'processing' => $money->pending?->processing_at !== null,
            'provider' => $account !== null ? PaymentTexts::provider($account->provider) : null,
            'by_hand' => $byHand !== null && trim($byHand) !== '' ? trim($byHand) : null,
            'online' => $account !== null,
            // Hay un enlace que todavía puede pagar: al volver, la página pregunta sola.
            'waiting' => $money->pending !== null,
        ];
    }

    /** Vuelve de la pasarela y el aviso todavía no llega: se le pregunta, cada 20 segundos como mucho. */
    public function ask(Workspace $ws, SalesQuote $q): void
    {
        $link = PaymentLink::query()->where('sales_quote_id', $q->id)->whereIn('status', ['pending', 'expired'])->whereNotNull('external_id')->orderByDesc('id')->first();
        if ($link === null || ! Cache::add(RedisKey::for($ws->id, 'sales_quote:check:'.$link->id), 1, self::ASK_EVERY)) {
            return;
        }
        try {
            $this->check->handle($link);
        } catch (PaymentGatewayException) {
            // La pasarela no responde: queda la tarea que revisa los enlaces.
        }
    }

    public static function isBack(Request $request): bool
    {
        return BookingHoldPage::isBack($request);
    }

    /** Lo que cambia en la página cuando se mueve la plata: cuánto entró, si hay un pago en camino y si hay algo por devolver. */
    public function pulse(SalesQuote $q): string
    {
        $links = PaymentLink::query()->where('sales_quote_id', $q->id)->where(fn ($w) => $w->where('status', 'paid')->orWhere(fn ($p) => $p->where('status', 'pending')->whereNotNull('processing_at')))
            ->orderBy('id')->get(['id', 'workspace_id', 'status', 'paid_amount', 'review_reason']);

        return $links->map(fn (PaymentLink $l): string => $l->id.$l->status.$l->paid_amount.$l->review_reason)->implode(',');
    }

    /**
     * A dónde le pregunta: el WhatsApp del chat de donde salió o, si no fue uno, el del negocio. Null si no tiene ninguno.
     */
    public function talk(Workspace $ws, SalesQuote $q): ?string
    {
        $chat = $q->conversation_id !== null ? Conversation::query()->find($q->conversation_id) : null;
        $account = $chat !== null ? ChannelAccount::query()->where('channel', Channel::WhatsApp->value)->whereIn('status', ChannelAccount::CONNECTED)->find($chat->channel_account_id) : null;

        return WhatsAppNumber::digits($ws, $account ?? WhatsAppNumber::account(null));
    }

    /** La cuenta con la que se cobra, si sirve para esta moneda: lo mismo que revisa `QuoteCharge`. */
    private static function account(SalesQuote $q): ?PaymentAccount
    {
        $account = PaymentAccount::preferred();

        return $account !== null && strtoupper($account->currency) === strtoupper($q->currency) ? $account : null;
    }

    /** @return list<string> «$600.000 el lunes 4 de enero, con PSE» */
    private static function payments(SalesQuote $q, string $tz): array
    {
        return array_values(PaymentLink::query()->where('sales_quote_id', $q->id)->where('status', 'paid')->whereNotNull('counts_in')->orderBy('paid_at')->orderBy('id')->get()
            ->map(fn (PaymentLink $l): string => (string) ($l->payment_method !== null
                ? __(':amount el :day, con :method', ['amount' => QuoteTexts::money((string) $l->paid_amount, $l->currency), 'day' => QuoteTexts::day($l->paid_at ?? now(), $tz), 'method' => PaymentTexts::method($l->payment_method)])
                : __(':amount el :day', ['amount' => QuoteTexts::money((string) $l->paid_amount, $l->currency), 'day' => QuoteTexts::day($l->paid_at ?? now(), $tz)])))->all());
    }
}
