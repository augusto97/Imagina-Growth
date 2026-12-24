<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;

/** Lo que debe decir la fila de un registro, sin su código. `row` es su lugar en la cola; null si la hoja trae un código que ya no se sigue. */
final class SheetLine
{
    /** @param array<string, string|int|float|bool|SheetDate|null> $values por la clave de la columna, solo las de esa hoja */
    public function __construct(public readonly string $code, public readonly array $values, public readonly ?SheetRow $row, public readonly ?string $hash = null) {}

    /** La fila de un registro, según lo que dice hoy; si ya no existe, vacía y con la marca donde iba el nombre, para que no parezca un hueco. */
    public static function of(SheetLink $link, string $record, string $id, ?ExportRecord $says, ?SheetRow $row): self
    {
        $keys = array_values(array_diff(array_column((array) $link->columns, 'key'), [ExportColumn::CODE]));
        $values = array_fill_keys($keys, null);
        if ($says !== null) {
            $values = array_replace($values, array_intersect_key($says->values, $values));

            return new self(ExportCodes::of($record, $id), $values, $row, self::hash($link->id, $values));
        }
        $why = $row?->erase === 'merged' ? 'merged' : 'deleted';
        $row?->forceFill(['erase' => $why]);
        if ($keys !== []) {
            $values[in_array('name', $keys, true) ? 'name' : $keys[0]] = (string) __('sheets.erased.'.$why);
        }

        return new self(ExportCodes::of($record, $id), $values, $row);
    }

    /** new | sending | written | gone. Una sin seguimiento ya está en la hoja. */
    public function state(): string
    {
        return $this->row->state ?? 'written';
    }

    /**
     * La huella de lo que se escribe: si no cambió, no se llama a Google. Lleva la clave de la app para que nadie la pueda adivinar. Una celda
     * vacía no cuenta: agregar una columna no vuelve a escribir las filas que no tienen qué poner ahí.
     *
     * @param  array<string, string|int|float|bool|SheetDate|null>  $values
     */
    private static function hash(string $linkId, array $values): string
    {
        $plain = array_map(fn (string|int|float|bool|SheetDate $v): string|int|float|bool => $v instanceof SheetDate ? $v->text() : $v, array_filter($values, fn ($v): bool => $v !== null));

        return substr(hash_hmac('sha256', (string) json_encode($plain, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $linkId.config('app.key')), 0, 32);
    }
}
