<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Public;

use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Cases\Support\CaseUploads;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use App\Support\Net\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Las fotos y los PDF de las páginas públicas de los casos (0.91.0): con JavaScript cada uno sube solo y el formulario trae su clave (`files[]`);
 * sin JavaScript llegan con el formulario (`photos[]`). De las dos formas quedan guardados aparte hasta que se envía, y si falta algo en otro
 * campo no hay que volver a escogerlos.
 *
 * @phpstan-import-type Upload from CaseUploads
 */
final class CaseFilesField
{
    /** Las fotos que un iPhone guarda y ningún otro equipo abre. */
    private const HEIC = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];

    /**
     * @param  string  $scope  `CaseUploads::put`
     * @return array{uploads: list<Upload>, error: string|null, locked: bool}
     */
    public static function take(Request $request, Workspace $workspace, string $scope): array
    {
        $keys = array_values(array_filter((array) $request->input('files', []), fn (mixed $key): bool => is_string($key) && $key !== ''));
        $uploads = CaseUploads::find($workspace, $scope, $keys);
        $lost = count($uploads) + CaseUploads::sent($workspace, $scope, $keys) < min(CaseFiles::MAX, count(array_unique($keys)));
        $error = $lost ? (string) __('Un archivo se perdió porque pasó mucho tiempo. Súbelo otra vez.') : null;
        $locked = false;
        foreach (self::photos($request) as $file) {
            if (count($uploads) >= CaseFiles::MAX) {
                $error ??= self::say('files');
                break;
            }
            try {
                $put = self::put($request, $workspace, $scope, $file);
                $uploads = [...$uploads, ...CaseUploads::find($workspace, $scope, [$put['key']])];
                $locked = $locked || $put['locked'];
            } catch (CaseRefused $e) {
                $error ??= self::say($e->reason, $file);
            }
        }

        return ['uploads' => $uploads, 'error' => $error, 'locked' => $locked];
    }

    /**
     * Uno que sube solo.
     *
     * @return array{key: string, name: string, size: int, locked: bool}
     */
    public static function put(Request $request, Workspace $workspace, string $scope, UploadedFile $file): array
    {
        $megas = max(1, (int) ceil((int) $file->getSize() / 1048576));
        if (! CaseLimits::allow('up:'.ClientIp::key($request), CaseLimits::max('uploads_per_network_per_day')) || ! CaseLimits::allow('up-mb:'.$workspace->id, CaseLimits::max('uploads_mb_per_workspace_per_day'), 86400, $megas)) {
            throw CaseRefused::because('full');
        }

        return CaseUploads::put($workspace, $scope, $file);
    }

    /** «320 KB» o «2,4 MB», como se escribe en ese país. */
    public static function size(int $bytes): string
    {
        return $bytes < 1048576 ? max(1, (int) round($bytes / 1024)).' KB' : NumberStyle::format($bytes / 1048576, 1).' MB';
    }

    /**
     * Lo que dice el script de las páginas (`cases/_script`): va en un atributo del formulario, así el script no cambia.
     *
     * @return array<string, string>
     */
    public static function texts(): array
    {
        return array_map(strval(...), [
            'sending' => __('Enviando…'), 'waiting' => __('Terminando de subir tus archivos…'), 'check' => __('Falta algo. Revisa lo que está marcado.'),
            'offline' => __('No hay conexión. Lo que escribiste sigue aquí: cuando vuelva, envíalo otra vez.'), 'failed' => __('No pudimos enviarlo. Lo que escribiste sigue aquí: inténtalo otra vez.'),
            'stuck' => __('Un archivo no subió. Reinténtalo o quítalo para enviar.'), 'uploading' => __('Subiendo… :percent %'), 'ready' => __('Listo'), 'lost' => __('No subió. Revisa tu conexión.'),
            'retry' => __('Reintentar'), 'remove' => __('Quitar'), 'many' => self::say('files'), 'big' => self::say('file_size'), 'type' => self::say('file_type'), 'heic' => self::say('heic'),
            'locked' => __('Si pide una clave para abrirse, no podremos verlo. Mejor sube una foto o una captura.'), 'write' => __('Escríbenos por WhatsApp'), 'refresh' => __('Ver cómo quedó'),
        ]);
    }

    /** Qué pasó con un archivo, para quien lo está subiendo. */
    public static function say(string $reason, ?UploadedFile $file = null): string
    {
        $mb = ['mb' => intdiv(CaseFiles::MAX_BYTES, 1048576)];
        $big = $file !== null && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        $cut = $file !== null && in_array($file->getError(), [UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE], true);

        return (string) match (true) {
            $reason === 'file_size' || $big => __('Ese archivo pesa más de :mb MB. Sube uno más liviano.', $mb),
            $cut => __('Un archivo no alcanzó a subir. Inténtalo otra vez.'),
            $reason === 'heic', $reason === 'file_type' && $file !== null && $file->isValid() && in_array($file->getMimeType(), self::HEIC, true) => __('Esa foto está en un formato que otros equipos no abren (HEIC). Tómale una captura de pantalla y sube la captura.'),
            $reason === 'file_type' => __('Ese archivo no se puede subir. Usa una foto o un PDF.'),
            $reason === 'files' => __('Puedes subir hasta :max archivos.', ['max' => CaseFiles::MAX]),
            default => __('Hoy no podemos recibir más archivos. Envía lo que escribiste y dinos que falta uno.'),
        };
    }

    /** @return list<UploadedFile> */
    private static function photos(Request $request): array
    {
        $files = $request->file('photos', []);

        return array_values(array_filter(is_array($files) ? $files : [$files], fn (mixed $file): bool => $file instanceof UploadedFile));
    }
}
