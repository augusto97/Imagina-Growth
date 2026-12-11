<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * El ejemplo del encabezado de imagen, video o documento de una plantilla de WhatsApp (M08, E14). Meta no revisa una
 * URL: pide el identificador de su carga reanudable. En el hub se guarda la URL (sirve para la vista previa y para
 * editar); al enviar la plantilla a Meta, `forMeta` baja ese archivo y lo sube:
 *
 * 1. `POST /{app-id}/uploads?file_name=&file_length=&file_type=` → `{"id": "upload:…"}` (la sesión de carga).
 * 2. `POST /{upload:…}` con `file_offset: 0` y los bytes → `{"h": "…"}`.
 * 3. `example.header_handle = ["<h>"]` en lo que va a Meta.
 *
 * La carga es `MetaResumableUpload` (compartida con la foto del perfil de WhatsApp). El token va en el encabezado
 * `Authorization: OAuth …` (nunca en la URL). Guía de Meta:
 * https://developers.facebook.com/docs/graph-api/guides/upload
 */
final class MetaHeaderSample
{
    public const FORMATS = ['IMAGE', 'VIDEO', 'DOCUMENT'];

    /** Tipos que acepta la carga reanudable para cada formato. */
    public const TYPES = [
        'IMAGE' => ['image/jpeg', 'image/png'],
        'VIDEO' => ['video/mp4'],
        'DOCUMENT' => ['application/pdf'],
    ];

    /** Tope del ejemplo por formato (bytes): el de Meta para la imagen y el video; el documento, el mismo del video. */
    public const MAX_BYTES = [
        'IMAGE' => 5 * 1024 * 1024,
        'VIDEO' => 16 * 1024 * 1024,
        'DOCUMENT' => 16 * 1024 * 1024,
    ];

    /**
     * Los `components` como los recibe Meta: el ejemplo de cada encabezado de archivo que es una URL pasa a ser el
     * identificador de la carga. Lo que ya no es una URL (un identificador) se deja igual.
     *
     * @param  list<array<string, mixed>>  $components
     * @return list<array<string, mixed>>
     *
     * @throws HeaderSampleFailed
     */
    public static function forMeta(ChannelAccount $account, array $components): array
    {
        foreach ($components as $i => $component) {
            $format = strtoupper((string) ($component['format'] ?? ''));
            if (strtoupper((string) ($component['type'] ?? '')) !== 'HEADER' || ! in_array($format, self::FORMATS, true)) {
                continue;
            }
            $sample = trim((string) ($component['example']['header_handle'][0] ?? ''));
            if ($sample === '') {
                throw new HeaderSampleFailed(__('Falta el archivo de ejemplo del encabezado: Meta lo pide para revisar la plantilla.'));
            }
            if (! self::isUrl($sample)) {
                continue;
            }
            $component['example'] = ['header_handle' => [self::upload($account, $sample, $format)]];
            $components[$i] = $component;
        }

        return $components;
    }

    public static function isUrl(string $value): bool
    {
        return (bool) preg_match('#^https?://#i', trim($value));
    }

    /** @throws HeaderSampleFailed */
    public static function upload(ChannelAccount $account, string $url, string $format): string
    {
        if (MetaResumableUpload::appId() === '') {
            throw new HeaderSampleFailed(__('La plataforma no tiene el ID de la app de Meta (Plataforma → Ajustes): sin él no se puede subir el archivo de ejemplo del encabezado.'));
        }
        [$bytes, $type] = self::download($url, $format);

        try {
            return MetaResumableUpload::handle((string) $account->credential('access_token'), $bytes, $type, self::fileName($url, $type));
        } catch (MetaUploadFailed $e) {
            throw new HeaderSampleFailed($e->reason === MetaUploadFailed::CONNECTION
                ? __('No se pudo subir el archivo de ejemplo del encabezado a Meta: no respondió. Vuelve a intentarlo en un momento.')
                : __('No se pudo subir el archivo de ejemplo del encabezado a Meta: :msg', ['msg' => $e->getMessage()]));
        }
    }

    /**
     * @return array{0: string, 1: string} bytes y tipo
     *
     * @throws HeaderSampleFailed
     */
    private static function download(string $url, string $format): array
    {
        $kind = __(match ($format) {
            'IMAGE' => 'una imagen JPG o PNG',
            'VIDEO' => 'un video MP4',
            default => 'un PDF',
        });
        $limit = self::MAX_BYTES[$format];
        try {
            $response = SafeHttp::for($url)->timeout(20)->withOptions(['on_headers' => function ($headers) use ($limit): void {
                if ((int) $headers->getHeaderLine('Content-Length') > $limit) {
                    throw new \RuntimeException('too_large');
                }
            }])->get($url);
        } catch (UnsafeUrl) {
            throw new HeaderSampleFailed(__('La dirección del archivo de ejemplo debe ser pública y empezar por https.'));
        } catch (Throwable $e) {
            $tooLarge = false;
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $tooLarge = $tooLarge || $cause->getMessage() === 'too_large';
            }
            throw new HeaderSampleFailed($tooLarge
                ? __('El archivo de ejemplo pesa más de :mb MB, lo máximo para :kind.', ['mb' => intdiv($limit, 1024 * 1024), 'kind' => $kind])
                : __('No se pudo descargar el archivo de ejemplo del encabezado: revisa que la dirección abra en el navegador.'));
        }
        if (! $response->successful()) {
            throw new HeaderSampleFailed(__('No se pudo descargar el archivo de ejemplo del encabezado: la dirección responde :status.', ['status' => $response->status()]));
        }
        $bytes = $response->body();
        if ($bytes === '') {
            throw new HeaderSampleFailed(__('El archivo de ejemplo del encabezado está vacío.'));
        }
        if (strlen($bytes) > $limit) {
            throw new HeaderSampleFailed(__('El archivo de ejemplo pesa más de :mb MB, lo máximo para :kind.', ['mb' => intdiv($limit, 1024 * 1024), 'kind' => $kind]));
        }
        $type = self::type($response, $bytes);
        if (! in_array($type, self::TYPES[$format], true)) {
            throw new HeaderSampleFailed(__('El archivo de ejemplo del encabezado debe ser :kind.', ['kind' => $kind]));
        }

        return [$bytes, $type];
    }

    /** El tipo del encabezado de la respuesta o, si es genérico, el de los primeros bytes. */
    private static function type(Response $response, string $bytes): string
    {
        $header = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $header = $header === 'image/jpg' ? 'image/jpeg' : $header;
        if ($header !== '' && ! in_array($header, ['application/octet-stream', 'binary/octet-stream', 'application/binary'], true)) {
            return $header;
        }

        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG") => 'image/png',
            str_starts_with($bytes, '%PDF') => 'application/pdf',
            substr($bytes, 4, 4) === 'ftyp' => 'video/mp4',
            default => $header,
        };
    }

    private static function fileName(string $url, string $type): string
    {
        $base = basename((string) parse_url($url, PHP_URL_PATH));
        $base = preg_replace('/[^A-Za-z0-9._-]/', '', $base) ?? '';
        if ($base === '' || ! str_contains($base, '.')) {
            $base = 'ejemplo.'.match ($type) {
                'image/png' => 'png',
                'video/mp4' => 'mp4',
                'application/pdf' => 'pdf',
                default => 'jpg',
            };
        }

        return mb_substr($base, 0, 100);
    }
}
