<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Reception\ReceivingSetup;
use App\Domain\Messaging\Email\Reception\Reception;
use Illuminate\Console\Command;

/**
 * «Preparar ahora» de Plataforma → Ajustes → Correo que entra, desde el servidor y cada noche (0.96.0): deja a Amazon recibiendo y, si a la
 * regla, a la suscripción o al sitio de los correos les pasó algo, lo arregla. Se puede correr las veces que sea.
 */
final class MailSetupCommand extends Command
{
    protected $signature = 'igr:mail:setup';

    protected $description = 'Deja a Amazon SES recibiendo los correos de la plataforma, o dice qué falta';

    public function handle(ReceivingSetup $setup): int
    {
        if (Reception::via() !== Reception::AMAZON || Mailboxes::domain() === null) {
            $this->line(__('Los correos no se reciben con Amazon: no hay nada que preparar.'));

            return self::SUCCESS;
        }
        $result = $setup->ensure();
        foreach ($result['steps'] as $step) {
            $line = $step['key'].': '.$step['detail'];
            in_array($step['status'], ['ok', 'done'], true) ? $this->info($line) : $this->warn($line);
            foreach ($step['records'] as $record) {
                $this->line("  {$record['type']}  {$record['name']}  {$record['value']}");
            }
        }

        return $result['status'] === 'ready' ? self::SUCCESS : self::FAILURE;
    }
}
