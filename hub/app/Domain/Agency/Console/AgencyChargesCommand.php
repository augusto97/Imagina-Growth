<?php

declare(strict_types=1);

namespace App\Domain\Agency\Console;

use App\Domain\Agency\Earnings\TellCharges;
use App\Domain\Agency\Models\AgencyClientPrice;
use Illuminate\Console\Command;
use Throwable;

/** Cada hora: a los dueños de cada agencia, a quién le toca cobrarle hoy (0.94.0, `TellCharges`). */
final class AgencyChargesCommand extends Command
{
    protected $signature = 'igr:agency:charges';

    protected $description = 'Avisa a los dueños de cada agencia a quién le toca cobrarle hoy';

    public function handle(TellCharges $tell): int
    {
        foreach (AgencyClientPrice::query()->whereNull('ends_on')->where('amount', '>', 0)->distinct()->pluck('account_id') as $accountId) {
            try {
                $tell->handle((string) $accountId);
            } catch (Throwable $e) {
                report($e); // las demás agencias siguen
            }
        }

        return self::SUCCESS;
    }
}
