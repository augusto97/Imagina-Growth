<?php

declare(strict_types=1);

namespace App\Domain\Platform\Settings;

use App\Domain\Billing\Gateways\PayPalBilling;
use App\Domain\Billing\Models\Plan;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Support\Net\SafeUrl;
use Closure;

/**
 * Registro de los ajustes de la plataforma que se editan en Plataforma → Ajustes (F17). Cada uno dice qué valores de
 * `config()` alimenta y de qué variable del .env sale cuando el panel no tiene valor (el respaldo).
 *
 * Quedan fuera, a propósito, los del arranque que escribe el instalador y nadie debe tocar: APP_KEY y la llave del
 * índice ciego, las bases de datos, Redis, ClickHouse, Reverb, la sesión, APP_URL, el perfil de procesos y el token del
 * servicio de predicciones. También los dominios de ingesta y de enlaces (`IGR_INGEST_URL`, `IGR_LINKS_URL`,
 * `IGR_CUSTOM_DOMAINS_CNAME`): cambiarlos sin su DNS y su bloque de Caddy deja a los sitios sin enviar datos y a los
 * enlaces sin abrir. Y las versiones de las API de Meta, Google y TikTok, que vienen fijadas en cada versión.
 */
final class PlatformSettingsRegistry
{
    /** Orden de las secciones en el panel. */
    public const SECTIONS = ['mail', 'ses', 'inbound', 'meta', 'google', 'tiktok', 'linkedin', 'microsoft', 'ai', 'security', 'push', 'billing', 'payments', 'legal', 'monitor', 'retention', 'fx'];

    private const HOST = '/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?)*$/';

    private const DIGITS = '/^\d{5,30}$/';

    /** @var array<string, SettingDefinition>|null */
    private static ?array $definitions = null;

    /** @return array<string, SettingDefinition> */
    public static function all(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }
        $out = [];
        foreach (self::build() as $definition) {
            $out[$definition->key] = $definition;
        }

        return self::$definitions = $out;
    }

    public static function find(string $key): ?SettingDefinition
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<SettingDefinition> los campos de la pantalla (sin lo que la app anota sola, `internal`) */
    public static function section(string $section): array
    {
        return array_values(array_filter(self::all(), fn (SettingDefinition $d) => $d->section() === $section && ! $d->internal));
    }

    /**
     * Todas las claves de config() que el panel puede cambiar.
     *
     * @return list<string>
     */
    public static function targets(): array
    {
        $keys = [];
        foreach (self::all() as $definition) {
            foreach ($definition->targets as $target) {
                $keys[$target] = true;
            }
        }

        return array_keys($keys);
    }

    /** @return list<SettingDefinition> */
    private static function build(): array
    {
        return [
            // ── Correo de la plataforma (invitaciones, recuperación de contraseña, informes, avisos) ──
            new SettingDefinition('mail.driver', 'enum', ['mail.default'], 'MAIL_MAILER', options: ['smtp', 'ses', 'log']),
            new SettingDefinition('mail.smtp_host', 'text', ['mail.mailers.smtp.host'], 'MAIL_HOST', ['max:253', 'regex:'.self::HOST]),
            new SettingDefinition('mail.smtp_port', 'int', ['mail.mailers.smtp.port'], 'MAIL_PORT', min: 1, max: 65535),
            new SettingDefinition('mail.smtp_encryption', 'enum',
                ['mail.mailers.smtp.scheme', 'mail.mailers.smtp.require_tls', 'mail.mailers.smtp.auto_tls'], 'MAIL_SCHEME',
                options: ['starttls', 'ssl', 'none'],
                toConfig: fn (mixed $v): array => [
                    // smtps = SSL/TLS directo (465); smtp = STARTTLS (587), obligatorio salvo «sin cifrado».
                    'mail.mailers.smtp.scheme' => $v === 'ssl' ? 'smtps' : 'smtp',
                    'mail.mailers.smtp.require_tls' => $v === 'starttls',
                    'mail.mailers.smtp.auto_tls' => $v === 'none' ? false : null,
                ],
                fromConfig: fn (array $b): string => ($b['mail.mailers.smtp.scheme'] ?? null) === 'smtps'
                    || (in_array($b['mail.mailers.smtp.scheme'] ?? null, [null, ''], true) && (int) ($b['mail.mailers.smtp.port'] ?? 0) === 465)
                    ? 'ssl' : (($b['mail.mailers.smtp.auto_tls'] ?? null) === false ? 'none' : 'starttls'),
            ),
            new SettingDefinition('mail.smtp_username', 'text', ['mail.mailers.smtp.username'], 'MAIL_USERNAME', ['max:255']),
            new SettingDefinition('mail.smtp_password', 'secret', ['mail.mailers.smtp.password'], 'MAIL_PASSWORD'),
            new SettingDefinition('mail.smtp_ehlo', 'text', ['mail.mailers.smtp.local_domain'], 'MAIL_EHLO_DOMAIN', ['max:253', 'regex:'.self::HOST]),
            new SettingDefinition('mail.from_address', 'email', ['mail.from.address'], 'MAIL_FROM_ADDRESS'),
            new SettingDefinition('mail.from_name', 'text', ['mail.from.name'], 'MAIL_FROM_NAME', ['max:120']),

            // ── Amazon SES de la plataforma (correo de los clientes y, si se elige, el de la plataforma) ──
            new SettingDefinition('ses.key', 'secret', ['igr-messaging.ses.key', 'services.ses.key'], 'AWS_ACCESS_KEY_ID', ['max:128', 'regex:/^[A-Z0-9]{16,128}$/']),
            new SettingDefinition('ses.secret', 'secret', ['igr-messaging.ses.secret', 'services.ses.secret'], 'AWS_SECRET_ACCESS_KEY', ['max:128']),
            new SettingDefinition('ses.region', 'text', ['igr-messaging.ses.region', 'services.ses.region'], 'IGR_SES_REGION', ['regex:/^[a-z]{2}(-gov)?-[a-z]+-\d$/']),
            new SettingDefinition('ses.sns_topic_arn', 'text', ['igr-messaging.ses.sns_topic_arn'], 'IGR_SES_SNS_TOPIC_ARN', ['max:1000', self::topicArns()]),
            new SettingDefinition('ses.configuration_set', 'text', ['igr-messaging.ses.configuration_set'], 'IGR_SES_CONFIGURATION_SET', ['regex:/^[A-Za-z0-9_-]{1,64}$/']),
            new SettingDefinition('ses.rate', 'int', ['igr-messaging.ses.rate_per_second'], 'IGR_SES_RATE', min: 1, max: 1000),

            // ── Recibir correos (0.96.0, docs/diseno/correo-que-entra.md §6): el dominio donde llegan y quién los recibe ──
            new SettingDefinition('inbound.via', 'enum', ['igr-messaging.inbound_mail.via'], 'IGR_INBOUND_MAIL_VIA', options: Reception::VIAS),
            new SettingDefinition('inbound.domain', 'text', ['igr-messaging.inbound_mail.domain'], 'IGR_INBOUND_MAIL_DOMAIN', ['max:190', 'regex:'.self::HOST, self::mailDomain()]),
            new SettingDefinition('inbound.region', 'enum', ['igr-messaging.inbound_mail.region'], 'IGR_INBOUND_MAIL_REGION', options: Reception::REGIONS),
            new SettingDefinition('inbound.alias', 'text', ['igr-messaging.inbound_mail.alias'], 'IGR_INBOUND_MAIL_ALIAS', ['regex:/^[a-z0-9](?:[a-z0-9._-]{0,28}[a-z0-9])?$/']),
            new SettingDefinition('inbound.door_key', 'secret', ['igr-messaging.inbound_mail.door_key'], 'IGR_INBOUND_MAIL_DOOR_KEY', internal: true),
            new SettingDefinition('inbound.door_secret', 'secret', ['igr-messaging.inbound_mail.door_secret'], 'IGR_INBOUND_MAIL_DOOR_SECRET', internal: true),
            new SettingDefinition('inbound.topic_arn', 'text', ['igr-messaging.inbound_mail.topic_arn'], internal: true),
            new SettingDefinition('inbound.bucket', 'text', ['igr-messaging.inbound_mail.bucket'], internal: true),
            new SettingDefinition('inbound.ready_for', 'text', ['igr-messaging.inbound_mail.ready_for'], internal: true),

            // ── Meta: una sola app para WhatsApp, anuncios, Messenger e Instagram (docs/guia-apps-oauth.md §1) ──
            new SettingDefinition('meta.app_id', 'text', ['igr-connections.meta.app_id', 'igr-messaging.meta.app_id'], 'IGR_META_APP_ID', ['regex:'.self::DIGITS]),
            new SettingDefinition('meta.app_secret', 'secret', ['igr-connections.meta.app_secret', 'igr-messaging.meta.app_secret'], 'IGR_META_APP_SECRET', ['max:255']),
            new SettingDefinition('meta.webhook_verify_token', 'secret', ['igr-messaging.meta.webhook_verify_token'], 'IGR_META_WEBHOOK_VERIFY_TOKEN', ['min:12', 'max:255', 'regex:/^\S+$/'], generate: 'token'),
            new SettingDefinition('meta.es_config_id', 'text', ['igr-connections.meta.whatsapp_config_id', 'igr-messaging.meta.embedded_signup_config_id'], 'IGR_META_ES_CONFIG_ID', ['regex:'.self::DIGITS]),
            new SettingDefinition('meta.login_config_id', 'text', ['igr-connections.meta.login_config_id'], 'IGR_META_LOGIN_CONFIG_ID', ['regex:'.self::DIGITS]),
            // Llamadas de WhatsApp (0.35.0, en prueba): apagado no se ofrece nada de llamadas (docs/diseno/llamadas-whatsapp.md §7).
            new SettingDefinition('meta.whatsapp_calls', 'bool', ['igr-messaging.meta.calls.enabled'], 'IGR_WHATSAPP_CALLS'),
            // WhatsApp no oficial (0.67.0): apagado, Conexiones no ofrece Zender ni Imagina Whats y el hub no conecta números
            // nuevos por esa vía (UnofficialWhatsApp). Los que ya están conectados siguen funcionando.
            new SettingDefinition('meta.unofficial_whatsapp', 'bool', ['igr-messaging.unofficial_whatsapp'], 'IGR_UNOFFICIAL_WHATSAPP'),

            // ── Google: un solo cliente OAuth (Ads, Data Manager, Analytics, Calendar, copias en Drive y Google Sheets) ──
            new SettingDefinition('google.client_id', 'text', ['igr-connections.google.client_id'], 'IGR_GOOGLE_CLIENT_ID', ['max:255', 'regex:/^\S+$/']),
            new SettingDefinition('google.client_secret', 'secret', ['igr-connections.google.client_secret'], 'IGR_GOOGLE_CLIENT_SECRET', ['max:255']),
            new SettingDefinition('google.ads_developer_token', 'secret', ['igr-measurement.google.ads_developer_token'], 'IGR_GOOGLE_ADS_DEVELOPER_TOKEN', ['max:255']),
            // «Elegir en tu Google» en Google Sheets (0.90.0, SheetsPicker): sin la clave, al negocio solo se le ofrece crear la hoja.
            new SettingDefinition('google.picker_key', 'secret', ['igr-connections.google.picker_key'], 'IGR_GOOGLE_PICKER_KEY', ['max:255', 'regex:/^\S+$/']),
            new SettingDefinition('google.project_number', 'text', ['igr-connections.google.project_number'], 'IGR_GOOGLE_PROJECT_NUMBER', ['regex:'.self::DIGITS]),

            // ── TikTok for Business ──
            new SettingDefinition('tiktok.app_id', 'text', ['igr-connections.tiktok.app_id'], 'IGR_TIKTOK_APP_ID', ['max:64', 'regex:/^\S+$/']),
            new SettingDefinition('tiktok.app_secret', 'secret', ['igr-connections.tiktok.app_secret'], 'IGR_TIKTOK_APP_SECRET', ['max:255']),

            // ── Microsoft (0.60.0): el calendario de Outlook y Microsoft 365 de la agenda, con las reuniones de Teams ──
            // LinkedIn (0.66.0): la app de LinkedIn Developers (Auth → Client ID y Primary Client Secret).
            new SettingDefinition('linkedin.client_id', 'text', ['igr-connections.linkedin.client_id'], 'IGR_LINKEDIN_CLIENT_ID', ['max:64', 'regex:/^[A-Za-z0-9]{6,64}$/']),
            new SettingDefinition('linkedin.client_secret', 'secret', ['igr-connections.linkedin.client_secret'], 'IGR_LINKEDIN_CLIENT_SECRET', ['max:255']),
            new SettingDefinition('microsoft.client_id', 'text', ['igr-connections.microsoft.client_id'], 'IGR_MICROSOFT_CLIENT_ID', ['max:64', 'regex:/^[0-9a-fA-F-]{36}$/']),
            new SettingDefinition('microsoft.client_secret', 'secret', ['igr-connections.microsoft.client_secret'], 'IGR_MICROSOFT_CLIENT_SECRET', ['max:255']),

            // ── IA (Anthropic) ──
            new SettingDefinition('ai.enabled', 'bool', ['igr-ai.enabled'], 'IGR_AI_ENABLED'),
            new SettingDefinition('ai.api_key', 'secret', ['igr-ai.api_key'], 'IGR_ANTHROPIC_API_KEY', ['max:255']),
            // Quién paga la IA de los negocios (0.70.0, AiAccess): la plataforma, la plataforma o su clave, o su clave.
            new SettingDefinition('ai.billing', 'enum', ['igr-ai.billing'], 'IGR_AI_BILLING', options: AiAccess::BILLING),
            new SettingDefinition('ai.monthly_budget_usd', 'number', ['igr-ai.monthly_budget_usd'], 'IGR_AI_MONTHLY_BUDGET_USD', min: 0, max: 100000),
            // Búsqueda por significado de la biblioteca del agente (0.7.0): vectores del servicio de ML de este servidor.
            new SettingDefinition('ai.semantic_search', 'bool', ['igr-ai.knowledge.semantic'], 'IGR_AI_SEMANTIC_SEARCH'),
            // Modelo y esfuerzo de los dos grupos de funciones (AiModels): vacíos, cada función usa lo suyo de fábrica.
            new SettingDefinition('ai.main_model', 'enum', ['igr-ai.tiers.main.model'], 'IGR_AI_MODEL_MAIN', options: AiModels::ids()),
            new SettingDefinition('ai.main_effort', 'enum', ['igr-ai.tiers.main.effort'], 'IGR_AI_EFFORT_MAIN', options: AiModels::EFFORTS),
            new SettingDefinition('ai.fast_model', 'enum', ['igr-ai.tiers.fast.model'], 'IGR_AI_MODEL_FAST', options: AiModels::ids()),
            new SettingDefinition('ai.fast_effort', 'enum', ['igr-ai.tiers.fast.effort'], 'IGR_AI_EFFORT_FAST', options: AiModels::EFFORTS),
            // Escucha y ve (0.16.0): quién transcribe las notas de voz y si las fotos y los PDF se describen con la IA.
            new SettingDefinition('ai.transcription_provider', 'enum', ['igr-ai.media.transcription.provider'], 'IGR_AI_TRANSCRIPTION', options: ['off', 'local', 'api']),
            new SettingDefinition('ai.transcription_local_model', 'enum', ['igr-ai.media.transcription.local_model'], 'IGR_ML_WHISPER_MODEL', options: ['base', 'small']),
            new SettingDefinition('ai.transcription_api_url', 'url', ['igr-ai.media.transcription.api_url'], 'IGR_AI_TRANSCRIPTION_URL', ['max:500', self::publicUrl()]),
            new SettingDefinition('ai.transcription_api_key', 'secret', ['igr-ai.media.transcription.api_key'], 'IGR_AI_TRANSCRIPTION_KEY', ['max:255']),
            new SettingDefinition('ai.transcription_api_model', 'text', ['igr-ai.media.transcription.api_model'], 'IGR_AI_TRANSCRIPTION_MODEL', ['max:80', 'regex:/^[A-Za-z0-9._:\/-]+$/']),
            new SettingDefinition('ai.media_vision', 'bool', ['igr-ai.media.vision'], 'IGR_AI_MEDIA_VISION'),
            new SettingDefinition('ai.voice_max_seconds', 'number', ['igr-ai.media.max_audio_seconds'], 'IGR_AI_VOICE_MAX_SECONDS', min: 10, max: 900),
            new SettingDefinition('ai.media_daily_limit', 'number', ['igr-ai.media.daily_limit'], 'IGR_AI_MEDIA_DAILY_LIMIT', min: 0, max: 100000),
            // Avanzado: una función concreta con otro modelo o esfuerzo (manda sobre su grupo).
            ...self::aiOverrides(),

            // ── Registro y seguridad ──
            new SettingDefinition('security.open_registration', 'bool', ['igr.registration_open'], 'IGR_OPEN_REGISTRATION'),
            new SettingDefinition('security.require_2fa', 'bool', ['igr.require_two_factor'], 'IGR_REQUIRE_2FA'),
            // 0.67.0 (auditoría de seguridad A7/D4 y A16): topes de cuentas propias por persona y de invitaciones por día.
            new SettingDefinition('security.self_service_accounts', 'number', ['igr.self_service_accounts'], 'IGR_SELF_SERVICE_ACCOUNTS', min: 0, max: 100),
            new SettingDefinition('security.invitations_per_day', 'number', ['igr.invitations_per_day'], 'IGR_INVITATIONS_PER_DAY', min: 1, max: 1000),
            // Las opciones salen de la tabla de planes (PlatformSettingsPresenter); `none` (todo permitido) no se ofrece.
            new SettingDefinition('security.default_plan', 'enum', ['igr-plans.default_plan'], 'IGR_DEFAULT_PLAN', ['max:64', self::activePlan()]),
            new SettingDefinition('security.health_token', 'secret', ['igr.health.token'], 'IGR_HEALTH_TOKEN', ['min:16', 'max:255', 'regex:/^\S+$/'], generate: 'token'),
            new SettingDefinition('security.accept_signature_v1', 'bool', ['igr.signature.accept_v1'], 'IGR_SIGNATURE_ACCEPT_V1'),

            // ── Avisos push de la bandeja (PWA) ──
            new SettingDefinition('push.vapid_public_key', 'text', ['services.webpush.public_key'], 'IGR_PUSH_VAPID_PUBLIC_KEY', ['regex:/^[A-Za-z0-9_-]{80,100}$/']),
            new SettingDefinition('push.vapid_private_key', 'secret', ['services.webpush.private_key'], 'IGR_PUSH_VAPID_PRIVATE_KEY', ['regex:/^[A-Za-z0-9_-]{40,50}$/'], generate: 'vapid'),
            new SettingDefinition('push.vapid_subject', 'text', ['services.webpush.subject'], 'IGR_PUSH_VAPID_SUBJECT', ['max:255', 'regex:/^(mailto:[^\s@]+@[^\s@]+\.[^\s@]+|https:\/\/\S+)$/']),

            // ── Facturación ──
            new SettingDefinition('billing.platform_email', 'email', ['igr-plans.invoices.platform_email'], 'IGR_PLATFORM_BILLING_EMAIL'),
            new SettingDefinition('billing.invoice_prefix', 'text', ['igr-plans.invoices.number_prefix'], 'IGR_INVOICE_PREFIX', ['regex:/^[A-Z0-9]{1,10}$/']),
            new SettingDefinition('billing.annual_discount_pct', 'int', ['igr-plans.annual_discount_pct'], 'IGR_ANNUAL_DISCOUNT_PCT', min: 0, max: 50),
            new SettingDefinition('billing.payment_url', 'text', ['igr-plans.invoices.manual_payment_url'], 'IGR_PAYMENT_MANUAL_URL', ['max:500', self::paymentUrl()]),

            // ── Cobros en línea (0.74.0): con qué cobra la plataforma sus planes y facturas ──
            new SettingDefinition('payments.mercadopago_access_token', 'secret', ['igr-plans.gateways.mercadopago.access_token'], 'IGR_BILLING_MP_ACCESS_TOKEN', ['max:200', 'regex:/^(APP_USR|TEST)-[A-Za-z0-9-]{10,190}$/']),
            new SettingDefinition('payments.mercadopago_webhook_secret', 'secret', ['igr-plans.gateways.mercadopago.webhook_secret'], 'IGR_BILLING_MP_WEBHOOK_SECRET', ['regex:/^[A-Za-z0-9]{16,128}$/']),
            new SettingDefinition('payments.paypal_mode', 'enum', ['igr-plans.gateways.paypal.mode'], 'IGR_BILLING_PAYPAL_MODE', options: [PayPalBilling::LIVE, PayPalBilling::SANDBOX]),
            new SettingDefinition('payments.paypal_client_id', 'text', ['igr-plans.gateways.paypal.client_id'], 'IGR_BILLING_PAYPAL_CLIENT_ID', ['regex:/^[A-Za-z0-9_-]{20,200}$/']),
            new SettingDefinition('payments.paypal_client_secret', 'secret', ['igr-plans.gateways.paypal.client_secret'], 'IGR_BILLING_PAYPAL_CLIENT_SECRET', ['regex:/^[A-Za-z0-9_-]{20,200}$/']),
            new SettingDefinition('payments.paypal_webhook_id', 'text', ['igr-plans.gateways.paypal.webhook_id'], 'IGR_BILLING_PAYPAL_WEBHOOK_ID', ['regex:/^[A-Za-z0-9-]{8,60}$/']),

            // ── Páginas legales (0.42.0): quién opera la plataforma, para /legal/privacidad, /legal/terminos y /legal/borrado-de-datos ──
            new SettingDefinition('legal.company_name', 'text', ['igr.legal.company_name'], 'IGR_LEGAL_COMPANY_NAME', ['max:160']),
            new SettingDefinition('legal.contact_email', 'email', ['igr.legal.contact_email'], 'IGR_LEGAL_EMAIL'),
            new SettingDefinition('legal.address', 'text', ['igr.legal.address'], 'IGR_LEGAL_ADDRESS', ['max:255']),
            new SettingDefinition('legal.country', 'enum', ['igr.legal.country'], 'IGR_LEGAL_COUNTRY', options: LegalPages::COUNTRIES),
            new SettingDefinition('legal.effective_date', 'text', ['igr.legal.effective_date'], 'IGR_LEGAL_EFFECTIVE_DATE', ['date_format:Y-m-d']),
            // Dónde están los servidores y las copias de seguridad (LegalPages::hosting): la política §8 y §9 y la guía de los negocios.
            new SettingDefinition('legal.hosting_provider', 'text', ['igr.legal.hosting_provider'], 'IGR_LEGAL_HOSTING_PROVIDER', ['max:80']),
            new SettingDefinition('legal.hosting_country', 'text', ['igr.legal.hosting_country'], 'IGR_LEGAL_HOSTING_COUNTRY', ['max:60']),
            // Si la empresa ya publicó las suyas: las guías de Meta y Google muestran estas en lugar de las del hub.
            new SettingDefinition('legal.privacy_url', 'url', ['igr.legal.privacy_url'], 'IGR_LEGAL_PRIVACY_URL', ['max:500', 'url:https']),
            new SettingDefinition('legal.terms_url', 'url', ['igr.legal.terms_url'], 'IGR_LEGAL_TERMS_URL', ['max:500', 'url:https']),
            // El texto con el que OpenAI comprueba que el dominio es nuestro, para el directorio de ChatGPT (0.90.0, docs/guia-directorios.md).
            new SettingDefinition('legal.openai_challenge', 'text', ['mcp.openai_challenge'], 'IGR_MCP_OPENAI_CHALLENGE', ['max:500']),

            // ── Monitoreo (growth:monitor y los heartbeats de Better Stack) ──
            new SettingDefinition('monitor.heartbeat_health', 'secret', ['igr-monitor.heartbeats.health'], 'BETTERSTACK_HEARTBEAT_HEALTH', ['max:500', 'url:https', self::publicUrl()]),
            new SettingDefinition('monitor.heartbeat_streams', 'secret', ['igr-monitor.heartbeats.streams'], 'BETTERSTACK_HEARTBEAT_STREAMS', ['max:500', 'url:https', self::publicUrl()]),
            new SettingDefinition('monitor.heartbeat_queues', 'secret', ['igr-monitor.heartbeats.queues'], 'BETTERSTACK_HEARTBEAT_QUEUES', ['max:500', 'url:https', self::publicUrl()]),
            new SettingDefinition('monitor.max_stream_lag', 'int', ['igr-monitor.max_stream_lag'], 'GROWTH_MONITOR_MAX_STREAM_LAG', min: 100, max: 10_000_000),
            new SettingDefinition('monitor.max_stream_age', 'int', ['igr-monitor.max_stream_age_seconds'], 'GROWTH_MONITOR_MAX_STREAM_AGE', min: 10, max: 86_400),
            new SettingDefinition('monitor.max_queue_backlog', 'int', ['igr-monitor.max_queue_backlog'], 'GROWTH_MONITOR_MAX_QUEUE_BACKLOG', min: 100, max: 10_000_000),
            new SettingDefinition('monitor.max_redis_memory_pct', 'int', ['igr-monitor.max_redis_memory_pct'], 'GROWTH_MONITOR_MAX_REDIS_MEMORY_PCT', min: 50, max: 99),

            // ── Retención (igr:retention:purge cada noche) ──
            new SettingDefinition('retention.messages_days', 'int', ['igr.retention.messages'], 'IGR_RETENTION_MESSAGES_DAYS', min: 90, max: 3650),
            new SettingDefinition('retention.failed_jobs_days', 'int', ['igr.retention.failed_jobs'], 'IGR_RETENTION_FAILED_JOBS_DAYS', min: 1, max: 365),
            new SettingDefinition('retention.flow_steps_days', 'int', ['igr.retention.flow_run_steps'], 'IGR_RETENTION_FLOW_STEPS_DAYS', min: 30, max: 3650),
            new SettingDefinition('retention.agent_turns_days', 'int', ['igr.retention.ai_agent_turns'], 'IGR_RETENTION_AGENT_TURNS_DAYS', min: 30, max: 3650),

            // ── Tasas de cambio (igr:fx:update) ──
            new SettingDefinition('fx.url', 'url', ['igr.fx.url'], 'IGR_FX_URL', ['max:500', self::publicUrl()]),
        ];
    }

    /**
     * `ai.feature_<función>_model` y `_effort` por cada función de `igr-ai.features` (respaldo `IGR_AI_MODEL_<FUNCIÓN>` y
     * `IGR_AI_EFFORT_<FUNCIÓN>`, que lee `config/igr-ai.php`).
     *
     * @return list<SettingDefinition>
     */
    private static function aiOverrides(): array
    {
        $out = [];
        foreach (array_keys(AiModels::features()) as $feature) {
            $env = strtoupper($feature);
            $out[] = new SettingDefinition("ai.feature_{$feature}_model", 'enum', ["igr-ai.overrides.{$feature}.model"], "IGR_AI_MODEL_{$env}", options: AiModels::ids());
            $out[] = new SettingDefinition("ai.feature_{$feature}_effort", 'enum', ["igr-ai.overrides.{$feature}.effort"], "IGR_AI_EFFORT_{$env}", options: AiModels::EFFORTS);
        }

        return $out;
    }

    /** Uno o varios ARN de temas de SNS separados por comas (SesDriver acepta cualquiera de ellos). */
    private static function topicArns(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach (array_filter(array_map('trim', explode(',', (string) $value))) as $arn) {
                if (preg_match('/^arn:aws[a-z-]*:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_-]{1,256}$/', $arn) !== 1) {
                    $fail(__('«:arn» no es el ARN de un tema de SNS (arn:aws:sns:región:cuenta:nombre).', ['arn' => mb_substr($arn, 0, 80)]));

                    return;
                }
            }
        };
    }

    /** El dominio donde se reciben correos (0.96.0): uno solo para esto, no el del panel. */
    private static function mailDomain(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $problem = Reception::problemWith((string) $value);
            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /** Un plan que existe y no está archivado. */
    private static function activePlan(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! Plan::query()->whereKey((string) $value)->whereNull('archived_at')->exists()) {
                $fail(__('Ese plan no existe o está archivado.'));
            }
        };
    }

    /** Dirección https del pago, con {number}, {total} y {currency} si se quieren (ManualPaymentLinkProvider). */
    private static function paymentUrl(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $url = strtr((string) $value, ['{number}' => 'IGR-2026-0001', '{total}' => '100', '{currency}' => 'COP']);
            if (filter_var($url, FILTER_VALIDATE_URL) === false || ! str_starts_with($url, 'https://')) {
                $fail(__('Escribe una dirección completa que empiece por https://.'));
            }
        };
    }

    /** Una dirección que el hub va a llamar (heartbeats, tasas de cambio): pública, nunca un servidor local o interno. */
    private static function publicUrl(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $problem = SafeUrl::problem((string) $value);
            if ($problem !== null) {
                $fail($problem);
            }
        };
    }
}
