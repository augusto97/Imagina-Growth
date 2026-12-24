<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetAppendRunner;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Un dato que el agente le pregunta al cliente, como lo arma la pantalla de una hoja o de una app de la lista (0.90.0). Su nombre corto sale de
 * cómo se llama y ya no cambia: con otro habría que probar la acción otra vez.
 */
final class AskedField
{
    private const RESERVED = ['contacto', 'conversacion', 'respuesta', SheetAppendRunner::AGAIN];

    /**
     * Las reglas de lo que manda la pantalla, colgadas de `$at` («columns.*.field», «fields.*»).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $at): array
    {
        return [
            $at.'.key' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9_]{1,32}$/'],
            $at.'.label' => ['sometimes', 'nullable', 'string', 'max:60'],
            $at.'.type' => ['sometimes', Rule::in(AgentAction::FIELD_TYPES)],
            $at.'.required' => ['sometimes', 'boolean'],
            $at.'.description' => ['sometimes', 'nullable', 'string', 'max:'.AgentAction::FIELD_DESCRIPTION_MAX],
            $at.'.options' => ['sometimes', 'nullable', 'array', 'max:'.AgentAction::OPTIONS_MAX],
            $at.'.options.*' => ['string', 'max:60'],
            $at.'.from_customer' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  string  $title  cómo se llama si no le pusieron nombre: el título de su columna
     * @param  string  $at  dónde está en lo que mandó la pantalla, para señalar un error
     * @param  list<string>  $taken  los nombres cortos que ya están
     * @return array{key: string, label: string, type: string, required: bool, description: string|null, options: list<string>, from_customer: bool}
     */
    public static function read(array $f, string $title, string $at, array $taken): array
    {
        $label = trim((string) ($f['label'] ?? ''));
        $label = $label !== '' ? $label : mb_substr($title, 0, 60);
        $type = (string) ($f['type'] ?? 'string');
        $options = array_values(array_unique(array_filter(array_map(fn ($o): string => trim((string) $o), (array) ($f['options'] ?? [])), fn (string $o): bool => $o !== '')));
        if ($type === 'enum' && $options === []) {
            throw ValidationException::withMessages([$at.'.options' => __('Escribe las opciones de la lista.')]);
        }
        $base = is_string($f['key'] ?? null) && $f['key'] !== '' ? $f['key'] : trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($label))), '_'), 0, 28), '_');
        $base = $base === '' || in_array($base, self::RESERVED, true) ? 'dato' : $base;
        for ($n = 1, $key = $base; in_array($key, $taken, true); $key = $base.'_'.(++$n)) {
        }
        $description = is_string($f['description'] ?? null) ? trim($f['description']) : '';

        return ['key' => $key, 'label' => $label, 'type' => $type, 'required' => (bool) ($f['required'] ?? true), 'description' => $description !== '' ? $description : null,
            'options' => $type === 'enum' ? $options : [], 'from_customer' => (bool) ($f['from_customer'] ?? false)];
    }
}
