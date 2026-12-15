<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\VerifiesWebhooks;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Un proveedor de correo por API con la cuenta propia del cliente (0.58.0): Brevo, Mailgun, Postmark, Resend o
 * SendGrid. Además de enviar y traducir sus avisos, sabe revisar la clave al conectar, registrar su webhook y decir si el
 * dominio del remitente está verificado en su panel. No guarda nada: quien lo llama (`ConnectApiEmail`,
 * `CheckApiEmailAccount`) guarda lo que devuelve.
 */
interface ApiEmailDriver extends ChannelDriver, VerifiesWebhooks
{
    /**
     * Revisa la clave con una lectura barata del proveedor y devuelve lo que se guarda además en la cuenta (la región,
     * el stream de marketing…). Lanza `ApiEmailSetupError` con el campo y el motivo si no sirve.
     *
     * @return array<string, mixed>
     */
    public function prepare(ApiEmailInput $input): array;

    /**
     * Credenciales que genera el hub para que el proveedor se identifique en el webhook (Brevo: un token; Postmark:
     * usuario y clave); [] si el proveedor firma con su propio secreto. Se guardan antes de registrar el webhook (Postmark
     * prueba la URL al crearlo).
     *
     * @return array<string, string>
     */
    public function webhookCredentials(): array;

    /** Registra (o actualiza) el webhook de la cuenta por la API del proveedor. Nunca lanza: devuelve el problema. */
    public function registerWebhook(ChannelAccount $account): WebhookRegistration;

    /** ¿Está verificado el dominio del remitente en el panel del proveedor? Nunca lanza. */
    public function domainStatus(ChannelAccount $account): ProviderDomain;

    /** ¿Quedó el webhook listo (con lo que hace falta para verificar los avisos)? */
    public function webhookReady(ChannelAccount $account): bool;

    /** Envía un correo ya traducido (`send` lo arma con `ApiEmail::from`). */
    public function sendEmail(ChannelAccount $account, OutgoingMessage $message, ApiEmail $email): SendResult;
}
