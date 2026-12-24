<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality\Console;

use App\Domain\Inbox\Quality\ScorePeople;
use Illuminate\Console\Command;

/**
 * Cada noche (0.88.0, docs/diseno/equipo-en-orden.md §7): a las notas de antes de la 0.88.0 les pone a nombre de quién quedan y el mensaje
 * que las explica (`ScorePeople`), por tandas, hasta terminar. No gasta IA: sale de quién escribió cada mensaje. Las nuevas ya nacen así.
 */
final class ScorePeopleCommand extends Command
{
    protected $signature = 'igr:quality:people {--limit='.ScorePeople::PER_RUN.'}';

    protected $description = 'Les pone nombre a las notas de los chats que se calificaron antes de la 0.88.0';

    public function handle(): int
    {
        $done = ScorePeople::old(max(1, (int) $this->option('limit')));
        $this->info(__(':done notas completadas.', ['done' => $done]));

        return self::SUCCESS;
    }
}
