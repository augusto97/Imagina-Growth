<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Media;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Knowledge\Support\SendableFile;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Los archivos de la bandeja (0.9.0) en el disco privado `local`, bajo `inbox/{espacio}/`:
 *
 * - Lo que manda el cliente (foto, audio, video, documento) se descarga apenas llega (`StoreInboundMedia`), porque las
 *   URL de Imagina Whats, Messenger e Instagram caducan y Meta solo entrega el archivo con el token del número. La
 *   bandeja lo muestra por `GET inbox/attachments/{id}`, con los permisos de quien ve el chat.
 * - Lo que manda el equipo (imagen, PDF, video, audio) se sube antes de enviar (`upload`) y el proveedor lo toma de una
 *   URL pública firmada que vence en un día (`publicUrl`, `GET /m/{token}/{nombre}`): el nombre lleva la extensión
 *   porque WhatsApp solo acepta un documento si la ruta termina en `.pdf`.
 *
 * Al borrar los datos de un contacto o al vencer la retención de los mensajes, `purge()` borra los archivos con sus filas.
 */
final class InboxMedia
{
    public const DISK = 'local';

    /** Tope de un archivo (WhatsApp acepta 16 MB en video y audio, 5 MB en imagen y 100 MB en documento). */
    public const MAX_BYTES = 16 * 1024 * 1024;

    /**
     * Lo que un archivo espera en el editor antes de enviarse. Con una hora, quien dejaba el chat abierto mientras almorzaba
     * recibía «El archivo ya no está» al enviar (0.87.0).
     */
    private const WAIT_HOURS = 24;

    /** @var array<string, string> tipo MIME que se puede enviar → tipo de mensaje */
    public const SENDABLE = [
        'image/jpeg' => 'image', 'image/png' => 'image', 'image/webp' => 'image',
        'application/pdf' => 'document',
        'video/mp4' => 'video',
        'audio/mpeg' => 'audio', 'audio/ogg' => 'audio', 'audio/aac' => 'audio', 'audio/mp4' => 'audio',
    ];

    /** Lo que además se manda por correo (0.96.0), por su extensión: un documento de Office es un zip por dentro, y una tabla, texto. */
    private const BY_MAIL = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
        'csv' => 'text/csv', 'txt' => 'text/plain', 'zip' => 'application/zip',
    ];

    /** Lo que se ve por dentro en cada uno, para que un programa no pase por un documento. */
    private const INSIDE = ['application/zip', 'text/plain', 'text/csv', 'application/x-ole-storage', 'application/cdfv2', 'application/csv'];

    /** El tipo MIME sin parámetros (`audio/ogg; codecs=opus` → `audio/ogg`). */
    public static function bare(?string $mime): string
    {
        return strtolower(trim(explode(';', (string) $mime)[0]));
    }

    /** Tipos que no dicen nada del archivo (almacenamientos que no guardan el tipo). */
    public const GENERIC_MIMES = ['', 'application/octet-stream', 'binary/octet-stream', 'application/binary', 'application/x-download', 'application/force-download', 'application/unknown'];

    /**
     * El tipo de un archivo descargado (0.22.1): el del encabezado si dice algo; si es genérico, el que se reconoce en
     * el contenido y, si tampoco, el que avisó el proveedor en el mensaje. Un HTML sigue siendo HTML (no se guarda).
     */
    public static function detect(?string $header, ?string $declared, string $bytes): string
    {
        $header = self::bare($header);
        if (! in_array($header, self::GENERIC_MIMES, true)) {
            return $header;
        }
        $sniffed = self::bare((string) (new finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes, 0, 8192)));
        if (self::storable($sniffed) && $sniffed !== 'text/plain') {
            return $sniffed;
        }
        // Lo que no se reconoce (genérico o texto suelto) toma el tipo que avisó el proveedor; un HTML o un ejecutable no.
        $declared = self::bare($declared);
        if ((in_array($sniffed, self::GENERIC_MIMES, true) || $sniffed === 'text/plain') && self::storable($declared)) {
            return $declared;
        }

        return $sniffed !== '' ? $sniffed : $declared;
    }

    /** Lo que se guarda de un entrante: imágenes, audio, video y documentos comunes (sin ejecutables ni HTML). */
    public static function storable(?string $mime): bool
    {
        $mime = self::bare($mime);

        return str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml'
            || str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')
            || in_array($mime, ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/plain'], true);
    }

    /** Guarda el contenido de un entrante y devuelve la ruta. */
    /**
     * Por qué no se pudo bajar el archivo de un entrante (0.23.4), en `payload.media_problem` del mensaje: la bandeja lo
     * dice en palabras junto a «Volver a intentar». Los de Imagina Whats (`ImaginaWhatsDownload::PROBLEMS`) y los de
     * cualquier canal: `too_large`, `unsupported`, `crashed` (el job se cayó) y `download` (sin más detalle).
     */
    public const PROBLEMS = ['not_ready', 'not_found', 'expired', 'locked', 'key_permission', 'key_invalid', 'login_page', 'unsafe_url', 'connection', 'http', 'empty', 'too_large', 'unsupported', 'crashed', 'download'];

    /**
     * Guarda (o con null, quita) por qué no se pudo bajar el archivo. Nunca la URL ni la clave: el código, el HTTP y el
     * servidor que respondió.
     *
     * @param  array{code: string, status?: int, host?: string}|null  $problem
     */
    public static function recordProblem(Message $message, ?array $problem): void
    {
        $saved = DB::transaction(function () use ($message, $problem): bool {
            $row = Message::query()->whereKey($message->id)->lockForUpdate()->first() ?? $message;
            $payload = (array) $row->payload;
            // Del que ya borraron no hay nada que decir (0.88.0).
            if (ErasedFile::gone($payload) || ($problem === null && ! array_key_exists('media_problem', $payload))) {
                return false;
            }
            if ($problem === null) {
                unset($payload['media_problem']);
            } else {
                $payload['media_problem'] = array_filter([
                    'code' => in_array($problem['code'], self::PROBLEMS, true) ? $problem['code'] : 'download',
                    'status' => $problem['status'] ?? null,
                    'host' => isset($problem['host']) ? mb_substr($problem['host'], 0, 120) : null,
                    'at' => now()->toIso8601String(),
                ], fn ($v) => $v !== null && $v !== '');
            }
            $row->forceFill(['payload' => $payload])->save();
            $message->setRawAttributes($row->getAttributes(), true);

            return true;
        });
        if ($saved && $problem !== null && $message->conversation_id !== null && ($conversation = Conversation::query()->find($message->conversation_id)) !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'media', $conversation->assignee_id));
        }
    }

    public static function putInbound(string $workspaceId, string $bytes, ?string $mime): string
    {
        $path = 'inbox/'.$workspaceId.'/in/'.now()->format('Y/m').'/'.strtolower((string) Str::ulid()).self::extension($mime);
        Storage::disk(self::DISK)->put($path, $bytes);

        return $path;
    }

    /**
     * Sube un archivo para enviarlo desde un chat. Queda a la espera del envío (`upload` → `pending`) `WAIT_HOURS` horas.
     *
     * Una nota de voz grabada en la bandeja (0.37.0) llega con `$voice`: solo queda marcada (`voice`) si de verdad es
     * un Ogg con Opus (`isOggOpus`), que es lo único que WhatsApp muestra como nota de voz; si no, sale como un audio.
     *
     * @param  bool  $own  con el nombre que le puso la persona, para un correo (0.96.0): en los demás canales va en la dirección del archivo, sin tildes ni espacios
     * @return array{id: string, name: string, kind: string, mime: string, size: int, voice: bool}
     */
    public static function upload(string $workspaceId, string $conversationId, UploadedFile $file, bool $voice = false, bool $own = false): array
    {
        $mime = strtolower((string) $file->getMimeType());
        $office = $own ? self::BY_MAIL[strtolower($file->getClientOriginalExtension())] ?? null : null;
        if ($office !== null && ($mime === $office || in_array($mime, self::INSIDE, true))) {
            [$mime, $kind] = [$office, 'document'];
        }
        $kind ??= self::SENDABLE[$mime] ?? throw new \InvalidArgumentException($own ? __('Ese tipo de archivo no se puede enviar. Usa una imagen, un PDF, un documento de Word, Excel o PowerPoint, un video MP4 o un audio.')
            : __('Ese tipo de archivo no se puede enviar. Usa una imagen (JPG, PNG o WebP), un PDF, un video MP4 o un audio.'));
        if ((int) $file->getSize() > self::MAX_BYTES) {
            throw new \InvalidArgumentException(__('El archivo pesa más de 16 MB.'));
        }
        $voice = $voice && $mime === 'audio/ogg' && self::isOggOpus((string) @file_get_contents($file->getPathname(), false, null, 0, 64));
        $id = strtolower((string) Str::ulid());
        $name = $own ? self::ownName($file->getClientOriginalName(), $mime) : self::safeName($file->getClientOriginalName(), $mime);
        $path = 'inbox/'.$workspaceId.'/out/'.now()->format('Y/m').'/'.$id.self::extension($mime);
        Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path));
        $upload = ['id' => $id, 'name' => $name, 'kind' => $kind, 'mime' => $mime, 'size' => (int) $file->getSize(), 'voice' => $voice];
        Cache::put(self::uploadKey($workspaceId, $conversationId, $id), $upload + ['path' => $path], now()->addHours(self::WAIT_HOURS));

        return $upload;
    }

    /** ¿Empieza como un Ogg con Opus? (la primera página trae la cabecera `OpusHead`, RFC 7845). */
    public static function isOggOpus(string $head): bool
    {
        return str_starts_with($head, 'OggS') && substr($head, 28, 8) === 'OpusHead';
    }

    /** @return array{id: string, name: string, kind: string, mime: string, size: int, voice: bool, path: string, library?: array{source: string, version: string, name: string}}|null */
    public static function pending(string $workspaceId, string $conversationId, string $id): ?array
    {
        $upload = Cache::get(self::uploadKey($workspaceId, $conversationId, $id));
        if (! is_array($upload) || ! is_string($upload['path'] ?? null) || ! Storage::disk(self::DISK)->exists($upload['path'])) {
            return null;
        }
        $library = self::library($upload['library'] ?? null);

        return [
            'id' => (string) ($upload['id'] ?? $id), 'name' => (string) ($upload['name'] ?? 'archivo'), 'kind' => (string) ($upload['kind'] ?? 'document'),
            'mime' => (string) ($upload['mime'] ?? ''), 'size' => (int) ($upload['size'] ?? 0), 'voice' => ($upload['voice'] ?? false) === true, 'path' => $upload['path'],
        ] + ($library !== null ? ['library' => $library] : []);
    }

    /**
     * De qué archivo de la biblioteca salió (0.87.0): lo que se anota en el chat para no repetirlo.
     *
     * @return array{source: string, version: string, name: string}|null
     */
    private static function library(mixed $library): ?array
    {
        return is_array($library) && is_string($library['source'] ?? null) && is_string($library['version'] ?? null)
            ? ['source' => $library['source'], 'version' => $library['version'], 'name' => (string) ($library['name'] ?? '')] : null;
    }

    /**
     * «Enviar más tarde» (0.32.0, C7): el archivo de un mensaje programado vuelve a quedar a la espera del envío
     * (`WAIT_HOURS`), si sigue en el disco y es de este espacio de trabajo.
     *
     * @param  array<string, mixed>  $upload  lo que devolvió `pending`
     */
    public static function restore(string $workspaceId, string $conversationId, array $upload): bool
    {
        $path = $upload['path'] ?? null;
        $id = $upload['id'] ?? null;
        if (! is_string($path) || ! is_string($id) || ! str_starts_with($path, 'inbox/'.$workspaceId.'/out/') || ! Storage::disk(self::DISK)->exists($path)) {
            return false;
        }
        Cache::put(self::uploadKey($workspaceId, $conversationId, $id), $upload, now()->addHours(self::WAIT_HOURS));

        return true;
    }

    public static function forget(string $workspaceId, string $conversationId, string $id): void
    {
        Cache::forget(self::uploadKey($workspaceId, $conversationId, $id));
    }

    /**
     * El archivo de una respuesta rápida (0.32.0, C6): los mismos tipos y el mismo tope que un archivo del chat, en el
     * disco privado bajo `inbox/{espacio}/quick/`. Se guarda mientras exista la respuesta.
     *
     * @return array{path: string, name: string, kind: string, mime: string, size: int}
     */
    public static function storeQuickReplyFile(string $workspaceId, UploadedFile $file): array
    {
        $mime = strtolower((string) $file->getMimeType());
        $kind = self::SENDABLE[$mime] ?? throw new \InvalidArgumentException(__('Ese tipo de archivo no se puede enviar. Usa una imagen (JPG, PNG o WebP), un PDF, un video MP4 o un audio.'));
        if ((int) $file->getSize() > self::MAX_BYTES) {
            throw new \InvalidArgumentException(__('El archivo pesa más de 16 MB.'));
        }
        $path = self::quickPrefix($workspaceId).strtolower((string) Str::ulid()).self::extension($mime);
        Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path));

        return ['path' => $path, 'name' => self::safeName($file->getClientOriginalName(), $mime), 'kind' => $kind, 'mime' => $mime, 'size' => (int) $file->getSize()];
    }

    /**
     * Una copia del archivo de una respuesta rápida queda a la espera del envío en ese chat, como si la persona
     * lo hubiera adjuntado: el mensaje guarda su propia copia, así borrar un mensaje nunca borra el de la respuesta.
     * Null si el archivo ya no está o no es de este espacio de trabajo.
     *
     * @param  array<string, mixed>  $file  lo que guardó `storeQuickReplyFile`
     * @return array{id: string, name: string, kind: string, mime: string, size: int}|null
     */
    public static function stageQuickReplyFile(string $workspaceId, string $conversationId, array $file): ?array
    {
        $source = $file['path'] ?? null;
        $mime = self::bare(is_string($file['mime'] ?? null) ? $file['mime'] : '');
        $kind = self::SENDABLE[$mime] ?? null;
        if (! is_string($source) || $kind === null || ! str_starts_with($source, self::quickPrefix($workspaceId)) || ! Storage::disk(self::DISK)->exists($source)) {
            return null;
        }
        $id = strtolower((string) Str::ulid());
        $path = 'inbox/'.$workspaceId.'/out/'.now()->format('Y/m').'/'.$id.self::extension($mime);
        Storage::disk(self::DISK)->copy($source, $path);
        $upload = ['id' => $id, 'name' => (string) ($file['name'] ?? 'archivo'), 'kind' => $kind, 'mime' => $mime, 'size' => (int) ($file['size'] ?? 0)];
        Cache::put(self::uploadKey($workspaceId, $conversationId, $id), $upload + ['path' => $path], now()->addHours(self::WAIT_HOURS));

        return $upload;
    }

    /**
     * El archivo de la biblioteca que una persona eligió con «@» (0.87.0) queda a la espera del envío en ese chat, como si lo
     * hubiera adjuntado. Null si el archivo ya no está.
     *
     * @return array{id: string, name: string, kind: string, mime: string, size: int}|null
     */
    public static function stageLibraryFile(string $conversationId, SendableFile $file): ?array
    {
        $path = self::fromLibrary($file);
        if ($path === null) {
            return null;
        }
        $id = pathinfo($path, PATHINFO_FILENAME);
        $upload = ['id' => $id, 'name' => $file->name, 'kind' => $file->kind, 'mime' => $file->mime, 'size' => $file->size];
        Cache::put(self::uploadKey($file->workspaceId, $conversationId, $id), $upload + ['path' => $path, 'library' => ['source' => $file->id, 'version' => $file->version, 'name' => $file->name]], now()->addHours(self::WAIT_HOURS));

        return $upload;
    }

    /**
     * El archivo de la biblioteca con la ruta propia de un mensaje (0.87.0): borrar el mensaje nunca toca el de la biblioteca ni
     * el de otro chat. Es otro nombre para el mismo contenido (un enlace duro), así mandarle la lista de precios a mil clientes
     * no ocupa mil veces el disco; donde no se pueda, se copia. Null si el archivo ya no está.
     */
    public static function fromLibrary(SendableFile $file): ?string
    {
        $disk = Storage::disk(self::DISK);
        $path = 'inbox/'.$file->workspaceId.'/out/'.now()->format('Y/m').'/'.strtolower((string) Str::ulid()).self::extension($file->mime);
        if (! $disk->exists($file->path) || ! $disk->makeDirectory(dirname($path))) {
            return null;
        }

        return @link($disk->path($file->path), $disk->path($path)) || $disk->copy($file->path, $path) ? $path : null;
    }

    /** Borra el archivo de una respuesta rápida (al cambiarlo, quitarlo o borrar la respuesta). */
    public static function deleteQuickReplyFile(string $workspaceId, mixed $file): void
    {
        $path = is_array($file) ? ($file['path'] ?? null) : null;
        if (is_string($path) && str_starts_with($path, self::quickPrefix($workspaceId))) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    private static function quickPrefix(string $workspaceId): string
    {
        return 'inbox/'.$workspaceId.'/quick/';
    }

    /**
     * URL pública firmada (un día) para que el proveedor descargue un archivo que manda el equipo. La ruta va cifrada
     * (en base64 para URL, sin `/`), así que no dice de qué espacio de trabajo es. El nombre queda legible (`urlName`).
     */
    public static function publicUrl(string $path, string $name): string
    {
        return URL::temporarySignedRoute('inbox.media.public', now()->addDay(), ['token' => rtrim(strtr(base64_encode(Crypt::encryptString($path)), '+/', '-_'), '='), 'name' => self::urlName($name)]);
    }

    /**
     * El nombre de un archivo como va en su dirección (0.87.0): «Lista de precios 2027.pdf» → `Lista-de-precios-2027.pdf`. Imagina
     * Whats no deja decir el nombre aparte: el cliente ve este.
     */
    public static function urlName(string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{2,4}$/', $extension) === 1 ? $extension : '';
        $base = $extension === '' ? $name : mb_substr($name, 0, -strlen($extension) - 1);
        $base = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', Str::ascii($base)), '-');

        return (trim(substr($base, 0, 60), '-') ?: 'archivo').'.'.($extension ?: 'bin');
    }

    /** La ruta de un archivo enviado a partir del token de su URL pública (null si no es válido). */
    public static function pathFromToken(string $token): ?string
    {
        try {
            $decoded = base64_decode(strtr($token, '-_', '+/'), true);
            $path = $decoded !== false ? Crypt::decryptString($decoded) : null;
        } catch (\Throwable) {
            return null;
        }

        return is_string($path) && preg_match('#^inbox/[0-9A-Za-z]+/out/\d{4}/\d{2}/[0-9a-z]+\.[a-z0-9]{2,4}$#', $path) === 1 ? $path : null;
    }

    /**
     * Borra los archivos y las filas de los adjuntos de esos mensajes.
     *
     * @param  list<string>  $messageIds
     */
    public static function purge(string $workspaceId, array $messageIds): int
    {
        if ($messageIds === []) {
            return 0;
        }
        $rows = DB::table('message_attachments')->where('workspace_id', $workspaceId)->whereIn('message_id', $messageIds)->get(['id', 'disk_path']);
        $paths = array_values(array_filter($rows->pluck('disk_path')->all(), fn ($p) => is_string($p) && $p !== ''));
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }

        return DB::table('message_attachments')->whereIn('id', $rows->pluck('id')->all())->delete();
    }

    public static function extension(?string $mime): string
    {
        return match (self::bare($mime)) {
            'image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp', 'image/gif' => '.gif',
            'application/pdf' => '.pdf', 'video/mp4' => '.mp4', 'video/3gpp' => '.3gp',
            'audio/mpeg' => '.mp3', 'audio/ogg' => '.ogg', 'audio/aac' => '.aac', 'audio/mp4' => '.m4a', 'audio/amr' => '.amr',
            'audio/opus' => '.opus', 'audio/x-m4a' => '.m4a', 'audio/webm' => '.weba', 'video/quicktime' => '.mov', 'video/webm' => '.webm',
            'application/msword' => '.doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => '.docx',
            'application/vnd.ms-excel' => '.xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => '.xlsx', 'text/plain' => '.txt',
            'application/vnd.ms-powerpoint' => '.ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => '.pptx', 'text/csv' => '.csv', 'application/zip' => '.zip',
            default => '.bin',
        };
    }

    /** Un nombre de archivo sin rutas ni caracteres raros, con la extensión de su tipo. */
    private static function safeName(string $original, string $mime): string
    {
        $base = Str::slug(pathinfo($original, PATHINFO_FILENAME)) ?: 'archivo';

        return mb_substr($base, 0, 60).self::extension($mime);
    }

    /** El de la persona, sin lo que no cabe en un nombre de archivo y con la extensión de lo que de verdad es. */
    private static function ownName(string $original, string $mime): string
    {
        $base = (string) preg_replace('/\.[a-z0-9]{1,8}$/i', '', basename(str_replace('\\', '/', $original)));
        $base = trim((string) preg_replace(['~[\p{C}\\\\/:*?"<>|]+~u', '/\s+/u'], ' ', $base), ' .');

        return ($base !== '' ? mb_substr($base, 0, 100) : 'archivo').self::extension($mime);
    }

    private static function uploadKey(string $workspaceId, string $conversationId, string $id): string
    {
        return 'ws:'.$workspaceId.':inbox-upload:'.$conversationId.':'.$id;
    }
}
