<?php

declare(strict_types=1);

namespace App\Domain\Connections\Support;

use RuntimeException;

/**
 * Error de una conexión, con un mensaje para el dueño del negocio. `reason` es un código corto que la SPA
 * traduce (`state`, `cancelled`, `exchange`, `scopes`, `expired`, `provider`, `not_configured`, `asset`,
 * `forbidden`); `permanent` dice si hay que volver a conectar (token revocado o vencido) o si fue una falla
 * pasajera del proveedor. El mensaje nunca lleva tokens.
 */
final class ConnectionError extends RuntimeException
{
    /**
     * `detail`: el código de error de la empresa (`redirect_uri_mismatch`, `invalid_client`…), solo letras minúsculas y
     * guion bajo, para decirle a la persona qué revisar (0.52.1). Nunca un mensaje ni datos de la cuenta.
     */
    public readonly ?string $detail;

    public function __construct(string $message, public readonly string $reason = 'provider', public readonly bool $permanent = false, ?string $detail = null)
    {
        parent::__construct($message);
        $this->detail = self::code($detail);
    }

    /** Un código de error de la empresa que se puede poner en la URL de vuelta, o null. */
    public static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z][a-z_]{1,39}$/', $value) === 1 ? $value : null;
    }

    public static function reconnect(string $provider): self
    {
        return new self(__('La conexión con :provider se cerró o venció. Vuelve a conectarla en Conexiones.', ['provider' => $provider]), 'expired', true);
    }

    public static function notConfigured(string $provider): self
    {
        return new self(__('Esta instalación todavía no tiene la app de :provider configurada. Quien administra la plataforma debe completarla; mientras tanto puedes pegar los datos a mano.', ['provider' => $provider]), 'not_configured');
    }
}
