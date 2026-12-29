<?php

declare(strict_types=1);

namespace App\Domain\Backups\Console;

use App\Domain\Backups\Restore\KeptTables;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Para `growth-restore` (0.97.0): qué se saca de la base de hoy antes de cambiarla por la de la copia. Una línea por tabla,
 * «tabla⇥condición»; el volcado lo hace mariadb-dump, que no carga nada en memoria.
 */
final class RestoreKeepCommand extends Command
{
    protected $signature = 'igr:restore:keep {since : La hora de la copia (UTC)}';

    protected $description = 'Lo que no vuelve atrás al restaurar una copia: una tabla y su condición por línea';

    public function handle(): int
    {
        try {
            $since = CarbonImmutable::parse((string) $this->argument('since'), 'UTC')->utc();
        } catch (Throwable) {
            $this->error('La hora de la copia no es válida.');

            return self::FAILURE;
        }
        foreach (KeptTables::since($since->format('Y-m-d H:i:s')) as $table => $where) {
            $this->line($table."\t".$where);
        }

        return self::SUCCESS;
    }
}
