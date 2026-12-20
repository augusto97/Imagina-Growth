<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

/**
 * Quién paga la IA de los negocios (0.70.0, Plataforma → Ajustes → IA → «Quién paga la IA»). Es **la** regla; nadie lee
 * `igr-ai.enabled`, `igr-ai.api_key` ni `igr-ai.billing` por su cuenta para decidir si hay IA.
 *
 * - `enabled` (IA encendida) es el interruptor de todo: apagado, no hay IA ni con la clave del negocio.
 * - `billing`:
 *   - `mixed` (de fábrica): la plataforma paga con su clave y solo con los modelos y el esfuerzo de sus ajustes; el
 *     negocio que quiera otro modelo, otro proveedor o más esfuerzo conecta su clave y ese consumo lo paga él.
 *   - `platform`: solo la plataforma; el negocio no puede conectar su clave.
 *   - `own`: la plataforma no paga IA; cada negocio la usa con su clave.
 */
final class AiAccess
{
    public const MIXED = 'mixed';

    public const PLATFORM = 'platform';

    public const OWN = 'own';

    public const BILLING = [self::MIXED, self::PLATFORM, self::OWN];

    /** El interruptor general de la IA. */
    public static function enabled(): bool
    {
        return (bool) config('igr-ai.enabled');
    }

    public static function billing(): string
    {
        $value = (string) config('igr-ai.billing', self::MIXED);

        return in_array($value, self::BILLING, true) ? $value : self::MIXED;
    }

    /** La clave de Anthropic de la plataforma (vacía si no hay). */
    public static function platformKey(): string
    {
        return trim((string) config('igr-ai.api_key'));
    }

    /** Si la plataforma paga la IA de los negocios con su clave (encendida, con clave y sin «cada negocio con su clave»). */
    public static function platformPays(): bool
    {
        return self::enabled() && self::billing() !== self::OWN && self::platformKey() !== '';
    }

    /**
     * Si la plataforma quiere pagar pero le falta la clave: se arregla en sus ajustes (al negocio se le dice que lo pida
     * a quien la administra).
     */
    public static function platformMissingKey(): bool
    {
        return self::enabled() && self::billing() !== self::OWN && self::platformKey() === '';
    }

    /** Si un negocio puede usar la IA con su propia clave. */
    public static function ownKeysAllowed(): bool
    {
        return self::enabled() && self::billing() !== self::PLATFORM;
    }

    /** Si la IA, de una forma u otra, puede funcionar en la plataforma (la de la plataforma o la clave de un negocio). */
    public static function anyway(): bool
    {
        return self::platformPays() || self::ownKeysAllowed();
    }
}
