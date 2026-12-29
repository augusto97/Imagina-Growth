<?php

declare(strict_types=1);

namespace App\Domain\Backups\Console;

use App\Domain\Backups\Restore\SettleRestore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Para `growth-restore` (0.97.0): pone en orden la base que acaba de volver de una copia, antes de encender lo que envía. Lo
 * que hizo queda en palabras, para la persona que está restaurando. No se programa ni se corre a mano.
 */
final class RestoreSettleCommand extends Command
{
    protected $signature = 'igr:restore:settle {since : La hora de la copia (UTC)}
        {--stamp= : El nombre de la copia}
        {--kept : Encima de la copia quedó lo que ya se envió (igr:restore:keep)}';

    protected $description = 'Pone en orden la base que acaba de volver de una copia de seguridad';

    public function handle(SettleRestore $settle): int
    {
        try {
            $since = CarbonImmutable::parse((string) $this->argument('since'), 'UTC')->utc();
        } catch (Throwable) {
            $this->error('La hora de la copia no es válida.');

            return self::FAILURE;
        }
        $done = $settle->handle($since, (bool) $this->option('kept'), (string) $this->option('stamp'));

        $say = function (int $n, string $one, string $many): void {
            if ($n > 0) {
                $this->line('    '.($n === 1 ? $one : sprintf($many, $n)));
            }
        };
        $say($done['campaigns_draft'], 'Una campaña que ya tenía que haber salido quedó en borrador: hay que aprobarla otra vez.', '%d campañas que ya tenían que haber salido quedaron en borrador: hay que aprobarlas otra vez.');
        $say($done['campaigns_paused'], 'Una campaña que se estaba enviando quedó en pausa.', '%d campañas que se estaban enviando quedaron en pausa.');
        $say($done['stopped'], 'Se detuvo un mensaje pendiente que seguramente ya había salido.', 'Se detuvieron %d mensajes pendientes que seguramente ya habían salido.');
        $say($done['erasures'], 'Volvió una persona que había pedido borrar sus datos: queda la solicitud para borrarla otra vez.', 'Volvieron %d personas que habían pedido borrar sus datos: quedan las solicitudes para borrarlas otra vez.');
        $say($done['stores'], 'Una tienda va a mandar otra vez sus pedidos desde ese día.', '%d tiendas van a mandar otra vez sus pedidos desde ese día.');

        return self::SUCCESS;
    }
}
