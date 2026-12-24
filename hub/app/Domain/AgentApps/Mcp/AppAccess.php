<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use SensitiveParameter;

/**
 * A dónde se le habla a una app y con qué clave (0.90.0). El enlace suele traer la clave adentro: los dos son secretos y no salen ni al
 * imprimir el objeto.
 */
final class AppAccess
{
    /** @param  array<string, string>  $headers  con lo que nos deja entrar */
    public function __construct(#[SensitiveParameter] public readonly string $url, #[SensitiveParameter] public readonly array $headers = []) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['host' => self::host($this->url)];
    }

    /** Lo único que se puede mostrar de un enlace. */
    public static function host(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower(rtrim($host, '.')) : '';
    }
}
