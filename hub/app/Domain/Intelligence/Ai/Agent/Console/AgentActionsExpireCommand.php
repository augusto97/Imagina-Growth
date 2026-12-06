<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use Illuminate\Console\Command;

/**
 * Cada 5 minutos (0.22.0, docs/diseno/acciones-revisor.md §3.2): las acciones que cambian algo y esperaban la
 * confirmación del cliente pasan a `expired` al vencer (`igr-ai.actions.confirm_minutes`). Un «sí» que llega después ya
 * no llama al sistema del negocio (`ActionConfirmationReply` también lo revisa por la hora).
 */
final class AgentActionsExpireCommand extends Command
{
    protected $signature = 'igr:agent:actions-expire';

    protected $description = 'Vence las confirmaciones de acciones propias del agente que nadie respondió a tiempo';

    public function handle(): int
    {
        $total = 0;
        do {
            $ids = AgentActionRun::withoutWorkspaceScope()->where('status', 'awaiting_confirmation')->where('expires_at', '<=', now())
                ->orderBy('expires_at')->limit(500)->pluck('id')->all();
            if ($ids !== []) {
                $total += AgentActionRun::withoutWorkspaceScope()->whereIn('id', $ids)->where('status', 'awaiting_confirmation')
                    ->update(['status' => 'expired', 'updated_at' => now()]);
            }
        } while (count($ids) === 500);
        $this->line("Confirmaciones vencidas: {$total}");

        return self::SUCCESS;
    }
}
