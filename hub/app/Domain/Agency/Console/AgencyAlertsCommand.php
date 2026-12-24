<?php

declare(strict_types=1);

namespace App\Domain\Agency\Console;

use App\Domain\Agency\Alerts\AlertWatch;
use Illuminate\Console\Command;

/**
 * Lo que se les cayó a los clientes de las agencias (0.87.0, `AlertWatch`), cada minuto: mira qué volvió y le cuenta a cada agencia, junto, lo
 * que falte. Una agencia que falla no detiene a las demás.
 */
final class AgencyAlertsCommand extends Command
{
    protected $signature = 'igr:agency:alerts';

    protected $description = 'Le cuenta a cada agencia qué se les cayó a sus clientes y qué volvió';

    public function handle(AlertWatch $watch): int
    {
        $watch->look();
        $watch->tell();

        return self::SUCCESS;
    }
}
