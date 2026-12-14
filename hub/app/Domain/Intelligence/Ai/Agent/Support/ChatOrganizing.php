<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

/**
 * Lo que el agente ordena en el chat (0.24.0, inteligencia.md §6.19): **la** forma de `ai_agent_settings.organize` con
 * sus valores por defecto (todo apagado: el dueño elige qué hace). Cinco partes:
 *
 * - `labels`: pone etiquetas de una lista que escribe el dueño, cada una con cuándo ponerla. Nunca crea otras.
 * - `fields`: llena los campos propios del contacto marcados para la IA (`ContactField::ai_fill`) con lo que escribió el
 *   cliente; nunca pisa lo que guardó una persona.
 * - `notes`: deja una nota interna para el equipo (con `when`: cuándo).
 * - `close`: cierra el chat después de responder cuando cumplió su objetivo (`when`: cuál es).
 * - `stage` (0.46.0): mueve el lead abierto de la persona a una etapa siguiente del embudo cuando se cumple lo que el dueño
 *   escribió en esa etapa (`Services\Leads\Support\StageRules`). Nunca hacia atrás, nunca a ganado ni a perdido.
 *
 * Entra en el borrador que se publica (`AgentConfig::DRAFT_FIELDS`). Las herramientas son `Tools\OrganizeTools` y lo que
 * pidió el modelo lo aplica `Actions\ApplyChatOrganizing` al terminar el turno.
 */
final class ChatOrganizing
{
    public const LABELS_MAX = 20;

    /** Lo mismo que acepta una etiqueta de la bandeja (`UpdateConversation::labels`). */
    public const LABEL_MAX = 32;

    public const WHEN_MAX = 300;

    /** El largo de una nota de la IA. */
    public const NOTE_MAX = 600;

    /** Lo que se hace como mucho en un turno. */
    public const LABELS_PER_TURN = 3;

    public const FIELDS_PER_TURN = 5;

    public const NOTES_PER_TURN = 1;

    /**
     * @return array{labels: array{enabled: bool, list: list<array{name: string, when: string}>}, fields: array{enabled: bool},
     *               notes: array{enabled: bool, when: string|null}, close: array{enabled: bool, when: string|null},
     *               stage: array{enabled: bool}}
     */
    public static function normalize(mixed $saved): array
    {
        $o = is_array($saved) ? $saved : [];
        $labels = is_array($o['labels'] ?? null) ? $o['labels'] : [];
        $list = [];
        foreach ((array) ($labels['list'] ?? []) as $item) {
            $name = is_array($item) ? self::clean((string) ($item['name'] ?? ''), self::LABEL_MAX) : '';
            if ($name === '' || in_array(mb_strtolower($name), array_map(fn (array $l) => mb_strtolower($l['name']), $list), true)) {
                continue;
            }
            $list[] = ['name' => $name, 'when' => self::clean((string) ($item['when'] ?? ''), self::WHEN_MAX)];
        }
        $part = fn (string $key): array => is_array($o[$key] ?? null) ? $o[$key] : [];
        $when = fn (array $p): ?string => ($w = self::clean((string) ($p['when'] ?? ''), self::WHEN_MAX)) !== '' ? $w : null;

        return [
            'labels' => ['enabled' => (bool) ($labels['enabled'] ?? false), 'list' => array_slice($list, 0, self::LABELS_MAX)],
            'fields' => ['enabled' => (bool) ($part('fields')['enabled'] ?? false)],
            'notes' => ['enabled' => (bool) ($part('notes')['enabled'] ?? false), 'when' => $when($part('notes'))],
            'close' => ['enabled' => (bool) ($part('close')['enabled'] ?? false), 'when' => $when($part('close'))],
            'stage' => ['enabled' => (bool) ($part('stage')['enabled'] ?? false)],
        ];
    }

    /**
     * ¿Hace algo? (si nada está prendido, no hay herramientas ni reglas en el system)
     *
     * @param  array{labels: array{enabled: bool, list: list<array{name: string, when: string}>}, fields: array{enabled: bool},
     *               notes: array{enabled: bool, when: string|null}, close: array{enabled: bool, when: string|null},
     *               stage: array{enabled: bool}}  $rules
     */
    public static function anyOn(array $rules): bool
    {
        return ($rules['labels']['enabled'] && $rules['labels']['list'] !== []) || $rules['fields']['enabled'] || $rules['notes']['enabled'] || $rules['close']['enabled']
            || $rules['stage']['enabled'];
    }

    private static function clean(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, $max);
    }
}
