<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

/**
 * El catálogo de las acciones del registro de actividad (0.31.0, A8): el texto de cada una (`lang/es/audit.php`
 * `actions`), su tipo para el filtro (`GROUPS`) y la lista de un tipo para la consulta. Es **la** forma de decir una
 * acción en palabras: la pantalla y el CSV la usan. tests/Feature/Workspaces/AuditActionTextsTest.php revisa que toda
 * acción que se registra en el código tenga texto y tipo.
 */
final class AuditActions
{
    /** Los tipos del filtro, en el orden en que se ofrecen. */
    public const GROUPS = [
        'team', 'settings', 'exports_deletions', 'agency_support', 'agent', 'marketing', 'contacts', 'sales', 'capture',
        'connections', 'agency', 'platform',
    ];

    /** Acciones con un tipo propio, antes de las reglas. */
    private const OVERRIDES = [
        'user.email_changed' => 'team',
        'support.entered' => 'agency_support',
        'support.platform_entered' => 'agency_support',
        'support.platform_left' => 'agency_support',
        'contact.ai_memory_forgotten' => 'exports_deletions',
        'inbox.file_erased' => 'exports_deletions',
        'data_request.created' => 'exports_deletions',
        'data_request.downloaded' => 'exports_deletions',
        'audit.exported' => 'exports_deletions',
        'billing.plan_requested' => 'settings',
        'inbox.settings_updated' => 'settings',
        'inbox.team_saved' => 'settings',
        'inbox.team_deleted' => 'settings',
        'inbox.quality_people_see' => 'settings',
        'inbox.orders_saved' => 'settings',
        'inbox.outcomes_saved' => 'settings',
        'inbox.incidents_saved' => 'settings',
        // Qué correos son un chat (0.96.0).
        'inbox.mail_sender_chat' => 'settings',
        'inbox.mail_sender_other' => 'settings',
        'inbox.mail_sender_removed' => 'settings',
        'shipping.settings_saved' => 'settings',
        // Cobros (0.51.0): conectar la pasarela es de Conexiones; los enlaces son ventas.
        'payments.account_connected' => 'connections',
        'payments.account_updated' => 'connections',
        'payments.account_disconnected' => 'connections',
        'payments.link_created' => 'sales',
        'payments.link_paid' => 'sales',
        'payments.link_cancelled' => 'sales',
        'payments.amount_mismatch' => 'sales',
        'payments.link_refunded' => 'sales',
        'payments.duplicate' => 'sales',
        'payments.link_reminded' => 'sales',
        'payments.recorded' => 'sales',
        'payments.record_undone' => 'sales',
        'payments.link_reviewed' => 'sales',
        'payments.links_exported' => 'exports_deletions',
        // Los avisos del banco (0.96.0): enseñarlos es de Conexiones; decir de quién es un pago, una venta.
        'bank_notice.taught' => 'connections',
        'bank_notice.ignored' => 'connections',
        'bank_notice.updated' => 'connections',
        'bank_notice.removed' => 'connections',
        'bookings.settings_updated' => 'settings',
        'reviews.settings_updated' => 'settings',
        'agent.quality_settings_changed' => 'agent',
        'agent.settings_updated' => 'agent',
        'agent.settings_drafted' => 'agent',
        // Otra app conectada con su enlace (0.90.0): conectarla es de Conexiones; prender lo que hace, del agente.
        'agent.app_connected' => 'connections',
        'agent.app_updated' => 'connections',
        'agent.app_disconnected' => 'connections',
        'consent.mode_changed' => 'contacts',
        'consent.early_capture_changed' => 'contacts',
        'consent.own_banner_changed' => 'contacts',
        'platform.feature_override' => 'platform',
        'account.member_role_changed' => 'agency',
        'account.member_added' => 'agency',
        'account.member_removed' => 'agency',
        'account.member_kept' => 'agency',
    ];

    /** El tipo por lo que está antes del punto. */
    private const PREFIXES = [
        'member' => 'team', 'user' => 'team',
        'support' => 'agency_support',
        'workspace' => 'settings', 'onboarding' => 'settings', 'billing' => 'settings', 'kit' => 'settings',
        'agent' => 'agent', 'ai' => 'agent', 'ai_report' => 'agent', 'conversation' => 'agent', 'inbox' => 'agent',
        'chat_task' => 'agent', 'question_set' => 'agent', 'comments' => 'agent', 'support_case' => 'agent',
        'campaign' => 'marketing', 'flow' => 'marketing', 'template' => 'marketing', 'wa_template' => 'marketing',
        'segment' => 'marketing', 'strategy' => 'marketing', 'insight' => 'marketing', 'predictions' => 'marketing',
        'ask_data' => 'marketing', 'brief' => 'marketing',
        'contact' => 'contacts', 'contacts' => 'contacts', 'consent' => 'contacts', 'consent_text' => 'contacts',
        'suppression' => 'contacts', 'data_request' => 'contacts', 'board' => 'contacts',
        'lead' => 'sales', 'leads' => 'sales', 'order' => 'sales', 'appointment' => 'sales', 'booking_service' => 'sales',
        'booking_staff' => 'sales', 'bookings' => 'sales', 'booking_hold' => 'sales', 'booking_access_link' => 'sales',
        'package' => 'sales', 'bank_payment' => 'sales', 'bank_notice' => 'settings',
        'quote_calculator' => 'sales', 'sales_quote' => 'sales',
        'onsite_widget' => 'capture', 'onsite_commerce' => 'capture', 'landing_page' => 'capture',
        'whatsapp_link' => 'capture', 'lead_ads' => 'capture', 'loyalty' => 'capture', 'referrals' => 'capture',
        'affiliates' => 'capture', 'review' => 'capture', 'reviews' => 'capture', 'survey' => 'capture',
        'surveys' => 'capture', 'push' => 'capture', 'site_forms' => 'capture',
        'site' => 'connections', 'channel' => 'connections', 'connection' => 'connections',
        'measurement' => 'connections', 'api_token' => 'connections', 'webhook' => 'connections', 'sheets' => 'connections',
        'integration' => 'connections', 'imagina_base' => 'connections', 'imagina_proposals' => 'connections', 'mcp' => 'connections',
        'shipping' => 'connections',
        'product_feed' => 'connections',
        'agency' => 'agency',
        'platform' => 'platform',
    ];

    /** @var array<string, string>|null */
    private static ?array $texts = null;

    /**
     * Todas las acciones con texto (las de `lang/es/audit.php`, la base: lo regional solo cambia palabras).
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::texts());
    }

    public static function has(string $action): bool
    {
        return isset(self::texts()[$action]);
    }

    /** «flow.published» → «Publicó una automatización»; una acción sin texto, legible y sin la clave técnica. */
    public static function label(string $action): string
    {
        $text = self::entry('actions', $action);
        if ($text !== null) {
            return $text;
        }
        $verb = str_contains($action, '.') ? substr($action, (int) strpos($action, '.') + 1) : $action;

        return __('Otro cambio (:what)', ['what' => str_replace(['_', '-'], ' ', $verb)]);
    }

    /** El tipo de una acción (`GROUPS`); `other` solo si no la conoce ninguna regla (la prueba no lo deja pasar). */
    public static function groupOf(string $action): string
    {
        if (isset(self::OVERRIDES[$action])) {
            return self::OVERRIDES[$action];
        }
        $dot = strpos($action, '.');
        $prefix = $dot === false ? $action : substr($action, 0, $dot);
        $verb = $dot === false ? '' : substr($action, $dot + 1);
        if (str_contains($verb, 'export') || $verb === 'deleted' || str_ends_with($verb, '_deleted')) {
            return $prefix === 'platform' || $prefix === 'agency' ? self::PREFIXES[$prefix] : 'exports_deletions';
        }
        if (str_ends_with($verb, 'settings_updated')) {
            return 'settings';
        }

        return self::PREFIXES[$prefix] ?? 'other';
    }

    public static function groupLabel(string $group): string
    {
        $key = 'audit.groups.'.$group;
        $text = __($key);

        return is_string($text) && $text !== $key ? $text : __('Otros');
    }

    /**
     * Las acciones de un tipo, para filtrar la consulta.
     *
     * @return list<string>
     */
    public static function inGroup(string $group): array
    {
        return array_values(array_filter(self::all(), fn (string $a) => self::groupOf($a) === $group));
    }

    /**
     * Los tipos para el filtro: `[{key, label}]`.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function groups(): array
    {
        return array_map(fn (string $g) => ['key' => $g, 'label' => self::groupLabel($g)], self::GROUPS);
    }

    /**
     * Un texto de `lang/<idioma>/audit.php` cuya clave lleva puntos (`workspace.updated`), que `__()` partiría: primero
     * el del idioma del espacio de trabajo (es_MX y es_VE solo cambian palabras), si no el de la base.
     */
    public static function entry(string $section, string $key): ?string
    {
        $local = trans('audit.'.$section);
        if (is_array($local) && is_string($local[$key] ?? null) && $local[$key] !== '') {
            return $local[$key];
        }
        $base = $section === 'actions' ? self::texts() : trans('audit.'.$section, [], 'es');

        return is_array($base) && is_string($base[$key] ?? null) && $base[$key] !== '' ? $base[$key] : null;
    }

    /** @return array<string, string> */
    private static function texts(): array
    {
        if (self::$texts === null) {
            $texts = trans('audit.actions', [], 'es');
            self::$texts = is_array($texts) ? array_filter($texts, 'is_string') : [];
        }

        return self::$texts;
    }
}
