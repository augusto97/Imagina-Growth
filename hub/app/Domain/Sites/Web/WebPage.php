<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

/** Lo que pasó al abrir una página de una web (0.95.0, `ReadPage`): la página, o por qué no se pudo leer. */
final class WebPage
{
    public const NOT_FOUND = 'not_found';

    public const UNREACHABLE = 'unreachable';

    public const TIMEOUT = 'timeout';

    public const TOO_LARGE = 'too_large';

    public const HTTP_ERROR = 'http_error';

    public const BLOCKED = 'blocked';

    public const PASSWORD = 'password';

    /** Lleva a una red social o a la tienda de otro: no se abre. */
    public const ELSEWHERE = 'elsewhere';

    /**
     * @param  string  $url  la última, después de seguir a dónde lleva
     * @param  array<string, string>  $headers  en minúsculas
     * @param  string|null  $reason  por qué no se pudo leer; null si se leyó
     */
    public function __construct(
        public readonly string $url,
        public readonly ?string $reason = null,
        public readonly int $status = 0,
        public readonly string $html = '',
        public readonly array $headers = [],
        public readonly ?string $firewall = null,
        public readonly ?string $ip = null,
    ) {}
}
