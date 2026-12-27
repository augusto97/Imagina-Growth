<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Understanding\Actions\DescribeInboundMedia;
use App\Domain\Inbox\Understanding\Actions\TranscribeVoiceNote;
use App\Domain\Inbox\Understanding\MediaNotUnderstood;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Escucha y ve (0.16.0, inteligencia.md §6.13): con el archivo ya guardado (`StoreInboundMedia`), transcribe la nota de
 * voz (`TranscribeVoiceNote`) o describe la foto o el PDF (`DescribeInboundMedia`) en la cola `ai:live`. Solo lleva IDs.
 *
 * El cupo diario del espacio de trabajo (`igr-ai.media.daily_limit`) se reserva en el primer intento; un fallo pasajero
 * (el servicio cargando el modelo, el proveedor caído) se reintenta a los 15 y 45 s; lo demás queda `failed` con el motivo
 * y la bandeja ofrece «Transcribir» o «Volver a mirar» (`POST inbox/attachments/{id}/understand`).
 */
final class UnderstandInboundMedia implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @var list<int> */
    public const BACKOFF = [15, 45];

    public int $tries = 3;

    public int $timeout = 180;

    public function __construct(public string $workspaceIdValue, public string $attachmentId, public string $key)
    {
        $this->onQueue('ai:live');
    }

    /**
     * Encola lo que esperaba entenderse de este adjunto (lo marcó `MediaUnderstanding::expect` al llegar). Si al bajarlo
     * resultó un tipo que no se entiende (una foto HEIC, un archivo que no es PDF), lo deja fallido.
     */
    public static function forAttachment(Message $message, MessageAttachment $attachment): void
    {
        $wanted = MediaUnderstanding::wants($attachment->kind, $attachment->mime, $message->workspace_id);
        foreach ([MediaUnderstanding::TRANSCRIPT, MediaUnderstanding::VISION] as $key) {
            if ((MediaUnderstanding::state($message, $key)['status'] ?? null) !== 'pending') {
                continue;
            }
            if ($key !== $wanted) {
                MediaUnderstanding::fail($message, $key, MediaUnderstanding::visionEnabled($message->workspace_id) || $key === MediaUnderstanding::TRANSCRIPT ? 'unsupported' : 'off');

                continue;
            }
            self::dispatch($message->workspace_id, $attachment->id, $key);
        }
    }

    /**
     * Lo que se entiende de un correo (0.96.0): su primer audio y su primera foto o PDF. Un mensaje guarda una transcripción y una descripción;
     * de los demás archivos la IA sabe el nombre (`payload.mail.files`). El logo de una firma no gasta nada (`inline`).
     */
    public static function forMail(Message $message): void
    {
        $done = [];
        foreach (MessageAttachment::query()->where('message_id', $message->id)->where('inline', false)->whereNotNull('disk_path')->orderBy('id')->get() as $file) {
            $key = MediaUnderstanding::wants($file->kind, $file->mime, $message->workspace_id);
            if ($key !== null && ! isset($done[$key])) {
                $done[$key] = true;
                if (MediaUnderstanding::expect($message, $file) !== null) {
                    self::dispatch($message->workspace_id, $file->id, $key);
                }
            }
        }
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(TranscribeVoiceNote $transcribe, DescribeInboundMedia $describe): void
    {
        $attachment = MessageAttachment::query()->find($this->attachmentId);
        $message = $attachment !== null ? Message::query()->find($attachment->message_id) : null;
        if ($attachment === null || $message === null || (MediaUnderstanding::state($message, $this->key)['status'] ?? null) !== 'pending') {
            return;
        }
        if ($this->attempts() <= 1 && ! MediaUnderstanding::reserve($message->workspace_id, $this->key)) {
            MediaUnderstanding::fail($message, $this->key, 'limit');

            return;
        }
        try {
            $this->key === MediaUnderstanding::TRANSCRIPT ? $transcribe->handle($message, $attachment) : $describe->handle($message, $attachment);
        } catch (MediaNotUnderstood $e) {
            if ($e->retryable && $this->attempts() < $this->tries) {
                $this->release(self::BACKOFF[min($this->attempts(), count(self::BACKOFF)) - 1]);

                return;
            }
            Log::info('igr.inbox.media_not_understood', ['attachment' => $this->attachmentId, 'key' => $this->key, 'reason' => $e->reason]);
            MediaUnderstanding::fail($message, $this->key, $e->reason);
        }
    }

    /** El trabajo murió (tiempo agotado, error inesperado): que la bandeja no se quede en «Transcribiendo…». */
    public function failed(?Throwable $e): void
    {
        // Sin el middleware del job: el espacio de trabajo se pone aquí (0.23.4; sin él, guardar el motivo fallaba).
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        app(CurrentWorkspace::class)->run($workspace, function (): void {
            $attachment = MessageAttachment::query()->find($this->attachmentId);
            $message = $attachment !== null ? Message::query()->find($attachment->message_id) : null;
            if ($message !== null && (MediaUnderstanding::state($message, $this->key)['status'] ?? null) === 'pending') {
                MediaUnderstanding::fail($message, $this->key, 'provider');
            }
        });
    }
}
