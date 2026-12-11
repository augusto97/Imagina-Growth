<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Console;

use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Messaging\Models\Message;
use App\Support\Console\WorkspaceOption;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Cuenta los chats que llegaron de un anuncio antes de la 0.29.0 (R4): lee los entrantes de WhatsApp, Messenger e
 * Instagram de los últimos días y deja su fila en `ad_chat_arrivals` (idempotente por mensaje). Los de WhatsApp de antes
 * no guardaban el anuncio: quedan como «anuncio sin identificar».
 */
final class AdChatArrivalsCommand extends Command
{
    protected $signature = 'igr:ads:chat-arrivals {--days=90 : Días hacia atrás} {--workspace=* : ws_…}';

    protected $description = 'Cuenta los chats que llegaron de anuncios antes de la 0.29.0';

    public function handle(CurrentWorkspace $current): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        foreach (WorkspaceOption::resolve((array) $this->option('workspace')) as $workspace) {
            $added = $current->run($workspace, function () use ($since): int {
                $added = 0;
                Message::query()->where('direction', 'in')->whereIn('channel', AdChatOrigin::CHANNELS)->where('created_at', '>=', $since)
                    ->lazyById(500)->each(function (Message $message) use (&$added): void {
                        $added += AdChatOrigin::record($message) ? 1 : 0;
                    });

                return $added;
            });
            $this->line(sprintf('%s: %d chats de anuncios.', $workspace->name, $added));
        }

        return self::SUCCESS;
    }
}
