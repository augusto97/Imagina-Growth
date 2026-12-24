<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Notices;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Messaging\WebChat\Verify\CheckAddress;
use App\Domain\Messaging\WebChat\Verify\CheckChannels;
use App\Domain\Messaging\WebChat\Verify\CheckRules;
use App\Domain\Messaging\WebChat\Verify\CheckTemplate;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuotePage;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * El código para comprobar que es ella antes de aceptar (0.92.0, docs/diseno/venta-en-el-chat.md §2.3). Le llega al WhatsApp o al correo que
 * el negocio **ya tiene** de la persona: quien abra el enlace no puede escribir otro. Es de servicio, a cualquier hora y sin ofertas, y en
 * `messages` queda tapado (`SecretText`, 0.90.0).
 *
 * Primero, por donde ya habla con el negocio: con un chat de WhatsApp abierto, ahí mismo; si se cerró, por un número no oficial o con la
 * plantilla de códigos del oficial (`CheckTemplate`), que Meta cobra. A quien le llegó por otro lado, primero al correo.
 */
final class QuoteCode
{
    public const WHATSAPP = 'whatsapp';

    public const EMAIL = 'email';

    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    /**
     * Por dónde le puede llegar, el mejor primero, y cómo se lo decimos, tapado (vacío: escribe con nombre de usuario, sin número a la vista).
     *
     * @return array<string, string>
     */
    public function ways(Workspace $ws, SalesQuote $q): array
    {
        $contact = self::person($q);
        if ($contact === null) {
            return [];
        }
        $routes = self::routes($ws, $q, $contact);
        $email = trim((string) $contact->email);
        $ways = array_filter([
            self::WHATSAPP => $routes !== [] ? (string) CheckAddress::parse($ws, $contact->phone)?->mask : null,
            self::EMAIL => $email !== '' && CheckChannels::email($ws) ? CheckAddress::parse($ws, $email)?->mask : null,
        ], is_string(...));

        return ($routes[0][1] ?? null) !== null || self::cameByWhatsApp($q) ? $ways : array_reverse($ways, true);
    }

    /** Lo manda por el primer camino que salga. */
    public function send(Workspace $ws, SalesQuote $q, string $channel, string $code): bool
    {
        $contact = self::person($q);
        if ($contact === null) {
            return false;
        }
        $minutes = CheckRules::get('minutes', 10);
        $business = QuotePage::business($ws);
        $quote = mb_strtolower(QuoteTexts::numbered($q));
        $text = (string) __(':code es tu código para aceptar la :quote de :business. Vence en :minutes minutos. Escríbelo solo en la página de la cotización y no se lo des a nadie. Si no la estás aceptando, ignora este mensaje.',
            ['code' => SecretText::MASK, 'quote' => $quote, 'business' => $business, 'minutes' => $minutes]);
        $key = 'sqt:'.$q->id.':code:'.strtoupper((string) Str::ulid());
        $message = fn (Channel $to, MessageKind $kind, array $context, string $more = '', ?ChannelAccount $account = null, ?Conversation $chat = null): OutboundMessage => new OutboundMessage(
            workspaceId: $ws->id, contactId: $contact->id, channel: $to, kind: $kind, sourceType: $chat !== null ? 'inbox' : 'system', sourceId: $chat !== null ? $chat->id : $q->publicId(),
            context: $context, idempotencyKey: $key.$more, channelAccountId: $account?->id, secret: $code, secretSeconds: $minutes * 60);
        if ($channel === self::EMAIL) {
            return $this->dispatcher->dispatch($message(Channel::Email, MessageKind::Authentication, [
                'subject' => (string) __('Tu código para aceptar la :quote', ['quote' => $quote]), 'text' => $text,
                'html' => view('sales-quotes.code-mail', ['business' => $business, 'quote' => $quote, 'code' => SecretText::MASK, 'minutes' => $minutes,
                    'color' => PublicBooking::accent($ws, $this->branding->for($ws)->primaryColor)])->render(),
            ]))->sent();
        }
        foreach (self::routes($ws, $q, $contact) as $n => [$account, $chat, $template]) {
            // Lo que sale por un chat es un mensaje más de ese chat; lo que no, un código con su plantilla.
            $result = $this->dispatcher->dispatch($message(Channel::WhatsApp, $chat !== null ? MessageKind::Service : MessageKind::Authentication, ['text' => $text] + ($template === null ? [] : [
                'wa_template' => ['name' => $template->name, 'language' => $template->language, 'components' => CheckTemplate::components($template, SecretText::MASK)],
            ]), ':'.$n, $account, $chat));
            if ($result->sent()) {
                if ($chat !== null && $result->messageId !== null) {
                    // No contesta lo que la persona tenga pendiente: el chat sigue esperando lo mismo.
                    Message::query()->whereKey($result->messageId)->update(['conversation_id' => $chat->id]);
                    event(new InboxUpdated($ws->id, $chat->publicId(), 'outbound', $chat->assignee_id));
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Los caminos por WhatsApp, el mejor primero: su chat, otro que tenga abierto, un número no oficial y la plantilla de códigos.
     *
     * @return list<array{0: ChannelAccount, 1: Conversation|null, 2: WaTemplate|null}>
     */
    private static function routes(Workspace $ws, SalesQuote $q, Contact $contact): array
    {
        $numbers = ChannelAccount::query()->where('channel', Channel::WhatsApp->value)->whereIn('status', ChannelAccount::CONNECTED)->get()->filter(fn (ChannelAccount $a): bool => $a->acceptsSends())->keyBy('id');
        if ($numbers->isEmpty()) {
            return [];
        }
        $routes = [];
        $chats = Conversation::query()->where('contact_id', $contact->id)->whereIn('channel_account_id', $numbers->keys()->all())->orderByDesc('last_message_at')->limit(10)->get();
        foreach ($chats->sortByDesc(fn (Conversation $c): int => $c->id === $q->conversation_id ? 1 : 0) as $chat) {
            $account = $numbers->get($chat->channel_account_id);
            if ($account !== null && ! $chat->isBlocked() && ($account->isUnofficial() || $chat->window_expires_at?->isFuture() === true)) {
                $routes[] = [$account, $chat, null];
            }
        }
        if (trim((string) $contact->phone) !== '') {
            $default = ChannelAccount::defaultFor(Channel::WhatsApp);
            $ready = CheckTemplate::ready($ws);
            $routes = [...$routes, ...($default?->isUnofficial() === true ? [[$default, null, null]] : []), ...($ready !== null ? [[$ready['account'], null, $ready['template']]] : [])];
        }

        return array_slice($routes, 0, 3);
    }

    private static function cameByWhatsApp(SalesQuote $q): bool
    {
        $account = $q->conversation_id !== null ? Conversation::query()->whereKey($q->conversation_id)->value('channel_account_id') : null;

        return $account !== null && ChannelAccount::query()->whereKey($account)->where('channel', Channel::WhatsApp->value)->exists();
    }

    private static function person(SalesQuote $q): ?Contact
    {
        return $q->contact_id !== null ? Contact::query()->find($q->contact_id) : null;
    }
}
