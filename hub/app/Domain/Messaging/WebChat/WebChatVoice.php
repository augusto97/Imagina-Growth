<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Understanding\Voice\SpeechText;
use App\Domain\Inbox\Understanding\Voice\SynthesisFailed;
use App\Domain\Inbox\Understanding\Voice\SynthesizedAudio;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesis;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesizer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * «🔊 Escuchar» en el chat de la web (0.24.0, docs/diseno/voz.md §3.4): con `voice.web = button`, cada respuesta de la IA
 * que se puede decir lleva `audio: true` en la consulta, y `GET /p/{clave}/chat/messages/{id}/audio?t=` genera el `m4a`
 * (o lo reutiliza de la caché, 24 h). Solo mensajes salientes de la IA de esa conversación; generar uno nuevo cuenta en
 * el cupo diario de voz y tiene un tope de 20 por hora por conversación. Nada suena solo: lo pide el visitante.
 */
final class WebChatVoice
{
    public const CACHE_HOURS = 24;

    public const PER_CONVERSATION_HOUR = 20;

    public function __construct(private readonly VoiceSynthesizer $synthesizer) {}

    /** ¿El negocio encendió «Escuchar» y la plataforma tiene voz? */
    public static function enabled(Workspace $workspace): bool
    {
        return VoiceSynthesis::enabled() && AgentSettings::current($workspace->id)->voiceRules()['web'] === 'button';
    }

    /** ¿Esta respuesta se puede escuchar? (no es casi todo enlaces, ni muy larga, ni vacía al quitar lo que no se dice) */
    public static function speakable(Workspace $workspace, string $text): bool
    {
        return trim($text) !== '' && ! SpeechText::for($text, $workspace)->textOnly;
    }

    /**
     * El audio de una respuesta de la IA, o el código HTTP y el motivo.
     *
     * @return array{0: int, 1: SynthesizedAudio|string}
     */
    public function audio(Workspace $workspace, Conversation $conversation, string $messagePublicId): array
    {
        if (! self::enabled($workspace)) {
            return [404, 'voice_off'];
        }
        $id = PrefixedId::decode(Message::ID_PREFIX, $messagePublicId);
        $message = $id === null ? null : Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')
            ->whereIn('status', ['sent', 'delivered', 'read'])->find($id);
        $text = $message !== null && is_string(((array) $message->payload)['text'] ?? null) ? (string) ((array) $message->payload)['text'] : '';
        if ($message === null || $text === '' || ! self::byAi($conversation, $message)) {
            return [404, 'not_found'];
        }
        $plan = SpeechText::for($text, $workspace);
        if ($plan->textOnly) {
            return [404, 'no_voice'];
        }
        $rules = AgentSettings::current($workspace->id)->voiceRules();
        $key = 'ws:'.$workspace->id.':webvoice:'.$message->id.':'.sha1($rules['voice'].'|'.$rules['speed'].'|'.$plan->spoken);
        $cached = self::fromCache(Cache::get($key));
        if ($cached !== null) {
            return [200, $cached];
        }
        $limiter = 'igr-webchat:voice:'.$conversation->id;
        if (RateLimiter::tooManyAttempts($limiter, self::PER_CONVERSATION_HOUR)) {
            return [429, 'rate_limited'];
        }
        RateLimiter::hit($limiter, 3600);
        if (! VoiceSynthesis::reserve($workspace->id)) {
            return [429, 'limit'];
        }
        try {
            $audio = $this->synthesizer->synthesize($plan->spoken, $rules['voice'], $rules['speed'], 'm4a');
        } catch (SynthesisFailed $e) {
            return [503, $e->reason];
        }
        Cache::put($key, ['bytes' => base64_encode($audio->bytes), 'mime' => $audio->mime, 'seconds' => $audio->seconds, 'voice' => $audio->voice,
            'engine' => $audio->engine, 'format' => $audio->format], now()->addHours(self::CACHE_HOURS));

        return [200, $audio];
    }

    /** ¿La escribió la IA? (el evento `message` con actor `ai` que deja cada envío del agente) */
    private static function byAi(Conversation $conversation, Message $message): bool
    {
        return ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('actor', 'ai')->get(['data'])
            ->contains(fn (ConversationEvent $e) => ($e->data['message'] ?? null) === $message->publicId());
    }

    private static function fromCache(mixed $cached): ?SynthesizedAudio
    {
        if (! is_array($cached) || ! is_string($cached['bytes'] ?? null)) {
            return null;
        }
        $bytes = base64_decode($cached['bytes'], true);

        return $bytes === false || $bytes === '' ? null : new SynthesizedAudio($bytes, (string) ($cached['mime'] ?? 'audio/mp4'), (float) ($cached['seconds'] ?? 0),
            (string) ($cached['voice'] ?? ''), (string) ($cached['engine'] ?? ''), (string) ($cached['format'] ?? 'm4a'));
    }
}
