<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los errores que nadie redactó, en palabras de la persona (0.84.0). Laravel responde en inglés y con nombres internos
 * («Server Error», «No query results for model [App\Domain\…]», «The POST method is not supported for route…»): aquí salen con
 * qué pasó y qué hacer. Un mensaje propio del hub no se toca.
 *
 * Solo cambia el `message` de las respuestas que lee una persona. Lo que leen los programas sigue igual: el plugin de WordPress
 * (`/v1`), la API pública (`/api/v1`, que ya tiene su forma con `code`), los avisos de los proveedores y el MCP. El 401 tampoco
 * cambia: el panel lleva a la pantalla de entrar.
 */
final class ErrorTexts
{
    /** Mensajes de fábrica: ninguno dice qué hacer. */
    private const FACTORY = '/^(?:|Server Error|CSRF token mismatch\.|Not Found|Forbidden|This action is unauthorized\.|Invalid signature\.'
        .'|Too Many Attempts\.|Too Many Requests|Service Unavailable|The POST data is too large\.)$'
        .'|^No query results for model|^The route .+ could not be found|^The \w+ method is not supported/';

    private const PROGRAMS = ['v1/*', 'api/v1/*', 'webhooks/*', 'mcp', 'mcp/*', 'oauth/*', '.well-known/*'];

    public static function translate(Response $response, Request $request): Response
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400 || $response->getStatusCode() === 401 || $request->is(self::PROGRAMS)) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ! is_string($data['message'] ?? null) || self::own($data['message']) !== null) {
            return $response;
        }

        return $response->setData(['message' => self::for($response->getStatusCode())] + $data);
    }

    /** El mensaje, si lo escribió el hub para una persona; null si es uno de fábrica. */
    public static function own(string $message): ?string
    {
        return preg_match(self::FACTORY, $message) === 1 ? null : $message;
    }

    /** Qué pasó y qué hacer, por código. */
    public static function for(int $status): string
    {
        return match (true) {
            $status === 403 => __('This action is unauthorized.'),
            $status === 404 || $status === 410 => __('No encontramos esto. Puede que alguien lo haya borrado o que el enlace ya no sirva.'),
            $status === 405 => __('Esta acción ya no está disponible así. Recarga la página e inténtalo de nuevo.'),
            $status === 413 => __('Lo que intentas enviar pesa demasiado. Prueba con un archivo más liviano.'),
            $status === 419 => __('Tu sesión se renovó. Recarga la página e inténtalo de nuevo.'),
            $status === 429 => __('Demasiados intentos seguidos. Espera un momento e inténtalo de nuevo.'),
            $status === 503 => __('Estamos haciendo un ajuste. Inténtalo de nuevo en unos minutos.'),
            $status >= 500 => __('Algo falló de nuestro lado. Inténtalo de nuevo en un momento.'),
            default => __('No pudimos completar la acción. Inténtalo de nuevo en un momento.'),
        };
    }
}
