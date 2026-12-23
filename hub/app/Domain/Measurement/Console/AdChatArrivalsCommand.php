<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Console;

use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Console\WorkspaceOption;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cuenta los chats que llegaron de un anuncio antes de la 0.29.0 (R4): lee los entrantes de WhatsApp, Messenger e
 * Instagram de los últimos días y deja su fila en `ad_chat_arrivals` (idempotente por mensaje). Los de WhatsApp de antes
 * no guardaban el anuncio: quedan como «anuncio sin identificar».
 *
 * Con `--pending` (lo que corre el programador cada noche) solo cuenta los espacios de trabajo que aún no se contaron y
 * los marca (`settings.ad_chats_counted_at`): después de actualizar, la primera noche cuenta lo de antes sin que nadie
 * tenga que correr nada, y las siguientes no repite el trabajo (lo nuevo se registra al llegar).
 */
final class AdChatArrivalsCommand extends Command
{
    public const COUNTED = 'ad_chats_counted_at';

    protected $signature = 'igr:ads:chat-arrivals {--days=90 : Días hacia atrás} {--workspace=* : ws_…} {--pending : Solo los que aún no se contaron}';

    protected $description = 'Cuenta los chats que llegaron de anuncios antes de la 0.29.0';

    public function handle(CurrentWorkspace $current): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $pending = (bool) $this->option('pending');
        // El que falla se queda sin marcar y se intenta en la siguiente vuelta; los demás siguen (0.84.0).
        KeepGoing::each('ads.chat_arrivals', WorkspaceOption::resolve((array) $this->option('workspace')), function (Workspace $workspace) use ($current, $since, $pending): void {
            if ($pending && $workspace->setting(self::COUNTED) !== null) {
                return;
            }
            $added = $current->run($workspace, function () use ($since): int {
                $added = 0;
                Message::query()->where('direction', 'in')->whereIn('channel', AdChatOrigin::CHANNELS)->where('created_at', '>=', $since)
                    ->lazyById(500)->each(function (Message $message) use (&$added): void {
                        $added += AdChatOrigin::record($message) ? 1 : 0;
                    });

                return $added;
            });
            // Solo esta clave, sin pisar los demás ajustes que alguien guarde al mismo tiempo.
            DB::update("UPDATE workspaces SET settings = JSON_SET(COALESCE(settings, '{}'), '$.".self::COUNTED."', ?) WHERE id = ?", [now()->toIso8601String(), $workspace->id]);
            $this->line(sprintf('%s: %d chats de anuncios.', $workspace->name, $added));
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);

        return self::SUCCESS;
    }
}
