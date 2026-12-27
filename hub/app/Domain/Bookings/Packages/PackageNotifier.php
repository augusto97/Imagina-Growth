<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Access\BookingAccessLinks;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Support\BookingMail;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * «Listo, ya tienes 10 clases de yoga. Vence el 21 de marzo. Agenda la primera aquí: …» (0.83.0, docs/diseno/paquetes-sesiones.md §3): lo
 * que recibe quien paga un paquete con un enlace, con su enlace personal. Una vez por compra, por el primero que se pueda: el chat del
 * cobro, el WhatsApp de su ficha (con un número no oficial, o si tiene una conversación abierta) o su correo guardado. Lo que se registra
 * a mano no pasa por aquí. Si falla se reporta: el paquete ya quedó.
 *
 * El enlace personal abre la agenda como esa persona: solo va a un chat donde sabemos quién es (no al de la web) o a los datos
 * guardados en su ficha.
 */
final class PackageNotifier
{
    public function __construct(
        private readonly OrderChat $chat,
        private readonly MessageDispatcher $dispatcher,
        private readonly Branding $branding,
        private readonly BookingAccessLinks $links,
    ) {}

    public function bought(Workspace $ws, PackagePurchase $p, PaymentLink $link): void
    {
        try {
            $contact = Contact::query()->find($p->contact_id);
            if ($contact === null) {
                return;
            }
            $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
            $account = $conversation !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;
            $known = $conversation !== null && $conversation->contact_id === $contact->id && $account !== null && $account->channel !== Channel::Web && ChatIdentity::known($conversation);
            $whatsApp = ! $known && $contact->phone !== null && $contact->phone !== '' ? self::whatsApp() : null;
            $open = ! $known && $whatsApp === null ? self::openChat($contact) : null;
            $email = $contact->email !== null && $contact->email !== '';
            $url = $known || $whatsApp !== null || $open !== null || $email ? $this->links->create($ws, $contact, 'chat')['url'] : null;
            $paid = (string) __('Recibimos tu pago de :amount.', ['amount' => OrderActions::money((string) $link->paid_amount, $link->currency)]);
            $have = (string) __('Listo, ya tienes «:package».', ['package' => $p->name]);
            $expires = PackageTexts::expires($ws, $p);
            $say = fn (bool $withLink): string => implode(' ', array_filter([$have, $paid, $expires, $withLink && $url !== null ? __('Agenda la primera aquí: :url', ['url' => $url]) : __('Dinos qué día quieres la primera.')]));
            if ($conversation !== null && $conversation->contact_id === $contact->id && $this->chat->say($conversation, $say($known), null, self::key($p), 'auto')->sent() && $known) {
                return;
            }
            // Lo compró en la página: no hay un chat del cobro.
            if ($whatsApp !== null && $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $ws->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $p->publicId(),
                context: ['text' => $say(true)], idempotencyKey: self::key($p).':wa', channelAccountId: $whatsApp->id,
            ))->sent()) {
                return;
            }
            if ($open !== null && $this->chat->say($open, $say(true), null, self::key($p).':open', 'auto')->sent()) {
                return;
            }
            if ($url === null || ! $email) {
                return;
            }
            $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $ws->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $p->publicId(),
                context: ['subject' => __('Ya tienes tu paquete: :package', ['package' => $p->name])] + BookingMail::body($ws, $this->branding->for($ws)->primaryColor, $have, $p->name,
                    $expires ?? (string) __('No vence.'), $paid.' '.__('Agenda cada sesión cuando quieras.'), (string) __('Agendar la primera'), $url),
                idempotencyKey: self::key($p).':email',
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Por dónde le salió ese mensaje, si salió y no rebotó: la página de la compra solo dice lo que de verdad pasó.
     *
     * @return 'chat'|'whatsapp'|'email'|null
     */
    public static function sentBy(PackagePurchase $p): ?string
    {
        $key = self::key($p);
        $sent = Message::query()->whereIn('idempotency_key', [$key, $key.':wa', $key.':open', $key.':email'])->whereIn('status', ['queued', 'sending', 'sent', 'delivered', 'read'])->pluck('idempotency_key')->all();

        return match (true) {
            in_array($key.':wa', $sent, true) => 'whatsapp',
            in_array($key.':email', $sent, true) => 'email',
            in_array($key, $sent, true), in_array($key.':open', $sent, true) => 'chat',
            default => null,
        };
    }

    /** El WhatsApp con el que se le puede escribir primero a alguien sin una plantilla: el número principal, si no es oficial. */
    public static function whatsApp(): ?ChannelAccount
    {
        $account = ChannelAccount::defaultFor(Channel::WhatsApp);

        return $account !== null && $account->isUnofficial() ? $account : null;
    }

    /** Su última conversación de WhatsApp a la que hoy se le puede escribir. */
    private static function openChat(Contact $contact): ?Conversation
    {
        return Conversation::query()->where('contact_id', $contact->id)->where('window_expires_at', '>', now())
            ->whereIn('channel_account_id', ChannelAccount::query()->select('id')->where('channel', Channel::WhatsApp->value))->orderByDesc('last_message_at')->first();
    }

    private static function key(PackagePurchase $p): string
    {
        return 'pku:'.$p->id.':bought';
    }
}
