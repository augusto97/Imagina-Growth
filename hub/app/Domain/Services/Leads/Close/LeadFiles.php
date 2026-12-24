<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadFile;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los archivos de una venta (0.92.0, docs/diseno/venta-en-el-chat.md §7) en el disco privado, bajo `leads/{espacio}/`: la foto del sitio, el plano, el
 * comprobante. Uno del chat **se copia**: el del chat se vence antes. El mismo archivo no se guarda dos veces en un lead (`sha256`).
 *
 * El tipo sale de lo que hay adentro, no del nombre, y es de los que ya guarda la bandeja. Siempre se bajan como descarga; solo una foto se puede ver en
 * la página. Se borran con el lead, con la persona (`DeleteContactData`) y con el negocio (`PurgeClosedWorkspace`).
 *
 * @phpstan-type Source array{from: UploadedFile|string, name: string, mime: string, size: int, sha256: string, conversation_id: string|null, message_id: string|null}
 */
final class LeadFiles
{
    public const DISK = 'local';

    /** En cada lead. */
    public const MAX = 30;

    /** En cada envío. */
    public const AT_ONCE = 10;

    /** Lo que se sube. Uno del chat puede pesar lo que guarda la bandeja. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Lo que el navegador puede mostrar sin riesgo. */
    private const VIEWABLE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Un Word o un Excel es un zip por dentro: con algunos programas solo se reconoce así. */
    private const OFFICE = ['docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    /** @return array{files: int, fileMb: int, totalMb: int, max: int} los topes que dice la pantalla antes de subir */
    public static function limits(): array
    {
        $post = intdiv((int) ini_parse_quantity((string) ini_get('post_max_size')), 1024 * 1024);

        return ['files' => self::AT_ONCE, 'fileMb' => intdiv(self::MAX_BYTES, 1024 * 1024), 'totalMb' => $post > 0 ? max(1, $post - 1) : self::AT_ONCE * 10, 'max' => self::MAX];
    }

    /**
     * Los que subió el equipo. Si uno no sirve, no queda ninguno.
     *
     * @param  list<UploadedFile>  $files
     * @return array{saved: list<LeadFile>, already: int}
     */
    public static function upload(Lead $lead, array $files, string $userId): array
    {
        return self::keep($lead, array_map(fn (UploadedFile $f): array => self::uploaded($f), $files), 'upload', $userId);
    }

    /**
     * Uno que llegó al chat. Quien llama ya comprobó que esa persona puede ver ese chat y abrir el lead.
     *
     * @return array{saved: list<LeadFile>, already: int}
     */
    public static function fromChat(Lead $lead, MessageAttachment $file, Message $message, string $userId, ?string $timezone): array
    {
        $path = $file->getAttribute('disk_path');
        $mime = InboxMedia::bare($file->mime);
        if (! is_string($path) || ! InboxMedia::storable($mime) || ! Storage::disk(InboxMedia::DISK)->exists($path)) {
            throw ValidationException::withMessages(['files' => __('Este archivo ya no está en el chat. Pídele que lo mande otra vez.')]);
        }
        $name = ((array) ($message->payload['media'] ?? []))['filename'] ?? null;
        $hash = hash_init('sha256');
        $stream = Storage::disk(InboxMedia::DISK)->readStream($path);
        if (is_resource($stream)) {
            hash_update_stream($hash, $stream);
            fclose($stream);
        }

        return self::keep($lead, [[
            'from' => $path, 'name' => self::name(is_string($name) && $name !== '' ? $name : self::called($mime, $message, $timezone), $mime), 'mime' => $mime,
            'size' => (int) Storage::disk(InboxMedia::DISK)->size($path), 'sha256' => hash_final($hash), 'conversation_id' => $message->conversation_id, 'message_id' => $message->id,
        ]], 'chat', $userId);
    }

    /** El archivo, para bajarlo. Quien llama ya comprobó que esa persona puede verlo. */
    public static function response(LeadFile $file, bool $view = false): Response
    {
        abort_unless(str_starts_with($file->path, self::prefix($file->workspace_id)) && Storage::disk(self::DISK)->exists($file->path), 404);

        return Storage::disk(self::DISK)->response($file->path, $file->name, [
            'Content-Type' => $file->mime, 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $view && self::viewable($file) ? 'inline' : 'attachment');
    }

    public static function viewable(LeadFile $file): bool
    {
        return in_array($file->mime, self::VIEWABLE, true);
    }

    public static function remove(LeadFile $file): void
    {
        $file->delete();
        Storage::disk(self::DISK)->delete($file->path);
    }

    /**
     * Borra los archivos de esas personas o de esos leads, con sus filas.
     *
     * @param  'lead_id'|'contact_id'  $by
     * @param  array<int, string>  $ids
     */
    public static function purge(string $workspaceId, string $by, array $ids): int
    {
        $rows = $ids === [] ? collect() : DB::table('lead_files')->where('workspace_id', $workspaceId)->whereIn($by, $ids)->get(['id', 'path']);
        if ($rows->isEmpty()) {
            return 0;
        }
        Storage::disk(self::DISK)->delete(array_values(array_filter($rows->pluck('path')->all(), fn ($p): bool => is_string($p) && str_starts_with($p, self::prefix($workspaceId)))));

        return DB::table('lead_files')->where('workspace_id', $workspaceId)->whereIn('id', $rows->pluck('id')->all())->delete();
    }

    /**
     * @param  list<Source>  $sources
     * @param  'chat'|'upload'  $from
     * @return array{saved: list<LeadFile>, already: int}
     */
    private static function keep(Lead $lead, array $sources, string $from, string $userId): array
    {
        $written = [];
        try {
            return DB::transaction(function () use ($lead, $sources, $from, $userId, &$written): array {
                Lead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id']); // dos personas guardando a la vez
                $before = LeadFile::query()->where('lead_id', $lead->id)->pluck('sha256')->flip()->all();
                $new = array_values(array_filter(collect($sources)->unique('sha256')->all(), fn (array $s) => ! isset($before[$s['sha256']])));
                if (count($before) + count($new) > self::MAX) {
                    throw ValidationException::withMessages(['files' => __('En cada venta caben :max archivos y ya hay :count. Borra alguno para guardar otro.', ['max' => self::MAX, 'count' => count($before)])]);
                }
                $saved = [];
                foreach ($new as $s) {
                    $path = self::prefix($lead->workspace_id).now()->format('Y/m').'/'.strtolower((string) Str::ulid()).InboxMedia::extension($s['mime']);
                    $written[] = $path;
                    $ok = $s['from'] instanceof UploadedFile ? Storage::disk(self::DISK)->putFileAs(dirname($path), $s['from'], basename($path)) !== false : Storage::disk(self::DISK)->copy($s['from'], $path);
                    if (! $ok) {
                        throw ValidationException::withMessages(['files' => __('No se pudo guardar el archivo. Intenta otra vez.')]);
                    }
                    $saved[] = LeadFile::query()->create(['workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'added_by' => $userId, 'path' => $path]
                        + array_diff_key($s, ['from' => true]));
                }
                if ($saved !== []) {
                    LeadActivity::log($lead, 'file', $userId, ['count' => count($saved), 'from' => $from]);
                }

                return ['saved' => $saved, 'already' => count($sources) - count($saved)];
            });
        } catch (\Throwable $e) {
            $written !== [] && Storage::disk(self::DISK)->delete($written);
            throw $e;
        }
    }

    /** @return Source */
    private static function uploaded(UploadedFile $file): array
    {
        $mime = InboxMedia::bare($file->isValid() ? $file->getMimeType() : null);
        $mime = $mime === 'application/zip' ? (self::OFFICE[strtolower($file->getClientOriginalExtension())] ?? $mime) : $mime;
        if (! InboxMedia::storable($mime)) {
            throw ValidationException::withMessages(['files' => __('«:name» no se puede guardar. Sirven fotos, PDF, Word, Excel, audios y videos.', ['name' => mb_substr($file->getClientOriginalName(), 0, 60)])]);
        }
        if ((int) $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['files' => __('«:name» pesa más de :max MB.', ['name' => mb_substr($file->getClientOriginalName(), 0, 60), 'max' => intdiv(self::MAX_BYTES, 1024 * 1024)])]);
        }

        return ['from' => $file, 'name' => self::name($file->getClientOriginalName(), $mime), 'mime' => $mime, 'size' => (int) $file->getSize(), 'sha256' => (string) hash_file('sha256', $file->getPathname()),
            'conversation_id' => null, 'message_id' => null];
    }

    /** Una foto del chat no trae nombre: el día en que llegó la distingue de las demás. */
    private static function called(string $mime, Message $message, ?string $timezone): string
    {
        $day = CarbonImmutable::instance($message->created_at ?? now())->setTimezone($timezone ?: 'America/Bogota')->settings(['locale' => 'es'])->isoFormat('D [de] MMMM, H.mm');

        return (string) match (true) {
            str_starts_with($mime, 'image/') => __('Foto del :day', ['day' => $day]), str_starts_with($mime, 'video/') => __('Video del :day', ['day' => $day]),
            str_starts_with($mime, 'audio/') => __('Audio del :day', ['day' => $day]), default => __('Documento del :day', ['day' => $day]),
        }.InboxMedia::extension($mime);
    }

    /** Como lo nombró quien lo mandó, sin rutas ni caracteres raros y con la extensión de lo que de verdad es. */
    private static function name(string $original, string $mime): string
    {
        $base = trim((string) preg_replace(['/[\p{C}<>:"\/\\\\|?*%]+/u', '/\s+/u'], [' ', ' '], pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME)), ' .');

        return mb_substr($base !== '' ? $base : (string) __('archivo'), 0, 80).InboxMedia::extension($mime);
    }

    private static function prefix(string $workspaceId): string
    {
        return 'leads/'.$workspaceId.'/';
    }
}
