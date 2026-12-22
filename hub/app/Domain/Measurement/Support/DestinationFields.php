<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Support;

use App\Domain\Measurement\Enums\Platform;

/** Campos de credenciales por plataforma: cuáles son secretos (nunca vuelven a la SPA) y cuáles públicos. */
final class DestinationFields
{
    /** @var array<string, array<string, bool>> plataforma => campo => es secreto */
    private const FIELDS = [
        'meta' => [
            'dataset_id' => false, 'access_token' => true,
            'ad_account_id' => false, 'ads_access_token' => true,
        ],
        'google' => [
            'measurement_id' => false, 'api_secret' => true,
            'ads_customer_id' => false, 'ads_login_customer_id' => false,
            'conversion_action_purchase' => false, 'conversion_action_lead' => false, 'conversion_action_lead_qualified' => false,
            'conversion_action_lead_won' => false, 'conversion_action_contact' => false,
            'oauth_client_id' => false, 'oauth_client_secret' => true, 'oauth_refresh_token' => true,
            'ads_developer_token' => true,
        ],
        'tiktok' => [
            'pixel_code' => false, 'access_token' => true,
            'advertiser_id' => false, 'ads_access_token' => true,
        ],
        // LinkedIn (0.66.0): solo con la conexión (el token sale de ella). La cuenta publicitaria y la regla de
        // conversión de cada evento (`urn:lla:llaPartnerConversion:{id}`, se guarda el ID).
        'linkedin' => [
            'ad_account_id' => false,
            'conversion_rule_purchase' => false, 'conversion_rule_lead' => false, 'conversion_rule_sign_up' => false,
            'conversion_rule_add_to_cart' => false, 'conversion_rule_start_checkout' => false, 'conversion_rule_view_content' => false,
            'conversion_rule_contact' => false, 'conversion_rule_lead_qualified' => false, 'conversion_rule_lead_won' => false,
        ],
    ];

    /** Lo que es de una cuenta y no sirve en otra (0.80.0): las acciones y reglas de conversión, el administrador y la clave. */
    private const BELONGS_TO = [
        'google' => [
            'ads_customer_id' => ['ads_login_customer_id', 'conversion_action_purchase', 'conversion_action_lead', 'conversion_action_lead_qualified', 'conversion_action_lead_won', 'conversion_action_contact'],
            'measurement_id' => ['api_secret'],
        ],
        'linkedin' => [
            'ad_account_id' => ['conversion_rule_purchase', 'conversion_rule_lead', 'conversion_rule_sign_up', 'conversion_rule_add_to_cart', 'conversion_rule_start_checkout',
                'conversion_rule_view_content', 'conversion_rule_contact', 'conversion_rule_lead_qualified', 'conversion_rule_lead_won'],
        ],
    ];

    /** La cuenta a la que llega cada envío: si cambia, su última entrega y su error ya no hablan de ella (0.80.0). */
    private const TARGET_ACCOUNT = ['meta_capi' => 'dataset_id', 'ga4' => 'measurement_id', 'google_data_manager' => 'ads_customer_id', 'tiktok_events' => 'pixel_code', 'linkedin_capi' => 'ad_account_id'];

    /**
     * Lo guardado con lo que se eligió ahora (0.80.0): un valor lo cambia, null lo quita («No usar») y lo que no viene se
     * conserva. Al cambiar o quitar una cuenta se va todo lo que era de la anterior y no se eligió de nuevo.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, string|null>  $new
     * @return array<string, mixed>
     */
    public static function merge(Platform $platform, array $current, array $new): array
    {
        $chosen = array_filter($new, fn ($v) => $v !== null && $v !== '');
        $out = array_replace(array_diff_key($current, $new), $chosen);
        foreach (self::BELONGS_TO[$platform->value] ?? [] as $account => $fields) {
            if (! self::same($current[$account] ?? null, $out[$account] ?? null)) {
                $out = array_diff_key($out, array_diff_key(array_flip($fields), $chosen));
            }
        }

        return $out;
    }

    /**
     * ¿Ese envío sigue yendo a la misma cuenta?
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function sameAccount(string $target, array $before, array $after): bool
    {
        $field = self::TARGET_ACCOUNT[$target] ?? null;

        return $field === null || self::same($before[$field] ?? null, $after[$field] ?? null);
    }

    /** «123-456-7890» y «1234567890» son la misma cuenta. */
    private static function same(mixed $a, mixed $b): bool
    {
        $clean = fn (mixed $v) => strtolower((string) preg_replace('/[^a-z0-9]/i', '', is_string($v) ? $v : ''));

        return $clean($a) === $clean($b);
    }

    /** @return array<string, bool> */
    public static function for(Platform $platform): array
    {
        return self::FIELDS[$platform->value];
    }

    /**
     * Credenciales para la SPA: los públicos tal cual, los secretos enmascarados.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string|null>
     */
    public static function present(Platform $platform, array $config): array
    {
        $out = [];
        foreach (self::FIELDS[$platform->value] as $field => $secret) {
            $value = $config[$field] ?? null;
            if (! is_string($value) || $value === '') {
                $out[$field] = null;

                continue;
            }
            $out[$field] = $secret ? '••••'.mb_substr($value, -4) : $value;
        }

        return $out;
    }

    /**
     * ID público del píxel que va al sitio en el modo «completo».
     *
     * @param  array<string, mixed>  $config
     */
    public static function pixelId(Platform $platform, array $config): ?string
    {
        $key = match ($platform) {
            Platform::Meta => 'dataset_id',
            Platform::Google => 'measurement_id',
            Platform::TikTok => 'pixel_code',
            // El Insight Tag no lo pone el plugin: LinkedIn va solo desde el servidor.
            Platform::LinkedIn => null,
        };
        if ($key === null) {
            return null;
        }
        $value = $config[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
