<?php

declare(strict_types=1);

namespace App\Domain\Platform\Settings;

use App\Domain\Billing\Gateways\BillingGateway;
use App\Domain\Billing\Gateways\BillingUrls;
use App\Domain\Billing\Gateways\MercadoPagoBilling;
use App\Domain\Bookings\Google\GoogleCalendar;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Providers\LinkedInProvider;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Support\GoogleProject;
use App\Domain\Messaging\Email\Reception\ReceivingSetup;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Support\MetaPageSubscription;
use App\Domain\Messaging\Support\SesEventSetup;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Domain\Sheets\Support\SheetsPicker;

/**
 * Lo que la guía paso a paso de cada sección de Plataforma → Ajustes muestra para copiar (docs/guias-conexiones.md): las
 * direcciones, dominios, alcances, campos del webhook y políticas que hay que registrar en la consola de cada proveedor,
 * calculados con lo mismo que usa el hub (las URL de retorno de `ConnectionProvider`, las páginas legales de `LegalPages`, los alcances de
 * `igr-connections.google.scopes`, el configuration set de `SesEventSetup`…). Nunca un secreto.
 */
final class SetupGuideValues
{
    /**
     * Campos del webhook de WhatsApp que lee `MetaCloudDriver` (los de coexistencia incluidos; desde la 0.45.0,
     * `user_preferences`: la persona detuvo o reanudó las promociones; y desde la 0.87.0, `standby` y `messaging_handovers`: los
     * chats que tiene otro asistente en Meta, `OtherAssistant`). Se suscriben en la app.
     */
    public const META_WHATSAPP_FIELDS = ['messages', 'message_template_status_update', 'template_category_update', 'message_template_quality_update', 'phone_number_quality_update', 'account_update', 'user_preferences', 'history', 'smb_app_state_sync', 'smb_message_echoes',
        'standby', 'messaging_handovers'];

    /**
     * Objeto `page`: Messenger (`MetaMessengerDriver`, con `standby` y `messaging_handovers` desde la 0.69.9), los
     * comentarios de la página (`feed`, 0.32.0, C12, `MetaCommentWebhook`) y los clientes potenciales de Meta Lead Ads
     * (`leadgen`). Es la misma lista que se suscribe en cada página (`MetaPageSubscription::FIELDS`, 0.69.4).
     */
    public const META_PAGE_FIELDS = MetaPageSubscription::FIELDS;

    /**
     * Objeto `instagram`: Instagram Direct (`MetaInstagramDriver`) y los comentarios (`comments`, 0.32.0, C12). Desde la
     * 0.69.9 también `standby` y `messaging_handover` (en Instagram va en singular): los mensajes de un chat que controla la
     * bandeja de Instagram o el agente de IA de Meta, y sus traspasos.
     */
    public const META_INSTAGRAM_FIELDS = ['messages', 'messaging_postbacks', 'messaging_seen', 'messaging_referral', 'message_reactions', 'comments', 'standby', 'messaging_handover'];

    /**
     * Permisos de la configuración «WhatsApp con un clic» (Embedded Signup). `whatsapp_business_manage_events` es para
     * avisar a Meta las ventas y los leads de los chats de anuncios de clic a WhatsApp (`MetaMessagingTarget`, 0.69.9);
     * al conectar no se exige.
     */
    public const META_WHATSAPP_PERMISSIONS = ['whatsapp_business_management', 'whatsapp_business_messaging', 'whatsapp_business_manage_events'];

    /**
     * Permisos de la configuración «Anuncios y mensajes» (los que revisan `ConnectionPresenter` y `MetaLeadAds`).
     * `instagram_manage_comments` (0.44.1): sin él Meta no manda el campo `comments` de Instagram y «Comentarios al
     * chat» (C12) no responde en Instagram. `pages_manage_engagement` (0.53.0): contestar y ocultar comentarios de la
     * página desde «Comentarios».
     */
    public const META_LOGIN_PERMISSIONS = [
        'ads_management', 'ads_read', 'business_management', 'pages_show_list', 'pages_manage_metadata', 'pages_messaging',
        'instagram_basic', 'instagram_manage_messages', 'instagram_manage_comments', 'leads_retrieval', 'pages_read_engagement', 'pages_manage_ads',
        'pages_manage_engagement',
    ];

    /** Segundos dominios de país donde el dominio principal tiene tres partes (empresa.com.co). */
    private const SECOND_LEVEL = ['com', 'net', 'org', 'gov', 'edu', 'co', 'ac', 'gob', 'nom', 'mil', 'info', 'web'];

    /**
     * @return array<string, mixed> vacío si la sección no tiene guía con valores
     */
    public function for(string $section): array
    {
        $panel = rtrim((string) config('app.url'), '/');
        $host = (string) parse_url($panel, PHP_URL_HOST);

        return match ($section) {
            'meta' => [
                'site_url' => $panel,
                'domain' => $host,
                'callback_url' => ConnectionProvider::Meta->callbackUrl(),
                'webhook_url' => $panel.'/webhooks/meta',
                // Con las llamadas de WhatsApp encendidas (0.35.0), también `calls`.
                'whatsapp_fields' => (bool) config('igr-messaging.meta.calls.enabled') ? [...self::META_WHATSAPP_FIELDS, 'calls'] : self::META_WHATSAPP_FIELDS,
                'page_fields' => self::META_PAGE_FIELDS,
                'instagram_fields' => self::META_INSTAGRAM_FIELDS,
                'whatsapp_permissions' => self::META_WHATSAPP_PERMISSIONS,
                'login_permissions' => self::META_LOGIN_PERMISSIONS,
                // Páginas legales (0.42.0): las del hub o las propias de la empresa (LegalPages::urls).
                ...LegalPages::urls(),
            ],
            'google' => array_filter([
                // Para abrir la consola ya en el proyecto de la app (0.81.0).
                'google_project' => GoogleProject::number(),
                'site_url' => $panel,
                'callback_url' => ConnectionProvider::Google->callbackUrl(),
                'authorized_domain' => self::topDomain($host),
                'scopes' => self::googleScopes(),
                'privacy_url' => LegalPages::urls()['privacy_url'],
                'terms_url' => LegalPages::urls()['terms_url'],
                'legacy_callback_url' => GoogleCalendar::legacyConfigured() ? GoogleCalendar::redirect() : null,
                // Los únicos sitios desde los que sirve la clave de API para elegir una hoja (0.90.0).
                'picker_sites' => SheetsPicker::sites(),
            ], fn ($v) => $v !== null && $v !== ''),
            'tiktok' => ['callback_url' => ConnectionProvider::TikTok->callbackUrl()],
            'microsoft' => ['callback_url' => ConnectionProvider::Microsoft->callbackUrl(), 'scopes' => MicrosoftProvider::scopes()],
            // LinkedIn (0.66.0): la URL de vuelta, los permisos que se piden y la URL del webhook de Lead Sync.
            'linkedin' => [
                'callback_url' => ConnectionProvider::LinkedIn->callbackUrl(),
                'scopes' => LinkedInProvider::scopes(),
                'products' => array_values(array_unique(LinkedInProvider::PRODUCTS)),
                'webhook_url' => $panel.'/webhooks/linkedin/leads',
            ],
            'ses' => $this->ses($panel),
            // El correo que entra (0.96.0): lo que se le permite a la llave para recibir, y el código para hacerlo con Cloudflare.
            'inbound' => ['webhook_url' => Reception::webhookUrl(), 'iam_policy' => self::receiving(), 'worker' => trim((string) file_get_contents(resource_path('mail/cloudflare-worker.js')))],
            // Cobros en línea (0.74.0): a dónde avisan, qué avisos se piden en Mercado Pago y qué trae el botón de PayPal.
            'payments' => [
                'mercadopago_webhook_url' => BillingUrls::webhook(BillingGateway::MERCADOPAGO),
                'mercadopago_events' => MercadoPagoBilling::EVENTS,
                'paypal_webhook_url' => BillingUrls::webhook(BillingGateway::PAYPAL),
            ],
            default => [],
        };
    }

    /**
     * El dominio principal de un host («growth.imagina.cloud» → «imagina.cloud», «app.tienda.com.co» → «tienda.com.co»):
     * Google solo acepta ese en los dominios autorizados de la pantalla de consentimiento.
     */
    public static function topDomain(string $host): string
    {
        $host = mb_strtolower(trim($host, '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }
        $labels = explode('.', $host);
        $count = count($labels);
        if ($count <= 2) {
            return $host;
        }
        $take = mb_strlen($labels[$count - 1]) === 2 && in_array($labels[$count - 2], self::SECOND_LEVEL, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$take));
    }

    /** @return list<string> los alcances que pide el hub, sin repetir y en el orden de la configuración */
    public static function googleScopes(): array
    {
        $out = [];
        foreach ((array) config('igr-connections.google.scopes', []) as $group) {
            foreach ((array) $group as $scope) {
                if (is_string($scope) && $scope !== '' && ! in_array($scope, $out, true)) {
                    $out[] = $scope;
                }
            }
        }

        return $out;
    }

    /**
     * La política de IAM del usuario de la clave y la del tema de SNS, con la región, la cuenta (del ARN del tema) y el
     * configuration set ya puestos; lo que todavía no se sabe queda como `<región>` o `<cuenta>`.
     *
     * @return array<string, mixed>
     */
    private function ses(string $panel): array
    {
        $set = SesEventSetup::configurationSet();
        $region = (string) config('igr-messaging.ses.region');
        $topic = trim(explode(',', (string) config('igr-messaging.ses.sns_topic_arn'))[0]);
        $account = preg_match('/^arn:aws[a-z-]*:sns:[a-z0-9-]+:(\d{12}):/', $topic, $m) === 1 ? $m[1] : '';
        $partition = preg_match('/^arn:(aws[a-z-]*):/', $topic, $p) === 1 ? $p[1] : 'aws';
        $regionText = $region !== '' ? $region : '<región>';
        $accountText = $account !== '' ? $account : '<cuenta>';
        $setArn = "arn:{$partition}:ses:{$regionText}:{$accountText}:configuration-set/{$set}";

        $iam = [
            'Version' => '2012-10-17',
            'Statement' => [
                [
                    'Sid' => 'IgrEnviarYVerificarDominios',
                    'Effect' => 'Allow',
                    'Action' => ['ses:SendEmail', 'ses:SendRawEmail', 'ses:CreateEmailIdentity', 'ses:GetEmailIdentity'],
                    'Resource' => '*',
                ],
                [
                    'Sid' => 'IgrEventosDeEntrega',
                    'Effect' => 'Allow',
                    'Action' => [
                        'ses:CreateConfigurationSet', 'ses:GetConfigurationSet', 'ses:GetConfigurationSetEventDestinations',
                        'ses:CreateConfigurationSetEventDestination', 'ses:UpdateConfigurationSetEventDestination',
                    ],
                    'Resource' => $setArn,
                ],
            ],
        ];
        $sns = [
            'Sid' => 'IgrPermitirQueSesPublique',
            'Effect' => 'Allow',
            'Principal' => ['Service' => 'ses.amazonaws.com'],
            'Action' => 'sns:Publish',
            'Resource' => $topic !== '' ? $topic : "arn:{$partition}:sns:{$regionText}:{$accountText}:<tema>",
            'Condition' => ['StringEquals' => ['AWS:SourceAccount' => $accountText, 'AWS:SourceArn' => $setArn]],
        ];
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        return [
            'webhook_url' => $panel.'/webhooks/ses',
            'configuration_set' => $set,
            'iam_policy' => (string) json_encode($iam, $flags),
            'sns_policy_statement' => (string) json_encode($sns, $flags),
            'policies_complete' => $region !== '' && $account !== '',
        ];
    }

    /**
     * La política de IAM para recibir correos (0.96.0). Aparte de la de enviar: se agrega cuando se quiere recibir. En S3 y en SNS solo alcanza
     * lo que crea la app (`igr-mail-…`); en SES, las reglas para recibir y la identidad del subdominio, que Amazon no deja limitar por nombre.
     */
    private static function receiving(): string
    {
        $mine = Reception::PREFIX.'*';
        $allow = fn (string $sid, string $service, string|array $on): array => ['Sid' => $sid, 'Effect' => 'Allow', 'Action' => ReceivingSetup::PERMISSIONS[$service], 'Resource' => $on];

        return (string) json_encode(['Version' => '2012-10-17', 'Statement' => [
            $allow('IgrRecibirCorreos', 'ses', '*'),
            $allow('IgrGuardarLosCorreos', 's3', ["arn:aws:s3:::{$mine}", "arn:aws:s3:::{$mine}/*"]),
            $allow('IgrAvisosDeLosCorreos', 'sns', "arn:aws:sns:*:*:{$mine}"),
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
