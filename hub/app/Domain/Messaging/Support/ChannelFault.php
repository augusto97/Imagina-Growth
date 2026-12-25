<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Email\ApiEmailFailure;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Email\Mailbox\MailSilence;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * ¿De quién es la falla de un envío? (0.77.0, modulos.md M07) `of()` dice qué le pasa a la **cuenta** (la clave, el permiso, el
 * saldo, una sanción, el número) o null si la falla es de la persona, del mensaje, de la plantilla o un tropiezo del
 * proveedor (5xx, red, límite de velocidad). Los códigos de Meta salen de
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes
 *
 * `message()` es el motivo en palabras para el dueño: nunca el texto del proveedor, que puede traer una clave o un teléfono.
 */
final class ChannelFault
{
    /** La clave, el token o la contraseña ya no sirven. */
    public const AUTH = 'auth';

    /** La conexión no tiene permiso para enviar. */
    public const PERMISSION = 'permission';

    /** Sin saldo, sin método de pago o el plan del proveedor no alcanza. */
    public const BILLING = 'billing';

    /** El proveedor suspendió o restringió la cuenta. */
    public const BLOCKED = 'blocked';

    /** Meta frenó el número por bloqueos y marcas de spam. */
    public const LIMITED = 'limited';

    /** El número o el remitente ya no está activo en el proveedor. */
    public const NUMBER = 'number';

    /** El dominio del remitente no está verificado. */
    public const DOMAIN = 'domain';

    /** El teléfono se desvinculó de WhatsApp Web (Imagina Whats). */
    public const PHONE = 'phone';

    /** WhatsApp bloqueó el número (Imagina Whats). */
    public const BANNED = 'banned';

    /** Alguien apagó el número en Imagina Whats. */
    public const OFF = 'off';

    /** Falta un dato de la conexión o está mal escrito. */
    public const SETTINGS = 'settings';

    /** A una dirección que recibe correos dejó de llegarle lo de siempre (0.96.0): lo ve `MailSilence`, no un envío. */
    public const QUIET = 'quiet';

    /** Con estas, tres envíos seguidos: una sola puede ser de ese mensaje. Las demás son inequívocas. */
    private const NEEDS_MORE = [self::PERMISSION, self::SETTINGS];

    /** Meta acepta el mensaje y avisa después que no salió: que lo reciba no prueba nada, solo que lo entregue. */
    public const LATE = [self::BILLING, self::BLOCKED, self::LIMITED];

    private const META_CLOUD = [
        '190' => self::AUTH, '0' => self::AUTH, '401' => self::AUTH,
        '3' => self::PERMISSION, '10' => self::PERMISSION, '200' => self::PERMISSION, '131005' => self::PERMISSION, '403' => self::PERMISSION,
        '131042' => self::BILLING,
        '368' => self::BLOCKED, '131031' => self::BLOCKED,
        '131048' => self::LIMITED,
        '131045' => self::NUMBER, '133010' => self::NUMBER,
    ];

    /** Messenger e Instagram: 10 y 200 casi siempre son de la persona (la ventana, un bloqueo) y los decide el driver. */
    private const META_SOCIAL = ['190' => self::AUTH, '401' => self::AUTH, '368' => self::BLOCKED, '230' => self::PERMISSION];

    private const IMAGINA_WHATS = [
        'unauthenticated' => self::AUTH, 'missing_ability' => self::PERMISSION,
        'insufficient_credits' => self::BILLING, 'feature_not_in_plan' => self::BILLING, 'iw_insufficient_credits' => self::BILLING,
        'account_suspended' => self::BLOCKED, 'workspace_inactive' => self::BLOCKED, 'workspace_pending_review' => self::BLOCKED, 'sending_blocked' => self::BLOCKED,
        'no_wa_account' => self::PHONE, 'wa_account_disabled' => self::OFF, 'wa_account_unavailable' => self::PHONE, 'iw_channel_unavailable' => self::PHONE,
    ];

    private const EMAIL = [
        // SMTP: el servidor no acepta el usuario o la contraseña (RFC 4954). Un 550 o 554 puede ser de la persona: no cuenta.
        'smtp_530' => self::AUTH, 'smtp_534' => self::AUTH, 'smtp_535' => self::AUTH, 'smtp_538' => self::AUTH,
        'not_enough_credits' => self::BILLING, 'monthly_quota_exceeded' => self::BILLING, '402' => self::BILLING,
        // Amazon SES es de la plataforma.
        'ses_not_configured' => self::SETTINGS, 'AccountSuspendedException' => self::BLOCKED, 'SendingPausedException' => self::BLOCKED,
        'MailFromDomainNotVerifiedException' => self::DOMAIN,
    ];

    private const SMS = [
        '401' => self::AUTH, '403' => self::PERMISSION,
        // Twilio: https://www.twilio.com/docs/api/errors
        '20003' => self::AUTH, '20005' => self::BLOCKED, '30002' => self::BLOCKED, '21606' => self::NUMBER, '21659' => self::NUMBER,
        'REJECTED_NOT_ENOUGH_CREDITS' => self::BILLING, 'low_credit' => self::BILLING,
    ];

    /** Los datos de la conexión: iguales en todos los proveedores. */
    private const COMMON = [
        'not_configured' => self::SETTINGS, 'dns_unresolved' => self::SETTINGS, 'https_required' => self::SETTINGS, 'invalid_url' => self::SETTINGS,
        'url_not_public' => self::SETTINGS,
    ];

    /** Qué le pasa a la cuenta, o null si la falla no es suya. */
    public static function of(string $provider, SendResult $result): ?string
    {
        if ($result->ok || $result->retryAt !== null) {
            return null;
        }

        return $result->fault ?? self::fromCode($provider, $result->errorCode);
    }

    /** Lo mismo con el código que llega después, en el aviso del proveedor. */
    public static function fromCode(string $provider, ?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }
        if ($provider !== 'ses' && str_starts_with($code, ApiEmailFailure::DOMAIN)) {
            return self::DOMAIN;
        }
        $known = match (true) {
            $provider === 'meta_cloud' => self::META_CLOUD,
            in_array($provider, ['meta_messenger', 'meta_instagram'], true) => self::META_SOCIAL,
            $provider === ChannelAccount::IMAGINA_WHATS => self::IMAGINA_WHATS,
            $provider === ChannelAccount::ZENDER => ['401' => self::AUTH, '403' => self::AUTH, 'zender_new_api' => self::SETTINGS],
            in_array($provider, ['smtp', 'ses'], true) || ApiEmailProviders::is($provider) => self::EMAIL,
            in_array($provider, ['twilio', 'infobip', 'bulkgate'], true) => self::SMS,
            default => [],
        };

        return $known[$code] ?? self::COMMON[$code] ?? null;
    }

    public static function certain(string $fault): bool
    {
        return ! in_array($fault, self::NEEDS_MORE, true);
    }

    /** Qué pasó y qué hacer, para la tarjeta de Conexiones, el aviso y la campaña en pausa. */
    public static function message(ChannelAccount $account, string $fault): string
    {
        $name = self::providerName($account);
        $meta = in_array($account->provider, ['meta_cloud', 'meta_messenger', 'meta_instagram'], true);
        if ($account->provider === 'ses') {
            return $fault === self::DOMAIN
                ? (string) __('El dominio de tu correo no está verificado. Copia los registros DNS que ves en Conexiones → Correo y pégalos donde compraste el dominio.')
                : (string) __('El correo de la plataforma no está saliendo. No tienes que hacer nada: avisa a quien la administra.');
        }

        return (string) match ($fault) {
            self::QUIET => MailSilence::message($account),
            self::AUTH => match (true) {
                $account->usesPastedToken() => __('Meta ya no acepta el token de esta conexión: venció o lo borraron. Toca «Cambiar token» y pega uno nuevo.'),
                $meta => __('El permiso que le diste a Meta ya no sirve. Vuelve a conectar tu cuenta: toma un minuto.'),
                $account->provider === 'smtp' => __('Tu servidor de correo no acepta el usuario o la contraseña. Vuelve a conectar el correo con los datos correctos.'),
                default => __(':provider ya no acepta la clave de esta conexión. Crea una nueva en tu cuenta de :provider, vuelve a conectar y pégala.', ['provider' => $name]),
            },
            // 0.81.0: el permiso con el nombre que tiene en cada empresa.
            self::PERMISSION => match ($account->provider) {
                'meta_cloud' => __('A la conexión le falta un permiso de WhatsApp: whatsapp_business_messaging (enviar mensajes) o whatsapp_business_management (administrar la cuenta). Vuelve a conectar y acepta todos los permisos.'),
                'meta_messenger' => __('A la conexión le falta el permiso de los mensajes de tu página: pages_messaging. Vuelve a conectar y deja la página marcada con todos los permisos.'),
                'meta_instagram' => __('A la conexión le falta el permiso de los mensajes de Instagram: instagram_manage_messages. Vuelve a conectar y deja la cuenta marcada con todos los permisos.'),
                'resend' => __('La clave de Resend no tiene permiso para enviar desde tu dominio. Crea una con «Full access» y vuelve a conectar.'),
                'sendgrid' => __('A la clave de SendGrid le falta «Mail Send» en «Full Access». Edítala en SendGrid → Settings → API Keys y toca «Comprobar conexión».'),
                'infobip' => __('A la clave de Infobip le falta el permiso sms:message:send. Agrégalo en Infobip → Developer Tools → API keys y vuelve a conectar.'),
                default => __(':provider dice que esta conexión no tiene permiso para enviar. En tu cuenta de :provider, dale a la clave el permiso de enviar y vuelve a conectarla.', ['provider' => $name]),
            },
            self::BILLING => $meta
                ? __('Meta no puede cobrarte los mensajes. Agrega o cambia el método de pago de tu cuenta en el Administrador de WhatsApp de Meta (business.facebook.com/wa/manage) y toca «Comprobar conexión».')
                : __('Tu cuenta de :provider se quedó sin saldo o su plan no alcanza. Entra a :provider, recarga o sube de plan y toca «Comprobar conexión».', ['provider' => $name]),
            self::BLOCKED => $meta
                ? __('Meta restringió tu cuenta por sus políticas. Mira el motivo y pide que la revisen en business.facebook.com/business-support-home.')
                : __(':provider suspendió los envíos de tu cuenta. Entra a :provider para ver el motivo y pedir que la activen; después toca «Comprobar conexión».', ['provider' => $name]),
            self::LIMITED => __('Meta frenó los envíos de este número porque varias personas lo bloquearon o lo marcaron como spam. Escribe solo a quien te dio permiso y espera a que Meta lo libere.'),
            self::NUMBER => $meta
                ? __('Meta dice que este número no está activo. Vuelve a conectarlo.')
                : __(':provider dice que el remitente no es de tu cuenta. Revísalo y vuelve a conectarlo.', ['provider' => $name]),
            self::DOMAIN => __('El dominio de tu correo no está verificado en :provider. En la sección de dominios de :provider copia los registros DNS, pégalos donde compraste el dominio y toca «Comprobar conexión».', ['provider' => $name]),
            self::PHONE => __('Tu WhatsApp se desconectó de :provider: no salen mensajes ni llega lo que te escriben. Vincúlalo otra vez con tu celular.', ['provider' => $name]),
            self::OFF => __('Este número está apagado en :provider. Actívalo allá y toca «Comprobar conexión».', ['provider' => $name]),
            self::BANNED => __('WhatsApp bloqueó este número. Abre WhatsApp en tu celular y pide la revisión; mientras tanto, conecta otro número.'),
            default => __('Falta un dato de la conexión con :provider o está mal escrito. Vuelve a conectarla.', ['provider' => $name]),
        };
    }

    /**
     * El botón que lo arregla: `token` («Cambiar token»), `reconnect` (volver a conectar), `link` (vincular el celular) o
     * `check` (se arregla en el proveedor y aquí se vuelve a probar).
     */
    public static function action(ChannelAccount $account, string $fault): string
    {
        return match (true) {
            $account->provider === 'ses' => 'check',
            $fault === self::AUTH && $account->usesPastedToken() => 'token',
            $fault === self::PHONE && $account->provider === ChannelAccount::IMAGINA_WHATS => 'link',
            in_array($fault, [self::AUTH, self::PERMISSION, self::NUMBER, self::SETTINGS], true) => 'reconnect',
            default => 'check',
        };
    }

    private static function providerName(ChannelAccount $account): string
    {
        return match ($account->provider) {
            'meta_cloud', 'meta_messenger', 'meta_instagram' => 'Meta',
            ChannelAccount::IMAGINA_WHATS => 'Imagina Whats',
            ChannelAccount::ZENDER => 'Zender',
            'smtp' => (string) __('tu servidor de correo'),
            'ses' => 'Amazon SES',
            'twilio' => 'Twilio',
            'infobip' => 'Infobip',
            'bulkgate' => 'BulkGate',
            default => ApiEmailProviders::is($account->provider) ? ApiEmailProviders::name($account->provider) : $account->channel->label(),
        };
    }
}
