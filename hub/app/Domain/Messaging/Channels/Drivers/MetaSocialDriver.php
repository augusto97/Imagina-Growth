<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Channels\BlocksPeople;
use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\BusinessAppMessage;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Channels\ShowsSeen;
use App\Domain\Messaging\Channels\ShowsTyping;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChatBlock;
use App\Domain\Messaging\Support\MetaPageSubscription;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Support\SocialIdentity;
use App\Domain\Messaging\Support\SocialSends;
use App\Domain\Messaging\Support\WabaSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Base de Messenger e Instagram Direct (M11, Fase 5): la misma app de Meta, la
 * Send API de la página y webhooks con `entry[].messaging[]` **[verificar]** los
 * campos y la versión vigentes con la app real.
 *
 * - Entrantes: mensajes de texto, adjuntos (con la URL, que caduca), botones
 *   (postback) y respuestas rápidas. Los ecos (`is_echo`: lo que mandó la propia
 *   página) entran desde la 0.77.0 como respuesta del equipo si no los envió Imagina Growth (`echo`). Desde la 0.69.9: un mensaje con varios adjuntos entra como un mensaje por adjunto (el primero
 *   con el `mid` y el texto; los demás con `{mid}#2`, `#3`…); el aviso de traspaso de Meta sin mensaje (`admin_text`
 *   sin `mid`) no es un mensaje del cliente y se ignora; un `referral` sin mensaje (la persona volvió a un chat que ya
 *   existía desde un anuncio o un enlace m.me o ig.me) entra como `type = referral` y `InboundHandler` lo guarda para su
 *   próximo mensaje; y lo que llega por `entry[].standby` (otra app, la bandeja de Meta o su agente de IA, controla la
 *   conversación) entra con `standby` para que el equipo lo vea sin que nadie responda solo.
 * - Recibos: `delivery` con los `mids` y `read` (Messenger manda una marca de
 *   tiempo: se marcan leídos los salientes enviados hasta ese momento).
 * - Salientes: texto y, desde la 0.32.0 (C9), un archivo por URL (`attachment {type, payload {url, is_reusable}}`): la
 *   Send API no lleva texto y archivo en el mismo mensaje, así que el archivo sale primero y el pie después, como otro
 *   mensaje (el ID que queda es el del archivo). Qué tipos manda cada canal: `mediaTypes()`. Dentro de la ventana de 24 h
 *   van como `RESPONSE`; fuera de ella, solo una persona puede responder con la etiqueta `HUMAN_AGENT` (hasta 7 días; en
 *   Instagram también desde la 0.69.9). Nunca marketing.
 * - Errores (0.69.9): se reintentan los límites de velocidad, incluidos los de uso del negocio (80001 de la página,
 *   80002 de Instagram, 80006 de Messenger), el 341 y todo lo que Meta marca `is_transient`. El 10 con subcódigo 2018300
 *   (otra app controla la conversación) no se reintenta y dice qué hacer.
 */
abstract class MetaSocialDriver implements BlocksPeople, ChannelDriver, ShowsSeen, ShowsTyping
{
    /**
     * Errores de la Send API que se reintentan: fallas temporales (1, 2, 1200), límites de velocidad (4, 17, 32, 613), el
     * límite de la app (341) y los de uso del negocio (80001 de la página, 80002 de Instagram, 80006 de Messenger).
     * https://developers.facebook.com/docs/graph-api/overview/rate-limiting y …/guides/error-handling
     */
    public const RETRYABLE = ['1', '2', '4', '17', '32', '341', '613', '1200', '80001', '80002', '80006'];

    /** Subcódigo del error 10: otra app (la bandeja de Meta, su agente de IA u otra integración) controla la conversación. */
    public const THREAD_CONTROLLED_SUBCODE = '2018300';

    /**
     * El `app_id` con el que Meta firma lo que se escribe en sus bandejas. La documentación da dos para la de Messenger
     * (la de los ecos y la del enrutamiento de conversaciones), así que valen ambos.
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/conversation-routing
     */
    private const META_INBOXES = ['26390203743090', '263902037430900', '1217981644879628'];

    /** Proveedor en channel_accounts (`meta_messenger` | `meta_instagram`). */
    abstract public function provider(): string;

    /** `object` del webhook de Meta (`page` | `instagram`). */
    abstract public function webhookObject(): string;

    /** Tipo de identidad del remitente (`messenger_psid` | `instagram_igsid`). */
    abstract protected function identityType(): string;

    /** Largo máximo del texto de un mensaje en el canal [verificar]. */
    abstract protected function maxTextLength(): int;

    /** Si el texto no cabe en un mensaje del canal (Messenger cuenta caracteres; Instagram, bytes). */
    protected function textTooLong(string $text): bool
    {
        return mb_strlen($text) > $this->maxTextLength();
    }

    /** El texto recortado para que quepa (la respuesta privada a un comentario). */
    protected function fitText(string $text): string
    {
        return mb_substr($text, 0, $this->maxTextLength());
    }

    /** El motivo en palabras cuando el texto no cabe. */
    protected function tooLongMessage(): string
    {
        return (string) __('El mensaje supera los :max caracteres que permite el canal.', ['max' => $this->maxTextLength()]);
    }

    /** Si el canal acepta la etiqueta `HUMAN_AGENT` fuera de la ventana. */
    abstract public function supportsHumanAgentTag(): bool;

    /**
     * Nombre visible del remitente con la API de perfil, si la app tiene el permiso.
     *
     * @return array{first_name: string|null, last_name: string|null}|null
     */
    abstract public function profile(ChannelAccount $account, string $senderId): ?array;

    /**
     * Comprueba la página o la cuenta de Instagram con el token y devuelve su nombre.
     *
     * @param  array<string, string>  $config
     * @return array{name: string, external_id: string}
     */
    abstract public function verify(array $config): array;

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $pageId = $account->credential('page_id');
        $token = $account->credential('page_access_token');
        if ($pageId === null || $token === null) {
            return SendResult::failed(__('Falta la página o el token en la cuenta.'), 'not_configured');
        }
        if ($message->isMarketing) {
            return SendResult::failed(__('Este canal no envía marketing.'), 'channel_no_marketing');
        }
        if ($message->messagingTag !== null && ($message->messagingTag !== 'HUMAN_AGENT' || ! $this->supportsHumanAgentTag())) {
            return SendResult::failed(__('Este canal no acepta la etiqueta :tag.', ['tag' => $message->messagingTag]), 'tag_not_supported');
        }
        $text = trim((string) $message->text);
        $media = $message->media;
        if ($text === '' && $media === null) {
            return SendResult::failed(__('El mensaje está vacío.'), 'empty');
        }
        if ($this->textTooLong($text)) {
            return SendResult::failed($this->tooLongMessage(), 'too_long');
        }
        if ($media !== null && (! in_array($media['type'], $this->mediaTypes(), true) || ! str_starts_with(strtolower($media['url']), 'https://'))) {
            return SendResult::failed(__('Este canal no permite enviar ese tipo de archivo.'), 'media_not_supported');
        }
        $envelope = array_filter([
            'recipient' => ['id' => $message->to],
            'messaging_type' => $message->messagingTag !== null ? 'MESSAGE_TAG' : 'RESPONSE',
            'tag' => $message->messagingTag,
        ], fn ($v) => $v !== null);

        if ($media === null) {
            return $this->post($account, $message->to, $pageId, $token, $envelope + ['message' => self::textBody($text, $message)]);
        }
        $sent = $this->post($account, $message->to, $pageId, $token, $envelope + ['message' => ['attachment' => [
            'type' => self::ATTACHMENT_TYPES[$media['type']],
            'payload' => ['url' => $media['url'], 'is_reusable' => false],
        ]]]);
        if (! $sent->ok || $text === '') {
            return $sent;
        }
        // El pie va aparte. Si no sale, el archivo ya salió: no se reintenta (se duplicaría) y queda en el registro.
        $caption = $this->post($account, $message->to, $pageId, $token, $envelope + ['message' => self::textBody($text, $message)]);
        if (! $caption->ok) {
            Log::warning('igr.messaging.meta_social_caption_failed', ['provider' => $this->provider(), 'code' => $caption->errorCode]);
        }

        return $sent;
    }

    /** Respuestas rápidas por mensaje y letras de cada una, según Meta. */
    private const QUICK_REPLIES = 13;

    private const QUICK_REPLY_TITLE = 20;

    /**
     * El texto con las opciones como botones para tocar (0.80.0). El texto las sigue trayendo numeradas: en un computador
     * Instagram no muestra las respuestas rápidas, y desaparecen al escribir. El título de más de 20 letras va con su número y
     * recortado. Solo al responder dentro de las 24 horas.
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/send-messages/quick-replies
     * https://developers.facebook.com/documentation/business-messaging/instagram-messaging/features/quick-replies
     *
     * @return array<string, mixed>
     */
    private static function textBody(string $text, OutgoingMessage $message): array
    {
        $replies = [];
        foreach ($message->messagingTag === null ? array_slice($message->options, 0, self::QUICK_REPLIES) : [] as $o) {
            $title = trim($o['title']);
            if (mb_strlen($title) > self::QUICK_REPLY_TITLE) {
                $title = rtrim(mb_substr($o['n'].'. '.$title, 0, self::QUICK_REPLY_TITLE - 1)).'…';
            }
            // `parseEvent` recibe hasta 500 letras de lo que vuelve: con una clave más larga, elegir escribiendo sigue sirviendo.
            if ($title !== '' && $o['id'] !== '' && strlen($o['id']) <= 500) {
                $replies[] = ['content_type' => 'text', 'title' => $title, 'payload' => $o['id']];
            }
        }

        return ['text' => $text] + ($replies !== [] ? ['quick_replies' => $replies] : []);
    }

    /** «Escribiendo…» mientras la IA prepara la respuesta (0.80.0): Meta lo quita solo o al llegar el mensaje. */
    public function typing(ChannelAccount $account, Message $inbound, bool $seen = true): void
    {
        if ($seen) {
            $this->gesture($account, $inbound, 'mark_seen');
        }
        $this->gesture($account, $inbound, 'typing_on');
    }

    /** «Visto» en Messenger e Instagram (0.80.0). */
    public function seen(ChannelAccount $account, Message $inbound): void
    {
        $this->gesture($account, $inbound, 'mark_seen');
    }

    /**
     * Un gesto (`sender_action`) va solo, sin mensaje, y no tiene ID ni eco. Tiempo corto: no puede demorar la respuesta.
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/send-messages/sender-actions
     * https://developers.facebook.com/documentation/business-messaging/instagram-messaging/features/sender-actions
     */
    private function gesture(ChannelAccount $account, Message $inbound, string $action): void
    {
        $pageId = $account->credential('page_id');
        $token = $account->credential('page_access_token');
        $to = SocialIdentity::recipientFor($account, (string) $inbound->contact_id);
        if ($pageId === null || $token === null || $to === null) {
            return;
        }
        Http::withToken($token)->timeout(3)->acceptJson()->post($this->url($pageId.'/messages'), ['recipient' => ['id' => $to], 'sender_action' => $action]);
    }

    /**
     * Bloquear a una persona en Messenger o Instagram (0.80.0): ya no puede escribirle a la página o a la cuenta.
     * https://developers.facebook.com/documentation/business-messaging/instagram-messaging/features/moderate-conversations
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/reference/messenger/igv2-page-moderate-conversations
     */
    public function block(ChannelAccount $account, Contact $contact): string
    {
        return $this->moderate($account, $contact, 'block_user') ? ChatBlock::PROVIDER : ChatBlock::FAILED;
    }

    public function unblock(ChannelAccount $account, Contact $contact): bool
    {
        return $this->moderate($account, $contact, 'unblock_user');
    }

    private function moderate(ChannelAccount $account, Contact $contact, string $action): bool
    {
        $pageId = $account->credential('page_id');
        $token = $account->credential('page_access_token');
        $id = SocialIdentity::recipientFor($account, $contact->id);
        if ($pageId === null || $token === null || $id === null) {
            return false;
        }
        $response = Http::withToken($token)->timeout(15)->acceptJson()->post($this->url($pageId.'/moderate_conversations'), ['user_ids' => [['id' => $id]], 'actions' => [$action]]);
        $done = $response->successful() && filter_var($response->json('success'), FILTER_VALIDATE_BOOL);
        if (! $done) {
            Log::warning('igr.messaging.meta_social_moderate_rejected', ['provider' => $this->provider(), 'account' => $account->id, 'action' => $action,
                'status' => $response->status(), 'code' => $response->json('error.code')]);
        }

        return $done;
    }

    /** Tipo de archivo del hub → tipo de adjunto de la Send API. */
    private const ATTACHMENT_TYPES = ['image' => 'image', 'video' => 'video', 'audio' => 'audio', 'document' => 'file'];

    /**
     * Los archivos que manda este canal por URL (Send API) **[verificar]** con la documentación vigente de Meta.
     *
     * @return list<'image'|'video'|'document'|'audio'>
     */
    abstract protected function mediaTypes(): array;

    /**
     * Un mensaje a `POST /{page-id}/messages` (también la respuesta privada a un comentario, con `recipient.comment_id`). Queda
     * anotado (`SocialSends`) para reconocer el eco que Meta manda de él.
     *
     * @param  array<string, mixed>  $body
     * @param  string|null  $recipient  sale con el PSID o IGSID que devuelve Meta
     */
    protected function post(ChannelAccount $account, ?string $to, string $pageId, string $token, array $body, ?string &$recipient = null): SendResult
    {
        return SocialSends::track($account, $to, function () use ($pageId, $token, $body, &$recipient): SendResult {
            try {
                $response = Http::withToken($token)->timeout(20)->acceptJson()->post($this->url($pageId.'/messages'), $body);
            } catch (ConnectionException $e) {
                return LostAnswer::http('Meta', $e, __('Sin conexión con Meta: :msg', ['msg' => $e->getMessage()]));
            }
            if ($response->successful() && is_string($response->json('message_id'))) {
                $id = $response->json('recipient_id');
                $recipient = is_scalar($id) && preg_match('/^\d{1,40}$/', (string) $id) === 1 ? (string) $id : null;

                return SendResult::sent((string) $response->json('message_id'));
            }

            return $this->error($response);
        });
    }

    /**
     * La respuesta privada a un comentario (0.32.0, C12): `recipient {comment_id}` por la Send API de la página, sin
     * ventana abierta. Meta deja una por comentario y hasta 7 días después, y devuelve en `recipient_id` el PSID o IGSID de
     * quien comentó. Sin él no hay a quién ligar el chat (0.69.9): el ID de quien comentó no es el de los mensajes y
     * partiría a la persona en dos contactos.
     *
     * @return array{result: SendResult, recipient: string|null}
     */
    public function privateReply(ChannelAccount $account, string $commentId, string $text): array
    {
        $pageId = $account->credential('page_id');
        $token = $account->credential('page_access_token');
        if ($pageId === null || $token === null) {
            return ['result' => SendResult::failed(__('Falta la página o el token en la cuenta.'), 'not_configured'), 'recipient' => null];
        }
        $recipient = null;
        $result = $this->post($account, null, $pageId, $token, [
            'recipient' => ['comment_id' => $commentId], 'message' => ['text' => $this->fitText(trim($text))],
        ], $recipient);

        return ['result' => $result, 'recipient' => $recipient];
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        if ($request->input('object') !== $this->webhookObject()) {
            return $batch;
        }
        foreach ((array) $request->input('entry', []) as $entry) {
            $owner = is_array($entry) && isset($entry['id']) ? (string) $entry['id'] : null;
            // `standby` (0.69.9): otra app controla la conversación (la bandeja de Meta, su agente de IA u otra
            // integración). Meta pide no responder esos mensajes hasta que pase el control (`messaging_handovers`).
            foreach (['messaging' => false, 'standby' => true] as $field => $standby) {
                foreach ((array) (is_array($entry) ? ($entry[$field] ?? []) : []) as $event) {
                    if (is_array($event) && $owner !== null) {
                        $this->parseEvent($batch, $owner, $event, $standby);
                    }
                }
            }
        }

        return $batch;
    }

    /** @param array<string, mixed> $event */
    private function parseEvent(WebhookBatch $batch, string $owner, array $event, bool $standby = false): void
    {
        $sender = (string) ($event['sender']['id'] ?? '');
        $at = CarbonImmutable::createFromTimestampMs((int) ($event['timestamp'] ?? (int) (microtime(true) * 1000)));
        if (is_array($event['delivery'] ?? null)) {
            foreach ((array) ($event['delivery']['mids'] ?? []) as $mid) {
                $batch->statuses[] = ['account' => $owner, 'update' => new StatusUpdate((string) $mid, 'delivered', $at)];
            }

            return;
        }
        if (is_array($event['read'] ?? null)) {
            foreach ($this->readMids($owner, $sender, $event['read']) as $mid) {
                $batch->statuses[] = ['account' => $owner, 'update' => new StatusUpdate($mid, 'read', $at)];
            }

            return;
        }
        if (is_array($event['message'] ?? null) && ($event['message']['is_echo'] ?? false) === true) {
            $this->echo($batch, $owner, $event, $event['message'], $at);

            return;
        }
        if ($sender === '' || $sender === $owner) {
            return;
        }
        // Reacción a un mensaje (0.10.2, campo `message_reactions`): el emoji va pegado al mensaje en la bandeja.
        if (is_array($event['reaction'] ?? null) && isset($event['reaction']['mid'])) {
            $reaction = $event['reaction'];
            $emoji = ($reaction['action'] ?? 'react') === 'unreact' ? ''
                : (is_string($reaction['emoji'] ?? null) && $reaction['emoji'] !== '' ? $reaction['emoji'] : (self::REACTIONS[(string) ($reaction['reaction'] ?? '')] ?? '👍'));
            $batch->inbound[] = ['account' => $owner, 'message' => new InboundMessage(
                $sender, 'rx:'.$reaction['mid'].':'.($event['timestamp'] ?? ''), 'reaction', $at, $emoji,
                contextMessageId: (string) $reaction['mid'], recipientId: $owner,
            )];

            return;
        }
        $referral = is_array($event['referral'] ?? null) ? $event['referral'] : (is_array($event['postback']['referral'] ?? null) ? $event['postback']['referral'] : (is_array($event['message']['referral'] ?? null) ? $event['message']['referral'] : []));
        if (is_array($event['postback'] ?? null)) {
            $postback = $event['postback'];
            $batch->inbound[] = ['account' => $owner, 'message' => new InboundMessage(
                $sender,
                (string) ($postback['mid'] ?? 'pb:'.$sender.':'.($event['timestamp'] ?? '')),
                'button',
                $at,
                isset($postback['title']) ? (string) $postback['title'] : null,
                isset($postback['payload']) ? mb_substr((string) $postback['payload'], 0, 500) : null,
                referralSourceType: self::referralType($referral),
                referralSourceId: self::referralId($referral),
                recipientId: $owner,
                standby: $standby,
                ad: self::adOf($referral),
            )];

            return;
        }
        $message = is_array($event['message'] ?? null) ? $event['message'] : null;
        if ($message === null) {
            // La persona volvió a un chat que ya existía desde un anuncio o un enlace m.me / ig.me (`messaging_referrals`):
            // no escribió nada todavía. `InboundHandler` guarda el anuncio para su próximo mensaje (0.69.9).
            if ($referral !== [] && self::referralType($referral) !== null) {
                $batch->inbound[] = ['account' => $owner, 'message' => new InboundMessage(
                    $sender, 'ref:'.$sender.':'.($event['timestamp'] ?? ''), 'referral', $at,
                    referralSourceType: self::referralType($referral), referralSourceId: self::referralId($referral),
                    recipientId: $owner, standby: $standby, ad: self::adOf($referral),
                )];
            }

            return; // traspasos (`pass_thread_control`), lecturas de otra app y otros eventos que no son mensajes
        }
        $mid = is_scalar($message['mid'] ?? null) ? trim((string) $message['mid']) : '';
        if (($message['is_deleted'] ?? false) === true) {
            self::deleted($batch, $owner, $sender, $mid, $at, outbound: false);

            return;
        }
        if ($mid === '') {
            // El aviso de traspaso de Meta (`admin_text`, con `handoff_reason`) puede llegar sin mensaje: no lo escribió el
            // cliente, no abre la ventana ni despierta a la IA (0.69.9).
            Log::info('igr.messaging.meta_social_notice_skipped', ['provider' => $this->provider(), 'admin_text' => isset($message['admin_text']),
                'handoff_reason' => is_string($message['handoff_reason'] ?? null) ? mb_substr($message['handoff_reason'], 0, 40) : null]);

            return;
        }
        $story = is_array($message['reply_to']['story'] ?? null) ? $message['reply_to']['story'] : null;
        // Todos los adjuntos (0.69.9): uno por mensaje, como llegan por WhatsApp. El primero lleva el texto y el resto.
        $attachments = array_values(array_filter((array) ($message['attachments'] ?? []), 'is_array'));
        foreach ($attachments === [] ? [null] : $attachments as $i => $attachment) {
            $first = $i === 0;
            $url = $attachment !== null && is_string($attachment['payload']['url'] ?? null) ? $attachment['payload']['url'] : null;
            // La respuesta a una historia (0.71.1) trae la historia en `reply_to.story.url`: se guarda para verla en el chat.
            if ($url === null && $first && $story !== null && is_string($story['url'] ?? null)) {
                $url = $story['url'];
            }
            $batch->inbound[] = ['account' => $owner, 'message' => new InboundMessage(
                $sender,
                $first ? $mid : $mid.'#'.($i + 1),
                $this->typeOf($first ? $message : [], $attachment),
                $at,
                $first && isset($message['text']) ? (string) $message['text'] : null,
                $first && isset($message['quick_reply']['payload']) ? mb_substr((string) $message['quick_reply']['payload'], 0, 500) : null,
                $first && isset($message['reply_to']['mid']) ? (string) $message['reply_to']['mid'] : null,
                referralSourceType: ! $first ? null : ($story !== null ? 'story' : self::referralType($referral)),
                referralSourceId: ! $first ? null : ($story !== null && isset($story['id']) ? (string) $story['id'] : self::referralId($referral)),
                recipientId: $owner,
                mediaUrl: $url,
                standby: $standby,
                ad: $first ? self::adOf($referral) : null,
            )];
        }
    }

    /**
     * Un mensaje que salió de la página o de la cuenta (0.77.0): el equipo respondió desde Instagram, Messenger o Meta
     * Business Suite, u otra app. Messenger lo avisa por el campo `message_echoes`; Instagram, dentro de `messages`. Aquí el
     * cliente es `recipient`. Lo que envió Imagina Growth se salta por su `app_id` y, si no viene, por el ID (`SocialSends`).
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/webhooks/webhook-events/message-echoes
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $message
     */
    private function echo(WebhookBatch $batch, string $owner, array $event, array $message, CarbonImmutable $at): void
    {
        $customer = is_scalar($event['recipient']['id'] ?? null) ? (string) $event['recipient']['id'] : '';
        $mid = is_scalar($message['mid'] ?? null) ? trim((string) $message['mid']) : '';
        $app = is_scalar($message['app_id'] ?? null) ? (string) $message['app_id'] : '';
        // `is_self`: la cuenta se escribió a sí misma (las pruebas de Meta).
        if ($customer === '' || $customer === $owner || $mid === '' || ($message['is_self'] ?? false) === true) {
            return;
        }
        if (($message['is_deleted'] ?? false) === true) {
            self::deleted($batch, $owner, $customer, $mid, $at, outbound: true);

            return;
        }
        if ($app !== '' && $app === WabaSubscription::ourAppId()) {
            return;
        }
        $attachments = array_values(array_filter((array) ($message['attachments'] ?? []), 'is_array'));
        foreach ($attachments === [] ? [null] : $attachments as $i => $attachment) {
            $batch->echoes[] = ['account' => $owner, 'message' => new BusinessAppMessage(
                $i === 0 ? $mid : $mid.'#'.($i + 1),
                outbound: true,
                phone: null,
                userId: $customer,
                type: $this->typeOf($i === 0 ? $message : [], $attachment),
                at: $at,
                text: $i === 0 && is_string($message['text'] ?? null) && $message['text'] !== '' ? $message['text'] : null,
                mediaUrl: $attachment !== null && is_string($attachment['payload']['url'] ?? null) ? $attachment['payload']['url'] : null,
                otherApp: $app !== '' && ! in_array($app, self::META_INBOXES, true),
            )];
        }
    }

    /**
     * Alguien borró un mensaje (0.80.0, Instagram: `message {mid, is_deleted}`): cambia el que ya estaba en el chat, igual que
     * en WhatsApp (`BusinessAppMessages::amend`). Meta pide no mostrar más lo que la persona borró.
     * https://developers.facebook.com/documentation/business-messaging/instagram-messaging/webhooks
     */
    private static function deleted(WebhookBatch $batch, string $owner, string $customer, string $mid, CarbonImmutable $at, bool $outbound): void
    {
        if ($mid !== '') {
            $batch->echoes[] = ['account' => $owner, 'message' => new BusinessAppMessage($mid, outbound: $outbound, phone: null, userId: $customer,
                type: 'revoke', at: $at, targetMessageId: $mid)];
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>|null  $attachment
     */
    private function typeOf(array $message, ?array $attachment): string
    {
        if (is_array($message['reply_to']['story'] ?? null)) {
            return 'story_reply';
        }
        if ($attachment === null) {
            return ($message['is_unsupported'] ?? false) === true ? 'other' : 'text';
        }

        return match (strtolower((string) ($attachment['type'] ?? ''))) {
            'image' => 'image',
            // Messenger manda los stickers con su propio tipo (0.71.1; antes llegaban como `image`).
            'sticker' => 'sticker',
            'video' => 'video',
            'audio' => 'audio',
            'file' => 'document',
            'story_mention' => 'story_mention',
            // Lo que se comparte (0.71.1): Instagram cambió `share` por `ig_post` y suma `ig_reel`, `ig_story`…; Messenger
            // manda `post`, `reel`, `ig_post` e `ig_reel` con la URL y un título, y `fallback` para un enlace.
            'share', 'post', 'ig_post', 'reel', 'ig_reel', 'story', 'ig_story', 'media', 'template', 'fallback' => 'share',
            // Foto o video temporal (de una sola vista): Meta no manda el archivo.
            'ephemeral' => 'ephemeral',
            default => 'other',
        };
    }

    /**
     * Instagram manda el `mid` leído; Messenger, una marca de tiempo: se buscan los
     * salientes a ese remitente enviados hasta entonces y aún sin leer.
     *
     * @param  array<string, mixed>  $read
     * @return list<string>
     */
    private function readMids(string $owner, string $sender, array $read): array
    {
        if (isset($read['mid'])) {
            return [(string) $read['mid']];
        }
        if (! isset($read['watermark']) || $sender === '') {
            return [];
        }
        // La misma cuenta a la que entran los mensajes (0.80.0): con la página en dos cuentas, miraba a veces la desconectada.
        $account = ChannelAccount::forWebhook([$this->provider()], $owner);
        if ($account === null) {
            return [];
        }
        $contactId = ContactIdentity::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)
            ->where('type', $this->identityType())->where('value', $owner.':'.$sender)->value('contact_id');
        if (! is_string($contactId)) {
            return [];
        }

        $mids = [];
        $rows = Message::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('channel_account_id', $account->id)
            ->where('contact_id', $contactId)->where('direction', 'out')->whereNull('read_at')->whereNotNull('provider_message_id')
            ->where('sent_at', '<=', CarbonImmutable::createFromTimestampMs((int) $read['watermark']))
            ->latest('sent_at')->limit(50)->pluck('provider_message_id');
        foreach ($rows as $mid) {
            if (is_string($mid) && $mid !== '') {
                $mids[] = $mid;
            }
        }

        return $mids;
    }

    /** @param array<string, mixed> $referral */
    private static function referralType(array $referral): ?string
    {
        return isset($referral['source']) ? mb_substr(strtolower((string) $referral['source']), 0, 20) : null;
    }

    /** @param array<string, mixed> $referral */
    private static function referralId(array $referral): ?string
    {
        $id = $referral['ad_id'] ?? $referral['ref'] ?? null;

        return is_scalar($id) ? mb_substr((string) $id, 0, 60) : null;
    }

    /**
     * De qué anuncio llegó (0.80.0): `referral.ads_context_data {ad_title, photo_url, video_url}`; en un video, `video_url` es su
     * miniatura. Meta no manda aquí el texto ni el enlace del anuncio.
     * https://developers.facebook.com/documentation/business-messaging/messenger-platform/reference/webhook-events/messaging_referrals
     *
     * @param  array<string, mixed>  $referral
     * @return array<string, mixed>|null
     */
    private static function adOf(array $referral): ?array
    {
        $ad = is_array($referral['ads_context_data'] ?? null) ? $referral['ads_context_data'] : [];

        return SharedContent::ad(['title' => $ad['ad_title'] ?? null, 'image' => $ad['photo_url'] ?? $ad['video_url'] ?? null, 'video' => isset($ad['video_url'])]);
    }

    /** Las reacciones que Meta manda por nombre cuando no trae el emoji. */
    private const REACTIONS = ['like' => '👍', 'love' => '❤️', 'smile' => '😆', 'wow' => '😮', 'sad' => '😢', 'angry' => '😠', 'dislike' => '👎'];

    /**
     * Suscribe la app a la página con la lista completa de `MetaPageSubscription::FIELDS` (mensajes, `feed` y `leadgen`),
     * unida a lo que la página ya tenía: Meta reemplaza la lista en cada POST y una reconexión no puede borrar `leadgen`
     * de Meta Lead Ads (0.69.4). Devuelve null si quedaron los campos de `$needs` (los de Messenger por defecto; `feed`
     * para los comentarios) o el motivo en palabras.
     *
     * @param  list<string>  $needs
     */
    public function subscribePage(string $pageId, string $token, array $needs = MetaPageSubscription::MESSAGING_FIELDS): ?string
    {
        $result = MetaPageSubscription::ensure($pageId, $token);
        $missing = array_values(array_diff($needs, $result['fields']));
        if ($result['ok'] && $missing === []) {
            return null;
        }

        return $result['error'] ?? __('Meta no suscribió la página a: :fields.', ['fields' => implode(', ', $missing)]);
    }

    /**
     * Los campos de la página sin los que el canal no recibe sus mensajes (al conectar, `ConnectSocialAccount`). Messenger
     * los de `MetaPageSubscription::MESSAGING_FIELDS`; Instagram ninguno: sus campos se eligen en la app de Meta (objeto
     * `instagram`) y basta con que la app quede suscrita a la página (0.69.9: sin `pages_messaging` ya no queda el aviso
     * de que faltan los de Messenger).
     *
     * @return list<string>
     */
    public function pageFieldsNeeded(): array
    {
        return MetaPageSubscription::MESSAGING_FIELDS;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0; // sin plantillas: fuera de la ventana no hay mensaje que se pueda aprobar
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): ?float
    {
        return 0.0; // Meta no cobra los mensajes de Messenger ni de Instagram
    }

    /**
     * Messenger e Instagram (Send API): texto dentro de las 24 h (Messenger, con HUMAN_AGENT, una persona hasta 7 días) y,
     * desde la 0.32.0, los archivos de `mediaTypes()` (la bandeja, `ProductPhotos` y el agente los usan solos). El hub no
     * manda botones por aquí: las opciones salen numeradas. Messenger corta a 2.000 caracteres e Instagram a 1.000
     * (`maxText`).
     */
    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: true, marketing: false, templates: false, freeText: true, buttons: false, lists: false,
            templateButtons: false, templateMediaHeader: false, media: $this->mediaTypes(), location: false, contactCard: false, reactions: false,
            window24h: true, maxText: $this->maxText(), ratePerSecond: 20,
        );
    }

    /** Largo máximo de un texto en este canal. */
    protected function maxText(): int
    {
        return 2000;
    }

    /**
     * GET a la Graph API con el token de la página.
     *
     * @param  array<string, string>  $query
     */
    protected function graphGet(string $token, string $path, array $query): Response
    {
        return Http::withToken($token)->timeout(15)->acceptJson()->get($this->url($path), $query);
    }

    /**
     * Lo mismo que graphGet, pero una falla de red es un mensaje en palabras (no un error 500).
     *
     * @param  array<string, mixed>  $query
     */
    protected function safeGet(string $token, string $path, array $query): Response
    {
        try {
            return $this->graphGet($token, $path, $query);
        } catch (ConnectionException) {
            throw new RuntimeException(__('No pudimos comunicarnos con Meta. Vuelve a intentarlo en unos minutos.'));
        }
    }

    /**
     * El token de la página a partir del que pegó la persona (0.52.1): si es el de un usuario o de un usuario del
     * sistema con acceso a la página, Meta devuelve el de la página, que es el que sirve para suscribir y enviar.
     * Null si Meta no lo da (el pegado ya era el de la página o no tiene acceso): entonces se usa el pegado tal cual.
     */
    public function pageAccessToken(string $token, string $pageId): ?string
    {
        try {
            $response = $this->graphGet($token, $pageId, ['fields' => 'access_token']);
        } catch (ConnectionException) {
            return null;
        }
        $access = $response->json('access_token');

        return $response->successful() && is_string($access) && $access !== '' ? $access : null;
    }

    /**
     * La página con su token (0.52.1): primero por su ID y, si Meta no deja leerla así, por `/me`, que con el token
     * de una página es la página. Con otro token (`/me` es una persona) el ID no coincide y lo dice quien llama.
     */
    protected function page(string $token, string $pageId, string $fields): Response
    {
        $response = $this->safeGet($token, $pageId, ['fields' => $fields]);
        if ($response->successful() && is_scalar($response->json('id'))) {
            return $response;
        }
        $me = $this->safeGet($token, 'me', ['fields' => $fields]);

        return $me->successful() && is_scalar($me->json('id')) ? $me : $response;
    }

    protected function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }

    private function error(Response $response): SendResult
    {
        $code = $response->json('error.code');
        $code = is_scalar($code) ? (string) $code : (string) $response->status();
        $subcode = $response->json('error.error_subcode');
        if ($code === '10' && is_scalar($subcode) && (string) $subcode === self::THREAD_CONTROLLED_SUBCODE) {
            // Otra app controla la conversación (0.69.9): reintentar no sirve hasta que Meta pase el control.
            return SendResult::failed((string) __('Otra app controla esta conversación en Meta (la bandeja de Meta Business Suite, el agente de IA de Meta u otra integración), así que no salió. Respóndele desde allí o pásale el chat a Imagina Growth. Para que Imagina Growth pueda tomarlo, activa «Tomar el control de las conversaciones» en Meta Business Suite → Configuración → Enrutamiento de conversaciones (o en la página: Mensajería avanzada → Apps conectadas).'), self::THREAD_CONTROLLED_SUBCODE);
        }
        $retryable = $response->serverError() || $response->status() === 429 || in_array($code, self::RETRYABLE, true)
            || $response->json('error.is_transient') === true;

        // 10 y 200 con subcódigo son de la persona (pasó la ventana, bloqueó la página); sin él, a la conexión le falta permiso (0.77.0).
        $permission = in_array($code, ['10', '200'], true) && ! is_scalar($subcode);

        return SendResult::failed($this->errorMessage($response), $code, $retryable, $permission ? ChannelFault::PERMISSION : null);
    }

    protected function errorMessage(Response $response): string
    {
        $message = $response->json('error.message');

        return is_string($message) ? $message : __('Meta respondió :status', ['status' => $response->status()]);
    }
}
