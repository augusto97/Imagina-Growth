<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Actions;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Understanding\MediaNotUnderstood;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Inbox\Understanding\Transcription\VoiceTranscriber;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Storage;

/**
 * Transcribe la nota de voz que mandó el cliente (0.16.0, inteligencia.md §6.13) con el proveedor elegido en Plataforma →
 * Ajustes → IA (`VoiceTranscriber`: el servicio de ML local o una API compatible con OpenAI) y la guarda cifrada en
 * `payload.transcript`. Si es el último mensaje del chat, vuelve a clasificar la intención con lo que dijo (una baja leída
 * de una transcripción nunca revoca sola: queda para que la revise una persona).
 *
 * Lanza `MediaNotUnderstood` con el motivo; quien llama decide si se reintenta.
 */
final class TranscribeVoiceNote
{
    public function __construct(private readonly VoiceTranscriber $transcriber) {}

    public function handle(Message $message, MessageAttachment $attachment): void
    {
        if (MediaUnderstanding::transcriptionProvider() === 'off') {
            throw new MediaNotUnderstood('off');
        }
        $path = $attachment->getAttribute('disk_path');
        $bytes = is_string($path) ? Storage::disk(InboxMedia::DISK)->get($path) : null;
        if (! is_string($bytes) || $bytes === '') {
            throw new MediaNotUnderstood('download');
        }
        if (strlen($bytes) > (int) config('igr-ai.media.max_audio_bytes', 16 * 1024 * 1024)) {
            throw new MediaNotUnderstood('too_large');
        }
        $transcript = $this->transcriber->transcribe(
            $bytes,
            InboxMedia::bare($attachment->mime) ?: 'audio/ogg',
            (string) config('igr-ai.media.transcription.language', 'es'),
            max(10, (int) config('igr-ai.media.max_audio_seconds', 300)),
        );
        MediaUnderstanding::record($message, MediaUnderstanding::TRANSCRIPT, $transcript->toPayload());
        if (ErasedFile::gone((array) $message->payload)) {
            return; // la borraron mientras se transcribía (0.88.0)
        }

        $latest = Message::query()->where('conversation_id', $message->conversation_id)->where('direction', 'in')->max('id');
        if ($message->conversation_id !== null && $latest === $message->id && $message->contact_id !== null) {
            app(ClassifyInboundMessage::class)->handle(new InboundMessageReceived(
                $message->workspace_id, $message->id, $message->conversation_id, $message->contact_id, false,
            ));
        }
    }
}
