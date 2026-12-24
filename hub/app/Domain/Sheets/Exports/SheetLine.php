<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Models\SheetRow;

/** Lo que debe decir la fila de un registro, sin su código. `row` es su lugar en la cola; null si la hoja trae un código que ya no se sigue. */
final class SheetLine
{
    /** @param array<string, string|int|float|bool|SheetDate|null> $values por la clave de la columna, solo las de esa hoja */
    public function __construct(public readonly string $code, public readonly array $values, public readonly ?SheetRow $row, public readonly ?string $hash = null) {}

    /** new | sending | written | gone. Una sin seguimiento ya está en la hoja. */
    public function state(): string
    {
        return $this->row->state ?? 'written';
    }

    /**
     * La huella de lo que se escribe: si no cambió, no se llama a Google. Lleva la clave de la app para que nadie la pueda adivinar.
     *
     * @param  array<string, string|int|float|bool|SheetDate|null>  $values
     */
    public static function hash(string $linkId, array $values): string
    {
        $plain = array_map(fn (string|int|float|bool|SheetDate|null $v): string|int|float|bool|null => $v instanceof SheetDate ? $v->text() : $v, $values);

        return substr(hash_hmac('sha256', (string) json_encode($plain, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $linkId.config('app.key')), 0, 32);
    }
}
