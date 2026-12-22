<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Jobs\CheckImaginaWhatsNumber;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Console\Command;

/**
 * Cada cinco minutos (0.77.0): pregunta a Imagina Whats si cada número sigue vinculado (`CheckImaginaWhatsNumber`). Los números se
 * reparten en cuatro minutos para no pasar sus límites (60 peticiones por minuto por clave y 180 por la IP del servidor).
 */
final class CheckImaginaWhatsCommand extends Command
{
    private const SPREAD_SECONDS = 240;

    protected $signature = 'igr:imagina-whats:check';

    protected $description = 'Revisa que los números de Imagina Whats sigan vinculados y trae lo que faltó';

    public function handle(): int
    {
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', ChannelAccount::IMAGINA_WHATS)->where('status', '!=', 'disconnected')->orderBy('id')->get(['id', 'workspace_id']);
        foreach ($accounts->values() as $i => $account) {
            CheckImaginaWhatsNumber::dispatch($account->workspace_id, $account->id)->delay(now()->addSeconds((int) floor($i * min(4, self::SPREAD_SECONDS / $accounts->count()))));
        }
        $this->line("Números por revisar: {$accounts->count()}");

        return self::SUCCESS;
    }
}
