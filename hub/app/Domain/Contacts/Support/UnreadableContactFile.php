<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

/** Un archivo de contactos que no se puede leer; `reason` (zip, xml, no_sheet, too_large, type) es solo para el registro. */
final class UnreadableContactFile extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
