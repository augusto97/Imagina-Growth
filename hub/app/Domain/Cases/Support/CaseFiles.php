<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\Message;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los archivos de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.1) en el disco privado, bajo `cases/{espacio}/`. Uno del chat se copia:
 * el del chat vence antes que el caso.
 *
 * El tipo sale de lo que hay adentro, no del nombre. Se copian antes de guardar el caso (`take`), quedan en él con la misma transacción
 * (`keep`) y, si algo falló, se borran (`drop`). Siempre se bajan como descarga; solo una foto se puede ver en la página.
 *
 * @phpstan-type Taken array{path: string, name: string, mime: string, size: int, theirs: bool}
 */
final class CaseFiles
{
    public const DISK = 'local';

    /** En cada envío. */
    public const MAX = 5;

    public const MAX_IN_CASE = 30;

    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Lo que se puede subir. De un chat se copia, además, lo que la bandeja guarda: una nota de voz, un video. */
    public const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** Lo que el navegador puede mostrar sin riesgo. */
    private const VIEWABLE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * Los topes que dice la pantalla antes de subir: cuántos, cuánto pesa cada uno y cuánto todos juntos (lo que recibe el servidor de una vez,
     * con un margen para los textos).
     *
     * @return array{files: int, fileMb: int, totalMb: int, types: list<string>}
     */
    public static function limits(): array
    {
        $post = intdiv((int) ini_parse_quantity((string) ini_get('post_max_size')), 1024 * 1024);

        return ['files' => self::MAX, 'fileMb' => intdiv(self::MAX_BYTES, 1024 * 1024), 'totalMb' => $post > 0 ? max(1, $post - 1) : self::MAX * 10, 'types' => self::TYPES];
    }

    /**
     * Los copia. Si uno no sirve no queda ninguno.
     *
     * @param  list<UploadedFile|MessageAttachment>  $files
     * @return list<Taken>
     */
    public static function take(string $workspaceId, array $files): array
    {
        if (count($files) > self::MAX) {
            throw CaseRefused::because('files');
        }
        $chat = array_values(array_filter($files, fn ($f): bool => $f instanceof MessageAttachment));
        /** @var array<string, Message> $messages */
        $messages = $chat === [] ? [] : Message::query()->whereIn('id', array_map(fn (MessageAttachment $a): string => $a->message_id, $chat))->get()->keyBy('id')->all();
        $ready = array_map(fn (UploadedFile|MessageAttachment $f): array => $f instanceof UploadedFile ? self::uploaded($f) : self::attached($workspaceId, $f, $messages[$f->message_id] ?? null), $files);
        $taken = [];
        foreach ($files as $i => $file) {
            ['name' => $name, 'mime' => $mime, 'size' => $size, 'theirs' => $theirs] = $ready[$i];
            $path = self::prefix($workspaceId).now()->format('Y/m').'/'.strtolower((string) Str::ulid()).InboxMedia::extension($mime);
            $taken[] = ['path' => $path, 'name' => $name, 'mime' => $mime, 'size' => $size, 'theirs' => $theirs];
            $saved = $file instanceof UploadedFile ? Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path)) !== false
                : Storage::disk(self::DISK)->copy((string) $file->getAttribute('disk_path'), $path);
            if (! $saved) {
                self::drop($taken);
                throw CaseRefused::because('file_type');
            }
        }

        return $taken;
    }

    /**
     * Quedan en el caso, con el paso de la historia en el que llegaron. Corre en la transacción de `CaseDesk`, con el caso bloqueado.
     *
     * @param  list<Taken>  $taken
     * @param  'customer'|'team'|'agent'  $actor  una foto que el cliente mandó por el chat es suya, la agregue quien la agregue
     */
    public static function keep(SupportCase $case, SupportCaseEvent $event, array $taken, string $actor, ?string $userId, bool $visible): void
    {
        if ($taken === []) {
            return;
        }
        if (SupportCaseFile::query()->where('case_id', $case->id)->count() + count($taken) > self::MAX_IN_CASE) {
            throw CaseRefused::because('full');
        }
        foreach ($taken as $file) {
            SupportCaseFile::query()->create(['workspace_id' => $case->workspace_id, 'case_id' => $case->id, 'event_id' => $event->id, 'actor' => $file['theirs'] ? 'customer' : $actor,
                'user_id' => $userId, 'visible' => $visible, 'path' => $file['path'], 'name' => $file['name'], 'mime' => $file['mime'], 'size' => $file['size']]);
        }
    }

    /** @param  list<Taken>  $taken */
    public static function drop(array $taken): void
    {
        if ($taken !== []) {
            Storage::disk(self::DISK)->delete(array_column($taken, 'path'));
        }
    }

    /** El archivo, para bajarlo. Quien llama ya comprobó que esa persona puede verlo. */
    public static function response(SupportCaseFile $file, bool $view = false): Response
    {
        abort_unless(str_starts_with($file->path, self::prefix($file->workspace_id)) && Storage::disk(self::DISK)->exists($file->path), 404);

        return Storage::disk(self::DISK)->response($file->path, $file->name, [
            'Content-Type' => $file->mime, 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $view && in_array($file->mime, self::VIEWABLE, true) ? 'inline' : 'attachment');
    }

    /**
     * Borra los archivos de esos casos, con sus filas.
     *
     * @param  list<string>  $caseIds
     */
    public static function purge(string $workspaceId, array $caseIds): int
    {
        $rows = $caseIds === [] ? collect() : DB::table('support_case_files')->where('workspace_id', $workspaceId)->whereIn('case_id', $caseIds)->get(['id', 'path']);
        if ($rows->isEmpty()) {
            return 0;
        }
        Storage::disk(self::DISK)->delete(array_values(array_filter($rows->pluck('path')->all(), fn ($p): bool => is_string($p) && str_starts_with($p, self::prefix($workspaceId)))));

        return DB::table('support_case_files')->whereIn('id', $rows->pluck('id')->all())->delete();
    }

    /**
     * Uno que se acaba de subir, antes de tener caso (`CaseUploads`): su nombre limpio, lo que de verdad es y cuánto pesa. Si no sirve,
     * `CaseRefused`.
     *
     * @return array{name: string, mime: string, size: int, theirs: bool}
     */
    public static function check(UploadedFile $file): array
    {
        return self::uploaded($file);
    }

    /** @return array{name: string, mime: string, size: int, theirs: bool} */
    private static function uploaded(UploadedFile $file): array
    {
        $mime = InboxMedia::bare($file->isValid() ? $file->getMimeType() : null);
        if (! in_array($mime, self::TYPES, true)) {
            throw CaseRefused::because('file_type');
        }

        return self::sized($file->getClientOriginalName(), $mime, (int) $file->getSize(), false);
    }

    /** @return array{name: string, mime: string, size: int, theirs: bool} */
    private static function attached(string $workspaceId, MessageAttachment $file, ?Message $message): array
    {
        $mime = InboxMedia::bare($file->mime);
        $path = $file->getAttribute('disk_path');
        if ($file->workspace_id !== $workspaceId || ! is_string($path) || ! InboxMedia::storable($mime) || ! Storage::disk(InboxMedia::DISK)->exists($path)) {
            throw CaseRefused::because('file_type');
        }
        $name = ((array) ($message?->payload['media'] ?? []))['filename'] ?? null;

        return self::sized(is_string($name) && $name !== '' ? $name : (string) match (true) {
            str_starts_with($mime, 'image/') => __('Foto'), str_starts_with($mime, 'video/') => __('Video'), str_starts_with($mime, 'audio/') => __('Audio'), default => __('Documento'),
        }, $mime, (int) Storage::disk(InboxMedia::DISK)->size($path), $message?->direction === 'in');
    }

    /** @return array{name: string, mime: string, size: int, theirs: bool} */
    private static function sized(string $name, string $mime, int $size, bool $theirs): array
    {
        // Lo que llegó por el chat ya pasó por el tope de la bandeja, que es más alto: una nota de voz larga también es una prueba.
        if ($size > ($theirs ? InboxMedia::MAX_BYTES : self::MAX_BYTES)) {
            throw CaseRefused::because('file_size');
        }

        return ['name' => self::name($name, $mime), 'mime' => $mime, 'size' => $size, 'theirs' => $theirs];
    }

    /** Como lo nombró quien lo subió, sin rutas ni caracteres raros y con la extensión de lo que de verdad es. */
    private static function name(string $original, string $mime): string
    {
        $base = trim((string) preg_replace(['/[\p{C}<>:"\/\\\\|?*%]+/u', '/\s+/u'], [' ', ' '], pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME)), ' .');

        return mb_substr($base !== '' ? $base : (string) __('archivo'), 0, 80).InboxMedia::extension($mime);
    }

    private static function prefix(string $workspaceId): string
    {
        return 'cases/'.$workspaceId.'/';
    }
}
