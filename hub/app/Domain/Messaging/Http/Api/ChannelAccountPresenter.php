<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsContactNames;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSetup;
use App\Domain\Messaging\Channels\Sms\SmsBalance;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ContactLinkToken;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Messaging\Support\WebhookSeen;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Platform\Settings\SetupGuideValues;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Gate;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/** Una cuenta de canal para el panel: nunca los secretos. */
final class ChannelAccountPresenter
{
    /** Los SMS cuyo aviso el cliente pega a mano en el panel del proveedor (Twilio desde la 0.69.9). */
    private const SMS_PASTED_WEBHOOK = [TwilioSmsDriver::PROVIDER, ...SmsChannelController::PROVIDERS];

    /** @return array<string, mixed> */
    public static function present(ChannelAccount $account): array
    {
        $webhook = match ($account->provider) {
            'zender' => ContactLinkToken::base().'/webhooks/zender/'.$account->publicId(),
            'imagina_whats' => ContactLinkToken::base().'/webhooks/imagina-whats/'.$account->publicId(),
            // 0.69.9: la URL que se pega en el número de Twilio para las respuestas (sin secreto: Twilio firma sus avisos).
            'twilio' => TwilioSmsDriver::webhookUrl($account),
            'meta_cloud', 'meta_messenger', 'meta_instagram' => ContactLinkToken::base().'/webhooks/meta',
            'ses' => ContactLinkToken::base().'/webhooks/ses',
            // 0.58.0 SMS: la URL completa, con el token de la cuenta, que el cliente pega en el panel del proveedor. Es la
            // única llave de esos avisos: solo la ve quien administra el negocio (0.67.0, auditoría C4/D2).
            'infobip', 'bulkgate' => Gate::allows('ws.manageWorkspace') ? WebhookUrlToken::url($account, $account->provider) : null,
            // 0.58.0 correo
            'brevo', 'mailgun', 'postmark', 'resend', 'sendgrid' => ApiEmailProviders::webhookUrl($account),
            default => null,
        };

        return [
            'id' => $account->publicId(),
            'channel' => $account->channel->value,
            'provider' => $account->provider,
            'display_name' => $account->display_name,
            'identity' => self::displayIdentity($account->identity),
            'status' => $account->status,
            'is_default' => $account->is_default,
            'quality_rating' => $account->quality_rating,
            'messaging_limit_tier' => $account->messaging_limit_tier,
            'last_error' => $account->last_error,
            // 0.77.0: por qué no envía (y el botón que lo arregla) y lo que Meta le prohibió.
            'problem' => $account->problem === null ? null : ['code' => $account->problem, 'since' => $account->problem_since?->toIso8601String(),
                'message' => ChannelFault::message($account, $account->problem), 'action' => ChannelFault::action($account, $account->problem)],
            'restriction' => WhatsAppRestriction::visible($account) ? ['message' => WhatsAppRestriction::message($account, (string) (app(CurrentWorkspace::class)->get()->timezone ?: 'America/Bogota')),
                'start' => WhatsAppRestriction::blocks($account, WhatsAppRestriction::START), 'reply' => WhatsAppRestriction::blocks($account, WhatsAppRestriction::REPLY)] : null,
            // 0.87.0: otro asistente contesta chats de este número (no es una falla: el número funciona).
            'other_assistant' => OtherAssistant::present($account),
            // 0.77.0: conectada a mano con un token de Meta; la tarjeta ofrece «Cambiar token».
            'can_change_token' => $account->usesPastedToken(),
            'risk_accepted_at' => $account->risk_accepted_at?->toIso8601String(),
            'from_email' => $account->credential('from_email'),
            'from_name' => $account->credential('from_name'),
            'reply_to' => $account->credential('reply_to'),
            'domain' => $account->credential('domain'),
            // 0.58.0 correo: la región de Mailgun y SendGrid (`us` o `eu`), para nombrar bien al encargado en la política.
            'region' => in_array($account->provider, ['mailgun', 'sendgrid'], true) ? ($account->credential('region') ?? 'us') : null,
            'warmup' => SendCaps::warmup($account),
            'caps' => $account->unofficialCaps(),
            'capabilities' => app(DriverRegistry::class)->capabilitiesOf($account)->toArray(),
            'webhook_url' => $webhook,
            // Messenger e Instagram (Fase 5): qué suscribir en la app de Meta. La página lleva la lista completa, con `leadgen`
            // de Meta Lead Ads (0.69.4): es la misma que se manda al conectarla.
            'webhook_subscription' => match ($account->provider) {
                'meta_messenger' => ['object' => 'page', 'fields' => SetupGuideValues::META_PAGE_FIELDS],
                'meta_instagram' => ['object' => 'instagram', 'fields' => SetupGuideValues::META_INSTAGRAM_FIELDS],
                default => null,
            },
            'page_id' => $account->channel->isSocial() ? $account->credential('page_id') : null,
            // 0.35.0: llamadas de WhatsApp (null si no se ofrecen: interruptor apagado o un número que no es oficial).
            'calling' => CallingAccount::summary($account),
            // 0.36.4: Imagina Whats, si se leen los nombres de los contactos del negocio (`ok`, `permission`, `plan`, `unknown`).
            'contact_names' => ImaginaWhatsContactNames::state($account),
            // 0.43.1: Imagina Whats, si el aviso de mensajes entrantes (webhook) quedó registrado; null en los demás.
            'webhook_ready' => match (true) {
                $account->provider === ChannelAccount::IMAGINA_WHATS => $account->credential('webhook_id') !== null && $account->credential('webhook_secret') !== null,
                // Zender (revisión 2026-12): listo cuando el dueño pegó el secreto que genera Zender (el que inventaba el
                // hub antes no servía: Zender no tiene dónde recibirlo).
                $account->provider === ChannelAccount::ZENDER => $account->credential('webhook_secret_at') !== null,
                // 0.58.0 SMS: el aviso se pega a mano; queda listo cuando llega el primero (`WebhookSeen`). En Twilio
                // (0.69.9), el primer entrante: los estados llegan sin pegar nada.
                in_array($account->provider, self::SMS_PASTED_WEBHOOK, true) => WebhookSeen::last($account) !== null,
                // 0.58.0 correo: lo dice el driver (registrado por API o con el secreto pegado).
                default => self::webhookReady($account),
            },
            // 0.43.1: si el webhook se creó a mano en Imagina Whats, los eventos que se marcan para crearlo así y cuándo
            // llegó el último aviso firmado.
            'webhook_manual' => $account->provider === ChannelAccount::IMAGINA_WHATS ? ImaginaWhatsSetup::isManual($account) : null,
            'webhook_events' => $account->provider === ChannelAccount::IMAGINA_WHATS ? array_values((array) config('igr-messaging.imagina_whats.events')) : null,
            'webhook_seen_at' => match (true) {
                $account->provider === ChannelAccount::IMAGINA_WHATS => ImaginaWhatsSetup::lastSeen($account),
                in_array($account->provider, self::SMS_PASTED_WEBHOOK, true) => WebhookSeen::last($account), // 0.58.0 SMS
                default => null,
            },
            // SMS: el saldo que dio el proveedor (BulkGate en créditos; los demás en la moneda de la cuenta), leído cada día desde
            // la 0.80.0, y si queda poco (`low`); null si no se pudo leer.
            'sms_balance' => SmsBalance::present($account),
            'created_at' => $account->created_at?->toIso8601String(),
        ];
    }

    /**
     * 0.58.0 correo: si la cuenta de Brevo, Mailgun, Postmark, Resend o SendGrid tiene con qué verificar sus avisos (el
     * webhook registrado o, en Resend, su secreto pegado a mano); null en los demás proveedores.
     */
    private static function webhookReady(ChannelAccount $account): ?bool
    {
        return ApiEmailProviders::driverFor($account)?->webhookReady($account);
    }

    /** Un número E.164 se muestra legible (+57 300 555 1515); lo demás (dominio, SID) tal cual. */
    public static function displayIdentity(?string $identity): ?string
    {
        if ($identity === null || preg_match('/^\+\d{8,15}$/', $identity) !== 1) {
            return $identity;
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            return $util->format($util->parse($identity), PhoneNumberFormat::INTERNATIONAL);
        } catch (NumberParseException) {
            return $identity;
        }
    }
}
