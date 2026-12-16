<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use App\Domain\ImaginaBase\Models\BaseSync;

/**
 * Lo que se guarda de cada campo de una lista de Base en `base_syncs.field_meta` (0.64.0): tipo, nombre, opciones y la
 * lista de destino de una relación. Se vuelve a leer al guardar el emparejamiento y en la vuelta completa de cada noche.
 */
final class FieldMeta
{
    /**
     * @param  array<string, mixed>  $field  un `Field` de la API de Base
     * @return array{type: string, label: string, slug: string, options: list<array{value: string, label: string}>, target_list_id: int|null}
     */
    public static function of(array $field): array
    {
        $config = is_array($field['config'] ?? null) ? $field['config'] : [];
        $options = [];
        foreach ((array) ($config['options'] ?? []) as $option) {
            if (is_array($option) && isset($option['value']) && is_scalar($option['value'])) {
                $options[] = ['value' => (string) $option['value'], 'label' => (string) ($option['label'] ?? $option['value'])];
            } elseif (is_string($option) && $option !== '') {
                $options[] = ['value' => $option, 'label' => $option];
            }
        }
        $target = $config['target_list_id'] ?? null;

        return [
            'type' => (string) ($field['type'] ?? 'text'),
            'label' => (string) ($field['label'] ?? ''),
            'slug' => (string) ($field['slug'] ?? ''),
            'options' => $options,
            'target_list_id' => is_numeric($target) ? (int) $target : null,
        ];
    }

    /** Vuelve a leer los campos de la lista y los guarda en la sincronización. */
    public static function refresh(BaseSync $sync, BaseClient $client): void
    {
        $meta = [];
        foreach ($client->fields($sync->list_id) as $field) {
            if (isset($field['id'])) {
                $meta['f'.(int) $field['id']] = self::of($field);
            }
        }
        $sync->forceFill(['field_meta' => $meta])->save();
    }
}
