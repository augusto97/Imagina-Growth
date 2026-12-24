<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

/**
 * Un «Cuando algo no pasa» que se copia a otro negocio (0.93.0): viaja qué no pasa, cuánto tiempo y lo que vale en cualquier parte. Lo que es de
 * ese negocio (sus canales, sus equipos, sus servicios, las etapas de su embudo) no, porque allá no existe.
 *
 * Una lista que queda vacía significa «todos», y una que solo miraba Instagram pasaría a mirar cada chat del otro negocio sin que nadie lo sepa.
 * Por eso el comienzo recuerda qué se le quitó (`dropped`) hasta que alguien elija lo suyo: lo dice al abrirla y antes de prenderla.
 */
final class WatchCopy
{
    /** Un ID de este negocio, solo o con algo detrás (una etapa: `lpl_…:new`). */
    private const OWN = '/^[a-z]{1,5}_[0-9A-HJKMNP-TV-Z]{26}(:|$)/';

    /**
     * @param  array<string, mixed>  $trigger
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    public static function portable(array $trigger, array &$warnings): array
    {
        if (WatchRule::name($trigger) === null) {
            return $trigger;
        }
        $settings = (array) ($trigger['settings'] ?? []);
        $dropped = [];
        foreach ($settings as $field => $value) {
            $own = is_array($value) ? array_filter($value, fn ($v): bool => is_string($v) && preg_match(self::OWN, $v) === 1) : [];
            if ($own !== []) {
                $settings[$field] = array_values(array_diff_key((array) $value, $own));
                $dropped[] = (string) $field;
            }
        }
        if ($dropped === []) {
            return $trigger;
        }
        $warnings[] = (string) __('«Cuándo empieza» llega sin :what, que son de otro negocio: aquí mira todo. Elige lo tuyo antes de prenderla.', ['what' => implode(', ', array_map(self::word(...), $dropped))]);

        return ['settings' => $settings, 'dropped' => array_values(array_unique([...(array) ($trigger['dropped'] ?? []), ...$dropped]))] + $trigger;
    }

    /**
     * Lo que se le quitó al copiarla y todavía mira todo. Al elegir algo, se olvida.
     *
     * @param  array<string, mixed>  $settings  ya revisados
     * @return list<string>
     */
    public static function dropped(mixed $raw, array $settings): array
    {
        return array_values(array_unique(array_filter((array) $raw, fn ($field): bool => is_string($field) && ($settings[$field] ?? null) === [])));
    }

    private static function word(string $field): string
    {
        return match ($field) {
            'channels' => __('los canales que miraba'),
            'teams' => __('los equipos que miraba'),
            'services' => __('los servicios que miraba'),
            'stages' => __('las etapas que miraba'),
            default => __('algo de lo que miraba'),
        };
    }
}
