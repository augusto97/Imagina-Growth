<?php

declare(strict_types=1);

namespace App\Support\Pii;

use Throwable;

/**
 * Enmascara datos personales para logs y pantallas (CLAUDE.md §6: nunca se
 * escriben en logs en claro).
 */
final class Pii
{
    /**
     * Claves que se consideran datos personales en cualquier nivel de un arreglo, comparadas ya normalizadas
     * (`key()`: minúsculas y `snake_case`, así `Email`, `firstName` y `first-name` cuentan igual).
     */
    private const KEYS = [
        'email', 'e_mail', 'mail', 'phone', 'mobile', 'telephone', 'first_name', 'last_name', 'full_name', 'name', 'surname',
        'company', 'address', 'address_1', 'address_2', 'postcode', 'ip', 'user_agent', 'password', 'token', 'secret', 'message',
        'authorization', 'cookie', 'api_key', 'access_key', 'private_key', 'secret_key',
        'nombre', 'apellido', 'correo', 'telefono', 'celular', 'direccion',
    ];

    /**
     * Las mismas con un prefijo (`customer_email`, `billingPhone`, `client_ip`, `access_token`, `webhook_secret`,
     * `customer_name`). Solo cuentan con un texto o un arreglo: `has_email = true` o un conteo no es un dato personal,
     * y `product_name` o `template_name` tampoco.
     */
    private const SUFFIX = '/_(email|e_mail|phone|mobile|telephone|password|passwd|token|secret|signature|ip|address|user_agent|correo|telefono|celular|direccion)$'
        .'|^(customer|contact|billing|shipping|full|first|last|given|family|user|nick|sender|recipient)_name$/';

    public static function mask(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = is_string($key) && self::personal($key, $item)
                    ? self::maskString(is_scalar($item) ? (string) $item : (json_encode($item) ?: ''))
                    : (is_array($item) ? self::mask($item) : $item);
            }

            return $out;
        }

        return is_string($value) ? self::maskString($value) : $value;
    }

    /** ¿Esa clave con ese valor es un dato personal o un secreto? */
    public static function personal(string $key, mixed $value): bool
    {
        $key = self::key($key);
        if (in_array($key, self::KEYS, true)) {
            return true;
        }

        return (is_string($value) || is_array($value)) && preg_match(self::SUFFIX, $key) === 1;
    }

    /** `billingPhone`, `Billing-Phone` y `billing_phone` → `billing_phone`. */
    public static function key(string $key): string
    {
        $snake = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key);

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($snake)), '_');
    }

    public static function maskString(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (str_contains($value, '@')) {
            return self::maskEmail($value);
        }
        if (preg_match('/^\+?[0-9 ()-]{7,}$/', $value)) {
            return self::maskPhone($value);
        }
        $len = mb_strlen($value);

        return mb_substr($value, 0, 1).str_repeat('*', max(2, min($len - 1, 8)));
    }

    /**
     * Quita correos y secuencias largas de dígitos (teléfonos, documentos) de un
     * texto libre, como un mensaje de error, sin destruir el resto. Desde la
     * 0.69.9 también los tokens (`redactSecrets`).
     */
    public static function scrub(string $text): string
    {
        $text = self::redactSecrets($text);
        $text = (string) preg_replace_callback('/[^\s@"\'<>]+@[^\s@"\'<>]+\.[A-Za-z]{2,}/', fn ($m) => self::maskEmail($m[0]), $text);

        return (string) preg_replace_callback('/\+?\d[\d ()-]{6,}\d/', fn ($m) => self::maskPhone($m[0]), $text);
    }

    /**
     * Quita los tokens de un texto (0.69.9): un error de red trae la URL pedida y la paginación de Meta trae el
     * `access_token` en `paging.next`. Tapa los valores de `access_token`, `client_secret`, `refresh_token`,
     * `appsecret_proof` y cualquier clave que termine en `token` de una URL, lo que sigue a `Bearer` y los tokens de
     * Meta sueltos (`EAA…`).
     */
    public static function redactSecrets(string $text): string
    {
        $text = (string) preg_replace('/\b([A-Za-z_]*token|client_secret|appsecret_proof)=[^&\s"\'<>]+/i', '$1=[oculto]', $text);
        $text = (string) preg_replace('/\b(Bearer|OAuth)\s+[A-Za-z0-9._~+\/=-]{8,}/', '$1 [oculto]', $text);

        return (string) preg_replace('/\bEAA[A-Za-z0-9]{20,}/', '[oculto]', $text);
    }

    /**
     * El mensaje de una excepción para un log: sin correos ni teléfonos (`scrub`) y cortado. Un error de SQL, de
     * ClickHouse o de un proveedor puede traer los datos de la consulta o de la respuesta; nunca va crudo a un log.
     */
    public static function error(Throwable $e, int $max = 300): string
    {
        return mb_substr(self::scrub($e->getMessage()), 0, $max);
    }

    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $dot = strrpos($domain, '.');
        $host = $dot === false ? $domain : substr($domain, 0, $dot);
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1).str_repeat('*', max(2, mb_strlen($local) - 1))
            .'@'.mb_substr($host, 0, 1).str_repeat('*', max(2, mb_strlen($host) - 1)).$tld;
    }

    public static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($digits) < 6) {
            return str_repeat('*', strlen($digits));
        }
        $prefix = str_starts_with($phone, '+') ? '+'.substr($digits, 0, 2) : substr($digits, 0, 2);

        return $prefix.str_repeat('*', strlen($digits) - 5).substr($digits, -3);
    }
}
