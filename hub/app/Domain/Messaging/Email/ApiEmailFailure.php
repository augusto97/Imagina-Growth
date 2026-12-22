<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Support\ChannelFault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * **La** regla de los errores de envío de las API de correo (0.58.0): 401 y 403 no se reintentan («La clave ya no sirve
 * o no tiene permiso para enviar»); 429, 5xx y la red sí; el dominio sin verificar no se reintenta y dice qué hacer; lo
 * demás (un dato que el proveedor rechaza) no se reintenta, con su motivo. El código del proveedor queda en `error_code`.
 */
final class ApiEmailFailure
{
    public const KEY = 'api_key';

    public const DOMAIN = 'domain_not_verified';

    public const CONNECTION = 'connection';

    /** @param bool $idempotent el proveedor descarta el repetido por su clave: se reintenta aunque no haya respondido (0.78.0) */
    public static function connection(string $provider, ConnectionException $e, bool $idempotent = false): SendResult
    {
        $name = ApiEmailProviders::name($provider);
        $retry = (string) __('Sin conexión con :provider. Se reintenta.', ['provider' => $name]);

        return $idempotent ? SendResult::failed($retry, self::CONNECTION, true) : LostAnswer::http($name, $e, $retry);
    }

    /**
     * @param  string|null  $code  el código del proveedor, si lo trae
     * @param  bool  $domain  el proveedor dijo que el remitente o su dominio no están verificados
     */
    public static function from(string $provider, Response $response, ?string $code = null, bool $domain = false, ?string $detail = null): SendResult
    {
        $status = $response->status();
        $detail = ProviderText::clean($detail);
        $code = ProviderText::code($code) ?? (string) $status;
        if ($domain) {
            return SendResult::failed(self::domainMessage($provider).self::suffix($detail), ProviderText::code(self::DOMAIN.':'.$code), false);
        }
        if ($status === 401 || $status === 403) {
            return SendResult::failed(self::keyMessage().self::suffix($detail), $code, false, $status === 401 ? ChannelFault::AUTH : ChannelFault::PERMISSION);
        }
        if ($status === 429 || $response->serverError()) {
            return SendResult::failed(__(':provider no recibió el correo por ahora (:status). Se reintenta.', ['provider' => ApiEmailProviders::name($provider), 'status' => $status]).self::suffix($detail), $code, true);
        }

        return SendResult::failed($detail ?? __(':provider rechazó el correo (:status).', ['provider' => ApiEmailProviders::name($provider), 'status' => $status]), $code, false, $status === 402 ? ChannelFault::BILLING : null);
    }

    public static function keyMessage(): string
    {
        return __('La clave ya no sirve o no tiene permiso para enviar.');
    }

    public static function domainMessage(string $provider): string
    {
        return __('El dominio del remitente no está verificado en :provider. Verifícalo en su panel y vuelve a intentar.', ['provider' => ApiEmailProviders::name($provider)]);
    }

    private static function suffix(?string $detail): string
    {
        return $detail !== null ? ' ('.$detail.')' : '';
    }
}
