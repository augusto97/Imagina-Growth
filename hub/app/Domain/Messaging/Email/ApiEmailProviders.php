<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ContactLinkToken;

/**
 * Los proveedores de correo por API con la cuenta propia del cliente (0.58.0, modulos.md M07): cada uno verifica el
 * dominio en su panel, manda entregas, rebotes, quejas y aperturas a `/webhooks/email/{proveedor}/{cuenta}` y se paga
 * por plan allá (sin costo estimado, como SMTP).
 */
final class ApiEmailProviders
{
    public const BREVO = 'brevo';

    public const MAILGUN = 'mailgun';

    public const POSTMARK = 'postmark';

    public const RESEND = 'resend';

    public const SENDGRID = 'sendgrid';

    public const ALL = [self::BREVO, self::MAILGUN, self::POSTMARK, self::RESEND, self::SENDGRID];

    /** Nombre comercial (los textos de la SPA tienen los suyos en `channels.providers.*`). */
    public const NAMES = [self::BREVO => 'Brevo', self::MAILGUN => 'Mailgun', self::POSTMARK => 'Postmark', self::RESEND => 'Resend', self::SENDGRID => 'SendGrid'];

    /** Proveedores con región de EE. UU. o de la UE en la API. */
    public const REGIONS = ['us', 'eu'];

    public static function is(?string $provider): bool
    {
        return in_array($provider, self::ALL, true);
    }

    public static function name(string $provider): string
    {
        return self::NAMES[$provider] ?? $provider;
    }

    /** El driver de la cuenta si es uno de estos proveedores. */
    public static function driverFor(ChannelAccount $account): ?ApiEmailDriver
    {
        if (! self::is($account->provider)) {
            return null;
        }
        $driver = app(DriverRegistry::class)->for($account->provider);

        return $driver instanceof ApiEmailDriver ? $driver : null;
    }

    /** La URL del aviso de la cuenta (también la que se pega a mano si el proveedor no deja registrarla). */
    public static function webhookUrl(ChannelAccount $account): string
    {
        return ContactLinkToken::base().'/webhooks/email/'.$account->provider.'/'.$account->publicId();
    }
}
