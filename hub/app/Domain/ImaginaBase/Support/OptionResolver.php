<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use App\Domain\ImaginaBase\Models\BaseSync;

/**
 * Las opciones de los campos de selección de Base (0.64.0): da el `value` de la opción que corresponde a una palabra de
 * Growth (sin mayúsculas ni tildes) y, si no existe, la crea en Base con esa palabra. Hasta `NEW_PER_RUN` opciones
 * nuevas por campo en cada vuelta, para que un texto libre emparejado con una selección no la llene de opciones.
 */
final class OptionResolver
{
    public const NEW_PER_RUN = 50;

    private bool $dirty = false;

    /** @var array<int, int> */
    private array $created = [];

    public function __construct(private readonly BaseSync $sync, private readonly BaseClient $client) {}

    /** @return callable(string): ?string */
    public function for(int $fieldId): callable
    {
        return fn (string $word): ?string => $this->value($fieldId, $word);
    }

    public function value(int $fieldId, string $word): ?string
    {
        $word = trim(mb_substr($word, 0, 190));
        if ($word === '') {
            return null;
        }
        $found = ValueCodec::optionValue($this->sync->meta($fieldId), $word);
        if ($found !== null || ($this->created[$fieldId] ?? 0) >= self::NEW_PER_RUN) {
            return $found;
        }
        $value = GrowthFields::slug($word) !== '' ? mb_substr(GrowthFields::slug($word), 0, 190) : $word;
        $field = $this->client->addOption($this->sync->list_id, $fieldId, $value, $word);
        $this->created[$fieldId] = ($this->created[$fieldId] ?? 0) + 1;
        $meta = (array) $this->sync->field_meta;
        $current = $meta['f'.$fieldId] ?? ['type' => 'select', 'label' => '', 'slug' => '', 'options' => [], 'target_list_id' => null];
        if (isset($field['config']) || isset($field['type'])) {
            $current = FieldMeta::of($field + ['type' => $current['type'] ?? 'select']);
        } else {
            $current['options'][] = ['value' => $value, 'label' => $word];
        }
        $meta['f'.$fieldId] = $current;
        $this->sync->field_meta = $meta;
        $this->dirty = true;

        return ValueCodec::optionValue($current, $word) ?? $value;
    }

    /** Guarda las opciones nuevas en `field_meta`. */
    public function persist(): void
    {
        if ($this->dirty) {
            $this->sync->save();
            $this->dirty = false;
        }
    }
}
