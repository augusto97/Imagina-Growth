<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http\Public;

use App\Domain\Inbox\Media\InboxMedia;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /m/{token}/{nombre}` (0.9.0): el archivo que el equipo manda desde la bandeja, para que WhatsApp (Meta o Imagina
 * Whats) lo descargue. Sin sesión: lo protege la firma de la URL, que vence en un día (`InboxMedia::publicUrl`), y el
 * token cifrado con la ruta. Solo sirve archivos enviados (`inbox/{espacio}/out/…`), nunca lo que mandó un cliente.
 */
final class InboxMediaPublicController
{
    public function __invoke(string $token, string $name): StreamedResponse
    {
        $path = InboxMedia::pathFromToken($token);
        abort_if($path === null || ! Storage::disk(InboxMedia::DISK)->exists($path), 404);
        $extension = '.'.pathinfo($path, PATHINFO_EXTENSION);
        $mime = collect(array_keys(InboxMedia::SENDABLE))->first(fn (string $m) => InboxMedia::extension($m) === $extension);

        return Storage::disk(InboxMedia::DISK)->response($path, $name, [
            'Content-Type' => is_string($mime) ? $mime : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ], 'inline');
    }
}
