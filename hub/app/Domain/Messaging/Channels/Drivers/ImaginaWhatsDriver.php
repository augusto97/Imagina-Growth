<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Contacts\Support\ContactName;
use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\BusinessAppMessage;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsMedia;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imagina Whats (https://whats.imagina.cloud, API REST v1 y webhooks firmados): WhatsApp por WhatsApp Web, no
 * oficial (cumplimiento.md §5.2). Como Zender: conversaciones 1:1 y transaccionales de bajo volumen, topes fijos de la
 * plataforma y nunca marketing (SendPolicy lo niega antes; el driver también). Texto y archivos por URL (el encabezado
 * de una plantilla compuesta, `OutgoingMessage::$media`); sin plantillas de Meta, botones ni listas: llegan compuestas
 * como texto, con las opciones numeradas (ChannelCapabilities). Imagina Whats aplica además su calentamiento y su
 * ritmo humanizado, que no se apagan por API.
 *
 * - Envío: `POST /messages/whatsapp` con el número elegido (`wa_account_id`), `reference` = el ID del mensaje del hub
 *   e `Idempotency-Key` estable (un reintento no lo duplica). 202 no es «entregado»: los estados llegan por webhook.
 * - Webhook (ya verificado por `ImaginaWhatsWebhookController`): `wa.message.received` (solo de personas, no de grupos),
 *   `wa.message.sent|delivered|read|failed|canceled` y `contact.unsubscribed`.
 * - **Lo que el equipo escribe por fuera de la plataforma (0.8.1):** el número sigue en el celular (y en WhatsApp Web),
 *   así que un saliente que no lleva la referencia de un mensaje de la plataforma (`msg_…`) lo escribió alguien del
 *   equipo desde la app o desde Imagina Whats: va a la bandeja como respuesta de una persona (`echoes`, como la
 *   coexistencia de Meta). Las campañas de Imagina Whats no (son envíos masivos, no una respuesta).
 */
final class ImaginaWhatsDriver implements ChannelDriver
{
    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        if ($message->isMarketing) {
            return SendResult::failed(__('La conexión no oficial de WhatsApp no permite marketing.'), 'unofficial_marketing');
        }
        $client = ImaginaWhatsClient::for($account);
        $number = $account->credential('wa_account_id');
        if ($client === null || $number === null || ! ctype_digit($number)) {
            return SendResult::failed(__('Faltan los datos de Imagina Whats en la cuenta.'), 'not_configured');
        }
        $body = trim((string) $message->text);
        if ($body === '' && $message->media === null) {
            return SendResult::failed(__('El mensaje no tiene texto.'), 'empty');
        }
        try {
            // Con archivo (el encabezado de una plantilla compuesta): un solo mensaje con el texto como pie (Imagina Whats no
            // acepta pie en un audio; las plantillas de Meta tampoco llevan audio en el encabezado).
            // «Responder a este mensaje» (0.27.0): Imagina Whats cita por su ID numérico del mensaje.
            $replyTo = $message->replyTo !== null && ctype_digit($message->replyTo) ? (int) $message->replyTo : null;
            $data = $message->media !== null
                ? $client->sendMedia((int) $number, $message->to, $message->media['url'], $message->media['type'] === 'audio' ? null : mb_substr($body, 0, 4096), $message->messageId, 'igr-'.$message->idempotencyKey(), $replyTo)
                : $client->sendText((int) $number, $message->to, mb_substr($body, 0, 4096), $message->messageId, 'igr-'.$message->idempotencyKey(), $replyTo);
        } catch (ImaginaWhatsError $e) {
            $until = self::blockedUntil($e);
            if ($until !== null) {
                return SendResult::later($until, $e->human(), $e->errorCode);
            }

            return SendResult::failed($e->human(), $e->errorCode, $e->retryable());
        }
        $id = $data['id'] ?? null;

        return is_scalar($id) && (string) $id !== ''
            ? SendResult::sent((string) $id)
            : SendResult::failed(__('Imagina Whats no devolvió el ID del mensaje.'), 'no_id');
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $event = $request->input('event');
        $payload = $request->input('payload');
        if (! is_string($event) || ! is_array($payload)) {
            return $batch;
        }
        $id = is_scalar($payload['id'] ?? null) ? (string) $payload['id'] : '';
        $at = fn (string ...$keys): CarbonImmutable => self::time($payload, array_values($keys)) ?? self::time(['sent_at' => $request->input('sent_at')], ['sent_at']) ?? CarbonImmutable::now();

        switch ($event) {
            case 'wa.message.received':
                if (($payload['direction'] ?? 'in') === 'out') {
                    $echo = self::echoFrom($payload, $account?->identity !== null ? (string) $account->identity : null);
                    if ($echo !== null) {
                        $batch->echoes[] = ['account' => null, 'message' => $echo];
                    }
                    break;
                }
                $in = self::inboundFrom($payload, $account, $at('created_at'));
                if ($in !== null) {
                    $batch->inbound[] = ['account' => null, 'message' => $in];
                }
                break;
            case 'wa.message.sent':
            case 'wa.message.delivered':
            case 'wa.message.read':
                $status = substr($event, strlen('wa.message.'));
                if ($id !== '') {
                    $batch->statuses[] = ['account' => null, 'update' => new StatusUpdate($id, $status, $at($status.'_at', 'created_at'))];
                }
                // Escrito por el equipo fuera de la plataforma: también va al chat (la primera vez; después solo su estado).
                $echo = self::echoFrom($payload, $account?->identity !== null ? (string) $account->identity : null);
                if ($echo !== null) {
                    $batch->echoes[] = ['account' => null, 'message' => $echo];
                }
                break;
            case 'wa.message.failed':
            case 'wa.message.canceled':
                if ($id !== '') {
                    $reason = is_string($payload['failure_reason'] ?? null) ? $payload['failure_reason'] : ($event === 'wa.message.canceled' ? 'canceled' : 'other');
                    $detail = $payload['error_message'] ?? $payload['error_reason'] ?? $payload['error'] ?? null;
                    $batch->statuses[] = ['account' => null, 'update' => new StatusUpdate($id, 'failed', $at('created_at'),
                        is_string($detail) && $detail !== '' ? mb_substr($detail, 0, 500) : __('Imagina Whats no pudo entregarlo (:reason).', ['reason' => $reason]), 'iw_'.$reason)];
                }
                break;
            case 'contact.unsubscribed':
                $phone = self::phone($payload['phone'] ?? null);
                if ($phone !== null) {
                    $batch->optOuts[] = ['account' => null, 'phone' => $phone];
                }
                break;
        }

        return $batch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return 0.0; // Imagina Whats cobra con sus créditos, no por mensaje de Meta.
    }

    /**
     * WhatsApp Web (API v1 de Imagina Whats, `POST /messages/whatsapp`): texto de hasta 4.096 caracteres y archivos
     * sueltos (imagen, video, audio o PDF por URL pública, con pie salvo el audio). No hay plantillas de Meta, botones ni
     * listas: las opciones salen numeradas en el texto. Ubicación, tarjeta de contacto y reacciones existen en su API,
     * pero el hub no las usa.
     */
    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: false, marketing: false, templates: false, freeText: true, buttons: false, lists: false,
            templateButtons: false, templateMediaHeader: false, media: ['image', 'video', 'document', 'audio'], location: false,
            contactCard: false, reactions: false, window24h: false, maxText: 4096, ratePerSecond: 1, replies: true,
        );
    }

    /** Hasta cuándo Imagina Whats no recibe (tope diario de calentamiento o de la clave): se aplaza, no falla. */
    private static function blockedUntil(ImaginaWhatsError $e): ?CarbonImmutable
    {
        if ($e->errorCode !== 'rate_limited') {
            return null;
        }
        $reason = $e->details['reason'] ?? null;
        $limit = $e->details['limit'] ?? null;
        if ($reason !== 'wa_warmup_cap_reached' && $limit !== 'api_key_daily_sends') {
            return null; // un límite por minuto: el job reintenta en segundos
        }
        if (is_string($e->details['reset_at'] ?? null)) {
            try {
                return CarbonImmutable::parse($e->details['reset_at'])->utc()->max(CarbonImmutable::now()->addMinute());
            } catch (Throwable) {
            }
        }
        if ($e->retryAfter !== null && $e->retryAfter > 0) {
            return CarbonImmutable::now()->addSeconds(min($e->retryAfter, 2 * 86400));
        }

        return CarbonImmutable::now()->addDay()->startOfDay()->addHours(8);
    }

    /**
     * Un saliente que escribió alguien del equipo por fuera de la plataforma (desde la app de WhatsApp, WhatsApp Web o
     * Imagina Whats), como mensaje «Desde la app de WhatsApp» para la bandeja; null si no es eso: lo mandó la
     * plataforma (lleva la referencia `msg_…` de su mensaje), es de una campaña de Imagina Whats, falló, es a un grupo
     * o salió de otro número del mismo espacio de Imagina Whats. Lo usan el webhook y la sincronización por API.
     *
     * @param  array<string, mixed>  $payload  el `Message` de Imagina Whats
     */
    public static function echoFrom(array $payload, ?string $accountPhone): ?BusinessAppMessage
    {
        $id = is_scalar($payload['id'] ?? null) ? (string) $payload['id'] : '';
        if ($id === '' || ($payload['direction'] ?? null) !== 'out' || (($payload['channel'] ?? 'wa') !== 'wa')) {
            return null;
        }
        if (! empty($payload['campaign_id']) || in_array($payload['status'] ?? null, ['failed', 'canceled'], true)) {
            return null;
        }
        $reference = $payload['reference'] ?? null;
        if (is_string($reference) && PrefixedId::decode(Message::ID_PREFIX, $reference) !== null) {
            return null; // lo mandó la plataforma: ya está en el chat
        }
        $to = self::phone($payload['to'] ?? null);
        if ($to === null) {
            return null;
        }
        $from = self::phone($payload['from'] ?? null);
        $mine = $accountPhone !== null ? self::phone($accountPhone) : null;
        if ($from !== null && $mine !== null && $from !== $mine) {
            return null;
        }
        $message = self::inbound($payload, $to, $id, self::time($payload, ['sent_at', 'created_at']) ?? CarbonImmutable::now());

        return new BusinessAppMessage(
            providerMessageId: $id,
            outbound: true,
            phone: ltrim($to, '+'),
            userId: null,
            type: $message->type,
            at: $message->at,
            text: $message->text,
            mediaId: $message->mediaId,
            mediaMime: $message->mediaMime,
            mediaUrl: $message->mediaUrl,
            contextMessageId: $message->contextMessageId,
            contextFrom: $message->contextFrom,
        );
    }

    /**
     * El nombre del perfil de WhatsApp de quien escribió (`sender`: texto u objeto con `name`), limpio con
     * `ContactName::clean`, o null (0.36.3). Lo usan el webhook y `FillImaginaWhatsNames`.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function senderName(array $payload): ?string
    {
        $sender = $payload['sender'] ?? null;

        return ContactName::clean(is_string($sender) ? $sender : (is_array($sender) && is_string($sender['name'] ?? null) ? $sender['name'] : null));
    }

    /** Un teléfono de persona en E.164 (no un grupo `…@g.us` ni un usuario). */
    public static function phone(mixed $raw): ?string
    {
        if (! is_string($raw) || str_contains($raw, '@')) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $raw) ?? '';

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    /**
     * ¿Le escribieron al número de esta conexión? (0.75.0) Imagina Whats manda al webhook lo de **todos** los números de su
     * espacio de trabajo: sin mirar el destinatario, lo que le escriben a otro negocio entraba a esta bandeja y lo contestaba
     * esta IA. Si el aviso no dice a quién va, pasa y queda anotado. Si no coincide, antes de descartarlo se le pregunta a
     * Imagina Whats qué número tiene hoy la conexión: pudieron vincularla otra vez con otro celular.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function forThisNumber(array $payload, ChannelAccount $account): bool
    {
        $to = self::sameNumber(self::phone($payload['to'] ?? null));
        $mine = self::sameNumber(self::phone($account->identity));
        if ($to === null || $mine === null) {
            if (Cache::add(RedisKey::for($account->workspace_id, 'iw:no_recipient:'.$account->id), 1, now()->addHour())) {
                Log::notice('igr.imagina_whats.inbound_without_recipient', ['account' => $account->id, 'has_to' => $to !== null, 'has_identity' => $mine !== null]);
            }

            return true;
        }
        if ($to === $mine) {
            return true;
        }
        $key = RedisKey::for($account->workspace_id, 'iw:current_number:'.$account->id);
        $current = Cache::get($key);
        if (! is_string($current)) {
            $current = self::currentNumber($account) ?? '';
            Cache::put($key, $current, now()->addMinutes($current === '' ? 1 : 10));
        }
        if ($current !== '' && self::sameNumber($current) === $to) {
            $account->forceFill(['identity' => $current])->save();

            return true;
        }
        if (Cache::add(RedisKey::for($account->workspace_id, 'iw:other_number:'.$account->id), 1, now()->addHour())) {
            Log::notice('igr.imagina_whats.inbound_other_number', ['account' => $account->id]);
        }

        return false;
    }

    /** El número que Imagina Whats dice que tiene hoy esta conexión, o null si no se pudo saber. */
    private static function currentNumber(ChannelAccount $account): ?string
    {
        $number = $account->credential('wa_account_id');
        try {
            $info = $number !== null && ctype_digit($number) ? ImaginaWhatsClient::for($account)?->waAccount((int) $number) : null;
        } catch (ImaginaWhatsError) {
            return null;
        }

        return self::phone($info['phone'] ?? null);
    }

    /** México y Argentina: WhatsApp escribe el mismo celular con y sin el 1 o el 9 después del país. */
    private static function sameNumber(?string $phone): ?string
    {
        return $phone === null ? null : (string) preg_replace(['/^\+521(\d{10})$/', '/^\+549(\d{10})$/'], ['+52$1', '+54$1'], $phone);
    }

    /**
     * Lo que escribió un cliente a este número, o null si no es eso (un grupo, un usuario sin número, otro número del mismo
     * Imagina Whats). Lo usan el aviso (webhook) y `RecoverMissedInbound` (0.77.0).
     *
     * @param  array<string, mixed>  $payload  el `Message` de Imagina Whats
     */
    public static function inboundFrom(array $payload, ?ChannelAccount $account, ?CarbonImmutable $at = null): ?InboundMessage
    {
        $id = is_scalar($payload['id'] ?? null) ? (string) $payload['id'] : '';
        $from = self::phone($payload['from'] ?? null);
        $at ??= self::time($payload, ['created_at']);
        if ($from === null || $id === '' || $at === null || ($payload['direction'] ?? 'in') !== 'in' || ($account !== null && ! self::forThisNumber($payload, $account))) {
            return null;
        }

        return self::inbound($payload, $from, $id, $at);
    }

    /**
     * Lo que decía un mensaje citado, leído por la API (0.79.0, `FetchQuotedMessage`). Vacío si no es de esta persona, si
     * Imagina Whats lo tiene oculto o si no trae nada que mostrar.
     *
     * @param  array<string, mixed>  $payload  el `Message` de `GET /messages/{id}`
     * @return array{}|array{direction: 'in'|'out', type: string, text: string|null}
     */
    public static function quoted(array $payload, ?string $contactPhone): array
    {
        $direction = $payload['direction'] ?? null;
        if (! in_array($direction, ['in', 'out'], true) || ! empty($payload['locked_at']) || ($payload['channel'] ?? 'wa') !== 'wa') {
            return [];
        }
        $customer = self::phone($payload[$direction === 'in' ? 'from' : 'to'] ?? null);
        if ($customer === null || $contactPhone === null || $customer !== self::phone($contactPhone)) {
            return [];
        }
        $message = self::inbound($payload, $customer, '0', CarbonImmutable::now());
        $text = trim((string) ($message->text ?? ''));

        return $text === '' && $message->type === 'text' ? [] : ['direction' => $direction, 'type' => $message->type, 'text' => $text === '' ? null : mb_substr($text, 0, 400)];
    }

    /** @param array<string, mixed> $payload */
    private static function inbound(array $payload, string $from, string $id, CarbonImmutable $at): InboundMessage
    {
        // El adjunto (0.22.1, `ImaginaWhatsMedia::attachment`): con los nombres de campo que se han visto y, si todavía no
        // trae URL ni MIME, por el tipo del mensaje; `StoreInboundMedia` pide la URL por la API si hace falta.
        $attachment = ImaginaWhatsMedia::attachment($payload);
        $body = is_string($payload['body'] ?? null) && trim($payload['body']) !== '' ? $payload['body'] : null;
        $mime = $attachment['mime'] ?? null;
        // Ubicación y tarjeta de contacto (0.10.2): la API de envío usa `location {latitude, longitude, name, address}` y
        // `contact {name, phones}`; el webhook de entrada no las documenta, así que se leen si llegan con esa forma
        // [verificar] con un mensaje real.
        $location = $attachment === null ? SharedContent::location($payload['location'] ?? null) : null;
        $contacts = $attachment === null && $location === null && in_array($payload['type'] ?? null, ['contact', 'contacts', 'contact_card', 'vcard'], true)
            ? SharedContent::contacts($payload['contact'] ?? $payload['contacts'] ?? null) : null;
        $type = $location !== null ? 'location' : ($contacts !== null ? 'contacts' : ($attachment === null ? 'text' : match (true) {
            str_starts_with((string) $mime, 'image/') => ($mime === 'image/webp' || $attachment['kind'] === 'sticker' ? 'sticker' : 'image'),
            str_starts_with((string) $mime, 'audio/') => 'audio',
            str_starts_with((string) $mime, 'video/') => 'video',
            default => $attachment['kind'] ?? 'document',
        }));
        // La transcripción de una nota de voz que trae Imagina Whats queda aparte del texto (0.16.0): la bandeja la muestra
        // plegada bajo el reproductor y el agente la lee como nota de voz, sin volver a transcribirla.
        $transcript = $attachment['transcript'] ?? null;
        $replyTo = $payload['reply_to'] ?? null;
        $replyTo = is_array($replyTo) ? ($replyTo['id'] ?? null) : $replyTo;

        return new InboundMessage(
            from: $from,
            providerMessageId: $id,
            type: $type,
            at: $at,
            text: $body,
            contextMessageId: is_scalar($replyTo) ? (string) $replyTo : null,
            profileName: self::senderName($payload),
            // Sin URL todavía: el ID del mensaje, para pedirla por la API (`GET /messages/{id}`).
            mediaId: $attachment !== null && ($attachment['url'] ?? null) === null ? $id : null,
            mediaMime: $mime,
            caption: $attachment !== null ? $body : null,
            mediaUrl: $attachment['url'] ?? null,
            location: $location,
            contacts: $contacts,
            transcript: $type === 'audio' ? $transcript : null,
            mediaName: $type === 'document' ? ($attachment['name'] ?? null) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private static function time(array $payload, array $keys): ?CarbonImmutable
    {
        foreach ($keys as $key) {
            if (is_string($payload[$key] ?? null) && $payload[$key] !== '') {
                try {
                    return CarbonImmutable::parse($payload[$key])->utc();
                } catch (Throwable) {
                }
            }
        }

        return null;
    }
}
