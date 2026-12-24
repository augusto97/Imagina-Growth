<?php

declare(strict_types=1);

namespace App\Support\Net;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\ResponseInterface;

/**
 * Tope real de bytes de una descarga (0.67.0, seguridad E4). Revisar solo `Content-Length` no basta: una respuesta
 * `Transfer-Encoding: chunked` (sin ese encabezado) o que miente en él se bajaba entera a memoria y podía tumbar el
 * worker de la cola de todos los clientes. Aquí la descarga se corta **mientras llega**:
 *
 * - `on_headers`: si `Content-Length` ya dice más del tope, ni empieza.
 * - `progress`: curl avisa cada trozo que llega; al pasar el tope se lanza `ResponseTooLarge` y Guzzle aborta la
 *   transferencia (Guzzle 8 corta con cualquier excepción del callback).
 * - `decode_content` apagado: sin `Accept-Encoding`, el servidor manda el cuerpo tal cual y lo que cuenta `progress` es lo
 *   que queda en memoria (una «bomba gzip» de 1 MB que se descomprime en gigas no pasa). Si lo comprime sin que se lo
 *   pidan (hay cachés que guardan solo la copia en gzip), se descomprime aquí con el mismo tope (0.85.0, `Gunzip`).
 * - Al final, el tamaño del cuerpo recibido (también cubre las respuestas simuladas de las pruebas).
 *
 * Lo usa `SafeHttp` siempre (con `igr.outbound.max_response_mb` o el tope que pida cada uso) y las descargas que van a
 * hosts fijos con `Http` (los archivos de Meta y de Imagina Whats).
 */
final class ResponseCap
{
    public static function defaultBytes(): int
    {
        return max(1, (int) config('igr.outbound.max_response_mb', 20)) * 1024 * 1024;
    }

    /**
     * Las opciones de Guzzle que cortan la descarga al pasar `$maxBytes`.
     *
     * @return array<string, mixed>
     */
    public static function options(int $maxBytes): array
    {
        $max = max(1, $maxBytes);

        return [
            'decode_content' => false,
            'on_headers' => static function (ResponseInterface $response) use ($max): void {
                $length = $response->getHeaderLine('Content-Length');
                if ($length !== '' && (int) $length > $max) {
                    throw new ResponseTooLarge($max);
                }
            },
            'progress' => static function (int $downloadTotal, int $downloaded) use ($max): void {
                if ($downloaded > $max || $downloadTotal > $max) {
                    throw new ResponseTooLarge($max);
                }
            },
        ];
    }

    /** La petición con el tope: las opciones y la revisión del cuerpo recibido. */
    public static function apply(PendingRequest $request, int $maxBytes): PendingRequest
    {
        $max = max(1, $maxBytes);

        return $request->withOptions(self::options($max))->withResponseMiddleware(static function (ResponseInterface $response) use ($max): ResponseInterface {
            $size = $response->getBody()->getSize();
            if ($size !== null && $size > $max) {
                throw new ResponseTooLarge($max);
            }

            return self::decoded($response, $max);
        });
    }

    private static function decoded(ResponseInterface $response, int $max): ResponseInterface
    {
        if (! in_array(strtolower(trim($response->getHeaderLine('Content-Encoding'))), ['gzip', 'x-gzip'], true)) {
            return $response;
        }
        $body = (string) $response->getBody();
        // Un proxy que ya lo descomprimió y dejó la cabecera, o un archivo dañado: se queda como llegó.
        $plain = Gunzip::looksLike($body) ? Gunzip::upTo($body, $max) : null;
        if ($plain === null) {
            return $response->withBody(Utils::streamFor($body));
        }

        return $response->withoutHeader('Content-Encoding')->withoutHeader('Content-Length')->withBody(Utils::streamFor($plain));
    }
}
