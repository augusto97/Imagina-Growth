<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * **La** carga reanudable de Meta (Graph API): sube unos bytes y devuelve el identificador `h` que Meta pide en lugar de
 * una URL. La usan el ejemplo del encabezado de una plantilla (`MetaHeaderSample`, E14) y la foto del perfil de WhatsApp
 * Business (`WhatsAppProfile`, 0.32.0, C11).
 *
 * 1. `POST /{app-id}/uploads?file_name=&file_length=&file_type=` → `{"id": "upload:…"}` (la sesión de carga).
 * 2. `POST /{upload:…}` con `file_offset: 0` y los bytes → `{"h": "…"}`.
 *
 * El token va en el encabezado `Authorization: OAuth …`, nunca en la URL ni en el registro. Guía de Meta:
 * https://developers.facebook.com/docs/graph-api/guides/upload
 */
final class MetaResumableUpload
{
    /** El ID de la app de Meta de la plataforma (Plataforma → Ajustes), o '' si no está. */
    public static function appId(): string
    {
        return trim((string) (config('igr-messaging.meta.app_id') ?: config('igr-connections.meta.app_id')));
    }

    /**
     * @throws MetaUploadFailed
     */
    public static function handle(string $token, string $bytes, string $type, string $name): string
    {
        $appId = self::appId();
        if ($appId === '') {
            throw new MetaUploadFailed(MetaUploadFailed::NO_APP);
        }
        try {
            $session = Http::withToken($token, 'OAuth')->asForm()->acceptJson()->timeout(20)
                ->withQueryParameters(['file_name' => $name, 'file_length' => strlen($bytes), 'file_type' => $type])
                ->post(self::url($appId.'/uploads'));
            $id = $session->json('id');
            if (! $session->successful() || ! is_string($id) || ! str_starts_with($id, 'upload:')) {
                throw new MetaUploadFailed(MetaUploadFailed::META, self::metaMessage($session));
            }
            $upload = Http::withHeaders(['Authorization' => 'OAuth '.$token, 'file_offset' => '0'])->acceptJson()->timeout(60)
                ->withBody($bytes, $type)->post(self::url($id));
            $handle = $upload->json('h');
            if (! $upload->successful() || ! is_string($handle) || $handle === '') {
                throw new MetaUploadFailed(MetaUploadFailed::META, self::metaMessage($upload));
            }
        } catch (ConnectionException) {
            throw new MetaUploadFailed(MetaUploadFailed::CONNECTION);
        }

        return $handle;
    }

    /** Lo que dijo Meta, en sus palabras (sin el token). */
    private static function metaMessage(Response $response): string
    {
        $message = $response->json('error.message');

        return is_string($message) && $message !== '' ? $message : __('Meta respondió :status', ['status' => $response->status()]);
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }
}
