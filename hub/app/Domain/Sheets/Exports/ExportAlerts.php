<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;

/** Una hoja dejó de guardarse y hace falta que alguien haga algo: se avisa una vez a quien administra el negocio. */
final class ExportAlerts
{
    public function broke(SheetLink $link): void {}
}
