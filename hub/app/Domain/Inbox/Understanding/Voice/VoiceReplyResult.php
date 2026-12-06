<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use App\Domain\Inbox\Media\InboxMedia;

/**
 * Lo que salió de preparar la nota de voz de una respuesta (`VoiceReply::prepare`, 0.24.0):
 *
 * - `voice`: hay audio guardado (`path`) para mandarlo; `plan->writtenToo` dice si después va también el texto.
 * - `text`: la respuesta va por escrito por decisión (`reason`: lo de `SpeechPlan::$reasons` o `no_audio` si el número no
 *   manda audio). No se avisa en la bandeja: así debía salir.
 * - `failed`: la voz no se pudo generar (`reason` de `SynthesisFailed::REASONS`); sale el texto y el mensaje guarda
 *   `payload.voice_failed`.
 */
final readonly class VoiceReplyResult
{
    public const NAME = 'nota-de-voz';

    private function __construct(
        public string $status,
        public ?SpeechPlan $plan = null,
        public ?string $reason = null,
        public ?string $path = null,
        public ?string $mime = null,
        public float $seconds = 0.0,
        public ?string $voice = null,
        public ?string $format = null,
        public int $size = 0,
    ) {}

    public static function voice(SpeechPlan $plan, string $path, SynthesizedAudio $audio): self
    {
        return new self('voice', $plan, null, $path, InboxMedia::bare($audio->mime), $audio->seconds, $audio->voice, $audio->format, strlen($audio->bytes));
    }

    public static function text(string $reason, ?SpeechPlan $plan = null): self
    {
        return new self('text', $plan, $reason);
    }

    public static function failed(string $reason, ?SpeechPlan $plan = null): self
    {
        return new self('failed', $plan, in_array($reason, SynthesisFailed::REASONS, true) ? $reason : 'error');
    }

    public function hasAudio(): bool
    {
        return $this->status === 'voice' && $this->path !== null;
    }

    /** Además del audio, ¿sale el texto? (sin audio, siempre). */
    public function writtenToo(): bool
    {
        return ! $this->hasAudio() || $this->plan === null || $this->plan->writtenToo;
    }

    public function fileName(): string
    {
        return self::NAME.InboxMedia::extension($this->mime);
    }

    /**
     * El archivo para el despachador (`OutboundMessage.context.media`): WhatsApp lo muestra como nota de voz si va en
     * OGG/Opus con `voice`.
     *
     * @return array{type: string, url: string, filename: string, voice?: bool}|null
     */
    public function media(): ?array
    {
        if (! $this->hasAudio() || $this->path === null) {
            return null;
        }

        return ['type' => 'audio', 'url' => InboxMedia::publicUrl($this->path, $this->fileName()), 'filename' => $this->fileName()]
            + ($this->format === 'ogg_opus' ? ['voice' => true] : []);
    }

    /**
     * `payload.voice` del mensaje: lo escrito, lo dicho, la voz y la duración (docs/diseno/voz.md §3.3).
     *
     * @return array{text: string, spoken: string, voice: string|null, seconds: float}|null
     */
    public function payload(string $reply): ?array
    {
        return $this->hasAudio() && $this->plan !== null
            ? ['text' => $reply, 'spoken' => $this->plan->spoken, 'voice' => $this->voice, 'seconds' => round($this->seconds, 2)]
            : null;
    }
}
