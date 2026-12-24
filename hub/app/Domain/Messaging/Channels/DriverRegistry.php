<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Messaging\Channels\Drivers\BrevoDriver;
use App\Domain\Messaging\Channels\Drivers\BulkGateSmsDriver;
use App\Domain\Messaging\Channels\Drivers\DemoDriver;
use App\Domain\Messaging\Channels\Drivers\ImaginaWhatsDriver;
use App\Domain\Messaging\Channels\Drivers\InfobipSmsDriver;
use App\Domain\Messaging\Channels\Drivers\LinkedInPageDriver;
use App\Domain\Messaging\Channels\Drivers\MailboxDriver;
use App\Domain\Messaging\Channels\Drivers\MailgunDriver;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Channels\Drivers\MetaInstagramDriver;
use App\Domain\Messaging\Channels\Drivers\MetaMessengerDriver;
use App\Domain\Messaging\Channels\Drivers\PlatformMailDriver;
use App\Domain\Messaging\Channels\Drivers\PostmarkDriver;
use App\Domain\Messaging\Channels\Drivers\ResendDriver;
use App\Domain\Messaging\Channels\Drivers\SendGridDriver;
use App\Domain\Messaging\Channels\Drivers\SesDriver;
use App\Domain\Messaging\Channels\Drivers\SmtpDriver;
use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Channels\Drivers\WebChatDriver;
use App\Domain\Messaging\Channels\Drivers\WebPushDriver;
use App\Domain\Messaging\Channels\Drivers\ZenderDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use InvalidArgumentException;

/** Proveedor → driver (hub/CLAUDE.md §8). */
final class DriverRegistry
{
    public const PROVIDERS = [
        'ses' => SesDriver::class,
        'smtp' => SmtpDriver::class,
        'meta_cloud' => MetaCloudDriver::class,
        'zender' => ZenderDriver::class,
        'imagina_whats' => ImaginaWhatsDriver::class,
        'twilio' => TwilioSmsDriver::class,
        'meta_messenger' => MetaMessengerDriver::class,
        'meta_instagram' => MetaInstagramDriver::class,
        // Respaldo de los correos transaccionales por el correo de la plataforma (lote 0.4.0): sin cuenta guardada.
        'platform_mail' => PlatformMailDriver::class,
        // Chat de la web (0.21.0): una cuenta por sitio, sin proveedor externo.
        'web' => WebChatDriver::class,
        // Avisos del navegador a compradores (0.57.0): una cuenta por sitio con sus llaves VAPID.
        'web_push' => WebPushDriver::class,
        // WhatsApp de la demo de validación (`igr:seed-demo --validacion`): no envía nada y en producción falla.
        'demo' => DemoDriver::class,
        // 0.58.0 SMS: Infobip y BulkGate con la cuenta propia del cliente.
        'infobip' => InfobipSmsDriver::class,
        'bulkgate' => BulkGateSmsDriver::class,
        // 0.58.0 correo: la cuenta propia del cliente en Brevo, Mailgun, Postmark, Resend o SendGrid (Email\ApiEmailProviders).
        'brevo' => BrevoDriver::class,
        'mailgun' => MailgunDriver::class,
        'postmark' => PostmarkDriver::class,
        'resend' => ResendDriver::class,
        'sendgrid' => SendGridDriver::class,
        // 0.66.0: la página de LinkedIn, solo para sus comentarios (no manda mensajes).
        'linkedin_page' => LinkedInPageDriver::class,
        // 0.96.0: una dirección que recibe los correos que el negocio reenvía. No envía: lo que se responde sale por su correo.
        ChannelAccount::MAILBOX => MailboxDriver::class,
    ];

    /** @var array<string, string> proveedor → canal */
    public const CHANNEL = ['ses' => 'email', 'smtp' => 'email', 'meta_cloud' => 'whatsapp', 'zender' => 'whatsapp', 'imagina_whats' => 'whatsapp', 'twilio' => 'sms', 'meta_messenger' => 'messenger', 'meta_instagram' => 'instagram', 'platform_mail' => 'email', 'web' => 'web', 'web_push' => 'push', 'demo' => 'whatsapp',
        // 0.58.0 SMS
        'infobip' => 'sms', 'bulkgate' => 'sms',
        // 0.58.0 correo
        'brevo' => 'email', 'mailgun' => 'email', 'postmark' => 'email', 'resend' => 'email', 'sendgrid' => 'email',
        // 0.66.0 comentarios de la página de LinkedIn
        'linkedin_page' => 'linkedin',
        // 0.96.0 correo que entra
        ChannelAccount::MAILBOX => 'email',
    ];

    /** Qué puede enviar el hub por la cuenta (según su proveedor). */
    public function capabilitiesOf(ChannelAccount $account): ChannelCapabilities
    {
        return $this->for($account->provider)->capabilities();
    }

    public function for(string $provider): ChannelDriver
    {
        $class = self::PROVIDERS[$provider] ?? throw new InvalidArgumentException("Proveedor desconocido: {$provider}");
        $driver = app($class);
        if (! $driver instanceof ChannelDriver) {
            throw new InvalidArgumentException("{$class} no es un ChannelDriver");
        }

        return $driver;
    }
}
