<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Support\DnsResolver;

/**
 * En qué servicio está un correo (0.96.0, docs/diseno/correo-que-entra.md §2): quien lo conecta escribe su dirección y ve solo los pasos del suyo.
 * Lo dice el dominio, si es de los gratuitos, y si no, el registro MX. Con un filtro de correo por delante no se alcanza a saber: la persona lo
 * puede cambiar.
 */
final readonly class MailHost
{
    /** El gratuito de Google. */
    public const GMAIL = 'gmail';

    /** El de Google con el dominio del negocio: lo administra alguien, que puede tener apagado el reenvío. */
    public const WORKSPACE = 'workspace';

    /** El gratuito de Microsoft: Outlook.com, Hotmail. */
    public const OUTLOOK = 'outlook';

    /** El de Microsoft con el dominio del negocio: de entrada bloquea reenviar hacia afuera. */
    public const M365 = 'm365';

    /** El del hosting, Zoho, cPanel… */
    public const OTHER = 'other';

    public const ALL = [self::GMAIL, self::WORKSPACE, self::OUTLOOK, self::M365, self::OTHER];

    /** @param bool|null $receives ¿el dominio recibe correos? Null si no se pudo mirar ahora */
    private function __construct(public ?string $provider, public ?bool $receives) {}

    public static function of(string $email): self
    {
        $domain = strtolower(trim(substr((string) strrchr($email, '@'), 1)));
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            return new self(self::GMAIL, true);
        }
        if (preg_match('/^(?:outlook|hotmail|live|msn)\.[a-z]{2,3}(?:\.[a-z]{2})?$/', $domain) === 1) {
            return new self(self::OUTLOOK, true);
        }
        $hosts = app(DnsResolver::class)->mx($domain);
        if ($hosts === null || $hosts === []) {
            return new self(null, $hosts === null ? null : false);
        }
        $with = fn (string $pattern): bool => preg_grep($pattern, $hosts) !== [];

        return new self(match (true) {
            $with('/(?:^|\.)google(?:mail)?\.com$/') => self::WORKSPACE,
            $with('/\.(?:mail\.protection\.outlook\.com|mx\.microsoft)$/') => self::M365,
            default => self::OTHER,
        }, true);
    }

    /** Los dos de Google piden confirmar la dirección a la que se reenvía. */
    public static function asksToConfirm(?string $provider): bool
    {
        return $provider === self::GMAIL || $provider === self::WORKSPACE;
    }
}
