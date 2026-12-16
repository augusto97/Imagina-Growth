<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use RuntimeException;

/**
 * Una respuesta de Imagina Base que no sirvió (0.64.0). `code` es el de Base (`api_token_invalid`, `api_read_only`,
 * `api_rate_limited`, `not_found`…) o uno propio (`connection`, `unexpected_response`, `unsafe_url`); `retryAfter`, los
 * segundos que pide Base antes de volver a intentar (429).
 */
final class BaseApiException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 0, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    /** El token ya no sirve (vencido, revocado o borrado): hay que pegar otro. */
    public function isAuth(): bool
    {
        return $this->status === 401 || $this->errorCode === 'api_token_invalid';
    }

    public function isReadOnly(): bool
    {
        return $this->errorCode === 'api_read_only' || $this->errorCode === 'api_route_not_allowed';
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429 || $this->errorCode === 'api_rate_limited' || $this->errorCode === 'local_rate_limited';
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    /** Pasajero: vale la pena reintentar más tarde. */
    public function isTemporary(): bool
    {
        return $this->isRateLimited() || $this->status >= 500 || $this->errorCode === 'connection';
    }

    /** El motivo en palabras para la pantalla (nunca el token ni datos de personas). */
    public function words(): string
    {
        return match (true) {
            $this->isAuth() => __('Imagina Base no reconoce la llave. Crea una nueva en Base → Ajustes → API y pégala otra vez.'),
            $this->isReadOnly() => __('La llave de Imagina Base es solo de lectura. Crea una con permiso completo.'),
            $this->isRateLimited() => __('Imagina Base pidió esperar un momento. Seguimos solos en unos minutos.'),
            $this->errorCode === 'connection' => __('No pudimos hablar con Imagina Base. Volvemos a intentar solos.'),
            $this->status === 403 => __('Tu usuario de Imagina Base no tiene permiso para esa lista.'),
            $this->isNotFound() => __('La lista o el campo ya no existe en Imagina Base.'),
            default => mb_substr($this->getMessage() !== '' ? $this->getMessage() : __('Imagina Base no aceptó el cambio.'), 0, 250),
        };
    }
}
