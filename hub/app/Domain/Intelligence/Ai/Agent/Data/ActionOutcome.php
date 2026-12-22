<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Data;

/**
 * Lo que pasó al llamar una acción propia (0.22.0, `ActionCaller`): si salió bien (2xx), el código HTTP, cuánto tardó,
 * los valores leídos de la respuesta ({etiqueta: valor}) y, si falló, la clave del motivo. `preview` es el comienzo de la
 * respuesta (solo para la prueba del estudio; nunca va a los logs).
 */
final class ActionOutcome
{
    /** Las claves de los motivos de una falla. */
    public const ERRORS = ['timeout', 'unsafe_url', 'http_4xx', 'http_5xx', 'not_json', 'too_large', 'connection'];

    /** @param  array<string, mixed>  $values */
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $httpStatus,
        public readonly int $ms,
        public readonly array $values,
        public readonly ?string $error,
        public readonly ?string $preview = null,
    ) {}

    public static function failed(string $error, int $ms, ?int $httpStatus = null, ?string $preview = null): self
    {
        return new self(false, $httpStatus, $ms, [], $error, $preview);
    }

    /** El motivo en palabras para la persona del equipo (estudio e historial). */
    public static function errorText(?string $error): ?string
    {
        if ($error === null) {
            return null;
        }

        return match ($error) {
            'timeout' => __('El sistema tardó demasiado en responder.'),
            'unsafe_url' => __('La dirección no es pública o no se pudo resolver.'),
            'http_4xx' => __('El sistema rechazó la llamada: revisa la dirección, los datos y la autenticación.'),
            'http_5xx' => __('El sistema tuvo un error al responder.'),
            'not_json' => __('La respuesta no es JSON ni un texto corto.'),
            'too_large' => __('La respuesta es demasiado grande.'),
            'connection' => __('No se pudo conectar con el sistema.'),
            // La pone la limpieza (0.81.0), no la llamada: el cliente confirmó y nunca se supo qué contestó el sistema.
            'no_result' => __('No se supo si quedó hecho: revísalo en tu sistema antes de repetirlo.'),
            default => __('No se pudo completar la llamada.'),
        };
    }
}
