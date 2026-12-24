<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsMedia;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\ResponseCap;
use App\Support\Net\SafeHttp;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Descarga el archivo que mandó el cliente (foto, audio, video, documento) apenas llega, para verlo dentro del chat
 * (0.9.0), y desde la 0.79.0 también el que el equipo envía desde la app del celular y los del historial copiado al conectar: Imagina Whats, Messenger e Instagram dan una URL que caduca (`payload.media.url`, revisada con `SafeHttp`);
 * WhatsApp oficial da el ID del archivo, que se cambia por su URL con el token del número. Imagina Whats (0.22.1) va por
 * `ImaginaWhatsMedia`: sigue redirecciones revisadas, pide una URL nueva por la API si la del webhook no sirve o no vino
 * y, si el archivo aún no está, el job se reintenta (`backoff`). El tipo del archivo lo dice `InboxMedia::detect`
 * (el encabezado, el contenido o lo que avisó el proveedor si el servidor responde un tipo genérico). Hasta 16 MB y solo tipos de
 * archivo comunes (`InboxMedia::storable`). Si no se puede, el chat sigue diciendo qué tipo de archivo llegó. Un archivo
 * más pesado ni se descarga (0.10.2): se mira en la app del canal; WhatsApp dice el tamaño antes (`file_size`) y en las
 * demás descargas se corta apenas el encabezado `Content-Length` pasa del tope.
 */
final class StoreInboundMedia implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Lo que se compartió en Instagram o Messenger (0.71.1): una publicación, un reel, una historia o un tipo nuevo de Meta
     * con su URL. Se intenta bajar para verlo en el chat, pero solo se guarda si es una foto o un video; si no (una página,
     * un enlace que caducó), el adjunto se quita sin marcar error y el chat muestra el enlace.
     */
    public const SHARED = ['share', 'story_mention', 'story_reply', 'other'];

    public int $tries = 5;

    public int $timeout = 90;

    /** La última descarga se cortó por pesada (para decir el motivo). */
    private bool $tooLarge = false;

    /** La última descarga falló por algo pasajero (el archivo aún no está, sin conexión, error del servidor). */
    private bool $retry = false;

    /**
     * Por qué falló la última descarga (0.23.4, `InboxMedia::recordProblem`): el código, el HTTP y el servidor.
     *
     * @var array{code: string, status?: int, host?: string}|null
     */
    private ?array $problem = null;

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

    /**
     * Unos 8 minutos en total: Imagina Whats puede tardar en bajar el archivo de WhatsApp y su URL dura 30.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 45, 120, 300];
    }

    public function handle(): void
    {
        $attachment = MessageAttachment::query()->find($this->attachmentId);
        $message = $attachment !== null ? Message::query()->find($attachment->message_id) : null;
        if ($attachment === null || $message === null || $attachment->getAttribute('disk_path') !== null) {
            return;
        }
        $account = $message->channel_account_id !== null ? ChannelAccount::query()->find($message->channel_account_id) : null;
        $payload = (array) $message->payload;
        if (ErasedFile::gone($payload)) {
            return; // lo eliminaron antes de bajarlo
        }
        $media = (array) ($payload['media'] ?? []);
        $response = $this->download($account, $media, $attachment->provider_media_id, $message);
        if ($response === null) {
            // Imagina Whats avisa a veces antes de tener el archivo, o su servidor no respondió: se intenta otra vez.
            if ($this->retry && ! $this->tooLarge && $this->attempts() < $this->tries) {
                $this->release($this->backoff()[$this->attempts() - 1] ?? 300);

                return;
            }
            if (self::shared($attachment)) {
                $this->dropShared($attachment, $message);

                return;
            }
            InboxMedia::recordProblem($message, $this->tooLarge ? ['code' => 'too_large'] : ($this->problem ?? ['code' => 'download']));
            $this->notUnderstood($message, $this->tooLarge ? 'too_large' : 'download');

            return;
        }
        $bytes = $response->body();
        $mime = InboxMedia::detect($response->header('Content-Type'), $attachment->mime, $bytes);
        if (self::shared($attachment) && (! self::viewable($mime) || ! InboxMedia::storable($mime) || strlen($bytes) === 0 || strlen($bytes) > InboxMedia::MAX_BYTES)) {
            $this->dropShared($attachment, $message);

            return;
        }
        if (! InboxMedia::storable($mime) || strlen($bytes) === 0 || strlen($bytes) > InboxMedia::MAX_BYTES) {
            $reason = strlen($bytes) > InboxMedia::MAX_BYTES ? 'too_large' : (strlen($bytes) === 0 ? 'download' : 'unsupported');
            InboxMedia::recordProblem($message, ['code' => $reason === 'download' ? 'empty' : $reason]);
            $this->notUnderstood($message, $reason);

            return;
        }
        $path = InboxMedia::putInbound($message->workspace_id, $bytes, $mime);
        // Si lo borraron mientras bajaba (el equipo o quien lo mandó), no queda una copia suelta en el disco (0.88.0).
        if (MessageAttachment::query()->whereKey($attachment->id)->whereNull('disk_path')->update(['disk_path' => $path, 'size' => strlen($bytes), 'mime' => $mime]) === 0) {
            Storage::disk(InboxMedia::DISK)->delete($path);

            return;
        }
        $attachment->refresh();
        InboxMedia::recordProblem($message, null);
        $conversation = $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id) : null;
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'media', $conversation->assignee_id));
        }
        // Escucha y ve (0.16.0): con el archivo guardado, la transcripción o la descripción va por la cola `ai:live`.
        UnderstandInboundMedia::forAttachment($message, $attachment);
    }

    /**
     * El job se cayó o lo cortó el tiempo (0.23.4): el chat no se queda esperando para siempre («La IA está mirando el
     * archivo…»). El archivo queda sin bajar con el motivo y la bandeja ofrece intentarlo otra vez.
     */
    public function failed(?Throwable $e = null): void
    {
        // `failed()` corre sin el middleware del job: el espacio de trabajo se pone aquí (sin él, las consultas fallan).
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        app(CurrentWorkspace::class)->run($workspace, function () use ($e): void {
            $attachment = MessageAttachment::query()->find($this->attachmentId);
            $message = $attachment !== null ? Message::query()->find($attachment->message_id) : null;
            if ($attachment === null || $message === null || $attachment->getAttribute('disk_path') !== null) {
                return;
            }
            Log::warning('igr.inbox.media_store_failed', ['attachment' => $this->attachmentId, 'error' => $e !== null ? class_basename($e) : null]);
            if (self::shared($attachment)) {
                $this->dropShared($attachment, $message);

                return;
            }
            InboxMedia::recordProblem($message, ['code' => 'crashed']);
            $this->notUnderstood($message, 'download');
        });
    }

    private static function shared(MessageAttachment $attachment): bool
    {
        return in_array($attachment->kind, self::SHARED, true);
    }

    /** Lo compartido solo se muestra dentro del chat si es una foto o un video. */
    private static function viewable(string $mime): bool
    {
        return str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/');
    }

    /**
     * Lo compartido que no es una foto ni un video (o que ya no se pudo bajar): se quita el adjunto, sin error, y el chat
     * vuelve a mostrar el enlace («Ver publicación», «Ver historia»).
     */
    private function dropShared(MessageAttachment $attachment, Message $message): void
    {
        $attachment->delete();
        InboxMedia::recordProblem($message, null);
        $this->notUnderstood($message, 'unsupported');
        $conversation = $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id) : null;
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'media', $conversation->assignee_id));
        }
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

    /**
     * Corta la descarga si el proveedor anuncia un archivo de más del tope (Guzzle `on_headers`). Lo que no anuncia su
     * tamaño lo corta `ResponseCap` mientras llega (0.67.0).
     */
    private static function sizeGuard(ResponseInterface $response): void
    {
        if ((int) $response->getHeaderLine('Content-Length') > InboxMedia::MAX_BYTES) {
            throw new RuntimeException('too_large');
        }
    }

    /** @param array<string, mixed> $media */
    private function download(?ChannelAccount $account, array $media, ?string $mediaId, Message $message): ?Response
    {
        $this->tooLarge = false;
        $this->retry = false;
        $this->problem = null;
        try {
            // Imagina Whats (0.22.1): la URL del webhook o, si no sirve, una nueva por la API (`ImaginaWhatsMedia`).
            if ($account !== null && $account->provider === 'imagina_whats') {
                $download = ImaginaWhatsMedia::fetch($account, is_string($media['url'] ?? null) ? $media['url'] : null,
                    $message->provider_message_id !== null ? (string) $message->provider_message_id : null, self::sizeGuard(...));
                $this->retry = $download->retry;
                $this->problem = $download->problemData();

                return $download->response;
            }
            if (is_string($media['url'] ?? null) && $media['url'] !== '') {
                $response = SafeHttp::for($media['url'], maxBytes: InboxMedia::MAX_BYTES)->withOptions(['on_headers' => self::sizeGuard(...)])->timeout(30)->get($media['url']);
                $this->problem = $response->successful() ? null : ['code' => 'http', 'status' => $response->status()];

                return $response->successful() ? $response : null;
            }
            if ($mediaId === null || $account === null || $account->provider !== 'meta_cloud' || ($token = $account->credential('access_token')) === null) {
                return null;
            }
            $base = rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/';
            $info = Http::withToken($token)->timeout(15)->acceptJson()->get($base.rawurlencode($mediaId));
            $url = $info->json('url');
            $this->tooLarge = (int) $info->json('file_size', 0) > InboxMedia::MAX_BYTES;
            if (! $info->successful()) {
                $this->metaFailed($info, asking: true);

                return null;
            }
            if (! is_string($url) || ! str_starts_with($url, 'https://') || $this->tooLarge) {
                return null;
            }
            // Tope real de bytes mientras baja (0.67.0, seguridad E4): Content-Length no basta.
            $response = ResponseCap::apply(Http::withToken($token), InboxMedia::MAX_BYTES)->withOptions(['on_headers' => self::sizeGuard(...)])->timeout(30)->get($url);
            if (! $response->successful()) {
                $this->metaFailed($response, asking: false);

                return null;
            }

            return $response;
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $this->tooLarge = $this->tooLarge || $cause->getMessage() === 'too_large';
            }
            Log::info('igr.inbox.media_download_failed', ['attachment' => $this->attachmentId, 'error' => class_basename($e)]);
            $this->problem = ['code' => $this->tooLarge ? 'too_large' : 'connection'];
            $this->retry = ! $this->tooLarge && $e instanceof ConnectionException;

            return null;
        }
    }

    /**
     * Por qué Meta no entregó el archivo (0.79.0), para decirlo en el chat. Los guarda unos días: después responde que el ID no
     * existe (código 100). Un tope de uso o un error de su servidor se intenta otra vez.
     */
    private function metaFailed(Response $response, bool $asking): void
    {
        $error = is_numeric($response->json('error.code')) ? (int) $response->json('error.code') : null;
        $this->retry = $response->serverError() || $response->status() === 429 || in_array($error, [4, 80007, 130429, 131000, 131016], true);
        $gone = $response->status() === 404 || $response->status() === 410 || ($asking && $error === 100);
        $this->problem = $gone && ! $this->retry ? ['code' => 'expired'] : ['code' => 'http', 'status' => $response->status()];
        Log::info('igr.inbox.meta_media_failed', ['attachment' => $this->attachmentId, 'status' => $response->status(), 'error' => $error, 'asking' => $asking]);
    }
}
