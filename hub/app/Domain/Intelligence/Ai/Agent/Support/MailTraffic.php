<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Cuándo la IA no le contesta a un correo aunque esté prendida (0.96.0, docs/diseno/correo-que-entra.md §4.3). Lo que manda una máquina ya no llega al
 * chat (`MailKind`), pero una que no se anuncia como tal sí: dos que se contestan solas no paran nunca y a la que manda le cuesta la entrega de
 * todo su correo.
 *
 * - **Ida y vuelta** (`LOOP`): repite lo que ya había escrito después de que la IA le contestara, o respondió a la IA en segundos.
 * - **Tope** (`rate_limit`): tantas respuestas por hora y por día **a esa persona**, sumando todos sus hilos: una máquina abre uno nuevo con cada
 *   asunto.
 *
 * Con cualquiera de los dos el chat le queda a una persona, sin escribirle nada más. Al preparar borradores, solo deja de prepararlos.
 */
final class MailTraffic
{
    public const LOOP = 'mail_loop';

    public const LIMIT = 'rate_limit';

    /** Desde cuántas letras un texto repetido ya no es casualidad («Gracias», «Ok»). */
    private const SAME_FROM = 40;

    private const LOOK_BACK = 10;

    /** Cuánto espera la IA antes de leerlo, en segundos: si llega otro mientras tanto, contesta los dos juntos. 0 en un chat. */
    public static function wait(Message $message): int
    {
        if ($message->channel !== Channel::Email) {
            return 0;
        }
        $payload = (array) $message->payload;
        $long = mb_strlen((string) ($payload['text'] ?? '')) > self::rule('long_letters', 1500) || count((array) ($payload['mail']['files'] ?? [])) > 1;

        return $long ? self::rule('long_wait_seconds', 300) : self::rule('wait_seconds', 90);
    }

    /** Por qué no se le contesta, o null si se puede. */
    public static function stops(Conversation $chat, Message $inbound): ?string
    {
        return match (true) {
            self::loops($chat, $inbound) => self::LOOP,
            self::replies($chat, now()->subHour()) >= self::rule('per_hour', 4), self::replies($chat, now()->subDay()) >= self::rule('per_day', 12) => self::LIMIT,
            default => null,
        };
    }

    private static function loops(Conversation $chat, Message $inbound): bool
    {
        $payload = (array) $inbound->payload;
        $answered = is_string($payload['mail']['answers'] ?? null) ? Message::query()->find($payload['mail']['answers']) : null;
        if ($answered !== null && $inbound->created_at !== null && self::byAi($answered)) {
            $took = ($answered->sent_at ?? $answered->created_at)?->diffInSeconds($inbound->created_at, false);
            if ($took !== null && $took < self::rule('echo_seconds', 30)) {
                return true;
            }
        }
        $text = self::plain($payload['text'] ?? null);
        if (mb_strlen($text) < self::SAME_FROM) {
            return false;
        }
        $before = Message::query()->whereIn('conversation_id', self::chats($chat))->where('direction', 'in')->where('id', '<', $inbound->id)
            ->where('created_at', '>=', now()->subWeek())->orderByDesc('id')->limit(self::LOOK_BACK)->get();
        $same = $before->filter(fn (Message $m): bool => self::plain(((array) $m->payload)['text'] ?? null) === $text)->last();

        // Mandarlo otra vez porque nadie contestó es de una persona.
        return $same !== null && $same->created_at !== null && self::replies($chat, $same->created_at, sent: true) > 0;
    }

    /** Lo que la IA ya le contestó, o también le dejó listo, en todos sus hilos de correo. */
    private static function replies(Conversation $chat, CarbonInterface $since, bool $sent = false): int
    {
        return AgentTurn::query()->whereIn('conversation_id', self::chats($chat))->where('is_test', false)->where('created_at', '>=', $since)
            ->where(fn (Builder $q) => $q->whereNotNull('reply_message_id')->when(! $sent, fn (Builder $w) => $w->orWhere('status', 'suggested')))->count();
    }

    /** @return Builder<Conversation> */
    private static function chats(Conversation $chat): Builder
    {
        return Conversation::query()->select('id')->where('thread_key', '!=', '')
            ->where(fn (Builder $q) => $q->whereKey($chat->id)->when($chat->contact_id !== null, fn (Builder $w) => $w->orWhere('contact_id', $chat->contact_id)));
    }

    private static function byAi(Message $message): bool
    {
        return ConversationEvent::query()->where('conversation_id', $message->conversation_id)->where('message_id', $message->publicId())->where('actor', 'ai')->exists();
    }

    /** Lo escrito sin números, tildes ni signos: un consecutivo o una fecha no lo vuelven otro correo. */
    private static function plain(mixed $text): string
    {
        return is_string($text) ? trim((string) preg_replace('/[^a-z]+/', ' ', Str::lower(Str::ascii($text)))) : '';
    }

    private static function rule(string $key, int $default): int
    {
        return max(0, (int) config('igr-ai.agent.mail.'.$key, $default));
    }
}
