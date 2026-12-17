<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use RuntimeException;

/**
 * Una respuesta de Imagina Base que no sirvió (0.64.0). `code` es el de Base (`api_token_invalid`, `api_read_only`,
 * `api_rate_limited`, `plan_limit_reached`, `forbidden`, `validation_failed`…) o uno propio (`connection`,
 * `unexpected_response`, `unsafe_url`); `retryAfter`, los segundos que pide Base antes de volver a intentar (429).
 *
 * Base responde `{code, message, data: {status, errors: {<slug>: motivo}}}` (0.65.1, `api-rest.md` §7 de la guía de
 * integraciones de Base): `errors` viene por **slug** del campo y se guarda en `$errors`.
 */
final class BaseApiException extends RuntimeException
{
    /** @param  array<string, string>  $errors  el motivo por slug del campo (`data.errors`) */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 0,
        public readonly ?int $retryAfter = null,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    /** El token ya no sirve (vencido, revocado, mal copiado) o el plan de Base no trae la API: hay que pegar otro. */
    public function isAuth(): bool
    {
        return $this->status === 401 || $this->errorCode === 'api_token_invalid' || $this->errorCode === 'unauthorized';
    }

    /** Un token «Solo lectura» intentó escribir. */
    public function isReadOnly(): bool
    {
        return $this->errorCode === 'api_read_only';
    }

    /** El rol de quien creó el token no tiene el permiso (`Tu rol no tiene ninguna de: manage_lists`). */
    public function isForbidden(): bool
    {
        return $this->errorCode === 'forbidden';
    }

    /** El plan de Base llegó a su límite de registros (el lote entero se rechaza). */
    public function isPlanLimit(): bool
    {
        return $this->errorCode === 'plan_limit_reached';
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

    /**
     * ¿El permiso que falta es crear listas o campos? (`forbidden` con `manage_lists` o `manage_fields` en el mensaje.)
     */
    public function missesListPermission(): bool
    {
        return $this->isForbidden() && preg_match('/manage_(lists|fields)/', $this->getMessage()) === 1;
    }

    /** El motivo en palabras para la pantalla (nunca el token ni datos de personas). */
    public function words(): string
    {
        return match (true) {
            $this->isAuth() => __('Imagina Base no reconoce la llave: venció, la borraron o tu plan de Base no trae la API. Crea una nueva en Base → Ajustes → API y pégala otra vez.'),
            $this->isReadOnly() => __('La llave de Imagina Base es solo de lectura. Crea una con permiso «Leer y escribir».'),
            $this->missesListPermission() => __('Tu usuario de Imagina Base no puede crear listas ni campos. Dale un rol con «Gestionar listas» y «Gestionar campos», o elige una lista que ya tenga los campos.'),
            $this->isForbidden() => __('Tu usuario de Imagina Base no tiene permiso para hacer esto. Revisa su rol en Base → Ajustes → Roles.'),
            $this->isPlanLimit() => __('Tu plan de Imagina Base llegó a su límite de registros. Amplía el plan en Base y volvemos a enviar solos.'),
            $this->errorCode === 'managed_field_locked' => __('Ese campo lo maneja Imagina Base (cobros, tiempos) y no se puede escribir. Quítalo de los datos que se envían.'),
            $this->errorCode === 'api_route_not_allowed' => __('Imagina Base no deja hacer esto por la API. Hazlo desde Base.'),
            $this->errorCode === 'api_token_tenant_mismatch' => __('La llave es de otra empresa de Imagina Base. Pega una de la empresa correcta.'),
            $this->isRateLimited() => __('Imagina Base pidió esperar un momento. Seguimos solos en unos minutos.'),
            $this->errorCode === 'connection' => __('No pudimos hablar con Imagina Base. Volvemos a intentar solos.'),
            $this->status === 403 => $this->getMessage() !== '' ? mb_substr($this->getMessage(), 0, 250) : __('Tu usuario de Imagina Base no tiene permiso para esa lista.'),
            $this->isNotFound() => __('La lista o el campo ya no existe en Imagina Base.'),
            $this->errors !== [] => mb_substr(implode(' ', array_values($this->errors)), 0, 250),
            default => mb_substr($this->getMessage() !== '' ? $this->getMessage() : __('Imagina Base no aceptó el cambio.'), 0, 250),
        };
    }
}
