<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Actions\ResolveStuckMessages;
use App\Domain\Messaging\Comments\Actions\ReleaseStuckComments;
use Illuminate\Console\Command;

/** Cada 5 minutos: resuelve los mensajes que se quedaron en `sending` (F9) o en la fila (0.75.0; ver ResolveStuckMessages), y los comentarios que la IA no terminó (0.81.0). */
final class ResolveStuckMessagesCommand extends Command
{
    protected $signature = 'igr:messages:stuck {--limit=500}';

    protected $description = 'Reintenta o marca como fallidos los mensajes que se quedaron enviándose';

    public function handle(ResolveStuckMessages $resolve, ReleaseStuckComments $comments): int
    {
        $out = $resolve->handle(limit: max(1, (int) $this->option('limit')));
        $this->line("Reintentados: {$out['retried']} · fallidos: {$out['failed']} · de vuelta a la fila: {$out['requeued']} · vencidos: {$out['expired']}");
        $this->line('Comentarios sin terminar que pasaron al equipo: '.$comments->handle());

        return self::SUCCESS;
    }
}
