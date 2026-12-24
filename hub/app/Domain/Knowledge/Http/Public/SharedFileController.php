<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Http\Public;

use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Support\SendableFiles;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /m/archivo/{fuente}/{nombre}` (0.87.0): el archivo que el agente o el equipo comparte por un canal que no recibe archivos
 * (`SendableFiles::link`). Sin sesión: lo protege la firma de la dirección. Entrega el último archivo, con su nombre de ahora, y
 * solo mientras siga marcado: al quitar la marca o borrarlo, el enlace deja de abrir.
 */
final class SharedFileController
{
    public function __invoke(string $source): StreamedResponse
    {
        $file = SendableFiles::shared($source);
        abort_if($file === null, 404, __('Este archivo ya no está disponible. Pídelo de nuevo en el chat donde lo recibiste.'));

        return Storage::disk(IndexKnowledgeSource::DISK)->response($file->path, $file->name, [
            'Content-Type' => $file->mime,
            // Cada vez se pregunta: si lo reemplazan o le quitan la marca, un navegador no debe seguir mostrando el de antes.
            'Cache-Control' => 'private, no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ], 'inline');
    }
}
