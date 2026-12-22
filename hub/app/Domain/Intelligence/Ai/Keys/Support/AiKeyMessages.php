<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

/**
 * Lo que pasó con la clave de IA de un negocio, dicho al negocio (0.70.0): al conectarla y cuando una llamada falla. Es
 * su cuenta en su proveedor, así que se le dice qué hacer allá; nunca se habla de la cuenta de la plataforma.
 */
final class AiKeyMessages
{
    /** Dónde se crea la clave, como en los enlaces de la guía (`GUIDE_LINKS` de la SPA). */
    private const KEYS = ['anthropic' => 'platform.claude.com/settings/keys', 'openai' => 'platform.openai.com/api-keys', 'gemini' => 'aistudio.google.com/api-keys', 'openrouter' => 'openrouter.ai/settings/keys'];

    /** Dónde se recarga el saldo o se sube el límite. */
    private const BILLING = ['anthropic' => 'platform.claude.com/settings/billing', 'openai' => 'platform.openai.com/settings/organization/billing/overview', 'gemini' => 'aistudio.google.com', 'openrouter' => 'openrouter.ai/settings/credits'];

    public static function for(string $provider, string $code, ?string $model = null): string
    {
        $name = AiProviders::label($provider);
        $model = $model !== null && $model !== '' ? $model : __('ese modelo');

        return self::text(match ($code) {
            // 0.81.0: la página exacta donde se crea la clave o se recarga.
            'auth', 'no_key' => __(':provider no reconoce la clave. Créala otra vez en :url, cópiala completa y conéctala de nuevo.', ['provider' => $name, 'url' => self::KEYS[$provider] ?? $name]),
            'billing' => __('Tu cuenta de :provider no tiene saldo o llegó a su límite de gasto. Recárgala en :url y vuelve a probar.', ['provider' => $name, 'url' => self::BILLING[$provider] ?? $name]),
            'permission' => __('La clave no tiene permiso para usar :model en :provider. Revisa los permisos de la clave o elige otro modelo.', ['provider' => $name, 'model' => $model]),
            'model' => __(':provider no tiene :model para tu cuenta. Elige otro modelo en Ajustes → IA.', ['provider' => $name, 'model' => $model]),
            'schema', 'bad_request' => __(':provider rechazó la petición con :model. Prueba con otro modelo en Ajustes → IA.', ['provider' => $name, 'model' => $model]),
            'rate_limit' => __(':provider recibió demasiadas peticiones de tu clave. Espera un minuto o sube el límite en tu cuenta.', ['provider' => $name]),
            'overloaded' => __(':provider está saturado o con fallas ahora. Prueba en unos minutos.', ['provider' => $name]),
            'timeout' => __(':provider tardó demasiado en responder. Prueba otra vez en un momento.', ['provider' => $name]),
            'network' => __('No se pudo conectar con :provider. Prueba otra vez en un momento.', ['provider' => $name]),
            'refusal' => __('La clave funciona: el modelo respondió.'),
            default => __(':provider no respondió como se esperaba. Revisa el detalle y vuelve a probar.', ['provider' => $name]),
        });
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
