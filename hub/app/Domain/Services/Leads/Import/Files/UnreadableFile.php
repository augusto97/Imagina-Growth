<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Files;

/** Un archivo que no se puede leer, con el motivo en palabras para quien lo subió. */
final class UnreadableFile extends \RuntimeException
{
    /** @param  string  $reason  empty | headers | one_column | no_people | old_excel | sheet | zip | zip_locked | too_large | type */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function text(): string
    {
        return match ($this->reason) {
            'empty' => __('El archivo está vacío.'),
            'headers' => __('El archivo solo trae los títulos de las columnas, sin ninguna fila. Revisa en el otro programa que no haya un filtro puesto y expórtalo otra vez.'),
            'one_column' => __('El archivo trae una sola columna: así no se sabe de quién es cada venta ni en qué va. Expórtalo otra vez con todas las columnas.'),
            'no_people' => __('En este archivo no encontramos el teléfono ni el correo de nadie. Expórtalo otra vez con esas columnas.'),
            'old_excel' => __('Es un Excel de los de antes (.xls). Ábrelo, elige «Guardar como» y guárdalo como .xlsx o .csv.'),
            'sheet' => __('Es una hoja de otro programa (Numbers, LibreOffice). Ábrela allá y expórtala como .xlsx o .csv.'),
            'zip' => __('Abrimos el ZIP y no hay ninguna hoja (.csv o .xlsx) adentro.'),
            'zip_locked' => __('El ZIP tiene clave. Ábrelo en tu computador y sube la hoja que trae adentro.'),
            'too_large' => __('El archivo es demasiado grande para leerlo de una vez. Expórtalo por partes (por ejemplo, un año a la vez).'),
            default => __('No es una hoja que podamos leer. Sube el archivo que bajaste del otro programa: .csv, .xlsx o el ZIP que los trae.'),
        };
    }
}
