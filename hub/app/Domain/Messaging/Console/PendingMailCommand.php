<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Email\Mailbox\HandleInboundEmail;
use App\Domain\Messaging\Email\Mailbox\ReadInboundEmail;
use App\Domain\Messaging\Models\InboundEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Un correo que llegó y no se terminó de leer (0.96.0): se reinició el servidor a mitad o la cola lo soltó. Se vuelve a intentar; el que
 * falla cada vez queda en «Otros correos», donde alguien lo puede abrir. Ninguno se pierde: el correo entero sigue guardado.
 */
final class PendingMailCommand extends Command
{
    protected $signature = 'igr:mail:pending';

    protected $description = 'Vuelve a leer los correos que llegaron y quedaron a medias';

    /** Más que los tres intentos de la cola con sus esperas. */
    private const STUCK_MINUTES = 10;

    private const BATCH = 500;

    public function handle(): int
    {
        $again = $left = 0;
        $rows = DB::table('inbound_emails')->where('state', InboundEmail::RECEIVED)->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES))
            ->orderBy('updated_at')->limit(self::BATCH)->get(['id', 'workspace_id', 'attempts']);
        foreach ($rows as $row) {
            $give = (int) $row->attempts >= HandleInboundEmail::MAX_ATTEMPTS;
            // Con la hora de ahora, si la cola va atrasada no se encola otra vez en cada vuelta.
            $changed = DB::table('inbound_emails')->where('id', $row->id)->where('state', InboundEmail::RECEIVED)
                ->update(['updated_at' => now()] + ($give ? ['state' => InboundEmail::OTHER, 'reason' => 'unreadable'] : []));
            if ($changed !== 1) {
                continue; // se terminó de leer mientras tanto
            }
            if ($give) {
                $left++;

                continue;
            }
            ReadInboundEmail::dispatch((string) $row->workspace_id, (string) $row->id);
            $again++;
        }
        $this->line("Correos que se vuelven a leer: {$again} · no se pudieron leer: {$left}");

        return self::SUCCESS;
    }
}
