<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Net\SafeHttp;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Descarga el archivo que mandó el cliente (foto, audio, video, documento) apenas llega, para verlo dentro del chat
 * (0.9.0): Imagina Whats, Messenger e Instagram dan una URL que caduca (`payload.media.url`, revisada con `SafeHttp`);
 * WhatsApp oficial da el ID del archivo, que se cambia por su URL con el token del número. Hasta 16 MB y solo tipos de
 * archivo comunes (`InboxMedia::storable`). Si no se puede, el chat sigue diciendo qué tipo de archivo llegó. Un archivo
 * más pesado ni se descarga (0.10.2): se mira en la app del canal; WhatsApp dice el tamaño antes (`file_size`) y en las
 * demás descargas se corta apenas el encabezado `Content-Length` pasa del tope.
 */
final class StoreInboundMedia implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    /** La última descarga se cortó por pesada (para decir el motivo). */
    private bool $tooLarge = false;

    public function __construct(public string $workspaceIdValue, public string $attachmentId)
    {
        $this->onQueue('default');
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(): void
    {
        $attachment = MessageAttachment::query()->find($this->attachmentId);
        $message = $attachment !== null ? Message::query()->find($attachment->message_id) : null;
        if ($attachment === null || $message === null || $attachment->getAttribute('disk_path') !== null) {
            return;
        }
        $account = $message->channel_account_id !== null ? ChannelAccount::query()->find($message->channel_account_id) : null;
        $media = (array) (((array) $message->payload)['media'] ?? []);
        $response = $this->download($account, $media, $attachment->provider_media_id);
        if ($response === null) {
            $this->notUnderstood($message, $this->tooLarge ? 'too_large' : 'download');

            return;
        }
        $mime = InboxMedia::bare($response->header('Content-Type') ?: (string) ($attachment->mime ?? ''));
        $bytes = $response->body();
        if (! InboxMedia::storable($mime) || strlen($bytes) === 0 || strlen($bytes) > InboxMedia::MAX_BYTES) {
            $this->notUnderstood($message, strlen($bytes) > InboxMedia::MAX_BYTES ? 'too_large' : (strlen($bytes) === 0 ? 'download' : 'unsupported'));

            return;
        }
        $attachment->forceFill(['disk_path' => InboxMedia::putInbound($message->workspace_id, $bytes, $mime), 'size' => strlen($bytes), 'mime' => $mime])->save();
        $conversation = $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id) : null;
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'media', $conversation->assignee_id));
        }
        // Escucha y ve (0.16.0): con el archivo guardado, la transcripción o la descripción va por la cola `ai`.
        UnderstandInboundMedia::forAttachment($message, $attachment);
    }

    /** El archivo no se pudo bajar: lo que esperaba entenderse queda fallido con el motivo (la bandeja ofrece reintentar). */
    private function notUnderstood(Message $message, string $reason): void
    {
        foreach ([MediaUnderstanding::TRANSCRIPT, MediaUnderstanding::VISION] as $key) {
            if ((MediaUnderstanding::state($message, $key)['status'] ?? null) === 'pending') {
                MediaUnderstanding::fail($message, $key, $reason);
            }
        }
    }

    /** Corta la descarga si el proveedor anuncia un archivo de más del tope (Guzzle `on_headers`). */
    private static function sizeGuard(ResponseInterface $response): void
    {
        if ((int) $response->getHeaderLine('Content-Length') > InboxMedia::MAX_BYTES) {
            throw new RuntimeException('too_large');
        }
    }

    /** @param array<string, mixed> $media */
    private function download(?ChannelAccount $account, array $media, ?string $mediaId): ?Response
    {
        $this->tooLarge = false;
        try {
            if (is_string($media['url'] ?? null) && $media['url'] !== '') {
                $response = SafeHttp::for($media['url'])->withOptions(['on_headers' => self::sizeGuard(...)])->timeout(30)->get($media['url']);

                return $response->successful() ? $response : null;
            }
            if ($mediaId === null || $account === null || $account->provider !== 'meta_cloud' || ($token = $account->credential('access_token')) === null) {
                return null;
            }
            $base = rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/';
            $info = Http::withToken($token)->timeout(15)->acceptJson()->get($base.rawurlencode($mediaId));
            $url = $info->json('url');
            $this->tooLarge = (int) $info->json('file_size', 0) > InboxMedia::MAX_BYTES;
            if (! $info->successful() || ! is_string($url) || ! str_starts_with($url, 'https://') || $this->tooLarge) {
                return null;
            }
            $response = Http::withToken($token)->withOptions(['on_headers' => self::sizeGuard(...)])->timeout(30)->get($url);

            return $response->successful() ? $response : null;
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $this->tooLarge = $this->tooLarge || $cause->getMessage() === 'too_large';
            }
            Log::info('igr.inbox.media_download_failed', ['attachment' => $this->attachmentId, 'error' => class_basename($e)]);

            return null;
        }
    }
}
