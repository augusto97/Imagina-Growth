<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

/**
 * Los ajustes del seguimiento automático (0.73.0, modulos.md M11, `agent_settings.follow_up` y el de cada agente):
 *
 * - `enabled`: apagado mientras nadie lo prenda (la bienvenida lo ofrece prendido).
 * - `steps`: cuántas horas esperar antes de cada mensaje, contadas desde nuestro último mensaje (de 1 a `MAX_STEPS`).
 * - `team`: también cuando lo último lo escribió una persona del equipo.
 * - `best_hour`: los mensajes de uno o más días después salen a la hora en que la persona suele responder.
 * - `ask_permission`: el último mensaje que cabe en las primeras 24 horas de WhatsApp lleva la pregunta de permiso
 *   («Sí, quiero» o «No, gracias»): sin permiso no hay seguimiento después de un día.
 * - `other_channels`: si por ese chat ya no se puede, por WhatsApp o correo (a quien aceptó).
 * - `paid_templates`: usar la plantilla de reactivación aunque Meta la cobre. Apagado: solo en la ventana gratis de un anuncio.
 *
 * Lo que se guardó antes de la 0.73.0 (`after_hours` y `max`) se lee igual que funcionaba: los mismos tiempos y solo en
 * los chats que atendía la IA, por el mismo chat.
 *
 * @phpstan-type Rules array{enabled: bool, steps: list<int>, team: bool, best_hour: bool, ask_permission: bool, other_channels: bool, paid_templates: bool}
 */
final class FollowUpRules
{
    /** Las esperas que se pueden elegir, en horas (hasta dos semanas). */
    public const WAITS = [1, 2, 4, 8, 12, 20, 24, 48, 72, 120, 168, 240, 336];

    public const MAX_STEPS = 5;

    /** De fábrica: a las 4 horas, al día siguiente y a los 3 días de ese. */
    public const DEFAULT_STEPS = [4, 24, 72];

    /**
     * @param  array<mixed>|null  $stored
     * @return Rules
     */
    public static function from(?array $stored): array
    {
        $f = $stored ?? [];
        // Lo de antes solo pesa si estaba prendido: apagado, al prenderlo se ofrece lo de ahora.
        $legacy = ! isset($f['steps']) && ! empty($f['enabled']) && (isset($f['after_hours']) || isset($f['max']));
        if ($legacy) {
            $hours = (int) ($f['after_hours'] ?? 4);
            $steps = array_fill(0, max(1, min(2, (int) ($f['max'] ?? 1))), in_array($hours, self::WAITS, true) ? $hours : 4);
        } else {
            $steps = self::steps($f['steps'] ?? null);
        }

        return [
            'enabled' => (bool) ($f['enabled'] ?? false),
            'steps' => $steps,
            'team' => (bool) ($f['team'] ?? ! $legacy),
            'best_hour' => (bool) ($f['best_hour'] ?? true),
            'ask_permission' => (bool) ($f['ask_permission'] ?? ! $legacy),
            'other_channels' => (bool) ($f['other_channels'] ?? ! $legacy),
            'paid_templates' => (bool) ($f['paid_templates'] ?? false),
        ];
    }

    /**
     * Lo que llega de la pantalla, la API o MCP encima de lo que había. Con `steps` nuevos se olvidan `after_hours` y
     * `max`; con solo esos dos (un cliente de antes de la 0.73.0), se traducen a `steps` sin tocar lo demás.
     *
     * @param  array<mixed>  $input
     * @param  array<mixed>|null  $stored
     * @return Rules
     */
    public static function merge(array $input, ?array $stored): array
    {
        $current = self::from($stored);
        if (! isset($input['steps']) && (isset($input['after_hours']) || isset($input['max']))) {
            $input['steps'] = self::from(['enabled' => true, 'after_hours' => $input['after_hours'] ?? $current['steps'][0], 'max' => $input['max'] ?? min(2, count($current['steps']))])['steps'];
        }

        return self::from([...$current, ...array_intersect_key($input, $current)]);
    }

    /** @return Rules lo que prende la bienvenida: los tiempos de fábrica */
    public static function starter(): array
    {
        return self::from(['enabled' => true]);
    }

    /** @return list<int> */
    private static function steps(mixed $steps): array
    {
        $valid = array_values(array_filter(array_map(fn ($h) => is_numeric($h) ? (int) $h : 0, is_array($steps) ? $steps : []), fn (int $h) => in_array($h, self::WAITS, true)));

        return $valid === [] ? self::DEFAULT_STEPS : array_slice($valid, 0, self::MAX_STEPS);
    }
}
