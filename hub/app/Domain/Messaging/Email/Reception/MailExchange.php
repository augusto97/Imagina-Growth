<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Reception;

use App\Domain\Messaging\Support\DnsResolver;

/**
 * A dónde llega hoy el correo de un dominio, según su registro MX (0.96.0). Se mira antes de tocar nada: poner el de Amazon en un dominio
 * que ya recibe correo dejaría sin él a quien lo usa.
 */
final readonly class MailExchange
{
    /** Todavía no recibe. */
    public const NONE = 'none';

    /** Ya apunta a Amazon, en la región que es. */
    public const HERE = 'here';

    /** Apunta a Amazon, pero en otra región. */
    public const OTHER_REGION = 'other_region';

    /** Recibe en otra parte. */
    public const ELSEWHERE = 'elsewhere';

    /** No se pudo mirar ahora. */
    public const UNKNOWN = 'unknown';

    /** @param list<string> $hosts */
    private function __construct(public string $state, public array $hosts = []) {}

    public static function of(string $domain, string $region): self
    {
        $hosts = app(DnsResolver::class)->mx($domain);
        if ($hosts === null) {
            return new self(self::UNKNOWN);
        }
        $amazon = array_filter($hosts, fn (string $h): bool => preg_match('/^inbound-smtp\.[a-z0-9-]+\.amazonaws\.com$/', $h) === 1);

        return new self(match (true) {
            $hosts === [] => self::NONE,
            count($amazon) < count($hosts) => self::ELSEWHERE,
            in_array(Reception::mxHost($region), $amazon, true) => self::HERE,
            default => self::OTHER_REGION,
        }, $hosts);
    }
}
