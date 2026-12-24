<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Understanding\Vision\MediaVision;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Escucha y ve (0.16.0, inteligencia.md §6.13): **la** regla de qué se entiende de lo que manda el cliente y dónde queda.
 *
 * - Una nota de voz o un audio se transcribe (`payload.transcript`: `status`, `text`, `language`, `duration`,
 *   `provider`, `model`, `reason`, `at`). Imagina Whats ya trae la suya (`provider = imagina_whats`): no se repite.
 * - Una foto o un PDF se describe con la visión de Claude (`payload.vision`: `status`, `kind`, `description`, `receipt`
 *   con lo visible de un comprobante, `reason`, `at`).
 *
 * Todo va dentro de `messages.payload`, cifrado como el resto del mensaje: se borra, se exporta y se archiva con él.
 * El estado empieza en `pending` al llegar el mensaje (`expect`), así la bandeja dice «Transcribiendo…» y el agente
 * espera (`waitingIn`) hasta `igr-ai.media.wait_seconds`; termina en `done` o `failed` con el motivo (`REASONS`).
 * `SharedContent::describe()` lo convierte en el texto que leen el agente, el clasificador y la memoria.
 */
final class MediaUnderstanding
{
    public const TRANSCRIPT = 'transcript';

    public const VISION = 'vision';

    /** Por qué no se entendió: el archivo no bajó, es muy largo o pesado, se llegó al tope del día, el servicio no respondió… */
    public const REASONS = ['download', 'too_long', 'too_large', 'limit', 'unavailable', 'provider', 'empty', 'unsupported', 'off'];

    /** Lo que no tiene sentido volver a intentar desde la bandeja. */
    public const FINAL_REASONS = ['too_long', 'too_large', 'unsupported'];

    public const VISION_IMAGES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public const KINDS = ['product_photo', 'payment_receipt', 'screenshot', 'document', 'other'];

    public static function transcriptionProvider(): string
    {
        $provider = (string) config('igr-ai.media.transcription.provider', 'off');

        return in_array($provider, ['local', 'api'], true) ? $provider : 'off';
    }

    /**
     * Si la IA mira fotos y PDF: con la IA de la plataforma o, desde la 0.70.0, con la clave del negocio si su función
     * `media_vision` va con ella (`workspaceId`; sin él, solo cuenta la de la plataforma).
     */
    public static function visionEnabled(?string $workspaceId = null): bool
    {
        if (! (bool) config('igr-ai.media.vision', true)) {
            return false;
        }
        if (AiAccess::platformPays()) {
            return true;
        }

        return $workspaceId !== null && app(AiRouter::class)->route($workspaceId, MediaVision::FEATURE)?->own === true;
    }

    /** ¿Qué se entiende de este adjunto con los ajustes de ahora? */
    public static function wants(string $kind, ?string $mime, ?string $workspaceId = null): ?string
    {
        $mime = InboxMedia::bare($mime);
        if ($kind === 'audio' && self::transcriptionProvider() !== 'off') {
            return self::TRANSCRIPT;
        }
        if (! self::visionEnabled($workspaceId)) {
            return null;
        }
        // Un sticker no dice nada que sirva para atender; una imagen sin tipo conocido se intenta (el tipo real sale al bajarla).
        if ($kind === 'image' && ($mime === '' || in_array($mime, self::VISION_IMAGES, true))) {
            return self::VISION;
        }

        return $kind === 'document' && $mime === 'application/pdf' ? self::VISION : null;
    }

    /**
     * Al llegar el mensaje (OnInboundMessage): deja `pending` lo que se va a entender, para que el agente espere y la
     * bandeja lo diga. Una transcripción que trajo el proveedor no se toca.
     */
    public static function expect(Message $message, MessageAttachment $attachment): ?string
    {
        $key = self::wants($attachment->kind, $attachment->mime, $message->workspace_id);
        $payload = (array) $message->payload;
        if ($key === null || is_array($payload[$key] ?? null)) {
            return null;
        }
        self::record($message, $key, ['status' => 'pending'], broadcast: false);

        return $key;
    }

    /**
     * Guarda el resultado dentro del payload cifrado del mensaje, releyéndolo con candado: el webhook puede estar
     * escribiendo la reacción del cliente en el mismo mensaje. Si mientras tanto lo borraron (0.88.0), no se guarda nada.
     *
     * @param  array<string, mixed>  $data
     */
    public static function record(Message $message, string $key, array $data, bool $broadcast = true): Message
    {
        $fresh = DB::transaction(function () use ($message, $key, $data): Message {
            $row = Message::query()->whereKey($message->id)->lockForUpdate()->first() ?? $message;
            $payload = (array) $row->payload;
            if (ErasedFile::gone($payload)) {
                return $row;
            }
            $payload[$key] = array_filter([...$data, 'at' => now()->toIso8601String()], fn ($v) => $v !== null && $v !== '');
            $row->forceFill(['payload' => $payload])->save();

            return $row;
        });
        $message->setRawAttributes($fresh->getAttributes(), true);
        if ($broadcast && $fresh->conversation_id !== null && ($conversation = Conversation::query()->find($fresh->conversation_id)) !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'media', $conversation->assignee_id));
        }

        return $message;
    }

    /** @param string $reason una de `REASONS` */
    public static function fail(Message $message, string $key, string $reason): Message
    {
        return self::record($message, $key, ['status' => 'failed', 'reason' => in_array($reason, self::REASONS, true) ? $reason : 'provider']);
    }

    /** @return array<string, mixed>|null */
    public static function state(Message $message, string $key): ?array
    {
        $value = ((array) $message->payload)[$key] ?? null;

        return is_array($value) ? $value : null;
    }

    public static function pending(Message $message): bool
    {
        foreach ([self::TRANSCRIPT, self::VISION] as $key) {
            if ((self::state($message, $key)['status'] ?? null) === 'pending') {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿El agente debe esperar? Algún mensaje del cliente de los últimos `wait_seconds` (hasta el que va a atender) sigue
     * transcribiéndose o describiéndose. Pasado ese tiempo responde con lo que haya (y, si no entendió nada, aplica
     * `handoff_rules.unreadable_media`).
     */
    public static function waitingIn(Conversation $conversation, Message $latest): bool
    {
        $wait = max(0, (int) config('igr-ai.media.wait_seconds', 60));
        if ($wait === 0) {
            return false;
        }

        return Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')
            ->where('id', '<=', $latest->id)->where('created_at', '>=', now()->subSeconds($wait))
            ->orderByDesc('id')->limit(10)->get()->contains(fn (Message $m) => self::pending($m));
    }

    /**
     * Lo que mandó el cliente y no se pudo entender (sin texto ni transcripción ni descripción): `audio`, `image` o
     * `document`. El agente lo usa para pedir que lo escriba o pasar el chat (`handoff_rules.unreadable_media`).
     */
    public static function unreadable(Message $message): ?string
    {
        $payload = (array) $message->payload;
        $type = (string) ($payload['type'] ?? '');
        if (! in_array($type, ['audio', 'image', 'document', 'video'], true) || trim((string) ($payload['text'] ?? '')) !== '' || is_array($payload['erased'] ?? null)) {
            return null;
        }
        $key = $type === 'audio' ? self::TRANSCRIPT : self::VISION;
        $state = self::state($message, $key);
        if (($state['status'] ?? null) === 'done' && trim((string) ($state['text'] ?? $state['description'] ?? '')) !== '') {
            return null;
        }

        return $type === 'video' ? 'image' : $type;
    }

    /**
     * ¿Hay un comprobante de pago entre estos mensajes? (el agente nunca lo confirma).
     *
     * @param  iterable<Message>  $messages
     */
    public static function hasReceipt(iterable $messages): bool
    {
        foreach ($messages as $m) {
            $vision = self::state($m, self::VISION);
            if (($vision['status'] ?? null) === 'done' && ($vision['kind'] ?? null) === 'payment_receipt') {
                return true;
            }
        }

        return false;
    }

    /**
     * Tope diario por espacio de trabajo de cada cosa (`igr-ai.media.daily_limit`, 0 = sin tope). Cuenta al reservar: un
     * intento fallido también gasta el cupo (protege el servicio y la cuenta de la API).
     */
    public static function reserve(string $workspaceId, string $key): bool
    {
        $limit = (int) config('igr-ai.media.daily_limit', 300);
        if ($limit <= 0) {
            return true;
        }
        $counter = 'ws:'.$workspaceId.':media:'.$key.':'.now()->format('Ymd');
        Cache::add($counter, 0, now()->addDays(2));

        return (int) Cache::increment($counter) <= $limit;
    }

    /** Cuántas se usaron hoy (para la revisión de la instalación y las pruebas). */
    public static function usedToday(string $workspaceId, string $key): int
    {
        return (int) Cache::get('ws:'.$workspaceId.':media:'.$key.':'.now()->format('Ymd'), 0);
    }
}
