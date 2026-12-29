<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Feed\Support\FeedLookup;
use App\Domain\Commerce\Feed\Support\FeedPrices;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Support\CartRestoreLink;
use App\Domain\Commerce\Support\ProductTax;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Email\Mailbox\MailDraft;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\LongText;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\WebChat\ChatStore;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteVars;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\DemoSite;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\PlusTax;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Envíos desde la bandeja (M11). Todo pasa por `MessageDispatcher` con la clave
 * `inbox:{conversación}:{uuid del cliente}` (un doble clic o un reintento nunca
 * duplica):
 *
 * - `text`: mensaje libre (de servicio), solo con la ventana de 24 h abierta. En
 *   Messenger e Instagram (0.69.9), una persona del equipo puede responder hasta 7 días después con la
 *   etiqueta `HUMAN_AGENT` (Fase 5).
 * - `template`: solo WhatsApp. Plantilla aprobada (utilidad o marketing según su
 *   categoría); funciona también fuera de la ventana. Las variables que escribe el
 *   agente llegan a la plantilla como `bandeja.<clave>`.
 * - `product`: precio y stock **en vivo** (`product.lookup`) con el enlace.
 * - `products` (0.27.0): de 1 a 3 productos (`product_ids`) con precio y stock en vivo. Si el proveedor manda imágenes,
 *   cada uno sale como su foto con el pie (nombre, precio y enlace rastreado; `ProductPhotos`), con la clave
 *   `inbox:{conversación}:{uuid}:{n}`; si no, un solo texto con todos (clave `…:1`). La política de envío y la ventana
 *   de 24 h son las de siempre (el despachador las revisa en cada mensaje).
 * - `cart_link`: carrito restaurable con los productos elegidos (y un cupón).
 * - `payment_link`: pedido pendiente en WooCommerce con su enlace de pago
 *   (`order.create_payment_link`). Si algo se envía, con `shipping` (0.80.0): la dirección y la tarifa que se eligió con
 *   `shippingQuote`; el mensaje dice cuánto son los productos, el envío y el total que calculó la tienda.
 * - `coupon`: cupón único para el contacto (`CouponIssuer`, origen `inbox`). El cupón y el pedido se crean solo si el mensaje
 *   puede salir y una vez por envío (0.78.0); si igual no sale, `text` trae el código o el enlace.
 * - `media` (0.9.0): un archivo subido antes (`InboxMedia::upload`, `upload_id`) con el texto como pie. Solo en los
 *   canales que mandan ese tipo de archivo (`ChannelCapabilities::$media`: WhatsApp oficial e Imagina Whats y, desde
 *   la 0.32.0, Messenger, Instagram sin audio y el chat de la web con fotos y PDF); el proveedor lo baja de una URL
 *   pública firmada y queda en `message_attachments` para verlo en el chat.
 *
 * En un chat de correo (0.96.0, `MailDraft`), `text` y `media` llevan además `files` (más archivos subidos) y `cc`: todo sale en un solo
 * correo, con la firma de quien lo escribió.
 *
 * Un texto que no cabe en un mensaje del canal, o en el pie del archivo, sale en varios seguidos (0.84.0, `SendTextParts`). Lo
 * que escribe una persona, en 5 como mucho (0.85.0): si son más, no sale nada y dice cuánto recortar.
 *
 * Lo que alguien escribe en el editor espera unos segundos por si se arrepiente (0.88.0, `HeldSends`): `check` lo revisa sin mandarlo y
 * `handle` lo manda después con `$clickedAt`, la hora del clic. Todo queda como si hubiera salido en ese momento: su lugar en el chat,
 * lo que tardó en responder y lo que el cliente escribió mientras tanto, que sigue sin leer.
 *
 * El enviado queda en la conversación (`conversation_id`), con su autor en
 * `conversation_events` (para las métricas por agente) y, si es la primera
 * respuesta del ciclo, su tiempo.
 */
final class SendInboxMessage
{
    /** El actor de lo que escribe otro sistema por la API pública (0.80.0): pausa la IA como el equipo, pero no es una persona. */
    public const API = 'api';

    public function __construct(
        private readonly MessageDispatcher $dispatcher,
        private readonly SendSiteCommand $site,
        private readonly CouponIssuer $coupons,
        private readonly UpdateConversation $update,
        private readonly DriverRegistry $drivers,
        private readonly SendPolicy $policy,
        private readonly SendTextParts $parts,
    ) {}

    /**
     * `rest` (0.85.0): el texto que faltó si salieron unos mensajes y otro no; lo que ya llegó no se vuelve a enviar.
     *
     * @param  array<string, mixed>  $input  type, client_id y lo propio de cada tipo
     * @param  CarbonImmutable|null  $clickedAt  la hora del clic de lo que esperó por si lo deshacían (0.88.0, solo desde `HeldSends`)
     * @return array{status: string, message_id: string|null, until: string|null, reason: string|null, text: string|null, sent?: int, rest?: string}
     */
    public function handle(Conversation $conversation, array $input, string $actor, ?CarbonImmutable $clickedAt = null): array
    {
        $type = (string) ($input['type'] ?? 'text');
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account->channel ?? Channel::WhatsApp;
        if ($type === 'template' && $channel !== Channel::WhatsApp) {
            throw new InvalidArgumentException($channel->hasNoWindow()
                ? ($channel === Channel::Web ? __('Las plantillas solo existen en WhatsApp: en el chat de la web respondes con texto libre.') : __('Las plantillas solo existen en WhatsApp: en un correo respondes con texto libre.'))
                : __('Las plantillas solo existen en WhatsApp: en :channel solo puedes responder mientras la ventana esté abierta.', ['channel' => $channel === Channel::Instagram ? 'Instagram' : 'Messenger']));
        }
        $clientId = (string) ($input['client_id'] ?? Str::uuid());
        $key = 'inbox:'.$conversation->id.':'.$clientId;
        $human = ! in_array($actor, ['ai', 'system', self::API], true);
        // Lo que esa persona mandó antes y todavía se podía deshacer va primero (0.88.0). Un programado sale solo: espera en la fila.
        if ($human && $clickedAt === null && ! str_starts_with($clientId, ScheduledMessages::KEY_PREFIX)) {
            HeldSends::flush($conversation, $actor);
        }
        if ($type === 'products') {
            return $this->products($conversation, $account, $channel, $input, $actor, $key);
        }
        $existing = Message::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            if ($clickedAt !== null && $existing->conversation_id === null) {
                $this->finish($conversation, $existing, $input, $actor, $clickedAt);
            }
            // Si aquel envío se cortó a la mitad, faltan las partes que no cupieron en el primero (0.84.0).
            $file = $type === 'media' ? (string) (((array) $existing->payload)['media']['type'] ?? 'document') : null;
            $text = in_array($type, ['text', 'media'], true) ? $this->written($account, $input, $file, $human) : '';
            [$first, $more] = $this->parts->split($account, $text, $file);
            [$stopped, $sent] = $this->parts->handle($conversation, $existing->id, $more, $actor, $human, $clickedAt) ?? [null, 0];

            return ['status' => $stopped->status ?? DispatchResult::DUPLICATE, 'message_id' => $existing->publicId(), 'until' => $stopped?->until?->toIso8601String(), 'reason' => $stopped?->reason, 'text' => null]
                + ($stopped !== null ? ['rest' => LongText::after($text, [$first, ...array_slice($more, 0, $sent)])] : []);
        }
        // Un cupón o un pedido con su enlace quedan creados en la tienda aunque el mensaje no salga: primero se mira si puede
        // salir (0.78.0).
        if (in_array($type, ['coupon', 'payment_link'], true) && ($blocked = $this->blocked($conversation, $account, $channel, $actor)) !== null) {
            return $blocked;
        }

        // Un correo (0.96.0) lleva todo junto: el texto, sus archivos y su copia.
        $draft = self::draft($conversation, $account, $input);
        $upload = $type === 'media' && $draft === null ? $this->upload($conversation, $account, (string) ($input['upload_id'] ?? '')) : null;
        [$kind, $templateId, $context, $text] = match ($type) {
            'text', 'media' => [MessageKind::Service, null, [], $this->written($account, $input, $upload['kind'] ?? null, $human)],
            'template' => $this->template($input),
            'product' => [MessageKind::Service, null, [], $this->productText($conversation, (string) ($input['product_id'] ?? ''), $input['note'] ?? null)],
            'cart_link' => [MessageKind::Service, null, [], $this->cartText($conversation, $this->withOptions($conversation, (array) ($input['items'] ?? [])), $input['coupon'] ?? null)],
            'payment_link' => [MessageKind::Service, null, [], $this->once($conversation, $key, fn (): string => $this->paymentText($conversation, $this->withOptions($conversation, (array) ($input['items'] ?? [])), is_array($input['shipping'] ?? null) ? $input['shipping'] : null))],
            'pending_payment' => [MessageKind::Service, null, [], $this->pendingPaymentText($conversation, (string) ($input['order_id'] ?? ''))],
            // Un enlace de Mercado Pago o Wompi (0.51.0): solo desde `PaymentLinkController` (la bandeja no acepta este tipo).
            'charge' => [MessageKind::Service, null, [], $this->chargeText($conversation, (string) ($input['payment_link_id'] ?? ''))],
            'coupon' => [MessageKind::Service, null, [], $this->once($conversation, $key, fn (): string => $this->couponText($conversation, $input))],
            // La ubicación del local (0.32.0, C6): el texto con el enlace de mapas es lo que lee la IA y lo que sale por
            // un proveedor que no manda ubicaciones; el despachador la manda como ubicación si el proveedor puede.
            'location' => [MessageKind::Service, null, [], QuickReplyContent::locationText(self::place($input))],
            // «¿Te podemos llamar?» (0.36.0): solo desde `RequestCallPermission` (el envío de la bandeja no acepta este tipo).
            'call_permission' => [MessageKind::Service, null, [], trim((string) ($input['text'] ?? ''))],
            // Un formulario de WhatsApp (0.52.0): solo desde `SendChatForm`, que ya armó el mensaje (la bandeja no acepta este tipo).
            'form' => [MessageKind::Service, null, [], trim((string) ($input['text'] ?? ''))],
            // Una cotización (0.92.0): solo desde `QuoteMessenger`, que ya vio por dónde sale (la bandeja no acepta este tipo).
            'quote' => $this->quoteText($conversation, $input),
            default => throw new InvalidArgumentException(__('Tipo de envío desconocido.')),
        };
        if ($templateId === null && ($text === null || $text === '') && $upload === null && ($draft->files ?? []) === []) {
            throw new InvalidArgumentException(__('Escribe el mensaje.'));
        }
        [$first, $more] = ['', []];
        if ($templateId === null) {
            [$first, $more] = in_array($type, ['call_permission', 'form', 'quote'], true) ? [(string) $text, []] : $this->parts->split($account, (string) $text, $upload['kind'] ?? null);
            $context = ['text' => $first];
            if ($type === 'location') {
                $context['location'] = self::place($input);
            }
            if ($type === 'call_permission') {
                $context['interactive'] = WhatsAppInteractive::callPermission((string) $text);
            }
            if ($type === 'form') {
                $context['interactive'] = WhatsAppInteractive::valid($input['interactive'] ?? null) && ($input['interactive']['type'] ?? null) === WhatsAppInteractive::FLOW
                    ? (array) $input['interactive'] : throw new InvalidArgumentException(__('El formulario no está listo.'));
            }
            if ($type === 'quote') {
                $context['interactive'] = $this->quoteButton;
            }
            if ($upload !== null) {
                $context['media'] = ['type' => $upload['kind'], 'url' => InboxMedia::publicUrl($upload['path'], $upload['name']), 'filename' => $upload['name']]
                    + ($upload['voice'] ? ['voice' => true] : []);
            }
            $quote = $this->quoteOf($conversation, $input['reply_to'] ?? null);
            if ($quote !== null) {
                $context['reply_to'] = $quote;
            }
            if ($account?->isMailbox() === true) {
                // Firma la persona que lo escribió; lo de la IA y lo que sale solo, el negocio.
                $context['letter'] = ($draft?->letter() ?? []) + ['signed_by' => $human ? $actor : null];
            }
        }

        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $conversation->workspace_id,
            contactId: $conversation->contact_id,
            channel: $channel,
            kind: $kind,
            sourceType: 'inbox',
            sourceId: $conversation->id,
            templateId: $templateId,
            context: $context,
            idempotencyKey: $key,
            channelAccountId: $conversation->channel_account_id,
            // Una persona del equipo (no la IA, el sistema ni la API): habilita HUMAN_AGENT en Messenger e Instagram hasta 7 días.
            humanAgent: $human,
            writtenAt: $clickedAt,
        ));

        [$stopped, $sent] = [null, 0];
        if ($result->sent() && $result->messageId !== null) {
            if ($upload !== null) {
                self::attach($conversation, $result->messageId, $upload, (string) ($context['text'] ?? ''));
            }
            $draft?->attach($conversation, $result->messageId);
            // Un enlace para comprar o pagar (0.16.0): la burbuja dice si se abrió o se pagó (`SellStatus`).
            $sell = match ($type) {
                'cart_link' => ['kind' => 'cart'],
                'payment_link' => ['kind' => 'payment'],
                'pending_payment' => ['kind' => 'pending_payment', 'order' => $this->pendingOrderId],
                'charge' => ['kind' => 'charge', 'link' => $this->chargeLinkId],
                'quote' => ['kind' => 'quote', 'quote' => $this->quoteId],
                default => null,
            };
            if ($sell !== null) {
                self::markSell($result->messageId, $sell);
            }
            $this->record($conversation, $result->messageId, $type, $actor, ! empty($input['keep_ai']), $upload['library'] ?? $draft->files[0]['library'] ?? null, $clickedAt, empty($input['many']));
            [$stopped, $sent] = $this->parts->handle($conversation, $result->messageId, $more, $actor, $human, $clickedAt) ?? [null, 0];
        }

        return [
            'status' => ($stopped ?? $result)->status,
            'message_id' => $result->messageId !== null ? PrefixedId::encode(Message::ID_PREFIX, $result->messageId) : null,
            'until' => ($stopped ?? $result)->until?->toIso8601String(),
            'reason' => ($stopped ?? $result)->reason,
            'text' => $text,
        ] + ($stopped !== null ? ['rest' => LongText::after((string) $text, [$first, ...array_slice($more, 0, $sent)])] : []);
    }

    /**
     * Revisa lo que se escribió en el editor sin mandarlo (0.88.0, `HeldSends`): una excepción con el motivo si el texto, el archivo o la
     * cita no sirven, lo que respondería el envío si ahora no puede salir, o null si puede.
     *
     * @param  list<array<string, mixed>>  $items  cada uno como en `handle`: text, media o location
     * @return array{status: string, message_id: null, until: string|null, reason: string|null, text: null}|null
     */
    public function check(Conversation $conversation, array $items, string $actor): ?array
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        foreach ($items as $item) {
            $draft = self::draft($conversation, $account, $item);
            $upload = ($item['type'] ?? null) === 'media' && $draft === null ? $this->upload($conversation, $account, (string) ($item['upload_id'] ?? '')) : null;
            $text = ($item['type'] ?? null) === 'location' ? QuickReplyContent::locationText(self::place($item)) : $this->written($account, $item, $upload['kind'] ?? null, true);
            if ($text === '' && $upload === null && ($draft->files ?? []) === []) {
                throw new InvalidArgumentException(__('Escribe el mensaje.'));
            }
            $this->quoteOf($conversation, $item['reply_to'] ?? null);
        }

        return $this->blocked($conversation, $account, $account->channel ?? Channel::WhatsApp, $actor);
    }

    /**
     * Lo que lleva un correo además del texto, si el chat es de correo y lo que se manda lo escribió alguien.
     *
     * @param  array<string, mixed>  $input
     */
    private static function draft(Conversation $conversation, ?ChannelAccount $account, array $input): ?MailDraft
    {
        return $account?->isMailbox() === true && in_array($input['type'] ?? 'text', ['text', 'media'], true) ? MailDraft::of($conversation, $input, trim((string) ($input['text'] ?? ''))) : null;
    }

    /**
     * Lo escrito, si una persona no se pasa de lo que sale en un envío.
     *
     * @param  array<string, mixed>  $input
     */
    private function written(?ChannelAccount $account, array $input, ?string $file, bool $human): string
    {
        $text = trim((string) ($input['text'] ?? ''));
        $long = $human ? $this->parts->tooLong($account, $text, $file) : null;

        return $long === null ? $text : throw new InvalidArgumentException($long);
    }

    /**
     * Lo que respondería el envío si hoy no puede salir (la ventana cerrada, el número en pausa, la persona pidió no recibir
     * más), o null si puede. Las mismas reglas del despachador, sin reservar nada.
     *
     * @return array{status: string, message_id: null, until: string|null, reason: string|null, text: null}|null
     */
    private function blocked(Conversation $conversation, ?ChannelAccount $account, Channel $channel, string $actor): ?array
    {
        $decision = $this->policy->check(new PolicyRequest(
            workspace: Workspace::query()->findOrFail($conversation->workspace_id), contact: Contact::query()->find($conversation->contact_id), channel: $channel,
            kind: MessageKind::Service, sourceType: 'inbox', account: $account, humanAgent: ! in_array($actor, ['ai', 'system', self::API], true),
        ));
        if ($decision->allowed()) {
            return null;
        }

        return ['status' => $decision->deferred() ? DispatchResult::DEFERRED : DispatchResult::DENIED, 'message_id' => null,
            'until' => $decision->until?->toIso8601String(), 'reason' => $decision->reason, 'text' => null];
    }

    /**
     * Crea el cupón o el pedido **una vez** por envío (0.78.0): si el mensaje no salió, reintentar con la misma clave usa el
     * que ya existe en la tienda en vez de crear otro.
     *
     * @param  Closure(): string  $create
     */
    private function once(Conversation $conversation, string $key, Closure $create): string
    {
        $made = RedisKey::for($conversation->workspace_id, 'inbox:made:'.sha1($key));
        $text = Cache::get($made);
        if (! is_string($text)) {
            $text = $create();
            Cache::put($made, $text, now()->addDay());
        }

        return $text;
    }

    /**
     * Productos con foto (0.27.0, C3): un mensaje por producto si el canal manda imágenes, o uno con todos si no. Cada uno
     * con su clave (`…:{n}`): un reintento con el mismo `client_id` no repite los que ya salieron y manda los que falten.
     * Si uno no sale (aplazado o negado), los siguientes tampoco y se responde con ese motivo.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: string, message_id: string|null, until: string|null, reason: string|null, text: string|null, sent: int}
     */
    private function products(Conversation $conversation, ?ChannelAccount $account, Channel $channel, array $input, string $actor, string $key): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => trim((string) $id), (array) ($input['product_ids'] ?? [])), fn ($id) => $id !== '')));
        $caps = $account !== null ? $this->drivers->capabilitiesOf($account) : null;
        // Carrusel (0.52.0): en WhatsApp oficial, hasta 10 productos en un solo mensaje.
        $carousel = $channel === Channel::WhatsApp && $caps !== null && $caps->carousel;
        $max = $carousel ? ProductPhotos::CAROUSEL_MAX : ProductPhotos::MAX;
        if ($ids === [] || count($ids) > $max) {
            throw new InvalidArgumentException(__('Elige de 1 a :max productos.', ['max' => $max]));
        }
        $products = $this->lookupMany($conversation, $ids);
        $currency = (string) ($this->siteFor($conversation)->currency ?: 'COP');
        // En un correo, los productos van en el mismo texto: uno por producto serían tres correos (0.96.0).
        $images = $caps !== null && $caps->sends('image') && $account?->isMailbox() !== true;
        $note = is_string($input['note'] ?? null) ? $input['note'] : null;
        // Sin carrusel posible (productos sin foto), más de 3 van en un solo texto para no mandar una ráfaga de fotos.
        $messages = ($carousel && count($products) > 1 ? ProductPhotos::carousel($products, $currency, $note) : null)
            ?? ProductPhotos::messages($images && count($products) <= ProductPhotos::MAX, $products, $currency, $note, $max);
        $quote = $this->quoteOf($conversation, $input['reply_to'] ?? null);
        $first = null;
        $sent = 0;
        $recorded = false;
        foreach ($messages as $n => $context) {
            if ($n === 0 && $quote !== null) {
                $context['reply_to'] = $quote;
            }
            $context['letter'] = ['signed_by' => PrefixedId::isUlid($actor) ? $actor : null]; // si es un correo
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $conversation->workspace_id,
                contactId: $conversation->contact_id,
                channel: $channel,
                kind: MessageKind::Service,
                sourceType: 'inbox',
                sourceId: $conversation->id,
                context: $context,
                idempotencyKey: $key.':'.($n + 1),
                channelAccountId: $conversation->channel_account_id,
                humanAgent: ! in_array($actor, ['ai', 'system', self::API], true),
            ));
            $first ??= ['result' => $result, 'text' => $context['text']];
            if (! $result->sent()) {
                break;
            }
            $sent++;
            if ($result->status !== DispatchResult::QUEUED || $result->messageId === null) {
                continue;
            }
            if (! $recorded) {
                $recorded = true;
                $this->record($conversation, $result->messageId, 'products', $actor, ! empty($input['keep_ai']));
            } else {
                // Las fotos siguientes: en el chat y en la historia, sin repetir la pausa de la IA ni los avisos.
                Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
                ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', $actor, ['message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'products']);
                Undelivered::check($result->messageId);
            }
        }
        if ($first === null) {
            throw new InvalidArgumentException(__('Ese producto ya no está publicado en la tienda.'));
        }
        $result = $first['result'];

        return [
            'status' => $result->status,
            'message_id' => $result->messageId !== null ? PrefixedId::encode(Message::ID_PREFIX, $result->messageId) : null,
            'until' => $result->until?->toIso8601String(),
            'reason' => $result->reason,
            'text' => $first['text'],
            'sent' => $sent,
        ];
    }

    /**
     * Marca un mensaje como enlace para comprar o pagar (`payload.sell`, 0.16.0).
     *
     * @param  array<string, string|null>  $sell
     */
    public static function markSell(string $messageId, array $sell): void
    {
        $message = Message::query()->find($messageId);
        if ($message !== null) {
            $message->forceFill(['payload' => [...(array) $message->payload, 'sell' => array_filter($sell, fn ($v) => $v !== null)]])->save();
        }
    }

    /**
     * El archivo queda con su mensaje.
     *
     * @param  array{id: string, name: string, kind: string, mime: string, size: int, voice: bool, path: string}  $upload
     */
    private static function attach(Conversation $conversation, string $messageId, array $upload, string $caption): void
    {
        MessageAttachment::query()->create([
            'workspace_id' => $conversation->workspace_id, 'message_id' => $messageId, 'kind' => $upload['kind'],
            'mime' => $upload['mime'], 'size' => $upload['size'], 'disk_path' => $upload['path'],
            'caption' => $caption !== '' ? $caption : null, 'created_at' => now(),
        ]);
        InboxMedia::forget($conversation->workspace_id, $conversation->id, $upload['id']);
    }

    /**
     * El proceso que mandaba algo que se podía deshacer se cayó antes de anotarlo en el chat (0.88.0): ya va en camino, así que se
     * termina de anotar sin mandarlo otra vez.
     *
     * @param  array<string, mixed>  $input
     */
    private function finish(Conversation $conversation, Message $message, array $input, string $actor, CarbonImmutable $clickedAt): void
    {
        $type = (string) ($input['type'] ?? 'text');
        $upload = $type === 'media' ? InboxMedia::pending($conversation->workspace_id, $conversation->id, (string) ($input['upload_id'] ?? '')) : null;
        if ($upload !== null && ! MessageAttachment::query()->where('message_id', $message->id)->exists()) {
            $draft = rescue(fn (): ?MailDraft => self::draft($conversation, ChannelAccount::query()->find($conversation->channel_account_id), $input), null, false);
            $draft !== null ? $draft->attach($conversation, $message->id) : self::attach($conversation, $message->id, $upload, (string) (((array) $message->payload)['text'] ?? ''));
        }
        $this->record($conversation, $message->id, $type, $actor, ! empty($input['keep_ai']), $upload['library'] ?? null, $clickedAt);
    }

    /**
     * El chat después de escribir: ya no espera y no tiene nada sin leer. Con `$clickedAt` queda con esa hora, y lo que el cliente alcanzó
     * a escribir después del clic sigue sin leer y esperando desde entonces.
     *
     * @return array{reopened: bool, first: array{seconds: int, own_seconds?: int}|null, waited: array{waiting?: string}, again: bool} `again`: espera otra vez, desde después del clic
     */
    private static function answered(Conversation $conversation, string $messageId, string $actor, bool $human, ?CarbonImmutable $clickedAt): array
    {
        $now = $clickedAt ?? now();
        // Escribir en un chat cerrado empieza un ciclo nuevo; la primera respuesta se cuenta desde que el chat empezó a esperar
        // a una persona (0.76.0, `ResponseClock`).
        $reopened = ResponseClock::reopen($conversation, $now);
        // Desde cuándo espera (0.88.0): a una persona, también desde que la IA le pasó el chat, aunque ella siga contestando
        // (`WaitingChats::clock`). A esa hora vuelve si el mensaje no le llega.
        $asked = $conversation->awaiting_since;
        $since = $human ? WaitingChats::clock($conversation) : $asked;
        $later = $clickedAt !== null && $since !== null && $since->greaterThan($clickedAt); // al hacer clic nadie esperaba
        $first = $later ? null : ResponseClock::person($conversation, $actor, $now);
        $state = ['last_outbound_at' => $now, 'last_message_at' => $now, 'answered_at' => $now, 'unread_count' => 0, 'awaiting_since' => null];
        if ($clickedAt !== null) {
            $new = Message::query()->where('conversation_id', $conversation->id)->asked()->where('id', '>', $messageId)->orderBy('id')->pluck('created_at');
            $state = [
                'last_outbound_at' => $clickedAt->max($conversation->last_outbound_at ?? $clickedAt),
                'last_message_at' => $clickedAt->max($conversation->last_message_at ?? $clickedAt),
                'answered_at' => $clickedAt->max($conversation->answered_at ?? $clickedAt),
                'unread_count' => min((int) $conversation->unread_count, $new->count()),
                'awaiting_since' => $asked === null || $new->isEmpty() ? null : ($later ? $asked : $new->first()),
            ];
        }
        $conversation->forceFill($state + ($first !== null ? ['first_response_seconds' => $first['seconds']] : []))->save();

        return ['reopened' => $reopened, 'first' => $first, 'waited' => $later ? [] : Undelivered::waited($since), 'again' => ! $later && $state['awaiting_since'] !== null];
    }

    /**
     * @param  bool  $keepAi  «Responder yo» (0.16.0): la persona responde sin apagar la IA en el chat
     * @param  array{source: string, version: string, name: string}|null  $file  el de la biblioteca que eligió con «@» (0.87.0): el agente no lo repite
     * @param  CarbonImmutable|null  $clickedAt  la hora del clic, si esperó por si lo deshacían (0.88.0)
     * @param  bool  $answers  responde lo que preguntó el cliente. El mismo mensaje a varios chats (0.88.0, `many`) no: de ahí no se aprende
     */
    private function record(Conversation $conversation, string $messageId, string $type, string $actor, bool $keepAi = false, ?array $file = null, ?CarbonImmutable $clickedAt = null, bool $answers = true): void
    {
        if ($clickedAt === null) {
            $this->note($conversation, $messageId, $type, $actor, $keepAi, $file, null, $answers);

            return;
        }
        // Todo o nada, para poder terminarlo si el proceso se cae (`finish`), y con el chat como está ahora: el cliente pudo escribir en
        // estos segundos.
        DB::transaction(function () use ($conversation, $messageId, $type, $actor, $keepAi, $file, $clickedAt, $answers): void {
            $conversation->setRawAttributes(Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            $this->note($conversation, $messageId, $type, $actor, $keepAi, $file, $clickedAt, $answers);
        }, 3);
    }

    /** @param  array{source: string, version: string, name: string}|null  $file */
    private function note(Conversation $conversation, string $messageId, string $type, string $actor, bool $keepAi, ?array $file, ?CarbonImmutable $clickedAt, bool $answers): void
    {
        Message::query()->whereKey($messageId)->update(['conversation_id' => $conversation->id]);
        $human = ! in_array($actor, ['ai', 'system'], true);
        ['reopened' => $reopened, 'first' => $first, 'waited' => $waited, 'again' => $again] = self::answered($conversation, $messageId, $actor, $human, $clickedAt);
        if ($reopened) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'opened', 'system');
        }
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', $actor, ['message' => PrefixedId::encode(Message::ID_PREFIX, $messageId), 'type' => $type] + $waited
            + ($file !== null ? ['file' => $file] : []));
        if ($first !== null) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'first_response', $actor, $first);
        }
        // Una persona del equipo escribió: si la IA respondía sola, se pausa en este chat (0.8.0). Si la IA había dejado una
        // sugerencia o pasado el chat porque no sabía, aprende de lo que respondió la persona (0.12.0).
        if ($human) {
            // Si la IA ya había dejado el chat, no hay nada que siga: es una respuesta del equipo como cualquiera (0.88.0).
            $keepAi = $keepAi && ! ($conversation->ai_hold === 'handoff' && $conversation->ai_mode !== 'auto');
            // «Que siga la IA» no deja correr una acción (0.79.0): la persona ya escribió, y a su mensaje responde quien siga.
            $keepAi ? $this->update->endTaskByTeam($conversation, $actor, at: $clickedAt) : $this->update->pauseForTeam($conversation, $actor, at: $clickedAt);
            if ($keepAi) {
                TeamQuestions::personWrote($conversation, true); // ya le contestó lo que la IA le preguntó al equipo (0.87.0)
                $this->update->answeredWithAi($conversation);
            }
            if ($answers) {
                AgentLessons::queueFromTeamReply($conversation);
            }
        }
        if ($again) {
            // Espera desde un mensaje que llegó mientras el chat todavía contaba la espera de antes: su tiempo máximo empieza ahí. Va después
            // de pausar la IA: hasta entonces, el reloj todavía dice la hora del traspaso.
            WatchResponseTime::schedule(Workspace::query()->findOrFail($conversation->workspace_id), $conversation, AgentSettings::current($conversation->workspace_id));
        }
        Undelivered::check($messageId); // pudo fallar antes de llegar aquí (0.84.0)
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
    }

    /**
     * La ubicación del local de una respuesta rápida (0.32.0, C6).
     *
     * @param  array<string, mixed>  $input
     * @return array{lat: float, lng: float, name?: string, address?: string}
     */
    private static function place(array $input): array
    {
        return QuickReplyContent::location($input['location'] ?? null) ?? throw new InvalidArgumentException(__('La ubicación no es válida.'));
    }

    /**
     * El archivo subido para este chat, si el canal manda ese tipo y la plataforma lo puede servir por HTTPS (el
     * proveedor lo baja de ahí).
     *
     * @return array{id: string, name: string, kind: string, mime: string, size: int, voice: bool, path: string}
     */
    private function upload(Conversation $conversation, ?ChannelAccount $account, string $uploadId): array
    {
        $upload = InboxMedia::pending($conversation->workspace_id, $conversation->id, $uploadId)
            ?? throw new InvalidArgumentException(__('El archivo ya no está: vuelve a adjuntarlo.'));
        if ($account === null || ! $this->drivers->capabilitiesOf($account)->sends($upload['kind'])) {
            throw new InvalidArgumentException(__('Este canal no permite enviar ese tipo de archivo.'));
        }
        if (! str_starts_with(InboxMedia::publicUrl($upload['path'], $upload['name']), 'https://')) {
            throw new InvalidArgumentException(__('Para enviar archivos la plataforma debe abrirse con HTTPS.'));
        }

        return $upload;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: MessageKind, 1: string, 2: array<string, mixed>, 3: null}
     */
    private function template(array $input): array
    {
        $id = PrefixedId::decode(Template::ID_PREFIX, (string) ($input['template_id'] ?? ''));
        $template = $id !== null ? Template::query()->where('channel', 'whatsapp')->find($id) : null;
        if ($template === null) {
            throw new InvalidArgumentException(__('Elige una plantilla de WhatsApp.'));
        }
        $vars = [];
        foreach ((array) ($input['variables'] ?? []) as $k => $v) {
            $vars[mb_substr((string) $k, 0, 32)] = mb_substr(str_replace(["\r", "\n"], ' ', (string) $v), 0, 500);
        }
        $kind = match ($template->category) {
            'marketing' => MessageKind::Marketing,
            'authentication' => MessageKind::Authentication,
            default => MessageKind::Utility,
        };

        // «Escribirles uno por uno» (0.27.0, K4): la plantilla de reactivación lee `reactivacion.*` y la de seguimientos
        // `seguimiento.*`; las mismas variables van también allí si quien llama lo pide.
        $context = ['bandeja' => $vars];
        foreach (array_intersect(['reactivacion', 'seguimiento'], (array) ($input['also'] ?? [])) as $root) {
            $context[$root] = $vars;
        }

        return [$kind, $template->id, $context, null];
    }

    /**
     * «Responder a este mensaje» (0.27.0): el mensaje citado debe ser de este chat. Se guarda su ID público y el del
     * proveedor; el despachador lo pone en `payload.reply_to`/`context_id` y el driver que sabe citar lo manda.
     *
     * @return array{id: string, provider_id: ?string}|null
     */
    private function quoteOf(Conversation $conversation, mixed $replyTo): ?array
    {
        if (! is_string($replyTo) || $replyTo === '') {
            return null;
        }
        $id = PrefixedId::decode(Message::ID_PREFIX, $replyTo);
        $quoted = $id === null ? null : Message::query()
            ->where('conversation_id', $conversation->id)
            ->whereKey($id)
            ->first(['id', 'provider_message_id']);
        if ($quoted === null) {
            throw new InvalidArgumentException(__('El mensaje que quieres citar ya no está en este chat.'));
        }
        $provider = is_string($quoted->provider_message_id) && $quoted->provider_message_id !== '' ? $quoted->provider_message_id : null;

        return ['id' => $quoted->publicId(), 'provider_id' => $provider];
    }

    private function productText(Conversation $conversation, string $productId, mixed $note): string
    {
        $product = $this->lookup($conversation, $productId);
        $currency = (string) ($product['currency'] ?? '') ?: (string) ($this->siteFor($conversation)->currency ?: 'COP');
        $lines = [(string) ($product['name'] ?? '')];
        $price = (string) ($product['sale_price'] ?? '') !== '' ? (string) $product['sale_price'] : (string) ($product['price'] ?? '');
        if ($price !== '') {
            $lines[] = PlusTax::add(self::money($price, $currency), (bool) ($product['plus_tax'] ?? false));
        }
        // Si el archivo de la tienda no dice si hay, el mensaje tampoco (0.95.0): ahí llega en null; la tienda en vivo siempre lo dice.
        $lines[] = match (array_key_exists('stock_status', $product) ? $product['stock_status'] : 'instock') {
            null => '', 'outofstock' => __('Agotado por ahora'), default => __('Disponible')
        };
        if (is_string($note) && trim($note) !== '') {
            array_unshift($lines, trim($note));
        }
        if (is_string($product['url'] ?? null)) {
            $lines[] = (string) $product['url'];
        }

        return implode("\n", array_filter($lines, fn ($l) => $l !== ''));
    }

    /**
     * Varios productos con precio y stock en vivo en una sola consulta a la tienda (0.27.0), en el orden pedido. Los que
     * ya no están publicados se saltan; si no queda ninguno, el error de siempre.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function lookupMany(Conversation $conversation, array $ids): array
    {
        $byId = [];
        foreach ($this->inStore($conversation, $ids) as $p) {
            if (isset($p['id'])) {
                $byId[(string) $p['id']] = $p;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
            }
        }
        if ($out === []) {
            throw new InvalidArgumentException(__('Ese producto ya no está publicado en la tienda.'));
        }

        return $out;
    }

    /** @return array<string, mixed> el producto, con precio y stock en vivo */
    public function lookup(Conversation $conversation, string $productId): array
    {
        return $this->inStore($conversation, [$productId])[0] ?? throw new InvalidArgumentException(__('Ese producto ya no está publicado en la tienda.'));
    }

    /**
     * Lo que la tienda dice hoy de esos productos; sin plugin, lo de su archivo (0.95.0): sin precio ni si hay cuando es de hace días.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function inStore(Conversation $conversation, array $ids): array
    {
        $site = $this->siteFor($conversation);
        // El de WooCommerce es un número; el de un archivo, el código que le puso la tienda.
        $valid = FeedLookup::feed($site) !== null ? '/^.{1,64}$/su' : '/^\d{1,20}$/';
        foreach ($ids as $id) {
            if (preg_match($valid, $id) !== 1) {
                throw new InvalidArgumentException(__('Elige un producto.'));
            }
        }
        try {
            return ProductTax::onto($site->workspace_id, $site->id, FeedPrices::toSend($this->site->handle($site, 'product.lookup', ['ids' => $ids, 'limit' => count($ids)], timeout: 8)));
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(__('La tienda no respondió: :msg', ['msg' => $e->getMessage()]), 0, $e);
        }
    }

    /**
     * Las opciones (variaciones) de un producto variable, con precio y stock en vivo (0.24.2): las elige el equipo al
     * armar el carrito en el chat.
     *
     * @return list<array{id: string, label: string, price: string|null, in_stock: bool}>
     */
    public function options(Conversation $conversation, string $productId): array
    {
        $out = [];
        foreach ((array) ($this->lookup($conversation, $productId)['variations'] ?? []) as $v) {
            $v = (array) $v;
            $out[] = ['id' => (string) ($v['id'] ?? ''), 'label' => self::optionLabel($v), 'price' => is_numeric($v['price'] ?? null) ? (string) $v['price'] : null,
                'in_stock' => ($v['stock_status'] ?? 'instock') !== 'outofstock'];
        }

        return array_values(array_filter($out, fn (array $o) => $o['id'] !== ''));
    }

    /**
     * Un producto variable sin su opción no entra al carrito de la tienda (el enlace llevaba al inicio, 0.24.2): si solo
     * una opción tiene stock, va esa; si hay varias, se pide elegirla. Solo pregunta a la tienda por los productos que el
     * catálogo sincronizado tiene como variables; si la tienda no responde, el ítem sigue igual (el plugin 0.1.7 usa la
     * opción por defecto o lleva a la página del producto).
     *
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    private function withOptions(Conversation $conversation, array $items): array
    {
        $missing = [];
        foreach ($items as $item) {
            if (is_array($item) && is_scalar($item['product_id'] ?? null) && (string) ($item['variation_id'] ?? '') === '') {
                $missing[] = (string) $item['product_id'];
            }
        }
        $variable = $missing === [] ? [] : DB::table('products')->where('workspace_id', $conversation->workspace_id)->where('type', 'variable')
            ->whereIn('external_id', array_unique($missing))->pluck('external_id')->map(fn ($id) => (string) $id)->all();
        if ($variable === []) {
            return $items;
        }
        try {
            $data = $this->site->handle($this->siteFor($conversation), 'product.lookup', ['ids' => array_values(array_unique($variable)), 'limit' => 20], timeout: 8);
        } catch (RuntimeException) {
            return $items;
        }
        $live = [];
        foreach ((array) ($data['products'] ?? []) as $p) {
            $live[(string) (((array) $p)['id'] ?? '')] = (array) $p;
        }
        foreach ($items as $i => $item) {
            $id = is_array($item) && is_scalar($item['product_id'] ?? null) ? (string) $item['product_id'] : '';
            if (! in_array($id, $variable, true) || (string) ($item['variation_id'] ?? '') !== '' || ! isset($live[$id])) {
                continue;
            }
            $available = array_values(array_filter((array) ($live[$id]['variations'] ?? []), fn ($v) => (((array) $v)['stock_status'] ?? 'instock') !== 'outofstock'));
            if (count($available) === 1) {
                $items[$i]['variation_id'] = (string) ((array) $available[0])['id'];
            } elseif (count($available) > 1) {
                throw new InvalidArgumentException(__('«:name» tiene opciones (:options): elige cuál quiere el cliente.', [
                    'name' => (string) ($live[$id]['name'] ?? $id),
                    'options' => implode(', ', array_slice(array_map(fn ($v) => self::optionLabel((array) $v), $available), 0, 4)),
                ]));
            }
        }

        return $items;
    }

    /**
     * «Licencia: 1 sitio · Color: Azul» de una variación de `product.lookup`.
     *
     * @param  array<mixed>  $variation
     */
    private static function optionLabel(array $variation): string
    {
        $parts = [];
        foreach ((array) ($variation['attributes'] ?? []) as $name => $value) {
            $parts[] = (string) $value === '' ? (string) $name : $name.': '.$value;
        }

        return $parts === [] ? '#'.(is_scalar($variation['id'] ?? null) ? (string) $variation['id'] : '') : implode(' · ', $parts);
    }

    /** @param array<mixed> $items */
    private function cartText(Conversation $conversation, array $items, mixed $coupon): string
    {
        $site = $this->siteFor($conversation);
        $url = CartRestoreLink::forItems($site, self::items($items), is_string($coupon) && $coupon !== '' ? mb_substr($coupon, 0, 40) : null, 3);
        if ($url === null) {
            throw new InvalidArgumentException(__('No se pudo armar el carrito: revisa los productos.'));
        }

        return __('Te dejé el carrito listo, solo falta pagar:')."\n".$url;
    }

    /** El pedido pendiente cuyo enlace de pago se mandó (para seguir si se pagó). */
    private ?string $pendingOrderId = null;

    /**
     * El enlace «pagar este pedido» de WooCommerce de un pedido del cliente pendiente de pago (0.16.0; llega con
     * `order.payment_pending`).
     */
    private function pendingPaymentText(Conversation $conversation, string $orderId): string
    {
        $id = PrefixedId::decode(Order::ID_PREFIX, $orderId);
        $contact = Contact::query()->find($conversation->contact_id);
        $order = $id !== null && $contact !== null ? Order::query()->whereKey($id)->whereIn('contact_id', ExportContactData::contactIds($contact))->first() : null;
        if ($order === null || $order->is_paid || $order->pay_url === null) {
            throw new InvalidArgumentException(__('Ese pedido ya no tiene un enlace de pago pendiente.'));
        }
        $this->pendingOrderId = $order->id;

        return __('Aquí puedes pagar tu pedido #:number (:total):', ['number' => (string) ($order->getAttribute('number') ?? $order->external_id), 'total' => self::money((string) $order->total, (string) $order->getAttribute('currency'))])
            ."\n".$order->pay_url;
    }

    /** El enlace de cobro que se mandó (0.51.0), para que la burbuja diga si ya se pagó. */
    private ?string $chargeLinkId = null;

    /**
     * El enlace de pago o anticipo de Mercado Pago o Wompi (0.51.0) de la persona del chat, todavía pendiente: el concepto,
     * el monto y la dirección para pagar.
     */
    private function chargeText(Conversation $conversation, string $linkId): string
    {
        $contact = Contact::query()->find($conversation->contact_id);
        $link = $contact !== null ? PaymentLink::findByPublicId($linkId) : null;
        if ($link === null || $contact === null || ! in_array($link->contact_id, ExportContactData::contactIds($contact), true) || ! $link->isPending() || $link->url === null) {
            throw new InvalidArgumentException(__('Ese enlace de cobro ya no está pendiente.'));
        }
        $this->chargeLinkId = $link->id;
        $amount = self::money((string) $link->amount, $link->currency);

        // El de una cita (0.82.0) ya dice «Anticipo · …» o «Saldo · …» en el concepto.
        return ($link->kind === 'deposit' && $link->booking_id === null
            ? __('Aquí puedes pagar el anticipo de :concept (:amount):', ['concept' => $link->concept, 'amount' => $amount])
            : __('Aquí puedes pagar :concept (:amount):', ['concept' => $link->concept, 'amount' => $amount]))
            ."\n".$link->url;
    }

    /** La cotización que se mandó (0.92.0), para que la burbuja diga si la abrió o la aceptó, y su botón. */
    private ?string $quoteId = null;

    /** @var array<string, mixed>|null */
    private ?array $quoteButton = null;

    /**
     * Una cotización ya mandada (`QuoteDesk::sent`) de la persona del chat: el texto con su enlace, que en WhatsApp oficial es un botón, o la plantilla
     * aprobada con sus datos.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: MessageKind, 1: string|null, 2: array<string, mixed>, 3: string|null}
     */
    private function quoteText(Conversation $conversation, array $input): array
    {
        $quote = SalesQuote::findByPublicId((string) ($input['quote_id'] ?? ''));
        if ($quote === null || $quote->sent_at === null || $quote->contact_id !== $conversation->contact_id) {
            throw new InvalidArgumentException(__('Esa cotización no es de esta persona.'));
        }
        $this->quoteId = $quote->id;
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        if (isset($input['template_id'])) {
            [, $template] = $this->template($input);

            return [MessageKind::Utility, $template, ['cotizacion' => WorkspaceLocale::run($workspace, fn (): array => QuoteVars::of($workspace, $quote))], null];
        }
        [$text, $url] = [trim((string) ($input['text'] ?? '')), QuoteLink::url($workspace, $quote)];
        $this->quoteButton = $text !== '' ? WhatsAppInteractive::link($text, (string) WorkspaceLocale::run($workspace, fn () => __('Ver la cotización')), $url) : null;

        return [MessageKind::Service, null, [], trim($text."\n".$url)];
    }

    /**
     * ¿Se puede cobrar con un enlace directo? (0.75.0) Solo si la tienda dice, en vivo, que **ningún** producto necesita envío
     * (servicios y virtuales). Sin ese dato (un plugin anterior a la 0.75.0, un producto que no aparece o la tienda no
     * responde) se trata como físico.
     *
     * @param  array<mixed>  $items
     */
    public function directPayment(Conversation $conversation, array $items): bool
    {
        $items = self::items($items);
        if ($items === []) {
            return false;
        }
        $ids = array_values(array_unique(array_column($items, 'product_id')));
        try {
            $data = $this->site->handle($this->siteFor($conversation), 'product.lookup', ['ids' => $ids, 'limit' => count($ids)], timeout: 8);
        } catch (RuntimeException) {
            return false;
        }
        $live = [];
        foreach ((array) ($data['products'] ?? []) as $p) {
            $live[(string) (((array) $p)['id'] ?? '')] = (array) $p;
        }
        foreach ($items as $item) {
            $product = $live[$item['product_id']] ?? [];
            $variations = array_map(fn ($v) => (array) $v, (array) ($product['variations'] ?? []));
            if ($item['variation_id'] !== null) {
                $variations = array_filter($variations, fn (array $v) => (string) ($v['id'] ?? '') === $item['variation_id']);
                if ($variations === []) {
                    return false;
                }
            }
            foreach ($variations !== [] ? $variations : [$product] as $sold) {
                if (($sold['needs_shipping'] ?? null) !== false) {
                    return false;
                }
            }
        }

        return true;
    }

    /** ¿La tienda del chat sabe calcular el envío de un enlace de pago? (0.80.0, plugin 0.1.28) */
    public function quotesShipping(Conversation $conversation): bool
    {
        $site = $this->siteFor($conversation);

        return DemoSite::is($site) || ($site->can(SiteCapabilities::ORDERS) && ! PluginRelease::behind($site, PluginRelease::SHIPPING_QUOTE));
    }

    /**
     * Las formas de envío de la tienda para unos productos y una dirección, cada una con su costo y el total que daría
     * (0.80.0, `shipping.quote`). Sin dirección empieza con la ciudad y el departamento que ya se saben de la persona; la
     * tienda dice qué falta y trae su lista de departamentos. No crea nada.
     *
     * @param  array<mixed>  $items
     * @param  array<string, mixed>|null  $address
     * @return array<string, mixed> la respuesta de la tienda con `address`, la dirección con la que se calculó
     */
    public function shippingQuote(Conversation $conversation, array $items, ?array $address): array
    {
        if (! $this->quotesShipping($conversation)) {
            throw new InvalidArgumentException(__('Actualiza el plugin en tu tienda a la :version para cobrar el envío en el enlace de pago.', ['version' => PluginRelease::SHIPPING_QUOTE]));
        }
        if ($address === null) {
            $contact = Contact::query()->find($conversation->contact_id);
            $address = ['city' => $contact?->city, 'state' => $contact?->getAttribute('region_code'), 'country' => $contact?->getAttribute('country')];
        }
        $address = self::shippingAddress($address);
        try {
            $data = $this->site->handle($this->siteFor($conversation), 'shipping.quote', [
                'items' => self::items($this->withOptions($conversation, $items)), 'address' => (object) $address,
            ], timeout: 20);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(self::shippingRefused($e) ?? __('La tienda no pudo calcular el envío: :msg', ['msg' => $e->getMessage()]), 0, $e);
        }

        return $data + ['address' => ['country' => (string) ($data['country'] ?? ''), 'state' => (string) ($data['state'] ?? '')] + $address];
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    private static function shippingAddress(array $address): array
    {
        $out = [];
        foreach (['country' => 2, 'state' => 100, 'city' => 100, 'postcode' => 20, 'address_1' => 200, 'address_2' => 200] as $field => $max) {
            $value = is_scalar($address[$field] ?? null) ? mb_substr(trim((string) $address[$field]), 0, $max) : '';
            if ($value !== '') {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /** Lo que dice la tienda del envío en palabras de quien atiende; null si es otro error. */
    private static function shippingRefused(RuntimeException $e): ?string
    {
        $text = match ($e instanceof SiteCommandRejected ? $e->errorCode : null) {
            'total_changed' => __('El total cambió en la tienda desde que viste las tarifas. Vuelve a verlas y confirma con el cliente.'),
            'shipping_unavailable' => __('Esa forma de envío ya no está disponible para la dirección. Vuelve a ver las tarifas.'),
            'multiple_packages' => __('Tu tienda reparte este pedido en varios envíos. Usa «Enviar carrito listo»: la persona los elige y paga en la tienda.'),
            default => null,
        };

        return is_string($text) ? $text : null;
    }

    /**
     * @param  array<mixed>  $items
     * @param  array<mixed>|null  $shipping  `address`, `rate_id` y `total` (el que se vio con esa tarifa), 0.80.0
     */
    private function paymentText(Conversation $conversation, array $items, ?array $shipping = null): string
    {
        if ($shipping !== null && ! $this->quotesShipping($conversation)) {
            throw new InvalidArgumentException(__('Actualiza el plugin en tu tienda a la :version para cobrar el envío en el enlace de pago.', ['version' => PluginRelease::SHIPPING_QUOTE]));
        }
        // Sin la dirección y la tarifa, el pedido que crea este enlace no cobra el envío (0.75.0): con algo que se envía, la
        // persona compra en la tienda con el carrito listo.
        if ($shipping === null && ! $this->directPayment($conversation, $items)) {
            throw new InvalidArgumentException(__('Este pedido lleva productos que se envían y el enlace de pago directo no cobra el envío ni pide la dirección. Usa «Enviar carrito listo»: la persona elige el envío y paga en la tienda.'));
        }
        try {
            // La tienda necesita el correo de facturación: WooCommerce pide verificarlo en la página de pago
            // de un pedido de invitado. Son datos del propio cliente hacia su propia tienda.
            $contact = Contact::query()->find($conversation->contact_id);
            $data = $this->site->handle($this->siteFor($conversation), 'order.create_payment_link', [
                'items' => self::items($items),
                'billing' => array_filter([
                    'email' => $contact?->email, 'phone' => $contact?->phone,
                    'first_name' => $contact?->first_name, 'last_name' => $contact?->last_name,
                ], fn ($v) => is_string($v) && $v !== ''),
            ] + ($shipping === null ? [] : ['shipping' => [
                'address' => (object) self::shippingAddress((array) ($shipping['address'] ?? [])),
                'rate_id' => (string) ($shipping['rate_id'] ?? ''), 'total' => (string) ($shipping['total'] ?? ''),
            ]]), timeout: $shipping === null ? 10 : 20);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(self::shippingRefused($e) ?? __('La tienda no pudo crear el enlace de pago: :msg', ['msg' => $e->getMessage()]), 0, $e);
        }
        $url = $data['url'] ?? $data['payment_url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new InvalidArgumentException(__('La tienda no devolvió el enlace de pago.'));
        }

        if ($shipping === null) {
            return __('Este es tu enlace de pago:')."\n".$url;
        }
        if (! is_numeric($data['total'] ?? null) || ! is_numeric($data['shipping_total'] ?? null) || ! is_numeric($data['items_total'] ?? null)) {
            throw new InvalidArgumentException(__('La tienda no confirmó el envío de ese pedido. Usa «Enviar carrito listo».'));
        }
        $currency = (string) ($data['currency'] ?? $this->siteFor($conversation)->currency ?? 'COP');
        $label = trim((string) ($data['shipping_label'] ?? ''));

        return implode("\n", [
            __('Este es tu enlace de pago:'),
            __('Productos: :amount', ['amount' => self::money((string) $data['items_total'], $currency)]),
            $label !== '' ? __('Envío (:label): :amount', ['label' => $label, 'amount' => self::money((string) $data['shipping_total'], $currency)])
                : __('Envío: :amount', ['amount' => self::money((string) $data['shipping_total'], $currency)]),
            __('Total: :amount', ['amount' => self::money((string) $data['total'], $currency)]),
            $url,
        ]);
    }

    /** @param array<string, mixed> $input */
    private function couponText(Conversation $conversation, array $input): string
    {
        $kind = in_array($input['kind'] ?? 'percent', ['percent', 'fixed_cart', 'free_shipping'], true) ? (string) ($input['kind'] ?? 'percent') : 'percent';
        $amount = (string) ($input['amount'] ?? '10');
        if ($kind !== 'free_shipping' && (! is_numeric($amount) || (float) $amount <= 0 || ($kind === 'percent' && (float) $amount > 50))) {
            throw new InvalidArgumentException(__('El descuento debe ser mayor que cero (máximo 50%).'));
        }
        try {
            $coupon = $this->coupons->issue(new CouponSpec(
                kind: $kind, amount: $kind === 'free_shipping' ? '0' : number_format((float) $amount, 2, '.', ''), sourceType: 'inbox',
                sourceId: $conversation->id, contactId: $conversation->contact_id, expiresInDays: max(1, min(30, (int) ($input['days'] ?? 7))),
                prefix: 'CHAT', siteId: $this->siteFor($conversation)->id, description: __('Cupón de la bandeja'),
            ));
        } catch (CouponIssueException $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }

        return __('Tu cupón es :code y vence el :date.', ['code' => $coupon->code, 'date' => $coupon->expires_at?->format('d/m/Y')]);
    }

    /**
     * @param  array<mixed>  $items
     * @return list<array{product_id: string, variation_id: string|null, qty: int}>
     */
    private static function items(array $items): array
    {
        $out = [];
        foreach (array_slice($items, 0, 20) as $item) {
            if (! is_array($item) || preg_match('/^\d{1,20}$/', (string) ($item['product_id'] ?? '')) !== 1) {
                continue;
            }
            $out[] = ['product_id' => (string) $item['product_id'], 'variation_id' => isset($item['variation_id']) && $item['variation_id'] !== '' ? (string) $item['variation_id'] : null,
                'qty' => max(1, min(99, (int) ($item['qty'] ?? 1)))];
        }
        if ($out === []) {
            throw new InvalidArgumentException(__('Agrega al menos un producto.'));
        }

        return $out;
    }

    public function siteFor(Conversation $conversation): Site
    {
        return ChatStore::of($conversation->workspace_id, $conversation)
            ?? throw new InvalidArgumentException(__('No hay una tienda conectada.'));
    }

    private static function money(string $amount, string $currency): string
    {
        return ProductPhotos::money($amount, $currency);
    }
}
