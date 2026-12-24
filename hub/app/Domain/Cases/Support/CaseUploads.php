<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lo que alguien sube en una página pública antes de enviar (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): cada foto va sola, así una red que se
 * corta no pierde las demás ni lo escrito. Mientras tanto queda en `cases-tmp/{hora}/` del disco privado, sin una dirección para verla: al
 * navegador solo le queda una clave cifrada que dice de qué negocio y de qué página es, y que vence. Lo que no se envía se borra solo
 * (`igr:cases:sweep-uploads`).
 *
 * Pasa por la misma revisión que un archivo del caso (`CaseFiles`): el tipo sale de lo que hay adentro, y nada que se pueda ejecutar.
 *
 * @phpstan-type Upload array{key: string, name: string, size: int, mime: string, path: string}
 */
final class CaseUploads
{
    public const DIR = 'cases-tmp';

    private const SENT = 'igr:case-upload-sent:';

    /** Hasta dónde se busca si un PDF pide una clave para abrirse. */
    private const LOOK_BYTES = 12 * 1024 * 1024;

    /**
     * Lo revisa y lo guarda.
     *
     * @param  string  $scope  de qué página es: `form` o `case:{id}`
     * @return array{key: string, name: string, size: int, locked: bool}
     */
    public static function put(Workspace $workspace, string $scope, UploadedFile $file): array
    {
        ['name' => $name, 'mime' => $mime, 'size' => $size] = CaseFiles::check($file);
        $path = self::DIR.'/'.now()->utc()->format('YmdH').'/'.strtolower((string) Str::ulid()).InboxMedia::extension($mime);
        if (Storage::disk(CaseFiles::DISK)->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw CaseRefused::because('file_type');
        }
        $key = Crypt::encryptString((string) json_encode(['w' => $workspace->id, 's' => $scope, 'p' => $path, 'n' => $name, 'm' => $mime, 'b' => $size, 'x' => now()->addHours(self::hours())->getTimestamp()]));

        return ['key' => $key, 'name' => $name, 'size' => $size, 'locked' => $mime === 'application/pdf' && self::asksPassword($file)];
    }

    /**
     * Los de esas claves. Una que venció, que es de otra página o que alguien cambió no cuenta: quien llama ve cuántas faltan (`sent`).
     *
     * @return list<Upload>
     */
    public static function find(Workspace $workspace, string $scope, mixed $keys): array
    {
        $found = [];
        foreach (self::valid($workspace, $scope, $keys) as $key => $data) {
            if (Storage::disk(CaseFiles::DISK)->exists($data['p'])) {
                $found[$data['p']] = ['key' => $key, 'name' => $data['n'], 'size' => $data['b'], 'mime' => $data['m'], 'path' => $data['p']];
            }
        }

        return array_values($found);
    }

    /** Cuántos de esos ya quedaron en un caso: la red se cortó antes de que la persona viera la respuesta y lo está enviando otra vez. */
    public static function sent(Workspace $workspace, string $scope, mixed $keys): int
    {
        return count(array_filter(self::valid($workspace, $scope, $keys), fn (array $data): bool => Cache::has(self::SENT.$data['p'])));
    }

    /**
     * Listos para `CaseDesk`, que los copia al caso.
     *
     * @param  list<Upload>  $uploads
     * @return list<UploadedFile>
     */
    public static function files(array $uploads): array
    {
        return array_map(fn (array $u): UploadedFile => new UploadedFile(Storage::disk(CaseFiles::DISK)->path($u['path']), $u['name'], $u['mime'], null, true), $uploads);
    }

    /** @param  list<Upload>  $uploads  los que ya quedaron en el caso */
    public static function drop(array $uploads): void
    {
        foreach ($uploads as $upload) {
            Cache::put(self::SENT.$upload['path'], true, now()->addHours(self::hours()));
            Storage::disk(CaseFiles::DISK)->delete($upload['path']);
        }
    }

    /** Borra lo que se subió y no se envió. Devuelve cuántas carpetas de una hora. */
    public static function sweep(): int
    {
        $disk = Storage::disk(CaseFiles::DISK);
        $keep = now()->utc()->subHours(self::hours() + 1)->format('YmdH');
        $old = array_values(array_filter($disk->directories(self::DIR), fn (string $dir): bool => basename($dir) < $keep));
        foreach ($old as $dir) {
            $disk->deleteDirectory($dir);
        }

        return count($old);
    }

    /**
     * ¿Ese PDF está protegido? Los que piden clave para abrirse lo dicen adentro (`/Encrypt`), y también algunos que se abren sin ella: se
     * avisa, no se rechaza.
     */
    public static function asksPassword(UploadedFile $file): bool
    {
        $handle = @fopen((string) $file->getRealPath(), 'rb');
        if ($handle === false) {
            return false;
        }
        [$read, $tail] = [0, ''];
        try {
            while (! feof($handle) && $read < self::LOOK_BYTES) {
                $chunk = (string) fread($handle, 262144);
                if (str_contains($tail.$chunk, '/Encrypt')) {
                    return true;
                }
                $read += strlen($chunk);
                $tail = substr($chunk, -8);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    private static function hours(): int
    {
        return max(1, (int) config('igr-public.cases.uploads_hours', 6));
    }

    /** @return array<string, array{w: string, s: string, p: string, n: string, m: string, b: int, x: int}> por su clave */
    private static function valid(Workspace $workspace, string $scope, mixed $keys): array
    {
        $valid = [];
        foreach (array_slice(is_array($keys) ? array_values($keys) : [], 0, CaseFiles::MAX + 1) as $key) {
            $data = is_string($key) ? self::read($key) : null;
            if ($data !== null && $data['w'] === $workspace->id && $data['s'] === $scope && $data['x'] >= now()->getTimestamp() && str_starts_with($data['p'], self::DIR.'/') && ! str_contains($data['p'], '..')) {
                $valid[$key] = $data;
            }
        }

        return $valid;
    }

    /** @return array{w: string, s: string, p: string, n: string, m: string, b: int, x: int}|null */
    private static function read(string $key): ?array
    {
        if (strlen($key) > 4096) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($key), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($data) || array_diff_key(array_flip(['w', 's', 'p', 'n', 'm', 'b', 'x']), $data) !== []) {
            return null;
        }

        /** @var array{w: string, s: string, p: string, n: string, m: string, b: int, x: int} $data la cifró `put` */
        return $data;
    }
}
