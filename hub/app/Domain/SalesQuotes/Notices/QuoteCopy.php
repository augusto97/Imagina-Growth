<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Notices;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Packages\PackageNotifier;
use App\Domain\Bookings\Support\BookingMail;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * Lo que recibe el cliente de su cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): su copia cuando la acepta y, en el mensaje de un
 * pago, el enlace para ver cómo va. La copia sale una vez y por el primero que se pueda: su chat, su WhatsApp (con un número no oficial, o si
 * tiene una conversación abierta) o su correo. Si no sale por ninguno, la página dice que la copia es ella misma.
 */
final class QuoteCopy
{
    private const OUT = ['queued', 'sending', 'sent', 'delivered', 'read'];

    public function __construct(private readonly OrderChat $chat, private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    /** La aceptó. Lo que anota el equipo no le escribe a nadie; lo que se aceptó pagando ya lleva el enlace en el mensaje del pago, si salió de un chat. */
    public function accepted(Workspace $ws, SalesQuote $q): void
    {
        if ($q->status !== 'accepted' || $q->accepted_by === 'staff' || ($q->accepted_by === 'payment' && $q->conversation_id !== null)) {
            return;
        }
        try {
            PublicBooking::run($ws, fn () => $this->send($ws, $q));
        } catch (Throwable $e) {
            report($e); // la aceptación ya quedó
        }
    }

    /**
     * Por dónde le salió, si salió: la página solo dice lo que de verdad pasó.
     *
     * @return 'chat'|'whatsapp'|'email'|null
     */
    public static function sentBy(SalesQuote $q): ?string
    {
        $key = self::key($q);
        $sent = Message::query()->whereIn('idempotency_key', [$key, $key.':wa', $key.':open', $key.':email'])->whereIn('status', self::OUT)->pluck('idempotency_key')->all();

        return match (true) {
            in_array($key.':wa', $sent, true), in_array($key.':open', $sent, true) => 'whatsapp',
            in_array($key.':email', $sent, true) => 'email',
            in_array($key, $sent, true) => 'chat',
            default => null,
        };
    }

    /**
     * «¡Recibimos tu anticipo de $600.000! …»: lo que se le contesta en el chat cuando paga. No dice que quedó aceptada: si el negocio la cambió
     * o la retiró mientras pagaba, no lo está, y la página ya dice la verdad.
     */
    public static function paid(Workspace $ws, SalesQuote $q, PaymentLink $link): string
    {
        return (string) __($link->kind === 'deposit' ? '¡Recibimos tu anticipo de :amount por :concept! Gracias. Aquí ves cómo va: :url' : '¡Recibimos tu pago de :amount por :concept! Gracias. Aquí ves cómo va: :url', [
            'amount' => QuoteTexts::money((string) $link->paid_amount, $link->currency), 'concept' => QuoteTexts::name($q), 'url' => QuoteLink::url($ws, $q),
        ]);
    }

    private function send(Workspace $ws, SalesQuote $q): void
    {
        $contact = $q->contact_id !== null ? Contact::query()->find($q->contact_id) : null;
        if ($contact === null || self::sentBy($q) !== null) {
            return;
        }
        [$key, $url, $name, $total] = [self::key($q), QuoteLink::url($ws, $q), QuoteTexts::name($q), QuoteTexts::money($q->total, $q->currency)];
        $text = (string) __('¡Listo! Aceptaste «:quote» por :total. Aquí tienes tu copia: :url', ['quote' => $name, 'total' => $total, 'url' => $url]);
        $chat = $q->conversation_id !== null ? Conversation::query()->where('contact_id', $contact->id)->find($q->conversation_id) : null;
        if ($chat !== null && $this->chat->say($chat, $text, null, $key, 'auto')->sent()) {
            return;
        }
        $phone = $contact->phone !== null && $contact->phone !== '';
        $account = $phone ? PackageNotifier::whatsApp() : null;
        if ($account !== null && $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $ws->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $q->publicId(),
            context: ['text' => $text], idempotencyKey: $key.':wa', channelAccountId: $account->id,
        ))->sent()) {
            return;
        }
        $open = Conversation::query()->where('contact_id', $contact->id)->where('window_expires_at', '>', now())->when($chat !== null, fn ($w) => $w->whereKeyNot($chat?->id))
            ->whereIn('channel_account_id', ChannelAccount::query()->select('id')->where('channel', Channel::WhatsApp->value))->orderByDesc('last_message_at')->first();
        if ($open !== null && $this->chat->say($open, $text, null, $key.':open', 'auto')->sent()) {
            return;
        }
        if ($contact->email === null || $contact->email === '') {
            return;
        }
        $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $ws->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $q->publicId(),
            context: ['subject' => (string) __('Tu copia: :quote', ['quote' => $name])] + BookingMail::body($ws, $this->branding->for($ws)->primaryColor, (string) __('Aceptaste esta cotización'), $name,
                $total, (string) __('Quedó guardado exactamente lo que aceptaste, con la fecha y la hora. Desde aquí la puedes ver, imprimir y pagar.'), (string) __('Ver mi copia'), $url),
            idempotencyKey: $key.':email',
        ));
    }

    private static function key(SalesQuote $q): string
    {
        return 'sqt:'.$q->id.':copy';
    }
}
